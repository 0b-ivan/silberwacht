// Protokoll der Weltereignisse: wann welches Ereignis wirklich lief, wer es gestartet hat und wer dabei online war.
// Der Worldserver merkt sich nur, OB ein Ereignis gerade läuft. mod-sw-livemap schreibt den Zustand jede Minute nach
// acore_characters.sw_livemap_gameevents (active, upd) – das Dashboard vergleicht ihn jede Minute mit den offenen
// Läufen in acore_dashboard.sw_ereignis_lauf und trägt Beginn/Ende ein. Genauigkeit also etwa ±1 Minute;
// Ereignisse unter 2 Minuten Länge (Glockenschläge, L70ETC-Takt) werden nur zufällig erfasst.
const { dashPool } = require('./db');
const log = require('./logger')('ereignislauf');

const CHAR_DB = process.env.CHARACTERS_DB || 'acore_characters';
const AUTH_DB = process.env.AUTH_DB || 'acore_auth';
const BOT_PREFIX = (process.env.SW_NEUSTART_BOTPREFIX || 'RNDBOT').toUpperCase();
const TAKT_MS = 60000;
const VERALTET_S = 180;        // so lange darf upd alt sein, bevor die Welt als „aus“ gilt
const AUFBEWAHREN_TAGE = 1100; // gut drei Jahre – Feiertage einmal im Jahr brauchen mehrere Jahre für Vergleiche

let ready = null;
function ensureTable() {
  if (!ready) {
    ready = dashPool.query(`CREATE TABLE IF NOT EXISTS sw_ereignis_lauf (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      ereignis SMALLINT UNSIGNED NOT NULL,
      beginn DATETIME NOT NULL,
      ende DATETIME NULL,
      beginn_genau TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0: lief schon, als das Protokoll (wieder) zu zählen anfing',
      ende_grund ENUM('beendet','welt_aus','unbekannt') NULL,
      von VARCHAR(64) NULL COMMENT 'Dashboard-Benutzer, wenn kurz vorher im Dashboard gestartet',
      letzte_probe DATETIME NOT NULL,
      proben INT UNSIGNED NOT NULL DEFAULT 0,
      spieler_summe INT UNSIGNED NOT NULL DEFAULT 0, spieler_max SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      bots_summe INT UNSIGNED NOT NULL DEFAULT 0, bots_max SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      quest_spieler SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Spieler mit Saison-Quests dieses Ereignisses (höchster Stand)',
      quest_bots SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      KEY offen (ende), KEY ereignis_beginn (ereignis, beginn)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`)
      // Vergleichswert „normal online“: Proben stundenweise zusammengefasst, unabhängig von Ereignissen
      .then(() => dashPool.query(`CREATE TABLE IF NOT EXISTS sw_ereignis_online (
        stunde DATETIME NOT NULL PRIMARY KEY,
        proben SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        spieler_summe INT UNSIGNED NOT NULL DEFAULT 0,
        bots_summe INT UNSIGNED NOT NULL DEFAULT 0
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`))
      .catch((e) => { ready = null; throw e; });
  }
  return ready;
}

let puls = 0;   // Zeitpunkt (ms) der letzten erfolgreichen Runde in diesem Prozess

async function runde() {
  await ensureTable();
  const [zustand] = await dashPool.query(`SELECT id, active, upd, UNIX_TIMESTAMP() AS jetzt FROM \`${CHAR_DB}\`.sw_livemap_gameevents`);
  const [offen] = await dashPool.query('SELECT id, ereignis FROM sw_ereignis_lauf WHERE ende IS NULL');
  const neuestes = zustand.reduce((m, r) => Math.max(m, Number(r.upd)), 0);
  const jetzt = zustand.length ? Number(zustand[0].jetzt) : Math.floor(Date.now() / 1000);

  // Welt aus (oder mod-sw-livemap schreibt nicht): offene Läufe mit der letzten Probe schließen
  if (!zustand.length || jetzt - neuestes > VERALTET_S) {
    if (offen.length) {
      await dashPool.query("UPDATE sw_ereignis_lauf SET ende = letzte_probe, ende_grund = 'welt_aus' WHERE ende IS NULL");
      log.info(`Welt aus – ${offen.length} offene Läufe geschlossen`);
    }
    puls = 0;
    return;
  }

  // Lücke: Dashboard war weg (Neustart, Absturz). Was jetzt neu auftaucht, kann schon länger laufen.
  if (!puls) {
    const [[p]] = await dashPool.query('SELECT UNIX_TIMESTAMP(MAX(letzte_probe)) AS t FROM sw_ereignis_lauf');
    if (p && p.t && jetzt - Number(p.t) <= VERALTET_S) puls = Number(p.t) * 1000;
  }
  const lueckenlos = puls && Date.now() - puls <= VERALTET_S * 1000;

  const aktiv = new Set(zustand.filter((r) => Number(r.active)).map((r) => Number(r.id)));
  const laufend = new Map(offen.map((r) => [Number(r.ereignis), r.id]));

  // Im Dashboard geschaltet? audit_logs hat die genaue Zeit des Klicks; der Zustand kommt hier bis zu 2 Minuten
  // später an (mod-sw-livemap schreibt minütlich, diese Runde liest minütlich). Zeiten immer von MySQL, nie aus dem Container (UTC).
  const geklickt = async (aktion) => {
    const [rows] = await dashPool.query(
      `SELECT details, username, created_at FROM audit_logs WHERE action = ? AND success = 1
        AND created_at >= NOW() - INTERVAL 5 MINUTE ORDER BY created_at`, [aktion]);
    return new Map(rows.map((h) => [Number(String(h.details).replace(/^event \w+ /, '')), h]));
  };

  const zu = offen.filter((r) => !aktiv.has(Number(r.ereignis)));
  if (zu.length) {
    if (lueckenlos) {
      const stopp = await geklickt('ereignis.stopp');
      for (const r of zu) {
        const s = stopp.get(Number(r.ereignis));
        await dashPool.query(
          "UPDATE sw_ereignis_lauf SET ende = GREATEST(beginn, COALESCE(?, NOW())), ende_grund = 'beendet' WHERE id = ?", [s ? s.created_at : null, r.id]);
      }
    } else {
      // nach einer Lücke ist nur sicher, dass es bis zur letzten Probe lief
      await dashPool.query("UPDATE sw_ereignis_lauf SET ende = letzte_probe, ende_grund = 'unbekannt' WHERE id IN (?)", [zu.map((r) => r.id)]);
    }
  }
  const neu = [...aktiv].filter((id) => !laufend.has(id));
  if (neu.length) {
    const start = await geklickt('ereignis.start');
    for (const id of neu) {
      const h = start.get(id);
      await dashPool.query(
        'INSERT INTO sw_ereignis_lauf (ereignis, beginn, beginn_genau, von, letzte_probe) VALUES (?, COALESCE(?, NOW()), ?, ?, NOW())',
        [id, h ? h.created_at : null, h || lueckenlos ? 1 : 0, h ? h.username : null]);
    }
  }

  // Probe: wer ist online, wer hat Saison-Quests der laufenden Ereignisse
  const [[o]] = await dashPool.query(
    `SELECT COALESCE(SUM(UPPER(a.username) NOT LIKE ?), 0) AS spieler, COALESCE(SUM(UPPER(a.username) LIKE ?), 0) AS bots
       FROM \`${CHAR_DB}\`.characters c JOIN \`${AUTH_DB}\`.account a ON a.id = c.account WHERE c.online = 1`,
    [`${BOT_PREFIX}%`, `${BOT_PREFIX}%`]);
  const sp = Number(o.spieler); const bo = Number(o.bots);
  await dashPool.query(
    `INSERT INTO sw_ereignis_online (stunde, proben, spieler_summe, bots_summe) VALUES (DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), 1, ?, ?)
     ON DUPLICATE KEY UPDATE proben = proben + 1, spieler_summe = spieler_summe + VALUES(spieler_summe), bots_summe = bots_summe + VALUES(bots_summe)`,
    [sp, bo]);
  if (aktiv.size) {
    await dashPool.query(
      `UPDATE sw_ereignis_lauf SET letzte_probe = NOW(), proben = proben + 1,
              spieler_summe = spieler_summe + ?, spieler_max = GREATEST(spieler_max, ?),
              bots_summe = bots_summe + ?, bots_max = GREATEST(bots_max, ?)
        WHERE ende IS NULL`, [sp, sp, bo, bo]);
    const [quest] = await dashPool.query(
      `SELECT s.event, COUNT(DISTINCT CASE WHEN UPPER(a.username) NOT LIKE ? THEN s.guid END) AS spieler,
              COUNT(DISTINCT CASE WHEN UPPER(a.username) LIKE ? THEN s.guid END) AS bots
         FROM \`${CHAR_DB}\`.character_queststatus_seasonal s
         JOIN \`${CHAR_DB}\`.characters c ON c.guid = s.guid JOIN \`${AUTH_DB}\`.account a ON a.id = c.account
        WHERE s.event IN (?) GROUP BY s.event`, [`${BOT_PREFIX}%`, `${BOT_PREFIX}%`, [...aktiv]]);
    for (const q of quest) {
      await dashPool.query(
        `UPDATE sw_ereignis_lauf SET quest_spieler = GREATEST(quest_spieler, ?), quest_bots = GREATEST(quest_bots, ?)
          WHERE ende IS NULL AND ereignis = ?`, [Number(q.spieler), Number(q.bots), Number(q.event)]);
    }
  }
  puls = Date.now();
}

let gestartet = false;
function start() {
  if (gestartet) return;
  gestartet = true;
  let laeuft = false;
  const tick = async () => {
    if (laeuft) return;
    laeuft = true;
    try { await runde(); } catch (e) { log.error('Runde fehlgeschlagen:', e.message); } finally { laeuft = false; }
  };
  setTimeout(tick, 10000).unref();
  setInterval(tick, TAKT_MS).unref();
  // einmal am Tag aufräumen
  setInterval(() => {
    dashPool.query('DELETE FROM sw_ereignis_lauf WHERE beginn < NOW() - INTERVAL ? DAY', [AUFBEWAHREN_TAGE]).catch(() => {});
    dashPool.query('DELETE FROM sw_ereignis_online WHERE stunde < NOW() - INTERVAL ? DAY', [AUFBEWAHREN_TAGE]).catch(() => {});
  }, 86400000).unref();
}

module.exports = { start, ensureTable };
