<?php
/*
 * Funktion „Kopfgeldbrett“ ([sw_kopfgeld], Seite /kopfgeld/).
 * Aktive Erzfeinde aus mod-nemesis-system als Steckbriefe, darunter „Zur Strecke gebracht“.
 *
 * Woher kommt der Töter? Das Modul löscht einen erlegten Nemesis aus character_nemesis und zählt den Kill nur
 * pro Charakter und Monat in character_nemesis_monthly_kills (ohne Nemesis-ID). Alle 5 Minuten vergleicht
 * sw_kg_takt() deshalb beide Tabellen mit dem letzten Stand: verschwundene Nemesis (nicht abgelaufen) werden den
 * Charakteren zugeordnet, deren Kill-Zähler gestiegen ist – bei mehreren nach Entfernung (Position aus sw_livemap).
 * Echte Spieler mit Website-Konto bekommen das Kopfgeld als Ruhmespunkte (Referenz sw_kopfgeld, ref_id = Nemesis-ID),
 * aber nur, wenn der Schalter auf „an“ steht.
 * Von Hand: wp sw-kopfgeld takt [--trocken]
 */
defined('ABSPATH') || exit;

const SW_KG_DB = 1;
const SW_KG_BOUNTY = [1 => 25, 2 => 40, 3 => 55, 4 => 75, 5 => 100]; // nach Rang, +5 je Eigenschaft, höchstens 100
const SW_KG_DECAY = 48 * 3600; // NemesisSystem.DecayHours

function sw_kg_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_kg_nemesis';
}

function sw_kg_install(): void {
    if ((int) get_option('sw_kg_db') >= SW_KG_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_kg_table() . " (
  guid bigint(20) unsigned NOT NULL,
  entry int(10) unsigned NOT NULL DEFAULT 0,
  name varchar(100) NOT NULL DEFAULT '',
  rang tinyint(3) unsigned NOT NULL DEFAULT 1,
  affixe int(10) unsigned NOT NULL DEFAULT 0,
  stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  map int(10) unsigned NOT NULL DEFAULT 0,
  zone int(10) unsigned NOT NULL DEFAULT 0,
  x float NOT NULL DEFAULT 0,
  y float NOT NULL DEFAULT 0,
  opfer_bot tinyint(1) NOT NULL DEFAULT 1,
  opfer_name varchar(24) NOT NULL DEFAULT '',
  erstellt int(10) unsigned NOT NULL DEFAULT 0,
  zuletzt int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(12) NOT NULL DEFAULT 'aktiv',
  weg_seit int(10) unsigned NOT NULL DEFAULT 0,
  toeter_guid int(10) unsigned NOT NULL DEFAULT 0,
  toeter_name varchar(24) NOT NULL DEFAULT '',
  toeter_bot tinyint(1) NOT NULL DEFAULT 1,
  toeter_stufe tinyint(3) unsigned NOT NULL DEFAULT 0,
  belohnt int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (guid),
  KEY status (status,weg_seit)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_kg_db', SW_KG_DB, false);
}

function sw_kg_bounty(int $rang, int $affixe): int {
    $n = function_exists('sw_lm_affixes') ? count(sw_lm_affixes($affixe)) : 0;
    return min(100, (SW_KG_BOUNTY[max(1, min(5, $rang))] ?? 25) + 5 * $n);
}

// ---------------------------------------------------------------- myCred-Referenz, Takt
add_filter('mycred_all_references', fn($r) => $r + ['sw_kopfgeld' => 'Kopfgeld (Nemesis)']);
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_kg_takt')) wp_schedule_event(time() + 120, 'sw_5min', 'sw_kg_takt');
});
add_action('sw_kg_takt', fn() => sw_kg_takt(false));

/** Abgleich mit dem Spiel. $trocken: nichts gutschreiben, nur melden, was vergeben würde. */
function sw_kg_takt(bool $trocken = false): array {
    $sum = ['aktiv' => 0, 'neu' => 0, 'erledigt' => 0, 'entkommen' => 0, 'zugeordnet' => 0, 'belohnung' => []];
    if (!function_exists('sw_lm_connect')) return $sum;
    sw_kg_install();
    $db = sw_lm_connect();
    if (!$db) return $sum;
    $n = sw_lm_db_names();
    $res = @mysqli_query($db, "SELECT n.guid, n.creature_entry, n.map_id, n.zone_id, n.pos_x, n.pos_y, n.`rank`, n.affix_mask,
            n.last_seen_at, UNIX_TIMESTAMP(n.creation_date) AS created, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.maxlevel,
            c.name AS opfer, (UPPER(a.username) LIKE 'RNDBOT%') AS obot
        FROM {$n['char']}.character_nemesis n
        LEFT JOIN {$n['world']}.creature_template t ON t.entry = n.creature_entry
        LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = n.creature_entry AND l.locale = 'deDE'
        LEFT JOIN {$n['char']}.characters c ON c.guid = n.nemesis_target_guid
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account");
    $mkRes = @mysqli_query($db, "SELECT m.character_guid, m.kill_count, m.character_name, m.account_id,
            (UPPER(a.username) LIKE 'RNDBOT%') AS bot, l.map, l.x, l.y, l.upd, ch.level
        FROM {$n['char']}.character_nemesis_monthly_kills m
        LEFT JOIN {$n['auth']}.account a ON a.id = m.account_id
        LEFT JOIN {$n['char']}.sw_livemap l ON l.guid = m.character_guid
        LEFT JOIN {$n['char']}.characters ch ON ch.guid = m.character_guid
        WHERE m.month_key = " . (int) gmdate('Ym'));
    if (!$res || !$mkRes) { // Abfrage fehlgeschlagen: lieber nichts tun als alle als „verschwunden“ werten
        mysqli_close($db);
        return $sum;
    }
    $cur = [];
    while ($r = mysqli_fetch_assoc($res)) $cur[(string) $r['guid']] = $r;
    $mk = [];
    while ($r = mysqli_fetch_assoc($mkRes)) $mk[(int) $r['character_guid']] = $r;

    global $wpdb;
    $t = sw_kg_table();
    $now = time();
    $known = $wpdb->get_col("SELECT guid FROM $t WHERE status = 'aktiv'");
    $knownSet = array_flip($known);

    // Aktive Nemesis eintragen/auffrischen
    $vals = [];
    foreach ($cur as $g => $r) {
        if (!isset($knownSet[$g])) $sum['neu']++;
        $vals[] = $wpdb->prepare('(%s,%d,%s,%d,%d,%d,%d,%d,%f,%f,%d,%s,%d,%d,%s)', $g, (int) $r['creature_entry'], (string) $r['name'],
            (int) $r['rank'], (int) $r['affix_mask'], (int) $r['maxlevel'], (int) $r['map_id'], (int) $r['zone_id'], (float) $r['pos_x'],
            (float) $r['pos_y'], (int) $r['obot'], (string) $r['opfer'], (int) $r['created'], (int) ($r['last_seen_at'] ?: $r['created']), 'aktiv');
    }
    foreach (array_chunk($vals, 100) as $chunk) {
        $wpdb->query("INSERT INTO $t (guid,entry,name,rang,affixe,stufe,map,zone,x,y,opfer_bot,opfer_name,erstellt,zuletzt,status) VALUES "
            . implode(',', $chunk) . ' ON DUPLICATE KEY UPDATE rang = VALUES(rang), affixe = VALUES(affixe), map = VALUES(map), zone = VALUES(zone),
            x = VALUES(x), y = VALUES(y), zuletzt = VALUES(zuletzt), status = \'aktiv\', weg_seit = 0');
    }
    $sum['aktiv'] = count($cur);

    // Kill-Zähler seit dem letzten Lauf
    $snap = get_option('sw_kg_mk');
    $first = !is_array($snap);
    $month = (int) gmdate('Ym');
    $prev = (!$first && (int) ($snap['m'] ?? 0) === $month) ? (array) $snap['k'] : [];
    $slots = [];
    if (!$first) {
        foreach ($mk as $g => $r) {
            $d = (int) $r['kill_count'] - (int) ($prev[$g] ?? 0);
            for ($i = 0; $i < min($d, 10); $i++) $slots[] = $r;
        }
    }
    update_option('sw_kg_mk', ['m' => $month, 'k' => array_map(fn($r) => (int) $r['kill_count'], $mk)], false);

    // Verschwundene: abgelaufen oder erlegt
    $gone = [];
    foreach ($known as $g) {
        if (isset($cur[$g])) continue;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE guid = %s", $g), ARRAY_A);
        if (!$row) continue;
        if ((int) $row['erstellt'] + SW_KG_DECAY <= $now + 300) {
            $wpdb->update($t, ['status' => 'entkommen', 'weg_seit' => $now], ['guid' => $g]);
            $sum['entkommen']++;
        } else {
            $gone[$g] = $row;
        }
    }

    // Zuordnung Nemesis ↔ Töter: nächstgelegene Paare zuerst
    $pairs = [];
    foreach ($gone as $g => $row) {
        foreach ($slots as $i => $k) {
            $fresh = $k['upd'] !== null && (int) $k['upd'] >= $now - 900;
            $dist = ($fresh && (int) $k['map'] === (int) $row['map'])
                ? hypot((float) $k['x'] - (float) $row['x'], (float) $k['y'] - (float) $row['y']) : 1e7 + $i;
            $pairs[] = [$dist, $g, $i];
        }
    }
    usort($pairs, fn($a, $b) => $a[0] <=> $b[0]);
    $match = [];
    $used = [];
    foreach ($pairs as [$dist, $g, $i]) {
        if (isset($match[$g]) || isset($used[$i])) continue;
        $match[$g] = $slots[$i];
        $used[$i] = true;
    }

    $acc = null;
    foreach ($gone as $g => $row) {
        $k = $match[$g] ?? null;
        $upd = ['status' => 'erledigt', 'weg_seit' => $now];
        if ($k) {
            $upd += ['toeter_guid' => (int) $k['character_guid'], 'toeter_name' => (string) $k['character_name'],
                'toeter_bot' => (int) $k['bot'], 'toeter_stufe' => (int) $k['level']];
            $sum['zugeordnet']++;
            if (!(int) $k['bot']) {
                if ($acc === null) $acc = function_exists('sw_ruhm_accounts') ? sw_ruhm_accounts($db) : [];
                $uid = (int) ($acc[(int) $k['account_id']]['user'] ?? 0);
                $amount = sw_kg_bounty((int) $row['rang'], (int) $row['affixe']);
                if ($uid) {
                    $text = sprintf('Kopfgeld: %s hat den Erzfeind %s zur Strecke gebracht', $k['character_name'], $row['name']);
                    if ($trocken || sw_sw_state('kopfgeld') !== 'an') {
                        $sum['belohnung'][] = ['user' => $uid, 'menge' => $amount, 'nemesis' => (int) $g, 'nur_probe' => true];
                    } elseif (function_exists('sw_ruhm_give') && sw_ruhm_give('sw_kopfgeld', $uid, $amount, $text, (int) $g)) {
                        $upd['belohnt'] = $amount;
                        $sum['belohnung'][] = ['user' => $uid, 'menge' => $amount, 'nemesis' => (int) $g];
                    }
                }
            }
        }
        $wpdb->update($t, $upd, ['guid' => $g]);
        $sum['erledigt']++;
    }
    mysqli_close($db);
    $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE status <> 'aktiv' AND weg_seit < %d", $now - 60 * DAY_IN_SECONDS));
    delete_transient('sw_kg_html');
    return $sum;
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-kopfgeld', new class {
        /**
         * Gleicht Nemesis und Kills jetzt ab.
         * [--trocken]  keine Ruhmespunkte gutschreiben, nur anzeigen
         */
        public function takt($args, $assoc) {
            WP_CLI::log(wp_json_encode(sw_kg_takt(!empty($assoc['trocken']))));
        }
    });
}

// ---------------------------------------------------------------- Stil
add_action('wp_enqueue_scripts', function () {
    if (is_page('kopfgeld') && sw_sw_on('kopfgeld')) wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
});

// ---------------------------------------------------------------- Seite /kopfgeld/
function sw_kg_when(int $ts): string {
    if (!$ts) return '';
    $ago = time() - $ts;
    if ($ago < 3600) return 'vor ' . max(1, intdiv($ago, 60)) . ' Min.';
    if ($ago < 86400) return 'vor ' . intdiv($ago, 3600) . ' Std.';
    return wp_date('j. M, H:i', $ts);
}

// ---------------------------------------------------------------- SW-415 Lebensglut 7: Gesucht von der Stadtwache
// Bots mit offenen Taten aus Playerbots 0107 (sw_lg_kopfgeld = Akte, sw_lg_tat = einzelne Taten, zurueck = 0 offen).
// Echte Spieler als Opfer bleiben namenlos; wer einen Dieb stellt, darf genannt werden (wie Spender auf /lebensglut/).
const SW_KG_TATART = [0 => 'Taschendieb', 1 => 'Wegelagerer'];

// SW-424: Steckbrief ohne Namen – Volk und Klasse nach Geschlecht
function sw_kg_beschreibung(array $r): string
{
    $w = (int) ($r['gender'] ?? 0) === 1;
    $volk = $w ? [1 => 'Menschenfrau', 'Orcin', 'Zwergin', 'Nachtelfe', 'Untote', 'Taurin', 'Gnomin', 'Trollin', 10 => 'Blutelfe', 'Draenei']
        : [1 => 'Mensch', 'Orc', 'Zwerg', 'Nachtelf', 'Untoter', 'Tauren', 'Gnom', 'Troll', 10 => 'Blutelf', 'Draenei'];
    $klasse = $w ? [1 => 'Kriegerin', 'Paladin', 'Jägerin', 'Schurkin', 'Priesterin', 'Todesritterin', 'Schamanin', 'Magierin', 'Hexenmeisterin', 11 => 'Druidin']
        : [1 => 'Krieger', 'Paladin', 'Jäger', 'Schurke', 'Priester', 'Todesritter', 'Schamane', 'Magier', 'Hexenmeister', 11 => 'Druide'];
    $s = ($w ? 'Eine ' : 'Ein ') . ($volk[(int) $r['race']] ?? ($w ? 'Fremde' : 'Fremder'));
    return isset($klasse[(int) $r['class']]) ? $s . ', ' . $klasse[(int) $r['class']] : $s;
}

function sw_kg_geld(int $k): string {
    $g = intdiv($k, 10000);
    $s = intdiv($k % 10000, 100);
    $c = $k % 100;
    $t = [];
    if ($g) $t[] = number_format_i18n($g) . ' g';
    if ($s) $t[] = $s . ' s';
    if ($c || !$t) $t[] = $c . ' k';
    return implode(' ', $t);
}

/** Abschnitt „Gesucht von der Stadtwache“; leer, wenn Lebensglut aus ist oder die Tabellen fehlen (Live ohne 0107). */
function sw_kg_diebe(): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('lebensglut') || !function_exists('sw_lm_connect')) return '';
    $d = get_transient('sw_kg_diebe2');
    if (!is_array($d)) {
        $db = sw_lm_connect();
        if (!$db) return '';
        $n = sw_lm_db_names();
        $ch = $n['char'];
        $jetzt = time();
        if (!sw_lm_rows($db, "SHOW TABLES FROM $ch LIKE 'sw_lg_kopfgeld'")) {
            mysqli_close($db);
            return '';
        }
        $d = ['zeit' => $jetzt];
        $d['gesucht'] = sw_lm_rows($db, "SELECT k.guid, k.name, k.beute, k.kopfgeld, k.taten, k.letzte_tat, k.gesindel_bis, k.arrest_bis, k.gefasst,
                c.class, c.race, c.gender, c.level, c.online, z.zone, z.map, z.x, z.y,
                (SELECT GROUP_CONCAT(DISTINCT t.art) FROM $ch.sw_lg_tat t WHERE t.dieb = k.guid AND t.zurueck = 0) AS arten,
                (SELECT COUNT(DISTINCT t.opfer) FROM $ch.sw_lg_tat t WHERE t.dieb = k.guid AND t.zurueck = 0) AS opfer
            FROM $ch.sw_lg_kopfgeld k JOIN $ch.characters c ON c.guid = k.guid LEFT JOIN $ch.sw_lg_zustand z ON z.guid = k.guid
            WHERE k.taten > 0 AND k.arrest_bis <= $jetzt ORDER BY k.kopfgeld DESC, k.beute DESC, k.letzte_tat DESC LIMIT 36");
        $d['zelle'] = sw_lm_rows($db, "SELECT k.guid, k.name, k.arrest_bis, c.class, c.race, c.level FROM $ch.sw_lg_kopfgeld k
            JOIN $ch.characters c ON c.guid = k.guid WHERE k.arrest_bis > $jetzt ORDER BY k.arrest_bis LIMIT 12");
        $d['gefasst'] = sw_lm_rows($db, "SELECT e.zeit, e.art, e.kupfer, e.partner_name, e.partner_echt, e.zone, c.name, c.class, c.race, c.level
            FROM $ch.sw_lg_ereignis e JOIN $ch.characters c ON c.guid = e.guid
            WHERE e.art IN ('gefasst', 'verhaftet') ORDER BY e.id DESC LIMIT 8");
        $d['woche'] = sw_lm_rows($db, "SELECT SUM(art = 0) AS dieb, SUM(art = 1) AS zoll, COALESCE(SUM(betrag), 0) AS beute
            FROM $ch.sw_lg_tat WHERE ts >= $jetzt - 7 * 86400")[0] ?? [];
        $d['woche']['gefasst'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM $ch.sw_lg_ereignis
            WHERE art IN ('gefasst', 'verhaftet') AND zeit >= $jetzt - 7 * 86400")[0]['n'] ?? 0);
        mysqli_close($db);
        set_transient('sw_kg_diebe2', $d, 120);
    }
    $jetzt = time();
    $w = $d['woche'];
    $area = fn($id) => function_exists('sw_p_area') ? sw_p_area((int) $id) : '';
    $link = fn($r) => function_exists('sw_p_char_link') && $r['class'] !== null ? sw_p_char_link($r, false) : '<strong>' . esc_html($r['name']) . '</strong>';

    $h = '<section class="sw-kg-diebe" id="diebe"><h2>Gesucht von der Stadtwache</h2>'
        . '<p>Wem Gold und Glut ausgehen, der greift manchmal in fremde Taschen oder fordert auf einsamen Wegen Wegezoll. '
        . 'Wer bestohlen wurde und es bemerkt, setzt aus eigener Tasche ein Kopfgeld aus. Wer immer wieder zugreift, gilt bald als Gesindel '
        . 'und zahlt beim Händler mehr.</p>'
        . '<p class="sw-notice"><strong>So stellst du einen Dieb:</strong> Nimm ihn im Spiel ins Ziel, geh auf fünf Schritte heran und tippe '
        . '<code>.stellen</code>. Die Beute geht an die Bestohlenen zurück, das Kopfgeld in Gold an dich, und zwei Wachen führen den Dieb in Ketten '
        . 'in den Kerker der nächsten Hauptstadt. Namen nennt die Wache nicht – nur, wie die Täter aussehen und wo sie zuletzt gesehen wurden. '
        . 'Wer einen Unschuldigen beschuldigt, zahlt ihm Entschädigung, und eine Weile hört ihm niemand zu.</p>';
    $h .= '<div class="sw-kg-stats"><span><strong>' . count($d['gesucht']) . '</strong> gesucht</span>'
        . '<span><strong>' . (int) ($w['dieb'] ?? 0) . '</strong> Taschendiebstähle in 7 Tagen</span>'
        . '<span><strong>' . (int) ($w['zoll'] ?? 0) . '</strong> Mal Wegezoll</span>'
        . '<span><strong>' . (int) $w['gefasst'] . '</strong> gefasst</span>'
        . ((int) ($w['beute'] ?? 0) ? '<span><strong>' . esc_html(sw_kg_geld((int) $w['beute'])) . '</strong> erbeutet</span>' : '') . '</div>';

    if (!$d['gesucht']) {
        $h .= '<p class="sw-muted">Gerade sucht die Stadtwache niemanden. Die Gassen sind ruhig – oder die Diebe geschickt.</p>';
    } else {
        $h .= '<div class="sw-kg-board">';
        foreach ($d['gesucht'] as $i => $r) {
            $arten = array_filter(array_map('intval', explode(',', (string) $r['arten'])), fn($a) => isset(SW_KG_TATART[$a]));
            $als = $arten ? implode(' und ', array_map(fn($a) => SW_KG_TATART[$a], array_unique($arten))) : 'Dieb';
            $gesindel = (int) $r['gesindel_bis'] > $jetzt;
            $ort = $area($r['zone']);
            $kopf = (int) $r['kopfgeld'];
            if ($i === 12) $h .= '</div><details class="sw-kg-more"><summary>Alle ' . count($d['gesucht']) . ' Steckbriefe zeigen</summary><div class="sw-kg-board">';
            $h .= '<article class="sw-kg-poster kg-dieb' . ($gesindel ? ' kg-gesindel' : '') . '"><p class="kg-head">Gesucht</p>'
                . '<p class="kg-sub">wegen ' . ((int) $r['taten'] === 1 ? 'einer Tat' : (int) $r['taten'] . ' Taten') . '</p>'
                . '<h3>' . esc_html(sw_kg_beschreibung($r)) . '</h3>'
                . '<p class="kg-meta">etwa Stufe ' . max(5, intdiv((int) $r['level'] + 2, 5) * 5) . '</p>'
                . '<p class="kg-aff">' . esc_html($als) . ($gesindel ? ' · Gesindel' : '') . '</p>'
                . '<dl class="kg-facts"><div><dt>Beute</dt><dd>' . esc_html(sw_kg_geld((int) $r['beute'])) . '</dd></div>'
                . '<div><dt>Opfer</dt><dd>' . (int) $r['opfer'] . '</dd></div>'
                . '<div><dt>Letzte Tat</dt><dd>' . esc_html(sw_kg_when((int) $r['letzte_tat'])) . '</dd></div>'
                . ($ort !== '' ? '<div><dt>' . ((int) $r['online'] ? 'Gesehen' : 'Zuletzt') . '</dt><dd>' . esc_html($ort) . '</dd></div>' : '')
                . ((int) $r['gefasst'] ? '<div><dt>Schon gefasst</dt><dd>' . (int) $r['gefasst'] . '×</dd></div>' : '') . '</dl>'
                . '<p class="kg-bounty">' . ($kopf ? 'Kopfgeld <strong>' . esc_html(sw_kg_geld($kopf)) . '</strong>' : 'Noch kein Kopfgeld') . '</p>'
                . '</article>';
        }
        $h .= count($d['gesucht']) > 12 ? '</div></details>' : '</div>';
    }

    if ($d['zelle']) {
        $h .= '<h3>Hinter Gittern</h3><ul class="sw-kg-done">';
        foreach ($d['zelle'] as $r) {
            $h .= '<li><span class="kg-stamp">Zelle</span> ' . $link($r) . ' <span class="sw-muted">kommt in etwa '
                . esc_html(sw_p_duration(max(60, (int) $r['arrest_bis'] - $jetzt))) . ' frei</span></li>';
        }
        $h .= '</ul>';
    }
    if ($d['gefasst']) {
        $h .= '<h3>Zuletzt gefasst</h3><ul class="sw-kg-done">';
        foreach ($d['gefasst'] as $r) {
            $wer = (string) $r['partner_name'] !== '' ? ((int) $r['partner_echt'] ? '<strong>' . esc_html($r['partner_name']) . '</strong> <small class="sw-muted">Abenteurer</small>'
                : '<strong>' . esc_html($r['partner_name']) . '</strong>') : 'der Stadtwache';
            $h .= '<li><span class="kg-stamp">Gefasst</span> ' . $link($r) . ' – ' . ($r['art'] === 'gefasst' ? 'gestellt von ' . $wer : 'von der Stadtwache verhaftet')
                . ((int) $r['kupfer'] ? ', ' . esc_html(sw_kg_geld((int) $r['kupfer'])) . ' zurück an die Bestohlenen' : '')
                . ($area($r['zone']) ? ' <span class="sw-muted">· ' . esc_html($area($r['zone'])) . '</span>' : '')
                . ' <span class="sw-muted">' . esc_html(sw_kg_when((int) $r['zeit'])) . '</span></li>';
        }
        $h .= '</ul>';
    }
    return $h . '</section>';
}

add_shortcode('sw_kopfgeld', function () {
    sw_kg_install();
    global $wpdb;
    $t = sw_kg_table();
    $aktiv = $wpdb->get_results("SELECT * FROM $t WHERE status = 'aktiv' ORDER BY rang DESC, affixe DESC, zuletzt DESC LIMIT 60", ARRAY_A);
    $erledigt = $wpdb->get_results("SELECT * FROM $t WHERE status = 'erledigt' ORDER BY weg_seit DESC LIMIT 15", ARRAY_A);
    $stats = $wpdb->get_row("SELECT SUM(status = 'aktiv') AS a, SUM(status = 'erledigt') AS e, SUM(status = 'entkommen') AS f, MIN(weg_seit > 0) AS x FROM $t", ARRAY_A);
    $area = fn($id) => function_exists('sw_p_area') ? sw_p_area((int) $id) : '';
    $an = sw_sw_state('kopfgeld') === 'an';
    $diebe = sw_kg_diebe();   // SW-415

    $h = '<div class="sw-ehre sw-kg">';
    $h .= '<p class="sw-lead">Diese Kreaturen haben Abenteurer getötet und sind dabei stärker geworden. Jeder weitere Sieg macht sie gefährlicher – '
        . 'bis sie nach zwei Tagen von selbst in der Wildnis verschwinden. Wer einen Erzfeind erlegt, verdient sich das Kopfgeld.</p>';
    $h .= '<p class="sw-notice">Das Kopfgeld wird in <strong>Ruhmespunkten</strong> ausgezahlt, sobald einer deiner Charaktere einen Erzfeind erlegt '
        . '(dein Spielkonto muss mit der Website verbunden sein). Gefährlichere Erzfeinde bringen mehr: 25 bis 100 Ruhm.'
        . ($an ? '' : ' <em>Die Auszahlung beginnt, sobald das Kopfgeldbrett offiziell eröffnet ist.</em>') . '</p>';
    if ($diebe !== '') $h .= '<p class="sw-kg-sprung"><a href="#diebe">Gesuchte Diebe der Stadtwache ↓</a></p>';

    if (!$aktiv && !$erledigt && !(int) ($stats['f'] ?? 0) && function_exists('sw_leer')) {
        // Noch nie ein Erzfeind (weder gesucht noch erlegt noch entkommen): Bild statt Hinweiszeile
        return $h . sw_leer('kopfgeld') . $diebe . '</div>';
    }
    if (!$aktiv && !$erledigt) {
        return $h . '<p class="sw-muted">Der Ausrufer hängt gerade die ersten Steckbriefe auf. Schau in ein paar Minuten wieder vorbei.</p>' . $diebe . '</div>';
    }

    $h .= '<div class="sw-kg-stats"><span><strong>' . (int) $stats['a'] . '</strong> gesucht</span><span><strong>' . (int) $stats['e']
        . '</strong> zur Strecke gebracht</span><span><strong>' . (int) $stats['f'] . '</strong> entkommen</span></div>';

    $h .= '<h2>Gesucht – tot oder lebendig</h2>';
    if (!$aktiv) $h .= '<p class="sw-muted">Gerade ist kein Erzfeind unterwegs. Die Wildnis ist erstaunlich friedlich.</p>';
    $disp = function_exists('sw_npc_displays') ? sw_npc_displays(array_column($aktiv, 'entry')) : [];
    $h .= '<div class="sw-kg-board">';
    foreach ($aktiv as $i => $r) {
        $rang = (int) $r['rang'];
        $aff = function_exists('sw_lm_affixes') ? sw_lm_affixes((int) $r['affixe']) : [];
        $ort = $area($r['zone']) ?: 'unbekannte Gegend';
        $opfer = (int) $r['opfer_bot'] && $r['opfer_name'] !== '' ? $r['opfer_name'] : 'ein Abenteurer';
        $rest = max(0, (int) $r['erstellt'] + SW_KG_DECAY - time());
        if ($i === 12) $h .= '</div><details class="sw-kg-more"><summary>Alle ' . count($aktiv) . ' Steckbriefe zeigen</summary><div class="sw-kg-board">';
        $h .= '<article class="sw-kg-poster kg-r' . $rang . '"><p class="kg-head">Gesucht</p>'
            . '<p class="kg-sub">tot oder lebendig</p>'
            . '<div class="kg-skulls" aria-label="Gefährlichkeit ' . $rang . ' von 5">' . str_repeat('<i>☠</i>', $rang) . str_repeat('<i class="off">☠</i>', max(0, 5 - $rang)) . '</div>'
            . (!empty($disp[(int) $r['entry']]) ? sw_npc_box($disp[(int) $r['entry']], $r['name'] ?: 'Erzfeind', '', 'kg-bild') : '')
            . '<h3>' . esc_html($r['name'] ?: 'Namenloses Ungeheuer') . '</h3>'
            . '<p class="kg-meta">Stufe ' . (int) $r['stufe'] . ' · Rang ' . $rang . ' von 5</p>'
            . ($aff ? '<p class="kg-aff">' . esc_html(implode(' · ', $aff)) . '</p>' : '')
            . '<dl class="kg-facts"><div><dt>Zuletzt gesehen</dt><dd>' . esc_html($ort) . ', ' . esc_html(sw_kg_when((int) $r['zuletzt'])) . '</dd></div>'
            . '<div><dt>Opfer</dt><dd>' . ($rang > 1 ? 'mindestens ' . $rang . ', zuerst ' : '') . esc_html($opfer) . '</dd></div>'
            . ($rest ? '<div><dt>Verschwindet</dt><dd>in etwa ' . esc_html(sw_p_duration($rest)) . '</dd></div>' : '') . '</dl>'
            . '<p class="kg-bounty">Kopfgeld <strong>' . sw_kg_bounty($rang, (int) $r['affixe']) . '</strong> Ruhm</p>'
            . ((float) $r['x'] || (float) $r['y'] ? '<a class="kg-map" href="' . esc_url(add_query_arg('ort', (int) $r['map'] . ',' . round((float) $r['x'], 1) . ','
                . round((float) $r['y'], 1) . ',' . ($r['name'] ?: 'Erzfeind'), home_url('/karte/'))) . '">Auf der Karte zeigen →</a>' : '')
            . '</article>';
    }
    $h .= count($aktiv) > 12 ? '</div></details>' : '</div>';

    // Zur Strecke gebracht
    $h .= '<h2>Zur Strecke gebracht</h2>';
    if (!$erledigt) {
        $h .= '<p class="sw-muted">Seit Beginn der Aufzeichnung wurde noch kein Erzfeind erlegt. Das Brett wartet auf seine ersten Helden.</p>';
    } else {
        $h .= '<ul class="sw-kg-done">';
        foreach ($erledigt as $r) {
            $who = (int) $r['toeter_guid'] ? ((int) $r['toeter_bot'] ? '<strong>' . esc_html($r['toeter_name']) . '</strong>' . ((int) $r['toeter_stufe'] ? ' (Stufe ' . (int) $r['toeter_stufe'] . ')' : '') : 'ein Abenteurer')
                : 'unbekannte Hand';
            $h .= '<li><span class="kg-stamp">Erledigt</span> <strong>' . esc_html($r['name']) . '</strong> <span class="sw-muted">Rang ' . (int) $r['rang']
                . ($area($r['zone']) ? ' · ' . esc_html($area($r['zone'])) : '') . '</span> – erlegt von ' . $who
                . ' <span class="sw-muted">' . esc_html(sw_kg_when((int) $r['weg_seit'])) . '</span></li>';
        }
        $h .= '</ul>';
    }

    // Kopfgeldjäger des Monats (nur Bots namentlich)
    $jaeger = get_transient('sw_kg_jaeger');
    if (!is_array($jaeger) && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $jaeger = sw_lm_rows($db, "SELECT m.character_name AS name, m.kill_count, m.highest_rank_killed, (UPPER(a.username) LIKE 'RNDBOT%') AS bot,
                c.class, c.level, c.race
            FROM {$n['char']}.character_nemesis_monthly_kills m LEFT JOIN {$n['auth']}.account a ON a.id = m.account_id
            LEFT JOIN {$n['char']}.characters c ON c.guid = m.character_guid
            WHERE m.month_key = " . (int) gmdate('Ym') . ' ORDER BY m.kill_count DESC, m.highest_rank_killed DESC LIMIT 8');
        mysqli_close($db);
        set_transient('sw_kg_jaeger', $jaeger, 600);
    }
    if ($jaeger) {
        $h .= '<h2>Kopfgeldjäger des Monats</h2><ol class="sw-kg-hunters">';
        foreach ($jaeger as $j) {
            $name = (int) $j['bot'] && $j['class'] !== null && function_exists('sw_p_char_link') ? sw_p_char_link($j)
                : ((int) $j['bot'] ? esc_html($j['name']) : 'ein Abenteurer');
            $h .= '<li>' . $name . ' <span class="kg-count">' . (int) $j['kill_count'] . ' erlegt</span>'
                . ((int) $j['highest_rank_killed'] > 1 ? ' <span class="sw-muted">· stärkster: Rang ' . (int) $j['highest_rank_killed'] . '</span>' : '') . '</li>';
        }
        $h .= '</ol>';
    }
    return $h . $diebe . '<p class="sw-muted sw-kg-foot">Steckbriefe werden alle fünf Minuten erneuert. Wer welchen Erzfeind erlegt hat, ermittelt der Ausrufer aus Ort und Zeit – '
        . 'bei großem Gedränge kann er sich auch einmal irren.</p></div>';
});
