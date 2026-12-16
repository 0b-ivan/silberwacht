<?php
/*
 * Funktion „bildarchiv“: Galerie des Bildarchivs zum Anschauen (/bildarchiv/, [sw_bildarchiv]) und „Bilder aus dem Archiv“
 * auf den Seiten der Wissensdatenbank.
 *
 * Quelle sind alle Anhänge mit Schlagworten aus sw-bildarchiv.php (Post-Meta _sw_ba_tag, _sw_ba[quelle|urheber|beschreibung]):
 * Konzeptkunst (quelle kunst: Wei Wang mit Erlaubnis, ArchiveCraft-Sammlung = Blizzard) und die Zeitungsstiche (vorrat/build/sonntag/kurier).
 * Gefiltert wird im Browser (bildarchiv.js) über die Schlagwort-Arten in SW_BA_G_ARTEN; interne Schlagworte (bot:, geschichte:, kreatur: …)
 * bleiben unsichtbar, dienen aber der Zuordnung zur Wissensdatenbank:
 *   Gegnerseite ?npc=<id>    ← kreatur:<id> oder figur:<Titel der Seite>
 *   Gebiet/Instanz ?gebiet= / ?instanz=  ← ort:<Titel> oder stadt:<Titel>
 * Daten im Transient sw_ba_galerie (1 h); neu bauen: wp transient delete sw_ba_galerie
 */
defined('ABSPATH') || exit;

const SW_BA_G_ARTEN = ['erweiterung' => 'Erweiterung', 'bildart' => 'Bildart', 'figur' => 'Figur', 'wesen' => 'Kreatur', 'gegenstand' => 'Gegenstand', 'volk' => 'Volk', 'klasse' => 'Klasse',
    'typ' => 'Kreaturtyp', 'familie' => 'Tierfamilie', 'motiv' => 'Motiv', 'ort' => 'Ort', 'stadt' => 'Stadt', 'fraktion' => 'Fraktion',
    'kuenstler' => 'Künstler', 'herkunft' => 'Herkunft'];
const SW_BA_G_HERKUNFT = ['kunst' => 'Konzeptkunst', 'vorrat' => 'Zeitungsstich', 'build' => 'Zeitungsstich', 'sonntag' => 'Zeitungsstich', 'kurier' => 'Zeitungsstich', 'upload' => 'Eingesandt', 'leer' => 'Platzhalterbild'];
// Schlagwort -> Artikel der Wissensdatenbank (Fortschritt/Völker und Klassen): [Slug, Titel]
const SW_BA_G_ARTIKEL = [
    'volk:Mensch' => ['menschen', 'Menschen'], 'volk:Zwerg' => ['zwerge', 'Zwerge'], 'volk:Nachtelf' => ['nachtelfen', 'Nachtelfen'], 'volk:Gnom' => ['gnome', 'Gnome'],
    'volk:Draenei' => ['draenei', 'Draenei'], 'volk:Ork' => ['orcs', 'Orcs'], 'volk:Untoter' => ['untote', 'Untote'], 'volk:Tauren' => ['tauren', 'Tauren'],
    'volk:Troll' => ['trolle', 'Trolle'], 'volk:Blutelf' => ['blutelfen', 'Blutelfen'],
    'klasse:Krieger' => ['krieger', 'Krieger'], 'klasse:Paladin' => ['paladin', 'Paladin'], 'klasse:Jäger' => ['jaeger', 'Jäger'], 'klasse:Schurke' => ['schurke', 'Schurke'],
    'klasse:Priester' => ['priester', 'Priester'], 'klasse:Schamane' => ['schamane', 'Schamane'], 'klasse:Magier' => ['magier', 'Magier'],
    'klasse:Hexenmeister' => ['hexenmeister', 'Hexenmeister'], 'klasse:Druide' => ['druide', 'Druide'], 'klasse:Todesritter' => ['todesritter', 'Todesritter'],
];
const SW_BA_G_HASH_JE_BAU = 40;   // fehlende Bild-Fingerabdrücke je Neuaufbau der Galerie nachrechnen (Datei lesen kostet), Rest beim nächsten Mal
const SW_BA_G_MOTIV = ['gebaeude' => 'Gebäude', 'ruestung' => 'Rüstung', 'hoehle' => 'Höhle', 'wueste' => 'Wüste'];

add_action('wp_enqueue_scripts', function () {
    if (!sw_sw_on('bildarchiv')) return;
    if (is_page('bildarchiv')) {
        wp_enqueue_style('sw-bildarchiv', sw_sw_asset('bildarchiv.css'), [], null);
        wp_enqueue_script('sw-bildarchiv', sw_sw_asset('bildarchiv.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
    } elseif (function_exists('sw_wdb_page_slug') && is_page(sw_wdb_page_slug())) {
        wp_enqueue_style('sw-bildarchiv', sw_sw_asset('bildarchiv.css'), [], null);
        // Großansicht der Bildleiste auf der Seite selbst (statt Sprung ins Archiv)
        wp_enqueue_script('sw-bildarchiv-leiste', sw_sw_asset('bildarchiv-leiste.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
    }
});

/** Anzeigename eines Schlagworts (motiv:gebaeude → Gebäude). */
function sw_ba_g_wert(string $art, string $wert): string {
    if ($art === 'motiv') return SW_BA_G_MOTIV[$wert] ?? mb_convert_case($wert, MB_CASE_TITLE, 'UTF-8');
    return $wert;
}

/** Seiten der Wissensdatenbank zu Schlagworten: ['ort:Karazhan' => [url, Titel], 'kreatur:15691' => [url, Titel], 'figur:Der Kurator' => [url, Titel]]. */
function sw_ba_g_wdb(array $tags): array {
    if (!function_exists('sw_lm_connect') || !function_exists('sw_wdb_hilfe_url') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $orte = $namen = $ids = $dinge = [];
    foreach ($tags as $t) {
        [$art, $w] = explode(':', $t, 2) + [1 => ''];
        if ($w === '') continue;
        if ($art === 'ort' || $art === 'stadt') $orte[$w] = true;
        elseif ($art === 'figur' || $art === 'wesen') $namen[$w] = true;
        elseif ($art === 'gegenstand') $dinge[$w] = true;
        elseif ($art === 'kreatur' && ctype_digit($w)) $ids[(int) $w] = true;
    }
    $q = fn(array $l) => implode(',', array_map(fn($s) => "'" . mysqli_real_escape_string($db, (string) $s) . "'", array_keys($l)));
    $url = [];
    if ($orte) foreach (sw_lm_rows($db, "SELECT typ, id, titel FROM {$n['world']}.sw_wdb_web WHERE typ IN ('g','m') AND titel IN (" . $q($orte) . ") ORDER BY typ") as $r) {
        foreach (['ort', 'stadt'] as $a) $url[$a . ':' . $r['titel']] ??= [sw_wdb_hilfe_url((string) $r['typ'], (int) $r['id']), (string) $r['titel']];
    }
    if ($namen) foreach (sw_lm_rows($db, "SELECT id, titel FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND titel IN (" . $q($namen) . ") ORDER BY stufe DESC") as $r) {
        foreach (['figur', 'wesen'] as $a) $url[$a . ':' . $r['titel']] ??= [sw_wdb_hilfe_url('n', (int) $r['id']), (string) $r['titel']];
    }
    if ($dinge) foreach (sw_lm_rows($db, "SELECT id, titel FROM {$n['world']}.sw_wdb_seite WHERE typ = 'i' AND titel IN (" . $q($dinge) . ") ORDER BY id") as $r) {
        $url['gegenstand:' . $r['titel']] ??= [sw_wdb_hilfe_url('i', (int) $r['id']), (string) $r['titel']];
    }
    if ($ids) foreach (sw_lm_rows($db, "SELECT id, titel FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND id IN (" . implode(',', array_keys($ids)) . ")") as $r) {
        $url['kreatur:' . $r['id']] = [sw_wdb_hilfe_url('n', (int) $r['id']), (string) $r['titel']];
    }
    return $url;
}

/** Alle Archivbilder für die Galerie (zwischengespeichert). */
function sw_ba_g_daten(bool $frisch = false): array {
    if (!$frisch && is_array($c = get_transient('sw_ba_galerie'))) return $c;
    global $wpdb;
    $tags = [];
    foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag' ORDER BY meta_id", ARRAY_A) as $r) {
        $tags[(int) $r['post_id']][] = (string) $r['meta_value'];
    }
    $ids = array_keys($tags);
    if ($ids) { _prime_post_caches($ids, false, true); }
    $bilder = $alle = [];
    $fehlt_h = 0;
    foreach ($ids as $id) {
        $p = get_post($id);
        if (!$p || $p->post_type !== 'attachment') continue;
        $m = (array) get_post_meta($id, '_sw_ba', true);
        $quelle = (string) ($m['quelle'] ?? '');
        $k = wp_get_attachment_image_src($id, 'medium_large') ?: wp_get_attachment_image_src($id, 'full');
        $g = wp_get_attachment_image_src($id, 'full');
        if (!$k || !$g) continue;
        $sicht = [];
        foreach ($tags[$id] as $t) {
            [$art] = explode(':', $t, 2);
            if (isset(SW_BA_G_ARTEN[$art])) $sicht[] = $t;
        }
        if (!empty(SW_BA_G_HERKUNFT[$quelle])) $sicht[] = 'herkunft:' . SW_BA_G_HERKUNFT[$quelle];
        $titel = (string) ($m['beschreibung'] ?? '');
        if ($quelle !== 'kunst' || $titel === '') $titel = preg_replace('/\s+–\s+Wei Wang$/u', '', (string) $p->post_title);
        if (($m['titel'] ?? '') !== '') $titel = (string) $m['titel'];   // deutscher Titel der Bilderkennung (Zeitungsstiche, SW-760)
        elseif ($quelle !== 'kunst' && preg_match('/^[a-z0-9 ,.\'-]{30,}$/i', $titel)) $titel = 'Zeitungsstich';   // englische Bild-Anweisung als Titel
        // Bild-Info (SW-761): Maße, Herkunft, Verwendung, Fingerabdruck für „ähnlich“, unsichtbare Bezüge für „verwandt“
        $h = (string) get_post_meta($id, '_sw_ba_phash', true);
        if ($h === '' && $fehlt_h < SW_BA_G_HASH_JE_BAU && function_exists('sw_bh_dhash') && ($pf = get_attached_file($id)) && is_file($pf)) {
            $fehlt_h++;
            if (($h = sw_bh_dhash($pf)) !== '') update_post_meta($id, '_sw_ba_phash', $h);
        }
        $bezug = array_values(array_filter($tags[$id], fn($t) => preg_match('/^(geschichte|bot|kreatur):/', $t)));
        $bilder[] = ['id' => $id, 't' => $titel, 'k' => $k[0], 'kw' => (int) $k[1], 'kh' => (int) $k[2], 'g' => $g[0],
            's' => array_values(array_unique($sicht)), 'u' => (string) ($m['urheber'] ?? ''), 'x' => (int) ($m['erstellt'] ?? 0) ?: (int) get_post_time('U', true, $p),
            'z' => (string) ($m['zeigt'] ?? ''), 'q' => $quelle, 'gw' => (int) $g[1], 'gh' => (int) $g[2], 'h' => $h, 'r' => $bezug,
            'n' => (int) get_post_meta($id, '_sw_ba_anzahl', true), 'e' => (int) ($m['erkannt'] ?? 0), 'a' => $quelle === 'kurier' ? (string) ($m['beschreibung'] ?? '') : ''];
        foreach ($tags[$id] as $t) $alle[$t] = true;
    }
    usort($bilder, fn($a, $b) => [str_contains(implode(' ', $a['s']), 'herkunft:Konzeptkunst') ? 0 : 1, $a['id']]
        <=> [str_contains(implode(' ', $b['s']), 'herkunft:Konzeptkunst') ? 0 : 1, $b['id']]);
    $wdb = sw_ba_g_wdb(array_keys($alle));
    if (function_exists('sw_wdb_url')) foreach (SW_BA_G_ARTIKEL as $t => [$slug, $name]) if (isset($alle[$t])) $wdb[$t] = [sw_wdb_url($slug), $name];
    foreach ($bilder as &$b) {   // Verweise je Bild: [Name, Adresse], auch über unsichtbare Schlagworte (kreatur:<id>)
        $l = [];
        foreach ($tags[$b['id']] as $t) {
            if (!empty($wdb[$t])) $l[$wdb[$t][0]] ??= $wdb[$t][1];
        }
        $b['l'] = [];
        $namen = [];
        foreach ($l as $u => $name) { if (isset($namen[$name])) continue; $namen[$name] = true; $b['l'][] = [$name, $u]; }   // gleichnamige Seiten (zwei Kael'thas) nur einmal
    }
    unset($b);
    $d = ['bilder' => $bilder];
    set_transient('sw_ba_galerie', $d, HOUR_IN_SECONDS);
    return $d;
}

/** Alle vergebenen Werte einer Schlagwort-Art (z. B. alle wesen:), zwischengespeichert mit der Galerie. */
function sw_ba_g_werte(string $art): array {
    static $c = [];
    if (isset($c[$art])) return $c[$art];
    $w = [];
    foreach (sw_ba_g_daten()['bilder'] as $b) foreach ($b['s'] as $t) if (str_starts_with($t, $art . ':')) $w[substr($t, strlen($art) + 1)] = true;
    return $c[$art] = array_keys($w);
}

/** Wer ein Bild eingesandt hat, ist nicht öffentlich (features/bildhochladen.php): Admins sehen alle Namen, Angemeldete „du“ bei den eigenen.
 *  Nicht im Galerie-Zwischenspeicher, sondern je Aufruf: [Anhang-ID => Name]. */
function sw_ba_g_von(): array {
    if (!is_user_logged_in()) return [];
    global $wpdb;
    $admin = current_user_can('manage_options');
    $aus = [];
    foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_von'", ARRAY_A) as $r) {
        $uid = (int) $r['meta_value'];
        if ($uid === get_current_user_id()) $aus[(int) $r['post_id']] = 'dir';
        elseif ($admin && ($u = get_userdata($uid))) $aus[(int) $r['post_id']] = $u->display_name;
    }
    return $aus;
}

/** Galerie-Adresse, optional mit Filter oder geöffnetem Bild. */
function sw_ba_g_url(array $q = []): string {
    return add_query_arg(array_map('rawurlencode', $q), home_url('/bildarchiv/'));
}

add_shortcode('sw_bildarchiv', function () {
    $d = sw_ba_g_daten();
    $n = count($d['bilder']);
    $json = wp_json_encode(['bilder' => $d['bilder'], 'arten' => SW_BA_G_ARTEN, 'motiv' => SW_BA_G_MOTIV, 'von' => sw_ba_g_von()],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    $h = '<div class="sw-ba-galerie" data-n="' . $n . '">';
    $h .= '<p class="sw-lead">Konzeptkunst aus der Entstehung von World of Warcraft und die Stiche aus unseren Zeitungen. '
        . 'Ein Klick öffnet das Bild groß – mit Schlagworten, Angaben, ähnlichen Bildern und dem passenden Eintrag in der Wissensdatenbank.</p>';
    $h .= '<div class="ba-herkunft" role="group" aria-label="Herkunft"></div>';
    $h .= '<div class="ba-werkzeug"><label class="ba-suche"><span class="screen-reader-text">Suchen</span>'
        . '<input type="search" placeholder="Suchen: Illidan, Karazhan, Skizze …" autocomplete="off"></label>'
        . '<div class="ba-filter" aria-label="Filter"></div><div class="ba-stand"><p class="ba-zahl" aria-live="polite"></p><div class="ba-aktiv"></div></div></div>';
    $h .= function_exists('sw_bh_feld') ? sw_bh_feld() : '';   // Bilder einsenden (features/bildhochladen.php)
    $h .= '<div class="ba-raster" role="list"></div><p class="ba-mehr-wrap"><button type="button" class="wp-element-button ba-mehr" hidden>Mehr Bilder</button></p>';
    $h .= '<noscript><p class="sw-notice">Die Galerie braucht JavaScript.</p></noscript>';
    $h .= '<dialog class="ba-dialog" aria-label="Bild"><button type="button" class="ba-zu" aria-label="Schließen">×</button>'
        . '<button type="button" class="ba-nav ba-vor" aria-label="Vorheriges Bild">‹</button><button type="button" class="ba-nav ba-nach" aria-label="Nächstes Bild">›</button>'
        . '<figure><a class="ba-gross" target="_blank" rel="noopener"><img alt=""></a><figcaption><p class="ba-wer"></p><h3></h3><p class="ba-zeigt"></p>'
        . '<div class="ba-tags"></div><dl class="ba-angaben"></dl><div class="ba-wdb"></div><div class="ba-bezug"></div></figcaption></figure></dialog>';
    $h .= '<script type="application/json" id="sw-ba-daten">' . $json . '</script></div>';
    return $h;
});

/**
 * „Bilder aus dem Archiv“ unter einer Seite der Wissensdatenbank ($s = Zeile aus sw_wdb_web/sw_wdb_seite: typ, id, titel).
 * Aufgerufen aus wissen.php (sw_wdb_render_hilfe); leer, wenn nichts passt oder die Funktion aus ist.
 */
function sw_ba_wdb_leiste(array $s): string {
    if (!sw_sw_on('bildarchiv')) return '';
    $typ = (string) ($s['typ'] ?? ''); $titel = (string) ($s['titel'] ?? ''); $id = (int) ($s['id'] ?? 0);
    if ($typ === 'n') {
        $such = ['kreatur:' . $id, 'figur:' . $titel, 'wesen:' . $titel];
        $filter = 'figur:' . $titel;
        foreach (sw_ba_g_werte('wesen') as $w) {   // „Jormungar-Tunnelgräber“ zeigt auch Bilder mit wesen:Jormungar
            if ($w !== $titel && mb_strlen($w) >= 4 && preg_match('/(^|[\s-])' . preg_quote($w, '/') . '($|[\s-])/iu', $titel)) { $such[] = 'wesen:' . $w; $filter = 'wesen:' . $w; }
        }
        return sw_ba_leiste_html($such, $filter, $titel, 'n:' . $id);
    }
    if ($typ === 'i') return sw_ba_leiste_html(['gegenstand:' . $titel], 'gegenstand:' . $titel, $titel, 'i:' . $id);
    if ($typ === 'g' || $typ === 'm') return sw_ba_leiste_html(['ort:' . $titel, 'stadt:' . $titel], 'ort:' . $titel, $titel, $typ . ':' . $id);
    return '';
}

/** „Bilder aus dem Archiv“ unter einem Artikel der Wissensdatenbank (Völker, Klassen; $a = Artikel aus sw_wdb_view). */
function sw_ba_wdb_artikel_leiste(array $a): string {
    if (!sw_sw_on('bildarchiv')) return '';
    foreach (SW_BA_G_ARTIKEL as $t => [$slug, $name]) {
        if ($slug === (string) ($a['slug'] ?? '')) return sw_ba_leiste_html([$t], $t, $name, 'a:' . $slug);
    }
    return '';
}

/** Bildleiste zu Schlagworten $such; „alle“ führt in die Galerie mit Filter $filter (oder Suche nach $titel). $kontext: Artikel fürs Hochladen. */
function sw_ba_leiste_html(array $such, string $filter, string $titel, string $kontext = ''): string {
    $feld = ($kontext !== '' && function_exists('sw_bh_feld')) ? sw_bh_feld($kontext, $titel) : '';
    $leer = $feld === '' ? '' : '<section class="sw-ba-leiste" aria-label="Bilder aus dem Archiv"><h3>Bilder aus dem Archiv</h3><div class="ba-leiste-reihe" hidden></div>' . $feld . '</section>';
    $d = sw_ba_g_daten();
    $treffer = [];
    $alleTags = [];
    global $wpdb;
    $in = implode(',', array_fill(0, count($such), '%s'));
    $passend = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag' AND meta_value IN ($in)", ...$such)));
    if (!$passend) return $leer;
    $nach = array_flip($passend);
    foreach ($d['bilder'] as $b) if (isset($nach[$b['id']])) { $treffer[] = $b; }
    if (!$treffer) return $leer;
    // Gefiltert wird in der Galerie über ein sichtbares Schlagwort; bei Gegnern ohne figur-Schlagwort über die Suche nach dem Namen
    $hatFilter = false;
    foreach ($treffer as $b) if (in_array($filter, $b['s'], true)) { $hatFilter = true; break; }
    $alle = sw_ba_g_url($hatFilter ? ['tag' => $filter] : ['q' => $titel]);
    $h = '<section class="sw-ba-leiste" aria-label="Bilder aus dem Archiv"><h3>Bilder aus dem Archiv</h3><div class="ba-leiste-reihe">';
    foreach (array_slice($treffer, 0, 8) as $i => $b) {
        $h .= '<a href="' . esc_url(sw_ba_g_url(['bild' => (string) $b['id']])) . '" title="' . esc_attr($b['t']) . '" data-ba-i="' . $i . '">'
            . '<img src="' . esc_url($b['k']) . '" alt="' . esc_attr($b['t']) . '" loading="lazy" decoding="async" width="' . $b['kw'] . '" height="' . $b['kh'] . '"></a>';
    }
    $h .= '</div>';
    // Großansicht auf der Seite (bildarchiv-leiste.js): alle passenden Bilder zum Durchblättern, ohne Skript führen die Links ins Archiv
    $gross = [];
    foreach (array_slice($treffer, 0, 60) as $b) {
        $herkunft = '';
        foreach ($b['s'] as $t) if (str_starts_with($t, 'herkunft:')) { $herkunft = substr($t, 9); break; }
        $tags = [];
        foreach ($b['s'] as $t) {
            [$art, $wert] = explode(':', $t, 2) + [1 => ''];
            if ($art === 'herkunft' || $wert === '') continue;
            $tags[] = [SW_BA_G_ARTEN[$art] ?? $art, sw_ba_g_wert($art, $wert), sw_ba_g_url(['tag' => $t])];
        }
        $gross[] = ['g' => $b['g'], 't' => $b['t'], 'w' => implode(' · ', array_filter([$herkunft, $b['u']], 'strlen')),
            'a' => sw_ba_g_url(['bild' => (string) $b['id']]), 'z' => (string) ($b['z'] ?? ''), 's' => $tags, 'l' => $b['l'] ?? []];
    }
    $h .= '<script type="application/json" class="ba-leiste-daten">' . wp_json_encode($gross, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    if (count($treffer) > 1 || $hatFilter) {
        $h .= '<p class="ba-leiste-mehr"><a href="' . esc_url($alle) . '">' . (count($treffer) > 8 ? 'Alle ' . count($treffer) . ' Bilder' : 'Im Bildarchiv ansehen') . ' →</a></p>';
    }
    return $h . $feld . '</section>';
}
