<?php
/*
 * SW-782: Startfehler des Schankraum-Clients (Web-Patch 0031) – Geräte ohne Entwicklerwerkzeuge (iPhone) melden hierher.
 *   POST sw/v1/schankraum-fehler  {t, u, a}  (sendBeacon, text/plain; ohne Anmeldung, weil die App vor dem Login abstürzen kann)
 * Gespeichert in der Option sw_sr_fehler (letzte 40), je Absender höchstens 20 Meldungen in 10 Minuten.
 * Ansehen: wp --allow-root eval 'foreach (get_option("sw_sr_fehler", []) as $f) echo implode(" | ", $f), "\n";'
 */
defined('ABSPATH') || exit;

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-fehler', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => function (WP_REST_Request $req) {
            if (!sw_sw_on('schankraum')) return new WP_REST_Response(null, 204);
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $k = 'sw_srfe_' . md5($ip);
            $zahl = (int) get_transient($k);
            if ($zahl >= 20) return new WP_REST_Response(null, 429);
            set_transient($k, $zahl + 1, 600);
            $d = json_decode((string) $req->get_body(), true);
            if (!is_array($d)) return new WP_REST_Response(null, 400);
            $kurz = fn($x, $n) => mb_substr(wp_strip_all_tags((string) $x), 0, $n);
            $liste = (array) get_option('sw_sr_fehler', []);
            $liste[] = [wp_date('d.m. H:i:s'), $kurz($d['t'] ?? '', 1500), $kurz($d['u'] ?? '', 200), $kurz($d['a'] ?? '', 200)];
            update_option('sw_sr_fehler', array_slice($liste, -40), false);
            return new WP_REST_Response(null, 204);
        },
    ]);
});
