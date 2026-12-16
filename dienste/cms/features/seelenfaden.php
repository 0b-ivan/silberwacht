<?php
/*
 * Funktion „seelenfaden“ (SW-474, Seelenfaden Stufe 9, erster Teil): was die Bots fühlen, wollen und vorhaben.
 * Datenquelle: Weltserver, Playerbots 0138–0141 (acore_characters.sw_bot_wesen, sw_bot_gemuet, sw_bot_erlebnis,
 * sw_bot_ziel + sw_zielkatalog, sw_bot_absicht). Das CMS liest nur. Fehlen die Tabellen (Live vor dem Release) oder
 * ist Playerbots.BotAuction.Seelenfaden.Enable aus, bleibt alles leer.
 *  A) sw_sf_seele(): ein Bot als Daten – für das Bot-Fenster der Karte (sw-livemap.php), den Steckbrief und den
 *     KI-Gedanken der Karte (Stimmung, Absicht und Ziel färben ihn).
 *  B) Kasten „Gemüt, Wille und Ziele“ im Bot-Steckbrief (steckbriefe.php ruft sw_sf_kasten).
 * Erlebnisse mit echten Spielern (Namen im Text) sehen nur Angemeldete – wie Lebensglut und Tagebuch (entschieden 6.12.).
 * Das Tagebuch (Stufe 6) und die Hüter-Seite /hueter/ (Stufe 10) kommen später.
 */
defined('ABSPATH') || exit;

const SW_SF_WERTE = ['Ehre', 'Freiheit', 'Gilde und Gemeinschaft', 'Wissen', 'Reichtum', 'Glaube'];
// Züge −3…+3: [positiv, negativ] – nur deutliche (|v| ≥ 2) werden genannt, wie im Chat (pbc 0017)
const SW_SF_ZUEGE = ['mut' => ['mutig', 'vorsichtig'], 'gesellig' => ['gesellig', 'eigenbrötlerisch'],
    'fleiss' => ['fleißig', 'bequem'], 'gier' => ['aufs Gold aus', 'großzügig'], 'neugier' => ['neugierig', 'bodenständig']];
const SW_SF_KONTINENT = ['0' => 'Östliche Königreiche', '1' => 'Kalimdor', '530' => 'Scherbenwelt', '571' => 'Nordend'];
// SW-635: Anlass kommt als Du-Text für den Bot-Chat (Playerbots 0138 AnlassText) – für die Website in Er-Form,
// dazu, ob er die Laune hebt (+1) oder drückt (−1)
const SW_SF_ANLASS = [
    'du bist gestorben' => ['ist gestorben', -1],
    'ein Gegner der anderen Fraktion hat dich getötet' => ['wurde von einem Gegner der anderen Fraktion getötet', -1],
    'du bist eine Stufe aufgestiegen' => ['ist eine Stufe aufgestiegen', 1],
    'du hast einen Gegner der anderen Fraktion besiegt' => ['hat einen Gegner der anderen Fraktion besiegt', 1],
    'dir ist gerade etwas Gutes widerfahren (Geld, Hilfe oder Glück)' => ['hat Geld, Hilfe oder Glück erfahren', 1],
    'du hast einem Bedürftigen etwas gegeben' => ['hat einem Bedürftigen etwas gegeben', 1],
    'du hast gerade Geld oder Besitz verloren' => ['hat Geld oder Besitz verloren', -1],
    'man hat dich zu Unrecht beschuldigt' => ['wurde zu Unrecht beschuldigt', -1],
    'die Wache hat dich gefasst' => ['wurde von der Wache gefasst', -1],
    'du hast dir gerade auf krummem Weg Gold verschafft' => ['hat sich auf krummem Weg Gold verschafft', 0],
    'du bist ganz unten angekommen' => ['ist ganz unten angekommen', -1],
];

/** SW-635: Anlass in Er-Form, mit Hinweis, wenn er gegen die (langsam wandernde) Laune läuft. */
function sw_sf_anlass(string $du, float $laune): string {
    [$er, $wirkung] = SW_SF_ANLASS[$du] ?? [(string) preg_replace('/^(du |dir |man hat dich )/u', '', $du), 0];
    if ($wirkung > 0 && $laune < -2.5) $er .= ' – die Laune hebt sich langsam';
    elseif ($wirkung < 0 && $laune > 2.5) $er .= ' – die Laune trübt sich';
    return $er;
}

/** Liste in Worten: „a, b und c“. */
function sw_sf_liste(array $t): string {
    $t = array_values(array_filter($t, fn($x) => $x !== ''));
    if (count($t) < 2) return (string) ($t[0] ?? '');
    return implode(', ', array_slice($t, 0, -1)) . ' und ' . end($t);
}

/** Sätze des Willens sind männlich formuliert („an seinem Handwerk“) – für Bots in weiblicher Form umstellen. */
function sw_sf_sie(string $s, bool $sie): string {
    if (!$sie) return $s;
    $s = (string) preg_replace_callback('/\bsein(e|em|en|er|es)\b/u', fn($m) => 'ihr' . $m[1], $s);
    return (string) preg_replace('/\bihm\b/u', 'ihr', $s);
}

/** Gibt es die Tabellen schon? (je Verbindung einmal) */
function sw_sf_da($db): bool {
    static $da = null;
    if ($da !== null) return $da;
    $n = sw_lm_db_names();
    $schema = trim($n['char'], '`');
    $r = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . mysqli_real_escape_string($db, $schema)
        . "' AND TABLE_NAME IN ('sw_bot_gemuet', 'sw_bot_wesen')");
    return $da = (int) ($r[0]['n'] ?? 0) === 2;
}

/**
 * Ein Bot als Daten (leer, wenn es nichts gibt):
 *  gemuet  {text, worte[], stufe −2…2, laune, anlass, anlass_ts, ts}   stufe für die Farbe
 *  wesen   {zuege[], wert}
 *  ziele   [{ebene leben|woche, name, prozent, stand, seit, ende}]      aktive, dazu in 14 Tagen erreichte
 *  absicht {tat, warum, seit}                                         nur frisch (30 min) und nicht „wie gewohnt“
 *  erlebt  [{ts, text, wichtig}]                                       7 Tage, die wichtigsten vier
 *  heute   {vorhaben, satz, dauer}                                     Spieltag des Hüters (SW-470), nur für den Charakter des Tages
 */
function sw_sf_seele($db, int $guid, int $gender, bool $echte): array {
    if (!$db || $guid <= 0 || !sw_sf_da($db)) return [];
    $n = sw_lm_db_names();
    $c = $n['char'];
    $sie = $gender === 1;
    $jetzt = time();
    $out = [];

    $g = sw_lm_rows($db, "SELECT laune, zuversicht, spass, gesellig, anlass, anlass_ts, ts FROM $c.sw_bot_gemuet WHERE guid = $guid")[0] ?? null;
    if ($g) {
        $laune = (float) $g['laune'];
        $zuv = (float) $g['zuversicht'];
        $spass = (float) $g['spass'];
        $ges = (float) $g['gesellig'];
        // SW-635: Stimmung (Laune, Zuversicht) und Umstände (Abwechslung, Gesellschaft) sind getrennte Werte. Zeigen sie
        // in verschiedene Richtungen, verbindet „aber“ sie („schlecht gelaunt – aber unter Freunden“), statt sie
        // als eine Reihe zu lesen. Spaß steigt durch neue Gebiete, Quests und Dungeons: „erlebt viel“, nicht „Tatendrang“.
        $st = []; $um = []; $stPol = 0; $umPol = 0;
        if ($laune >= 6) { $st[] = 'bester Laune'; $stPol++; }
        elseif ($laune >= 2.5) { $st[] = 'gut gelaunt'; $stPol++; }
        elseif ($laune <= -6) { $st[] = 'niedergeschlagen'; $stPol--; }
        elseif ($laune <= -2.5) { $st[] = 'schlecht gelaunt'; $stPol--; }
        if ($zuv >= 4) { $st[] = 'zuversichtlich'; $stPol++; }
        elseif ($zuv <= -4) { $st[] = 'entmutigt'; $stPol--; }
        if ($spass < 20) { $um[] = 'gelangweilt'; $umPol--; }
        elseif ($spass > 85) { $um[] = 'erlebt viel'; $umPol++; }
        if ($ges < 20) { $um[] = 'einsam'; $umPol--; }
        elseif ($ges > 85) { $um[] = 'unter Freunden'; $umPol++; }
        $w = array_merge($st, $um);
        $text = $w ? sw_sf_liste($w) : 'ausgeglichen';
        if ($st && $um && $stPol * $umPol < 0) $text = sw_sf_liste($st) . ' – aber ' . sw_sf_liste($um);
        $out['gemuet'] = ['text' => $text, 'worte' => $w,
            'stufe' => $laune >= 6 ? 2 : ($laune >= 2.5 ? 1 : ($laune <= -6 ? -2 : ($laune <= -2.5 ? -1 : 0))),
            'laune' => round($laune, 1), 'ts' => (int) $g['ts']];
        $ats = (int) $g['anlass_ts'];
        if ((string) $g['anlass'] !== '' && $ats > 0 && $jetzt - $ats <= 3600) {
            $out['gemuet']['anlass'] = sw_sf_sie(sw_sf_anlass((string) $g['anlass'], $laune), $sie);
            $out['gemuet']['anlass_ts'] = $ats;
        }
    }

    $we = sw_lm_rows($db, "SELECT mut, gesellig, fleiss, gier, neugier, wert FROM $c.sw_bot_wesen WHERE guid = $guid")[0] ?? null;
    if ($we) {
        $z = [];
        foreach (SW_SF_ZUEGE as $k => [$plus, $minus]) {
            $v = (int) $we[$k];
            if ($v >= 2) $z[] = ($v >= 3 ? 'sehr ' : '') . $plus;
            elseif ($v <= -2) $z[] = ($v <= -3 ? 'sehr ' : '') . $minus;
        }
        $out['wesen'] = ['zuege' => $z, 'wert' => SW_SF_WERTE[(int) $we['wert']] ?? 'Ehre'];
    }

    $ziele = [];
    foreach (sw_lm_rows($db, "SELECT b.ebene, b.katalog, b.param, b.fortschritt, b.stand, b.seit, b.ende, k.name
            FROM $c.sw_bot_ziel b JOIN $c.sw_zielkatalog k ON k.id = b.katalog
            WHERE b.guid = $guid AND (b.stand = 'aktiv' OR (b.stand = 'erreicht' AND b.ende >= $jetzt - 14 * 86400))
            ORDER BY b.stand = 'aktiv' DESC, b.ebene, b.ende DESC LIMIT 4") as $r) {
        $name = (string) $r['name'];
        if ($r['katalog'] === 'E1' && isset(SW_SF_KONTINENT[(string) $r['param']])) $name .= ' (' . SW_SF_KONTINENT[(string) $r['param']] . ')';
        $ziele[] = ['ebene' => (string) $r['ebene'], 'name' => $name, 'prozent' => (int) $r['fortschritt'], 'stand' => (string) $r['stand'],
            'seit' => (int) $r['seit'], 'ende' => (int) $r['ende']];
    }
    if ($ziele) $out['ziele'] = $ziele;

    $a = sw_lm_rows($db, "SELECT absicht, text, seit FROM $c.sw_bot_absicht
        WHERE guid = $guid AND absicht <> 'gewohnt' AND text <> '' AND aktualisiert >= $jetzt - 1800")[0] ?? null;
    if ($a) {
        [$tat, $warum] = array_pad(explode(' – ', sw_sf_sie((string) $a['text'], $sie), 2), 2, '');
        $out['absicht'] = ['tat' => $tat, 'warum' => $warum, 'seit' => (int) $a['seit']];
    }

    if (function_exists('sw_sph_heute_von') && ($h = sw_sph_heute_von($guid)) && $h['dauer'] !== 'pause') $out['heute'] = $h;

    $er = sw_lm_rows($db, "SELECT zeit, wichtig, text FROM $c.sw_bot_erlebnis WHERE guid = $guid AND zeit >= $jetzt - 7 * 86400 AND text <> ''"
        . ($echte ? '' : ' AND partner_echt = 0') . ' ORDER BY wichtig DESC, zeit DESC LIMIT 4');
    if ($er) {
        usort($er, fn($x, $y) => (int) $y['zeit'] <=> (int) $x['zeit']);
        $out['erlebt'] = array_map(fn($r) => ['ts' => (int) $r['zeit'], 'text' => sw_sf_sie((string) $r['text'], $sie),
            'wichtig' => (int) $r['wichtig']], $er);
    }
    return $out;
}

/** Fakten für den KI-Gedanken der Karte (nur Wörter, keine Zahlen). */
function sw_sf_gedanke_fakten(array $s): array {
    $f = [];
    if (!empty($s['gemuet'])) $f['stimmung'] = $s['gemuet']['text'] . (!empty($s['gemuet']['anlass']) ? ' – eben: ' . $s['gemuet']['anlass'] : '');
    if (!empty($s['absicht'])) $f['tut_gerade'] = trim($s['absicht']['tat'] . ($s['absicht']['warum'] !== '' ? ', weil: ' . $s['absicht']['warum'] : ''));
    foreach ($s['ziele'] ?? [] as $z) {
        if ($z['stand'] !== 'aktiv') continue;
        $f[$z['ebene'] === 'leben' ? 'lebensziel' : 'wochenziel'] = $z['name'];
    }
    if (!empty($s['wesen'])) $f['am_wichtigsten'] = $s['wesen']['wert'];
    if (!empty($s['heute'])) $f['vorhaben_heute'] = $s['heute']['satz'];
    return $f;
}

/** Stand eines Ziels in Worten (wie im Chat). */
function sw_sf_stand(int $pz): string {
    return $pz >= 75 ? 'fast geschafft' : ($pz >= 50 ? 'gut die Hälfte' : ($pz >= 20 ? 'auf dem Weg' : 'noch am Anfang'));
}

/** Kasten im Bot-Steckbrief (leer ohne Daten oder wenn die Funktion aus ist). */
function sw_sf_kasten($db, array $c): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('seelenfaden') || !$db) return '';
    $sie = (int) $c['gender'] === 1;
    $s = sw_sf_seele($db, (int) $c['guid'], (int) $c['gender'], is_user_logged_in());
    if (!$s) return '';
    $name = esc_html((string) $c['name']);
    $h = '<section class="sw-sb-sec gsf-kasten"><h3>Gemüt, Wille und Ziele</h3><dl class="gsf-fakten">';
    if (!empty($s['gemuet'])) {
        $g = $s['gemuet'];
        $h .= '<dt>Stimmung</dt><dd><span class="gsf-punkt gsf-st' . ((int) $g['stufe'] + 2) . '" aria-hidden="true"></span>'
            . esc_html(ucfirst($g['text']))
            . (!empty($g['anlass']) ? '<span class="gsf-anlass">eben: ' . esc_html($g['anlass']) . ' <small>(vor ' . esc_html(human_time_diff((int) $g['anlass_ts'], time())) . ')</small></span>' : '')
            . '</dd>';
    }
    if (!empty($s['heute'])) {
        $d = ['kurz' => 'kurze Runde', 'lang' => 'langer Tag'][$s['heute']['dauer']] ?? '';
        $h .= '<dt>Heute</dt><dd>' . esc_html(ucfirst($s['heute']['satz'])) . ($d !== '' ? ' <small class="sw-muted">' . esc_html($d) . '</small>' : '') . '</dd>';
    }
    if (!empty($s['absicht'])) {
        $a = $s['absicht'];
        $h .= '<dt>Gerade</dt><dd><b>' . esc_html(ucfirst($a['tat'])) . '</b>'
            . ($a['warum'] !== '' ? '<span class="gsf-warum">' . esc_html($a['warum']) . '</span>' : '') . '</dd>';
    }
    foreach ($s['ziele'] ?? [] as $z) {
        $pz = max(0, min(100, (int) $z['prozent']));
        $label = $z['stand'] === 'erreicht' ? 'Erreicht' : ($z['ebene'] === 'leben' ? 'Lebensziel' : 'Diese Woche');
        $h .= '<dt>' . $label . '</dt><dd>' . esc_html($z['name'])
            . ($z['stand'] === 'aktiv'
                ? '<span class="gsf-balken" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pz . '" title="' . $pz . ' %"><i style="width:' . $pz . '%"></i></span>'
                  . '<small class="sw-muted">' . esc_html(sw_sf_stand($pz)) . ($z['seit'] ? ', seit ' . esc_html(human_time_diff((int) $z['seit'], time())) : '') . '</small>'
                : ' <small class="sw-muted">vor ' . esc_html(human_time_diff((int) $z['ende'], time())) . '</small>')
            . '</dd>';
    }
    if (!empty($s['wesen'])) {
        $w = $s['wesen'];
        $h .= '<dt>Von Natur aus</dt><dd>' . esc_html($w['zuege'] ? sw_sf_liste($w['zuege']) : 'ausgeglichen')
            . '<span class="gsf-warum">am wichtigsten ist ' . ($sie ? 'ihr' : 'ihm') . ' ' . esc_html($w['wert']) . '</span></dd>';
    }
    $h .= '</dl>';
    if (!empty($s['erlebt'])) {
        $h .= '<h4 class="gsf-h4">Was ' . $name . ' diese Woche bewegt hat</h4><ul class="gsf-erlebt">';
        foreach ($s['erlebt'] as $e) {
            $h .= '<li class="gsf-w' . min(9, max(1, (int) $e['wichtig'])) . '">' . esc_html($e['text'])
                . ' <small class="sw-muted">vor ' . esc_html(human_time_diff((int) $e['ts'], time())) . '</small></li>';
        }
        $h .= '</ul>';
    }
    $h .= '<p class="sw-muted sw-sb-small">' . $name . ' entscheidet selbst, was ' . ($sie ? 'sie' : 'er')
        . ' als Nächstes tut – nach Stimmung, Wesen und Zielen. Nichts davon ist ausgedacht: Es sind die Werte aus der Welt.</p></section>';
    return $h;
}

require_once __DIR__ . '/seelenfaden-tagebuch.php';   // Stufe 6 (SW-471): Tagebuch der Bots
