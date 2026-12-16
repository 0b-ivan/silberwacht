// SW-645: Seite „Wirtschaftswächter“ – Kennzahlen, Stellschrauben und Eingriffe des Außenwächters werkzeuge/wirtschaftswaechter.py
// (systemd sw-wirtschaftswaechter.timer, alle 15 Min.). Lesend bis auf den Modus (sw_bot_einstellung „Waechter.Modus“:
// aus / messen / heilen). Stellschrauben verstellt nur der Wächter selbst (von = wirtschaftswaechter); von Hand gesetzte
// Werte (Seite Bot-Wirtschaft o. Ä.) lässt er in Ruhe.
const express = require('express');
const { charPool } = require('../db');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const MODI = ['aus', 'messen', 'heilen'];
const WAECHTER = 'wirtschaftswaechter';
// gleiche Liste wie STELLSCHRAUBEN in werkzeuge/wirtschaftswaechter.py (Grundwert = server/konfig/modules/playerbots.conf)
const SCHRAUBEN = [
  { k: 'Market.AnchorMinPercent', std: 50, min: 50, max: 75, name: 'Marktwert-Untergrenze (% Grundwert)', wofuer: 'Deflation' },
  { k: 'Market.BaseWeightPercent', std: 20, min: 20, max: 35, name: 'Gewicht des Grundwerts (%)', wofuer: 'Rohstoffe am Preisboden' },
  { k: 'Market.AnchorMaxPercent', std: 250, min: 175, max: 250, name: 'Marktwert-Obergrenze (% Grundwert)', wofuer: 'Blasen, Inflation' },
  { k: 'Market.PanicBuyMaxPercent', std: 200, min: 140, max: 200, name: 'Panikkäufe bis (% Marktwert)', wofuer: 'Blasen' },
  { k: 'Events.HoldMaxPercent', std: 50, min: 20, max: 50, name: 'Gefragte Ware zurückhalten bis (%)', wofuer: 'Blasen' },
  { k: 'Events.StrengthPercent', std: 200, min: 125, max: 300, name: 'Stärke der Marktlage (%)', wofuer: 'Belagerungen zu schwach/zu stark' },
  { k: 'Spec.MaxHours', std: 96, min: 48, max: 96, name: 'Laufzeit von Spekulationen (Std.)', wofuer: 'Horten' },
];

async function da() {
  const [[r]] = await charPool.query(`SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()
    AND table_name IN ('sw_wirtschaft_kennzahl', 'sw_wirtschaft_eingriff')`);
  return Number(r.n) === 2;
}

const wer = (req) => `${req.user?.username || '?'} (Verwaltung)`.slice(0, 40);

// GET /api/wirtschaftswaechter
router.get('/', requireGMLevel(3), async (req, res) => {
  try {
    const [einst] = await charPool.query('SELECT schluessel, wert, von, UNIX_TIMESTAMP(geaendert) AS geaendert FROM sw_bot_einstellung');
    const e = Object.fromEntries(einst.map((r) => [r.schluessel, r]));
    const modus = MODI.includes(e['Waechter.Modus']?.wert) ? e['Waechter.Modus'].wert : 'messen';
    const schrauben = SCHRAUBEN.map((s) => ({
      ...s,
      wert: e[s.k] ? Number(e[s.k].wert) : s.std,
      von: e[s.k]?.von || '',
      geaendert: e[s.k]?.geaendert || null,
      fremd: !!e[s.k] && e[s.k].von !== WAECHTER,
    }));
    if (!(await da())) return res.json({ eingerichtet: false, modus, schrauben, kennzahlen: [], eingriffe: [], verlauf: [] });
    const [[letzt]] = await charPool.query("SELECT MAX(zeit) AS t FROM sw_wirtschaft_kennzahl WHERE name = 'lebenszeichen'");
    const t = Number(letzt.t) || 0;
    // aktueller Lauf; Belagerungen (ereignis_krieg) stehen mit ihrer Startzeit – die letzten 6 dazu
    const [kennzahlen] = await charPool.query(`SELECT zeit, name, gruppe, wert, unten, oben, status, info FROM sw_wirtschaft_kennzahl
      WHERE zeit = ? AND name <> 'ereignis_krieg' ORDER BY FIELD(status, 'alarm', 'warn', 'ok', 'zuwenig'), name, gruppe`, [t]);
    const [belagerungen] = await charPool.query(`SELECT zeit, name, gruppe, wert, unten, oben, status, info FROM sw_wirtschaft_kennzahl
      WHERE name = 'ereignis_krieg' ORDER BY zeit DESC LIMIT 6`);
    const [eingriffe] = await charPool.query(`SELECT zeit, schluessel, alt, neu, art, grund, modus FROM sw_wirtschaft_eingriff
      ORDER BY id DESC LIMIT 60`);
    const [verlauf] = await charPool.query(`SELECT zeit, gruppe, wert FROM sw_wirtschaft_kennzahl
      WHERE name = 'preisindex' AND gruppe IN ('Gesamt', 'Rohstoffe', 'Kriegsgüter') AND zeit >= UNIX_TIMESTAMP() - 7 * 86400
      AND MOD(zeit DIV 900, 4) = 0 ORDER BY zeit`);
    res.json({ eingerichtet: true, modus, letzterLauf: t, schrauben, kennzahlen, belagerungen, eingriffe, verlauf });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// PUT /api/wirtschaftswaechter { modus }
router.put('/', requireGMLevel(3), async (req, res) => {
  const { modus } = req.body || {};
  if (!MODI.includes(modus)) return res.status(400).json({ error: 'Modus: aus, messen oder heilen' });
  try {
    await charPool.query(`INSERT INTO sw_bot_einstellung (schluessel, wert, von) VALUES ('Waechter.Modus', ?, ?)
      ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)`, [modus, wer(req)]);
    audit(req, 'wirtschaftswaechter.modus', modus);
    res.json({ success: true });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

module.exports = router;
