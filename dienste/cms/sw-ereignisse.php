<?php
/*
 * Plugin Name: SW Belagerungsalarm & Festtage
 * Description: Was gerade in der Welt los ist, auf jeder Seite:
 *              - Alarmleiste, solange mod-city-siege eine Hauptstadt belagert (live, Abfrage alle 15 s)
 *              - Festtags-Theme (Farben, Schmuck, fallender Schnee/Laub/Herzen …), automatisch aus den laufenden
 *                Spielereignissen des Servers (mod-sw-livemap → sw_livemap_gameevents)
 *              - Seite /stadtwache/ ([sw_stadtwache]): laufende und vergangene Belagerungen mit Ausgang
 * Vorschau: ?fest=winterhauch (oder aus), ?alarm=0 (Stadt-ID, nur Anzeige). Dauerhaft erzwingen:
 *   wp option update sw_fest winterhauch   |   wp option update sw_fest aus   |   wp option delete sw_fest
 */
defined('ABSPATH') || exit;

// Hauptstädte wie in mod-city-siege (CityId) und auf der Weltkarte
const SW_EV_CITIES = [0 => 'Sturmwind', 1 => 'Eisenschmiede', 2 => 'Darnassus', 3 => 'Die Exodar',
    4 => 'Orgrimmar', 5 => 'Unterstadt', 6 => 'Donnerfels', 7 => 'Silbermond'];
const SW_EV_ALLIANCE = [0, 1, 2, 3];

// Feiertag (Holidays.dbc-ID) → Theme. Reihenfolge = Vorrang, wenn mehrere gleichzeitig laufen.
const SW_FESTE = [
    'feuerwerk'       => ['holidays' => [62],  'name' => 'Feuerwerksspektakel', 'icon' => '🎆', 'satz' => 'Das %s läuft'],
    'winterhauch'     => ['holidays' => [141], 'name' => 'Winterhauchfest',     'icon' => '🎄', 'satz' => 'Das %s ist im Gange'],
    'schlotternaechte' => ['holidays' => [324], 'name' => 'Schlotternächte',    'icon' => '🎃', 'satz' => 'Die %s sind im Gange'],
    'totentag'        => ['holidays' => [409], 'name' => 'Tag der Toten',       'icon' => '💀', 'satz' => 'Der %s wird gefeiert'],
    'liebe'           => ['holidays' => [423, 335], 'name' => 'Liebe liegt in der Luft', 'icon' => '💘', 'satz' => '%s – das Fest ist im Gange'],
    'mondfest'        => ['holidays' => [327], 'name' => 'Mondfest',            'icon' => '🏮', 'satz' => 'Das %s ist im Gange'],
    'nobelgarten'     => ['holidays' => [181], 'name' => 'Nobelgartenfest',     'icon' => '🥚', 'satz' => 'Das %s ist im Gange'],
    'kinderwoche'     => ['holidays' => [201], 'name' => 'Kinderwoche',         'icon' => '🎈', 'satz' => 'Die %s ist im Gange'],
    'sonnenwende'     => ['holidays' => [341], 'name' => 'Sonnenwendfest',      'icon' => '🔥', 'satz' => 'Das %s ist im Gange'],
    'piratentag'      => ['holidays' => [398], 'name' => 'Piratentag',          'icon' => '🏴‍☠️', 'satz' => 'Der %s ist im Gange'],
    'braufest'        => ['holidays' => [372], 'name' => 'Braufest',            'icon' => '🍺', 'satz' => 'Das %s ist im Gange'],
    'pilgerfreuden'   => ['holidays' => [404], 'name' => 'Pilgerfreudenfest',   'icon' => '🦃', 'satz' => 'Das %s ist im Gange'],
    'erntedank'       => ['holidays' => [321], 'name' => 'Erntedankfest',       'icon' => '🍂', 'satz' => 'Das %s ist im Gange'],
    'dunkelmond'      => ['holidays' => [374, 375, 376], 'name' => 'Dunkelmond-Jahrmarkt', 'icon' => '🎪', 'satz' => 'Der %s hat seine Zelte aufgeschlagen'],
];

/** Laufende Belagerungen und das aktuelle Fest (10 s zwischengespeichert, die Leiste fragt alle 15 s). */
function sw_ev_state(): array {
    $cached = get_transient('sw_ev_state');
    if (is_array($cached)) return $cached;
    $state = ['sieges' => [], 'fest' => null, 'now' => time()];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT city, name, cinematic, started, remaining, attackers, defenders, attacker_bots, defender_bots
            FROM {$n['char']}.sw_livemap_events WHERE type = 'siege' AND upd >= UNIX_TIMESTAMP() - 15") as $e) {
            $id = (int) $e['city'];
            $state['sieges'][] = ['city' => $id, 'name' => SW_EV_CITIES[$id] ?? $e['name'], 'alliance' => in_array($id, SW_EV_ALLIANCE, true),
                'cinematic' => (bool) $e['cinematic'], 'started' => (int) $e['started'], 'remaining' => (int) $e['remaining'],
                'attackers' => (int) $e['attackers'] + (int) $e['attacker_bots'], 'defenders' => (int) $e['defenders'] + (int) $e['defender_bots']];
        }
        $state['fest'] = sw_ev_fest_from_db($db);
        mysqli_close($db);
    }
    set_transient('sw_ev_state', $state, 10);
    return $state;
}

function sw_ev_fest_from_db($db): ?array {
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT holiday, description, start, occurence, length FROM {$n['char']}.sw_livemap_gameevents
        WHERE active = 1 AND holiday <> 0 AND upd >= UNIX_TIMESTAMP() - 600");
    $now = time();
    foreach (SW_FESTE as $slug => $f) {
        foreach ($rows as $r) {
            // Aufbau-Ereignisse ("… Building") sind nur die Zelte vor dem eigentlichen Jahrmarkt/Braufest
            if (!in_array((int) $r['holiday'], $f['holidays'], true) || stripos($r['description'], 'Building') !== false) continue;
            $occ = (int) $r['occurence'] * 60;
            $len = (int) $r['length'] * 60;
            $start = (int) $r['start'];
            $to = ($occ > 0 && $now >= $start) ? $start + intdiv($now - $start, $occ) * $occ + $len : 0;
            return ['slug' => $slug, 'name' => $f['name'], 'icon' => $f['icon'], 'satz' => $f['satz'], 'to' => $to];
        }
    }
    return null;
}

/** Fest für diese Seite: Vorschau (?fest=) > Option sw_fest > Spielserver. */
function sw_ev_fest(): ?array {
    static $fest = false;
    if ($fest !== false) return $fest;
    $want = isset($_GET['fest']) ? sanitize_key(wp_unslash($_GET['fest'])) : (string) get_option('sw_fest', '');
    if ($want === 'aus') return $fest = null;
    if ($want !== '' && isset(SW_FESTE[$want])) {
        return $fest = ['slug' => $want, 'name' => SW_FESTE[$want]['name'], 'icon' => SW_FESTE[$want]['icon'], 'satz' => SW_FESTE[$want]['satz'], 'to' => 0,
            'preview' => isset($_GET['fest'])];
    }
    return $fest = sw_ev_state()['fest'];
}

/** Belagerungen für diese Seite, mit ?alarm=<Stadt-ID> als gekennzeichnete Vorschau. */
function sw_ev_sieges(): array {
    if (isset($_GET['alarm']) && isset(SW_EV_CITIES[(int) $_GET['alarm']])) {
        $id = (int) $_GET['alarm'];
        return [['city' => $id, 'name' => SW_EV_CITIES[$id], 'alliance' => in_array($id, SW_EV_ALLIANCE, true), 'cinematic' => false,
            'remaining' => 1500, 'attackers' => 42, 'defenders' => 35, 'preview' => true]];
    }
    return sw_ev_state()['sieges'];
}

// ---------------------------------------------------------------- REST: /wp-json/sw/v1/status
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/status', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () {
        // SW-670: einmal je 10 s rechnen, alle Tabs bekommen denselben Stand (Schnellweg sw-takt.php?n=status)
        $v = sw_takt('status', 10, function () { $s = sw_ev_state(); return ['sieges' => $s['sieges'], 'fest' => $s['fest']]; });
        $r = new WP_REST_Response(['now' => time()] + $v);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }]);
});

// ---------------------------------------------------------------- Theme-Klasse, Leisten, Skript
add_filter('body_class', function ($c) {
    $f = sw_ev_fest();
    if ($f) {
        $c[] = 'sw-fest';
        $c[] = 'sw-fest-' . $f['slug'];
    }
    return $c;
});

function sw_ev_alarm_html(array $sieges): string {
    if (!$sieges) return '';
    $h = '';
    foreach ($sieges as $s) {
        // Kräfteverhältnis: links Allianz (blau), rechts Horde (rot) – die Grenze wandert zu der Seite, die gerade unterliegt
        [$a, $ho] = $s['alliance'] ? [(int) $s['defenders'], (int) $s['attackers']] : [(int) $s['attackers'], (int) $s['defenders']];
        $anteil = $a + $ho > 0 ? round($a / ($a + $ho) * 100, 1) : 50;
        $h .= '<a class="sw-alarm-item" href="' . esc_url(add_query_arg('stadt', $s['city'], home_url('/karte/'))) . '" data-city="' . (int) $s['city'] . '"'
            . ' style="--allianz:' . $anteil . '%">'
            . '<span class="sw-alarm-seite is-a"><span class="w">Allianz </span><b>' . $a . '</b></span><span class="sw-alarm-mitte">'
            . '<span class="sw-alarm-tag">Alarm</span> <strong>' . esc_html($s['name']) . '</strong> '
            . ($s['cinematic'] ? 'Feinde rücken an – die Belagerung beginnt!' : 'wird gerade belagert!')
            . ' <span class="sw-alarm-meta">' . (int) $s['attackers'] . ' Angreifer gegen ' . (int) $s['defenders'] . ' Verteidiger'
            . ($s['remaining'] > 0 ? ' · noch <span data-remaining="' . (int) $s['remaining'] . '">' . esc_html(gmdate($s['remaining'] >= 3600 ? 'G:i:s' : 'i:s', $s['remaining'])) . '</span>' : '')
            . (!empty($s['preview']) ? ' · Vorschau' : '') . '</span> <span class="sw-alarm-go">Zur Karte →</span></span>'
            . '<span class="sw-alarm-seite is-h"><b>' . $ho . '</b><span class="w"> Horde</span></span></a>';
    }
    return $h;
}

function sw_ev_fest_html(?array $f): string {
    if (!$f) return '';
    $left = $f['to'] ? max(0, $f['to'] - time()) : 0;
    $txt = $left ? ' – noch ' . sw_ev_left($left) : (!empty($f['preview']) ? ' – Vorschau' : '');
    return '<span class="sw-fest-icon" aria-hidden="true">' . $f['icon'] . '</span> <a href="' . esc_url(home_url('/kalender/')) . '">'
        . sprintf(esc_html($f['satz'] ?? 'Das %s ist im Gange'), '<strong>' . esc_html($f['name']) . '</strong>') . esc_html($txt) . '</a>'
        . '<button type="button" class="sw-fest-fx" aria-pressed="true" title="Animation an/aus">✨</button>';
}

function sw_ev_left(int $s): string {
    $d = intdiv($s, 86400);
    if ($d >= 2) return "$d Tage";
    $h = intdiv($s, 3600);
    return $h >= 2 ? "$h Stunden" : max(1, intdiv($s, 60)) . ' Minuten';
}

add_action('wp_body_open', function () {
    $f = sw_ev_fest();
    echo '<div id="sw-alarm" class="sw-alarm" role="status" aria-live="polite"' . (sw_ev_sieges() ? '' : ' hidden') . '>'
        . sw_ev_alarm_html(sw_ev_sieges()) . '</div>';
    if ($f) echo '<div class="sw-fest-band">' . sw_ev_fest_html($f) . '</div>';
});

add_action('wp_enqueue_scripts', function () {
    $file = get_stylesheet_directory() . '/js/ereignisse.js';
    if (!is_readable($file)) return;
    wp_enqueue_script('sw-ereignisse', get_stylesheet_directory_uri() . '/js/ereignisse.js', [], (string) filemtime($file), ['strategy' => 'defer', 'in_footer' => true]);
    $f = sw_ev_fest();
    wp_localize_script('sw-ereignisse', 'SW_EV', [
        'status' => sw_takt_url('status'),   // SW-670: Schnellweg ohne WordPress, wenn Redis da ist
        'karte' => home_url('/karte/'),
        'fest' => $f ? $f['slug'] : '',
        'pinned' => isset($_GET['fest']) || isset($_GET['alarm']), // Vorschau: nicht vom Server überschreiben lassen
    ]);
});

// ---------------------------------------------------------------- Seite /stadtwache/
add_shortcode('sw_stadtwache', function () {
    $out = '';
    $sieges = sw_ev_sieges();
    $out .= '<h2>Lage in den Hauptstädten</h2>';
    $out .= $sieges ? '<div class="sw-alarm sw-alarm-inline">' . sw_ev_alarm_html($sieges) . '</div>'
        : '<p class="sw-muted">Alle Hauptstädte sind gerade ruhig. Sobald eine Stadt angegriffen wird, erscheint oben auf jeder Seite ein Alarm.</p>';
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return $out . sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $n = sw_lm_db_names();
    $hist = sw_lm_rows($db, "SELECT city, started, ended, planned_end, outcome, max_attackers + max_attacker_bots AS atk,
        max_defenders + max_defender_bots AS def FROM {$n['char']}.sw_livemap_siege_history ORDER BY ended DESC LIMIT 200");
    mysqli_close($db);
    // Noch nie eine Belagerung (auch keine laufende): Bild statt „ruhig“-Hinweis, lauter „noch nie belagert“ und leerer Liste
    if (!$sieges && !$hist && function_exists('sw_leer')) {
        return '<h2>Lage in den Hauptstädten</h2>' . sw_leer('stadtwache', ['text' => 'Noch hat niemand eine Hauptstadt angegriffen. Die Wachen dösen auf den Mauern – '
            . 'sobald eine Stadt angegriffen wird, erscheint oben auf jeder Seite ein Alarm.']);
    }

    // Bilanz je Stadt
    $tally = [];
    foreach (SW_EV_CITIES as $id => $name) $tally[$id] = ['g' => 0, 'h' => 0];
    foreach ($hist as $r) $tally[(int) $r['city']][$r['outcome'] === 'gefallen' ? 'g' : 'h']++;
    $out .= '<h2>Bilanz</h2><div class="sw-cards sw-wache">';
    foreach (SW_EV_CITIES as $id => $name) {
        $t = $tally[$id];
        $out .= '<article class="sw-card-a ' . (in_array($id, SW_EV_ALLIANCE, true) ? 'sw-allianz' : 'sw-horde') . '"><p class="sw-kicker">'
            . (in_array($id, SW_EV_ALLIANCE, true) ? 'Allianz' : 'Horde') . '</p><h3>' . esc_html($name) . '</h3><p>'
            . ($t['g'] + $t['h'] ? '<strong>' . $t['h'] . '</strong> × gehalten · <strong>' . $t['g'] . '</strong> × gefallen' : '<span class="sw-muted">noch nie belagert</span>')
            . '</p></article>';
    }
    $out .= '</div><h2>Letzte Belagerungen</h2>';
    if (!$hist) return $out . '<p class="sw-muted">Seit Beginn der Aufzeichnung gab es noch keine Belagerung.</p>';
    $out .= '<ul class="sw-wache-list">';
    foreach (array_slice($hist, 0, 25) as $r) {
        $fell = $r['outcome'] === 'gefallen';
        $out .= '<li class="' . ($fell ? 'is-fallen' : 'is-held') . '"><span class="sw-wache-badge">' . ($fell ? 'Gefallen' : 'Gehalten') . '</span> '
            . '<strong>' . esc_html(SW_EV_CITIES[(int) $r['city']] ?? '?') . '</strong> · ' . esc_html(date_i18n('D, j. F, H:i', (int) $r['started']))
            . ' · ' . esc_html(sw_p_duration(max(60, (int) $r['ended'] - (int) $r['started'])))
            . ' · bis zu ' . (int) $r['atk'] . ' Angreifer gegen ' . (int) $r['def'] . ' Verteidiger'
            . ($fell ? ' – der Stadtanführer fiel' : ' – die Stadtwache hielt stand') . '</li>';
    }
    return $out . '</ul>';
});
