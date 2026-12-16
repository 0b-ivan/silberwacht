<?php
/**
 * Schankraum-Befehle (SW-746): /wer, /status, /bug, /hilfe aus dem Chat.
 *
 *   POST sw/v1/schankraum-befehl   nur mit X-Sw-Schluessel (= SW_SCHANKRAUM_TOR, wie schankraum-konten)
 *        {"befehl": "wer|status|bug|hilfe", "text": "…", "wp": <Website-ID des Schreibers>, "name": "…", "kanal": "…"}
 *   → {"antwort": "<Markdown für die Direktnachricht>"}
 *
 * Die Brücke (werkzeuge/schankraum_bruecke.py, Schalter "bruecke_befehle") erkennt Befehle in allen Kanälen der Haupthalle und
 * in Direktnachrichten an „Silberwacht“, löscht sie und schickt die Antwort als Direktnachricht (Entscheidung 12.12.).
 * Datenschutz wie Ranglisten: echte Spieler mit Charaktername und Stufe für angemeldete Chat-Nutzer, nie mit Ort
 * (die Karte zeigt echte Spieler nicht); Spielleiter-Konten und Bots nicht, Bots nur als Summe.
 */
defined('ABSPATH') || exit;

const SW_SRB_ALLIANZ = [1, 3, 4, 7, 11];   // Mensch, Zwerg, Nachtelf, Gnom, Draenei

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-befehl', [
        'methods' => 'POST',
        'permission_callback' => function (WP_REST_Request $req) {
            $soll = sw_sr_env('SW_SCHANKRAUM_TOR');
            return strlen($soll) >= 16 && hash_equals($soll, (string) $req->get_header('x_sw_schluessel'));
        },
        'callback' => function (WP_REST_Request $req) {
            $p = (array) $req->get_json_params();
            $befehl = sanitize_key((string) ($p['befehl'] ?? ''));
            $text = trim(wp_strip_all_tags((string) ($p['text'] ?? '')));
            $wp = (int) ($p['wp'] ?? 0);
            $name = mb_substr(sanitize_text_field((string) ($p['name'] ?? '')), 0, 64);
            $kanal = mb_substr(sanitize_text_field((string) ($p['kanal'] ?? '')), 0, 64);
            switch ($befehl) {
                case 'wer':    $a = sw_srb_wer(); break;
                case 'status': $a = sw_srb_status(); break;
                case 'bug':    $a = sw_srb_bug($text, $wp, $name, $kanal); break;
                default:       $a = sw_srb_hilfe();
            }
            return new WP_REST_Response(['antwort' => $a], 200);
        },
    ]);
});

function sw_srb_hilfe(): string {
    return "**Befehle im Schankraum** (die Antwort kommt immer als Direktnachricht, nur du siehst sie)\n"
        . "- `/wer` – wer gerade im Spiel ist\n- `/status` – Zustand der Welt\n- `/bug <Text>` – Fehler oder Idee melden (geht aufs Arbeitsbrett)\n"
        . "- Im Spiel: `.sr <Name> <Text>` flüstert in den Schankraum.";
}

function sw_srb_wer(): string {
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return 'Die Welt ist gerade nicht erreichbar.';
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT c.name, c.level, c.race FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['auth']}.account_access aa ON aa.id = a.id AND aa.gmlevel > 0
        WHERE c.online = 1 AND UPPER(a.username) NOT LIKE 'RNDBOT%' AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$' AND aa.id IS NULL
        ORDER BY c.level DESC, c.name LIMIT 200");
    $bots = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.online = 1 AND UPPER(a.username) LIKE 'RNDBOT%'");
    mysqli_close($db);
    $nb = (int) ($bots[0]['n'] ?? 0);
    if (!$rows) return 'Gerade ist niemand im Spiel' . ($nb ? ' – nur ' . number_format_i18n($nb) . ' Bots.' : '.');
    $seiten = ['Allianz' => [], 'Horde' => []];
    foreach ($rows as $r) {
        $seiten[in_array((int) $r['race'], SW_SRB_ALLIANZ, true) ? 'Allianz' : 'Horde'][] = $r['name'] . ' (' . (int) $r['level'] . ')';
    }
    $h = '**Im Spiel: ' . count($rows) . ' ' . 'Spieler' . '**' . ($nb ? ', dazu ' . number_format_i18n($nb) . ' Bots' : '') . "\n";
    foreach ($seiten as $s => $l) if ($l) $h .= "- {$s}: " . implode(', ', $l) . "\n";
    return rtrim($h);
}

function sw_srb_dauer(int $s): string {
    $t = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    return $t ? "{$t} T {$h} h" : ($h ? "{$h} h {$m} min" : "{$m} min");
}

function sw_srb_status(): string {
    $live = function_exists('sw_ss_live') ? sw_ss_live() : [];
    $r = $live[1] ?? (reset($live) ?: null);
    $z = function_exists('sw_gs_stand') ? sw_gs_stand() : [];
    $zeitalter = ($z['zeitalter'] ?? '') . (!empty($z['kapitel']) ? ' – „' . $z['kapitel'] . '“' : '');
    if (!$r || empty($r['up'])) return '**Die Welt ist gerade nicht erreichbar.**' . ($zeitalter ? "\nZeitalter: {$zeitalter}" : '');
    $on = $r['online'] ?? null;
    // uptime schreibt der Authserver nur alle paar Minuten fort; ab dem Start gerechnet stimmt es sofort
    $laeuft = max((int) $r['uptime'], !empty($r['start']) ? time() - (int) $r['start'] : 0);
    $h = '**Die Welt läuft** seit ' . sw_srb_dauer($laeuft);
    if (is_array($on)) $h .= ' · ' . number_format_i18n((int) $on['spieler']) . ' Spieler, ' . number_format_i18n((int) $on['bots']) . ' Bots';
    if ($zeitalter) $h .= "\nZeitalter: {$zeitalter}";
    return $h;   // ohne Link: die Website schreibt eigene Adressen auf den Host der Anfrage um (sw-site.php), für die Brücke „web“
}

function sw_srb_bug(string $text, int $wp, string $name, string $kanal): string {
    if (mb_strlen($text) < 5) return 'So geht es: `/bug <was passiert ist>` – zum Beispiel `/bug Der Händler in Goldhain verkauft nichts`.';
    if (!function_exists('sw_ag_create')) return 'Das Arbeitsbrett ist gerade nicht erreichbar.';
    $sperre = 'sw_srb_bug_' . ($wp ?: md5($name));
    if (get_transient($sperre)) return 'Bitte warte eine Minute bis zur nächsten Meldung.';
    $text = mb_substr($text, 0, 2000);
    $x = sw_ag_create(['titel' => sw_ag_titel_aus($text), 'text' => $text . "\n\n— aus dem Schankraum" . ($kanal ? " (#{$kanal})" : '') . ($name ? " von {$name}" : ''),
        'art' => sw_ag_art_aus($text), 'status' => 'eingang'], 'Schankraum', ['quelle' => 'schankraum', 'spieler' => $name,
        'log' => 'aus dem Schankraum' . ($name ? ' von ' . $name : '')]);
    if (is_wp_error($x)) return 'Die Meldung ging nicht durch: ' . $x->get_error_message();
    set_transient($sperre, 1, MINUTE_IN_SECONDS);
    return 'Danke! Deine Meldung steht als **' . sw_ag_nr((int) $x['id']) . '** auf dem Arbeitsbrett.';
}
