<?php
/*
 * Silberwacht – Funktion „startlage“: die Startseite aus Widgets (Widget-System: features/_widgets.php).
 * Reihenfolge (seit 20.11.2026, für Neulinge): Kopfbild → In drei Schritten ins Spiel → Was dich erwartet → Lage in Azeroth
 * → Neuigkeiten & Karte. Höchstens acht Kästen; die übrigen Live-Kästen stehen in „Mein Silberwacht“ (dashboard.php).
 *  - [sw_home_lage]  „Lage in Azeroth“: Bot des Tages · Demnächst, darunter Wegweiser zu Fraktionskrieg, Börse, Stadtwache, Wochenaufgaben.
 *    Ältere Seiteninhalte ohne diesen Shortcode bekommen die Lage wie früher direkt hinter das Kopfbild (render_block hinter sw-hero);
 *    sw_sl_umbau() stellt den Inhalt einmalig um. Ist diese Funktion an, lassen steckbriefe.php (Bot des Tages) und
 *    sw-features.php („Diese Woche“) ihre eigenen Kästen weg.
 *  - [sw_home_erwartet]  „Was dich erwartet“ – hält sich selbst aktuell: Texte aus den Wissensdatenbank-Artikeln,
 *                         Zahlen live (Bots, Persönlichkeiten, Höchststufe aus der Fortschritts-Phase, Belagerungen).
 *  - [sw_home_news]      Neuigkeiten & Zeitung + Live-Karte „Wer ist wo?“ mit Zahlen je Kontinent, Gebiet und Hauptstadt.
 * Beide Shortcodes stehen im Seiteninhalt der Startseite (Sicherung des alten Inhalts: daten/sicherungen/shop-dashboard-20261116/widgets-agent/).
 */
defined('ABSPATH') || exit;

/** Widgets der Startseite: [[id, Spalten], …] je Abschnitt. */
const SW_SL_LAGE = [['botd', 8], ['ereignisse', 4]];
// Wegweiser unter der Lage: [Pfad, Beschriftung] – nur, was der Besucher sehen darf
const SW_SL_WEITER = [['fraktionskrieg', 'Fraktionskrieg'], ['boerse', 'Börse von Azeroth'], ['stadtwache', 'Stadtwache'],
    ['wochenaufgaben', 'Wochenaufgaben'], ['serverstatus', 'Serverstatus']];
const SW_SL_WOCHE = [['woche-wochenaufgaben', 3], ['woche-kopfgeld', 3], ['woche-raetsel', 3], ['woche-festaktion', 3], ['woche-umfragen', 3]];

function sw_sl_html(): string {
    $u = is_user_logged_in() ? wp_get_current_user() : null;
    $hi = '';
    // Die Begrüßung steht schon im Kopfbild, wenn „willkommen“ an ist (features/willkommen.php)
    if ($u && function_exists('sw_sw_on') && sw_sw_on('dashboard') && !sw_sw_on('willkommen')) {
        $hi = '<p class="sw-sl-hi">Willkommen zurück, <strong>' . esc_html($u->display_name ?: $u->user_login) . '</strong>. '
            . '<a href="' . esc_url(home_url('/mein-silberwacht/')) . '">Zu deinem Bereich „Mein Silberwacht“ →</a></p>';
    }
    $lage = sw_wg_grid(SW_SL_LAGE);
    // Kapitel der Geschichte (Zeitalter, Phase, laufender Erweiterungswechsel) über allen Kästen
    $band = function_exists('sw_gs_band') ? '<div class="sw-sl-gs" style="margin-bottom:1.2rem">' . sw_gs_band() . '</div>' : '';
    $weiter = [];
    foreach (SW_SL_WEITER as [$pfad, $txt]) {
        if (function_exists('sw_sw_nav_visible') && !sw_sw_nav_visible('/' . $pfad . '/')) continue;
        $weiter[] = '<a href="' . esc_url(home_url('/' . $pfad . '/')) . '">' . esc_html($txt) . '</a>';
    }
    if ($u && function_exists('sw_sw_on') && sw_sw_on('dashboard')) $weiter[] = '<a href="' . esc_url(home_url('/mein-silberwacht/')) . '">Mein Silberwacht</a>';
    $mehr = $weiter ? '<p class="sw-sl-weiter"><span>Was sonst gerade los ist:</span> ' . implode('<span aria-hidden="true"> · </span>', $weiter) . '</p>' : '';
    if ($lage !== '') $lage = $hi . $band . $lage . $mehr;
    return sw_wg_section('sw-sl-lage', 'Lage in Azeroth', 'live aus der Welt, alle paar Minuten neu', $lage, 'sw-sl-lage');
}

add_shortcode('sw_home_lage', function () {
    if (!sw_sw_on('startlage')) return '';
    $lage = sw_sl_html();
    return function_exists('sw_wdb_begriffe_verlinken') ? sw_wdb_begriffe_verlinken($lage) : $lage;
});

/**
 * Einmalig: Startseite in die Reihenfolge für Neulinge bringen (Kopfbild → drei Schritte → Was dich erwartet → Lage → Neuigkeiten)
 * und Widersprüche im Text glätten. Läuft auf jedem System einmal (Option sw_sl_umbau); eigene Inhalte bleiben, nur die
 * bekannten Abschnitte rücken um. Fehlt einer, wird nur der Text geglättet.
 */
const SW_SL_TEXTE = [
    'Hunderte Spieler-Bots questen, handeln und plaudern' => 'Spieler-Bots questen, handeln und plaudern rund um die Uhr',
    'ist kleiner als 1 GB' => 'ist rund 1 GB groß',
];
function sw_sl_umbau(): void {
    if (get_option('sw_sl_umbau') === '1') return;
    update_option('sw_sl_umbau', '1', true);   // vorher setzen: nie zweimal umbauen, auch wenn unten etwas schiefgeht
    $id = (int) get_option('page_on_front');
    $p = $id ? get_post($id) : null;
    if (!$p || $p->post_type !== 'page') return;
    $alt = (string) $p->post_content;
    $neu = $alt;
    if (strpos($alt, '[sw_home_lage') === false) {
        $teile = ['hero' => null, 'schritte' => null, 'erwartet' => null, 'news' => null];
        $rest = [];
        foreach (parse_blocks($alt) as $b) {
            $html = serialize_block($b);
            if (($b['blockName'] ?? null) === null && trim($html) === '') continue;
            $k = null;
            if (($b['blockName'] ?? '') === 'core/group' && strpos((string) ($b['attrs']['className'] ?? ''), 'sw-hero') !== false) $k = 'hero';
            elseif (($b['blockName'] ?? '') === 'core/group' && strpos($html, 'In drei Schritten ins Spiel') !== false) $k = 'schritte';
            elseif (strpos($html, '[sw_home_erwartet') !== false) $k = 'erwartet';
            elseif (strpos($html, '[sw_home_news') !== false) $k = 'news';
            if ($k !== null && $teile[$k] === null) $teile[$k] = $html;
            else $rest[] = $html;
        }
        if (!in_array(null, $teile, true)) {
            $lage = "<!-- wp:shortcode -->
[sw_home_lage]
<!-- /wp:shortcode -->";
            $neu = implode("

", array_merge([$teile['hero'], $teile['schritte'], $teile['erwartet'], $lage, $teile['news']], $rest));
        }
    }
    $neu = strtr($neu, SW_SL_TEXTE);
    if ($neu !== $alt) {
        if (!get_option('sw_sl_umbau_alt')) add_option('sw_sl_umbau_alt', $alt, '', false);   // zum Zurückholen
        wp_update_post(['ID' => $id, 'post_content' => wp_slash($neu)]);
    }
    // „So geht's los“: gleiche Größenangabe
    $sp = get_page_by_path('spielen');
    if ($sp && strpos($sp->post_content, 'kleiner als 1 GB') !== false) {
        wp_update_post(['ID' => $sp->ID, 'post_content' => wp_slash(str_replace('Der Download ist kleiner als 1 GB.', 'Der Download ist rund 1 GB groß.', $sp->post_content))]);
    }
}
add_action('init', function () {
    if (get_option('sw_sl_umbau') !== '1' && sw_sw_on('startlage')) sw_sl_umbau();
}, 40);

// ---------------------------------------------------------------- Einhängen: direkt hinter das Kopfbild der Startseite
add_filter('render_block', function ($html, $block) {
    if (($block['blockName'] ?? '') !== 'core/group' || strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') === false) return $html;
    if (is_admin() || !is_front_page() || !sw_sw_on('startlage')) return $html;
    static $done = false;
    if ($done) return $html;
    $done = true;
    $mitLage = strpos((string) get_post_field('post_content', (int) get_option('page_on_front')), '[sw_home_lage') === false;
    // Kopfbild-Text phasenfest: „… und Azeroth beginnt wieder in Classic.“ folgt dem Zeitalter (Seiteninhalt bleibt unverändert)
    if (function_exists('sw_gs_stand')) {
        $z = sw_gs_stand()['zeitalter'];
        $html = preg_replace('/und Azeroth beginnt wieder in [^.<]+\./u', $z === 'Classic' ? 'und Azeroth beginnt wieder in Classic.'
            : 'und Azeroth erlebt seine Geschichte noch einmal – jetzt in ' . esc_html($z) . '.', $html, 1);
    }
    if (!$mitLage) return $html;   // die Lage steht als [sw_home_lage] weiter unten im Seiteninhalt
    $lage = sw_sl_html();
    // Begriffe auch in den Kästen der Startseite verlinken (die laufen nicht durch the_content)
    if (function_exists('sw_wdb_begriffe_verlinken')) $lage = sw_wdb_begriffe_verlinken($lage);
    return $html . $lage;
}, 10, 2);

add_action('wp_enqueue_scripts', function () {
    if (!is_front_page() || !sw_sw_on('startlage')) return;
    sw_wg_assets();
    wp_enqueue_style('sw-sl', sw_sw_asset('startlage.css'), ['sw-wg'], null);
});

// ---------------------------------------------------------------- „Was dich erwartet“
/** Artikel der Wissensdatenbank nach Titelanfang: ['titel', 'text', 'url'] oder null. */
function sw_sl_wdb(string ...$prefixes): ?array {
    static $arts = null;
    if ($arts === null) {
        $arts = [];
        if (function_exists('sw_wdb_load') && sw_sw_on('wissen')) {
            $l = sw_wdb_load();
            $arts = array_filter((array) ($l['data']['artikel'] ?? []), 'sw_wdb_system_an');   // SW-2
        }
    }
    foreach ($prefixes as $p) {
        foreach ($arts as $a) {
            if (stripos((string) $a['titel'], $p) === 0) {
                return $a + ['url' => function_exists('sw_wdb_url') ? sw_wdb_url(sw_wdb_slug((string) $a['titel'])) : home_url('/wissen/')];
            }
        }
    }
    return null;
}

/** Fließtext eines Artikels ohne Überschriften/Befehle, gekürzt. */
function sw_sl_wdb_text(?array $a, int $len = 175): string {
    if (!$a) return '';
    $out = [];
    $text = function_exists('sw_wdb_ph') ? sw_wdb_ph((string) $a['text']) : (string) $a['text'];
    foreach (explode("\n", $text) as $l) {
        $l = trim($l);
        if ($l === '' || str_starts_with($l, '# ')) continue;
        if (str_starts_with($l, '- ')) continue;
        $out[] = str_replace('`', '', $l);
        if (mb_strlen(implode(' ', $out)) > $len) break;
    }
    $t = implode(' ', $out);
    if (mb_strlen($t) <= $len) return $t;
    // lieber am Satzende aufhören als mitten im Satz (mindestens die Hälfte der Länge behalten)
    $kurz = mb_substr($t, 0, $len + 1);
    $p = max(mb_strrpos($kurz, '. ') ?: 0, mb_strrpos($kurz, '! ') ?: 0, mb_strrpos($kurz, '? ') ?: 0);
    return $p >= $len / 2 ? mb_substr($t, 0, $p + 1) : sw_wg_cut($t, $len);
}

/** Befehle (`…`) aus einem Artikel. */
function sw_sl_wdb_cmds(?array $a, int $n = 4): array {
    if (!$a || !preg_match_all('/`([^`\n]{2,24})`/u', (string) $a['text'], $m)) return [];
    return array_slice(array_values(array_unique($m[1])), 0, $n);
}

function sw_sl_erwartet_cards(): array {
    $cards = [];
    $st = function_exists('sw_site_status') ? sw_site_status() : [];
    $stats = get_transient('sw_sl_erw_stats');
    if (!is_array($stats)) {
        $stats = ['bots' => 0, 'pers' => 0, 'sieges' => 0];
        if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
            $n = sw_lm_db_names();
            $stats['bots'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE UPPER(a.username) LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL")[0]['n'] ?? 0);
            $stats['pers'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.mod_ollama_chat_personality")[0]['n'] ?? 0);
            $stats['sieges'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_livemap_siege_history")[0]['n'] ?? 0);
            mysqli_close($db);
        }
        set_transient('sw_sl_erw_stats', $stats, 15 * MINUTE_IN_SECONDS);
    }
    $used = [];

    // 1 – Lebendige Welt
    $a = sw_sl_wdb('Die lebendige Welt', 'Willkommen auf Silberwacht');
    $facts = [];
    // Eine Zahl statt zweier, die sich zu widersprechen scheinen: „80 von 1.446 Bots gerade unterwegs“ (die übrigen machen Pause)
    $unterwegs = !empty($st['online']) && $st['bots'] !== null ? (int) $st['bots'] : null;
    if ($unterwegs !== null && $stats['bots']) $facts[] = '<b>%%SW_BOTS%%</b> von <b>' . number_format_i18n($stats['bots']) . '</b> Bots gerade unterwegs, die übrigen machen Pause';
    elseif ($unterwegs !== null) $facts[] = '<b>%%SW_BOTS%%</b> Bots gerade unterwegs';
    elseif ($stats['bots']) $facts[] = '<b>' . number_format_i18n($stats['bots']) . '</b> Bots leben in Azeroth';
    if ($a || $facts) {
        $used[] = $a['titel'] ?? '';
        $cards[] = ['icon' => 'inv_misc_map02', 'title' => 'Eine lebendige Welt',
            'text' => $a ? sw_sl_wdb_text($a) : 'Spieler-Bots questen, handeln und plaudern – rund um die Uhr.',
            'facts' => $facts, 'links' => array_filter([$a ? ['Wie die Bots leben', $a['url']] : null, ['Zur Weltkarte', home_url('/karte/')]])];
    }
    // 2 – KI-Begleiter
    $a = sw_sl_wdb('KI-Begleiter');
    if ($a) {
        $used[] = $a['titel'];
        $links = [['Mehr erfahren', $a['url']]];
        if (is_user_logged_in() && function_exists('sw_apps_pbc_key') && sw_apps_pbc_key() !== '') $links[] = ['Deine Begleiter', home_url('/begleiter-login/')];
        elseif (sw_sw_on('steckbriefe')) $links[] = ['Bot-Steckbriefe', home_url('/steckbriefe/')];
        $cards[] = ['icon' => 'spell_holy_prayerofspirit', 'title' => 'KI-Begleiter', 'text' => sw_sl_wdb_text($a),
            'facts' => $stats['pers'] ? ['<b>' . number_format_i18n($stats['pers']) . '</b> Bots mit eigener Persönlichkeit'] : [], 'links' => $links];
    }
    // 3 – Bots in der Gruppe steuern
    $a = sw_sl_wdb('Bots steuern', 'Bots in die Gruppe holen');
    if ($a) {
        $used[] = $a['titel'];
        $g = sw_sl_wdb('Bots in die Gruppe holen');
        $cmds = sw_sl_wdb_cmds($a);
        $cards[] = ['icon' => 'achievement_character_human_female', 'title' => 'Sag es einfach', 'text' => sw_sl_wdb_text($a),
            'facts' => $cmds ? ['Zum Beispiel ' . implode(' · ', array_map(fn($c) => '<code>' . esc_html($c) . '</code>', $cmds))] : [],
            'links' => array_filter([['Die wichtigsten Befehle', $a['url']], $g && $g['titel'] !== $a['titel'] ? ['Bots in die Gruppe holen', $g['url']] : null])];
    }
    // 4 – Fortschritt
    $ph = sw_wg_phase();
    $a = sw_sl_wdb('Welche Inhalte sind freigeschaltet');
    if ($ph['max'] || $a) {
        if ($a) $used[] = $a['titel'];
        $cards[] = ['icon' => 'inv_misc_pocketwatch_01', 'title' => 'Progression' . ($ph['era'] !== '' ? ': ' . $ph['era'] : ''),
            'text' => $a ? sw_sl_wdb_text($a) : 'Die Geschichte von WoW Phase für Phase – spätere Inhalte werden nach und nach freigeschaltet.',
            'facts' => $ph['max'] ? ['Höchststufe <b>' . (int) $ph['max'] . '</b>'] : [],
            'links' => array_filter([$a ? ['Was gerade freigeschaltet ist', $a['url']] : null])];
    }
    // 5 – Belagerungen & Fraktionskrieg
    $a = (!function_exists('sw_system_an') || sw_system_an('belagerung')) ? sw_sl_wdb('Stadtbelagerungen') : null;   // SW-2: System aus → keine Kachel
    if ($a) {
        $used[] = $a['titel'];
        $fk = sw_sw_on('fraktionskrieg') ? sw_wg_fk_data() : null;
        $facts = [];
        if ($stats['sieges']) $facts[] = '<b>' . number_format_i18n($stats['sieges']) . '</b> Belagerungen bisher';
        if ($fk && !empty($fk['last'][0]) && defined('SW_EV_CITIES')) {
            $l = $fk['last'][0];
            $facts[] = 'zuletzt ' . esc_html(SW_EV_CITIES[(int) $l['city']] ?? '') . ' ' . ($l['outcome'] === 'gefallen' ? 'gefallen' : 'gehalten') . ', ' . esc_html(sw_wg_ago((int) $l['ended']));
        }
        $cards[] = ['icon' => 'inv_bannerpvp_01', 'title' => 'Hauptstädte unter Belagerung', 'text' => sw_sl_wdb_text($a), 'facts' => $facts,
            'links' => array_filter([['So läuft eine Belagerung', $a['url']], sw_sw_nav_visible('/stadtwache/') ? ['Stadtwache', home_url('/stadtwache/')] : null])];
    }
    // 6 – Und noch mehr: neu markierte Artikel + Zahl der Website-Funktionen
    $more = [];
    if (function_exists('sw_wdb_load') && sw_sw_on('wissen')) {
        foreach ((array) (sw_wdb_load()['data']['artikel'] ?? []) as $x) {
            if (empty($x['neu']) || !sw_wdb_system_an($x) || in_array($x['titel'], $used, true) || stripos((string) $x['titel'], 'Neu auf Silberwacht') === 0) continue;
            $more[] = '<li><a href="' . esc_url(sw_wdb_url(sw_wdb_slug((string) $x['titel']))) . '">' . esc_html($x['titel']) . '</a></li>';
            if (count($more) >= 5) break;
        }
    }
    $nf = 0;
    foreach (SW_SW_FEATURES as $slug => $f) if ($f[3] !== '' && sw_sw_on($slug) && sw_wg_guest_ok($f[3])) $nf++;
    if ($more || $nf) {
        $cards[] = ['icon' => 'inv_misc_bag_10', 'title' => 'Und noch mehr', 'text' => $more ? 'Kürzlich dazugekommen oder überarbeitet:' : '',
            'list' => $more ? '<ul class="sw-sl-erw-list">' . implode('', $more) . '</ul>' : '',
            'facts' => [],
            'links' => array_filter([['Alles auf einen Blick', home_url('/entdecken/')], sw_sw_on('wissen') ? ['Wissensdatenbank', home_url('/wissen/')] : null])];
    }
    return $cards;
}

add_shortcode('sw_home_erwartet', function () {
    if (!sw_sw_on('startlage')) return '';
    // Werbung für Neulinge: auf der persönlichen Startseite der Angemeldeten nicht (Rebrush 1.12.2026)
    if (is_user_logged_in()) return '';
    sw_wg_assets();
    // Phase im Schlüssel: nach einem Kapitelwechsel sofort neu (vorher bis 10 min die alte Höchststufe, Kapiteltest 21.11.)
    $ph = function_exists('sw_wg_phase') ? (string) (sw_wg_phase()['raw'] ?? '') : '';
    $key = 'sw_sl_erw_' . (is_user_logged_in() ? 'a' : 'g') . (sw_sw_previewer() ? 'v' : 'p') . '_' . $ph
        . '_' . substr(md5(wp_json_encode(get_option('sw_systeme', []))), 0, 6);   // SW-2: Bot-Systeme an/aus sofort sichtbar
    $html = get_transient($key);
    if (!is_string($html)) {
        $h = '';
        foreach (sw_sl_erwartet_cards() as $c) {
            // Rebrush (1.12.2026): Gold-auf-Bronze-Kacheln aus dem Asset-Paket des Users (theme assets/web/kachel-*.webp), sonst das Spielsymbol
            $kachel = ['inv_misc_map02' => 'world-map', 'spell_holy_prayerofspirit' => 'community', 'achievement_character_human_female' => 'quests',
                'inv_misc_pocketwatch_01' => 'exploration', 'inv_bannerpvp_01' => 'combat', 'inv_misc_bag_10' => 'rewards'][$c['icon']] ?? '';
            // je Zeitalter eigene Kacheln (assets/web/tbc|wotlk/), Classic im Hauptordner
            $za = function_exists('sw_zeitalter_slug') ? sw_zeitalter_slug() : 'classic';
            $rel = $za !== 'classic' && is_file(get_stylesheet_directory() . "/assets/web/$za/kachel-$kachel.webp") ? "/assets/web/$za/kachel-$kachel.webp" : "/assets/web/kachel-$kachel.webp";
            $bild = $kachel !== '' && is_file(get_stylesheet_directory() . $rel) ? get_stylesheet_directory_uri() . $rel : sw_wg_icon_url($c['icon']);
            $h .= '<article class="sw-sl-erw"><header><img' . ($kachel !== '' ? ' class="sw-kachel"' : '') . ' src="' . esc_url($bild) . '" alt="" width="44" height="44" loading="lazy">'
                . '<h3>' . esc_html($c['title']) . '</h3></header>'
                . ($c['text'] !== '' ? '<p>' . esc_html($c['text']) . '</p>' : '') . ($c['list'] ?? '')
                . ($c['facts'] ? '<p class="sw-sl-erw-facts">' . implode('<span aria-hidden="true"> · </span>', $c['facts']) . '</p>' : '')
                . ($c['links'] ? '<p class="sw-sl-erw-links">' . implode('', array_map(fn($l) => '<a href="' . esc_url($l[1]) . '">' . esc_html($l[0]) . ' →</a>', $c['links'])) . '</p>' : '')
                . '</article>';
        }
        $html = $h === '' ? '' : '<section class="sw-sl-erwartet alignfull" aria-labelledby="sw-sl-erw-h"><div class="sw-wg-sec-in">'
            . '<h2 id="sw-sl-erw-h" class="sw-wg-sec-title is-center">Was dich erwartet</h2><div class="sw-sl-erw-grid">' . $h . '</div></div></section>';
        set_transient($key, $html, 10 * MINUTE_IN_SECONDS);
    }
    // Bot-Zahl erst jetzt einsetzen: dieselbe wie oben im Kopf ([sw_status], 60 s), nicht die von vor bis zu 10 Minuten
    if (strpos($html, '%%SW_BOTS%%') !== false) {
        $st = function_exists('sw_site_status') ? sw_site_status() : [];
        $html = str_replace('%%SW_BOTS%%', number_format_i18n((int) ($st['bots'] ?? 0)), $html);
    }
    return $html;
});

// ---------------------------------------------------------------- Neuigkeiten & Karte
add_shortcode('sw_home_news', function () {
    if (!sw_sw_on('startlage')) return '';
    return sw_wg_section('sw-sl-news', 'Neuigkeiten & Zeitung', 'Azeroth-Kurier, Azeroth-Build und Mitteilungen der Serverleitung', sw_wg_grid([['neuigkeiten', 12]], '', true), 'sw-sl-news')
        . sw_wg_section('sw-sl-karte', 'Wer ist wo?', 'live: wo Spieler und Bots gerade unterwegs sind – ein Klick auf die Karte öffnet die große Weltkarte', sw_wg_grid([['karte', 12]], '', true), 'sw-sl-karte');
});
