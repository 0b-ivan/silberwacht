<?php
/*
 * Plugin Name: SW Portal
 * Description: Seiten aus den Spieldaten: Chronik der Bots ([sw_chronik]), Auktionshaus ([sw_auktionshaus], REST
 *              sw/v1/ah), Charakter- und Gildenseiten (/charakter/<Name>/, /gilde/<Name>/, [sw_gilden],
 *              [sw_meine_charaktere]) und Ereignis-Kalender ([sw_kalender]).
 *              Wie auf der Karte: Bots sind öffentlich, echte Spieler nur für Angemeldete.
 *              Nutzt die Datenbank-Helfer aus sw-livemap.php (mu-plugins laden alphabetisch, es ist vorher da).
 */
defined('ABSPATH') || exit;

const SW_P_CLASS = [1 => ['Krieger', '#C79C6E'], 2 => ['Paladin', '#F58CBA'], 3 => ['Jäger', '#ABD473'], 4 => ['Schurke', '#FFF569'],
    5 => ['Priester', '#FFFFFF'], 6 => ['Todesritter', '#C41F3B'], 7 => ['Schamane', '#0070DE'], 8 => ['Magier', '#69CCF0'],
    9 => ['Hexenmeister', '#9482C9'], 11 => ['Druide', '#FF7D0A']];
const SW_P_RACE = [1 => 'Mensch', 2 => 'Orc', 3 => 'Zwerg', 4 => 'Nachtelf', 5 => 'Untoter', 6 => 'Tauren', 7 => 'Gnom', 8 => 'Troll',
    10 => 'Blutelf', 11 => 'Draenei'];
const SW_P_ALLIANCE = [1, 3, 4, 7, 11];
const SW_P_QUALITY = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];
const SW_P_ITEMCLASS = [0 => 'Verbrauchbar', 1 => 'Behälter', 2 => 'Waffen', 3 => 'Edelsteine', 4 => 'Rüstung', 5 => 'Reagenzien',
    6 => 'Projektile', 7 => 'Handwerkswaren', 9 => 'Rezepte', 11 => 'Köcher', 12 => 'Quest', 13 => 'Schlüssel', 15 => 'Verschiedenes', 16 => 'Glyphen'];
const SW_P_HOUSES = [2 => 'Allianz', 6 => 'Horde', 7 => 'Neutral (Beutebucht, Gadgetzan, Ewige Warte)'];
const SW_P_PAGES = ['chronik', 'auktionshaus', 'kalender', 'gilden', 'charakter', 'gilde', 'meine-charaktere'];

// ---------------------------------------------------------------- Grundlagen
add_action('init', function () {
    add_rewrite_rule('^charakter/([^/]+)/?$', 'index.php?pagename=charakter&sw_char=$matches[1]', 'top');
    add_rewrite_rule('^gilde/([^/]+)/?$', 'index.php?pagename=gilde&sw_gilde=$matches[1]', 'top');
});
add_filter('query_vars', fn($v) => array_merge($v, ['sw_char', 'sw_gilde']));

function sw_p_data(): array {
    static $d = null;
    if ($d === null) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/portal.json';
        $d = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    return $d;
}

function sw_p_meta(): array {
    static $m = null;
    if ($m === null) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/meta.json';
        $m = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    return $m;
}

function sw_p_area(int $id): string {
    return (string) (sw_p_meta()['areas'][(string) $id] ?? '');
}

function sw_p_class_span(int $class, string $text): string {
    return '<span style="color:' . esc_attr(SW_P_CLASS[$class][1] ?? '#ccc') . '">' . esc_html($text) . '</span>';
}

function sw_p_char_link(array $c, bool $withMeta = true): string {
    $name = (string) $c['name'];
    $html = '<a class="sw-char" href="' . esc_url(home_url('/charakter/' . rawurlencode($name) . '/')) . '">'
        . sw_p_class_span((int) $c['class'], $name) . '</a>';
    if ($withMeta && isset($c['level'])) {
        $html .= ' <span class="sw-muted">Stufe ' . (int) $c['level'] . ' ' . esc_html(SW_P_RACE[(int) ($c['race'] ?? 0)] ?? '') . ' '
            . esc_html(SW_P_CLASS[(int) $c['class']][0] ?? '') . '</span>';
    }
    return $html;
}

function sw_p_money(int $copper): string {
    if ($copper < 0) return '−' . sw_p_money(-$copper);   // sonst „-8 -9 -26“
    $g = intdiv($copper, 10000);
    $s = intdiv($copper % 10000, 100);
    $k = $copper % 100;
    $out = '';
    if ($g) $out .= '<span class="coin g">' . number_format_i18n($g) . '</span> ';
    if ($g || $s) $out .= '<span class="coin s">' . $s . '</span> ';
    return $out . '<span class="coin k">' . $k . '</span>';
}

function sw_p_duration(int $sec): string {
    $d = intdiv($sec, 86400);
    $h = intdiv($sec % 86400, 3600);
    $m = intdiv($sec % 3600, 60);
    return $d ? "$d T $h Std" : ($h ? "$h Std $m min" : "$m min");
}

function sw_p_bot_sql(): string {
    return "UPPER(a.username) LIKE 'RNDBOT%'";
}

function sw_p_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}

// Die Bots schreiben oft selbst "Kapitel 3: …" in den Titel, passend oder nicht – die Nummer setzen wir
function sw_p_title(string $t): string {
    $c = trim((string) preg_replace('/^\s*Kapitel\s+\d+\s*[:.\-–]\s*/iu', '', $t));
    return $c !== '' ? $c : $t;
}

function sw_p_notice(string $text): string {
    return '<p class="sw-notice">' . $text . '</p>';
}

// Skripte/Stile nur auf den Portalseiten
add_action('wp_enqueue_scripts', function () {
    $post = get_post();
    $angebote = function_exists('sw_bo_angebote_view') && sw_bo_angebote_view();   // Börse › Angebote (früher /auktionshaus/)
    if (!$angebote && (!$post || !in_array($post->post_name, SW_P_PAGES, true))) {
        return;
    }
    wp_enqueue_script('sw-itemtip', home_url('/karte-app/itemtip.js'), [], '20261116-wdb', true);
    wp_enqueue_script('sw-charmodel', home_url('/karte-app/charmodel-options.js'), [], '20261124-formen', true);
    wp_enqueue_script('sw-portal', home_url('/karte-app/portal.js'), ['sw-itemtip', 'sw-charmodel', 'jquery'], '20261116-gilde', true);
    wp_localize_script('sw-portal', 'SW_PORTAL', [
        'ah' => rest_url('sw/v1/ah'),
        'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
        'charBase' => home_url('/charakter/'),
        'boerse' => function_exists('sw_bo_url') ? home_url('/boerse/ware/') : '',
        'wissen' => function_exists('sw_wdb_page_slug') && function_exists('sw_sw_on') && sw_sw_on('wissen') ? home_url('/' . sw_wdb_page_slug() . '/?item=') : '',
    ]);
});

// Titel der Charakter-/Gildenseite = Name
function sw_p_dynamic_title(): ?string {
    $c = get_query_var('sw_char');
    if ($c) return ucfirst(strtolower(sanitize_text_field(rawurldecode($c))));
    $g = get_query_var('sw_gilde');
    if ($g) return '<' . sanitize_text_field(rawurldecode($g)) . '>';
    return null;
}
add_filter('the_title', function ($title, $id = 0) {
    $t = sw_p_dynamic_title();
    $post = get_post($id);
    return ($t && $post && in_array($post->post_name, ['charakter', 'gilde'], true) && in_the_loop()) ? $t : $title;
}, 10, 2);
add_filter('render_block_core/post-title', function ($html) {
    $t = sw_p_dynamic_title();
    $post = get_post();
    if (!$t || !$post || !in_array($post->post_name, ['charakter', 'gilde'], true)) {
        return $html;
    }
    return preg_replace('/>([^<]*)<\/h1>/', '>' . esc_html($t) . '</h1>', $html, 1);
});
add_filter('document_title_parts', function ($parts) {
    $t = sw_p_dynamic_title();
    if ($t) $parts['title'] = $t;
    return $parts;
});

// ---------------------------------------------------------------- Chronik der Bots
add_shortcode('sw_chronik', function () {
    $db = sw_p_db();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $n = sw_lm_db_names();
    $all = is_user_logged_in();
    $vis = $all ? '1=1' : sw_p_bot_sql();
    $out = '';

    if (isset($_GET['kapitel'])) {
        $id = (int) $_GET['kapitel'];
        $r = sw_lm_rows($db, "SELECT ch.*, c.name, c.class, c.race, c.level FROM {$n['char']}.mod_pbc_chronicle ch
            JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE ch.id = $id AND $vis");
        if (!$r) return sw_p_notice('Dieses Kapitel gibt es nicht.');
        $k = $r[0];
        $g = (int) $k['bot_guid'];
        $nav = sw_lm_rows($db, "SELECT id, chapter FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $g ORDER BY chapter");
        $ids = array_column($nav, 'id');
        $pos = array_search((string) $id, array_map('strval', $ids), true);
        $out .= '<p class="sw-muted"><a href="' . esc_url(remove_query_arg('kapitel')) . '">← Alle Geschichten</a> · <a href="'
            . esc_url(add_query_arg('held', $g, remove_query_arg('kapitel'))) . '">Alle Kapitel von ' . esc_html($k['name']) . '</a></p>';
        $out .= '<article class="sw-chapter"><p class="sw-kicker">Kapitel ' . (int) $k['chapter'] . ' · ' . sw_p_char_link($k) . '</p>'
            . '<h2>' . esc_html(sw_p_title($k['title'])) . '</h2>' . wpautop(esc_html($k['chapter_text']))
            . '<p class="sw-muted">' . esc_html(date_i18n('j. F Y, H:i', strtotime($k['created_at']))) . '</p></article>';
        $out .= '<nav class="sw-pager">';
        if ($pos !== false && $pos > 0) $out .= '<a href="' . esc_url(add_query_arg('kapitel', $ids[$pos - 1])) . '">← Voriges Kapitel</a>';
        if ($pos !== false && $pos < count($ids) - 1) $out .= '<a href="' . esc_url(add_query_arg('kapitel', $ids[$pos + 1])) . '">Nächstes Kapitel →</a>';
        return $out . '</nav>';
    }

    if (isset($_GET['held'])) {
        $g = (int) $_GET['held'];
        $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.gender FROM {$n['char']}.characters c
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid = $g AND $vis");
        if (!$c) return sw_p_notice('Diesen Chronisten gibt es nicht.');
        // Wesen erzählt wie auf den Steckbriefen – nie den KI-Persönlichkeits-Prompt 1:1 zeigen
        $p = sw_lm_rows($db, "SELECT p.personality FROM {$n['char']}.mod_ollama_chat_personality p WHERE p.guid = $g");
        $wesen = ($p && function_exists('sw_sb_wesen')) ? sw_sb_wesen($c[0] + ['personality' => $p[0]['personality']]) : '';
        $out .= '<p class="sw-muted"><a href="' . esc_url(remove_query_arg('held')) . '">← Alle Geschichten</a></p>';
        $out .= '<div class="sw-hero-card"><p class="sw-big">' . sw_p_char_link($c[0]) . '</p>'
            . ($wesen !== '' ? '<p class="sw-quote">' . esc_html($wesen) . '</p>' : '') . '</div>';
        $chs = sw_lm_rows($db, "SELECT id, chapter, title, chapter_text, created_at FROM {$n['char']}.mod_pbc_chronicle
            WHERE bot_guid = $g ORDER BY chapter");
        $out .= '<ol class="sw-toc">' . implode('', array_map(fn($k) => '<li><a href="' . esc_url(add_query_arg('kapitel', $k['id'], remove_query_arg('held')))
            . '"><b>' . esc_html(sw_p_title($k['title'])) . '</b></a> <span class="sw-muted">· ' . esc_html(date_i18n('j. F Y', strtotime($k['created_at'])))
            . '</span><br><span class="sw-excerpt">' . esc_html(mb_strimwidth($k['chapter_text'], 0, 220, ' …')) . '</span></li>', $chs)) . '</ol>';
        return $out;
    }

    $per = 12;
    $page = max(1, (int) ($_GET['seite'] ?? 1));
    $off = ($page - 1) * $per;
    $total = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.mod_pbc_chronicle ch JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE $vis")[0]['n'] ?? 0);
    if (!$total) {
        return sw_p_notice('Noch keine Geschichten. Bots mit KI-Begleiter schreiben ein Tagebuch, sobald sie mit einem Spieler unterwegs waren.');
    }
    $out .= '<p class="sw-lead">Die KI-Begleiter führen Tagebuch über ihre Abenteuer. Hier stehen ihre Kapitel – ' . number_format_i18n($total)
        . ' bisher.</p>';
    $tellers = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, COUNT(*) AS n FROM {$n['char']}.mod_pbc_chronicle ch
        JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE $vis GROUP BY c.guid, c.name, c.class ORDER BY n DESC, c.name LIMIT 16");
    $out .= '<div class="sw-chips"><span class="sw-muted">Fleißigste Chronisten:</span> ' . implode('', array_map(fn($t) => '<a class="sw-chip" href="'
        . esc_url(add_query_arg('held', $t['guid'])) . '">' . sw_p_class_span((int) $t['class'], $t['name']) . ' <span>' . (int) $t['n'] . '</span></a>', $tellers)) . '</div>';
    $rows = sw_lm_rows($db, "SELECT ch.id, ch.chapter, ch.title, ch.chapter_text, ch.created_at, c.guid, c.name, c.class, c.race, c.level
        FROM {$n['char']}.mod_pbc_chronicle ch JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE $vis ORDER BY ch.created_at DESC, ch.id DESC LIMIT $per OFFSET $off");
    $out .= '<div class="sw-cards">' . implode('', array_map(fn($k) => '<article class="sw-card-a"><p class="sw-kicker">'
        . sw_p_char_link($k, false) . ' · Kapitel ' . (int) $k['chapter'] . '</p><h3><a href="' . esc_url(add_query_arg('kapitel', $k['id'], remove_query_arg('seite')))
        . '">' . esc_html(sw_p_title($k['title'])) . '</a></h3><p class="sw-excerpt">' . esc_html(mb_strimwidth($k['chapter_text'], 0, 260, ' …'))
        . '</p><p class="sw-muted">' . esc_html(date_i18n('j. F Y', strtotime($k['created_at']))) . '</p></article>', $rows)) . '</div>';
    $pages = (int) ceil($total / $per);
    if ($pages > 1) {
        $out .= '<nav class="sw-pager">';
        if ($page > 1) $out .= '<a href="' . esc_url(add_query_arg('seite', $page - 1)) . '">← Neuere</a>';
        $out .= '<span class="sw-muted">Seite ' . $page . ' von ' . $pages . '</span>';
        if ($page < $pages) $out .= '<a href="' . esc_url(add_query_arg('seite', $page + 1)) . '">Ältere →</a>';
        $out .= '</nav>';
    }
    mysqli_close($db);
    return $out;
});

// ---------------------------------------------------------------- Auktionshaus
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/ah', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_p_ah_rest']);
});

function sw_p_ah_rest(WP_REST_Request $req) {
    $db = sw_p_db();
    if (!$db) return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
    $n = sw_lm_db_names();
    $where = ['1=1'];
    $q = trim((string) $req['q']);
    if ($q !== '') {
        $like = mysqli_real_escape_string($db, '%' . addcslashes($q, '%_') . '%');
        $where[] = "(l.Name LIKE '$like' OR t.name LIKE '$like')";
    }
    if ((int) $req['ware'] > 0) $where[] = 'ii.itemEntry = ' . (int) $req['ware']; // genau eine Ware (Absprung von der Börse)
    if (isset(SW_P_HOUSES[(int) $req['haus']])) $where[] = 'ah.houseid = ' . (int) $req['haus'];
    if ($req['qualitaet'] !== null && $req['qualitaet'] !== '') $where[] = 't.Quality = ' . (int) $req['qualitaet'];
    if ($req['kategorie'] !== null && $req['kategorie'] !== '') $where[] = 't.class = ' . (int) $req['kategorie'];
    if ((int) $req['min']) $where[] = 't.RequiredLevel >= ' . (int) $req['min'];
    if ((int) $req['max']) $where[] = 't.RequiredLevel <= ' . (int) $req['max'];
    $order = [
        'name' => 'name ASC', 'preis' => 'ah.buyoutprice ASC', 'preis_ab' => 'ah.buyoutprice DESC',
        'stufe' => 't.RequiredLevel DESC, t.ItemLevel DESC', 'zeit' => 'ah.time ASC', 'qualitaet' => 't.Quality DESC, t.ItemLevel DESC',
    ][(string) $req['sort']] ?? 'name ASC';
    $per = 50;
    $page = max(1, (int) $req['seite']);
    $w = implode(' AND ', $where);
    $from = "FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'";
    $total = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n $from WHERE $w")[0]['n'] ?? 0);
    $rows = sw_lm_rows($db, "SELECT ah.id, ah.houseid, ah.buyoutprice, ah.startbid, ah.lastbid, ah.time, ii.count, ii.itemEntry,
            COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.ItemLevel, t.RequiredLevel, t.SellPrice,
            t.InventoryType, t.class AS iclass, t.subclass, t.armor, t.dmg_min1, t.dmg_max1, t.delay, t.bonding,
            t.stat_type1, t.stat_value1, t.stat_type2, t.stat_value2, t.stat_type3, t.stat_value3, t.stat_type4, t.stat_value4,
            t.stat_type5, t.stat_value5, t.stat_type6, t.stat_value6, t.stat_type7, t.stat_value7, t.stat_type8, t.stat_value8,
            t.stat_type9, t.stat_value9, t.stat_type10, t.stat_value10
        $from WHERE $w ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per));
    mysqli_close($db);
    $now = time();
    // Seiten in der Wissensdatenbank (nur vorhandene; Link im Tooltip, itemtip.js)
    $wdb = function_exists('sw_wdb_item_urls') ? sw_wdb_item_urls(array_column($rows, 'itemEntry')) : [];
    return new WP_REST_Response(['total' => $total, 'page' => $page, 'pages' => (int) ceil($total / $per),
        'items' => array_map(fn($r) => ['id' => (int) $r['id'], 'house' => (int) $r['houseid'], 'name' => $r['name'],
            'entry' => (int) $r['itemEntry'], 'count' => (int) $r['count'], 'quality' => (int) $r['Quality'], 'ilvl' => (int) $r['ItemLevel'],
            'req' => (int) $r['RequiredLevel'], 'buyout' => (int) $r['buyoutprice'], 'bid' => (int) max($r['lastbid'], $r['startbid']),
            'left' => max(0, (int) $r['time'] - $now), 'sell' => (int) $r['SellPrice'], 't' => sw_lm_item_raw($r),
            'wdb' => isset($wdb[(int) $r['itemEntry']]) ? wp_make_link_relative($wdb[(int) $r['itemEntry']]) : null], $rows)]);
}

add_shortcode('sw_auktionshaus', function () {
    $opt = fn(array $o, string $all) => '<option value="">' . esc_html($all) . '</option>' . implode('', array_map(
        fn($k, $v) => '<option value="' . esc_attr((string) $k) . '">' . esc_html($v) . '</option>', array_keys($o), $o));
    $qual = [0 => 'Schlecht', 1 => 'Gewöhnlich', 2 => 'Selten', 3 => 'Rar', 4 => 'Episch', 5 => 'Legendär'];
    return '<form class="sw-ah-form" data-sw-ah><input type="hidden" name="ware" value="">'
        . '<label class="wide">Suche<input type="search" name="q" placeholder="z. B. Runenstoff, Trank, Schwert …"></label>'
        . '<label>Auktionshaus<select name="haus">' . $opt(SW_P_HOUSES, 'Alle') . '</select></label>'
        . '<label>Kategorie<select name="kategorie">' . $opt(SW_P_ITEMCLASS, 'Alle') . '</select></label>'
        . '<label>Qualität<select name="qualitaet">' . $opt($qual, 'Alle') . '</select></label>'
        . '<label>Stufe<span class="sw-range"><input type="number" name="min" min="0" max="80" placeholder="von"><input type="number" name="max" min="0" max="80" placeholder="bis"></span></label>'
        . '<label>Sortieren<select name="sort"><option value="name">Name</option><option value="preis">Preis aufsteigend</option>'
        . '<option value="preis_ab">Preis absteigend</option><option value="stufe">Stufe</option><option value="qualitaet">Qualität</option>'
        . '<option value="zeit">Restzeit</option></select></label>'
        . '<button type="submit" class="wp-element-button">Suchen</button></form>'
        . '<div class="sw-ah-result" data-sw-ah-result aria-live="polite"><p class="sw-muted">Lade Auktionen …</p></div>';
});

// ---------------------------------------------------------------- Unterwegs (Laufstrecke, SW-30)
/** Rang in „Weitgereist“ und Anteil der Bots gleicher Stufe, die weniger gelaufen sind. */
function sw_p_unterwegs_vergleich($db, array $p): array {
    $st = $p['strecke'] ?? null;
    if (!$st || $st['fuss'] <= 0) return [];
    $n = sw_lm_db_names();
    $f = (float) $st['fuss'];
    $g = (int) $p['guid'];
    $rang = sw_lm_rows($db, "SELECT SUM(fuss_m > $f) + 1 AS rang, COUNT(*) AS alle FROM {$n['char']}.sw_laufstrecke WHERE fuss_m > 0");
    $vgl = sw_lm_rows($db, "SELECT SUM(ls.fuss_m < $f) AS weniger, COUNT(*) AS n FROM {$n['char']}.sw_laufstrecke ls
        JOIN {$n['char']}.characters c ON c.guid = ls.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) LIKE 'RNDBOT%' AND c.level = " . (int) $p['level'] . " AND ls.guid <> $g");
    return ['rang' => (int) ($rang[0]['rang'] ?? 0), 'alle' => (int) ($rang[0]['alle'] ?? 0),
        'weniger' => (int) ($vgl[0]['weniger'] ?? 0), 'stufe_n' => (int) ($vgl[0]['n'] ?? 0)];
}

/** Block „Unterwegs“ auf der Charakterseite: Töpfe, 14-Tage-Balken, Etappe, Gebiet, Vergleich. */
function sw_p_unterwegs_html(array $p, array $uw): string {
    $st = $p['strecke'] ?? null;
    if (!$st || ($st['fuss'] + $st['reiten'] + $st['flug'] + $st['schiff'] + $st['schwimmen'] + $st['fliegen']) <= 0) return '';
    $toepfe = [['🥾 zu Fuß', $st['fuss'], sw_lm_schritte($st['fuss']) . ' Schritte', true], ['🐎 geritten', $st['reiten'], 'auf dem Reittier', true],
        ['🌊 geschwommen', $st['schwimmen'], '', true], ['🪽 selbst geflogen', $st['fliegen'], 'Flugreittier', true],
        ['🦅 Flugmeister', $st['flug'], 'zählt nicht als gelaufen', false], ['⛵ Schiff &amp; Zeppelin', $st['schiff'], 'zählt nicht als gelaufen', false],
        ['👻 als Geist', $st['geist'], 'zurück zur Leiche', true]];
    $max = max(1.0, (float) $st['fuss'], (float) $st['reiten']);
    $rows = '';
    foreach ($toepfe as [$name, $m, $unter, $balken]) {
        if ($m < 1) continue;
        $rows .= '<tr><td class="sw-uw-name">' . $name . '</td><td class="sw-uw-b">' . ($balken ? '<span><i style="width:' . max(1, round(100 * min(1, $m / $max))) . '%"></i></span>' : '')
            . '</td><td class="num"><b>' . esc_html(sw_lm_km($m)) . '</b></td><td class="sw-muted">' . esc_html($unter) . '</td></tr>';
    }
    $tage = $st['tage'];
    $hoch = max(1.0, max(array_map(fn($t) => $t[1], $tage)));
    $heute = wp_date('Y-m-d');
    $balken = '';
    foreach ($tage as [$d, $m]) {
        $balken .= '<span title="' . esc_attr(wp_date('j. M', strtotime($d . ' 12:00')) . ': ' . sw_lm_km($m)) . '" class="' . ($d === $heute ? 'is-heute' : '')
            . '" style="height:' . max(2, round(56 * $m / $hoch)) . 'px"></span>';
    }
    $li = [];
    if ($st['heute'] > 0) $li[] = 'Heute: <b>' . esc_html(sw_lm_km($st['heute'])) . '</b>';
    if ($st['etappe']) $li[] = 'Weiteste Tagesetappe: <b>' . esc_html(sw_lm_km($st['etappe'][1])) . '</b> <span class="sw-muted">am ' . esc_html(wp_date('j. M', strtotime($st['etappe'][0] . ' 12:00'))) . '</span>';
    if ($st['zone']) $li[] = 'Meistbelaufen: <b>' . esc_html(sw_p_area((int) $st['zone'])) . '</b>';
    if (!empty($uw['stufe_n']) && $p['bot']) $li[] = 'Läuft mehr als <b>' . (int) round(100 * $uw['weniger'] / $uw['stufe_n']) . ' %</b> der Bots seiner Stufe';
    if (!empty($uw['rang'])) $li[] = 'Rang <b>' . number_format_i18n($uw['rang']) . '</b> von ' . number_format_i18n($uw['alle'])
        . (function_exists('sw_sw_on') && sw_sw_on('bestenliste') ? ' in der <a href="' . esc_url(home_url('/bestenliste/#weitgereist')) . '">Bestenliste „Weitgereist“</a>' : ' in „Weitgereist“');
    return '<section class="sw-uw" id="unterwegs"><h2>Unterwegs</h2><div class="sw-uw-zwei"><div><div class="sw-table-wrap"><table class="sw-table"><tbody>' . $rows . '</tbody></table></div>'
        . '<p class="sw-muted">Gezählt wird nur echte Bewegung: Teleport, Ruhestein, Portale und Ladebildschirme zählen nicht. Ein Schritt = 0,75 m.'
        . ($st['seit'] ? ' Gezählt seit ' . esc_html(wp_date('j. F Y', (int) $st['seit'])) . '.' : '') . '</p></div>'
        . '<div><p class="sw-muted sw-uw-achse">Zu Fuß je Tag, letzte 14 Tage</p><div class="sw-uw-tage">' . $balken . '</div>'
        . ($li ? '<ul class="sw-uw-liste">' . implode('', array_map(fn($x) => '<li>' . $x . '</li>', $li)) . '</ul>' : '') . '</div></div></section>';
}

// ---------------------------------------------------------------- Charakterseite
function sw_p_char_guid($db, string $name): ?array {
    $n = sw_lm_db_names();
    $e = mysqli_real_escape_string($db, $name);
    $r = sw_lm_rows($db, "SELECT c.guid, " . sw_p_bot_sql() . " AS is_bot FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.name = '$e' AND c.deleteInfos_Account IS NULL LIMIT 1");
    return $r ? ['guid' => (int) $r[0]['guid'], 'bot' => (bool) $r[0]['is_bot']] : null;
}

add_shortcode('sw_charakter', function () {
    $name = ucfirst(strtolower(sanitize_text_field(rawurldecode((string) get_query_var('sw_char')))));
    if ($name === '') {
        return sw_p_notice('Kein Charakter gewählt. Suche einen über die <a href="' . esc_url(home_url('/karte/')) . '">Weltkarte</a> oder die <a href="'
            . esc_url(home_url('/gilden/')) . '">Gilden</a>.');
    }
    $db = sw_p_db();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $id = sw_p_char_guid($db, $name);
    if (!$id || (!$id['bot'] && !is_user_logged_in())) {
        mysqli_close($db);
        return sw_p_notice('Diesen Charakter gibt es nicht' . (is_user_logged_in() ? '.' : ', oder er gehört einem Spieler – deren Seiten siehst du nach dem <a href="'
            . esc_url(wp_login_url(home_url('/charakter/' . rawurlencode($name) . '/'))) . '">Anmelden</a>.'));
    }
    $p = sw_livemap_character($db, $id['guid']);
    $n = sw_lm_db_names();
    $g = $id['guid'];
    $ach = sw_lm_rows($db, "SELECT achievement, date FROM {$n['char']}.character_achievement WHERE guid = $g ORDER BY date DESC");
    $chron = sw_lm_rows($db, "SELECT id, chapter, title FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $g ORDER BY chapter DESC LIMIT 5");
    $gid = sw_lm_rows($db, "SELECT g.name FROM {$n['char']}.guild_member m JOIN {$n['char']}.guild g ON g.guildid = m.guildid WHERE m.guid = $g");
    $tal = sw_lm_rows($db, "SELECT spell, specMask FROM {$n['char']}.character_talent WHERE guid = $g");
    $gly = sw_lm_rows($db, "SELECT * FROM {$n['char']}.character_glyphs WHERE guid = $g ORDER BY talentGroup");
    $spec = sw_lm_rows($db, "SELECT activeTalentGroup, talentGroupsCount FROM {$n['char']}.characters WHERE guid = $g");
    $model = sw_p_model_data($db, $g, (int) $p['class']);
    $uw = sw_p_unterwegs_vergleich($db, $p);
    mysqli_close($db);
    $data = sw_p_data();
    $points = 0;
    foreach ($ach as $a) $points += (int) ($data['achievements'][(string) $a['achievement']][1] ?? 0);

    $cls = SW_P_CLASS[$p['class']] ?? ['?', '#ccc'];
    $out = '<div class="sw-hero-card"><p>Stufe ' . $p['level'] . ' '
        . esc_html(SW_P_RACE[$p['race']] ?? '') . ' ' . esc_html($cls[0]) . ' · ' . (in_array($p['race'], SW_P_ALLIANCE, true) ? 'Allianz' : 'Horde')
        . ' · ' . ($p['bot'] ? 'Bot' : 'Spieler') . '</p>';
    if ($p['guild']) {
        $out .= '<p><a href="' . esc_url(home_url('/gilde/' . rawurlencode($gid[0]['name'] ?? $p['guild']['name']) . '/')) . '">&lt;' . esc_html($p['guild']['name'])
            . '&gt;</a>' . ($p['guild']['rank'] ? ' · ' . esc_html($p['guild']['rank']) : '') . '</p>';
    }
    $out .= '<p>' . ($p['online'] ? '<span class="sw-online">● online</span> · ' . esc_html(sw_p_area($p['zone']))
        . ' · <a href="' . esc_url(add_query_arg('charakter', $p['name'], home_url('/karte/'))) . '">auf der Karte zeigen</a>'
        : '<span class="sw-muted">offline' . ($p['lastLogout'] ? ' · zuletzt ' . esc_html(date_i18n('j. F Y', $p['lastLogout'])) : '') . '</span>') . '</p></div>';

    $out .= '<div class="sw-kpis">'
        . '<div><b>' . sw_p_duration($p['playtime']) . '</b>Spielzeit</div>'
        . (!empty($p['strecke']) ? '<div><b>' . esc_html(sw_lm_km((float) $p['strecke']['fuss'])) . '</b>gelaufen</div>' : '')
        . '<div><b>' . ($p['avgIlvl'] ?: '–') . '</b>Ø Gegenstandsstufe</div>'
        . '<div><b>' . number_format_i18n(count($ach)) . '</b>Erfolge (' . number_format_i18n($points) . ' Punkte)</div>'
        . '<div><b>' . number_format_i18n($p['questsDone']) . '</b>Quests erledigt</div>'
        . '<div><b>' . number_format_i18n($p['kills']) . '</b>Ehrenhafte Siege</div>'
        . '<div><b>' . number_format_i18n($p['honor']) . '</b>Ehre</div></div>';
    $out .= sw_p_unterwegs_html($p, $uw);
    // Platz für Funktionen (z. B. Beziehungsgraph der Steckbriefe, features/steckbriefe.php)
    $out .= (string) apply_filters('sw_charakter_nach_werten', '', $p);

    if ($model) {
        $out .= '<section class="sw-model" data-sw-model="' . esc_attr(wp_json_encode($model)) . '"><div class="sw-model-box">'
            . '<button type="button" class="wp-element-button" data-sw-model-load>3D-Ansicht laden</button>'
            . '<p class="sw-muted">Lädt den Modellbetrachter und die Modelle von Wowhead (über unseren Server). Danach ziehen zum Drehen, '
            . 'Mausrad zum Zoomen.</p><label class="sw-muted"><input type="checkbox" data-sw-model-remember> künftig automatisch laden</label></div></section>';
    }
    // Wesen erzählt (Steckbriefe) statt der Sprechanweisung des Chat-Moduls; ohne Steckbriefe bleibt der Abschnitt weg
    if ($p['personality']) {
        $wesen = (string) apply_filters('sw_charakter_wesen', '', $p);
        if ($wesen !== '') $out .= '<h2>Wesen</h2><p>' . esc_html($wesen) . '</p>';
    }
    if ($p['nemeses']) {
        $out .= '<h2>Gejagt von</h2><ul>' . implode('', array_map(fn($x) => '<li>☠ ' . esc_html($x['name']) . ' (Rang ' . (int) $x['rank'] . ')'
            . ($x['zone'] ? ', ' . esc_html(sw_p_area($x['zone'])) : '') . '</li>', $p['nemeses'])) . '</ul>'
            . (function_exists('sw_sw_on') && sw_sw_on('kopfgeld') ? '<p><a href="' . esc_url(home_url('/kopfgeld/')) . '">Zum Kopfgeldbrett – wer sie erlegt, bekommt Ruhm →</a></p>' : '');
    }

    $out .= '<div class="sw-cols"><div>';
    if ($p['equipment']) {
        $out .= '<h2>Ausrüstung</h2><p class="sw-muted">Antippen zeigt die Werte.</p><ul class="sw-eq" data-sw-items=\''
            . esc_attr(wp_json_encode($p['equipment'])) . '\'>' . implode('', array_map(fn($it, $i) => '<li data-sw-item="' . $i . '"><span class="slot">'
            . esc_html($it['slot']) . '</span><span style="color:' . esc_attr(SW_P_QUALITY[$it['quality']] ?? '#fff') . '">' . esc_html($it['name'])
            . '</span><span class="il">' . (int) $it['ilvl'] . '</span></li>', $p['equipment'], array_keys($p['equipment']))) . '</ul>';
    }
    $out .= '</div><div>';
    if ($p['professions']) {
        $out .= '<h2>Berufe</h2>' . implode('', array_map(fn($x) => '<div class="sw-bar"><span>' . esc_html($x['name']) . '</span><span class="b"><i style="width:'
            . min(100, round($x['value'] / 450 * 100)) . '%"></i></span><span class="v">' . (int) $x['value'] . '</span></div>', $p['professions']));
    }
    if ($ach) {
        $out .= '<h2>Letzte Erfolge</h2><ul class="sw-ach">' . implode('', array_map(function ($a) use ($data) {
            $d = $data['achievements'][(string) $a['achievement']] ?? null;
            return '<li><b>' . esc_html($d[0] ?? ('Erfolg ' . $a['achievement'])) . '</b>' . ($d && $d[1] ? ' <span class="sw-pts">' . (int) $d[1] . '</span>' : '')
                . '<br><span class="sw-muted">' . esc_html($d[2] ?? '') . ' · ' . esc_html(date_i18n('j. M Y', (int) $a['date'])) . '</span></li>';
        }, array_slice($ach, 0, 12))) . '</ul>';
    }
    $out .= '</div></div>';
    $out .= sw_p_talents_html((int) $p['class'], $tal, $gly, (int) ($spec[0]['activeTalentGroup'] ?? 0), (int) ($spec[0]['talentGroupsCount'] ?? 1));
    if ($chron) {
        $out .= '<h2>Aus dem Tagebuch</h2><ul>' . implode('', array_map(fn($k) => '<li><a href="' . esc_url(add_query_arg('kapitel', $k['id'], home_url('/chronik/')))
            . '">Kapitel ' . (int) $k['chapter'] . ': ' . esc_html(sw_p_title($k['title'])) . '</a></li>', $chron)) . '</ul><p><a href="'
            . esc_url(add_query_arg('held', $g, home_url('/chronik/'))) . '">Ganze Chronik lesen →</a></p>';
    }
    return $out;
});

// ---------------------------------------------------------------- 3D-Modell (ZAM-Modellbetrachter)
/**
 * Aussehen und sichtbare Ausrüstung für den Modellbetrachter. Transmogrifikation (mod-transmog) wie im Spiel.
 * Darstellungs-IDs der heutigen Spielversion aus appearance.json (werkzeuge/model_data.py).
 */
/** Gegenstand → Darstellungs-ID, die es in den lokal abgelegten Wrath-Modellen gibt (werkzeuge/zam_lokal.py, Caddy /zam3d/). */
function sw_p_wrath_map(): ?array {
    static $map = false;
    if ($map === false) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/appearance-wrath.json';
        $map = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : null;
    }
    return $map;
}

/** Gegenstand → 3.3.5-Geoset-Form [g1, g2, g3], wo die Betrachter-Darstellung anders geformt ist (werkzeuge/zam_formen.py:
 *  z. B. Umhang nur über die Schultern statt bis zu den Kniekehlen). */
function sw_p_formen_335(): array {
    static $f = null;
    if ($f === null) {
        $p = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/formen-335.json';
        $f = is_readable($p) ? (json_decode((string) file_get_contents($p), true) ?: []) : [];
    }
    return $f;
}

function sw_p_wrath_display(int $entry): int {
    return (int) (sw_p_wrath_map()[(string) $entry] ?? 0);
}

function sw_p_model_data($db, int $guid, int $class): ?array {
    $map = sw_p_wrath_map();
    if ($map === null) return null;
    $n = sw_lm_db_names();
    $c = sw_lm_rows($db, "SELECT race, gender, skin, face, hairStyle, hairColor, facialStyle FROM {$n['char']}.characters WHERE guid = $guid");
    if (!$c) return null;
    $eq = sw_lm_rows($db, "SELECT ci.slot, ii.itemEntry, t.InventoryType, tm.FakeEntry, ft.InventoryType AS fakeInv
        FROM {$n['char']}.character_inventory ci JOIN {$n['char']}.item_instance ii ON ii.guid = ci.item
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['char']}.custom_transmogrification tm ON tm.GUID = ci.item
        LEFT JOIN {$n['world']}.item_template ft ON ft.entry = tm.FakeEntry
        WHERE ci.guid = $guid AND ci.bag = 0 AND ci.slot IN (0, 2, 3, 4, 5, 6, 7, 8, 9, 14, 15, 16, 17, 18)");
    $items = [];
    $formen = [];
    foreach ($eq as $e) {
        if ((int) $e['slot'] === 17 && $class !== 3) continue;     // Fernkampfwaffe nur beim Jäger sichtbar (wie im Armory)
        $entry = (int) $e['itemEntry'];
        $inv = (int) $e['InventoryType'];
        if ($e['FakeEntry'] !== null && (int) $e['FakeEntry'] > 1) { $entry = (int) $e['FakeEntry']; $inv = (int) $e['fakeInv']; }
        elseif ($e['FakeEntry'] !== null && (int) $e['FakeEntry'] === 1) continue; // per Transmog ausgeblendet
        if ($entry === 5976) continue;                             // Gildenwappenrock: im Betrachter leer
        $disp = $map[(string) $entry] ?? null;
        if (!$disp) continue;
        $items[] = [$inv, (int) $disp];
        $f = sw_p_formen_335()[(string) $entry] ?? null;
        if ($f) $formen[(string) (int) $disp] = array_map('intval', (array) $f);
    }
    $c = array_map('intval', $c[0]);
    $c['items'] = $items;
    if ($formen) $c['formen'] = $formen; // Darstellung → 3.3.5-Geoset-Form (charmodel-options.js setzt sie ein)
    return $c;
}

// ---------------------------------------------------------------- Talente und Glyphen
function sw_p_talent_data(): array {
    static $t = null;
    if ($t === null) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/talents.json';
        $t = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    return $t;
}

function sw_p_icon(string $name, string $alt = ''): string {
    return $name === '' ? '<span class="sw-ic-none"></span>'
        : '<img src="' . esc_url(home_url('/kacheln/icons/' . strtolower($name) . '.webp')) . '" alt="' . esc_attr($alt) . '" loading="lazy" width="36" height="36">';
}

/** Tooltip-Text eines Talents/Zaubers (Name, Rang, Beschreibung) für data-tip */
function sw_p_spell_tip(array $spell, string $rankLine): string {
    return trim(($spell[0] ?? '') . "\n" . $rankLine . "\n\n" . ($spell[2] ?? ''));
}

function sw_p_talents_html(int $class, array $rows, array $glyphRows, int $active, int $groups): string {
    $T = sw_p_talent_data();
    $trees = $T['classes'][(string) $class] ?? null;
    if (!$trees || (!$rows && !$glyphRows)) {
        return '';
    }
    // Zauber-ID → [Baum, Talent, Rang]
    $bySpell = [];
    foreach ($trees as $ti => $tree) {
        foreach ($tree['talents'] as $ki => $tal) {
            foreach ($tal['ranks'] as $ri => $sid) {
                $bySpell[$sid] = [$ti, $ki, $ri + 1];
            }
        }
    }
    $groups = max(1, min(2, $groups));
    $tabs = '';
    $panels = '';
    for ($spec = 0; $spec < $groups; $spec++) {
        $rank = [];   // "Baum:Talent" → Rang
        $pts = array_fill(0, count($trees), 0);
        foreach ($rows as $r) {
            if (!((int) $r['specMask'] & (1 << $spec)) || !isset($bySpell[(int) $r['spell']])) continue;
            [$ti, $ki, $rk] = $bySpell[(int) $r['spell']];
            $rank["$ti:$ki"] = max($rank["$ti:$ki"] ?? 0, $rk);
        }
        foreach ($rank as $k => $v) $pts[(int) explode(':', $k)[0]] += $v;
        $main = array_search(max($pts), $pts, true);
        $label = (max($pts) ? esc_html($trees[$main]['name']) . ' · ' : '') . implode(' / ', $pts);
        $sel = $spec === min($active, $groups - 1);
        if ($groups > 1) {
            $tabs .= '<button type="button" role="tab" aria-selected="' . ($sel ? 'true' : 'false') . '" data-sw-spec="' . $spec . '">'
                . ($spec === $active ? 'Aktiv' : 'Zweite Spezialisierung') . ': ' . $label . '</button>';
        }
        $html = '<div class="sw-spec" data-sw-spec-panel="' . $spec . '"' . ($sel ? '' : ' hidden') . '>';
        if ($groups === 1) $html .= '<p class="sw-muted">' . $label . '</p>';
        $html .= '<div class="sw-trees">';
        foreach ($trees as $ti => $tree) {
            $html .= '<section class="sw-tree"><h3>' . sw_p_icon($tree['icon'], '') . ' ' . esc_html($tree['name']) . ' <span>' . $pts[$ti] . '</span></h3><div class="sw-tgrid">';
            foreach ($tree['talents'] as $ki => $tal) {
                $cur = $rank["$ti:$ki"] ?? 0;
                $max = count($tal['ranks']);
                $sid = $tal['ranks'][max(0, $cur - 1)];
                $sp = $T['spells'][(string) $sid] ?? ['', '', '', ''];
                $tip = sw_p_spell_tip($sp, 'Rang ' . $cur . '/' . $max);
                if ($cur > 0 && $cur < $max) {
                    $nx = $T['spells'][(string) $tal['ranks'][$cur]] ?? null;
                    if ($nx) $tip .= "\n\nNächster Rang:\n" . $nx[2];
                }
                $html .= '<button type="button" class="sw-talent' . ($cur ? ($cur === $max ? ' max' : ' some') : '') . '" style="grid-row:' . ($tal['row'] + 1)
                    . ';grid-column:' . ($tal['col'] + 1) . '" data-tip="' . esc_attr($tip) . '" aria-label="' . esc_attr($sp[0] . ', Rang ' . $cur . ' von ' . $max) . '">'
                    . sw_p_icon($sp[3], '') . '<span class="rk">' . $cur . '/' . $max . '</span></button>';
            }
            $html .= '</div></section>';
        }
        $html .= '</div>';
        // Glyphen dieser Spezialisierung
        $gl = array_values(array_filter($glyphRows, fn($r) => (int) $r['talentGroup'] === $spec))[0] ?? null;
        if ($gl) {
            $major = $minor = '';
            for ($i = 1; $i <= 6; $i++) {
                $gid = (int) ($gl["glyph$i"] ?? 0);
                $g = $T['glyphs'][(string) $gid] ?? null;
                if (!$gid || !$g) continue;
                $sp = $T['spells'][(string) $g[0]] ?? ['Glyphe ' . $gid, '', '', ''];
                $item = '<li data-tip="' . esc_attr(sw_p_spell_tip($sp, $g[1] ? 'Geringe Glyphe' : 'Erhebliche Glyphe')) . '" tabindex="0">'
                    . sw_p_icon($sp[3], '') . '<span>' . esc_html(preg_replace("/^Glyphe '(.*)'$/u", '$1', $sp[0])) . '</span></li>';
                if ($g[1]) $minor .= $item; else $major .= $item;
            }
            if ($major || $minor) {
                $html .= '<div class="sw-glyphs">' . ($major ? '<div><h3>Erhebliche Glyphen</h3><ul>' . $major . '</ul></div>' : '')
                    . ($minor ? '<div><h3>Geringe Glyphen</h3><ul>' . $minor . '</ul></div>' : '') . '</div>';
            }
        }
        $panels .= $html . '</div>';
    }
    return '<h2>Talente</h2>' . ($tabs ? '<div class="sw-spec-tabs" role="tablist">' . $tabs . '</div>' : '') . $panels
        . '<p class="sw-muted">Talent antippen zeigt die Beschreibung.</p>';
}

// ---------------------------------------------------------------- Gilden
add_shortcode('sw_gilden', function () {
    $db = sw_p_db();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT g.name, g.createdate, COUNT(m.guid) AS members, SUM(c.online) AS online, AVG(c.level) AS lvl,
            MAX(c.level) AS maxlvl, l.name AS leader, l.class AS lclass
        FROM {$n['char']}.guild g JOIN {$n['char']}.guild_member m ON m.guildid = g.guildid JOIN {$n['char']}.characters c ON c.guid = m.guid
        LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid GROUP BY g.guildid, g.name, g.createdate, l.name, l.class ORDER BY members DESC, g.name");
    mysqli_close($db);
    if (!$rows) return sw_p_notice('Noch keine Gilden.');
    return '<div class="sw-table-wrap"><table class="sw-table sw-gilden-tab"><thead><tr><th>Gilde</th><th>Mitglieder</th><th>online</th><th>Ø Stufe</th><th>Anführer</th></tr></thead><tbody>'
        . implode('', array_map(fn($r) => '<tr><td><a href="' . esc_url(home_url('/gilde/' . rawurlencode($r['name']) . '/')) . '">&lt;' . esc_html($r['name'])
            . '&gt;</a></td><td>' . (int) $r['members'] . '</td><td>' . (int) $r['online'] . '</td><td>' . (int) round((float) $r['lvl']) . '</td><td>'
            . ($r['leader'] ? sw_p_class_span((int) $r['lclass'], $r['leader']) : '–') . '</td></tr>', $rows)) . '</tbody></table></div>';
});

add_shortcode('sw_gilde', function () {
    $name = sanitize_text_field(rawurldecode((string) get_query_var('sw_gilde')));
    if ($name === '') return do_shortcode('[sw_gilden]');
    $db = sw_p_db();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $n = sw_lm_db_names();
    $e = mysqli_real_escape_string($db, $name);
    $g = sw_lm_rows($db, "SELECT g.guildid, g.name, g.createdate, g.motd, g.info, l.name AS leader, l.class AS lclass, l.level AS llevel, l.race AS lrace
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid WHERE g.name = '$e'");
    if (!$g) { mysqli_close($db); return sw_p_notice('Diese Gilde gibt es nicht. <a href="' . esc_url(home_url('/gilden/')) . '">Alle Gilden</a>'); }
    $g = $g[0];
    $all = is_user_logged_in();
    $mem = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.zone, c.logout_time, r.rname, m.`rank`, " . sw_p_bot_sql() . " AS is_bot
        FROM {$n['char']}.guild_member m JOIN {$n['char']}.characters c ON c.guid = m.guid JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_rank r ON r.guildid = m.guildid AND r.rid = m.`rank`
        WHERE m.guildid = " . (int) $g['guildid'] . " ORDER BY m.`rank`, c.level DESC, c.name");
    mysqli_close($db);
    $hidden = 0;
    $rows = '';
    foreach ($mem as $m) {
        if (!$m['is_bot'] && !$all) { $hidden++; continue; }
        $rows .= '<tr><td>' . sw_p_char_link($m, false) . '</td><td>' . (int) $m['level'] . '</td><td>' . esc_html(SW_P_CLASS[(int) $m['class']][0] ?? '')
            . '</td><td>' . esc_html((string) $m['rname']) . '</td><td>' . ($m['online'] ? '<span class="sw-online">● ' . esc_html(sw_p_area((int) $m['zone'])) . '</span>'
            : '<span class="sw-muted">' . ($m['logout_time'] ? esc_html(date_i18n('j. M', (int) $m['logout_time'])) : '–') . '</span>') . '</td></tr>';
    }
    $online = count(array_filter($mem, fn($m) => (int) $m['online']));
    $out = '<div class="sw-hero-card"><p>' . count($mem) . ' Mitglieder · ' . $online . ' online · gegründet ' . esc_html(date_i18n('j. F Y', (int) $g['createdate']))
        . '</p>' . ($g['leader'] ? '<p>Anführer: ' . sw_p_char_link(['name' => $g['leader'], 'class' => $g['lclass'], 'level' => $g['llevel'], 'race' => $g['lrace']]) . '</p>' : '')
        . (!in_array(trim((string) $g['motd']), ['', 'No message set.'], true) ? '<p class="sw-quote">' . esc_html($g['motd']) . '</p>' : '') . '</div>';
    $out .= '<table class="sw-table"><thead><tr><th>Name</th><th>Stufe</th><th>Klasse</th><th>Rang</th><th>Status</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    if ($hidden) $out .= '<p class="sw-muted">Dazu ' . $hidden . ' Spieler – sichtbar nach dem <a href="' . esc_url(wp_login_url(home_url('/gilde/' . rawurlencode($name) . '/'))) . '">Anmelden</a>.</p>';
    return $out . '<p><a href="' . esc_url(home_url('/gilden/')) . '">← Alle Gilden</a></p>';
});

// ---------------------------------------------------------------- Meine Charaktere
add_shortcode('sw_meine_charaktere', function () {
    if (!is_user_logged_in()) {
        return sw_p_notice('Bitte <a href="' . esc_url(wp_login_url(home_url('/meine-charaktere/'))) . '">melde dich an</a> – mit deinem Spiel-Account.');
    }
    $db = sw_p_db();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, wp_get_current_user()->user_login);
    $rows = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.zone, c.totaltime, g.name AS guild
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE UPPER(a.username) = UPPER('$u') AND c.deleteInfos_Account IS NULL ORDER BY c.level DESC, c.name");
    mysqli_close($db);
    if (!$rows) return sw_p_notice('Auf deinem Spiel-Account gibt es noch keine Charaktere. Leg im Spiel einen an!');
    return '<div class="sw-cards">' . implode('', array_map(fn($c) => '<article class="sw-card-a"><h3>' . sw_p_char_link($c, false) . '</h3><p>Stufe '
        . (int) $c['level'] . ' ' . esc_html(SW_P_RACE[(int) $c['race']] ?? '') . ' ' . esc_html(SW_P_CLASS[(int) $c['class']][0] ?? '') . '</p><p class="sw-muted">'
        . ($c['guild'] ? '&lt;' . esc_html($c['guild']) . '&gt; · ' : '') . 'Spielzeit ' . sw_p_duration((int) $c['totaltime']) . '</p><p>'
        . ($c['online'] ? '<span class="sw-online">● online · ' . esc_html(sw_p_area((int) $c['zone'])) . '</span>' : '<span class="sw-muted">offline</span>')
        . '</p></article>', $rows)) . '</div>';
});

// ---------------------------------------------------------------- Ereignis-Kalender
/**
 * Gehört ein Feiertag (holiday-ID aus game_event) schon zur laufenden Erweiterung? Die Spielwelt kennt alle Termine von 3.3.5 –
 * in Classic sollen „Zu den Waffen: Auge des Sturms“ oder das Kalu'ak-Angeln (Nordend) aber nicht im Kalender stehen.
 * Zeitalter aus sw_gs_stand() (0 Classic, 1 TBC, 2 WotLK).
 */
const SW_KAL_AB_ZEITALTER = [
    353 => 1, 376 => 1,             // Zu den Waffen: Auge des Sturms · Dunkelmond-Jahrmarkt in den Wäldern von Terokkar
    400 => 2, 420 => 2, 424 => 2,   // Strand der Uralten · Insel der Eroberung · Angelwettstreit der Kalu'ak
];
function sw_kal_phase_ok(int $holiday): bool {
    if (!isset(SW_KAL_AB_ZEITALTER[$holiday])) return true;
    $z = function_exists('sw_gs_stand') ? (int) (sw_gs_stand()['z'] ?? 0) : 0;
    return $z >= SW_KAL_AB_ZEITALTER[$holiday];
}

/**
 * Termine des Ereignis-Kalenders: ['fehler' => ''|'db'|'leer', 'running' => [...], 'next' => [...]], je Termin name, desc, from, to (link).
 * Auch für das Verlinken in der Taverne (SW-128). Anker auf der Kalenderseite: sw_kal_anker(name).
 */
function sw_kal_termine(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $db = sw_p_db();
    if (!$db) return $cache = ['fehler' => 'db', 'running' => [], 'next' => []];
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT id, holiday, description, start, end_time, occurence, length, active
        FROM {$n['char']}.sw_livemap_gameevents WHERE holiday <> 0 AND upd >= UNIX_TIMESTAMP() - 600");
    mysqli_close($db);
    if (!$rows) return $cache = ['fehler' => 'leer', 'running' => [], 'next' => []];
    $hol = sw_p_data()['holidays'] ?? [];
    $now = time();
    $running = [];
    $next = [];
    $seen = [];
    foreach ($rows as $r) {
        $occ = (int) $r['occurence'] * 60;
        $len = (int) $r['length'] * 60;
        $start = (int) $r['start'];
        $end = (int) $r['end_time'];
        if ($occ <= 0 || $len <= 0 || $start <= 0) continue;
        if (!isset($hol[(string) $r['holiday']])) continue; // ohne deutschen Namen im Client (z. B. Kalu'ak-Angelwettbewerb)
        if (!sw_kal_phase_ok((int) $r['holiday'])) continue;   // Termine späterer Erweiterungen (Auge des Sturms in Classic)
        if (stripos((string) $r['description'], 'Building') !== false) continue;   // Aufbau des Dunkelmond-Jahrmarkts (gleiche Feiertags-ID) nicht doppelt
        $name = $hol[(string) $r['holiday']][0];
        // Fehler aus dem deutschen Holidays.dbc (Kriegshymnenschlucht)
        $desc = str_replace('um das die Schlucht', 'um die Schlucht', (string) ($hol[(string) $r['holiday']][1] ?? ''));
        // aktuelle bzw. letzte Runde
        $k = $now >= $start ? intdiv($now - $start, $occ) : -1;
        $cur = $k >= 0 ? $start + $k * $occ : null;
        if ($r['active'] && $cur !== null) {
            $running[] = ['name' => $name, 'desc' => $desc, 'from' => $cur, 'to' => $cur + $len];
        }
        $nx = $k >= 0 ? $start + ($k + 1) * $occ : $start;
        if ($end && $nx > $end) continue;
        $key = $name . '|' . $nx;
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $next[] = ['name' => $name, 'desc' => $desc, 'from' => $nx, 'to' => $nx + $len];
    }
    // weitere Termine (z. B. das Arenaturnier aus features/arena.php)
    [$running, $next] = apply_filters('sw_kalender_termine', [$running, $next]);
    usort($running, fn($a, $b) => $a['to'] <=> $b['to']);
    usort($next, fn($a, $b) => $a['from'] <=> $b['from']);
    return $cache = ['fehler' => '', 'running' => $running, 'next' => $next];
}

/** Anker eines Termins auf /kalender/ (gleicher Name = gleicher Anker, der erste Termin trägt ihn). */
function sw_kal_anker(string $name): string {
    return 'termin-' . sanitize_title($name);
}

add_shortcode('sw_kalender', function () {
    $t = sw_kal_termine();
    if ($t['fehler'] === 'db') return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    if ($t['fehler'] === 'leer') return sw_p_notice('Die Termine kommen direkt vom Spielserver. Gerade liegen keine Daten vor – läuft der Server?');
    ['running' => $running, 'next' => $next] = $t;
    $anker = [];
    $id = function (array $e) use (&$anker): string {   // SW-128: Sprungziel für Links aus der Taverne
        $a = sw_kal_anker((string) $e['name']);
        if (isset($anker[$a])) return '';
        $anker[$a] = true;
        return ' id="' . esc_attr($a) . '"';
    };
    $fmt = fn($t) => wp_date('D, j. F Y, H:i', $t);
    $card = fn($e, $live) => '<article class="sw-card-a' . ($live ? ' sw-live' : '') . '"' . $id($e) . '><p class="sw-kicker">'
        . ($live ? '● läuft noch bis ' . esc_html($fmt($e['to'])) : esc_html($fmt($e['from'])) . ' – ' . esc_html(wp_date('j. F, H:i', $e['to'])))
        . '</p><h3>' . (!empty($e['link']) ? '<a href="' . esc_url($e['link']) . '">' . esc_html($e['name']) . '</a>' : esc_html($e['name'])) . '</h3>' . ($e['desc'] ? '<p class="sw-excerpt">' . esc_html(mb_strimwidth(preg_replace('/\s+/', ' ', $e['desc']), 0, 240, ' …')) . '</p>' : '')
        . (!$live ? '<p class="sw-muted">in ' . esc_html(sw_p_duration(max(0, $e['from'] - time()))) . '</p>' : '') . '</article>';
    $out = '<h2>Läuft gerade</h2>' . ($running ? '<div class="sw-cards">' . implode('', array_map(fn($e) => $card($e, true), $running)) . '</div>'
        : '<p class="sw-muted">Gerade läuft kein Fest.</p>');
    $out .= '<h2>Demnächst</h2><div class="sw-cards">' . implode('', array_map(fn($e) => $card($e, false), array_slice($next, 0, 9))) . '</div>';
    return $out . '<p class="sw-muted">Deutsche Zeit. Die Termine berechnet der Spielserver selbst; Feste an wechselnden Daten (etwa Ostern) können sich um einige Tage verschieben.</p>';
});
