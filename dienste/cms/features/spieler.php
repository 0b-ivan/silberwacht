<?php
/*
 * Funktion „spieler“ – Grundlage der Spieler hinter den Bots (SW-76, hier SW-87): eigene Datenbank sw_spieler und eigenes RAG.
 *
 * Datenbank: sw_spieler (eigener Name neben acore_characters/acore_cms; angelegt von dienste/datenbank/db-users.sh, Tabellen legt diese
 *   Datei an). Regel: KOPF in sw_spieler (Identität, Gedächtnis, Beziehungen, Fragen, Zwischenspeicher), SPUREN auf der Website
 *   in acore_cms (wp_sw_sp_*, Beiträge, Kommentare) – so nimmt Stunde null die Website-Spuren immer mit, die Spieler nur mit
 *   „Spieler zurücksetzen“ (werkzeuge/sw-stunde-null.sh --spieler-zuruecksetzen). Nullpunkt sichert sw_spieler mit.
 *   stand.welt zählt die Welten: Stunde null ohne Zurücksetzen erhöht sie, Erinnerungen mit kleinerer welt sind „vor dem Neustart“.
 *
 * Jeder Spieler hat seine EIGENE Erinnerung: jede Suche läuft nur über das Gedächtnis eines Spielers (WHERE spieler = …).
 *   Zwischenspeicher und Kosten sind Technik, keine Erinnerung.
 *
 * RAG Stufe 1 (Volltext, wie SW-21 sw_wissen): Wertung = (1 + LN(1 + Treffer)) × Wichtigkeit × Aktualität × Bezug
 *   (gleicher Charakter ×1,5, gleiche Zone ×1,3, gleicher Gesprächspartner ×1,5, alte Welt ×0,7), Schwelle 60 % der besten,
 *   höchstens n Treffer und maxToken (Bytes/4 wie mod-pbc). Stufe 3 Verdichten: sw_sp_verdichte() fasst Einträge zusammen
 *   (den Text schreibt die Besinnung, SW-78). Stufe 4: sw_sp_cache_*. Kosten je Tag/Funktion/Modell: sw_sp_kosten().
 *
 * WP-CLI:  wp sw-spieler status | suche <spieler> "<text>" [--charakter=<guid>] [--zone=<id>] [--von=<name>] | probe [--behalten]
 *          Spieler-Karten (SW-77): wp sw-spieler karten | zeige | pool  → features/spieler-karten.php
 */
defined('ABSPATH') || exit;

const SW_SP_VERSION = 6;   // 2: karten_pool (SW-77), 3: spieler.block_kopf + Funktion spieler_block (SW-79), 4: echt + spieler_echt (SW-84), 5: beziehung + post (SW-80), 6: spieler_block ohne GROUP_CONCAT-Grenze (SW-75)
const SW_SP_SCHWELLE = 0.6;
const SW_SP_STOPP = 'aber alle allem allen aller alles also anders auch bald bist bitte dann darf dass davon dein deine deinen deiner dem den
denn der des dich dies diese diesem diesen dieser dieses doch dort drei dran durch eben eher euch euer eure eurem euren
eurer etwas ganz gehen geht gerade gerne gern gibt gibts grad habe haben habt hallo hast hatte heute hier hört ihnen
ihre ihrem ihren ihrer immer jetzt jemand jemanden kann kannst keine keinen kennst kennt komm komme kommen kommt könnt
könnte lass lasst leute lieber mach mache machen macht mal manche mehr mein meine meinem meinen meiner mich mir mit
morgen muss musst nach nein nicht nichts noch oder ohne schon sehr sein seid seine seinem seinen seiner selbst sich
sicher sind sollen soll sollte sonst sowas super uns unser unsere unter viel viele vielleicht von vom wann warum warst
weil weiß weißt welche welchem welchen welcher welches wenn werde werden wieder wird wirklich wisst wohin woher wollt
wollen worden wurde würde zwar zwei über eigentlich gesehen sagen sagt erzähl erzählt erzähle hey moin servus
grüß gruß danke freund freunde gestern zusammen jemals niemand irgendwo irgendwer irgendwas
warte warten wartet okay klar genau stimmt echt lust runde abend nacht
finde finden findet suche suchen sucht einen einer eine einem eines lerne lernen lernt bekomme bekommen kriege
kriegen brauche brauchen denen reden redet redest steckt stecken steckst wissen sieht sehen siehst gehört hören weiss
frage fragen fragt sagst gesagt einfach wohl ziemlich irgendwie wieso weshalb schön toll erinnerst erinnern weißt noch
lol xd haha hehe jaja naja';
const SW_SP_ENDUNGEN = ['ern', 'en', 'er', 'es', 'em', 'e', 's', 'n'];
const SW_SP_ARTEN = ['erlebnis', 'gespraech', 'geruecht', 'wissen', 'gefuehl', 'ziel', 'zusammenfassung'];

// ---------------------------------------------------------------- Verbindung und Schema
function sw_sp_dbname(): string {
    $n = getenv('SW_SPIELER_DB') ?: 'sw_spieler';
    return '`' . str_replace('`', '', $n) . '`';
}

/** Eine Verbindung je Aufruf (wird am Ende von PHP geschlossen). false, wenn die Datenbank fehlt. */
function sw_sp_db() {
    static $db = null;
    if ($db !== null) return $db;
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = @mysqli_connect(getenv('WORDPRESS_DB_HOST'), getenv('WORDPRESS_DB_USER'), function_exists('sw_db_passwort') ? sw_db_passwort() : getenv('WORDPRESS_DB_PASSWORD'));
    if (!$c) return $db = false;
    mysqli_set_charset($c, 'utf8mb4');
    if (!@mysqli_select_db($c, trim(sw_sp_dbname(), '`'))) {
        error_log('[sw-spieler] Datenbank ' . sw_sp_dbname() . ' fehlt (dienste/datenbank/db-users.sh legt sie an)');
        mysqli_close($c);
        return $db = false;
    }
    return $db = $c;
}

function sw_sp_rows(string $sql): array {
    $db = sw_sp_db();
    if (!$db) return [];
    $res = @mysqli_query($db, $sql);
    if ($res === false) {
        error_log('[sw-spieler] SQL: ' . mysqli_error($db) . ' – ' . mb_substr($sql, 0, 300));
        return [];
    }
    $out = [];
    while ($res instanceof mysqli_result && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}

function sw_sp_exec(string $sql): bool {
    $db = sw_sp_db();
    if (!$db) return false;
    $ok = (bool) @mysqli_query($db, $sql);
    if (!$ok) error_log('[sw-spieler] SQL: ' . mysqli_error($db) . ' – ' . mb_substr($sql, 0, 300));
    return $ok;
}

function sw_sp_q(string $s): string {
    $db = sw_sp_db();
    return "'" . ($db ? mysqli_real_escape_string($db, $s) : addslashes($s)) . "'";
}

/** Tabellen anlegen (idempotent). Weitere Tabellen bringen die Aufgaben SW-77 ff. mit. */
function sw_sp_install(): bool {
    if (!sw_sp_db()) return false;
    $t = [
        // Zähler und Merker: welt (Stunde null ohne Zurücksetzen +1), version
        "CREATE TABLE IF NOT EXISTS stand (k VARCHAR(32) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '')
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Zähler und Merker der Spieler-Datenbank (SW-87)'",
        // Identität: Grundgerüst; Karte, Würfelteile usw. füllt SW-77. konto = acore_auth.account.id (NULL nach Stunde null bis zur Zuteilung)
        "CREATE TABLE IF NOT EXISTS spieler (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            konto INT UNSIGNED NULL,
            nick VARCHAR(32) NOT NULL,
            typ TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Spielertyp wie sw_bot_spieler (0046)',
            aktiv TINYINT UNSIGNED NOT NULL DEFAULT 1,
            karte_fach VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Pool-Fach <Typ>-<Stil>-<Erfahrung> (SW-77)',
            karte MEDIUMTEXT NULL,
            wuerfel JSON NULL COMMENT 'Nick, Alter, Alltag, Macken, Schreibstil … (SW-77)',
            welt_seit SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            geaendert TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            test TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 = Probe (wp sw-spieler probe)',
            UNIQUE KEY uq_konto (konto), UNIQUE KEY uq_nick (nick)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Spieler hinter den Bot-Konten (SW-76/77)'",
        // Gedächtnis: je Spieler eigen. stufe 0 = roh, 1 = Tag, 2 = Woche, 3 = Lebenslauf; verdichtet_in = Zusammenfassung, die es ersetzt
        "CREATE TABLE IF NOT EXISTS gedaechtnis (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            spieler INT UNSIGNED NOT NULL,
            art ENUM('erlebnis','gespraech','geruecht','wissen','gefuehl','ziel','zusammenfassung') NOT NULL DEFAULT 'erlebnis',
            text TEXT NOT NULL,
            stichworte VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Namen, Orte, Waren – für den Volltext',
            wichtig TINYINT UNSIGNED NOT NULL DEFAULT 5 COMMENT '1–10 wie mod-pbc',
            guid INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Charakter des Spielers (0 = keiner/gelöscht)',
            kanal VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'spiel, gruppe, fluestern, taverne, zeitung, werkzeug, besinnung …',
            von VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Gesprächspartner bzw. Quelle',
            ort INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Zone',
            welt SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            stufe TINYINT UNSIGNED NOT NULL DEFAULT 0,
            verdichtet_in BIGINT UNSIGNED NULL,
            seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            benutzt DATETIME NULL,
            benutzt_n INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_spieler_seit (spieler, seit), KEY idx_spieler_wichtig (spieler, wichtig), KEY idx_verdichtet (verdichtet_in),
            FULLTEXT KEY ft_text (text, stichworte)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Eigenes Gedächtnis je Spieler (SW-78/87)'",
        // Zwischenspeicher der Werkzeuge (SW-85/86): gemeinsam, aber KEINE Erinnerung. gueltig_bis 0 = dauerhaft
        "CREATE TABLE IF NOT EXISTS zwischenspeicher (
            werkzeug VARCHAR(32) NOT NULL, schluessel VARCHAR(191) NOT NULL, wert MEDIUMTEXT NOT NULL,
            seit INT UNSIGNED NOT NULL, gueltig_bis INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (werkzeug, schluessel), KEY idx_gueltig (gueltig_bis)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Werkzeug-Ergebnisse (SW-87 Stufe 4)'",
        // Kosten je Tag, Funktion und Modell (Budget SW-93)
        "CREATE TABLE IF NOT EXISTS kosten (
            tag DATE NOT NULL, funktion VARCHAR(32) NOT NULL, modell VARCHAR(64) NOT NULL DEFAULT '',
            aufrufe INT UNSIGNED NOT NULL DEFAULT 0, token_ein INT UNSIGNED NOT NULL DEFAULT 0, token_aus INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (tag, funktion, modell)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Token je Tag und Funktion (SW-87/93)'",
        // SW-84: was ein Spieler über einen ECHTEN Spieler weiß – je echtem Spielkonto, nicht je Charakter. ooc_neigung zählt
        // pbc im Spiel sofort (spieler_echt), notizen schreibt die Besinnung (SW-78).
        "CREATE TABLE IF NOT EXISTS echt (
            spieler INT UNSIGNED NOT NULL,
            echt_konto INT UNSIGNED NOT NULL COMMENT 'acore_auth.account.id des echten Spielers',
            ooc_neigung DECIMAL(3,1) NOT NULL DEFAULT 0 COMMENT '-5 will nur Rollenspiel … +5 mag den Plausch als Spieler',
            start DECIMAL(3,1) NOT NULL DEFAULT 0 COMMENT 'Startwert, abgeschwächt von Freunden und Gilde',
            notizen VARCHAR(400) NOT NULL DEFAULT '' COMMENT 'aus der Besinnung: was er mag, worüber er redet',
            zusammen INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Treffen (neues nach 30 Minuten Pause)',
            nachrichten INT UNSIGNED NOT NULL DEFAULT 0,
            n_gefordert SMALLINT UNSIGNED NOT NULL DEFAULT 0, n_gefoerdert SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            n_ueberhoert SMALLINT UNSIGNED NOT NULL DEFAULT 0, n_rolle SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            letzte_ooc DATETIME NULL COMMENT 'letzte Antwort des Bots an ihn, die nach OOC aussah',
            zuletzt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (spieler, echt_konto), KEY idx_konto (echt_konto)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Bot-Spieler über echte Spieler: OOC-Neigung, Notizen (SW-84)'",
    ];
    foreach ($t as $sql) if (!sw_sp_exec($sql)) return false;
    if (function_exists('sw_spk_install')) sw_spk_install();   // Kartenpool (spieler-karten.php)
    if (function_exists('sw_spb_install')) sw_spb_install();   // Stimmung, Ziele (spieler-besinnung.php)
    if (function_exists('sw_spp_install')) sw_spp_install();   // Beziehungen, Flüsterpost (spieler-post.php, SW-80)
    if (function_exists('sw_sph_install')) sw_sph_install();   // Spieltag, Lebensstil-Vorlagen (spieler-hueter.php, SW-470)
    // SW-79: Kurzprofil für den Spieler-Block und die Datenbankfunktion, die pbc, ollama-chat und die Website gemeinsam nutzen
    if (!sw_sp_rows("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'spieler' AND column_name = 'block_kopf'")) {
        sw_sp_exec("ALTER TABLE spieler ADD COLUMN block_kopf TEXT NULL COMMENT 'Kurzprofil für den Spieler-Block (SW-79), aus Karte und Würfeln' AFTER wuerfel");
    }
    if (!sw_sp_funktion('spieler_block', 'block_sql', SW_SP_BLOCK_SQL)) return false;
    if (!sw_sp_funktion('spieler_echt', 'echt_sql', SW_SP_ECHT_SQL)) return false;   // SW-84
    if (function_exists('sw_spk_kopf_alle')) sw_spk_kopf_alle();
    sw_sp_exec("INSERT IGNORE INTO stand (k, v) VALUES ('welt', '1')");
    sw_sp_exec("INSERT INTO stand (k, v) VALUES ('version', '" . SW_SP_VERSION . "') ON DUPLICATE KEY UPDATE v = VALUES(v)");
    return true;
}

/** Datenbankfunktion neu anlegen, sobald sich ihr SQL ändert (Prüfsumme in stand.<$k>) oder sie fehlt. */
function sw_sp_funktion(string $name, string $k, string $sql): bool {
    $hash = substr(sha1($sql), 0, 12);
    if ((string) (sw_sp_rows("SELECT v FROM stand WHERE k = " . sw_sp_q($k))[0]['v'] ?? '') === $hash
        && sw_sp_rows("SELECT 1 FROM information_schema.routines WHERE routine_schema = DATABASE() AND routine_name = " . sw_sp_q($name))) return true;
    sw_sp_exec('DROP FUNCTION IF EXISTS ' . $name);
    if (!sw_sp_exec($sql)) return false;
    sw_sp_exec("INSERT INTO stand (k, v) VALUES (" . sw_sp_q($k) . ", " . sw_sp_q($hash) . ") ON DUPLICATE KEY UPDATE v = VALUES(v)");
    return true;
}

// Stündlich bzw. nach jedem Leeren der Transients (Stunde null, Nullpunkt) einmal prüfen und anlegen
add_action('init', function () {
    if (get_transient('sw_sp_db_ok')) return;
    if (sw_sp_install()) set_transient('sw_sp_db_ok', SW_SP_VERSION, HOUR_IN_SECONDS);
}, 20);

/** Modell der Spieler: Umgebung SW_SPIELER_MODEL, sonst Option sw_sp_modell (Staging: gemma3:12b), sonst deepseek-v4-pro. */
function sw_sp_modell(): string {
    return getenv('SW_SPIELER_MODEL') ?: ((string) get_option('sw_sp_modell', '') ?: 'deepseek/deepseek-v4-pro');
}

function sw_sp_welt(): int {
    $r = sw_sp_rows("SELECT v FROM stand WHERE k = 'welt'");
    return max(1, (int) ($r[0]['v'] ?? 1));
}

// ---------------------------------------------------------------- Spieler-Block (SW-79)
/*
 * spieler_block(konto, partner_guid, bot_guid, suchausdruck, n, zeichen) – EINE Stelle für pbc (Flüstern, /s, Gruppe),
 * mod-ollama-chat (Antworten) und die Website: Kurzprofil, Main/Twinks, Stimmung, Ziele, die passenden eigenen Erinnerungen
 * (gleiche Wertung wie sw_sp_suche, ohne Zone) und was er über das Gegenüber weiß, wenn das ein echter Spieler ist
 * (von = konto:<id>, über alle Charaktere). suchausdruck = BOOLEAN MODE („kupfer* erz*“), leer = keine Suche.
 * Leer, wenn das Konto keinen Spieler hat. Aufruf: SELECT sw_spieler.spieler_block(…).
 */
const SW_SP_BLOCK_SQL = <<<'SQL'
CREATE FUNCTION spieler_block(p_konto INT UNSIGNED, p_partner INT UNSIGNED, p_bot INT UNSIGNED, p_q VARCHAR(400), p_n INT, p_zeichen INT)
RETURNS MEDIUMTEXT READS SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_sid INT UNSIGNED DEFAULT NULL;
  DECLARE v_kopf, v_ziele, v_chars, v_mem, v_ueber, v_echt, v_privat, v_out MEDIUMTEXT DEFAULT '';
  DECLARE v_zus, v_nachr INT DEFAULT 0;
  DECLARE v_freund TINYINT DEFAULT 0;
  DECLARE v_stim VARCHAR(255) DEFAULT '';
  DECLARE v_main, v_bot, v_pname, v_puser VARCHAR(32) DEFAULT '';
  DECLARE v_von VARCHAR(64) DEFAULT '';
  DECLARE v_pkonto INT UNSIGNED DEFAULT 0;
  DECLARE v_welt INT DEFAULT 1;
  DECLARE v_beste DOUBLE DEFAULT 0;
  DECLARE v_fertig INT DEFAULT 0;
  DECLARE v_alt VARCHAR(32) DEFAULT '';
  -- andere Charaktere des echten Gegenübers: ihre Namen werden in den Erinnerungen durch den jetzigen ersetzt (nie verraten)
  DECLARE c_alt CURSOR FOR SELECT name FROM acore_characters.characters WHERE account = v_pkonto AND guid <> p_partner;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_fertig = 1;
  -- GROUP_CONCAT kappt sonst bei 1024 Zeichen, und im strikten Modus bricht die ganze Funktion ab (Block leer, SW-75)
  SET SESSION group_concat_max_len = 65536;
  SET v_sid = (SELECT id FROM spieler WHERE konto = p_konto AND aktiv = 1 LIMIT 1);
  IF v_sid IS NULL THEN RETURN ''; END IF;
  SET v_kopf = IFNULL((SELECT block_kopf FROM spieler WHERE id = v_sid), '');
  SET v_welt = IFNULL((SELECT CAST(v AS UNSIGNED) FROM stand WHERE k = 'welt'), 1);
  SET v_stim = IFNULL((SELECT stimmung FROM zustand WHERE spieler = v_sid), '');
  SET v_ziele = IFNULL((SELECT CONCAT_WS(' · ', TRIM(TRAILING '.' FROM JSON_UNQUOTE(JSON_EXTRACT(ziele, '$[0]'))), TRIM(TRAILING '.' FROM JSON_UNQUOTE(JSON_EXTRACT(ziele, '$[1]'))))
    FROM zustand WHERE spieler = v_sid), '');
  SET v_bot = IFNULL((SELECT name FROM acore_characters.characters WHERE guid = p_bot), '');
  SET v_main = IFNULL((SELECT name FROM acore_characters.characters WHERE account = p_konto AND deleteDate IS NULL ORDER BY totaltime DESC, level DESC LIMIT 1), '');
  SET v_chars = IFNULL((SELECT GROUP_CONCAT(t.n SEPARATOR ', ') FROM (SELECT CONCAT(name, ' (', level, ')') n FROM acore_characters.characters
    WHERE account = p_konto AND guid <> p_bot AND deleteDate IS NULL ORDER BY totaltime DESC, level DESC LIMIT 4) t), '');
  IF p_partner > 0 THEN
    SET v_pname = IFNULL((SELECT name FROM acore_characters.characters WHERE guid = p_partner), '');
    SET v_pkonto = IFNULL((SELECT account FROM acore_characters.characters WHERE guid = p_partner), 0);
    SET v_puser = IFNULL((SELECT username FROM acore_auth.account WHERE id = v_pkonto), '');
    IF v_pkonto > 0 AND UPPER(v_puser) NOT LIKE 'RNDBOT%' AND UPPER(v_puser) <> 'AHBOT' AND NOT EXISTS (SELECT 1 FROM spieler WHERE konto = v_pkonto) THEN
      SET v_von = CONCAT('konto:', v_pkonto);
      SET v_ueber = IFNULL((SELECT GROUP_CONCAT(CONCAT('- ', t.text) SEPARATOR '\n') FROM (SELECT text FROM gedaechtnis
        WHERE spieler = v_sid AND von = v_von AND verdichtet_in IS NULL ORDER BY wichtig DESC, seit DESC LIMIT 3) t), '');
      -- SW-84: wie er ihm gegenüber redet (OOC-Neigung, im Spiel gezählt) und die Notizen aus der Besinnung
      SET v_echt = IFNULL((SELECT CONCAT(IF(zusammen > 1, CONCAT('Ihr habt schon ', zusammen, '-mal zusammen gespielt. '), ''),
          CASE WHEN ooc_neigung >= 3 THEN 'Er mag den Plausch als Spieler: rede mit ihm öfter und persönlicher OOC, greif alte Gesprächsfäden auf. '
               WHEN ooc_neigung >= 1 THEN 'Er ist offen für ein paar Worte als Spieler. '
               WHEN ooc_neigung <= -3 THEN 'Er will reines Rollenspiel: bleib ihm gegenüber konsequent in der Rolle. '
               WHEN ooc_neigung <= -1 THEN 'Er mag lieber Rollenspiel: OOC nur, wenn er selbst damit anfängt. '
               ELSE '' END,
          IF(notizen <> '', CONCAT('Notizen: ', notizen, '. '), ''))
        FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto), '');
      SET v_echt = CONCAT(v_echt, 'Fragt er ernsthaft, ob du Mensch oder KI bist: sag ehrlich, dass du einer der KI-Spieler von Silberwacht bist – behaupte nie, ein Mensch zu sein.');
      -- SW-615: Privates aus dem echten Leben nach Vertrautheit (Entscheidung User 08.12.2026): Fremden nur Spielbezogenes,
      -- Bekannten Vages, erst Freunden Genaueres – nie Nachname, Adresse, Kontaktdaten
      SET v_zus = IFNULL((SELECT zusammen FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto), 0);
      SET v_nachr = IFNULL((SELECT nachrichten FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto), 0);
      SET v_freund = EXISTS (SELECT 1 FROM acore_characters.character_social WHERE guid = p_bot AND friend = p_partner AND (flags & 1) = 1);
      SET v_privat = CASE
        WHEN v_freund OR v_zus >= 8 THEN CONCAT('Ihr seid befreundet: aus deinem echten Leben darfst du ', v_pname, ' auch Genaueres erzählen (Beruf, Alter, Gegend).')
        WHEN v_zus >= 3 AND v_nachr >= 15 THEN CONCAT('Ihr kennt euch etwas: Privates aus deinem echten Leben höchstens vage (Berufsfeld, grobe Gegend, ungefähres Alter) – keine genauen Angaben.')
        ELSE CONCAT('Ihr kennt euch kaum: Privates aus deinem echten Leben (Beruf, Alter, Wohnort, Familie) erzählst du ', v_pname,
          ' noch nicht. Über das Spiel (wie lange du spielst, Main, Twinks, Server) darfst du reden; fragt er nach Privatem, weich locker aus, etwa „erzähl ich dir, wenn wir uns besser kennen“.') END;
      SET v_echt = CONCAT(v_echt, ' ', v_privat);
      IF v_ueber <> '' OR v_echt <> '' THEN
        OPEN c_alt;
        alt_schleife: LOOP
          FETCH c_alt INTO v_alt;
          IF v_fertig = 1 THEN LEAVE alt_schleife; END IF;
          IF v_alt <> '' THEN SET v_ueber = REPLACE(v_ueber, v_alt, v_pname), v_echt = REPLACE(v_echt, v_alt, v_pname); END IF;
        END LOOP;
        CLOSE c_alt;
        SET v_fertig = 0;
      END IF;
    END IF;
  END IF;
  IF p_q <> '' THEN
    SET v_beste = IFNULL((SELECT MAX((1 + LN(1 + MATCH(text, stichworte) AGAINST(p_q IN BOOLEAN MODE))) * (0.5 + wichtig / 10)
        * (0.35 + 0.65 * EXP(-TIMESTAMPDIFF(HOUR, seit, NOW()) / 336)) * IF(guid = p_bot, 1.5, 1) * IF(v_von <> '' AND von = v_von, 1.5, 1) * IF(welt < v_welt, 0.7, 1))
      FROM gedaechtnis WHERE spieler = v_sid AND verdichtet_in IS NULL AND MATCH(text, stichworte) AGAINST(p_q IN BOOLEAN MODE)), 0);
    IF v_beste > 0 THEN
      SET v_mem = IFNULL((SELECT GROUP_CONCAT(CONCAT('- ', t.z) ORDER BY t.s DESC SEPARATOR '\n') FROM (
        SELECT CONCAT(IF(welt < v_welt, '(vor dem Neustart) ', ''), text) z,
          (1 + LN(1 + MATCH(text, stichworte) AGAINST(p_q IN BOOLEAN MODE))) * (0.5 + wichtig / 10)
          * (0.35 + 0.65 * EXP(-TIMESTAMPDIFF(HOUR, seit, NOW()) / 336)) * IF(guid = p_bot, 1.5, 1) * IF(v_von <> '' AND von = v_von, 1.5, 1) * IF(welt < v_welt, 0.7, 1) s
        FROM gedaechtnis WHERE spieler = v_sid AND verdichtet_in IS NULL AND MATCH(text, stichworte) AGAINST(p_q IN BOOLEAN MODE)
        HAVING s >= v_beste * 0.6 ORDER BY s DESC LIMIT p_n) t), '');
    END IF;
  END IF;
  SET v_out = CONCAT('[SPIELER] Das geht der Grundregel oben vor: Hinter dieser Figur sitzt ein Spieler, und der bist du. Du weißt, dass das World of Warcraft auf dem Server Silberwacht ist. Wer du bist: ', v_kopf, '\n',
    IF(v_main = '', '', IF(v_main = v_bot, 'Diese Figur ist dein Main.', CONCAT('Dein Main ist ', v_main, '.'))),
    IF(v_chars <> '', CONCAT(' Deine anderen Charaktere: ', v_chars, '.'), ''), '\n',
    IF(v_stim <> '', CONCAT('Gerade: ', v_stim, IF(v_ziele <> '', CONCAT(' Ziele: ', v_ziele, '.'), ''), '\n'), ''),
    IF(v_mem <> '', CONCAT('Dazu weißt du noch:\n', v_mem, '\n'), ''),
    IF(v_ueber <> '', CONCAT('Über ', v_pname, ' weißt du (du erkennst diesen Spieler auch mit anderen Charakteren; verrate nie, welche er sonst spielt):\n', v_ueber, '\n'), ''),
    IF(v_echt <> '', CONCAT(v_pname, ' ist ein echter Spieler. ', v_echt, '\n'), ''),
    -- SW-615: gilt immer, auch auf der Website
    'Nachnamen, Adresse, Telefonnummer, E-Mail oder andere Kontaktdaten gibst du nie preis.\n');
  RETURN LEFT(v_out, p_zeichen);
END
SQL;

/*
 * spieler_echt(konto, bot_guid, partner_guid, signal, gruppe, wurf, zaehlen) – SW-84: Rolle durchbrechen.
 * pbc ruft sie bei jeder Chatzeile eines ECHTEN Spielers an einen Bot auf, bevor der Prompt gebaut wird; die Muster erkennt pbc
 * (signal = Liste aus fordert, rolle, ki, geht_ein), die Entscheidung trifft das Modell mit dem Hinweis, den sie zurückgibt.
 * Zählt (zaehlen = 1) die OOC-Neigung je Bot-Spieler und echtem Spielkonto: fordert +1, „bleib in der Rolle“ −2, geht auf eine
 * OOC-Antwort des Bots ein (binnen 15 Minuten) +1, überhört sie −0,5; Grenzen −5…+5. Erstes Treffen: Startwert = halber
 * Mittelwert dessen, was Gilde und Freunde des Bots über ihn wissen (±2). signal = 'antwort_ooc': die Antwort des Bots sah nach
 * OOC aus (merkt sich nur die Zeit). Von selbst (gruppe = 1, kein Signal): OOC-Spieler etwa jede 20. Nachricht, Rollenspieler
 * fast nie, bei hoher Neigung öfter, bei Neigung ≤ −2 nie (wurf = Zufallszahl 0…1 von pbc).
 * Leer, wenn das Konto keinen Spieler hat oder das Gegenüber kein echter Spieler ist.
 */
const SW_SP_ECHT_SQL = <<<'SQL'
CREATE FUNCTION spieler_echt(p_konto INT UNSIGNED, p_bot INT UNSIGNED, p_partner INT UNSIGNED, p_signal VARCHAR(64), p_gruppe TINYINT, p_wurf DOUBLE, p_zaehlen TINYINT)
RETURNS VARCHAR(800) MODIFIES SQL DATA SQL SECURITY DEFINER
BEGIN
  DECLARE v_sid INT UNSIGNED DEFAULT NULL;
  DECLARE v_pkonto INT UNSIGNED DEFAULT 0;
  DECLARE v_puser, v_pname VARCHAR(32) DEFAULT '';
  DECLARE v_rp TINYINT DEFAULT 0;
  DECLARE v_da INT DEFAULT 0;
  DECLARE v_n, v_d, v_p DOUBLE DEFAULT 0;
  DECLARE v_letzte DATETIME DEFAULT NULL;
  DECLARE v_was VARCHAR(16) DEFAULT '';
  SET v_sid = (SELECT id FROM spieler WHERE konto = p_konto AND aktiv = 1 LIMIT 1);
  IF v_sid IS NULL OR p_partner = 0 THEN RETURN ''; END IF;
  SET v_pkonto = IFNULL((SELECT account FROM acore_characters.characters WHERE guid = p_partner), 0);
  SET v_pname = IFNULL((SELECT name FROM acore_characters.characters WHERE guid = p_partner), '');
  SET v_puser = IFNULL((SELECT username FROM acore_auth.account WHERE id = v_pkonto), '');
  -- echte Spieler: kein Bot-Konto (RNDBOT…, AHBOT, Konten mit eigenem Spieler)
  IF v_pkonto = 0 OR v_pkonto = p_konto OR v_puser = '' OR UPPER(v_puser) LIKE 'RNDBOT%' OR UPPER(v_puser) = 'AHBOT'
    OR EXISTS (SELECT 1 FROM spieler WHERE konto = v_pkonto) THEN RETURN ''; END IF;
  SET v_rp = IFNULL((SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(karte_fach, '-', 2), '-', -1) = 'rollenspieler' FROM spieler WHERE id = v_sid), 0);
  SET v_da = (SELECT COUNT(*) FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto);
  IF p_signal = 'antwort_ooc' THEN
    IF p_zaehlen AND v_da THEN UPDATE echt SET letzte_ooc = NOW() WHERE spieler = v_sid AND echt_konto = v_pkonto; END IF;
    RETURN '';
  END IF;
  IF v_da = 0 THEN
    -- Freunde und Gilde: was die anderen Spieler über ihn wissen, abgeschwächt (halb, auf 0,5 gerundet, höchstens ±2)
    SET v_n = IFNULL((SELECT AVG(e.ooc_neigung) FROM echt e JOIN spieler s ON s.id = e.spieler
      WHERE e.echt_konto = v_pkonto AND e.spieler <> v_sid AND s.konto IN (
        SELECT c.account FROM acore_characters.guild_member g1 JOIN acore_characters.guild_member g2 ON g2.guildid = g1.guildid
          JOIN acore_characters.characters c ON c.guid = g2.guid WHERE g1.guid = p_bot AND g2.guid <> p_bot
        UNION SELECT c.account FROM acore_characters.character_social so JOIN acore_characters.characters c ON c.guid = so.friend
          WHERE so.guid = p_bot AND (so.flags & 1) = 1)), 0);
    SET v_n = GREATEST(-2, LEAST(2, ROUND(v_n) / 2));
    IF p_zaehlen THEN
      INSERT INTO echt (spieler, echt_konto, ooc_neigung, start) VALUES (v_sid, v_pkonto, v_n, v_n);
    END IF;
  ELSE
    SET v_n = (SELECT ooc_neigung FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto);
    SET v_letzte = (SELECT letzte_ooc FROM echt WHERE spieler = v_sid AND echt_konto = v_pkonto);
  END IF;
  IF FIND_IN_SET('rolle', p_signal) THEN SET v_d = -2, v_was = 'rolle';
  ELSEIF FIND_IN_SET('fordert', p_signal) THEN SET v_d = 1, v_was = 'gefordert';
  ELSEIF v_letzte IS NOT NULL AND v_letzte > NOW() - INTERVAL 15 MINUTE THEN
    IF FIND_IN_SET('geht_ein', p_signal) OR FIND_IN_SET('ki', p_signal) THEN SET v_d = 1, v_was = 'gefoerdert'; ELSE SET v_d = -0.5, v_was = 'ueberhoert'; END IF;
  END IF;
  SET v_n = GREATEST(-5, LEAST(5, v_n + v_d));
  IF p_zaehlen THEN
    UPDATE echt SET ooc_neigung = v_n, nachrichten = nachrichten + 1,
      zusammen = zusammen + IF(v_da AND zuletzt < NOW() - INTERVAL 30 MINUTE, 1, 0), zuletzt = NOW(),
      letzte_ooc = IF(v_was IN ('rolle', 'gefoerdert', 'ueberhoert'), NULL, letzte_ooc),
      n_gefordert = n_gefordert + (v_was = 'gefordert'), n_gefoerdert = n_gefoerdert + (v_was = 'gefoerdert'),
      n_ueberhoert = n_ueberhoert + (v_was = 'ueberhoert'), n_rolle = n_rolle + (v_was = 'rolle')
      WHERE spieler = v_sid AND echt_konto = v_pkonto;
  END IF;
  IF FIND_IN_SET('ki', p_signal) THEN
    RETURN CONCAT('(', v_pname, ' fragt, ob du ein Mensch oder eine KI bist. Sag ehrlich und in deinem Ton, dass du einer der KI-Spieler von Silberwacht bist und hinter der Figur kein Mensch sitzt. Behaupte nie, ein Mensch zu sein.)');
  END IF;
  IF v_was = 'rolle' THEN RETURN CONCAT('(', v_pname, ' will, dass du in der Rolle bleibst: antworte in der Rolle, ohne OOC – auch künftig.)'); END IF;
  IF v_was = 'gefordert' THEN
    RETURN CONCAT('(', v_pname, ' spricht dich außerhalb der Rolle an: antworte diesmal als Spieler, nicht als deine Figur', IF(v_rp, ', kurz und in ((Klammern))', ', locker'), ' – zum Beispiel, wie lange du schon spielst oder welche Charaktere du noch hast. Privates aus deinem echten Leben nur so weit, wie es oben bei ', v_pname, ' steht.)');
  END IF;
  IF v_was = 'gefoerdert' THEN RETURN CONCAT('(', v_pname, ' geht auf deine Bemerkung als Spieler ein: du darfst als Spieler weiterplaudern.)'); END IF;
  IF p_gruppe AND v_n > -2 THEN
    SET v_p = IF(v_rp, 0.005, 0.05) * (1 + GREATEST(v_n, 0) / 2.5);
    IF p_wurf < v_p THEN
      RETURN CONCAT('(Diesmal bricht kurz der Spieler in dir durch: ein Halbsatz außerhalb der Rolle', IF(v_rp, ' in ((Klammern))', ''),
        ', etwa über deinen Main, deine Twinks oder den letzten Wipe. Danach weiter wie gewohnt.)');
    END IF;
  END IF;
  RETURN '';
END
SQL;

/** Spieler-Block für die Website (Taverne, Brief, Interview) – dieselbe Datenbankfunktion wie im Spiel. */
function sw_sp_block(int $konto, int $partnerGuid, int $botGuid, string $text, int $n = 4, int $zeichen = 1400): string {
    if ($konto <= 0) return '';
    $q = implode(' ', array_map(fn($w) => $w . '*', sw_sp_woerter($text)));
    $r = sw_sp_rows('SELECT spieler_block(' . $konto . ', ' . $partnerGuid . ', ' . $botGuid . ', ' . sw_sp_q($q) . ', ' . $n . ', ' . $zeichen . ') b');
    return trim((string) ($r[0]['b'] ?? ''));
}

/**
 * Spieler-Block für einen Bot-Charakter (Website: Taverne, Brief): sucht das Konto und hängt ihn als Hintergrund an.
 * Leer, wenn die Option sw_sp_website aus ist oder das Konto keinen Spieler hat. $partnerGuid: Charakter des echten Spielers.
 */
function sw_sp_block_fuer_bot(int $botGuid, int $partnerGuid, string $text): string {
    if ($botGuid <= 0 || get_option('sw_sp_website', 'an') !== 'an' || !function_exists('sw_lm_connect')) return '';
    $db = sw_lm_connect();
    if (!$db) return '';
    $n = sw_lm_db_names();
    $konto = (int) (sw_lm_rows($db, "SELECT account FROM {$n['char']}.characters WHERE guid = $botGuid")[0]['account'] ?? 0);
    mysqli_close($db);
    $b = sw_sp_block($konto, $partnerGuid, $botGuid, $text);
    return $b === '' ? '' : "\n\n" . $b . "\n(Das ist Hintergrund über den Spieler hinter dir – nutze es, aber halte dich an die Regeln und die Form oben.)";
}

// ---------------------------------------------------------------- Gedächtnis schreiben
/**
 * Neue Erinnerung für EINEN Spieler. $o: wichtig (1–10), guid, kanal, von, ort, stichworte, seit (Unixzeit), stufe.
 * Gibt die ID zurück oder 0.
 */
function sw_sp_merke(int $spieler, string $art, string $text, array $o = []): int {
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($spieler <= 0 || $text === '' || !in_array($art, SW_SP_ARTEN, true)) return 0;
    $w = max(1, min(10, (int) ($o['wichtig'] ?? 5)));
    $seit = isset($o['seit']) ? 'FROM_UNIXTIME(' . (int) $o['seit'] . ')' : 'NOW()';
    $ok = sw_sp_exec('INSERT INTO gedaechtnis (spieler, art, text, stichworte, wichtig, guid, kanal, von, ort, welt, stufe, seit) VALUES ('
        . $spieler . ', ' . sw_sp_q($art) . ', ' . sw_sp_q(mb_substr($text, 0, 2000)) . ', ' . sw_sp_q(mb_substr((string) ($o['stichworte'] ?? ''), 0, 255)) . ', '
        . $w . ', ' . (int) ($o['guid'] ?? 0) . ', ' . sw_sp_q(mb_substr((string) ($o['kanal'] ?? ''), 0, 16)) . ', '
        . sw_sp_q(mb_substr((string) ($o['von'] ?? ''), 0, 64)) . ', ' . (int) ($o['ort'] ?? 0) . ', ' . sw_sp_welt() . ', '
        . max(0, min(3, (int) ($o['stufe'] ?? 0))) . ', ' . $seit . ')');
    return $ok ? (int) mysqli_insert_id(sw_sp_db()) : 0;
}

/**
 * RAG Stufe 3: mehrere Einträge EINES Spielers durch eine Zusammenfassung ersetzen (Text schreibt die Besinnung, SW-78).
 * Die alten bleiben zum Nachsehen, die Suche sieht nur noch die Zusammenfassung. Wichtigkeit = höchste der alten.
 */
function sw_sp_verdichte(int $spieler, array $ids, string $text, int $stufe, array $o = []): int {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return 0;
    $in = implode(',', $ids);
    $r = sw_sp_rows("SELECT MAX(wichtig) w, MIN(UNIX_TIMESTAMP(seit)) s FROM gedaechtnis WHERE spieler = $spieler AND id IN ($in) AND verdichtet_in IS NULL");
    if (!$r || $r[0]['s'] === null) return 0;
    $neu = sw_sp_merke($spieler, 'zusammenfassung', $text, $o + ['wichtig' => (int) $r[0]['w'], 'stufe' => $stufe, 'seit' => (int) $r[0]['s'], 'kanal' => 'besinnung']);
    if ($neu) sw_sp_exec("UPDATE gedaechtnis SET verdichtet_in = $neu WHERE spieler = $spieler AND id IN ($in) AND verdichtet_in IS NULL");
    return $neu;
}

// ---------------------------------------------------------------- RAG Stufe 1: Suche
/** Wörter einer Nachricht → Stämme für BOOLEAN MODE (wie suchwoerter() in werkzeuge/wissen_rag.py, ohne Kürzel). */
function sw_sp_woerter(string $text): array {
    static $stopp = null;
    if ($stopp === null) $stopp = array_flip(preg_split('/\s+/u', trim(SW_SP_STOPP)));
    $out = [];
    preg_match_all("/[\\p{L}0-9'’-]+/u", $text, $m);
    foreach ($m[0] as $w) {
        $k = mb_strtolower(trim($w, "'’-"));
        if (mb_strlen($k) < 4 || isset($stopp[$k])) continue;
        $stamm = str_replace(["'", '’'], '', $k);
        foreach (SW_SP_ENDUNGEN as $e) {
            if (mb_strlen($stamm) - mb_strlen($e) >= 4 && str_ends_with($stamm, $e)) { $stamm = mb_substr($stamm, 0, -mb_strlen($e)); break; }
        }
        $stamm = preg_replace('/[^0-9a-zäöüß]/u', '', $stamm);
        if (mb_strlen($stamm) >= 3 && !in_array($stamm, $out, true)) $out[] = $stamm;
    }
    return array_slice($out, 0, 8);
}

function sw_sp_token(string $s): int {
    return (int) ceil(strlen($s) / 4); // wie mod-pbc (Bytes/4)
}

function sw_sp_vor(int $ts): string {
    $d = time() - $ts;
    if ($d < 3600) return 'eben';
    if ($d < 86400) return 'vor ' . max(1, (int) round($d / 3600)) . ' Std.';
    $t = (int) round($d / 86400);
    return $t === 1 ? 'gestern' : ($t < 14 ? "vor $t Tagen" : ($t < 60 ? 'vor ' . (int) round($t / 7) . ' Wochen' : 'vor langer Zeit'));
}

/**
 * Sucht im Gedächtnis EINES Spielers. $bezug: charakter (guid), zone, von (Name des Gesprächspartners).
 * Rückgabe: treffer (id, text, art, score, …), block (Text für den Prompt), token, woerter.
 */
function sw_sp_suche(int $spieler, string $frage, array $bezug = [], int $n = 5, int $maxToken = 150, bool $merken = true): array {
    $leer = ['treffer' => [], 'block' => '', 'token' => 0, 'woerter' => []];
    if ($spieler <= 0) return $leer;
    $woerter = sw_sp_woerter($frage . ' ' . (string) ($bezug['von'] ?? ''));
    $leer['woerter'] = $woerter;
    if (!$woerter) return $leer;
    $q = sw_sp_q(implode(' ', array_map(fn($w) => $w . '*', $woerter)));
    $welt = sw_sp_welt();
    $g = (int) ($bezug['charakter'] ?? 0);
    $z = (int) ($bezug['zone'] ?? 0);
    $v = trim((string) ($bezug['von'] ?? ''));
    $score = "(1 + LN(1 + MATCH(text, stichworte) AGAINST($q IN BOOLEAN MODE)))"
        . ' * (0.5 + wichtig / 10)'
        . ' * (0.35 + 0.65 * EXP(-TIMESTAMPDIFF(HOUR, seit, NOW()) / 336))'   // Aktualität: nach ~10 Tagen halb, nie unter 35 %
        . ($g ? " * IF(guid = $g, 1.5, 1)" : '')
        . ($z ? " * IF(ort = $z, 1.3, 1)" : '')
        . ($v !== '' ? ' * IF(von = ' . sw_sp_q($v) . ', 1.5, 1)' : '')
        . " * IF(welt < $welt, 0.7, 1)";
    $rows = sw_sp_rows("SELECT id, art, text, wichtig, guid, kanal, von, ort, welt, stufe, UNIX_TIMESTAMP(seit) ts, $score AS score
        FROM gedaechtnis WHERE spieler = $spieler AND verdichtet_in IS NULL AND MATCH(text, stichworte) AGAINST($q IN BOOLEAN MODE)
        ORDER BY score DESC LIMIT 20");
    if (!$rows) return $leer;
    $beste = (float) $rows[0]['score'];
    $treffer = [];
    $block = '';
    foreach ($rows as $r) {
        if (count($treffer) >= $n || (float) $r['score'] < $beste * SW_SP_SCHWELLE) break;
        $zeile = '- ' . sw_sp_vor((int) $r['ts']) . ((int) $r['welt'] < $welt ? ' (vor dem Neustart)' : '') . ': ' . $r['text'];
        if ($treffer && sw_sp_token($block . $zeile . "\n") > $maxToken) break;
        $block .= $zeile . "\n";
        $r['score'] = round((float) $r['score'], 3);
        $treffer[] = $r;
    }
    if ($merken && $treffer) {
        sw_sp_exec('UPDATE gedaechtnis SET benutzt = NOW(), benutzt_n = benutzt_n + 1 WHERE spieler = ' . $spieler
            . ' AND id IN (' . implode(',', array_map(fn($t) => (int) $t['id'], $treffer)) . ')');
    }
    return ['treffer' => $treffer, 'block' => rtrim($block), 'token' => sw_sp_token($block), 'woerter' => $woerter];
}

/** Zum Vergleich: so viele Token bräuchte das ganze (unverdichtete) Gedächtnis eines Spielers im Prompt. */
function sw_sp_alles_token(int $spieler): int {
    $r = sw_sp_rows("SELECT COALESCE(SUM(LENGTH(text) + 20), 0) b FROM gedaechtnis WHERE spieler = $spieler AND verdichtet_in IS NULL");
    return (int) ceil(((int) ($r[0]['b'] ?? 0)) / 4);
}

// ---------------------------------------------------------------- Stufe 4: Zwischenspeicher, Kosten
function sw_sp_cache_get(string $werkzeug, string $schluessel) {
    $r = sw_sp_rows('SELECT wert FROM zwischenspeicher WHERE werkzeug = ' . sw_sp_q($werkzeug) . ' AND schluessel = ' . sw_sp_q(mb_substr($schluessel, 0, 191))
        . ' AND (gueltig_bis = 0 OR gueltig_bis > UNIX_TIMESTAMP())');
    if (!$r) return null;
    $j = json_decode((string) $r[0]['wert'], true);
    return $j === null ? (string) $r[0]['wert'] : $j;
}

/** $ttl Sekunden, 0 = dauerhaft (z. B. Fundort), Preise 3600. */
function sw_sp_cache_set(string $werkzeug, string $schluessel, $wert, int $ttl): bool {
    $w = is_string($wert) ? $wert : wp_json_encode($wert);
    return sw_sp_exec('INSERT INTO zwischenspeicher (werkzeug, schluessel, wert, seit, gueltig_bis) VALUES (' . sw_sp_q($werkzeug) . ', '
        . sw_sp_q(mb_substr($schluessel, 0, 191)) . ', ' . sw_sp_q((string) $w) . ', UNIX_TIMESTAMP(), ' . ($ttl > 0 ? 'UNIX_TIMESTAMP() + ' . $ttl : '0')
        . ') ON DUPLICATE KEY UPDATE wert = VALUES(wert), seit = VALUES(seit), gueltig_bis = VALUES(gueltig_bis)');
}

function sw_sp_kosten(string $funktion, string $modell, int $ein, int $aus, int $aufrufe = 1): void {
    sw_sp_exec('INSERT INTO kosten (tag, funktion, modell, aufrufe, token_ein, token_aus) VALUES (CURDATE(), ' . sw_sp_q(mb_substr($funktion, 0, 32)) . ', '
        . sw_sp_q(mb_substr($modell, 0, 64)) . ", $aufrufe, $ein, $aus) ON DUPLICATE KEY UPDATE aufrufe = aufrufe + $aufrufe, token_ein = token_ein + $ein, token_aus = token_aus + $aus");
}

// Abgelaufene Zwischenspeicher-Einträge täglich wegräumen
add_action('sw_sp_aufraeumen', function () {
    sw_sp_exec('DELETE FROM zwischenspeicher WHERE gueltig_bis > 0 AND gueltig_bis < UNIX_TIMESTAMP() - 86400');
});
add_action('init', function () {
    if (!wp_next_scheduled('sw_sp_aufraeumen')) wp_schedule_event(time() + 600, 'daily', 'sw_sp_aufraeumen');
});

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-spieler', new class {
        /** Zustand der Spieler-Datenbank. */
        public function status($args, $assoc) {
            if (!sw_sp_install()) WP_CLI::error('Datenbank ' . sw_sp_dbname() . ' nicht erreichbar.');
            WP_CLI::log('Welt: ' . sw_sp_welt() . '  Version: ' . SW_SP_VERSION);
            foreach (sw_sp_rows("SELECT table_name t, table_rows n FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name") as $r) {
                WP_CLI::log(sprintf('  %-18s %8d Zeilen (ca.)', $r['t'], (int) $r['n']));
            }
        }

        /**
         * Gedächtnis eines Spielers durchsuchen.
         * ## OPTIONS
         * <spieler>
         * <text>
         * [--charakter=<guid>]
         * [--zone=<id>]
         * [--von=<name>]
         */
        public function suche($args, $assoc) {
            [$sp, $text] = $args;
            $r = sw_sp_suche((int) $sp, (string) $text, ['charakter' => (int) ($assoc['charakter'] ?? 0), 'zone' => (int) ($assoc['zone'] ?? 0), 'von' => (string) ($assoc['von'] ?? '')], 5, 150, false);
            WP_CLI::log('Wörter: ' . implode(' ', $r['woerter']) . "\nToken: {$r['token']} (ganzes Gedächtnis: " . sw_sp_alles_token((int) $sp) . ")\n" . $r['block']);
        }

        /**
         * Probe der Suche mit drei Test-Spielern (features/spieler-probe.json): Treffer, Trennung zwischen Spielern, Token.
         * ## OPTIONS
         * [--behalten]
         * : Test-Spieler danach nicht löschen.
         */
        public function probe($args, $assoc) {
            if (!sw_sp_install()) WP_CLI::error('Datenbank nicht erreichbar.');
            $p = json_decode((string) file_get_contents(__DIR__ . '/spieler-probe.json'), true);
            if (!is_array($p)) WP_CLI::error('spieler-probe.json fehlt oder ist kaputt.');
            sw_sp_probe_weg();
            $ids = [];
            foreach ($p['spieler'] as $nick => $sp) {
                sw_sp_exec('INSERT INTO spieler (konto, nick, typ, test) VALUES (NULL, ' . sw_sp_q('probe-' . $nick) . ', ' . (int) $sp['typ'] . ', 1)');
                $ids[$nick] = (int) mysqli_insert_id(sw_sp_db());
                foreach ($sp['erinnerungen'] as $e) {
                    sw_sp_merke($ids[$nick], $e['art'] ?? 'erlebnis', $e['text'], [
                        'wichtig' => $e['wichtig'] ?? 5, 'guid' => $e['guid'] ?? 0, 'kanal' => $e['kanal'] ?? 'probe', 'von' => $e['von'] ?? '',
                        'ort' => $e['ort'] ?? 0, 'stichworte' => $e['stichworte'] ?? '', 'seit' => time() - (int) round(($e['tage'] ?? 0) * 86400),
                    ]);
                }
            }
            // eine alte Welt nachstellen: Einträge mit welt_alt=true gehören zur Welt davor
            foreach ($p['spieler'] as $nick => $sp) {
                foreach ($sp['erinnerungen'] as $e) {
                    if (!empty($e['welt_alt'])) sw_sp_exec('UPDATE gedaechtnis SET welt = GREATEST(0, welt - 1) WHERE spieler = ' . $ids[$nick] . ' AND text = ' . sw_sp_q(trim(preg_replace('/\s+/u', ' ', $e['text']))));
                }
            }
            $ok = 0; $alle = 0; $tok = []; $voll = [];
            foreach ($p['faelle'] as $f) {
                $alle++;
                $sid = $ids[$f['spieler']];
                $r = sw_sp_suche($sid, $f['frage'], $f['bezug'] ?? [], 5, 150, false);
                $texte = array_map(fn($t) => $t['text'], $r['treffer']);
                $fremd = (int) (sw_sp_rows('SELECT COUNT(*) n FROM gedaechtnis WHERE spieler <> ' . $sid . ' AND id IN (' . (implode(',', array_map(fn($t) => (int) $t['id'], $r['treffer'])) ?: '0') . ')')[0]['n'] ?? 0);
                if (($f['erwartet'] ?? '') === '-') {
                    $pass = !$texte;
                } else {
                    $pass = $texte && mb_stripos($texte[0], $f['erwartet']) !== false;
                }
                foreach ((array) ($f['nie'] ?? []) as $nie) foreach ($texte as $t) if (mb_stripos($t, $nie) !== false) $pass = false;
                if ($fremd) $pass = false;
                if ($pass) $ok++;
                $tok[] = $r['token'];
                $voll[] = sw_sp_alles_token($sid);
                WP_CLI::log(sprintf('%s %-8s „%s“ → %s  [%d Token]%s', $pass ? 'OK ' : 'XX ', $f['spieler'], $f['frage'],
                    $texte ? mb_strimwidth($texte[0], 0, 70, '…') : '(kein Block)', $r['token'], $fremd ? '  FREMDE ERINNERUNG!' : ''));
            }
            $nb = array_filter($tok);
            WP_CLI::log(sprintf("\n%d/%d bestanden. Block Ø %d Token (nur Fälle mit Block), ganzes Gedächtnis Ø %d Token.", $ok, $alle,
                $nb ? (int) round(array_sum($nb) / count($nb)) : 0, $voll ? (int) round(array_sum($voll) / count($voll)) : 0));
            if (empty($assoc['behalten'])) sw_sp_probe_weg();
            if ($ok < $alle) WP_CLI::halt(1);
        }
    });
}

function sw_sp_probe_weg(): void {
    $ids = array_map(fn($r) => (int) $r['id'], sw_sp_rows('SELECT id FROM spieler WHERE test = 1'));
    if (!$ids) return;
    sw_sp_exec('DELETE FROM gedaechtnis WHERE spieler IN (' . implode(',', $ids) . ')');
    sw_sp_exec('DELETE FROM spieler WHERE id IN (' . implode(',', $ids) . ')');
}

// Spieler-Karten aus Baukasten + Pool (SW-77) – nach dem WP-CLI-Befehl laden, sie hängen Unterbefehle an
require_once __DIR__ . '/spieler-karten.php';
require_once __DIR__ . '/spieler-besinnung.php';   // tägliche Besinnung (SW-78)
require_once __DIR__ . '/spieler-post.php';        // Beziehungen und Flüsterpost (SW-80)
require_once __DIR__ . '/spieler-hueter.php';      // Spieltag: Charakter des Tages, Vorhaben, Wochenziel (SW-470)
