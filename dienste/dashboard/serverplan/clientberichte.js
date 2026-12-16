// Seite "Client-Berichte" (SW-216): Logs, Abstürze und Systemangaben der Spiel-Clients. Gesammelt und ausgewertet
// wird in WordPress (dienste/cms/features/clientberichte.php, Ablage /srv/clientberichte nur im CMS-Container).
// Diese Route reicht nur weiter: GET /wp-json/sw/v1/clientberichte mit dem Schlüssel aus <Auftragsordner>/.erweiterung-token.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';

function token() {
  try { return fs.readFileSync(path.join(DIR, '.erweiterung-token'), 'utf8').trim(); } catch { return ''; }
}

async function wp(params) {
  const t = token();
  if (!t) throw Object.assign(new Error('Schlüssel fehlt (Auftragsordner eingehängt?)'), { status: 503 });
  return fetch(`${WP}/wp-json/sw/v1/clientberichte?${new URLSearchParams(params)}`, {
    headers: { 'X-SW-Token': t },
    signal: AbortSignal.timeout(60000),
  });
}

async function json(res, params) {
  try {
    const r = await wp(params);
    let j = null;
    try { j = await r.json(); } catch { /* kein JSON */ }
    if (r.status === 404 && !j?.fehler) return res.status(404).json({ error: 'Die Funktion „clientberichte“ ist auf der Website aus oder noch nicht eingespielt.' });
    if (!r.ok || !j?.ok) return res.status(r.status >= 400 ? r.status : 502).json({ error: j?.fehler || j?.message || `Website antwortet ${r.status}` });
    res.json(j);
  } catch (e) {
    res.status(e.status || 502).json({ error: `Website nicht erreichbar: ${e.message}` });
  }
}

router.get('/', requireGMLevel(3), (req, res) => json(res, { tage: String(parseInt(req.query.tage, 10) || 30) }));
router.get('/bericht/:id', requireGMLevel(3), (req, res) => json(res, { bericht: String(parseInt(req.params.id, 10) || 0) }));

// Datei durchreichen (Text inline, sonst Download). Das Frontend holt sie per fetch mit Anmeldung und zeigt/speichert sie.
router.get('/datei/:id', requireGMLevel(3), async (req, res) => {
  try {
    const p = { datei: String(parseInt(req.params.id, 10) || 0) };
    if (req.query.laden) p.laden = '1';
    const r = await wp(p);
    if (!r.ok) return res.status(r.status).json({ error: `Website antwortet ${r.status}` });
    for (const k of ['content-type', 'content-disposition', 'content-length']) if (r.headers.get(k)) res.setHeader(k, r.headers.get(k));
    res.setHeader('Cache-Control', 'no-store');
    res.send(Buffer.from(await r.arrayBuffer()));
  } catch (e) {
    res.status(e.status || 502).json({ error: `Website nicht erreichbar: ${e.message}` });
  }
});

// KI zum Bericht fragen: reicht {bericht, analyse, verlauf, frage} an die Website weiter (OpenRouter-Aufruf dort)
router.post('/ki', requireGMLevel(3), async (req, res) => {
  const t = token();
  if (!t) return res.status(503).json({ error: 'Schlüssel fehlt (Auftragsordner eingehängt?)' });
  try {
    const r = await fetch(`${WP}/wp-json/sw/v1/clientberichte/ki`, {
      method: 'POST',
      headers: { 'X-SW-Token': t, 'Content-Type': 'application/json' },
      body: JSON.stringify({
        bericht: parseInt(req.body?.bericht, 10) || 0,
        analyse: String(req.body?.analyse || '').slice(0, 12000),
        verlauf: Array.isArray(req.body?.verlauf) ? req.body.verlauf.slice(-10) : [],
        frage: String(req.body?.frage || '').slice(0, 2000),
        neu: req.body?.neu ? 1 : 0,
        nutzer: req.user?.username || 'verwaltung',
      }),
      signal: AbortSignal.timeout(200000),
    });
    let j = null;
    try { j = await r.json(); } catch { /* kein JSON */ }
    try { audit(req, 'clientberichte.ki', `Bericht ${req.body?.bericht}: ${j?.ok ? `${j.modell}, ${j.kosten} $` : (j?.fehler || r.status)}`); } catch { /* Audit optional */ }
    if (!r.ok || !j?.ok) return res.status(r.status >= 400 ? r.status : 502).json({ error: j?.fehler || `Website antwortet ${r.status}` });
    res.json(j);
  } catch (e) {
    res.status(502).json({ error: `KI nicht erreichbar: ${e.message}` });
  }
});

// Gruppe (Status/Notiz/behoben in), Ortsnotiz, Ticket anlegen, Automatik an/aus – alles in WordPress gespeichert
async function wpPost(pfad, daten) {
  const t = token();
  if (!t) throw Object.assign(new Error('Schlüssel fehlt (Auftragsordner eingehängt?)'), { status: 503 });
  const r = await fetch(`${WP}/wp-json/sw/v1/clientberichte/${pfad}`, {
    method: 'POST', headers: { 'X-SW-Token': t, 'Content-Type': 'application/json' }, body: JSON.stringify(daten), signal: AbortSignal.timeout(60000),
  });
  let j = null;
  try { j = await r.json(); } catch { /* kein JSON */ }
  if (!r.ok || !j?.ok) throw Object.assign(new Error(j?.fehler || `Website antwortet ${r.status}`), { status: r.status >= 400 ? r.status : 502 });
  return j;
}
for (const [pfad, felder] of [
  ['gruppe', ['schluessel', 'status', 'notiz', 'behoben_version']],
  ['ort', ['ort', 'notiz']],
  ['ticket', ['schluessel']],
  ['auto', ['an']],
]) {
  router.post(`/${pfad}`, requireGMLevel(3), async (req, res) => {
    const daten = { nutzer: req.user?.username || 'verwaltung' };
    for (const f of felder) if (req.body?.[f] !== undefined) daten[f] = req.body[f];
    try {
      const j = await wpPost(pfad, daten);
      try { audit(req, `clientberichte.${pfad}`, JSON.stringify(daten).slice(0, 300)); } catch { /* Audit optional */ }
      res.json(j);
    } catch (e) {
      res.status(e.status || 502).json({ error: e.message });
    }
  });
}

// Server-Seite zum Absturz (SW-219 Punkt 8): wo war der Charakter des Kontos – aus dem Ereignisverlauf der Live-Karte
// (sw_livemap_feed, ~24 h) oder ersatzweise aus der letzten Abmeldung –, was geschah davor, welche Kreaturen standen in der Nähe.
router.get('/server', requireGMLevel(3), async (req, res) => {
  const konto = String(req.query.konto || '').trim();
  const zeit = parseInt(req.query.zeit, 10) || 0;
  if (!konto || !zeit) return res.status(400).json({ error: 'Konto und Zeit fehlen' });
  try {
    const { authPool, charPool, worldPool } = require('../db');
    let dbc = null;
    try { dbc = require('../dbc'); } catch { /* ohne Namen */ }
    const [[acc]] = await authPool.query('SELECT id, username, last_login, last_ip FROM account WHERE username = ?', [konto.toUpperCase()]);
    if (!acc) return res.json({ konto: null, ort: null, ereignisse: [] });
    const name = (m, z) => ({ karte: dbc?.getMapName?.(m) || `Karte ${m}`, gebiet: dbc?.getAreaName?.(z) || `Gebiet ${z}` });
    // 1) Ereignisverlauf der Live-Karte (Anmeldung, Kämpfe, Tode … mit Ort; ca. 24 h vorgehalten)
    const [ev] = await charPool.query(
      `SELECT f.ts, f.type, f.name, f.level, f.map, f.zone, f.x, f.y, f.target_name, f.target_entry, f.value
         FROM sw_livemap_feed f JOIN characters c ON c.guid = f.guid
        WHERE c.account = ? AND f.ts BETWEEN ? AND ? ORDER BY f.ts DESC LIMIT 12`, [acc.id, Math.max(0, zeit - 1800), zeit + 120]);
    let pos = null;
    if (ev.length) {
      const nah = ev.find((x) => Number(x.ts) <= zeit + 5) || ev[ev.length - 1];
      pos = { quelle: 'Live-Karte', name: nah.name, stufe: nah.level, map: nah.map, x: nah.x, y: nah.y, ...name(nah.map, nah.zone), zeit: Number(nah.ts) };
    } else {
      // 2) Ersatz: letzte Abmeldung, wenn sie zum Absturz passt (beim Absturz trennt der Client, der Server speichert den Ort)
      const [chars] = await charPool.query(
        `SELECT name, level, map, zone, position_x x, position_y y, logout_time, ABS(CAST(logout_time AS SIGNED) - ?) abstand
           FROM characters WHERE account = ? ORDER BY abstand LIMIT 1`, [zeit, acc.id]);
      const c = chars[0];
      if (c && Number(c.abstand) <= 900) pos = { quelle: 'Abmeldung', name: c.name, stufe: c.level, map: c.map, x: c.x, y: c.y, ...name(c.map, c.zone), zeit: Number(c.logout_time) };
    }
    if (pos) {
      const [mobs] = await worldPool.query(
        `SELECT ct.entry, COALESCE(MAX(l.Name), ct.name) name, ROUND(SQRT(MIN(POW(c.position_x - ?, 2) + POW(c.position_y - ?, 2)))) dist, COUNT(DISTINCT c.guid) n
           FROM creature c JOIN creature_template ct ON ct.entry = c.id
           LEFT JOIN creature_template_locale l ON l.entry = ct.entry AND l.locale = 'deDE'
          WHERE c.map = ? AND c.position_x BETWEEN ? AND ? AND c.position_y BETWEEN ? AND ?
          GROUP BY ct.entry, ct.name ORDER BY dist LIMIT 20`,
        [pos.x, pos.y, pos.map, pos.x - 150, pos.x + 150, pos.y - 150, pos.y + 150]);
      pos.naehe = mobs.map((m) => ({ entry: m.entry, name: m.name, dist: Number(m.dist), n: Number(m.n) }));
      pos.x = Math.round(pos.x); pos.y = Math.round(pos.y);
    }
    const ereignisse = ev.map((x) => ({ zeit: Number(x.ts), art: x.type, name: x.name, stufe: x.level, ...name(x.map, x.zone),
      ziel: x.target_name || '', wert: x.value }));
    return res.json({ konto: { name: acc.username }, ort: pos, ereignisse });
  } catch (e) {
    res.status(500).json({ error: `Datenbank: ${e.message}` });
  }
});

module.exports = router;
