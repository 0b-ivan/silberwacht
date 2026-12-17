<?php
/*
 * Schankraum (Chat) – die Spieler hinter den Bots antworten Menschen (SW-780, Epic SW-698; Spieler-Ebene SW-76, Taverne SW-68/69).
 * Entscheidung User 13.12.: Wer im Chat schreibt und keine Antwort bekommt, fühlt sich ignoriert – darum antwortet ein Spieler
 * hinter den Bots, unter seinem SPIELERNAMEN (Nick aus sw_spieler), nicht unter einem Charakternamen.
 *
 * Schalter: Option sw_srbs_an (Vorgabe an, Entscheidung User 17.12.; „aus“ schaltet ab) UND Funktion „schankraum“ nicht aus UND
 *   Spieler-Taverne vorhanden (features/taverne-spieler.php: Auswahl, Fakten, Modell).
 *
 * Ablauf (WP-Cron alle 60 s, im Lauf alle 10 s):
 *   1. Verlaufsstrom sw:schankraum:verlauf (eigener Merker sw_srbs_letzte): Nachrichten von Menschen in den Kanälen
 *      SW_SRBS_KANAELE (nicht Bots, nicht aus dem Spiel gespiegelt, keine Befehle, nicht an Cain) kommen in die Warteliste.
 *      Je Mensch und Kanal zählt nur die neueste Nachricht.
 *   2. Fällig (25–90 s später, bei @Spieler 15–45 s): Hat inzwischen ein anderer Mensch im Kanal geschrieben, bleibt es dabei –
 *      außer ein Spieler wurde mit @Nick oder @Charaktername gerufen, der antwortet immer. Wer mit dem Menschen in den letzten
 *      15 min schon sprach, antwortet wieder (Gespräch); sonst wählt sw_tav_sp_waehle (Klasse, Beruf, Ort, Erinnerung …).
 *   3. Antwort über das Spieler-Modell (wie die Taverne, Kosten „schankraum_spieler“), gesendet vom Systemnutzer mit Maske
 *      {Nick, Rassenbild des Mains} als Antwort auf die Nachricht.
 * Grenzen: am Tag sw_srbs_tag (Vorgabe 80), je Spieler und Stunde 3, je Kanal und 10 min 4, nur solange das Spieler-Budget
 *   (sw_spb_budget_frei) reicht. Nicht nachgeholt: was älter als 10 min ist.
 *
 * WP-CLI:  wp eval 'print_r(sw_srbs_lauf(true));'   einen Lauf jetzt, Fälligkeit und Spieler-Budget übergangen (Test)
 *          wp option get sw_srbs_log --format=json  die letzten 50 Ereignisse
 */
defined('ABSPATH') || exit;

const SW_SRBS_STROM = 'sw:schankraum:verlauf';
const SW_SRBS_KANAELE = ['Allgemein', 'Handel', 'Hilfe'];
const SW_SRBS_JE_STUNDE = 3;      // Antworten je Spieler und Stunde
const SW_SRBS_JE_KANAL = 4;       // Antworten je Kanal in 10 min
const SW_SRBS_GESPRAECH = 900;    // s: so lange antwortet derselbe Spieler demselben Menschen wieder
const SW_SRBS_RASSEN = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'scourge', 6 => 'tauren', 7 => 'gnome', 8 => 'troll',
    10 => 'bloodelf', 11 => 'draenei'];

function sw_srbs_an(): bool {
    if (get_option('sw_srbs_an', 'an') === 'aus' || !function_exists('sw_sw_state') || sw_sw_state('schankraum') === 'aus') return false;
    return function_exists('sw_sr_api') && function_exists('sw_tav_sp_waehle') && function_exists('sw_tav_sp_llm') && function_exists('sw_tav_sp_fakten');
}

function sw_srbs_log(string $art, string $text): void {
    $l = get_option('sw_srbs_log', []);
    $l = is_array($l) ? $l : [];
    array_unshift($l, ['t' => time(), 'art' => $art, 'text' => mb_substr($text, 0, 300)]);
    update_option('sw_srbs_log', array_slice($l, 0, 50), false);
}

// ---------------------------------------------------------------- Takt
add_filter('cron_schedules', function ($s) {
    $s['sw_srbs_60'] = ['interval' => 60, 'display' => 'Schankraum-Spieler (60 s)'];
    return $s;
});
add_action('init', function () {
    if (!wp_next_scheduled('sw_srbs_takt')) wp_schedule_event(time() + 40, 'sw_srbs_60', 'sw_srbs_takt');
});
add_action('sw_srbs_takt', function () {
    if (!sw_srbs_an()) return;
    $ende = time() + 50;
    do {
        sw_srbs_lauf();
        if (!get_option('sw_srbs_offen')) break;   // nichts in Arbeit: einmal je Minute reicht
        sleep(10);
    } while (time() < $ende);
});

// ---------------------------------------------------------------- Eingang
function sw_srbs_strom(): array {
    if (!function_exists('sw_atom_redis') || !($r = sw_atom_redis())) return [];
    try {
        $pre = $r->getOption(Redis::OPT_PREFIX);
        if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, '');
        try {
            $letzte = (string) get_option('sw_srbs_letzte', '');
            if ($letzte === '') {
                $e = $r->xRevRange(SW_SRBS_STROM, '+', '-', 1);
                update_option('sw_srbs_letzte', is_array($e) && $e ? (string) array_key_first($e) : '0-0', false);
                return [];
            }
            $x = $r->xRead([SW_SRBS_STROM => $letzte], 200);
        } finally {
            if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, $pre);
        }
    } catch (Throwable $e) {
        error_log('[sw-srbs] Redis: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ((array) ($x[SW_SRBS_STROM] ?? []) as $id => $f) $out[(string) $id] = (array) $f;
    if ($out) update_option('sw_srbs_letzte', (string) array_key_last($out), false);
    return $out;
}

/** Spieler, den der Text mit @Nick oder @Charaktername ruft (sid) – sonst 0. */
function sw_srbs_gerufen(string $text): int {
    if (!preg_match_all('/@([\p{L}][\p{L}\'’0-9_]{1,23})/u', $text, $m)) return 0;
    $namen = array_map('mb_strtolower', $m[1]);
    foreach (sw_tav_sp_konten() as $k) {
        if (in_array(mb_strtolower((string) $k['nick']), $namen, true)) return (int) $k['sid'];
        foreach ($k['chars'] as $c) if (in_array(mb_strtolower((string) $c['name']), $namen, true)) return (int) $k['sid'];
    }
    return 0;
}

// ---------------------------------------------------------------- Lauf
/** Ein Lauf: Strom einlesen, fällige Nachrichten beantworten. $jetzt = Fälligkeit übergehen (Test). Gibt die Zahl der Antworten. */
function sw_srbs_lauf(bool $jetzt = false): int {
    if (!sw_srbs_an()) return 0;
    if (function_exists('sw_sperre') && !sw_sperre('srbs:lauf', 170)) return 0;
    $n = 0;
    $t = '';
    try {
        $offen = get_option('sw_srbs_offen', []);
        $offen = is_array($offen) ? $offen : [];
        $cain = function_exists('sw_src_id') ? sw_src_id() : '';
        foreach (sw_srbs_strom() as $id => $f) {
            $text = trim((string) ($f['text'] ?? ''));
            if ($text === '' || (($f['bot'] ?? '0') !== '0') || ($f['maske'] ?? '') !== '' || ($f['autor_name'] ?? '') === 'Silberwacht') continue;
            if (!in_array((string) ($f['kanalname'] ?? ''), SW_SRBS_KANAELE, true) || $text[0] === '/' || empty($f['kanal'])) continue;
            if (($f['autor'] ?? '') === $cain) continue;
            if (function_exists('sw_src_gemeint') && sw_src_gemeint($text, (string) ($f['erwaehnt'] ?? ''), $cain) !== null) continue;   // Cain antwortet
            if (time() - (int) floor(((int) explode('-', $id)[0]) / 1000) > 600) continue;
            $sid = sw_srbs_gerufen($text);
            $schluessel = $f['kanal'] . ':' . $f['autor'];
            $offen[$schluessel] = ['kanal' => (string) $f['kanal'], 'kanalname' => (string) $f['kanalname'], 'nachricht' => (string) $f['nachricht'],
                'autor' => (string) $f['autor'], 'name' => (string) ($f['autor_name'] ?? ''), 'text' => mb_substr($text, 0, 600), 'sid' => $sid,
                'faellig' => time() + ($sid ? mt_rand(15, 45) : mt_rand(25, 90)), 'seit' => time()];
        }
        $offen = array_slice($offen, -20, null, true);
        foreach ($offen as $schluessel => $o) {
            if (!$jetzt && $o['faellig'] > time()) continue;
            unset($offen[$schluessel]);
            if (time() - $o['seit'] > 600) continue;
            if (!function_exists('sw_src_sitzung') || !sw_src_sitzung($t)) break;
            if (sw_srbs_antworten($o, $t, $jetzt)) $n++;
        }
        update_option('sw_srbs_offen', $offen, false);
    } catch (Throwable $e) {
        error_log('[sw-srbs] ' . $e->getMessage());
        sw_srbs_log('fehler', 'Lauf abgebrochen: ' . $e->getMessage());
    } finally {
        if ($t !== '') { try { sw_sr_api('POST', '/auth/session/logout', null, $t); } catch (Throwable $e) {} }
        if (function_exists('sw_sperre_frei')) sw_sperre_frei('srbs:lauf');
    }
    return $n;
}

/** Zähler: [tag, gesamt, je Spieler [sid => [zeiten]], je Kanal [kanal => [zeiten]], Gespräche [kanal:autor => [sid, t]]]. */
function sw_srbs_zaehler(): array {
    $z = get_option('sw_srbs_zaehler', []);
    $z = is_array($z) ? $z : [];
    if (($z['tag'] ?? '') !== wp_date('Ymd')) $z = ['tag' => wp_date('Ymd'), 'n' => 0, 'spieler' => [], 'kanal' => [], 'gespraech' => $z['gespraech'] ?? []];
    $ab = time() - 3600;
    foreach (['spieler', 'kanal'] as $art) {
        foreach ((array) ($z[$art] ?? []) as $k => $zeiten) {
            $z[$art][$k] = array_values(array_filter((array) $zeiten, fn($x) => $x > $ab));
            if (!$z[$art][$k]) unset($z[$art][$k]);
        }
    }
    foreach ((array) ($z['gespraech'] ?? []) as $k => $g) if (time() - (int) $g[1] > SW_SRBS_GESPRAECH) unset($z['gespraech'][$k]);
    return $z;
}

/** $test = Aufruf von Hand (WP-CLI): Spieler-Budget übergehen, Tagesgrenze gilt. */
function sw_srbs_antworten(array $o, string $t, bool $test = false): bool {
    $z = sw_srbs_zaehler();
    $grenze = (int) get_option('sw_srbs_tag', 80);
    if ($z['n'] >= $grenze) { sw_srbs_log('grenze', 'Tagesgrenze ' . $grenze . ' erreicht'); return false; }
    if (!$test && function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) { sw_srbs_log('grenze', 'Spieler-Budget für heute aufgebraucht'); return false; }
    $imKanal = array_filter((array) ($z['kanal'][$o['kanal']] ?? []), fn($x) => $x > time() - 600);
    if (!$o['sid'] && count($imKanal) >= SW_SRBS_JE_KANAL) return false;

    // Was seither im Kanal geschah (und die Namen dazu)
    [$c, $d] = sw_sr_api('GET', '/channels/' . $o['kanal'] . '/messages?limit=12&include_users=true', null, $t);
    if ($c !== 200 || !is_array($d)) { sw_srbs_log('fehler', 'Verlauf nicht lesbar (HTTP ' . $c . ')'); return false; }
    $liste = array_reverse((array) ($d['messages'] ?? $d));
    $namen = [];
    foreach ((array) ($d['users'] ?? []) as $u) $namen[(string) $u['_id']] = (string) ($u['display_name'] ?? $u['username'] ?? '?');
    $danach = false;
    $verlauf = '';
    foreach ($liste as $m) {
        $wer = (string) ($m['masquerade']['name'] ?? ($namen[(string) ($m['author'] ?? '')] ?? '?'));
        $inhalt = trim((string) ($m['content'] ?? ''));
        if ($inhalt !== '') $verlauf .= $wer . ': ' . mb_substr($inhalt, 0, 300) . "\n";
        if ((string) $m['_id'] > $o['nachricht'] && ($m['author'] ?? '') !== $o['autor'] && empty($m['masquerade']) && empty($m['system'])) $danach = true;
    }
    if ($danach && !$o['sid']) { sw_srbs_log('still', $o['name'] . ' in ' . $o['kanalname'] . ': jemand hat schon geantwortet'); return false; }

    // Wer antwortet: gerufen > laufendes Gespräch > Auswahl wie in der Taverne
    $konten = sw_tav_sp_konten();
    $satt = array_keys(array_filter((array) $z['spieler'], fn($x) => count($x) >= SW_SRBS_JE_STUNDE));
    $g = $z['gespraech'][$o['kanal'] . ':' . $o['autor']] ?? null;
    $k = null;
    $grund = [];
    if ($o['sid'] && isset($konten[$o['sid']])) { $k = $konten[$o['sid']]; $grund = ['gerufen']; }
    elseif ($g && isset($konten[(int) $g[0]]) && !in_array((int) $g[0], $satt, true)) { $k = $konten[(int) $g[0]]; $grund = ['Gespräch']; }
    else {
        $w = sw_tav_sp_waehle($o['text'], $o['text'], 0, [], ['ohne' => $satt]);
        if ($w) [$k, $grund] = $w;
    }
    if (!$k) { sw_srbs_log('still', 'kein Spieler frei'); return false; }

    // Antwort über das Spieler-Modell
    $nick = (string) $k['nick'];
    $main = $k['chars'][0];
    $fakten = sw_tav_sp_fakten($k, $o['text']);
    $welt = function_exists('sw_gs_stand') ? sw_gs_stand() : [];
    $regeln = str_replace(['im Forum (OOC)', 'Forensprache'], ['im Chat (OOC)', 'Chatsprache'], SW_TAV_SP_REGELN);
    $system = 'Du bist ' . $nick . ', ein Spieler auf dem deutschen World-of-Warcraft-Server Silberwacht'
        . ($welt ? ' (' . $welt['zeitalter'] . ', Kapitel „' . $welt['kapitel'] . '“)' : '')
        . '. Du bist gerade im Web-Chat „Schankraum“ der Server-Website und schreibst dort unter deinem Spielernamen ' . $nick
        . ' (dein Main ist ' . $main['name'] . ").\n" . $regeln . "\n\nFAKTEN:\n" . $fakten;
    $ctx = 'Kanal „' . $o['kanalname'] . "“, die letzten Nachrichten (die neueste zuletzt):\n" . $verlauf
        . "\nWichtig: Du antwortest als Mensch am Rechner, nicht als Spielfigur. Kein Rollenspiel, keine Geschichte oder Lore deiner Charaktere, "
        . "keine Erlebnisse aus der Spielwelt als Figur; Charaktere nur nennen, wenn danach gefragt wird."
        . "\nAntworte jetzt " . $o['name'] . ' auf „' . mb_substr($o['text'], 0, 300) . '“ – wie man im Chat schreibt: kurz, 1 bis 2 Sätze, '
        . 'locker und freundlich. Wenn es eine Begrüßung oder Frage nach Mitspielern ist, geh darauf ein (z. B. was du gerade spielst). '
        . 'Nur der Antworttext, ohne deinen Namen davor.';
    if (($grund[0] ?? '') === 'gerufen') $ctx .= "\n(Du wurdest mit @ direkt angesprochen.)";
    [$txt, $u] = sw_tav_sp_llm($system, $ctx, 'schankraum_spieler', 220);
    if (is_wp_error($txt)) { sw_srbs_log('fehler', 'Modell: ' . $txt->get_error_message()); return false; }
    $txt = function_exists('sw_tav_clean') ? sw_tav_clean((string) $txt, $nick, 400) : trim((string) $txt);
    if (function_exists('sw_tav_sp_namen_weg')) $txt = sw_tav_sp_namen_weg($txt, [$o['name'], $nick]);
    if ($txt === '') return false;

    // Senden: Systemnutzer mit Maske (Spielername, Rassenbild des Mains)
    $maske = ['name' => mb_substr($nick, 0, 32)];
    if (isset(SW_SRBS_RASSEN[(int) $main['race']])) {
        // SW-827: relativ – Chat und Website teilen den Host; der Client lädt relative Masken-Bilder ohne Proxy (Web 0044)
        $maske['avatar'] = ('/zam/images/wow/icons/large/race_' . SW_SRBS_RASSEN[(int) $main['race']] . '_' . ((int) $main['gender'] === 1 ? 'female' : 'male') . '.jpg');
        if (strlen($maske['avatar']) > 128) unset($maske['avatar']);
    }
    [$c, $r] = sw_sr_api('POST', '/channels/' . $o['kanal'] . '/messages', ['content' => mb_substr($txt, 0, 1900), 'masquerade' => $maske,
        'replies' => [['id' => $o['nachricht'], 'mention' => false]]], $t, ['Idempotency-Key' => substr(md5('srbs' . $o['nachricht']), 0, 20)]);
    if ($c !== 200) { sw_srbs_log('fehler', 'Senden in ' . $o['kanalname'] . ' fehlgeschlagen (HTTP ' . $c . ')'); return false; }

    $z['n']++;
    $z['spieler'][$k['sid']][] = time();
    $z['kanal'][$o['kanal']][] = time();
    $z['gespraech'][$o['kanal'] . ':' . $o['autor']] = [(int) $k['sid'], time()];
    update_option('sw_srbs_zaehler', $z, false);
    sw_srbs_log('antwort', $nick . ' (' . implode(', ', $grund) . ') → ' . $o['name'] . ' in ' . $o['kanalname'] . ': ' . mb_substr($txt, 0, 140)
        . ' [' . (int) ($u['prompt_tokens'] ?? 0) . '+' . (int) ($u['completion_tokens'] ?? 0) . ' Token]');
    return true;
}
