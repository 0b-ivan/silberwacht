<?php
/*
 * Silberwacht – Funktion „ruhmeshalle“: Bestenliste, Ehrenhalle, Gedenkstätte und Abzeichen auf einer Seite mit Reitern
 * ([sw_ruhmeshalle], Seite /ruhmeshalle/, SW-661 im Epic SW-660 „Funktionen und Seiten zusammenlegen“).
 *
 * Jeder Reiter zeigt die bestehende Funktion unverändert (ihr Shortcode, ihr Zwischenspeicher, ihre Styles); ein Reiter erscheint
 * nur, wenn seine Funktion für den Besucher sichtbar ist. Adresse: /ruhmeshalle/?reiter=<funktion>&… – die übrigen Parameter
 * gehören der Funktion im Reiter (z. B. Ehrenhalle ?tafel=, Gedenkstätte ?kreatur=).
 *
 * Schalter (sw_sw_state ruhmeshalle):
 *   aus      – Datei wird nicht geladen, alles wie bisher.
 *   vorschau – Seite nur für Admins/Vorschau-Schlüssel; die alten Seiten bleiben, wie sie sind.
 *   an       – die alten Seiten /bestenliste/, /ehrenhalle/, /gedenkstaette/, /abzeichen/ leiten (GET, mit allen Parametern) per 301
 *              auf ihren Reiter; /entdecken/ zeigt nur noch die Ruhmeshalle.
 */
defined('ABSPATH') || exit;

const SW_RH_PAGE = 'ruhmeshalle';
// Funktion = alte Seite = Shortcode sw_<funktion> → [Reitername, Satz unter dem Reiter]
const SW_RH_REITER = [
    'bestenliste'   => ['Bestenliste', 'Ranglisten von Bots und Abenteurern, dazu die Realm-Firsts.'],
    'ehrenhalle'    => ['Ehrenhalle', 'Tafeln, Büsten und Standbilder für verdiente Laufbahnen.'],
    'gedenkstaette' => ['Gedenkstätte', 'Wer wo gefallen ist – und durch wen.'],
    'abzeichen'     => ['Abzeichen', 'Auszeichnungen fürs eigene Konto.'],
];

/** Sichtbare Reiter (Funktion für den Besucher an). */
function sw_rh_reiter_alle(): array {
    return array_filter(SW_RH_REITER, fn($k) => function_exists('sw_sw_on') && sw_sw_on($k), ARRAY_FILTER_USE_KEY);
}

/** Gewählter Reiter: ?reiter=, sonst der erste sichtbare. */
function sw_rh_reiter(): string {
    $alle = sw_rh_reiter_alle();
    $r = sanitize_key((string) ($_GET['reiter'] ?? ''));
    return isset($alle[$r]) ? $r : (string) (array_key_first($alle) ?? '');
}

/** Läuft gerade die Ruhmeshalle mit diesem Reiter? (für Styles und Links der Funktionen) */
function sw_rh_im(string $funktion): bool {
    return is_page(SW_RH_PAGE) && sw_rh_reiter() === $funktion;
}

/** Leiten die alten Seiten auf die Reiter? Nur bei „an“. */
function sw_rh_umleiten(): bool {
    return sw_sw_state('ruhmeshalle') === 'an';
}

/** Soll eine Funktion ihre Links auf den Reiter setzen? Ja in der Ruhmeshalle selbst und sobald die alten Seiten umleiten. */
function sw_rh_links(string $funktion): bool {
    return sw_rh_im($funktion) || sw_rh_umleiten();
}

/** Pfad (ohne Domain) eines Reiters samt Parametern der Funktion. */
function sw_rh_pfad(string $funktion, array $q = []): string {
    unset($q['reiter']);
    return '/' . SW_RH_PAGE . '/?' . http_build_query(['reiter' => $funktion] + $q);
}

// ---------------------------------------------------------------- Alte Adressen → Reiter (nur bei „an“, nur GET)
add_action('template_redirect', function () {
    if (!sw_rh_umleiten() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !is_page()) return;
    $p = (string) get_post_field('post_name', get_queried_object_id());
    if (!isset(SW_RH_REITER[$p])) return;
    wp_safe_redirect(home_url(sw_rh_pfad($p, wp_unslash($_GET))), 301);
    exit;
}, 0);

// ---------------------------------------------------------------- Übersicht /entdecken/ und Menüsymbol
add_filter('sw_entdecken_bereiche', function (array $b) {
    $an = sw_rh_umleiten();
    foreach ($b as $i => [$name, $items]) {
        $neu = [];
        $drin = false;
        foreach ($items as $it) {
            if (isset(SW_RH_REITER[$it[1]])) {
                if (!$drin) { $neu[] = ['Ruhmeshalle', SW_RH_PAGE]; $drin = true; }
                if ($an) continue;
            }
            $neu[] = $it;
        }
        $b[$i] = [$name, $neu];
    }
    return $b;
});

// ---------------------------------------------------------------- Seite
add_action('wp_enqueue_scripts', function () {
    if (!is_page(SW_RH_PAGE)) return;
    wp_enqueue_style('sw-reiter', sw_sw_asset('reiter.css'), [], null);
});

add_shortcode('sw_ruhmeshalle', function () {
    $alle = sw_rh_reiter_alle();
    $r = sw_rh_reiter();
    if ($r === '') return '<p class="sw-notice">Die Ruhmeshalle ist gerade geschlossen.</p>';
    $nav = '';
    foreach ($alle as $k => [$titel]) {
        $nav .= '<a class="sw-reiter-tab" href="' . esc_url(home_url(sw_rh_pfad($k))) . '"' . ($k === $r ? ' aria-current="page"' : '') . '>' . esc_html($titel) . '</a>';
    }
    return '<nav class="sw-reiter" aria-label="Bereiche der Ruhmeshalle">' . $nav . '</nav>'
        . '<p class="sw-reiter-satz">' . esc_html(SW_RH_REITER[$r][1]) . '</p>'
        . '<div class="sw-reiter-inhalt">' . do_shortcode('[sw_' . $r . ']') . '</div>';
});

// Die Seite entstand mit dem Schalternamen „Ruhmeshalle (Reiter)“ als Titel – einmalig auf „Ruhmeshalle“ setzen
add_action('init', function () {
    if (get_option('sw_rh_titel') === '1') return;
    if (($p = get_page_by_path(SW_RH_PAGE, OBJECT, 'page')) && $p->post_title !== 'Ruhmeshalle') wp_update_post(['ID' => $p->ID, 'post_title' => 'Ruhmeshalle']);
    update_option('sw_rh_titel', '1', false);
}, 30);

// Seitentitel: „Ruhmeshalle – Ehrenhalle“
add_filter('document_title_parts', function ($t) {
    if (is_page(SW_RH_PAGE) && ($r = sw_rh_reiter()) !== '') $t['title'] = 'Ruhmeshalle – ' . SW_RH_REITER[$r][0];
    return $t;
});
