// Website-Wartung (Seite "Server-Steuerung"): Wartungsmodus für Besucher an/aus und WordPress (CMS) anhalten, starten,
// neu starten. Die Verwaltung darf keine Container steuern – sie legt wie die Seite "Sicherungen" einen Auftrag in den
// Auftragsordner, auf dem Host führt werkzeuge/sw-tabularasa.sh ihn aus (→ werkzeuge/sw-wartung.sh).
// Zustand liest sie aus dienste/web/wartung (compose: /srv/wartung, nur lesend) und per TCP-Check auf php-fpm (cms:9000).
const express = require('express');
const fs = require('fs');
const net = require('net');
const path = require('path');
const crypto = require('crypto');
const { requireGMLevel } = require('../middleware/auth');
const { audit } = require('../audit');

const router = express.Router();
const DIR = process.env.SW_NP_DIR || '/srv/nullpunkt-auftraege';
const WARTUNG = process.env.SW_WARTUNG_DIR || '/srv/wartung';
const CMS = { host: process.env.CMS_HOST || 'cms', port: parseInt(process.env.CMS_FPM_PORT, 10) || 9000 };
const AKTIONEN = {
  an: 'wartung-an', aus: 'wartung-aus', 'cms-stopp': 'cms-stopp', 'cms-start': 'cms-start', 'cms-neustart': 'cms-neustart',
};
const NAMEN = {
  'wartung-an': 'Wartungsmodus an', 'wartung-aus': 'Wartungsmodus aus', 'cms-stopp': 'CMS anhalten',
  'cms-start': 'CMS starten', 'cms-neustart': 'CMS neu starten',
};

function json(f) {
  try { return JSON.parse(fs.readFileSync(path.join(WARTUNG, f), 'utf8')); } catch { return null; }
}
function cmsErreichbar() {
  return new Promise((resolve) => {
    const s = net.connect(CMS.port, CMS.host);
    const fertig = (ok) => { s.destroy(); resolve(ok); };
    s.setTimeout(1500, () => fertig(false));
    s.once('connect', () => fertig(true));
    s.once('error', () => fertig(false));
  });
}
function lines(f) {
  try { return fs.readFileSync(f, 'utf8').split('\n').filter((l) => l !== ''); } catch { return []; }
}
// letzte Wartungs-Aufträge (wartet/läuft/fertig/fehler) aus dem Auftragsordner
function auftraege(max = 5) {
  let files = [];
  try { files = fs.readdirSync(DIR); } catch { return []; }
  const byId = {};
  for (const f of files) {
    const m = /^(.+)\.(auftrag|laeuft|status)$/.exec(f);
    if (!m) continue;
    const a = (byId[m[1]] ||= { id: m[1] });
    for (const l of lines(path.join(DIR, f))) {
      const i = l.indexOf('=');
      if (i > 0) a[l.slice(0, i)] = l.slice(i + 1);
    }
    if (m[2] === 'auftrag' && !a.zustand) a.zustand = 'wartet';
    if (m[2] === 'laeuft' && !a.zustand) a.zustand = 'laeuft';
  }
  return Object.values(byId).filter((a) => NAMEN[a.befehl]).sort((x, y) => (x.id < y.id ? 1 : -1)).slice(0, max)
    .map((a) => ({ id: a.id, befehl: a.befehl, titel: NAMEN[a.befehl], zustand: a.zustand, nutzer: a.nutzer || '',
      begonnen: a.begonnen || '', beendet: a.beendet || '',
      log: a.zustand === 'fehler' ? lines(path.join(DIR, `${a.id}.log`)).slice(-6).join('\n') : '' }));
}
function schreiben(befehl, name, grund, nutzer) {
  const id = `${new Date().toISOString().replace(/[-:]/g, '').replace('T', '-').slice(0, 15)}-${crypto.randomBytes(3).toString('hex')}`;
  const inhalt = `befehl=${befehl}\nname=${name}\noptionen=\nnutzer=${nutzer}\ngrund=${grund}\n`;
  const tmp = path.join(DIR, `${id}.tmp`);
  fs.writeFileSync(tmp, inhalt, { mode: 0o664 });
  fs.renameSync(tmp, path.join(DIR, `${id}.auftrag`));
  return id;
}

router.use(requireGMLevel(3));

// GET /api/wartung
router.get('/', async (req, res) => {
  const liste = auftraege(5);
  res.json({
    modus: json('modus.json'), stand: json('stand.json'), cms_aus: !!json('cms-aus.json'),
    cms_laeuft: await cmsErreichbar(), auftraege: liste,
    aktiv: liste.find((a) => a.zustand === 'wartet' || a.zustand === 'laeuft') || null,
    bereit: (() => { try { fs.accessSync(DIR, fs.constants.W_OK); return true; } catch { return false; } })(),
  });
});

// POST /api/wartung/aktion { aktion, minuten, grund }
router.post('/aktion', (req, res) => {
  const befehl = AKTIONEN[req.body?.aktion];
  if (!befehl) return res.status(400).json({ error: 'Unbekannte Aktion' });
  let name = '';
  if (befehl === 'wartung-an') {
    const min = Number(req.body.minuten);
    if (!Number.isInteger(min) || min < 1 || min > 1440) return res.status(400).json({ error: 'Dauer: 1 bis 1440 Minuten' });
    name = String(min);
  }
  const grund = String(req.body?.grund || '').replace(/[\u0000-\u001f\u007f]/g, ' ').trim().slice(0, 200);
  try {
    const id = schreiben(befehl, name, befehl === 'wartung-an' ? grund : '', String(req.user?.username || '').replace(/[^A-Za-z0-9._-]/g, '') || '?');
    audit(req, 'wartung.' + req.body.aktion, `id=${id}${name ? ` minuten=${name}` : ''}${grund ? ` grund=${grund}` : ''}`);
    res.json({ ok: true, id });
  } catch (e) {
    res.status(500).json({ error: `Auftrag konnte nicht angelegt werden: ${e.message}` });
  }
});

module.exports = router;
