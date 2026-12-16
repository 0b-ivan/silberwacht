// Seite "Nachtspuk": die AzerothGhost-Testsuite (e2e/) jede Nacht als Weltereignis "Ruhelose Geister von Karazhan".
// Hier: Einstellungen, Testauswahl (Katalog), Start/Abbruch, Läufe mit Ergebnissen und Funden.
// Ausgeführt wird auf dem Host von e2e/tools/spuk-nacht.sh (systemd sw-spuk.timer, alle 5 Minuten): liest Einstellungen
// und Auswahl aus diesen Tabellen und schreibt Lauf, Ergebnisse und Funde zurück. Keine KI-Tests (Tag llm), keine Bots.
const express = require('express');
const { requireGMLevel } = require('../middleware/auth');
const { dashPool } = require('../db');
const { audit } = require('../audit');

const router = express.Router();

// phase: lesend (ohne Login ins Spiel) | spiel (Geister, über werkzeuge/spuk.sh mit Aufräumen) | nachher (Logprüfung)
// erweiterung: ab welcher Stufe der Test Sinn hat (0 Classic, 1 TBC, 2 WotLK) – darunter wird er übersprungen
const KATALOG = [
  // Grundlagen
  ['Unit', 'internal', 'lesend', 'Grundlagen', 'Offline-Tests des Hilfspakets (Chat-Parser, Deutsch-Prüfung)', 0],
  // Datenbank (nur lesend)
  ['TestDB_Consistency', 'dbcheck', 'lesend', 'Datenbank', 'Gegenstände doppelt in Post/Auktion/Inventar, verwaiste Einträge, leere Gruppen', 0],
  ['TestDB_StaleTestGroups', 'dbcheck', 'lesend', 'Datenbank', 'Gruppen mit Leiter offline und Mitglied online', 0],
  ['TestDB_NewFeatures', 'dbcheck', 'lesend', 'Datenbank', 'AH-Bot-Vorlagen, Lore-Codex/Chronik ohne Zeichensalat, Weltkarte/Kalender aktuell, Nemesis-Grenzen', 0],
  ['TestDB_DailyPopulation', 'dbcheck', 'lesend', 'Datenbank', 'Bot-Bevölkerung entspricht dem Tagesablauf', 0],
  ['TestDB_BotAuctions', 'dbcheck', 'lesend', 'Datenbank', 'Auktionen der Bots plausibel', 0],
  ['TestDB_RoadNetwork', 'dbcheck', 'lesend', 'Datenbank', 'Straßennetz der Bots vollständig', 0],
  ['TestDB_AnsageTables', 'dbcheck', 'lesend', 'Datenbank', 'Schalter der Ansagen (Sensenmann, Stufenaufstieg …)', 0],
  ['TestDB_PBCRelationships', 'dbcheck', 'lesend', 'Datenbank', 'Beziehungen der Begleiter konsistent', 0],
  // Meldungen (SW-288): alles aus Verwaltung › Meldungen kommt als Ticket aufs Brett (Fund-Art „meldung“, sofort)
  ['TestMeldungen_ClientAbstuerze', 'dbcheck', 'lesend', 'Meldungen', 'Client-Berichte: Absturzgruppen ohne Ticket, behobene, die wieder auftreten', 0],
  ['TestMeldungen_Fehlermeldungen', 'dbcheck', 'lesend', 'Meldungen', 'Offene Fehlermeldungen aus dem Spiel (bugreport)', 0],
  ['TestMeldungen_Lag', 'dbcheck', 'lesend', 'Meldungen', 'Lag-Meldungen der letzten 7 Tage je Karte und Art', 0],
  ['TestMeldungen_Spam', 'dbcheck', 'lesend', 'Meldungen', 'Spam-Meldungen der letzten 14 Tage je Charakter', 0],
  ['TestMeldungen_SpielerTickets', 'dbcheck', 'lesend', 'Meldungen', 'Spieler-Tickets im Spiel, die seit über 24 h offen sind', 0],
  ['TestMeldungen_Spielmeldungen', 'dbcheck', 'lesend', 'Meldungen', 'Meldungen aus dem Spiel sind binnen 1 h im Ticketboard', 0],
  // Paket 2 (SW-289): Bot-Wirtschaft, Bots in der Welt, Übersetzung, Stream, Erreichbarkeit
  ['TestWirtschaft_Preissturz', 'dbcheck', 'lesend', 'Wirtschaft & Welt', 'Börse: Preisstürze (unter die Hälfte) und Preissprünge der letzten 3 Tage', 0],
  ['TestWirtschaft_Horten', 'dbcheck', 'lesend', 'Wirtschaft & Welt', 'Börse: Bots horten eine Ware (über 300 offene Spekulationen)', 0],
  ['TestWirtschaft_GoldBots', 'dbcheck', 'lesend', 'Wirtschaft & Welt', 'Bots mit mehr Gold, als ihre Stufe hergibt', 0],
  ['TestUebersetzung_NPCs', 'dbcheck', 'lesend', 'Wirtschaft & Welt', 'Sichtbare NPCs mit englischem Namen oder Titel', 0],
  ['TestUebersetzung_Waren', 'dbcheck', 'lesend', 'Wirtschaft & Welt', 'Waren im Auktionshaus und bei Händlern ohne deutschen Namen', 0],
  ['TestWelt_Navi', 'betrieb', 'lesend', 'Wirtschaft & Welt', 'Navi der Bots: Anteil abgebrochener Reisen, Bots ohne Fortschritt', 0],
  ['TestWelt_Transportmittel', 'betrieb', 'lesend', 'Wirtschaft & Welt', 'Schiffe, Zeppeline, Tiefenbahn und Flugmeister werden benutzt', 0],
  ['TestStream_Manifest', 'betrieb', 'lesend', 'Betrieb', 'Client-Updater: jede Datei des Manifests vorhanden, Größe und Prüfsumme stimmen, von außen erreichbar', 0],
  ['TestErreichbarkeit_Ports', 'betrieb', 'lesend', 'Betrieb', 'Anmeldeserver und Realm-Port von außen erreichbar', 0],
  // Betrieb (SW-288, nur lesend auf dem Host)
  ['TestBetrieb_Nachtsicherung', 'betrieb', 'lesend', 'Betrieb', 'Nachtsicherung jünger als 26 h, vollständig, nicht auffällig kleiner als die davor', 0],
  ['TestBetrieb_Plattenplatz', 'betrieb', 'lesend', 'Betrieb', 'Platte: ab 85 % Warnung, ab 95 % Fehler', 0],
  ['TestBetrieb_Container', 'betrieb', 'lesend', 'Betrieb', 'Alle Container laufen, gesund, keine Neustarts durch Docker', 0],
  ['TestBetrieb_Speicher', 'betrieb', 'lesend', 'Betrieb', 'Arbeitsspeicher und Auslagerung', 0],
  ['TestBetrieb_Zertifikat', 'betrieb', 'lesend', 'Betrieb', 'TLS-Zertifikat der Website von außen noch lange genug gültig', 0],
  ['TestBetrieb_Spiegel', 'betrieb', 'lesend', 'Betrieb', 'Spiegel des Repos bei Hetzner aktuell', 0],
  ['TestBetrieb_Nachtneustart', 'betrieb', 'lesend', 'Betrieb', 'Nachtneustart-Planer läuft, Welt nicht länger als 30 h am Stück', 0],
  ['TestBetrieb_Konfiguration', 'betrieb', 'lesend', 'Betrieb', 'Spiegel der Laufzeit-Konfiguration aktuell; Dateien, die die Welt benutzt, aber nicht im Repo liegen', 0],
  ['TestBetrieb_WeltAbsturz', 'betrieb', 'lesend', 'Betrieb', 'Abstürze der Welt (Kernel-Journal, 7 Tage): Stelle per addr2line, Aufrufstapel aus dem Core-Dump', 0],
  ['TestBetrieb_RueckwegImages', 'betrieb', 'lesend', 'Betrieb', 'Rückweg-Images nicht zu viele', 0],
  // Zeitalter & Ereignisse (SW-282, nur lesend): alles, was am Kapitel hängt, passt zum Kapitel
  ['TestZeitalter_PhaseEinheitlich', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Eine Phase überall: .env, bracket.txt, Wartungsseite, Laufzeit-conf, Startmeldungen, Epoche der Website', 0],
  ['TestZeitalter_Hoechststufe', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Niemand über der Höchststufe des Kapitels', 0],
  ['TestZeitalter_QuestsGesperrt', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Quests späterer Zeitalter gesperrt, keine des aktuellen', 0],
  ['TestZeitalter_NPCsRuhen', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'NPCs späterer Zeitalter ruhen; Dunkles Portal, Portale, Bolvar/Prestor nach Zeitalter', 0],
  ['TestZeitalter_Transporter', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Schiffe und Zeppeline späterer Zeitalter fahren nicht', 0],
  ['TestZeitalter_Auktionshaus', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Keine Ware über der Höchststufe oder aus späteren Erweiterungen', 0],
  ['TestZeitalter_Belagerungsstaedte', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Exodar und Silbermond werden erst ab Stufe 61 belagert', 0],
  ['TestEreignisse_NachZeitalter', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Keine Weltereignisse späterer Zeitalter aktiv', 0],
  ['TestEreignisse_KalenderVollstaendig', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Kalender-Export kennt alle Ereignisse', 0],
  ['TestEreignisse_Protokoll', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Jedes aktive Ereignis hat einen offenen Lauf im Ereignis-Protokoll', 0],
  ['TestEreignisse_BelagerungTakt', 'dbcheck', 'lesend', 'Zeitalter & Ereignisse', 'Belagerungen im eingestellten Takt, jede mit Ausgang', 0],
  // Website (ohne Login ins Spiel)
  ['TestWeb_PagesHealthy', 'web', 'lesend', 'Website', 'Alle CMS-Seiten: HTTP 200, keine PHP-Meldungen, Deutsch, Antwortzeit', 0],
  ['TestWeb_RestAPI', 'web', 'lesend', 'Website', 'REST-API status/livemap/ah: Form, Uhrzeit, für Besucher nur Bots', 0],
  ['TestWeb_LivemapMoves', 'web', 'lesend', 'Website', 'Bots bewegen sich auf der Weltkarte', 0],
  ['TestWeb_Services', 'web', 'lesend', 'Website', 'Weltkarte-App, Kacheln, Dashboard, Registrierung, Playermap, ZAM-Spiegel', 0],
  ['TestWeb_ShopCatalog', 'web', 'lesend', 'Website', 'Shop: alle Produkte mit Bild und Preis', 0],
  ['TestWeb_Zeitung', 'web', 'lesend', 'Website', 'Azeroth-Kurier: aktuell, deutsch, mit Bildern', 0],
  ['TestWeb_Exposure', 'web', 'lesend', 'Website', 'Sicherheit: Benutzerliste, xmlrpc, debug.log, wp-config, Verzeichnislisten', 0],
  ['TestWeb_FeatureSwitches', 'web', 'lesend', 'Website', 'Abgeschaltete Funktionen sind wirklich aus', 0],
  ['TestWeb_BeziehungenRoster', 'web', 'lesend', 'Website', 'Beziehungsseite zeigt nur Bots', 0],
  ['TestWeb_SteckbriefeErzaehlt', 'web', 'lesend', 'Website', 'Steckbriefe mit Erzähltext', 0],
  ['TestWeb_GedenkstaetteAkten', 'web', 'lesend', 'Website', 'Gedenkstätte: Akten vollständig', 0],
  ['TestWeb_KodexPrivat', 'web', 'lesend', 'Website', 'Kodex verrät keine Spielerdaten', 0],
  ['TestWeb_ServerstatusSpiegel', 'web', 'lesend', 'Website', 'Serverstatus-Seite stimmt mit der Datenbank überein', 0],
  ['TestWeb_Extern', 'web', 'lesend', 'Website', 'Zugang von außen (Hetzner-Caddy)', 0],
  ['TestWeb_GatesAndPorts', 'web', 'lesend', 'Website', 'Nur freigegebene Ports und Pfade erreichbar', 0],
  ['TestWeb_Crawl', 'web', 'lesend', 'Website', 'Alle verlinkten Seiten abrufen: keine toten Links, keine Fehler', 0],
  ['TestWeb_Load', 'web', 'lesend', 'Website', 'Last: 8 Abrufer 45 s lang auf die wichtigsten Seiten', 0],
  ['TestWeb_Browser', 'web', 'lesend', 'Website', 'Ganze Website in Chromium (Sitemap + Detailseiten) auf Rechner, iPhone, Android, Tablet, quer: JS-Fehler, Nachladen, Bilder, zu breit, Felder, LCP/CLS, Barrierefreiheit, Englisch, Zeitalter; Abläufe Menü/Suche/Filter/Karte/Registrierung; Tor von außen; Fotos', 0],
  ['TestWeb_Verwaltung', 'web', 'lesend', 'Website', 'Verwaltung im Browser: jede Seite und jeder Reiter am Rechner und Handy – Fehler, API, englische Texte, zu breit (nur lesen, braucht Prüfkonto)', 0],
  ['TestWeb_KeinRoherPrompt', 'web', 'lesend', 'Website', 'Keine KI-Prompts im Seitentext (liest nur, ruft keine KI auf)', 0],
  // Spuk-Systemtests (neu)
  ['TestSpuk_Wiederkehr', 'spuk', 'spiel', 'Spuk-Systemtests', 'Anmelden/Abmelden mehrfach: Dauer, gespeicherte Position, Online-Status', 0],
  ['TestSpuk_Weltreise', 'spuk', 'spiel', 'Spuk-Systemtests', 'Sprünge über die freigeschalteten Kontinente; gesperrte Erweiterungen bleiben zu', 0],
  ['TestSpuk_Geisterbann', 'spuk', 'spiel', 'Spuk-Systemtests', 'Nahkampf gegen einen beschworenen Spektralen Kreischer, Erfahrung, Beute', 0],
  ['TestSpuk_TodUndWiederkehr', 'spuk', 'spiel', 'Spuk-Systemtests', 'Sterben, als Geist freilassen, zur Leiche zurück, wiederbeleben', 0],
  ['TestSpuk_Geisterbund', 'spuk', 'spiel', 'Spuk-Systemtests', 'Gruppe, Gruppenchat, Gold im Handel, Gruppe auflösen', 0],
  ['TestSpuk_Segen', 'spuk', 'spiel', 'Spuk-Systemtests', 'Zauber wirken, Aura liegt und lässt sich abbrechen', 0],
  ['TestSpuk_Dauerspuk', 'spuk', 'spiel', 'Spuk-Systemtests', 'Mehrere Geister bleiben lange in der Welt: Sitzungen, Takt, Speicher', 0],
  // Chat & Rechte
  ['TestChat_UmlautRoundtrip', 'chat', 'spiel', 'Chat & Rechte', 'Flüstern und /s mit Umlauten, Sonderzeichen und 255-Byte-Grenze', 0],
  ['TestRights_AddclassBlockedForPlayer', 'rights', 'spiel', 'Chat & Rechte', 'Spieler darf keine Bots per addclass erschaffen', 0],
  ['TestRights_PlayerGMCommandsBlocked', 'rights', 'spiel', 'Chat & Rechte', 'GM-Befehle wirken für Spieler nicht', 0],
  // Module
  ['TestCodex_DiscoverOnTravel', 'modules', 'spiel', 'Module', 'Lore-Codex: Reise schaltet Einträge frei, deutscher Hinweis', 0],
  ['TestCitySiege_CommandsAndNoAddonSpam', 'modules', 'spiel', 'Module', 'City Siege: Befehle, kein Addon-Spam für Spieler ohne Addon', 0],
  ['TestNemesis_ListAndAddon', 'modules', 'spiel', 'Module', 'Nemesis: Liste und Addon-Befehle', 0],
  ['TestOps_Inspectors', 'modules', 'spiel', 'Module', 'AzerCore-Ops: Quest-/NPC-/Charakter-Inspektor', 0],
  ['TestWissensdatenbank_AddonProtocol', 'features', 'spiel', 'Module', 'Wissensdatenbank: Addon-Protokoll vollständig', 0],
  ['TestVoice_StatusCommand', 'features', 'spiel', 'Module', 'Sprachchat: .voice antwortet', 0],
  ['TestPetBattle_TrainerFightToTheEnd', 'petbattle', 'spiel', 'Haustierkampf', 'Kampf gegen einen Trainer bis zum Ende', 0],
  ['TestPetBattle_ForfeitCleansUp', 'petbattle', 'spiel', 'Haustierkampf', 'Aufgeben räumt den Kampf sauber ab', 0],
  // Website mit Spieler
  ['TestWeb_PlayermapShowsPlayer', 'features', 'spiel', 'Website mit Spieler', 'Alte Playermap zeigt einen eingeloggten Spieler', 0],
  ['TestWeb_LivemapPrivacy', 'web', 'spiel', 'Website mit Spieler', 'Weltkarte verrät eingeloggte Spieler nicht', 0],
  // Quests (Stufe 1 + 2 lesend, Stufe 3 als Geister)
  ['TestQuest_Daten', 'quests', 'lesend', 'Quests', 'Alle spielbaren Quests: Geber/Abnehmer/Ziele/Gegenstände vorhanden, Ketten, deutsche Texte', 0],
  ['TestQuest_BotTelemetrie', 'quests', 'lesend', 'Quests', 'Quests, die Bots annehmen, aber nie abschließen oder nicht abgeben können', 0],
  ['TestSpuk_Questprobe', 'spuk', 'spiel', 'Quests', 'Geister nehmen eine Stichprobe an, erfüllen sie per GM und geben sie beim Abnehmer ab', 0],
  // Nachher
  ['TestServer_LogErrors', 'features', 'nachher', 'Server', 'Worldserver-Log während des Laufs: Abstürze/Asserts, ERROR-Zeilen', 0],
];
const DEFAULTS = { spuk_an: '1', spuk_zeit: '00:45', spuk_minuten: '20', spuk_geister: '4', spuk_relogs: '5', spuk_quests: '40', spuk_tickets: '1' };
const HHMM = /^([01]\d|2[0-3]):[0-5]\d$/;
const int = (v, min, max) => { const n = Number(v); return Number.isInteger(n) && n >= min && n <= max ? n : null; };

let ready = null;
function ensureTables() {
  if (!ready) {
    ready = (async () => {
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_plan_settings (k VARCHAR(64) PRIMARY KEY, v VARCHAR(2000) NOT NULL DEFAULT '')`);
      const [[len]] = await dashPool.query(`SELECT CHARACTER_MAXIMUM_LENGTH AS n FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'sw_plan_settings' AND column_name = 'v'`);
      if (len && len.n < 2000) await dashPool.query('ALTER TABLE sw_plan_settings MODIFY v VARCHAR(2000) NOT NULL DEFAULT \'\'');   // spuk_nur
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_test (
        name VARCHAR(80) PRIMARY KEY, suite VARCHAR(32) NOT NULL, phase VARCHAR(16) NOT NULL, gruppe VARCHAR(64) NOT NULL,
        beschreibung VARCHAR(300) NOT NULL DEFAULT '', erweiterung TINYINT NOT NULL DEFAULT 0, reihe SMALLINT NOT NULL DEFAULT 0,
        an TINYINT NOT NULL DEFAULT 1)`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_lauf (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, beginn DATETIME NOT NULL, ende DATETIME NULL,
        status ENUM('laeuft','fertig','abgebrochen','fehler') NOT NULL DEFAULT 'laeuft', ausloeser VARCHAR(64) NOT NULL DEFAULT '',
        bestanden INT NOT NULL DEFAULT 0, fehler INT NOT NULL DEFAULT 0, uebersprungen INT NOT NULL DEFAULT 0, funde INT NOT NULL DEFAULT 0,
        erweiterung TINYINT NOT NULL DEFAULT 0, aktuell VARCHAR(120) NOT NULL DEFAULT '', ansage VARCHAR(300) NOT NULL DEFAULT '',
        ordner VARCHAR(200) NOT NULL DEFAULT '', KEY (beginn))`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_ergebnis (
        lauf_id INT UNSIGNED NOT NULL, name VARCHAR(80) NOT NULL, suite VARCHAR(32) NOT NULL DEFAULT '',
        ergebnis ENUM('bestanden','fehler','uebersprungen') NOT NULL, dauer_s FLOAT NOT NULL DEFAULT 0, ausgabe TEXT NULL,
        PRIMARY KEY (lauf_id, name))`);
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_fund (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, lauf_id INT UNSIGNED NOT NULL, suite VARCHAR(32) NOT NULL DEFAULT '',
        test VARCHAR(120) NOT NULL DEFAULT '', art VARCHAR(40) NOT NULL DEFAULT '', wo VARCHAR(120) NOT NULL DEFAULT '',
        text VARCHAR(600) NOT NULL DEFAULT '', KEY (lauf_id))`);
      // SW-274: Fundstellen (fester Schlüssel je Fund, gepflegt von e2e/tools/spuk_funde.py nach jedem Lauf)
      await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_fundstelle (
        schluessel CHAR(40) NOT NULL PRIMARY KEY, quelle ENUM('fund','test') NOT NULL DEFAULT 'fund',
        suite VARCHAR(32) NOT NULL DEFAULT '', test VARCHAR(120) NOT NULL DEFAULT '', art VARCHAR(40) NOT NULL DEFAULT '',
        wo VARCHAR(120) NOT NULL DEFAULT '', titel VARCHAR(200) NOT NULL DEFAULT '',
        schwere ENUM('fehler','warnung','hinweis','ignoriert') NOT NULL DEFAULT 'warnung',
        schwere_hand ENUM('','fehler','warnung','hinweis','ignoriert') NOT NULL DEFAULT '',
        erst_lauf INT UNSIGNED NOT NULL DEFAULT 0, letzt_lauf INT UNSIGNED NOT NULL DEFAULT 0, laeufe INT UNSIGNED NOT NULL DEFAULT 0,
        serie INT UNSIGNED NOT NULL DEFAULT 0, fehlt_seit INT UNSIGNED NOT NULL DEFAULT 0,
        zahl INT NULL, text VARCHAR(3000) NOT NULL DEFAULT '', verlauf VARCHAR(1000) NOT NULL DEFAULT '[]',
        aufgabe VARCHAR(16) NOT NULL DEFAULT '', gemeldet_zahl INT NULL, weg_gemeldet TINYINT NOT NULL DEFAULT 0,
        geaendert DATETIME NULL, KEY (letzt_lauf), KEY (aufgabe))`);
      const [sk] = await dashPool.query(`SHOW COLUMNS FROM sw_spuk_fund LIKE 'schluessel'`);
      if (!sk.length) await dashPool.query(`ALTER TABLE sw_spuk_fund ADD COLUMN schluessel CHAR(40) NOT NULL DEFAULT '', ADD KEY (schluessel)`);
      // Katalog nachziehen: neue Tests mit an=1, Beschreibung/Gruppe aktualisieren, Auswahl (an) bleibt
      for (const [i, [name, suite, phase, gruppe, beschreibung, erw]] of KATALOG.entries()) {
        await dashPool.query(
          `INSERT INTO sw_spuk_test (name, suite, phase, gruppe, beschreibung, erweiterung, reihe) VALUES (?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE suite=VALUES(suite), phase=VALUES(phase), gruppe=VALUES(gruppe),
             beschreibung=VALUES(beschreibung), erweiterung=VALUES(erweiterung), reihe=VALUES(reihe)`,
          [name, suite, phase, gruppe, beschreibung, erw, i]);
      }
      await dashPool.query(`DELETE FROM sw_spuk_test WHERE name NOT IN (?)`, [KATALOG.map((k) => k[0])]);
    })().catch((e) => { ready = null; throw e; });
  }
  return ready;
}

async function settings() {
  const [rows] = await dashPool.query(`SELECT k, v FROM sw_plan_settings WHERE k LIKE 'spuk\\_%' OR k IN ('nacht_von','host_lebenszeichen')`);
  const s = { ...DEFAULTS };
  for (const r of rows) s[r.k] = r.v;
  return s;
}
async function setze(obj) {
  for (const [k, v] of Object.entries(obj)) {
    await dashPool.query('INSERT INTO sw_plan_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [k, String(v)]);
  }
}

router.use(requireGMLevel(3));
router.use(async (req, res, next) => { try { await ensureTables(); next(); } catch (e) { res.status(500).json({ error: e.message }); } });

// GET /api/spuk – Einstellungen, Katalog, letzte Läufe, laufender Lauf
router.get('/', async (req, res) => {
  try {
    const [tests] = await dashPool.query('SELECT name, suite, phase, gruppe, beschreibung, erweiterung, an FROM sw_spuk_test ORDER BY reihe');
    const [laeufe] = await dashPool.query(
      `SELECT id, DATE_FORMAT(beginn,'%Y-%m-%d %H:%i') AS beginn, DATE_FORMAT(ende,'%Y-%m-%d %H:%i') AS ende,
              TIMESTAMPDIFF(SECOND, beginn, IFNULL(ende, NOW())) AS dauer_s, status, ausloeser, bestanden, fehler,
              uebersprungen, funde, erweiterung, aktuell, ansage
         FROM sw_spuk_lauf ORDER BY id DESC LIMIT 40`);
    // Verlauf je Test (letzte 14 Läufe) für die Ampel im Katalog
    const [verlauf] = await dashPool.query(
      `SELECT e.name, e.lauf_id, e.ergebnis FROM sw_spuk_ergebnis e
        WHERE e.lauf_id IN (SELECT id FROM (SELECT id FROM sw_spuk_lauf ORDER BY id DESC LIMIT 14) x) ORDER BY e.lauf_id`);
    const [[hb]] = await dashPool.query(`SELECT TIMESTAMPDIFF(SECOND, MAX(v), NOW()) AS alter_s FROM sw_plan_settings WHERE k='host_lebenszeichen'`);
    const [[jetzt]] = await dashPool.query(`SELECT DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i') AS t`);
    res.json({ settings: await settings(), tests, laeufe, verlauf, host_alter_s: hb ? hb.alter_s : null, jetzt: jetzt.t });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// GET /api/spuk/lauf/:id – Ergebnisse und Funde eines Laufs
router.get('/lauf/:id', async (req, res) => {
  const id = int(req.params.id, 1, 1e9);
  if (!id) return res.status(400).json({ error: 'id' });
  try {
    const [[lauf]] = await dashPool.query(
      `SELECT id, DATE_FORMAT(beginn,'%Y-%m-%d %H:%i') AS beginn, DATE_FORMAT(ende,'%Y-%m-%d %H:%i') AS ende,
              TIMESTAMPDIFF(SECOND, beginn, IFNULL(ende, NOW())) AS dauer_s, status, ausloeser, bestanden, fehler,
              uebersprungen, funde, erweiterung, aktuell, ansage, ordner FROM sw_spuk_lauf WHERE id=?`, [id]);
    if (!lauf) return res.status(404).json({ error: 'Lauf nicht gefunden' });
    const [ergebnisse] = await dashPool.query(
      `SELECT e.name, e.suite, e.ergebnis, e.dauer_s, e.ausgabe, t.gruppe, t.beschreibung FROM sw_spuk_ergebnis e
         LEFT JOIN sw_spuk_test t ON t.name = e.name WHERE e.lauf_id=? ORDER BY FIELD(e.ergebnis,'fehler','uebersprungen','bestanden'), t.reihe`, [id]);
    const [funde] = await dashPool.query(
      `SELECT f.suite, f.test, f.art, f.wo, f.text, f.schluessel, s.titel, s.erst_lauf, s.aufgabe,
              IF(s.schwere_hand <> '', s.schwere_hand, s.schwere) AS schwere
         FROM sw_spuk_fund f LEFT JOIN sw_spuk_fundstelle s ON s.schluessel = f.schluessel
        WHERE f.lauf_id=? ORDER BY FIELD(IF(s.schwere_hand <> '', s.schwere_hand, s.schwere),'fehler','warnung','hinweis','ignoriert'), f.id LIMIT 500`, [id]);
    res.json({ lauf, ergebnisse, funde });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// GET /api/spuk/quests?art=&q=&seite= – Quest-Befunde (Stufe 1/2) und Questprobe (Stufe 3)
router.get('/quests', async (req, res) => {
  try {
    await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_quest_befund (
      quest INT UNSIGNED NOT NULL, art VARCHAR(40) NOT NULL, schwere ENUM('fehler','warnung','hinweis') NOT NULL,
      titel VARCHAR(200) NOT NULL DEFAULT '', detail VARCHAR(400) NOT NULL DEFAULT '',
      zuerst DATETIME NOT NULL, zuletzt DATETIME NOT NULL, PRIMARY KEY (quest, art), KEY (art), KEY (schwere))`);
    await dashPool.query(`CREATE TABLE IF NOT EXISTS sw_spuk_quest_probe (
      quest INT UNSIGNED NOT NULL PRIMARY KEY, titel VARCHAR(200) NOT NULL DEFAULT '', zuletzt DATETIME NOT NULL,
      ergebnis ENUM('ok','fehler') NOT NULL, schritt VARCHAR(40) NOT NULL DEFAULT '', detail VARCHAR(400) NOT NULL DEFAULT '',
      geist VARCHAR(16) NOT NULL DEFAULT '', anzahl INT UNSIGNED NOT NULL DEFAULT 1, ok_bisher INT UNSIGNED NOT NULL DEFAULT 0, KEY (zuletzt))`);
    const art = typeof req.query.art === 'string' ? req.query.art.slice(0, 40) : '';
    const such = typeof req.query.q === 'string' ? req.query.q.slice(0, 80) : '';
    const seite = int(req.query.seite || 0, 0, 1000) || 0;
    const [arten] = await dashPool.query(
      `SELECT art, schwere, COUNT(*) AS n, SUM(zuerst >= NOW() - INTERVAL 1 DAY AND zuerst > (SELECT MIN(b2.zuerst) + INTERVAL 1 HOUR FROM sw_spuk_quest_befund b2)) AS neu, DATE_FORMAT(MAX(zuletzt),'%Y-%m-%d %H:%i') AS stand
         FROM sw_spuk_quest_befund GROUP BY art, schwere ORDER BY FIELD(schwere,'fehler','warnung','hinweis'), n DESC`);
    const wo = [];
    const par = [];
    if (art) { wo.push('art = ?'); par.push(art); }
    if (such) {
      if (/^\d+$/.test(such)) { wo.push('quest = ?'); par.push(Number(such)); } else { wo.push('(titel LIKE ? OR detail LIKE ?)'); par.push(`%${such}%`, `%${such}%`); }
    }
    const where = wo.length ? `WHERE ${wo.join(' AND ')}` : '';
    const [[{ gesamt }]] = await dashPool.query(`SELECT COUNT(*) AS gesamt FROM sw_spuk_quest_befund ${where}`, par);
    const [befunde] = await dashPool.query(
      `SELECT quest, art, schwere, titel, detail, DATE_FORMAT(zuerst,'%Y-%m-%d') AS zuerst FROM sw_spuk_quest_befund ${where}
        ORDER BY FIELD(schwere,'fehler','warnung','hinweis'), zuerst DESC, quest LIMIT 100 OFFSET ?`, [...par, seite * 100]);
    const [[probe]] = await dashPool.query(
      `SELECT COUNT(*) AS geprueft, SUM(ergebnis='ok') AS ok, SUM(ergebnis='fehler') AS fehler,
              SUM(zuletzt >= NOW() - INTERVAL 1 DAY) AS heute FROM sw_spuk_quest_probe`);
    const [letzte] = await dashPool.query(
      `SELECT quest, titel, DATE_FORMAT(zuletzt,'%Y-%m-%d %H:%i') AS zuletzt, ergebnis, schritt, detail, geist, anzahl, ok_bisher
         FROM sw_spuk_quest_probe ORDER BY ergebnis = 'ok', zuletzt DESC LIMIT 60`);
    res.json({ arten, befunde, gesamt, probe, letzte });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// GET /api/spuk/uebersicht – Fundstellen: neu, offen, verschwunden (SW-274), dazu die Kurve der letzten Läufe
router.get('/uebersicht', async (req, res) => {
  try {
    const [[letzter]] = await dashPool.query(
      `SELECT id, DATE_FORMAT(beginn,'%Y-%m-%d %H:%i') AS beginn, status, bestanden, fehler, uebersprungen, funde
         FROM sw_spuk_lauf WHERE status IN ('fertig','abgebrochen') ORDER BY id DESC LIMIT 1`);
    const [stellen] = await dashPool.query(
      `SELECT schluessel, quelle, suite, test, art, wo, titel, schwere, schwere_hand,
              IF(schwere_hand <> '', schwere_hand, schwere) AS stufe, erst_lauf, letzt_lauf, laeufe, serie, fehlt_seit,
              zahl, text, verlauf, aufgabe, weg_gemeldet
         FROM sw_spuk_fundstelle
        WHERE fehlt_seit = 0 OR fehlt_seit <= 7 OR (aufgabe <> '' AND fehlt_seit <= 30)
        ORDER BY FIELD(IF(schwere_hand <> '', schwere_hand, schwere),'fehler','warnung','hinweis','ignoriert'), laeufe DESC`);
    for (const s of stellen) { try { s.verlauf = JSON.parse(s.verlauf); } catch { s.verlauf = []; } }
    const [kurve] = await dashPool.query(
      `SELECT id, DATE_FORMAT(beginn,'%Y-%m-%d') AS tag, status, bestanden, fehler, funde FROM sw_spuk_lauf
        WHERE status IN ('fertig','abgebrochen') ORDER BY id DESC LIMIT 21`);
    const [[ep]] = await dashPool.query(`SELECT MAX(v) AS v FROM sw_plan_settings WHERE k='spuk_epic'`);
    res.json({ letzter: letzter || null, stellen, kurve: kurve.reverse(), epic: ep ? ep.v : null });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// PUT /api/spuk/fundstelle { schluessel, stufe: ''|fehler|warnung|hinweis|ignoriert } – Einstufung von Hand
router.put('/fundstelle', async (req, res) => {
  const k = String(req.body?.schluessel || '');
  const stufe = String(req.body?.stufe ?? '');
  if (!/^[0-9a-f]{40}$/.test(k)) return res.status(400).json({ error: 'schluessel' });
  if (!['', 'fehler', 'warnung', 'hinweis', 'ignoriert'].includes(stufe)) return res.status(400).json({ error: 'stufe' });
  try {
    const [r] = await dashPool.query('UPDATE sw_spuk_fundstelle SET schwere_hand=? WHERE schluessel=?', [stufe, k]);
    if (!r.affectedRows) return res.status(404).json({ error: 'Fundstelle nicht gefunden' });
    audit(req, 'spuk.fundstelle', `${k.slice(0, 12)} → ${stufe || 'Vorgabe'}`);
    res.json({ ok: true });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// PUT /api/spuk/einstellungen { an, zeit, minuten, geister, relogs }
router.put('/einstellungen', async (req, res) => {
  const b = req.body || {};
  const upd = {};
  if (b.an !== undefined) upd.spuk_an = b.an ? '1' : '0';
  if (b.tickets !== undefined) upd.spuk_tickets = b.tickets ? '1' : '0';
  if (b.zeit !== undefined) { if (!HHMM.test(b.zeit)) return res.status(400).json({ error: 'Beginn als HH:MM' }); upd.spuk_zeit = b.zeit; }
  for (const [k, min, max] of [['minuten', 0, 120], ['geister', 1, 10], ['relogs', 1, 20], ['quests', 0, 300]]) {
    if (b[k] === undefined) continue;
    const n = int(b[k], min, max);
    if (n === null) return res.status(400).json({ error: `${k}: ${min}–${max}` });
    upd[`spuk_${k}`] = n;
  }
  try {
    await setze(upd);
    audit(req, 'spuk.einstellungen', Object.entries(upd).map(([k, v]) => `${k}=${v}`).join(' '));
    res.json({ settings: await settings() });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// PUT /api/spuk/tests { namen: [...], an } – Tests für die Nacht an-/abwählen
router.put('/tests', async (req, res) => {
  const namen = Array.isArray(req.body?.namen) ? req.body.namen.filter((n) => typeof n === 'string').slice(0, 200) : [];
  if (!namen.length) return res.status(400).json({ error: 'namen fehlt' });
  try {
    await dashPool.query('UPDATE sw_spuk_test SET an=? WHERE name IN (?)', [req.body.an ? 1 : 0, namen]);
    audit(req, 'spuk.tests', `${req.body.an ? 'an' : 'aus'}: ${namen.join(',')}`.slice(0, 500));
    res.json({ ok: true });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// POST /api/spuk/start { nur?: [namen] } – bei nächster Gelegenheit spuken (Spieler-/Wartungsprüfung bleibt)
router.post('/start', async (req, res) => {
  const nur = Array.isArray(req.body?.nur) ? req.body.nur.filter((n) => /^[A-Za-z0-9_]+$/.test(n)).slice(0, 200) : [];
  try {
    const [[l]] = await dashPool.query(`SELECT COUNT(*) AS n FROM sw_spuk_lauf WHERE status='laeuft'`);
    if (l.n) return res.status(409).json({ error: 'Es spukt bereits' });
    await setze({ spuk_jetzt: `${req.user?.username || 'Verwaltung'}`, spuk_nur: nur.join(',') });
    audit(req, 'spuk.start', nur.length ? `nur ${nur.join(',')}` : 'Auswahl');
    res.json({ settings: await settings() });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

// POST /api/spuk/abbrechen – wartenden Start zurücknehmen oder laufenden Lauf beenden (Aufräumen läuft trotzdem)
router.post('/abbrechen', async (req, res) => {
  try {
    await setze({ spuk_jetzt: '', spuk_nur: '', spuk_abbrechen: '1' });
    audit(req, 'spuk.abbrechen', '');
    res.json({ settings: await settings() });
  } catch (e) { res.status(500).json({ error: e.message }); }
});

module.exports = router;
