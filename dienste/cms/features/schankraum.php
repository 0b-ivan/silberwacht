<?php
/*
 * Funktion „schankraum“ (SW-700): Ausweis für den Chat unter /schankraum/ (Stoat-Fork, SW-698).
 * Caddy (dienste/web/schankraum.caddy) fragt hier per forward_auth nach (GET /wp-json/sw/v1/schankraum-tor). Die Adresse
 * gibt es nur, solange diese Datei geladen ist – ist die Funktion aus, antwortet WordPress 404 und Caddy sperrt (kein
 * „offen bei Fehler“ wie bei ?sw_gate=…, wo die Startseite mit 200 antworten würde):
 *   - nicht auf der Website angemeldet: Seitenaufruf → WordPress-Anmeldung mit Rücksprung, API → 401
 *   - angemeldet, aber Schankraum für ihn noch nicht offen (Schalter vorschau = nur Admins/Vorschau-Schlüssel) → 403
 *   - sonst 200 mit X-Sw-Nutzer (WordPress-ID), X-Sw-Name (Anzeigename, rawurlencode), X-Sw-Rolle (admin|spielleitung|
 *     spieler) und X-Sw-Fraktion (allianz|horde|leer, vom Main) – Abgleich bei jeder Anmeldung (SW-701).
 *     Caddy reicht diese Köpfe nur an POST /auth/session/silberwacht weiter, das Backend legt daraus Konto und Sitzung an.
 * Schalter aus: Datei wird nicht geladen → 404 → kein Zugang zum Chat.
 */
defined('ABSPATH') || exit;

add_action('plugins_loaded', function () {
    if (rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/') !== '/wp-json/sw/v1/schankraum-tor') return;
    nocache_headers();
    $uri = (string) ($_SERVER['HTTP_X_FORWARDED_URI'] ?? '/');
    $ist_seite = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');

    $uid = (int) wp_validate_auth_cookie('', 'logged_in');
    if (!$uid) {
        if ($ist_seite) {
            wp_redirect(wp_login_url(home_url('/schankraum' . $uri)), 302, 'SW');
            exit;
        }
        status_header(401);
        exit;
    }
    wp_set_current_user($uid);

    if (!sw_sw_on('schankraum')) {
        $titel = 'Der Schankraum ist noch geschlossen';
        $text = sw_sw_state('schankraum') === 'an'
            ? '<p>Der Schankraum öffnet sich, sobald du im Spiel deinen ersten Charakter angelegt hast.</p>'
            : '<p>Der Chat wird gerade eingerichtet und ist bald für alle offen.</p>';
        if ($ist_seite && function_exists('sw_apps_page')) sw_apps_page($titel, $text, 403);
        status_header(403);
        exit;
    }

    $p = sw_sr_person($uid);
    if ($p['gesperrt']) {
        $titel = 'Dein Konto ist gesperrt';
        $text = '<p>Solange dein Spielkonto gesperrt ist, bleibt auch der Schankraum zu.</p>';
        if ($ist_seite && function_exists('sw_apps_page')) sw_apps_page($titel, $text, 403);
        status_header(403);
        exit;
    }

    status_header(200);
    header('X-Sw-Nutzer: ' . $uid);
    header('X-Sw-Name: ' . rawurlencode($p['name']));
    header('X-Sw-Rolle: ' . $p['rolle']);
    header('X-Sw-Fraktion: ' . $p['fraktion']);
    header('X-Sw-Gilden: ' . rawurlencode(implode('|', $p['gilden'])));
    exit;
});

/**
 * Wer ist das im Schankraum (SW-701, Konzept 13.1): Anzeigename = Tavernenname, sonst Name des Mains, sonst WordPress-Name.
 * Main = in der Taverne gewählter Held, sonst der Charakter mit der höchsten Stufe. Fraktion kommt vom Main.
 * Spielleitung ab GM-Stufe 2, Verwaltung = Website-Admin.
 */
function sw_sr_person(int $uid): array {
    $u = get_userdata($uid);
    $chars = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];   // guid => Zeile, höchste Stufe zuerst
    $wahl = (int) get_user_meta($uid, 'sw_tav_held_wahl', true);
    $main = $chars[$wahl] ?? (reset($chars) ?: null);

    $tav = trim((string) get_user_meta($uid, 'sw_tav_name', true));
    $name = $tav !== '' ? $tav : ($main ? (string) $main['name'] : ($u ? ($u->display_name ?: $u->user_login) : ''));

    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $fraktion = $main ? (in_array((int) $main['race'], $allianz, true) ? 'allianz' : 'horde') : '';

    $gm = function_exists('sw_apps_gm_level') ? sw_apps_gm_level($uid) : 0;
    $rolle = user_can($uid, 'manage_options') ? 'admin' : ($gm >= 2 ? 'spielleitung' : 'spieler');

    // Gilden aller Charaktere (Konzept 13.3) und Sperre des Spielkontos (SW-701)
    $gilden = [];
    $gesperrt = false;
    $geschlecht = 0;
    if ($u && function_exists('sw_bp_db') && ($db = sw_bp_db())) {
        $n = sw_lm_db_names();
        $login = mysqli_real_escape_string($db, strtoupper($u->user_login));
        if ($chars) {
            $guids = implode(',', array_map('intval', array_keys($chars)));
            foreach (sw_lm_rows($db, "SELECT DISTINCT g.name FROM {$n['char']}.guild_member m
                JOIN {$n['char']}.guild g ON g.guildid = m.guildid WHERE m.guid IN ($guids) ORDER BY g.name") as $r) {
                $gilden[] = (string) $r['name'];
            }
        }
        if ($main) {
            $r = sw_lm_rows($db, "SELECT gender FROM {$n['char']}.characters WHERE guid = " . (int) $main['guid']);
            $geschlecht = (int) ($r[0]['gender'] ?? 0);
        }
        $gesperrt = (bool) sw_lm_rows($db, "SELECT 1 FROM {$n['auth']}.account_banned b JOIN {$n['auth']}.account a ON a.id = b.id
            WHERE a.username = '$login' AND b.active = 1 LIMIT 1");
        mysqli_close($db);
    }

    return ['name' => $name, 'fraktion' => $fraktion, 'rolle' => $rolle, 'main' => $main ? (int) $main['guid'] : 0,
        'gilden' => $gilden, 'gesperrt' => $gesperrt,
        'rasse' => $main ? (int) $main['race'] : 0, 'geschlecht' => $geschlecht];
}

/**
 * Für werkzeuge/schankraum_grundgeruest.py (wp eval): Gilden mit echten Spielern und wie viele echte Konten drin sind
 * (Sprachkanal ab Einstellung, Vorgabe 5), dazu die Website-IDs gesperrter Spieler.
 */
function sw_sr_abgleich(): array {
    $aus = ['gilden' => [], 'gesperrt' => []];
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return $aus;
    $n = sw_lm_db_names();
    foreach (sw_lm_rows($db, "SELECT g.guildid, g.name, COUNT(DISTINCT c.account) AS echte FROM {$n['char']}.guild g
        JOIN {$n['char']}.guild_member m ON m.guildid = g.guildid
        JOIN {$n['char']}.characters c ON c.guid = m.guid
        JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) NOT LIKE 'RNDBOT%' GROUP BY g.guildid, g.name ORDER BY g.name") as $r) {
        $aus['gilden'][] = ['id' => (int) $r['guildid'], 'name' => (string) $r['name'], 'echte' => (int) $r['echte']];
    }
    foreach (sw_lm_rows($db, "SELECT DISTINCT a.username FROM {$n['auth']}.account_banned b
        JOIN {$n['auth']}.account a ON a.id = b.id WHERE b.active = 1 AND UPPER(a.username) NOT LIKE 'RNDBOT%'") as $r) {
        $wp = get_user_by('login', strtolower((string) $r['username'])) ?: get_user_by('login', (string) $r['username']);
        if ($wp) $aus['gesperrt'][] = (int) $wp->ID;
    }
    mysqli_close($db);
    return $aus;
}

/** Heimatgebiete je Fraktion (0 Allianz, 1 Horde), AreaTable-IDs. Alle übrigen Gebiete der Weltkarte haben beide. */
const SW_SR_HEIMAT = [
    0 => [1, 12, 38, 40, 141, 148, 1519, 1537, 1657, 3524, 3525, 3557],
    1 => [14, 17, 85, 130, 215, 1497, 1637, 1638, 3430, 3433, 3487],
];

/**
 * Wo stehen die Charaktere echter Spieler? [['nutzer' => Website-ID (nur ohne $uid), 'guid', 'name', 'fraktion', 'zone'], …],
 * null, wenn die Datenbank nicht antwortet. Im Spiel zählt die Live-Position (sw_livemap), sonst die gespeicherte –
 * genau in diesem Gebietskanal ist der Charakter auch im Spiel.
 */
function sw_sr_orte(int $uid = 0): ?array {
    $u = $uid ? get_userdata($uid) : null;
    if (($uid && !$u) || !function_exists('sw_bp_db') || !($db = sw_bp_db())) return null;
    $n = sw_lm_db_names();
    $nur = $u ? "AND a.username = '" . mysqli_real_escape_string($db, strtoupper($u->user_login)) . "'" : '';
    $res = mysqli_query($db, "SELECT c.guid, c.name, c.race, c.zone, c.online, a.username FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) NOT LIKE 'RNDBOT%' AND c.deleteDate IS NULL $nur ORDER BY c.level DESC, c.name");
    if (!$res) { mysqli_close($db); return null; }
    $chars = mysqli_fetch_all($res, MYSQLI_ASSOC);
    $live = [];
    if ($im_spiel = array_column(array_filter($chars, fn($c) => (int) $c['online'] === 1), 'guid')) {
        foreach (sw_lm_rows($db, "SELECT guid, zone FROM {$n['char']}.sw_livemap WHERE upd >= UNIX_TIMESTAMP() - 60
            AND guid IN (" . implode(',', array_map('intval', $im_spiel)) . ')') as $r) $live[(int) $r['guid']] = (int) $r['zone'];
    }
    mysqli_close($db);
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $ids = [];
    $aus = [];
    foreach ($chars as $c) {
        $e = ['guid' => (int) $c['guid'], 'name' => (string) $c['name'],
            'fraktion' => in_array((int) $c['race'], $allianz, true) ? 0 : 1, 'zone' => $live[(int) $c['guid']] ?? (int) $c['zone']];
        if (!$uid) {
            $k = (string) $c['username'];
            $ids[$k] ??= (int) ((get_user_by('login', strtolower($k)) ?: get_user_by('login', $k))->ID ?? 0);
            if (!$ids[$k]) continue;
            $e['nutzer'] = $ids[$k];
        }
        $aus[] = $e;
    }
    return $aus;
}

/**
 * Gebietskanäle für den Abgleich-Dienst: ['gebiete' => [[zone, name, fraktion], …], 'orte' => [Website-ID => ["fraktion:zone", …]]].
 * Gebiete: Heimat der Fraktion und umkämpfte des laufenden Zeitalters, dazu fremde, in denen gerade ein Spielercharakter steht.
 */
function sw_sr_gebiete(): ?array {
    $orte = sw_sr_orte();
    $karte = function_exists('sw_p_meta') ? (array) (sw_p_meta()['zones'] ?? []) : [];
    if ($orte === null || !$karte) return null;
    $je = [];
    $besucht = [];
    foreach ($orte as $o) {
        $k = $o['fraktion'] . ':' . $o['zone'];
        $besucht[$k] = 1;
        $je[$o['nutzer']][$k] = $k;
    }
    $stufe = function_exists('sw_wg_cap') && function_exists('sw_erw_aktuell') ? sw_wg_cap(sw_erw_aktuell()) : 60;
    $gebiete = [];
    foreach ($karte as $z) {
        $id = (int) $z['area'];
        $name = sw_p_area($id) ?: (string) $z['name'];
        $offen = $stufe > 70 || ($stufe > 60 ? (int) $z['map'] !== 571 : in_array((int) $z['map'], [0, 1], true));
        foreach ([0, 1] as $fr) {
            $sichtbar = $offen && !in_array($id, SW_SR_HEIMAT[1 - $fr], true);
            if ($name !== '' && ($sichtbar || isset($besucht["$fr:$id"]))) $gebiete["$fr:$id"] = ['zone' => $id, 'name' => $name, 'fraktion' => $fr];
        }
    }
    return ['gebiete' => array_values($gebiete), 'orte' => (object) array_map('array_values', $je)];
}

/** Volkssymbol des Mains als Profilbild: ['bild' => URL, 'schluessel' => 'race_…'] (leer ohne Main). Auch für profilbild.php (SW-768). */
function sw_sr_volksbild(int $uid): array {
    $p = sw_sr_person($uid);
    $r = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'scourge', 6 => 'tauren', 7 => 'gnome',
        8 => 'troll', 10 => 'bloodelf', 11 => 'draenei'][$p['rasse']] ?? '';
    if ($r === '') return ['bild' => '', 'schluessel' => ''];
    $k = 'race_' . $r . '_' . ($p['geschlecht'] === 1 ? 'female' : 'male');
    return ['bild' => home_url('/zam/images/wow/icons/large/' . $k . '.jpg'), 'schluessel' => $k];
}

/*
 * REST (SW-717):
 *   GET  sw/v1/schankraum-bild      angemeldeter Spieler → {bild, schluessel}: gewählter Avatar (SW-768, profilbild.php),
 *                                   sonst Rassen-Symbol seines Mains als Profilbild
 *                                   (der Chat setzt es selbst, solange der Spieler kein eigenes Bild hat)
 *   GET  sw/v1/schankraum-abgleich  nur mit X-Sw-Schluessel (= SW_SCHANKRAUM_TOR, Docker-Netz): Gilden mit echten
 *                                   Spielern und gesperrte Website-IDs für den Abgleich-Dienst (schankraum-abgleich)
 *   GET  sw/v1/schankraum-gebiete   ebenso: Gebietskanäle je Fraktion und wo die Charaktere der Spieler stehen
 */
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-bild', [
        'methods' => 'GET',
        // Cookie selbst prüfen wie das Tor: der Chat schickt kein REST-Nonce (nur lesend, kein CSRF-Risiko)
        'permission_callback' => fn() => (bool) wp_validate_auth_cookie('', 'logged_in'),
        'callback' => function () {
            $uid = (int) wp_validate_auth_cookie('', 'logged_in');
            // SW-768: gewählter Avatar (features/profilbild.php) vor dem Volkssymbol; Schlüssel avatar-* → Datei sw-avatar-*.jpg im Chat
            if (function_exists('sw_pb_wahl') && ($k = sw_pb_wahl($uid, true)) !== '') {   // true: Erstwahl nach dem Main (SW-775)
                return new WP_REST_Response(['bild' => sw_pb_url($k), 'schluessel' => 'avatar-' . $k], 200);
            }
            return new WP_REST_Response(sw_sr_volksbild($uid), 200);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-abgleich', [
        'methods' => 'GET',
        'permission_callback' => function (WP_REST_Request $req) {
            $soll = sw_sr_env('SW_SCHANKRAUM_TOR');
            return strlen($soll) >= 16 && hash_equals($soll, (string) $req->get_header('x_sw_schluessel'));
        },
        'callback' => fn() => new WP_REST_Response(sw_sr_abgleich(), 200),
    ]);
    register_rest_route('sw/v1', '/schankraum-gebiete', [
        'methods' => 'GET',
        'permission_callback' => function (WP_REST_Request $req) {
            $soll = sw_sr_env('SW_SCHANKRAUM_TOR');
            return strlen($soll) >= 16 && hash_equals($soll, (string) $req->get_header('x_sw_schluessel'));
        },
        'callback' => fn() => ($g = sw_sr_gebiete()) ? new WP_REST_Response($g, 200) : new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]),
    ]);
    // Stummschaltung (.mute) für die Brücke: Restsekunden des Website-Kontos, 0 = darf schreiben
    register_rest_route('sw/v1', '/schankraum-stumm', [
        'methods' => 'GET',
        'permission_callback' => function (WP_REST_Request $req) {
            $soll = sw_sr_env('SW_SCHANKRAUM_TOR');
            return strlen($soll) >= 16 && hash_equals($soll, (string) $req->get_header('x_sw_schluessel'));
        },
        'callback' => fn(WP_REST_Request $req) => new WP_REST_Response(['stumm' => sw_sr_stumm((int) $req->get_param('nutzer'))], 200),
    ]);
    // C5 (SW-704): Spielkonten → Website-ID für die Brücke (werkzeuge/schankraum_bruecke.py), Website-Login = Kontoname
    register_rest_route('sw/v1', '/schankraum-konten', [
        'methods' => 'GET',
        'permission_callback' => function (WP_REST_Request $req) {
            $soll = sw_sr_env('SW_SCHANKRAUM_TOR');
            return strlen($soll) >= 16 && hash_equals($soll, (string) $req->get_header('x_sw_schluessel'));
        },
        'callback' => function (WP_REST_Request $req) {
            $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $req->get_param('konten')))), 0, 100);
            $aus = [];
            if ($ids && function_exists('sw_bp_db') && ($db = sw_bp_db())) {
                $n = sw_lm_db_names();
                foreach (sw_lm_rows($db, "SELECT id, username FROM {$n['auth']}.account WHERE id IN (" . implode(',', $ids) . ")
                    AND UPPER(username) NOT LIKE 'RNDBOT%'") as $r) {
                    $wp = get_user_by('login', strtolower((string) $r['username'])) ?: get_user_by('login', (string) $r['username']);
                    if ($wp) $aus[(string) (int) $r['id']] = (int) $wp->ID;
                }
                mysqli_close($db);
            }
            return new WP_REST_Response(['konten' => (object) $aus], 200);
        },
    ]);
});


/*
 * C4a (SW-720): Seitenleiste auf jeder Website-Seite + Ungelesen-Zähler.
 * - Zähler: Erwähnungen + Direktnachrichten mit Neuem (Backend-Route /auth/session/silberwacht/ungelesen, Patch 0005),
 *   60 s je Nutzer zwischengespeichert. Fließt in den Kontomenü-Zähler (sw_konto_neu) und in die Lasche der Seitenleiste.
 * - Seitenleiste: Lasche am rechten Rand, öffnet den Chat (/schankraum/, gleiche Herkunft) als Rahmen; auf breiten
 *   Bildschirmen rückt die Seite zur Seite, sonst liegt der Chat darüber. Zustand (offen/zu, Breite) bleibt im Browser.
 *   Handy (< 768 px): die Lasche führt auf die Chat-Seite selbst.
 * Nur für angemeldete Spieler, für die der Schankraum offen ist (Schalter schankraum), nicht im Adminbereich.
 */
function sw_sr_ungelesen(int $uid): array {
    $leer = ['erwaehnungen' => 0, 'direkt' => 0];
    $tor = sw_sr_env('SW_SCHANKRAUM_TOR');
    if (!$uid || strlen($tor) < 16) return $leer;
    $k = 'sw_sr_ungelesen_' . $uid;
    if (is_array($c = get_transient($k))) return $c;
    $r = wp_remote_post('http://schankraum-api:14702/auth/session/silberwacht/ungelesen', [
        'timeout' => 2,
        'headers' => ['Content-Type' => 'application/json', 'X-Sw-Schluessel' => $tor],
        'body' => wp_json_encode(['nutzer' => [$uid]]),
    ]);
    $d = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? null : json_decode(wp_remote_retrieve_body($r), true);
    $aus = is_array($d) && isset($d[(string) $uid]) ? array_merge($leer, array_map('intval', (array) $d[(string) $uid])) : $leer;
    set_transient($k, $aus, is_array($d) ? 60 : 30);   // Chat aus/kaputt: seltener fragen
    return $aus;
}

function sw_sr_leiste_an(): bool {
    return is_user_logged_in() && !is_admin() && sw_sw_on('schankraum') && !wp_doing_ajax();
}

add_filter('sw_konto_neu', function ($n) {
    if (!sw_sr_leiste_an()) return $n;
    $u = sw_sr_ungelesen(get_current_user_id());
    return (int) $n + $u['erwaehnungen'] + $u['direkt'];
});

add_action('rest_api_init', function () {
    // Lasche aktualisiert ihren Zähler (Cookie selbst geprüft wie beim Profilbild, der Aufruf hat kein Nonce)
    register_rest_route('sw/v1', '/schankraum-ungelesen', [
        'methods' => 'GET',
        'permission_callback' => fn() => (bool) wp_validate_auth_cookie('', 'logged_in'),
        'callback' => function (WP_REST_Request $req) {
            nocache_headers();
            $uid = (int) wp_validate_auth_cookie('', 'logged_in');
            // frisch=1: Zwischenspeicher umgehen, aber höchstens alle 10 s je Nutzer
            if ($uid && rest_sanitize_boolean($req->get_param('frisch')) && get_transient('sw_sr_frisch_' . $uid) === false) {
                set_transient('sw_sr_frisch_' . $uid, 1, 10);
                delete_transient('sw_sr_ungelesen_' . $uid);
            }
            return sw_sr_ungelesen($uid);
        },
    ]);
});

// Die alte Lasche am rechten Rand (bis SW-755) ist entfernt. Es gibt nur noch das Chatfenster unten links (features/schankraum-fenster.php);
// läuft der Schankraum-Dienst nicht, erscheint gar nichts.

/*
 * C4b (SW-721): Profil = Spieler mit seinen Charakteren (Konzept 13.2), „Nachricht schreiben“ von der Website.
 *   GET  sw/v1/schankraum-profil?u=<Chat-Nutzer>   Charaktere des Spielers hinter dem Chat-Konto (Main oben, ohne verborgene;
 *                                                  der Spieler selbst sieht verborgene markiert) – für den Profilblock im Chat
 *   GET  sw/v1/schankraum-chatnutzer?nutzer=<WP>   Chat-Nutzer zu einer Website-ID (404: war nie im Schankraum)
 *   POST sw/v1/schankraum-sichtbar {guid, sichtbar} eigenen Charakter im Schankraum zeigen/verbergen (mit REST-Nonce)
 * Zuordnung Chat ↔ Website über die Backend-Route /auth/session/silberwacht/zuordnung (Patch 0005), 1 Std. gemerkt –
 * nach Stunde null entstehen neue Chat-Konten, darum keine dauerhafte Speicherung.
 * Sichtbarkeit: User-Meta sw_sr_verborgen (Liste von GUIDs), Kachel „Schankraum“ in „Mein Silberwacht“.
 */
function sw_sr_zuordnung(array $chat = [], array $nutzer = []): array {
    $aus = ['chat' => [], 'nutzer' => []];
    $tor = sw_sr_env('SW_SCHANKRAUM_TOR');
    $frag = ['chat' => [], 'nutzer' => []];
    foreach ($chat as $c) {
        if (!preg_match('/^[0-9A-Z]{26}$/', (string) $c)) continue;
        $m = get_transient('sw_sr_c_' . $c);
        $m === false ? $frag['chat'][] = (string) $c : $aus['chat'][$c] = (int) $m;
    }
    foreach ($nutzer as $n) {
        if (($n = (int) $n) <= 0) continue;
        $m = get_transient('sw_sr_n_' . $n);
        $m === false ? $frag['nutzer'][] = $n : $aus['nutzer'][$n] = (string) $m;
    }
    if (($frag['chat'] || $frag['nutzer']) && strlen($tor) >= 16) {
        $r = wp_remote_post('http://schankraum-api:14702/auth/session/silberwacht/zuordnung', [
            'timeout' => 3, 'headers' => ['Content-Type' => 'application/json', 'X-Sw-Schluessel' => $tor],
            'body' => wp_json_encode($frag),
        ]);
        $d = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? null : json_decode(wp_remote_retrieve_body($r), true);
        if (is_array($d)) {
            foreach ($frag['chat'] as $c) {
                $wp = (int) ($d['chat'][$c] ?? 0);   // 0 = kein Website-Spieler (System, fremd) – auch merken
                set_transient('sw_sr_c_' . $c, $wp, HOUR_IN_SECONDS);
                if ($wp) $aus['chat'][$c] = $wp;
            }
            foreach ($frag['nutzer'] as $n) {
                $c = (string) ($d['nutzer'][(string) $n] ?? '');
                if ($c !== '') { set_transient('sw_sr_n_' . $n, $c, HOUR_IN_SECONDS); $aus['nutzer'][$n] = $c; }
            }
        }
    }
    $aus['chat'] = array_filter($aus['chat']);
    return $aus;
}

function sw_sr_verborgen(int $uid): array {
    return array_values(array_map('intval', (array) (get_user_meta($uid, 'sw_sr_verborgen', true) ?: [])));
}

/** Charaktere eines Website-Spielers für den Profilblock; $selbst = der Spieler sieht auch verborgene (markiert). */
function sw_sr_charaktere(int $uid, bool $selbst): array {
    $u = get_userdata($uid);
    if (!$u || !function_exists('sw_bp_db') || !($db = sw_bp_db())) return [];
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, strtoupper($u->user_login));
    $rows = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.level, c.gender, c.online, c.zone, g.name AS gilde
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE a.username = '$login' AND UPPER(a.username) NOT LIKE 'RNDBOT%' AND c.deleteDate IS NULL ORDER BY c.level DESC, c.name");
    mysqli_close($db);
    $main = sw_sr_person($uid)['main'];
    $weg = sw_sr_verborgen($uid);
    // Ehrenhalle-Anonymität gilt nur für Gäste (features/ehrenhalle.php); im Schankraum sind alle angemeldet → Namen sichtbar
    $rk = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'scourge', 6 => 'tauren', 7 => 'gnome', 8 => 'troll',
        10 => 'bloodelf', 11 => 'draenei'];
    $aus = [];
    foreach ($rows as $r) {
        $g = (int) ($r['guid'] ?? 0);
        $verborgen = in_array($g, $weg, true);
        if ($verborgen && !$selbst) continue;
        $kl = (defined('SW_P_CLASS') ? SW_P_CLASS : [])[(int) ($r['class'] ?? 0)] ?? ['', '#cdd2db'];
        $aus[] = [
            'name' => (string) ($r['name'] ?? ''), 'stufe' => (int) ($r['level'] ?? 0),
            'volk' => (string) ((defined('SW_P_RACE') ? SW_P_RACE : [])[(int) ($r['race'] ?? 0)] ?? ''), 'klasse' => (string) ($kl[0] ?? ''), 'farbe' => (string) ($kl[1] ?? '#cdd2db'),
            'gilde' => (string) ($r['gilde'] ?? ''), 'online' => (bool) (int) ($r['online'] ?? 0),
            'gebiet' => (int) ($r['online'] ?? 0) && function_exists('sw_p_area') ? sw_p_area((int) ($r['zone'] ?? 0)) : '',
            'bild' => isset($rk[(int) ($r['race'] ?? 0)]) ? home_url('/zam/images/wow/icons/large/race_' . $rk[(int) $r['race']] . '_'
                . ((int) ($r['gender'] ?? 0) === 1 ? 'female' : 'male') . '.jpg') : '',
            'link' => home_url('/charakter/' . rawurlencode((string) ($r['name'] ?? '')) . '/'),
            'main' => $g === $main, 'verborgen' => $verborgen, 'guid' => $g,
            // SW-772: Fraktion + Wappen (Symbole des Schankraums)
            'fraktion' => in_array((int) ($r['race'] ?? 0), defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11], true) ? 'Allianz' : 'Horde',
        ];
        $aus[count($aus) - 1]['wappen'] = '/wp-content/themes/sw/assets/schankraum/symbol-' . strtolower($aus[count($aus) - 1]['fraktion']) . '.webp';
    }
    usort($aus, fn($a, $b) => $b['main'] <=> $a['main']);   // Main oben, sonst Reihenfolge nach Stufe
    return $aus;
}

/**
 * SW-772: Server-Daten für die Profilkarte (großer Client und Chatfenster): Ruhm, Abzeichen, Erfolge, Spielzeit, zuletzt online,
 * Lebensglut und Steckbrief des Mains. $chars = sw_sr_charaktere() mit guid – nur sichtbare Charaktere zählen mit (verborgene nicht,
 * sonst verrieten Spielzeit/Erfolge sie). 2 min zwischengespeichert je Website-Konto und Blickwinkel (selbst/fremd).
 */
/** SW-777: Teile der Profilkarte, die jeder in „Mein Silberwacht“ einzeln abschalten kann (User-Meta sw_sr_profil_aus). */
const SW_SR_PROFIL_TEILE = [
    'ruhm' => 'Ruhmespunkte', 'erfolge' => 'Erfolge (Zahl, Punkte, zuletzt errungen, Realm-Firsts)', 'spielzeit' => 'Spielzeit und zuletzt online',
    'abzeichen' => 'Abzeichen', 'ruf' => 'Ruf bei Fraktionen (Main)', 'berufe' => 'Berufe (Main)', 'quests' => 'Erledigte Quests',
    'pvp' => 'Ehrenhafte Siege', 'glut' => 'Lebensglut (Main)', 'steckbrief' => 'Steckbrief und Kopfgeld (Main)',
];
const SW_SR_RUF_STUFEN = [   // [ab Wert, Name, Farbe] wie im Spiel
    [-42000, 'Hasserfüllt', '#cc2222'], [-6000, 'Feindselig', '#ff3b30'], [-3000, 'Unfreundlich', '#ee6622'], [0, 'Neutral', '#e8d44d'],
    [3000, 'Freundlich', '#4caf50'], [9000, 'Wohlwollend', '#22c08a'], [21000, 'Respektvoll', '#1fc7b6'], [42000, 'Ehrfürchtig', '#2fd0ff'],
];

/** Abgeschaltete Teile der Profilkarte eines Nutzers. */
function sw_sr_profil_aus(int $uid): array {
    return array_values(array_intersect(array_keys(SW_SR_PROFIL_TEILE), (array) get_user_meta($uid, 'sw_sr_profil_aus', true)));
}

/** Ruf-Stand → [Stufe, Farbe, Anteil 0–100 innerhalb der Stufe]. */
function sw_sr_ruf_stufe(int $wert): array {
    $i = 0;
    foreach (SW_SR_RUF_STUFEN as $k => $st) if ($wert >= $st[0]) $i = $k;
    [$ab, $name, $farbe] = SW_SR_RUF_STUFEN[$i];
    $bis = SW_SR_RUF_STUFEN[$i + 1][0] ?? 42999;
    return [$name, $farbe, $bis > $ab ? (int) round(min(1, ($wert - $ab) / ($bis - $ab)) * 100) : 100];
}

function sw_sr_profil_mehr(int $uid, array $chars, bool $selbst): array {
    $schl = 'sw_sr_pm_' . $uid . ($selbst ? 's' : 'f');
    if (is_array($c = get_transient($schl))) return $c;
    $aus = sw_sr_profil_daten($uid, $chars);
    // SW-777: was der Spieler abgeschaltet hat, zeigt die Karte niemandem (auch ihm nicht – er sieht, was andere sehen, und den Link zum Einstellen)
    $weg = sw_sr_profil_aus($uid);
    $felder = ['ruhm' => ['ruhm', 'ruhm_name'], 'erfolge' => ['erfolge', 'erfolgspunkte', 'realm_firsts'], 'spielzeit' => ['spielzeit_std', 'spielzeit', 'online', 'zuletzt'],
        'abzeichen' => ['abzeichen', 'abzeichen_link'], 'quests' => [], 'pvp' => [], 'ruf' => [], 'berufe' => [], 'glut' => ['glut'], 'steckbrief' => ['steckbrief']];
    foreach ($weg as $t) foreach ($felder[$t] ?? [] as $f) unset($aus[$f]);
    $aus['zahlen'] = array_values(array_filter($aus['zahlen'] ?? [], fn($z) => !in_array($z['teil'], $weg, true)));
    $aus['abschnitte'] = array_values(array_filter($aus['abschnitte'] ?? [], fn($a) => !in_array($a['teil'], $weg, true)));
    if ($selbst) $aus['einstellen'] = home_url('/mein-silberwacht/#sw-sr-sichtbar');
    set_transient($schl, $aus, 120);
    return $aus;
}

/** Alle Daten der Profilkarte (ungefiltert). */
function sw_sr_profil_daten(int $uid, array $chars): array {
    $sicht = array_values(array_filter($chars, fn($c) => empty($c['verborgen'])));
    $guids = array_values(array_filter(array_map(fn($c) => (int) $c['guid'], $sicht)));
    $aus = [];
    if (function_exists('mycred_get_users_balance')) {
        $aus['ruhm'] = (int) mycred_get_users_balance($uid);
        $aus['ruhm_name'] = function_exists('sw_ruhm_name') ? sw_ruhm_name() : 'Ruhmespunkte';
    }
    if (function_exists('sw_abz_earned') && function_exists('sw_abz_katalog')) {
        $kat = sw_abz_katalog(true);
        foreach (array_slice(sw_abz_earned($uid), 0, 8, true) as $k => $z) {
            $a = $kat[$k];
            $aus['abzeichen'][] = ['name' => sw_abz_label($a, (int) $z['stufe']), 'bild' => sw_abz_icon((string) $a['icon'], 'medium'),
                'stufe' => count($a['schwellen']) === 1 ? 3 : (int) $z['stufe']];
        }
        if (!empty($aus['abzeichen'])) $aus['abzeichen_link'] = home_url('/abzeichen/');
    }
    if ($guids && function_exists('sw_bp_db') && ($db = sw_bp_db())) {
        $n = sw_lm_db_names();
        $in = implode(',', $guids);
        $z = sw_lm_rows($db, "SELECT SUM(totaltime) AS zeit, MAX(online) AS online, MAX(logout_time) AS zuletzt FROM {$n['char']}.characters WHERE guid IN ($in)")[0] ?? [];
        $sek = (int) ($z['zeit'] ?? 0);
        $aus['spielzeit_std'] = (int) round($sek / 3600);
        $aus['spielzeit'] = $sek < 3600 ? max(1, (int) round($sek / 60)) . ' Min.' : number_format_i18n((int) round($sek / 3600)) . ' Std.';
        $aus['online'] = (bool) (int) ($z['online'] ?? 0);
        if (!$aus['online'] && (int) ($z['zuletzt'] ?? 0) > 0) $aus['zuletzt'] = 'vor ' . human_time_diff((int) $z['zuletzt'], time());
        // Erfolge: verschiedene Erfolge über alle sichtbaren Charaktere, Punkte aus den Spieldaten, Realm-Firsts mit Charakter
        $erf = sw_lm_rows($db, "SELECT achievement, MIN(guid) AS guid FROM {$n['char']}.character_achievement WHERE guid IN ($in) GROUP BY achievement");
        $daten = function_exists('sw_p_data') ? (sw_p_data()['achievements'] ?? []) : [];
        $namen = array_column($sicht, 'name', 'guid');
        $punkte = 0;
        foreach ($erf as $e) {
            $d = $daten[(int) $e['achievement']] ?? null;
            if (!$d) continue;
            $punkte += (int) ($d[1] ?? 0);
            if ((int) ($d[1] ?? 1) === 0 && preg_match('/Realm/u', (string) $d[0])) $aus['realm_firsts'][] = ['erfolg' => (string) $d[0], 'charakter' => (string) ($namen[(int) $e['guid']] ?? '')];
        }
        $aus['erfolge'] = count($erf);
        $aus['erfolgspunkte'] = $punkte;
        // SW-777: zuletzt errungen (über alle sichtbaren Charaktere), erledigte Quests, ehrenhafte Siege
        $zuletzt = [];
        foreach (sw_lm_rows($db, "SELECT achievement, guid, date FROM {$n['char']}.character_achievement WHERE guid IN ($in) ORDER BY date DESC LIMIT 12") as $e) {
            $d = $daten[(int) $e['achievement']] ?? null;
            if (!$d || isset($zuletzt[(int) $e['achievement']])) continue;
            $zuletzt[(int) $e['achievement']] = ['name' => (string) $d[0], 'wert' => 'vor ' . human_time_diff((int) $e['date'], time()), 'info' => (string) ($d[2] ?? ''),
                'link' => home_url('/charakter/' . rawurlencode((string) ($namen[(int) $e['guid']] ?? '')) . '/')];
            if (count($zuletzt) >= 4) break;
        }
        if ($zuletzt) $aus['abschnitte'][] = ['teil' => 'erfolge', 'titel' => 'Zuletzt errungen', 'eintraege' => array_values($zuletzt)];
        $q = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.character_queststatus_rewarded WHERE guid IN ($in)")[0]['n'] ?? 0);
        $k = (int) (sw_lm_rows($db, "SELECT SUM(totalKills) AS n FROM {$n['char']}.characters WHERE guid IN ($in)")[0]['n'] ?? 0);
        $aus['zahlen'][] = ['teil' => 'quests', 'wert' => number_format_i18n($q), 'name' => 'Quests erledigt'];
        $aus['zahlen'][] = ['teil' => 'pvp', 'wert' => number_format_i18n($k), 'name' => 'Ehrenhafte Siege'];
        $main = array_values(array_filter($sicht, fn($c) => !empty($c['main'])))[0] ?? ($sicht[0] ?? null);
        // SW-777: Ruf (sichtbare Fraktionen, höchste zuerst; Namen aus der Wissensdatenbank, nur Fraktionen des Zeitalters) und Berufe des Mains
        if ($main) {
            $g = (int) $main['guid'];
            $ruf = sw_lm_rows($db, "SELECT faction, standing FROM {$n['char']}.character_reputation WHERE guid = $g AND (flags & 1) = 1 AND (flags & 12) = 0
                AND standing <> 0 ORDER BY standing DESC LIMIT 30");
            $fnamen = [];
            if ($ruf && function_exists('sw_wdb_erw_sql')) {
                foreach (sw_lm_rows($db, "SELECT id, titel FROM {$n['world']}.sw_wdb_web WHERE typ = 'f' AND " . sw_wdb_erw_sql() . ' AND id IN ('
                    . implode(',', array_map(fn($x) => (int) $x['faction'], $ruf)) . ')') as $f) $fnamen[(int) $f['id']] = (string) $f['titel'];
            }
            $ein = [];
            foreach ($ruf as $x) {
                if (!isset($fnamen[(int) $x['faction']])) continue;
                [$stufe, $farbe, $anteil] = sw_sr_ruf_stufe((int) $x['standing']);
                $ein[] = ['name' => $fnamen[(int) $x['faction']], 'wert' => $stufe, 'farbe' => $farbe, 'anteil' => $anteil,
                    'link' => function_exists('sw_wdb_hilfe_url') ? sw_wdb_hilfe_url('f', (int) $x['faction']) : ''];
                if (count($ein) >= 5) break;
            }
            if ($ein) $aus['abschnitte'][] = ['teil' => 'ruf', 'titel' => 'Ruf · ' . $main['name'], 'eintraege' => $ein];
            if (defined('SW_WK_BERUFE')) {
                $ein = [];
                foreach (sw_lm_rows($db, "SELECT skill, value, max FROM {$n['char']}.character_skills WHERE guid = $g AND skill IN ("
                    . implode(',', array_keys(SW_WK_BERUFE)) . ') ORDER BY value DESC') as $x) {
                    $ein[] = ['name' => SW_WK_BERUFE[(int) $x['skill']][0], 'wert' => (int) $x['value'] . ' / ' . (int) $x['max'],
                        'anteil' => (int) $x['max'] ? (int) round((int) $x['value'] / (int) $x['max'] * 100) : 0, 'farbe' => '#e2b04a'];
                }
                if ($ein) $aus['abschnitte'][] = ['teil' => 'berufe', 'titel' => 'Berufe · ' . $main['name'], 'eintraege' => $ein];
            }
        }
        // Lebensglut + Steckbrief des Mains (Funktion „lebensglut“ für den Betrachter an)
        if ($main && function_exists('sw_lg_da') && function_exists('sw_sw_on') && sw_sw_on('lebensglut') && sw_lg_da($db)) {
            $g = (int) $main['guid'];
            $lz = sw_lm_rows($db, "SELECT glut, lage FROM {$n['char']}.sw_lg_zustand WHERE guid = $g")[0] ?? null;
            if ($lz) {
                $glut = max(0, min(100, (int) $lz['glut']));
                $aus['glut'] = ['charakter' => (string) $main['name'], 'wert' => $glut,
                    'wort' => $glut >= 75 ? 'lodert' : ($glut >= 45 ? 'brennt' : ($glut >= 15 ? 'glimmt' : ($glut > 0 ? 'fast erloschen' : 'erloschen'))),
                    'lage' => defined('SW_LG_LAGEN') ? (string) (SW_LG_LAGEN[(int) $lz['lage']][0] ?? '') : ''];
            }
            $akte = sw_lm_rows($db, "SELECT taten, kopfgeld, arrest_bis FROM {$n['char']}.sw_lg_kopfgeld WHERE guid = $g")[0] ?? null;
            if ($akte && (int) $akte['arrest_bis'] > time()) {
                $aus['steckbrief'] = ['text' => $main['name'] . ' sitzt in der Zelle, frei in etwa ' . human_time_diff(time(), (int) $akte['arrest_bis']), 'link' => home_url('/kopfgeld/#diebe')];
            } elseif ($akte && (int) $akte['taten'] > 0) {
                $k = (int) $akte['kopfgeld'];
                $geld = $k >= 10000 ? intdiv($k, 10000) . 'g' : ($k >= 100 ? intdiv($k, 100) . 's' : $k . 'k');
                $aus['steckbrief'] = ['text' => $main['name'] . ' wird gesucht – ' . (int) $akte['taten'] . ((int) $akte['taten'] === 1 ? ' Tat' : ' Taten')
                    . ($k ? ', Kopfgeld ' . $geld : ''), 'link' => home_url('/kopfgeld/#diebe')];
            }
        }
        mysqli_close($db);
    }
    return $aus;
}

/**
 * Restsekunden der Stummschaltung (.mute) des Spielkontos, 0 = nicht stumm. account.mutetime: > 0 = Ende als Unixzeit,
 * < 0 = Dauer in Sekunden, die erst mit der nächsten Anmeldung im Spiel beginnt (bis dahin gilt er hier schon als stumm).
 */
function sw_sr_stumm(int $uid): int {
    $u = $uid > 0 ? get_userdata($uid) : false;
    if (!$u || !function_exists('sw_bp_db') || !($db = sw_bp_db())) return 0;
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, strtoupper($u->user_login));
    $r = sw_lm_rows($db, "SELECT mutetime FROM {$n['auth']}.account WHERE username = '$login' LIMIT 1");
    mysqli_close($db);
    $m = (int) ($r[0]['mutetime'] ?? 0);
    return $m < 0 ? -$m : max(0, $m - time());
}

/** Angemeldet und Schankraum für ihn offen (REST aus dem Chat ohne Nonce: Cookie selbst prüfen, nur lesend) */
function sw_sr_rest_leser(): bool {
    $uid = (int) wp_validate_auth_cookie('', 'logged_in');
    if (!$uid) return false;
    wp_set_current_user($uid);
    return sw_sw_on('schankraum');
}

/**
 * SW-823: Identität im Chat = Identität der Website. Spitzname = Tavernenname (sw_tav_name, dieselben Regeln wie in der
 * Taverne) und WordPress-Anzeigename; Charakter = gewählter Held (sw_tav_held_wahl) – mit ihm schreibt man in Chat, Taverne und Welt.
 * GET/POST sw/v1/schankraum-identitaet {spitzname, held}. Antwort: spitzname, held, chars[{guid, name, info}], anzeige (Name im Chat).
 */
function sw_sr_identitaet_daten(int $uid): array {
    $chars = function_exists('sw_tav_held_chars') ? sw_tav_held_chars($uid) : [];
    $liste = [];
    foreach ($chars as $g => $ch) $liste[] = ['guid' => (int) $g, 'name' => (string) $ch['name'],
        'info' => function_exists('sw_tav_held_info') ? wp_strip_all_tags(sw_tav_held_info($ch)) : ''];
    $p = sw_sr_person($uid);
    return ['spitzname' => trim((string) get_user_meta($uid, 'sw_tav_name', true)), 'held' => (int) get_user_meta($uid, 'sw_tav_held_wahl', true),
        'chars' => $liste, 'anzeige' => (string) $p['name']];
}

function sw_sr_identitaet(WP_REST_Request $req) {
    $uid = get_current_user_id();
    if ($req->get_method() === 'POST') {
        $name = trim((string) $req->get_param('spitzname'));
        $alt = trim((string) get_user_meta($uid, 'sw_tav_name', true));
        // SW-833: Das Profil schickt nur „held“ – ohne „spitzname“ bleibt der Spitzname, wie er ist
        if ($req->has_param('spitzname') && $name !== $alt) {
            if ($name === '') {
                delete_user_meta($uid, 'sw_tav_name');
            } else {
                if (!function_exists('sw_tav_handle')) return new WP_Error('sw_sr_id', 'Namen ändern geht gerade nicht.', ['status' => 503]);
                $r = sw_tav_handle('name', $uid, ['tav_name' => $name, '_sw_tav' => wp_create_nonce('sw_tav_name')]);
                if (empty($r['ok'])) {
                    $text = ['e_name' => 'Der Spitzname braucht 3–24 Buchstaben (Leerzeichen, Bindestrich und Apostroph gehen in der Mitte).',
                        'e_name_taken' => 'Diesen Spitznamen gibt es schon – als Konto, Spitzname oder Charakter.'][$r['code']] ?? 'Der Spitzname geht so nicht.';
                    return new WP_Error('sw_sr_id', $text, ['status' => 400]);
                }
                $name = trim((string) get_user_meta($uid, 'sw_tav_name', true));
                wp_update_user(['ID' => $uid, 'display_name' => $name, 'nickname' => $name]);
            }
            if (function_exists('sw_tav_er_leute_neu')) sw_tav_er_leute_neu();
            delete_transient('sw_tav_er_leute');
        }
        if ($req->has_param('held')) {
            $g = (int) $req->get_param('held');
            $chars = function_exists('sw_tav_held_chars') ? sw_tav_held_chars($uid) : [];
            update_user_meta($uid, 'sw_tav_held_wahl', isset($chars[$g]) ? $g : 0);
        }
    }
    return new WP_REST_Response(sw_sr_identitaet_daten($uid), 200, ['Cache-Control' => 'no-store']);
}

/**
 * SW-822: „Melden“ im Chat geht aufs Arbeitsbrett (Eingang) statt in die Meldestelle von Stoat, die niemand liest.
 * POST sw/v1/schankraum-melden (multipart): art nachricht|nutzer|halle, ziel (ID), name (Nutzer/Halle), grund, text,
 * inhalt (Nachrichtentext), kanal (Name), link, bild (Screenshot, optional, ≤ 8 MB). Höchstens 6 Meldungen je Konto und Stunde.
 */
function sw_sr_melden(WP_REST_Request $req) {
    if (!function_exists('sw_ag_create')) return new WP_Error('sw_sr_melden', 'Das Arbeitsbrett ist gerade nicht erreichbar.', ['status' => 503]);
    $u = wp_get_current_user();
    $sperre = 'sw_sr_melden_' . (int) $u->ID;
    $zahl = (int) get_transient($sperre);
    if ($zahl >= 6) return new WP_Error('sw_sr_melden', 'Du hast in der letzten Stunde schon mehrere Meldungen geschickt – bitte etwas später wieder.', ['status' => 429]);
    $kurz = fn($k, $max) => trim(mb_substr(wp_strip_all_tags((string) $req->get_param($k)), 0, $max));
    $art = in_array($req->get_param('art'), ['nachricht', 'nutzer', 'halle'], true) ? (string) $req->get_param('art') : 'halle';
    $grund = $kurz('grund', 80); $text = $kurz('text', 2000); $name = $kurz('name', 64); $inhalt = $kurz('inhalt', 1500);
    $kanal = $kurz('kanal', 64); $ziel = preg_replace('/[^0-9A-Z]/', '', (string) $req->get_param('ziel'));
    $link = esc_url_raw((string) $req->get_param('link'));
    if ($grund === '' && $text === '') return new WP_Error('sw_sr_melden', 'Bitte einen Grund wählen oder kurz beschreiben, was nicht stimmt.', ['status' => 400]);
    $was = ['nachricht' => 'Nachricht' . ($name !== '' ? ' von ' . $name : ''), 'nutzer' => 'Nutzer ' . ($name ?: '?'), 'halle' => 'Schankraum'][$art];
    $titel = 'Chat-Meldung: ' . $was . ($grund !== '' ? ' – ' . $grund : '');
    $zeilen = ['Gemeldet im Schankraum von ' . $u->display_name . ' (Website-Konto ' . $u->user_login . ').', '',
        'Was: ' . $was . ($kanal !== '' ? ' im Kanal „' . $kanal . '“' : ''), 'Grund: ' . ($grund ?: '–')];
    if ($text !== '') $zeilen[] = 'Beschreibung: ' . $text;
    if ($inhalt !== '') { $zeilen[] = ''; $zeilen[] = 'Nachricht:'; $zeilen[] = $inhalt; }
    if ($link !== '') $zeilen[] = 'Link: ' . $link;
    if ($ziel !== '') $zeilen[] = 'Chat-ID: ' . $ziel;
    $r = sw_ag_create(['titel' => $titel, 'text' => implode("\n", $zeilen), 'art' => $art === 'halle' ? 'fehler' : 'frage',
        'bereich' => 'website', 'status' => 'eingang', 'prio' => 2], $u->user_login, ['quelle' => 'schankraum', 'spieler' => $u->user_login,
        'log' => 'Meldung aus dem Schankraum']);
    if (is_wp_error($r)) return $r;
    $id = (int) $r['id'];
    $f = $req->get_file_params()['bild'] ?? null;
    $bild = '';
    if ($f && !empty($f['tmp_name']) && (int) $f['error'] === 0) {
        if ((int) $f['size'] > 8 << 20) $bild = 'zu groß (höchstens 8 MB)';
        else {
            $d = sw_ag_upload($id, (string) $f['tmp_name'], (string) ($f['name'] ?: 'screenshot.png'), $u->user_login);
            $bild = is_wp_error($d) ? $d->get_error_message() : 'ok';
        }
    }
    set_transient($sperre, $zahl + 1, HOUR_IN_SECONDS);
    return new WP_REST_Response(['ok' => true, 'nr' => function_exists('sw_ag_nr') ? sw_ag_nr($id) : (string) $id, 'bild' => $bild], 200);
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-identitaet', [
        'methods' => 'GET, POST',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => 'sw_sr_identitaet',
    ]);
    register_rest_route('sw/v1', '/schankraum-melden', [
        'methods' => 'POST',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => 'sw_sr_melden',
    ]);
    register_rest_route('sw/v1', '/schankraum-profil', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            nocache_headers();
            $chat = (string) $req->get_param('u');
            $wp = sw_sr_zuordnung([$chat])['chat'][$chat] ?? 0;
            if (!$wp) return new WP_REST_Response(['spieler' => '', 'charaktere' => [], 'einstellung' => ''], 200);
            $selbst = $wp === get_current_user_id();
            $mitGuid = sw_sr_charaktere($wp, $selbst);
            $chars = array_map(function ($c) { unset($c['guid']); return $c; }, $mitGuid);
            return new WP_REST_Response(['spieler' => sw_sr_person($wp)['name'], 'charaktere' => $chars,
                'silberwacht' => sw_sr_profil_mehr((int) $wp, $mitGuid, $selbst),   // SW-772
                'einstellung' => $selbst && function_exists('sw_sw_on') && sw_sw_on('dashboard') ? home_url('/mein-silberwacht/#sw-sr-sichtbar') : ''], 200);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-chatnutzer', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $n = (int) $req->get_param('nutzer');
            $c = sw_sr_zuordnung([], [$n])['nutzer'][$n] ?? '';
            return $c === '' ? new WP_REST_Response(['chat' => ''], 404) : new WP_REST_Response(['chat' => $c], 200);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-sichtbar', [
        'methods' => 'POST',
        'permission_callback' => fn() => is_user_logged_in(),   // mit REST-Nonce aus der Kachel
        'callback' => function (WP_REST_Request $req) {
            $uid = get_current_user_id();
            if (($teil = (string) $req->get_param('teil')) !== '') {   // SW-777: Teil der Profilkarte an/aus
                if (!isset(SW_SR_PROFIL_TEILE[$teil])) return new WP_REST_Response(['fehler' => 'Unbekannt'], 400);
                $weg = array_values(array_diff(sw_sr_profil_aus($uid), [$teil]));
                if (!rest_sanitize_boolean($req->get_param('an'))) $weg[] = $teil;
                $weg ? update_user_meta($uid, 'sw_sr_profil_aus', $weg) : delete_user_meta($uid, 'sw_sr_profil_aus');
                delete_transient('sw_sr_pm_' . $uid . 's'); delete_transient('sw_sr_pm_' . $uid . 'f');
                return new WP_REST_Response(['aus' => $weg], 200);
            }
            if ($req->get_param('ruhm') !== null) {   // SW-774: Häkchen „mit Namen in der Ruhmeshalle“
                rest_sanitize_boolean($req->get_param('ruhm')) ? update_user_meta($uid, 'sw_sr_ruhm_namentlich', 1) : delete_user_meta($uid, 'sw_sr_ruhm_namentlich');
                return new WP_REST_Response(['ruhm' => (bool) get_user_meta($uid, 'sw_sr_ruhm_namentlich', true)], 200);
            }
            $g = (int) $req->get_param('guid');
            if (!function_exists('sw_bp_own_chars')) return new WP_REST_Response(['fehler' => 'Nicht verfügbar'], 503);
            $eigene = sw_bp_own_chars($uid);
            if (!isset($eigene[$g])) return new WP_REST_Response(['fehler' => 'Nicht dein Charakter'], 403);
            $weg = array_values(array_diff(sw_sr_verborgen($uid), [$g]));
            if (!rest_sanitize_boolean($req->get_param('sichtbar'))) $weg[] = $g;
            $weg = array_values(array_intersect($weg, array_map('intval', array_keys($eigene))));   // nur eigene, vorhandene Charaktere
            $weg ? update_user_meta($uid, 'sw_sr_verborgen', $weg) : delete_user_meta($uid, 'sw_sr_verborgen');
            return new WP_REST_Response(['verborgen' => $weg], 200);
        },
    ]);
});

// Kachel „Schankraum“ in „Mein Silberwacht“: welche Charaktere andere im Chat-Profil sehen
if (function_exists('sw_wg_register')) {
    sw_wg_register('schankraum-sichtbar', ['title' => 'Schankraum-Profil', 'render' => 'sw_sr_w_sichtbar', 'auth' => true,
        'group' => 'mein', 'size' => 4, 'sizes' => [4, 8], 'feature' => 'schankraum', 'cache' => 0, 'icon' => 'inv_drink_05',
        'desc' => 'Welche Charaktere andere Spieler in deinem Profil im Schankraum sehen, und ob deine Erfolge in der Ruhmeshalle mit Namen erscheinen.']);
}
function sw_sr_w_sichtbar() {
    if (!sw_sw_on('schankraum')) return '';
    $chars = sw_sr_charaktere(get_current_user_id(), true);
    if (!$chars) return '';
    $h = '<div id="sw-sr-sichtbar" class="sw-sr-sichtbar" data-url="' . esc_url(rest_url('sw/v1/schankraum-sichtbar')) . '" data-nonce="'
        . esc_attr(wp_create_nonce('wp_rest')) . '"><p class="sw-muted">Diese Charaktere zeigt dein Profil im <a href="'
        . esc_url(home_url('/schankraum/')) . '">Schankraum</a>:</p><ul style="list-style:none;margin:0;padding:0">';
    foreach ($chars as $c) {
        $h .= '<li><label style="display:flex;gap:.5rem;align-items:center;padding:.2rem 0"><input type="checkbox" value="' . (int) $c['guid'] . '"'
            . ($c['verborgen'] ? '' : ' checked') . '> <span style="color:' . esc_attr($c['farbe']) . '">' . esc_html($c['name']) . '</span>'
            . '<span class="sw-muted">Stufe ' . (int) $c['stufe'] . ($c['main'] ? ' · Main' : '') . '</span></label></li>';
    }
    // SW-774: Erfolge in der Ruhmeshalle des Schankraums mit Charakternamen (sonst „Ein Abenteurer“)
    $h .= '</ul><p style="margin:.6rem 0 0"><label style="display:flex;gap:.5rem;align-items:center"><input type="checkbox" value="ruhm"'
        . (get_user_meta(get_current_user_id(), 'sw_sr_ruhm_namentlich', true) ? ' checked' : '')
        . '> Meine Erfolge in der Ruhmeshalle mit Charakternamen zeigen</label></p>';
    // SW-777: was die Profilkarte zeigt
    $weg = sw_sr_profil_aus(get_current_user_id());
    $h .= '<p class="sw-muted" style="margin:.8rem 0 .2rem">Das zeigt deine Profilkarte im Schankraum:</p><ul style="list-style:none;margin:0;padding:0;columns:2 14rem">';
    foreach (SW_SR_PROFIL_TEILE as $k => $name) {
        $h .= '<li><label style="display:flex;gap:.5rem;align-items:center;padding:.15rem 0"><input type="checkbox" value="teil:' . esc_attr($k) . '"'
            . (in_array($k, $weg, true) ? '' : ' checked') . '> ' . esc_html($name) . '</label></li>';
    }
    $h .= '</ul>';
    $h .= '</div><script>(function(){var w=document.getElementById("sw-sr-sichtbar");if(!w)return;'
        . 'w.addEventListener("change",function(e){var b=e.target;if(b.type!=="checkbox")return;b.disabled=true;'
        . 'fetch(w.dataset.url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":w.dataset.nonce},'
        . 'body:JSON.stringify(b.value==="ruhm"?{ruhm:b.checked}:b.value.indexOf("teil:")===0?{teil:b.value.slice(5),an:b.checked}:{guid:+b.value,sichtbar:b.checked})}).then(function(r){if(!r.ok)b.checked=!b.checked;})'
        . '.catch(function(){b.checked=!b.checked;}).then(function(){b.disabled=false;});});})();</script>';
    return $h;
}

// Charakterseite: „Nachricht schreiben“ für Charaktere anderer echter Spieler (öffnet die Direktnachricht im Schankraum)
add_filter('sw_charakter_nach_werten', function ($out, $p) {
    if (!is_user_logged_in() || !sw_sw_on('schankraum') || !empty($p['bot']) || empty($p['name'])) return $out;
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return $out;
    $n = sw_lm_db_names();
    $e = mysqli_real_escape_string($db, (string) $p['name']);
    $r = sw_lm_rows($db, "SELECT a.username FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.name = '$e' AND UPPER(a.username) NOT LIKE 'RNDBOT%' LIMIT 1");
    mysqli_close($db);
    $login = (string) ($r[0]['username'] ?? '');
    $wp = $login !== '' ? (get_user_by('login', strtolower($login)) ?: get_user_by('login', $login)) : false;
    if (!$wp || $wp->ID === get_current_user_id()) return $out;
    if (in_array((int) ($p['guid'] ?? 0), sw_sr_verborgen($wp->ID), true)) return $out;   // verborgener Charakter: nicht verraten, wem er gehört
    // inline-block + eigener Abstand: als Inline-Link ragte der Knopf (Innenabstand) über den Absatz und der 3D-Kasten darunter überdeckte ihn (SW-772)
    return $out . '<p class="sw-sr-dm" style="margin:1.5em 0;text-align:center"><a class="wp-element-button" style="display:inline-block" data-sw-sr-dm href="'
        . esc_url(add_query_arg('sw-dm', $wp->ID, home_url('/schankraum/'))) . '">Nachricht im Schankraum schreiben</a></p>';
}, 20, 2);

/*
 * C4c (SW-722): Verweise und Aushang.
 *   GET sw/v1/schankraum-verweis?q=<Titel>[&b=items]  Weiterleitung auf die passende Website-Seite: [[Titel]] im Chat
 *       (alle Bereiche wie „Verlinken“ in der Taverne) und [Gegenstand] (zuerst Gegenstände). Genauer Titel vor erstem
 *       Treffer; nichts gefunden → Suchseite. Web-Patch 0009 macht daraus Links.
 *   Aushang: Meldungen von features/discord.php (Aktion sw_dc_neu – Belagerungen, Kurier, Taverne) gehen
 *       zusätzlich in den Kanal „Chronik“ (Kategorie „Aushang“) der Haupthalle, als Systemnutzer „Silberwacht“. SW-774: dazu
 *       „Ankündigungen“ und „Ruhmeshalle“ aus features/schankraum-aushang.php (Meldung mit '_kanal'), Realm-Firsts von dort.
 *       Unabhängig davon, ob Discord sendet (Discord bleibt parallel). Braucht SW_SCHANKRAUM_HAUPTHALLE in der CMS-Umgebung
 *       (compose.schankraum.yaml: env_file data/schankraum.env). Je Lauf eine Sitzung: anmelden, senden, abmelden.
 */
function sw_sr_verweis_url(string $q, string $b): string {
    $q = trim(mb_substr($q, 0, 80));
    $falt = fn($s) => function_exists('sw_tav_er_fold') ? sw_tav_er_fold((string) $s) : mb_strtolower(trim((string) $s));
    $treffer = [];
    if ($q !== '' && function_exists('sw_tav_er_vorschlag_dinge')) {
        $treffer = sw_tav_er_vorschlag_dinge($q, $b, 20);
        // [Thrall] ist kein Gegenstand; SW-815: [Wald von Elwynn] auch nicht – unter Gegenständen zählt nur der genaue Name,
        // sonst über alle Bereiche (Gebiete, NPCs, Quests …)
        if ($b !== '' && !array_filter($treffer, fn($t) => $falt($t['t']) === $falt($q))) $treffer = sw_tav_er_vorschlag_dinge($q, '', 20);
    }
    $wahl = null;
    foreach ($treffer as $t) if ($falt($t['t']) === $falt($q)) { $wahl = $t; break; }
    $wahl = $wahl ?? ($treffer[0] ?? null);
    if ($wahl && !empty($wahl['url'])) {
        $u = (string) $wahl['url'];
        if (str_starts_with($u, '/') && !str_starts_with($u, '//')) return home_url($u);
        if (wp_parse_url($u, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST)) return $u;
    }
    return add_query_arg('q', rawurlencode($q), home_url('/suche/'));
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-verweis', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $b = (string) $req->get_param('b');
            $r = new WP_REST_Response(null, 302);
            $r->header('Location', sw_sr_verweis_url((string) $req->get_param('q'), in_array($b, ['items'], true) ? $b : ''));
            $r->header('Cache-Control', 'private, max-age=300');
            return $r;
        },
    ]);
});

/** Aufruf der Chat-API (Docker-Netz). $token leer = mit Tor-Schlüssel (Anmelde-Route). Liefert [Code, Daten]. */
function sw_sr_api(string $methode, string $pfad, $daten = null, string $token = '', array $koepfe = []): array {
    $k = ['Content-Type' => 'application/json'] + $koepfe;
    $token !== '' ? $k['X-Session-Token'] = $token : $k['X-Sw-Schluessel'] = sw_sr_env('SW_SCHANKRAUM_TOR');
    $r = wp_remote_request('http://schankraum-api:14702' . $pfad, ['method' => $methode, 'timeout' => 6, 'headers' => $k,
        'body' => $daten === null ? null : wp_json_encode($daten, JSON_UNESCAPED_UNICODE)]);
    if (is_wp_error($r)) return [0, $r->get_error_message()];
    return [(int) wp_remote_retrieve_response_code($r), json_decode(wp_remote_retrieve_body($r), true)];
}

/** Discord-Embed → Schankraum-Nachricht (Stoat-Embeds kennen keine Felder: die stehen in der Beschreibung). */
function sw_sr_aushang_nachricht(array $e): array {
    $text = trim((string) ($e['description'] ?? ''));
    foreach ((array) ($e['fields'] ?? []) as $f) $text .= "\n**" . ($f['name'] ?? '') . ':** ' . ($f['value'] ?? '');
    if (!empty($e['author']['name'])) $text = '*' . $e['author']['name'] . "*\n" . $text;
    $embed = ['title' => mb_substr((string) ($e['title'] ?? 'Meldung'), 0, 100), 'description' => mb_substr($text, 0, 2000),
        'colour' => sprintf('#%06X', (int) ($e['color'] ?? 0xE2B04A))];
    // SW-774: jedes Ereignis ist anklickbar – ohne eigenes Ziel die passende Übersicht
    $embed['url'] = !empty($e['url']) ? (string) $e['url']
        : home_url(['ankuendigungen' => '/serverstatus/', 'ruhm' => '/bestenliste/'][(string) ($e['_kanal'] ?? '')] ?? '/zeitstrahl/');
    return ['embeds' => [$embed]];
}

function sw_sr_aushang(array $embeds): void {
    $start = microtime(true);
    $t = '';
    try {
        sw_sr_aushang_senden($embeds, $start, $t);
    } catch (Throwable $e) {
        sw_dc_log_sr('Schankraum: Aushang abgebrochen (' . $e->getMessage() . ')');
    }
    if ($t !== '') {   // abmelden, auch nach Fehler oder Zeitüberschreitung
        try { sw_sr_api('POST', '/auth/session/logout', null, $t); } catch (Throwable $e) {}
    }
}

/** Sendet die Meldungen; $t bekommt das Sitzungs-Token (zum Abmelden durch den Aufrufer). Gesamtzeit höchstens 20 s. */
function sw_sr_aushang_senden(array $embeds, float $start, string &$t): void {
    $halle = sw_sr_env('SW_SCHANKRAUM_HAUPTHALLE');
    if (!$embeds || !preg_match('/^[0-9A-Z]{26}$/', $halle) || strlen(sw_sr_env('SW_SCHANKRAUM_TOR')) < 16) return;
    $zeit = fn() => microtime(true) - $start < 20;
    [$c, $s] = sw_sr_api('POST', '/auth/session/silberwacht', null, '', ['X-Sw-Nutzer' => '0', 'X-Sw-Name' => 'Silberwacht']);
    if ($c !== 200 || ($s['result'] ?? '') !== 'Success' || empty($s['token'])) { sw_dc_log_sr('Schankraum: Anmeldung fehlgeschlagen (HTTP ' . $c . ')'); return; }
    $t = (string) $s['token'];
    // SW-774: Kanäle der Kategorie „Aushang“ nach Namen (zwischengespeichert); ohne die neuen Kanäle (Vorlage noch nicht
    // angewandt) landet alles im alten Kanal „Meldungen“
    $kanaele = (array) get_option('sw_sr_aushang_kanaele', []);
    if (!$kanaele && $zeit()) {
        [$c, $h] = sw_sr_api('GET', '/servers/' . $halle, null, $t);
        foreach ((array) ($h['categories'] ?? []) as $kat) {
            if (($kat['title'] ?? '') !== 'Aushang') continue;
            foreach ((array) ($kat['channels'] ?? []) as $cid) {
                if (!$zeit()) break 2;
                [, $k] = sw_sr_api('GET', '/channels/' . $cid, null, $t);
                if (!empty($k['name']) && empty($k['voice'])) $kanaele[(string) $k['name']] = (string) $cid;
            }
        }
        if ($kanaele) update_option('sw_sr_aushang_kanaele', $kanaele, false);
    }
    $n = 0;
    $uebrig = 0;
    $fehlt = [];
    foreach (array_slice($embeds, 0, 10) as $e) {
        $kanal = sw_sr_aushang_ziel($kanaele, (string) ($e['_kanal'] ?? 'chronik'));
        if ($kanal === '') { $fehlt[(string) ($e['_kanal'] ?? 'chronik')] = 1; continue; }
        if (!$zeit()) { $uebrig++; continue; }   // Zeitbudget aufgebraucht: keine weiteren POSTs
        $m = sw_sr_aushang_nachricht((array) $e);
        [$c] = sw_sr_api('POST', '/channels/' . $kanal . '/messages', $m, $t,
            ['Idempotency-Key' => substr(md5(wp_json_encode($m)), 0, 20)]);
        if ($c === 404) { delete_option('sw_sr_aushang_kanaele'); break; }   // Kanal weg (Stunde null): nächstes Mal neu suchen
        if ($c === 200) $n++;
    }
    sw_dc_log_sr("Schankraum: $n Meldung(en) im Aushang" . ($uebrig ? ", $uebrig wegen Zeitbudget nicht gesendet" : '')
        . ($fehlt ? ', kein Kanal für ' . implode(', ', array_keys($fehlt)) : ''));
}

/** SW-774: Kanal-ID zu einer Art (ankuendigungen|chronik|ruhm); fehlt der eigene Kanal, der alte „Meldungen“. */
function sw_sr_aushang_ziel(array $kanaele, string $art): string {
    $name = ['ankuendigungen' => 'Ankündigungen', 'chronik' => 'Chronik', 'ruhm' => 'Ruhmeshalle'][$art] ?? 'Chronik';
    return (string) ($kanaele[$name] ?? $kanaele['Meldungen'] ?? '');
}

function sw_dc_log_sr(string $msg): void {
    if (function_exists('sw_dc_log')) sw_dc_log($msg);
}

// Nicht im Discord-Cron senden (hängt die Chat-API, stirbt sonst dessen Lauf, bevor die Merker gespeichert sind): nur einplanen
add_action('sw_dc_neu', function ($embeds) {
    // SW-774: Realm-Firsts bringt schankraum-aushang.php selbst in die Ruhmeshalle (mit Namen, wenn der Spieler zustimmt);
    // Belagerungen, Kurier und Taverne gehören in die Chronik
    $embeds = array_values(array_filter((array) $embeds, fn($e) => !str_starts_with((string) ($e['title'] ?? ''), '🏆 Realm-First')));
    $embeds = array_map(fn($e) => ['_kanal' => 'chronik'] + (array) $e, $embeds);
    $embeds = array_slice($embeds, 0, 10);
    if ($embeds) wp_schedule_single_event(time(), 'sw_sr_aushang_lauf', [$embeds]);
});
add_action('sw_sr_aushang_lauf', 'sw_sr_aushang');
// SW-769: Die Meldungen sammelt features/discord.php. Ist die Funktion „discord“ aus, lädt die Website sie nicht – dann hier
// laden, damit der Aushang auch ohne Discord läuft (Discord selbst sendet weiter nur mit Adresse und Schalter „an“).
if (!function_exists('sw_dc_collect') && function_exists('sw_sw_state') && sw_sw_state('discord') === 'aus' && is_file(__DIR__ . '/discord.php')) {
    require_once __DIR__ . '/discord.php';
}

// C6 (SW-705) Hüter im Chat und C9 (SW-709) Bildprüfung – Unterdateien wie bei der Taverne (eigene Schalter, Vorgabe aus)
require_once __DIR__ . '/schankraum-hueter.php';
require_once __DIR__ . '/schankraum-bilder.php';
require_once __DIR__ . '/schankraum-stil.php';
require_once __DIR__ . '/schankraum-befehle.php';
require_once __DIR__ . '/schankraum-fenster.php';
require_once __DIR__ . '/schankraum-spiel.php';   // SW-758/759: Flüstern an Bots, Gebietschat
// SW-764: Bilder-Galerie im Chatfenster (Im Chat, Bildarchiv, Hochladen). is_file: steckt erst nach dem nächsten CMS-Bau im Image,
// schankraum.php selbst ist auf Staging eingehängt – ohne die Prüfung stünde die Website nach einem Neustart mit Fatal Error.
if (is_file(__DIR__ . '/schankraum-galerie.php')) require_once __DIR__ . '/schankraum-galerie.php';
require_once __DIR__ . '/schankraum-meldungen.php';   // SW-710: Warnungen der Verwaltung → Kanal Spielleitung
require_once __DIR__ . '/schankraum-post.php';         // SW-710: persönliche Benachrichtigungen als Direktnachricht
if (is_file(__DIR__ . '/schankraum-cain.php')) require_once __DIR__ . '/schankraum-cain.php';   // SW-767: Deckard Cain im Chat (is_file wie oben)
if (is_file(__DIR__ . '/schankraum-aushang.php')) require_once __DIR__ . '/schankraum-aushang.php';   // SW-774: Ankündigungen, Chronik, Ruhmeshalle
if (is_file(__DIR__ . '/schankraum-welt.php')) require_once __DIR__ . '/schankraum-welt.php';   // SW-779: Welt-Liste + Freunde im Spiel
if (is_file(__DIR__ . '/schankraum-fehler.php')) require_once __DIR__ . '/schankraum-fehler.php';   // SW-782: Startfehler des Clients
if (is_file(__DIR__ . '/schankraum-spieler.php')) require_once __DIR__ . '/schankraum-spieler.php';   // SW-780: Spieler hinter den Bots antworten Menschen
if (is_file(__DIR__ . '/schankraum-handel.php')) require_once __DIR__ . '/schankraum-handel.php';   // SW-824: Bieten auf Handelsrufe
