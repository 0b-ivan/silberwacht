<?php
/*
 * Plugin Name: SW Weltkarte
 * Description: Daten für die Weltkarte (Playermap 2.0) und Shortcodes [sw_karte] (Seite /karte/) und
 *              [sw_karte_mini] (kleine Live-Karte, z. B. auf der Startseite).
 *              REST: sw/v1/livemap (Live-Positionen aus sw_livemap, Belagerungen, Nemesis),
 *                    sw/v1/livemap/char/<guid> (Profil: Ausrüstung, Berufe, Spielzeit, Persönlichkeit, Chronik),
 *                    sw/v1/livemap/pfade (Trampelpfade aus sw_pfad, SW-29; Laufstrecke sw_laufstrecke*, SW-30).
 *              Bots sieht jeder; echte Spieler (Position und Profil) nur, wer auf der Website angemeldet ist.
 */
defined('ABSPATH') || exit;

const SW_LM_PROFESSIONS = [
    164 => 'Schmiedekunst', 165 => 'Lederverarbeitung', 171 => 'Alchemie', 182 => 'Kräuterkunde', 186 => 'Bergbau',
    197 => 'Schneiderei', 202 => 'Ingenieurskunst', 333 => 'Verzauberkunst', 393 => 'Kürschnerei',
    755 => 'Juwelierskunst', 773 => 'Inschriftenkunde', 129 => 'Erste Hilfe', 185 => 'Kochkunst', 356 => 'Angeln',
];
const SW_LM_SLOTS = [
    0 => 'Kopf', 1 => 'Hals', 2 => 'Schultern', 3 => 'Hemd', 4 => 'Brust', 5 => 'Taille', 6 => 'Beine', 7 => 'Füße',
    8 => 'Handgelenke', 9 => 'Hände', 10 => 'Finger', 11 => 'Finger', 12 => 'Schmuck', 13 => 'Schmuck', 14 => 'Rücken',
    15 => 'Waffenhand', 16 => 'Schildhand', 17 => 'Distanz', 18 => 'Wappenrock',
];
const SW_LM_AFFIXES = [1 => 'Vampirisch', 2 => 'Flink', 4 => 'Koloss', 8 => 'Wild', 16 => 'Zauberschutz', 32 => 'Wütend', 64 => 'Regenerierend',
    128 => 'Feuerfest', 256 => 'Frostfest', 512 => 'Schattenfest', 1024 => 'Arkanfest', 2048 => 'Naturfest', 4096 => 'Lichtfest', 8192 => 'Dickhäutig']; // ab 128: gelernte Eigenschaften (Patch 0003), Bits ab 65536 = gelernt-Markierung

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/livemap', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_rest',
    ]);
    // SW-688: nur die Live-Positionen (jede Sekunde vom Weltserver in Redis), Ersatz für den Schnellweg sw-takt.php?n=pos
    register_rest_route('sw/v1', '/livemap/pos', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_pos_rest',
    ]);
    // Epoche der Welt (0 Classic, 1 TBC, 2 WotLK): livemap.js zeigt nur Kontinente/Städte, die es schon gibt
    register_rest_route('sw/v1', '/livemap/epoche', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => fn() => ['epoche' => sw_lm_epoche()],
    ]);
    register_rest_route('sw/v1', '/livemap/top', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_top_rest',
    ]);
    register_rest_route('sw/v1', '/livemap/pfade', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_pfade_rest',
    ]);
    // SW-612: Hänger-Brennpunkte des Navi-Gedächtnisses (SW-611) – nur GMs und Admins
    register_rest_route('sw/v1', '/livemap/navi-brand', [
        'methods' => 'GET', 'permission_callback' => fn() => sw_lm_ist_gm(), 'callback' => 'sw_livemap_navi_brand_rest',
    ]);
    register_rest_route('sw/v1', '/livemap/char/(?P<guid>\d+)', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_char_rest',
    ]);
    // Bot-Fenster der Karte: Wesen, Vorhaben, zuletzt erlebt, Bekannte; ?gedanke=1 dazu ein KI-Gedanke (nur Bots)
    register_rest_route('sw/v1', '/livemap/bot/(?P<guid>\d+)', [
        'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_livemap_bot_rest',
    ]);
});

function sw_lm_db_names(): array {
    $c = getenv('SW_LIVEMAP_DB') ?: 'acore_characters';
    return array_map(fn($n) => '`' . str_replace('`', '', $n) . '`', ['char' => $c, 'world' => 'acore_world', 'auth' => 'acore_auth']);
}

function sw_lm_connect() {
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @mysqli_connect(getenv('WORDPRESS_DB_HOST'), getenv('WORDPRESS_DB_USER'), function_exists('sw_db_passwort') ? sw_db_passwort() : getenv('WORDPRESS_DB_PASSWORD'));
    if ($db) {
        mysqli_set_charset($db, 'utf8mb4');
    }
    return $db;
}

/**
 * Echte Kampfdauer eines gewerteten Arenakampfs in Sekunden (SW-116, „immer um 90 s“). log_arena_fights.duration zählt die
 * Vorbereitung mit (Arena.PrepTime = 60 s): Arena.cpp zieht GetStartDelayTime() ab, das beim Kampfende schon auf 0 steht
 * (Battleground.cpp setzt es beim Öffnen der Tore auf BG_START_DELAY_NONE). Live 14.–29.11.: Gipfel 80–100 s → Kämpfe 20–40 s.
 * 0 = unbekannt (kürzer als die Vorbereitung). Wird der Kern je korrigiert, SW_ARENA_VORBEREITUNG auf 0 setzen.
 */
const SW_ARENA_VORBEREITUNG = 60;
function sw_arena_dauer($duration): int {
    $d = (int) $duration - SW_ARENA_VORBEREITUNG;
    return $d > 0 ? $d : 0;
}

function sw_lm_rows($db, string $sql): array {
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $out[] = $r;
    }
    return $out;
}

// mod-ollama-chat speichert seine Texte doppelt kodiert (UTF-8-Bytes in einer latin1-Spalte): "wÃ¼rde" → "würde"
function sw_lm_fix_text(string $s): string {
    // doppelt kodiertes UTF-8; die Folgebytes erscheinen als Latin-1 (Ã¼) oder Windows-1252 (ÃŸ = ß, â€“ = –)
    if (!preg_match('/[ÃÂâ][\x{0080}-\x{00BF}\x{0152}\x{0153}\x{0160}\x{0161}\x{0178}\x{017D}\x{017E}\x{0192}\x{02C6}\x{02DC}\x{2013}-\x{203A}\x{20AC}\x{2122}]/u', $s)) {
        return $s;
    }
    foreach (['Windows-1252', 'ISO-8859-1'] as $enc) {
        $fixed = mb_convert_encoding($s, $enc, 'UTF-8');
        if (mb_check_encoding($fixed, 'UTF-8') && substr_count($fixed, '?') === substr_count($s, '?')) {
            return $fixed;
        }
    }
    return $s;
}

function sw_lm_affixes(int $mask): array {
    $out = [];
    foreach (SW_LM_AFFIXES as $bit => $name) {
        if ($mask & $bit) {
            $out[] = $name;
        }
    }
    return $out;
}

/** GM-Insel (Kalimdor, ganz im Nordwesten): nur für Admins der Website und GMs (Spielkonto mit GM-Stufe ≥ 1). */
function sw_lm_gm_insel(int $map, float $x, float $y): bool {
    return $map === 1 && $x > 15000 && $y > 15000;
}
function sw_lm_ist_gm(): bool {
    static $gm = null;
    if ($gm !== null) return $gm;
    if (!is_user_logged_in()) return $gm = false;
    if (current_user_can('manage_options')) return $gm = true;
    $acc = function_exists('sw_apps_game_account') ? sw_apps_game_account(get_current_user_id()) : 0;
    if (!$acc || !($db = sw_lm_connect())) return $gm = false;
    $n = sw_lm_db_names();
    $lvl = (int) (sw_lm_rows($db, "SELECT MAX(gmlevel) AS g FROM {$n['auth']}.account_access WHERE id = " . (int) $acc)[0]['g'] ?? 0);
    mysqli_close($db);
    return $gm = $lvl >= 1;
}

/**
 * SW-688: Sicht der Karte – gast (nur Bots), angemeldet (alle außer GM-Insel), gm (alles). Die Redis-Schlüssel des
 * Weltservers (sw:karte:pos:<sicht>) und die Zwischenspeicher des vollen Abrufs (sw:takt:karte…) folgen ihr.
 */
function sw_lm_sicht(): string {
    return sw_lm_ist_gm() ? 'gm' : (is_user_logged_in() ? 'angemeldet' : 'gast');
}

/** Live-Positionen unverändert aus Redis (Format: modules/pb/mod-sw-livemap/src/sw_karte_redis.h); ohne Stand {"t":0}. */
function sw_livemap_pos_rest(WP_REST_Request $req) {
    $roh = function_exists('sw_atom_redis') && ($r = sw_atom_redis()) ? $r->get('sw:karte:pos:' . sw_lm_sicht()) : false;
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo is_string($roh) && $roh !== '' ? $roh : '{"t":0}';
    exit;
}

/**
 * Adresse für die Live-Positionen (Parameter pos der Karten-App), leer ohne Redis. Gäste über den Schnellweg ohne
 * WordPress; Angemeldete auch, mit einer 12 h gültigen Marke (HMAC über Sicht und Ablauf, Schlüssel in Redis –
 * geht Redis verloren, gilt die Marke nicht mehr und die Karte fragt /livemap/pos).
 */
function sw_karte_pos_url(): string {
    if (!getenv('SW_REDIS_HOST') || !function_exists('sw_atom_redis') || !($r = sw_atom_redis())) return '';
    if (!is_file(ABSPATH . 'sw-takt.php')) return rest_url('sw/v1/livemap/pos');
    $sicht = sw_lm_sicht();
    if ($sicht === 'gast') return home_url('/sw-takt.php?n=pos');
    try {
        $geheim = $r->get('sw:karte:geheim');
        if (!is_string($geheim) || $geheim === '') {
            $r->set('sw:karte:geheim', bin2hex(random_bytes(32)), ['nx']);
            $geheim = $r->get('sw:karte:geheim');
        }
    } catch (Throwable $e) {
        $geheim = '';
    }
    if (!is_string($geheim) || $geheim === '') return rest_url('sw/v1/livemap/pos');
    $bis = time() + 43200;
    return home_url('/sw-takt.php?' . http_build_query(['n' => 'pos', 's' => $sicht, 'b' => $bis,
        'k' => hash_hmac('sha256', $sicht . '|' . $bis, $geheim)]));
}

/** Voller Karten-Abruf, je Sicht 2 s zwischengespeichert (sw_takt): die Welt-DB rechnet einmal statt je Besucher. */
function sw_livemap_rest(WP_REST_Request $req) {
    $sicht = sw_lm_sicht();
    $v = function_exists('sw_takt')
        ? sw_takt($sicht === 'gast' ? 'karte' : 'karte_' . $sicht, 2, fn() => sw_livemap_daten($sicht !== 'gast', $sicht === 'gm'))
        : sw_livemap_daten($sicht !== 'gast', $sicht === 'gm');
    if ($v instanceof WP_Error) return $v;
    $resp = new WP_REST_Response($v);
    $resp->header('Cache-Control', 'no-store');
    return $resp;
}

/**
 * Positionen, Zustand und Transporter aus dem jüngsten Redis-Stand des Weltservers (SW-688) über die Zeilen der Tabelle
 * sw_livemap legen – Bots stehen dort bis zu 10 s alt (Livemap.lua staffelt sie). Ohne Stand bleibt alles, wie es ist.
 */
function sw_livemap_redis_stand(array &$players, array &$transporte, int &$now, array &$bg): void {
    $r = function_exists('sw_atom_redis') ? sw_atom_redis() : null;
    if (!$r) return;
    try {
        $j = json_decode((string) $r->get('sw:karte:pos:gm'), true);
    } catch (Throwable $e) {
        return;
    }
    if (!is_array($j) || empty($j['t']) || !is_array($j['p'] ?? null)) return;
    $t = intdiv((int) $j['t'], 1000);
    $pos = [];
    foreach ($j['p'] as $q) $pos[(int) $q[0]] = $q;
    foreach ($players as &$p) {
        $q = $pos[$p['guid']] ?? null;
        if (!$q) continue;
        $p['map'] = (int) $q[1]; $p['x'] = (float) $q[2]; $p['y'] = (float) $q[3];
        $p['zone'] = (int) $q[4]; $p['area'] = (int) $q[5]; $p['hp'] = (int) $q[6];
        $p['combat'] = ((int) $q[7] & 1) === 1; $p['dead'] = ((int) $q[7] & 2) === 2;
    }
    unset($p);
    if (is_array($j['tr'] ?? null) && $j['tr']) {
        $transporte = array_map(fn($q) => ['guid' => (int) $q[0], 'entry' => (int) $q[1], 'map' => (int) $q[2],
            'x' => (float) $q[3], 'y' => (float) $q[4], 'o' => (float) $q[5], 'faehrt' => (int) $q[6] === 1, 'an_bord' => (int) $q[7],
            'periode' => (int) $q[8], 'fortschritt' => (int) $q[9], 'upd' => $t], $j['tr']);
    }
    $now = max($now, $t);
    // SW-694: Schlachtfelder/Arenen (Status, Zeit, Spielstand); Werte nur für Figuren, die diese Sicht ohnehin zeigt
    if (is_array($j['bg'] ?? null)) {
        $da = [];
        foreach ($players as $p) $da[$p['guid']] = true;
        foreach ($j['bg'] as $f) {
            if (!is_array($f)) continue;
            $f['sp'] = array_values(array_filter($f['sp'] ?? [], fn($w) => isset($da[(int) $w[0]])));
            $bg[] = $f;
        }
    }
}

function sw_livemap_daten(bool $all, bool $gm) {
    $db = sw_lm_connect();
    if (!$db) {
        return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
    }
    $n = sw_lm_db_names();
    $players = [];
    $hidden = 0;
    $now = 0;
    foreach (sw_lm_rows($db, "SELECT guid, name, is_bot, map, zone, area, x, y, level, class, race, gender, hp, combat, dead, leader, guild, upd
        FROM {$n['char']}.sw_livemap WHERE upd >= UNIX_TIMESTAMP() - 15") as $r) {
        $now = max($now, (int) $r['upd']);
        $bot = (int) $r['is_bot'] === 1;
        $geist = (int) $r['is_bot'] === 2;   // Nachtspuk-Geist (Testsuite als Weltereignis): nur für Angemeldete, als Geist
        if ($geist && !$all) {
            continue;
        }
        if (!$gm && sw_lm_gm_insel((int) $r['map'], (float) $r['x'], (float) $r['y'])) {
            continue;   // GM-Insel: weder zeigen noch zählen
        }
        if (!$bot && !$geist && !$all) {
            $hidden++;
            continue;
        }
        $players[] = [
            'guid' => (int) $r['guid'], 'name' => $r['name'], 'bot' => $bot, 'geist' => $geist,
            'map' => (int) $r['map'], 'zone' => (int) $r['zone'], 'area' => (int) $r['area'],
            'x' => (float) $r['x'], 'y' => (float) $r['y'],
            'level' => (int) $r['level'], 'class' => (int) $r['class'], 'race' => (int) $r['race'],
            'gender' => (int) $r['gender'], 'hp' => (int) $r['hp'], 'combat' => (bool) $r['combat'],
            'dead' => (bool) $r['dead'], 'leader' => (int) $r['leader'], 'guild' => $r['guild'],
        ];
    }

    // Stadtbelagerungen (mod-sw-livemap); fehlt die Tabelle, bleibt die Liste leer
    $events = [];
    foreach (sw_lm_rows($db, "SELECT type, city, name, active, cinematic, remaining, attackers, defenders, attacker_bots, defender_bots
        FROM {$n['char']}.sw_livemap_events WHERE upd >= UNIX_TIMESTAMP() - 15") as $e) {
        $events[] = ['type' => $e['type'], 'city' => (int) $e['city'], 'name' => $e['name'], 'active' => (bool) $e['active'],
            'cinematic' => (bool) $e['cinematic'], 'remaining' => (int) $e['remaining'], 'attackers' => (int) $e['attackers'],
            'defenders' => (int) $e['defenders'], 'attackerBots' => (int) $e['attacker_bots'], 'defenderBots' => (int) $e['defender_bots']];
    }

    // Nemesis (mod-nemesis-system): letzte bekannte Position; das Opfer nennen wir nur Angemeldeten
    $nemeses = [];
    foreach (sw_lm_rows($db, "SELECT n.guid, n.creature_entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, n.map_id, n.zone_id,
            n.pos_x, n.pos_y, n.rank, n.affix_mask, n.last_seen_at, c.name AS target
        FROM {$n['char']}.character_nemesis n
        LEFT JOIN {$n['world']}.creature_template t ON t.entry = n.creature_entry
        LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = n.creature_entry AND l.locale = 'deDE'
        LEFT JOIN {$n['char']}.characters c ON c.guid = n.nemesis_target_guid") as $r) {
        $nemeses[] = ['id' => (int) $r['guid'], 'name' => (string) $r['name'], 'map' => (int) $r['map_id'],
            'zone' => (int) $r['zone_id'], 'x' => (float) $r['pos_x'], 'y' => (float) $r['pos_y'], 'rank' => (int) $r['rank'],
            'affixes' => sw_lm_affixes((int) $r['affix_mask']), 'seen' => (int) $r['last_seen_at'],
            'target' => $all ? (string) $r['target'] : ''];
    }
    $routes = sw_livemap_routes($db, $players);
    $transporte = sw_livemap_transporte($db);
    // SW-2: Bot-Systeme, die aus sind, erscheinen nicht auf der Karte
    $sys = fn(string $x) => !function_exists('sw_system_an') || sw_system_an($x);
    $karawanen = $sys('belagerung') ? sw_livemap_karawanen($db) : [];
    $lager = $all && $sys('lebensglut') ? sw_livemap_lager($db) : null;   // SW-400: Landstreicher-Lager nur für Angemeldete wie /lebensglut/
    $feed = sw_livemap_feed($db, $all);
    $server = sw_livemap_server($db);
    mysqli_close($db);
    $bg = [];
    sw_livemap_redis_stand($players, $transporte, $now, $bg);
    return ['now' => $now, 'players' => $players, 'hidden' => $hidden, 'events' => $events,
        'nemeses' => $nemeses, 'routes' => $routes, 'transporte' => $transporte, 'karawanen' => $karawanen, 'bg' => $bg, 'lager' => $lager, 'feed' => $feed, 'server' => $server, 'scope' => $all ? 'all' : 'bots', 'gm' => $gm];
}

/**
 * Laufende Reisen der Bots (Playerbots 0058 Navi, acore_characters.sw_navi_route): eine Zeile je reisendem Bot, alle 20 s
 * erneuert, am Ende gelöscht. Nur Zeilen jünger als 2 min und nur für Charaktere, die die Karte auch zeigt.
 * punkte = [[karte, x, y, art], …] ab der aktuellen Position; art g = zu Fuß, f = Flug, s = Schiff/Zeppelin, p = Portal-Ziel.
 * Fehlt die Tabelle (Navi nicht eingespielt), bleibt die Liste leer.
 */
function sw_livemap_routes($db, array $players): array {
    $n = sw_lm_db_names();
    $sichtbar = [];
    foreach ($players as $p) {
        if ($p['bot']) $sichtbar[$p['guid']] = true;
    }
    if (!$sichtbar) return [];
    $out = [];
    foreach (sw_lm_rows($db, "SELECT guid, grund, ziel_map, ziel_x, ziel_y, abschnitt, abschnitte, punkte, upd
        FROM {$n['char']}.sw_navi_route WHERE upd >= UNIX_TIMESTAMP() - 120") as $r) {
        $g = (int) $r['guid'];
        if (!isset($sichtbar[$g])) continue;
        $pk = json_decode((string) $r['punkte'], true);
        if (!is_array($pk) || count($pk) < 2) continue;
        $punkte = [];
        foreach ($pk as $q) {
            if (!is_array($q) || count($q) < 4) continue;
            $a = (string) $q[3];
            $punkte[] = [(int) $q[0], (int) $q[1], (int) $q[2], in_array($a, ['g', 'f', 's', 'p'], true) ? $a : 'g'];
        }
        $out[] = ['guid' => $g, 'grund' => (string) $r['grund'], 'ziel' => [(int) $r['ziel_map'], (int) $r['ziel_x'], (int) $r['ziel_y']],
            'abschnitt' => (int) $r['abschnitt'], 'abschnitte' => (int) $r['abschnitte'], 'punkte' => $punkte, 'upd' => (int) $r['upd']];
    }
    return $out;
}

/**
 * Schiffe, Zeppeline und Schildkröten in Echtzeit (SW-20): mod-sw-livemap schreibt alle 2 s jeden MotionTransport
 * nach sw_livemap_transport. Ohne Tabelle (Modul älter) bleibt die Liste leer.
 */
function sw_livemap_transporte($db): array {
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT guid, entry, map, x, y, o, moving, players, period, progress, upd
        FROM {$n['char']}.sw_livemap_transport WHERE upd >= UNIX_TIMESTAMP() - 15") as $r) {
        $out[] = ['guid' => (int) $r['guid'], 'entry' => (int) $r['entry'], 'map' => (int) $r['map'],
            'x' => round((float) $r['x'], 1), 'y' => round((float) $r['y'], 1), 'o' => round((float) $r['o'], 3),
            'faehrt' => (int) $r['moving'] === 1, 'an_bord' => (int) $r['players'],
            'periode' => (int) $r['period'], 'fortschritt' => (int) $r['progress'], 'upd' => (int) $r['upd']];
    }
    return $out;
}

/**
 * Karawanen der Fernhändler (SW-38, Playerbots 0070): der Server schreibt alle 4 s jede Karawane nach sw_karawane
 * (Händler, Fraktion, Ziel, Zustand, Lage, Söldner – „+“ = gefallen –, Mitreisende, Fracht). Ohne Tabelle leer.
 */
/** SW-400 Lebensglut, SW-563: Landstreicher-Lager. Ein Lager ist ein Lagerfeuer (gameobject Typ 8, Zauberfokus 4 – dieselben,
 * die der Server den Landstreichern als Treffpunkt gibt). Gezählt wird, wer dort sitzt (tagwerk „am Lagerfeuer“), wer
 * ausgeloggt schläft („schläft draußen“, letzte 48 h) und wer gerade zum nächsten Feuer zieht („zieht zum Lager“).
 * Wer weiter als 60 m vom nächsten Feuer schläft, bildet einen Schlafplatz unter freiem Himmel (40-m-Raster, feuer = false) –
 * Messung 7.12.: die meisten Landstreicher erreichen kein Feuer, sie schlafen 100–500 m davon entfernt.
 * Vorher zählten nur Sitzende – die Ebene war fast immer leer. 60 s zwischengespeichert, die Feuer eine Stunde. */
function sw_livemap_lager($db): array {
    $c = get_transient('sw_lm_lager');
    if (is_array($c)) return $c;
    $n = sw_lm_db_names();
    $out = [];
    try {
        $feuer = get_transient('sw_lm_feuer');
        if (!is_array($feuer)) {
            $feuer = [];
            foreach (sw_lm_rows($db, "SELECT g.map, g.position_x AS x, g.position_y AS y FROM {$n['world']}.gameobject g
                    JOIN {$n['world']}.gameobject_template t ON t.entry = g.id WHERE t.type = 8 AND t.Data0 = 4") as $r) {
                $feuer[(int) $r['map']][] = [round((float) $r['x'], 1), round((float) $r['y'], 1)];
            }
            set_transient('sw_lm_feuer', $feuer, 3600);
        }
        $lager = [];
        foreach (sw_lm_rows($db, "SELECT z.map, z.zone, z.x, z.y, z.tagwerk, c.name, c.online
                FROM {$n['char']}.sw_lg_zustand z JOIN {$n['char']}.characters c ON c.guid = z.guid
                WHERE z.lage >= 5 AND (
                    (c.online = 1 AND z.ts >= UNIX_TIMESTAMP() - 3600 AND z.tagwerk IN ('am Lagerfeuer', 'zieht zum Lager'))
                    OR (c.online = 0 AND z.ts >= UNIX_TIMESTAMP() - 172800 AND z.tagwerk LIKE 'schl%ft drau%en'))") as $r) {
            $map = (int) $r['map'];
            $art = $r['tagwerk'] === 'am Lagerfeuer' ? 'sitzt' : ($r['tagwerk'] === 'zieht zum Lager' ? 'unterwegs' : 'schlaeft');
            $x = (float) $r['x']; $y = (float) $r['y'];
            $best = null; $bestD = INF;
            foreach ($feuer[$map] ?? [] as $f) {
                $d = ($f[0] - $x) ** 2 + ($f[1] - $y) ** 2;
                if ($d < $bestD) { $bestD = $d; $best = $f; }
            }
            // sitzen: der Server zählt ≤ 20 m; schlafen nur am Feuer; ziehen: höchstens Lager.MaxEntfernung (600)
            $max = $art === 'unterwegs' ? 600 : ($art === 'sitzt' ? 40 : 60);
            $amFeuer = $best && $bestD <= $max * $max;
            if (!$amFeuer && $art !== 'schlaeft') continue;
            if ($amFeuer) { $k = $map . ':' . $best[0] . ':' . $best[1]; $px = $best[0]; $py = $best[1]; }
            else { $px = round($x / 40) * 40; $py = round($y / 40) * 40; $k = $map . ':s:' . $px . ':' . $py; }
            if (!isset($lager[$k])) $lager[$k] = ['map' => $map, 'zone' => 0, 'x' => $px, 'y' => $py, 'feuer' => $amFeuer, 'n' => 0,
                'sitzt' => 0, 'schlaeft' => 0, 'unterwegs' => 0, 'namen' => [], 'zu' => []];
            $l = &$lager[$k];
            $l['n']++; $l[$art]++;
            if ($art === 'unterwegs') { if (count($l['zu']) < 6) $l['zu'][] = (string) $r['name']; }
            else {
                if (count($l['namen']) < 6) $l['namen'][] = (string) $r['name'];
                $l['zone'] = (int) $r['zone'];
            }
            if (!$l['zone']) $l['zone'] = (int) $r['zone'];
            unset($l);
        }
        usort($lager, fn($a, $b) => [$b['feuer'], $b['sitzt'] + $b['schlaeft'], $b['n']] <=> [$a['feuer'], $a['sitzt'] + $a['schlaeft'], $a['n']]);
        $out = array_slice(array_values($lager), 0, 60);
    } catch (Throwable $e) {
        $out = [];   // Lebensglut (Playerbots 0100) noch nicht da
    }
    set_transient('sw_lm_lager', $out, 60);
    return $out;
}

function sw_livemap_karawanen($db): array {
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT guid, name, team, ziel, zustand, map, x, y, soeldner, gefallen, mitreisende, fracht, upd, haendler, wert
        FROM {$n['char']}.sw_karawane WHERE upd >= UNIX_TIMESTAMP() - 30") as $r) {
        $soeldner = [];
        foreach (array_filter(explode(',', (string) $r['soeldner'])) as $s) {
            $soeldner[] = ['name' => rtrim($s, '+'), 'gefallen' => substr($s, -1) === '+'];
        }
        $out[] = ['guid' => (int) $r['guid'], 'name' => (string) $r['name'], 'horde' => (int) $r['team'] === 1,
            'ziel' => (string) $r['ziel'], 'zustand' => (string) $r['zustand'], 'map' => (int) $r['map'],
            'x' => round((float) $r['x'], 1), 'y' => round((float) $r['y'], 1), 'soeldner' => $soeldner,
            'gefallen' => (int) $r['gefallen'], 'mitreisende' => array_values(array_filter(explode(',', (string) $r['mitreisende']))),
            'fracht' => (int) $r['fracht'], 'haendler' => max(1, (int) $r['haendler']), 'wert' => (int) $r['wert'], 'upd' => (int) $r['upd']];
    }
    return $out;
}

/**
 * Ereignis-Feed (lua_scripts/LivemapFeed.lua): die letzten 60 Einträge, Kreatur- und Questnamen deutsch.
 * Ereignisse mit echten Spielern (als Handelnde oder Opfer) nur für Angemeldete.
 */
function sw_livemap_feed($db, bool $all): array {
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT f.id, f.ts, f.type, f.guid, f.name, f.is_bot, f.class, f.level, f.map, f.zone, f.x, f.y,
            f.target_entry, f.target_guid, f.target_name, f.target_bot, f.value,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature, COALESCE(NULLIF(ql.Title, ''), qt.LogTitle) AS quest
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON f.type IN ('rare', 'boss', 'elite', 'death') AND ct.entry = f.target_entry
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        LEFT JOIN {$n['world']}.quest_template qt ON f.type = 'quest' AND qt.ID = f.target_entry
        LEFT JOIN {$n['world']}.quest_template_locale ql ON ql.ID = qt.ID AND ql.locale = 'deDE'
        WHERE f.ts >= UNIX_TIMESTAMP() - 86400 ORDER BY f.id DESC LIMIT 60") as $r) {
        if (!$all && (!$r['is_bot'] || ($r['target_guid'] && !$r['target_bot']))) {
            continue;
        }
        $target = $r['target_name'] !== '' ? $r['target_name'] : ($r['creature'] ?? $r['quest'] ?? '');
        $out[] = ['id' => (int) $r['id'], 'ts' => (int) $r['ts'], 'type' => $r['type'], 'guid' => (int) $r['guid'],
            'name' => $r['name'], 'bot' => (bool) $r['is_bot'], 'class' => (int) $r['class'], 'level' => (int) $r['level'],
            'map' => (int) $r['map'], 'zone' => (int) $r['zone'], 'x' => (float) $r['x'], 'y' => (float) $r['y'],
            'target' => (string) $target, 'targetGuid' => (int) $r['target_guid'], 'value' => (int) $r['value']];
    }
    return $out;
}

/** Realm, Start und Höchstzahl gleichzeitiger Spieler (acore_auth.uptime) */
function sw_livemap_server($db): ?array {
    $n = sw_lm_db_names();
    $r = sw_lm_rows($db, "SELECT u.starttime, u.maxplayers, r.name FROM {$n['auth']}.uptime u
        LEFT JOIN {$n['auth']}.realmlist r ON r.id = u.realmid WHERE u.realmid = 1 ORDER BY u.starttime DESC LIMIT 1");
    return $r ? ['realm' => (string) $r[0]['name'], 'started' => (int) $r[0]['starttime'], 'maxPlayers' => (int) $r[0]['maxplayers']] : null;
}

/** Rohwerte für den Gegenstands-Tooltip; die deutschen Texte baut die Karte (livemap.js) */
function sw_lm_item_raw(array $r): array {
    $stats = [];
    for ($i = 1; $i <= 10; $i++) {
        if ((int) $r["stat_value$i"] !== 0) {
            $stats[] = [(int) $r["stat_type$i"], (int) $r["stat_value$i"]];
        }
    }
    return ['inv' => (int) $r['InventoryType'], 'cls' => (int) $r['iclass'], 'sub' => (int) $r['subclass'],
        'armor' => (int) $r['armor'], 'dmg' => [(float) $r['dmg_min1'], (float) $r['dmg_max1']], 'delay' => (int) $r['delay'],
        'req' => (int) $r['RequiredLevel'], 'bond' => (int) $r['bonding'], 'stats' => $stats];
}

/** Bestenlisten und Gilden; ohne Anmeldung nur Bots. 60 s zwischengespeichert. */
function sw_livemap_top_rest(WP_REST_Request $req) {
    $all = is_user_logged_in();
    $key = 'sw_livemap_top_' . ($all ? 'all' : 'bots');
    $cached = get_transient($key);
    if (is_array($cached)) {
        return new WP_REST_Response($cached);
    }
    $db = sw_lm_connect();
    if (!$db) {
        return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
    }
    $n = sw_lm_db_names();
    $botOnly = $all ? '' : "AND UPPER(a.username) LIKE 'RNDBOT%'";
    $base = "SELECT c.guid, c.name, c.level, c.class, c.race, UPPER(a.username) LIKE 'RNDBOT%' AS is_bot, {V} AS v
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account {J}
        WHERE c.deleteInfos_Account IS NULL AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$' $botOnly ORDER BY v DESC, c.level DESC LIMIT 10";
    $lists = [
        'level' => strtr($base, ['{V}' => 'c.level * 1000000 + LEAST(c.xp, 999999)', '{J}' => '']),
        'playtime' => strtr($base, ['{V}' => 'c.totaltime', '{J}' => '']),
        'achievements' => strtr($base, ['{V}' => 'COALESCE(ach.n, 0)', '{J}' => "LEFT JOIN (SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_achievement GROUP BY guid) ach ON ach.guid = c.guid"]),
        'kills' => strtr($base, ['{V}' => 'c.totalKills', '{J}' => '']),
        'money' => strtr($base, ['{V}' => 'c.money', '{J}' => '']),
        'quests' => strtr($base, ['{V}' => 'COALESCE(q.n, 0)', '{J}' => "LEFT JOIN (SELECT guid, COUNT(*) AS n FROM {$n['char']}.character_queststatus_rewarded GROUP BY guid) q ON q.guid = c.guid"]),        // SW-30: zu Fuß gelaufene Meter (mod-sw-livemap)
        'walked' => strtr($base, ['{V}' => 'COALESCE(ls.fuss_m, 0)', '{J}' => "LEFT JOIN {$n['char']}.sw_laufstrecke ls ON ls.guid = c.guid"]),
    ];
    $out = ['scope' => $all ? 'all' : 'bots', 'lists' => []];
    foreach ($lists as $k => $sql) {
        $out['lists'][$k] = array_map(fn($r) => ['guid' => (int) $r['guid'], 'name' => $r['name'], 'level' => (int) $r['level'],
            'class' => (int) $r['class'], 'race' => (int) $r['race'], 'bot' => (bool) $r['is_bot'],
            'value' => $k === 'level' ? (int) $r['level'] : (int) $r['v']], sw_lm_rows($db, $sql));
    }
    $out['guilds'] = array_map(fn($r) => ['id' => (int) $r['guildid'], 'name' => $r['name'], 'members' => (int) $r['members'],
        'leader' => (string) $r['leader'], 'avgLevel' => (int) round((float) $r['avg_level'])],
        sw_lm_rows($db, "SELECT g.guildid, g.name, COUNT(m.guid) AS members, AVG(c.level) AS avg_level, l.name AS leader
            FROM {$n['char']}.guild g JOIN {$n['char']}.guild_member m ON m.guildid = g.guildid
            JOIN {$n['char']}.characters c ON c.guid = m.guid LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid
            GROUP BY g.guildid, g.name, l.name ORDER BY members DESC LIMIT 30"));
    $tot = sw_lm_rows($db, "SELECT COUNT(*) AS chars, SUM(UPPER(a.username) LIKE 'RNDBOT%') AS bots
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.deleteInfos_Account IS NULL
          AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$'");
    $out['totals'] = ['characters' => (int) ($tot[0]['chars'] ?? 0), 'bots' => (int) ($tot[0]['bots'] ?? 0)];
    // SW-30: unterwegs heute (zu Fuß, geritten) und die fleißigsten Läufer des Tages
    $heute = wp_date('Y-m-d');
    $tw = "FROM {$n['char']}.sw_laufstrecke_tag t JOIN {$n['char']}.characters c ON c.guid = t.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE t.tag = '$heute' AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$' $botOnly";
    $sum = sw_lm_rows($db, "SELECT SUM(t.fuss_m) AS f, SUM(t.reiten_m) AS r, COUNT(*) AS n $tw");
    $out['unterwegs'] = ['fuss' => (float) ($sum[0]['f'] ?? 0), 'reiten' => (float) ($sum[0]['r'] ?? 0), 'laeufer' => (int) ($sum[0]['n'] ?? 0),
        'top' => array_map(fn($r) => ['guid' => (int) $r['guid'], 'name' => $r['name'], 'class' => (int) $r['class'], 'bot' => (bool) $r['is_bot'],
            'fuss' => (float) $r['fuss_m']], sw_lm_rows($db, "SELECT c.guid, c.name, c.class, UPPER(a.username) LIKE 'RNDBOT%' AS is_bot, t.fuss_m $tw
            ORDER BY t.fuss_m DESC LIMIT 5"))];
    mysqli_close($db);
    set_transient($key, $out, 60);
    return new WP_REST_Response($out);
}

/** Profil eines Charakters; $private = true ergänzt Account und Gold (nur Dashboard/GM, hier nie). */
function sw_livemap_character($db, int $guid): ?array {
    $n = sw_lm_db_names();
    $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, c.online, c.totaltime, c.totalKills,
            c.totalHonorPoints, c.zone, c.map, c.logout_time, UPPER(a.username) LIKE 'RNDBOT%' AS is_bot
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid = $guid");
    if (!$c) {
        return null;
    }
    $c = $c[0];
    $out = [
        'guid' => (int) $c['guid'], 'name' => $c['name'], 'bot' => (bool) $c['is_bot'],
        'race' => (int) $c['race'], 'class' => (int) $c['class'], 'gender' => (int) $c['gender'], 'level' => (int) $c['level'],
        'online' => (bool) $c['online'], 'playtime' => (int) $c['totaltime'], 'kills' => (int) $c['totalKills'],
        'honor' => (int) $c['totalHonorPoints'], 'zone' => (int) $c['zone'], 'map' => (int) $c['map'],
        'lastLogout' => (int) $c['logout_time'],
    ];

    $g = sw_lm_rows($db, "SELECT g.name, r.rname FROM {$n['char']}.guild_member m JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        LEFT JOIN {$n['char']}.guild_rank r ON r.guildid = m.guildid AND r.rid = m.`rank` WHERE m.guid = $guid");
    $out['guild'] = $g ? ['name' => $g[0]['name'], 'rank' => (string) $g[0]['rname']] : null;

    $ach = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.character_achievement WHERE guid = $guid");
    $out['achievements'] = (int) ($ach[0]['n'] ?? 0);
    $q = sw_lm_rows($db, "SELECT (SELECT COUNT(*) FROM {$n['char']}.character_queststatus_rewarded WHERE guid = $guid) AS done,
        (SELECT COUNT(*) FROM {$n['char']}.character_queststatus WHERE guid = $guid) AS active");
    $out['questsDone'] = (int) ($q[0]['done'] ?? 0);
    $out['questsActive'] = (int) ($q[0]['active'] ?? 0);

    $ids = implode(',', array_keys(SW_LM_PROFESSIONS));
    $out['professions'] = array_map(fn($r) => ['name' => SW_LM_PROFESSIONS[(int) $r['skill']], 'value' => (int) $r['value'], 'max' => (int) $r['max']],
        sw_lm_rows($db, "SELECT skill, value, max FROM {$n['char']}.character_skills WHERE guid = $guid AND skill IN ($ids) ORDER BY value DESC"));

    $eq = sw_lm_rows($db, "SELECT ci.slot, ii.itemEntry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.ItemLevel,
            t.InventoryType, t.class AS iclass, t.subclass, t.armor, t.dmg_min1, t.dmg_max1, t.delay, t.RequiredLevel, t.bonding,
            t.stat_type1, t.stat_value1, t.stat_type2, t.stat_value2, t.stat_type3, t.stat_value3, t.stat_type4, t.stat_value4,
            t.stat_type5, t.stat_value5, t.stat_type6, t.stat_value6, t.stat_type7, t.stat_value7, t.stat_type8, t.stat_value8,
            t.stat_type9, t.stat_value9, t.stat_type10, t.stat_value10
        FROM {$n['char']}.character_inventory ci JOIN {$n['char']}.item_instance ii ON ii.guid = ci.item
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE ci.guid = $guid AND ci.bag = 0 AND ci.slot < 19 ORDER BY ci.slot");
    $sum = 0;
    $cnt = 0;
    $out['equipment'] = array_map(function ($r) use (&$sum, &$cnt) {
        $slot = (int) $r['slot'];
        if ($slot !== 3 && $slot !== 18) { // Hemd und Wappenrock zählen nicht
            $sum += (int) $r['ItemLevel'];
            $cnt++;
        }
        return ['slot' => SW_LM_SLOTS[$slot] ?? '', 'entry' => (int) $r['itemEntry'], 'name' => $r['name'],
            'quality' => (int) $r['Quality'], 'ilvl' => (int) $r['ItemLevel'], 't' => sw_lm_item_raw($r)];
    }, $eq);
    // Seite in der Wissensdatenbank je Gegenstand (nur vorhandene; Link im Tooltip – itemtip.js, livemap.js)
    if (function_exists('sw_wdb_item_urls')) {
        $wdb = sw_wdb_item_urls(array_column($out['equipment'], 'entry'));
        foreach ($out['equipment'] as &$it) $it['wdb'] = isset($wdb[$it['entry']]) ? wp_make_link_relative($wdb[$it['entry']]) : null;   // relativ: gilt für jeden Host
        unset($it);
    }
    $out['avgIlvl'] = $cnt ? round($sum / $cnt) : 0;

    $p = sw_lm_rows($db, "SELECT p.personality, t.prompt FROM {$n['char']}.mod_ollama_chat_personality p
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality_templates t ON t.`key` = p.personality WHERE p.guid = $guid");
    $out['personality'] = $p ? ['key' => $p[0]['personality'], 'text' => sw_lm_fix_text((string) $p[0]['prompt'])] : null;

    $ch = sw_lm_rows($db, "SELECT chapter, title, chapter_text, created_at,
            (SELECT COUNT(*) FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $guid) AS total
        FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $guid ORDER BY chapter DESC LIMIT 1");
    $out['chronicle'] = $ch ? ['chapter' => (int) $ch[0]['chapter'], 'title' => $ch[0]['title'],
        'text' => mb_strimwidth($ch[0]['chapter_text'], 0, 1400, ' …'), 'date' => $ch[0]['created_at'],
        'total' => (int) $ch[0]['total']] : null;

    $ne = sw_lm_rows($db, "SELECT COALESCE(NULLIF(l.Name, ''), t.name) AS name, n.rank, n.zone_id
        FROM {$n['char']}.character_nemesis n LEFT JOIN {$n['world']}.creature_template t ON t.entry = n.creature_entry
        LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = n.creature_entry AND l.locale = 'deDE'
        WHERE n.nemesis_target_guid = $guid");
    $out['nemeses'] = array_map(fn($r) => ['name' => (string) $r['name'], 'rank' => (int) $r['rank'], 'zone' => (int) $r['zone_id']], $ne);
    $out['strecke'] = sw_lm_strecke($db, [$guid])[$guid] ?? null;
    return $out;
}

function sw_livemap_char_rest(WP_REST_Request $req) {
    $db = sw_lm_connect();
    if (!$db) {
        return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
    }
    $c = sw_livemap_character($db, (int) $req['guid']);
    // Aussehen und sichtbare Ausrüstung für die 3D-Ansicht (sw-portal.php)
    if ($c && function_exists('sw_p_model_data')) {
        $c['model'] = sw_p_model_data($db, (int) $c['guid'], (int) $c['class']);
    }
    if ($c && !$c['bot']) {
        $g = sw_lm_eigene_glut($db, (int) $c['guid']);   // SW-417: nur der Spieler selbst
        if ($g) $c['glut'] = $g;
    }
    mysqli_close($db);
    if (!$c || (!$c['bot'] && !is_user_logged_in())) {
        return new WP_Error('sw_not_found', 'Unbekannter Charakter', ['status' => 404]);
    }
    $resp = new WP_REST_Response($c);
    $resp->header('Cache-Control', 'no-store');
    return $resp;
}

// ---------------------------------------------------------------- Laufstrecke (SW-30, mod-sw-livemap)
const SW_LM_SCHRITT_M = 0.75;   // Schrittlänge eines Schrittzählers (Entscheidung des Users 25.11.2026)

/** Strecke in Meter → „1.234 km“ bzw. „840 m“. */
function sw_lm_km(float $m, bool $einheit = true): string {
    if ($m < 1000) return number_format_i18n(round($m)) . ($einheit ? ' m' : '');
    $km = $m / 1000;
    return number_format_i18n($km, $km < 100 ? 1 : 0) . ($einheit ? ' km' : '');
}

/** Schritte aus Metern zu Fuß: „1,65 Mio.“ bzw. „12.345“. */
function sw_lm_schritte(float $m): string {
    $s = $m / SW_LM_SCHRITT_M;
    return $s >= 1e6 ? number_format_i18n($s / 1e6, 2) . ' Mio.' : number_format_i18n(round($s));
}

/** Seit wann gezählt wird (Unix-Zeit; 0 = Modul noch nicht gelaufen). */
function sw_lm_strecke_seit($db): int {
    $n = sw_lm_db_names();
    return (int) (sw_lm_rows($db, "SELECT v FROM {$n['char']}.sw_pfad_stand WHERE k = 'laufstrecke_seit'")[0]['v'] ?? 0);
}

/**
 * Laufstrecke je Charakter: Töpfe in Metern, heute, 14 Tage (zu Fuß), weiteste Tagesetappe, meistbelaufene Zone.
 * Fehlen die Tabellen (Modul älter), kommt ein leeres Feld zurück.
 */
function sw_lm_strecke($db, array $guids): array {
    $guids = array_values(array_filter(array_map('intval', $guids)));
    if (!$guids) return [];
    $n = sw_lm_db_names();
    $in = implode(',', $guids);
    $out = [];
    foreach (sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_laufstrecke WHERE guid IN ($in)") as $r) {
        $out[(int) $r['guid']] = ['fuss' => (float) $r['fuss_m'], 'reiten' => (float) $r['reiten_m'], 'schwimmen' => (float) $r['schwimmen_m'],
            'fliegen' => (float) $r['fliegen_m'], 'flug' => (float) $r['flug_m'], 'schiff' => (float) $r['schiff_m'], 'geist' => (float) $r['geist_m'],
            'seit' => (int) $r['seit'], 'heute' => 0.0, 'tage' => [], 'etappe' => null, 'zone' => 0];
    }
    if (!$out) return [];
    $heute = wp_date('Y-m-d');
    $von = wp_date('Y-m-d', time() - 13 * DAY_IN_SECONDS);
    foreach (sw_lm_rows($db, "SELECT guid, tag, fuss_m FROM {$n['char']}.sw_laufstrecke_tag WHERE guid IN ($in) AND tag >= '$von' ORDER BY tag") as $r) {
        $g = (int) $r['guid'];
        if (!isset($out[$g])) continue;
        $out[$g]['tage'][$r['tag']] = (float) $r['fuss_m'];
        if ($r['tag'] === $heute) $out[$g]['heute'] = (float) $r['fuss_m'];
    }
    foreach (sw_lm_rows($db, "SELECT t.guid, t.tag, t.fuss_m FROM {$n['char']}.sw_laufstrecke_tag t
            JOIN (SELECT guid, MAX(fuss_m) AS m FROM {$n['char']}.sw_laufstrecke_tag WHERE guid IN ($in) GROUP BY guid) x ON x.guid = t.guid AND x.m = t.fuss_m
            WHERE t.guid IN ($in) AND t.fuss_m > 0") as $r) {
        $out[(int) $r['guid']]['etappe'] = [(string) $r['tag'], (float) $r['fuss_m']];
    }
    foreach (sw_lm_rows($db, "SELECT g.guid, g.zone FROM {$n['char']}.sw_laufstrecke_gebiet g
            JOIN (SELECT guid, MAX(fuss_m) AS m FROM {$n['char']}.sw_laufstrecke_gebiet WHERE guid IN ($in) GROUP BY guid) x ON x.guid = g.guid AND x.m = g.fuss_m
            WHERE g.guid IN ($in)") as $r) {
        $out[(int) $r['guid']]['zone'] = (int) $r['zone'];
    }
    // 14 Tage lückenlos (für die Balken)
    foreach ($out as $g => $v) {
        $t = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = wp_date('Y-m-d', time() - $i * DAY_IN_SECONDS);
            $t[] = [$d, (float) ($v['tage'][$d] ?? 0)];
        }
        $out[$g]['tage'] = $t;
    }
    return $out;
}

// ---------------------------------------------------------------- Trampelpfade (SW-29, mod-sw-livemap)
// sw_pfad: Übergänge zwischen Nachbarzellen eines 8-yd-Gitters (dir 0: cx → cx+1, dir 1: cy → cy+1), zerfallen mit
// Halbwertszeit. Im Gleichgewicht ist n = Durchgänge je Woche × Halbwertszeit / ln 2 / 7.
const SW_PFAD_STUFEN = [3, 15, 60, 250];   // Durchgänge je Woche ab: Spur, Pfad, Weg, Straße
const SW_PFAD_KACHEL = 256;                // Zellen je Kachel der Zonenansicht (2048 yd)

function sw_pfad_stufen(): array {
    $o = get_option('sw_pfad_stufen');
    return is_array($o) && count($o) === 4 ? array_map('floatval', array_values($o)) : SW_PFAD_STUFEN;
}

/** Teiler n → Durchgänge je Woche (Option sw_pfad_hwz muss zu SwLivemap.Pfade.Halbwertszeit passen). */
function sw_pfad_woche(): float {
    return max(1.0, (float) get_option('sw_pfad_hwz', 14)) / M_LN2 / 7.0;
}

function sw_pfad_stufe(float $w, array $st): int {
    for ($i = 3; $i >= 0; $i--) if ($w >= $st[$i]) return $i + 1;
    return 0;
}

/**
 * Aus Gitterkanten Mittellinien machen: Zellgewicht = Durchgänge (halbe Summe der anliegenden Kanten), Laufrichtung aus
 * den Kanten (längs x oder längs y). Eine Zelle bleibt nur, wenn sie quer zur Laufrichtung die stärkste ist – so werden
 * dicht nebeneinander laufende Spuren ein Weg statt einer „Leiter“. Die übrigen Zellen werden mit ihren 8 Nachbarn
 * verbunden (schräg nur, wenn keine gerade Verbindung um die Ecke führt), das gibt Schrägen statt Treppen.
 * Rückgabe: [[ax, ay, bx, by, w], …] in Zellen.
 */
function sw_pfad_mittellinien(array $rows, float $wk, float $minW): array {
    $z = [];   // "x,y" => [längs x, längs y]
    foreach ($rows as $r) {
        $w = (float) $r['n'] / $wk;
        $x = (int) $r['x']; $y = (int) $r['y'];
        $d = (int) $r['dir'];
        $b = $d === 0 ? ($x + 1) . ',' . $y : $x . ',' . ($y + 1);
        foreach ([$x . ',' . $y, $b] as $c) {
            if (!isset($z[$c])) $z[$c] = [0.0, 0.0];
            $z[$c][$d] += $w / 2;
        }
    }
    $W = [];
    foreach ($z as $c => $v) $W[$c] = $v[0] + $v[1];
    $bleibt = [];
    foreach ($z as $c => $v) {
        if ($W[$c] < $minW) continue;
        [$x, $y] = array_map('intval', explode(',', $c));
        $quer = null;
        if ($v[0] > 2 * $v[1]) $quer = [[$x, $y - 1], [$x, $y + 1]];        // läuft längs x → Nachbarn in y vergleichen
        elseif ($v[1] > 2 * $v[0]) $quer = [[$x - 1, $y], [$x + 1, $y]];
        $ok = true;
        if ($quer) foreach ($quer as $q) {
            $nw = $W[$q[0] . ',' . $q[1]] ?? 0;
            if ($nw > $W[$c] || ($nw == $W[$c] && ($q[0] + $q[1]) < ($x + $y))) { $ok = false; break; }
        }
        if ($ok) $bleibt[$c] = [$x, $y];
    }
    // 2 × 2 belegte Zellen gäben ein Kästchen: die schwächste fällt weg
    foreach ($bleibt as $c => [$x, $y]) {
        $q = [$c, ($x + 1) . ',' . $y, $x . ',' . ($y + 1), ($x + 1) . ',' . ($y + 1)];
        if (!isset($bleibt[$q[1]], $bleibt[$q[2]], $bleibt[$q[3]])) continue;
        usort($q, fn($a, $b) => $W[$a] <=> $W[$b]);
        unset($bleibt[$q[0]]);
    }
    $k = [];
    foreach ($bleibt as $c => [$x, $y]) {
        foreach ([[1, 0], [0, 1]] as [$dx, $dy]) {
            $n = ($x + $dx) . ',' . ($y + $dy);
            if (isset($bleibt[$n])) $k[] = [$x, $y, $x + $dx, $y + $dy, min($W[$c], $W[$n])];
        }
        foreach ([[1, 1], [1, -1]] as [$dx, $dy]) {
            $n = ($x + $dx) . ',' . ($y + $dy);
            if (!isset($bleibt[$n])) continue;
            if (isset($bleibt[($x + $dx) . ',' . $y]) || isset($bleibt[$x . ',' . ($y + $dy)])) continue;   // geht schon um die Ecke
            $k[] = [$x, $y, $x + $dx, $y + $dy, min($W[$c], $W[$n])];
        }
    }
    return $k;
}

/**
 * Kanten zu langen Linien verketten – unabhängig von der Stufe, getrennt nur an Kreuzungen und Enden (Grad ≠ 2). Die Stufe
 * einer Linie ist der Median ihrer Kanten, so zerfällt ein Weg nicht in Stücke, wenn der Verkehr kurz schwankt.
 * Kurze lose Stummel (≤ 2 Kanten mit offenem Ende) fallen weg.
 * $k: [[ax, ay, bx, by, w], …] in Zellen → [[stufe, w, [x, y, x, y, …]], …] in Yards (Zellmitte).
 */
function sw_pfad_ketten(array $k, float $size, array $st, array $lage = []): array {
    $adj = [];
    foreach ($k as $i => $e) {
        $adj[$e[0] . ',' . $e[1]][] = $i;
        $adj[$e[2] . ',' . $e[3]][] = $i;
    }
    $used = [];
    $lauf = function (string $start, int $e) use (&$used, $adj, $k) {
        $pts = [$start];
        $ws = [];
        $cur = $start;
        while (true) {
            $used[$e] = true;
            $ws[] = $k[$e][4];
            $a = $k[$e][0] . ',' . $k[$e][1];
            $nx = $a === $cur ? $k[$e][2] . ',' . $k[$e][3] : $a;
            $pts[] = $nx;
            if (count($adj[$nx]) !== 2) break;
            $weiter = null;
            foreach ($adj[$nx] as $f) if (empty($used[$f])) { $weiter = $f; break; }
            if ($weiter === null) break;
            $cur = $nx;
            $e = $weiter;
        }
        sort($ws);
        return [$pts, $ws[intdiv(count($ws), 2)], count($ws)];
    };
    $ketten = [];
    foreach ($adj as $node => $es) {
        if (count($es) === 2) continue;
        foreach ($es as $e) if (empty($used[$e])) $ketten[] = $lauf((string) $node, $e);
    }
    foreach ($k as $e => $_) if (empty($used[$e])) $ketten[] = $lauf($k[$e][0] . ',' . $k[$e][1], $e);   // Ringe
    $out = [];
    foreach ($ketten as [$pts, $w, $n]) {
        $offen = count($adj[$pts[0]]) === 1 || count($adj[end($pts)]) === 1;
        if ($n <= 2 && $offen) continue;
        $s = sw_pfad_stufe($w, $st);
        if (!$s) continue;
        // Punkte: Anfang und Ende in der Zellmitte (dort treffen sich Abzweige), dazwischen die echten Kreuzungspunkte
        $c = array_map(fn($p) => array_map('intval', explode(',', $p)), $pts);
        $xy = [[($c[0][0] + 0.5) * $size, ($c[0][1] + 0.5) * $size]];
        for ($i = 1; $i < count($c); $i++) {
            [$ax, $ay] = $c[$i - 1];
            [$bx, $by] = $c[$i];
            if ($ay === $by) {         // waagrecht: Grenze bei x = max, Lage in y
                $x = min($ax, $bx);
                $o = $lage[$x . ',' . $ay . ',0'] ?? 0.5;
                $xy[] = [($x + 1) * $size, ($ay + $o) * $size];
            } elseif ($ax === $bx) {   // senkrecht
                $y = min($ay, $by);
                $o = $lage[$ax . ',' . $y . ',1'] ?? 0.5;
                $xy[] = [($ax + $o) * $size, ($y + 1) * $size];
            } else {                   // schräg: gemeinsame Ecke
                $xy[] = [max($ax, $bx) * $size, max($ay, $by) * $size];
            }
        }
        $e = end($c);
        $xy[] = [($e[0] + 0.5) * $size, ($e[1] + 0.5) * $size];
        $xy = sw_pfad_vereinfachen($xy, $size * 0.3);
        $flach = [];
        foreach ($xy as $q) { $flach[] = (int) round($q[0]); $flach[] = (int) round($q[1]); }
        $out[] = [$s, round($w, 1), $flach];
    }
    return $out;
}

/** Douglas-Peucker. */
function sw_pfad_vereinfachen(array $p, float $tol): array {
    $n = count($p);
    if ($n < 3) return $p;
    $keep = array_fill(0, $n, false);
    $keep[0] = $keep[$n - 1] = true;
    $stack = [[0, $n - 1]];
    while ($stack) {
        [$a, $b] = array_pop($stack);
        $ax = $p[$a][0]; $ay = $p[$a][1]; $dx = $p[$b][0] - $ax; $dy = $p[$b][1] - $ay;
        $len = sqrt($dx * $dx + $dy * $dy) ?: 1e-9;
        $best = -1; $bd = $tol;
        for ($i = $a + 1; $i < $b; $i++) {
            $d = abs($dy * ($p[$i][0] - $ax) - $dx * ($p[$i][1] - $ay)) / $len;
            if ($d > $bd) { $bd = $d; $best = $i; }
        }
        if ($best >= 0) { $keep[$best] = true; $stack[] = [$a, $best]; $stack[] = [$best, $b]; }
    }
    $o = [];
    foreach ($p as $i => $q) if ($keep[$i]) $o[] = $q;
    return $o;
}

/**
 * REST sw/v1/livemap/pfade?map=0&lod=k – ganze Karte im 16-yd-Raster (ab Pfad), auf allen Zoomstufen;
 * …&lod=z&tx=…&ty=… – eine Kachel (2048 yd), ab Spur; die Zonenansicht nimmt daraus nur die Spuren. 15 min zwischengespeichert.
 */
function sw_livemap_pfade_rest(WP_REST_Request $req) {
    $map = (int) $req['map'];
    if (!in_array($map, [0, 1, 530, 571], true)) return new WP_Error('sw_map', 'Unbekannte Karte', ['status' => 400]);
    $lod = $req['lod'] === 'z' ? 'z' : 'k';
    $tx = (int) $req['tx'];
    $ty = (int) $req['ty'];
    $key = 'sw_pfad2_' . $map . '_' . $lod . ($lod === 'z' ? '_' . $tx . '_' . $ty : '');
    $out = get_transient($key);
    if (!is_array($out)) {
        $db = sw_lm_connect();
        if (!$db) return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
        $n = sw_lm_db_names();
        $st = sw_pfad_stufen();
        $wk = sw_pfad_woche();
        // Blöcke zusammenfassen (Kontinent 4 × 4 Zellen = 32 yd, Zone 2 × 2 = 16 yd): nur Kanten, die eine Blockgrenze
        // überschreiten, zählen (Summe = Durchgänge). Das glättet die Linien und legt dicht nebeneinander laufende Spuren
        // zu einem Weg zusammen.
        // Beide Detailstufen im selben 16-yd-Raster: dieselben Linien auf jeder Zoomstufe (sonst springen sie beim Wechsel)
        $blk = 2;
        $size = 8.0 * $blk;
        $min = ($lod === 'k' ? $st[1] : $st[0]) * $wk;
        $wo = "map = $map";
        if ($lod === 'z') {
            $x0 = $tx * SW_PFAD_KACHEL; $x1 = $x0 + SW_PFAD_KACHEL - 1;
            $y0 = $ty * SW_PFAD_KACHEL; $y1 = $y0 + SW_PFAD_KACHEL - 1;
            $wo .= " AND cx BETWEEN $x0 AND $x1 AND cy BETWEEN $y0 AND $y1";
        }
        $m = $blk - 1;
        // o: mittlerer Kreuzungspunkt auf der Blockgrenze (0 … 1), gewichtet mit den Durchgängen
        $rows = sw_lm_rows($db, "SELECT FLOOR(cx / $blk) AS x, FLOOR(cy / $blk) AS y, dir, SUM(n) AS n,
                SUM(n * (IF(dir = 0, cy & $m, cx & $m) + o)) / SUM(n) / $blk AS o FROM {$n['char']}.sw_pfad
            WHERE $wo AND ((dir = 0 AND (cx & $m) = $m) OR (dir = 1 AND (cy & $m) = $m)) GROUP BY x, y, dir HAVING n >= $min");
        mysqli_close($db);
        $lage = [];
        foreach ($rows as $r) $lage[$r['x'] . ',' . $r['y'] . ',' . $r['dir']] = (float) $r['o'];
        $k = sw_pfad_mittellinien($rows, $wk, $min / $wk);
        $linien = sw_pfad_ketten($k, $size, $st, $lage);
        // SW-427: ganze Karte als bereinigtes, begradigtes Wegenetz mit Biom (sw-pfad-netz.php); Kacheln liefern nur Spuren
        if ($lod === 'k' && function_exists('sw_pfad_netz')) $linien = sw_pfad_netz($linien, $map, $st);
        $out = ['map' => $map, 'lod' => $lod, 'stufen' => $st, 'linien' => $linien, 't' => time()];
        set_transient($key, $out, 15 * MINUTE_IN_SECONDS);
    }
    $resp = new WP_REST_Response($out);
    $resp->header('Cache-Control', 'public, max-age=120');
    return $resp;
}

/**
 * SW-612: Wegstücke des Navi-Netzes, an denen Bots hängen bleiben oder viel länger brauchen als geschätzt (Navi-Gedächtnis
 * SW-611, acore_characters.sw_navi_kante, Patch Playerbots 0153). Zerfall wie im Navi (Halbwertszeit 14 Tage, muss zu
 * Playerbots.Sw.Navi.Lernen.Halbwertszeit passen). Antwort: kanten = [[x1, y1, x2, y2, Durchgänge, Hänger, Zeit/Schätzung]].
 * Ohne Tabelle (Welt noch nicht neu gebaut) bleibt die Liste leer.
 */
function sw_livemap_navi_brand_rest(WP_REST_Request $req) {
    $map = (int) $req['map'];
    if (!in_array($map, [0, 1, 530, 571], true)) return new WP_Error('sw_map', 'Unbekannte Karte', ['status' => 400]);
    $key = 'sw_navi_brand_' . $map;
    $out = get_transient($key);
    if (!is_array($out)) {
        $db = sw_lm_connect();
        if (!$db) return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
        $n = sw_lm_db_names();
        $z = 'POW(0.5, GREATEST(0, UNIX_TIMESTAMP() - stand) / ' . (14 * 86400) . ')';
        $rows = sw_lm_rows($db, "SELECT x1, y1, x2, y2, versuche * $z AS v, haenger * $z AS h, ist_sek, soll_sek
            FROM {$n['char']}.sw_navi_kante WHERE map = $map
            HAVING h >= 1 OR (v >= 3 AND soll_sek > 1 AND ist_sek / soll_sek >= 2) ORDER BY h DESC LIMIT 2000");
        mysqli_close($db);
        $kanten = [];
        foreach ($rows as $r) {
            $soll = (float) $r['soll_sek'];
            $kanten[] = [(int) $r['x1'], (int) $r['y1'], (int) $r['x2'], (int) $r['y2'], round((float) $r['v'], 1),
                round((float) $r['h'], 1), $soll > 1 ? round((float) $r['ist_sek'] / $soll, 2) : 0];
        }
        $out = ['map' => $map, 'kanten' => $kanten, 't' => time()];
        set_transient($key, $out, 5 * MINUTE_IN_SECONDS);
    }
    return $out;
}

function sw_karte_src(array $extra = []): string {
    $args = array_filter(array_merge([
        'data' => rest_url('sw/v1/livemap'),
        // Stand der Karten-App (dienste/livemap/app): bei Änderungen an index.html/livemap.js erhöhen – sonst hält der Browser
        // die alte index.html (Caddy liefert sie ohne Cache-Vorgabe, der Browser schätzt die Frische selbst)
        'v' => '20261212sr',
        // SW-688: Live-Positionen jede Sekunde aus Redis; Gäste holen den vollen Stand über den Schnellweg ohne WordPress
        'pos' => function_exists('sw_karte_pos_url') ? sw_karte_pos_url() : null,
        'voll' => !is_user_logged_in() && function_exists('sw_takt_url') && strpos(sw_takt_url('karte'), 'sw-takt.php') !== false
            ? sw_takt_url('karte') : null,
        // Zeitalter-Vorschau der Website (?sw_za=tbc|wotlk) an die Karte weiterreichen – nur Optik
        'za' => isset($_GET['sw_za']) && in_array($_GET['sw_za'], ['classic', 'tbc', 'wotlk'], true) ? $_GET['sw_za'] : null,
        'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : null,
        // ?charakter=<Name> (nicht ?name=, das ist in WordPress der Seiten-Slug)
        'name' => isset($_GET['charakter']) ? sanitize_text_field(wp_unslash($_GET['charakter'])) : null,
        // ?stadt=<CityId> (Link aus dem Belagerungsalarm): Karte zeigt gleich diese Hauptstadt
        'stadt' => isset($_GET['stadt']) ? (string) (int) $_GET['stadt'] : null,
        // ?ort=map,x,y,Beschriftung (z. B. Kopfgeldbrett): Karte springt dorthin und markiert den Ort
        'ort' => isset($_GET['ort']) && preg_match('/^\d{1,4},-?[\d.]{1,12},-?[\d.]{1,12}(,[^<>"]{0,60})?$/u', $o = sanitize_text_field(wp_unslash($_GET['ort']))) ? $o : null,
    ], $extra), fn($v) => $v !== null && $v !== ''); // "0" (Östliche Königreiche) muss bleiben
    return add_query_arg(array_map('rawurlencode', $args), home_url('/karte-app/'));
}

// Die Karte als eingebettete App (Caddy liefert /karte-app/ und /kacheln/ aus)
add_shortcode('sw_karte', function () {
    return '<iframe class="sw-karte" src="' . esc_url(sw_karte_src()) . '" title="Weltkarte" allow="clipboard-write"></iframe>';
});

// Kleine Live-Karte ohne Bedienelemente; ein Klick öffnet /karte/
add_shortcode('sw_karte_mini', function ($atts) {
    $a = shortcode_atts(['karte' => '0', 'hoehe' => '320'], $atts);
    $src = sw_karte_src(['embed' => '1', 'map' => (string) (int) $a['karte'], 'open' => home_url('/karte/')]);
    return '<iframe class="sw-karte-mini" src="' . esc_url($src) . '" title="Live-Karte" loading="lazy" style="height:'
        . (int) $a['hoehe'] . 'px"></iframe>';
});

/** Epoche der Welt aus der Phase: Höchststufe bis 60 Classic, bis 70 Burning Crusade, sonst Wrath of the Lich King. */
function sw_lm_epoche(): int {
    if (function_exists('sw_wdb_epoche')) return sw_wdb_epoche();
    $cap = function_exists('sw_erw_aktuell') && function_exists('sw_wg_cap') ? (int) sw_wg_cap(sw_erw_aktuell()) : 60;
    return $cap <= 60 ? 0 : ($cap <= 70 ? 1 : 2);
}

// ---------------------------------------------------------------- Bot-Fenster: was denkt der Bot, was hat er vor (Wunsch des Users 30.11.)
// Fakten aus der Datenbank (Wesen = Persönlichkeit aus mod-ollama-chat, Reiseziel aus Playerbots-Navi, letzte Erlebnisse aus dem
// Karten-Feed, Bekannte aus mod-pbc) und auf Wunsch ein kurzer innerer Gedanke von der KI. Nur für Bots, nie für echte Spieler.
const SW_LM_GEDANKE_TTL = 600;   // ein Gedanke gilt 10 Minuten je Bot
const SW_LM_GEDANKE_TAG = 500;   // Kostenbremse: höchstens so viele neue Gedanken am Tag (danach nur Fakten)

function sw_lm_bot_area(int $id): string {
    return $id > 0 && function_exists('sw_p_area') ? sw_p_area($id) : '';
}

function sw_lm_bot_vorhaben(array $r): string {
    $ziel = '';
    if (function_exists('sw_z_zonen') && function_exists('sw_z_zone_at')) {
        $zonen = sw_z_zonen();
        $i = sw_z_zone_at($zonen, (int) $r['ziel_map'], (float) $r['ziel_x'], (float) $r['ziel_y']);
        if ($i !== null) $ziel = (string) $zonen[$i]['name'];
    }
    $nach = $ziel !== '' ? ' nach ' . $ziel : '';
    switch ((string) $r['grund']) {
        case 'Stadt': return 'will in die Stadt' . ($ziel !== '' ? ' – ' . $ziel : '');
        case 'Bahnhof': return 'geht zur Tiefenbahn' . ($ziel !== '' ? ' in ' . $ziel : '');
        case 'Tiefenbahn': return 'fährt mit der Tiefenbahn' . $nach;
        case 'Teleport': return 'reist gleich per Teleport' . $nach;
        default: return 'ist unterwegs' . $nach;
    }
}

/**
 * SW-408/417 Glut für Karte und Steckbrief: Wert, Richtung und Grund aus einer Zeile von sw_lg_zustand (Bots, mit Lage)
 * oder sw_lg_spieler (echte Spieler). Steigend: in den letzten 15 min gegessen/getrunken oder geschlafen, sonst brennt sie ab.
 */
function sw_lm_glut(array $z): array {
    $jetzt = time();
    $mahl = (int) $z['letzte_mahlzeit'];
    $schlaf = (int) $z['letzter_schlaf'];
    $glut = ['wert' => (int) round((float) $z['glut']), 'trend' => -1, 'grund' => 'brennt langsam ab'];
    if (isset($z['lage'])) {
        $lage = (int) $z['lage'];
        $glut['lage'] = $lage;
        if (defined('SW_LG_LAGEN') && isset(SW_LG_LAGEN[$lage])) {
            [$glut['lage_name'], $glut['lage_farbe']] = SW_LG_LAGEN[$lage];
        }
    }
    if ($schlaf && $jetzt - $schlaf < 900 && $schlaf >= $mahl) {
        $glut['trend'] = 1;
        $glut['grund'] = 'hat geschlafen';   // draußen nur halbe Erholung – „ausgeschlafen“ wäre zu viel gesagt
        $glut['seit'] = $schlaf;
    } elseif ($mahl && $jetzt - $mahl < 900) {
        $glut['trend'] = 1;
        $glut['grund'] = 'hat gerade gegessen';
        $glut['seit'] = $mahl;
    } elseif ($glut['wert'] < 20) {
        $glut['grund'] = 'hungrig und müde';
    }
    return $glut;
}

/**
 * SW-417: Glut eines echten Spielers – nur für den Spieler selbst (Website-Konto = Spielkonto wie sw_apps_game_account).
 * Null, wenn nicht angemeldet, fremder Charakter oder keine Spieler-Glut (Patch 0103) vorhanden.
 */
function sw_lm_eigene_glut($db, int $guid): ?array {
    if (!is_user_logged_in()) return null;
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, strtoupper((string) wp_get_current_user()->user_login));
    $r = sw_lm_rows($db, "SELECT s.glut, s.letzte_mahlzeit, s.letzter_schlaf FROM {$n['char']}.sw_lg_spieler s
        JOIN {$n['char']}.characters c ON c.guid = s.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE s.guid = $guid AND a.username = '$login' AND a.username NOT LIKE 'RNDBOT%'")[0] ?? null;
    if (!$r) return null;
    $g = sw_lm_glut($r);
    $g['bonus'] = $g['wert'] >= 75 ? '+5 % Erfahrung' : 'Bonus ab 75';
    return $g;
}

function sw_livemap_bot_info($db, int $guid): ?array {
    $n = sw_lm_db_names();
    $r = sw_lm_rows($db, "SELECT l.name, l.level, l.class, l.race, l.gender, l.zone, l.area, l.hp, l.combat, l.dead, l.guild, p.personality
        FROM {$n['char']}.sw_livemap l LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = l.guid
        WHERE l.guid = $guid AND l.is_bot = 1");
    if (!$r) return null;
    $r = $r[0];
    $out = ['guid' => $guid, 'name' => (string) $r['name']];
    if (!empty($r['personality']) && function_exists('sw_sb_wesen')) {
        $w = sw_sb_wesen(['name' => $r['name'], 'gender' => $r['gender'], 'personality' => $r['personality']]);
        if ($w !== '') $out['wesen'] = $w;
    }
    $nv = sw_lm_rows($db, "SELECT grund, ziel_map, ziel_x, ziel_y FROM {$n['char']}.sw_navi_route WHERE guid = $guid");
    if ($nv) $out['vorhaben'] = sw_lm_bot_vorhaben($nv[0]);
    $erl = [];
    foreach (sw_lm_rows($db, "SELECT f.ts, f.type, f.zone, f.value, f.target_name, COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature
            FROM {$n['char']}.sw_livemap_feed f
            LEFT JOIN {$n['world']}.creature_template ct ON f.type IN ('rare', 'boss', 'elite', 'death', 'defeat') AND ct.entry = f.target_entry
            LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
            WHERE f.guid = $guid AND f.ts >= UNIX_TIMESTAMP() - 2 * 86400 ORDER BY f.id DESC LIMIT 6") as $e) {
        $t = function_exists('sw_z_erlebnis') ? sw_z_erlebnis($e) : '';
        if ($t !== '' && !in_array($t, array_column($erl, 'text'), true)) $erl[] = ['ts' => (int) $e['ts'], 'text' => $t];
        if (count($erl) >= 3) break;
    }
    if ($erl) $out['erlebt'] = $erl;
    $bek = [];
    foreach (sw_lm_rows($db, "SELECT IF(b.bot_a = $guid, b.bot_b, b.bot_a) AS ander, b.rival, b.grund, c.name
            FROM {$n['char']}.mod_pbc_bot_bonds b JOIN {$n['char']}.characters c ON c.guid = IF(b.bot_a = $guid, b.bot_b, b.bot_a)
            WHERE (b.bot_a = $guid OR b.bot_b = $guid) ORDER BY b.score DESC, b.last_contact DESC LIMIT 3") as $b) {
        $grund = trim((string) preg_replace('/;.*$/u', '', (string) $b['grund']));
        $bek[] = ['name' => (string) $b['name'], 'rivale' => (bool) $b['rival'], 'grund' => $grund];
    }
    if ($bek) $out['bekannte'] = $bek;
    // SW-408 Lebensglut im Bot-Fenster: Glut-Balken mit Richtung – nur für Angemeldete wie /lebensglut/ und die Lager.
    if (is_user_logged_in() && (!function_exists('sw_system_an') || sw_system_an('lebensglut'))) {
        $lg = sw_lm_rows($db, "SELECT glut, lage, letzte_mahlzeit, letzter_schlaf, ts FROM {$n['char']}.sw_lg_zustand WHERE guid = $guid");
        if ($lg) $out['glut'] = sw_lm_glut($lg[0]);
    }
    // SW-474 Seelenfaden: Stimmung, Wesen, Ziele, Absicht des Willens und was ihn bewegt hat (features/seelenfaden.php)
    if (function_exists('sw_sf_seele') && function_exists('sw_sw_on') && sw_sw_on('seelenfaden')) {
        $seele = sw_sf_seele($db, $guid, (int) $r['gender'], is_user_logged_in());
        if ($seele) $out['seele'] = $seele;
    }
    // Für den Gedanken (nicht an den Browser): Lage in Worten
    $out['_lage'] = ['volk' => (string) (SW_P_RACE[(int) $r['race']] ?? ''), 'klasse' => (string) (SW_P_CLASS[(int) $r['class']][0] ?? ''),
        'stufe' => (int) $r['level'], 'geschlecht' => (int) $r['gender'] === 1 ? 'weiblich' : 'männlich',
        'ort' => sw_lm_bot_area((int) $r['area']) ?: sw_lm_bot_area((int) $r['zone']),
        'gebiet' => sw_lm_bot_area((int) $r['zone']), 'leben_prozent' => (int) $r['hp'], 'im_kampf' => (bool) $r['combat'],
        'tot' => (bool) $r['dead'], 'gilde' => (string) $r['guild']];
    return $out;
}

/** Kurzer innerer Gedanke von der KI (gecacht je Bot, Tageslimit). Null, wenn nicht möglich. */
function sw_livemap_bot_gedanke(array $info): ?array {
    $guid = (int) $info['guid'];
    $c = get_transient('sw_lm_ged_' . $guid);
    if (is_array($c)) return $c;
    if (!function_exists('sw_z_openrouter')) return null;
    $tagKey = 'sw_lm_ged_n_' . gmdate('Ymd');
    // SW-672: Sperre je Bot und Tageslimit atomar (Redis) – vorher konnten zwei Fenster/Doppelklicks beide durch
    if (sw_zaehler($tagKey) >= SW_LM_GEDANKE_TAG) return null;
    if (!sw_sperre('lm_ged_' . $guid, 30)) return null;   // läuft schon (zweites Fenster/Doppelklick)
    if (!sw_zaehler_reservieren($tagKey, SW_LM_GEDANKE_TAG, 2 * DAY_IN_SECONDS)) { sw_sperre_frei('lm_ged_' . $guid); return null; }
    $l = $info['_lage'];
    $fakten = array_filter([
        'name' => $info['name'], 'volk' => $l['volk'], 'klasse' => $l['klasse'], 'stufe' => $l['stufe'], 'geschlecht' => $l['geschlecht'],
        'ist_gerade_in' => trim($l['ort'] . ($l['gebiet'] && $l['gebiet'] !== $l['ort'] ? ', ' . $l['gebiet'] : '')),
        'zustand' => $l['tot'] ? 'ist gerade gestorben und als Geist unterwegs' : ($l['im_kampf'] ? 'kämpft gerade' : '') .
            ($l['leben_prozent'] < 35 && !$l['tot'] ? ($l['im_kampf'] ? ', ' : '') . 'ist schwer verletzt' : ''),
        'gilde' => $l['gilde'], 'wesen' => $info['wesen'] ?? '', 'vorhaben' => $info['vorhaben'] ?? '',
        'zuletzt_erlebt' => array_column($info['erlebt'] ?? [], 'text'),
        'bekannte' => array_map(fn($b) => $b['name'] . ($b['rivale'] ? ' (Rivale)' : '') . ': ' . $b['grund'], $info['bekannte'] ?? []),
    ] + (function_exists('sw_sf_gedanke_fakten') ? sw_sf_gedanke_fakten($info['seele'] ?? []) : []), fn($v) => $v !== '' && $v !== []);
    $system = 'Du bist eine Figur in der Welt von World of Warcraft und denkst gerade still vor dich hin. Schreibe deinen Gedanken in '
        . 'genau diesem Moment: ein einziger Satz, höchstens 18 Wörter, Ich-Form, Deutsch, im Ton deines Wesens. Greife ein, zwei der '
        . 'Fakten auf (Ort, Vorhaben, ein Erlebnis oder ein Bekannter) – aber erfinde nichts, was wie eine Tatsache klingt: keine neuen '
        . 'Namen, Orte, Gegner, Gegenstände oder Zahlen. Du bist jetzt in ist_gerade_in – nenne keinen anderen Ort als diesen oder '
        . 'das Ziel aus vorhaben, und nichts über Wetter oder Landschaft, das dort nicht passt. Gefühle, Wünsche und kleine Sorgen sind erlaubt; '
        . 'gibt es stimmung, tut_gerade oder lebensziel, passe den Gedanken dazu (Ton nach der Stimmung). Keine Erwähnung von Bots, '
        . 'Servern, Spielern, KI oder Technik, kein Emoji, keine Anführungszeichen. Antworte nur mit JSON {"gedanke": "..."}.';
    $model = function_exists('sw_z_env') ? sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash') : (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
    $j = sw_z_openrouter(['model' => $model, 'temperature' => 0.9, 'max_tokens' => 120, 'reasoning' => ['enabled' => false],
        'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => wp_json_encode($fakten, JSON_UNESCAPED_UNICODE)]]], 20);
    sw_sperre_frei('lm_ged_' . $guid);
    if (is_wp_error($j)) return null;
    $txt = trim((string) preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $g = json_decode($txt, true);
    $s = trim((string) preg_replace('/\s+/u', ' ', (string) (is_array($g) ? ($g['gedanke'] ?? '') : '')), " \t\"„“”'");
    if ($s === '' || mb_strlen($s) > 220 || preg_match('/\b(bot|ki|server|spieler|npc)\b/iu', $s)) return null;
    $out = ['text' => $s, 'ts' => time()];
    set_transient('sw_lm_ged_' . $guid, $out, SW_LM_GEDANKE_TTL);
    return $out;
}

function sw_livemap_bot_rest(WP_REST_Request $req) {
    $db = sw_lm_connect();
    if (!$db) {
        return new WP_Error('sw_db', 'Datenbank nicht erreichbar', ['status' => 503]);
    }
    $info = sw_livemap_bot_info($db, (int) $req['guid']);
    mysqli_close($db);
    if (!$info) {
        return new WP_Error('sw_not_found', 'Kein Bot', ['status' => 404]);
    }
    if ($req->get_param('gedanke')) {
        $g = sw_livemap_bot_gedanke($info);
        if ($g) $info['gedanke'] = $g;
    }
    unset($info['_lage']);
    $resp = new WP_REST_Response($info);
    $resp->header('Cache-Control', 'no-store');
    return $resp;
}
