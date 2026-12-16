// Seite "Erweiterungswechsel": Oberfläche für den Fahrplan Classic → TBC → WotLK. Ausgeführt wird in WordPress
// (dienste/cms/features/erweiterung.php: Takt, Neuigkeiten, Kurier, Invasion) und auf dem Host (werkzeuge/sw-erweiterung.sh
// über den Auftragsläufer). Diese Route reicht nur weiter: GET/POST an /wp-json/sw/v1/erweiterung mit dem Schlüssel aus
// <Auftragsordner>/.erweiterung-token (legt die Website an; der Ordner ist in beiden Containern eingehängt).
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');
const { worldPool } = require('../db');

const router = express.Router();
const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';
const AKTIONEN = ['planen', 'absagen', 'pruefen', 'sonder', 'sicherung_neu', 'jetzt', 'zurueck', 'auto'];

function token() {
  try { return fs.readFileSync(path.join(DIR, '.erweiterung-token'), 'utf8').trim(); } catch { return ''; }
}

async function wp(method, body) {
  const t = token();
  if (!t) throw Object.assign(new Error('Schlüssel fehlt – die Website legt ihn beim ersten Aufruf an (Auftragsordner eingehängt?)'), { status: 503 });
  const r = await fetch(`${WP}/wp-json/sw/v1/erweiterung`, {
    method,
    headers: { 'X-SW-Token': t, 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(60000),
  });
  let j = null;
  try { j = await r.json(); } catch { /* kein JSON */ }
  if (!r.ok && !(j && 'text' in j)) throw Object.assign(new Error(`Website antwortet ${r.status}`), { status: 502 });
  return { status: r.status, j };
}

router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    const { j } = await wp('GET');
    res.json(j);
  } catch (e) {
    res.status(e.status || 502).json({ error: `Website nicht erreichbar: ${e.message}` });
  }
});

router.post('/aktion', requireGMLevel(3), async (req, res) => {
  const aktion = String(req.body?.aktion || '');
  if (!AKTIONEN.includes(aktion)) return res.status(400).json({ error: 'Unbekannte Aktion' });
  const nutzer = req.user?.username || 'verwaltung';
  try {
    const { status, j } = await wp('POST', { ...req.body, aktion, nutzer });
    try { audit(req, `erweiterung.${aktion}`, `${req.body?.ziel ? ' ' + req.body.ziel : ''}${req.body?.name ? ' ' + req.body.name : ''}: ${j?.text || status}`); } catch { /* Audit optional */ }
    if (status >= 400 || !j?.ok) return res.status(400).json({ error: j?.text || `Fehler ${status}`, zustand: j?.zustand });
    res.json(j);
  } catch (e) {
    res.status(e.status || 502).json({ error: `Website nicht erreichbar: ${e.message}` });
  }
});


// Bot-Wissen zum Wechsel (SW-302): die Website darf acore_world nicht schreiben – sie liefert den Eintrag im Zustand
// (bots_wissen), die Verwaltung legt ihn in sw_wissen an (quelle 6) oder räumt ihn weg. Alle 5 Minuten, die Tabelle
// wird bei jedem Weltstart neu gebaut.
async function botsWissen() {
  try {
    const { j } = await wp('GET');
    const e = j && j.bots_wissen;
    if (!e) { await worldPool.query('DELETE FROM sw_wissen WHERE quelle = 6'); return; }
    const [[da]] = await worldPool.query('SELECT COUNT(*) AS n FROM sw_wissen WHERE quelle = 6 AND ref = ?', [e.ref]);
    if (Number(da.n)) return;
    await worldPool.query('DELETE FROM sw_wissen WHERE quelle = 6');
    await worldPool.query('INSERT INTO sw_wissen (quelle, ref, art, zone, titel, namen, text) VALUES (6, ?, 5, 0, ?, ?, ?)',
      [e.ref, String(e.titel).slice(0, 200), String(e.namen).slice(0, 1000), String(e.text)]);
  } catch { /* Website oder Tabelle gerade weg – nächster Lauf */ }
}
setTimeout(botsWissen, 60000);
setInterval(botsWissen, 5 * 60000);

module.exports = router;
