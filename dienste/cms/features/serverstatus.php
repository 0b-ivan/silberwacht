<?php
/*
 * Silberwacht – Serverstatus mit Verlauf ([sw_serverstatus], Seite /serverstatus/).
 * Je Realm aus acore_auth.realmlist: erreichbar ja/nein (fsockopen, 60 s gecacht), Laufzeit seit dem Start und Höchststand
 * (acore_auth.uptime), aktuell online: Bots und echte Spieler (nur Anzahl). Verlauf: eigener Sampler alle 5 Minuten
 * in {prefix}sw_ss_samples (30 Tage), Diagramme 24 h / 7 Tage als selbst gezeichnetes SVG, Neustarts der letzten Tage.
 * Dazu: Server-Takt (Update-Zeitdifferenz aus `.server info` per SOAP, Median/95 %/Max der letzten 500 Takte) je Messung,
 * Soll-Kurve der Bots aus dem Tagesablauf (playerbots-Patch 0009) und Absturz-Erkennung über acore_auth.uptime.ShutdownType.
 */
defined('ABSPATH') || exit;

/** Höchststufe des laufenden Zeitalters (features/_widgets.php: sw_wg_phase), sonst 80. */
function sw_ss_cap(): int {
    $m = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 0) : 0;
    return $m > 0 ? $m : 80;
}

const SW_SS_DB_VER = '3';
// Fraktion je Volk (Allianz: Mensch, Zwerg, Nachtelf, Gnom, Draenei; Horde: Orc, Untoter, Tauren, Troll, Blutelf)
const SW_SS_ALLIANZ = '1,3,4,7,11';
const SW_SS_HORDE = '2,5,6,8,10';
// offene Welt; alles andere zählt als Dungeon/Schlachtfeld/Arena
const SW_SS_WELT_MAPS = '0,1,530,571,609';
const SW_SS_KEEP_DAYS = 30;
// Realm-ID => Charakter-Datenbank (nur bekannte; Realm 1 nutzt die Standard-DB aus sw_lm_db_names())
const SW_SS_CHAR_DB = [1 => ''];
// Seit dem Umzug auf Proxmox (wow-01) zählt der Server; ältere Zeilen (Mac-Testbetrieb) bleiben in den Tabellen, werden hier aber ignoriert
const SW_SS_SEIT = '2026-11-08 21:20';
function sw_ss_seit(): int {
    static $t = null;
    return $t ??= (new DateTimeImmutable(SW_SS_SEIT, wp_timezone()))->getTimestamp();
}
/** Zeitfenster-Beginn: vor $sec Sekunden, frühestens ab dem Umzug. */
function sw_ss_ab(int $sec): int {
    return max(time() - $sec, sw_ss_seit());
}
// Abstand, in dem der Worldserver acore_auth.uptime fortschreibt (worldserver.conf UpdateUptimeInterval = 10 min)
const SW_SS_UPTIME_STEP = 600;
const SW_SS_SCHLEIFE = 900;     // SW-362: Fehlstart so kurz nach einem unsauberen Ende gehört zum selben Vorfall (Startschleife)
// Realm, dessen Server-Takt per SOAP (acore-cms-Einstellungen) gemessen wird
const SW_SS_SOAP_REALM = 1;
// Spiegel von overrides/pb/playerbots.conf (Playerbots.MinRandomBots/MaxRandomBots/DailyPopulation.*) – bei Änderung dort hier nachziehen.
// min/max sind nur der Grundwert: Was in der Verwaltung eingestellt ist (Bots.Min/Bots.Max, SW-203), geht vor – siehe sw_ss_soll_grenzen().
// Weekday/Weekend: je 24 Werte = % von Max für 0 … 23 Uhr (Serverzeit Europe/Berlin), dazwischen linear übergeblendet.
const SW_SS_SOLL = [
    'realm' => 1, 'min' => 100, 'max' => 1000,
    'ab' => '2026-11-09 00:40', // seit diesem Start läuft der Tagesablauf; davor keine Soll-Linie
    'weekday' => [40, 28, 20, 15, 12, 12, 16, 22, 28, 32, 35, 38, 44, 45, 45, 50, 62, 82, 100, 100, 94, 84, 70, 55],
    'weekend' => [55, 42, 30, 20, 15, 12, 14, 18, 26, 36, 46, 55, 62, 66, 70, 76, 84, 94, 100, 100, 96, 90, 80, 68],
];

function sw_ss_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_ss_samples';
}

function sw_ss_install(): void {
    if (get_option('sw_ss_db_ver') === SW_SS_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = sw_ss_table();
    dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts int(10) unsigned NOT NULL,
  realm tinyint(3) unsigned NOT NULL,
  up tinyint(1) unsigned NOT NULL DEFAULT 0,
  bots_online int(10) unsigned NULL,
  spieler_online int(10) unsigned NULL,
  takt_med smallint(5) unsigned NULL,
  takt_p95 smallint(5) unsigned NULL,
  takt_max smallint(5) unsigned NULL,
  allianz int(10) unsigned NULL,
  horde int(10) unsigned NULL,
  auktionen int(10) unsigned NULL,
  PRIMARY KEY  (id),
  KEY realm_ts (realm,ts),
  KEY ts (ts)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_ss_db_ver', SW_SS_DB_VER, false);
}

add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_ss_sample')) wp_schedule_event(time() + 120, 'sw_5min', 'sw_ss_sample');
});
add_action('sw_ss_sample', 'sw_ss_sample');

add_action('wp_enqueue_scripts', function () {
    if (is_page('serverstatus') && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-zahlen', sw_sw_asset('zahlen.css'), [], null);
        wp_enqueue_script('sw-serverstatus', sw_sw_asset('serverstatus.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
        if (function_exists('sw_wg_assets')) sw_wg_assets();   // Band „Kapitel der Geschichte“ (widgets.css)
    }
});

/*
 * REST: Messreihe für die große Diagramm-Ansicht (öffentlich, nur Summen). GET sw/v1/serverstatus/reihe?von=&bis=&realm=
 * Die Auflösung passt sich dem Zeitraum an (≤ ~400 Punkte): 5 min … 1 Tag. Punkt = [t, up(0..1), bots, spieler, takt_med, takt_p95,
 * takt_max, allianz, horde, auktionen]; dazu die Soll-Kurve der Bots und die Server-Starts im Zeitraum.
 */
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/serverstatus/reihe', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_ss_rest_reihe']);
});

function sw_ss_rest_reihe(WP_REST_Request $req) {
    $res = new WP_REST_Response(sw_ss_reihe((int) ($req['von'] ?: 0), (int) ($req['bis'] ?: 0), max(1, (int) ($req['realm'] ?: 1))));
    $res->header('Cache-Control', 'public, max-age=60');
    return $res;
}

/**
 * Messreihe für die Diagramme (REST und eingebettet in die Seite, SW-325). Punkt = [t, up(0..1), bots, spieler, takt_med, takt_p95,
 * takt_max, allianz, horde, auktionen, spieler_max]; spieler_max = höchstens gleichzeitig im Abschnitt (bei 7/30 Tagen aussagekräftiger
 * als der Mittelwert 0,08). Dazu Soll-Kurve der Bots, Server-Starts und Kapitelwechsel (features/boerse.php) im Zeitraum.
 */
function sw_ss_reihe(int $von, int $bis, int $realm = 1): array {
    global $wpdb;
    $now = time();
    $min = max(sw_ss_seit(), $now - SW_SS_KEEP_DAYS * DAY_IN_SECONDS);
    $bis = $bis ?: $now;
    $bis = min($now, max($min + 600, $bis));
    $von = $von ?: $bis - DAY_IN_SECONDS;
    $von = max($min, min($bis - 600, $von));
    $b = 300;
    foreach ([300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400] as $step) {
        $b = $step;
        if (($bis - $von) / $step <= 400) break;
    }
    $t = sw_ss_table();
    $rows = $wpdb->get_results($wpdb->prepare("SELECT FLOOR(ts / %d) * %d AS t, AVG(up) AS up, AVG(CASE WHEN up = 1 THEN bots_online END) AS b,
        AVG(CASE WHEN up = 1 THEN spieler_online END) AS s, AVG(takt_med) AS tm, AVG(takt_p95) AS tp, MAX(takt_max) AS tx,
        AVG(CASE WHEN up = 1 THEN allianz END) AS fa, AVG(CASE WHEN up = 1 THEN horde END) AS fh, AVG(auktionen) AS ah,
        MAX(CASE WHEN up = 1 THEN spieler_online END) AS sx
        FROM $t WHERE realm = %d AND ts >= %d AND ts <= %d GROUP BY t ORDER BY t", $b, $b, $realm, $von - $b, $bis), ARRAY_A);
    $f = fn($v, $d = 1) => $v === null ? null : round((float) $v, $d);
    $pts = [];
    foreach ($rows as $r) {
        $pts[] = [(int) $r['t'] + intdiv($b, 2), $f($r['up'], 3), $f($r['b']), $f($r['s'], 2), $f($r['tm']), $f($r['tp']), $f($r['tx'], 0),
            $f($r['fa']), $f($r['fh']), $f($r['ah'], 0), $f($r['sx'], 0)];
    }
    $kapitel = [];
    if (function_exists('sw_bo_kapitel_marker')) {
        foreach (sw_bo_kapitel_marker() as $k) {
            if ((int) $k['t'] >= $von && (int) $k['t'] <= $bis) $kapitel[] = ['t' => (int) $k['t'], 'stufe' => (string) $k['stufe'], 'text' => (string) $k['text']];
        }
    }
    $soll = [];
    if ($realm === SW_SS_SOLL['realm']) {
        $st = max($b, 600);
        for ($x = $von - $von % $st; $x <= $bis; $x += $st) {
            if ($x >= $von && ($v = sw_ss_soll($x)) !== null) $soll[] = [$x, $v];
        }
    }
    $starts = [];
    $db = sw_ss_db();
    if ($db) {
        $n = sw_ss_names();
        $last = sw_ss_rows($db, "SELECT MAX(starttime) AS m FROM {$n['auth']}.uptime WHERE realmid = $realm");
        $lastStart = (int) ($last[0]['m'] ?? 0);
        foreach (sw_ss_rows($db, "SELECT starttime, uptime, ShutdownType FROM {$n['auth']}.uptime WHERE realmid = $realm AND starttime >= " . max($von, sw_ss_seit())
            . " AND starttime <= $bis ORDER BY starttime") as $u) {
            $ty = (int) $u['ShutdownType'];
            $cur = (int) $u['starttime'] === $lastStart && $ty === 0;
            $starts[] = ['t' => (int) $u['starttime'], 'lief' => (int) $u['uptime'],
                'ende' => $cur ? 'läuft' : ($ty === 1 ? 'heruntergefahren' : ($ty === 2 ? 'neu gestartet' : ($ty === 3 ? 'mit Fehler beendet' : 'unerwartet beendet'))),
                'fehler' => !$cur && ($ty === 0 || $ty === 3)];
        }
        mysqli_close($db);
    }
    return ['von' => $von, 'bis' => $bis, 'min' => $min, 'schritt' => $b, 'punkte' => $pts, 'soll' => $soll, 'starts' => $starts, 'kapitel' => $kapitel];
}

/**
 * Erreichbarkeit je Kalendertag (Europe/Berlin) der letzten $tage Tage, 10 min gemerkt (SW-325) – wie sw_ss_history zeitgewichtet:
 * jeder Messpunkt steht für 5 min, Lücken über 15 min zählen als nicht erreichbar. Dazu je Tag Server-Starts, unerwartete Enden
 * (acore_auth.uptime, ShutdownType 0/3 außer der laufenden Sitzung) und Kapitelwechsel. avail = null: an dem Tag wurde nicht gemessen.
 */
function sw_ss_tage(int $realm, int $tage = 30): array {
    $key = 'sw_ss_tage_' . $realm . '_' . $tage;
    $c = get_transient($key);
    if (is_array($c)) return $c;
    global $wpdb;
    $now = time();
    $heute = (new DateTimeImmutable('@' . $now))->setTimezone(wp_timezone())->setTime(0, 0);
    $g = [];
    for ($i = $tage - 1; $i >= -1; $i--) $g[] = $heute->modify('-' . $i . ' days')->getTimestamp();   // Tagesgrenzen, $g[$tage] = morgen 0 Uhr
    $out = [];
    for ($i = 0; $i < $tage; $i++) $out[$i] = ['t' => $g[$i], 'up' => 0, 'all' => 0, 'starts' => 0, 'fehlstarts' => 0, 'crash' => 0, 'kapitel' => []];
    $tag = function (int $ts) use ($g, $tage): int {
        for ($i = $tage - 1; $i >= 0; $i--) if ($ts >= $g[$i]) return $ts < $g[$i + 1] ? $i : -1;
        return -1;
    };
    $add = function (int $a, int $b, bool $up) use (&$out, $g, $tag) {
        $a = max($a, $g[0]);
        while ($a < $b) {
            $i = $tag($a);
            if ($i < 0) return;
            $e = min($b, $g[$i + 1]);
            $out[$i]['all'] += $e - $a;
            if ($up) $out[$i]['up'] += $e - $a;
            $a = $e;
        }
    };
    $ab = max($g[0], sw_ss_seit());
    $last = null;
    foreach ($wpdb->get_results($wpdb->prepare('SELECT ts, up FROM ' . sw_ss_table() . ' WHERE realm = %d AND ts >= %d ORDER BY ts', $realm, $ab), ARRAY_A) as $r) {
        $ts = (int) $r['ts'];
        if ($last !== null && $ts - $last > 900) $add($last, $ts - 300, false);
        $add($ts - 300, $ts, (bool) (int) $r['up']);
        $last = $ts;
    }
    if ($last !== null && $now - $last > 900) $add($last, $now, false);
    $db = sw_ss_db();
    if ($db) {
        $n = sw_ss_names();
        $rows = sw_ss_rows($db, "SELECT starttime, uptime, ShutdownType FROM {$n['auth']}.uptime WHERE realmid = $realm AND starttime >= " . (int) $ab . ' ORDER BY starttime');
        mysqli_close($db);
        $vorEnde = null;   // Ende der vorigen Sitzung, wenn sie unsauber endete (sonst null)
        foreach ($rows as $k => $u) {
            $st = (int) $u['starttime'];
            $ty = (int) $u['ShutdownType'];
            $laeuft = $k === array_key_last($rows) && $ty === 0;
            $fehler = !$laeuft && ($ty === 0 || $ty === 3);
            // SW-362: Startschleife – ein abgebrochener Start kurz nach einem unsauberen Ende ist derselbe Vorfall,
            // zählt als Fehlstart statt als weiterer Start und weiteres „unerwartet beendet“
            $schleife = $fehler && $vorEnde !== null && (int) $u['uptime'] < 300 && $st - $vorEnde < SW_SS_SCHLEIFE;
            if (($i = $tag($st)) >= 0) $out[$i][$schleife ? 'fehlstarts' : 'starts']++;
            if ($fehler && !$schleife && ($i = $tag($st + (int) $u['uptime'])) >= 0) $out[$i]['crash']++;
            $vorEnde = $fehler ? $st + (int) $u['uptime'] : null;
        }
    }
    if (function_exists('sw_bo_kapitel_marker')) {
        foreach (sw_bo_kapitel_marker() as $m) if (($i = $tag((int) $m['t'])) >= 0) $out[$i]['kapitel'][] = (string) $m['text'];
    }
    foreach ($out as &$o) $o['avail'] = $o['all'] > 0 ? $o['up'] / $o['all'] : null;
    unset($o);
    set_transient($key, $out, 600);
    return $out;
}

/** Kleine Verlaufslinie für die Statuskacheln (24 Std, ohne Achsen): $pts = [[ts, wert|null], …]; $deckel kappt Ausreißer. */
function sw_ss_spark(array $pts, int $from, int $to, string $farbe, ?float $deckel = null, float $boden = 1): string {
    $vals = array_values(array_filter(array_column($pts, 1), fn($v) => $v !== null));
    if (count($vals) < 6) return '';
    // Fehlen am Anfang Messwerte (z. B. Staging ohne Dauerbetrieb), beginnt die Linie beim ersten Messpunkt statt rechts gequetscht
    foreach ($pts as [$t, $v]) if ($v !== null) { $from = max($from, (int) $t); break; }
    $max = max($boden, $deckel !== null ? min($deckel, max($vals)) : max($vals));
    $W = 200; $H = 40;
    $x = fn($t) => round($W * ($t - $from) / max(1, $to - $from), 1);
    $y = fn($v) => round($H - 2 - ($H - 4) * min(1, $v / $max), 1);
    $segs = [];
    $cur = [];
    $prev = null;
    foreach ($pts as [$t, $v]) {
        if ($v === null || ($prev !== null && $t - $prev > 900)) { if ($cur) $segs[] = $cur; $cur = []; }
        if ($v !== null) $cur[] = [$x($t), $y((float) $v)];
        $prev = $t;
    }
    if ($cur) $segs[] = $cur;
    $line = $area = '';
    foreach ($segs as $sg) {
        $d = implode('L', array_map(fn($p) => $p[0] . ',' . $p[1], $sg));
        $line .= 'M' . $d;
        if (count($sg) > 1) $area .= 'M' . $sg[0][0] . ',' . $H . 'L' . $d . 'L' . end($sg)[0] . ',' . $H . 'Z';
    }
    return '<svg class="gst-spark" viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
        . '<path d="' . $area . '" fill="' . esc_attr($farbe) . '" opacity=".16"/>'
        . '<path d="' . $line . '" fill="none" stroke="' . esc_attr($farbe) . '" stroke-width="1.6" vector-effect="non-scaling-stroke" stroke-linejoin="round"/></svg>';
}

function sw_ss_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}

function sw_ss_names(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names()
        : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}

function sw_ss_rows($db, string $sql): array {
    if (function_exists('sw_lm_rows')) return sw_lm_rows($db, $sql);
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}

function sw_ss_realms($db): array {
    $n = sw_ss_names();
    return sw_ss_rows($db, "SELECT id, name, address, localAddress, port FROM {$n['auth']}.realmlist ORDER BY id");
}

/** Ist der Worldserver eines Realms erreichbar? Adressen wie 127.0.0.1 zeigen aus dem Container auf den Host. */
function sw_ss_reach(array $realm): bool {
    $port = (int) $realm['port'];
    if ($port <= 0) return false;
    $hosts = [];
    foreach ([(string) $realm['address'], (string) $realm['localAddress']] as $h) {
        $h = trim($h);
        if ($h === '') continue;
        if (preg_match('/^(127\.|localhost$|::1$|0\.0\.0\.0$)/i', $h)) $h = 'host.docker.internal';
        $hosts[$h] = true;
    }
    if ((int) $realm['id'] === 1) $hosts['world'] = true; // Docker-Name des Worldservers (Rückfall)
    foreach (array_keys($hosts) as $h) {
        $f = @fsockopen($h, $port, $en, $es, 1.2);
        if ($f) {
            fclose($f);
            return true;
        }
    }
    return false;
}

/** Online-Zahlen eines Realms (Bots/echte Spieler) – nur für Realms mit bekannter Charakter-DB, sonst null. */
function sw_ss_online($db, int $realm): ?array {
    if (!array_key_exists($realm, SW_SS_CHAR_DB)) return null;
    $n = sw_ss_names();
    $cdb = SW_SS_CHAR_DB[$realm] !== '' ? '`' . str_replace('`', '', SW_SS_CHAR_DB[$realm]) . '`' : $n['char'];
    $r = sw_ss_rows($db, "SELECT COALESCE(SUM(UPPER(a.username) LIKE 'RNDBOT%'), 0) AS bots, COALESCE(SUM(" . sw_echt_sql() . "), 0) AS spieler,
        COALESCE(SUM(c.race IN (" . SW_SS_ALLIANZ . ")), 0) AS allianz, COALESCE(SUM(c.race IN (" . SW_SS_HORDE . ")), 0) AS horde
        FROM $cdb.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.online = 1 AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$'");
    $ah = sw_ss_rows($db, "SELECT COUNT(*) AS n FROM $cdb.auctionhouse WHERE time > UNIX_TIMESTAMP()");
    return $r ? ['bots' => (int) $r[0]['bots'], 'spieler' => (int) $r[0]['spieler'], 'allianz' => (int) $r[0]['allianz'],
        'horde' => (int) $r[0]['horde'], 'auktionen' => $ah ? (int) $ah[0]['n'] : null] : null;
}

/** Nachtspuk-Geister (e2e/tools/spuk-nacht.sh, Konten SPUK + 10 Hex) zählen in keiner Statistik mit. */

/**
 * Momentaufnahme der Welt (alle Online-Charaktere eines Realms, Bots mitgezählt, nur Summen – keine Namen), 60 s gecacht:
 * Fraktionen, Stufen-Bänder, Klassen, belebteste Gebiete, in Dungeons/Schlachtfeldern, Ø Stufe, aktive Auktionen, Gilden.
 */
function sw_ss_welt(int $realm): ?array {
    if (!array_key_exists($realm, SW_SS_CHAR_DB)) return null;
    $key = 'sw_ss_welt_' . $realm;
    $c = get_transient($key);
    if (is_array($c)) return $c;
    $db = sw_ss_db();
    if (!$db) return null;
    $n = sw_ss_names();
    $cdb = SW_SS_CHAR_DB[$realm] !== '' ? '`' . str_replace('`', '', SW_SS_CHAR_DB[$realm]) . '`' : $n['char'];
    $w = ['ts' => time()];
    $k = sw_ss_rows($db, "SELECT COUNT(*) AS n, COALESCE(SUM(race IN (" . SW_SS_ALLIANZ . ")), 0) AS a, COALESCE(SUM(race IN (" . SW_SS_HORDE . ")), 0) AS h,
        COALESCE(AVG(level), 0) AS lvl, COALESCE(SUM(map NOT IN (" . SW_SS_WELT_MAPS . ")), 0) AS inst, COALESCE(SUM(level >= " . sw_ss_cap() . "), 0) AS max80
        FROM $cdb.characters WHERE online = 1 AND account NOT IN (SELECT id FROM {$n['auth']}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$')");
    $w['n'] = (int) ($k[0]['n'] ?? 0);
    $w['allianz'] = (int) ($k[0]['a'] ?? 0);
    $w['horde'] = (int) ($k[0]['h'] ?? 0);
    $w['lvl'] = (float) ($k[0]['lvl'] ?? 0);
    $w['inst'] = (int) ($k[0]['inst'] ?? 0);
    $w['max80'] = (int) ($k[0]['max80'] ?? 0);
    $w['stufen'] = [];
    foreach (sw_ss_rows($db, "SELECT LEAST(FLOOR(level / 10), 8) AS b, COUNT(*) AS n FROM $cdb.characters WHERE online = 1 AND account NOT IN (SELECT id FROM {$n['auth']}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$') GROUP BY b") as $r) {
        $w['stufen'][(int) $r['b']] = (int) $r['n'];
    }
    $w['klassen'] = [];
    foreach (sw_ss_rows($db, "SELECT class, COUNT(*) AS n FROM $cdb.characters WHERE online = 1 AND account NOT IN (SELECT id FROM {$n['auth']}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$') GROUP BY class ORDER BY n DESC") as $r) {
        $w['klassen'][(int) $r['class']] = (int) $r['n'];
    }
    $w['voelker'] = [];
    foreach (sw_ss_rows($db, "SELECT race, COUNT(*) AS n FROM $cdb.characters WHERE online = 1 AND account NOT IN (SELECT id FROM {$n['auth']}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$') GROUP BY race ORDER BY n DESC") as $r) {
        $w['voelker'][(int) $r['race']] = (int) $r['n'];
    }
    $w['gebiete'] = [];
    foreach (sw_ss_rows($db, "SELECT zone, COUNT(*) AS n FROM $cdb.characters WHERE online = 1 AND account NOT IN (SELECT id FROM {$n['auth']}.account WHERE username REGEXP '^SPUK[0-9A-F]{10}$') AND zone > 0 GROUP BY zone ORDER BY n DESC LIMIT 6") as $r) {
        $w['gebiete'][(int) $r['zone']] = (int) $r['n'];
    }
    $ah = sw_ss_rows($db, "SELECT COUNT(*) AS n, COUNT(DISTINCT itemowner) AS v FROM $cdb.auctionhouse WHERE time > UNIX_TIMESTAMP()");
    $w['auktionen'] = (int) ($ah[0]['n'] ?? 0);
    $w['verkaeufer'] = (int) ($ah[0]['v'] ?? 0);
    $g = sw_ss_rows($db, "SELECT COUNT(*) AS n FROM $cdb.guild");
    $w['gilden'] = (int) ($g[0]['n'] ?? 0);
    mysqli_close($db);
    set_transient($key, $w, 60);
    return $w;
}

/** Aktueller Zustand aller Realms (60 s gecacht). */
function sw_ss_live(bool $fresh = false): array {
    $c = $fresh ? false : get_transient('sw_ss_live');
    if (is_array($c)) return $c;
    $db = sw_ss_db();
    if (!$db) return [];
    $n = sw_ss_names();
    $out = [];
    foreach (sw_ss_realms($db) as $r) {
        $id = (int) $r['id'];
        $up = sw_ss_reach($r);
        $u = sw_ss_rows($db, "SELECT starttime, uptime, maxplayers FROM {$n['auth']}.uptime WHERE realmid = $id ORDER BY starttime DESC LIMIT 1");
        $max = sw_ss_rows($db, "SELECT MAX(maxplayers) AS m FROM {$n['auth']}.uptime WHERE realmid = $id AND starttime >= " . sw_ss_seit());
        $out[$id] = ['id' => $id, 'name' => (string) $r['name'], 'up' => $up,
            'start' => (int) ($u[0]['starttime'] ?? 0), 'uptime' => (int) ($u[0]['uptime'] ?? 0), 'max' => (int) ($u[0]['maxplayers'] ?? 0),
            'max_all' => (int) ($max[0]['m'] ?? 0), 'online' => $up ? sw_ss_online($db, $id) : ['bots' => 0, 'spieler' => 0]];
        if (!array_key_exists($id, SW_SS_CHAR_DB)) $out[$id]['online'] = null;
    }
    mysqli_close($db);
    set_transient('sw_ss_live', $out, 60);
    return $out;
}

/**
 * Server-Takt aus `.server info` (SOAP): ['med','p95','max'] in ms oder null. Die Ausgabe ist lokalisiert, deshalb wird nur
 * über die „|- …: N ms“-Zeilen gelesen (Mittelwert, Median, Perzentile 95/99/Max).
 */
function sw_ss_takt(): ?array {
    if (!function_exists('sw_soap')) return null;
    $old = ini_get('default_socket_timeout');
    ini_set('default_socket_timeout', '5');
    try {
        $txt = sw_soap('server info');
    } catch (\Throwable $e) {
        $txt = '';
    } finally {
        ini_set('default_socket_timeout', (string) $old);
    }
    $vals = [];
    foreach (preg_split('/\R/', $txt) as $line) {
        if (!preg_match('/^\s*\|-[^:]*:\s*(.+)$/u', $line, $m)) continue;
        preg_match_all('/(\d+)\s*ms/', $m[1], $ms);
        $vals[] = array_map('intval', $ms[1]);
    }
    // [0] Mittelwert, [1] Median, [2] 95/99/Max
    if (count($vals) < 3 || !isset($vals[1][0], $vals[2][0])) return null;
    $cap = fn($v) => min(65535, max(0, (int) $v));
    return ['med' => $cap($vals[1][0]), 'p95' => $cap($vals[2][0]), 'max' => $cap(end($vals[2]))];
}

/**
 * Min/Max der Zufallsbots, wie sie gerade gelten (SW-203): Bots.Min/Bots.Max aus acore_characters.sw_bot_einstellung
 * (Dashboard „Bot-Wirtschaft“, Playerbots 0092) gehen der Datei vor; Min > Max wird wie im Server auf Max gekürzt.
 * Liefert [seit, min, max] – seit = letzte Änderung laut Tabelle (Zurücksetzen hinterlässt keine Zeit: dann jetzt) –
 * oder null, wenn die Datenbank nicht erreichbar ist.
 */
function sw_ss_soll_stand(): ?array {
    $db = sw_ss_db();
    if (!$db) return null;
    $n = sw_ss_names();
    $rows = sw_ss_rows($db, "SELECT schluessel, wert, UNIX_TIMESTAMP(geaendert) AS ts FROM {$n['char']}.sw_bot_einstellung
        WHERE schluessel IN ('Bots.Min', 'Bots.Max')");
    $min = SW_SS_SOLL['min'];
    $max = SW_SS_SOLL['max'];
    $seit = 0;
    foreach ($rows as $r) {
        if (!is_numeric($r['wert'])) continue;
        if ($r['schluessel'] === 'Bots.Max') $max = (int) $r['wert'];
        else $min = (int) $r['wert'];
        $seit = max($seit, (int) $r['ts']);
    }
    return [$seit, min($min, $max), $max];
}

/**
 * Verlauf von Min/Max für die Soll-Kurve: Option sw_ss_soll_verlauf = [[ab, min, max], …] aufsteigend.
 * Neue Werte trägt der 5-Minuten-Cron (und jede Anfrage einmal) mit dem Zeitpunkt der Änderung nach, damit die Kurve
 * vorher den alten und danach den neuen Wert zeigt.
 */
function sw_ss_soll_verlauf(bool $pflegen = false): array {
    $v = get_option('sw_ss_soll_verlauf');
    if (!is_array($v) || !$v) $v = [[0, SW_SS_SOLL['min'], SW_SS_SOLL['max']]];
    if ($pflegen && ($s = sw_ss_soll_stand())) {
        [$seit, $min, $max] = $s;
        $letzt = end($v);
        if ($letzt[1] !== $min || $letzt[2] !== $max) {
            $ab = ($seit && $seit > $letzt[0] && $seit <= time()) ? $seit : time();
            $v[] = [$ab, $min, $max];
            update_option('sw_ss_soll_verlauf', $v, false);
        }
    }
    return $v;
}

/** [min, max] zum Zeitpunkt $ts laut Verlauf. */
function sw_ss_soll_grenzen(int $ts): array {
    static $v = null;
    if ($v === null) $v = sw_ss_soll_verlauf(true);
    $g = [$v[0][1], $v[0][2]];
    foreach ($v as $e) {
        if ($e[0] > $ts) break;
        $g = [$e[1], $e[2]];
    }
    return $g;
}

/** Soll-Anzahl der Bots laut Tagesablauf zu einem Zeitpunkt (ohne Jitter), null vor dem Start des Tagesablaufs. */
function sw_ss_soll(int $ts): ?float {
    static $ab = null;
    $tz = wp_timezone();
    if ($ab === null) $ab = (new DateTimeImmutable(SW_SS_SOLL['ab'], $tz))->getTimestamp();
    if ($ts < $ab) return null;
    $pct = function (int $t) use ($tz) {
        $d = (new DateTimeImmutable('@' . $t))->setTimezone($tz);
        $list = in_array((int) $d->format('w'), [0, 6], true) ? SW_SS_SOLL['weekend'] : SW_SS_SOLL['weekday'];
        return (float) $list[(int) $d->format('G')];
    };
    $hour = $ts - $ts % 3600; // Berlin hat volle Stunden-Offsets
    $frac = ($ts - $hour) / 3600;
    $p = $pct($hour) + ($pct($hour + 3600) - $pct($hour)) * $frac;
    [$min, $max] = sw_ss_soll_grenzen($ts);
    return (float) max(min($min, $max), min($max, round($max * $p / 100)));
}

/** Cron: eine Messung je Realm, alte Zeilen aufräumen. */
function sw_ss_sample(): int {
    global $wpdb;
    sw_ss_install();
    sw_ss_soll_verlauf(true); // SW-203: geänderte Bot-Zahl aus der Verwaltung für die Soll-Kurve merken
    $live = sw_ss_live(true);
    $ts = time();
    $n = 0;
    foreach ($live as $r) {
        $takt = $r['up'] && $r['id'] === SW_SS_SOAP_REALM ? sw_ss_takt() : null;
        $wpdb->insert(sw_ss_table(), ['ts' => $ts, 'realm' => $r['id'], 'up' => $r['up'] ? 1 : 0,
            'bots_online' => $r['online']['bots'] ?? null, 'spieler_online' => $r['online']['spieler'] ?? null,
            'takt_med' => $takt['med'] ?? null, 'takt_p95' => $takt['p95'] ?? null, 'takt_max' => $takt['max'] ?? null,
            'allianz' => $r['online']['allianz'] ?? null, 'horde' => $r['online']['horde'] ?? null, 'auktionen' => $r['online']['auktionen'] ?? null]);
        $n++;
    }
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_ss_table() . ' WHERE ts < %d', $ts - SW_SS_KEEP_DAYS * DAY_IN_SECONDS));
    delete_transient('sw_ss_hist2');
    return $n;
}

function sw_ss_dur(int $sec): string {
    if (function_exists('sw_p_duration')) return sw_p_duration($sec);
    $d = intdiv($sec, 86400);
    $h = intdiv($sec % 86400, 3600);
    $m = intdiv($sec % 3600, 60);
    return $d ? "$d T $h Std" : ($h ? "$h Std $m min" : "$m min");
}

/** Verlauf je Realm: 24 h in 5-Minuten-Schritten, 7 Tage als Stundenmittel (5 min gecacht). */
function sw_ss_history(): array {
    $c = get_transient('sw_ss_hist2');
    if (is_array($c)) return $c;
    global $wpdb;
    $t = sw_ss_table();
    $now = time();
    $out = ['first' => (int) $wpdb->get_var($wpdb->prepare("SELECT MIN(ts) FROM $t WHERE ts >= %d", sw_ss_seit()))];
    $num = fn($v, $f = 'intval') => $v === null ? null : $f($v);
    // Zeile: [ts, up, bots, spieler, takt_med, takt_p95, allianz, horde, auktionen]
    $rows = $wpdb->get_results($wpdb->prepare("SELECT realm, ts, up, bots_online, spieler_online, takt_med, takt_p95, allianz, horde, auktionen FROM $t WHERE ts >= %d ORDER BY ts", sw_ss_ab(DAY_IN_SECONDS)), ARRAY_A);
    foreach ($rows as $r) {
        $out['d1'][(int) $r['realm']][] = [(int) $r['ts'], (int) $r['up'], $num($r['bots_online']), $num($r['spieler_online']),
            $num($r['takt_med']), $num($r['takt_p95']), $num($r['allianz']), $num($r['horde']), $num($r['auktionen'])];
    }
    $rows = $wpdb->get_results($wpdb->prepare("SELECT realm, FLOOR(ts / 3600) * 3600 AS h, AVG(up) AS up, AVG(CASE WHEN up = 1 THEN bots_online END) AS b, AVG(CASE WHEN up = 1 THEN spieler_online END) AS s,
        AVG(takt_med) AS tm, AVG(takt_p95) AS tp, AVG(CASE WHEN up = 1 THEN allianz END) AS fa, AVG(CASE WHEN up = 1 THEN horde END) AS fh, AVG(auktionen) AS ah
        FROM $t WHERE ts >= %d GROUP BY realm, h ORDER BY h", sw_ss_ab(7 * DAY_IN_SECONDS)), ARRAY_A);
    foreach ($rows as $r) {
        $out['d7'][(int) $r['realm']][] = [(int) $r['h'] + 1800, (float) $r['up'] >= 0.5 ? 1 : 0, $num($r['b'], 'floatval'), $num($r['s'], 'floatval'),
            $num($r['tm'], 'floatval'), $num($r['tp'], 'floatval'), $num($r['fa'], 'floatval'), $num($r['fh'], 'floatval'), $num($r['ah'], 'floatval')];
    }
    // letzter Server-Takt je Realm (nur wenn frisch, höchstens 15 min alt)
    $rows = $wpdb->get_results($wpdb->prepare("SELECT s.realm, s.ts, s.takt_med, s.takt_p95, s.takt_max FROM $t s
        JOIN (SELECT realm, MAX(ts) AS ts FROM $t WHERE takt_med IS NOT NULL AND ts >= %d GROUP BY realm) l ON l.realm = s.realm AND l.ts = s.ts", $now - 900), ARRAY_A);
    foreach ($rows as $r) $out['takt'][(int) $r['realm']] = ['ts' => (int) $r['ts'], 'med' => (int) $r['takt_med'], 'p95' => (int) $r['takt_p95'], 'max' => (int) $r['takt_max']];
    // Erreichbarkeit zeitgewichtet: jeder Messpunkt steht für ein Intervall (5 min). Fehlen Messpunkte länger als
    // 15 min (DB oder Website mit weg, z. B. 14.11. 01:10–01:30), zählt die Lücke als nicht erreichbar – vorher ergab
    // AVG(up) dann 100 %. Normale Lücken durch WP-Cron-Verzug (bis ~10 min) zählen nicht.
    foreach ([1, 7] as $days) {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT realm, ts, up FROM $t WHERE ts >= %d ORDER BY realm, ts", sw_ss_ab($days * DAY_IN_SECONDS)), ARRAY_A);
        $acc = [];
        foreach ($rows as $r) {
            $id = (int) $r['realm'];
            $ts = (int) $r['ts'];
            $a = &$acc[$id];
            $a ??= ['up' => 0, 'all' => 0, 'n' => 0, 'last' => null];
            if ($a['last'] !== null && $ts - $a['last'] > 900) $a['all'] += $ts - $a['last'] - 300;
            $a['all'] += 300;
            $a['up'] += (int) $r['up'] ? 300 : 0;
            $a['n']++;
            $a['last'] = $ts;
            unset($a);
        }
        foreach ($acc as $id => $a) {
            if ($now - $a['last'] > 900) $a['all'] += $now - $a['last'] - 300;   // seit dem letzten Messpunkt nichts mehr
            $out['avail' . $days][$id] = [$a['all'] ? $a['up'] / $a['all'] : 0.0, $a['n']];
        }
    }
    set_transient('sw_ss_hist2', $out, 300);
    return $out;
}

/**
 * Schlichtes Liniendiagramm. $pts = [[ts, wert|null], …], $off = [[von, bis], …] (offline-Zeiten, rot hinterlegt),
 * $extra = weitere Linien ohne Fläche: [['pts' => […], 'color' => '#…', 'dash' => bool], …] (z. B. Soll-Kurve, 95-%-Wert).
 */
function sw_ss_svg(array $pts, int $from, int $to, string $color, string $label, array $ticks, array $off, int $gap, array $extra = [], string $unit = ''): string {
    $W = 400; $H = 170; $L = 38; $R = 8; $T = 10; $B = 24;
    $max = 0.0;
    foreach (array_merge([$pts], array_column($extra, 'pts')) as $series) {
        foreach ($series as $p) if ($p[1] !== null) $max = max($max, (float) $p[1]);
    }
    $step = $max <= 4 ? 1 : ($max <= 10 ? 2 : (10 ** floor(log10($max / 2))));
    $ymax = max(1, ceil(($max ?: 1) / $step) * $step);
    $x = fn($ts) => $L + ($W - $L - $R) * (($ts - $from) / max(1, $to - $from));
    $y = fn($v) => $T + ($H - $T - $B) * (1 - $v / $ymax);
    $s = '<svg class="gz-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . esc_attr($label) . '">';
    foreach ($off as [$a, $b]) {
        $xa = max($L, $x($a)); $xb = min($W - $R, $x($b));
        if ($xb > $xa) $s .= '<rect x="' . round($xa, 1) . '" y="' . $T . '" width="' . round(max(1.5, $xb - $xa), 1) . '" height="' . ($H - $T - $B) . '" fill="#e0645a" opacity=".18"/>';
    }
    foreach ([0, $ymax / 2, $ymax] as $v) {
        if ($v != floor($v)) continue; // Zählwerte/ms: keine halben Striche
        $yy = round($y($v), 1);
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '"/>'
            . '<text x="' . ($L - 6) . '" y="' . ($yy + 4) . '" text-anchor="end">' . esc_html(number_format_i18n($v) . ($v && $unit !== '' ? $unit : '')) . '</text>';
    }
    foreach ($ticks as [$ts, $txt]) {
        $xx = round($x($ts), 1);
        if ($xx < $L || $xx > $W - $R) continue;
        $s .= '<line class="gz-grid" x1="' . $xx . '" x2="' . $xx . '" y1="' . ($H - $B) . '" y2="' . ($H - $B + 4) . '"/>'
            . '<text x="' . $xx . '" y="' . ($H - 6) . '" text-anchor="middle">' . esc_html($txt) . '</text>';
    }
    $d = '';
    $area = '';
    $seg = [];
    $prev = null;
    $dots = '';
    $flush = function () use (&$seg, &$d, &$area, &$dots, $y, $color) {
        if (!$seg) return;
        if (count($seg) === 1) $dots .= '<circle cx="' . $seg[0][0] . '" cy="' . $seg[0][1] . '" r="3" fill="' . esc_attr($color) . '"/>'; // einzelner Messpunkt
        $d .= 'M' . implode('L', array_map(fn($p) => $p[0] . ',' . $p[1], $seg));
        if (count($seg) > 1) {
            $base = round($y(0), 1);
            $area .= 'M' . $seg[0][0] . ',' . $base . 'L' . implode('L', array_map(fn($p) => $p[0] . ',' . $p[1], $seg)) . 'L' . end($seg)[0] . ',' . $base . 'Z';
        }
        $seg = [];
    };
    foreach ($pts as [$ts, $v]) {
        if ($v === null || ($prev !== null && $ts - $prev > $gap)) $flush();
        if ($v !== null) $seg[] = [round($x($ts), 1), round($y((float) $v), 1)];
        $prev = $ts;
    }
    $flush();
    if ($area !== '') $s .= '<path d="' . $area . '" fill="' . esc_attr($color) . '" opacity=".12"/>';
    foreach ($extra as $e) {
        $ed = '';
        $prev = null;
        $open = false;
        foreach ($e['pts'] as [$ts, $v]) {
            if ($v === null || ($prev !== null && $ts - $prev > $gap)) $open = false;
            if ($v !== null) {
                $ed .= ($open ? 'L' : 'M') . round($x($ts), 1) . ',' . round($y((float) $v), 1);
                $open = true;
            }
            $prev = $ts;
        }
        if ($ed !== '') $s .= '<path d="' . $ed . '" fill="none" stroke="' . esc_attr($e['color']) . '" stroke-width="1.6"'
            . (!empty($e['dash']) ? ' stroke-dasharray="5 4"' : '') . ' opacity=".85" stroke-linejoin="round"/>';
    }
    if ($d !== '') $s .= '<path d="' . $d . '" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
    return $s . $dots . '</svg>';
}

/** Offline-Spannen aus den Messpunkten. */
function sw_ss_off(array $rows, int $half): array {
    $off = [];
    foreach ($rows as $r) {
        if ($r[1]) continue;
        $off[] = [$r[0] - $half, $r[0] + $half];
    }
    return $off;
}

function sw_ss_charts(array $rows, int $from, int $to, string $mode, bool $counts, int $realm = 0): string {
    $gap = $mode === 'd1' ? 900 : 3 * 3600;
    $ticks = [];
    if ($mode === 'd1') {
        $t0 = (new DateTimeImmutable('@' . $from))->setTimezone(wp_timezone());
        $t0 = $t0->setTime(intdiv((int) $t0->format('G'), 6) * 6, 0)->modify('+6 hours');
        for (; $t0->getTimestamp() <= $to; $t0 = $t0->modify('+6 hours')) $ticks[] = [$t0->getTimestamp(), $t0->format('H:i')];
    } else {
        $day = (new DateTimeImmutable('@' . $from))->setTimezone(wp_timezone())->setTime(0, 0)->modify('+1 day');
        for (; $day->getTimestamp() <= $to; $day = $day->modify('+1 day')) $ticks[] = [$day->getTimestamp(), wp_date('D', $day->getTimestamp())];
    }
    $off = sw_ss_off($rows, $mode === 'd1' ? 150 : 1800);
    $what = $mode === 'd1' ? 'letzte 24 Stunden' : 'letzte 7 Tage, Stundenmittel';
    if (!$counts) {
        $pts = array_map(fn($r) => [$r[0], (float) $r[1]], $rows);
        return '<div class="gz-chart-box gz-ss-open" data-metric="erreichbar" data-mode="' . $mode . '" tabindex="0" role="button" aria-label="Vergrößern und Zeitraum wählen"><h3>Erreichbar</h3>' . sw_ss_svg($pts, $from, $to, '#4caf50', "Erreichbarkeit, $what", $ticks, $off, $gap) . '</div>';
    }
    $bots = array_map(fn($r) => [$r[0], $r[1] ? $r[2] : null], $rows);
    $sp = array_map(fn($r) => [$r[0], $r[1] ? $r[3] : null], $rows);
    $offLeg = $off ? '<span><i style="background:#e0645a;opacity:.5"></i>Server nicht erreichbar</span>' : '';
    $legend = '<p class="gz-legend">' . $offLeg . '</p>';
    $dash = fn(string $c) => '<i style="background:repeating-linear-gradient(90deg,' . $c . ' 0 4px,transparent 4px 7px)"></i>';

    // Soll-Kurve der Bots (Tagesablauf): eigenes Raster, damit die Linie auch über Ausfälle hinweg glatt bleibt
    $soll = [];
    if ($realm === SW_SS_SOLL['realm']) {
        $step = $mode === 'd1' ? 600 : 3600;
        for ($ts = $from - $from % $step; $ts <= $to; $ts += $step) {
            if ($ts >= $from) $soll[] = [$ts, sw_ss_soll($ts)];
        }
        if (!array_filter($soll, fn($p) => $p[1] !== null)) $soll = [];
    }
    $botsExtra = $soll ? [['pts' => $soll, 'color' => '#F4E3B5', 'dash' => true]] : [];
    $botsLeg = '<p class="gz-legend">' . ($soll ? '<span>' . $dash('#F4E3B5') . 'Soll laut Tagesablauf</span>' : '') . $offLeg . '</p>';

    $out = '<div class="gz-spark-grid"><div class="gz-chart-box gz-ss-open" data-metric="bots" data-mode="' . $mode . '" tabindex="0" role="button" aria-label="Vergrößern und Zeitraum wählen"><h3>Bots online</h3>' . sw_ss_svg($bots, $from, $to, '#E2B04A', "Bots online, $what", $ticks, $off, $gap, $botsExtra) . $botsLeg . '</div>'
        . '<div class="gz-chart-box gz-ss-open" data-metric="spieler" data-mode="' . $mode . '" tabindex="0" role="button" aria-label="Vergrößern und Zeitraum wählen"><h3>Spieler online</h3>' . sw_ss_svg($sp, $from, $to, '#69CCF0', "Spieler online, $what", $ticks, $off, $gap) . $legend . '</div>';

    // Server-Takt (nur sobald es Messwerte gibt)
    $med = array_map(fn($r) => [$r[0], $r[1] ? ($r[4] ?? null) : null], $rows);
    if (array_filter($med, fn($p) => $p[1] !== null)) {
        $p95 = array_map(fn($r) => [$r[0], $r[1] ? ($r[5] ?? null) : null], $rows);
        $out .= '<div class="gz-chart-box gz-ss-open" data-metric="takt" data-mode="' . $mode . '" tabindex="0" role="button" aria-label="Vergrößern und Zeitraum wählen"><h3>Server-Takt <small class="gz-sub">in ms, weniger ist besser</small></h3>'
            . sw_ss_svg($med, $from, $to, '#8BC34A', "Server-Takt in Millisekunden, $what", $ticks, $off, $gap, [['pts' => $p95, 'color' => '#E0A040', 'dash' => true]])
            . '<p class="gz-legend"><span><i style="background:#8BC34A"></i>typischer Takt (Median)</span><span>' . $dash('#E0A040') . 'langsamste 5 %</span>' . $offLeg . '</p></div>';
    }

    // Allianz und Horde online (Bots mitgezählt), sobald gemessen
    $fa = array_map(fn($r) => [$r[0], $r[1] ? ($r[6] ?? null) : null], $rows);
    if (array_filter($fa, fn($p) => $p[1] !== null)) {
        $fh = array_map(fn($r) => [$r[0], $r[1] ? ($r[7] ?? null) : null], $rows);
        $out .= '<div class="gz-chart-box gz-ss-open" data-metric="fraktion" data-mode="' . $mode . '" tabindex="0" role="button" aria-label="Vergrößern und Zeitraum wählen"><h3>Allianz &amp; Horde <small class="gz-sub">online, Bots mitgezählt</small></h3>'
            . sw_ss_svg($fa, $from, $to, '#4A8FE7', "Allianz und Horde online, $what", $ticks, $off, $gap, [['pts' => $fh, 'color' => '#D9534F', 'dash' => false]])
            . '<p class="gz-legend"><span><i style="background:#4A8FE7"></i>Allianz</span><span><i style="background:#D9534F"></i>Horde</span>' . $offLeg . '</p></div>';
    }
    return $out . '</div>';
}

/** Waagerechte Balkenliste: $items = [[beschriftung, anzahl, farbe], …]; Breite relativ zum größten Wert, rechts Anzahl und Anteil. */
function sw_ss_bars(array $items, int $total): string {
    $max = max(1, ...array_map(fn($i) => (int) $i[1], $items ?: [[0, 1]]));
    $h = '<div style="display:grid;grid-template-columns:minmax(5.5rem,auto) 1fr auto;gap:.35rem .6rem;align-items:center;font-size:.88rem;margin:.4rem 0 .2rem">';
    foreach ($items as [$label, $n, $color]) {
        $pct = $total > 0 ? round($n * 100 / $total) : 0;
        $h .= '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . esc_html($label) . '</span>'
            . '<span style="background:var(--wp--preset--color--accent-6);border-radius:3px;height:.6rem;overflow:hidden">'
            . '<span style="display:block;height:100%;width:' . round($n * 100 / $max, 1) . '%;background:' . esc_attr($color) . ';border-radius:3px"></span></span>'
            . '<span class="gz-sub" style="text-align:right;white-space:nowrap">' . number_format_i18n($n) . ' <small>(' . $pct . ' %)</small></span>';
    }
    return $h . '</div>';
}

/** Abschnitt „Die Welt gerade“: Momentaufnahme aller Online-Charaktere eines Realms. */
function sw_ss_welt_html(int $realm): string {
    $w = sw_ss_welt($realm);
    if (!$w || $w['n'] === 0) return '';
    $h = '<p class="sw-muted">Alle Charaktere, die gerade unterwegs sind – Bots und Spieler zusammen, nur als Summe. Stand '
        . esc_html(wp_date('H:i', $w['ts'])) . ' Uhr.</p>';

    // Fraktionen als Tauziehen + Kennzahlen
    $fa = $w['allianz'] + $w['horde'];
    $pa = $fa ? round($w['allianz'] * 100 / $fa) : 50;
    $h .= '<div class="gz-card" style="margin:1rem 0">'
        . '<div style="display:flex;justify-content:space-between;font-weight:700;margin-bottom:.35rem"><span style="color:#4A8FE7">Allianz ' . number_format_i18n($w['allianz'])
        . ' <small class="gz-sub">(' . $pa . ' %)</small></span><span style="color:#D9534F"><small class="gz-sub">(' . (100 - $pa) . ' %)</small> ' . number_format_i18n($w['horde']) . ' Horde</span></div>'
        . '<div role="img" aria-label="Allianz ' . $pa . ' Prozent, Horde ' . (100 - $pa) . ' Prozent" style="display:flex;height:.75rem;border-radius:999px;overflow:hidden;background:#D9534F">'
        . '<span style="width:' . $pa . '%;background:#4A8FE7"></span></div>'
        . '<div class="gz-kv" style="margin-top:1rem">'
        . '<div><span class="gz-label">Ø Stufe</span><b>' . number_format_i18n($w['lvl'], 1) . '</b><span class="gz-sub">' . number_format_i18n($w['max80']) . ' auf Höchststufe ' . sw_ss_cap() . '</span></div>'
        . '<div><span class="gz-label">In Dungeons</span><b>' . number_format_i18n($w['inst']) . '</b><span class="gz-sub">inkl. Schlachtfelder</span></div>'
        . '<div><span class="gz-label">Auktionen</span><b>' . number_format_i18n($w['auktionen']) . '</b><span class="gz-sub">von ' . number_format_i18n($w['verkaeufer']) . ' Verkäufern</span></div>'
        . '<div><span class="gz-label">Gilden</span><b>' . number_format_i18n($w['gilden']) . '</b><span class="gz-sub">gegründet</span></div>'
        . '</div></div>';

    // Stufen
    // Bänder nur bis zur Höchststufe des Zeitalters (Classic 60, TBC 64/70, WotLK 80); darüber Liegendes zählt zum letzten Band
    $cap = sw_ss_cap();
    $letztes = intdiv($cap, 10);
    $band = [];
    for ($b = 0; $b <= $letztes; $b++) {
        $von = max(1, $b * 10); $bis = min($b * 10 + 9, $cap);
        $band[$b] = $von === $bis ? (string) $von : $von . '–' . $bis;
    }
    $proBand = [];
    foreach ((array) $w['stufen'] as $b => $anz) $proBand[min((int) $b, $letztes)] = ($proBand[min((int) $b, $letztes)] ?? 0) + (int) $anz;
    $st = [];
    foreach ($band as $b => $lbl) $st[] = ['Stufe ' . $lbl, $proBand[$b] ?? 0, '#E2B04A'];
    // Klassen
    $kl = [];
    foreach ($w['klassen'] as $c => $cnt) $kl[] = [defined('SW_P_CLASS') ? (SW_P_CLASS[$c][0] ?? "Klasse $c") : "Klasse $c", $cnt, defined('SW_P_CLASS') ? (SW_P_CLASS[$c][1] ?? '#ccc') : '#ccc'];
    // Völker (Farbe nach Fraktion)
    $vo = [];
    $alli = array_map('intval', explode(',', SW_SS_ALLIANZ));
    foreach ($w['voelker'] as $r => $cnt) $vo[] = [defined('SW_P_RACE') ? (SW_P_RACE[$r] ?? "Volk $r") : "Volk $r", $cnt, in_array($r, $alli, true) ? '#4A8FE7' : '#D9534F'];
    // Gebiete
    $ge = [];
    foreach ($w['gebiete'] as $z => $cnt) $ge[] = [(function_exists('sw_p_area') ? sw_p_area($z) : '') ?: "Gebiet $z", $cnt, '#69CCF0'];

    $h .= '<div class="gz-spark-grid">'
        . '<div class="gz-chart-box"><h3>Stufen</h3>' . sw_ss_bars($st, $w['n']) . '</div>'
        . '<div class="gz-chart-box"><h3>Klassen</h3>' . sw_ss_bars($kl, $w['n']) . '</div>'
        . '<div class="gz-chart-box"><h3>Völker</h3>' . sw_ss_bars($vo, $w['n']) . '</div>'
        . '<div class="gz-chart-box"><h3>Belebteste Gebiete</h3>' . sw_ss_bars($ge, $w['n'])
        . '<p class="gz-sub" style="margin-top:.5rem"><a href="/karte/">Zur Weltkarte</a></p></div>'
        . '</div>';
    return $h;
}

/** Wie flüssig läuft die Welt? Einordnung des Server-Takts (Median/95 %) in Worte. */
function sw_ss_takt_wort(int $med, int $p95): array {
    if ($med >= 150 || $p95 >= 400) return ['stockt', 'red'];
    if ($med >= 60 || $p95 >= 200) return ['etwas zäh', ''];
    return ['flüssig', 'gold'];
}

/**
 * Wie endete eine Sitzung aus acore_auth.uptime? ['wort', 'pill-klasse', absturz?]
 * $bis = spätestmögliche Laufzeit (nächster Start bzw. letzter Eintrag + Eintrags-Abstand) – bei unsauberem Ende ist nur der Bereich bekannt.
 */
function sw_ss_ende(array $x, bool $isCur, int $bis): array {
    if ($isCur) return ['läuft', 'gold', false];
    $type = (int) $x['ShutdownType'];
    if ($type === 3) return ['mit Fehler beendet', 'red', true];
    if ($type === 2) return ['neu gestartet', '', false];
    if ($type === 1) return ['heruntergefahren', '', false];
    // 0 = unbekannt: der Server hat sich nicht ordentlich abgemeldet (Absturz oder hart gestoppt)
    return $bis < 300 ? ['Start abgebrochen', 'red', true] : ['unerwartet beendet', 'red', true];
}


/** Was eine Kachel zeigt: Bezeichnung, Wert (HTML), Unterzeilen, Verlaufslinie (HTML). */
function sw_ss_kachel(string $label, string $wert, array $zeilen, string $bild = ''): string {
    $h = '<div class="gst-k"><span class="gst-k-l">' . esc_html($label) . '</span><b class="gst-k-w">' . $wert . '</b>';
    foreach ($zeilen as $z) if ($z !== '') $h .= '<span class="gst-k-s">' . esc_html($z) . '</span>';
    return $h . ($bild !== '' ? '<div class="gst-k-bild">' . $bild . '</div>' : '') . '</div>';
}

/** Farbstufe eines Tages nach Erreichbarkeit. */
function sw_ss_tag_klasse(?float $a): string {
    if ($a === null) return 'is-leer';
    return $a >= .999 ? 'is-gut' : ($a >= .99 ? 'is-fast' : ($a >= .95 ? 'is-mau' : 'is-schlecht'));
}

/** Prozentangabe ohne „100,0 %“-Rauschen bei vollen Werten. */
function sw_ss_pct(float $a): string {
    $p = $a * 100;
    return ($p >= 99.95 ? '100' : number_format_i18n(floor($p * 10) / 10, 1)) . ' %';
}

add_shortcode('sw_serverstatus', function () {
    sw_ss_install();
    $live = sw_ss_live();
    if (!$live) return '<p class="sw-notice">Die Spieldatenbank ist gerade nicht erreichbar.</p>';
    $hist = sw_ss_history();
    $now = time();
    $tag0 = $now - DAY_IN_SECONDS;
    $ereignis = function_exists('sw_gs_ereignis') ? sw_gs_ereignis() : null;
    $stand = function_exists('sw_gs_stand') ? sw_gs_stand() : null;
    $multi = count($live) > 1;
    $out = sw_ss_stil() . '<div class="gz-wrap gst" data-ss-api="' . esc_url(rest_url('sw/v1/serverstatus/reihe')) . '" data-ss-seit="' . sw_ss_seit() . '">'
        . '<p class="sw-lead gst-lead">So geht es der Welt gerade. Silberwacht misst alle fünf Minuten, ob der Server läuft, wie flüssig er rechnet und wie viele Abenteurer unterwegs sind.</p>';
    // Läuft gerade ein Wechsel oder eine Invasion, gehört das ganz nach oben; sonst steht das Kapitel bei „Die Welt gerade“
    if ($ereignis && function_exists('sw_gs_band')) $out .= '<div class="gst-ereignis">' . sw_gs_band() . '</div>';

    // letzter unerwarteter Abbruch je Realm (für die Kachel „Erreichbar“)
    $absturz = [];
    if ($db = sw_ss_db()) {
        $n = sw_ss_names();
        foreach ($live as $r) {
            $x = sw_ss_rows($db, "SELECT starttime + uptime AS e FROM {$n['auth']}.uptime WHERE realmid = " . (int) $r['id'] . ' AND ShutdownType IN (0, 3)'
                . ' AND starttime >= ' . sw_ss_seit() . ' AND starttime < ' . (int) $r['start'] . ' ORDER BY starttime DESC LIMIT 1');
            $absturz[$r['id']] = (int) ($x[0]['e'] ?? 0);
        }
        mysqli_close($db);
    }

    // ---------------------------------------------------------------- Kopf: Zustand und vier Kacheln je Realm
    foreach ($live as $r) {
        $id = $r['id'];
        $on = $r['up'];
        $umst = ($ereignis['art'] ?? '') === 'umstellung';
        $zustand = $on ? 'Online' : ($umst ? 'Wird umgestellt' : 'Nicht erreichbar');
        $seit = $on && $r['start'] ? 'läuft seit ' . sw_ss_dur(max(0, $now - $r['start'])) . ' · Start ' . wp_date('D, j. M, H:i', $r['start'])
            : ($umst ? 'gleich wieder da' : ($r['start'] ? 'zuletzt gestartet ' . wp_date('D, j. M, H:i', $r['start']) : ''));
        $za = $stand && $id === SW_SS_SOLL['realm'] ? $stand['zeitalter'] . ($stand['akt'] !== '' ? ' · ' . preg_replace('/\s+–\s+.*$/u', '', $stand['akt']) : '')
            . ' · bis Stufe ' . (int) $stand['stufe'] : '';
        $out .= '<section class="gz-card gst-kopf' . ($on ? ' is-on' : ' is-off') . '" aria-label="Zustand ' . esc_attr($r['name']) . '">'
            . '<h2 class="gst-band"><span class="gst-gem" aria-hidden="true"></span><span class="gst-name">' . esc_html($r['name']) . '</span>'
            . '<span class="gst-zustand">' . esc_html($zustand) . '</span>' . ($seit !== '' ? '<span class="gst-seit">' . esc_html($seit) . '</span>' : '')
            . ($za !== '' ? '<a class="gst-za" href="#gst-welt">' . esc_html($za) . '</a>' : '') . '</h2><div class="gst-kacheln">';
        $rows = $hist['d1'][$id] ?? [];
        if ($r['online'] !== null) {
            $bp = array_map(fn($x) => [$x[0], $x[1] ? $x[2] : null], $rows);
            $bv = array_values(array_filter(array_column($bp, 1), fn($v) => $v !== null));
            $soll = $on && $id === SW_SS_SOLL['realm'] ? sw_ss_soll($now) : null;
            $out .= sw_ss_kachel('Bots online', number_format_i18n($r['online']['bots']), [
                $soll !== null ? 'Soll laut Tagesablauf: ' . number_format_i18n($soll) : '',
                $bv ? '24 Std: ' . number_format_i18n(min($bv)) . ' bis ' . number_format_i18n(max($bv)) : ''],
                sw_ss_spark($bp, $tag0, $now, 'var(--gst-a)', null, 10));
            $sp = array_map(fn($x) => [$x[0], $x[1] ? $x[3] : null], $rows);
            $sv = array_values(array_filter(array_column($sp, 1), fn($v) => $v !== null));
            $out .= sw_ss_kachel('Spieler online', number_format_i18n($r['online']['spieler']), ['echte Spieler, ohne Bots',
                $sv ? (max($sv) > 0 ? 'höchstens ' . number_format_i18n(max($sv)) . ' gleichzeitig in 24 Std' : 'in 24 Std niemand online') : ''],
                sw_ss_spark($sp, $tag0, $now, '#cdd2db', null, 4));
        }
        if ($on && isset($hist['takt'][$id])) {
            $tk = $hist['takt'][$id];
            [$wort, $cls] = sw_ss_takt_wort($tk['med'], $tk['p95']);
            $tp = array_map(fn($x) => [$x[0], $x[1] ? $x[4] : null], $rows);
            $tv = array_values(array_filter(array_column($tp, 1), fn($v) => $v !== null));
            sort($tv);
            $deckel = $tv ? max(10, $tv[(int) floor((count($tv) - 1) * .95)] * 1.6) : null;
            $out .= sw_ss_kachel('Server-Takt', number_format_i18n($tk['med']) . ' ms <span class="gz-pill ' . $cls . '">' . esc_html($wort) . '</span>', [
                'langsamste 5 %: ' . number_format_i18n($tk['p95']) . ' ms',
                $tv ? 'typisch in 24 Std: ' . number_format_i18n($tv[intdiv(count($tv), 2)]) . ' ms' : ''],
                sw_ss_spark($tp, $tag0, $now, '#8BC34A', $deckel, 10));
        }
        $tg = sw_ss_tage($id, 30);
        if (isset($hist['avail1'][$id]) && $hist['avail1'][$id][1] >= 3) {
            $a7 = isset($hist['avail7'][$id]) && $hist['avail7'][$id][1] >= 3 ? $hist['avail7'][$id][0] : null;
            $su = $al = 0;
            foreach ($tg as $t) { $su += $t['up']; $al += $t['all']; }
            $ab = $absturz[$id] ?? 0;
            $bars = '<span class="gst-mini" aria-hidden="true">';
            foreach (array_slice($tg, -7) as $t) $bars .= '<i class="' . sw_ss_tag_klasse($t['avail']) . '"></i>';
            $bars .= '</span>';
            $out .= sw_ss_kachel('Erreichbar 24 Std', sw_ss_pct($hist['avail1'][$id][0]), [
                trim(($a7 !== null ? '7 Tage ' . sw_ss_pct($a7) : '') . ($al ? ' · 30 Tage ' . sw_ss_pct($su / $al) : ''), ' ·'),
                $ab ? 'letzter Absturz vor ' . sw_ss_dur(max(0, $now - $ab)) : 'kein Absturz seit ' . wp_date('j. M', sw_ss_seit())], $bars);
        }
        $out .= '</div>';
        if ($r['max']) {
            $out .= '<p class="gst-fuss">Höchstens ' . number_format_i18n($r['max']) . ' Charaktere gleichzeitig seit dem Start (Bots und Spieler)'
                . ($r['max_all'] > $r['max'] ? ' · Rekord ' . number_format_i18n($r['max_all']) : '') . '</p>';
        }
        $out .= '</section>';

        // ------------------------------------------------------------ 30 Tage als Leiste (ein Balken je Tag)
        if (array_filter($tg, fn($t) => $t['avail'] !== null)) {
            $su = $al = $st = $cr = $fs = 0;
            foreach ($tg as $t) { $su += $t['up']; $al += $t['all']; $st += $t['starts']; $cr += $t['crash']; $fs += $t['fehlstarts'] ?? 0; }
            $gemessen = count(array_filter($tg, fn($t) => $t['avail'] !== null));
            $out .= '<section class="gz-card gst-tage" aria-labelledby="gst-tage-' . $id . '"><h2 class="gst-band" id="gst-tage-' . $id . '"><span class="gst-gem" aria-hidden="true"></span>'
                . '<span class="gst-name">Die letzten 30 Tage</span>' . ($multi ? '<span class="gst-seit">' . esc_html($r['name']) . '</span>' : '') . '</h2>'
                . '<div class="gst-tage-zahlen"><span><b>' . sw_ss_pct($al ? $su / $al : 0) . '</b> erreichbar</span><span><b>' . number_format_i18n($st) . '</b> Server-Starts</span>'
                . '<span><b>' . number_format_i18n($cr) . '</b> unerwartet beendet</span>'
                . ($fs ? '<span class="gst-leise">dazu ' . number_format_i18n($fs) . ' Fehlstarts in Startschleifen</span>' : '') . ($gemessen < 30 ? '<span class="gst-leise">gemessen an ' . $gemessen . ' von 30 Tagen</span>' : '') . '</div>'
                . '<div class="gst-leiste" role="list" aria-label="Erreichbarkeit je Tag">';
            $letzt = count($tg) - 1;
            foreach ($tg as $i => $t) {
                $tip = ($i === $letzt ? 'Heute (bisher)' : wp_date('D, j. M', $t['t'] + 3600)) . ' – ' . ($t['avail'] === null ? 'nicht gemessen' : sw_ss_pct($t['avail']) . ' erreichbar');
                $mehr = [];
                if ($t['starts']) $mehr[] = $t['starts'] === 1 ? '1 Server-Start' : $t['starts'] . ' Server-Starts';
                if ($t['crash']) $mehr[] = $t['crash'] . ' unerwartet beendet';
                if (!empty($t['fehlstarts'])) $mehr[] = $t['fehlstarts'] . ' Fehlstarts (Startschleife)';
                foreach ($t['kapitel'] as $k) $mehr[] = $k;
                $out .= '<div class="gst-tag ' . sw_ss_tag_klasse($t['avail']) . ($i < 6 ? ' is-links' : ($i > $letzt - 6 ? ' is-rechts' : '')) . '" role="listitem" tabindex="0" aria-label="'
                    . esc_attr($tip . ($mehr ? ', ' . implode(', ', $mehr) : '')) . '"><i class="gst-tag-b"></i>'
                    . ($t['kapitel'] ? '<i class="gst-tag-kap" title="Kapitelwechsel"></i>' : '') . ($t['crash'] ? '<i class="gst-tag-crash"></i>' : '')
                    . '<span class="gst-tag-tip" aria-hidden="true"><b>' . esc_html($tip) . '</b>' . implode('', array_map(fn($m) => '<br>' . esc_html($m), $mehr)) . '</span></div>';
            }
            $out .= '</div><div class="gst-leiste-achse" aria-hidden="true"><span>' . esc_html(wp_date('j. M', $tg[0]['t'] + 3600)) . '</span><span>heute</span></div>'
                . '<p class="gst-legende"><span><i class="is-gut"></i>immer erreichbar</span><span><i class="is-fast"></i>ab 99 %</span><span><i class="is-mau"></i>ab 95 %</span>'
                . '<span><i class="is-schlecht"></i>darunter</span><span><i class="is-leer"></i>nicht gemessen</span><span><i class="gst-l-crash"></i>unerwartet beendet</span>'
                . '<span><i class="gst-l-kap"></i>Kapitelwechsel</span></p></section>';
        }
    }

    // ---------------------------------------------------------------- Verlauf: vier große Diagramme mit Achsen und Tooltip (serverstatus.js)
    $haupt = null;
    foreach ($live as $r) if ($r['online'] !== null) { $haupt = $r; break; }
    $out .= '<section class="gst-verlauf" aria-labelledby="gst-verlauf-h"><div class="gst-kopfzeile"><h2 class="gst-h" id="gst-verlauf-h">Verlauf</h2>';
    if (empty($hist['first']) || !$haupt) {
        $out .= '</div><p class="sw-notice">Die erste Messung läuft gerade. Schau in ein paar Minuten wieder vorbei.</p></section>';
    } else {
        $out .= '<div class="gst-zr" role="group" aria-label="Zeitraum"><button type="button" data-s="86400" aria-pressed="true">24 Std</button>'
            . '<button type="button" data-s="604800" aria-pressed="false">7 Tage</button><button type="button" data-s="2592000" aria-pressed="false">30 Tage</button></div>'
            . '<span class="gst-zr-span" aria-live="polite"></span></div>';
        if ($now - $hist['first'] < 2 * DAY_IN_SECONDS) {
            $out .= '<p class="sw-muted">Gemessen wird seit ' . esc_html(wp_date('j. F Y, H:i', $hist['first'])) . ' Uhr – der Verlauf füllt sich mit jeder Stunde.</p>';
        }
        $box = fn(string $k, string $titel, string $sub) => '<div class="gz-chart-box gst-dg" data-dg="' . $k . '" data-titel="' . esc_attr($titel) . '"><h3>' . esc_html($titel)
            . ($sub !== '' ? ' <small>' . esc_html($sub) . '</small>' : '') . '<button type="button" class="gst-dg-gross" aria-label="' . esc_attr($titel) . ' vergrößern">Vergrößern</button></h3>'
            . '<p class="gst-dg-zahlen"></p><div class="gst-dg-flaeche"></div><div class="gst-dg-leg"></div></div>';
        $out .= '<div class="gst-dgs">' . $box('bots', 'Bots online', '') . $box('spieler', 'Spieler online', 'ohne Bots')
            . $box('takt', 'Server-Takt', 'ms je Takt, weniger ist besser') . $box('fraktion', 'Allianz & Horde', 'online, übereinander gestapelt, Bots mitgezählt') . '</div>'
            . '<p class="gst-hinweis">Fahre über ein Diagramm (am Handy: tippen und wischen), um die Werte zu sehen. „Vergrößern“ öffnet die große Ansicht mit Zoom.</p>'
            . '<script type="application/json" id="gst-daten">' . wp_json_encode(sw_ss_reihe($tag0, $now, $haupt['id']), JSON_HEX_TAG | JSON_HEX_AMP) . '</script>'
            . (!empty($hist['d1'][$haupt['id']]) ? '<noscript>' . sw_ss_charts($hist['d1'][$haupt['id']], $tag0, $now, 'd1', true, $haupt['id']) . '</noscript>' : '')
            . '</section>';
    }

    // ---------------------------------------------------------------- Neustarts und Abstürze
    $db = sw_ss_db();
    if ($db) {
        $n = sw_ss_names();
        $ids = implode(',', array_map('intval', array_keys($live)));
        // alle Sitzungen der letzten 7 Tage (neueste zuerst); ShutdownType: 0 unbekannt, 1 heruntergefahren, 2 Neustart, 3 Fehler
        $rows = sw_ss_rows($db, "SELECT realmid, starttime, uptime, EndTime, maxplayers, ShutdownType FROM {$n['auth']}.uptime
            WHERE realmid IN ($ids) AND starttime >= " . sw_ss_ab(7 * DAY_IN_SECONDS) . " ORDER BY starttime DESC");
        // solange der Server keine 7 Tage auf Proxmox läuft, heißt der Zeitraum „seit 8. Nov.“
        $zr = sw_ss_seit() > $now - 7 * DAY_IN_SECONDS ? 'seit ' . wp_date('j. M', sw_ss_seit()) : 'in 7 Tagen';
        mysqli_close($db);
        $out .= '<section class="gz-card gst-neustarts" aria-labelledby="gst-neu-h"><h2 class="gst-band" id="gst-neu-h"><span class="gst-gem" aria-hidden="true"></span>'
            . '<span class="gst-name">Neustarts und Abstürze</span><span class="gst-seit">' . esc_html($zr) . '</span></h2>';
        if (!$rows) {
            $out .= '<p class="sw-muted">' . esc_html(ucfirst($zr)) . ' gab es keinen Neustart.</p>';
        } else {
            $seen = [];
            $sess = [];
            $crash = $crash1 = 0;
            $lastCrash = 0;
            $longest = 0;
            $sum = $cntRun = 0;
            $d1 = 0;
            $next = []; // Realm => Startzeit der darauffolgenden Sitzung (Zeilen sind absteigend sortiert)
            $nextSchleife = []; // Realm => die darauffolgende Sitzung war ein abgebrochener Start kurz nach dieser (SW-362)
            $fehlstarts = 0;
            foreach ($rows as $x) {
                $rid = (int) $x['realmid'];
                $isCur = !isset($seen[$rid]) && !empty($live[$rid]['up']);
                $seen[$rid] = true;
                $start = (int) $x['starttime'];
                $run = $isCur ? max(0, $now - $start) : (int) $x['uptime'];
                // ohne ordentliches Ende: irgendwann zwischen letztem Eintrag und dem nächsten fälligen Eintrag bzw. dem nächsten Start
                $bis = $run + SW_SS_UPTIME_STEP;
                $kurzDanach = isset($next[$rid]) && $next[$rid] - ($start + $run) < SW_SS_SCHLEIFE;
                if (isset($next[$rid])) $bis = min($bis, max($run, $next[$rid] - $start));
                [$wort, $cls, $isCrash] = sw_ss_ende($x, $isCur, $bis);
                // die neuere Sitzung war ein Fehlstart direkt nach diesem unsauberen Ende: sie gehört zu diesem Vorfall
                if ($isCrash && $kurzDanach && !empty($nextSchleife[$rid])) { $crash--; $fehlstarts++; if ($next[$rid] >= $now - DAY_IN_SECONDS) $crash1--; }
                $nextSchleife[$rid] = $isCrash && $run < 300;
                $next[$rid] = $start;
                $sess[] = [$x, $isCur, $run, $wort, $cls, $isCrash ? $bis : $run];
                if ($start >= $now - DAY_IN_SECONDS) $d1++;
                if ($isCrash) {
                    $crash++;
                    if ($start >= $now - DAY_IN_SECONDS) $crash1++;
                    $lastCrash = max($lastCrash, $start + $run);
                }
                $longest = max($longest, $run);
                if ($run >= 120) { $sum += $run; $cntRun++; }
            }
            $out .= '<div class="gst-kacheln">'
                . sw_ss_kachel('Starts', number_format_i18n(count($rows)), [$d1 . ' davon in 24 Std'])
                . sw_ss_kachel('Unerwartet beendet', number_format_i18n($crash), array_merge([$lastCrash ? 'zuletzt vor ' . sw_ss_dur(max(0, $now - $lastCrash)) . ($crash1 ? ' · ' . $crash1 . ' in 24 Std' : '') : 'alle sauber beendet'],
                    $fehlstarts ? ['dazu ' . $fehlstarts . ' Fehlstarts in Startschleifen'] : []))
                . sw_ss_kachel('Längste Laufzeit', esc_html(sw_ss_dur($longest)), ['am Stück'])
                . ($cntRun ? sw_ss_kachel('Ø Laufzeit', esc_html(sw_ss_dur(intdiv($sum, $cntRun))), ['je Start, ohne Fehlstarts']) : '')
                . '</div>';
            $li = function (array $e) use ($live, $multi): string {
                [$x, $isCur, $run, $wort, $cls, $bis] = $e;
                $rid = (int) $x['realmid'];
                if ($isCur) $txt = 'seit ' . sw_ss_dur($run);
                elseif ($bis - $run >= 60) $txt = $bis < 120 ? 'nach weniger als 2 min' : 'nach ' . ($run < 60 ? '0 min' : sw_ss_dur($run)) . ' bis ' . sw_ss_dur($bis);
                else $txt = $run < 60 ? 'nach weniger als einer Minute' : 'nach ' . sw_ss_dur($run);
                return '<li class="' . ($cls === 'red' ? 'is-absturz' : ($isCur ? 'is-jetzt' : '')) . '"><time datetime="' . esc_attr(gmdate('c', (int) $x['starttime'])) . '">'
                    . esc_html(wp_date('D, j. M, H:i', (int) $x['starttime'])) . '</time><span class="gz-pill ' . $cls . '">' . esc_html($wort) . '</span>'
                    . '<span class="gst-dauer">' . esc_html($txt) . '</span><span class="gst-hs">' . ((int) $x['maxplayers'] ? 'Höchststand ' . number_format_i18n((int) $x['maxplayers']) : '')
                    . ($multi ? ' · ' . esc_html($live[$rid]['name'] ?? '') : '') . '</span></li>';
            };
            $out .= '<ul class="gst-starts">' . implode('', array_map($li, array_slice($sess, 0, 6))) . '</ul>';
            if (count($sess) > 6) {
                $out .= '<details class="gst-mehr"><summary>Ältere Starts anzeigen (' . (count($sess) - 6) . ')</summary><ul class="gst-starts">'
                    . implode('', array_map($li, array_slice($sess, 6, 40))) . '</ul></details>';
            }
            $out .= '<p class="gst-fussnote">„Heruntergefahren“ heißt: Der Server wurde ordentlich beendet, etwa für ein Update. „Unerwartet beendet“ heißt: Er hat sich nicht mehr '
                . 'abgemeldet, ist also abgestürzt oder wurde hart gestoppt. Seine Laufzeit trägt er nur alle zehn Minuten ein, deshalb steht dort ein Zeitraum.</p>';
        }
        $out .= '</section>';
    }

    // ---------------------------------------------------------------- Die Welt gerade: Kapitel und Momentaufnahme
    $out .= '<section id="gst-welt" class="gst-welt" aria-labelledby="gst-welt-h"><h2 class="gst-h" id="gst-welt-h">Die Welt gerade</h2>';
    if (!$ereignis && function_exists('sw_gs_band')) $out .= '<div class="gst-kapitel">' . sw_gs_band() . '</div>';
    foreach ($live as $r) {
        if ($r['up'] && $r['online'] !== null) $out .= sw_ss_welt_html($r['id']);
    }
    $out .= '</section><p class="gst-fussnote">„Spieler“ sind alle Charaktere, die nicht zu den Bots gehören. Namen zeigen wir hier nicht. Die Seite rechnet alle Werte selbst aus den eigenen Messungen und der Spieldatenbank.</p>';
    return $out . '</div>';
});

/**
 * Stile der Serverstatus-Seite (SW-325), nur hier gebraucht und nur mit eigenen Klassen (.gst …), damit die geteilten „Welt in Zahlen“-Stile
 * (zahlen.css: Bestenliste, Börse, Zeitstrahl) und style.css unberührt bleiben. Rahmen der Kästen kommen aus dem Rebrush (.gz-card/.gz-chart-box
 * mit --sw-frame); hier: breitere Seite, Bänder mit Medaillon, Kacheln mit Verlaufslinie, Tagesleiste, große Diagramme, Startliste.
 */
function sw_ss_stil(): string {
    static $da = false;
    if ($da) return '';
    $da = true;
    return <<<'CSS'
<style id="gst-stil">
/* breiter als die übrigen Seiten (1280 px): Diagramme und Kacheln brauchen auf großen Bildschirmen Platz */
html body:not(.sw-fest) main:has(.gst) > .wp-block-group.alignfull:has(> .wp-block-post-title) { max-width: calc(min(1760px, 84vw) + 2 * var(--sw-gut, 24px)) !important; }
html body main:has(.gst) .wp-block-post-title,
html body main:has(.wp-block-post-content > .gst) .wp-block-post-content > :not(.alignwide):not(.alignfull) { max-width: 100% !important; }
.gst { --gst-a: var(--sw-accent, #e7ba62); --gst-m: var(--sw-muted, #bfb29b); --gst-fg: var(--sw-fg, #eddfc7); --gst-rot: #e0645a; --gst-gruen: #5fbf5f;
	--gst-titel: var(--sw-r-titel, var(--gst-a)); font-variant-numeric: tabular-nums lining-nums; }
.gst .gst-lead { max-width: 62rem; margin: 0 0 1.4rem; }
.gst > section, .gst > .gst-ereignis { margin: 0 0 1.6rem; }
/* Abschnittstitel mit Trenner des Zeitalters */
.gst h2.gst-h { margin: 2.4rem 0 1rem; padding-bottom: calc(.45rem + var(--sw-k-trenner-h, 2px)); font-size: clamp(1.4rem, 1.1rem + 1vw, 1.8rem); color: var(--gst-titel);
	text-shadow: 0 2px 6px rgba(0, 0, 0, .8); background: var(--sw-k-trenner, linear-gradient(90deg, #e7ba62, transparent)) 0 100% / min(100%, 320px) var(--sw-k-trenner-h, 2px) no-repeat; }
.gst .gst-kopfzeile { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .6rem 1.2rem; margin: 2.4rem 0 1rem; }
.gst .gst-kopfzeile h2.gst-h { margin: 0; }
/* Band mit Medaillon als Kastenkopf (wie die Dashboard-Kacheln) */
.gst h2.gst-band { position: relative; isolation: isolate; display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .8rem; box-sizing: border-box; min-height: 3.2rem;
	margin: -.8rem -1rem 1rem !important; padding: .65rem 1rem .75rem 3.5rem !important; font-size: 1.15rem; line-height: 1.3; color: var(--gst-titel);
	text-shadow: 0 1px 2px #000, 0 0 12px rgba(0, 0, 0, .6);
	background-image: var(--sw-k-trenner, linear-gradient(90deg, transparent, #e7ba62, transparent)), linear-gradient(180deg, color-mix(in srgb, var(--gst-a) 9%, rgba(0, 0, 0, .25)), rgba(0, 0, 0, .42));
	background-repeat: no-repeat; background-position: 50% calc(100% + var(--sw-k-trenner-h, 2px) / 2 - 1px), 0 0;
	background-size: min(86%, 340px) var(--sw-k-trenner-h, 2px), 100% calc(100% - 1px); box-shadow: inset 0 -1px 0 rgba(0, 0, 0, .7), inset 0 1px 0 rgba(255, 255, 255, .05); }
.gst h2.gst-band::after { content: ""; position: absolute; z-index: -1; left: .55rem; top: 50%; width: 2.4rem; height: 2.4rem; transform: translateY(-50%);
	background: var(--sw-k-medaillon, none) center / contain no-repeat; filter: drop-shadow(0 2px 3px rgba(0, 0, 0, .8)); }
.gst .gst-gem { position: absolute; left: calc(.55rem + 1.2rem - .42rem); top: 50%; width: .84rem; height: .84rem; margin-top: -.42rem; border-radius: 50%;
	background: radial-gradient(circle at 35% 30%, #fff8, transparent 45%), var(--gst-a); box-shadow: 0 0 0 1px rgba(0, 0, 0, .8), 0 0 8px color-mix(in srgb, var(--gst-a) 70%, transparent); }
.gst .gst-kopf .gst-gem { background: radial-gradient(circle at 35% 30%, #fff9, transparent 45%), var(--gst-rot); box-shadow: 0 0 0 1px rgba(0, 0, 0, .8), 0 0 10px var(--gst-rot); }
.gst .gst-kopf.is-on .gst-gem { background: radial-gradient(circle at 35% 30%, #fff9, transparent 45%), var(--gst-gruen); box-shadow: 0 0 0 1px rgba(0, 0, 0, .8), 0 0 10px var(--gst-gruen);
	animation: gst-puls 2.8s ease-in-out infinite; }
@keyframes gst-puls { 50% { box-shadow: 0 0 0 1px rgba(0, 0, 0, .8), 0 0 18px 3px var(--gst-gruen); } }
@media (prefers-reduced-motion: reduce) { .gst .gst-kopf.is-on .gst-gem { animation: none; } }
.gst .gst-name { font-family: var(--wp--preset--font-family--vollkorn); font-weight: 700; }
.gst .gst-zustand { font: 700 .72rem/1 var(--wp--preset--font-family--fira-sans, inherit); letter-spacing: .1em; text-transform: uppercase; padding: .32rem .55rem; text-shadow: none;
	color: #fff; background: color-mix(in srgb, var(--gst-rot) 75%, #000); box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .6), inset 0 1px 0 rgba(255, 255, 255, .15); }
.gst .gst-kopf.is-on .gst-zustand { background: color-mix(in srgb, var(--gst-gruen) 62%, #000); }
.gst .gst-seit { font: 400 .88rem/1.3 var(--wp--preset--font-family--fira-sans, inherit); color: var(--gst-m); text-shadow: 0 1px 2px #000; }
.gst .gst-za { margin-left: auto; font: 500 .82rem/1.3 var(--wp--preset--font-family--fira-sans, inherit); color: var(--gst-a); text-decoration: none; text-shadow: 0 1px 2px #000;
	padding: .25rem .6rem; border: 1px solid color-mix(in srgb, var(--gst-a) 45%, transparent); background: rgba(0, 0, 0, .3); }
.gst .gst-za:hover, .gst .gst-za:focus-visible { border-color: var(--gst-a); background: color-mix(in srgb, var(--gst-a) 14%, rgba(0, 0, 0, .3)); }
/* Kacheln */
.gst .gst-kacheln { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.gst .gst-k { display: flex; flex-direction: column; min-width: 0; padding: .75rem .9rem .6rem; background: linear-gradient(180deg, rgba(255, 255, 255, .045), rgba(0, 0, 0, .3));
	box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .6), inset 0 1px 0 rgba(255, 255, 255, .05), inset 2px 0 0 color-mix(in srgb, var(--gst-a) 55%, transparent); }
.gst .gst-k-l { font: 600 .72rem/1.3 var(--wp--preset--font-family--fira-sans, inherit); letter-spacing: .1em; text-transform: uppercase; color: var(--gst-m); }
.gst .gst-k-w { display: flex; flex-wrap: wrap; align-items: center; gap: .2rem .5rem; margin: .15rem 0 .2rem; font-family: var(--wp--preset--font-family--vollkorn);
	font-size: clamp(1.6rem, 1.2rem + 1vw, 2.15rem); font-weight: 700; line-height: 1.1; color: var(--gst-fg); }
.gst .gst-k-w .gz-pill { font-size: .62rem; }
.gst .gst-k-s { font-size: .84rem; line-height: 1.4; color: var(--gst-m); overflow-wrap: anywhere; }
.gst .gst-k-bild { margin-top: auto; padding-top: .55rem; }
.gst .gst-spark { display: block; width: 100%; height: 38px; }
.gst .gst-mini { display: grid; grid-template-columns: repeat(7, 1fr); gap: 3px; height: 38px; align-items: end; }
.gst .gst-mini i { display: block; height: 100%; }
.gst .gst-fuss { margin: .9rem 0 0; font-size: .85rem; color: var(--gst-m); }
/* Farben der Tagesleiste */
.gst .is-gut { --gst-t: #4fae54; } .gst .is-fast { --gst-t: #a3c24a; } .gst .is-mau { --gst-t: #e0a040; } .gst .is-schlecht { --gst-t: var(--gst-rot); } .gst .is-leer { --gst-t: rgba(255, 255, 255, .1); }
.gst .gst-mini i, .gst .gst-tag-b, .gst .gst-legende i { background: linear-gradient(180deg, rgba(255, 255, 255, .22), transparent 40%, rgba(0, 0, 0, .25)), var(--gst-t); box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .45); }
/* 30 Tage */
.gst .gst-tage-zahlen { display: flex; flex-wrap: wrap; gap: .3rem 1.6rem; margin: 0 0 .9rem; color: var(--gst-m); }
.gst .gst-tage-zahlen b { font-family: var(--wp--preset--font-family--vollkorn); font-size: 1.35rem; color: var(--gst-fg); margin-right: .2rem; }
.gst .gst-leise { font-size: .82rem; align-self: center; }
.gst .gst-leiste { display: grid; grid-template-columns: repeat(30, minmax(0, 1fr)); gap: 4px; padding-top: 12px; }
.gst .gst-tag { position: relative; height: 52px; outline: none; cursor: default; }
.gst .gst-tag-b { position: absolute; inset: 0; transition: filter .15s, transform .15s; }
.gst .gst-tag:hover .gst-tag-b, .gst .gst-tag:focus-visible .gst-tag-b { filter: brightness(1.3); transform: scaleY(1.06); }
.gst .gst-tag:focus-visible { box-shadow: 0 0 0 2px var(--gst-a); }
.gst .gst-tag-kap { position: absolute; left: 50%; top: -11px; width: 8px; height: 8px; margin-left: -4px; transform: rotate(45deg); background: var(--gst-a); box-shadow: 0 0 6px var(--gst-a); }
.gst .gst-tag-crash { position: absolute; left: 50%; bottom: 6px; width: 8px; height: 8px; margin-left: -4px; border-radius: 50%; background: var(--gst-rot); box-shadow: 0 0 0 2px rgba(0, 0, 0, .7); }
.gst .gst-tag-tip { position: absolute; z-index: 5; bottom: calc(100% + 16px); left: 50%; transform: translateX(-50%); display: none; width: max-content; max-width: 260px;
	padding: .45rem .65rem; font-size: .82rem; line-height: 1.45; color: var(--gst-fg); background: rgba(var(--sw-bg-rgb, 20, 17, 14), .97);
	border: 1px solid color-mix(in srgb, var(--gst-a) 45%, transparent); box-shadow: 0 8px 20px rgba(0, 0, 0, .6); pointer-events: none; }
.gst .gst-tag.is-links .gst-tag-tip { left: 0; transform: none; } .gst .gst-tag.is-rechts .gst-tag-tip { left: auto; right: 0; transform: none; }
.gst .gst-tag:hover .gst-tag-tip, .gst .gst-tag:focus .gst-tag-tip { display: block; }
.gst .gst-leiste-achse { display: flex; justify-content: space-between; margin-top: .35rem; font-size: .8rem; color: var(--gst-m); }
.gst .gst-legende { display: flex; flex-wrap: wrap; gap: .3rem 1.1rem; margin: .8rem 0 0; font-size: .82rem; color: var(--gst-m); }
.gst .gst-legende span { display: inline-flex; align-items: center; gap: .4rem; }
.gst .gst-legende i { display: inline-block; width: .8rem; height: .8rem; }
.gst .gst-legende i.gst-l-crash { border-radius: 50%; background: var(--gst-rot); width: .55rem; height: .55rem; }
.gst .gst-legende i.gst-l-kap { transform: rotate(45deg); background: var(--gst-a); width: .5rem; height: .5rem; box-shadow: none; }
/* Verlauf */
.gst .gst-zr { display: inline-flex; box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--gst-a) 40%, transparent); background: rgba(0, 0, 0, .35); }
.gst .gst-zr button { font: 600 .85rem/1 var(--wp--preset--font-family--fira-sans, inherit); color: var(--gst-fg); background: none; border: 0; padding: .6rem .95rem; min-height: 40px; cursor: pointer; }
.gst .gst-zr button + button { box-shadow: inset 1px 0 0 color-mix(in srgb, var(--gst-a) 30%, transparent); }
.gst .gst-zr button:hover { background: color-mix(in srgb, var(--gst-a) 14%, transparent); }
.gst .gst-zr button[aria-pressed="true"] { color: #140f0a; background: linear-gradient(180deg, color-mix(in srgb, var(--gst-a) 85%, #fff), var(--gst-a)); text-shadow: none; }
.gst .gst-zr button:focus-visible { outline: 2px solid var(--gst-a); outline-offset: 2px; }
.gst .gst-zr-span { margin-left: auto; font-size: .85rem; color: var(--gst-m); }
.gst .gst-dgs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
.gst .gst-verlauf.is-laedt .gst-dg-flaeche { opacity: .45; transition: opacity .2s; }
.gst .gst-dg { margin: 0 !important; padding: 0 0 .5rem !important; }
.gst .gst-dg > h3 { display: flex; align-items: baseline; flex-wrap: wrap; gap: .1rem .5rem; padding-right: .6rem !important; }
.gst .gst-dg > h3 small { font: 400 .8rem/1.3 var(--wp--preset--font-family--fira-sans, inherit); color: var(--gst-m); text-shadow: none; }
.gst .gst-dg-gross { margin-left: auto; align-self: center; font: 600 .7rem/1 var(--wp--preset--font-family--fira-sans, inherit); letter-spacing: .08em; text-transform: uppercase;
	color: var(--gst-m); background: rgba(0, 0, 0, .3); border: 1px solid color-mix(in srgb, var(--gst-a) 35%, transparent); padding: .4rem .55rem; cursor: zoom-in; }
.gst .gst-dg-gross:hover, .gst .gst-dg-gross:focus-visible { color: var(--gst-a); border-color: var(--gst-a); outline: none; }
.gst .gst-dg-zahlen { display: flex; flex-wrap: wrap; gap: .1rem 1.1rem; min-height: 1.5rem; margin: 0 .9rem .3rem; font-size: .86rem; color: var(--gst-m); }
.gst .gst-dg-zahlen b { font-family: var(--wp--preset--font-family--vollkorn); font-size: 1.1rem; color: var(--gst-fg); }
.gst .gst-dg-flaeche { position: relative; height: 270px; margin: 0 .4rem; }
.gst .gst-dg-flaeche svg { display: block; width: 100%; height: 100%; touch-action: pan-y; cursor: crosshair; overflow: visible; }
.gst .gst-dg-flaeche svg text { font: 12px var(--wp--preset--font-family--fira-sans, system-ui, sans-serif); fill: var(--gst-m); }
.gst .gst-dg-leer { position: absolute; inset: 0; display: grid; place-items: center; color: var(--gst-m); font-size: .9rem; }
.gst .gst-tip { position: absolute; z-index: 4; top: 6px; pointer-events: none; min-width: 9rem; padding: .45rem .65rem; font-size: .82rem; line-height: 1.5; white-space: nowrap;
	color: var(--gst-fg); background: rgba(var(--sw-bg-rgb, 20, 17, 14), .96); border: 1px solid color-mix(in srgb, var(--gst-a) 45%, transparent); box-shadow: 0 8px 20px rgba(0, 0, 0, .6); }
.gst .gst-tip[hidden] { display: none; }
.gst .gst-tip i { display: inline-block; width: .7em; height: .7em; margin-right: .4em; vertical-align: -.05em; }
.gst .gst-tip .gst-tip-t { color: var(--gst-a); font-weight: 600; }
.gst .gst-tip .gst-tip-warn { color: var(--gst-rot); } .gst .gst-tip .gst-tip-kap { color: var(--gst-a); white-space: normal; display: block; max-width: 18rem; }
.gst .gst-dg-leg { display: flex; flex-wrap: wrap; gap: .25rem 1rem; margin: .4rem .9rem 0; font-size: .8rem; color: var(--gst-m); }
.gst .gst-dg-leg span { display: inline-flex; align-items: center; gap: .4rem; }
.gst .gst-dg-leg i { display: inline-block; width: 1rem; height: 3px; }
.gst .gst-hinweis { margin: .7rem 0 0; font-size: .82rem; color: var(--gst-m); }
/* Neustarts */
.gst .gst-neustarts .gst-kacheln { margin-bottom: 1rem; }
.gst .gst-starts { list-style: none; margin: 0; padding: 0; }
.gst .gst-starts li { display: grid; grid-template-columns: 11.5rem 10.5rem minmax(0, 1fr) auto; gap: .2rem .9rem; align-items: center; padding: .5rem .6rem;
	border-bottom: 1px solid color-mix(in srgb, var(--gst-a) 14%, transparent); font-size: .92rem; }
.gst .gst-starts li:nth-child(even) { background: rgba(255, 255, 255, .025); }
.gst .gst-starts li.is-absturz { box-shadow: inset 3px 0 0 var(--gst-rot); }
.gst .gst-starts li.is-jetzt { box-shadow: inset 3px 0 0 var(--gst-gruen); }
.gst .gst-starts time { font-weight: 600; color: var(--gst-fg); }
.gst .gst-starts .gz-pill { justify-self: start; }
.gst .gst-hs { color: var(--gst-m); font-size: .85rem; text-align: right; }
.gst .gst-mehr summary { cursor: pointer; padding: .6rem; color: var(--gst-a); font-weight: 600; font-size: .9rem; }
.gst .gst-fussnote { margin: .9rem 0 0; font-size: .82rem; color: var(--gst-m); max-width: 62rem; }
.gst .gst-kapitel { margin: 0 0 1rem; }
.gst .gst-welt > .sw-muted { margin-top: 0; }
@media (max-width: 1000px) {
	.gst .gst-kacheln { grid-template-columns: repeat(2, minmax(0, 1fr)); }
	.gst .gst-dgs { grid-template-columns: minmax(0, 1fr); }
	.gst .gst-starts li { grid-template-columns: 10.5rem auto minmax(0, 1fr); }
	.gst .gst-hs { grid-column: 1 / -1; text-align: left; }
}
@media (max-width: 640px) {
	.gst .gz-card { padding: .6rem .55rem !important; }
	.gst h2.gst-band { margin: -.6rem -.55rem .8rem !important; padding-left: 3.2rem !important; font-size: 1.05rem; }
	.gst .gst-za { margin-left: 0; }
	.gst .gst-kacheln { gap: 8px; }
	.gst .gst-kopf .gst-kacheln { grid-template-columns: minmax(0, 1fr); }
	.gst .gst-kopf .gst-k { display: grid; grid-template-columns: minmax(0, 1fr) 38%; column-gap: .8rem; align-items: start; }
	.gst .gst-kopf .gst-k > :not(.gst-k-bild) { grid-column: 1; }
	.gst .gst-kopf .gst-k-bild { grid-column: 2; grid-row: 1 / span 4; align-self: center; padding: 0; }
	.gst .gst-k { padding: .6rem .65rem .5rem; }
	.gst .gst-k-w { font-size: 1.55rem; }
	.gst .gst-tage-zahlen { gap: .1rem 1rem; font-size: .9rem; }
	.gst .gst-tage-zahlen b { font-size: 1.15rem; }
	.gst .gst-dg > h3 { position: relative; padding-right: 3rem !important; }
	.gst .gst-dg-gross { position: absolute; right: .5rem; top: 50%; transform: translateY(-50%); font-size: 0; padding: .45rem .55rem; min-width: 34px; min-height: 34px; }
	.gst .gst-dg-gross::before { content: "⤢"; font-size: 1.05rem; line-height: 1; }
	.gst .gst-dg-zahlen { margin: 0 .6rem .3rem; gap: 0 .8rem; }
	.gst .gst-leiste { gap: 2px; }
	.gst .gst-tag { height: 44px; }
	.gst .gst-tag-crash, .gst .gst-tag-kap { width: 6px; height: 6px; margin-left: -3px; }
	.gst .gst-dg-flaeche { height: 230px; margin: 0 .1rem; }
	.gst .gst-zr-span { margin-left: 0; width: 100%; }
	.gst .gst-starts li { grid-template-columns: auto minmax(0, 1fr); padding: .5rem .45rem; font-size: .88rem; }
	.gst .gst-starts time, .gst .gst-hs { grid-column: 1 / -1; }
	.gst .gst-starts time { white-space: nowrap; }
}
</style>
CSS;
}
