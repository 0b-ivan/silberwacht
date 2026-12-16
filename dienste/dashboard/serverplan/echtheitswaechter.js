// SW-648: Seite „Echtheitswächter“ – Kennzahlen von werkzeuge/echtheitswaechter.py (systemd sw-echtheitswaechter.timer, nächtlich
// 01:41): woran echte Spieler Bots erkennen würden, getrennt nach Beta-Anteil (GUID % 100 < 10) und Rest, Menschen als
// Vergleich. Lesend bis auf den Modus (sw_bot_einstellung „Echtheit.Modus“: aus / messen / stellen – stellen erst ab N7).
const express = require('express');
const { charPool } = require('../db');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const MODI = ['aus', 'messen', 'stellen'];

async function da() {
  const [[r]] = await charPool.query(`SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()
    AND table_name IN ('sw_echtheit_kennzahl', 'sw_echtheit_eingriff')`);
  return Number(r.n) === 2;
}

const wer = (req) => `${req.user?.username || '?'} (Verwaltung)`.slice(0, 40);

// GET /api/echtheitswaechter
router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    const [[m]] = await charPool.query("SELECT MAX(wert) AS wert FROM sw_bot_einstellung WHERE schluessel = 'Echtheit.Modus'");
    const modus = MODI.includes(m?.wert) ? m.wert : 'messen';
    if (!(await da())) return res.json({ eingerichtet: false, modus, kennzahlen: [], verlauf: [], eingriffe: [] });
    const [[letzt]] = await charPool.query('SELECT MAX(zeit) AS t FROM sw_echtheit_kennzahl');
    const t = Number(letzt.t) || 0;
    const [kennzahlen] = await charPool.query(`SELECT name, gruppe, wert, unten, oben, status, n, info FROM sw_echtheit_kennzahl
      WHERE zeit = ? ORDER BY name, FIELD(gruppe, 'Beta', 'Rest', 'Alle', 'Menschen')`, [t]);
    // 30 Läufe zurück: Verlauf je Kennzahl und Gruppe (kleine Linie in der Tabelle)
    const [verlauf] = await charPool.query(`SELECT zeit, name, gruppe, wert, status FROM sw_echtheit_kennzahl
      WHERE zeit >= UNIX_TIMESTAMP() - 30 * 86400 AND gruppe IN ('Beta', 'Rest', 'Alle') ORDER BY zeit`);
    const [eingriffe] = await charPool.query(`SELECT zeit, schluessel, alt, neu, art, grund, modus, gruppe FROM sw_echtheit_eingriff
      ORDER BY id DESC LIMIT 60`);
    res.json({ eingerichtet: true, modus, letzterLauf: t, kennzahlen, verlauf, eingriffe });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// PUT /api/echtheitswaechter { modus }
router.put('/', requireGMLevel(3), async (req, res) => {
  const { modus } = req.body || {};
  if (!MODI.includes(modus)) return res.status(400).json({ error: 'Modus: aus, messen oder stellen' });
  try {
    await charPool.query(`INSERT INTO sw_bot_einstellung (schluessel, wert, von) VALUES ('Echtheit.Modus', ?, ?)
      ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)`, [modus, wer(req)]);
    audit(req, 'echtheitswaechter.modus', modus);
    res.json({ success: true });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

module.exports = router;
