<?php
/*
 * Funktion „Abzeichen“ ([sw_abzeichen], Seite /abzeichen/).
 * Abzeichen für Website-Konten (nie für Bots), berechnet einmal pro Stunde (sw_abz_takt) in die Tabelle wp_sw_abz
 * (user_id, abzeichen, stufe 0–3, wert, seit). Stufen werden nie aberkannt. Nichts wird in Spieltabellen geschrieben.
 * Datenquellen (Website-Nutzer ↔ Spielkonto wie sw-ruhm.php: Login = Account-Name):
 *   verteidiger_<Stadt>  Anwesenheit bei Belagerungen als Charakter der eigenen Fraktion: wp_sw_wa_siege (Wochenaufgaben)
 *                        + myCred sw_belagerung (sw-ruhm, Charaktername und Stadt aus dem Buchungstext)
 *   bestienjaeger        myCred sw_selten (ref_id = Feed-ID) ∩ wp_sw_bs_kills (Bestiarium: seltene zähmbare Bestien) + wp_sw_wa_feed (bestie = 1)
 *   boss                 myCred sw_boss + wp_sw_wa_feed (boss)
 *   erzfeind             Summe character_nemesis_monthly_kills.kill_count der eigenen Charaktere
 *   erfolge, gipfel      character_achievement (verschiedene Erfolge), höchste characters.level
 *   veteran              älteres von acore_auth.account.joindate und Website-Registrierung
 *   wochenheld           wp_sw_wa_done (alle Wochenaufgaben einer Woche, sw_wa_heldenwochen())
 *   raetsel              Nutzer-Meta sw_rt_<Woche> mit allen Antworten richtig
 *   stammgast            eigene Themen + Antworten in der Taverne (Beitragstyp sw_taverne; Bots schreiben mit Nutzer 0)
 *   werber               myCred sw_werben beim Werber (geworbener Freund hat Stufe 20 erreicht)
 *   festgast/eierjaeger/adventskind  Nutzer-Meta sw_fa_* der Fest-Mitmachaktionen
 * Anzeige: Katalog + „Deine Abzeichen“ auf /abzeichen/, kleine Symbole neben dem Namen in der Taverne (Filter sw_taverne_autor_extra)
 * und unter /meine-charaktere/ (WordPress-Filter do_shortcode_tag) – alles nur, wenn sw_sw_on('abzeichen').
 * Von Hand: wp sw-abzeichen takt [--trocken]
 */
defined('ABSPATH') || exit;

const SW_ABZ_DB = 1;
const SW_ABZ_METALL = [1 => 'Bronze', 2 => 'Silber', 3 => 'Gold'];
const SW_ABZ_GRUPPEN = ['kampf' => 'Kampf & Ehre', 'stadt' => 'Verteidiger der Hauptstädte', 'treue' => 'Treue & Gemeinschaft', 'fest' => 'Feste'];
// Stadt (wie SW_EV_CITIES) => [Name im Abzeichen, Name in Buchungstexten von sw-ruhm, Banner, Allianz?]
const SW_ABZ_STAEDTE = [
    0 => ['von Sturmwind', 'Sturmwind', 'human', true], 1 => ['von Eisenschmiede', 'Eisenschmiede', 'dwarf', true],
    2 => ['von Darnassus', 'Darnassus', 'nightelf', true], 3 => ['der Exodar', 'Die Exodar', 'draenei', true],
    4 => ['von Orgrimmar', 'Orgrimmar', 'orc', false], 5 => ['von Unterstadt', 'Unterstadt', 'scourge', false],
    6 => ['von Donnerfels', 'Donnerfels', 'tauren', false], 7 => ['von Silbermond', 'Silbermond', 'bloodelf', false],
];
// Schlüssel => [Name, Symbol, Schwellen (Bronze/Silber/Gold oder nur eine), Regel, Fortschritt (%1$d von %2$d), Gruppe, braucht Funktion]
const SW_ABZ_LISTE = [
    'bestienjaeger' => ['Bestienjäger', 'ability_hunter_beasttaming', [1, 5, 20], 'Erlege seltene Bestien – die zähmbaren Raritäten aus dem Bestiarium. Es zählt der tödliche Schlag.', '%1$d von %2$d Bestien', 'kampf', ''],
    'erzfeind' => ['Erzfeind-Bezwinger', 'inv_misc_bone_skull_02', [1, 5, 20], 'Bring Erzfeinde zur Strecke – die Steckbriefe hängen am Kopfgeldbrett.', '%1$d von %2$d Erzfeinden', 'kampf', ''],
    'boss' => ['Bossbezwinger', 'inv_misc_head_dragon_black', [1, 10, 50], 'Besiege Bosse in Dungeons oder unter freiem Himmel. Es zählt der tödliche Schlag.', '%1$d von %2$d Bossen', 'kampf', ''],
    'erfolge' => ['Erfolgssammler', 'achievement_general', [25, 100, 250], 'Sammle Erfolge – verschiedene, über alle deine Charaktere zusammen.', '%1$d von %2$d Erfolgen', 'kampf', ''],
    'gipfel' => ['Gipfelstürmer', 'achievement_level_60', [20, 40, 60], 'Bring einen deiner Charaktere auf Stufe 20, 40 und 60.', 'Stufe %1$d von %2$d', 'kampf', ''],
    'wochenheld' => ['Wochenheld', 'achievement_reputation_argentchampion', [1, 4, 12], 'Schaffe alle Wochenaufgaben einer Woche.', '%1$d von %2$d Wochen', 'treue', 'wochenaufgaben'],
    'raetsel' => ['Rätselmeister', 'inv_misc_book_11', [1, 3, 10], 'Beantworte beim Rätsel der Woche alle Fragen richtig.', '%1$d von %2$d fehlerfreien Rätseln', 'treue', 'raetsel'],
    'stammgast' => ['Stammgast der Taverne', 'inv_misc_beer_01', [5, 25, 100], 'Schreib Themen und Antworten in der Taverne.', '%1$d von %2$d Beiträgen', 'treue', 'taverne'],
    'werber' => ['Werber', 'inv_misc_groupneedmore', [1, 3, 10], 'Wirb Freunde mit deinem Werbe-Link von der Ruhm-Seite. Ein Freund zählt, sobald er Stufe 20 erreicht.', '%1$d von %2$d Freunden', 'treue', ''],
    'veteran' => ['Veteran', 'inv_misc_pocketwatch_02', [30, 180, 365], 'Bleib Silberwacht treu: Es zählt, seit wie vielen Tagen es dein Konto gibt.', '%1$d von %2$d Tagen', 'treue', ''],
    'festgast' => ['Festgast', 'inv_holiday_christmas_present_01', [1, 3, 6], 'Mach bei den Fest-Aktionen auf der Website mit – jedes Fest zählt einmal.', '%1$d von %2$d Festen', 'fest', 'festaktionen'],
    'eierjaeger' => ['Eierjäger', 'achievement_noblegarden_chocolate_egg', [10], 'Finde zum Nobelgartenfest alle zehn Eier, die auf der Website versteckt sind.', '%1$d von %2$d Eiern', 'fest', 'festaktionen'],
    'adventskind' => ['Adventskind', 'achievement_worldevent_merrymaker', [12], 'Öffne in einem Jahr mindestens zwölf Türchen im Adventskalender der Website.', '%1$d von %2$d Türchen', 'fest', 'festaktionen'],
];

function sw_abz_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_abz';
}

function sw_abz_install(): void {
    if ((int) get_option('sw_abz_db') >= SW_ABZ_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_abz_table() . " (
  user_id bigint(20) unsigned NOT NULL,
  abzeichen varchar(32) NOT NULL,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  wert int(10) unsigned NOT NULL DEFAULT 0,
  seit int(10) unsigned NOT NULL DEFAULT 0,
  upd int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (user_id,abzeichen),
  KEY abzeichen (abzeichen,stufe)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_abz_db', SW_ABZ_DB, false);
}

/** Alle Abzeichen: Schlüssel => [name, icon, schwellen, regel, fort, gruppe, braucht]. $sichtbar: ohne die, deren Funktion aus ist. */
function sw_abz_katalog(bool $sichtbar = false): array {
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (SW_ABZ_LISTE as $k => $a) {
            if ($a[5] === 'stadt') continue;
            $all[$k] = ['name' => $a[0], 'icon' => $a[1], 'schwellen' => $a[2], 'regel' => $a[3], 'fort' => $a[4], 'gruppe' => $a[5], 'braucht' => $a[6]];
            if ($k === 'gipfel' && (!function_exists('sw_system_an') || sw_system_an('belagerung'))) { // Verteidiger direkt nach „Kampf & Ehre“ (SW-2: nur mit Belagerungen)
                foreach (SW_ABZ_STAEDTE as $c => [$von, $plain, $banner, $ally]) {
                    $all['verteidiger_' . $c] = ['name' => 'Verteidiger ' . $von, 'icon' => 'inv_misc_tournaments_banner_' . $banner, 'schwellen' => [1, 5, 15],
                        'regel' => 'Sei mit einem Charakter der ' . ($ally ? 'Allianz' : 'Horde') . ' in ' . $plain . ', während die Stadt belagert wird.',
                        'fort' => '%1$d von %2$d Belagerungen', 'gruppe' => 'stadt', 'braucht' => ''];
                }
            }
        }
    }
    if (!$sichtbar) return $all;
    return array_filter($all, fn($a) => $a['braucht'] === '' || !function_exists('sw_sw_state') || sw_sw_state($a['braucht']) !== 'aus');
}

/** Stufe (0–3) zu einem Wert. */
function sw_abz_stufe(array $schwellen, int $wert): int {
    $s = 0;
    foreach ($schwellen as $t) if ($wert >= $t) $s++;
    return $s;
}

/** CSS-Klasse und Bezeichnung einer erreichten Stufe (Abzeichen mit nur einer Stufe sind golden, ohne Metallnamen). */
function sw_abz_metall(array $a, int $stufe): array {
    if (count($a['schwellen']) === 1) return ['abz-s3', ''];
    return ['abz-s' . max(1, min(3, $stufe)), SW_ABZ_METALL[max(1, min(3, $stufe))]];
}

function sw_abz_icon(string $name, string $size = 'large'): string {
    return home_url('/zam/images/wow/icons/' . $size . '/' . rawurlencode($name) . '.jpg');
}

// ---------------------------------------------------------------- Berechnung
/** Rohwerte aller Website-Nutzer: [Nutzer => [Abzeichen => Wert]]. Liest nur. */
function sw_abz_werte(): array {
    global $wpdb;
    $W = [];
    $max = function (int $uid, string $k, int $v) use (&$W) { if ($uid > 0 && $v > 0) $W[$uid][$k] = max($W[$uid][$k] ?? 0, $v); };
    $inc = function (int $uid, string $k, int $v) use (&$W) { if ($uid > 0 && $v > 0) $W[$uid][$k] = ($W[$uid][$k] ?? 0) + $v; };
    $users = [];
    foreach (get_users(['fields' => ['ID', 'user_login', 'user_registered'], 'number' => -1]) as $u) {
        if (stripos($u->user_login, 'rndbot') === 0) continue; // nie Bots
        $users[(int) $u->ID] = $u;
    }
    if (!$users) return [];
    $log = function_exists('mycred') ? mycred()->log_table : '';
    $allyRaces = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];

    // ------------------------------------------------ Spiel
    $acc = [];      // account => Nutzer
    $raceOf = [];   // Nutzer => [Charaktername => Rasse]
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db && function_exists('sw_ruhm_accounts')) {
        foreach (sw_ruhm_accounts($db) as $aid => $a) {
            if (isset($users[(int) $a['user']])) $acc[(int) $aid] = (int) $a['user'];
        }
    }
    if ($db && $acc) {
        $n = sw_lm_db_names();
        $ids = implode(',', array_keys($acc));
        foreach (sw_lm_rows($db, "SELECT c.account, SUM(m.kill_count) AS n FROM {$n['char']}.character_nemesis_monthly_kills m
                JOIN {$n['char']}.characters c ON c.guid = m.character_guid WHERE c.account IN ($ids) GROUP BY c.account") as $r) {
            $inc($acc[(int) $r['account']], 'erzfeind', (int) $r['n']);
        }
        foreach (sw_lm_rows($db, "SELECT c.account, COUNT(DISTINCT ca.achievement) AS n FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid WHERE c.account IN ($ids) GROUP BY c.account") as $r) {
            $max($acc[(int) $r['account']], 'erfolge', (int) $r['n']);
        }
        foreach (sw_lm_rows($db, "SELECT account, MAX(level) AS n FROM {$n['char']}.characters WHERE account IN ($ids) AND deleteDate IS NULL GROUP BY account") as $r) {
            $max($acc[(int) $r['account']], 'gipfel', (int) $r['n']);
        }
        foreach (sw_lm_rows($db, "SELECT id, DATEDIFF(NOW(), joindate) AS d FROM {$n['auth']}.account WHERE id IN ($ids)") as $r) {
            $max($acc[(int) $r['id']], 'veteran', (int) $r['d']);
        }
        foreach (sw_lm_rows($db, "SELECT account, name, race FROM {$n['char']}.characters WHERE account IN ($ids)") as $r) {
            $raceOf[$acc[(int) $r['account']]][(string) $r['name']] = (int) $r['race'];
        }
    }
    if ($db) mysqli_close($db);

    // Belagerungen (nur als Verteidiger: Fraktion des Charakters = Fraktion der Stadt)
    $sieges = [];
    if (function_exists('sw_wa_siege_rows')) {
        foreach (sw_wa_siege_rows() as $s) {
            $uid = $acc[(int) $s['account']] ?? 0;
            $c = (int) $s['city'];
            if (!$uid || !isset(SW_ABZ_STAEDTE[$c]) || in_array((int) $s['race'], $allyRaces, true) !== SW_ABZ_STAEDTE[$c][3]) continue;
            $sieges[$uid][$c][(int) $s['started']] = true;
        }
    }
    if ($log) {
        $cityByName = [];
        foreach (SW_ABZ_STAEDTE as $c => $s) $cityByName[$s[1]] = $c;
        foreach ($wpdb->get_results("SELECT user_id, ref_id, entry FROM $log WHERE ref = 'sw_belagerung'", ARRAY_A) as $r) {
            if (!preg_match('/^(.+?) kämpfte bei der Belagerung von (.+)$/u', (string) $r['entry'], $m)) continue;
            $uid = (int) $r['user_id'];
            $c = $cityByName[trim($m[2])] ?? null;
            $race = $raceOf[$uid][trim($m[1])] ?? 0;
            if ($c === null || !$race || in_array($race, $allyRaces, true) !== SW_ABZ_STAEDTE[$c][3]) continue; // Fraktion unklar: zählt nicht
            $sieges[$uid][$c][(int) $r['ref_id']] = true;
        }
    }
    foreach ($sieges as $uid => $cs) foreach ($cs as $c => $st) $max($uid, 'verteidiger_' . $c, count($st));

    // Seltene Bestien und Bosse: Feed-IDs aus myCred (sw-ruhm) und aus der Sammlung der Wochenaufgaben, vereinigt
    $kills = ['bestienjaeger' => [], 'boss' => []];
    if ($log) {
        $rows = $wpdb->get_results("SELECT user_id, ref, ref_id FROM $log WHERE ref IN ('sw_selten', 'sw_boss')", ARRAY_A);
        $beast = [];
        $bsT = $wpdb->prefix . 'sw_bs_kills';
        $rare = array_values(array_unique(array_map(fn($r) => (int) $r['ref_id'], array_filter($rows, fn($r) => $r['ref'] === 'sw_selten'))));
        if ($rare && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $bsT)) === $bsT) {
            foreach (array_chunk($rare, 500) as $chunk) {
                foreach ($wpdb->get_col("SELECT feed_id FROM $bsT WHERE feed_id IN (" . implode(',', $chunk) . ')') as $f) $beast[(int) $f] = true;
            }
        }
        foreach ($rows as $r) {
            if ($r['ref'] === 'sw_boss') $kills['boss'][(int) $r['user_id']][(int) $r['ref_id']] = true;
            elseif (isset($beast[(int) $r['ref_id']])) $kills['bestienjaeger'][(int) $r['user_id']][(int) $r['ref_id']] = true;
        }
    }
    if (function_exists('sw_wa_feed_ids')) {
        foreach (['bestienjaeger' => ['rare', true], 'boss' => ['boss', false]] as $k => [$art, $nurBestie]) {
            foreach (sw_wa_feed_ids($art, $nurBestie) as $aid => $fids) {
                $uid = $acc[$aid] ?? 0;
                if ($uid) foreach ($fids as $f) $kills[$k][$uid][$f] = true;
            }
        }
    }
    foreach ($kills as $k => $per) foreach ($per as $uid => $set) $max((int) $uid, $k, count($set));

    // ------------------------------------------------ Website
    if (function_exists('sw_wa_heldenwochen')) {
        foreach (sw_wa_heldenwochen() as $uid => $nWeeks) $max((int) $uid, 'wochenheld', (int) $nWeeks);
    }
    foreach ($wpdb->get_results("SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key REGEXP '^sw_rt_[0-9]{6}$'", ARRAY_A) as $r) {
        $j = json_decode((string) $r['meta_value'], true);
        if (is_array($j) && !empty($j['a']) && (int) ($j['r'] ?? 0) >= count((array) $j['a'])) $inc((int) $r['user_id'], 'raetsel', 1);
    }
    foreach ($wpdb->get_results("SELECT post_author AS u, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_status = 'publish'
            AND post_author > 0 GROUP BY post_author", ARRAY_A) as $r) {
        $inc((int) $r['u'], 'stammgast', (int) $r['n']);
    }
    foreach ($wpdb->get_results("SELECT c.user_id AS u, COUNT(*) AS n FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
            WHERE p.post_type = 'sw_taverne' AND c.comment_approved = '1' AND c.user_id > 0 GROUP BY c.user_id", ARRAY_A) as $r) {
        $inc((int) $r['u'], 'stammgast', (int) $r['n']);
    }
    if ($log) {
        foreach ($wpdb->get_results("SELECT user_id, COUNT(DISTINCT ref_id) AS n FROM $log WHERE ref = 'sw_werben' AND ref_id <> user_id GROUP BY user_id", ARRAY_A) as $r) {
            $max((int) $r['user_id'], 'werber', (int) $r['n']);
        }
    }
    foreach ($users as $uid => $u) {
        $reg = strtotime($u->user_registered . ' UTC');
        if ($reg) $max($uid, 'veteran', (int) floor((time() - $reg) / DAY_IN_SECONDS));
    }
    $feste = [];
    $eier = [];
    $advent = [];
    foreach ($wpdb->get_results("SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE 'sw\\_fa\\_%'", ARRAY_A) as $r) {
        $uid = (int) $r['user_id'];
        $k = (string) $r['meta_key'];
        if (preg_match('/^sw_fa_rad_(\d{6})\d{2}$/', $k, $m)) {
            $occ = 'rad' . $m[1]; // Dunkelmond-Jahrmarkt: jeder Monat ein eigener Besuch
        } elseif (preg_match('/^sw_fa_adv_(\d{4})\d{2}$/', $k, $m)) {
            $occ = 'advent' . $m[1];
            $advent[$uid][$m[1]] = ($advent[$uid][$m[1]] ?? 0) + 1;
        } elseif (preg_match('/^sw_fa_ei_(\d{4})_\d+$/', $k, $m)) {
            $occ = 'ei' . $m[1];
            $eier[$uid][$m[1]] = ($eier[$uid][$m[1]] ?? 0) + 1;
        } elseif (preg_match('/^sw_fa_sos_(\d{4})\d{4}$/', $k, $m)) {
            $occ = 'sos' . $m[1];
        } elseif (preg_match('/^sw_fa_gruss_(\d+)$/', $k, $m)) {
            $occ = 'gruss' . $m[1];
        } else {
            continue;
        }
        $feste[$uid][$occ] = true;
    }
    foreach ($feste as $uid => $o) $max($uid, 'festgast', count($o));
    foreach ($eier as $uid => $y) $max($uid, 'eierjaeger', max($y));
    foreach ($advent as $uid => $y) $max($uid, 'adventskind', max($y));

    return array_intersect_key($W, $users);
}

/** Berechnet alle Abzeichen und schreibt sie nach wp_sw_abz (Stufen nur nach oben). $trocken: nur zeigen. */
function sw_abz_takt(bool $trocken = false): array {
    sw_abz_install();
    global $wpdb;
    $t = sw_abz_table();
    $kat = sw_abz_katalog();
    $now = time();
    $W = sw_abz_werte();
    $old = [];
    foreach ($wpdb->get_results("SELECT * FROM $t", ARRAY_A) as $r) $old[(int) $r['user_id']][$r['abzeichen']] = $r;
    $sum = ['nutzer' => count($W), 'geaendert' => 0, 'neu' => []];
    foreach ($W as $uid => $vals) {
        foreach ($vals as $k => $wert) {
            if (!isset($kat[$k])) continue;
            $o = $old[$uid][$k] ?? null;
            $alt = (int) ($o['stufe'] ?? 0);
            $stufe = max($alt, sw_abz_stufe($kat[$k]['schwellen'], (int) $wert));
            if ($o && (int) $o['wert'] === (int) $wert && $alt === $stufe) continue;
            $seit = $stufe > $alt ? $now : (int) ($o['seit'] ?? 0);
            if ($stufe > $alt) $sum['neu'][] = ['user' => $uid, 'abzeichen' => $k, 'stufe' => $stufe, 'wert' => (int) $wert];
            $sum['geaendert']++;
            if ($trocken) continue;
            $wpdb->query($wpdb->prepare("INSERT INTO $t (user_id, abzeichen, stufe, wert, seit, upd) VALUES (%d, %s, %d, %d, %d, %d)
                ON DUPLICATE KEY UPDATE stufe = VALUES(stufe), wert = VALUES(wert), seit = VALUES(seit), upd = VALUES(upd)", $uid, $k, $stufe, (int) $wert, $seit, $now));
        }
    }
    if (!$trocken) delete_transient('sw_abz_counts');
    return $sum;
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_abz_takt')) wp_schedule_event(time() + 180, 'hourly', 'sw_abz_takt');
});
add_action('sw_abz_takt', fn() => sw_abz_takt(false));

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-abzeichen', new class {
        /**
         * Berechnet alle Abzeichen jetzt.
         *
         * [--trocken]
         * : Nichts speichern, nur zeigen, wer welche Stufe neu bekäme.
         */
        public function takt($args, $assoc) {
            $r = sw_abz_takt(!empty($assoc['trocken']));
            $kat = sw_abz_katalog();
            WP_CLI::log('Nutzer mit Werten: ' . $r['nutzer'] . ' · geänderte Einträge: ' . $r['geaendert']);
            if (!$r['neu']) { WP_CLI::log('Keine neuen Abzeichen.'); return; }
            WP_CLI\Utils\format_items('table', array_map(function ($x) use ($kat) {
                $u = get_userdata($x['user']);
                return ['nutzer' => $x['user'] . ($u ? ' (' . $u->display_name . ')' : ''), 'abzeichen' => $kat[$x['abzeichen']]['name'] ?? $x['abzeichen'],
                    'stufe' => sw_abz_metall($kat[$x['abzeichen']], $x['stufe'])[1] ?: 'erreicht', 'wert' => $x['wert']];
            }, $r['neu']), ['nutzer', 'abzeichen', 'stufe', 'wert']);
        }
    });
}

// ---------------------------------------------------------------- Lesen
/** Abzeichen eines Nutzers: [Schlüssel => Zeile] (pro Aufruf zwischengespeichert). */
function sw_abz_user(int $uid): array {
    static $cache = [];
    if ($uid <= 0) return [];
    if (isset($cache[$uid])) return $cache[$uid];
    sw_abz_install();
    global $wpdb;
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT abzeichen, stufe, wert, seit FROM ' . sw_abz_table() . ' WHERE user_id = %d', $uid), ARRAY_A) as $r) {
        $out[$r['abzeichen']] = $r;
    }
    return $cache[$uid] = $out;
}

/** Erreichte Abzeichen eines Nutzers, das Wertvollste zuerst: [Schlüssel => Zeile]. */
function sw_abz_earned(int $uid): array {
    $kat = sw_abz_katalog(true);
    $order = array_flip(array_keys($kat));
    $rows = array_filter(sw_abz_user($uid), fn($r, $k) => (int) $r['stufe'] > 0 && isset($kat[$k]), ARRAY_FILTER_USE_BOTH);
    $rank = fn($k, $r) => count($kat[$k]['schwellen']) === 1 ? 2 : (int) $r['stufe'];
    uksort($rows, fn($a, $b) => [$rank($b, $rows[$b]), $order[$a]] <=> [$rank($a, $rows[$a]), $order[$b]]);
    return $rows;
}

/** Wie viele Abenteurer tragen welches Abzeichen: [Schlüssel => Anzahl] (10 min zwischengespeichert). */
function sw_abz_counts(): array {
    $c = get_transient('sw_abz_counts');
    if (is_array($c)) return $c;
    sw_abz_install();
    global $wpdb;
    $c = [];
    foreach ($wpdb->get_results('SELECT abzeichen, COUNT(*) AS n FROM ' . sw_abz_table() . ' WHERE stufe > 0 GROUP BY abzeichen', ARRAY_A) as $r) {
        $c[$r['abzeichen']] = (int) $r['n'];
    }
    set_transient('sw_abz_counts', $c, 10 * MINUTE_IN_SECONDS);
    return $c;
}

function sw_abz_label(array $a, int $stufe): string {
    $m = sw_abz_metall($a, $stufe)[1];
    return $a['name'] . ($m !== '' ? ' (' . $m . ')' : '');
}

/** Kleine Symbole neben einem Namen (Taverne). Leer für Bots/Gäste (Nutzer 0) und Nutzer ohne Abzeichen. */
function sw_abz_mini(int $uid, int $max = 4): string {
    if ($uid <= 0) return '';
    $u = get_userdata($uid);
    if (!$u || stripos($u->user_login, 'rndbot') === 0) return '';
    $rows = sw_abz_earned($uid);
    if (!$rows) return '';
    $kat = sw_abz_katalog();
    $h = '<a class="sw-abz-mini" href="' . esc_url(home_url('/abzeichen/')) . '" aria-label="Abzeichen: ' . esc_attr(implode(', ', array_map(fn($k) => sw_abz_label($kat[$k], (int) $rows[$k]['stufe']), array_keys($rows)))) . '">';
    foreach (array_slice($rows, 0, $max, true) as $k => $r) {
        $label = sw_abz_label($kat[$k], (int) $r['stufe']);
        $h .= '<img class="' . sw_abz_metall($kat[$k], (int) $r['stufe'])[0] . '" src="' . esc_url(sw_abz_icon($kat[$k]['icon'], 'medium')) . '" alt="" title="'
            . esc_attr($label) . '" width="18" height="18" loading="lazy" decoding="async">';
    }
    if (count($rows) > $max) $h .= '<span class="abz-more">+' . (count($rows) - $max) . '</span>';
    return $h . '</a>';
}

// Taverne: Symbole neben dem Namen des Verfassers (Bots haben Nutzer 0 → nichts)
add_filter('sw_taverne_autor_extra', function ($html, $uid = 0) {
    if (!function_exists('sw_sw_on') || !sw_sw_on('abzeichen')) return $html;
    return $html . sw_abz_mini((int) $uid);
}, 10, 2);

// /meine-charaktere/: eigene Abzeichen unter den Charakteren (über den WordPress-Filter für Shortcode-Ausgaben, ohne sw-portal.php zu ändern)
add_filter('do_shortcode_tag', function ($out, $tag) {
    if ($tag !== 'sw_meine_charaktere' || !is_user_logged_in() || !function_exists('sw_sw_on') || !sw_sw_on('abzeichen')) return $out;
    $rows = sw_abz_earned(get_current_user_id());
    $kat = sw_abz_katalog();
    $h = '<section class="sw-abz-meine"><h2>Deine Abzeichen</h2>';
    if (!$rows) {
        $h .= '<p class="sw-muted">Noch hast du kein Abzeichen. <a href="' . esc_url(home_url('/abzeichen/')) . '">So bekommst du welche →</a></p>';
    } else {
        $h .= '<ul class="sw-abz-row">';
        foreach ($rows as $k => $r) {
            [$cls, $m] = sw_abz_metall($kat[$k], (int) $r['stufe']);
            $h .= '<li><span class="sw-abz-medal is-small ' . $cls . '"><img src="' . esc_url(sw_abz_icon($kat[$k]['icon'], 'medium')) . '" alt="" width="36" height="36" loading="lazy"></span>'
                . '<span>' . esc_html($kat[$k]['name']) . ($m !== '' ? ' <em>' . esc_html($m) . '</em>' : '') . '</span></li>';
        }
        $h .= '</ul><p><a href="' . esc_url(home_url('/abzeichen/')) . '">Alle Abzeichen ansehen →</a></p>';
    }
    return $out . $h . '</section>';
}, 10, 2);

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('abzeichen')) return;
    if (is_page('abzeichen') || (function_exists('sw_rh_im') && sw_rh_im('abzeichen')) || is_page('taverne') || (is_page('meine-charaktere') && is_user_logged_in())) {
        wp_enqueue_style('sw-abzeichen', sw_sw_asset('abzeichen.css'), [], null);
    }
});

// ---------------------------------------------------------------- Seite /abzeichen/
function sw_abz_card(string $k, array $a, ?array $mine, int $count, bool $loggedIn): string {
    $stufe = (int) ($mine['stufe'] ?? 0);
    [$cls, $metall] = $stufe ? sw_abz_metall($a, $stufe) : ['', ''];
    $tiers = '';
    if (count($a['schwellen']) === 1) {
        $tiers = '<li class="t3">ab ' . (int) $a['schwellen'][0] . '</li>';
    } else {
        foreach ($a['schwellen'] as $i => $s) $tiers .= '<li class="t' . ($i + 1) . '">' . SW_ABZ_METALL[$i + 1] . ' ' . (int) $s . '</li>';
    }
    $h = '<article class="sw-abz-card' . ($loggedIn ? ($stufe ? ' is-mine' : ' is-locked') : '') . '">'
        . '<span class="sw-abz-medal ' . ($stufe ? $cls : 'abz-s0') . '"><img src="' . esc_url(sw_abz_icon($a['icon'])) . '" alt="" width="56" height="56" loading="lazy"></span>'
        . '<div class="sw-abz-body"><h4>' . esc_html($a['name']) . '</h4><p class="sw-abz-rule">' . esc_html($a['regel']) . '</p>'
        . '<ul class="sw-abz-tiers" aria-label="Stufen">' . $tiers . '</ul>';
    if ($loggedIn && $stufe) {
        $h .= '<p class="sw-abz-have">✔ Deins' . ($metall !== '' ? ': ' . esc_html($metall) : '') . ((int) $mine['seit'] ? ' <span class="sw-muted">seit ' . esc_html(wp_date('j. M Y', (int) $mine['seit'])) . '</span>' : '') . '</p>';
    }
    $h .= '<p class="sw-abz-count sw-muted">' . ($count ? ($count === 1 ? '1 Abenteurer trägt es' : $count . ' Abenteurer tragen es') : 'Noch trägt es niemand') . '</p>';
    return $h . '</div></article>';
}

add_shortcode('sw_abzeichen', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('abzeichen')) return '';
    sw_abz_install();
    $kat = sw_abz_katalog(true);
    $uid = get_current_user_id();
    $mine = $uid ? sw_abz_user($uid) : [];
    $counts = sw_abz_counts();
    $h = '<div class="sw-abz"><p class="sw-lead">Abzeichen zeigen, was du in Azeroth und hier auf der Website erlebt hast. Sie gehören zu deinem Konto – '
        . 'und die schönsten trägst du neben deinem Namen in der Taverne.</p>';

    if (!$uid) {
        $h .= '<p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink() ?: home_url('/abzeichen/'))) . '">Melde dich an</a> – mit deinem Spielkonto –, '
            . 'um deine Abzeichen und deinen Fortschritt zu sehen.</p>';
    } else {
        $earned = sw_abz_earned($uid);
        $h .= '<h2>Deine Abzeichen</h2>';
        if (!$earned) {
            $h .= '<p class="sw-muted">Noch hast du kein Abzeichen. Unten steht, wie du welche bekommst – das erste ist oft schneller da, als du denkst.</p>';
        } else {
            $h .= '<ul class="sw-abz-row is-big">';
            foreach ($earned as $k => $r) {
                [$cls, $m] = sw_abz_metall($kat[$k], (int) $r['stufe']);
                $h .= '<li><span class="sw-abz-medal ' . $cls . '"><img src="' . esc_url(sw_abz_icon($kat[$k]['icon'])) . '" alt="" width="56" height="56" loading="lazy"></span>'
                    . '<span><strong>' . esc_html($kat[$k]['name']) . '</strong>' . ($m !== '' ? '<em>' . esc_html($m) . '</em>' : '')
                    . ((int) $r['seit'] ? '<small class="sw-muted">seit ' . esc_html(wp_date('j. M Y', (int) $r['seit'])) . '</small>' : '') . '</span></li>';
            }
            $h .= '</ul>';
        }
        // Auf dem Weg: angefangen, aber noch nicht ganz oben
        $next = [];
        foreach ($kat as $k => $a) {
            $wert = (int) ($mine[$k]['wert'] ?? 0);
            $st = (int) ($mine[$k]['stufe'] ?? 0);
            if ($wert <= 0 || $st >= count($a['schwellen'])) continue;
            $ziel = (int) $a['schwellen'][$st];
            $next[$k] = [$wert, $ziel, $wert / max(1, $ziel)];
        }
        uasort($next, fn($x, $y) => $y[2] <=> $x[2]);
        if ($next) {
            $h .= '<h3>Auf dem Weg</h3><ul class="sw-abz-next">';
            foreach (array_slice($next, 0, 8, true) as $k => [$wert, $ziel, $q]) {
                $a = $kat[$k];
                $st = (int) ($mine[$k]['stufe'] ?? 0);
                $to = count($a['schwellen']) === 1 ? '' : ' → ' . SW_ABZ_METALL[$st + 1];
                $h .= '<li><img src="' . esc_url(sw_abz_icon($a['icon'], 'medium')) . '" alt="" width="28" height="28" loading="lazy"><div><span><strong>'
                    . esc_html($a['name']) . '</strong>' . esc_html($to) . '</span><div class="sw-abz-bar"><span style="width:' . (int) round(100 * min(1, $q)) . '%"></span></div>'
                    . '<small class="sw-muted">' . esc_html(sprintf($a['fort'], min($wert, $ziel), $ziel)) . '</small></div></li>';
            }
            $h .= '</ul>';
        }
    }

    $h .= '<h2>Alle Abzeichen</h2>';
    foreach (SW_ABZ_GRUPPEN as $g => $gname) {
        $cards = '';
        foreach ($kat as $k => $a) {
            if ($a['gruppe'] === $g) $cards .= sw_abz_card($k, $a, $mine[$k] ?? null, (int) ($counts[$k] ?? 0), (bool) $uid);
        }
        if ($cards === '') continue;
        $h .= '<h3 class="sw-abz-group">' . esc_html($gname) . '</h3>';
        if ($g === 'stadt') {
            $h .= '<p class="sw-muted">Für jede Hauptstadt ein eigenes Abzeichen: Sei dabei, wenn sie angegriffen wird – mit einem Charakter ihrer Fraktion. '
                . 'Bronze für die erste Belagerung, Silber ab 5, Gold ab 15.</p>';
        }
        $h .= '<div class="sw-abz-grid' . ($g === 'stadt' ? ' is-cities' : '') . '">' . $cards . '</div>';
    }
    return $h . '<p class="sw-muted sw-abz-foot">Abzeichen werden einmal pro Stunde neu berechnet und nie wieder aberkannt. Gezählt wird nur, was sich in den Spieldaten '
        . 'oder hier auf der Website nachweisen lässt; bei Gegnern und Bossen zählt der tödliche Schlag. Bots bekommen keine Abzeichen. Öffentlich stehen nur Zahlen, keine Namen.</p></div>';
});
