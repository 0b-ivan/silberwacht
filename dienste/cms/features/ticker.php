<?php
/*
 * Silberwacht – Funktion „ticker“: Live-Ticker & Belagerungs-Countdown ganz oben auf jeder Seite (mit dem Menü fixiert).
 * Laufband direkt unter dem Kopf mit den neuesten Ereignissen aus sw_livemap_feed (nur Bots, Opfer nur Bots/Kreaturen)
 * und einer Zeile zur Stadtwache: laufende Belagerung, sonst geschätzter Zeitraum der nächsten Belagerung.
 * Schätzung: mod-city-siege plant beim Serverstart und bei jedem Belagerungsbeginn die nächste in
 * CitySiege.TimerMin…TimerMax Minuten (server/konfig/modules/mod_city_siege.conf: 720…1440). Der Zeitpunkt liegt nur im
 * Speicher des Worldservers, deshalb: Basis = max(Serverstart, Beginn der letzten Belagerung) + Min/Max.
 * Andere Werte: wp option update sw_tk_timer '[720,1440]' --format=json
 * REST: /wp-json/sw/v1/ticker (nur, solange die Funktion sichtbar ist), JS aktualisiert alle 60 s.
 */
defined('ABSPATH') || exit;

const SW_TK_TIMER = [720, 1440]; // Minuten, wie CitySiege.TimerMin / TimerMax

function sw_tk_timer(): array {
    $o = get_option('sw_tk_timer');
    if (is_string($o)) $o = json_decode($o, true);
    if (is_array($o) && count($o) === 2 && (int) $o[0] > 0 && (int) $o[1] >= (int) $o[0]) return [(int) $o[0], (int) $o[1]];
    return SW_TK_TIMER;
}

/** Ab wann ein Text „vor/in …“ heißt: 3 Std 20 min, 2 Tage … */
function sw_tk_span(int $s): string {
    $s = max(0, $s);
    if ($s < 90) return 'einer Minute';
    if ($s < 3600) return intdiv($s + 30, 60) . ' Minuten';
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    if ($h < 24) return $h . ' Std' . ($m ? ' ' . $m . ' min' : '');
    $d = intdiv($s, 86400);
    return $d === 1 ? 'einem Tag' : $d . ' Tagen';
}

/** Daten für Ticker + Countdown, 30 s zwischengespeichert. */
function sw_tk_data(): array {
    $c = get_transient('sw_tk_data');
    if (is_array($c)) return $c;
    $out = ['items' => [], 'siege' => ['mode' => 'none'], 'ok' => false];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return $out;
    $n = sw_lm_db_names();
    $out['ok'] = true;

    // Ereignisse: nur Bots als Handelnde, Opfer nur Bots oder Kreaturen (wie sw_livemap_feed für Abgemeldete)
    $rows = sw_lm_rows($db, "SELECT f.id, f.ts, f.type, f.name, f.class, f.zone, f.target_name, f.target_guid, f.guid, f.value,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature, COALESCE(NULLIF(ql.Title, ''), qt.LogTitle) AS quest
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON f.type IN ('rare','boss','elite','death','defeat') AND ct.entry = f.target_entry
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        LEFT JOIN {$n['world']}.quest_template qt ON f.type = 'quest' AND qt.ID = f.target_entry
        LEFT JOIN {$n['world']}.quest_template_locale ql ON ql.ID = qt.ID AND ql.locale = 'deDE'
        WHERE f.ts >= UNIX_TIMESTAMP() - 86400 AND f.is_bot = 1 AND (f.target_guid = 0 OR f.target_bot = 1)
          AND f.type IN ('boss','rare','elite','pvp','duel','level','achievement','defeat','quest')
        ORDER BY f.id DESC LIMIT 200");
    $seen = [];
    foreach ($rows as $r) {
        $t = $r['type'];
        if ($t === 'level' && !((int) $r['value'] % 10 === 0 || (int) $r['value'] >= 55)) continue;
        if ($t === 'achievement' && preg_match('/^(Stufe \d+|.*geselle.*|Geselle.*|Gesellenprüfung|Experte.*|Fachmann.*|Meister.*|Großmeister.*)$/iu', (string) $r['target_name'])) continue;
        if (in_array($t, ['pvp', 'duel'], true) && (int) $r['target_guid'] === (int) $r['guid']) continue;
        $key = $t . '|' . $r['name'] . '|' . $r['target_name'] . '|' . $r['creature'];
        if (isset($seen[$key])) continue; // Wiederholungen (z. B. dreimal am selben Gegner gestorben) nur einmal
        $seen[$key] = 1;
        // Je Bot höchstens ein Erfolg und zwei Einträge insgesamt – sonst füllt einer mit fünf Reiterfolgen das ganze Band
        $wer = (string) $r['name'];
        if ($t === 'achievement' && isset($seen['ach|' . $wer])) continue;
        if (($seen['n|' . $wer] ?? 0) >= 2) continue;
        if ($t === 'achievement') $seen['ach|' . $wer] = 1;
        $seen['n|' . $wer] = ($seen['n|' . $wer] ?? 0) + 1;
        $txt = sw_tk_item_text($r);
        if ($txt === null) continue;
        $out['items'][] = ['ts' => (int) $r['ts'], 'type' => $t, 'name' => (string) $r['name'], 'class' => (int) $r['class'],
            'text' => $txt, 'where' => function_exists('sw_p_area') ? sw_p_area((int) $r['zone']) : ''];
        if (count($out['items']) >= 18) break;
    }

    // Belagerungen (nicht, wenn das Bot-System „Belagerungen & Karawanen“ aus ist – SW-2)
    if (function_exists('sw_system_an') && !sw_system_an('belagerung')) {
        mysqli_close($db);
        set_transient('sw_tk_data', $out, 30);
        return $out;
    }
    $sieges = sw_lm_rows($db, "SELECT city, name, cinematic, remaining FROM {$n['char']}.sw_livemap_events
        WHERE type = 'siege' AND upd >= UNIX_TIMESTAMP() - 15");
    $last = sw_lm_rows($db, "SELECT city, started, ended, outcome FROM {$n['char']}.sw_livemap_siege_history ORDER BY started DESC LIMIT 1")[0] ?? null;
    $boot = (int) (sw_lm_rows($db, "SELECT MAX(starttime) AS t FROM {$n['auth']}.uptime WHERE realmid = 1")[0]['t'] ?? 0);
    mysqli_close($db);
    $cities = defined('SW_EV_CITIES') ? SW_EV_CITIES : [];
    if ($sieges) {
        $out['siege'] = ['mode' => 'active', 'cities' => array_map(fn($s) => ['id' => (int) $s['city'],
            'name' => $cities[(int) $s['city']] ?? $s['name'], 'remaining' => (int) $s['remaining'], 'cinematic' => (bool) $s['cinematic']], $sieges)];
    } else {
        [$min, $max] = sw_tk_timer();
        $base = max($boot, (int) ($last['started'] ?? 0));
        $out['siege'] = ['mode' => $base ? 'estimate' : 'none', 'earliest' => $base ? $base + $min * 60 : 0, 'latest' => $base ? $base + $max * 60 : 0,
            'last' => $last ? ['city' => $cities[(int) $last['city']] ?? '', 'started' => (int) $last['started'], 'ended' => (int) $last['ended'],
                'fallen' => $last['outcome'] === 'gefallen'] : null];
    }
    set_transient('sw_tk_data', $out, 30);
    return $out;
}

/** Ereignis als kurzer Satz (ohne Namen, der kommt als Link davor). */
function sw_tk_item_text(array $r): ?string {
    $tg = trim((string) ($r['target_name'] !== '' ? $r['target_name'] : ($r['creature'] ?? '')));
    switch ($r['type']) {
        case 'boss': return $tg !== '' ? 'bezwingt ' . $tg : 'bezwingt einen Boss';
        case 'rare': return $tg !== '' ? 'erlegt den seltenen Gegner ' . $tg : 'erlegt einen seltenen Gegner';
        case 'elite': return $tg !== '' ? 'besiegt ' . $tg : null;
        case 'pvp': return $tg !== '' ? 'siegt im Kampf gegen ' . $tg : null;
        case 'duel': return $tg !== '' ? 'gewinnt ein Duell gegen ' . $tg : 'gewinnt ein Duell';
        case 'level': return 'erreicht Stufe ' . (int) $r['value'];
        case 'achievement': return $tg !== '' ? 'erringt „' . $tg . '“' : null;
        case 'defeat': return $tg !== '' ? 'unterliegt ' . $tg : 'muss eine Niederlage einstecken';
        case 'quest': $q = trim((string) ($r['quest'] ?? '')); return $q !== '' ? 'erfüllt „' . $q . '“' : null;
    }
    return null;
}

const SW_TK_ICON = ['boss' => '♛', 'rare' => '◆', 'elite' => '✦', 'pvp' => '⚔', 'duel' => '⚔', 'level' => '▲', 'achievement' => '★', 'defeat' => '✝', 'quest' => '✉'];

function sw_tk_items_html(array $items): string {
    if (!$items) return '<li class="sw-tk-item sw-tk-empty">Gerade ist es ruhig in Azeroth.</li>';
    $h = '';
    foreach ($items as $i) {
        $name = function_exists('sw_p_class_span') ? sw_p_class_span($i['class'], $i['name']) : esc_html($i['name']);
        $h .= '<li class="sw-tk-item t-' . esc_attr($i['type']) . '"><span class="sw-tk-ico" aria-hidden="true">' . (SW_TK_ICON[$i['type']] ?? '•') . '</span>'
            . '<time class="sw-tk-time" datetime="' . esc_attr(gmdate('c', $i['ts'])) . '">' . esc_html(wp_date('H:i', $i['ts'])) . '</time> '
            . '<a class="sw-tk-who" href="' . esc_url(home_url('/charakter/' . rawurlencode($i['name']) . '/')) . '">' . $name . '</a> '
            . esc_html($i['text']) . ($i['where'] !== '' ? ' <span class="sw-tk-where">· ' . esc_html($i['where']) . '</span>' : '') . '</li>';
    }
    return $h;
}

/** Kurze Dauer für den Lauftext: „10 Std“, „1 Std 20 min“, „35 min“. */
function sw_tk_short(int $s): string {
    $s = max(0, $s);
    if ($s < 3600) return max(1, intdiv($s + 30, 60)) . ' min';
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    return $h >= 2 ? $h . ' Std' : $h . ' Std' . ($m ? ' ' . $m . ' min' : '');
}

/** Laufende Belagerung als roter Hinweis, der vorne fest stehen bleibt – sonst ''. */
function sw_tk_alarm_html(array $s): string {
    if ($s['mode'] !== 'active' || empty($s['cities'])) return '';
    $parts = array_map(fn($c) => '<a href="' . esc_url(add_query_arg('stadt', $c['id'], home_url('/karte/'))) . '"><strong>' . esc_html($c['name']) . '</strong> '
        . ($c['cinematic'] ? 'wird gleich angegriffen' : 'wird belagert') . ($c['remaining'] > 0 ? ' · noch ' . esc_html(sw_tk_short((int) $c['remaining'])) : '') . '</a>', $s['cities']);
    return '<span class="sw-tk-alarm"><span class="sw-tk-badge is-alarm">Alarm</span> ' . implode(' · ', $parts) . '</span>';
}

/** Stadtwache als ein kurzer Eintrag im Lauftext (ohne Alarm – der steht vorne fest). */
function sw_tk_siege_item(array $s): string {
    if (function_exists('sw_system_an') && !sw_system_an('belagerung')) return '';   // SW-2: Belagerungen aus
    $now = time();
    $txt = 'alle Hauptstädte sind ruhig';
    if ($s['mode'] === 'active') {
        $txt = 'Belagerung läuft – siehe Alarm';
    } elseif ($s['mode'] === 'estimate' && $now < $s['earliest']) {
        $a = sw_tk_short($s['earliest'] - $now);
        $b = sw_tk_short($s['latest'] - $now);
        // „10–22 Std“, wenn beides volle Stunden sind, sonst „50 min bis 3 Std“
        $span = preg_match('/^(\d+) Std$/', $a, $m1) && preg_match('/^(\d+) Std$/', $b, $m2) ? $m1[1] . '–' . $m2[1] . ' Std' : $a . ' bis ' . $b;
        $txt = 'nächste Belagerung in <strong>' . esc_html($span) . '</strong>';
    } elseif ($s['mode'] === 'estimate' && $now < $s['latest']) {
        $txt = '<strong>Belagerung jederzeit möglich</strong> (spätestens in ' . esc_html(sw_tk_short($s['latest'] - $now)) . ')';
    } elseif (!empty($s['last']['city'])) {
        $txt = 'zuletzt ' . esc_html($s['last']['city']) . ' ' . (!empty($s['last']['fallen']) ? 'gefallen' : 'gehalten');
    }
    return '<li class="sw-tk-item t-wache"><span class="sw-tk-ico" aria-hidden="true">⛨</span><a class="sw-tk-who" href="'
        . esc_url(home_url('/stadtwache/')) . '">Stadtwache</a>: ' . $txt . '</li>';
}

/** Börse im Lauftext: Gold-Index, größter Gewinner/Verlierer (24 h), Stand der Häuser. */
function sw_tk_boerse_items(): string {
    if (!function_exists('sw_bo_kennzahlen') || !function_exists('sw_sw_on') || !sw_sw_on('boerse')) return '';
    $d = sw_bo_kennzahlen();
    if (!isset($d['idx'])) return '';
    $pct = function (?float $p, int $dec = 1): string {
        if ($p === null) return '';
        $p = round($p, $dec);
        $cls = $p > 0.0001 ? 'sw-tk-up' : ($p < -0.0001 ? 'sw-tk-down' : 'sw-tk-flat');
        return ' <span class="' . $cls . '">' . ($p > 0.0001 ? '▲ +' : ($p < -0.0001 ? '▼ −' : '■ ')) . esc_html(number_format_i18n(abs($p), $dec)) . ' %</span>';
    };
    $li = fn(string $ico, string $body) => '<li class="sw-tk-item t-boerse"><span class="sw-tk-ico" aria-hidden="true">' . $ico . '</span>' . $body . '</li>';
    $ware = fn(array $w) => '<a href="' . esc_url(function_exists('sw_bo_url') ? sw_bo_url($w['id'], $w['name']) : home_url('/boerse/')) . '">' . esc_html($w['name']) . '</a>';
    $h = '';
    // Marktmeldung der letzten 12 Stunden (Belagerung, Kriegsgerüchte, Schlachtzugswoche, Feste)
    if (function_exists('sw_bo_news')) {
        foreach (sw_bo_news(1) as $m) {
            if ((int) $m['zeit'] >= time() - 12 * HOUR_IN_SECONDS) {
                $h .= $li('📣', '<a class="sw-tk-who" href="' . esc_url(home_url('/boerse/')) . '">Marktmeldung</a>: ' . esc_html($m['titel']));
            }
        }
    }
    $h .= $li('⚖', '<a class="sw-tk-who" href="' . esc_url(home_url('/boerse/')) . '">Börse</a>: Gold-Index <strong>' . esc_html(number_format_i18n($d['idx'], 1)) . '</strong>'
        . $pct($d['chg']) . ' <span class="sw-tk-where">· 24 Std</span>');
    if (!empty($d['top'])) $h .= $li('▲', 'Kursgewinner ' . $ware($d['top']) . $pct($d['top']['chg'], 0));
    if (!empty($d['flop'])) $h .= $li('▼', 'Kursverlierer ' . $ware($d['flop']) . $pct($d['flop']['chg'], 0));
    $r = (int) ($d['haeuser']['Rothschild']['gold'] ?? 0);
    $p = (int) ($d['haeuser']['Preismauerer']['gold'] ?? 0);
    if ($r || $p) {
        $g = fn(int $c) => number_format_i18n(intdiv($c, 10000)) . ' Gold';
        $lead = $r === $p ? 'Gleichstand der Häuser' : ($r > $p ? 'Haus Rothschild führt' : 'Haus Preismauerer führt');
        $h .= $li('♜', '<a class="sw-tk-who" href="' . esc_url(home_url('/boerse/haeuser/')) . '">Wölfe der Beutebucht</a>: ' . esc_html($lead)
            . ' – <span class="sw-tk-r">Rothschild ' . esc_html($g($r)) . '</span> zu <span class="sw-tk-p">Preismauerer ' . esc_html($g($p)) . '</span>');
    }
    return $h;
}

/** Alter Name, falls noch jemand ihn aufruft. */
function sw_tk_siege_html(array $s): string {
    return sw_tk_alarm_html($s);
}

function sw_tk_html(): string {
    $d = sw_tk_data();
    if (!$d['ok']) return '';
    $items = (string) apply_filters('sw_ticker_extra', '') . sw_tk_siege_item($d['siege']) . sw_tk_boerse_items() . sw_tk_items_html($d['items']);
    return '<section id="sw-tk" class="sw-tk" aria-label="Live-Ticker" data-src="' . esc_url(sw_takt_url('ticker')) . '">'
        . '<div class="sw-tk-track"><span class="sw-tk-head" aria-hidden="true">Live</span>'
        . '<div class="sw-tk-fix" aria-live="polite">' . sw_tk_alarm_html($d['siege']) . '</div>'
        . '<div class="sw-tk-viewport"><div class="sw-tk-roll">'
        . '<ul class="sw-tk-list">' . $items . '</ul><ul class="sw-tk-list sw-tk-dup" aria-hidden="true">' . $items . '</ul>'
        . '</div></div></div></section>';
}

// ---------------------------------------------------------------- Ausgabe: eine schmale Laufzeile ganz oben, auf jeder Seite
// Seit 2026-11-20 im <header> selbst: Er ist „sticky“, so bleibt der Ticker mit dem Menü oben stehen, ohne Lücke dazwischen.
add_filter('render_block', function ($html, $block) {
    if (($block['blockName'] ?? '') !== 'core/template-part' || ($block['attrs']['slug'] ?? '') !== 'header') return $html;
    if (is_admin() || !sw_sw_on('ticker')) return $html;
    static $done = false;
    if ($done) return $html;
    $done = true;
    $tk = sw_tk_html();
    if ($tk === '') return $html;
    $n = 0;
    $out = preg_replace('#^(\s*<header\b[^>]*>)#', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $tk), $html, 1, $n);
    return $n ? $out : $tk . $html;
}, 10, 2);

add_action('wp_enqueue_scripts', function () {
    if (!sw_sw_on('ticker')) return;
    wp_enqueue_style('sw-tk', sw_sw_asset('ticker.css'), [], null);
    wp_enqueue_script('sw-tk', sw_sw_asset('ticker.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
});

// ---------------------------------------------------------------- REST
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/ticker', ['methods' => 'GET',
        'permission_callback' => fn() => sw_sw_on('ticker'),
        'callback' => function () {
            // SW-670: ganzer Ticker einmal je 20 s (Schnellweg sw-takt.php?n=ticker), vorher je Abruf Börse + HTML neu
            $r = new WP_REST_Response(sw_takt('ticker', 20, function () {
                $d = sw_tk_data();
                return ['ok' => $d['ok'], 'alarm' => sw_tk_alarm_html($d['siege']),
                    'items' => (string) apply_filters('sw_ticker_extra', '') . sw_tk_siege_item($d['siege']) . sw_tk_boerse_items() . sw_tk_items_html($d['items']),
                    'count' => count($d['items'])];
            }));
            $r->header('Cache-Control', 'no-store');
            return $r;
        }]);
});
