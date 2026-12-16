<?php
/*
 * SW-779: „Welt“ in der Mitgliederliste des Schankraums (Web-Patch 0029): alle Charaktere der Welt, auch Bots, gruppiert in
 * Freunde (Kontaktliste im Spiel: character_social flags & 1 irgendeines eigenen Charakters), Im Spiel und Offline;
 * suchbar, Bots ausblendbar. Freund hinzufügen/entfernen schreibt die Kontaktliste im Spiel – für alle eigenen Charaktere der
 * Fraktion des Ziels (über die Fraktionsgrenze gibt es im Spiel keine Freunde). Ist ein eigener Charakter gerade eingeloggt,
 * sieht er die Änderung erst nach dem nächsten Einloggen (die Welt liest die Liste beim Einloggen; sie schreibt sie nie ganz neu).
 *   GET  sw/v1/schankraum-welt?q=<Name>&bots=0|1&offline=<Anzahl>
 *   POST sw/v1/schankraum-freund {guid, an}   Kopf X-Sw-Schankraum: 1 (Schutz vor fremden Seiten, erzwingt CORS-Vorabanfrage)
 * Echte Spieler: Chat-Konto nur, wenn der Charakter nicht verborgen ist (sw_sr_verborgen), und kein Ort (wie auf der Karte).
 */
defined('ABSPATH') || exit;

const SW_SRW_FREUNDE_MAX = 50;   // Kontaktliste im Spiel (3.3.5: 50 Freunde)

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-welt', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            nocache_headers();
            return new WP_REST_Response(sw_srw_liste(get_current_user_id(), trim((string) $req->get_param('q')),
                $req->get_param('bots') !== '0', max(0, min(500, (int) ($req->get_param('offline') ?? 100)))), 200);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-freund', [
        'methods' => 'POST',
        'permission_callback' => function (WP_REST_Request $req) {
            if ($req->get_header('x_sw_schankraum') !== '1') return false;
            $o = (string) $req->get_header('origin');
            if ($o !== '' && wp_parse_url($o, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) return false;
            return sw_sr_rest_leser();
        },
        'callback' => function (WP_REST_Request $req) {
            $r = sw_srw_freund(get_current_user_id(), (int) $req->get_param('guid'), rest_sanitize_boolean($req->get_param('an')));
            return new WP_REST_Response($r, isset($r['fehler']) ? 400 : 200);
        },
    ]);
});

/** Alle Charaktere der Welt (30 s zwischengespeichert, ohne Bezug auf den Betrachter). */
function sw_srw_alle(): array {
    if (is_array($c = get_transient('sw_srw_alle'))) return $c;
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return [];
    $n = sw_lm_db_names();
    // Bots = Zufallsbots + Auktionshaus-Bot; Nachtspuk-Geister und Prüfkonten gehören nicht in die Liste
    $echt = function_exists('sw_echt_sql') ? sw_echt_sql('a.username') : "(UPPER(a.username) NOT LIKE 'RNDBOT%')";
    $rows = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.level, c.gender, c.online, c.zone, a.username, NOT $echt AS bot
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.deleteDate IS NULL AND UPPER(a.username) NOT LIKE 'SPUK%' AND UPPER(a.username) NOT LIKE 'SWPRUEF%'");
    mysqli_close($db);
    // echte Spieler → Website-Konto → Chat-Konto (nur nicht verborgene Charaktere)
    $logins = [];
    foreach ($rows as $r) if (!(int) $r['bot']) $logins[strtolower((string) $r['username'])] = 0;
    foreach (array_keys($logins) as $l) { $u = get_user_by('login', $l); $logins[$l] = $u ? (int) $u->ID : 0; }
    $wpids = array_values(array_filter($logins));
    $chat = $wpids && function_exists('sw_sr_zuordnung') ? (array) (sw_sr_zuordnung([], $wpids)['nutzer'] ?? []) : [];
    $rk = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'scourge', 6 => 'tauren', 7 => 'gnome', 8 => 'troll', 10 => 'bloodelf', 11 => 'draenei'];
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $aus = [];
    foreach ($rows as $r) {
        $g = (int) $r['guid'];
        $istBot = (bool) (int) $r['bot'];
        $wp = $istBot ? 0 : ($logins[strtolower((string) $r['username'])] ?? 0);
        $kl = (defined('SW_P_CLASS') ? SW_P_CLASS : [])[(int) $r['class']] ?? ['', '#cdd2db'];
        $e = ['g' => $g, 'n' => (string) $r['name'], 's' => (int) $r['level'], 'k' => (string) $kl[0], 'f' => (string) $kl[1],
            'v' => (string) ((defined('SW_P_RACE') ? SW_P_RACE : [])[(int) $r['race']] ?? ''),
            'fr' => in_array((int) $r['race'], $allianz, true) ? 'A' : 'H', 'b' => $istBot, 'o' => (bool) (int) $r['online'],
            'bild' => isset($rk[(int) $r['race']]) ? '/zam/images/wow/icons/medium/race_' . $rk[(int) $r['race']] . '_' . ((int) $r['gender'] === 1 ? 'female' : 'male') . '.jpg' : '',
            'wp' => $wp];
        if ($istBot && (int) $r['online'] && (int) $r['zone'] && function_exists('sw_p_area')) $e['z'] = sw_p_area((int) $r['zone']);
        if ($wp && !empty($chat[$wp]) && !in_array($g, sw_sr_verborgen($wp), true)) $e['c'] = (string) $chat[$wp];
        $aus[] = $e;
    }
    set_transient('sw_srw_alle', $aus, 30);
    return $aus;
}

/** Eigene Charaktere [guid => [name, Fraktion A/H, online]] und die Freunde (guid => true) aus ihren Kontaktlisten. */
function sw_srw_eigene(int $uid): array {
    $eigene = [];
    $freunde = [];
    $guids = function_exists('sw_bp_own_chars') ? array_map('intval', array_keys(sw_bp_own_chars($uid))) : [];
    if ($guids && ($db = sw_bp_db())) {
        $n = sw_lm_db_names();
        $in = implode(',', $guids);
        $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
        foreach (sw_lm_rows($db, "SELECT guid, name, race, online FROM {$n['char']}.characters WHERE guid IN ($in)") as $r) {
            $eigene[(int) $r['guid']] = [(string) $r['name'], in_array((int) $r['race'], $allianz, true) ? 'A' : 'H', (bool) (int) $r['online']];
        }
        foreach (sw_lm_rows($db, "SELECT DISTINCT friend FROM {$n['char']}.character_social WHERE guid IN ($in) AND (flags & 1) = 1") as $r) $freunde[(int) $r['friend']] = true;
        mysqli_close($db);
    }
    return [$eigene, $freunde];
}

function sw_srw_liste(int $uid, string $q, bool $bots, int $offlineMax): array {
    [$eigene, $freunde] = sw_srw_eigene($uid);
    $q = mb_strtolower(mb_substr($q, 0, 24));
    $gruppen = ['freunde' => [], 'online' => [], 'offline' => []];
    $zahl = ['freunde' => 0, 'online' => 0, 'offline' => 0, 'bots' => 0];
    foreach (sw_srw_alle() as $e) {
        if (isset($eigene[$e['g']])) continue;
        if ($e['b']) $zahl['bots']++;
        $freund = isset($freunde[$e['g']]);
        if ((!$bots && $e['b'] && !$freund) || ($q !== '' && !str_contains(mb_strtolower($e['n']), $q))) continue;
        $gr = $freund ? 'freunde' : ($e['o'] ? 'online' : 'offline');
        $zahl[$gr]++;
        unset($e['wp']);
        $e['fd'] = $freund;
        $gruppen[$gr][] = $e;
    }
    $nachName = fn($a, $b) => strcasecmp($a['n'], $b['n']);
    usort($gruppen['freunde'], fn($a, $b) => ($b['o'] <=> $a['o']) ?: $nachName($a, $b));
    usort($gruppen['online'], fn($a, $b) => ($a['b'] <=> $b['b']) ?: $nachName($a, $b));   // echte Spieler zuerst
    usort($gruppen['offline'], fn($a, $b) => ($a['b'] <=> $b['b']) ?: (($b['s'] <=> $a['s']) ?: $nachName($a, $b)));
    $gruppen['offline'] = array_slice($gruppen['offline'], 0, $offlineMax);
    $online = array_values(array_filter($eigene, fn($x) => $x[2]));
    return ['gruppen' => $gruppen, 'zahl' => $zahl, 'eigene' => array_map(fn($x) => ['name' => $x[0], 'fraktion' => $x[1]], array_values($eigene)),
        'hinweis' => $online ? 'Eingeloggte Charaktere sehen neue Freunde nach dem nächsten Einloggen.' : ''];
}

/** Freund im Spiel hinzufügen/entfernen – für alle eigenen Charaktere der Fraktion des Ziels. */
function sw_srw_freund(int $uid, int $guid, bool $an): array {
    [$eigene] = sw_srw_eigene($uid);
    if (!$eigene) return ['fehler' => 'Du hast noch keinen Charakter im Spiel.'];
    if (isset($eigene[$guid])) return ['fehler' => 'Das ist dein eigener Charakter.'];
    $ziel = null;
    foreach (sw_srw_alle() as $e) if ($e['g'] === $guid) { $ziel = $e; break; }
    if (!$ziel) return ['fehler' => 'Charakter nicht gefunden.'];
    $meine = array_keys(array_filter($eigene, fn($x) => $x[1] === $ziel['fr']));
    if (!$meine) return ['fehler' => 'Du hast keinen Charakter der ' . ($ziel['fr'] === 'A' ? 'Allianz' : 'Horde') . ' – über die Fraktionsgrenze gibt es im Spiel keine Freunde.'];
    $db = sw_bp_db();
    if (!$db) return ['fehler' => 'Datenbank nicht erreichbar.'];
    $n = sw_lm_db_names();
    $voll = [];
    $geaendert = [];
    foreach ($meine as $g) {
        if ($an) {
            $c = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.character_social WHERE guid = $g AND (flags & 1) = 1 AND friend <> $guid")[0]['n'] ?? 0);
            if ($c >= SW_SRW_FREUNDE_MAX) { $voll[] = $eigene[$g][0]; continue; }
            mysqli_query($db, "INSERT INTO {$n['char']}.character_social (guid, friend, flags, note) VALUES ($g, $guid, 1, '')
                ON DUPLICATE KEY UPDATE flags = flags | 1");
        } else {
            mysqli_query($db, "UPDATE {$n['char']}.character_social SET flags = flags & ~1 WHERE guid = $g AND friend = $guid");
            mysqli_query($db, "DELETE FROM {$n['char']}.character_social WHERE guid = $g AND friend = $guid AND flags = 0");
        }
        $geaendert[] = $eigene[$g][0];
    }
    mysqli_close($db);
    $online = array_filter($meine, fn($g) => $eigene[$g][2]);
    return ['freund' => $an && $geaendert, 'charaktere' => $geaendert,
        'hinweis' => trim(($voll ? 'Kontaktliste voll bei ' . implode(', ', $voll) . '. ' : '')
            . ($online && $geaendert ? 'Im Spiel sichtbar nach dem nächsten Einloggen.' : ''))];
}
