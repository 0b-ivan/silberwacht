<?php
/*
 * Silberwacht – Börse von Azeroth ([sw_boerse], Seite /boerse/).
 * Sampler stündlich: aus acore_characters.auctionhouse je Ware Zahl der Angebote, Median und Minimum des Sofortkaufpreises
 * pro Stück → {prefix}sw_bo_prices (Waren mit mind. 5 Angeboten + Warenkorb), Stundensummen → {prefix}sw_bo_hours; 60 Tage.
 * Seite: Gold-Index (Laspeyres-Index eines festen Warenkorbs, Basis = erste Messung), teuerstes Angebot, Gewinner & Verlierer
 * der Woche, meistgehandelte Waren, Kursdiagramme der Top-Waren (SVG, ohne JavaScript).
 * Jede Ware hat eine eigene Seite /boerse/ware/<entry>-<name>/ (wie eine Aktienseite: Kurs, Chart mit Zeiträumen, Kursdaten,
 * Handelsplätze = die drei Auktionshäuser, Angebote, Anbieter, Herkunft aus der Wissensdatenbank, ähnliche Waren) mit
 * Absprung in den Reiter Angebote (/boerse/angebote/?ware=<entry>, früher /auktionshaus/). Suche: /boerse/?suche=…
 */
defined('ABSPATH') || exit;

const SW_BO_DB_VER = '2';
const SW_BO_KEEP_DAYS = 60;
const SW_BO_MIN_OFFERS = 5;     // so viele Angebote braucht eine Ware, damit ihr Preis gespeichert wird
const SW_BO_WILD = 4.0;         // Kurssprung über ×4 oder unter ¼ = Ausreißer (meist Fantasiepreise einzelner Anbieter) → nicht in Top/Flops
const SW_BO_MAX_ITEMS = 800;    // höchstens so viele Waren je Stunde
const SW_BO_BASKET_SIZE = 30;   // Waren im Warenkorb des Gold-Index
const SW_BO_HOUSES = [2 => 'Allianz', 6 => 'Horde', 7 => 'Neutral'];

function sw_bo_t(string $t): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_bo_' . $t;
}

function sw_bo_install(): void {
    if (get_option('sw_bo_db_ver') === SW_BO_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $cs = $wpdb->get_charset_collate();
    dbDelta('CREATE TABLE ' . sw_bo_t('prices') . " (
  hour int(10) unsigned NOT NULL,
  item int(10) unsigned NOT NULL,
  n int(10) unsigned NOT NULL,
  qty int(10) unsigned NOT NULL,
  median bigint(20) unsigned NOT NULL,
  minp bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (hour,item),
  KEY item_hour (item,hour)
) $cs;");
    dbDelta('CREATE TABLE ' . sw_bo_t('hours') . " (
  hour int(10) unsigned NOT NULL,
  offers int(10) unsigned NOT NULL,
  items int(10) unsigned NOT NULL,
  total bigint(20) unsigned NOT NULL,
  idx double NULL,
  PRIMARY KEY  (hour)
) $cs;");
    // Kurs aus echten Verkäufen: eine Zeile je Ware und Stunde mit Verkäufen (siehe sw_bo_kurs_update)
    dbDelta('CREATE TABLE ' . sw_bo_t('kurs') . " (
  hour int(10) unsigned NOT NULL,
  item int(10) unsigned NOT NULL,
  kurs bigint(20) unsigned NOT NULL,
  sold int(10) unsigned NOT NULL,
  qty int(10) unsigned NOT NULL,
  umsatz bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (hour,item),
  KEY item_hour (item,hour)
) $cs;");
    update_option('sw_bo_db_ver', SW_BO_DB_VER, false);
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_bo_sample')) wp_schedule_event(time() + 300, 'hourly', 'sw_bo_sample');
});
add_action('sw_bo_sample', 'sw_bo_sample');

// Eigene Seite je Ware: /boerse/ware/14047-runenstoff/ (der Name im Pfad ist nur Zierde)
add_action('init', function () {
    add_rewrite_rule('^boerse/ware/([0-9]+)(?:-[^/]*)?/?$', 'index.php?pagename=boerse&sw_ware=$matches[1]', 'top');
    add_rewrite_rule('^boerse/haeuser/?$', 'index.php?pagename=boerse&sw_bo_view=haeuser', 'top');
    add_rewrite_rule('^boerse/angebote/?$', 'index.php?pagename=boerse&sw_bo_view=angebote', 'top');
    add_rewrite_rule('^boerse/wolf/([^/]+)/?$', 'index.php?pagename=boerse&sw_bo_wolf=$matches[1]', 'top');
    if (get_option('sw_bo_rw') !== '4') {
        flush_rewrite_rules(false);
        update_option('sw_bo_rw', '4', false);
    }
}, 20);
add_filter('query_vars', fn($v) => array_merge($v, ['sw_ware', 'sw_bo_view', 'sw_bo_wolf']));

function sw_bo_wolf_name(): string {
    $n = (string) (get_query_var('sw_bo_wolf') ?: ($_GET['wolf'] ?? ''));
    return $n === '' ? '' : ucfirst(strtolower(sanitize_text_field(rawurldecode($n))));
}

function sw_bo_wolf_url(string $name): string {
    return home_url('/boerse/wolf/' . rawurlencode($name) . '/');
}

function sw_bo_houses_view(): bool {
    return get_query_var('sw_bo_view') === 'haeuser' || (($_GET['ansicht'] ?? '') === 'haeuser');
}

/** Reiter „Angebote“: die frühere Auktionshaus-Seite (alle laufenden Angebote mit Filtern, Gildenmodus) */
function sw_bo_angebote_view(): bool {
    return get_query_var('sw_bo_view') === 'angebote';
}

// Die alte Seite /auktionshaus/ leitet samt Filtern (?ware=, ?q=, Gildenmodus …) auf den Reiter weiter
add_action('template_redirect', function () {
    if (!is_page('auktionshaus')) return;
    $args = array_map(fn($v) => is_string($v) ? sanitize_text_field(wp_unslash($v)) : '', $_GET);
    wp_safe_redirect(add_query_arg(array_filter($args, fn($v) => $v !== ''), home_url('/boerse/angebote/')), 302);
    exit;
});

/** Reiter oben auf der Börse */
function sw_bo_tabs(string $aktiv): string {
    $t = ['uebersicht' => ['Übersicht', '/boerse/'], 'angebote' => ['Angebote', '/boerse/angebote/'], 'haeuser' => ['Wölfe der Beutebucht', '/boerse/haeuser/']];
    if (function_exists('sw_sw_on') && !sw_sw_on('auktionshaus')) unset($t['angebote']);
    $h = '<nav class="gz-bo-nav" aria-label="Börse">';
    foreach ($t as $k => [$lbl, $url]) $h .= '<a href="' . esc_url(home_url($url)) . '"' . ($k === $aktiv ? ' aria-current="page"' : '') . '>' . esc_html($lbl) . '</a>';
    return $h . '</nav>';
}

function sw_bo_ware_id(): int {
    return (int) (get_query_var('sw_ware') ?: ($_GET['ware'] ?? 0));
}

function sw_bo_url(int $item, string $name = ''): string {
    $slug = $name !== '' ? sanitize_title(remove_accents($name)) : '';
    return home_url('/boerse/ware/' . $item . ($slug !== '' ? '-' . $slug : '') . '/');
}

/** Absprung ins Auktionshaus, vorgefiltert auf genau diese Ware (optional ein Haus), billigste zuerst. */
function sw_bo_ah_url(int $item, string $name, int $house = 0): string {
    return add_query_arg(array_filter(['ware' => $item, 'q' => $name, 'haus' => $house ?: null, 'sort' => 'preis']), home_url('/boerse/angebote/'));
}

add_action('wp_enqueue_scripts', function () {
    if (is_page('charakter') && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-zahlen', sw_sw_asset('zahlen.css'), [], null);
    }
    if (is_page('boerse') && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-zahlen', sw_sw_asset('zahlen.css'), [], null);
        wp_enqueue_script('sw-boerse-viewer', sw_sw_asset('boerse-viewer.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
        wp_localize_script('sw-boerse-viewer', 'SW_BO_VIEW', ['api' => rest_url('sw/v1/boerse/reihe')]);
        if (sw_bo_ware_id()) {
            wp_enqueue_script('sw-itemtip', home_url('/karte-app/itemtip.js'), [], '20261115-sell', true);
            wp_enqueue_script('sw-boerse', sw_sw_asset('boerse.js'), ['sw-itemtip'], null, true);
        }
    }
});

// Seitentitel = Name der Ware
function sw_bo_title(): ?string {
    static $t = false;
    if ($t !== false) return $t;
    $id = sw_bo_ware_id();
    if (!$id || !function_exists('sw_lm_connect')) return $t = null;
    $c = get_transient('sw_bo_w_' . $id);
    if (is_array($c) && !empty($c['info']['name'])) return $t = $c['info']['name'];
    $db = sw_lm_connect();
    if (!$db) return $t = null;
    $i = sw_bo_items($db, [$id]);
    mysqli_close($db);
    return $t = ($i[$id]['name'] ?? null);
}
add_filter('document_title_parts', function ($parts) {
    if (is_page('boerse') && ($w = sw_bo_wolf_name()) !== '') $parts['title'] = $w . ' – Wolf der Beutebucht';
    elseif (is_page('boerse') && sw_bo_houses_view()) $parts['title'] = 'Rothschild gegen Preismauerer – Wölfe der Beutebucht';
    elseif (is_page('boerse') && sw_bo_angebote_view()) $parts['title'] = 'Angebote im Auktionshaus – Börse von Azeroth';
    elseif (is_page('boerse') && ($n = sw_bo_title())) $parts['title'] = $n . ' – Kurs, Chart & Angebote';
    return $parts;
});
add_filter('render_block_core/post-title', function ($html) {
    $post = get_post();
    if ($post && $post->post_name === 'boerse' && ($w = sw_bo_wolf_name()) !== '') return preg_replace('/>([^<]*)<\/h1>/', '>' . esc_html($w) . '</h1>', $html, 1);
    if ($post && $post->post_name === 'boerse' && sw_bo_houses_view()) return preg_replace('/>([^<]*)<\/h1>/', '>Rothschild gegen Preismauerer</h1>', $html, 1);
    if ($post && $post->post_name === 'boerse' && sw_bo_angebote_view()) return preg_replace('/>([^<]*)<\/h1>/', '>Angebote im Auktionshaus</h1>', $html, 1);
    if (!$post || $post->post_name !== 'boerse' || !($n = sw_bo_title())) return $html;
    return preg_replace('/>([^<]*)<\/h1>/', '>' . esc_html($n) . '</h1>', $html, 1);
});

function sw_bo_median(array $v): float {
    sort($v, SORT_NUMERIC);
    $c = count($v);
    if (!$c) return 0.0;
    $m = intdiv($c, 2);
    return $c % 2 ? (float) $v[$m] : ((float) $v[$m - 1] + (float) $v[$m]) / 2;
}

/** Cron: eine Messung pro Stunde (erneuter Lauf in derselben Stunde überschreibt). */
function sw_bo_sample(): array {
    global $wpdb;
    if (!function_exists('sw_lm_connect')) return [];
    sw_bo_install();
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $res = @mysqli_query($db, "SELECT ii.itemEntry, ii.count, ah.buyoutprice FROM {$n['char']}.auctionhouse ah
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ah.buyoutprice > 0");
    $by = [];
    $offers = 0;
    $total = 0;
    while ($res && ($r = mysqli_fetch_row($res))) {
        $cnt = max(1, (int) $r[1]);
        $by[(int) $r[0]][] = [(int) $r[2] / $cnt, $cnt];
        $offers++;
        $total += (int) $r[2];
    }
    mysqli_close($db);
    if (!$offers) return ['offers' => 0];
    $hour = intdiv(time(), 3600) * 3600;

    $stats = [];
    foreach ($by as $item => $list) {
        $p = array_column($list, 0);
        $stats[$item] = ['n' => count($list), 'qty' => array_sum(array_column($list, 1)), 'median' => (int) round(sw_bo_median($p)),
            'min' => (int) round(min($p))];
    }
    $korb = sw_bo_korb();
    $keep = array_filter($stats, fn($s, $item) => $s['n'] >= SW_BO_MIN_OFFERS || isset($korb[$item]), ARRAY_FILTER_USE_BOTH);
    uasort($keep, fn($a, $b) => $b['n'] <=> $a['n']);
    $keep = array_slice($keep, 0, SW_BO_MAX_ITEMS + SW_BO_BASKET_SIZE, true);
    $vals = [];
    foreach ($keep as $item => $s) {
        $vals[] = $wpdb->prepare('(%d,%d,%d,%d,%d,%d)', $hour, $item, $s['n'], $s['qty'], $s['median'], $s['min']);
    }
    foreach (array_chunk($vals, 250) as $chunk) {
        $wpdb->query('INSERT INTO ' . sw_bo_t('prices') . ' (hour,item,n,qty,median,minp) VALUES ' . implode(',', $chunk)
            . ' ON DUPLICATE KEY UPDATE n = VALUES(n), qty = VALUES(qty), median = VALUES(median), minp = VALUES(minp)');
    }
    $wpdb->query($wpdb->prepare('INSERT INTO ' . sw_bo_t('hours') . ' (hour,offers,items,total) VALUES (%d,%d,%d,%d)
        ON DUPLICATE KEY UPDATE offers = VALUES(offers), items = VALUES(items), total = VALUES(total)',
        $hour, $offers, count($stats), $total));
    $old = time() - SW_BO_KEEP_DAYS * DAY_IN_SECONDS;
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_bo_t('prices') . ' WHERE hour < %d', $old));
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_bo_t('hours') . ' WHERE hour < %d', $old));
    // Kurse aus den Verkäufen fortschreiben, Gold-Index neu rechnen
    $sold = sw_bo_kurs_update();
    $idx = sw_bo_gold_rebuild();
    foreach (['sw_bo_data', 'sw_bo_market', 'sw_bo_kennzahlen', 'sw_bo_werk'] as $t) delete_transient($t);
    if (function_exists('sw_bo_house_sample')) sw_bo_house_sample($hour);
    return ['hour' => $hour, 'offers' => $offers, 'items' => count($stats), 'stored' => count($vals), 'sold' => $sold, 'idx' => $idx];
}

// ---------------------------------------------------------------- Kurs aus echten Verkäufen (18.11.2026)
/*
 * Quelle: acore_characters.sw_ah_verkauf – jeder abgeschlossene Verkauf mit dem tatsächlich bezahlten Preis
 * (Trigger auf die Auktionspost, sql/characters/2026-11-18-ah-verkauf.sql). Kurs einer Ware = Median der Stückpreise
 * ihrer letzten SW_BO_KURS_N Verkäufe in allen drei Häusern: ein einzelner Ausreißer verschiebt ihn nicht.
 * {prefix}sw_bo_kurs: eine Zeile je Ware und Stunde mit Verkäufen (Kurs danach, Verkäufe, Stück, Umsatz);
 * dazwischen gilt der letzte Kurs weiter. Gold-Index und Teilindizes rechnen nur damit, nicht mit Angeboten.
 */
const SW_BO_KURS_N = 5;
const SW_BO_KURS_VER = '3';         // erhöhen = Kurs-Tabelle beim nächsten Lauf komplett neu aus sw_ah_verkauf
                                     // 2: Median beginnt an der ersten Marktreform neu (18.11.2026)
const SW_BO_KORB_KLASSEN = [0, 5, 7];  // Warenkorb: Verbrauchbares, Reagenzien, Handwerkswaren
const SW_BO_KORB_DECKEL = 0.10;     // keine Ware trägt mehr als 10 % zum Wert des Warenkorbs bei

/**
 * Beginn der Indexreihen: die erste Marktreform (volle Stunde). Davor kaufte fast nur das Handelskontor zu eigenen,
 * niedrigen Preisen an – das ist kein Marktpreis und wäre als Ausgangswert (100) verzerrt. 0 = keine Reform bekannt.
 */
function sw_bo_index_start(): int {
    $t = (int) get_option('sw_bo_reform', 0);
    return $t ? intdiv($t, 3600) * 3600 : 0;
}

/** Schreibt die Kurs-Tabelle fort (neue Verkäufe der letzten Stunden). Rückgabe: Zahl der verarbeiteten Verkäufe. */
function sw_bo_kurs_update(bool $full = false): int {
    global $wpdb;
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return 0;
    $n = sw_lm_db_names();
    $V = $n['char'] . '.sw_ah_verkauf';
    $K = sw_bo_t('kurs');
    $full = $full || get_option('sw_bo_kurs_ver') !== SW_BO_KURS_VER;
    $now = time();
    $keep = intdiv($now - SW_BO_KEEP_DAYS * DAY_IN_SECONDS, 3600) * 3600;
    // späte Post und Läufe in derselben Stunde: die letzten drei Stunden immer neu
    $fromHour = $full ? $keep : max($keep, intdiv((int) get_option('sw_bo_kurs_bis', 0), 3600) * 3600 - 3 * 3600);
    $items = null;
    if (!$full) {
        $r = @mysqli_query($db, "SELECT DISTINCT entry FROM $V WHERE zeit >= $fromHour");
        if (!$r) { mysqli_close($db); return 0; }          // Tabelle fehlt noch (SQL nicht eingespielt)
        $items = array_map(fn($x) => (int) $x[0], mysqli_fetch_all($r));
        if (!$items) { mysqli_close($db); update_option('sw_bo_kurs_bis', $now, false); return 0; }
    }
    // Vorlauf: die letzten Verkäufe vor $fromHour gehören in den Median
    $res = @mysqli_query($db, "SELECT entry, zeit, menge, preis FROM $V WHERE zeit >= " . ($keep - 30 * DAY_IN_SECONDS)
        . ($items !== null ? ' AND entry IN (' . implode(',', $items) . ')' : '') . ' ORDER BY entry, zeit');
    if (!$res) { mysqli_close($db); return 0; }
    $rows = [];
    $cnt = 0;
    $item = -1; $last = []; $acc = null; $pt = 0;
    // An der ersten Marktreform beginnt der Median neu: Kurse danach mischen keine Händler-Ankaufspreise von davor
    // (die Verkäufe selbst zählen weiter für Umsatz und Stückzahl)
    $reform = (int) get_option('sw_bo_reform', 0);
    $flush = function () use (&$acc, &$rows, &$last, &$item, $fromHour) {
        if ($acc && $acc['h'] >= $fromHour) {
            $rows[] = sprintf('(%d,%d,%d,%d,%d,%d)', $acc['h'], $item, (int) round(sw_bo_median($last)), $acc['n'], $acc['q'], $acc['u']);
        }
        $acc = null;
    };
    while ($r = mysqli_fetch_row($res)) {
        [$e, $t, $m, $p] = [(int) $r[0], (int) $r[1], max(1, (int) $r[2]), (int) $r[3]];
        if ($e !== $item) { $flush(); $item = $e; $last = []; $pt = 0; }
        $h = intdiv($t, 3600) * 3600;
        if ($acc && $acc['h'] !== $h) $flush();   // erst die angefangene Stunde schreiben, dann den Reform-Schnitt (sonst Kurs 0, Nachttest Ö1)
        if ($reform && $t >= $reform && $pt < $reform) $last = [];
        $pt = $t;
        $acc ??= ['h' => $h, 'n' => 0, 'q' => 0, 'u' => 0];
        $last[] = $p / $m;
        if (count($last) > SW_BO_KURS_N) array_shift($last);
        $acc['n']++; $acc['q'] += $m; $acc['u'] += $p;
        if ($h >= $fromHour) $cnt++;
    }
    $flush();
    mysqli_close($db);
    if ($full) $wpdb->query("DELETE FROM $K");
    else $wpdb->query($wpdb->prepare("DELETE FROM $K WHERE hour >= %d AND item IN (" . implode(',', $items) . ')', $fromHour));
    foreach (array_chunk($rows, 400) as $chunk) {
        $wpdb->query("INSERT INTO $K (hour,item,kurs,sold,qty,umsatz) VALUES " . implode(',', $chunk)
            . ' ON DUPLICATE KEY UPDATE kurs = VALUES(kurs), sold = VALUES(sold), qty = VALUES(qty), umsatz = VALUES(umsatz)');
    }
    $wpdb->query($wpdb->prepare("DELETE FROM $K WHERE hour < %d", $keep));
    update_option('sw_bo_kurs_bis', $now, false);
    if ($full) update_option('sw_bo_kurs_ver', SW_BO_KURS_VER, false);
    // Zweite Marktreform: der erste Lauf mit echten Verkaufspreisen hält ihren Zeitpunkt fest (add_option: nur einmal)
    if ($full) add_option('sw_bo_reform2', $now, '', false);
    return $cnt;
}

/**
 * Marktreformen für Diagramm-Marker und Redaktionsfakten: [['t' => Zeit, 'titel' => …, 'fakt' => …], …]
 *  1. sw_bo_reform  – Handelskontor verkauft zu Marktpreisen (15.11.2026)
 *  2. sw_bo_reform2 – Kurse und Gold-Index aus echten Verkaufspreisen statt aus Angeboten (18.11.2026)
 */
function sw_bo_reformen(): array {
    $r = [];
    if ($t = (int) get_option('sw_bo_reform', 0)) {
        $r[] = ['t' => $t, 'titel' => 'Marktreform: Handelskontor verkauft zu Marktpreisen',
            'fakt' => 'Seit ' . wp_date('j. F', $t) . ' verlangt das Handelskontor (der Großhändler im Auktionshaus) keine Fantasiepreise mehr, '
                . 'sondern marktübliche; die Händler richten sich nach Angebot und Nachfrage.'];
    }
    if ($t = (int) get_option('sw_bo_reform2', 0)) {
        $r[] = ['t' => $t, 'titel' => 'Zweite Marktreform: Kurse aus echten Verkäufen',
            'fakt' => 'Seit ' . wp_date('j. F', $t) . ' rechnet die Börse Kurse und Gold-Index aus dem, was Käufer wirklich bezahlt haben, '
                . 'statt aus den Preisschildern der Angebote; alle Kurse seit dem 10. November wurden damit neu berechnet.'];
    }
    return $r;
}

/**
 * Kapitel-, Akt- und Zeitalterwechsel für Diagramm-Marker (21.11.2026): [['t' => Zeit, 'stufe' => kapitel|akt|zeitalter, 'text' => …], …]
 * Das erste Kapitel beginnt mit dem Weltbeginn (Stunde Null), jedes weitere mit einem geglückten Wechsel (sw_erw_verlauf,
 * features/erweiterung.php); Titel aus lua_scripts/Wissensdatenbank/Kapitel.lua (sw_gs_kapitel). Wie im Zeitstrahl.
 */
function sw_bo_kapitel_marker(): array {
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    // Neubeginn auf einer früheren Phase (werkzeuge/sw-erweiterung.sh neubeginn, z. B. der „Big Bang“ am 21.11.2026 auf
    // Live: alles über Stufe 19 gelöscht, Prolog 1_19): Option sw_erw_neubeginn = [['zeit', 'von', 'nach', 'titel'], …]
    $nb = array_values(array_filter((array) get_option('sw_erw_neubeginn', []), fn($e) => !empty($e['zeit']) && !empty($e['nach'])));
    if (!function_exists('sw_gs_kapitel')) {   // ohne Kapitel (vor dem Kapitel-Release): nur der Neubeginn
        foreach ($nb as $e) $c[] = ['t' => (int) $e['zeit'], 'stufe' => 'neubeginn', 'text' => (string) ($e['titel'] ?? 'Neubeginn')];
        return $c;
    }
    $alle = sw_gs_kapitel();
    $v = array_values(array_filter((array) get_option('sw_erw_verlauf', []),
        fn($e) => !empty($e['zeit']) && !empty($e['nach']) && (int) $e['zeit'] >= $wb));
    foreach ($nb as $e) if ((int) $e['zeit'] >= $wb) $v[] = $e + ['neu' => true];
    usort($v, fn($a, $b) => (int) $a['zeit'] <=> (int) $b['zeit']);
    $folge = [];
    $start = (string) ($v[0]['von'] ?? (function_exists('sw_wg_phase') ? (sw_wg_phase()['raw'] ?? '') : ''));
    if ($wb > 0 && $start !== '') $folge[] = [$wb, $start, true, ''];
    foreach ($v as $e) $folge[] = [(int) $e['zeit'], (string) $e['nach'], false, !empty($e['neu']) ? (string) ($e['titel'] ?? 'Neubeginn') : ''];
    $ZEIT = ['Classic', 'The Burning Crusade', 'Wrath of the Lich King'];
    $vorher = null;
    foreach ($folge as [$t, $ph, $beginn, $neu]) {
        $k = $alle[$ph] ?? null;
        if (!$k) continue;
        $kopf = ($k['nr'] ? 'Kapitel ' . $k['nr'] . ': ' : '') . $k['titel'];
        if ($neu !== '') {
            $c[] = ['t' => $t, 'stufe' => 'neubeginn', 'text' => $neu . ' · ' . ($k['akt_label'] !== '' ? $k['akt_label'] . ', ' : '') . $kopf];
            $vorher = $k;
            continue;
        }
        if (!$vorher || $vorher['zeitalter'] !== $k['zeitalter']) {
            $stufe = 'zeitalter';
            $text = ($beginn ? 'Weltbeginn' : 'Neues Zeitalter') . ' – ' . $ZEIT[$k['zeitalter']] . ($k['akt_label'] !== '' ? ', ' . $k['akt_label'] : '') . ' · ' . $kopf;
        } elseif ($vorher['akt'] !== $k['akt'] || $vorher['hat_akt'] !== $k['hat_akt']) {
            $stufe = 'akt';
            $text = 'Neuer Akt – ' . ($k['akt_label'] !== '' ? $k['akt_label'] : $ZEIT[$k['zeitalter']]) . ' · ' . $kopf;
        } else {
            $stufe = 'kapitel';
            $text = 'Neues Kapitel – ' . $kopf;
        }
        $c[] = ['t' => $t, 'stufe' => $stufe, 'text' => $text];
        $vorher = $k;
    }
    return $c;
}

/** Senkrechte Kapitel-Linien für die kleinen Diagramme (sw_bo_svg_multi): gold, Zeitalter/Akt kräftiger, mit Tooltip. */
function sw_bo_kapitel_linien(int $from, int $to, callable $x, int $T, int $y1): string {
    $s = '';
    foreach (sw_bo_kapitel_marker() as $m) {
        if ($m['t'] < $from || $m['t'] > $to) continue;
        $xx = round($x($m['t']), 1);
        $s .= '<line class="gz-kapitel is-' . esc_attr($m['stufe']) . '" x1="' . $xx . '" x2="' . $xx . '" y1="' . $T . '" y2="' . $y1 . '"><title>'
            . esc_html(wp_date('j. M, G:i', $m['t']) . ' – ' . $m['text']) . '</title></line>';
    }
    return $s;
}

/** Kurs je Ware zum Zeitpunkt $T (0 = jetzt): [item => ['k' => Kurs, 'h' => Stunde des letzten Verkaufs]] */
function sw_bo_kurs_at(int $T = 0, ?array $items = null): array {
    global $wpdb;
    $K = sw_bo_t('kurs');
    $w = ($T ? $wpdb->prepare(' AND hour <= %d', $T) : '') . ($items !== null ? ' AND item IN (' . (implode(',', array_map('intval', $items)) ?: '0') . ')' : '');
    $out = [];
    foreach ($wpdb->get_results("SELECT k.item, k.kurs, k.hour FROM $K k JOIN (SELECT item, MAX(hour) AS h FROM $K WHERE 1 $w GROUP BY item) m
        ON m.item = k.item AND m.h = k.hour", ARRAY_N) as [$it, $k, $h]) $out[(int) $it] = ['k' => (int) $k, 'h' => (int) $h];
    return $out;
}

/** Kursverlauf einer Ware als Stufen [[t, Kurs], …] ab $since (Startwert = letzter Kurs davor), bis $to. */
function sw_bo_kurs_series(int $item, int $since, int $to): array {
    global $wpdb;
    $K = sw_bo_t('kurs');
    // stündliche Punkte (die Diagramme unterbrechen die Linie bei Lücken): bis zum nächsten Verkauf gilt der alte Kurs
    $k = $wpdb->get_var($wpdb->prepare("SELECT kurs FROM $K WHERE item = %d AND hour < %d ORDER BY hour DESC LIMIT 1", $item, $since));
    $k = $k !== null ? (float) $k : null;
    $chg = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT hour, kurs FROM $K WHERE item = %d AND hour >= %d ORDER BY hour", $item, $since), ARRAY_N) as [$h, $v]) $chg[(int) $h] = (float) $v;
    $pts = [];
    for ($h = intdiv($since, 3600) * 3600; $h < $to; $h += 3600) {
        if (isset($chg[$h])) $k = $chg[$h];
        if ($k !== null) $pts[] = [$h + 1800, $k];
    }
    return $pts;
}

/**
 * Verkettete Indexreihe (Start = 100) über $hours aus Kurszeilen [[hour, item, kurs], …] (nach Stunde sortiert).
 * $w = Warenkorb [item => Menge] (Laspeyres: Wert des Korbs zu jetzigen Kursen gegen vorher) oder null (Jevons:
 * mittlere Preisveränderung, jede Ware gleich). Eine Ware zählt erst ab ihrem zweiten Kurs; unglaubwürdige Sprünge
 * (über ×4 / unter ¼) verschieben den Index nicht.
 * $start: Reihe beginnt in dieser Stunde mit 100, Kurse davor zählen nicht (0 = ab der ersten Stunde).
 * Laspeyres mit Deckel: jede Ware geht höchstens mit SW_BO_KORB_DECKEL ihres Werts in die Veränderung ein,
 * sonst bestimmt eine teure, viel verkaufte Ware (Echtsilberbarren: 56 % des Korbwerts) den ganzen Index.
 */
function sw_bo_kurs_index(array $rows, array $hours, ?array $w = null, int $start = 0): array {
    $cur = []; $lvl = 100.0; $out = []; $i = 0; $nr = count($rows);
    foreach ($hours as $h) {
        if ($h < $start) continue;
        $base = count($cur); $logs = 0.0; $rel = [];
        $prev = $cur;
        for (; $i < $nr && $rows[$i][0] <= $h; $i++) {
            [$rh, $it, $k] = $rows[$i];
            if ($rh < $start || $k <= 0 || ($w !== null && empty($w[$it]))) continue;
            if (isset($prev[$it])) {
                $r = $k / $prev[$it];
                if (sw_bo_sane($r)) { if ($w === null) $logs += log($r); else $rel[$it] = $r; }
            }
            $cur[$it] = $k;
        }
        if ($w === null) { if ($base > 0) $lvl *= exp($logs / $base); }
        elseif ($rel && $prev) {
            // Wertanteile vor dieser Stunde, gedeckelt; Veränderung = Σ Anteil × (Kursverhältnis − 1)
            $s = [];
            foreach ($prev as $it => $k) $s[$it] = $w[$it] * $k;
            $s = sw_bo_deckeln($s, SW_BO_KORB_DECKEL);
            $d = 0.0;
            foreach ($rel as $it => $r) $d += ($s[$it] ?? 0.0) * ($r - 1.0);
            $lvl *= 1.0 + $d;
        }
        $out[] = [(int) $h, round($lvl, 2)];
    }
    return $out;
}

/** Anteile (beliebige positive Werte) auf Summe 1 bringen, kein Anteil über $cap; der Überschuss geht anteilig an die übrigen. */
function sw_bo_deckeln(array $v, float $cap): array {
    $n = count($v);
    $sum = array_sum($v);
    if (!$n || $sum <= 0) return [];
    $cap = max($cap, 1.0 / $n);
    $fix = [];
    for ($runde = 0; $runde < $n; $runde++) {
        $rest = 1.0 - $cap * count($fix);
        $frei = array_diff_key($v, $fix);
        $fs = array_sum($frei);
        $neu = false;
        foreach ($frei as $k => $x) {
            if ($fs > 0 && $x / $fs * $rest > $cap + 1e-12) { $fix[$k] = true; $neu = true; }
        }
        if (!$neu) break;
    }
    $rest = 1.0 - $cap * count($fix);
    $frei = array_diff_key($v, $fix);
    $fs = array_sum($frei);
    $out = [];
    foreach ($v as $k => $x) $out[$k] = isset($fix[$k]) ? $cap : ($fs > 0 ? $x / $fs * $rest : 0.0);
    return $out;
}

/**
 * Warenkorb des Gold-Index: die 30 meistverkauften Handelswaren (Verbrauchbares, Reagenzien, Handwerkswaren),
 * gewichtet nach verkaufter Stückzahl. Wird einmal festgelegt (sobald es genug Verkäufe gibt) und bleibt dann gleich.
 */
function sw_bo_korb(): array {
    $o = get_option('sw_bo_korb');
    if (is_array($o) && !empty($o['items'])) return $o['items'];
    global $wpdb;
    $K = sw_bo_t('kurs');
    $cand = $wpdb->get_results("SELECT item, SUM(sold) AS s, SUM(qty) AS q FROM $K GROUP BY item HAVING s >= 3 ORDER BY s DESC LIMIT 200", ARRAY_A);
    if (count($cand) < 10 || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $cls = [];
    foreach (sw_lm_rows($db, "SELECT entry, class FROM {$n['world']}.item_template WHERE entry IN (" . implode(',', array_map(fn($r) => (int) $r['item'], $cand)) . ')') as $r) {
        $cls[(int) $r['entry']] = (int) $r['class'];
    }
    mysqli_close($db);
    $items = [];
    foreach ($cand as $r) {
        if (!in_array($cls[(int) $r['item']] ?? -1, SW_BO_KORB_KLASSEN, true)) continue;
        $items[(int) $r['item']] = (int) $r['q'];
        if (count($items) >= SW_BO_BASKET_SIZE) break;
    }
    if (count($items) < 10) return [];
    update_option('sw_bo_korb', ['zeit' => time(), 'items' => $items], false);
    return $items;
}

/** Gold-Index für alle gemessenen Stunden neu rechnen (hours.idx). Rückgabe: aktueller Stand. */
function sw_bo_gold_rebuild(): ?float {
    global $wpdb;
    $korb = sw_bo_korb();
    $T = sw_bo_t('hours');
    $hours = array_map('intval', $wpdb->get_col("SELECT hour FROM $T ORDER BY hour"));
    if (!$korb || !$hours) return null;
    $rows = array_map(fn($r) => [(int) $r[0], (int) $r[1], (int) $r[2]], $wpdb->get_results('SELECT hour, item, kurs FROM ' . sw_bo_t('kurs')
        . ' WHERE item IN (' . implode(',', array_keys($korb)) . ') ORDER BY hour', ARRAY_N));
    $start = sw_bo_index_start();
    $pts = sw_bo_kurs_index($rows, $hours, $korb, $start);
    // vor dem Start (erste Marktreform) gibt es keinen Gold-Index
    if ($start) $wpdb->query($wpdb->prepare("UPDATE $T SET idx = NULL WHERE hour < %d", $start));
    foreach (array_chunk($pts, 300) as $chunk) {
        $case = implode(' ', array_map(fn($p) => sprintf('WHEN %d THEN %.2F', $p[0], $p[1]), $chunk));
        $wpdb->query("UPDATE $T SET idx = CASE hour $case END WHERE hour IN (" . implode(',', array_column($chunk, 0)) . ')');
    }
    return $pts ? (float) end($pts)[1] : null;
}

/** Verkäufe je Tag (letzte $days Tage): [Tagesbeginn => ['n' => Verkäufe, 'u' => Umsatz in Kupfer]] */
function sw_bo_umsatz_tage(int $days = 14): array {
    global $wpdb;
    $tz = wp_timezone();
    $start = (new DateTimeImmutable('today', $tz))->modify('-' . ($days - 1) . ' days');
    $out = [];
    for ($d = $start, $i = 0; $i < $days; $i++, $d = $d->modify('+1 day')) $out[$d->getTimestamp()] = ['n' => 0, 'u' => 0];
    $keys = array_keys($out);
    foreach ($wpdb->get_results($wpdb->prepare('SELECT hour, SUM(sold), SUM(umsatz) FROM ' . sw_bo_t('kurs') . ' WHERE hour >= %d GROUP BY hour',
        $start->getTimestamp()), ARRAY_N) as [$h, $n, $u]) {
        $k = null;
        foreach ($keys as $ts) if ($ts <= (int) $h) $k = $ts;
        if ($k === null) continue;
        $out[$k]['n'] += (int) $n;
        $out[$k]['u'] += (int) $u;
    }
    return $out;
}

/** Umsatz (Balken, linke Achse) und Verkäufe (Linie, rechte Achse) je Tag: $days = [ts => ['n' => Verkäufe, 'u' => Umsatz]] */
function sw_bo_day_combo(array $days): string {
    $W = 400; $H = 160; $T = 10; $B = 20;
    $uMax = max(1, max(array_column($days, 'u'))) * 1.08;
    $nMax = max(1, max(array_column($days, 'n'))) * 1.08;
    // runde Werte links (Umsatz); rechts dieselben Höhen als Zahl der Verkäufe
    $uT = array_values(array_filter(sw_bo_ticks(0, $uMax, 3), fn($v) => $v > 0));
    $uL = sw_bo_axis_labels($uT, 'sw_bo_short');
    // rechte Achse so strecken, dass auf denselben Linien ganze, runde Verkaufszahlen stehen
    $uStep = $uT[0] ?? $uMax;
    $need = max(1.0, $nMax * $uStep / $uMax);
    $p10 = 10 ** floor(log10($need));
    $nStep = $p10 * ($need <= $p10 ? 1 : ($need <= 2 * $p10 ? 2 : ($need <= 5 * $p10 ? 5 : 10)));
    $nMax = $uMax * $nStep / $uStep;
    $nL = array_map(fn($v) => number_format_i18n((int) round($nMax * $v / $uMax)), $uT);
    $L = sw_bo_axis_width($uL, 30);
    $R = sw_bo_axis_width($nL, 20);
    $yu = fn($v) => round($T + ($H - $T - $B) * (1 - $v / $uMax), 1);
    $yn = fn($v) => round($T + ($H - $T - $B) * (1 - $v / $nMax), 1);
    $n = max(1, count($days));
    $slot = ($W - $L - $R) / $n;
    $bw = max(3, min(24, $slot * 0.6));
    $s = '<svg class="gz-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Umsatz und Verkäufe je Tag">';
    foreach ($uT as $gi => $u) {
        $y = $yu($u);
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y . '" y2="' . $y . '"/>'
            . '<text x="' . ($L - 4) . '" y="' . ($y + 4) . '" text-anchor="end">' . esc_html($uL[$gi]) . '</text>'
            . '<text x="' . ($W - $R + 4) . '" y="' . ($y + 4) . '" fill="#69CCF0">' . esc_html($nL[$gi]) . '</text>';
    }
    $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yu(0) . '" y2="' . $yu(0) . '" stroke="currentColor" opacity=".45"/>';
    $i = 0; $path = ''; $dots = '';
    foreach ($days as $ts => $x) {
        $cx = round($L + $slot * ($i + 0.5), 1);
        $tip = esc_html(wp_date('D j.n.', $ts) . ': ' . sw_bo_short($x['u']) . ' Umsatz · ' . number_format_i18n($x['n']) . ' Verkäufe'
            . ($x['n'] ? ' · Ø ' . sw_bo_short($x['u'] / $x['n']) . ' je Verkauf' : ''));
        $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . $yu($x['u']) . '" width="' . round($bw, 1) . '" height="' . max(0.5, $yu(0) - $yu($x['u']))
            . '" rx="1.5" fill="#E2B04A" opacity=".85"><title>' . $tip . '</title></rect>';
        $path .= ($i ? 'L' : 'M') . $cx . ',' . $yn($x['n']);
        $dots .= '<circle cx="' . $cx . '" cy="' . $yn($x['n']) . '" r="2.6" fill="#69CCF0"><title>' . $tip . '</title></circle>';
        if ($n <= 8 || $i % 2 === ($n - 1) % 2) $s .= '<text x="' . $cx . '" y="' . ($H - 5) . '" text-anchor="middle">' . esc_html(wp_date('j.n.', $ts)) . '</text>';
        $i++;
    }
    return $s . '<path d="' . $path . '" fill="none" stroke="#69CCF0" stroke-width="2" stroke-linejoin="round"/>' . $dots . '</svg>';
}

/** Einfaches Balkendiagramm je Tag: $bars = [ts => Wert]; $fmt formatiert Achse und Tooltip; negative Werte rot. */
function sw_bo_day_bars(array $bars, string $label, callable $fmt, string $color = '#E2B04A', array $tips = []): string {
    $W = 400; $H = 150; $R = 6; $T = 10; $B = 20;
    $vals = array_merge([0], array_values($bars));
    $hi = max($vals); $lo = min($vals);
    if ($hi - $lo <= 0) $hi = $lo + 1;
    $pad = ($hi - $lo) * 0.08; $hi += $pad; if ($lo < 0) $lo -= $pad;
    $y = fn($v) => round($T + ($H - $T - $B) * (1 - ($v - $lo) / ($hi - $lo)), 1);
    $gv = sw_bo_ticks($lo, $hi, 4);
    $gl = sw_bo_axis_labels($gv, $fmt);
    $L = sw_bo_axis_width($gl, 34);
    $n = max(1, count($bars));
    $slot = ($W - $L - $R) / $n;
    $bw = max(3, min(26, $slot * 0.62));
    $s = '<svg class="gz-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . esc_attr($label) . '">';
    foreach ($gv as $gi => $g) {
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '"/><text x="' . ($L - 4) . '" y="' . ($y($g) + 4)
            . '" text-anchor="end">' . esc_html($gl[$gi]) . '</text>';
    }
    $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y(0) . '" y2="' . $y(0) . '" stroke="currentColor" opacity=".45"/>';
    $i = 0;
    foreach ($bars as $ts => $v) {
        $cx = $L + $slot * ($i + 0.5);
        $y1 = min($y($v), $y(0)); $h = abs($y($v) - $y(0));
        $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . $y1 . '" width="' . round($bw, 1) . '" height="' . max(0.5, $h) . '" rx="1.5" fill="'
            . ($v < 0 ? '#e0645a' : $color) . '"><title>' . esc_html(wp_date('D j.n.', $ts) . ': ' . ($tips[$ts] ?? $fmt($v))) . '</title></rect>';
        if ($n <= 8 || $i % 2 === ($n - 1) % 2) $s .= '<text x="' . round($cx, 1) . '" y="' . ($H - 5) . '" text-anchor="middle">' . esc_html(wp_date('j.n.', $ts)) . '</text>';
        $i++;
    }
    return $s . '</svg>';
}

/** Namen und Qualität (deDE, sonst Englisch). */
function sw_bo_items($db, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.SellPrice FROM {$n['world']}.item_template t
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN (" . implode(',', $ids) . ')') as $r) {
        $out[(int) $r['entry']] = ['name' => (string) $r['name'], 'q' => (int) $r['Quality'], 'sell' => (int) $r['SellPrice']];
    }
    return $out;
}

function sw_bo_data(): array {
    $c = get_transient('sw_bo_data');
    if (is_array($c)) return $c;
    if (!function_exists('sw_lm_connect')) return [];
    global $wpdb;
    sw_bo_install();
    $P = sw_bo_t('prices');
    $d = ['hours' => $wpdb->get_results('SELECT hour, offers, items, total, idx FROM ' . sw_bo_t('hours') . ' ORDER BY hour', ARRAY_A)];
    $H = (int) ($d['hours'] ? end($d['hours'])['hour'] : 0);
    $d['H'] = $H;
    $d['first'] = (int) ($d['hours'][0]['hour'] ?? 0);
    $ids = [];
    $K = sw_bo_t('kurs');
    if ($H) {
        // Meistverkaufte Waren der letzten 7 Tage mit Kurs (= Median der letzten Verkäufe) und günstigstem Angebot jetzt
        $W7 = $H - 7 * DAY_IN_SECONDS;
        $d['top'] = $wpdb->get_results($wpdb->prepare("SELECT item, SUM(sold) AS sold, SUM(qty) AS qty, SUM(umsatz) AS umsatz FROM $K WHERE hour >= %d
            GROUP BY item ORDER BY sold DESC, qty DESC LIMIT 15", $W7), ARRAY_A);
        $topIds = array_map(fn($t) => (int) $t['item'], $d['top']);
        $kNow = sw_bo_kurs_at(0, $topIds);
        $ask = $topIds ? $wpdb->get_results($wpdb->prepare("SELECT item, n, minp FROM $P WHERE hour = %d AND item IN (" . implode(',', $topIds) . ')', $H), OBJECT_K) : [];
        foreach ($d['top'] as &$t) {
            $t['kurs'] = $kNow[(int) $t['item']]['k'] ?? 0;
            $t['n'] = isset($ask[$t['item']]) ? (int) $ask[$t['item']]->n : 0;
            $t['minp'] = isset($ask[$t['item']]) ? (int) $ask[$t['item']]->minp : 0;
        }
        unset($t);
        // Gewinner & Verlierer: Kurs jetzt gegen vor 7 Tagen, nur Waren, die in der Woche verkauft wurden
        $d['R'] = $W7;
        $moved = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT item FROM $K WHERE hour > %d", $W7)));
        $d['moves'] = [];
        if ($moved) {
            $then = sw_bo_kurs_at($W7, $moved);
            $now = sw_bo_kurs_at(0, $moved);
            $rows = [];
            foreach ($then as $it => $o) {
                if (!isset($now[$it]) || $o['k'] <= 0) continue;
                $rows[] = ['item' => $it, 'now_p' => $now[$it]['k'], 'old_p' => $o['k'], 'chg' => $now[$it]['k'] / $o['k'] - 1];
            }
            $all = count($rows);
            $rows = array_values(array_filter($rows, fn($r) => sw_bo_sane(1 + $r['chg'])));
            $d['wild'] = $all - count($rows);
            $up = array_filter($rows, fn($r) => $r['chg'] > 0.0001);
            $dn = array_filter($rows, fn($r) => $r['chg'] < -0.0001);
            usort($up, fn($a, $b) => $b['chg'] <=> $a['chg']);
            usort($dn, fn($a, $b) => $a['chg'] <=> $b['chg']);
            $d['moves'] = ['up' => array_slice($up, 0, 5), 'down' => array_slice($dn, 0, 5), 'compared' => count($rows)];
            foreach (array_merge($d['moves']['up'], $d['moves']['down']) as $r) $ids[] = $r['item'];
        }
        // Kursverlauf der sechs meistverkauften Waren (7 Tage, Stufen: der Kurs ändert sich nur mit Verkäufen)
        $d['spark'] = [];
        foreach (array_slice($topIds, 0, 6) as $it) $d['spark'][$it] = sw_bo_kurs_series($it, $W7, $H + 3600);
        $ids = array_merge($ids, $topIds);
        // Verkäufe der letzten 24 Stunden
        $d['day'] = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(sold), 0) AS n, COALESCE(SUM(umsatz), 0) AS u, COUNT(DISTINCT item) AS w FROM $K WHERE hour >= %d",
            $H - DAY_IN_SECONDS + 3600), ARRAY_A);
        $d['umsatz'] = sw_bo_umsatz_tage(14);
    }
    $db = sw_lm_connect();
    if ($db) {
        $n = sw_lm_db_names();
        // teuerster Verkauf der letzten 24 Stunden
        $d['dear'] = sw_lm_rows($db, "SELECT haus AS houseid, preis AS buyoutprice, menge AS count, entry AS itemEntry, zeit FROM {$n['char']}.sw_ah_verkauf
            WHERE zeit >= " . (time() - DAY_IN_SECONDS) . " ORDER BY preis DESC LIMIT 1");
        foreach ($d['dear'] as $r) $ids[] = $r['itemEntry'];
        // Verkäufe seit der letzten Stundenmessung (SW-3: Kurse entstehen erst zur vollen Stunde)
        $d['live_n'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_ah_verkauf WHERE zeit >= " . (time() - DAY_IN_SECONDS))[0]['n'] ?? 0);
        // Umsatz nach Warengruppe (7 Tage); Handwerkswaren nach Unterklasse (Stoff, Fleisch, Metall …)
        $d['gruppen'] = [];
        $um = $H ? $wpdb->get_results($wpdb->prepare("SELECT item, SUM(umsatz) FROM $K WHERE hour >= %d GROUP BY item", $H - 7 * DAY_IN_SECONDS), ARRAY_N) : [];
        if ($um) {
            $cls = [];
            foreach (sw_lm_rows($db, "SELECT entry, class, subclass FROM {$n['world']}.item_template WHERE entry IN (" . implode(',', array_map(fn($r) => (int) $r[0], $um)) . ')') as $r) {
                $c = (int) $r['class']; $sc = (int) $r['subclass'];
                $cls[(int) $r['entry']] = $c === 7 ? (SW_BO_SUB[7][$sc] ?? 'Handwerkswaren') : (defined('SW_P_ITEMCLASS') ? (SW_P_ITEMCLASS[$c] ?? 'Sonstiges') : 'Sonstiges');
            }
            foreach ($um as [$it, $u]) {
                $g = $cls[(int) $it] ?? 'Sonstiges';
                $d['gruppen'][$g] = ($d['gruppen'][$g] ?? 0) + (int) $u;
            }
            arsort($d['gruppen']);
        }
        $d['basket'] = array_keys(sw_bo_korb());
        $d['names'] = sw_bo_items($db, array_merge($ids, $d['basket']));
        mysqli_close($db);
    }
    set_transient('sw_bo_data', $d, 10 * MINUTE_IN_SECONDS);
    return $d;
}

/** Name in Qualitätsfarbe, verlinkt auf die Seite der Ware. */
function sw_bo_name(array $d, int $item, bool $link = true): string {
    $i = $d['names'][$item] ?? ['name' => 'Gegenstand ' . $item, 'q' => 1];
    $col = defined('SW_P_QUALITY') ? (SW_P_QUALITY[$i['q']] ?? '#fff') : '#fff';
    $span = '<span style="color:' . esc_attr($col) . '">' . esc_html($i['name']) . '</span>';
    return $link ? '<a class="gz-ware" href="' . esc_url(sw_bo_url($item, $i['name'])) . '">' . $span . '</a>' : $span;
}

function sw_bo_money(int $c): string {
    if (function_exists('sw_p_money')) return sw_p_money($c);
    return number_format_i18n(intdiv($c, 10000)) . ' g ' . intdiv($c % 10000, 100) . ' s ' . ($c % 100) . ' k';
}

/** Tabellenzelle Händlerpreis (was der Händler für ein Stück zahlt) */
function sw_bo_sell_cell(array $d, int $item): string {
    $v = $d['names'][$item]['sell'] ?? null;
    return '<td class="num">' . ($v === null ? '–' : ($v > 0 ? sw_bo_money((int) $v) : '<span class="sw-muted" title="Der Händler nimmt diese Ware nicht">nimmt er nicht</span>')) . '</td>';
}

/** Gold als Text ohne Münzen: „1 g 15 s“, „9 s 93 k“, „93 Kupfer“ */
function sw_bo_money_text(float $c): string {
    $neg = $c < 0 ? '−' : '';
    $c = (int) round(abs($c));
    if ($c >= 10000) return $neg . number_format_i18n(intdiv($c, 10000)) . ' g' . ($c % 10000 >= 100 ? ' ' . intdiv($c % 10000, 100) . ' s' : '');
    if ($c >= 100) return $neg . intdiv($c, 100) . ' s' . ($c % 100 ? ' ' . ($c % 100) . ' k' : '');
    return $neg . $c . ' Kupfer';
}

/** Achsenbeschriftung: Kurzform – doppelte Beschriftungen bei Geldbeträgen werden ausführlich geschrieben. */
function sw_bo_axis_labels(array $vals, callable $fmt): array {
    $l = array_map($fmt, $vals);
    if (count(array_unique($l)) < count($l) && preg_match('/ (g|s|Kupfer)$/', (string) end($l))) $l = array_map('sw_bo_money_text', $vals);
    if ($l && count(preg_grep('/,0(?!\d)/', $l)) === count($l)) $l = preg_replace('/,0(?!\d)/', '', $l);   // runde Werte: „180“ statt „180,0“
    foreach ($vals as $i => $v) if (abs($v) < 1e-9) $l[$i] = '0';   // Nulllinie ohne Einheit (nicht „0 Kupfer“)
    return $l;
}

/**
 * Runde Achsenwerte (1-2-5 × 10^n) zwischen $lo und $hi, etwa $n Stück; die 0 ist dabei, wenn sie im Bereich liegt.
 * In Kupfer ergibt das glatte Beträge: 5 s, 20 s, 1 g, 2 g, 5 g … (nicht 12,5 g / 1,5 g / −80.926 Kupfer).
 */
function sw_bo_ticks(float $lo, float $hi, int $n = 4, float $minStep = 0.0): array {
    $p = 10 ** floor(log10(max($hi - $lo, 1e-9) / max(1, $n)));
    $step = 10 * $p;
    $count = fn($st) => floor($hi / $st + 1e-9) - ceil($lo / $st - 1e-9) + 1;
    foreach ([1, 2, 5] as $m) if ($count($m * $p) <= $n) { $step = $m * $p; break; }   // kleinster Schritt mit höchstens $n Linien
    $step = max($minStep, $step);
    $out = [];
    for ($v = ceil($lo / $step - 1e-9) * $step; $v <= $hi + 1e-9 * $step; $v += $step) $out[] = abs($v) < $step * 1e-6 ? 0.0 : round($v, 6);
    return $out;
}

/** Linker Rand eines Diagramms nach der längsten Achsenbeschriftung ($px = Breite je Zeichen in viewBox-Einheiten). */
function sw_bo_axis_width(array $labels, int $min, float $px = 8.2): int {
    return max($min, (int) ceil(max(array_map('mb_strlen', $labels ?: [''])) * $px) + 10);
}

/** Kurzform für Achsen: 12,5 g · 40 s · 7 Kupfer, negativ mit „−“ */
function sw_bo_short(float $c): string {
    if ($c < 0) return '−' . sw_bo_short(-$c);
    if ($c >= 10000) return number_format_i18n($c / 10000, $c >= 1000000 || fmod(round($c / 10000, 1), 1) == 0 ? 0 : 1) . ' g';   // „10 g“, nicht „10,0 g“
    if ($c >= 100) return number_format_i18n($c / 100, 0) . ' s';
    return number_format_i18n($c, 0) . ' Kupfer';  // nicht „k“ – das läse sich wie „tausend“
}

function sw_bo_pct(float $f): string {
    $s = ($f > 0 ? '+' : '') . number_format_i18n($f * 100, abs($f) < 0.1 ? 1 : 0) . ' %';
    return '<span class="' . ($f > 0 ? 'gz-up' : ($f < 0 ? 'gz-down' : '')) . '">' . esc_html($s) . '</span>';
}

/** Liniendiagramm mit freier Y-Achse. $pts = [[ts, wert], …] */
function sw_bo_svg(array $pts, int $from, int $to, string $color, string $label, callable $fmt, int $W = 400, int $H = 170, ?float $base = null): string {
    return sw_bo_svg_multi([['pts' => $pts, 'color' => $color]], $from, $to, $label, $fmt, $W, $H, $base);
}

/**
 * Liniendiagramm mit mehreren Reihen ($series = [['pts' => [[ts, wert], …], 'color' => '#…', 'dash' => bool], …]),
 * optional Balken unten ($bars = [[ts, wert], …], z. B. Zahl der Angebote). $geo erhält die Achsen für das Fadenkreuz (boerse.js).
 */
function sw_bo_svg_multi(array $series, int $from, int $to, string $label, callable $fmt, int $W = 400, int $H = 170, ?float $base = null,
        array $bars = [], ?array &$geo = null, ?callable $fmtR = null): string {
    // Reihen mit 'r' => true gehören zur rechten Achse ($fmtR); ihre Null liegt auf der Höhe von $base links
    $R = 8; $T = 10; $B = 22;
    $barH = $bars ? (int) round(($H - $T - $B) * 0.2) : 0;
    $vals = [];
    $valsR = [];
    foreach ($series as $se) foreach ($se['pts'] as $p) { if (!empty($se['r']) && $fmtR) $valsR[] = (float) $p[1]; else $vals[] = (float) $p[1]; }
    if ($base !== null) $vals[] = $base;
    $lo = $vals ? min($vals) : 0; $hi = $vals ? max($vals) : 1;
    // Mindestspanne ±4 % um den Wert: kleine Schwankungen (59 → 60 s) sehen nicht wie Abstürze aus
    $minSpan = max(abs($hi), abs($lo)) * 0.08;
    if ($hi - $lo < $minSpan) { $c = ($hi + $lo) / 2; $lo = $c - $minSpan / 2; $hi = $c + $minSpan / 2; }
    if ($hi - $lo < 1e-9) { $pad = max(abs($hi) * 0.05, 1); $lo -= $pad; $hi += $pad; }
    else { $pad = ($hi - $lo) * 0.12; $lo -= $pad; $hi += $pad; }
    if ($lo < 0 && min($vals ?: [0]) >= 0) $lo = 0;
    // linker Rand nach der längsten Achsenbeschriftung (z. B. „16 Kupfer“)
    $gridVals = sw_bo_ticks($lo, $hi, 3);
    $gridLbl = sw_bo_axis_labels($gridVals, $fmt);
    $L = max(54, (int) ceil(max(array_map('mb_strlen', $gridLbl)) * 8.2) + 10);
    $loR = $hiR = null;
    $gridLblR = [];
    if ($valsR) {
        // rechte Achse: 0 auf Höhe von $base (bzw. der Mitte), Spanne so, dass alle Werte hineinpassen
        $f = $base !== null ? min(0.9, max(0.1, ($base - $lo) / max(1e-9, $hi - $lo))) : 0.5;
        $mn = min(0.0, min($valsR)); $mx = max(0.0, max($valsR));
        $S = max($mn < 0 ? -$mn / $f : 0, $mx > 0 ? $mx / (1 - $f) : 0, 1.0) * 1.12;
        $loR = -$f * $S; $hiR = (1 - $f) * $S;
        $gridLblR = array_map(fn($v) => $fmtR($loR + ($v - $lo) / max(1e-9, $hi - $lo) * ($hiR - $loR)), $gridVals);
        $R = max($R, (int) ceil(max(array_map('mb_strlen', $gridLblR)) * 8.2) + 10);
    }
    $x = fn($ts) => $L + ($W - $L - $R) * (($ts - $from) / max(1, $to - $from));
    $y = fn($v) => $T + ($H - $T - $B - $barH) * (1 - ($v - $lo) / max(1e-9, $hi - $lo));
    $yR = fn($v) => $T + ($H - $T - $B - $barH) * (1 - ($v - $loR) / max(1e-9, $hiR - $loR));
    $geo = ['W' => $W, 'H' => $H, 'L' => $L, 'R' => $R, 'T' => $T, 'B' => $B + $barH, 'lo' => $lo, 'hi' => $hi, 'from' => $from, 'to' => $to];
    $s = '<svg class="gz-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . esc_attr($label) . '">';
    if ($bars) {
        $bmax = max(1, max(array_map(fn($b) => (float) $b[1], $bars)));
        $bw = min(14.0, max(1.0, ($W - $L - $R) / max(1, ($to - $from) / 3600) * 0.8));  // bei wenigen Stunden nicht unförmig breit
        $y0 = $H - $B;
        foreach ($bars as $b) {
            [$ts, $v] = $b;
            $h = round($barH * 0.9 * (float) $v / $bmax, 1);
            if ($h <= 0) continue;
            $s .= '<rect class="gz-bar' . (isset($b[2]) ? ($b[2] > 0 ? ' up' : ($b[2] < 0 ? ' down' : '')) : '') . '" x="' . round($x($ts) - $bw / 2, 1) . '" y="' . round($y0 - $h, 1) . '" width="' . round($bw, 1) . '" height="' . $h . '"/>';
        }
    }
    foreach ($gridVals as $gi => $v) {
        $yy = round($y($v), 1);
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '"/><text x="' . ($L - 5) . '" y="' . ($yy + 4)
            . '" text-anchor="end">' . esc_html($gridLbl[$gi]) . '</text>';
        if ($gridLblR) $s .= '<text x="' . ($W - $R + 5) . '" y="' . ($yy + 4) . '" text-anchor="start">' . esc_html($gridLblR[$gi]) . '</text>';
    }
    if ($base !== null) {
        $yy = round($y($base), 1);
        $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="currentColor" stroke-dasharray="4 4" opacity=".6"/>';
    }
    $s .= sw_bo_kapitel_linien($from, $to, $x, $T, $H - $B);   // Kapitel-, Akt- und Zeitalterwechsel
    $span = $to - $from;
    $day = (new DateTimeImmutable('@' . $from))->setTimezone(wp_timezone())->setTime(0, 0)->modify('+1 day');
    $every = $span > 20 * DAY_IN_SECONDS ? 7 : ($span > 9 * DAY_IN_SECONDS ? 2 : 1);
    if ($span <= 2 * DAY_IN_SECONDS) {
        // Zeitmarken je nach Spanne: stündlich bis 6 Std, alle 2 / 4 / 6 Std darüber
        $step = $span <= 6 * HOUR_IN_SECONDS ? 1 : ($span <= 12 * HOUR_IN_SECONDS ? 2 : ($span <= DAY_IN_SECONDS ? 4 : 6));
        $t0 = (new DateTimeImmutable('@' . $from))->setTimezone(wp_timezone());
        $t0 = $t0->setTime(intdiv((int) $t0->format('G'), $step) * $step, 0)->modify('+' . $step . ' hours');
        for (; $t0->getTimestamp() < $to; $t0 = $t0->modify('+' . $step . ' hours')) {
            $xx = round($x($t0->getTimestamp()), 1);
            $s .= '<text x="' . $xx . '" y="' . ($H - 5) . '" text-anchor="middle">' . esc_html($t0->format('H:i')) . '</text>';
        }
    } else {
        for ($i = 0; $day->getTimestamp() < $to; $day = $day->modify('+1 day'), $i++) {
            if ($i % $every) continue;
            $xx = round($x($day->getTimestamp()), 1);
            $s .= '<text x="' . $xx . '" y="' . ($H - 5) . '" text-anchor="middle">' . esc_html(wp_date($every > 1 ? 'j.n.' : 'D', $day->getTimestamp())) . '</text>';
        }
    }
    foreach (array_reverse($series) as $se) {
        $pts = $se['pts'];
        $color = $se['color'];
        $yy = !empty($se['r']) && $loR !== null ? $yR : $y;
        $d = '';
        $prev = null;
        foreach ($pts as [$ts, $v]) {
            $d .= ($prev === null || $ts - $prev > 3 * 3600 ? 'M' : 'L') . round($x($ts), 1) . ',' . round($yy((float) $v), 1);
            $prev = $ts;
        }
        if ($d !== '') $s .= '<path d="' . $d . '" fill="none" stroke="' . esc_attr($color) . '" stroke-width="' . (!empty($se['dash']) ? '1.5' : '2')
            . '"' . (!empty($se['dash']) ? ' stroke-dasharray="5 4"' : '') . ' stroke-linejoin="round" stroke-linecap="round"/>';
        if ($pts && empty($se['dash'])) {
            $l = end($pts);
            $s .= '<circle cx="' . round($x($l[0]), 1) . '" cy="' . round($yy((float) $l[1]), 1) . '" r="3.5" fill="' . esc_attr($color) . '"/>';
        }
    }
    return $s . '</svg>';
}

add_shortcode('sw_boerse', function () {
    global $wpdb;
    sw_bo_install();
    if (($wolf = sw_bo_wolf_name()) !== '') return sw_bo_wolf_page($wolf);
    if (sw_bo_houses_view()) return sw_bo_houses_page();
    if (sw_bo_angebote_view()) {
        return '<div class="gz-wrap gz-boerse alignwide">' . sw_bo_tabs('angebote') . '<p class="sw-lead">Alle laufenden Angebote in den drei Auktionshäusern – '
            . 'gekauft wird im Spiel beim Auktionator.</p>' . (shortcode_exists('sw_auktionshaus') ? do_shortcode('[sw_auktionshaus]') : '') . '</div>';
    }
    if ($w = sw_bo_ware_id()) return sw_bo_ware_page($w);
    $d = sw_bo_data();
    if (!$d) return '<p class="sw-notice">Die Spieldatenbank ist gerade nicht erreichbar.</p>';
    $nf = fn($v) => number_format_i18n((int) $v);
    $out = '<div class="gz-wrap gz-boerse alignwide">' . sw_bo_tabs('uebersicht') . '<p class="sw-lead">Was kostet Runenstoff heute? Kurse aus echten Verkäufen in allen drei Auktionshäusern – '
        . 'jede Ware hat ihre eigene Kursseite.</p>' . sw_bo_search_html();
    if (!$d['H']) {
        // Neue Welt, noch keine Messung: Platzhalter-Bild statt nacktem Hinweis (wie die anderen leeren Seiten)
        $t = 'Die erste Messung kommt in den nächsten Minuten. Ab dann wächst der Verlauf Stunde für Stunde.';
        return $out . (function_exists('sw_leer') ? sw_leer('boerse', ['text' => $t]) : '<p class="sw-notice">' . $t . '</p>') . '</div>';
    }
    $hours = $d['hours'];
    $last = end($hours);

    // Noch kein einziger Verkauf (kein Kurs, kein Index, kein Umsatz, leere Marktübersicht): Bild statt „–“, Nullen und „Noch keine Werte“.
    // Goldumlauf und rechte Spalte (Werkstätten, Wölfe, Meldungen) bleiben – die zeigen auch ohne Verkäufe echte Zahlen.
    $m = sw_bo_market();
    // SW-3: nur die Stundenwerte zählen – ein Live-Verkauf vor der ersten Messung macht die Tafel noch nicht voll
    $leer = empty($d['top']) && empty($d['moves']) && !(int) ($d['day']['n'] ?? 0)
        && !array_sum(array_column($d['umsatz'] ?? [], 'n')) && !array_filter(array_column($hours, 'idx'), fn($v) => $v !== null)
        && empty($m['items']) && !array_filter(array_column($m['idx'] ?? [], 'pts'));
    if ($leer && function_exists('sw_leer')) {
        $live = (int) ($d['live_n'] ?? 0);
        $text = ($live ? ($live === 1 ? 'Der erste Verkauf ist' : 'Die ersten ' . $nf($live) . ' Verkäufe sind') . ' gelaufen – Kurse, Index und Marktübersicht rechnet die Börse zur vollen Stunde.'
                : 'Die Kurstafel ist leer – an der Börse von Azeroth ist noch kein Geschäft gelaufen.')
            . (!$live && (int) $last['offers'] ? ' Gerade liegen ' . $nf($last['offers']) . ' Angebote aus – der erste Käufer setzt den ersten Kurs.' : '');
        return $out . sw_leer('boerse', ['text' => $text]) . '<div class="gz-ware-grid"><div class="gz-ware-main">' . sw_bo_geld_html($d['H'])
            . '</div><aside class="gz-ware-aside">' . sw_bo_werk_html() . sw_bo_wolves_html() . sw_bo_news_html() . '</aside></div>'
            . '<p class="sw-muted gz-sub">Letzte Messung: ' . esc_html(wp_date('j. M, H:i', $d['H'])) . ' Uhr.</p></div>';
    }

    // Kopfkarten
    $idx = $last['idx'] !== null ? (float) $last['idx'] : null;
    $prevDay = null;
    foreach ($hours as $h) if ((int) $h['hour'] <= $d['H'] - DAY_IN_SECONDS && $h['idx'] !== null) $prevDay = (float) $h['idx'];
    $day = $d['day'] ?? ['n' => 0, 'u' => 0, 'w' => 0];
    $out .= '<div class="gz-cards"><div class="gz-card gz-bo-open" ' . sw_bo_open_attr('index', 'gold', 'indizes') . '><p class="gz-label">Gold-Index</p><p class="gz-value">' . ($idx !== null ? esc_html(number_format_i18n($idx, 1)) : '–')
        . '</p><p class="gz-sub">' . ($idx !== null ? ($prevDay ? sw_bo_pct($idx / $prevDay - 1) . ' in 24 Std · ' : '') . 'Start = 100' : 'noch zu wenig Verkäufe')
        . '</p></div><div class="gz-card gz-bo-open" ' . sw_bo_open_attr('umsatz', '', 'verkaeufe') . '><p class="gz-label">Verkäufe in 24 Std</p><p class="gz-value">' . $nf($day['n']) . '</p><p class="gz-sub">'
        . $nf(intdiv((int) $day['u'], 10000)) . ' Gold Umsatz · ' . $nf($day['w']) . ' Waren</p></div><div class="gz-card gz-bo-open" ' . sw_bo_open_attr('index', 'gold', 'angebote') . '><p class="gz-label">Angebote gerade</p><p class="gz-value">'
        . $nf($last['offers']) . '</p><p class="gz-sub">' . $nf($last['items']) . ' verschiedene Waren</p></div>';
    if (!empty($d['dear'][0])) {
        $r = $d['dear'][0];
        $out .= '<div class="gz-card gz-bo-open" ' . sw_bo_open_attr('ware', (string) (int) $r['itemEntry'], 'preis') . '><p class="gz-label">Teuerster Verkauf in 24 Std</p><p class="gz-value" style="font-size:1.15rem">' . sw_bo_name($d, (int) $r['itemEntry'])
            . ((int) $r['count'] > 1 ? ' <small>× ' . (int) $r['count'] . '</small>' : '') . '</p><p class="gz-sub">' . sw_bo_money((int) $r['buyoutprice']) . ' · '
            . esc_html(SW_BO_HOUSES[(int) $r['houseid']] ?? '') . '</p></div>';
    }
    $out .= '</div><div class="gz-ware-grid"><div class="gz-ware-main">';

    // Marktübersicht (Indizes, Branchen, Rohstoffe, Top/Flops) – die Übersicht steht vorn
    $out .= '<div class="gz-bo-markt">' . sw_bo_market_html() . '</div>';

    // Gold-Index und Teuerung (Inflation: Preisänderung gegenüber 24 Std. vorher)
    $ipts = [];
    foreach ($hours as $h) if ($h['idx'] !== null) $ipts[] = [(int) $h['hour'] + 1800, (float) $h['idx']];
    $gi_h3 = '<h3>Gold-Index ' . sw_bo_help('<p>Der Gold-Index zeigt, wie sich die Preise von ' . count($d['basket']) . ' oft verkauften Waren entwickeln – gemessen an dem, was Käufer wirklich bezahlt haben. Er startet bei 100 mit der ersten Marktreform' . (sw_bo_index_start() ? ' am ' . esc_html(wp_date('j. F', sw_bo_index_start())) : '') . ' – davor kaufte fast nur das Handelskontor zu eigenen Preisen an. Keine Ware zählt mehr als ' . (int) round(SW_BO_KORB_DECKEL * 100) . ' % des Korbwerts, damit nicht eine einzige teure Ware den ganzen Index bewegt.</p><p>Darunter die Teuerung (Inflation): um wie viel Prozent der Gold-Index höher oder niedriger steht als 24 Stunden vorher. Über null wird alles teurer, unter null billiger.</p>',
        'Was ist der Gold-Index?', true) . '</h3>';
    $out .= '<div class="gz-spark-grid gz-fill gz-gold">';
    if (count($ipts) >= 2) {
        $from = max($ipts[0][0] - 1800, $d['H'] - SW_BO_KEEP_DAYS * DAY_IN_SECONDS);
        $to = $d['H'] + 3600;
        // Teuerung je Stunde: Index jetzt gegen den letzten Wert, der mindestens 24 Std. zurückliegt (höchstens 3 Std. älter)
        $tpts = [];
        $j = 0;
        foreach ($ipts as [$ts, $v]) {
            while ($j + 1 < count($ipts) && $ipts[$j + 1][0] <= $ts - DAY_IN_SECONDS) $j++;
            [$t0, $v0] = $ipts[$j];
            if ($t0 > $ts - DAY_IN_SECONDS || $t0 < $ts - DAY_IN_SECONDS - 3 * HOUR_IN_SECONDS || $v0 <= 0) continue;
            $tpts[] = [$ts, round(100 * ($v / $v0 - 1), 2)];
        }
        $pct = fn($v) => ($v > 0.05 ? '+' : ($v < -0.05 ? '−' : '')) . number_format_i18n(abs($v), abs($v) < 10 ? 1 : 0) . ' %';
        $ser = [['pts' => $ipts, 'color' => '#E2B04A']];
        if (count($tpts) >= 2) $ser[] = ['pts' => $tpts, 'color' => '#D9825B', 'r' => true];
        $out .= '<div class="gz-chart-box gz-bo-open" id="gold-index" ' . sw_bo_open_attr('index', 'gold', 'indizes') . '>' . $gi_h3
            . sw_bo_svg_multi($ser, $from, $to, 'Gold-Index und Teuerung im Verlauf', fn($v) => number_format_i18n($v, 1), 400, 190, 100.0, fmtR: count($tpts) >= 2 ? fn($v) => (abs($v) < 0.5 ? '' : ($v > 0 ? '+' : '−')) . number_format_i18n(abs($v), 0) . ' %' : null)
            . '<p class="gz-legend"><span><i style="background:#E2B04A"></i>Gold-Index (Achse links)</span>'
            . (count($tpts) >= 2 ? '<span><i style="background:#D9825B"></i>Teuerung gegenüber 24 Std. vorher (Achse rechts)</span>' : '')
            . '<span><i style="background:currentColor;opacity:.6"></i>Start = 100' . (count($tpts) >= 2 ? ' bzw. 0 %' : '') . '</span></p>';
        if (count($tpts) >= 2) {
            $last = end($tpts)[1];
            $avg = array_sum(array_column($tpts, 1)) / count($tpts);
            $out .= '<p class="gz-sub">Teuerung zuletzt ' . $pct($last) . ' in 24 Stunden, im Schnitt ' . $pct($avg) . ' – '
                . ($last > 2 ? 'die Preise steigen.' : ($last < -2 ? 'die Preise fallen.' : 'die Preise sind etwa stabil.')) . '</p>';
        } else {
            $out .= '<p class="gz-sub">Die Teuerung erscheint, sobald der Gold-Index länger als 24 Stunden gemessen wird.</p>';
        }
        $out .= ($d['basket'] ? '<details class="gz-korb"><summary>Was liegt im Warenkorb?</summary><p>' . implode(', ', array_map(fn($i) => sw_bo_name($d, (int) $i), $d['basket'])) . '</p></details>' : '')
            . '</div>';
    } else {
        $out .= '<div class="gz-chart-box" id="gold-index">' . $gi_h3 . '<p class="sw-muted">Für eine Kurve braucht es mindestens zwei Messungen – die nächste kommt zur vollen Stunde.</p></div>';
    }
    $out .= '</div>';

    // Verkäufe und Umsatz je Tag
    if (!empty($d['umsatz'])) {
        $out .= '<h2 id="umsatz">Verkäufe &amp; Umsatz' . sw_bo_help('<p>Was Käufer in allen drei Auktionshäusern je Tag bezahlt haben (Balken) und wie oft verkauft wurde (Linie) – und wofür das Gold ausgegeben wurde.</p>', 'Was zeigen Verkäufe und Umsatz?', true) . '</h2>'
            . '<div class="gz-spark-grid gz-fill"><div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('umsatz', '', 'umsatz') . '><h3>Umsatz &amp; Verkäufe je Tag</h3>' . sw_bo_day_combo($d['umsatz'])
            . '<p class="gz-legend"><span><i style="background:#E2B04A"></i>Umsatz (links)</span><span><i style="background:#69CCF0"></i>Verkäufe (rechts)</span></p></div>';
        if (!empty($d['gruppen'])) {
            $top = array_slice($d['gruppen'], 0, 7, true);
            $rest = array_sum(array_slice($d['gruppen'], 7));
            if ($rest > 0) $top['Übrige'] = $rest;
            $max = max($top) ?: 1;
            $sum = array_sum($d['gruppen']) ?: 1;
            $out .= '<div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('umsatz', '', 'gruppen') . '><h3>Umsatz nach Warengruppe <span class="sw-muted">· 7 Tage</span></h3><ul class="gz-hbars">';
            foreach ($top as $g => $u) {
                $out .= '<li><span class="gz-hbar-n">' . esc_html($g) . '</span><span class="gz-hbar"><i style="width:' . round(100 * $u / $max, 1) . '%"></i></span>'
                    . '<span class="gz-hbar-v" title="' . esc_attr(number_format_i18n(100 * $u / $sum, 1) . ' % des Umsatzes') . '">' . esc_html(sw_bo_short($u)) . '</span></li>';
            }
            $out .= '</ul></div>';
        }
        $out .= '</div>';
    }

    // Gewinner & Verlierer
    $wild = (int) ($d['wild'] ?? 0);
    $out .= '<h2>Gewinner &amp; Verlierer der Woche' . sw_bo_help('<p>So hat sich der Kurs in den letzten 7 Tagen verändert – nur bei Waren, die in dieser Zeit verkauft wurden. Ausreißer über das Vierfache sind ausgeblendet.</p>', 'Wie wird gerechnet?', true) . '</h2>';
    if (empty($d['moves']) || (!$d['moves']['up'] && !$d['moves']['down'])) {
        $out .= '<p class="sw-muted">' . (empty($d['moves']) ? 'Sobald Waren verkauft werden, stehen hier die mit den größten Preisänderungen.'
            : 'Bei ' . $nf($d['moves']['compared']) . ' verglichenen Waren hat sich kein Verkaufspreis bewegt.') . '</p>';
    } else {
        $out .= '<div class="gz-spark-grid gz-fill">';
        foreach (['up' => 'Gewinner', 'down' => 'Verlierer'] as $k => $title) {
            $out .= '<div class="gz-chart-box"><h3>' . $title . '</h3>';
            if (!$d['moves'][$k]) {
                $out .= '<p class="sw-muted">Keine.</p></div>';
                continue;
            }
            $out .= '<ul class="gz-list">';
            foreach ($d['moves'][$k] as $r) {
                $out .= '<li>' . sw_bo_name($d, (int) $r['item']) . ' ' . sw_bo_pct((float) $r['chg']) . '<br><span class="sw-muted">' . sw_bo_money((int) $r['old_p'])
                    . ' → ' . sw_bo_money((int) $r['now_p']) . '</span></li>';
            }
            $out .= '</ul></div>';
        }
        $out .= '</div>';
    }

    // Meistverkaufte Waren
    if (!empty($d['top'])) {
        $out .= '<h2>Meistverkaufte Waren' . sw_bo_help('<p><b>Kurs</b> ist der bezahlte Preis je Stück, <b>ab</b> das günstigste Angebot gerade und <b>Händler</b> das, was ein Händler für ein Stück zahlt.</p>', 'Was bedeuten die Spalten?', true) . '</h2>'
            . '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Ware</th><th class="num">Verkäufe</th><th class="num">Stück</th><th class="num">Kurs</th>'
            . '<th class="num">ab</th><th class="num" title="Was der Händler für ein Stück zahlt">Händler</th></tr></thead><tbody>';
        foreach ($d['top'] as $t) {
            $out .= '<tr><td>' . sw_bo_name($d, (int) $t['item']) . '</td><td class="num">' . $nf($t['sold']) . '</td><td class="num">' . $nf($t['qty']) . '</td><td class="num">'
                . sw_bo_money((int) $t['kurs']) . '</td><td class="num">' . ($t['minp'] ? sw_bo_money((int) $t['minp']) : '<span class="sw-muted">–</span>') . '</td>'
                . sw_bo_sell_cell($d, (int) $t['item']) . '</tr>';
        }
        $out .= '</tbody></table></div>';
    }

    // Goldumlauf im Einzelnen
    $out .= sw_bo_geld_html($d['H']);

    // rechte Spalte: Kursverlauf der meistverkauften Waren, Werkstätten, Wölfe, Nachrichten
    $side = '';
    if (!empty($d['spark'])) {
        $side .= '<div class="gz-side-box gz-bo-top">' . sw_bo_help('<p>Was Käufer in den letzten 7 Tagen je Stück bezahlt haben.</p>', 'Was zeigen die Kurven?') . '<h3>Kursverlauf der Top-Waren</h3>';
        foreach ($d['spark'] as $item => $pts) {
            $lastP = $pts ? (int) end($pts)[1] : 0;
            $side .= '<div class="gz-bo-top-item gz-bo-open" ' . sw_bo_open_attr('ware', (string) $item, 'preis') . '><p><b>' . sw_bo_name($d, (int) $item) . '</b><span>'
                . sw_bo_short_html($lastP) . '</span></p>' . (count($pts) >= 2 ? sw_bo_svg($pts, $d['H'] - 7 * DAY_IN_SECONDS, $d['H'] + 3600, '#69CCF0', 'Kursverlauf', fn($v) => sw_bo_short($v), 300, 120)
                    : '<p class="gz-sub">Kurve folgt ab dem nächsten Verkauf.</p>') . '</div>';
        }
        $side .= '</div>';
    }
    $out .= '</div><aside class="gz-ware-aside">' . $side . sw_bo_werk_html() . sw_bo_wolves_html() . sw_bo_news_html() . '</aside></div>';
    $out .= '<p class="sw-muted gz-sub">Letzte Messung: ' . esc_html(wp_date('j. M, H:i', $d['H'])) . ' Uhr.</p>';
    return $out . '</div>';
});

/** Fragezeichen mit Erklärung (Hover, Fokus, Tippen). $inline = hinter einer Überschrift statt oben rechts in einer Box. */
function sw_bo_help(string $html, string $label = 'Erklärung', bool $inline = false): string {
    // <p> wäre in Überschriften ungültig → Absätze als <span>; „hidden“ hält den Text auch ohne Stildatei verborgen
    $html = str_replace(['<p>', '</p>'], ['<span class="gz-help-p">', '</span>'], $html);
    return '<span class="gz-help' . ($inline ? ' gz-help-in' : '') . '" tabindex="0" role="button" aria-label="' . esc_attr($label) . '">?<span class="gz-help-tip" hidden>' . $html . '</span></span>';
}


// ---------------------------------------------------------------- Suche

/** Suchfeld + Treffer (?suche=…): Waren mit Kursverlauf zuerst, dann solche, die gerade nur im Auktionshaus liegen. */
function sw_bo_search_html(): string {
    $q = trim(sanitize_text_field(wp_unslash((string) ($_GET['suche'] ?? ''))));
    $out = '<form class="gz-search" method="get" action="' . esc_url(home_url('/boerse/')) . '" role="search"><label for="gz-suche" class="screen-reader-text">Ware suchen</label>'
        . '<input id="gz-suche" type="search" name="suche" value="' . esc_attr($q) . '" placeholder="Ware suchen, z. B. Runenstoff, Thoriumerz, Trank …" minlength="2">'
        . '<button type="submit" class="wp-element-button">Kurs suchen</button></form>';
    if (mb_strlen($q) < 2 || !function_exists('sw_lm_connect')) return $out;
    $db = sw_lm_connect();
    if (!$db) return $out;
    global $wpdb;
    $n = sw_lm_db_names();
    $like = mysqli_real_escape_string($db, '%' . addcslashes($q, '%_\\') . '%');
    // nur Waren, die im Auktionshaus liegen oder einen Kursverlauf haben
    $H = (int) $wpdb->get_var('SELECT MAX(hour) FROM ' . sw_bo_t('hours'));
    $hist = $H ? array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT DISTINCT item FROM ' . sw_bo_t('prices') . ' WHERE hour >= %d', $H - 7 * DAY_IN_SECONDS))) : [];
    $live = [];
    foreach (sw_lm_rows($db, "SELECT ii.itemEntry AS e, COUNT(*) AS c FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
        GROUP BY ii.itemEntry") as $r) $live[(int) $r['e']] = (int) $r['c'];
    $pool = array_unique(array_merge(array_keys($live), $hist));
    $rows = $pool ? sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.SellPrice
        FROM {$n['world']}.item_template t LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE t.entry IN (" . implode(',', $pool) . ") AND (l.Name LIKE '$like' OR t.name LIKE '$like')") : [];
    mysqli_close($db);
    $lq = mb_strtolower($q);
    foreach ($rows as &$r) $r['live'] = $live[(int) $r['entry']] ?? 0;
    unset($r);
    usort($rows, fn($a, $b) => [mb_strtolower($b['name']) === $lq, $b['live'], $a['name']] <=> [mb_strtolower($a['name']) === $lq, $a['live'], $b['name']]);
    $rows = array_slice($rows, 0, 30);
    if (!$rows) return $out . '<p class="sw-muted">Keine gehandelte Ware gefunden, die „' . esc_html($q) . '“ heißt.</p>';
    $kurs = [];
    if ($H) {
        $ids = implode(',', array_map(fn($r) => (int) $r['entry'], $rows));
        foreach ($wpdb->get_results($wpdb->prepare('SELECT p.item, p.median, p.n FROM ' . sw_bo_t('prices') . ' p JOIN (SELECT item, MAX(hour) h FROM '
            . sw_bo_t('prices') . " WHERE item IN ($ids) GROUP BY item) m ON m.item = p.item AND m.h = p.hour WHERE p.hour >= %d", $H - 7 * DAY_IN_SECONDS), ARRAY_A) as $k) {
            $kurs[(int) $k['item']] = $k;
        }
    }
    $d = ['names' => []];
    foreach ($rows as $r) $d['names'][(int) $r['entry']] = ['name' => $r['name'], 'q' => (int) $r['Quality'], 'sell' => (int) $r['SellPrice']];
    $out .= '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Ware</th><th class="num">Kurs</th><th class="num">Händler</th><th class="num">Angebote jetzt</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $id = (int) $r['entry'];
        $out .= '<tr><td>' . sw_bo_name($d, $id) . '</td><td class="num">' . (isset($kurs[$id]) ? sw_bo_money((int) $kurs[$id]['median']) : '<span class="sw-muted">–</span>')
            . '</td>' . sw_bo_sell_cell($d, $id) . '<td class="num">' . number_format_i18n((int) $r['live']) . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

// ---------------------------------------------------------------- Seite einer Ware

const SW_BO_QNAME = ['Schlecht', 'Verbreitet', 'Selten', 'Rar', 'Episch', 'Legendär', 'Artefakt', 'Erbstück'];
const SW_BO_SUB = [
    0 => [0 => 'Verbrauchbar', 1 => 'Trank', 2 => 'Elixier', 3 => 'Fläschchen', 4 => 'Rolle', 5 => 'Essen & Trinken', 6 => 'Gegenstandsverbesserung',
        7 => 'Verband', 8 => 'Sonstiges'],
    2 => [0 => 'Einhandaxt', 1 => 'Zweihandaxt', 2 => 'Bogen', 3 => 'Schusswaffe', 4 => 'Einhandstreitkolben', 5 => 'Zweihandstreitkolben', 6 => 'Stangenwaffe',
        7 => 'Einhandschwert', 8 => 'Zweihandschwert', 10 => 'Stab', 13 => 'Faustwaffe', 14 => 'Verschiedenes', 15 => 'Dolch', 16 => 'Wurfwaffe', 17 => 'Speer',
        18 => 'Armbrust', 19 => 'Zauberstab', 20 => 'Angelrute'],
    3 => [0 => 'Rot', 1 => 'Blau', 2 => 'Gelb', 3 => 'Violett', 4 => 'Grün', 5 => 'Orange', 6 => 'Meta', 7 => 'Einfach', 8 => 'Prismatisch'],
    4 => [0 => 'Sonstiges', 1 => 'Stoff', 2 => 'Leder', 3 => 'Schwere Rüstung', 4 => 'Platte', 6 => 'Schild', 7 => 'Buchband', 8 => 'Götze', 9 => 'Totem', 10 => 'Siegel'],
    7 => [0 => 'Handwerkswaren', 1 => 'Teile', 2 => 'Sprengstoff', 3 => 'Geräte', 4 => 'Juwelierskunst', 5 => 'Stoff', 6 => 'Leder', 7 => 'Metall & Stein',
        8 => 'Fleisch', 9 => 'Kräuter', 10 => 'Elementar', 11 => 'Sonstiges', 12 => 'Verzauberkunst', 13 => 'Materialien', 14 => 'Rüstungsverzauberung',
        15 => 'Waffenverzauberung'],
    9 => [0 => 'Buch', 1 => 'Lederverarbeitung', 2 => 'Schneiderei', 3 => 'Ingenieurskunst', 4 => 'Schmiedekunst', 5 => 'Kochkunst', 6 => 'Alchemie',
        7 => 'Erste Hilfe', 8 => 'Verzauberkunst', 9 => 'Angeln', 10 => 'Juwelierskunst', 11 => 'Inschriftenkunde'],
    15 => [0 => 'Plunder', 1 => 'Reagenz', 2 => 'Haustier', 3 => 'Feiertag', 4 => 'Sonstiges', 5 => 'Reittier'],
];

/** Alles für die Seite einer Ware, 10 Minuten zwischengespeichert (die Börse misst ohnehin nur stündlich). */
function sw_bo_ware_data(int $id): ?array {
    $key = 'sw_bo_w_' . $id;
    $c = get_transient($key);
    if (is_array($c)) return $c;
    $db = sw_lm_connect();
    if (!$db) return null;
    global $wpdb;
    $n = sw_lm_db_names();
    $P = sw_bo_t('prices');
    $info = sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.class AS iclass, t.subclass, t.ItemLevel, t.RequiredLevel,
            t.stackable, t.SellPrice, t.BuyPrice, t.InventoryType, t.armor, t.dmg_min1, t.dmg_max1, t.delay, t.bonding,
            t.stat_type1, t.stat_value1, t.stat_type2, t.stat_value2, t.stat_type3, t.stat_value3, t.stat_type4, t.stat_value4,
            t.stat_type5, t.stat_value5, t.stat_type6, t.stat_value6, t.stat_type7, t.stat_value7, t.stat_type8, t.stat_value8,
            t.stat_type9, t.stat_value9, t.stat_type10, t.stat_value10
        FROM {$n['world']}.item_template t LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry = $id")[0] ?? null;
    if (!$info) {
        mysqli_close($db);
        return null;
    }
    $d = ['id' => $id, 'info' => ['name' => (string) $info['name'], 'q' => (int) $info['Quality'], 'cls' => (int) $info['iclass'], 'sub' => (int) $info['subclass'],
        'ilvl' => (int) $info['ItemLevel'], 'req' => (int) $info['RequiredLevel'], 'stack' => (int) $info['stackable'], 'sell' => (int) $info['SellPrice'],
        'buy' => (int) $info['BuyPrice'], 't' => sw_lm_item_raw($info)]];
    $d['vendor'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS c FROM {$n['world']}.npc_vendor WHERE item = $id")[0]['c'] ?? 0);
    $w = sw_lm_rows($db, "SELECT icon, fakten FROM {$n['world']}.sw_wdb_seite WHERE typ = 'i' AND id = $id")[0] ?? null;
    $d['icon'] = (string) ($w['icon'] ?? '');
    $d['wdb'] = $w && $w['fakten'] ? (json_decode((string) $w['fakten'], true) ?: []) : [];
    $d['wiki'] = (bool) $w;  // Seite in der Wissensdatenbank (/wissen/?item=)

    // laufende Angebote
    $d['live'] = sw_lm_rows($db, "SELECT ah.houseid, ah.buyoutprice, ah.startbid, ah.lastbid, ah.time, ah.itemowner, ii.count
        FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ii.itemEntry = $id");
    $owners = array_values(array_unique(array_map(fn($r) => (int) $r['itemowner'], $d['live'])));
    $d['owners'] = [];
    if ($owners) {
        foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.level, c.race, a.username FROM {$n['char']}.characters c
            LEFT JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid IN (" . implode(',', $owners) . ')') as $o) {
            $d['owners'][(int) $o['guid']] = $o;
        }
    }

    // letzte Verkäufe (echte, bezahlte Preise)
    $d['verkauf'] = sw_lm_rows($db, "SELECT zeit, haus, menge, preis FROM {$n['char']}.sw_ah_verkauf WHERE entry = $id ORDER BY zeit DESC LIMIT 8");
    $d['sold7'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS c FROM {$n['char']}.sw_ah_verkauf WHERE entry = $id AND zeit >= " . (time() - 7 * DAY_IN_SECONDS))[0]['c'] ?? 0);
    // für die Preisempfehlung: bezahlte Stückpreise der letzten 14 Tage je Auktionshaus
    $d['sales14'] = sw_lm_rows($db, "SELECT haus, GREATEST(menge, 1) AS m, preis, zeit FROM {$n['char']}.sw_ah_verkauf WHERE entry = $id AND zeit >= "
        . (time() - 14 * DAY_IN_SECONDS) . ' ORDER BY zeit DESC LIMIT 400');

    // Kursverlauf: stündliche Messung der Angebote (median = Mittel der Angebote, minp = günstigstes). Wurde die Ware schon
    // verkauft, ist der Kurs ab dem ersten Verkauf der bezahlte Preis (Mittel der letzten Verkäufe); 'ask' behält das Angebotsmittel.
    $d['hist'] = array_map(fn($r) => array_map('intval', $r), $wpdb->get_results($wpdb->prepare("SELECT hour, n, qty, median, minp FROM $P WHERE item = %d ORDER BY hour", $id), ARRAY_A));
    $kr = $wpdb->get_results($wpdb->prepare('SELECT hour, kurs FROM ' . sw_bo_t('kurs') . ' WHERE item = %d ORDER BY hour', $id), ARRAY_N);
    $d['real'] = (bool) $kr;
    if ($kr) {
        $j = 0; $k = null; $hist = [];
        foreach ($d['hist'] as $r) {
            while ($j < count($kr) && (int) $kr[$j][0] <= $r['hour']) $k = (int) $kr[$j++][1];
            if ($k === null) continue;      // vor dem ersten Verkauf: kein Kurs
            $r['ask'] = $r['median'];
            $r['median'] = $k;
            $hist[] = $r;
        }
        $d['hist'] = $hist;
        $d['kurs'] = (int) end($kr)[1];
        $d['kurs_h'] = (int) end($kr)[0];
    }
    $H = (int) $wpdb->get_var('SELECT MAX(hour) FROM ' . sw_bo_t('hours'));
    $d['H'] = $H;
    $d['first'] = (int) $wpdb->get_var('SELECT MIN(hour) FROM ' . sw_bo_t('hours'));
    $d['rank'] = null;
    $d['similar'] = [];
    $d['names'] = [$id => ['name' => $d['info']['name'], 'q' => $d['info']['q'], 'sell' => $d['info']['sell']]];
    if ($H) {
        $mine = $d['hist'] ? end($d['hist']) : null;
        if ($mine && $mine['hour'] === $H) {
            $d['rank'] = [(int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $P WHERE hour = %d AND n > %d", $H, $mine['n'])) + 1,
                (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $P WHERE hour = %d", $H))];
        }
        // ähnliche Waren = gleiche Art (Klasse + Unterklasse), die gerade gemessen werden
        $now = $wpdb->get_results($wpdb->prepare("SELECT item, n, median FROM $P WHERE hour = %d", $H), OBJECT_K);
        unset($now[$id]);
        if ($now) {
            $same = sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.SellPrice FROM {$n['world']}.item_template t
                LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
                WHERE t.class = {$d['info']['cls']} AND t.subclass = {$d['info']['sub']} AND t.entry IN (" . implode(',', array_map('intval', array_keys($now))) . ')');
            usort($same, fn($a, $b) => $now[$b['entry']]->n <=> $now[$a['entry']]->n);
            $same = array_slice($same, 0, 8);
            $R = (int) $wpdb->get_var($wpdb->prepare('SELECT MIN(hour) FROM ' . sw_bo_t('hours') . ' WHERE hour >= %d', $H - 7 * DAY_IN_SECONDS));
            $old = $same && $R < $H ? $wpdb->get_results($wpdb->prepare("SELECT item, median FROM $P WHERE hour = %d AND item IN ("
                . implode(',', array_map(fn($s) => (int) $s['entry'], $same)) . ')', $R), OBJECT_K) : [];
            foreach ($same as $s) {
                $e = (int) $s['entry'];
                $d['names'][$e] = ['name' => (string) $s['name'], 'q' => (int) $s['Quality'], 'sell' => (int) $s['SellPrice']];
                $d['similar'][] = ['item' => $e, 'n' => (int) $now[$e]->n, 'median' => (int) $now[$e]->median,
                    'chg' => isset($old[$e]) && $old[$e]->median > 0 ? $now[$e]->median / $old[$e]->median - 1 : null];
            }
        }
    }
    mysqli_close($db);
    $d['in_basket'] = isset(sw_bo_korb()[$id]);
    set_transient($key, $d, 10 * MINUTE_IN_SECONDS);
    return $d;
}

/** Wer verkauft? Bots mit Namen, das Handelskontor (AH-Bot) als solches, echte Spieler nur für Angemeldete. */
function sw_bo_owner_label(?array $o): string {
    if (!$o) return '<span class="sw-muted">unbekannt</span>';
    $user = strtoupper((string) ($o['username'] ?? ''));
    if ($user === 'AHBOT') return esc_html($o['name']) . ' <span class="gz-pill">Handelskontor</span>';
    if (str_starts_with($user, 'RNDBOT') || is_user_logged_in()) {
        return function_exists('sw_p_char_link') ? sw_p_char_link($o, false) : esc_html($o['name']);
    }
    return '<span class="sw-muted">ein Abenteurer</span>';
}

function sw_bo_left(int $sec): string {
    if ($sec <= 0) return 'abgelaufen';
    $h = intdiv($sec, 3600);
    return $h >= 24 ? intdiv($h, 24) . ' T ' . ($h % 24) . ' Std' : ($h ? $h . ' Std ' . intdiv($sec % 3600, 60) . ' min' : intdiv($sec, 60) . ' min');
}

function sw_bo_ware_page(int $id): string {
    $d = sw_bo_ware_data($id);
    $back = '<p class="gz-crumb"><a href="' . esc_url(home_url('/boerse/')) . '">← Börse von Azeroth</a></p>';
    if (!$d) {
        return '<div class="gz-wrap">' . $back . '<p class="sw-notice">Diese Ware gibt es nicht (oder die Spieldatenbank ist gerade nicht erreichbar).</p>'
            . sw_bo_search_html() . '</div>';
    }
    $i = $d['info'];
    $name = $i['name'];
    $nf = fn($v) => number_format_i18n((int) $v);
    $hist = $d['hist'];
    $H = $d['H'];
    $qcol = defined('SW_P_QUALITY') ? (SW_P_QUALITY[$i['q']] ?? '#fff') : '#fff';
    $cls = defined('SW_P_ITEMCLASS') ? (SW_P_ITEMCLASS[$i['cls']] ?? '') : '';
    $sub = SW_BO_SUB[$i['cls']][$i['sub']] ?? '';
    if ($sub === $cls) $sub = '';

    // laufende Angebote zusammenfassen
    $live = $d['live'];
    $unit = fn($r) => (int) $r['buyoutprice'] / max(1, (int) $r['count']);
    $withBuy = array_values(array_filter($live, fn($r) => (int) $r['buyoutprice'] > 0));
    usort($withBuy, fn($a, $b) => $unit($a) <=> $unit($b));
    $liveQty = array_sum(array_map(fn($r) => max(1, (int) $r['count']), $live));
    $liveMin = $withBuy ? (int) round($unit($withBuy[0])) : 0;
    $liveMed = $withBuy ? (int) round(sw_bo_median(array_map($unit, $withBuy))) : 0;
    $houses = [];
    foreach ($live as $r) {
        $h = (int) $r['houseid'];
        $houses[$h]['n'] = ($houses[$h]['n'] ?? 0) + 1;
        $houses[$h]['qty'] = ($houses[$h]['qty'] ?? 0) + max(1, (int) $r['count']);
        if ((int) $r['buyoutprice'] > 0) $houses[$h]['u'][] = $unit($r);
    }

    // Kurs: letzte Messung der Ware; ohne Verlauf der Mittelwert der laufenden Angebote
    $last = $hist ? end($hist) : null;
    $cur = !empty($d['real']) ? $d['kurs'] : ($last ? $last['median'] : $liveMed);
    $at = function (int $ts) use ($hist): ?array {
        $hit = null;
        foreach ($hist as $r) {
            if ($r['hour'] > $ts) break;
            $hit = $r;
        }
        return $hit;
    };
    $ref = $last ? $last['hour'] : $H;
    $chg = function (int $sec) use ($at, $ref, $cur, $hist): ?float {
        $o = $at($ref - $sec);
        if (!$o || $o['median'] <= 0 || $o['hour'] === ($hist ? end($hist)['hour'] : -1)) return null;
        return $cur / $o['median'] - 1;
    };
    $range = function (int $sec) use ($hist, $ref): ?array {
        $sel = array_filter($hist, fn($r) => $r['hour'] > $ref - $sec);
        if (!$sel) return null;
        $hi = $lo = null;
        foreach ($sel as $r) {
            if (!$hi || $r['median'] > $hi['median']) $hi = $r;
            if (!$lo || $r['median'] < $lo['median']) $lo = $r;
        }
        return [$hi, $lo];
    };
    $c24 = $chg(DAY_IN_SECONDS);
    $prev = $at($ref - DAY_IN_SECONDS);

    $out = '<div class="gz-wrap gz-boerse alignwide gz-ware-page">' . '<p class="gz-crumb"><a href="' . esc_url(home_url('/boerse/')) . '">Börse von Azeroth</a>'
        . ($cls ? ' › ' . esc_html($cls) : '') . ($sub ? ' › ' . esc_html($sub) : '') . '</p>';

    // Kopf: Symbol, Kurs, Veränderung, Kaufen
    $icon = $d['icon'] !== '' ? '<img class="gz-ware-icon" src="' . esc_url(home_url('/zam/images/wow/icons/large/' . rawurlencode($d['icon']) . '.jpg'))
        . '" alt="" width="56" height="56" style="border-color:' . esc_attr($qcol) . '">' : '';
    $out .= '<div class="gz-quote">' . $icon . '<div class="gz-quote-main"><p class="gz-meta">Ware-Nr. ' . $id . ' · <span style="color:' . esc_attr($qcol) . '">'
        . esc_html(SW_BO_QNAME[$i['q']] ?? '') . '</span>' . ($i['ilvl'] ? ' · Gegenstandsstufe ' . $i['ilvl'] : '') . ($i['req'] > 1 ? ' · ab Stufe ' . $i['req'] : '')
        . ($i['stack'] > 1 ? ' · Stapel bis ' . $i['stack'] : '') . ' · Händler zahlt ' . ($i['sell'] > 0 ? sw_bo_money($i['sell']) : 'nichts') . '</p>';
    if ($cur) {
        $out .= '<p class="gz-price">' . sw_bo_money($cur) . ' <small>je Stück</small></p><p class="gz-chg">';
        if ($c24 !== null && $prev) {
            $diff = $cur - $prev['median'];
            $out .= sw_bo_pct($c24) . ' <span class="' . ($diff > 0 ? 'gz-up' : ($diff < 0 ? 'gz-down' : '')) . '">(' . ($diff > 0 ? '+' : ($diff < 0 ? '−' : '±'))
                . sw_bo_money(abs($diff)) . ')</span> seit gestern · ';
        }
        $out .= !empty($d['real']) ? 'bezahlter Preis (Mittel der letzten ' . SW_BO_KURS_N . ' Verkäufe) · zuletzt verkauft ' . esc_html(wp_date('j. M, H:i', (int) ($d['verkauf'][0]['zeit'] ?? $d['kurs_h']))) . ' Uhr'
            : 'noch nie verkauft – Mittel der laufenden Angebote';
        $out .= '</p>';
    } else {
        $out .= '<p class="gz-price">–</p><p class="gz-chg">Diese Ware liegt gerade nicht im Auktionshaus und wurde nie oft genug angeboten, um einen Kurs zu messen.</p>';
    }
    $out .= '</div><div class="gz-quote-cta">';
    if ($live) {
        $out .= '<a class="wp-element-button" href="' . esc_url(sw_bo_ah_url($id, $name)) . '">Angebote im Auktionshaus ansehen →</a><p class="gz-sub">' . $nf(count($live))
            . ' Angebote' . ($liveMin ? ' · ab ' . sw_bo_money($liveMin) : '') . '</p>';
    } else {
        $out .= '<a class="wp-element-button is-ghost" href="' . esc_url(home_url('/boerse/angebote/')) . '">Alle Angebote →</a><p class="gz-sub">gerade kein Angebot</p>';
    }
    if (!empty($d['wiki']) && function_exists('sw_wdb_hilfe_url') && function_exists('sw_sw_on') && sw_sw_on('wissen')) {
        $out .= '<a class="gz-wiki-link" href="' . esc_url(sw_wdb_hilfe_url('i', $id)) . '">📖 In der Wissensdatenbank</a>';
    }
    $out .= '</div></div><div class="gz-ware-grid"><div class="gz-ware-main">';
    // rechte Spalte wie bei einer Aktienseite: Kursziele + Mehrerlös je Stück + Anbieter
    $aside = sw_bo_rat_html($d, $houses, (int) $cur) . sw_bo_targets_real_html($id, (int) $cur) . sw_bo_profit_html($hist, $i['sell'], $id);

    // Wertentwicklung
    $perf = ['24 Std' => DAY_IN_SECONDS, '7 Tage' => 7 * DAY_IN_SECONDS, '30 Tage' => 30 * DAY_IN_SECONDS];
    if ($hist && count($hist) >= 2) {
        // nur Zeiträume mit eigenem Wert: leere und doppelte Kacheln (gleiche Veränderung) fallen weg
        $tiles = [];
        foreach ($perf as $lbl => $sec) $tiles[$lbl] = $chg($sec);
        if ($hist[0]['median'] > 0) $tiles['seit ' . esc_html(wp_date('j. M', $hist[0]['hour']))] = $cur / $hist[0]['median'] - 1;
        $seen = [];
        foreach ($tiles as $lbl => $v) {
            $k = $v === null ? null : round($v, 3);
            if ($k === null || in_array($k, $seen, true)) { unset($tiles[$lbl]); continue; }
            $seen[] = $k;
        }
        // 24 Std steht schon im Kopf – die Zeile lohnt erst, wenn ein längerer Zeitraum dazukommt
        if (count($tiles) >= 2) {
            $out .= '<div class="gz-perf">';
            foreach ($tiles as $lbl => $v) $out .= '<div><span>' . $lbl . '</span>' . sw_bo_pct($v) . '</div>';
            $out .= '</div>';
        }
    }

    // Chart mit Zeiträumen
    if (count($hist) >= 2) {
        $span = $ref - $hist[0]['hour'];
        // Nur Zeiträume, die etwas Neues zeigen: solange weniger als ein Tag gemessen ist, gibt es nur „24 Std“
        $tabs = ['24 Std' => DAY_IN_SECONDS];
        if ($span > DAY_IN_SECONDS) $tabs['7 Tage'] = 7 * DAY_IN_SECONDS;
        if ($span > 7 * DAY_IN_SECONDS) $tabs['30 Tage'] = 30 * DAY_IN_SECONDS;
        if ($span > 30 * DAY_IN_SECONDS) $tabs['Gesamt'] = $span + 3600;
        $default = isset($tabs['7 Tage']) ? '7 Tage' : '24 Std';
        $out .= '<div class="gz-tabs gz-chart-box gz-tabs-box' . (count($tabs) === 1 ? ' gz-tabs-1' : '') . '"><h3>Kursverlauf</h3>';
        $k = 0;
        foreach ($tabs as $lbl => $sec) {
            $k++;
            $out .= '<input type="radio" name="gz-zr" id="gz-zr' . $k . '"' . ($lbl === $default ? ' checked' : '') . '><label for="gz-zr' . $k . '">' . $lbl . '</label>';
        }
        foreach ($tabs as $lbl => $sec) {
            $from = max($ref + 3600 - $sec, $hist[0]['hour']);
            $sel = array_values(array_filter($hist, fn($r) => $r['hour'] + 1800 >= $from));
            $med = array_map(fn($r) => [$r['hour'] + 1800, $r['median']], $sel);
            $min = array_map(fn($r) => [$r['hour'] + 1800, $r['minp']], $sel);
            $bars = [];
            foreach ($sel as $bi => $r) $bars[] = [$r['hour'] + 1800, $r['n'], $bi ? $r['median'] <=> $sel[$bi - 1]['median'] : 0];
            $geo = null;
            $svg = sw_bo_svg_multi([['pts' => $med, 'color' => '#E2B04A'], ['pts' => $min, 'color' => '#69CCF0', 'dash' => true]], $from, $ref + 3600,
                'Kurs von ' . $name . ', ' . $lbl, fn($v) => sw_bo_short($v), 640, 260, null, $bars, $geo);
            $geo['pts'] = array_map(fn($r) => [$r['hour'] + 1800, $r['median'], $r['minp'], $r['n']], $sel);
            $out .= '<div class="gz-pane"><div class="gz-chart-box gz-big gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'preis') . ' data-gz-chart="' . esc_attr(wp_json_encode($geo)) . '">' . $svg
                . '<p class="gz-legend"><span><i style="background:#E2B04A"></i>' . (!empty($d['real']) ? 'Kurs (bezahlter Preis je Stück)' : 'Mittel der Angebote je Stück') . '</span><span><i style="background:#69CCF0"></i>Günstigstes Angebot</span>'
                . '<span><i class="gz-bar-key"></i>Zahl der Angebote (grün = Kurs gestiegen, rot = gefallen)</span></p></div></div>';
        }
        $out .= '</div>';
    } elseif ($hist) {
        $out .= '<div class="gz-chart-box"><h3>Kursverlauf</h3><p class="sw-muted">Bisher gibt es eine Messung – die Kurve beginnt mit der nächsten vollen Stunde.</p></div>';
    }

    // Kursdaten + Marktdaten
    $row = fn($k, $v) => '<tr><th scope="row">' . $k . '</th><td class="num">' . $v . '</td></tr>';
    $hl = fn(?array $p) => $p ? sw_bo_short_html($p[0]['median']) . ' / ' . sw_bo_short_html($p[1]['median']) : '–';
    $out .= '<div class="gz-spark-grid gz-facts"><div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'preis') . '><h3>Kursdaten</h3><table class="sw-table"><tbody>';
    $out .= $row(!empty($d['real']) ? 'Kurs (bezahlt je Stück)' : 'Mittel der Angebote', $cur ? sw_bo_money($cur) : '–');
    if ($d['sold7'] || !empty($d['real'])) $out .= $row('Verkäufe 7 Tage', $nf($d['sold7']));
    if ($liveMin) $out .= $row('Günstigstes Angebot', sw_bo_money($liveMin));
    if ($prev) $out .= $row('Vortag', sw_bo_money($prev['median']));
    $out .= $row('24 Std Hoch / Tief', $hl($range(DAY_IN_SECONDS)));
    if ($hist && $ref - $hist[0]['hour'] > DAY_IN_SECONDS) $out .= $row('7 Tage Hoch / Tief', $hl($range(7 * DAY_IN_SECONDS)));
    if ($hist && $ref - $hist[0]['hour'] > 7 * DAY_IN_SECONDS) $out .= $row('30 Tage Hoch / Tief', $hl($range(30 * DAY_IN_SECONDS)));
    if ($hist && $ref - $hist[0]['hour'] > 7 * DAY_IN_SECONDS && ($all = $range(PHP_INT_MAX >> 1))) {  // sonst = Hoch/Tief oben
        $out .= $row('Höchster Kurs', sw_bo_money($all[0]['median']) . ' <span class="sw-muted">' . esc_html(wp_date('j. M', $all[0]['hour'])) . '</span>');
        $out .= $row('Tiefster Kurs', sw_bo_money($all[1]['median']) . ' <span class="sw-muted">' . esc_html(wp_date('j. M', $all[1]['hour'])) . '</span>');
    }
    // Schwankung: Standardabweichung der stündlichen Veränderung (7 Tage), auf einen Tag hochgerechnet
    $ret = [];
    $p = null;
    foreach (array_filter($hist, fn($r) => $r['hour'] > $ref - 7 * DAY_IN_SECONDS) as $r) {
        if ($p && $r['hour'] - $p['hour'] <= 3600 && $p['median'] > 0 && $r['median'] > 0) $ret[] = log($r['median'] / $p['median']);
        $p = $r;
    }
    if (count($ret) >= 6) {
        $m = array_sum($ret) / count($ret);
        $sd = sqrt(array_sum(array_map(fn($x) => ($x - $m) ** 2, $ret)) / (count($ret) - 1)) * sqrt(24);
        $out .= $row('Schwankung', '± ' . esc_html(number_format_i18n($sd * 100, 1)) . ' % am Tag <span class="sw-muted">' . ($sd < 0.03 ? 'ruhig' : ($sd < 0.1 ? 'lebhaft' : 'wild')) . '</span>');
    }
    $out .= '</tbody></table></div><div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'angebote') . '><h3>Marktdaten</h3><table class="sw-table"><tbody>';
    $out .= $row('Angebote gerade', $nf(count($live)));
    $out .= $row('Stück im Angebot', $nf($liveQty));
    $out .= $row('Marktwert', $cur && $liveQty ? sw_bo_money((int) min(PHP_INT_MAX, $cur * $liveQty)) : '–');
    if ($d['rank']) $out .= $row('Rang nach Angeboten', 'Platz ' . $nf($d['rank'][0]) . ' <span class="sw-muted">von ' . $nf($d['rank'][1]) . '</span>');
    if ($i['sell'] > 0) {
        $out .= $row('Händler zahlt', sw_bo_money($i['sell']) . ($cur ? ' <span class="sw-muted">Kurs = ' . esc_html(number_format_i18n($cur / $i['sell'], $cur / $i['sell'] < 10 ? 1 : 0)) . '×</span>' : ''));
    } else {
        $out .= $row('Händler zahlt', '<span class="sw-muted">nimmt er nicht</span>');
    }
    if ($d['vendor'] && $i['buy'] > 0) $out .= $row('Beim Händler zu kaufen', sw_bo_money($i['buy']));
    $out .= $row('Im Gold-Index', $d['in_basket'] ? 'ja' : 'nein');
    $out .= $row('Gemessen seit', $hist ? esc_html(wp_date('j. M Y', $hist[0]['hour'])) : '<span class="sw-muted">noch nie</span>');
    $out .= '</tbody></table></div></div>';

    // Letzte Verkäufe
    if (!empty($d['verkauf'])) {
        $out .= '<h2>Letzte Verkäufe</h2><div class="sw-table-wrap gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'verkaeufe') . '><table class="sw-table"><thead><tr><th>Wann</th><th>Auktionshaus</th><th class="num">Stück</th>'
            . '<th class="num">bezahlt</th><th class="num">je Stück</th></tr></thead><tbody>';
        foreach ($d['verkauf'] as $v) {
            $m = max(1, (int) $v['menge']);
            $out .= '<tr><td>' . esc_html(wp_date('j. M, H:i', (int) $v['zeit'])) . '</td><td>' . esc_html(SW_BO_HOUSES[(int) $v['haus']] ?? '') . '</td><td class="num">' . $nf($m)
                . '</td><td class="num">' . sw_bo_money((int) $v['preis']) . '</td><td class="num">' . sw_bo_money((int) round((int) $v['preis'] / $m)) . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
    }

    // Handelsplätze = die drei Auktionshäuser
    $out .= '<h2>Handelsplätze</h2>';
    if (!$houses) {
        $out .= '<p class="sw-muted">Gerade bietet niemand ' . esc_html($name) . ' an. Schau später wieder vorbei – oder stell selbst etwas ein.</p>';
    } else {
        $out .= '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Auktionshaus</th><th class="num">Angebote</th><th class="num">Stück</th>'
            . '<th class="num">ab</th><th class="num">Mittel</th><th class="num">zum Kurs</th><th></th></tr></thead><tbody>';
        foreach (SW_BO_HOUSES as $hid => $hname) {
            if (empty($houses[$hid])) continue;
            $h = $houses[$hid];
            $hm = !empty($h['u']) ? (int) round(sw_bo_median($h['u'])) : 0;
            $out .= '<tr><td>' . esc_html($hname) . '</td><td class="num">' . $nf($h['n']) . '</td><td class="num">' . $nf($h['qty']) . '</td><td class="num">'
                . (!empty($h['u']) ? sw_bo_money((int) round(min($h['u']))) : '–') . '</td><td class="num">' . ($hm ? sw_bo_money($hm) : '–') . '</td><td class="num">'
                . ($hm && $cur ? sw_bo_pct($hm / $cur - 1) : '–') . '</td><td class="num"><a href="' . esc_url(sw_bo_ah_url($id, $name, $hid)) . '">ansehen →</a></td></tr>';
        }
        $out .= '</tbody></table></div><p class="sw-muted">Allianz und Horde handeln getrennt; das neutrale Haus (Beutebucht, Gadgetzan, Ewige Warte) ist für alle offen.</p>';
    }

    // Günstigste Angebote
    if ($withBuy) {
        $now = time();
        $out .= '<h2>Günstigste Angebote</h2><div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Haus</th><th class="num">Menge</th>'
            . '<th class="num">je Stück</th><th class="num">Sofortkauf</th><th class="num">Restzeit</th><th>Anbieter</th></tr></thead><tbody>';
        foreach (array_slice($withBuy, 0, 10) as $r) {
            $out .= '<tr><td>' . esc_html(SW_BO_HOUSES[(int) $r['houseid']] ?? '') . '</td><td class="num">' . $nf(max(1, (int) $r['count'])) . '</td><td class="num">'
                . sw_bo_money((int) round($unit($r))) . '</td><td class="num">' . sw_bo_money((int) $r['buyoutprice']) . '</td><td class="num">'
                . esc_html(sw_bo_left((int) $r['time'] - $now)) . '</td><td>' . sw_bo_owner_label($d['owners'][(int) $r['itemowner']] ?? null) . '</td></tr>';
        }
        $out .= '</tbody></table></div><p><a class="wp-element-button" href="' . esc_url(sw_bo_ah_url($id, $name)) . '">Alle ' . $nf(count($live))
            . ' Angebote im Auktionshaus ansehen →</a></p>';
    }

    // Anbieter (Marktanteile)
    if ($live) {
        $by = [];
        foreach ($live as $r) $by[(int) $r['itemowner']] = ($by[(int) $r['itemowner']] ?? 0) + 1;
        arsort($by);
        $tot = count($live);
        $sh = '<div class="gz-side-box"><h3>Wer verkauft?</h3><p class="gz-sub">Anteil an den laufenden Angeboten</p><ul class="gz-list gz-shares">';
        $rest = $tot;
        foreach (array_slice($by, 0, 6, true) as $g => $c) {
            $rest -= $c;
            $pct = 100 * $c / $tot;
            $sh .= '<li><span class="gz-share-name">' . sw_bo_owner_label($d['owners'][$g] ?? null) . '</span><span class="gz-share-bar"><i style="width:'
                . esc_attr(number_format($pct, 1, '.', '')) . '%"></i></span><span class="num">' . esc_html(number_format_i18n($pct, 0)) . ' %</span></li>';
        }
        if ($rest > 0) {
            $sh .= '<li><span class="gz-share-name sw-muted">' . $nf(count($by) - min(6, count($by))) . ' weitere</span><span class="gz-share-bar"><i style="width:'
                . esc_attr(number_format(100 * $rest / $tot, 1, '.', '')) . '%"></i></span><span class="num">' . esc_html(number_format_i18n(100 * $rest / $tot, 0)) . ' %</span></li>';
        }
        $aside .= $sh . '</ul></div>';
    }

    // Profil: Werte, Herkunft, Verwendung
    $out .= '<h2>Über ' . esc_html($name) . '</h2>' . (!empty($d['wiki']) && function_exists('sw_wdb_hilfe_url') && function_exists('sw_sw_on') && sw_sw_on('wissen')
        ? '<p class="sw-muted">Alle Fundorte, Quests und Tipps von Spielern stehen in der <a href="' . esc_url(sw_wdb_hilfe_url('i', $id)) . '">Wissensdatenbank →</a></p>' : '')
        . '<div class="gz-spark-grid gz-profile"><div class="gz-chart-box"><h3>Werte</h3><div data-gz-tip="'
        . esc_attr(wp_json_encode(['name' => $name, 'quality' => $i['q'], 'ilvl' => $i['ilvl'], 'sell' => $i['sell'], 't' => $i['t']])) . '"><p>'
        . '<span style="color:' . esc_attr($qcol) . '">' . esc_html($name) . '</span><br>' . esc_html(trim($cls . ($sub ? ' › ' . $sub : ''))) . '</p></div></div>';
    $src = (array) ($d['wdb']['quellen'] ?? []);
    if ($src) {
        $out .= '<div class="gz-chart-box"><h3>Woher bekommt man es?</h3><ul class="gz-list">';
        foreach (array_slice($src, 0, 6) as $s) {
            $ort = '';
            if (!empty($s['orte'][0]['zone'])) {
                $ort = ' · ' . esc_html($s['orte'][0]['zone']) . (count($s['orte']) > 1 ? ' <span class="sw-muted">+' . (count($s['orte']) - 1) . '</span>' : '');
            }
            $ch = isset($s['chance_prozent']) ? ' · ' . esc_html(number_format_i18n((float) $s['chance_prozent'], $s['chance_prozent'] < 1 ? 2 : ($s['chance_prozent'] < 10 ? 1 : 0))) . ' %' : '';
            if (isset($s['drop'])) $out .= '<li>Beute von <b>' . esc_html($s['drop']) . '</b>' . (!empty($s['stufe']) ? ' <span class="sw-muted">' . esc_html($s['stufe']) . '</span>' : '') . $ch . $ort . '</li>';
            elseif (isset($s['objekt'])) $out .= '<li>Zu finden in <b>' . esc_html($s['objekt']) . '</b>' . $ch . $ort . '</li>';
            elseif (isset($s['haendler'])) $out .= '<li>Verkauft von <b>' . esc_html($s['haendler']) . '</b>' . $ort . '</li>';
            elseif (isset($s['weltdrop'])) $out .= '<li>Weltbeute' . (!empty($s['gegner']) ? ' von ' . esc_html(number_format_i18n((int) $s['gegner'])) . ' Gegnern' : '')
                . (!empty($s['stufen']) ? ' <span class="sw-muted">' . esc_html(is_array($s['stufen']) ? implode('–', $s['stufen']) : (string) $s['stufen']) . '</span>' : '') . '</li>';
        }
        if (count($src) > 6) $out .= '<li class="sw-muted">und ' . $nf(count($src) - 6) . ' weitere Quellen</li>';
        $out .= '</ul></div>';
    }
    $use = (array) ($d['wdb']['gebraucht_fuer'] ?? []);
    if ($use) {
        $out .= '<div class="gz-chart-box"><h3>Gebraucht für</h3><ul class="gz-list">';
        foreach (array_slice($use, 0, 6) as $q) $out .= '<li>Quest „' . esc_html((string) $q) . '“</li>';
        $out .= '</ul></div>';
    }
    $out .= '</div>';

    // Ähnliche Waren
    if ($d['similar']) {
        $out .= '<h2>Ähnliche Waren' . ($sub || $cls ? ' <small class="sw-muted">' . esc_html($sub ?: $cls) . '</small>' : '') . '</h2><div class="sw-table-wrap"><table class="sw-table">'
            . '<thead><tr><th>Ware</th><th class="num">Kurs</th><th class="num">7 Tage</th><th class="num">Händler</th><th class="num">Angebote</th></tr></thead><tbody>';
        foreach ($d['similar'] as $s) {
            $out .= '<tr><td>' . sw_bo_name($d, $s['item']) . '</td><td class="num">' . sw_bo_money($s['median']) . '</td><td class="num">'
                . ($s['chg'] !== null ? sw_bo_pct($s['chg']) : '–') . '</td>' . sw_bo_sell_cell($d, $s['item']) . '<td class="num">' . $nf($s['n']) . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
    }

    $out .= '</div><aside class="gz-ware-aside">' . $aside . '</aside></div>';
    $out .= sw_bo_search_html();
    $out .= '<p class="sw-muted">Kurs = mittlerer Sofortkaufpreis je Stück über alle drei Auktionshäuser, gemessen zu jeder vollen Stunde. '
        . 'Gemessen werden Angebote, nicht Verkäufe. Waren mit weniger als ' . SW_BO_MIN_OFFERS . ' Angeboten bekommen keinen Kurs.</p>';
    return $out . '</div>';
}

// ---------------------------------------------------------------- Seitenleiste: Kursziele + Mehrerlös

/**
 * „Kursziele“ wie bei einer Aktie – aber ohne echte Analysten: jede Stimme ist eine einfache, offen genannte Rechenregel
 * aus dem Kursverlauf. Liegt das Ziel mehr als 5 % über dem Kurs → teurer, mehr als 5 % darunter → billiger, sonst zum Kurs.
 */
function sw_bo_targets(array $hist, int $cur, int $ref): array {
    if ($cur <= 0 || count($hist) < 12) return [];
    $win = fn(int $sec) => array_values(array_filter($hist, fn($r) => $r['hour'] > $ref - $sec));
    $avg = fn(array $rows) => $rows ? array_sum(array_column($rows, 'median')) / count($rows) : 0.0;
    $w1 = $win(DAY_IN_SECONDS);
    $w3 = $win(3 * DAY_IN_SECONDS);
    $w7 = $win(7 * DAY_IN_SECONDS);
    $w30 = $win(30 * DAY_IN_SECONDS);
    // Trend: Ausgleichsgerade der letzten 3 Tage, einen Tag fortgeschrieben
    $trend = null;
    if (count($w3) >= 6) {
        $n = count($w3);
        $mx = array_sum(array_column($w3, 'hour')) / $n;
        $my = $avg($w3);
        $sxy = $sxx = 0.0;
        foreach ($w3 as $r) {
            $sxy += ($r['hour'] - $mx) * ($r['median'] - $my);
            $sxx += ($r['hour'] - $mx) ** 2;
        }
        $trend = $sxx > 0 ? $my + $sxy / $sxx * ($ref + DAY_IN_SECONDS - $mx) : $my;
    }
    $m7 = array_column($w7, 'median');
    $list = [
        ['Bank von Sturmwind', 'erwartet, dass der Preis zum Mittel der letzten 7 Tage zurückkehrt', $avg($w7)],
        ['Zwergische Handelskammer', 'vertraut dem langen Schnitt (30 Tage oder seit Messbeginn)', $avg($w30)],
        ['Goblin-Kartell', 'schreibt den Trend der letzten 3 Tage einen Tag fort', $trend],
        ['Gnomische Rechenmaschine', 'nimmt die Mitte zwischen 7-Tage-Hoch und -Tief', $m7 ? (max($m7) + min($m7)) / 2 : null],
        ['Basar von Orgrimmar', 'hält sich an das Mittel der letzten 24 Stunden', $avg($w1)],
    ];
    $out = [];
    foreach ($list as [$who, $rule, $t]) {
        if ($t === null || $t <= 0) continue;
        $t = max(1, (int) round($t));
        $g = $t / $cur - 1;
        $out[] = ['who' => $who, 'rule' => $rule, 't' => $t, 'r' => $g > 0.05 ? 'buy' : ($g < -0.05 ? 'sell' : 'hold')];
    }
    return $out;
}

function sw_bo_targets_html(array $hist, int $cur, int $ref): string {
    $T = sw_bo_targets($hist, $cur, $ref);
    if (!$T) return '';
    $col = ['sell' => '#e0645a', 'hold' => '#E2B04A', 'buy' => '#4caf7d'];
    $lbl = ['sell' => 'billiger', 'hold' => 'zum Kurs', 'buy' => 'teurer'];
    $cnt = ['sell' => 0, 'hold' => 0, 'buy' => 0];
    foreach ($T as $t) $cnt[$t['r']]++;
    $avgT = array_sum(array_column($T, 't')) / count($T);
    $gap = $avgT / $cur - 1;
    // Tacho: drei Segmente, Zeiger nach Stimmenmehrheit (-1 = alle verkaufen … +1 = alle kaufen)
    $cx = 120; $cy = 118; $ro = 100; $ri = 60;
    $pt = fn(float $deg, float $r) => round($cx + $r * cos(deg2rad($deg)), 1) . ',' . round($cy - $r * sin(deg2rad($deg)), 1);
    $seg = fn(float $a1, float $a2, string $c) => '<path d="M' . $pt($a1, $ro) . ' A' . $ro . ',' . $ro . ' 0 0 1 ' . $pt($a2, $ro) . ' L' . $pt($a2, $ri)
        . ' A' . $ri . ',' . $ri . ' 0 0 0 ' . $pt($a1, $ri) . 'Z" fill="' . $c . '"/>';
    $score = ($cnt['buy'] - $cnt['sell']) / count($T);
    $ang = 90 - $score * 75;
    $svg = '<svg class="gz-gauge" viewBox="0 0 240 132" role="img" aria-label="' . esc_attr($cnt['buy'] . ' teurer, ' . $cnt['hold'] . ' zum Kurs, ' . $cnt['sell'] . ' billiger') . '">'
        . $seg(180, 121, $col['sell']) . $seg(119, 61, $col['hold']) . $seg(59, 0, $col['buy'])
        . '<text x="30" y="14" text-anchor="middle">BILLIGER</text><text x="120" y="10" text-anchor="middle">ZUM KURS</text><text x="212" y="14" text-anchor="middle">TEURER</text>'
        . '<polygon class="gz-needle" points="' . $pt($ang, 74) . ' ' . $pt($ang + 13, 42) . ' ' . $pt($ang - 13, 42) . '"/>'
        . '<circle class="gz-hub" cx="' . $cx . '" cy="' . $cy . '" r="44"/>'
        . '<text class="gz-hub-t" x="' . $cx . '" y="' . ($cy - 10) . '" text-anchor="middle">' . esc_html(($gap > 0 ? '+' : '') . number_format_i18n($gap * 100, 1)) . ' %</text></svg>';
    // Spanne der Kursziele mit dem aktuellen Kurs
    $lo = min(min(array_column($T, 't')), $cur);
    $hi = max(max(array_column($T, 't')), $cur);
    $x = fn($v) => $hi > $lo ? round(4 + 92 * ($v - $lo) / ($hi - $lo), 2) : 50;
    $line = '<div class="gz-tline"><div class="gz-tline-bar"></div>';
    foreach ($T as $t) $line .= '<i style="left:' . $x($t['t']) . '%;background:' . $col[$t['r']] . '" title="' . esc_attr($t['who'] . ': ' . sw_bo_short($t['t'])) . '"></i>';
    $tl = sw_bo_axis_labels([$lo, $cur, $hi], 'sw_bo_short');
    $line .= '<b style="left:' . $x($cur) . '%" title="Kurs jetzt"></b></div><div class="gz-tline-lbl"><span>' . esc_html($tl[0]) . '</span><span>jetzt '
        . esc_html($tl[1]) . '</span><span>' . esc_html($tl[2]) . '</span></div>';
    $legend = '<p class="gz-legend gz-gauge-legend">';
    foreach (['sell', 'hold', 'buy'] as $r) $legend .= '<span><i style="background:' . $col[$r] . ';height:.7em;width:.7em;vertical-align:0"></i>' . $lbl[$r] . ' ' . $cnt[$r] . '</span>';
    $legend .= '</p>';
    $all = '<details class="gz-targets"><summary>alle Kursziele</summary><ul class="gz-list">';
    foreach ($T as $t) {
        $all .= '<li><b>' . esc_html($t['who']) . '</b> <span class="gz-pill" style="background:' . $col[$t['r']] . ';color:#14110E">' . $lbl[$t['r']] . '</span><br>'
            . sw_bo_money($t['t']) . ' <span class="sw-muted">' . esc_html($t['rule']) . '</span></li>';
    }
    $all .= '</ul><p class="gz-sub">Keine echten Händler: jede Stimme ist eine einfache Rechenregel aus dem Kursverlauf – zum Spaß, nicht als Rat.</p></details>';
    return '<div class="gz-side-box"><h3>Kursziele</h3>' . $svg . $legend . $line
        . '<p class="gz-side-kv">Abstand Kurs zum Ø Kursziel: <b>' . sw_bo_pct($gap) . '</b><br>Ø Kursziel: <b>' . sw_bo_money((int) round($avgT)) . '</b></p>' . $all . '</div>';
}

/**
 * „Gewinn je Aktie“ auf Azeroth übertragen: Mehrerlös je Stück = Tageskurs minus das, was der Händler zahlt (lohnt das Auktionshaus?).
 * Zahlt der Händler nichts, steht hier einfach der Tageskurs. Grün = besser als am Vortag, rot = schlechter, grau gestrichelt = Prognose.
 */
function sw_bo_profit_html(array $hist, int $sell, int $id = 0): string {
    $days = [];
    foreach ($hist as $r) {
        $k = wp_date('Y-m-d', $r['hour']);
        $days[$k][] = $r['median'];
    }
    if (count($days) < 3) return '';
    $days = array_slice($days, -5, null, true);
    $pts = [];
    foreach ($days as $k => $v) $pts[] = ['k' => $k, 'v' => array_sum($v) / count($v) - $sell];
    $diffs = [];
    for ($j = 1; $j < count($pts); $j++) $diffs[] = $pts[$j]['v'] - $pts[$j - 1]['v'];
    $fc = end($pts)['v'] + array_sum(array_slice($diffs, -3)) / max(1, count(array_slice($diffs, -3)));
    $vals = array_merge(array_column($pts, 'v'), [$fc]);
    $lo = min($vals); $hi = max($vals);
    if ($sell > 0) { $lo = min($lo, 0); $hi = max($hi, 0); }
    $pad = max(($hi - $lo) * 0.18, abs($hi) * 0.05, 1);
    $lo -= $pad; $hi += $pad;
    $W = 280; $Hh = 170; $T = 22; $B = 40; $L = 14; $R = 14;
    $n = count($pts) + 1;
    $x = fn($j) => round($L + ($W - $L - $R) * ($j + 0.5) / $n, 1);
    $y = fn($v) => round($T + ($Hh - $T - $B) * (1 - ($v - $lo) / ($hi - $lo)), 1);
    $fmt = fn($v) => ($sell > 0 ? ($v < 0 ? '−' : '+') : '') . sw_bo_short(abs($v));
    $s = '<svg class="gz-chart gz-eps" viewBox="0 0 ' . $W . ' ' . $Hh . '" role="img" aria-label="' . ($sell > 0 ? 'Mehrerlös je Stück' : 'Tageskurs') . ' der letzten Tage">';
    foreach ([$hi - ($hi - $lo) * 0.15, $lo + ($hi - $lo) * 0.15] as $g) $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '" stroke-dasharray="3 3"/>';
    if ($sell > 0) $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y(0) . '" y2="' . $y(0) . '" stroke="currentColor" opacity=".5"/>';
    $path = '';
    foreach ($pts as $j => $p) $path .= ($j ? 'L' : 'M') . $x($j) . ',' . $y($p['v']);
    $s .= '<path d="' . $path . '" fill="none" stroke="#69CCF0" stroke-width="2"/>';
    $s .= '<path d="M' . $x(count($pts) - 1) . ',' . $y(end($pts)['v']) . 'L' . $x(count($pts)) . ',' . $y($fc) . '" fill="none" stroke="#69CCF0" stroke-width="2" stroke-dasharray="4 4"/>';
    foreach ($pts as $j => $p) {
        $dv = $j ? $p['v'] - $pts[$j - 1]['v'] : 0;
        $st = !$j ? '' : (abs($dv) <= max(1, abs($pts[$j - 1]['v']) * 0.002) ? 'same' : ($dv > 0 ? 'up' : 'down'));
        $c = $st === 'up' ? '#4caf7d' : ($st === 'down' ? '#e0645a' : '#69CCF0');
        $s .= '<circle cx="' . $x($j) . '" cy="' . $y($p['v']) . '" r="5" fill="' . $c . '"/>'
            . '<text class="gz-eps-v ' . $st . '" x="' . $x($j) . '" y="' . ($y($p['v']) - 9) . '" text-anchor="middle">' . esc_html($fmt($p['v'])) . '</text>'
            . '<text x="' . $x($j) . '" y="' . ($Hh - 22) . '" text-anchor="middle">' . esc_html(wp_date('D j.', strtotime($p['k'] . ' 12:00 ' . wp_timezone_string()))) . '</text>'
            . ($st ? '<text class="gz-eps-s ' . $st . '" x="' . $x($j) . '" y="' . ($Hh - 6) . '" text-anchor="middle">' . ['up' => 'höher', 'down' => 'tiefer', 'same' => 'gleich'][$st] . '</text>' : '');
    }
    $j = count($pts);
    $s .= '<circle cx="' . $x($j) . '" cy="' . $y($fc) . '" r="5" class="gz-eps-fc"/><text class="gz-eps-v" x="' . $x($j) . '" y="' . ($y($fc) - 9) . '" text-anchor="middle" opacity=".7">'
        . esc_html($fmt($fc)) . '</text><text x="' . $x($j) . '" y="' . ($Hh - 22) . '" text-anchor="middle">morgen</text><text class="gz-eps-s" x="' . $x($j) . '" y="' . ($Hh - 6)
        . '" text-anchor="middle">Prognose</text></svg>';
    $help = sw_bo_help($sell > 0 ? '<p>So viel mehr bringt ein Stück im Auktionshaus als beim Händler. Der letzte Punkt ist eine Prognose.</p>' : '<p>Der mittlere Kurs je Tag. Der letzte Punkt ist eine Prognose.</p>',
        $sell > 0 ? 'Was ist der Mehrerlös?' : 'Was zeigt der Tageskurs?');
    return '<div class="gz-side-box' . ($id ? ' gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'preis') : '"') . '>' . $help . '<h3>' . ($sell > 0 ? 'Mehrerlös je Stück' : 'Tageskurs') . '</h3><p class="gz-side-head"><span>'
        . ($sell > 0 ? 'Auktionshaus statt Händler' : 'Mittel je Stück') . '</span><span>je Tag</span></p>' . $s . '</div>';
}

// ---------------------------------------------------------------- Seitenleiste: Preisempfehlung für Anbieter

/** Gebühren wie im Spiel (AuctionHouse.dbc, Rate.Auction.* = 1): Haus => [Auktionsgebühr vom Erlös, Einstellgebühr je 12 Std in Anteilen des Händlerpreises] */
const SW_BO_FEES = [2 => [0.05, 0.15], 6 => [0.05, 0.15], 7 => [0.15, 0.75]];
const SW_BO_MIN_DEPOSIT = 100;  // Einstellgebühr mindestens 1 Silber je Auktion (AH_MINIMUM_DEPOSIT)

/**
 * Empfehlung je Auktionshaus, zu welchem Stückpreis man die Ware einstellen sollte:
 * Bezug ist der bezahlte Preis (Mittel der Verkäufe 14 Tage in diesem Haus, sonst in allen Häusern, sonst der Kurs). Liegt ein
 * Angebot im Haus, wird es knapp unterboten (1 %), aber nicht weiter als 15 % unter (nur bei bezahlten Preisen) und 25 % über den Bezug.
 * Gewinnschwelle: Händlerpreis ÷ (1 − Auktionsgebühr) – darunter bringt der Händler mehr. Die Einstellgebühr gibt es beim
 * Verkauf zurück; verloren ist sie nur, wenn die Ware liegen bleibt.
 * @return array<int, array> Haus => [rec, floor, gain, dep, bezug, quelle, cheap, sold, qty]
 */
function sw_bo_rat(array $d, array $houses, int $cur): array {
    $V = (int) $d['info']['sell'];
    $byHouse = []; $all = [];
    foreach ($d['sales14'] ?? [] as $r) {
        $u = (int) $r['preis'] / max(1, (int) $r['m']);
        $byHouse[(int) $r['haus']]['u'][] = $u;
        $byHouse[(int) $r['haus']]['qty'] = ($byHouse[(int) $r['haus']]['qty'] ?? 0) + max(1, (int) $r['m']);
        $all[] = $u;
    }
    $out = [];
    foreach (SW_BO_FEES as $h => [$cut, $dep12]) {
        $paid = $byHouse[$h]['u'] ?? [];
        if (count($paid) >= 3) { $bezug = sw_bo_median($paid); $quelle = 'haus'; }
        elseif (count($all) >= 3) { $bezug = sw_bo_median($all); $quelle = 'alle'; }
        elseif ($cur > 0) { $bezug = (float) $cur; $quelle = !empty($d['real']) ? 'kurs' : 'mittel'; }
        else $bezug = 0.0;
        $cheap = !empty($houses[$h]['u']) ? min($houses[$h]['u']) : 0.0;
        if ($bezug <= 0 && $cheap <= 0) continue;
        if ($bezug <= 0) { $bezug = $cheap; $quelle = 'angebot'; }
        $rec = $bezug;
        if ($cheap > 0) {
            $under = $cheap - max(1, $cheap * 0.01);
            // Untergrenze nur bei bezahlten Preisen – ist der Bezug bloß das Mittel der Angebote, zählt das günstigste Angebot
            $rec = min(in_array($quelle, ['mittel', 'angebot'], true) ? $under : max($under, $bezug * 0.85), $bezug * 1.25);
        }
        $rec = max(1, (int) floor($rec));
        $floor = $V > 0 ? (int) ceil($V / (1 - $cut)) : 0;
        $out[$h] = ['rec' => $rec, 'floor' => $floor, 'gain' => (int) floor($rec * (1 - $cut)) - $V, 'dep' => (int) round($V * $dep12 * 2),
            'bezug' => (int) round($bezug), 'quelle' => $quelle, 'cheap' => (int) round($cheap), 'sold' => (int) ($byHouse[$h]['qty'] ?? 0),
            'qty' => (int) ($houses[$h]['qty'] ?? 0), 'cut' => $cut];
    }
    return $out;
}

function sw_bo_rat_html(array $d, array $houses, int $cur): string {
    $R = sw_bo_rat($d, $houses, $cur);
    if (!$R) return '';
    $V = (int) $d['info']['sell'];
    $nf = fn($v) => number_format_i18n((int) $v);
    $rows = '';
    foreach ($R as $h => $r) {
        $ok = $r['gain'] > 0 || $V === 0;
        $gain = $V > 0 ? '<span class="' . ($r['gain'] > 0 ? 'gz-up' : 'gz-down') . '">' . ($r['gain'] > 0 ? '+' : ($r['gain'] < 0 ? '−' : '±')) . sw_bo_money(abs($r['gain'])) . '</span>'
            : '<span class="sw-muted">' . sw_bo_money((int) floor($r['rec'] * (1 - $r['cut']))) . '</span>';
        $why = $r['cheap'] > 0 ? 'günstigstes Angebot ' . sw_bo_money_text($r['cheap']) : 'gerade kein Angebot';
        $why .= ' · ' . ['haus' => 'bezahlt hier', 'alle' => 'bezahlt in allen Häusern', 'kurs' => 'Kurs', 'mittel' => 'Mittel der Angebote', 'angebot' => 'noch nie verkauft'][$r['quelle']]
            . ($r['quelle'] !== 'angebot' ? ' ' . sw_bo_money_text($r['bezug']) : '');
        if ($r['sold'] > 0) $why .= ' · ' . $nf($r['sold']) . ' Stück in 14 Tagen verkauft';
        if ($r['qty'] > 0) $why .= ' · ' . $nf($r['qty']) . ' im Angebot';
        $rows .= '<tr><th scope="row">' . esc_html(SW_BO_HOUSES[$h]) . '</th><td class="num"><b>' . ($ok ? sw_bo_money($r['rec']) : '<span class="sw-muted">Händler</span>')
            . '</b></td><td class="num">' . $gain . '</td></tr><tr class="gz-rat-why"><td colspan="3" class="sw-muted">' . $why . '</td></tr>';
    }
    // Kopfzeile: das Haus mit den meisten Verkäufen (sonst Allianz) als Hauptempfehlung
    // Kopfzeile: das Haus mit den meisten Verkäufen, sonst mit den meisten Stück im Angebot – nicht ein leeres Haus
    $best = array_key_first($R);
    foreach ($R as $h => $r) if ([$r['sold'], $r['qty']] > [$R[$best]['sold'], $R[$best]['qty']]) $best = $h;
    $b = $R[$best];
    if ($V > 0 && $b['gain'] <= 0) {
        $head = '<p class="gz-rat-lbl">Lieber beim Händler verkaufen</p><p class="gz-price gz-rat-price">' . sw_bo_money($V) . ' <small>je Stück</small></p>';
    } else {
        $wo = [2 => 'Allianz', 6 => 'Horde', 7 => 'neutrales Haus'][$best];
        $head = '<p class="gz-rat-lbl">Zum Verkauf anbieten für <span class="gz-rat-haus">' . esc_html($wo) . '</span></p><p class="gz-price gz-rat-price">' . sw_bo_money($b['rec']) . ' <small>je Stück</small></p>';
    }
    $foot = '<p class="gz-side-kv">';
    if ($V > 0) {
        $foot .= 'Gewinnschwelle: <b>' . sw_bo_money((int) ceil($V / 0.95)) . '</b> (Allianz/Horde), <b>' . sw_bo_money((int) ceil($V / 0.85)) . '</b> (Neutral) – darunter lieber zum Händler.<br>'
            . 'Einstellgebühr 24 Std: <b>' . sw_bo_money(max(1, (int) round($V * 0.3))) . '</b> je Stück (Neutral ' . sw_bo_money((int) round($V * 1.5)) . '), mindestens 1 Silber je Auktion.';
    } else {
        $foot .= 'Der Händler nimmt diese Ware nicht – jeder Verkauf ist Gewinn. Einstellgebühr: 1 Silber je Auktion.';
    }
    $foot .= '</p>';
    $help = sw_bo_help('<p>Für Verkäufer: zu welchem Preis je Stück du die Ware im Auktionshaus einstellen solltest, damit es sich lohnt und sie trotzdem weggeht.</p>'
        . '<p><b>So wird gerechnet:</b> Ausgangspunkt ist, was Käufer in den letzten 14 Tagen wirklich bezahlt haben. Liegt schon ein Angebot im Haus, '
        . 'unterbietet der Vorschlag es um 1 % – aber nie mehr als 15 % unter und 25 % über dem bezahlten Preis. Wurde die Ware noch kaum verkauft, '
        . 'zählt das günstigste Angebot.</p>'
        . '<p><b>Gewinn</b> ist der Erlös nach Auktionsgebühr (Allianz/Horde 5 %, Neutral 15 %) minus dem, was der Händler zahlen würde. '
        . 'Die Einstellgebühr bekommst du beim Verkauf zurück – verloren ist sie nur, wenn die Ware nicht verkauft wird.</p>', 'Wie entsteht die Preisempfehlung?');
    return '<div class="gz-side-box gz-rat">' . $help . '<h3>Preisempfehlung</h3>' . $head
        . '<details class="gz-targets gz-rat-more"><summary>je Auktionshaus</summary><table class="sw-table gz-rat-t"><thead><tr><th>Haus</th><th class="num">je Stück</th><th class="num">' . ($V > 0 ? 'Gewinn' : 'Erlös') . '</th></tr></thead><tbody>'
        . $rows . '</tbody></table>' . $foot . '<p class="gz-sub">Ein Vorschlag aus den Marktdaten, keine Verkaufsgarantie.</p></details></div>';
}

// ---------------------------------------------------------------- Marktübersicht (rechte Spalte der Hauptseite)

/** Teilindizes: Warengruppe => [Name, [[Klasse, [Unterklassen]], …]] */
const SW_BO_SECTORS = [
    'stoff'    => ['Stoff-Index', [[7, [5]]]],
    'erz'      => ['Erz-Index', [[7, [7]]]],
    'kraeuter' => ['Kräuter-Index', [[7, [9]]]],
    'leder'    => ['Leder-Index', [[7, [6]]]],
    'elementar' => ['Elementar-Index', [[7, [10]]]],
    'zauber'   => ['Verzauber-Index', [[7, [12]]]],
    'traenke'  => ['Trank-Index', [[0, [1, 2, 3]]]],
    'essen'    => ['Proviant-Index', [[0, [5]], [7, [8]]]],
];

/**
 * Kettenindex: Stunde für Stunde das (getrimmte) Mittel der Preisänderungen aller Waren, die in beiden Stunden gemessen wurden.
 * Start = 100 bei der ersten Messung – wie der Gold-Index, aber ohne festen Warenkorb.
 */
function sw_bo_chain(array $byHour): array {
    $out = [];
    $lvl = 100.0;
    $prev = null;
    foreach ($byHour as $h => $m) {
        if ($prev !== null) {
            $logs = [];
            foreach ($m as $it => $p) if (!empty($prev[$it]) && $p > 0) $logs[] = log($p / $prev[$it]);
            if (count($logs) >= 3) {
                sort($logs);
                $cut = (int) floor(count($logs) * 0.1);
                $logs = array_slice($logs, $cut, count($logs) - 2 * $cut);
                $lvl *= exp(array_sum($logs) / count($logs));
            }
        }
        $out[] = [(int) $h, round($lvl, 2)];
        $prev = $m;
    }
    return $out;
}

function sw_bo_market(): array {
    $c = get_transient('sw_bo_market');
    if (is_array($c)) return $c;
    global $wpdb;
    $P = sw_bo_t('prices');
    $H = (int) $wpdb->get_var('SELECT MAX(hour) FROM ' . sw_bo_t('hours'));
    if (!$H || !function_exists('sw_lm_connect')) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $K = sw_bo_t('kurs');
    // Klasse/Unterklasse + Name aller Waren mit Kurs aus Verkäufen
    $ids = array_map('intval', $wpdb->get_col("SELECT DISTINCT item FROM $K"));
    $meta = [];
    if ($ids) {
        foreach (sw_lm_rows($db, "SELECT t.entry, t.class, t.subclass, t.Quality, COALESCE(NULLIF(l.Name, ''), t.name) AS name FROM {$n['world']}.item_template t
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN (" . implode(',', $ids) . ')') as $r) {
            $meta[(int) $r['entry']] = ['c' => (int) $r['class'], 's' => (int) $r['subclass'], 'name' => (string) $r['name'], 'q' => (int) $r['Quality']];
        }
    }
    mysqli_close($db);
    $in = function (array $m, array $rules): bool {
        foreach ($rules as [$cl, $subs]) if ($m['c'] === $cl && in_array($m['s'], $subs, true)) return true;
        return false;
    };
    $d = ['H' => $H, 'names' => [], 'idx' => [], 'items' => []];
    $hours = array_map('intval', $wpdb->get_col('SELECT hour FROM ' . sw_bo_t('hours') . ' ORDER BY hour'));
    // Gold-Index
    $d['idx']['gold'] = ['name' => 'Gold-Index', 'pts' => array_map(fn($r) => [(int) $r->hour, (float) $r->idx],
        $wpdb->get_results('SELECT hour, idx FROM ' . sw_bo_t('hours') . ' WHERE idx IS NOT NULL ORDER BY hour'))];
    // Teilindizes: mittlere Veränderung der Verkaufskurse, jede Ware gleich gewichtet
    $secItems = [];
    foreach ($meta as $it => $m) foreach (SW_BO_SECTORS as $k => [, $rules]) if ($in($m, $rules)) $secItems[$k][] = $it;
    foreach (SW_BO_SECTORS as $k => [$label]) {
        if (empty($secItems[$k])) continue;
        $rows = array_map(fn($r) => [(int) $r[0], (int) $r[1], (int) $r[2]],
            $wpdb->get_results("SELECT hour, item, kurs FROM $K WHERE item IN (" . implode(',', $secItems[$k]) . ') ORDER BY hour', ARRAY_N));
        $d['idx'][$k] = ['name' => $label, 'pts' => sw_bo_kurs_index($rows, $hours, null, sw_bo_index_start()), 'count' => count($secItems[$k])];
    }
    // Waren: Kurs jetzt gegen vor 24 Stunden (nur wenn seitdem verkauft), sortiert nach Verkäufen der letzten 7 Tage
    $R = $H - DAY_IN_SECONDS;
    $now = sw_bo_kurs_at();
    $old = sw_bo_kurs_at($R);
    $sold7 = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT item, SUM(sold) FROM $K WHERE hour >= %d GROUP BY item", $H - 7 * DAY_IN_SECONDS), ARRAY_N) as [$it, $c]) $sold7[(int) $it] = (int) $c;
    arsort($sold7);
    $d['wild'] = 0;
    foreach ($sold7 as $it => $c) {
        if (!isset($meta[$it], $now[$it])) continue;
        $chg = isset($old[$it]) && $old[$it]['k'] > 0 && $now[$it]['h'] > $R ? $now[$it]['k'] / $old[$it]['k'] - 1 : null;
        if ($chg !== null && !sw_bo_sane(1 + $chg)) {
            $chg = null;  // Ausreißer: weder in Top/Flops noch als Prozentzahl
            $d['wild']++;
        }
        $d['items'][$it] = ['n' => $c, 'p' => $now[$it]['k'], 'c' => $meta[$it]['c'], 'chg' => $chg];
        $d['names'][$it] = ['name' => $meta[$it]['name'], 'q' => $meta[$it]['q']];
    }
    // 24-Stunden-Verlauf für die Mini-Charts (je 4 Rohstoffe und Beliebte)
    $pick = fn(callable $f) => array_slice(array_keys(array_filter($d['items'], $f)), 0, 4);
    $d['tabs'] = ['roh' => $pick(fn($i) => $i['c'] === 7), 'top' => $pick(fn($i) => true)];
    $d['spark'] = [];
    foreach (array_unique(array_merge($d['tabs']['roh'], $d['tabs']['top'])) as $it) $d['spark'][$it] = sw_bo_kurs_series($it, $H - 2 * DAY_IN_SECONDS, $H + 3600);
    set_transient('sw_bo_market', $d, 10 * MINUTE_IN_SECONDS);
    return $d;
}

/** Mini-Chart wie in der Marktübersicht: letzte 24 Std, rote Linie = Stand vor 24 Std. */
function sw_bo_mini(array $pts, int $H, callable $fmt): string {
    $W = 150; $Hh = 74; $L = 34; $R = 3; $T = 4; $B = 13;
    $from = $H - DAY_IN_SECONDS;
    $before = null;
    foreach ($pts as $p) if ($p[0] <= $from) $before = $p[1];
    $sel = array_values(array_filter($pts, fn($p) => $p[0] >= $from));
    if (count($sel) < 2) return '<p class="gz-sub">zu wenig Messungen</p>';
    $ref = $before ?? $sel[0][1];
    $vals = array_merge(array_column($sel, 1), [$ref]);
    $lo = min($vals); $hi = max($vals);
    $minSpan = max(abs($hi), abs($lo)) * 0.08;
    if ($hi - $lo < $minSpan) { $c = ($hi + $lo) / 2; $lo = $c - $minSpan / 2; $hi = $c + $minSpan / 2; }
    $pad = max(($hi - $lo) * 0.1, abs($hi) * 0.002, 0.01);
    $lo -= $pad; $hi += $pad;
    $grid = sw_bo_ticks($lo, $hi, 3);
    if (count($grid) > 2) $grid = [$grid[0], end($grid)];   // klein: nur zwei runde Linien
    $lbl = sw_bo_axis_labels($grid, $fmt);
    $L = max($L, (int) ceil(max(array_map('mb_strlen', $lbl)) * 4.8) + 5);
    $x = fn($t) => round($L + ($W - $L - $R) * ($t - $from) / DAY_IN_SECONDS, 1);
    $y = fn($v) => round($T + ($Hh - $T - $B) * (1 - ($v - $lo) / ($hi - $lo)), 1);
    $s = '<svg class="gz-mini" viewBox="0 0 ' . $W . ' ' . $Hh . '" aria-hidden="true">';
    foreach ($grid as $gi => $g) {
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '"/><text x="' . ($L - 3) . '" y="' . ($y($g) + 3)
            . '" text-anchor="end">' . esc_html($lbl[$gi]) . '</text>';
    }
    $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($ref) . '" y2="' . $y($ref) . '" stroke="#e0645a" stroke-width="1"/>';
    $t0 = (new DateTimeImmutable('@' . $from))->setTimezone(wp_timezone());
    $t0 = $t0->setTime(intdiv((int) $t0->format('G'), 6) * 6, 0)->modify('+6 hours');
    for (; $t0->getTimestamp() < $H; $t0 = $t0->modify('+6 hours')) {
        $s .= '<text x="' . $x($t0->getTimestamp()) . '" y="' . ($Hh - 2) . '" text-anchor="middle">' . esc_html($t0->format('G')) . '</text>';
    }
    $path = '';
    foreach ($sel as $j => $p) $path .= ($j ? 'L' : 'M') . $x($p[0]) . ',' . $y($p[1]);
    return $s . '<path d="' . $path . '" fill="none" stroke="#69CCF0" stroke-width="1.5" stroke-linejoin="round"/></svg>';
}

function sw_bo_market_html(): string {
    $d = sw_bo_market();
    if (!$d) return '';
    $H = $d['H'];
    $chg24 = function (array $pts) use ($H): ?float {
        $before = null;
        foreach ($pts as $p) if ($p[0] <= $H - DAY_IN_SECONDS) $before = $p[1];
        $last = $pts ? end($pts)[1] : null;
        return $before && $last ? $last / $before - 1 : null;
    };
    $idxFmt = fn($v) => number_format_i18n($v, 1);
    $cell = function (string $title, string $value, ?float $chg, string $svg, string $href = '', string $open = '') {
        $cls = $chg === null ? '' : ($chg >= 0 ? 'gz-up' : 'gz-down');
        $t = $href ? '<a href="' . esc_url($href) . '">' . $title . '</a>' : $title;
        $pct = $chg === null ? '' : ' <small class="' . $cls . '" title="Veränderung in 24 Stunden">' . ($chg >= 0 ? '+' : '−') . esc_html(number_format_i18n(abs($chg) * 100, 1)) . ' %</small>';
        return '<div class="gz-mini-cell' . ($open !== '' ? ' gz-bo-open' : '') . '" ' . $open . '><p><b>' . $t . '</b><span class="' . $cls . '">' . $value . $pct . '</span></p>' . $svg . '</div>';
    };
    $tabs1 = ['Indizes' => ['gold', 'stoff', 'erz', 'kraeuter'], 'Branchen' => ['leder', 'elementar', 'zauber', 'traenke']];
    $out = '<div class="gz-side-box gz-market">' . sw_bo_help('<p>Alle Werte beruhen auf echten Verkäufen. Die Indizes starten bei 100, die rote Linie zeigt den Stand vor 24 Stunden.</p>', 'Was zeigt die Marktübersicht?') . '<h3>Marktübersicht</h3><div class="gz-tabs gz-ul">';
    $panes = '';
    $k = 0;
    foreach ($tabs1 as $lbl => $keys) {
        $k++;
        $out .= '<input type="radio" name="gz-m1" id="gz-m1-' . $k . '"' . ($k === 1 ? ' checked' : '') . '><label for="gz-m1-' . $k . '">' . $lbl . '</label>';
        $panes .= '<div class="gz-pane"><div class="gz-mini-grid">';
        foreach ($keys as $key) {
            if (empty($d['idx'][$key]['pts'])) continue;
            $pts = $d['idx'][$key]['pts'];
            $panes .= $cell(esc_html($d['idx'][$key]['name']), esc_html($idxFmt(end($pts)[1])), $chg24($pts), sw_bo_mini($pts, $H, $idxFmt),
                $key === 'gold' ? '#gold-index' : '', sw_bo_open_attr('index', $key, 'indizes'));
        }
        $panes .= '</div></div>';
    }
    foreach (['Rohstoffe' => 'roh', 'Beliebt' => 'top'] as $lbl => $tk) {
        $k++;
        $out .= '<input type="radio" name="gz-m1" id="gz-m1-' . $k . '"><label for="gz-m1-' . $k . '">' . $lbl . '</label>';
        $panes .= '<div class="gz-pane"><div class="gz-mini-grid">';
        foreach ($d['tabs'][$tk] as $it) {
            $pts = $d['spark'][$it] ?? [];
            $nm = $d['names'][$it]['name'] ?? ('Ware ' . $it);
            $panes .= $cell(esc_html($nm), sw_bo_short_html($d['items'][$it]['p']), $chg24($pts), sw_bo_mini($pts, $H, fn($v) => sw_bo_short($v)), sw_bo_url($it, $nm), sw_bo_open_attr('ware', (string) $it, 'preis'));
        }
        $panes .= '</div></div>';
    }
    $out .= $panes . '</div></div>';

    // Kursliste mit Reitern
    $time = esc_html(wp_date('j. M, H:i', $H));
    $row = function (string $name, string $val, ?float $chg, string $open = '') {
        return '<tr' . ($open !== '' ? ' class="gz-bo-open gz-bo-row" ' . $open : '') . '><td class="gz-ml-n">' . $name . '</td><td class="num">' . $val . '</td><td class="num">'
            . ($chg !== null ? sw_bo_pct($chg) : '–') . '</td></tr>';
    };
    $itemRow = function (int $it) use ($d, $row) {
        $i = $d['items'][$it];
        return $row(sw_bo_name($d, $it), sw_bo_short_html($i['p']), $i['chg'], sw_bo_open_attr('ware', (string) $it, 'preis'));
    };
    $lists = [];
    $l = '';
    foreach ($d['idx'] as $key => $ix) {
        if (empty($ix['pts'])) continue;
        $l .= $row(esc_html($ix['name']), esc_html($idxFmt(end($ix['pts'])[1])), $chg24($ix['pts']), sw_bo_open_attr('index', $key, 'indizes'));
    }
    $lists['Indizes'] = $l;
    $withChg = array_filter($d['items'], fn($i) => $i['chg'] !== null);
    uasort($withChg, fn($a, $b) => $b['chg'] <=> $a['chg']);
    $lists['Top'] = implode('', array_map($itemRow, array_slice(array_keys(array_filter($withChg, fn($i) => $i['chg'] > 0)), 0, 12)));
    $lists['Flops'] = implode('', array_map($itemRow, array_slice(array_reverse(array_keys(array_filter($withChg, fn($i) => $i['chg'] < 0))), 0, 12)));
    $lists['Rohstoffe'] = implode('', array_map($itemRow, array_slice(array_keys(array_filter($d['items'], fn($i) => $i['c'] === 7)), 0, 12)));
    $lists['Verbrauch'] = implode('', array_map($itemRow, array_slice(array_keys(array_filter($d['items'], fn($i) => $i['c'] === 0)), 0, 12)));
    $out .= '<div class="gz-side-box gz-market">' . sw_bo_help('<p><b>Kurs</b> ist der zuletzt bezahlte Preis je Stück, <b>24 Std</b> die Veränderung seit gestern. Ein Klick auf eine Zeile öffnet den Verlauf, ein Klick auf den Namen die Seite der Ware.</p>', 'Was zeigen die Listen?')
        . '<h3>Kurse</h3><div class="gz-tabs gz-ul">';
    $panes = '';
    $k = 0;
    foreach ($lists as $lbl => $rows) {
        $k++;
        $out .= '<input type="radio" name="gz-m2" id="gz-m2-' . $k . '"' . ($k === 1 ? ' checked' : '') . '><label for="gz-m2-' . $k . '">' . $lbl . '</label>';
        $head = '<thead><tr><th></th><th class="num">' . ($lbl === 'Indizes' ? 'Stand' : 'Kurs') . '</th><th class="num" title="Veränderung in den letzten 24 Stunden">24 Std</th></tr></thead>';
        $panes .= '<div class="gz-pane">' . ($rows !== '' ? '<table class="gz-ml">' . $head . '<tbody>' . $rows . '</tbody></table>' : '<p class="gz-sub">Noch keine Werte.</p>') . '</div>';
    }
    return $out . $panes . '</div><p class="gz-sub">Stand ' . $time . ' Uhr</p></div>';
}

/** Kurzform eines Preises mit Münzfarbe (für enge Tabellen). */
function sw_bo_short_html(float $c): string {
    $cls = $c >= 10000 ? 'g' : ($c >= 100 ? 's' : 'k');
    return '<span class="coin ' . $cls . '">' . esc_html(preg_replace('/ (g|s|Kupfer)$/', '', sw_bo_short($c))) . '</span>';
}

/** Ist ein Kursverhältnis (neu / alt) glaubwürdig genug für Top/Flops? */
function sw_bo_sane(float $ratio): bool {
    return $ratio > 0 && $ratio <= SW_BO_WILD && $ratio >= 1 / SW_BO_WILD;
}


// ---------------------------------------------------------------- „Wolf der Beutebucht“ (Händler-Eigenschaft der Bots)

/**
 * Promille je Rasse – muss zu Playerbots.BotAuction.Trader.Chance / Trader.ChanceRace<Nr> in playerbots.conf passen
 * (6 Tauren, 7 Gnom, 10 Blutelf). Gleiche Formel wie IsTraderBot() in patches/pb/mod-playerbots/0019.
 */
const SW_BO_WOLF_CHANCE = ['default' => 20, 6 => 100, 7 => 100, 10 => 150];
const SW_BO_WOLF_STRAT = [
    'Schnäppchen' => 'kauft, was deutlich unter dem Tagesmittel liegt, und wartet auf die Erholung',
    'Flip' => 'schnappt sich ein Angebot weit unter dem nächstbilligsten und stellt knapp darunter wieder ein',
    'Trend' => 'springt auf steigende Kurse auf, wenn das Angebot knapp wird',
    'Gelegenheit' => 'Gelegenheitskauf weit unter Marktwert',
    'Krisenkauf' => 'kauft in der Panik (Belagerung, gefallene Stadt), was andere verramschen',
];

const SW_BO_HORDE_RACES = [2, 5, 6, 8, 10];

/** Haus der Wölfe: Rothschild (Horde, rote Schilde) oder Preismauerer (Allianz, blau – nach der Wall Street, der Mauerstraße) */
function sw_bo_family(int $race): string {
    return in_array($race, SW_BO_HORDE_RACES, true) ? 'Rothschild' : 'Preismauerer';
}

/** SQL-Bedingung „ist Wolf“ für Spalten c.guid / c.race (gleiche Formel wie sw_bo_is_wolf) */
function sw_bo_wolf_sql(): string {
    $case = 'CASE c.race';
    foreach (SW_BO_WOLF_CHANCE as $race => $pm) if ($race !== 'default') $case .= ' WHEN ' . (int) $race . ' THEN ' . (int) $pm;
    return "MOD((c.guid * 2654435761) & 4294967295, 1000) < ($case ELSE " . (int) SW_BO_WOLF_CHANCE['default'] . ' END)';
}

function sw_bo_is_wolf(int $guid, int $race): bool {
    $pm = SW_BO_WOLF_CHANCE[$race] ?? SW_BO_WOLF_CHANCE['default'];
    return (($guid * 2654435761) & 0xFFFFFFFF) % 1000 < $pm;
}

/** Handelsprotokoll (acore_characters.sw_boerse_handel, vom Worldserver geschrieben). Leer, solange die Tabelle fehlt. */
function sw_bo_trades($db, string $where, int $limit = 10): array {
    $n = sw_lm_db_names();
    return sw_lm_rows($db, "SELECT h.zeit, h.guid, h.entry, h.menge, h.preis, h.einkauf, h.art, h.strategie, h.gegner, c.name, c.class, c.level, c.race,
            g.name AS gname, g.race AS grace
        FROM {$n['char']}.sw_boerse_handel h LEFT JOIN {$n['char']}.characters c ON c.guid = h.guid
        LEFT JOIN {$n['char']}.characters g ON g.guid = h.gegner WHERE $where ORDER BY h.id DESC LIMIT $limit");
}

/** Name eines Wolfs in Hausfarbe, verlinkt auf seine Handelsseite */
function sw_bo_wolf_link(array $c): string {
    $fam = sw_bo_family((int) ($c['race'] ?? 0));
    // Händler, die keine Wölfe sind (z. B. Gegenspieler im Protokoll), auf ihre Charakterseite statt auf „… ist kein Wolf“ (Nachttest 19.11.)
    if (!empty($c['guid']) && !sw_bo_is_wolf((int) $c['guid'], (int) ($c['race'] ?? 0))) {
        return '<a class="gz-wolf-link" href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $c['name']) . '/')) . '">' . esc_html((string) $c['name']) . '</a>';
    }
    return '<a class="gz-wolf-link gz-house-' . strtolower($fam) . '" href="' . esc_url(sw_bo_wolf_url((string) $c['name'])) . '">' . esc_html((string) $c['name']) . '</a>';
}

function sw_bo_trade_line(array $d, array $t, bool $who = true): string {
    $item = (int) $t['entry'];
    $what = sw_bo_name($d, $item) . ((int) $t['menge'] > 1 ? ' <span class="sw-muted">×' . (int) $t['menge'] . '</span>' : '');
    $by = $who && $t['name'] ? sw_bo_wolf_link($t) . ' ' : '';
    $when = '<span class="sw-muted">' . esc_html(wp_date('j.n. H:i', (int) $t['zeit'])) . '</span>';
    $strat = $t['strategie'] !== '' ? ' <span class="gz-pill" title="' . esc_attr(SW_BO_WOLF_STRAT[$t['strategie']] ?? '') . '">' . esc_html($t['strategie']) . '</span>' : '';
    if ($t['art'] === 'kauf') return '<li>' . $when . ' ' . $by . 'kauft ' . $what . ' für ' . sw_bo_money((int) $t['preis']) . $strat . '</li>';
    if ($t['art'] === 'angebot') return '<li>' . $when . ' ' . $by . 'bietet ' . $what . ' an für ' . sw_bo_money((int) $t['preis']) . $strat . '</li>';
    if ($t['art'] === 'duell') {
        $opp = !empty($t['gname']) ? sw_bo_wolf_link(['name' => $t['gname'], 'race' => $t['grace'], 'guid' => (int) ($t['gegner'] ?? 0)]) . ' <span class="gz-house-tag gz-house-' . strtolower(sw_bo_family((int) $t['grace']))
            . '">' . sw_bo_family((int) $t['grace']) . '</span>' : 'das Gegenhaus';
        $verb = ['überbietet' => 'überbietet', 'unterbietet' => 'unterbietet', 'schnappt weg' => 'schnappt'][$t['strategie']] ?? $t['strategie'];
        $tail = $t['strategie'] === 'schnappt weg' ? ' ' . $what . ' weg' : ' bei ' . $what;
        return '<li class="gz-duel-line">' . $when . ' ⚔ ' . $by . $verb . ' ' . $opp . $tail . ' (' . sw_bo_money((int) $t['preis']) . ')</li>';
    }
    $g = (int) $t['preis'] - (int) $t['einkauf'];
    return '<li>' . $when . ' ' . $by . 'verkauft ' . $what . ': ' . '<span class="' . ($g >= 0 ? 'gz-up' : 'gz-down') . '">' . ($g >= 0 ? '+' : '−')
        . sw_bo_money(abs($g)) . '</span>' . $strat . '</li>';
}

/** Kasten auf der Börse: Wölfe, beste Spekulanten der Woche, letzte Geschäfte. */
function sw_bo_wolves_html(): string {
    $c = get_transient('sw_bo_wolves');
    if (is_string($c)) return $c;
    if (!function_exists('sw_lm_connect')) return '';
    $db = sw_lm_connect();
    if (!$db) return '';
    $n = sw_lm_db_names();
    $count = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_boerse_woelfe")[0]['n'] ?? 0);
    $week = time() - 7 * DAY_IN_SECONDS;
    // Häuser: alle Wölfe nach Formel (auch die, die noch nie an der Börse waren), Vermögen = Gold der Mitglieder
    $horde = implode(',', SW_BO_HORDE_RACES);
    $fam = "IF(c.race IN ($horde), 'Rothschild', 'Preismauerer')";
    $houses = [];
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, COUNT(*) AS n, SUM(c.money) AS gold, MAX(c.money) AS reichster FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) LIKE 'RNDBOT%' AND " . sw_bo_wolf_sql() . " GROUP BY fam") as $h) {
        $houses[$h['fam']] = $h + ['gewinn' => 0];
    }
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS gewinn FROM {$n['char']}.sw_boerse_handel h
        JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'verkauf' AND h.zeit >= $week GROUP BY fam") as $h) {
        if (isset($houses[$h['fam']])) $houses[$h['fam']]['gewinn'] = (int) $h['gewinn'];
    }
    $top = sw_lm_rows($db, "SELECT h.guid, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS gewinn, COUNT(*) AS n, c.name, c.class, c.level, c.race
        FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid
        WHERE h.art = 'verkauf' AND h.zeit >= $week GROUP BY h.guid ORDER BY gewinn DESC LIMIT 5");
    $last = sw_bo_trades($db, "h.art IN ('kauf','verkauf')", 6);
    $d = ['names' => sw_bo_items($db, array_column($last, 'entry'))];
    mysqli_close($db);
    if (!$houses && !$count && !$last) {
        set_transient('sw_bo_wolves', '', 5 * MINUTE_IN_SECONDS);
        return '';
    }
    $out = '<div class="gz-side-box gz-wolves">' . sw_bo_help('<p>Seltene Händler unter den Bots, die auf Gewinn spekulieren. Die Wölfe der Horde bilden das Haus Rothschild, die der Allianz das Haus Preismauerer.</p>', 'Wer sind die Wölfe?') . '<h3>Die Wölfe der Beutebucht</h3>';
    if ($houses) {
        $out .= '<div class="gz-houses gz-bo-open" ' . sw_bo_open_attr('haeuser', '', 'gold') . '>';
        foreach (['Rothschild', 'Preismauerer'] as $f) {
            $h = $houses[$f] ?? ['n' => 0, 'gold' => 0, 'reichster' => 0, 'gewinn' => 0];
            $out .= '<div class="gz-house gz-house-' . strtolower($f) . '"><p class="gz-house-name">Haus ' . $f . '</p><p class="gz-house-gold">'
                . number_format_i18n(intdiv((int) $h['gold'], 10000)) . ' <small>Gold</small></p><p class="gz-sub">' . (int) $h['n'] . ' Wölfe · Woche '
                . ((int) $h['gewinn'] >= 0 ? '+' : '−') . number_format_i18n(intdiv(abs((int) $h['gewinn']), 10000)) . ' g</p></div>';
        }
        $out .= '</div><p class="gz-side-kv"><a href="' . esc_url(home_url('/boerse/haeuser/')) . '">Häuserwertung, Graphen &amp; Statistik →</a></p>';
    }
    if (!$count && !$last) {
        $out .= '</div>';
    } else {
        $out .= '<p class="gz-side-kv">' . number_format_i18n($count) . ($count === 1 ? ' Wolf' : ' Wölfe') . ' schon an der Börse gesehen</p>';
        if ($top) {
            $out .= '<h4>Beste der Woche</h4><ol class="gz-wolf-top">';
            foreach ($top as $t) {
                $g = (int) $t['gewinn'];
                $out .= '<li>' . sw_bo_wolf_link($t) . ' <span class="'
                    . ($g >= 0 ? 'gz-up' : 'gz-down') . '">' . ($g >= 0 ? '+' : '−') . sw_bo_money(abs($g)) . '</span></li>';
            }
            $out .= '</ol>';
        }
        if ($last) {
            $out .= '<h4>Letzte Geschäfte</h4><ul class="gz-list gz-wolf-feed">' . implode('', array_map(fn($t) => sw_bo_trade_line($d, $t), $last)) . '</ul>';
        }
        $out .= '</div>';
    }
    set_transient('sw_bo_wolves', $out, 5 * MINUTE_IN_SECONDS);
    return $out;
}

// Abzeichen auf der Charakterseite eines Wolfs
add_filter('sw_charakter_nach_werten', function ($html, $p) {
    if (empty($p['bot']) || !sw_bo_is_wolf((int) $p['guid'], (int) $p['race']) || !function_exists('sw_lm_connect')) return $html;
    $db = sw_lm_connect();
    $stats = [];
    $last = [];
    $d = ['names' => []];
    if ($db) {
        $n = sw_lm_db_names();
        $g = (int) $p['guid'];
        $gold = (int) (sw_lm_rows($db, "SELECT money FROM {$n['char']}.characters WHERE guid = $g")[0]['money'] ?? 0);
        $start = (int) (sw_lm_rows($db, "SELECT startgold FROM {$n['char']}.sw_boerse_woelfe WHERE guid = $g")[0]['startgold'] ?? 0);
        $stats = sw_lm_rows($db, "SELECT SUM(art = 'kauf') AS kaeufe, SUM(IF(art = 'kauf', preis, 0)) AS eingesetzt, SUM(art = 'verkauf') AS verkaeufe,
            SUM(IF(art = 'verkauf', CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED), 0)) AS gewinn FROM {$n['char']}.sw_boerse_handel WHERE guid = $g")[0] ?? [];
        $last = sw_bo_trades($db, "h.guid = $g", 6);
        $d['names'] = sw_bo_items($db, array_column($last, 'entry'));
        mysqli_close($db);
    }
    $name = esc_html((string) $p['name']);
    $fam = sw_bo_family((int) $p['race']);
    $out = '<div class="gz-wolf-card gz-house-' . strtolower($fam) . '"><p class="gz-wolf-title">Wolf der Beutebucht <span class="gz-house-tag">Haus ' . $fam
        . '</span></p>' . (isset($gold) ? '<p class="gz-wolf-stats"><span>Vermögen ' . sw_bo_money($gold) . '</span>'
            . ($start ? '<span class="sw-muted">Startkapital ' . sw_bo_money($start) . '</span>' : '') . '</p>' : '')
        . '<p>' . $name . ' gehört zu den seltenen Händlern Azeroths und zum Haus ' . $fam . ': '
        . 'beobachtet die Kurse im Auktionshaus Stunde um Stunde und schlägt zu, wenn eine Ware deutlich unter ihrem Wert liegt, eine Preislücke klafft '
        . 'oder ein Kurs bei knappem Angebot anzieht. Verluste werden begrenzt – kein Wolf hält eine Ware ewig. Den Großteil seines Golds rührt '
        . $name . ' nie an: Wölfe horten.</p>';
    if (!empty($stats) && ((int) $stats['kaeufe'] || (int) $stats['verkaeufe'])) {
        $gw = (int) $stats['gewinn'];
        $out .= '<p class="gz-wolf-stats"><span>' . (int) $stats['kaeufe'] . ' Käufe</span><span>' . sw_bo_money((int) $stats['eingesetzt']) . ' eingesetzt</span><span>'
            . (int) $stats['verkaeufe'] . ' Verkäufe</span><span class="' . ($gw >= 0 ? 'gz-up' : 'gz-down') . '">' . ($gw >= 0 ? '+' : '−') . sw_bo_money(abs($gw))
            . ' Gewinn</span></p>';
    } else {
        $out .= '<p class="sw-muted">Noch kein Geschäft – ' . $name . ' beobachtet den Markt noch.</p>';
    }
    if ($last) $out .= '<ul class="gz-list gz-wolf-feed">' . implode('', array_map(fn($t) => sw_bo_trade_line($d, $t, false), $last)) . '</ul>';
    return $html . $out . '<p><a href="' . esc_url(sw_bo_wolf_url((string) $p['name'])) . '">Alle Geschäfte von ' . $name . ' →</a> · <a href="'
        . esc_url(home_url('/boerse/haeuser/')) . '">Häuserwertung →</a></p></div>';
}, 20, 2);

// ---------------------------------------------------------------- Fakten für die Zeitungen (Azeroth-Build und Azeroth-Kurier)

/**
 * Börsenlage der letzten 24 Stunden als Fakten für die Redaktionen: Gold-Index, größte Kurssprünge (ohne Ausreißer),
 * Marktreform (die ersten 3 Tage danach), Häuser Rothschild/Preismauerer und die auffälligsten Geschäfte der Wölfe.
 * Nur echte Messwerte; leere Teile fehlen.
 */
/**
 * Wochenbilanz der Börse für die Sonntagszeitung (SW-118): Gold-Index jetzt gegen vor sieben Tagen, Kursgewinner und -verlierer
 * der Woche (nur Waren mit mindestens 5 Verkäufen in der Woche, Ausreißer wie in sw_bo_market raus), meistgehandelte Waren
 * und die Häuser der Wölfe. Leer, wenn die Börse noch keine Stundenwerte hat.
 */
function sw_bo_wochenbilanz(): array {
    global $wpdb;
    $H = (int) $wpdb->get_var('SELECT MAX(hour) FROM ' . sw_bo_t('hours'));
    if (!$H) return [];
    $gold = fn(int $c) => function_exists('sw_so_geld') ? sw_so_geld($c) : number_format_i18n($c / 10000, 2) . ' Gold';
    $W = $H - 7 * DAY_IN_SECONDS;
    $f = [];
    $idx = $wpdb->get_results('SELECT hour, idx FROM ' . sw_bo_t('hours') . ' WHERE idx IS NOT NULL ORDER BY hour', ARRAY_N);
    if ($idx) {
        $jetzt = (float) end($idx)[1]; $vorher = null;
        foreach ($idx as [$h, $v]) if ((int) $h <= $W) $vorher = (float) $v;
        $f['gold_index'] = ['stand' => round($jetzt, 1)] + ($vorher ? ['veraenderung_woche_prozent' => round(($jetzt / $vorher - 1) * 100, 1),
            'bedeutung' => $jetzt > $vorher ? 'Waren wurden teurer, Gold ist weniger wert' : 'Waren wurden billiger, Gold ist mehr wert'] : []);
    }
    $K = sw_bo_t('kurs');
    $sold = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT item, SUM(sold) FROM $K WHERE hour > %d GROUP BY item", $W), ARRAY_N) as [$it, $c]) $sold[(int) $it] = (int) $c;
    arsort($sold);
    $now = sw_bo_kurs_at(); $old = sw_bo_kurs_at($W);
    $chg = [];
    foreach ($sold as $it => $c) {
        if ($c < 5 || empty($now[$it]['k']) || empty($old[$it]['k']) || $now[$it]['h'] <= $W) continue;
        $r = $now[$it]['k'] / $old[$it]['k'];
        if (sw_bo_sane($r) && abs($r - 1) >= 0.05) $chg[$it] = $r - 1;
    }
    $ids = array_unique(array_merge(array_keys($chg), array_slice(array_keys($sold), 0, 3)));
    $names = [];
    if ($ids && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) { $names = sw_bo_items($db, $ids); mysqli_close($db); }
    $zeile = fn(int $it) => ['ware' => (string) ($names[$it]['name'] ?? ''), 'prozent' => (int) round(($chg[$it] ?? 0) * 100), 'kurs_je_stueck' => $gold((int) $now[$it]['k']), 'verkaeufe_woche' => $sold[$it] ?? 0];
    arsort($chg);
    $f['gewinner_woche'] = array_values(array_filter(array_map($zeile, array_keys(array_slice($chg, 0, 3, true))), fn($x) => $x['ware'] !== '' && $x['prozent'] > 0));
    asort($chg);
    $f['verlierer_woche'] = array_values(array_filter(array_map($zeile, array_keys(array_slice($chg, 0, 3, true))), fn($x) => $x['ware'] !== '' && $x['prozent'] < 0));
    $f['meistgehandelt'] = array_values(array_filter(array_map(fn($it) => ['ware' => (string) ($names[$it]['name'] ?? ''), 'verkaeufe_woche' => $sold[$it], 'kurs_je_stueck' => $gold((int) ($now[$it]['k'] ?? 0))],
        array_slice(array_keys($sold), 0, 3)), fn($x) => $x['ware'] !== ''));
    $z = sw_bo_zeitung_fakten();
    if (!empty($z['woelfe_der_beutebucht']['haeuser'])) $f['woelfe_haeuser'] = array_map(fn($h) => array_intersect_key($h, array_flip(['mitglieder', 'familienvermoegen', 'gewinn_woche'])),
        (array) $z['woelfe_der_beutebucht']['haeuser']);
    if (!empty($z['marktreform'])) $f['marktreform'] = $z['marktreform'];
    return array_filter($f);
}

function sw_bo_zeitung_fakten(): array {
    if (!function_exists('sw_lm_connect')) return [];
    $f = [];
    $gold = fn(int $c) => $c <= 0 ? 'nichts' : (function_exists('sw_so_geld') ? sw_so_geld($c) : number_format_i18n($c / 10000, 2) . ' Gold');
    $m = sw_bo_market();
    if (!empty($m['idx']['gold']['pts'])) {
        $pts = $m['idx']['gold']['pts'];
        $now = end($pts)[1];
        $before = null;
        foreach ($pts as $p) if ($p[0] <= $m['H'] - DAY_IN_SECONDS) $before = $p[1];
        $f['gold_index'] = ['stand' => round($now, 1), 'start_ist_100' => true] + ($before ? ['veraenderung_24h_prozent' => round(($now / $before - 1) * 100, 1)] : []);
    }
    if (!empty($m['items'])) {
        $moves = array_filter($m['items'], fn($i) => $i['chg'] !== null && abs($i['chg']) >= 0.05);
        uasort($moves, fn($a, $b) => $b['chg'] <=> $a['chg']);
        $fmt = fn($it, $i) => ['ware' => $m['names'][$it]['name'] ?? '', 'prozent' => round($i['chg'] * 100), 'kurs_je_stueck' => $gold((int) $i['p']), 'angebote' => $i['n']];
        $f['kursgewinner_24h'] = array_values(array_map($fmt, array_keys(array_slice($moves, 0, 3, true)), array_slice($moves, 0, 3, true)));
        $down = array_reverse($moves, true);
        $f['kursverlierer_24h'] = array_values(array_map($fmt, array_keys(array_slice($down, 0, 3, true)), array_slice($down, 0, 3, true)));
        $f['kursgewinner_24h'] = array_values(array_filter($f['kursgewinner_24h'], fn($x) => $x['prozent'] > 0));
        $f['kursverlierer_24h'] = array_values(array_filter($f['kursverlierer_24h'], fn($x) => $x['prozent'] < 0));
    }
    // Marktreformen der letzten 3 Tage (die frühere Angabe „Gold-Index startete wieder bei 100“ stimmt seit der zweiten
    // Reform nicht mehr: der Index reicht jetzt bis zum 10. November zurück)
    $neu = array_filter(sw_bo_reformen(), fn($r) => time() - $r['t'] < 3 * DAY_IN_SECONDS);
    if ($neu) $f['marktreform'] = implode(' ', array_column($neu, 'fakt'));
    $db = sw_lm_connect();
    if (!$db) return $f;
    $n = sw_lm_db_names();
    $horde = implode(',', SW_BO_HORDE_RACES);
    $fam = "IF(c.race IN ($horde), 'Rothschild', 'Preismauerer')";
    $day = time() - DAY_IN_SECONDS;
    $week = time() - 7 * DAY_IN_SECONDS;
    $houses = [];
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, COUNT(*) AS n, SUM(c.money) AS gold FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) LIKE 'RNDBOT%' AND " . sw_bo_wolf_sql() . " GROUP BY fam") as $h) {
        $houses[$h['fam']] = ['mitglieder' => (int) $h['n'], 'familienvermoegen' => $gold((int) $h['gold']), 'gewinn_heute' => $gold(0), 'gewinn_woche' => $gold(0)];
    }
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, SUM(IF(h.zeit >= $day, CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED), 0)) AS heute, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS woche
        FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid
        WHERE h.art = 'verkauf' AND h.zeit >= $week GROUP BY fam") as $h) {
        if (isset($houses[$h['fam']])) {
            $houses[$h['fam']]['gewinn_heute'] = ((int) $h['heute'] < 0 ? 'minus ' : '') . $gold(abs((int) $h['heute']));
            $houses[$h['fam']]['gewinn_woche'] = ((int) $h['woche'] < 0 ? 'minus ' : '') . $gold(abs((int) $h['woche']));
        }
    }
    $trades = sw_lm_rows($db, "SELECT h.art, h.entry, h.menge, h.preis, h.einkauf, h.strategie, c.name, c.race
        FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid
        WHERE h.zeit >= $day AND h.art IN ('kauf', 'verkauf') ORDER BY GREATEST(h.preis, ABS(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED))) DESC LIMIT 4");
    $best = sw_lm_rows($db, "SELECT c.name, c.race, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS gewinn FROM {$n['char']}.sw_boerse_handel h
        JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'verkauf' AND h.zeit >= $day GROUP BY h.guid ORDER BY gewinn DESC LIMIT 1");
    $names = sw_bo_items($db, array_column($trades, 'entry'));
    mysqli_close($db);
    if ($houses) {
        $f['woelfe_der_beutebucht'] = [
            'erklaerung' => 'Seltene Händler unter den Bots (vor allem Tauren und Gnome), die die Kurse stundenlang beobachten, gezielt spekulieren und ihr Gold horten. '
                . 'Horde-Wölfe bilden das Haus Rothschild, Allianz-Wölfe das Haus Preismauerer – die beiden Häuser wetteifern um das größte Familienvermögen.',
            'haeuser' => $houses,
        ];
        if ($trades) {
            $f['woelfe_der_beutebucht']['geschaefte_heute'] = array_map(fn($t) => [
                'wolf' => $t['name'], 'haus' => sw_bo_family((int) $t['race']), 'art' => $t['art'] === 'kauf' ? 'kauft' : 'verkauft',
                'ware' => $names[(int) $t['entry']]['name'] ?? '', 'menge' => (int) $t['menge'], 'betrag' => $gold((int) $t['preis']),
                'strategie' => $t['strategie'],
            ] + ($t['art'] === 'verkauf' ? ['gewinn' => ((int) $t['preis'] - (int) $t['einkauf'] < 0 ? 'minus ' : '') . $gold(abs((int) $t['preis'] - (int) $t['einkauf']))] : []), $trades);
        }
        if ($best && (int) $best[0]['gewinn'] > 0) {
            $f['woelfe_der_beutebucht']['bester_wolf_heute'] = ['name' => $best[0]['name'], 'haus' => sw_bo_family((int) $best[0]['race']),
                'gewinn' => $gold((int) $best[0]['gewinn'])];
        }
    }
    return $f;
}


// ---------------------------------------------------------------- Häuser Rothschild und Preismauerer: Messung, Seite, Fraktionswertung

const SW_BO_HOUSE_COL = ['Rothschild' => '#e0645a', 'Preismauerer' => '#6f9ee8'];

function sw_bo_houses_install(): void {
    if (get_option('sw_bo_haeuser_db') === '1') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_bo_t('haeuser') . " (
  hour int(10) unsigned NOT NULL,
  fam varchar(12) NOT NULL,
  n int(10) unsigned NOT NULL,
  gold bigint(20) unsigned NOT NULL,
  gewinn bigint(20) NOT NULL,
  kaeufe int(10) unsigned NOT NULL,
  verkaeufe int(10) unsigned NOT NULL,
  PRIMARY KEY  (hour,fam)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_bo_haeuser_db', '1', false);
}

/** Stündlich (aus sw_bo_sample): Mitglieder, Familienvermögen, realisierter Gewinn insgesamt, Käufe/Verkäufe insgesamt je Haus. */
function sw_bo_house_sample(int $hour): void {
    sw_bo_houses_install();
    $db = sw_lm_connect();
    if (!$db) return;
    global $wpdb;
    $n = sw_lm_db_names();
    $fam = "IF(c.race IN (" . implode(',', SW_BO_HORDE_RACES) . "), 'Rothschild', 'Preismauerer')";
    $rows = [];
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, COUNT(*) AS n, SUM(c.money) AS gold FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) LIKE 'RNDBOT%' AND " . sw_bo_wolf_sql() . " GROUP BY fam") as $r) {
        $rows[$r['fam']] = ['n' => (int) $r['n'], 'gold' => (int) $r['gold'], 'gewinn' => 0, 'kaeufe' => 0, 'verkaeufe' => 0];
    }
    foreach (sw_lm_rows($db, "SELECT $fam AS fam, SUM(IF(h.art = 'verkauf', CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED), 0)) AS gewinn, SUM(h.art = 'kauf') AS k, SUM(h.art = 'verkauf') AS v
        FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid GROUP BY fam") as $r) {
        if (isset($rows[$r['fam']])) $rows[$r['fam']] = array_merge($rows[$r['fam']], ['gewinn' => (int) $r['gewinn'], 'kaeufe' => (int) $r['k'], 'verkaeufe' => (int) $r['v']]);
    }
    mysqli_close($db);
    foreach ($rows as $f => $r) {
        $wpdb->query($wpdb->prepare('INSERT INTO ' . sw_bo_t('haeuser') . ' (hour,fam,n,gold,gewinn,kaeufe,verkaeufe) VALUES (%d,%s,%d,%d,%d,%d,%d)
            ON DUPLICATE KEY UPDATE n = VALUES(n), gold = VALUES(gold), gewinn = VALUES(gewinn), kaeufe = VALUES(kaeufe), verkaeufe = VALUES(verkaeufe)',
            $hour, $f, $r['n'], $r['gold'], $r['gewinn'], $r['kaeufe'], $r['verkaeufe']));
    }
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_bo_t('haeuser') . ' WHERE hour < %d', time() - 120 * DAY_IN_SECONDS));
    sw_bo_geld_sample($hour);
}

/**
 * Realisierter Börsengewinn je Fraktion in der Woche ab $week (Mo 00:00) – für die Fraktionswertung (features/fraktionskrieg.php):
 * ['a' => Gold Haus Preismauerer, 'h' => Gold Haus Rothschild]. Verluste zählen gegen den Gewinn, nie unter 0.
 */
function sw_bo_house_week_profit(int $week): array {
    $key = 'sw_bo_fk_' . $week;
    $c = get_transient($key);
    if (is_array($c)) return $c;
    $out = ['a' => 0, 'h' => 0];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $horde = implode(',', SW_BO_HORDE_RACES);
        foreach (sw_lm_rows($db, "SELECT IF(c.race IN ($horde), 'h', 'a') AS f, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS g FROM {$n['char']}.sw_boerse_handel h
            JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'verkauf' AND h.zeit >= $week AND h.zeit < " . ($week + 7 * DAY_IN_SECONDS) . ' GROUP BY f') as $r) {
            $out[$r['f']] = max(0, intdiv((int) $r['g'], 10000));
        }
        mysqli_close($db);
    }
    set_transient($key, $out, 5 * MINUTE_IN_SECONDS);
    return $out;
}

/** Balkendiagramm Gewinn je Tag, zwei Häuser nebeneinander. $days = [ts => ['Rothschild' => g, 'Preismauerer' => g]] in Kupfer. */
function sw_bo_house_bars(array $days): string {
    $W = 640; $H = 200; $R = 8; $T = 12; $B = 24;
    $vals = [0];
    foreach ($days as $d) foreach ($d as $v) $vals[] = $v;
    $hi = max($vals); $lo = min($vals);
    if ($hi - $lo < 1) $hi = $lo + 10000;
    $pad = ($hi - $lo) * 0.1; $hi += $pad; if ($lo < 0) $lo -= $pad;
    $y = fn($v) => round($T + ($H - $T - $B) * (1 - ($v - $lo) / ($hi - $lo)), 1);
    $gv = sw_bo_ticks($lo, $hi, 5);
    $gl = sw_bo_axis_labels($gv, 'sw_bo_short');
    $L = sw_bo_axis_width($gl, 40);
    $n = max(1, count($days));
    $slot = ($W - $L - $R) / $n;
    $bw = max(3, min(22, $slot * 0.35));
    $s = '<svg class="gz-chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Realisierter Gewinn je Tag">';
    foreach ($gv as $gi => $g) {
        $s .= '<line class="gz-grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '"/><text x="' . ($L - 5) . '" y="' . ($y($g) + 4)
            . '" text-anchor="end">' . esc_html($gl[$gi]) . '</text>';
    }
    $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y(0) . '" y2="' . $y(0) . '" stroke="currentColor" opacity=".5"/>';
    $i = 0;
    foreach ($days as $ts => $d) {
        $cx = $L + $slot * ($i + 0.5);
        foreach (['Rothschild' => -1, 'Preismauerer' => 1] as $f => $side) {
            $v = (float) ($d[$f] ?? 0);
            $x = $cx + ($side < 0 ? -$bw - 1 : 1);
            $y1 = min($y($v), $y(0)); $h = abs($y($v) - $y(0));
            $s .= '<rect x="' . round($x, 1) . '" y="' . $y1 . '" width="' . round($bw, 1) . '" height="' . max(0.5, $h) . '" fill="' . SW_BO_HOUSE_COL[$f] . '"><title>'
                . esc_html($f . ' ' . wp_date('j.n.', $ts) . ': ' . sw_bo_short($v)) . '</title></rect>';
        }
        if ($n <= 14 || $i % 2 === 0) $s .= '<text x="' . round($cx, 1) . '" y="' . ($H - 6) . '" text-anchor="middle">' . esc_html(wp_date('j.n.', $ts)) . '</text>';
        $i++;
    }
    return $s . '</svg>';
}

function sw_bo_houses_page(): string {
    sw_bo_houses_install();
    global $wpdb;
    $T = sw_bo_t('haeuser');
    $back = sw_bo_tabs('haeuser');
    $hist = $wpdb->get_results("SELECT hour, fam, n, gold, gewinn, kaeufe, verkaeufe FROM $T ORDER BY hour", ARRAY_A);
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    $live = []; $stats = []; $strat = []; $top = []; $best = [];
    $week = function_exists('sw_fk_week') ? sw_fk_week(time()) : strtotime('monday this week', time());
    if ($db) {
        $n = sw_lm_db_names();
        $horde = implode(',', SW_BO_HORDE_RACES);
        $fam = "IF(c.race IN ($horde), 'Rothschild', 'Preismauerer')";
        $base = "FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) LIKE 'RNDBOT%' AND " . sw_bo_wolf_sql();
        foreach (sw_lm_rows($db, "SELECT $fam AS fam, COUNT(*) AS n, SUM(c.money) AS gold, AVG(c.money) AS avg $base GROUP BY fam") as $r) $live[$r['fam']] = $r;
        foreach (sw_lm_rows($db, "SELECT $fam AS fam, SUM(h.art = 'kauf') AS kaeufe, SUM(IF(h.art = 'kauf', h.preis, 0)) AS eingesetzt, SUM(h.art = 'verkauf') AS verkaeufe,
                SUM(h.art = 'verkauf' AND h.preis > h.einkauf) AS treffer, SUM(IF(h.art = 'verkauf', CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED), 0)) AS gewinn,
                SUM(IF(h.art = 'verkauf', h.einkauf, 0)) AS einkauf, SUM(IF(h.art = 'verkauf' AND h.zeit >= $week, CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED), 0)) AS woche
            FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid GROUP BY fam") as $r) $stats[$r['fam']] = $r;
        foreach (sw_lm_rows($db, "SELECT $fam AS fam, h.strategie, COUNT(*) AS n, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS gewinn FROM {$n['char']}.sw_boerse_handel h
            JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'verkauf' GROUP BY fam, h.strategie") as $r) $strat[$r['strategie']][$r['fam']] = $r;
        $top = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.level, c.race, c.money,
                (SELECT SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) FROM {$n['char']}.sw_boerse_handel h WHERE h.guid = c.guid AND h.art = 'verkauf' AND h.zeit >= $week) AS woche
            $base ORDER BY c.money DESC LIMIT 10");
        $best = sw_lm_rows($db, "SELECT h.zeit, h.guid, h.entry, h.menge, h.preis, h.einkauf, h.art, h.strategie, c.name, c.class, c.level, c.race
            FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'verkauf' ORDER BY (CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) DESC LIMIT 5");
        $d = ['names' => sw_bo_items($db, array_column($best, 'entry'))];
        mysqli_close($db);
    }
    $fk = sw_bo_house_week_profit($week);
    $gold = fn($c) => number_format_i18n(intdiv((int) $c, 10000));
    $out = '<div class="gz-wrap gz-boerse alignwide gz-houses-page">' . $back
        . '<p class="sw-lead">Zwei Händlerdynastien ringen um die Börse von Azeroth: <b class="gz-c-rot">Haus Rothschild</b> – die Wölfe der Horde – und '
        . '<b class="gz-c-blau">Haus Preismauerer</b> – die Wölfe der Allianz. Sie beobachten die Kurse, spekulieren mit Bedacht und horten ihr Gold. '
        . 'Jeder Gewinn zählt für ihre Fraktion: 10 Gold Börsengewinn bringen einen Punkt in der <a href="' . esc_url(home_url('/fraktionskrieg/')) . '">Fraktionswertung</a>.</p>';

    // Duell
    $out .= '<div class="gz-duel">';
    foreach (['Rothschild' => 'h', 'Preismauerer' => 'a'] as $f => $fk_side) {
        $l = $live[$f] ?? ['n' => 0, 'gold' => 0, 'avg' => 0];
        $st = $stats[$f] ?? [];
        $g = (int) ($st['woche'] ?? 0);
        $out .= '<div class="gz-house gz-house-' . strtolower($f) . '"><p class="gz-house-name">Haus ' . $f . ' · ' . ($fk_side === 'h' ? 'Horde' : 'Allianz') . '</p>'
            . '<p class="gz-house-gold">' . $gold($l['gold']) . ' <small>Gold Familienvermögen</small></p><div class="gz-kv">'
            . '<div>Wölfe<b>' . (int) $l['n'] . '</b></div><div>Ø je Wolf<b>' . $gold($l['avg']) . ' g</b></div>'
            . '<div>Gewinn diese Woche<b class="' . ($g >= 0 ? 'gz-up' : 'gz-down') . '">' . ($g >= 0 ? '+' : '−') . $gold(abs($g)) . ' g</b></div>'
            . '<div>Fraktionspunkte<b>' . number_format_i18n($fk[$fk_side] / 10 >= 1 ? intdiv($fk[$fk_side], 10) : 0) . '</b></div></div></div>';
    }
    $out .= '</div>';

    // Graph: Familienvermögen
    $by = ['Rothschild' => [], 'Preismauerer' => []];
    foreach ($hist as $h) if (isset($by[$h['fam']])) $by[$h['fam']][] = [(int) $h['hour'] + 1800, (int) $h['gold']];
    $all = array_merge($by['Rothschild'], $by['Preismauerer']);
    if (count($by['Rothschild']) >= 2 || count($by['Preismauerer']) >= 2) {
        $from = min(array_column($all, 0)) - 1800; $to = max(array_column($all, 0)) + 1800;
        $geo = null;
        $svg = sw_bo_svg_multi([['pts' => $by['Rothschild'], 'color' => SW_BO_HOUSE_COL['Rothschild']],
            ['pts' => $by['Preismauerer'], 'color' => SW_BO_HOUSE_COL['Preismauerer']]], $from, $to, 'Familienvermögen im Verlauf', fn($v) => sw_bo_short($v), 640, 230, null, [], $geo);
        // Enteignung der Wölfe (17.11.2026): senkrechte Markierung im Graphen
        $ent = (int) get_option('sw_bo_enteignung', 0);
        if ($ent && $geo && $ent >= $from && $ent <= $to) {
            $ex = round($geo['L'] + ($geo['W'] - $geo['L'] - $geo['R']) * (($ent - $from) / max(1, $to - $from)), 1);
            $svg = str_replace('</svg>', '<g class="gz-enteignung"><title>Enteignung der Wölfe ' . esc_html(wp_date('j.n. H:i', $ent)) . ' – jeder Wolf startet mit 1.000 Gold</title>'
                . '<line x1="' . $ex . '" x2="' . $ex . '" y1="' . $geo['T'] . '" y2="' . ($geo['H'] - $geo['B']) . '" stroke="#E2B04A" stroke-width="1.5" stroke-dasharray="4 3"/>'
                . '<text x="' . ($ex - 4) . '" y="' . ($geo['T'] + 12) . '" text-anchor="end" fill="#E2B04A" font-size="12">Enteignung</text></g></svg>', $svg);
        }
        $out .= '<div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('haeuser', '', 'vermoegen') . '><h3>Familienvermögen</h3>' . $svg
            . '<p class="gz-legend"><span><i style="background:' . SW_BO_HOUSE_COL['Rothschild'] . '"></i>Haus Rothschild</span><span><i style="background:'
            . SW_BO_HOUSE_COL['Preismauerer'] . '"></i>Haus Preismauerer</span></p></div>';
    } else {
        $out .= '<div class="gz-chart-box"><h3>Familienvermögen</h3><p class="sw-muted">Das Vermögen wird jede volle Stunde gemessen – ab der zweiten Messung steht hier die Kurve.</p></div>';
    }

    // Graph: Gewinn je Tag (aus der kumulierten Messung)
    $daily = [];
    foreach (['Rothschild', 'Preismauerer'] as $f) {
        $prevDay = null; $prevVal = null;
        foreach ($hist as $h) {
            if ($h['fam'] !== $f) continue;
            $day = (new DateTimeImmutable('@' . $h['hour']))->setTimezone(wp_timezone())->setTime(0, 0)->getTimestamp();
            $daily[$day][$f] = (int) $h['gewinn'];  // Stand am Tagesende (letzte Messung)
        }
    }
    ksort($daily);
    $bars = []; $last = ['Rothschild' => null, 'Preismauerer' => null];
    foreach ($daily as $day => $v) {
        foreach (['Rothschild', 'Preismauerer'] as $f) {
            $cur = $v[$f] ?? $last[$f];
            $bars[$day][$f] = $cur !== null && $last[$f] !== null ? $cur - $last[$f] : ($cur ?? 0);
            if ($cur !== null) $last[$f] = $cur;
        }
    }
    $anyProfit = false;
    foreach ($bars as $v) foreach ($v as $x) if ($x != 0) $anyProfit = true;
    // Noch kein einziges Geschäft der Wölfe (kein Kauf, kein Verkauf, kein Gewinn im Verlauf): ein flacher Kasten statt Balken-Hinweis und Nullen-Statistik
    $ohneGeschaeft = !$anyProfit && !$strat && !$best;
    foreach ($stats as $st) $ohneGeschaeft = $ohneGeschaeft && !(int) $st['kaeufe'] && !(int) $st['verkaeufe'];
    $ohneGeschaeft = $ohneGeschaeft && function_exists('sw_leer');
    if ($ohneGeschaeft) {
        $out .= sw_leer('boerse', ['klein' => true, 'text' => 'Noch keine abgeschlossenen Geschäfte – die Wölfe beobachten den Markt mindestens sechs Stunden, bevor sie zuschlagen. '
            . 'Sobald der erste Gewinn verbucht ist, stehen hier Balken und Statistik beider Häuser.']);
    }
    if (!$ohneGeschaeft) $out .= '<div class="gz-chart-box' . ($bars && $anyProfit ? ' gz-bo-open" ' . sw_bo_open_attr('haeuser', '', 'gewinn') : '"') . '><h3>Gewinn je Tag</h3>' . ($bars && $anyProfit ? sw_bo_house_bars(array_slice($bars, -30, null, true))
        . '<p class="gz-legend"><span><i style="background:' . SW_BO_HOUSE_COL['Rothschild'] . '"></i>Rothschild</span><span><i style="background:'
        . SW_BO_HOUSE_COL['Preismauerer'] . '"></i>Preismauerer</span><span>realisierte Gewinne aus Verkäufen, Verluste unter der Linie</span></p></div>'
        : '<p class="sw-muted">Noch keine abgeschlossenen Geschäfte – die Wölfe beobachten den Markt mindestens sechs Stunden, bevor sie zuschlagen. '
            . 'Sobald der erste Gewinn verbucht ist, stehen hier die Balken beider Häuser.</p></div>');

    // Statistik
    $row = function (string $label, callable $f) use ($stats) {
        return '<tr><th scope="row">' . $label . '</th><td class="num">' . $f($stats['Rothschild'] ?? []) . '</td><td class="num">' . $f($stats['Preismauerer'] ?? []) . '</td></tr>';
    };
    if (!$ohneGeschaeft) $out .= '<h2>Statistik</h2><div class="sw-table-wrap"><table class="sw-table gz-house-stats"><thead><tr><th></th><th class="num gz-c-rot">Rothschild</th>'
        . '<th class="num gz-c-blau">Preismauerer</th></tr></thead><tbody>'
        . $row('Käufe', fn($s) => number_format_i18n((int) ($s['kaeufe'] ?? 0)))
        . $row('Eingesetztes Gold', fn($s) => sw_bo_money((int) ($s['eingesetzt'] ?? 0)))
        . $row('Verkäufe', fn($s) => number_format_i18n((int) ($s['verkaeufe'] ?? 0)))
        . $row('Trefferquote', fn($s) => (int) ($s['verkaeufe'] ?? 0) ? number_format_i18n(100 * (int) $s['treffer'] / (int) $s['verkaeufe'], 0) . ' %' : '–')
        . $row('Rendite je Verkauf', fn($s) => (int) ($s['einkauf'] ?? 0) ? sw_bo_pct((int) $s['gewinn'] / (int) $s['einkauf']) : '–')
        . $row('Gewinn insgesamt', fn($s) => isset($s['gewinn']) ? ((int) $s['gewinn'] < 0 ? '−' : '') . sw_bo_money(abs((int) $s['gewinn'])) : '–')
        . '</tbody></table></div>';
    if ($strat) {
        $out .= '<h3>Nach Strategie</h3><div class="sw-table-wrap"><table class="sw-table gz-house-stats"><thead><tr><th>Strategie</th><th class="num gz-c-rot">Rothschild</th>'
            . '<th class="num gz-c-blau">Preismauerer</th></tr></thead><tbody>';
        foreach ($strat as $name => $by2) {
            $cell = fn($f) => isset($by2[$f]) ? (int) $by2[$f]['n'] . '× · ' . ((int) $by2[$f]['gewinn'] < 0 ? '−' : '+') . sw_bo_money(abs((int) $by2[$f]['gewinn'])) : '–';
            $out .= '<tr><th scope="row" title="' . esc_attr(SW_BO_WOLF_STRAT[$name] ?? '') . '">' . esc_html($name) . '</th><td class="num">' . $cell('Rothschild')
                . '</td><td class="num">' . $cell('Preismauerer') . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
    }

    $out .= sw_bo_gilden_html();

    // Duelle der Häuser + alle Wölfe
    if ($db2 = sw_lm_connect()) {
        $n = sw_lm_db_names();
        $horde = implode(',', SW_BO_HORDE_RACES);
        $famc = "IF(c.race IN ($horde), 'Rothschild', 'Preismauerer')";
        $duel = [];
        foreach (sw_lm_rows($db2, "SELECT $famc AS fam, h.strategie, COUNT(*) AS n FROM {$n['char']}.sw_boerse_handel h
            JOIN {$n['char']}.characters c ON c.guid = h.guid WHERE h.art = 'duell' GROUP BY fam, h.strategie") as $r) $duel[$r['fam']][$r['strategie']] = (int) $r['n'];
        $dl = sw_bo_trades($db2, "h.art = 'duell'", 8);
        $dd = ['names' => sw_bo_items($db2, array_column($dl, 'entry'))];
        $wolves = sw_lm_rows($db2, "SELECT c.name, c.race, c.money $base ORDER BY c.money DESC");
        mysqli_close($db2);
        $out .= '<h2>Duelle der Häuser</h2><p class="sw-muted">Die Häuser schenken sich nichts: Wölfe überbieten die Gebote des Gegenhauses, unterbieten dessen Angebote '
            . 'und schnappen ihm Schnäppchen weg. Der eigenen Familie lassen sie dagegen immer den Vortritt.</p>';
        $sum = fn($f) => array_sum($duel[$f] ?? []);
        $out .= '<div class="gz-duel">';
        foreach (['Rothschild', 'Preismauerer'] as $f) {
            $out .= '<div class="gz-house gz-house-' . strtolower($f) . '"><p class="gz-house-name">Haus ' . $f . ' greift an</p><p class="gz-house-gold">' . $sum($f)
                . ' <small>Duelle</small></p><div class="gz-kv"><div>überboten<b>' . (int) ($duel[$f]['überbietet'] ?? 0) . '</b></div><div>unterboten<b>'
                . (int) ($duel[$f]['unterbietet'] ?? 0) . '</b></div><div>weggeschnappt<b>' . (int) ($duel[$f]['schnappt weg'] ?? 0) . '</b></div></div></div>';
        }
        $out .= '</div>' . ($dl ? '<ul class="gz-list gz-wolf-feed">' . implode('', array_map(fn($t) => sw_bo_trade_line($dd, $t), $dl)) . '</ul>'
            : '<p class="sw-muted">Noch kein Duell – sobald sich zwei Wölfe verschiedener Häuser bei derselben Ware begegnen, steht es hier.</p>');
    }

    // Reichste Wölfe
    if ($top) {
        $out .= '<h2>Die reichsten Wölfe</h2><div class="sw-table-wrap"><table class="sw-table"><thead><tr><th></th><th>Wolf</th><th>Haus</th>'
            . '<th class="num">Vermögen</th><th class="num">Gewinn diese Woche</th></tr></thead><tbody>';
        foreach ($top as $i => $w) {
            $f = sw_bo_family((int) $w['race']);
            $g = (int) $w['woche'];
            $out .= '<tr><td class="rk">' . ($i + 1) . '</td><td>' . sw_bo_wolf_link($w) . '</td>'
                . '<td><span class="gz-house-tag gz-house-' . strtolower($f) . '">' . $f . '</span></td><td class="num">' . sw_bo_money((int) $w['money']) . '</td><td class="num">'
                . ($w['woche'] === null ? '–' : '<span class="' . ($g >= 0 ? 'gz-up' : 'gz-down') . '">' . ($g >= 0 ? '+' : '−') . sw_bo_money(abs($g)) . '</span>') . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
    }
    if ($best) {
        $out .= '<h2>Die besten Geschäfte</h2><ul class="gz-list gz-wolf-feed">' . implode('', array_map(fn($t) => sw_bo_trade_line($d, $t), $best)) . '</ul>';
    }
    if (!empty($wolves)) {
        $out .= '<h2>Alle Wölfe</h2><p class="sw-muted">Nach Vermögen, ein Klick zeigt alle Geschäfte.</p><div class="gz-wolf-cols">';
        foreach (['Rothschild', 'Preismauerer'] as $f) {
            $list = array_filter($wolves, fn($w) => sw_bo_family((int) $w['race']) === $f);
            $out .= '<div><h3 class="gz-c-' . ($f === 'Rothschild' ? 'rot' : 'blau') . '">Haus ' . $f . ' <small class="sw-muted">' . count($list) . '</small></h3><ol class="gz-wolf-all">';
            foreach ($list as $w) $out .= '<li>' . sw_bo_wolf_link($w) . ' <span class="sw-muted">' . esc_html(number_format_i18n(intdiv((int) $w['money'], 10000))) . ' g</span></li>';
            $out .= '</ol></div>';
        }
        $out .= '</div>';
    }
    return $out . '<p class="sw-muted">Vermögen = Gold aller Wölfe eines Hauses, stündlich gemessen. Gewinne sind realisiert, also erst gezählt, wenn eine Ware '
        . 'tatsächlich verkauft ist. Haus Rothschild sind die Wölfe der Horde, Haus Preismauerer die der Allianz.</p></div>';
}


// ---------------------------------------------------------------- Handelsseite eines Wolfs (/boerse/wolf/<name>/)

function sw_bo_wolf_page(string $name): string {
    $back = '<p class="gz-crumb"><a href="' . esc_url(home_url('/boerse/')) . '">Börse von Azeroth</a> › <a href="' . esc_url(home_url('/boerse/haeuser/'))
        . '">Wölfe der Beutebucht</a></p>';
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return '<div class="gz-wrap">' . $back . '<p class="sw-notice">Die Spieldatenbank ist gerade nicht erreichbar.</p></div>';
    $n = sw_lm_db_names();
    $esc = mysqli_real_escape_string($db, $name);
    $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.level, c.money, c.online FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.name = '$esc' AND UPPER(a.username) LIKE 'RNDBOT%'")[0] ?? null;
    if (!$c || !sw_bo_is_wolf((int) $c['guid'], (int) $c['race'])) {
        mysqli_close($db);
        return '<div class="gz-wrap">' . $back . '<p class="sw-notice">' . esc_html($name) . ' ist kein Wolf der Beutebucht. Eine Liste aller Wölfe steht auf der '
            . '<a href="' . esc_url(home_url('/boerse/haeuser/')) . '">Häuserseite</a>.</p></div>';
    }
    $g = (int) $c['guid'];
    $per = 50;
    $seite = max(1, (int) ($_GET['seite'] ?? 1));
    $reg = sw_lm_rows($db, "SELECT startgold, seit FROM {$n['char']}.sw_boerse_woelfe WHERE guid = $g")[0] ?? null;
    $st = sw_lm_rows($db, "SELECT COUNT(*) AS alle, SUM(art = 'kauf') AS kaeufe, SUM(IF(art = 'kauf', preis, 0)) AS eingesetzt, SUM(art = 'verkauf') AS verkaeufe,
            SUM(art = 'verkauf' AND preis > einkauf) AS treffer, SUM(IF(art = 'verkauf', CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED), 0)) AS gewinn, SUM(IF(art = 'verkauf', einkauf, 0)) AS einkauf,
            SUM(art = 'duell') AS duelle FROM {$n['char']}.sw_boerse_handel WHERE guid = $g")[0] ?? [];
    $gegen = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_boerse_handel WHERE art = 'duell' AND gegner = $g")[0]['n'] ?? 0);
    $curve = sw_lm_rows($db, "SELECT zeit, CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED) AS g FROM {$n['char']}.sw_boerse_handel WHERE guid = $g AND art = 'verkauf' ORDER BY id");
    $rows = sw_bo_trades($db, "h.guid = $g OR (h.art = 'duell' AND h.gegner = $g)", $per * $seite);
    $rows = array_slice($rows, ($seite - 1) * $per, $per);
    $d = ['names' => sw_bo_items($db, array_column($rows, 'entry'))];
    mysqli_close($db);

    $fam = sw_bo_family((int) $c['race']);
    $out = '<div class="gz-wrap gz-boerse alignwide">' . $back . '<div class="gz-wolf-card gz-house-' . strtolower($fam) . '"><p class="gz-wolf-title">Wolf der Beutebucht '
        . '<span class="gz-house-tag">Haus ' . $fam . '</span></p><p>' . (function_exists('sw_p_char_link') ? sw_p_char_link($c) : esc_html($c['name']))
        . (($gn = sw_bo_gilde_von((int) $c['guid'])) !== '' ? ' · <a href="' . esc_url(home_url('/gilde/' . rawurlencode($gn) . '/')) . '">&lt;' . esc_html($gn) . '&gt;</a>' : '')
        . ($c['online'] ? ' <span class="sw-online">● online</span>' : '') . '</p><p class="gz-wolf-stats"><span>Vermögen ' . sw_bo_money((int) $c['money']) . '</span>'
        . ($reg ? '<span class="sw-muted">Startkapital ' . sw_bo_money((int) $reg['startgold']) . ' · an der Börse seit ' . esc_html(wp_date('j. F, H:i', (int) $reg['seit'])) . ' Uhr</span>'
            : '<span class="sw-muted">noch nie an der Börse gewesen</span>') . '</p></div>';
    $gw = (int) ($st['gewinn'] ?? 0);
    $out .= '<div class="gz-cards">'
        . '<div class="gz-card"><p class="gz-label">Gewinn</p><p class="gz-value ' . ($gw >= 0 ? 'gz-up' : 'gz-down') . '">' . ($gw >= 0 ? '+' : '−') . sw_bo_money(abs($gw)) . '</p><p class="gz-sub">aus '
        . (int) ($st['verkaeufe'] ?? 0) . ' Verkäufen</p></div>'
        . '<div class="gz-card"><p class="gz-label">Käufe</p><p class="gz-value">' . (int) ($st['kaeufe'] ?? 0) . '</p><p class="gz-sub">' . sw_bo_money((int) ($st['eingesetzt'] ?? 0)) . ' eingesetzt</p></div>'
        . '<div class="gz-card"><p class="gz-label">Trefferquote</p><p class="gz-value">' . ((int) ($st['verkaeufe'] ?? 0) ? number_format_i18n(100 * (int) $st['treffer'] / (int) $st['verkaeufe'], 0) . ' %' : '–')
        . '</p><p class="gz-sub">Rendite ' . ((int) ($st['einkauf'] ?? 0) ? sw_bo_pct($gw / (int) $st['einkauf']) : '–') . '</p></div>'
        . '<div class="gz-card"><p class="gz-label">Duelle</p><p class="gz-value">' . (int) ($st['duelle'] ?? 0) . '</p><p class="gz-sub">selbst ausgebootet: ' . $gegen . '</p></div></div>';
    if (count($curve) >= 2) {
        $pts = [];
        $sum = 0;
        foreach ($curve as $r) { $sum += (int) $r['g']; $pts[] = [(int) $r['zeit'], $sum]; }
        $from = $pts[0][0] - 600; $to = end($pts)[0] + 600;
        $out .= '<div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('wolf', (string) $g, 'gewinn') . '><h3>Gewinnkurve</h3>' . sw_bo_svg_multi([['pts' => $pts, 'color' => SW_BO_HOUSE_COL[$fam]]], $from, $to, 'Gewinn von ' . $c['name'],
            fn($v) => ($v < 0 ? '−' : '') . sw_bo_short(abs($v)), 640, 200, 0.0) . '<p class="gz-legend"><span><i style="background:' . SW_BO_HOUSE_COL[$fam] . '"></i>'
            . 'aufsummierter Gewinn aus Verkäufen</span></p></div>';
    }
    $out .= '<h2>Alle Geschäfte</h2>';
    if (!$rows) return $out . '<p class="sw-muted">' . esc_html($c['name']) . ' beobachtet den Markt noch – Wölfe handeln erst nach mehreren Stunden Beobachtung.</p></div>';
    $art = ['kauf' => 'Kauf', 'angebot' => 'Angebot', 'verkauf' => 'Verkauf', 'duell' => 'Duell'];
    $out .= '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Wann</th><th>Was</th><th>Ware</th><th class="num">Menge</th><th class="num">Betrag</th>'
        . '<th class="num">Gewinn</th><th>Strategie / Gegner</th></tr></thead><tbody>';
    foreach ($rows as $t) {
        $mine = (int) $t['guid'] === $g;
        $what = $art[$t['art']] ?? $t['art'];
        if ($t['art'] === 'duell') $what = $mine ? '⚔ ' . esc_html($t['strategie']) : '⚔ wurde ausgebootet';
        $other = '';
        if ($t['art'] === 'duell') {
            $o = $mine ? ['name' => $t['gname'], 'race' => $t['grace']] : ['name' => $t['name'], 'race' => $t['race']];
            $other = !empty($o['name']) ? sw_bo_wolf_link($o) : '';
        } elseif ($t['strategie'] !== '') {
            $other = '<span class="gz-pill" title="' . esc_attr(SW_BO_WOLF_STRAT[$t['strategie']] ?? '') . '">' . esc_html($t['strategie']) . '</span>';
        }
        $gain = $t['art'] === 'verkauf' ? (int) $t['preis'] - (int) $t['einkauf'] : null;
        $out .= '<tr><td class="num">' . esc_html(wp_date('j.n. H:i', (int) $t['zeit'])) . '</td><td>' . $what . '</td><td>' . sw_bo_name($d, (int) $t['entry']) . '</td><td class="num">'
            . (int) $t['menge'] . '</td><td class="num">' . sw_bo_money((int) $t['preis']) . '</td><td class="num">'
            . ($gain === null ? '' : '<span class="' . ($gain >= 0 ? 'gz-up' : 'gz-down') . '">' . ($gain >= 0 ? '+' : '−') . sw_bo_money(abs($gain)) . '</span>') . '</td><td>' . $other . '</td></tr>';
    }
    $out .= '</tbody></table></div>';
    $total = (int) ($st['alle'] ?? 0) + $gegen;
    if ($total > $per) {
        $pages = (int) ceil($total / $per);
        $out .= '<nav class="sw-pager">' . ($seite > 1 ? '<a href="' . esc_url(add_query_arg('seite', $seite - 1)) . '">← neuer</a> ' : '')
            . 'Seite ' . $seite . ' von ' . $pages . ($seite < $pages ? ' <a href="' . esc_url(add_query_arg('seite', $seite + 1)) . '">älter →</a>' : '') . '</nav>';
    }
    return $out . '</div>';
}

// ---------------------------------------------------------------- Große Diagramm-Ansicht (wie Serverstatus / CloudWatch)
/*
 * REST sw/v1/boerse/reihe?art=ware|index|haeuser|wolf&id=…&von=&bis= → Punkte in passender Auflösung (1 Std … 1 Tag, höchstens
 * ~300 Punkte) plus die Kennzahlen mit ihren Reihen; der Viewer (theme-sw/features/boerse-viewer.js) zeichnet daraus.
 * Marker: Marktreform und Server-Neustarts (die Wölfe verlieren dabei ihr Gedächtnis).
 */
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/boerse/reihe', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'sw_bo_rest_reihe']);
});

function sw_bo_open_attr(string $art, string $id, string $metric): string {
    return 'data-bo-art="' . esc_attr($art) . '" data-bo-id="' . esc_attr($id) . '" data-bo-metric="' . esc_attr($metric)
        . '" tabindex="0" role="button" aria-label="Vergrößern: Zoom und Zeitraum wählen"';
}

function sw_bo_rest_reihe(WP_REST_Request $req) {
    global $wpdb;
    $art = (string) $req['art'];
    $id = (string) $req['id'];
    $now = time();
    $P = sw_bo_t('prices');
    $Hh = sw_bo_t('hours');
    // frühester Messpunkt je Art
    if ($art === 'ware') $first = (int) $wpdb->get_var($wpdb->prepare("SELECT MIN(hour) FROM $P WHERE item = %d", (int) $id));
    elseif ($art === 'haeuser') { sw_bo_houses_install(); $first = (int) $wpdb->get_var('SELECT MIN(hour) FROM ' . sw_bo_t('haeuser')); }
    elseif ($art === 'geld') { sw_bo_geld_install(); $first = (int) $wpdb->get_var('SELECT MIN(hour) FROM ' . sw_bo_t('geld')); }
    elseif ($art === 'umsatz') $first = (int) $wpdb->get_var('SELECT MIN(hour) FROM ' . sw_bo_t('kurs'));
    elseif ($art === 'werk') {
        $first = 0;
        if ($db = sw_lm_connect()) {
            $n = sw_lm_db_names();
            $first = (int) (sw_lm_rows($db, "SELECT MIN(zeit) AS z FROM {$n['char']}.sw_boerse_handel WHERE art IN ('herstellung', 'werkverkauf')")[0]['z'] ?? 0);
            mysqli_close($db);
        }
    }
    elseif ($art === 'wolf') {
        $first = 0;
        if ($db = sw_lm_connect()) {
            $n = sw_lm_db_names();
            $first = (int) (sw_lm_rows($db, "SELECT MIN(zeit) AS z FROM {$n['char']}.sw_boerse_handel WHERE guid = " . (int) $id)[0]['z'] ?? 0);
            mysqli_close($db);
        }
    } else $first = (int) $wpdb->get_var("SELECT MIN(hour) FROM $Hh");
    $min = $first ?: $now - DAY_IN_SECONDS;
    $bis = min($now, max($min + 3 * HOUR_IN_SECONDS, (int) ($req['bis'] ?: $now)));
    $von = max($min - HOUR_IN_SECONDS, min($bis - 3 * HOUR_IN_SECONDS, (int) ($req['von'] ?: $bis - 7 * DAY_IN_SECONDS)));
    $b = 3600;
    foreach ([3600, 7200, 10800, 21600, 43200, 86400] as $step) {
        $b = $step;
        if (($bis - $von) / $step <= 300) break;
    }
    $half = intdiv($b, 2);
    $out = ['von' => $von, 'bis' => $bis, 'min' => $min, 'schritt' => $b, 'punkte' => [], 'metriken' => [], 'reihenfolge' => [], 'titel' => '', 'marker' => []];

    if ($art === 'ware') {
        $item = (int) $id;
        // Kurs aus Verkäufen (Stufen): je Zeitfenster der zuletzt gültige Kurs
        $kr = $wpdb->get_results($wpdb->prepare('SELECT hour, kurs FROM ' . sw_bo_t('kurs') . ' WHERE item = %d ORDER BY hour', $item), ARRAY_N);
        $j = 0; $k = null;
        foreach ($wpdb->get_results($wpdb->prepare("SELECT FLOOR(hour / %d) * %d AS t, AVG(median) AS m, MIN(minp) AS lo, AVG(n) AS n, AVG(qty) AS q
            FROM $P WHERE item = %d AND hour >= %d AND hour <= %d GROUP BY t ORDER BY t", $b, $b, $item, $von - $b, $bis), ARRAY_A) as $r) {
            while ($j < count($kr) && (int) $kr[$j][0] < (int) $r['t'] + $b) $k = (int) $kr[$j++][1];
            $out['punkte'][] = [(int) $r['t'] + $half, round((float) $r['m']), (int) $r['lo'], round((float) $r['n'], 1), round((float) $r['q']), $k, 0];
        }
        // Verkäufe je Zeitfenster
        if ($kr && $out['punkte']) {
            $sold = [];
            foreach ($wpdb->get_results($wpdb->prepare('SELECT FLOOR(hour / %d) * %d AS t, SUM(sold) FROM ' . sw_bo_t('kurs') . ' WHERE item = %d AND hour >= %d AND hour <= %d GROUP BY t',
                $b, $b, $item, $von - $b, $bis), ARRAY_N) as [$t, $c]) $sold[(int) $t + $half] = (int) $c;
            foreach ($out['punkte'] as &$pt) $pt[6] = $sold[$pt[0]] ?? 0;
            unset($pt);
        }
        $name = '';
        if ($db = sw_lm_connect()) { $name = sw_bo_items($db, [$item])[$item]['name'] ?? ''; mysqli_close($db); }
        $out['titel'] = $name ?: 'Ware ' . $item;
        $out['metriken'] = [
            'preis' => ['titel' => 'Preis je Stück', 'einheit' => 'geld', 'serien' => array_merge($kr ? [['i' => 5, 'label' => 'Kurs (bezahlter Preis)', 'color' => '#E2B04A', 'area' => true]] : [], [
                ['i' => 1, 'label' => 'Mittel der Angebote', 'color' => $kr ? '#C9A0DC' : '#E2B04A', 'area' => !$kr, 'dash' => (bool) $kr, 'hidden' => (bool) $kr],
                ['i' => 2, 'label' => 'Günstigstes Angebot', 'color' => '#69CCF0', 'dash' => true]])],
            'verkaeufe' => ['titel' => 'Verkäufe', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [['i' => 6, 'label' => 'Verkäufe', 'color' => '#69CCF0', 'area' => true]]],
            'angebote' => ['titel' => 'Angebot', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [
                ['i' => 3, 'label' => 'Angebote', 'color' => '#C9A0DC', 'area' => true], ['i' => 4, 'label' => 'Stück im Angebot', 'color' => '#8BC34A', 'dash' => true, 'hidden' => true]]],
        ];
    } elseif ($art === 'index') {
        $m = sw_bo_market();
        $keys = array_keys($m['idx'] ?? []);
        $buck = [];
        foreach ($keys as $ki => $k) {
            foreach ($m['idx'][$k]['pts'] as [$t, $v]) {
                if ($t < $von - $b || $t > $bis) continue;
                $bt = intdiv($t, $b) * $b;
                $buck[$bt][$ki][] = (float) $v;
            }
        }
        foreach ($wpdb->get_results($wpdb->prepare("SELECT FLOOR(hour / %d) * %d AS t, AVG(offers) AS o, AVG(total) AS w FROM $Hh WHERE hour >= %d AND hour <= %d GROUP BY t",
            $b, $b, $von - $b, $bis), ARRAY_A) as $r) {
            $buck[(int) $r['t']]['o'] = round((float) $r['o']);
            $buck[(int) $r['t']]['w'] = round((float) $r['w']);
        }
        ksort($buck);
        $cols = count($keys);
        foreach ($buck as $t => $vals) {
            $row = [$t + $half];
            for ($ki = 0; $ki < $cols; $ki++) $row[] = isset($vals[$ki]) ? round(array_sum($vals[$ki]) / count($vals[$ki]), 2) : null;
            $row[] = $vals['o'] ?? null;
            $row[] = $vals['w'] ?? null;
            $out['punkte'][] = $row;
        }
        $farben = ['#E2B04A', '#C9A0DC', '#9E9E9E', '#8BC34A', '#B5835A', '#69CCF0', '#E07BB5', '#E0645A', '#F4E3B5'];
        $serien = [];
        foreach ($keys as $ki => $k) {
            $serien[] = ['i' => $ki + 1, 'label' => $m['idx'][$k]['name'], 'color' => $farben[$ki % count($farben)], 'hidden' => $k !== 'gold' && $k !== $id];
        }
        $out['titel'] = 'Börse von Azeroth';
        $out['metriken'] = [
            'indizes' => ['titel' => 'Indizes', 'einheit' => 'index', 'hint' => 'Start = 100; Reihen über die Legende ein- und ausblenden', 'serien' => $serien],
            'angebote' => ['titel' => 'Angebote gesamt', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [['i' => $cols + 1, 'label' => 'Angebote', 'color' => '#C9A0DC', 'area' => true]]],
            'wert' => ['titel' => 'Wert aller Angebote', 'einheit' => 'geld', 'nullbasis' => true, 'serien' => [['i' => $cols + 2, 'label' => 'Sofortkaufwert', 'color' => '#E2B04A', 'area' => true]]],
        ];
    } elseif ($art === 'haeuser') {
        $rows = $wpdb->get_results($wpdb->prepare('SELECT FLOOR(hour / %d) * %d AS t, fam, AVG(gold) AS g, MAX(gewinn) AS w, AVG(n) AS n FROM ' . sw_bo_t('haeuser')
            . ' WHERE hour >= %d AND hour <= %d GROUP BY t, fam ORDER BY t', $b, $b, $von - $b, $bis), ARRAY_A);
        $buck = [];
        foreach ($rows as $r) $buck[(int) $r['t']][$r['fam']] = $r;
        foreach ($buck as $t => $f) {
            $R = $f['Rothschild'] ?? null;
            $Q = $f['Preismauerer'] ?? null;
            $out['punkte'][] = [$t + $half, $R ? round((float) $R['g']) : null, $Q ? round((float) $Q['g']) : null, $R ? (int) $R['w'] : null, $Q ? (int) $Q['w'] : null,
                $R ? round((float) $R['n']) : null, $Q ? round((float) $Q['n']) : null];
        }
        $out['titel'] = 'Rothschild gegen Preismauerer';
        $rc = SW_BO_HOUSE_COL['Rothschild'];
        $pc = SW_BO_HOUSE_COL['Preismauerer'];
        $out['metriken'] = [
            'vermoegen' => ['titel' => 'Familienvermögen', 'einheit' => 'geld', 'serien' => [['i' => 1, 'label' => 'Haus Rothschild', 'color' => $rc], ['i' => 2, 'label' => 'Haus Preismauerer', 'color' => $pc]]],
            'gewinn' => ['titel' => 'Gewinn (aufsummiert)', 'einheit' => 'geld', 'hint' => 'realisierte Gewinne aus Verkäufen seit Beginn', 'serien' => [
                ['i' => 3, 'label' => 'Haus Rothschild', 'color' => $rc], ['i' => 4, 'label' => 'Haus Preismauerer', 'color' => $pc]]],
            'mitglieder' => ['titel' => 'Wölfe', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [['i' => 5, 'label' => 'Haus Rothschild', 'color' => $rc], ['i' => 6, 'label' => 'Haus Preismauerer', 'color' => $pc]]],
        ];
    } elseif ($art === 'wolf') {
        $g = (int) $id;
        $name = '';
        $fam = 'Rothschild';
        if ($db = sw_lm_connect()) {
            $n = sw_lm_db_names();
            $c = sw_lm_rows($db, "SELECT name, race FROM {$n['char']}.characters WHERE guid = $g")[0] ?? null;
            if ($c) { $name = $c['name']; $fam = sw_bo_family((int) $c['race']); }
            $sum = 0;
            $buck = [];
            foreach (sw_lm_rows($db, "SELECT zeit, CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED) AS g FROM {$n['char']}.sw_boerse_handel WHERE guid = $g AND art = 'verkauf' AND zeit <= $bis ORDER BY id") as $r) {
                $sum += (int) $r['g'];
                $buck[intdiv((int) $r['zeit'], $b) * $b] = $sum;
            }
            mysqli_close($db);
            $last = null;
            foreach ($buck as $t => $v) {
                if ($t < $von - $b) { $last = $v; continue; }
                $out['punkte'][] = [$t + $half, $v];
            }
            if ($last !== null) array_unshift($out['punkte'], [$von, $last]);
        }
        $out['titel'] = ($name ?: 'Wolf') . ' · Haus ' . $fam;
        $out['metriken'] = ['gewinn' => ['titel' => 'Gewinn (aufsummiert)', 'einheit' => 'geld', 'serien' => [['i' => 1, 'label' => 'Gewinn', 'color' => SW_BO_HOUSE_COL[$fam], 'area' => true]]]];
    } elseif ($art === 'geld') {
        // Geldmenge (stündlich aus sw_bo_geld_sample) und zum Vergleich der Gold-Index: wächst die Geldmenge schneller als die Preise?
        $G = sw_bo_t('geld');
        $idx = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT FLOOR(hour / %d) * %d AS t, AVG(idx) AS i FROM $Hh WHERE idx IS NOT NULL AND hour >= %d AND hour <= %d GROUP BY t",
            $b, $b, $von - $b, $bis), ARRAY_A) as $r) $idx[(int) $r['t']] = (float) $r['i'];
        $base = null;
        $baseIdx = null;
        foreach ($wpdb->get_results($wpdb->prepare("SELECT FLOOR(hour / %d) * %d AS t, AVG(bots) AS g, AVG(bots_n) AS n, AVG(spieler) AS sg, AVG(spieler_n) AS sn
            FROM $G WHERE hour >= %d AND hour <= %d GROUP BY t ORDER BY t", $b, $b, $von - $b, $bis), ARRAY_A) as $r) {
            $t = (int) $r['t'];
            $g = (float) $r['g'];
            $n = max(1.0, (float) $r['n']);
            $um = $g + (float) $r['sg'];   // Goldumlauf = Bots + Spieler
            if ($base === null && $um > 0) $base = $um;
            $ix = $idx[$t] ?? null;
            if ($baseIdx === null && $ix) $baseIdx = $ix;
            $out['punkte'][] = [$t + $half, round($g), round($g / $n), round((float) $r['sg']), round($n), round((float) $r['sn']),
                $base ? round(100 * $um / $base, 2) : null, ($ix && $baseIdx) ? round(100 * $ix / $baseIdx, 2) : null, round($um)];
        }
        $out['titel'] = 'Goldumlauf';
        $out['metriken'] = [
            'umlauf' => ['titel' => 'Goldumlauf', 'einheit' => 'geld', 'serien' => [
                ['i' => 8, 'label' => 'Gold aller Charaktere', 'color' => '#8BC34A', 'area' => true]]],
            'gold' => ['titel' => 'Gold der Bots', 'einheit' => 'geld', 'serien' => [
                ['i' => 1, 'label' => 'Gold aller Bots', 'color' => '#E2B04A', 'area' => true]]],
            'jebot' => ['titel' => 'Gold je Bot', 'einheit' => 'geld', 'serien' => [
                ['i' => 2, 'label' => 'Ø Gold je Bot', 'color' => '#69CCF0', 'area' => true]]],
            'inflation' => ['titel' => 'Goldumlauf gegen Preise', 'einheit' => 'index', 'serien' => [
                ['i' => 6, 'label' => 'Goldumlauf aller Charaktere (Beginn = 100)', 'color' => '#E2B04A'], ['i' => 7, 'label' => 'Gold-Index (Beginn = 100)', 'color' => '#C9A0DC', 'dash' => true]]],
            'spieler' => ['titel' => 'Gold der Spieler', 'einheit' => 'geld', 'serien' => [
                ['i' => 3, 'label' => 'Gold aller Spieler-Charaktere', 'color' => '#8BC34A', 'area' => true]]],
            'anzahl' => ['titel' => 'Charaktere', 'einheit' => 'zahl', 'serien' => [
                ['i' => 4, 'label' => 'Bot-Charaktere', 'color' => '#C9A0DC', 'area' => true], ['i' => 5, 'label' => 'Spieler-Charaktere', 'color' => '#8BC34A', 'dash' => true]]],
        ];
    } elseif ($art === 'umsatz') {
        // Verkäufe aus sw_bo_kurs: Umsatz, Zahl der Verkäufe, Ø je Verkauf, Umsatz der größten Warengruppen
        $K = sw_bo_t('kurs');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT FLOOR(hour / %d) * %d AS t, item, SUM(sold) AS n, SUM(umsatz) AS u FROM $K WHERE hour >= %d AND hour <= %d GROUP BY t, item",
            $b, $b, $von - $b, $bis), ARRAY_A);
        $grp = [];
        if ($rows && ($db = sw_lm_connect())) {
            $n = sw_lm_db_names();
            foreach (sw_lm_rows($db, "SELECT entry, class, subclass FROM {$n['world']}.item_template WHERE entry IN ("
                . implode(',', array_unique(array_map(fn($r) => (int) $r['item'], $rows))) . ')') as $r) {
                $c = (int) $r['class'];
                $grp[(int) $r['entry']] = $c === 7 ? (SW_BO_SUB[7][(int) $r['subclass']] ?? 'Handwerkswaren') : (defined('SW_P_ITEMCLASS') ? (SW_P_ITEMCLASS[$c] ?? 'Sonstiges') : 'Sonstiges');
            }
            mysqli_close($db);
        }
        $buck = []; $gsum = [];
        foreach ($rows as $r) {
            $t = (int) $r['t']; $g = $grp[(int) $r['item']] ?? 'Sonstiges';
            $buck[$t]['n'] = ($buck[$t]['n'] ?? 0) + (int) $r['n'];
            $buck[$t]['u'] = ($buck[$t]['u'] ?? 0) + (int) $r['u'];
            $buck[$t]['g'][$g] = ($buck[$t]['g'][$g] ?? 0) + (int) $r['u'];
            $gsum[$g] = ($gsum[$g] ?? 0) + (int) $r['u'];
        }
        arsort($gsum);
        $gk = array_slice(array_keys($gsum), 0, 6);
        ksort($buck);
        for ($t = intdiv(max($von - $b, (int) ($buck ? array_key_first($buck) : $von)), $b) * $b; $t <= $bis; $t += $b) {   // Lücken = 0 Verkäufe
            $x = $buck[$t] ?? ['n' => 0, 'u' => 0, 'g' => []];
            $row = [$t + $half, $x['u'], $x['n'], $x['n'] ? round($x['u'] / $x['n']) : null];
            foreach ($gk as $g) $row[] = $x['g'][$g] ?? 0;
            $out['punkte'][] = $row;
        }
        $farben = ['#E2B04A', '#69CCF0', '#8BC34A', '#C9A0DC', '#E07BB5', '#B5835A'];
        $out['titel'] = 'Verkäufe im Auktionshaus';
        $out['metriken'] = [
            'umsatz' => ['titel' => 'Umsatz', 'einheit' => 'geld', 'nullbasis' => true, 'serien' => [['i' => 1, 'label' => 'Umsatz', 'color' => '#E2B04A', 'area' => true]]],
            'verkaeufe' => ['titel' => 'Verkäufe', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [['i' => 2, 'label' => 'Verkäufe', 'color' => '#69CCF0', 'area' => true]]],
            'schnitt' => ['titel' => 'Ø je Verkauf', 'einheit' => 'geld', 'serien' => [['i' => 3, 'label' => 'Ø bezahlt je Verkauf', 'color' => '#C9A0DC']]],
            'gruppen' => ['titel' => 'Umsatz nach Warengruppe', 'einheit' => 'geld', 'nullbasis' => true,
                'serien' => array_map(fn($k, $g) => ['i' => 4 + $k, 'label' => $g, 'color' => $farben[$k]], array_keys($gk), $gk)],
        ];
    } elseif ($art === 'werk') {
        // Werkstätten der Bots (sw_boerse_handel): hergestellte und verkaufte Stück, Gewinn
        $buck = [];
        if ($db = sw_lm_connect()) {
            $n = sw_lm_db_names();
            foreach (sw_lm_rows($db, "SELECT FLOOR(zeit / $b) * $b AS t, SUM(IF(art = 'herstellung', menge, 0)) AS h, SUM(IF(art = 'werkverkauf', GREATEST(menge, 1), 0)) AS v,
                SUM(IF(art = 'werkverkauf', CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED), 0)) AS g FROM {$n['char']}.sw_boerse_handel
                WHERE art IN ('herstellung', 'werkverkauf') AND zeit >= " . ($von - $b) . " AND zeit <= $bis GROUP BY t") as $r) $buck[(int) $r['t']] = $r;
            mysqli_close($db);
        }
        for ($t = intdiv($von - $b, $b) * $b; $t <= $bis; $t += $b) {
            $x = $buck[$t] ?? ['h' => 0, 'v' => 0, 'g' => 0];
            $out['punkte'][] = [$t + $half, (int) $x['h'], (int) $x['v'], (int) $x['g']];
        }
        $out['titel'] = 'Werkstätten der Bots';
        $out['metriken'] = [
            'stueck' => ['titel' => 'Hergestellt & verkauft', 'einheit' => 'zahl', 'nullbasis' => true, 'serien' => [
                ['i' => 1, 'label' => 'Hergestellt (Stück)', 'color' => '#C9A0DC', 'area' => true], ['i' => 2, 'label' => 'Verkauft (Stück)', 'color' => '#69CCF0']]],
            'gewinn' => ['titel' => 'Gewinn', 'einheit' => 'geld', 'nullbasis' => true, 'serien' => [['i' => 3, 'label' => 'Gewinn', 'color' => '#4caf7d', 'area' => true]]],
        ];
    } else {
        return new WP_Error('sw_bo_art', 'Unbekannte Reihe', ['status' => 400]);
    }
    $out['reihenfolge'] = array_keys($out['metriken']);
    // Marker: Marktreform und Server-Neustarts
    // Markierungen (im Viewer je Art ein-/ausblendbar): Marktreform, Server-Neustarts, Stadtbelagerungen (als Band von Beginn bis
    // Ende), Marktmeldungen des Worldservers (Kriegsgerüchte, Schlachtzugswoche, Feste, Erholung – Panik/Krieg zeigt die Belagerung)
    foreach (sw_bo_reformen() as $r) {
        if ($r['t'] >= $von && $r['t'] <= $bis) $out['marker'][] = ['t' => $r['t'], 'art' => 'reform', 'text' => $r['titel']];
    }
    foreach (sw_bo_kapitel_marker() as $m) {   // Kapitel-, Akt- und Zeitalterwechsel
        if ($m['t'] >= $von && $m['t'] <= $bis) $out['marker'][] = ['t' => $m['t'], 'art' => $m['stufe'] === 'neubeginn' ? 'neubeginn' : 'kapitel',
            'text' => $m['text'], 'stufe' => $m['stufe']];
    }
    if ($db = sw_lm_connect()) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT starttime FROM {$n['auth']}.uptime WHERE realmid = 1 AND starttime >= $von AND starttime <= $bis ORDER BY starttime") as $u) {
            $out['marker'][] = ['t' => (int) $u['starttime'], 'art' => 'neustart', 'text' => 'Server-Neustart', 'grau' => true];
        }
        $have = [];
        foreach (sw_lm_rows($db, "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . esc_sql(trim($n['char'], '`'))
            . "' AND TABLE_NAME IN ('sw_livemap_siege_history', 'sw_boerse_meldung')") as $r) $have[$r['t']] = true;
        if (isset($have['sw_livemap_siege_history'])) {
            $cities = ['Stormwind' => 'Sturmwind', 'Ironforge' => 'Eisenschmiede', 'Darnassus' => 'Darnassus', 'Exodar' => 'Die Exodar',
                'Orgrimmar' => 'Orgrimmar', 'Undercity' => 'Unterstadt', 'ThunderBluff' => 'Donnerfels', 'Thunder Bluff' => 'Donnerfels', 'Silvermoon' => 'Silbermond'];
            foreach (sw_lm_rows($db, "SELECT name, started, ended, outcome FROM {$n['char']}.sw_livemap_siege_history
                WHERE ended >= $von AND started <= $bis ORDER BY started") as $b) {
                $city = $cities[$b['name']] ?? $b['name'];
                $out['marker'][] = ['t' => (int) $b['started'], 'bis' => (int) $b['ended'], 'art' => 'belagerung',
                    'text' => 'Belagerung von ' . $city . ($b['outcome'] !== '' ? ' – ' . $b['outcome'] : '')];
            }
        }
        if (isset($have['sw_boerse_meldung'])) {
            foreach (sw_lm_rows($db, "SELECT zeit, titel FROM {$n['char']}.sw_boerse_meldung WHERE zeit >= $von AND zeit <= $bis
                AND art NOT IN ('panik', 'krieg') ORDER BY zeit") as $m) {
                $out['marker'][] = ['t' => (int) $m['zeit'], 'art' => 'meldung', 'text' => $m['titel']];
            }
        }
        mysqli_close($db);
    }
    $res = new WP_REST_Response($out);
    $res->header('Cache-Control', 'public, max-age=60');
    return $res;
}

// ---------------------------------------------------------------- Kursziele aus echten Geschäften (statt Rechenregeln)
/*
 * Akteure einer Ware: Gilden (über guild_member), das Handelskontor (Konto AHBOT) und gildenlose Händler. Ihre Geschäfte:
 * laufende Angebote und Gebote im Auktionshaus, abgeschlossene Käufe und Verkäufe der letzten 7 Tage aus sw_ah_verkauf.
 * Kursziel = mittlerer Stückpreis dieser Geschäfte; über dem Kurs (+5 %) → teurer,
 * darunter (−5 %) → billiger, sonst zum Kurs. Gewicht = Zahl der Geschäfte. Gilden echter Spieler nur für Angemeldete.
 */
function sw_bo_targets_real(int $id, int $cur): array {
    if ($cur <= 0 || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $C = $n['char']; $A = $n['auth'];
    $who = function ($user, $guild) {
        $user = strtoupper((string) $user);
        if ($user === 'AHBOT') return ['Handelskontor', ''];
        $bot = str_starts_with($user, 'RNDBOT');
        if ($guild !== null && $guild !== '' && ($bot || is_user_logged_in())) return [(string) $guild, home_url('/gilde/' . rawurlencode((string) $guild) . '/')];
        return [$bot ? 'Händler ohne Gilde' : 'Abenteurer', ''];
    };
    $act = [];
    $add = function (array $k, string $kind, float $unit) use (&$act) {
        $key = $k[0];
        $act[$key] ??= ['who' => $k[0], 'link' => $k[1], 'units' => [], 'ask' => [], 'bid' => [], 'kauf' => 0, 'verkauf' => 0];
        $act[$key]['units'][] = $unit;
        if ($kind === 'ask' || $kind === 'bid') $act[$key][$kind][] = $unit; else $act[$key][$kind]++;
    };
    foreach (sw_lm_rows($db, "SELECT ah.buyguid AS b, ah.buyoutprice AS bo, ah.lastbid AS lb, GREATEST(ii.count, 1) AS c,
            ao.username AS ou, go.name AS og, ab.username AS bu, gb.name AS bg
        FROM $C.auctionhouse ah JOIN $C.item_instance ii ON ii.guid = ah.itemguid
        LEFT JOIN $C.characters co ON co.guid = ah.itemowner LEFT JOIN $A.account ao ON ao.id = co.account
        LEFT JOIN $C.guild_member gmo ON gmo.guid = ah.itemowner LEFT JOIN $C.guild go ON go.guildid = gmo.guildid
        LEFT JOIN $C.characters cb ON cb.guid = ah.buyguid LEFT JOIN $A.account ab ON ab.id = cb.account
        LEFT JOIN $C.guild_member gmb ON gmb.guid = ah.buyguid LEFT JOIN $C.guild gb ON gb.guildid = gmb.guildid
        WHERE ii.itemEntry = $id") as $r) {
        if ((int) $r['bo'] > 0) $add($who($r['ou'], $r['og']), 'ask', (int) $r['bo'] / (int) $r['c']);
        if ((int) $r['b'] > 0 && (int) $r['lb'] > 0) $add($who($r['bu'], $r['bg']), 'bid', (int) $r['lb'] / (int) $r['c']);
    }
    // abgeschlossene Verkäufe der letzten 7 Tage (bezahlter Preis): beim Verkäufer ein Verkauf, beim Käufer ein Kauf
    $week = time() - 7 * DAY_IN_SECONDS;
    foreach (['verkaeufer' => 'verkauf', 'kaeufer' => 'kauf'] as $col => $kind) {
        foreach (sw_lm_rows($db, "SELECT v.preis, GREATEST(v.menge, 1) AS m, a.username AS u, g.name AS gn FROM $C.sw_ah_verkauf v
            LEFT JOIN $C.characters c ON c.guid = v.$col LEFT JOIN $A.account a ON a.id = c.account
            LEFT JOIN $C.guild_member gm ON gm.guid = v.$col LEFT JOIN $C.guild g ON g.guildid = gm.guildid
            WHERE v.entry = $id AND v.zeit >= $week") as $r) {
            $add($who($r['u'], $r['gn']), $kind, (int) $r['preis'] / (int) $r['m']);
        }
    }
    mysqli_close($db);
    $out = [];
    foreach ($act as $a) {
        sort($a['units']);
        $t = (int) round($a['units'][intdiv(count($a['units']), 2)]);
        $g = $t / $cur - 1;
        $parts = [];
        if ($a['ask']) $parts[] = count($a['ask']) . ' Angebot' . (count($a['ask']) > 1 ? 'e ab ' : ' zu ') . sw_bo_money((int) round(min($a['ask'])));
        if ($a['bid']) $parts[] = count($a['bid']) . ' Gebot' . (count($a['bid']) > 1 ? 'e bis ' : ' über ') . sw_bo_money((int) round(max($a['bid'])));
        if ($a['kauf']) $parts[] = $a['kauf'] . ($a['kauf'] > 1 ? ' Käufe' : ' Kauf') . ' (7 Tage)';
        if ($a['verkauf']) $parts[] = $a['verkauf'] . ($a['verkauf'] > 1 ? ' Verkäufe' : ' Verkauf') . ' (7 Tage)';
        $out[] = ['who' => $a['who'], 'link' => $a['link'], 't' => $t, 'w' => count($a['units']), 'r' => $g > 0.05 ? 'buy' : ($g < -0.05 ? 'sell' : 'hold'),
            'deals' => implode(' · ', $parts)];
    }
    usort($out, fn($x, $y) => $y['w'] <=> $x['w']);
    return $out;
}

function sw_bo_targets_real_html(int $id, int $cur): string {
    $T = sw_bo_targets_real($id, $cur);
    if (count($T) < 2) return '';  // eine einzelne Stimme ist kein Meinungsbild
    $col = ['sell' => '#e0645a', 'hold' => '#E2B04A', 'buy' => '#4caf7d'];
    $lbl = ['sell' => 'billiger', 'hold' => 'zum Kurs', 'buy' => 'teurer'];
    $cnt = ['sell' => 0, 'hold' => 0, 'buy' => 0];
    $wt = ['sell' => 0, 'hold' => 0, 'buy' => 0];
    $sw = 0; $sum = 0;
    foreach ($T as $t) { $cnt[$t['r']]++; $wt[$t['r']] += $t['w']; $sw += $t['w']; $sum += $t['t'] * $t['w']; }
    $avgT = $sum / max(1, $sw);
    $gap = $avgT / $cur - 1;
    $cx = 120; $cy = 118; $ro = 100; $ri = 60;
    $pt = fn(float $deg, float $r) => round($cx + $r * cos(deg2rad($deg)), 1) . ',' . round($cy - $r * sin(deg2rad($deg)), 1);
    $seg = fn(float $a1, float $a2, string $c) => '<path d="M' . $pt($a1, $ro) . ' A' . $ro . ',' . $ro . ' 0 0 1 ' . $pt($a2, $ro) . ' L' . $pt($a2, $ri)
        . ' A' . $ri . ',' . $ri . ' 0 0 0 ' . $pt($a1, $ri) . 'Z" fill="' . $c . '"/>';
    $ang = 90 - (($wt['buy'] - $wt['sell']) / max(1, $sw)) * 75;  // Zeiger nach Geschäften gewichtet
    $svg = '<svg class="gz-gauge" viewBox="0 0 240 132" role="img" aria-label="' . esc_attr($cnt['buy'] . ' teurer, ' . $cnt['hold'] . ' zum Kurs, ' . $cnt['sell'] . ' billiger') . '">'
        . $seg(180, 121, $col['sell']) . $seg(119, 61, $col['hold']) . $seg(59, 0, $col['buy'])
        . '<text x="30" y="14" text-anchor="middle">BILLIGER</text><text x="120" y="10" text-anchor="middle">ZUM KURS</text><text x="212" y="14" text-anchor="middle">TEURER</text>'
        . '<polygon class="gz-needle" points="' . $pt($ang, 74) . ' ' . $pt($ang + 13, 42) . ' ' . $pt($ang - 13, 42) . '"/>'
        . '<circle class="gz-hub" cx="' . $cx . '" cy="' . $cy . '" r="44"/>'
        . '<text class="gz-hub-t" x="' . $cx . '" y="' . ($cy - 10) . '" text-anchor="middle">' . esc_html(($gap > 0 ? '+' : '') . number_format_i18n($gap * 100, 1)) . ' %</text></svg>';
    $lo = min(min(array_column($T, 't')), $cur);
    $hi = max(max(array_column($T, 't')), $cur);
    $x = fn($v) => $hi > $lo ? round(4 + 92 * ($v - $lo) / ($hi - $lo), 2) : 50;
    $line = '<div class="gz-tline"><div class="gz-tline-bar"></div>';
    foreach ($T as $t) $line .= '<i style="left:' . $x($t['t']) . '%;background:' . $col[$t['r']] . '" title="' . esc_attr($t['who'] . ': ' . sw_bo_short($t['t'])) . '"></i>';
    $tl = sw_bo_axis_labels([$lo, $cur, $hi], 'sw_bo_short');
    $line .= '<b style="left:' . $x($cur) . '%" title="Kurs jetzt"></b></div><div class="gz-tline-lbl"><span>' . esc_html($tl[0]) . '</span><span>jetzt '
        . esc_html($tl[1]) . '</span><span>' . esc_html($tl[2]) . '</span></div>';
    $legend = '<p class="gz-legend gz-gauge-legend">';
    foreach (['sell', 'hold', 'buy'] as $r) $legend .= '<span><i style="background:' . $col[$r] . ';height:.7em;width:.7em;vertical-align:0"></i>' . $lbl[$r] . ' ' . $cnt[$r] . '</span>';
    $legend .= '</p>';
    $all = '<details class="gz-targets"' . (count($T) <= 3 ? ' open' : '') . '><summary>alle Kursziele (' . count($T) . ')</summary><ul class="gz-list">';
    foreach (array_slice($T, 0, 8) as $t) {
        $name = $t['link'] ? '<a href="' . esc_url($t['link']) . '">' . esc_html($t['who']) . '</a>' : esc_html($t['who']);
        $all .= '<li><b>' . $name . '</b> <span class="gz-pill" style="background:' . $col[$t['r']] . ';color:#14110E">' . $lbl[$t['r']] . '</span><br>'
            . sw_bo_money($t['t']) . ' <span class="sw-muted">' . $t['deals'] . '</span></li>';
    }
    if (count($T) > 8) $all .= '<li class="sw-muted">und ' . (count($T) - 8) . ' weitere</li>';
    $all .= '</ul></details>';
    $help = sw_bo_help('<p>Zu welchem Preis die Händler diese Ware in den letzten 7 Tagen gehandelt haben, verglichen mit dem Kurs.</p><p><b>teurer</b> heißt mehr als 5 % darüber, <b>billiger</b> mehr als 5 % darunter, <b>zum Kurs</b> etwa gleich.</p>', 'Was bedeuten die Kursziele?');
    return '<div class="gz-side-box gz-bo-open" ' . sw_bo_open_attr('ware', (string) $id, 'preis') . '>' . $help . '<h3>Kursziele</h3>' . $svg . $legend . $line
        . '<p class="gz-side-kv">Ø Kursziel: <b>' . sw_bo_money((int) round($avgT)) . '</b> <span class="sw-muted">(nach Geschäften gewichtet)</span><br>'
        . 'Kurs jetzt: <b>' . sw_bo_money($cur) . '</b> · ' . (abs($gap) < 0.0005 ? 'gleich auf' : 'Ziel liegt <b>' . esc_html(number_format_i18n(abs($gap) * 100, 1)) . ' %</b> ' . ($gap > 0 ? 'darüber' : 'darunter')) . '</p>' . $all . '</div>';
}

// ---------------------------------------------------------------- Handelsgilden der Wölfe (Website)
/** Die fünf Handelsgilden (wie TraderGuilds() in patches/pb/mod-playerbots/0019): Name => [Haus, Stadt, Völker] */
const SW_BO_GILDEN = [
    'Bank von Sturmwind' => ['Preismauerer', 'Sturmwind', 'Menschen, Nachtelfen, Draenei'],
    'Zwergische Handelskammer' => ['Preismauerer', 'Eisenschmiede', 'Zwerge'],
    'Gnomische Rechenmaschine' => ['Preismauerer', 'Eisenschmiede', 'Gnome'],
    'Basar von Orgrimmar' => ['Rothschild', 'Orgrimmar', 'Orcs, Tauren, Trolle'],
    'Goblin-Kartell' => ['Rothschild', 'Beutebucht', 'Untote, Blutelfen'],
];

/** Abschnitt „Handelsgilden“ auf der Häuserseite: Mitglieder, Vermögen, Gewinn der Woche, Heimatstadt. */
function sw_bo_gilden_html(): string {
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return '';
    $n = sw_lm_db_names();
    $names = implode(',', array_map(fn($g) => "'" . mysqli_real_escape_string($db, $g) . "'", array_keys(SW_BO_GILDEN)));
    $week = function_exists('sw_fk_week') ? sw_fk_week(time()) : time() - 7 * DAY_IN_SECONDS;
    $rows = [];
    foreach (sw_lm_rows($db, "SELECT g.name, COUNT(gm.guid) AS n, SUM(c.money) AS gold, MAX(lc.name) AS leiter
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.guild_member gm ON gm.guildid = g.guildid LEFT JOIN {$n['char']}.characters c ON c.guid = gm.guid
        LEFT JOIN {$n['char']}.characters lc ON lc.guid = g.leaderguid WHERE g.name IN ($names) GROUP BY g.guildid") as $r) $rows[$r['name']] = $r;
    foreach (sw_lm_rows($db, "SELECT g.name, SUM(CAST(h.preis AS SIGNED) - CAST(h.einkauf AS SIGNED)) AS w FROM {$n['char']}.sw_boerse_handel h JOIN {$n['char']}.guild_member gm ON gm.guid = h.guid
        JOIN {$n['char']}.guild g ON g.guildid = gm.guildid WHERE g.name IN ($names) AND h.art = 'verkauf' AND h.zeit >= $week GROUP BY g.guildid") as $r) {
        if (isset($rows[$r['name']])) $rows[$r['name']]['woche'] = (int) $r['w'];
    }
    mysqli_close($db);
    $out = '<h2>Handelsgilden</h2><p class="sw-muted">Die Wölfe sind in echten Gilden organisiert, tragen deren Wappenrock, ein Hemd der Gilde und einen Umhang '
        . 'in Hausfarbe – und halten sich beim Auktionshaus ihrer Stadt auf. Dort kannst du ihnen im Spiel begegnen.</p>'
        . '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Gilde</th><th>Haus</th><th>Stadt</th><th class="num">Wölfe</th>'
        . '<th class="num">Vermögen</th><th class="num">Gewinn diese Woche</th></tr></thead><tbody>';
    foreach (SW_BO_GILDEN as $name => [$haus, $stadt, $voelker]) {
        $r = $rows[$name] ?? null;
        $g = (int) ($r['woche'] ?? 0);
        $out .= '<tr><td>' . ($r ? '<a href="' . esc_url(home_url('/gilde/' . rawurlencode($name) . '/')) . '"><b>' . esc_html($name) . '</b></a>' : '<b>' . esc_html($name) . '</b>')
            . '<br><span class="sw-muted">' . esc_html($voelker) . ($r && $r['leiter'] ? ' · Gildenmeister ' . esc_html($r['leiter']) : '') . '</span></td>'
            . '<td><span class="gz-house-tag gz-house-' . strtolower($haus) . '">' . $haus . '</span></td><td>' . esc_html($stadt) . '</td>'
            . '<td class="num">' . ($r ? (int) $r['n'] : '<span class="sw-muted">wird gegründet</span>') . '</td><td class="num">' . ($r ? sw_bo_money((int) $r['gold']) : '–') . '</td>'
            . '<td class="num">' . ($r ? '<span class="' . ($g >= 0 ? 'gz-up' : 'gz-down') . '">' . ($g >= 0 ? '+' : '−') . sw_bo_money(abs($g)) . '</span>' : '–') . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

/** Gilde eines Charakters (Name oder leer). */
function sw_bo_gilde_von(int $guid): string {
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return '';
    $n = sw_lm_db_names();
    $r = sw_lm_rows($db, "SELECT g.name FROM {$n['char']}.guild_member gm JOIN {$n['char']}.guild g ON g.guildid = gm.guildid WHERE gm.guid = $guid")[0]['name'] ?? '';
    mysqli_close($db);
    return (string) $r;
}

/** Kennzahlen der Börse für Startseite („Lage in Azeroth“) und Live-Ticker: Gold-Index, Gewinner/Verlierer 24 h, Häuser. */
function sw_bo_kennzahlen(): array {
    $c = get_transient('sw_bo_kennzahlen');
    if (is_array($c)) return $c;
    $out = [];
    if (!function_exists('sw_bo_market')) return $out;
    $m = sw_bo_market();
    if (!$m) return $out;
    $pts = $m['idx']['gold']['pts'] ?? [];
    if ($pts) {
        $now = (float) end($pts)[1];
        $before = null;
        foreach ($pts as $p) if ($p[0] <= $m['H'] - DAY_IN_SECONDS) $before = (float) $p[1];
        $out['idx'] = $now;
        $out['chg'] = $before ? ($now / $before - 1) * 100 : null;
        $out['spark'] = array_values(array_filter($pts, fn($p) => $p[0] >= $m['H'] - DAY_IN_SECONDS));
    }
    $moves = array_filter($m['items'] ?? [], fn($i) => $i['chg'] !== null && abs($i['chg']) >= 0.03);
    uasort($moves, fn($a, $b) => $b['chg'] <=> $a['chg']);
    $pick = function ($it, $i) use ($m) { return ['id' => (int) $it, 'name' => $m['names'][$it]['name'] ?? '', 'q' => (int) ($m['names'][$it]['q'] ?? 1), 'chg' => $i['chg'] * 100, 'p' => (int) $i['p']]; };
    $up = array_filter($moves, fn($i) => $i['chg'] > 0);
    $dn = array_reverse(array_filter($moves, fn($i) => $i['chg'] < 0), true);
    if ($up) { $k = array_key_first($up); $out['top'] = $pick($k, $up[$k]); }
    if ($dn) { $k = array_key_first($dn); $out['flop'] = $pick($k, $dn[$k]); }
    $out['waren'] = count($m['items'] ?? []);
    if (function_exists('sw_bo_t')) {
        global $wpdb;
        $t = sw_bo_t('haeuser');
        foreach ((array) $wpdb->get_results("SELECT fam, n, gold, gewinn FROM $t WHERE hour = (SELECT MAX(hour) FROM $t)", ARRAY_A) as $r) {
            $out['haeuser'][$r['fam']] = ['n' => (int) $r['n'], 'gold' => (int) $r['gold'], 'gewinn' => (int) $r['gewinn']];
        }
    }
    set_transient('sw_bo_kennzahlen', $out, 2 * MINUTE_IN_SECONDS);
    return $out;
}


// ---------------------------------------------------------------- Marktleben (Patch 0019): Marktmeldungen und Geldmenge
// Der Worldserver schreibt Marktmeldungen nach acore_characters.sw_boerse_meldung, wenn sich die Lage ändert:
// Belagerung droht/läuft, Stadt gefallen/gehalten, Kriegsgerüchte, Schlachtzugswoche, Feste. Die Kurse bewegen sich
// dabei nicht auf Befehl, sondern weil die Bots anders kaufen und verkaufen.
const SW_BO_NEWS_HOUSE = [0 => 'alle Häuser', 2 => 'Allianz', 6 => 'Horde', 7 => 'Neutral'];

function sw_bo_news(int $limit = 8): array {
    $c = get_transient('sw_bo_news');
    if (!is_array($c)) {
        $c = [];
        if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
            $n = sw_lm_db_names();
            $ok = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . esc_sql(trim($n['char'], '`'))
                . "' AND TABLE_NAME = 'sw_boerse_meldung'");
            if ((int) ($ok[0]['n'] ?? 0)) {
                $c = sw_lm_rows($db, "SELECT id, zeit, haus, art, titel, text FROM {$n['char']}.sw_boerse_meldung ORDER BY zeit DESC, id DESC LIMIT 30");
            }
            mysqli_close($db);
        }
        set_transient('sw_bo_news', $c, 60);
    }
    return array_slice($c, 0, $limit);
}

/** Gold-Index-Veränderung seit einem Zeitpunkt (bis höchstens 12 Stunden danach); null = zu frisch oder keine Messung */
function sw_bo_news_effect(int $ts): ?float {
    if (time() - $ts < HOUR_IN_SECONDS) return null;
    global $wpdb;
    $T = sw_bo_t('hours');
    $before = $wpdb->get_var($wpdb->prepare("SELECT idx FROM $T WHERE hour <= %d AND idx IS NOT NULL ORDER BY hour DESC LIMIT 1", $ts));
    $after = $wpdb->get_var($wpdb->prepare("SELECT idx FROM $T WHERE hour <= %d AND hour > %d AND idx IS NOT NULL ORDER BY hour DESC LIMIT 1",
        $ts + 12 * HOUR_IN_SECONDS, $ts));
    if (!$before || !$after || (float) $before <= 0) return null;
    return (float) $after / (float) $before - 1;
}

/**
 * SW-419: Welche Waren eine Marktmeldung betrifft – [Bezeichnung, [[class, subclass], …]] oder null (ganzer Markt).
 * Vorher stand unter jeder Meldung die Veränderung des Gold-Index (ganzer Warenkorb); ein Ereignis für Leder oder
 * Verbände bewegt ihn kaum (Dunkelmond 4.12.: Lederkäufe +60 %, Gold-Index −0,3 %).
 */
function sw_bo_news_ware(array $m): ?array {
    $art = (string) $m['art'];
    $text = (string) $m['text'];
    if (in_array($art, ['krieg', 'geruecht', 'panik', 'erholung'], true)) return ['Verbände und Tränke', [[0, 7], [0, 1]]];
    if ($art === 'nachwehen') return ['Erz und Stein', [[7, 7]]];
    if ($art === 'raid') return ['Fläschchen und Elixiere', [[0, 2], [0, 3]]];
    if ($art === 'fest' && str_contains($text, 'Leder')) return ['Leder', [[7, 6]]];
    if ($art === 'fest' && str_contains($text, 'Kochzutaten')) return ['Kochzutaten', [[7, 8]]];
    return null;
}

/**
 * SW-419: Wirkung einer Meldung auf ihre Waren aus echten Verkäufen (sw_ah_verkauf) – Stückpreis (geometrisches Mittel je Ware)
 * und Käufe in den bis zu 12 Std. danach gegenüber denselben Uhrzeiten der beiden Vortage (Tagesrhythmus: nachts kaufen die Bots
 * nur halb so viel, ein Vergleich mit dem Tagesmittel ließ jede Meldung um Mitternacht wie einen Einbruch aussehen).
 * Häuser: Allianz-/Horde-Meldung nur ihr Haus, „alle Häuser“ alle. null = zu frisch (unter 1 Std.) oder zu wenig Verkäufe.
 * Zwischengespeichert: endgültig, sobald die 12 Std. vorbei sind.
 */
function sw_bo_news_ware_effect(array $m, array $gruppen): ?array {
    $id = (int) $m['id'];
    $ts = (int) $m['zeit'];
    $alter = time() - $ts;
    if ($alter < HOUR_IN_SECONDS) return null;
    $key = 'sw_bo_news_eff_' . $id;
    $c = get_transient($key);
    if (is_array($c)) return $c['r'];
    $r = null;
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $bis = min(time(), $ts + 12 * HOUR_IN_SECONDS);
        $len = $bis - $ts;
        $d = DAY_IN_SECONDS;
        $haus = in_array((int) $m['haus'], [2, 6, 7], true) ? ' AND v.haus = ' . (int) $m['haus'] : '';
        $gr = implode(' OR ', array_map(fn($g) => sprintf('(t.class = %d AND t.subclass = %d)', $g[0], $g[1]), $gruppen));
        $fenster = sprintf('(v.zeit >= %1$d AND v.zeit < %2$d) OR (v.zeit >= %3$d AND v.zeit < %4$d) OR (v.zeit >= %5$d AND v.zeit < %6$d)',
            $ts, $bis, $ts - $d, $ts - $d + $len, $ts - 2 * $d, $ts - 2 * $d + $len);
        // betroffene Waren und – zum Vergleich – der übrige Markt im selben Fenster (der allgemeine Trend soll die Wirkung nicht überdecken)
        $rows = sw_lm_rows($db, "SELECT ($gr) AS ware, v.entry, v.zeit >= $ts AS nach, COUNT(*) AS k, AVG(LN(v.preis / GREATEST(v.menge, 1))) AS lp
            FROM {$n['char']}.sw_ah_verkauf v JOIN {$n['world']}.item_template t ON t.entry = v.entry
            WHERE ($fenster) AND v.preis > 0$haus GROUP BY ware, v.entry, nach");
        mysqli_close($db);
        $mess = function (bool $ware) use ($rows): ?array {
            $vor = []; $nach = []; $kv = 0; $kn = 0;
            foreach ($rows as $x) {
                if ((bool) (int) $x['ware'] !== $ware) continue;
                if ((int) $x['nach']) { $nach[(int) $x['entry']] = [(int) $x['k'], (float) $x['lp']]; $kn += (int) $x['k']; }
                else { $vor[(int) $x['entry']] = [(int) $x['k'], (float) $x['lp']]; $kv += (int) $x['k']; }
            }
            $sum = 0.0; $w = 0;
            foreach ($nach as $e => [$k, $lp]) if (isset($vor[$e])) { $sum += $k * ($lp - $vor[$e][1]); $w += $k; }
            return ($w >= 5 && $kv >= 10) ? ['preis' => exp($sum / $w) - 1, 'kaeufe' => $kn / ($kv / 2) - 1] : null;
        };
        $a = $mess(true);
        $b = $mess(false);
        if ($a) $r = $a + ($b ? ['markt_preis' => $b['preis'], 'markt_kaeufe' => $b['kaeufe'],
            'rel_preis' => (1 + $a['preis']) / (1 + $b['preis']) - 1, 'rel_kaeufe' => (1 + $a['kaeufe']) / (1 + $b['kaeufe']) - 1] : []);
    }
    set_transient($key, ['r' => $r], $alter >= 12 * HOUR_IN_SECONDS ? 30 * DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS);
    return $r;
}

function sw_bo_news_html(): string {
    $news = sw_bo_news(6);
    if (!$news) return '';
    $out = '<div class="gz-side-box gz-news gz-bo-open" ' . sw_bo_open_attr('index', 'gold', 'indizes') . '>' . sw_bo_help('<p>Ereignisse, die den Markt bewegen – und was sie in den 12 Stunden danach bewirkt haben: '
        . 'Preis und Käufe der betroffenen Waren im Vergleich zu denselben Stunden der beiden Vortage – und, damit der allgemeine Trend die Wirkung nicht überdeckt, gegenüber dem übrigen Markt im selben Zeitraum. Betrifft ein Ereignis den ganzen Markt, steht die Veränderung des Gold-Index da.</p>', 'Was sind Marktmeldungen?') . '<h3>Marktmeldungen</h3>';
    $out .= '<ul class="gz-list gz-news-list">';
    foreach ($news as $m) {
        $z = (int) $m['zeit'];
        $ware = sw_bo_news_ware($m);
        $wirkung = '';
        if ($ware && ($eff = sw_bo_news_ware_effect($m, $ware[1]))) {
            $wirkung = esc_html($ware[0]) . ' danach: Preis ' . sw_bo_pct($eff['preis']) . ', Käufe ' . sw_bo_pct($eff['kaeufe'])
                . (isset($eff['rel_preis']) ? ' · gegenüber dem übrigen Markt: Preis ' . sw_bo_pct($eff['rel_preis']) . ', Käufe ' . sw_bo_pct($eff['rel_kaeufe']) : '');
        } elseif (!$ware && ($chg = sw_bo_news_effect($z)) !== null) {
            $wirkung = 'Gold-Index danach: ' . sw_bo_pct($chg);
        }
        $out .= '<li class="is-' . esc_attr($m['art']) . '"><span class="gz-sub">' . esc_html(wp_date('j. M, H:i', $z)) . ' Uhr · '
            . esc_html(SW_BO_NEWS_HOUSE[(int) $m['haus']] ?? '') . '</span><br><b>' . esc_html($m['titel']) . '</b><br><span class="gz-sub">'
            . esc_html($m['text']) . '</span>' . ($wirkung !== '' ? '<br><span class="gz-sub">' . $wirkung . '</span>' : '') . '</li>';
    }
    return $out . '</ul></div>';
}

function sw_bo_geld_install(): void {
    if (get_option('sw_bo_geld_db') === '1') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_bo_t('geld') . " (
  hour int(10) unsigned NOT NULL,
  bots bigint(20) unsigned NOT NULL,
  bots_n int(10) unsigned NOT NULL,
  spieler bigint(20) unsigned NOT NULL,
  spieler_n int(10) unsigned NOT NULL,
  PRIMARY KEY  (hour)
) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_bo_geld_db', '1', false);
}

/** Stündlich: Geldmenge (Gold aller Bot-Charaktere und aller Spieler-Charaktere; ohne die Auktionshaus-Bots 2–4). */
function sw_bo_geld_sample(int $hour): void {
    sw_bo_geld_install();
    $db = sw_lm_connect();
    if (!$db) return;
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT IF(UPPER(a.username) LIKE 'RNDBOT%', 'bots', 'spieler') AS k, COUNT(*) AS n, SUM(c.money) AS g
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid NOT IN (2, 3, 4)
          AND (UPPER(a.username) LIKE 'RNDBOT%' OR " . sw_echt_sql() . ") GROUP BY k");   // ohne AH-Bot und Testkonten (SW-305)
    mysqli_close($db);
    $v = ['bots' => [0, 0], 'spieler' => [0, 0]];
    foreach ($rows as $r) $v[$r['k']] = [(int) $r['g'], (int) $r['n']];
    global $wpdb;
    $wpdb->query($wpdb->prepare('INSERT INTO ' . sw_bo_t('geld') . ' (hour,bots,bots_n,spieler,spieler_n) VALUES (%d,%d,%d,%d,%d)
        ON DUPLICATE KEY UPDATE bots = VALUES(bots), bots_n = VALUES(bots_n), spieler = VALUES(spieler), spieler_n = VALUES(spieler_n)',
        $hour, $v['bots'][0], $v['bots'][1], $v['spieler'][0], $v['spieler'][1]));
    $wpdb->query($wpdb->prepare('DELETE FROM ' . sw_bo_t('geld') . ' WHERE hour < %d', time() - 120 * DAY_IN_SECONDS));
}

/** Abschnitt „Geldmenge“ auf der Börse: Gold der Bots im Verlauf, Veränderung 24 Std / 7 Tage. */
function sw_bo_geld_html(int $H): string {
    sw_bo_geld_install();
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT hour, bots, bots_n, spieler FROM ' . sw_bo_t('geld') . ' WHERE hour >= %d ORDER BY hour',
        $H - 14 * DAY_IN_SECONDS), ARRAY_A);
    $out = '<h2 id="geldmenge">Goldumlauf' . sw_bo_help('<p>Das Gold aller Charaktere zusammen. Wächst es schneller als die Preise, ziehen die Preise meist bald nach (Inflation).</p>',
        'Was ist der Goldumlauf?', true) . '</h2>';
    if (count($rows) < 2) {
        return $out . '<div class="gz-chart-box"><p class="sw-muted">Die Messung läuft seit kurzem – die Kurve kommt nach der zweiten vollen Stunde.</p></div>';
    }
    $last = end($rows);
    $now = (int) $last['bots'];
    $at = function (int $ts) use ($rows): ?int {
        $v = null;
        foreach ($rows as $r) if ((int) $r['hour'] <= $ts) $v = (int) $r['bots'];
        return $v;
    };
    $d1 = $at((int) $last['hour'] - DAY_IN_SECONDS);
    $d7 = $at((int) $last['hour'] - 7 * DAY_IN_SECONDS);
    $nf = fn($v) => esc_html(number_format_i18n($v));
    $um = (int) $last['bots'] + (int) $last['spieler'];
    $um7 = null;
    foreach ($rows as $r) if ((int) $r['hour'] <= (int) $last['hour'] - 7 * DAY_IN_SECONDS) $um7 = (int) $r['bots'] + (int) $r['spieler'];
    $um1 = null;
    foreach ($rows as $r) if ((int) $r['hour'] <= (int) $last['hour'] - DAY_IN_SECONDS) $um1 = (int) $r['bots'] + (int) $r['spieler'];
    $out .= '<div class="gz-cards"><div class="gz-card gz-bo-open" ' . sw_bo_open_attr('geld', 'bots', 'umlauf') . '><p class="gz-label">Goldumlauf</p><p class="gz-value">' . $nf(intdiv($um, 10000)) . ' <small>Gold</small></p><p class="gz-sub">'
        . ($um1 ? sw_bo_pct($um / max(1, $um1) - 1) . ' in 24 Std' : 'seit kurzem gemessen') . ($um7 ? ' · ' . sw_bo_pct($um / max(1, $um7) - 1) . ' in 7 Tagen' : '')
        . '</p></div>';
    // Je Bot: unter 1 Gold in Silber/Kupfer statt „0 Gold“ (frische Welt, SW-794)
    $je = intdiv($now, max(1, (int) $last['bots_n']));
    $je_txt = $je >= 10000 ? $nf(intdiv($je, 10000)) . ' <small>Gold</small>'
        : ($je >= 100 ? $nf(intdiv($je, 100)) . ' <small>Silber</small>' : $nf($je) . ' <small>Kupfer</small>');
    $out .= '<div class="gz-card gz-bo-open" ' . sw_bo_open_attr('geld', 'bots', 'gold') . '><p class="gz-label">Gold der Bots</p><p class="gz-value">' . $nf(intdiv($now, 10000))
        . ' <small>Gold</small></p><p class="gz-sub">' . ($d1 ? sw_bo_pct($now / max(1, $d1) - 1) . ' in 24 Std' : 'seit kurzem gemessen')
        . ($d7 ? ' · ' . sw_bo_pct($now / max(1, $d7) - 1) . ' in 7 Tagen' : '') . '</p></div><div class="gz-card gz-bo-open" ' . sw_bo_open_attr('geld', 'bots', 'jebot') . '><p class="gz-label">Je Bot</p><p class="gz-value">'
        . $je_txt . '</p><p class="gz-sub">' . $nf((int) $last['bots_n'])
        . ' Bot-Charaktere</p></div></div>';
    $pts = array_map(fn($r) => [(int) $r['hour'] + 1800, (int) $r['bots'] / 10000], $rows);
    $out .= '<div class="gz-chart-box gz-bo-open" ' . sw_bo_open_attr('geld', 'bots', 'gold') . '><h3>Gold der Bots im Verlauf</h3>' . sw_bo_svg($pts, (int) $rows[0]['hour'], $H + 3600, '#E2B04A', 'Gold der Bots im Verlauf',
        fn($v) => number_format_i18n($v) . ' g', 400, 170) . '</div>';
    return $out;
}


// ---------------------------------------------------------------- Handwerkerkette (Patch 0019, 17.11.): Werkstätten der Bots
// Der Worldserver protokolliert in sw_boerse_handel: art 'herstellung' (preis = Wert, einkauf = Kosten, strategie = Beruf),
// 'werkangebot' und 'werkverkauf' (preis = Erlös nach Gebühr, einkauf = Herstellkosten). Getrennt von den Wölfen.
function sw_bo_werk_html(): string {
    $c = get_transient('sw_bo_werk');
    if (is_string($c)) return $c;
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return '';
    $n = sw_lm_db_names();
    $since = time() - DAY_IN_SECONDS;
    $sum = sw_lm_rows($db, "SELECT strategie, SUM(art = 'herstellung') AS h, SUM(IF(art = 'herstellung', menge, 0)) AS stueck,
        SUM(IF(art = 'werkverkauf', GREATEST(menge, 1), 0)) AS v, SUM(IF(art = 'werkverkauf', CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED), 0)) AS g
        FROM {$n['char']}.sw_boerse_handel WHERE art IN ('herstellung', 'werkverkauf') AND zeit >= $since GROUP BY strategie ORDER BY h DESC");
    // je Tag (7 Tage): verkaufte Stücke aus den Werkstätten und realisierter Gewinn (Erlös nach Gebühr − Herstellkosten)
    $tz = wp_timezone();
    $start = (new DateTimeImmutable('today', $tz))->modify('-6 days');
    $tage = [];
    for ($i = 0, $t = $start; $i < 7; $i++, $t = $t->modify('+1 day')) $tage[$t->format('Y-m-d')] = ['ts' => $t->getTimestamp(), 'v' => 0, 'g' => 0];
    foreach (sw_lm_rows($db, "SELECT zeit, menge, CAST(preis AS SIGNED) - CAST(einkauf AS SIGNED) AS g FROM {$n['char']}.sw_boerse_handel
        WHERE art = 'werkverkauf' AND zeit >= " . $start->getTimestamp()) as $r) {
        $k = wp_date('Y-m-d', (int) $r['zeit']);
        if (!isset($tage[$k])) continue;
        $tage[$k]['v'] += max(1, (int) $r['menge']);
        $tage[$k]['g'] += (int) $r['g'];
    }
    mysqli_close($db);
    $out = '<div class="gz-side-box gz-werk gz-bo-open" ' . sw_bo_open_attr('werk', '', 'stueck') . '>' . sw_bo_help('<p>Bots mit Berufen stellen aus Rohstoffen Waren her und verkaufen sie. Gewinn ist der Erlös abzüglich der Herstellkosten.</p>',
        'Was sind die Werkstätten?') . '<h3>Werkstätten der Bots</h3>';
    $any = array_sum(array_column($tage, 'v')) > 0;
    if (!$sum && !$any) {
        set_transient('sw_bo_werk', '', 120);
        return '';
    }
    $bars = fn(string $f) => array_combine(array_column($tage, 'ts'), array_column($tage, $f));
    if ($any) {
        $out .= '<h4>Verkauft je Tag <span class="sw-muted">(Stück)</span></h4>' . sw_bo_day_bars($bars('v'), 'Verkaufte Stück je Tag', fn($v) => number_format_i18n((int) round($v)), '#69CCF0')
            . '<h4>Gewinn je Tag</h4>' . sw_bo_day_bars($bars('g'), 'Gewinn je Tag', 'sw_bo_short', '#4caf7d');
    }
    if ($sum) {
        $sold = array_sum(array_map(fn($r) => (int) $r['v'], $sum)) > 0;   // Spalten „verkauft“/„Gewinn“ nur, wenn es Verkäufe gab
        $out .= '<h4>Letzte 24 Stunden</h4><table class="gz-mini-table gz-werk-table"><thead><tr><th>Beruf</th><th class="num">hergestellt</th>'
            . ($sold ? '<th class="num">verkauft</th><th class="num">Gewinn</th>' : '') . '</tr></thead><tbody>';
        foreach ($sum as $r) {
            $g = (int) $r['g'];
            $out .= '<tr><td>' . esc_html($r['strategie']) . '</td><td class="num">' . esc_html(number_format_i18n((int) $r['stueck'])) . '</td>'
                . ($sold ? '<td class="num">' . esc_html(number_format_i18n((int) $r['v'])) . '</td><td class="num"><span class="' . ($g >= 0 ? 'gz-up' : 'gz-down') . '">'
                    . ($g >= 0 ? '+' : '−') . sw_bo_money(abs($g)) . '</span></td>' : '') . '</tr>';
        }
        $out .= '</tbody></table>';
    }
    $out .= '</div>';
    set_transient('sw_bo_werk', $out, 120);
    return $out;
}
