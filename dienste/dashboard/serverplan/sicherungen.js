// Seite "Sicherungen": Tabula rasa (Nullpunkte sichern, zurücksetzen, löschen, Stunde null, Begleiter-Karten) und
// die nächtliche Sicherung. Gleiches Verfahren wie die wp-admin-Seite Tabula rasa (admin.php?page=sw-tabularasa, ohne Menüeintrag) (dienste/cms/features/
// tabularasa.php): Aufträge als Datei in den Auftragsordner (compose: /srv/nullpunkt-auftraege), auf dem Host führt
// systemd (sw-tabularasa.path → werkzeuge/sw-tabularasa.sh) sie aus und schreibt Status, Fortschritt, Log und die Liste
// der Nullpunkte zurück. Die nächtliche Sicherung legt werkzeuge/sw-nachtneustart.sh als Auftrag "sichern nacht-… laufend" an.
const express = require('express');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { requireGMLevel } = require('../middleware/auth');
const { dashPool, authPool } = require('../db');
const { audit } = require('../audit');

const router = express.Router();
const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const BEFEHLE = {
  liste: 'Liste aktualisieren', sichern: 'Nullpunkt sichern', zurueck: 'Zurücksetzen',
  loeschen: 'Nullpunkt löschen', 'stunde-null': 'Stunde null', karten: 'Begleiter-Karten nachholen',
};
// nur zur Anzeige – den Werkzustand legt POST /werkzustand an (eigene Sicherheitsstufen, SW-507)
const NAMEN_WZ = { werkzustand: 'Werkzustand' };
// nur zur Anzeige laufender Aufträge – angelegt werden sie von der Seite Erweiterungswechsel (über die Website), nicht hier
const NAMEN = { ...BEFEHLE, ...NAMEN_WZ,
  'erweiterung-sichern': 'Erweiterung: Sicherung vor den Ereignissen', 'erweiterung-pruefen': 'Erweiterung: Vorab-Prüfung',
  'erweiterung-wechseln': 'Erweiterungswechsel', 'erweiterung-zurueck': 'Erweiterung: Rücksprung', 'erweiterung-stand': 'Erweiterung: Stand' };
const OPTIONEN = { sichern: ['laufend'], zurueck: ['ohne-welt', 'ohne-volumes'], 'stunde-null': ['chars-behalten', 'logs-behalten', 'spieler-zuruecksetzen', 'ehrenhalle-zuruecksetzen'] };
const PLAN = {
  'stunde-null': ['Vorbereiten (Sicherung vor-stunde-null, Datenbanken leeren, Dateien aufräumen)', 'Stack starten', 'Playerbots erschafft die Bots', 'Begleiter-Karten über OpenRouter', 'Weltbeginn (Geschichte des Warmlaufens löschen, Neuigkeit anlegen)', 'Einfrieren als Nullpunkt'],
  zurueck: ['Dienste anhalten', 'Datenbanken löschen und einspielen', 'Volumes und Karten ersetzen', 'Stack starten'],
  sichern: ['Dienste anhalten (entfällt bei „im Betrieb“)', 'Datenbanken dumpen', 'Volumes und Karten packen', 'Dienste starten'],
  karten: ['Karten für Bots ohne Karte schreiben', 'Verwaiste Karten entfernen'],
  werkzustand: ['Bedenkzeit 10 Minuten (Abbruch möglich, Ansage im Spiel)', 'Klassen-Register prüfen', 'Sicherung vor-werkzustand (dazu das Arbeitsbrett als Datei)', 'Ältere Nullpunkte löschen bzw. behalten', 'Stunde null mit allem: Konten, Spieler, Ehrenhalle, Arbeitsbrett, Startphase', 'Tag 1 (Prolog nach Warcraft III folgt mit SW-499)', 'Selbsttest'],
};
const NAME = /^[A-Za-z0-9._-]{1,64}$/;
const ID = /^[A-Za-z0-9._-]+$/;

function bereit() {
  try { fs.accessSync(DIR, fs.constants.W_OK); return fs.statSync(DIR).isDirectory(); } catch { return false; }
}
function lines(f) {
  try { return fs.readFileSync(f, 'utf8').split('\n').filter((l) => l !== ''); } catch { return []; }
}
function auftraege(max = 10) {
  const out = {};
  let files = [];
  try { files = fs.readdirSync(DIR); } catch { return []; }
  for (const f of files) {
    const m = /^(.+)\.(auftrag|laeuft|status)$/.exec(f);
    if (!m) continue;
    const [, id, ext] = m;
    const a = out[id] || { id, zustand: '', befehl: '', name: '', optionen: '', nutzer: '', begonnen: '', beendet: '', rc: '' };
    for (const l of lines(path.join(DIR, f))) {
      const i = l.indexOf('=');
      const k = i < 0 ? l : l.slice(0, i);
      if (k in a && k !== 'id') a[k] = i < 0 ? '' : l.slice(i + 1);
    }
    if (ext === 'auftrag' && !a.zustand) a.zustand = 'wartet';
    if (ext === 'laeuft' && !a.zustand) a.zustand = 'laeuft';
    out[id] = a;
  }
  return Object.values(out).sort((x, y) => (x.id < y.id ? 1 : -1)).slice(0, max);
}
const aktiv = () => auftraege(5).find((a) => a.zustand === 'wartet' || a.zustand === 'laeuft') || null;

function liste() {
  const kopf = { stand: '', frei: '' };
  const rows = [];
  for (const l of lines(path.join(DIR, 'liste'))) {
    if (l[0] === '#') { const i = l.indexOf('='); kopf[l.slice(1, i)] = l.slice(i + 1); continue; }
    const t = l.split('\t');
    rows.push({ name: t[0] || '', groesse: t[1] || '', erstellt: t[2] || '', accounts: t[3] || '', chars: t[4] || '', git: t[5] || '', laufend: t[6] || '' });
  }
  return { rows, kopf };
}
function fortschritt(id) {
  const f = path.join(DIR, `${id}.fortschritt`);
  const schritte = lines(f).map((l) => { const i = l.indexOf('\t'); return { zeit: l.slice(0, i), text: l.slice(i + 1) }; });
  let phase = null;
  for (const s of [...schritte].reverse()) { const m = /Phase (\d+)\/(\d+)/.exec(s.text); if (m) { phase = [+m[1], +m[2]]; break; } }
  let detail = '';
  try { detail = fs.readFileSync(`${f}.detail`, 'utf8').trim(); } catch { /* keiner */ }
  return { schritte, detail, phase };
}
function logTail(id, n = 60) { return lines(path.join(DIR, `${id}.log`)).slice(-n).join('\n'); }

function schreiben(befehl, name, optionen, nutzer, signieren = false) {
  const id = `${new Date().toISOString().replace(/[-:]/g, '').replace('T', '-').slice(0, 15)}-${crypto.randomBytes(3).toString('hex')}`;
  let inhalt = `befehl=${befehl}\nname=${name}\noptionen=${optionen.join(' ')}\nnutzer=${nutzer}\n`;
  // Signatur (SW-507): Der Host führt den Werkzustand nur aus, wenn sie zum JWT-Schlüssel dieses Containers passt –
  // die öffentliche Website kann zwar Auftragsdateien schreiben, aber keinen Werkzustand auslösen.
  if (signieren) inhalt += `signatur=${crypto.createHmac('sha256', process.env.JWT_SECRET).update(`${id}|${befehl}|${optionen.join(' ')}|${nutzer}`).digest('hex')}\n`;
  const tmp = path.join(DIR, `${id}.tmp`);
  fs.writeFileSync(tmp, inhalt, { mode: 0o664 });
  fs.renameSync(tmp, path.join(DIR, `${id}.auftrag`));   // der Pfad-Wächter reagiert erst auf *.auftrag
  return id;
}

const NACHT_DEFAULTS = { sicherung_an: '1', sicherung_zeit: '04:30', sicherung_behalten: '7', sicherung_letzte: '' };
async function nachtSettings() {
  const s = { ...NACHT_DEFAULTS };
  try {
    const [rows] = await dashPool.query("SELECT k, v FROM sw_plan_settings WHERE k LIKE 'sicherung\\_%'");
    for (const r of rows) s[r.k] = r.v;
  } catch { /* Tabelle fehlt noch – legt die Seite Neustart-Plan bzw. der Host an */ }
  return s;
}

router.use(requireGMLevel(3));

// GET /api/sicherungen
router.get('/', async (req, res) => {
  const a = aktiv();
  res.json({
    bereit: bereit(), befehle: NAMEN, plan: PLAN,
    liste: liste(), auftraege: auftraege(10),
    aktiv: a ? { ...a, ...fortschritt(a.id), log: logTail(a.id, 30) } : null,
    nacht: await nachtSettings(),
    werkzustand: await wzStand(),
  });
});

// GET /api/sicherungen/log/:id
router.get('/log/:id', (req, res) => {
  if (!ID.test(req.params.id)) return res.status(400).json({ error: 'ungültige ID' });
  res.json({ log: logTail(req.params.id, 400), ...fortschritt(req.params.id) });
});

// POST /api/sicherungen/auftrag { befehl, name, optionen, bestaetigung }
router.post('/auftrag', (req, res) => {
  const { befehl } = req.body || {};
  const name = String(req.body?.name || '').trim();
  const best = String(req.body?.bestaetigung || '').trim();
  if (!BEFEHLE[befehl]) return res.status(400).json({ error: 'Unbekannter Befehl.' });
  if (name && !NAME.test(name)) return res.status(400).json({ error: 'Name nur aus Buchstaben, Ziffern, Punkt und Strich (höchstens 64 Zeichen).' });
  if (['sichern', 'zurueck', 'loeschen', 'stunde-null'].includes(befehl) && !name) return res.status(400).json({ error: 'Name fehlt.' });
  if (['zurueck', 'stunde-null'].includes(befehl) && best.toLowerCase() !== 'nullpunkt') return res.status(400).json({ error: 'Zur Bestätigung „Nullpunkt“ eintippen.' });
  if (befehl === 'loeschen' && best !== name) return res.status(400).json({ error: 'Zur Bestätigung den Namen eintippen.' });
  if (['zurueck', 'loeschen'].includes(befehl) && !liste().rows.some((r) => r.name === name)) return res.status(400).json({ error: `Nullpunkt „${name}“ gibt es nicht.` });
  if (!bereit()) return res.status(500).json({ error: 'Der Auftragsordner fehlt oder ist nicht beschreibbar (compose: Ordner in den dashboard-Container einhängen).' });
  if (aktiv()) return res.status(409).json({ error: 'Es läuft schon ein Auftrag – bitte warten, bis er fertig ist.' });
  const erlaubt = OPTIONEN[befehl] || [];
  const optionen = (Array.isArray(req.body?.optionen) ? req.body.optionen : []).filter((o) => erlaubt.includes(o));
  try {
    const nutzer = String(req.user?.username || '').replace(/[^A-Za-z0-9._-]/g, '');
    const id = schreiben(befehl, name, optionen, `${nutzer} (Verwaltung)`);
    audit(req, 'sicherungen.auftrag', `id=${id} befehl=${befehl} name=${name} optionen=${optionen.join(',')}`);
    res.json({ id });
  } catch (err) { res.status(500).json({ error: `Auftrag nicht geschrieben: ${err.message}` }); }
});

// PUT /api/sicherungen/nacht { an, zeit, behalten }
router.put('/nacht', async (req, res) => {
  const b = req.body || {};
  const upd = {};
  if (b.an !== undefined) upd.sicherung_an = b.an ? '1' : '0';
  if (b.zeit !== undefined) { if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(b.zeit)) return res.status(400).json({ error: 'Uhrzeit als HH:MM' }); upd.sicherung_zeit = b.zeit; }
  if (b.behalten !== undefined) {
    const n = parseInt(b.behalten, 10);
    if (!(n >= 1 && n <= 60)) return res.status(400).json({ error: 'Aufheben: 1–60 Nächte' });
    upd.sicherung_behalten = String(n);
  }
  try {
    await dashPool.query("CREATE TABLE IF NOT EXISTS sw_plan_settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    for (const [k, v] of Object.entries(upd)) {
      await dashPool.query('INSERT INTO sw_plan_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [k, v]);
    }
    audit(req, 'sicherungen.nacht', Object.entries(upd).map(([k, v]) => `${k}=${v}`).join(' '));
    res.json({ nacht: await nachtSettings() });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// ── Werkzustand (SW-498/507) ─────────────────────────────────────────────────────────────────────────────────────
// Sicherheitsstufen: (1) GM-Stufe 3, (2) erst freischalten – gilt 1 Stunde, danach von selbst wieder zu, (3) Passwort des
// eigenen Spielkontos erneut eingeben (3 Fehlversuche sperren wieder), (4) Realm-Namen eintippen, (5) signierter Auftrag,
// (6) 10 Minuten Bedenkzeit auf dem Host mit Ansage im Spiel und Abbruch, (7) Sicherung vorher, Protokoll (audit).
const WZ_FREI_SEK = 3600;
const SRP_N = BigInt('0x894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7');
const SRP_G = 7n;
let wzFehlversuche = 0;
function leBig(buf) { let h = ''; for (let i = buf.length - 1; i >= 0; i--) h += buf[i].toString(16).padStart(2, '0'); return BigInt('0x' + (h || '0')); }
function modPow(b, e, m) { let r = 1n; b %= m; while (e > 0n) { if (e & 1n) r = (r * b) % m; e >>= 1n; b = (b * b) % m; } return r; }
async function passwortOk(username, passwort) {   // wie routes/auth.js (AzerothCore SRP6)
  const [rows] = await authPool.query('SELECT salt, verifier FROM account WHERE username = ?', [String(username).toUpperCase()]);
  if (!rows.length || !passwort) return false;
  const salt = Buffer.isBuffer(rows[0].salt) ? rows[0].salt : Buffer.from(rows[0].salt, 'binary');
  const ver = Buffer.isBuffer(rows[0].verifier) ? rows[0].verifier : Buffer.from(rows[0].verifier, 'binary');
  const h1 = crypto.createHash('sha1').update(Buffer.from(`${String(username).toUpperCase()}:${String(passwort).toUpperCase()}`, 'utf8')).digest();
  const x = leBig(crypto.createHash('sha1').update(salt).update(h1).digest());
  return modPow(SRP_G, x, SRP_N) === leBig(ver);
}
async function setzen(k, v) {
  await dashPool.query("CREATE TABLE IF NOT EXISTS sw_plan_settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  await dashPool.query('INSERT INTO sw_plan_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [k, String(v)]);
}
async function freiBis() {
  try { const [[r]] = await dashPool.query("SELECT v FROM sw_plan_settings WHERE k = 'werkzustand_frei_bis'"); return parseInt(r?.v || '0', 10) || 0; }
  catch { return 0; }
}
async function realmName() {
  try { const [[r]] = await authPool.query('SELECT name FROM realmlist ORDER BY id LIMIT 1'); return String(r?.name || ''); } catch { return ''; }
}
function schluesselOk() { const k = process.env.JWT_SECRET || ''; return k.length >= 16 && k !== 'secret'; }
async function wzStand() {
  let gm = [];
  try { const [rows] = await authPool.query('SELECT a.username FROM account a JOIN account_access aa ON aa.id = a.id WHERE aa.gmlevel >= 3 GROUP BY a.username ORDER BY a.username'); gm = rows.map((r) => r.username); } catch { /* egal */ }
  const bis = await freiBis();
  const jetzt = Math.floor(Date.now() / 1000);
  return { freiBis: bis > jetzt ? bis : 0, realm: await realmName(), gm, moeglich: schluesselOk(), bedenkzeitMin: 10 };
}

// POST /api/sicherungen/werkzustand/freischalten { an } – Stufe 2, gilt 1 Stunde
router.post('/werkzustand/freischalten', async (req, res) => {
  const an = !!req.body?.an;
  if (an && !schluesselOk()) return res.status(500).json({ error: 'JWT_SECRET der Verwaltung fehlt oder ist zu schwach – ohne ihn lässt sich der Auftrag nicht signieren.' });
  try {
    await setzen('werkzustand_frei_bis', an ? Math.floor(Date.now() / 1000) + WZ_FREI_SEK : 0);
    if (an) wzFehlversuche = 0;
    audit(req, 'sicherungen.werkzustand', an ? 'freigeschaltet (1 Std.)' : 'gesperrt');
    res.json({ werkzustand: await wzStand() });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// POST /api/sicherungen/werkzustand { admin, wpAdmin, phase, nullpunkteLoeschen, nurPool, passwort, bestaetigung }
router.post('/werkzustand', async (req, res) => {
  const b = req.body || {};
  const jetzt = Math.floor(Date.now() / 1000);
  try {
    if ((await freiBis()) <= jetzt) return res.status(403).json({ error: 'Der Werkzustand ist nicht freigeschaltet (oder die Stunde ist um).' });
    if (!schluesselOk()) return res.status(500).json({ error: 'JWT_SECRET der Verwaltung fehlt oder ist zu schwach.' });
    const realm = await realmName();
    if (!realm || String(b.bestaetigung || '').trim().toLowerCase() !== realm.toLowerCase()) return res.status(400).json({ error: `Zur Bestätigung den Realm-Namen „${realm}“ eintippen.` });
    const admin = String(b.admin || '').trim().toUpperCase();
    const wpAdmin = String(b.wpAdmin || '').trim().toLowerCase();
    const phase = String(b.phase || '1_19').trim();
    if (!/^[A-Z0-9]{2,32}$/.test(admin)) return res.status(400).json({ error: 'Spielkonto für den Admin: nur Buchstaben und Ziffern.' });
    if (!/^[a-z0-9_-]{1,60}$/.test(wpAdmin)) return res.status(400).json({ error: 'Website-Nutzer: nur a–z, 0–9, _ und -.' });
    if (!/^[0-9_]{1,10}$/.test(phase)) return res.status(400).json({ error: 'Startphase wie 1_19.' });
    const [[k]] = await authPool.query('SELECT COUNT(*) AS n FROM account WHERE username = ?', [admin]);
    if (!k.n) return res.status(400).json({ error: `Spielkonto ${admin} gibt es nicht.` });
    if (!(await passwortOk(req.user?.username, b.passwort))) {
      wzFehlversuche += 1;
      audit(req, 'sicherungen.werkzustand', `Passwort falsch (${wzFehlversuche}/3)`);
      if (wzFehlversuche >= 3) { await setzen('werkzustand_frei_bis', 0); wzFehlversuche = 0; return res.status(403).json({ error: 'Passwort dreimal falsch – die Freischaltung ist aufgehoben.' }); }
      return res.status(403).json({ error: `Passwort falsch (${wzFehlversuche}/3).` });
    }
    if (!bereit()) return res.status(500).json({ error: 'Der Auftragsordner fehlt oder ist nicht beschreibbar.' });
    if (aktiv()) return res.status(409).json({ error: 'Es läuft schon ein Auftrag – bitte warten, bis er fertig ist.' });
    const optionen = [`spieladmin-${admin.toLowerCase()}`, `wpadmin-${wpAdmin}`, `phase${phase}`];
    if (b.nullpunkteLoeschen) optionen.push('nullpunkte-loeschen');
    if (b.nurPool) optionen.push('nur-pool');
    const nutzer = String(req.user?.username || '').replace(/[^A-Za-z0-9._-]/g, '');
    const id = schreiben('werkzustand', '', optionen, `${nutzer} (Verwaltung)`, true);
    await setzen('werkzustand_frei_bis', 0);   // einmalig: nach dem Auslösen wieder gesperrt
    wzFehlversuche = 0;
    audit(req, 'sicherungen.werkzustand', `beauftragt id=${id} optionen=${optionen.join(',')}`);
    res.json({ id });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

// POST /api/sicherungen/werkzustand/abbrechen – wirkt während der Bedenkzeit (der Host prüft alle 5 s auf <id>.abbruch)
router.post('/werkzustand/abbrechen', (req, res) => {
  const a = aktiv();
  if (!a || a.befehl !== 'werkzustand') return res.status(409).json({ error: 'Es läuft kein Werkzustand.' });
  if (!ID.test(a.id)) return res.status(400).json({ error: 'ungültige ID' });
  try {
    const nutzer = String(req.user?.username || '').replace(/[^A-Za-z0-9._-]/g, '');
    fs.writeFileSync(path.join(DIR, `${a.id}.abbruch`), `nutzer=${nutzer}\nzeit=${new Date().toISOString()}\n`, { mode: 0o664 });
    audit(req, 'sicherungen.werkzustand', `Abbruch angefordert id=${a.id}`);
    res.json({ ok: true });
  } catch (err) { res.status(500).json({ error: err.message }); }
});

module.exports = router;
