<?php
/*
 * Funktion „kodex“: der Lore-Kodex aus dem Spiel zum Nachlesen ([sw_kodex], Seite /kodex/), nur für angemeldete Spieler.
 *
 * Daten aus mod-lore-codex: Einträge in acore_world.mod_lore_codex_entry / _part / _related / _trigger / _zone_name
 * (deutsch über i18n/deDE/lore_codex.sql), Entdeckungen je Charakter in acore_characters.mod_lore_codex_discovered / _part.
 * Wie im Spiel steht hier nur, was die eigenen Charaktere entdeckt haben; Unentdecktes erscheint als „???“ mit Hinweis.
 * Text eines Eintrags wie im Modul (LoreCodexData.cpp Compose): Grundtext, dann jeder Teil, der nicht erst verdient werden
 * muss oder schon verdient ist – nur Teile, die zur Fortschritts-Stufe passen. mod-individual-progression läuft hier nicht,
 * darum gilt wie im Modul ohne Fortschritt immer Stufe 18.
 */
defined('ABSPATH') || exit;

const SW_KX_STATE = 18;
const SW_KX_ALLIANZ = [1, 3, 4, 7, 11]; // Völker der Allianz (Rest: Horde)
// Abschnitte wie im Addon: Schlüssel => [Überschrift, Arten, nach Gebiet gruppieren]
const SW_KX_TABS = [
    'orte'         => ['Orte und Gebiete', [0, 1], true],
    'personen'     => ['Personen', [2], true],
    'voelker'      => ['Völker und Fraktionen', [4], false],
    'geschichte'   => ['Geschichte', [5], false],
    'erzaehlungen' => ['Erzählungen', [3], true],
];
const SW_KX_HINTS = [
    0 => 'Reise nach %s, um mehr über dieses Land zu erfahren.',
    1 => 'Erkunde %s, um diesen Ort zu entdecken.',
    2 => 'Triff die Leute in %s, um mehr zu erfahren.',
    3 => 'Erlebe die Ereignisse in %s, um diese Geschichte aufzudecken.',
];
const SW_KX_HINT_ANYWHERE = 'Erkunde weiter die Welt, um mehr zu erfahren.';

add_action('wp_enqueue_scripts', function () {
    if (!is_page('kodex') || !sw_sw_on('kodex')) return;
    wp_enqueue_style('sw-kodex', sw_sw_asset('kodex.css'), [], null);
    wp_enqueue_script('sw-kodex', sw_sw_asset('kodex.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
});

// ---------------------------------------------------------------- Daten
/** Alle Einträge samt Teilen, Querverweisen und Gebietsnamen; null, wenn das Modul (noch) keine Tabellen hat. */
function sw_kx_inhalt($db): ?array {
    $n = sw_lm_db_names();
    $e = [];
    foreach (sw_lm_rows($db, "SELECT ID, Kind, Zone, SortOrder, Faction, Title, Body, Hint FROM {$n['world']}.mod_lore_codex_entry") as $r) {
        $e[(int) $r['ID']] = ['k' => (int) $r['Kind'], 'z' => (int) $r['Zone'], 's' => (int) $r['SortOrder'], 'f' => (int) $r['Faction'],
            't' => (string) $r['Title'], 'b' => (string) $r['Body'], 'h' => trim((string) $r['Hint']), 'p' => [], 'r' => []];
    }
    if (!$e) return null;
    $verdient = [];
    foreach (sw_lm_rows($db, "SELECT DISTINCT Entry, Part FROM {$n['world']}.mod_lore_codex_trigger WHERE Part > 0") as $r) {
        $verdient[(int) $r['Entry'] . ':' . (int) $r['Part']] = true;
    }
    foreach (sw_lm_rows($db, "SELECT Entry, Part, MinState, MaxState, Body FROM {$n['world']}.mod_lore_codex_part ORDER BY Entry, Part") as $r) {
        $id = (int) $r['Entry'];
        if (!isset($e[$id]) || SW_KX_STATE < (int) $r['MinState'] || SW_KX_STATE > (int) $r['MaxState']) continue;
        $e[$id]['p'][] = [(int) $r['Part'], isset($verdient[$id . ':' . (int) $r['Part']]), (string) $r['Body']];
    }
    foreach (sw_lm_rows($db, "SELECT Entry, Related FROM {$n['world']}.mod_lore_codex_related ORDER BY Entry, SortOrder") as $r) {
        if (isset($e[(int) $r['Entry']], $e[(int) $r['Related']])) $e[(int) $r['Entry']]['r'][] = (int) $r['Related'];
    }
    $zonen = [];
    foreach (sw_lm_rows($db, "SELECT Zone, Name FROM {$n['world']}.mod_lore_codex_zone_name") as $r) $zonen[(int) $r['Zone']] = (string) $r['Name'];
    return ['e' => $e, 'z' => $zonen];
}

/** Eigene Charaktere des Angemeldeten (Spielkonto = WordPress-Login) mit Zahl ihrer Entdeckungen, meiste zuerst. */
function sw_kx_helden($db): array {
    if (!is_user_logged_in()) return [];
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.level,
            (SELECT COUNT(*) FROM {$n['char']}.mod_lore_codex_discovered d WHERE d.guid = c.guid) AS anzahl
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) = UPPER('$login') AND UPPER(a.username) NOT LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL
        ORDER BY anzahl DESC, c.level DESC LIMIT 20") as $r) {
        $out[(string) $r['name']] = $r;
    }
    return $out;
}

// ---------------------------------------------------------------- Ausgabe
function sw_kx_zone(array $inh, int $z): string {
    if (!$z) return '';
    if (isset($inh['z'][$z])) return $inh['z'][$z];
    return function_exists('sw_p_area') ? (string) sw_p_area($z) : '';
}

function sw_kx_hint(array $inh, array $e): string {
    if ($e['h'] !== '') return $e['h'];
    $zone = sw_kx_zone($inh, $e['z']);
    return ($zone !== '' && isset(SW_KX_HINTS[$e['k']])) ? sprintf(SW_KX_HINTS[$e['k']], $zone) : SW_KX_HINT_ANYWHERE;
}

function sw_kx_sub(array $inh, array $e): string {
    $zone = sw_kx_zone($inh, $e['z']);
    switch ($e['k']) {
        case 0: return 'Gebiet';
        case 1: return $zone !== '' ? 'Ort in ' . $zone : 'Ort';
        case 2: return $zone !== '' ? 'Person · ' . $zone : 'Person';
        case 3: return $zone !== '' ? 'Erzählung in ' . $zone : 'Erzählung';
        case 4: return 'Volk oder Fraktion';
        case 5: return 'Geschichte';
    }
    return '';
}

function sw_kx_text(string $t): string {
    $out = '';
    foreach (preg_split('/\n\s*\n/', trim($t)) as $p) {
        if (trim($p) !== '') $out .= '<p>' . nl2br(esc_html(trim($p)), false) . '</p>';
    }
    return $out;
}

/** Ein entdeckter Eintrag zum Aufklappen. */
function sw_kx_eintrag(array $inh, int $id, array $known, array $kparts): string {
    $e = $inh['e'][$id];
    $text = $e['b'];
    $mehr = false;
    foreach ($e['p'] as [$part, $earned, $body]) {
        $has = !$earned || isset($kparts[$id . ':' . $part]);
        if ($has) $text .= "\n\n" . $body;
        else $mehr = true;
    }
    $when = (int) $known[$id];
    $neu = $when && $when > time() - 3 * DAY_IN_SECONDS;
    $h = '<details class="kx-entry" id="e' . $id . '"><summary><span class="kx-t">' . esc_html($e['t']) . '</span>'
        . ($neu ? '<span class="kx-new">Neu</span>' : '') . '<span class="kx-sub">' . esc_html(sw_kx_sub($inh, $e)) . '</span></summary>'
        . '<div class="kx-body">' . sw_kx_text($text);
    if ($mehr) $h .= '<p class="kx-more">Es gibt noch mehr zu erfahren.</p>';
    $meta = [];
    if ($e['h'] !== '') $meta[] = esc_html($e['h']);
    if ($when) $meta[] = 'Entdeckt am ' . esc_html(wp_date('j. F Y', $when));
    if ($meta) $h .= '<p class="kx-meta">' . implode(' · ', $meta) . '</p>';
    if ($e['r']) {
        $links = [];
        foreach ($e['r'] as $rid) {
            $links[] = isset($known[$rid]) ? '<a href="#e' . $rid . '">' . esc_html($inh['e'][$rid]['t']) . '</a>'
                : '<span class="kx-q" title="Noch nicht entdeckt">???</span>';
        }
        $h .= '<p class="kx-rel"><span>Siehe auch:</span> ' . implode(' · ', $links) . '</p>';
    }
    return $h . '</div></details>';
}

/** Unentdeckte als „???“ mit Hinweis; gleichlautende Hinweise zusammengefasst. */
function sw_kx_gesperrt(array $inh, array $ids, string $wort = 'Einträge'): string {
    if (!$ids) return '';
    $hints = [];
    foreach ($ids as $id) {
        $hint = sw_kx_hint($inh, $inh['e'][$id]);
        $hints[$hint] = ($hints[$hint] ?? 0) + 1;
    }
    $h = '<details class="kx-locked"><summary>' . count($ids) . ' ' . ($wort === 'Einträge' && count($ids) === 1 ? 'Eintrag' : $wort)
        . ' noch unentdeckt</summary><ul>';
    foreach ($hints as $hint => $anz) {
        $h .= '<li><span class="kx-q">???</span> ' . esc_html($hint) . ($anz > 1 ? ' <span class="sw-muted">(' . $anz . '×)</span>' : '') . '</li>';
    }
    return $h . '</ul></details>';
}

add_shortcode('sw_kodex', function () {
    $h = '<div class="sw-kodex">';
    $h .= '<p class="sw-lead">Alles, was deine Helden auf ihren Reisen über Azeroth erfahren haben – dieselben Einträge wie im Lore-Kodex '
        . 'im Spiel (<code>/codex</code>). Neue Einträge schalten sich frei, wenn du reist, den Leuten der Welt begegnest und an ihren Ereignissen teilnimmst.</p>';

    if (!is_user_logged_in()) {
        $back = home_url('/kodex/');
        return $h . '<div class="sw-notice kx-gate"><p><strong>Der Kodex gehört deinen Helden.</strong> Melde dich an, dann siehst du hier, '
            . 'was deine Charaktere schon entdeckt haben.</p><p><a class="wp-element-button" href="' . esc_url(wp_login_url($back)) . '">Anmelden</a> '
            . '<a href="' . esc_url(wp_registration_url()) . '">Noch kein Konto? Registrieren</a></p></div></div>';
    }
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    $inh = $db ? sw_kx_inhalt($db) : null;
    if (!$inh) return $h . '<p class="sw-notice">Der Kodex ist gerade nicht erreichbar. Versuch es später noch einmal.</p></div>';
    $helden = sw_kx_helden($db);
    if (!$helden) {
        return $h . (function_exists('sw_leer') ? sw_leer('held', ['text' => 'Erstelle im Spiel einen Helden – alles, was er entdeckt, steht danach hier.'])
            : '<p class="sw-notice">Dein Konto hat noch keinen Charakter. Erstelle im Spiel einen Helden – alles, was er entdeckt, steht danach hier.</p>') . '</div>';
    }
    $wahl = isset($_GET['held']) ? sanitize_text_field(wp_unslash($_GET['held'])) : '';
    $held = $helden[$wahl] ?? reset($helden);
    $guid = (int) $held['guid'];
    $fraktion = in_array((int) $held['race'], SW_KX_ALLIANZ, true) ? 1 : 2;

    $n = sw_lm_db_names();
    $known = [];
    foreach (sw_lm_rows($db, "SELECT entry, time FROM {$n['char']}.mod_lore_codex_discovered WHERE guid = $guid") as $r) {
        if (isset($inh['e'][(int) $r['entry']])) $known[(int) $r['entry']] = (int) $r['time'];
    }
    $kparts = [];
    foreach (sw_lm_rows($db, "SELECT entry, part FROM {$n['char']}.mod_lore_codex_discovered_part WHERE guid = $guid") as $r) {
        $kparts[(int) $r['entry'] . ':' . (int) $r['part']] = true;
    }
    // Was dieser Charakter überhaupt entdecken kann (Fraktion); Entdecktes zählt immer
    $alle = array_filter($inh['e'], fn($e, $id) => isset($known[$id]) || $e['f'] === 0 || $e['f'] === $fraktion, ARRAY_FILTER_USE_BOTH);

    // Charakterwahl und Fortschritt
    if (count($helden) > 1) {
        $h .= '<nav class="kx-helden" aria-label="Charakter wählen">';
        foreach ($helden as $name => $c) {
            $cur = (int) $c['guid'] === $guid;
            $h .= '<a href="' . esc_url(add_query_arg('held', rawurlencode($name), home_url('/kodex/'))) . '"' . ($cur ? ' aria-current="page"' : '') . '>'
                . esc_html($name) . ' <span>' . (int) $c['anzahl'] . '</span></a>';
        }
        $h .= '</nav>';
    }
    $total = count($alle);
    $anz = count($known);
    $h .= '<div class="kx-progress"><p><strong>' . esc_html($held['name']) . '</strong> hat <strong>' . number_format_i18n($anz) . '</strong> von '
        . number_format_i18n($total) . ' Einträgen entdeckt.</p><div class="kx-bar"><i style="width:' . ($total ? round(100 * $anz / $total, 1) : 0) . '%"></i></div></div>';

    if (!$known) {
        $h .= '<p class="sw-notice">' . esc_html($held['name']) . ' hat noch nichts entdeckt. Zieh los: Schon das nächste Gebiet, der nächste '
            . 'Questgeber oder ein besiegter Anführer kann einen Eintrag freischalten.</p>';
    }

    // Abschnitts-Navigation + Suche
    $tabs = [];
    foreach (SW_KX_TABS as $key => [$title, $kinds]) {
        $ids = array_keys(array_filter($alle, fn($e) => in_array($e['k'], $kinds, true)));
        if (!$ids) continue;
        $tabs[$key] = [$title, $kinds, SW_KX_TABS[$key][2], $ids, count(array_intersect_key(array_flip($ids), $known))];
    }
    if ($known) {
        $h .= '<div class="kx-tools"><input type="search" class="kx-search" placeholder="In deinen Entdeckungen suchen …" aria-label="Kodex durchsuchen">'
            . '<p class="kx-search-info sw-muted" aria-live="polite"></p></div>';
    }
    $h .= '<nav class="kx-tabs" aria-label="Abschnitte">';
    if ($known) $h .= '<a href="#kx-neueste">Neueste</a>';
    foreach ($tabs as $key => $t) $h .= '<a href="#kx-' . $key . '">' . esc_html($t[0]) . ' <span>' . $t[4] . '/' . count($t[3]) . '</span></a>';
    $h .= '</nav>';

    // Neueste Entdeckungen
    if ($known) {
        $neu = array_filter($known);
        arsort($neu);
        $neu = array_slice($neu, 0, 8, true);
        if ($neu) {
            $h .= '<section id="kx-neueste" class="kx-section"><h2>Neueste Entdeckungen</h2><ul class="kx-latest">';
            foreach ($neu as $id => $ts) {
                $h .= '<li><a href="#e' . $id . '">' . esc_html($inh['e'][$id]['t']) . '</a> <span class="sw-muted">'
                    . esc_html(sw_kx_sub($inh, $inh['e'][$id]) . ' · ' . wp_date('j. M', $ts)) . '</span></li>';
            }
            $h .= '</ul></section>';
        }
    }

    foreach ($tabs as $key => [$title, $kinds, $byZone, $ids, $cnt]) {
        $h .= '<section id="kx-' . $key . '" class="kx-section"><h2>' . esc_html($title) . ' <span class="sw-muted">' . $cnt . ' von ' . count($ids) . '</span></h2>';
        $sort = function (array $list) use ($inh) {
            usort($list, function ($a, $b) use ($inh) {
                $x = $inh['e'][$a]; $y = $inh['e'][$b];
                return [$x['k'], $x['s'], $x['t']] <=> [$y['k'], $y['s'], $y['t']];
            });
            return $list;
        };
        if ($byZone) {
            $groups = [];
            foreach ($ids as $id) $groups[$inh['e'][$id]['z']][] = $id;
            $offen = $leer = [];
            foreach ($groups as $z => $list) {
                $k = array_values(array_filter($list, fn($id) => isset($known[$id])));
                if ($k) $offen[$z] = $list; else $leer[$z] = $list;
            }
            uksort($offen, fn($a, $b) => strcoll(sw_kx_zone($inh, $a) ?: 'zzz', sw_kx_zone($inh, $b) ?: 'zzz'));
            foreach ($offen as $z => $list) {
                $list = $sort($list);
                $k = array_values(array_filter($list, fn($id) => isset($known[$id])));
                $l = array_values(array_filter($list, fn($id) => !isset($known[$id])));
                $h .= '<details class="kx-group"><summary><span class="kx-gname">' . esc_html(sw_kx_zone($inh, $z) ?: 'Anderswo') . '</span>'
                    . '<span class="kx-gcount">' . count($k) . ' von ' . count($list) . '</span></summary><div class="kx-glist">';
                foreach ($k as $id) $h .= sw_kx_eintrag($inh, $id, $known, $kparts);
                $h .= sw_kx_gesperrt($inh, $l) . '</div></details>';
            }
            if ($leer) {
                $namen = array_values(array_filter(array_map(fn($z) => sw_kx_zone($inh, $z), array_keys($leer))));
                sort($namen, SORT_LOCALE_STRING);
                $sum = array_sum(array_map('count', $leer));
                $h .= '<details class="kx-locked kx-unknown-zones"><summary>' . $sum . ' ' . ($sum === 1 ? 'Eintrag' : 'Einträge') . ' in '
                    . count($leer) . ' ' . (count($leer) === 1 ? 'Gebiet' : 'Gebieten') . ', in denen du hierzu noch nichts erfahren hast</summary>'
                    . '<p>' . esc_html(implode(' · ', $namen)) . '</p></details>';
            }
        } else {
            $list = $sort($ids);
            $k = array_values(array_filter($list, fn($id) => isset($known[$id])));
            $l = array_values(array_filter($list, fn($id) => !isset($known[$id])));
            if ($key === 'geschichte') {
                // Zeitleiste: Unentdecktes an seinem Platz in der Geschichte als „???“
                $h .= '<div class="kx-glist kx-timeline">';
                foreach ($list as $id) {
                    $h .= isset($known[$id]) ? sw_kx_eintrag($inh, $id, $known, $kparts)
                        : '<div class="kx-entry is-locked"><span class="kx-q">???</span> <span class="sw-muted">' . esc_html(sw_kx_hint($inh, $inh['e'][$id])) . '</span></div>';
                }
                $h .= '</div>';
            } else {
                $h .= '<div class="kx-glist">';
                foreach ($k as $id) $h .= sw_kx_eintrag($inh, $id, $known, $kparts);
                $h .= sw_kx_gesperrt($inh, $l) . '</div>';
            }
        }
        $h .= '</section>';
    }
    $h .= '<p class="sw-muted kx-foot">Im Spiel öffnest du den Kodex mit <code>/codex</code>. Hier erscheint jede Entdeckung, sobald dein Charakter sie gemacht hat.</p>';
    return $h . '</div>';
});
