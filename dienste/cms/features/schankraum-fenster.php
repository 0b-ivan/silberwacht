<?php
/**
 * Schankraum als Chatfenster im WoW-Stil unten links auf jeder Website-Seite (SW-755, Figma-Entwurf 12.12.,
 * Vorlagen in design-assets/figma/). Ersetzt die Lasche am rechten Rand (schankraum.php, C4a), solange es an ist.
 *
 * - Spricht selbst mit dem Schankraum-Server (gleiche Herkunft): Sitzung über das Website-Cookie
 *   (POST /schankraum/api/auth/session/silberwacht, im Browser gemerkt), Echtzeit über /schankraum/ws.
 * - Reiter passend zu den Räumen der Haupthalle: fest Allgemein, Handel, die eigene Fraktion, die eigene Gilde und
 *   Flüstern (alle Direktnachrichten); mit „+“ lassen sich weitere sichtbare Textkanäle anheften (Hilfe, Bilder, Meldungen,
 *   Spielleitung …). Sprachkanäle, Bilder-Ansicht und Einstellungen bleiben im vollen Web-Client (↗, eigenes Fenster).
 * - Zeilen wie im Spiel: [17:09] [1. Allgemein] [Lyria]: …, Namen in der Klassenfarbe des Mains (REST schankraum-farben),
 *   /w Name Text flüstert, /r antwortet; Befehle wie /wer oder /hilfe gehen an die Brücke (Antwort kommt unter Flüstern).
 * - Option sw_sr_fenster: aus | vorschau (Vorgabe: nur wer Vorschau sieht, z. B. Admins) | an – „an“ schaltet nur der User.
 */

function sw_srf_an(): bool {
    if (!function_exists('sw_sr_leiste_an') || !sw_sr_leiste_an()) return false;
    if (function_exists('sw_schankraum_erreichbar') && !sw_schankraum_erreichbar()) return false;   // Dienst läuft nicht: kein Fenster „Verbinde …“, auch nicht für Admins
    $s = (string) get_option('sw_sr_fenster', 'vorschau');
    return $s === 'an' || ($s === 'vorschau' && function_exists('sw_sw_previewer') && sw_sw_previewer());
}

/** Klassenfarben: Chat-Nutzer → Farbe des Mains, Charaktername (Brücke) → Farbe; je Eintrag 1 Std. gemerkt. */
function sw_srf_farben(array $chat, array $namen): array {
    $aus = ['chat' => [], 'namen' => []];
    $klassen = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $fehlt_chat = [];
    foreach ($chat as $c) {
        $m = get_transient('sw_srf_fc_' . $c);
        $m === false ? $fehlt_chat[] = $c : ($m !== '' ? $aus['chat'][$c] = $m : null);
    }
    $fehlt_namen = [];
    foreach ($namen as $n) {
        $m = get_transient('sw_srf_fn_' . md5($n));
        $m === false ? $fehlt_namen[] = $n : ($m !== '' ? $aus['namen'][$n] = $m : null);
    }
    if (!$fehlt_chat && !$fehlt_namen) return $aus;
    $guids = [];
    if ($fehlt_chat) {
        $z = sw_sr_zuordnung($fehlt_chat)['chat'];
        foreach ($fehlt_chat as $c) {
            $main = isset($z[$c]) ? (int) sw_sr_person((int) $z[$c])['main'] : 0;
            if ($main) $guids[$main] = $c; else set_transient('sw_srf_fc_' . $c, '', HOUR_IN_SECONDS);
        }
    }
    if ((!$guids && !$fehlt_namen) || !function_exists('sw_bp_db') || !($db = sw_bp_db())) return $aus;
    $n = sw_lm_db_names();
    if ($guids) {
        foreach (sw_lm_rows($db, "SELECT guid, class FROM {$n['char']}.characters WHERE guid IN (" . implode(',', array_map('intval', array_keys($guids))) . ")") as $r) {
            $c = $guids[(int) $r['guid']] ?? '';
            if ($c === '') continue;
            $f = (string) ($klassen[(int) $r['class']][1] ?? '');
            set_transient('sw_srf_fc_' . $c, $f, HOUR_IN_SECONDS);
            if ($f !== '') $aus['chat'][$c] = $f;
        }
    }
    if ($fehlt_namen) {
        $liste = implode(',', array_map(fn($x) => "'" . mysqli_real_escape_string($db, $x) . "'", $fehlt_namen));
        $gefunden = [];
        foreach (sw_lm_rows($db, "SELECT name, class FROM {$n['char']}.characters WHERE name IN ($liste) AND deleteDate IS NULL") as $r) {
            $gefunden[(string) $r['name']] = (string) ($klassen[(int) $r['class']][1] ?? '');
        }
        foreach ($fehlt_namen as $x) {
            $f = $gefunden[$x] ?? '';
            set_transient('sw_srf_fn_' . md5($x), $f, HOUR_IN_SECONDS);
            if ($f !== '') $aus['namen'][$x] = $f;
        }
    }
    mysqli_close($db);
    return $aus;
}

/**
 * SW-762: Gegenstände im Chat verlinken. [Name] → Eintrag (deutscher Name, sonst englischer), Qualität, Börse, Wissensdatenbank.
 * Je Name eine Stunde gemerkt (auch „nicht gefunden“). Mehrdeutige Namen: der höchste Eintrag mit Qualität ≥ 1 zuerst.
 */
function sw_srf_verweise(array $namen): array {
    $aus = [];
    $fehlt = [];
    foreach ($namen as $x) {
        $m = get_transient('sw_srf_vw_' . md5($x));
        if ($m === false) $fehlt[] = $x; elseif (is_array($m)) $aus[$x] = $m;
    }
    if ($fehlt && function_exists('sw_bp_db') && ($db = sw_bp_db())) {
        $n = sw_lm_db_names();
        $liste = implode(',', array_map(fn($x) => "'" . mysqli_real_escape_string($db, $x) . "'", $fehlt));
        $treffer = [];
        $zeilen = array_merge(
            sw_lm_rows($db, "SELECT l.Name AS name, t.entry, t.Quality FROM {$n['world']}.item_template_locale l
                JOIN {$n['world']}.item_template t ON t.entry = l.ID WHERE l.locale = 'deDE' AND l.Name IN ($liste)"),
            sw_lm_rows($db, "SELECT name, entry, Quality FROM {$n['world']}.item_template WHERE name IN ($liste)"));
        foreach ($zeilen as $r) {
            $k = (string) $r['name'];
            $alt = $treffer[$k] ?? null;
            $q = (int) $r['Quality'];
            if (!$alt || ($alt['q'] < 1 && $q >= 1)) $treffer[$k] = ['id' => (int) $r['entry'], 'q' => $q];
        }
        mysqli_close($db);
        $wdb = function_exists('sw_wdb_item_urls') ? sw_wdb_item_urls(array_column($treffer, 'id')) : [];
        foreach ($fehlt as $x) {
            $t = $treffer[$x] ?? null;
            $v = $t ? ['id' => $t['id'], 'q' => $t['q'],
                'boerse' => function_exists('sw_bo_url') ? sw_bo_url($t['id'], $x) : home_url('/boerse/ware/' . $t['id'] . '/'),
                'wdb' => $wdb[$t['id']] ?? ''] : '';
            set_transient('sw_srf_vw_' . md5($x), $v, HOUR_IN_SECONDS);
            if ($v) $aus[$x] = $v;
        }
    }
    return $aus;
}

/**
 * SW-762: Wer steckt hinter einem Namen im Chat? Charakter (Name) oder Chat-Konto (Hauptcharakter des Website-Kontos):
 * Stufe, Volk, Klasse, Gilde, Bot/Spieler, Profil-Link; bei echten Spielern das Chat-Konto zum Flüstern.
 * Den Ort zeigen wir nur bei Bots (echte Spieler erscheinen nirgends mit Ort, wie auf der Karte).
 */
function sw_srf_figur(string $name, string $chat): ?array {
    $wp_von_chat = 0;
    if ($chat !== '') {
        $wp_von_chat = (int) (sw_sr_zuordnung([$chat])['chat'][$chat] ?? 0);
        $p = $wp_von_chat ? sw_sr_person($wp_von_chat) : null;
        if (!$p || !$p['main']) return $p ? ['name' => $p['name'], 'chat' => $chat, 'ohne_charakter' => true] : null;
        $guid = (int) $p['main'];
    }
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return null;
    $n = sw_lm_db_names();
    // SW-780: Im Chat schreiben die Spieler hinter den Bots unter ihrem Spielernamen – der Name führt zu ihrem Main
    $spieler = '';
    if ($chat === '' && function_exists('sw_tav_sp_konten')) {
        foreach (sw_tav_sp_konten() as $k) {
            if (mb_strtolower((string) $k['nick']) === mb_strtolower($name)) { $spieler = (string) $k['nick']; $guid = (int) $k['chars'][0]['guid']; break; }
        }
    }
    $wo = $chat !== '' || $spieler !== '' ? 'c.guid = ' . (int) $guid : "c.name = '" . mysqli_real_escape_string($db, $name) . "'";
    $r = sw_lm_rows($db, "SELECT c.guid, c.name, c.level, c.race, c.class, c.gender, c.zone, c.online, a.username,
            " . (function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'") . " AS bot, g.name AS gilde
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        WHERE $wo AND c.deleteInfos_Account IS NULL LIMIT 1")[0] ?? null;
    mysqli_close($db);
    if (!$r) return null;
    $bot = (bool) $r['bot'];
    $klasse = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']] ?? ['', '#c9d4e2']) : ['', '#c9d4e2'];
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $aus = ['name' => (string) $r['name'], 'guid' => (int) $r['guid'], 'bot' => $bot, 'stufe' => (int) $r['level'],
        'rasse' => defined('SW_P_RACE') ? (SW_P_RACE[(int) $r['race']] ?? '') : '', 'klasse' => $klasse[0], 'farbe' => $klasse[1],
        'fraktion' => in_array((int) $r['race'], $allianz, true) ? 'Allianz' : 'Horde', 'gilde' => (string) ($r['gilde'] ?? ''),
        'online' => (bool) $r['online'], 'profil' => home_url('/charakter/' . rawurlencode((string) $r['name']) . '/')];
    if ($spieler !== '') $aus['spieler'] = $spieler;
    if ($bot && (int) $r['zone'] && function_exists('sw_p_area')) $aus['ort'] = sw_p_area((int) $r['zone']);
    if (!$bot) {
        $wpid = $wp_von_chat;
        if ($chat !== '') $aus['chat'] = $chat;
        else {
            $wp = get_user_by('login', strtolower((string) $r['username'])) ?: get_user_by('login', (string) $r['username']);
            $wpid = $wp ? (int) $wp->ID : 0;
            $c = $wp ? (string) (sw_sr_zuordnung([], [(int) $wp->ID])['nutzer'][(int) $wp->ID] ?? '') : '';
            if ($c !== '') $aus['chat'] = $c;
        }
        // SW-772: Server-Daten des Spielers (Ruhm, Abzeichen, Erfolge, Spielzeit, Glut, Steckbrief) für die Namenskarte –
        // nicht bei verborgenen Charakteren (sonst verriete die Karte, wem er gehört)
        if ($wpid && function_exists('sw_sr_profil_mehr') && !in_array((int) $r['guid'], sw_sr_verborgen($wpid), true)) {
            $selbst = $wpid === get_current_user_id();
            $aus['mehr'] = sw_sr_profil_mehr($wpid, sw_sr_charaktere($wpid, $selbst), $selbst);
        }
    }
    return $aus;
}

/**
 * „Gesehen“ in Direktnachrichten (SW-763): Lesestand des Gegenübers aus der Backend-Route
 * /auth/session/silberwacht/gelesen (Patch 0007). Gegenseitig wie bei Messengern üblich: Wer Lesebestätigungen abschaltet
 * (User-Meta sw_sr_gesehen_aus, „Mein Silberwacht“), sieht auch bei anderen kein „Gesehen“. Ergebnis je Kanal:
 * bis = ID der zuletzt gelesenen Nachricht, '' = noch nicht geöffnet, null = keine Angabe (abgeschaltet, Bot, unbekannt).
 */
function sw_srf_gesehen(int $uid, array $kanaele): array {
    $aus = [];
    foreach ($kanaele as $k) $aus[$k] = null;
    if (!$uid || !$kanaele || get_user_meta($uid, 'sw_sr_gesehen_aus', true)) return $aus;
    $ich = sw_sr_zuordnung([], [$uid])['nutzer'][$uid] ?? '';
    $tor = sw_sr_env('SW_SCHANKRAUM_TOR');
    if ($ich === '' || strlen($tor) < 16) return $aus;
    $r = wp_remote_post('http://schankraum-api:14702/auth/session/silberwacht/gelesen', [
        'timeout' => 3, 'headers' => ['Content-Type' => 'application/json', 'X-Sw-Schluessel' => $tor],
        'body' => wp_json_encode(['nutzer' => $ich, 'kanaele' => array_values($kanaele)]),
    ]);
    $d = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? null : json_decode(wp_remote_retrieve_body($r), true);
    if (!is_array($d)) return $aus;
    $partner = [];
    foreach ($d as $k => $g) if (array_key_exists($k, $aus)) $partner[$k] = (string) ($g['partner'] ?? '');
    $wp = sw_sr_zuordnung(array_values(array_filter($partner)), [])['chat'];
    foreach ($partner as $k => $p) {
        $pu = (int) ($wp[$p] ?? 0);
        if (!$pu || get_user_meta($pu, 'sw_sr_gesehen_aus', true)) continue;   // System/fremd oder Gegenüber hat abgeschaltet
        $aus[$k] = (string) ($d[$k]['bis'] ?? '');
    }
    return $aus;
}

/**
 * Namensvorschläge für /w im Chatfenster (SW-766): Charaktere, deren Name so anfängt (ab 3 Buchstaben), höchstens 8.
 * Reihenfolge: online vor offline, Spieler vor Bots, dann Stufe. Gelöschte und eigene Charaktere fehlen.
 */
/** Chat-ID des Systemnutzers „Silberwacht“ (Konto wp-0), einmal erfragt und gemerkt (SW-766). */
function sw_srf_system_id(): string {
    $id = (string) get_option('sw_sr_system_id', '');
    if ($id !== '' || !function_exists('sw_srb_sitzung')) return $id;
    if (get_transient('sw_sr_system_id_warte')) return '';
    set_transient('sw_sr_system_id_warte', 1, 5 * MINUTE_IN_SECONDS);
    $t = '';
    if (!sw_srb_sitzung($t)) return '';
    [$c, $ich] = sw_sr_api('GET', '/users/@me', null, $t);
    sw_sr_api('POST', '/auth/session/logout', null, $t);
    $id = $c === 200 && preg_match('/^[0-9A-Z]{26}$/', (string) ($ich['_id'] ?? '')) ? (string) $ich['_id'] : '';
    if ($id !== '') update_option('sw_sr_system_id', $id, true);
    return $id;
}

function sw_srf_suche(string $q, int $uid = 0): array {
    if (mb_strlen($q) < 3 || mb_strlen($q) > 12 || !preg_match('/^[\p{L}]+$/u', $q)) return [];
    if (!function_exists('sw_bp_db') || !($db = sw_bp_db())) return [];
    $n = sw_lm_db_names();
    $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $rows = sw_lm_rows($db, "SELECT c.name, c.level, c.class, c.online, $bot AS bot
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.name LIKE '" . mysqli_real_escape_string($db, addcslashes($q, '%_')) . "%' AND c.deleteInfos_Account IS NULL
          " . (($u = $uid ? get_userdata($uid) : null) ? "AND UPPER(a.username) <> UPPER('" . mysqli_real_escape_string($db, $u->user_login) . "')" : '') . "
        ORDER BY c.online DESC, bot ASC, c.level DESC, c.name LIMIT 8");
    mysqli_close($db);
    $aus = [];
    foreach ($rows as $r) {
        $k = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']] ?? ['', '#c9d4e2']) : ['', '#c9d4e2'];
        $aus[] = ['name' => (string) $r['name'], 'stufe' => (int) $r['level'], 'klasse' => $k[0], 'farbe' => $k[1],
            'bot' => (bool) $r['bot'], 'online' => (bool) $r['online']];
    }
    return $aus;
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-suche', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            return new WP_REST_Response(['namen' => sw_srf_suche(trim((string) $req->get_param('q')), get_current_user_id())], 200, ['Cache-Control' => 'private, max-age=30']);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-gesehen', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $k = array_slice(array_values(array_unique(array_filter(explode(',', (string) $req->get_param('kanaele')),
                fn($c) => (bool) preg_match('/^[0-9A-Z]{26}$/', $c)))), 0, 20);
            return new WP_REST_Response(['bis' => (object) sw_srf_gesehen(get_current_user_id(), $k)], 200, ['Cache-Control' => 'no-store']);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-gesehen-einstellung', [
        'methods' => 'POST',
        'permission_callback' => fn() => is_user_logged_in(),   // mit REST-Nonce aus der Kachel
        'callback' => function (WP_REST_Request $req) {
            $uid = get_current_user_id();
            rest_sanitize_boolean($req->get_param('an')) ? delete_user_meta($uid, 'sw_sr_gesehen_aus') : update_user_meta($uid, 'sw_sr_gesehen_aus', 1);
            return new WP_REST_Response(['an' => !get_user_meta($uid, 'sw_sr_gesehen_aus', true)], 200);
        },
    ]);
});

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-figur', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $name = trim((string) $req->get_param('name'));
            $chat = (string) $req->get_param('chat');
            if ($chat !== '' && !preg_match('/^[0-9A-Z]{26}$/', $chat)) $chat = '';
            if ($chat === '' && ($name === '' || mb_strlen($name) > 24)) return new WP_REST_Response(['figur' => null], 200);
            return new WP_REST_Response(['figur' => sw_srf_figur($name, $chat)], 200, ['Cache-Control' => 'private, max-age=60']);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-verweise', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $namen = array_slice(array_values(array_unique(array_filter(array_map('trim', explode('|', (string) $req->get_param('g'))),
                fn($x) => $x !== '' && mb_strlen($x) <= 64))), 0, 60);
            return new WP_REST_Response(['g' => (object) sw_srf_verweise($namen)], 200, ['Cache-Control' => 'private, max-age=300']);
        },
    ]);
    register_rest_route('sw/v1', '/schankraum-farben', [
        'methods' => 'GET',
        'permission_callback' => 'sw_sr_rest_leser',
        'callback' => function (WP_REST_Request $req) {
            $chat = array_slice(array_values(array_filter(explode(',', (string) $req->get_param('chat')),
                fn($c) => (bool) preg_match('/^[0-9A-Z]{26}$/', $c))), 0, 100);
            $namen = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) $req->get_param('namen'))),
                fn($x) => $x !== '' && mb_strlen($x) <= 32)), 0, 100);
            $f = sw_srf_farben($chat, $namen);
            return new WP_REST_Response(['chat' => (object) $f['chat'], 'namen' => (object) $f['namen']], 200);
        },
    ]);
});

/** User 13.12.: in der Leiste neben „x online“ auch die Bots im Spiel – Zahl 60 s gemerkt (eine Abfrage für alle Besucher). */
function sw_srf_bots_online(): int {
    $z = get_transient('sw_srf_bots_online');
    if ($z !== false) return (int) $z;
    $zahl = 0;
    if (function_exists('sw_bp_db') && function_exists('sw_lm_db_names') && ($db = sw_bp_db())) {
        $n = sw_lm_db_names();
        $r = sw_lm_rows($db, "SELECT COUNT(*) z FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE c.online = 1 AND " . (function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'"));
        mysqli_close($db);
        $zahl = (int) ($r[0]['z'] ?? 0);
    }
    set_transient('sw_srf_bots_online', $zahl, 60);
    return $zahl;
}

add_action('wp_footer', function () {
    if (!sw_srf_an()) return;
    $uid = get_current_user_id();
    $p = sw_sr_person($uid);
    $symbol = get_stylesheet_directory_uri() . '/assets/schankraum/symbol-schankraum.webp';
    ?>
<div id="sw-srf" class="sw-srf ist-zu" data-chat="<?php echo esc_url(home_url('/schankraum/')); ?>"
  data-farben="<?php echo esc_url(rest_url('sw/v1/schankraum-farben')); ?>"
  data-chatnutzer="<?php echo esc_url(rest_url('sw/v1/schankraum-chatnutzer')); ?>"
  data-verweise="<?php echo esc_url(rest_url('sw/v1/schankraum-verweise')); ?>" data-figur="<?php echo esc_url(rest_url('sw/v1/schankraum-figur')); ?>"
  data-gesehen="<?php echo esc_url(rest_url('sw/v1/schankraum-gesehen')); ?>" data-bots="<?php echo (int) sw_srf_bots_online(); ?>"
  data-suche="<?php echo esc_url(rest_url('sw/v1/schankraum-suche')); ?>"
  data-system="<?php echo esc_attr(sw_srf_system_id()); ?>"
  <?php if (function_exists('sw_src_an') && sw_src_an() && ($cain = sw_src_id()) !== ''): // SW-767: Deckard Cain ?>data-cain="<?php echo esc_attr($cain); ?>" data-cain-anstoss="<?php echo esc_url(rest_url('sw/v1/schankraum-cain-anstoss')); ?>"<?php endif; ?>
  data-held="<?php echo $p['main'] ? 1 : 0; ?>" data-profil="<?php echo esc_url(home_url('/charakter/')); ?>"
  data-ich="<?php echo esc_attr($p['name']); ?>" data-wp="<?php echo (int) $uid; ?>"
  data-fraktion="<?php echo esc_attr(['allianz' => 'Allianz', 'horde' => 'Horde'][$p['fraktion']] ?? ''); ?>"
  data-gilden="<?php echo esc_attr(wp_json_encode(array_values($p['gilden']))); ?>"
<?php if (function_exists('sw_srsp_an') && sw_srsp_an()) : ?>
  data-botfl="<?php echo esc_url(rest_url('sw/v1/schankraum-botfluestern')); ?>"
  data-gebiet="<?php echo esc_url(rest_url('sw/v1/schankraum-gebiet')); ?>"
  data-nonce="<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>"
  data-spende="<?php echo function_exists('sw_srsp_sichtbar') && sw_srsp_sichtbar() ? '1' : '0'; ?>"
  data-handel="<?php echo function_exists('sw_srhd_sichtbar') && sw_srhd_sichtbar() ? '1' : '0'; ?>"
<?php endif; ?>>
  <button type="button" class="sw-srf-leiste" aria-expanded="false" aria-controls="sw-srf-offen" title="Schankraum öffnen">
    <img src="<?php echo esc_url($symbol); ?>" alt="" width="34" height="34" draggable="false">
    <span class="sw-srf-leiste-text"><b>Schankraum</b><small><i class="sw-srf-punkt"></i><span class="sw-srf-online">Verbinde …</span></small></span>
    <i class="sw-srf-zahl" hidden></i>
    <span class="sw-srf-pfeil" aria-hidden="true">⌃</span>
  </button>
  <section id="sw-srf-offen" class="sw-srf-offen" aria-label="Schankraum" hidden>
    <div class="sw-srf-griff" title="Ziehen zum Vergrößern · Doppelklick: zurück auf Normalgröße" aria-hidden="true"></div>
    <div class="sw-srf-titel" title="Ziehen zum Verschieben – rastet in einer Ecke ein">
      <img src="<?php echo esc_url($symbol); ?>" alt="" width="22" height="22" draggable="false"><span>Schankraum</span>
      <span class="sw-srf-knoepfe">
        <button type="button" class="sw-srf-deck" title="Hintergrund heller/dunkler" aria-label="Hintergrund umschalten">◐</button>
        <button type="button" class="sw-srf-voll" title="Groß öffnen – voller Schankraum in eigenem Fenster, im selben Raum (Sprache, Bilder, Einstellungen)" aria-label="Vollen Schankraum öffnen">↗</button>
        <button type="button" class="sw-srf-min" title="Einklappen" aria-label="Einklappen">−</button>
      </span>
    </div>
    <div class="sw-srf-box">
      <div class="sw-srf-reiter" role="tablist"></div>
      <div class="sw-srf-menue" hidden></div>
      <div class="sw-srf-karte" hidden></div>
      <div class="sw-srf-verlauf" role="log" aria-live="polite"><div class="sw-srf-zeilen"></div></div>
      <form class="sw-srf-eingabe" autocomplete="off">
        <button type="button" class="sw-srf-datei" title="Bild anhängen" aria-label="Bild anhängen">+</button>
        <input type="file" accept="image/*" hidden>
        <label class="sw-srf-ziel" for="sw-srf-text">Allgemein:</label>
        <input id="sw-srf-text" class="sw-srf-text" type="text" maxlength="2000" placeholder="Enter zum Schreiben · /hilfe für Befehle">
        <button type="button" class="sw-srf-emoji" title="Emoji" aria-label="Emoji einfügen">☺</button>
        <div class="sw-srf-emojis" hidden></div>
        <ul class="sw-srf-namen" role="listbox" aria-label="Namensvorschläge" hidden></ul>
        <button type="submit" class="sw-srf-senden" title="Senden" aria-label="Senden">➤</button>
      </form>
      <div class="sw-srf-fuss"><span><i class="sw-srf-punkt"></i><span class="sw-srf-status">Verbinde …</span><span class="sw-srf-tippt" hidden></span></span><span>Enter ↵ senden · /w Name flüstern</span></div>
    </div>
  </section>
</div>
<style>
.sw-srf { --sw-srf-a: var(--sw-akzent-rgb, 226, 176, 74); --sw-srf-deck: .82; position: fixed; z-index: 9960; left: 24px; bottom: 24px;
  font: 14px/1.45 var(--wp--preset--font-family--fira-sans, "Fira Sans"), system-ui, sans-serif; color: #f1e3cf; }
.sw-srf button { font: inherit; color: inherit; cursor: pointer; }
.sw-srf [hidden] { display: none !important; }
.sw-srf-leiste { display: flex; align-items: center; gap: 10px; width: 270px; padding: 8px 12px 8px 9px; text-align: left;
  background: rgba(12, 10, 8, .9); border: 1px solid rgba(var(--sw-srf-a), .35); border-radius: 4px; box-shadow: 0 6px 22px rgba(0, 0, 0, .45); }
.sw-srf-leiste:hover, .sw-srf-leiste:focus-visible { border-color: rgba(var(--sw-srf-a), .7); }
.sw-srf-leiste img { flex: none; border-radius: 6px; }
.sw-srf-leiste-text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.sw-srf-leiste-text b { font: 600 17px/1.2 var(--wp--preset--font-family--vollkorn, "Vollkorn"), Georgia, serif; color: rgb(var(--sw-srf-a)); }
.sw-srf-leiste-text small { font-size: 11px; color: #cbbfa9; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sw-srf-punkt { display: inline-block; width: 7px; height: 7px; margin-right: 5px; border-radius: 50%; background: #7a7266; vertical-align: 1px; }
.sw-srf.ist-verbunden .sw-srf-punkt { background: #6fc276; }
.sw-srf-zahl { min-width: 18px; height: 20px; padding: 0 5px; box-sizing: border-box; border-radius: 3px; font: 600 12px/20px system-ui, sans-serif;
  font-style: normal; text-align: center; background: #b8893b; color: #1a130a; }
.sw-srf-pfeil { font-size: 18px; color: #e8d9c0; line-height: 1; }
.sw-srf-offen { position: relative; width: min(var(--sw-srf-b, 560px), calc(100vw - 48px)); }
/* SW-757: Größe ziehen (User 12.12.: „Chat auch größer ziehen können“) – Griff an der freien oberen Ecke */
.sw-srf-griff { position: absolute; z-index: 3; top: -6px; left: -6px; width: 18px; height: 18px; cursor: nwse-resize; touch-action: none;
  opacity: .45; transition: opacity .15s; }
.sw-srf-griff::before { content: ""; position: absolute; inset: 5px; border-top: 2px solid rgb(var(--sw-srf-a)); border-left: 2px solid rgb(var(--sw-srf-a));
  border-radius: 3px 0 0 0; }
.sw-srf-griff.ist-rechts { left: auto; right: -6px; cursor: nesw-resize; }
.sw-srf-griff.ist-rechts::before { border-left: 0; border-right: 2px solid rgb(var(--sw-srf-a)); border-radius: 0 3px 0 0; }
.sw-srf:hover .sw-srf-griff, .sw-srf.ist-groesse .sw-srf-griff { opacity: 1; }
.sw-srf.ist-groesse, .sw-srf.ist-groesse * { user-select: none; }
.sw-srf-titel { display: flex; align-items: center; gap: 8px; height: 30px; padding: 2px 4px 4px 4px; border-radius: 6px 6px 0 0;
  /* User 12.12.: leicht abdunkeln, damit der Titel auf hellen Seiten lesbar bleibt */
  background: linear-gradient(180deg, rgba(12, 9, 6, .6), rgba(12, 9, 6, .42)); -webkit-backdrop-filter: blur(3px); backdrop-filter: blur(3px); }
.sw-srf-titel > span:first-of-type { font: 500 15px/1 var(--wp--preset--font-family--vollkorn, "Vollkorn"), Georgia, serif; color: #e8d9c0;
  text-shadow: 0 1px 3px rgba(0, 0, 0, .9); }
.sw-srf-knoepfe { margin-left: auto; display: flex; gap: 4px; opacity: .55; transition: opacity .15s; }
.sw-srf:hover .sw-srf-knoepfe, .sw-srf-knoepfe:focus-within { opacity: 1; }
.sw-srf-knoepfe button { width: 26px; height: 26px; padding: 0; border: 1px solid rgba(255, 255, 255, .1); border-radius: 4px;
  background: rgba(20, 17, 14, .75); font-size: 14px; line-height: 1; }
.sw-srf-knoepfe button:hover, .sw-srf-knoepfe button:focus-visible { background: rgba(var(--sw-srf-a), .22); }
.sw-srf-box { position: relative; display: flex; flex-direction: column; height: min(var(--sw-srf-h, 310px), calc(100vh - 170px));
  background: rgba(12, 10, 8, var(--sw-srf-deck)); -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
  border: 1px solid rgba(var(--sw-srf-a), .28); border-radius: 4px; box-shadow: 0 8px 30px rgba(0, 0, 0, .45); }
.sw-srf.ist-hell .sw-srf-box { --sw-srf-deck: .5; }
.sw-srf-reiter { display: flex; align-items: stretch; gap: 2px; padding: 0 6px; border-bottom: 1px solid rgba(var(--sw-srf-a), .18); overflow-x: auto; scrollbar-width: none; }
.sw-srf-reiter button { display: flex; align-items: center; gap: 6px; flex: none; padding: 8px 12px 6px; border: 0; border-bottom: 2px solid transparent;
  background: none; font: 500 15px/1.2 var(--wp--preset--font-family--vollkorn, "Vollkorn"), Georgia, serif; color: #b9a98e; white-space: nowrap; }
.sw-srf-reiter button:hover { color: #efe2ca; }
.sw-srf-reiter button[aria-selected="true"] { color: #f6ead3; font-weight: 700; border-bottom-color: rgb(var(--sw-srf-a)); }
.sw-srf-reiter .sw-srf-n { min-width: 14px; height: 15px; padding: 0 3px; box-sizing: border-box; border-radius: 3px; background: rgba(var(--sw-srf-a), .55);
  color: #1a130a; font: 600 10px/15px system-ui, sans-serif; text-align: center; }
.sw-srf-reiter .sw-srf-gruen { width: 6px; height: 6px; border-radius: 50%; background: #6fc276; }
/* SW-763: „schreibt …“ (wie Slack unten links) und „Gesehen“ */
.sw-srf-tippt { font-style: italic; color: #c9bfa8; }
.sw-srf-pkt { display: inline-flex; gap: 2px; margin-left: 3px; vertical-align: middle; }
.sw-srf-pkt b { width: 3px; height: 3px; border-radius: 50%; background: currentColor; animation: sw-srf-pkt 1.2s infinite ease-in-out; }
.sw-srf-pkt b:nth-child(2) { animation-delay: .2s; } .sw-srf-pkt b:nth-child(3) { animation-delay: .4s; }
@keyframes sw-srf-pkt { 0%, 60%, 100% { opacity: .25; transform: translateY(0); } 30% { opacity: 1; transform: translateY(-2px); } }
.sw-srf-reiter [data-r="fl"].ist-tippt::after { content: "…"; margin-left: 3px; color: #e2b04a; animation: sw-srf-blink 1.2s infinite; }
@keyframes sw-srf-blink { 50% { opacity: .3; } }
.sw-srf-haken { margin-left: 4px; font-size: 11px; letter-spacing: -3px; color: #8f846f; white-space: nowrap; }
.sw-srf-haken.ist-gelesen { color: #5fb0ef; }
@media (prefers-reduced-motion: reduce) { .sw-srf-pkt b, .sw-srf-reiter [data-r="fl"].ist-tippt::after { animation: none; opacity: .8; } }
.sw-srf-reiter .sw-srf-plus { position: sticky; right: -6px; margin-left: auto; padding: 4px 10px; font: 300 22px/1 system-ui, sans-serif; color: #e8d9c0;
  background: linear-gradient(90deg, transparent, rgba(12, 10, 8, .95) 30%); }
.sw-srf-menue, .sw-srf-emojis { position: absolute; z-index: 2; background: rgba(18, 15, 12, .97); border: 1px solid rgba(var(--sw-srf-a), .35);
  border-radius: 4px; box-shadow: 0 8px 24px rgba(0, 0, 0, .5); }
.sw-srf-menue { top: 38px; right: 6px; min-width: 200px; max-height: 240px; overflow-y: auto; padding: 6px 0; }
.sw-srf-menue h4 { margin: 6px 12px 2px; font: 600 10px/1.4 system-ui, sans-serif; letter-spacing: .08em; text-transform: uppercase; color: #9c8f78; }
.sw-srf-menue button { display: flex; width: 100%; justify-content: space-between; gap: 12px; padding: 5px 12px; border: 0; background: none; text-align: left; }
.sw-srf-menue button:hover { background: rgba(var(--sw-srf-a), .15); }
.sw-srf-menue p { margin: 6px 12px; font-size: 12px; color: #9c8f78; }
.sw-srf-verlauf { flex: 1; min-height: 0; overflow-y: auto; display: flex; flex-direction: column; padding: 8px 12px 6px; scrollbar-width: thin;
  scrollbar-color: rgba(var(--sw-srf-a), .35) transparent; }
.sw-srf-zeilen { margin-top: auto; }
.sw-srf-zeilen p { margin: 0 0 3px; overflow-wrap: anywhere; color: #f4dcc7; text-shadow: 0 1px 2px rgba(0, 0, 0, .8); }
.sw-srf-zeilen .sw-srf-z { font-size: 11px; color: #8d8273; margin-right: 4px; }
.sw-srf-zeilen .sw-srf-name { cursor: pointer; }
.sw-srf-karte { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; padding: 8px 12px; border-bottom: 1px solid rgba(var(--sw-srf-a), .18);
  background: linear-gradient(180deg, rgba(var(--sw-srf-a), .10), rgba(var(--sw-srf-a), .03)); font: 13px/1.35 system-ui, sans-serif; color: #c9bba3; }
.sw-srf-karte[hidden] { display: none; }
.sw-srf-karte b { font: 600 15px/1.2 var(--wp--preset--font-family--vollkorn, "Vollkorn"), Georgia, serif; color: #f1e4cb; }
.sw-srf-karte span { flex: 1 1 auto; min-width: 0; }
.sw-srf-karte .sw-srf-on { font-style: normal; color: #6fdc6f; }
.sw-srf-karte a.sw-srf-profil { flex: none; margin-left: auto; padding: 3px 10px; border: 1px solid rgba(var(--sw-srf-a), .55); border-radius: 3px;
  color: rgb(var(--sw-srf-a)); text-decoration: none; font-weight: 600; }
.sw-srf-karte a.sw-srf-profil:hover { background: rgba(var(--sw-srf-a), .16); }
.sw-srf-zeilen a.sw-srf-ding { text-decoration: underline dotted; text-decoration-thickness: 1px; text-underline-offset: 3px;
  text-decoration-color: rgba(255, 255, 255, .45); }
.sw-srf-zeilen a.sw-srf-ding:hover { text-decoration-style: solid; text-decoration-color: currentColor; }
.sw-srf-namemenue { position: absolute; z-index: 5; min-width: 150px; padding: 4px 0; background: rgba(18, 15, 12, .97);
  border: 1px solid rgba(var(--sw-srf-a), .45); border-radius: 4px; box-shadow: 0 8px 24px rgba(0, 0, 0, .6); font: 14px/1.3 system-ui, sans-serif; }
.sw-srf-namemenue b { display: block; padding: 4px 12px 5px; color: rgb(var(--sw-srf-a)); font-weight: 600; border-bottom: 1px solid rgba(255, 255, 255, .08); }
.sw-srf-namemenue button, .sw-srf-namemenue a { display: block; width: 100%; padding: 5px 12px; border: 0; background: none; color: #e8d9c0;
  text-align: left; text-decoration: none; font: inherit; cursor: pointer; box-sizing: border-box; }
.sw-srf-namemenue button:hover, .sw-srf-namemenue a:hover { background: rgba(var(--sw-srf-a), .16); }
.sw-srf-zeilen .sw-srf-name:hover { text-decoration: underline; }
/* SW-772: Namenskarte beim Überfahren eines Namens */
.sw-srf-hk { position: fixed; z-index: 100000; width: 280px; padding: 10px 12px; background: rgba(18, 15, 12, .97); color: #e8d9c0;
  border: 1px solid rgba(201, 162, 39, .55); border-radius: 6px; box-shadow: 0 10px 28px rgba(0, 0, 0, .65); font: 13px/1.4 system-ui, sans-serif; }
.sw-srf-hk[hidden] { display: none; }
.sw-srf-hk > b { display: block; font: 600 16px/1.2 var(--wp--preset--font-family--vollkorn, "Vollkorn"), Georgia, serif; color: #f1e4cb; }
.sw-srf-hk .z { display: block; opacity: .85; margin-top: 2px; }
.sw-srf-hk .sw-srf-on { font-style: normal; color: #6fdc6f; }
.sw-srf-hk .w { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 8px; padding-top: 7px; border-top: 1px solid rgba(255, 255, 255, .08); }
.sw-srf-hk .w div { display: flex; flex-direction: column; }
.sw-srf-hk .w b { font-size: 15px; color: #f1e4cb; }
.sw-srf-hk .w small { font-size: 11px; opacity: .75; }
.sw-srf-hk .abz { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 7px; }
.sw-srf-hk .abz img { width: 24px; height: 24px; border-radius: 4px; border: 2px solid #8c6239; }
.sw-srf-hk .abz img[data-s="2"] { border-color: #c0c6cf; }
.sw-srf-hk .abz img[data-s="3"] { border-color: #e2b04a; }
.sw-srf-hk .glut { display: flex; align-items: center; gap: 8px; margin-top: 7px; font-size: 12px; }
.sw-srf-hk .glut i { width: 70px; height: 6px; border-radius: 3px; background: rgba(255, 255, 255, .12); overflow: hidden; flex: none; }
.sw-srf-hk .glut i span { display: block; height: 100%; background: linear-gradient(90deg, #a5522c, #e2b04a); }
.sw-srf-hk .rf, .sw-srf-hk .sb { display: block; margin-top: 6px; font-size: 12px; }
.sw-srf-hk .sb { color: #e07a5f; text-decoration: none; }
.sw-srf-hk a.sw-srf-profil { display: inline-block; margin-top: 8px; color: rgb(201, 162, 39); font-size: 12px; text-decoration: none; }
.sw-srf-hk a:hover { text-decoration: underline; }
.sw-srf-hk .ab { margin-top: 7px; font-size: 12px; }
.sw-srf-hk .ab small { display: block; opacity: .7; font-size: 11px; margin-bottom: 1px; }
.sw-srf-hk .ab > span { display: grid; grid-template-columns: minmax(0, 1fr) 54px auto; gap: 6px; align-items: center; }
.sw-srf-hk .ab i { font-style: normal; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sw-srf-hk .ab em { height: 4px; border-radius: 2px; background: rgba(255, 255, 255, .12); overflow: hidden; }
.sw-srf-hk .ab em span { display: block; height: 100%; }
.sw-srf-hk .ab b { grid-column: 3; font-weight: 500; white-space: nowrap; }
.sw-srf-zeilen p.ist-system { color: #ffd34a; }
.sw-srf-zeilen p.ist-fluestern { color: #ff8cff; }
.sw-srf-zeilen p.ist-gilde { color: #6ce06c; }
.sw-srf-zeilen p.ist-gebiet { color: #ffc0c0; }
.sw-srf-weg { margin-left: 2px; font-style: normal; opacity: .55; font-size: 14px; line-height: 1; }
.sw-srf-weg:hover { opacity: 1; color: #ff9b7a; }
.sw-srf-zeilen p.ist-leitung { color: #ff9b52; }
.sw-srf-zeilen p.ist-fehler { color: #ff7b6b; }
.sw-srf-zeilen a { color: #8fc7ff; }
.sw-srf-namemenue.ist-gold { width: 220px; display: flex; flex-direction: column; gap: 5px; }
.sw-srf-namemenue.ist-gold label { display: flex; flex-direction: column; font-size: .85em; gap: 2px; }
.sw-srf-namemenue.ist-gold select, .sw-srf-namemenue.ist-gold input { font: inherit; font-size: .9em; background: rgba(0,0,0,.45); color: inherit; border: 1px solid rgba(230,200,115,.4); border-radius: 3px; padding: 1px 4px; }
.sw-srf-gs-b input { width: 46px; }
.sw-srf-gs-i { font-size: .85em; opacity: .8; }
.sw-srf-hd { font-size: .92em; }
.sw-srf-hdk { font: inherit; font-size: .9em; padding: 0 7px; margin-left: 2px; border: 1px solid #c9a24a; border-radius: 3px; background: #c9a24a; color: #1b1308; cursor: pointer; line-height: 1.5; }
.sw-srf-hdk.ist-leise { background: transparent; color: #e6c873; }
.sw-srf-hdk:disabled { opacity: .5; cursor: default; }
.sw-srf-hdi { opacity: .7; }
.sw-srf-hdb, .sw-srf-hdv { display: block; margin: 3px 0 2px 10px; }
.sw-srf-hdb select, .sw-srf-hdb input { font: inherit; font-size: .9em; background: rgba(0,0,0,.45); color: inherit; border: 1px solid rgba(230,200,115,.4); border-radius: 3px; padding: 0 3px; }
.sw-srf-hdb input { width: 48px; }
.sw-srf-hdb em { display: block; opacity: .75; font-style: normal; font-size: .9em; }
.sw-srf-hdv > span { display: block; }
.sw-srf-hdv [data-st="angenommen"] u { color: #7fd17f; text-decoration: none; }
.sw-srf-hdv [data-st="abgelehnt"] u, .sw-srf-hdv [data-st="fehler"] u { color: #e08a7a; text-decoration: none; }
.sw-srf-hdv [data-st="offen"] u { opacity: .7; text-decoration: none; }
.sw-srf-zeilen img.sw-srf-bild { display: block; max-width: 220px; max-height: 140px; margin: 3px 0 2px; border-radius: 3px; cursor: zoom-in; }
.sw-srf-eingabe { position: relative; display: flex; align-items: center; gap: 4px; height: 36px; margin: 0 8px; padding: 0 4px;
  border: 1px solid rgba(var(--sw-srf-a), .45); border-radius: 3px; background: rgba(0, 0, 0, .35); }
.sw-srf-eingabe:focus-within { border-color: rgba(var(--sw-srf-a), .8); }
.sw-srf-eingabe > button { flex: none; width: 30px; height: 30px; padding: 0; border: 0; background: none; font-size: 20px; line-height: 1; color: #e8d9c0; }
.sw-srf-eingabe > button:hover { color: #fff; }
.sw-srf-senden { border-left: 1px solid rgba(var(--sw-srf-a), .3) !important; color: rgb(var(--sw-srf-a)) !important; font-size: 17px !important; }
.sw-srf-ziel { flex: none; max-width: 40%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; color: #eadcc4; }
.sw-srf-text { flex: 1; min-width: 0; height: 100%; padding: 0 4px; border: 0; outline: 0; background: none; color: #fff; font: inherit; }
.sw-srf-text::placeholder { color: #9c907c; }
.sw-srf-namen { position: absolute; z-index: 3; left: 8px; right: 8px; bottom: calc(100% + 4px); margin: 0; padding: 4px; list-style: none;
  background: rgba(18, 15, 12, .97); border: 1px solid rgba(var(--sw-srf-a), .35); border-radius: 8px; box-shadow: 0 8px 24px rgba(0, 0, 0, .5); }
.sw-srf-namen li { display: flex; align-items: center; gap: 8px; padding: 5px 8px; border-radius: 5px; cursor: pointer; font-size: 13px; }
.sw-srf-namen li span { color: #8f846f; font-size: 11.5px; }
.sw-srf-namen li .sw-srf-on { margin-left: auto; width: 7px; height: 7px; border-radius: 50%; background: #6fc276; }
.sw-srf-namen li[aria-selected="true"], .sw-srf-namen li:hover { background: rgba(var(--sw-srf-a), .16); }
.sw-srf-emojis { bottom: 40px; right: 0; display: grid; grid-template-columns: repeat(8, 30px); gap: 2px; padding: 6px;
  max-height: min(260px, 50vh); overflow-y: auto; overscroll-behavior: contain; }   /* SW-828: 60+ Emojis der Halle */
.sw-srf-emojis button { width: 30px; height: 30px; padding: 0; border: 0; border-radius: 4px; background: none; font-size: 18px; }
.sw-srf-emojis button:hover { background: rgba(var(--sw-srf-a), .18); }
.sw-srf-emo { width: 1.35em; height: 1.35em; vertical-align: -.3em; object-fit: contain; }
.sw-srf-emojis .sw-srf-emo { width: 24px; height: 24px; vertical-align: middle; }
.sw-srf-fuss { display: flex; justify-content: space-between; gap: 8px; padding: 4px 10px 5px; font-size: 11px; color: #8f846f; }
/* Verschieben mit Einrasten an der linken, rechten und unteren Bildschirmkante (SW-757). Die Lage setzt das Skript (left/top);
   zugeklappt an der linken/rechten Kante eine runde Chat-Blase statt der Leiste (User 12.12.) */
.sw-srf.ist-ziehen { transition: none; user-select: none; }
.sw-srf.ist-ziehen .sw-srf-offen, .sw-srf.ist-ziehen .sw-srf-leiste { box-shadow: 0 18px 44px rgba(0, 0, 0, .7); opacity: .92; }
.sw-srf.ist-rastet { transition: transform .22s cubic-bezier(.2, .9, .3, 1.15); }
.sw-srf-titel, .sw-srf-leiste { touch-action: none; }
/* SW-831: Als Blase ist fast nur das Bild zu greifen – natives Bild-Ziehen des Browsers bricht sonst das Verschieben ab (pointercancel) */
.sw-srf-titel img, .sw-srf-leiste img { -webkit-user-drag: none; user-select: none; pointer-events: none; }
.sw-srf-titel { cursor: grab; }
.sw-srf.ist-ziehen .sw-srf-titel, .sw-srf.ist-ziehen .sw-srf-leiste { cursor: grabbing; }
.sw-srf-kante { position: fixed; z-index: 9959; pointer-events: none; background: rgba(var(--sw-akzent-rgb, 226, 176, 74), .9);
  box-shadow: 0 0 18px 4px rgba(var(--sw-akzent-rgb, 226, 176, 74), .45); border-radius: 3px; transition: all .08s; }
.sw-srf.ist-blase .sw-srf-leiste { width: 62px; height: 62px; padding: 0; justify-content: center; border-radius: 50%; position: relative;
  border: 2px solid rgba(var(--sw-srf-a), .75); background: radial-gradient(circle at 50% 35%, rgba(60, 44, 24, .96), rgba(12, 10, 8, .96));
  box-shadow: 0 0 0 3px rgba(0, 0, 0, .55), 0 8px 22px rgba(0, 0, 0, .6), inset 0 0 12px rgba(0, 0, 0, .7); }
.sw-srf.ist-blase .sw-srf-leiste img { width: 40px; height: 40px; border-radius: 50%; }
.sw-srf.ist-blase .sw-srf-leiste-text, .sw-srf.ist-blase .sw-srf-pfeil { display: none; }
.sw-srf.ist-blase .sw-srf-zahl { position: absolute; top: -4px; right: -4px; border-radius: 10px; box-shadow: 0 0 0 2px rgba(12, 10, 8, .95); }
.sw-srf.ist-blase .sw-srf-leiste::after { content: ""; position: absolute; bottom: 6px; right: 7px; width: 11px; height: 11px; border-radius: 50%;
  background: #6fcf7a; box-shadow: 0 0 0 2px rgba(12, 10, 8, .95); }
.sw-srf.ist-blase:not(.ist-verbunden) .sw-srf-leiste::after { background: #8a8072; }
@media (max-width: 767px) {
  .sw-srf, .sw-srf[style] { left: 8px !important; top: auto !important; bottom: 8px; transform: none !important; }
  .sw-srf-titel { cursor: default; }
  .sw-srf-offen { width: calc(100vw - 16px); }
  .sw-srf-griff { display: none; }
  .sw-srf-box { height: 58vh; }
  .sw-srf-leiste { width: auto; max-width: calc(100vw - 16px); }
  .sw-srf-fuss > span:last-child { display: none; }
  /* Hinweis „Silberwacht als App“ (features/app.js) liegt unten über der ganzen Breite: solange er da ist, darüber */
  body:has(.sw-app-install) .sw-srf { bottom: calc(var(--sw-srf-app, 140px) + 8px); }
  body:has(.sw-app-install) .sw-srf-box { height: calc(58vh - 140px); }
  /* SW-781: offen auf dem Handy = Vollbild über der sichtbaren Fläche (folgt der Tastatur über visualViewport, das Skript setzt
     --sw-srf-vh/--sw-srf-vt); Seite dahinter gesperrt; Eingabe 16px, sonst zoomt iOS beim Antippen die ganze Seite heran */
  .sw-srf:not(.ist-zu), .sw-srf:not(.ist-zu)[style] { left: 0 !important; right: 0; top: var(--sw-srf-vt, 0px) !important; bottom: auto !important;
    height: var(--sw-srf-vh, 100dvh); }
  .sw-srf:not(.ist-zu) .sw-srf-offen { width: 100%; height: 100%; display: flex; flex-direction: column; background: rgb(14, 11, 8); }
  .sw-srf:not(.ist-zu) .sw-srf-titel { flex: none; height: 46px; padding: 0 6px 0 10px; border-radius: 0; background: rgb(12, 9, 6);
    border-bottom: 1px solid rgba(var(--sw-srf-a), .3); padding-top: env(safe-area-inset-top); }
  .sw-srf:not(.ist-zu) .sw-srf-box, body:has(.sw-app-install) .sw-srf:not(.ist-zu) .sw-srf-box { flex: 1; min-height: 0; height: auto;
    border: 0; border-radius: 0; box-shadow: none; --sw-srf-deck: 1; padding-bottom: env(safe-area-inset-bottom); }
  .sw-srf-knoepfe { opacity: 1; gap: 6px; }
  .sw-srf-knoepfe button { width: 38px; height: 38px; font-size: 19px; }
  .sw-srf-deck { display: none; }
  .sw-srf-reiter button { padding: 11px 12px 9px; }
  .sw-srf-eingabe { height: 46px; margin: 0 6px; }
  .sw-srf-eingabe > button { width: 38px; height: 38px; font-size: 22px; }
  .sw-srf-text { font-size: 16px; }
  .sw-srf-ziel { max-width: 30%; font-size: 14px; }
  .sw-srf-zeilen img.sw-srf-bild { max-width: min(220px, 70vw); }
  .sw-srf-emojis { grid-template-columns: repeat(8, 36px); }
  .sw-srf-emojis button { width: 36px; height: 36px; font-size: 22px; }
  html.sw-srf-gesperrt, html.sw-srf-gesperrt body { overflow: hidden !important; overscroll-behavior: none; }
  html.sw-srf-gesperrt .sw-app-install { display: none !important; }   /* App-Hinweis läge sonst über der Eingabe */
}
@media print { .sw-srf { display: none; } }
</style>
<script>
(function () {
  'use strict';
  var W = document.getElementById('sw-srf'); if (!W || !window.fetch || !window.WebSocket) return;
  var D = W.dataset, A = '/schankraum/api', WSURL = (location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/schankraum/ws';
  var $ = function (s) { return W.querySelector(s); };
  var leiste = $('.sw-srf-leiste'), offen = $('.sw-srf-offen'), reiterEl = $('.sw-srf-reiter'), menue = $('.sw-srf-menue'),
    verlauf = $('.sw-srf-verlauf'), zeilenEl = $('.sw-srf-zeilen'), form = $('.sw-srf-eingabe'), text = $('.sw-srf-text'),
    ziel = $('.sw-srf-ziel'), datei = form.querySelector('input[type=file]'), emojis = $('.sw-srf-emojis');
  // im Browser gemerkt, je Website-Konto getrennt (mehrere Spieler am selben Rechner)
  var M = { get: function (k) { try { return JSON.parse(localStorage.getItem('sw-srf-' + D.wp + '-' + k)); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem('sw-srf-' + D.wp + '-' + k, JSON.stringify(v)); } catch (e) {} } };
  var GILDEN = []; try { GILDEN = JSON.parse(D.gilden || '[]'); } catch (e) {}

  var sitz = null, ws = null, ping = 0, warte = 1000, ich = '', halle = null, ohneHalleVersucht = false, system = W.dataset.system || '';   // Systemnutzer „Silberwacht“
  var kanaele = {}, nutzer = {}, farben = { chat: {}, namen: {} }, farbeFrag = {}, dmPartner = {};
  if (D.cain) nutzer[D.cain] = { name: 'Deckard Cain' };   // SW-767: Bot-Konto, hat keinen Charakter
  var reiter = [], aktiv = M.get('aktiv') || '', zeilen = {}, gesehen = {}, ungelesen = {}, geladen = {};
  var flZiel = null, letzterFl = null, online = 0, ohneReady = 0, ohneHeldGesagt = {}, eigeneEmojis = {}, emojiIds = {};

  // ---------------------------------------------------------------- Sitzung + API
  function anmelden(neu) {
    // die gemerkte Sitzung gilt nur für dasselbe Website-Konto (anderer Spieler am selben Rechner → neu anmelden)
    if (!neu) { var s = M.get('sitzung'); if (s && s.token && String(s.wp) === D.wp) return Promise.resolve(s); }
    return fetch(A + '/auth/session/silberwacht', { method: 'POST', credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('anmeldung ' + r.status); return r.json();
    }).then(function (d) {
      if (d.result !== 'Success') throw new Error('anmeldung'); var s = { token: d.token, user: d.user_id, wp: D.wp }; M.set('sitzung', s); return s;
    });
  }
  function api(m, pfad, koerper, kopf, nochmal) {
    var h = Object.assign({ 'X-Session-Token': sitz.token }, kopf || {});
    if (koerper && !(koerper instanceof FormData)) h['Content-Type'] = 'application/json';
    return fetch((pfad.indexOf('/schankraum/') === 0 ? '' : A) + pfad, { method: m, headers: h,
      body: koerper ? (koerper instanceof FormData ? koerper : JSON.stringify(koerper)) : undefined }).then(function (r) {
      if (r.status === 401 && !nochmal) return anmelden(true).then(function (s) { sitz = s; return api(m, pfad, koerper, kopf, true); });
      if (!r.ok) throw new Error(m + ' ' + pfad + ' ' + r.status);
      return r.status === 204 ? null : r.json().catch(function () { return null; });
    });
  }

  // ---------------------------------------------------------------- Echtzeit
  function verbinden() {
    try { ws = new WebSocket(WSURL + '?version=1&format=json&token=' + encodeURIComponent(sitz.token)); } catch (e) { return spaeter(); }
    ws.onmessage = function (e) { var d; try { d = JSON.parse(e.data); } catch (x) { return; } ereignis(d); };
    ws.onclose = function () {
      W.classList.remove('ist-verbunden'); status('Getrennt – verbinde neu …'); clearInterval(ping);
      // SW-812: dreimal hintereinander ohne „Ready“ getrennt → die gemerkte Sitzung taugt nicht, neu anmelden
      if (++ohneReady >= 3) { ohneReady = 0; M.set('sitzung', null); anmelden(true).then(function (s) { sitz = s; spaeter(); }).catch(fehlerStatus); return; }
      spaeter();
    };
    clearInterval(ping);
    ping = setInterval(function () { if (ws && ws.readyState === 1) ws.send(JSON.stringify({ type: 'Ping', data: Date.now() })); }, 20000);
  }
  function spaeter() { setTimeout(verbinden, warte); warte = Math.min(warte * 2, 30000); }
  function ereignis(d) {
    if (d.type === 'Error') {
      // SW-812: Bonfire schickt {type:'Error', data:{type:'InvalidSession'}} – ungültige gemerkte Sitzung → neu anmelden
      if (d.error === 'InvalidSession' || (d.data && d.data.type === 'InvalidSession')) {
        ws.onclose = null; ws.close(); M.set('sitzung', null); anmelden(true).then(function (s) { sitz = s; verbinden(); }).catch(fehlerStatus);
      }
      return;
    }
    if (d.type === 'Ready') return aufbauen(d);
    if (d.type === 'Message') return neu(d, true);
    if (d.type === 'ChannelStartTyping') { if (d.user !== ich) { (tippen[d.id] = tippen[d.id] || {})[d.user] = Date.now() + 6000; tippZeichnen(); } return; }
    if (d.type === 'ChannelStopTyping') { if (tippen[d.id]) delete tippen[d.id][d.user]; tippZeichnen(); return; }
    if (d.type === 'MessageDelete') { entfernen(d.channel, d.id); return; }
    if (d.type === 'MessageUpdate' && d.data && d.data.content !== undefined) { aendern(d.channel, d.id, d.data.content); return; }
    if (d.type === 'ChannelCreate' && d.channel_type === 'DirectMessage') { kanaele[d._id] = d; dmPartner[d._id] = partner(d); return; }
    if (d.type === 'UserUpdate' && nutzer[d.id] && d.data) { if (d.data.display_name) nutzer[d.id].name = d.data.display_name; return; }
  }

  // ---------------------------------------------------------------- Aufbau aus Ready
  function name(u) { return u ? (u.display_name || u.username || '?') : '?'; }
  function partner(ch) { return (ch.recipients || []).filter(function (x) { return x !== ich; })[0] || ''; }
  function istText(ch) { return ch && ch.channel_type === 'TextChannel' && !ch.voice; }
  function aufbauen(d) {
    warte = 1000; ohneReady = 0; ich = sitz.user;
    (d.users || []).forEach(function (u) { nutzer[u._id] = { name: name(u), online: !!u.online, bot: !!u.bot }; });
    halle = (d.servers || [])[0] || null;
    // Der Chat-Server nimmt einen Spieler nur bei der Anmeldung in die Haupthalle auf. Eine gemerkte Sitzung, die älter ist als die Halle
    // (frische Installation, Halle später angelegt), zeigt deshalb nur „Flüstern“: einmal neu anmelden und neu verbinden.
    if (!halle && !ohneHalleVersucht) {
      ohneHalleVersucht = true;
      try { if (ws) { ws.onclose = null; ws.close(); } } catch (e) {}
      return anmelden(true).then(function (s) { sitz = s; verbinden(); }).catch(function () {});
    }
    if (halle) api('GET', '/servers/' + halle._id + '/emojis').then(function (l) {   // SW-821: Klassensymbole der Halle
      (l || []).forEach(function (e) { eigeneEmojis[e._id] = e.name; emojiIds[e.name] = e._id; });
      emojiLeiste(); zeichne(false);
    }).catch(function () {});
    (d.channels || []).forEach(function (c) { kanaele[c._id] = c; if (c.channel_type === 'DirectMessage') dmPartner[c._id] = partner(c); });
    var kat = {}; ((halle && halle.categories) || []).forEach(function (k) { kat[k.title] = k.channels.filter(function (id) { return istText(kanaele[id]); }); });
    var finde = function (k, n) { return (kat[k] || []).filter(function (id) { return !n || kanaele[id].name === n; })[0]; };
    var fest = [];
    var allg = finde('Schankraum', 'Allgemein'), handel = finde('Schankraum', 'Handel');
    if (allg) fest.push({ id: allg, titel: 'Allgemein', vor: '1. Allgemein' });
    if (handel) fest.push({ id: handel, titel: 'Handel', vor: '2. Handel' });
    if (D.fraktion && finde(D.fraktion)) fest.push({ id: finde(D.fraktion), titel: D.fraktion, vor: D.fraktion });
    var gk = kat.Gilden || [], gilde = gk.filter(function (id) { return GILDEN.indexOf(kanaele[id].name) >= 0; })[0] || (gk.length === 1 ? gk[0] : '');
    if (gilde) fest.push({ id: gilde, titel: 'Gilde', vor: 'Gilde', art: 'gilde' });
    var angeheftet = (M.get('reiter') || []).filter(function (id) { return istText(kanaele[id]) && !fest.some(function (r) { return r.id === id; }); });
    reiter = fest.concat(angeheftet.map(function (id) { return extra(id); }));
    reiter.push({ id: 'fl', titel: 'Flüstern', art: 'fl' });
    gebieteHerstellen();
    if (!reiter.some(function (r) { return r.id === aktiv; })) aktiv = reiter[0].id;
    W.classList.add('ist-verbunden'); status('Als ' + (D.ich || name(nutzer[ich])) + ' verbunden');
    // SW-814: aus dem vollen Schankraum „Klick: flüstern“ auf einen Bot oder Charakter → #sw-fluestern=<guid>:<Name>
    var fh = location.hash.match(/^#sw-fluestern=(\d+):(.+)$/);
    if (fh) {
      history.replaceState(null, '', location.pathname + location.search);
      setTimeout(function () { window.SwSchankraum.fluestern({ guid: +fh[1], name: decodeURIComponent(fh[2]) }); }, 0);
    }
    zeichneReiter(); waehle(aktiv, true);
    // Verlauf aller Reiter + Ungelesen-Stand
    api('GET', '/sync/unreads').then(function (u) {
      (u || []).forEach(function (x) { if (x._id && x.last_id) gesehen[x._id.channel] = x.last_id; });
    }).catch(function () {}).then(function () {
      reiter.forEach(function (r) { laden(r); });
    });
    zaehleOnline(); setInterval(zaehleOnline, 120000);
  }
  function extra(id) {
    var c = kanaele[id], k = ((halle && halle.categories) || []).filter(function (x) { return x.channels.indexOf(id) >= 0; })[0];
    return { id: id, titel: c.name, vor: c.name, art: k && k.title === 'Spielleitung' ? 'leitung' : (k && k.title === 'Gilden' ? 'gilde' : '') };
  }
  function zaehleOnline() {
    if (!halle) return;
    api('GET', '/servers/' + halle._id + '/members?exclude_offline=true').then(function (d) {
      (d.users || []).forEach(function (u) { nutzer[u._id] = { name: name(u), online: true, bot: !!u.bot }; });
      online = (d.users || []).length; zeichneLeiste();
    }).catch(function () {});
  }

  // ---------------------------------------------------------------- Nachrichten
  function zeit(id) {   // ULID: die ersten 10 Zeichen sind Millisekunden (Crockford Base32)
    var Z = '0123456789ABCDEFGHJKMNPQRSTVWXYZ', t = 0;
    for (var i = 0; i < 10; i++) t = t * 32 + Z.indexOf(id.charAt(i));
    var d = new Date(t); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
  }
  function reiterVon(m) {
    var c = kanaele[m.channel]; if (!c) return null;
    if (c.channel_type === 'DirectMessage') return 'fl';
    return reiter.some(function (r) { return r.id === m.channel; }) ? m.channel : null;
  }
  function laden(r) {
    if (geladen[r.id]) return; geladen[r.id] = 1;
    var ids = r.id === 'fl' ? Object.keys(dmPartner).sort(function (a, b) {
      return String(kanaele[b].last_message_id || '').localeCompare(String(kanaele[a].last_message_id || ''));
    }).slice(0, 6) : [r.id];
    Promise.all(ids.map(function (id) {
      return api('GET', '/channels/' + id + '/messages?limit=' + (r.id === 'fl' ? 15 : 40) + '&include_users=true').then(function (d) {
        var liste = Array.isArray(d) ? d : (d.messages || []);
        (d.users || []).forEach(function (u) { if (!nutzer[u._id]) nutzer[u._id] = { name: name(u), bot: !!u.bot }; });
        return liste;
      }).catch(function () { return []; });
    })).then(function (teile) {
      var alle = [].concat.apply([], teile).sort(function (a, b) { return a._id < b._id ? -1 : 1; });
      alle.forEach(function (m) { neu(m, false); });
      if (r.id === aktiv && sichtbar()) alleGelesen(r.id);
      zeichne(); zeichneReiter(); zeichneLeiste(); farbenHolen();
    });
  }
  function neu(m, live) {
    var t = reiterVon(m); if (!t) return;
    var liste = zeilen[t] || (zeilen[t] = []);
    if (liste.some(function (x) { return x._id === m._id; })) return;
    if (m.author && !nutzer[m.author] && m.user) nutzer[m.author] = { name: name(m.user), bot: !!m.user.bot };
    liste.push(m); if (liste.length > 200) liste.shift();
    var fremd = m.author !== ich;
    if (tippen[m.channel] && tippen[m.channel][m.author]) { delete tippen[m.channel][m.author]; if (live) tippZeichnen(); }
    if (live && !fremd && dmPartner[m.channel]) setTimeout(gesehenHolen, 1500);
    if (t === 'fl' && fremd && !m.system) letzterFl = { id: m.author, name: anzeigeName(m) };
    var neuer = fremd && (!gesehen[m.channel] || m._id > gesehen[m.channel]);
    if (neuer && !(t === aktiv && sichtbar())) ungelesen[t] = (ungelesen[t] || 0) + 1;
    if (neuer && t === aktiv && sichtbar()) gelesen(m.channel, m._id);
    if (live) { if (t === aktiv) zeichne(true); zeichneReiter(); zeichneLeiste(); farbenHolen(); }
  }
  function entfernen(ch, id) { Object.keys(zeilen).forEach(function (t) { zeilen[t] = zeilen[t].filter(function (m) { return m._id !== id; }); }); zeichne(); }
  function aendern(ch, id, inhalt) { Object.keys(zeilen).forEach(function (t) { zeilen[t].forEach(function (m) { if (m._id === id) m.content = inhalt; }); }); zeichne(); }
  function sichtbar() { return !offen.hidden && !document.hidden; }
  var ackZeit = {};
  function gelesen(ch, id) {
    gesehen[ch] = id; clearTimeout(ackZeit[ch]);
    ackZeit[ch] = setTimeout(function () { api('PUT', '/channels/' + ch + '/ack/' + id).catch(function () {}); }, 1500);
  }
  function alleGelesen(t) {
    ungelesen[t] = 0;
    var letzte = {}; (zeilen[t] || []).forEach(function (m) { if (m.channel) letzte[m.channel] = m._id; });
    Object.keys(letzte).forEach(function (ch) { if (!gesehen[ch] || letzte[ch] > gesehen[ch]) gelesen(ch, letzte[ch]); });
  }

  // ---------------------------------------------------------------- Darstellung
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function anzeigeName(m) {
    if (m.masquerade && m.masquerade.name) return m.masquerade.name;
    return (nutzer[m.author] && nutzer[m.author].name) || (m.author === system ? 'Silberwacht' : 'Unbekannt');
  }
  // SW-820: Charaktername hinter einer Zeile – Maske der Brücke oder Chat-Bot-Konto eines Hüters (heißt wie sein Charakter);
  // Cain ist kein Charakter
  function spielName(m) {
    if (m.masquerade && m.masquerade.name) return m.masquerade.name;
    var u = nutzer[m.author];
    return u && u.bot && m.author !== D.cain ? u.name : '';
  }
  function farbe(m) {
    var n = spielName(m);
    return (n && farben.namen[n]) || farben.chat[m.author] || (name(nutzer[m.author] && { display_name: nutzer[m.author].name }) === 'Silberwacht' ? '#e2b04a' : '#c9d4e2');
  }
  // SW-762: [Gegenstand] → Börse (Handel) bzw. Wissensdatenbank, farbig nach Qualität; Namen nachgeladen und gemerkt
  var dinge = {}, dingFrag = {}, dingTimer = 0, QFARBE = ['#9d9d9d', '#ffffff', '#1eff00', '#0070dd', '#a335ee', '#ff8000', '#e6cc80', '#e6cc80'];
  function dingeHolen() {
    clearTimeout(dingTimer);
    dingTimer = setTimeout(function () {
      var neu = Object.keys(dingFrag).filter(function (n) { return dingFrag[n] === 1; }).slice(0, 60);
      if (!neu.length || !D.verweise) return;
      neu.forEach(function (n) { dingFrag[n] = 2; });
      fetch(D.verweise + (D.verweise.indexOf('?') < 0 ? '?' : '&') + 'g=' + encodeURIComponent(neu.join('|')), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
          if (!d || !d.g) return; var etwas = false;
          neu.forEach(function (n) { dinge[n] = d.g[n] || null; etwas = true; });
          if (etwas) zeichne(false);
          if (Object.keys(dingFrag).some(function (n) { return dingFrag[n] === 1; })) dingeHolen();
        }).catch(function () {});
    }, 250);
  }
  function roh(h) { return h.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&'); }
  function dingLinks(h, handel) {
    return h.replace(/\[([^\[\]<>]{2,64})\]/g, function (alles, e) {
      var n = roh(e).trim(), v = dinge[n];
      if (v === undefined) { if (!dingFrag[n]) { dingFrag[n] = 1; dingeHolen(); } return alles; }
      if (!v) {   // kein Gegenstand: Website-Suche (Charaktere, Orte, Quests …), wie im vollen Schankraum
        return '<a class="sw-srf-ding ist-suche" href="/wp-json/sw/v1/schankraum-verweis?q=' + encodeURIComponent(n) + '&b=items" title="Auf der Website suchen">' + alles + '</a>';
      }
      var ziel = handel ? v.boerse : (v.wdb || v.boerse);
      return '<a class="sw-srf-ding" href="' + esc(ziel) + '" style="color:' + (QFARBE[v.q] || '#fff') + '" title="'
        + (handel || !v.wdb ? 'In der Börse ansehen' : 'In der Wissensdatenbank ansehen') + '">' + alles + '</a>';
    });
  }
  // SW-828: Kurzzeichen nur in der Anzeige als Emoji (der Text bleibt, das Spiel zeigt weiter „o/“); nur freistehend,
  // also nicht in Adressen oder Wörtern. Schlüssel sind schon maskiert (esc): „<3“ = „&lt;3“, „:'(“ = „:&#39;(“.
  var KURZ = { 'o/': '👋', '/o': '👋', '\\o': '👋', '\\o/': '🙌', ':)': '🙂', ':-)': '🙂', ':D': '😄', ':-D': '😄', 'xD': '😆', 'XD': '😆',
    ';)': '😉', ';-)': '😉', ':(': '🙁', ':-(': '🙁', ':&#39;(': '😢', ':P': '😛', ':p': '😛', ':-P': '😛', ':O': '😮', ':o': '😮',
    ':/': '😕', '^^': '😊', '&lt;3': '❤️', '&lt;/3': '💔', 'B)': '😎', '-.-': '😑', ':*': '😘' };
  var KURZ_RE = new RegExp('(^|[\\s>])(' + Object.keys(KURZ).sort(function (a, b) { return b.length - a.length; })
    .map(function (k) { return k.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&'); }).join('|') + ')(?=$|[\\s<.,!?])', 'g');
  function kurzzeichen(h) {
    return h.replace(KURZ_RE, function (_, vor, k) { return vor + '<span class="sw-srf-kurz" title="' + k + '">' + KURZ[k] + '</span>'; });
  }
  function inhalt(s, handel) {
    var h = esc(s || '');
    // SW-828: „:mrgl:“ als Text (z. B. aus dem Spiel) → Emoji der Halle
    h = h.replace(/:([a-z0-9_]{2,32}):/g, function (t, n) { return emojiIds[n] ? '\u0001' + emojiIds[n] + '\u0001' : t; });
    h = h.replace(/&lt;@([0-9A-Z]{26})&gt;/g, function (_, id) { return '@' + esc((nutzer[id] && nutzer[id].name) || 'jemand'); });
    h = h.replace(/&lt;#([0-9A-Z]{26})&gt;/g, function (_, id) { return '#' + esc((kanaele[id] && kanaele[id].name) || 'Kanal'); });
    h = h.replace(/:([0-9A-Z]{26}):/g, function (_, id) { return eigeneEmojis[id] ? '\u0001' + id + '\u0001' : ''; });   // SW-821
    h = h.replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
    h = h.replace(/(^|[\s(>])\*([^*\n]+)\*(?=[\s).,!?<]|$)/g, '$1<i>$2</i>');
    // [Text](https://…) wie im vollen Client (SW-710: Nachrichten von „Silberwacht“); Website-Links im selben Tab
    var md = [];
    h = h.replace(/\[([^\]\n]{1,80})\]\((https?:\/\/[^\s)<]+)\)/g, function (_, t, u) {
      var hier = u.indexOf(location.origin + '/') === 0;
      md.push('<a href="' + u + '"' + (hier ? '' : ' target="_blank" rel="noopener nofollow"') + '>' + t + '</a>');
      return '\u0000' + (md.length - 1) + '\u0000';
    });
    h = h.replace(/(https?:\/\/[^\s<\u0000]+[^\s<.,;:!?)\u0000])/g, '<a href="$1" target="_blank" rel="noopener nofollow">$1</a>');
    h = dingLinks(h, handel);
    h = kurzzeichen(h);   // SW-828
    h = h.replace(/\u0000(\d+)\u0000/g, function (_, i) { return md[+i]; });
    h = h.replace(/\u0001([0-9A-Z]{26})\u0001/g, function (_, id) {
      var n = esc(':' + eigeneEmojis[id] + ':');
      return '<img class="sw-srf-emo" src="/schankraum/autumn/emojis/' + id + '" alt="' + n + '" title="' + n + '">';
    });
    return h.replace(/\n/g, '<br>');
  }
  function zeile(m) {
    if (m.sw) return spielZeile(m);
    var c = kanaele[m.channel] || {}, r = reiter.filter(function (x) { return x.id === m.channel; })[0], n = anzeigeName(m);
    var nameHtml = '<span class="sw-srf-name" data-id="' + esc(m.author || '') + '"' + (spielName(m) ? ' data-char="1"' : '')
      + ' title="Klick: flüstern · Rechtsklick: mehr" style="color:' + esc(farbe(m)) + '">[' + esc(n) + ']</span>';
    var html = '<span class="sw-srf-z">[' + zeit(m._id) + ']</span> ', kl = '';
    if (c.channel_type === 'DirectMessage') {
      kl = 'ist-fluestern';
      html += m.author === ich ? 'An [' + esc(name({ display_name: (nutzer[dmPartner[m.channel]] || {}).name })) + ']: ' : nameHtml + ' flüstert: ';
    } else {
      if (r && r.art === 'gilde') kl = 'ist-gilde'; else if (r && r.art === 'leitung') kl = 'ist-leitung';
      html += '[' + esc(r ? r.vor : c.name) + '] ' + nameHtml + ': ';
    }
    if (m.system) {
      var s = m.system, wer = (nutzer[s.id || s.user] || {}).name || 'Jemand';
      var t = { user_joined: wer + ' betritt den Schankraum.', member_joined: wer + ' betritt den Schankraum.', user_left: wer + ' hat den Schankraum verlassen.',
        member_left: wer + ' hat den Schankraum verlassen.' }[s.type];
      return t ? '<p class="ist-system"><span class="sw-srf-z">[' + zeit(m._id) + ']</span> ' + esc(t) + '</p>' : '';
    }
    html += inhalt(m.content, !!(r && r.titel === 'Handel') || c.name === 'Handel');
    if (D.handel === '1' && m.masquerade && m.masquerade.name && ((r && r.titel === 'Handel') || c.name === 'Handel') && /^[0-9A-Z]{26}$/.test(m._id || ''))
      html += '<span class="sw-srf-hd" data-msg="' + esc(m._id) + '">' + hdHtml(m._id) + '</span>';
    (m.attachments || []).forEach(function (a) {
      var url = '/schankraum/autumn/' + encodeURIComponent(a.tag || 'attachments') + '/' + encodeURIComponent(a._id);
      html += a.metadata && a.metadata.type === 'Image'
        ? '<a href="' + url + '" target="_blank" rel="noopener"><img class="sw-srf-bild" src="' + url + '" alt="' + esc(a.filename || 'Bild') + '" loading="lazy"></a>'
        : ' <a href="' + url + '" target="_blank" rel="noopener">[' + esc(a.filename || 'Datei') + ']</a>';
    });
    return '<p class="' + kl + '">' + html + '</p>';
  }
  function zeichne(nachUnten) {
    if (typeof karteZeichnen === 'function') karteZeichnen();
    var unten = verlauf.scrollHeight - verlauf.scrollTop - verlauf.clientHeight < 60;
    var liste = zeilen[aktiv] || [];
    zeilenEl.innerHTML = (aktiv !== 'fl' ? '<p class="ist-system">Willkommen im Schankraum von Silberwacht.</p>'
      : (liste.length ? '' : '<p class="ist-system">Noch keine Flüsternachrichten. Schreib /w Name Text oder klick auf einen Namen.</p>'))
      + liste.map(function (m) { var h = haken(m), z = zeile(m); return h ? z.replace(/<\/p>$/, h + '</p>') : z; }).join('') + (hinweise[aktiv] || '');
    hdLaden();
    if (unten || nachUnten === true || nachUnten === undefined) {
      verlauf.scrollTop = verlauf.scrollHeight;
      // Bilder laden nach: unten bleiben
      zeilenEl.querySelectorAll('img').forEach(function (b) { if (!b.complete) b.addEventListener('load', function () { verlauf.scrollTop = verlauf.scrollHeight; }, { once: true }); });
    }
  }
  var hinweise = {};
  function hinweis(t, kl) { hinweise[aktiv] = (hinweise[aktiv] || '') + '<p class="' + (kl || 'ist-system') + '">' + esc(t) + '</p>'; zeichne(true); }
  function zeichneReiter() {
    reiterEl.innerHTML = reiter.map(function (r) {
      var n = ungelesen[r.id] || 0;
      return '<button type="button" role="tab" data-r="' + esc(r.id) + '" aria-selected="' + (r.id === aktiv) + '">' + esc(r.titel)
        + (n ? (r.id === 'fl' ? '<i class="sw-srf-gruen" title="' + n + ' neu"></i>' : '<i class="sw-srf-n">' + (n > 9 ? '9+' : n) + '</i>') : '')
        + (r.art === 'gebiet' ? '<i class="sw-srf-weg" title="Gebietschat schließen" aria-label="schließen">×</i>' : '') + '</button>';
    }).join('') + '<button type="button" class="sw-srf-plus" title="Kanal als Reiter anheften" aria-label="Kanal anheften">+</button>';
    // viele Reiter: der aktive bleibt sichtbar (die Leiste scrollt waagrecht, ohne Balken)
    tippZeichnen();
    var akt = reiterEl.querySelector('[aria-selected="true"]');
    if (akt && !offen.hidden) { var rb = reiterEl.getBoundingClientRect(), ab = akt.getBoundingClientRect();
      if (ab.left < rb.left + 6) reiterEl.scrollLeft -= rb.left + 6 - ab.left;
      else if (ab.right > rb.right - 44) reiterEl.scrollLeft += ab.right - (rb.right - 44); }
  }
  function zeichneLeiste() {
    var n = 0; Object.keys(ungelesen).forEach(function (k) { n += ungelesen[k] || 0; });
    var z = $('.sw-srf-zahl'); z.hidden = !n; z.textContent = n > 99 ? '99+' : n;
    $('.sw-srf-online').textContent = W.classList.contains('ist-verbunden')
      ? online + ' online' + (+D.bots > 0 ? ' · ' + zahl(+D.bots) + ' Bots' : '') + (n ? ' · ' + n + (n === 1 ? ' neue Nachricht' : ' neue Nachrichten') : '') : 'Verbinde …';
  }
  function status(t) { $('.sw-srf-status').textContent = t; zeichneLeiste(); }
  function fehlerStatus() { W.classList.remove('ist-verbunden'); status('Nicht verbunden – über ↗ den vollen Schankraum öffnen'); }
  function zielText() {
    if (aktiv === 'fl') return flZiel ? 'An ' + flZiel.name + ':' : 'Flüstern:';
    if (istGebiet(aktiv)) return 'Allgemein – ' + (reiter.filter(function (x) { return x.id === aktiv; })[0] || {}).titel + ':';
    var r = reiter.filter(function (x) { return x.id === aktiv; })[0]; return (r ? r.titel : '') + ':';
  }
  function waehle(id, still) {
    aktiv = id; M.set('aktiv', id); hinweise[id] = hinweise[id] || '';
    var r = reiter.filter(function (x) { return x.id === id; })[0]; if (r) laden(r);
    if (sichtbar()) alleGelesen(id);
    ziel.textContent = zielText(); zeichneReiter(); zeichne(true); zeichneLeiste();
    if (id === 'fl') gesehenHolen();
    if (!still) text.focus();
  }

  // Klassenfarben gesammelt nachladen
  var farbTimer = 0;
  function farbenHolen() {
    clearTimeout(farbTimer);
    farbTimer = setTimeout(function () {
      var chat = [], namen = [];
      Object.keys(zeilen).forEach(function (t) { zeilen[t].forEach(function (m) {
        var sn = spielName(m);
        if (sn) { if (!farbeFrag['n' + sn]) { farbeFrag['n' + sn] = 1; namen.push(sn); } }
        else if (m.author && !farbeFrag['c' + m.author]) { farbeFrag['c' + m.author] = 1; chat.push(m.author); }
      }); });
      if (!chat.length && !namen.length) return;
      fetch(D.farben + '?chat=' + chat.slice(0, 100).join(',') + '&namen=' + encodeURIComponent(namen.slice(0, 100).join(',')), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; }).then(function (f) {
          if (!f) return; Object.assign(farben.chat, f.chat || {}); Object.assign(farben.namen, f.namen || {}); zeichne(false);
        }).catch(function () {});
    }, 300);
  }

  // ---------------------------------------------------------------- Senden, Flüstern
  function finden(n) {
    n = n.toLowerCase(); var treffer = null;
    if (D.cain && (n === 'cain' || n === 'deckard')) return D.cain;   // SW-767
    Object.keys(nutzer).forEach(function (id) { if (!treffer && id !== ich && String(nutzer[id].name).toLowerCase() === n) treffer = id; });
    if (!treffer) Object.keys(zeilen).forEach(function (t) { zeilen[t].forEach(function (m) {
      // Spiel-Chat kommt mit Maske über den Systemnutzer – der ist nicht der Gesuchte (SW-766: /w ging an „Silberwacht“)
      if (!treffer && m.author !== ich && m.author !== system && m.masquerade && String(m.masquerade.name).toLowerCase() === n) treffer = m.author;
    }); });
    return treffer;
  }
  function dmKanal(uid) {
    var vorhanden = Object.keys(dmPartner).filter(function (c) { return dmPartner[c] === uid; })[0];
    if (vorhanden) return Promise.resolve(vorhanden);
    return api('GET', '/users/' + uid + '/dm')   // Stoat: GET öffnet/erzeugt (POST gab 404, SW-763)
      .then(function (c) { kanaele[c._id] = c; dmPartner[c._id] = uid; return c._id; });
  }
  function schicken(kanal, inhalt, anhang) {
    // SW-821: „:krieger:“ → Emoji der Halle (wie im vollen Client), unbekannte Namen bleiben Text
    inhalt = inhalt.replace(/:([a-z0-9_]{2,32}):/g, function (t, n) { return emojiIds[n] ? ':' + emojiIds[n] + ':' : t; });
    var k = { content: inhalt }; if (anhang) k.attachments = [anhang];
    return api('POST', '/channels/' + kanal + '/messages', k, { 'Idempotency-Key': Date.now().toString(36) + Math.random().toString(36).slice(2) })
      .then(function (m) { if (m && m._id) neu(m, true); cainAnstoss(inhalt, false); });
  }
  // SW-767: Cain antwortet über den Takt der Website – nach einer Nachricht an ihn kurz anstoßen, dann kommt die Antwort in Sekunden
  function cainAnstoss(inhalt, anCain) {
    if (!D.cain || !D.cainAnstoss || !anCain && !/cain/i.test(inhalt || '')) return;
    fetch(D.cainAnstoss, { method: 'POST', credentials: 'same-origin' }).catch(function () {});
  }
  function fluestern(uid, n, inhalt) {
    if (!uid) { hinweis('Spieler „' + n + '“ nicht gefunden. Er muss schon einmal im Schankraum gewesen sein.', 'ist-fehler'); return Promise.resolve(); }
    flZiel = { id: uid, name: (nutzer[uid] && nutzer[uid].name) || n };
    if (aktiv === 'fl') { ziel.textContent = zielText(); karteZeichnen(); }
    return inhalt ? dmKanal(uid).then(function (c) { return schicken(c, inhalt); }).then(function () { if (uid === D.cain) cainAnstoss(inhalt, true); }) : Promise.resolve();
  }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var v = text.value.trim(); if (!v || !sitz) return;
    var p, auftrag;
    if ((p = v.match(/^\/(w|f|fl|flüstern|whisper|t|tell)\s+(\S+)\s*([\s\S]*)$/i))) {
      if (!p[3].trim()) { text.value = ''; if (finden(p[2])) { fluestern(finden(p[2]), p[2], ''); waehle('fl'); } else spielerZiel(p[2]); return; }
      auftrag = finden(p[2]) ? fluestern(finden(p[2]), p[2], p[3].trim()) : (function (nm, inhalt) {   // SW-766: auch Bots und Charakternamen
        return figur('n:' + nm).then(function (f) {
          if (f && f.bot) { flZiel = { bot: true, guid: f.guid, name: f.name, id: 'bot:' + f.guid }; return botFluestern(flZiel, inhalt); }
          if (f && f.chat) return fluestern(f.chat, f.name, inhalt);
          hinweis(f ? f.name + ' ist gerade nicht im Schankraum – flüstern geht dann nur im Spiel.' : 'Spieler „' + nm + '“ nicht gefunden.', 'ist-fehler');
        });
      })(p[2], p[3].trim());
    } else if (/^\/(w|f|fl|flüstern|whisper|t|tell|r)\s*$/i.test(v) || /^\/(w|f|fl|flüstern|whisper|t|tell)\s*$/i.test(v.split(/\s+/)[0]) && !/\s\S/.test(v)) {
      hinweis(/^\/r/i.test(v) ? 'So antwortest du: /r Text' : 'So flüsterst du: /w Name Text', 'ist-fehler'); text.value = ''; return;
    } else if ((p = v.match(/^\/r\s+([\s\S]+)$/i))) {
      if (!letzterFl) { hinweis('Dir hat noch niemand zugeflüstert.', 'ist-fehler'); text.value = ''; return; }
      auftrag = letzterFl.bot ? (flZiel = letzterFl, botFluestern(letzterFl, p[1])) : fluestern(letzterFl.id, letzterFl.name, p[1]);
    } else if (aktiv === 'fl' && flZiel && flZiel.bot) {
      auftrag = botFluestern(flZiel, v);
    } else if (istGebiet(aktiv)) {
      auftrag = gebietSchreiben(aktiv, v);
    } else if (aktiv === 'fl') {
      if (!flZiel) { hinweis('Wem? Schreib /w Name Text oder klick auf einen Namen.', 'ist-fehler'); return; }
      auftrag = fluestern(flZiel.id, flZiel.name, v);
    } else {
      auftrag = schicken(aktiv, v);
      // SW-813: ohne Charakter bleibt die Nachricht im Web-Chat (die Brücke schickt sie nicht ins Spiel) – einmal je Kanal sagen
      if (D.held === '0' && !ohneHeldGesagt[aktiv]) {
        ohneHeldGesagt[aktiv] = true;
        auftrag = auftrag.then(function (x) {
          hinweis('Nur hier im Web-Chat sichtbar: Dein Konto hat noch keinen Charakter, darum kommt die Nachricht nicht in der Welt an. Wer gerade im Schankraum ist, kann dir trotzdem antworten.');
          return x;
        });
      }
    }
    text.value = '';
    auftrag.catch(function () { hinweis('Die Nachricht ging nicht durch. Versuch es gleich noch einmal.', 'ist-fehler'); });
  });
  // ---------------------------------------------------------------- Namensvorschläge bei /w (SW-766)
  // Ab 3 Buchstaben nach „/w “: Leute aus dem Schankraum (geladen) und Charaktere vom Server (online zuerst).
  // ↑/↓ wählen, Tab oder Enter übernehmen („/w Name “), Esc schließt.
  var namenEl = $('.sw-srf-namen'), namen = [], namenWahl = 0, namenUhr = 0, namenFrage = '';
  var W_BEFEHL = /^\/(w|f|fl|flüstern|whisper|t|tell)\s+([^\s]{3,12})$/i;
  function namenZu() { namenEl.hidden = true; namen = []; namenFrage = ''; }
  function namenZeichnen() {
    if (!namen.length) { namenEl.hidden = true; return; }
    namenEl.innerHTML = namen.map(function (x, i) {
      return '<li role="option" data-i="' + i + '" aria-selected="' + (i === namenWahl) + '"><b style="color:' + esc(x.farbe || '#e8dcc0') + '">' + esc(x.name) + '</b>'
        + '<span>' + (x.stufe ? 'Stufe ' + x.stufe + ' ' + esc(x.klasse || '') + ' · ' : '') + (x.cain ? 'Chronist – fragt ihn nach Quests und Lore' : x.bot ? 'Bot' : x.schankraum ? 'im Schankraum' : 'Spieler') + '</span>'
        + (x.online ? '<i class="sw-srf-on" title="online"></i>' : '') + '</li>';
    }).join('');
    namenEl.hidden = false;
  }
  function namenNehmen(i) {
    var x = namen[i]; if (!x) return;
    var p = text.value.match(/^\/(\S+)\s+/);
    text.value = '/' + (p ? p[1] : 'w') + ' ' + x.name + ' ';
    namenZu(); text.focus();
  }
  text.addEventListener('input', function () {
    var m = text.value.match(W_BEFEHL);
    clearTimeout(namenUhr);
    if (!m) return namenZu();
    var q = m[2], ql = q.toLowerCase();
    if (q === namenFrage) return;
    namenFrage = q;
    var lokal = [];
    Object.keys(nutzer).forEach(function (id) {
      var nm = String(nutzer[id].name || '');
      if (id !== ich && id !== system && nm.toLowerCase().indexOf(ql) === 0 && lokal.length < 4) lokal.push({ name: nm, schankraum: true });
    });
    if (D.cain && 'cain'.indexOf(ql) === 0) lokal.unshift({ name: 'Cain', klasse: '', schankraum: true, cain: true });   // SW-767
    namen = lokal; namenWahl = 0; namenZeichnen();
    if (!D.suche) return;
    namenUhr = setTimeout(function () {
      fetch(D.suche + (D.suche.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : {}; })
        .then(function (d) {
          if (namenFrage !== q) return;
          var schon = {}; lokal.forEach(function (x) { schon[x.name.toLowerCase()] = 1; });
          namen = lokal.concat((d.namen || []).filter(function (x) { return !schon[x.name.toLowerCase()]; })).slice(0, 8);
          namenWahl = Math.min(namenWahl, Math.max(0, namen.length - 1)); namenZeichnen();
        }).catch(function () {});
    }, 150);
  });
  namenEl.addEventListener('mousedown', function (e) { var li = e.target.closest('li'); if (li) { e.preventDefault(); namenNehmen(+li.getAttribute('data-i')); } });
  text.addEventListener('blur', function () { setTimeout(namenZu, 150); });
  text.addEventListener('keydown', function (e) {
    if (!namenEl.hidden && namen.length) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); namenWahl = (namenWahl + (e.key === 'ArrowDown' ? 1 : namen.length - 1)) % namen.length; namenZeichnen(); return; }
      if (e.key === 'Tab' || e.key === 'Enter') { e.preventDefault(); e.stopImmediatePropagation(); namenNehmen(namenWahl); return; }
      if (e.key === 'Escape') { e.preventDefault(); namenZu(); return; }
    }
  });
  text.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { text.blur(); }
    if (e.key === 'Tab' && /^\/(w|f|r)\b/i.test(text.value) === false && !e.shiftKey && reiter.length) {   // Tab = nächster Reiter
      e.preventDefault(); var i = reiter.findIndex(function (r) { return r.id === aktiv; }); waehle(reiter[(i + 1) % reiter.length].id);
    }
  });
  // ---------------------------------------------------------------- Tippen und Gesehen (SW-763, wie in Slack)
  // „Renita schreibt …“ unten links unter dem Feld (Websocket BeginTyping/ChannelStartTyping); am Reiter Flüstern laufen
  // Punkte, wenn dir dort jemand schreibt. „✓ Gesehen“ unter der eigenen letzten Flüsternachricht: Lesestand des Gegenübers
  // über sw/v1/schankraum-gesehen (nur wenn beide Lesebestätigungen erlauben), nachgefragt solange noch etwas offen ist.
  var tippen = {}, tippeIch = { kanal: '', zuletzt: 0, timer: 0 }, tippUhr = 0;
  function wsSenden(o) { if (ws && ws.readyState === 1) ws.send(JSON.stringify(o)); }
  function tippKanal() {
    if (istGebiet(aktiv) || (aktiv === 'fl' && (!flZiel || flZiel.bot))) return '';
    if (aktiv === 'fl') return Object.keys(dmPartner).filter(function (c) { return dmPartner[c] === flZiel.id; })[0] || '';
    return kanaele[aktiv] ? aktiv : '';
  }
  function tippEnde() {
    clearTimeout(tippeIch.timer);
    if (tippeIch.kanal) wsSenden({ type: 'EndTyping', channel: tippeIch.kanal });
    tippeIch.kanal = ''; tippeIch.zuletzt = 0;
  }
  text.addEventListener('input', function () {
    var v = text.value, k = tippKanal();
    if (!v.trim() || v.charAt(0) === '/' || !k) return tippEnde();
    if (k !== tippeIch.kanal) tippEnde();
    if (Date.now() - tippeIch.zuletzt > 2500) { wsSenden({ type: 'BeginTyping', channel: k }); tippeIch.zuletzt = Date.now(); tippeIch.kanal = k; }
    clearTimeout(tippeIch.timer); tippeIch.timer = setTimeout(tippEnde, 5000);
  });
  text.addEventListener('blur', tippEnde);
  form.addEventListener('submit', tippEnde);
  function wer(kanaeleListe) {
    var jetzt = Date.now(), namen = [];
    kanaeleListe.forEach(function (k) {
      Object.keys(tippen[k] || {}).forEach(function (u) {
        if (tippen[k][u] < jetzt) { delete tippen[k][u]; return; }
        var n = (nutzer[u] && nutzer[u].name) || 'Jemand';
        if (namen.indexOf(n) < 0) namen.push(n);
      });
    });
    return namen;
  }
  function tippZeichnen() {
    var el = $('.sw-srf-tippt'), st = $('.sw-srf-status'); if (!el) return;
    var dms = Object.keys(dmPartner), hier = aktiv === 'fl' ? dms : (aktiv ? [aktiv] : []);
    var n = wer(hier);
    el.hidden = !n.length; st.hidden = !!n.length;
    if (n.length) el.innerHTML = esc(n.length === 1 ? n[0] + ' schreibt' : n.length === 2 ? n[0] + ' und ' + n[1] + ' schreiben' : 'Mehrere schreiben')
      + '<i class="sw-srf-pkt"><b></b><b></b><b></b></i>';
    var fl = reiterEl.querySelector('[data-r="fl"]');
    if (fl) fl.classList.toggle('ist-tippt', aktiv !== 'fl' && wer(dms).length > 0);
    var noch = Object.keys(tippen).some(function (k) { return Object.keys(tippen[k]).length; });
    clearTimeout(tippUhr); if (noch) tippUhr = setTimeout(tippZeichnen, 1500);
  }

  var gelesenBis = {}, gesehenUhr = 0, gesehenLaeuft = false;
  function letzteIn(liste) { var l = {}; liste.forEach(function (m) { if (m.channel) l[m.channel] = m; }); return l; }
  // Haken wie bei Messengern (User 12.12.): ✓ zugestellt, ✓✓ gelesen – an jeder eigenen Flüsternachricht an einen Spieler.
  // Hat einer der beiden Lesebestätigungen abgeschaltet (gelesenBis false), bleibt es bei einem Haken.
  function letzteEigene(liste) {
    var l = {}; liste.forEach(function (m) { if (m.author === ich && dmPartner[m.channel] && dmPartner[m.channel] !== system && !m.system) l[m.channel] = m; });
    return l;
  }
  function haken(m) {
    if (aktiv !== 'fl' || m.author !== ich || !m.channel || !dmPartner[m.channel] || dmPartner[m.channel] === system) return '';
    var b = gelesenBis[m.channel];
    return b && b >= m._id ? ' <span class="sw-srf-haken ist-gelesen" title="Gelesen" aria-label="gelesen">✓✓</span>'
      : ' <span class="sw-srf-haken" title="Zugestellt" aria-label="zugestellt">✓</span>';
  }
  function gesehenHolen() {
    clearTimeout(gesehenUhr);
    if (!D.gesehen || gesehenLaeuft || aktiv !== 'fl' || !sichtbar()) return;
    var letzte = letzteEigene(zeilen.fl || []), ks = Object.keys(letzte).filter(function (k) {
      var m = letzte[k];
      return dmPartner[k] && dmPartner[k] !== system && m.author === ich && gelesenBis[k] !== false && !(gelesenBis[k] && gelesenBis[k] >= m._id);
    });
    if (!ks.length) return;
    gesehenLaeuft = true;
    fetch(D.gesehen + (D.gesehen.indexOf('?') < 0 ? '?' : '&') + 'kanaele=' + ks.slice(0, 20).join(','), { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : {}; })
      .then(function (d) {
        var neu = false, bis = d.bis || {};
        ks.forEach(function (k) { var v = k in bis ? (bis[k] || '') : false; if (gelesenBis[k] !== v) { gelesenBis[k] = v; neu = true; } });
        if (neu && aktiv === 'fl') zeichne();
      })
      .catch(function () {})
      .then(function () { gesehenLaeuft = false; gesehenUhr = setTimeout(gesehenHolen, 8000); });
  }
  document.addEventListener('visibilitychange', function () { if (sichtbar()) gesehenHolen(); });

  // ---------------------------------------------------------------- Wer ist das? (SW-762)
  // Spielnamen (Maske der Brücke, Gebietszeilen) gehören nicht dem Chat-Konto, das sie geschrieben hat (Systemkonto),
  // sondern einem Charakter: Bot → Flüstern über das Spiel, Spieler → sein Chat-Konto. Karte oben im Flüstern-Reiter.
  var figuren = {}, karteEl = $('.sw-srf-karte');
  function figur(schluessel) {   // 'n:Name' oder 'c:<Chat-ID>' → Promise
    if (figuren[schluessel]) return figuren[schluessel];
    var q = schluessel.charAt(0) === 'c' ? 'chat=' + schluessel.slice(2) : 'name=' + encodeURIComponent(schluessel.slice(2));
    return figuren[schluessel] = fetch(D.figur + (D.figur.indexOf('?') < 0 ? '?' : '&') + q, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : {}; }).then(function (d) { return d.figur || null; })
      .catch(function () { delete figuren[schluessel]; return null; });
  }
  function spielerZiel(nm) {
    figur('n:' + nm).then(function (f) {
      if (f && f.bot) flZiel = { bot: true, guid: f.guid, name: f.name, id: 'bot:' + f.guid };
      else if (f && f.chat) flZiel = { id: f.chat, name: f.name };
      else { hinweis((f ? f.name : nm) + ' ist gerade nicht im Schankraum – flüstern geht dann nur im Spiel.', 'ist-fehler'); return; }
      waehle('fl');
    });
  }
  function karteZeichnen() {
    if (!karteEl) return;
    var z = aktiv === 'fl' && flZiel;
    if (!z) { karteEl.hidden = true; return; }
    var key = z.bot ? 'n:' + z.name : (/^[0-9A-Z]{26}$/.test(z.id) ? 'c:' + z.id : 'n:' + z.name);
    if (karteEl.getAttribute('data-k') === key && !karteEl.hidden) return;
    karteEl.setAttribute('data-k', key); karteEl.hidden = false;
    if (D.cain && z.id === D.cain) { karteEl.innerHTML = '<b>Deckard Cain</b><span>Chronist · fragt ihn nach Quests, Orten, Gegnern und alten Geschichten</span>'; return; }
    karteEl.innerHTML = '<b>' + esc(z.name) + '</b><span>…</span>';
    figur(key).then(function (f) {
      if (karteEl.getAttribute('data-k') !== key) return;
      if (!f) { karteEl.innerHTML = '<b>' + esc(z.name) + '</b><span>Kein Charakter bekannt</span>'; return; }
      if (f.ohne_charakter) { karteEl.innerHTML = '<b>' + esc(f.name) + '</b><span>Mitglied ohne Charakter</span>'; return; }
      var zeile = 'Stufe ' + f.stufe + ' ' + esc(f.rasse) + ' <span style="color:' + esc(f.farbe) + '">' + esc(f.klasse) + '</span> · ' + esc(f.fraktion)
        + (f.gilde ? ' · &lt;' + esc(f.gilde) + '&gt;' : '') + ' · ' + (f.bot ? 'Bot' : 'Spieler') + (f.online ? ' · <i class="sw-srf-on">online</i>' : '')
        + (f.ort ? ' · ' + esc(f.ort) : '');
      karteEl.innerHTML = '<b style="color:' + esc(f.farbe) + '">' + esc(f.name) + '</b><span>' + zeile + '</span>'
        + '<a class="sw-srf-profil" href="' + esc(f.profil) + '">Profil öffnen</a>';
    });
  }

  // SW-772: Namenskarte beim Überfahren eines Namens (nach kurzem Verweilen), mit Server-Daten des Spielers
  var hk = document.createElement('div'), hkZeit = 0, hkWeg = 0, hkKey = '';
  hk.className = 'sw-srf-hk'; hk.hidden = true; hk.setAttribute('role', 'tooltip'); document.body.appendChild(hk);
  function zahl(x) { return Number(x || 0).toLocaleString('de-DE'); }
  function hkHtml(f) {
    if (f.ohne_charakter) return '<b>' + esc(f.name) + '</b><span class="z">Mitglied ohne Charakter</span>';
    var h = (f.spieler ? '<b>' + esc(f.spieler) + '</b><span class="z">Spieler · Main:</span>' : '')   // SW-780
      + '<b style="color:' + esc(f.farbe) + '">' + esc(f.name) + '</b><span class="z">Stufe ' + f.stufe + ' ' + esc(f.rasse)
      + ' <span style="color:' + esc(f.farbe) + '">' + esc(f.klasse) + '</span> · ' + esc(f.fraktion) + (f.gilde ? ' · &lt;' + esc(f.gilde) + '&gt;' : '')
      + '</span><span class="z">' + (f.bot ? 'Bot' : 'Spieler') + (f.online ? ' · <i class="sw-srf-on">online</i>' : '') + (f.ort ? ' · ' + esc(f.ort) : '') + '</span>';
    var m = f.mehr;
    if (m) {
      var w = '';
      if (m.ruhm !== undefined) w += '<div><b>' + zahl(m.ruhm) + '</b><small>Ruhm</small></div>';
      if (m.erfolge !== undefined) w += '<div><b>' + zahl(m.erfolge) + '</b><small>Erfolge · ' + zahl(m.erfolgspunkte) + ' P.</small></div>';
      if (m.spielzeit_std !== undefined) w += '<div><b>' + esc(m.spielzeit || zahl(m.spielzeit_std) + ' Std.') + '</b><small>' + (m.online ? 'gerade im Spiel' : (m.zuletzt ? esc(m.zuletzt) : 'gespielt')) + '</small></div>';
      (m.zahlen || []).forEach(function (z) { w += '<div><b>' + esc(z.wert) + '</b><small>' + esc(z.name) + '</small></div>'; });
      if (w) h += '<div class="w">' + w + '</div>';
      if (m.abzeichen && m.abzeichen.length) h += '<div class="abz">' + m.abzeichen.map(function (a) {
        return '<img src="' + esc(a.bild) + '" alt="' + esc(a.name) + '" title="' + esc(a.name) + '" data-s="' + (a.stufe | 0) + '" loading="lazy">'; }).join('') + '</div>';
      if (m.realm_firsts && m.realm_firsts.length) h += '<span class="rf">Realm-First: ' + m.realm_firsts.map(function (x) { return esc(x.erfolg); }).join(' · ') + '</span>';
      if (m.glut) h += '<div class="glut"><i><span style="width:' + (m.glut.wert | 0) + '%"></span></i><span>Lebensglut ' + (m.glut.wert | 0) + ' · ' + esc(m.glut.wort)
        + (m.glut.lage ? ' · ' + esc(m.glut.lage) : '') + '</span></div>';
      if (m.steckbrief) h += '<a class="sb" href="' + esc(m.steckbrief.link) + '">⚠ ' + esc(m.steckbrief.text) + '</a>';
      (m.abschnitte || []).forEach(function (a) {   // SW-777: Ruf, Berufe, zuletzt errungen – je höchstens 3 Zeilen
        h += '<div class="ab"><small>' + esc(a.titel) + '</small>' + a.eintraege.slice(0, 3).map(function (e) {
          return '<span><i>' + esc(e.name) + '</i>' + (e.anteil !== undefined ? '<em><span style="width:' + (e.anteil | 0) + '%;background:' + esc(e.farbe || '#e2b04a') + '"></span></em>' : '')
            + '<b' + (e.farbe ? ' style="color:' + esc(e.farbe) + '"' : '') + '>' + esc(e.wert) + '</b></span>'; }).join('') + '</div>';
      });
    }
    return h + '<a class="sw-srf-profil" href="' + esc(f.profil) + '">Profil öffnen →</a>';
  }
  function hkZu() { clearTimeout(hkZeit); hkZeit = 0; hkKey = ''; hk.hidden = true; }
  function hkSetzen(n) {
    var r = n.getBoundingClientRect(), hh = hk.offsetHeight, ww = hk.offsetWidth;
    var top = r.top - hh - 6; if (top < 8) top = r.bottom + 6;
    hk.style.top = Math.max(8, Math.min(top, innerHeight - hh - 8)) + 'px';
    hk.style.left = Math.max(8, Math.min(r.left, innerWidth - ww - 8)) + 'px';
  }
  zeilenEl.addEventListener('mouseover', function (e) {
    var n = e.target.closest && e.target.closest('.sw-srf-name'); if (!n) return;
    clearTimeout(hkWeg);
    var nm = n.textContent.replace(/^\[|\]$/g, ''), id = n.getAttribute('data-id') || '';
    var key = (n.classList.contains('ist-spiel') || n.getAttribute('data-char') === '1') ? 'n:' + nm : (/^[0-9A-Z]{26}$/.test(id) ? 'c:' + id : 'n:' + nm);
    if (key === hkKey && !hk.hidden) return;
    clearTimeout(hkZeit);
    hkZeit = setTimeout(function () {
      hkKey = key;
      if (D.cain && id === D.cain) { hk.innerHTML = '<b>Deckard Cain</b><span class="z">Chronist · fragt ihn nach Quests, Orten, Gegnern und alten Geschichten</span>'; hk.hidden = false; hkSetzen(n); return; }
      figur(key).then(function (f) {
        if (hkKey !== key) return;
        if (!f) { hk.innerHTML = '<b>' + esc(nm) + '</b><span class="z">Kein Charakter bekannt</span>'; }
        else hk.innerHTML = hkHtml(f);
        hk.hidden = false; hkSetzen(n);
      });
    }, 350);
  });
  zeilenEl.addEventListener('mouseout', function (e) {
    if (!e.target.closest || !e.target.closest('.sw-srf-name')) return;
    clearTimeout(hkZeit); hkWeg = setTimeout(hkZu, 250);
  });
  hk.addEventListener('mouseenter', function () { clearTimeout(hkWeg); });
  hk.addEventListener('mouseleave', function () { hkWeg = setTimeout(hkZu, 200); });
  zeilenEl.addEventListener('scroll', hkZu, { passive: true });
  zeilenEl.addEventListener('contextmenu', hkZu);

  // Rechtsklick auf einen Namen: Flüstern, Profil (Charaktere und Bots), Weltkarte
  var namMenue = null;
  function namMenueZu() { if (namMenue) { namMenue.remove(); namMenue = null; } }
  zeilenEl.addEventListener('contextmenu', function (e) {
    var n = e.target.closest('.sw-srf-name'); if (!n) return;
    e.preventDefault(); namMenueZu();
    var nm = n.textContent.replace(/^\[|\]$/g, ''), html = '<button type="button" data-a="fl">Flüstern</button>';
    if (n.getAttribute('data-char') === '1' || farben.namen[nm]) {
      html += '<a href="' + esc(D.profil + encodeURIComponent(nm) + '/') + '">Profil</a>';
    }
    if (D.spende === '1' && n.getAttribute('data-id') !== ich) html += '<button type="button" data-a="gold">Gold schenken</button>';   // SW-829
    namMenue = document.createElement('div'); namMenue.className = 'sw-srf-namemenue'; namMenue.innerHTML = '<b>' + esc(nm) + '</b>' + html;
    W.appendChild(namMenue);
    var r = W.getBoundingClientRect();
    namMenue.style.left = Math.min(e.clientX - r.left, r.width - 160) + 'px'; namMenue.style.top = (e.clientY - r.top + 4) + 'px';
    namMenue.querySelector('[data-a="fl"]').addEventListener('click', function () { namMenueZu(); n.click(); });
    var gb = namMenue.querySelector('[data-a="gold"]');
    if (gb) gb.addEventListener('click', function (ev) { ev.stopPropagation(); goldSchenken(namMenue, nm, n.getAttribute('data-char') === '1' ? '' : (n.getAttribute('data-id') || '')); });
  });
  // SW-829: Gold an Spieler oder Bot schenken – eigener Charakter (Gold geprüft), Betrag, Gruß; die Welt schickt es per Post
  function goldSchenken(box, nm, u) {
    box.classList.add('ist-gold');
    box.innerHTML = '<b>Gold schenken</b><span class="sw-srf-gs-i">Lade …</span>';
    var q = '/wp-json/sw/v1/schankraum-spende?an=' + encodeURIComponent(nm) + (u ? '&u=' + encodeURIComponent(u) : '');
    wp(q).then(function (d) {
      if (!d.an) { box.querySelector('.sw-srf-gs-i').textContent = 'Für „' + nm + '“ ist kein Charakter bekannt.'; return; }
      if (!d.chars || !d.chars.length) { box.querySelector('.sw-srf-gs-i').textContent = 'Du hast keinen Charakter, von dem du schenken kannst.'; return; }
      box.innerHTML = '<b>Gold an ' + esc(d.an.name) + (d.an.bot ? ' (Bot)' : '') + '</b>'
        + '<label>Von <select data-g="char">' + d.chars.map(function (c) { return '<option value="' + c.guid + '" data-gold="' + c.gold + '">' + esc(c.name) + ' · ' + esc(c.gold_text) + '</option>'; }).join('') + '</select></label>'
        + '<span class="sw-srf-gs-b"><input type="number" min="0" data-g="g" value="1">g <input type="number" min="0" max="99" data-g="s" value="0">s <input type="number" min="0" max="99" data-g="k" value="0">k</span>'
        + '<input type="text" maxlength="200" data-g="gruss" placeholder="Gruß (freiwillig)">'
        + '<button type="button" data-g="los">Schenken</button><span class="sw-srf-gs-i">Kommt per Post an.</span>';
      var w = function (x) { return box.querySelector('[data-g="' + x + '"]'); }, info = box.querySelector('.sw-srf-gs-i');
      w('los').addEventListener('click', function () {
        var betrag = (+w('g').value || 0) * 10000 + Math.min(99, +w('s').value || 0) * 100 + Math.min(99, +w('k').value || 0);
        var opt = w('char').selectedOptions[0];
        if (betrag < 1) { info.textContent = 'Bitte einen Betrag angeben.'; return; }
        if (betrag > +opt.getAttribute('data-gold')) { info.textContent = opt.textContent.split(' · ')[0] + ' hat nicht so viel Gold.'; return; }
        w('los').disabled = true; info.textContent = 'Wird geschickt …';
        wp('/wp-json/sw/v1/schankraum-spende', 'POST', { guid: +w('char').value, an: nm, u: u, betrag: betrag, gruss: w('gruss').value }).then(function (r) {
          var n = 0;
          (function frag() {
            wp('/wp-json/sw/v1/schankraum-spende?id=' + r.spende).then(function (st) {
              if (st.status && st.status !== 'offen') { info.textContent = st.antwort || st.status; if (st.status === 'fehler') w('los').disabled = false; }
              else if (++n < 20) setTimeout(frag, 3000); else info.textContent = 'Geschenk eingereiht – die Welt schickt es, sobald sie läuft.';
            });
          })();
        }).catch(function (f) { info.textContent = f.text || f.message; w('los').disabled = false; });
      });
    }).catch(function (f) { box.querySelector('.sw-srf-gs-i').textContent = f.text || f.message; });
  }
  document.addEventListener('click', function (e) { if (namMenue && !namMenue.contains(e.target) && document.contains(e.target)) namMenueZu(); });
  addEventListener('keydown', function (e) { if (e.key === 'Escape') namMenueZu(); });
  zeilenEl.addEventListener('click', function (e) {
    if (hdKlick(e)) return;
    var n = e.target.closest('.sw-srf-name'); if (!n) return;
    var nm0 = n.textContent.replace(/^\[|\]$/g, '');
    if (n.classList.contains('ist-spiel') || n.getAttribute('data-char') === '1') { spielerZiel(nm0); return; }
    var id = n.getAttribute('data-id'); if (!id || id === ich) return;
    flZiel = { id: id, name: n.textContent.replace(/^\[|\]$/g, '') };
    waehle('fl');
  });

  // Bild anhängen (über autumn, wie der volle Client)
  $('.sw-srf-datei').addEventListener('click', function () {
    if (istGebiet(aktiv) || (aktiv === 'fl' && flZiel && flZiel.bot)) return hinweis('Bilder gehen nicht ins Spiel.', 'ist-fehler');
    if (aktiv === 'fl' && !flZiel) return hinweis('Wem? Erst /w Name schreiben.', 'ist-fehler'); datei.click(); });
  datei.addEventListener('change', function () {
    var f = datei.files && datei.files[0]; datei.value = ''; if (!f) return;
    var fd = new FormData(); fd.append('file', f);
    hinweis('Lade ' + f.name + ' hoch …');
    api('POST', '/schankraum/autumn/attachments', fd).then(function (d) {
      var t = text.value.trim(); text.value = '';
      return (aktiv === 'fl' ? dmKanal(flZiel.id) : Promise.resolve(aktiv)).then(function (k) { return schicken(k, t, d.id); });
    }).then(function () { hinweise[aktiv] = ''; zeichne(true); })
      .catch(function () { hinweis('Das Bild konnte nicht hochgeladen werden (höchstens 25 MB).', 'ist-fehler'); });
  });

  // Schnittstelle für die Bilder-Galerie (SW-764, schankraum-galerie.php): Sitzung, API und Ziel des Fensters, ohne dessen Innereien
  window.swSrf = {
    api: function (m, p, k, h) { return sitz ? api(m, p, k, h) : Promise.reject(new Error('Noch nicht verbunden.')); },
    ansehen: function () { return tippKanal(); },   // Kanal des aktiven Reiters (Flüstern: bestehende Direktnachricht), sonst ''
    ziel: function () {                              // Kanal zum Posten, legt die Direktnachricht bei Bedarf an
      if (!sitz) return Promise.reject(new Error('Der Schankraum ist noch nicht verbunden.'));
      if (istGebiet(aktiv) || (aktiv === 'fl' && flZiel && flZiel.bot)) return Promise.reject(new Error('Bilder gehen nicht ins Spiel.'));
      if (aktiv === 'fl') return flZiel ? dmKanal(flZiel.id) : Promise.reject(new Error('Wem? Erst /w Name schreiben oder auf einen Namen klicken.'));
      return kanaele[aktiv] ? Promise.resolve(aktiv) : Promise.reject(new Error('Kein Raum gewählt.'));
    },
    zielName: function () { return ziel.textContent.replace(/:\s*$/, ''); },
    text: function () { var t = text.value.trim(); text.value = ''; return t; },
    senden: function (kanal, inhalt, anhang) { return schicken(kanal, inhalt, anhang).then(function () { hinweise[aktiv] = ''; zeichne(true); }); },
    hinweis: function (t, fehler) { hinweis(t, fehler ? 'ist-fehler' : ''); }
  };
  W.dispatchEvent(new CustomEvent('sw-srf-bereit'));

  // Emojis
  var SMILEYS = '😀 😂 😉 😍 😎 🤔 😢 😡 👍 👎 👋 🙏 🎉 ⚔️ 🛡️ 🏹 🔥 💀 🍺 🪙 ❤️ ✨ 🐉 🌙'.split(' ');
  function emojiLeiste() {   // SW-821: Klassensymbole der Halle vor den Smileys
    emojis.innerHTML = Object.keys(eigeneEmojis).map(function (id) {
      var n = esc(':' + eigeneEmojis[id] + ':');
      return '<button type="button" data-e="' + n + '" title="' + n + '"><img class="sw-srf-emo" src="/schankraum/autumn/emojis/' + id + '" alt="' + n + '"></button>';
    }).join('') + SMILEYS.map(function (x) { return '<button type="button">' + x + '</button>'; }).join('');
  }
  emojiLeiste();
  $('.sw-srf-emoji').addEventListener('click', function () { emojis.hidden = !emojis.hidden; });
  emojis.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    var x = b.getAttribute('data-e') || b.textContent;
    var i = text.selectionStart || text.value.length; text.value = text.value.slice(0, i) + x + text.value.slice(i);
    emojis.hidden = true; text.focus();
  });

  // Reiter, „+“-Menü
  reiterEl.addEventListener('wheel', function (e) {   // Mausrad blättert die Reiter waagrecht
    if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && reiterEl.scrollWidth > reiterEl.clientWidth) { reiterEl.scrollLeft += e.deltaY; e.preventDefault(); }
  }, { passive: false });
  reiterEl.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    if (b.classList.contains('sw-srf-plus')) return zeigeMenue();
    if (e.target.closest('.sw-srf-weg')) { gebietSchliessen(b.getAttribute('data-r')); return; }
    menue.hidden = true; waehle(b.getAttribute('data-r'));
  });
  function zeigeMenue() {
    if (!menue.hidden) { menue.hidden = true; return; }
    var html = '', fest = ['fl'];
    reiter.forEach(function (r) { fest.push(r.id); });
    var angeheftet = M.get('reiter') || [];
    ((halle && halle.categories) || []).forEach(function (k) {
      var ids = k.channels.filter(function (id) { return istText(kanaele[id]); }); if (!ids.length) return;
      var z = ids.map(function (id) {
        var an = angeheftet.indexOf(id) >= 0, drin = fest.indexOf(id) >= 0;
        if (drin && !an) return '';
        return '<button type="button" data-k="' + id + '">' + esc(kanaele[id].name) + '<span>' + (an ? '✓' : '') + '</span></button>';
      }).join('');
      if (z) html += '<h4>' + esc(k.title) + '</h4>' + z;
    });
    menue.innerHTML = html || '<p>Alle Räume, die du sehen darfst, sind schon offen.</p>';
    menue.hidden = false;
  }
  menue.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-k]'); if (!b) return;
    var id = b.getAttribute('data-k'), liste = M.get('reiter') || [], i = liste.indexOf(id);
    if (i >= 0) { liste.splice(i, 1); reiter = reiter.filter(function (r) { return r.id !== id; }); if (aktiv === id) aktiv = reiter[0].id; }
    else { liste.push(id); reiter.splice(reiter.length - 1, 0, extra(id)); aktiv = id; }
    M.set('reiter', liste); menue.hidden = true; waehle(aktiv);
  });
  document.addEventListener('click', function (e) {
    if (!menue.hidden && !menue.contains(e.target) && !e.target.closest('.sw-srf-plus')) menue.hidden = true;
    if (!emojis.hidden && !emojis.contains(e.target) && !e.target.closest('.sw-srf-emoji')) emojis.hidden = true;
  });

  // ---------------------------------------------------------------- Auf/zu, Knöpfe
  function auf(fokus) {
    W.classList.remove('ist-zu'); offen.hidden = false; leiste.hidden = true; leiste.setAttribute('aria-expanded', 'true'); M.set('auf', 1); platzieren();
    if (aktiv) alleGelesen(aktiv); zeichneReiter(); zeichneLeiste(); zeichne(true); if (aktiv === 'fl') gesehenHolen();
    handy();
    if (fokus && !schmal.matches) text.focus();   // SW-781: auf dem Handy nicht gleich die Tastatur hochholen
  }
  function zu() { W.classList.add('ist-zu'); offen.hidden = true; leiste.hidden = false; leiste.setAttribute('aria-expanded', 'false'); M.set('auf', 0); platzieren(); handy(); if (!schmal.matches) leiste.focus(); }
  leiste.addEventListener('click', function () { auf(true); });
  $('.sw-srf-min').addEventListener('click', zu);
  $('.sw-srf-deck').addEventListener('click', function () { M.set('hell', W.classList.toggle('ist-hell') ? 1 : 0); });
  if (M.get('hell')) W.classList.add('ist-hell');
  // ↗: voller Web-Client groß im eigenen Fenster, direkt im Raum, der gerade offen ist (SW-755, User 12.12.)
  function hier() {
    var basis = D.chat.replace(/\/$/, '');
    // SW-816: was der volle Chat nicht zeigen kann (Gebietschat, Flüstern mit Bots) → Halle, Kanal „Allgemein“ – nie die leere Startseite
    var allg = reiter.filter(function (r) { return r.vor === '1. Allgemein'; })[0];
    var rueck = halle ? basis + '/server/' + halle._id + (allg ? '/channel/' + allg.id : '') : D.chat;
    if (istGebiet(aktiv) || (aktiv === 'fl' && flZiel && flZiel.bot)) return rueck;
    if (aktiv === 'fl') {
      var dm = flZiel && Object.keys(dmPartner).filter(function (c) { return dmPartner[c] === flZiel.id; })[0];
      return dm ? basis + '/channel/' + dm : rueck;
    }
    return halle && kanaele[aktiv] ? basis + '/server/' + halle._id + '/channel/' + aktiv : rueck;
  }
  function voll(pfad) {
    var b = screen.availWidth || 1440, h = screen.availHeight || 900;
    var f = window.open(pfad || hier(), 'sw-schankraum', 'popup,left=' + (screen.availLeft || 0) + ',top=' + (screen.availTop || 0) + ',width=' + b + ',height=' + h);
    if (f) { try { f.location.href = pfad || hier(); } catch (e) {} f.focus(); } else location.href = pfad || hier();
  }
  $('.sw-srf-voll').addEventListener('click', function () { voll(); });
  document.addEventListener('visibilitychange', function () { if (sichtbar() && aktiv) { alleGelesen(aktiv); zeichneReiter(); zeichneLeiste(); } });
  // „Nachricht im Schankraum schreiben“ (Charakterseite, SW-721): Flüstern im Fenster
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-sw-sr-dm]');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || !sitz) return;
    var wp = new URL(a.href, location.href).searchParams.get('sw-dm'); if (!wp) return;
    e.preventDefault();
    fetch(D.chatnutzer + '?nutzer=' + encodeURIComponent(wp), { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      if (!d || !d.chat) return voll(a.href);
      flZiel = { id: d.chat, name: (nutzer[d.chat] && nutzer[d.chat].name) || 'Spieler' };
      auf(true); waehle('fl');
    }).catch(function () { voll(a.href); });
  });

  // ---------------------------------------------------------------- Spielwege (SW-758/759)
  // Flüstern an Bots als eigener Hauptcharakter und Gebietschat „Allgemein – <Gebiet>“ der eigenen Fraktion. Beides läuft
  // über die Website (sw/v1/schankraum-botfluestern, -gebiet) und die Welt, nicht über Stoat. Die Weltkarte ruft
  // window.SwSchankraum.fluestern({guid, name}) und .gebiet({zone, name}) auf (dienste/livemap/app/livemap.js).
  var GEBIET_TAKT = 4000, BF_SCHNELL = 15 * 60000;
  var bfSeit = 0, bfZuletzt = 0, bfGeladen = false, gebietSeit = {}, spielTimer = 0, spielLaeuft = false;
  function istGebiet(id) { return /^g:\d+$/.test(String(id || '')); }
  function ulid(ms, rest) {   // sortierbar wie die Stoat-IDs: 10 Zeichen Zeit, danach Eindeutigkeit
    var Z = '0123456789ABCDEFGHJKMNPQRSTVWXYZ', s = '';
    for (var i = 0; i < 10; i++) { s = Z.charAt(ms % 32) + s; ms = Math.floor(ms / 32); }
    return s + String(rest || '').replace(/[^0-9A-Z]/gi, '').toUpperCase().padEnd(16, '0').slice(0, 16);
  }
  // ---------------------------------------------------------------- SW-824: Bieten auf Handelsrufe + Verlauf
  var hdDaten = {}, hdOffen = {}, hdFig = null, hdWarte = {}, hdUhr = 0, hdAus = false;
  function hdGeld(k) {
    var t = []; k = +k || 0;
    if (k >= 10000) t.push(Math.floor(k / 10000) + 'g'); if (k % 10000 >= 100) t.push(Math.floor(k % 10000 / 100) + 's');
    if (k % 100 || !t.length) t.push(k % 100 + 'k'); return t.join(' ');
  }
  function hdLaden() {
    if (hdAus) return;
    zeilenEl.querySelectorAll('.sw-srf-hd').forEach(function (el) { var id = el.getAttribute('data-msg'); if (!(id in hdDaten)) hdWarte[id] = 1; });
    if (hdUhr || !Object.keys(hdWarte).length) return;
    hdUhr = setTimeout(function () {
      var ids = Object.keys(hdWarte).slice(0, 100); ids.forEach(function (i) { delete hdWarte[i]; }); hdUhr = 0;
      wp('/wp-json/sw/v1/handel-angebote?msgs=' + ids.join(',')).then(function (d) {
        ids.forEach(function (i) { hdDaten[i] = (d.angebote || {})[i] || null; }); hdNeu(ids);
      }).catch(function (f) { if (/40[13]/.test(String(f.message))) hdAus = true; });
    }, 250);
  }
  function hdNeu(ids) {
    ids.forEach(function (i) { zeilenEl.querySelectorAll('.sw-srf-hd[data-msg="' + i + '"]').forEach(function (el) { el.innerHTML = hdHtml(i); }); });
  }
  var HD_ST = { offen: 'wartet', angenommen: 'verkauft', abgelehnt: 'abgelehnt', fehler: 'ging nicht' };
  function hdHtml(id) {
    var a = hdDaten[id]; if (!a) return '';
    var o = hdOffen[id] || '', h = ' ';
    if (a.status === 'offen') h += '<button type="button" class="sw-srf-hdk" data-hd="bieten">Bieten</button>';
    else h += '<i class="sw-srf-hdi">' + (a.status === 'verkauft' ? 'verkauft' : 'abgelaufen') + '</i>';
    if (a.gebote.length) h += ' <button type="button" class="sw-srf-hdk ist-leise" data-hd="verlauf">Verlauf (' + a.gebote.length + ')</button>';
    if (o === 'bieten' && a.status === 'offen') {
      var f = hdFig;
      if (!f) h += '<span class="sw-srf-hdb">Lade deine Charaktere …</span>';
      else if (!f.length) h += '<span class="sw-srf-hdb">Du hast keinen Charakter der ' + esc(a.fraktion) + ' – nur die Fraktion des Verkäufers kann bieten.</span>';
      else {
        var st = a.stueck || a.schaetzung;
        h += '<span class="sw-srf-hdb"><select data-hd="char">' + f.map(function (c) {
          return '<option value="' + c.guid + '" data-gold="' + c.gold + '">' + esc(c.name) + ' · ' + esc(c.gold_text) + '</option>'; }).join('') + '</select>'
          + ' <input type="number" data-hd="anzahl" min="1" max="' + a.rest + '" value="' + a.rest + '" title="Menge" data-st="' + st + '">×'
          + ' <input type="number" data-hd="g" min="0" value="' + Math.floor(st * a.rest / 10000) + '" title="Gold">g'
          + ' <input type="number" data-hd="s" min="0" max="99" value="' + Math.floor(st * a.rest % 10000 / 100) + '" title="Silber">s'
          + ' <input type="number" data-hd="k" min="0" max="99" value="' + (st * a.rest % 100) + '" title="Kupfer">k'
          + ' <button type="button" class="sw-srf-hdk" data-hd="senden">Gebot abgeben</button>'
          + '<em data-hd="info">Nimmt ' + esc(a.verkaeufer) + ' an, kommt die Ware per Post mit Nachnahme.</em></span>';
      }
    }
    if (o === 'verlauf' || (o === 'bieten' && a.gebote.length)) h += '<span class="sw-srf-hdv">' + a.gebote.map(function (g) {
      return '<span data-st="' + esc(g.status) + '"><b>' + esc(g.name) + '</b>' + (g.bot ? '' : ' (Spieler)') + ' bietet ' + esc(g.preis_text)
        + ' für ' + g.anzahl + '× · <u>' + (HD_ST[g.status] || esc(g.status)) + '</u>' + (g.antwort ? ' – „' + esc(g.antwort) + '“' : '') + '</span>';
    }).join('') + '</span>';
    return h;
  }
  function hdFrisch(id, n) {   // nach dem Gebot nachladen, bis die Welt geantwortet hat
    wp('/wp-json/sw/v1/handel-angebote?msgs=' + id).then(function (d) {
      hdDaten[id] = (d.angebote || {})[id] || null; hdNeu([id]);
      var a = hdDaten[id], meins = a && a.gebote.filter(function (g) { return g.eigen; }).pop();
      if (n < 30 && meins && meins.status === 'offen') setTimeout(function () { hdFrisch(id, n + 1); }, 3000);
    });
  }
  function hdKlick(e) {
    var k = e.target.closest('[data-hd]'), box = k && k.closest('.sw-srf-hd'); if (!box) return !!e.target.closest('.sw-srf-hd');
    var id = box.getAttribute('data-msg'), a = hdDaten[id], was = k.getAttribute('data-hd');
    if (!a || k.tagName === 'INPUT' || k.tagName === 'SELECT') return true;
    if (was === 'bieten' || was === 'verlauf') {
      hdOffen[id] = hdOffen[id] === was ? '' : was; box.innerHTML = hdHtml(id);
      if (was === 'bieten' && !hdFig) wp('/wp-json/sw/v1/handel-chars?angebot=' + a.id).then(function (d) {
        hdFig = d.chars || []; hdFig.sort(function (x, y) { return y.gold - x.gold; }); box.innerHTML = hdHtml(id);
      });
      return true;
    }
    if (was === 'senden') {
      var w = function (n) { return box.querySelector('[data-hd="' + n + '"]'); }, info = w('info');
      var preis = (+w('g').value || 0) * 10000 + Math.min(99, +w('s').value || 0) * 100 + Math.min(99, +w('k').value || 0);
      var opt = w('char').selectedOptions[0], gold = +opt.getAttribute('data-gold');
      if (preis < 1) { info.textContent = 'Bitte einen Preis angeben.'; return true; }
      if (preis > gold) { info.textContent = opt.textContent.split(' · ')[0] + ' hat nur ' + hdGeld(gold) + ' – dafür reicht das Gold nicht.'; return true; }
      k.disabled = true;
      wp('/wp-json/sw/v1/handel-gebot', 'POST', { angebot: a.id, guid: +w('char').value, anzahl: +w('anzahl').value || 1, preis: preis }).then(function () {
        hdOffen[id] = 'verlauf'; hdFig = null; hdFrisch(id, 0);
      }).catch(function (f) { info.textContent = f.text || f.message; k.disabled = false; });
      return true;
    }
    return true;
  }
  zeilenEl.addEventListener('input', function (e) {   // Menge ändern → Preis vorschlagen
    var i = e.target.closest('[data-hd="anzahl"]'); if (!i) return;
    var box = i.closest('.sw-srf-hd'), v = (+i.value || 1) * (+i.getAttribute('data-st') || 0);
    box.querySelector('[data-hd="g"]').value = Math.floor(v / 10000); box.querySelector('[data-hd="s"]').value = Math.floor(v % 10000 / 100);
    box.querySelector('[data-hd="k"]').value = v % 100;
  });
  function wp(pfad, methode, koerper) {
    return fetch(pfad, { method: methode || 'GET', credentials: 'same-origin',
      headers: Object.assign({ 'X-WP-Nonce': D.nonce || '' }, koerper ? { 'Content-Type': 'application/json' } : {}),
      body: koerper ? JSON.stringify(koerper) : undefined }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) { var f = new Error(d && d.fehler || ('HTTP ' + r.status)); f.text = d && d.fehler; throw f; } return d;
      });
    });
  }
  function einreihen(t, m, live) {
    var liste = zeilen[t] || (zeilen[t] = []);
    if (liste.some(function (x) { return x._id === m._id; })) return;
    liste.push(m); if (t === 'fl') liste.sort(function (a, b) { return a._id < b._id ? -1 : 1; });
    if (liste.length > 200) liste.shift();
    if (live && m.sw !== 'ich' && !(t === aktiv && sichtbar())) ungelesen[t] = (ungelesen[t] || 0) + 1;
    if (live) { if (t === aktiv) zeichne(true); zeichneReiter(); zeichneLeiste(); }
  }
  function spielZeile(m) {
    var z = '<span class="sw-srf-z">[' + zeit(m._id) + ']</span> ';
    var n = '<span class="sw-srf-name ist-spiel" data-char="1" data-guid="' + (m.guid || 0) + '" data-bot="' + (m.bot ? 1 : 0)
      + '" title="Klick: flüstern · Rechtsklick: mehr">[' + esc(m.name || '?') + ']</span>';
    if (m.sw === 'hinweis') return '<p class="ist-system">' + z + esc(m.name) + ' ' + esc(m.text) + '</p>';
    if (m.sw === 'ich') return '<p class="ist-fluestern">' + z + 'An ' + n + ': ' + inhalt(m.text) + '</p>';
    if (m.sw === 'bot') return '<p class="ist-fluestern">' + z + n + ' flüstert: ' + inhalt(m.text) + '</p>';
    var r = reiter.filter(function (x) { return x.id === m.reiter; })[0];
    return '<p class="ist-gebiet">' + z + '[1. Allgemein – ' + esc(r ? r.titel : '') + '] ' + n + ': ' + inhalt(m.text) + '</p>';
  }
  // Flüstern an Bots
  function botZeile(e, live) {
    var t = +e.t || Date.now();
    bfSeit = Math.max(bfSeit, t);
    einreihen('fl', { _id: ulid(t, 'B' + (e.von || '') + (e.guid || '') + t), sw: e.hinweis ? 'hinweis' : (e.von === 'ich' ? 'ich' : 'bot'),
      guid: +e.guid || 0, bot: 1, name: e.name || '', text: e.text || '' }, live);
    if (e.von !== 'ich' && !e.hinweis) letzterFl = { bot: true, guid: +e.guid, name: e.name, id: 'bot:' + e.guid };
  }
  function botLaden() {
    if (!D.botfl) return Promise.resolve();
    return wp(D.botfl + (D.botfl.indexOf('?') < 0 ? '?' : '&') + 'seit=' + bfSeit).then(function (d) {
      var erst = !bfGeladen; bfGeladen = true;
      (d.zeilen || []).forEach(function (e) { botZeile(e, !erst); });
      if (erst) { zeichne(); zeichneReiter(); }
    }).catch(function () {});
  }
  function botFluestern(z, v) {
    if (D.held === '0') { hinweis('Einem Bot flüsterst du als dein Hauptcharakter zu – dein Konto hat noch keinen Charakter im Spiel.', 'ist-fehler'); return Promise.resolve(); }
    bfZuletzt = Date.now(); spielTakt();
    return wp(D.botfl, 'POST', { guid: z.guid, name: z.name, text: v }).then(function (d) { if (d.zeile) botZeile(d.zeile, true); })
      .catch(function (e) { hinweis(e.text || 'Das Flüstern ging nicht durch.', 'ist-fehler'); });
  }
  // Gebietschat
  function gebieteHerstellen() {
    if (!D.gebiet) return;
    (M.get('gebiete') || []).forEach(function (g) { gebietReiter(g.zone, g.name); });
  }
  function gebietReiter(zone, n) {
    var id = 'g:' + (+zone);
    if (!reiter.some(function (r) { return r.id === id; })) reiter.splice(Math.max(0, reiter.length - 1), 0, { id: id, titel: n || 'Gebiet', vor: n, art: 'gebiet', zone: +zone });
    var l = (M.get('gebiete') || []).filter(function (g) { return +g.zone !== +zone; }); l.push({ zone: +zone, name: n });
    M.set('gebiete', l.slice(-4));
    return id;
  }
  function gebietSchliessen(id) {
    reiter = reiter.filter(function (r) { return r.id !== id; });
    M.set('gebiete', (M.get('gebiete') || []).filter(function (g) { return 'g:' + g.zone !== id; }));
    delete zeilen[id]; delete gebietSeit[id];
    if (aktiv === id) aktiv = reiter[0].id;
    waehle(aktiv, true);
  }
  function gebietLaden(r) {
    var s = gebietSeit[r.id];
    return wp(D.gebiet + (D.gebiet.indexOf('?') < 0 ? '?' : '&') + 'zone=' + r.zone + (s ? '&seit=' + encodeURIComponent(s) : '')).then(function (d) {
      if (d.ort && r.titel === 'Gebiet') { r.titel = r.vor = d.ort; zeichneReiter(); }
      (d.zeilen || []).forEach(function (e) {
        gebietSeit[r.id] = e.id;
        einreihen(r.id, { _id: ulid(+e.t || Date.now(), e.id.replace('-', 'X')), sw: 'gebiet', reiter: r.id, guid: 0, bot: e.bot,
          name: e.name, text: e.text }, !!s && !e.web);
      });
      gebietSeit[r.id] = gebietSeit[r.id] || '0-0';
      if ((!s || (d.zeilen || []).length) && r.id === aktiv) { zeichne(true); zeichneReiter(); }
    }).catch(function (e) { if (!s && e.text) { zeilen[r.id] = []; hinweise[r.id] = '<p class="ist-fehler">' + esc(e.text) + '</p>'; if (r.id === aktiv) zeichne(true); } });
  }
  function gebietSchreiben(id, v) {
    var r = reiter.filter(function (x) { return x.id === id; })[0]; if (!r) return Promise.resolve();
    return wp(D.gebiet, 'POST', { zone: r.zone, text: v }).then(function () { return gebietLaden(r); })
      .catch(function (e) { hinweis(e.text || 'Die Nachricht ging nicht durch.', 'ist-fehler'); });
  }
  // gemeinsamer Takt: Gebiete alle 4 s, Bot-Antworten 15 min nach dem letzten Flüstern alle 4 s, sonst jede Minute
  function spielTakt() {
    clearTimeout(spielTimer);
    if (!D.botfl && !D.gebiet) return;
    spielTimer = setTimeout(function () {
      if (spielLaeuft || document.hidden) return spielTakt();
      spielLaeuft = true;
      var gebiete = reiter.filter(function (r) { return r.art === 'gebiet'; });
      var bf = Date.now() - bfZuletzt < BF_SCHNELL || !(spielTakt.n = ((spielTakt.n || 0) + 1) % 15);
      Promise.all(gebiete.map(gebietLaden).concat(bf ? [botLaden()] : [])).then(function () { spielLaeuft = false; spielTakt(); });
    }, GEBIET_TAKT);
  }
  var alterLaden = laden;
  laden = function (r) {
    if (r.art === 'gebiet') { if (!geladen[r.id]) { geladen[r.id] = 1; gebietLaden(r); } return; }
    if (r.id === 'fl' && !bfGeladen) botLaden();
    alterLaden(r);
  };
  window.SwSchankraum = {
    kann: function () { return { fluestern: !!D.botfl, gebiet: !!D.gebiet }; },
    fluestern: function (z) {
      if (!z || !z.name) return false;
      if (z.guid && D.botfl) flZiel = { bot: true, guid: +z.guid, name: String(z.name), id: 'bot:' + z.guid };
      else { var uid = finden(String(z.name)); if (!uid) return false; flZiel = { id: uid, name: String(z.name) }; }
      auf(true); waehle('fl'); return true;
    },
    gebiet: function (g) {
      if (!D.gebiet || !g || !g.zone) return false;
      var id = gebietReiter(g.zone, g.name);
      if (sitz) zeichneReiter();
      auf(true); waehle(id); spielTakt(); return true;
    }
  };
  spielTakt();

  // ---------------------------------------------------------------- Start
  // User 12.12.: „wenn ich die Seiten wechsle, soll der Chat minimieren“ – jede Seite beginnt zugeklappt (Leiste bzw. Blase)

  // ---------------------------------------------------------------- Verschieben mit Einrasten (SW-757)
  // User 12.12.: „snappy verschieben“, „entlang der Bildschirmkanten; links und rechts eine Chat-Blase, keine Leiste“.
  // User: „nach oben soll der Chat nicht snappen“ – nur links, rechts und unten.
  // Ziehen am Titel (offen) oder an Leiste/Blase (zu). Beim Loslassen rastet das Fenster an der nächsten Kante ein, die Lage
  // entlang der Kante bleibt (Anteil 0…1). Gemerkt je Konto als {k: 'l'|'r'|'u', a: 0…1}. Auf dem Handy bleibt es unten.
  var RAND = 16, schmal = window.matchMedia('(max-width: 767px)');
  // SW-781: Handy – offenes Fenster deckt genau die sichtbare Fläche ab (ohne Tastatur), Seite dahinter steht still
  var vv = window.visualViewport, kurzText = 'Nachricht …', langText = text.getAttribute('placeholder');
  function handy() {
    var an = schmal.matches && !W.classList.contains('ist-zu');
    document.documentElement.classList.toggle('sw-srf-gesperrt', an);
    text.setAttribute('placeholder', schmal.matches ? kurzText : langText);
    if (!an) { W.style.removeProperty('--sw-srf-vh'); W.style.removeProperty('--sw-srf-vt'); return; }
    var unten = verlauf.scrollHeight - verlauf.scrollTop - verlauf.clientHeight < 60;
    if (vv) { W.style.setProperty('--sw-srf-vh', Math.round(vv.height) + 'px'); W.style.setProperty('--sw-srf-vt', Math.round(vv.offsetTop) + 'px'); }
    if (unten) verlauf.scrollTop = verlauf.scrollHeight;
  }
  if (vv) { vv.addEventListener('resize', handy); vv.addEventListener('scroll', handy); }
  (schmal.addEventListener ? schmal.addEventListener('change', handy) : schmal.addListener(handy));
  var lage = M.get('lage'); if (!lage || 'lru'.indexOf(lage.k) < 0) lage = { k: 'u', a: 0 };
  function obenMin() {
    var k = document.querySelector('header.wp-block-template-part'), r = k && k.getBoundingClientRect();
    var fest = k && /fixed|sticky/.test(getComputedStyle(k).position);
    return (fest && r.bottom > 0 ? r.bottom : 0) + RAND;
  }
  function blase() { W.classList.toggle('ist-blase', !schmal.matches && W.classList.contains('ist-zu') && (lage.k === 'l' || lage.k === 'r')); }
  function platzieren() {
    if (!lage) return;
    blase();
    if (schmal.matches) { W.style.left = W.style.top = ''; return; }
    var r = W.getBoundingClientRect(), b = r.width, h = r.height, vw = document.documentElement.clientWidth, vh = innerHeight, o = obenMin();
    var x, y, a = Math.max(0, Math.min(1, +lage.a || 0));
    if (lage.k === 'l' || lage.k === 'r') { x = lage.k === 'l' ? RAND : vw - RAND - b; y = o + a * Math.max(0, vh - RAND - h - o); }
    else { y = vh - RAND - h; x = RAND + a * Math.max(0, vw - 2 * RAND - b); }
    W.style.left = Math.round(Math.max(0, x)) + 'px'; W.style.top = Math.round(Math.max(0, y)) + 'px'; W.style.bottom = 'auto';
  }
  platzieren();
  var zug = null, gezogen = false, kanteEl = null;
  function naechsteKante(cx, cy) {
    var vw = document.documentElement.clientWidth, vh = innerHeight;
    var d = { l: cx, r: vw - cx, u: vh - cy };
    return Object.keys(d).sort(function (p, q) { return d[p] - d[q]; })[0];
  }
  function zeigeKante(k) {
    if (!kanteEl) { kanteEl = document.createElement('div'); kanteEl.className = 'sw-srf-kante'; document.body.appendChild(kanteEl); }
    var vw = document.documentElement.clientWidth, vh = innerHeight, o = obenMin() - RAND;
    kanteEl.style.cssText = k === 'l' ? 'left:3px;top:' + o + 'px;width:4px;height:' + (vh - o) + 'px'
      : k === 'r' ? 'left:' + (vw - 7) + 'px;top:' + o + 'px;width:4px;height:' + (vh - o) + 'px'
      : 'left:0;top:' + (vh - 7) + 'px;width:' + vw + 'px;height:4px';
  }
  function ziehStart(ev) {
    if (schmal.matches || ev.button > 0 || ev.target.closest('.sw-srf-knoepfe')) return;
    gezogen = false;
    var r = W.getBoundingClientRect();
    zug = { x0: ev.clientX, y0: ev.clientY, dx: ev.clientX - r.left, dy: ev.clientY - r.top, an: false, id: ev.pointerId, el: ev.currentTarget };
  }
  function ziehen(ev) {
    if (!zug || ev.pointerId !== zug.id) return;
    if (!zug.an) {
      if (Math.abs(ev.clientX - zug.x0) + Math.abs(ev.clientY - zug.y0) < 6) return;
      zug.an = true; gezogen = true;
      try { zug.el.setPointerCapture(zug.id); } catch (e) {}
      W.classList.add('ist-ziehen');
    }
    var r = W.getBoundingClientRect(), vw = document.documentElement.clientWidth;
    var l = Math.max(0, Math.min(vw - r.width, ev.clientX - zug.dx)), t = Math.max(0, Math.min(innerHeight - r.height, ev.clientY - zug.dy));
    W.style.left = l + 'px'; W.style.top = t + 'px';
    zug.k = naechsteKante(ev.clientX, ev.clientY); zeigeKante(zug.k);
    ev.preventDefault();
  }
  function ziehEnde(ev) {
    if (!zug || ev.pointerId !== zug.id) return;
    var z = zug; zug = null;
    if (!z.an) return;
    if (kanteEl) { kanteEl.remove(); kanteEl = null; }
    var vor = W.getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = innerHeight, o = obenMin();
    var cx = vor.left + vor.width / 2, cy = vor.top + vor.height / 2;
    var k = z.k || naechsteKante(ev.clientX, ev.clientY), a;
    // Anteil entlang der Kante nach der Lage der Mitte (zugeklappt an l/r ist das Fenster dann die Blase)
    if (k === 'l' || k === 'r') a = (cy - o) / Math.max(1, vh - o - RAND); else a = (cx - RAND) / Math.max(1, vw - 2 * RAND);
    lage = { k: k, a: Math.round(Math.max(0, Math.min(1, a)) * 1000) / 1000 }; M.set('lage', lage);
    W.classList.remove('ist-ziehen');
    platzieren(); if (typeof griffSeite === 'function') griffSeite();
    var nach = W.getBoundingClientRect();
    // FLIP: vom Loslass-Punkt ins Ziel federn (Mitte auf Mitte, die Blase ist kleiner als die Leiste)
    W.classList.remove('ist-rastet');
    W.style.transform = 'translate(' + Math.round(cx - nach.left - nach.width / 2) + 'px,' + Math.round(cy - nach.top - nach.height / 2) + 'px)';
    void W.offsetWidth;
    W.classList.add('ist-rastet'); W.style.transform = '';
    setTimeout(function () { W.classList.remove('ist-rastet'); }, 260);
  }
  [leiste, $('.sw-srf-titel')].forEach(function (el) {
    el.addEventListener('dragstart', function (ev) { ev.preventDefault(); });   // SW-831: kein natives Bild-Ziehen
    el.addEventListener('pointerdown', ziehStart);
    el.addEventListener('pointercancel', ziehEnde);
  });
  document.addEventListener('pointermove', ziehen);
  document.addEventListener('pointerup', ziehEnde);
  leiste.addEventListener('click', function (ev) { if (gezogen) { ev.stopImmediatePropagation(); ev.preventDefault(); gezogen = false; } }, true);
  addEventListener('resize', platzieren);
  if (schmal.addEventListener) schmal.addEventListener('change', platzieren);

  // ---------------------------------------------------------------- Größe ziehen (SW-757)
  // Griff an der oberen Ecke, die von der eingerasteten Kante weg zeigt; Breite 340 px bis Bildschirm, Höhe 200 px bis Bildschirm.
  // Gemerkt je Konto als {b, h} (Breite des Fensters, Höhe des Nachrichtenteils).
  var griff = $('.sw-srf-griff'), gz = null;
  function groesseSetzen(g) {
    if (g && g.b) W.style.setProperty('--sw-srf-b', Math.round(g.b) + 'px'); else W.style.removeProperty('--sw-srf-b');
    if (g && g.h) W.style.setProperty('--sw-srf-h', Math.round(g.h) + 'px'); else W.style.removeProperty('--sw-srf-h');
  }
  function griffSeite() { griff.classList.toggle('ist-rechts', lage.k === 'l' || (lage.k === 'u' && lage.a < .5)); }
  groesseSetzen(M.get('groesse')); griffSeite();
  griff.addEventListener('pointerdown', function (ev) {
    if (schmal.matches || ev.button > 0) return;
    var box = $('.sw-srf-box');
    gz = { x0: ev.clientX, y0: ev.clientY, b0: offen.offsetWidth, h0: box.offsetHeight, rechts: griff.classList.contains('ist-rechts'), id: ev.pointerId };
    try { griff.setPointerCapture(ev.pointerId); } catch (e) {}
    W.classList.add('ist-groesse'); ev.preventDefault(); ev.stopPropagation();
  });
  griff.addEventListener('pointermove', function (ev) {
    if (!gz || ev.pointerId !== gz.id) return;
    var vw = document.documentElement.clientWidth, dx = ev.clientX - gz.x0, dy = ev.clientY - gz.y0;
    var b = Math.max(340, Math.min(vw - 2 * RAND, gz.b0 + (gz.rechts ? dx : -dx)));
    var h = Math.max(200, Math.min(innerHeight - 170, gz.h0 - dy));
    gz.g = { b: b, h: h }; groesseSetzen(gz.g); platzieren(); verlauf.scrollTop = verlauf.scrollHeight;
  });
  function griffEnde(ev) {
    if (!gz || ev.pointerId !== gz.id) return;
    if (gz.g) M.set('groesse', gz.g);
    gz = null; W.classList.remove('ist-groesse');
  }
  griff.addEventListener('pointerup', griffEnde);
  griff.addEventListener('pointercancel', griffEnde);
  griff.addEventListener('dblclick', function () { M.set('groesse', null); groesseSetzen(null); platzieren(); });
  anmelden(false).then(function (s) { sitz = s; verbinden(); }).catch(fehlerStatus);
})();
</script>
    <?php
}, 55);
