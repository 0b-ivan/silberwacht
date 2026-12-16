<?php
/*
 * Funktion „arena“: Arena von Silberwacht ([sw_arena], Seite /arena/).
 *
 *  - Wochenturnier aus mod-sw-turnier (acore_characters.sw_turnier*): Termine, Turnierbaum (Qualifikation + Hauptturnier
 *    als SVG), Sieger, Ruhmeshalle. ?turnier=<id> zeigt ein bestimmtes (auch ein Testturnier).
 *  - Rangliste der Arenateams (arena_team, 2v2/3v3/5v5) und die letzten gewerteten Kämpfe (log_arena_fights).
 *  - Kalender: Qualifikation und Hauptturnier erscheinen über den Filter sw_kalender_termine auf /kalender/.
 *  - Ruhmespunkte der Turnierpreise (sw_turnier_preis, art = 'ruhm', nur echte Spieler) schreibt sw_arena_ruhm()
 *    alle 5 Minuten gut; doppelt wird nie gebucht (myCRED-Eintrag je Preis-ID).
 * Echte Spieler erscheinen nur für angemeldete Besucher mit Namen, sonst als „ein Abenteurer“.
 * SW-324 (3.12.2026): Seite breiter und in Abschnitten im Metallrahmen; dazu Arena-Saison (Zahlen, Kämpfe je Tag), Rangliste mit
 *  Reitern, Wertungsverlauf und Trend über 7 Tage, Bestenliste der Kämpen und Klassen aus log_arena_memberstats, Arenen
 *  (Turnierkämpfe je Karte), Turnierarchiv mit Baum des letzten Turniers und Teamseite ?team=<arenaTeamId>
 *  (Mitglieder, Verlauf, Bilanz gegen Gegner, Turniere). Saisonzahlen 5 min im Transient sw_ar_daten_v1.
 */
defined('ABSPATH') || exit;

const SW_AR_STATUS = [
    'angekuendigt' => 'angekündigt', 'anmeldung' => 'Anmeldung offen', 'quali' => 'Qualifikation',
    'haupt' => 'Hauptturnier', 'beendet' => 'entschieden', 'abgebrochen' => 'abgesagt',
];
const SW_AR_KARTEN = [559 => 'Arena von Nagrand', 562 => 'Arena des Schergrats', 572 => 'Ruinen von Lordaeron',
    617 => 'Arena der Kanalisation von Dalaran', 618 => 'Der Ring der Ehre'];

// ---------------------------------------------------------------- Daten
function sw_ar_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}

/** Turnier: ?turnier=<id>, sonst das laufende bzw. zuletzt entschiedene echte Turnier. */
function sw_ar_turnier($db): ?array {
    $n = sw_lm_db_names();
    $id = isset($_GET['turnier']) ? (int) $_GET['turnier'] : 0;
    $where = $id ? "id = $id" : "test = 0 AND status <> 'abgebrochen'";
    $r = sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_turnier WHERE $where ORDER BY (status NOT IN ('beendet')) DESC, id DESC LIMIT 1");
    return $r[0] ?? null;
}

/** guid → [name, klasse, volk, echt] für alle Mitglieder. */
function sw_ar_chars($db, array $guids): array {
    $guids = array_values(array_unique(array_filter(array_map('intval', $guids))));
    if (!$guids) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, (" . sw_p_bot_sql() . ") AS bot
            FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid IN (" . implode(',', $guids) . ")") as $r) {
        $out[(int) $r['guid']] = $r;
    }
    return $out;
}

function sw_ar_name(?array $c): string {
    if (!$c) return '<span class="sw-muted">?</span>';
    if (!(int) $c['bot'] && !is_user_logged_in()) return '<span class="sw-muted">ein Abenteurer</span>';
    return function_exists('sw_p_char_link') ? sw_p_char_link($c, false) : esc_html($c['name']);
}

// ---------------------------------------------------------------- Turnierbaum (SVG)
// SW-324: größere Kästen, Karte des Kampfs im Hinweis; das SVG wächst bis zum 1,45-Fachen mit, auf dem Handy wird gescrollt.
function sw_ar_baum(array $spiele, array $teams, string $phase, int $runden): string {
    $sp = array_values(array_filter($spiele, fn($s) => $s['phase'] === $phase));
    if (!$sp || $runden < 1) return '';
    $erste = count(array_filter($sp, fn($s) => (int) $s['runde'] === 1));
    $bw = 224; $bh = 50; $gx = 40; $gy = 18;            // Kasten, Abstände
    $hoehe = $erste * ($bh + $gy) + 30;
    $breite = $runden * ($bw + $gx) - $gx + 2;
    $pos = [];                                          // "runde:slot" => [x, yMitte]
    $svg = '';
    $namen = fn($id) => $id ? ($teams[$id]['name'] ?? '?') : '';
    for ($r = 1; $r <= $runden; $r++) {
        $x = 1 + ($r - 1) * ($bw + $gx);
        $titel = sw_ar_runde($phase, $r, $runden);
        $svg .= '<text class="ar-rt" x="' . ($x + $bw / 2) . '" y="14" text-anchor="middle">' . esc_html($titel) . '</text>';
        foreach ($sp as $s) {
            if ((int) $s['runde'] !== $r) continue;
            $k = (int) $s['slot'];
            if ($r === 1) $ym = 30 + $k * ($bh + $gy) + $bh / 2;
            else $ym = (($pos[($r - 1) . ':' . (2 * $k)][1] ?? 0) + ($pos[($r - 1) . ':' . (2 * $k + 1)][1] ?? 0)) / 2;
            $pos["$r:$k"] = [$x, $ym];
            $y = $ym - $bh / 2;
            $a = (int) $s['team_a']; $b = (int) $s['team_b']; $w = (int) $s['sieger'];
            $fertig = in_array($s['status'], ['beendet', 'kampflos', 'freilos', 'leer'], true);
            $live = $s['status'] === 'laeuft';
            $cls = 'ar-box' . ($live ? ' ar-live' : '') . ($fertig ? ' ar-done' : '');
            $svg .= '<g class="' . $cls . '"><rect x="' . $x . '" y="' . $y . '" width="' . $bw . '" height="' . $bh . '" rx="4"/>';
            foreach ([[$a, 0], [$b, 1]] as [$t, $i]) {
                $ty = $y + 19 + $i * 22;
                $label = $t ? $namen($t) : ($fertig || ($s['status'] === 'freilos') ? 'Freilos' : '…');
                $sieg = $fertig && $t && $t === $w;
                $svg .= '<text x="' . ($x + 10) . '" y="' . $ty . '" class="' . ($sieg ? 'ar-win' : ($fertig && $t ? 'ar-lose' : ($t ? '' : 'ar-tbd'))) . '">'
                    . esc_html(mb_strimwidth($label, 0, 27, '…')) . '</text>';
                if ($sieg) $svg .= '<text x="' . ($x + $bw - 10) . '" y="' . $ty . '" text-anchor="end" class="ar-win">✔</text>';
            }
            $svg .= '<line x1="' . ($x + 4) . '" y1="' . ($y + $bh / 2) . '" x2="' . ($x + $bw - 4) . '" y2="' . ($y + $bh / 2) . '" class="ar-sep"/>';
            $tip = $live ? 'läuft gerade' : ($s['status'] === 'kampflos' ? 'kampflos entschieden' : ($fertig ? '' : (!empty($s['geplant']) ? wp_date('D, H:i', (int) $s['geplant']) . ' Uhr' : '')));
            if (!empty($s['karte']) && isset(SW_AR_KARTEN[(int) $s['karte']])) $tip .= ($tip ? ' – ' : '') . SW_AR_KARTEN[(int) $s['karte']];
            if (!empty($s['notiz'])) $tip .= ($tip ? ' – ' : '') . $s['notiz'];
            if ($tip) $svg .= '<title>' . esc_html($tip) . '</title>';
            $svg .= '</g>';
            if ($r > 1) {
                foreach ([2 * $k, 2 * $k + 1] as $v) {
                    if (!isset($pos[($r - 1) . ":$v"])) continue;
                    [$vx, $vy] = $pos[($r - 1) . ":$v"];
                    $mx = $vx + $bw + $gx / 2;
                    $svg .= '<path class="ar-con" d="M' . ($vx + $bw) . ' ' . $vy . ' H' . $mx . ' V' . $ym . ' H' . $x . '"/>';
                }
            }
        }
    }
    return '<div class="ar-baum"><svg viewBox="0 0 ' . $breite . ' ' . $hoehe . '" width="100%" style="min-width:' . $breite . 'px;max-width:' . round($breite * 1.45)
        . 'px" role="img" aria-label="Turnierbaum">' . $svg . '</svg></div>';
}

function sw_ar_runde(string $phase, int $r, int $runden): string {
    if ($phase === 'quali') return $r === $runden ? 'Quali – letzte Runde' : "Quali – Runde $r";
    $rest = $runden - $r;
    return [0 => 'Finale', 1 => 'Halbfinale', 2 => 'Viertelfinale', 3 => 'Achtelfinale'][$rest] ?? "Runde $r";
}

// ---------------------------------------------------------------- Vor der Auslosung (seit 2026-11-20): Zeitplan, Ablauf, Preise, Vorschau-Baum
// Werte wie server/konfig/modules/mod_sw_turnier.conf (Gold in Kupfer je Kämpe, Ruhm je echtem Spieler). Andere Werte:
// wp option update sw_ar_preise '{"Sieger":[1000000,100],"Finale":[500000,50],"Halbfinale":[250000,25],"Teilnahme":[0,10]}' --format=json
const SW_AR_PREISE = ['Sieger' => [1000000, 100], 'Finale' => [500000, 50], 'Halbfinale' => [250000, 25], 'Teilnahme' => [0, 10]];
const SW_AR_EINLADUNG = [5, '18:00'];   // Turnier.Einladung.Wochentag / .Uhrzeit (Freitag 18 Uhr vor der Qualifikation)

function sw_ar_preise(): array {
    $o = get_option('sw_ar_preise');
    if (is_string($o)) $o = json_decode($o, true);
    return is_array($o) && $o ? $o : SW_AR_PREISE;
}

/** Zeitplan als Leiste: Einladung → Anmeldeschluss → Qualifikation → Hauptturnier, der nächste Schritt hervorgehoben. */
function sw_ar_zeitplan(array $t): string {
    $q = (int) $t['quali_start'];
    $ein = (int) $t['einladung'];
    if (!$ein && $q) {   // Freitag vor der Qualifikation
        $d = (new DateTime('@' . $q))->setTimezone(wp_timezone());
        $d->modify('-1 day')->setTime(...array_map('intval', explode(':', SW_AR_EINLADUNG[1])));
        $ein = $d->getTimestamp();
    }
    $schritte = [['Einladung', $ein, 'Briefe an alle Kämpen der Turnierstufe'], ['Anmeldeschluss', (int) $t['anmeldeschluss'], 'dann wird ausgelost'],
        ['Qualifikation', $q, 'die übrigen Teams um die freien Plätze'], ['Hauptturnier', (int) $t['haupt_start'], 'Viertelfinale bis Finale']];
    $now = time();
    $naechst = null;
    foreach ($schritte as $i => $x) if ($x[1] > $now) { $naechst = $i; break; }
    $h = '<ol class="ar-plan">';
    foreach ($schritte as $i => [$name, $ts, $txt]) {
        if (!$ts) continue;
        $cls = $ts <= $now ? 'is-vorbei' : ($i === $naechst ? 'is-jetzt' : '');
        $h .= '<li class="' . $cls . '"><span class="ar-plan-name">' . esc_html($name) . '</span><b>' . esc_html(wp_date('D, j. M · H:i', $ts)) . ' Uhr</b>'
            . ($i === $naechst ? '<span class="ar-plan-bis">in ' . esc_html(human_time_diff($now, $ts)) . '</span>' : '<span class="ar-plan-txt">' . esc_html($txt) . '</span>') . '</li>';
    }
    return $h . '</ol>';
}

function sw_ar_ablauf(array $t): string {
    $feld = (int) $t['feld'] ?: 8;
    $ges = (int) $t['gesetzt'] ?: 4;
    $stufe = function_exists('sw_wg_stand') ? (string) sw_wg_stand()['stufe'] : '';
    $karten = implode(', ', array_slice(array_values(SW_AR_KARTEN), 0, 3));
    $h = '<div class="ar-info">';
    $h .= '<div><h3>So läuft’s</h3><ul>'
        . '<li><b>3 gegen 3</b>, K.-o.: Wer verliert, scheidet aus. Gekämpft wird ungewertet – die Arena-Wertung bleibt unberührt.</li>'
        . '<li><b>' . $feld . ' Teams</b> im Hauptturnier: die ' . $ges . ' besten Bot-Teams nach Wertung sind gesetzt, die übrigen Plätze spielt die Qualifikation aus.</li>'
        . '<li>Alle 15 Minuten eine Runde, in ' . esc_html($karten) . ' und den anderen Arenen. Wer nach 10 Minuten nicht da ist, verliert kampflos.</li></ul></div>';
    $h .= '<div><h3>Mitmachen</h3><ul>'
        . '<li>Gruppe aus drei Kämpen' . ($stufe !== '' ? ' auf Stufe ' . esc_html($stufe) : ' auf Höchststufe') . ' – eigene Söldner und Begleiter dürfen mit.</li>'
        . '<li>Als Anführer im Spiel: <code>.turnier anmelden &lt;Teamname&gt;</code> · abmelden mit <code>.turnier abmelden</code>.</li>'
        . '<li>Stand im Spiel: <code>.turnier info</code> und <code>.turnier baum</code>. Kurz vor deinem Kampf ruft dich der Herold.</li></ul></div>';
    $h .= '</div>';
    // Preise
    $h .= '<div class="ar-preise">';
    foreach (sw_ar_preise() as $platz => [$gold, $ruhm]) {
        $extra = $platz === 'Sieger' ? '<small>Titel „Gladiator“ bis zum nächsten Turnier · Wanderpokal</small>' : '';
        $h .= '<div class="ar-preis' . ($platz === 'Sieger' ? ' is-sieger' : '') . '"><span>' . esc_html($platz) . '</span>'
            . ((int) $gold ? '<b>' . esc_html(number_format_i18n(intdiv((int) $gold, 10000))) . ' Gold</b> je Kämpe<br>' : '')
            . '<b>' . (int) $ruhm . ' Ruhm</b> je Spieler' . $extra . '</div>';
    }
    return $h . '</div>';
}

/** Vorschau: So sähe das Hauptturnier aus, wenn jetzt gelost würde (gesetzt = beste volle 3v3-Teams, Rest = Sieger der Qualifikation). */
function sw_ar_vorschau($db, array $t): string {
    $n = sw_lm_db_names();
    $feld = in_array((int) $t['feld'], [4, 8, 16], true) ? (int) $t['feld'] : 8;
    $ges = min($feld, (int) $t['gesetzt'] ?: 4);
    $voll = sw_lm_rows($db, "SELECT t.arenaTeamId, t.name, t.rating FROM {$n['char']}.arena_team t
        WHERE t.type = 3 AND (SELECT COUNT(*) FROM {$n['char']}.arena_team_member m WHERE m.arenaTeamId = t.arenaTeamId) >= 3
        ORDER BY t.rating DESC");
    $angemeldet = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_turnier_team WHERE turnier = " . (int) $t['id'] . " AND art = 'spieler'")[0]['n'] ?? 0);
    if (!$voll && !$angemeldet) return sw_leer('turnier', ['klein' => true]);   // SW-725: leerer Baum aus lauter „Sieger Quali“ sagt nichts
    $teams = [];
    $plaetze = [];
    $q = 0;
    for ($i = 0; $i < $feld; $i++) {
        if ($i < $ges && isset($voll[$i])) { $teams[$i + 1] = ['name' => $voll[$i]['name'] . ' (' . (int) $voll[$i]['rating'] . ')']; }
        else { $teams[$i + 1] = ['name' => 'Sieger Quali ' . (++$q)]; }
        $plaetze[] = $i + 1;
    }
    // Setzliste wie üblich: 1 gegen 8, 4 gegen 5, 2 gegen 7, 3 gegen 6 (gesetzte Teams treffen erst spät aufeinander)
    $ordnung = [1];
    while (count($ordnung) < $feld) { $m = count($ordnung) * 2 + 1; $neu = []; foreach ($ordnung as $x) { $neu[] = $x; $neu[] = $m - $x; } $ordnung = $neu; }
    $runden = (int) log($feld, 2);
    $spiele = [];
    for ($k = 0; $k < $feld / 2; $k++) $spiele[] = ['phase' => 'haupt', 'runde' => 1, 'slot' => $k, 'team_a' => $ordnung[2 * $k], 'team_b' => $ordnung[2 * $k + 1],
        'sieger' => 0, 'status' => 'offen', 'geplant' => 0, 'notiz' => ''];
    for ($r = 2; $r <= $runden; $r++) for ($k = 0; $k < $feld / (2 ** $r); $k++)
        $spiele[] = ['phase' => 'haupt', 'runde' => $r, 'slot' => $k, 'team_a' => 0, 'team_b' => 0, 'sieger' => 0, 'status' => 'offen',
            'geplant' => (int) $t['haupt_start'] + ($r - 1) * 60 * max(15, (int) $t['runden_abstand']), 'notiz' => ''];
    $ges = min($ges, count($voll));
    $inQuali = max(0, count($voll) - $ges) + $angemeldet;
    $h = '<h3>Vorschau: das Hauptturnier, wenn jetzt gelost würde</h3>'
        . '<p class="sw-muted">Gesetzt sind die ' . $ges . ' besten vollen 3v3-Teams nach Arena-Wertung (in Klammern). In der Qualifikation spielen '
        . $inQuali . ' Teams' . ($angemeldet ? ', davon ' . $angemeldet . ' von Spielern,' : '') . ' um ' . max(0, $feld - $ges) . ' Plätze. '
        . 'Ausgelost wird zum Anmeldeschluss – bis dahin kann sich die Wertung noch ändern.</p>';
    return $h . str_replace('class="ar-baum"', 'class="ar-baum is-vorschau"', sw_ar_baum($spiele, $teams, 'haupt', $runden));
}

// ---------------------------------------------------------------- SW-324: Saison, Verlauf, Kämpen, Klassen (aus log_arena_fights / log_arena_memberstats)
const SW_AR_KLASSE_ICON = [1 => 'warrior', 2 => 'paladin', 3 => 'hunter', 4 => 'rogue', 5 => 'priest', 6 => 'deathknight', 7 => 'shaman', 8 => 'mage',
    9 => 'warlock', 11 => 'druid'];
const SW_AR_ART_ICON = [2 => 'achievement_arena_2v2_7', 3 => 'achievement_arena_3v3_7', 5 => 'achievement_arena_5v5_7'];
const SW_AR_KARTEN_TXT = [
    559 => 'Der Ring der Prüfungen in Nagrand: offene Grube, vier Steinsäulen als Deckung.',
    562 => 'Hoch über dem Schergrat: zwei Ebenen, eine Brücke in der Mitte, steile Abgänge.',
    572 => 'Zwischen den Trümmern der alten Hauptstadt, ein Grabmal in der Mitte bricht die Sicht.',
    617 => 'Unter Dalaran: Röhren, Wasser und ein Wasserfall in der Mitte, der Kämpfer zurückstößt.',
    618 => 'Mitten in Orgrimmar: Säulen und Feuer kommen und gehen, die Deckung wechselt ständig.',
];

function sw_ar_icon(string $name, int $px = 18, string $alt = '', string $groesse = 'medium'): string {
    return '<img class="ar-ic" src="' . esc_url(home_url('/zam/images/wow/icons/' . $groesse . '/' . $name . '.jpg')) . '" width="' . $px . '" height="' . $px
        . '" alt="' . esc_attr($alt) . '" loading="lazy">';
}

/** Kämpe mit Klassensymbol; echte Spieler für Gäste ohne Namen (wie sw_ar_name). $nurIcon: nur das Symbol, Name im Hinweis. */
function sw_ar_kaempe(?array $c, bool $nurIcon = false): string {
    if (!$c) return '<span class="sw-muted">?</span>';
    $kl = (int) $c['class'];
    $anon = !(int) $c['bot'] && !is_user_logged_in();
    $kname = SW_P_CLASS[$kl][0] ?? '';
    $ic = isset(SW_AR_KLASSE_ICON[$kl]) ? sw_ar_icon('classicon_' . SW_AR_KLASSE_ICON[$kl], 18, $kname) : '';
    if ($nurIcon) return '<span class="ar-k ar-k-ic" title="' . esc_attr(($anon ? 'ein Abenteurer' : $c['name']) . ($kname ? ' · ' . $kname : '')) . '">' . $ic . '</span>';
    return '<span class="ar-k">' . $ic . sw_ar_name($c) . '</span>';
}

function sw_ar_url(array $args = []): string {
    $basis = get_permalink() ?: home_url('/arena/');
    return add_query_arg($args, remove_query_arg(['team', 'turnier'], $basis));
}

function sw_ar_team_link(int $id, string $name): string {
    return $id ? '<a class="ar-team" href="' . esc_url(sw_ar_url(['team' => $id])) . '">' . esc_html($name) . '</a>' : esc_html($name ?: '?');
}

function sw_ar_dauer_txt(int $s): string {
    return $s ? sprintf('%d:%02d', intdiv($s, 60), $s % 60) : '–';
}

function sw_ar_quote(int $s, int $n): string {
    if (!$n) return '<span class="sw-muted">–</span>';
    $p = (int) round(100 * $s / $n);
    return '<span class="ar-quote"><span class="ar-quote-bar"><i style="width:' . $p . '%"></i></span><b>' . $p . ' %</b></span>';
}

/** Zwischengespeicherte Saisonzahlen (5 min): Verlauf je Team, Serien, Tage, Klassen, Kämpen. Namen kommen erst beim Ausgeben dazu. */
function sw_ar_daten($db): array {
    $d = get_transient('sw_ar_daten_v1');
    if (is_array($d)) return $d;
    $c = sw_lm_db_names()['char'];
    $vor = defined('SW_ARENA_VORBEREITUNG') ? SW_ARENA_VORBEREITUNG : 60;
    $d = ['saison' => (int) (sw_lm_rows($db, "SELECT season_id FROM $c.active_arena_season LIMIT 1")[0]['season_id'] ?? 0)];
    $s = sw_lm_rows($db, "SELECT COUNT(*) AS n, UNIX_TIMESTAMP(MIN(time)) AS a, SUM(time >= NOW() - INTERVAL 7 DAY) AS n7,
        AVG(IF(duration > $vor, duration - $vor, NULL)) AS dauer FROM $c.log_arena_fights")[0] ?? [];
    $d['kaempfe'] = (int) ($s['n'] ?? 0);
    $d['kaempfe7'] = (int) ($s['n7'] ?? 0);
    $d['start'] = (int) ($s['a'] ?? 0);
    $d['dauer'] = (int) round((float) ($s['dauer'] ?? 0));
    $d['kaempen'] = (int) (sw_lm_rows($db, "SELECT COUNT(DISTINCT guid) AS n FROM $c.arena_team_member")[0]['n'] ?? 0);
    // Kämpfe je Tag und Art, letzte 14 Tage
    $d['tage'] = [];
    foreach (sw_lm_rows($db, "SELECT DATE(time) AS t, type, COUNT(*) AS n FROM $c.log_arena_fights WHERE time >= CURDATE() - INTERVAL 13 DAY GROUP BY t, type") as $r)
        $d['tage'][$r['t']][(int) $r['type']] = (int) $r['n'];
    // Wertungsverlauf, Serien und Trend über 7 Tage je Team
    $ser = $serie = $best = $alt = [];
    $grenze = time() - 7 * 86400;
    foreach (sw_lm_rows($db, "SELECT UNIX_TIMESTAMP(time) AS ts, winner, loser, winner_tr AS wv, loser_tr AS lv,
            CAST(winner_tr AS SIGNED) + winner_tr_change AS wn, CAST(loser_tr AS SIGNED) + loser_tr_change AS ln FROM $c.log_arena_fights ORDER BY fight_id") as $r) {
        foreach ([[(int) $r['winner'], (int) $r['wv'], (int) $r['wn'], true], [(int) $r['loser'], (int) $r['lv'], (int) $r['ln'], false]] as [$t, $v, $nach, $sieg]) {
            if (!$t) continue;
            if (!isset($ser[$t])) $ser[$t] = [$v];
            $ser[$t][] = $nach;
            if ((int) $r['ts'] < $grenze) $alt[$t] = $nach;
            elseif (!isset($alt[$t])) $alt[$t] = $v;
            $serie[$t] = $sieg ? ($serie[$t] ?? 0) + 1 : 0;
            $best[$t] = max($best[$t] ?? 0, $serie[$t]);
        }
    }
    $d['verlauf'] = [];
    foreach ($ser as $t => $p) {
        $n = count($p);
        if ($n > 48) { $q = []; for ($i = 0; $i < 48; $i++) $q[] = $p[(int) round($i * ($n - 1) / 47)]; $p = $q; }
        $d['verlauf'][$t] = $p;
    }
    $d['serie'] = $serie;
    $d['best'] = $best;
    $d['trend'] = [];
    foreach ($alt as $t => $v) $d['trend'][$t] = (int) end($ser[$t]) - $v;
    // Klassen: Einsätze, Siege, Durchschnitt je Kampf
    $d['klassen'] = sw_lm_rows($db, "SELECT ch.class, COUNT(*) AS n, COUNT(DISTINCT m.guid) AS k, SUM(m.team = f.winner) AS s,
            AVG(m.damage) AS sch, AVG(m.heal) AS hl, SUM(m.kblows) AS ts
        FROM $c.log_arena_memberstats m JOIN $c.log_arena_fights f ON f.fight_id = m.fight_id JOIN $c.characters ch ON ch.guid = m.guid
        GROUP BY ch.class");
    // Kämpen: Summen der Saison
    $d['spieler'] = [];
    foreach (sw_lm_rows($db, "SELECT m.guid, COUNT(*) AS n, SUM(m.team = f.winner) AS s, SUM(m.damage) AS sch, SUM(m.heal) AS hl, SUM(m.kblows) AS ts
            FROM $c.log_arena_memberstats m JOIN $c.log_arena_fights f ON f.fight_id = m.fight_id GROUP BY m.guid") as $r)
        $d['spieler'][(int) $r['guid']] = [(int) $r['n'], (int) $r['s'], (int) $r['sch'], (int) $r['hl'], (int) $r['ts']];
    set_transient('sw_ar_daten_v1', $d, 300);
    return $d;
}

/** Kleine Verlaufslinie (Wertung) für die Rangliste. */
function sw_ar_spark(array $p, int $w = 128, int $h = 30): string {
    if (count($p) < 2) return '';
    $mn = min($p); $mx = max($p); $sp = max(1, $mx - $mn);
    $n = count($p);
    $pt = [];
    foreach ($p as $i => $v) $pt[] = round(2 + $i * ($w - 4) / ($n - 1), 1) . ',' . round(3 + ($h - 6) * (1 - ($v - $mn) / $sp), 1);
    [$lx, $ly] = explode(',', end($pt));
    return '<svg class="ar-spark" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true"><polyline points="' . implode(' ', $pt)
        . '"/><circle cx="' . $lx . '" cy="' . $ly . '" r="2.6"/></svg>';
}

/** Große Wertungskurve für die Teamseite: [[ts, wertung], …] */
function sw_ar_kurve(array $pkt): string {
    if (count($pkt) < 2) return '<p class="sw-muted">Noch zu wenige Kämpfe für einen Verlauf.</p>';
    $W = 640; $H = 260; $l = 44; $r = 10; $o = 12; $u = 26;
    $werte = array_column($pkt, 1);
    $mn = (int) floor(min($werte) / 50) * 50; $mx = (int) ceil(max($werte) / 50) * 50;
    if ($mx - $mn < 100) $mx = $mn + 100;
    $t0 = $pkt[0][0]; $t1 = max($t0 + 1, end($pkt)[0]);
    $n = count($pkt);
    $x = fn($i) => round($l + $i * ($W - $l - $r) / ($n - 1), 1);    // gleichmäßig je Kampf, Datum darunter
    $y = fn($v) => round($o + ($H - $o - $u) * (1 - ($v - $mn) / ($mx - $mn)), 1);
    $g = '';
    $schritt = max(50, (int) (ceil(($mx - $mn) / 4 / 50) * 50));
    for ($v = $mn; $v <= $mx; $v += $schritt) $g .= '<line class="ar-gl" x1="' . $l . '" x2="' . ($W - $r) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/><text class="ar-ax" x="' . ($l - 6) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . $v . '</text>';
    foreach ([0, (int) (($n - 1) / 2), $n - 1] as $j => $i)
        $g .= '<text class="ar-ax" x="' . $x($i) . '" y="' . ($H - 6) . '" text-anchor="' . ['start', 'middle', 'end'][$j] . '">' . esc_html(wp_date('j. M', $pkt[$i][0])) . '</text>';
    $pt = [];
    foreach ($pkt as $i => [$ts, $v]) $pt[] = $x($i) . ',' . $y($v);
    $flaeche = $x(0) . ',' . ($H - $u) . ' ' . implode(' ', $pt) . ' ' . $x($n - 1) . ',' . ($H - $u);
    $hi = array_search(max($werte), $werte, true);
    return '<svg class="ar-kurve" viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="Wertungsverlauf">' . $g
        . '<polygon class="ar-kurve-fl" points="' . $flaeche . '"/><polyline class="ar-kurve-ln" points="' . implode(' ', $pt) . '"/>'
        . '<circle class="ar-kurve-hi" cx="' . $x($hi) . '" cy="' . $y($werte[$hi]) . '" r="4"><title>Höchststand ' . (int) $werte[$hi] . '</title></circle>'
        . '<circle class="ar-kurve-pt" cx="' . $x($n - 1) . '" cy="' . $y(end($werte)) . '" r="4.5"><title>jetzt ' . (int) end($werte) . '</title></circle></svg>';
}

/** Abschnitt im Metallrahmen mit Band und Medaillon. */
function sw_ar_sek(string $titel, string $inhalt, string $icon = '', string $sub = '', string $cls = '', string $id = ''): string {
    return '<section class="ar-sek ' . esc_attr($cls) . '"' . ($id ? ' id="' . esc_attr($id) . '"' : '') . '><h2 class="ar-band"><span class="ar-med">'
        . ($icon ? sw_ar_icon($icon, 22) : '') . '</span><span>' . esc_html($titel) . ($sub ? ' <small>' . esc_html($sub) . '</small>' : '') . '</span></h2>'
        . '<div class="ar-sek-in">' . $inhalt . '</div></section>';
}

function sw_ar_teams($db, int $typ = 0, string $where = ''): array {
    $c = sw_lm_db_names()['char'];
    return sw_lm_rows($db, "SELECT arenaTeamId, name, type, rating, seasonGames, seasonWins, weekGames, weekWins, captainGuid FROM $c.arena_team
        WHERE 1" . ($typ ? " AND type = $typ" : '') . ($where ? " AND $where" : '') . " ORDER BY rating DESC, seasonWins DESC");
}

/** guid-Liste je Team für die angegebenen Team-IDs. */
function sw_ar_mitglieder($db, array $ids): array {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) return [];
    $c = sw_lm_db_names()['char'];
    $mit = [];
    foreach (sw_lm_rows($db, "SELECT m.arenaTeamId, m.guid FROM $c.arena_team_member m LEFT JOIN $c.arena_team t ON t.arenaTeamId = m.arenaTeamId
            WHERE m.arenaTeamId IN (" . implode(',', $ids) . ") ORDER BY (m.guid = t.captainGuid) DESC, m.personalRating DESC") as $m)
        $mit[(int) $m['arenaTeamId']][] = (int) $m['guid'];
    return $mit;
}

// ---------------------------------------------------------------- Abschnitte
function sw_ar_saison_html(array $d, $db): string {
    $c = sw_lm_db_names()['char'];
    $teams = sw_ar_teams($db);
    if (!$d['kaempfe']) {   // SW-725
        $n = count($teams);
        return sw_ar_sek('Arena-Saison', sw_leer('arena', $n ? ['text' => ($n === 1 ? 'Ein Team hat sich schon gegründet' : $n . ' Teams haben sich schon gegründet')
            . ', gekämpft hat noch keines. Wer die erste Wertung holt, steht hier ganz oben.'] : []), 'achievement_arena_2v2_7', 'Saison ' . ($d['saison'] ?: 1), 'ar-sek-saison', 'saison');
    }
    $jeArt = [];
    foreach ($teams as $t) $jeArt[(int) $t['type']] = ($jeArt[(int) $t['type']] ?? 0) + 1;
    $namen = array_column($teams, 'name', 'arenaTeamId');
    $art = array_column($teams, 'type', 'arenaTeamId');
    $tr = array_intersect_key($d['trend'], $namen);
    $auf = $tr && max($tr) > 0 ? array_keys($tr, max($tr))[0] : 0;
    $top = $teams[0] ?? null;
    $bs = $d['best'] ? array_keys($d['best'], max($d['best']))[0] : 0;
    $kacheln = [
        ['Arena-Saison', (string) ($d['saison'] ?: 1), $d['start'] ? 'läuft seit ' . wp_date('j. F', $d['start']) : 'gerade begonnen'],
        ['Gewertete Kämpfe', number_format_i18n($d['kaempfe']), number_format_i18n($d['kaempfe7']) . ' in den letzten 7 Tagen'],
        ['Teams', (string) count($teams), implode(' · ', array_map(fn($a) => ($jeArt[$a] ?? 0) . '× ' . $a . 'v' . $a, [2, 3, 5]))],
        ['Kämpen', number_format_i18n($d['kaempen']), 'in Arenateams'],
        ['Ø Kampfdauer', sw_ar_dauer_txt($d['dauer']), 'Minuten, ohne Vorbereitung'],
        ['Höchste Wertung', $top ? (string) (int) $top['rating'] : '–', $top ? $top['name'] . ' · ' . (int) $top['type'] . 'v' . (int) $top['type'] : ''],
        ['Längste Siegesserie', $bs ? (string) (int) $d['best'][$bs] : '–', $bs ? ($namen[$bs] ?? 'aufgelöstes Team') . (isset($art[$bs]) ? ' · ' . $art[$bs] . 'v' . $art[$bs] : '') : ''],
        ['Aufsteiger der Woche', $auf ? '+' . (int) $tr[$auf] : '–', $auf ? $namen[$auf] . ' · ' . $art[$auf] . 'v' . $art[$auf] : 'keiner in 7 Tagen'],
    ];
    $h = '<div class="ar-zahlen">';
    foreach ($kacheln as $i => [$k, $v, $s]) {
        $h .= '<div class="ar-zahl"><span>' . esc_html($k) . '</span><b>' . esc_html($v) . '</b><small>' . esc_html($s) . '</small></div>';
    }
    $h .= '</div>';
    // Kämpfe je Tag (14 Tage), gestapelt nach Art
    $tage = [];
    for ($i = 13; $i >= 0; $i--) { $t = wp_date('Y-m-d', time() - $i * 86400); $tage[$t] = $d['tage'][$t] ?? []; }
    $mx = max(1, max(array_map('array_sum', $tage)));
    $W = 560; $H = 200; $u = 22; $bw = ($W - 10) / 14;
    $svg = '';
    $j = 0;
    foreach ($tage as $t => $a) {
        $x = 5 + $j * $bw; $y0 = $H - $u;
        foreach ([2, 3, 5] as $art) {
            $n = $a[$art] ?? 0;
            if (!$n) continue;
            $hh = ($H - $u - 14) * $n / $mx;
            $y0 -= $hh;
            $svg .= '<rect class="ar-b' . $art . '" x="' . round($x + 4, 1) . '" y="' . round($y0, 1) . '" width="' . round($bw - 8, 1) . '" height="' . round($hh, 1) . '"><title>'
                . esc_html(wp_date('D, j. M', strtotime($t . ' 12:00')) . ': ' . $n . ' × ' . $art . 'v' . $art) . '</title></rect>';
        }
        $sum = array_sum($a);
        if ($sum) $svg .= '<text class="ar-ax" x="' . round($x + $bw / 2, 1) . '" y="' . round($y0 - 4, 1) . '" text-anchor="middle">' . $sum . '</text>';
        if ($j % 2 === 1 || $j === 13) $svg .= '<text class="ar-ax" x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 6) . '" text-anchor="middle">' . esc_html(wp_date('j.n.', strtotime($t . ' 12:00'))) . '</text>';
        $j++;
    }
    if (!array_sum(array_map('array_sum', $tage))) {
        $h .= '<div class="ar-tage"><h3>Kämpfe je Tag <small>letzte 14 Tage</small></h3><p class="sw-muted">In den letzten 14 Tagen gab es keinen gewerteten Kampf.</p></div>';
        return sw_ar_sek('Arena-Saison', '<div class="ar-saison">' . $h . '</div>', 'achievement_arena_2v2_7', '', 'ar-sek-saison', 'saison');
    }
    $h .= '<div class="ar-tage"><h3>Kämpfe je Tag <small>letzte 14 Tage</small></h3><svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" role="img" aria-label="Kämpfe je Tag">'
        . '<line class="ar-gl" x1="0" x2="' . $W . '" y1="' . ($H - $u) . '" y2="' . ($H - $u) . '"/>' . $svg . '</svg>'
        . '<p class="ar-leg"><i class="ar-b2"></i>2 gegen 2 <i class="ar-b3"></i>3 gegen 3 <i class="ar-b5"></i>5 gegen 5</p></div>';
    return sw_ar_sek('Arena-Saison', '<div class="ar-saison">' . $h . '</div>', 'achievement_arena_2v2_7', '', 'ar-sek-saison', 'saison');
}

function sw_ar_rangliste_html($db, array $d): string {
    $tabs = $panels = '';
    $erstes = true;
    foreach ([3 => '3 gegen 3', 2 => '2 gegen 2', 5 => '5 gegen 5'] as $typ => $label) {
        $rows = array_slice(sw_ar_teams($db, $typ), 0, 20);
        if (!$rows) continue;
        $mit = sw_ar_mitglieder($db, array_column($rows, 'arenaTeamId'));
        $chars = sw_ar_chars($db, $mit ? array_merge(...array_values($mit)) : []);
        $id = 'ar-liga-' . $typ;
        $tabs .= '<input type="radio" name="ar-liga" id="' . $id . '" class="ar-tab-in"' . ($erstes ? ' checked' : '') . '><label for="' . $id . '" class="ar-tab-lb">'
            . sw_ar_icon(SW_AR_ART_ICON[$typ], 20) . esc_html($label) . ' <small>' . count($rows) . '</small></label>';
        $p = '<div class="ar-tab-pn ar-tab-pn-' . $typ . '">';
        if (!array_sum(array_column($rows, 'seasonGames'))) $p .= '<p class="sw-muted">In dieser Liga wurde in der laufenden Saison noch nicht gekämpft.</p>';
        $p .= '<div class="ar-scroll"><table class="ar-tab ar-rang"><thead><tr><th>#</th><th>Team und Kämpen</th><th class="ar-r">Wertung</th><th class="ar-opt">Verlauf</th>'
            . '<th class="ar-r"><span class="ar-lang">Siege : Niederlagen</span><span class="ar-kurz">S : N</span></th><th class="ar-opt">Siegquote</th><th class="ar-opt ar-r">Serie</th></tr></thead><tbody>';
        foreach ($rows as $i => $r) {
            $tid = (int) $r['arenaTeamId'];
            $sp = (int) $r['seasonGames']; $si = (int) $r['seasonWins'];
            $tr = $d['trend'][$tid] ?? 0;
            $serie = (int) ($d['serie'][$tid] ?? 0);
            $mn = array_map(fn($g) => sw_ar_kaempe($chars[$g] ?? null), $mit[$tid] ?? []);
            $p .= '<tr' . ($i < 3 && $sp ? ' class="ar-top ar-top-' . ($i + 1) . '"' : '') . '><td class="ar-platz">' . ($i + 1) . '</td><td><b>' . sw_ar_team_link($tid, $r['name']) . '</b>'
                . '<div class="ar-mit">' . implode('', $mn) . '</div></td><td class="ar-r ar-wert"><b>' . (int) $r['rating'] . '</b>'
                . ($tr ? '<small class="' . ($tr > 0 ? 'ar-auf' : 'ar-ab') . '" title="Veränderung in 7 Tagen">' . ($tr > 0 ? '▲ +' : '▼ ') . $tr . '</small>' : '') . '</td>'
                . '<td class="ar-opt">' . sw_ar_spark($d['verlauf'][$tid] ?? []) . '</td><td class="ar-r">' . $si . ' : ' . ($sp - $si) . '</td><td class="ar-opt">' . sw_ar_quote($si, $sp)
                . '</td><td class="ar-opt ar-r">' . ($serie >= 2 ? '<span class="ar-serie" title="Siege in Folge">' . $serie . ' ×</span>' : '–') . '</td></tr>';
        }
        $p .= '</tbody></table></div></div>';
        $panels .= $p;
        $erstes = false;
    }
    if (!$tabs) return '';
    return sw_ar_sek('Arena-Rangliste', '<div class="ar-tabs">' . $tabs . $panels . '</div><p class="ar-fuss sw-muted">Klick auf ein Team zeigt Mitglieder, Wertungsverlauf, Bilanz gegen jeden Gegner und die Turniere. ▲/▼ ist die Veränderung der letzten 7 Tage.</p>',
        'achievement_arena_3v3_7', 'Saison ' . ($d['saison'] ?: 1), 'ar-sek-rang', 'rangliste');
}

/** Letzte gewertete Kämpfe, optional nur eines Teams. */
function sw_ar_kaempfe_html($db, int $team = 0, int $limit = 10): string {
    $c = sw_lm_db_names()['char'];
    $kf = sw_lm_rows($db, "SELECT f.fight_id, UNIX_TIMESTAMP(f.time) AS ts, f.type, f.duration, f.winner, f.loser, f.winner_tr, f.loser_tr, f.winner_tr_change, f.loser_tr_change,
            tw.name AS sieger, tl.name AS verlierer FROM $c.log_arena_fights f
            LEFT JOIN $c.arena_team tw ON tw.arenaTeamId = f.winner LEFT JOIN $c.arena_team tl ON tl.arenaTeamId = f.loser"
        . ($team ? " WHERE f.winner = $team OR f.loser = $team" : '') . " ORDER BY f.fight_id DESC LIMIT $limit");
    if (!$kf) return '<p class="sw-muted">Noch keine gewerteten Kämpfe.</p>';
    $st = [];
    foreach (sw_lm_rows($db, "SELECT fight_id, guid, team, damage, heal, kblows FROM $c.log_arena_memberstats WHERE fight_id IN ("
            . implode(',', array_map(fn($f) => (int) $f['fight_id'], $kf)) . ")") as $m) $st[(int) $m['fight_id']][] = $m;
    $chars = sw_ar_chars($db, array_merge([], ...array_map(fn($x) => array_column($x, 'guid'), array_values($st ?: [[]]))));
    $h = '<div class="ar-scroll"><table class="ar-tab ar-kf"><thead><tr><th class="ar-opt">Wann</th><th class="ar-opt">Art</th><th>Sieger</th><th>Verlierer</th><th class="ar-opt ar-r">Dauer</th><th class="ar-opt">Bester Kämpe</th></tr></thead><tbody>';
    foreach ($kf as $f) {
        $fid = (int) $f['fight_id'];
        $seite = function (int $tid) use ($st, $fid, $chars) {
            $o = '';
            foreach ($st[$fid] ?? [] as $m) if ((int) $m['team'] === $tid) $o .= sw_ar_kaempe($chars[(int) $m['guid']] ?? null, true);
            return $o ? '<span class="ar-mit-ic">' . $o . '</span>' : '';
        };
        $bester = null;
        foreach ($st[$fid] ?? [] as $m) if (!$bester || (int) $m['damage'] + (int) $m['heal'] > (int) $bester['damage'] + (int) $bester['heal']) $bester = $m;
        $w = (int) $f['winner']; $l = (int) $f['loser'];
        $wir = $team ? ($w === $team ? ' ar-sieg' : ' ar-nied') : '';
        $h .= '<tr class="' . trim($wir) . '"><td class="ar-wann ar-opt">' . esc_html(wp_date('D, H:i', (int) $f['ts'])) . '</td><td class="ar-opt">' . (int) $f['type'] . 'v' . (int) $f['type'] . '</td>'
            . '<td><b>' . sw_ar_team_link($w, (string) $f['sieger']) . '</b> ' . $seite($w) . '<small class="ar-auf">' . (int) $f['winner_tr'] . ' +' . (int) $f['winner_tr_change'] . '</small></td>'
            . '<td>' . sw_ar_team_link($l, (string) $f['verlierer']) . ' ' . $seite($l) . '<small class="ar-ab">' . (int) $f['loser_tr'] . ' ' . (int) $f['loser_tr_change'] . '</small>'
            . '<span class="ar-zeit-m" hidden>' . esc_html(wp_date('D, H:i', (int) $f['ts'])) . ' · ' . (int) $f['type'] . 'v' . (int) $f['type'] . '</span></td>'
            . '<td class="ar-opt ar-r">' . sw_ar_dauer_txt(sw_arena_dauer($f['duration'])) . '</td><td class="ar-opt">'
            . ($bester ? sw_ar_kaempe($chars[(int) $bester['guid']] ?? null) . ' <small>' . number_format_i18n((int) $bester['damage']) . ' Schaden'
                . ((int) $bester['heal'] ? ', ' . number_format_i18n((int) $bester['heal']) . ' Heilung' : '') . '</small>' : '–') . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
}

function sw_ar_bestenliste_html($db, array $d): string {
    $chars = sw_ar_chars($db, array_keys($d['spieler']));
    $sp = array_intersect_key($d['spieler'], $chars);        // gelöschte Charaktere fallen heraus
    if (!$sp) return '';
    $listen = [
        ['Todesstöße', 'ability_warrior_decisivestrike', fn($v) => $v[4], fn($v) => number_format_i18n($v[4])],
        ['Schaden', 'ability_dualwield', fn($v) => $v[2], fn($v) => number_format_i18n($v[2])],
        ['Heilung', 'spell_holy_flashheal', fn($v) => $v[3], fn($v) => number_format_i18n($v[3])],
        ['Siegquote', 'achievement_featsofstrength_gladiator_08', fn($v) => $v[0] >= 20 ? $v[1] / $v[0] : -1, fn($v) => round(100 * $v[1] / max(1, $v[0])) . ' %'],
    ];
    $top = [];
    foreach ($listen as $i => [, , $wert]) {
        $l = array_filter($sp, fn($v) => $wert($v) > 0);
        uasort($l, fn($a, $b) => $wert($b) <=> $wert($a));
        $top[$i] = array_slice($l, 0, 5, true);
    }
    $h = '<div class="ar-best">';
    foreach ($listen as $i => [$titel, $icon, $wert, $txt]) {
        if (!$top[$i]) continue;
        $h .= '<div class="ar-best-k"><h3>' . sw_ar_icon($icon, 22) . esc_html($titel) . ($titel === 'Siegquote' ? ' <small>ab 20 Kämpfen</small>' : '') . '</h3><ol>';
        foreach ($top[$i] as $g => $v)
            $h .= '<li>' . sw_ar_kaempe($chars[$g] ?? null) . '<b>' . esc_html($txt($v)) . '</b><small>' . $v[0] . ' Kämpfe</small></li>';
        $h .= '</ol></div>';
    }
    return sw_ar_sek('Bestenliste der Kämpen', $h . '</div><p class="ar-fuss sw-muted">Summen aller gewerteten Kämpfe dieser Saison, nur Kämpen, die es noch gibt.</p>', 'achievement_featsofstrength_gladiator_08', '', 'ar-sek-best', 'kaempen');
}

function sw_ar_klassen_html(array $d): string {
    $kl = array_filter($d['klassen'], fn($r) => (int) $r['n'] > 0 && isset(SW_P_CLASS[(int) $r['class']]));
    if (!$kl) return '';
    usort($kl, fn($a, $b) => ($b['s'] / $b['n']) <=> ($a['s'] / $a['n']));
    $mxS = max(array_map(fn($r) => (float) $r['sch'], $kl)) ?: 1;
    $mxH = max(array_map(fn($r) => (float) $r['hl'], $kl)) ?: 1;
    $h = '<div class="ar-scroll"><table class="ar-tab ar-kl"><thead><tr><th>Klasse</th><th class="ar-r ar-opt">Kämpen</th><th class="ar-r">Einsätze</th><th>Siegquote</th>'
        . '<th class="ar-opt">Ø Schaden</th><th class="ar-opt">Ø Heilung</th><th class="ar-r ar-opt">Todesstöße</th></tr></thead><tbody>';
    foreach ($kl as $r) {
        $k = (int) $r['class'];
        [$name, $farbe] = SW_P_CLASS[$k];
        $h .= '<tr><td><span class="ar-k">' . (isset(SW_AR_KLASSE_ICON[$k]) ? sw_ar_icon('classicon_' . SW_AR_KLASSE_ICON[$k], 20, $name) : '') . '<b style="color:' . esc_attr($farbe) . '">' . esc_html($name) . '</b></span></td>'
            . '<td class="ar-r ar-opt">' . (int) $r['k'] . '</td><td class="ar-r">' . number_format_i18n((int) $r['n']) . '</td><td>' . sw_ar_quote((int) $r['s'], (int) $r['n']) . '</td>'
            . '<td class="ar-opt"><span class="ar-balken"><i style="width:' . round(100 * $r['sch'] / $mxS) . '%;background:' . esc_attr($farbe) . '"></i></span>' . number_format_i18n((float) $r['sch']) . '</td>'
            . '<td class="ar-opt"><span class="ar-balken"><i style="width:' . round(100 * $r['hl'] / $mxH) . '%;background:' . esc_attr($farbe) . '"></i></span>' . number_format_i18n((float) $r['hl']) . '</td>'
            . '<td class="ar-r ar-opt">' . number_format_i18n((int) $r['ts']) . '</td></tr>';
    }
    return sw_ar_sek('Klassen in der Arena', $h . '</tbody></table></div><p class="ar-fuss sw-muted">Ein Einsatz ist ein Kämpe in einem gewerteten Kampf. Schaden und Heilung im Schnitt je Kampf.</p>',
        'inv_misc_book_11', '', 'ar-sek-kl', 'klassen');
}

function sw_ar_arenen_html($db): string {
    $c = sw_lm_db_names()['char'];
    $zahl = [];
    foreach (sw_lm_rows($db, "SELECT s.karte, COUNT(*) AS n FROM $c.sw_turnier_spiel s JOIN $c.sw_turnier u ON u.id = s.turnier
            WHERE u.test = 0 AND s.karte > 0 AND s.status = 'beendet' GROUP BY s.karte") as $r) $zahl[(int) $r['karte']] = (int) $r['n'];
    $h = '<ul class="ar-arenen">';
    foreach (SW_AR_KARTEN as $id => $name) {
        $n = $zahl[$id] ?? 0;
        $h .= '<li><b>' . esc_html($name) . '</b><span>' . esc_html(SW_AR_KARTEN_TXT[$id] ?? '') . '</span><small>' . ($n ? $n . ' Turnierkampf' . ($n === 1 ? '' : 'e') : 'noch kein Turnierkampf') . '</small></li>';
    }
    return sw_ar_sek('Die Arenen', $h . '</ul><p class="ar-fuss sw-muted">Gezählt sind die Turnierkämpfe. Bei gewerteten Kämpfen hält das Protokoll die Arena nicht fest.</p>',
        'achievement_arena_5v5_7', '', 'ar-sek-arenen', 'arenen');
}

/** Letztes entschiedenes Turnier im Detail (Baum, Sieger, beste Kämpen) und Ruhmeshalle aller Sieger. */
function sw_ar_archiv_html($db, int $ohne = 0): string {
    $c = sw_lm_db_names()['char'];
    $hall = sw_lm_rows($db, "SELECT u.id, u.name, u.beendet, u.haupt_runden, u.quali_runden, t.name AS team, t.arena_team, t.mitglieder FROM $c.sw_turnier u
        JOIN $c.sw_turnier_team t ON t.id = u.sieger WHERE u.status = 'beendet' AND u.test = 0 ORDER BY u.id DESC LIMIT 20");
    if (!$hall) return '';
    $h = '';
    $letzt = $hall[0];
    $lid = (int) $letzt['id'];
    if ($lid !== $ohne) {
        $teams = [];
        foreach (sw_lm_rows($db, "SELECT * FROM $c.sw_turnier_team WHERE turnier = $lid") as $r) $teams[(int) $r['id']] = $r;
        $spiele = sw_lm_rows($db, "SELECT * FROM $c.sw_turnier_spiel WHERE turnier = $lid ORDER BY phase, runde, slot");
        $kp = sw_lm_rows($db, "SELECT k.guid, COUNT(*) AS n, SUM(k.schaden) AS sch, SUM(k.heilung) AS hl, SUM(k.todesstoesse) AS ts FROM $c.sw_turnier_kaempfer k
            JOIN $c.sw_turnier_spiel s ON s.id = k.spiel WHERE s.turnier = $lid GROUP BY k.guid");
        $g = array_column($kp, 'guid');
        foreach ($hall as $x) foreach (explode(',', $x['mitglieder']) as $m) $g[] = (int) $m;
        $chars = sw_ar_chars($db, $g);
        $h .= '<div class="ar-archiv"><div class="ar-archiv-baum"><h3>' . esc_html($letzt['name']) . ' <small>Hauptturnier</small></h3>'
            . sw_ar_baum($spiele, $teams, 'haupt', (int) $letzt['haupt_runden']) . '</div><div class="ar-archiv-info">';
        $ehren = [['Meister des Schadens', 'sch', 'Schaden'], ['Bester Heiler', 'hl', 'Heilung'], ['Meiste Todesstöße', 'ts', 'Todesstöße']];
        $h .= '<ul class="ar-ehren">';
        foreach ($ehren as [$titel, $feld, $einheit]) {
            if (!$kp) break;
            usort($kp, fn($a, $b) => (int) $b[$feld] <=> (int) $a[$feld]);
            if (!(int) $kp[0][$feld]) continue;
            $h .= '<li><span class="ar-ehren-t">' . esc_html($titel) . '</span>' . sw_ar_kaempe($chars[(int) $kp[0]['guid']] ?? null) . ' <small>' . number_format_i18n((int) $kp[0][$feld]) . ' ' . esc_html($einheit) . ' in ' . (int) $kp[0]['n'] . ' Kämpfen</small></li>';
        }
        $h .= '</ul>';
        $h .= '<p><a href="' . esc_url(sw_ar_url(['turnier' => $lid])) . '">Ganzes Turnier mit Qualifikation und allen Mannschaften ansehen →</a></p></div></div>';
    } else {
        $chars = sw_ar_chars($db, array_merge(...array_map(fn($x) => array_map('intval', explode(',', $x['mitglieder'])), $hall)));
    }
    $h .= '<h3>Ruhmeshalle</h3><div class="ar-scroll"><table class="ar-tab ar-halle"><thead><tr><th>Turnier</th><th>Gladiatoren</th><th>Kämpen</th></tr></thead><tbody>';
    foreach ($hall as $x) {
        $mn = array_map(fn($m) => sw_ar_kaempe($chars[(int) $m] ?? null), explode(',', $x['mitglieder']));
        $h .= '<tr><td><a href="' . esc_url(sw_ar_url(['turnier' => (int) $x['id']])) . '">' . esc_html($x['name']) . '</a></td><td><b>'
            . sw_ar_team_link((int) $x['arena_team'], $x['team']) . '</b></td><td><div class="ar-mit">' . implode('', $mn) . '</div></td></tr>';
    }
    $h .= '</tbody></table></div>';
    return sw_ar_sek('Turnierarchiv', $h, 'inv_misc_trophy_argent', count($hall) . ' entschieden', 'ar-sek-archiv', 'archiv');
}

/** Titelverteidiger aus dem letzten entschiedenen Turnier für den Kopf. */
function sw_ar_gladiator_html($db, int $ohne): string {
    $c = sw_lm_db_names()['char'];
    $x = sw_lm_rows($db, "SELECT u.id, u.name, u.beendet, t.id AS tid, t.name AS team, t.arena_team, t.mitglieder FROM $c.sw_turnier u JOIN $c.sw_turnier_team t ON t.id = u.sieger
        WHERE u.status = 'beendet' AND u.test = 0 ORDER BY u.id DESC LIMIT 1")[0] ?? null;
    if (!$x || (int) $x['id'] === $ohne) return '';
    $fin = sw_lm_rows($db, "SELECT IF(s.team_a = {$x['tid']}, s.team_b, s.team_a) AS geg FROM $c.sw_turnier_spiel s
        WHERE s.turnier = {$x['id']} AND s.phase = 'haupt' ORDER BY s.runde DESC LIMIT 1")[0]['geg'] ?? 0;
    $gegner = $fin ? (sw_lm_rows($db, "SELECT name FROM $c.sw_turnier_team WHERE id = " . (int) $fin)[0]['name'] ?? '') : '';
    $chars = sw_ar_chars($db, explode(',', $x['mitglieder']));
    $mn = array_map(fn($g) => sw_ar_kaempe($chars[(int) $g] ?? null), explode(',', $x['mitglieder']));
    return '<div class="ar-glad">' . sw_ar_icon('achievement_featsofstrength_gladiator_08', 56, '', 'large') . '<div><p class="sw-kicker">Amtierende Gladiatoren</p><h3>'
        . sw_ar_team_link((int) $x['arena_team'], $x['team']) . '</h3><div class="ar-mit">' . implode('', $mn) . '</div><small>'
        . esc_html('Sieger im ' . $x['name'] . ($gegner ? ', Finale gegen ' . $gegner : '')) . '</small></div></div>';
}

// ---------------------------------------------------------------- Teamseite (?team=<arenaTeamId>)
function sw_ar_teamseite($db, int $id, array $d): string {
    $c = sw_lm_db_names()['char'];
    $t = sw_ar_teams($db, 0, "arenaTeamId = $id")[0] ?? null;
    $zur = '<p class="ar-zurueck"><a href="' . esc_url(sw_ar_url()) . '#rangliste">← Zur Arena-Übersicht</a></p>';
    if (!$t) return $zur . '<p class="sw-muted">Dieses Arenateam gibt es nicht mehr.</p>';
    $typ = (int) $t['type'];
    $liga = sw_ar_teams($db, $typ);
    $rang = array_search($id, array_map('intval', array_column($liga, 'arenaTeamId')), true);
    $sp = (int) $t['seasonGames']; $si = (int) $t['seasonWins'];
    $mitgl = sw_lm_rows($db, "SELECT m.guid, m.personalRating, m.seasonGames, m.seasonWins FROM $c.arena_team_member m WHERE m.arenaTeamId = $id
        ORDER BY (m.guid = " . (int) $t['captainGuid'] . ") DESC, m.personalRating DESC");
    $chars = sw_ar_chars($db, array_column($mitgl, 'guid'));
    // Kampfwerte je Mitglied in diesem Team
    $kw = [];
    foreach (sw_lm_rows($db, "SELECT guid, COUNT(*) AS n, SUM(damage) AS sch, SUM(heal) AS hl, SUM(kblows) AS ts FROM $c.log_arena_memberstats WHERE team = $id GROUP BY guid") as $r)
        $kw[(int) $r['guid']] = $r;
    // Verlauf
    $pkt = [];
    foreach (sw_lm_rows($db, "SELECT UNIX_TIMESTAMP(time) AS ts, winner, winner_tr, loser_tr, CAST(winner_tr AS SIGNED) + winner_tr_change AS wn,
            CAST(loser_tr AS SIGNED) + loser_tr_change AS ln FROM $c.log_arena_fights WHERE winner = $id OR loser = $id ORDER BY fight_id") as $r) {
        $sieg = (int) $r['winner'] === $id;
        if (!$pkt) $pkt[] = [(int) $r['ts'], (int) ($sieg ? $r['winner_tr'] : $r['loser_tr'])];
        $pkt[] = [(int) $r['ts'], (int) ($sieg ? $r['wn'] : $r['ln'])];
    }
    // Bilanz gegen Gegner
    $bil = sw_lm_rows($db, "SELECT IF(f.winner = $id, f.loser, f.winner) AS geg, SUM(f.winner = $id) AS s, COUNT(*) AS n, MAX(f.time) AS zuletzt, MAX(t.name) AS name
        FROM $c.log_arena_fights f LEFT JOIN $c.arena_team t ON t.arenaTeamId = IF(f.winner = $id, f.loser, f.winner)
        WHERE f.winner = $id OR f.loser = $id GROUP BY geg ORDER BY n DESC, s DESC LIMIT 10");
    // Turniere
    $tur = sw_lm_rows($db, "SELECT u.id, u.name, u.status AS ustatus, tt.platz, tt.status, tt.gesetzt, tt.setzplatz FROM $c.sw_turnier_team tt JOIN $c.sw_turnier u ON u.id = tt.turnier
        WHERE tt.arena_team = $id AND u.test = 0 ORDER BY u.id DESC");

    $h = $zur . '<section class="ar-teamkopf"><div class="ar-teamkopf-t">' . sw_ar_icon(SW_AR_ART_ICON[$typ] ?? 'achievement_arena_3v3_7', 56, '', 'large') . '<div><p class="sw-kicker">Arenateam · '
        . $typ . ' gegen ' . $typ . '</p><h2>' . esc_html($t['name']) . '</h2></div></div><div class="ar-zahlen">'
        . '<div class="ar-zahl"><span>Wertung</span><b>' . (int) $t['rating'] . '</b><small>' . (($d['trend'][$id] ?? 0) ? (($d['trend'][$id] > 0 ? '+' : '') . $d['trend'][$id] . ' in 7 Tagen') : 'unverändert in 7 Tagen') . '</small></div>'
        . '<div class="ar-zahl"><span>Platz</span><b>' . ($rang !== false ? $rang + 1 : '–') . '</b><small>von ' . count($liga) . ' in der ' . $typ . 'v' . $typ . '-Liga</small></div>'
        . '<div class="ar-zahl"><span>Siege : Niederlagen</span><b>' . $si . ' : ' . ($sp - $si) . '</b><small>' . ($sp ? round(100 * $si / $sp) . ' % Siegquote' : 'noch kein Kampf') . '</small></div>'
        . '<div class="ar-zahl"><span>Serie</span><b>' . (int) ($d['serie'][$id] ?? 0) . '</b><small>Siege in Folge, beste: ' . (int) ($d['best'][$id] ?? 0) . '</small></div>'
        . ($pkt ? '<div class="ar-zahl"><span>Höchststand</span><b>' . max(array_column($pkt, 1)) . '</b><small>in dieser Saison</small></div>' : '')
        . '</div></section>';
    // Mitglieder
    $m = '<div class="ar-scroll"><table class="ar-tab ar-mtab"><thead><tr><th>Kämpe</th><th class="ar-opt">Volk und Klasse</th><th class="ar-r">Pers. Wertung</th><th class="ar-r">S : N</th>'
        . '<th class="ar-r ar-opt">Schaden</th><th class="ar-r ar-opt">Heilung</th><th class="ar-r ar-opt">Todesstöße</th></tr></thead><tbody>';
    foreach ($mitgl as $r) {
        $g = (int) $r['guid']; $ch = $chars[$g] ?? null; $w = $kw[$g] ?? null;
        $m .= '<tr><td>' . sw_ar_kaempe($ch) . ($g === (int) $t['captainGuid'] ? ' <span class="ar-chip">Kapitän</span>' : '') . '</td><td class="ar-opt">'
            . ($ch ? 'Stufe ' . (int) $ch['level'] . ' ' . esc_html((SW_P_RACE[(int) $ch['race']] ?? '') . ' ' . (SW_P_CLASS[(int) $ch['class']][0] ?? '')) : '') . '</td>'
            . '<td class="ar-r">' . (int) $r['personalRating'] . '</td><td class="ar-r">' . (int) $r['seasonWins'] . ' : ' . ((int) $r['seasonGames'] - (int) $r['seasonWins']) . '</td>'
            . '<td class="ar-r ar-opt">' . ($w ? number_format_i18n((int) $w['sch']) : '–') . '</td><td class="ar-r ar-opt">' . ($w ? number_format_i18n((int) $w['hl']) : '–')
            . '</td><td class="ar-r ar-opt">' . ($w ? (int) $w['ts'] : '–') . '</td></tr>';
    }
    $m .= '</tbody></table></div><p class="ar-fuss sw-muted">Schaden, Heilung und Todesstöße: Summen aller gewerteten Kämpfe für dieses Team.</p>';
    $h .= sw_ar_sek('Kämpen', $m, 'inv_misc_groupneedmore', count($mitgl) . ' im Team', 'ar-sek-mitgl');
    $kurve = sw_ar_sek('Wertungsverlauf', sw_ar_kurve($pkt), 'achievement_arena_2v2_7', count($pkt) > 1 ? (count($pkt) - 1) . ' Kämpfe' : '', 'ar-sek-kurve');
    // Bilanz + Turniere
    $b = '';
    if ($bil) {
        $b .= '<div class="ar-scroll"><table class="ar-tab"><thead><tr><th>Gegner</th><th class="ar-r">Kämpfe</th><th>Bilanz</th><th class="ar-opt ar-r">Zuletzt</th></tr></thead><tbody>';
        foreach ($bil as $r) $b .= '<tr><td>' . sw_ar_team_link((int) $r['geg'], (string) ($r['name'] ?: 'aufgelöstes Team')) . '</td><td class="ar-r">' . (int) $r['n'] . '</td><td>'
            . '<span class="ar-bil">' . (int) $r['s'] . ' : ' . ((int) $r['n'] - (int) $r['s']) . '</span>' . sw_ar_quote((int) $r['s'], (int) $r['n']) . '</td><td class="ar-opt ar-r">' . esc_html(wp_date('j.n.', strtotime($r['zuletzt']))) . '</td></tr>';
        $b .= '</tbody></table></div>';
    } else $b = '<p class="sw-muted">Noch keine gewerteten Kämpfe.</p>';
    $tu = '';
    if ($tur) {
        $tu .= '<ul class="ar-tlist">';
        foreach ($tur as $r) {
            $pl = (int) $r['platz'];
            $txt = $pl === 1 ? '🏆 Turniersieger' : ($pl === 2 ? 'Finale' : ($pl === 3 ? 'Halbfinale' : ($pl ? 'Viertelfinale' : ($r['ustatus'] === 'beendet' ? 'in der Qualifikation ausgeschieden' : ((int) $r['gesetzt'] ? 'gesetzt (' . (int) $r['setzplatz'] . ')' : 'angemeldet')))));
            $tu .= '<li><a href="' . esc_url(sw_ar_url(['turnier' => (int) $r['id']])) . '">' . esc_html($r['name']) . '</a><b>' . esc_html($txt) . '</b></li>';
        }
        $tu .= '</ul>';
    } else $tu = '<p class="sw-muted">Noch bei keinem Turnier dabei.</p>';
    $h .= '<div class="ar-raster ar-raster-2"><div class="ar-raster">' . $kurve . sw_ar_sek('Turniere', $tu, 'inv_misc_trophy_argent', '', 'ar-sek-tur') . '</div>'
        . sw_ar_sek('Bilanz gegen Gegner', $b, 'ability_warrior_challange', 'häufigste Gegner', 'ar-sek-bil') . '</div>';
    $h .= sw_ar_sek('Letzte Kämpfe', sw_ar_kaempfe_html($db, $id, 15), 'ability_dualwield', '', 'ar-sek-kf');
    return $h;
}

// ---------------------------------------------------------------- Seite
add_shortcode('sw_arena', function () {
    $db = sw_ar_db();
    if (!$db) return '<p class="sw-muted">Die Spieldatenbank ist gerade nicht erreichbar.</p>';
    $n = sw_lm_db_names();
    $out = sw_ar_style();
    $d = sw_ar_daten($db);

    if (!empty($_GET['team'])) {
        $out .= sw_ar_teamseite($db, (int) $_GET['team'], $d);
        mysqli_close($db);
        return '<div class="ar-seite ar-seite-team alignwide">' . $out . '</div>';
    }

    // --- Turnier
    $t = sw_ar_turnier($db);
    $tid = 0;
    if ($t) {
        $tid = (int) $t['id'];
        $teams = [];
        foreach (sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_turnier_team WHERE turnier = $tid") as $r) $teams[(int) $r['id']] = $r;
        $spiele = sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_turnier_spiel WHERE turnier = $tid ORDER BY phase, runde, slot");
        $alle = [];
        foreach ($teams as $m) foreach (explode(',', $m['mitglieder']) as $g) $alle[] = (int) $g;
        $chars = sw_ar_chars($db, $alle);

        $k = '<div class="ar-kopf"><div class="ar-kopf-t"><p class="sw-kicker">' . esc_html(SW_AR_STATUS[$t['status']] ?? $t['status'])
            . ((int) $t['test'] ? ' · Testturnier' : '') . '</p><h2>' . esc_html($t['name']) . '</h2>';
        if (!in_array($t['status'], ['angekuendigt', 'anmeldung'], true)) {   // vorher steht alles im Zeitplan
            $k .= '<p>Qualifikation <b>' . esc_html(wp_date('l, j. F, H:i', (int) $t['quali_start'])) . ' Uhr</b> · Hauptturnier <b>'
                . esc_html(wp_date('l, j. F, H:i', (int) $t['haupt_start'])) . ' Uhr</b></p>';
        }
        if ((int) $t['sieger'] && isset($teams[(int) $t['sieger']])) {
            $w = $teams[(int) $t['sieger']];
            $mn = array_map(fn($g) => sw_ar_kaempe($chars[(int) $g] ?? null), explode(',', $w['mitglieder']));
            $k .= '<div class="ar-glad">' . sw_ar_icon('achievement_featsofstrength_gladiator_08', 56, '', 'large') . '<div><p class="sw-kicker">Turniersieger</p><h3>'
                . sw_ar_team_link((int) $w['arena_team'], $w['name']) . '</h3><div class="ar-mit">' . implode('', $mn) . '</div></div></div>';
        }
        $k .= '</div>' . sw_ar_gladiator_html($db, $tid) . '</div>';
        if (in_array($t['status'], ['angekuendigt', 'anmeldung'], true)) $k .= sw_ar_zeitplan($t);

        if ($spiele) {
            if ((int) $t['quali_runden']) $k .= '<h3>Qualifikation</h3>' . sw_ar_baum($spiele, $teams, 'quali', (int) $t['quali_runden']);
            $k .= '<h3>Hauptturnier</h3>' . sw_ar_baum($spiele, $teams, 'haupt', (int) $t['haupt_runden']);
            $k .= '<details class="ar-feld"><summary>Alle ' . count($teams) . ' Mannschaften</summary><div class="ar-scroll"><table class="ar-tab"><thead><tr><th>Mannschaft</th><th>Kämpen</th><th class="ar-r">Wertung</th><th>Weg</th></tr></thead><tbody>';
            uasort($teams, fn($a, $b) => [(int) $a['gesetzt'] ? 0 : 1, (int) ($a['setzplatz'] ?: 99), (int) $a['quali_setz']] <=> [(int) $b['gesetzt'] ? 0 : 1, (int) ($b['setzplatz'] ?: 99), (int) $b['quali_setz']]);
            foreach ($teams as $m) {
                $mn = array_map(fn($g) => sw_ar_kaempe($chars[(int) $g] ?? null), explode(',', $m['mitglieder']));
                $weg = (int) $m['gesetzt'] ? 'gesetzt (' . (int) $m['setzplatz'] . ')' : ((int) $m['setzplatz'] ? 'qualifiziert' : 'Qualifikation');
                if ((int) $m['platz'] === 1) $weg = '🏆 Sieger';
                elseif ((int) $m['platz']) $weg .= ' · Platz ' . (int) $m['platz'];
                elseif ($m['status'] === 'ausgeschieden') $weg .= ' · ausgeschieden';
                $k .= '<tr><td>' . sw_ar_team_link((int) $m['arena_team'], $m['name']) . ($m['art'] === 'spieler' ? ' <span class="ar-chip">Spieler</span>' : '') . '</td><td><div class="ar-mit">' . implode('', $mn)
                    . '</div></td><td class="ar-r">' . ((int) $m['wertung'] ?: '–') . '</td><td>' . esc_html($weg) . '</td></tr>';
            }
            $k .= '</tbody></table></div></details>';
        } else {
            $k .= sw_ar_ablauf($t) . sw_ar_vorschau($db, $t);
        }
        $out .= sw_ar_sek('Turnier', $k, 'inv_misc_trophy_argent', '', 'ar-sek-turnier', 'turnier');
    } else {
        $glad = sw_ar_gladiator_html($db, 0);
        $out .= sw_ar_sek('Turnier', $glad ? '<p class="sw-muted">Noch ist kein neues Turnier angesetzt.</p>' . $glad
            : sw_leer('turnier', ['klein' => true, 'text' => 'Noch ist kein Turnier angesetzt. Der Turniermeister poliert derweil die Trophäe.']), 'inv_misc_trophy_argent', '', 'ar-sek-turnier', 'turnier');
    }

    $out .= sw_ar_saison_html($d, $db);
    $out .= sw_ar_rangliste_html($db, $d);
    if ($d['kaempfe']) $out .= '<div class="ar-raster ar-raster-kf">' . sw_ar_sek('Letzte gewertete Kämpfe', sw_ar_kaempfe_html($db, 0, 14), 'ability_dualwield', '', 'ar-sek-kf', 'kaempfe')
        . sw_ar_bestenliste_html($db, $d) . '</div>';
    $out .= '<div class="ar-raster ar-raster-kl">' . sw_ar_klassen_html($d) . sw_ar_arenen_html($db) . '</div>';
    $out .= sw_ar_archiv_html($db, $t && $t['status'] === 'beendet' ? $tid : 0);
    mysqli_close($db);
    return '<div class="ar-seite alignwide">' . $out . '</div>';
});

function sw_ar_style(): string {
    // SW-324: eigenes CSS der Arena-Seite (nur .ar-*), Rahmen und Bänder wie die Seitenkästen aus SW-320 (Metallrahmen 12 px, Band mit Medaillon)
    return '<style>
.wp-block-post-content>.ar-seite.alignwide{max-width:min(1480px,100%)!important}
main:has(.ar-seite) .wp-block-post-title{max-width:min(1480px,100%)!important}
.ar-seite{--ar-a:var(--sw-accent,#e7ba62);--ar-fg:var(--sw-fg,#eddfc7);--ar-mu:var(--sw-muted,#bfb29b);--ar-li:color-mix(in srgb,var(--sw-border,#9f7640) 45%,transparent);display:grid;gap:28px}
.ar-seite h3{color:var(--ar-a);font-size:1.08rem;margin:0 0 .6rem}.ar-seite h3 small{margin-left:.35rem}.ar-seite h3 small,.ar-band small{color:var(--ar-mu);font-weight:400;font-size:.78rem;letter-spacing:.02em}
.ar-seite [style*="#69CCF0" i]:not(i){background-color:transparent!important}.ar-seite i[style*="#69CCF0" i]{background-color:#69CCF0!important}
.ar-ic{display:inline-block;vertical-align:-4px;border-radius:3px;box-shadow:0 0 0 1px rgba(0,0,0,.8);margin-right:.35rem}
/* Abschnitt im Metallrahmen */
.ar-sek{position:relative;border:1px solid var(--ar-li);border-radius:6px;padding:0 0 1rem;min-width:0}
html body:not(.sw-fest) .ar-sek{border-style:solid;border-width:12px;border-color:var(--sw-border);border-radius:0;border-image:var(--sw-frame) 24 / 12px / 0 stretch;
 background-color:var(--sw-bg);background-image:linear-gradient(180deg,rgba(255,255,255,.05),transparent 90px),radial-gradient(130% 110% at 50% 40%,transparent 50%,rgba(0,0,0,.5)),var(--sw-tile);
 background-size:auto,auto,512px 512px;background-repeat:no-repeat,no-repeat,repeat;background-clip:padding-box;background-origin:padding-box;
 box-shadow:inset 0 0 0 1px rgba(0,0,0,.75),inset 0 1px 0 1px rgba(255,255,255,.05),inset 0 0 26px rgba(0,0,0,.55);filter:drop-shadow(0 14px 22px rgba(0,0,0,.6)) drop-shadow(0 2px 4px rgba(0,0,0,.55))}
.ar-sek-in{padding:0 1.1rem}
.ar-band{display:flex;align-items:center;gap:.7rem;margin:0 0 1rem!important;padding:.65rem 1rem .75rem .6rem!important;min-height:3.1rem;font-size:1.15rem!important;letter-spacing:.02em;
 color:var(--sw-r-titel,var(--ar-a))!important;text-shadow:0 1px 2px #000,0 0 12px rgba(0,0,0,.6);
 background-image:var(--sw-k-trenner),linear-gradient(180deg,color-mix(in srgb,var(--ar-a) 9%,rgba(0,0,0,.25)),rgba(0,0,0,.42));background-repeat:no-repeat;
 background-position:50% calc(100% + var(--sw-k-trenner-h,2px) / 2 - 1px),0 0;background-size:min(86%,340px) var(--sw-k-trenner-h,2px),100% calc(100% - 1px);
 box-shadow:inset 0 -1px 0 rgba(0,0,0,.7),inset 0 1px 0 rgba(255,255,255,.05)}
.ar-med{flex:none;width:2.5rem;height:2.5rem;display:grid;place-items:center;background:var(--sw-k-medaillon) center / contain no-repeat;filter:drop-shadow(0 2px 3px rgba(0,0,0,.8))}
.ar-med .ar-ic{margin:0;width:1.3rem;height:1.3rem;border-radius:50%}
.ar-fuss{font-size:.82rem;margin:.7rem 0 0}
.ar-raster{display:grid;gap:28px;min-width:0;align-items:start}
@media (min-width:1180px){.ar-raster-kf{grid-template-columns:minmax(0,1.6fr) minmax(0,1fr)}.ar-raster-2{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}}
/* Tabellen */
.ar-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
.ar-tab{width:100%;border-collapse:collapse;font-size:.92rem}
.ar-tab th{font-size:.72rem;text-transform:uppercase;letter-spacing:.07em;color:var(--ar-mu);font-weight:600;white-space:nowrap}
.ar-tab th,.ar-tab td{text-align:left;padding:.5rem .55rem;border-bottom:1px solid var(--ar-li);vertical-align:middle}
.ar-tab tbody tr:nth-child(even){background:rgba(255,255,255,.025)}.ar-tab tbody tr:hover{background:color-mix(in srgb,var(--ar-a) 7%,transparent)}
.ar-tab .ar-r{text-align:right;white-space:nowrap}.ar-tab small{color:var(--ar-mu)}
.ar-team{color:var(--ar-fg);text-decoration:none;border-bottom:1px dotted color-mix(in srgb,var(--ar-a) 60%,transparent)}.ar-team:hover{color:var(--ar-a)}
.ar-k{display:inline-flex;align-items:center;white-space:nowrap}.ar-k .ar-ic{width:18px;height:18px}
.ar-mit{display:flex;flex-wrap:wrap;gap:.15rem .9rem;margin-top:.25rem;font-size:.85rem}
.ar-mit-ic{display:inline-flex;gap:2px;vertical-align:-3px;margin:0 .35rem}.ar-mit-ic .ar-ic{margin:0}
.ar-auf{color:#7fcf6a!important}.ar-ab{color:#e0705f!important}
.ar-kf small{display:block;font-size:.76rem;margin-top:.1rem}.ar-kf .ar-wann{white-space:nowrap;color:var(--ar-mu)}
.ar-kf tr.ar-sieg td:first-child{box-shadow:inset 3px 0 0 #7fcf6a}.ar-kf tr.ar-nied td:first-child{box-shadow:inset 3px 0 0 #e0705f}
.ar-quote{display:inline-flex;align-items:center;gap:.45rem}.ar-quote b{font-weight:600;font-size:.85rem;min-width:2.6rem}
.ar-quote-bar,.ar-balken{display:inline-block;width:70px;height:7px;background:rgba(0,0,0,.45);box-shadow:inset 0 0 0 1px rgba(0,0,0,.6);border-radius:4px;overflow:hidden;vertical-align:middle}
.ar-quote-bar i,.ar-balken i{display:block;height:100%;background:var(--ar-a);border-radius:4px}
.ar-balken{width:56px;margin-right:.45rem;opacity:.9}.ar-kl td{white-space:nowrap}
.ar-bil{display:inline-block;min-width:3.6rem}.ar-kurz{display:none}@media (max-width:700px){.ar-lang{display:none}.ar-kurz{display:inline}}.ar-chip{font-size:.7rem;border:1px solid var(--ar-a);border-radius:9px;padding:0 .4rem;color:var(--ar-a);white-space:nowrap}
/* Rangliste */
.ar-rang .ar-platz{font-weight:700;width:2rem;color:var(--ar-mu);font-size:1rem}
.ar-rang .ar-top-1 .ar-platz{color:#f2c94c}.ar-rang .ar-top-2 .ar-platz{color:#d6dbe0}.ar-rang .ar-top-3 .ar-platz{color:#d99a5b}
.ar-rang .ar-wert b{font-size:1.15rem;color:var(--ar-fg)}.ar-rang .ar-wert small{display:block;font-size:.74rem}
.ar-spark{display:block}.ar-spark polyline{fill:none;stroke:var(--ar-a);stroke-width:1.6;stroke-linejoin:round}.ar-spark circle{fill:var(--ar-a)}
.ar-serie{color:var(--ar-a);font-weight:700}
.ar-tabs{display:flex;flex-wrap:wrap;gap:.4rem}
.ar-tab-in{position:absolute;opacity:0;pointer-events:none}
.ar-tab-lb{cursor:pointer;display:inline-flex;align-items:center;padding:.4rem .9rem;border:1px solid var(--ar-li);background:rgba(0,0,0,.3);color:var(--ar-mu);font-weight:600;font-size:.92rem}
.ar-tab-lb small{margin-left:.4rem;opacity:.75}
.ar-tab-in:checked+.ar-tab-lb{color:var(--ar-fg);border-color:var(--ar-a);background:color-mix(in srgb,var(--ar-a) 14%,rgba(0,0,0,.35));box-shadow:0 0 12px color-mix(in srgb,var(--ar-a) 25%,transparent)}
.ar-tab-in:focus-visible+.ar-tab-lb{outline:2px solid var(--ar-a);outline-offset:2px}
.ar-tab-pn{display:none;width:100%;margin-top:.6rem}
.ar-tab-in:nth-of-type(1):checked~.ar-tab-pn:nth-of-type(1),.ar-tab-in:nth-of-type(2):checked~.ar-tab-pn:nth-of-type(2),.ar-tab-in:nth-of-type(3):checked~.ar-tab-pn:nth-of-type(3){display:block}
/* Saison */
.ar-saison{display:grid;gap:1.4rem}
@media (min-width:1180px){.ar-saison{grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);align-items:start}}
.ar-zahlen{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:.6rem}
@media (min-width:701px){.ar-sek-saison .ar-zahlen{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media (min-width:701px) and (max-width:1100px){.ar-seite .ar-plan,.ar-seite .ar-preise{grid-template-columns:repeat(2,minmax(0,1fr))}}
.ar-zahl{display:grid;gap:.1rem;padding:.65rem .8rem;background:linear-gradient(180deg,rgba(255,255,255,.035),rgba(0,0,0,.28));box-shadow:inset 0 0 0 1px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.05),inset 2px 0 0 color-mix(in srgb,var(--ar-a) 55%,transparent)}
.ar-zahl span{font-size:.7rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ar-a)}
.ar-zahl b{font-size:1.45rem;line-height:1.2;color:var(--ar-fg);font-family:var(--wp--preset--font-family--vollkorn,inherit)}
.ar-zahl small{font-size:.78rem;color:var(--ar-mu);line-height:1.3}
.ar-tage svg{display:block;font-size:11px}.ar-b2{fill:var(--ar-a)}.ar-b3{fill:color-mix(in srgb,var(--ar-fg) 70%,transparent)}.ar-b5{fill:var(--sw-border,#9f7640)}
.ar-leg{font-size:.8rem;color:var(--ar-mu);margin:.3rem 0 0;display:flex;gap:.35rem 1rem;flex-wrap:wrap;align-items:center}
.ar-leg i{display:inline-block;width:10px;height:10px;margin-right:-.6rem;vertical-align:-1px}.ar-leg i.ar-b2{background:var(--ar-a)}.ar-leg i.ar-b3{background:color-mix(in srgb,var(--ar-fg) 70%,transparent)}.ar-leg i.ar-b5{background:var(--sw-border,#9f7640)}
.ar-ax{fill:var(--ar-mu);font-size:11px}.ar-gl{stroke:var(--ar-li);stroke-width:1}
/* Kurve */
.ar-kurve{display:block;font-size:12px}.ar-kurve .ar-ax{font-size:13px}.ar-kurve-ln{fill:none;stroke:var(--ar-a);stroke-width:2.2;stroke-linejoin:round}
.ar-kurve-fl{fill:color-mix(in srgb,var(--ar-a) 14%,transparent)}.ar-kurve-pt{fill:var(--ar-a);stroke:#000;stroke-width:1.5}.ar-kurve-hi{fill:none;stroke:var(--ar-fg);stroke-width:1.5}
/* Bestenliste */
.ar-best{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:.9rem}
.ar-best-k h3{display:flex;align-items:center;font-size:1rem}
.ar-best-k ol{margin:0;padding:0;list-style:none;counter-reset:b}
.ar-best-k li{counter-increment:b;display:grid;grid-template-columns:1.3rem minmax(0,1fr) auto;align-items:center;gap:0 .4rem;padding:.3rem 0;border-bottom:1px solid var(--ar-li);font-size:.9rem}
.ar-best-k li::before{content:counter(b);color:var(--ar-mu);font-weight:700;font-size:.82rem}
.ar-best-k li .ar-k{overflow:hidden;text-overflow:ellipsis}.ar-best-k li b{text-align:right}.ar-best-k li small{grid-column:2/4;color:var(--ar-mu);font-size:.74rem;margin-top:-.15rem}
/* Arenen */
.ar-arenen{list-style:none;margin:0;padding:0;display:grid;gap:.6rem;grid-template-columns:repeat(auto-fill,minmax(210px,1fr))}
.ar-arenen li{display:grid;gap:.15rem;padding:.6rem .8rem;background:linear-gradient(180deg,rgba(255,255,255,.035),rgba(0,0,0,.28));box-shadow:inset 0 0 0 1px rgba(0,0,0,.6),inset 2px 0 0 color-mix(in srgb,var(--ar-a) 55%,transparent)}
.ar-arenen b{color:var(--ar-fg)}.ar-arenen span{font-size:.85rem;color:var(--ar-mu)}.ar-arenen small{font-size:.76rem;color:var(--ar-a)}
/* Kopf, Gladiatoren */
.ar-kopf{display:flex;flex-wrap:wrap;gap:1rem 2rem;align-items:flex-start;justify-content:space-between;margin-bottom:.4rem}
.ar-kopf-t{flex:1 1 360px;min-width:0}.ar-kopf h2{margin:.15rem 0 .3rem;font-size:clamp(1.4rem,2.4vw,2rem)}
.ar-glad{display:flex;gap:.9rem;align-items:center;padding:.7rem 1rem;flex:0 1 460px;background:radial-gradient(120% 140% at 0 0,color-mix(in srgb,var(--ar-a) 16%,transparent),transparent 60%),rgba(0,0,0,.3);
 box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--ar-a) 45%,transparent),0 0 20px color-mix(in srgb,var(--ar-a) 12%,transparent)}
.ar-glad>.ar-ic{width:56px;height:56px;margin:0;border-radius:6px;box-shadow:0 0 0 1px #000,0 0 14px color-mix(in srgb,var(--ar-a) 40%,transparent)}
.ar-glad h3{margin:.05rem 0 .1rem!important;font-size:1.2rem!important}.ar-glad h3 a{color:var(--ar-fg)}.ar-glad small{display:block;color:var(--ar-mu);font-size:.8rem;margin-top:.3rem}
.ar-glad .sw-kicker{margin:0}
/* Turnierbaum */
.ar-baum{overflow-x:auto;padding:.5rem 0 1rem;-webkit-overflow-scrolling:touch}.ar-baum svg{display:block;font-size:14px;height:auto}
.ar-box rect{fill:rgba(0,0,0,.42);stroke:var(--ar-li);stroke-width:1.2}
.ar-box text{fill:var(--ar-fg)}.ar-box .ar-tbd{opacity:.45}.ar-box .ar-lose{opacity:.5}
.ar-box .ar-win{fill:var(--ar-a);font-weight:700}
.ar-live rect{stroke:#e04a3a;stroke-width:2}.ar-sep{stroke:var(--ar-li);stroke-width:.6}
.ar-con{fill:none;stroke:color-mix(in srgb,var(--sw-border,#9f7640) 80%,transparent);stroke-width:1.5}
.ar-rt{fill:var(--ar-a);font-size:12px;letter-spacing:.06em;text-transform:uppercase}
.ar-baum.is-vorschau .ar-box rect{stroke-dasharray:4 3}
.ar-feld{margin:1rem 0}.ar-feld summary{cursor:pointer;color:var(--ar-a)}
/* Zeitplan, Ablauf, Preise */
.ar-plan{list-style:none;margin:1.1rem 0 1.4rem;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.6rem}
.ar-plan li{position:relative;padding:.7rem .9rem .75rem;display:grid;gap:.15rem;background:linear-gradient(180deg,rgba(255,255,255,.035),rgba(0,0,0,.28));box-shadow:inset 0 0 0 1px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.05)}
.ar-plan li.is-jetzt{box-shadow:inset 0 0 0 1px var(--ar-a),0 0 18px color-mix(in srgb,var(--ar-a) 25%,transparent)}
.ar-plan li.is-vorbei{opacity:.5}
.ar-plan-name{font-size:.72rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ar-a)}
.ar-plan b{font-size:1.02rem}.ar-plan-txt{font-size:.82rem;color:var(--ar-mu)}.ar-plan-bis{font-size:.86rem;font-weight:600;color:var(--ar-a)}
.ar-info{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr));gap:1rem 2.4rem;margin:0 0 1.3rem}
.ar-info ul{margin:0;padding-left:1.1rem}.ar-info li{margin:.35rem 0;font-size:.95rem;line-height:1.5}
.ar-preise{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.7rem;margin:0 0 1.6rem}
.ar-preis{padding:.7rem .9rem;font-size:.9rem;line-height:1.45}
.ar-preis span{display:block;font-size:.72rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ar-a);margin-bottom:.2rem}
.ar-preis small{display:block;margin-top:.3rem;color:var(--ar-mu)}
/* Archiv */
.ar-archiv{display:grid;gap:1rem 2rem;margin-bottom:1.2rem}
@media (min-width:1180px){.ar-archiv{grid-template-columns:minmax(0,1fr) minmax(220px,290px);align-items:start}}
.ar-archiv-info p{font-size:.9rem}
.ar-ehren{list-style:none;margin:0 0 1rem;padding:0;display:grid;gap:.55rem}
.ar-ehren li{display:grid;gap:.1rem;padding:.55rem .8rem;background:linear-gradient(180deg,rgba(255,255,255,.035),rgba(0,0,0,.28));box-shadow:inset 0 0 0 1px rgba(0,0,0,.6),inset 2px 0 0 color-mix(in srgb,var(--ar-a) 55%,transparent)}
.ar-ehren .ar-ehren-t{font-size:.7rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ar-a)}.ar-ehren small{color:var(--ar-mu)}
.ar-archiv-info a,.ar-zurueck a{color:var(--ar-a)}
/* Teamseite */
.ar-zurueck{margin:0}
.ar-teamkopf{display:grid;gap:1rem}.ar-teamkopf-t{display:flex;gap:1rem;align-items:center}.ar-teamkopf-t .ar-ic{width:56px;height:56px;margin:0;border-radius:6px}
.ar-teamkopf h2{margin:0;font-size:clamp(1.6rem,3vw,2.3rem)}.ar-teamkopf .sw-kicker{margin:0}
.ar-tlist{list-style:none;margin:0;padding:0}.ar-tlist li{display:flex;justify-content:space-between;gap:1rem;padding:.45rem 0;border-bottom:1px solid var(--ar-li)}
.ar-tlist a{color:var(--ar-fg)}.ar-tlist b{color:var(--ar-a);font-weight:600;text-align:right}
@media (max-width:700px){
 .ar-glad>.ar-ic{width:44px;height:44px}
 .wp-block-post-content>.ar-seite.alignwide{width:calc(100% + 36px);max-width:none!important;margin-left:-18px!important;margin-right:-18px!important}
 .ar-seite{gap:20px}.ar-plan{grid-template-columns:repeat(2,minmax(0,1fr))}.ar-plan li{padding:.55rem .65rem}
 .ar-kf .ar-zeit-m{display:block;color:var(--ar-mu);font-size:.72rem;margin-top:.15rem}.ar-sek-in{padding:0 .55rem}.ar-band{font-size:1.02rem!important}
 .ar-opt{display:none}.ar-tab th,.ar-tab td{padding:.45rem .35rem}
 .ar-tab-lb{padding:.35rem .6rem;font-size:.85rem}.ar-tab-lb .ar-ic{display:none}
 .ar-zahlen{grid-template-columns:repeat(2,minmax(0,1fr))}.ar-zahl b{font-size:1.2rem}
 .ar-glad{flex-basis:100%}
}
</style>';
}

// ---------------------------------------------------------------- Kalender
add_filter('sw_kalender_termine', function (array $l) {
    [$running, $next] = $l;
    if (!function_exists('sw_lm_connect') || !sw_sw_on('arena')) return $l;
    $db = sw_lm_connect();
    if (!$db) return $l;
    $n = sw_lm_db_names();
    $t = sw_lm_rows($db, "SELECT name, status, quali_start, haupt_start FROM {$n['char']}.sw_turnier
        WHERE test = 0 AND status NOT IN ('beendet', 'abgebrochen') ORDER BY id DESC LIMIT 1")[0] ?? null;
    mysqli_close($db);
    if (!$t) return $l;
    $desc = 'Wöchentliches 3v3-Arenaturnier: Sieger gegen Sieger, bis nur einer bleibt. Turnierbaum und Anmeldung auf der Arena-Seite.';
    $now = time();
    foreach ([['Turnier-Qualifikation', (int) $t['quali_start']], ['Arenaturnier – Hauptturnier', (int) $t['haupt_start']]] as [$name, $from]) {
        $e = ['name' => $name, 'desc' => $desc, 'from' => $from, 'to' => $from + 3600, 'link' => home_url('/arena/')];
        if ($from <= $now && $now < $from + 3600) $running[] = $e;
        elseif ($from > $now) $next[] = $e;
    }
    return [$running, $next];
});

// ---------------------------------------------------------------- Ruhmespunkte
add_filter('mycred_all_references', fn($refs) => $refs + ['sw_turnier' => 'Arenaturnier']);
add_action('init', function () {
    if (!wp_next_scheduled('sw_arena_ruhm')) wp_schedule_event(time() + 120, 'sw_5min', 'sw_arena_ruhm');
});
add_action('sw_arena_ruhm', 'sw_arena_ruhm');

/** Ruhmespunkte aus sw_turnier_preis gutschreiben (letzte 30 Tage; myCRED verhindert doppelte Buchung je Preis-ID). */
function sw_arena_ruhm(): array {
    $done = [];
    if (!function_exists('sw_ruhm_give') || !function_exists('sw_ruhm_accounts')) return $done;
    $db = sw_lm_connect();
    if (!$db) return $done;
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT p.id, p.wert, p.platz, c.account, c.name, t.name AS team, u.name AS turnier
        FROM {$n['char']}.sw_turnier_preis p JOIN {$n['char']}.characters c ON c.guid = p.guid
        JOIN {$n['char']}.sw_turnier_team t ON t.id = p.team JOIN {$n['char']}.sw_turnier u ON u.id = p.turnier
        WHERE p.art = 'ruhm' AND p.echt = 1 AND u.test = 0 AND p.zeit >= UNIX_TIMESTAMP() - 30 * 86400");
    if ($rows && ($acc = sw_ruhm_accounts($db))) {
        foreach ($rows as $r) {
            $user = $acc[(int) $r['account']]['user'] ?? 0;
            if (!$user) continue;
            $txt = $r['platz'] ? sprintf('%s: %d. Platz mit „%s“ (%s)', $r['turnier'], $r['platz'], $r['team'], $r['name'])
                : sprintf('%s: Teilnahme mit „%s“ (%s)', $r['turnier'], $r['team'], $r['name']);
            if (sw_ruhm_give('sw_turnier', $user, (int) $r['wert'], $txt, (int) $r['id'])) $done[] = $r['name'];
        }
    }
    mysqli_close($db);
    return $done;
}
