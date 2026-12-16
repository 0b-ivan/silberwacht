<?php
/*
 * Leere Seiten: sw_leer('<thema>') liefert statt Nullen, „–“ und leerer Diagramme ein Bild mit Spruch
 * (z. B. Gedenkstätte ohne einen einzigen Tod, Zeitung vor der ersten Ausgabe).
 *   Texte und Bildaufträge: features/leer.json (Thema → titel, text, icon, stil, bild).
 *   Bild: theme-sw/features/leer/<thema>[-tbc|-wotlk]-<allianz|horde>.jpg (6 Fassungen, <thema>.jpg = Rückfall) – einmal erzeugt mit werkzeuge/leer-bilder.py (OpenRouter-Bildmodell), liegt im Repo.
 *   Fehlt das Bild, zeigt der Kasten das Spielsymbol (icon) auf dunklem Grund – sieht absichtlich aus, nie kaputt.
 *   Der Spruch liegt als Text über dem Bild (scharf, übersetzbar, ohne KI-Schreibfehler).
 * Aufruf: sw_leer('gedenkstaette') · sw_leer('zeitung', ['text' => '…', 'link' => [url, 'Beschriftung']]) · ['klein' => true] für Abschnitte.
 */
defined('ABSPATH') || exit;

/** Themen aus leer.json (einmal pro Aufruf gelesen). */
function sw_leer_themen(): array {
    static $t = null;
    if ($t === null) {
        $j = json_decode((string) @file_get_contents(__DIR__ . '/leer.json'), true);
        $t = is_array($j['themen'] ?? null) ? $j['themen'] : [];
    }
    return $t;
}

/** Volk für die Bildwahl: angemeldet das des höchsten eigenen Charakters; Gäste bekommen im Tageswechsel eine Fraktion
 *  und innerhalb davon reihum ein Volk (SW-725, SW-4). */
function sw_leer_volk(): int {
    static $v = null;
    if ($v !== null) return $v;
    $uid = get_current_user_id();
    $chars = $uid && function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    if ($chars) {
        usort($chars, fn($a, $b) => (int) $b['level'] <=> (int) $a['level']);
        return $v = (int) $chars[0]['race'];
    }
    $tag = (int) wp_date('z');
    $voelker = $tag % 2 ? [2, 5, 6, 8, 10] : [1, 3, 4, 7, 11];   // ungerade Tage Horde, gerade Allianz (wie bisher)
    return $v = $voelker[intdiv($tag, 2) % count($voelker)];
}

function sw_leer_fraktion(): string {
    $alli = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    return in_array(sw_leer_volk(), $alli, true) ? 'allianz' : 'horde';
}

/** Dateizusätze je Volk – Volksname oder Heimatstadt; vorhanden ist, was die Bildaufträge geliefert haben. */
const SW_LEER_VOLK = [
    1 => ['menschen', 'sturmwind'], 3 => ['zwerge', 'eisenschmiede'], 4 => ['nachtelfen', 'nachtelf', 'darnassus'],
    7 => ['gnome', 'eisenschmiede'], 11 => ['draenei', 'exodar'],
    2 => ['orcs', 'orgrimmar'], 5 => ['untote', 'unterstadt'], 6 => ['tauren', 'donnerfels'], 8 => ['trolle', 'orgrimmar'],
    10 => ['blutelfen', 'silbermond'],
];

/** URL des Bildes zu einem Thema ('' = keins da). Fassungen: <thema>[-tbc|-wotlk]-<volk|stadt>.jpg, dann
 *  <thema>[-tbc|-wotlk]-<allianz|horde>.jpg. Rückfall: Zeitalter ohne Fraktion, dann Fraktion, zuletzt <thema>.jpg. */
function sw_leer_bild(string $thema, ?int $volk = null): string {   // $volk nur zum Prüfen
    $za = function_exists('sw_zeitalter_slug') ? sw_zeitalter_slug() : 'classic';
    $z = $za !== 'classic' ? '-' . $za : '';
    $volk ??= sw_leer_volk();
    $fr = '-' . (in_array($volk, defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11], true) ? 'allianz' : 'horde');
    $volk = array_map(fn($n) => $z . '-' . $n, SW_LEER_VOLK[$volk] ?? []);
    foreach (array_unique([...$volk, $z . $fr, $z, $fr, '']) as $suffix) {
        $rel = 'leer/' . sanitize_key($thema) . $suffix . '.jpg';
        if (is_file(get_stylesheet_directory() . '/features/' . $rel)) return sw_sw_asset($rel);
    }
    return '';
}

function sw_leer(string $thema, array $x = []): string {
    $t = (sw_leer_themen()[$thema] ?? []) + ['titel' => '', 'text' => '', 'icon' => 'inv_misc_questionmark'];
    $titel = (string) ($x['titel'] ?? $t['titel']);
    $text = (string) ($x['text'] ?? $t['text']);
    $bild = sw_leer_bild($thema);
    wp_enqueue_style('sw-leer', sw_sw_asset('leer.css'), [], null);

    $h = '<figure class="sw-leer' . ($bild ? ' sw-leer--bild' : ' sw-leer--ohne') . (!empty($x['klein']) ? ' sw-leer--klein' : '') . '">';
    if ($bild) {
        $h .= '<img class="sw-leer-img" src="' . esc_url($bild) . '" alt="" width="1280" height="720" loading="lazy" decoding="async">';
    } else {
        $h .= '<span class="sw-leer-icon"><img src="' . esc_url(home_url('/zam/images/wow/icons/large/' . rawurlencode((string) $t['icon']) . '.jpg'))
            . '" alt="" width="56" height="56" loading="lazy"></span>';
    }
    $h .= '<figcaption>';
    if ($titel !== '') $h .= '<strong class="sw-leer-titel">' . esc_html($titel) . '</strong>';
    if ($text !== '') $h .= '<span class="sw-leer-text">' . esc_html($text) . '</span>';
    if (!empty($x['link'][0])) {
        $h .= '<a class="sw-leer-link" href="' . esc_url((string) $x['link'][0]) . '">' . esc_html((string) ($x['link'][1] ?? 'Mehr')) . ' →</a>';
    }
    return $h . '</figcaption></figure>';
}

// SW-734: Seiten mit HTML-Zwischenspeicher (Ehrenhalle, Gedenkstätte …) rufen sw_leer() bei einem Treffer nicht auf – dann fehlte
// leer.css, und der Leerzustand stand ungestaltet da („Die Sockel warten.Noch …“, loses Symbol). Darum an der Ausgabe erkennen.
add_filter('do_shortcode_tag', function ($out, $tag) {
    if (is_string($out) && strpos($out, 'sw-leer') !== false && !wp_style_is('sw-leer', 'enqueued'))
        wp_enqueue_style('sw-leer', sw_sw_asset('leer.css'), [], null);
    return $out;
}, 5, 2);

// Zeitung und Build vor der ersten Ausgabe: deren Hinweis („Die erste Ausgabe … erscheint …“) wird hier zum Bild –
// so bleiben sw-zeitung.php und sw-build.php unberührt. Ändert sich der Satz dort, bleibt einfach der alte Hinweis stehen.
add_filter('do_shortcode_tag', function ($out, $tag) {
    $thema = ['sw_zeitung_archiv' => 'zeitung', 'sw_build_archiv' => 'build'][$tag] ?? '';
    // Leeres Archiv = die Ausgabe des Shortcodes ist nur EIN Hinweis-Absatz – egal mit welchem Wortlaut (vorher hing es
    // am Satz „Die erste Ausgabe … erscheint …“; seit „Kurier nur sonntags“ stand dort ein anderer und das Bild fehlte).
    if ($thema === '' || !is_string($out)
        || !preg_match('~^<p class="sw-notice">(.*)</p>$~us', trim($out), $m) || stripos($m[1], '<p') !== false) return $out;
    $text = trim(html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES, 'UTF-8'));
    return sw_leer($thema, $text !== '' ? ['text' => $text] : []);
}, 10, 2);
