<?php
/*
 * Funktion „Fraktionskrieg & Stadtmoral“ ([sw_fraktionskrieg], Seite /fraktionskrieg/).
 * Wochenwertung (Mo–So, Ortszeit) Allianz gegen Horde:
 *  - Belagerungen aus sw_livemap_siege_history (gehalten → Verteidiger, gefallen → Angreifer), live gelesen
 *  - Bosskills und Erfolge aus sw_livemap_feed – alle 5 Minuten in wp_sw_fk_woche aufsummiert (Feed hält nur 24 h)
 *  - Ehrenhafte Siege: Zuwachs von characters.totalKills je Fraktion seit Wochenbeginn (Schnappschuss in sw_fk_ehre)
 *  - Börsengewinne der Wölfe der Beutebucht: realisierter Gewinn je 10 Gold = 1 Punkt (Haus Rothschild → Horde, Haus Preismauerer → Allianz),
 *    live aus features/boerse.php (sw_bo_house_week_profit), nur wenn die Börse eingeschaltet ist
 * Stadtmoral der 8 Hauptstädte (SW_EV_CITIES): Start 70, abgewehrt +10, gefallen −20, je Tag 5 Punkte zurück Richtung 70.
 * Von Hand: wp sw-fraktionskrieg takt
 */
defined('ABSPATH') || exit;

const SW_FK_DB = 1;
const SW_FK_PUNKTE = ['gehalten' => 250, 'erobert' => 400, 'boss' => 10, 'erfolg' => 1, 'ehre' => 3, 'handel' => 1];
const SW_FK_ARTEN = ['gehalten' => 'Belagerungen abgewehrt', 'erobert' => 'Städte erobert', 'boss' => 'Bosse besiegt',
    'erfolg' => 'Erfolge errungen', 'ehre' => 'Ehrenhafte Siege', 'handel' => 'Börsengewinne der Wölfe (je 10 Gold)'];
/** Punktearten zum Anzeigen – ohne Belagerungen, wenn das System aus ist (SW-2). */
function sw_fk_arten(): array {
    return (!function_exists('sw_system_an') || sw_system_an('belagerung')) ? SW_FK_ARTEN : array_diff_key(SW_FK_ARTEN, ['gehalten' => 1, 'erobert' => 1]);
}
const SW_FK_WAPPEN = [0 => '#2f5fb3', 1 => '#a8743a', 2 => '#7a5bb5', 3 => '#3c9bc4', 4 => '#b3261b', 5 => '#5f8a2e', 6 => '#b5823c', 7 => '#d0532d'];
const SW_FK_MORAL = ['start' => 70, 'gehalten' => 10, 'gefallen' => -20, 'pro_tag' => 5];

function sw_fk_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_fk_woche';
}

function sw_fk_install(): void {
    if ((int) get_option('sw_fk_db') >= SW_FK_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_fk_table() . " (
  woche int(10) unsigned NOT NULL,
  fraktion char(1) NOT NULL,
  art varchar(12) NOT NULL,
  anzahl int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (woche,fraktion,art)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_fk_db', SW_FK_DB, false);
}

/** Montag 00:00 (Ortszeit) der Woche von $ts. */
function sw_fk_week(int $ts): int {
    $d = (new DateTime('@' . $ts))->setTimezone(wp_timezone());
    $d->modify('monday this week')->setTime(0, 0);
    return $d->getTimestamp();
}

function sw_fk_alliance_races(): string {
    return implode(',', array_map('intval', defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11]));
}

function sw_fk_city_alliance(int $city): bool {
    return in_array($city, defined('SW_EV_ALLIANCE') ? SW_EV_ALLIANCE : [0, 1, 2, 3], true);
}

// ---------------------------------------------------------------- Takt
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_fk_takt')) wp_schedule_event(time() + 240, 'sw_5min', 'sw_fk_takt');
});
add_action('sw_fk_takt', 'sw_fk_takt');

function sw_fk_takt(): array {
    $sum = ['boss' => 0, 'erfolg' => 0, 'ehre' => [], 'belagerungen' => 0];
    if (!function_exists('sw_lm_connect')) return $sum;
    sw_fk_install();
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    global $wpdb;
    $t = sw_fk_table();
    $now = time();
    $ally = sw_fk_alliance_races();

    // Feed: Bosse und Erfolge
    $last = (int) get_option('sw_fk_feed_id', 0);
    $add = [];
    foreach (sw_lm_rows($db, "SELECT f.id, f.ts, f.type, (c.race IN ($ally)) AS ally FROM {$n['char']}.sw_livemap_feed f
            JOIN {$n['char']}.characters c ON c.guid = f.guid
            WHERE f.id > $last AND f.type IN ('boss','achievement') ORDER BY f.id LIMIT 5000") as $e) {
        $art = $e['type'] === 'boss' ? 'boss' : 'erfolg';
        $k = sw_fk_week((int) $e['ts']) . '|' . ((int) $e['ally'] ? 'a' : 'h') . '|' . $art;
        $add[$k] = ($add[$k] ?? 0) + 1;
        $sum[$art]++;
        $last = max($last, (int) $e['id']);
    }
    foreach ($add as $k => $cnt) {
        [$w, $f, $art] = explode('|', $k);
        $wpdb->query($wpdb->prepare("INSERT INTO $t (woche,fraktion,art,anzahl) VALUES (%d,%s,%s,%d) ON DUPLICATE KEY UPDATE anzahl = anzahl + VALUES(anzahl)", $w, $f, $art, $cnt));
    }
    update_option('sw_fk_feed_id', $last, false);

    // Ehrenhafte Siege: Zuwachs seit Wochenbeginn
    $week = sw_fk_week($now);
    $res = @mysqli_query($db, "SELECT SUM(IF(race IN ($ally), totalKills, 0)) AS a, SUM(IF(race IN ($ally), 0, totalKills)) AS h FROM {$n['char']}.characters");
    if ($res && ($r = mysqli_fetch_assoc($res))) {
        $cur = ['a' => (int) $r['a'], 'h' => (int) $r['h']];
        $base = get_option('sw_fk_ehre');
        if (!is_array($base) || (int) ($base['woche'] ?? 0) !== $week) {
            $base = ['woche' => $week, 'a' => $cur['a'], 'h' => $cur['h']];
            update_option('sw_fk_ehre', $base, false);
        }
        foreach (['a', 'h'] as $f) {
            $d = max(0, $cur[$f] - (int) $base[$f]);
            $wpdb->query($wpdb->prepare("INSERT INTO $t (woche,fraktion,art,anzahl) VALUES (%d,%s,'ehre',%d) ON DUPLICATE KEY UPDATE anzahl = VALUES(anzahl)", $week, $f, $d));
            $sum['ehre'][$f] = $d;
        }
    }

    // Stadtmoral
    $m = sw_fk_moral_get();
    $elapsed = max(0, $now - (int) $m['t']);
    foreach ($m['v'] as $city => $v) {
        $step = SW_FK_MORAL['pro_tag'] * $elapsed / 86400;
        $diff = SW_FK_MORAL['start'] - $v;
        $m['v'][$city] = abs($diff) <= $step ? (float) SW_FK_MORAL['start'] : $v + ($diff > 0 ? $step : -$step);
    }
    $m['t'] = $now;
    foreach (sw_lm_rows($db, "SELECT id, city, outcome FROM {$n['char']}.sw_livemap_siege_history WHERE id > " . (int) $m['sid'] . ' ORDER BY id') as $s) {
        $c = (int) $s['city'];
        if (isset($m['v'][$c])) {
            $m['v'][$c] = max(0.0, min(100.0, $m['v'][$c] + SW_FK_MORAL[$s['outcome'] === 'gefallen' ? 'gefallen' : 'gehalten']));
        }
        $m['sid'] = max((int) $m['sid'], (int) $s['id']);
        $sum['belagerungen']++;
    }
    update_option('sw_fk_moral', $m, false);
    mysqli_close($db);
    $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE woche < %d", $now - 120 * DAY_IN_SECONDS));
    delete_transient('sw_fk_html');
    return $sum;
}

function sw_fk_moral_get(): array {
    $m = get_option('sw_fk_moral');
    if (!is_array($m) || !isset($m['v'])) {
        $cities = defined('SW_EV_CITIES') ? array_keys(SW_EV_CITIES) : range(0, 7);
        $m = ['v' => array_fill_keys($cities, (float) SW_FK_MORAL['start']), 't' => time(), 'sid' => 0];
    }
    return $m;
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-fraktionskrieg', new class {
        /** Sammelt Punkte und rechnet die Stadtmoral jetzt. */
        public function takt() {
            WP_CLI::log(wp_json_encode(sw_fk_takt()));
        }
    });
}

add_action('wp_enqueue_scripts', function () {
    if (is_page('fraktionskrieg') && sw_sw_on('fraktionskrieg')) wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
});

// ---------------------------------------------------------------- Wertung
/** Punkte einer Woche: ['a' => [art => anzahl], 'h' => …, 'sum' => ['a' => x, 'h' => y]]. */
function sw_fk_score(int $week, array $sieges): array {
    global $wpdb;
    $out = ['a' => array_fill_keys(array_keys(SW_FK_ARTEN), 0), 'h' => array_fill_keys(array_keys(SW_FK_ARTEN), 0)];
    foreach ($wpdb->get_results($wpdb->prepare('SELECT fraktion, art, anzahl FROM ' . sw_fk_table() . ' WHERE woche = %d', $week), ARRAY_A) as $r) {
        if (isset($out[$r['fraktion']][$r['art']])) $out[$r['fraktion']][$r['art']] = (int) $r['anzahl'];
    }
    if (function_exists('sw_bo_house_week_profit')) {
        foreach (sw_bo_house_week_profit($week) as $f => $gold) if (isset($out[$f])) $out[$f]['handel'] = intdiv(max(0, (int) $gold), 10);
    }
    foreach ($sieges as $s) {
        if (sw_fk_week((int) $s['ended']) !== $week) continue;
        $def = sw_fk_city_alliance((int) $s['city']) ? 'a' : 'h';
        if ($s['outcome'] === 'gefallen') $out[$def === 'a' ? 'h' : 'a']['erobert']++;
        else $out[$def]['gehalten']++;
    }
    foreach (['a', 'h'] as $f) {
        $p = 0;
        foreach ($out[$f] as $art => $cnt) $p += $cnt * SW_FK_PUNKTE[$art];
        $out['sum'][$f] = $p;
    }
    return $out;
}

// ---------------------------------------------------------------- Seite /fraktionskrieg/
add_shortcode('sw_fraktionskrieg', function () {
    $html = get_transient('sw_fk_html');
    if (is_string($html)) return $html;
    $html = sw_fk_render();
    set_transient('sw_fk_html', $html, 120);
    return $html;
});

function sw_fk_render(): string {
    sw_fk_install();
    $now = time();
    $week = sw_fk_week($now);
    $prev = sw_fk_week($week - 3 * DAY_IN_SECONDS);
    $sieges = [];
    $running = [];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $sieges = sw_lm_rows($db, "SELECT city, outcome, ended FROM {$n['char']}.sw_livemap_siege_history WHERE ended >= " . ($week - 35 * DAY_IN_SECONDS));
        foreach (sw_lm_rows($db, "SELECT city FROM {$n['char']}.sw_livemap_events WHERE type = 'siege' AND upd >= UNIX_TIMESTAMP() - 30") as $e) $running[(int) $e['city']] = true;
        mysqli_close($db);
    }
    $s = sw_fk_score($week, $sieges);
    $a = $s['sum']['a'];
    $hp = $s['sum']['h'];
    $pct = ($a + $hp) > 0 ? round(100 * $a / ($a + $hp), 1) : 50;
    $sunday = (new DateTime('@' . ($week + 6 * DAY_IN_SECONDS + 3600)))->setTimezone(wp_timezone());
    $lead = $a === $hp ? 'Gleichstand – noch ist alles offen.' : (($a > $hp ? 'Die Allianz' : 'Die Horde') . ' führt mit ' . number_format_i18n(abs($a - $hp)) . ' Punkten Vorsprung.');

    $h = '<div class="sw-ehre sw-fk">';
    $h .= '<p class="sw-lead">Jede Woche ringen Allianz und Horde um die Vorherrschaft. Punkte gibt es für ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'abgewehrte und gewonnene Belagerungen, ' : '')
        . 'besiegte Bosse, errungene Erfolge, ehrenhafte Siege und die Börsengewinne der <a href="' . esc_url(home_url('/boerse/haeuser/')) . '">Wölfe der Beutebucht</a>. Abrechnung ist Sonntag um Mitternacht.</p>';
    $vor = $h; // Stand nach der Einleitung – für den Leer-Fall unten
    $h .= '<section class="sw-fk-banner" aria-label="Punktestand dieser Woche"><p class="fk-week">Woche vom ' . esc_html(wp_date('j. F', $week))
        . ' bis ' . esc_html($sunday->format('j.')) . ' ' . esc_html(wp_date('F', $sunday->getTimestamp())) . '</p>'
        . '<div class="fk-sides"><div class="fk-side fk-a"><span>Allianz</span><strong>' . number_format_i18n($a) . '</strong></div>'
        . '<div class="fk-vs">gegen</div><div class="fk-side fk-h"><span>Horde</span><strong>' . number_format_i18n($hp) . '</strong></div></div>'
        . '<div class="fk-rope" role="img" aria-label="Allianz ' . $pct . ' Prozent, Horde ' . (100 - $pct) . ' Prozent"><i class="fk-rope-a" style="width:' . $pct . '%"></i>'
        . '<i class="fk-knot" style="left:' . $pct . '%"></i></div><p class="fk-lead">' . esc_html($lead) . '</p></section>';

    // Aufschlüsselung
    $h .= '<h2>So kamen die Punkte zustande</h2><div class="sw-table-wrap"><table class="sw-table sw-fk-table"><thead><tr><th>Wofür</th><th>Punkte je</th>'
        . '<th class="fk-a">Allianz</th><th class="fk-h">Horde</th></tr></thead><tbody>';
    foreach (sw_fk_arten() as $art => $label) {
        $h .= '<tr><td>' . esc_html($label) . '</td><td>' . (int) SW_FK_PUNKTE[$art] . '</td>'
            . '<td>' . number_format_i18n($s['a'][$art]) . ' <span class="sw-muted">(' . number_format_i18n($s['a'][$art] * SW_FK_PUNKTE[$art]) . ')</span></td>'
            . '<td>' . number_format_i18n($s['h'][$art]) . ' <span class="sw-muted">(' . number_format_i18n($s['h'][$art] * SW_FK_PUNKTE[$art]) . ')</span></td></tr>';
    }
    $h .= '<tr class="fk-total"><td>Gesamt</td><td></td><td>' . number_format_i18n($a) . '</td><td>' . number_format_i18n($hp) . '</td></tr></tbody></table></div>';

    // Vorwochen
    $h .= '<h2>Die letzten Wochen</h2>';
    $rows = '';
    global $wpdb;
    $first = (int) $wpdb->get_var('SELECT MIN(woche) FROM ' . sw_fk_table());
    for ($i = 1, $w = $prev; $i <= 4 && $first && $w >= $first; $i++, $w = sw_fk_week($w - 3 * DAY_IN_SECONDS)) {
        $ps = sw_fk_score($w, $sieges);
        $pa = $ps['sum']['a'];
        $ph = $ps['sum']['h'];
        $win = $pa === $ph ? '<span class="fk-badge">Unentschieden</span>' : ($pa > $ph ? '<span class="fk-badge fk-a">Allianz</span>' : '<span class="fk-badge fk-h">Horde</span>');
        $rows .= '<li>' . $win . ' <strong>' . esc_html(wp_date('j. M', $w)) . ' – ' . esc_html(wp_date('j. M', $w + 6 * DAY_IN_SECONDS + 3600)) . '</strong> '
            . '<span class="sw-muted">' . number_format_i18n($pa) . ' zu ' . number_format_i18n($ph) . '</span></li>';
    }
    $h .= $rows ? '<ul class="sw-fk-weeks">' . $rows . '</ul>'
        : '<p class="sw-muted">Dies ist die erste gewertete Woche. Der erste Wochensieger wird am Sonntag um Mitternacht gekürt.</p>';
    // Erste Woche, 0:0, kein einziges Ereignis und keine laufende Belagerung: Bild statt Punktetafel, Nullen-Tabelle und leerer Vorwochen
    if ($rows === '' && !$running && !array_filter($s['a']) && !array_filter($s['h']) && function_exists('sw_leer')) {
        $h = $vor . sw_leer('fraktionskrieg', ['text' => 'Die Banner hängen schlaff, die Punktetafel steht auf null. Die Woche ist noch jung – abgerechnet wird am Sonntag um Mitternacht.']);
    }

    // Stadtmoral (hängt an den Belagerungen, SW-2)
    if (!(!function_exists('sw_system_an') || sw_system_an('belagerung'))) return $h . '<p class="sw-muted sw-fk-foot">Punkte werden alle fünf Minuten nachgetragen. Ehrenhafte Siege zählen ab dem ersten Schnappschuss der Woche.</p></div>';
    $m = sw_fk_moral_get();
    $h .= '<h2>Stadtmoral</h2><p class="sw-muted">Wie zuversichtlich die Bürger sind: Eine abgewehrte Belagerung hebt die Stimmung (+10), '
        . 'eine verlorene drückt sie schwer (−20). Mit jedem ruhigen Tag pendelt sie sich wieder bei 70 ein.</p><div class="sw-fk-moral">';
    foreach ((defined('SW_EV_CITIES') ? SW_EV_CITIES : []) as $id => $name) {
        $v = (int) round($m['v'][$id] ?? SW_FK_MORAL['start']);
        $word = $v >= 85 ? 'Feierlaune' : ($v >= 65 ? 'zuversichtlich' : ($v >= 45 ? 'besorgt' : ($v >= 25 ? 'verängstigt' : 'verzweifelt')));
        $col = SW_FK_WAPPEN[$id] ?? '#E2B04A';
        $h .= '<div class="fk-city ' . (sw_fk_city_alliance($id) ? 'fk-a' : 'fk-h') . '" style="--fk-col:' . esc_attr($col) . '">'
            . '<span class="fk-crest" aria-hidden="true">' . esc_html(mb_substr($name, $name === 'Die Exodar' ? 4 : 0, 1)) . '</span>'
            . '<div class="fk-city-main"><p class="fk-city-name"><strong>' . esc_html($name) . '</strong>'
            . (!empty($running[$id]) ? ' <span class="fk-siege">wird belagert!</span>' : '') . '</p>'
            . '<div class="fk-meter" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $v . '" aria-label="Moral ' . esc_attr($name) . '"><i style="width:' . $v . '%"></i></div>'
            . '<p class="sw-muted fk-word">' . esc_html($word) . '</p></div><span class="fk-moral-badge" title="Moral">' . $v . '</span></div>';
    }
    $h .= '</div>';
    return $h . '<p class="sw-muted sw-fk-foot">Punkte werden alle fünf Minuten nachgetragen. Ehrenhafte Siege zählen ab dem ersten Schnappschuss der Woche.</p></div>';
}
