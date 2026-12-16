// Welt-Statistik (SW-299): Das Weltlog hat keine Zeitstempel – darum liest dieser Sammler /sw/logs/Server.log jede Minute
// ab der letzten Stelle weiter (Stelle samt Datei-Kennung in sw_plan_settings, übersteht Neustarts der Verwaltung,
// erkennt die Rotation beim Weltstart) und zählt die Ereignisse je Stunde nach acore_dashboard.sw_welt_statistik.
// Bots mit Hängern je Tag nach sw_welt_bot; der letzte „Bots status“-Block als Zustand (sw_plan_settings weltstat_zustand).
// SW-435 Lebensglut: Glut im Schnitt und „in Not“ aus acore_characters.sw_lg_verlauf (stündlich), Almosen, Pfand, Diebstahl,
// Festnahmen aus sw_lg_ereignis (mit Zeit, 90 Tage), Mahlzeiten und Schlaf als Zuwachs der Tageszähler sw_lg_tag je Minute
// (art lg_mahlzeit/lg_schlaf in sw_welt_statistik; zählt erst ab dem ersten Lauf, Stand in sw_plan_settings weltstat_lg).
//   GET /api/weltstatistik – Summen 24 h + Vortag, Stundenreihe 48 h, Bots mit Hängern, Zustand (jede GM-Stufe), Lebensglut
const express = require('express');
const fs = require('fs');
const { dashPool, charPool } = require('../db');
const log = require('../logger')('weltstatistik');

const router = express.Router();
const DATEI = process.env.SW_WELTLOG || '/sw/logs/Server.log';
const ARTEN = [   // [art, Muster] – Reihenfolge = Anzeige
  ['schiff', / ist an Bord \(/],
  ['bahn', / steigt ein \(/],
  ['flug', /^\[(?:SW|SW) Schiff\] \S+ fliegt: /],
  ['ziel', / – Reise am Ziel/],
  ['abbruch', / – Reise abgebrochen/],
  ['ohne_fortschritt', / plant neu \(kein Fortschritt/],
  ['essen', /^(?:SW Essen: |\[SW Essen\] )/],
  ['auktion', /^\[BotAuction\] /],
  ['schlachtfeld', /> queued (WSG|AB|AV|EY|SA|IC)\b/],
];
const BOT = /^\[(?:SW|SW) Schiff\] (\S+) (?:plant neu \(kein Fortschritt|– Reise abgebrochen)/;
// SW-433: Zeilen tragen vorn „Zeit Stufe [Bereich] “ (Appender-Flags); eigene Meldungen heißen „[SW …]“ statt „[SW …]“
const PRAEFIX = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [A-Z]+ \[[^\]]+\] /;

// Lebensglut (SW-435): [art, Ereignis-Arten in sw_lg_ereignis] bzw. [art, Tageszähler in sw_lg_tag] – Reihenfolge = Anzeige
const LG_EREIGNIS = [
  ['lg_almosen', ['almosen_bekommen']],
  ['lg_pfand', ['pfand']],
  ['lg_diebstahl', ['diebstahl']],
  ['lg_haft', ['verhaftet', 'gefasst']],
];
// Tageszähler [Tabelle, art, Zähler-Arten]: Lebensglut in sw_lg_tag, Handel (0104) und Stadtgespräch (0105) in sw_bot_essen
const LG_TAG = [
  ['sw_lg_tag', 'lg_mahlzeit', ['mahlzeit_essen', 'mahlzeit_trinken']],
  ['sw_lg_tag', 'lg_schlaf', ['schlaf_gasthaus', 'nickerchen_drinnen', 'nickerchen_draussen', 'nachtruhe_drinnen', 'nachtruhe_zimmer', 'nachtruhe_draussen', 'spieler_nickerchen']],
  ['sw_bot_essen', 'lg_handel', ['handel_nah', 'handel_fern']],
  ['sw_bot_essen', 'lg_gespraech', ['stadt_faden']],
];
const LG_ARTEN = ['lg_glut', 'lg_not', 'lg_mahlzeit', 'lg_schlaf', 'lg_almosen', 'lg_pfand', 'lg_diebstahl', 'lg_haft', 'lg_handel', 'lg_gespraech'];

let bereit = null;
function tabellen() {
  if (!bereit) {
    bereit = (async () => {
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_welt_statistik (
        stunde DATETIME NOT NULL, art VARCHAR(24) NOT NULL, anzahl INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (stunde, art))`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_welt_bot (
        tag DATE NOT NULL, bot VARCHAR(24) NOT NULL, art VARCHAR(24) NOT NULL, anzahl INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (tag, bot, art))`);
    })().catch((e) => { bereit = null; throw e; });
  }
  return bereit;
}
async function wert(k) {
  const [[r]] = await dashPool.query('SELECT v FROM sw_plan_settings WHERE k=?', [k]);
  return r ? r.v : '';
}
async function setze(k, v) {
  await dashPool.query('INSERT INTO sw_plan_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [k, String(v).slice(0, 2000)]);
}

let laeuft = false;
async function sammeln() {
  if (laeuft) return;
  laeuft = true;
  try {
    await tabellen();
    let st;
    try { st = fs.statSync(DATEI); } catch { return; }
    const [ino, pos] = (await wert('weltstat_pos')).split(':').map(Number);
    // Erster Lauf: am Dateiende anfangen (nicht nachzählen); neue Datei (Weltstart) oder kürzer: von vorn
    let ab = pos;
    if (!ino) ab = st.size;
    else if (ino !== st.ino || st.size < pos) ab = 0;
    if (st.size <= ab) { await setze('weltstat_pos', `${st.ino}:${ab}`); return; }
    const bis = Math.min(st.size, ab + 32 * 1024 * 1024);   // höchstens 32 MB je Minute
    const fd = fs.openSync(DATEI, 'r');
    const buf = Buffer.alloc(bis - ab);
    fs.readSync(fd, buf, 0, buf.length, ab);
    fs.closeSync(fd);
    const text = buf.toString('utf8');
    const ende = text.lastIndexOf('\n');
    if (ende < 0) return;
    const zeilen = text.slice(0, ende).split('\n');
    const zaehl = {}; const bots = {};
    let zustand = null;
    for (let i = 0; i < zeilen.length; i++) {
      const z = zeilen[i].replace(/\x1b\[[0-9;]*m/g, '').replace(PRAEFIX, '');
      for (const [art, re] of ARTEN) if (re.test(z)) zaehl[art] = (zaehl[art] || 0) + 1;
      const b = BOT.exec(z);
      if (b) { const art = z.includes('abgebrochen') ? 'abbruch' : 'ohne_fortschritt'; const k = `${b[1]}|${art}`; bots[k] = (bots[k] || 0) + 1; }
      if (z.startsWith('Bots status:')) {
        zustand = {};
        for (let j = i + 1; j < i + 12 && j < zeilen.length; j++) {
          const m = zeilen[j].replace(PRAEFIX, '').match(/^\s+([A-Za-z ]+):\s*(\d+)\s*$/);
          if (!m) break;
          zustand[m[1].trim()] = Number(m[2]);
        }
      }
    }
    const [[{ stunde }]] = await dashPool.query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00') AS stunde");
    for (const [art, n] of Object.entries(zaehl)) {
      await dashPool.query('INSERT INTO sw_welt_statistik (stunde, art, anzahl) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE anzahl = anzahl + VALUES(anzahl)', [stunde, art, n]);
    }
    for (const [k, n] of Object.entries(bots)) {
      const [bot, art] = k.split('|');
      await dashPool.query('INSERT INTO sw_welt_bot (tag, bot, art, anzahl) VALUES (CURDATE(), ?, ?, ?) ON DUPLICATE KEY UPDATE anzahl = anzahl + VALUES(anzahl)', [bot.slice(0, 24), art, n]);
    }
    if (zustand && Object.keys(zustand).length) await setze('weltstat_zustand', JSON.stringify({ t: Date.now(), ...zustand }));
    await setze('weltstat_pos', `${st.ino}:${ab + Buffer.byteLength(text.slice(0, ende + 1), 'utf8')}`);
    // aufräumen: Stunden älter als 90 Tage, Bots älter als 30 Tage
    if (Math.random() < 0.02) {
      await dashPool.query('DELETE FROM sw_welt_statistik WHERE stunde < NOW() - INTERVAL 90 DAY');
      await dashPool.query('DELETE FROM sw_welt_bot WHERE tag < CURDATE() - INTERVAL 30 DAY');
    }
  } catch (e) {
    log.warn(`Sammeln: ${e.message}`);
  } finally {
    laeuft = false;
  }
}
// Zuwachs der Lebensglut-Tageszähler seit dem letzten Lauf in die laufende Stunde buchen
let lgLaeuft = false;
async function lgSammeln() {
  if (lgLaeuft) return;
  lgLaeuft = true;
  try {
    await tabellen();
    const [[{ heute }]] = await charPool.query("SELECT DATE_FORMAT(CURDATE(), '%Y-%m-%d') AS heute");
    const jetzt = {};
    for (const tabelle of [...new Set(LG_TAG.map(([t]) => t))]) {
      const alle = LG_TAG.filter(([t]) => t === tabelle).flatMap(([, , a]) => a);
      try {
        const [rows] = await charPool.query(
          `SELECT DATE_FORMAT(tag, '%Y-%m-%d') AS tag, art, anzahl FROM ${tabelle} WHERE tag >= CURDATE() - INTERVAL 1 DAY AND art IN (?)`, [alle]);
        for (const r of rows) jetzt[`${r.tag}|${r.art}`] = Number(r.anzahl);
      } catch (e) {
        if (!/doesn't exist/.test(e.message)) throw e;   // ohne den Patch keine Tabelle
      }
    }
    let alt = null;
    try { alt = JSON.parse(await wert('weltstat_lg') || 'null'); } catch { /* neu */ }
    // Seit wann jede Kachel zählt; ältere Stände kannten nur Mahlzeiten und Schlaf (Start in weltstat_lg_seit)
    const altSeit = Number(await wert('weltstat_lg_seit')) || Date.now();
    const seit = (alt && alt.seit) || (alt ? { lg_mahlzeit: altSeit, lg_schlaf: altSeit } : {});
    const gezaehlt = new Set(Object.keys(seit));
    // Erster Lauf oder zu alter Stand (Verwaltung lange aus): nur merken, nicht nachzählen – sonst ein Ausschlag in einer Stunde.
    // Ebenso eine neu hinzugekommene Kachel: ihr Tagesstand bis jetzt wird nur gemerkt.
    const gestern = new Date(`${heute}T12:00:00Z`); gestern.setUTCDate(gestern.getUTCDate() - 1);
    if (alt && alt.heute >= gestern.toISOString().slice(0, 10)) {
      const zaehl = {};
      for (const [k, n] of Object.entries(jetzt)) {
        const art = k.split('|')[1];
        const lg = LG_TAG.find(([, , a]) => a.includes(art))[1];
        if (!gezaehlt.has(lg)) continue;
        const d = n - ((alt.z && alt.z[k]) || 0);   // fehlt im Stand (neuer Tag, neue Art) = war 0
        if (d > 0) zaehl[lg] = (zaehl[lg] || 0) + d;
      }
      const [[{ stunde }]] = await dashPool.query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00') AS stunde");
      for (const [art, n] of Object.entries(zaehl)) {
        await dashPool.query('INSERT INTO sw_welt_statistik (stunde, art, anzahl) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE anzahl = anzahl + VALUES(anzahl)', [stunde, art, n]);
      }
    }
    for (const [, lg] of LG_TAG) if (!seit[lg]) seit[lg] = Date.now();
    await setze('weltstat_lg', JSON.stringify({ heute, seit, z: jetzt }));
  } catch (e) {
    log.warn(`Lebensglut sammeln: ${e.message}`);
  } finally {
    lgLaeuft = false;
  }
}

// Lebensglut für die Seite: Glut/Not je Stunde, Ereignisse 24 h + Vortag und je Stunde (48 h)
async function lebensglut() {
  try {
    const [verlauf] = await charPool.query(
      `SELECT DATE_FORMAT(FROM_UNIXTIME(stunde), '%Y-%m-%d %H:00') AS stunde, bots, glut, l0, l1, l2, l3, l4, l5, l6
         FROM sw_lg_verlauf WHERE stunde >= UNIX_TIMESTAMP() - 49 * 3600 ORDER BY stunde`);
    const stunden = verlauf.map((r) => {
      const l = [0, 1, 2, 3, 4, 5, 6].map((i) => Number(r[`l${i}`] || 0));
      const alle = l.reduce((a, b) => a + b, 0);
      return { stunde: r.stunde, bots: Number(r.bots), glut: Number(r.glut), not: alle ? ((l[3] + l[4] + l[5] + l[6]) * 100) / alle : null };
    });
    const arten = LG_EREIGNIS.flatMap(([, a]) => a);
    const artVon = (e) => LG_EREIGNIS.find(([, a]) => a.includes(e))[0];
    const [summen] = await charPool.query(
      `SELECT art, SUM(zeit >= UNIX_TIMESTAMP() - 86400) AS h24, SUM(zeit < UNIX_TIMESTAMP() - 86400) AS vortag
         FROM sw_lg_ereignis WHERE zeit >= UNIX_TIMESTAMP() - 172800 AND art IN (?) GROUP BY art`, [arten]);
    const [reihe] = await charPool.query(
      `SELECT DATE_FORMAT(FROM_UNIXTIME(zeit - zeit % 3600), '%Y-%m-%d %H:00') AS stunde, art, COUNT(*) AS anzahl
         FROM sw_lg_ereignis WHERE zeit >= UNIX_TIMESTAMP() - 172800 AND art IN (?) GROUP BY stunde, art`, [arten]);
    const s = {}; const r = {};
    for (const x of summen) { const a = artVon(x.art); s[a] = s[a] || { art: a, h24: 0, vortag: 0 }; s[a].h24 += Number(x.h24); s[a].vortag += Number(x.vortag); }
    for (const x of reihe) { const k = `${x.stunde}|${artVon(x.art)}`; r[k] = (r[k] || 0) + Number(x.anzahl); }
    let seit = {};
    try { seit = (JSON.parse(await wert('weltstat_lg') || 'null') || {}).seit || {}; } catch { /* keiner */ }
    return {
      arten: LG_ARTEN, stunden, seit,
      summen: Object.values(s),
      reihe: Object.entries(r).map(([k, anzahl]) => { const [stunde, art] = k.split('|'); return { stunde, art, anzahl }; }),
    };
  } catch (e) {
    if (!/doesn't exist/.test(e.message)) log.warn(`Lebensglut lesen: ${e.message}`);
    return null;
  }
}

setTimeout(sammeln, 15000);
setInterval(sammeln, 60000);
setTimeout(lgSammeln, 20000);
setInterval(lgSammeln, 60000);

router.get('/', async (req, res) => {
  try {
    await tabellen();
    const [summen] = await dashPool.query(
      `SELECT art, SUM(IF(stunde >= NOW() - INTERVAL 24 HOUR, anzahl, 0)) AS h24,
              SUM(IF(stunde < NOW() - INTERVAL 24 HOUR, anzahl, 0)) AS vortag
         FROM sw_welt_statistik WHERE stunde >= NOW() - INTERVAL 48 HOUR GROUP BY art`);
    const [reihe] = await dashPool.query(
      `SELECT DATE_FORMAT(stunde, '%Y-%m-%d %H:00') AS stunde, art, anzahl FROM sw_welt_statistik
        WHERE stunde >= NOW() - INTERVAL 48 HOUR ORDER BY stunde`);
    const [bots] = await dashPool.query(
      `SELECT bot, SUM(IF(art='ohne_fortschritt', anzahl, 0)) AS ohne_fortschritt, SUM(IF(art='abbruch', anzahl, 0)) AS abbruch
         FROM sw_welt_bot WHERE tag >= CURDATE() - INTERVAL 1 DAY GROUP BY bot
        ORDER BY ohne_fortschritt + abbruch DESC LIMIT 15`);
    const [[seit]] = await dashPool.query('SELECT DATE_FORMAT(MIN(stunde), \'%Y-%m-%d %H:00\') AS t FROM sw_welt_statistik');
    let zustand = null;
    try { zustand = JSON.parse(await wert('weltstat_zustand') || 'null'); } catch { /* keiner */ }
    const lg = await lebensglut();
    if (lg) { summen.push(...lg.summen); reihe.push(...lg.reihe); }   // Ereignis-Arten wie die übrigen Kacheln
    res.json({ arten: ARTEN.map(([a]) => a), summen, reihe, bots, zustand, seit: seit ? seit.t : null,
      lebensglut: lg ? { arten: lg.arten, stunden: lg.stunden, seit: lg.seit } : null });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

module.exports = router;
