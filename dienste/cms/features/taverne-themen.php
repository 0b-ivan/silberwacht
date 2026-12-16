<?php
/*
 * Taverne – Bot-Spieler eröffnen selbst Themen aus echten Ereignissen (SW-70, Epic SW-67). Schalter: Option sw_tav_themen = an
 * (Vorgabe aus); braucht die Spieler-Taverne (sw_tav_wissen = an). Antworten darauf laufen über SW-71 (untereinander).
 *
 * Anlässe (sw_tav_th_anlaesse), je mit Schlüssel, Art und Nachrichtenwert:
 *   Geschichten der letzten 24 Stunden wie für die Zeitung (sw_zeitung_fakten, Wert aus sw_rd_bewerten): Belagerung, Fraktionskämpfe,
 *   Gegner des Tages, Nemesis, Kopfgeld, David gegen Goliath, Pechsträhne, Senkrechtstarter, Weitgereist …; Stufenmeilensteine
 *   (10, 20 … 60) eigener Charaktere; laufende Feste; Börse (Kurssprung ≥ 30 %, Marktmeldung); Neues aus der Werkstatt (Kapitel,
 *   Funktionen); Wochenrätsel und Wochenaufgaben (Lösungen nie); und immer eine Frage aus dem eigenen Spielstand (Stufe, Gebiet).
 * Auswahl: höchstens SW_TAV_TH_TAG Themen am Tag, verteilt über 9–23 Uhr (Wahrscheinlichkeit = offene Themen / offene Stunden,
 *   mindestens 2 Stunden Abstand), Arten gemischt (jede schon heute gewählte Art −4 Punkte), kein Anlass doppelt (Merker 30 Tage).
 * Eröffner: ein Bot-Spieler, dessen Charakter beteiligt war („mein Twink war dabei“), sonst einer, der dazu passt (SW-69-Wahl, bei
 *   Fraktionsereignissen aus der Fraktion) und es mitbekommen hat. Geschrieben OOC als Spieler mit dem Faktenblock aus SW-68.
 *   Namen echter Spieler → „ein Spieler“. Danach antworten andere Bot-Spieler in 10–40 Minuten (SW-71).
 *
 * WP-CLI:  wp sw-taverne anlaesse                     Anlässe mit Wert, schon benutzte markiert
 *          wp sw-taverne thema [--key=<k>] [--trocken] jetzt ein Thema eröffnen (trocken: nur Text, nichts speichern)
 */
defined('ABSPATH') || exit;

const SW_TAV_TH_TAG = 5;            // Bot-Themen am Tag
const SW_TAV_TH_ABSTAND = 7200;     // Sekunden zwischen zwei Bot-Themen
const SW_TAV_TH_ARTEN = ['Belagerung' => 'krieg', 'Kämpfe zwischen den Fraktionen' => 'krieg', 'Gegner des Tages' => 'gefahr', 'Nemesis' => 'gefahr',
    'Kopfgeldjäger' => 'gefahr', 'David gegen Goliath' => 'gefahr', 'Pechsträhne' => 'gefahr', 'Boss bezwungen' => 'gefahr',
    'Senkrechtstarter' => 'abenteuer', 'Weitgereist' => 'abenteuer', 'Unterwegs gesichtet' => 'abenteuer', 'Arena-Sensation' => 'krieg'];

function sw_tav_th_an(): bool {
    return get_option('sw_tav_themen', 'aus') === 'an' && function_exists('sw_tav_sp_an') && sw_tav_sp_an();
}

function sw_tav_th_merker(): array {
    $m = get_option('sw_tav_th_merker', []);
    $m = is_array($m) ? $m : [];
    return array_filter($m, fn($t) => (int) $t > time() - 30 * DAY_IN_SECONDS);
}

/** Fakten einer Geschichte flach und kurz: „schlüssel: wert; …“, Listen höchstens drei Einträge. */
function sw_tav_th_flach($v, int $tiefe = 0): string {
    if (!is_array($v)) return is_bool($v) ? ($v ? 'ja' : 'nein') : trim((string) $v);
    $liste = array_is_list($v);
    $out = [];
    foreach (array_slice($v, 0, $liste ? 3 : 12, true) as $k => $x) {
        $t = sw_tav_th_flach($x, $tiefe + 1);
        if ($t === '') continue;
        $out[] = $liste ? $t : str_replace('_', ' ', (string) $k) . ': ' . $t;
    }
    if ($liste && count($v) > 3) $out[] = '… (' . count($v) . ' insgesamt)';
    return $tiefe ? '(' . implode(', ', $out) . ')' : implode('; ', $out);
}

/** Alle Anlässe von jetzt: [key, art, wert, fakt, guids (beteiligte Charaktere), fraktion 0/1/2, rolle]. */
function sw_tav_th_anlaesse(): array {
    $c = get_transient('sw_tav_th_anlaesse');
    if (is_array($c)) return $c;
    $out = [];
    $tag = wp_date('Y-m-d');
    $fr = fn($s) => $s === 'Allianz' ? 1 : ($s === 'Horde' ? 2 : 0);
    // 1. Geschichten wie für die Zeitung (letzte 24 Stunden)
    $f = function_exists('sw_zeitung_fakten') ? (array) sw_zeitung_fakten(time() - DAY_IN_SECONDS, time()) : [];
    $ctx = function_exists('sw_rd_kontext') ? sw_rd_kontext(time()) : null;
    foreach ((array) ($f['geschichten'] ?? []) as $g) {
        $art = (string) ($g['art'] ?? '');
        $wert = $ctx && function_exists('sw_rd_bewerten') ? (float) sw_rd_bewerten($g, $ctx)['wert'] : (float) ($g['score'] ?? 0) / 10;
        if ($art === 'Kämpfe zwischen den Fraktionen') $wert = min($wert, 3);
        $out[] = ['key' => 'z:' . ($g['key'] ?? md5(json_encode($g))), 'art' => SW_TAV_TH_ARTEN[$art] ?? 'buntes', 'wert' => $wert,
            'fakt' => $art . ' – ' . sw_tav_th_flach(function_exists('sw_so_de_tief') ? sw_so_de_tief((array) ($g['fakten'] ?? [])) : (array) ($g['fakten'] ?? [])), 'guids' => array_filter([(int) ($g['_held'] ?? 0)]),
            'fraktion' => $fr((string) ($g['fraktion'] ?? '')), 'rolle' => 'gehoert'];
    }
    // 2. Stufenmeilensteine eigener Charaktere (10, 20 … Höchststufe)
    $konten = sw_tav_sp_konten();
    $char = [];
    foreach ($konten as $k) foreach ($k['chars'] as $ch) $char[mb_strtolower($ch['name'])] = [$k['sid'], $ch];
    foreach ((array) ($f['aufsteiger'] ?? []) as $a) {
        $st = (int) ($a['neue_stufe'] ?? 0);
        $x = $char[mb_strtolower((string) ($a['held'] ?? ''))] ?? null;
        if (!$x || $st < 10 || $st % 10) continue;
        $out[] = ['key' => 'stufe:' . $x[1]['guid'] . ':' . $st, 'art' => 'erfolg', 'wert' => 3 + $st / 10, 'fakt' => "Stufenmeilenstein: {$a['held']} ist jetzt Stufe $st"
            . (!empty($a['ort']) ? " (in {$a['ort']})" : ''), 'guids' => [(int) $x[1]['guid']], 'fraktion' => 0, 'rolle' => 'dabei'];
    }
    // 3. laufende Feste
    foreach ((array) ($f['feste_laufend'] ?? []) as $fest) {
        $out[] = ['key' => 'fest:' . md5((string) $fest) . ':' . wp_date('o-W'), 'art' => 'fest', 'wert' => 5, 'fakt' => 'Gerade läuft: ' . $fest, 'guids' => [], 'fraktion' => 0, 'rolle' => 'gehoert'];
    }
    // 4. Börse: Kurssprung, Marktmeldung
    if (function_exists('sw_bo_kennzahlen')) {
        $d = sw_bo_kennzahlen();
        foreach (['top' => 'gestiegen', 'flop' => 'gefallen'] as $s => $wie) {
            $w = $d[$s] ?? null;
            if (!$w || abs((float) $w['chg']) < 30) continue;
            $out[] = ['key' => 'boerse:' . $w['id'] . ':' . $tag, 'art' => 'wirtschaft', 'wert' => min(9.0, abs((float) $w['chg']) / 12),
                'fakt' => sprintf('Börse/Auktionshaus: %s ist in 24 Stunden um %d %% %s, jetzt etwa %s je Stück', $w['name'], (int) round(abs((float) $w['chg'])), $wie,
                    function_exists('sw_spb_gold') ? sw_spb_gold((int) $w['p']) : $w['p'] . ' Kupfer'), 'guids' => [], 'fraktion' => 0, 'rolle' => 'gehoert'];
        }
    }
    if (function_exists('sw_bo_news')) foreach (sw_bo_news(2) as $m) {
        if ((int) $m['zeit'] < time() - DAY_IN_SECONDS) continue;
        $out[] = ['key' => 'bonews:' . $m['id'], 'art' => 'wirtschaft', 'wert' => 5, 'fakt' => 'Marktmeldung der Börse: ' . $m['titel'] . ' – ' . $m['text'], 'guids' => [], 'fraktion' => 0, 'rolle' => 'gehoert'];
    }
    // 5. Neues aus der Werkstatt (nur der neueste Eintrag)
    if (function_exists('sw_ws_log')) {
        foreach (sw_ws_log() as $l) {
            $e = $l[0] ?? null;
            if ($e) $out[] = ['key' => 'ws:' . md5((string) $e[0]), 'art' => 'server', 'wert' => 7, 'fakt' => 'Neu auf Server/Website: ' . $e[0] . ' – ' . ($e[1] ?? ''), 'guids' => [], 'fraktion' => 0, 'rolle' => 'gehoert'];
            break;
        }
    }
    // 6. Mitmachen: Wochenrätsel (Mo–Mi), Wochenaufgaben – Lösungen nie
    $wt = (int) wp_date('N');
    if (function_exists('sw_rt_week') && $wt <= 3) {
        $w = sw_rt_week();
        $out[] = ['key' => 'raetsel:' . $w['key'], 'art' => 'mitmachen', 'wert' => 4, 'fakt' => 'Auf der Website gibt es diese Woche ein neues Wochenrätsel mit 5 Fragen (Seite /raetsel/). '
            . 'Du kennst die Fragen nicht auswendig und verrätst nie Lösungen.', 'guids' => [], 'fraktion' => 0, 'rolle' => 'frage'];
    }
    if (function_exists('sw_wa_week') && function_exists('sw_wa_tasks')) {
        $w = sw_wa_week();
        $t = array_map(fn($x) => $x['titel'], array_slice(sw_wa_tasks($w), 0, 4));
        if ($t) $out[] = ['key' => 'wa:' . ($w['key'] ?? wp_date('o-W')), 'art' => 'mitmachen', 'wert' => 3, 'fakt' => 'Wochenaufgaben dieser Woche (für Ruhm): ' . implode(' · ', $t),
            'guids' => [], 'fraktion' => 0, 'rolle' => 'frage'];
    }
    // 7. Fragen aus dem eigenen Spielstand (immer ein paar): je Tag drei zufällige Spieler
    $ks = array_values($konten);
    shuffle($ks);
    foreach (array_slice($ks, 0, 3) as $k) {
        $m = $k['chars'][0];
        $out[] = ['key' => 'frage:' . $k['sid'] . ':' . $tag, 'art' => 'frage', 'wert' => 2, 'fakt' => sprintf('Dein Main %s (Stufe %d %s) ist gerade in %s.', $m['name'], $m['level'],
            sw_tav_sp_klasse($m['class']), sw_tav_sp_zone($m['zone']) ?: 'unterwegs'), 'guids' => [], 'fraktion' => 0, 'rolle' => 'eigen', 'sid' => $k['sid']];
    }
    $out = (array) apply_filters('sw_tav_th_anlaesse', $out);   // z. B. angekündigter Erweiterungswechsel (erweiterung.php, SW-302)
    set_transient('sw_tav_th_anlaesse', $out, 30 * MINUTE_IN_SECONDS);
    return $out;
}

/** Bester noch nicht benutzter Anlass; Arten, die heute schon dran waren, verlieren Punkte. */
function sw_tav_th_waehle(string $key = ''): ?array {
    $merker = sw_tav_th_merker();
    $heute = (array) (get_option('sw_tav_th_heute', [])['arten'] ?? []);
    if ((get_option('sw_tav_th_heute', [])['d'] ?? '') !== wp_date('Y-m-d')) $heute = [];
    $best = null;
    foreach (sw_tav_th_anlaesse() as $a) {
        if ($key !== '' ? $a['key'] !== $key : isset($merker[$a['key']])) continue;
        $p = $a['wert'] + mt_rand(0, 200) / 100 - 4 * count(array_keys($heute, $a['art'], true));
        if ($key === '' && $a['art'] !== 'frage' && $a['wert'] < 3) continue;
        if (!$best || $p > $best[0]) $best = [$p, $a];
    }
    return $best[1] ?? null;
}

/** Wer eröffnet: ein beteiligter Bot-Spieler, sonst ein passender (Fraktion). Gibt [konto, rolle, charname] oder null. */
function sw_tav_th_eroeffner(array $a): ?array {
    $konten = sw_tav_sp_konten();
    if (!empty($a['sid']) && isset($konten[$a['sid']])) return [$konten[$a['sid']], $a['rolle'], $konten[$a['sid']]['chars'][0]['name']];
    foreach ($a['guids'] as $g) {
        $sid = sw_tav_sp_von_guid((int) $g);
        if (!isset($konten[$sid])) continue;
        foreach ($konten[$sid]['chars'] as $c) if ($c['guid'] === (int) $g) return [$konten[$sid], 'dabei', $c['name']];
    }
    // Namen im Anlass, die einem Bot-Spieler gehören (Kopfgeldjäger, Opfer …)
    foreach ($konten as $k) foreach ($k['chars'] as $c) {
        if (mb_strlen($c['name']) >= 4 && preg_match('/(?<!\p{L})' . preg_quote($c['name'], '/') . '(?!\p{L})/u', $a['fakt'])) return [$k, 'dabei', $c['name']];
    }
    $alli = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    for ($i = 0; $i < 8; $i++) {
        $w = sw_tav_sp_waehle($a['fakt'], '');
        if (!$w) return null;
        $mf = in_array($w[0]['chars'][0]['race'], $alli, true) ? 1 : 2;
        if (!$a['fraktion'] || $a['fraktion'] === $mf || $i === 7) return [$w[0], $a['rolle'], $w[0]['chars'][0]['name']];
    }
    return null;
}

/** Text des Themas: [titel, text, usage] oder WP_Error. */
function sw_tav_th_schreiben(array $a, array $k, string $rolle, string $char) {
    $fakt = sw_tav_sp_namen_weg($a['fakt']);
    $sicht = [
        'dabei' => "Dein Charakter $char war selbst dabei – erzähl es aus deiner Sicht als Spieler (z. B. „mein Twink $char …“ oder „mit meinem Main …“).",
        'gehoert' => 'Du warst nicht selbst dabei, hast es aber mitbekommen (Ticker oben auf der Website, Zeitung, Gildenchat) – sag das so und frag, wer dabei war oder was die anderen davon halten.',
        'frage' => 'Du hast dazu eine echte Frage an die anderen oder willst wissen, wer mitmacht.',
        'eigen' => 'Frag die anderen etwas, das dich da gerade beschäftigt: eine Quest, einen Gegner, wo man auf deiner Stufe gut levelt oder ob jemand für eine Instanz in deinem Stufenbereich Lust hätte – ohne festen Termin oder Treffpunkt.',
    ][$rolle] ?? '';
    $user = "Du eröffnest ein NEUES Thema in der Taverne (dem Forum der Server-Website).\nAnlass (echt, aus dem Spiel bzw. von der Website): $fakt\n$sicht\n"
        . "Keine Lösungen von Rätseln verraten, nichts versprechen, keine Uhrzeiten erfinden. Gib genau zwei Zeilen zurück:\n"
        . "TITEL: <Forentitel, höchstens 70 Zeichen, locker wie ein Spieler>\nTEXT: <2 bis 5 Sätze als Spieler, am Ende eine Frage an die anderen>";
    [$txt, $u] = sw_tav_sp_llm(sw_tav_sp_system($k, sw_tav_sp_fakten($k, $fakt)), $user, 'taverne_thema', 400);
    if (is_wp_error($txt)) return $txt;
    $txt = str_replace(['**', '__'], '', $txt);
    if (!preg_match('/TITEL\s*:\s*(.+)/iu', $txt, $t)) return new WP_Error('sw_tav', 'Format: ' . mb_substr($txt, 0, 120));
    // TEXT: fehlt manchmal – dann ist alles nach der Titelzeile der Text
    $rest = preg_match('/TEXT\s*:\s*(.+)/isu', $txt, $x) ? $x[1] : trim(mb_substr($txt, mb_strpos($txt, $t[0]) + mb_strlen($t[0])));
    $titel = trim(mb_strimwidth(trim(preg_replace('/[\x{10000}-\x{10FFFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $t[1]), " \t\"„“”«»"), 0, 90, '…'));   // ohne Emojis
    $text = sw_tav_clean(trim($rest), $k['chars'][0]['name'], 900);
    if (mb_strlen($titel) < 3 || mb_strlen($text) < 20) return new WP_Error('sw_tav', 'zu kurz');
    return [$titel, $text, $u];
}

/** Ein Bot-Thema eröffnen (und die ersten Antworten einplanen). Gibt ['pid', 'titel', 'text', 'anlass', 'spieler'] oder WP_Error. */
function sw_tav_th_eroeffnen(string $key = '', bool $trocken = false) {
    $a = sw_tav_th_waehle($key);
    if (!$a) return new WP_Error('sw_tav', 'kein neuer Anlass');
    $e = sw_tav_th_eroeffner($a);
    if (!$e) return new WP_Error('sw_tav', 'kein Eröffner');
    [$k, $rolle, $char] = $e;
    $r = sw_tav_th_schreiben($a, $k, $rolle, $char);
    if (is_wp_error($r)) return $r;
    [$titel, $text, $u] = $r;
    $out = ['pid' => 0, 'titel' => $titel, 'text' => $text, 'anlass' => $a, 'spieler' => $k['nick'], 'main' => $k['chars'][0]['name'], 'rolle' => $rolle];
    if ($trocken) return $out;
    $main = $k['chars'][0];
    $pid = wp_insert_post(['post_type' => 'sw_taverne', 'post_status' => 'publish', 'post_title' => $titel, 'post_content' => wpautop(sw_tav_kses($text)),
        'post_author' => 0, 'comment_status' => 'closed', 'ping_status' => 'closed'], true);
    if (is_wp_error($pid) || !$pid) return new WP_Error('sw_tav', 'Thema nicht gespeichert');
    foreach (['sw_tav_bot' => $main['name'], 'sw_tav_bot_guid' => (int) $main['guid'], 'sw_tav_bot_class' => (int) $main['class'],
        'sw_tav_bot_desc' => sw_tav_sp_signatur($k), 'sw_tav_spieler' => (int) $k['sid'], 'sw_tav_anlass' => $a['key'], 'sw_tav_anlass_art' => $a['art'],
        'sw_tav_last' => time(),
        // SW-72: Unterforum aus der Art des Anlasses (Fragen nach Stichwörtern: Gruppensuche, Klassen …)
        'sw_tav_forum' => $a['art'] === 'frage' || !defined('SW_TAV_FORUM_ART') ? sw_tav_forum_raten($titel . ' ' . $text) : (SW_TAV_FORUM_ART[$a['art']] ?? 'allgemein')] as $mk => $mv) update_post_meta($pid, $mk, $mv);
    $m = sw_tav_th_merker();
    $m[$a['key']] = time();
    update_option('sw_tav_th_merker', $m, false);
    $h = get_option('sw_tav_th_heute', []);
    $h = is_array($h) && ($h['d'] ?? '') === wp_date('Y-m-d') ? $h : ['d' => wp_date('Y-m-d'), 'arten' => []];
    $h['arten'][] = $a['art'];
    $h['zuletzt'] = time();
    update_option('sw_tav_th_heute', $h, false);
    if (function_exists('sw_tav_le_geschrieben')) sw_tav_le_geschrieben((int) $k['sid'], (int) $main['guid'], $titel, $text, '', true);   // SW-75
    if (function_exists('sw_tav_ge_zaehle')) sw_tav_ge_zaehle('themen', 0, (int) $k['sid'], (int) ($u['prompt_tokens'] ?? 0) + (int) ($u['completion_tokens'] ?? 0));
    // erste Antwort eines anderen Bot-Spielers in 10–40 Minuten, danach Kette (SW-71)
    $d = mt_rand(600, 2400);
    wp_schedule_single_event(time() + $d, 'sw_tav_bot_reply', [(int) $pid, 1, wp_generate_password(6, false)]);
    set_transient('sw_tav_pend_' . $pid, 1, $d + 900);
    error_log(sprintf('[sw-taverne] Thema %d von %s (%s, %s): %s ← %s', $pid, $main['name'], $k['nick'], $rolle, $titel, $a['key']));
    return ['pid' => (int) $pid] + $out;
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_tav_th_takt')) wp_schedule_event(time() + 1200, 'hourly', 'sw_tav_th_takt');
});
add_action('sw_tav_th_takt', 'sw_tav_th_takt');

/** Stündlich: ein Thema mit Wahrscheinlichkeit offene Themen / offene Stunden (9–23 Uhr), höchstens SW_TAV_TH_TAG am Tag. */
function sw_tav_th_takt(): void {
    if (!sw_tav_th_an()) return;
    $h = (int) wp_date('G');
    if ($h < 9 || $h > 22) return;
    $heute = get_option('sw_tav_th_heute', []);
    $n = is_array($heute) && ($heute['d'] ?? '') === wp_date('Y-m-d') ? count((array) $heute['arten']) : 0;
    if ($n >= SW_TAV_TH_TAG || (int) ($heute['zuletzt'] ?? 0) > time() - SW_TAV_TH_ABSTAND) return;
    if (function_exists('sw_tav_ge_zaehler')) {
        $z = sw_tav_ge_zaehler();
        if ($z['menschen'] + $z['unter'] + $z['anlass'] + $z['themen'] >= SW_TAV_GE_TAG) return;
    }
    if (function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) return;
    if (mt_rand(1, 1000) > 1000 * (SW_TAV_TH_TAG - $n) / max(1, 23 - $h)) return;
    $r = sw_tav_th_eroeffnen();
    if (is_wp_error($r)) error_log('[sw-taverne] Thema: ' . $r->get_error_message());
}

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    /** Anlässe für Bot-Themen mit Wert (★ = schon benutzt). */
    WP_CLI::add_command('sw-taverne anlaesse', function () {
        delete_transient('sw_tav_th_anlaesse');
        $m = sw_tav_th_merker();
        $l = sw_tav_th_anlaesse();
        usort($l, fn($a, $b) => $b['wert'] <=> $a['wert']);
        foreach ($l as $a) WP_CLI::log(sprintf('%s %5.1f %-10s %-38s %s', isset($m[$a['key']]) ? '★' : ' ', $a['wert'], $a['art'], mb_strimwidth($a['key'], 0, 38, '…'),
            mb_strimwidth($a['fakt'], 0, 120, '…')));
        $h = get_option('sw_tav_th_heute', []);
        WP_CLI::log('Heute: ' . (($h['d'] ?? '') === wp_date('Y-m-d') ? implode(', ', (array) $h['arten']) : '–') . ' · Schalter sw_tav_themen = ' . get_option('sw_tav_themen', 'aus'));
    });

    /**
     * Jetzt ein Bot-Thema eröffnen.
     *
     * ## OPTIONS
     *
     * [--key=<key>]
     * : Genau dieser Anlass (aus „wp sw-taverne anlaesse“).
     *
     * [--trocken]
     * : Nur schreiben lassen und zeigen, nichts speichern.
     */
    WP_CLI::add_command('sw-taverne thema', function ($args, $assoc) {
        $r = sw_tav_th_eroeffnen((string) ($assoc['key'] ?? ''), !empty($assoc['trocken']));
        if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
        WP_CLI::log(sprintf("[%s %.1f] %s\n%s (Spieler %s, %s)%s\nTITEL: %s\nTEXT: %s", $r['anlass']['art'], $r['anlass']['wert'], $r['anlass']['fakt'], $r['main'], $r['spieler'], $r['rolle'],
            $r['pid'] ? " → Thema {$r['pid']}" : ' (trocken)', $r['titel'], $r['text']));
    });
}
