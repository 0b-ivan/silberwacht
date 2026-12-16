<?php
/*
 * Silberwacht – Funktion „profilbild“ (SW-768, Epic SW-698): gemalten Avatar wählen ([sw_profilbild], Seite /mein-profilbild/,
 * Reiter „Profilbild“ in Mein Silberwacht).
 *
 *  - Auswahl: theme-sw/assets/schankraum/avatare/avatare.json + <schlüssel>.jpg (256 px), erzeugt von werkzeuge/schankraum_avatare.py.
 *    Gruppen „Völker“ und „Schänke“. Die Schlüssel sind fest, weil sie im User-Meta stehen.
 *  - Gespeichert im User-Meta sw_avatar: Schlüssel, „-“ = bewusst Volkssymbol, fehlt = noch nie gewählt.
 *  - Erstwahl (SW-775): Fehlt das Meta, setzt sw_pb_wahl($uid, true) einmal einen Avatar passend zu Volk und Geschlecht
 *    des Mains (Felder volk/g in avatare.json), fest je Konto gestreut. Auslöser: Anmeldung, Chat-Endpunkt, Profilbild-Seite.
 *    Ohne Main oder ohne passendes Bild (Tauren) bleibt es beim Volkssymbol und wird beim nächsten Anlass neu versucht.
 *    get_avatar() löst nie aus (sonst eine Charakterabfrage je angezeigtem Nutzer).
 *  - Schankraum: sw/v1/schankraum-bild (features/schankraum.php) liefert das gewählte Bild statt des Rassen-Symbols vom Main.
 *    Der Chat setzt es beim nächsten Verbinden, solange der Spieler dort kein eigenes Bild hochgeladen hat (Web-Patch 0007).
 *  - Website: get_avatar() zeigt das gewählte Bild (statt Gravatar), nur für Konten mit einer Wahl.
 *
 * Schalter (sw_sw_state profilbild): aus | vorschau | an.
 */
defined('ABSPATH') || exit;

const SW_PB_META = 'sw_avatar';
const SW_PB_SEITE = 'mein-profilbild';
const SW_PB_VOLK = '-';   // bewusst gewählt: Volkssymbol

/** Alle Avatare: [schlüssel => ['name' => …, 'gruppe' => …, 'volk' => [Rassen-IDs], 'g' => 'm'|'w'|'']] in Anzeigereihenfolge. */
function sw_pb_liste(): array {
    static $liste = null;
    if ($liste !== null) return $liste;
    $liste = [];
    $datei = get_stylesheet_directory() . '/assets/schankraum/avatare/avatare.json';
    $roh = is_file($datei) ? json_decode((string) file_get_contents($datei), true) : null;
    foreach ((array) $roh as $a) {
        $k = (string) ($a['k'] ?? '');
        if ($k !== '' && preg_match('/^[a-z0-9-]+$/', $k)) $liste[$k] = ['name' => (string) ($a['name'] ?? $k), 'gruppe' => (string) ($a['gruppe'] ?? ''),
            'volk' => array_map('intval', (array) ($a['volk'] ?? [])), 'g' => (string) ($a['g'] ?? '')];
    }
    return $liste;
}

function sw_pb_url(string $k): string {
    return get_stylesheet_directory_uri() . '/assets/schankraum/avatare/' . rawurlencode($k) . '.jpg';
}

/**
 * Gewählter Avatar eines Kontos ('' = Volkssymbol, keiner oder nicht mehr vorhanden).
 * $erstwahl: hat das Konto noch nie gewählt, einmal passend zum Main setzen (SW-775).
 */
function sw_pb_wahl(int $uid, bool $erstwahl = false): string {
    if ($uid <= 0) return '';
    $k = metadata_exists('user', $uid, SW_PB_META) ? (string) get_user_meta($uid, SW_PB_META, true) : '';
    if (isset(sw_pb_liste()[$k])) return $k;
    if ($k === SW_PB_VOLK) return '';
    // Noch nie gewählt, oder das Bild gibt es nicht mehr (umbenannt/entfernt): wie neu behandeln
    if (!$erstwahl) return '';
    delete_user_meta($uid, SW_PB_META);
    return sw_pb_erstwahl($uid);
}

/** Avatar passend zu Volk und Geschlecht des Mains setzen; '' ohne Main oder ohne passendes Bild (dann nichts gespeichert). */
function sw_pb_erstwahl(int $uid): string {
    static $versucht = [];
    if (isset($versucht[$uid]) || !function_exists('sw_sr_person')) return '';   // sw_sr_person: features/schankraum.php
    $versucht[$uid] = true;
    $p = sw_sr_person($uid);
    if ((int) $p['rasse'] <= 0) return '';
    $g = (int) $p['geschlecht'] === 1 ? 'w' : 'm';
    $passend = [];
    foreach (sw_pb_liste() as $k => $a) {
        if ($a['g'] === $g && in_array((int) $p['rasse'], $a['volk'], true)) $passend[] = $k;
    }
    if (!$passend) return '';
    $k = $passend[crc32('sw-avatar-' . $uid) % count($passend)];   // fest je Konto, damit nicht alle Orkinnen gleich aussehen
    add_user_meta($uid, SW_PB_META, $k, true);
    return $k;
}

// Erstwahl gleich bei der Anmeldung, damit Website und Chat ab dann dasselbe Bild zeigen
add_action('wp_login', function ($login, $user) {
    if ($user instanceof WP_User) sw_pb_wahl((int) $user->ID, true);
}, 20, 2);

// ---------------------------------------------------------------- Speichern (POST auf die eigene Seite, danach Umleitung)
add_action('template_redirect', function () {
    if (!is_page(SW_PB_SEITE) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_user_logged_in()) return;
    if (!wp_verify_nonce((string) ($_POST['sw_pb_nonce'] ?? ''), 'sw_pb_waehlen')) wp_die('Die Seite war zu lange offen. Bitte neu laden.', 403);
    $k = sanitize_key((string) wp_unslash($_POST['sw_avatar'] ?? ''));
    $uid = get_current_user_id();
    update_user_meta($uid, SW_PB_META, isset(sw_pb_liste()[$k]) ? $k : SW_PB_VOLK);   // „-“: bewusst Volkssymbol, keine Erstwahl mehr
    wp_safe_redirect(add_query_arg('gespeichert', '1', home_url('/' . SW_PB_SEITE . '/')), 303);
    exit;
});

// ---------------------------------------------------------------- Website: get_avatar() mit der Wahl
add_filter('pre_get_avatar_data', function ($args, $wer) {
    $uid = 0;
    if (is_numeric($wer)) $uid = (int) $wer;
    elseif ($wer instanceof WP_User) $uid = (int) $wer->ID;
    elseif ($wer instanceof WP_Post) $uid = (int) $wer->post_author;
    elseif ($wer instanceof WP_Comment) $uid = (int) $wer->user_id;
    elseif (is_string($wer) && is_email($wer) && ($u = get_user_by('email', $wer))) $uid = (int) $u->ID;
    if (($k = sw_pb_wahl($uid)) !== '') {
        $args['url'] = sw_pb_url($k);
        $args['found_avatar'] = true;
    }
    return $args;
}, 10, 2);

// ---------------------------------------------------------------- Seite
add_shortcode('sw_profilbild', function () {
    if (!is_user_logged_in()) {
        return '<p class="sw-notice">Melde dich an, um dein Profilbild zu wählen. <a href="' . esc_url(wp_login_url(home_url('/' . SW_PB_SEITE . '/'))) . '">Anmelden</a></p>';
    }
    $liste = sw_pb_liste();
    if (!$liste) return '<p class="sw-notice is-warn">Die Avatare fehlen noch auf dem Server.</p>';
    $wahl = sw_pb_wahl(get_current_user_id(), true);
    $volk = function_exists('sw_sr_volksbild') ? (string) sw_sr_volksbild(get_current_user_id())['bild'] : '';   // schankraum.php

    $gruppen = [];
    foreach ($liste as $k => $a) $gruppen[$a['gruppe']][$k] = $a;

    $h = sw_pb_stil() . '<div class="sw-pb">';
    if (isset($_GET['gespeichert'])) {
        $h .= '<p class="sw-notice is-ok" role="status">Gespeichert. Im Schankraum erscheint das Bild, sobald du ihn neu lädst.</p>';
    }
    $h .= '<p class="sw-pb-satz">Dein Bild im Schankraum und auf der Website. Zu Beginn wählen wir ein Bild passend zu Volk und Geschlecht deines Hauptcharakters, ändern kannst du es jederzeit. '
        . 'Hast du im Schankraum selbst ein Bild hochgeladen, bleibt dieses, bis du es dort entfernst.</p>';
    $h .= '<form method="post" class="sw-pb-form">' . wp_nonce_field('sw_pb_waehlen', 'sw_pb_nonce', false, false);
    $h .= '<fieldset class="sw-pb-gruppe"><legend>Standard</legend><div class="sw-pb-raster">'
        . '<label class="sw-pb-wahl sw-pb-standard"><input type="radio" name="sw_avatar" value=""' . checked($wahl, '', false) . '>'
        . ($volk !== '' ? '<img class="sw-pb-bild" src="' . esc_url($volk) . '" alt="" width="64" height="64">' : '<span class="sw-pb-bild" aria-hidden="true">⚔</span>')
        . '<span class="sw-pb-name">Volkssymbol</span></label></div></fieldset>';
    foreach ($gruppen as $g => $eintraege) {
        $h .= '<fieldset class="sw-pb-gruppe"><legend>' . esc_html($g) . '</legend><div class="sw-pb-raster">';
        foreach ($eintraege as $k => $a) {
            $h .= '<label class="sw-pb-wahl"><input type="radio" name="sw_avatar" value="' . esc_attr($k) . '"' . checked($wahl, $k, false) . '>'
                . '<img class="sw-pb-bild" src="' . esc_url(sw_pb_url($k)) . '" alt="" width="256" height="256" loading="lazy" decoding="async">'
                . '<span class="sw-pb-name">' . esc_html($a['name']) . '</span></label>';
        }
        $h .= '</div></fieldset>';
    }
    // Ohne JavaScript speichert der Knopf; mit JavaScript speichert schon der Klick aufs Bild
    $h .= '<noscript><p class="sw-pb-knopf"><button type="submit">Profilbild speichern</button></p></noscript></form></div>';
    $h .= '<script>document.querySelector(".sw-pb-form").addEventListener("change",function(e){if(e.target.name==="sw_avatar"){this.classList.add("is-sendet");this.requestSubmit?this.requestSubmit():this.submit();}});</script>';
    return $h;
});

function sw_pb_stil(): string {
    return '<style>
.sw-pb-satz { margin: 0 0 1.2rem; opacity: .85; }
.sw-pb-gruppe { border: 0; margin: 0 0 1.6rem; padding: 0; min-width: 0; }
.sw-pb-gruppe legend { font-family: var(--wp--preset--font-family--vollkorn, serif); font-weight: 600; font-size: 1.2rem; color: var(--wp--preset--color--contrast); padding: 0; margin: 0 0 .6rem; }
.sw-pb-raster { display: grid; grid-template-columns: repeat(auto-fill, minmax(104px, 1fr)); gap: .8rem; }
.sw-pb-wahl { position: relative; display: flex; flex-direction: column; align-items: center; gap: .35rem; cursor: pointer; text-align: center; }
.sw-pb-wahl input { position: absolute; opacity: 0; pointer-events: none; }
.sw-pb-bild { display: grid; place-items: center; width: 100%; aspect-ratio: 1; height: auto; border-radius: 50%; object-fit: cover;
  border: 2px solid rgba(var(--sw-pergament-rgb, 241, 230, 207), .15); background: rgba(var(--sw-flaeche-rgb, 28, 24, 19), 1);
  font-size: 2rem; color: var(--wp--preset--color--accent-1); transition: border-color .15s, transform .15s; }
.sw-pb-name { font-size: .85rem; line-height: 1.2; opacity: .8; }
.sw-pb-wahl:hover .sw-pb-bild { border-color: rgba(var(--sw-akzent-rgb, 226, 176, 74), .6); transform: translateY(-2px); }
.sw-pb-wahl input:focus-visible + .sw-pb-bild { outline: 2px solid var(--wp--preset--color--accent-1); outline-offset: 3px; }
.sw-pb-wahl input:checked + .sw-pb-bild { border-color: var(--wp--preset--color--accent-1); box-shadow: 0 0 0 3px rgba(var(--sw-akzent-rgb, 226, 176, 74), .35); }
.sw-pb-wahl input:checked ~ .sw-pb-name { opacity: 1; color: var(--wp--preset--color--accent-1); font-weight: 600; }
.sw-pb-form.is-sendet { opacity: .6; pointer-events: none; }
.sw-pb-knopf { position: sticky; bottom: .8rem; margin: 0; text-align: center; }
@media (max-width: 600px) { .sw-pb-raster { grid-template-columns: repeat(auto-fill, minmax(84px, 1fr)); gap: .6rem; } .sw-pb-name { font-size: .78rem; } }
</style>';
}

// ---------------------------------------------------------------- Chat-Profil (SW-830)
// GET  sw/v1/schankraum-bildwahl → {avatare:[{k,name,gruppe,url}], wahl, banner:[{t,k,g,breit,s}]}  (Galerie + Bildarchiv)
// POST sw/v1/schankraum-bildwahl {avatar: k|""} → merkt die Wahl auch für die Website (User-Meta sw_avatar)
// Das Bild selbst lädt der Chat als Datei hoch (eigener Avatar/Banner im Chat), daher nur Adressen derselben Website.
add_action('rest_api_init', function () {
    // Anmeldung wie die übrigen Chat-Endpunkte (Cookie ohne REST-Nonce, sw_sr_rest_leser in schankraum.php); Schreiben nur mit Nonce
    $recht = fn() => function_exists('sw_sr_rest_leser') && sw_sr_rest_leser();
    $schreiben = fn(WP_REST_Request $q) => $recht() && wp_verify_nonce((string) $q->get_header('x_wp_nonce'), 'wp_rest');
    register_rest_route('sw/v1', '/schankraum-bildwahl', [
        [
            'methods' => 'GET', 'permission_callback' => $recht,
            'callback' => function () {
                $avatare = [];
                foreach (sw_pb_liste() as $k => $a) {
                    $avatare[] = ['k' => $k, 'name' => $a['name'], 'gruppe' => $a['gruppe'], 'url' => sw_pb_url($k)];
                }
                $banner = [];
                if (function_exists('sw_ba_g_daten')) {   // features/bildarchiv.php
                    foreach ((array) (sw_ba_g_daten()['bilder'] ?? []) as $b) {
                        if (empty($b['g']) || empty($b['k'])) continue;
                        $s = array_values(array_filter(array_map(function ($t) {
                            $p = explode(':', (string) $t, 2);
                            return count($p) === 2 && in_array($p[0], ['figur', 'ort', 'stadt', 'volk', 'klasse', 'motiv', 'fraktion', 'bildart', 'erweiterung'], true) ? $p[1] : '';
                        }, (array) ($b['s'] ?? [])), 'strlen'));
                        $banner[] = ['t' => (string) $b['t'], 'k' => (string) $b['k'], 'g' => (string) $b['g'],
                            'breit' => (int) ($b['gh'] ?? 0) > 0 && (int) $b['gw'] / (int) $b['gh'] >= 1.6, 's' => $s];
                    }
                    usort($banner, fn($a, $b) => (int) $b['breit'] <=> (int) $a['breit']);
                }
                return new WP_REST_Response(['avatare' => $avatare, 'wahl' => sw_pb_wahl(get_current_user_id()), 'banner' => $banner,
                    'nonce' => wp_create_nonce('wp_rest')], 200, ['Cache-Control' => 'no-store']);
            },
        ],
        [
            'methods' => 'POST', 'permission_callback' => $schreiben,
            'callback' => function (WP_REST_Request $q) {
                $k = sanitize_key((string) $q->get_param('avatar'));
                update_user_meta(get_current_user_id(), SW_PB_META, isset(sw_pb_liste()[$k]) ? $k : SW_PB_VOLK);
                return new WP_REST_Response(['wahl' => sw_pb_wahl(get_current_user_id())], 200);
            },
        ],
    ]);
});
