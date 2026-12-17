<?php
/*
 * Plugin Name: SW Website
 * Description: Shortcodes und Kleinigkeiten für die Server-Website: [sw_konto], [sw_status], [sw_realmlist],
 *              /karte-alt/ → alte Playermap (:8090), Anmeldeseite im Server-Design, WooCommerce-Warenkorb nicht im Kopf.
 */
defined('ABSPATH') || exit;

// WP 2FA verlangt das fremde Plugin acore-wp-plugins (TGM-Aktivator) als Pflicht – das Admin-Banner „requires the following plugin: WP 2FA“
// steht dann auf jeder frischen Installation. Zwei-Faktor bleibt freiwillig und lässt sich später nachrüsten; WooCommerce und myCred bleiben Pflicht.
add_action('tgmpa_register', function () {
    if (class_exists('TGM_Plugin_Activation')) unset(TGM_Plugin_Activation::get_instance()->plugins['wp-2fa']);
}, 99);

// ---------------------------------------------------------------- Eigene Adressen auf die des Besuchers umschreiben
// WP_HOME folgt dem Host der Anfrage (wp-config aus init.sh). Was gespeichert oder zwischengespeichert wird – Zeitungs-
// artikel mit Bildern, Transients wie die Gedenkstätte –, trägt aber die Adresse dessen, der es erzeugt hat: von außen
// zeigten Links und Bilder dann auf die LAN-IP, im Heimnetz auf die Domain. Darum werden beim Ausliefern alle eigenen
// Adressen (LAN-IP, öffentlicher Name; auch JSON-maskiert und URL-kodiert) auf die der aktuellen Anfrage umgeschrieben.
// Öffentlicher Name: Umgebung SW_REALM_PUBLIC_ADDRESS oder Option sw_site_hosts (Liste weiterer Hostnamen).

/** Alle Hostnamen, unter denen diese Website erreichbar ist. */
function sw_site_hosts(): array {
    // „web“/„localhost“: interne Aufrufe (Dashboard, Widgets) – löst so eine Anfrage den WP-Cron aus, trägt die
    // dabei erzeugte Zeitung sonst http://web/… (SW-609, Build-Ausgabe 08.12.2026 ohne Bilder).
    $h = [getenv('SW_REALM_ADDRESS') ?: '', getenv('SW_REALM_PUBLIC_ADDRESS') ?: '', 'web', 'localhost'];
    $more = function_exists('get_option') ? get_option('sw_site_hosts', []) : [];
    foreach ((array) $more as $x) $h[] = (string) $x;
    return array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim($x)), $h),
        fn($x) => $x !== '' && preg_match('/^[a-z0-9.-]+$/', $x))));
}

function sw_site_fix_urls($buf) {
    if (!is_string($buf) || $buf === '') return $buf;
    foreach (headers_list() as $hd) {
        if (stripos($hd, 'content-length:') === 0) return $buf; // feste Länge (Downloads) nicht anfassen
        if (stripos($hd, 'content-type:') === 0 && !preg_match('#text/|json|javascript|xml#i', $hd)) return $buf;
    }
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '' || !preg_match('/^[a-z0-9.:\[\]-]+$/', $host)) return $buf;
    return sw_site_urls_umschreiben($buf, is_ssl() ? 'https' : 'http', $host, sw_site_hosts());
}

/**
 * Eigene Adressen (Hostnamen aus $hosts, auch JSON-maskiert und URL-kodiert) auf die der Anfrage umschreiben ($schema://$hostPort).
 * Ohne Port in der alten Adresse oder mit dem Port der Anfrage: ganze Adresse der Anfrage (kein doppelter Port, z. B. http://127.0.0.1:18080
 * bei Aufruf über 172.22.3.47:18080). Mit anderem Port (Dienste wie :8090): nur der Host wird getauscht, der Port der alten Adresse bleibt.
 */
function sw_site_urls_umschreiben(string $buf, string $schema, string $hostPort, array $hosts): string {
    if ($hosts === []) return $buf;
    preg_match('/^(.*?)(?::(\d+))?$/', $hostPort, $m);
    $nurHost = $m[1] !== '' ? $m[1] : $hostPort;
    $port = $m[2] ?? '';
    $alt = implode('|', array_map(fn($h) => preg_quote($h, '#'), $hosts));
    $neu = function (string $p) use ($schema, $hostPort, $nurHost, $port): string {
        return $p === '' || $p === $port ? $schema . '://' . $hostPort : $schema . '://' . $nurHost . ':' . $p;
    };
    $buf = preg_replace_callback('#https?://(?:' . $alt . ')(?::(\d+))?(?![\w.-])#i', fn($x) => $neu($x[1] ?? ''), $buf);
    $buf = preg_replace_callback('#https?:\\\\/\\\\/(?:' . $alt . ')(?::(\d+))?(?![\w.-])#i', fn($x) => str_replace('/', '\\/', $neu($x[1] ?? '')), $buf);
    return preg_replace_callback('#https?%3A%2F%2F(?:' . $alt . ')(?:%3A(\d+))?(?![\w.-])#i', fn($x) => rawurlencode($neu($x[1] ?? '')), $buf);
}

if (PHP_SAPI !== 'cli' && !(defined('DOING_CRON') && DOING_CRON) && !empty($_SERVER['HTTP_HOST'])) {
    ob_start('sw_site_fix_urls');
}

/** Host der aktuellen Anfrage ohne Port (für Links auf andere Dienste von sw-web). */
function sw_site_host(): string {
    $host = $_SERVER['HTTP_HOST'] ?? parse_url(home_url(), PHP_URL_HOST) ?? 'localhost';
    if (preg_match('/^\[[^\]]+\]/', $host, $m)) {
        return $m[0]; // IPv6
    }
    return preg_replace('/:\d+$/', '', $host);
}

/** Adresse für set realmlist: SW_REALM_ADDRESS (LAN), sonst der Host der Website. Wird die Seite über einen
 *  öffentlichen Namen aufgerufen (z. B. die öffentliche Domain über einen Tunnel), gilt dieser Name auch fürs Spiel. */
function sw_site_realm(): string {
    $r = getenv('SW_REALM_ADDRESS');
    $host = sw_site_host();
    $privat = '/^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|\[)/';
    if ($r !== false && $r !== '' && $host !== $r && !preg_match($privat, $host)) {
        return $host;
    }
    return ($r !== false && $r !== '') ? $r : $host;
}

// /karte/ ist die neue Weltkarte (sw-livemap.php); /karte-alt/ → alte Playermap auf Port 8090 desselben Hosts
add_action('init', function () {
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/');
    if ($path === '/karte-alt') {
        // Port 8090 geht nur im Heimnetz durch; über den öffentlichen Namen gibt es nur die neue Karte
        if (!preg_match('/^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|\[)/', sw_site_host())) {
            wp_redirect(home_url('/karte/'), 302, 'SW');
            exit;
        }
        $scheme = is_ssl() ? 'https' : 'http';
        wp_redirect($scheme . '://' . sw_site_host() . ':' . (getenv('SW_MAP_PORT') ?: '8090') . '/', 302, 'SW');
        exit;
    }
}, 1);

add_shortcode('sw_konto', function () {
    if (is_user_logged_in()) {
        // Kompakt: Ruhm-Stand (Münze per CSS, weil wochenaufgaben.js den Text austauscht) und ein Namensmenü
        $u = wp_get_current_user();
        $links = [['Meine Charaktere', home_url('/meine-charaktere/')]];
        if (function_exists('sw_sw_on') && sw_sw_on('dashboard')) array_unshift($links, ['Mein Silberwacht', home_url('/mein-silberwacht/')]);
        if (function_exists('sw_sw_on')) {
            if (sw_sw_on('postfach')) $links[] = ['Post & Auktionen', home_url('/postfach/')];
            if (sw_sw_on('spielstatistik')) $links[] = ['Meine Statistik', home_url('/meine-statistik/')];
            if (sw_sw_on('wochenaufgaben')) $links[] = ['Wochenaufgaben', home_url('/wochenaufgaben/')];
            if (sw_sw_on('abzeichen')) $links[] = ['Meine Abzeichen', home_url('/abzeichen/')];
            if (sw_sw_on('aufgaben')) $links[] = ['Meine Meldungen', home_url('/meine-meldungen/')];   // features/aufgaben.php
        }
        $links = (array) apply_filters('sw_konto_links', $links);   // z. B. „Taverne (3 neu)“ (features/taverne-web.php)
        $links[] = ['Ruhm-Verlauf', admin_url('admin.php?page=mycred_default-history')];
        $menu = '';
        foreach ($links as [$l, $h]) $menu .= '<a href="' . esc_url($h) . '">' . esc_html($l) . '</a>';
        // Ersatz für die ausgeblendete WordPress-Leiste: Verwaltung nur für Redaktion/Admins
        $adm = [];
        $qid = get_queried_object_id();
        if ($qid && is_singular() && current_user_can('edit_post', $qid)) $adm[] = ['Diese Seite bearbeiten', get_edit_post_link($qid, 'raw')];
        if (current_user_can('manage_options')) $adm[] = ['Schalter', home_url('/verwaltung/schalter')];
        if (current_user_can('manage_options')) $adm[] = ['Website-Pflege', admin_url('admin.php?page=sw-werkzeuge')];
        // Admins: die Verwaltung (Dashboard), nicht wp-admin; Redaktion ohne Admin-Rechte schreibt weiter in wp-admin
        if (current_user_can('manage_options')) $adm[] = ['Verwaltung', home_url('/verwaltung/')];
        elseif (current_user_can('edit_posts')) $adm[] = ['Verwaltung', admin_url()];
        $adm = (array) apply_filters('sw_konto_verwaltung', $adm); // z. B. „Arbeitsbrett“ für GMs (features/aufgaben.php)
        if ($adm) {
            $menu .= '<span class="sw-acct-sep">Verwaltung</span>';
            foreach ($adm as [$l, $h]) if ($h) $menu .= '<a href="' . esc_url($h) . '">' . esc_html($l) . '</a>';
        }
        return '<nav class="sw-account" aria-label="Konto">'
            . (function_exists('sw_balance_html') && sw_balance_html() !== ''
                ? '<a class="sw-ruhm-chip" href="' . esc_url(home_url('/shop/')) . '" title="Dein Ruhm – zum Shop">' . sw_balance_html() . '</a>' : '')
            . '<details class="sw-acct"><summary><span class="sw-acct-av" aria-hidden="true">' . esc_html(mb_strtoupper(mb_substr($u->display_name ?: $u->user_login, 0, 1)))
            . (($neu = (int) apply_filters('sw_konto_neu', 0)) > 0 ? '<i class="sw-acct-neu" title="' . esc_attr($neu . ' Neues für dich') . '">' . ($neu > 9 ? '9+' : $neu) . '</i>' : '') . '</span>'
            . '<span class="sw-acct-name">' . esc_html($u->display_name ?: $u->user_login) . '</span></summary>'
            . '<div class="sw-acct-menu">' . $menu . '<a class="sw-acct-out" href="' . esc_url(wp_logout_url(home_url('/'))) . '">Abmelden</a></div></details></nav>';
    }
    $out = '<nav class="sw-account" aria-label="Konto"><a href="' . esc_url(wp_login_url()) . '">Anmelden</a>';
    if (get_option('users_can_register')) {
        $out .= '<a href="' . esc_url(wp_registration_url()) . '" class="sw-btn">Registrieren</a>';
    }
    return $out . '</nav>';
});

// WordPress-Werkzeugleiste auf der Website aus (für alle, auch Admins) – im Adminbereich bleibt sie.
// Die Admin-Links stehen stattdessen im Namensmenü oben rechts.
add_filter('show_admin_bar', '__return_false', 100);

/** Serverstatus: Worldserver per TCP, Spieler/Bots aus der DB. 60 s zwischengespeichert. */
function sw_site_status(): array {
    $cached = get_transient('sw_status');
    if (is_array($cached)) {
        return $cached;
    }
    $s = ['online' => false, 'players' => null, 'bots' => null];
    $fp = @fsockopen(getenv('SW_WORLD_HOST') ?: 'world', (int) (getenv('SW_WORLD_PORT') ?: 8085), $errno, $errstr, 1.5);
    if ($fp) {
        $s['online'] = true;
        fclose($fp);
    }
    if ($s['online']) {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @mysqli_connect(getenv('WORDPRESS_DB_HOST'), getenv('WORDPRESS_DB_USER'), function_exists('sw_db_passwort') ? sw_db_passwort() : getenv('WORDPRESS_DB_PASSWORD'));
        if ($db) {
            // Bots der Playerbots-Mod spielen auf Accounts RNDBOT*, echte Spieler (inkl. ihrer Altbots) ohne AH-Bot und Testkonten (SW-305)
            $res = @mysqli_query($db, "SELECT SUM(" . sw_echt_sql() . "), SUM(a.username LIKE 'RNDBOT%')
                FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account WHERE c.online = 1
                  AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$'");   // Nachtspuk-Geister (e2e) zählen nicht
            if ($res && ($row = mysqli_fetch_row($res))) {
                $s['players'] = (int) $row[0];
                $s['bots'] = (int) $row[1];
            }
            mysqli_close($db);
        }
    }
    set_transient('sw_status', $s, 60);
    return $s;
}

add_shortcode('sw_status', function () {
    $s = sw_site_status();
    if (!$s['online']) {
        return '<p class="sw-status"><span><span class="sw-dot"></span>Server offline</span></p>';
    }
    $out = '<p class="sw-status is-online"><span><span class="sw-dot"></span>Server online</span>';
    if ($s['players'] !== null) {
        // „0 Spieler“ schreckt Neue ab (nachts fast immer so) – echte Spieler nur zeigen, wenn welche da sind
        if ($s['players'] > 0) $out .= '<span>' . esc_html(number_format_i18n($s['players'])) . ' ' . 'Spieler</span>';
        $out .= '<span>' . esc_html(number_format_i18n($s['bots'])) . ' Bots unterwegs</span>';
    }
    return $out . '</p>';
});

/** Fußzeile: kurzer Text zum Server, mit dem aktuellen Zeitalter (features/_widgets.php: sw_wg_phase). */
add_shortcode('sw_fuss_text', function () {
    $ph = function_exists('sw_wg_phase') ? sw_wg_phase() : [];
    $era = (string) ($ph['era'] ?? '');
    $max = (int) ($ph['max'] ?? 0);
    $jetzt = $era !== '' ? ' Gerade: <strong>' . esc_html($era) . '</strong>' . ($max ? ', bis Stufe ' . $max : '') . '.' : '';
    return '<p class="has-small-font-size sw-fuss-text">Deutscher World-of-Warcraft-Server (3.3.5a) mit Spieler-Bots und KI-Begleitern. '
        . 'Die Welt zieht Zeitalter für Zeitalter weiter.' . $jetzt . '</p>';
});

add_shortcode('sw_realm', fn() => esc_html(sw_site_realm()));   // nur die Adresse, für Fließtext

add_shortcode('sw_realmlist', function () {
    $line = 'set realmlist ' . sw_site_realm();
    // Kein Inline-JS: WordPress macht aus Anführungszeichen typografische und zerstört das Attribut
    add_action('wp_footer', 'sw_site_copy_script');
    return '<div class="sw-realmlist"><code>' . esc_html($line) . '</code>'
        . '<button type="button" class="sw-copy">Kopieren</button></div>';
});

function sw_site_copy_script() {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    echo "<script>document.addEventListener('click',function(e){var b=e.target.closest('.sw-copy');if(!b)return;"
       . "var t=b.previousElementSibling.textContent;var ok=function(){b.textContent='Kopiert';setTimeout(function(){b.textContent='Kopieren'},2000)};"
       . "if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(ok)}else{var a=document.createElement('textarea');"
       . "a.value=t;document.body.appendChild(a);a.select();document.execCommand('copy');a.remove();ok()}});</script>";
}

// WooCommerce hängt Warenkorb und Konto-Symbol an die Navigation – die Seite hat eigene Konto-Links
add_filter('hooked_block_types', function ($hooked, $position, $anchor) {
    return array_values(array_diff($hooked, ['woocommerce/mini-cart', 'woocommerce/customer-account']));
}, 99, 3);

// Anmelde-/Registrierungsseite im Server-Design statt WordPress-Logo
add_filter('login_headerurl', fn() => home_url('/'));
add_filter('login_headertext', fn() => get_bloginfo('name'));
add_action('login_head', function () { // nach login.css, sonst gewinnt WordPress
    $font = esc_url(get_theme_file_uri('assets/fonts/Vollkorn-VariableFont_wght-latin.woff2'));
    echo "<style>
#reg_passmail{display:none}
@font-face{font-family:Vollkorn;src:url('$font') format('woff2');font-weight:400 700}
body.login{background:radial-gradient(ellipse 80% 60% at 50% 0%,rgba(226,176,74,.16),transparent 70%),#14110e;color:#cdbfa4}
.login h1 a{background:none!important;width:auto!important;height:auto!important;text-indent:0!important;font:700 2rem/1.2 Vollkorn,Georgia,serif;color:#e2b04a!important;text-decoration:none}
.login form{background:#1c1813;border:1px solid #f1e6cf22;border-radius:6px;box-shadow:none}
.login label,.login form .indicator-hint,.login .message,.login #reg_passmail{color:#cdbfa4}
.login input[type=text],.login input[type=email],.login input[type=password]{background:#14110e;border-color:#f1e6cf33;color:#f1e6cf}
.login input:focus{border-color:#e2b04a;box-shadow:0 0 0 1px #e2b04a}
.wp-core-ui .button-primary{background:#e2b04a;border-color:#e2b04a;color:#14110e;font-weight:600}
.wp-core-ui .button-primary:hover,.wp-core-ui .button-primary:focus{background:#f1e6cf;border-color:#f1e6cf;color:#14110e}
.login #nav a,.login #backtoblog a,.login .privacy-policy-page-link a{color:#cdbfa4}
.login #nav a:hover,.login #backtoblog a:hover{color:#e2b04a}
.login .message,.login .notice,.login #login_error{background:#1c1813;color:#f1e6cf;border-left-color:#e2b04a}
.login .language-switcher{display:none}
.wp-core-ui .button-secondary,.login .button.wp-hide-pw{color:#e2b04a}
</style>";
}, 99);

// Namensmenü im Kopf: schließt bei Klick daneben und mit Escape
add_action('wp_footer', function () {
    if (!is_user_logged_in()) return;
    echo "<script>(function(){function c(e){document.querySelectorAll('details.sw-acct[open]').forEach(function(d){if(!e||!d.contains(e.target))d.removeAttribute('open');});}"
        . "document.addEventListener('click',c);document.addEventListener('keydown',function(e){if(e.key==='Escape')c();});})();</script>";
}, 50);

// Kopfmenü: Fährt die Maus auf ein Menü, schließen andere, die per Pfeil oder Tastatur offen geblieben sind
add_action('wp_footer', function () {
    echo "<script>(function(){var q='.sw-header .wp-block-navigation__container > .has-child';document.querySelectorAll(q).forEach(function(li){"
        . "li.addEventListener('mouseenter',function(){document.querySelectorAll(q).forEach(function(o){if(o===li)return;"
        . "var t=o.querySelector('.wp-block-navigation-submenu__toggle');if(t&&t.getAttribute('aria-expanded')==='true')t.setAttribute('aria-expanded','false');"
        . "if(o.contains(document.activeElement))document.activeElement.blur();});});});})();</script>";
}, 51);

// Standardkategorie „Uncategorized“ heißt „Ankündigung“ (stand sonst unter jeder Neuigkeit) – einmalig, eigene Namen bleiben
// (Stufe 2: auch die kurz verwendete Mehrzahl „Ankündigungen“ wird zur Einzahl)
add_action('init', function () {
    if ((int) get_option('sw_kat_ankuendigung') >= 2) return;
    $id = (int) get_option('default_category', 1);
    $t = $id ? get_term($id, 'category') : null;
    if ($t instanceof WP_Term && in_array($t->slug, ['uncategorized', 'unkategorisiert', 'allgemein', 'ankuendigungen'], true)) {
        wp_update_term($id, 'category', ['name' => 'Ankündigung', 'slug' => 'ankuendigung']);
    }
    update_option('sw_kat_ankuendigung', 2, true);
});

// Neuigkeiten (/neuigkeiten/ = Beitragsseite) nur für Mitteilungen der Serverleitung:
// Ausgaben des Azeroth-Kuriers (Kategorie tageszeitung) stehen schon auf /zeitung/.
add_action('pre_get_posts', function ($q) {
    if (is_admin() || !$q->is_main_query() || !$q->is_home()) return;
    $kat = get_category_by_slug('tageszeitung');
    if ($kat) $q->set('category__not_in', [(int) $kat->term_id]);
});

// ---------------------------------------------------------------- Kontennamen nicht verraten
// WordPress-Benutzernamen sind hier die Namen der Spielkonten (Login im Spiel!). Gäste bekommen sie weder über die
// REST-API (/wp-json/wp/v2/users), noch über Autor-Archive (/?author=1 → /author/<name>/), noch über die Sitemap.
add_filter('rest_endpoints', function ($e) {
    if (current_user_can('edit_posts')) return $e;   // Redakteure brauchen die Liste im Editor
    foreach (array_keys($e) as $route) if (preg_match('#^/wp/v2/users(?:/|$)#', $route) && $route !== '/wp/v2/users/me') unset($e[$route]);
    return $e;
});
add_filter('wp_sitemaps_add_provider', fn($p, $name) => $name === 'users' ? false : $p, 10, 2);
add_action('template_redirect', function () {
    if ((is_author() || isset($_GET['author'])) && !current_user_can('list_users')) {
        wp_safe_redirect(home_url('/'), 301);
        exit;
    }
}, 0);
// oEmbed-Daten nennen sonst den Autor samt Link aufs Autor-Archiv
add_filter('oembed_response_data', function ($d) { unset($d['author_name'], $d['author_url']); return $d; });
