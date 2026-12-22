<?php
/**
 * Schankraum ↔ Spiel für das Chatfenster (SW-758, SW-759): Flüstern an Bots und Gebietschat.
 *
 *   POST sw/v1/schankraum-botfluestern  {guid, name, text}   Flüstern des Hauptcharakters an einen Bot
 *   GET  sw/v1/schankraum-botfluestern  ?seit=<ms>           eigene Flüstergespräche mit Bots (beide Richtungen)
 *   GET  sw/v1/schankraum-gebiet        ?zone=<id>&seit=<id> Zeilen aus „Allgemein – <Gebiet>“, nur wo ein eigener Charakter steht
 *   POST sw/v1/schankraum-gebiet        {zone, text}         in den Gebietskanal schreiben
 *
 * Weg: Website → Redis sw:schankraum:ein → mod-sw-schankraum (Welt) → pbc bzw. Kanalmitglieder; zurück über
 * sw:schankraum:aus → werkzeuge/schankraum_bruecke.py → Strom sw:schankraum:gebiet:<fraktion>:<zone> bzw. Liste
 * sw:schankraum:bf:<Website-ID>. Vertrag: docs/schankraum-bruecke.md (Abschnitt SW-758/759).
 *
 * Schalter: Option sw_sr_spielwege (aus | vorschau | an), Vorgabe vorschau. Dazu Welt (SwSchankraum.Gebiete,
 * SwSchankraum.BotFluestern) und Brücke ("bruecke_gebiete"). Entscheidung User 12.12.: Gebietschat zeigt Bots und
 * echte Spieler mit Namen, nur für Angemeldete mit Schankraum-Zugang, nur die eigene Fraktion.
 */

if (!defined('ABSPATH')) exit;

function sw_srsp_an(): bool {
    $w = (string) get_option('sw_sr_spielwege', 'vorschau');
    if ($w === 'an') return true;
    return $w === 'vorschau' && function_exists('sw_sw_previewer') && sw_sw_previewer();
}

function sw_srsp_redis(): ?Redis {
    static $r = null;
    if ($r) return $r;
    $host = getenv('SW_REDIS_HOST');
    if (!$host || !class_exists('Redis')) return null;
    try {
        $x = new Redis();
        if (!$x->connect($host, (int) (getenv('SW_REDIS_PORT') ?: 6379), 0.3, null, 0, 0.5)) return null;
        return $r = $x;
    } catch (Throwable $e) {
        return null;
    }
}

/** Hauptcharakter des Kontos (wie sw_sr_person): [guid, name, fraktion 0|1] oder null. */
function sw_srsp_held(int $uid): ?array {
    $chars = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    $wahl = (int) get_user_meta($uid, 'sw_tav_held_wahl', true);
    $main = $chars[$wahl] ?? (reset($chars) ?: null);
    if (!$main) return null;
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    return ['guid' => (int) $main['guid'], 'name' => (string) $main['name'],
        'fraktion' => in_array((int) $main['race'], $allianz, true) ? 0 : 1];
}

/** Der eigene Charakter, der in diesem Gebiet steht (Hauptcharakter zuerst); die Spielleitung darf überall. null = wie im Spiel nicht in diesem Kanal. */
function sw_srsp_held_in(int $uid, int $zone): ?array {
    $held = sw_srsp_held($uid);
    $da = array_values(array_filter(sw_sr_orte($uid) ?? [], fn($o) => $o['zone'] === $zone));
    foreach ($da as $o) if ($held && $o['guid'] === $held['guid']) return $held;
    if ($da) return $da[0];
    return $held && sw_sr_person($uid)['rolle'] !== 'spieler' ? $held : null;
}

/** Text für eine Tab-Zeile: Steuerzeichen und Tabs raus, höchstens 240 Zeichen. */
function sw_srsp_text($t): string {
    $t = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $t));
    return mb_substr($t, 0, 240);
}

function sw_srsp_recht(): bool {
    return function_exists('sw_sr_rest_leser') && sw_sr_rest_leser() && sw_srsp_an();
}

/** Schreiben nur mit REST-Nonce (Schutz vor fremden Seiten, die mit dem Anmelde-Cookie posten). */
function sw_srsp_schreibrecht(WP_REST_Request $q): bool {
    return sw_srsp_recht() && wp_verify_nonce((string) $q->get_header('x_wp_nonce'), 'wp_rest');
}

function sw_srsp_fehler(string $text, int $code = 400): WP_REST_Response {
    return new WP_REST_Response(['fehler' => $text], $code);
}

/** Höchstens eine Nachricht je Konto und 2 s (Spielwege gemeinsam). */
function sw_srsp_takt(Redis $r, int $uid): bool {
    return (bool) $r->set('sw:schankraum:takt:' . $uid, '1', ['nx', 'ex' => 2]);
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-botfluestern', [
        [
            'methods' => 'GET', 'permission_callback' => 'sw_srsp_recht',
            'callback' => function (WP_REST_Request $q) {
                $uid = get_current_user_id();
                $r = sw_srsp_redis();
                if (!$r) return sw_srsp_fehler('Gerade keine Verbindung zur Welt.', 503);
                $seit = (int) $q->get_param('seit');
                $aus = [];
                foreach ((array) $r->lRange('sw:schankraum:bf:' . $uid, 0, -1) as $roh) {
                    $e = json_decode((string) $roh, true);
                    if (is_array($e) && (int) ($e['t'] ?? 0) > $seit) $aus[] = $e;
                }
                // SW-826: der volle Chat (gleiche Adresse, kein WP-Seitenrahmen) holt sich hier das REST-Nonce fürs Schreiben;
                // fremde Seiten können die Antwort nicht lesen
                return new WP_REST_Response(['zeilen' => $aus, 'nonce' => wp_create_nonce('wp_rest')], 200, ['Cache-Control' => 'no-store']);
            },
        ],
        [
            'methods' => 'POST', 'permission_callback' => 'sw_srsp_schreibrecht',
            'callback' => function (WP_REST_Request $q) {
                $uid = get_current_user_id();
                $held = sw_srsp_held($uid);
                if (!$held) return sw_srsp_fehler('Zum Flüstern brauchst du einen Charakter im Spiel.');
                $bot = (int) $q->get_param('guid');
                $text = sw_srsp_text($q->get_param('text'));
                $name = mb_substr(preg_replace('/[^\p{L}\p{M}\' -]/u', '', (string) $q->get_param('name')), 0, 24);
                if ($bot <= 0 || $text === '') return sw_srsp_fehler('Wem und was?');
                $r = sw_srsp_redis();
                if (!$r) return sw_srsp_fehler('Gerade keine Verbindung zur Welt.', 503);
                if (sw_sr_stumm($uid) > 0) return sw_srsp_fehler('Du bist im Spiel stummgeschaltet und kannst hier gerade nicht schreiben.', 403);
                if (!sw_srsp_takt($r, $uid)) return sw_srsp_fehler('Etwas langsamer, bitte.', 429);
                $r->rPush('sw:schankraum:ein', implode("\t", ['botfluestern', $bot, $held['guid'], $held['fraktion'], $held['name'], $text]));
                $r->lTrim('sw:schankraum:ein', -500, -1);
                $r->set('sw:schankraum:bfziel:' . $held['guid'], (string) $uid, ['ex' => 7200]);
                $e = ['t' => (int) round(microtime(true) * 1000), 'von' => 'ich', 'guid' => $bot, 'name' => $name, 'ich' => $held['name'], 'text' => $text];
                $k = 'sw:schankraum:bf:' . $uid;
                $r->rPush($k, wp_json_encode($e, JSON_UNESCAPED_UNICODE));
                $r->lTrim($k, -60, -1);
                $r->expire($k, 7 * 86400);
                return new WP_REST_Response(['zeile' => $e], 200);
            },
        ],
    ]);

    register_rest_route('sw/v1', '/schankraum-gebiet', [
        [
            'methods' => 'GET', 'permission_callback' => 'sw_srsp_recht',
            'callback' => function (WP_REST_Request $q) {
                $zone = (int) $q->get_param('zone');
                if ($zone <= 0) return sw_srsp_fehler('Welches Gebiet?');
                $held = sw_srsp_held_in(get_current_user_id(), $zone);
                if (!$held) return sw_srsp_fehler('Den Gebietschat siehst du wie im Spiel nur dort, wo einer deiner Charaktere steht.', 403);
                $r = sw_srsp_redis();
                if (!$r) return sw_srsp_fehler('Gerade keine Verbindung zur Welt.', 503);
                $k = 'sw:schankraum:gebiet:' . $held['fraktion'] . ':' . $zone;
                $seit = (string) $q->get_param('seit');
                $roh = preg_match('/^\d+-\d+$/', $seit) ? $r->xRange($k, '(' . $seit, '+', 100) : array_reverse((array) $r->xRevRange($k, '+', '-', 40), true);
                $zeilen = [];
                foreach ((array) $roh as $id => $f) {
                    $zeilen[] = ['id' => (string) $id, 't' => (int) ($f['t'] ?? 0), 'name' => (string) ($f['name'] ?? ''),
                        'bot' => (int) ($f['bot'] ?? 0), 'klasse' => (int) ($f['klasse'] ?? 0), 'web' => (int) ($f['web'] ?? 0),
                        'ort' => (string) ($f['ort'] ?? ''), 'text' => (string) ($f['text'] ?? '')];
                }
                $ort = function_exists('sw_p_area') ? sw_p_area($zone) : '';
                return new WP_REST_Response(['zeilen' => $zeilen, 'ort' => $ort], 200, ['Cache-Control' => 'no-store']);
            },
        ],
        [
            'methods' => 'POST', 'permission_callback' => 'sw_srsp_schreibrecht',
            'callback' => function (WP_REST_Request $q) {
                $uid = get_current_user_id();
                $zone = (int) $q->get_param('zone');
                $text = sw_srsp_text($q->get_param('text'));
                if ($zone <= 0 || $text === '') return sw_srsp_fehler('Wo und was?');
                $held = sw_srsp_held_in($uid, $zone);
                if (!$held) return sw_srsp_fehler('In den Gebietschat schreibst du wie im Spiel nur dort, wo einer deiner Charaktere steht.', 403);
                $r = sw_srsp_redis();
                if (!$r) return sw_srsp_fehler('Gerade keine Verbindung zur Welt.', 503);
                if (sw_sr_stumm($uid) > 0) return sw_srsp_fehler('Du bist im Spiel stummgeschaltet und kannst hier gerade nicht schreiben.', 403);
                if (!sw_srsp_takt($r, $uid)) return sw_srsp_fehler('Etwas langsamer, bitte.', 429);
                $r->rPush('sw:schankraum:ein', implode("\t", ['gebiet', $zone, 'allgemein', $held['fraktion'], $held['name'], $text]));
                $r->lTrim('sw:schankraum:ein', -500, -1);
                // Die Welt schickt Website-Zeilen nicht zurück (Systemnachricht, kein Say): selbst in den Strom
                $k = 'sw:schankraum:gebiet:' . $held['fraktion'] . ':' . $zone;
                $id = $r->xAdd($k, '*', ['t' => (int) round(microtime(true) * 1000), 'name' => $held['name'], 'guid' => $held['guid'],
                    'bot' => 0, 'web' => 1, 'klasse' => 0, 'zone' => $zone, 'ort' => '', 'text' => $text], 150, true);
                $r->expire($k, 86400);
                return new WP_REST_Response(['id' => (string) $id], 200);
            },
        ],
    ]);
});
