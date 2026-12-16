<?php
/*
 * Silberwacht – Zeitstrahl der Chronik ([sw_zeitstrahl], Seite /zeitstrahl/).
 * Die großen Momente, neueste oben, nach Monaten: feste Meilensteine, Belagerungen (sw_livemap_siege_history), Ausgaben des
 * Azeroth-Kurier (Kategorie tageszeitung), Kapitel der Bot-Chronik (mod_pbc_chronicle, je Tag gebündelt), erste Bots auf
 * Stufe 60/70/80 (character_achievement 11/12/13), Realm-Firsts (echte Spieler anonym), Bosskills und erstmals bezwungene seltene Gegner.
 * Weil sw_livemap_feed nur 24 h hält, übernimmt ein stündlicher Cron Boss- und Seltene-Gegner-Ereignisse (nur Bots)
 * in {prefix}sw_zs_events. Nur Bots erscheinen namentlich. 10 Minuten gecacht.
 * Erzählt wird die Seite von Deckard Cain (SW-323/SW-329, Epic SW-328, Figur aus SW-304): Kopf, Kategorien und Einträge in seiner
 * Sprache und Lore-gerecht – kein „Bot“, keine Technik. Technische Hinweise stehen klein in der Fußzeile. Cains Randnotiz oben
 * kommentiert das laufende Kapitel, die Waage der Chronik und das jüngste große Ereignis. Cains Satz je Eintrag steht in Feld 6
 * („{wann}“ am Anfang); Stimme, Lore-Wächter und Randnotiz liegen im Baustein features/_cain.php (SW-332), der die Sätze auch
 * für Cains Briefe in die Welt schreibt (SW-333).
 */
defined('ABSPATH') || exit;

const SW_ZS_DB_VER = '1';
// Feste Meilensteine: [Zeitpunkt (Ortszeit), Titel, Text] – die beiden vom 7.11. sind seit SW-322 raus.
const SW_ZS_MILESTONES = [];
const SW_ZS_KINDS = [
    'akt'         => ['Akt', '#f5d37a'],
    'kapitel'     => ['Kapitel', '#E2B04A'],
    'meilenstein' => ['Wendepunkt', '#d9b36c'],
    'belagerung'  => ['Belagerung', '#e0645a'],
    'kurier'      => ['Azeroth-Kurier', '#CDBFA4'],
    'chronik'     => ['Tagebücher', '#9482C9'],
    'erster'      => ['Die Ersten', '#6fd36f'],
    'realmfirst'  => ['Erster der Welt', '#e6cc80'],
    'boss'        => ['Bezwungen', '#ff8000'],
    'selten'      => ['Seltene Gegner', '#a335ee'],
];

function sw_zs_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_zs_events';
}

function sw_zs_install(): void {
    if (get_option('sw_zs_db_ver') === SW_ZS_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_zs_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts int(10) unsigned NOT NULL,
  kind varchar(16) NOT NULL,
  ref varchar(64) NOT NULL,
  data text NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ref (ref),
  KEY ts (ts)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_zs_db_ver', SW_ZS_DB_VER, false);
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_zs_collect')) wp_schedule_event(time() + 600, 'hourly', 'sw_zs_collect');
});
add_action('sw_zs_collect', 'sw_zs_collect');

add_action('wp_enqueue_scripts', function () {
    if (is_page('zeitstrahl') && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-zahlen', sw_sw_asset('zahlen.css'), [], null);
    }
});

/** Cron: Bosskills (jeder) und erstmals bezwungene seltene Gegner (je Kreatur einmal) von Bots aus dem 24-h-Feed sichern. */
function sw_zs_collect(): int {
    global $wpdb;
    if (!function_exists('sw_lm_connect')) return 0;
    sw_zs_install();
    $db = sw_lm_connect();
    if (!$db) return 0;
    $n = sw_lm_db_names();
    $last = (int) get_option('sw_zs_feed_id', 0);
    $rows = sw_lm_rows($db, "SELECT f.id, f.ts, f.type, f.guid, f.name, f.class, f.level, f.zone, f.target_entry,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = f.target_entry AND cl.locale = 'deDE'
        WHERE f.id > $last AND f.type IN ('boss', 'rare') AND f.is_bot = 1 ORDER BY f.id LIMIT 5000");
    $max = (int) (sw_lm_rows($db, "SELECT MAX(id) AS m FROM {$n['char']}.sw_livemap_feed")[0]['m'] ?? 0);
    mysqli_close($db);
    $added = 0;
    foreach ($rows as $r) {
        $kind = $r['type'] === 'boss' ? 'boss' : 'selten';
        $ref = $kind === 'boss' ? 'boss:' . (int) $r['id'] : 'rare:' . (int) $r['target_entry'];
        $data = wp_json_encode(['guid' => (int) $r['guid'], 'name' => (string) $r['name'], 'class' => (int) $r['class'], 'level' => (int) $r['level'],
            'zone' => (int) $r['zone'], 'entry' => (int) $r['target_entry'], 'creature' => (string) ($r['creature'] ?? '')], JSON_UNESCAPED_UNICODE);
        $added += (int) $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . sw_zs_table() . ' (ts, kind, ref, data) VALUES (%d, %s, %s, %s)',
            (int) $r['ts'], $kind, $ref, $data));
    }
    $newLast = $rows ? (int) end($rows)['id'] : $last;
    if (count($rows) < 5000) $newLast = max($newLast, $max);
    update_option('sw_zs_feed_id', $newLast, false);
    if ($added) delete_transient('sw_zs_items');
    return $added;
}

function sw_zs_char(array $c): string {
    if (function_exists('sw_p_char_link')) return sw_p_char_link($c, false);
    return esc_html((string) $c['name']);
}

function sw_zs_area(int $z): string {
    return function_exists('sw_p_area') ? sw_p_area($z) : '';
}

/** Realm-Firsts in Reihen: Stufe 80 je Klasse, je Volk, Großmeister der Berufe, Schlachtzug – sonst für sich allein. */
function sw_zs_rf_reihe(array $a): string {
    $t = (string) ($a[0] ?? '');
    if (preg_match('/^Erster Stufe-80-(.+) des Realms/u', $t, $m)) {
        if ($m[1] === 'Charakter') return '';
        $klassen = defined('SW_P_CLASS') ? array_map(fn($k) => (string) $k[0], SW_P_CLASS) : [];
        return in_array($m[1], $klassen, true) ? 'klasse' : 'volk';
    }
    if (preg_match('/großmeister|Großmeister/u', $t)) return 'beruf';
    if (strpos((string) ($a[2] ?? ''), '25-Spieler') !== false) return 'raid';
    return '';
}
/** Kurzname in der Reihe: „Erster Stufe-80-Krieger des Realms!“ → „Krieger“ */
function sw_zs_rf_kurz(string $t): string {
    return trim((string) preg_replace(['/^Erste[rs]? (Stufe-80-)?/u', '/\s*(des Realms|auf dem Realm)?\s*!?$/u'], '', $t));
}
/** Aufklappbarer Teil einer Realm-First-Karte (SW-308): Bedingung, genaue Zeit, Tag der Welt, Stand der Reihe. */
function sw_zs_rf_mehr(int $id, int $ts, array $ach, array $rf, array $vergeben, int $wb): string {
    $a = (array) ($ach[(string) $id] ?? []);
    $h = '';
    if (($a[2] ?? '') !== '') $h .= '<p><b>Bedingung:</b> ' . esc_html((string) $a[2]) . '</p>';
    $h .= '<p><b>Errungen:</b> ' . esc_html(wp_date('l, j. F Y, H:i:s', $ts)) . ' Uhr';
    if ($wb > 0 && $ts >= $wb) $h .= ' – am ' . number_format_i18n(intdiv($ts - $wb, DAY_IN_SECONDS) + 1) . '. Tag seit Weltbeginn';
    $h .= '</p><p class="sw-muted">Diese Ehre gibt es nur ein einziges Mal: Nur wer in der ganzen Welt als Erster ankommt, erhält sie – für alle anderen bleibt sie danach verschlossen.</p>';
    $reihe = sw_zs_rf_reihe($a);
    if ($reihe !== '') {
        $namen = ['klasse' => 'Stufe 80 je Klasse', 'volk' => 'Stufe 80 je Volk', 'beruf' => 'Großmeister der Berufe', 'raid' => 'Schlachtzüge (25 Spieler)'][$reihe];
        $da = $offen = [];
        foreach ($rf as $x) {
            $b = (array) ($ach[(string) $x] ?? []);
            if (sw_zs_rf_reihe($b) !== $reihe) continue;
            $k = sw_zs_rf_kurz((string) ($b[0] ?? ''));
            if (isset($vergeben[$x])) $da[$k] = $vergeben[$x]; else $offen[] = $k;
        }
        asort($da);
        sort($offen, SORT_LOCALE_STRING);
        $h .= '<p><b>Reihe ' . esc_html($namen) . ':</b> ' . number_format_i18n(count($da)) . ' von ' . number_format_i18n(count($da) + count($offen)) . ' vergeben</p>'
            . '<ul class="gz-rf-reihe">' . implode('', array_map(fn($k, $t) => '<li class="is-da" title="' . esc_attr(wp_date('j. F Y, H:i', $t)) . '">' . esc_html($k) . '</li>', array_keys($da), $da))
            . implode('', array_map(fn($k) => '<li>' . esc_html($k) . '</li>', $offen)) . '</ul>'
            . ($offen ? '<p class="sw-muted">Gold heißt vergeben – die übrigen sind noch zu haben.</p>' : '');
    }
    return $h;
}

/** Alle Einträge: [ts, kind, title, html, big, mehr?, cain?] – mehr = aufklappbarer Zusatz (Realm-Firsts), cain = Cains Satz
 *  dazu (HTML, beginnt mit „{wann}“) für die Randnotiz. */
function sw_zs_items(): array {
    $c = get_transient('sw_zs_items');
    if (is_array($c)) return $c;
    global $wpdb;
    $items = [];
    $tz = wp_timezone();
    $day = fn(int $ts) => wp_date('Y-m-d', $ts);

    foreach (SW_ZS_MILESTONES as [$when, $title, $text]) {
        $dt = date_create_immutable($when, $tz);
        if ($dt) $items[] = [$dt->getTimestamp(), 'meilenstein', esc_html($title), '<p>' . esc_html($text) . '</p>', true];
    }

    // Die Geschichte Kapitel für Kapitel (lua_scripts/Wissensdatenbank/Kapitel.lua über sw_gs_kapitel): das erste Kapitel
    // beginnt mit dem Weltbeginn, jedes weitere mit einem geglückten Wechsel (features/erweiterung.php schreibt sie nach
    // sw_erw_verlauf; ein Rücksprung spielt auch diese Option zurück). Beginnt ein neuer Akt oder ein neues Zeitalter,
    // steht darüber ein eigener Abschnitt. Phasen ohne Kapitel bleiben einfache Meilensteine wie früher.
    if (function_exists('sw_erw_info')) {
        $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;   // Wechsel vor dem Weltbeginn (Stunde Null) zählen nicht
        $verlauf = array_values(array_filter((array) get_option('sw_erw_verlauf', []),
            fn($v) => !empty($v['zeit']) && !empty($v['nach']) && (int) $v['zeit'] >= $wb));
        // Neubeginn auf einer früheren Phase (Option sw_erw_neubeginn, z. B. der Big Bang am 21.11.2026: Stufe 19, Prolog)
        foreach ((array) get_option('sw_erw_neubeginn', []) as $e) {
            if (!empty($e['zeit']) && !empty($e['nach']) && (int) $e['zeit'] >= $wb) $verlauf[] = $e + ['neu' => true];
        }
        usort($verlauf, fn($a, $b) => (int) $a['zeit'] <=> (int) $b['zeit']);
        $alle = function_exists('sw_gs_kapitel') ? sw_gs_kapitel() : [];
        $folge = [];   // [zeit, phase]
        $start = (string) ($verlauf[0]['von'] ?? (function_exists('sw_wg_phase') ? (sw_wg_phase()['raw'] ?? '') : ''));
        if ($wb > 0 && $start !== '' && (!$verlauf || (int) $verlauf[0]['zeit'] > $wb)) $folge[] = [$wb + 1, $start];
        foreach ($verlauf as $v) {
            if (!empty($v['neu'])) {   // eigener Meilenstein darüber; die Kapitelfolge beginnt danach neu
                $items[] = [(int) $v['zeit'] + 2, 'meilenstein', esc_html(preg_replace('/\s+–.*$/u', '', (string) ($v['titel'] ?? 'Neubeginn'))),
                    '<p>' . esc_html((string) ($v['titel'] ?? '')) . '</p>', true];
            }
            $folge[] = [(int) $v['zeit'], (string) $v['nach']];
        }
        $ZEIT = ['Das Zeitalter der alten Welt', 'Das Zeitalter der Scherbenwelt', 'Das Zeitalter des Lichkönigs'];   // Lore-Namen statt Erweiterungen
        $vorher = null;
        foreach ($folge as [$ts, $ph]) {
            $k = $alle[$ph] ?? null;
            $i = sw_erw_info($ph);
            if (!$k) {
                $items[] = [$ts, 'meilenstein', esc_html($i['portal'] ? 'Das Dunkle Portal ist offen' : $i['titel']), '<p class="sw-muted">' . esc_html($i['was']) . '</p>', true];
                $vorher = null;
                continue;
            }
            // neues Zeitalter oder neuer Akt: Abschnitt darüber (1 s später, damit er beim Sortieren oben steht)
            $neuZeit = !$vorher || $vorher['zeitalter'] !== $k['zeitalter'];
            if ($neuZeit || $vorher['akt'] !== $k['akt'] || $vorher['hat_akt'] !== $k['hat_akt']) {
                $titel = $k['akt_label'] !== '' ? $k['akt_label'] : $ZEIT[$k['zeitalter']];
                $html = $neuZeit && $vorher ? '<p><b>' . esc_html($i['portal'] ? 'Das Dunkle Portal ist offen – ' : 'Ein neues Zeitalter bricht an – ') . esc_html($ZEIT[$k['zeitalter']]) . '.</b> ' . esc_html($i['was']) . '</p>'
                    : '<p class="sw-muted">' . esc_html($ZEIT[$k['zeitalter']]) . '</p>';
                $items[] = [$ts + 1, 'akt', esc_html($titel), $html, true];
            }
            $kopf = ($k['nr'] ? 'Kapitel ' . $k['nr'] . ' – ' : '') . $k['titel'];
            $items[] = [$ts, 'kapitel', esc_html($kopf),
                '<p><b>' . esc_html($k['satz']) . '</b></p>'
                . ($k['lore'] !== '' ? '<p class="sw-muted">' . esc_html($k['lore']) . '</p>' : '')
                . ($k['neu'] ? '<ul class="gz-list">' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', $k['neu'])) . '</ul>' : ''), true, '',
                '{wann} begann das Kapitel ' . sw_cain_cn('„' . $k['titel'] . '“') . '. ' . esc_html($k['satz'])];
            $vorher = $k;
        }
        $p = function_exists('sw_erw_plan') ? sw_erw_plan() : [];
        if (!empty($p['invasion']) && !empty($p['erledigt']['invasion'])) {
            $st = function_exists('sw_erw_legion_stand') ? sw_erw_legion_stand() : [];
            $zahlen = [];
            if (!empty($st['wellen'])) $zahlen[] = number_format_i18n((int) $st['wellen']) . ' Einfälle';
            if (!empty($st['daemonen'])) $zahlen[] = number_format_i18n((int) $st['daemonen']) . ' erschlagene Dämonen';
            if (!empty($st['gefallen'])) $zahlen[] = number_format_i18n((int) $st['gefallen']) . ' gefallene Verteidiger';
            $items[] = [(int) $p['erledigt']['invasion'], 'meilenstein', 'Die Brennende Legion greift an',
                '<p>Dämonentrupps fallen am Dunklen Portal und an den Grenzen der alten Welt ein – angeführt von Schreckenslords.</p>'
                . ($zahlen ? '<p class="sw-muted">' . esc_html(implode(' · ', $zahlen)) . '</p>' : ''), true, '',
                '{wann} fiel die Brennende Legion in diese Welt ein. Ich kenne Dämonen aus meiner eigenen Welt – und ich weiß, dass man sie nicht unterschätzen darf.'];
        }
    }

    // Azeroth-Kurier
    $cat = defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung';
    $posts = get_posts(['category_name' => $cat, 'numberposts' => 400, 'post_status' => 'publish', 'orderby' => 'date', 'order' => 'ASC']);
    foreach ($posts as $i => $p) {
        $t = preg_replace('/^Azeroth-Kurier:\s*/u', '', $p->post_title);
        $ex = trim((string) $p->post_excerpt);
        $items[] = [(int) get_post_time('U', true, $p), 'kurier', '<a href="' . esc_url(get_permalink($p)) . '">' . esc_html($t) . '</a>',
            ($i === 0 ? '<p><b>Die erste Ausgabe des Azeroth-Kurier.</b></p>' : '') . ($ex !== '' ? '<p class="sw-muted">' . esc_html(mb_strimwidth($ex, 0, 220, ' …')) . '</p>' : ''),
            $i === 0, '', '{wann} erschien der Azeroth-Kurier mit der Schlagzeile ' . sw_cain_cn('„' . $t . '“') . '.'];
    }

    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";

        // Belagerungen
        foreach (sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_livemap_siege_history ORDER BY ended") as $s) {
            $fell = $s['outcome'] === 'gefallen';
            $dur = max(0, (int) $s['ended'] - (int) $s['started']);
            // deutscher Stadtname (siege_history.name ist der englische Name aus mod-city-siege, z. B. „ThunderBluff“)
            $stadt = defined('SW_EV_CITIES') ? (SW_EV_CITIES[(int) $s['city']] ?? $s['name']) : $s['name'];
            $ang = number_format_i18n((int) $s['max_attackers'] + (int) $s['max_attacker_bots']);
            $ver = number_format_i18n((int) $s['max_defenders'] + (int) $s['max_defender_bots']);
            $items[] = [(int) $s['ended'], 'belagerung', esc_html('Belagerung von ' . $stadt),
                '<p>' . ($fell ? 'Die Mauern fielen, und mit ihnen der Herrscher der Stadt.' : 'Die Mauern hielten stand.') . '</p><p class="sw-muted">'
                . 'bis zu ' . $ang . ' Angreifer gegen ' . $ver . ' Verteidiger zugleich'
                . ($dur ? ' · ' . esc_html(function_exists('sw_p_duration') ? sw_p_duration($dur) : intdiv($dur, 60) . ' min') : '') . '</p>', true, '',
                $fell ? '{wann} fiel ' . sw_cain_cn($stadt) . '. Bis zu ' . $ang . ' Angreifer überrannten die Mauern, und der Herrscher der Stadt fiel. Ich habe lange auf diese Seite gesehen, ehe ich weiterschrieb.'
                      : '{wann} berannten bis zu ' . $ang . ' Angreifer die Mauern von ' . sw_cain_cn($stadt) . '. Sie hielten – ' . $ver . ' Verteidiger standen dagegen.'];
        }

        // Weltbeginn (Tabula rasa) bzw. die ersten Bots in der Welt; Erfolge vor dem Weltbeginn zählen nicht (Erschaffung)
        $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
        $seit = $wb > 0 ? ' AND ca.date >= ' . $wb : '';
        if ($wb > 0) {
            $items[] = [$wb, 'meilenstein', 'Die Welt ist neu entstanden',
                '<p>Der erste Tag. Noch stand keine Zeile in dieser Chronik, noch gab es keine Legenden und keine Rekorde – alles, was darüber steht, ist seitdem wirklich geschehen.</p>', true, '',
                '{wann} begann diese Welt von Neuem, und ich schlug die erste leere Seite auf.'];
        } else {
            $start = sw_lm_rows($db, "SELECT MIN(ca.date) AS t FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
                JOIN {$n['auth']}.account a ON a.id = c.account WHERE $bot");
            if (!empty($start[0]['t'])) {
                $items[] = [(int) $start[0]['t'], 'meilenstein', 'Die ersten Abenteurer ziehen durch Azeroth',
                    '<p>Hunderte brechen auf – sie kämpfen, handeln, reisen und erzählen einander davon.</p>', true];
            }
        }

        // Die Expedition durchs Dunkle Portal (mod-playerbots Patch 0021: sw_bot_ankunft, welt 1, art 1 = durchs Portal gekommen)
        $ank = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = '" . str_replace('`', '', $n['char']) . "' AND table_name = 'sw_bot_ankunft'")[0]['n'] ?? 0);
        if ($ank) {
            $erste = sw_lm_rows($db, "SELECT a.zeit, c.guid, c.name, c.class, c.race, c.level FROM {$n['char']}.sw_bot_ankunft a
                JOIN {$n['char']}.characters c ON c.guid = a.guid WHERE a.welt = 1 AND a.art = 1 ORDER BY a.zeit, a.guid LIMIT 3");
            if ($erste) {
                $t0 = (int) $erste[0]['zeit'];
                $tag1 = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_bot_ankunft WHERE welt = 1 AND art = 1 AND zeit < " . ($t0 + DAY_IN_SECONDS))[0]['n'] ?? 0);
                $namen = implode(', ', array_map('sw_zs_char', $erste));
                $items[] = [$t0, 'meilenstein', 'Die Expedition zieht durchs Dunkle Portal',
                    '<p>Als Erste gingen ' . $namen . ' hindurch.</p>'
                    . ($tag1 > count($erste) ? '<p class="sw-muted">' . esc_html(number_format_i18n($tag1)) . ' Helden folgten ihnen '
                        . (time() < $t0 + DAY_IN_SECONDS ? 'bisher' : 'in den ersten 24 Stunden') . '.</p>' : ''), true, '',
                    '{wann} zog die Expedition durchs Dunkle Portal. Als Erste gingen ' . implode(', ', array_map(fn($r) => sw_cain_cn((string) $r['name']), $erste)) . ' hindurch.'];   // vor Ablauf der 24 h: „bisher“ (Cache 10 min)
            }
        }

        // Erste Bots auf Stufe 60/70/80
        foreach ([11 => 60, 12 => 70, 13 => 80] as $aid => $lvl) {
            $r = sw_lm_rows($db, "SELECT ca.date, c.guid, c.name, c.class, c.race, c.level FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement = $aid AND $bot AND c.deleteInfos_Account IS NULL$seit ORDER BY ca.date, c.guid LIMIT 1");
            if (!$r) continue;
            $same = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
                JOIN {$n['auth']}.account a ON a.id = c.account WHERE ca.achievement = $aid AND $bot AND ca.date = " . (int) $r[0]['date'])[0]['n'] ?? 1) - 1;
            $items[] = [(int) $r[0]['date'] + intdiv($lvl - 60, 10), 'erster', 'Als Erster auf Stufe ' . $lvl,
                '<p>' . sw_zs_char($r[0]) . ($same > 0 ? ' – im selben Augenblick wie ' . number_format_i18n($same) . ' ' . ($same === 1 ? 'weiterer Held' : 'weitere Helden') : '') . '</p>', true, '',
                '{wann} erreichte ' . sw_cain_cn((string) $r[0]['name']) . ' als Erster in dieser Welt die Stufe ' . $lvl . '. Von hier an ist der Weg für alle anderen ein wenig leichter zu finden.'];
        }

        // Echte Realm-Firsts: im Spiel nur für echte Spieler (mod-playerbots verweigert sie Bots). Der Zeitstrahl wird als HTML für alle
        // gecacht – echte Spieler stehen hier deshalb immer als „ein Abenteurer“ (mit Stufe, Volk, Klasse).
        $ach = function_exists('sw_p_data') ? (array) (sw_p_data()['achievements'] ?? []) : [];
        $rf = [];
        foreach ($ach as $id => $a) if (is_array($a) && preg_match('/des Realms/u', (string) ($a[0] ?? ''))) $rf[] = (int) $id;
        if ($rf) {
            $rows = sw_lm_rows($db, "SELECT ca.achievement, ca.date, c.guid, c.name, c.class, c.race, c.level, ($bot) AS bot FROM {$n['char']}.character_achievement ca
                JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE ca.achievement IN (" . implode(',', $rf) . ")$seit");
            $vergeben = [];
            foreach ($rows as $r) $vergeben[(int) $r['achievement']] = (int) $r['date'];
            $wb = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
            foreach ($rows as $r) {
                $wer = (int) $r['bot'] ? sw_zs_char($r) : 'Ein Abenteurer <span class="sw-muted">(Stufe ' . (int) $r['level'] . ' '
                    . esc_html(defined('SW_P_RACE') ? (SW_P_RACE[(int) $r['race']] ?? '') : '') . ' '
                    . esc_html(defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']][0] ?? '') : '') . ')</span>';
                $tt = (string) ($ach[(string) $r['achievement']][0] ?? 'Erster der Welt');
                $items[] = [(int) $r['date'], 'realmfirst', esc_html($tt), '<p>' . $wer . '</p>', true,
                    sw_zs_rf_mehr((int) $r['achievement'], (int) $r['date'], $ach, $rf, $vergeben, $wb),
                    '{wann} vollbrachte ' . ((int) $r['bot'] ? sw_cain_cn((string) $r['name']) : 'ein Abenteurer') . ' als Erster in der ganzen Welt, was die Chronik „'
                    . esc_html(trim((string) preg_replace('/\s*(des Realms|auf dem Realm)\s*|!+$/u', ' ', $tt))) . '“ nennt. Diese Ehre gibt es nur ein einziges Mal.'];
            }
        }

        // Chronik: je Tag gebündelt. Titel schreiben die Bots selbst – Namen echter Spieler darin ausblenden.
        $real = [];
        foreach (sw_lm_rows($db, "SELECT c.name FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE NOT ($bot)") as $r) {
            $real[mb_strtolower((string) $r['name'])] = true;
        }
        $mask = fn(string $t) => (string) preg_replace_callback('/\p{L}+/u', fn($m) => isset($real[mb_strtolower($m[0])]) ? 'ein Abenteurer' : $m[0], $t);
        $byDay = [];
        foreach (sw_lm_rows($db, "SELECT ch.id, ch.title, UNIX_TIMESTAMP(ch.created_at) AS t, c.guid, c.name, c.class
            FROM {$n['char']}.mod_pbc_chronicle ch JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE $bot ORDER BY ch.created_at") as $r) {
            $byDay[$day((int) $r['t'])][] = $r;
        }
        $firstDay = array_key_first($byDay);
        $chronik = home_url('/chronik/');
        foreach ($byDay as $d => $list) {
            $authors = count(array_unique(array_column($list, 'guid')));
            $pick = array_slice(array_reverse($list), 0, 3);
            $li = implode('', array_map(fn($k) => '<li><a href="' . esc_url(add_query_arg('kapitel', (int) $k['id'], $chronik)) . '">'
                . esc_html($mask(function_exists('sw_p_title') ? sw_p_title((string) $k['title']) : (string) $k['title'])) . '</a> <span class="sw-muted">· '
                . sw_zs_char($k) . '</span></li>', $pick));
            $cnt = count($list);
            $title = $d === $firstDay ? 'Die ersten Tagebücher' : ($cnt === 1 ? 'Ein neuer Tagebucheintrag' : $cnt . ' neue Tagebucheinträge');
            $neu = $pick[0];
            $items[] = [(int) end($list)['t'], 'chronik', esc_html($title),
                '<p>' . ($d === $firstDay ? 'Die Abenteurer beginnen, Tagebuch über ihre Reisen zu führen. ' : '')
                . number_format_i18n($cnt) . ' ' . ($cnt === 1 ? 'Eintrag' : 'Einträge') . ' von ' . number_format_i18n($authors) . ' ' . ($authors === 1 ? 'Abenteurer' : 'Abenteurern') . ', darunter:</p>'
                . '<ul class="gz-list">' . $li . '</ul>', $d === $firstDay, '',
                '{wann} las ich in den Tagebüchern der Abenteurer ' . ($cnt === 1 ? 'einen neuen Eintrag' : number_format_i18n($cnt) . ' neue Einträge') . '. Einer heißt „'
                . esc_html($mask(function_exists('sw_p_title') ? sw_p_title((string) $neu['title']) : (string) $neu['title'])) . '“ und stammt von ' . sw_cain_cn((string) $neu['name']) . '.'];
        }
        mysqli_close($db);
    }

    // Aus dem Feed gesicherte Ereignisse, je Tag gebündelt
    $rows = $wpdb->get_results('SELECT ts, kind, data FROM ' . sw_zs_table() . ' ORDER BY ts', ARRAY_A);
    $grp = [];
    foreach ($rows ?: [] as $r) {
        $x = json_decode((string) $r['data'], true) ?: [];
        $grp[$r['kind']][$day((int) $r['ts'])][] = ['ts' => (int) $r['ts']] + $x;
    }
    foreach ($grp['boss'] ?? [] as $d => $list) {
        if (count($list) <= 3) {
            foreach ($list as $e) {
                $zone = sw_zs_area((int) ($e['zone'] ?? 0));
                $items[] = [$e['ts'], 'boss', esc_html(($e['creature'] ?? '') !== '' ? $e['creature'] . ' besiegt' : 'Ein mächtiger Gegner fällt'),
                    '<p>' . sw_zs_char($e) . ' <span class="sw-muted">(Stufe ' . (int) ($e['level'] ?? 0) . ')</span>' . ($zone !== '' ? ' in ' . esc_html($zone) : '') . '</p>', false, '',
                    '{wann} fiel ' . (($e['creature'] ?? '') !== '' ? sw_cain_cn((string) $e['creature']) : 'ein mächtiger Gegner') . ' durch die Hand von ' . sw_cain_cn((string) ($e['name'] ?? ''))
                    . ($zone !== '' ? ' in ' . esc_html($zone) : '') . '.'];
            }
            continue;
        }
        $names = array_count_values(array_filter(array_map(fn($e) => (string) ($e['creature'] ?? ''), $list)));
        arsort($names);
        $top = array_keys(array_slice($names, 0, 2, true));
        $items[] = [(int) end($list)['ts'], 'boss', esc_html(count($list) . ' mächtige Gegner fallen an einem Tag'),
            '<p>' . esc_html(implode(', ', array_map(fn($k, $v) => $v > 1 ? "$k ($v×)" : $k, array_keys(array_slice($names, 0, 8, true)), array_slice($names, 0, 8, true))))
            . (count($names) > 8 ? ' und weitere' : '') . '</p>', false, '',
            '{wann} fielen ' . count($list) . ' mächtige Gegner an einem einzigen Tag' . ($top ? ', darunter ' . implode(' und ', array_map('sw_cain_cn', $top)) : '') . '.'];
    }
    foreach ($grp['selten'] ?? [] as $d => $list) {
        $cnt = count($list);
        $show = array_slice(array_reverse($list), 0, 6);
        $items[] = [(int) end($list)['ts'], 'selten', esc_html($cnt === 1 ? 'Ein seltener Gegner zum ersten Mal bezwungen' : $cnt . ' seltene Gegner zum ersten Mal bezwungen'),
            '<ul class="gz-list">' . implode('', array_map(fn($e) => '<li><b>' . esc_html((string) ($e['creature'] ?? '?')) . '</b> <span class="sw-muted">· '
                . sw_zs_char($e) . (($z = sw_zs_area((int) ($e['zone'] ?? 0))) !== '' ? ' · ' . esc_html($z) : '') . '</span></li>', $show)) . '</ul>'
            . ($cnt > 6 ? '<p class="sw-muted">… und ' . number_format_i18n($cnt - 6) . ' weitere.</p>' : ''), false, '',
            $cnt === 1 ? '{wann} wurde ' . sw_cain_cn((string) ($show[0]['creature'] ?? '?')) . ' zum ersten Mal bezwungen – von ' . sw_cain_cn((string) ($show[0]['name'] ?? ''))
                . ((($z = sw_zs_area((int) ($show[0]['zone'] ?? 0))) !== '') ? ' in ' . esc_html($z) : '') . '.'
            : '{wann} wurden ' . number_format_i18n($cnt) . ' seltene Kreaturen zum ersten Mal bezwungen, darunter ' . sw_cain_cn((string) ($show[0]['creature'] ?? '?')) . '.'];
    }

    usort($items, fn($a, $b) => $b[0] <=> $a[0]);
    update_option('sw_zs_since', (int) $wpdb->get_var('SELECT MIN(ts) FROM ' . sw_zs_table()), false);
    set_transient('sw_zs_items', $items, 10 * MINUTE_IN_SECONDS);
    return $items;
}

add_shortcode('sw_zeitstrahl', function () {
    sw_zs_install();
    $items = sw_zs_items();
    // Der Chronist (SW-323, Figur aus SW-304): Deckard Cain erzählt die Chronik – in seiner Stimme, ohne Technik (SW-329).
    $bild = get_theme_file_path('assets/chronist/deckard-cain.jpg');
    $out = '<div class="gz-wrap"><section class="sw-zs-chronist">'
        . (is_file($bild) ? '<img class="sw-zs-chronist-bild" src="' . esc_url(get_theme_file_uri('assets/chronist/deckard-cain.jpg') . '?v=' . filemtime($bild))
            . '" width="600" height="804" alt="Deckard Cain, der letzte der Horadrim, mit aufgeschlagener Chronik" loading="eager" decoding="async">' : '')
        . '<div class="sw-zs-chronist-text"><p class="sw-kicker">Chronist der Höhlen der Zeit</p><h2>Deckard Cain</h2>'
        . '<p class="sw-zs-chronist-titel">Der letzte der Horadrim</p>'
        . '<blockquote><p>„Bleib eine Weile und hör zu … Nozdormu, der Zeitlose, hat mir aufgetragen, die Chronik dieser Welt zu führen – so, wie sie wirklich geschieht. '
        . 'Ich schreibe auf, wenn ein Kapitel anbricht, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'wenn eine Stadt belagert wird ' : '') . 'und wenn ein Held vollbringt, was keinem vor ihm gelang. Nichts davon ist erdacht.“</p></blockquote>'
        . '<p class="sw-lead">Das Jüngste steht zuoberst, ganz unten liegt der erste Tag dieser Welt. Die Zeichen unter meiner Notiz führen Euch zu dem, was Ihr sucht.</p></div></section>';
    if (!$items) return $out . '<p class="sw-notice">Noch sind die Seiten leer. Doch die Tinte ist angerührt.</p></div>';
    $out .= function_exists('sw_cain_notiz') ? sw_cain_notiz() : '';   // Baustein features/_cain.php (SW-332)
    $counts = array_count_values(array_column($items, 1));
    $out .= '<p class="sw-chips gz-filter" role="group" aria-label="Nach Art filtern">';
    foreach (SW_ZS_KINDS as $k => [$label, $col]) {
        if (empty($counts[$k])) continue;
        $out .= '<button type="button" class="sw-chip" data-gz-art="' . esc_attr($k) . '" aria-pressed="false"><span class="gz-dot" style="background:' . esc_attr($col) . ';box-shadow:none"></span>'
            . esc_html($label) . ' <span>' . (int) $counts[$k] . '</span></button>';
    }
    $out .= '</p><div class="gz-tl">';
    $month = '';
    foreach ($items as $it) {
        [$ts, $kind, $title, $html, $big] = $it;
        $mehr = (string) ($it[5] ?? '');
        $m = wp_date('F Y', $ts);
        if ($m !== $month) {
            $out .= '<h2 class="gz-tl-month">' . esc_html($m) . '</h2>';
            $month = $m;
        }
        [$label, $col] = SW_ZS_KINDS[$kind] ?? ['', '#E2B04A'];
        $kopf = '<p class="gz-tl-meta">' . esc_html($label)
            . '<span class="gz-sep"> · </span><time datetime="' . esc_attr(wp_date('c', $ts)) . '">' . esc_html(wp_date('j. M, H:i', $ts)) . '</time></p><h3>' . $title . '</h3>' . $html;
        $out .= '<article class="gz-tl-item' . ($big ? ' big' : '') . ($mehr !== '' ? ' has-mehr' : '') . '" data-gz-art="' . esc_attr($kind) . '" style="--gz-c:' . esc_attr($col) . '">'
            . ($mehr !== '' ? '<details class="gz-mehr"><summary>' . $kopf . '<span class="gz-mehr-hinweis" aria-hidden="true">Mehr erfahren</span></summary>'
                . '<div class="gz-mehr-inhalt">' . $mehr . '</div></details>' : $kopf) . '</article>';
    }
    // Filter: ein Zeichen zeigt nur diese Art, noch einmal tippen zeigt wieder alles; leere Monate verschwinden mit.
    $out .= '</div><script>(function(){var f=document.currentScript.parentNode.querySelector(".gz-filter");if(!f)return;'
        . 'f.addEventListener("click",function(e){var b=e.target.closest("button[data-gz-art]");if(!b)return;var an=b.getAttribute("aria-pressed")!=="true";'
        . 'f.querySelectorAll("button").forEach(function(x){x.setAttribute("aria-pressed",x===b&&an?"true":"false");});var art=an?b.dataset.gzArt:"";'
        . 'var tl=f.parentNode.querySelector(".gz-tl"),kopf=null,da=false;Array.prototype.forEach.call(tl.children,function(el){'
        . 'if(el.classList.contains("gz-tl-month")){if(kopf)kopf.hidden=!da;kopf=el;da=false;return;}var z=!art||el.dataset.gzArt===art;el.hidden=!z;if(z)da=true;});'
        . 'if(kopf)kopf.hidden=!da;});})();</script>';
    $since = (int) get_option('sw_zs_since', 0);
    $out .= '<p class="sw-muted gz-fuss">Zur Seite: Kapitel, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Belagerungen, ' : '') . 'Erste, Kurier und Tagebücher stammen direkt aus der Spielwelt. Bezwungene und seltene Gegner '
        . 'übernimmt die Seite jede Stunde aus dem Ereignis-Feed der Weltkarte'
        . ($since ? ' (aufgezeichnet seit ' . esc_html(wp_date('j. F Y', $since)) . '; „zum ersten Mal“ heißt: seit Beginn der Aufzeichnung)' : '')
        . '. Namen echter Spieler zeigt die Seite nicht. Neu berechnet alle 10 Minuten.</p>';
    return $out . '</div>';
});
