<?php
/*
 * Plugin Name: SW Apps hinter dem Website-Login
 * Description: Die KI-Begleiter (mod-pbc-Weboberfläche, /begleiter/) und das Admin-Dashboard (/verwaltung/) laufen unter
 *              der Website-Adresse – auch von außen über die öffentliche Domain. Caddy (dienste/web/Caddyfile) fragt vor
 *              jeder Anfrage per forward_auth bei /?sw_gate=begleiter|verwaltung nach, ob sie durchdarf:
 *              - begleiter: angemeldet, und ein mitgeschickter mod-pbc-Token gehört zum eigenen Spielkonto
 *                (mod-pbc verschlüsselt Tokens mit AES-CBC ohne Prüfsumme – wer einen gültigen Token hat, kann daraus
 *                einen für ein fremdes Konto machen; diese Prüfung fängt das ab),
 *              - verwaltung: angemeldet als Website-Administrator (das Dashboard hat zusätzlich seinen eigenen Login),
 *              - wartung: im Wartungsmodus (dienste/web/wartung/modus.json) nur Admins und GMs, sonst zur Wartungsseite.
 *              /begleiter-login/ stellt dem angemeldeten Nutzer einen mod-pbc-Token aus (statt Einmalpasswort aus
 *              ".chars web") und legt ihn dort ab, wo die Weboberfläche ihn sucht.
 */
defined('ABSPATH') || exit;

const SW_APPS_PBC_KEY = '/etc/sw/pbc-http.key';        // init.sh kopiert ihn aus dem pbc-Volume (lesbar für www-data)
const SW_APPS_PBC_TOKEN_LIFETIME = 365 * 24 * 3600;     // wie TOKEN_LIFETIME_SEC in mod-pbc (pbc_http_auth.cpp)

function sw_apps_pbc_key(): string {
    static $key = null;
    if ($key === null) $key = is_readable(SW_APPS_PBC_KEY) ? trim((string) file_get_contents(SW_APPS_PBC_KEY)) : '';
    return $key;
}

// Token wie mod-pbc CreateToken: base64url(IV ‖ AES-256-CBC(SHA256(Schlüssel), [Konto:4 LE][0:4][Zeit:8 LE]))
function sw_apps_pbc_mint(int $account): string {
    $key = sw_apps_pbc_key();
    if ($key === '' || $account <= 0) return '';
    $iv = random_bytes(16);
    $ct = openssl_encrypt(pack('V', $account) . pack('V', 0) . pack('P', time()), 'aes-256-cbc', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv);
    return $ct === false ? '' : rtrim(strtr(base64_encode($iv . $ct), '+/', '-_'), '=');
}

// Konto-ID aus einem Token (0 = ungültig/abgelaufen), wie ValidateTokenImpl in mod-pbc
function sw_apps_pbc_account(string $token): int {
    $key = sw_apps_pbc_key();
    if ($key === '' || !preg_match('/^[A-Za-z0-9_-]{43,}$/', $token)) return 0;
    $raw = base64_decode(strtr($token, '-_', '+/'), true);
    if ($raw === false || strlen($raw) < 32) return 0;
    $pt = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', hash('sha256', $key, true), OPENSSL_RAW_DATA, substr($raw, 0, 16));
    if ($pt === false || strlen($pt) < 16) return 0;
    $account = unpack('V', substr($pt, 0, 4))[1];
    $time = unpack('q', substr($pt, 8, 8))[1];  // Maschinen-Byteorder = LE wie in mod-pbc
    return $time + SW_APPS_PBC_TOKEN_LIFETIME < time() ? 0 : (int) $account;
}

// Spielkonto zum Website-Nutzer (acore-cms: gleicher Name)
function sw_apps_game_account(int $user_id): int {
    $user = get_userdata($user_id);
    if (!$user || !function_exists('sw_lm_connect')) return 0;
    $db = sw_lm_connect();
    if (!$db) return 0;
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, strtoupper($user->user_login));
    $row = sw_lm_rows($db, "SELECT id FROM {$n['auth']}.account WHERE username = '$login'")[0] ?? null;
    mysqli_close($db);
    return $row ? (int) $row['id'] : 0;
}

function sw_apps_page(string $title, string $html, int $status = 200): void {
    status_header($status);
    header('Content-Type: text/html; charset=utf-8');
    $home = esc_url(home_url('/'));
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . esc_html($title) . '</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#14110e;color:#e8dcc4;'
        . 'font:16px/1.5 system-ui,sans-serif;padding:16px}main{max-width:32rem;background:#1c1813;border:1px solid #3a3128;border-radius:12px;padding:24px}'
        . 'h1{font:600 1.4rem Georgia,serif;color:#e2b04a;margin:0 0 .5rem}a{color:#e2b04a}</style></head><body><main><h1>' . esc_html($title) . '</h1>'
        . $html . '<p><a href="' . $home . '">Zur Website</a></p></main></body></html>';
    exit;
}

/** GM-Stufe des Spielkontos mit demselben Namen wie das Website-Konto (0 = Spieler); je Anfrage einmal gefragt. */
function sw_apps_gm_level(int $uid): int {
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $u = get_userdata($uid);
    if (!$u || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $cache[$uid] = 0;
    $n = sw_lm_db_names();
    $st = $db->prepare("SELECT MAX(aa.gmlevel) FROM {$n['auth']}.account_access aa JOIN {$n['auth']}.account a ON a.id = aa.id
        WHERE UPPER(a.username) = UPPER(?) AND aa.RealmID IN (-1, 1)");
    $g = 0;
    if ($st) {
        $login = (string) $u->user_login;
        $st->bind_param('s', $login);
        if ($st->execute()) { $st->bind_result($g); $st->fetch(); }
        $st->close();
    }
    $db->close();
    return $cache[$uid] = (int) $g;
}

// ---------------------------------------------------------------- Torwächter für Caddy (forward_auth)
add_action('plugins_loaded', function () {
    $gate = $_GET['sw_gate'] ?? '';
    if ($gate === 'wartung') {
        // Wartungsmodus (Caddy fragt bei jeder Anfrage, solange dienste/web/wartung/modus.json liegt): Website-Admins und
        // GMs (Spielkonto mit GM-Stufe ≥ 1) dürfen durch, alle anderen landen auf der Wartungsseite.
        nocache_headers();
        $uri = (string) ($_SERVER['HTTP_X_FORWARDED_URI'] ?? '/');
        // Werkzeuge mit eigenem Schlüssel (z. B. Arbeitsbrett, features/aufgaben.php) – Caddy reicht die Köpfe der Anfrage durch
        if (apply_filters('sw_wartung_durchlassen', false, $uri)) {
            status_header(200);
            exit;
        }
        $uid = (int) wp_validate_auth_cookie('', 'logged_in');
        if ($uid) {
            wp_set_current_user($uid);
            if (user_can($uid, 'manage_options') || sw_apps_gm_level($uid) >= 1) {
                status_header(200);
                exit;
            }
        }
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
            header('Location: /_wartung/?von=' . rawurlencode($uri), true, 302);
            exit;
        }
        status_header(503);
        header('Retry-After: 60');
        exit;
    }
    if ($gate !== 'begleiter' && $gate !== 'verwaltung') return;
    nocache_headers();
    $prefix = '/' . $gate;
    $uri = (string) ($_SERVER['HTTP_X_FORWARDED_URI'] ?? '/');
    $is_page = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');

    $uid = (int) wp_validate_auth_cookie('', 'logged_in');
    if (!$uid) {
        if ($is_page) {
            wp_redirect(wp_login_url(home_url($prefix . $uri)), 302, 'SW');
            exit;
        }
        status_header(401);
        exit;
    }

    if ($gate === 'verwaltung') {
        if (!user_can($uid, 'manage_options')) {
            if ($is_page) sw_apps_page('Nur für die Spielleitung', '<p>Die Verwaltung können nur Administratoren der Website öffnen.</p>', 403);
            status_header(403);
            exit;
        }
        status_header(200);
        exit;
    }

    // begleiter: Token aus "Authorization: Bearer …" (API) oder "Sec-WebSocket-Protocol: access_token, …" (WebSocket)
    $token = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) $token = $m[1];
    elseif (preg_match('/access_token\s*,\s*([A-Za-z0-9_-]+)/', (string) ($_SERVER['HTTP_SEC_WEBSOCKET_PROTOCOL'] ?? ''), $m)) $token = $m[1];
    if ($token !== '') {
        $account = sw_apps_pbc_account($token);
        if (!$account || $account !== sw_apps_game_account($uid)) {
            status_header(401);
            exit;
        }
    }
    status_header(200);
    exit;
}, 0);

// ---------------------------------------------------------------- Anmeldung der KI-Begleiter per Website-Konto
add_action('init', function () {
    $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path !== '/begleiter-login') return;
    nocache_headers();
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(home_url('/begleiter-login/')));
        exit;
    }
    $account = sw_apps_game_account(get_current_user_id());
    if (!$account) {
        sw_apps_page('KI-Begleiter', '<p>Zu deinem Website-Konto gibt es noch kein Spielkonto. Melde dich einmal mit diesem Namen im Spiel an.</p>', 404);
    }
    $token = sw_apps_pbc_mint($account);
    if ($token === '') {
        sw_apps_page('KI-Begleiter', '<p>Die Begleiter-Oberfläche ist gerade nicht eingerichtet. Bitte sag der Spielleitung Bescheid.</p>', 503);
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>KI-Begleiter</title></head><body><script>'
        . 'try{localStorage.setItem("pbc_accounts_v2","[]");localStorage.setItem("pbc_active_account",' . wp_json_encode($token) . ');}catch(e){}'
        . 'location.replace("/begleiter/");</script></body></html>';
    exit;
}, 0);

// ---------------------------------------------------------------- Im Spielerbereich (wp-admin) eingebettet
const SW_APPS_PAGES = [
    'sw-begleiter' => ['KI-Begleiter', '/begleiter/', 'read', 'dashicons-groups', '3.1'],
    'sw-verwaltung' => ['Server-Verwaltung', '/verwaltung/', 'manage_options', 'dashicons-shield', '3.2'],
];

add_action('admin_menu', function () {
    foreach (SW_APPS_PAGES as $slug => [$title, $path, $cap, $icon, $pos]) {
        add_menu_page($title, $title, $cap, $slug, function () use ($title, $path) {
            echo '<div class="sw-apps-wrap"><div class="sw-apps-bar"><h1>' . esc_html($title) . '</h1>'
                . '<a href="' . esc_url($path) . '" target="_blank" rel="noopener">Im eigenen Fenster öffnen ↗</a></div>'
                . '<iframe class="sw-apps-frame" src="' . esc_url($path) . '" title="' . esc_attr($title) . '" allow="clipboard-write"></iframe></div>';
        }, $icon, $pos);
    }
});

// Die eingebettete Oberfläche füllt den Platz neben dem Menü (ohne Fußzeile, ohne Seitenränder)
add_action('admin_head', function () {
    $screen = get_current_screen();
    if (!$screen || !in_array(substr($screen->id, strlen('toplevel_page_')), array_keys(SW_APPS_PAGES), true)) return;
    echo '<style>
#wpbody-content{padding-bottom:0}#wpfooter{display:none}
.sw-apps-wrap{margin-left:-20px;display:flex;flex-direction:column;height:calc(100vh - 32px)}
.sw-apps-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 20px}
.sw-apps-bar h1{margin:0;padding:0;font-size:1.4rem}
.sw-apps-frame{flex:1;width:100%;border:0;border-top:1px solid #3a3128;background:#14110e}
@media (max-width:782px){.sw-apps-wrap{margin-left:-10px;height:calc(100vh - 46px)}.sw-apps-bar{padding:8px 10px}}
</style>';
});

// Links in der Werkzeugleiste (auch auf der Website)
add_action('admin_bar_menu', function ($bar) {
    if (!is_user_logged_in()) return;
    foreach (SW_APPS_PAGES as $slug => [$title, , $cap]) {
        if (current_user_can($cap)) {
            $bar->add_node(['id' => $slug, 'title' => $title, 'href' => admin_url('admin.php?page=' . $slug), 'parent' => 'top-secondary']);
        }
    }
}, 1001);
