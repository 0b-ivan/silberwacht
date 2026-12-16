<?php
/*
 * Silberwacht – Funktion „meinbereich“: Mein Silberwacht als ein Bereich (SW-662 im Epic SW-660 „Funktionen und Seiten
 * zusammenlegen“). Die persönlichen Seiten bleiben, wo sie sind (jede hängt an ihrer Adresse: Styles, Anmeldung, kein
 * Zwischenspeicher), bekommen aber oben dieselbe Reiterleiste – Übersicht, Charaktere, Statistik, Post & Auktionen, Meldungen,
 * Profilbild, Shop-Konto. Ein Reiter erscheint nur, wenn seine Funktion für den Besucher sichtbar ist.
 *
 * Schalter (sw_sw_state meinbereich):
 *   aus      – Datei wird nicht geladen, alles wie bisher.
 *   vorschau – Reiterleiste nur für Admins/Vorschau-Schlüssel.
 *   an       – Reiterleiste für alle Angemeldeten; das Namensmenü fasst die persönlichen Seiten zu „Mein Silberwacht“ zusammen.
 * Keine eigene Seite, keine Umleitungen.
 */
defined('ABSPATH') || exit;

// Seite => [Reitername, Funktion, die an sein muss ('' = immer)]
const SW_MB_REITER = [
    'mein-silberwacht' => ['Übersicht', 'dashboard'],
    'meine-charaktere' => ['Charaktere', ''],
    'meine-statistik'  => ['Statistik', 'spielstatistik'],
    'postfach'         => ['Post & Auktionen', 'postfach'],
    'meine-meldungen'  => ['Meldungen', 'aufgaben'],
    'mein-profilbild'  => ['Profilbild', 'profilbild'],   // SW-768
    'my-account'       => ['Shop-Konto', 'shop-seite'],
];

/** Sichtbare Reiter: [Seite => Reitername]. */
function sw_mb_reiter(): array {
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    foreach (SW_MB_REITER as $seite => [$titel, $f]) {
        if ($f === 'shop-seite') {
            if (!function_exists('wc_get_page_id') || get_post_status((int) wc_get_page_id('myaccount')) !== 'publish') continue;
        } elseif ($f !== '' && !sw_sw_on($f)) continue;
        $out[$seite] = $titel;
    }
    return $out;
}

/** Steht die aktuelle Seite im Bereich? Dann ihr Slug, sonst ''. */
function sw_mb_seite(): string {
    if (!is_page() || !is_user_logged_in() || !sw_sw_on('meinbereich')) return '';
    $p = (string) get_post_field('post_name', get_queried_object_id());
    return isset(sw_mb_reiter()[$p]) ? $p : '';
}

function sw_mb_url(string $seite): string {
    if ($seite === 'my-account' && function_exists('wc_get_page_permalink')) return wc_get_page_permalink('myaccount');
    return home_url('/' . $seite . '/');
}

add_action('wp_enqueue_scripts', function () {
    if (sw_mb_seite() !== '') wp_enqueue_style('sw-reiter', sw_sw_asset('reiter.css'), [], null);
});

// Reiterleiste über dem Inhalt der Seite
add_filter('the_content', function ($c) {
    if (!in_the_loop() || !is_main_query() || ($hier = sw_mb_seite()) === '') return $c;
    $reiter = sw_mb_reiter();
    if (count($reiter) < 2) return $c;
    $nav = '';
    foreach ($reiter as $seite => $titel) {
        $nav .= '<a class="sw-reiter-tab" href="' . esc_url(sw_mb_url($seite)) . '"' . ($seite === $hier ? ' aria-current="page"' : '') . '>' . esc_html($titel) . '</a>';
    }
    return '<nav class="sw-reiter" aria-label="Mein Silberwacht">' . $nav . '</nav>' . $c;
}, 2);

// Namensmenü: die persönlichen Seiten als ein Eintrag „Mein Silberwacht“ (nur bei „an“)
add_filter('sw_konto_links', function (array $links) {
    if (sw_sw_state('meinbereich') !== 'an') return $links;
    $reiter = sw_mb_reiter();
    if (!$reiter) return $links;
    $urls = array_map('sw_mb_url', array_keys($reiter));
    $links = array_values(array_filter($links, fn($l) => !in_array($l[1], $urls, true)));
    array_unshift($links, ['Mein Silberwacht', sw_mb_url((string) array_key_first($reiter))]);
    return $links;
}, 5);
