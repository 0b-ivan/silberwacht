<?php
/*
 * Silberwacht – Funktion „vorlesen“: Vorlese-Knopf für Ausgaben des Azeroth-Kurier.
 * Sprachausgabe im Browser (Web Speech API, speechSynthesis), deutsche Stimme bevorzugt, Tempo wählbar.
 * Der Text kommt aus dem Artikel (.sw-z) ohne Bildunterschriften und wird pro Absatz (lange Absätze pro Satzgruppe)
 * gesprochen, weil lange Äußerungen in manchen Browsern abbrechen. Kann der Browser das nicht, bleibt der Knopf unsichtbar.
 */
defined('ABSPATH') || exit;

function sw_vl_is_issue(): bool {
    if (!is_singular('post')) return false;
    $cat = defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung';
    return has_category($cat, get_queried_object_id());
}

add_filter('the_content', function ($c) {
    if (!in_the_loop() || !is_main_query() || !sw_vl_is_issue() || !sw_sw_on('vorlesen')) return $c;
    if ((int) get_the_ID() !== (int) get_queried_object_id()) return $c;
    $bar = '<div class="sw-vl" data-sw-vl hidden role="group" aria-label="Zeitung vorlesen">'
        . '<button type="button" class="sw-vl-play" data-act="play" aria-pressed="false"><span aria-hidden="true">▶</span> <span class="sw-vl-lbl">Vorlesen</span></button>'
        . '<button type="button" class="sw-vl-stop" data-act="stop" title="Anhalten und zurück zum Anfang" disabled><span aria-hidden="true">⏹</span><span class="screen-reader-text"> Stopp</span></button>'
        . '<label class="sw-vl-rate">Tempo <select data-act="rate"><option value="0.8">langsam</option><option value="1" selected>normal</option>'
        . '<option value="1.2">zügig</option><option value="1.45">schnell</option></select></label>'
        . '<span class="sw-vl-status" aria-live="polite"></span></div>';
    return $bar . $c;
}, 20);

add_action('wp_enqueue_scripts', function () {
    if (!sw_vl_is_issue() || !sw_sw_on('vorlesen')) return;
    wp_enqueue_style('sw-vl', sw_sw_asset('vorlesen.css'), [], null);
    wp_enqueue_script('sw-vl', sw_sw_asset('vorlesen.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
});
