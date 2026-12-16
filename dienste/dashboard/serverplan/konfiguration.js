// Verwaltung › Konfiguration › Wirksame Werte (SW-296). Die Quelle bleibt das Git-Repo; hier wird abgebildet, was gilt:
//   laufzeit  = Spiegel der Laufzeit-Konfiguration, mit der die Welt gestartet ist (sw spiegel_configs → Log-Volume,
//               ohne Geheimnisse), eingehängt unter /sw/logs/laufzeit-configs
//   repo      = server/konfig (eingehängt unter /configs)
//   override  = overrides/pb (eingehängt unter /srv/overrides; gilt für die gleichnamige Datei oder modules/<datei>)
// Quelle eines Werts: override (aus overrides/pb) · startskript (sw setzt beim Start, z. B. Phase/KI) ·
// repo (wie in server/konfig) · modul (Datei/Schlüssel gibt es nur in der Welt – Vorgabe des Moduls)
// Dateien kommen von selbst dazu: Vereinigung aus Laufzeit, Repo und Overrides.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { requireGMLevel } = require('../middleware/auth');

const router = express.Router();
const LZ = process.env.SW_LAUFZEIT_CONFIGS || '/sw/logs/laufzeit-configs';
const REPO = process.env.CONFIG_PATH || '/configs';
const OV = '/srv/overrides';
const GEHEIM = /(Pass|Passwort|Password|Secret|Token|ApiKey|Api\.Key|Key|DatabaseInfo|Webhook)/i;   // wie sw spiegel_configs

function dateien(dir) {
  const out = [];
  const lauf = (d) => {
    let e = [];
    try { e = fs.readdirSync(d, { withFileTypes: true }); } catch { return; }
    for (const x of e) {
      const p = path.join(d, x.name);
      if (x.isDirectory()) lauf(p);
      else if (x.name.endsWith('.conf')) out.push(path.relative(dir, p).replace(/\.conf$/, ''));
    }
  };
  lauf(dir);
  return out;
}
function overrideFuer(name) {   // wie sw apply_overrides: <datei>.conf gilt für <name> im Hauptordner, sonst modules/<name>
  const b = path.basename(name);
  const p = path.join(OV, `${b}.conf`);
  if (!fs.existsSync(p)) return null;
  const hauptordner = fs.existsSync(path.join(LZ, `${b}.conf`)) || fs.existsSync(path.join(REPO, `${b}.conf`));
  return (hauptordner ? name === b : name === `modules/${b}`) ? p : null;
}
function lesen(p) {   // Schlüssel → { wert, zeile, beschreibung } (Beschreibung = Kommentarblock direkt darüber)
  const w = {};
  let t;
  try { t = fs.readFileSync(p, 'utf8'); } catch { return null; }
  const z = t.split(/\r?\n/);
  for (let i = 0; i < z.length; i++) {
    const m = z[i].match(/^\s*([A-Za-z0-9_.]+)\s*=\s*(.*?)\s*$/);
    if (!m) continue;
    const kom = [];
    for (let j = i - 1; j >= 0 && j >= i - 40; j--) {
      const k = z[j].match(/^\s*#(.*)$/);
      if (!k) break;
      const s = k[1].replace(/^\s{0,3}/, '');
      if (/^#+$|^-{3,}|^={3,}/.test(s.trim())) break;
      kom.unshift(s);
    }
    // Upstream-Kommentare beginnen mit dem Schlüsselnamen – den weglassen, Text verdichten
    const text = kom.filter((x) => x.trim() && x.trim() !== m[1]).join(' ').replace(/\s+/g, ' ').trim();
    // geheime Schlüssel in jeder Quelle ausblenden (die Laufzeit kommt schon ohne aus sw, Repo/Overrides nicht)
    const geheim = GEHEIM.test(m[1]);
    const wert = geheim && m[2] && !/^""$/.test(m[2]) ? '*** (geheim)' : m[2].replace(/^"(.*)"$/, '$1');
    w[m[1]] = { wert, zeile: i + 1, beschreibung: text.slice(0, 600) };
  }
  return w;
}
function stand() {
  try { return Number(fs.readFileSync(path.join(LZ, 'STAND'), 'utf8').trim()) || null; } catch { return null; }
}

router.use(requireGMLevel(3));

// GET /api/konfiguration – alle Dateien (Vereinigung), je Datei wo sie vorkommt
router.get('/', (req, res) => {
  const lz = new Set(dateien(LZ)); const repo = new Set(dateien(REPO));
  const namen = [...new Set([...lz, ...repo])].sort((a, b) => (a.includes('/') - b.includes('/')) || a.localeCompare(b));
  res.json({
    stand: stand(), laufzeit_da: lz.size > 0,
    dateien: namen.map((n) => ({ name: n, laufzeit: lz.has(n), repo: repo.has(n), override: !!overrideFuer(n) })),
  });
});

function zeilen(name) {
  const lz = lesen(path.join(LZ, `${name}.conf`)) || {};
  const repo = lesen(path.join(REPO, `${name}.conf`)) || {};
  const op = overrideFuer(name);
  const ov = op ? (lesen(op) || {}) : {};
  const schluessel = [...new Set([...Object.keys(lz), ...Object.keys(repo), ...Object.keys(ov)])];
  return schluessel.map((k) => {
    const l = lz[k]; const r = repo[k]; const o = ov[k];
    const gilt = l ? l.wert : (o ? o.wert : r ? r.wert : null);
    let quelle = 'repo';
    if (o && (!l || l.wert === o.wert)) quelle = 'override';
    else if (!r) quelle = 'modul';
    else if (l && r && l.wert !== r.wert) quelle = 'startskript';
    return { schluessel: k, gilt, quelle, repo: r ? r.wert : null, override: o ? o.wert : null,
      beschreibung: (l || r || o).beschreibung || '', zeile: (r || l || o).zeile };
  });
}

// GET /api/konfiguration/datei?name=modules/playerbots
router.get('/datei', (req, res) => {
  const name = String(req.query.name || '');
  if (!/^[A-Za-z0-9_./-]+$/.test(name) || name.includes('..')) return res.status(400).json({ error: 'name' });
  res.json({ name, stand: stand(), zeilen: zeilen(name) });
});

// GET /api/konfiguration/suche?q=MaxPlayerLevel – über alle Dateien (Schlüssel und Beschreibung)
router.get('/suche', (req, res) => {
  const q = String(req.query.q || '').trim().toLowerCase();
  if (q.length < 3) return res.json({ treffer: [] });
  const lz = dateien(LZ); const repo = dateien(REPO);
  const treffer = [];
  for (const n of [...new Set([...lz, ...repo])]) {
    for (const z of zeilen(n)) {
      if (z.schluessel.toLowerCase().includes(q) || z.beschreibung.toLowerCase().includes(q)) treffer.push({ datei: n, ...z });
      if (treffer.length >= 200) break;
    }
    if (treffer.length >= 200) break;
  }
  res.json({ treffer });
});

module.exports = router;
