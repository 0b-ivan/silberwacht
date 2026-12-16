<?php
/*
 * Funktion „Bestiarium“ ([sw_bestiarium], Seite /bestiarium/).
 * Die seltenen zähmbaren Bestien der Welt (wie mod-beast-collection: zähmbar, gespawnt, Rang selten/seltene Elite),
 * mit deutschem Namen, Familie, Fundzone (aus den Spawnpunkten über die Zonengrenzen der Karte), Entdeckungen aus
 * mod_beast_seen (Feldführer der Jäger), gezähmten Exemplaren (character_pet + mod_beast_box) und erlegten Exemplaren
 * aus sw_livemap_feed („rare“) – Letztere sammelt sw_bs_takt() alle 5 Minuten in wp_sw_bs_kills (Feed hält nur 24 h).
 * Noch nie gesehene Bestien erscheinen als Silhouette „???“. Sammelbelohnungen aus mod_beast_collection_reward.
 * Öffentlich namentlich nur Bots.
 */
defined('ABSPATH') || exit;

const SW_BS_DB = 1;
const SW_BS_FAMILY = [
    1 => ['Wolf', '🐺'], 2 => ['Katze', '🐈'], 3 => ['Spinne', '🕷️'], 4 => ['Bär', '🐻'], 5 => ['Eber', '🐗'], 6 => ['Krokilisk', '🐊'],
    7 => ['Aasvogel', '🦅'], 8 => ['Krebs', '🦀'], 9 => ['Gorilla', '🦍'], 11 => ['Raptor', '🦖'], 12 => ['Weitschreiter', '🐦'],
    20 => ['Skorpid', '🦂'], 21 => ['Schildkröte', '🐢'], 24 => ['Fledermaus', '🦇'], 25 => ['Hyäne', '🐕'], 26 => ['Raubvogel', '🦉'],
    27 => ['Windnatter', '🐉'], 30 => ['Drachenfalke', '🐉'], 31 => ['Felshetzer', '🦗'], 32 => ['Sphärenjäger', '🦎'], 33 => ['Sporensegler', '🍄'],
    34 => ['Netherrochen', '🐟'], 35 => ['Schlange', '🐍'], 37 => ['Motte', '🦋'], 38 => ['Schimäre', '🐲'], 39 => ['Teufelssaurier', '🦖'],
    41 => ['Silithid', '🐜'], 42 => ['Wurm', '🪱'], 43 => ['Rhinozeros', '🦏'], 44 => ['Wespe', '🐝'], 45 => ['Kernhund', '🐕'], 46 => ['Geisterbestie', '👻'],
];

function sw_bs_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_bs_kills';
}

function sw_bs_install(): void {
    if ((int) get_option('sw_bs_db') >= SW_BS_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_bs_table() . " (
  feed_id bigint(20) unsigned NOT NULL,
  entry int(10) unsigned NOT NULL DEFAULT 0,
  ts int(10) unsigned NOT NULL DEFAULT 0,
  guid int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(24) NOT NULL DEFAULT '',
  bot tinyint(1) NOT NULL DEFAULT 1,
  klasse tinyint(3) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  zone int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (feed_id),
  KEY entry (entry,ts)
) " . $wpdb->get_charset_collate() . ';');
    if (!get_option('sw_bs_start')) update_option('sw_bs_start', time(), false);
    update_option('sw_bs_db', SW_BS_DB, false);
}

/** SQL-Bedingung „seltene zähmbare Bestie, irgendwo gespawnt“ für creature_template t. */
function sw_bs_where(array $n): string {
    return "(t.type_flags & 1) AND t.`rank` IN (2,4) AND t.family > 0 AND EXISTS (SELECT 1 FROM {$n['world']}.creature s WHERE s.id = t.entry)";
}

// ---------------------------------------------------------------- Takt: erlegte seltene Bestien aus dem Feed
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_bs_takt')) wp_schedule_event(time() + 200, 'sw_5min', 'sw_bs_takt');
});
add_action('sw_bs_takt', 'sw_bs_takt');

function sw_bs_takt(): int {
    if (!function_exists('sw_lm_connect')) return 0;
    sw_bs_install();
    $db = sw_lm_connect();
    if (!$db) return 0;
    $n = sw_lm_db_names();
    global $wpdb;
    $last = (int) get_option('sw_bs_feed_id', 0);
    $rows = sw_lm_rows($db, "SELECT f.id, f.target_entry, f.ts, f.guid, f.name, (UPPER(a.username) LIKE 'RNDBOT%') AS is_bot, f.class, f.level, f.zone
        FROM {$n['char']}.sw_livemap_feed f JOIN {$n['world']}.creature_template t ON t.entry = f.target_entry
        LEFT JOIN {$n['char']}.characters c ON c.guid = f.guid LEFT JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE f.id > $last AND f.type = 'rare' AND " . sw_bs_where($n) . ' ORDER BY f.id LIMIT 2000');
    mysqli_close($db);
    foreach ($rows as $r) {
        $bot = (int) $r['is_bot'];
        $wpdb->replace(sw_bs_table(), ['feed_id' => (int) $r['id'], 'entry' => (int) $r['target_entry'], 'ts' => (int) $r['ts'],
            'guid' => $bot ? (int) $r['guid'] : 0, 'name' => $bot ? (string) $r['name'] : '', 'bot' => $bot, 'klasse' => (int) $r['class'],
            'stufe' => (int) $r['level'], 'zone' => (int) $r['zone']]);
        $last = max($last, (int) $r['id']);
    }
    update_option('sw_bs_feed_id', $last, false);
    if ($rows) delete_transient('sw_bs_data');
    return count($rows);
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-bestiarium', new class {
        /** Übernimmt erlegte seltene Bestien jetzt und baut die Daten neu. */
        public function takt() {
            WP_CLI::log('neu erlegt: ' . sw_bs_takt());
            delete_transient('sw_bs_data');
            WP_CLI::log('Bestien: ' . count(sw_bs_data()['beasts'] ?? []));
        }
    });
}

add_action('wp_enqueue_scripts', function () {
    if (is_page('bestiarium') && sw_sw_on('bestiarium')) wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
});

// ---------------------------------------------------------------- Daten
/** Kleinste Kartenzone (meta.json) um einen Punkt, sonst 0. */
function sw_bs_zone_of(int $map, float $x, float $y): int {
    static $zones = null;
    if ($zones === null) $zones = function_exists('sw_p_meta') ? (array) (sw_p_meta()['zones'] ?? []) : [];
    $best = 0;
    $bestArea = INF;
    foreach ($zones as $z) {
        if ((int) ($z['map'] ?? -1) !== $map || empty($z['bounds']) || in_array((int) $z['area'], [1519, 1537, 1657, 3557, 1637, 1497, 1638, 3487], true)) continue;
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

function sw_bs_data(): array {
    $d = get_transient('sw_bs_data');
    if (is_array($d)) return $d;
    $d = ['beasts' => [], 'rewards' => []];
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $d;
    sw_bs_install();
    $n = sw_lm_db_names();
    $beasts = [];
    foreach (sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.family, t.minlevel, t.maxlevel, t.`rank`,
            (t.type_flags & 65536) > 0 AS exotic
        FROM {$n['world']}.creature_template t
        LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE'
        WHERE " . sw_bs_where($n)) as $r) {
        $beasts[(int) $r['entry']] = ['entry' => (int) $r['entry'], 'name' => (string) $r['name'], 'family' => (int) $r['family'],
            'min' => (int) $r['minlevel'], 'max' => (int) $r['maxlevel'], 'exotic' => (int) $r['exotic'], 'zones' => [],
            'displays' => [], 'seen' => 0, 'finder' => 0, 'tamed' => 0, 'kills' => 0, 'last_kill' => null];
    }
    if (!$beasts) {
        mysqli_close($db);
        return $d;
    }
    $in = implode(',', array_keys($beasts));
    // Fundzonen aus den Spawnpunkten
    foreach (sw_lm_rows($db, "SELECT id, map, zoneId, position_x, position_y FROM {$n['world']}.creature WHERE id IN ($in)") as $s) {
        $z = (int) $s['zoneId'] ?: sw_bs_zone_of((int) $s['map'], (float) $s['position_x'], (float) $s['position_y']);
        if ($z) $beasts[(int) $s['id']]['zones'][$z] = true;
    }
    // Aussehen → Entdeckungen im Feldführer
    $byDisplay = [];
    foreach (sw_lm_rows($db, "SELECT CreatureID, CreatureDisplayID FROM {$n['world']}.creature_template_model WHERE CreatureID IN ($in)") as $m) {
        $byDisplay[(int) $m['CreatureDisplayID']][] = (int) $m['CreatureID'];
    }
    if ($byDisplay) {
        foreach (sw_lm_rows($db, "SELECT display, MAX(first_time) AS t, COUNT(DISTINCT account) AS a FROM {$n['char']}.mod_beast_seen
            WHERE display IN (" . implode(',', array_keys($byDisplay)) . ') GROUP BY display') as $s) {
            foreach ($byDisplay[(int) $s['display']] as $e) {
                $beasts[$e]['seen'] = max($beasts[$e]['seen'], (int) $s['t']);
                $beasts[$e]['finder'] += (int) $s['a'];
            }
        }
    }
    // Gezähmt (Stall + Box)
    foreach (sw_lm_rows($db, "SELECT entry, COUNT(*) AS c FROM {$n['char']}.character_pet WHERE entry IN ($in) GROUP BY entry
        UNION ALL SELECT entry, COUNT(*) AS c FROM {$n['char']}.mod_beast_box WHERE entry IN ($in) GROUP BY entry") as $p) {
        $beasts[(int) $p['entry']]['tamed'] += (int) $p['c'];
    }
    // Belohnungen
    $claims = [];
    foreach (sw_lm_rows($db, "SELECT reward_id, COUNT(*) AS c FROM {$n['char']}.mod_beast_reward_claim GROUP BY reward_id") as $c) $claims[(int) $c['reward_id']] = (int) $c['c'];
    foreach (sw_lm_rows($db, "SELECT r.*, COALESCE(NULLIF(il.Name, ''), it.name) AS item_name, it.Quality AS quality
        FROM {$n['world']}.mod_beast_collection_reward r
        LEFT JOIN {$n['world']}.item_template it ON it.entry = r.item
        LEFT JOIN {$n['world']}.item_template_locale il ON il.ID = r.item AND il.locale = 'deDE' ORDER BY r.type, r.count, r.id") as $r) {
        $r['claims'] = $claims[(int) $r['id']] ?? 0;
        $d['rewards'][] = $r;
    }
    mysqli_close($db);
    // Erlegt (eigene Aufzeichnung)
    global $wpdb;
    $t = sw_bs_table();
    foreach ($wpdb->get_results("SELECT entry, COUNT(*) AS c FROM $t GROUP BY entry", ARRAY_A) as $k) {
        if (isset($beasts[(int) $k['entry']])) $beasts[(int) $k['entry']]['kills'] = (int) $k['c'];
    }
    foreach ($wpdb->get_results("SELECT k.* FROM $t k JOIN (SELECT entry, MAX(feed_id) AS f FROM $t GROUP BY entry) m ON m.f = k.feed_id", ARRAY_A) as $k) {
        if (!isset($beasts[(int) $k['entry']])) continue;
        $beasts[(int) $k['entry']]['last_kill'] = $k;
        if ((int) $k['zone']) $beasts[(int) $k['entry']]['zones'][(int) $k['zone']] = true;
    }
    foreach ($beasts as &$b) $b['zones'] = array_keys($b['zones']);
    unset($b);
    $d['beasts'] = array_values($beasts);
    set_transient('sw_bs_data', $d, HOUR_IN_SECONDS);
    return $d;
}

// ---------------------------------------------------------------- Seite /bestiarium/
function sw_bs_ago(int $ts): string {
    $s = time() - $ts;
    if ($s < 3600) return 'vor ' . max(1, intdiv($s, 60)) . ' Min.';
    if ($s < 86400) return 'vor ' . intdiv($s, 3600) . ' Std.';
    return 'am ' . wp_date('j. M', $ts);
}

add_shortcode('sw_bestiarium', function () {
    $d = sw_bs_data();
    $area = fn($id) => function_exists('sw_p_area') ? sw_p_area((int) $id) : '';
    $h = '<div class="sw-ehre sw-bs">';
    $h .= '<p class="sw-lead">Seltene Bestien streifen nur an wenigen Orten durch Azeroth – und oft vergehen Stunden, bis eine wieder auftaucht. '
        . 'Hier steht, was die Jäger der Welt über sie wissen. Was noch niemand gesehen hat, bleibt ein Schatten.</p>';
    if (!$d['beasts']) return $h . sw_p_notice('Das Bestiarium ist gerade nicht erreichbar. Versuch es gleich noch einmal.') . '</div>';

    // Zonen für den Filter
    $zoneNames = [];
    foreach ($d['beasts'] as $b) foreach ($b['zones'] as $z) if (($nm = $area($z)) !== '') $zoneNames[$z] = $nm;
    asort($zoneNames, SORT_LOCALE_STRING);
    $want = isset($_GET['zone']) ? absint($_GET['zone']) : 0;
    if ($want && !isset($zoneNames[$want])) $want = 0;
    $list = array_values(array_filter($d['beasts'], fn($b) => !$want || in_array($want, $b['zones'], true)));
    $known = fn($b) => $b['seen'] || $b['kills'] || $b['tamed'];
    usort($list, function ($a, $b) use ($known) {
        $ka = $known($a) ? 1 : 0;
        $kb = $known($b) ? 1 : 0;
        if ($ka !== $kb) return $kb <=> $ka;
        $la = max($a['seen'], (int) ($a['last_kill']['ts'] ?? 0));
        $lb = max($b['seen'], (int) ($b['last_kill']['ts'] ?? 0));
        return $lb <=> $la ?: strcmp($a['name'], $b['name']);
    });
    $all = count($d['beasts']);
    $found = count(array_filter($d['beasts'], $known));
    $vor = $h; // Stand vor Kopfzeile und Karten – für den Leer-Fall unten
    $h .= '<div class="sw-bs-head"><p class="sw-bs-count"><strong>' . $found . '</strong> von <strong>' . $all . '</strong> seltenen Bestien sind bekannt</p>'
        . '<form class="sw-bs-filter" method="get" action="' . esc_url(get_permalink() ?: home_url('/bestiarium/')) . '"><label for="sw-bs-zone">Gegend</label> '
        . '<select id="sw-bs-zone" name="zone" onchange="this.form.submit()"><option value="0">Alle Gegenden</option>';
    foreach ($zoneNames as $id => $nm) $h .= '<option value="' . (int) $id . '"' . selected($want, $id, false) . '>' . esc_html($nm) . '</option>';
    $h .= '</select> <noscript><button type="submit">Zeigen</button></noscript></form></div>';

    $h .= '<div class="sw-bs-grid">';
    foreach ($list as $b) {
        $fam = SW_BS_FAMILY[$b['family']] ?? ['Bestie', '🐾'];
        $lvl = $b['min'] === $b['max'] ? 'Stufe ' . $b['min'] : 'Stufe ' . $b['min'] . '–' . $b['max'];
        $zones = implode(', ', array_filter(array_map($area, $b['zones'])));
        if (!$known($b)) {
            $h .= '<article class="sw-bs-card is-unknown"><div class="bs-icon" aria-hidden="true">' . $fam[1] . '</div><h3>???</h3>'
                . '<p class="bs-fam">' . esc_html($fam[0]) . ' · ' . esc_html($lvl) . '</p>'
                . '<p class="bs-line">' . ($zones !== '' ? 'Gerüchte aus: ' . esc_html($zones) : 'Fundort unbekannt') . '</p>'
                . '<p class="bs-line sw-muted">Noch nie gesichtet</p></article>';
            continue;
        }
        $k = $b['last_kill'];
        $lines = '';
        $lines .= '<p class="bs-line"><span>Fundort</span> ' . esc_html($zones !== '' ? $zones : 'unbekannt') . '</p>';
        $sight = max($b['seen'], (int) ($k['ts'] ?? 0));
        if ($sight) $lines .= '<p class="bs-line"><span>Zuletzt gesichtet</span> ' . esc_html(sw_bs_ago($sight)) . '</p>';
        if ($k) {
            $who = (int) $k['bot'] && $k['name'] !== '' ? esc_html($k['name']) : 'ein Abenteurer';
            $lines .= '<p class="bs-line"><span>Zuletzt erlegt</span> ' . esc_html(sw_bs_ago((int) $k['ts'])) . ' von ' . $who . '</p>';
        }
        $lines .= '<p class="bs-stats"><span><strong>' . (int) $b['kills'] . '</strong>× erlegt</span><span><strong>' . (int) $b['tamed'] . '</strong>× gezähmt</span>'
            . ($b['finder'] ? '<span><strong>' . (int) $b['finder'] . '</strong>× im Feldführer</span>' : '') . '</p>';
        $h .= '<article class="sw-bs-card"><div class="bs-icon" aria-hidden="true">' . $fam[1] . '</div><h3>' . esc_html($b['name']) . '</h3>'
            . '<p class="bs-fam">' . esc_html($fam[0]) . ' · ' . esc_html($lvl) . ($b['exotic'] ? ' · <em>exotisch</em>' : '') . '</p>' . $lines . '</article>';
    }
    if (!$list) $h .= '<p class="sw-muted">In dieser Gegend ist keine seltene Bestie bekannt.</p>';
    $h .= '</div>';
    // Noch keine seltene Bestie gesichtet, erlegt oder gezähmt: Bild statt „0 von …“ und lauter ???-Karten
    if ($found === 0 && function_exists('sw_leer')) $h = $vor . sw_leer('bestiarium');

    // Sammelbelohnungen
    if ($d['rewards']) {
        $h .= '<h2>Sammelbelohnungen</h2><p class="sw-muted">Jäger, die mit dem Addon <em>BeastCollection</em> Bestien in ihren Feldführer eintragen und zähmen, '
            . 'bekommen von Hemet Nesingwary junior Post. Gezählt werden verschiedene Aussehen, nicht nur seltene Bestien.</p><ul class="sw-bs-rewards">';
        foreach ($d['rewards'] as $r) {
            $goal = match ((int) $r['type']) {
                0 => 'Zähme ' . (int) $r['count'] . ' verschiedene Bestien',
                1 => 'Zähme eine schillernde Bestie',
                2 => (int) $r['family'] && isset(SW_BS_FAMILY[(int) $r['family']]) ? 'Vervollständige die Familie ' . SW_BS_FAMILY[(int) $r['family']][0] : 'Vervollständige eine ganze Familie',
                default => (string) $r['text'],
            };
            $prize = [];
            if ((int) $r['item']) {
                $col = defined('SW_P_QUALITY') ? (SW_P_QUALITY[(int) $r['quality']] ?? '#fff') : '#fff';
                $prize[] = '<span style="color:' . esc_attr($col) . '">[' . esc_html($r['item_name'] ?: 'Gegenstand') . ']</span>'
                    . ((int) $r['item_count'] > 1 ? ' ×' . (int) $r['item_count'] : '');
            }
            if ((int) $r['money']) $prize[] = function_exists('sw_p_money') ? sw_p_money((int) $r['money']) : ((int) $r['money'] / 10000) . ' Gold';
            $h .= '<li><span class="bs-goal">' . esc_html($goal) . ((int) $r['per_character'] ? ' <span class="sw-muted">(je Charakter)</span>' : '') . '</span>'
                . '<span class="bs-prize">' . ($prize ? implode(' + ', $prize) : '–') . '</span>'
                . '<span class="sw-muted bs-claims">' . ((int) $r['claims'] ? (int) $r['claims'] . '× verliehen' : 'noch nie verliehen') . '</span></li>';
        }
        $h .= '</ul>';
    }
    $start = (int) get_option('sw_bs_start', time());
    return $h . '<p class="sw-muted sw-bs-foot">Erlegte Bestien werden seit ' . esc_html(wp_date('j. F Y', $start)) . ' gezählt (dazu die 24 Stunden davor). '
        . 'Entdeckungen stammen aus dem Feldführer der Jäger.</p></div>';
});
