<?php
/*
 * Funktion „lebensglut“ (SW-400, Lebensglut Stufe 1) – Spuren der Lebensglut auf der Website.
 * Datenquelle: Weltserver, Playerbots-Patch 0100 (acore_characters.sw_lg_zustand, sw_lg_ereignis, sw_lg_tag,
 * sw_lg_verlauf, sw_lg_gold, sw_lg_pfand), dazu sw_bot_essen (Essen, Zimmer, Kredit, Tilgung) und sw_bot_kredit.
 * Das CMS liest nur.
 *  A) Kasten „Lebensglut“ im Bot-Steckbrief (steckbriefe.php ruft sw_lg_kasten): Glut, Lage, Tagwerk und Ort,
 *     letzte Mahlzeit/letzter Schlaf, Gold 14 Tage, Schuld beim Kartell, Ruf, Chronik. Echte Spieler erscheinen in
 *     Lebensglut-Ereignissen (Spende) immer mit Charakternamen – Entscheidung des Users 04.12.
 *  B) Seite /lebensglut/ ([sw_lebensglut], SW-406): Kopfband und „Wo es brennt“ für alle, Namen, Ranglisten und
 *     Chronik nur für Angemeldete; gezählt werden Bots im Spiel. 10 Minuten Cache (Transient sw_lg_seite2).
 *  C) Azeroth-Kurier: Rubrik „Gassen und Gasthäuser“ – sonntags Wochen-Sozialbericht, werktags nur bei Schwellen.
 *  D) SW-634 Trunksucht (Playerbots 0158, Schalter „trunksucht“, Tabelle acore_characters.sw_bot_sucht): Zeile „Krug“
 *     im Steckbrief, Abschnitt „Am Krug“ auf /lebensglut/, Chronik-Filter, Schicksale, Kurier. Bei „aus“ unsichtbar.
 */
defined('ABSPATH') || exit;

const SW_LG_LAGEN = [
    0 => ['wohlhabend', '#c9a227'],
    1 => ['Auskommen', '#5d8a3a'],
    2 => ['knapp', '#b9852e'],
    3 => ['pleite', '#a5522c'],
    4 => ['verschuldet', '#7d1c12'],
    5 => ['Landstreicher', '#5a4a3a'],
    6 => ['Gesindel', '#2b2116'],
];
const SW_LG_ARTEN = [
    'almosen_bekommen' => 'Almosen bekommen', 'almosen_gegeben' => 'Almosen gegeben', 'spende' => 'Spende',
    'pfand' => 'Pfand versetzt', 'pfand_eingeloest' => 'Pfand ausgelöst', 'pfand_verfallen' => 'Pfand verfallen',
    'gepfaendet' => 'Gepfändet', 'landstreicher' => 'Auf der Straße', 'aus_der_armut' => 'Aus der Armut heraus',
    'aufstieg' => 'Aufstieg', 'gluecksfund' => 'Glücksfund',
    // SW-415 Kriminalität (Playerbots 0107)
    'diebstahl' => 'Diebstahl', 'bestohlen' => 'Bestohlen', 'wegezoll' => 'Wegezoll', 'ueberfallen' => 'Überfallen',
    'gefasst' => 'Gestellt', 'verhaftet' => 'Verhaftet', 'gesindel' => 'Gesindel', 'kein_gesindel' => 'Wieder ehrbar',
    // SW-552 Gasthausleben (Playerbots 0148)
    'fest_besuch' => 'Auf dem Fest', 'fest_quest' => 'Fest-Aufgabe',   // SW-902 (Playerbots 0175)
    'wirtshausduell' => 'Wirtshausduell', 'wuerfel_gewinn' => 'Würfelglück',
    'gildenhilfe' => 'Gildenhilfe',
    // SW-634 Trunksucht (Playerbots 0158)
    'trunk_gefaehrdet' => 'Zu oft am Krug', 'trunk_trinker' => 'Trinker', 'trunk_penner' => 'Penner',
    'trunk_ende' => 'Verschollen', 'trunk_entzug' => 'Entzug', 'trunk_trocken' => 'Trocken', 'trunk_gefangen' => 'Gefangen',
];

// SW-634: Stufen der Trunksucht und Heimatstädte (Nummern wie Playerbots SwTrunksucht / mod-city-siege)
const SW_TR_STUFEN = [1 => 'gefährdet', 2 => 'Trinker', 3 => 'Penner', 4 => 'verschollen', 5 => 'im Entzug'];
// Farben wie die Lebenslagen (knapp → pleite → Landstreicher → Gesindel), Entzug blau, trocken grün
const SW_TR_FARBEN = [0 => '#5d8a3a', 1 => '#b9852e', 2 => '#a5522c', 3 => '#5a4a3a', 4 => '#2b2116', 5 => '#3f6f8f'];
function sw_tr_plakette(int $st, string $text): string {
    return '<span class="glg-lage sw-tr sw-tr-' . $st . '" style="--lg:' . esc_attr(SW_TR_FARBEN[$st] ?? '#777') . '">' . $text . '</span>';
}
const SW_TR_STAEDTE = ['Sturmwind', 'Eisenschmiede', 'Darnassus', 'Die Exodar', 'Orgrimmar', 'Unterstadt', 'Donnerfels', 'Silbermond'];

/** Schalter „trunksucht“ (acore_auth.sw_schalter): aus | beta | an */
function sw_tr_stufe(): string {
    static $s = null;
    if ($s !== null) return $s;
    $db = sw_lg_db();
    if (!$db) return $s = 'aus';
    $r = @mysqli_query($db, 'SELECT stufe FROM ' . sw_lg_n()['auth'] . ".sw_schalter WHERE name = 'trunksucht'");
    $z = $r ? mysqli_fetch_row($r) : null;
    $t = @mysqli_query($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . str_replace('`', "'", sw_lg_n()['char']) . " AND TABLE_NAME = 'sw_bot_sucht'");
    $da = $t ? (int) (mysqli_fetch_row($t)[0] ?? 0) : 0;
    mysqli_close($db);
    return $s = ($z && $da ? (string) $z[0] : 'aus');
}
/** Website (Steckbrief, /lebensglut/): sichtbar ab „beta“ – es betrifft dann schon einen Teil der Bots */
function sw_tr_an(): bool { return sw_tr_stufe() !== 'aus'; }
/** Kurier wie SW-592/SW-632: „an“ immer, „beta“ nur in Entwürfen */
function sw_tr_zeitung(): bool { $s = sw_tr_stufe(); return $s === 'an' || ($s === 'beta' && !empty($GLOBALS['sw_zg_entwurf'])); }

/** Zeile „Krug“ im Steckbrief; '' = nichts zu sagen */
function sw_tr_krug_html($db, int $guid): string {
    if (!sw_tr_an()) return '';
    $n = sw_lg_n();
    $r = sw_lg_rows($db, "SELECT stufe, seit, abende, trocken_seit, heimat FROM {$n['char']}.sw_bot_sucht WHERE guid = $guid")[0] ?? null;
    if (!$r) return '';
    $st = (int) $r['stufe'];
    $seit = (int) $r['seit'] ? ' seit ' . human_time_diff((int) $r['seit'], time()) : '';
    $stadt = SW_TR_STAEDTE[(int) $r['heimat']] ?? '';
    switch ($st) {
        case 1: $t = 'greift abends zu oft zum Krug' . $seit . ((int) $r['abende'] ? ' (' . (int) $r['abende'] . ' Trinkabende)' : ''); break;
        case 2: $t = 'Trinker' . $seit . ' – das Gold geht ins Bier'; break;
        case 3: $t = 'Penner in ' . $stadt . $seit . ' – sitzt herum, bettelt, pöbelt, abends betrunken'; break;
        case 4: $t = 'verschollen' . $seit . ' – der Krug hat gewonnen'; break;
        case 5: $t = 'im Entzug' . $seit . ' – kein Krug, die Glut bleibt niedrig'; break;
        default:
            if (!(int) $r['trocken_seit'] || (int) $r['trocken_seit'] < time() - 30 * DAY_IN_SECONDS) return '';
            $t = 'trocken seit ' . human_time_diff((int) $r['trocken_seit'], time());
    }
    return '<dt>Krug</dt><dd class="sw-tr sw-tr-' . $st . '">' . esc_html($t) . '</dd>';
}

/** Daten für „Am Krug“ auf /lebensglut/ */
function sw_tr_daten($db): array {
    $n = sw_lg_n();
    $ch = $n['char'];
    $d = ['stufen' => array_fill(1, 5, 0), 'staedte' => [], 'leute' => []];
    foreach (sw_lg_rows($db, "SELECT stufe, heimat, COUNT(*) AS n FROM $ch.sw_bot_sucht WHERE stufe BETWEEN 1 AND 5 GROUP BY stufe, heimat") as $r) {
        $st = (int) $r['stufe'];
        $d['stufen'][$st] += (int) $r['n'];
        if ($st <= 3) $d['staedte'][(int) $r['heimat']][$st] = ($d['staedte'][(int) $r['heimat']][$st] ?? 0) + (int) $r['n'];
    }
    $d['trocken'] = (int) (sw_lg_rows($db, "SELECT COUNT(*) AS n FROM $ch.sw_bot_sucht WHERE stufe = 0 AND trocken_seit > UNIX_TIMESTAMP() - 30 * 86400")[0]['n'] ?? 0);
    $d['leute'] = sw_lg_rows($db, "SELECT s.guid, s.stufe, s.seit, s.heimat, c.name, c.class, c.race, c.level FROM $ch.sw_bot_sucht s
        JOIN $ch.characters c ON c.guid = s.guid WHERE s.stufe BETWEEN 1 AND 5 ORDER BY s.stufe DESC, s.seit LIMIT 60");
    return $d;
}

function sw_tr_seite_html(bool $angemeldet): string {
    if (!sw_tr_an()) return '';
    $db = sw_lg_db();
    if (!$db) return '';
    $d = sw_tr_daten($db);
    mysqli_close($db);
    $alle = array_sum($d['stufen']);
    $h = '<section class="glg-sec" id="krug"><h2>Am Krug</h2>';
    if (!$alle && !$d['trocken']) {
        return $h . sw_leer('krug', ['klein' => true]) . '</section>';   // SW-725
    }
    $h .= '<p class="sw-muted">Wem Gold und Hoffnung ausgehen, der sucht Trost im Gasthaus – erst an manchen Abenden, dann an jedem. Wie viele es trifft, hängt am Elend der Heimatstadt: Armut, Lage am Markt und Belagerungen.</p><div class="glg-legende sw-tr-zahlen">';
    // Plaketten wie die Lebenslagen; leere Stufen blass
    foreach (SW_TR_STUFEN as $i => $name) $h .= str_replace('class="glg-lage', 'class="glg-lage' . ($d['stufen'][$i] ? '' : ' sw-tr-leer'), sw_tr_plakette($i, esc_html($name) . ' <b>' . number_format_i18n($d['stufen'][$i]) . '</b>'));
    $h .= str_replace('class="glg-lage', 'class="glg-lage' . ($d['trocken'] ? '' : ' sw-tr-leer'), sw_tr_plakette(0, 'trocken <small>30 Tage</small> <b>' . number_format_i18n($d['trocken']) . '</b>')) . '</div>';
    if ($d['staedte']) {
        ksort($d['staedte']);
        $h .= '<div class="glg-tabelle"><table class="glg-liste"><thead><tr><th>Heimatstadt</th><th>gefährdet</th><th>Trinker</th><th>Penner</th></tr></thead><tbody>';
        foreach ($d['staedte'] as $st => $z) {
            $h .= '<tr><td>' . esc_html(SW_TR_STAEDTE[$st] ?? '?') . '</td><td>' . (int) ($z[1] ?? 0) . '</td><td>' . (int) ($z[2] ?? 0) . '</td><td>' . (int) ($z[3] ?? 0) . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    if ($angemeldet && $d['leute']) {
        $h .= '<h3>Wer es ist</h3><ul class="glg-leute-liste">';
        foreach ($d['leute'] as $p) {
            $st = (int) $p['stufe'];
            $h .= '<li>' . sw_lg_name($p) . ' <small class="sw-muted">' . (int) $p['level'] . '</small> ' . sw_tr_plakette($st, esc_html(SW_TR_STUFEN[$st] ?? ''))
                . ' <small class="sw-muted">' . esc_html(($st === 3 ? 'in ' . (SW_TR_STAEDTE[(int) $p['heimat']] ?? '') . ', ' : '') . 'seit ' . human_time_diff((int) $p['seit'], time())) . '</small></li>';
        }
        $h .= '</ul>';
    }
    return $h . '<p class="sw-muted glg-klein">Eine Spende, die eigene Gilde oder ein Priester in der Nähe helfen, vom Krug zu lassen. Wer auf der Straße versackt, wird irgendwann nicht mehr gesehen.</p></section>';
}

function sw_lg_n(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}
function sw_lg_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}
function sw_lg_rows($db, string $sql): array {
    if (!$db) return [];
    if (function_exists('sw_lm_rows')) return sw_lm_rows($db, $sql);
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}
/** Gibt es die Tabellen schon (Patch 0100 lief mindestens einmal mit Lebensglut an)? */
function sw_lg_da($db): bool {
    static $da = null;
    if ($da !== null) return $da;
    $n = sw_lg_n();
    $r = sw_lg_rows($db, "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . str_replace('`', "'", $n['char']) . " AND TABLE_NAME = 'sw_lg_zustand'");
    return $da = ((int) ($r[0]['c'] ?? 0) > 0);
}
function sw_lg_geld(int $k): string {
    $g = intdiv($k, 10000); $s = intdiv($k % 10000, 100); $c = $k % 100;
    $t = [];
    if ($g) $t[] = number_format_i18n($g) . '<span class="glg-g">g</span>';
    if ($s) $t[] = $s . '<span class="glg-s">s</span>';
    if ($c || !$t) $t[] = $c . '<span class="glg-k">k</span>';
    return '<span class="glg-geld">' . implode(' ', $t) . '</span>';
}
function sw_lg_vor(int $ts): string {
    if ($ts <= 0) return '–';
    return 'vor ' . human_time_diff($ts, time());
}
function sw_lg_lage_html(int $l): string {
    [$name, $farbe] = SW_LG_LAGEN[$l] ?? ['?', '#777'];
    return '<span class="glg-lage glg-lage-' . (int) $l . '" style="--lg:' . esc_attr($farbe) . '">' . esc_html($name) . '</span>';
}
function sw_lg_flamme(int $glut): string {
    $glut = max(0, min(100, $glut));
    $wort = $glut >= 75 ? 'lodert' : ($glut >= 45 ? 'brennt' : ($glut >= 15 ? 'glimmt' : ($glut > 0 ? 'fast erloschen' : 'erloschen')));
    return '<div class="glg-glut" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $glut . '" aria-label="Lebensglut">'
        . '<span class="glg-glut-bar"><span style="width:' . $glut . '%"></span></span><span class="glg-glut-txt"><b>' . $glut . '</b> · ' . esc_html($wort) . '</span></div>';
}
// SW-421 Verlaufskurve: erst ab 3 Tagen (zwei Punkte sind nur ein schräger Strich), Mindestspanne 20 % vom
// größten Wert – sonst wird 45 → 46 auf volle Höhe gestreckt und sieht aus wie ein Absturz.
function sw_lg_spark(array $werte, int $w = 220, int $h = 44, string $titel = ''): string {
    $werte = array_values($werte);
    if (count($werte) < 3) return '';
    $max = max($werte); $min = min($werte);
    $sp = max(1, $max - $min, 0.2 * max(abs($max), abs($min)));
    $mitte = ($max + $min) / 2;
    $pts = [];
    foreach ($werte as $i => $v) $pts[] = round($i * $w / (count($werte) - 1), 1) . ',' . round($h / 2 - ($v - $mitte) * ($h - 6) / $sp, 1);
    $titel = $titel !== '' ? $titel : 'Verlauf der letzten ' . count($werte) . ' Tage';
    return '<svg class="glg-spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr($titel) . '"><title>' . esc_html($titel) . '</title><polyline points="' . implode(' ', $pts) . '"/></svg>';
}
function sw_lg_ereignis_html(array $e, bool $mitName = false, array $namen = []): string {
    $art = SW_LG_ARTEN[$e['art']] ?? $e['art'];
    $txt = (string) $e['text'];
    if ($e['art'] === 'spende' && $e['partner_name'] !== '') $txt = 'bekam ' . wp_strip_all_tags(sw_lg_geld((int) $e['kupfer'])) . ' von ' . $e['partner_name'] . ' (Abenteurer)';
    // SW-415: echte Spieler als Opfer bleiben namenlos
    if ((int) ($e['partner_echt'] ?? 0) && (string) $e['partner_name'] !== '' && in_array($e['art'], ['diebstahl', 'verhaftet'], true)) {
        $txt = str_replace((string) $e['partner_name'], 'einem Abenteurer', $txt);
    }
    $wer = $mitName ? '<b>' . esc_html($namen[(int) $e['guid']] ?? '?') . '</b> ' : '';
    return '<li><time>' . esc_html(wp_date('j. M, H:i', (int) $e['zeit'])) . '</time> <span class="glg-art glg-art-' . esc_attr($e['art']) . '">' . esc_html($art) . '</span> '
        . $wer . esc_html($txt) . '</li>';
}

// ---------------------------------------------------------------- A) Kasten im Steckbrief
function sw_lg_kasten($db, array $c): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('lebensglut') || !$db || !sw_lg_da($db)) return '';
    $g = (int) $c['guid'];
    $n = sw_lg_n();
    $z = sw_lg_rows($db, "SELECT * FROM {$n['char']}.sw_lg_zustand WHERE guid = $g")[0] ?? null;
    if (!$z) return '';
    $gold = array_map(fn($r) => (int) $r['gold'], sw_lg_rows($db, "SELECT gold FROM {$n['char']}.sw_lg_gold WHERE guid = $g AND tag >= CURDATE() - INTERVAL 30 DAY ORDER BY tag"));
    $ev = sw_lg_rows($db, "SELECT * FROM {$n['char']}.sw_lg_ereignis WHERE guid = $g ORDER BY zeit DESC LIMIT 8");
    $ort = function_exists('sw_p_area') ? sw_p_area((int) $z['zone']) : '';
    $lage = (int) $z['lage'];
    $ruf = $lage === 6 ? 'Gesindel – geht nackt' : ($lage === 5 ? 'Landstreicher – trägt Lumpen' . ((int) $z['landstreicher_seit'] ? ', seit ' . human_time_diff((int) $z['landstreicher_seit'], time()) : '') : 'ehrbar');
    // SW-415: gesucht von der Stadtwache (Playerbots 0107) – mit Link zum Steckbrief am Kopfgeldbrett
    $akte = sw_lg_rows($db, "SELECT taten, beute, kopfgeld, arrest_bis, gefasst FROM {$n['char']}.sw_lg_kopfgeld WHERE guid = $g")[0] ?? null;
    $rufHtml = esc_html($ruf);
    if ($akte && (int) $akte['arrest_bis'] > time()) {
        $rufHtml = 'sitzt in der Zelle, frei in etwa ' . esc_html(human_time_diff(time(), (int) $akte['arrest_bis']));
    } elseif ($akte && (int) $akte['taten'] > 0) {
        $rufHtml = esc_html($ruf === 'ehrbar' ? 'gesucht' : $ruf . ', gesucht') . ' – ' . (int) $akte['taten'] . ((int) $akte['taten'] === 1 ? ' Tat' : ' Taten')
            . ((int) $akte['kopfgeld'] ? ', Kopfgeld ' . sw_lg_geld((int) $akte['kopfgeld']) : '')
            . ' <a href="' . esc_url(home_url('/kopfgeld/#diebe')) . '">Steckbrief →</a>';
    } elseif ($akte && (int) $akte['gefasst']) {
        $rufHtml .= ' <small class="sw-muted">(schon ' . (int) $akte['gefasst'] . '× gefasst)</small>';
    }
    $h = '<section class="sw-sb-sec glg-kasten"><h3>Lebensglut</h3><div class="glg-kopf">' . sw_lg_flamme((int) $z['glut'])
        . '<p>' . sw_lg_lage_html($lage) . ' · ' . esc_html((string) $z['tagwerk']) . ($ort !== '' ? ' in ' . esc_html($ort) : '') . '</p></div>'
        . '<dl class="glg-fakten">'
        . '<dt>Letzte Mahlzeit</dt><dd>' . esc_html(sw_lg_vor((int) $z['letzte_mahlzeit'])) . ((int) $z['mahlzeiten'] ? ' (' . (int) $z['mahlzeiten'] . '. seit dem Schlaf)' : '') . '</dd>'
        . '<dt>Letzter Schlaf</dt><dd>' . esc_html(sw_lg_vor((int) $z['letzter_schlaf'])) . ((int) $z['schlaf_ort'] === 1 ? ' im Gasthaus' : ((int) $z['schlaf_ort'] === 2 ? ' draußen' : '')) . '</dd>'
        . '<dt>Gold</dt><dd>' . sw_lg_geld((int) $z['gold']) . sw_lg_spark($gold) . (count($gold) > 2 ? '<small class="sw-muted">' . count($gold) . ' Tage</small>' : '') . '</dd>'
        . '<dt>Schuld beim Kartell</dt><dd>' . ((int) $z['schuld'] ? sw_lg_geld((int) $z['schuld']) : 'keine') . '</dd>'
        . '<dt>Ruf</dt><dd>' . $rufHtml . '</dd>' . sw_tr_krug_html($db, $g) . '</dl>';
    if ($ev) {
        $h .= '<h4>Chronik</h4><ul class="glg-chronik">';
        foreach ($ev as $e) $h .= sw_lg_ereignis_html($e);
        $h .= '</ul>';
    }
    return $h . '<p class="glg-klein"><a href="' . esc_url(home_url('/lebensglut/')) . '">Wie es allen Bewohnern geht →</a></p></section>';
}

// ---------------------------------------------------------------- B) Seite /lebensglut/ (SW-406)
// Aufbau: A Kopfband (auch Gäste) · B Lebenslagen · C Wo es brennt (auch Gäste) · D Glut im Tagesverlauf ·
// E Geldflüsse · F Menschen · G Schicksale und Chronik · H Erklärung. Gezählt werden nur Bots im Spiel (online).
const SW_LG_KAT = [
    'almosen_bekommen' => 'almosen', 'spende' => 'almosen',
    'aufstieg' => 'aufab', 'aus_der_armut' => 'aufab',
    'pfand' => 'pfand', 'pfand_eingeloest' => 'pfand', 'pfand_verfallen' => 'pfand', 'gepfaendet' => 'pfand',
    'landstreicher' => 'strasse', 'gluecksfund' => 'glueck',
    'diebstahl' => 'krimi', 'bestohlen' => 'krimi', 'wegezoll' => 'krimi', 'ueberfallen' => 'krimi', 'gefasst' => 'krimi',
    'verhaftet' => 'krimi', 'gesindel' => 'krimi', 'kein_gesindel' => 'krimi', 'gildenhilfe' => 'aufab', 'wirtshausduell' => 'krimi', 'wuerfel_gewinn' => 'glueck',
    'trunk_gefaehrdet' => 'krug', 'trunk_trinker' => 'krug', 'trunk_penner' => 'krug', 'trunk_ende' => 'krug',
    'trunk_entzug' => 'krug', 'trunk_trocken' => 'krug', 'trunk_gefangen' => 'krug',
];
const SW_LG_KAT_NAMEN = ['alle' => 'Alle', 'almosen' => 'Almosen', 'aufab' => 'Auf und Ab', 'pfand' => 'Pfand', 'strasse' => 'Straße', 'krimi' => 'Diebe & Wache', 'glueck' => 'Glück', 'krug' => 'Am Krug'];
// Brüche in den Verläufen (Tag => Marke). Der erste Tag mit Stundenstand gilt immer als „Lebensglut“.
const SW_LG_MARKEN = [];
// Kontinente der Weltkarte (/karte/?ort=)
const SW_LG_KARTE_MAPS = [0, 1, 530, 571];
// Geldposten: [Name, Quellen (art), Einnahme?] – Almosen nur aus sw_bot_essen (sw_lg_tag zählt sie ein zweites Mal)
const SW_LG_POSTEN = [
    ['Essen & Trinken', ['kauf_essen', 'kauf_trinken', 'ah_essen'], false],
    ['Zimmer im Gasthaus', ['zimmer'], false],
    ['Krüge im Gasthaus', ['gasthaus_krug'], false],
    ['Würfel beim Wirt', ['gasthaus_wuerfel'], false],
    ['Tilgung beim Kartell', ['tilgung', 'schuldarbeit'], false],
    ['Kredit vom Kartell', ['kredit'], true],
    ['Almosen', ['almosen'], true],
    ['Gelegenheitsarbeit', ['gelegenheitsarbeit'], true],
    ['Grauzeug verkauft', ['grauzeug'], true],
    ['Pfand beim Goblin', ['pfand'], true],
    ['Glücksfunde', ['gluecksfund'], true],
];

function sw_lg_one($db, string $sql): ?array {
    return sw_lg_rows($db, $sql)[0] ?? null;
}

/** Ort als Link auf die Weltkarte (Mitte der bekannten Bot-Positionen in der Zone), sonst Text */
function sw_lg_ort(int $zone, array $zonen = []): string {
    $name = $zone > 0 && function_exists('sw_p_area') ? sw_p_area($zone) : '';
    if ($name === '') return '';
    $z = $zonen[$zone] ?? null;
    if (!$z || !in_array((int) $z['map'], SW_LG_KARTE_MAPS, true)) return '<span class="glg-ort">' . esc_html($name) . '</span>';
    $ort = (int) $z['map'] . ',' . round((float) $z['x'], 1) . ',' . round((float) $z['y'], 1) . ',' . mb_substr(str_replace(['<', '>', '"'], '', $name), 0, 60);
    return '<a class="glg-ort" href="' . esc_url(home_url('/karte/?ort=' . rawurlencode($ort))) . '" title="Auf der Weltkarte zeigen">' . esc_html($name) . '</a>';
}

/** Pfeil zum Vergleichswert; $hochGut = steigend ist gut */
function sw_lg_delta(?float $jetzt, ?float $vorher, ?bool $hochGut = true, string $einheit = '', string $titel = ''): string {
    if ($jetzt === null || $vorher === null) return '';
    $d = $jetzt - $vorher;
    if (abs($d) < 0.5) return '<span class="glg-d glg-d-gleich" title="wie gestern">±0</span>';
    $klasse = $hochGut === null ? 'glg-d-neutral' : ((($d > 0) === $hochGut) ? 'glg-d-gut' : 'glg-d-schlecht');
    $z = abs($d) >= 100 ? number_format_i18n(abs($d)) : (string) round(abs($d), abs($d) < 10 && floor($d) != $d ? 1 : 0);
    return '<span class="glg-d ' . $klasse . '" title="' . esc_attr($titel !== '' ? $titel : 'gegenüber gestern um diese Zeit') . '">' . ($d > 0 ? '▲' : '▼') . ' ' . esc_html($z . $einheit) . '</span>';
}

function sw_lg_daten(): ?array {
    $c = get_transient('sw_lg_seite2');
    if (is_array($c)) return $c;
    $db = sw_lg_db();
    if (!$db || !sw_lg_da($db)) return null;
    $n = sw_lg_n();
    $ch = $n['char'];
    $wach = "JOIN $ch.characters c ON c.guid = z.guid WHERE c.online = 1";
    $d = ['zeit' => time(), 'lagen' => array_fill(0, 7, 0), 'wach' => 0, 'glut' => null, 'bettler' => 0];
    // jetzt: Bots im Spiel
    $gs = 0.0;
    foreach (sw_lg_rows($db, "SELECT z.lage, COUNT(*) AS n, SUM(z.glut) AS g, SUM(z.tagwerk = 'bettelt') AS b FROM $ch.sw_lg_zustand z $wach GROUP BY z.lage") as $r) {
        $l = min(6, (int) $r['lage']);
        $d['lagen'][$l] += (int) $r['n'];
        $d['wach'] += (int) $r['n'];
        $d['bettler'] += (int) $r['b'];
        $gs += (float) $r['g'];
    }
    if ($d['wach']) $d['glut'] = $gs / $d['wach'];
    $d['strasse_alle'] = (int) (sw_lg_one($db, "SELECT COUNT(*) AS n FROM $ch.sw_lg_zustand WHERE lage = 5")['n'] ?? 0);
    $d['baender'] = sw_lg_rows($db, "SELECT c.level DIV 5 * 5 AS band, z.lage, COUNT(*) AS n FROM $ch.sw_lg_zustand z $wach GROUP BY band, z.lage ORDER BY band");
    // je Lage bis 50 Bots (die Namen sehen nur Angemeldete)
    $d['leute'] = sw_lg_rows($db, "SELECT * FROM (SELECT c.guid, c.name, c.class, c.race, c.level, z.lage, z.gold, z.schuld, z.zone, z.tagwerk,
        ROW_NUMBER() OVER (PARTITION BY z.lage ORDER BY c.level DESC, c.name) AS rn FROM $ch.sw_lg_zustand z $wach) t WHERE rn <= 50");
    // Verläufe
    $d['tage'] = sw_lg_rows($db, "SELECT FROM_UNIXTIME(stunde, '%Y-%m-%d') AS tag, AVG(bots) AS bots, AVG(glut) AS glut, AVG(l0) l0, AVG(l1) l1, AVG(l2) l2,
        AVG(l3) l3, AVG(l4) l4, AVG(l5) l5, AVG(l6) l6, MAX(bettler) AS bettler FROM $ch.sw_lg_verlauf
        WHERE stunde >= UNIX_TIMESTAMP(CURDATE() - INTERVAL 13 DAY) GROUP BY tag ORDER BY tag");
    $d['erste_stunde'] = (int) (sw_lg_one($db, "SELECT MIN(stunde) AS s FROM $ch.sw_lg_verlauf")['s'] ?? 0);
    // gestern um diese Zeit (höchstens 90 Minuten daneben)
    $d['gestern'] = sw_lg_one($db, "SELECT * FROM $ch.sw_lg_verlauf WHERE stunde BETWEEN UNIX_TIMESTAMP() - 86400 - 5400 AND UNIX_TIMESTAMP() - 86400 + 5400
        ORDER BY ABS(CAST(stunde AS SIGNED) - (UNIX_TIMESTAMP() - 86400)) LIMIT 1");
    $d['stunden'] = sw_lg_rows($db, "SELECT HOUR(FROM_UNIXTIME(stunde)) AS h,
        AVG(CASE WHEN stunde >= UNIX_TIMESTAMP(CURDATE()) THEN glut END) AS heute,
        AVG(CASE WHEN stunde < UNIX_TIMESTAMP(CURDATE()) THEN glut END) AS schnitt,
        AVG(CASE WHEN stunde >= UNIX_TIMESTAMP(CURDATE()) THEN bots END) AS bots
        FROM $ch.sw_lg_verlauf WHERE stunde >= UNIX_TIMESTAMP(CURDATE() - INTERVAL 7 DAY) GROUP BY h ORDER BY h");
    // Geld
    $d['essen'] = sw_lg_rows($db, "SELECT tag, art, anzahl, kupfer FROM $ch.sw_bot_essen WHERE tag >= CURDATE() - INTERVAL 13 DAY
        AND art IN ('kauf_essen','kauf_trinken','ah_essen','zimmer','gasthaus_krug','gasthaus_wuerfel','kredit','tilgung','almosen','rast_ohne_essen','rast_ohne_trinken','pleite')");
    $d['lg'] = sw_lg_rows($db, "SELECT tag, art, anzahl, kupfer FROM $ch.sw_lg_tag WHERE tag >= CURDATE() - INTERVAL 13 DAY AND art <> 'almosen'");
    $d['schuld'] = sw_lg_one($db, "SELECT COUNT(*) AS n, COALESCE(SUM(schuld),0) AS s FROM $ch.sw_bot_kredit WHERE schuld > 0") ?? ['n' => 0, 's' => 0];
    $d['almosen'] = sw_lg_rows($db, "SELECT DATE(FROM_UNIXTIME(zeit)) AS tag, SUM(kupfer) AS k, COUNT(*) AS n, COUNT(DISTINCT partner) AS sp,
        COUNT(DISTINCT CASE WHEN partner_echt THEN partner END) AS echt FROM $ch.sw_lg_ereignis
        WHERE art IN ('almosen_bekommen','spende') AND zeit >= UNIX_TIMESTAMP(CURDATE() - INTERVAL 13 DAY) GROUP BY tag ORDER BY tag");
    $d['almosen_gestern'] = (int) (sw_lg_one($db, "SELECT COALESCE(SUM(kupfer),0) AS k FROM $ch.sw_lg_ereignis WHERE art IN ('almosen_bekommen','spende')
        AND zeit >= UNIX_TIMESTAMP(CURDATE() - INTERVAL 1 DAY) AND zeit <= UNIX_TIMESTAMP() - 86400")['k'] ?? 0);
    // Orte
    $zonen = [];
    foreach (sw_lg_rows($db, "SELECT zone, map, AVG(x) AS x, AVG(y) AS y, COUNT(*) AS n FROM $ch.sw_lg_zustand WHERE zone > 0 GROUP BY zone, map") as $r) {
        if (!isset($zonen[(int) $r['zone']]) || (int) $r['n'] > (int) $zonen[(int) $r['zone']]['n']) $zonen[(int) $r['zone']] = $r;
    }
    $d['zonen'] = $zonen;
    $d['orte'] = sw_lg_rows($db, "SELECT z.zone, COUNT(*) AS n, SUM(z.tagwerk = 'bettelt') AS bettler, SUM(z.lage = 5) AS land, SUM(z.lage >= 3) AS arm
        FROM $ch.sw_lg_zustand z $wach AND z.zone > 0 GROUP BY z.zone HAVING bettler + land + arm > 0 ORDER BY bettler * 3 + land * 2 + arm DESC LIMIT 10");
    $d['lager'] = sw_lg_rows($db, "SELECT map, zone, ROUND(x / 40) AS gx, ROUND(y / 40) AS gy, AVG(x) AS x, AVG(y) AS y, COUNT(*) AS n
        FROM $ch.sw_lg_zustand WHERE lage = 5 AND tagwerk = 'am Lagerfeuer' AND ts >= UNIX_TIMESTAMP() - 3600 GROUP BY map, zone, gx, gy ORDER BY n DESC LIMIT 8");
    $d['lager_zuletzt'] = sw_lg_one($db, "SELECT zone, map, x, y, ts FROM $ch.sw_lg_zustand WHERE tagwerk = 'am Lagerfeuer' ORDER BY ts DESC LIMIT 1");
    // Menschen
    $d['spender'] = sw_lg_rows($db, "SELECT e.partner AS guid, MAX(e.partner_name) AS name, MAX(e.partner_echt) AS echt, SUM(e.kupfer) AS kupfer, COUNT(*) AS n,
        c.class, c.race, c.level FROM $ch.sw_lg_ereignis e LEFT JOIN $ch.characters c ON c.guid = e.partner
        WHERE e.art IN ('almosen_bekommen','spende') AND e.zeit >= UNIX_TIMESTAMP() - 30*86400 AND e.partner > 0
        GROUP BY e.partner, c.class, c.race, c.level ORDER BY kupfer DESC LIMIT 10");
    // Reich für die Stufe: Gold geteilt durch den Median der Stufe (mindestens 10 Bots und 1 Silber Median)
    $je = [];
    $alle = sw_lg_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, z.gold, z.zone FROM $ch.sw_lg_zustand z JOIN $ch.characters c ON c.guid = z.guid");
    foreach ($alle as $r) $je[(int) $r['level']][] = (int) $r['gold'];
    $median = [];
    foreach ($je as $lv => $g) {
        if (count($g) < 10) continue;
        sort($g);
        $m = $g[intdiv(count($g), 2)];
        if ($m >= 100) $median[$lv] = $m;
    }
    $reich = [];
    foreach ($alle as $r) {
        $m = $median[(int) $r['level']] ?? 0;
        if ($m) $reich[] = $r + ['faktor' => (int) $r['gold'] / $m, 'median' => $m];
    }
    usort($reich, fn($a, $b) => $b['faktor'] <=> $a['faktor']);
    $d['reich'] = array_slice($reich, 0, 10);
    unset($alle, $reich, $je);
    $d['kreide'] = sw_lg_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, z.gold, z.schuld, z.lage, z.zone, z.pleite_seit FROM $ch.sw_lg_zustand z
        JOIN $ch.characters c ON c.guid = z.guid WHERE z.lage >= 3 ORDER BY z.schuld DESC, z.pleite_seit LIMIT 10");
    $d['strasse'] = sw_lg_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, z.landstreicher_seit, z.zone FROM $ch.sw_lg_zustand z JOIN $ch.characters c ON c.guid = z.guid
        WHERE z.lage = 5 AND z.landstreicher_seit > 0 ORDER BY z.landstreicher_seit LIMIT 6");
    // Ereignisse (Almosen nur einmal: „bekommen“ trägt Geber und Nehmer)
    $d['ev'] = sw_lg_rows($db, "SELECT e.id, e.zeit, e.guid, e.art, e.kupfer, e.partner, e.partner_name, e.partner_echt, e.zone, e.text,
        c.name, c.class, c.race, c.level, p.name AS p_name, p.class AS p_class, p.race AS p_race, p.level AS p_level
        FROM $ch.sw_lg_ereignis e JOIN $ch.characters c ON c.guid = e.guid LEFT JOIN $ch.characters p ON e.partner > 0 AND p.guid = e.partner
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE e.art <> 'almosen_gegeben' AND (e.art <> 'bestohlen' OR UPPER(a.username) LIKE 'RNDBOT%') ORDER BY e.id DESC LIMIT 200");
    mysqli_close($db);
    // Ohne Bewohner im Spiel (Neustart, Ausfall) nur kurz halten – sonst zeigt die Seite 10 min lang „0“
    set_transient('sw_lg_seite2', $d, $d['wach'] ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS);
    return $d;
}

/** Tagesreihen aus sw_bot_essen + sw_lg_tag: [tag => [art => [anzahl, kupfer]]] */
function sw_lg_reihen(array $d): array {
    $t = [];
    foreach (array_merge($d['essen'] ?? [], $d['lg'] ?? []) as $r) {
        $t[$r['tag']][$r['art']][0] = ($t[$r['tag']][$r['art']][0] ?? 0) + (int) $r['anzahl'];
        $t[$r['tag']][$r['art']][1] = ($t[$r['tag']][$r['art']][1] ?? 0) + (int) $r['kupfer'];
    }
    ksort($t);
    return $t;
}

/** Marken je Tag: erster Messtag + SW_LG_MARKEN */
function sw_lg_marken(array $d): array {
    $m = SW_LG_MARKEN;
    if (!empty($d['erste_stunde'])) $m[wp_date('Y-m-d', (int) $d['erste_stunde'])] = 'Lebensglut beginnt';
    return $m;
}

function sw_lg_lagen_balken(array $r, bool $text = false): string {
    $sum = 0;
    for ($i = 0; $i <= 6; $i++) $sum += (float) ($r['l' . $i] ?? 0);
    if ($sum <= 0) return '';
    $h = '<div class="glg-stapel">';
    for ($i = 0; $i <= 6; $i++) {
        $v = (float) ($r['l' . $i] ?? 0);
        if ($v <= 0) continue;
        [$name, $farbe] = SW_LG_LAGEN[$i];
        $p = round($v * 100 / $sum, 1);
        $h .= '<span class="glg-l' . $i . '" style="flex:' . $p . ';--lg:' . $farbe . '" title="' . esc_attr($name . ': ' . number_format_i18n(round($v)) . ' (' . $p . ' %)') . '">'
            . ($text && $p >= 9 ? esc_html(round($p) . ' %') : '') . '</span>';
    }
    return $h . '</div>';
}

function sw_lg_name($r, string $pre = ''): string {
    $r = ['name' => $r[$pre . 'name'] ?? '', 'class' => $r[$pre . 'class'] ?? null, 'race' => $r[$pre . 'race'] ?? 0, 'level' => $r[$pre . 'level'] ?? 0];
    if ((string) $r['name'] === '') return '';
    if (function_exists('sw_p_char_link') && $r['class'] !== null) return sw_p_char_link($r, false);
    return '<b>' . esc_html((string) $r['name']) . '</b>';
}

function sw_lg_kachel(string $id, string $ico, string $wert, string $text, string $delta = '', array $spark = []): string {
    return '<a class="glg-kachel" href="#' . esc_attr($id) . '"><img src="' . esc_url(home_url('/zam/images/wow/icons/medium/' . $ico . '.jpg')) . '" alt="" width="32" height="32" loading="lazy">'
        . '<b>' . $wert . '</b>' . $delta . '<span>' . esc_html($text) . '</span>' . sw_lg_spark($spark, 160, 28) . '</a>';
}

/** Ereignis als Satz mit Links */
function sw_lg_satz(array $e, array $zonen): string {
    $wer = sw_lg_name($e);
    $geld = sw_lg_geld((int) $e['kupfer']);
    $partner = ((string) ($e['p_name'] ?? '') !== '' ? sw_lg_name($e, 'p_') : esc_html((string) $e['partner_name'])) . ((int) $e['partner_echt'] ? ' <small class="glg-echt">Abenteurer</small>' : '');
    switch ($e['art']) {
        case 'almosen_bekommen':
        case 'spende':
            $s = $partner . ' gab ' . $wer . ' ' . $geld;
            break;
        case 'aufstieg':
            $s = $wer . ' ' . esc_html(str_replace('steigt auf:', 'steigt auf –', (string) $e['text']));
            break;
        default:
            $text = (string) $e['text'];
            // SW-415: echte Spieler als Opfer bleiben namenlos (wer einen Dieb stellt, darf genannt werden)
            if ((int) $e['partner_echt'] && (string) $e['partner_name'] !== '' && in_array($e['art'], ['diebstahl', 'verhaftet'], true)) {
                $text = str_replace((string) $e['partner_name'], 'einem Abenteurer', $text);
            }
            $s = $wer . ' ' . esc_html($text);
    }
    $ort = sw_lg_ort((int) $e['zone'], $zonen);
    return $s . ($ort !== '' ? ' <span class="glg-in">in ' . $ort . '</span>' : '');
}

/** Schicksale: Wendepunkte einer Person in den letzten 24 Stunden als eine Zeile */
function sw_lg_schicksale(array $d): array {
    $grenze = (int) $d['zeit'] - DAY_IN_SECONDS;
    $p = [];
    foreach ($d['ev'] as $e) {
        if ((int) $e['zeit'] < $grenze) continue;
        $p[(int) $e['guid']][] = $e;
    }
    $out = [];
    foreach ($p as $evs) {
        $arten = array_column($evs, 'art');
        $wende = array_intersect($arten, ['aufstieg', 'aus_der_armut', 'landstreicher', 'gepfaendet', 'pfand_verfallen', 'trunk_penner', 'trunk_ende', 'trunk_trocken']);
        if (!$wende) continue;
        $e0 = $evs[0];
        $teile = [];
        $chrono = array_reverse($evs);
        $gaben = array_filter($chrono, fn($e) => in_array($e['art'], ['almosen_bekommen', 'spende'], true));
        foreach ($chrono as $e) {
            switch ($e['art']) {
                case 'landstreicher': $teile[] = 'landete auf der Straße'; break;
                case 'gepfaendet': $teile[] = 'wurde vom Kartell gepfändet'; break;
                case 'pfand': $teile[] = 'versetzte etwas beim Goblin'; break;
                case 'pfand_verfallen': $teile[] = 'verlor ein Pfand an das Kartell'; break;
                case 'gluecksfund': $teile[] = 'fand ' . sw_lg_geld((int) $e['kupfer']) . ' am Wegesrand'; break;
                // SW-634 Trunksucht
                case 'trunk_trinker': $teile[] = 'verfiel dem Krug'; break;
                case 'trunk_penner': $teile[] = 'vertrank alles und lebt jetzt auf der Straße'; break;
                case 'trunk_ende': $teile[] = 'wurde nicht mehr gesehen – der Krug hat gewonnen'; break;
                case 'trunk_entzug': $teile[] = 'will vom Krug lassen'; break;
                case 'trunk_trocken': $teile[] = 'ist trocken geworden'; break;
            }
        }
        if ($gaben) {
            $sum = array_sum(array_map(fn($e) => (int) $e['kupfer'], $gaben));
            $namen = array_unique(array_map(fn($e) => (string) ($e['p_name'] ?: $e['partner_name']), $gaben));
            $teile[] = 'bekam ' . sw_lg_geld($sum) . ' von ' . esc_html(count($namen) > 2 ? count($namen) . ' Spendern' : implode(' und ', $namen));
        }
        if (in_array('aus_der_armut', $arten, true)) $teile[] = 'hat sich von der Straße hochgearbeitet';
        elseif (in_array('aufstieg', $arten, true)) {
            $auf = array_values(array_filter($evs, fn($e) => $e['art'] === 'aufstieg'))[0];
            $teile[] = 'steht wieder auf eigenen Beinen (' . esc_html(trim(str_replace('steigt auf:', '', (string) $auf['text']))) . ')';
        }
        if (!$teile) continue;
        $letzte = array_pop($teile);
        $satz = sw_lg_name($e0) . ' <small class="sw-muted">Stufe ' . (int) $e0['level'] . '</small> ' . ($teile ? implode(', ', $teile) . ' und ' : '') . $letzte . '.';
        $ort = sw_lg_ort((int) $e0['zone'], $d['zonen']);
        $out[] = ['zeit' => (int) $e0['zeit'], 'html' => $satz . ($ort !== '' ? ' <span class="glg-in">' . $ort . '</span>' : '')];
        if (count($out) >= 6) break;
    }
    return $out;
}

/** Liniendiagramm Glut nach Uhrzeit: heute gegen Ø der Vortage, blasse Säulen = Bots im Spiel heute */
function sw_lg_tageskurve(array $stunden): string {
    $W = 640; $H = 170; $L = 30; $B = 20; $iw = $W - $L - 6; $ih = $H - $B - 8;
    $x = fn($h) => round($L + $h * $iw / 23, 1);
    $y = fn($v) => round(8 + $ih - max(0, min(100, $v)) * $ih / 100, 1);
    $maxBots = max(1, ...array_map(fn($s) => (float) $s['bots'], $stunden ?: [['bots' => 1]]));
    $s = '<svg class="glg-kurve" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Glut nach Uhrzeit">';
    foreach ([0, 25, 50, 75, 100] as $v) $s .= '<line class="glg-gitter" x1="' . $L . '" x2="' . ($W - 6) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/><text class="glg-ax" x="' . ($L - 5) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . $v . '</text>';
    for ($h = 0; $h < 24; $h += 3) $s .= '<text class="glg-ax" x="' . $x($h) . '" y="' . ($H - 4) . '" text-anchor="middle">' . $h . ' Uhr</text>';
    foreach ($stunden as $r) {
        if ($r['bots'] === null) continue;
        $bh = (float) $r['bots'] * $ih / $maxBots * 0.9;
        $s .= '<rect class="glg-bots" x="' . ($x((int) $r['h']) - 6) . '" y="' . round(8 + $ih - $bh, 1) . '" width="12" height="' . round($bh, 1) . '"><title>' . (int) $r['h'] . ' Uhr: ' . number_format_i18n(round((float) $r['bots'])) . ' Bots im Spiel</title></rect>';
    }
    foreach (['schnitt' => 'glg-linie-schnitt', 'heute' => 'glg-linie-heute'] as $k => $cls) {
        $pts = [];
        foreach ($stunden as $r) if ($r[$k] !== null) $pts[] = $x((int) $r['h']) . ',' . $y((float) $r[$k]);
        if (count($pts) >= 2) $s .= '<polyline class="' . $cls . '" points="' . implode(' ', $pts) . '"/>';
        foreach ($stunden as $r) if ($r[$k] !== null) $s .= '<circle class="' . $cls . '" cx="' . $x((int) $r['h']) . '" cy="' . $y((float) $r[$k]) . '" r="3"><title>' . (int) $r['h'] . ' Uhr ' . ($k === 'heute' ? 'heute' : 'Ø Vortage') . ': Glut ' . round((float) $r[$k]) . '</title></circle>';
    }
    return $s . '</svg>';
}

function sw_lg_seite_html(array $d, bool $angemeldet = true): string {
    $reihen = sw_lg_reihen($d);
    $marken = sw_lg_marken($d);
    $zonen = $d['zonen'];
    $wach = max(1, (int) $d['wach']);
    $tage = [];
    foreach ($d['tage'] as $t) $tage[$t['tag']] = $t;
    $not = fn($r) => (($s = array_sum(array_map(fn($i) => (float) ($r['l' . $i] ?? 0), range(0, 6)))) > 0) ? ((float) $r['l3'] + (float) $r['l4'] + (float) $r['l5'] + (float) $r['l6']) * 100 / $s : null;
    $notJetzt = ($d['lagen'][3] + $d['lagen'][4] + $d['lagen'][5] + $d['lagen'][6]) * 100 / $wach;
    $g = $d['gestern'];
    $almosen = [];
    foreach ($d['almosen'] as $a) $almosen[$a['tag']] = $a;
    $heuteTag = wp_date('Y-m-d', (int) $d['zeit']);
    $aHeute = $almosen[$heuteTag] ?? ['k' => 0, 'n' => 0, 'sp' => 0, 'echt' => 0];
    $lager = array_sum(array_map(fn($l) => (int) $l['n'], $d['lager']));

    $h = '<div class="glg">';
    if (!(int) $d['wach']) $h .= '<p class="sw-notice">Gerade ist kein Bewohner im Spiel – vermutlich startet der Server neu. Die Zahlen für „jetzt“ füllen sich in ein paar Minuten.</p>';

    // A Kopfband
    $h .= '<nav class="glg-kacheln" aria-label="Lage der Welt">'
        . sw_lg_kachel('lagen', 'inv_misc_groupneedmore', number_format_i18n((int) $d['wach']), 'Bewohner wach im Spiel', sw_lg_delta((float) $d['wach'], $g ? (float) $g['bots'] : null), array_map(fn($t) => (float) $t['bots'], $d['tage']))
        . sw_lg_kachel('tagesverlauf', 'spell_fire_fire', $d['glut'] !== null ? (string) round($d['glut']) : '–', 'Glut im Schnitt (0–100)', sw_lg_delta($d['glut'], $g ? (float) $g['glut'] : null), array_map(fn($t) => (float) $t['glut'], $d['tage']))
        . sw_lg_kachel('lagen', 'inv_misc_coin_17', (int) $d['wach'] ? number_format_i18n($notJetzt, 1) . ' %' : '–', 'in Not: pleite, verschuldet, auf der Straße', sw_lg_delta($notJetzt, $g ? $not($g) : null, false, ' %'), array_map($not, $d['tage']))
        . sw_lg_kachel('orte', 'inv_chest_cloth_05', number_format_i18n((int) $d['strasse_alle']), 'Landstreicher' . ($lager ? ', ' . $lager . ' am Lagerfeuer' : ''), sw_lg_delta((float) $d['lagen'][5], $g ? (float) $g['l5'] : null, false), array_map(fn($t) => (float) $t['l5'], $d['tage']))
        . sw_lg_kachel($angemeldet ? 'menschen' : 'orte', 'spell_holy_heal', sw_lg_geld((int) $aHeute['k']), 'Almosen heute' . ((int) $aHeute['sp'] ? ' von ' . (int) $aHeute['sp'] . ' Spendern' . ((int) $aHeute['echt'] ? ', ' . (int) $aHeute['echt'] . ' Abenteurer' : '') : ''), ((int) $d['almosen_gestern'] > 0 ? sw_lg_delta((float) $aHeute['k'] * 100 / (int) $d['almosen_gestern'], 100.0, true, ' %') : ''), array_map(fn($a) => (float) $a['k'], array_values($almosen)));
    $h .= sw_lg_deine_glut();
    $h .= '</nav>';
    $h .= '<p class="sw-lead glg-lead">Wie es den Bewohnern Azeroths geht: Die Lebensglut sinkt mit jedem Kampf, jeder Quest und jedem Weg. Essen facht sie an, der Schlaf im Gasthaus entzündet sie neu. Wem Gold und Glut ausgehen, der bettelt, versetzt sein Hab und Gut beim Goblin – oder landet in Lumpen auf der Straße.</p>';

    // B Lebenslagen
    if ($angemeldet) {
        $h .= '<section class="glg-sec" id="lagen"><h2>Lebenslagen</h2><p class="sw-muted">' . number_format_i18n((int) $d['wach']) . ' Bewohner gerade im Spiel. Ein Klick auf eine Lage zeigt, wer dazugehört.</p>';
        $r = [];
        foreach ($d['lagen'] as $i => $v) $r['l' . $i] = $v;
        $h .= sw_lg_lagen_balken($r, true) . '<div class="glg-legende" role="group" aria-label="Lagen">';
        foreach (SW_LG_LAGEN as $i => [$name, $farbe]) {
            $v = (int) $d['lagen'][$i];
            $h .= '<button type="button" class="glg-lage glg-lage-' . $i . '" style="--lg:' . esc_attr($farbe) . '" data-lage="' . $i . '" aria-expanded="false"' . ($v ? '' : ' disabled') . '>'
                . esc_html($name) . ' <b>' . number_format_i18n($v) . '</b> <small>' . number_format_i18n($v * 100 / $wach, 1) . ' %</small></button>';
        }
        $h .= '</div>';
        $leute = [];
        foreach ($d['leute'] as $p) $leute[(int) $p['lage']][] = $p;
        foreach ($leute as $i => $ps) {
            $h .= '<div class="glg-leute" data-lage="' . (int) $i . '" hidden><ul>';
            foreach ($ps as $p) $h .= '<li>' . sw_lg_name($p) . ' <small class="sw-muted">' . (int) $p['level'] . '</small> <span class="glg-tw">' . esc_html((string) $p['tagwerk']) . ($p['zone'] ? ' · ' . sw_lg_ort((int) $p['zone'], $zonen) : '') . '</span> ' . ((int) $p['schuld'] ? '<span class="glg-schuld">Schuld ' . sw_lg_geld((int) $p['schuld']) . '</span>' : sw_lg_geld((int) $p['gold'])) . '</li>';
            $h .= '</ul>' . ((int) $d['lagen'][$i] > count($ps) ? '<p class="sw-muted glg-klein">Die 50 mit der höchsten Stufe von ' . number_format_i18n((int) $d['lagen'][$i]) . '.</p>' : '') . '</div>';
        }
        // nach Stufen
        $baender = [];
        foreach ($d['baender'] as $b) $baender[(int) $b['band']]['l' . (int) $b['lage']] = ($baender[(int) $b['band']]['l' . (int) $b['lage']] ?? 0) + (int) $b['n'];
        $baender = array_filter($baender, fn($b) => array_sum($b) >= 10);
        if (count($baender) > 1) {
            $h .= '<h3>Nach Stufe</h3><div class="glg-baender">';
            foreach ($baender as $band => $b) $h .= '<div class="glg-band"><span>Stufe ' . max(1, $band) . '–' . ($band + 4) . ' <small class="sw-muted">' . number_format_i18n(array_sum($b)) . '</small></span>' . sw_lg_lagen_balken($b, true) . '</div>';
            $h .= '</div>';
        }
        if (count($d['tage']) > 1) {
            $h .= '<h3>Die letzten 14 Tage</h3><div class="glg-tage">';
            foreach ($d['tage'] as $t) $h .= '<div class="glg-tag' . (isset($marken[$t['tag']]) ? ' glg-marke' : '') . '" title="' . esc_attr(wp_date('j. M', strtotime($t['tag'])) . (isset($marken[$t['tag']]) ? ' – ' . $marken[$t['tag']] : '')) . '">' . sw_lg_lagen_balken($t) . '<small>' . esc_html(wp_date('j.n.', strtotime($t['tag']))) . '</small></div>';
            $h .= '</div>';
        } else {
            $h .= '<p class="sw-muted glg-klein">Der Verlauf über die Tage erscheint ab dem zweiten Messtag' . ($d['erste_stunde'] ? ' (gemessen seit ' . esc_html(wp_date('j. F, G \U\h\r', (int) $d['erste_stunde'])) . ')' : '') . '.</p>';
        }
        $h .= '</section>';
    }

    // C Wo es brennt
    $h .= '<section class="glg-sec glg-zwei" id="orte"><div><h2>Wo es brennt</h2>';
    if ($d['orte']) {
        $h .= '<div class="glg-tabelle"><table class="glg-liste"><thead><tr><th>Ort</th><th title="Bots im Spiel, die dort gerade betteln">Bettler</th><th title="Landstreicher in Lumpen">Lumpen</th><th title="pleite, verschuldet oder auf der Straße – von allen dort im Spiel">in Not</th></tr></thead><tbody>';
        foreach ($d['orte'] as $o) $h .= '<tr><td>' . sw_lg_ort((int) $o['zone'], $zonen) . '</td><td>' . (int) $o['bettler'] . '</td><td>' . (int) $o['land'] . '</td><td>' . (int) $o['arm'] . ' <small class="sw-muted">von ' . (int) $o['n'] . '</small></td></tr>';
        $h .= '</tbody></table></div><p class="sw-muted glg-klein">Ein Klick auf den Ort öffnet die Weltkarte; die Lagerfeuer stehen dort als eigene Ebene.</p>';
    } else {
        $h .= sw_leer('lebensglut', ['klein' => true]);   // SW-725
    }
    $h .= '</div><div><h2>Landstreicher-Lager</h2>';
    if ($d['lager']) {
        $h .= '<ul class="glg-lager">';
        foreach ($d['lager'] as $l) $h .= '<li><span class="glg-feuer" aria-hidden="true"></span><b>' . (int) $l['n'] . '</b> am Lagerfeuer · ' . sw_lg_ort((int) $l['zone'], [(int) $l['zone'] => $l]) . '</li>';
        $h .= '</ul>';
    } else {
        $z = $d['lager_zuletzt'];
        $h .= '<p class="sw-muted">Gerade sitzt niemand am Lagerfeuer.' . ($z ? ' Zuletzt ' . esc_html(sw_lg_vor((int) $z['ts'])) . ' in ' . sw_lg_ort((int) $z['zone'], [(int) $z['zone'] => $z]) . '.' : '') . '</p>';
    }
    $h .= '<p class="sw-muted glg-klein">Landstreicher tragen Lumpen und schlafen draußen; wer ganz unten ist, hat nicht einmal mehr die.</p></div></section>';
    $h .= sw_tr_seite_html($angemeldet);  // SW-634

    if (!$angemeldet) {
        return $h . '<p class="sw-notice">Wer bettelt, wer spendet, wer auf der Straße landet – Namen, Ranglisten und die Chronik sehen angemeldete Abenteurer. <a href="' . esc_url(wp_login_url(home_url('/lebensglut/'))) . '">Anmelden</a></p></div>';
    }

    // D Glut im Tagesverlauf
    $h .= '<section class="glg-sec" id="tagesverlauf"><h2>Glut im Tagesverlauf</h2>';
    $punkte = count(array_filter($d['stunden'], fn($s) => $s['heute'] !== null || $s['schnitt'] !== null));
    if ($punkte >= 3) {
        $h .= '<p class="sw-muted">Ø Glut der Bots im Spiel je Stunde: <span class="glg-key glg-key-heute">heute</span> <span class="glg-key glg-key-schnitt">Ø der letzten 7 Tage</span> <span class="glg-key glg-key-bots">Bots im Spiel heute</span></p>' . sw_lg_tageskurve($d['stunden']);
        if (!array_filter($d['stunden'], fn($s) => $s['schnitt'] !== null)) $h .= '<p class="sw-muted glg-klein">Der Vergleich mit den Vortagen erscheint ab morgen.</p>';
    } else {
        $h .= '<p class="sw-muted">' . ($d['erste_stunde'] ? 'Gemessen wird seit ' . esc_html(wp_date('j. F, G \U\h\r', (int) $d['erste_stunde'])) . '. ' : '') . 'Die Kurve füllt sich Stunde um Stunde.</p>';
    }
    $h .= '</section>';

    // E Geldflüsse
    if ($reihen) {
        $botsAm = function (string $tag) use ($tage, $d, $heuteTag) {
            if (isset($tage[$tag]) && (float) $tage[$tag]['bots'] > 0) return (float) $tage[$tag]['bots'];
            return $tag === $heuteTag && $d['wach'] ? (float) $d['wach'] : null;
        };
        $wert = fn(array $r, array $arten) => array_sum(array_map(fn($a) => (int) ($r[$a][1] ?? 0), $arten));
        $heute = $reihen[$heuteTag] ?? [];
        $bh = $botsAm($heuteTag);
        $zeilen = [];
        $satz = null;
        foreach (SW_LG_POSTEN as [$name, $arten, $ein]) {
            $v = $wert($heute, $arten);
            $vor = [];
            foreach ($reihen as $tag => $r) {
                if ($tag === $heuteTag || !($b = $botsAm($tag))) continue;
                $vor[] = $wert($r, $arten) / $b;
            }
            $je = $bh ? $v / $bh : null;
            $schnitt = $vor ? array_sum($vor) / count($vor) : null;
            if (!$v && !$schnitt) continue;
            $zeilen[] = [$name, $ein, $v, $je, $schnitt];
            if ($je !== null && $schnitt && abs($je / $schnitt - 1) >= 0.25 && (!$satz || abs($je / $schnitt - 1) > abs($satz[1]))) $satz = [$name, $je / $schnitt - 1];
        }
        $h .= '<section class="glg-sec" id="geld"><h2>Geldflüsse</h2>';
        $stunde = (int) wp_date('G', (int) $d['zeit']);
        if ($satz) $h .= '<p class="glg-deutung">Heute fließt je Bewohner ' . number_format_i18n(abs($satz[1]) * 100, 0) . ' % ' . ($satz[1] < 0 ? 'weniger' : 'mehr') . ' in „' . esc_html($satz[0]) . '“ als im Schnitt der Vortage' . ($stunde < 18 ? ' – der Tag ist aber erst ' . $stunde . ' Stunden alt' : '') . '.</p>';
        else $h .= '<p class="sw-muted">Heute je Bewohner im Spiel; der Pfeil vergleicht mit dem Schnitt der Vortage, sobald es sie gibt.</p>';
        $max = max(1, ...array_map(fn($z) => (float) ($z[3] ?? 0), $zeilen ?: [[0, 0, 0, 0]]));
        foreach ([false => 'Ausgaben', true => 'Einnahmen und Hilfe'] as $ein => $titel) {
            $teil = array_filter($zeilen, fn($z) => $z[1] === (bool) $ein);
            if (!$teil) continue;
            $h .= '<h3>' . esc_html($titel) . '</h3><div class="glg-posten">';
            foreach ($teil as [$name, , $v, $je, $schnitt]) {
                $breite = $je !== null ? round(max(0.5, $je * 100 / $max), 1) : 0;
                $h .= '<div class="glg-p"><span class="glg-p-name">' . esc_html($name) . '</span><span class="glg-p-balken' . ($ein ? ' glg-ein' : '') . '"><span style="width:' . $breite . '%"></span></span>'
                    . '<span class="glg-p-wert" title="' . esc_attr('heute zusammen ' . wp_strip_all_tags(sw_lg_geld((int) $v))) . '">' . ($je !== null ? sw_lg_geld((int) round($je)) . ' <small>je Kopf</small>' : sw_lg_geld((int) $v)) . '</span>'
                    . ($je !== null && $schnitt ? sw_lg_delta($je / $schnitt * 100, 100.0, $ein ? true : null, ' %', 'gegenüber dem Schnitt der Vortage') : '') . '</div>';
            }
            $h .= '</div>';
        }
        $h .= '<p class="glg-schuldenberg">Offene Schuld beim Dampfdruckkartell: <b>' . sw_lg_geld((int) $d['schuld']['s']) . '</b> bei ' . number_format_i18n((int) $d['schuld']['n']) . ' Schuldnern · <a href="' . esc_url(home_url('/boerse/')) . '">zur Börse</a></p>';
        // Alle Zahlen
        $spalten = [];
        foreach (SW_LG_POSTEN as [$name, $arten]) {
            $leer = true;
            foreach ($reihen as $r) if ($wert($r, $arten)) { $leer = false; break; }
            if (!$leer) $spalten[$name] = $arten;
        }
        $h .= '<details class="glg-alle"><summary>Alle Zahlen der letzten 14 Tage</summary><div class="glg-tabelle"><table><thead><tr><th>Tag</th><th title="Ø Bots im Spiel">Bots</th>';
        foreach (array_keys($spalten) as $s) $h .= '<th>' . esc_html($s) . '</th>';
        $h .= '<th title="Rasten ohne Essen oder Trinken in der Tasche">hungrig gerastet</th><th title="Bots, die an diesem Tag pleite gingen">pleite</th></tr></thead><tbody>';
        foreach (array_reverse($reihen, true) as $tag => $r) {
            $b = isset($tage[$tag]) ? number_format_i18n(round((float) $tage[$tag]['bots'])) : '–';
            $h .= '<tr' . (isset($marken[$tag]) ? ' class="glg-marke"' : '') . '><th>' . esc_html(wp_date('D j.n.', strtotime($tag))) . (isset($marken[$tag]) ? ' <small title="' . esc_attr($marken[$tag]) . '">★ ' . esc_html($marken[$tag]) . '</small>' : '') . '</th><td>' . $b . '</td>';
            foreach ($spalten as $arten) { $v = $wert($r, $arten); $h .= '<td>' . ($v ? sw_lg_geld($v) : '–') . '</td>'; }
            $h .= '<td>' . number_format_i18n((int) (($r['rast_ohne_essen'][0] ?? 0) + ($r['rast_ohne_trinken'][0] ?? 0))) . '</td><td>' . number_format_i18n((int) ($r['pleite'][0] ?? 0)) . '</td></tr>';
        }
        $h .= '</tbody></table></div><p class="sw-muted glg-klein">Summen über alle Bots. ★ markiert Tage, an denen sich die Regeln änderten – Sprünge davor und danach sind kein Zufall.</p></details></section>';
    }

    // F Menschen
    $h .= '<section class="glg-sec glg-ranglisten" id="menschen"><div><h2>Großzügigste Spender</h2><ol>';
    foreach ($d['spender'] as $s) $h .= '<li>' . ($s['class'] !== null ? sw_lg_name($s) : '<b>' . esc_html((string) $s['name']) . '</b>') . ((int) $s['echt'] ? ' <small class="glg-echt">Abenteurer</small>' : '') . '<span>' . sw_lg_geld((int) $s['kupfer']) . ' <small class="sw-muted">' . (int) $s['n'] . '×</small></span></li>';
    $h .= ($d['spender'] ? '' : '<li class="sw-muted">noch niemand</li>') . '</ol><p class="sw-muted glg-klein">Letzte 30 Tage. Wer einem Bettler in der Stadt Gold ins Handelsfenster legt, steht hier mit Namen.</p></div>';
    $h .= '<div><h2>Reich für die Stufe</h2><ol>';
    foreach ($d['reich'] as $r) $h .= '<li>' . sw_lg_name($r) . ' <small class="sw-muted">' . (int) $r['level'] . '</small><span title="' . esc_attr('üblich auf Stufe ' . (int) $r['level'] . ': ' . wp_strip_all_tags(sw_lg_geld((int) $r['median']))) . '">' . sw_lg_geld((int) $r['gold']) . ' <small class="glg-faktor">×' . number_format_i18n($r['faktor'], $r['faktor'] < 10 ? 1 : 0) . '</small></span></li>';
    $h .= ($d['reich'] ? '' : '<li class="sw-muted">noch zu wenige Bewohner je Stufe</li>') . '</ol><p class="sw-muted glg-klein">× gibt an, wie viel mehr Gold jemand hat als die Hälfte seiner Stufe.</p></div>';
    $h .= '<div><h2>Tief in der Kreide</h2><ol>';
    foreach ($d['kreide'] as $r) $h .= '<li>' . sw_lg_name($r) . ' ' . sw_lg_lage_html((int) $r['lage']) . '<span>' . ((int) $r['schuld'] ? '<span class="glg-schuld">' . sw_lg_geld((int) $r['schuld']) . '</span>' : sw_lg_geld((int) $r['gold'])) . '</span><br><small class="sw-muted">' . ((int) $r['pleite_seit'] ? 'pleite seit ' . esc_html(human_time_diff((int) $r['pleite_seit'], (int) $d['zeit'])) : '') . ($r['zone'] ? ' · ' . sw_lg_ort((int) $r['zone'], $zonen) : '') . '</small></li>';
    $h .= ($d['kreide'] ? '' : '<li class="sw-muted">niemand</li>') . '</ol></div>';
    $h .= '<div><h2>Am längsten auf der Straße</h2><ol>';
    foreach ($d['strasse'] as $r) $h .= '<li>' . sw_lg_name($r) . '<span>' . esc_html(human_time_diff((int) $r['landstreicher_seit'], (int) $d['zeit'])) . '</span>' . ($r['zone'] ? '<br><small class="sw-muted">' . sw_lg_ort((int) $r['zone'], $zonen) . '</small>' : '') . '</li>';
    $h .= ($d['strasse'] ? '' : '<li class="sw-muted">niemand</li>') . '</ol></div></section>';

    // G Schicksale und Chronik
    $sch = sw_lg_schicksale($d);
    if ($sch) {
        $h .= '<section class="glg-sec" id="schicksale"><h2>Schicksale des Tages</h2><ul class="glg-schicksale">';
        foreach ($sch as $s) $h .= '<li><time>' . esc_html(wp_date('G:i', $s['zeit'])) . '</time> ' . $s['html'] . '</li>';
        $h .= '</ul></section>';
    }
    if ($d['ev']) {
        $da = array_count_values(array_map(fn($e) => SW_LG_KAT[$e['art']] ?? 'sonst', $d['ev']));
        $h .= '<section class="glg-sec" id="chronik"><h2>Aus den Gassen</h2><div class="glg-filter" role="group" aria-label="Chronik filtern">';
        foreach (SW_LG_KAT_NAMEN as $k => $name) {
            if ($k !== 'alle' && empty($da[$k])) continue;
            $h .= '<button type="button" data-kat="' . esc_attr($k) . '" aria-pressed="' . ($k === 'alle' ? 'true' : 'false') . '">' . esc_html($name) . ($k !== 'alle' ? ' <small>' . (int) $da[$k] . '</small>' : '') . '</button>';
        }
        $h .= '</div><ul class="glg-chronik glg-chronik-lang">';
        foreach ($d['ev'] as $i => $e) {
            $art = SW_LG_ARTEN[$e['art']] ?? $e['art'];
            $h .= '<li data-kat="' . esc_attr(SW_LG_KAT[$e['art']] ?? 'sonst') . '"' . ($i >= 20 ? ' hidden' : '') . '><time>' . esc_html(wp_date('j. M, G:i', (int) $e['zeit'])) . '</time> <span class="glg-art glg-art-' . esc_attr($e['art']) . '">' . esc_html($art === 'Almosen bekommen' ? 'Almosen' : $art) . '</span> ' . sw_lg_satz($e, $zonen) . '</li>';
        }
        $h .= '</ul>' . (count($d['ev']) > 20 ? '<button type="button" class="glg-mehr">Mehr anzeigen</button>' : '') . '</section>';
    }

    // H Erklärung
    $h .= '<details class="glg-sec glg-erklaerung" id="erklaerung"><summary><h2>Wie funktioniert die Lebensglut?</h2></summary>'
        . '<p>Jeder Bewohner hat eine Glut von 0 bis 100. Kämpfe, Quests, lange Wege und Tode zehren an ihr. Essen und Trinken aus der Tasche fachen sie an, doch jede Mahlzeit seit dem letzten Schlaf wirkt schwächer. Erst der Schlaf entzündet sie neu: im Gasthaus ganz, unter freiem Himmel nur halb.</p>'
        . '<p>Die Lebenslage richtet sich nach dem Gold im Verhältnis zum Tagesbedarf der Stufe und nach der Schuld beim Dampfdruckkartell: '
        . implode(' → ', array_map(fn($i) => sw_lg_lage_html($i), array_keys(SW_LG_LAGEN))) . '. Wer pleite ist, verkauft Grauzeug, nimmt Gelegenheitsarbeit an, versetzt Hab und Gut beim Goblin und bettelt. Wer lange pleite und glutlos bleibt, landet in Lumpen auf der Straße und schläft am Lagerfeuer – bis Arbeit, Almosen oder ein Glücksfund ihm heraushelfen.</p>'
        . '<h3>Was du tun kannst</h3><ul>'
        . '<li>Leg einem Bettler in der Stadt Gold ins Handelsfenster – er bedankt sich, erinnert sich an dich, und du stehst bei den Spendern.</li>'
        . '<li>Auch deine eigene Glut zählt: Bei voller Glut gibt es etwas mehr Erfahrung. Mit <code>.glut</code> siehst du deinen Stand, im Gasthaus ausloggen entzündet sie neu.</li>'
        . '<li>Jeder Bewohner hat einen Steckbrief mit seiner Lebensglut, seinem Gold und seiner Chronik – ein Klick auf den Namen genügt.</li></ul></details>';

    // kleine Helfer: Lagen aufklappen, Chronik filtern und nachladen
    $h .= '<script>(function(){var w=document.currentScript.closest(".glg");if(!w)return;'
        . 'w.querySelectorAll(".glg-legende [data-lage]").forEach(function(b){b.addEventListener("click",function(){var l=b.getAttribute("data-lage"),auf=b.getAttribute("aria-expanded")!=="true";'
        . 'w.querySelectorAll(".glg-legende [data-lage]").forEach(function(x){x.setAttribute("aria-expanded","false")});w.querySelectorAll(".glg-leute").forEach(function(x){x.hidden=true});'
        . 'if(auf){b.setAttribute("aria-expanded","true");var t=w.querySelector(\'.glg-leute[data-lage="\'+l+\'"]\');if(t)t.hidden=false;}});});'
        . 'var kat="alle",zeig=20,li=[].slice.call(w.querySelectorAll(".glg-chronik-lang li")),mehr=w.querySelector(".glg-mehr");'
        . 'function neu(){var n=0;li.forEach(function(x){var p=kat==="alle"||x.getAttribute("data-kat")===kat;x.hidden=!p||n>=zeig;if(p)n++;});if(mehr)mehr.hidden=n<=zeig;}'
        . 'w.querySelectorAll(".glg-filter button").forEach(function(b){b.addEventListener("click",function(){kat=b.getAttribute("data-kat");zeig=20;w.querySelectorAll(".glg-filter button").forEach(function(x){x.setAttribute("aria-pressed",x===b?"true":"false")});neu();});});'
        . 'if(mehr)mehr.addEventListener("click",function(){zeig+=20;neu();});})();</script>';
    return $h . '</div>';
}

/** Kachel „Deine Glut“: echter Spieler mit Glut (Patch 0103, Tabelle sw_lg_spieler) – zuletzt gespielter Charakter */
function sw_lg_deine_glut(): string {
    if (!is_user_logged_in() || !($db = sw_lg_db())) return '';
    $n = sw_lg_n();
    $da = sw_lg_one($db, "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . str_replace('`', "'", $n['char']) . " AND TABLE_NAME = 'sw_lg_spieler'");
    $r = null;
    if ((int) ($da['c'] ?? 0)) {
        $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
        $r = sw_lg_one($db, "SELECT c.name, c.class, c.race, c.level, s.glut FROM {$n['char']}.sw_lg_spieler s JOIN {$n['char']}.characters c ON c.guid = s.guid
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) = UPPER('$u') ORDER BY c.online DESC, c.logout_time DESC LIMIT 1");
    }
    mysqli_close($db);
    if (!$r) return '';
    $glut = (int) round((float) $r['glut']);
    return '<a class="glg-kachel glg-deine" href="#erklaerung"><img src="' . esc_url(home_url('/zam/images/wow/icons/medium/spell_fire_fire.jpg')) . '" alt="" width="32" height="32" loading="lazy"><b>' . $glut . '</b>'
        . '<span class="glg-d ' . ($glut >= 75 ? 'glg-d-gut">+5 % Erfahrung' : 'glg-d-gleich">Bonus ab 75') . '</span><span>Deine Glut · ' . esc_html((string) $r['name']) . '</span></a>';
}

add_shortcode('sw_lebensglut', function () {
    $d = sw_lg_daten();
    if (!$d) return '<p class="sw-notice">Die Lebensglut wird noch nicht gemessen.</p>';
    return sw_lg_seite_html($d, is_user_logged_in());
});

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('lebensglut')) return;
    if (is_page('lebensglut') || is_page('steckbriefe') || isset($_GET['bot'])) {
        wp_enqueue_style('sw-lebensglut', sw_sw_asset('lebensglut.css'), [], null);
    }
});

// ---------------------------------------------------------------- C) Azeroth-Kurier: „Gassen und Gasthäuser“
const SW_LG_META = 'sw_lg';

/** Fakten der letzten 24 Stunden (sonntags 7 Tage) – Schwellen für Schlagzeilen werktags. */
function sw_lg_kurier_fakten(int $postId): ?array {
    $db = sw_lg_db();
    if (!$db || !sw_lg_da($db)) return null;
    $n = sw_lg_n();
    $ch = $n['char'];
    $ts = (int) get_post_time('U', true, $postId);
    $sonntag = (int) wp_date('N', $ts) === 7;
    $tage = $sonntag ? 7 : 1;
    $von = $ts - $tage * DAY_IN_SECONDS;
    $f = ['sonntag' => $sonntag, 'tage' => $tage];
    foreach (sw_lg_rows($db, "SELECT art, COUNT(*) AS n, SUM(kupfer) AS k FROM $ch.sw_lg_ereignis WHERE zeit BETWEEN $von AND $ts GROUP BY art") as $r) {
        $f['ev'][$r['art']] = [(int) $r['n'], (int) $r['k']];
    }
    $f['jetzt'] = sw_lg_rows($db, "SELECT * FROM $ch.sw_lg_verlauf WHERE stunde <= $ts ORDER BY stunde DESC LIMIT 1")[0] ?? null;
    $f['vorher'] = sw_lg_rows($db, "SELECT * FROM $ch.sw_lg_verlauf WHERE stunde <= " . ($ts - $tage * DAY_IN_SECONDS) . ' ORDER BY stunde DESC LIMIT 1')[0] ?? null;
    $f['stadt'] = sw_lg_rows($db, "SELECT zone, SUM(lage = 5) AS l FROM $ch.sw_lg_zustand WHERE lage = 5 AND ts >= $ts - 3600 GROUP BY zone ORDER BY l DESC LIMIT 1")[0] ?? null;
    $f['spender'] = sw_lg_rows($db, "SELECT partner_name AS name, SUM(kupfer) AS k FROM $ch.sw_lg_ereignis WHERE art = 'spende' AND zeit BETWEEN $von AND $ts GROUP BY partner_name ORDER BY k DESC LIMIT 3");
    $f['schuld'] = sw_lg_rows($db, "SELECT COALESCE(SUM(schuld),0) AS s FROM $ch.sw_bot_kredit")[0]['s'] ?? 0;
    // SW-415: wo die Taschendiebe am meisten zugriffen, und wer am höchsten gesucht wird (nur Bots als Täter)
    $f['diebe_ort'] = sw_lg_rows($db, "SELECT zone, COUNT(*) AS n FROM $ch.sw_lg_ereignis WHERE art = 'diebstahl' AND zeit BETWEEN $von AND $ts AND zone > 0
        GROUP BY zone ORDER BY n DESC LIMIT 1")[0] ?? null;
    $f['gesucht'] = sw_lg_rows($db, "SELECT name, kopfgeld, beute FROM $ch.sw_lg_kopfgeld WHERE taten > 0 AND kopfgeld > 0 ORDER BY kopfgeld DESC LIMIT 1")[0] ?? null;
    mysqli_close($db);
    return $f;
}

/** Text ohne KI aus den Fakten; null = nichts zu melden. */
function sw_lg_kurier_text(array $f): ?array {
    $ev = $f['ev'] ?? [];
    $j = $f['jetzt'];
    $land = (int) ($j['l5'] ?? 0);
    $pf = $ev['gepfaendet'][0] ?? 0;
    $neu = $ev['landstreicher'][0] ?? 0;
    $raus = ($ev['aus_der_armut'][0] ?? 0) + ($ev['aufstieg'][0] ?? 0);
    $spende = $f['spender'];
    $stadt = $f['stadt'] && (int) $f['stadt']['l'] >= 5 && function_exists('sw_p_area') ? sw_p_area((int) $f['stadt']['zone']) : '';
    $zeilen = [];
    $titel = '';
    if ($stadt !== '' && (int) $f['stadt']['l'] >= 10) $titel = 'Landstreicher-Plage in ' . $stadt;
    elseif ($pf >= 20) $titel = 'Kartell pfändet ' . $pf . ' Mal';
    elseif ($neu >= 10) $titel = $neu . ' Abenteurer landen auf der Straße';
    elseif ($spende) $titel = 'Ein Herz für die Armen';
    // SW-415 Kriminalität: Häufung schlägt die Spender-Zeile, nicht Plage/Pfändung
    $dieb = $ev['diebstahl'] ?? [0, 0];
    $zoll = $ev['wegezoll'] ?? [0, 0];
    $gefasst = ($ev['gefasst'][0] ?? 0) + ($ev['verhaftet'][0] ?? 0);
    $diebOrt = $f['diebe_ort'] && function_exists('sw_p_area') ? sw_p_area((int) $f['diebe_ort']['zone']) : '';
    if (($titel === '' || $titel === 'Ein Herz für die Armen') && $dieb[0] >= ($f['sonntag'] ? 15 : 5)) {
        $titel = 'Taschendiebe' . ($diebOrt !== '' ? ' in ' . $diebOrt : ' treiben ihr Unwesen');
    } elseif (($titel === '' || $titel === 'Ein Herz für die Armen') && $gefasst >= 3) {
        $titel = 'Stadtwache greift durch';
    }
    if (!$f['sonntag'] && $titel === '') return null;
    if ($f['sonntag'] && $titel === '') $titel = 'Sozialbericht der Woche';
    $zeitraum = $f['sonntag'] ? 'in der vergangenen Woche' : 'seit gestern';
    if ($j) {
        $arm = (int) $j['l3'] + (int) $j['l4'] + (int) $j['l5'];
        $alle = 0;
        for ($i = 0; $i <= 6; $i++) $alle += (int) $j['l' . $i];
        if ($alle) $zeilen[] = 'Von ' . number_format_i18n($alle) . ' Bewohnern gelten ' . number_format_i18n($arm) . ' als pleite, verschuldet oder obdachlos, ' . number_format_i18n($land) . ' davon leben auf der Straße.';
        if ($f['vorher'] && $f['sonntag']) {
            $armV = (int) $f['vorher']['l3'] + (int) $f['vorher']['l4'] + (int) $f['vorher']['l5'];
            $d = $arm - $armV;
            if ($d) $zeilen[] = 'Das sind ' . number_format_i18n(abs($d)) . ($d > 0 ? ' mehr' : ' weniger') . ' als vor einer Woche.';
        }
    }
    if ($pf) $zeilen[] = 'Die Eintreiber des Dampfdruckkartells pfändeten ' . $zeitraum . ' ' . $pf . ' Mal Waren im Wert von ' . wp_strip_all_tags(sw_lg_geld((int) $ev['gepfaendet'][1])) . '.';
    if (!empty($ev['pfand'][0])) $zeilen[] = $ev['pfand'][0] . ' Mal wurde beim Goblin etwas versetzt.';
    if ($neu) $zeilen[] = ($neu === 1 ? 'Ein Abenteurer landete ' : $neu . ' Abenteurer landeten ') . $zeitraum . ' auf der Straße' . ($stadt !== '' ? ', die meisten rund um ' . $stadt : '') . '.';
    if ($raus) $zeilen[] = $raus . ' kamen wieder auf die Beine – durch Arbeit, Almosen oder schlicht Glück.';
    if (!empty($ev['almosen_bekommen'][0])) $zeilen[] = 'Bettler erhielten ' . $ev['almosen_bekommen'][0] . ' Almosen über zusammen ' . wp_strip_all_tags(sw_lg_geld((int) $ev['almosen_bekommen'][1])) . '.';
    foreach ($spende as $s) $zeilen[] = 'Dank an ' . $s['name'] . ' für ' . wp_strip_all_tags(sw_lg_geld((int) $s['k'])) . ', gegeben an die Bettler der Stadt.';
    if ($dieb[0]) $zeilen[] = ($dieb[0] === 1 ? 'Einmal griff ein Taschendieb' : $dieb[0] . ' Mal griffen Taschendiebe') . ' ' . $zeitraum . ' zu und erbeuteten '
        . wp_strip_all_tags(sw_lg_geld((int) $dieb[1])) . ($diebOrt !== '' ? ', am dreistesten rund um ' . $diebOrt : '') . '.';
    if ($zoll[0]) $zeilen[] = ($zoll[0] === 1 ? 'Ein Reisender musste' : $zoll[0] . ' Reisende mussten') . ' auf einsamen Wegen Wegezoll zahlen.';
    if ($gefasst) $zeilen[] = ($gefasst === 1 ? 'Ein Dieb wurde' : $gefasst . ' Diebe wurden') . ' gestellt oder von der Wache verhaftet.';
    if (!empty($ev['gesindel'][0])) $zeilen[] = ($ev['gesindel'][0] === 1 ? 'Ein Bewohner gilt' : $ev['gesindel'][0] . ' Bewohner gelten') . ' seither als Gesindel.';
    if ($f['gesucht'] && ($dieb[0] || $f['sonntag'])) $zeilen[] = 'Am höchsten gesucht: ' . $f['gesucht']['name'] . ', auf den '
        . wp_strip_all_tags(sw_lg_geld((int) $f['gesucht']['kopfgeld'])) . ' Kopfgeld ausgesetzt sind – Steckbrief am Kopfgeldbrett.';
    // SW-634 Trunksucht (Schalter trunksucht: „an“ immer, „beta“ nur in Entwürfen)
    if (sw_tr_zeitung()) {
        $tr = fn(string $a) => (int) ($ev['trunk_' . $a][0] ?? 0);
        if ($tr('penner')) $zeilen[] = ($tr('penner') === 1 ? 'Ein Bewohner hat' : $tr('penner') . ' Bewohner haben') . ' ' . $zeitraum . ' alles vertrunken und lebt nun auf der Straße.';
        if ($tr('ende')) $zeilen[] = ($tr('ende') === 1 ? 'Einer, der lange am Krug hing, ist' : $tr('ende') . ', die lange am Krug hingen, sind') . ' nicht mehr gesehen worden.';
        if ($tr('trinker') && $f['sonntag']) $zeilen[] = 'Die Wirte zählen ' . $tr('trinker') . ' neue Stammgäste, die jeden Abend wiederkommen.';
        if ($tr('trocken')) $zeilen[] = ($tr('trocken') === 1 ? 'Ein ehemaliger Trinker ist' : $tr('trocken') . ' ehemalige Trinker sind') . ' trocken – ein Grund zur Hoffnung.';
    }
    if ($f['sonntag'] && (int) $f['schuld']) $zeilen[] = 'Der Schuldenberg beim Kartell steht bei ' . wp_strip_all_tags(sw_lg_geld((int) $f['schuld'])) . '.';
    if (!$zeilen) return null;
    return ['titel' => $titel, 'absaetze' => [implode(' ', $zeilen)]];
}

add_action('sw_zeitung_nach_erstellen', function ($postId) {
    try {
        if (!function_exists('sw_sw_on') || !sw_sw_on('lebensglut')) return;
        $postId = (int) $postId;
        $f = sw_lg_kurier_fakten($postId);
        $t = $f ? sw_lg_kurier_text($f) : null;
        if ($t) update_post_meta($postId, SW_LG_META, $t);
    } catch (Throwable $e) {
        error_log('[lebensglut] kurier: ' . $e->getMessage());
    }
}, 20, 1);

/**
 * SW-561 Gasthausleben → Taverne: Wirtshausduelle und große Würfeltöpfe der letzten 24 Stunden (sw_lg_ereignis, Playerbots
 * 0148) als Anlass für Bot-Themen (taverne-themen.php). Beteiligte zuerst in zufälliger Reihenfolge – mal erzählt der
 * Sieger, mal der Verlierer; gehört keiner einem Bot-Spieler, erzählt einer aus derselben Fraktion, der es gehört hat.
 */
add_filter('sw_tav_th_anlaesse', function ($out) {
    try {
        $db = sw_lg_db();
        if (!$db || !sw_lg_da($db)) return $out;
        $n = sw_lg_n();
        $alli = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
        $geld = fn(int $k) => implode(' ', array_filter([intdiv($k, 10000) ? intdiv($k, 10000) . ' Gold' : '',
            intdiv($k % 10000, 100) ? intdiv($k % 10000, 100) . ' Silber' : ''])) ?: $k . ' Kupfer';
        $kl = fn($c) => function_exists('sw_tav_sp_klasse') ? sw_tav_sp_klasse((int) $c) : '';
        $rows = sw_lg_rows($db, "SELECT e.id, e.zeit, e.guid, e.art, e.kupfer, e.partner, e.zone, a.name AS a_name, a.level AS a_level,
                a.class AS a_class, a.race AS a_race, b.name AS b_name, b.level AS b_level, b.class AS b_class
            FROM {$n['char']}.sw_lg_ereignis e JOIN {$n['char']}.characters a ON a.guid = e.guid
            LEFT JOIN {$n['char']}.characters b ON b.guid = e.partner
            WHERE e.art IN ('wirtshausduell', 'wuerfel_gewinn') AND e.zeit > UNIX_TIMESTAMP() - 86400
              AND (e.art = 'wirtshausduell' OR e.kupfer >= 2000)
            ORDER BY e.art = 'wirtshausduell' DESC, e.kupfer DESC, e.id DESC LIMIT 8");
        foreach ($rows as $r) {
            $ort = function_exists('sw_tav_sp_zone') ? sw_tav_sp_zone((int) $r['zone']) : '';
            $ort = $ort !== '' ? " in $ort" : '';
            $uhr = wp_date('H:i', (int) $r['zeit']);
            $a = sprintf('%s (Stufe %d %s)', $r['a_name'], $r['a_level'], $kl($r['a_class']));
            $b = $r['b_name'] ? sprintf('%s (Stufe %d %s)', $r['b_name'], $r['b_level'], $kl($r['b_class'])) : '';
            $guids = array_values(array_filter([(int) $r['guid'], (int) $r['partner']]));
            if ($r['art'] === 'wirtshausduell') {
                shuffle($guids);
                $fakt = "Wirtshausduell im Gasthaus$ort um $uhr: Nach ein paar Krügen gerieten $a und $b am Tisch in Streit; "
                    . "ausgetragen wurde es draußen vor der Tür. {$r['a_name']} gewann, {$r['b_name']} ging mit brummendem Kopf heim.";
                $wert = 4.0;
            } else {
                $fakt = "Würfelglück im Gasthaus$ort um $uhr: $a hat beim Würfeln einen Topf von " . $geld((int) $r['kupfer'])
                    . ' gewonnen' . ($b ? ", unter anderem gegen $b" : '') . '.';
                $wert = 3.0 + min(2.0, (int) $r['kupfer'] / 20000);
            }
            $out[] = ['key' => 'lg:' . $r['id'], 'art' => 'gasthaus', 'wert' => $wert, 'fakt' => $fakt, 'guids' => $guids,
                'fraktion' => in_array((int) $r['a_race'], $alli, true) ? 1 : 2, 'rolle' => 'gehoert'];
        }
    } catch (Throwable $e) {
        error_log('[lebensglut] taverne: ' . $e->getMessage());
    }
    return $out;
});

add_filter('the_content', function ($c) {
    try {
        if (!in_the_loop() || !is_main_query() || !function_exists('sw_sw_on') || !sw_sw_on('lebensglut') || !is_singular('post')) return $c;
        $id = (int) get_queried_object_id();
        if (!$id || (int) get_the_ID() !== $id) return $c;
        $d = get_post_meta($id, SW_LG_META, true);
        if (!is_array($d) || empty($d['titel'])) return $c;
        $html = '<section class="sw-sp sw-lg-kurier" aria-label="Gassen und Gasthäuser"><p class="sw-z-rubrik">Gassen und Gasthäuser</p><h3 class="sw-sp-title">'
            . esc_html($d['titel']) . '</h3><div class="sw-sp-text">';
        foreach ((array) $d['absaetze'] as $p) $html .= '<p>' . esc_html($p) . '</p>';
        $html .= '<p class="sw-lg-mehr"><a href="' . esc_url(home_url('/lebensglut/')) . '">Mehr aus den Gassen: Lebenslagen, Spender, Chronik →</a></p></div></section>';
        foreach (['<section class="sw-z-short"', '<aside class="sw-z-diary"', '<footer class="sw-z-foot"'] as $a) {
            $pos = strpos($c, $a);
            if ($pos !== false) return substr_replace($c, $html, $pos, 0);
        }
        return $c . '<div class="sw-z">' . $html . '</div>';
    } catch (Throwable $e) {
        error_log('[lebensglut] anzeigen: ' . $e->getMessage());
        return $c;
    }
}, 15);

if (defined('WP_CLI') && WP_CLI) {
    // wp sw-lebensglut kurier <post-id>  – Rubrik für eine Ausgabe neu berechnen (ohne Schreiben: --trocken)
    WP_CLI::add_command('sw-lebensglut', function ($args, $assoc) {
        [$cmd, $id] = array_pad($args, 2, 0);
        if ($cmd === 'kurier') {
            $f = sw_lg_kurier_fakten((int) $id);
            $t = $f ? sw_lg_kurier_text($f) : null;
            WP_CLI::log(wp_json_encode(['fakten' => $f, 'text' => $t], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            if ($t && empty($assoc['trocken'])) update_post_meta((int) $id, SW_LG_META, $t);
            return;
        }
        if ($cmd === 'seite') {
            delete_transient('sw_lg_seite2');
            $d = sw_lg_daten();
            WP_CLI::log($d ? 'Seite: ' . strlen(sw_lg_seite_html($d)) . ' Zeichen, Gast ' . strlen(sw_lg_seite_html($d, false)) . ' Zeichen' : 'keine Daten');
            return;
        }
        WP_CLI::log('wp sw-lebensglut kurier <post-id> [--trocken] | seite');
    });
}

// ---------------------------------------------------------------- D) Azeroth-Build und Sonntagsausgabe: Feste und Polizeibericht (SW-632)
/*
 * Seit der tägliche Kurier ruht (14.11.), erschien „Gassen und Gasthäuser“ (C) nirgends mehr, und der Build kannte keine Feste.
 *  – Build (Mo–Sa): Tafel „Feste und Turniere“ (läuft bis …, ab … in den nächsten 14 Tagen) und „Polizeibericht der Stadtwache“ (24 h),
 *    beide ohne KI aus den Daten; die Feste gehen zusätzlich als Fakten an die Redaktion (Deck, Klatsch, Werbesprüche).
 *  – Sonntag: „Polizeibericht der Woche“ (7 Tage); die Festtafel hat er schon (sw_so_vorschau).
 *  – Geschichte „Taschendiebe“ bzw. „Stadtwache greift durch“ für die Themenmischung (sw_build_buntes, Build und Sonntag, Thema krimi).
 * Schalter SW-592 „zeitung-gassen“ (acore_auth.sw_schalter, fehlt die Zeile: aus): „beta“ nur in Entwürfen (wp sw-build … --entwurf),
 * „an“ in allen Ausgaben. Gedruckte Ausgaben behalten ihre Kästen (Satzdaten), auch wenn der Schalter später wieder aus ist.
 * Echte Spieler als Opfer bleiben namenlos (wie SW-415); Täter sind immer Bots.
 */
const SW_ZG_SCHALTER = 'zeitung-gassen';
const SW_ZG_TATEN = ['diebstahl', 'wegezoll', 'gefasst', 'verhaftet', 'gesindel'];

function sw_zg_stufe(): string {
    static $s = null;
    if ($s !== null) return $s;
    $db = sw_lg_db();
    if (!$db) return $s = 'aus';
    $r = @mysqli_query($db, 'SELECT stufe FROM ' . sw_lg_n()['auth'] . ".sw_schalter WHERE name = '" . SW_ZG_SCHALTER . "'");
    $z = $r ? mysqli_fetch_row($r) : null;
    mysqli_close($db);
    return $s = ($z ? (string) $z[0] : 'aus');
}

/** Läuft die Neuerung in dieser Ausgabe? „beta“ nur in Entwürfen (die Zeitungen setzen $GLOBALS['sw_zg_entwurf']). */
function sw_zg_aktiv(): bool {
    $s = sw_zg_stufe();
    return $s === 'an' || ($s === 'beta' && !empty($GLOBALS['sw_zg_entwurf']));
}

/** „Samstag, 12. Dezember, 20 Uhr“ für die Redaktion, kurz „Sa 12.12., 20 Uhr“ für die schmale Build-Spalte. */
function sw_zg_tag(int $ts, bool $uhr = false, bool $kurz = false): string {
    $t = wp_date($kurz ? 'D j.n.' : 'l, j. F', $ts);
    return $uhr && wp_date('H:i', $ts) !== '00:00' ? $t . ', ' . wp_date('G', $ts) . ' Uhr' : $t;
}

/** Laufende Feste/Turniere (bis wann) und die in den nächsten $tage Tagen beginnenden – je Name einmal. $k: Termine für Tests. */
function sw_zg_feste(int $to, int $tage = 14, ?array $k = null): array {
    if ($k === null && !function_exists('sw_kal_termine')) return [];
    $k = $k ?? sw_kal_termine();   // leer, solange die Welt keine frischen Ereignisse meldet (Weltserver aus)
    if (!empty($k['fehler'])) return [];
    $seen = [];
    $laeuft = [];
    foreach ((array) $k['running'] as $x) {
        if (isset($seen[$x['name']]) || (int) $x['to'] <= $to) continue;
        $seen[$x['name']] = true;
        $laeuft[] = ['name' => (string) $x['name'], 'bis' => sw_zg_tag((int) $x['to'] - 1), 'kurz' => sw_zg_tag((int) $x['to'] - 1, false, true)];   // Ende 00:00 → „bis“ zum Vortag
    }
    $bald = [];
    foreach ((array) $k['next'] as $x) {
        $ab = (int) $x['from'];
        if (isset($seen[$x['name']]) || $ab <= $to || $ab > $to + $tage * DAY_IN_SECONDS) continue;
        $seen[$x['name']] = true;
        $bald[] = ['name' => (string) $x['name'], 'ab' => sw_zg_tag($ab, true), 'kurz' => sw_zg_tag($ab, true, true)];
    }
    return array_filter(['laeuft' => array_slice($laeuft, 0, 4), 'bald' => array_slice($bald, 0, 5)]);
}

/** Zahlen der Stadtwache für die letzten $tage Tage; null = nichts zu melden. */
function sw_zg_polizei(int $to, int $tage): ?array {
    $db = sw_lg_db();
    if (!$db || !sw_lg_da($db)) { if ($db) mysqli_close($db); return null; }
    $n = sw_lg_n();
    $ch = $n['char'];
    $von = $to - $tage * DAY_IN_SECONDS;
    $ev = [];
    foreach (sw_lg_rows($db, "SELECT art, COUNT(*) AS n, COALESCE(SUM(kupfer), 0) AS k FROM $ch.sw_lg_ereignis WHERE zeit BETWEEN $von AND $to
        AND art IN ('" . implode("','", SW_ZG_TATEN) . "') GROUP BY art") as $r) $ev[$r['art']] = [(int) $r['n'], (int) $r['k']];
    $dieb = $ev['diebstahl'] ?? [0, 0];
    $gefasst = ($ev['gefasst'][0] ?? 0) + ($ev['verhaftet'][0] ?? 0);
    if (!$dieb[0] && !$gefasst && empty($ev['wegezoll'][0])) { mysqli_close($db); return null; }
    $ort = sw_lg_rows($db, "SELECT zone, COUNT(*) AS n FROM $ch.sw_lg_ereignis WHERE art = 'diebstahl' AND zeit BETWEEN $von AND $to AND zone > 0
        GROUP BY zone ORDER BY n DESC LIMIT 1")[0] ?? null;
    $coup = sw_lg_rows($db, "SELECT e.guid, e.kupfer, e.zone, e.partner, e.partner_name, e.partner_echt, c.name AS dieb FROM $ch.sw_lg_ereignis e
        JOIN $ch.characters c ON c.guid = e.guid WHERE e.art = 'diebstahl' AND e.zeit BETWEEN $von AND $to ORDER BY e.kupfer DESC LIMIT 1")[0] ?? null;
    $ges = sw_lg_rows($db, "SELECT name, kopfgeld, beute, taten FROM $ch.sw_lg_kopfgeld WHERE taten > 0 AND kopfgeld > 0 AND arrest_bis < $to ORDER BY kopfgeld DESC LIMIT 1")[0] ?? null;
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    mysqli_close($db);
    $area = fn($z) => function_exists('sw_p_area') ? sw_p_area((int) $z) : '';
    $geld = fn($k) => function_exists('sw_so_geld') ? sw_so_geld((int) $k) : wp_strip_all_tags(sw_lg_geld((int) $k));
    $p = ['tage' => $tage, 'diebstahl' => $dieb[0], 'beute' => $geld($dieb[1]), 'wegezoll' => (int) ($ev['wegezoll'][0] ?? 0), 'zoll' => $geld($ev['wegezoll'][1] ?? 0),
        'gefasst' => $gefasst, 'gesindel' => (int) ($ev['gesindel'][0] ?? 0)];
    if ($ort && (int) $ort['n'] >= 2 && ($o = $area($ort['zone'])) !== '') $p['ort'] = ['name' => $o, 'faelle' => (int) $ort['n']];
    if ($coup && (int) $coup['kupfer'] > 0 && empty($aus[(int) $coup['guid']])) {
        $opfer = (int) $coup['partner_echt'] || !empty($aus[(int) $coup['partner']]) || (string) $coup['partner_name'] === '' ? 'ein Abenteurer' : (string) $coup['partner_name'];
        $p['coup'] = ['dieb' => (string) $coup['dieb'], 'opfer' => $opfer, 'betrag' => $geld($coup['kupfer']), 'kupfer' => (int) $coup['kupfer'], 'ort' => $area($coup['zone'])];
    }
    if ($ges) $p['gesucht'] = ['name' => (string) $ges['name'], 'kopfgeld' => $geld($ges['kopfgeld']), 'beute' => $geld($ges['beute']), 'taten' => (int) $ges['taten']];
    return $p;
}

/**
 * SW-902: Wie die Bewohner gefeiert haben (Playerbots 0175, Schalter feste-feiern): Besuche und Fest-Aufgaben aus der Chronik
 * (sw_lg_ereignis: fest_besuch „feiert das Winterhauchfest in Orgrimmar“, fest_quest), Schneebälle, Feuerwerk und Geschenke aus der
 * Tagessumme (sw_lg_tag, nur ganze Tage: die Tage vor dem Erscheinen). null = nichts gefeiert. Echte Spieler kommen hier nicht vor.
 */
function sw_zg_festbericht(int $to, int $tage): ?array {
    $db = sw_lg_db();
    if (!$db || !sw_lg_da($db)) { if ($db) mysqli_close($db); return null; }
    $n = sw_lg_n();
    $ch = $n['char'];
    $von = $to - $tage * DAY_IN_SECONDS;
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $rows = sw_lg_rows($db, "SELECT e.guid, e.text, c.name FROM $ch.sw_lg_ereignis e JOIN $ch.characters c ON c.guid = e.guid
        WHERE e.art = 'fest_besuch' AND e.zeit BETWEEN $von AND $to ORDER BY e.zeit DESC LIMIT 20000");
    $quests = (int) (sw_lg_rows($db, "SELECT COUNT(*) AS n FROM $ch.sw_lg_ereignis WHERE art = 'fest_quest' AND zeit BETWEEN $von AND $to")[0]['n'] ?? 0);
    $ab = wp_date('Y-m-d', $von);
    $bis = wp_date('Y-m-d', $to);
    $tag = [];
    foreach (sw_lg_rows($db, "SELECT art, SUM(anzahl) AS n FROM $ch.sw_lg_tag WHERE tag >= '$ab' AND tag < '$bis'
        AND art IN ('fest_schneeball', 'fest_feuerwerk', 'fest_geschenk') GROUP BY art") as $r) $tag[$r['art']] = (int) $r['n'];
    mysqli_close($db);
    $feste = $gaeste = $orte = [];
    foreach ($rows as $r) {
        if (!preg_match('/^feiert (.+) in (.+)$/u', (string) $r['text'], $m)) continue;
        $feste[$m[1]] = ($feste[$m[1]] ?? 0) + 1;
        $gaeste[(int) $r['guid']] = (string) $r['name'];
        $orte[$m[2]][(int) $r['guid']] = true;
    }
    if (count($gaeste) < 3) return null;   // zwei Gäste sind noch keine Nachricht
    arsort($feste);
    $orte = array_map('count', $orte);
    arsort($orte);
    return ['tage' => $tage, 'fest' => (string) array_key_first($feste), 'gaeste' => count($gaeste), 'quests' => $quests,
        'ort' => (string) array_key_first($orte), 'ort_gaeste' => (int) reset($orte),
        'schneebaelle' => $tag['fest_schneeball'] ?? 0, 'feuerwerk' => $tag['fest_feuerwerk'] ?? 0, 'geschenke' => $tag['fest_geschenk'] ?? 0,
        'namen' => array_values(array_slice(array_diff_key($gaeste, $aus), 0, 3, true))];
}

/** Der Festbericht als Sätze – für den Kasten (Build, Sonntag) und als Kern der Geschichte. */
function sw_zg_fest_satz(array $b): string {
    $n_ = fn($v) => number_format_i18n((int) $v);
    $woche = (int) $b['tage'] > 1;
    $s = [sprintf('%s Bewohner feierten %s %s.', $n_($b['gaeste']), $woche ? 'in dieser Woche' : 'in den letzten 24 Stunden', $b['fest'])];
    if ($b['ort'] !== '' && $b['ort_gaeste'] > 1) $s[] = sprintf('Am vollsten war es in %s (%s Gäste).', $b['ort'], $n_($b['ort_gaeste']));
    $wann = $woche ? 'Dabei' : 'Gestern';
    if ($b['schneebaelle']) $s[] = $b['schneebaelle'] === 1 ? "$wann flog ein Schneeball." : sprintf('%s flogen %s Schneebälle.', $wann, $n_($b['schneebaelle']));
    if ($b['feuerwerk']) $s[] = $b['feuerwerk'] === 1 ? "$wann stieg eine Rakete auf." : sprintf('%s stiegen %s Raketen auf.', $wann, $n_($b['feuerwerk']));
    if ($b['geschenke']) $s[] = $b['geschenke'] === 1 ? "$wann regnete es einmal Blüten." : sprintf('%s regnete es %s-mal Blüten.', $wann, $n_($b['geschenke']));
    if ($b['quests']) $s[] = $b['quests'] === 1 ? 'Eine Fest-Aufgabe wurde erledigt.' : sprintf('%s Fest-Aufgaben wurden erledigt.', $n_($b['quests']));
    return implode(' ', $s);
}

/** Geschichte „Festgetümmel“ für die Themenmischung, ab 10 Gästen am Tag (40 in der Woche). */
function sw_zg_festgeschichte(int $from, int $to, bool $woche): ?array {
    if (!sw_zg_aktiv()) return null;
    $b = sw_zg_festbericht($to, max(1, (int) round(($to - $from) / DAY_IN_SECONDS)));
    if (!$b || $b['gaeste'] < ($woche ? 40 : 10)) return null;
    return ['key' => 'fest:' . sanitize_title($b['fest']), 'art' => 'Festgetümmel', 'wert' => round(6 + min(3.0, $b['gaeste'] / ($woche ? 100 : 30)), 1),
        'kern' => sw_zg_fest_satz($b), 'besonderes' => $b['namen'] ? ['Unter den Gästen: ' . implode(', ', $b['namen'])] : [], 'namen' => $b['namen'], 'ort' => $b['ort']];
}

/** Rubriken für Build (1 Tag) und Sonntag (7 Tage) – leer, solange der Schalter es nicht erlaubt. */
function sw_zg_rubriken(int $to, int $tage): array {
    if (!sw_zg_aktiv()) return [];
    $r = [];
    try {
        if ($tage === 1 && ($f = sw_zg_feste($to))) $r['feste'] = $f;
        if ($b = sw_zg_festbericht($to, $tage)) $r['feste']['bericht'] = $b;   // SW-902
        if ($p = sw_zg_polizei($to, $tage)) $r['polizei'] = $p;
    } catch (Throwable $e) { error_log('[SW zeitung-gassen] ' . $e->getMessage()); }
    return $r;
}

/** Geschichte für die Themenmischung (sw_build_buntes): ab 5 Diebstählen am Tag (15 in der Woche) oder 3 Festnahmen. */
function sw_zg_geschichte($db, array $n, int $from, int $to, bool $woche): ?array {
    if (!sw_zg_aktiv()) return null;
    $tage = max(1, (int) round(($to - $from) / DAY_IN_SECONDS));
    $p = sw_zg_polizei($to, $tage);
    if (!$p) return null;
    $span = $woche ? 'in dieser Woche' : 'in 24 Stunden';
    $n_ = fn($v) => number_format_i18n((int) $v);
    if ($p['diebstahl'] >= ($woche ? 15 : 5)) {
        $kern = sprintf('Taschendiebe griffen %s %s-mal zu und erbeuteten zusammen %s.', $span, $n_($p['diebstahl']), $p['beute'])
            . (!empty($p['ort']) ? sprintf(' Am dreistesten trieben sie es rund um %s (%s Fälle).', $p['ort']['name'], $n_($p['ort']['faelle'])) : '')
            . (!empty($p['coup']) ? sprintf(' Den größten Fang machte %s: %s aus der Tasche von %s%s.', $p['coup']['dieb'], $p['coup']['betrag'], $p['coup']['opfer'],
                $p['coup']['ort'] !== '' ? ' in ' . $p['coup']['ort'] : '') : '')
            . ($p['gefasst'] ? sprintf(' Die Stadtwache stellte oder verhaftete %s Diebe.', $n_($p['gefasst'])) : ' Gefasst wurde niemand.');
        $art = 'Taschendiebe';
        $wert = 5 + min(2.5, $p['diebstahl'] / ($woche ? 120 : 40)) + (!empty($p['coup']) && $p['coup']['kupfer'] >= 10000 ? 1 : 0);
    } elseif ($p['gefasst'] >= 3) {
        $kern = sprintf('Die Stadtwache stellte oder verhaftete %s %s Diebe.', $span, $n_($p['gefasst']))
            . ($p['diebstahl'] ? sprintf(' Taschendiebe griffen %s-mal zu und erbeuteten %s.', $n_($p['diebstahl']), $p['beute']) : '');
        $art = 'Stadtwache greift durch';
        $wert = 5 + min(2.0, $p['gefasst'] / ($woche ? 30 : 10));
    } else {
        return null;
    }
    $bes = [];
    if (!empty($p['gesucht'])) $bes[] = sprintf('Am höchsten gesucht: %s, %s Taten, %s Kopfgeld ausgesetzt (Steckbrief am Kopfgeldbrett)', $p['gesucht']['name'], $n_($p['gesucht']['taten']), $p['gesucht']['kopfgeld']);
    if ($p['wegezoll']) $bes[] = sprintf('%s Reisende mussten Wegelagerern Wegezoll zahlen', $n_($p['wegezoll']));
    if ($p['gesindel']) $bes[] = sprintf('%s Bewohner gelten seither als Gesindel', $n_($p['gesindel']));
    $namen = array_values(array_filter([$p['coup']['dieb'] ?? '', $p['coup']['opfer'] ?? '', $p['gesucht']['name'] ?? '']));
    return ['key' => 'krimi:' . ($art === 'Taschendiebe' ? 'taschendiebe' : 'stadtwache'), 'art' => $art, 'wert' => round($wert, 1), 'kern' => $kern,
        'besonderes' => $bes, 'namen' => $namen, 'ort' => (string) ($p['ort']['name'] ?? '')];
}

function sw_zg_zeilen(array $p): array {
    $z = [];
    $n_ = fn($v) => number_format_i18n((int) $v);
    if ($p['diebstahl']) $z[] = ['Taschendiebstähle', $n_($p['diebstahl']) . ' · ' . $p['beute']];
    if ($p['wegezoll']) $z[] = ['Wegezoll erpresst', $n_($p['wegezoll']) . ' · ' . $p['zoll']];
    $z[] = ['Gestellt oder verhaftet', $n_($p['gefasst'])];
    if (!empty($p['ort'])) $z[] = ['Am dreistesten', $p['ort']['name'] . ' (' . $n_($p['ort']['faelle']) . ')'];
    return $z;
}

function sw_zg_satz(array $p): string {
    $s = [];
    if (!empty($p['coup'])) $s[] = 'Größter Fang: ' . $p['coup']['dieb'] . ' erleichterte ' . $p['coup']['opfer'] . ' um ' . $p['coup']['betrag'] . ($p['coup']['ort'] !== '' ? ' in ' . $p['coup']['ort'] : '') . '.';
    if (!empty($p['gesucht'])) $s[] = 'Höchstgesucht: ' . $p['gesucht']['name'] . ' – ' . $p['gesucht']['kopfgeld'] . ' Kopfgeld.';
    if ($p['gesindel']) $s[] = ($p['gesindel'] === 1 ? 'Ein Bewohner gilt' : number_format_i18n($p['gesindel']) . ' Bewohner gelten') . ' jetzt als Gesindel.';
    return implode(' ', $s);
}

/** Kästen im Build (Spalte mit Goblin-Tipp und Rubriken); Daten aus den gespeicherten Satzdaten. */
function sw_zg_build_html(array $rub): string {
    $e = fn($s) => esc_html((string) $s);
    $h = '';
    $f = (array) ($rub['feste'] ?? []);
    if ($f) {
        $tr = '';
        foreach ((array) ($f['laeuft'] ?? []) as $x) $tr .= '<tr><td><b>' . $e($x['name']) . '</b></td><td class="z">bis ' . $e($x['kurz'] ?? $x['bis']) . '</td></tr>';
        foreach ((array) ($f['bald'] ?? []) as $x) $tr .= '<tr><td>' . $e($x['name']) . '</td><td class="z">ab ' . $e($x['kurz'] ?? $x['ab']) . '</td></tr>';
        $h .= '<aside class="rahmen rub feste"><h3>Feste &amp; Turniere</h3>'
            . ($tr === '' ? '' : (!empty($f['laeuft']) ? '<p class="kicker rot">Jetzt feiern – das Kartell hat Festwaren!</p>' : '<p class="kicker rot">Bald geht’s los – Vorräte rechtzeitig kaufen!</p>'))
            . ($tr !== '' ? '<table class="boerse">' . $tr . '</table>' : '') . (!empty($f['bericht']) ? '<p class="ohne">' . $e(sw_zg_fest_satz((array) $f['bericht'])) . '</p>' : '')   // SW-902
            . '<p class="ohne mehr"><a href="' . esc_url(home_url('/kalender/')) . '">☞ Alle Termine im Kalender</a></p></aside>';
    }
    $p = (array) ($rub['polizei'] ?? []);
    if ($p) {
        $tr = implode('', array_map(fn($z) => '<tr><td>' . $e($z[0]) . '</td><td class="z">' . $e($z[1]) . '</td></tr>', sw_zg_zeilen($p)));
        $satz = sw_zg_satz($p);
        $h .= '<aside class="rahmen rub polizei"><h3>Polizeibericht</h3><p class="kicker rot">Die Stadtwache meldet, seit gestern:</p>'
            . '<table class="boerse">' . $tr . '</table>' . ($satz !== '' ? '<p class="ohne">' . $e($satz) . '</p>' : '')
            . '<p class="ohne mehr"><a href="' . esc_url(home_url('/kopfgeld/#diebe')) . '">☞ Gesuchte Diebe am Kopfgeldbrett</a></p></aside>';
    }
    return $h !== '' ? '<div class="build-rubriken">' . $h . '</div>' : '';
}

/** SW-902: So feierte Azeroth – Kasten der Sonntagsausgabe. */
function sw_zg_sonntag_fest_html(array $b): string {
    if (!$b) return '';
    $namen = (array) ($b['namen'] ?? []);
    return '<section class="sp"><p class="ohne">' . esc_html(sw_zg_fest_satz($b) . ($namen ? ' Unter den Gästen: ' . implode(', ', $namen) . '.' : '')) . '</p></section>';
}

/** Polizeibericht der Woche in der Sonntagsausgabe. */
function sw_zg_sonntag_html(array $p): string {
    if (!$p) return '';
    $e = fn($s) => esc_html((string) $s);
    $tr = implode('', array_map(fn($z) => '<tr><td>' . $e($z[0]) . '</td><td>' . $e($z[1]) . '</td></tr>', sw_zg_zeilen($p)));
    $satz = sw_zg_satz($p);
    return '<section class="sp sp2"><div><div class="tafel"><h4>Die Woche der Stadtwache</h4><table>' . $tr . '</table></div></div>'
        . '<div>' . ($satz !== '' ? '<p class="ohne">' . $e($satz) . '</p>' : '')
        . '<p class="hinweis-klein ohne">Wer einen Dieb im Spiel ins Ziel nimmt und <b>.stellen</b> tippt, bekommt das Kopfgeld; die Beute geht an die Bestohlenen zurück. '
        . '<a href="' . esc_url(home_url('/kopfgeld/#diebe')) . '">☞ Gesuchte Diebe</a></p></div></section>';
}
