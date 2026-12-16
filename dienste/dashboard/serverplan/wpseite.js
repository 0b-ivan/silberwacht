// SW-807: Seiten, die früher in wp-admin hingen (Wissensdatenbank, Login-Nachricht, Gilden, Statistik, Discord,
// Eingangstor, Client-Download). Ausgeführt wird weiter in WordPress: REST sw/v1/vw/<seite>/… (sw_vw_route in
// dienste/cms/sw-features.php), geschützt mit dem Schlüssel aus <Auftragsordner>/.erweiterung-token wie beim
// Erweiterungswechsel. Diese Route reicht nur weiter: /api/wpseite/<seite>/<pfad>?… → /wp-json/sw/v1/vw/<seite>/<pfad>?…
// Wer etwas ändert, steht im Kopf X-SW-Wer (WordPress schreibt es in seine Protokolle) und im Audit-Log der Verwaltung.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const NP_DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';
const SEITE = /^[a-z][a-z0-9-]{1,30}$/;
const PFAD = /^[a-z0-9][a-z0-9/_-]{0,80}$/;

function token() {
  try { return fs.readFileSync(path.join(NP_DIR, '.erweiterung-token'), 'utf8').trim(); } catch { return ''; }
}

router.all(/^\/([a-z][a-z0-9-]{1,30})(?:\/(.*))?$/, requireGMLevel(3), async (req, res) => {
  const seite = req.params[0];
  const pfad = (req.params[1] || '').replace(/\/+$/, '');
  if (!SEITE.test(seite) || (pfad && !PFAD.test(pfad)) || pfad.includes('..')) return res.status(400).json({ error: 'Ungültiger Pfad' });
  if (!['GET', 'POST', 'DELETE'].includes(req.method)) return res.status(405).json({ error: 'Methode nicht erlaubt' });
  const t = token();
  if (!t) return res.status(503).json({ error: 'Schlüssel fehlt (Auftragsordner eingehängt?)' });
  const q = new URLSearchParams();
  for (const [k, v] of Object.entries(req.query || {})) if (typeof v === 'string') q.set(k, v);
  const ziel = `${WP}/wp-json/sw/v1/vw/${seite}${pfad ? `/${pfad}` : ''}${q.toString() ? `?${q}` : ''}`;
  try {
    const r = await fetch(ziel, {
      method: req.method,
      headers: { 'X-SW-Token': t, 'Content-Type': 'application/json', 'X-SW-Wer': `${req.user?.username || '?'}`.slice(0, 40) },
      body: req.method === 'GET' ? undefined : JSON.stringify(req.body || {}),
      signal: AbortSignal.timeout(60000),
    });
    let j = null;
    try { j = await r.json(); } catch { /* kein JSON */ }
    if (r.status === 404 && (!j || j.code === 'rest_no_route')) {
      return res.status(404).json({ error: `Die Seite „${seite}“ ist auf der Website aus oder noch nicht eingespielt.` });
    }
    if (!r.ok) return res.status(r.status >= 400 && r.status < 500 ? r.status : 502).json({ error: j?.fehler || j?.message || `Website antwortet ${r.status}` });
    if (req.method !== 'GET') audit(req, `wpseite.${seite}`, `${req.method} ${pfad || '/'}`.slice(0, 120));
    res.json(j ?? {});
  } catch (e) {
    res.status(502).json({ error: `Website nicht erreichbar: ${e.message}` });
  }
});

module.exports = router;
