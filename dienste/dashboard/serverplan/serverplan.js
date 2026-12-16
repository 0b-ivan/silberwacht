// Seite "Neustart-Plan": Nachtneustart (nur wenn kein Spieler online) und geplante Wartung (Neustart, Herunterfahren,
// Wiederanfahren). Das Dashboard hat keinen Docker-Zugriff: es legt nur Einstellungen und Aufträge in acore_dashboard ab,
// ausgeführt werden sie auf dem Host von werkzeuge/sw-nachtneustart.sh (systemd sw-nachtneustart.timer, jede Minute).
// Alle Zeiten rechnet MySQL (Europe/Berlin) – der Dashboard-Container selbst läuft auf UTC.
const express = require('express');
const { requireGMLevel } = require('../middleware/auth');
const { dashPool } = require('../db');
const { audit } = require('../audit');

const router = express.Router();

const DEFAULTS = {
  nacht_an: '1', nacht_von: '02:30', nacht_bis: '05:00', nacht_max_bots: '150',
  nacht_countdown: '60', nacht_min_laufzeit: '6', nacht_aussetzen: '', nacht_letzte: '',
};
const BOT_PREFIX = (process.env.SW_NEUSTART_BOTPREFIX || 'RNDBOT').toUpperCase();
const CHAR_DB = process.env.CHARACTERS_DB || 'acore_characters';
const AUTH_DB = process.env.AUTH_DB || 'acore_auth';

let ready = null;
function ensureTables() {
  if (!ready) {
    ready = (async () => {
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_plan_settings (
        k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT ''
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_plan_auftrag (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        aktion ENUM('restart','shutdown','start') NOT NULL,
        zeit DATETIME NOT NULL,
        countdown INT UNSIGNED NOT NULL DEFAULT 300,
        grund VARCHAR(200) NOT NULL DEFAULT '',
        status ENUM('geplant','laeuft','erledigt','abgebrochen','fehler') NOT NULL DEFAULT 'geplant',
        meldung VARCHAR(255) NOT NULL DEFAULT '',
        erstellt_von VARCHAR(64) NOT NULL DEFAULT '',
        erstellt_am DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ausgefuehrt_am DATETIME NULL,
        KEY status_zeit (status, zeit)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_plan_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        zeit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        text VARCHAR(500) NOT NULL
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
    })().catch((e) => { ready = null; throw e; });
  }
  return ready;
}

async function getSettings() {
  const [rows] = await dashPool.query('SELECT k, v FROM sw_plan_settings');
  const s = { ...DEFAULTS };
  for (const r of rows) s[r.k] = r.v;
  return s;
}

async function setSettings(obj) {
  for (const [k, v] of Object.entries(obj)) {
    await dashPool.query('INSERT INTO sw_plan_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [k, String(v)]);
  }
}

// Datum der Nacht, die als Nächstes dran ist (bzw. gerade läuft) – wie im Host-Skript: Datum des Fensterbeginns
async function naechsteNacht(von, bis) {
  const [[r]] = await dashPool.query(
    `SELECT DATE_FORMAT(CASE
       WHEN TIME(?) <= TIME(?) THEN IF(CURTIME() < TIME(?), CURDATE(), CURDATE() + INTERVAL 1 DAY)
       WHEN CURTIME() < TIME(?) THEN CURDATE() - INTERVAL 1 DAY
       ELSE CURDATE() END, '%Y-%m-%d') AS d,
       DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS jetzt`,
    [von, bis, bis, bis]
  );
  return { nacht: r.d, jetzt: r.jetzt };
}

async function live() {
  const out = { spieler: null, bots: null, laufzeit_s: null };
  try {
    const [[r]] = await dashPool.query(
      `SELECT COALESCE(SUM(UPPER(a.username) NOT LIKE ?), 0) AS spieler, COALESCE(SUM(UPPER(a.username) LIKE ?), 0) AS bots
       FROM \`${CHAR_DB}\`.characters c JOIN \`${AUTH_DB}\`.account a ON a.id = c.account WHERE c.online = 1`,
      [`${BOT_PREFIX}%`, `${BOT_PREFIX}%`]
    );
    out.spieler = Number(r.spieler); out.bots = Number(r.bots);
  } catch { /* keine Rechte o. Ä. */ }
  try {
    const [[u]] = await dashPool.query(`SELECT UNIX_TIMESTAMP() - starttime AS s FROM \`${AUTH_DB}\`.uptime ORDER BY starttime DESC LIMIT 1`);
    if (u) out.laufzeit_s = Number(u.s);
  } catch { /* egal */ }
  return out;
}

const HHMM = /^([01]\d|2[0-3]):[0-5]\d$/;
const int = (v, min, max) => { const n = parseInt(v, 10); return Number.isFinite(n) && n >= min && n <= max ? n : null; };

router.use(requireGMLevel(3));
router.use(async (req, res, next) => {
  try { await ensureTables(); next(); } catch (err) { res.status(500).json({ error: `Tabellen: ${err.message}` }); }
});

// GET /api/serverplan – alles für die Seite
router.get('/', async (req, res) => {
  try {
    const s = await getSettings();
    const { nacht, jetzt } = await naechsteNacht(s.nacht_von, s.nacht_bis);
    const [auftraege] = await dashPool.query(
      `SELECT id, aktion, DATE_FORMAT(zeit, '%Y-%m-%d %H:%i') AS zeit, countdown, grund, status, meldung, erstellt_von,
              DATE_FORMAT(ausgefuehrt_am, '%Y-%m-%d %H:%i') AS ausgefuehrt_am
       FROM sw_plan_auftrag
       WHERE status IN ('geplant','laeuft') OR erstellt_am > NOW() - INTERVAL 14 DAY
       ORDER BY status IN ('geplant','laeuft') DESC, zeit DESC LIMIT 30`
    );
    const [log] = await dashPool.query(
      `SELECT DATE_FORMAT(zeit, '%Y-%m-%d %H:%i:%s') AS zeit, text FROM sw_plan_log ORDER BY id DESC LIMIT 60`
    );
    const [hb] = await dashPool.query(
      `SELECT v AS zeit, TIMESTAMPDIFF(SECOND, v, NOW()) AS alter_s FROM sw_plan_settings WHERE k = 'host_lebenszeichen'`
    );
    res.json({ settings: s, nacht, jetzt, auftraege, log, live: await live(), host: hb[0] || { zeit: null, alter_s: null } });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// PUT /api/serverplan/nacht – Nachtneustart ein/aus und Einstellungen
router.put('/nacht', async (req, res) => {
  const b = req.body || {};
  const upd = {};
  if (b.an !== undefined) upd.nacht_an = b.an ? '1' : '0';
  if (b.von !== undefined) { if (!HHMM.test(b.von)) return res.status(400).json({ error: 'Beginn als HH:MM' }); upd.nacht_von = b.von; }
  if (b.bis !== undefined) { if (!HHMM.test(b.bis)) return res.status(400).json({ error: 'Ende als HH:MM' }); upd.nacht_bis = b.bis; }
  if (b.von !== undefined && b.bis !== undefined && b.von === b.bis) return res.status(400).json({ error: 'Beginn und Ende sind gleich' });
  const nums = { max_bots: [0, 100000], countdown: [10, 3600], min_laufzeit: [0, 168] };
  for (const [k, [min, max]] of Object.entries(nums)) {
    if (b[k] === undefined) continue;
    const n = int(b[k], min, max);
    if (n === null) return res.status(400).json({ error: `${k}: ${min}–${max}` });
    upd[`nacht_${k}`] = n;
  }
  try {
    await setSettings(upd);
    audit(req, 'serverplan.nacht', Object.entries(upd).map(([k, v]) => `${k}=${v}`).join(' '));
    res.json({ settings: await getSettings() });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// POST /api/serverplan/aussetzen { an } – die nächste Nacht überspringen bzw. wieder freigeben
router.post('/aussetzen', async (req, res) => {
  try {
    const s = await getSettings();
    const { nacht } = await naechsteNacht(s.nacht_von, s.nacht_bis);
    await setSettings({ nacht_aussetzen: req.body?.an ? nacht : '' });
    audit(req, 'serverplan.aussetzen', req.body?.an ? `nacht=${nacht}` : 'aufgehoben');
    res.json({ settings: await getSettings(), nacht });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// POST /api/serverplan/auftrag { aktion, zeit: 'YYYY-MM-DDTHH:MM' | 'jetzt', countdown, grund }
router.post('/auftrag', async (req, res) => {
  const b = req.body || {};
  if (!['restart', 'shutdown', 'start'].includes(b.aktion)) return res.status(400).json({ error: 'Aktion: restart, shutdown oder start' });
  const jetzt = !b.zeit || b.zeit === 'jetzt';
  if (!jetzt && !/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}$/.test(b.zeit)) return res.status(400).json({ error: 'Zeitpunkt ungültig' });
  const countdown = b.aktion === 'start' ? 0 : int(b.countdown ?? 300, 10, 3600);
  if (countdown === null) return res.status(400).json({ error: 'Countdown: 10–3600 Sekunden' });
  const grund = String(b.grund || '').slice(0, 200);
  try {
    if (!jetzt) {
      const [[c]] = await dashPool.query('SELECT ? < NOW() - INTERVAL 1 MINUTE AS alt', [b.zeit.replace('T', ' ')]);
      if (c.alt) return res.status(400).json({ error: 'Zeitpunkt liegt in der Vergangenheit' });
    }
    const [r] = await dashPool.query(
      `INSERT INTO sw_plan_auftrag (aktion, zeit, countdown, grund, erstellt_von)
       VALUES (?, ${jetzt ? 'NOW() + INTERVAL ? SECOND' : '?'}, ?, ?, ?)`,
      [b.aktion, jetzt ? countdown : b.zeit.replace('T', ' '), countdown, grund, req.user?.username || '']
    );
    audit(req, 'serverplan.auftrag', `id=${r.insertId} aktion=${b.aktion} zeit=${jetzt ? 'jetzt' : b.zeit} countdown=${countdown}`);
    res.json({ id: r.insertId });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// DELETE /api/serverplan/auftrag/:id – geplanten Auftrag abbrechen (solange der Host ihn noch nicht ausführt)
router.delete('/auftrag/:id', async (req, res) => {
  const id = parseInt(req.params.id, 10);
  try {
    const [r] = await dashPool.query(
      `UPDATE sw_plan_auftrag SET status = 'abgebrochen', meldung = ? WHERE id = ? AND status = 'geplant'`,
      [`abgebrochen von ${req.user?.username || '?'}`, id]
    );
    if (!r.affectedRows) return res.status(409).json({ error: 'Auftrag läuft schon oder ist erledigt' });
    audit(req, 'serverplan.abbrechen', `id=${id}`);
    res.json({ success: true });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

module.exports = router;
