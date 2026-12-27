<?php
/**
 * Plugin Name: Silberwacht – Hinweise für Administratoren
 * Description: Zeigt Administratoren oben im WordPress-Dashboard alles, was gerade nicht in Ordnung ist: fehlgeschlagene Aufgaben und volle Platte
 *              (schreibt der Verwalter nach daten/wartung/hinweise.json), fehlender Wissensindex für „Fragt Cain“, fehlende Zeitung und Fehler beim Aufruf der KI.
 * Neue Hinweise: sw_hinweis_melden('art', 'Text') und bei Erholung sw_hinweis_ok('art'); Hinweise der KI verfallen nach 24 Stunden von selbst.
 */
defined('ABSPATH') || exit;

const SW_HINWEISE_DATEI = '/srv/wartung-hinweise/hinweise.json';   // compose.yaml: ./daten/wartung, nur lesen
const SW_HINWEISE_OPTION = 'sw_hinweise';
const SW_HINWEISE_VERFALL = DAY_IN_SECONDS;

/** Einen Fehler merken (je Art einer, der neueste gewinnt). Nie werfend. */
function sw_hinweis_melden(string $art, string $text): void {
    $h = (array) get_option(SW_HINWEISE_OPTION, []);
    $h[$art] = ['text' => mb_substr($text, 0, 300), 'zeit' => time()];
    update_option(SW_HINWEISE_OPTION, $h, false);
}

/** Der Fehler dieser Art ist behoben. */
function sw_hinweis_ok(string $art): void {
    $h = (array) get_option(SW_HINWEISE_OPTION, []);
    if (!isset($h[$art])) return;
    unset($h[$art]);
    update_option(SW_HINWEISE_OPTION, $h, false);
}

/** Alle aktuellen Hinweise: [['titel' => …, 'text' => …], …] */
function sw_hinweise_alle(): array {
    $aus = [];
    // 1. vom Verwalter: Aufgaben mit Fehler, Platte
    $roh = is_readable(SW_HINWEISE_DATEI) ? json_decode((string) @file_get_contents(SW_HINWEISE_DATEI), true) : null;
    if (is_array($roh) && time() - (int) ($roh['zeit'] ?? 0) < 6 * HOUR_IN_SECONDS) {
        foreach ((array) ($roh['hinweise'] ?? []) as $x) $aus[] = ['titel' => (string) ($x['titel'] ?? $x['quelle'] ?? 'Verwalter'), 'text' => (string) ($x['text'] ?? '')];
    }
    // 2. Wissensindex für „Fragt Cain“ (bis zum ersten Lauf der Aufgabe wissen-index leer)
    if (function_exists('sw_cain_datei') && !is_readable(sw_cain_datei())) {
        $aus[] = ['titel' => 'Fragt Cain: Wissensindex fehlt', 'text' => 'Besucher bekommen nur Notantworten. Die Verwalter-Aufgabe „wissen-index“ baut ihn täglich (Server-Verwaltung → Zeitplan, oder sofort starten).'];
    }
    // 3. Zeitung von heute fehlt (sw-zeitung.php)
    if (function_exists('sw_z_fehlt') && ($fehlt = sw_z_fehlt()) !== '') $aus[] = ['titel' => 'Zeitung nicht erschienen', 'text' => $fehlt];
    // 4. Fehler beim Aufruf der KI (Schlüssel, Guthaben, Erreichbarkeit), nach 24 h verfallen
    foreach ((array) get_option(SW_HINWEISE_OPTION, []) as $art => $x) {
        if (time() - (int) ($x['zeit'] ?? 0) > SW_HINWEISE_VERFALL) continue;
        $aus[] = ['titel' => $art === 'ki' ? 'KI nicht erreichbar oder abgelehnt' : (string) $art, 'text' => (string) ($x['text'] ?? '') . ' (' . wp_date('d.m. H:i', (int) $x['zeit']) . ')'];
    }
    return $aus;
}

add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;
    $h = sw_hinweise_alle();
    if (!$h) return;
    echo '<div class="notice notice-error"><p><strong>Silberwacht: ' . count($h) . ' Hinweis' . (count($h) === 1 ? '' : 'e') . '</strong></p><ul style="list-style:disc;margin-left:1.5em">';
    foreach ($h as $x) echo '<li><strong>' . esc_html($x['titel']) . '</strong>' . ($x['text'] !== '' ? ': ' . esc_html($x['text']) : '') . '</li>';
    echo '</ul></div>';
});

/** WP-CLI: wp sw-hinweise  – dieselbe Liste auf der Kommandozeile. */
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-hinweise', function () {
        $h = sw_hinweise_alle();
        if (!$h) { WP_CLI::success('Keine Hinweise.'); return; }
        foreach ($h as $x) WP_CLI::log('- ' . $x['titel'] . ($x['text'] !== '' ? ': ' . $x['text'] : ''));
        WP_CLI::warning(count($h) . ' Hinweis(e).');
    });
}
