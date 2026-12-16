<?php
/*
 * Funktion „Gedenkstätte der Gefallenen“ ([sw_gedenkstaette], Seite /gedenkstaette/).
 * Datenquellen (nur Bots, echte Spieler werden gar nicht erst gespeichert):
 *  - sw_livemap_feed „defeat“ (Bot von seltenem Gegner/Boss getötet) und „pvp“ (Bot von Spieler/Bot getötet), mit Gegner;
 *    der Feed hält nur 24 h, darum übernimmt sw_gd_takt() alle 5 Minuten neue Einträge in eine eigene Tabelle.
 *  - character_achievement_progress, Kriterium 111 („Tode insgesamt“, Statistik 60): Todeszähler je Charakter.
 *    Steigt er, ohne dass der Feed etwas meldete, wird der Tod mit der aktuellen Zone aus sw_livemap verbucht.
 *  - Kriterien 147 (ertrunken), 148 (Erschöpfung), 149 (Sturz), 150/151 (Feuer und Lava), 5594 (von Spielern) für die Todesarten.
 * Von Hand: wp sw-gedenken takt
 */
defined('ABSPATH') || exit;

const SW_GD_DB = 1;
const SW_GD_CRIT_TOTAL = 111;
const SW_GD_ARTEN = [
    147 => ['Ertrunken', 'Schwimmflügel wären eine Überlegung wert.'],
    149 => ['Abgestürzt', 'Der Boden kam schneller als gedacht.'],
    150 => ['Verbrannt', 'Lava ist kein Whirlpool.'],
    148 => ['Erschöpft', 'Zu weit hinausgeschwommen.'],
    5594 => ['Von Spielern besiegt', 'Im Zweikampf unterlegen.'],
];
const SW_GD_INSCHRIFTEN = [
    'Wollte nur kurz nachsehen, was hinter dem Hügel ist.',
    'Hier ruht eine tapfere Seele. Wieder einmal.',
    'Der Geistheiler kennt den Namen schon auswendig.',
    'Tapfer gekämpft, schlecht gezielt.',
    'Ruhe in Frieden – bis zur nächsten Wiederbelebung.',
    'Hatte noch drei Heiltränke in der Tasche.',
    'Letzte Worte: „Den schaffe ich allein.“',
    'Die Rüstung war schon vorher kaputt.',
    'Kommt gleich wieder. Versprochen.',
    'Letzter Wunsch: ein Heiler in der Nähe.',
    'Hier liegt Mut. Und ein bisschen Leichtsinn.',
    'Nicht umsonst gefallen – der Gegner bekam Erfahrung.',
    'Der Reparaturschmied trauert am meisten.',
    'War zur falschen Zeit am richtigen Ort.',
    'Vom Pech verfolgt, vom Gegner eingeholt.',
    'Ging voran. Leider allein.',
    'Hielt die Stellung. Die Stellung hielt nicht.',
    'Möge der Friedhof nah und der Weg zur Leiche kurz sein.',
];

function sw_gd_t(string $what): string {
    global $wpdb;
    return $wpdb->prefix . ($what === 'tode' ? 'sw_gd_tode' : 'sw_gd_zaehler');
}

function sw_gd_install(): void {
    if ((int) get_option('sw_gd_db') >= SW_GD_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $cc = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sw_gd_t('tode') . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts int(10) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  rasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  zone int(10) unsigned NOT NULL DEFAULT 0,
  kreatur int(10) unsigned NOT NULL DEFAULT 0,
  gegner varchar(100) NOT NULL DEFAULT '',
  art varchar(12) NOT NULL DEFAULT '',
  anzahl smallint(5) unsigned NOT NULL DEFAULT 1,
  feed_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY ts (ts),
  KEY feed_id (feed_id)
) $cc;");
    dbDelta('CREATE TABLE ' . sw_gd_t('zaehler') . " (
  guid int(10) unsigned NOT NULL,
  zaehler int(10) unsigned NOT NULL DEFAULT 0,
  monat int(10) unsigned NOT NULL DEFAULT 0,
  monat_start int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (guid)
) $cc;");
    if (!get_option('sw_gd_start')) update_option('sw_gd_start', time(), false);
    update_option('sw_gd_db', SW_GD_DB, false);
}

// ---------------------------------------------------------------- Takt
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_gd_takt')) wp_schedule_event(time() + 180, 'sw_5min', 'sw_gd_takt');
});
add_action('sw_gd_takt', 'sw_gd_takt');

function sw_gd_takt(): array {
    $sum = ['feed' => 0, 'zaehler' => 0];
    if (!function_exists('sw_lm_connect')) return $sum;
    sw_gd_install();
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    global $wpdb;
    $tt = sw_gd_t('tode');
    $tz = sw_gd_t('zaehler');
    $now = time();

    // 1) Feed: Niederlagen und PvP-Tode von Bots
    $last = (int) get_option('sw_gd_feed_id', 0);
    $feed = sw_lm_rows($db, "SELECT f.id, f.ts, f.type, f.guid, f.name, f.is_bot, f.class, f.level, f.zone, f.target_entry, f.target_guid,
            f.target_name, f.target_bot, COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature, v.race, v.class AS vclass, v.level AS vlevel,
            (UPPER(ka.username) LIKE 'RNDBOT%') AS kbot
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry AND f.type = 'defeat'
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        JOIN {$n['char']}.characters v ON v.guid = IF(f.type = 'pvp', f.target_guid, f.guid)
        JOIN {$n['auth']}.account va ON va.id = v.account AND UPPER(va.username) LIKE 'RNDBOT%'
        LEFT JOIN {$n['char']}.characters k ON k.guid = f.guid AND f.type = 'pvp'
        LEFT JOIN {$n['auth']}.account ka ON ka.id = k.account
        WHERE f.id > $last AND ((f.type = 'defeat' AND f.is_bot = 1) OR (f.type = 'pvp' AND f.target_bot = 1 AND f.target_guid <> f.guid))
        ORDER BY f.id LIMIT 2000");
    $perGuid = [];
    foreach ($feed as $e) {
        $pvp = $e['type'] === 'pvp';
        $victim = $pvp ? (int) $e['target_guid'] : (int) $e['guid'];
        $wpdb->insert($tt, [
            'ts' => (int) $e['ts'], 'guid' => $victim, 'name' => $pvp ? (string) $e['target_name'] : (string) $e['name'],
            'klasse' => (int) ($pvp ? $e['vclass'] : $e['class']), 'rasse' => (int) $e['race'], 'stufe' => (int) ($pvp ? $e['vlevel'] : $e['level']),
            'zone' => (int) $e['zone'], 'kreatur' => $pvp ? 0 : (int) $e['target_entry'],
            'gegner' => $pvp ? ((int) $e['kbot'] ? (string) $e['name'] : 'ein Abenteurer') : (string) $e['creature'],
            'art' => $pvp ? 'pvp' : 'kreatur', 'anzahl' => 1, 'feed_id' => (int) $e['id'],
        ]);
        $perGuid[$victim] = ($perGuid[$victim] ?? 0) + 1;
        $last = max($last, (int) $e['id']);
        $sum['feed']++;
    }
    update_option('sw_gd_feed_id', $last, false);

    // 2) Todeszähler (Statistik „Tode insgesamt“) der Bots
    $res = @mysqli_query($db, "SELECT p.guid, p.counter, c.name, c.class, c.race, c.level, l.zone, l.upd
        FROM {$n['char']}.character_achievement_progress p
        JOIN {$n['char']}.characters c ON c.guid = p.guid JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.sw_livemap l ON l.guid = p.guid
        WHERE p.criteria = " . SW_GD_CRIT_TOTAL . " AND UPPER(a.username) LIKE 'RNDBOT%'");
    if ($res) {
        $old = [];
        foreach ($wpdb->get_results("SELECT guid, zaehler, monat, monat_start FROM $tz", ARRAY_A) as $r) $old[(int) $r['guid']] = $r;
        $month = (int) wp_date('Ym');
        $vals = [];
        while ($r = mysqli_fetch_assoc($res)) {
            $g = (int) $r['guid'];
            $c = (int) $r['counter'];
            $o = $old[$g] ?? null;
            if ($o) {
                $d = $c - (int) $o['zaehler'];
                $rest = $d - ($perGuid[$g] ?? 0);
                if ($d > 0 && $rest > 0 && $d < 50) {
                    $fresh = $r['upd'] !== null && (int) $r['upd'] >= $now - 1800;
                    $wpdb->insert($tt, ['ts' => $now, 'guid' => $g, 'name' => (string) $r['name'], 'klasse' => (int) $r['class'],
                        'rasse' => (int) $r['race'], 'stufe' => (int) $r['level'], 'zone' => $fresh ? (int) $r['zone'] : 0,
                        'art' => 'unbekannt', 'anzahl' => $rest]);
                    $sum['zaehler'] += $rest;
                }
                $start = (int) $o['monat'] === $month ? (int) $o['monat_start'] : min($c, (int) $o['zaehler']);
            } else {
                $start = $c;
            }
            $vals[] = $wpdb->prepare('(%d,%d,%d,%d)', $g, $c, $month, $start);
        }
        foreach (array_chunk($vals, 200) as $chunk) {
            $wpdb->query("INSERT INTO $tz (guid,zaehler,monat,monat_start) VALUES " . implode(',', $chunk)
                . ' ON DUPLICATE KEY UPDATE zaehler = VALUES(zaehler), monat = VALUES(monat), monat_start = VALUES(monat_start)');
        }
    }
    mysqli_close($db);
    $wpdb->query($wpdb->prepare("DELETE FROM $tt WHERE ts < %d", $now - 180 * DAY_IN_SECONDS));
    delete_transient('sw_gd_html');
    delete_transient('sw_gd_html_rh');
    return $sum;
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-gedenken', new class {
        /** Übernimmt neue Todesfälle jetzt. */
        public function takt() {
            WP_CLI::log(wp_json_encode(sw_gd_takt()));
        }
    });
}

add_action('wp_enqueue_scripts', function () {
    if (!(is_page('gedenkstaette') || (function_exists('sw_rh_im') && sw_rh_im('gedenkstaette'))) || !sw_sw_on('gedenkstaette')) return;
    wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
    wp_enqueue_script('sw-npc3d', sw_sw_asset('npc3d.js'), ['jquery'], null, true);
});

// ---------------------------------------------------------------- Seite /gedenkstaette/
function sw_gd_char(array $r): string {
    if (function_exists('sw_p_char_link') && isset($r['class'])) return sw_p_char_link($r, false);
    return esc_html((string) $r['name']);
}

add_shortcode('sw_gedenkstaette', function () {
    $k = isset($_GET['kreatur']) ? absint($_GET['kreatur']) : 0;
    if ($k) {
        $html = get_transient('sw_gd_k_' . $k . (sw_gd_rh() ? '_rh' : ''));
        if (is_string($html)) return $html;
        $html = sw_gd_akte($k);
        set_transient('sw_gd_k_' . $k . (sw_gd_rh() ? '_rh' : ''), $html, 300);
        return $html;
    }
    $html = get_transient('sw_gd_html' . (sw_gd_rh() ? '_rh' : ''));
    if (is_string($html)) return $html;
    $html = sw_gd_render();
    set_transient('sw_gd_html' . (sw_gd_rh() ? '_rh' : ''), $html, 300);
    return $html;
});

function sw_gd_render(): string {
    sw_gd_install();
    global $wpdb;
    $tt = sw_gd_t('tode');
    $tz = sw_gd_t('zaehler');
    $now = time();
    $area = fn($id) => function_exists('sw_p_area') ? (sw_p_area((int) $id) ?: 'unbekannte Gegend') : '';
    $today = (new DateTime('today', wp_timezone()))->getTimestamp();
    $week = $now - 7 * DAY_IN_SECONDS;
    $start = (int) get_option('sw_gd_start', $now);

    $h = '<div class="sw-ehre sw-gd">';
    $h .= '<p class="sw-lead">Hier gedenken wir jener, die tapfer in die Schlacht zogen – und dann doch umfielen. '
        . 'Keine Sorge: In Azeroth ist der Tod selten endgültig. Peinlich ist er trotzdem.</p>';

    $total = (int) $wpdb->get_var("SELECT SUM(zaehler) FROM $tz");
    $cnt = $wpdb->get_row($wpdb->prepare("SELECT SUM(anzahl) AS alle, SUM(IF(ts >= %d, anzahl, 0)) AS heute, SUM(IF(ts >= %d, anzahl, 0)) AS woche FROM $tt", $today, $week), ARRAY_A);
    // Der Zähler (Charakterwerte) kann nach einem Weltneustart hinter den Grabsteinen liegen – nie weniger als die Woche zeigen
    $total = max($total, (int) ($cnt['alle'] ?? 0));
    $few = (int) ($cnt['alle'] ?? 0) < 10;
    // Noch kein Grabstein (der Zähler aus den Charakterwerten kennt evtl. schon ein paar Tode): Bild statt Nullen und leerer Listen;
    // der Pechvogel (aus dem Zähler) bleibt, falls es ihn schon gibt
    $leer = (int) ($cnt['alle'] ?? 0) === 0 && function_exists('sw_leer');
    if ($leer) {
        $h .= sw_leer('gedenkstaette', $total > 0 ? ['text' => sprintf('Die Leichenhallen von Azeroth sind so gut wie leer – erst %s %s seit Anbeginn der Welt, und noch keiner hat einen Grabstein.',
            number_format_i18n($total), $total === 1 ? 'Tod' : 'Tode')] : []);
    } else {
        if ($few) {
            $h .= '<p class="sw-notice">Die Gedenkstätte füllt sich ab heute. Jeder Fall wird ab jetzt sorgsam vermerkt – '
                . 'schau morgen wieder vorbei, dann stehen hier die ersten Grabsteine.</p>';
        }
        $h .= '<div class="sw-gd-kpis">'
            . '<div><strong>' . number_format_i18n((int) ($cnt['heute'] ?? 0)) . '</strong><span>Gefallene heute</span></div>'
            . '<div><strong>' . number_format_i18n((int) ($cnt['woche'] ?? 0)) . '</strong><span>in den letzten 7 Tagen</span></div>'
            . '<div><strong>' . number_format_i18n($total) . '</strong><span>Tode seit Anbeginn der Welt</span></div></div>';
    }

    // Tode pro Zone
    if (!$leer) {
    $zones = $wpdb->get_results($wpdb->prepare("SELECT zone, SUM(anzahl) AS n FROM $tt WHERE zone > 0 AND ts >= %d GROUP BY zone ORDER BY n DESC LIMIT 10", $now - 30 * DAY_IN_SECONDS), ARRAY_A);
    $h .= '<div class="sw-gd-cols"><section><h2>Die gefährlichsten Gegenden</h2>';
    if ($zones) {
        $max = max(1, (int) $zones[0]['n']);
        $h .= '<ol class="sw-gd-bars">';
        foreach ($zones as $z) {
            $h .= '<li><span class="gd-label">' . esc_html($area($z['zone'])) . '</span><span class="gd-bar"><i style="width:'
                . round(100 * (int) $z['n'] / $max) . '%"></i></span><span class="gd-num">' . number_format_i18n((int) $z['n']) . '</span></li>';
        }
        $h .= '</ol><p class="sw-muted">Tode der letzten 30 Tage.</p>';
    } else {
        $h .= '<p class="sw-muted">Noch keine Gegend hat sich einen schlechten Ruf erarbeitet.</p>';
    }
    $h .= '</section>';

    // Tödlichste Kreatur der Woche
    $mobs = $wpdb->get_results($wpdb->prepare("SELECT kreatur, MAX(gegner) AS gegner, COUNT(*) AS n, MAX(zone) AS zone FROM $tt
        WHERE kreatur > 0 AND ts >= %d GROUP BY kreatur ORDER BY n DESC LIMIT 5", $week), ARRAY_A);
    $h .= '<section><h2>Tödlichste Kreatur der Woche</h2>';
    if ($mobs) {
        $disp = function_exists('sw_npc_displays') ? sw_npc_displays(array_column($mobs, 'kreatur')) : [];
        $m = $mobs[0];
        $name = $m['gegner'] ?: 'Unbekanntes Wesen';
        $d = $disp[(int) $m['kreatur']] ?? 0;
        $h .= '<div class="sw-gd-champ' . ($d ? ' has-model' : '') . '">';
        if ($d) $h .= sw_npc_box($d, $name, 'auto', 'gd-champ-model');
        $h .= '<div class="gd-champ-text"><p class="gd-kicker">Unangefochten auf Platz 1</p><h3><a href="' . esc_attr(sw_gd_akte_url((int) $m['kreatur'])) . '">' . esc_html($name) . '</a></h3>'
            . '<p><strong>' . (int) $m['n'] . '</strong> Opfer in sieben Tagen'
            . ((int) $m['zone'] ? ' · ' . esc_html($area($m['zone'])) : '') . '</p>'
            . '<a class="gd-akte-btn" href="' . esc_attr(sw_gd_akte_url((int) $m['kreatur'])) . '">Wo lauert sie? Akte öffnen →</a></div></div>';
        if (count($mobs) > 1) {
            $h .= '<ol class="sw-gd-mini" start="2">';
            foreach (array_slice($mobs, 1) as $m) {
                $d = $disp[(int) $m['kreatur']] ?? 0;
                $h .= '<li><a class="gd-mini-link" href="' . esc_attr(sw_gd_akte_url((int) $m['kreatur'])) . '">'
                    . ($d && (!function_exists('sw_npc_local') || sw_npc_local($d) & 1) ? '<span class="gd-mini-icon"><img src="' . esc_attr(sw_npc_thumb($d)) . '" alt="" width="44" height="44" loading="lazy"></span>' : '')
                    . '<span class="gd-mini-name">' . esc_html($m['gegner'] ?: 'Unbekanntes Wesen') . '</span> <span class="sw-muted">' . (int) $m['n'] . ' Opfer</span></a></li>';
            }
            $h .= '</ol>';
        }
        $h .= '<p class="sw-muted">Gezählt werden Siege seltener Gegner und Bosse.</p>';
    } else {
        $h .= '<p class="sw-muted">Diese Woche hat sich noch keine Kreatur hervorgetan.</p>';
    }
    $h .= '</section></div>';
    } // !$leer

    // Pechvogel des Monats
    $month = (int) wp_date('Ym');
    $pech = $wpdb->get_results($wpdb->prepare("SELECT guid, zaehler - monat_start AS n, zaehler FROM $tz WHERE monat = %d HAVING n > 0 ORDER BY n DESC LIMIT 5", $month), ARRAY_A);
    $allTime = false;
    if (!$pech) {
        $pech = $wpdb->get_results("SELECT guid, zaehler AS n, zaehler FROM $tz ORDER BY zaehler DESC LIMIT 5", ARRAY_A);
        $allTime = true;
    }
    $chars = [];
    if ($pech && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $ids = implode(',', array_map(fn($r) => (int) $r['guid'], $pech));
        foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.level, c.race FROM {$n['char']}.characters c
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid IN ($ids) AND UPPER(a.username) LIKE 'RNDBOT%'") as $c) $chars[(int) $c['guid']] = $c;
        mysqli_close($db);
    }
    $pech = array_values(array_filter($pech, fn($r) => isset($chars[(int) $r['guid']])));
    if ($pech) {
        $p = $pech[0];
        $c = $chars[(int) $p['guid']];
        $since = ($start > (new DateTime('first day of this month 00:00', wp_timezone()))->getTimestamp()) ? ' seit dem ' . wp_date('j. F', $start) : ' in diesem Monat';
        $h .= '<section class="sw-gd-pech"><h2>' . ($allTime ? 'Pechvogel aller Zeiten' : 'Pechvogel des Monats') . '</h2>'
            . '<div class="gd-pech-card"><div class="gd-pech-icon" aria-hidden="true">🐦</div><div><h3>' . sw_gd_char($c) . '</h3>'
            . '<p class="sw-muted">Stufe ' . (int) $c['level'] . ' ' . esc_html(SW_P_RACE[(int) $c['race']] ?? '') . ' ' . esc_html(SW_P_CLASS[(int) $c['class']][0] ?? '') . '</p>'
            . '<p><strong>' . (int) $p['n'] . ' Tode</strong>' . ($allTime ? ' insgesamt' : esc_html($since)) . '. Der Geistheiler hat schon einen Stammplatz reserviert.</p></div></div>';
        if (count($pech) > 1) {
            $h .= '<ol class="sw-gd-mini" start="2">';
            foreach (array_slice($pech, 1) as $p) $h .= '<li>' . sw_gd_char($chars[(int) $p['guid']]) . ' <span class="sw-muted">' . (int) $p['n'] . ' Tode</span></li>';
            $h .= '</ol>';
        }
        $h .= '</section>';
    }

    // Todesarten
    $arten = get_transient('sw_gd_arten');
    if (!is_array($arten) && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $arten = [];
        foreach (sw_lm_rows($db, "SELECT IF(p.criteria = 151, 150, p.criteria) AS k, SUM(p.counter) AS n FROM {$n['char']}.character_achievement_progress p
            JOIN {$n['char']}.characters c ON c.guid = p.guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE p.criteria IN (147,148,149,150,151,5594) AND UPPER(a.username) LIKE 'RNDBOT%' GROUP BY k") as $r) $arten[(int) $r['k']] = (int) $r['n'];
        mysqli_close($db);
        set_transient('sw_gd_arten', $arten, HOUR_IN_SECONDS);
    }
    if ($arten) {
        $h .= '<h2>Ungewöhnliche Todesarten</h2><div class="sw-gd-arten">';
        foreach (SW_GD_ARTEN as $k => [$label, $joke]) {
            $h .= '<div><strong>' . number_format_i18n((int) ($arten[$k] ?? 0)) . '</strong><span>' . esc_html($label) . '</span><em>' . esc_html($joke) . '</em></div>';
        }
        $h .= '</div>';
    }

    // Letzte Gefallene
    // je Bot nur der letzte Fall, sonst füllt ein einziger Pechvogel die ganze Reihe
    $last = $wpdb->get_results("SELECT t.* FROM $tt t JOIN (SELECT guid, MAX(id) AS id FROM $tt WHERE ts >= " . ($now - 3 * DAY_IN_SECONDS) . " GROUP BY guid
        ORDER BY MAX(ts) DESC, MAX(id) DESC LIMIT 12) m ON m.id = t.id ORDER BY t.ts DESC, t.id DESC", ARRAY_A);
    if (!$last && $leer) {
        // steht schon im Bild oben
    } elseif (!$last) {
        $h .= '<h2>Zuletzt gefallen</h2>';
        $h .= '<p class="sw-muted">Noch ruht hier niemand. Ein seltener, friedlicher Moment.</p>';
    } else {
        $h .= '<h2>Zuletzt gefallen</h2><div class="sw-gd-graves">';
        foreach ($last as $r) {
            $c = ['name' => $r['name'], 'class' => (int) $r['klasse'], 'level' => (int) $r['stufe'], 'race' => (int) $r['rasse']];
            $cause = $r['art'] === 'pvp' ? 'im Kampf gegen ' . esc_html($r['gegner'])
                : ($r['art'] === 'kreatur' ? 'bezwungen von ' . ((int) $r['kreatur']
                    ? '<a href="' . esc_attr(sw_gd_akte_url((int) $r['kreatur'])) . '">' . esc_html($r['gegner'] ?: 'einem unbekannten Wesen') . '</a>'
                    : esc_html($r['gegner'] ?: 'einem unbekannten Wesen')) : 'Ursache ungeklärt');
            $insch = SW_GD_INSCHRIFTEN[crc32((string) $r['id']) % count(SW_GD_INSCHRIFTEN)];
            $h .= '<article class="sw-gd-grave"><p class="gd-rip">R.I.P.</p><h3>' . sw_gd_char($c) . '</h3>'
                . '<p class="gd-meta">Stufe ' . (int) $r['stufe'] . ((int) $r['anzahl'] > 1 ? ' · ' . (int) $r['anzahl'] . '× gefallen' : '') . '</p>'
                . '<p class="gd-cause">' . $cause . ((int) $r['zone'] ? '<br>' . esc_html($area($r['zone'])) : '') . '</p>'
                . '<p class="gd-insch">„' . esc_html($insch) . '“</p>'
                . '<p class="gd-when">' . esc_html(wp_date('j. M, H:i', (int) $r['ts'])) . '</p></article>';
        }
        $h .= '</div>';
    }
    return $h . '<p class="sw-muted sw-gd-foot">Aufgezeichnet seit ' . esc_html(wp_date('j. F Y', $start)) . '. Hier stehen nur Bots – echte Abenteurer sterben diskret.</p></div>';
}

// ---------------------------------------------------------------- Akte einer Kreatur (/gedenkstaette/?kreatur=<entry>)
const SW_GD_RANG = [0 => 'Gewöhnlich', 1 => 'Elite', 2 => 'Rar-Elite', 3 => 'Boss', 4 => 'Rar'];
const SW_GD_TYP = [1 => 'Wildtier', 2 => 'Drachkin', 3 => 'Dämon', 4 => 'Elementar', 5 => 'Riese', 6 => 'Untoter', 7 => 'Humanoid',
    8 => 'Kleintier', 9 => 'Mechanisch', 10 => 'Unbekannt', 11 => 'Totem', 12 => 'Haustier', 13 => 'Gaswolke'];

/** Relativ, weil die Seite zwischengespeichert wird und über LAN-Adresse und die öffentliche Domain erreichbar ist. */
function sw_gd_akte_url(int $entry): string {
    if (sw_gd_rh()) return sw_rh_pfad('gedenkstaette', ['kreatur' => $entry]) . '#akte'; // Reiter der Ruhmeshalle (SW-661)
    return '/gedenkstaette/?kreatur=' . $entry . '#akte';
}

/** Links auf den Reiter der Ruhmeshalle statt auf /gedenkstaette/? (Zwischenspeicher getrennt je Fall) */
function sw_gd_rh(): bool {
    return function_exists('sw_rh_links') && sw_rh_links('gedenkstaette');
}

function sw_gd_url(): string {
    return sw_gd_rh() ? sw_rh_pfad('gedenkstaette') : '/gedenkstaette/';
}

function sw_gd_dauer(int $s): string {
    if ($s < 120) return $s . ' Sek.';
    if ($s < 7200) return round($s / 60) . ' Min.';
    if ($s < 172800) return round($s / 3600, $s % 3600 && $s < 36000 ? 1 : 0) . ' Std.';
    return round($s / 86400) . ' Tage';
}

/** Spawn-Zone: zoneId aus der Welt-DB, sonst aus den Kartenzonen (wie im Bestiarium). */
function sw_gd_spawn_zone(array $s): int {
    if ((int) $s['zoneId']) return (int) $s['zoneId'];
    static $zones = null;
    if ($zones === null) $zones = function_exists('sw_p_meta') ? (array) (sw_p_meta()['zones'] ?? []) : [];
    $map = (int) $s['map'];
    $x = (float) $s['position_x'];
    $y = (float) $s['position_y'];
    $best = 0;
    $bestArea = INF;
    foreach ($zones as $z) {
        if ((int) ($z['map'] ?? -1) !== $map || empty($z['bounds'])) continue;
        [$left, $right, $top, $bottom] = array_map('floatval', $z['bounds']);
        if ($y > $left || $y < $right || $x > $top || $x < $bottom) continue;
        $a = ($left - $right) * ($top - $bottom);
        if ($a < $bestArea) {
            $bestArea = $a;
            $best = (int) $z['area'];
        }
    }
    return $best;
}

function sw_gd_akte(int $entry): string {
    sw_gd_install();
    global $wpdb;
    $tt = sw_gd_t('tode');
    $now = time();
    $week = $now - 7 * DAY_IN_SECONDS;
    $area = fn($id) => function_exists('sw_p_area') ? (sw_p_area((int) $id) ?: 'unbekannte Gegend') : '';
    $back = '<p class="gd-akte-back"><a href="' . esc_attr(sw_gd_url()) . '">← Zurück zur Gedenkstätte</a></p>';
    $h = '<div class="sw-ehre sw-gd" id="akte">' . $back;

    $st = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS alle, SUM(ts >= %d) AS woche, SUM(ts >= %d) AS monat, MAX(gegner) AS gegner,
        AVG(stufe) AS stufe, MIN(ts) AS erst, MAX(ts) AS zuletzt FROM $tt WHERE kreatur = %d", $week, $now - 30 * DAY_IN_SECONDS, $entry), ARRAY_A);
    if (!$st || !(int) $st['alle']) {
        return $h . '<p class="sw-notice">Über diese Kreatur ist in der Gedenkstätte nichts verzeichnet – sie hat (noch) niemanden auf dem Gewissen.</p></div>';
    }

    // Stammdaten und Spawnpunkte aus der Welt-DB
    $t = null;
    $spawns = [];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $t = sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, COALESCE(NULLIF(l.Title, ''), t.subname) AS titel,
                t.minlevel, t.maxlevel, t.exp, t.`rank`, t.type, t.unit_class, t.HealthModifier, s.basehp0, s.basehp1, s.basehp2
            FROM {$n['world']}.creature_template t
            LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE'
            LEFT JOIN {$n['world']}.creature_classlevelstats s ON s.level = t.maxlevel AND s.class = t.unit_class
            WHERE t.entry = $entry")[0] ?? null;
        $spawns = sw_lm_rows($db, "SELECT map, zoneId, position_x, position_y, spawntimesecs FROM {$n['world']}.creature WHERE id = $entry ORDER BY guid LIMIT 40");
        mysqli_close($db);
    }
    $name = (string) ($t['name'] ?? '') ?: ((string) $st['gegner'] ?: 'Unbekanntes Wesen');
    $disp = function_exists('sw_npc_displays') ? sw_npc_displays([$entry]) : [];
    $d = $disp[$entry] ?? 0;

    // Rang dieser Woche
    $platz = 0;
    if ((int) $st['woche']) {
        $platz = 1 + (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM (SELECT kreatur FROM $tt WHERE kreatur > 0 AND kreatur <> %d AND ts >= %d
            GROUP BY kreatur HAVING COUNT(*) > %d) x", $entry, $week, (int) $st['woche']));
    }

    // Kopf: Modell + Steckbrief
    $tags = [];
    if ($t) {
        $tags[] = SW_GD_RANG[(int) $t['rank']] ?? '';
        $tags[] = SW_GD_TYP[(int) $t['type']] ?? '';
        $tags[] = (int) $t['minlevel'] === (int) $t['maxlevel'] ? 'Stufe ' . (int) $t['maxlevel'] : 'Stufe ' . (int) $t['minlevel'] . '–' . (int) $t['maxlevel'];
        $hp = (int) round((float) ($t['basehp' . min(2, max(0, (int) $t['exp']))] ?? 0) * (float) $t['HealthModifier']);
        if ($hp > 1) $tags[] = 'ca. ' . number_format_i18n($hp) . ' Lebenspunkte';
    }
    $respawn = $spawns ? min(array_map(fn($s) => (int) $s['spawntimesecs'], $spawns)) : 0;
    if ($respawn > 0) $tags[] = 'kehrt nach ' . sw_gd_dauer($respawn) . ' zurück';
    $h .= '<div class="sw-gd-champ gd-akte-head' . ($d ? ' has-model' : '') . '">';
    if ($d) $h .= sw_npc_box($d, $name, 'auto', 'gd-champ-model');
    $h .= '<div class="gd-champ-text"><p class="gd-kicker">Akte der Gedenkstätte' . ($platz ? ' · Platz ' . $platz . ' dieser Woche' : '') . '</p>'
        . '<h3>' . esc_html($name) . '</h3>' . (!empty($t['titel']) ? '<p class="gd-akte-titel">&lt;' . esc_html($t['titel']) . '&gt;</p>' : '')
        . '<ul class="gd-akte-tags">' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', array_filter($tags))) . '</ul></div></div>';

    $avg = (int) round((float) $st['stufe']);
    $h .= '<div class="sw-gd-kpis">'
        . '<div><strong>' . number_format_i18n((int) $st['woche']) . '</strong><span>Opfer in 7 Tagen</span></div>'
        . '<div><strong>' . number_format_i18n((int) $st['monat']) . '</strong><span>in 30 Tagen</span></div>'
        . '<div><strong>' . number_format_i18n((int) $st['alle']) . '</strong><span>seit ' . esc_html(wp_date('j. M', (int) $st['erst'])) . '</span></div>'
        . ($avg ? '<div><strong>' . $avg . '</strong><span>Ø Stufe der Opfer</span></div>' : '') . '</div>';

    // Wo sie lauert
    $h .= '<div class="sw-gd-cols"><section><h2>Wo sie lauert</h2>';
    if ($spawns) {
        $s0 = $spawns[0];
        $ort = (int) $s0['map'] . ',' . round((float) $s0['position_x'], 1) . ',' . round((float) $s0['position_y'], 1) . ',' . mb_substr($name, 0, 60);
        $src = '/karte-app/?' . http_build_query(['data' => '/wp-json/sw/v1/livemap', 'embed' => '1', 'ort' => $ort, 'open' => '/karte/?ort=' . rawurlencode($ort)]);
        $h .= '<iframe class="sw-karte-mini gd-akte-karte" src="' . esc_attr($src) . '" title="Fundort von ' . esc_attr($name) . ' auf der Live-Karte" loading="lazy"></iframe>';
        $byZone = [];
        foreach ($spawns as $s) $byZone[sw_gd_spawn_zone($s)][] = $s;
        $h .= '<ul class="gd-akte-orte">';
        foreach ($byZone as $z => $list) {
            $links = [];
            foreach (array_slice($list, 0, 6) as $i => $s) {
                $o = (int) $s['map'] . ',' . round((float) $s['position_x'], 1) . ',' . round((float) $s['position_y'], 1) . ',' . mb_substr($name, 0, 60);
                $links[] = '<a href="/karte/?ort=' . esc_attr(rawurlencode($o)) . '">' . (count($list) > 1 ? 'Ort ' . ($i + 1) : 'Auf der Karte zeigen') . '</a>';
            }
            $h .= '<li><strong>' . esc_html($z ? $area($z) : 'unbekannte Gegend') . '</strong>'
                . (count($list) > 1 ? ' <span class="sw-muted">' . count($list) . ' mögliche Orte</span>' : '') . '<br>' . implode(' · ', $links) . '</li>';
        }
        $h .= '</ul><p class="sw-muted">Seltene Gegner tauchen nur an einem ihrer Orte auf. Die Karte zeigt live, welche Bots gerade in der Nähe sind.</p>';
    } else {
        $h .= '<p class="sw-muted">Diese Kreatur hat keinen festen Platz in der Welt – sie wird von Ereignissen oder Zaubern gerufen.</p>';
    }
    $fall = $wpdb->get_results($wpdb->prepare("SELECT zone, COUNT(*) AS n FROM $tt WHERE kreatur = %d AND zone > 0 GROUP BY zone ORDER BY n DESC LIMIT 5", $entry), ARRAY_A);
    if (count($fall) > 1) {
        $h .= '<p>Opfer fielen in: ' . implode(', ', array_map(fn($z) => esc_html($area($z['zone'])) . ' (' . (int) $z['n'] . ')', $fall)) . '</p>';
    }
    $h .= '</section>';

    // Ihre Opfer
    $h .= '<section><h2>Ihre Opfer</h2>';
    $kl = $wpdb->get_results($wpdb->prepare("SELECT klasse, COUNT(*) AS n FROM $tt WHERE kreatur = %d AND klasse > 0 GROUP BY klasse ORDER BY n DESC", $entry), ARRAY_A);
    if ($kl) {
        $max = max(1, (int) $kl[0]['n']);
        $h .= '<ol class="sw-gd-bars gd-akte-klassen">';
        foreach ($kl as $k) {
            $cls = SW_P_CLASS[(int) $k['klasse']] ?? ['Unbekannt', '#ccc'];
            $h .= '<li><span class="gd-label" style="color:' . esc_attr($cls[1]) . '">' . esc_html($cls[0]) . '</span><span class="gd-bar"><i style="width:'
                . round(100 * (int) $k['n'] / $max) . '%"></i></span><span class="gd-num">' . number_format_i18n((int) $k['n']) . '</span></li>';
        }
        $h .= '</ol>';
    }
    $opfer = $wpdb->get_results($wpdb->prepare("SELECT t.* FROM $tt t JOIN (SELECT guid, MAX(id) AS id FROM $tt WHERE kreatur = %d GROUP BY guid
        ORDER BY MAX(id) DESC LIMIT 10) m ON m.id = t.id ORDER BY t.id DESC", $entry), ARRAY_A);
    $oft = $wpdb->get_row($wpdb->prepare("SELECT guid, MAX(name) AS name, MAX(klasse) AS klasse, MAX(stufe) AS stufe, MAX(rasse) AS rasse, COUNT(*) AS n
        FROM $tt WHERE kreatur = %d GROUP BY guid ORDER BY n DESC LIMIT 1", $entry), ARRAY_A);
    if ($oft && (int) $oft['n'] > 1) {
        $h .= '<p>Lieblingsopfer: ' . sw_gd_char(['name' => $oft['name'], 'class' => (int) $oft['klasse'], 'level' => (int) $oft['stufe'], 'race' => (int) $oft['rasse']])
            . ' – <strong>' . (int) $oft['n'] . '×</strong> erwischt.</p>';
    }
    if ($opfer) {
        $h .= '<h3 class="gd-akte-sub">Zuletzt erwischt</h3><ul class="gd-akte-opfer">';
        foreach ($opfer as $r) {
            $h .= '<li>' . sw_gd_char(['name' => $r['name'], 'class' => (int) $r['klasse'], 'level' => (int) $r['stufe'], 'race' => (int) $r['rasse']])
                . ' <span class="sw-muted">Stufe ' . (int) $r['stufe'] . ' · ' . esc_html(wp_date('j. M, H:i', (int) $r['ts'])) . '</span></li>';
        }
        $h .= '</ul>';
    }
    $h .= '</section></div>';
    return $h . '<p class="sw-muted sw-gd-foot">Gezählt werden Siege über Bots seit ' . esc_html(wp_date('j. F Y', (int) get_option('sw_gd_start', $now))) . '.</p>' . $back . '</div>';
}
