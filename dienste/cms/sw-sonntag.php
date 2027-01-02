<?php
/*
 * Plugin Name: Silberwacht – Azeroth-Kurier am Sonntag
 * Description: Wochenzeitung (3 Seiten) jeden Sonntag um CMS_NEWS_HOUR (6 Uhr) – Wochenrückblick, Kriegsbericht, Interview mit Bildnis,
 *              Karikatur, Ratgeber mit Kupferstich-Karten, Horoskop, Leserbriefe, Anzeigen aus dem Auktionshaus.
 *
 * Woher die Woche kommt: Der Ereignis-Feed hält nur 24 Stunden. Darum legt sw_so_schnappschuss() jeden Morgen (05:30) die vollen
 * Tagesfakten (sw_zeitung_fakten) plus Schlachtfeld-Kämpfe je Zone in der Option sw_so_tage ab (28 Einträge). Ältere Tage holt
 * sw_so_nachtragen() aus den gespeicherten Fakten der Tagesausgaben (Post-Meta sw_zeitung_fakten). Belagerungen kommen aus der
 * dauerhaften sw_livemap_siege_history, Ehrenhafte Siege aus characters.totalKills (Differenz zur Basis vom letzten Sonntag).
 *
 * Ablauf (sw_so_erstellen): Schnappschuss → Woche zusammenzählen → Entwurf anlegen → sechs Redakteure gleichzeitig (Titelseite,
 * Kriegsbericht, Karikatur, Jagdtipp, Rohstoff, Leserbriefe) + Interview/Horoskop (features/interview.php, horoskop.php) →
 * Kupferstiche (Titel, Bildnis, Krieg, Karikatur; gpt-5.4-image, gleichzeitig) + Kupferstich-Karten je Gebiet (einmal, dann gespeichert)
 * → Anzeigen aus dem Auktionshaus → Satz (3 Seiten, Stil theme/zeitung/kurier.css, eingegrenzt auf .sw-xb) → veröffentlichen.
 * Budgetwächter: Bildkosten je Monat in Option sw_so_kosten, Grenze CMS_NEWS_BUDGET (Dollar, Standard 3) → teure Bilder entfallen.
 *
 * WP-CLI: wp sw-sonntag schnappschuss | nachtragen | woche | erstellen [--entwurf] [--ohne-bilder] | neu_setzen <id>
 */
defined('ABSPATH') || exit;

/** Basis der OpenAI-kompatiblen KI-Schnittstelle (wie sw-zeitung.php): OpenRouter, in Staging lokales Ollama. */
if (!function_exists('sw_or_basis')) {
    function sw_or_basis(): string { $v = getenv('SW_OPENROUTER_BASE'); return rtrim(($v !== false && $v !== '') ? $v : 'https://openrouter.ai/api/v1', '/'); }
}

const SW_SO_TAGE = 'sw_so_tage';
const SW_SO_ASSETS = 'zeitung/sonntag/';
const SW_SO_CSS = 'kurier.css';
const SW_SO_SCHLACHTFELDER = [3358 => 'Arathibecken', 3277 => 'Kriegshymnenschlucht', 2597 => 'Alteractal'];
const SW_SO_MEDAILLON = ['menschen' => 'm-mensch', 'zwerge' => 'm-zwerg', 'nachtelfen' => 'm-nachtelf', 'gnome' => 'm-gnom', 'draenei' => 'm-draenei',
    'orcs' => 'm-orc', 'untote' => 'm-untot', 'tauren' => 'm-tauren', 'trolle' => 'm-troll', 'blutelfen' => 'm-blutelf'];
// Warengruppe → Vignette (theme/zeitung/sonntag/)
const SW_SO_VIGNETTE = ['erz' => 'vg-erz', 'kraut' => 'v-kraut', 'essenz' => 'v-kugel', 'ei' => 'vg-eier', 'fleisch' => 'vg-keule', 'munition' => 'vg-koecher',
    'schild' => 'v-schild', 'waffe' => 'v-stahl', 'technik' => 'vg-technik', 'ring' => 'v-ring', 'tasche' => 'vg-tasche'];
// Völker fürs Bildmodell beschreiben – „gnome“ allein malte es als Menschen (14. 11., Klemin)
const SW_SO_VOLK_EN = [1 => 'human', 2 => 'green-skinned orc with tusks', 3 => 'stout dwarf with a long braided beard', 4 => 'tall night elf with purple skin and very long ears',
    5 => 'Forsaken undead (rotting grey-green skin over the whole body, NOT a skeleton)', 6 => 'bull-headed tauren with horns and fur', 7 => 'tiny gnome, only half the height of a human, with an oversized head, big nose, large ears and spiky hair',
    8 => 'tall blue-skinned jungle troll with tusks, long ears and a hunched posture', 10 => 'slender blood elf with long ears and glowing green eyes', 11 => 'blue-skinned draenei with horns and a tail'];
const SW_SO_STICH = ' Technique: a genuine 19th-century copper engraving / wood engraving as printed in a German illustrated weekly (like Die Gartenlaube or Harper\'s Weekly). Built ONLY from black engraved lines: clean contour lines, parallel hatching, cross-hatching and stippling that follow the form; tones come purely from line density, the white paper shows through everywhere. No grey wash, no painted or airbrushed tones, no photographic realism, no digital painting. Also not cartoon or comic: natural proportions, restrained expressions, classical illustration. Calm, clear composition with generous white space, no fussy ornament noise. Subtle hand-coloured accents in thin transparent watercolour only where stated. Pure white background, no text, no letters, no frame.';

function sw_so_env(string $k, string $d = ''): string {
    return function_exists('sw_z_env') ? sw_z_env($k, $d) : ((string) getenv($k) ?: $d);
}

// ---------------------------------------------------------------- Zeitplan
add_action('init', function () {
    $tz = wp_timezone();
    if (!wp_next_scheduled('sw_so_schnappschuss')) {
        $t = new DateTime('today 05:30', $tz);
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sw_so_schnappschuss');
    }
    if (!wp_next_scheduled('sw_so_sonntag')) {
        $t = new DateTime('today ' . (int) sw_so_env('CMS_NEWS_HOUR', '6') . ':00', $tz);
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sw_so_sonntag');
    }
});
add_action('sw_so_schnappschuss', function () {
    try { sw_so_schnappschuss(); } catch (Throwable $e) { error_log('[sw-sonntag] Schnappschuss: ' . $e->getMessage()); }
});
// Nachversuche bei Ausfall, Sperre und Warnung: sw_z_lauf (sw-zeitung.php)
add_action('sw_so_sonntag', 'sw_so_lauf');
add_action('sw_so_nochmal', 'sw_so_lauf');
function sw_so_lauf() {
    sw_z_lauf('so', function () {
        sw_so_reste_loeschen();
        return sw_so_erstellen([]);
    });
}
/** Bricht ein Lauf mittendrin ab, bleibt sein leerer Entwurf liegen und könnte die spätere Ausgabe verdecken. Entwürfe mit Inhalt bleiben. */
function sw_so_reste_loeschen(): void {
    foreach (get_posts(['name' => 'azeroth-kurier-' . wp_date('Y-m-d'), 'post_status' => 'draft', 'numberposts' => -1]) as $p) {
        if (trim($p->post_content) === '' && $p->post_title === 'Azeroth-Kurier am Sonntag') wp_delete_post($p->ID, true);
    }
}

// ---------------------------------------------------------------- Tages-Schnappschüsse
function sw_so_tage(): array {
    $t = get_option(SW_SO_TAGE, []);
    return is_array($t) ? $t : [];
}

function sw_so_tage_speichern(array $t): void {
    uasort($t, fn($a, $b) => (int) $a['bis'] <=> (int) $b['bis']);
    update_option(SW_SO_TAGE, array_slice($t, -28, null, true), false);
}

/** Schlachtfeld-Kämpfe im Zeitraum: je Zone Siege je Fraktion, dazu die Kämpfer (Sieger) mit Anzahl. */
function sw_so_kriegszahlen($db, array $n, int $from, int $to): array {
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $rows = sw_lm_rows($db, "SELECT f.zone, f.guid, c.name, c.race, COUNT(*) AS n FROM {$n['char']}.sw_livemap_feed f
        JOIN {$n['char']}.characters c ON c.guid = f.guid
        WHERE f.type = 'pvp' AND f.ts BETWEEN $from AND $to AND f.target_guid <> f.guid GROUP BY f.zone, f.guid, c.name, c.race");
    $zonen = []; $kaempfer = [];
    foreach ($rows as $r) {
        $fr = sw_z_fraktion((int) $r['race']);
        $z = (int) $r['zone'];
        $zonen[$z][$fr] = ($zonen[$z][$fr] ?? 0) + (int) $r['n'];
        if (!empty($aus[(int) $r['guid']])) continue;
        $g = (int) $r['guid'];
        $kaempfer[$g] = ['name' => (string) $r['name'], 'race' => (int) $r['race'], 'n' => ($kaempfer[$g]['n'] ?? 0) + (int) $r['n']];
    }
    uasort($kaempfer, fn($a, $b) => $b['n'] <=> $a['n']);
    return ['zonen' => $zonen, 'kaempfer' => array_slice($kaempfer, 0, 40, true)];
}

// ---------------------------------------------------------------- Schlachtfelder und Arena (Battleground.StoreStatistics / log_arena_*, dauerhaft gespeichert)
const SW_SO_BG_TYP = [1 => 'Alteractal', 2 => 'Kriegshymnenschlucht', 3 => 'Arathibecken', 7 => 'Auge des Sturms'];
const SW_SO_PVP_TEAM = [0 => 'Horde', 1 => 'Allianz'];   // AzerothCore PvPTeamId: 0 = Horde, 1 = Allianz, 2 = unentschieden (geprüft an den Völkern der Sieger)
const SW_SO_ARENA = [2 => '2 gegen 2', 3 => '3 gegen 3', 5 => '5 gegen 5'];

function sw_so_klasse(int $c): string {
    return [1 => 'Krieger', 2 => 'Paladin', 3 => 'Jäger', 4 => 'Schurke', 5 => 'Priester', 6 => 'Todesritter', 7 => 'Schamane', 8 => 'Magier', 9 => 'Hexenmeister', 11 => 'Druide'][$c] ?? '';
}

/** Schlachtfelder im Zeitraum: Siege je Fraktion, beste Kämpfer (Todesstöße), bester Heiler. */
function sw_so_schlachten($db, array $n, int $from, int $to): array {
    $a = wp_date('Y-m-d H:i:s', $from); $b = wp_date('Y-m-d H:i:s', $to);
    $out = [];
    foreach (sw_lm_rows($db, "SELECT type, winner_faction, COUNT(*) AS n FROM {$n['char']}.pvpstats_battlegrounds WHERE date BETWEEN '$a' AND '$b' GROUP BY type, winner_faction") as $r) {
        $name = SW_SO_BG_TYP[(int) $r['type']] ?? '';
        if ($name === '') continue;
        $seite = SW_SO_PVP_TEAM[(int) $r['winner_faction']] ?? 'Unentschieden';
        $out[$name]['siege'][$seite] = ($out[$name]['siege'][$seite] ?? 0) + (int) $r['n'];
        $out[$name]['schlachten'] = ($out[$name]['schlachten'] ?? 0) + (int) $r['n'];
    }
    if (!$out) return [];
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $sp = [];
    foreach (sw_lm_rows($db, "SELECT b.type, p.character_guid AS guid, c.name, c.race, c.class, p.score_killing_blows AS kb, p.score_healing_done AS heil, p.winner + 0 AS sieg
        FROM {$n['char']}.pvpstats_players p JOIN {$n['char']}.pvpstats_battlegrounds b ON b.id = p.battleground_id
        JOIN {$n['char']}.characters c ON c.guid = p.character_guid WHERE b.date BETWEEN '$a' AND '$b'") as $r) {
        $name = SW_SO_BG_TYP[(int) $r['type']] ?? '';
        $g = (int) $r['guid'];
        if ($name === '' || !empty($aus[$g])) continue;
        $x = &$sp[$name][$g];
        $x = ['name' => (string) $r['name'], 'volk' => sw_so_volk((int) $r['race']), 'klasse' => sw_so_klasse((int) $r['class']), 'fraktion' => sw_z_fraktion((int) $r['race']),
            'todesstoesse' => ($x['todesstoesse'] ?? 0) + (int) $r['kb'], 'heilung' => ($x['heilung'] ?? 0) + (int) $r['heil'],
            'schlachten' => ($x['schlachten'] ?? 0) + 1, 'siege' => ($x['siege'] ?? 0) + ((int) $r['sieg'] ? 1 : 0)];
        unset($x);
    }
    foreach ($sp as $name => $liste) {
        $l = array_values($liste);
        usort($l, fn($p, $q) => $q['todesstoesse'] <=> $p['todesstoesse']);
        $out[$name]['beste_kaempfer'] = array_map(fn($k) => array_diff_key($k, ['heilung' => 1]), array_slice($l, 0, 3));
        usort($l, fn($p, $q) => $q['heilung'] <=> $p['heilung']);
        if (!empty($l[0]['heilung'])) $out[$name]['bester_heiler'] = ['name' => $l[0]['name'], 'volk' => $l[0]['volk'], 'klasse' => $l[0]['klasse'], 'heilung' => $l[0]['heilung']];
    }
    return $out;
}

/** Arena: Favoriten je Klasse (Wertung), Kämpfe im Zeitraum, Kampf der Woche (größte Überraschung, sonst der hochklassigste). */
function sw_so_arena($db, array $n, int $from, int $to): array {
    $teams = sw_lm_rows($db, "SELECT arenaTeamId AS id, name, type, rating, seasonGames, seasonWins FROM {$n['char']}.arena_team ORDER BY type, rating DESC");
    if (!$teams) return [];
    $byId = []; $fav = [];
    foreach ($teams as $t) {
        $byId[(int) $t['id']] = $t;
        $art = SW_SO_ARENA[(int) $t['type']] ?? '';
        if ($art !== '' && count($fav[$art] ?? []) < 3) $fav[$art][] = ['team' => (string) $t['name'], 'wertung' => (int) $t['rating'], 'spiele' => (int) $t['seasonGames'], 'siege' => (int) $t['seasonWins']];
    }
    $a = wp_date('Y-m-d H:i:s', $from); $b = wp_date('Y-m-d H:i:s', $to);
    $kaempfe = sw_lm_rows($db, "SELECT * FROM {$n['char']}.log_arena_fights WHERE time BETWEEN '$a' AND '$b'");
    $je = [];
    foreach ($kaempfe as $k) { $art = SW_SO_ARENA[(int) $k['type']] ?? ''; if ($art !== '') $je[$art] = ($je[$art] ?? 0) + 1; }
    $out = ['teams' => count($teams), 'favoriten' => $fav, 'kaempfe' => count($kaempfe), 'kaempfe_je_art' => $je];
    if ($kaempfe) {
        usort($kaempfe, function ($p, $q) {
            $up = fn($k) => (int) $k['loser_tr'] - (int) $k['winner_tr'];   // > 0: Außenseiter hat gewonnen
            return [$up($q) > 0, $up($q), (int) $q['winner_tr'] + (int) $q['loser_tr']] <=> [$up($p) > 0, $up($p), (int) $p['winner_tr'] + (int) $p['loser_tr']];
        });
        $k = $kaempfe[0];
        $spieler = array_map(fn($m) => ['name' => (string) $m['name'], 'volk' => sw_so_volk((int) $m['race']), 'klasse' => sw_so_klasse((int) $m['class']),
            'sieger' => (int) $m['team'] === (int) $k['winner'], 'schaden' => (int) $m['damage'], 'heilung' => (int) $m['heal'], 'todesstoesse' => (int) $m['kblows']],
            sw_lm_rows($db, "SELECT m.name, m.team, m.damage, m.heal, m.kblows, c.race, c.class FROM {$n['char']}.log_arena_memberstats m
                LEFT JOIN {$n['char']}.characters c ON c.guid = m.guid WHERE m.fight_id = " . (int) $k['fight_id']));
        $out['kampf'] = ['art' => SW_SO_ARENA[(int) $k['type']] ?? '', 'tag' => wp_date('l', strtotime((string) $k['time'])),
            'sieger' => (string) ($byId[(int) $k['winner']]['name'] ?? 'unbekannt'), 'verlierer' => (string) ($byId[(int) $k['loser']]['name'] ?? 'unbekannt'),
            'dauer_sekunden' => sw_arena_dauer($k['duration']), 'wertung_sieger' => (int) $k['winner_tr'], 'wertung_verlierer' => (int) $k['loser_tr'],
            'punkte_sieger' => (int) $k['winner_tr_change'], 'punkte_verlierer' => (int) $k['loser_tr_change'],
            'ueberraschung' => (int) $k['winner_tr'] < (int) $k['loser_tr'], 'spieler' => $spieler];
    }
    return $out;
}

/** Fakten seit dem letzten Schnappschuss (höchstens 24 h – so weit reicht der Feed) ablegen. */
function sw_so_schnappschuss(int $to = 0): array {
    $to = $to ?: time();
    $last = 0;
    foreach (sw_so_tage() as $t) $last = max($last, (int) $t['bis']);
    $from = max($last, $to - DAY_IN_SECONDS);
    if ($to - $from < 900) return ['ok' => true, 'text' => 'Letzter Schnappschuss ist jünger als 15 Minuten.'];
    if (!function_exists('sw_zeitung_fakten')) return ['ok' => false, 'text' => 'sw-zeitung.php fehlt.'];
    $f = sw_zeitung_fakten($from, $to);
    if (!$f) return ['ok' => false, 'text' => 'Spieldatenbank nicht erreichbar.'];
    unset($f['kleinanzeigen'], $f['auktionshaus'], $f['tagebuch']);
    $db = sw_lm_connect();
    $krieg = $db ? sw_so_kriegszahlen($db, sw_lm_db_names(), $from, $to) : null;
    if ($db) mysqli_close($db);
    $tage = sw_so_tage();
    $tage[wp_date('Y-m-d H:i', $to)] = ['von' => $from, 'bis' => $to, 'f' => $f, 'krieg' => $krieg, 'quelle' => 'schnappschuss'];
    sw_so_tage_speichern($tage);
    return ['ok' => true, 'text' => sprintf('Schnappschuss %s – %s: %d Ereignisarten, %d Geschichten.', wp_date('j.n. H:i', $from), wp_date('j.n. H:i', $to),
        count((array) ($f['zahlen'] ?? [])), count((array) ($f['geschichten'] ?? [])))];
}

/** Tage vor dem ersten Schnappschuss aus den gespeicherten Fakten der Tagesausgaben übernehmen. */
function sw_so_nachtragen(): array {
    $tage = sw_so_tage();
    $have = [];
    foreach ($tage as $t) $have[(int) ($t['post'] ?? 0)] = true;
    $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    $q = get_posts(['category_name' => SW_Z_CAT, 'numberposts' => 20, 'post_status' => 'publish', 'fields' => 'ids', 'date_query' => [['after' => '-21 days']]]);
    $neu = 0;
    foreach ($q as $id) {
        if (!empty($have[$id])) continue;
        $f = json_decode((string) get_post_meta($id, 'sw_zeitung_fakten', true), true);
        $s = json_decode((string) get_post_meta($id, 'sw_zeitung_satz', true), true);
        if (!is_array($f) || !$f) continue;
        $to = !empty($s['to']) ? (int) $s['to'] : (int) get_post_time('U', true, $id); // Ausgaben vor dem 14. 11. ohne Satzdaten
        unset($f['kleinanzeigen'], $f['auktionshaus'], $f['tagebuch']);
        $tage[wp_date('Y-m-d H:i', $to)] = ['von' => max($wb, $to - DAY_IN_SECONDS), 'bis' => $to, 'f' => $f, 'krieg' => null, 'quelle' => 'ausgabe', 'post' => $id];
        $neu++;
    }
    sw_so_tage_speichern($tage);
    return ['ok' => true, 'text' => $neu . ' Tagesausgaben übernommen, ' . count(sw_so_tage()) . ' Einträge gesamt.'];
}

// ---------------------------------------------------------------- Woche zusammenzählen
/** Lange Listen in Fakten kürzen (Opferlisten wiederholen sich), interne Schlüssel bleiben. */
function sw_so_kuerzen($v, int $max = 6) {
    if (!is_array($v)) return $v;
    $liste = array_keys($v) === range(0, count($v) - 1);
    if ($liste) $v = array_slice($v, 0, $max);
    foreach ($v as $k => $x) $v[$k] = sw_so_kuerzen($x, $max);
    return $v;
}

/** Kleinkram aus Fakten nehmen, bevor sie zur Redaktion gehen: Uhrzeiten raus, Opferlisten → Anzahl + ein Beispiel. */
function sw_so_bereinigen($v) {
    if (!is_array($v)) return is_string($v) ? sw_so_de($v) : $v;
    foreach (['zeit', 'beginn', 'ende', 'uhrzeit', 'zuletzt'] as $k) unset($v[$k]);
    if (isset($v['opfer']) && is_array($v['opfer'])) {
        $namen = array_values(array_unique(array_filter(array_map(fn($o) => is_array($o) ? ($o['name'] ?? '') : (string) $o, $v['opfer']))));
        $v['verschiedene_opfer'] = count($namen);
        $v['ein_opfer_als_beispiel'] = $namen[0] ?? '';
        unset($v['opfer']);
    }
    foreach ($v as $k => $x) $v[$k] = sw_so_bereinigen($x);
    return $v;
}

/** Gewicht einer Geschichtenart für den Wochenrückblick (Tageswertung + Bedeutung für die ganze Woche). */
function sw_so_wochengewicht(array $g): int {
    $art = (string) ($g['art'] ?? '');
    $plus = ['Belagerung' => 45, 'Kämpfe zwischen den Fraktionen' => 15, 'Große Aufgabe erfüllt' => 20, 'Nemesis' => 5, 'Pechsträhne' => -15, 'Unterwegs gesichtet' => -10][$art] ?? 0;
    if ($art === 'Belagerung' && preg_match('/siegten|fiel/u', (string) ($g['fakten']['ausgang'] ?? ''))) $plus += 10;
    return (int) ($g['score'] ?? 0) + $plus;
}

function sw_so_ort(array $g): string {
    $f = (array) ($g['fakten'] ?? []);
    return (string) ($f['ort'] ?? $f['stadt'] ?? ($f['opfer'][0]['ort'] ?? '') ?: ($g['held']['haelt_sich_gerade_auf_in'] ?? ''));
}

function sw_so_woche(int $to, int $dauer = 7 * DAY_IN_SECONDS): array {
    $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    $from = max($wb, $to - $dauer);
    $tage = array_filter(sw_so_tage(), fn($t) => (int) $t['bis'] > $from && (int) $t['bis'] <= $to + 120);
    $w = ['von' => $from, 'bis' => $to, 'zahlen' => [], 'geschichten' => [], 'zonen' => [], 'kaempfer' => [], 'krieg_seit' => 0, 'tage' => count($tage)];
    $letzte = null;
    foreach ($tage as $key => $t) {
        $f = (array) ($t['f'] ?? []);
        foreach ((array) ($f['zahlen'] ?? []) as $k => $v) $w['zahlen'][$k] = ($w['zahlen'][$k] ?? 0) + (int) $v;
        foreach ((array) ($f['geschichten'] ?? []) as $g) {
            if (!is_array($g) || empty($g['key'])) continue;
            $k = (string) $g['key'];
            $tag = wp_date('l, j. F', (int) $t['bis']);
            if (isset($w['geschichten'][$k])) {
                $alt = $w['geschichten'][$k];
                $g = (int) $g['score'] >= (int) $alt['score'] ? $g : $alt;
                $g['score'] = max((int) $alt['score'], (int) ($g['score'] ?? 0)) + 8; // über mehrere Tage = größere Geschichte
                $g['an_tagen'] = array_values(array_unique(array_merge($alt['an_tagen'], [$tag])));
            } else {
                $g['an_tagen'] = [$tag];
            }
            $w['geschichten'][$k] = $g;
        }
        if (is_array($t['krieg'] ?? null)) {
            $w['krieg_seit'] = $w['krieg_seit'] ?: (int) $t['von'];
            foreach ((array) $t['krieg']['zonen'] as $z => $fr) foreach ((array) $fr as $seite => $v) $w['zonen'][(int) $z][$seite] = ($w['zonen'][(int) $z][$seite] ?? 0) + (int) $v;
            foreach ((array) $t['krieg']['kaempfer'] as $g => $k) {
                $w['kaempfer'][$g] = ['name' => $k['name'], 'race' => (int) $k['race'], 'n' => ($w['kaempfer'][$g]['n'] ?? 0) + (int) $k['n']];
            }
        }
        if (!$letzte || (int) $t['bis'] - (int) $t['von'] >= 6 * HOUR_IN_SECONDS) $letzte = $f; // Mini-Schnappschuss (05:30–06:00) zählt nicht als „letzter Tag“
    }
    foreach ($w['geschichten'] as $k => $g) { $w['geschichten'][$k]['ort_'] = sw_so_ort($g); $w['geschichten'][$k]['score'] = sw_so_wochengewicht($g); }
    uasort($w['geschichten'], fn($a, $b) => (int) $b['score'] <=> (int) $a['score']);
    uasort($w['kaempfer'], fn($a, $b) => $b['n'] <=> $a['n']);
    $w['letzte'] = $letzte ?: [];

    $db = sw_lm_connect();
    if ($db) {
        $n = sw_lm_db_names();
        $w['belagerungen'] = array_map(fn($s) => ['stadt' => sw_so_de((string) $s['name']), 'gefallen' => $s['outcome'] === 'gefallen', 'tag' => wp_date('l', (int) $s['ended']),
            'angreifer' => sw_z_belagerung_zahlen($s)['angreifer'], 'verteidiger' => sw_z_belagerung_zahlen($s)['verteidiger'], 'zaehlweise' => SW_Z_BELAGERUNG_ZAEHLWEISE]
            + (function_exists('sw_z_eroberungen_vorher') ? sw_z_eroberungen_vorher($db, $n, $s) : [])
            + (function_exists('sw_z_belagerung_details') ? sw_z_belagerung_details($db, $n, $s) : []),
            sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_livemap_siege_history WHERE ended BETWEEN $from AND $to ORDER BY ended"));
        // Ehrenhafte Siege: Zähler je Charakter, Differenz zur Basis vom letzten Sonntag (ohne Basis: seit Weltbeginn)
        $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
        $basis = (array) get_option('sw_so_ehre_basis', []);
        $alt = (array) ($basis['kills'] ?? []);
        $ehre = ['Allianz' => 0, 'Horde' => 0]; $top = []; $jetzt = [];
        foreach (sw_lm_rows($db, "SELECT guid, name, race, totalKills FROM {$n['char']}.characters WHERE totalKills > 0 AND guid NOT IN (2,3,4)") as $r) {
            $g = (int) $r['guid'];
            $jetzt[$g] = (int) $r['totalKills'];
            $d = max(0, (int) $r['totalKills'] - (int) ($alt[$g] ?? 0));
            if (!$d) continue;
            $ehre[sw_z_fraktion((int) $r['race'])] += $d;
            if (empty($aus[$g])) $top[] = ['name' => (string) $r['name'], 'race' => (int) $r['race'], 'n' => $d];
        }
        usort($top, fn($a, $b) => $b['n'] <=> $a['n']);
        $w['ehre'] = ['fraktionen' => $ehre, 'tafel' => array_slice($top, 0, 5), 'seit' => (int) ($basis['zeit'] ?? $wb), '_jetzt' => $jetzt];
        $w['schlachten'] = sw_so_schlachten($db, $n, $from, $to);
        $w['arena'] = sw_so_arena($db, $n, $from, $to);
        if (function_exists('sw_rd_sport')) $w['sport'] = sw_rd_sport($db, $n, $from, $to);   // Höhepunkte für den Sportmoderator (sw-redaktion.php)
        // SW-118: Nur die Wochenzeitung (nicht der Build mit 24 h) – das Bunte des Build über die ganze Woche und das Wochenmagazin
        if ($dauer >= 6 * DAY_IN_SECONDS) {
            if (function_exists('sw_build_buntes')) {
                try { foreach (sw_build_buntes($db, $n, $from, $to, true) as $g) $w['geschichten'][$g['key']] = $g + ['ort_' => (string) ($g['ort_'] ?? '')]; }
                catch (Throwable $e) { error_log('[sw-sonntag] Buntes der Woche: ' . $e->getMessage()); }
            }
            $w['magazin'] = sw_so_magazin($db, $n, $from, $to);
        }
        mysqli_close($db);
    }
    // Schlagzeilen der Woche (Tagesausgaben)
    $w['schlagzeilen'] = array_map(fn($id) => wp_date('l', get_post_time('U', true, $id)) . ': ' . preg_replace('/^Azeroth-Kurier(?: am Sonntag)?: /', '', get_the_title($id)),
        get_posts(['category_name' => SW_Z_CAT, 'numberposts' => 10, 'post_status' => 'publish', 'fields' => 'ids', 'date_query' => [['after' => wp_date('Y-m-d H:i:s', $from), 'inclusive' => true]], 'order' => 'ASC',
            'meta_query' => [['key' => 'sw_zeitung_fakten', 'compare' => 'EXISTS']]]));
    return $w;
}

// ---------------------------------------------------------------- Wochenmagazin (SW-118): Ranglisten, Börse, Taverne, Vorschau – ohne KI
/**
 * Was die Sonntagszeitung zusätzlich zur Wochengeschichte zeigt. Alles aus der Datenbank, die KI schreibt nur die Börsen- und
 * die Stammtisch-Spalte dazu. Geld ist Privatsache: Vermögen nur mit Namen von Bewohnern, echte Abenteurer bleiben „ein Abenteurer“.
 * Das Stufenrennen zählt gegen die Stufen vom letzten Sonntag (Option sw_so_stufen_basis, gesetzt beim Erscheinen) – ohne Basis nur die Spitze.
 */
function sw_so_magazin($db, array $n, int $from, int $to): array {
    $c = $n['char'];
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $bot = "UPPER(a.username) LIKE 'RNDBOT%'";
    $m = [];
    // Die Reichsten
    $m['reichste'] = array_slice(array_values(array_map(fn($r) => ['name' => (int) $r['bot'] === 1 ? (string) $r['name'] : 'ein Abenteurer', 'volk' => sw_so_volk((int) $r['race']),
        'vermoegen' => sw_so_geld((int) $r['money'])],
        array_filter(sw_lm_rows($db, "SELECT ch.guid, ch.name, ch.race, ch.money, $bot AS bot FROM $c.characters ch JOIN {$n['auth']}.account a ON a.id = ch.account
            WHERE ch.deleteDate IS NULL AND ch.money > 0 ORDER BY ch.money DESC LIMIT 25"), fn($r) => empty($aus[(int) $r['guid']])))), 0, 5);
    // Stufenrennen: Aufsteiger der Woche (gegen die Basis) und die Spitze
    $alle = array_filter(sw_lm_rows($db, "SELECT ch.guid, ch.name, ch.race, ch.class, ch.level, ch.xp, $bot AS is_bot FROM $c.characters ch JOIN {$n['auth']}.account a ON a.id = ch.account
        WHERE ch.deleteDate IS NULL AND ch.guid NOT IN (2,3,4)"), fn($r) => empty($aus[(int) $r['guid']]));
    $basis = (array) (get_option('sw_so_stufen_basis', [])['stufen'] ?? []);
    $jetzt = []; $plus = [];
    foreach ($alle as $r) {
        $g = (int) $r['guid'];
        $jetzt[$g] = (int) $r['level'];
        if (isset($basis[$g]) && (int) $r['level'] > (int) $basis[$g]) $plus[] = $r + ['von' => (int) $basis[$g]];
    }
    usort($plus, fn($x, $y) => [(int) $y['level'] - $y['von'], (int) $y['level']] <=> [(int) $x['level'] - $x['von'], (int) $x['level']]);
    $person = fn(array $r) => ['name' => sw_z_name($r), 'volk' => sw_so_volk((int) $r['race']), 'klasse' => sw_so_klasse((int) $r['class'])];
    $m['aufsteiger'] = array_map(fn($r) => $person($r) + ['von' => $r['von'], 'auf' => (int) $r['level']], array_slice($plus, 0, 5));
    usort($alle, fn($x, $y) => [(int) $y['level'], (int) $y['xp']] <=> [(int) $x['level'], (int) $x['xp']]);
    $m['spitze'] = array_map(fn($r) => $person($r) + ['stufe' => (int) $r['level']], array_slice(array_values($alle), 0, 5));
    $m['_stufen_jetzt'] = $jetzt;
    // Gilden der Woche (guild_eventlog: 2 = Beitritt, 5 = Rauswurf, 6 = Austritt)
    $gilden = sw_lm_rows($db, "SELECT g.guildid, g.name, g.createdate,
            (SELECT COUNT(*) FROM $c.guild_member gm WHERE gm.guildid = g.guildid) AS mitglieder,
            (SELECT COUNT(*) FROM $c.guild_eventlog x WHERE x.guildid = g.guildid AND x.EventType = 2 AND x.TimeStamp BETWEEN $from AND $to) AS neu,
            (SELECT COUNT(*) FROM $c.guild_eventlog x WHERE x.guildid = g.guildid AND x.EventType IN (5, 6) AND x.TimeStamp BETWEEN $from AND $to) AS weg
        FROM $c.guild g");
    usort($gilden, fn($x, $y) => [(int) $y['neu'] - (int) $y['weg'], (int) $y['mitglieder']] <=> [(int) $x['neu'] - (int) $x['weg'], (int) $x['mitglieder']]);
    $m['gilden'] = array_map(fn($g) => ['gilde' => sw_so_de((string) $g['name']), 'mitglieder' => (int) $g['mitglieder'], 'neu' => (int) $g['neu'], 'weg' => (int) $g['weg'],
        'neu_gegruendet' => (int) $g['createdate'] >= $from], array_slice(array_values(array_filter($gilden, fn($g) => (int) $g['neu'] > 0)), 0, 3));
    $m['gilden_gesamt'] = count($gilden);
    $m['gilden_neu'] = count(array_filter($gilden, fn($g) => (int) $g['createdate'] >= $from && (int) $g['createdate'] <= $to));
    // Börse, Taverne, Vorschau
    if (function_exists('sw_bo_wochenbilanz')) { try { $m['boerse'] = sw_bo_wochenbilanz(); } catch (Throwable $e) { error_log('[sw-sonntag] Börse: ' . $e->getMessage()); } }
    if (function_exists('sw_tav_web_woche') && function_exists('sw_sw_on') && sw_sw_on('taverne')) $m['taverne'] = sw_tav_web_woche($from, $to);
    $m['vorschau'] = sw_so_vorschau($to);
    if (function_exists('sw_zg_rubriken')) { $zg = sw_zg_rubriken($to, 7); $m['polizei'] = $zg['polizei'] ?? null; $m['festbericht'] = $zg['feste']['bericht'] ?? null; }   // SW-632: Polizeibericht der Woche (Schalter zeitung-gassen)
    return array_filter($m, fn($v) => $v !== [] && $v !== null);
}

/** Die neue Woche: Feste und Turnier aus dem Kalender (nächste 8 Tage), Auflösung des Rätsels der Vorwoche, Tippspiel der Woche. */
function sw_so_vorschau(int $to): array {
    $v = [];
    if (function_exists('sw_wg_events')) {
        $e = sw_wg_events();
        $v['laeuft'] = array_map(fn($x) => ['name' => (string) $x['name'], 'bis' => wp_date('l, j. F', (int) $x['to'])], (array) ($e['running'] ?? []));
        $v['termine'] = array_values(array_map(fn($x) => ['name' => (string) $x['name'], 'ab' => wp_date('l, j. F, H:i', (int) $x['from'])],
            array_filter((array) ($e['next'] ?? []), fn($x) => (int) $x['from'] <= $to + 8 * DAY_IN_SECONDS)));
    }
    if (function_exists('sw_rt_week') && function_exists('sw_sw_state') && sw_sw_state('raetsel') === 'an') {
        $wk = sw_rt_week(-1);
        $st = function_exists('sw_rt_stats') ? sw_rt_stats($wk) : [];
        $v['raetsel'] = ['woche' => (int) $wk['kw'], 'teilnehmer' => (int) ($st['n'] ?? 0), 'schnitt_richtige' => round((float) ($st['schnitt'] ?? 0), 1),
            'loesungen' => array_map(fn($q) => ['frage' => (string) $q['q'], 'antwort' => (string) $q['a'][(int) $q['c']]], sw_rt_fragen($wk))];
    }
    if (function_exists('sw_tp_table')) {
        global $wpdb;
        $t = sw_tp_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
            $r = $wpdb->get_row($wpdb->prepare("SELECT SUM(status = 'gewonnen') g, SUM(status = 'verloren') v, COALESCE(SUM(gewinn), 0) ruhm FROM $t WHERE resolved BETWEEN %d AND %d",
                $to - 7 * DAY_IN_SECONDS, $to), ARRAY_A);
            $offen = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status = 'offen'");
            if ((int) ($r['g'] ?? 0) + (int) ($r['v'] ?? 0) + $offen > 0) $v['tippspiel'] = ['gewonnen' => (int) $r['g'], 'verloren' => (int) $r['v'], 'ausgezahlt_ruhm' => (int) $r['ruhm'], 'offen' => $offen];
        }
    }
    return array_filter($v, fn($x) => $x !== [] && $x !== null);
}

// ---------------------------------------------------------------- Kosten und Budget
function sw_so_kosten_buchen(float $usd): void {
    $k = (array) get_option('sw_so_kosten', []);
    $m = wp_date('Y-m');
    $k[$m] = round(($k[$m] ?? 0) + $usd, 4);
    update_option('sw_so_kosten', array_slice($k, -12, null, true), false);
}

// Alle OpenRouter-Kosten (sw-zeitung.php meldet sw_z_kosten): Gesamtbuch je Monat und Modell; ins Zeitungsbudget nur während eines Zeitungslaufs
add_action('sw_z_kosten', function ($usd, $modell = '') {
    $m = wp_date('Y-m');
    $alle = (array) get_option('sw_z_kosten_alle', []);
    $alle[$m][$modell ?: '?'] = round(($alle[$m][$modell ?: '?'] ?? 0) + (float) $usd, 4);
    update_option('sw_z_kosten_alle', array_slice($alle, -6, null, true), false);
    if (!empty($GLOBALS['sw_so_lauf'])) sw_so_kosten_buchen((float) $usd);
}, 10, 2);

function sw_so_budget_rest(): float {
    $k = (array) get_option('sw_so_kosten', []);
    $m = wp_date('Y-m');
    // Ausnahme für einzelne Monate (Option sw_so_budget_monat, z. B. ['2026-11' => 4] wegen der Testläufe), sonst CMS_NEWS_BUDGET
    $grenze = (float) (((array) get_option('sw_so_budget_monat', []))[$m] ?? sw_so_env('CMS_NEWS_BUDGET', '3'));
    return $grenze - (float) ($k[$m] ?? 0);
}

// ---------------------------------------------------------------- Bilder
/** Mehrere Bildaufträge gleichzeitig. $auftraege: key => [modell, seitenverhältnis, content(array|string)]. Ergebnis key => GD-Bild | WP_Error */
function sw_so_bilder(array $auftraege, int $timeout = 300): array {
    $key = sw_so_env('OPENROUTER_API_KEY');
    $out = [];
    if ($key === '' || !$auftraege) return array_map(fn() => new WP_Error('sw_so_key', 'OPENROUTER_API_KEY fehlt.'), $auftraege);
    $reqs = [];
    $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Azeroth-Kurier'];
    foreach ($auftraege as $k => [$model, $ar, $content]) {
        $reqs[$k] = ['url' => sw_or_basis() . '/chat/completions', 'type' => 'POST', 'headers' => $headers,
            'data' => wp_json_encode(['model' => $model, 'modalities' => ['image', 'text'], 'image_config' => ['aspect_ratio' => $ar],
                'messages' => [['role' => 'user', 'content' => $content]]])];
    }
    try {
        $res = \WpOrg\Requests\Requests::request_multiple($reqs, ['timeout' => $timeout, 'connect_timeout' => 20]);
    } catch (Throwable $e) {
        return array_map(fn() => new WP_Error('sw_so_bild', $e->getMessage()), $auftraege);
    }
    foreach ($auftraege as $k => $_) {
        $r = $res[$k] ?? null;
        if (!$r instanceof \WpOrg\Requests\Response || $r->status_code !== 200) {
            $out[$k] = new WP_Error('sw_so_bild', 'HTTP ' . ($r instanceof \WpOrg\Requests\Response ? $r->status_code . ' ' . mb_substr($r->body, 0, 200) : 'Fehler'));
            continue;
        }
        $j = json_decode($r->body, true);
        if (isset($j['usage']['cost'])) sw_so_kosten_buchen((float) $j['usage']['cost']);
        $url = $j['choices'][0]['message']['images'][0]['image_url']['url'] ?? '';
        $img = preg_match('#^data:image/\w+;base64,(.+)$#s', $url, $m) ? @imagecreatefromstring(base64_decode($m[1])) : false;
        $out[$k] = $img ?: new WP_Error('sw_so_bild', 'Kein Bild in der Antwort.');
    }
    return $out;
}

function sw_so_bild_speichern($img, string $titel, int $breite) {
    if (function_exists('sw_z_ohne_rand')) $img = sw_z_ohne_rand($img);
    if (imagesx($img) > $breite) {
        $neu = imagescale($img, $breite, (int) round(imagesy($img) * $breite / imagesx($img)), IMG_BICUBIC);
        if ($neu) { imagedestroy($img); $img = $neu; }
    }
    return sw_z_gd_to_media($img, $titel, 86);
}

// ---------------------------------------------------------------- Bildarchiv: wiederkehrende Themen bekommen ein vorhandenes Bild statt eines neuen
// Anhang-Meta: sw_bild_typ (titel|aufmacher|krieg|bildnis|karikatur), sw_bild_tag (mehrfach: story:<key>, ort:…, belagerung:<stadt>,
// schlachtfeld:<name>, bildnis:<guid>), sw_bild_text (Bildunterschrift), sw_bild_gedruckt (erstes Erscheinen), sw_bild_zuletzt (letzte Verwendung)
const SW_SO_ARCHIV_PAUSE = 2 * DAY_IN_SECONDS;   // dasselbe Bild frühestens nach zwei Tagen wieder

function sw_so_tag(string $s): string {
    return mb_strtolower(trim($s));
}

function sw_so_archiv_suchen(array $tags, array $typen): int {
    $tags = array_values(array_filter(array_map('sw_so_tag', $tags), fn($t) => $t !== '' && !str_ends_with($t, ':')));
    if (!$tags) return 0;
    $oder = ['relation' => 'OR'];
    foreach ($tags as $t) $oder[] = ['key' => 'sw_bild_tag', 'value' => $t];
    $ids = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 10, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC',
        'meta_query' => ['relation' => 'AND', ['key' => 'sw_bild_typ', 'value' => $typen, 'compare' => 'IN'], $oder]]);
    foreach ($ids as $id) {
        $f = get_attached_file($id);
        if ($f && is_file($f) && time() - (int) get_post_meta($id, 'sw_bild_zuletzt', true) >= SW_SO_ARCHIV_PAUSE) return (int) $id;
    }
    return 0;
}

function sw_so_archiv_ablegen(int $id, string $typ, array $tags, string $text = ''): void {
    if ($id <= 0) return;
    update_post_meta($id, 'sw_bild_typ', $typ);
    $alt = (array) get_post_meta($id, 'sw_bild_tag');
    foreach (array_unique(array_filter(array_map('sw_so_tag', $tags), fn($t) => $t !== '' && !str_ends_with($t, ':'))) as $t) if (!in_array($t, $alt, true)) add_post_meta($id, 'sw_bild_tag', $t);
    if ($text !== '') update_post_meta($id, 'sw_bild_text', $text);
}

/** Nach dem Veröffentlichen: Bilder als gedruckt/benutzt vermerken. */
function sw_so_archiv_benutzt(array $ids): void {
    foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
        update_post_meta($id, 'sw_bild_zuletzt', time());
        if (!get_post_meta($id, 'sw_bild_gedruckt', true)) update_post_meta($id, 'sw_bild_gedruckt', time());
    }
}

function sw_so_archiv_info(int $id): array {
    return ['seit' => (int) get_post_meta($id, 'sw_bild_gedruckt', true), 'text' => (string) get_post_meta($id, 'sw_bild_text', true)];
}

/**
 * Bildunterschrift: bei Archivbildern die heutige Unterschrift + Vermerk „Archivbild vom …“, sonst die neue.
 * SW-418: Vorher stand unter einem Archivbild dessen alte Unterschrift – am 5.12. nannte sie den Schuldner vom 2.12.
 * (Ynvunn) statt des heutigen (Orim). Die alte Unterschrift gilt nur noch, wenn keine neue da ist.
 */
function sw_so_bildtext(array $d, string $k, string $neu): string {
    if (!isset($d['archiv'][$k])) return $neu;
    $a = $d['archiv'][$k];
    if (!empty($a['symbol'])) return $neu . ' <i>Symbolbild aus dem Archiv.</i>';   // Bildvorrat (sw-bildarchiv.php)
    $t = trim($neu) !== '' ? trim($neu) : esc_html(trim((string) ($a['text'] ?? '')));
    return ($t !== '' ? $t . ' ' : '') . (!empty($a['seit']) ? '<i>Archivbild vom ' . esc_html(wp_date('j. F', (int) $a['seit'])) . '.</i>' : '');
}

function sw_so_datei_b64(string $file): string {
    $im = @imagecreatefromstring((string) @file_get_contents($file));
    if (!$im) return '';
    if (imagesx($im) > 1024) $im = imagescale($im, 1024, (int) round(imagesy($im) * 1024 / imagesx($im)));
    ob_start();
    imagejpeg($im, null, 88);
    return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
}

// ---------------------------------------------------------------- Kupferstich-Karten je Gebiet (einmal erzeugt, dann gespeichert)
function sw_so_zonenkarten(): array {
    static $z = null;
    if ($z !== null) return $z;
    $z = [];
    $j = json_decode((string) @file_get_contents(SW_Z_TILES . '/zonemaps.json'), true);
    foreach ((array) $j as $e) {
        if (empty($e['area']) || empty($e['bounds'])) continue;
        $name = function_exists('sw_p_area') ? sw_p_area((int) $e['area']) : '';
        $z[(int) $e['area']] = $e + ['name' => $name];
    }
    return $z;
}

function sw_so_gebiet_id(string $name): int {
    foreach (sw_so_zonenkarten() as $id => $e) if (mb_strtolower((string) $e['name']) === mb_strtolower(trim($name))) return $id;
    return 0;
}

/** Position (Prozent) eines Weltpunkts auf der Gebietskarte, oder null. bounds = [links, rechts, oben, unten] */
function sw_so_kartenpunkt(int $area, float $x, float $y): ?array {
    $e = sw_so_zonenkarten()[$area] ?? null;
    if (!$e) return null;
    [$l, $r, $o, $u] = array_map('floatval', $e['bounds']);
    if ($l == $r || $o == $u) return null;
    $px = ($l - $y) / ($l - $r) * 100;
    $py = ($o - $x) / ($o - $u) * 100;
    return ($px < 3 || $px > 97 || $py < 3 || $py > 97) ? null : [round($px, 1), round($py, 1)];
}

/** Anhang-ID der Kupferstich-Karte eines Gebiets (fehlt sie, wird sie in $auftraege angemeldet). */
function sw_so_karte_auftrag(int $area): ?array {
    $e = sw_so_zonenkarten()[$area] ?? null;
    if (!$e) return null;
    $b64 = sw_so_datei_b64(SW_Z_TILES . '/' . $e['file']);
    if ($b64 === '') return null;
    return [sw_so_env('CMS_NEWS_MAP_MODEL', 'google/gemini-3.1-flash-image'), '3:2', [
        ['type' => 'text', 'text' => 'Redraw this exact game zone map as an antique engraved map like in an 1870 newspaper: keep the coastline, rivers, lakes, mountains, forests, deserts, roads and every shape exactly where they are (do not move, add or remove land), render mountains as hatched peaks, forests as small engraved trees, deserts as stippled dunes, water with fine wavy lines, roads as dotted lines. Black ink on cream paper, monochrome, no color. Keep every existing place-name label exactly as written (same German spelling, same position), in a classic engraved serif lettering. No compass, no frame, no border.'],
        ['type' => 'image_url', 'image_url' => ['url' => $b64]]]];
}

function sw_so_karte_id(int $area): int {
    $k = (array) get_option('sw_so_karten', []);
    $id = (int) ($k[$area] ?? 0);
    return $id && get_post($id) ? $id : 0;
}

/** Spawn-Punkt einer Kreatur (deutscher Name) → [map, x, y] */
function sw_so_kreatur_ort($db, array $n, string $name): ?array {
    $s = mysqli_real_escape_string($db, $name);
    $r = sw_lm_rows($db, "SELECT c.map, c.position_x AS x, c.position_y AS y FROM {$n['world']}.creature c
        JOIN {$n['world']}.creature_template t ON t.entry = c.id
        LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE'
        WHERE l.Name = '$s' OR t.name = '$s' LIMIT 1");
    return $r ? [(int) $r[0]['map'], (float) $r[0]['x'], (float) $r[0]['y']] : null;
}

// ---------------------------------------------------------------- Anzeigen aus dem Auktionshaus
function sw_so_geld(int $kupfer): string {
    $g = intdiv($kupfer, 10000); $s = intdiv($kupfer % 10000, 100); $k = $kupfer % 100;
    $t = [];
    if ($g) $t[] = number_format_i18n($g) . ' Gold';
    if ($s) $t[] = $s . ' Silber';
    if (!$g && !$s) $t[] = max(1, $k) . ' Kupfer';
    return implode(' ', $t);
}

function sw_so_ah_waren($db, array $n, int $anzahl = 6): array {
    $rows = sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.class, t.subclass, t.InventoryType, COUNT(*) AS n,
            MIN(ah.buyoutprice / GREATEST(ii.count, 1)) AS minp
        FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE ah.buyoutprice > 0 AND t.ItemLevel <= 65 AND t.entry < 22000 GROUP BY t.entry, l.Name, t.name, t.class, t.subclass, t.InventoryType");
    $gruppe = function (array $r): string {
        $c = (int) $r['class']; $s = (int) $r['subclass'];
        if ($c === 7 && $s === 7) return 'erz';
        if ($c === 7 && $s === 9) return 'kraut';
        if ($c === 7 && in_array($s, [10, 12], true)) return 'essenz';
        if ($c === 7 && $s === 8) return preg_match('/ei$/iu', (string) $r['name']) ? 'ei' : 'fleisch';
        if ($c === 6) return 'munition';
        if ($c === 4 && $s === 6) return 'schild';
        if ($c === 2) return 'waffe';
        if ($c === 7 && in_array($s, [1, 2, 3], true)) return 'technik';
        if ($c === 4 && (int) $r['InventoryType'] === 11) return 'ring';
        if ($c === 1) return 'tasche';
        return '';
    };
    $hist = (array) get_option('sw_so_anz_hist', []);
    // Je Gruppe die meistangebotenen Waren; erst die beste jeder Gruppe, dann (für den Build mit mehr Anzeigen) die zweitbeste usw.
    $jeGruppe = [];
    foreach ($rows as $r) {
        $g = $gruppe($r);
        if ($g === '' || (int) $r['n'] < 3 || in_array($r['name'], $hist, true)) continue;
        $jeGruppe[$g][] = $r + ['gruppe' => $g];
    }
    $out = [];
    foreach ($jeGruppe as &$l) usort($l, fn($a, $b) => (int) $b['n'] <=> (int) $a['n']);
    unset($l);
    for ($runde = 0; count($out) < $anzahl; $runde++) {
        $diese = array_values(array_filter(array_map(fn($l) => $l[$runde] ?? null, $jeGruppe)));
        if (!$diese) break;
        usort($diese, fn($a, $b) => (int) $b['n'] <=> (int) $a['n']);
        $out = array_merge($out, array_slice($diese, 0, $anzahl - count($out)));
    }
    update_option('sw_so_anz_hist', array_slice(array_merge($hist, array_column($out, 'name')), -40), false);
    return array_map(fn($r) => ['name' => (string) $r['name'], 'gruppe' => $r['gruppe'], 'n' => (int) $r['n'], 'ab' => sw_so_geld((int) round((float) $r['minp']))], $out);
}

function sw_so_kopfgeld(): ?array {
    global $wpdb;
    if (!function_exists('sw_kg_bounty')) return null;
    $r = $wpdb->get_results("SELECT name, rang, affixe, stufe FROM {$wpdb->prefix}sw_kg_nemesis WHERE status = 'aktiv'", ARRAY_A);
    if (!$r) return null;
    foreach ($r as &$x) $x['ruhm'] = sw_kg_bounty((int) $x['rang'], (int) $x['affixe']);
    unset($x);
    usort($r, fn($a, $b) => [$b['ruhm'], $b['stufe']] <=> [$a['ruhm'], $a['stufe']]);
    return $r[0] + ['anzahl' => count($r)];
}

// ---------------------------------------------------------------- Redaktion
function sw_so_regeln(array $w): string {
    return sw_z_regeln() . ' Dies ist die SONNTAGSAUSGABE des Azeroth-Kuriers: der Rückblick auf die ganze Woche vom '
        . wp_date('j. F', $w['von']) . ' bis ' . wp_date('j. F', $w['bis']) . '. Ordne ein, verbinde die Ereignisse der Tage, statt sie aufzuzählen. '
        . 'Nimm nur auf, was wirklich erwähnenswert ist: große Ereignisse, Wendepunkte, Rekorde, Ausmaß und Folgen. Lass Kleinkram konsequent weg: '
        . 'keine Uhrzeiten oder Minutenangaben, keine Listen von Opfernamen (höchstens ein Name als Beispiel), keine Titel- oder Erfolgsnamen, '
        . 'keine Stufen- oder Zahlenangaben ohne Bedeutung, kein Füllsatz wie „Mehr gibt es dazu nicht zu sagen“.';
}

function sw_so_texte(array $w): array {
    $m = 'CMS_SUNDAY_TEXT_MODEL';
    $p = fn(string $r) => sw_so_regeln($w) . ' Du bist ' . SW_Z_REDAKTION[$r]['name'] . ', ' . SW_Z_REDAKTION[$r]['titel'] . ' des Azeroth-Kurier. Deine Stimme: ' . SW_Z_REDAKTION[$r]['stimme'] . '.';
    // Echte Spieler dürfen vorkommen, aber nicht ständig (User 14. 11.): höchstens EINE Spieler-Geschichte je Sonntagsausgabe,
    // und nicht derselbe Spieler wie in den letzten zwei Sonntagsausgaben. Aufmacher + zweite Geschichte möglichst verschiedene Fraktionen.
    $spielerHist = (array) get_option('sw_so_spieler_hist', []);
    $einSpieler = false;
    $alle = [];
    foreach ($w['geschichten'] as $g) {
        if (str_starts_with((string) $g['key'], 'spieler:')) {
            if ($einSpieler || in_array($g['key'], $spielerHist, true)) continue;
            $einSpieler = true;
            update_option('sw_so_spieler_hist', array_slice(array_merge($spielerHist, [$g['key']]), -2), false);
        }
        $alle[] = $g;
    }
    // höchstens zwei Geschichten derselben Art in der Auswahl
    $proArt = [];
    $alle = array_values(array_filter($alle, function ($g) use (&$proArt) { $a = (string) $g['art']; $proArt[$a] = ($proArt[$a] ?? 0) + 1; return $proArt[$a] <= 2; }));
    $geschichten = array_slice(array_map(fn($g) => sw_so_bereinigen(sw_so_kuerzen($g)), $alle), 0, 10);
    if (function_exists('sw_ba_geschichte_anreichern')) $geschichten = array_map('sw_ba_geschichte_anreichern', $geschichten);   // wer der Gegner ist
    $erste = $geschichten[0] ?? [];
    $zweite = null;
    foreach (array_slice($geschichten, 1) as $g) {   // andere Art, anderer Ort, wenn möglich andere Fraktion
        if ($g['art'] === ($erste['art'] ?? '') || ($g['ort_'] ?? '') === ($erste['ort_'] ?? '')) continue;
        if (!$zweite || (($g['fraktion'] ?? '') !== ($erste['fraktion'] ?? '') && ($zweite['fraktion'] ?? '') === ($erste['fraktion'] ?? ''))) $zweite = $zweite ?: $g;
        if ($zweite) break;
    }
    $zweite = $zweite ?: ($geschichten[1] ?? []);
    $weitere = array_values(array_filter($geschichten, fn($g) => $g['key'] !== ($erste['key'] ?? '') && $g['key'] !== ($zweite['key'] ?? '')));
    $woche = ['zeitraum' => wp_date('j. F', $w['von']) . ' bis ' . wp_date('j. F', $w['bis']), 'zahlen_der_woche' => $w['zahlen'],
        'schlagzeilen_der_tageszeitung' => $w['schlagzeilen'], 'aufmacher_geschichte' => $erste, 'zweite_geschichte' => $zweite,
        'weitere_geschichten_der_woche' => array_slice($weitere, 0, 6), 'belagerungen' => $w['belagerungen'] ?? []];
    // Motiv des Kriegsbildes steht vorher fest (damit das Bildarchiv es wiederfindet): gefallene Stadt > Belagerung > meistgespieltes Schlachtfeld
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
    $krieg = ['schlachtfelder' => [], 'belagerungen' => $w['belagerungen'] ?? [], 'ehrenhafte_siege_je_fraktion' => $w['ehre']['fraktionen'] ?? [],
        'beste_kaempfer' => array_map(fn($k) => ['name' => $k['name'], 'volk' => sw_so_volk($k['race']), 'siege' => $k['n']], array_slice(array_values($w['kaempfer']), 0, 5))];
    if (!empty($w['schlachten'])) $krieg['schlachtfelder'] = $w['schlachten'];   // echte Ergebnisse: Siege je Fraktion, beste Kämpfer
    else foreach ($w['zonen'] as $z => $fr) if (isset(SW_SO_SCHLACHTFELDER[$z])) $krieg['schlachtfelder'][SW_SO_SCHLACHTFELDER[$z]] = ['getoetete_gegner' => $fr, 'gezaehlt_seit' => wp_date('l', $w['krieg_seit'] ?: $w['von'])];
    $l = (array) $w['letzte'];
    $J = fn($v) => sw_z_fakten_json($v);
    $bodies = [
        'titel' => sw_z_anfrage($p('chef'), "Schreibe die Titelseite der Sonntagsausgabe. Fakten der Woche:\n" . $J($woche) . "\n\nAntworte mit JSON:\n"
            . '{"schlagzeile":"höchstens 5 Wörter, packend, ein Ausrufezeichen erlaubt","unterzeile":"eine Zeile mit 12–22 Wörtern, nennt die großen Themen der Woche",'
            . '"thema":"2–4 Wörter Hauptthema fürs Inhaltsverzeichnis",'
            . '"titelbild":{"szene":"auf ENGLISCH: konkrete Szene für einen Kupferstich zur aufmacher_geschichte – Ort (Landschaft, Stadt) und was geschieht. Zeichne eine Figur oder einen Gegner NUR, wenn Volk oder Kreaturart in den Fakten steht; sonst zeige Ort und Folgen ohne ihn (verlassene Ausrüstung, Flüchtende, Rauch). Fraktionsbanner nur bei Belagerung oder Schlachtfeld","unterschrift":"deutsche Bildunterschrift, 10–20 Wörter"},'
            . '"artikel":[{"ort":"das Gebiet, in dem die aufmacher_geschichte spielt (aus ihren Fakten)","text":"75–95 Wörter NUR über die aufmacher_geschichte: eine erzählte Szene mit Folgen, keine Aufzählung, höchstens zwei Zahlen, in deiner Stimme"},'
            . '{"ort":"das Gebiet der zweite_geschichte","text":"75–95 Wörter NUR über die zweite_geschichte, im knappen, trockenen Ton von Grimma Eisenfaust, Polizeireporterin; höchstens zwei Zahlen"}],'
            . '"wort_zur_woche":"Leitartikel, 75–95 Wörter: was die Woche bedeutet, mit Meinung und trockenem Humor"}', 0.8, 2600, $m),
        'krieg' => sw_z_anfrage($p('abenteuer'), "Schreibe den Kriegsbericht der Woche (Schlachtfelder" . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? " und Belagerungen" : "") . "). Die Zahlen druckt die Zeitung selbst groß daneben – nenne höchstens eine Zahl je Absatz. Fakten:\n" . $J($krieg)
            . "\n\nAntworte mit JSON:\n" . '{"schlachtfelder":[{"name":"exakter Name aus den Fakten","text":"35–55 Wörter: wie es lief, wer vorn lag, wer herausragte"}],'
            . '"belagerungen":"35–60 Wörter über die Belagerungen der Woche, oder leer wenn es keine gab",'
            . '"kriegsbild":{"szene":"auf ENGLISCH: Szene für einen breiten Kupferstich, das Motiv steht fest: ' . $motiv['en'] . ' – Allianz-Soldaten (Menschen, Zwerge, Nachtelfen) unter blauen Bannern mit goldenem Löwen gegen Horde-Krieger (Orcs, Tauren, Untote, Trolle) unter roten Bannern mit dem schwarzen Horde-Zeichen, konkrete Landschaft des Ortes","unterschrift":"deutsche Bildunterschrift, 12–22 Wörter"}}', 0.8, 1800, $m),
        'karikatur' => sw_z_anfrage($p('chef'), "Entwirf die Karikatur der Woche zu einer der Geschichten. Für die Karikatur ist eine erfundene, humorvolle Sprechzeile ausdrücklich erlaubt – gutmütiger Spott, nie verletzend, keine Seite bevorzugt. Fakten:\n"
            . $J(array_slice($geschichten, 0, 5)) . "\n\nAntworte mit JSON:\n"
            . '{"szene":"auf ENGLISCH: eine klare Karikatur-Szene mit zwei oder drei Figuren aus den Fakten (Volk/Kreatur), übertrieben, aber erkennbar, ein komischer Gegensatz","zitat":"die deutsche Sprechzeile einer Figur, höchstens 20 Wörter","erklaerung":"ein kurzer deutscher Satz, wer da zu wem spricht"}', 0.95, 900, $m),
        'jagd' => sw_z_anfrage($p('jagd'), "Schreibe den Jagdtipp der Woche. Keine Namen von Abenteurern. Fakten:\n" . $J($l['jagdtipp'] ?? []) . "\n\nAntworte mit JSON:\n"
            . '{"gebiet":"das empfohlene Gebiet (exakter Name aus den Fakten)","ziel":"der gefährlichste oder lohnendste Gegner dort (exakter Name aus den Fakten)","text":"55–75 Wörter"}', 0.8, 900, $m),
        'rohstoff' => sw_z_anfrage($p('rohstoff'), "Schreibe die Rubrik „Wo findet man …?“. Fakten:\n" . $J($l['rohstoff'] ?? []) . "\n\nAntworte mit JSON:\n" . '{"text":"45–65 Wörter"}', 0.8, 700, $m),
        'briefe' => sw_z_anfrage(sw_so_regeln($w) . ' Du schreibst als Leser des Azeroth-Kurier Leserbriefe in der Ich-Form, jeder Brief im Ton seines Wesens.',
            "Schreibe je einen kurzen Leserbrief für jede dieser Figuren: eine Meinung, Sorge oder ein Stolz über ihr bemerkenswertestes Erlebnis ODER über eines der großen Ereignisse der Woche – so, wie ein Leser seiner Zeitung schreibt. Fakten:\n"
            . $J(['briefschreiber' => array_slice((array) ($l['leserbrief_schreiber'] ?? []), 0, 3), 'grosse_ereignisse_der_woche' => array_merge($w['schlagzeilen'], array_map(fn($b) => $b['stadt'] . ($b['gefallen'] ? ' gefallen' : ' gehalten'), (array) ($w['belagerungen'] ?? [])))])
            . "\n\nAntworte mit JSON:\n" . '{"briefe":[{"name":"exakter Name","herkunft":"Herkunftszeile mit korrektem Artikel, z. B. „Aus Tirisfal“ oder „Aus dem Arathibecken“ – der Ort, an dem die Figur sich aufhält","text":"25–40 Wörter, ein Gedanke zu einem Erlebnis, keine Liste"}]}', 0.9, 900, $m),
    ];
    if (!empty($w['arena'])) {
        $bodies['sport'] = sw_z_anfrage(sw_so_regeln($w) . ' Du bist Torvald Schmetterhand, Sportreporter des Azeroth-Kurier: ein Zwerg aus Eisenschmiede, Arenakommentator mit Leib und Seele, '
            . 'fachkundig, mitreißend wie ein Ringrichter, aber fair zu beiden Fraktionen. Namen der Teams exakt übernehmen.',
            "Schreibe den Sportteil: die Arena der Woche. Fakten:\n" . $J($w['arena']) . "\n\nAntworte mit JSON:\n"
            . '{"titel":"Überschrift, 3–6 Wörter","text":"60–85 Wörter: Lage in der Arena – wer sind die Favoriten, wie viel wurde gekämpft, was ist neu",'
            . '"kampf":"35–55 Wörter über den Kampf der Woche (wenn es einen gab, sonst leer): wer gegen wen, wie schnell, wer stach heraus, war es eine Überraschung"}', 0.8, 900, $m);
    }
    $modell = sw_so_env('CMS_SUNDAY_TEXT_MODEL', 'anthropic/claude-sonnet-5.5');
    // Claude über OpenRouter: Denkmodus ist Pflicht (reasoning nicht abschaltbar), JSON-Modus gibt es dort nicht; Denken zählt zu max_tokens
    foreach ($bodies as $k => $b) { $bodies[$k]['model'] = $modell; unset($bodies[$k]['response_format'], $bodies[$k]['reasoning']); $bodies[$k]['max_tokens'] = (int) $b['max_tokens'] * 3; }
    $res = sw_z_openrouter_viele($bodies);
    $out = [];
    foreach ($res as $k => $r) $out[$k] = is_wp_error($r) ? [] : $r;
    $out['_fehler'] = array_keys(array_filter($res, 'is_wp_error'));
    $out['_auswahl'] = ['erste_key' => (string) ($erste['key'] ?? ''), 'erste_ort' => (string) ($erste['ort_'] ?? ''), 'krieg_tag' => $motiv['tag'],
        'erste_namen' => array_values(array_merge((array) ($erste['namen'] ?? []), (array) ($erste['fakten']['namen'] ?? [])))];   // SW-570: Figuren fürs Titelbild
    return $out;
}

const SW_SO_STAEDTE_EN = ['Stormwind City' => 'Sturmwind', 'Stormwind' => 'Sturmwind', 'Ironforge' => 'Eisenschmiede', 'The Exodar' => 'Die Exodar', 'Exodar' => 'Die Exodar',
    'Undercity' => 'Unterstadt', 'Thunder Bluff' => 'Donnerfels', 'Silvermoon City' => 'Silbermond', 'Silvermoon' => 'Silbermond'];

/** Englische Orts- und Städtenamen in Texten durch die deutschen ersetzen. */
function sw_so_de(string $s): string {
    $map = SW_SO_STAEDTE_EN + (defined('SW_Z_ORTE_EN') ? SW_Z_ORTE_EN : []);
    uksort($map, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    return strtr($s, $map);
}

function sw_so_volk(int $race): string {
    $v = [1 => 'Mensch', 2 => 'Orc', 3 => 'Zwerg', 4 => 'Nachtelf', 5 => 'Untoter', 6 => 'Taure', 7 => 'Gnom', 8 => 'Troll', 10 => 'Blutelf', 11 => 'Draenei'];
    return $v[$race] ?? '';
}

// ---------------------------------------------------------------- Ausgabe
function sw_so_log(array $o, string $m): void {
    if (!empty($o['log']) && defined('WP_CLI') && WP_CLI) WP_CLI::log($m);
}

function sw_so_erstellen(array $o = []) {
    if (!function_exists('sw_zeitung_fakten')) return new WP_Error('sw_so', 'sw-zeitung.php fehlt.');
    $GLOBALS['sw_so_lauf'] = true;
    $vorher = (float) (((array) get_option('sw_so_kosten', []))[wp_date('Y-m')] ?? 0);
    try {
        $r = sw_so_erstellen_innen($o);
    } finally {
        $GLOBALS['sw_so_lauf'] = false;
    }
    $kosten = round((float) (((array) get_option('sw_so_kosten', []))[wp_date('Y-m')] ?? 0) - $vorher, 4);
    if (!is_wp_error($r)) update_post_meta($r, 'sw_zeitung_kosten', $kosten);
    sw_so_log($o, 'Kosten dieser Ausgabe: ' . $kosten . ' $');
    return $r;
}

function sw_so_erstellen_innen(array $o) {
    $to = time();
    $GLOBALS['sw_zg_entwurf'] = !empty($o['entwurf']);   // SW-632: Schalter zeitung-gassen auf „beta“ wirkt nur in Entwürfen
    $rd = null;
    if (function_exists('sw_rd_sonntag_texte')) {   // neue Redaktion: Nachtschicht-Texte oder sofort (Zettel, Einzelartikel, Lektorat)
        sw_so_log($o, 'Redaktion (Nachrichtenwert, Recherche-Zettel, Einzelartikel, Lektorat) …');
        $rd = sw_rd_sonntag_texte($to, $o);
        $w = $rd['w'];
        sw_so_log($o, 'Texte aus: ' . $rd['quelle']);
    } else {
        sw_so_log($o, 'Schnappschuss …');
        $s = sw_so_schnappschuss($to);
        sw_so_log($o, $s['text']);
        $w = sw_so_woche($to);
    }
    if (!$w['tage']) return new WP_Error('sw_so_leer', 'Keine Tagesdaten für die Woche.');
    sw_so_log($o, sprintf('Woche: %d Tage, %d Geschichten, %d Belagerungen.', $w['tage'], count($w['geschichten']), count($w['belagerungen'] ?? [])));

    $cat = get_term_by('slug', SW_Z_CAT, 'category');
    $post = wp_insert_post(['post_title' => 'Azeroth-Kurier am Sonntag', 'post_name' => 'azeroth-kurier-' . wp_date('Y-m-d', $to), 'post_status' => 'draft',
        'post_date' => wp_date('Y-m-d H:i:s', $to), 'post_date_gmt' => gmdate('Y-m-d H:i:s', $to), // Entwürfe hätten sonst kein GMT-Datum (Interview sucht im Zeitraum davor)
        'post_content' => '', 'post_category' => [(int) ($cat->term_id ?? 0)]], true);
    if (is_wp_error($post)) return $post;

    if (!$rd) sw_so_log($o, 'Redaktion schreibt (6 gleichzeitig) …');
    $t = $rd ? $rd['t'] : sw_so_texte($w);
    if (empty($t['titel']['schlagzeile'])) { wp_delete_post($post, true); return new WP_Error('sw_so_text', 'Titelseite fehlgeschlagen.'); }
    if ($t['_fehler']) sw_so_log($o, 'Ohne: ' . implode(', ', $t['_fehler']));

    // Interview und Horoskop (eigene Funktionen; Ergebnis in den Sonntagssatz übernehmen)
    // Das Horoskop liest seine Anlässe aus sw_zeitung_fakten am Beitrag: letzte Tagesfakten + Belagerungen der ganzen Woche
    update_post_meta($post, 'sw_zeitung_fakten', wp_slash(wp_json_encode(array_merge((array) $w['letzte'], ['belagerungen' => array_map(fn($b) => ['stadt' => $b['stadt'],
        'ausgang' => $b['gefallen'] ? 'Die Angreifer siegten, der Stadtanführer fiel' : 'Die Stadt hielt stand'], (array) ($w['belagerungen'] ?? []))]), JSON_UNESCAPED_UNICODE)));
    $iv = $rd['iv'] ?? null; $hk = null;   // Wocheninterview der neuen Redaktion; sonst das alte Tagesinterview
    if (!$rd && function_exists('sw_iv_generate') && function_exists('sw_sw_on') && sw_sw_state('interview') !== 'aus') {
        sw_so_log($o, 'Interview …');
        $iv = sw_iv_generate((int) $post, true);
        if (is_wp_error($iv)) { sw_so_log($o, 'Interview: ' . $iv->get_error_message()); $iv = null; }
        delete_post_meta($post, 'sw_iv');
    }
    if (function_exists('sw_hk_generate') && function_exists('sw_sw_state') && sw_sw_state('horoskop') !== 'aus') {
        sw_so_log($o, 'Horoskop …');
        $hk = sw_hk_generate((int) $post, true);
        if (is_wp_error($hk)) { sw_so_log($o, 'Horoskop: ' . $hk->get_error_message()); $hk = null; }
        delete_post_meta($post, 'sw_hk');
    }

    // Karten-Ziele (Jagd, Rohstoff)
    $db = sw_lm_connect();
    $n = sw_lm_db_names();
    $karten = [];
    $jagdGebiet = (string) ($t['jagd']['gebiet'] ?? ($w['letzte']['jagdtipp']['gebiete'][0]['gebiet'] ?? ''));
    $jagdZiel = (string) ($t['jagd']['ziel'] ?? '');
    $area = sw_so_gebiet_id($jagdGebiet);
    if ($area && $db) {
        $ort = $jagdZiel !== '' ? sw_so_kreatur_ort($db, $n, $jagdZiel) : null;
        $karten['jagd'] = ['area' => $area, 'gebiet' => $jagdGebiet, 'ziel' => $jagdZiel, 'ort' => $ort, 'punkt' => $ort ? sw_so_kartenpunkt($area, $ort[1], $ort[2]) : null];
    }
    $rk = (array) ($w['letzte']['rohstoff']['_karte'] ?? []);
    if (!empty($rk['gebiet'])) {
        $area = sw_so_gebiet_id((string) $rk['gebiet']);
        if ($area) $karten['rohstoff'] = ['area' => $area, 'gebiet' => (string) $rk['gebiet'], 'ziel' => (string) ($w['letzte']['rohstoff']['rohstoff'] ?? ''),
            'ort' => [(int) $rk['map'], (float) $rk['x'], (float) $rk['y']], 'punkt' => sw_so_kartenpunkt($area, (float) $rk['x'], (float) $rk['y'])];
    }
    // Interview-Ausrüstung fürs Bildnis
    $ausruestung = [];
    if ($iv && $db) {
        $ausruestung = array_column(sw_lm_rows($db, "SELECT COALESCE(NULLIF(l.Name, ''), t.name) AS name FROM {$n['char']}.character_inventory ci
            JOIN {$n['char']}.item_instance ii ON ii.guid = ci.item JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
            WHERE ci.guid = " . (int) $iv['guid'] . " AND ci.bag = 0 AND ci.slot IN (0,2,4,5,6,7,9,14,15,16) ORDER BY ci.slot"), 'name');
    }
    $waren = $db ? sw_so_ah_waren($db, $n, 6) : [];
    if ($db) mysqli_close($db);

    // Bilder (gleichzeitig): Titel, Bildnis, Krieg, Karikatur + fehlende Karten. Budgetwächter in dieser Reihenfolge.
    $bilder = ['titel' => 0, 'bildnis' => 0, 'krieg' => 0, 'karikatur' => 0];
    $sel = (array) ($t['_auswahl'] ?? []);
    $tagsFuer = ['titel' => ['story:' . ($sel['erste_key'] ?? ''), 'ort:' . ($sel['erste_ort'] ?? '')], 'krieg' => [(string) ($sel['krieg_tag'] ?? '')],
        'bildnis' => $iv ? ['bildnis:' . (int) $iv['guid']] : [], 'karikatur' => ['story:' . ($sel['erste_key'] ?? '')]];
    $textFuer = ['titel' => (string) ($t['titel']['titelbild']['unterschrift'] ?? ''), 'krieg' => (string) ($t['krieg']['kriegsbild']['unterschrift'] ?? ''), 'bildnis' => '', 'karikatur' => ''];
    $archiv = [];
    foreach (['titel' => ['titel', 'aufmacher'], 'krieg' => ['krieg'], 'bildnis' => ['bildnis']] as $k => $typen) {
        $a = $tagsFuer[$k] ? sw_so_archiv_suchen(array_slice($tagsFuer[$k], 0, 1), $typen) : 0;   // nur das Hauptschlagwort (Geschichte/Motiv/Charakter)
        if ($a) { $bilder[$k] = $a; $archiv[$k] = sw_so_archiv_info($a); sw_so_log($o, "Archivbild für $k: $a"); }
    }
    $mod = sw_so_env('CMS_SUNDAY_IMAGE_MODEL', 'openai/gpt-5.4-image-2');          // Krieg (Gemini Flash wird comichaft); Bildnis: CMS_SUNDAY_PORTRAIT_MODEL
    $modG = sw_so_env('CMS_SUNDAY_IMAGE_MODEL_2', 'google/gemini-3.1-flash-image'); // Titel, Karikatur (Test 14. 11.: gleichwertig, 6,7 ct)
    $auftraege = [];
    if (empty($o['ohne_bilder'])) {
        $rest = sw_so_budget_rest();
        $plan = [];
        if (!empty($t['titel']['titelbild']['szene'])) {   // SW-570: Figuren mit echtem Aussehen, Untote nicht als Skelett
            $sz = (string) $t['titel']['titelbild']['szene'];
            $fig = function_exists('sw_z_figuren') ? sw_z_figuren(['namen' => (array) ($sel['erste_namen'] ?? [])]) : [];
            $fig = array_values(array_filter($fig, fn($f) => stripos($sz, $f['name']) !== false || count($fig) === 1));   // nur, wer in der Szene vorkommt
            $pr = 'Front-page engraving for a serious fantasy newspaper in World of Warcraft: ' . $sz . '. Strong diagonal composition, plenty of white paper in the sky. Hand-coloured accents only on fire, magic or banners if present.'
                . (function_exists('sw_z_bild_figuren') ? sw_z_bild_figuren($sz, $fig) : '') . SW_SO_STICH;
            $plan['titel'] = [$modG, '16:9', function_exists('sw_z_bild_inhalt') && $fig ? sw_z_bild_inhalt($pr, $fig) : $pr, 1376, 0.07];
        }
        if ($iv) {
            $desc = 'Engraved newspaper interview portrait of the World of Warcraft character ' . $iv['name'] . ', a ' . ((int) $iv['gender'] === 1 ? 'FEMALE' : 'MALE') . ' '
                . (defined('SW_Z_VOLK_BILD') ? (SW_Z_VOLK_BILD[(int) $iv['race']][(int) $iv['gender'] === 1 ? 1 : 0] ?? '') : (SW_SO_VOLK_EN[(int) $iv['race']] ?? '')) . ' '
                . (['', 'warrior', 'paladin', 'hunter', 'rogue', 'priest', 'death knight', 'shaman', 'mage', 'warlock', '', 'druid'][(int) $iv['class']] ?? '')
                . ', like an engraved portrait of a notable person in an 1880s illustrated weekly: head and upper body, three-quarter view, calm and dignified, inside a softly fading oval of engraved lines.'
                . ($ausruestung ? ' Wearing (German item names, show them as fitting armour and weapon): ' . implode(', ', $ausruestung) . '.' : '')
                . ' Hand-coloured accents only on one or two gems or magical details.'
                . ((int) $iv['race'] === 5 && defined('SW_Z_UNTOT_BILD') ? ' ' . SW_Z_UNTOT_BILD : '');
            $ref = !empty($iv['image_id']) ? sw_so_datei_b64((string) get_attached_file((int) $iv['image_id'])) : '';
            // Bildnis mit Flash-Lite (Test 14. 11.: kein Text im Bild, fast gpt-Qualität, 3,4 statt 19 ct); ausdrückliches Textverbot nötig
            $ohneText = ' IMPORTANT: the picture must contain absolutely no writing – no name, no caption, no title, no letters or words anywhere, only the drawn portrait.';
            $modB = sw_so_env('CMS_SUNDAY_PORTRAIT_MODEL', 'google/gemini-3.1-flash-lite-image');
            $plan['bildnis'] = [$modB, '3:4', $ref !== '' ? [['type' => 'text', 'text' => $desc . ' Use the reference image for face, fur/skin, hair and armour colours, redraw it completely as an engraving.' . SW_SO_STICH . $ohneText], ['type' => 'image_url', 'image_url' => ['url' => $ref]]]
                : $desc . SW_SO_STICH . $ohneText, 800, 0.04];
        }
        if (!empty($t['krieg']['kriegsbild']['szene'])) $plan['krieg'] = [$mod, '21:9', 'Wide engraved battle scene for a newspaper war report in World of Warcraft: ' . $t['krieg']['kriegsbild']['szene'] . '. Medium-sized figures in a wide landscape, open sky drawn with sparse horizontal engraved lines. Hand-coloured accents: the blue and red banners and the gold lion only.' . SW_SO_STICH, 1100, 0.12];
        if (!empty($t['karikatur']['szene'])) $plan['karikatur'] = [$modG, '4:3', 'Satirical caricature for a 19th-century humour magazine (like Punch or Kladderadatsch), World of Warcraft characters: ' . $t['karikatur']['szene']
            . '. Classic engraved caricature: black ink lines and hatching, big heads and exaggerated features, but drawn with an engraver\'s skill, not a modern cartoon. White background, a few thin watercolour accents. No speech bubbles, no signs, no scoreboards, no numbers, no text, no letters anywhere.' . (function_exists('sw_z_bild_figuren') ? sw_z_bild_figuren((string) $t['karikatur']['szene']) : ''), 900, 0.07];
        foreach ($plan as $k => [$mm, $ar, $content, $br, $est]) {
            if (!empty($bilder[$k])) continue;   // aus dem Archiv
            if ($rest < $est) { sw_so_log($o, 'Budget erreicht – ohne Bild: ' . $k); continue; }
            $rest -= $est;
            $auftraege[$k] = [$mm, $ar, is_array($content) ? $content : [['type' => 'text', 'text' => $content]]];
        }
        foreach ($karten as $k => $c) {
            if (sw_so_karte_id($c['area']) || $rest < 0.07) continue;
            $a = sw_so_karte_auftrag($c['area']);
            if ($a) { $auftraege['karte:' . $c['area']] = $a; $rest -= 0.07; }
        }
        if ($auftraege) {
            sw_so_log($o, 'Kupferstiche (' . count($auftraege) . ' gleichzeitig) …');
            foreach (sw_so_bilder($auftraege) as $k => $img) {
                if (is_wp_error($img)) { sw_so_log($o, "Bild $k: " . $img->get_error_message()); error_log("[sw-sonntag] Bild $k: " . $img->get_error_message()); continue; }
                if (str_starts_with($k, 'karte:')) {
                    $area = (int) substr($k, 6);
                    $id = sw_so_bild_speichern($img, 'Kupferstich-Karte ' . (sw_so_zonenkarten()[$area]['name'] ?? $area), 1100);
                    if (!is_wp_error($id)) { $kk = (array) get_option('sw_so_karten', []); $kk[$area] = $id; update_option('sw_so_karten', $kk, false); }
                    continue;
                }
                $id = sw_so_bild_speichern($img, 'Azeroth-Kurier am Sonntag ' . wp_date('Y-m-d', $to) . ' ' . $k, $plan[$k][3]);
                if (!is_wp_error($id)) { $bilder[$k] = $id; wp_update_post(['ID' => $id, 'post_parent' => $post]); sw_so_archiv_ablegen($id, $k, $tagsFuer[$k] ?? [], $textFuer[$k] ?? ''); }
            }
        }
    }
    foreach ($karten as $k => $c) $karten[$k]['bild'] = sw_so_karte_id($c['area']);

    $d = ['to' => $to, 'archiv' => $archiv, 'w' => array_diff_key($w, ['letzte' => 1, 'geschichten' => 1]) + ['jagd_stufen' => (string) ($w['letzte']['jagdtipp']['stufen'] ?? ''),
        'rohstoff' => (string) ($w['letzte']['rohstoff']['rohstoff'] ?? ''), 'briefschreiber' => array_slice((array) ($w['letzte']['leserbrief_schreiber'] ?? []), 0, 3)],
        't' => $t, 'iv' => $iv, 'hk' => $hk, 'bilder' => $bilder, 'karten' => $karten, 'waren' => $waren, 'kopfgeld' => sw_so_kopfgeld(), 'rueckblick' => function_exists('sw_ba_rueckblick') ? sw_ba_rueckblick($to, [30, 7]) : null];
    unset($d['w']['ehre']['_jetzt'], $d['w']['magazin']['_stufen_jetzt']);
    $h = sw_so_satz($d);
    $titel = trim((string) $t['titel']['schlagzeile']);
    wp_update_post(['ID' => $post, 'post_title' => 'Azeroth-Kurier am Sonntag: ' . $titel, 'post_excerpt' => (string) ($t['titel']['unterzeile'] ?? ''),
        'post_content' => "<!-- wp:html -->\n" . $h . "\n<!-- /wp:html -->", 'post_status' => !empty($o['entwurf']) ? 'draft' : 'publish']);
    if ($bilder['titel']) set_post_thumbnail($post, $bilder['titel']);
    update_post_meta($post, 'sw_zeitung_css', SW_SO_CSS);
    update_post_meta($post, 'sw_so_daten', wp_slash(wp_json_encode($d, JSON_UNESCAPED_UNICODE)));
    $z = $w['zahlen'];
    update_post_meta($post, 'sw_zeitung_texte', wp_slash(wp_json_encode(['schlagzeile' => 'Am Sonntag: ' . $titel, 'unterzeile' => (string) ($t['titel']['unterzeile'] ?? ''),
        'kurzmeldungen' => array_values(array_filter([
            !empty($z['level']) ? number_format_i18n((int) $z['level']) . ' Stufenaufstiege in dieser Woche' : '',
            ($w['belagerungen'] ?? []) ? count($w['belagerungen']) . ' Belagerungen in dieser Woche' : '',
            'Der Azeroth-Kurier erscheint jeden Sonntag.']))], JSON_UNESCAPED_UNICODE)));
    if (empty($o['entwurf']) && !empty($w['ehre']['_jetzt'])) update_option('sw_so_ehre_basis', ['zeit' => $to, 'kills' => $w['ehre']['_jetzt']], false);
    if (empty($o['entwurf']) && !empty($w['magazin']['_stufen_jetzt'])) update_option('sw_so_stufen_basis', ['zeit' => $to, 'stufen' => $w['magazin']['_stufen_jetzt']], false);   // SW-118
    if (empty($o['entwurf'])) sw_so_archiv_benutzt(array_values($bilder));
    return (int) $post;
}

function sw_so_neu_setzen(int $post) {
    $d = json_decode((string) get_post_meta($post, 'sw_so_daten', true), true);
    if (!is_array($d)) return new WP_Error('sw_so', 'Keine Satzdaten an Beitrag ' . $post);
    return wp_update_post(['ID' => $post, 'post_content' => "<!-- wp:html -->\n" . sw_so_satz($d) . "\n<!-- /wp:html -->"], true);
}

// ---------------------------------------------------------------- Satz
function sw_so_asset(string $f): string {
    return get_stylesheet_directory_uri() . '/' . SW_SO_ASSETS . $f;
}

function sw_so_txt(string $s): string {
    $s = sw_so_de(function_exists('sw_z_ohne_zitate') ? sw_z_ohne_zitate($s) : $s);
    return esc_html(trim($s));
}

/** Tafel „Höhepunkte“ aus sw_rd_sport(). */
function sw_so_hoehepunkte(array $s): string {
    if (!$s) return '';
    $z = fn($v) => number_format_i18n((int) $v);
    $r = [];
    if (!empty($s['schnellster_sieg'])) $r[] = ['Schnellster K.-o.', $s['schnellster_sieg']['sieger'] . ' über ' . $s['schnellster_sieg']['verlierer'] . ', ' . $s['schnellster_sieg']['dauer_sekunden'] . ' s'];
    if (!empty($s['knappster_kampf'])) $r[] = ['Knappster Kampf', $s['knappster_kampf']['sieger'] . ' – ' . $s['knappster_kampf']['verlierer']];
    if (!empty($s['einseitigster_sieg'])) $r[] = ['Abreibung der Woche', $s['einseitigster_sieg']['sieger'] . ' gegen ' . $s['einseitigster_sieg']['verlierer']];
    if (!empty($s['schadenskoenig'])) $r[] = ['Schadenskönig', $s['schadenskoenig']['name'] . ', ' . $z($s['schadenskoenig']['schaden_in_einem_kampf'])];
    if (!empty($s['heiler_der_woche'])) $r[] = ['Heiler der Woche', $s['heiler_der_woche']['name'] . ', ' . $z($s['heiler_der_woche']['heilung_in_einem_kampf'])];
    if (!empty($s['laengste_siegesserie'])) $r[] = ['Siegesserie', $s['laengste_siegesserie']['team'] . ', ' . $s['laengste_siegesserie']['siege_in_folge'] . ' in Folge'];
    if (!empty($s['pruegelknabe'])) $r[] = ['Prügelknabe', $s['pruegelknabe']['team'] . ', ' . $s['pruegelknabe']['niederlagen'] . ' Niederlagen'];
    if (!empty($s['prunkstueck'])) $r[] = ['Prunkstück', $s['prunkstueck']['gegenstand'] . ' (' . $s['prunkstueck']['name'] . ')'];
    if (!$r) return '';
    return '<div class="tafel hoehepunkte"><h4>Höhepunkte</h4><table>' . implode('', array_map(fn($x) => '<tr><td>' . esc_html($x[0]) . '</td><td>' . esc_html($x[1]) . '</td></tr>', $r)) . '</table></div>';
}

/** Mehrere Absätze (durch Leerzeile getrennt), der erste mit Zierinitiale. */
function sw_so_absaetze(string $text): string {
    $teile = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n|\\n\\n/u', $text))));
    if (!$teile) return '';
    $h = sw_so_ini(array_shift($teile));
    foreach ($teile as $t) $h .= '<p>' . sw_so_txt($t) . '</p>';
    return $h;
}

/** Absatz mit Zierinitiale (erster Buchstabe, nicht bei Anführungszeichen). */
function sw_so_ini(string $text): string {
    $text = trim($text);
    if ($text === '') return '';
    $first = mb_substr($text, 0, 1);
    if (!preg_match('/\p{Lu}/u', $first)) return '<p class="ohne">' . sw_so_txt($text) . '</p>';
    return '<p class="ohne"><span class="ini"><b>' . esc_html($first) . '</b></span>' . sw_so_txt(mb_substr($text, 1)) . '</p>';
}

function sw_so_bild(int $id, string $caption, string $alt = '', string $style = ''): string {
    if (!$id) return '';
    $src = wp_get_attachment_image_url($id, 'full');
    return $src ? '<figure class="bild"><img src="' . esc_url($src) . '" alt="' . esc_attr($alt) . '" loading="lazy" decoding="async"' . ($style ? ' style="' . esc_attr($style) . '"' : '') . '>'
        . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : '') . '</figure>' : '';
}

function sw_so_karte_html(?array $k, string $kartusche, string $unter): string {
    if (!$k || empty($k['bild'])) return '';
    $src = wp_get_attachment_image_url((int) $k['bild'], 'full');
    if (!$src) return '';
    $link = '';
    if (!empty($k['ort'])) $link = home_url('/karte/?ort=' . rawurlencode($k['ort'][0] . ',' . round($k['ort'][1], 1) . ',' . round($k['ort'][2], 1) . ',' . $k['ziel'] . ' (' . $k['gebiet'] . ')'));
    $h = '<figure class="landkarte">' . ($link ? '<a href="' . esc_url($link) . '">' : '') . '<img class="grund" src="' . esc_url($src) . '" alt="Karte: ' . esc_attr($k['gebiet']) . '" loading="lazy">' . ($link ? '</a>' : '')
        . '<div class="kartusche">' . esc_html($kartusche) . '</div><img class="kompass" src="' . esc_url(sw_so_asset('kompass.png')) . '" alt="">';
    if (!empty($k['punkt'])) {
        $pos = 'left:' . $k['punkt'][0] . '%;top:' . $k['punkt'][1] . '%';
        $h .= '<span class="kreuz" style="' . $pos . '">✕</span><span class="ziel' . ($k['punkt'][1] > 76 ? ' oben' : '') . '" style="' . $pos . '">' . esc_html($k['ziel']) . '</span>';
    }
    $h .= '</figure><p class="landkarte-unter ohne">' . esc_html($unter) . ($link ? ' · <a href="' . esc_url($link) . '">☞ Weltkarte</a>' : '') . '</p>';
    return $h;
}

function sw_so_de_tief($v) {
    if (is_string($v)) return sw_so_de($v);
    if (is_array($v)) foreach ($v as $k => $x) $v[$k] = sw_so_de_tief($x);
    return $v;
}

/** Ranglisten der Woche (SW-118): die Reichsten, das Stufenrennen (Aufsteiger seit letztem Sonntag, sonst die Spitze), die Gilden. */
function sw_so_ranglisten_html(array $mg): string {
    $zahl = fn($v) => number_format_i18n((int) $v);
    $tafel = function (string $titel, array $zeilen): string {
        if (!$zeilen) return '';
        return '<div><div class="tafel"><h4>' . esc_html($titel) . '</h4><table>' . implode('', array_map(fn($z) => '<tr><td>' . $z[0] . '</td><td>' . $z[1] . '</td></tr>', $zeilen)) . '</table></div></div>';
    };
    $sp = [];
    $sp[] = $tafel('Die Reichsten', array_map(fn($i, $x) => [($i + 1) . '. ' . esc_html($x['name'] . ($x['name'] !== 'ein Abenteurer' ? ', ' . $x['volk'] : '')), esc_html($x['vermoegen'])],
        array_keys((array) ($mg['reichste'] ?? [])), (array) ($mg['reichste'] ?? [])));
    if (!empty($mg['aufsteiger'])) $sp[] = $tafel('Aufsteiger der Woche', array_map(fn($i, $x) => [($i + 1) . '. ' . esc_html($x['name'] . ', ' . trim($x['volk'] . ' ' . $x['klasse'])),
        'Stufe ' . (int) $x['von'] . ' → ' . (int) $x['auf']], array_keys($mg['aufsteiger']), $mg['aufsteiger']));
    else $sp[] = $tafel('Die Spitze Azeroths', array_map(fn($i, $x) => [($i + 1) . '. ' . esc_html($x['name'] . ', ' . trim($x['volk'] . ' ' . $x['klasse'])), 'Stufe ' . (int) $x['stufe']],
        array_keys((array) ($mg['spitze'] ?? [])), (array) ($mg['spitze'] ?? [])));
    $g = (array) ($mg['gilden'] ?? []);
    $gz = array_map(fn($x) => [esc_html('„' . $x['gilde'] . '“') . ($x['neu_gegruendet'] ? ' <small>neu</small>' : ''), '+' . (int) $x['neu'] . ($x['weg'] ? ' / −' . (int) $x['weg'] : '') . ' · ' . $zahl($x['mitglieder'])], $g);
    if ($gz) $gz[] = ['<small>' . $zahl($mg['gilden_gesamt'] ?? 0) . ' Gilden in Azeroth' . (!empty($mg['gilden_neu']) ? ', ' . (int) $mg['gilden_neu'] . ' neu gegründet' : '') . '</small>', ''];
    $sp[] = $tafel('Gilden mit dem größten Zulauf', $gz);
    $sp = array_values(array_filter($sp));
    return $sp ? '<section class="sp sp' . count($sp) . '">' . implode('', $sp) . '</section>' : '';
}

/** Die neue Woche (SW-118): laufende und kommende Feste und Turniere, Auflösung des Rätsels der Vorwoche, Tippspiel der Woche. */
function sw_so_vorschau_html(array $v): string {
    $sp = [];
    $termine = array_merge(array_map(fn($x) => '<tr><td>' . esc_html($x['name']) . '</td><td>läuft bis ' . esc_html($x['bis']) . '</td></tr>', (array) ($v['laeuft'] ?? [])),
        array_map(fn($x) => '<tr><td>' . esc_html($x['name']) . '</td><td>ab ' . esc_html($x['ab']) . '</td></tr>', array_slice((array) ($v['termine'] ?? []), 0, 6)));
    if ($termine) $sp[] = '<div><div class="tafel"><h4>Feste und Turniere</h4><table>' . implode('', $termine) . '</table></div><p class="hinweis-klein ohne"><a href="'
        . esc_url(home_url('/kalender/')) . '">☞ Zum Kalender</a></p></div>';
    if (!empty($v['raetsel']['loesungen'])) {
        $r = $v['raetsel'];
        $sp[] = '<div><p class="kicker mitte">Auflösung: Rätsel der Woche ' . (int) $r['woche'] . '</p>'
            . implode('', array_map(fn($x) => '<p class="ohne"><b>' . esc_html($x['frage']) . '</b> ' . esc_html($x['antwort']) . '</p>', (array) $r['loesungen']))
            . ((int) $r['teilnehmer'] ? '<p class="hinweis-klein ohne">' . (int) $r['teilnehmer'] . ' Rätselfreunde, im Schnitt ' . esc_html(number_format_i18n((float) $r['schnitt_richtige'], 1)) . ' richtige Antworten. <a href="' . esc_url(home_url('/raetsel/')) . '">☞ Das neue Rätsel</a></p>' : '') . '</div>';
    }
    if (!empty($v['tippspiel'])) {
        $tp = $v['tippspiel'];
        $sp[] = '<div><p class="kicker mitte">Tippspiel</p><p class="ohne">' . ((int) $tp['gewonnen'] + (int) $tp['verloren']
            ? 'In dieser Woche gingen ' . (int) $tp['gewonnen'] . ' Tipps auf und ' . (int) $tp['verloren'] . ' daneben' . ((int) $tp['ausgezahlt_ruhm'] ? '; ausgezahlt wurden ' . (int) $tp['ausgezahlt_ruhm'] . ' Ruhm' : '') . '. '
            : 'In dieser Woche wurde kein Tipp entschieden. ') . ((int) $tp['offen'] ? (int) $tp['offen'] . ' Tipps warten auf die nächste Belagerung.' : 'Hält die nächste belagerte Stadt stand?')
            . '</p><p class="hinweis-klein ohne"><a href="' . esc_url(home_url('/tippspiel/')) . '">☞ Jetzt tippen</a></p></div>';
    }
    return $sp ? '<section class="sp sp' . min(3, count($sp)) . '">' . implode('', $sp) . '</section>' : '';
}

function sw_so_satz(array $d): string {
    $d['t'] = sw_so_de_tief($d['t']);
    if (!empty($d['iv'])) $d['iv'] = sw_so_de_tief($d['iv']);
    $t = $d['t']; $w = $d['w']; $iv = $d['iv'] ?? null; $hk = $d['hk'] ?? null; $b = $d['bilder'];
    $tt = (array) ($t['titel'] ?? []);
    $zahl = fn($v) => number_format_i18n((int) $v);
    $byline = fn(string $r) => esc_html(SW_Z_REDAKTION[$r]['name'] ?? '');
    $vom = wp_date('j.', (int) $w['von']) . (wp_date('m', (int) $w['von']) === wp_date('m', (int) $w['bis']) ? '' : ' ' . wp_date('F', (int) $w['von']));

    // SW-74: „Aus der Taverne“ – der meistgeprostete (sonst beste) Satz der Woche, wörtlich (features/taverne-web.php)
    $tavZitat = $d['taverne'] ?? (function_exists('sw_tav_web_zitat') && function_exists('sw_sw_on') && sw_sw_on('taverne') ? sw_tav_web_zitat((int) $w['von'], (int) $w['bis']) : null);
    // ---------------- Seite 1
    $mg = (array) ($w['magazin'] ?? []);   // SW-118: Ranglisten, Börse, Taverne, Vorschau
    $rangHtml = sw_so_ranglisten_html($mg);
    $vorHtml = sw_so_vorschau_html((array) ($mg['vorschau'] ?? []));
    $polHtml = function_exists('sw_zg_sonntag_html') ? sw_zg_sonntag_html((array) ($mg['polizei'] ?? [])) : '';   // SW-632
    $tavWoche = (array) ($mg['taverne']['themen'] ?? []);
    if (!$tavZitat && !empty($mg['taverne']['zitat'])) $tavZitat = $mg['taverne']['zitat'];
    $inhalt = array_filter([(string) ($tt['thema'] ?? ''), !empty($tt['wort_zur_woche']) ? 'Ein Wort zur Woche' : '', 'Die Woche in Zahlen', 'Krieg & Politik', $rangHtml !== '' ? 'Ranglisten' : '', $polHtml !== '' ? 'Polizeibericht' : '',
        !empty($mg['boerse']) ? 'Börse' : '', $iv ? 'Das Porträt' : '', $b['karikatur'] ? 'Karikatur' : '', !empty($w['arena']) && !empty($t['sport']['text']) ? 'Sport' : '',
        'Ratgeber', $hk ? 'Horoskop' : '', !empty($t['briefe']['briefe']) ? 'Leserbriefe' : '', $tavZitat || $tavWoche ? 'Stammtisch' : '', $vorHtml !== '' ? 'Die neue Woche' : '', 'Anzeigen']);
    $h = '<div class="sw-xb sw-so"><article class="seite">'
        . '<hr class="dl"><p class="name kurier-name">Der Azeroth<span class="bs">-</span>Kurier</p>'
        . '<header class="kopfband"><img src="' . esc_url(sw_so_asset('kopf-sonntag.jpg')) . '" alt="Allianz und Horde um die Weltkugel"></header>'
        . '<div class="meta"><span>Sonntagsausgabe · Wochenrückblick vom ' . esc_html($vom) . ' bis ' . esc_html(wp_date('j. F Y', (int) $w['bis'])) . '</span><span>Preis: zwei Kupferstücke</span></div>'
        . '<p class="inhalt ohne"><b>Inhalt:</b> ' . esc_html(implode(' · ', $inhalt)) . '</p>'
        . '<h1 class="schlag">' . esc_html((string) ($tt['schlagzeile'] ?? '')) . '</h1>'
        . (!empty($tt['unterzeile']) ? '<p class="deck">' . esc_html($tt['unterzeile']) . '</p>' : '')
        . sw_so_bild((int) $b['titel'], sw_so_bildtext($d, 'titel', esc_html((string) ($tt['titelbild']['unterschrift'] ?? ''))));
    $spalten = [];
    foreach (array_slice((array) ($tt['artikel'] ?? []), 0, 2) as $i => $a) {
        if (empty($a['text'])) continue;
        $spalten[] = '<div><p class="kicker mitte">' . esc_html((string) ($a['ort'] ?? '')) . '</p>' . sw_so_absaetze((string) $a['text'])
            . '<p class="autor">' . $byline($i === 0 ? 'chef' : 'polizei') . '</p></div>';
    }
    if (!empty($tt['wort_zur_woche'])) $spalten[] = '<div><p class="kicker mitte">Ein Wort zur Woche</p>' . sw_so_absaetze((string) $tt['wort_zur_woche']) . '<p class="autor">' . $byline('chef') . ', Chefredakteur</p></div>';
    $h .= '<section class="sp sp' . max(1, count($spalten)) . '" style="margin-top:.8rem">' . implode('', $spalten) . '</section>';
    $z = (array) $w['zahlen'];
    $h .= '<fieldset class="zahlenkasten"><legend>Die Woche in Zahlen</legend><div class="zahlen">'
        . '<div><div class="z">' . $zahl($z['level'] ?? 0) . '</div><div class="w">Stufenaufstiege</div></div>'
        . '<div><div class="z">' . $zahl($z['achievement'] ?? 0) . '</div><div class="w">Errungenschaften</div></div>'
        . '<div><div class="z">' . $zahl($z['pvp'] ?? 0) . '</div><div class="w">Kämpfe Allianz gegen Horde</div></div>'
        . '<div><div class="z">' . $zahl($z['rare'] ?? 0) . '</div><div class="w">seltene Gegner erlegt</div></div>'
        . '</div></fieldset></article>';

    // ---------------- Seite 2
    $h .= '<article class="seite"><div class="seitenkopf"><span>Seite 2</span><span>Sonntagsausgabe</span></div>'
        . '<h2 class="rubrik voll" style="margin-top:.5rem">Krieg &amp; Politik</h2>'
        . sw_so_bild((int) $b['krieg'], sw_so_bildtext($d, 'krieg', esc_html((string) ($t['krieg']['kriegsbild']['unterschrift'] ?? '')) . ($b['krieg'] && !isset($d['archiv']['krieg']) ? ' Nach einer Zeichnung unseres Korrespondenten.' : '')));
    $sf = [];
    foreach ((array) ($t['krieg']['schlachtfelder'] ?? []) as $x) if (!empty($x['name'])) $sf[(string) $x['name']] = (string) ($x['text'] ?? '');
    $spalten = [];
    foreach ((array) ($w['schlachten'] ?? []) as $name => $x) {   // echte Ergebnisse (Siege), sonst unten die Zählung aus dem Feed
        if (count($spalten) >= 2) break;
        $al = (int) ($x['siege']['Allianz'] ?? 0); $ho = (int) ($x['siege']['Horde'] ?? 0); $un = (int) ($x['siege']['Unentschieden'] ?? 0);
        $vorn = $al >= $ho ? ['Allianz', $al, 'Horde', $ho] : ['Horde', $ho, 'Allianz', $al];
        $beste = array_map(fn($k) => esc_html($k['name'] . ' (' . $k['volk'] . ', ' . $k['todesstoesse'] . ')'), array_slice((array) ($x['beste_kaempfer'] ?? []), 0, 3));
        $spalten[] = '<div><p class="kicker mitte">' . esc_html($name) . '</p><p class="stand">' . $zahl($vorn[1]) . ' : ' . $zahl($vorn[3]) . '</p><p class="stand-leg">Siege ' . $vorn[0] . ' · ' . $vorn[2]
            . ($un ? ' · ' . $un . ' unentschieden' : '') . '</p>' . (isset($sf[$name]) && $sf[$name] !== '' ? '<p class="ohne">' . sw_so_txt($sf[$name]) . '</p>' : '')
            . ($beste ? '<p class="hinweis-klein ohne">Meiste Todesstöße: ' . implode(', ', $beste) . '</p>' : '') . '</div>';
    }
    foreach ((array) $w['zonen'] as $zone => $fr) {
        $name = SW_SO_SCHLACHTFELDER[(int) $zone] ?? '';
        if ($name === '' || count($spalten) >= 2 || !empty($w['schlachten'])) continue;
        $a = (int) ($fr['Allianz'] ?? 0); $ho = (int) ($fr['Horde'] ?? 0);
        $vorn = $a >= $ho ? ['Allianz', $a, 'Horde', $ho] : ['Horde', $ho, 'Allianz', $a];
        $seit = !empty($w['krieg_seit']) && (int) $w['krieg_seit'] > (int) $w['von'] + DAY_IN_SECONDS ? '<p class="hinweis-klein ohne">gezählt seit ' . esc_html(wp_date('l, j. F', (int) $w['krieg_seit'])) . '</p>' : '';
        $spalten[] = '<div><p class="kicker mitte">' . esc_html($name) . '</p><p class="stand">' . $zahl($vorn[1]) . ' gegen ' . $zahl($vorn[3]) . '</p><p class="stand-leg">' . $vorn[0] . ' · ' . $vorn[2] . '</p>'
            . (isset($sf[$name]) && $sf[$name] !== '' ? '<p class="ohne">' . sw_so_txt($sf[$name]) . '</p>' : '') . $seit . '</div>';
    }
    if (!$spalten) $spalten[] = '<div><p class="kicker mitte">Schlachtfelder</p><p class="ohne">In dieser Woche ruhten die Schlachtfelder – kein Gefecht wurde gemeldet.</p></div>';
    $bel = (array) ($w['belagerungen'] ?? []);
    $stadt = $bel ? implode('<br>', array_map(fn($s) => esc_html($s['stadt']) . ' – ' . ($s['gefallen'] ? '<i>gefallen</i>' : 'gehalten'), array_slice($bel, 0, 6))) : 'Keine Belagerung in dieser Woche.';
    $tafel = '';
    foreach ((array) ($w['ehre']['tafel'] ?? []) as $i => $e) $tafel .= '<tr><td>' . ($i + 1) . '. ' . esc_html($e['name'] . ', ' . sw_so_volk((int) $e['race'])) . '</td><td>' . $zahl($e['n']) . '</td></tr>';
    $ef = (array) ($w['ehre']['fraktionen'] ?? []);
    $spalten[] = '<div>' . ($bel || (!function_exists('sw_system_an') || sw_system_an('belagerung')) ? '<p class="kicker mitte">Belagerungen der Woche</p><p class="stadt">' . $stadt . '</p>' : '')   // SW-2
        . (!empty($t['krieg']['belagerungen']) ? '<p class="ohne">' . sw_so_txt((string) $t['krieg']['belagerungen']) . '</p>' : '')
        . ($tafel ? '<div class="tafel"><h4>Ehrentafel der Woche</h4><table>' . $tafel . '</table></div>' : '')
        . (array_sum($ef) ? '<p class="hinweis-klein ohne">Ehrenhafte Siege: Allianz ' . $zahl($ef['Allianz'] ?? 0) . ' · Horde ' . $zahl($ef['Horde'] ?? 0) . '</p>' : '') . '</div>';
    $h .= '<section class="sp sp' . count($spalten) . '" style="margin-top:.8rem">' . implode('', $spalten) . '</section>';

    // SW-118: Die Woche in Ranglisten und die Börse der Woche
    if ($rangHtml !== '') $h .= '<h2 class="rubrik voll">Die Woche in Ranglisten</h2>' . $rangHtml;
    $festHtml = function_exists('sw_zg_sonntag_fest_html') ? sw_zg_sonntag_fest_html((array) ($mg['festbericht'] ?? [])) : '';   // SW-902
    if ($festHtml !== '') $h .= '<h2 class="rubrik voll">So feierte Azeroth</h2>' . $festHtml;
    if ($polHtml !== '') $h .= '<h2 class="rubrik voll">Polizeibericht der Woche</h2>' . $polHtml;
    $bo = (array) ($mg['boerse'] ?? []);
    if ($bo) {
        $zeile = fn(array $x, bool $pct) => '<tr><td>' . esc_html($x['ware']) . '</td><td>' . ($pct ? ($x['prozent'] > 0 ? '+' : '−') . abs((int) $x['prozent']) . ' %' : $zahl($x['verkaeufe_woche']) . '×') . '</td></tr>';
        $tab = '';
        if (!empty($bo['gold_index'])) $tab .= '<tr><th colspan="2">Gold-Index ' . esc_html(number_format_i18n((float) $bo['gold_index']['stand'], 1))
            . (isset($bo['gold_index']['veraenderung_woche_prozent']) ? ' (' . ($bo['gold_index']['veraenderung_woche_prozent'] >= 0 ? '+' : '−') . esc_html(number_format_i18n(abs((float) $bo['gold_index']['veraenderung_woche_prozent']), 1)) . ' % in der Woche)' : '') . '</th></tr>';
        if (!empty($bo['gewinner_woche'])) $tab .= '<tr><th colspan="2">Gewinner der Woche</th></tr>' . implode('', array_map(fn($x) => $zeile($x, true), $bo['gewinner_woche']));
        if (!empty($bo['verlierer_woche'])) $tab .= '<tr><th colspan="2">Verlierer der Woche</th></tr>' . implode('', array_map(fn($x) => $zeile($x, true), $bo['verlierer_woche']));
        if (!empty($bo['meistgehandelt'])) $tab .= '<tr><th colspan="2">Meistgehandelt</th></tr>' . implode('', array_map(fn($x) => $zeile($x, false), $bo['meistgehandelt']));
        $haus = '';
        foreach ((array) ($bo['woelfe_haeuser'] ?? []) as $name => $x) $haus .= '<tr><td>Haus ' . esc_html($name) . '</td><td>' . esc_html((string) ($x['familienvermoegen'] ?? '')) . '</td></tr>';
        $txt = (array) ($t['boerse'] ?? []);
        $h .= '<h2 class="rubrik voll">Die Börse der Woche</h2><section class="sp sp2"><div>'
            . (!empty($txt['text']) ? '<p class="kicker mitte">' . esc_html((string) ($txt['titel'] ?? 'Markt und Handel')) . '</p>' . sw_so_absaetze((string) $txt['text']) . '<p class="autor">' . $byline('markt') . ', Marktreporter</p>' : '')
            . ($haus ? '<div class="tafel"><h4>Wölfe der Beutebucht · Familienvermögen</h4><table>' . $haus . '</table></div>' : '')
            . '</div><div>' . ($tab ? '<div class="tafel"><h4>Kurse in sieben Tagen</h4><table>' . $tab . '</table></div>' : '')
            . '<p class="hinweis-klein ohne"><a href="' . esc_url(home_url('/boerse/')) . '">☞ Zur Börse von Azeroth</a></p></div></section>';
    }

    if ($iv && !empty($iv['fragen'])) {
        $qa = array_map(fn($x) => '<p class="q"><b>Kurier:</b> ' . esc_html($x['f']) . '</p><p class="a"><b>' . esc_html($iv['name']) . ':</b> ' . esc_html($x['a']) . '</p>', (array) $iv['fragen']);
        $halb = (int) ceil(count($qa) / 2);
        $meta = esc_html($iv['name']) . '</b>, ' . esc_html(sw_iv_class((int) $iv['class'])) . ' vom Volke der ' . esc_html(sw_iv_race((int) $iv['race'])) . ', Stufe ' . (int) $iv['level'] . ', ' . esc_html(sw_iv_faction((int) $iv['race']));
        $pic = (int) $b['bildnis'] ? sw_so_bild((int) $b['bildnis'], '<b>' . $meta . '. <a href="' . esc_url(home_url('/charakter/' . rawurlencode($iv['name']) . '/')) . '">☞ Ausrüstung</a>', $iv['name'], 'border:0')
            : '<figure class="bild"><figcaption><b>' . $meta . '.</figcaption></figure>';
        $h .= '<h2 class="rubrik voll">Das Porträt der Woche</h2>' . (!empty($iv['rolle']) ? '<p class="kicker mitte">' . esc_html($iv['rolle']) . '</p>' : '')
            . (!empty($iv['titel']) ? '<p class="zitat">„' . esc_html($iv['titel']) . '“</p>' : '')
            . (!empty($iv['vorspann']) ? '<p class="vorspann ohne">' . esc_html($iv['vorspann']) . '</p>' : '')
            . '<section class="sp sp3 qa"><div>' . implode('', array_slice($qa, 0, $halb)) . '</div>' . $pic . '<div>' . implode('', array_slice($qa, $halb)) . '</div></section>';
    }
    if ((int) $b['karikatur']) {
        $h .= '<h2 class="rubrik voll">Die Karikatur der Woche</h2><section class="karikatur">'
            . sw_so_bild((int) $b['karikatur'], (!empty($t['karikatur']['zitat']) ? '„' . esc_html(trim((string) $t['karikatur']['zitat'], ' „“"')) . '“<br>' : '') . esc_html((string) ($t['karikatur']['erklaerung'] ?? '')))
            . '</section>';
    }
    $h .= '</article>';

    // ---------------- Seite 3
    $h .= '<article class="seite"><div class="seitenkopf"><span>Seite 3</span><span>Sonntagsausgabe</span></div>';
    $ar = (array) ($w['arena'] ?? []);
    if ($ar && !empty($t['sport']['text'])) {
        $fav = '';
        foreach ((array) ($ar['favoriten'] ?? []) as $art => $liste) {
            $fav .= '<tr><th colspan="2">' . esc_html($art) . '</th></tr>';
            foreach ($liste as $i => $x) $fav .= '<tr><td>' . ($i + 1) . '. ' . esc_html($x['team']) . '</td><td>' . $zahl($x['wertung']) . '</td></tr>';
        }
        $kampf = '';
        if (!empty($ar['kampf'])) {
            $k = $ar['kampf'];
            $sp = array_map(fn($x) => esc_html($x['name'] . ' (' . trim($x['volk'] . ' ' . $x['klasse']) . ($x['schaden'] ? ', ' . $x['schaden'] . ' Schaden' : '') . ($x['heilung'] ? ', ' . $x['heilung'] . ' Heilung' : '') . ')'),
                array_filter((array) $k['spieler'], fn($x) => $x['sieger']));
            $kampf = '<aside class="rahmen"><h3>Kampf der Woche</h3><p class="ohne"><b>' . esc_html($k['sieger']) . '</b> schlägt <b>' . esc_html($k['verlierer']) . '</b> · ' . esc_html($k['art']) . ', '
                . (int) $k['dauer_sekunden'] . ' Sekunden · Wertung ' . $zahl($k['wertung_sieger']) . ' gegen ' . $zahl($k['wertung_verlierer']) . '</p>'
                . (!empty($t['sport']['kampf']) ? '<p class="ohne">' . sw_so_txt((string) $t['sport']['kampf']) . '</p>' : '')
                . ($sp ? '<p class="hinweis-klein ohne">Sieger: ' . implode(', ', $sp) . '</p>' : '') . '</aside>';
        }
        $h .= '<h2 class="rubrik voll" style="margin-top:.5rem">Sport</h2><section class="sp sp3">'
            . '<div><p class="kicker mitte">' . esc_html((string) ($t['sport']['titel'] ?? 'Die Arena')) . '</p>' . sw_so_absaetze((string) $t['sport']['text']) . '<p class="autor">Torvald Schmetterhand</p></div>'
            . '<div><div class="tafel"><h4>Die Favoriten</h4><table>' . $fav . '</table></div>' . sw_so_hoehepunkte((array) ($w['sport'] ?? [])) . '<p class="hinweis-klein ohne">' . $zahl($ar['teams']) . ' Teams · ' . $zahl($ar['kaempfe']) . ' gewertete Kämpfe in dieser Woche</p></div>'
            . '<div>' . $kampf . '</div></section>';
    }
    $h .= '<h2 class="rubrik voll"' . ($ar && !empty($t['sport']['text']) ? '' : ' style="margin-top:.5rem"') . '>Ratgeber</h2><section class="sp sp2">';
    $k = (array) ($d['karten'] ?? []);
    if (!empty($t['jagd']['text'])) {
        $h .= '<div class="ratgeber-paar"><div><p class="kicker">Jagdtipps' . ($w['jagd_stufen'] !== '' ? ' · Stufe ' . esc_html($w['jagd_stufen']) : '') . '</p><p class="ohne">' . sw_so_txt((string) $t['jagd']['text']) . '</p><p class="autor">' . $byline('jagd') . '</p></div>'
            . '<div>' . sw_so_karte_html($k['jagd'] ?? null, (string) ($k['jagd']['gebiet'] ?? ''), 'Hier lauert ' . ($k['jagd']['ziel'] ?? '')) . '</div></div>';
    }
    if (!empty($t['rohstoff']['text'])) {
        $h .= '<div class="ratgeber-paar"><div><p class="kicker">Wo findet man ' . esc_html($w['rohstoff']) . '?</p><p class="ohne">' . sw_so_txt((string) $t['rohstoff']['text']) . '</p><p class="autor">' . $byline('rohstoff') . '</p></div>'
            . '<div>' . sw_so_karte_html($k['rohstoff'] ?? null, (string) ($k['rohstoff']['gebiet'] ?? ''), 'Dichteste Fundstelle') . '</div></div>';
    }
    $h .= '</section>';

    if ($hk && !empty($hk['voelker'])) {
        $seite = function (bool $allianz) use ($hk): string {
            $o = '<div><p class="horo-k ohne">' . ($allianz ? 'Allianz' : 'Horde') . '</p>';
            foreach (SW_HK_VOELKER as $slug => [, $name, , $a]) {
                if ($a !== $allianz || empty($hk['voelker'][$slug]['text'])) continue;
                $e = $hk['voelker'][$slug];
                $st = max(1, min(5, (int) ($e['sterne'] ?? 3)));
                $o .= '<div class="he"><img class="medaillon" src="' . esc_url(sw_so_asset(SW_SO_MEDAILLON[$slug] . '.jpg')) . '" alt="' . esc_attr($name) . '" loading="lazy"><div><div class="hk">' . esc_html($name)
                    . ' <span>' . str_repeat('★', $st) . str_repeat('☆', 5 - $st) . '</span></div><p>' . esc_html($e['text']) . '</p></div></div>';
            }
            return $o . '</div>';
        };
        $h .= '<h2 class="rubrik voll">Horoskop zum Sonntag</h2><section class="sp sp2">' . $seite(true) . $seite(false) . '</section>';
    }

    $briefe = array_values(array_filter((array) ($t['briefe']['briefe'] ?? []), fn($x) => !empty($x['text']) && !empty($x['name'])));
    if ($briefe) {
        $wer = [];
        $klasse = [];
        foreach ((array) ($w['briefschreiber'] ?? []) as $x) { $wer[(string) ($x['name'] ?? '')] = trim(($x['volk'] ?? '') . ' ' . ($x['klasse'] ?? '')); $klasse[(string) ($x['name'] ?? '')] = (string) ($x['klasse'] ?? ''); }
        foreach ($briefe as $x) if (!empty($x['volk']) && isset($klasse[$x['name']])) $wer[$x['name']] = trim($x['volk'] . ' ' . $klasse[$x['name']]);   // Volk im Singular aus der Redaktion
        $h .= '<h2 class="rubrik voll">Leserbriefe</h2><section class="sp sp' . min(3, count($briefe)) . '">';
        foreach (array_slice($briefe, 0, 3) as $x) {
            $her = trim((string) ($x['herkunft'] ?? ''));
            if ($her === '' || !preg_match('/^Aus\b/u', $her)) $her = 'Aus ' . ($her !== '' ? $her : 'Azeroth');
            $h .= '<div class="brief"><p class="kicker">' . esc_html(sw_so_de($her)) . '</p><p class="ohne">' . sw_so_txt((string) $x['text']) . '</p><p class="autor">'
                . esc_html($x['name'] . (!empty($wer[$x['name']]) ? ', ' . $wer[$x['name']] : '')) . '</p></div>';
        }
        $h .= '</section>';
    }

    if ($tavZitat || $tavWoche) {   // SW-118: Die Woche am Stammtisch – Themen, Wochenrückblick der Wirtin, der Satz der Woche
        $sp = [];
        if ($tavWoche) {
            $li = '';
            foreach ($tavWoche as $i => $x) $li .= '<tr><td>' . ($i + 1) . '. <a href="' . esc_url((string) $x['url']) . '">' . esc_html((string) $x['titel']) . '</a>'
                . (!empty($x['eifrigste']) ? '<br><small>' . esc_html(implode(', ', (array) $x['eifrigste'])) . '</small>' : '') . '</td><td>' . $zahl($x['antworten']) . ' Antworten</td></tr>';
            $sp[] = '<div>' . (!empty($t['taverne']['text']) ? '<p class="kicker mitte">Die Woche am Stammtisch</p>' . sw_so_absaetze((string) $t['taverne']['text']) . '<p class="autor">Hilde Kesselbrand, Wirtin</p>' : '')
                . '<div class="tafel"><h4>Worüber man redete</h4><table>' . $li . '</table></div></div>';
        }
        if ($tavZitat) $sp[] = '<div class="brief"><p class="kicker">Gehört am Stammtisch, Thema „' . esc_html($tavZitat['titel']) . '“</p>'
            . '<p class="ohne">„' . esc_html($tavZitat['satz']) . '“</p><p class="autor">' . esc_html($tavZitat['name']) . ($tavZitat['prost'] ? ' · ' . (int) $tavZitat['prost'] . '× Prost' : '')
            . ' · <a href="' . esc_url($tavZitat['url']) . '">mitreden</a></p></div>';
        $h .= '<h2 class="rubrik voll">Aus der Taverne</h2><section class="sp sp' . count($sp) . '">' . implode('', $sp) . '</section>';
    }
    if ($vorHtml !== '') $h .= '<h2 class="rubrik voll">Die neue Woche</h2>' . $vorHtml;

    // Anzeigen: Hausanzeigen + Auktionshaus-Waren
    $ah = home_url('/boerse/angebote/?q=');
    $anz = ['<a href="' . esc_url(home_url('/zeitung/')) . '" class="anz ohne-bild"><div><h4>Der Azeroth-Kurier</h4><p>Jeden Sonntag: die Geschichte der Woche, Ranglisten, Börse, Porträt und Stammtisch. Zwei Kupferstücke.</p><p class="wo">Bei jedem Ausrufer</p></div></a>'];
    if (!empty($d['kopfgeld'])) {
        $kg = $d['kopfgeld'];
        $anz[] = '<a href="' . esc_url(home_url('/kopfgeld/')) . '" class="anz"><img src="' . esc_url(sw_so_asset('vg-steckbrief.jpg')) . '" alt=""><div><h4>Kopfgeld: ' . (int) $kg['ruhm'] . ' Ruhm</h4><p>'
            . esc_html($kg['name']) . ', Stufe ' . (int) $kg['stufe'] . ' – und ' . max(0, (int) $kg['anzahl'] - 1) . ' weitere Steckbriefe.</p><p class="wo">Kopfgeldbrett</p></div></a>';
    }
    foreach ((array) $d['waren'] as $x) {
        $v = SW_SO_VIGNETTE[$x['gruppe']] ?? '';
        $anz[] = '<a href="' . esc_url($ah . rawurlencode($x['name'])) . '" class="anz' . ($v ? '' : ' ohne-bild') . '">' . ($v ? '<img src="' . esc_url(sw_so_asset($v . '.jpg')) . '" alt="">' : '')
            . '<div><h4>' . esc_html($x['name']) . '</h4><p>' . $zahl($x['n']) . ' Angebote, das Stück ab ' . esc_html($x['ab']) . '.</p><p class="wo">Auktionshaus</p></div></a>';
    }
    if (function_exists('sw_sw_state') && sw_sw_state('raetsel') === 'an') {
        $anz[] = '<a href="' . esc_url(home_url('/raetsel/')) . '" class="anz ohne-bild"><div><h4>Rätsel der Woche</h4><p>Fünf Fragen über Azeroth, für jede richtige Antwort 5 Ruhm.</p><p class="wo">Rätselecke</p></div></a>';
    }
    $anz = array_slice($anz, 0, (int) (floor(count($anz) / 3) * 3) ?: count($anz));
    $rb = (array) ($d['rueckblick'] ?? []);
    if ($rb) {   // „Aus dem Archiv“: eine frühere Ausgabe, kostet nichts
        $src = !empty($rb['bild']) ? wp_get_attachment_image_url((int) $rb['bild'], 'medium_large') : '';
        $h .= '<h2 class="rubrik voll">Aus dem Archiv · vor ' . ($rb['tage'] >= 28 ? 'einem Monat' : 'einer Woche') . '</h2><section class="sp sp2 rueckblick">'
            . ($src ? '<figure class="bild"><a href="' . esc_url($rb['url']) . '"><img src="' . esc_url($src) . '" alt="" loading="lazy"></a></figure>' : '')
            . '<div><p class="kicker">' . esc_html(wp_date('l, j. F', (int) $rb['datum'])) . '</p><p class="titel-rueck ohne"><a href="' . esc_url($rb['url']) . '">' . esc_html($rb['titel']) . '</a></p>'
            . ($rb['auszug'] !== '' ? '<p class="ohne">' . esc_html($rb['auszug']) . '</p>' : '') . '<p class="ohne"><a href="' . esc_url($rb['url']) . '">☞ Die ganze Ausgabe lesen</a></p></div></section>';
    }
    $h .= '<h2 class="rubrik voll">Anzeigen</h2><section class="anzeigen">' . implode('', $anz) . '</section>'
        . '<p class="druck">Gedruckt mit freundlicher Unterstützung des Dampfdruckkartells – Beutebucht · Gadgetzan · Ratschet · Ewige Warte</p></article></div>';
    // Charakternamen verlinken (sw-redaktion.php): nur echte Charaktere, nur im Fließtext
    if (function_exists('sw_rd_verlinken')) $h = sw_rd_verlinken($h, sw_rd_namen((array) $d['t'], (array) ($d['w']['sport'] ?? []), (array) ($d['w']['schlachten'] ?? []),
        (array) ($d['w']['ehre']['tafel'] ?? []), (array) ($d['w']['arena'] ?? []), (array) ($d['w']['briefschreiber'] ?? []), [(string) ($d['iv']['name'] ?? '')]));
    return $h;
}

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-sonntag', new class {
        /** Tagesfakten jetzt ablegen. */
        public function schnappschuss() { $r = sw_so_schnappschuss(); $r['ok'] ? WP_CLI::success($r['text']) : WP_CLI::error($r['text']); }
        /** Ältere Tage aus den Tagesausgaben übernehmen. */
        public function nachtragen() { WP_CLI::success(sw_so_nachtragen()['text']); }
        /** Zeigt, was die Woche bisher enthält. */
        public function woche() {
            $w = sw_so_woche(time());
            WP_CLI::log(sprintf('Woche %s – %s, %d Tage', wp_date('j.n. H:i', $w['von']), wp_date('j.n. H:i', $w['bis']), $w['tage']));
            WP_CLI::log('Zahlen: ' . wp_json_encode($w['zahlen']));
            WP_CLI::log('Schlachtfelder: ' . wp_json_encode($w['zonen']) . ' seit ' . ($w['krieg_seit'] ? wp_date('j.n. H:i', $w['krieg_seit']) : '–'));
            WP_CLI::log('Belagerungen: ' . count($w['belagerungen'] ?? []) . ' · Ehre: ' . wp_json_encode($w['ehre']['fraktionen'] ?? []));
            foreach (array_slice($w['geschichten'], 0, 8) as $g) WP_CLI::log(sprintf('  %3d %s (%s) %s', $g['score'], $g['art'], implode(', ', $g['an_tagen']), $g['key']));
            WP_CLI::log('Schlagzeilen: ' . implode(' | ', $w['schlagzeilen']));
        }
        /**
         * Erstellt jetzt eine Sonntagsausgabe.
         * [--entwurf]      als Entwurf
         * [--ohne-bilder]  keine KI-Bilder
         */
        public function erstellen($args, $assoc) {
            $r = sw_so_erstellen(['entwurf' => !empty($assoc['entwurf']), 'ohne_bilder' => !empty($assoc['ohne-bilder']), 'log' => true]);
            is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success('Ausgabe ' . $r . ': ' . get_permalink($r) . ' · Bildkosten diesen Monat: ' . wp_json_encode(get_option('sw_so_kosten')));
        }
        /** Setzt eine Ausgabe aus den gespeicherten Daten neu. <id> */
        public function neu_setzen($args) {
            $r = sw_so_neu_setzen((int) ($args[0] ?? 0));
            is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success('Neu gesetzt: ' . $r);
        }
    });
}
