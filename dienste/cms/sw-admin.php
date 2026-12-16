<?php
/*
 * Plugin Name: SW Spielerbereich
 * Description: Der WP-Adminbereich ist für Spieler das Konto (acore-cms: Charaktere, Befreien, Post, Sicherheit).
 *              Hier bekommt er das Aussehen der Website (dunkel/gold, Vollkorn + Fira Sans), deutsche Texte,
 *              ein aufgeräumtes Menü und ein eigenes Dashboard ("Dein Konto", "Deine Charaktere", "In der Welt").
 *              Stile: theme-sw/admin.css, Übersetzungen der acore-Seiten: theme-sw/js/admin-de.js.
 */
defined('ABSPATH') || exit;

// GitHub-Dunkel (acore-cms) → Farben der Website (theme-sw/theme.json)
const SW_ADM_RECOLOR = [
    '#0d1117' => '#14110e', '#161b22' => '#1c1813', '#21262d' => '#2a231b', '#1c2128' => '#221d17',
    '#30363d' => '#3a3128', '#484f58' => '#5a4c3c', '#c9d1d9' => '#e8dcc4', '#e6edf3' => '#f1e6cf',
    '#8b949e' => '#b3a68c', '#9aa4af' => '#b3a68c', '#58a6ff' => '#e2b04a', '#1f6feb' => '#c8952f',
    '#388bfd' => '#e2b04a', '#2f81f7' => '#c8952f', '#79c0ff' => '#f0cd7a', '#1c2b45' => '#3a2e1c',
    'rgba(88, 166, 255, 0.25)' => 'rgba(226, 176, 74, 0.25)', 'rgba(13, 17, 23, 0.78)' => 'rgba(20, 17, 14, 0.82)',
];

function sw_adm_is_player(): bool {
    return !current_user_can('edit_posts');
}

// ---------------------------------------------------------------- Aussehen
// Immer das dunkle Schema von acore-cms (unsere Farben liegen darüber); Umschalter und Farbschema-Wahl entfallen
add_filter('get_user_metadata', function ($value, $object_id, $meta_key) {
    return $meta_key === 'acore_dark_mode' ? ['1'] : $value;
}, 10, 3);
add_filter('get_user_option_admin_color', fn() => 'fresh');
add_action('admin_init', fn() => remove_action('admin_color_scheme_picker', 'admin_color_scheme_picker'));

add_action('admin_enqueue_scripts', function () {
    $dir = get_stylesheet_directory();
    $uri = get_stylesheet_directory_uri();
    if (is_readable("$dir/admin.css")) {
        wp_enqueue_style('sw-admin', "$uri/admin.css", [], (string) filemtime("$dir/admin.css"));
        $fonts = get_theme_root_uri('twentytwentyfive') . '/twentytwentyfive/assets/fonts';
        wp_add_inline_style('sw-admin', "
@font-face { font-family: 'Vollkorn'; src: url('$fonts/vollkorn/Vollkorn-VariableFont_wght.woff2') format('woff2'); font-weight: 400 900; font-display: swap; }
@font-face { font-family: 'Fira Sans'; src: url('$fonts/fira-sans/FiraSans-Regular.woff2') format('woff2'); font-weight: 400; font-display: swap; }
@font-face { font-family: 'Fira Sans'; src: url('$fonts/fira-sans/FiraSans-Medium.woff2') format('woff2'); font-weight: 500; font-display: swap; }
@font-face { font-family: 'Fira Sans'; src: url('$fonts/fira-sans/FiraSans-SemiBold.woff2') format('woff2'); font-weight: 600; font-display: swap; }
@font-face { font-family: 'Fira Sans'; src: url('$fonts/fira-sans/FiraSans-Bold.woff2') format('woff2'); font-weight: 700; font-display: swap; }");
    }
    // Dunkles Schema von acore-cms in unseren Farben: dessen GitHub-Töne gegen die der Website tauschen
    $css = WP_PLUGIN_DIR . '/acore-wp-plugins/web/assets/css/';
    foreach (['acore-dark-mode' => 'dark-mode.css', 'acore-theme' => 'theme.css'] as $handle => $file) {
        if (!wp_style_is($handle, 'registered') || !is_readable($css . $file)) continue;
        $deps = wp_styles()->registered[$handle]->deps;
        wp_deregister_style($handle);
        wp_register_style($handle, false, $deps);
        wp_enqueue_style($handle);
        wp_add_inline_style($handle, strtr((string) file_get_contents($css . $file), SW_ADM_RECOLOR));
    }
    if (is_readable("$dir/js/admin-de.js")) {
        wp_enqueue_script('sw-admin-de', "$uri/js/admin-de.js", [], (string) filemtime("$dir/js/admin-de.js"), true);
    }
}, 100); // nach acore-theme.css

add_filter('admin_body_class', fn($c) => $c . ' sw-admin' . (sw_adm_is_player() ? ' sw-player' : ''));

// Fußzeile und Werkzeugleiste
// acore-cms gibt seinen Fußzeilentext direkt aus (echo im Filter) – der muss raus, sonst stehen beide da
add_action('admin_init', fn() => remove_filter('admin_footer_text', 'ACore\\Components\\UserPanel\\acore_copyright'));
add_filter('admin_footer_text', fn() => '<span class="sw-adm-foot">' . esc_html(get_bloginfo('name')) . ' · <a href="' . esc_url(home_url('/')) . '">Zur Website</a> · <a href="'
    . esc_url(home_url('/spielen/')) . '">So geht\'s los</a></span>', 20);
add_filter('update_footer', fn($t) => sw_adm_is_player() ? '' : $t, 20);
add_action('admin_bar_menu', function ($bar) {
    $bar->remove_node('acore-dark-mode');
    if (!sw_adm_is_player()) return;
    foreach (['wp-logo', 'comments', 'new-content', 'updates', 'search'] as $n) $bar->remove_node($n);
    $bar->add_node(['id' => 'sw-shop', 'title' => 'Shop', 'href' => home_url('/shop/'), 'parent' => 'top-secondary']);
    $bar->add_node(['id' => 'sw-karte', 'title' => 'Weltkarte', 'href' => home_url('/karte/'), 'parent' => 'top-secondary']);
}, 1000);

// Hilfe-Reiter (WordPress-/WooCommerce-Doku) sind für Spieler nur Ballast
add_action('admin_head', function () {
    if (!sw_adm_is_player()) return;
    $s = get_current_screen();
    if ($s) $s->remove_help_tabs();
});
add_filter('screen_options_show_screen', fn($show) => sw_adm_is_player() ? false : $show);

// ---------------------------------------------------------------- Menü
add_action('admin_menu', function () {
    global $submenu, $menu;
    $de = ['Characters' => 'Charaktere', 'Unstuck' => 'Charakter befreien', 'Mail Return' => 'Post zurückholen',
        'Security' => 'Sicherheit', 'Scroll of Resurrection' => 'Schriftrolle der Auferstehung',
        'Item Restoration' => 'Gegenstände wiederherstellen', 'Recruit a Friend' => 'Werbt einen Freund'];
    foreach ($submenu['profile.php'] ?? [] as $i => $item) {
        $t = wp_strip_all_tags($item[0]);
        if (isset($de[$t])) $submenu['profile.php'][$i][0] = $de[$t];
        elseif (preg_match('/^(.+) History$/', $t, $m)) $submenu['profile.php'][$i][0] = $m[1] . '-Verlauf';
        if ($item[2] === 'profile.php') $submenu['profile.php'][$i][0] = 'Konto & Profil';
    }
    if (sw_adm_is_player()) {
        foreach ($menu as $i => $item) {
            if (($item[2] ?? '') === 'index.php') $menu[$i][0] = 'Übersicht';
            if (($item[2] ?? '') === 'profile.php') $menu[$i][0] = 'Mein Konto';
        }
    }
}, 999);
add_filter('admin_title', function ($title) {
    return strtr($title, [' History' => '-Verlauf', 'Dashboard' => 'Übersicht', 'Characters' => 'Charaktere', 'Unstuck' => 'Charakter befreien', 'Mail Return' => 'Post zurückholen', 'Security' => 'Sicherheit']);
});

// Ohne Spiel-Account stürzen "Befreien" und "Post zurückholen" von acore-cms ab → freundlicher Hinweis
foreach (['acore-unstuck-menu', 'acore-mail-return-menu', 'acore-characters-menu'] as $slug) {
    add_action('load-profile_page_' . $slug, function () use ($slug) {
        if (!function_exists('sw_reg_game_account_exists') || sw_reg_game_account_exists(wp_get_current_user()) !== false) return;
        remove_all_actions('profile_page_' . $slug);
        add_action('profile_page_' . $slug, fn() => print('<div class="wrap"><h1>' . esc_html(get_admin_page_title()) . '</h1>'
            . '<div class="notice notice-warning inline"><p>Zu deinem Website-Konto gibt es noch keinen Spiel-Account. '
            . 'Melde dich einmal ab und wieder an – dabei wird er angelegt. Klappt das nicht, läuft der Spielserver vielleicht gerade nicht.</p></div></div>'));
    });
}

// ---------------------------------------------------------------- Profil aufräumen
// Anwendungspasswörter (REST/XML-RPC) braucht kein Spieler
add_filter('wp_is_application_passwords_available_for_user', fn($ok, $user) => user_can($user, 'edit_posts') ? $ok : false, 10, 2);
add_action('admin_head-profile.php', function () {
    if (!sw_adm_is_player() || isset($_GET['page'])) return;
    echo '<style>.user-rich-editing-wrap,.user-syntax-highlighting-wrap,.user-admin-color-wrap,.user-comment-shortcuts-wrap,'
        . '.show-admin-bar,.user-url-wrap,.user-description-wrap,.user-profile-picture,.user-language-wrap,'
        . '#your-profile h2:has(+ .form-table .user-description-wrap),#your-profile h2:first-of-type{display:none}</style>';
});

// ---------------------------------------------------------------- Dashboard
add_action('wp_dashboard_setup', function () {
    remove_meta_box('wpexplorer_dashboard_widget', 'dashboard', 'side'); // englisches "Personal player stats" von acore-cms
    if (sw_adm_is_player()) {
        remove_meta_box('dashboard_activity', 'dashboard', 'normal');
        remove_meta_box('dashboard_site_health', 'dashboard', 'normal');
        remove_meta_box('woocommerce_dashboard_status', 'dashboard', 'normal');
    }
    wp_add_dashboard_widget('sw_dash_konto', 'Dein Konto', 'sw_dash_konto', null, null, 'normal', 'high');
    wp_add_dashboard_widget('sw_dash_chars', 'Deine Charaktere', 'sw_dash_chars', null, null, 'side', 'high');
    wp_add_dashboard_widget('sw_dash_welt', 'In der Welt', 'sw_dash_welt', null, null, 'normal', 'default');
}, 20);

/** Spiel-Account und Charaktere des angemeldeten Website-Kontos. */
function sw_adm_game(): array {
    static $data = null;
    if ($data !== null) return $data;
    $data = ['account' => null, 'chars' => []];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return $data;
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, strtoupper(wp_get_current_user()->user_login));
    $acc = sw_lm_rows($db, "SELECT id, joindate, last_login, totaltime FROM {$n['auth']}.account WHERE username = '$login'")[0] ?? null;
    if ($acc) {
        $data['account'] = $acc;
        $data['chars'] = sw_lm_rows($db, "SELECT c.guid, c.name, c.level, c.race, c.class, c.gender, c.zone, c.online, c.totaltime, c.money
            FROM {$n['char']}.characters c WHERE c.account = " . (int) $acc['id'] . " AND c.deleteDate IS NULL ORDER BY c.level DESC, c.totaltime DESC");
    }
    mysqli_close($db);
    return $data;
}

function sw_dash_konto() {
    $u = wp_get_current_user();
    $g = sw_adm_game();
    // Account-Spielzeit (zählt auch gelöschte und abgegebene Charaktere), sonst Summe der Charaktere
    $play = max((int) ($g['account']['totaltime'] ?? 0), array_sum(array_map(fn($c) => (int) $c['totaltime'], $g['chars'])));
    $gold = intdiv(array_sum(array_map(fn($c) => (int) $c['money'], $g['chars'])), 10000);
    $rows = [
        ['Spiel-Account', $g['account'] ? esc_html(strtoupper($u->user_login)) : '<span class="sw-adm-warn">noch nicht angelegt</span>'],
        ['Dabei seit', esc_html(date_i18n('j. F Y', strtotime($u->user_registered)))],
        ['Spielzeit', $play ? esc_html(function_exists('sw_p_duration') ? sw_p_duration($play) : round($play / 3600) . ' Std.') : '—'],
        ['Gold (alle Charaktere)', $g['chars'] ? number_format_i18n($gold) . ' <span class="sw-adm-gold">G</span>' : '—'],
    ];
    if (function_exists('sw_balance_html')) {
        $rows[] = ['Ruhmespunkte', '<strong>' . sw_balance_html() . '</strong> · <a href="' . esc_url(home_url('/ruhm/')) . '">verdienen</a> · <a href="' . esc_url(home_url('/shop/')) . '">zum Shop</a>'];
    }
    echo '<dl class="sw-adm-facts">';
    foreach ($rows as [$k, $v]) echo '<dt>' . esc_html($k) . '</dt><dd>' . $v . '</dd>';
    echo '</dl><p class="sw-adm-links">'
        . '<a class="button button-primary" href="' . esc_url(home_url('/spielen/')) . '">So geht\'s los</a> '
        . '<a class="button" href="' . esc_url(admin_url('profile.php?page=acore-security')) . '">Passwort &amp; Sicherheit</a> '
        . '<a class="button" href="' . esc_url(home_url('/meine-charaktere/')) . '">Charakterseiten</a></p>';
}

function sw_dash_chars() {
    $g = sw_adm_game();
    if (!$g['chars']) {
        echo '<p class="sw-adm-muted">' . ($g['account'] ? 'Noch kein Charakter – leg im Spiel deinen ersten an.' : 'Sobald dein Spiel-Account angelegt ist, stehen hier deine Charaktere.') . '</p>';
        return;
    }
    $data = function_exists('sw_p_data') ? sw_p_data() : [];
    echo '<ul class="sw-adm-chars">';
    foreach ($g['chars'] as $c) {
        $cls = function_exists('sw_p_class_span') ? sw_p_class_span((int) $c['class'], esc_html($c['name'])) : esc_html($c['name']);
        $where = function_exists('sw_p_area') ? sw_p_area((int) $c['zone']) : '';
        echo '<li><a href="' . esc_url(home_url('/charakter/' . rawurlencode($c['name']) . '/')) . '">' . $cls . '</a>'
            . ' <span class="sw-adm-lvl">Stufe ' . (int) $c['level'] . '</span>'
            . ($c['online'] ? ' <span class="sw-adm-online">online</span>' : '')
            . ($where ? '<br><span class="sw-adm-muted">' . esc_html($where) . '</span>' : '')
            . ' · <a class="sw-adm-muted" href="' . esc_url(add_query_arg('charakter', $c['name'], home_url('/karte/'))) . '">auf der Karte</a></li>';
    }
    echo '</ul><p><a href="' . esc_url(admin_url('profile.php?page=acore-characters-menu')) . '">Reihenfolge im Spiel ändern →</a></p>';
}

function sw_dash_welt() {
    $s = function_exists('sw_ev_state') ? sw_ev_state() : ['sieges' => [], 'fest' => null];
    $out = [];
    foreach ($s['sieges'] as $sg) {
        $out[] = '<p class="sw-adm-alarm"><strong>Alarm:</strong> ' . esc_html($sg['name']) . ' wird belagert – '
            . '<a href="' . esc_url(add_query_arg('stadt', $sg['city'], home_url('/karte/'))) . '">zur Karte</a></p>';
    }
    if ($s['fest']) {
        $out[] = '<p>' . $s['fest']['icon'] . ' <strong>' . esc_html($s['fest']['name']) . '</strong> läuft gerade'
            . ($s['fest']['to'] && function_exists('sw_ev_left') ? ' – noch ' . esc_html(sw_ev_left(max(0, $s['fest']['to'] - time()))) : '') . '.</p>';
    }
    $z = get_posts(['category_name' => 'tageszeitung', 'numberposts' => 1]);
    if ($z) $out[] = '<p>📰 Heute im Azeroth-Kurier: <a href="' . esc_url(get_permalink($z[0])) . '">' . esc_html(get_the_title($z[0])) . '</a></p>';
    echo $out ? implode('', $out) : '<p class="sw-adm-muted">Gerade ist es ruhig in Azeroth.</p>';
    echo '<p class="sw-adm-links"><a href="' . esc_url(home_url('/karte/')) . '">Weltkarte</a> · <a href="' . esc_url(home_url('/kalender/'))
        . '">Kalender</a> · <a href="' . esc_url(home_url('/stadtwache/')) . '">Stadtwache</a> · <a href="' . esc_url(home_url('/chronik/')) . '">Chronik</a></p>';
}
