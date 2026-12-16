// SW-636 „Blick in den Kopf“: alles, was ein Bot gerade will, fühlt und zuletzt erlebt hat – für den Reiter „Kopf“ auf der
// Charakterseite. Nur lesend. Quellen (Schlüssel = Charakter-GUID):
//   Jetzt:     sw_bot_absicht (Absicht + Grund, 0141), sw_bot_gemuet/-wesen (0138), sw_bot_ziel + sw_zielkatalog (0140/0144),
//              sw_lg_zustand (Lebensglut 0100), sw_bot_sucht (0158), sw_navi_route (0058), sw_bot_kredit (0034),
//              sw_verbindlichkeit (mod-sw-verbindlichkeiten), sw_spieler.heute (Tagesplan des Hüters)
//   Verlauf:   sw_bot_erlebnis, sw_lg_ereignis, mod_ollama_chat_history, mod_pbc_memories, sw_spieler.tagebuch/
//              gedaechtnis, sw_verbindlichkeit (Änderungen) und Weltlog-Zeilen mit dem Namen (welt.jsonl + gedrehte Dateien)
// Das Denk-Protokoll (Aktionswahl mit Grund, SW-637) kommt später als eigene Tabelle dazu.
const express = require('express');
const fs = require('fs');
const path = require('path');
const { charPool } = require('../db');
const { requireGMLevel } = require('../middleware/auth');

const router = express.Router();
const LOG_DIR = process.env.SW_LOG_DIR || '/sw/logs';
const SPIELER_DB = process.env.SW_SPIELER_DB || 'sw_spieler';
const AUTH_DB = process.env.AUTH_DB || 'acore_auth';
const MB = 1024 * 1024;

// Abfrage, die bei fehlender Tabelle (Modul/Patch nicht da) leer bleibt statt die ganze Seite zu kippen
async function q(sql, args) {
  try { const [rows] = await charPool.query(sql, args); return rows; } catch (e) {
    if (['ER_NO_SUCH_TABLE', 'ER_BAD_FIELD_ERROR', 'ER_BAD_DB_ERROR', 'ER_DBACCESS_DENIED_ERROR'].includes(e.code)) return [];
    throw e;
  }
}
const eins = async (sql, args) => (await q(sql, args))[0] || null;

// ------------------------------------------------------------ Weltlog
// Neueste Dateien zuerst (welt.jsonl, dann welt.jsonl.<Datum>), gepackte (.gz) bleiben außen vor. Höchstens „budget“ MB
// lesen, höchstens „max“ Treffer. Gedrehte Dateien ändern sich nicht mehr: deren Treffer je Name merken, damit die
// Auto-Aktualisierung (alle 10 s) nur die laufende welt.jsonl neu liest.
const cache = new Map();
function logDateien() {
  let namen = [];
  try { namen = fs.readdirSync(LOG_DIR); } catch { return []; }
  return namen.filter((n) => n === 'welt.jsonl' || (n.startsWith('welt.jsonl.') && !n.endsWith('.gz')))
    .map((n) => { const p = path.join(LOG_DIR, n); try { const st = fs.statSync(p); return { p, n, mtime: st.mtimeMs, size: st.size }; } catch { return null; } })
    .filter(Boolean).sort((a, b) => b.mtime - a.mtime);
}
function zeileLesen(roh) {
  try {
    const j = JSON.parse(roh);
    return { t: Date.parse(j.timestamp) / 1000 || 0, stufe: j.severity_text || '', logger: j.attributes?.logger || '', bereich: j.attributes?.bereich || '', text: String(j.body || '') };
  } catch {
    return { t: 0, stufe: '', logger: '', bereich: '', text: roh };
  }
}
function dateiDurchsuchen(d, laenge, name, re) {
  const schluessel = `${d.p}|${d.size}|${d.mtime}|${laenge}|${name}`;
  const alt = cache.get(schluessel);
  if (alt) return alt;
  const fd = fs.openSync(d.p, 'r');
  const buf = Buffer.alloc(laenge);
  try { fs.readSync(fd, buf, 0, laenge, d.size - laenge); } finally { fs.closeSync(fd); }
  const zeilen = buf.toString('utf8').split('\n');
  if (laenge < d.size) zeilen.shift();   // angeschnittene erste Zeile
  const treffer = [];
  for (const z of zeilen) {
    if (!z || !z.includes(name)) continue;    // schneller Vorfilter
    const e = zeileLesen(z);
    if (re.test(e.text)) treffer.push(e);
  }
  const erste = zeilen.find((z) => z.startsWith('{'));
  const ergebnis = { treffer, ab: erste ? zeileLesen(erste).t : null };
  if (d.n !== 'welt.jsonl') {
    cache.set(schluessel, ergebnis);
    while (cache.size > 400) cache.delete(cache.keys().next().value);
  }
  return ergebnis;
}
function weltlog(name, budgetMb, max) {
  const re = new RegExp(`(?<![\\p{L}\\p{N}])${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\\p{L}\\p{N}])`, 'u');
  let treffer = [];
  let gelesen = 0; let dateien = 0; let ab = null;
  for (const d of logDateien()) {
    if (gelesen >= budgetMb * MB || treffer.length >= max) break;
    const laenge = Math.min(d.size, 64 * MB);   // ganze Dateien (stabiler Zwischenspeicher), höchstens 64 MB je Datei
    const e = dateiDurchsuchen(d, laenge, name, re);
    gelesen += laenge; dateien++;
    treffer = e.treffer.concat(treffer);
    if (e.ab) ab = e.ab;
  }
  return { zeilen: treffer.slice(-max), gelesenMb: Math.round(gelesen / MB), dateien, ab };
}

// ------------------------------------------------------------ Route
router.get('/:guid', requireGMLevel(1), async (req, res) => {
  const guid = parseInt(req.params.guid, 10);
  if (!guid) return res.status(400).json({ error: 'Ungültige GUID' });
  const tief = req.query.tief === '1';
  const limit = Math.min(Number(req.query.limit) || 200, 1000);
  try {
    const ch = await eins(
      `SELECT c.guid, c.name, c.level, c.online, c.map, c.zone, c.position_x AS x, c.position_y AS y, c.money, a.username
         FROM characters c LEFT JOIN \`${AUTH_DB}\`.account a ON a.id = c.account WHERE c.guid = ?`, [guid]);
    if (!ch) return res.status(404).json({ error: 'Charakter nicht gefunden' });
    const bot = /^RNDBOT/i.test(ch.username || '');
    delete ch.username;

    const [absicht, gemuet, wesen, ziele, glut, sucht, navi, kredit, termine, heute] = await Promise.all([
      eins('SELECT absicht, grund, text, ziel, schritt, punkte, seit, aktualisiert FROM sw_bot_absicht WHERE guid = ?', [guid]),
      eins('SELECT laune, zuversicht, spass, gesellig, anlass, anlass_ts, ts FROM sw_bot_gemuet WHERE guid = ?', [guid]),
      eins('SELECT mut, gesellig, fleiss, gier, neugier, wert, quelle, herkunft, seit FROM sw_bot_wesen WHERE guid = ?', [guid]),
      q(`SELECT z.id, z.ebene, z.katalog, z.param, z.zielwert, z.start, z.ist, z.fortschritt, z.stand, z.quelle, z.grund, z.frist, z.seit, z.ende,
                k.name, k.gruppe, k.einheit
           FROM sw_bot_ziel z LEFT JOIN sw_zielkatalog k ON k.id = z.katalog
          WHERE z.guid = ? ORDER BY (z.stand = 'aktiv') DESC, z.seit DESC LIMIT 20`, [guid]),
      eins(`SELECT glut, lage, gold, schuld, tagwerk, zone, mahlzeiten, letzte_mahlzeit, letzter_schlaf, schlaf_ort, pleite_seit,
                   landstreicher_seit, ts FROM sw_lg_zustand WHERE guid = ?`, [guid]),
      eins('SELECT stufe, seit, abende, letzter_abend, trocken_seit, heimat, ts FROM sw_bot_sucht WHERE guid = ?', [guid]),
      eins('SELECT grund, ziel_map, ziel_x, ziel_y, abschnitt, abschnitte, punkte, upd FROM sw_navi_route WHERE guid = ?', [guid]),
      eins('SELECT schuld, geliehen, getilgt, seit, zuletzt FROM sw_bot_kredit WHERE guid = ?', [guid]),
      q(`SELECT id, spieler_name, art, ort, termin, minuten, frist, erstellt, geaendert, zustand, grund
           FROM sw_verbindlichkeit WHERE bot = ? ORDER BY geaendert DESC LIMIT 30`, [guid]),
      q(`SELECT von, bis, vorhaben, dauer, grund, quelle FROM \`${SPIELER_DB}\`.heute WHERE guid = ? ORDER BY von DESC LIMIT 12`, [guid]),
    ]);

    // Verlauf: alle Quellen auf {t, quelle, art, text, ...} bringen und nach Zeit sortieren
    const [erlebnis, lgEreignis, chat, erinnerung, tagebuch, gedaechtnis] = await Promise.all([
      q('SELECT zeit AS t, art, wichtig, partner, zone, text FROM sw_bot_erlebnis WHERE guid = ? ORDER BY zeit DESC LIMIT ?', [guid, limit]),
      q(`SELECT zeit AS t, art, kupfer, partner_name, zone, text, (guid = ?) AS selbst FROM sw_lg_ereignis
          WHERE guid = ? OR partner = ? ORDER BY zeit DESC LIMIT ?`, [guid, guid, guid, limit]),
      q(`SELECT UNIX_TIMESTAMP(h.timestamp) AS t, h.player_message, h.bot_reply, c.name AS spieler
           FROM mod_ollama_chat_history h LEFT JOIN characters c ON c.guid = h.player_guid
          WHERE h.bot_guid = ? ORDER BY h.id DESC LIMIT ?`, [guid, limit]),
      q('SELECT UNIX_TIMESTAMP(created_at) AS t, memory_text, importance FROM mod_pbc_memories WHERE bot_guid = ? ORDER BY id DESC LIMIT ?', [guid, limit]),
      q(`SELECT erstellt AS t, tag, text, quelle, wichtig FROM \`${SPIELER_DB}\`.tagebuch WHERE guid = ? ORDER BY tag DESC LIMIT 30`, [guid]),
      q(`SELECT UNIX_TIMESTAMP(seit) AS t, art, text, wichtig, kanal, von, ort FROM \`${SPIELER_DB}\`.gedaechtnis
          WHERE guid = ? ORDER BY seit DESC LIMIT ?`, [guid, limit]),
    ]);
    const log = weltlog(ch.name, tief ? 400 : 60, limit * 2);

    const verlauf = [
      ...erlebnis.map((r) => ({ t: r.t, quelle: 'erlebnis', art: r.art, text: r.text, wichtig: r.wichtig, zone: r.zone })),
      ...lgEreignis.map((r) => ({ t: r.t, quelle: 'glut', art: r.art, text: r.text || r.art, kupfer: r.kupfer, partner: r.partner_name, selbst: !!r.selbst })),
      ...chat.flatMap((r) => [
        r.player_message ? { t: r.t, quelle: 'chat', art: 'gehört', text: r.player_message, partner: r.spieler } : null,
        r.bot_reply ? { t: r.t, quelle: 'chat', art: 'gesagt', text: r.bot_reply, partner: r.spieler } : null,
      ].filter(Boolean)),
      ...erinnerung.map((r) => ({ t: r.t, quelle: 'erinnerung', art: `Wichtigkeit ${r.importance}`, text: r.memory_text })),
      ...tagebuch.map((r) => ({ t: r.t, quelle: 'tagebuch', art: String(r.tag).slice(0, 10), text: r.text })),
      ...gedaechtnis.map((r) => ({ t: r.t, quelle: 'gedaechtnis', art: r.art, text: r.text, partner: r.von })),
      ...termine.map((r) => ({ t: r.geaendert || r.erstellt, quelle: 'termin', art: r.zustand, text: `${r.art}${r.ort ? ` – ${r.ort}` : ''}${r.spieler_name ? ` mit ${r.spieler_name}` : ''}${r.grund ? ` (${r.grund})` : ''}` })),
      ...heute.map((r) => ({ t: r.von, quelle: 'plan', art: r.quelle, text: `${r.vorhaben}${r.grund ? ` – ${r.grund}` : ''}` })),
      ...log.zeilen.map((r) => ({ t: r.t, quelle: 'log', art: r.bereich || r.logger, text: r.text, stufe: r.stufe })),
    ].filter((e) => e.t).sort((a, b) => b.t - a.t);

    res.json({
      jetzt: Math.floor(Date.now() / 1000),
      char: ch, bot, absicht, gemuet, wesen, ziele, glut, sucht, navi, kredit, termine, heute,
      verlauf: verlauf.slice(0, limit * 3),
      log: { gelesenMb: log.gelesenMb, dateien: log.dateien, ab: log.ab, treffer: log.zeilen.length },
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
