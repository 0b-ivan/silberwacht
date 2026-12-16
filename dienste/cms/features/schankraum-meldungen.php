<?php
/**
 * SW-710 (Teil 1): Warnungen der Verwaltung in den Schankraum-Kanal „Spielleitung“.
 *
 * Die Verwaltung (dienste/dashboard, alertLogger) schickt jede Warnung an POST sw/v1/schankraum-meldung
 * (Kopf X-SW-Token wie beim Erweiterungswechsel). Hier wird sie deutsch formuliert und als Systemnutzer „Silberwacht“
 * in den Kanal „Spielleitung“ geschrieben – sofort beim Eingang; was nicht
 * durchgeht (Schankraum aus, Sitzung belegt), holt WP-Cron nach, höchstens eine Stunde lang.
 *
 * - Arten: server_crash, server_stop, server_online, threshold, latency, agent_disconnect; je Art an/aus (Option
 *   sw_srm_arten, Häkchen auf der Seite „Schankraum“ der Verwaltung, GET/PUT sw/v1/schankraum-meldungen).
 * - Neustart = eine Meldung: Ein „heruntergefahren“ wartet bis zu SW_SRM_NEUSTART_MIN Minuten. Kommt der Server in der Zeit
 *   wieder, steht nur „neu gestartet (x min)“ im Kanal; sonst „ist seit x min aus“. Absturz meldet sofort.
 * - Schalter: Option sw_srm_an (aus | an, Vorgabe aus; Knopf auf der Seite „Schankraum“) und Website-Schalter „schankraum“ nicht aus. Der Kanal ist nur für
 *   die Spielleitung sichtbar, darum reicht „vorschau“.
 */

if (!defined('ABSPATH')) exit;

const SW_SRM_ARTEN = [
    'server_crash'     => 'Absturz',
    'server_stop'      => 'Heruntergefahren / Neustart',
    'server_online'    => 'Wieder online',
    'threshold'        => 'CPU / Speicher über der Grenze',
    'latency'          => 'Hohe Latenz',
    'agent_disconnect' => 'Server-Agent getrennt',
];
const SW_SRM_NEUSTART_MIN = 10;

function sw_srm_an(): bool {
    return get_option('sw_srm_an', 'aus') === 'an' && function_exists('sw_sw_state') && sw_sw_state('schankraum') !== 'aus'
        && function_exists('sw_srb_sitzung') && function_exists('sw_srb_spielleitung');
}

/** Arten an/aus; fehlende Arten sind an. */
function sw_srm_arten(): array {
    $o = (array) get_option('sw_srm_arten', []);
    $aus = [];
    foreach (SW_SRM_ARTEN as $k => $_) $aus[$k] = !array_key_exists($k, $o) || (bool) $o[$k];
    return $aus;
}

/** Protokoll: letzte 30 Meldungen (neueste zuerst). */
function sw_srm_log(string $msg): void {
    $log = (array) get_option('sw_srm_log', []);
    array_unshift($log, wp_date('j.n. H:i:s') . ' – ' . mb_substr($msg, 0, 300));
    update_option('sw_srm_log', array_slice($log, 0, 30), false);
}

function sw_srm_dauer(int $s): string {
    $m = max(1, (int) round($s / 60));
    return $m < 60 ? $m . ' min' : intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
}

/** Warnung der Verwaltung → [Titel, Text, Farbe] oder null (nicht melden). */
function sw_srm_text(string $art, string $stufe, string $titel, string $text, array $meta): ?array {
    $server = (string) ($meta['server'] ?? '');
    $name = $server === 'authserver' ? 'Anmeldeserver' : ($server === '' ? 'Server' : 'Welt');
    if (preg_match('/^(.+?) (?:went offline|is online|heruntergefahren|wird neu gestartet)/u', $titel, $m)) $name = $m[1];
    switch ($art) {
        case 'server_crash':
            return ['⛔ ' . $name . ' abgestürzt', $name . ' ist unerwartet ausgefallen (kein geplantes Herunterfahren). Die Verwaltung startet ihn neu, wenn der Neustart-Plan das vorsieht.', '#C0392B'];
        case 'server_stop':
            return ['⏸ ' . $name . ' ' . (str_contains($titel, 'neu gestartet') ? 'wird neu gestartet' : 'heruntergefahren'), $text !== '' ? $text : 'Sauber heruntergefahren.', '#7F8C8D'];
        case 'server_online':
            return ['✅ ' . $name . ' ist online', 'Der Server nimmt wieder Verbindungen an.', '#27AE60'];
        case 'threshold':
            $text = strtr($text, ['CPU usage at' => 'CPU-Last', 'Memory usage at' => 'Speicher', 'above' => 'über', 'for 5+ minutes' => 'seit mehr als 5 Minuten',
                'CPU usage reached' => 'CPU-Last erreicht', 'Memory usage reached' => 'Speicher erreicht', 'threshold' => 'Grenze']);
            return ['⚠️ ' . (stripos($titel, 'mem') !== false ? 'Speicher' : 'CPU') . ' über der Grenze', $text, '#E67E22'];
        case 'latency':
            return [($stufe === 'critical' ? '⛔' : '⚠️') . ' Hohe Latenz', $text !== '' ? $text : $titel, $stufe === 'critical' ? '#C0392B' : '#E67E22'];
        case 'agent_disconnect':
            return ['⛔ Server-Agent getrennt', 'Die Verwaltung hat die Verbindung zum Agenten verloren – Welt und Anmeldeserver laufen gerade unbeaufsichtigt.', '#C0392B'];
    }
    return null;
}

/** Eine Meldung annehmen (REST). Neustart-Logik hier, das Senden macht der Cron-Lauf. */
function sw_srm_annehmen(string $art, string $stufe, string $titel, string $text, array $meta): string {
    if (!array_key_exists($art, SW_SRM_ARTEN)) return 'unbekannte Art';
    if (!sw_srm_an()) return 'aus';
    $arten = sw_srm_arten();
    $schluessel = (string) ($meta['server'] ?? 'server');
    $offen = (array) get_option('sw_srm_stopp', []);   // server → [zeit, titel, text]

    if ($art === 'server_stop') {
        if (!$arten['server_stop']) return 'Art aus';
        $offen[$schluessel] = ['zeit' => time(), 'titel' => $titel, 'text' => $text];
        update_option('sw_srm_stopp', $offen, false);
        wp_schedule_single_event(time() + SW_SRM_NEUSTART_MIN * 60 + 5, 'sw_srm_stopp_pruefen', [$schluessel]);
        return 'wartet auf Neustart';
    }
    if ($art === 'server_online' && isset($offen[$schluessel])) {
        $s = $offen[$schluessel];
        unset($offen[$schluessel]);
        update_option('sw_srm_stopp', $offen, false);
        if (!$arten['server_stop'] && !$arten['server_online']) return 'Art aus';
        $tx = sw_srm_text('server_online', 'info', $titel, '', $meta);
        $name = trim(preg_replace('/^✅ | ist online$/u', '', $tx[0]));
        return sw_srm_einreihen('🔄 ' . $name . ' neu gestartet', 'Wieder online nach ' . sw_srm_dauer(time() - (int) $s['zeit']) . '. ' . $s['text'], '#2E86C1');
    }
    if (!$arten[$art]) return 'Art aus';
    $tx = sw_srm_text($art, $stufe, $titel, $text, $meta);
    return $tx ? sw_srm_einreihen($tx[0], $tx[1], $tx[2]) : 'nicht gemeldet';
}

function sw_srm_einreihen(string $titel, string $text, string $farbe): string {
    $w = (array) get_option('sw_srm_warte', []);
    $w[] = ['titel' => $titel, 'text' => $text, 'farbe' => $farbe, 'zeit' => time()];
    update_option('sw_srm_warte', array_slice($w, -20), false);
    // Gleich senden (WP-Cron hängt bei vielen Läufen Minuten hinterher); sendet schon jemand, nimmt der die Meldung mit
    if (!get_transient('sw_srm_sendet')) { do_action('sw_srm_senden'); return (array) get_option('sw_srm_warte', []) ? 'eingereiht' : 'gemeldet'; }
    if (!wp_next_scheduled('sw_srm_senden')) wp_schedule_single_event(time() + 30, 'sw_srm_senden');
    return 'eingereiht';
}

add_action('sw_srm_stopp_pruefen', function ($schluessel) {
    $offen = (array) get_option('sw_srm_stopp', []);
    if (!isset($offen[$schluessel])) return;   // inzwischen wieder online
    $s = $offen[$schluessel];
    if (time() - (int) $s['zeit'] < SW_SRM_NEUSTART_MIN * 60) return;
    unset($offen[$schluessel]);
    update_option('sw_srm_stopp', $offen, false);
    $tx = sw_srm_text('server_stop', 'info', (string) $s['titel'], (string) $s['text'], ['server' => $schluessel]);
    sw_srm_einreihen(str_replace('wird neu gestartet', 'heruntergefahren', $tx[0]), 'Seit ' . sw_srm_dauer(time() - (int) $s['zeit']) . ' aus. ' . $tx[1], '#7F8C8D');
});

/** Wartende Meldungen in den Kanal „Spielleitung“ (alle in einer Sitzung, höchstens 20 s). */
add_action('sw_srm_senden', function () {
    $w = (array) get_option('sw_srm_warte', []);
    if (!$w) return;
    if (!sw_srm_an()) { delete_option('sw_srm_warte'); return; }
    if (get_transient('sw_srm_sendet')) return;
    set_transient('sw_srm_sendet', 1, 40);
    $start = microtime(true);
    $t = '';
    try {
        if (!sw_srb_sitzung($t)) { sw_srm_log('Anmeldung des Systemnutzers fehlgeschlagen – Meldungen warten'); return; }
        $kanal = sw_srb_spielleitung($t);
        if ($kanal === '') { sw_srm_log('Kanal „Spielleitung“ nicht gefunden – Meldungen warten'); return; }
        while ($w && microtime(true) - $start < 20) {
            $m = $w[0];
            $ok = sw_srb_senden($t, $kanal, ['embeds' => [['title' => mb_substr($m['titel'], 0, 100), 'colour' => $m['farbe'],
                'description' => mb_substr($m['text'] . "\n" . wp_date('j.n.Y H:i', (int) $m['zeit']), 0, 1800)]]]);
            if (!$ok) {
                sw_srm_log('Senden fehlgeschlagen: ' . $m['titel']);
                delete_option('sw_srb_kanal_sl');   // Kanal neu suchen (Stunde null)
                break;
            }
            sw_srm_log('Gemeldet: ' . $m['titel']);
            array_shift($w);
            update_option('sw_srm_warte', $w, false);
        }
    } catch (Throwable $e) {
        sw_srm_log('Abgebrochen: ' . $e->getMessage());
    } finally {
        delete_transient('sw_srm_sendet');
        $w = (array) get_option('sw_srm_warte', []);
        if ($t !== '') { try { sw_sr_api('POST', '/auth/session/logout', null, $t); } catch (Throwable $e) {} }
    }
    if ($w && (time() - (int) $w[0]['zeit']) < 3600 && !wp_next_scheduled('sw_srm_senden')) wp_schedule_single_event(time() + 60, 'sw_srm_senden');
});

add_action('rest_api_init', function () {
    $ok = fn(WP_REST_Request $r) => function_exists('sw_erw_rest_ok') && sw_erw_rest_ok($r);
    register_rest_route('sw/v1', '/schankraum-meldung', [
        'methods' => 'POST',
        'permission_callback' => $ok,
        'callback' => function (WP_REST_Request $r) {
            $meta = $r->get_param('meta');
            $erg = sw_srm_annehmen(substr((string) $r->get_param('art'), 0, 40), substr((string) $r->get_param('stufe'), 0, 10),
                mb_substr((string) $r->get_param('titel'), 0, 200), mb_substr((string) $r->get_param('text'), 0, 1000), is_array($meta) ? $meta : []);
            return new WP_REST_Response(['ergebnis' => $erg], 200);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-meldungen', [
        [
            'methods' => 'GET',
            'permission_callback' => $ok,
            'callback' => fn() => new WP_REST_Response(['an' => get_option('sw_srm_an', 'aus') === 'an', 'wirksam' => sw_srm_an(),
                'arten' => sw_srm_arten(), 'namen' => SW_SRM_ARTEN, 'log' => (array) get_option('sw_srm_log', []),
                'warte' => count((array) get_option('sw_srm_warte', []))], 200),
        ],
        [
            'methods' => 'PUT',
            'permission_callback' => $ok,
            'callback' => function (WP_REST_Request $r) {   // Häkchen je Art; „an“ nur auf ausdrücklichen Klick (Seite Schankraum)
                if ($r->has_param('an')) update_option('sw_srm_an', $r->get_param('an') ? 'an' : 'aus', false);
                $neu = [];
                foreach ((array) $r->get_param('arten') as $k => $v) if (array_key_exists($k, SW_SRM_ARTEN)) $neu[$k] = (bool) $v;
                update_option('sw_srm_arten', $neu + sw_srm_arten(), false);
                return new WP_REST_Response(['an' => get_option('sw_srm_an', 'aus') === 'an', 'arten' => sw_srm_arten()], 200);
            },
        ],
    ]);
});
