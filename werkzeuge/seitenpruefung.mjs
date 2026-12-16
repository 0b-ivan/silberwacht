#!/usr/bin/env node
// Seitenprüfung: öffnet die Website in echtem Chrome (headless), folgt den Links und meldet je Seite jede fehlgeschlagene Anfrage (HTTP ≥ 400,
// Verbindungsfehler) und jeden Konsolenfehler – genau das, was man sonst erst in der Browser-Konsole sieht. Nur Node (≥ 22), kein Zusatzpaket.
//   node werkzeuge/seitenpruefung.mjs [Adresse] [--max=40] [--pfad=/karte/ --pfad=/zeitung/]      Exit 1, wenn etwas gefunden wurde
//   --cookie=NAME=WERT   als angemeldeter Nutzer prüfen (Anmelde-Cookie, z. B. aus `wp eval` mit wp_generate_auth_cookie)
//   --klick=SELEKTOR     vor dem Bildschirmfoto auf dieses Element klicken (z. B. ein Fenster öffnen), 2 s warten
//   --bild=datei.png     (nur mit genau einem --pfad) Bildschirmfoto der Seite ablegen, --breite=1900 --hoehe=1100
// Ohne --cookie: Gast-Sicht. Chrome: Umgebungsvariable CHROME (Vorgabe: macOS-Chrome, sonst google-chrome/chromium im PATH).
import { spawn } from 'node:child_process';
import { mkdtempSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const arg = process.argv.slice(2);
const BASIS = (arg.find((a) => !a.startsWith('--')) || 'http://127.0.0.1').replace(/\/$/, '');
const MAX = Number((arg.find((a) => a.startsWith('--max=')) || '--max=40').slice(6));
const PFADE = arg.filter((a) => a.startsWith('--pfad=')).map((a) => a.slice(7));
const COOKIE = (arg.find((a) => a.startsWith('--cookie=')) || '').slice(9), BILD = (arg.find((a) => a.startsWith('--bild=')) || '').slice(7);
const KLICK = (arg.find((a) => a.startsWith('--klick=')) || '').slice(8);
const BREITE = Number((arg.find((a) => a.startsWith('--breite=')) || '--breite=1900').slice(9)), HOEHE = Number((arg.find((a) => a.startsWith('--hoehe=')) || '--hoehe=1100').slice(8));
const PORT = 9333, WARTEN = 3500;
const CHROME = process.env.CHROME || ['/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/usr/bin/google-chrome', '/usr/bin/chromium'].find(existsSync) || 'google-chrome';
const schlaf = (ms) => new Promise((r) => setTimeout(r, ms));

const chrome = spawn(CHROME, ['--headless=new', '--disable-gpu', `--remote-debugging-port=${PORT}`, `--user-data-dir=${mkdtempSync(join(tmpdir(), 'swprf-'))}`, '--no-first-run', 'about:blank'], { stdio: 'ignore' });
process.on('exit', () => chrome.kill());
for (let i = 0; i < 50; i++) { try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await schlaf(200); } }

async function seite(url) {
  const tab = await (await fetch(`http://127.0.0.1:${PORT}/json/new?${encodeURIComponent(url)}`, { method: 'PUT' })).json();
  const ws = new WebSocket(tab.webSocketDebuggerUrl); await new Promise((r) => (ws.onopen = r));
  let n = 0; const warte = new Map(); const funde = []; const urls = new Map();
  const senden = (method, params = {}) => new Promise((r) => { const id = ++n; warte.set(id, r); ws.send(JSON.stringify({ id, method, params })); });
  ws.onmessage = (e) => {
    const m = JSON.parse(e.data);
    if (m.id && warte.has(m.id)) return warte.get(m.id)(m.result);
    const p = m.params || {};
    if (m.method === 'Network.requestWillBeSent') urls.set(p.requestId, p.request.url);
    else if (m.method === 'Network.responseReceived' && p.response.status >= 400) funde.push(`HTTP ${p.response.status}  ${p.response.url}`);
    else if (m.method === 'Network.loadingFailed' && !p.canceled) funde.push(`Anfrage fehlgeschlagen (${p.errorText})  ${urls.get(p.requestId) || ''}`);
    else if (m.method === 'Runtime.exceptionThrown') funde.push(`Skriptfehler  ${p.exceptionDetails.exception?.description?.split('\n')[0] || p.exceptionDetails.text}`);
    else if (m.method === 'Runtime.consoleAPICalled' && p.type === 'error') funde.push(`Konsole  ${p.args.map((a) => a.value ?? a.description ?? '').join(' ').slice(0, 200)}`);
  };
  await senden('Network.enable'); await senden('Runtime.enable'); await senden('Page.enable');
  if (COOKIE) { const [name, ...w] = COOKIE.split('='); await senden('Network.setCookie', { name, value: w.join('='), url: BASIS + '/' }); }
  await senden('Emulation.setDeviceMetricsOverride', { width: BREITE, height: HOEHE, deviceScaleFactor: 1, mobile: false });
  await senden('Page.navigate', { url }); await schlaf(WARTEN);
  if (KLICK) { await senden('Runtime.evaluate', { expression: `document.querySelector(${JSON.stringify(KLICK)})?.click()` }); await schlaf(2500); }
  if (BILD) { const b = await senden('Page.captureScreenshot', { format: 'png' }); (await import('node:fs')).writeFileSync(BILD, Buffer.from(b.data, 'base64')); }
  const r = await senden('Runtime.evaluate', { expression: 'JSON.stringify([...document.querySelectorAll("a[href]")].map((a) => a.href))', returnByValue: true });
  ws.close(); await fetch(`http://127.0.0.1:${PORT}/json/close/${tab.id}`);
  return { funde, links: JSON.parse(r?.result?.value || '[]') };
}

const warteschlange = PFADE.length ? PFADE.map((p) => BASIS + p) : [BASIS + '/', BASIS + '/entdecken/'];
const gesehen = new Set(), bericht = new Map(); const alle = new Map();
while (warteschlange.length && gesehen.size < MAX) {
  const url = warteschlange.shift(); if (gesehen.has(url)) continue; gesehen.add(url);
  const { funde, links } = await seite(url);
  for (const f of funde) { const k = f.replace(/\?.*$/, ''); alle.set(k, (alle.get(k) || 0) + 1); }
  if (funde.length) bericht.set(url.replace(BASIS, '') || '/', [...new Set(funde)]);
  console.log(`${funde.length ? '✗' : '✓'} ${url.replace(BASIS, '') || '/'}${funde.length ? '  (' + funde.length + ')' : ''}`);
  if (!PFADE.length) for (const l of links) {
    try { const u = new URL(l); u.hash = ''; u.search = '';
      if (u.origin === BASIS && !/^\/(wp-admin|wp-login|wp-json|wp-content|zam|zam3d|kacheln|stream|_wartung|verwaltung|karte-app|schankraum)/.test(u.pathname) && !gesehen.has(u.href)) warteschlange.push(u.href); } catch {}
  }
}
console.log(`\n${gesehen.size} Seiten geprüft, ${bericht.size} mit Fehlern.`);
if (alle.size) {   // nach Herkunft gruppiert: Art + Ordner der Adresse (Dateinamen und Zahlen zusammengefasst)
  const gruppen = new Map();
  for (const [k, c] of alle) { const art = k.split('  ')[0], url = k.split('  ')[1] || ''; const ordner = url.replace(BASIS, '').replace(/\/[^/]*$/, '/…').replace(/\/\d+/g, '/N'); const g = art + '  ' + ordner;
    gruppen.set(g, (gruppen.get(g) || [0, url]).map((v, i) => (i ? v : v + c))); }
  console.log('\nFunde nach Herkunft (Anzahl, Beispiel):'); [...gruppen].sort((a, b) => b[1][0] - a[1][0]).slice(0, 25).forEach(([g, [c, bsp]]) => console.log(`${String(c).padStart(5)}×  ${g}\n         z. B. ${bsp.replace(BASIS, '')}`)); }
chrome.kill(); process.exit(alle.size ? 1 : 0);
