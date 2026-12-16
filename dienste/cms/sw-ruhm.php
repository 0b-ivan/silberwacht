<?php
/*
 * Plugin Name: SW Ruhmespunkte
 * Description: Shop-Währung "Ruhmespunkte" (myCred) und alles, wofür es sie gibt:
 *   Spielzeit (Festtage doppelt), jeder Spieltag, Stufen-Meilensteine, Erfolge, Bosse und seltene Gegner,
 *   Teilnahme an Stadtbelagerungen, Freunde werben – dazu die Seite /ruhm/ ([sw_ruhm]).
 *   Registrierung (100) und täglicher Besuch der Website (5) laufen über die myCred-Regeln (shop-setup.sh).
 * Gutschriften über myCred mit eigener Referenz + ref_id; has_entry() verhindert doppelte Vergabe.
 * Takt: stündlich (sw_playtime_rewards) und alle 5 Minuten (sw_ruhm_belagerung). init.sh stößt WP-Cron alle 5 min an.
 */
defined('ABSPATH') || exit;

const SW_RUHM_NAME = ['singular' => 'Ruhmespunkt', 'plural' => 'Ruhmespunkte'];
const SW_RUHM = [
    'spielzeit'  => 10,   // pro Stunde Spielzeit
    'festfaktor' => 2,    // Spielzeit während eines Festes
    'spieltag'   => 10,   // jeder Tag, an dem man im Spiel war
    'erfolg'     => 3,    // je neuem Erfolg (ab Start des Systems)
    'erfolg_tag' => 60,   // höchstens so viel pro Tag aus Erfolgen
    'boss'       => 10,   // Boss getötet (Dungeon/Weltboss)
    'selten'     => 5,    // seltener Gegner getötet
    'belagerung' => 50,   // in der Stadt, während sie belagert wird
    'werber'     => 250,  // geworbener Freund erreicht Stufe 20
    'geworben'   => 100,  // … und er selbst bekommt das hier
    'werben_max' => 10,   // so viele Freunde zählen höchstens
    'stufen'     => [10 => 20, 20 => 40, 30 => 60, 40 => 80, 50 => 100, 60 => 200, 70 => 250, 80 => 300],
];
const SW_RUHM_CITY_ZONES = [0 => 1519, 1 => 1537, 2 => 1657, 3 => 3557, 4 => 1637, 5 => 1497, 6 => 1638, 7 => 3487];
// Unterstadt/Donnerfels: der Belagerungsweg führt auch durch die Nachbarzone (Ruinen von Lordaeron in Tirisfal,
// Mulgore unter den Plateaus) – dort zählt, wer im Umkreis des Weges steht: [Zone, x, y, Radius]
const SW_RUHM_CITY_UMKREIS = [5 => [85, 1760.0, 235.0, 330.0], 6 => [215, -1420.0, 90.0, 260.0]];
const SW_PLAYTIME_META = 'sw_playtime_seen';

/** Punkte pro Spielstunde (CMS_POINTS_PER_HOUR in .env überschreibt). */
function sw_ruhm_rate(): int {
    return (int) (getenv('CMS_POINTS_PER_HOUR') ?: SW_RUHM['spielzeit']);
}

function sw_ruhm_name(bool $plural = true): string {
    return SW_RUHM_NAME[$plural ? 'plural' : 'singular'];
}

// ---------------------------------------------------------------- Umbenennung (einmalig, danach gehört es dem Admin)
add_action('init', function () {
    if ((int) get_option('sw_ruhm_version') >= 1 || !function_exists('mycred')) return;
    $c = get_option('mycred_pref_core', []);
    $c['name'] = SW_RUHM_NAME;
    $c['before'] = '';
    $c['after'] = 'Ruhm';
    update_option('mycred_pref_core', $c);
    $g = get_option('woocommerce_mycred_settings', []);
    if ($g) {
        $g['title'] = 'Ruhmespunkte';
        $g['description'] = 'Der Betrag wird von deinen Ruhmespunkten abgezogen.';
        $g['total_label'] = 'Summe in Ruhmespunkten';
        update_option('woocommerce_mycred_settings', $g);
    }
    if (!get_option('sw_ruhm_start')) update_option('sw_ruhm_start', time());
    update_option('sw_ruhm_version', 1);
}, 20);

// ---------------------------------------------------------------- Referenzen im myCred-Verlauf
add_filter('mycred_all_references', function ($refs) {
    return $refs + ['sw_playtime' => 'Spielzeit', 'sw_spieltag' => 'Spieltag', 'sw_stufe' => 'Stufenaufstieg',
        'sw_erfolg' => 'Erfolg', 'sw_boss' => 'Boss besiegt', 'sw_selten' => 'Seltener Gegner',
        'sw_belagerung' => 'Stadtbelagerung', 'sw_werben' => 'Freund geworben'];
});

// ---------------------------------------------------------------- Takt
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_playtime_rewards')) wp_schedule_event(time() + 300, 'hourly', 'sw_playtime_rewards');
    if (!wp_next_scheduled('sw_ruhm_belagerung')) wp_schedule_event(time() + 60, 'sw_5min', 'sw_ruhm_belagerung');
});
add_action('sw_playtime_rewards', 'sw_ruhm_stuendlich');
add_action('sw_ruhm_belagerung', 'sw_ruhm_belagerung');

/** Spiel-Accounts der Website-Nutzer: account id → [user id, Benutzername, totaltime, last_login]. */
function sw_ruhm_accounts($db): array {
    $users = get_users(['fields' => ['ID', 'user_login'], 'number' => -1]);
    if (!$users) return [];
    $byName = [];
    foreach ($users as $u) $byName[strtoupper($u->user_login)] = (int) $u->ID;
    $n = sw_lm_db_names();
    $in = implode(',', array_map(fn($x) => "'" . mysqli_real_escape_string($db, $x) . "'", array_keys($byName)));
    $out = [];
    foreach (sw_lm_rows($db, "SELECT id, username, totaltime, UNIX_TIMESTAMP(last_login) AS last_login FROM {$n['auth']}.account WHERE username IN ($in)") as $r) {
        $uid = $byName[strtoupper($r['username'])] ?? 0;
        if ($uid) $out[(int) $r['id']] = ['user' => $uid, 'total' => 0, 'last' => (int) $r['last_login']];
    }
    // Spielzeit = Summe der eigenen Charaktere (wie bisher; account.totaltime zählt auch abgegebene Charaktere mit)
    if ($out) {
        foreach (sw_lm_rows($db, "SELECT account, SUM(totaltime) AS t FROM {$n['char']}.characters WHERE account IN ("
                . implode(',', array_keys($out)) . ") AND deleteDate IS NULL GROUP BY account") as $r) {
            $out[(int) $r['account']]['total'] = (int) $r['t'];
        }
    }
    return $out;
}

function sw_ruhm_give(string $ref, int $user, int $amount, string $entry, int $refId): bool {
    if ($amount <= 0 || !function_exists('mycred_add')) return false;
    if (mycred()->has_entry($ref, $refId, $user)) return false;
    return (bool) mycred_add($ref, $user, $amount, $entry, $refId);
}

/** Stündlich: Spielzeit, Spieltag, Stufen, Erfolge, Bosse, Werben. Gibt eine Übersicht zurück (für WP-CLI). */
function sw_ruhm_stuendlich(): array {
    $sum = [];
    if (!function_exists('mycred_add') || !function_exists('sw_lm_connect')) return $sum;
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    $acc = sw_ruhm_accounts($db);
    if (!$acc) { mysqli_close($db); return $sum; }
    $add = function ($what, $n = 1) use (&$sum) { $sum[$what] = ($sum[$what] ?? 0) + $n; };
    $ids = implode(',', array_keys($acc));
    $fest = function_exists('sw_ev_state') ? sw_ev_state()['fest'] : null;

    // Spielzeit (Account-Zähler; ab dem ersten Lauf, in dem es den Website-Nutzer gibt)
    foreach ($acc as $a) {
        $seen = get_user_meta($a['user'], SW_PLAYTIME_META, true);
        if ($seen === '' || $a['total'] < (int) $seen) { update_user_meta($a['user'], SW_PLAYTIME_META, $a['total']); continue; }
        $hours = intdiv($a['total'] - (int) $seen, 3600);
        if ($hours <= 0) continue;
        $rate = sw_ruhm_rate() * ($fest ? SW_RUHM['festfaktor'] : 1);
        mycred_add('sw_playtime', $a['user'], $hours * $rate, sprintf('%d %s Spielzeit%s', $hours, $hours === 1 ? 'Stunde' : 'Stunden',
            $fest ? ' (' . $fest['name'] . ': doppelt)' : ''));
        update_user_meta($a['user'], SW_PLAYTIME_META, (int) $seen + $hours * 3600);
        $add('spielzeit', $hours * $rate);
    }

    // Spieltag: heute im Spiel gewesen
    $today = (int) wp_date('Ymd');
    foreach ($acc as $a) {
        if ($a['last'] && (int) wp_date('Ymd', $a['last']) === $today
            && sw_ruhm_give('sw_spieltag', $a['user'], SW_RUHM['spieltag'], 'Heute im Spiel gewesen', $today)) $add('spieltag', SW_RUHM['spieltag']);
    }

    // Stufen-Meilensteine je Charakter
    foreach (sw_lm_rows($db, "SELECT guid, name, level, account FROM {$n['char']}.characters WHERE account IN ($ids) AND deleteDate IS NULL") as $c) {
        $user = $acc[(int) $c['account']]['user'];
        foreach (SW_RUHM['stufen'] as $lvl => $pts) {
            if ((int) $c['level'] < $lvl) break;
            if (sw_ruhm_give('sw_stufe', $user, $pts, sprintf('%s erreicht Stufe %d', $c['name'], $lvl), (int) $c['guid'] * 100 + $lvl)) $add('stufe', $pts);
        }
    }

    // Erfolge seit Start (Tageshöchstwert je Konto)
    $start = (int) get_option('sw_ruhm_start', time());
    $perDay = [];
    foreach (sw_lm_rows($db, "SELECT ca.guid, ca.achievement, ca.date, c.name, c.account FROM {$n['char']}.character_achievement ca
            JOIN {$n['char']}.characters c ON c.guid = ca.guid WHERE c.account IN ($ids) AND ca.date >= $start ORDER BY ca.date") as $r) {
        $user = $acc[(int) $r['account']]['user'];
        $day = $user . ':' . wp_date('Ymd', (int) $r['date']);
        if (($perDay[$day] ?? 0) + SW_RUHM['erfolg'] > SW_RUHM['erfolg_tag']) continue;
        if (sw_ruhm_give('sw_erfolg', $user, SW_RUHM['erfolg'], $r['name'] . ': Erfolg errungen', (int) $r['guid'] * 10000 + (int) $r['achievement'])) {
            $perDay[$day] = ($perDay[$day] ?? 0) + SW_RUHM['erfolg'];
            $add('erfolg', SW_RUHM['erfolg']);
        }
    }

    // Bosse und seltene Gegner aus dem Ereignis-Feed (24 h Vorrat, stündlich gelesen)
    $last = (int) get_option('sw_ruhm_feed_id', 0);
    $max = $last;
    foreach (sw_lm_rows($db, "SELECT f.id, f.type, f.guid, f.name, f.target_entry, c.account,
            COALESCE(NULLIF(l.Name, ''), t.name) AS target FROM {$n['char']}.sw_livemap_feed f
            JOIN {$n['char']}.characters c ON c.guid = f.guid
            LEFT JOIN {$n['world']}.creature_template t ON t.entry = f.target_entry
            LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = f.target_entry AND l.locale = 'deDE'
            WHERE f.id > $last AND f.is_bot = 0 AND f.type IN ('boss', 'rare') AND c.account IN ($ids) ORDER BY f.id") as $r) {
        $max = max($max, (int) $r['id']);
        $boss = $r['type'] === 'boss';
        $pts = SW_RUHM[$boss ? 'boss' : 'selten'];
        if (sw_ruhm_give($boss ? 'sw_boss' : 'sw_selten', $acc[(int) $r['account']]['user'], $pts,
            sprintf('%s besiegt %s', $r['name'], $r['target'] ?: ($boss ? 'einen Boss' : 'einen seltenen Gegner')), (int) $r['id'])) $add($boss ? 'boss' : 'selten', $pts);
    }
    if ($max > $last) update_option('sw_ruhm_feed_id', $max, false);

    // Freunde werben: sobald ein Charakter des Geworbenen Stufe 20 erreicht
    $recruits = get_users(['meta_key' => 'sw_werber', 'fields' => ['ID', 'display_name']]);
    foreach ($recruits as $u) {
        $werber = (int) get_user_meta($u->ID, 'sw_werber', true);
        if (!$werber || !get_userdata($werber)) continue;
        $aid = array_search((int) $u->ID, array_map(fn($a) => $a['user'], $acc), true);
        if ($aid === false) continue;
        $lvl = (int) (sw_lm_rows($db, "SELECT MAX(level) AS l FROM {$n['char']}.characters WHERE account = " . (int) $aid)[0]['l'] ?? 0);
        if ($lvl < 20) continue;
        if (!mycred()->has_entry('sw_werben', (int) $u->ID, $werber) && sw_ruhm_count($werber, 'sw_werben') >= SW_RUHM['werben_max']) continue;
        if (sw_ruhm_give('sw_werben', $werber, SW_RUHM['werber'], 'Dein geworbener Freund ' . $u->display_name . ' hat Stufe 20 erreicht', (int) $u->ID)) $add('werben', SW_RUHM['werber']);
        sw_ruhm_give('sw_werben', (int) $u->ID, SW_RUHM['geworben'], 'Willkommensgeschenk deines Werbers: Stufe 20 erreicht', (int) $u->ID);
    }
    mysqli_close($db);
    return $sum;
}

function sw_ruhm_count(int $user, string $ref): int {
    global $wpdb;
    $t = mycred()->log_table;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE user_id = %d AND ref = %s", $user, $ref));
}

/** Alle 5 Minuten: wer (echter Spieler) gerade in einer belagerten Hauptstadt ist, bekommt einmal pro Belagerung Punkte. */
function sw_ruhm_belagerung(): array {
    $sum = [];
    if (!function_exists('mycred_add') || !function_exists('sw_lm_connect')) return $sum;
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    $sieges = sw_lm_rows($db, "SELECT city, started FROM {$n['char']}.sw_livemap_events
        WHERE type = 'siege' AND active = 1 AND cinematic = 0 AND upd >= UNIX_TIMESTAMP() - 15");
    if ($sieges && ($acc = sw_ruhm_accounts($db))) {
        $ids = implode(',', array_keys($acc));
        foreach ($sieges as $s) {
            $zone = SW_RUHM_CITY_ZONES[(int) $s['city']] ?? 0;
            $wo = "l.zone = $zone";
            if (isset(SW_RUHM_CITY_UMKREIS[(int) $s['city']])) {
                [$z2, $cx, $cy, $r] = SW_RUHM_CITY_UMKREIS[(int) $s['city']];
                $wo = sprintf('(l.zone = %d OR (l.zone = %d AND POW(l.x - %F, 2) + POW(l.y - %F, 2) <= %F))', $zone, $z2, $cx, $cy, $r * $r);
            }
            $cityName = defined('SW_EV_CITIES') ? (SW_EV_CITIES[(int) $s['city']] ?? 'einer Hauptstadt') : 'einer Hauptstadt';
            foreach (sw_lm_rows($db, "SELECT l.name, c.account FROM {$n['char']}.sw_livemap l JOIN {$n['char']}.characters c ON c.guid = l.guid
                    WHERE l.is_bot = 0 AND $wo AND l.upd >= UNIX_TIMESTAMP() - 30 AND c.account IN ($ids)") as $p) {
                if (sw_ruhm_give('sw_belagerung', $acc[(int) $p['account']]['user'], SW_RUHM['belagerung'],
                    sprintf('%s kämpfte bei der Belagerung von %s', $p['name'], $cityName), (int) $s['started'])) $sum[] = $p['name'];
            }
        }
    }
    mysqli_close($db);
    return $sum;
}

// ---------------------------------------------------------------- Freunde werben: ?werber=<Code> merken
// Zufälliger Code statt Benutzername: der Website-Login ist zugleich der Name des Spiel-Accounts und soll nicht öffentlich werden
function sw_ruhm_werbecode(int $user): string {
    $c = (string) get_user_meta($user, 'sw_werbecode', true);
    if ($c === '') {
        $c = strtolower(wp_generate_password(8, false));
        update_user_meta($user, 'sw_werbecode', $c);
    }
    return $c;
}
function sw_ruhm_werber_by_code(string $code): ?WP_User {
    $code = preg_replace('/[^a-z0-9]/', '', strtolower($code));
    if (strlen($code) < 6 || strlen($code) > 32) return null;
    $u = get_users(['meta_key' => 'sw_werbecode', 'meta_value' => $code, 'number' => 1]);
    return $u ? $u[0] : null;
}
add_action('init', function () {
    if (empty($_GET['werber']) || is_user_logged_in()) return;
    $code = sanitize_key(wp_unslash($_GET['werber']));
    if (sw_ruhm_werber_by_code($code)) setcookie('sw_werber', $code, time() + 30 * DAY_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
});
add_action('register_form', function () {
    $code = sanitize_key(wp_unslash($_GET['werber'] ?? $_COOKIE['sw_werber'] ?? ''));
    if ($code && sw_ruhm_werber_by_code($code)) {
        echo '<input type="hidden" name="sw_werber" value="' . esc_attr($code) . '"><p class="sw-werber">Du wurdest von einem Freund eingeladen: '
            . 'Sobald einer deiner Charaktere Stufe 20 erreicht, bekommt ihr beide Ruhmespunkte.</p>';
    }
});
add_action('user_register', function ($user_id) {
    $ref = sw_ruhm_werber_by_code(sanitize_key(wp_unslash($_POST['sw_werber'] ?? $_COOKIE['sw_werber'] ?? '')));
    if ($ref && (int) $ref->ID !== (int) $user_id) update_user_meta($user_id, 'sw_werber', (int) $ref->ID);
});

// ---------------------------------------------------------------- WP-CLI: wp sw-ruhm takt
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-ruhm', new class {
        /** Vergibt sofort alles Fällige (wie die Cron-Läufe). */
        public function takt() {
            WP_CLI::log('stündlich: ' . wp_json_encode(sw_ruhm_stuendlich()));
            WP_CLI::log('Belagerung: ' . wp_json_encode(sw_ruhm_belagerung()));
        }
    });
}

// ---------------------------------------------------------------- Seite /ruhm/
add_shortcode('sw_ruhm', function () {
    $R = SW_RUHM;
    $fest = function_exists('sw_ev_state') ? sw_ev_state()['fest'] : null;
    $h = get_option('mycred_pref_hooks', []);
    $reg = (int) ($h['hook_prefs']['registration']['creds'] ?? 0);
    $day = (int) ($h['hook_prefs']['logging_in']['creds'] ?? 0);
    $stufen = implode(' · ', array_map(fn($l, $p) => "$l: <strong>$p</strong>", array_keys($R['stufen']), $R['stufen']));
    $rows = [
        ['⏳', 'Spielzeit', '<strong>' . sw_ruhm_rate() . "</strong> pro Stunde – während eines Festes <strong>doppelt</strong>"
            . ($fest ? ' (gerade: ' . esc_html($fest['name']) . '!)' : '')],
        ['📅', 'Jeder Spieltag', "<strong>{$R['spieltag']}</strong> für jeden Tag, an dem du im Spiel warst"],
        ['⬆️', 'Stufen-Meilensteine', "je Charakter bei Stufe $stufen"],
        ['🏆', 'Erfolge', "<strong>{$R['erfolg']}</strong> je neuem Erfolg (bis {$R['erfolg_tag']} am Tag)"],
        ['🐉', 'Bosse & seltene Gegner', "<strong>{$R['boss']}</strong> je Boss, <strong>{$R['selten']}</strong> je seltenem Gegner"],
        ...((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? [['⚔️', 'Stadtbelagerung', "<strong>{$R['belagerung']}</strong>, wenn du dabei bist, während eine Hauptstadt belagert wird"]] : []),   // SW-2
        ...(defined('SW_WACHE') && sw_sw_on('wachdienst') ? [['🛡️', 'Wachdienst', '12 Stunden Kommando über einen Trupp der <a href="' . esc_url(home_url('/stadtwache/#wachdienst')) . '">Stadtwache</a>: <strong>'
            . SW_WACHE['appell'] . '</strong> je Appell, <strong>' . SW_WACHE['alarm'] . '</strong> je gemeldeter Belagerung (+' . SW_WACHE['einsatz'] . ' im Einsatz), <strong>'
            . SW_WACHE['beute'] . '</strong> je erschlagenem Belagerer, <strong>' . SW_WACHE['sold'] . '</strong> Sold']] : []),
        ...(defined('SW_BH_RUHM') && sw_sw_on('bildhochladen') ? [['🖼️', 'Bilder einsenden', '<strong>' . SW_BH_RUHM['bild'] . '</strong> je Bild, das ins <a href="'
            . esc_url(home_url('/bildarchiv/')) . '">Bildarchiv</a> aufgenommen wird, <strong>+' . SW_BH_RUHM['erstes'] . '</strong> fürs erste Bild zu einem Thema der Wissensdatenbank (bis '
            . SW_BH_RUHM['tag'] . ' am Tag)']] : []),
        ['🤝', 'Freunde werben', "<strong>{$R['werber']}</strong> für dich und <strong>{$R['geworben']}</strong> für deinen Freund, sobald er Stufe 20 erreicht (bis {$R['werben_max']} Freunde)"],
        ['🌐', 'Website', ($reg ? "<strong>$reg</strong> zur Begrüßung, " : '') . ($day ? "<strong>$day</strong> pro Tag, an dem du dich hier anmeldest" : '')],
    ];
    $out = '<p class="sw-shop-intro">Ruhmespunkte bekommst du fürs Spielen – nicht für Geld. Du gibst sie im <a href="'
        . esc_url(home_url('/shop/')) . '">Shop</a> für Haustiere, Spielzeug, Wappenröcke und Charakter-Dienste aus. Gutgeschrieben wird stündlich' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? ', bei Belagerungen alle 5 Minuten' : '') . '.</p>';
    $out .= '<div class="sw-ruhm-grid">';
    foreach ($rows as [$icon, $t, $d]) {
        $out .= '<article class="sw-card-a"><p class="sw-ruhm-icon" aria-hidden="true">' . $icon . '</p><h3>' . esc_html($t) . '</h3><p>' . $d . '</p></article>';
    }
    $out .= '</div>';

    if (!is_user_logged_in()) {
        return $out . '<p><a href="' . esc_url(wp_login_url(get_permalink())) . '">Melde dich an</a>, um dein Guthaben, deine letzten Gutschriften und deinen Werbe-Link zu sehen.</p>';
    }
    $uid = get_current_user_id();
    $u = wp_get_current_user();
    $out .= '<h2>Dein Ruhm</h2><p class="sw-ruhm-balance">' . (function_exists('sw_balance_html') ? sw_balance_html() : '') . '</p>';
    // Werbe-Link
    $link = add_query_arg(['action' => 'register', 'werber' => sw_ruhm_werbecode($uid)], wp_login_url());
    $n = sw_ruhm_count($uid, 'sw_werben');
    $out .= '<h3>Dein Werbe-Link</h3><p><input type="text" readonly class="sw-ruhm-link" aria-label="Dein Werbe-Link zum Kopieren" value="' . esc_attr($link) . '" onclick="this.select()"></p>'
        . '<p class="sw-muted">Wer sich über diesen Link registriert, ist dein geworbener Freund. Bisher erreicht: ' . (int) $n . ' von ' . (int) $R['werben_max'] . '.</p>';
    // Letzte Gutschriften
    global $wpdb;
    $t = mycred()->log_table;
    $log = $wpdb->get_results($wpdb->prepare("SELECT creds, entry, time FROM $t WHERE user_id = %d ORDER BY time DESC, id DESC LIMIT 15", $uid));
    if ($log) {
        $out .= '<h3>Letzte Buchungen</h3><ul class="sw-ruhm-log">';
        foreach ($log as $l) {
            $out .= '<li><span class="' . ($l->creds >= 0 ? 'plus' : 'minus') . '">' . ($l->creds >= 0 ? '+' : '') . number_format_i18n((float) $l->creds)
                . '</span> ' . esc_html(strip_tags(strtr($l->entry, ['%plural%' => sw_ruhm_name(), '%singular%' => sw_ruhm_name(false), '%_plural%' => sw_ruhm_name()]))) . ' <span class="sw-muted">· ' . esc_html(date_i18n('j. M, H:i', (int) $l->time)) . '</span></li>';
        }
        $out .= '</ul>';
    }
    return $out;
});

// ---------------------------------------------------------------- Ruhm-Meldung (myCred-Zusatz „Notifications“), seit 2026-11-20
// Vorher: graue Standardbox oben rechts, Betrag als <h1> (erbte den riesigen Seitentitel), nach 3 s weg.
// Jetzt: eigene kleine Karte im Stil der Seite (CSS in theme-sw/style.css, .sw-rn), 7 s sichtbar, myCred-CSS aus.
add_filter('option_mycred_pref_core', function ($c) {
    if (!is_array($c)) return $c;
    $c['notifications'] = array_merge(['life' => 7, 'template' => '<p>%entry%</p><h1>%cred_f%</h1>'], (array) ($c['notifications'] ?? []),
        ['use_css' => 0, 'duration' => 7]);
    return $c;
});
add_filter('mycred_notifications_note', function ($note, $request) {
    $amount = (float) ($request['amount'] ?? 0);
    $text = preg_match('#<p>(.*?)</p>#s', (string) $note, $m) ? wp_strip_all_tags($m[1]) : wp_strip_all_tags((string) ($request['entry'] ?? ''));
    $betrag = ($amount < 0 ? '−' : '+') . number_format_i18n(abs($amount)) . ' Ruhm';
    return '<div class="sw-rn' . ($amount < 0 ? ' is-minus' : '') . '"><img src="' . esc_url(home_url('/zam/images/wow/icons/medium/achievement_guildperk_honorablemention.jpg'))
        . '" alt="" width="34" height="34"><div class="sw-rn-txt"><b>' . esc_html($betrag) . '</b>' . ($text !== '' ? '<span>' . esc_html($text) . '</span>' : '') . '</div></div>';
}, 10, 2);
