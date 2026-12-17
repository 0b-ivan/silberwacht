<?php
// Block-Themes laden die style.css eines Child-Themes nicht von selbst.
add_action('wp_enqueue_scripts', function () {
    // Version = Änderungszeit der Datei, sonst zeigt der Browser nach Änderungen alte Stile
    wp_enqueue_style('sw-style', get_stylesheet_uri(), [], (string) filemtime(get_stylesheet_directory() . '/style.css'));
}, 20);
add_action('after_setup_theme', function () {
    add_editor_style('style.css');
});

// Nachttest 19.11. (K11): Unter Beiträgen stand „Verfasst von in Tageszeitung“ (Autor ohne Anzeigenamen) bzw. „Verfasst von admin“.
// Beiträge schreibt die Redaktion – Autorname nie leer und nie der Kontoname.
add_filter('render_block_core/post-author-name', function ($html) {
    if (get_post_type() !== 'post') return $html;
    $blatt = strpos((string) get_post_field('post_name', get_the_ID()), 'azeroth-build-') === 0 ? 'Redaktion des Azeroth-Build' : 'Redaktion des Azeroth-Kuriers';   // der Build ist ein eigenes Blatt (sw-build.php: post_name azeroth-build-…)
    return '<div class="wp-block-post-author-name">' . $blatt . '</div>';
});

// Nachttest 19.11. (K3/K4): keine Abrufe bei s.w.org für Emoji, keine WooCommerce-Herkunfts-Cookies (sbjs_*) für Gäste
remove_action('wp_head', 'print_emoji_detection_script', 7);
remove_action('wp_print_styles', 'print_emoji_styles');
remove_action('admin_print_scripts', 'print_emoji_detection_script');
remove_action('admin_print_styles', 'print_emoji_styles');
add_filter('emoji_svg_url', '__return_false');
add_filter('pre_option_woocommerce_feature_order_attribution_enabled', fn() => 'no');

// 21.11.2026: Mobiles Menü schloss sich beim Antippen eines Links, bevor der Link griff (der Tipp landete auf der Seite dahinter).
// Ursache: Safari und Touch-Browser fokussieren angetippte Links nicht. Der Fokus verlässt den Schließen-Knopf ohne Ziel
// (relatedTarget null), und handleMenuFocusout am Overlay schließt das Menü. Schließen geht weiter per ✕ und Esc.
add_filter('render_block_core/navigation', function ($html) {
    return preg_replace(
        '/(<div class="wp-block-navigation__responsive-container[^>]*?)\s*data-wp-on--focusout="actions\.handleMenuFocusout"/s',
        '$1', $html, 1);
});

// ---------------------------------------------------------------- Zeitalter-Optik (SW-253)
// Farben und Wappen folgen dem laufenden Zeitalter (Körperklasse aus features/_widgets.php, Paletten in style.css).
// ?sw_za=tbc zeigt testweise ein anderes Zeitalter (nur Optik, ändert nichts am Server).
function sw_zeitalter_slug(): string {
    static $slug = null;
    if ($slug !== null) return $slug;
    $alle = [1 => 'classic', 2 => 'tbc', 3 => 'wotlk'];
    $vorschau = isset($_GET['sw_za']) ? sanitize_key((string) $_GET['sw_za']) : '';
    if (in_array($vorschau, $alle, true)) return $slug = $vorschau;
    $stand = function_exists('sw_gs_stand') ? (string) (sw_gs_stand()['slug'] ?? '') : '';
    return $slug = in_array($stand, $alle, true) ? $stand : 'classic';
}
function sw_zeitalter_farbe(): string {
    return ['classic' => '#14110E', 'tbc' => '#110C16', 'wotlk' => '#0B111D'][sw_zeitalter_slug()];
}
function sw_wappen_url(string $datei): string {
    $pfad = get_stylesheet_directory() . '/assets/wappen/' . $datei;
    return get_stylesheet_directory_uri() . '/assets/wappen/' . $datei . '?ver=' . (is_file($pfad) ? filemtime($pfad) : '1');
}
// Wappen im Kopf und auf der Startseite als CSS-Variable (Pfad mit Versionsstempel)
add_action('wp_head', function () {
    $z = sw_zeitalter_slug();
    echo '<style id="sw-wappen">:root{--sw-wappen:url("' . esc_url(sw_wappen_url("wappen-$z-96.webp")) . '");--sw-wappen-gross:url("'
        . esc_url(sw_wappen_url("wappen-$z-240.webp")) . '")}</style>' . "\n";
}, 7);

// ---------------------------------------------------------------- Torbild vorab laden (SW-569)
// Das Torbild (~370–470 KB WebP, CSS-Hintergrund) baute sich beim Laden streifenweise auf. Jetzt: Vorabladen mit hoher Priorität
// und erst einblenden, wenn es vollständig dekodiert ist (html.sw-tor-laedt → .sw-tor-bereit, style.css). Notfalls nach 5 s.
add_action('wp_head', function () {
    if (is_admin() || !is_front_page()) return;
    $z = sw_zeitalter_slug();
    $bilder = ["/_wartung/bild/$z-ruhend.webp?v=1"];                                   // gleiche Adressen wie --sw-tor-aus/-an
    if (is_user_logged_in()) $bilder[] = "/_wartung/bild/$z-aktiv.webp?v=1";
    foreach ($bilder as $b) echo '<link rel="preload" as="image" href="' . esc_url($b) . '" fetchpriority="high">' . "\n";
    echo '<script>(function(){var d=document.documentElement,u=' . wp_json_encode($bilder, JSON_UNESCAPED_SLASHES)
        . ',n=u.length,ok=function(){d.classList.add("sw-tor-bereit")};d.classList.add("sw-tor-laedt");setTimeout(ok,5000);'
        . 'u.forEach(function(s){var i=new Image();i.src=s;(i.decode?i.decode():Promise.resolve()).catch(function(){}).then(function(){if(--n<=0)ok()})})})();</script>'
        . '<noscript><style>html .sw-hero>.sw-tor{opacity:1!important}</style></noscript>' . "\n";
}, 2);

// ---------------------------------------------------------------- Lebendes Torbild (SW-253, Classic-Startbild)
// Das Gemälde als eigenes Element im Kopfbild der Startseite, genau 16:9 wie die Bilder. Zwei deckungsgleiche Fassungen (vom User, 1.12.2026):
// „aus“ = ruhendes Portal für Gäste, „an“ = aktives Portal für Angemeldete; je Zeitalter eigenes Paar (Classic, TBC, WotLK).
// Im aktiven Zustand an Bildkoordinaten: lodernde Flammen (nahtlose WebP-Animationen), Lider der Wächter (Blinzeln), glimmende Schlangenaugen.
// Bildteile in dienste/web/wartung/bild/ (über Caddy /_wartung/). Läuft nach willkommen.php (Priorität 5), gilt also auch für Angemeldete.
add_filter('render_block', function ($html, $block) {
    static $done = false;
    if ($done || is_admin() || ($block['blockName'] ?? '') !== 'core/group') return $html;
    if (strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') === false || !is_front_page()) return $html;
    $done = true;
    $innen = '';
    {   // seit Assets v3 (1.12.2026) in allen drei Zeitaltern – Bilder je Zeitalter per CSS-Variable
        $innen .= '<div class="sw-tor" aria-hidden="true"><i class="sw-tor-an"></i><i class="sw-tor-wabern"></i><i class="sw-tor-licht"></i>'
            . '<i class="sw-tor-fl is-l"></i><i class="sw-tor-fl is-r"></i><i class="sw-tor-lid is-l"></i><i class="sw-tor-lid is-r"></i><i class="sw-tor-sn"></i></div>';
    }
    if (!is_user_logged_in()) $innen .= sw_portal_formular();
    return $innen === '' ? $html : preg_replace('~^(\s*<div\b[^>]*>)~', '$1' . $innen, $html, 1);
}, 50, 2);

// ---------------------------------------------------------------- Portal-Anmeldung (SW-271)
// Gäste: im Startbild „Anmelden“ und „Registrieren“ nebeneinander. Ein Klick blendet Kopf und Text aus und öffnet das Formular im Portal
// (js/portal.js). Abgeschickt werden die normalen WordPress-Formulare (wp-login.php) im Hintergrund – Spielkonto, Passwortregeln und
// Werber-Feld kommen unverändert aus sw-register.php/sw-ruhm.php (register_form). Ohne Skript führen die Knöpfe wie bisher zu wp-login.php.
add_filter('render_block_core/buttons', function ($html) {
    if (is_admin() || is_user_logged_in() || !is_front_page() || strpos($html, 'action=register') === false) return $html;
    return '<div class="wp-block-buttons is-content-justification-center is-layout-flex sw-portal-knoepfe">'
        . '<a class="sw-pk is-gold" href="' . esc_url(wp_login_url()) . '" data-sw-portal="anmelden"><i class="sw-pk-ico is-user" aria-hidden="true"></i>Anmelden</a>'
        . '<a class="sw-pk is-dunkel" href="' . esc_url(wp_registration_url()) . '" data-sw-portal="registrieren"><i class="sw-pk-ico is-users" aria-hidden="true"></i>Registrieren</a></div>';
});
function sw_portal_formular(): string {
    ob_start(); do_action('login_form'); $login_extra = ob_get_clean();
    ob_start(); do_action('register_form'); $reg_extra = ob_get_clean();
    $ziel = esc_attr(home_url('/'));
    return '<div class="sw-tp" id="sw-tp" role="dialog" aria-modal="true" aria-labelledby="sw-tp-titel" hidden>'
        . '<i class="sw-tp-banner is-horde" aria-hidden="true"></i><i class="sw-tp-banner is-allianz" aria-hidden="true"></i>'
        . '<button type="button" class="sw-tp-zu" data-sw-tp-zu aria-label="Schließen"></button>'
        . '<h2 id="sw-tp-titel" class="sw-tp-titel">Silberwacht</h2>'
        . '<div class="sw-tp-tabs" role="tablist">'
        . '<button type="button" role="tab" id="sw-tp-t-anmelden" aria-controls="sw-tp-anmelden" data-sw-tp-tab="anmelden"><i class="sw-pk-ico is-user" aria-hidden="true"></i>Anmelden</button>'
        . '<button type="button" role="tab" id="sw-tp-t-registrieren" aria-controls="sw-tp-registrieren" data-sw-tp-tab="registrieren"><i class="sw-pk-ico is-users" aria-hidden="true"></i>Registrieren</button></div>'
        . '<form id="sw-tp-anmelden" class="sw-tp-form" role="tabpanel" aria-labelledby="sw-tp-t-anmelden" method="post" action="' . esc_url(site_url('wp-login.php', 'login_post')) . '" novalidate>'
        . '<p><label for="sw-tp-log">Benutzername oder E-Mail</label><input id="sw-tp-log" name="log" type="text" autocomplete="username" autocapitalize="off" required></p>'
        . '<p><label for="sw-tp-pwd">Passwort</label><input id="sw-tp-pwd" name="pwd" type="password" autocomplete="current-password" required></p>'
        . $login_extra
        . '<p class="sw-tp-merken"><label><input name="rememberme" type="checkbox" value="forever" checked> Angemeldet bleiben</label></p>'
        . '<input type="hidden" name="redirect_to" value="' . $ziel . '">'
        . '<p class="sw-tp-fehler" role="alert" hidden></p>'
        . '<button type="submit" class="sw-tp-los">Anmelden</button>'
        . '<a class="sw-tp-link" href="' . esc_url(wp_lostpassword_url()) . '">Passwort vergessen?</a></form>'
        . '<form id="sw-tp-registrieren" class="sw-tp-form" role="tabpanel" aria-labelledby="sw-tp-t-registrieren" method="post" action="' . esc_url(site_url('wp-login.php?action=register', 'login_post')) . '" novalidate hidden>'
        . '<p><label for="sw-tp-user">Benutzername (höchstens 16 Zeichen, gilt auch im Spiel)</label><input id="sw-tp-user" name="user_login" type="text" maxlength="16" autocomplete="username" autocapitalize="off" required></p>'
        . '<p><label for="sw-tp-mail">E-Mail</label><input id="sw-tp-mail" name="user_email" type="email" autocomplete="email" required></p>'
        . $reg_extra
        . '<input type="hidden" name="redirect_to" value="' . $ziel . '">'
        . '<p class="sw-tp-fehler" role="alert" hidden></p>'
        . '<button type="submit" class="sw-tp-los">Konto anlegen</button></form>'
        . '</div>';
}
// Anmelden/Registrieren auf allen Unterseiten übers Portal (Rückmeldung 2.12.2026: Kopf-Knöpfe auf z. B. /zeitung/ führten noch zur
// alten wp-login.php). Auf der Website zeigen wp_login_url()/wp_registration_url() auf die Startseite mit ?portal=anmelden|registrieren
// (+ redirect_to, werber); js/portal.js öffnet dort das Portal und kehrt nach dem Anmelden zur Ausgangsseite zurück. Fest in Inhalten
// stehende Links auf wp-login.php (GET, nur Anmelden/Registrieren) leiten ebenso um. Im Adminbereich bleibt alles bei wp-login.php
// (Sitzungsablauf-Fenster interim-login). Die alte Seite bleibt erreichbar, sobald die Adresse einen weiteren Parameter trägt
// (Meldungen wie ?checkemail=, ?loggedout=, ?registration=disabled – oder zum Prüfen ?klassisch=1).
function sw_portal_url(string $art, string $ziel = '', array $mehr = []): string {
    $args = ['portal' => $art === 'registrieren' && get_option('users_can_register') ? 'registrieren' : 'anmelden'];
    $ziel = $ziel !== '' ? wp_validate_redirect($ziel, '') : '';
    if ($ziel !== '' && untrailingslashit($ziel) !== untrailingslashit(home_url()))
        $args['redirect_to'] = rawurlencode($ziel);
    foreach ($mehr as $k => $v) if ($v !== '') $args[$k] = rawurlencode($v);
    return add_query_arg($args, home_url('/'));
}
add_filter('login_url', function ($url, $redirect, $force) {
    return (is_admin() || $force || wp_doing_ajax()) ? $url : sw_portal_url('anmelden', (string) $redirect);
}, 20, 3);
add_filter('register_url', function ($url) {
    return is_admin() ? $url : sw_portal_url('registrieren');
}, 20);
add_action('login_init', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || is_user_logged_in()) return;
    $action = (string) ($_GET['action'] ?? 'login');
    if (!in_array($action, ['login', 'register'], true) || array_diff(array_keys($_GET), ['action', 'redirect_to', 'reauth', 'werber'])) return;
    wp_safe_redirect(sw_portal_url($action === 'register' ? 'registrieren' : 'anmelden',
        isset($_GET['redirect_to']) ? (string) wp_unslash($_GET['redirect_to']) : '',
        ['werber' => sanitize_key(wp_unslash((string) ($_GET['werber'] ?? '')))]), 302, 'SW');
    exit;
});
// Angemeldet und doch ein Portal-Link (alter Tab, Lesezeichen): gleich zum Ziel
add_action('template_redirect', function () {
    if (!isset($_GET['portal']) || !is_user_logged_in() || !is_front_page()) return;
    wp_safe_redirect(wp_validate_redirect((string) wp_unslash($_GET['redirect_to'] ?? ''), home_url('/')), 302, 'SW');
    exit;
});

add_action('wp_enqueue_scripts', function () {
    if (!is_front_page() || is_user_logged_in()) return;
    $f = get_stylesheet_directory() . '/js/portal.js';
    wp_enqueue_script('sw-portal', get_stylesheet_directory_uri() . '/js/portal.js', [], is_file($f) ? (string) filemtime($f) : '1', ['in_footer' => true, 'strategy' => 'defer']);
});

// Nach dem Gang durchs Portal (js/portal.js) startet die neue Seite aus dem Licht: Klasse am <html>, bevor etwas gemalt wird
add_action('wp_head', function () {
    if (!is_front_page()) return;
    echo '<script>try{if(sessionStorage.getItem("sw-portal-eintritt")){sessionStorage.removeItem("sw-portal-eintritt");document.documentElement.classList.add("sw-eintritt");if("scrollRestoration" in history)history.scrollRestoration="manual";window.scrollTo(0,0);addEventListener("DOMContentLoaded",function(){window.scrollTo(0,0)});setTimeout(function(){document.documentElement.classList.remove("sw-eintritt")},2400)}}catch(e){}</script>' . "\n";
}, 1);
// Startbild füllt genau den Bildschirm unter Kopf und Ticker: Höhe des Kopfs als --sw-kopf (CSS: .sw-hero min-height)
add_action('wp_footer', function () {
    if (!is_front_page()) return;
    echo '<script>(function(){var h=document.querySelector(".sw-hero");if(!h)return;function s(){if(document.body.classList.contains("sw-portal-auf"))return;document.documentElement.style.setProperty("--sw-kopf",Math.round(h.getBoundingClientRect().top+window.scrollY)+"px")}s();addEventListener("resize",s);addEventListener("load",s)})();</script>' . "\n";
}, 99);

