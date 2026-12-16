<?php
/*
 * Funktion „radio“: Die Sender der Ingame-Radio-Mod (client/radio/AddOns/ServerRadio/ServerRadio.lua) als Player
 * auf der Seite /radio/ ([sw_radio]). „Jetzt läuft“ holt der Server gesammelt und zwischengespeichert (REST sw/v1/radio).
 * Im Browser zuerst die https-Adressen (gehen auf http- und https-Seiten), bei Fehler die http-Adresse aus der Mod.
 */
defined('ABSPATH') || exit;

// id => [Name, Beschreibung, https-Adresse, http-Adresse (wie in der Mod), Quelle für „Jetzt läuft“]
const SW_RA_STATIONS = [
    'dronezone'    => ['SomaFM Drone Zone', 'Ambient – schwebende Klangflächen für lange Reisen.', 'https://ice2.somafm.com/dronezone-128-mp3', 'http://ice1.somafm.com/dronezone-128-mp3', 'soma'],
    'deepspaceone' => ['SomaFM Deep Space One', 'Tiefe Weltraum-Klänge, ideal für Nächte in der Scherbenwelt.', 'https://ice2.somafm.com/deepspaceone-128-mp3', 'http://ice1.somafm.com/deepspaceone-128-mp3', 'soma'],
    'plaza'        => ['Nightwave Plaza', 'Vaporwave rund um die Uhr.', 'https://radio.plaza.one/mp3', 'http://radio.plaza.one/mp3', 'plaza'],
    'groovesalad'  => ['SomaFM Groove Salad', 'Entspannte Beats und Ambient – der Klassiker.', 'https://ice2.somafm.com/groovesalad-128-mp3', 'http://ice1.somafm.com/groovesalad-128-mp3', 'soma'],
    'lofi'         => ['Lofi Girl', 'Chill-Beats zum Angeln, Kräutersammeln und Lernen.', 'https://stream.zeno.fm/f3wvbbqmdg8uv', 'http://stream.zeno.fm/f3wvbbqmdg8uv', ''],
    'secretagent'  => ['SomaFM Secret Agent', 'Retro-Agentenmusik für Schurken und Spione.', 'https://ice2.somafm.com/secretagent-128-mp3', 'http://ice1.somafm.com/secretagent-128-mp3', 'soma'],
];

/** „Jetzt läuft“ für alle Sender (60 s zwischengespeichert; Fehler werden still geschluckt). */
function sw_ra_now(): array {
    $cached = get_transient('sw_ra_now');
    if (is_array($cached)) return $cached;
    $out = [];
    $r = wp_remote_get('https://somafm.com/channels.json', ['timeout' => 3]);
    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
        $j = json_decode(wp_remote_retrieve_body($r), true);
        foreach ((array) ($j['channels'] ?? []) as $c) {
            $id = (string) ($c['id'] ?? '');
            if (isset(SW_RA_STATIONS[$id]) && SW_RA_STATIONS[$id][4] === 'soma') {
                $t = trim((string) ($c['lastPlaying'] ?? ''), " -\t");
                if ($t !== '') $out[$id] = mb_substr($t, 0, 120);
            }
        }
    }
    $r = wp_remote_get('https://api.plaza.one/status', ['timeout' => 3]);
    if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
        $j = json_decode(wp_remote_retrieve_body($r), true);
        $a = trim((string) ($j['song']['artist'] ?? ''));
        $t = trim((string) ($j['song']['title'] ?? ''));
        if ($a !== '' || $t !== '') $out['plaza'] = mb_substr(trim($a . ' – ' . $t, ' –'), 0, 120);
    }
    set_transient('sw_ra_now', $out, 60);
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/radio', ['methods' => 'GET', 'permission_callback' => fn() => sw_sw_on('radio'), 'callback' => function () {
        $v = sw_takt('radio', 30, fn() => ['now' => sw_ra_now()]);   // SW-670: einmal je 30 s für alle Hörer
        $r = new WP_REST_Response($v + ['t' => time()]);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }]);
});

add_shortcode('sw_radio', function () {
    if (!sw_sw_on('radio')) return '';
    wp_enqueue_style('sw-ra', sw_sw_asset('radio.css'), [], null);
    wp_enqueue_script('sw-ra', sw_sw_asset('radio.js'), [], null, ['in_footer' => true, 'strategy' => 'defer']);
    wp_localize_script('sw-ra', 'SW_RA', [
        'rest' => sw_takt_url('radio'),   // SW-670
        'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
    ]);
    $h = '<p class="sw-ra-intro">Dieselben Sender wie im Ingame-Radio (Addon „Server-Radio“) – jetzt auch im Browser. '
        . 'Wähle einen Sender, die Musik läuft, solange diese Seite offen ist.</p>';
    $h .= '<div class="sw-ra-grid" data-sw-ra>';
    foreach (SW_RA_STATIONS as $id => [$name, $desc, $https, $http, $src]) {
        $h .= '<article class="sw-ra-card" data-id="' . esc_attr($id) . '" data-src="' . esc_attr($https) . '" data-alt="' . esc_attr($http) . '">'
            . '<button type="button" class="sw-ra-play" aria-pressed="false" aria-label="' . esc_attr($name . ' abspielen') . '"><span aria-hidden="true">▶</span></button>'
            . '<div class="sw-ra-info"><h3>' . esc_html($name) . '</h3><p class="sw-ra-desc">' . esc_html($desc) . '</p>'
            . ($src !== '' ? '<p class="sw-ra-now" data-now hidden><span class="sw-ra-label">Jetzt läuft:</span> <span data-now-text></span></p>' : '')
            . '<p class="sw-ra-state" data-state hidden></p></div></article>';
    }
    $h .= '</div>';
    $h .= '<div class="sw-ra-mini" data-sw-ra-mini hidden role="region" aria-label="Radio-Player">'
        . '<button type="button" class="sw-ra-mini-play" aria-label="Pause"><span aria-hidden="true">⏸</span></button>'
        . '<div class="sw-ra-mini-txt"><strong data-mini-name></strong><span data-mini-now></span></div>'
        . '<label class="sw-ra-vol"><span class="screen-reader-text">Lautstärke</span><span aria-hidden="true">🔊</span>'
        . '<input type="range" min="0" max="100" step="1" value="70" data-vol aria-label="Lautstärke"></label>'
        . '<button type="button" class="sw-ra-mini-stop" aria-label="Stopp"><span aria-hidden="true">⏹</span></button></div>';
    $h .= '<noscript><p class="sw-notice">Für das Radio braucht dein Browser JavaScript.</p></noscript>';
    $h .= '<p class="sw-muted sw-ra-foot">Die Sender gehören ihren Betreibern (SomaFM, Nightwave Plaza, Lofi Girl über Zeno.fm). '
        . 'Beim Abspielen verbindet sich dein Browser direkt mit deren Servern. Gefällt dir ein Sender, unterstütze ihn dort.</p>';
    return $h;
});
