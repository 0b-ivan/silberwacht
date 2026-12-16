<?php
/**
 * Silberwacht – Funktion „fehlerseite“: eigene 404-Seite „Du hast dich verlaufen …“ mit Suchfeld und Wegweisern.
 * Methode: Filter get_block_templates – im 404-Block-Template (twentytwentyfive, Kind „sw“) wird nur das Muster
 * twentytwentyfive/hidden-404 durch eigenes HTML ersetzt; Kopf- und Fußbereich des Themes bleiben unverändert.
 * Hintergrund: echter Kartenausschnitt einer Zone (Kacheln der Weltkarte, gecacht in uploads/sw-404/), Symbole lokal unter /zam/ (werkzeuge/zam_lokal_mehr.py).
 * Wirkt nur, wenn sw_sw_on('fehlerseite'), sonst die alte 404-Seite.
 */
defined('ABSPATH') || exit;

const SW_FS_PATTERN = '<!-- wp:pattern {"slug":"twentytwentyfive/hidden-404"} /-->';

if (!function_exists('sw_pf_enqueue')) {
    function sw_pf_enqueue(): void {
        wp_enqueue_style('sw-pflicht', sw_sw_asset('pflicht.css'), [], null);
    }
}

function sw_fs_active(): bool {
    return !is_admin() && did_action('template_redirect') && is_404() && sw_sw_on('fehlerseite');
}

add_filter('get_block_templates', function ($templates, $query, $type) {
    if ($type !== 'wp_template' || !is_array($templates) || !sw_fs_active()) return $templates;
    foreach ($templates as $t) {
        if ($t instanceof WP_Block_Template && $t->slug === '404') $t->content = sw_fs_template((string) $t->content);
    }
    return $templates;
}, 20, 3);

add_action('wp_enqueue_scripts', function () {
    if (sw_fs_active()) sw_pf_enqueue();
});

/** Muster im Template ersetzen; ist es nicht da (Template geändert), Kopf und Fuß übernehmen und dazwischen die Seite setzen. */
function sw_fs_template(string $content): string {
    $block = "<!-- wp:html -->\n" . sw_fs_html() . "\n<!-- /wp:html -->";
    if (strpos($content, SW_FS_PATTERN) !== false) {
        return str_replace(SW_FS_PATTERN, $block, $content);
    }
    if (preg_match('#<!-- wp:template-part \{[^}]*"slug":"header"[^}]*\} /-->#', $content, $hd)
        && preg_match('#<!-- wp:template-part \{[^}]*"slug":"footer"[^}]*\} /-->#', $content, $ft)) {
        return $hd[0] . "\n\n<!-- wp:group {\"tagName\":\"main\",\"style\":{\"spacing\":{\"padding\":{\"top\":\"var:preset|spacing|50\",\"bottom\":\"var:preset|spacing|50\",\"left\":\"var:preset|spacing|50\",\"right\":\"var:preset|spacing|50\"}}},\"layout\":{\"type\":\"default\"}} -->\n"
            . '<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--50)">'
            . "\n" . $block . "\n</main>\n<!-- /wp:group -->\n\n" . $ft[0];
    }
    return $content; // lieber die alte Seite als eine kaputte
}

/** WoW-Symbol, lokal unter /zam/ (daten/zam-lokal, werkzeuge/zam_lokal_mehr.py; fehlende → Fragezeichen). */
function sw_fs_icon(string $name, string $class = 'sw-pf-ico', string $size = 'large'): string {
    return '<img class="' . esc_attr($class) . '" src="' . esc_url(home_url('/zam/images/wow/icons/' . $size . '/' . $name . '.jpg'))
        . '" alt="" width="56" height="56" loading="lazy" decoding="async">';
}

/**
 * Hintergrund: echter Kartenausschnitt einer Zone aus den Kacheln der Weltkarte (zoom 5, 1200×600), einmal pro Zone
 * mit GD zusammengesetzt und unter uploads/sw-404/ abgelegt. Liefert [URL, Zonenname] oder null.
 */
function sw_fs_backdrop(string $path): ?array {
    $meta = function_exists('sw_p_meta') ? sw_p_meta() : [];
    // Kartenausschnitt aus der Welt des Zeitalters: Classic Azeroth, TBC Scherbenwelt, WotLK Nordend
    $karten = ['classic' => [0, 1], 'tbc' => [530], 'wotlk' => [571]][sw_fs_era()];
    $zones = array_values(array_filter($meta['zones'] ?? [], fn($z) => isset($z['map'], $z['area'], $z['x'], $z['y'], $z['name'])
        && in_array((int) $z['map'], $karten, true)
        // Karte 530 enthält auch Immersangwald, Geisterlande, Silbermond, Azurmythos, Blutmythos, Exodar, Quel'Danas – nicht die Scherbenwelt
        && !in_array((int) $z['area'], [3430, 3433, 3487, 3524, 3525, 3557, 4080], true)));
    if (!$zones || empty($meta['adt']) || !function_exists('imagecreatefromwebp')) return null;
    $z = $zones[abs(crc32('404' . $path)) % count($zones)];
    $cont = null;
    foreach ($meta['continents'] ?? [] as $c) if ((int) $c['map'] === (int) $z['map']) $cont = $c;
    if (!$cont) return null;
    $up = wp_upload_dir();
    $dir = $up['basedir'] . '/sw-404';
    $file = $dir . '/zone-' . (int) $z['area'] . '.jpg';
    $url = $up['baseurl'] . '/sw-404/zone-' . (int) $z['area'] . '.jpg';
    if (!is_file($file)) {
        $tiles = defined('SW_Z_TILES') ? SW_Z_TILES : '/srv/livemap/tiles';
        $zoom = 5; $scale = 2 ** ($zoom - 6); $adt = (float) $meta['adt'];
        $px = (32 - (float) $z['y'] / $adt) * 256 * $scale;
        $py = (32 - (float) $z['x'] / $adt) * 256 * $scale;
        $w = 1200; $h = 600;
        $img = imagecreatetruecolor($w, $h);
        // Rand: Meer in Azeroth/Nordend, in der Scherbenwelt dunkler Nether (sonst graue Flächen neben dem Land)
        [$r, $g, $b] = (int) $z['map'] === 530 ? [18, 10, 30] : sscanf((string) ($meta['sea'] ?? '#021c28'), '#%02x%02x%02x');
        imagefill($img, 0, 0, imagecolorallocate($img, (int) $r, (int) $g, (int) $b));
        $x0 = $px - $w / 2; $y0 = $py - $h / 2; $n = 0;
        for ($tx = (int) floor($x0 / 256); $tx <= (int) floor(($x0 + $w) / 256); $tx++) {
            for ($ty = (int) floor($y0 / 256); $ty <= (int) floor(($y0 + $h) / 256); $ty++) {
                $f = "$tiles/{$cont['dir']}/$zoom/$tx/$ty.webp";
                if (!is_readable($f) || !($t = @imagecreatefromwebp($f))) continue;
                imagecopy($img, $t, (int) round($tx * 256 - $x0), (int) round($ty * 256 - $y0), 0, 0, 256, 256);
                imagedestroy($t); $n++;
            }
        }
        if ($n < 4) { imagedestroy($img); return null; } // fast nur Meer – lieber ohne Bild
        imagefilter($img, IMG_FILTER_CONTRAST, 8);
        imagefilter($img, IMG_FILTER_COLORIZE, 18, 8, -6); // leicht warm, wie altes Pergament
        if (!wp_mkdir_p($dir)) { imagedestroy($img); return null; }
        $ok = @imagejpeg($img, $file . '.tmp', 78) && @rename($file . '.tmp', $file);
        imagedestroy($img);
        if (!$ok) return null;
    }
    return [$url . '?v=' . (int) @filemtime($file), (string) $z['name']];
}

/** Zeitalter des Servers für Texte und Farben der Fehlerseiten: classic, tbc oder wotlk (aus der Höchststufe, wie sw_wg_stand). */
function sw_fs_era(): string {
    $max = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 0) : 0;
    return $max > 70 ? 'wotlk' : ($max > 60 ? 'tbc' : 'classic');
}

/** Überschrift, Aufhänger und Sprüche (je mit Symbol aus dem Spiel) der 404-Seite, passend zum Zeitalter. */
function sw_fs_texte(string $era): array {
    return [
        'classic' => ['Unbekanntes Gebiet', 'Du hast dich verlaufen …', [
            ['achievement_character_gnome_male', 'Selbst ein Gnom mit Karte und Kompass wäre hier nicht gelandet.'],
            ['ability_mount_gryphon_01', 'Der Greifenmeister schwört, dass es diese Flugroute nie gegeben hat.'],
            ['inv_misc_head_murloc_01', 'Hier war schon lange niemand mehr. Nicht mal ein Murloc. Mrglglgl?'],
            ['inv_misc_candle_01', 'Ein Kobold hat diese Seite mitgenommen. Er wollte eigentlich nur die Kerze.'],
            ['ability_druid_dreamstate', 'Diese Seite ist im Smaragdgrünen Traum verschwunden – und träumt nicht davon, zurückzukommen.'],
            ['ability_townwatch', 'Die Stadtwache hat das Gebiet abgesucht. Gefunden hat sie nur Staub und eine verlorene Angelrute.'],
        ]],
        'tbc' => ['Verloren im Wirbelnden Nether', 'Hier endet die Scherbenwelt …', [
            ['inv_elemental_primal_nether', 'Diese Seite ist über den Rand der Scherbenwelt gefallen. Unten ist nur Nether – und der hört nicht auf.'],
            ['ability_mount_netherdrakepurple', 'Ein Netherdrache hat die Seite verschluckt. Er sagt, sie hat nach Arkanstaub geschmeckt.'],
            ['spell_arcane_portalshattrath', 'Selbst die Naaru in Shattrath sehen hier nur Leere. Und die sehen sonst alles.'],
            ['spell_fire_felfire', 'Die Brennende Legion war schneller. Von dieser Seite ist nur grünes Feuer übrig.'],
            ['achievement_zone_zangarmarsh', 'In den Zangarmarschen verlaufen sich sogar Pilze. Diese Seite auch.'],
            ['achievement_boss_illidan', '„Ihr seid nicht vorbereitet!“ – auf eine Seite, die es nicht gibt.'],
        ]],
        'wotlk' => ['Verschollen in Nordend', 'Der Schneesturm hat den Weg verweht …', [
            ['spell_frost_arcticwinds', 'Ein Schneesturm aus der Eiskrone hat die Seite unter sich begraben. Tauwetter ist nicht angekündigt.'],
            ['achievement_boss_lichking', 'Der Lichkönig hat diese Seite für sich beansprucht. Verhandeln will er nicht.'],
            ['ability_mount_polarbear_brown', 'Die Spur führt in den Frost – und hört bei einem sehr zufriedenen Eisbären auf.'],
            ['achievement_zone_dragonblight_01', 'In der Drachenöde liegen viele Knochen. Die Seite liegt nicht dabei.'],
            ['spell_frost_frozencore', 'Diese Seite ist eingefroren. Ein Magier könnte sie auftauen – wenn er sie fände.'],
            ['achievement_zone_icecrown_01', 'Hinter diesem Tor beginnt die Eiskrone. Eine Seite gibt es dort nicht, nur Kälte.'],
        ]],
    ][$era];
}

function sw_fs_html(): string {
    $path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
    $era = sw_fs_era();
    [$kicker, $titel, $gags] = sw_fs_texte($era);
    [$gagIco, $gag] = $gags[abs(crc32($path)) % count($gags)];

    // Suchbegriff aus dem letzten Teil der Adresse raten (z. B. /zeitng/ → „zeitng“)
    $guess = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', urldecode((string) basename(rtrim($path, '/')))) ?? '');
    $guess = mb_substr($guess, 0, 40);

    $signs = [
        ['/', 'inv_misc_rune_01', 'Startseite', 'Zurück ans Lagerfeuer – schneller als jeder Ruhestein.'],
        ['/karte/', 'inv_misc_map02', 'Weltkarte', 'Sieh nach, wo sich die Bots gerade herumtreiben.'],
        ['/zeitung/', 'inv_scroll_03', 'Azeroth-Kurier', 'Die neuesten Nachrichten aus der Welt.'],
        ['/spielen/', 'spell_arcane_portalstormwind', 'Spielen', 'So kommst du auf Silberwacht – in wenigen Schritten.'],
    ];
    if (function_exists('sw_sw_any_visible') && sw_sw_any_visible()) {
        $signs[] = ['/entdecken/', 'inv_misc_map_01', 'Alles auf einen Blick', 'Alle Bereiche der Website auf einer Seite.'];
    }

    $bg = null;
    try { $bg = sw_fs_backdrop($path); } catch (Throwable $e) { $bg = null; }

    $h = '<div class="sw-pf sw-pf-404 sw-pf-era-' . $era . '">'
        . '<div class="sw-pf-404-hero' . ($bg ? ' has-map' : '') . '"' . ($bg ? ' style="--sw-fs-map:url(\'' . esc_url($bg[0]) . '\')"' : '') . '>'
        . '<div class="sw-pf-404-in">'
        . '<p class="sw-pf-404-num" aria-hidden="true"><span>4</span>' . sw_fs_icon('inv_misc_questionmark', 'sw-pf-404-q') . '<span>4</span></p>'
        . '<p class="sw-kicker">' . esc_html($kicker) . '</p>'
        . '<h1>' . esc_html($titel) . '</h1>'
        . '<p class="sw-pf-404-gag">' . sw_fs_icon($gagIco, 'sw-pf-ico sw-pf-ico-sm', 'medium') . '<span>' . esc_html($gag) . '</span></p>'
        . '<p class="sw-pf-404-path">Unter <code>' . esc_html(mb_strimwidth($path, 0, 80, '…')) . '</code> gibt es auf Silberwacht nichts (mehr). '
        . 'Vielleicht hilft dir die Suche oder einer der Wegweiser weiter.</p>'
        . '<form role="search" method="get" class="sw-pf-search" action="' . esc_url(home_url('/')) . '">'
        . '<label class="sw-pf-sr" for="sw-pf-s">Suchen nach</label>'
        . '<input type="search" id="sw-pf-s" name="s" value="' . esc_attr($guess) . '" placeholder="Wonach suchst du?">'
        . '<button type="submit">Suchen</button></form></div>'
        . ($bg ? '<p class="sw-pf-404-where">' . sw_fs_icon('inv_misc_map_01', 'sw-pf-ico sw-pf-ico-xs', 'medium') . 'Kartenausschnitt: ' . esc_html($bg[1]) . '</p>' : '')
        . '</div><h2>Wegweiser</h2><nav class="sw-pf-signs" aria-label="Wegweiser">';
    foreach ($signs as [$url, $ico, $title, $text]) {
        $h .= '<a class="sw-pf-sign" href="' . esc_url(home_url($url)) . '">' . sw_fs_icon($ico)
            . '<span class="sw-pf-sign-t"><strong>' . esc_html($title) . '</strong><span>' . esc_html($text) . '</span></span></a>';
    }
    return $h . '</nav></div>';
}
