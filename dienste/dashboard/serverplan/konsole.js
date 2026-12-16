// Konsole (SW-300): englische Gegenstandsnamen aus dem Weltlog → deutscher Name + Nummer für den Link in die Wissens-DB.
//   GET /api/konsole/namen?n=Blended Bean Brew|Heavy Shot|… → { namen: { "Blended Bean Brew": { id, de, seite } } }
// seite = es gibt eine Gegenstandsseite /wissen/?item=<id> (acore_world.sw_wdb_seite). Nur lesend, Ergebnis im Speicher.
const express = require('express');
const { worldPool } = require('../db');

const router = express.Router();
const merk = new Map();   // englischer Name → Treffer oder null

router.get('/namen', async (req, res) => {
  try {
    const namen = [...new Set(String(req.query.n || '').split('|').map((n) => String(n).trim()).filter((n) => n && n.length <= 100))].slice(0, 300);
    const neu = namen.filter((n) => !merk.has(n));
    if (neu.length) {
      for (const n of neu) merk.set(n, null);
      const [rows] = await worldPool.query(
        `SELECT it.entry, it.name, l.Name AS de, (s.id IS NOT NULL) AS seite
           FROM item_template it
           LEFT JOIN item_template_locale l ON l.ID = it.entry AND l.locale = 'deDE'
           LEFT JOIN sw_wdb_seite s ON s.typ = 'i' AND s.id = it.entry
          WHERE it.name IN (?) ORDER BY seite DESC, it.entry`, [neu]);
      for (const r of rows) if (!merk.get(r.name)) merk.set(r.name, { id: r.entry, de: r.de || r.name, seite: !!r.seite });
      if (merk.size > 20000) merk.clear();
    }
    res.json({ namen: Object.fromEntries(namen.map((n) => [n, merk.get(n) || null])) });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// SW-433: Bereiche, Gruppen und Farben – dieselbe Tabelle, nach der die Welt-Konsole (server/weltlog/konsole.pl) zeichnet.
//   GET /api/konsole/bereiche → server/konfig/weltlog/bereiche.json (Kommentarfelder „_…“ weggelassen) + bekannt (SW-562)
const fs = require('fs');
const path = require('path');
// Gebietsnamen (deutsch, meta.json der Livemap) → [Gebiets-Nr., Karte, x, y] für Links auf Wissens-DB/Atlas und Weltkarte.
//   Mitte aus atlas.json (WorldMapArea-Grenzen b = [links, rechts, oben, unten]); Teilgebiete ohne Atlas-Seite nur mit Nummer.
let gebiete = null;
function gebieteLaden() {
  if (gebiete) return gebiete;
  const dir = process.env.SW_LIVEMAP_TILES_DIR || '/srv/livemap/tiles';
  try {
    const areas = JSON.parse(fs.readFileSync(path.join(dir, 'meta.json'), 'utf8')).areas || {};
    let atlas = {};
    try { atlas = JSON.parse(fs.readFileSync(path.join(dir, 'atlas.json'), 'utf8')); } catch { /* ohne Karte */ }
    const g = {};
    for (const [id, name] of Object.entries(areas)) {
      if (!name || name.length < 3) continue;
      const a = atlas[id];
      const eintrag = a && Array.isArray(a.b)
        ? [Number(id), a.map, Math.round((a.b[2] + a.b[3]) / 2), Math.round((a.b[0] + a.b[1]) / 2)]
        : [Number(id)];
      if (!g[name] || (eintrag.length > 1 && g[name].length === 1)) g[name] = eintrag;   // gleiche Namen: Gebiet mit Atlas-Seite gewinnt
    }
    gebiete = g;
  } catch { gebiete = {}; }
  return gebiete;
}
router.get('/bereiche', (req, res) => {
  try {
    const datei = path.join(process.env.CONFIG_PATH || '/configs', 'weltlog', 'bereiche.json');
    const j = JSON.parse(fs.readFileSync(datei, 'utf8'));
    for (const k of Object.keys(j)) if (k.startsWith('_')) delete j[k];
    // SW-562: bekannte Startmeldungen (bekannt.json) gleich mitliefern – der Startblock zählt sie nur
    try {
      const b = JSON.parse(fs.readFileSync(path.join(path.dirname(datei), 'bekannt.json'), 'utf8'));
      j.bekannt = (b.muster || []).map((m) => ({ muster: m.muster, grund: m.grund || '' }));
    } catch { j.bekannt = []; }
    j.gebiete = gebieteLaden();
    res.set('Cache-Control', 'no-cache').json(j);
  } catch (e) { res.status(500).json({ error: e.message }); }
});

module.exports = router;
