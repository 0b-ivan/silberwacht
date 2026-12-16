<?php
/*
 * Silberwacht – Funktion „willkommen“: das Kopfbild der Startseite für Angemeldete.
 * Wer angemeldet ist, braucht „Jetzt registrieren“ nicht. Stattdessen:
 *  - persönliche Begrüßung (Tageszeit, Name) und eine Zeile zum eigenen Helden (online / wo er wartet / noch keiner),
 *  - „Seit deinem letzten Besuch“: was man verpasst hat – neues Kapitel, Meilensteine, Neuigkeiten der Serverleitung,
 *    ungelesene Spielpost, Auktionsverkäufe, Bots, die einen kennen (neu gemerkt / aufgestiegen), Ruhm, Belagerungen,
 *    neue Ausgaben des Azeroth-Kurier, Realm-Firsts. Höchstens SW_WK_ZEILEN Zeilen, das Wichtigste oben,
 *  - Knöpfe, die weiterführen: „Mein Silberwacht“ und Livekarte – „Client herunterladen“ nur, solange das Spielkonto noch nie im Spiel war (SW-765).
 *  - links „Die Welt in Zahlen“: Allianz gegen Horde, Spieler und Bots, Stufenverteilung, jeweils mit Veränderung seit dem Besuch
 *    und dem, was den eigenen Helden betrifft (seine Seite, sein Stufenbereich, sein Gebiet). Neue Charaktere/Konten kommen aus
 *    creation_date/joindate; für die Stufen gibt es einen stündlichen Schnappschuss ({prefix}sw_wk_stand, 35 Tage),
 *  - rechts „Marktbericht“: Gold-Index, Umsatz, Gewinner und Verlierer seit dem Besuch (Börsen-Kurstabelle), dazu Waren
 *    passend zu den Berufen der eigenen Charaktere und die eigenen laufenden Auktionen.
 * Besuch: jede Seite der Website zählt; nach SW_WK_PAUSE ohne Aufruf beginnt ein neuer Besuch (User-Meta sw_besuch_zuletzt /
 * sw_besuch_davor). Vor dem ersten gemerkten Besuch gilt der letzte Logout im Spiel, sonst die letzten 7 Tage.
 * Der Abschnitt „In drei Schritten ins Spiel“ entfällt für alle, die schon einen Charakter haben.
 * Gäste sehen das Kopfbild unverändert. Hängt sich vor startlage.php (Priorität 5) in den Block sw-hero.
 */
defined('ABSPATH') || exit;

const SW_WK_PAUSE = 1800;      // Sekunden ohne Seitenaufruf, nach denen ein neuer Besuch beginnt
const SW_WK_MAX_TAGE = 30;     // weiter zurück wird nicht gesucht
const SW_WK_ZEILEN = 5;

// ---------------------------------------------------------------- Besuche merken
add_action('template_redirect', function () {
    if (!is_user_logged_in() || is_admin() || wp_doing_ajax() || is_feed() || is_robots()) return;
    $uid = get_current_user_id();
    $now = time();
    $z = (int) get_user_meta($uid, 'sw_besuch_zuletzt', true);
    if ($z > 0 && $now - $z > SW_WK_PAUSE) update_user_meta($uid, 'sw_besuch_davor', $z);
    if ($now - $z >= 60) update_user_meta($uid, 'sw_besuch_zuletzt', $now);
}, 1);

/** Eigene Charaktere (Spielkonto = Benutzername), ohne Abhängigkeit von dashboard.php. */
function sw_wk_chars(): array {
    if (function_exists('sw_db_my_chars')) return sw_db_my_chars();
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    $r = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.gender, c.level, c.online, c.zone, c.logout_time
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) = UPPER('$u') AND c.deleteInfos_Account IS NULL ORDER BY c.online DESC, c.level DESC, c.name LIMIT 20");
    mysqli_close($db);
    return $r;
}

/** War das Spielkonto schon einmal im Spiel angemeldet (account.last_login)? Dann hat es den Client – Download-Knöpfe entfallen (SW-765). */
function sw_wk_schon_gespielt(): bool {
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return false;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    $r = sw_lm_rows($db, "SELECT 1 FROM {$n['auth']}.account WHERE UPPER(username) = UPPER('$u') AND last_login > '2000-01-01' LIMIT 1");
    mysqli_close($db);
    return (bool) $r;
}

/** Seit wann? [Unix-Zeit, 'besuch' | 'spiel' | ''] – '' heißt: kein Anhaltspunkt, die letzten 7 Tage. */
function sw_wk_seit(int $uid, array $chars): array {
    $d = (int) get_user_meta($uid, 'sw_besuch_davor', true);
    if ($d > 0) return [$d, 'besuch'];
    $lo = 0;
    foreach ($chars as $c) $lo = max($lo, (int) $c['logout_time']);
    if ($lo > 0 && $lo < time() - SW_WK_PAUSE) return [$lo, 'spiel'];
    $reg = (int) strtotime((string) wp_get_current_user()->user_registered . ' UTC');
    return [max(time() - 7 * DAY_IN_SECONDS, $reg), ''];
}

/** Der Held, um den es geht: wer online ist, sonst der zuletzt gespielte, sonst der höchste. */
function sw_wk_held(array $chars): ?array {
    if (!$chars) return null;
    usort($chars, fn($a, $b) => ((int) $b['online'] <=> (int) $a['online']) ?: ((int) $b['logout_time'] <=> (int) $a['logout_time']) ?: ((int) $b['level'] <=> (int) $a['level']));
    return $chars[0];
}

function sw_wk_geld(int $kupfer): string {
    $g = intdiv($kupfer, 10000);
    $s = intdiv($kupfer % 10000, 100);
    if ($g > 0) return number_format_i18n($g) . ' Gold' . ($s && $g < 100 ? ' ' . $s . ' Silber' : '');
    return $s > 0 ? $s . ' Silber' : ($kupfer % 100) . ' Kupfer';
}

function sw_wk_aufz(array $l): string {
    return count($l) > 1 ? implode(', ', array_slice($l, 0, -1)) . ' und ' . end($l) : (string) ($l[0] ?? '');
}

/**
 * Was seit $seit geschah: [[rang, icon, html, url], …] – kleiner Rang = wichtiger. Jede Quelle für sich abgesichert:
 * fehlt eine Tabelle oder Funktion, fällt nur ihre Zeile weg.
 */
function sw_wk_punkte(int $uid, array $chars, int $seit): array {
    global $wpdb;
    $p = [];
    $seit = max($seit, time() - SW_WK_MAX_TAGE * DAY_IN_SECONDS);
    $b = fn(string $t) => '<b>' . esc_html($t) . '</b>';

    // ---- Taverne: neue Antworten in Themen, in denen du mitschreibst (features/taverne-web.php, SW-74)
    if (function_exists('sw_tav_web_meine') && function_exists('sw_sw_on') && sw_sw_on('taverne')) {
        $tav = array_values(array_filter(sw_tav_web_meine($uid), fn($x) => $x['neu'] > 0));
        if ($tav) {
            $sum = array_sum(array_column($tav, 'neu'));
            $p[] = [28, 'inv_drink_04', $b($sum === 1 ? 'Eine neue Antwort' : $sum . ' neue Antworten') . ' in der Taverne, zuletzt bei „' . esc_html($tav[0]['titel']) . '“',
                sw_tav_url($tav[0]['pid'])];
        }
    }

    // ---- die Welt: Kapitel, Meilensteine, Belagerungen, Realm-Firsts (Zeitstrahl, 10 min gecacht)
    if (function_exists('sw_zs_items') && function_exists('sw_sw_on') && sw_sw_on('zeitstrahl')) {
        $neu = array_values(array_filter(sw_zs_items(), fn($i) => (int) $i[0] > $seit && (int) $i[0] <= time()));
        usort($neu, fn($x, $y) => (int) $y[0] <=> (int) $x[0]);
        $zs = home_url('/zeitstrahl/');
        $je = ['kapitel' => null, 'meilenstein' => null, 'erster' => null, 'realmfirst' => null];
        $sieg = [];
        foreach ($neu as $i) {
            if ($i[1] === 'belagerung') $sieg[] = $i;
            elseif (array_key_exists($i[1], $je) && $je[$i[1]] === null) $je[$i[1]] = $i;
        }
        if ($je['kapitel']) {
            $t = html_entity_decode(wp_strip_all_tags((string) $je['kapitel'][2]), ENT_QUOTES);
            $satz = trim(html_entity_decode(wp_strip_all_tags((string) (preg_match('~<p><b>(.*?)</b></p>~su', (string) $je['kapitel'][3], $m) ? $m[1] : '')), ENT_QUOTES));
            $p[] = [10, 'inv_misc_book_09', 'Die Geschichte ging weiter: ' . $b($t) . ($satz !== '' ? ' – ' . esc_html(sw_wg_cut($satz, 85)) : ''), $zs];
        }
        if ($je['meilenstein']) {
            $p[] = [12, 'achievement_zone_easternkingdoms_01', $b(html_entity_decode(wp_strip_all_tags((string) $je['meilenstein'][2]), ENT_QUOTES))
                . ' <span class="sw-wk-leise">' . esc_html(wp_date('j. F', (int) $je['meilenstein'][0])) . '</span>', $zs];
        }
        if ($sieg) {
            $s = $sieg[0];
            $stadt = trim(preg_replace('/^Belagerung von /u', '', html_entity_decode(wp_strip_all_tags((string) $s[2]), ENT_QUOTES)));
            $aus = strpos((string) $s[3], 'hielt stand') !== false ? 'die Stadt hielt stand' : 'die Stadt ist gefallen';
            $p[] = [60, 'ability_warrior_battleshout', count($sieg) === 1 ? $b('Belagerung von ' . $stadt) . ' – ' . $aus
                : $b(count($sieg) . ' Belagerungen') . ', zuletzt ' . esc_html($stadt) . ' – ' . $aus,
                function_exists('sw_sw_nav_visible') && sw_sw_nav_visible('/fraktionskrieg/') ? home_url('/fraktionskrieg/') : $zs];
        }
        foreach (['realmfirst' => 'Realm-First: ', 'erster' => ''] as $k => $vor) {
            if (!$je[$k]) continue;
            $wer = trim(html_entity_decode(wp_strip_all_tags((string) $je[$k][3]), ENT_QUOTES));
            $p[] = [80, 'achievement_level_80', $b($vor . html_entity_decode(wp_strip_all_tags((string) $je[$k][2]), ENT_QUOTES)) . ($wer !== '' ? ' – ' . esc_html(sw_wg_cut($wer, 70)) : ''), $zs];
            break;
        }
    }

    // ---- Zeitung und Neuigkeiten der Serverleitung
    $cat = get_category_by_slug(defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung');
    $cid = $cat ? (int) $cat->term_id : 0;
    $nach = [['after' => gmdate('Y-m-d H:i:s', $seit), 'column' => 'post_date_gmt']];
    $news = get_posts(['post_type' => 'post', 'numberposts' => 5, 'category__not_in' => $cid ? [$cid] : [], 'date_query' => $nach]);
    if ($news) {
        $p[] = [20, 'inv_scroll_03', (count($news) === 1 ? 'Neuigkeit der Serverleitung: ' : count($news) . ' Neuigkeiten der Serverleitung, zuletzt: ') . $b(html_entity_decode(get_the_title($news[0]), ENT_QUOTES)),
            count($news) === 1 ? get_permalink($news[0]) : home_url('/neuigkeiten/')];
    }
    if ($cid) {
        $aus = get_posts(['post_type' => 'post', 'numberposts' => 40, 'category' => $cid, 'date_query' => $nach]);
        if ($aus) {
            [$kopf] = function_exists('sw_wg_issue_text') ? sw_wg_issue_text($aus[0]) : [get_the_title($aus[0])];
            $p[] = [70, 'inv_misc_note_01', (count($aus) === 1 ? 'Neue Ausgabe der Zeitung: ' : $b(count($aus) . ' neue Ausgaben') . ' der Zeitung, zuletzt: ') . '„' . esc_html(sw_wg_cut((string) $kopf, 90)) . '“',
                count($aus) === 1 ? get_permalink($aus[0]) : home_url('/zeitung/')];
        }
    }

    // ---- Ruhm
    if (function_exists('mycred')) {
        $t = mycred()->log_table;
        $r = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(creds), 0) AS s, COUNT(*) AS n FROM $t WHERE user_id = %d AND creds > 0 AND time > %d", $uid, $seit));
        if ($r && (int) $r->s > 0) {
            $refs = $wpdb->get_results($wpdb->prepare("SELECT ref, MAX(entry) AS entry, SUM(creds) AS s FROM $t WHERE user_id = %d AND creds > 0 AND time > %d GROUP BY ref ORDER BY s DESC LIMIT 2", $uid, $seit));
            $wofuer = function_exists('sw_db_ruhm_label') ? array_map(fn($x) => sw_db_ruhm_label((string) $x->ref, (string) $x->entry), $refs) : [];
            $p[] = [50, defined('SW_WG_RUHM_ICON') ? SW_WG_RUHM_ICON : 'inv_misc_coin_02', $b('+' . number_format_i18n((int) $r->s) . ' Ruhm') . ' auf deinem Konto'
                . ($wofuer ? ' <span class="sw-wk-leise">' . esc_html(implode(', ', array_unique($wofuer))) . '</span>' : ''), home_url('/ruhm/')];
        }
    }

    // ---- die eigenen Helden: Spielpost, Auktionen, Bots, die sie kennen
    $db = $chars && function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        $gids = implode(',', array_map(fn($c) => (int) $c['guid'], $chars));
        $post = sw_lm_rows($db, "SELECT c.name, COUNT(*) AS n FROM {$n['char']}.mail m JOIN {$n['char']}.characters c ON c.guid = m.receiver
            WHERE m.receiver IN ($gids) AND (m.checked & 1) = 0 AND m.deliver_time <= UNIX_TIMESTAMP() AND m.expire_time > UNIX_TIMESTAMP()
            GROUP BY c.guid, c.name ORDER BY n DESC");
        if ($post) {
            $sum = array_sum(array_map(fn($x) => (int) $x['n'], $post));
            $p[] = [30, 'inv_letter_15', $b($sum === 1 ? 'Ein ungelesener Brief' : $sum . ' ungelesene Briefe') . ' im Postfach von '
                . esc_html(sw_wk_aufz(array_map(fn($x) => (string) $x['name'], array_slice($post, 0, 3)))),
                function_exists('sw_pf_url') && sw_sw_on('postfach') ? sw_pf_url((string) $post[0]['name'], 'post') : home_url('/charakter/' . rawurlencode((string) $post[0]['name']) . '/')];
        }
        $ah = sw_lm_rows($db, "SELECT COUNT(*) AS n, COALESCE(SUM(preis), 0) AS s FROM {$n['char']}.sw_ah_verkauf WHERE verkaeufer IN ($gids) AND zeit > $seit")[0] ?? null;
        if ($ah && (int) $ah['n'] > 0) {
            $p[] = [35, 'inv_misc_coin_01', 'Im Auktionshaus ' . $b((int) $ah['n'] === 1 ? 'eine Ware verkauft' : (int) $ah['n'] . ' Waren verkauft') . ' – ' . esc_html(sw_wk_geld((int) $ah['s'])),
                home_url('/auktionshaus/')];
        }
        if (function_exists('sw_sb_my_rels') && function_exists('sw_sw_on') && sw_sw_on('steckbriefe')) {
            $rels = sw_sb_my_rels($db);
            $bots = [];
            foreach ($rels as $r) $bots[(int) $r['bot']['guid']] = $r;
            if ($bots) {
                $in = implode(',', array_keys($bots));
                $namen = implode(',', array_map(fn($c) => "'" . mysqli_real_escape_string($db, (string) $c['name']) . "'", $chars));
                $neu = sw_lm_rows($db, "SELECT r.bot_guid, MAX(r.updated_at) AS t FROM {$n['char']}.mod_pbc_relationships r
                    WHERE r.target_name IN ($namen) AND r.bot_guid IN ($in) AND r.updated_at > FROM_UNIXTIME($seit) GROUP BY r.bot_guid ORDER BY t DESC LIMIT 20");
                if ($neu) {
                    $erste = array_map(fn($x) => (string) $bots[(int) $x['bot_guid']]['bot']['name'], array_slice($neu, 0, 2));
                    $mehr = count($neu) - count($erste);
                    $ich = (string) $bots[(int) $neu[0]['bot_guid']]['me'];
                    $p[] = [40, 'spell_holy_prayerofspirit', $b(sw_wk_aufz($erste) . ($mehr > 0 ? ' und ' . $mehr . ($mehr === 1 ? ' weiterer Bot' : ' weitere Bots') : ''))
                        . (count($neu) === 1 ? ' hat' : ' haben') . ' sich etwas Neues über ' . esc_html($ich) . ' gemerkt',
                        home_url('/charakter/' . rawurlencode($ich) . '/')];
                }
                // Aufstiege der Bekannten (sw_livemap_feed hält 24 h)
                $auf = sw_lm_rows($db, "SELECT guid, MAX(value) AS lv FROM {$n['char']}.sw_livemap_feed WHERE type = 'level' AND ts > $seit AND guid IN ($in)
                    GROUP BY guid ORDER BY lv DESC LIMIT 3");
                if ($auf) {
                    $l = array_map(fn($x) => $bots[(int) $x['guid']]['bot']['name'] . ' (Stufe ' . (int) $x['lv'] . ')', $auf);
                    $p[] = [45, 'spell_holy_surgeoflight', 'Aufgestiegen: ' . $b(sw_wk_aufz($l)) . ' <span class="sw-wk-leise">' . (count($auf) === 1 ? 'kennt dich' : 'kennen dich') . '</span>',
                        function_exists('sw_sb_url') ? sw_sb_url((string) $bots[(int) $auf[0]['guid']]['bot']['name']) : home_url('/steckbriefe/')];
                }
            }
        }
        mysqli_close($db);
    }

    usort($p, fn($x, $y) => $x[0] <=> $y[0]);
    return $p;
}

/** Wenn nichts Neues da ist: der Stand der Dinge (Kapitel, neueste Zeitung). */
function sw_wk_stand(): array {
    $p = [];
    if (function_exists('sw_gs_stand')) {
        $s = sw_gs_stand();
        if ($s['kapitel'] !== '') {
            $p[] = [10, 'inv_misc_book_09', '<b>' . esc_html($s['zeitalter'] . ' · ' . $s['kapitel']) . '</b>' . ($s['satz'] !== '' ? ' – ' . esc_html(sw_wg_cut($s['satz'], 85)) : ''),
                function_exists('sw_sw_on') && sw_sw_on('zeitstrahl') ? home_url('/zeitstrahl/') : home_url('/neuigkeiten/')];
        }
    }
    $e = function_exists('sw_gs_ereignis') ? sw_gs_ereignis() : null;
    if ($e) $p[] = [5, 'inv_misc_pocketwatch_01', '<b>' . esc_html($e['titel']) . '</b> – ' . esc_html(sw_wg_cut((string) $e['text'], 120)), (string) $e['link']];
    $k = function_exists('sw_wg_posts') ? (sw_wg_posts()['kurier'] ?? null) : null;
    if ($k) {
        [$kopf] = sw_wg_issue_text($k);
        $p[] = [70, 'inv_misc_note_01', 'Aktuelle Zeitung: „' . esc_html(sw_wg_cut((string) $kopf, 90)) . '“', get_permalink($k)];
    }
    usort($p, fn($x, $y) => $x[0] <=> $y[0]);
    return $p;
}

function sw_wk_gruss(): string {
    $h = (int) wp_date('G');
    return $h < 5 ? 'Noch wach' : ($h < 11 ? 'Guten Morgen' : ($h < 18 ? 'Willkommen zurück' : 'Guten Abend'));
}

/** Stand von Post und Auktionen der eigenen Charaktere (features/postfach.php) als zwei Marken (ohne Rahmen, siehe sw_wk_marken). */
function sw_wk_post_status(): string {
    if (!function_exists('sw_pf_status') || !function_exists('sw_sw_on') || !sw_sw_on('postfach') || !sw_pf_chars()) return '';
    try {
        $s = sw_pf_status();
        $t = sw_pf_status_text($s);
    } catch (Throwable $e) {
        error_log('[sw-willkommen] Post: ' . $e->getMessage());
        return '';
    }
    $marke = fn(string $icon, string $was, string $text, string $anker, bool $an) => '<a class="sw-wk-marke' . ($an ? ' is-an' : '') . '" href="' . esc_url(sw_pf_url($s['erster'], $anker)) . '">'
        . '<img src="' . esc_url(sw_wg_icon_url($icon, 'medium')) . '" alt="" width="22" height="22"><span>' . esc_html($was) . '</span><b>' . esc_html($text) . '</b></a>';
    return $marke('inv_letter_15', 'Postfach', $t['post'], 'post', $s['neu'] > 0)
        . $marke('inv_misc_coin_01', 'Auktionen', $t['ah'], 'auktionen', $s['mit_gebot'] > 0);
}

/** Nur für die Spielleitung: Eingang des Arbeitsbretts (features/aufgaben.php) und offene Spiel-Tickets (features/tickets.php) – seit SW-646 eine Marke. */
function sw_wk_gm_status(): string {
    $marke = fn(string $icon, string $was, string $text, string $url, bool $an) => '<a class="sw-wk-marke' . ($an ? ' is-an' : '') . '" href="' . esc_url($url) . '">'
        . '<img src="' . esc_url(sw_wg_icon_url($icon, 'medium')) . '" alt="" width="22" height="22"><span>' . esc_html($was) . '</span><b>' . esc_html($text) . '</b></a>';
    $out = '';
    try {
        if (function_exists('sw_ag_allowed') && sw_ag_allowed()) {
            global $wpdb;
            $z = $wpdb->get_row('SELECT SUM(status = \'eingang\') eingang, SUM(status = \'test\') test FROM ' . sw_ag_t(), ARRAY_A) ?: [];
            $ein = (int) ($z['eingang'] ?? 0);
            $test = (int) ($z['test'] ?? 0);
            $offen = 0;
            if (function_exists('sw_tk_allowed') && sw_tk_allowed() && sw_tk_db()) {
                $n = sw_tk_n();
                $offen = (int) (sw_tk_rows("SELECT COUNT(*) n FROM {$n['char']}.gm_ticket WHERE type = 0 AND completed = 0")[0]['n'] ?? 0);
            }
            $text = ($ein ? $ein . ' im Eingang' : 'Eingang leer') . ($test ? ' · ' . $test . ' zum Testen' : '') . ($offen ? ' · ' . $offen . ' Spiel-Ticket' . ($offen > 1 ? 's' : '') . ' offen' : '');
            $out .= $marke('inv_misc_wrench_01', 'Arbeitsbrett', $text, home_url('/aufgaben/'), $ein + $test + $offen > 0);
        }
    } catch (Throwable $e) {
        error_log('[sw-willkommen] GM: ' . $e->getMessage());
    }
    return $out;
}

/** Marken unter der Begrüßung: Post und Auktionen, für GMs dazu das Arbeitsbrett (mit offenen Spiel-Tickets). */
function sw_wk_marken(): string {
    $m = sw_wk_post_status() . sw_wk_gm_status();
    return $m === '' ? '' : '<p class="sw-wk-marken">' . $m . '</p>';
}

/** Inhalt des Kopfbilds für den Angemeldeten. */
function sw_wk_html(): string {
    $u = wp_get_current_user();
    $chars = sw_wk_chars();
    [$seit, $art] = sw_wk_seit((int) $u->ID, $chars);
    $held = sw_wk_held($chars);
    $name = (string) ($u->display_name ?: $u->user_login);
    if ($name === (string) $u->user_login) $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);   // Kontoname klein geschrieben → „Ivan“
    $wann = human_time_diff($seit, time());

    // Zeile zum Helden
    $neuling = !$held && !sw_wk_schon_gespielt();
    if ($neuling) {
        $lead = 'Dein Konto steht – jetzt fehlt nur noch dein erster Held. Client laden, mit <b>' . esc_html($u->user_login) . '</b> anmelden und einen Charakter erschaffen.';
    } elseif (!$held) {
        $lead = 'Noch wartet kein Held auf dich – melde dich im Spiel mit <b>' . esc_html($u->user_login) . '</b> an und erschaffe deinen ersten Charakter.';
    } else {
        $ort = function_exists('sw_p_area') ? sw_p_area((int) $held['zone']) : '';
        $was = trim((defined('SW_P_RACE') ? (SW_P_RACE[(int) $held['race']] ?? '') : '') . ' ' . (defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $held['class']][0] ?? '') : ''));
        $farbe = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $held['class']][1] ?? '') : '';
        $link = '<a class="sw-wk-held" href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $held['name']) . '/')) . '"' . ($farbe !== '' ? ' style="color:' . esc_attr($farbe) . '"' : '') . '>' . esc_html($held['name']) . '</a>';
        if ((int) $held['online'] === 1) {
            $lead = $link . ' ist gerade online' . ($ort !== '' ? ' in ' . esc_html($ort) : '') . '.';
        } else {
            $lead = $link . ', Stufe ' . (int) $held['level'] . ($was !== '' ? ' ' . esc_html($was) : '') . ', wartet' . ($ort !== '' ? ' in ' . esc_html($ort) : '') . ' auf dich'
                . ((int) $held['logout_time'] > 0 ? ' – zuletzt gespielt ' . esc_html(sw_wg_ago((int) $held['logout_time'])) : '') . '.';
        }
    }

    // Was man verpasst hat
    $punkte = [];
    try {
        $punkte = sw_wk_punkte((int) $u->ID, $chars, $seit);
    } catch (Throwable $e) {
        error_log('[sw-willkommen] ' . $e->getMessage());
    }
    $neu = count($punkte);
    if ($neu) {
        $titel = $art === 'besuch' ? 'Seit deinem letzten Besuch' : ($art === 'spiel' ? 'Seit du zuletzt im Spiel warst' : 'Zuletzt in Azeroth');
        $zeit = $art === '' ? 'seit ' . wp_date('j. F', $seit) : 'vor ' . $wann;
    } else {
        $titel = 'Gerade in Azeroth';
        $zeit = $art === 'besuch' ? 'seit deinem Besuch vor ' . $wann . ' nichts Neues' : '';
    }
    $mehr = max(0, $neu - SW_WK_ZEILEN);
    $zeile = fn(array $x) => '<li><a href="' . esc_url($x[3]) . '"><img src="' . esc_url(sw_wg_icon_url($x[1], 'medium')) . '" alt="" width="30" height="30" loading="lazy">'
        . '<span>' . $x[2] . '</span><i aria-hidden="true">→</i></a></li>';
    $li = implode('', array_map($zeile, array_slice($punkte, 0, SW_WK_ZEILEN)));
    // Wenig Neues: darunter der Stand der Dinge (ohne das Kapitel, wenn es oben schon als Neuigkeit steht)
    if ($neu < 3) {
        $hatKapitel = (bool) array_filter($punkte, fn($x) => $x[0] === 10);
        $stand = array_values(array_filter(sw_wk_stand(), fn($x) => !($hatKapitel && $x[0] === 10)));
        if ($stand) $li .= ($neu ? '<li class="sw-wk-trenner">Gerade in Azeroth</li>' : '') . implode('', array_map($zeile, array_slice($stand, 0, 3)));
    }
    $kasten = $li === '' ? '' : '<section class="sw-wk-neu" aria-labelledby="sw-wk-neu-h"><h2 id="sw-wk-neu-h">' . esc_html($titel)
        . ($zeit !== '' ? ' <small>' . esc_html($zeit) . '</small>' : '') . '</h2><ul>' . $li . '</ul>'
        . ($mehr ? '<p class="sw-wk-mehr"><a href="' . esc_url(home_url('/zeitstrahl/')) . '">und ' . $mehr . ' weitere' . ($mehr === 1 ? ' Meldung' : ' Meldungen') . ' →</a></p>' : '') . '</section>';

    // Links die Welt in Zahlen, rechts der Marktbericht – jeweils seit dem letzten Besuch
    $welt = $markt = '';
    try { $welt = sw_wk_welt_html($chars, $held, $seit, $art); } catch (Throwable $e) { error_log('[sw-willkommen] Welt: ' . $e->getMessage()); }
    try { $markt = sw_wk_markt_html($chars, $seit, $art); } catch (Throwable $e) { error_log('[sw-willkommen] Markt: ' . $e->getMessage()); }

    // Knöpfe: direkt unter dem mittleren Kasten (nicht unter den längeren Seitenkästen)
    $kn = [];
    if ($neuling) {   // nur wer noch nie im Spiel war, braucht den Download (SW-765)
        $kn[] = ['Client herunterladen', home_url('/client/'), false];
        $kn[] = ['So geht’s los', home_url('/spielen/'), true];
    } else {
        $dash = function_exists('sw_db_url') ? sw_db_url() : '';
        $kn[] = $dash !== '' ? ['Mein Silberwacht', $dash, false] : ['Meine Charaktere', home_url('/meine-charaktere/'), false];
        $kn[] = ['Zur Livekarte', home_url('/karte/'), true];
    }
    $knopf = '';
    foreach ($kn as [$t, $url, $rand]) {
        $knopf .= '<div class="wp-block-button' . ($rand ? ' is-style-outline' : '') . '"><a class="wp-block-button__link wp-element-button" href="' . esc_url($url) . '">' . esc_html($t) . '</a></div>';
    }

    $hatNeu = $kasten !== '';
    $kasten = '<div class="sw-wk-mitte">' . $kasten . '<div class="wp-block-buttons is-content-justification-center is-layout-flex sw-wk-knoepfe">' . $knopf . '</div></div>';
    // Fehlt ein Kasten (z. B. Marktbericht ohne Charakter), verteilen sich die übrigen über die frei gewordene Breite (SW-741):
    // die Klassen nennen, was fehlt, das Raster in features/willkommen.css richtet sich danach
    if ($welt !== '' || $markt !== '') {
        $fehlt = array_keys(array_filter(['welt' => $welt === '', 'neu' => !$hatNeu, 'markt' => $markt === '']));
        $kasten = '<div class="sw-wk-drei' . implode('', array_map(fn($f) => ' ohne-' . $f, $fehlt)) . '">' . $welt . $kasten . $markt . '</div>';
    }

    // Streifen „Deine Statistik“ (features/spielstatistik.php) unter den Kästen
    if (function_exists('sw_st_streifen_html')) {
        try { $kasten .= sw_st_streifen_html($art === 'besuch' ? $seit : 0); } catch (Throwable $e) { error_log('[sw-willkommen] Statistik: ' . $e->getMessage()); }
    }

    return '<p class="has-text-align-center sw-kicker has-accent-1-color has-text-color has-small-font-size">Silberwacht'
        . (function_exists('sw_gs_stand') ? ' · ' . esc_html(sw_gs_stand()['zeitalter']) . (sw_gs_stand()['kapitel'] !== '' ? ' · ' . esc_html(sw_gs_stand()['kapitel']) : '') : '') . '</p>'
        . '<h1 class="wp-block-heading has-text-align-center sw-wk-h1">' . esc_html(sw_wk_gruss()) . ', ' . esc_html($name) . '</h1>'
        . '<p class="has-text-align-center has-contrast-color has-text-color sw-wk-lead">' . $lead . '</p>'
        . sw_wk_marken()
        . $kasten
        . '<div class="wp-block-group has-small-font-size">' . do_shortcode('[sw_status]') . '</div>';
}

// ---------------------------------------------------------------- Einhängen: Inhalt des Kopfbilds ersetzen (vor startlage.php, Priorität 10)
add_filter('render_block', function ($html, $block) {
    static $done = false;
    if ($done || is_admin() || ($block['blockName'] ?? '') !== 'core/group') return $html;
    if (strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') === false || !is_front_page()) return $html;
    if (!is_user_logged_in() || !sw_sw_on('willkommen')) return $html;
    $done = true;
    if (!preg_match('~^\s*<div\b[^>]*>~', $html, $m)) return $html;
    try {
        $innen = sw_wk_html();
    } catch (Throwable $e) {
        error_log('[sw-willkommen] ' . $e->getMessage());
        return $html;
    }
    if (!headers_sent()) nocache_headers();
    return str_replace('sw-hero', 'sw-hero sw-hero-ich', $m[0]) . $innen . '</div>';
}, 5, 2);

// „In drei Schritten ins Spiel“ braucht nicht, wer schon einen Charakter hat
add_filter('render_block', function ($html, $block) {
    if (($block['blockName'] ?? '') !== 'core/group' || is_admin() || !is_front_page() || !is_user_logged_in()) return $html;
    if (strpos($html, 'In drei Schritten ins Spiel') === false || strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') !== false) return $html;
    if (!sw_sw_on('willkommen') || !sw_wk_chars()) return $html;
    return '';
}, 5, 2);

add_action('wp_enqueue_scripts', function () {
    if (!is_front_page() || !is_user_logged_in() || !sw_sw_on('willkommen')) return;
    wp_enqueue_style('sw-wk', sw_sw_asset('willkommen.css'), [], null);
});


// ================================================================ Links: die Welt in Zahlen
const SW_WK_ALLIANZ = '1,3,4,7,11';
const SW_WK_STAND_VER = '1';
const SW_WK_STAND_TAGE = 35;
// Geister der Nachttests, Prüfkonten und die Charaktere des Auktionshaus-Bots zählen nicht (Bots schon; Konstante, daher ohne sw_echt_sql())
const SW_WK_ECHT = "a.username NOT REGEXP '^SPUK[0-9A-F]{10}$' AND UPPER(a.username) <> 'AHBOT' AND UPPER(a.username) NOT LIKE 'SWPRUEF%'";
const SW_WK_BOT = "UPPER(a.username) LIKE 'RNDBOT%'";

function sw_wk_stand_t(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_wk_stand';
}

function sw_wk_stand_install(): void {
    if (get_option('sw_wk_stand_ver') === SW_WK_STAND_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_wk_stand_t() . " (
  ts int(10) unsigned NOT NULL,
  daten text NOT NULL,
  PRIMARY KEY  (ts)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_wk_stand_ver', SW_WK_STAND_VER, false);
}

/** Die Welt jetzt (alle Charaktere, nicht nur wer online ist), 5 min gecacht: Fraktionen, Bots, Helden echter Spieler, Stufen. */
function sw_wk_welt_jetzt(bool $frisch = false): array {
    $c = $frisch ? false : get_transient('sw_wk_welt');
    if (is_array($c)) return $c;
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $von = "{$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.deleteInfos_Account IS NULL AND " . SW_WK_ECHT;
    $w = ['ts' => time(), 'a' => 0, 'h' => 0, 'bots' => 0, 'helden' => 0, 'lvl' => []];
    $rows = sw_lm_rows($db, 'SELECT c.level AS l, (c.race IN (' . SW_WK_ALLIANZ . ')) AS al, (' . SW_WK_BOT . ") AS bot, COUNT(*) AS n FROM $von GROUP BY c.level, al, bot");
    foreach ($rows as $r) {
        $x = (int) $r['n'];
        $w[(int) $r['al'] ? 'a' : 'h'] += $x;
        $w[(int) $r['bot'] ? 'bots' : 'helden'] += $x;
        $w['lvl'][(int) $r['l']] = ($w['lvl'][(int) $r['l']] ?? 0) + $x;
    }
    ksort($w['lvl']);
    $w['konten'] = (int) (sw_lm_rows($db, "SELECT COUNT(DISTINCT c.account) AS n FROM $von AND NOT (" . SW_WK_BOT . ')')[0]['n'] ?? 0);
    $on = sw_lm_rows($db, 'SELECT COALESCE(SUM(' . SW_WK_BOT . '), 0) AS b, COALESCE(SUM(NOT (' . SW_WK_BOT . ")), 0) AS s FROM $von AND c.online = 1")[0] ?? [];
    $w['on_bots'] = (int) ($on['b'] ?? 0);
    $w['on_sp'] = (int) ($on['s'] ?? 0);
    mysqli_close($db);
    if (!$rows) return [];
    set_transient('sw_wk_welt', $w, 5 * MINUTE_IN_SECONDS);
    return $w;
}

/** Stündlicher Schnappschuss – damit sich später sagen lässt, wie sich die Stufen seit einem Besuch verschoben haben. */
function sw_wk_schnapp(): void {
    global $wpdb;
    sw_wk_stand_install();
    update_option('sw_wk_stand_zuletzt', time(), false);
    $w = sw_wk_welt_jetzt(true);
    if (!$w) return;
    $wpdb->replace(sw_wk_stand_t(), ['ts' => intdiv(time(), 3600) * 3600,
        'daten' => wp_json_encode(array_intersect_key($w, array_flip(['a', 'h', 'bots', 'helden', 'konten', 'lvl'])))]);
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_wk_stand_t() . ' WHERE ts < %d', time() - SW_WK_STAND_TAGE * DAY_IN_SECONDS));
}
add_action('sw_wk_schnapp', 'sw_wk_schnapp');
add_action('init', function () {
    if (!wp_next_scheduled('sw_wk_schnapp')) wp_schedule_event(time() + 60, 'hourly', 'sw_wk_schnapp');
});

/** Der Schnappschuss, der zum Zeitpunkt $ts galt (höchstens eine halbe Stunde danach aufgenommen) – oder null. */
function sw_wk_stand_um(int $ts): ?array {
    global $wpdb;
    if (get_option('sw_wk_stand_ver') !== SW_WK_STAND_VER) return null;
    $d = $wpdb->get_var($wpdb->prepare('SELECT daten FROM ' . sw_wk_stand_t() . ' WHERE ts <= %d ORDER BY ts DESC LIMIT 1', $ts + 1800));
    $d = is_string($d) ? json_decode($d, true) : null;
    return is_array($d) ? $d : null;
}

/** [Ø Stufe, höchste Stufe] aus [Stufe => Anzahl]. */
function sw_wk_stufen(array $lvl): array {
    $n = array_sum($lvl);
    $sum = 0;
    foreach ($lvl as $l => $x) $sum += (int) $l * (int) $x;
    return [$n ? $sum / $n : 0.0, $lvl ? (int) max(array_keys($lvl)) : 0];
}

/** Veränderung als kleines Zeichen: ▲ +3 / ▼ −2, bei 0 nichts. */
function sw_wk_delta(float $d, int $dec = 0, string $nach = ''): string {
    if (abs($d) < ($dec ? 0.05 : 0.5)) return '';
    return ' <em class="' . ($d > 0 ? 'is-up' : 'is-down') . '">' . ($d > 0 ? '+' : '−') . esc_html(number_format_i18n(abs($d), $dec) . $nach) . '</em>';
}

function sw_wk_welt_html(array $chars, ?array $held, int $seit, string $art): string {
    global $wpdb;
    if ((int) get_option('sw_wk_stand_zuletzt', 0) < time() - HOUR_IN_SECONDS) sw_wk_schnapp();   // falls der Cron nicht läuft
    $w = sw_wk_welt_jetzt();
    if (!$w || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return '';
    $seit = max($seit, time() - SW_WK_MAX_TAGE * DAY_IN_SECONDS);
    $n = sw_lm_db_names();
    $z = fn($x) => esc_html(number_format_i18n((int) $x));

    // neu seit dem Besuch: Charaktere je Fraktion, Bots, Helden und Konten echter Spieler
    $neu = sw_lm_rows($db, 'SELECT COALESCE(SUM(c.race IN (' . SW_WK_ALLIANZ . ')), 0) AS a, COALESCE(SUM(c.race NOT IN (' . SW_WK_ALLIANZ . ')), 0) AS h,
        COALESCE(SUM(' . SW_WK_BOT . '), 0) AS bots, COALESCE(SUM(NOT (' . SW_WK_BOT . ")), 0) AS helden
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.deleteInfos_Account IS NULL AND " . SW_WK_ECHT . " AND c.creation_date > FROM_UNIXTIME($seit)")[0] ?? ['a' => 0, 'h' => 0, 'bots' => 0, 'helden' => 0];
    $konten = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['auth']}.account a WHERE a.joindate > FROM_UNIXTIME($seit) AND NOT (" . SW_WK_BOT . ') AND ' . SW_WK_ECHT)[0]['n'] ?? 0);

    // Stufenbänder: bis Stufe 20 in Fünfer-, sonst in Zehnerschritten bis zur Höchststufe des Zeitalters
    [$avg, $max] = sw_wk_stufen($w['lvl']);
    $cap = max((int) (function_exists('sw_wg_phase') ? (sw_wg_phase()['max'] ?? 0) : 0), $max, 1);
    $br = $cap <= 20 ? 5 : 10;
    $baender = [];
    for ($lo = 1; $lo <= $cap; $lo += $br) $baender[] = [$lo, min($cap, $lo + $br - 1), 0];
    foreach ($w['lvl'] as $l => $x) {
        $i = min(count($baender) - 1, intdiv(max(1, (int) $l) - 1, $br));
        $baender[$i][2] += (int) $x;
    }
    $ich = $held ? min(count($baender) - 1, intdiv(max(1, (int) $held['level']) - 1, $br)) : -1;

    // der eigene Held: wie viele sind gerade in seinem Gebiet
    $imGebiet = 0;
    if ($held && (int) $held['zone'] > 0) {
        $imGebiet = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE c.online = 1 AND c.zone = " . (int) $held['zone'] . ' AND c.guid <> ' . (int) $held['guid'] . ' AND ' . SW_WK_ECHT)[0]['n'] ?? 0);
    }
    mysqli_close($db);

    // Höchststand gleichzeitig online seit dem Besuch (Messreihe des Serverstatus, alle 5 min)
    $spitze = 0;
    if (function_exists('sw_ss_table') && get_option('sw_ss_db_ver')) {
        $spitze = (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(COALESCE(bots_online, 0) + COALESCE(spieler_online, 0)) FROM ' . sw_ss_table() . ' WHERE realm = 1 AND ts > %d', $seit));
    }
    $alt = sw_wk_stand_um($seit);
    [$avgAlt, $maxAlt] = $alt && !empty($alt['lvl']) ? sw_wk_stufen((array) $alt['lvl']) : [null, null];

    $wann = $art === 'besuch' ? 'seit deinem Besuch' : ($art === 'spiel' ? 'seit du im Spiel warst' : 'seit ' . wp_date('j. F', $seit));
    $sum = max(1, $w['a'] + $w['h']);
    $meine = $held ? (in_array((int) $held['race'], array_map('intval', explode(',', SW_WK_ALLIANZ)), true) ? 'a' : 'h') : '';
    $h = '<section class="sw-wk-seite sw-wk-welt" aria-labelledby="sw-wk-welt-h"><h2 id="sw-wk-welt-h">Die Welt in Zahlen <small>' . esc_html($wann) . '</small></h2>';

    // Allianz gegen Horde
    $h .= '<div class="sw-wk-fr"><p class="sw-wk-fr-kopf"><span class="is-a' . ($meine === 'a' ? ' is-ich' : '') . '">Allianz <b>' . $z($w['a']) . '</b>' . sw_wk_delta((float) $neu['a']) . '</span>'
        . '<span class="is-h' . ($meine === 'h' ? ' is-ich' : '') . '">' . sw_wk_delta((float) $neu['h']) . ' <b>' . $z($w['h']) . '</b> Horde</span></p>'
        . '<p class="sw-wk-fr-bar" role="img" aria-label="Allianz ' . round(100 * $w['a'] / $sum) . ' Prozent, Horde ' . round(100 * $w['h'] / $sum) . ' Prozent"><i style="width:' . round(100 * $w['a'] / $sum, 1) . '%"></i></p>';
    $unter = [];
    if ($meine !== '') {
        $d = $w[$meine] - $w[$meine === 'a' ? 'h' : 'a'];
        $unter[] = 'Deine Seite, die ' . ($meine === 'a' ? 'Allianz' : 'Horde') . ', ' . ($d > 0 ? 'liegt mit ' . number_format_i18n($d) . ' Helden vorn' : ($d < 0 ? 'liegt ' . number_format_i18n(-$d) . ' Helden zurück' : 'ist gleichauf'));
    }
    $fk = function_exists('sw_wg_fk_data') && function_exists('sw_sw_nav_visible') && sw_sw_nav_visible('/fraktionskrieg/') ? sw_wg_fk_data() : null;
    if ($fk && isset($fk['sum']['a'], $fk['sum']['h']) && ($fk['sum']['a'] || $fk['sum']['h'])) {
        $unter[] = '<a href="' . esc_url(home_url('/fraktionskrieg/')) . '">Fraktionskrieg</a> diese Woche ' . $z($fk['sum']['a']) . ' : ' . $z($fk['sum']['h']);
    }
    if ($unter) $h .= '<p class="sw-wk-klein">' . implode(' · ', array_map(fn($t) => strpos($t, '<a ') === false ? esc_html($t) : $t, $unter)) . '.</p>';
    $h .= '</div>';

    // Spieler und Bots
    $h .= '<dl class="sw-wk-zahlen">'
        . '<div><dt>Spieler</dt><dd>' . $z($w['konten']) . sw_wk_delta((float) $konten) . '</dd></div>'
        . '<div><dt>Bots</dt><dd>' . $z($w['bots']) . sw_wk_delta((float) $neu['bots']) . '</dd></div>'
        . '<div><dt>Gerade online</dt><dd>' . $z($w['on_sp'] + $w['on_bots']) . '</dd></div>'
        . ($spitze ? '<div><dt>Höchststand</dt><dd>' . $z($spitze) . '</dd></div>' : '<div><dt>Helden der Spieler</dt><dd>' . $z($w['helden']) . sw_wk_delta((float) $neu['helden']) . '</dd></div>')
        . '</dl>';

    // Stufenverteilung
    $hoch = max(1, max(array_column($baender, 2)));
    $h .= '<div class="sw-wk-st"><p class="sw-wk-st-kopf"><span>Stufen</span><span>Ø ' . esc_html(number_format_i18n($avg, 1)) . ($avgAlt !== null ? sw_wk_delta($avg - $avgAlt, 1) : '')
        . ' · höchste ' . $max . ($maxAlt !== null ? sw_wk_delta((float) ($max - $maxAlt)) : '') . '</span></p><ol class="sw-wk-st-bar">';
    foreach ($baender as $i => [$lo, $hi, $x]) {
        $h .= '<li class="' . ($i === $ich ? 'is-ich' : '') . '" title="Stufe ' . $lo . '–' . $hi . ': ' . esc_attr(number_format_i18n($x)) . '"><b>' . $z($x) . '</b>'
            . '<i style="height:' . max(3, round(100 * $x / $hoch)) . '%"></i><small>' . $lo . '–' . $hi . '</small></li>';
    }
    $h .= '</ol></div>';

    // was den eigenen Helden betrifft
    if ($held) {
        $ort = function_exists('sw_p_area') ? sw_p_area((int) $held['zone']) : '';
        $t = esc_html($held['name']) . ' (Stufe ' . (int) $held['level'] . '): <b>' . $z(max(0, $baender[$ich][2] - 1)) . '</b> weitere Helden in deinem Stufenbereich '
            . $baender[$ich][0] . '–' . $baender[$ich][1];
        if ($ort !== '') $t .= ', <b>' . $z($imGebiet) . '</b> gerade in ' . esc_html($ort);
        $h .= '<p class="sw-wk-klein sw-wk-ich">' . $t . '.</p>';
    }
    $ziel = function_exists('sw_sw_nav_visible') && sw_sw_nav_visible('/serverstatus/') ? ['/serverstatus/', 'Serverstatus'] : ['/karte/', 'Livekarte'];
    return $h . '<p class="sw-wk-fuss"><a href="' . esc_url(home_url($ziel[0])) . '">' . $ziel[1] . ' →</a></p></section>';
}

// ================================================================ Rechts: der Marktbericht
// Beruf (Skill-ID) => [Name, [[Item-Klasse, Unterklasse], …]] – welche Handelswaren zu ihm gehören
const SW_WK_BERUFE = [
    186 => ['Bergbau', [[7, 7]]], 164 => ['Schmiedekunst', [[7, 7]]], 202 => ['Ingenieurskunst', [[7, 7], [7, 1]]], 755 => ['Juwelenschleifen', [[7, 7], [3, -1]]],
    182 => ['Kräuterkunde', [[7, 9]]], 171 => ['Alchemie', [[7, 9]]], 393 => ['Kürschnerei', [[7, 6]]], 165 => ['Lederverarbeitung', [[7, 6]]],
    197 => ['Schneiderei', [[7, 5]]], 129 => ['Erste Hilfe', [[7, 5]]], 333 => ['Verzauberkunst', [[7, 12]]], 185 => ['Kochkunst', [[7, 8]]], 356 => ['Angeln', [[7, 8]]],
];

/**
 * Der Markt seit $T (volle Stunde), 10 min gecacht: Gold-Index jetzt/damals, Verkäufe, Umsatz, Kursbewegungen je Ware
 * [item => [kurs, veraenderung|null, verkauft]], Namen und Warenklassen. Leer, wenn die Börse nicht läuft.
 */
function sw_wk_markt(int $T): array {
    if (!function_exists('sw_bo_t') || !function_exists('sw_bo_kurs_at') || !get_option('sw_bo_db_ver')) return [];
    $key = 'sw_wk_markt_' . $T;
    $c = get_transient($key);
    if (is_array($c)) return $c;
    global $wpdb;
    $H = sw_bo_t('hours');
    $K = sw_bo_t('kurs');
    $m = ['T' => $T, 'idx' => null, 'idx_alt' => null, 'n' => 0, 'umsatz' => 0, 'waren' => [], 'namen' => [], 'kl' => []];
    $i = $wpdb->get_var("SELECT idx FROM $H WHERE idx IS NOT NULL ORDER BY hour DESC LIMIT 1");
    $m['idx'] = $i !== null ? (float) $i : null;
    $i = $wpdb->get_var($wpdb->prepare("SELECT idx FROM $H WHERE idx IS NOT NULL AND hour <= %d ORDER BY hour DESC LIMIT 1", $T));
    // Beginnt der Index erst nach $T (er startet mit der ersten Marktreform bei 100), gilt sein erster Stand
    if ($i === null) $i = $wpdb->get_var($wpdb->prepare("SELECT idx FROM $H WHERE idx IS NOT NULL AND hour > %d ORDER BY hour LIMIT 1", $T));
    $m['idx_alt'] = $i !== null ? (float) $i : null;
    $verk = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT item, SUM(sold) AS s, SUM(umsatz) AS u FROM $K WHERE hour >= %d GROUP BY item", $T), ARRAY_A) as $r) {
        $verk[(int) $r['item']] = (int) $r['s'];
        $m['n'] += (int) $r['s'];
        $m['umsatz'] += (int) $r['u'];
    }
    $jetzt = sw_bo_kurs_at(0);
    $alt = sw_bo_kurs_at($T - 1);
    foreach ($jetzt as $it => $k) {
        if ($k['k'] <= 0) continue;
        $chg = null;
        if (isset($alt[$it]) && $alt[$it]['k'] > 0 && $k['h'] >= $T) {
            $v = $k['k'] / $alt[$it]['k'];
            if (!function_exists('sw_bo_sane') || sw_bo_sane($v)) $chg = $v - 1;
        }
        $m['waren'][$it] = [$k['k'], $chg, $verk[$it] ?? 0];
    }
    if ($m['waren'] && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        foreach (array_chunk(array_keys($m['waren']), 500) as $teil) {
            foreach (sw_lm_rows($db, "SELECT t.entry, t.class, t.subclass, t.Quality, COALESCE(NULLIF(l.Name, ''), t.name) AS name FROM {$n['world']}.item_template t
                LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN (" . implode(',', array_map('intval', $teil)) . ')') as $r) {
                $m['namen'][(int) $r['entry']] = [(string) $r['name'], (int) $r['Quality']];
                $m['kl'][(int) $r['entry']] = [(int) $r['class'], (int) $r['subclass']];
            }
        }
        mysqli_close($db);
    }
    set_transient($key, $m, 10 * MINUTE_IN_SECONDS);
    return $m;
}

/** Eine Zeile Ware: Name (Link zur Börse), Kurs, Veränderung. */
function sw_wk_ware(array $m, int $it, string $vor = ''): string {
    [$name, $q] = $m['namen'][$it] ?? ['Gegenstand ' . $it, 1];
    [$kurs, $chg] = $m['waren'][$it];
    $col = defined('SW_P_QUALITY') ? (SW_P_QUALITY[$q] ?? '') : '';
    $url = function_exists('sw_bo_url') ? sw_bo_url($it, $name) : home_url('/boerse/');
    return '<li><a href="' . esc_url($url) . '"><span class="sw-wk-w">' . ($vor !== '' ? '<small>' . esc_html($vor) . '</small>' : '')
        . '<span' . ($col !== '' && $q > 1 ? ' style="color:' . esc_attr($col) . '"' : '') . '>' . esc_html($name) . '</span></span>'
        . '<span class="sw-wk-k">' . (function_exists('sw_bo_short_html') ? sw_bo_short_html((float) $kurs) : esc_html(sw_wk_geld((int) $kurs))) . '</span>'
        . ($chg !== null && abs($chg) >= 0.005 ? '<em class="' . ($chg > 0 ? 'is-up' : 'is-down') . '">' . ($chg > 0 ? '▲ +' : '▼ −') . esc_html(number_format_i18n(abs($chg) * 100, abs($chg) < 0.1 ? 1 : 0)) . ' %</em>' : '<em></em>')
        . '</a></li>';
}

function sw_wk_markt_html(array $chars, int $seit, string $art): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('boerse')) return '';
    $seit = max($seit, time() - SW_WK_MAX_TAGE * DAY_IN_SECONDS);
    // Wer erst vor ein paar Stunden da war, bekommt den Tag – in so kurzer Zeit bewegt sich kein Kurs
    $kurz = time() - $seit < 6 * HOUR_IN_SECONDS;
    $T = intdiv($kurz ? time() - DAY_IN_SECONDS : $seit, 3600) * 3600;
    $m = sw_wk_markt($T);
    if (!$m || !$m['waren']) return '';
    $wann = $kurz ? 'letzte 24 Stunden' : ($art === 'besuch' ? 'seit deinem Besuch' : ($art === 'spiel' ? 'seit du im Spiel warst' : 'seit ' . wp_date('j. F', $seit)));
    $h = '<section class="sw-wk-seite sw-wk-markt" aria-labelledby="sw-wk-markt-h"><h2 id="sw-wk-markt-h">Marktbericht <small>' . esc_html($wann) . '</small></h2>';

    // Bewegungen: nur Waren, die im Zeitraum gehandelt wurden und sich um mindestens 3 % bewegt haben
    $bew = array_filter($m['waren'], fn($w) => $w[1] !== null && abs($w[1]) >= 0.03 && $w[2] >= 1);
    uasort($bew, fn($a, $b) => $b[1] <=> $a[1]);
    $auf = array_slice(array_keys(array_filter($bew, fn($w) => $w[1] > 0)), 0, 3);
    $ab = array_slice(array_reverse(array_keys(array_filter($bew, fn($w) => $w[1] < 0))), 0, 3);

    // Zusammenfassung in einem Satz
    $d = $m['idx'] !== null && $m['idx_alt'] ? $m['idx'] / $m['idx_alt'] - 1 : null;
    if ($m['idx'] !== null) {
        $h .= '<p class="sw-wk-idx"><span>Gold-Index</span><b>' . esc_html(number_format_i18n($m['idx'], 1)) . '</b>'
            . ($d !== null && abs($d) >= 0.0005 ? '<em class="' . ($d > 0 ? 'is-up' : 'is-down') . '">' . ($d > 0 ? '▲ +' : '▼ −') . esc_html(number_format_i18n(abs($d) * 100, 1)) . ' %</em>' : ($d !== null ? '<em>unverändert</em>' : '')) . '</p>';
    }
    $satz = $d === null ? (count($auf) > count($ab) ? 'Mehr Waren steigen als fallen.' : (count($ab) > count($auf) ? 'Mehr Waren fallen als steigen.' : 'Der Markt hält sich die Waage.'))
        : ($d >= 0.03 ? 'Die Preise ziehen an – wer verkaufen will, hat gute Karten.' : ($d <= -0.03 ? 'Die Preise geben nach – eine gute Zeit zum Einkaufen.' : 'Die Preise sind insgesamt stabil.'));
    $h .= '<p class="sw-wk-klein">' . esc_html($satz) . ($m['n'] ? ' <b>' . esc_html(number_format_i18n($m['n'])) . '</b> Verkäufe, Umsatz <b>' . esc_html(sw_wk_geld((int) $m['umsatz'])) . '</b>.' : ' Im Zeitraum wurde nichts verkauft.') . '</p>';

    if ($auf) $h .= '<h3>Gewinner</h3><ul class="sw-wk-waren">' . implode('', array_map(fn($it) => sw_wk_ware($m, $it), $auf)) . '</ul>';
    if ($ab) $h .= '<h3>Verlierer</h3><ul class="sw-wk-waren">' . implode('', array_map(fn($it) => sw_wk_ware($m, $it), $ab)) . '</ul>';

    // Für dich: Waren zu den Berufen der eigenen Charaktere, sonst das Meistgehandelte; dazu die eigenen Auktionen
    $fuer = [];
    $lauf = 0;
    if ($chars && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $gids = implode(',', array_map(fn($c) => (int) $c['guid'], $chars));
        $gezeigt = array_flip(array_merge($auf, $ab));
        $unter = [];
        foreach (sw_lm_rows($db, "SELECT skill, MAX(value) AS v FROM {$n['char']}.character_skills WHERE guid IN ($gids) AND skill IN (" . implode(',', array_keys(SW_WK_BERUFE)) . ') GROUP BY skill ORDER BY v DESC') as $r) {
            [$beruf, $klassen] = SW_WK_BERUFE[(int) $r['skill']];
            $sig = wp_json_encode($klassen[0]);
            if (isset($unter[$sig]) || count($fuer) >= 3) continue;
            $unter[$sig] = 1;
            $best = 0;
            foreach ($m['waren'] as $it => $w) {
                if (isset($gezeigt[$it]) || !isset($m['kl'][$it])) continue;
                [$kl, $sub] = $m['kl'][$it];
                $passt = false;
                foreach ($klassen as [$k1, $s1]) if ($kl === $k1 && ($s1 < 0 || $sub === $s1)) $passt = true;
                if ($passt && (!$best || $w[2] > $m['waren'][$best][2])) $best = $it;
            }
            if ($best) {
                $fuer[] = sw_wk_ware($m, $best, $beruf);
                $gezeigt[$best] = 1;
            }
        }
        $lauf = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.auctionhouse WHERE itemowner IN ($gids) AND time > UNIX_TIMESTAMP()")[0]['n'] ?? 0);
        mysqli_close($db);
    }
    if ($fuer) {
        $h .= '<h3>Für deine Berufe</h3><ul class="sw-wk-waren">' . implode('', $fuer) . '</ul>';
    } else {
        $viel = array_filter($m['waren'], fn($w) => $w[2] > 0);
        uasort($viel, fn($a, $b) => $b[2] <=> $a[2]);
        $viel = array_slice(array_diff(array_keys($viel), $auf, $ab), 0, $auf || $ab ? 2 : 4);
        if ($viel) $h .= '<h3>Viel gehandelt</h3><ul class="sw-wk-waren">' . implode('', array_map(fn($it) => sw_wk_ware($m, $it), $viel)) . '</ul>';
    }
    if ($lauf) {
        $t = 'Du hast <b>' . esc_html(number_format_i18n($lauf)) . '</b> ' . ($lauf === 1 ? 'Auktion' : 'Auktionen') . ' laufen';
        $h .= '<p class="sw-wk-klein sw-wk-ich">' . (function_exists('sw_pf_url') && sw_sw_on('postfach') ? '<a href="' . esc_url(sw_pf_url('', 'auktionen')) . '">' . $t . '</a>' : $t) . '.</p>';
    }
    return $h . '<p class="sw-wk-fuss"><a href="' . esc_url(home_url('/boerse/')) . '">Zur Börse →</a></p></section>';
}
