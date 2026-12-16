// Seite "Weltereignisse": alle game_event-Einträge mit Art, Zustand und nächstem Termin, Start/Stopp von Hand,
// dazu die Fortschritts-Ereignisse (Krieg um Ahn'Qiraj, Sonnenwind-Rückeroberung, Geißel-Invasion) und die Arena-Saison.
// Befehle gehen per SOAP an den Worldserver (SOAP_HOST/PORT/USER/PASS aus der Container-Umgebung), weil
// processManager.sendCommand keine Antwort zurückgibt.
const express = require('express');
const http = require('http');
const { requireGMLevel } = require('../middleware/auth');
const { worldPool, charPool, dashPool } = require('../db');
const { audit } = require('../audit');
const dbc = require('../dbc');
const ereignislauf = require('../ereignislauf');
// Beschreibung je Ereignis für die Detailansicht (serverplan/ereignis-texte.js)
const TEXTE = (() => { try { return require('./ereignis-texte'); } catch { return {}; } })();

ereignislauf.start();   // Protokoll: jede Minute Beginn/Ende der Ereignisse festhalten

const router = express.Router();

const vermittler = require('./soap-vermittler');
function soap(cmd, timeoutMs = 15000) {
  if (vermittler.aktiv()) return vermittler.befehl(cmd, timeoutMs);
  const e = process.env;
  const esc = (s) => s.replace(/[<>&'"]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', "'": '&apos;', '"': '&quot;' })[c]);
  const body = `<?xml version="1.0" encoding="utf-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="urn:AC"><SOAP-ENV:Body><ns1:executeCommand><command>${esc(cmd)}</command></ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>`;
  const un = (s) => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&#xD;/g, '').replace(/&amp;/g, '&');
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: e.SOAP_HOST || 'world', port: Number(e.SOAP_PORT || 7878), method: 'POST', path: '/',
      auth: `${e.SOAP_USER}:${e.SOAP_PASS}`, timeout: timeoutMs,
      headers: { 'Content-Type': 'text/xml; charset=utf-8', 'Content-Length': Buffer.byteLength(body) },
    }, (res) => {
      let d = '';
      res.setEncoding('utf8');
      res.on('data', (c) => (d += c));
      res.on('end', () => {
        const pick = (tag) => { const m = d.match(new RegExp(`<${tag}>([\\s\\S]*?)</${tag}>`)); return m ? m[1] : null; };
        const ok = pick('result'); const fault = pick('faultstring');
        if (res.statusCode === 200 && ok !== null) return resolve(un(ok));
        reject(new Error(un(fault || d).trim().slice(0, 300) || `SOAP HTTP ${res.statusCode}`));
      });
    });
    req.on('timeout', () => req.destroy(new Error('Welt antwortet nicht (Zeitüberschreitung)')));
    req.on('error', (err) => reject(new Error(err.code === 'ECONNREFUSED' ? 'Welt ist nicht erreichbar' : err.message)));
    req.end(body);
  });
}
// Hilfetexte (Syntax, Unterbefehle) kommen als SOAP-Fehler – für die Anzeige ist der Text trotzdem brauchbar
const soapText = (cmd) => soap(cmd).catch((e) => e.message);

// Deutsche Namen der bekannteren Einträge (sonst bleibt der englische Name aus der Datenbank)
const MONATE = ['Oktober', 'November', 'Dezember', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September'];
const DE = {
  1: 'Sonnenwendfest', 2: 'Winterhauch', 3: 'Dunkelmond-Jahrmarkt (Wald von Terokkar)', 4: 'Dunkelmond-Jahrmarkt (Wald von Elwynn)',
  5: 'Dunkelmond-Jahrmarkt (Mulgore)', 6: 'Silvester', 7: 'Mondfest', 8: 'Liebe liegt in der Luft', 9: 'Nobelgarten',
  10: 'Kinderwoche', 11: 'Erntedankfest', 12: 'Schlotternächte', 13: 'Elementarinvasionen',
  14: 'Angelwettbewerb im Schlingendorntal (Ankündigung)', 15: 'Angelwettbewerb im Schlingendorntal (Fischschwärme)',
  16: 'Beutelauf in der Gurubashi-Arena', 17: 'Geißel-Invasion', 18: 'Ruf zu den Waffen: Alteractal',
  19: 'Ruf zu den Waffen: Kriegshymnenschlucht', 20: 'Ruf zu den Waffen: Arathibecken', 21: 'Ruf zu den Waffen: Auge des Sturms',
  22: 'Krieg um Ahn\'Qiraj', 23: 'Dunkelmond-Jahrmarkt, Aufbau (Elwynn)', 24: 'Braufest', 25: 'Dorf Pyrewood (Worgen bei Nacht)',
  26: 'Pilgerfreuden', 27: 'Rand des Wahnsinns: Gri\'lek', 28: 'Rand des Wahnsinns: Hazza\'rah', 29: 'Rand des Wahnsinns: Renataki',
  30: 'Rand des Wahnsinns: Wushoolay', 31: 'Arena-Turnier (Turnier-Server)', 32: 'L70ETC-Konzert (BlizzCon 2008)', 33: 'Dalaran: Minigob',
  ...Object.fromEntries(MONATE.map((m, i) => [34 + i, `Bier des Monats ${m}`])),
  46: 'Geist des Wettkampfs (2008)', 47: 'BlizzCon 2007', 48: 'Tausendwinter: Allianz verteidigt', 49: 'Tausendwinter: Horde verteidigt',
  50: 'Piratentag', 51: 'Tag der Toten', 52: 'Winterhauch: Geschenke', 53: 'Ruf zu den Waffen: Strand der Uralten',
  54: 'Ruf zu den Waffen: Insel der Eroberung', 55: 'Arena-Saison 3', 56: 'Arena-Saison 4', 57: 'Arena-Saison 5', 58: 'Arena-Saison 6',
  59: 'Arena-Saison 7', 60: 'Arena-Saison 8', 61: 'Zalazanes Fall (2010)', 62: 'Angelwettbewerb im Schlingendorntal (Mannschaft)',
  63: 'Angelwettbewerb der Kalu\'ak (Abgaben)', 64: 'Angelwettbewerb der Kalu\'ak (Fischschwärme)', 65: 'Venture Bucht: Allianz verteidigt',
  66: 'Venture Bucht: Horde verteidigt', 67: 'Argentumturnier: Rede Tirions', 68: 'Argentumturnier: Horde-Ereignis',
  69: 'Argentumturnier: Allianz-Ereignis', 70: 'Braufest, Aufbau (Eisenschmiede)', 71: 'Dunkelmond-Jahrmarkt, Aufbau (Mulgore)',
  72: 'Feuerwerk', 73: 'Glockenschläge zur vollen Stunde', 74: 'Kinder von Goldhain', 75: 'Arena-Saison 1', 76: 'Arena-Saison 2',
  77: 'Dunkelmond-Jahrmarkt, Aufbau (Terokkar)', 78: 'Sommerfische', 79: 'Angeln bei Tag', 80: 'Angeln bei Nacht',
  81: 'L70ETC-Konzert (Grim Guzzler)', 82: 'L70ETC-Konzert (Taverne „Zum Weltenende“)', 85: 'Flickwerk greift Rabenhain an',
  86: 'Perry Gatner (Kirmes-Redner)', 87: 'Scharlachrotes Orakel', 88: 'Abend', 89: 'Leprithus (Westfall, nachts)',
  90: 'Angelwettbewerb im Schlingendorntal (Abgaben)', 91: 'Braufest, Aufbau (Orgrimmar)', 92: 'Was der kalte Wind bringt …',
  97: 'Terokk (Boss-Ereignis)', 98: 'Angriff der Gargoyles am Stahltor',
  101: 'Sonnenwind-Rückeroberung: Phase 1', 102: 'Sonnenwind-Rückeroberung: nur Phase 2', 103: 'Sonnenwind-Rückeroberung: Phase 2 dauerhaft',
  104: 'Sonnenwind-Rückeroberung: kein Portal', 105: 'Sonnenwind-Rückeroberung: Portal', 106: 'Sonnenwind-Rückeroberung: nur Phase 3',
  107: 'Sonnenwind-Rückeroberung: Phase 3 dauerhaft', 108: 'Sonnenwind-Rückeroberung: keine Schmiede', 109: 'Sonnenwind-Rückeroberung: Schmiede',
  110: 'Sonnenwind-Rückeroberung: Phase 4', 111: 'Sonnenwind-Rückeroberung: kein Monument', 112: 'Sonnenwind-Rückeroberung: Monument',
  113: 'Sonnenwind-Rückeroberung: kein Alchemielabor', 114: 'Sonnenwind-Rückeroberung: Alchemielabor', 115: 'Sonnenwind-Rückeroberung: K\'iru',
  116: 'Sonnenbrunnenplateau: alle Tore zu', 117: 'Sonnenbrunnenplateau: erstes Tor offen', 118: 'Sonnenbrunnenplateau: zweites Tor offen',
  119: 'Sonnenbrunnenplateau: alle Tore offen', 120: 'Geißel-Invasion: Bosse in Instanzen', 127: 'Geißel-Invasion: 50 Siege',
  128: 'Geißel-Invasion: 100 Siege', 129: 'Geißel-Invasion: 150 Siege', 130: 'Geißel-Invasion: beendet',
  ...Object.fromEntries(['Winterquell', 'Tanaris', 'Azshara', 'Verwüstete Lande', 'Östliche Pestländer', 'Brennende Steppe'].map((g, i) => [121 + i, `Geißel-Invasion: Angriff auf ${g}`])),
};
const ARENA = new Set([31, 55, 56, 57, 58, 59, 60, 75, 76]);
// Inhalte späterer Erweiterungen (auf einem Classic-Server mit Stufe 60 nicht erreichbar)
const ERW = {};
for (const id of [3, 21, 77, 97]) ERW[id] = 'TBC';
for (let id = 101; id <= 119; id++) ERW[id] = 'TBC';
for (const id of [33, 48, 49, 53, 54, 63, 64, 65, 66, 67, 68, 69, 92, 98]) ERW[id] = 'WotLK';

// Feiertage und Ereignisse ohne festen Zeitraum in game_event: Termine rechnet erst der Worldserver aus (holidays_dbc),
// deshalb dort nachfragen. Zeiten kommen als Serverzeit (Europe/Berlin) und werden als Text weitergegeben.
function info(text) {
  const t = (re) => { const m = re.exec(text); return m ? m[1] : null; };
  const wechsel = t(/Statuswechsel:\s*(\d{4}-\d\d-\d\d \d\d:\d\d)/);
  const de = (x) => x && `${x.slice(8, 10)}.${x.slice(5, 7)}.${x.slice(0, 4)} ${x.slice(11, 16)}`;
  return { wechsel: de(wechsel), laenge: t(/Länge:\s*(\S+)/), haeufigkeit: t(/Häufigkeit:\s*(\S+)/) };
}
function art(r, i) {
  const id = r.eventEntry;
  if (ARENA.has(id)) return 'arena';
  if (Number(r.world_event) !== 0 || (id >= 101 && id <= 190)) return 'fortschritt';
  if (Number(r.holiday) > 0) return 'feiertag';
  if (!(r.start_ms < r.end_ms)) return i && i.wechsel ? 'kalender' : 'hand';
  if (r.end_ms < Date.now()) return 'abgelaufen';
  return Number(r.holiday) > 0 ? 'feiertag' : 'kalender';
}
// nächster Beginn / laufendes Ende für Kalender-Ereignisse
function termin(r) {
  const occ = Number(r.occurence) * 60000; const len = Number(r.length) * 60000;
  if (!(occ > 0) || !(r.start_ms < r.end_ms)) return {};
  const now = Date.now();
  if (now < r.start_ms) return { naechster: r.start_ms };
  const k = Math.floor((now - r.start_ms) / occ);
  const beginn = r.start_ms + k * occ;
  const out = {};
  if (now < beginn + len) out.bis = beginn + len;
  const naechster = beginn + occ;
  if (naechster < r.end_ms) out.naechster = naechster;
  return out;
}

// ── Deutsche Fassung der Status-Ausgaben (der Kern schreibt sie fest auf Englisch) ─────────────────────────────
// Reihenfolge zählt: längere Wendungen zuerst. Quest- und Warennamen kommen aus der deutschen Datenbank (s. u.).
const STATUS_DE = [
  ['Scourge Invasion Status:', 'Geißel-Invasion:'], ['State: Disabled', 'Zustand: aus'], ['State: Enabled', 'Zustand: an'],
  ['Battles Won', 'Gewonnene Schlachten'], ['Last Attack Zone ID', 'Zuletzt angegriffenes Gebiet (ID)'],
  ['Zone Necropolis Count Remaining:', 'Verbleibende Nekropolen je Gebiet:'],
  ['Zone Timers (time until next event):', 'Nächster Angriff je Gebiet:'],
  ['Eastern Plaguelands', 'Östliche Pestländer'], ['Blasted Lands', 'Verwüstete Lande'], ['Burning Steppes', 'Brennende Steppe'],
  ['Winterspring', 'Winterquell'], ['Stormwind City Attack', 'Angriff auf Sturmwind'], ['Undercity Attack', 'Angriff auf Unterstadt'],
  [' Invasion:', '-Invasion:'], ['Not set', 'nicht geplant'],
  ['Sunwell Plateau Gate Phase', 'Tore zum Sonnenbrunnenplateau, Stufe'], ['All Gates Closed', 'alle Tore zu'],
  ['All Gates Open', 'alle Tore offen'], ['Gate ', 'Tor '], [': Closed', ': zu'], [': Open', ': offen'],
  ['Phase 1: Staging Area', 'Phase 1: Aufmarschgebiet'], ['Phase 2: Sanctum', 'Phase 2: Sanktum'],
  ['Phase 3: Armory', 'Phase 3: Waffenkammer'], ['Phase 4: Harbor', 'Phase 4: Hafen'],
  ['Subphase mask', 'Unterphasen (Maske)'], ['Subphase:', 'Unterphase:'], ['Counters:', 'Zähler:'], ['counts towards', 'zählt für'],
  ['Alchemy Lab', 'Alchemielabor'], ['Anvil', 'Amboss'],
  ["Battle for the Sun's Reach Armory", 'Kampf um die Waffenkammer der Sonnenweiten'], ['Sanctum Wards', 'Schutzzauber des Sanktums'],
];
async function questNamenDe(text) {
  const namen = [...String(text).matchAll(/^\s*\d+\. (.+?): \d+/gm)].map((m) => m[1]);
  if (!namen.length) return {};
  try {
    const [rows] = await worldPool.query(
      `SELECT q.LogTitle AS en, MIN(l.Title) AS de FROM quest_template q
         JOIN quest_template_locale l ON l.ID = q.ID AND l.locale = 'deDE' WHERE q.LogTitle IN (?) GROUP BY q.LogTitle`, [namen]);
    return Object.fromEntries(rows.filter((r) => r.de).map((r) => [r.en, r.de]));
  } catch { return {}; }
}
async function statusDe(text) {
  let s = String(text);
  const q = await questNamenDe(s);
  s = s.replace(/^(\s*\d+\. )(.+?)(: \d+)/gm, (m, a, n, b) => a + (q[n] || n) + b);
  for (const [en, de] of STATUS_DE) s = s.split(en).join(de);
  return s;
}
async function warenDe(w) {
  const namen = [...new Set([...w.allianz, ...w.horde].map((x) => x.ware))];
  if (!namen.length) return w;
  try {
    const [rows] = await worldPool.query(
      `SELECT it.name AS en, MIN(l.Name) AS de FROM item_template it
         JOIN item_template_locale l ON l.ID = it.entry AND l.locale = 'deDE' WHERE it.name IN (?) GROUP BY it.name`, [namen]);
    const de = Object.fromEntries(rows.filter((r) => r.de).map((r) => [r.en, r.de]));
    for (const x of [...w.allianz, ...w.horde]) x.de = de[x.ware] || x.ware;
  } catch { /* englisch lassen */ }
  return w;
}

// Zeilen „Ware (Waren) Goal:Ziel [Abgaben/nötig]“ und „Bots: on per_day:40 …“ (patches/pb/mod-war-effort/0001)
function wareffort(text) {
  const out = { allianz: [], horde: [], bots: null };
  let seite = null;
  for (const l of String(text).split('\n')) {
    if (/Alliance/i.test(l) && /--/.test(l)) { seite = 'allianz'; continue; }
    if (/Horde/i.test(l) && /--/.test(l)) { seite = 'horde'; continue; }
    const b = /^Bots: (on|off)\b(.*)$/.exec(l.trim());
    if (b) {
      out.bots = { an: b[1] === 'on' };
      for (const [, k, v] of b[2].matchAll(/(\w+):(\d+)/g)) out.bots[k] = Number(v);
      continue;
    }
    const m = /^(.+?) \((\d+)\) Goal:(\d+)(?: \[(\d+)\/(\d+)\])?/.exec(l.trim());
    if (m && seite) out[seite].push({ ware: m[1], stand: Number(m[2]), ziel: Number(m[3]),
      ...(m[4] != null ? { abgaben: Number(m[4]), noetig: Number(m[5]) } : {}) });
  }
  return out;
}
// die letzten Bot-Abgaben (Tabelle legt der Worldserver an)
async function botAbgaben(w) {
  if (!w.bots) return w;
  try {
    const [rows] = await charPool.query(
      `SELECT ts * 1000 AS ts, faction, name, level, in_capital, items, quest FROM wareffort_bot ORDER BY id DESC LIMIT 8`);
    w.bots.letzte = rows.map((r) => ({ ts: Number(r.ts), seite: Number(r.faction) === 0 ? 'allianz' : 'horde', name: r.name,
      stufe: Number(r.level), stadt: Boolean(Number(r.in_capital)), waren: Number(r.items), quest: Number(r.quest) }));
    const ids = [...new Set(w.bots.letzte.map((r) => r.quest))];
    if (ids.length) {
      const [q] = await worldPool.query(
        `SELECT q.ID AS id, COALESCE(NULLIF(l.Title, ''), q.LogTitle) AS t FROM quest_template q
           LEFT JOIN quest_template_locale l ON l.ID = q.ID AND l.locale = 'deDE' WHERE q.ID IN (?)`, [ids]);
      const t = Object.fromEntries(q.map((r) => [Number(r.id), r.t]));
      for (const r of w.bots.letzte) r.titel = t[r.quest] || `Quest ${r.quest}`;
    }
  } catch { /* Tabelle noch nicht da */ }
  return w;
}

const INFO_CACHE = new Map();   // SW-291: eventEntry → { t, i } (Antworten von .event info, 5 min)
router.use(requireGMLevel(3));

// GET /api/ereignisse
router.get('/', async (req, res) => {
  try {
    const [rows] = await worldPool.query(
      `SELECT eventEntry, UNIX_TIMESTAMP(start_time)*1000 AS start_ms, UNIX_TIMESTAMP(end_time)*1000 AS end_ms,
              occurence, length, holiday, world_event, description FROM game_event ORDER BY eventEntry`);
    let aktiv = []; let fehler = null;
    try {
      aktiv = [...(await soap('event activelist')).matchAll(/^\s*(\d+)\s*-/gm)].map((m) => Number(m[1]));
    } catch (e) { fehler = e.message; }
    for (const r of rows) { r.start_ms = Number(r.start_ms); r.end_ms = Number(r.end_ms); }   // mysql2 liefert DECIMAL als Text
    const infos = {};
    if (!fehler) {
      // SW-291: je Feiertag eine SOAP-Abfrage – zusammen mehrere Sekunden („Lade Weltereignisse …“ blieb stehen).
      // Antworten 5 Minuten merken; beim Schalten eines Ereignisses wird der Speicher geleert (siehe POST /aktion).
      const jetzt = Date.now();
      await Promise.all(rows.filter((r) => Number(r.holiday) > 0 || !(r.start_ms < r.end_ms)).map(async (r) => {
        const c = INFO_CACHE.get(r.eventEntry);
        if (c && jetzt - c.t < 5 * 60 * 1000) { infos[r.eventEntry] = c.i; return; }
        try {
          infos[r.eventEntry] = info(await soap(`event info ${r.eventEntry}`));
          INFO_CACHE.set(r.eventEntry, { t: jetzt, i: infos[r.eventEntry] });
        } catch { /* ohne Termin */ }
      }));
    }
    const ereignisse = rows.map((r) => {
      const i = infos[r.eventEntry];
      const an = aktiv.includes(r.eventEntry);
      const t = i ? (i.wechsel ? (an ? { bis_text: i.wechsel } : { naechster_text: i.wechsel }) : {}) : termin(r);
      return {
        id: r.eventEntry, name: DE[r.eventEntry] || r.description, original: r.description,
        art: art(r, i), erw: ERW[r.eventEntry] || null, aktiv: an, dauer_min: Number(r.length), takt_min: Number(r.occurence),
        laenge_text: i ? i.laenge : null, ...t,
      };
    });
    // Protokoll: Läufe der letzten 365 Tage je Ereignis (Fehler hier sollen die Seite nicht kaputt machen)
    let protokoll = null;
    try {
      await ereignislauf.ensureTable();
      const [st] = await dashPool.query(
        `SELECT ereignis, COUNT(*) AS laeufe,
                SUM(TIMESTAMPDIFF(MINUTE, beginn, COALESCE(ende, NOW()))) AS minuten,
                UNIX_TIMESTAMP(MAX(beginn)) * 1000 AS letzter
           FROM sw_ereignis_lauf WHERE beginn >= NOW() - INTERVAL 365 DAY GROUP BY ereignis`);
      const [[seit]] = await dashPool.query('SELECT UNIX_TIMESTAMP(MIN(beginn)) * 1000 AS seit, COUNT(*) AS laeufe FROM sw_ereignis_lauf');
      const nach = new Map(st.map((s) => [Number(s.ereignis), s]));
      for (const e of ereignisse) {
        const s = nach.get(e.id);
        e.stat = s ? { laeufe: Number(s.laeufe), minuten: Number(s.minuten), letzter: Number(s.letzter) } : null;
      }
      protokoll = { seit: seit.seit ? Number(seit.seit) : null, laeufe: Number(seit.laeufe) };
    } catch { /* Tabelle noch nicht da */ }
    let arena = null;
    try { const [[a]] = await charPool.query('SELECT season_id AS saison, season_state AS zustand FROM active_arena_season LIMIT 1'); arena = a || null; } catch { /* Tabelle fehlt */ }
    const fortschritt = fehler ? null : {
      wareffort: await botAbgaben(await warenDe(wareffort(await soapText('wareffort scores')))),
      sunsreach: await statusDe(await soapText('worldstate sunsreach status')),
      geissel: await statusDe(await soapText('worldstate scourgeinvasion show')),
    };
    res.json({ ereignisse, fehler, arena, fortschritt, protokoll });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// POST /api/ereignisse/aktion { aktion, wert }
const AKTIONEN = {
  start: { cmd: (v) => `event start ${v}`, min: 1, max: 65535 },
  stopp: { cmd: (v) => `event stop ${v}`, min: 1, max: 65535 },
  arena: { cmd: (v) => `arena season start ${v}`, min: 1, max: 8 },
  sunsreach_phase: { cmd: (v) => `worldstate sunsreach phase ${v}`, min: 0, max: 3 },
  sunsreach_tor: { cmd: (v) => `worldstate sunsreach gate ${v}`, min: 0, max: 3 },
};
router.post('/aktion', async (req, res) => {
  const a = AKTIONEN[req.body?.aktion];
  const v = Number(req.body?.wert);
  if (!a || !Number.isInteger(v) || v < a.min || v > a.max) return res.status(400).json({ error: 'Ungültige Aktion' });
  if (req.body.aktion === 'start' || req.body.aktion === 'stopp') {
    const [[e]] = await worldPool.query('SELECT eventEntry FROM game_event WHERE eventEntry = ?', [v]);
    if (!e) return res.status(404).json({ error: `Ereignis ${v} gibt es nicht` });
  }
  const cmd = a.cmd(v);
  try {
    const antwort = await soap(cmd);
    INFO_CACHE.clear();   // SW-291: nach dem Schalten frisch abfragen
    audit(req, `ereignis.${req.body.aktion}`, cmd);
    res.json({ ok: true, antwort: antwort.trim() });
  } catch (e) { res.status(502).json({ error: e.message }); }
});

// ── Detailansicht ────────────────────────────────────────────────────────────
// Was ein Ereignis im Spiel ändert: Spawns (und was währenddessen verschwindet), Quests, Händlerware, NPC-Funktionen,
// BG-Wochenenden, Pools, Abhängigkeiten, dazu Termine, .event info und wer es im Dashboard geschaltet hat.
const KARTE = { 0: 'Östliche Königreiche', 1: 'Kalimdor', 530: 'Scherbenwelt', 571: 'Nordend', 609: 'Ebenen von Acherus' };
const BG = { 1: 'Alteractal', 2: 'Kriegshymnenschlucht', 3: 'Arathibecken', 7: 'Auge des Sturms', 9: 'Strand der Uralten', 30: 'Insel der Eroberung' };
const NPCFLAG = [[0x1, 'Gespräch'], [0x2, 'Questgeber'], [0x10, 'Lehrer'], [0x80, 'Händler'], [0x1000, 'Reparatur'], [0x2000, 'Flugmeister'],
  [0x10000, 'Gasthaus'], [0x20000, 'Bank'], [0x100000, 'Kampfmeister'], [0x200000, 'Auktionator'], [0x400000, 'Stallmeister']];
const karte = (id) => KARTE[id] || dbc.getMapName(id) || `Karte ${id}`;
const MAX_ZEILEN = 300;

// "13d23h", "3600d", "60m" → Minuten
function minuten(s) {
  if (!s) return 0;
  let m = 0;
  for (const [, n, u] of String(s).matchAll(/(\d+)\s*([dhm])/g)) m += Number(n) * (u === 'd' ? 1440 : u === 'h' ? 60 : 1);
  return m;
}
// die nächsten n Beginne eines Kalender-Ereignisses (Takt aus game_event)
function naechsteTermine(startMs, endMs, taktMin, laengeMin, n = 5) {
  const occ = taktMin * 60000;
  if (!(occ > 0) || !(startMs < endMs)) return [];
  const now = Date.now();
  let t = startMs;
  if (now > startMs) t = startMs + Math.ceil((now - startMs) / occ) * occ;
  const out = [];
  for (; t < endMs && out.length < n; t += occ) out.push({ beginn: t, ende: t + laengeMin * 60000 });
  return out;
}

router.get('/:id', async (req, res) => {
  const id = Number(req.params.id);
  if (!Number.isInteger(id) || id < 1 || id > 65535) return res.status(400).json({ error: 'Ungültige Nummer' });
  try {
    const [[r]] = await worldPool.query(
      `SELECT eventEntry, UNIX_TIMESTAMP(start_time)*1000 AS start_ms, UNIX_TIMESTAMP(end_time)*1000 AS end_ms,
              occurence, length, holiday, world_event, announce, description FROM game_event WHERE eventEntry = ?`, [id]);
    if (!r) return res.status(404).json({ error: `Ereignis ${id} gibt es nicht` });
    r.start_ms = Number(r.start_ms); r.end_ms = Number(r.end_ms);
    const q = (sql, p = [id]) => worldPool.query(sql, p).then(([rows]) => rows);

    const [kreaturen, objekte, quests, haendler, flags, bg, pools, vorher, nachher, arena, bedingungen] = await Promise.all([
      // eventEntry < 0: Spawn verschwindet, solange das Ereignis läuft
      q(`SELECT gec.eventEntry < 0 AS weg, ct.entry, COALESCE(NULLIF(l.Name, ''), ct.name) AS name, ct.name AS original,
                ct.minlevel, ct.maxlevel, c.map, COUNT(*) AS anzahl
           FROM game_event_creature gec
           JOIN creature c ON c.guid = gec.guid
           JOIN creature_template ct ON ct.entry = c.id
           LEFT JOIN creature_template_locale l ON l.entry = ct.entry AND l.locale = 'deDE'
          WHERE gec.eventEntry IN (?, ?)
          GROUP BY weg, ct.entry, c.map ORDER BY weg, anzahl DESC, name LIMIT ${MAX_ZEILEN}`, [id, -id]),
      q(`SELECT geg.eventEntry < 0 AS weg, gt.entry, COALESCE(NULLIF(l.name, ''), gt.name) AS name, gt.name AS original,
                g.map, COUNT(*) AS anzahl
           FROM game_event_gameobject geg
           JOIN gameobject g ON g.guid = geg.guid
           JOIN gameobject_template gt ON gt.entry = g.id
           LEFT JOIN gameobject_template_locale l ON l.entry = gt.entry AND l.locale = 'deDE'
          WHERE geg.eventEntry IN (?, ?)
          GROUP BY weg, gt.entry, g.map ORDER BY weg, anzahl DESC, name LIMIT ${MAX_ZEILEN}`, [id, -id]),
      // Quests: saisonal (nur in dieser Zeit annehmbar) und solche, die ein NPC/Objekt nur während des Ereignisses vergibt
      q(`SELECT x.quest, MAX(x.saisonal) AS saisonal, GROUP_CONCAT(DISTINCT x.geber SEPARATOR ', ') AS geber,
                COALESCE(NULLIF(l.Title, ''), qt.LogTitle) AS name, qt.LogTitle AS original, qt.QuestLevel AS stufe, qt.MinLevel AS ab
           FROM (
             SELECT questId AS quest, 1 AS saisonal, NULL AS geber FROM game_event_seasonal_questrelation WHERE eventEntry = ?
             UNION ALL
             SELECT gq.quest, 0, COALESCE(NULLIF(cl.Name, ''), ct.name) FROM game_event_creature_quest gq
               JOIN creature_template ct ON ct.entry = gq.id
               LEFT JOIN creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE' WHERE gq.eventEntry = ?
             UNION ALL
             SELECT gq.quest, 0, COALESCE(NULLIF(gl.name, ''), gt.name) FROM game_event_gameobject_quest gq
               JOIN gameobject_template gt ON gt.entry = gq.id
               LEFT JOIN gameobject_template_locale gl ON gl.entry = gt.entry AND gl.locale = 'deDE' WHERE gq.eventEntry = ?
           ) x
           JOIN quest_template qt ON qt.ID = x.quest
           LEFT JOIN quest_template_locale l ON l.ID = qt.ID AND l.locale = 'deDE'
          GROUP BY x.quest ORDER BY stufe, name LIMIT ${MAX_ZEILEN}`, [id, id, id]),
      q(`SELECT COALESCE(NULLIF(cl.Name, ''), ct.name) AS haendler, it.entry AS item, COALESCE(NULLIF(il.Name, ''), it.name) AS name,
                it.name AS original, it.Quality AS qualitaet, v.maxcount, v.ExtendedCost AS sonderpreis
           FROM game_event_npc_vendor v
           JOIN creature c ON c.guid = v.guid
           JOIN creature_template ct ON ct.entry = c.id
           LEFT JOIN creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
           JOIN item_template it ON it.entry = v.item
           LEFT JOIN item_template_locale il ON il.ID = it.entry AND il.locale = 'deDE'
          WHERE v.eventEntry = ? ORDER BY haendler, v.slot, name LIMIT ${MAX_ZEILEN}`),
      q(`SELECT COALESCE(NULLIF(cl.Name, ''), ct.name) AS name, c.map, f.npcflag
           FROM game_event_npcflag f
           JOIN creature c ON c.guid = f.guid
           JOIN creature_template ct ON ct.entry = c.id
           LEFT JOIN creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
          WHERE f.eventEntry = ?`),
      q('SELECT bgflag FROM game_event_battleground_holiday WHERE eventEntry = ?'),
      q(`SELECT p.pool_entry AS pool, pt.description, pt.max_limit FROM game_event_pool p
           LEFT JOIN pool_template pt ON pt.entry = p.pool_entry WHERE p.eventEntry = ?`),
      q('SELECT ge.eventEntry AS id, ge.description FROM game_event_prerequisite p JOIN game_event ge ON ge.eventEntry = p.prerequisite_event WHERE p.eventEntry = ?'),
      q('SELECT ge.eventEntry AS id, ge.description FROM game_event_prerequisite p JOIN game_event ge ON ge.eventEntry = p.eventEntry WHERE p.prerequisite_event = ?'),
      q('SELECT season FROM game_event_arena_seasons WHERE eventEntry = ?'),
      q('SELECT condition_id AS nr, req_num AS ziel, description FROM game_event_condition WHERE eventEntry = ?'),
    ]);
    // Zählungen ohne LIMIT, damit die Seite sagen kann, ob gekürzt wurde
    const [[zahl]] = await worldPool.query(
      `SELECT (SELECT COUNT(*) FROM game_event_creature WHERE eventEntry = ?) AS kreaturen,
              (SELECT COUNT(*) FROM game_event_creature WHERE eventEntry = ?) AS kreaturen_weg,
              (SELECT COUNT(*) FROM game_event_gameobject WHERE eventEntry = ?) AS objekte,
              (SELECT COUNT(*) FROM game_event_gameobject WHERE eventEntry = ?) AS objekte_weg`, [id, -id, id, -id]);

    let info_text = null; let aktiv = null; let fehler = null;
    try {
      info_text = (await soap(`event info ${id}`)).trim();
      aktiv = [...(await soap('event activelist')).matchAll(/^\s*(\d+)\s*-/gm)].some((m) => Number(m[1]) === id);
    } catch (e) { fehler = e.message; }

    // Termine: Kalender aus game_event, Feiertage aus .event info (Start/Häufigkeit/Länge rechnet der Worldserver aus holidays_dbc)
    let termine = naechsteTermine(r.start_ms, r.end_ms, Number(r.occurence), Number(r.length));
    let wechsel_text = null;
    if (Number(r.holiday) > 0 && info_text) {
      // Zeiten kommen als Serverzeit (Europe/Berlin). Der Worldserver addiert den Takt in echter Zeit, über die
      // Sommerzeit-Umstellung hinweg wird aus 00:00 also 23:00 – deshalb in Epoch-ms rechnen und erst zur Anzeige zurück.
      const s = /Start:\s*(\d{4}-\d\d-\d\d \d\d:\d\d)/.exec(info_text);
      const e = /Ende:\s*(\d{4}-\d\d-\d\d \d\d:\d\d)/.exec(info_text);
      const takt = minuten(/Häufigkeit:\s*(\S+)/.exec(info_text)?.[1]);
      const laenge = minuten(/Länge:\s*(\S+)/.exec(info_text)?.[1]);
      const fmt = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
      const txt = (t) => fmt.format(new Date(t));
      const ms = (x) => {   // Berliner Wanduhrzeit → Epoch
        const roh = Date.parse(`${x.replace(' ', 'T')}:00Z`);
        const versatz = Date.parse(`${txt(roh).replace(' ', 'T')}:00Z`) - roh;
        return roh - versatz;
      };
      // Datum der Feiertage wechselt jedes Jahr (holidays_dbc) – bei jährlichem Takt nur den nächsten Termin zeigen
      const anzahl = takt >= 365 * 1440 ? 1 : 5;
      termine = [];
      if (s && takt > 0) {
        const jetzt = Date.now();
        const ende = e ? ms(e[1]) : Infinity;
        let t = ms(s[1]);
        if (t + laenge * 60000 < jetzt) t += Math.ceil((jetzt - laenge * 60000 - t) / (takt * 60000)) * takt * 60000;
        for (; t < ende && termine.length < anzahl; t += takt * 60000) termine.push({ beginn_text: txt(t), ende_text: txt(t + laenge * 60000) });
      }
      wechsel_text = /Statuswechsel:\s*(\d{4}-\d\d-\d\d \d\d:\d\d)/.exec(info_text)?.[1] || null;
    }

    let verlauf = [];
    try {
      [verlauf] = await dashPool.query(
        `SELECT username AS wer, action AS aktion, success AS ok, created_at AS wann FROM audit_logs
          WHERE action IN ('ereignis.start', 'ereignis.stopp') AND details IN (?, ?) ORDER BY created_at DESC LIMIT 20`,
        [`event start ${id}`, `event stop ${id}`]);
    } catch { /* audit_logs fehlt */ }

    // Protokoll: die letzten Läufe und Kennzahlen, dazu „normal online“ als Vergleich
    let statistik = null;
    try {
      await ereignislauf.ensureTable();
      const [laeufe] = await dashPool.query(
        `SELECT UNIX_TIMESTAMP(beginn) * 1000 AS beginn, UNIX_TIMESTAMP(ende) * 1000 AS ende, beginn_genau, ende_grund, von,
                TIMESTAMPDIFF(MINUTE, beginn, COALESCE(ende, NOW())) AS minuten, proben,
                spieler_summe / NULLIF(proben, 0) AS spieler_schnitt, spieler_max,
                bots_summe / NULLIF(proben, 0) AS bots_schnitt, bots_max, quest_spieler, quest_bots
           FROM sw_ereignis_lauf WHERE ereignis = ? ORDER BY beginn DESC LIMIT 25`, [id]);
      const [[summe]] = await dashPool.query(
        `SELECT COUNT(*) AS laeufe, SUM(TIMESTAMPDIFF(MINUTE, beginn, COALESCE(ende, NOW()))) AS minuten,
                SUM(spieler_summe) / NULLIF(SUM(proben), 0) AS spieler_schnitt, MAX(spieler_max) AS spieler_max,
                SUM(bots_summe) / NULLIF(SUM(proben), 0) AS bots_schnitt,
                MAX(quest_spieler) AS quest_spieler, MAX(quest_bots) AS quest_bots,
                SUM(von IS NOT NULL) AS von_hand, UNIX_TIMESTAMP(MIN(beginn)) * 1000 AS erster
           FROM sw_ereignis_lauf WHERE ereignis = ? AND beginn >= NOW() - INTERVAL 365 DAY`, [id]);
      const [[normal]] = await dashPool.query(
        `SELECT SUM(spieler_summe) / NULLIF(SUM(proben), 0) AS spieler, SUM(bots_summe) / NULLIF(SUM(proben), 0) AS bots,
                UNIX_TIMESTAMP(MIN(stunde)) * 1000 AS seit
           FROM sw_ereignis_online WHERE stunde >= NOW() - INTERVAL 365 DAY`);
      const [[seit]] = await dashPool.query('SELECT UNIX_TIMESTAMP(MIN(beginn)) * 1000 AS t FROM sw_ereignis_lauf');
      const n = (x) => (x == null ? null : Number(x));
      statistik = {
        protokoll_seit: n(seit.t),
        jahr: Object.fromEntries(Object.entries(summe).map(([k, v]) => [k, n(v)])),
        normal: { spieler: n(normal.spieler), bots: n(normal.bots), seit: n(normal.seit) },
        laeufe: laeufe.map((l) => Object.fromEntries(Object.entries(l).map(([k, v]) => [k, k === 'ende_grund' || k === 'von' ? v : n(v)]))),
      };
    } catch { /* Tabelle fehlt */ }

    const mitKarte = (rows) => rows.map((x) => ({ ...x, weg: Boolean(Number(x.weg)), anzahl: Number(x.anzahl), karte: karte(x.map) }));
    const bgflag = bg.reduce((a, x) => a | Number(x.bgflag), 0);
    res.json({
      id, name: DE[id] || r.description, original: r.description, erw: ERW[id] || null, beschreibung: TEXTE[id] || null,
      art: art(r, info_text ? info(info_text) : null), aktiv, fehler,
      roh: { start_ms: r.start_ms, end_ms: r.end_ms, takt_min: Number(r.occurence), dauer_min: Number(r.length),
        holiday: Number(r.holiday), world_event: Number(r.world_event), announce: Number(r.announce) },
      termine, wechsel_text, info_text,
      zahl: Object.fromEntries(Object.entries(zahl).map(([k, v]) => [k, Number(v)])),
      kreaturen: mitKarte(kreaturen), objekte: mitKarte(objekte),
      quests: quests.map((x) => ({ ...x, saisonal: Boolean(Number(x.saisonal)) })),
      haendler,
      flags: flags.map((x) => ({ name: x.name, karte: karte(x.map), funktionen: NPCFLAG.filter(([b]) => x.npcflag & b).map(([, n]) => n) })),
      schlachtfelder: Object.entries(BG).filter(([b]) => bgflag & (1 << Number(b))).map(([, n]) => n),
      pools, vorher, nachher, arena: arena.map((x) => x.season), bedingungen, verlauf, statistik,
    });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

module.exports = router;
