<?php
/*
 * Funktion „statistik“ – Zahlen für den Admin (nur manage_options):
 * Dashboard-Widget „Silberwacht in Zahlen“ + Zahlen-Seite in der Verwaltung (ruhm-statistik, SW-807).
 * Ruhmespunkte im Umlauf, verdient (heute/7 Tage, nach Referenz), im Shop ausgegeben, Bestellungen 7/30 Tage, Top-Artikel,
 * registrierte Konten, aktive Spieler (Login letzte 7 Tage, nur Anzahl, ohne Bots), Preis-Check Shop ↔ Verdienst.
 * Alles 10 Minuten zwischengespeichert (Transient sw_st_data).
 */
defined('ABSPATH') || exit;

const SW_ST_CACHE = 'sw_st_data';
// Einmalige bzw. künstliche Gutschriften – zählen nicht zum „normalen“ Verdienst beim Preis-Check
const SW_ST_ONEOFF = ['registration', 'manual', 'sw_werben'];

function sw_st_allowed(): bool {
    return current_user_can('manage_options') && function_exists('sw_sw_on') && sw_sw_on('statistik');
}

function sw_st_refs(): array {
    $refs = function_exists('mycred_get_all_references') ? (array) mycred_get_all_references() : [];
    return ['woocommerce_payment' => 'Einkauf im Shop', 'logging_in' => 'Täglicher Besuch', 'registration' => 'Registrierung',
        'manual' => 'Von Hand (Admin)'] + $refs;
}

/** Alle Kennzahlen (10 min Cache). */
function sw_st_data(bool $fresh = false): array {
    if (!$fresh) {
        $c = get_transient(SW_ST_CACHE);
        if (is_array($c)) return $c;
    }
    global $wpdb;
    $now = time();
    $today = (new DateTime('today', wp_timezone()))->getTimestamp();
    $d7 = $now - 7 * DAY_IN_SECONDS;
    $d30 = $now - 30 * DAY_IN_SECONDS;
    $d = ['time' => $now, 'mycred' => function_exists('mycred'), 'woo' => function_exists('wc_get_orders')];

    // ---- Ruhmespunkte
    if ($d['mycred']) {
        $key = mycred()->cred_id ?: 'mycred_default';
        $log = mycred()->log_table;
        $b = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(CAST(meta_value AS DECIMAL(20,2))), 0) AS s, SUM(CAST(meta_value AS DECIMAL(20,2)) > 0) AS n
            FROM $wpdb->usermeta WHERE meta_key = %s", $key), ARRAY_A);
        $d['umlauf'] = (int) round((float) ($b['s'] ?? 0));
        $d['halter'] = (int) ($b['n'] ?? 0);
        $by = fn(int $from) => $wpdb->get_results($wpdb->prepare("SELECT ref, SUM(creds) AS s, COUNT(*) AS n, COUNT(DISTINCT user_id) AS u
            FROM $log WHERE ctype = %s AND creds > 0 AND time >= %d GROUP BY ref ORDER BY s DESC", $key, $from), ARRAY_A);
        $d['verdient_heute'] = $by($today);
        $d['verdient_7'] = $by($d7);
        $spent = fn(int $from) => (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(-SUM(creds), 0) FROM $log
            WHERE ctype = %s AND creds < 0 AND ref = 'woocommerce_payment' AND time >= %d", $key, $from));
        $d['shop_7'] = $spent($d7);
        $d['shop_30'] = $spent($d30);
        $d['shop_alle'] = $spent(0);
        $d['abzug_sonst_30'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(-SUM(creds), 0) FROM $log
            WHERE ctype = %s AND creds < 0 AND ref <> 'woocommerce_payment' AND time >= %d", $key, $d30));
        // Normaler Verdienst je aktivem Nutzer und Tag (letzte 7 Tage, ohne Einmal-Gutschriften)
        $in = "'" . implode("','", array_map('esc_sql', SW_ST_ONEOFF)) . "'";
        // je Nutzer: Summe / Tage seit seiner ersten Gutschrift im Zeitraum (mind. 1 Tag), damit Neue den Schnitt nicht drücken
        $per = $wpdb->get_results($wpdb->prepare("SELECT user_id, SUM(creds) AS s, MIN(time) AS f FROM $log
            WHERE ctype = %s AND creds > 0 AND time >= %d AND ref NOT IN ($in) GROUP BY user_id", $key, $d7), ARRAY_A);
        $rates = array_map(fn($u) => (float) $u['s'] / max(1.0, ($now - max((int) $u['f'], $d7)) / DAY_IN_SECONDS), $per);
        $d['tagesverdienst'] = $rates ? array_sum($rates) / count($rates) : 0.0;
        $d['verdiener_7'] = count($rates);
    }

    // ---- Bestellungen (WooCommerce, HPOS oder Beiträge – wc_get_orders kann beides)
    if ($d['woo']) {
        $ok = ['wc-completed', 'wc-processing', 'wc-on-hold'];
        $orders = wc_get_orders(['limit' => 500, 'type' => 'shop_order', 'status' => $ok, 'date_created' => '>=' . $d30, 'orderby' => 'date', 'order' => 'DESC']);
        $d['best_7'] = 0; $d['best_30'] = 0; $d['umsatz_30'] = 0; $top = [];
        foreach ($orders as $o) {
            $t = $o->get_date_created() ? $o->get_date_created()->getTimestamp() : 0;
            $d['best_30']++;
            if ($t >= $d7) $d['best_7']++;
            $d['umsatz_30'] += (float) $o->get_total();
            foreach ($o->get_items() as $it) {
                $name = $it->get_name();
                $top[$name] = ($top[$name] ?? 0) + (int) $it->get_quantity();
            }
        }
        arsort($top);
        $d['top'] = array_slice($top, 0, 8, true);
        $all = wc_get_orders(['limit' => 1, 'type' => 'shop_order', 'status' => $ok, 'paginate' => true, 'return' => 'ids']);
        $d['best_alle'] = (int) ($all->total ?? 0);

        // Shop-Preise je Kategorie
        $cats = [];
        foreach (wc_get_products(['status' => 'publish', 'limit' => -1]) as $p) {
            $price = (float) $p->get_price();
            if ($price <= 0) continue;
            foreach (wp_get_post_terms($p->get_id(), 'product_cat') as $term) {
                $cats[$term->slug]['name'] = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
                $cats[$term->slug]['p'][] = $price;
            }
        }
        $d['preise'] = array_map(fn($c) => ['name' => $c['name'], 'n' => count($c['p']), 'avg' => array_sum($c['p']) / count($c['p']),
            'min' => min($c['p']), 'max' => max($c['p'])], $cats);
    }

    // ---- Konten
    $cu = count_users();
    $d['konten'] = (int) $cu['total_users'];
    $d['konten_neu_7'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->users WHERE user_registered >= %s", gmdate('Y-m-d H:i:s', $d7)));
    $d['aktiv_7'] = null; $d['aktiv_1'] = null; $d['spielkonten_sonst_7'] = null;
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['auth' => '`acore_auth`'];
        $logins = array_map(fn($u) => "'" . mysqli_real_escape_string($db, strtoupper($u)) . "'", get_users(['fields' => 'user_login', 'number' => -1]));
        $in = $logins ? implode(',', $logins) : "''";
        $r = sw_lm_rows($db, "SELECT SUM(last_login >= NOW() - INTERVAL 7 DAY) AS a7, SUM(last_login >= NOW() - INTERVAL 1 DAY) AS a1
            FROM {$n['auth']}.account WHERE UPPER(username) IN ($in) AND " . sw_echt_sql('username'));
        $d['aktiv_7'] = (int) ($r[0]['a7'] ?? 0);
        $d['aktiv_1'] = (int) ($r[0]['a1'] ?? 0);
        // Spielkonten ohne Website-Konto (Test-/Automatik-Konten wie GU…, SM…, QA…) nur als Hinweis
        $r = sw_lm_rows($db, "SELECT COUNT(*) AS c FROM {$n['auth']}.account WHERE last_login >= NOW() - INTERVAL 7 DAY
            AND UPPER(username) NOT LIKE 'RNDBOT%' AND UPPER(username) NOT IN ($in) AND username NOT REGEXP '^SPUK[0-9A-F]{10}$'");
        $d['spielkonten_sonst_7'] = (int) ($r[0]['c'] ?? 0);
        mysqli_close($db);
    }
    $d['rate'] = function_exists('sw_ruhm_rate') ? sw_ruhm_rate() : 10;
    $d['spieltag'] = defined('SW_RUHM') ? (int) SW_RUHM['spieltag'] : 10;
    set_transient(SW_ST_CACHE, $d, 10 * MINUTE_IN_SECONDS);
    return $d;
}

function sw_st_num($v): string {
    return number_format_i18n((float) $v, 0);
}

function sw_st_hours(float $h): string {
    if ($h < 1) return 'unter einer Stunde';
    return number_format_i18n($h, $h < 10 ? 1 : 0) . ' Spielstunden';
}

/** Preis-Check: Was kostet eine Kategorie in Spielstunden (Grundsatz) und in Tagen (tatsächlicher Verdienst)? */
function sw_st_price_rows(array $d): array {
    $rows = [];
    $rate = max(1, (int) $d['rate']);
    foreach ($d['preise'] ?? [] as $slug => $c) {
        $h = $c['avg'] / $rate;
        $verdict = $h <= 10 ? 'günstig – an ein, zwei Abenden erspielt' : ($h <= 40 ? 'angemessen' : ($h <= 100 ? 'eher teuer' : 'sehr teuer – ein Langzeitziel'));
        $days = $d['tagesverdienst'] > 0 ? $c['avg'] / $d['tagesverdienst'] : 0;
        $rows[$slug] = ['name' => $c['name'], 'n' => $c['n'], 'avg' => $c['avg'], 'min' => $c['min'], 'max' => $c['max'], 'h' => $h, 'days' => $days, 'verdict' => $verdict];
    }
    uasort($rows, fn($a, $b) => $a['avg'] <=> $b['avg']);
    return $rows;
}

function sw_st_css(): string {
    return '<style>
.sw-st-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:12px 0}
.sw-st-kpis div{background:#fff;border:1px solid #dcdcde;border-left:4px solid #E2B04A;border-radius:4px;padding:10px 12px}
.sw-st-kpis b{display:block;font-size:22px;line-height:1.2;color:#1d2327}
.sw-st-kpis span{font-size:12px;color:#50575e}
.sw-st-bar{background:#f0f0f1;border-radius:3px;height:8px;min-width:60px}
.sw-st-bar i{display:block;height:8px;border-radius:3px;background:#E2B04A}
.sw-st-wrap{overflow-x:auto}
.sw-st-note{background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px;margin:12px 0}
#sw_st_widget .sw-st-kpis{grid-template-columns:repeat(2,1fr)}
#sw_st_widget .sw-st-kpis b{font-size:18px}
</style>';
}

function sw_st_kpis(array $d, bool $short = false): string {
    $k = [];
    if ($d['mycred']) {
        $k[] = [sw_st_num($d['umlauf']), 'Ruhmespunkte im Umlauf · Konten mit Guthaben: ' . sw_st_num($d['halter'])];
        $k[] = [sw_st_num(array_sum(array_column($d['verdient_heute'], 's'))), 'heute verdient'];
        $k[] = [sw_st_num(array_sum(array_column($d['verdient_7'], 's'))), 'in 7 Tagen verdient'];
        $k[] = [sw_st_num($d['shop_7']), 'in 7 Tagen im Shop ausgegeben'];
    }
    if ($d['woo']) {
        $k[] = [sw_st_num($d['best_7']) . ' / ' . sw_st_num($d['best_30']), 'Bestellungen 7 / 30 Tage'];
    }
    $k[] = [sw_st_num($d['konten']), 'registrierte Konten' . ($d['konten_neu_7'] ? ' (+' . $d['konten_neu_7'] . ' in 7 Tagen)' : '')];
    if ($d['aktiv_7'] !== null) $k[] = [sw_st_num($d['aktiv_7']), 'aktive Spieler (Login in 7 Tagen)'];
    if ($short) $k = array_slice($k, 0, 6);
    return '<div class="sw-st-kpis">' . implode('', array_map(fn($x) => '<div><b>' . esc_html($x[0]) . '</b><span>' . esc_html($x[1]) . '</span></div>', $k)) . '</div>';
}

/** Satz zum Haustier-Preis (ohne HTML) oder ['', null]. */
function sw_st_pet_info(array $d): array {
    $rows = sw_st_price_rows($d);
    $pet = $rows['haustiere'] ?? (reset($rows) ?: null);
    if (!$pet) return ['', null];
    $txt = sprintf('%s kostet im Schnitt %s Ruhm – das sind %s (%d Ruhm pro Stunde, an Festtagen doppelt).',
        $pet['name'] === 'Haustiere' ? 'Ein Haustier' : 'Ein Artikel aus „' . $pet['name'] . '“', sw_st_num($pet['avg']), sw_st_hours($pet['h']), (int) $d['rate']);
    if ($pet['days'] > 0) {
        $txt .= sprintf(' Beim tatsächlichen Verdienst der letzten 7 Tage (Ø %s Ruhm pro Tag und Nutzer) dauert das etwa %s %s.',
            number_format_i18n($d['tagesverdienst'], 0), number_format_i18n($pet['days'], $pet['days'] < 10 ? 1 : 0), $pet['days'] < 1.5 ? 'Tag' : 'Tage');
    }
    return [$txt, $pet['verdict']];
}

function sw_st_pet_line(array $d): string {
    [$txt, $verdict] = sw_st_pet_info($d);
    if ($verdict === null) return '';
    return '<p class="sw-st-note">' . esc_html($txt) . ' Einschätzung: <strong>' . esc_html($verdict) . '</strong>.</p>';
}

// ---------------------------------------------------------------- Dashboard-Widget
add_action('wp_dashboard_setup', function () {
    if (!sw_st_allowed()) return;
    wp_add_dashboard_widget('sw_st_widget', 'Silberwacht in Zahlen', function () {
        $d = sw_st_data();
        echo sw_st_css() . sw_st_kpis($d, true) . sw_st_pet_line($d)
            . '<p><a href="' . esc_url(home_url('/verwaltung/ruhm-statistik')) . '">Alle Zahlen ansehen →</a> <span class="description">Stand '
            . esc_html(wp_date('H:i', $d['time'])) . ' Uhr</span></p>';
    });
});

// ---------------------------------------------------------------- Verwaltung (SW-807)
// Die Unterseite „Statistik“ liegt in der Verwaltung (/verwaltung/ruhm-statistik); WordPress liefert die Zahlen.
// GET sw/v1/vw/ruhm-statistik – dieselben Zahlen wie das Widget (10 Minuten Cache); POST …/neu rechnet neu.
if (function_exists('sw_vw_route')) {
    sw_vw_route('ruhm-statistik', '', 'GET', function (WP_REST_Request $r) {
        return sw_st_rest_daten(false);
    });
    // „Jetzt neu berechnen“: Cache löschen und frisch rechnen
    sw_vw_route('ruhm-statistik', 'neu', 'POST', function (WP_REST_Request $r) {
        delete_transient(SW_ST_CACHE);
        return sw_st_rest_daten(true);
    });
    sw_vw_umleiten('sw-statistik', 'ruhm-statistik');
}

function sw_st_rest_daten(bool $neu): array {
    $d = sw_st_data($neu);
    $refs = sw_st_refs();
    $heute = array_column($d['verdient_heute'] ?? [], 's', 'ref');
    $summe7 = array_sum(array_column($d['verdient_7'] ?? [], 's'));
    $herkunft = [];
    foreach ($d['verdient_7'] ?? [] as $x) {
        $herkunft[] = ['ref' => $x['ref'], 'name' => $refs[$x['ref']] ?? $x['ref'], 'heute' => (int) round((float) ($heute[$x['ref']] ?? 0)),
            'tage7' => (int) round((float) $x['s']), 'buchungen' => (int) $x['n'], 'nutzer' => (int) $x['u'],
            'anteil' => $summe7 > 0 ? round(100 * (float) $x['s'] / $summe7, 1) : 0];
    }
    $preise = [];
    foreach (sw_st_price_rows($d) as $slug => $p) {
        $preise[] = ['slug' => $slug, 'name' => $p['name'], 'artikel' => (int) $p['n'], 'avg' => round($p['avg']), 'min' => round($p['min']),
            'max' => round($p['max']), 'stunden' => round($p['h'], 1), 'tage' => round($p['days'], 1), 'urteil' => $p['verdict']];
    }
    [$haustier, $haustier_urteil] = sw_st_pet_info($d);
    $top = [];
    foreach ($d['top'] ?? [] as $name => $qty) $top[] = ['name' => (string) $name, 'stueck' => (int) $qty];
    return [
        'stand' => (int) $d['time'], 'mycred' => (bool) $d['mycred'], 'woo' => (bool) $d['woo'],
        'umlauf' => (int) ($d['umlauf'] ?? 0), 'halter' => (int) ($d['halter'] ?? 0),
        'heute' => (int) round((float) array_sum(array_column($d['verdient_heute'] ?? [], 's'))), 'tage7' => (int) round((float) $summe7),
        'herkunft' => $herkunft,
        'shop' => ['tage7' => (int) ($d['shop_7'] ?? 0), 'tage30' => (int) ($d['shop_30'] ?? 0), 'alle' => (int) ($d['shop_alle'] ?? 0), 'sonst30' => (int) ($d['abzug_sonst_30'] ?? 0)],
        'bestellungen' => ['tage7' => (int) ($d['best_7'] ?? 0), 'tage30' => (int) ($d['best_30'] ?? 0), 'umsatz30' => (int) round((float) ($d['umsatz_30'] ?? 0)), 'alle' => (int) ($d['best_alle'] ?? 0)],
        'top' => $top,
        'konten' => ['gesamt' => (int) $d['konten'], 'neu7' => (int) $d['konten_neu_7'], 'aktiv1' => $d['aktiv_1'], 'aktiv7' => $d['aktiv_7'], 'sonst7' => $d['spielkonten_sonst_7']],
        'preis' => ['rate' => (int) $d['rate'], 'spieltag' => (int) $d['spieltag'], 'tagesverdienst' => round((float) ($d['tagesverdienst'] ?? 0), 1),
            'verdiener7' => (int) ($d['verdiener_7'] ?? 0), 'haustier' => $haustier, 'haustier_urteil' => $haustier_urteil, 'zeilen' => $preise],
    ];
}
