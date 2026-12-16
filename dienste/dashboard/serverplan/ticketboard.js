// Ticketboard in der Verwaltung (SW-292/SW-294). Das Brett selbst ist die Website (/aufgaben/, dienste/cms/features/
// aufgaben.php) – hier nur Überblick und Vorschläge, über REST sw-ag/v1 mit dem Schlüssel <Auftragsordner>/.aufgaben-token.
//   GET  /api/ticketboard            Zahlen je Status, Eingang und In Arbeit (für jede GM-Stufe)
//   POST /api/ticketboard/vorschlag  Konfigurationsänderung als Ticket im Eingang (GM-Stufe 3) – das Git bleibt die Quelle
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WP = process.env.SW_ERW_WP || 'http://web';
const STATUS = ['eingang', 'geplant', 'arbeit', 'test', 'live'];

async function brett(methode, pfad, wer, daten) {
  let t = '';
  try { t = fs.readFileSync(path.join(DIR, '.aufgaben-token'), 'utf8').trim(); } catch { /* fehlt */ }
  if (!t) throw Object.assign(new Error('Schlüssel des Ticketboards fehlt (Auftragsordner eingehängt?)'), { status: 503 });
  const r = await fetch(`${WP}/wp-json/sw-ag/v1/${pfad}`, {
    method: methode,
    headers: { 'X-SW-Token': t, 'X-SW-Wer': `Verwaltung (${wer || '?'})`, Accept: 'application/json', ...(daten ? { 'Content-Type': 'application/json' } : {}) },
    body: daten ? JSON.stringify(daten) : undefined,
    signal: AbortSignal.timeout(30000),
  });
  const j = await r.json().catch(() => null);
  if (!r.ok) throw Object.assign(new Error((j && (j.message || j.error)) || `Ticketboard HTTP ${r.status}`), { status: 502 });
  return j;
}

router.get('/', requireGMLevel(1), async (req, res) => {
  try {
    const j = await brett('GET', `liste?${new URLSearchParams({ status: STATUS.join(',') })}`, req.user?.username);
    const liste = Array.isArray(j) ? j : (j.aufgaben || []);
    const zahlen = Object.fromEntries(STATUS.map((s) => [s, liste.filter((a) => a.status === s).length]));
    const kurz = (a) => ({ nr: a.nr, titel: a.titel, art: a.art, bereich: a.bereich, prio: a.prio, zustaendig: a.zustaendig, status: a.status, geaendert: a.geaendert });
    const neueste = (s, n) => liste.filter((a) => a.status === s).sort((x, y) => (y.geaendert || 0) - (x.geaendert || 0)).slice(0, n).map(kurz);
    res.json({ zahlen, eingang: neueste('eingang', 25), arbeit: neueste('arbeit', 25), test: neueste('test', 15) });
  } catch (e) { res.status(e.status || 500).json({ error: e.message }); }
});

router.post('/vorschlag', requireGMLevel(3), async (req, res) => {
  const b = req.body || {};
  const s = (v, n) => String(v ?? '').slice(0, n);
  const datei = s(b.datei, 120); const schluessel = s(b.schluessel, 160); const neu = s(b.neu, 500);
  if (!datei || !schluessel) return res.status(400).json({ error: 'Datei und Schlüssel angeben' });
  const text = [
    `Vorschlag aus der Verwaltung › Konfiguration von ${req.user?.username || '?'}.`,
    '',
    `Datei: server/konfig/${datei}.conf`,
    `Schlüssel: ${schluessel}`,
    `Wert jetzt (Datei): ${s(b.alt, 500) || '–'}`,
    b.override ? `Wert jetzt (overrides/pb, gilt beim Start): ${s(b.override, 500)}` : null,
    `Gewünschter Wert: ${neu || '–'}`,
    '',
    `Begründung: ${s(b.grund, 2000) || '–'}`,
    '',
    'Umsetzung: per Commit im Repo (Staging zuerst, dann Übertrag nach Live mit Freigabe). Die Verwaltung schreibt keine Konfiguration (SW-291).',
  ].filter((z) => z !== null).join('\n');
  try {
    const j = await brett('POST', 'aufgabe', req.user?.username, {
      titel: `Konfiguration: ${schluessel} = ${neu || '…'} (${datei}.conf)`.slice(0, 190), text, art: 'aufgabe', bereich: 'server', status: 'eingang',
    });
    audit(req, 'config.vorschlag', `${datei}: ${schluessel} → ${neu}`.slice(0, 300));
    res.json({ ok: true, nr: j.aufgabe ? j.aufgabe.nr : null });
  } catch (e) { res.status(e.status || 500).json({ error: e.message }); }
});

module.exports = router;
