// SW-710: Warnungen der Verwaltung (alertLogger) zusätzlich an die Website → Schankraum-Kanal „Spielleitung“.
// Die Website (features/schankraum-meldungen.php) entscheidet, ob und wie gemeldet wird (Schalter, Häkchen je Art,
// Neustart = eine Meldung). Schlüssel wie beim Erweiterungswechsel: <Auftragsordner>/.erweiterung-token.
// Nie blockierend und nie werfend: Fehler landen nur im Log.
const fs = require('fs');
const path = require('path');
const logger = require('./logger')('schankraum');

const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';

function token() {
  try { return fs.readFileSync(path.join(DIR, '.erweiterung-token'), 'utf8').trim(); } catch { return ''; }
}

async function wp(method, pfad, body) {
  const t = token();
  if (!t) throw Object.assign(new Error('Schlüssel fehlt (Auftragsordner eingehängt?)'), { status: 503 });
  const r = await fetch(`${WP}/wp-json/sw/v1/${pfad}`, {
    method,
    headers: { 'X-SW-Token': t, 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(15000),
  });
  let j = null;
  try { j = await r.json(); } catch { /* kein JSON */ }
  if (!r.ok) throw Object.assign(new Error(`Website antwortet ${r.status}`), { status: 502 });
  return j;
}

function melden(art, stufe, titel, text, meta) {
  wp('POST', 'schankraum-meldung', { art, stufe, titel, text: text || '', meta: meta || {} })
    .then((j) => logger.info(`Meldung ${art}: ${j?.ergebnis ?? '?'}`))
    .catch((e) => logger.warn(`Meldung ${art} nicht übergeben: ${e.message}`));
}

module.exports = { melden, wp };
