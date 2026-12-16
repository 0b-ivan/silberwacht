<?php
/**
 * Schankraum – Handel: auf Verkaufsrufe im Handelskanal bieten (SW-824, Epic SW-698).
 *
 * User 13.12.: „möglichkeit mit einem Char ein angebot abzugeben – jedoch nur wenn man auch das gold dafür hat“,
 * „als klickbutton – bots sollen es auch können“, „man soll angebotsverlauf sehen können“. Entscheidungen: echter Kauf
 * per Post mit Nachnahme, Verlauf öffentlich am Angebot, Knopf im vollen Chat und im Website-Fenster.
 *
 * Ablauf:
 *   1. Takt (60 s) liest den Verlaufsstrom sw:schankraum:verlauf. Handelszeilen aus dem Spiel (Maske = Charakter) mit
 *      „WTS/Verkaufe … N× [Ware] …“ werden Angebote in acore_characters.sw_handel_angebot (2 Std. gültig).
 *   2. Spieler bieten über POST sw/v1/handel-gebot mit einem eigenen Charakter der Fraktion des Verkäufers – nur mit
 *      genug Gold. Bots bieten im selben Takt gelegentlich selbst (höchstens 3 je Angebot).
 *   3. Die Welt (mod-sw-schankraum, SwSchankraumHandel.cpp, Schalter SwSchankraum.Handel) arbeitet offene Gebote ab:
 *      Verkäufer nimmt an oder nennt ein Gegenangebot; Spieler bekommen die Ware per Post mit Nachnahme.
 *   4. GET sw/v1/handel-angebote?msgs=… liefert Angebote und Gebotsverlauf zu Chat-Nachrichten (öffentlich für alle
 *      Angemeldeten), GET sw/v1/handel-chars?angebot=… die eigenen Charaktere mit Gold.
 *
 * Schalter: Option sw_srhd_an = aus | vorschau (Vorgabe: nur wer Vorschau sieht) | an – „an“ schaltet nur der User.
 * Tabellen: sql/characters/2026-12-13-sw-handel.sql.
 */

if (!defined('ABSPATH')) exit;

const SW_SRHD_STROM = 'sw:schankraum:verlauf';
const SW_SRHD_GILT = 7200;          // s: so lange gilt ein Angebot
const SW_SRHD_BOT_GEBOTE = 3;       // höchstens so viele Bot-Gebote je Angebot
const SW_SRHD_BOT_CHANCE = 0.12;    // je Angebot und Minute

function sw_srhd_stand(): string {
    $s = (string) get_option('sw_srhd_an', 'vorschau');
    return in_array($s, ['aus', 'vorschau', 'an'], true) ? $s : 'vorschau';
}

/** Darf der aktuelle Nutzer bieten und den Verlauf sehen? */
function sw_srhd_sichtbar(): bool {
    $s = sw_srhd_stand();
    return $s === 'an' || ($s === 'vorschau' && function_exists('sw_sw_previewer') && sw_sw_previewer());
}

function sw_srhd_db() {
    return function_exists('sw_bp_db') ? sw_bp_db() : null;
}

/** Gibt es die Tabellen? Anlegen darf die Website sie nicht (nur SELECT/INSERT/UPDATE/DELETE in acore_characters) – das
 *  macht der Weltstart aus sql/characters/2026-12-13-sw-handel.sql. */
function sw_srhd_tabellen($db): bool {
    static $ok = null;
    if ($ok === null) {
        $n = sw_lm_db_names();
        $ok = (bool) sw_lm_rows($db, "SHOW TABLES FROM {$n['char']} LIKE 'sw_handel_gebot'");
    }
    return $ok;
}

function sw_srhd_geld(int $k): string {
    $s = [];
    if ($k >= 10000) $s[] = intdiv($k, 10000) . 'g';
    if ($k % 10000 >= 100) $s[] = intdiv($k % 10000, 100) . 's';
    if ($k % 100 || !$s) $s[] = ($k % 100) . 'k';
    return implode(' ', $s);
}

/** „2g 30s“, „23k“, „1,5g“ → Kupfer (0 = kein Preis). */
function sw_srhd_preis_aus(string $t): int {
    if (!preg_match_all('/(\d+(?:[.,]\d+)?)\s*(g|gold|s|silber|k|kupfer|c)\b/iu', $t, $m, PREG_SET_ORDER)) return 0;
    $k = 0;
    foreach ($m as $x) {
        $v = (float) str_replace(',', '.', $x[1]);
        $e = mb_strtolower($x[2])[0];
        $k += (int) round($v * ($e === 'g' ? 10000 : ($e === 's' ? 100 : 1)));
    }
    return $k;
}

/** Handelsruf zerlegen: ['art' => wts, 'anzahl', 'ware', 'stueck'] oder null. */
function sw_srhd_ruf(string $text): ?array {
    $t = trim(preg_replace('/\s+/u', ' ', $text));
    if (!preg_match('/^(wts|verkaufe?|biete|vk)\b/iu', $t)) return null;
    if (!preg_match('/(\d+)\s*[×x*]\s*\[([^\]]{2,64})\]/u', $t, $m) && !preg_match('/\[([^\]]{2,64})\]\s*[×x*]\s*(\d+)/u', $t, $m2)) {
        if (!preg_match('/\[([^\]]{2,64})\]/u', $t, $m1)) return null;
        $anzahl = 1; $ware = $m1[1];
    } elseif (!empty($m)) { $anzahl = (int) $m[1]; $ware = $m[2]; }
    else { $anzahl = (int) $m2[2]; $ware = $m2[1]; }
    if ($anzahl < 1 || $anzahl > 1000) return null;
    $rest = preg_replace('/\[[^\]]*\]/u', ' ', $t);
    $preis = sw_srhd_preis_aus($rest);
    $stueck = 0;
    if ($preis) $stueck = preg_match('/st(ü|ue)ck|stk|\bje\b|\bpro\b|\/\s*st|\bea\b|\beach\b/iu', $rest) ? $preis : (int) max(1, round($preis / $anzahl));
    return ['art' => 'wts', 'anzahl' => $anzahl, 'ware' => $ware, 'stueck' => $stueck];
}

// ---------------------------------------------------------------- Takt: Angebote einsammeln, Bots bieten
add_filter('cron_schedules', function ($s) {
    $s['sw_srhd_60'] = ['interval' => 60, 'display' => 'Schankraum-Handel (60 s)'];
    return $s;
});
add_action('init', function () {
    if (!wp_next_scheduled('sw_srhd_takt')) wp_schedule_event(time() + 50, 'sw_srhd_60', 'sw_srhd_takt');
});
add_action('sw_srhd_takt', function () {
    if (sw_srhd_stand() === 'aus') return;
    sw_srhd_einsammeln();
    sw_srhd_bots_bieten();
});

function sw_srhd_strom(): array {
    if (!function_exists('sw_atom_redis') || !($r = sw_atom_redis())) return [];
    try {
        $pre = $r->getOption(Redis::OPT_PREFIX);
        if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, '');
        try {
            $letzte = (string) get_option('sw_srhd_letzte', '');
            if ($letzte === '') {
                $e = $r->xRevRange(SW_SRHD_STROM, '+', '-', 1);
                update_option('sw_srhd_letzte', is_array($e) && $e ? (string) array_key_first($e) : '0-0', false);
                return [];
            }
            $x = $r->xRead([SW_SRHD_STROM => $letzte], 500);
        } finally {
            if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, $pre);
        }
    } catch (Throwable $e) {
        error_log('[sw-srhd] Redis: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ((array) ($x[SW_SRHD_STROM] ?? []) as $id => $f) $out[(string) $id] = (array) $f;
    if ($out) update_option('sw_srhd_letzte', (string) array_key_last($out), false);
    return $out;
}

/** Neue Handelsrufe aus dem Strom als Angebote ablegen. Gibt die Zahl neuer Angebote. */
function sw_srhd_einsammeln(): int {
    $neu = [];
    foreach (sw_srhd_strom() as $f) {
        if (mb_strtolower((string) ($f['kanalname'] ?? '')) !== 'handel') continue;
        $maske = trim((string) ($f['maske'] ?? ''));
        $msg = (string) ($f['nachricht'] ?? '');
        if ($maske === '' || !preg_match('/^[0-9A-Z]{26}$/', $msg)) continue;
        $r = sw_srhd_ruf((string) ($f['text'] ?? ''));
        if ($r) $neu[] = $r + ['msg' => $msg, 'name' => $maske, 'text' => (string) $f['text'], 'zeit' => (int) (((int) ($f['zeit'] ?? 0)) / 1000) ?: time()];
    }
    if (!$neu || !($db = sw_srhd_db())) return 0;
    if (!sw_srhd_tabellen($db)) { mysqli_close($db); return 0; }
    $n = sw_lm_db_names();
    $waren = function_exists('sw_srf_verweise') ? sw_srf_verweise(array_values(array_unique(array_column($neu, 'ware')))) : [];
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $bot_sql = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $zahl = 0;
    foreach ($neu as $a) {
        $entry = (int) ($waren[$a['ware']]['id'] ?? 0);
        if (!$entry) continue;
        // Nur Zufallsbots verkaufen über die Website – mit Spielern (und den Bots ihrer Konten) handelt man selbst
        $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE c.name = '" . mysqli_real_escape_string($db, $a['name']) . "' AND c.deleteDate IS NULL AND $bot_sql LIMIT 1")[0] ?? null;
        if (!$c) continue;
        $q = sprintf("INSERT IGNORE INTO {$n['char']}.sw_handel_angebot (msg, art, verkaeufer, verkaeufer_name, fraktion, entry, anzahl, rest, preis_stueck, text, zeit, bis)
            VALUES ('%s', 'wts', %d, '%s', %d, %d, %d, %d, %d, '%s', %d, %d)", $a['msg'], (int) $c['guid'], mysqli_real_escape_string($db, (string) $c['name']),
            in_array((int) $c['race'], $allianz, true) ? 0 : 1, $entry, $a['anzahl'], $a['anzahl'], $a['stueck'],
            mysqli_real_escape_string($db, mb_substr($a['text'], 0, 250)), $a['zeit'], $a['zeit'] + SW_SRHD_GILT);
        if (mysqli_query($db, $q) && mysqli_affected_rows($db) > 0) $zahl++;
    }
    // Alte Angebote schließen
    mysqli_query($db, "UPDATE {$n['char']}.sw_handel_angebot SET status = 'weg' WHERE status = 'offen' AND bis < UNIX_TIMESTAMP()");
    mysqli_close($db);
    return $zahl;
}

/** Schätzpreis eines Angebots in Kupfer für $anzahl Stück (Stückpreis aus dem Ruf, sonst Händlerpreis × 3). */
function sw_srhd_schaetzung($db, array $a, int $anzahl): int {
    $st = (int) $a['preis_stueck'];
    if (!$st) {
        $n = sw_lm_db_names();
        $t = sw_lm_rows($db, "SELECT SellPrice, BuyPrice FROM {$n['world']}.item_template WHERE entry = " . (int) $a['entry'])[0] ?? null;
        $st = $t ? max((int) $t['SellPrice'] * 3, intdiv((int) $t['BuyPrice'], 2), 1) : 1;
    }
    return $st * $anzahl;
}

/** Bots bieten gelegentlich auf offene Angebote ihrer Fraktion (höchstens SW_SRHD_BOT_GEBOTE je Angebot). */
function sw_srhd_bots_bieten(): int {
    if (!($db = sw_srhd_db())) return 0;
    if (!sw_srhd_tabellen($db)) { mysqli_close($db); return 0; }
    $n = sw_lm_db_names();
    $bot_sql = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $allianz = implode(',', array_map('intval', defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11]));
    $angebote = sw_lm_rows($db, "SELECT a.*, (SELECT COUNT(*) FROM {$n['char']}.sw_handel_gebot g WHERE g.angebot = a.id AND g.ist_bot = 1) AS botgebote,
            (SELECT COUNT(*) FROM {$n['char']}.sw_handel_gebot g WHERE g.angebot = a.id AND g.status = 'offen') AS offen
        FROM {$n['char']}.sw_handel_angebot a WHERE a.status = 'offen' AND a.bis > UNIX_TIMESTAMP() AND a.zeit > UNIX_TIMESTAMP() - 3600 LIMIT 50");
    $zahl = 0;
    foreach ($angebote as $a) {
        if ((int) $a['botgebote'] >= SW_SRHD_BOT_GEBOTE || (int) $a['offen'] > 0 || mt_rand() / mt_getrandmax() > SW_SRHD_BOT_CHANCE) continue;
        $anzahl = max(1, (int) round((int) $a['rest'] * (mt_rand(40, 100) / 100)));
        $preis = (int) round(sw_srhd_schaetzung($db, $a, $anzahl) * mt_rand(80, 105) / 100);
        $seite = (int) $a['fraktion'] === 0 ? 'IN' : 'NOT IN';
        $k = sw_lm_rows($db, "SELECT c.guid, c.name FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE c.online = 1 AND $bot_sql AND c.race $seite ($allianz) AND c.guid <> " . (int) $a['verkaeufer'] . "
              AND c.money >= " . ($preis * 5) . " ORDER BY RAND() LIMIT 1")[0] ?? null;
        if (!$k) continue;
        mysqli_query($db, sprintf("INSERT INTO {$n['char']}.sw_handel_gebot (angebot, kaeufer, kaeufer_name, ist_bot, wp, anzahl, preis, zeit)
            VALUES (%d, %d, '%s', 1, 0, %d, %d, UNIX_TIMESTAMP())", (int) $a['id'], (int) $k['guid'], mysqli_real_escape_string($db, (string) $k['name']), $anzahl, $preis));
        $zahl++;
    }
    mysqli_close($db);
    return $zahl;
}

// ---------------------------------------------------------------- REST
function sw_srhd_rest_ok(): bool {
    return function_exists('sw_sr_rest_leser') && sw_sr_rest_leser() && sw_srhd_sichtbar();
}

/** Angebote mit Verlauf zu Chat-Nachrichten. */
function sw_srhd_angebote(array $msgs): array {
    $msgs = array_values(array_filter($msgs, fn($m) => preg_match('/^[0-9A-Z]{26}$/', $m)));
    if (!$msgs || !($db = sw_srhd_db())) return [];
    if (!sw_srhd_tabellen($db)) { mysqli_close($db); return []; }
    $n = sw_lm_db_names();
    $liste = "'" . implode("','", $msgs) . "'";
    $aus = [];
    $ids = [];
    foreach (sw_lm_rows($db, "SELECT a.*, COALESCE(l.Name, t.name) AS ware, t.Quality AS q FROM {$n['char']}.sw_handel_angebot a
            LEFT JOIN {$n['world']}.item_template t ON t.entry = a.entry
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = a.entry AND l.locale = 'deDE'
            WHERE a.msg IN ($liste)") as $a) {
        $offen = $a['status'] === 'offen' && (int) $a['bis'] > time();
        $aus[$a['msg']] = ['id' => (int) $a['id'], 'ware' => (string) $a['ware'], 'entry' => (int) $a['entry'], 'q' => (int) $a['q'],
            'anzahl' => (int) $a['anzahl'], 'rest' => (int) $a['rest'], 'stueck' => (int) $a['preis_stueck'],
            'schaetzung' => sw_srhd_schaetzung($db, $a, 1), 'verkaeufer' => (string) $a['verkaeufer_name'],
            'fraktion' => (int) $a['fraktion'] === 0 ? 'Allianz' : 'Horde', 'status' => $offen ? 'offen' : ($a['status'] === 'offen' ? 'weg' : (string) $a['status']),
            'bis' => (int) $a['bis'], 'gebote' => []];
        $ids[(int) $a['id']] = $a['msg'];
    }
    if ($ids) {
        foreach (sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_handel_gebot WHERE angebot IN (" . implode(',', array_keys($ids)) . ") ORDER BY id") as $g) {
            $aus[$ids[(int) $g['angebot']]]['gebote'][] = ['name' => (string) $g['kaeufer_name'], 'bot' => (bool) $g['ist_bot'],
                'anzahl' => (int) $g['anzahl'], 'preis' => (int) $g['preis'], 'preis_text' => sw_srhd_geld((int) $g['preis']),
                'status' => (string) $g['status'], 'antwort' => (string) $g['antwort'], 'gegen' => (int) $g['gegen'],
                'gegen_text' => (int) $g['gegen'] ? sw_srhd_geld((int) $g['gegen']) : '', 'zeit' => (int) $g['zeit'],
                'eigen' => (int) $g['wp'] === get_current_user_id()];
        }
    }
    mysqli_close($db);
    return $aus;
}

/** Eigene Charaktere passend zum Angebot (Fraktion), mit Gold. */
function sw_srhd_chars(int $angebot): array {
    $uid = get_current_user_id();
    $eigen = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    if (!$eigen || !($db = sw_srhd_db())) return ['chars' => [], 'angebot' => null];
    $n = sw_lm_db_names();
    $a = sw_srhd_tabellen($db) ? (sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_handel_angebot WHERE id = $angebot")[0] ?? null) : null;
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    $out = [];
    $guids = implode(',', array_map('intval', array_keys($eigen)));
    foreach (sw_lm_rows($db, "SELECT guid, name, race, class, level, money, online FROM {$n['char']}.characters WHERE guid IN ($guids) ORDER BY level DESC, name") as $c) {
        $fr = in_array((int) $c['race'], $allianz, true) ? 0 : 1;
        if ($a && $fr !== (int) $a['fraktion']) continue;
        $out[] = ['guid' => (int) $c['guid'], 'name' => (string) $c['name'], 'stufe' => (int) $c['level'], 'gold' => (int) $c['money'],
            'gold_text' => sw_srhd_geld((int) $c['money']), 'online' => (bool) $c['online'],
            'klasse' => defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][0] ?? '') : ''];
    }
    $info = $a ? ['id' => (int) $a['id'], 'rest' => (int) $a['rest'], 'schaetzung' => sw_srhd_schaetzung($db, $a, 1),
        'stueck' => (int) $a['preis_stueck'], 'fraktion' => (int) $a['fraktion'] === 0 ? 'Allianz' : 'Horde'] : null;
    mysqli_close($db);
    return ['chars' => $out, 'angebot' => $info];
}

function sw_srhd_bieten(int $angebot, int $guid, int $anzahl, int $preis) {
    $uid = get_current_user_id();
    $eigen = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    if (!isset($eigen[$guid])) return new WP_Error('sw_srhd', 'Mit diesem Charakter kannst du nicht bieten.', ['status' => 403]);
    if ($preis < 1 || $anzahl < 1) return new WP_Error('sw_srhd', 'Bitte Menge und Preis angeben.', ['status' => 400]);
    $sperre = 'sw_srhd_b_' . $uid;
    if ((int) get_transient($sperre) >= 20) return new WP_Error('sw_srhd', 'Genug geboten für den Moment – bitte gleich wieder.', ['status' => 429]);
    if (!($db = sw_srhd_db()) || !sw_srhd_tabellen($db)) return new WP_Error('sw_srhd', 'Der Handel ist gerade nicht erreichbar.', ['status' => 503]);
    $n = sw_lm_db_names();
    $a = sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_handel_angebot WHERE id = $angebot")[0] ?? null;
    $c = sw_lm_rows($db, "SELECT guid, name, race, money FROM {$n['char']}.characters WHERE guid = $guid")[0] ?? null;
    $fehler = '';
    $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    if (!$a || $a['status'] !== 'offen' || (int) $a['bis'] < time()) $fehler = 'Dieses Angebot gilt nicht mehr.';
    elseif (!$c) $fehler = 'Charakter nicht gefunden.';
    elseif ((in_array((int) $c['race'], $allianz, true) ? 0 : 1) !== (int) $a['fraktion']) $fehler = 'Nur Charaktere der Fraktion des Verkäufers können bieten.';
    elseif ($anzahl > (int) $a['rest']) $fehler = 'So viele sind nicht mehr da (' . (int) $a['rest'] . ').';
    elseif ((int) $c['money'] < $preis) $fehler = $c['name'] . ' hat nur ' . sw_srhd_geld((int) $c['money']) . ' – für dieses Gebot reicht das Gold nicht.';
    elseif (sw_lm_rows($db, "SELECT id FROM {$n['char']}.sw_handel_gebot WHERE angebot = $angebot AND kaeufer = $guid AND status = 'offen'")) $fehler = 'Dein Gebot läuft noch.';
    if ($fehler !== '') { mysqli_close($db); return new WP_Error('sw_srhd', $fehler, ['status' => 400]); }
    mysqli_query($db, sprintf("INSERT INTO {$n['char']}.sw_handel_gebot (angebot, kaeufer, kaeufer_name, ist_bot, wp, anzahl, preis, zeit)
        VALUES (%d, %d, '%s', 0, %d, %d, %d, UNIX_TIMESTAMP())", $angebot, $guid, mysqli_real_escape_string($db, (string) $c['name']), $uid, $anzahl, $preis));
    $id = (int) mysqli_insert_id($db);
    mysqli_close($db);
    set_transient($sperre, (int) get_transient($sperre) + 1, HOUR_IN_SECONDS);
    return ['ok' => true, 'gebot' => $id];
}

// ---------------------------------------------------------------- SW-829: Gold verschenken
// User 13.12.: „noch zusätzlich gold an spieler oder bot spenden“. Im Namensmenü des Chats „Gold schenken“: eigener
// Charakter (Gold geprüft), Betrag, Gruß. Die Welt bucht ab und schickt einen Brief mit dem Gold (Zufallsbots: gleich verbucht).
// Schalter: Option sw_srsp_an = aus | vorschau (Vorgabe) | an. Tabelle sql/characters/2026-12-13-sw-spende.sql.
function sw_srsp_sichtbar(): bool {
    $s = (string) get_option('sw_srsp_an', 'vorschau');
    return $s === 'an' || ($s === 'vorschau' && function_exists('sw_sw_previewer') && sw_sw_previewer());
}

function sw_srsp_rest_ok(): bool {
    return function_exists('sw_sr_rest_leser') && sw_sr_rest_leser() && sw_srsp_sichtbar();
}

/** Empfänger: Charaktername, sonst der gewählte Held hinter einem Chat-Konto (u) bzw. einem Website-Spitznamen. */
function sw_srsp_empfaenger($db, string $name, string $u): ?array {
    $n = sw_lm_db_names();
    $name = trim($name);
    if ($name !== '' && preg_match('/^[\p{L}]{2,12}$/u', $name)) {
        $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.level, UPPER(a.username) LIKE 'RNDBOT%' AS bot FROM {$n['char']}.characters c
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.name = '" . mysqli_real_escape_string($db, $name) . "' AND c.deleteDate IS NULL LIMIT 1")[0] ?? null;
        if ($c) return $c;
    }
    $wp = 0;
    if ($u !== '' && function_exists('sw_sr_zuordnung')) $wp = (int) (sw_sr_zuordnung([$u])['chat'][$u] ?? 0);
    if (!$wp && $name !== '') {
        $q = get_users(['meta_key' => 'sw_tav_name', 'meta_value' => $name, 'number' => 1, 'fields' => 'ID']);
        $wp = (int) ($q[0] ?? 0);
    }
    if (!$wp || !function_exists('sw_bp_own_chars')) return null;
    $chars = sw_bp_own_chars($wp);
    $wahl = (int) get_user_meta($wp, 'sw_tav_held_wahl', true);
    $main = $chars[$wahl] ?? (reset($chars) ?: null);
    return $main ? ['guid' => (int) $main['guid'], 'name' => (string) $main['name'], 'race' => (int) $main['race'], 'level' => (int) $main['level'], 'bot' => 0] : null;
}

function sw_srsp_vorschau(string $name, string $u): array {
    $uid = get_current_user_id();
    if (!($db = sw_srhd_db())) return ['an' => null, 'chars' => []];
    $e = sw_srsp_empfaenger($db, $name, $u);
    $eigen = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    $chars = [];
    if ($eigen) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT guid, name, money, level FROM {$n['char']}.characters WHERE guid IN (" . implode(',', array_map('intval', array_keys($eigen))) . ") ORDER BY money DESC") as $c) {
            if ($e && (int) $c['guid'] === (int) $e['guid']) continue;
            $chars[] = ['guid' => (int) $c['guid'], 'name' => (string) $c['name'], 'stufe' => (int) $c['level'], 'gold' => (int) $c['money'], 'gold_text' => sw_srhd_geld((int) $c['money'])];
        }
    }
    mysqli_close($db);
    return ['an' => $e ? ['name' => (string) $e['name'], 'stufe' => (int) $e['level'], 'bot' => (bool) $e['bot']] : null, 'chars' => $chars];
}

function sw_srsp_schenken(int $guid, string $name, string $u, int $betrag, string $gruss) {
    $uid = get_current_user_id();
    $eigen = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    if (!isset($eigen[$guid])) return new WP_Error('sw_srsp', 'Mit diesem Charakter kannst du nicht schenken.', ['status' => 403]);
    if ($betrag < 1) return new WP_Error('sw_srsp', 'Bitte einen Betrag angeben.', ['status' => 400]);
    $sperre = 'sw_srsp_b_' . $uid;
    if ((int) get_transient($sperre) >= 10) return new WP_Error('sw_srsp', 'Genug geschenkt für den Moment – bitte später wieder.', ['status' => 429]);
    if (!($db = sw_srhd_db())) return new WP_Error('sw_srsp', 'Gerade nicht erreichbar.', ['status' => 503]);
    $n = sw_lm_db_names();
    if (!sw_lm_rows($db, "SHOW TABLES FROM {$n['char']} LIKE 'sw_handel_spende'")) { mysqli_close($db); return new WP_Error('sw_srsp', 'Schenken ist noch nicht eingerichtet.', ['status' => 503]); }
    $e = sw_srsp_empfaenger($db, $name, $u);
    $c = sw_lm_rows($db, "SELECT guid, name, money FROM {$n['char']}.characters WHERE guid = $guid")[0] ?? null;
    $fehler = '';
    if (!$e) $fehler = 'Für „' . $name . '“ ist kein Charakter bekannt.';
    elseif (!$c) $fehler = 'Charakter nicht gefunden.';
    elseif ((int) $e['guid'] === $guid) $fehler = 'An sich selbst schenken geht nicht.';
    elseif ((int) $c['money'] < $betrag) $fehler = $c['name'] . ' hat nur ' . sw_srhd_geld((int) $c['money']) . ' – dafür reicht das Gold nicht.';
    if ($fehler !== '') { mysqli_close($db); return new WP_Error('sw_srsp', $fehler, ['status' => 400]); }
    $gruss = mb_substr(trim(wp_strip_all_tags($gruss)), 0, 200);
    mysqli_query($db, sprintf("INSERT INTO {$n['char']}.sw_handel_spende (von, von_name, an, an_name, wp, betrag, gruss, zeit) VALUES (%d, '%s', %d, '%s', %d, %d, '%s', UNIX_TIMESTAMP())",
        $guid, mysqli_real_escape_string($db, (string) $c['name']), (int) $e['guid'], mysqli_real_escape_string($db, (string) $e['name']), $uid, $betrag, mysqli_real_escape_string($db, $gruss)));
    $id = (int) mysqli_insert_id($db);
    mysqli_close($db);
    set_transient($sperre, (int) get_transient($sperre) + 1, HOUR_IN_SECONDS);
    return ['ok' => true, 'spende' => $id, 'an' => (string) $e['name']];
}

function sw_srsp_stand(int $id): array {
    if (!($db = sw_srhd_db())) return [];
    $n = sw_lm_db_names();
    $r = sw_lm_rows($db, "SELECT status, antwort FROM {$n['char']}.sw_handel_spende WHERE id = $id AND wp = " . get_current_user_id())[0] ?? [];
    mysqli_close($db);
    return $r;
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-spende', [
        ['methods' => 'GET', 'permission_callback' => 'sw_srsp_rest_ok', 'callback' => function (WP_REST_Request $req) {
            $id = (int) $req->get_param('id');
            return new WP_REST_Response($id ? sw_srsp_stand($id) : sw_srsp_vorschau((string) $req->get_param('an'), (string) $req->get_param('u')), 200, ['Cache-Control' => 'no-store']);
        }],
        ['methods' => 'POST', 'permission_callback' => 'sw_srsp_rest_ok', 'callback' => function (WP_REST_Request $req) {
            $r = sw_srsp_schenken((int) $req->get_param('guid'), (string) $req->get_param('an'), (string) $req->get_param('u'), (int) $req->get_param('betrag'), (string) $req->get_param('gruss'));
            return is_wp_error($r) ? $r : new WP_REST_Response($r, 200);
        }],
    ]);

    register_rest_route('sw/v1', '/handel-angebote', [
        'methods' => 'GET',
        'permission_callback' => 'sw_srhd_rest_ok',
        'callback' => function (WP_REST_Request $req) {
            $msgs = array_slice(array_filter(explode(',', (string) $req->get_param('msgs'))), 0, 100);
            return new WP_REST_Response(['angebote' => (object) sw_srhd_angebote($msgs)], 200, ['Cache-Control' => 'no-store']);
        },
    ]);
    register_rest_route('sw/v1', '/handel-chars', [
        'methods' => 'GET',
        'permission_callback' => 'sw_srhd_rest_ok',
        'callback' => fn(WP_REST_Request $req) => new WP_REST_Response(sw_srhd_chars((int) $req->get_param('angebot')), 200, ['Cache-Control' => 'no-store']),
    ]);
    register_rest_route('sw/v1', '/handel-gebot', [
        'methods' => 'POST',
        'permission_callback' => 'sw_srhd_rest_ok',
        'callback' => function (WP_REST_Request $req) {
            $r = sw_srhd_bieten((int) $req->get_param('angebot'), (int) $req->get_param('guid'), (int) $req->get_param('anzahl'), (int) $req->get_param('preis'));
            return is_wp_error($r) ? $r : new WP_REST_Response($r, 200);
        },
    ]);
});
