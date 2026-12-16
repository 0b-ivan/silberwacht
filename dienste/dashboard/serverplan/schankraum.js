// SW-717: Seite „Schankraum“ – Chat unter /schankraum/ (Stoat-Fork, Epic SW-698). Die Arbeit macht der Dienst
// schankraum-abgleich (werkzeuge/schankraum_grundgeruest.py --dienst); hier nur Dateien in /srv/schankraum (= repo/data/schankraum):
//   zustand.json       schreibt der Dienst nach jedem Abgleich (Mitglieder, Gilden, Fehler, letzter Auftrag)
//   einstellungen.json schreibt diese Seite (gilde_sprache_ab, takt_min), der Dienst liest sie bei jedem Lauf
//   auftrag.json       schreibt diese Seite (abgleich | vorlage | abmelden), der Dienst führt ihn binnen Sekunden aus
// Vorlage (schankraum/grundgeruest.json) liegt nur lesend unter /srv/schankraum-vorlage.json.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');
const { wp } = require('../schankraumMeldung');

const router = express.Router();
const ORDNER = process.env.SW_SCHANKRAUM_DIR || '/srv/schankraum';
const VORLAGE = '/srv/schankraum-vorlage.json';
const ARTEN = ['abgleich', 'vorlage', 'abmelden'];

const lesen = (datei, vorgabe) => {
  try { return JSON.parse(fs.readFileSync(datei, 'utf8')); } catch { return vorgabe; }
};
const schreiben = (datei, daten) => {
  const tmp = `${datei}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(daten, null, 1));
  fs.renameSync(tmp, datei);
};
const wer = (req) => `${req.user?.username || '?'} (Verwaltung)`.slice(0, 40);

// GET /api/schankraum
router.get('/', requireGMLevel(3), (req, res) => {
  const v = lesen(VORLAGE, {});
  res.json({
    da: fs.existsSync(ORDNER),
    zustand: lesen(path.join(ORDNER, 'zustand.json'), null),
    einstellungen: { gilde_sprache_ab: v.gilde_sprache_ab ?? 5, takt_min: 10, ...lesen(path.join(ORDNER, 'einstellungen.json'), {}) },
    auftrag_offen: fs.existsSync(path.join(ORDNER, 'auftrag.json')),
    vorlage: (v.kategorien || []).map((k) => ({ titel: k.titel, nur: k.nur || [], kanaele: k.kanaele.map((c) => `${c.name}${c.art === 'Voice' ? ' 🔊' : ''}`) })),
  });
});

// PUT /api/schankraum/einstellungen  { gilde_sprache_ab, takt_min }
router.put('/einstellungen', requireGMLevel(3), (req, res) => {
  const ab = Number(req.body?.gilde_sprache_ab);
  const takt = Number(req.body?.takt_min);
  if (!Number.isInteger(ab) || ab < 1 || ab > 100) return res.status(400).json({ error: 'Sprachkanal ab: 1–100 echte Mitglieder' });
  if (!Number.isInteger(takt) || takt < 1 || takt > 1440) return res.status(400).json({ error: 'Takt: 1–1440 Minuten' });
  const datei = path.join(ORDNER, 'einstellungen.json');
  const alt = lesen(datei, {});
  schreiben(datei, { ...alt, gilde_sprache_ab: ab, takt_min: takt, von: wer(req), zeit: new Date().toISOString() });
  audit(req, 'schankraum.einstellungen', `Sprache ab ${ab}, Takt ${takt} min`);
  res.json({ ok: true });
});

// POST /api/schankraum/auftrag  { art, nutzer? }
router.post('/auftrag', requireGMLevel(3), (req, res) => {
  const art = String(req.body?.art || '');
  if (!ARTEN.includes(art)) return res.status(400).json({ error: 'Unbekannter Auftrag' });
  const datei = path.join(ORDNER, 'auftrag.json');
  if (fs.existsSync(datei)) return res.status(409).json({ error: 'Ein Auftrag wartet noch auf den Dienst' });
  const a = { art, von: wer(req), zeit: new Date().toISOString() };
  if (art === 'abmelden') {
    const nutzer = String(req.body?.nutzer || '').split(/[\s,;]+/).filter(Boolean).map(Number);
    if (!nutzer.length || nutzer.some((n) => !Number.isInteger(n) || n < 1)) return res.status(400).json({ error: 'Website-IDs als Zahlen, z. B. 15, 16' });
    a.nutzer = nutzer;
  }
  schreiben(datei, a);
  audit(req, `schankraum.${art}`, a.nutzer ? a.nutzer.join(',') : '');
  res.json({ ok: true });
});

// SW-710: Warnungen an die Spielleitung im Schankraum – Einstellungen liegen in der Website (sw/v1/schankraum-meldungen)
router.get('/meldungen', requireGMLevel(3), async (req, res) => {
  try { res.json(await wp('GET', 'schankraum-meldungen')); } catch (e) { res.status(e.status || 500).json({ error: e.message }); }
});
router.put('/meldungen', requireGMLevel(3), async (req, res) => {
  const body = { arten: req.body?.arten || {} };
  if (typeof req.body?.an === 'boolean') body.an = req.body.an;
  try {
    const j = await wp('PUT', 'schankraum-meldungen', body);
    audit(req, 'schankraum.meldungen', `${'an' in body ? `an=${body.an} ` : ''}${Object.entries(j.arten || {}).filter(([, v]) => !v).map(([k]) => k).join(',') || 'alle Arten'}`);
    res.json(j);
  } catch (e) { res.status(e.status || 500).json({ error: e.message }); }
});

module.exports = router;
