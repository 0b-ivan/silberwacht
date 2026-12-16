<?php
/*
 * Funktion „Ehrenhalle“ ([sw_ehrenhalle], Seite /ehrenhalle/) – Epic SW-338, Grundlage SW-347, Seite SW-348, Stunde null SW-353.
 * Konzept: /Volumes/Offline/_staging/KONZEPT-Ehrenhalle.md (Entscheidungen des Users vom 3.12.2026).
 *
 * Flügel der Ruheständler: Jeder Bot, den Playerbots (0027–0029) in den Ruhestand schickt (acore_characters.sw_bot_ruhestand),
 * bekommt eine Ehrentafel. Ihre Verdienste werden beim Ruhestand EINGEFROREN in {prefix}sw_eh_tafel geschrieben und danach nie
 * mehr aus Spieldaten gelesen – so überlebt die Halle Zeitalterwechsel und Stunde null (sw-stunde-null.sh nimmt wp_sw_eh_* aus,
 * außer mit --ehrenhalle-zuruecksetzen). guids wiederholen sich nach einer Stunde null, darum zeigt die Seite Tafeln per id.
 *
 * Ränge: 1 Tafel (jeder), 2 Büste (Verdienstpunkte ab dem 90. Perzentil aller Tafeln, beim Einfrieren entschieden),
 *        3 Statue (je Fraktion der Verdienteste eines abgeschlossenen Monats, vergeben vom Takt nach Monatsende).
 * Punkte steuern nur den Rang; die Seite zeigt Verdienste in Worten, keine Punkte (keine zweite Bestenliste).
 * Rückkehr aus dem Ruhestand: die Tafel bleibt mit Vermerk; geht der Bot erneut, entsteht eine zweite Tafel (zweite Dienstzeit).
 *
 * Flügel der Helden (SW-349): Bots, die noch spielen, bekommen Ehrentitel aus Spieldaten ({prefix}sw_eh_titel, je Welt; nie aberkannt):
 * Wegbereiter (erster Bot seiner Klasse auf Stufe 10/20/…/80), Bezwinger von <Boss/seltener Gegner> (sw_zs_events),
 * Verteidiger von <Stadt> (eigene Stichprobe alle 5 Minuten während einer Belagerung: Bots in der eigenen Hauptstadt),
 * Gefährte der Abenteurer (Bindung mit einem echten Spieler), Handelsfürst (unter den Größten eines Auktionshauses),
 * Unverwüstlich (viele Stufen ohne Tod laut Gedenkstätte). {prefix}sw_eh_held hält Name/Klasse/Stufe für die Banner.
 * Wer in den Ruhestand geht, nimmt seine Titel mit auf die Tafel (Spalte titel, zählen zu den Verdienstpunkten).
 * Stadtwache (Konzept) entfällt: die Wache besteht aus Rekruten echter Spieler, nicht aus Bots.
 *
 * Abschiedsworte und Gästebuch (SW-351): Für Büste und Standbild schreibt der Hüter-Spieler (SW-76, sw_spieler.spieler mit diesem
 * Konto) einmal ein paar Sätze aus seinem eigenen Gedächtnis (spieler_block) – Modell v4-flash ohne Nachdenken, höchstens
 * SW_EH_KI_TAG Aufrufe am Tag (Option sw_eh_ki_tag; Option sw_eh_ki = aus schaltet ab). Ohne Hüter bleibt die feste Inschrift.
 * Gästebuch ({prefix}sw_eh_gast) unter Büste und Standbild: angemeldete Nutzer (je Tafel ein Eintrag, anonym als „Ein Abenteurer“,
 * mit Namen nur per Häkchen), dazu schreiben bis zu zwei Bot-Freunde (mod_pbc_bot_bonds) über die Spieler hinter ihnen.
 * Die Kommentar-Funktion SW-89 aus dem Konzept gibt es noch nicht; eigene Tabelle, damit das Gästebuch die Stunde null überlebt.
 *
 * Flügel der Abenteurer (SW-350): echte Spieler je Spielkonto (wie die Bestenliste: ohne Bots, Test- und Spielleiter-Konten), ab einer Stunde
 * Spielzeit. {prefix}sw_eh_abenteurer hält den Hauptcharakter, die gespielten Zeitalter (Veteran), Ehrentitel aller Welten (u. a. Wegbereiter
 * unter den Abenteurern, Bezwinger, Verteidiger) und Abzeichen auf Stufe 3; bleibt nach der Stunde null stehen. Baumeister von Silberwacht
 * ({prefix}sw_eh_baumeister, eingefroren): Karten des Arbeitsbretts aus einer Spielermeldung (sw_meldung) oder einem GM-Ticket, die live
 * gingen – auch von Spielleitern (User 3.12.), Name und Nutzer stehen darum in der Baumeister-Zeile selbst. Namen sehen nur angemeldete Besucher; Gäste lesen „Ein Abenteurer“, außer der Spieler setzt das Häkchen (Nutzer-Meta sw_eh_namentlich,
 * im Flügel und unter „Mein Konto“).
 * Von Hand: wp sw-ehrenhalle takt | titel | zeige <id|Name> | punkte | neu-bewerten (nach geänderten Gewichten: Punkte, Büsten, Statuen neu)
 *           wp sw-ehrenhalle abschied [<id>] [--neu]  |  gast <id> [--weg=<eintrag>]
 */
defined('ABSPATH') || exit;

const SW_EH_DB = 6;   // 3: Abschiedsworte (abschied_von, ki) und Gästebuch (SW-351), 4: Abenteurer und Baumeister (SW-350), 5: Baumeister mit Name, 6: Erprobt (SW-598)
const SW_EH_PRO_SEITE = 48;
// Gewichte der Verdienstpunkte (Option sw_eh_gewichte überschreibt einzelne Werte)
const SW_EH_GEWICHTE = [
    'stufe' => 2, 'stunden' => 1, 'quests' => 0.5, 'erfolge' => 2, 'ehrfuerchtig' => 10, 'siege' => 0.05,   // Bots schlagen sich ständig: Siege nur leicht
    'bosse' => 15, 'selten' => 10, 'belagerungen' => 20, 'freunde' => 5, 'abenteurer' => 25, 'titel' => 10,
];
// Ehrentitel (SW-349): Art => [Name im Filter, Erklärung]
const SW_EH_TITEL_ART = [
    'wegbereiter' => ['Wegbereiter', 'als erster Bot einer Klasse auf Stufe 10, 20 … 80 in dieser Welt'],
    'bezwinger' => ['Bezwinger', 'bezwang einen Boss oder als Erster einen seltenen Gegner'],
    'verteidiger' => ['Verteidiger', 'stand während einer Belagerung in der eigenen Hauptstadt'],
    'gefaehrte' => ['Gefährte der Abenteurer', 'Freund oder Weggefährte eines echten Spielers'],
    'handel' => ['Handelsfürst', 'unter den drei größten Händlern eines Auktionshauses'],
    'unverwuestlich' => ['Unverwüstlich', 'mindestens zehn Stufen seit dem letzten Tod'],
];
const SW_EH_HANDEL = ['plaetze' => 3, 'gold' => 100];   // Handelsfürst: die besten 3 je Auktionshaus, ab 100 Gold Umsatz
const SW_EH_UNVERWUESTLICH = 10;                         // Stufen ohne Tod
const SW_EH_KI_TAG = 20;        // KI-Aufrufe (Abschiedsworte + Gästebuch der Freunde) je Tag, Option sw_eh_ki_tag
const SW_EH_KI_LAUF = 4;        // Tafeln je Takt
const SW_EH_GAST_MAX = 400;     // Zeichen je Gästebucheintrag
const SW_EH_GAST_TAG = 5;       // Einträge je Nutzer und Tag
const SW_EH_GAST_FEHLER = [
    'e_login' => 'Bitte melde dich an, um dich ins Gästebuch einzutragen.',
    'e_nonce' => 'Die Sitzung ist abgelaufen. Bitte versuch es noch einmal.',
    'e_tafel' => 'Ins Gästebuch kann man sich nur bei Büsten und Standbildern eintragen.',
    'e_text' => 'Der Eintrag braucht 3 bis 400 Zeichen.',
    'e_link' => 'Links sind im Gästebuch nicht erlaubt.',
    'e_doppelt' => 'Du hast dich hier schon eingetragen.',
    'e_tag' => 'Für heute hast du genug Einträge geschrieben. Morgen wieder.',
    'e_flood' => 'Bitte warte einen Moment vor dem nächsten Eintrag.',
    'ok' => 'Danke, dein Eintrag steht im Gästebuch.',
    'weg' => 'Dein Eintrag ist zurückgezogen.',
];
const SW_EH_INSCHRIFTEN = [   // ohne er/sie: passen zu jedem Bot
    'Das Schwert ruht, der Name bleibt.',
    'Ging viele Wege, damit andere sie leichter fanden.',
    'Hier endet ein langer Weg in Ehren.',
    'Treu im Dienst, ruhig im Abschied.',
    'Was hier begann, tragen andere weiter.',
    'Azeroth ist ein wenig ärmer ohne diesen Namen.',
    'Kein Lied ist lang genug für all diese Tage.',
    'Die Straßen erinnern sich an diese Schritte.',
    'Die Pflicht getan und mehr als das.',
    'Möge das Feuer im Kamin nie ausgehen.',
    'Sah die Welt jung werden.',
    'Wer diesen Namen kennt, erzählt noch heute davon.',
];
const SW_EH_VOLK_ICON = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'undead', 6 => 'tauren', 7 => 'gnome', 8 => 'troll',
    10 => 'bloodelf', 11 => 'draenei'];
const SW_EH_RANG = [1 => 'Tafel', 2 => 'Büste', 3 => 'Standbild'];
const SW_EH_MONATE = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni', 7 => 'Juli', 8 => 'August',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];

function sw_eh_t(string $was = 'tafel'): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_eh_' . $was;
}

function sw_eh_install(): void {
    if ((int) get_option('sw_eh_db') >= SW_EH_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $cc = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sw_eh_t() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  art varchar(12) NOT NULL DEFAULT 'ruhestand',
  guid int(10) unsigned NOT NULL DEFAULT 0,
  konto int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  rasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  geschlecht tinyint(3) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  fraktion tinyint(3) unsigned NOT NULL DEFAULT 0,
  zeitalter varchar(24) NOT NULL DEFAULT '',
  kapitel varchar(80) NOT NULL DEFAULT '',
  stand varchar(12) NOT NULL DEFAULT '',
  welt int(10) unsigned NOT NULL DEFAULT 0,
  dienst_von int(10) unsigned NOT NULL DEFAULT 0,
  dienst_bis int(10) unsigned NOT NULL DEFAULT 0,
  spielzeit int(10) unsigned NOT NULL DEFAULT 0,
  zurueck int(10) unsigned NOT NULL DEFAULT 0,
  rang tinyint(3) unsigned NOT NULL DEFAULT 1,
  punkte int(10) unsigned NOT NULL DEFAULT 0,
  verdienste longtext NOT NULL,
  titel text NOT NULL,
  gilde varchar(48) NOT NULL DEFAULT '',
  geschichte text NOT NULL,
  bild_id bigint(20) unsigned NOT NULL DEFAULT 0,
  abschied text NOT NULL,
  abschied_von varchar(32) NOT NULL DEFAULT '',
  ki tinyint(3) unsigned NOT NULL DEFAULT 0,
  sichtbar tinyint(3) unsigned NOT NULL DEFAULT 1,
  angelegt int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY dienst (art,guid,dienst_bis),
  KEY bis (dienst_bis),
  KEY rang (rang,dienst_bis),
  KEY name (name)
) $cc;");
    dbDelta('CREATE TABLE ' . sw_eh_t('titel') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  welt int(10) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  schluessel varchar(64) NOT NULL DEFAULT '',
  titel varchar(80) NOT NULL DEFAULT '',
  zusatz varchar(160) NOT NULL DEFAULT '',
  seit int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY titel (welt,guid,schluessel),
  KEY seit (welt,seit)
) $cc;");
    dbDelta('CREATE TABLE ' . sw_eh_t('held') . " (
  welt int(10) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  rasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  geschlecht tinyint(3) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  fraktion tinyint(3) unsigned NOT NULL DEFAULT 0,
  gilde varchar(48) NOT NULL DEFAULT '',
  titel_n smallint(5) unsigned NOT NULL DEFAULT 0,
  zuletzt int(10) unsigned NOT NULL DEFAULT 0,
  ruhestand tinyint(3) unsigned NOT NULL DEFAULT 0,
  bild_id bigint(20) unsigned NOT NULL DEFAULT 0,
  aktualisiert int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (welt,guid),
  KEY liste (welt,ruhestand,titel_n)
) $cc;");
    dbDelta('CREATE TABLE ' . sw_eh_t('belagerung') . " (
  started int(10) unsigned NOT NULL DEFAULT 0,
  city tinyint(3) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  erst int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (started,city,guid)
) $cc;");
    // Gästebuch (SW-351): art nutzer (WP-Konto) oder freund (Bot-Freund über den Spieler dahinter)
    dbDelta('CREATE TABLE ' . sw_eh_t('gast') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  tafel bigint(20) unsigned NOT NULL DEFAULT 0,
  art varchar(8) NOT NULL DEFAULT 'nutzer',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(48) NOT NULL DEFAULT '',
  namentlich tinyint(3) unsigned NOT NULL DEFAULT 0,
  text text NOT NULL,
  zeit int(10) unsigned NOT NULL DEFAULT 0,
  sichtbar tinyint(3) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY tafel (tafel,sichtbar,zeit),
  KEY nutzer (user_id,zeit)
) $cc;");
    // Abenteurer (SW-350): je Spielkonto; titel/zeitalter sammeln über alle Welten
    dbDelta('CREATE TABLE ' . sw_eh_t('abenteurer') . " (
  konto int(10) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  rasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  geschlecht tinyint(3) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  fraktion tinyint(3) unsigned NOT NULL DEFAULT 0,
  chars smallint(5) unsigned NOT NULL DEFAULT 0,
  spielzeit int(10) unsigned NOT NULL DEFAULT 0,
  welt int(10) unsigned NOT NULL DEFAULT 0,
  seit int(10) unsigned NOT NULL DEFAULT 0,
  zeitalter text NOT NULL,
  titel text NOT NULL,
  abzeichen text NOT NULL,
  baumeister smallint(5) unsigned NOT NULL DEFAULT 0,
  erprobt smallint(5) unsigned NOT NULL DEFAULT 0,
  punkte int(10) unsigned NOT NULL DEFAULT 0,
  aktualisiert int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (konto),
  KEY punkte (punkte)
) $cc;");
    dbDelta('CREATE TABLE ' . sw_eh_t('baumeister') . " (
  aufgabe bigint(20) unsigned NOT NULL DEFAULT 0,
  konto int(10) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  art varchar(16) NOT NULL DEFAULT '',
  titel varchar(200) NOT NULL DEFAULT '',
  live int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (aufgabe),
  KEY konto (konto,live)
) $cc;");
    // SW-598: Baumeister, die eine Neuerung erprobt haben (Schalter auf „beta“, Konto im Baumeister-Kreis, bevor er „an“ ging). Eingefroren.
    dbDelta('CREATE TABLE ' . sw_eh_t('erprobt') . " (
  konto int(10) unsigned NOT NULL DEFAULT 0,
  schalter varchar(64) NOT NULL DEFAULT '',
  beschreibung varchar(255) NOT NULL DEFAULT '',
  an int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (konto,schalter),
  KEY an (an)
) $cc;");
    update_option('sw_eh_db', SW_EH_DB, false);
}

function sw_eh_gewichte(): array {
    return array_merge(SW_EH_GEWICHTE, array_intersect_key((array) get_option('sw_eh_gewichte', []), SW_EH_GEWICHTE));
}

/** Punkte aus eingefrorenen Verdiensten. */
function sw_eh_punkte(array $v, int $stufe, int $spielzeit): int {
    $g = sw_eh_gewichte();
    $p = $g['stufe'] * $stufe + $g['stunden'] * intdiv($spielzeit, 3600);
    foreach (['quests', 'erfolge', 'ehrfuerchtig', 'siege', 'freunde', 'abenteurer'] as $k) $p += $g[$k] * (int) ($v[$k] ?? 0);
    $p += $g['bosse'] * (int) ($v['bosse_n'] ?? 0) + $g['selten'] * (int) ($v['selten_n'] ?? 0) + $g['belagerungen'] * (int) ($v['belagerungen_n'] ?? 0)
        + $g['titel'] * (int) ($v['titel_n'] ?? 0);
    return (int) round($p);
}

/** Für den Takt: Monat Ym einer Unix-Zeit in der Zeitzone der Website. */
function sw_eh_ym(int $ts): int {
    return (int) wp_date('Ym', $ts);
}

// ---------------------------------------------------------------- Takt
add_action('init', function () {
    if (!wp_next_scheduled('sw_eh_takt')) wp_schedule_event(time() + 240, 'hourly', 'sw_eh_takt');
});
add_action('sw_eh_takt', 'sw_eh_takt');

function sw_eh_takt(): array {
    $sum = ['neu' => 0, 'buesten' => 0, 'statuen' => 0, 'rueckkehr' => 0, 'titel' => 0, 'helden' => 0];
    if (!function_exists('sw_lm_connect')) return $sum;
    sw_eh_install();
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    global $wpdb;
    $t = sw_eh_t();
    $now = time();
    $hat = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = " . str_replace('`', "'", $n['char'])
        . " AND table_name = 'sw_bot_ruhestand'");
    // 0) Ehrentitel vergeben und Banner der Helden auffrischen (vor dem Einfrieren: Ruheständler nehmen ihre Titel mit)
    [$sum['titel'], $sum['helden']] = sw_eh_titel_vergeben($db);
    // 0b) Baumeister und Abenteurer (SW-350)
    $sum['baumeister'] = sw_eh_baumeister_auffrischen($db) + sw_eh_erprobt_auffrischen($db);
    $sum['abenteurer'] = sw_eh_abenteurer_auffrischen($db);
    if (!(int) ($hat[0]['n'] ?? 0)) {
        mysqli_close($db);
        if ($sum['titel'] || $sum['baumeister']) update_option('sw_eh_ver', (int) get_option('sw_eh_ver', 0) + 1, false);
        return $sum;
    }

    // 1) Rückkehrer vermerken (die Tafel bleibt)
    foreach (sw_lm_rows($db, "SELECT guid, seit, zurueck FROM {$n['char']}.sw_bot_ruhestand WHERE aktiv = 0 AND zurueck > 0") as $r) {
        $sum['rueckkehr'] += (int) $wpdb->query($wpdb->prepare("UPDATE $t SET zurueck = %d WHERE art = 'ruhestand' AND guid = %d AND dienst_bis = %d AND zurueck = 0",
            (int) $r['zurueck'], (int) $r['guid'], (int) $r['seit']));
    }

    // 2) Neue Ruheständler einfrieren (auch schon Zurückgekehrte, die der Takt verpasst hat – ihre Daten sind dann von später)
    $bekannt = [];
    foreach ($wpdb->get_results("SELECT guid, dienst_bis FROM $t WHERE art = 'ruhestand'", ARRAY_A) as $r) $bekannt[(int) $r['guid'] . ':' . (int) $r['dienst_bis']] = 1;
    $neu = [];
    foreach (sw_lm_rows($db, "SELECT r.guid, r.name, r.race, r.class, r.level, r.team, r.played, r.seit, r.aktiv, r.zurueck,
            c.account, c.gender, UNIX_TIMESTAMP(c.creation_date) AS erschaffen, c.totalKills, c.money
        FROM {$n['char']}.sw_bot_ruhestand r
        JOIN {$n['char']}.characters c ON c.guid = r.guid
        JOIN {$n['auth']}.account a ON a.id = c.account AND UPPER(a.username) LIKE 'RNDBOT%'
        ORDER BY r.seit") as $r) {
        if (!isset($bekannt[(int) $r['guid'] . ':' . (int) $r['seit']])) $neu[(int) $r['guid']] = $r;
    }
    if ($neu) {
        $v = sw_eh_verdienste_sammeln($db, array_keys($neu));
        $gs = function_exists('sw_gs_stand') ? sw_gs_stand() : [];
        $welt = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
        $sb = [];
        if (function_exists('sw_sb_table')) {
            $ids = implode(',', array_keys($neu));
            foreach ($wpdb->get_results('SELECT guid, story, image_id FROM ' . sw_sb_table() . " WHERE guid IN ($ids)", ARRAY_A) as $s) $sb[(int) $s['guid']] = $s;
        }
        $neueIds = [];
        $tit = sw_eh_titel_von(array_keys($neu), $welt);
        foreach ($neu as $g => $r) {
            $ver = $v[$g] ?? [];
            $mit = array_values(array_filter($tit[$g] ?? [], fn($x) => (int) $x[2] <= (int) $r['seit'] + HOUR_IN_SECONDS));
            if ($mit) $ver['titel_n'] = count($mit);
            $ver['gold'] = intdiv((int) $r['money'], 10000);
            $ver['siege'] = (int) $r['totalKills'];
            $von = (int) $r['erschaffen'];
            if ($von <= 0 || $von > (int) $r['seit']) $von = (int) $r['seit'] - (int) $r['played'];
            $ok = $wpdb->insert($t, [
                'art' => 'ruhestand', 'guid' => $g, 'konto' => (int) $r['account'], 'name' => (string) $r['name'],
                'rasse' => (int) $r['race'], 'klasse' => (int) $r['class'], 'geschlecht' => (int) $r['gender'], 'stufe' => (int) $r['level'],
                'fraktion' => (int) $r['team'] ? 1 : 0, 'zeitalter' => (string) ($gs['zeitalter'] ?? 'Classic'),
                'kapitel' => mb_substr((string) ($gs['kapitel'] ?? ''), 0, 80), 'stand' => (string) ($gs['raw'] ?? ''), 'welt' => $welt,
                'dienst_von' => max(0, $von), 'dienst_bis' => (int) $r['seit'], 'spielzeit' => (int) $r['played'],
                'zurueck' => (int) $r['aktiv'] ? 0 : (int) $r['zurueck'], 'rang' => 1,
                'punkte' => sw_eh_punkte($ver, (int) $r['level'], (int) $r['played']),
                'verdienste' => wp_json_encode($ver, JSON_UNESCAPED_UNICODE), 'titel' => wp_json_encode($mit, JSON_UNESCAPED_UNICODE), 'gilde' => (string) ($ver['gilde'] ?? ''),
                'geschichte' => (string) ($sb[$g]['story'] ?? ''), 'bild_id' => (int) ($sb[$g]['image_id'] ?? 0),
                'abschied' => '', 'sichtbar' => 1, 'angelegt' => $now,
            ]);
            if ($ok) {
                $neueIds[] = (int) $wpdb->insert_id;
                $sum['neu']++;
            }
        }
        // Büsten: neue Tafeln ab dem 90. Perzentil aller Ruheständler (mind. 10 Tafeln, sonst noch keine Büste)
        $alle = array_map('intval', $wpdb->get_col("SELECT punkte FROM $t WHERE art = 'ruhestand' ORDER BY punkte"));
        if ($neueIds && count($alle) >= 10) {
            $schwelle = $alle[(int) floor(0.9 * (count($alle) - 1))];
            $sum['buesten'] = (int) $wpdb->query($wpdb->prepare("UPDATE $t SET rang = 2 WHERE rang = 1 AND punkte >= %d AND id IN ("
                . implode(',', $neueIds) . ')', max(1, $schwelle)));
        }
    }
    mysqli_close($db);

    // 3) Statuen: je abgeschlossenem Monat und Fraktion der Verdienteste
    $sum['statuen'] = sw_eh_statuen_vergeben();
    // 4) Abschiedsworte der Hüter und Gästebuch der Freunde (SW-351)
    [$sum['abschied'], $sum['freunde']] = sw_eh_ki_takt();
    if ($sum['neu'] || $sum['statuen'] || $sum['rueckkehr'] || $sum['titel'] || $sum['abschied'] || $sum['baumeister']) update_option('sw_eh_ver', (int) get_option('sw_eh_ver', 0) + 1, false);
    return $sum;
}

function sw_eh_statuen_vergeben(): int {
    global $wpdb;
    $t = sw_eh_t();
    $jetzt = sw_eh_ym(time());
    $n = 0;
    // Monate mit Tafeln, aber ohne Statue dieser Fraktion
    $rows = $wpdb->get_results("SELECT fraktion, id, dienst_bis, punkte, rang
        FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 ORDER BY punkte DESC, dienst_bis", ARRAY_A);
    $best = [];
    $hat = [];
    foreach ($rows as $r) {
        $ym = sw_eh_ym((int) $r['dienst_bis']);
        if ($ym >= $jetzt) continue;
        $k = $ym . ':' . (int) $r['fraktion'];
        if ((int) $r['rang'] === 3) $hat[$k] = 1;
        if (!isset($best[$k])) $best[$k] = (int) $r['id'];
    }
    foreach ($best as $k => $id) {
        if (isset($hat[$k])) continue;
        $n += (int) $wpdb->query($wpdb->prepare("UPDATE $t SET rang = 3 WHERE id = %d", $id));
    }
    return $n;
}

/** Verdienste je guid aus den Spiel- und Website-Daten (einmal beim Einfrieren). */
function sw_eh_verdienste_sammeln($db, array $guids): array {
    global $wpdb;
    $n = sw_lm_db_names();
    $in = implode(',', array_map('intval', $guids));
    $v = array_fill_keys(array_map('intval', $guids), []);
    $set = function (array $rows, string $key, string $col = 'n') use (&$v) {
        foreach ($rows as $r) if (isset($v[(int) $r['guid']])) $v[(int) $r['guid']][$key] = is_numeric($r[$col]) ? (int) $r[$col] : (string) $r[$col];
    };
    $set(sw_lm_rows($db, "SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_queststatus_rewarded WHERE guid IN ($in) GROUP BY guid"), 'quests');
    $set(sw_lm_rows($db, "SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_achievement WHERE guid IN ($in) GROUP BY guid"), 'erfolge');
    $set(sw_lm_rows($db, "SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_reputation WHERE guid IN ($in) AND standing >= 42000 GROUP BY guid"), 'ehrfuerchtig');
    $set(sw_lm_rows($db, "SELECT guid, counter AS n FROM {$n['char']}.character_achievement_progress WHERE guid IN ($in) AND criteria = 111"), 'tode');
    $set(sw_lm_rows($db, "SELECT gm.guid, g.name AS n FROM {$n['char']}.guild_member gm JOIN {$n['char']}.guild g ON g.guildid = gm.guildid WHERE gm.guid IN ($in)"), 'gilde');
    // Freunde unter den Bots und echte Abenteurer an der Seite (mod-pbc Bindungen: kind 2 = Freund, 3 = Rivale)
    foreach (sw_lm_rows($db, "SELECT IF(b.bot_a IN ($in), b.bot_a, b.bot_b) AS guid, b.kind,
            (UPPER(a.username) NOT LIKE 'RNDBOT%' AND UPPER(a.username) <> 'AHBOT' AND NOT (UPPER(a.username) REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}$')) AS echt
        FROM {$n['char']}.mod_pbc_bot_bonds b
        JOIN {$n['char']}.characters c ON c.guid = IF(b.bot_a IN ($in), b.bot_b, b.bot_a)
        JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE (b.bot_a IN ($in) OR b.bot_b IN ($in)) AND b.kind IN (1, 2)") as $r) {
        $g = (int) $r['guid'];
        if (!isset($v[$g])) continue;
        if ((int) $r['echt']) $v[$g]['abenteurer'] = ($v[$g]['abenteurer'] ?? 0) + 1;
        elseif ((int) $r['kind'] === 2) $v[$g]['freunde'] = ($v[$g]['freunde'] ?? 0) + 1;
    }
    // Bosse und seltene Gegner (Zeitstrahl-Ereignisse der Website)
    $zs = $wpdb->prefix . 'sw_zs_events';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zs)) === $zs) {
        foreach ($wpdb->get_results("SELECT kind, data FROM $zs WHERE kind IN ('boss', 'selten') AND CAST(JSON_UNQUOTE(JSON_EXTRACT(data, '$.guid')) AS UNSIGNED) IN ($in) ORDER BY ts", ARRAY_A) as $e) {
            $d = json_decode((string) $e['data'], true) ?: [];
            $g = (int) ($d['guid'] ?? 0);
            if (!isset($v[$g])) continue;
            $k = $e['kind'] === 'boss' ? 'bosse' : 'selten';
            $v[$g][$k . '_n'] = ($v[$g][$k . '_n'] ?? 0) + 1;
            $name = (string) ($d['creature'] ?? '');
            if ($name !== '' && count($v[$g][$k] ?? []) < 5 && !in_array($name, $v[$g][$k] ?? [], true)) $v[$g][$k][] = $name;
        }
    }
    // Belagerungen (Anwesenheit laut Wochenaufgaben)
    $ws = $wpdb->prefix . 'sw_wa_siege';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ws)) === $ws) {
        $staedte = [];
        foreach (sw_lm_rows($db, "SELECT started, city, name FROM {$n['char']}.sw_livemap_siege_history") as $s) {
            $staedte[(int) $s['started'] . ':' . (int) $s['city']] = defined('SW_EV_CITIES') ? (SW_EV_CITIES[(int) $s['city']] ?? (string) $s['name']) : (string) $s['name'];
        }
        foreach ($wpdb->get_results("SELECT guid, started, city FROM $ws WHERE guid IN ($in)", ARRAY_A) as $s) {
            $g = (int) $s['guid'];
            $v[$g]['belagerungen_n'] = ($v[$g]['belagerungen_n'] ?? 0) + 1;
            $stadt = $staedte[(int) $s['started'] . ':' . (int) $s['city']] ?? '';
            if ($stadt !== '' && !in_array($stadt, $v[$g]['belagerungen'] ?? [], true)) $v[$g]['belagerungen'][] = $stadt;
        }
    }
    return $v;
}

// ---------------------------------------------------------------- Ehrentitel und Helden (SW-349)
/** Titel je guid einer Welt: guid => [[titel, zusatz, seit], …], älteste zuerst. */
function sw_eh_titel_von(array $guids, int $welt): array {
    global $wpdb;
    $guids = array_filter(array_map('intval', $guids));
    if (!$guids) return [];
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT guid, titel, zusatz, seit FROM ' . sw_eh_t('titel') . ' WHERE welt = %d AND guid IN (' . implode(',', $guids) . ') ORDER BY seit, id', $welt), ARRAY_A) as $r) {
        $out[(int) $r['guid']][] = [(string) $r['titel'], (string) $r['zusatz'], (int) $r['seit']];
    }
    return $out;
}

/** Titel aus den Spieldaten dieser Welt vergeben (nie aberkannt) und die Banner auffrischen. Gibt [neue Titel, Helden] zurück. */
function sw_eh_titel_vergeben($db): array {
    global $wpdb;
    $n = sw_lm_db_names();
    $welt = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
    $tt = sw_eh_t('titel');
    $bot = "UPPER(a.username) LIKE 'RNDBOT%'";
    $neu = [];   // [guid, schluessel, titel, zusatz, seit]
    $klasse = fn(int $k) => SW_P_CLASS[$k][0] ?? 'Held';

    // Wegbereiter: der erste Bot jeder Klasse auf Stufe 10 … 80 (Erfolge 6–13) in dieser Welt. Nur erspielt: Bots, die mit höherer
    // Stufe erschaffen oder von Playerbots neu eingestuft werden, bekommen mehrere Stufenerfolge in derselben Sekunde. Darum zählt ein
    // Erfolg erst eine Stunde nach der Erschaffung, nur wenn er einzeln kam (kein anderer Stufenerfolg binnen 10 Minuten) und nur bis
    // zur Höchststufe des laufenden Zeitalters (ältere Erfolge stammen aus der Zeit vor einem Neubeginn).
    $erspielt = "ca.date >= GREATEST($welt, UNIX_TIMESTAMP(c.creation_date) + 3600) AND NOT EXISTS (SELECT 1 FROM {$n['char']}.character_achievement p
        WHERE p.guid = ca.guid AND p.achievement BETWEEN 6 AND 13 AND p.achievement <> ca.achievement AND ABS(CAST(p.date AS SIGNED) - CAST(ca.date AS SIGNED)) < 600)";
    $kappe = function_exists('sw_gs_stand') ? (int) (sw_gs_stand()['stufe'] ?? 80) : 80;
    foreach (range(6, 13) as $aid) {
        $lvl = ($aid - 5) * 10;
        if ($lvl > $kappe) break;
        $erst = [];
        foreach (sw_lm_rows($db, "SELECT c.class, MIN(ca.date) AS d FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement = $aid AND $erspielt AND $bot GROUP BY c.class") as $r) $erst[(int) $r['class']] = (int) $r['d'];
        foreach ($erst as $k => $d) {
            $r = sw_lm_rows($db, "SELECT MIN(ca.guid) AS guid FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement = $aid AND ca.date = $d AND c.class = $k AND $erspielt AND $bot");
            if ($g = (int) ($r[0]['guid'] ?? 0)) $neu[] = [$g, "wegbereiter:$lvl", 'Wegbereiter', 'erster ' . $klasse($k) . ' auf Stufe ' . $lvl, $d];
        }
    }

    // Wegbereiter unter den Abenteurern (SW-350): dasselbe für echte Spieler (ohne Test- und Spielleiter-Konten)
    $echtWer = sw_eh_echt_sql($n['auth']);
    foreach (range(6, 13) as $aid) {
        $lvl = ($aid - 5) * 10;
        if ($lvl > $kappe) break;
        foreach (sw_lm_rows($db, "SELECT c.class, MIN(ca.date) AS d FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement = $aid AND $erspielt AND $echtWer GROUP BY c.class") as $e) {
            $k = (int) $e['class'];
            $d = (int) $e['d'];
            $r = sw_lm_rows($db, "SELECT MIN(ca.guid) AS guid FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement = $aid AND ca.date = $d AND c.class = $k AND $erspielt AND $echtWer");
            if ($g = (int) ($r[0]['guid'] ?? 0)) $neu[] = [$g, "abenteurer:$lvl", 'Wegbereiter', 'erster Abenteurer als ' . $klasse($k) . ' auf Stufe ' . $lvl, $d];
        }
    }

    // Bezwinger: Bosse und erstmals bezwungene seltene Gegner (Zeitstrahl-Ereignisse dieser Welt)
    $zs = $wpdb->prefix . 'sw_zs_events';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zs)) === $zs) {
        foreach ($wpdb->get_results($wpdb->prepare("SELECT kind, ts, data FROM $zs WHERE kind IN ('boss', 'selten') AND ts >= %d ORDER BY ts", $welt), ARRAY_A) as $e) {
            $d = json_decode((string) $e['data'], true) ?: [];
            $g = (int) ($d['guid'] ?? 0);
            $wer = trim((string) ($d['creature'] ?? ''));
            if (!$g || $wer === '') continue;
            $neu[] = [$g, 'bezwinger:' . (int) ($d['entry'] ?? crc32($wer)), mb_substr('Bezwinger von ' . $wer, 0, 80),
                $e['kind'] === 'boss' ? 'bezwang ' . $wer . ' im Kampf' : 'bezwang als Erster den seltenen Gegner ' . $wer, (int) $e['ts']];
        }
    }

    // Verteidiger: Stichproben während der Belagerungen (sw_eh_belagerung_takt)
    foreach ($wpdb->get_results($wpdb->prepare('SELECT guid, city, MIN(started) AS s FROM ' . sw_eh_t('belagerung') . ' WHERE started >= %d GROUP BY guid, city', $welt), ARRAY_A) as $r) {
        $stadt = SW_EV_CITIES[(int) $r['city']] ?? 'der Hauptstadt';
        $neu[] = [(int) $r['guid'], 'verteidiger:' . (int) $r['city'], 'Verteidiger von ' . $stadt, 'stand in ' . $stadt . ', als die Stadt belagert wurde', (int) $r['s']];
    }

    // Gefährte der Abenteurer: Freundschaft oder Weggefährtenschaft mit einem echten Spieler
    $echt = "(UPPER(x.username) NOT LIKE 'RNDBOT%' AND UPPER(x.username) <> 'AHBOT' AND NOT (UPPER(x.username) REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}$'))";
    foreach (sw_lm_rows($db, "SELECT bg AS guid, COUNT(DISTINCT eg) AS n, MIN(fc) AS s FROM (
            SELECT IF(a1.username LIKE 'RNDBOT%', b.bot_a, b.bot_b) AS bg, IF(a1.username LIKE 'RNDBOT%', b.bot_b, b.bot_a) AS eg, b.first_contact AS fc,
                   IF(a1.username LIKE 'RNDBOT%', a2.username, a1.username) AS eu
            FROM {$n['char']}.mod_pbc_bot_bonds b
            JOIN {$n['char']}.characters c1 ON c1.guid = b.bot_a JOIN {$n['auth']}.account a1 ON a1.id = c1.account
            JOIN {$n['char']}.characters c2 ON c2.guid = b.bot_b JOIN {$n['auth']}.account a2 ON a2.id = c2.account
            WHERE b.kind IN (1, 2) AND b.first_contact >= $welt AND (UPPER(a1.username) LIKE 'RNDBOT%') <> (UPPER(a2.username) LIKE 'RNDBOT%')
        ) y JOIN {$n['auth']}.account x ON x.username = y.eu WHERE $echt GROUP BY bg") as $r) {
        $k = (int) $r['n'];
        $neu[] = [(int) $r['guid'], 'gefaehrte', 'Gefährte der Abenteurer', $k === 1 ? 'Weggefährte eines echten Abenteurers' : 'Weggefährte von ' . $k . ' echten Abenteurern', (int) $r['s']];
    }

    // Handelsfürst: die größten Händler je Auktionshaus (Umsatz aus Käufen, Verkäufen und Diensten dieser Welt)
    $haeuser = [2 => 'der Allianz', 6 => 'der Horde', 7 => 'von Beutebucht'];
    $proHaus = [];
    foreach (sw_lm_rows($db, "SELECT h.haus, h.guid, SUM(h.preis) AS umsatz, MAX(h.zeit) AS z FROM {$n['char']}.sw_boerse_handel h
            JOIN {$n['char']}.characters c ON c.guid = h.guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE h.zeit >= $welt AND h.art IN ('kauf', 'verkauf', 'werkverkauf', 'dienst', 'entzaubern') AND $bot
            GROUP BY h.haus, h.guid HAVING umsatz >= " . (SW_EH_HANDEL['gold'] * 10000) . ' ORDER BY umsatz DESC') as $r) {
        $h = (int) $r['haus'];
        if (($proHaus[$h] = ($proHaus[$h] ?? 0) + 1) > SW_EH_HANDEL['plaetze']) continue;
        $neu[] = [(int) $r['guid'], 'handel:' . $h, 'Handelsfürst', 'unter den größten Händlern im Auktionshaus ' . ($haeuser[$h] ?? '') . ', ' . sw_eh_zahl(intdiv((int) $r['umsatz'], 10000)) . ' Gold Umsatz', (int) $r['z']];
    }

    // Unverwüstlich: Stufen seit dem letzten Tod in dieser Welt (Gedenkstätte). Nur mit bekanntem letzten Tod – wer nie starb, hat keinen
    // sicheren Ausgangspunkt (Bots werden mit beliebiger Stufe erschaffen, Stufen können zurückgesetzt werden).
    $gd = $wpdb->prefix . 'sw_gd_tode';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $gd)) === $gd) {
        $tod = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT guid, SUBSTRING_INDEX(GROUP_CONCAT(stufe ORDER BY ts DESC, id DESC), ',', 1) AS s FROM $gd WHERE ts >= %d GROUP BY guid", $welt), ARRAY_A) as $r) {
            $tod[(int) $r['guid']] = (int) $r['s'];
        }
        $min = 1 + SW_EH_UNVERWUESTLICH;
        foreach (sw_lm_rows($db, "SELECT c.guid, c.level FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE $bot AND c.level >= $min") as $r) {
            $g = (int) $r['guid'];
            if (!isset($tod[$g])) continue;
            $ohne = (int) $r['level'] - $tod[$g];
            if ($ohne >= SW_EH_UNVERWUESTLICH) $neu[] = [$g, 'unverwuestlich', 'Unverwüstlich', ($ohne >= 20 ? 'über ' . (intdiv($ohne, 10) * 10) : $ohne) . ' Stufen ohne einen einzigen Tod', time()];
        }
    }

    $anz = 0;
    foreach ($neu as [$g, $k, $titel, $zusatz, $seit]) {
        $anz += (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $tt (welt, guid, schluessel, titel, zusatz, seit) VALUES (%d, %d, %s, %s, %s, %d)",
            $welt, $g, $k, $titel, mb_substr($zusatz, 0, 160), $seit));
    }
    return [$anz, sw_eh_helden_auffrischen($db, $welt)];
}

/** Banner der Helden: Name, Klasse, Stufe, Gilde und Ruhestand aus den Spieldaten. */
function sw_eh_helden_auffrischen($db, int $welt): int {
    global $wpdb;
    $n = sw_lm_db_names();
    $th = sw_eh_t('held');
    $titel = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT guid, COUNT(*) AS n, MAX(seit) AS z FROM ' . sw_eh_t('titel') . ' WHERE welt = %d GROUP BY guid', $welt), ARRAY_A) as $r) $titel[(int) $r['guid']] = $r;
    if (!$titel) return 0;
    $in = implode(',', array_keys($titel));
    $ruhe = [];
    $hatRuhe = sw_lm_rows($db, 'SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = ' . str_replace('`', "'", $n['char']) . " AND table_name = 'sw_bot_ruhestand'");
    if ((int) ($hatRuhe[0]['n'] ?? 0)) foreach (sw_lm_rows($db, "SELECT guid FROM {$n['char']}.sw_bot_ruhestand WHERE aktiv = 1 AND guid IN ($in)") as $r) $ruhe[(int) $r['guid']] = 1;
    $bild = [];
    if (function_exists('sw_sb_table')) foreach ($wpdb->get_results('SELECT guid, image_id FROM ' . sw_sb_table() . " WHERE guid IN ($in) AND image_id > 0", ARRAY_A) as $r) $bild[(int) $r['guid']] = (int) $r['image_id'];
    $ally = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $jetzt = time();
    $k = 0;
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, g.name AS gilde FROM {$n['char']}.characters c
            LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid WHERE c.guid IN ($in)") as $r) {
        $g = (int) $r['guid'];
        $wpdb->replace($th, ['welt' => $welt, 'guid' => $g, 'name' => (string) $r['name'], 'rasse' => (int) $r['race'], 'klasse' => (int) $r['class'],
            'geschlecht' => (int) $r['gender'], 'stufe' => (int) $r['level'], 'fraktion' => in_array((int) $r['race'], $ally, true) ? 0 : 1,
            'gilde' => (string) ($r['gilde'] ?? ''), 'titel_n' => (int) $titel[$g]['n'], 'zuletzt' => (int) $titel[$g]['z'],
            'ruhestand' => isset($ruhe[$g]) ? 1 : 0, 'bild_id' => $bild[$g] ?? 0, 'aktualisiert' => $jetzt]);
        $k++;
    }
    return $k;
}

// Verteidiger: alle 5 Minuten nachsehen, welche Bots während einer Belagerung in ihrer eigenen Hauptstadt stehen
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_eh_belagerung')) wp_schedule_event(time() + 90, 'sw_5min', 'sw_eh_belagerung');
});
add_action('sw_eh_belagerung', 'sw_eh_belagerung_takt');

function sw_eh_belagerung_takt(): int {
    if (!function_exists('sw_lm_connect') || !defined('SW_WA_CITY_ZONES')) return 0;
    $db = sw_lm_connect();
    if (!$db) return 0;
    sw_eh_install();
    global $wpdb;
    $n = sw_lm_db_names();
    $t = sw_eh_t('belagerung');
    $allyRaces = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $allyCities = defined('SW_EV_ALLIANCE') ? SW_EV_ALLIANCE : [0, 1, 2, 3];
    $k = 0;
    $now = time();
    foreach (sw_lm_rows($db, "SELECT city, started FROM {$n['char']}.sw_livemap_events WHERE type = 'siege' AND active = 1 AND cinematic = 0 AND upd >= UNIX_TIMESTAMP() - 15") as $s) {
        $zone = SW_WA_CITY_ZONES[(int) $s['city']] ?? 0;
        if (!$zone) continue;
        $rassen = implode(',', in_array((int) $s['city'], $allyCities, true) ? $allyRaces : array_diff([2, 5, 6, 8, 10], $allyRaces));
        foreach (sw_lm_rows($db, "SELECT guid FROM {$n['char']}.sw_livemap WHERE zone = $zone AND race IN ($rassen) AND upd >= UNIX_TIMESTAMP() - 30") as $p) {
            $k += (int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (started, city, guid, erst) VALUES (%d, %d, %d, %d)", (int) $s['started'], (int) $s['city'], (int) $p['guid'], $now));
        }
    }
    mysqli_close($db);
    return $k;
}

// ---------------------------------------------------------------- Verdienste in Worten
function sw_eh_zahl(int $n): string {
    return number_format_i18n($n);
}

/** Liste [gewicht, text] aller Verdienste einer Tafel, wichtigste zuerst. */
function sw_eh_verdienste_text(array $r, bool $mitTitel = true): array {
    $v = json_decode((string) $r['verdienste'], true) ?: [];
    $g = sw_eh_gewichte();
    $out = [];
    $add = function (float $w, string $txt) use (&$out) { if ($w > 0) $out[] = [$w, $txt]; };
    $std = intdiv((int) $r['spielzeit'], 3600);
    $tage = max(1, (int) round(((int) $r['dienst_bis'] - (int) $r['dienst_von']) / DAY_IN_SECONDS));
    $add($g['stunden'] * $std + 1, sprintf('%s Tage im Dienst, %s Stunden unterwegs', sw_eh_zahl($tage), sw_eh_zahl($std)));
    if ($mitTitel) foreach (array_slice(sw_eh_tafel_titel($r), 0, 3) as [$ti]) $add($g['titel'] + 30, 'Trug den Ehrentitel „' . $ti . '“');
    if (!empty($v['bosse_n'])) {
        $b = (array) ($v['bosse'] ?? []);
        $rest = (int) $v['bosse_n'] - min(1, count($b));
        $add($g['bosse'] * (int) $v['bosse_n'], $b ? 'Bezwang ' . $b[0] . ($rest > 0 ? ' und ' . sw_eh_zahl($rest) . ($rest === 1 ? ' weiteren Boss' : ' weitere Bosse') : '')
            : 'Bezwang ' . sw_eh_zahl((int) $v['bosse_n']) . ' Bosse');
    }
    if (!empty($v['selten_n'])) {
        $s = (array) ($v['selten'] ?? []);
        $add($g['selten'] * (int) $v['selten_n'], 'Erlegte ' . ((int) $v['selten_n'] === 1 ? 'einen seltenen Gegner' : sw_eh_zahl((int) $v['selten_n']) . ' seltene Gegner')
            . ($s ? ($v['selten_n'] > 1 ? ', darunter ' : ': ') . $s[0] : ''));
    }
    if (!empty($v['belagerungen_n'])) {
        $st = (array) ($v['belagerungen'] ?? []);
        $add($g['belagerungen'] * (int) $v['belagerungen_n'], 'Stand bei ' . ((int) $v['belagerungen_n'] === 1 ? 'einer Belagerung' : sw_eh_zahl((int) $v['belagerungen_n']) . ' Belagerungen')
            . ($st ? ' (' . implode(', ', array_slice($st, 0, 3)) . ')' : ''));
    }
    if (!empty($v['abenteurer'])) {
        $add($g['abenteurer'] * (int) $v['abenteurer'], (int) $v['abenteurer'] === 1 ? 'War einem echten Abenteurer ein treuer Gefährte'
            : 'War ' . sw_eh_zahl((int) $v['abenteurer']) . ' echten Abenteurern ein treuer Gefährte');
    }
    if (!empty($v['quests'])) $add($g['quests'] * (int) $v['quests'], 'Erledigte ' . sw_eh_zahl((int) $v['quests']) . ' Aufträge');
    if (!empty($v['erfolge'])) $add($g['erfolge'] * (int) $v['erfolge'], 'Errang ' . sw_eh_zahl((int) $v['erfolge']) . ((int) $v['erfolge'] === 1 ? ' Erfolg' : ' Erfolge'));
    if (!empty($v['ehrfuerchtig'])) $add($g['ehrfuerchtig'] * (int) $v['ehrfuerchtig'], 'Ehrfürchtig bei ' . ((int) $v['ehrfuerchtig'] === 1 ? 'einer Fraktion' : sw_eh_zahl((int) $v['ehrfuerchtig']) . ' Fraktionen'));
    if (!empty($v['freunde'])) $add($g['freunde'] * (int) $v['freunde'], ((int) $v['freunde'] === 1 ? 'Ein guter Freund' : sw_eh_zahl((int) $v['freunde']) . ' gute Freunde') . ' unter den Bots');
    if (!empty($v['siege'])) $add($g['siege'] * (int) $v['siege'], sw_eh_zahl((int) $v['siege']) . ' ehrenhafte Siege');
    if (!empty($v['gilde'])) $add(0.5, 'Mitglied der Gilde ' . $v['gilde']);
    if (!empty($v['tode'])) $add(0.4, 'Stand ' . sw_eh_zahl((int) $v['tode']) . '-mal wieder auf');
    if (!empty($v['gold'])) $add(0.3, 'Hinterließ ' . sw_eh_zahl((int) $v['gold']) . ' Gold');
    usort($out, fn($a, $b) => $b[0] <=> $a[0]);
    return array_column($out, 1);
}

/** Mitgenommene Ehrentitel einer Tafel: [[titel, zusatz, seit], …] */
function sw_eh_tafel_titel(array $r): array {
    return array_values(array_filter((array) (json_decode((string) ($r['titel'] ?? ''), true) ?: []), 'is_array'));
}

/** Feste Inschrift (kurz, für Sockel und Kopf); die Abschiedsworte des Hüters stehen eigens auf der Detailseite. */
function sw_eh_inschrift(array $r): string {
    return SW_EH_INSCHRIFTEN[crc32('eh' . $r['id']) % count(SW_EH_INSCHRIFTEN)];
}

function sw_eh_bild(array $r, string $size = 'medium'): string {
    $id = (int) $r['bild_id'];
    $url = $id ? (string) wp_get_attachment_image_url($id, $size) : '';
    if ($url !== '') return $url;
    $stem = SW_EH_VOLK_ICON[(int) $r['rasse']] ?? 'human';
    return home_url('/zam/images/wow/icons/large/achievement_character_' . $stem . '_' . ((int) $r['geschlecht'] === 1 ? 'female' : 'male') . '.jpg');
}

function sw_eh_url(array $q = []): string {
    $q = array_filter($q, fn($x) => $x !== '' && $x !== null && $x !== 0);
    if (function_exists('sw_rh_links') && sw_rh_links('ehrenhalle')) return sw_rh_pfad('ehrenhalle', $q); // Reiter der Ruhmeshalle (SW-661)
    return '/ehrenhalle/' . ($q ? '?' . http_build_query($q) : '');
}

function sw_eh_datum(int $ts): string {
    return $ts ? wp_date('j. ', $ts) . SW_EH_MONATE[(int) wp_date('n', $ts)] . wp_date(' Y', $ts) : '';
}

function sw_eh_meta(array $r): string {
    return 'Stufe ' . (int) $r['stufe'] . ' ' . (SW_P_RACE[(int) $r['rasse']] ?? '') . ' ' . (SW_P_CLASS[(int) $r['klasse']][0] ?? '');
}

// ---------------------------------------------------------------- Flügel der Abenteurer (SW-350)
/** Echte Spieler wie in der Bestenliste: kein Bot, AH-Bot, Test- oder Spielleiter-Konto, nicht gesperrt (Alias a = account). */
function sw_eh_echt_sql(string $auth): string {
    if (function_exists('sw_bl_spieler')) return sw_bl_spieler($auth);
    $u = 'UPPER(a.username)';
    return "($u NOT LIKE 'RNDBOT%' AND $u <> 'AHBOT' AND $u NOT LIKE 'SPUK%' AND $u NOT LIKE 'SWPRUEF%' AND NOT ($u REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}\$')"
        . " AND a.locked = 0 AND NOT EXISTS (SELECT 1 FROM $auth.account_access aa WHERE aa.id = a.id AND aa.gmlevel > 0))";
}

/**
 * Baumeister: live gegangene Karten des Arbeitsbretts aus Spielermeldungen (sw_meldung.konto) oder GM-Tickets (Charakter → Konto).
 * Eingefroren (INSERT IGNORE): bleibt, auch wenn Meldung oder Ticket mit der Stunde null verschwinden. Gibt die Zahl neuer Einträge.
 */
function sw_eh_baumeister_auffrischen($db): int {
    if (!function_exists('sw_ag_t')) return 0;
    global $wpdb;
    $ag = sw_ag_t();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ag)) !== $ag) return 0;
    $tb = sw_eh_t('baumeister');
    $karten = $wpdb->get_results("SELECT id, titel, art, meldung, ticket, erledigt, geaendert FROM $ag
        WHERE status IN ('live', 'erledigt') AND (meldung > 0 OR ticket > 0) AND id NOT IN (SELECT aufgabe FROM $tb WHERE name <> '')", ARRAY_A);
    if (!$karten) return 0;
    $n = sw_lm_db_names();
    $hat = fn(string $t) => (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = " . str_replace('`', "'", $n['char'])
        . " AND table_name = '$t'")[0]['n'] ?? 0);
    $konto = [];
    $mel = array_filter(array_map(fn($k) => (int) $k['meldung'], $karten));
    if ($mel && $hat('sw_meldung')) foreach (sw_lm_rows($db, "SELECT id, konto FROM {$n['char']}.sw_meldung WHERE id IN (" . implode(',', $mel) . ')') as $r) $konto['m' . $r['id']] = (int) $r['konto'];
    $tik = array_filter(array_map(fn($k) => (int) $k['ticket'], $karten));
    if ($tik && $hat('gm_ticket')) foreach (sw_lm_rows($db, "SELECT t.id, c.account FROM {$n['char']}.gm_ticket t JOIN {$n['char']}.characters c ON c.guid = t.playerGuid
            WHERE t.id IN (" . implode(',', $tik) . ')') as $r) $konto['t' . $r['id']] = (int) $r['account'];
    $ids = array_unique(array_filter($konto));
    if (!$ids) return 0;
    // Menschen: kein Bot, AH-Bot oder Testkonto – Spielleiter zählen hier mit (User 3.12.). Name = meistgespielter Charakter.
    $u = 'UPPER(a.username)';
    $wer = [];
    foreach (sw_lm_rows($db, "SELECT a.id, a.username, c.name, c.class FROM {$n['auth']}.account a
            LEFT JOIN {$n['char']}.characters c ON c.account = a.id AND c.deleteDate IS NULL
            WHERE a.id IN (" . implode(',', $ids) . ") AND $u NOT LIKE 'RNDBOT%' AND $u <> 'AHBOT' AND $u NOT LIKE 'SPUK%' AND $u NOT LIKE 'SWPRUEF%'
              AND NOT ($u REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}\$')
            ORDER BY a.id, c.totaltime DESC") as $r) {
        if (!isset($wer[(int) $r['id']])) $wer[(int) $r['id']] = $r;
    }
    $neu = 0;
    foreach ($karten as $k) {
        $ko = (int) ($konto['m' . (int) $k['meldung']] ?? $konto['t' . (int) $k['ticket']] ?? 0);
        if (!$ko || !isset($wer[$ko])) continue;
        $w = $wer[$ko];
        $user = get_user_by('login', strtolower((string) $w['username'])) ?: get_user_by('login', (string) $w['username']);
        $live = (int) $wpdb->get_var($wpdb->prepare('SELECT MIN(zeit) FROM ' . sw_ag_t('log') . " WHERE aufgabe = %d AND feld = 'status' AND text LIKE %s", (int) $k['id'], '%→ Live%'));
        if (!$live) $live = (int) ($k['erledigt'] ?: $k['geaendert']);
        // neu oder (vor Version 5 eingefroren) ohne Name: Name nachtragen, Titel und Datum bleiben wie eingefroren
        $neu += (int) $wpdb->query($wpdb->prepare("INSERT INTO $tb (aufgabe, konto, user_id, name, klasse, art, titel, live) VALUES (%d, %d, %d, %s, %d, %s, %s, %d)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), name = VALUES(name), klasse = VALUES(klasse)",
            (int) $k['id'], $ko, $user ? (int) $user->ID : 0, mb_substr((string) ($w['name'] ?? '') ?: ucfirst(strtolower((string) $w['username'])), 0, 24), (int) ($w['class'] ?? 0),
            (string) $k['art'], mb_substr((string) $k['titel'], 0, 200), $live)) > 0 ? 1 : 0;
    }
    return $neu;
}

/**
 * SW-598: Baumeister zählt auch, wer Neuerungen erprobt (Epic SW-592, docs/schalter.md). Eine Neuerung gilt als erprobt von jedem Konto,
 * das Baumeister wurde, bevor ihr Schalter auf „an“ ging, wenn der Schalter vorher auf „beta“ stand (Verlauf). Eingefroren (INSERT IGNORE):
 * bleibt, wenn der Schalter später aufgeräumt wird oder der Spieler den Kreis verlässt. Gibt die Zahl neuer Einträge.
 */
function sw_eh_erprobt_auffrischen($db): int {
    global $wpdb;
    $n = sw_lm_db_names();
    $da = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = " . str_replace('`', "'", $n['auth'])
        . " AND table_name IN ('sw_schalter', 'sw_baumeister', 'sw_schalter_verlauf')");
    if ((int) ($da[0]['n'] ?? 0) < 3) return 0;
    $neu = 0;
    foreach (sw_lm_rows($db, "SELECT b.konto, s.name, s.beschreibung, UNIX_TIMESTAMP(s.an_seit) AS an
            FROM {$n['auth']}.sw_baumeister b JOIN {$n['auth']}.sw_schalter s ON s.an_seit IS NOT NULL AND b.seit < s.an_seit
            WHERE EXISTS (SELECT 1 FROM {$n['auth']}.sw_schalter_verlauf v WHERE v.name = s.name AND v.neu = 'beta' AND v.zeit < s.an_seit)") as $r) {
        $neu += (int) $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . sw_eh_t('erprobt') . ' (konto, schalter, beschreibung, an) VALUES (%d, %s, %s, %d)',
            (int) $r['konto'], (string) $r['name'], mb_substr((string) $r['beschreibung'], 0, 255), (int) $r['an']));
    }
    return $neu;
}

/** Abenteurer aus den Spieldaten auffrischen (je Konto ab 1 Stunde Spielzeit in dieser Welt). Frühere Zeitalter und Titel bleiben. */
function sw_eh_abenteurer_auffrischen($db): int {
    global $wpdb;
    $n = sw_lm_db_names();
    $ta = sw_eh_t('abenteurer');
    $welt = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
    $era = (string) ((function_exists('sw_gs_stand') ? sw_gs_stand()['zeitalter'] ?? '' : '') ?: 'Classic');
    $konten = [];
    foreach (sw_lm_rows($db, "SELECT a.id AS konto, a.username, c.guid, c.name, c.race, c.class, c.gender, c.level, c.totaltime
            FROM {$n['auth']}.account a JOIN {$n['char']}.characters c ON c.account = a.id AND c.deleteDate IS NULL
            WHERE " . sw_eh_echt_sql($n['auth']) . ' ORDER BY a.id, c.totaltime DESC, c.level DESC') as $r) {
        $k = (int) $r['konto'];
        if (!isset($konten[$k])) $konten[$k] = ['main' => $r, 'guids' => [], 'zeit' => 0, 'login' => strtolower((string) $r['username'])];
        $konten[$k]['guids'][] = (int) $r['guid'];
        $konten[$k]['zeit'] += (int) $r['totaltime'];
    }
    $konten = array_filter($konten, fn($k) => $k['zeit'] >= HOUR_IN_SECONDS);
    if (!$konten) return 0;
    $uids = [];
    foreach (get_users(['login__in' => array_column($konten, 'login'), 'fields' => ['ID', 'user_login']]) as $u) $uids[strtolower($u->user_login)] = (int) $u->ID;
    $tit = sw_eh_titel_von(array_merge(...array_column($konten, 'guids')), $welt);
    $abz = [];
    if (function_exists('sw_abz_table') && $uids) {
        $kat = function_exists('sw_abz_katalog') ? sw_abz_katalog() : [];
        foreach ($wpdb->get_results('SELECT user_id, abzeichen, seit FROM ' . sw_abz_table() . ' WHERE stufe >= 3 AND user_id IN (' . implode(',', $uids) . ') ORDER BY seit', ARRAY_A) as $r) {
            if (isset($kat[$r['abzeichen']])) $abz[(int) $r['user_id']][] = [(string) $kat[$r['abzeichen']]['name'], (int) $r['seit']];
        }
    }
    $bau = [];
    foreach ($wpdb->get_results('SELECT konto, COUNT(*) AS n FROM ' . sw_eh_t('baumeister') . ' GROUP BY konto', ARRAY_A) as $r) $bau[(int) $r['konto']] = (int) $r['n'];
    $erp = [];
    foreach ($wpdb->get_results('SELECT konto, COUNT(*) AS n FROM ' . sw_eh_t('erprobt') . ' GROUP BY konto', ARRAY_A) ?: [] as $r) $erp[(int) $r['konto']] = (int) $r['n'];
    $alt = [];
    foreach ($wpdb->get_results("SELECT konto, zeitalter, titel FROM $ta", ARRAY_A) as $r) $alt[(int) $r['konto']] = $r;
    $ally = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $anz = 0;
    $now = time();
    foreach ($konten as $k => $a) {
        $m = $a['main'];
        $zeitalter = (array) (json_decode((string) ($alt[$k]['zeitalter'] ?? ''), true) ?: []);
        if (!in_array($era, $zeitalter, true)) $zeitalter[] = $era;
        // Titel: frühere Welten bleiben, dazu die dieser Welt (gleicher Titel + Zusatz nur einmal)
        $titel = [];
        foreach (array_merge((array) (json_decode((string) ($alt[$k]['titel'] ?? ''), true) ?: []), ...array_map(fn($g) => $tit[$g] ?? [], $a['guids'])) as $t) {
            if (is_array($t) && count($t) >= 3) $titel[$t[0] . '|' . $t[1]] = [(string) $t[0], (string) $t[1], (int) $t[2]];
        }
        usort($titel, fn($x, $y) => $x[2] <=> $y[2]);
        $uid = $uids[$a['login']] ?? 0;
        $ab = $abz[$uid] ?? [];
        $b = $bau[$k] ?? 0;
        $e = $erp[$k] ?? 0;
        $punkte = 20 * $b + 10 * $e + 5 * count($titel) + 5 * count($ab) + 3 * count($zeitalter) + min(10, intdiv($a['zeit'], 36000));
        $anz += (int) $wpdb->replace($ta, [
            'konto' => $k, 'user_id' => $uid, 'name' => (string) $m['name'], 'rasse' => (int) $m['race'], 'klasse' => (int) $m['class'],
            'geschlecht' => (int) $m['gender'], 'stufe' => (int) $m['level'], 'fraktion' => in_array((int) $m['race'], $ally, true) ? 0 : 1,
            'chars' => count($a['guids']), 'spielzeit' => $a['zeit'], 'welt' => $welt,
            'seit' => (int) ($wpdb->get_var($wpdb->prepare("SELECT seit FROM $ta WHERE konto = %d", $k)) ?: $now),
            'zeitalter' => wp_json_encode(array_values($zeitalter), JSON_UNESCAPED_UNICODE), 'titel' => wp_json_encode(array_values($titel), JSON_UNESCAPED_UNICODE),
            'abzeichen' => wp_json_encode($ab, JSON_UNESCAPED_UNICODE), 'baumeister' => $b, 'erprobt' => $e, 'punkte' => $punkte, 'aktualisiert' => $now,
        ]) ? 1 : 0;
    }
    return $anz;
}

/** Name eines Abenteurers für diesen Besucher: angemeldete sehen ihn, Gäste nur mit dem Häkchen des Spielers. */
function sw_eh_ab_name(array $r): string {
    if (is_user_logged_in() || ((int) $r['user_id'] && get_user_meta((int) $r['user_id'], 'sw_eh_namentlich', true))) return (string) $r['name'];
    return '';
}

function sw_eh_namentlich_setzen(int $uid, bool $an): void {
    $alt = (bool) get_user_meta($uid, 'sw_eh_namentlich', true);
    if ($alt === $an) return;
    $an ? update_user_meta($uid, 'sw_eh_namentlich', 1) : delete_user_meta($uid, 'sw_eh_namentlich');
    update_option('sw_eh_ver', (int) get_option('sw_eh_ver', 0) + 1, false);   // Gästeansicht neu
}

// Häkchen unter „Mein Konto“ (wp-admin/profile.php)
add_action('show_user_profile', function (WP_User $u) {
    if (!sw_sw_on('ehrenhalle')) return;
    echo '<h2>Ehrenhalle</h2><table class="form-table" role="presentation"><tr><th scope="row">Name zeigen</th><td><label><input type="checkbox" name="sw_eh_namentlich" value="1"'
        . checked((bool) get_user_meta($u->ID, 'sw_eh_namentlich', true), true, false) . '> In der Ehrenhalle auch für Gäste mit Namen erscheinen</label>'
        . '<p class="description">Ohne Häkchen sehen nur angemeldete Besucher deinen Namen, Gäste lesen „Ein Abenteurer“.</p>'
        . '<input type="hidden" name="sw_eh_profil" value="1"></td></tr></table>';
});
add_action('personal_options_update', function (int $uid) {
    if (empty($_POST['sw_eh_profil']) || !current_user_can('edit_user', $uid)) return;
    sw_eh_namentlich_setzen($uid, !empty($_POST['sw_eh_namentlich']));
});

// Häkchen im Flügel selbst
add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_POST['sw_eh_namentlich_do'])) return;
    $uid = get_current_user_id();
    $ok = $uid && wp_verify_nonce((string) wp_unslash($_POST['_sw_eh'] ?? ''), 'sw_eh_namentlich');
    if ($ok) sw_eh_namentlich_setzen($uid, !empty($_POST['namentlich']));
    wp_safe_redirect(home_url(sw_eh_url(['fluegel' => 'abenteurer', 'gast' => $ok ? 'name' : 'e_nonce'])) . '#mein', 303);
    exit;
});

/** Kasten „Dein Platz in der Halle“ für angemeldete Besucher (nicht im Zwischenspeicher). */
function sw_eh_mein_kasten(): string {
    $uid = get_current_user_id();
    if (!$uid) return '';
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t('abenteurer') . ' WHERE user_id = %d', $uid), ARRAY_A);
    $an = (bool) get_user_meta($uid, 'sw_eh_namentlich', true);
    $code = sanitize_key((string) ($_GET['gast'] ?? ''));
    $h = '<section class="eh-mein" id="mein"><h2>Dein Platz in der Halle</h2>';
    if ($code === 'name') $h .= '<p class="sw-notice" role="status">Gespeichert.</p>';
    elseif ($code === 'e_nonce') $h .= '<p class="sw-notice sw-notice-err" role="status">' . esc_html(SW_EH_GAST_FEHLER['e_nonce']) . '</p>';
    $bau = $r ? '' : (string) $wpdb->get_var($wpdb->prepare('SELECT name FROM ' . sw_eh_t('baumeister') . " WHERE user_id = %d AND name <> '' ORDER BY live DESC LIMIT 1", $uid));
    $sicht = ' ' . ($an ? 'Auch Gäste sehen deinen Namen.' : 'Gäste sehen dich als „Ein Abenteurer“.');
    if ($r) $h .= '<p>Du stehst hier als <strong>' . esc_html($r['name']) . '</strong>.' . $sicht . '</p>';
    elseif ($bau !== '') $h .= '<p>Du stehst hier als Baumeister <strong>' . esc_html($bau) . '</strong>.' . $sicht . '</p>';
    else $h .= '<p>Nach der ersten Stunde im Spiel bekommst du hier deinen Platz.</p>';
    return $h . '<form method="post" class="eh-mein-form"><label><input type="checkbox" name="namentlich" value="1"' . checked($an, true, false) . '> Auch für Gäste mit Namen erscheinen</label>'
        . '<button type="submit">Speichern</button><input type="hidden" name="sw_eh_namentlich_do" value="1"><input type="hidden" name="_sw_eh" value="' . esc_attr(wp_create_nonce('sw_eh_namentlich')) . '"></form></section>';
}

function sw_eh_abenteurer_karte(array $r): string {
    $name = sw_eh_ab_name($r);
    $fr = (int) $r['fraktion'] ? 'horde' : 'ally';
    $titel = array_reverse((array) (json_decode((string) $r['titel'], true) ?: []));
    $abz = (array) (json_decode((string) $r['abzeichen'], true) ?: []);
    $za = (array) (json_decode((string) $r['zeitalter'], true) ?: []);
    $r['bild_id'] = 0;
    $za = $za ? 'dabei in ' . implode(', ', $za) : '';
    $h = '<article class="eh-nische eh-abenteurer eh-' . $fr . '">' . sw_eh_medaillon($r)
        . ($name !== '' ? '<span class="eh-nische-name eh-kl-' . (int) $r['klasse'] . '">' . esc_html($name) . '</span>' : '<span class="eh-nische-name eh-anonym">Ein Abenteurer</span>')
        . '<span class="eh-nische-meta">' . esc_html(sw_eh_meta($r)) . ((int) $r['chars'] > 1 ? ', ' . (int) $r['chars'] . ' Charaktere' : '') . '</span>'
        . ($za !== '' ? '<span class="eh-nische-zeit">' . esc_html($za) . '</span>' : '');
    $li = '';
    $bm = (int) $r['baumeister'];
    $be = (int) ($r['erprobt'] ?? 0);
    if ($bm || $be) {
        $was = array_filter([$bm > 1 ? $bm . ' Meldungen live' : ($bm && $be ? '1 Meldung live' : ''), $be ? ($be === 1 ? '1 Neuerung erprobt' : $be . ' Neuerungen erprobt') : '']);
        $li .= '<li class="eh-ab-bau">Baumeister von Silberwacht' . ($was ? ' (' . esc_html(implode(', ', $was)) . ')' : '') . '</li>';
    }
    foreach (array_slice($titel, 0, 3) as [$ti, $zu]) $li .= '<li><strong>' . esc_html($ti) . '</strong> ' . esc_html($zu) . '</li>';
    if (count($titel) > 3) $li .= '<li class="eh-ab-mehr">und ' . (count($titel) - 3) . ' weitere Ehrentitel</li>';
    foreach (array_slice($abz, 0, 3) as [$an]) $li .= '<li>Abzeichen in Gold: ' . esc_html($an) . '</li>';
    if (count($abz) > 3) $li .= '<li class="eh-ab-mehr">und ' . (count($abz) - 3) . ' weitere Abzeichen in Gold</li>';
    return $h . ($li !== '' ? '<ul class="eh-ab-verdienste">' . $li . '</ul>' : '') . '</article>';
}

function sw_eh_abenteurer_fluegel(array $q): string {
    global $wpdb;
    $ta = sw_eh_t('abenteurer');
    $h = '<p class="sw-lead eh-fluegel-lead">Hier stehen die echten Abenteurer von Silberwacht: wer in einem Zeitalter dabei war, wer als Erster eine Stufe erreichte, '
        . 'wer seine Stadt verteidigte und wer mit einer Meldung die Welt selbst verbessert hat. Namen sehen nur angemeldete Besucher, '
        . 'Gäste lesen „Ein Abenteurer“, außer der Spieler möchte mit Namen erscheinen.</p><!--eh-mein-->';

    // Baumeister von Silberwacht
    $bau = $wpdb->get_results('SELECT * FROM ' . sw_eh_t('baumeister') . ' ORDER BY live DESC LIMIT 40', ARRAY_A);
    $h .= '<section class="eh-baumeister" id="baumeister"><h2>Baumeister von Silberwacht</h2>';
    if ($bau) {
        $h .= '<ol class="eh-platten eh-bau-platten">';
        foreach ($bau as $b) {
            $name = $b['name'] !== '' ? sw_eh_ab_name($b) : '';
            $h .= '<li class="eh-platte eh-platte-ehre"><span class="eh-bau-was">' . esc_html($b['titel']) . '</span>'
                . '<span class="eh-platte-meta">' . ($b['art'] === 'idee' ? 'Idee von ' : 'Gemeldet von ') . ($name !== '' ? '<strong class="eh-kl-' . (int) $b['klasse'] . '">' . esc_html($name) . '</strong>' : 'einem Abenteurer') . '</span>'
                . '<time class="eh-platte-zeit">live seit ' . esc_html(sw_eh_datum((int) $b['live'])) . '</time></li>';
        }
        $h .= '</ol>';
    } else {
        $h .= '<p class="eh-leer">Noch ist keine Meldung eines Abenteurers live gegangen.</p>';
    }
    // SW-598: erprobte Neuerungen – je Neuerung, wer sie vor allen anderen getestet hat
    $erprobt = $wpdb->get_results('SELECT e.schalter, MAX(e.beschreibung) AS beschreibung, MAX(e.an) AS an, GROUP_CONCAT(e.konto) AS konten FROM ' . sw_eh_t('erprobt')
        . ' e GROUP BY e.schalter ORDER BY an DESC LIMIT 20', ARRAY_A) ?: [];
    if ($erprobt) {
        $ab = [];
        $alle = array_unique(array_map('intval', explode(',', implode(',', array_column($erprobt, 'konten')))));
        foreach ($wpdb->get_results('SELECT konto, user_id, name, klasse FROM ' . sw_eh_t('abenteurer') . ' WHERE konto IN (' . implode(',', $alle ?: [0]) . ')', ARRAY_A) ?: [] as $a) $ab[(int) $a['konto']] = $a;
        $h .= '<h3 class="eh-bau-erprobt">Vor allen anderen erprobt</h3><ol class="eh-platten eh-bau-platten">';
        foreach ($erprobt as $x) {
            $namen = [];
            $anonym = 0;
            foreach (array_map('intval', explode(',', (string) $x['konten'])) as $ko) {
                $nm = isset($ab[$ko]) ? sw_eh_ab_name($ab[$ko]) : '';
                if ($nm !== '') $namen[] = '<strong class="eh-kl-' . (int) $ab[$ko]['klasse'] . '">' . esc_html($nm) . '</strong>';
                else $anonym++;
            }
            if ($anonym) $namen[] = $anonym === 1 ? 'einem Abenteurer' : $anonym . ' Abenteurern';
            $h .= '<li class="eh-platte eh-platte-ehre"><span class="eh-bau-was">' . esc_html((string) ($x['beschreibung'] !== '' ? $x['beschreibung'] : $x['schalter'])) . '</span>'
                . '<span class="eh-platte-meta">Erprobt von ' . implode(', ', $namen) . '</span>'
                . '<time class="eh-platte-zeit">für alle seit ' . esc_html(sw_eh_datum((int) $x['an'])) . '</time></li>';
        }
        $h .= '</ol>';
    }
    $h .= '<p class="sw-muted eh-fuss">Wer im Spiel über „Fehler melden“ oder „Idee einreichen“ etwas auf das Arbeitsbrett bringt, das umgesetzt wird, steht hier als Baumeister – mit der Idee und dem Tag, an dem sie live ging.'
        . ' Baumeister ist auch, wer sich auf „Mein Silberwacht“ in den Baumeister-Kreis einträgt und Neuerungen erprobt, bevor alle sie bekommen.'
        . (sw_sw_on('aufgaben') ? ' Deine eigenen Meldungen findest du unter <a href="' . esc_url(home_url('/meine-meldungen/')) . '">Meine Meldungen</a>.' : '') . '</p></section>';

    // Die Abenteurer
    $wo = ['1=1'];
    if ($q['fraktion'] === 'allianz') $wo[] = 'fraktion = 0';
    if ($q['fraktion'] === 'horde') $wo[] = 'fraktion = 1';
    if ($q['klasse']) $wo[] = $wpdb->prepare('klasse = %d', $q['klasse']);
    $where = implode(' AND ', $wo);
    $gesamt = (int) $wpdb->get_var("SELECT COUNT(*) FROM $ta WHERE $where");
    $seiten = max(1, (int) ceil($gesamt / SW_EH_PRO_SEITE));
    $seite = min($q['seite'], $seiten);
    $rows = $wpdb->get_results("SELECT * FROM $ta WHERE $where ORDER BY punkte DESC, spielzeit DESC, konto LIMIT " . SW_EH_PRO_SEITE . ' OFFSET ' . (($seite - 1) * SW_EH_PRO_SEITE), ARRAY_A);
    $h .= '<section id="abenteurer"><h2>Die Abenteurer</h2><form class="eh-filter" method="get" action="/ehrenhalle/#abenteurer"><input type="hidden" name="fluegel" value="abenteurer">'
        . '<label><span>Fraktion</span><select name="fraktion"><option value="">alle</option>'
        . '<option value="allianz"' . selected($q['fraktion'], 'allianz', false) . '>Allianz</option>'
        . '<option value="horde"' . selected($q['fraktion'], 'horde', false) . '>Horde</option></select></label>'
        . '<label><span>Klasse</span><select name="klasse"><option value="">alle</option>';
    foreach (SW_P_CLASS as $k => [$kn]) $h .= '<option value="' . $k . '"' . selected($q['klasse'], $k, false) . '>' . esc_html($kn) . '</option>';
    $h .= '</select></label><button type="submit">Zeigen</button></form>';
    if ($rows) {
        $h .= '<p class="sw-muted eh-anzahl">' . sw_eh_zahl($gesamt) . ($gesamt === 1 ? ' Abenteurer' : ' Abenteurer') . ', die verdientesten zuerst. Gezeigt wird der meistgespielte Charakter.</p>'
            . '<div class="eh-galerie eh-raster-abenteurer">' . implode('', array_map('sw_eh_abenteurer_karte', $rows)) . '</div>';
        if ($seiten > 1) {
            $basis = ['fluegel' => 'abenteurer', 'fraktion' => $q['fraktion'], 'klasse' => $q['klasse']];
            $h .= '<nav class="eh-seiten" aria-label="Seiten">';
            if ($seite > 1) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite - 1])) . '#abenteurer">← vorige</a>';
            $h .= '<span>Seite ' . $seite . ' von ' . $seiten . '</span>';
            if ($seite < $seiten) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite + 1])) . '#abenteurer">nächste →</a>';
            $h .= '</nav>';
        }
    } else {
        $h .= '<p class="sw-muted">' . ($gesamt || $q['fraktion'] || $q['klasse'] ? 'Kein Abenteurer passt zu dieser Suche.' : 'Noch steht hier niemand. Nach der ersten Stunde im Spiel bekommt jeder Abenteurer seinen Platz.') . '</p>';
    }
    return $h . '</section><p class="sw-muted sw-gd-foot">Die Halle frischt die Abenteurer jede Stunde aus den Spieldaten auf. Zeitalter und Ehrentitel bleiben auch nach einer Stunde null stehen; '
        . 'Konten mit Spielleiter-Rechten stehen nicht unter den Abenteurern, als Baumeister zählen sie mit.</p>';
}

// ---------------------------------------------------------------- Abschiedsworte und Gästebuch der Freunde (SW-351)
function sw_eh_ki_an(): bool {
    return get_option('sw_eh_ki', 'an') === 'an' && function_exists('sw_spk_viele_roh') && function_exists('sw_sp_db') && sw_sp_db();
}

/** Noch freie KI-Aufrufe heute (eigene kleine Grenze: ein Abschied ist einmalig und billig, er hängt nicht am Spieler-Budget). */
function sw_eh_ki_frei(): int {
    $z = (array) get_option('sw_eh_ki_zaehler', []);
    $heute = (int) wp_date('Ymd');
    $n = (int) ($z['tag'] ?? 0) === $heute ? (int) ($z['n'] ?? 0) : 0;
    return max(0, (int) get_option('sw_eh_ki_tag', SW_EH_KI_TAG) - $n);
}

function sw_eh_ki_buchen(int $n): void {
    $z = (array) get_option('sw_eh_ki_zaehler', []);
    $heute = (int) wp_date('Ymd');
    $alt = (int) ($z['tag'] ?? 0) === $heute ? (int) ($z['n'] ?? 0) : 0;
    update_option('sw_eh_ki_zaehler', ['tag' => $heute, 'n' => $alt + $n], false);
}

function sw_eh_ki_modell(): string {
    return (string) get_option('sw_eh_modell', '') ?: (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
}

/** Hüter-Spieler eines Kontos: [id, nick] oder null. */
function sw_eh_hueter(int $konto): ?array {
    if ($konto <= 0) return null;
    $r = sw_sp_rows("SELECT id, nick FROM spieler WHERE konto = $konto AND aktiv = 1 AND test = 0 LIMIT 1");
    return $r ? ['id' => (int) $r[0]['id'], 'nick' => (string) $r[0]['nick']] : null;
}

/** Mehrere Aufrufe auf einmal: $auftraege[k] = [system, user, max]. Gibt k => Text oder WP_Error. */
function sw_eh_ki_rufen(array $auftraege): array {
    if (!$auftraege) return [];
    $modell = sw_eh_ki_modell();
    $bodies = [];
    foreach ($auftraege as $k => [$sys, $usr, $max]) {
        $bodies[$k] = ['model' => $modell, 'temperature' => 0.5, 'max_tokens' => $max, 'reasoning' => ['enabled' => false],
            'messages' => [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $usr]]];
    }
    $out = [];
    foreach (sw_spk_viele_roh($bodies) as $k => $a) {
        if (is_wp_error($a) || !is_array($a)) { $out[$k] = is_wp_error($a) ? $a : new WP_Error('sw_eh', 'keine Antwort'); continue; }
        $u = (array) ($a['usage'] ?? []);
        sw_sp_kosten('ehrenhalle', (string) ($a['model'] ?? $modell), (int) ($u['prompt_tokens'] ?? 0), (int) ($u['completion_tokens'] ?? 0));
        $t = (string) ($a['choices'][0]['message']['content'] ?? '');
        if (($a['choices'][0]['finish_reason'] ?? '') === 'length') {   // abgeschnitten: bis zum letzten ganzen Satz
            $p = max((int) mb_strrpos($t, '.'), (int) mb_strrpos($t, '!'), (int) mb_strrpos($t, '?'));
            $t = $p > 40 ? mb_substr($t, 0, $p + 1) : '';
        }
        $t = sw_eh_ki_sauber($t);
        $out[$k] = $t === '' ? new WP_Error('sw_eh', 'leere Antwort') : $t;
    }
    sw_eh_ki_buchen(count($bodies));
    return $out;
}

/** Text der KI glätten: keine Anführungszeichen außen, kein Markdown, keine Unterschrift, höchstens ~520 Zeichen an Satzgrenze. */
function sw_eh_ki_sauber(string $t): string {
    $t = trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace(['**', '__', '#'], '', $t))));
    $t = trim(preg_replace('/[,\s]*(?:\b(?:lol|xd|rofl|haha)\b|[:;]-?[\)\(DPp]|<3|\^\^)[,\s]*/iu', ' ', $t));   // Chat-Reste
    $t = preg_replace('/\s+([.!?,])/u', '$1', preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $t));
    $t = preg_replace('/\s*[—–-]\s*[\p{L} ]{2,30}$/u', '', $t);   // „— Nick“ am Ende
    $t = preg_replace('/^(?:\[[^\]]{2,20}\]\s*)+/u', '', $t);   // „[SPIELER]“ aus dem Spieler-Block
    $t = preg_replace('/^(?:moin|hallo|hey|hi|servus|na)\b[^.!?]{0,20}[.!?,]\s*/iu', '', $t);
    $t = trim($t, " \t\"'„“”‚‘’«»");
    if ($t !== '') $t = mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
    if (mb_strlen($t) > 520) {
        $kurz = mb_substr($t, 0, 520);
        $p = max(mb_strrpos($kurz, '. '), mb_strrpos($kurz, '! '), mb_strrpos($kurz, '? '));
        $t = $p > 120 ? mb_substr($kurz, 0, $p + 1) : rtrim($kurz) . '…';
    }
    return $t;
}

function sw_eh_ki_dauer(array $r): string {
    $tage = max(1, intdiv(max(0, (int) $r['dienst_bis'] - (int) $r['dienst_von']), DAY_IN_SECONDS));
    return $tage === 1 ? 'einem Tag' : sw_eh_zahl($tage) . ' Tagen';
}

/** Abschiedsworte des Hüters für eine Tafel: [system, user, max] oder null (kein Hüter). */
function sw_eh_abschied_auftrag(array $r): ?array {
    $h = sw_eh_hueter((int) $r['konto']);
    if (!$h) return null;
    $name = (string) $r['name'];
    $block = function_exists('sw_sp_block') ? sw_sp_block((int) $r['konto'], 0, (int) $r['guid'], $name . ' ' . ($r['gilde'] ?? '') . ' Abschied Ruhestand', 5, 1400) : '';
    // für den Spieler: ohne Gold und Siege (nur Zahlen), „unter den Bots“ bricht die Rolle
    $ver = array_map(fn($s) => '- ' . str_replace(' unter den Bots', '', $s),
        array_filter(sw_eh_verdienste_text($r), fn($s) => !preg_match('/Gold$|ehrenhafte Siege/u', $s)));
    $sys = 'Du bist ' . $h['nick'] . ', ein Spieler auf dem WoW-Server Silberwacht. Du schreibst als Mensch hinter deinem Charakter, nicht als die Figur selbst.'
        . ($block !== '' ? "\n\n" . $block : '');
    $usr = 'Du hörst auf, deinen Charakter ' . $name . ' zu spielen (' . ((int) $r['geschlecht'] === 1 ? 'weiblich' : 'männlich') . ', ' . sw_eh_meta($r) . ', ' . ((int) $r['fraktion'] ? 'Horde' : 'Allianz')
        . ($r['gilde'] !== '' ? ', Gilde ' . $r['gilde'] : '') . '): nach ' . sw_eh_ki_dauer($r) . ' geht ' . $name . ' in den Ruhestand, im Zeitalter '
        . ($r['zeitalter'] ?: 'Classic') . '. Die Ehrenhalle der Silberwacht stellt ' . $name . ' ' . ((int) $r['rang'] >= 3 ? 'ein Standbild' : 'eine Büste')
        . ' auf, und darunter stehen deine Abschiedsworte.' . "\n\nWas " . $name . " erreicht hat:\n" . implode("\n", $ver)
        . (trim((string) $r['geschichte']) !== '' ? "\n\nAus der Lebensgeschichte: " . mb_strimwidth(trim((string) $r['geschichte']), 0, 500, '…') : '')
        . "\n\nSchreib die Abschiedsworte: 2 bis 3 Sätze. Du sprichst als Spieler ÜBER deinen Charakter (etwa „Mit " . $name . ' habe ich …“ oder „'
        . $name . ' war …“), nicht als ' . $name . ' selbst. Greif mindestens einen Verdienst aus der Liste auf, oder eine Erinnerung aus deinem'
        . ' Gedächtnis, wenn sie zu ' . $name . ' gehört. Orte, Gegner und Erlebnisse nur aus der Liste, der Lebensgeschichte oder deinen Erinnerungen'
        . ' – was dort nicht steht, gab es nicht (der Server ist noch jung: keine Drachen, keine Schlachtzüge). Keine Begrüßung, kein Satz über die'
        . ' Ehrenhalle oder das Bildnis. Ruhig und würdevoll, ohne große Worte. Das wird eingraviert: kein Chat-Slang (kein lol, xD, Smileys), keine Zahlen. Keine Anführungszeichen, keine Emojis, keine Anrede an die Leser, keine Unterschrift. Nur der Text.';
    return [$sys, $usr, 340, $h['nick']];
}

/** Bis zu zwei Bot-Freunde der Tafel mit Hüter-Spieler: [[guid, name, konto, grund], …] (nur in der Welt der Tafel). */
function sw_eh_freunde(array $r, int $max = 2): array {
    if (!function_exists('sw_weltbeginn') || (int) $r['welt'] !== sw_weltbeginn() || !function_exists('sw_lm_connect')) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $g = (int) $r['guid'];
    $rows = sw_lm_rows($db, "SELECT c.guid, c.name, c.account, b.grund, b.kind
        FROM {$n['char']}.mod_pbc_bot_bonds b
        JOIN {$n['char']}.characters c ON c.guid = IF(b.bot_a = $g, b.bot_b, b.bot_a) AND c.deleteDate IS NULL
        JOIN {$n['auth']}.account a ON a.id = c.account AND UPPER(a.username) LIKE 'RNDBOT%'
        WHERE (b.bot_a = $g OR b.bot_b = $g) AND b.kind IN (1, 2) AND c.account <> " . (int) $r['konto'] . '
        ORDER BY b.kind DESC, RAND() LIMIT 12');
    mysqli_close($db);
    $out = [];
    foreach ($rows as $f) {
        if (count($out) >= $max) break;
        if (!sw_eh_hueter((int) $f['account'])) continue;
        $out[] = ['guid' => (int) $f['guid'], 'name' => (string) $f['name'], 'konto' => (int) $f['account'], 'grund' => trim((string) $f['grund'])];
    }
    return $out;
}

function sw_eh_freund_auftrag(array $r, array $f): ?array {
    $h = sw_eh_hueter($f['konto']);
    if (!$h) return null;
    $block = function_exists('sw_sp_block') ? sw_sp_block($f['konto'], 0, $f['guid'], (string) $r['name'], 4, 1000) : '';
    $sys = 'Du bist ' . $h['nick'] . ', ein Spieler auf dem WoW-Server Silberwacht. Dein Charakter heißt ' . $f['name'] . '.' . ($block !== '' ? "\n\n" . $block : '');
    $usr = 'In der Ehrenhalle der Silberwacht steht jetzt ' . ((int) $r['rang'] >= 3 ? 'ein Standbild' : 'eine Büste') . ' von ' . $r['name']
        . ' (' . ((int) $r['geschlecht'] === 1 ? 'weiblich' : 'männlich') . ', ' . sw_eh_meta($r) . '). ' . $r['name'] . ' wird nicht mehr gespielt und ist im Ruhestand. Dein Charakter ' . $f['name']
        . ' war mit ' . $r['name'] . ' befreundet' . ($f['grund'] !== '' ? ': ' . $f['grund'] : '') . '.'
        . "\n\nSchreib einen kurzen Eintrag ins Gästebuch unter dem Bildnis, als Spieler von " . $f['name'] . ': 1 bis 2 Sätze, du darfst '
        . $r['name'] . ' direkt ansprechen. Fang ' . ['mit einer gemeinsamen Erinnerung', 'mit einem Dank', 'mit dem, was dir jetzt fehlt',
            'mit einem kurzen Gruß zum Ruhestand', 'mit einer Eigenheit von ' . $r['name']][wp_rand(0, 4)] . ' an, nicht mit „Es ist gut“ oder „Liebe“.'
        . ' Bezieh dich auf das, was euch verbunden hat; erfinde keine weiteren Erlebnisse. Herzlich, schlicht,'
        . ' ohne Chat-Slang (kein lol, xD, Smileys). Keine Anführungszeichen, keine Emojis, keine Unterschrift. Nur der Text.';
    return [$sys, $usr, 220, $f['name']];
}

/**
 * Takt-Teil: Abschiedsworte für Büsten/Standbilder ohne (Bit 1 in ki), danach Gästebuch der Freunde (Bit 2). Bit 4 = einmal
 * fehlgeschlagen (beim zweiten Fehler gilt die Tafel als erledigt, dann bleibt die feste Inschrift). Gibt [Abschiede, Freundeinträge].
 */
function sw_eh_ki_takt(int $lauf = SW_EH_KI_LAUF, array $nurIds = []): array {
    if (!sw_eh_ki_an()) return [0, 0];
    global $wpdb;
    $t = sw_eh_t();
    $wo = $nurIds ? 'id IN (' . implode(',', array_map('intval', $nurIds)) . ')' : "rang >= 2 AND art = 'ruhestand' AND sichtbar = 1 AND (ki & 3) <> 3";
    $rows = $wpdb->get_results("SELECT * FROM $t WHERE $wo ORDER BY rang DESC, dienst_bis DESC LIMIT " . max(1, $lauf), ARRAY_A);
    $auftraege = [];
    $plan = [];
    $frei = sw_eh_ki_frei();
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $ki = (int) $r['ki'];
        if (!($ki & 1)) {
            if (count($auftraege) >= $frei) break;
            $a = sw_eh_abschied_auftrag($r);
            if ($a) { $auftraege["a$id"] = array_slice($a, 0, 3); $plan["a$id"] = [$id, 'abschied', $a[3], $r]; }
            else $wpdb->query("UPDATE $t SET ki = ki | 1 WHERE id = $id");   // ohne Hüter: feste Inschrift
            continue;   // Freunde erst im nächsten Takt, wenn die Abschiedsworte stehen
        }
        if (!($ki & 2)) {
            $fr = sw_eh_freunde($r);
            if (!$fr) { $wpdb->query("UPDATE $t SET ki = ki | 2 WHERE id = $id"); continue; }
            if (count($auftraege) + count($fr) > $frei) break;
            foreach ($fr as $i => $f) {
                $a = sw_eh_freund_auftrag($r, $f);
                if ($a) { $auftraege["f{$id}_$i"] = array_slice($a, 0, 3); $plan["f{$id}_$i"] = [$id, 'freund', $f, $r]; }
            }
            if (!$fr || !array_filter(array_keys($plan), fn($k) => strpos($k, "f{$id}_") === 0)) $wpdb->query("UPDATE $t SET ki = ki | 2 WHERE id = $id");
        }
    }
    $abschied = 0;
    $freunde = 0;
    $fehler = [];
    foreach (sw_eh_ki_rufen($auftraege) as $k => $txt) {
        [$id, $art, $wer, $r] = $plan[$k];
        if (is_wp_error($txt)) {
            error_log('[sw-ehrenhalle] KI ' . $k . ': ' . $txt->get_error_message());
            $fehler[$id] = $art;
            continue;
        }
        if ($art === 'abschied') {
            $abschied += (int) $wpdb->update($t, ['abschied' => $txt, 'abschied_von' => mb_substr((string) $wer, 0, 32)], ['id' => $id]);
            $wpdb->query("UPDATE $t SET ki = ki | 1 WHERE id = $id");
        } else {
            $freunde += (int) $wpdb->insert(sw_eh_t('gast'), ['tafel' => $id, 'art' => 'freund', 'guid' => (int) $wer['guid'], 'name' => mb_substr($wer['name'], 0, 48),
                'namentlich' => 1, 'text' => $txt, 'zeit' => time() - wp_rand(0, 1800), 'sichtbar' => 1]);
        }
    }
    foreach ($plan as $k => [$id, $art]) {
        if ($art !== 'freund' || isset($fehler[$id])) continue;
        $wpdb->query("UPDATE $t SET ki = ki | 2 WHERE id = $id");
    }
    foreach ($fehler as $id => $art) {   // zweiter Fehler: erledigt (feste Inschrift bzw. ohne Freundeinträge)
        $bit = $art === 'abschied' ? 1 : 2;
        $wpdb->query("UPDATE $t SET ki = IF(ki & 4, ki | $bit, ki | 4) WHERE id = $id");
    }
    return [$abschied, $freunde];
}

// ---------------------------------------------------------------- Gästebuch (SW-351)
/** Speichert einen Eintrag eines Nutzers. Gibt einen Code aus SW_EH_GAST_FEHLER zurück. */
function sw_eh_gast_speichern(int $uid, int $tafel, string $text, bool $namentlich): string {
    global $wpdb;
    if (!$uid) return 'e_login';
    $r = $wpdb->get_row($wpdb->prepare('SELECT id, rang FROM ' . sw_eh_t() . ' WHERE id = %d AND sichtbar = 1', $tafel), ARRAY_A);
    if (!$r || (int) $r['rang'] < 2) return 'e_tafel';
    $text = trim(preg_replace('/[ \t]+/u', ' ', preg_replace("/\n{3,}/u", "\n\n", str_replace("\r", '', sanitize_textarea_field($text)))));
    $len = mb_strlen($text);
    if ($len < 3 || $len > SW_EH_GAST_MAX) return 'e_text';
    if (preg_match('~https?://|www\.|\.(?:de|com|net|org|ru|io)\b~iu', $text)) return 'e_link';
    $g = sw_eh_t('gast');
    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $g WHERE tafel = %d AND user_id = %d AND sichtbar = 1", $tafel, $uid))) return 'e_doppelt';
    $letzte = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(zeit) FROM $g WHERE user_id = %d", $uid));
    if ($letzte && time() - $letzte < 60) return 'e_flood';
    if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $g WHERE user_id = %d AND zeit >= %d", $uid, time() - DAY_IN_SECONDS)) >= SW_EH_GAST_TAG) return 'e_tag';
    $name = function_exists('sw_tav_user_name') ? sw_tav_user_name($uid) : '';
    $ok = $wpdb->insert($g, ['tafel' => $tafel, 'art' => 'nutzer', 'user_id' => $uid, 'name' => mb_substr($name, 0, 48),
        'namentlich' => $namentlich && $name !== '' ? 1 : 0, 'text' => $text, 'zeit' => time(), 'sichtbar' => 1]);
    return $ok ? 'ok' : 'e_text';
}

add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_POST['sw_eh_gast'])) return;
    $in = wp_unslash($_POST);
    $tafel = absint($in['tafel'] ?? 0);
    $uid = get_current_user_id();
    $do = (string) $in['sw_eh_gast'];
    if (!wp_verify_nonce((string) ($in['_sw_eh'] ?? ''), 'sw_eh_gast_' . $tafel)) $code = 'e_nonce';
    elseif ($do === 'weg') {
        global $wpdb;
        $code = $uid && $wpdb->update(sw_eh_t('gast'), ['sichtbar' => 0], ['id' => absint($in['eintrag'] ?? 0), 'tafel' => $tafel, 'user_id' => $uid]) ? 'weg' : 'e_nonce';
    } else {
        $code = sw_eh_gast_speichern($uid, $tafel, (string) ($in['text'] ?? ''), !empty($in['namentlich']));
    }
    wp_safe_redirect(home_url(sw_eh_url(['tafel' => $tafel, 'gast' => $code])) . '#gaestebuch', 303);
    exit;
});

/** Gästebuch einer Tafel – nicht im Zwischenspeicher der Seite (Formular und Meldung je Nutzer). */
function sw_eh_gaestebuch(int $tafel): string {
    global $wpdb;
    $uid = get_current_user_id();
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . sw_eh_t('gast') . ' WHERE tafel = %d AND sichtbar = 1 ORDER BY zeit', $tafel), ARRAY_A);
    $h = '<section class="eh-gaestebuch" id="gaestebuch"><h3>Gästebuch</h3>';
    $code = sanitize_key((string) ($_GET['gast'] ?? ''));
    if (isset(SW_EH_GAST_FEHLER[$code])) $h .= '<p class="sw-notice' . (strpos($code, 'e_') === 0 ? ' sw-notice-err' : '') . '" role="status">' . esc_html(SW_EH_GAST_FEHLER[$code]) . '</p>';
    $meiner = 0;
    if ($rows) {
        $h .= '<ol class="eh-gast-liste">';
        foreach ($rows as $e) {
            if ($e['art'] === 'freund') $wer = '<strong>' . esc_html($e['name']) . '</strong> <span>Weggefährte aus dem Spiel</span>';
            elseif ((int) $e['namentlich'] && $e['name'] !== '') $wer = '<strong>' . esc_html($e['name']) . '</strong> <span>Abenteurer</span>';
            else $wer = '<strong>Ein Abenteurer</strong>';
            $h .= '<li><p>' . nl2br(esc_html($e['text'])) . '</p><footer>' . $wer . ' · <time>' . esc_html(sw_eh_datum((int) $e['zeit'])) . '</time>';
            if ($uid && (int) $e['user_id'] === $uid) {
                $meiner = 1;
                $h .= ' <form method="post" class="eh-gast-weg"><input type="hidden" name="sw_eh_gast" value="weg"><input type="hidden" name="tafel" value="' . $tafel . '">'
                    . '<input type="hidden" name="eintrag" value="' . (int) $e['id'] . '"><input type="hidden" name="_sw_eh" value="' . esc_attr(wp_create_nonce('sw_eh_gast_' . $tafel)) . '">'
                    . '<button class="eh-link-knopf">zurückziehen</button></form>';
            }
            $h .= '</footer></li>';
        }
        $h .= '</ol>';
    } else {
        $h .= '<p class="eh-leer">Noch hat sich niemand eingetragen.</p>';
    }
    if (!$uid) {
        $h .= '<p class="eh-gast-anmelden"><a href="' . esc_url(wp_login_url(home_url(sw_eh_url(['tafel' => $tafel])) . '#gaestebuch')) . '">Melde dich an</a>, um dich ins Gästebuch einzutragen.</p>';
    } elseif (!$meiner) {
        $name = function_exists('sw_tav_user_name') ? sw_tav_user_name($uid) : '';
        $h .= '<form method="post" class="eh-gast-form"><label for="eh-gast-text">Dein Eintrag</label>'
            . '<textarea id="eh-gast-text" name="text" rows="3" maxlength="' . SW_EH_GAST_MAX . '" required minlength="3" placeholder="Ein paar Worte zum Abschied …"></textarea>'
            . '<div class="eh-gast-zeile">'
            . ($name !== '' ? '<label class="eh-gast-name"><input type="checkbox" name="namentlich" value="1"> Mit meinem Namen „' . esc_html($name) . '“ unterschreiben</label>'
                : '<span class="eh-gast-name">Du unterschreibst als „Ein Abenteurer“.</span>')
            . '<button type="submit" class="sw-btn">Eintragen</button></div>'
            . '<input type="hidden" name="sw_eh_gast" value="neu"><input type="hidden" name="tafel" value="' . $tafel . '">'
            . '<input type="hidden" name="_sw_eh" value="' . esc_attr(wp_create_nonce('sw_eh_gast_' . $tafel)) . '"></form>';
    }
    return $h . '</section>';
}

// ---------------------------------------------------------------- CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-ehrenhalle', new class {
        /** Vergibt Ehrentitel, frischt die Helden auf, friert neue Ruheständler ein, vermerkt Rückkehrer, vergibt Statuen. */
        public function takt() {
            WP_CLI::log(wp_json_encode(sw_eh_takt()));
        }

        /** Ehrentitel dieser Welt nach Art, dazu die Helden mit den meisten Titeln. */
        public function titel() {
            global $wpdb;
            sw_eh_install();
            $w = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
            foreach ($wpdb->get_results($wpdb->prepare("SELECT SUBSTRING_INDEX(schluessel, ':', 1) AS art, COUNT(*) AS n, COUNT(DISTINCT guid) AS b FROM " . sw_eh_t('titel')
                . ' WHERE welt = %d GROUP BY art ORDER BY n DESC', $w), ARRAY_A) as $r) WP_CLI::log(sprintf('%-15s %5d Titel, %4d Bots', $r['art'], $r['n'], $r['b']));
            foreach ($wpdb->get_results($wpdb->prepare('SELECT name, stufe, titel_n, ruhestand FROM ' . sw_eh_t('held') . ' WHERE welt = %d ORDER BY titel_n DESC, stufe DESC LIMIT 8', $w), ARRAY_A) as $r) {
                WP_CLI::log(sprintf('  %-14s Stufe %2d  %d Titel%s', $r['name'], $r['stufe'], $r['titel_n'], $r['ruhestand'] ? ' (Ruhestand)' : ''));
            }
        }

        /**
         * Zeigt eine Tafel.
         *
         * <wer>
         * : id oder Name
         */
        public function zeige($args) {
            global $wpdb;
            sw_eh_install();
            $w = (string) $args[0];
            $r = ctype_digit($w) ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t() . ' WHERE id = %d', (int) $w), ARRAY_A)
                : $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t() . ' WHERE name = %s ORDER BY id DESC LIMIT 1', $w), ARRAY_A);
            if (!$r) WP_CLI::error('Keine Tafel.');
            WP_CLI::log(sprintf('#%d %s (%s), %s, %s, Punkte %d', $r['id'], $r['name'], sw_eh_meta($r), SW_EH_RANG[(int) $r['rang']] ?? '?',
                $r['zeitalter'], $r['punkte']));
            foreach (sw_eh_verdienste_text($r) as $s) WP_CLI::log('  · ' . $s);
            WP_CLI::log('  „' . sw_eh_inschrift($r) . '“');
        }

        /**
         * Punkte aus den eingefrorenen Verdiensten neu rechnen, Büsten (90. Perzentil) und Statuen neu vergeben.
         *
         * @subcommand neu-bewerten
         */
        public function neu_bewerten() {
            global $wpdb;
            sw_eh_install();
            $t = sw_eh_t();
            // Tafeln, die vor SW-349 eingefroren wurden, bekommen einmal die Titel, die bis zum Ruhestand verliehen waren
            $nach = 0;
            foreach ($wpdb->get_results("SELECT id, guid, welt, dienst_bis, verdienste FROM $t WHERE art = 'ruhestand' AND titel IN ('', '[]')", ARRAY_A) as $r) {
                $mit = array_values(array_filter(sw_eh_titel_von([(int) $r['guid']], (int) $r['welt'])[(int) $r['guid']] ?? [], fn($x) => $x[2] <= (int) $r['dienst_bis'] + HOUR_IN_SECONDS));
                if (!$mit) continue;
                $v = json_decode((string) $r['verdienste'], true) ?: [];
                $v['titel_n'] = count($mit);
                $nach += (int) $wpdb->update($t, ['titel' => wp_json_encode($mit, JSON_UNESCAPED_UNICODE), 'verdienste' => wp_json_encode($v, JSON_UNESCAPED_UNICODE)], ['id' => (int) $r['id']]);
            }
            if ($nach) WP_CLI::log("$nach Tafeln mit Ehrentiteln nachgetragen.");
            foreach ($wpdb->get_results("SELECT id, stufe, spielzeit, verdienste FROM $t WHERE art = 'ruhestand'", ARRAY_A) as $r) {
                $p = sw_eh_punkte(json_decode((string) $r['verdienste'], true) ?: [], (int) $r['stufe'], (int) $r['spielzeit']);
                $wpdb->query($wpdb->prepare("UPDATE $t SET punkte = %d, rang = 1 WHERE id = %d", $p, (int) $r['id']));
            }
            $alle = array_map('intval', $wpdb->get_col("SELECT punkte FROM $t WHERE art = 'ruhestand' ORDER BY punkte"));
            if (count($alle) >= 10) $wpdb->query($wpdb->prepare("UPDATE $t SET rang = 2 WHERE art = 'ruhestand' AND punkte >= %d", max(1, $alle[(int) floor(0.9 * (count($alle) - 1))])));
            $s = sw_eh_statuen_vergeben();
            update_option('sw_eh_ver', (int) get_option('sw_eh_ver', 0) + 1, false);
            WP_CLI::success("Neu bewertet, $s Statuen.");
            $this->punkte();
        }

        /**
         * Abschiedsworte der Hüter und Gästebuch der Freunde jetzt schreiben (wie der Takt).
         *
         * [<id>]
         * : nur diese Tafel
         *
         * [--neu]
         * : Abschiedsworte und Freundeinträge dieser Tafel verwerfen und neu schreiben (nur mit <id>)
         */
        public function abschied($args, $assoc) {
            global $wpdb;
            sw_eh_install();
            $t = sw_eh_t();
            $id = (int) ($args[0] ?? 0);
            if ($id && !empty($assoc['neu'])) {
                $wpdb->update($t, ['abschied' => '', 'abschied_von' => '', 'ki' => 0], ['id' => $id]);
                $wpdb->delete(sw_eh_t('gast'), ['tafel' => $id, 'art' => 'freund']);
            }
            if (!sw_eh_ki_an()) WP_CLI::error('KI ist aus (Option sw_eh_ki) oder die Spieler-Datenbank fehlt.');
            WP_CLI::log('Modell ' . sw_eh_ki_modell() . ', heute noch ' . sw_eh_ki_frei() . ' Aufrufe frei.');
            for ($i = 0; $i < ($id ? 3 : 1); $i++) {   // eine Tafel: Abschied, dann Freunde
                [$a, $f] = sw_eh_ki_takt($id ? 1 : SW_EH_KI_LAUF, $id ? [$id] : []);
                WP_CLI::log("Abschiedsworte: $a, Freundeinträge: $f");
                if ($id && ((int) $wpdb->get_var("SELECT ki & 3 FROM $t WHERE id = $id")) === 3) break;
            }
            update_option('sw_eh_ver', (int) get_option('sw_eh_ver', 0) + 1, false);
            $offen = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE rang >= 2 AND art = 'ruhestand' AND sichtbar = 1 AND (ki & 3) <> 3");
            WP_CLI::success("Noch offen: $offen Tafeln.");
        }

        /**
         * Gästebuch einer Tafel zeigen; mit --weg einen Eintrag ausblenden.
         *
         * <id>
         * : Tafel
         *
         * [--weg=<eintrag>]
         * : Eintrag ausblenden
         */
        public function gast($args, $assoc) {
            global $wpdb;
            sw_eh_install();
            $g = sw_eh_t('gast');
            if (!empty($assoc['weg'])) {
                $n = $wpdb->update($g, ['sichtbar' => 0], ['id' => (int) $assoc['weg'], 'tafel' => (int) $args[0]]);
                $n ? WP_CLI::success('Ausgeblendet.') : WP_CLI::error('Kein solcher Eintrag.');
            }
            $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t() . ' WHERE id = %d', (int) $args[0]), ARRAY_A);
            if (!$r) WP_CLI::error('Keine Tafel.');
            WP_CLI::log(sprintf('#%d %s (%s)%s', $r['id'], $r['name'], SW_EH_RANG[(int) $r['rang']] ?? '?', $r['abschied_von'] !== '' ? ', Hüter ' . $r['abschied_von'] : ''));
            if ($r['abschied'] !== '') WP_CLI::log('  Abschied: ' . $r['abschied']);
            foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $g WHERE tafel = %d ORDER BY zeit", (int) $args[0]), ARRAY_A) as $e) {
                WP_CLI::log(sprintf('  [%d]%s %s (%s%s): %s', $e['id'], $e['sichtbar'] ? '' : ' (aus)', $e['name'] !== '' ? $e['name'] : 'Nutzer ' . $e['user_id'], $e['art'],
                    $e['art'] === 'nutzer' && !(int) $e['namentlich'] ? ', anonym' : '', $e['text']));
            }
        }

        /** Verteilung der Punkte und Ränge. */
        public function punkte() {
            global $wpdb;
            sw_eh_install();
            $t = sw_eh_t();
            foreach ($wpdb->get_results("SELECT rang, COUNT(*) AS n, MIN(punkte) AS mi, ROUND(AVG(punkte)) AS mw, MAX(punkte) AS ma FROM $t WHERE art = 'ruhestand' GROUP BY rang", ARRAY_A) as $r) {
                WP_CLI::log(sprintf('%-7s %4d  Punkte %d–%d (Mittel %d)', SW_EH_RANG[(int) $r['rang']] ?? '?', $r['n'], $r['mi'], $r['ma'], $r['mw']));
            }
        }
    });
}

// ---------------------------------------------------------------- Seite /ehrenhalle/
add_action('wp_enqueue_scripts', function () {
    if (!(is_page('ehrenhalle') || (function_exists('sw_rh_im') && sw_rh_im('ehrenhalle'))) || !sw_sw_on('ehrenhalle')) return;
    wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
});

add_shortcode('sw_ehrenhalle', function () {
    sw_eh_install();
    $q = [
        'tafel' => isset($_GET['tafel']) ? absint($_GET['tafel']) : 0,
        'fluegel' => sanitize_key((string) ($_GET['fluegel'] ?? '')),
        'fraktion' => sanitize_key((string) ($_GET['fraktion'] ?? '')),
        'klasse' => isset($_GET['klasse']) ? absint($_GET['klasse']) : 0,
        'zeitalter' => sanitize_text_field(wp_unslash((string) ($_GET['zeitalter'] ?? ''))),
        'q' => mb_substr(sanitize_text_field(wp_unslash((string) ($_GET['q'] ?? ''))), 0, 24),
        'seite' => max(1, isset($_GET['seite']) ? absint($_GET['seite']) : 1),
        'ehre' => !empty($_GET['ehre']) ? 1 : 0,
        'art' => sanitize_key((string) ($_GET['art'] ?? '')),
        'held' => isset($_GET['held']) ? absint($_GET['held']) : 0,
    ];
    if (!isset(SW_EH_TITEL_ART[$q['art']])) $q['art'] = '';
    $key = 'sw_eh_' . md5(wp_json_encode($q) . '|' . (int) get_option('sw_eh_ver', 0) . '|' . (is_user_logged_in() ? 1 : 0)
        . '|' . (function_exists('sw_rh_links') && sw_rh_links('ehrenhalle') ? 'rh' : ''));
    $html = get_transient($key);
    if (!is_string($html)) {
        $html = $q['tafel'] ? sw_eh_detail($q['tafel']) : ($q['held'] ? sw_eh_held_detail($q['held']) : sw_eh_render($q));
        set_transient($key, $html, 600);
    }
    if (strpos($html, '<!--eh-mein-->') !== false) $html = str_replace('<!--eh-mein-->', sw_eh_mein_kasten(), $html);
    if ($q['tafel'] && strpos($html, '<!--eh-gaestebuch-->') !== false) $html = str_replace('<!--eh-gaestebuch-->', sw_eh_gaestebuch($q['tafel']), $html);
    return $html;
});

/** Bronze-Medaillon: echtes Bildnis (Steckbrief) groß, sonst das Volkssymbol in seiner echten Größe (56 px), damit es scharf bleibt. */
function sw_eh_medaillon(array $r, string $groesse = 'm'): string {
    $id = (int) ($r['bild_id'] ?? 0);
    $url = $id ? (string) wp_get_attachment_image_url($id, 'medium') : '';
    $echt = $url !== '';
    if (!$echt) $url = sw_eh_bild(['bild_id' => 0] + $r);
    return '<span class="eh-medaillon eh-medaillon-' . $groesse . ($echt ? ' eh-echt' : '') . ((int) ($r['rang'] ?? 0) >= 3 ? ' eh-gold' : '') . '">'
        . '<img src="' . esc_attr($url) . '" alt="" loading="lazy" width="' . ($echt ? 160 : 56) . '" height="' . ($echt ? 160 : 56) . '"></span>';
}

function sw_eh_monat(int $ts): string {
    return SW_EH_MONATE[(int) wp_date('n', $ts)] . ' ' . wp_date('Y', $ts);
}

/** Wand: schlichte Steinplatte. Galerie (Büste/Standbild außerhalb der Wand): Nische mit Medaillon. */
function sw_eh_karte(array $r, string $cls = '', bool $wand = false): string {
    $rang = (int) $r['rang'];
    $fr = (int) $r['fraktion'] ? 'horde' : 'ally';
    $url = esc_attr(sw_eh_url(['tafel' => (int) $r['id']]));
    $zeit = sw_eh_monat((int) $r['dienst_bis']);
    if ($wand || $rang < 2) {
        return '<a class="eh-platte eh-' . $fr . ($rang >= 2 ? ' eh-platte-ehre' : '') . ($cls !== '' ? ' ' . $cls : '') . '" href="' . $url . '">'
            . '<span class="eh-platte-name eh-kl-' . (int) $r['klasse'] . '">' . esc_html($r['name']) . '</span>'
            . '<span class="eh-platte-meta">' . esc_html(sw_eh_meta($r)) . '</span>'
            . '<span class="eh-platte-zeit">' . esc_html($zeit . ($rang >= 2 ? ', ' . SW_EH_RANG[$rang] : '') . ((int) $r['zurueck'] ? ', kehrte zurück' : '')) . '</span></a>';
    }
    return '<a class="eh-nische eh-' . $fr . ($rang >= 3 ? ' eh-nische-gold' : '') . ($cls !== '' ? ' ' . $cls : '') . '" href="' . $url . '">' . sw_eh_medaillon($r)
        . '<span class="eh-nische-name">' . esc_html($r['name']) . '</span>'
        . '<span class="eh-nische-meta">' . esc_html(sw_eh_meta($r)) . '</span>'
        . '<span class="eh-nische-zeit">' . esc_html(($rang >= 3 ? 'Standbild, ' : '') . $zeit) . '</span></a>';
}

/** Standbild im Mittelgang: hohe Stele mit eingemeißeltem Namen. */
function sw_eh_statue(array $r, string $kicker): string {
    $fr = (int) $r['fraktion'] ? 'horde' : 'ally';
    return '<a class="eh-stele eh-' . $fr . '" href="' . esc_attr(sw_eh_url(['tafel' => (int) $r['id']])) . '">' . sw_eh_medaillon($r, 'g')
        . '<span class="eh-stele-name">' . esc_html($r['name']) . '</span>'
        . '<span class="eh-stele-meta">' . esc_html(sw_eh_meta($r)) . '</span>'
        . '<span class="eh-stele-inschrift">„' . esc_html(sw_eh_inschrift($r)) . '“</span>'
        . '<span class="eh-stele-fuss">' . esc_html($kicker) . '</span></a>';
}

function sw_eh_reiter(string $aktiv): string {
    $r = [['ruhestand', 'Ruheständler', true], ['helden', 'Helden', true], ['abenteurer', 'Abenteurer', true], ['zeitalter', 'Zeitalter', true]];
    $h = '<nav class="eh-reiter" aria-label="Flügel der Ehrenhalle">';
    foreach ($r as [$slug, $name, $da]) {
        if (!$da) {
            $h .= '<span class="eh-reiter-bald" title="Dieser Flügel wird gerade errichtet">' . esc_html($name) . ' <small>bald</small></span>';
            continue;
        }
        $h .= '<a href="' . esc_attr(sw_eh_url($slug === 'ruhestand' ? [] : ['fluegel' => $slug])) . '"' . ($slug === $aktiv ? ' aria-current="page"' : '') . '>' . esc_html($name) . '</a>';
    }
    return $h . '</nav>';
}

function sw_eh_render(array $q): string {
    global $wpdb;
    $t = sw_eh_t();
    $h = '<div class="sw-ehre sw-eh">';
    $st = $wpdb->get_row("SELECT COUNT(*) AS alle, SUM(rang = 2) AS buesten, SUM(rang = 3) AS statuen, SUM(zurueck > 0) AS zurueck,
        COUNT(DISTINCT zeitalter, welt) AS zeitalter FROM $t WHERE art = 'ruhestand' AND sichtbar = 1", ARRAY_A) ?: [];
    $welt = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
    $helden = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . sw_eh_t('held') . ' WHERE welt = %d AND ruhestand = 0', $welt));
    $abenteurer = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . sw_eh_t('abenteurer'));
    if (!(int) ($st['alle'] ?? 0) && !$helden && !$abenteurer) {
        $h .= '<p class="sw-lead">In dieser Halle ehrt Silberwacht alle, die ihren Weg zu Ende gegangen sind. Die Halle vergisst nicht, auch nicht über Zeitalter und Neuanfänge hinweg.</p>';
        $h .= function_exists('sw_leer') ? sw_leer('ehrenhalle') : '<p class="sw-notice">Noch ist kein Name in Stein gemeißelt.</p>';
        return $h . '</div>';
    }
    $zahl = fn(int $n, string $eins, string $viele) => '<span><b>' . sw_eh_zahl($n) . '</b> ' . esc_html($n === 1 ? $eins : $viele) . '</span>';
    $h .= '<header class="eh-kopf"><p class="eh-leitsatz">Wer seinen Weg zu Ende gegangen ist, bekommt hier einen Platz in Stein. '
        . 'Die Halle vergisst niemanden, auch nicht über Zeitalter und Neuanfänge hinweg.</p>'
        . '<p class="eh-zahlen">' . $zahl((int) $st['alle'], 'Ruheständler', 'Ruheständler') . $zahl((int) $st['buesten'] + (int) $st['statuen'], 'Büste oder Standbild', 'Büsten und Standbilder')
        . $zahl($helden, 'Held', 'Helden') . $zahl($abenteurer, 'Abenteurer', 'Abenteurer') . '</p></header>';
    $fl = in_array($q['fluegel'], ['zeitalter', 'helden', 'abenteurer'], true) ? $q['fluegel'] : 'ruhestand';
    $h .= sw_eh_reiter($fl);
    if ($fl === 'abenteurer') return $h . sw_eh_abenteurer_fluegel($q) . '</div>';
    if ($fl === 'zeitalter') return $h . sw_eh_zeitalter() . '</div>';
    if ($fl === 'helden') return $h . sw_eh_helden($q, $welt) . '</div>';
    if (!(int) ($st['alle'] ?? 0)) return $h . (function_exists('sw_leer') ? sw_leer('ehrenhalle') : '<p class="sw-notice">Noch ist kein Name in Stein gemeißelt.</p>') . '</div>';

    // Mittelgang: Standbilder (letzter vergebener Monat) und Anwärter des laufenden Monats je Fraktion
    $monat = (new DateTime('first day of this month 00:00', wp_timezone()))->getTimestamp();
    $gang = '';
    foreach ([0 => 'Allianz', 1 => 'Horde'] as $f => $fname) {
        $s = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 AND rang = 3 AND fraktion = %d ORDER BY dienst_bis DESC LIMIT 1", $f), ARRAY_A);
        $a = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 AND fraktion = %d AND dienst_bis >= %d ORDER BY punkte DESC, dienst_bis LIMIT 1", $f, $monat), ARRAY_A);
        $col = '<div class="eh-gang-seite eh-gang-' . ($f ? 'horde' : 'ally') . '"><h3 class="eh-fahne">' . esc_html($fname) . '</h3>';
        $col .= $s ? sw_eh_statue($s, 'Standbild für ' . sw_eh_monat((int) $s['dienst_bis']))
            : '<div class="eh-stele eh-stele-leer"><span class="eh-stele-name">Der Sockel wartet</span><span class="eh-stele-fuss">Das erste Standbild steht nach dem ersten vollen Monat.</span></div>';
        if ($a && (!$s || (int) $a['id'] !== (int) $s['id'])) {
            $col .= '<p class="eh-anwaerter">Anwärter für ' . esc_html(SW_EH_MONATE[(int) wp_date('n')]) . ': <a href="' . esc_attr(sw_eh_url(['tafel' => (int) $a['id']])) . '">'
                . esc_html($a['name']) . '</a> <span class="sw-muted">' . esc_html(sw_eh_meta($a)) . '</span></p>';
        }
        $gang .= $col . '</div>';
    }
    $h .= '<section class="eh-gang eh-saal"><h2>Der Mittelgang</h2><div class="eh-gang-reihe">' . $gang . '</div>'
        . '<p class="sw-muted">Das Standbild eines Monats wird nach dessen Ende aufgestellt.</p></section>';

    // Neueste Büsten
    $b = $wpdb->get_results("SELECT * FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 AND rang >= 2 ORDER BY dienst_bis DESC, id DESC LIMIT 8", ARRAY_A);
    if ($b) {
        $h .= '<section class="eh-saal"><h2>Die Galerie der Büsten</h2><div class="eh-galerie">' . implode('', array_map('sw_eh_karte', $b)) . '</div>'
            . '<p class="eh-mehr-zeile"><a class="eh-mehr" href="' . esc_attr(sw_eh_url(['ehre' => 1])) . '#wand">Alle Büsten und Standbilder an der Wand zeigen</a></p></section>';
    }

    // Wand der Tafeln mit Filter
    $wo = ["art = 'ruhestand'", 'sichtbar = 1'];
    if ($q['fraktion'] === 'allianz') $wo[] = 'fraktion = 0';
    if ($q['fraktion'] === 'horde') $wo[] = 'fraktion = 1';
    if ($q['klasse'] && isset(SW_P_CLASS[$q['klasse']])) $wo[] = 'klasse = ' . (int) $q['klasse'];
    if ($q['zeitalter'] !== '') $wo[] = $wpdb->prepare('zeitalter = %s', $q['zeitalter']);
    if ($q['q'] !== '') $wo[] = $wpdb->prepare('name LIKE %s', '%' . $wpdb->esc_like($q['q']) . '%');
    if ($q['ehre']) $wo[] = 'rang >= 2';
    $where = implode(' AND ', $wo);
    $gesamt = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE $where");
    $seiten = max(1, (int) ceil($gesamt / SW_EH_PRO_SEITE));
    $seite = min($q['seite'], $seiten);
    $rows = $wpdb->get_results("SELECT * FROM $t WHERE $where ORDER BY dienst_bis DESC, id DESC LIMIT " . SW_EH_PRO_SEITE . ' OFFSET ' . (($seite - 1) * SW_EH_PRO_SEITE), ARRAY_A);

    $h .= '<section id="wand" class="eh-saal"><h2>Die Wand der Tafeln</h2>';
    $h .= '<form class="eh-filter" method="get" action="/ehrenhalle/#wand">'
        . '<label><span>Name</span><input type="search" name="q" value="' . esc_attr($q['q']) . '" placeholder="Name suchen"></label>'
        . '<label><span>Fraktion</span><select name="fraktion"><option value="">alle</option>'
        . '<option value="allianz"' . selected($q['fraktion'], 'allianz', false) . '>Allianz</option>'
        . '<option value="horde"' . selected($q['fraktion'], 'horde', false) . '>Horde</option></select></label>'
        . '<label><span>Klasse</span><select name="klasse"><option value="">alle</option>';
    foreach (SW_P_CLASS as $k => [$kn]) $h .= '<option value="' . $k . '"' . selected($q['klasse'], $k, false) . '>' . esc_html($kn) . '</option>';
    $h .= '</select></label>';
    $za = $wpdb->get_col("SELECT zeitalter FROM $t WHERE art = 'ruhestand' AND zeitalter <> '' GROUP BY zeitalter ORDER BY MIN(dienst_bis)");
    if (count($za) > 1) {
        $h .= '<label><span>Zeitalter</span><select name="zeitalter"><option value="">alle</option>';
        foreach ($za as $z) $h .= '<option' . selected($q['zeitalter'], $z, false) . '>' . esc_html($z) . '</option>';
        $h .= '</select></label>';
    }
    $h .= '<label class="eh-nur"><input type="checkbox" name="ehre" value="1"' . checked($q['ehre'], 1, false) . '> nur Büsten und Standbilder</label>'
        . '<button type="submit">Zeigen</button></form>';
    if ($rows) {
        $h .= '<p class="sw-muted eh-anzahl">' . sw_eh_zahl($gesamt) . ($gesamt === 1 ? ' Tafel' : ' Tafeln') . ', die jüngsten zuerst.</p>';
        $h .= '<div class="eh-platten">' . implode('', array_map(fn($r) => sw_eh_karte($r, '', true), $rows)) . '</div>';
        if ($seiten > 1) {
            $h .= '<nav class="eh-seiten" aria-label="Seiten">';
            $basis = ['fraktion' => $q['fraktion'], 'klasse' => $q['klasse'], 'zeitalter' => $q['zeitalter'], 'q' => $q['q'], 'ehre' => $q['ehre']];
            if ($seite > 1) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite - 1])) . '#wand">← neuere</a>';
            $h .= '<span>Seite ' . $seite . ' von ' . $seiten . '</span>';
            if ($seite < $seiten) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite + 1])) . '#wand">ältere →</a>';
            $h .= '</nav>';
        }
    } else {
        $h .= '<p class="sw-muted">Keine Tafel passt zu dieser Suche.</p>';
    }
    return $h . '</section><p class="sw-muted sw-gd-foot">Hier stehen Bots, die in den Ruhestand gegangen sind. Die echten Abenteurer bekommen einen eigenen Flügel.</p></div>';
}

function sw_eh_zeitalter(): string {
    global $wpdb;
    $t = sw_eh_t();
    $za = $wpdb->get_results("SELECT zeitalter, welt, MIN(dienst_bis) AS von, MAX(dienst_bis) AS bis, COUNT(*) AS n, SUM(rang = 2) AS b, SUM(rang = 3) AS s
        FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 GROUP BY zeitalter, welt ORDER BY MIN(dienst_bis) DESC", ARRAY_A);
    $aktuelleWelt = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    $h = '<section class="eh-saal"><h2>Der Saal der Zeitalter</h2><p>Jedes Zeitalter und jeder Neuanfang der Welt bekommt hier eine eigene Ehrenwand. '
        . 'Was hier steht, bleibt, auch wenn die Welt neu beginnt.</p>';
    foreach ($za as $z) {
        $top = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE art = 'ruhestand' AND sichtbar = 1 AND zeitalter = %s AND welt = %d ORDER BY rang DESC, punkte DESC LIMIT 6",
            $z['zeitalter'], (int) $z['welt']), ARRAY_A);
        $titel = ($z['zeitalter'] ?: 'Unbekanntes Zeitalter') . ' · ' . wp_date('Y', (int) $z['von']);
        $h .= '<article class="eh-wand"><header><h3>' . esc_html($titel) . ((int) $z['welt'] === $aktuelleWelt ? ' <small>heute</small>' : '') . '</h3>'
            . '<p class="sw-muted">' . esc_html(sw_eh_datum((int) $z['von'])) . ' bis ' . esc_html(sw_eh_datum((int) $z['bis'])) . ' · '
            . sw_eh_zahl((int) $z['n']) . ' Tafeln, ' . sw_eh_zahl((int) $z['b']) . ' Büsten, ' . sw_eh_zahl((int) $z['s']) . ' Standbilder</p></header>'
            . '<div class="eh-galerie">' . implode('', array_map('sw_eh_karte', $top)) . '</div>'
            . '<p><a href="' . esc_attr(sw_eh_url(['zeitalter' => $z['zeitalter']])) . '#wand">Alle Tafeln dieses Zeitalters →</a></p></article>';
    }
    return $h . '</section>';
}

function sw_eh_detail(int $id): string {
    global $wpdb;
    $back = '<p class="gd-akte-back"><a href="/ehrenhalle/">← Zurück in die Ehrenhalle</a></p>';
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t() . ' WHERE id = %d AND sichtbar = 1', $id), ARRAY_A);
    if (!$r) return '<div class="sw-ehre sw-eh">' . $back . '<p class="sw-notice">Diese Tafel gibt es nicht.</p></div>';
    $rang = (int) $r['rang'];
    $fr = (int) $r['fraktion'] ? 'Horde' : 'Allianz';
    $h = '<div class="sw-ehre sw-eh eh-detail eh-rang-' . $rang . ' eh-' . ((int) $r['fraktion'] ? 'horde' : 'ally') . '">' . $back;
    $kicker = [1 => 'Ehrentafel', 2 => 'Büste in der Galerie', 3 => 'Standbild im Mittelgang · ' . SW_EH_MONATE[(int) wp_date('n', (int) $r['dienst_bis'])] . ' ' . wp_date('Y', (int) $r['dienst_bis'])][$rang] ?? 'Ehrentafel';
    $h .= '<header class="eh-detail-kopf">' . sw_eh_medaillon($r, 'g')
        . '<div><p class="eh-kicker">' . esc_html($kicker) . '</p><h2>' . esc_html($r['name']) . '</h2>'
        . '<p class="eh-meta">' . esc_html(sw_eh_meta($r)) . ' · ' . esc_html($fr) . ($r['gilde'] !== '' ? ' · &lt;' . esc_html($r['gilde']) . '&gt;' : '') . '</p>'
        . '<p class="eh-inschrift">„' . esc_html(sw_eh_inschrift($r)) . '“</p></div></header>';

    $h .= '<div class="sw-gd-cols"><section><h3>Verdienste</h3><ul class="eh-verdienste">';
    foreach (sw_eh_verdienste_text($r, false) as $s) $h .= '<li>' . esc_html($s) . '</li>';
    $h .= '</ul>';
    if ($tt = sw_eh_tafel_titel($r)) {
        $h .= '<h3>Ehrentitel</h3><ul class="eh-titelliste">';
        foreach ($tt as [$ti, $zu, $se]) $h .= '<li><strong>' . esc_html($ti) . '</strong><span>' . esc_html($zu) . ' · ' . esc_html(sw_eh_datum((int) $se)) . '</span></li>';
        $h .= '</ul>';
    }
    $h .= '</section><section><h3>Lebensweg</h3><ol class="eh-weg">'
        . '<li><strong>' . esc_html(sw_eh_datum((int) $r['dienst_von'])) . '</strong> Erster Schritt in die Welt</li>'
        . '<li><strong>' . esc_html(sw_eh_datum((int) $r['dienst_bis'])) . '</strong> Ruhestand auf Stufe ' . (int) $r['stufe']
        . ($r['zeitalter'] !== '' ? ', im Zeitalter ' . esc_html($r['zeitalter']) . ($r['kapitel'] !== '' ? ' (' . esc_html($r['kapitel']) . ')' : '') : '') . '</li>';
    if ((int) $r['zurueck']) $h .= '<li><strong>' . esc_html(sw_eh_datum((int) $r['zurueck'])) . '</strong> Kehrte aus dem Ruhestand zurück</li>';
    $h .= '</ol>';
    // Steckbrief nur, solange es den Bot in dieser Welt noch gibt (nach einer Stunde null gehört der Name vielleicht einem anderen)
    if (function_exists('sw_weltbeginn') && (int) $r['welt'] === sw_weltbeginn() && sw_sw_on('steckbriefe') && function_exists('sw_sb_url')) {
        $h .= '<p><a href="' . esc_url(sw_sb_url((string) $r['name'])) . '">Zum Steckbrief →</a></p>';
    }
    $h .= '</section></div>';
    if ($rang >= 2 && trim((string) $r['abschied']) !== '') {   // SW-351: Worte des Hüter-Spielers
        $h .= '<section class="eh-abschied"><h3>Abschiedsworte</h3><blockquote><p>' . esc_html((string) $r['abschied']) . '</p>'
            . '<footer>der Spieler hinter ' . esc_html($r['name']) . '</footer></blockquote></section>';
    }
    if (trim((string) $r['geschichte']) !== '') {
        $h .= '<section class="eh-geschichte"><h3>Lebensgeschichte</h3>' . wpautop(esc_html((string) $r['geschichte'])) . '</section>';
    }
    $weitere = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . sw_eh_t() . ' WHERE art = %s AND guid = %d AND welt = %d AND id <> %d AND sichtbar = 1 ORDER BY dienst_bis',
        $r['art'], (int) $r['guid'], (int) $r['welt'], $id), ARRAY_A);
    if ($rang >= 2) $h .= '<!--eh-gaestebuch-->';   // live eingesetzt, nicht im Zwischenspeicher
    if ($weitere) $h .= '<section><h3>Weitere Dienstzeiten</h3><div class="eh-platten">' . implode('', array_map('sw_eh_karte', $weitere)) . '</div></section>';
    return $h . $back . '</div>';
}

// ---------------------------------------------------------------- Flügel der Helden (SW-349)
function sw_eh_banner(array $r, array $titel): string {
    $fr = (int) $r['fraktion'] ? 'horde' : 'ally';
    $zeige = array_slice(array_reverse($titel), 0, 3);   // die jüngsten zuerst
    $h = '<a class="eh-banner eh-' . $fr . '" href="' . esc_attr(sw_eh_url(['held' => (int) $r['guid']])) . '">'
        . '<span class="eh-fahnenwappen" role="img" aria-label="' . ($fr === 'horde' ? 'Wappen der Horde' : 'Wappen der Allianz') . '"><span class="eh-volk"><img src="' . esc_attr(sw_eh_bild($r, 'thumbnail')) . '" alt="" loading="lazy" width="36" height="36"></span></span>'
        . '<span class="eh-name eh-kl-' . (int) $r['klasse'] . '">' . esc_html($r['name']) . '</span>'
        . '<span class="eh-meta">' . esc_html(sw_eh_meta($r)) . '</span><span class="eh-banner-titel">';
    foreach ($zeige as [$ti]) $h .= '<span>' . esc_html($ti) . '</span>';
    $h .= '</span>';
    if (count($titel) > 3) $h .= '<span class="eh-banner-mehr">und ' . (count($titel) - 3) . ' ' . (count($titel) - 3 === 1 ? 'weiterer Titel' : 'weitere Titel') . '</span>';
    return $h . '</a>';
}

function sw_eh_helden(array $q, int $welt): string {
    global $wpdb;
    $th = sw_eh_t('held');
    $tt = sw_eh_t('titel');
    $h = '<section class="eh-helden-kopf"><h2>Der Flügel der Helden</h2><p class="eh-fluegel-lead">Hier hängen die Banner der Bots, die noch unterwegs sind und sich einen Ehrentitel verdient haben. '
        . 'Die Titel vergibt die Halle selbst, aus dem, was in der Welt wirklich geschehen ist. Ein Titel wird nie aberkannt. Wer in den Ruhestand geht, nimmt seine Titel mit auf die Tafel.</p>';
    $n = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT SUBSTRING_INDEX(t.schluessel, ':', 1) AS art, COUNT(DISTINCT t.guid) AS n FROM $tt t
            JOIN $th h ON h.welt = t.welt AND h.guid = t.guid AND h.ruhestand = 0 WHERE t.welt = %d GROUP BY art", $welt), ARRAY_A) as $r) $n[$r['art']] = (int) $r['n'];
    if (!$n) return $h . '<p class="sw-notice">Noch hat sich in dieser Welt kein Held einen Ehrentitel verdient. Die Banner warten.</p></section>';
    $h .= '<ul class="eh-titelarten">';
    foreach (SW_EH_TITEL_ART as $art => [$name, $wie]) {
        $k = $n[$art] ?? 0;
        if ($art === 'verteidiger' && !$k && !(!function_exists('sw_system_an') || sw_system_an('belagerung'))) continue;   // SW-2
        $an = $q['art'] === $art;
        $h .= '<li><a href="' . esc_attr(sw_eh_url(['fluegel' => 'helden'] + ($an ? [] : ['art' => $art]))) . '#banner"' . ($an ? ' aria-current="true"' : '') . ($k ? '' : ' class="eh-leer"') . '>'
            . '<strong>' . esc_html($name) . '</strong><span>' . esc_html($wie) . '</span><em>' . ($k ? sw_eh_zahl($k) . ($k === 1 ? ' Held' : ' Helden') : 'noch niemand') . '</em></a></li>';
    }
    $h .= '</ul></section>';

    // Jüngst verliehen
    $neu = $wpdb->get_results($wpdb->prepare("SELECT t.titel, t.zusatz, t.seit, h.* FROM $tt t JOIN $th h ON h.welt = t.welt AND h.guid = t.guid AND h.ruhestand = 0
        WHERE t.welt = %d ORDER BY t.seit DESC, t.id DESC LIMIT 6", $welt), ARRAY_A);
    if ($neu) {
        $h .= '<section><h2>Jüngst verliehen</h2><ul class="eh-verliehen">';
        foreach ($neu as $r) {
            $h .= '<li><time>' . esc_html(sw_eh_datum((int) $r['seit'])) . '</time><span><a class="eh-kl-' . (int) $r['klasse'] . '" href="' . esc_attr(sw_eh_url(['held' => (int) $r['guid']])) . '">' . esc_html($r['name'])
                . '</a> trägt nun den Titel <strong>' . esc_html($r['titel']) . '</strong>: ' . esc_html($r['zusatz']) . '.</span></li>';
        }
        $h .= '</ul></section>';
    }

    // Die Banner mit Filter
    $wo = [$wpdb->prepare('welt = %d', $welt), 'ruhestand = 0'];
    if ($q['fraktion'] === 'allianz') $wo[] = 'fraktion = 0';
    if ($q['fraktion'] === 'horde') $wo[] = 'fraktion = 1';
    if ($q['klasse'] && isset(SW_P_CLASS[$q['klasse']])) $wo[] = 'klasse = ' . (int) $q['klasse'];
    if ($q['q'] !== '') $wo[] = $wpdb->prepare('name LIKE %s', '%' . $wpdb->esc_like($q['q']) . '%');
    if ($q['art'] !== '') $wo[] = $wpdb->prepare("guid IN (SELECT guid FROM $tt WHERE welt = %d AND schluessel LIKE %s)", $welt, $wpdb->esc_like($q['art']) . '%');
    $where = implode(' AND ', $wo);
    $gesamt = (int) $wpdb->get_var("SELECT COUNT(*) FROM $th WHERE $where");
    $seiten = max(1, (int) ceil($gesamt / SW_EH_PRO_SEITE));
    $seite = min($q['seite'], $seiten);
    $rows = $wpdb->get_results("SELECT * FROM $th WHERE $where ORDER BY titel_n DESC, zuletzt DESC, guid LIMIT " . SW_EH_PRO_SEITE . ' OFFSET ' . (($seite - 1) * SW_EH_PRO_SEITE), ARRAY_A);

    $h .= '<section id="banner"><h2>Die Banner</h2><form class="eh-filter" method="get" action="/ehrenhalle/#banner"><input type="hidden" name="fluegel" value="helden">'
        . '<label><span>Name</span><input type="search" name="q" value="' . esc_attr($q['q']) . '" placeholder="Name suchen"></label>'
        . '<label><span>Fraktion</span><select name="fraktion"><option value="">alle</option>'
        . '<option value="allianz"' . selected($q['fraktion'], 'allianz', false) . '>Allianz</option>'
        . '<option value="horde"' . selected($q['fraktion'], 'horde', false) . '>Horde</option></select></label>'
        . '<label><span>Klasse</span><select name="klasse"><option value="">alle</option>';
    foreach (SW_P_CLASS as $k => [$kn]) $h .= '<option value="' . $k . '"' . selected($q['klasse'], $k, false) . '>' . esc_html($kn) . '</option>';
    $h .= '</select></label><label><span>Ehrentitel</span><select name="art"><option value="">alle</option>';
    foreach (SW_EH_TITEL_ART as $art => [$name]) if ($art !== 'verteidiger' || (!function_exists('sw_system_an') || sw_system_an('belagerung'))) $h .= '<option value="' . esc_attr($art) . '"' . selected($q['art'], $art, false) . '>' . esc_html($name) . '</option>';
    $h .= '</select></label><button type="submit">Zeigen</button></form>';
    if ($rows) {
        $tit = sw_eh_titel_von(array_column($rows, 'guid'), $welt);
        $h .= '<p class="sw-muted eh-anzahl">' . sw_eh_zahl($gesamt) . ($gesamt === 1 ? ' Held' : ' Helden') . ', die mit den meisten Titeln zuerst.</p><div class="eh-raster eh-raster-banner">';
        foreach ($rows as $r) $h .= sw_eh_banner($r, $tit[(int) $r['guid']] ?? []);
        $h .= '</div>';
        if ($seiten > 1) {
            $basis = ['fluegel' => 'helden', 'fraktion' => $q['fraktion'], 'klasse' => $q['klasse'], 'q' => $q['q'], 'art' => $q['art']];
            $h .= '<nav class="eh-seiten" aria-label="Seiten">';
            if ($seite > 1) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite - 1])) . '#banner">← vorige</a>';
            $h .= '<span>Seite ' . $seite . ' von ' . $seiten . '</span>';
            if ($seite < $seiten) $h .= '<a href="' . esc_attr(sw_eh_url($basis + ['seite' => $seite + 1])) . '#banner">nächste →</a>';
            $h .= '</nav>';
        }
    } else {
        $h .= '<p class="sw-muted">Kein Held passt zu dieser Suche.</p>';
    }
    return $h . '</section><p class="sw-muted sw-gd-foot">Die Titel werden jede Stunde aus den Spieldaten dieser Welt vergeben. Nach einer Stunde null beginnt der Flügel neu; '
        . 'wer bis dahin in den Ruhestand ging, behält seine Titel auf der Tafel.</p>';
}

function sw_eh_held_detail(int $guid): string {
    global $wpdb;
    $back = '<p class="gd-akte-back"><a href="' . esc_attr(sw_eh_url(['fluegel' => 'helden'])) . '">← Zurück zu den Helden</a></p>';
    $welt = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_eh_t('held') . ' WHERE welt = %d AND guid = %d', $welt, $guid), ARRAY_A);
    if ($r && (int) $r['ruhestand']) {
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . sw_eh_t() . " WHERE art = 'ruhestand' AND guid = %d AND welt = %d AND sichtbar = 1 ORDER BY dienst_bis DESC LIMIT 1", $guid, $welt));
        if ($id) return '<div class="sw-ehre sw-eh">' . $back . '<p class="sw-notice">' . esc_html($r['name']) . ' ist in den Ruhestand gegangen und hat die Ehrentitel mitgenommen. '
            . '<a href="' . esc_attr(sw_eh_url(['tafel' => $id])) . '">Zur Ehrentafel →</a></p></div>';
    }
    if (!$r) return '<div class="sw-ehre sw-eh">' . $back . '<p class="sw-notice">Dieses Banner gibt es nicht.</p></div>';
    $fr = (int) $r['fraktion'] ? 'Horde' : 'Allianz';
    $h = '<div class="sw-ehre sw-eh eh-detail eh-held eh-' . ((int) $r['fraktion'] ? 'horde' : 'ally') . '">' . $back;
    $h .= '<header class="eh-detail-kopf">' . sw_eh_medaillon($r, 'g')
        . '<div><p class="eh-kicker">Banner im Flügel der Helden</p><h2>' . esc_html($r['name']) . '</h2>'
        . '<p class="eh-meta">' . esc_html(sw_eh_meta($r)) . ' · ' . esc_html($fr) . ($r['gilde'] !== '' ? ' · &lt;' . esc_html($r['gilde']) . '&gt;' : '') . '</p>'
        . '<p class="eh-inschrift">Noch unterwegs, ' . ((int) $r['titel_n'] === 1 ? 'mit einem Ehrentitel' : 'mit ' . sw_eh_zahl((int) $r['titel_n']) . ' Ehrentiteln') . '.</p></div></header>';
    $h .= '<section><h3>Ehrentitel</h3><ul class="eh-titelliste">';
    foreach (sw_eh_titel_von([$guid], $welt)[$guid] ?? [] as [$ti, $zu, $se]) {
        $h .= '<li><strong>' . esc_html($ti) . '</strong><span>' . esc_html($zu) . ' · ' . esc_html(sw_eh_datum((int) $se)) . '</span></li>';
    }
    $h .= '</ul><p class="sw-muted">Ein Ehrentitel wird nie aberkannt. Geht dieser Held in den Ruhestand, wandern die Titel mit auf die Tafel.</p>';
    if (sw_sw_on('steckbriefe') && function_exists('sw_sb_url')) $h .= '<p><a href="' . esc_url(sw_sb_url((string) $r['name'])) . '">Zum Steckbrief →</a></p>';
    return $h . '</section>' . $back . '</div>';
}
