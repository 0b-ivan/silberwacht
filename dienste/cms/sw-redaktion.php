<?php
/*
 * Plugin Name: Silberwacht – Zeitungsredaktion (Nachrichtenwert, Recherche-Zettel, Lektorat, Nachtschicht)
 * Description: Gemeinsame Redaktion für den Azeroth-Kurier am Sonntag und den Azeroth-Build.
 *   1. Nachrichtenwert statt fester Punkte: Überraschung (wie oft kam das in den letzten 4 Wochen vor?), Ausmaß, Prominenz, Drama, Neuheit.
 *      Ein „Kracher“ ist ein Ereignis, das deutlich herausragt; sonst wird die Geschichte mit dem stärksten Verlauf Aufmacher.
 *   2. Recherche-Zettel je Geschichte, im Code gebaut (Kern, Besonderes, höchstens zwei Namen, keine Uhrzeiten) – die KI schreibt nur daraus.
 *   3. Ein Aufruf je Artikel, danach ein Lektorat, alles mit Claude Sonnet (CMS_SUNDAY_TEXT_MODEL).
 *   4. Nachtschicht: Sonntag 01:00 Redaktionsschluss → OpenRouter-Batch (halber Preis), Abholung alle 5 Minuten, Lektorat als zweiter Batch.
 *      Um 06:00 nimmt die Sonntagsausgabe die fertigen Texte; fehlt etwas, wird es sofort (normaler Preis) nachgerechnet.
 *   5. Sport: Höhepunkte aus log_arena_* (schnellster K.o., knappster Sieg, Schadenskönig, Prunk-Ausrüstung …) für den Sportmoderator.
 *   6. Wocheninterview mit einem Helden der Woche (nur Bots), Stufe aus den aktuellen Charakterdaten.
 *   7. Charakternamen in den fertigen Zeitungen verlinken (/charakter/<Name>/).
 * WP-CLI: wp sw-redaktion bewertung | nacht [--jetzt] | status
 */
defined('ABSPATH') || exit;

/** Basis der OpenAI-kompatiblen KI-Schnittstelle (wie sw-zeitung.php): OpenRouter, in Staging lokales Ollama. */
if (!function_exists('sw_or_basis')) {
    function sw_or_basis(): string { $v = getenv('SW_OPENROUTER_BASE'); return rtrim(($v !== false && $v !== '') ? $v : 'https://openrouter.ai/api/v1', '/'); }
}

const SW_RD_LAUF = 'sw_rd_lauf';
const SW_RD_STIL = ' Stil: klar, anschaulich und gut lesbar wie eine gute Wochenzeitung. Jeder Absatz trägt einen Gedanken; kurze bis mittlere Sätze, aktive Verben, keine Schachtelsätze. '
    . 'Erzähle, statt aufzuzählen: Einstieg mit dem Kern (wer, was, wo), dann das Besondere, dann Folge oder Einordnung. Höchstens zwei Namen je Text, keine Uhrzeiten, '
    . 'Zahlen nur, wenn sie das Ausmaß zeigen. Keine Floskeln, kein Füllsatz, kein Kitsch. Schreibe ausschließlich, was auf dem Recherche-Zettel steht.';

function sw_rd_modell(): string {
    return sw_so_env('CMS_SUNDAY_TEXT_MODEL', 'anthropic/claude-sonnet-5.5');
}

// ======================================================================== 1. Nachrichtenwert
/** Häufigkeiten der letzten 4 Wochen (vor $von): Belagerungen je Stadt, Geschichtenarten je Tag, frühere Aufmacher. */
function sw_rd_kontext(int $von): array {
    $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    $ctx = ['belagerung' => [], 'art_tage' => [], 'aufmacher' => (array) get_option('sw_rd_aufmacher_hist', []),
        'zeitraum' => $wb > $von - 28 * DAY_IN_SECONDS ? 'seit Weltbeginn' : 'in den vier Wochen davor'];
    $db = sw_lm_connect();
    if ($db) {
        $n = sw_lm_db_names();
        $ab = $von - 28 * DAY_IN_SECONDS;
        foreach (sw_lm_rows($db, "SELECT name, outcome, COUNT(*) AS n FROM {$n['char']}.sw_livemap_siege_history WHERE ended BETWEEN $ab AND $von GROUP BY name, outcome") as $r) {
            $s = sw_so_de((string) $r['name']);
            $ctx['belagerung'][$s]['alle'] = ($ctx['belagerung'][$s]['alle'] ?? 0) + (int) $r['n'];
            if ($r['outcome'] === 'gefallen') $ctx['belagerung'][$s]['gefallen'] = ($ctx['belagerung'][$s]['gefallen'] ?? 0) + (int) $r['n'];
        }
        mysqli_close($db);
    }
    foreach (sw_so_tage() as $t) {
        if ((int) $t['bis'] > $von) continue;
        foreach ((array) ($t['f']['geschichten'] ?? []) as $g) if (!empty($g['art'])) $ctx['art_tage'][(string) $g['art']] = ($ctx['art_tage'][(string) $g['art']] ?? 0) + 1;
    }
    return $ctx;
}

/** Überraschungs-Punkte aus der Häufigkeit: nie → 8, einmal → 5, zweimal → 3,2, dreimal → 2, ab siebenmal → 0. */
function sw_rd_selten(int $n): float {
    return max(0.0, 8 - 3 * log(1 + $n, 2));
}

/** Nachrichtenwert einer Geschichte: ['wert', 'gruende' => [deutsch], 'teile' => [...]]. */
function sw_rd_bewerten(array $g, array $ctx): array {
    $f = (array) ($g['fakten'] ?? []);
    $art = (string) ($g['art'] ?? '');
    $u = $a = $p = $d = $neu = 0.0;
    $gr = [];
    $tage = count((array) ($g['an_tagen'] ?? []));
    switch ($art) {
        case 'Belagerung':
            $stadt = sw_so_de((string) ($f['stadt'] ?? ''));
            $gefallen = (bool) preg_match('/siegten|fiel/u', (string) ($f['ausgang'] ?? ''));
            $b = (array) ($ctx['belagerung'][$stadt] ?? []);
            $u = $gefallen ? sw_rd_selten((int) ($b['gefallen'] ?? 0)) : 0.4 * sw_rd_selten((int) ($b['alle'] ?? 0));
            if ($gefallen && empty($b['gefallen'])) $gr[] = $ctx['zeitraum'] === 'seit Weltbeginn' ? $stadt . ' fiel zum ersten Mal seit Weltbeginn' : $stadt . ' ist in den vier Wochen davor nie gefallen';
            elseif ($gefallen) $gr[] = $stadt . ' fiel schon ' . (int) $b['gefallen'] . '-mal ' . $ctx['zeitraum'];
            // SW-115: Heer (23) und Stadtwachen (10) sind bei jeder Belagerung gleich stark – Ausmaß und Drama nur aus dem,
            // was eine Belagerung von der nächsten unterscheidet: Abenteurer auf beiden Seiten und Gefallene
            if (function_exists('sw_z_belagerung_alt')) $f = sw_z_belagerung_alt($f);
            $ang = (int) ($f['abenteurer_im_angriff'] ?? 0); $ver = (int) ($f['abenteurer_in_der_verteidigung'] ?? 0);
            $tote = (int) ($f['gefallene']['angreifer'] ?? 0) + (int) ($f['gefallene']['verteidiger'] ?? 0);
            $a = min(8.0, 1.5 * log(1 + $ang + $ver + $tote, 2));
            $p = 2;
            if ($gefallen && $ver >= $ang && $ang > 0) { $d = 5; $gr[] = 'die Stadt fiel, obwohl mehr Abenteurer sie verteidigten'; }
            elseif (!$gefallen && $ver > 0 && $ang >= 2 * $ver) { $d = 4; $gr[] = 'die Verteidiger hielten gegen doppelt so viele angreifende Abenteurer'; }
            break;
        case 'Gegner des Tages':
            $n = (int) ($f['anzahl_opfer'] ?? 0);
            $a = min(10.0, 2 * log(1 + $n, 2));
            $p = !empty($f['elite_oder_boss']) ? 2 : 0;
            $u = $tage >= 3 ? 0 : 2;
            if ($n >= 30) $gr[] = $n . ' Opfer – außergewöhnlich viele';
            if ($tage >= 2) { $d = 2; $gr[] = 'wütete an ' . $tage . ' Tagen'; }
            break;
        case 'Kämpfe zwischen den Fraktionen':   // Sammelliste offener Gefechte: Alltag
            $a = min(3.0, log(1 + count((array) ($f['kaempfe'] ?? [])), 2));
            break;
        case 'Senkrechtstarter':
            $sprung = (int) ($f['bis_stufe'] ?? 0) - (int) ($f['von_stufe'] ?? 0);
            $a = min(8.0, $sprung * 0.6);
            if ((int) ($f['bis_stufe'] ?? 0) >= 60) { $d = 3; $gr[] = 'erreichte die Höchststufe'; }
            break;
        case 'Nemesis':
            $p = min(6.0, (int) ($f['rang'] ?? 0) * 1.2);
            $a = min(3.0, count((array) ($f['eigenschaften'] ?? [])));
            if (!empty($f['neu'])) { $neu = 2; $gr[] = 'ein neuer Erzfeind'; }
            break;
        case 'Kopfgeldjäger':
            $a = min(8.0, 2 * log(1 + (int) ($f['nemesis_erlegt_diesen_monat'] ?? 0), 2));
            $d = min(3.0, (int) ($f['davon_rache'] ?? 0) * 0.5);
            break;
        case 'David gegen Goliath':
            $diff = (int) ($f['gegner_stufe'] ?? 0) - (int) ($f['eigene_stufe'] ?? 0);
            $d = min(9.0, $diff * 0.8);
            if ($diff >= 8) $gr[] = $diff . ' Stufen Unterschied';
            break;
        case 'Arena-Sensation':
            $gap = (int) ($f['wertungsabstand'] ?? 0);
            $u = min(9.0, $gap / 90);
            $d = ($sek = (int) ($f['dauer_sekunden'] ?? 0)) > 0 && $sek <= 20 ? 2 : 0;   // seit SW-116 ohne Vorbereitung: üblich sind 20–40 s
            $p = 2;
            $gr[] = 'Außenseiter schlug einen Favoriten mit ' . $gap . ' Wertungspunkten Vorsprung';
            break;
        case 'Pechsträhne':
            $a = min(4.0, (int) ($f['anzahl_niederlagen'] ?? 0) * 0.5);
            break;
        case 'Unterwegs gesichtet':
            $p = 2;
            break;
        default:
            $a = 1;
            if (isset($g['_wert'])) {   // Buntes (sw_build_buntes in sw-build.php): Wert und Besonderes bringt die Geschichte mit
                $a = (float) $g['_wert'];
                $gr = array_values(array_filter(array_map('strval', (array) ($f['besonderes'] ?? []))));
            }
    }
    if (!empty($g['held']['echter_abenteurer'])) $p += 1;
    // Neuheit: schon Aufmacher gewesen → abwerten, an vielen Tagen der Woche gemeldet → bekannt, aber Entwicklung
    if (in_array((string) ($g['key'] ?? ''), (array) $ctx['aufmacher'], true)) { $neu -= 5; $gr[] = 'war schon Aufmacher'; }
    elseif (empty($g['vorgeschichte'])) $neu += 1;
    // Alltag: Arten, die fast täglich vorkommen, verlieren Überraschung
    $haeufig = (int) ($ctx['art_tage'][$art] ?? 0);
    if ($haeufig >= 14 && $u > 1) $u -= 1;
    $wert = round($u + $a + $p + $d + $neu, 1);
    return ['wert' => $wert, 'gruende' => $gr, 'teile' => ['ueberraschung' => round($u, 1), 'ausmass' => round($a, 1), 'prominenz' => $p, 'drama' => round($d, 1), 'neuheit' => $neu]];
}

/** Arena-Sensation der Woche als Geschichte (wenn es eine echte Überraschung gab). */
function sw_rd_arena_geschichte(array $arena): ?array {
    $k = (array) ($arena['kampf'] ?? []);
    if (!$k || empty($k['ueberraschung'])) return null;
    $gap = (int) $k['wertung_verlierer'] - (int) $k['wertung_sieger'];
    if ($gap < 250) return null;
    $sieger = array_values(array_filter((array) $k['spieler'], fn($x) => $x['sieger']));
    return ['key' => 'arena:' . $k['sieger'] . ':' . $k['verlierer'], 'art' => 'Arena-Sensation', 'fakten' => ['sieger_team' => $k['sieger'], 'verlierer_team' => $k['verlierer'],
        'klasse' => $k['art'], 'dauer_sekunden' => (int) $k['dauer_sekunden'], 'wertungsabstand' => $gap, 'sieger' => array_slice($sieger, 0, 3)], 'ort_' => 'Arena', 'an_tagen' => [$k['tag'] ?? '']];
}

/**
 * Auswahl: höchstens EINE Spieler-Geschichte (nicht derselbe Spieler wie zuletzt), höchstens zwei je Art,
 * nach Nachrichtenwert sortiert; Aufmacher = höchster Wert, zweite Geschichte = andere Art und anderer Ort.
 * $histOpt: Option für die Spieler-Sperre (Sonntag/Build getrennt).
 */
function sw_rd_auswahl(array $w, string $histOpt = 'sw_so_spieler_hist', int $histLen = 2, bool $merken = true): array {
    $ctx = sw_rd_kontext((int) $w['von']);
    $hist = (array) get_option($histOpt, []);
    $liste = array_values((array) $w['geschichten']);
    if (!empty($w['arena']) && ($ag = sw_rd_arena_geschichte((array) $w['arena']))) $liste[] = $ag;
    $bewertet = [];
    foreach ($liste as $g) {
        $b = sw_rd_bewerten($g, $ctx);
        $g['nachrichtenwert'] = $b['wert'];
        $g['_gruende'] = $b['gruende'];
        $g['_teile'] = $b['teile'];
        $bewertet[] = $g;
    }
    usort($bewertet, fn($x, $y) => $y['nachrichtenwert'] <=> $x['nachrichtenwert']);
    $ein = false; $proArt = []; $alle = [];
    foreach ($bewertet as $g) {
        if (str_starts_with((string) $g['key'], 'spieler:') || !empty($g['held']['echter_abenteurer'])) {
            if ($ein || in_array($g['key'], $hist, true)) continue;
            $ein = true;
            if ($merken) update_option($histOpt, array_slice(array_merge($hist, [$g['key']]), -$histLen), false);
        }
        $a = (string) $g['art'];
        $proArt[$a] = ($proArt[$a] ?? 0) + 1;
        if ($proArt[$a] <= 2) $alle[] = $g;
    }
    $erste = $alle[0] ?? [];
    $zweite = [];
    foreach (array_slice($alle, 1) as $g) if ($g['art'] !== ($erste['art'] ?? '') && ($g['ort_'] ?? '') !== ($erste['ort_'] ?? '')) { $zweite = $g; break; }
    $zweite = $zweite ?: ($alle[1] ?? []);
    $weitere = array_values(array_filter($alle, fn($g) => $g['key'] !== ($erste['key'] ?? '') && $g['key'] !== ($zweite['key'] ?? '')));
    $werte = array_column($alle, 'nachrichtenwert');
    sort($werte);
    $median = $werte ? $werte[intdiv(count($werte), 2)] : 0;
    $kracher = $erste && $erste['nachrichtenwert'] >= 14 && $erste['nachrichtenwert'] >= 1.5 * max(1, $median);
    return ['erste' => $erste, 'zweite' => $zweite, 'weitere' => array_slice($weitere, 0, 8), 'alle' => $alle, 'kracher' => $kracher, 'median' => $median];
}

// ======================================================================== 2. Recherche-Zettel
function sw_rd_wer(array $h): string {
    if (empty($h['name'])) return '';
    return trim($h['name'] . ' (' . trim(($h['volk'] ?? '') . ' ' . ($h['klasse'] ?? '')) . (!empty($h['fraktion']) ? ', ' . $h['fraktion'] : '') . ')');
}

/** Kurzer, sauberer Zettel aus den Rohfakten einer Geschichte. */
function sw_rd_zettel(array $g): array {
    if (!$g) return [];
    if (function_exists('sw_ba_geschichte_anreichern')) $g = sw_ba_geschichte_anreichern($g);
    $f = (array) ($g['fakten'] ?? []);
    $h = (array) ($g['held'] ?? []);
    $art = (string) ($g['art'] ?? '');
    $ort = sw_so_de((string) ($g['ort_'] ?? ($f['ort'] ?? '')));
    $namen = [];
    $kern = '';
    switch ($art) {
        case 'Belagerung':
            $s = sw_so_de((string) $f['stadt']);
            $gef = preg_match('/siegten|fiel/u', (string) ($f['ausgang'] ?? ''));
            if (function_exists('sw_z_belagerung_alt')) $f = sw_z_belagerung_alt($f);
            $ba = (int) ($f['abenteurer_im_angriff'] ?? 0); $bv = (int) ($f['abenteurer_in_der_verteidigung'] ?? 0);
            $kern = sprintf('%s wurde von der %s belagert (bis zu %d Angreifer gegen %d Verteidiger gleichzeitig%s). %s', $s, $f['angreifer_fraktion'] ?? 'Gegenseite',
                (int) ($f['angreifer'] ?? 0), (int) ($f['verteidiger'] ?? 0), $ba || $bv ? sprintf(', darunter %d und %d Abenteurer', $ba, $bv) : ', nur Heer und Stadtwachen, keine Abenteurer',
                $gef ? 'Die Angreifer siegten, der Stadtanführer fiel.' : 'Die Stadt hielt stand.');
            $ga = (int) ($f['gefallene']['angreifer'] ?? 0); $gv = (int) ($f['gefallene']['verteidiger'] ?? 0);
            if ($ga || $gv) $kern .= sprintf(' Gefallene Abenteurer: %d bei den Angreifern, %d bei den Verteidigern.', $ga, $gv);
            foreach (array_slice((array) ($f['kaempfer_der_heere'] ?? []), 0, 1) as $k)
                $kern .= sprintf(' %s kämpfte für die %s und besiegte %d Abenteurer.', mb_strtoupper(mb_substr((string) $k['name'], 0, 1)) . mb_substr((string) $k['name'], 1),
                    str_starts_with((string) $k['seite'], 'Angreifer') ? 'Angreifer' : 'Verteidiger', (int) $k['besiegte_abenteurer']);
            $ort = $s;
            break;
        case 'Gegner des Tages':
            $bsp = (string) ($f['ein_opfer_als_beispiel'] ?? ($f['opfer'][0]['name'] ?? ''));
            $kern = sprintf('%s%s (Stufe %d%s) streckte %d Abenteurer nieder%s.', $f['gegner'] ?? 'Ein Gegner', !empty($f['gegner_ist']) ? ', ' . $f['gegner_ist'] : '',
                (int) ($f['gegner_stufe'] ?? 0), !empty($f['elite_oder_boss']) ? ', Elite' : '', (int) ($f['anzahl_opfer'] ?? 0), $bsp !== '' ? ', darunter ' . $bsp : '');
            if ($bsp !== '') $namen[] = $bsp;
            break;
        case 'Kämpfe zwischen den Fraktionen':
            $k = (array) ($f['kaempfe'] ?? []);
            $orte = array_values(array_unique(array_filter(array_map(fn($x) => sw_so_de((string) ($x['ort'] ?? '')), $k))));
            $kern = sprintf('%d Gefechte zwischen Allianz und Horde abseits der Schlachtfelder, unter anderem in %s.', count($k), implode(' und ', array_slice($orte, 0, 2)) ?: 'den Grenzlanden');
            if (!empty($k[0]['sieger'])) { $kern .= ' Ein Beispiel: ' . $k[0]['sieger'] . ' besiegte ' . $k[0]['verlierer'] . '.'; $namen = [$k[0]['sieger'], $k[0]['verlierer']]; }
            break;
        case 'Senkrechtstarter':
            $kern = sprintf('%s stieg von Stufe %d auf %d.', sw_rd_wer($h) ?: 'Ein Abenteurer', (int) ($f['von_stufe'] ?? 0), (int) ($f['bis_stufe'] ?? 0));
            break;
        case 'Nemesis':
            $kern = sprintf('Der Erzfeind %s (Rang %d%s) treibt im Gebiet %s sein Unwesen; jüngstes Opfer: %s.', $f['name'] ?? '?', (int) ($f['rang'] ?? 0),
                !empty($f['eigenschaften']) ? ', ' . implode(', ', (array) $f['eigenschaften']) : '', sw_so_de((string) ($f['ort'] ?? '')), $f['opfer'] ?? 'unbekannt');
            if (!empty($f['opfer'])) $namen[] = (string) $f['opfer'];
            break;
        case 'Kopfgeldjäger':
            $kern = sprintf('%s erlegte diesen Monat %d Erzfeinde, %d davon aus Rache, %d mit Kopfgeld.', sw_rd_wer($h) ?: ($f['jaeger'] ?? ''), (int) ($f['nemesis_erlegt_diesen_monat'] ?? 0),
                (int) ($f['davon_rache'] ?? 0), (int) ($f['davon_mit_kopfgeld'] ?? 0));
            break;
        case 'David gegen Goliath':
            $kern = sprintf('%s besiegte auf Stufe %d den %s %s (Stufe %d).', sw_rd_wer($h) ?: 'Ein Abenteurer', (int) ($f['eigene_stufe'] ?? 0), $f['gegner_art'] ?? 'Gegner', $f['gegner'] ?? '', (int) ($f['gegner_stufe'] ?? 0));
            break;
        case 'Arena-Sensation':
            $s = array_map(fn($x) => $x['name'] . ' (' . trim($x['volk'] . ' ' . $x['klasse']) . ')', (array) ($f['sieger'] ?? []));
            $kern = sprintf('Im %s schlug das Außenseiter-Team %s den Favoriten %s%s – %d Wertungspunkte lagen dazwischen. Sieger: %s.', $f['klasse'] ?? 'Ring',
                $f['sieger_team'] ?? '', $f['verlierer_team'] ?? '', (int) ($f['dauer_sekunden'] ?? 0) > 0 ? ' in ' . (int) $f['dauer_sekunden'] . ' Sekunden Kampf' : '',
                (int) ($f['wertungsabstand'] ?? 0), implode(', ', $s));
            $namen = array_slice(array_column((array) ($f['sieger'] ?? []), 'name'), 0, 2);
            break;
        case 'Pechsträhne':
            $geg = array_count_values(array_filter(array_map(fn($x) => (string) ($x['gegner'] ?? ''), (array) ($f['niederlagen'] ?? []))));
            arsort($geg);
            $kern = sprintf('%s unterlag %d-mal, meist gegen %s.', sw_rd_wer($h) ?: 'Ein Abenteurer', (int) ($f['anzahl_niederlagen'] ?? 0), (string) (array_key_first($geg) ?: 'denselben Gegner'));
            break;
        case 'Unterwegs gesichtet':
            $e = array_slice(array_filter((array) ($f['erlebnisse'] ?? []), fn($x) => !preg_match('/„“|Stufe \d+ erreicht/u', (string) $x)), 0, 2);
            $kern = sprintf('%s war unterwegs in %s%s.', sw_rd_wer($h), implode(', ', array_map('sw_so_de', (array) ($f['orte'] ?? []))), $e ? ': ' . implode('; ', $e) : '');
            break;
        case 'Weitgereist':
            $o = array_map('sw_so_de', (array) ($f['orte_in_reihenfolge'] ?? []));
            $kern = sprintf('%s reiste von %s bis %s.', sw_rd_wer($h) ?: 'Ein Abenteurer', $o[0] ?? '?', end($o) ?: '?');
            break;
        default:
            if (!empty($f['kern'])) {   // Buntes (sw_build_buntes): fertiger Kern, Namen stehen dabei
                $kern = (string) $f['kern'];
                $namen = array_values(array_map('strval', (array) ($f['namen'] ?? [])));
            } else $kern = trim(sw_rd_wer($h) . ' – ' . $art);
    }
    if (!empty($h['name'])) array_unshift($namen, (string) $h['name']);
    $z = ['art' => $art, 'ort' => $ort, 'kern' => sw_so_de($kern), 'besonderes' => array_values((array) ($g['_gruende'] ?? [])),
        'an_tagen' => array_values((array) ($g['an_tagen'] ?? [])), 'namen' => array_values(array_unique(array_slice($namen, 0, 2))), 'fraktion' => (string) ($g['fraktion'] ?? ''),
        'nachrichtenwert' => $g['nachrichtenwert'] ?? null];
    if (!empty($f['gegner_ist'])) $z['gegner_ist'] = (string) $f['gegner_ist'];
    if (!empty($h['wesen'])) $z['wesen_der_hauptfigur'] = (string) $h['wesen'];
    if (!empty($g['vorgeschichte'][0]['titel'])) $z['frueher_berichtet'] = (string) $g['vorgeschichte'][0]['titel'];
    return $z;
}

// ======================================================================== 3. Sport-Höhepunkte
function sw_rd_sport($db, array $n, int $from, int $to): array {
    $a = wp_date('Y-m-d H:i:s', $from); $b = wp_date('Y-m-d H:i:s', $to);
    $kaempfe = sw_lm_rows($db, "SELECT * FROM {$n['char']}.log_arena_fights WHERE time BETWEEN '$a' AND '$b' ORDER BY time");
    if (!$kaempfe) return [];
    foreach ($kaempfe as &$k) $k['duration'] = sw_arena_dauer($k['duration']);   // ohne Vorbereitungszeit (SW-116)
    unset($k);
    $teams = [];
    foreach (sw_lm_rows($db, "SELECT arenaTeamId AS id, name FROM {$n['char']}.arena_team") as $t) $teams[(int) $t['id']] = (string) $t['name'];
    $ids = implode(',', array_map(fn($k) => (int) $k['fight_id'], $kaempfe));
    $mit = [];
    foreach (sw_lm_rows($db, "SELECT m.fight_id, m.name, m.guid, m.team, m.damage, m.heal, m.kblows, c.race, c.class FROM {$n['char']}.log_arena_memberstats m
        LEFT JOIN {$n['char']}.characters c ON c.guid = m.guid WHERE m.fight_id IN ($ids)") as $m) $mit[(int) $m['fight_id']][] = $m;
    $art = fn($k) => SW_SO_ARENA[(int) $k['type']] ?? '';
    $person = fn($m) => ['name' => (string) $m['name'], 'volk' => sw_so_volk((int) $m['race']), 'klasse' => sw_so_klasse((int) $m['class'])];
    $schaden = function ($k, $team) use ($mit) { $s = 0; foreach ((array) ($mit[(int) $k['fight_id']] ?? []) as $m) if ((int) $m['team'] === (int) $team) $s += (int) $m['damage']; return $s; };
    $h = [];
    // schnellster Sieg, knappster und einseitigster Kampf
    $schnell = null; $knapp = null; $einseitig = null;
    foreach ($kaempfe as $k) {
        if ((int) $k['duration'] <= 0) continue;
        if (!$schnell || (int) $k['duration'] < (int) $schnell['duration']) $schnell = $k;
        $sw = $schaden($k, $k['winner']); $sl = $schaden($k, $k['loser']);
        if ($sw > 0 && $sl > 0) {
            $q = abs($sw - $sl) / max($sw, $sl);
            if (!$knapp || $q < $knapp[1]) $knapp = [$k, $q, $sw, $sl];
            $r = $sw / $sl;
            if (!$einseitig || $r > $einseitig[1]) $einseitig = [$k, $r, $sw, $sl];
        }
    }
    $kampf = fn($k) => ['sieger' => $teams[(int) $k['winner']] ?? '?', 'verlierer' => $teams[(int) $k['loser']] ?? '?', 'klasse' => $art($k), 'dauer_sekunden' => (int) $k['duration'],
        'tag' => wp_date('l', strtotime((string) $k['time']))];
    if ($schnell) $h['schnellster_sieg'] = $kampf($schnell);
    if ($knapp) $h['knappster_kampf'] = $kampf($knapp[0]) + ['schaden_sieger' => $knapp[2], 'schaden_verlierer' => $knapp[3]];
    if ($einseitig && $einseitig[1] >= 2) $h['einseitigster_sieg'] = $kampf($einseitig[0]) + ['schaden_sieger' => $einseitig[2], 'schaden_verlierer' => $einseitig[3]];
    // Einzelkönner, Wochensummen
    $best = ['schaden' => null, 'heilung' => null]; $kb = []; $sp = [];
    foreach ($mit as $fid => $liste) foreach ($liste as $m) {
        if (!$best['schaden'] || (int) $m['damage'] > (int) $best['schaden']['damage']) $best['schaden'] = $m;
        if (!$best['heilung'] || (int) $m['heal'] > (int) $best['heilung']['heal']) $best['heilung'] = $m;
        $g = (int) $m['guid'];
        $kb[$g] = ($kb[$g] ?? 0) + (int) $m['kblows'];
        $sp[$g] = $person($m) + ['guid' => $g];
    }
    if ($best['schaden']) $h['schadenskoenig'] = $person($best['schaden']) + ['schaden_in_einem_kampf' => (int) $best['schaden']['damage']];
    if ($best['heilung'] && (int) $best['heilung']['heal'] > 0) $h['heiler_der_woche'] = $person($best['heilung']) + ['heilung_in_einem_kampf' => (int) $best['heilung']['heal']];
    arsort($kb);
    if ($kb) { $g = array_key_first($kb); $h['meiste_todesstoesse'] = $sp[$g] + ['todesstoesse' => $kb[$g]]; }
    // Prügelknabe (meiste Niederlagen) und längste Siegesserie
    $nied = []; $serie = []; $max = [];
    foreach ($kaempfe as $k) {
        $nied[(int) $k['loser']] = ($nied[(int) $k['loser']] ?? 0) + 1;
        $serie[(int) $k['winner']] = ($serie[(int) $k['winner']] ?? 0) + 1;
        $max[(int) $k['winner']] = max($max[(int) $k['winner']] ?? 0, $serie[(int) $k['winner']]);
        $serie[(int) $k['loser']] = 0;
    }
    arsort($nied); arsort($max);
    if ($nied) $h['pruegelknabe'] = ['team' => $teams[array_key_first($nied)] ?? '?', 'niederlagen' => reset($nied)];
    if ($max && reset($max) >= 3) $h['laengste_siegesserie'] = ['team' => $teams[array_key_first($max)] ?? '?', 'siege_in_folge' => reset($max)];
    // Prunk: bestes getragenes Stück und beste Gesamtausrüstung unter allen Arenakämpfern
    $guids = implode(',', array_map('intval', array_keys($sp)));
    if ($guids !== '') {
        $items = sw_lm_rows($db, "SELECT ci.guid, t.ItemLevel, t.Quality, COALESCE(NULLIF(l.Name, ''), t.name) AS name FROM {$n['char']}.character_inventory ci
            JOIN {$n['char']}.item_instance ii ON ii.guid = ci.item JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
            WHERE ci.bag = 0 AND ci.slot < 19 AND ci.slot NOT IN (3, 18) AND ci.guid IN ($guids)");
        $top = null; $schnitt = [];
        foreach ($items as $it) {
            $g = (int) $it['guid'];
            $schnitt[$g][] = (int) $it['ItemLevel'];
            if (!$top || [(int) $it['Quality'], (int) $it['ItemLevel']] > [(int) $top['Quality'], (int) $top['ItemLevel']]) $top = $it;
        }
        if ($top) $h['prunkstueck'] = ['gegenstand' => (string) $top['name'], 'gegenstandsstufe' => (int) $top['ItemLevel'], 'qualitaet' => (int) $top['Quality'] >= 5 ? 'legendär' : ((int) $top['Quality'] === 4 ? 'episch' : 'selten')] + $sp[(int) $top['guid']];
        $avg = array_map(fn($l) => array_sum($l) / count($l), array_filter($schnitt, fn($l) => count($l) >= 8));
        arsort($avg);
        if ($avg) { $g = array_key_first($avg); $h['bestausgeruestet'] = $sp[$g] + ['durchschnittliche_gegenstandsstufe' => (int) round(reset($avg))]; }
    }
    unset($h['schadenskoenig']['guid'], $h['heiler_der_woche']['guid'], $h['meiste_todesstoesse']['guid'], $h['prunkstueck']['guid'], $h['bestausgeruestet']['guid']);
    return $h;
}

// ======================================================================== 4. Wocheninterview
/**
 * Porträt der Woche (SW-118, vorher „Interview“ – zweimal hintereinander ein Kopfgeldjäger): Die Rolle wechselt jede Woche
 * (SW_RD_ROLLEN, Option sw_iv_rollen merkt die letzten drei). Gesprächspartner ist ein Bewohner aus einer Geschichte dieser Rolle,
 * nicht in den letzten 4 Wochen porträtiert; findet sich für keine neue Rolle jemand, irgendeine Rolle, zuletzt ein Arena-Held.
 */
const SW_RD_ROLLEN = [
    'haendler' => ['Der Händler', ['Kaufrausch', 'Reichenliste'], 'Geschäfte, Preise, das Auktionshaus und wie man zu Gold kommt'],
    'gilde' => ['Aus dem Gildenleben', ['Gildenleben'], 'die Gilde, Zusammenhalt, neue Mitglieder und gemeinsame Ziele'],
    'reisender' => ['Der Weitgereiste', ['Weitgereist', 'Unterwegs gesichtet'], 'die Wege, Orte und Begegnungen unterwegs'],
    'aufsteiger' => ['Der Aufsteiger', ['Senkrechtstarter', 'Wettlauf an die Spitze', 'Große Aufgabe erfüllt'], 'der schnelle Aufstieg, Lehrmeister und Ziele'],
    'freunde' => ['Eine Freundschaft', ['Dicke Freunde'], 'die Freundschaft: wie sie begann und was sie trägt'],
    'stammgast' => ['Der Stammgast', ['Taverne-Klatsch'], 'den Stammtisch, das Gerede und was die Leute bewegt'],
    'kaempfer' => ['Der Kämpfer', ['Kopfgeldjäger', 'David gegen Goliath', 'Arena-Sensation', 'Erzrivalen', 'Nemesis', 'Gegner des Tages', 'Pechsträhne', 'Boss bezwungen'],
        'Kämpfe, Mut und Gegner'],
];

function sw_rd_interview_fakten(array $aus, array $w) {
    $hist = (array) get_option('sw_iv_hist', []);
    $db = sw_lm_connect();
    if (!$db) return null;
    $n = sw_lm_db_names();
    $botGuid = function (string $name) use ($db, $n): int {   // Bunte Geschichten tragen Namen statt GUIDs
        if ($name === '' || $name === 'ein Abenteurer') return 0;
        $r = sw_lm_rows($db, "SELECT c.guid FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.name = '"
            . mysqli_real_escape_string($db, $name) . "' AND UPPER(a.username) LIKE 'RNDBOT%' AND c.guid NOT IN (2,3,4) LIMIT 1");
        return (int) ($r[0]['guid'] ?? 0);
    };
    $frei = function (int $g) use ($db, $n, $hist): bool {
        if ($g <= 0 || (!empty($hist[$g]) && strtotime($hist[$g]) > time() - 28 * DAY_IN_SECONDS)) return false;
        return (bool) sw_lm_rows($db, "SELECT 1 FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid = $g AND UPPER(a.username) LIKE 'RNDBOT%' AND c.guid NOT IN (2,3,4)");
    };
    // Kandidaten je Rolle in der Reihenfolge des Nachrichtenwerts
    $jeRolle = [];
    foreach ($aus['alle'] as $g) {
        if (!empty($g['held']['echter_abenteurer'])) continue;
        $rolle = '';
        foreach (SW_RD_ROLLEN as $k => [, $arten]) if (in_array((string) ($g['art'] ?? ''), $arten, true)) { $rolle = $k; break; }
        if ($rolle === '') continue;
        $guids = !empty($g['_held']) ? [(int) $g['_held']] : array_map($botGuid, array_map('strval', (array) ($g['fakten']['namen'] ?? [])));
        foreach ($guids as $gg) if ($gg) $jeRolle[$rolle][] = [$gg, $g];
    }
    $letzte = array_slice((array) get_option('sw_iv_rollen', []), -3);
    $reihe = array_merge(array_diff(array_keys(SW_RD_ROLLEN), $letzte), $letzte);   // neue Rollen zuerst, die zuletzt genutzten hinten
    $guid = 0; $geschichte = null; $rolle = '';
    foreach ($reihe as $r) {
        foreach ((array) ($jeRolle[$r] ?? []) as [$g, $story]) if ($frei($g)) { $guid = $g; $geschichte = $story; $rolle = $r; break 2; }
    }
    if (!$guid) {   // Arena-Held als Ersatz
        foreach ((array) ($w['sport'] ?? []) as $x) if (is_array($x) && !empty($x['name'])) {
            $g = $botGuid((string) $x['name']);
            if ($frei($g)) { $guid = $g; $rolle = 'kaempfer'; break; }
        }
    }
    if (!$guid) { mysqli_close($db); return null; }
    $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, g.name AS gilde, p.personality, t.prompt FROM {$n['char']}.characters c
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = c.guid LEFT JOIN {$n['char']}.mod_ollama_chat_personality_templates t ON t.`key` = p.personality
        WHERE c.guid = $guid")[0] ?? null;
    $von = (int) $w['von'];
    $chronik = array_map(fn($r) => ['titel' => (string) $r['title'], 'auszug' => mb_strimwidth(preg_replace('/\s+/', ' ', (string) $r['chapter_text']), 0, 500, ' …')],
        sw_lm_rows($db, "SELECT title, chapter_text FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $guid AND UNIX_TIMESTAMP(created_at) >= $von ORDER BY created_at DESC LIMIT 3"));
    mysqli_close($db);
    if (!$c) return null;
    $wesen = trim((string) ($c['prompt'] ?? ''));
    return ['char' => $c, 'rolle' => $rolle, 'fakten' => ['rolle_im_portraet' => SW_RD_ROLLEN[$rolle][0] ?? '', 'gespraechsthema' => SW_RD_ROLLEN[$rolle][2] ?? '',
        'name' => $c['name'], 'volk' => sw_so_volk((int) $c['race']), 'klasse' => sw_so_klasse((int) $c['class']),
        'geschlecht' => (int) $c['gender'] === 1 ? 'weiblich' : 'männlich', 'aktuelle_stufe' => (int) $c['level'], 'fraktion' => sw_z_fraktion((int) $c['race']),
        'gilde' => (string) ($c['gilde'] ?? ''), 'wesen' => mb_strimwidth($wesen, 0, 400, '…'),
        'erlebnis_der_woche' => $geschichte ? sw_rd_zettel($geschichte) : null, 'tagebuch_der_woche' => $chronik]];
}

/** Interview-Antwort ins Format von features/interview.php (für Satz und Bildnis). */
function sw_rd_interview_daten(array $ivf, array $r): ?array {
    $qa = [];
    foreach ((array) ($r['fragen'] ?? []) as $x) if (!empty($x['frage']) && !empty($x['antwort'])) $qa[] = ['f' => trim((string) $x['frage']), 'a' => trim((string) $x['antwort'])];
    if (count($qa) < 3) return null;
    $c = $ivf['char'];
    $img = function_exists('sw_sb_story_row') ? (int) (sw_sb_story_row((int) $c['guid'])['image_id'] ?? 0) : 0;
    $hist = (array) get_option('sw_iv_hist', []);
    $hist[(int) $c['guid']] = wp_date('Y-m-d');
    update_option('sw_iv_hist', array_slice($hist, -200, null, true), false);
    if (!empty($ivf['rolle'])) update_option('sw_iv_rollen', array_slice(array_merge((array) get_option('sw_iv_rollen', []), [(string) $ivf['rolle']]), -6), false);
    return ['guid' => (int) $c['guid'], 'name' => (string) $c['name'], 'race' => (int) $c['race'], 'class' => (int) $c['class'], 'gender' => (int) $c['gender'],
        'level' => (int) $c['level'], 'guild' => (string) ($c['gilde'] ?? ''), 'image_id' => $img, 'titel' => trim((string) ($r['titel'] ?? ''), " \"„“”'»«"),
        'vorspann' => (string) ($r['vorspann'] ?? ''), 'fragen' => array_slice($qa, 0, 6), 'zeit' => time(), 'rolle' => (string) (SW_RD_ROLLEN[$ivf['rolle'] ?? ''][0] ?? '')];
}

// ======================================================================== 5. Anfragen (ein Aufruf je Artikel) und Lektorat
function sw_rd_anfrage(string $system, string $user, int $max = 1500, float $temp = 0.75): array {
    // Claude denkt immer (Pflicht bei OpenRouter); Denkbudget begrenzen und dem Text eigenen Platz lassen – sonst bricht er ab (finish: length)
    return ['model' => sw_rd_modell(), 'temperature' => $temp, 'max_tokens' => $max * 2 + 1600, 'reasoning' => ['max_tokens' => 1200],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
}

function sw_rd_persona(array $w, string $rolle): string {
    $p = SW_Z_REDAKTION[$rolle] ?? null;
    return sw_so_regeln($w) . ($p ? ' Du bist ' . $p['name'] . ', ' . $p['titel'] . ' des Azeroth-Kurier. Deine Stimme: ' . $p['stimme'] . '.' : '') . SW_RD_STIL . ' Antworte nur mit JSON.';
}

/** Alle Sonntags-Anfragen. Ergebnis: ['bodies' => key => body, 'auswahl' => …, 'zettel' => …, 'ivf' => Interview-Fakten, 'motiv' => Kriegsbild-Motiv]. */
function sw_rd_sonntag_anfragen(array $w, bool $merken = true): array {
    $aus = sw_rd_auswahl($w, 'sw_so_spieler_hist', 2, $merken);
    // SW-118 Geschichte der Woche: Was sich über mehrere Tage entwickelt hat, zählt mehr (+1,5 je weiterem Tag, höchstens +3);
    // was diese Woche schon Aufmacher im Build war, verliert 4 Punkte (eine gefallene Hauptstadt nicht)
    $buildVorn = [];
    foreach ((function_exists('sw_build_themen_hist') ? sw_build_themen_hist() : []) as $h) {
        if (($h['blatt'] ?? 'build') === 'build' && !empty($h['datum']) && strtotime((string) $h['datum']) >= (int) $w['von'] - DAY_IN_SECONDS && !empty($h['aufmacher']['key'])) $buildVorn[(string) $h['aufmacher']['key']] = true;
    }
    foreach ($aus['alle'] as &$g) {
        $tage = count((array) ($g['an_tagen'] ?? []));
        if ($tage >= 2) { $g['nachrichtenwert'] = round((float) $g['nachrichtenwert'] + min(3.0, 1.5 * ($tage - 1)), 1); $g['_gruende'][] = 'entwickelte sich über ' . $tage . ' Tage'; }
        if (!empty($buildVorn[(string) $g['key']]) && !preg_match('/siegten|fiel/u', (string) ($g['fakten']['ausgang'] ?? ''))) $g['nachrichtenwert'] = round((float) $g['nachrichtenwert'] - 4, 1);
    }
    unset($g);
    usort($aus['alle'], fn($x, $y) => $y['nachrichtenwert'] <=> $x['nachrichtenwert']);
    $aus['erste'] = $aus['alle'][0] ?? [];
    $aus['zweite'] = [];
    foreach (array_slice($aus['alle'], 1) as $g) if ($g['art'] !== ($aus['erste']['art'] ?? '') && ($g['ort_'] ?? '') !== ($aus['erste']['ort_'] ?? '')) { $aus['zweite'] = $g; break; }
    $aus['zweite'] = $aus['zweite'] ?: ($aus['alle'][1] ?? []);
    $aus['weitere'] = array_slice(array_values(array_filter($aus['alle'], fn($g) => $g['key'] !== ($aus['erste']['key'] ?? '') && $g['key'] !== ($aus['zweite']['key'] ?? ''))), 0, 8);
    // SW-117: gemeinsame Themenhistorie mit dem Build (sw_build_mischen) – der Sonntag bringt nicht den Aufmacher vom Samstag noch einmal,
    // und was die Woche über groß im Build stand, rückt nach hinten. Eine gefallene Hauptstadt bleibt vorn.
    if (function_exists('sw_build_mischen') && function_exists('sw_build_themen_hist')) {
        $hist = sw_build_themen_hist();
        $mix = sw_build_mischen((array) $aus['alle'], $hist, 8);
        // Der Sonntag hat nur die Wochengeschichten (ohne das Bunte des Build): Wird der gemischte Aufmacher zu schwach
        // (unter 60 % der stärksten Geschichte), bleibt die Rangfolge – nur nicht derselbe Aufmacher wie zuletzt.
        $best = (float) ($aus['alle'][0]['nachrichtenwert'] ?? 0);
        if ($mix['erste'] && (float) ($mix['erste']['nachrichtenwert'] ?? 0) < 0.6 * $best) {
            $zuletzt = (string) ($hist[0]['aufmacher']['key'] ?? '');
            $mix = [];
            if ($zuletzt !== '' && ($aus['erste']['key'] ?? '') === $zuletzt && $aus['zweite']) {
                [$aus['erste'], $aus['zweite']] = [$aus['zweite'], $aus['erste']];
            }
        }
        if (!empty($mix['erste'])) {
            $aus['erste'] = $mix['erste'];
            $aus['zweite'] = $mix['zweite'] ?: $aus['zweite'];
            $aus['weitere'] = array_values(array_filter(array_merge([$mix['dritte']], $mix['weitere']), fn($g) => !empty($g['key'])));
        }
    }
    $z1 = sw_rd_zettel($aus['erste']); $z2 = sw_rd_zettel($aus['zweite']);
    $zw = array_map('sw_rd_zettel', array_slice($aus['weitere'], 0, 6));
    $J = fn($v) => sw_z_fakten_json($v);
    $woche = ['zeitraum' => wp_date('j. F', $w['von']) . ' bis ' . wp_date('j. F', $w['bis']), 'zahlen_der_woche' => $w['zahlen'],
        'belagerungen' => array_map(fn($b) => $b['stadt'] . ($b['gefallen'] ? ' gefallen' : ' gehalten'), (array) ($w['belagerungen'] ?? []))];
    // Kriegsbild-Motiv (Bildarchiv findet es wieder): gefallene Stadt > Belagerung > meistgespieltes Schlachtfeld
    $en = ['Silbermond' => 'Silvermoon', 'Sturmwind' => 'Stormwind', 'Eisenschmiede' => 'Ironforge', 'Unterstadt' => 'Undercity', 'Donnerfels' => 'Thunder Bluff',
        'Die Exodar' => 'the Exodar', 'Arathibecken' => 'Arathi Basin', 'Kriegshymnenschlucht' => 'Warsong Gulch', 'Alteractal' => 'Alterac Valley', 'Auge des Sturms' => 'Eye of the Storm'];
    $bel = (array) ($w['belagerungen'] ?? []);
    usort($bel, fn($p, $q) => (int) $q['gefallen'] <=> (int) $p['gefallen']);
    if ($bel) $motiv = ['tag' => 'belagerung:' . $bel[0]['stadt'], 'en' => 'the siege of ' . ($en[$bel[0]['stadt']] ?? $bel[0]['stadt']) . ($bel[0]['gefallen'] ? ' (the attackers win)' : ' (the city holds)')];
    else {
        $sfw = (array) ($w['schlachten'] ?? []);
        uasort($sfw, fn($p, $q) => (int) $q['schlachten'] <=> (int) $p['schlachten']);
        $nm = (string) (array_key_first($sfw) ?: 'Arathibecken');
        $motiv = ['tag' => 'schlachtfeld:' . $nm, 'en' => 'a battle in ' . ($en[$nm] ?? $nm)];
    }
    $krieg = ['schlachtfelder' => (array) ($w['schlachten'] ?? []), 'belagerungen' => $w['belagerungen'] ?? [], 'ehrenhafte_siege_je_fraktion' => $w['ehre']['fraktionen'] ?? []];
    $l = (array) $w['letzte'];
    $b = [];
    $b['titel'] = sw_rd_anfrage(sw_rd_persona($w, 'chef'), "Du entscheidest die Titelseite der Sonntagsausgabe. Der Aufmacher ist die Geschichte der Woche: "
        . ($aus['kracher'] ? 'ein echter Kracher.' : 'die Geschichte mit dem stärksten Verlauf der Woche – kein Routine-Ereignis aufblasen.')
        . ' Die Sonntagszeitung ist ein Wochenmagazin, kein zweiter Build: Sie erzählt, was sich entwickelt hat, statt Tagesmeldungen zu wiederholen.'
        . "\nRecherche-Zettel Aufmacher:\n" . $J($z1) . "\nWeitere Themen der Woche:\n" . $J([$z2] + $zw) . "\nDie Woche:\n" . $J($woche)
        . "\n\nAntworte mit JSON:\n" . '{"schlagzeile":"höchstens 5 Wörter, packend, sachlich richtig zum Aufmacher","unterzeile":"eine Zeile, 12–22 Wörter, nennt Aufmacher und zwei weitere große Themen",'
        . '"thema":"2–4 Wörter fürs Inhaltsverzeichnis",'
        . '"titelbild":{"szene":"auf ENGLISCH: konkrete Kupferstich-Szene zum Aufmacher – Ort und Geschehen; eine Figur nur zeigen, wenn Volk oder Kreaturart auf dem Zettel steht (gegner_ist), sonst Ort und Folgen; Fraktionsbanner nur bei Belagerung oder Schlachtfeld","unterschrift":"deutsche Bildunterschrift, 10–20 Wörter"}}', 900);
    $b['aufmacher'] = sw_rd_anfrage(sw_rd_persona($w, 'chef'), "Schreibe die Geschichte der Woche als Reportage (SW-118): Wie fing es an, wie entwickelte es sich über die Tage (an_tagen), "
        . "wer steckt dahinter, und was bedeutet es für Azeroth? Szenen und Zusammenhang statt Aufzählung; nur Fakten vom Zettel.\nRecherche-Zettel:\n" . $J($z1)
        . "\n\nAntworte mit JSON:\n" . '{"ort":"Dachzeile: der Ort vom Zettel","text":"150–190 Wörter in drei Absätzen (Absatz mit \n\n trennen)"}', 1200);
    $b['zweite'] = sw_rd_anfrage(sw_rd_persona($w, 'polizei'), "Schreibe den zweiten Artikel der Titelseite. Blickwinkel: knapp, trocken, mit einem klaren Schluss.\nRecherche-Zettel:\n" . $J($z2)
        . "\n\nAntworte mit JSON:\n" . '{"ort":"Dachzeile: der Ort vom Zettel","text":"75–95 Wörter"}', 700);
    $b['wort'] = sw_rd_anfrage(sw_rd_persona($w, 'chef'), "Schreibe „Ein Wort zur Woche“: einen Leitartikel, der die Woche einordnet – ein Gedanke, eine Meinung, trockener Humor, keine Zusammenfassung aller Ereignisse.\nDie großen Themen:\n"
        . $J(array_merge([$z1, $z2], array_slice($zw, 0, 3))) . "\n\nAntworte mit JSON:\n" . '{"text":"80–100 Wörter"}', 700);
    $b['krieg'] = sw_rd_anfrage(sw_rd_persona($w, 'abenteuer'), "Schreibe den Kriegsbericht der Woche. Die Ergebnisse druckt die Zeitung als Zahlen daneben – erzähle, wie es lief, wer herausragte, was es bedeutet. Höchstens eine Zahl je Absatz.\nFakten:\n" . $J($krieg)
        . "\n\nAntworte mit JSON:\n" . '{"schlachtfelder":[{"name":"exakter Name aus den Fakten","text":"25–40 Wörter"}],"belagerungen":"25–40 Wörter, oder leer wenn es keine gab",'
        . '"kriegsbild":{"szene":"auf ENGLISCH: breiter Kupferstich, Motiv steht fest: ' . $motiv['en'] . ' – Allianz unter blauen Bannern mit goldenem Löwen gegen Horde unter roten Bannern mit schwarzem Horde-Zeichen, konkrete Landschaft","unterschrift":"deutsche Bildunterschrift, 12–22 Wörter"}}', 1100);
    $b['karikatur'] = sw_rd_anfrage(sw_rd_persona($w, 'chef'), "Entwirf die Karikatur der Woche zu einem der Themen. Eine erfundene, humorvolle Sprechzeile ist hier ausdrücklich erlaubt – gutmütiger Spott, keine Seite bevorzugt. Die Szene darf nicht von Schrift, Schildern, Anzeigetafeln oder Zahlen leben – im Bild steht kein Text; der Witz steckt in Figuren, Haltung und Gegensatz.\nThemen:\n"
        . $J(array_merge([$z1, $z2], array_slice($zw, 0, 3))) . "\n\nAntworte mit JSON:\n"
        . '{"szene":"auf ENGLISCH: eine klare Karikatur mit zwei oder drei erkennbaren Figuren (Volk/Kreatur vom Zettel), ein komischer Gegensatz","zitat":"deutsche Sprechzeile, höchstens 20 Wörter","erklaerung":"ein deutscher Satz: wer spricht zu wem"}', 600, 0.95);
    $b['jagd'] = sw_rd_anfrage(sw_rd_persona($w, 'jagd'), "Schreibe den Jagdtipp der Woche. Keine Namen von Abenteurern.\nFakten:\n" . $J($l['jagdtipp'] ?? [])
        . "\n\nAntworte mit JSON:\n" . '{"gebiet":"empfohlenes Gebiet (exakter Name)","ziel":"gefährlichster oder lohnendster Gegner dort (exakter Name)","text":"60–80 Wörter, ein Rat aus Erfahrung"}', 700);
    $b['rohstoff'] = sw_rd_anfrage(sw_rd_persona($w, 'rohstoff'), "Schreibe die Rubrik „Wo findet man …?“.\nFakten:\n" . $J($l['rohstoff'] ?? []) . "\n\nAntworte mit JSON:\n" . '{"text":"50–70 Wörter"}', 600);
    $b['briefe'] = sw_rd_anfrage(sw_so_regeln($w) . SW_RD_STIL . ' Du schreibst Leserbriefe an den Azeroth-Kurier in der Ich-Form, jeder Brief im Ton seines Wesens. Antworte nur mit JSON.',
        "Schreibe je einen kurzen Leserbrief für jede Figur: eine Meinung, Sorge oder ein Stolz zu ihrem bemerkenswertesten Erlebnis ODER zu einem großen Thema der Woche.\nFakten:\n"
        . $J(['briefschreiber' => array_slice((array) ($l['leserbrief_schreiber'] ?? []), 0, 3), 'grosse_themen_der_woche' => array_map(fn($z) => $z['kern'] ?? '', array_filter([$z1, $z2]))])
        . "\n\nAntworte mit JSON:\n" . '{"briefe":[{"name":"exakter Name","volk":"Volk im Singular (z. B. Taure, Zwergin)","herkunft":"Herkunftszeile mit Artikel, z. B. „Aus Tirisfal“, „Aus dem Arathibecken“","text":"30–45 Wörter, ein Gedanke"}]}', 800, 0.9);
    $sport = (array) ($w['sport'] ?? []);
    if (!empty($w['arena']) || $sport) {
        $b['sport'] = sw_rd_anfrage(sw_so_regeln($w) . ' Du bist Torvald Schmetterhand, Sportmoderator des Azeroth-Kurier: ein Zwerg aus Eisenschmiede, der den Arena-Spieltag erzählt wie ein mitreißender Kommentator – '
            . 'Tempo, Spannung, Fachsprache, Witz, aber fair zu beiden Fraktionen und genau bei den Fakten. Teamnamen exakt übernehmen. Keine Uhrzeiten. Antworte nur mit JSON.',
            "Moderiere den Arena-Rückblick der Woche. Wer hat wen verprügelt? Was war der schnellste K.-o., der knappste Kampf, die größte Überraschung? Wer trug die krasseste Ausrüstung? Wer ist der Prügelknabe?\nHöhepunkte:\n"
            . $J($sport) . "\nTabelle und Kampf der Woche:\n" . $J(array_diff_key((array) ($w['arena'] ?? []), ['kampf' => 1]) + ['kampf_der_woche' => $w['arena']['kampf'] ?? null])
            . "\n\nAntworte mit JSON:\n" . '{"titel":"3–6 Wörter, knackig","text":"60–80 Wörter Moderation in einem Absatz, mitreißend","kampf":"30–45 Wörter: der Kampf der Woche als Szene, oder leer"}', 800, 0.85);
    }
    // SW-118: Die Börse der Woche (Marktreporter) und die Woche am Stammtisch
    $mg = (array) ($w['magazin'] ?? []);
    if (!empty($mg['boerse'])) {
        $b['boerse'] = sw_rd_anfrage(sw_rd_persona($w, 'markt'), "Schreibe die Spalte „Die Börse der Woche“: Wohin ging der Markt in sieben Tagen, welche Waren stiegen oder stürzten, wie stehen die Häuser der Wölfe? "
            . "Der Gold-Index ist ein PREISindex: steigt er, wird alles teurer und Gold ist weniger wert – nie umgekehrt. Zahlen und Waren exakt wie in den Fakten. Die Tabellen druckt die Zeitung daneben.\nFakten:\n"
            . $J($mg['boerse']) . "\n\nAntworte mit JSON:\n" . '{"titel":"3–6 Wörter","text":"70–90 Wörter"}', 700);
    }
    if (!empty($mg['taverne']['themen'])) {
        $b['taverne'] = sw_rd_anfrage(sw_so_regeln($w) . SW_RD_STIL . ' Du bist Hilde Kesselbrand, Wirtin am Stammtisch der Taverne (dem Forum der Website): gesellig, neugierig, '
            . 'ein bisschen klatschsüchtig, aber nie gemein. Antworte nur mit JSON.',
            "Schreibe den Wochenrückblick vom Stammtisch: worüber geredet wurde, wer am lautesten mitredete, was die Leute bewegte. Themen und Namen exakt aus den Fakten, nichts dazuerfinden, keine wörtlichen Zitate außer dem gelieferten.\nFakten:\n"
            . $J(['themen' => array_map(fn($t) => array_diff_key($t, ['url' => 1]), (array) $mg['taverne']['themen']), 'antworten_der_woche' => (int) ($mg['taverne']['antworten_woche'] ?? 0)])
            . "\n\nAntworte mit JSON:\n" . '{"text":"50–70 Wörter"}', 600, 0.85);
    }
    $ivf = sw_rd_interview_fakten($aus, $w);
    if ($ivf) {
        $b['interview'] = sw_rd_anfrage(sw_so_regeln($w) . SW_RD_STIL . ' Du führst für den Azeroth-Kurier das Gespräch zum Porträt der Woche. Die Fragen drehen sich um das gespraechsthema der Rolle. Die Figur antwortet in ihrem Wesen, lebendig und glaubwürdig. '
            . 'Nenne ihre Stufe höchstens als aktuelle_stufe. Keine Uhrzeiten, keine Aufzählung von Erfolgen, Kochen oder Angeln nur, wenn es das Erlebnis der Woche ist. Antworte nur mit JSON.',
            "Fakten zur Figur und ihrer Woche:\n" . $J($ivf['fakten']) . "\n\nAntworte mit JSON:\n"
            . '{"titel":"ein starkes Zitat aus dem Gespräch als Überschrift, 6–12 Wörter","vorspann":"35–50 Wörter: wer, warum sie diese Woche bemerkenswert war","fragen":[{"frage":"…","antwort":"…"}]}  (genau 5 Fragen, Antworten je 30–60 Wörter)', 1400, 0.85);
    }
    return ['bodies' => $b, 'auswahl' => $aus, 'zettel' => ['erste' => $z1, 'zweite' => $z2, 'weitere' => $zw], 'ivf' => $ivf, 'motiv' => $motiv];
}

/** Lektorat: alle Texte gegen die Zettel prüfen, gleiche Struktur zurück. */
function sw_rd_lektorat_anfrage(array $w, array $texte, array $zettel): array {
    $pruefen = array_intersect_key($texte, array_flip(['titel', 'aufmacher', 'zweite', 'wort', 'krieg', 'sport', 'interview', 'jagd', 'rohstoff', 'briefe', 'boerse', 'taverne']));
    return sw_rd_anfrage(sw_so_regeln($w) . ' Du bist das Lektorat des Azeroth-Kurier: genau, unbestechlich, stilsicher. Antworte nur mit JSON.',
        "Prüfe und verbessere die Texte der Sonntagsausgabe.\nRegeln: Fakten müssen zu den Recherche-Zetteln passen – Falsches korrigieren, Erfundenes streichen. Unklare oder verschachtelte Sätze klar machen. "
        . "Namenslisten auf höchstens zwei Namen kürzen. Uhrzeiten entfernen. Wiederholungen zwischen den Texten tilgen. Länge ungefähr halten, Stimme der Autoren erhalten. "
        . "Englische Felder (szene) und die Felder name, gebiet, ziel, herkunft unverändert lassen. Gib EXAKT dieselbe JSON-Struktur mit denselben Schlüsseln zurück.\n\nRecherche-Zettel:\n"
        . sw_z_fakten_json($zettel) . "\n\nTexte:\n" . sw_z_fakten_json($pruefen), 6000, 0.3);
}

// ======================================================================== 6. Ausführen: sofort oder als Batch
function sw_rd_sofort(array $bodies): array {
    if (!$bodies) return [];
    $res = sw_z_openrouter_viele($bodies, 300);
    return array_map(fn($r) => is_wp_error($r) ? $r : (array) $r, $res);
}

function sw_rd_batch_senden(array $bodies) {
    $key = sw_so_env('OPENROUTER_API_KEY');
    $requests = [];
    foreach ($bodies as $k => $b) { unset($b['model']); $requests[] = ['custom_id' => (string) $k, 'body' => $b]; }
    // Reihenfolge der Felder ist wichtig: requests zuletzt
    $payload = wp_json_encode(['endpoint' => '/v1/chat/completions', 'model' => sw_rd_modell(), 'completion_window' => '24h', 'requests' => $requests]);
    $r = wp_remote_post(sw_or_basis() . '/batches', ['timeout' => 60, 'body' => $payload,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Azeroth-Kurier']]);
    if (is_wp_error($r)) return $r;
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if ((int) wp_remote_retrieve_response_code($r) >= 300 || empty($j['id'])) return new WP_Error('sw_rd_batch', 'Batch: HTTP ' . wp_remote_retrieve_response_code($r) . ' ' . mb_substr(wp_remote_retrieve_body($r), 0, 300));
    return (string) $j['id'];
}

/** Stand eines Batches. ['status', 'fertig' => bool, 'ergebnisse' => key => array|WP_Error, 'kosten'] */
function sw_rd_batch_holen(string $id): array {
    $r = wp_remote_get(sw_or_basis() . '/batches/' . rawurlencode($id), ['timeout' => 60, 'headers' => ['Authorization' => 'Bearer ' . sw_so_env('OPENROUTER_API_KEY')]]);
    if (is_wp_error($r)) return ['status' => 'netz', 'fertig' => false, 'fehler' => $r->get_error_message()];
    $j = json_decode(wp_remote_retrieve_body($r), true);
    $status = (string) ($j['status'] ?? 'unbekannt');
    $out = ['status' => $status, 'fertig' => in_array($status, ['completed', 'failed', 'expired', 'cancelled'], true), 'ergebnisse' => [], 'kosten' => (float) ($j['usage']['cost'] ?? 0)];
    foreach ((array) ($j['results'] ?? []) as $e) {
        $k = (string) ($e['custom_id'] ?? '');
        $out['ergebnisse'][$k] = !empty($e['response']['body']) ? sw_z_json($e['response']['body']) : new WP_Error('sw_rd_batch', wp_json_encode($e['error'] ?? 'leer'));
    }
    return $out;
}

/** Texte zusammenführen: Rohtexte, darüber das Lektorat (nur gültige Felder). */
function sw_rd_zusammenfuehren(array $roh, $lektorat): array {
    $t = $roh;
    if (is_array($lektorat)) foreach ($lektorat as $k => $v) if (isset($t[$k]) && is_array($v) && $v) $t[$k] = array_replace_recursive((array) $t[$k], $v);
    return $t;
}

/** Ergebnis ins Format, das sw_so_satz erwartet (titel mit artikel/wort, sport, …). */
function sw_rd_fuer_satz(array $t, array $sel): array {
    $titel = (array) ($t['titel'] ?? []);
    $titel['artikel'] = array_values(array_filter([(array) ($t['aufmacher'] ?? []), (array) ($t['zweite'] ?? [])], fn($a) => !empty($a['text'])));
    $titel['wort_zur_woche'] = (string) ($t['wort']['text'] ?? '');
    $out = ['titel' => $titel, 'krieg' => (array) ($t['krieg'] ?? []), 'karikatur' => (array) ($t['karikatur'] ?? []), 'jagd' => (array) ($t['jagd'] ?? []),
        'rohstoff' => (array) ($t['rohstoff'] ?? []), 'briefe' => (array) ($t['briefe'] ?? []), 'sport' => (array) ($t['sport'] ?? []),
        'boerse' => (array) ($t['boerse'] ?? []), 'taverne' => (array) ($t['taverne'] ?? []), '_fehler' => [], '_auswahl' => $sel];
    return $out;
}

// ======================================================================== 7. Nachtschicht
add_filter('cron_schedules', fn($s) => $s + ['sw_rd_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten (Redaktion)']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_rd_nacht')) {
        $t = new DateTime('today 01:00', wp_timezone());
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sw_rd_nacht');
    }
    if (!wp_next_scheduled('sw_rd_takt')) wp_schedule_event(time() + 300, 'sw_rd_5min', 'sw_rd_takt');
});
add_action('sw_rd_nacht', function () {
    if (wp_date('N') !== '7' || get_option('sw_so_aus')) return;
    try { sw_rd_nacht_start(); } catch (Throwable $e) { error_log('[sw-redaktion] Nacht: ' . $e->getMessage()); }
});
add_action('sw_rd_takt', function () {
    try { sw_rd_nacht_takt(); } catch (Throwable $e) { error_log('[sw-redaktion] Takt: ' . $e->getMessage()); }
});

/** Redaktionsschluss: Woche abschließen, Zettel bauen, alle Artikel als Batch schicken. */
function sw_rd_nacht_start(): array {
    $to = time();
    $s = sw_so_schnappschuss($to);
    $w = sw_so_woche($to);
    if (!$w['tage']) return ['ok' => false, 'text' => 'Keine Tagesdaten.'];
    $a = sw_rd_sonntag_anfragen($w);
    $id = sw_rd_batch_senden($a['bodies']);
    $lauf = ['datum' => wp_date('Y-m-d'), 'to' => $to, 'w' => $w, 'auswahl' => $a['auswahl'], 'zettel' => $a['zettel'], 'ivf' => $a['ivf'], 'motiv' => $a['motiv'],
        'bodies' => $a['bodies'], 'phase' => is_wp_error($id) ? 'fehler' : 'texte', 'batch' => is_wp_error($id) ? '' : $id, 'fehler' => is_wp_error($id) ? $id->get_error_message() : '',
        'roh' => [], 'lektorat' => null, 'kosten' => 0.0, 'seit' => time()];
    update_option(SW_RD_LAUF, $lauf, false);
    return ['ok' => !is_wp_error($id), 'text' => is_wp_error($id) ? $id->get_error_message() : 'Batch ' . $id . ' mit ' . count($a['bodies']) . ' Artikeln gesendet. ' . $s['text']];
}

/** Alle 5 Minuten: Batch abholen, Lektorat schicken, fertig melden. */
function sw_rd_nacht_takt(): string {
    $lauf = get_option(SW_RD_LAUF);
    if (!is_array($lauf) || !in_array($lauf['phase'] ?? '', ['texte', 'lektorat'], true) || empty($lauf['batch'])) return 'nichts zu tun';
    $st = sw_rd_batch_holen($lauf['batch']);
    if (!$st['fertig']) return 'Batch ' . $lauf['batch'] . ': ' . $st['status'];
    $lauf['kosten'] += $st['kosten'];
    if ($st['kosten'] > 0) { $GLOBALS['sw_so_lauf'] = true; sw_so_kosten_buchen($st['kosten']); $GLOBALS['sw_so_lauf'] = false; }
    if ($lauf['phase'] === 'texte') {
        foreach ($st['ergebnisse'] as $k => $r) if (!is_wp_error($r)) $lauf['roh'][$k] = $r;
        $fehlt = array_diff(array_keys($lauf['bodies']), array_keys($lauf['roh']));
        if ($fehlt) {   // fehlende Artikel sofort nachrechnen
            foreach (sw_rd_sofort(array_intersect_key($lauf['bodies'], array_flip($fehlt))) as $k => $r) if (!is_wp_error($r)) $lauf['roh'][$k] = $r;
        }
        $id = sw_rd_batch_senden(['lektorat' => sw_rd_lektorat_anfrage($lauf['w'], $lauf['roh'], $lauf['zettel'])]);
        if (is_wp_error($id)) { $lauf['phase'] = 'fertig'; $lauf['fehler'] = 'Lektorat: ' . $id->get_error_message(); }
        else { $lauf['phase'] = 'lektorat'; $lauf['batch'] = $id; }
    } else {
        $r = $st['ergebnisse']['lektorat'] ?? null;
        $lauf['lektorat'] = is_array($r) ? $r : null;
        $lauf['phase'] = 'fertig';
        if (!is_array($r)) $lauf['fehler'] = 'Lektorat fehlgeschlagen, Rohtexte werden gedruckt.';
    }
    update_option(SW_RD_LAUF, $lauf, false);
    return 'Phase jetzt: ' . $lauf['phase'];
}

/**
 * Für die Sonntagsausgabe: fertige Nachtschicht-Texte (heute) oder alles sofort rechnen.
 * Ergebnis: ['w' => Woche, 't' => Texte im Satzformat, 'iv' => Interview-Daten|null, 'quelle' => 'nacht'|'sofort', 'kosten_nacht']
 */
function sw_rd_sonntag_texte(int $to, array $o = []): array {
    $lauf = get_option(SW_RD_LAUF);
    $heute = is_array($lauf) && ($lauf['datum'] ?? '') === wp_date('Y-m-d', $to) && !empty($lauf['roh']['titel']['schlagzeile']);   // Nachtschicht ohne Titelseite: neu rechnen, sonst scheitert jeder Nachversuch gleich
    if ($heute) {
        if (($lauf['phase'] ?? '') === 'lektorat') sw_rd_nacht_takt();   // vielleicht ist es gerade fertig
        $lauf = get_option(SW_RD_LAUF);
        $w = $lauf['w']; $roh = $lauf['roh']; $lekt = $lauf['lektorat'];
        if ($lekt === null && empty($o['ohne_lektorat'])) {   // Lektorat nicht rechtzeitig: jetzt sofort
            $r = sw_rd_sofort(['lektorat' => sw_rd_lektorat_anfrage($w, $roh, $lauf['zettel'])]);
            $lekt = is_wp_error($r['lektorat'] ?? null) ? null : ($r['lektorat'] ?? null);
        }
        $quelle = 'nacht'; $a = $lauf;
    } else {
        sw_so_schnappschuss($to);
        $w = sw_so_woche($to);
        $a = sw_rd_sonntag_anfragen($w);
        $roh = [];
        foreach (sw_rd_sofort($a['bodies']) as $k => $r) if (!is_wp_error($r)) $roh[$k] = $r;
        $lekt = null;
        if (empty($o['ohne_lektorat'])) {
            $r = sw_rd_sofort(['lektorat' => sw_rd_lektorat_anfrage($w, $roh, $a['zettel'])]);
            $lekt = is_wp_error($r['lektorat'] ?? null) ? null : ($r['lektorat'] ?? null);
        }
        $quelle = 'sofort';
    }
    $t = sw_rd_zusammenfuehren($roh, $lekt);
    $sel = ['erste_key' => (string) ($a['auswahl']['erste']['key'] ?? ''), 'erste_ort' => (string) ($a['auswahl']['erste']['ort_'] ?? ''), 'krieg_tag' => (string) ($a['motiv']['tag'] ?? '')];
    $iv = (!empty($a['ivf']) && !empty($t['interview'])) ? sw_rd_interview_daten($a['ivf'], (array) $t['interview']) : null;
    // Aufmacher merken (Neuheit), Namen für Verlinkung sammeln
    if (!empty($a['auswahl']['erste']['key']) && !empty($t['titel']['schlagzeile']) && empty($o['entwurf'])) {   // ohne Titelseite erscheint nichts
        update_option('sw_rd_aufmacher_hist', array_slice(array_merge((array) get_option('sw_rd_aufmacher_hist', []), [$a['auswahl']['erste']['key']]), -12), false);
        // gemeinsame Themenhistorie (SW-117): der Montags-Build sieht den Sonntagsaufmacher als „gestern“
        if (function_exists('sw_build_themen_merken')) sw_build_themen_merken((array) $a['auswahl']['erste'], (array) ($a['auswahl']['zweite'] ?? []),
            (array) ($a['auswahl']['weitere'][0] ?? []), [], 'sonntag');
    }
    $tt = sw_rd_fuer_satz($t, $sel);
    $tt['_zettel'] = $a['zettel'];
    $tt['_wert'] = array_map(fn($g) => [$g['key'], $g['nachrichtenwert'], $g['_gruende']], array_slice((array) $a['auswahl']['alle'], 0, 8));
    $tt['_kracher'] = (bool) ($a['auswahl']['kracher'] ?? false);
    if ($quelle === 'nacht') update_option(SW_RD_LAUF, array_merge((array) get_option(SW_RD_LAUF), ['phase' => 'gedruckt']), false);
    return ['w' => $w, 't' => $tt, 'iv' => $iv, 'quelle' => $quelle, 'kosten_nacht' => (float) ($lauf['kosten'] ?? 0)];
}

// ======================================================================== 8. Charakternamen verlinken
/** Kandidaten (einzelne Wörter, die wie Charakternamen aussehen) aus Datenstrukturen sammeln und gegen die Charaktertabelle prüfen. */
function sw_rd_namen(array ...$quellen): array {
    $kand = [];
    $sammle = function ($v) use (&$sammle, &$kand) {
        if (is_array($v)) { foreach ($v as $x) $sammle($x); return; }
        if (is_string($v) && preg_match_all('/(?<![\p{L}\'])\p{Lu}\p{Ll}{2,11}(?![\p{L}\'])/u', $v, $m)) foreach ($m[0] as $x) $kand[$x] = true;
    };
    foreach ($quellen as $q) $sammle($q);
    if (!$kand) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $liste = implode(',', array_map(fn($x) => "'" . mysqli_real_escape_string($db, $x) . "'", array_slice(array_keys($kand), 0, 3000)));
    $namen = [];
    foreach (sw_lm_rows($db, "SELECT guid, name FROM {$n['char']}.characters WHERE name IN ($liste) AND deleteDate IS NULL AND guid NOT IN (2,3,4)") as $r) if (empty($aus[(int) $r['guid']])) $namen[] = (string) $r['name'];
    mysqli_close($db);
    return array_values(array_unique($namen));
}

/** Namen im fertigen HTML verlinken – nur im Fließtext (nicht in Überschriften, Links, Attributen). */
function sw_rd_verlinken(string $html, array $namen): string {
    if (!$namen) return $html;
    usort($namen, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $rx = '/(?<![\p{L}\p{N}\'])(' . implode('|', array_map(fn($x) => preg_quote($x, '/'), $namen)) . ')(?![\p{L}\p{N}\'])/u';
    $teile = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sperre = 0;   // innerhalb von <a>, <h1…h4>, <script>, <style>
    foreach ($teile as $i => $t) {
        if ($t === '') continue;
        if ($t[0] === '<') {
            if (preg_match('#^<(a|h[1-4]|script|style|svg|figcaption)\b#i', $t)) $sperre++;
            elseif (preg_match('#^</(a|h[1-4]|script|style|svg|figcaption)>#i', $t)) $sperre = max(0, $sperre - 1);
            continue;
        }
        if ($sperre) continue;
        $teile[$i] = preg_replace_callback($rx, fn($m) => '<a class="charname" href="' . esc_url(home_url('/charakter/' . rawurlencode($m[1]) . '/')) . '">' . $m[1] . '</a>', $t);
    }
    return implode('', $teile);
}

// ======================================================================== WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-redaktion', new class {
        /** Nachrichtenwert der Geschichten dieser Woche (ohne KI). */
        public function bewertung() {
            $w = sw_so_woche(time());
            $a = sw_rd_auswahl($w, 'sw_rd_test_hist', 2, false);
            WP_CLI::log('Kracher: ' . ($a['kracher'] ? 'ja' : 'nein') . ' · Median ' . $a['median']);
            foreach (array_slice($a['alle'], 0, 12) as $g) WP_CLI::log(sprintf('%5.1f  %-32s %-28s %s', $g['nachrichtenwert'], mb_strimwidth($g['art'], 0, 32), mb_strimwidth((string) $g['key'], 0, 28), implode('; ', $g['_gruende'])));
            WP_CLI::log("\nZettel Aufmacher:\n" . wp_json_encode(sw_rd_zettel($a['erste']), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        /**
         * Nachtschicht von Hand starten (Batch) oder den Stand zeigen.
         * [--jetzt]  Redaktionsschluss jetzt
         */
        public function nacht($args, $assoc) {
            if (!empty($assoc['jetzt'])) { $r = sw_rd_nacht_start(); $r['ok'] ? WP_CLI::success($r['text']) : WP_CLI::error($r['text']); return; }
            WP_CLI::log(sw_rd_nacht_takt());
        }
        /** Stand der Nachtschicht. */
        public function status() {
            $l = get_option(SW_RD_LAUF);
            if (!is_array($l)) { WP_CLI::log('Kein Lauf.'); return; }
            WP_CLI::log(sprintf('Datum %s · Phase %s · Batch %s · fertig: %s · Kosten %.4f $ · %s', $l['datum'], $l['phase'], $l['batch'], implode(',', array_keys((array) $l['roh'])), $l['kosten'], $l['fehler'] ?? ''));
        }
    });
}
