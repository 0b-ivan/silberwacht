// SW-594 (Epic SW-592): Schalter aus/beta/an und Baumeister – Regeln in docs/schalter.md.
// Die Welt (Kern-Patch 0015, SwSchalter) liest acore_auth.sw_schalter und sw_baumeister höchstens einmal je Minute;
// Änderungen hier wirken also spätestens nach einer Minute, ohne Neustart. Jede Änderung steht in sw_schalter_verlauf.
// Notbremse (SwSchalter.Notbremse in worldserver.conf) wird nur angezeigt – Konfiguration schreibt die Verwaltung nie.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { authPool } = require('../db');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
// SW-802: Erklärung je Schalter (serverplan/schalter-texte.js); fehlt ein Name dort, zeigt die Seite „noch nicht beschrieben“
const TEXTE = (() => { try { return require('./schalter-texte'); } catch { return {}; } })();
// SW-806: Themen der Seite (System + Neuerungen + Website-Funktionen beisammen)
const THEMEN = (() => { try { return require('./schalter-themen'); } catch { return []; } })();
const SYSTEME = (() => { try { return require('./schalter-systeme'); } catch { return {}; } })();   // Erklärung je Bot-System
const STUFEN = ['aus', 'beta', 'an'];
const NAME = /^[a-z0-9-]{1,64}$/;
// Laufzeit-Spiegel (womit die Welt gestartet ist, SW-296), sonst die Repo-Datei
const WORLD_CONF = [
  path.join(process.env.SW_LAUFZEIT_CONFIGS || '/sw/logs/laufzeit-configs', 'worldserver.conf'),
  path.join(process.env.CONFIG_PATH || '/configs', 'worldserver.conf'),
];

// gleiche Tabellen wie SwSchalter.cpp (die Welt legt sie auch an – wer zuerst kommt)
async function tabellen() {
  await authPool.query(`CREATE TABLE IF NOT EXISTS sw_schalter (
    name VARCHAR(64) NOT NULL PRIMARY KEY,
    stufe ENUM('aus','beta','an') NOT NULL DEFAULT 'aus',
    bot_anteil TINYINT UNSIGNED NOT NULL DEFAULT 10,
    ticket VARCHAR(16) NOT NULL DEFAULT '',
    beschreibung VARCHAR(255) NOT NULL DEFAULT '',
    von VARCHAR(40) NOT NULL DEFAULT '',
    angelegt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    geaendert TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    an_seit TIMESTAMP NULL DEFAULT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
  await authPool.query(`CREATE TABLE IF NOT EXISTS sw_baumeister (
    konto INT UNSIGNED NOT NULL PRIMARY KEY,
    seit TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    von VARCHAR(40) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
  await authPool.query(`CREATE TABLE IF NOT EXISTS sw_schalter_verlauf (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(64) NOT NULL,
    alt VARCHAR(16) NOT NULL DEFAULT '',
    neu VARCHAR(16) NOT NULL DEFAULT '',
    von VARCHAR(40) NOT NULL DEFAULT '',
    zeit TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY name (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
}

// SW-806: Schalter, die nur die Website abfragt (zeitung-gassen, stich-erkennung, fragt-cain), legt niemand von selbst an –
// ohne Zeile fehlten sie auf der Seite. Darum legt die Verwaltung jeden beschriebenen Schalter als „aus“ an (fehlt die Zeile,
// gilt ohnehin „aus“, es ändert sich also nichts) und trägt ein leeres Ticket aus der Beschreibung nach. Einmal je Start.
let angelegt = false;
async function bekannteAnlegen() {
  if (angelegt) return;
  for (const [name, i] of Object.entries(TEXTE)) {
    if (!NAME.test(name)) continue;
    const ticket = (i.tickets || [])[0] || '';
    await authPool.query("INSERT IGNORE INTO sw_schalter (name, stufe, ticket, von) VALUES (?, 'aus', ?, 'Verwaltung (bekannt)')", [name, ticket]);
    if (ticket) await authPool.query("UPDATE sw_schalter SET ticket = ? WHERE name = ? AND ticket = ''", [ticket, name]);
  }
  angelegt = true;
}

function notbremse() {
  for (const f of WORLD_CONF) {
    let t;
    try { t = fs.readFileSync(f, 'utf8'); } catch { continue; }
    const m = t.match(/^\s*SwSchalter\.Notbremse\s*=\s*"?(\d)/m);
    return m ? m[1] === '1' : false;
  }
  return null;   // keine Datei lesbar: unbekannt
}

const wer = (req) => `${req.user?.username || '?'} (Verwaltung)`.slice(0, 40);

// GET /api/schalter – Schalter, Verlauf (letzte 50), Baumeister
router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    await tabellen();
    await bekannteAnlegen();
    const [schalter] = await authPool.query(`SELECT name, stufe, bot_anteil, ticket, beschreibung, von,
      UNIX_TIMESTAMP(angelegt) AS angelegt, UNIX_TIMESTAMP(geaendert) AS geaendert, UNIX_TIMESTAMP(an_seit) AS an_seit,
      IF(an_seit IS NOT NULL AND an_seit < NOW() - INTERVAL 14 DAY, 1, 0) AS aufraeumen
      FROM sw_schalter ORDER BY FIELD(stufe, 'beta', 'an', 'aus'), name`);
    const [verlauf] = await authPool.query(`SELECT name, alt, neu, von, UNIX_TIMESTAMP(zeit) AS zeit
      FROM sw_schalter_verlauf ORDER BY id DESC LIMIT 50`);
    const [baumeister] = await authPool.query(`SELECT b.konto, a.username, b.von, UNIX_TIMESTAMP(b.seit) AS seit
      FROM sw_baumeister b LEFT JOIN account a ON a.id = b.konto ORDER BY b.seit DESC`);
    for (const s of schalter) s.info = TEXTE[s.name] || null;
    res.json({ schalter, verlauf, baumeister, notbremse: notbremse(), themen: THEMEN, systeme: SYSTEME });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// PUT /api/schalter { name, stufe?, bot_anteil?, ticket?, beschreibung? }
router.put('/', requireGMLevel(3), async (req, res) => {
  const { name, stufe, bot_anteil: anteil, ticket, beschreibung } = req.body || {};
  if (!NAME.test(name || '')) return res.status(400).json({ error: 'Name: klein, Ziffern und Bindestrich (bis 64 Zeichen)' });
  if (stufe !== undefined && !STUFEN.includes(stufe)) return res.status(400).json({ error: 'Stufe: aus, beta oder an' });
  if (anteil !== undefined && !(Number.isInteger(Number(anteil)) && anteil >= 0 && anteil <= 100)) {
    return res.status(400).json({ error: 'Bot-Anteil: ganze Zahl von 0 bis 100' });
  }
  if (ticket !== undefined && !/^(SW-\d{1,6})?$/.test(ticket)) return res.status(400).json({ error: 'Ticket: SW-123 oder leer' });
  try {
    await tabellen();
    const [[vorher]] = await authPool.query('SELECT stufe FROM sw_schalter WHERE name = ?', [name]);
    await authPool.query("INSERT IGNORE INTO sw_schalter (name, von) VALUES (?, ?)", [name, wer(req)]);
    const set = [], werte = [];
    if (stufe !== undefined) {
      set.push("stufe = ?", "an_seit = IF(? = 'an', IFNULL(an_seit, NOW()), NULL)");
      werte.push(stufe, stufe);
    }
    if (anteil !== undefined) { set.push('bot_anteil = ?'); werte.push(Number(anteil)); }
    if (ticket !== undefined) { set.push('ticket = ?'); werte.push(ticket); }
    if (beschreibung !== undefined) { set.push('beschreibung = ?'); werte.push(String(beschreibung).slice(0, 255)); }
    set.push('von = ?'); werte.push(wer(req));
    await authPool.query(`UPDATE sw_schalter SET ${set.join(', ')} WHERE name = ?`, [...werte, name]);
    const alt = vorher ? vorher.stufe : 'neu';
    if (stufe !== undefined && stufe !== alt) {
      await authPool.query('INSERT INTO sw_schalter_verlauf (name, alt, neu, von) VALUES (?, ?, ?, ?)', [name, alt, stufe, wer(req)]);
    }
    audit(req, 'schalter.setzen', `${name}${stufe ? ` ${alt}→${stufe}` : ''}${anteil !== undefined ? ` bots=${anteil}` : ''}`);
    res.json({ success: true });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// POST /api/schalter/baumeister { konto (Name oder Nummer), dabei }
router.post('/baumeister', requireGMLevel(3), async (req, res) => {
  const { konto, dabei } = req.body || {};
  try {
    await tabellen();
    const k = String(konto || '').trim();
    const [[a]] = await authPool.query(/^\d+$/.test(k) ? 'SELECT id, username FROM account WHERE id = ?'
      : 'SELECT id, username FROM account WHERE username = ?', [/^\d+$/.test(k) ? Number(k) : k.toUpperCase()]);
    if (!a) {
      // Verwaistes Konto (z. B. nach dem Werkzustand gelöscht): Entfernen per Nummer geht trotzdem
      if (!dabei && /^\d+$/.test(k)) {
        const [r] = await authPool.query('DELETE FROM sw_baumeister WHERE konto = ?', [Number(k)]);
        if (r.affectedRows) {
          audit(req, 'baumeister.raus', `? (${k}, Konto fehlt)`);
          return res.json({ success: true, konto: Number(k), username: null });
        }
      }
      return res.status(404).json({ error: `Konto ${k} nicht gefunden` });
    }
    if (dabei) await authPool.query('INSERT IGNORE INTO sw_baumeister (konto, von) VALUES (?, ?)', [a.id, wer(req)]);
    else await authPool.query('DELETE FROM sw_baumeister WHERE konto = ?', [a.id]);
    audit(req, dabei ? 'baumeister.rein' : 'baumeister.raus', `${a.username} (${a.id})`);
    res.json({ success: true, konto: a.id, username: a.username });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// SW-804: Schalter der Website (Bot-Systeme, Funktionen aus/vorschau/an) – früher wp-admin → Schalter. Ausgeführt wird in
// WordPress (dienste/cms/sw-features.php, REST sw/v1/schalter); diese Route reicht nur weiter, mit dem Schlüssel aus
// <Auftragsordner>/.erweiterung-token wie beim Erweiterungswechsel.
const NP_DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';
async function website(method, body) {
  let t = '';
  try { t = fs.readFileSync(path.join(NP_DIR, '.erweiterung-token'), 'utf8').trim(); } catch { /* fehlt */ }
  if (!t) throw Object.assign(new Error('Schlüssel fehlt (Auftragsordner eingehängt?)'), { status: 503 });
  const r = await fetch(`${WP}/wp-json/sw/v1/schalter`, {
    method, headers: { 'X-SW-Token': t, 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined, signal: AbortSignal.timeout(30000),
  });
  let j = null;
  try { j = await r.json(); } catch { /* kein JSON */ }
  if (!r.ok) throw Object.assign(new Error(j?.text || j?.message || `Website antwortet ${r.status}`), { status: r.status === 400 ? 400 : 502 });
  return j;
}

// GET /api/schalter/website – Bot-Systeme und Funktionen der Website
router.get('/website', requireGMLevel(3), async (req, res) => {
  try { res.json(await website('GET')); } catch (e) { res.status(e.status || 502).json({ error: `Website: ${e.message}` }); }
});

// POST /api/schalter/website { art: systeme|funktion|extra, … }
router.post('/website', requireGMLevel(3), async (req, res) => {
  const b = req.body || {};
  if (!['systeme', 'funktion', 'extra'].includes(b.art)) return res.status(400).json({ error: 'Unbekannte Art' });
  try {
    const j = await website('POST', { ...b, nutzer: req.user?.username || 'verwaltung' });
    const was = b.art === 'systeme' ? Object.entries(b.an || {}).map(([k, v]) => `${k}=${v ? 'an' : 'aus'}`).join(' ')
      : b.art === 'funktion' ? `${b.slug} → ${b.stand}` : `${b.name}=${b.an ? 'an' : 'aus'}`;
    try { audit(req, `website.${b.art}`, was); } catch { /* Audit optional */ }
    res.json(j);
  } catch (e) { res.status(e.status || 502).json({ error: `Website: ${e.message}` }); }
});

module.exports = router;
