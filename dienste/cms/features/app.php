<?php
/*
 * Funktion „app“: Website als App (PWA) und Belagerungs-Benachrichtigungen.
 *   /?sw_app=manifest  Web-App-Manifest (application/manifest+json)
 *   /?sw_app=sw        Service Worker – nur Offline-Seite, Seiten werden NICHT zwischengespeichert
 *   /?sw_app=offline   Offline-Seite (der Service Worker legt nur sie in den Cache)
 * Warum WordPress-Routen statt Datei im Theme: Caddy liefert Theme-Dateien statisch aus; ein Service Worker unter
 * /wp-content/themes/sw/features/ dürfte nur diesen Ordner steuern (Scope). Für Scope „/“ bräuchte es den Header
 * Service-Worker-Allowed, also eine Caddy-Änderung. Über „/?sw_app=sw“ liegt das Skript im Wurzelpfad → Scope „/“
 * ohne Sonderheader; PHP setzt Content-Type und „no-cache“, damit Änderungen sofort ankommen.
 * Icons: theme-sw/features/app-icon-{180,192,512}.png (einmal per GD erzeugt: wp eval 'sw_app_make_icons();').
 * Benachrichtigungen: theme-sw/features/app.js fragt sw/v1/status alle 60 s ab (nur nach Erlaubnis und Einschalten).
 * Ist „wachdienst“ an, steht auf /stadtwache/ statt des Schalters der 12-Stunden-Wachdienst (features/wachdienst.php).
 */
defined('ABSPATH') || exit;

const SW_APP_COLOR = '#14110E';
const SW_APP_SW_VERSION = 1;

function sw_app_icon_url(int $size): string {
    // Seit SW-253 das Wappen des laufenden Zeitalters (theme-sw/assets/wappen/app-<zeitalter>-<größe>.png)
    if (function_exists('sw_wappen_url') && in_array($size, [180, 192, 512], true)) return sw_wappen_url('app-' . sw_zeitalter_slug() . '-' . $size . '.png');
    return sw_sw_asset('app-icon-' . $size . '.png');
}

function sw_app_color(): string {
    return function_exists('sw_zeitalter_farbe') ? sw_zeitalter_farbe() : SW_APP_COLOR;
}

// ---------------------------------------------------------------- Routen
add_action('init', function () {
    if (!isset($_GET['sw_app']) || is_admin()) return;
    $what = sanitize_key((string) $_GET['sw_app']);
    if (!in_array($what, ['manifest', 'sw', 'offline'], true)) return;
    if (!sw_sw_on('app')) {
        // Ein früher installierter Service Worker räumt sich selbst ab, wenn die Funktion aus ist (nur bei SW-Abrufen).
        if ($what === 'sw' && ($_SERVER['HTTP_SERVICE_WORKER'] ?? '') === 'script') {
            sw_app_send('application/javascript; charset=utf-8', sw_app_sw_killswitch());
        }
        status_header(404);
        nocache_headers();
        exit;
    }
    if ($what === 'manifest') sw_app_send('application/manifest+json; charset=utf-8', wp_json_encode(sw_app_manifest(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    if ($what === 'sw') {
        $f = get_stylesheet_directory() . '/features/app-sw.js';
        if (!is_readable($f)) { status_header(404); exit; }
        header('Service-Worker-Allowed: /');
        sw_app_send('application/javascript; charset=utf-8', "/* v" . SW_APP_SW_VERSION . '-' . filemtime($f) . '-' . sw_app_era() . '-' . filemtime(__FILE__) . " */\n" . file_get_contents($f));
    }
    sw_app_send('text/html; charset=utf-8', sw_app_offline_html());
}, 5);

function sw_app_send(string $type, string $body): void {
    status_header(200);
    header('Content-Type: ' . $type);
    header('Cache-Control: no-cache, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

function sw_app_manifest(): array {
    $icons = [];
    foreach ([192, 512] as $s) {
        $icons[] = ['src' => sw_app_icon_url($s), 'sizes' => "{$s}x{$s}", 'type' => 'image/png', 'purpose' => 'any'];
    }
    $icons[] = ['src' => sw_app_icon_url(512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
    $shortcuts = [];
    foreach (['karte' => 'Weltkarte', 'zeitung' => 'Azeroth-Kurier', 'stadtwache' => 'Stadtwache'] as $slug => $name) {
        if (get_page_by_path($slug) && (!function_exists('sw_sw_nav_visible') || sw_sw_nav_visible('/' . $slug . '/')))   /* SW-2: Seite eines abgeschalteten Systems */ $shortcuts[] = ['name' => $name, 'url' => '/' . $slug . '/', 'icons' => [['src' => sw_app_icon_url(192), 'sizes' => '192x192', 'type' => 'image/png']]];
    }
    return [
        'id' => '/',
        'name' => 'Silberwacht',
        'short_name' => 'Silberwacht',
        'description' => get_bloginfo('description'),
        'lang' => 'de',
        'dir' => 'ltr',
        'start_url' => '/',
        'scope' => '/',
        'display' => 'standalone',
        'orientation' => 'any',
        'background_color' => sw_app_color(),
        'theme_color' => sw_app_color(),
        'categories' => ['games', 'entertainment'],
        'icons' => $icons,
        'shortcuts' => $shortcuts,
    ];
}

function sw_app_sw_killswitch(): string {
    return "/* Silberwacht: App-Funktion ist aus – Service Worker entfernt sich selbst. */\n"
        . "self.addEventListener('install', function () { self.skipWaiting(); });\n"
        . "self.addEventListener('activate', function (e) { e.waitUntil(caches.keys().then(function (k) { return Promise.all(k.filter(function (n) { return n.indexOf('silberwacht-') === 0; }).map(function (n) { return caches.delete(n); })); }).then(function () { return self.registration.unregister(); })); });\n";
}

/** Zeitalter für die Offline-Seite (classic/tbc/wotlk). Steht auch im Kopf des Service Workers: wechselt es, installiert
 *  der Browser den Worker neu und legt die Offline-Seite der neuen Zeit in den Cache. */
function sw_app_era(): string {
    if (function_exists('sw_fs_era')) return sw_fs_era();
    $max = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 0) : 0;
    return $max > 70 ? 'wotlk' : ($max > 60 ? 'tbc' : 'classic');
}

/**
 * Offline-Seite (liegt im Cache des Service Workers, darum ganz ohne Bilder, Schriften und Skripte von außen):
 * Lore-Motiv des Zeitalters – Classic Lagerfeuer unter Sternen, TBC flackerndes Dunkles Portal im Nether, WotLK Schneesturm.
 * Versucht es alle 20 s selbst wieder und lädt neu, sobald Silberwacht antwortet.
 */
function sw_app_offline_html(): string {
    $era = sw_app_era();
    $t = [
        'classic' => [
            'kicker' => 'Keine Verbindung', 'titel' => 'Der Weg nach Azeroth ist versperrt',
            'text' => 'Nebel liegt über den Straßen, kein Bote kommt durch. Vielleicht rastet Silberwacht nur kurz am Lagerfeuer – oder deine Internetverbindung ist weg.',
            'knopf' => 'Erneut aufbrechen',
            'bg' => 'radial-gradient(900px 520px at 50% 115%,rgba(226,140,50,.28),transparent 70%),radial-gradient(1200px 700px at 50% -20%,#1d2433 0%,#14110E 65%)',
            'a' => '#E2B04A', 'b' => '#F08A2C', 'ink' => '#14110E', 'txt' => '#CDBFA4',
        ],
        'tbc' => [
            'kicker' => 'Das Dunkle Portal flackert', 'titel' => 'Der Nether hat die Verbindung verschluckt',
            'text' => 'Hinter dem Portal wirbelt nur noch der Nether, kein Weg führt in die Scherbenwelt. Vielleicht fügen sich die Leylinien gleich wieder – oder deine Verbindung ist abgerissen.',
            'knopf' => 'Durchs Portal zurück',
            'bg' => 'radial-gradient(800px 600px at 80% 10%,rgba(140,70,210,.35),transparent 70%),radial-gradient(900px 560px at 10% 100%,rgba(120,220,70,.16),transparent 70%),radial-gradient(1200px 800px at 50% 40%,#1a1028 0%,#0c0a12 70%)',
            'a' => '#9be25a', 'b' => '#a35cf0', 'ink' => '#0f120b', 'txt' => '#cfd8c4',
        ],
        'wotlk' => [
            'kicker' => 'Eisige Stille über Nordend', 'titel' => 'Der Schneesturm verschluckt jedes Signal',
            'text' => 'Aus der Eiskrone fegt ein Sturm über die Tundra, kein Ruf dringt hindurch. Vielleicht legt er sich gleich wieder – oder deine Verbindung ist abgerissen.',
            'knopf' => 'Dem Sturm trotzen',
            'bg' => 'radial-gradient(900px 600px at 50% -10%,rgba(143,208,255,.28),transparent 70%),radial-gradient(1200px 800px at 50% 60%,#132131 0%,#0a0e14 70%)',
            'a' => '#8fd0ff', 'b' => '#e6f5ff', 'ink' => '#0b1118', 'txt' => '#c9d6e2',
        ],
    ][$era];
    $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    // Motiv als SVG: Steinbogen mit Rune „S“, dahinter je Zeitalter Glut, Nether-Strudel oder Schnee
    $svg = '<svg class="m" viewBox="0 0 200 200" aria-hidden="true">'
        . '<defs><radialGradient id="g" cx="50%" cy="55%" r="50%"><stop offset="0" stop-color="' . $t['b'] . '" stop-opacity=".9"/>'
        . '<stop offset=".55" stop-color="' . $t['a'] . '" stop-opacity=".35"/><stop offset="1" stop-color="' . $t['a'] . '" stop-opacity="0"/></radialGradient></defs>'
        . '<circle cx="100" cy="104" r="70" fill="url(#g)" class="glut"/>'
        . '<g class="dreh"><circle cx="100" cy="104" r="62" fill="none" stroke="' . $t['a'] . '" stroke-width="2" stroke-dasharray="3 9" opacity=".8"/>'
        . '<circle cx="100" cy="104" r="50" fill="none" stroke="' . $t['b'] . '" stroke-width="1.2" stroke-dasharray="22 8 4 8" opacity=".7"/></g>'
        . '<path d="M40 182 V96 A60 60 0 0 1 160 96 V182" fill="none" stroke="' . $t['a'] . '" stroke-width="6" stroke-linejoin="round" opacity=".95"/>'
        . '<path d="M28 186 H172" stroke="' . $t['a'] . '" stroke-width="5" stroke-linecap="round" opacity=".8"/>'
        . '<text x="100" y="124" text-anchor="middle" font-family="Georgia,serif" font-weight="700" font-size="58" fill="' . $t['a'] . '">S</text></svg>';
    $flocken = '';
    if ($era === 'wotlk' || $era === 'tbc') {   // Schnee bzw. Netherfunken, rein mit CSS
        for ($i = 0; $i < 28; $i++) {
            $flocken .= '<i style="left:' . (($i * 37) % 100) . '%;animation-delay:-' . (($i * 13) % 17) . 's;animation-duration:' . (9 + ($i * 7) % 9) . 's;'
                . 'width:' . (2 + $i % 3) . 'px;height:' . (2 + $i % 3) . 'px"></i>';
        }
    }
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="theme-color" content="' . sw_app_color() . '"><title>Keine Verbindung – Silberwacht</title><style>'
        . 'html,body{margin:0;height:100%;color:#F1E6CF;font:17px/1.55 Georgia,"Times New Roman",serif;background:#0b0a0c}'
        . 'body{background:' . $t['bg'] . ';background-attachment:fixed;overflow:hidden}'
        . 'main{position:relative;z-index:1;min-height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px 18px;box-sizing:border-box}'
        . '.m{width:min(190px,46vw);height:auto;margin-bottom:10px;filter:drop-shadow(0 0 18px ' . $t['a'] . '55)}'
        . '.dreh{transform-origin:100px 104px;animation:d 40s linear infinite}.glut{transform-origin:100px 104px;animation:p 5s ease-in-out infinite}'
        . '@keyframes d{to{transform:rotate(360deg)}}@keyframes p{50%{opacity:.55;transform:scale(.93)}}'
        . '.k{letter-spacing:.18em;text-transform:uppercase;font-size:.78rem;color:' . $t['a'] . ';opacity:.85;margin:0 0 .3em}'
        . 'h1{font-size:clamp(1.5rem,5.4vw,2.2rem);line-height:1.2;color:' . $t['a'] . ';margin:.1em 0 .45em;text-shadow:0 2px 18px rgba(0,0,0,.6)}'
        . 'p.t{max-width:31em;color:' . $t['txt'] . ';margin:0 0 .4em}'
        . 'p.h{font-size:.85rem;color:' . $t['txt'] . ';opacity:.7;margin:.2em 0 0}'
        . 'button{margin-top:20px;background:' . $t['a'] . ';color:' . $t['ink'] . ';border:0;border-radius:6px;padding:.7em 1.5em;font:inherit;font-weight:700;cursor:pointer;box-shadow:0 0 24px ' . $t['a'] . '44}'
        . 'button:focus-visible{outline:2px solid ' . $t['b'] . ';outline-offset:3px}'
        . '.f{position:fixed;inset:0;pointer-events:none;overflow:hidden}.f i{position:absolute;top:-10px;border-radius:50%;background:' . ($era === 'tbc' ? $t['a'] : '#fff') . ';opacity:.7;'
        . 'animation:fall linear infinite;box-shadow:0 0 6px ' . ($era === 'tbc' ? $t['b'] : '#cfe9ff') . '}'
        . '@keyframes fall{to{transform:translate(' . ($era === 'tbc' ? '-30px,-110vh' : '40px,110vh') . ')}}'
        . ($era === 'tbc' ? '.f i{top:auto;bottom:-10px}' : '')
        . '@media (prefers-reduced-motion:reduce){.dreh,.glut,.f i{animation:none}.f{display:none}}'
        . '</style></head><body>' . ($flocken ? '<div class="f" aria-hidden="true">' . $flocken . '</div>' : '')
        . '<main>' . $svg
        . '<p class="k">' . $e($t['kicker']) . '</p><h1>' . $e($t['titel']) . '</h1>'
        . '<p class="t">' . $e($t['text']) . '</p>'
        . '<p class="h" id="h">Silberwacht ist gerade nicht erreichbar. Wir versuchen es alle 20 Sekunden von selbst.</p>'
        . '<button type="button" onclick="location.reload()">' . $e($t['knopf']) . '</button></main>'
        . '<script>setInterval(function(){fetch("/?sw_app=offline",{cache:"no-store"}).then(function(r){if(r.ok)location.reload()}).catch(function(){})},20000)</script>'
        . '</body></html>';
}

// ---------------------------------------------------------------- Kopf, Skript, Stil
add_action('wp_head', function () {
    if (!sw_sw_on('app') || is_admin()) return;
    echo "\n<!-- Silberwacht: App -->\n"
        . '<link rel="manifest" href="' . esc_url(add_query_arg('sw_app', 'manifest', home_url('/'))) . '" crossorigin="use-credentials">' . "\n"
        . '<meta name="theme-color" content="' . sw_app_color() . '">' . "\n"
        . '<meta name="mobile-web-app-capable" content="yes">' . "\n"
        . '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
        . '<meta name="apple-mobile-web-app-title" content="Silberwacht">' . "\n"
        . '<meta name="apple-mobile-web-app-status-bar-style" content="black">' . "\n"
        . '<link rel="apple-touch-icon" href="' . esc_url(sw_app_icon_url(180)) . '">' . "\n";
    if (!has_site_icon()) echo '<link rel="icon" type="image/png" sizes="192x192" href="' . esc_url(sw_app_icon_url(192)) . '">' . "\n";
}, 6);

add_action('wp_enqueue_scripts', function () {
    if (!sw_sw_on('app')) return;
    wp_enqueue_style('sw-app', sw_sw_asset('app.css'), [], null);
    wp_enqueue_script('sw-app', sw_sw_asset('app.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
    // Filter sw_app_js: der Wachdienst (wachdienst.php) hängt hier seinen Stand an
    wp_localize_script('sw-app', 'SW_APP', apply_filters('sw_app_js', [
        'sw' => add_query_arg('sw_app', 'sw', home_url('/')),
        'status' => sw_takt_url('status'),   // SW-670
        'karte' => home_url('/karte/'),
        'stadtwache' => home_url('/stadtwache/'),
        'icon' => sw_app_icon_url(192),
    ]));
});

// Kasten „Bei Belagerung benachrichtigen“ oben auf /stadtwache/
add_filter('the_content', function ($c) {
    if (!is_page('stadtwache') || !in_the_loop() || !is_main_query() || !sw_sw_on('app')) return $c;
    if (function_exists('sw_wache_box_html') && sw_sw_on('wachdienst')) return sw_wache_box_html() . $c; // statt des einfachen Schalters
    return '<section class="sw-app-notify" id="benachrichtigen" data-sw-app-notify>'
        . '<div class="sw-app-notify-text"><strong>Belagerungsalarm aufs Gerät</strong>'
        . '<span data-msg>Lass dich benachrichtigen, sobald eine Hauptstadt angegriffen wird – solange ein Tab mit Silberwacht offen ist.</span></div>'
        . '<button type="button" class="wp-element-button" data-btn hidden>Bei Belagerung benachrichtigen</button></section>' . $c;
}, 5);

// ---------------------------------------------------------------- Icons (einmalig per GD)
/** Goldenes Wappen mit „S“ auf dunklem Grund (randlos → taugt auch als „maskable“-Icon). */
function sw_app_icon_render(int $size) {
    $font = function_exists('sw_og_font') ? sw_og_font(true) : '';
    if ($font === '') {
        $f = get_stylesheet_directory() . '/features/teilen-vollkorn-bold.ttf';
        $font = is_readable($f) ? $f : '/usr/share/fonts/opentype/urw-base35/C059-Bold.otf';
    }
    $S = 1024; // groß zeichnen, dann verkleinern (Kantenglättung)
    $im = imagecreatetruecolor($S, $S);
    imagealphablending($im, true);
    imagefill($im, 0, 0, imagecolorallocate($im, 20, 17, 14));
    for ($i = 0; $i < 22; $i++) {
        $r = 1000 - $i * 38;
        imagefilledellipse($im, $S / 2, (int) ($S * 0.47), $r, $r, imagecolorallocatealpha($im, 226, 176, 74, 124));
    }
    $shield = function (float $cx, float $top, float $w, float $h): array {
        $pts = [];
        $l = $cx - $w / 2; $r = $cx + $w / 2; $mid = $top + $h * 0.42; $bot = $top + $h;
        $pts[] = $l; $pts[] = $top;
        $pts[] = $r; $pts[] = $top;
        $pts[] = $r; $pts[] = $mid;
        for ($t = 0.05; $t <= 1.0001; $t += 0.05) { // rechte Rundung zur Spitze (quadratische Bézierkurve)
            $x = (1 - $t) ** 2 * $r + 2 * (1 - $t) * $t * $r + $t * $t * $cx;
            $y = (1 - $t) ** 2 * $mid + 2 * (1 - $t) * $t * ($top + $h * 0.82) + $t * $t * $bot;
            $pts[] = $x; $pts[] = $y;
        }
        for ($t = 0.95; $t >= -0.0001; $t -= 0.05) { // linke Rundung zurück nach oben
            $x = (1 - $t) ** 2 * $l + 2 * (1 - $t) * $t * $l + $t * $t * $cx;
            $y = (1 - $t) ** 2 * $mid + 2 * (1 - $t) * $t * ($top + $h * 0.82) + $t * $t * $bot;
            $pts[] = $x; $pts[] = $y;
        }
        return array_map('intval', $pts);
    };
    $gold = imagecolorallocate($im, 226, 176, 74);
    $dark = imagecolorallocate($im, 28, 24, 19);
    $cx = $S / 2; $top = $S * 0.19; $w = $S * 0.56; $h = $S * 0.64; // innerhalb der „sicheren Zone“ (80 %)
    imagefilledpolygon($im, $shield($cx, $top, $w, $h), $gold);
    imagefilledpolygon($im, $shield($cx, $top + 26, $w - 52, $h - 58), $dark);
    imagesetthickness($im, 6);
    imagepolygon($im, $shield($cx, $top + 44, $w - 88, $h - 96), imagecolorallocatealpha($im, 226, 176, 74, 60));
    $fs = $S * 0.36;
    $b = imagettfbbox($fs, 0, $font, 'S');
    $tw = $b[2] - $b[0]; $th = $b[1] - $b[7];
    imagettftext($im, $fs, 0, (int) ($cx - $tw / 2 - $b[0]), (int) ($top + $h * 0.43 + $th / 2), $gold, $font, 'S');
    $out = imagecreatetruecolor($size, $size);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $S, $S);
    imagedestroy($im);
    return $out;
}

/** Schreibt app-icon-{180,192,512}.png ins Theme (nur per WP-CLI aufrufen). */
function sw_app_make_icons(): void {
    $dir = get_stylesheet_directory() . '/features';
    wp_mkdir_p($dir);
    foreach ([180, 192, 512] as $s) {
        $im = sw_app_icon_render($s);
        imagepng($im, $dir . '/app-icon-' . $s . '.png', 9);
        imagedestroy($im);
    }
}
