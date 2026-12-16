'use strict';
/**
 * Docker-Agent für das Dashboard (ersetzt backend/serverAgent.js).
 *
 * Das Original startet auth- und worldserver selbst als Kindprozesse. Hier laufen sie in eigenen
 * Containern, deshalb spricht dieser Agent dieselbe HTTP/SSE-API, holt sich aber:
 *   - Konsole:  Logdateien aus dem gemeinsamen logs-Volume (Server.log / Auth.log)
 *   - Befehle:  SOAP an den worldserver (Account mit GM-Level 3, nur im Compose-Netz)
 *   - Status:   TCP-Check auf auth:3724 und jeden worldserver
 * Mehrere Realms: /app/worldservers.json (schreibt dashboard-entrypoint) mit den Zusatzfeldern
 * soapHost, soapPort und logDir pro worldserver; ohne Datei ein worldserver "world".
 *   - Stop:     "server shutdown|exit" per SOAP – Docker startet den Container danach neu
 *               (restart: unless-stopped). Wirklich anhalten: docker compose stop world
 * Keine Abhängigkeiten außer Node selbst, kein Docker-Socket.
 */
const http = require('http');
const net = require('net');
const fs = require('fs');
const path = require('path');

const PORT = parseInt(process.env.AGENT_PORT, 10) || 3002;
const SECRET = process.env.AGENT_SECRET || '';
const LOG_DIR = process.env.SW_LOG_DIR || '/sw/logs';
const WS_FILE = process.env.WORLDSERVERS_FILE || path.join(__dirname, 'worldservers.json');
const SOAP = { user: process.env.SOAP_USER || '', pass: process.env.SOAP_PASS || '' };

function loadServers() {
  let list = [];
  try { list = JSON.parse(fs.readFileSync(WS_FILE, 'utf8')); } catch { /* keine Datei: ein Realm */ }
  if (!Array.isArray(list) || list.length === 0) {
    list = [{ id: 'worldserver', host: process.env.WORLDSERVER_HOST || 'world',
              port: parseInt(process.env.WORLDSERVER_PORT, 10) || 8085 }];
  }
  const out = {
    authserver: { host: process.env.AUTHSERVER_HOST || 'auth', port: parseInt(process.env.AUTHSERVER_PORT, 10) || 3724,
                  log: path.join(LOG_DIR, 'Auth.log'), world: false },
  };
  list.forEach((ws, i) => {
    const id = ws.id || (i === 0 ? 'worldserver' : `worldserver-${i + 1}`);
    const host = ws.host || 'world';
    out[id] = {
      host, port: parseInt(ws.port, 10) || 8085, world: true,
      log: path.join(ws.logDir || LOG_DIR, 'Server.log'),
      jsonl: path.join(ws.logDir || LOG_DIR, 'welt.jsonl'),   // SW-433: kanonisches Weltlog (OpenTelemetry-Logs als JSON Lines)
      soapHost: ws.soapHost || process.env.SOAP_HOST || host,
      soapPort: parseInt(ws.soapPort, 10) || parseInt(process.env.SOAP_PORT, 10) || 7878,
    };
  });
  // SW-562: alle übrigen Dienste aus dem OpenTelemetry-Sammler (compose-Dienst otel → otel:/alle.jsonl) als Quelle „dienste“
  if (process.env.OTEL_DATEI) out.dienste = { otel: process.env.OTEL_DATEI, dienste: true };
  return out;
}
const SERVERS = loadServers();
const ECHTE = () => Object.keys(SERVERS).filter((n) => !SERVERS[n].dienste);   // Server mit Status (ohne „dienste“)
const WORLDS = Object.keys(SERVERS).filter((n) => SERVERS[n].world);
const MAX_LOG_LINES = 2000;
const POLL_MS = 1000;
const PROBE_MS = 5000;

if (!SECRET) {
  console.error('[docker-agent] AGENT_SECRET fehlt – Agent startet nicht.');
  process.exit(1);
}

const log = (...a) => console.log('[docker-agent]', ...a);
const state = {};
for (const name of Object.keys(SERVERS)) state[name] = { running: false, startTime: null, logs: [] };
const clients = new Set();

function broadcast(event) {
  const payload = `data: ${JSON.stringify(event)}\n\n`;
  for (const send of clients) { try { send(payload); } catch { /* Client weg */ } }
}

// Das Weltlog hat keine Zeitstempel: Zeilen, die der Agent beim Mitlesen findet, bekommen vorn „\u0001<ms>\u0001“ (Lesezeit,
// höchstens POLL_MS daneben); die Konsole (KonsolePage.jsx) zeigt daraus Datum und Uhrzeit. Ohne Marke = vor dem Agentenstart.
// SW-562: den letzten Weltstart (vom „AzerothCore rev. … (worldserver-daemon)“ bis 90 s nach „ready…“) zusätzlich getrennt
// aufheben – der Puffer hält nur MAX_LOG_LINES, der Start allein hat ~1 400 Zeilen. Die Konsole faltet ihn zu einem Block.
const START_ZEILE = /AzerothCore rev\. .*\(worldserver-daemon\)\s*$/;
const BEREIT_ZEILE = /\(worldserver-daemon\) ready\.\.\./;
// Herunterfahren gehört dazu: von der ersten Abschlussmeldung an aufheben, der folgende Start hängt sich an
const STOPP_ZEILE = /\] (?:\[City Siege\] Module shutdown complete|\[Ollama Chat\] Dispatcher stopped|Logging out all bots\.\.\.|Halting process)/;
function emit(name, line, mitZeit = true) {
  const st = state[name];
  const text = (mitZeit ? `\u0001${Date.now()}\u0001` : '') + (line.endsWith('\n') ? line : line + '\n');
  if (st.phase === 'start' && Date.now() > st.startBis) st.phase = null;
  if (STOPP_ZEILE.test(line) && !st.phase) { st.start = []; st.startBis = Infinity; st.phase = 'stopp'; }
  if (START_ZEILE.test(line)) { if (st.phase !== 'stopp') st.start = []; st.startBis = Infinity; st.phase = 'start'; }
  if (st.start && Date.now() <= st.startBis && st.start.length < 6000) {
    st.start.push(text);
    if (BEREIT_ZEILE.test(line)) st.startBis = Date.now() + 90000;
  }
  st.logs.push(text);
  if (st.logs.length > MAX_LOG_LINES) st.logs.shift();
  broadcast({ type: 'console-line', server: name, line: text });
}

function status(name) {
  const st = state[name];
  return { running: st.running, autoRestart: true, pid: null, startTime: st.startTime };
}

// SW-433: eine Zeile aus welt.jsonl → „YYYY-MM-DD HH:MM:SS STUFE [logger] [SW Bereich] Text“ (das Format, das die Konsole
// schon aus Server.log kennt) mit Zeitmarke aus dem Zeitstempel. Mehrzeilige Meldungen werden zu Folgezeilen.
function ausJson(name, zeile) {
  let j;
  try { j = JSON.parse(zeile); } catch { emit(name, zeile); return; }
  const a = j.attributes || {};
  const ms = Date.parse(j.timestamp);
  const ts = String(j.timestamp || '').replace('T', ' ').slice(0, 19);
  const teile = String(j.body ?? '').split('\n');
  const kopf = `${ts} ${j.severity_text || 'INFO'} [${a.logger || '?'}] ${a.bereich ? `[SW ${a.bereich}] ` : ''}`;
  teile.forEach((t, i) => {
    if (i && !t.trim()) return;
    const text = (i ? '    ' : kopf) + t;
    if (Number.isFinite(ms)) emit(name, `\u0001${ms}\u0001${text}`, false); else emit(name, text);
  });
}

// SW-562: eine Zeile aus otel:/alle.jsonl (OTLP-JSON: resourceLogs → scopeLogs → logRecords) → je Logzeile
// „YYYY-MM-DD HH:MM:SS STUFE [dienst] [SW Anzeigename] Text“ – Anzeigename ordnet bereiche.json einer Filtergruppe zu.
const DIENST_NAME = { cms: 'WordPress', web: 'Web', ki: 'KI-Weiche', auth: 'Anmeldung', map: 'Karte', register: 'Registrierung',
  dashboard: 'Verwaltung', db: 'MySQL', 'db-users': 'MySQL', auftraege: 'Aufträge', 'auftraege-go': 'Aufträge',
  llm: 'LLM', waechter: 'Weltwächter', nacht: 'Nachtneustart' };
const ortsZeit = (ms) => new Date(ms).toLocaleString('sv-SE', { timeZone: process.env.TZ || 'Europe/Berlin' }).replace('T', ' ').slice(0, 19);
function ausOtel(name, zeile) {
  let j;
  try { j = JSON.parse(zeile); } catch { return; }
  for (const rl of j.resourceLogs || []) {
    const ra = Object.fromEntries((rl.resource?.attributes || []).map((a) => [a.key, a.value?.stringValue ?? '']));
    const dienst = ra['service.name'] || 'unbekannt';
    const anzeige = DIENST_NAME[dienst] || dienst;
    for (const sl of rl.scopeLogs || []) for (const r of sl.logRecords || []) {
      const ns = Number(r.timeUnixNano || r.observedTimeUnixNano || 0);
      const ms = ns ? Math.round(ns / 1e6) : Date.now();
      const sev = r.severityText || 'INFO';
      const body = String(r.body?.stringValue ?? JSON.stringify(r.body ?? ''));
      body.split('\n').forEach((t, i) => {
        if (!t.trim()) return;
        const cain = !i && dienst === 'cms' && t.indexOf('[sw-cain] ');   // SW-562: Cains Chronist (features/_cain.php) eigens
        const text = i ? `    ${t}` : cain >= 0 && cain !== false ? `${ortsZeit(ms)} ${sev} [${dienst}] [SW Chronist] ${t.slice(cain + 11)}`
          : `${ortsZeit(ms)} ${sev} [${dienst}] [SW ${anzeige}] ${t}`;
        emit(name, `\u0001${ms}\u0001${text}`, false);
      });
    }
  }
}

// ---------------------------------------------------------------- Logdateien verfolgen (wie tail -F)
// Welten: welt.jsonl, solange es die Datei gibt (sonst Server.log wie vor SW-433); authserver: Auth.log.
function follow(name) {
  const { log: textLog, jsonl, otel } = SERVERS[name];
  let offset = -1, ino = null, rest = '', file = null;
  setInterval(() => {
    const neuFile = otel || (jsonl && fs.existsSync(jsonl) ? jsonl : textLog);
    if (neuFile !== file) { file = neuFile; offset = -1; ino = null; rest = ''; }
    let st;
    try { st = fs.statSync(file); } catch { return; }      // Datei (noch) nicht da
    const erster = offset < 0;
    if (erster) offset = Math.max(0, st.size - 64 * 1024);    // beim Start: letzte 64 KB (ohne Uhrzeit)
    const angeschnitten = erster && offset > 0;               // erste Zeile ist dann nur ein Rest
    if (ino !== null && st.ino !== ino) offset = 0;           // neue Datei
    if (st.size < offset) offset = 0;                         // abgeschnitten ("w" beim Serverstart)
    ino = st.ino;
    if (st.size === offset) return;
    const len = Math.min(st.size - offset, 1024 * 1024);
    const buf = Buffer.alloc(len);
    let fd;
    try {
      fd = fs.openSync(file, 'r');
      fs.readSync(fd, buf, 0, len, offset);
    } catch { return; } finally { if (fd !== undefined) fs.closeSync(fd); }
    offset += len;
    const lines = (rest + buf.toString('utf8')).split('\n');
    rest = lines.pop();
    lines.forEach((l, i) => {
      if (otel) { if (l.trim() && !(i === 0 && angeschnitten)) ausOtel(name, l); return; }
      if (file !== jsonl) { emit(name, l.replace(/\r$/, ''), !erster); return; }
      if (l.trim() && !(i === 0 && angeschnitten)) ausJson(name, l);
    });
  }, POLL_MS);
}

// ---------------------------------------------------------------- Status per TCP
function probe(name) {
  const { host, port } = SERVERS[name];
  return new Promise((resolve) => {
    const s = net.connect({ host, port });
    const done = (ok) => { s.destroy(); resolve(ok); };
    s.setTimeout(2000, () => done(false));
    s.once('connect', () => done(true));
    s.once('error', () => done(false));
  });
}

async function probeAll() {
  for (const name of ECHTE()) {
    const up = await probe(name);
    const st = state[name];
    if (up === st.running) continue;
    st.running = up;
    st.startTime = up ? Date.now() : null;
    broadcast({ type: 'server-status', server: name, running: up });
    // Laufzeit: der Agent sieht nur, seit wann ER den Port offen sieht (z. B. nach Neustart des Dashboards) –
    // beim worldserver die echte Laufzeit aus „server info“ holen
    if (up && SERVERS[name].world) worldUptimeMs(name).then((ms) => { if (ms != null && st.running) st.startTime = Date.now() - ms; });
  }
}

async function worldUptimeMs(name) {
  const r = await soap(name, 'server info');
  const m = r.ok && /(?:Laufzeit des Servers|Server uptime):\s*([^\r\n]+)/i.exec(r.text);
  if (!m) return null;
  const f = { day: 86400, hour: 3600, minute: 60, second: 1 };
  let s = 0;
  for (const [, n, u] of m[1].matchAll(/(\d+)\s*(day|hour|minute|second)/g)) s += Number(n) * f[u];
  return s > 0 ? s * 1000 : null;
}

// ---------------------------------------------------------------- SOAP (AzerothCore: urn:AC)
const xmlEsc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const xmlUnesc = (s) => s
  .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'")
  .replace(/&#x([0-9a-f]+);/gi, (_, h) => String.fromCodePoint(parseInt(h, 16)))
  .replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(parseInt(d, 10)))
  .replace(/&amp;/g, '&');

// Vermittler (soap-api): nur für die erste Welt; freie Befehle nur mit den dort erlaubten Anfangswörtern, Stopp über /halt.
function vermittlerRuf(pfad, body) {
  const url = new URL((process.env.SW_SOAP_API_URL || 'http://soap-api:8080').replace(/\/$/, '') + pfad);
  const raw = JSON.stringify(body);
  return new Promise((resolve) => {
    const req = http.request({
      host: url.hostname, port: url.port || 80, path: url.pathname, method: 'POST', timeout: 60000,
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(raw), Authorization: `Bearer ${process.env.SW_SOAP_API_KEY}` },
    }, (res) => {
      let d = '';
      res.setEncoding('utf8');
      res.on('data', (c) => { d += c; });
      res.on('end', () => {
        let j = null;
        try { j = JSON.parse(d); } catch { /* unlesbar */ }
        if (j && j.ok) return resolve({ ok: true, text: String(j.ausgabe || '') });
        resolve({ ok: false, text: (j && j.fehler) || `Vermittler: HTTP ${res.statusCode}` });
      });
    });
    req.on('timeout', () => req.destroy(new Error('Zeitüberschreitung')));
    req.on('error', (e) => resolve({ ok: false, text: `Vermittler nicht erreichbar: ${e.message}` }));
    req.end(raw);
  });
}
const ueberVermittler = (name) => !!process.env.SW_SOAP_API_KEY && name === WORLDS[0];

function soap(name, command) {
  if (ueberVermittler(name)) return vermittlerRuf('/befehl', { befehl: command });
  const target = SERVERS[name];
  if (!SOAP.user || !SOAP.pass) {
    return Promise.resolve({ ok: false, text: 'SOAP_USER/SOAP_PASS fehlen (.env: SW_SOAP_USER/SW_SOAP_PASS)' });
  }
  const body = '<?xml version="1.0" encoding="utf-8"?>'
    + '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"'
    + ' xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/"'
    + ' xmlns:xsi="http://www.w3.org/1999/XMLSchema-instance" xmlns:xsd="http://www.w3.org/1999/XMLSchema"'
    + ' xmlns:ns1="urn:AC"><SOAP-ENV:Body><ns1:executeCommand>'
    + `<command>${xmlEsc(command)}</command>`
    + '</ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>';
  return new Promise((resolve) => {
    const req = http.request({
      host: target.soapHost, port: target.soapPort, path: '/', method: 'POST',
      auth: `${SOAP.user}:${SOAP.pass}`,
      headers: { 'Content-Type': 'text/xml; charset=utf-8', 'Content-Length': Buffer.byteLength(body) },
      timeout: 60000,
    }, (res) => {
      let data = '';
      res.setEncoding('utf8');
      res.on('data', (c) => { data += c; });
      res.on('end', () => {
        const r = /<result[^>]*>([\s\S]*?)<\/result>/.exec(data);
        if (r) return resolve({ ok: true, text: xmlUnesc(r[1]) });
        if (/<result[^>]*\/>/.test(data)) return resolve({ ok: true, text: '' });
        const f = /<faultstring[^>]*>([\s\S]*?)<\/faultstring>/.exec(data);
        if (f) return resolve({ ok: false, text: xmlUnesc(f[1]) });
        if (res.statusCode === 401) return resolve({ ok: false, text: 'SOAP: Login abgelehnt (Account/Passwort)' });
        if (res.statusCode === 403) return resolve({ ok: false, text: 'SOAP: GM-Level zu niedrig (braucht 3)' });
        resolve({ ok: res.statusCode === 200, text: res.statusCode === 200 ? '' : `SOAP: HTTP ${res.statusCode}` });
      });
    });
    req.on('timeout', () => req.destroy(new Error('Zeitüberschreitung')));
    req.on('error', (e) => resolve({ ok: false, text: `SOAP nicht erreichbar (${target.soapHost}:${target.soapPort}): ${e.message}` }));
    req.end(body);
  });
}

async function runCommand(name, command) {
  emit(name, `> ${command}`);
  const r = await soap(name, command);
  for (const l of r.text.replace(/\r/g, '').split('\n')) if (l.trim()) emit(name, l);
  if (!r.ok) emit(name, `[docker-agent] Fehler: ${r.text}`);
  return r;
}

async function runCommandVia(name, anzeige, pfad, body) {
  emit(name, `> ${anzeige}`);
  const r = await vermittlerRuf(pfad, body);
  for (const l of r.text.replace(/\r/g, '').split('\n')) if (l.trim()) emit(name, l);
  if (!r.ok) emit(name, `[docker-agent] Fehler: ${r.text}`);
  return r;
}

// ---------------------------------------------------------------- HTTP-API (wie serverAgent.js)
function json(res, code, obj) {
  const b = JSON.stringify(obj);
  res.writeHead(code, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(b) });
  res.end(b);
}

function readBody(req) {
  return new Promise((resolve) => {
    let d = '';
    req.on('data', (c) => { d += c; if (d.length > 1e6) req.destroy(); });
    req.on('end', () => { try { resolve(d ? JSON.parse(d) : {}); } catch { resolve({}); } });
  });
}

async function handle(req, res) {
  if (req.headers['x-agent-token'] !== SECRET) return json(res, 401, { error: 'Unauthorized' });
  const url = new URL(req.url, 'http://agent');
  const parts = url.pathname.split('/').filter(Boolean);

  if (req.method === 'GET' && url.pathname === '/status') {
    const out = { uptime: process.uptime() };
    for (const n of ECHTE()) out[n] = status(n);
    return json(res, 200, out);
  }

  if (req.method === 'GET' && url.pathname === '/events') {
    res.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-cache', Connection: 'keep-alive' });
    const send = (p) => res.write(p);
    clients.add(send);
    const init = { type: 'init' };
    for (const n of ECHTE()) init[n] = status(n);
    res.write(`data: ${JSON.stringify(init)}\n\n`);
    const hb = setInterval(() => { try { res.write(': heartbeat\n\n'); } catch { /* weg */ } }, 15000);
    req.on('close', () => { clearInterval(hb); clients.delete(send); });
    return undefined;
  }

  if (req.method === 'POST' && url.pathname === '/command') {
    const { command, server } = await readBody(req);
    if (!command) return json(res, 400, { error: 'command is required' });
    const target = server || WORLDS[0];
    if (!WORLDS.includes(target)) return json(res, 200, { success: false, error: 'Befehle gehen nur an einen worldserver' });
    const r = await runCommand(target, String(command));
    return json(res, 200, r.ok ? { success: true } : { success: false, error: r.text });
  }

  if (req.method === 'POST' && url.pathname === '/restart') {
    json(res, 200, { ok: true });
    setTimeout(() => process.exit(42), 500);
    return undefined;
  }

  if (parts.length === 2 && SERVERS[parts[0]]) {
    const [name, action] = parts;
    if (req.method === 'GET' && action === 'logs') {
      const st = state[name];
      if (!st.start || !st.start.length || st.logs[0] === st.start[0]) return json(res, 200, { logs: st.logs });
      const imPuffer = new Set(st.logs);   // Start vorn anstellen, ohne doppelte Zeilen
      return json(res, 200, { logs: st.start.filter((l) => !imPuffer.has(l)).concat(st.logs) });
    }

    if (req.method === 'POST' && action === 'autorestart') {
      return json(res, 200, { success: true }); // Docker startet ohnehin immer neu
    }
    if (req.method === 'POST' && action === 'start') {
      if (state[name].running) return json(res, 200, { success: false, error: 'Server is already running' });
      return json(res, 200, { success: false, error: 'Startet automatisch per Docker (restart: unless-stopped). Sonst auf dem Host: docker compose up -d' });
    }
    if (req.method === 'POST' && action === 'stop') {
      if (!SERVERS[name].world) {
        return json(res, 200, { success: false, error: 'authserver hat kein SOAP – auf dem Host: docker compose restart auth' });
      }
      if (!state[name].running) return json(res, 200, { success: false, error: 'Server is not running' });
      const { mode = 'exit', delay = 0 } = await readBody(req);
      const d = Math.max(0, parseInt(delay, 10) || 0);
      emit(name, '[docker-agent] Hinweis: Docker startet den worldserver danach automatisch neu. Wirklich anhalten: docker compose stop <dienst>');
      const r = ueberVermittler(name)
        ? await runCommandVia(name, `server ${mode === 'shutdown' ? 'shutdown ' + d : 'exit'}`, '/halt', { sekunden: mode === 'shutdown' ? Math.max(1, d) : 1 })
        : await runCommand(name, mode === 'shutdown' ? `server shutdown ${d}` : 'server exit');
      // bei "server exit" reißt die Verbindung oft ab, bevor eine Antwort kommt – das ist Erfolg
      const ok = r.ok || /shutting down|hang up|ECONNRESET|Zeitüberschreitung/i.test(r.text);
      return json(res, 200, ok ? { success: true } : { success: false, error: r.text });
    }
  }

  return json(res, 404, { error: 'Not found' });
}

for (const name of Object.keys(SERVERS)) follow(name);
probeAll();
setInterval(probeAll, PROBE_MS);

http.createServer((req, res) => {
  handle(req, res).catch((e) => { try { json(res, 500, { error: e.message }); } catch { /* schon gesendet */ } });
}).listen(PORT, '127.0.0.1', () => log(`lauscht auf 127.0.0.1:${PORT} – ${WORLDS.map((w) => `${w} → ${SERVERS[w].host}:${SERVERS[w].port}`).join(', ')}`));
