<?php
/*
 * Plugin Name: SW Client-Download
 * Description: Download des Spiel-Clients nur für eingeloggte (registrierte) User.
 *              Shortcode [sw_download]; die Dateien liegen unter /stream/downloads/ (nur mit signiertem Link),
 *              der Link läuft über einen WP-Endpunkt (?sw_dl=win|mac|linux), der Login
 *              erzwingt und dann weiterleitet. URLs unter Einstellungen → Client-Download.
 */
defined('ABSPATH') || exit;

/** Die drei Zielplattformen + Beschriftung. */
function sw_dl_targets(): array {
    return [
        'win'   => ['Windows',    'opt_win',   'Windows 10/11. Entpacken und Wow.exe starten.'],
        'mac'   => ['macOS',      'opt_mac',   'Mac mit Apple-Chip (M1 oder neuer). Silberwacht.app mit eigenem Launcher – nichts weiter zu installieren.'],
        'linux' => ['Linux',      'opt_linux', 'Über Wine (Ubuntu, Fedora, Arch …). Entpacken und ./silberwacht.sh starten.'],
    ];
}
/**
 * Eigene Pakete: Liegen sie unter daten/stream/downloads/<Version>/ (im CMS /srv/stream, vom Webdienst als /stream/ ausgeliefert),
 * findet die Seite sie selbst – ein Dateiname mit „win“, „mac“ oder „linux“ (zip, dmg, 7z, tar.gz), neueste Version zuerst.
 * Eine eingetragene Adresse (sw_dl_<system>) geht vor.
 */
function sw_dl_lokal(string $key): string {
    $dir = '/srv/stream/downloads';
    if (!is_dir($dir) || !in_array($key, ['win', 'mac', 'linux'], true)) return '';
    $vers = array_filter(scandir($dir) ?: [], fn($v) => preg_match('/^\d+(\.\d+)*$/', $v) && is_dir("$dir/$v"));
    usort($vers, fn($a, $b) => version_compare($b, $a));
    foreach ($vers as $v) {
        foreach (scandir("$dir/$v") ?: [] as $f) {
            if (preg_match('/\.(zip|dmg|7z|tar\.gz|tgz)$/i', $f) && stripos($f, $key) !== false) return home_url("/stream/downloads/$v/" . rawurlencode($f));
        }
    }
    return '';
}
/**
 * Client-Releases auf GitHub: Ist ein Repo „besitzer/name“ eingetragen (Option sw_dl_repo oder SW_CLIENT_REPO), zeigen die
 * Downloads ohne eigene Adresse auf dessen neuestes Release. Die Dateien dort heißen fest silberwacht-win.zip,
 * silberwacht-mac.dmg, silberwacht-linux.tar.gz (Vertrag mit dem Client-Repo). In einem öffentlichen Release dürfen
 * keine Blizzard-Dateien liegen.
 */
const SW_DL_ASSETS = ['win' => 'silberwacht-win.zip', 'mac' => 'silberwacht-mac.dmg', 'linux' => 'silberwacht-linux.tar.gz'];
function sw_dl_repo(): string {
    $r = trim((string) get_option('sw_dl_repo', '')) ?: trim((string) getenv('SW_CLIENT_REPO'));
    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r) ? $r : '';
}
function sw_dl_github(string $key): string {
    $repo = sw_dl_repo();
    return $repo !== '' && isset(SW_DL_ASSETS[$key]) ? "https://github.com/$repo/releases/latest/download/" . SW_DL_ASSETS[$key] : '';
}
/** Reihenfolge: eingetragene Adresse, Client-Release auf GitHub, lokales Paket unter /stream/downloads/. */
function sw_dl_url(string $key): string {
    $t = sw_dl_targets();
    if (!isset($t[$key])) return '';
    $u = trim((string) get_option('sw_dl_' . $key, ''));
    if ($u !== '') return $u;
    $g = sw_dl_github($key);
    return $g !== '' ? $g : sw_dl_lokal($key);
}

/**
 * Links auf /stream/downloads/ signieren: Der Hetzner-Cache (sw-streamcache, nginx secure_link) gibt die
 * Dateien nur mit ?e=<Ablauf>&s=<base64url(md5(e + Pfad + " " + Geheimnis))> heraus. Geheimnis = Option
 * sw_dl_secret (gleich ~/sw-streamcache/dl-secret auf Hetzner). 7 Tage gültig, weil nginx jedes 1-MB-Stück
 * eines laufenden Downloads neu prüft.
 */
function sw_dl_sign(string $url): string {
    $secret = (string) get_option('sw_dl_secret', '');
    $path = (string) wp_parse_url($url, PHP_URL_PATH);
    if ($secret === '' || strpos($path, '/stream/downloads/') !== 0) return $url;
    $e = time() + 7 * DAY_IN_SECONDS;
    $s = rtrim(strtr(base64_encode(md5($e . $path . ' ' . $secret, true)), '+/', '-_'), '=');
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'e=' . $e . '&s=' . $s;
}

/**
 * Client-Version aus einer Quelle (für Startseite, Login-Fenster „Aktuelles“ usw.): Ordner des Windows-Downloads
 * (…/downloads/1.1/…), sonst „Silberwacht 1.1“ in Info/Hinweis. '' = unbekannt.
 */
function sw_client_version(): string {
    if (preg_match('~/downloads/(\d+(?:\.\d+)+)/~', sw_dl_url('win') ?: sw_dl_url('mac'), $m)) return $m[1];
    foreach (['sw_dl_info_win', 'sw_dl_note'] as $o) {
        if (preg_match('/Silberwacht (\d+(?:\.\d+)+)/u', (string) get_option($o, ''), $m)) return $m[1];
    }
    return '';
}

/**
 * Silberwacht-Version (Server, Website und Client zusammen), festgelegt über das Arbeitsbrett (features/aufgaben.php,
 * werkzeuge/version.py, Option sw_version). Ohne festgelegte Version: die Nummer des Client-Pakets wie bisher.
 */
function sw_silberwacht_version(): string {
    // Einzige Quelle ist die Datei VERSION im Projektstamm (compose bindet sie als /VERSION ein); Website, Spielserver und Charakterauswahl lesen alle sie.
    // Fehlt die Datei (Altbestand), gilt wie früher die Option sw_version, zuletzt die Nummer des Client-Pakets.
    static $datei = null;
    if ($datei === null) {
        $t = is_readable('/VERSION') ? trim((string) @file_get_contents('/VERSION')) : '';
        $datei = preg_match('/^\d+(?:\.\d+)+$/', $t) ? $t : '';
    }
    if ($datei !== '') return $datei;
    $v = (string) get_option('sw_version', '');
    return $v !== '' ? $v : sw_client_version();
}

// Kopfzeile der Startseite („… · Silberwacht {version}“ im Seiteninhalt, auch alte feste Nummern): die Silberwacht-Version
add_filter('render_block_core/paragraph', function ($html, $block) {
    if (is_admin() || strpos((string) ($block['attrs']['className'] ?? ''), 'sw-kicker') === false || strpos($html, 'Silberwacht ') === false) return $html;
    $v = sw_silberwacht_version();
    return $v === '' ? $html : (string) preg_replace('/Silberwacht (?:\d+(?:\.\d+)+|\{version\})/u', 'Silberwacht ' . $v, $html, 1);
}, 10, 2);

/* --- Download-Endpunkt: /?sw_dl=win  → Login prüfen, dann zur Gameyfin-URL --- */
add_action('init', function () {
    $key = isset($_GET['sw_dl']) ? preg_replace('/[^a-z]/', '', (string) $_GET['sw_dl']) : '';
    if ($key === '') return;
    if (!array_key_exists($key, sw_dl_targets())) { status_header(404); exit; }
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(home_url('/client/'))); exit;
    }
    $url = sw_dl_url($key);
    if ($url === '') { status_header(404); wp_die('Dieser Download ist noch nicht verfügbar.'); }
    nocache_headers();
    wp_redirect(sw_dl_sign($url), 302, 'SW'); // signierter Link zum Hetzner-Cache, kein wp_safe_redirect
    exit;
}, 5);

/* --- Shortcode [sw_download] --- */
add_shortcode('sw_download', function () {
    $realm = function_exists('sw_site_realm') ? sw_site_realm() : ($_SERVER['HTTP_HOST'] ?? 'localhost');

    if (!is_user_logged_in()) {
        return '<div class="sw-dl sw-dl-locked"><p>Der Client-Download steht nur angemeldeten Spielern offen.</p>'
            . '<p><a class="sw-btn" href="' . esc_url(wp_login_url(home_url('/client/'))) . '">Anmelden</a>'
            . (get_option('users_can_register') ? ' <a class="sw-btn sw-btn-ghost" href="' . esc_url(wp_registration_url()) . '">Kostenlos registrieren</a>' : '')
            . '</p></div>';
    }

    $note = trim((string) get_option('sw_dl_note', ''));
    $cards = '';
    foreach (sw_dl_targets() as $key => [$label, , $desc]) {
        $has = sw_dl_url($key) !== '';
        $btn = $has
            ? '<a class="sw-btn" href="' . esc_url(home_url('/?sw_dl=' . $key)) . '" rel="nofollow">Herunterladen</a>'
            : '<span class="sw-btn sw-btn-disabled" aria-disabled="true">Bald verfügbar</span>';
        $info = trim((string) get_option('sw_dl_info_' . $key, ''));
        $sha  = trim((string) get_option('sw_dl_sha_' . $key, ''));
        $cards .= '<div class="sw-dl-card"><h3>' . esc_html($label) . '</h3>'
            . '<p>' . esc_html($desc) . '</p>'
            . ($info !== '' ? '<p class="sw-dl-info">' . esc_html($info) . '</p>' : '')
            . $btn
            . ($sha !== '' && $has ? '<p class="sw-dl-sha" title="SHA-256-Prüfsumme">SHA-256: <code>' . esc_html($sha) . '</code></p>' : '')
            . '</div>';
    }

    $realmbox = function_exists('do_shortcode') ? do_shortcode('[sw_realmlist]') : '';

    return '<div class="sw-dl">'
        . ($note !== '' ? '<p class="sw-dl-note">' . esc_html($note) . '</p>' : '')
        . '<div class="sw-dl-grid">' . $cards . '</div>'
        . '<div class="sw-dl-connect"><h3>So geht es los</h3>'
        . '<ol><li>Client herunterladen und entpacken – rund 1 GB, die genaue Größe steht oben bei deinem System.</li>'
        . '<li>Starten und mit deinem Website-Konto anmelden. Der Realm ist schon eingetragen.</li>'
        . '<li>Die übrigen Spieldaten lädt der Client beim Spielen nach und behält sie. Vor dem Betreten der Welt lädt er die Umgebung deines Charakters – „Welt betreten“ zeigt dann den Ladestand.</li>'
        . '<li>Updates kommen von selbst.</li></ol>'
        . '<p class="sw-dl-hint"><strong>Mac:</strong> Beim ersten Öffnen meldet macOS einen unbekannten Entwickler – dann unter Systemeinstellungen → Datenschutz &amp; Sicherheit „Dennoch öffnen“.</p>'
        . '<p class="sw-dl-hint"><strong>CrossOver / Wine:</strong> Für wow.exe die DLL-Überschreibung „dinput8 = native, builtin“ setzen (beim Linux-Paket macht das Start-Skript).</p>'
        . '<details class="sw-dl-hint"><summary>Realmlist von Hand (älterer Client)</summary>' . $realmbox . '</details>'
        . '</div></div>';
});

/* --- etwas CSS passend zum Theme --- */
add_action('wp_head', function () {
    if (!is_singular()) return;
    echo '<style>
    .sw-dl-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin:1.2rem 0}
    .sw-dl-card{border:1px solid rgba(255,255,255,.14);border-radius:12px;padding:1.1rem 1.2rem;background:rgba(255,255,255,.03)}
    .sw-dl-card h3{margin:0 0 .3rem}
    .sw-dl-card p{opacity:.8;font-size:.92rem;margin:0 0 .9rem}
    .sw-dl-card .sw-dl-info{opacity:1;font-weight:600}
    .sw-dl-card .sw-dl-sha{font-size:.7rem;word-break:break-all;opacity:.6;margin:.7rem 0 0}
    .sw-btn-ghost{background:transparent;border:1px solid currentColor}
    .sw-btn-disabled{opacity:.45;cursor:not-allowed}
    .sw-dl-connect{margin-top:1.4rem;border-top:1px solid rgba(255,255,255,.12);padding-top:1rem}
    .sw-dl-note{opacity:.85}
    </style>';
});

/* --- Seite „Client herunterladen" (/client/) einmalig anlegen --- */
add_action('init', function () {
    if (get_option('sw_dl_page_done')) return;
    if (!get_page_by_path('client')) {
        $id = wp_insert_post([
            'post_title'   => 'Client herunterladen',
            'post_name'    => 'client',
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_content' => '[sw_download]',
        ]);
        // in das Hauptmenü hängen, falls eines existiert
        if ($id && !is_wp_error($id)) {
            $locations = get_nav_menu_locations();
            $menu_id = $locations['primary'] ?? (($m = wp_get_nav_menus()) ? $m[0]->term_id : 0);
            if ($menu_id) {
                wp_update_nav_menu_item($menu_id, 0, [
                    'menu-item-title'     => 'Download',
                    'menu-item-object'    => 'page',
                    'menu-item-object-id' => $id,
                    'menu-item-type'      => 'post_type',
                    'menu-item-status'    => 'publish',
                ]);
            }
        }
    }
    update_option('sw_dl_page_done', 1);
}, 20);

/* --- SW-807: Pflege in der Verwaltung („Client-Download“), REST sw/v1/vw/client-download (die drei Gameyfin-URLs + Hinweis) --- */
function sw_dl_zustand(): array {
    $z = [];
    foreach (sw_dl_targets() as $k => [$label]) $z[] = ['key' => $k, 'label' => $label, 'url' => trim((string) get_option('sw_dl_' . $k, ''))];
    return ['ziele' => $z, 'hinweis' => (string) get_option('sw_dl_note', ''), 'repo' => sw_dl_repo(), 'seite' => home_url('/client/')];
}
// mu-plugins laden alphabetisch: sw-features.php (sw_vw_route) kommt NACH dieser Datei, daher erst bei plugins_loaded
add_action('plugins_loaded', function () {
    if (function_exists('sw_vw_route')) {
        sw_vw_route('client-download', '', 'GET', fn() => sw_dl_zustand());
        sw_vw_route('client-download', 'speichern', 'POST', function (WP_REST_Request $r) {
            $urls = (array) $r->get_param('urls');
            $neu = [];
            foreach (sw_dl_targets() as $k => [$label]) {
                $u = trim((string) ($urls[$k] ?? ''));
                if ($u !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $u)) throw new InvalidArgumentException($label . '-URL: Das ist keine Web-Adresse (http:// oder https://). Nichts gespeichert.');
                $neu['sw_dl_' . $k] = esc_url_raw($u);
            }
            $repo = trim((string) $r->get_param('repo'));
            if ($repo !== '' && !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) throw new InvalidArgumentException('Client-Repo: bitte als besitzer/name angeben. Nichts gespeichert.');
            $neu['sw_dl_repo'] = $repo;
            $neu['sw_dl_note'] = sanitize_text_field((string) $r->get_param('hinweis'));
            foreach ($neu as $o => $v) update_option($o, $v);
            error_log('[client-download] gespeichert von ' . sw_vw_wer($r));
            return sw_dl_zustand() + ['text_meldung' => 'Gespeichert.'];
        });
    }
    if (function_exists('sw_vw_umleiten')) sw_vw_umleiten('sw-download', 'client-download');
}, 20);
