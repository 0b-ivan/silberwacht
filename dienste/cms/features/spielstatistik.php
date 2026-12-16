<?php
/*
 * Silberwacht – Funktion „spielstatistik“: Meine Statistik ([sw_meine_statistik], Seite /meine-statistik/) und der Streifen
 * „Deine Statistik“ auf der Startseite für Angemeldete (features/willkommen.php ruft sw_st_streifen_html()).
 * Nur für Angemeldete, nur die Charaktere des eigenen Spielkontos (Spielkonto = Benutzername).
 *  - Spielzeit: gesamt und je Charakter, Zeit auf der aktuellen Stufe, Spielzeit je Tag (14 Tage), Spieltage und Serie,
 *    liebste Tageszeit/Wochentag, spielreichster Tag, Zuwachs seit dem letzten Besuch.
 *    Aufzeichnung: stündlich die Gesamtspielzeit je Website-Nutzer in {prefix}sw_st_zeit (nur wenn sie sich geändert hat).
 *    Für Tage vor der ersten Aufzeichnung gelten die stündlichen Ruhm-Buchungen „N Stunden Spielzeit“ (auf volle Stunden genau).
 *  - Tempo: Stunden je Stufe, Schätzung bis zur nächsten Stufe (Erfahrung auf der Stufe / Zeit auf der Stufe).
 *  - Taten: Quests, Erfolge, Siege, Tode, Gold; Silberwacht-eigenes aus dem Ruhm-Verlauf (Kopfgeld, seltene Gegner, Belagerungen …).
 *  - Vergleich: gegen die Bots derselben Stufe und Rang unter den echten Spielern.
 *  - Meilensteine: erschaffen, Stufen-Erfolge, erstes Kopfgeld …
 *  - Alle Spielzähler: die Statistik des Clients (character_achievement_progress), Namen aus spielstatistik.json
 *    (aus Achievement.dbc/Achievement_Criteria.dbc/Achievement_Category.dbc: {kat: Reihenfolge, a: Zähler-ID => [Name, Gruppe,
 *    Untergruppe, Reihenfolge, Geld 0/1, s = Summe | m = Höchstwert der Kriterien], k: Kriterium => Zähler-ID}).
 */
defined('ABSPATH') || exit;

const SW_ST_PAGE = 'meine-statistik';
const SW_ST_DB_VER = '1';
const SW_ST_TAGE = 14;
const SW_ST_HALTEN = 400;          // Tage, die die Aufzeichnung bleibt
// Zähler-IDs (Achievement.dbc) der wichtigsten Statistiken
const SW_ST_Z = ['tode' => 60, 'siege' => 1197, 'quests' => 98, 'schaden' => 197, 'treffer' => 193, 'gold' => 328, 'flug' => 349];
// Erfolge „Stufe 10 … 80“
const SW_ST_STUFEN = [6 => 10, 7 => 20, 8 => 30, 9 => 40, 10 => 50, 11 => 60, 12 => 70, 13 => 80];
const SW_ST_TATEN = ['sw_kopfgeld' => ['Kopfgelder', 'ability_hunter_snipershot'], 'sw_selten' => ['Seltene Gegner', 'ability_hunter_beastcall'],
    'sw_boss' => ['Bosse', 'achievement_boss_ragnaros'], 'sw_belagerung' => ['Belagerungen', 'ability_warrior_battleshout'],
    'sw_wochenaufgabe' => ['Wochenaufgaben', 'achievement_quests_completed_06']];

function sw_st_url(string $held = '', string $anker = ''): string {
    $u = home_url('/' . SW_ST_PAGE . '/');
    if ($held !== '') $u = add_query_arg('held', rawurlencode($held), $u);
    return $u . ($anker !== '' ? '#' . $anker : '');
}

function sw_st_t(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_st_zeit';
}

function sw_st_install(): void {
    if (get_option('sw_st_db_ver') === SW_ST_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_st_t() . " (
  user_id bigint(20) unsigned NOT NULL,
  ts int(10) unsigned NOT NULL,
  sek int(10) unsigned NOT NULL,
  PRIMARY KEY  (user_id,ts)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_st_db_ver', SW_ST_DB_VER, false);
}

/** Stündlich: Gesamtspielzeit je Website-Nutzer festhalten (nur bei Veränderung). */
function sw_st_aufzeichnen(): int {
    global $wpdb;
    sw_st_install();
    update_option('sw_st_zuletzt', time(), false);
    if (!function_exists('sw_ruhm_accounts') || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return 0;
    $acc = sw_ruhm_accounts($db);
    mysqli_close($db);
    $t = sw_st_t();
    $ts = intdiv(time(), 3600) * 3600;
    $n = 0;
    foreach ($acc as $a) {
        if ((int) $a['total'] <= 0) continue;
        $alt = $wpdb->get_var($wpdb->prepare("SELECT sek FROM $t WHERE user_id = %d ORDER BY ts DESC LIMIT 1", $a['user']));
        if ($alt !== null && (int) $alt === (int) $a['total']) continue;
        $wpdb->replace($t, ['user_id' => $a['user'], 'ts' => $ts, 'sek' => (int) $a['total']]);
        $n++;
    }
    $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE ts < %d", time() - SW_ST_HALTEN * DAY_IN_SECONDS));
    return $n;
}
add_action('sw_st_aufzeichnen', 'sw_st_aufzeichnen');
add_action('init', function () {
    if (!wp_next_scheduled('sw_st_aufzeichnen')) wp_schedule_event(time() + 90, 'hourly', 'sw_st_aufzeichnen');
});

function sw_st_dauer(int $sek, bool $kurz = false): string {
    $sek = max(0, $sek);
    $h = intdiv($sek, 3600);
    $m = intdiv($sek % 3600, 60);
    if ($h <= 0) return $m . ' min';
    return number_format_i18n($h) . ' Std' . (!$kurz && $h < 100 && $m ? ' ' . $m . ' min' : '');
}

function sw_st_geld(int $kupfer): string {
    return function_exists('sw_p_money') ? sw_p_money(max(0, $kupfer)) : number_format_i18n($kupfer / 10000, 2) . ' Gold';
}

/** Namen der Spielzähler (spielstatistik.json), einmal je Aufruf. */
function sw_st_namen(): array {
    static $d = null;
    if ($d === null) {
        $f = __DIR__ . '/spielstatistik.json';
        $d = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        $d += ['kat' => [], 'a' => [], 'k' => []];
    }
    return $d;
}

/** Eigene Charaktere [guid => Zeile], der zuletzt gespielte zuerst. */
function sw_st_chars(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $memo;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.logout_time, c.money, c.totaltime, c.leveltime, c.xp,
            c.totalKills, c.totalHonorPoints, UNIX_TIMESTAMP(c.creation_date) AS erschaffen
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) = UPPER('$u') AND UPPER(a.username) NOT LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL
        ORDER BY c.online DESC, c.logout_time DESC, c.level DESC LIMIT 20") as $r) {
        $memo[(int) $r['guid']] = $r;
    }
    mysqli_close($db);
    return $memo;
}

// ---------------------------------------------------------------- Spielzeit
/**
 * Spielzeit des Angemeldeten: ['gesamt', 'tage' => [Y-m-d => [sek, ungefaehr]], 'heute', 'woche', 'spieltage', 'serie',
 * 'bester' => [Y-m-d, sek], 'tageszeit', 'wochentag', 'seit' => sek|null]
 */
function sw_st_spielzeit(int $uid, array $chars, int $seit = 0): array {
    global $wpdb;
    if ((int) get_option('sw_st_zuletzt', 0) < time() - HOUR_IN_SECONDS) sw_st_aufzeichnen();   // falls der Cron nicht läuft
    $gesamt = array_sum(array_map(fn($c) => (int) $c['totaltime'], $chars));
    $tz = wp_timezone();
    $heute = new DateTimeImmutable('today', $tz);
    $t = sw_st_t();
    $reihe = get_option('sw_st_db_ver') === SW_ST_DB_VER
        ? $wpdb->get_results($wpdb->prepare("SELECT ts, sek FROM $t WHERE user_id = %d ORDER BY ts", $uid), ARRAY_N) : [];
    // Stand zum Zeitpunkt $T: letzte Aufzeichnung davor (die Stunde T zählt schon als „danach“)
    $stand = function (int $T) use ($reihe): ?int {
        $v = null;
        foreach ($reihe as [$ts, $sek]) {
            if ((int) $ts >= $T) break;
            $v = (int) $sek;
        }
        return $v;
    };
    // Ruhm-Buchungen „N Stunden Spielzeit“ je Tag (für die Zeit vor der Aufzeichnung), Tageszeit und Wochentag
    $ruhm = [];
    $tzeit = [0, 0, 0, 0];
    if (function_exists('mycred')) {
        $log = mycred()->log_table;
        foreach ($wpdb->get_results($wpdb->prepare("SELECT time, entry FROM $log WHERE user_id = %d AND ref = 'sw_playtime' ORDER BY time", $uid), ARRAY_N) as [$zeit, $e]) {
            $std = max(1, (int) $e);
            $tag = wp_date('Y-m-d', (int) $zeit - 1800);   // gebucht wird nach der vollen Stunde
            $ruhm[$tag] = ($ruhm[$tag] ?? 0) + $std * 3600;
            $tzeit[intdiv((int) wp_date('G', (int) $zeit - 1800), 6)] += $std;
        }
    }
    $alle = $ruhm;   // Spielzeit je Tag über alles (für den spielreichsten Tag)
    $tage = [];
    for ($i = SW_ST_TAGE - 1; $i >= 0; $i--) {
        $d = $heute->modify('-' . $i . ' days');
        $a = $d->getTimestamp();
        $b = $d->modify('+1 day')->getTimestamp();
        $key = $d->format('Y-m-d');
        $vor = $stand($a + 1);
        if ($vor !== null) {
            $nach = $i === 0 ? $gesamt : ($stand($b + 1) ?? $vor);
            $tage[$key] = [max(0, min(DAY_IN_SECONDS, $nach - $vor)), false];
            $alle[$key] = $tage[$key][0];
        } else {
            $tage[$key] = [min(DAY_IN_SECONDS, (int) ($ruhm[$key] ?? 0)), true];
        }
    }
    // Spieltage: Ruhm-Buchung „Heute im Spiel gewesen“ (ref_id = JJJJMMTT) und Tage mit gemessener Spielzeit
    $gespielt = [];
    if (function_exists('mycred')) {
        foreach ($wpdb->get_col($wpdb->prepare("SELECT ref_id FROM $log WHERE user_id = %d AND ref = 'sw_spieltag'", $uid)) as $ymd) {
            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', (string) $ymd, $m)) $gespielt[$m[1] . '-' . $m[2] . '-' . $m[3]] = true;
        }
    }
    foreach ($alle as $k => $s) if ($s > 0) $gespielt[$k] = true;
    $serie = 0;
    for ($d = isset($gespielt[$heute->format('Y-m-d')]) ? $heute : $heute->modify('-1 day'); isset($gespielt[$d->format('Y-m-d')]); $d = $d->modify('-1 day')) $serie++;
    $wtag = array_fill(0, 7, 0);
    foreach (array_keys($gespielt) as $k) $wtag[(int) (new DateTimeImmutable($k, $tz))->format('w')]++;
    arsort($alle);
    $bk = (string) array_key_first($alle);
    $werte = array_column($tage, 0);
    $vorBesuch = $seit > 0 ? $stand($seit + 1) : null;
    return ['gesamt' => $gesamt, 'tage' => $tage, 'heute' => (int) end($werte), 'woche' => array_sum(array_slice($werte, -7)),
        'spieltage' => count($gespielt), 'serie' => $serie, 'bester' => $bk !== '' && $alle[$bk] > 0 ? [$bk, (int) $alle[$bk]] : null,
        'tageszeit' => array_sum($tzeit) ? ['nachts', 'vormittags', 'nachmittags', 'abends'][array_search(max($tzeit), $tzeit, true)] : '',
        'wochentag' => count($gespielt) >= 3 ? ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'][array_search(max($wtag), $wtag, true)] : '',
        'seit' => $vorBesuch !== null ? max(0, $gesamt - $vorBesuch) : null];
}

/** Balken „Spielzeit je Tag“. */
function sw_st_balken(array $tage, bool $klein = false): string {
    $hoch = max(1, max(array_column($tage, 0)));
    $tz = wp_timezone();
    $h = '<ol class="sw-st-tage' . ($klein ? ' is-klein' : '') . '" aria-label="Spielzeit je Tag">';
    foreach ($tage as $k => [$sek, $ca]) {
        $d = new DateTimeImmutable($k, $tz);
        $h .= '<li class="' . ($sek ? '' : 'is-leer') . ($ca ? ' is-ca' : '') . '" title="' . esc_attr(wp_date('D, j. M', $d->getTimestamp()) . ': ' . ($sek ? ($ca ? 'etwa ' : '') . sw_st_dauer($sek) : 'nicht gespielt')) . '">'
            . ($klein ? '' : '<b>' . ($sek ? esc_html(number_format_i18n($sek / 3600, $sek < 36000 ? 1 : 0)) : '') . '</b>')
            . '<i style="height:' . ($sek ? max(4, round(100 * $sek / $hoch)) : 0) . '%"></i><small>' . esc_html(mb_substr(wp_date('D', $d->getTimestamp()), 0, 2)) . '</small></li>';
    }
    return $h . '</ol>';
}

// ---------------------------------------------------------------- Spieldaten
/** Je Charakter: Quests, Erfolge (Anzahl, Punkte, Daten der Stufen-Erfolge), Zähler [Zähler-ID => Wert]. */
function sw_st_spiel(array $chars): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    if (!$chars || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $memo;
    $n = sw_lm_db_names();
    $in = implode(',', array_keys($chars));
    foreach (array_keys($chars) as $g) $memo[$g] = ['quests' => 0, 'erfolge' => 0, 'punkte' => 0, 'stufen' => [], 'z' => []];
    foreach (sw_lm_rows($db, "SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_queststatus_rewarded WHERE guid IN ($in) GROUP BY guid") as $r) $memo[(int) $r['guid']]['quests'] = (int) $r['n'];
    $ach = function_exists('sw_p_data') ? (array) (sw_p_data()['achievements'] ?? []) : [];
    foreach (sw_lm_rows($db, "SELECT guid, achievement, date FROM {$n['char']}.character_achievement WHERE guid IN ($in)") as $r) {
        $g = (int) $r['guid'];
        $memo[$g]['erfolge']++;
        $memo[$g]['punkte'] += (int) ($ach[(string) $r['achievement']][1] ?? 0);
        if (isset(SW_ST_STUFEN[(int) $r['achievement']])) $memo[$g]['stufen'][SW_ST_STUFEN[(int) $r['achievement']]] = (int) $r['date'];
    }
    $nm = sw_st_namen();
    foreach (sw_lm_rows($db, "SELECT guid, criteria, counter FROM {$n['char']}.character_achievement_progress WHERE guid IN ($in) AND counter > 0") as $r) {
        $aid = $nm['k'][(string) $r['criteria']] ?? 0;
        if (!$aid) continue;
        $g = (int) $r['guid'];
        $v = (int) $r['counter'];
        $alt = $memo[$g]['z'][$aid] ?? 0;
        $memo[$g]['z'][$aid] = (($nm['a'][(string) $aid][5] ?? 's') === 'm') ? max($alt, $v) : $alt + $v;
    }
    // SW-30: Laufstrecke (mod-sw-livemap)
    if (function_exists('sw_lm_strecke')) foreach (sw_lm_strecke($db, array_keys($chars)) as $g => $st) $memo[$g]['strecke'] = $st;
    mysqli_close($db);
    return $memo;
}

/** Summe (oder Höchstwert) eines Zählers über alle eigenen Charaktere. */
function sw_st_summe(array $spiel, string $was, bool $max = false): int {
    $v = 0;
    foreach ($spiel as $s) {
        $x = isset(SW_ST_Z[$was]) ? (int) ($s['z'][SW_ST_Z[$was]] ?? 0) : (int) ($s[$was] ?? 0);
        $v = $max ? max($v, $x) : $v + $x;
    }
    return $v;
}

/** Zelle „Gelaufen“ der Tabelle je Charakter: zu Fuß (Schritte), geritten, meistbelaufene Zone. */
function sw_st_strecke_zelle(?array $st): string {
    if (!$st || !function_exists('sw_lm_km') || ($st['fuss'] + $st['reiten']) <= 0) return '<td><span class="sw-muted">–</span></td>';
    $unter = [sw_lm_schritte($st['fuss']) . ' Schritte'];
    if ($st['reiten'] >= 1) $unter[] = sw_lm_km($st['reiten']) . ' geritten';
    if ($st['zone'] && function_exists('sw_p_area')) $unter[] = 'meist ' . sw_p_area((int) $st['zone']);
    return '<td><b>' . esc_html(sw_lm_km($st['fuss'])) . '</b><br><span class="sw-muted">' . esc_html(implode(' · ', $unter)) . '</span></td>';
}

/** Laufstrecke (SW-30) über alle eigenen Charaktere: Summe eines Topfs in Metern. */
function sw_st_strecke(array $spiel, string $topf): float {
    $v = 0.0;
    foreach ($spiel as $x) $v += (float) ($x['strecke'][$topf] ?? 0);
    return $v;
}

/** Silberwacht-eigene Taten aus dem Ruhm-Verlauf: [ref => [Anzahl, erstes Mal]], dazu 'ruhm' = verdient insgesamt. */
function sw_st_taten(int $uid): array {
    global $wpdb;
    $out = ['ruhm' => 0, 'je' => []];
    if (!function_exists('mycred')) return $out;
    $log = mycred()->log_table;
    foreach ($wpdb->get_results($wpdb->prepare("SELECT ref, COUNT(*) AS n, MIN(time) AS erst, SUM(IF(creds > 0, creds, 0)) AS s FROM $log WHERE user_id = %d GROUP BY ref", $uid), ARRAY_A) as $r) {
        $out['ruhm'] += (int) $r['s'];
        $ref = strpos((string) $r['ref'], 'sw_wache') === 0 ? 'sw_wache' : (string) $r['ref'];
        $out['je'][$ref] = [($out['je'][$ref][0] ?? 0) + (int) $r['n'], min($out['je'][$ref][1] ?? PHP_INT_MAX, (int) $r['erst'])];
    }
    return $out;
}

/** Vergleich des Helden mit den Bots seiner Stufe und Rang des Kontos unter den echten Spielern: Liste fertiger Sätze (HTML). */
function sw_st_vergleich(array $held, int $quests, int $gesamt): array {
    $out = [];
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $out;
    $n = sw_lm_db_names();
    $L = (int) $held['level'];
    $bots = sw_lm_rows($db, "SELECT c.money, c.totaltime, (SELECT COUNT(*) FROM {$n['char']}.character_queststatus_rewarded q WHERE q.guid = c.guid) AS q
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) LIKE 'RNDBOT%' AND c.level = $L AND c.deleteInfos_Account IS NULL LIMIT 1500");
    $spieler = sw_lm_rows($db, "SELECT a.id, SUM(c.totaltime) AS t, MAX(c.level) AS l, UPPER(a.username) AS u FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE " . sw_echt_sql() . " AND c.deleteInfos_Account IS NULL GROUP BY a.id, a.username");
    mysqli_close($db);
    $b = fn(string $t) => '<b>' . esc_html($t) . '</b>';
    $nb = count($bots);
    if ($nb >= 5) {
        $unter = fn(string $feld, int $ich) => (int) round(100 * count(array_filter($bots, fn($x) => (int) $x[$feld] < $ich)) / $nb);
        $pq = $unter('q', $quests);
        $out[] = 'Quests: ' . esc_html($held['name']) . ' hat ' . $b(number_format_i18n($quests)) . ' erledigt – '
            . ($pq >= 100 ? 'mehr als ' . $b('alle') . ' ' : ($pq >= 50 ? 'mehr als ' . $b($pq . ' %') . ' der ' : ($pq <= 0 ? 'weniger als ' . $b('alle') . ' ' : 'weniger als ' . $b((100 - $pq) . ' %') . ' der '))) . number_format_i18n($nb) . ' Bots auf Stufe ' . $L . '.';
        $pg = $unter('money', (int) $held['money']);
        $out[] = 'Gold: ' . ($pg >= 100 ? 'reicher als ' . $b('alle') . ' Bots' : ($pg <= 0 ? 'ärmer als ' . $b('alle') . ' Bots' : ($pg >= 50 ? 'reicher als ' . $b($pg . ' %') : 'ärmer als ' . $b((100 - $pg) . ' %')) . ' der Bots')) . ' auf deiner Stufe.';
        $zeiten = array_values(array_filter(array_map(fn($x) => (int) $x['totaltime'], $bots)));
        if (count($zeiten) >= 5 && (int) $held['totaltime'] > 0) {
            sort($zeiten);
            $med = $zeiten[intdiv(count($zeiten), 2)];
            $out[] = 'Tempo: bis Stufe ' . $L . ' hast du ' . $b(sw_st_dauer((int) $held['totaltime'], true)) . ' gebraucht, die Bots im Mittel ' . $b(sw_st_dauer($med, true)) . '.';
        }
    }
    if (count($spieler) >= 2) {
        $ich = strtoupper((string) wp_get_current_user()->user_login);
        usort($spieler, fn($x, $y) => (int) $y['t'] <=> (int) $x['t']);
        $platz = array_search($ich, array_column($spieler, 'u'), true);
        if ($platz !== false) $out[] = 'Unter den Spielern: ' . $b('Platz ' . ($platz + 1) . ' von ' . count($spieler)) . ' nach Spielzeit.';
        usort($spieler, fn($x, $y) => (int) $y['l'] <=> (int) $x['l']);
        $platz = array_search($ich, array_column($spieler, 'u'), true);
        if ($platz !== false) $out[] = 'Höchste Stufe: ' . $b('Platz ' . ($platz + 1) . ' von ' . count($spieler)) . '.';
    }
    return $out;
}

/** Tempo je Charakter: [Std je Stufe, Sekunden bis zur nächsten Stufe | null]. */
function sw_st_tempo(array $chars): array {
    $out = [];
    $cap = (int) (function_exists('sw_wg_phase') ? (sw_wg_phase()['max'] ?? 0) : 0) ?: 80;
    $xp = [];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT Level, Experience FROM {$n['world']}.player_xp_for_level") as $r) $xp[(int) $r['Level']] = (int) $r['Experience'];
        mysqli_close($db);
    }
    foreach ($chars as $g => $c) {
        $L = (int) $c['level'];
        $je = $L > 1 ? (int) round(((int) $c['totaltime'] - (int) $c['leveltime']) / ($L - 1)) : 0;
        $bis = null;
        if ($L < $cap && isset($xp[$L]) && (int) $c['xp'] > 0 && (int) $c['leveltime'] >= 300) {
            $bis = (int) round(max(0, $xp[$L] - (int) $c['xp']) / ((int) $c['xp'] / (int) $c['leveltime']));
        }
        $out[$g] = [$je, $bis, $L >= $cap, isset($xp[$L]) && $xp[$L] > 0 ? min(100, round(100 * (int) $c['xp'] / $xp[$L])) : null];
    }
    return $out;
}

function sw_st_kachel(string $icon, string $wert, string $name, string $unter = ''): string {
    return '<li><img src="' . esc_url(sw_wg_icon_url($icon, 'medium')) . '" alt="" width="34" height="34" loading="lazy"><p><b>' . $wert . '</b><span>' . esc_html($name) . '</span>'
        . ($unter !== '' ? '<small>' . $unter . '</small>' : '') . '</p></li>';
}

/** Kacheln „Deine Taten“ (über alle eigenen Charaktere). */
function sw_st_kacheln(array $chars, array $spiel, array $taten, int $max = 0): string {
    $z = fn(int $x) => esc_html(number_format_i18n($x));
    $k = [];
    $k[] = sw_st_kachel('achievement_quests_completed_06', $z(sw_st_summe($spiel, 'quests')), 'Quests');
    $k[] = sw_st_kachel('achievement_level_10', $z(sw_st_summe($spiel, 'erfolge')), 'Erfolge', $z(sw_st_summe($spiel, 'punkte')) . ' Punkte');
    $fuss = sw_st_strecke($spiel, 'fuss');
    $reiten = sw_st_strecke($spiel, 'reiten');
    if ($fuss > 0 && function_exists('sw_lm_km')) $k[] = sw_st_kachel('inv_boots_08', esc_html(sw_lm_km($fuss)), 'Gelaufen', esc_html(sw_lm_schritte($fuss)) . ' Schritte');
    if ($reiten > 0 && function_exists('sw_lm_km')) $k[] = sw_st_kachel('ability_mount_ridinghorse', esc_html(sw_lm_km($reiten)), 'Geritten');
    $k[] = sw_st_kachel('ability_dualwield', $z(sw_st_summe($spiel, 'siege')), 'Siege');
    $k[] = sw_st_kachel('ability_rogue_feigndeath', $z(sw_st_summe($spiel, 'tode')), 'Tode');
    $k[] = sw_st_kachel('inv_misc_coin_01', sw_st_geld(array_sum(array_map(fn($c) => (int) $c['money'], $chars))), 'Gold im Beutel');
    foreach (SW_ST_TATEN as $ref => [$name, $icon]) {
        if (!empty($taten['je'][$ref][0])) $k[] = sw_st_kachel($icon, $z((int) $taten['je'][$ref][0]), $name);
    }
    if (!empty($taten['je']['sw_wache'][0])) $k[] = sw_st_kachel('inv_shield_06', $z((int) $taten['je']['sw_wache'][0]), 'Wachdienst-Einsätze');
    $ehre = array_sum(array_map(fn($c) => (int) $c['totalKills'], $chars));
    if ($ehre) $k[] = sw_st_kachel('achievement_pvp_h_01', $z($ehre), 'Ehrenhafte Siege');
    if ($taten['ruhm']) $k[] = sw_st_kachel(defined('SW_WG_RUHM_ICON') ? SW_WG_RUHM_ICON : 'inv_misc_coin_02', $z((int) $taten['ruhm']), 'Ruhm verdient');
    if ($max) $k = array_slice($k, 0, $max);
    return '<ul class="sw-st-kacheln">' . implode('', $k) . '</ul>';
}

// ---------------------------------------------------------------- Streifen auf der Startseite
function sw_st_streifen_html(int $seit = 0): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('spielstatistik') || !is_user_logged_in()) return '';
    $chars = sw_st_chars();
    if (!$chars) return '';
    $uid = get_current_user_id();
    $zeit = sw_st_spielzeit($uid, $chars, $seit);
    $spiel = sw_st_spiel($chars);
    $taten = sw_st_taten($uid);
    $held = reset($chars);
    $key = 'sw_st_vgl_' . $uid;
    $vgl = get_transient($key);
    if (!is_array($vgl)) {
        $vgl = sw_st_vergleich($held, (int) ($spiel[(int) $held['guid']]['quests'] ?? 0), $zeit['gesamt']);
        set_transient($key, $vgl, 10 * MINUTE_IN_SECONDS);
    }
    $unter = [];
    if ($zeit['seit']) $unter[] = '<em class="is-up">+' . esc_html(sw_st_dauer($zeit['seit'])) . '</em> seit deinem Besuch';
    if ($zeit['heute']) $unter[] = 'heute ' . esc_html(sw_st_dauer($zeit['heute']));
    $unter[] = number_format_i18n($zeit['spieltage']) . ($zeit['spieltage'] === 1 ? ' Spieltag' : ' Spieltage') . ($zeit['serie'] > 1 ? ', ' . $zeit['serie'] . ' in Folge' : '');
    return '<section class="sw-wk-seite sw-st-streifen" aria-labelledby="sw-st-streifen-h"><h2 id="sw-st-streifen-h">Deine Statistik <small><a href="' . esc_url(sw_st_url()) . '">alle Zahlen →</a></small></h2>'
        . '<div class="sw-st-zwei"><div class="sw-st-zeit"><p class="sw-st-gross"><span>Spielzeit</span><b>' . esc_html(sw_st_dauer($zeit['gesamt'])) . '</b></p>'
        . '<p class="sw-wk-klein">' . implode(' · ', $unter) . '</p>' . sw_st_balken($zeit['tage'], true)
        . '<p class="sw-st-achse">Spielzeit je Tag, letzte ' . SW_ST_TAGE . ' Tage · diese Woche ' . esc_html(sw_st_dauer($zeit['woche'], true)) . '</p></div>'
        . '<div class="sw-st-taten">' . sw_st_kacheln($chars, $spiel, $taten, 6)
        . ($vgl ? '<p class="sw-wk-klein sw-st-vgl">' . $vgl[0] . '</p>' : '') . '</div></div></section>';
}

// ---------------------------------------------------------------- Seite
add_shortcode('sw_meine_statistik', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('spielstatistik')) return '';
    if (!is_user_logged_in()) {
        return sw_p_notice('Bitte <a href="' . esc_url(wp_login_url(sw_st_url())) . '">melde dich an</a> – mit deinem Spiel-Account. Dann siehst du hier deine Spielzeit und deine Zahlen.');
    }
    if (!headers_sent()) nocache_headers();
    $chars = sw_st_chars();
    if (!$chars) return function_exists('sw_leer') ? sw_leer('held', ['text' => 'Sobald dein erster Held unterwegs ist, füllt sich diese Seite.'])
        : sw_p_notice('Auf deinem Spiel-Account gibt es noch keine Charaktere – sobald du spielst, füllt sich diese Seite.');
    $uid = get_current_user_id();
    $seit = (int) get_user_meta($uid, 'sw_besuch_davor', true);
    $zeit = sw_st_spielzeit($uid, $chars, $seit);
    $spiel = sw_st_spiel($chars);
    $taten = sw_st_taten($uid);
    $tempo = sw_st_tempo($chars);
    $z = fn($x) => esc_html(number_format_i18n((int) $x));
    $tz = wp_timezone();
    $datum = fn(int $ts) => esc_html(wp_date('j. F Y', $ts));

    // ---- Spielzeit
    $ungefaehr = (bool) array_filter($zeit['tage'], fn($t) => $t[1] && $t[0] > 0);
    $h = '<div class="sw-st"><section class="sw-st-teil" id="spielzeit"><h2>Spielzeit</h2><ul class="sw-st-gross-reihe">'
        . '<li><span>Gesamt</span><b>' . esc_html(sw_st_dauer($zeit['gesamt'])) . '</b></li>'
        . '<li><span>Heute</span><b>' . esc_html(sw_st_dauer($zeit['heute'])) . '</b></li>'
        . '<li><span>Letzte 7 Tage</span><b>' . esc_html(sw_st_dauer($zeit['woche'])) . '</b></li>'
        . '<li><span>Spieltage</span><b>' . $z($zeit['spieltage']) . '</b>' . ($zeit['serie'] > 1 ? '<small>' . (int) $zeit['serie'] . ' in Folge</small>' : '') . '</li>'
        . ($zeit['seit'] !== null ? '<li><span>Seit deinem letzten Besuch</span><b>+' . esc_html(sw_st_dauer($zeit['seit'])) . '</b></li>' : '') . '</ul>'
        . '<h3>Je Tag <small>Stunden, letzte ' . SW_ST_TAGE . ' Tage</small></h3>' . sw_st_balken($zeit['tage']);
    $saetze = [];
    if ($zeit['tageszeit'] !== '') $saetze[] = 'Am liebsten spielst du <b>' . esc_html($zeit['tageszeit']) . '</b>' . ($zeit['wochentag'] !== '' ? ', am häufigsten an einem <b>' . esc_html($zeit['wochentag']) . '</b>' : '') . '.';
    if ($zeit['bester']) $saetze[] = 'Dein spielreichster Tag war der <b>' . $datum((new DateTimeImmutable($zeit['bester'][0], $tz))->getTimestamp()) . '</b> mit ' . esc_html(sw_st_dauer($zeit['bester'][1])) . '.';
    if ($ungefaehr) $saetze[] = '<span class="sw-muted">Blasse Balken sind auf volle Stunden gerundet – die genaue Aufzeichnung läuft erst seit Kurzem.</span>';
    if ($saetze) $h .= '<p class="sw-st-satz">' . implode(' ', $saetze) . '</p>';

    // je Charakter mit Tempo
    $hoch = max(1, max(array_map(fn($c) => (int) $c['totaltime'], $chars)));
    $zeilen = '';
    foreach ($chars as $g => $c) {
        [$je, $bis, $amZiel, $pxp] = $tempo[$g];
        $farbe = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][1] ?? '#ccc') : '#ccc';
        $zeilen .= '<tr><td><a href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $c['name']) . '/')) . '" style="color:' . esc_attr($farbe) . '">' . esc_html($c['name']) . '</a>'
            . ' <span class="sw-muted">Stufe ' . (int) $c['level'] . '</span></td>'
            . '<td class="sw-st-b"><span><i style="width:' . max(2, round(100 * (int) $c['totaltime'] / $hoch)) . '%;background:' . esc_attr($farbe) . '"></i></span>' . esc_html(sw_st_dauer((int) $c['totaltime'])) . '</td>'
            . '<td>' . esc_html(sw_st_dauer((int) $c['leveltime'])) . ($pxp !== null && !$amZiel ? ' <span class="sw-muted">' . (int) $pxp . ' % der Stufe</span>' : '') . '</td>'
            . '<td>' . ($je ? ($je < 60 ? 'unter 1 min' : esc_html(sw_st_dauer($je))) : '–') . '</td>'
            . '<td>' . ($amZiel ? '<span class="sw-muted">Höchststufe erreicht</span>' : ($bis !== null ? 'in etwa ' . esc_html(sw_st_dauer($bis)) : '<span class="sw-muted">noch zu wenig gespielt</span>')) . '</td>'
            . sw_st_strecke_zelle($spiel[$g]['strecke'] ?? null) . '</tr>';
    }
    $h .= '<h3>Je Charakter <small>mit Tempo</small></h3><div class="sw-table-wrap"><table class="sw-table sw-st-tab"><thead><tr><th>Held</th><th>Spielzeit</th><th>Auf dieser Stufe</th><th>Ø je Stufe</th><th>Nächste Stufe</th><th>Gelaufen</th></tr></thead><tbody>'
        . $zeilen . '</tbody></table></div><p class="sw-muted">Die Schätzung rechnet mit dem Tempo auf der laufenden Stufe (Erfahrung je gespielter Stunde). „Gelaufen“ zählt nur echte Bewegung zu Fuß (kein Teleport, kein Flugmeister, kein Schiff), ein Schritt = 0,75 m.</p></section>';

    // ---- Taten
    $h .= '<section class="sw-st-teil" id="taten"><h2>Taten <small>alle deine Charaktere zusammen</small></h2>' . sw_st_kacheln($chars, $spiel, $taten);
    $mehr = [];
    if ($x = sw_st_summe($spiel, 'gold')) $mehr[] = ['Erhaltenes Gold insgesamt', sw_st_geld($x)];
    if ($x = sw_st_summe($spiel, 'flug')) $mehr[] = ['Benutzte Flugrouten', $z($x)];
    if ($x = array_sum(array_map(fn($c) => (int) $c['totalHonorPoints'], $chars))) $mehr[] = ['Ehre', $z($x)];
    $fuss = sw_st_strecke($spiel, 'fuss');
    if ($fuss > 0 && $zeit['gesamt'] > 3600 && function_exists('sw_lm_km')) $mehr[] = ['Gelaufen je Spielstunde', esc_html(sw_lm_km($fuss / ($zeit['gesamt'] / 3600)))];
    $etappe = null;
    foreach ($spiel as $g => $x) if (!empty($x['strecke']['etappe']) && (!$etappe || $x['strecke']['etappe'][1] > $etappe[1])) $etappe = $x['strecke']['etappe'] + [2 => $chars[$g]['name'] ?? ''];
    if ($etappe) $mehr[] = ['Weiteste Tagesetappe', esc_html(sw_lm_km($etappe[1]) . ' (' . $etappe[2] . ', ' . wp_date('j. M', strtotime($etappe[0] . ' 12:00')) . ')')];
    $tode = sw_st_summe($spiel, 'tode');
    if ($tode && $zeit['gesamt'] > 3600) $mehr[] = ['Tode je Spielstunde', esc_html(number_format_i18n($tode / ($zeit['gesamt'] / 3600), 1))];
    $q = sw_st_summe($spiel, 'quests');
    if ($q && $zeit['gesamt'] > 3600) $mehr[] = ['Quests je Spielstunde', esc_html(number_format_i18n($q / ($zeit['gesamt'] / 3600), 1))];
    if ($mehr) $h .= '<dl class="sw-st-dl">' . implode('', array_map(fn($x) => '<div><dt>' . esc_html($x[0]) . '</dt><dd>' . $x[1] . '</dd></div>', $mehr)) . '</dl>';
    $h .= '</section>';

    // ---- Vergleich
    $held = reset($chars);
    $vgl = sw_st_vergleich($held, (int) ($spiel[(int) $held['guid']]['quests'] ?? 0), $zeit['gesamt']);
    if ($vgl) $h .= '<section class="sw-st-teil" id="vergleich"><h2>Vergleich <small>' . esc_html($held['name']) . ' gegen die Bots und die anderen Spieler</small></h2><ul class="sw-st-liste">'
        . implode('', array_map(fn($s) => '<li>' . $s . '</li>', $vgl)) . '</ul></section>';

    // ---- Meilensteine
    $ms = [[(int) strtotime((string) wp_get_current_user()->user_registered . ' UTC'), 'Konto auf Silberwacht angelegt']];
    foreach ($chars as $g => $c) {
        if ((int) $c['erschaffen'] > 0) $ms[] = [(int) $c['erschaffen'], esc_html($c['name']) . ' erschaffen'];
        foreach ($spiel[$g]['stufen'] ?? [] as $st => $ts) $ms[] = [(int) $ts, esc_html($c['name']) . ' erreicht <b>Stufe ' . (int) $st . '</b>'];
    }
    foreach (['sw_kopfgeld' => 'Erstes Kopfgeld kassiert', 'sw_selten' => 'Ersten seltenen Gegner erlegt', 'sw_boss' => 'Ersten Boss bezwungen', 'sw_belagerung' => 'Erste Stadtbelagerung mitgekämpft',
        'sw_wache' => 'Erster Wachdienst', 'sw_wochenaufgabe' => 'Erste Wochenaufgabe geschafft'] as $ref => $text) {
        if (!empty($taten['je'][$ref][1])) $ms[] = [(int) $taten['je'][$ref][1], esc_html($text)];
    }
    if ($zeit['bester']) $ms[] = [(new DateTimeImmutable($zeit['bester'][0] . ' 23:59', $tz))->getTimestamp(), 'Spielreichster Tag: <b>' . esc_html(sw_st_dauer($zeit['bester'][1])) . '</b>'];
    usort($ms, fn($a, $b) => $b[0] <=> $a[0]);
    $h .= '<section class="sw-st-teil" id="meilensteine"><h2>Meilensteine</h2><ol class="sw-st-ms">' . implode('', array_map(fn($m) => '<li><time datetime="' . esc_attr(gmdate('c', $m[0])) . '">'
        . esc_html(wp_date('j. M Y', $m[0])) . '</time><span>' . $m[1] . '</span></li>', array_slice($ms, 0, 14))) . '</ol></section>';

    // ---- Alle Spielzähler je Charakter
    $wunsch = mb_strtolower(sanitize_text_field(rawurldecode((string) ($_GET['held'] ?? ''))));
    $guid = (int) array_key_first($chars);
    foreach ($chars as $g => $c) if ($wunsch !== '' && mb_strtolower((string) $c['name']) === $wunsch) $guid = $g;   // nur eigene Charaktere
    $reiter = '';
    foreach ($chars as $g => $c) {
        $reiter .= '<a class="sw-st-reiter' . ($g === $guid ? ' is-an' : '') . '" href="' . esc_url(sw_st_url((string) $c['name'], 'zaehler')) . '">' . esc_html($c['name']) . ' <small>Stufe ' . (int) $c['level'] . '</small></a>';
    }
    $nm = sw_st_namen();
    $gruppen = [];
    foreach ($spiel[$guid]['z'] ?? [] as $aid => $wert) {
        $a = $nm['a'][(string) $aid] ?? null;
        if (!$a || $wert <= 0) continue;
        $gruppen[$a[1]][] = [$a[3], $a[2], $a[0], $a[4] ? sw_st_geld((int) $wert) : $z($wert)];
    }
    $liste = '';
    foreach ($nm['kat'] as $kat) {
        if (empty($gruppen[$kat])) continue;
        usort($gruppen[$kat], fn($x, $y) => [$x[1], $x[0]] <=> [$y[1], $y[0]]);
        $rows = '';
        $unter = null;
        foreach ($gruppen[$kat] as [$ord, $sub, $name, $wert]) {
            if ($sub !== $unter && $sub !== '') $rows .= '<tr class="is-unter"><th colspan="2">' . esc_html($sub) . '</th></tr>';
            $unter = $sub;
            $rows .= '<tr><td>' . esc_html($name) . '</td><td>' . $wert . '</td></tr>';
        }
        $liste .= '<details class="sw-st-kat"' . (in_array($kat, ['Charakter', 'Kampf', 'Siege', 'Tode', 'Quests'], true) ? ' open' : '') . '><summary>' . esc_html($kat) . ' <small>' . count($gruppen[$kat]) . '</small></summary>'
            . '<table class="sw-table sw-st-ztab"><tbody>' . $rows . '</tbody></table></details>';
    }
    $h .= '<section class="sw-st-teil" id="zaehler"><h2>Alle Spielzähler <small>wie im Spiel unter „Statistik“</small></h2><nav class="sw-st-reiterleiste" aria-label="Deine Charaktere">' . $reiter . '</nav>'
        . ($liste !== '' ? $liste : '<p class="sw-muted">Für ' . esc_html($chars[$guid]['name']) . ' hat das Spiel noch nichts gezählt.</p>')
        . '<p class="sw-muted">Das Spiel schreibt diese Zähler beim Speichern des Charakters – sie hinken dem Geschehen ein paar Minuten hinterher.</p></section>';
    return $h . '</div>';
});

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('sw_sw_asset')) return;
    if (is_page(SW_ST_PAGE) || (is_front_page() && is_user_logged_in() && function_exists('sw_sw_on') && sw_sw_on('spielstatistik'))) {
        wp_enqueue_style('sw-st', sw_sw_asset('spielstatistik.css'), [], null);
    }
});
