<?php
/*
 * Silberwacht – Tippspiel: Seite /tippspiel/ ([sw_tippspiel]).
 * Für jede der 8 Hauptstädte: „Hält <Stadt> der nächsten Belagerung stand?“ – Ja/Nein mit 5–50 Ruhm Einsatz.
 * Einsatz wird sofort abgezogen (myCred, Referenz sw_tipp_einsatz), höchstens 1 offener Tipp pro Stadt und Nutzer.
 * Aufgelöst alle 5 Minuten (Cron sw_tp_cron): die erste Belagerung der Stadt, die NACH dem Tipp begann und in
 * acore_characters.sw_livemap_siege_history steht (outcome 'gehalten'|'gefallen'). Gewinn = Einsatz × Quote (sw_tipp_gewinn).
 * Quote je Stadt aus der bisherigen Bilanz gehalten/gefallen (Laplace-geglättet), begrenzt auf 1,3 … 3,0, beim Tippen festgeschrieben.
 * Test ohne Buchung: wp eval 'print_r(sw_tp_resolve(true));'  ·  wp eval 'print_r(sw_tp_place(1, 0, 1, 10, true));'
 */
defined('ABSPATH') || exit;

const SW_TP_MIN = 5;
const SW_TP_MAX = 50;
const SW_TP_DB = 1;

function sw_tp_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_tipp';
}

add_action('init', function () {
    if ((int) get_option('sw_tp_db') < SW_TP_DB) {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = sw_tp_table();
        dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  city tinyint(3) unsigned NOT NULL,
  tipp tinyint(1) unsigned NOT NULL,
  einsatz int(10) unsigned NOT NULL,
  quote smallint(5) unsigned NOT NULL,
  created int(10) unsigned NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'offen',
  offen_key varchar(32) DEFAULT NULL,
  siege_id int(10) unsigned DEFAULT NULL,
  gewinn int(10) unsigned NOT NULL DEFAULT 0,
  resolved int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY offen_key (offen_key),
  KEY user_id (user_id),
  KEY status (status)
) {$wpdb->get_charset_collate()};");
        update_option('sw_tp_db', SW_TP_DB, true);
    }
    if (!wp_next_scheduled('sw_tp_cron')) wp_schedule_event(time() + 120, 'sw_5min', 'sw_tp_cron');
});
add_action('sw_tp_cron', function () { sw_tp_resolve(false); });

add_filter('mycred_all_references', function ($refs) {
    return $refs + ['sw_tipp_einsatz' => 'Tippspiel-Einsatz', 'sw_tipp_gewinn' => 'Tippspiel-Gewinn'];
});

function sw_tp_cities(): array {
    return defined('SW_EV_CITIES') ? SW_EV_CITIES : [0 => 'Sturmwind', 1 => 'Eisenschmiede', 2 => 'Darnassus', 3 => 'Die Exodar',
        4 => 'Orgrimmar', 5 => 'Unterstadt', 6 => 'Donnerfels', 7 => 'Silbermond'];
}

/** Bilanz je Stadt aus der Belagerungs-Historie: [city => ['h'=>gehalten,'g'=>gefallen]] (10 min zwischengespeichert). */
function sw_tp_bilanz(): array {
    $c = get_transient('sw_tp_bilanz');
    if (is_array($c)) return $c;
    $out = [];
    foreach (sw_tp_cities() as $id => $n) $out[$id] = ['h' => 0, 'g' => 0];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT city, outcome, COUNT(*) AS n FROM {$n['char']}.sw_livemap_siege_history GROUP BY city, outcome") as $r) {
            if (isset($out[(int) $r['city']])) $out[(int) $r['city']][$r['outcome'] === 'gefallen' ? 'g' : 'h'] += (int) $r['n'];
        }
        mysqli_close($db);
    }
    set_transient('sw_tp_bilanz', $out, 10 * MINUTE_IN_SECONDS);
    return $out;
}

/** Quoten (×100) für „hält“ (1) und „fällt“ (0). */
function sw_tp_quote(int $city): array {
    $b = sw_tp_bilanz()[$city] ?? ['h' => 0, 'g' => 0];
    $pHold = ($b['h'] + 1) / ($b['h'] + $b['g'] + 2);
    $q = fn(float $p) => (int) round(round(max(1.3, min(3.0, 1 / $p)), 1) * 100);
    return [1 => $q($pHold), 0 => $q(1 - $pHold)];
}

function sw_tp_fmt_quote(int $q): string {
    return number_format($q / 100, 1, ',', '');
}

/** Städte, die gerade belagert werden (oder deren Belagerung gleich beginnt): dort keine neuen Tipps. */
function sw_tp_under_siege(): array {
    if (!function_exists('sw_ev_state')) return [];
    return array_map(fn($s) => (int) $s['city'], sw_ev_state()['sieges'] ?? []);
}

/**
 * Tipp abgeben. $dry = nur prüfen, nichts speichern, nichts abbuchen.
 * Rückgabe ['ok'=>bool, 'text'=>…]
 */
function sw_tp_place(int $uid, int $city, int $tipp, int $einsatz, bool $dry = false): array {
    global $wpdb;
    $cities = sw_tp_cities();
    if ($uid <= 0) return ['ok' => false, 'text' => 'Bitte melde dich zuerst an.'];
    if (!isset($cities[$city]) || !in_array($tipp, [0, 1], true)) return ['ok' => false, 'text' => 'Ungültiger Tipp.'];
    if ($einsatz < SW_TP_MIN || $einsatz > SW_TP_MAX) return ['ok' => false, 'text' => sprintf('Der Einsatz muss zwischen %d und %d Ruhm liegen.', SW_TP_MIN, SW_TP_MAX)];
    if (in_array($city, sw_tp_under_siege(), true)) return ['ok' => false, 'text' => $cities[$city] . ' wird gerade belagert. Tippen kannst du erst wieder, wenn der Kampf vorbei ist.'];
    if (!function_exists('mycred_add')) return ['ok' => false, 'text' => 'Die Ruhmespunkte sind gerade nicht verfügbar.'];
    $bal = (float) mycred_get_users_balance($uid);
    if ($bal < $einsatz) return ['ok' => false, 'text' => sprintf('Dein Guthaben reicht nicht (%s Ruhm).', number_format_i18n($bal))];
    $t = sw_tp_table();
    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE offen_key = %s", $uid . ':' . $city))) {
        return ['ok' => false, 'text' => 'Auf ' . $cities[$city] . ' hast du schon einen offenen Tipp.'];
    }
    $quote = sw_tp_quote($city)[$tipp];
    $was = $tipp ? 'hält stand' : 'fällt';
    if ($dry) return ['ok' => true, 'dry' => true, 'quote' => $quote, 'text' => sprintf('Trockenlauf: Tipp „%s %s“ mit %d Ruhm, Quote %s wäre möglich.', $cities[$city], $was, $einsatz, sw_tp_fmt_quote($quote))];

    $ok = $wpdb->insert($t, ['user_id' => $uid, 'city' => $city, 'tipp' => $tipp, 'einsatz' => $einsatz, 'quote' => $quote,
        'created' => time(), 'status' => 'offen', 'offen_key' => $uid . ':' . $city], ['%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s']);
    if (!$ok) return ['ok' => false, 'text' => 'Auf ' . $cities[$city] . ' hast du schon einen offenen Tipp.'];
    $id = (int) $wpdb->insert_id;
    if (!mycred_add('sw_tipp_einsatz', $uid, -$einsatz, sprintf('Tippspiel: Einsatz auf „%s %s“', $cities[$city], $was), $id)) {
        $wpdb->delete($t, ['id' => $id], ['%d']);
        return ['ok' => false, 'text' => 'Der Einsatz konnte nicht abgebucht werden. Es wurde nichts getippt.'];
    }
    return ['ok' => true, 'id' => $id, 'text' => sprintf('Dein Tipp steht: %s %s – %d Ruhm zu Quote %s. Möglicher Gewinn: %d Ruhm.',
        $cities[$city], $was, $einsatz, sw_tp_fmt_quote($quote), (int) round($einsatz * $quote / 100))];
}

/**
 * Offene Tipps auflösen. $dry = nur ausrechnen. $history (für Tests) ersetzt die Belagerungs-Historie:
 * Liste von ['id','city','started','ended','outcome'].
 */
function sw_tp_resolve(bool $dry = false, ?array $history = null): array {
    global $wpdb;
    $t = sw_tp_table();
    $open = $wpdb->get_results("SELECT * FROM $t WHERE status = 'offen' ORDER BY id", ARRAY_A);
    if (!$open) return [];
    if ($history === null) {
        $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
        if (!$db) return [];
        $n = sw_lm_db_names();
        $min = (int) min(array_column($open, 'created'));
        $history = sw_lm_rows($db, "SELECT id, city, started, ended, outcome FROM {$n['char']}.sw_livemap_siege_history WHERE started > $min ORDER BY started, id");
        mysqli_close($db);
    }
    $cities = sw_tp_cities();
    $out = [];
    foreach ($open as $tp) {
        $hit = null;
        foreach ($history as $s) {
            if ((int) $s['city'] === (int) $tp['city'] && (int) $s['started'] > (int) $tp['created']) { $hit = $s; break; }
        }
        if (!$hit) continue;
        $held = $hit['outcome'] !== 'gefallen';
        $won = $held === ((int) $tp['tipp'] === 1);
        $gewinn = $won ? (int) round((int) $tp['einsatz'] * (int) $tp['quote'] / 100) : 0;
        $city = $cities[(int) $tp['city']] ?? '?';
        $out[] = ['tipp' => (int) $tp['id'], 'user' => (int) $tp['user_id'], 'stadt' => $city, 'gehalten' => $held, 'gewonnen' => $won, 'gewinn' => $gewinn];
        if ($dry) continue;
        if ($won) {
            sw_ruhm_give('sw_tipp_gewinn', (int) $tp['user_id'], $gewinn, sprintf('Tippspiel gewonnen: %s %s (%d × %s)', $city,
                $held ? 'hielt stand' : 'ist gefallen', (int) $tp['einsatz'], sw_tp_fmt_quote((int) $tp['quote'])), (int) $tp['id']);
        }
        $wpdb->update($t, ['status' => $won ? 'gewonnen' : 'verloren', 'offen_key' => null, 'siege_id' => (int) $hit['id'],
            'gewinn' => $gewinn, 'resolved' => time()], ['id' => (int) $tp['id']]);
    }
    return $out;
}

// ---------------------------------------------------------------- Formular (POST → Weiterleitung)
add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['sw_tp_city']) || !is_page('tippspiel')) return;
    if (!sw_sw_on('tippspiel') || !is_user_logged_in()) return;
    $uid = get_current_user_id();
    if (!wp_verify_nonce((string) ($_POST['_sw_tp'] ?? ''), 'sw_tp_place')) {
        $res = ['ok' => false, 'text' => 'Die Seite war zu lange offen. Bitte versuch es noch einmal.'];
    } else {
        $res = sw_tp_place($uid, (int) $_POST['sw_tp_city'], (int) ($_POST['sw_tp_tipp'] ?? -1), (int) ($_POST['sw_tp_einsatz'] ?? 0));
    }
    set_transient('sw_tp_msg_' . $uid, $res, 120);
    wp_safe_redirect(get_permalink() . '#stadt-' . (int) $_POST['sw_tp_city'], 303);
    exit;
}, 5);

add_action('wp_enqueue_scripts', function () {
    if (is_page('tippspiel') && sw_sw_on('tippspiel')) wp_enqueue_style('sw-mitmachen', sw_sw_asset('mitmachen.css'), [], null);
});

// ---------------------------------------------------------------- Seite
add_shortcode('sw_tippspiel', function () {
    if (!sw_sw_on('tippspiel')) return '';
    global $wpdb;
    $t = sw_tp_table();
    $uid = get_current_user_id();
    $cities = sw_tp_cities();
    $alliance = defined('SW_EV_ALLIANCE') ? SW_EV_ALLIANCE : [0, 1, 2, 3];
    $bilanz = sw_tp_bilanz();
    $siege = sw_tp_under_siege();

    $h = '<div class="sw-mm-wrap sw-tps"><p class="sw-lead">Hält die Stadt der nächsten Belagerung stand? Setz ' . SW_TP_MIN . ' bis ' . SW_TP_MAX
        . ' Ruhm auf deinen Tipp. Liegst du richtig, bekommst du <strong>Einsatz × Quote</strong> zurück.</p>';
    $msg = $uid ? get_transient('sw_tp_msg_' . $uid) : null;
    if (is_array($msg)) {
        delete_transient('sw_tp_msg_' . $uid);
        $h .= '<p class="sw-notice ' . ($msg['ok'] ? 'sw-mm-ok' : 'sw-mm-err') . '">' . esc_html($msg['text']) . '</p>';
    }
    if ($uid) {
        $h .= '<p>Dein Guthaben: <strong>' . (function_exists('sw_balance_html') ? sw_balance_html() : '') . '</strong></p>';
    } else {
        $h .= '<p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink())) . '">Melde dich an</a>, um mitzutippen.</p>';
    }

    // Stimmung: offene Tipps je Stadt
    $mood = [];
    foreach ($wpdb->get_results("SELECT city, SUM(tipp) AS ja, COUNT(*) AS n FROM $t WHERE status = 'offen' GROUP BY city", ARRAY_A) as $r) {
        $mood[(int) $r['city']] = ['ja' => (int) $r['ja'], 'n' => (int) $r['n']];
    }
    $mine = [];
    if ($uid) {
        foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE user_id = %d AND status = 'offen'", $uid), ARRAY_A) as $r) $mine[(int) $r['city']] = $r;
    }
    $nonce = wp_create_nonce('sw_tp_place');

    // Noch nie eine Stadt belagert und kein offener Tipp: ein flacher Kasten oben statt „noch nie belagert“/„noch keine Tipps“ auf jeder Karte.
    // Karten mit Quote und Tippformular bleiben darunter stehen.
    $leer = !$mood && function_exists('sw_leer');
    foreach ($bilanz as $b) $leer = $leer && !($b['h'] + $b['g']);
    if ($leer) $h .= sw_leer('tippspiel', ['klein' => true]);

    $h .= '<div class="sw-cards sw-tps-cards">';
    foreach ($cities as $id => $name) {
        $ally = in_array($id, $alliance, true);
        $b = $bilanz[$id];
        $q = sw_tp_quote($id);
        $m = $mood[$id] ?? ['ja' => 0, 'n' => 0];
        $pct = $m['n'] ? (int) round(100 * $m['ja'] / $m['n']) : 0;
        $h .= '<article class="sw-card-a sw-tps-card ' . ($ally ? 'sw-allianz' : 'sw-horde') . '" id="stadt-' . $id . '">'
            . '<p class="sw-kicker">' . ($ally ? 'Allianz' : 'Horde') . '</p><h3>' . esc_html($name) . '</h3>'
            . ($leer ? '' : '<p class="sw-muted">' . ($b['h'] + $b['g'] ? $b['h'] . '× gehalten · ' . $b['g'] . '× gefallen' : 'noch nie belagert') . '</p>'
            . '<div class="sw-tps-mood" title="Stimmung der Spieler"><div class="sw-mm-bar"><i style="width:' . $pct . '%"></i></div>'
            . '<span>' . ($m['n'] ? $pct . ' % glauben: hält stand <span class="sw-muted">(' . $m['n'] . ' ' . ($m['n'] === 1 ? 'Tipp' : 'Tipps') . ')</span>' : '<span class="sw-muted">noch keine Tipps</span>') . '</span></div>')
            . '<p class="sw-tps-quote">Quote: hält <strong>' . sw_tp_fmt_quote($q[1]) . '</strong> · fällt <strong>' . sw_tp_fmt_quote($q[0]) . '</strong></p>';
        if (isset($mine[$id])) {
            $r = $mine[$id];
            $h .= '<p class="sw-tps-mine">Dein Tipp: <strong>' . ((int) $r['tipp'] ? 'hält stand' : 'fällt') . '</strong> · ' . (int) $r['einsatz'] . ' Ruhm zu '
                . sw_tp_fmt_quote((int) $r['quote']) . ' → bis zu <strong>' . (int) round($r['einsatz'] * $r['quote'] / 100) . '</strong></p>';
        } elseif (in_array($id, $siege, true)) {
            $h .= '<p class="sw-tps-mine">⚔️ Wird gerade belagert – Tipps erst danach wieder.</p>';
        } elseif ($uid) {
            $h .= '<form method="post" class="sw-tps-form"><input type="hidden" name="_sw_tp" value="' . esc_attr($nonce) . '"><input type="hidden" name="sw_tp_city" value="' . $id . '">'
                . '<fieldset><legend class="screen-reader-text">Hält ' . esc_html($name) . ' stand?</legend>'
                . '<label><input type="radio" name="sw_tp_tipp" value="1" required> Hält stand</label>'
                . '<label><input type="radio" name="sw_tp_tipp" value="0"> Fällt</label></fieldset>'
                . '<label class="sw-tps-stake">Einsatz <input type="number" name="sw_tp_einsatz" min="' . SW_TP_MIN . '" max="' . SW_TP_MAX . '" step="1" value="10" required> Ruhm</label>'
                . '<button type="submit" class="sw-fa-btn">Tippen</button></form>';
        }
        $h .= '</article>';
    }
    $h .= '</div>';

    if ($uid) {
        $done = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE user_id = %d AND status <> 'offen' ORDER BY resolved DESC, id DESC LIMIT 25", $uid), ARRAY_A);
        $h .= '<h2>Deine erledigten Tipps</h2>';
        if (!$done) {
            $h .= '<p class="sw-muted">Noch keiner. Aufgelöst wird, sobald eine Stadt nach deinem Tipp belagert wurde – meist innerhalb von 5 Minuten nach dem Kampf.</p>';
        } else {
            $h .= '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Stadt</th><th>Dein Tipp</th><th>Einsatz</th><th>Quote</th><th>Ergebnis</th><th>Gewinn</th></tr></thead><tbody>';
            foreach ($done as $r) {
                $won = $r['status'] === 'gewonnen';
                $h .= '<tr><td>' . esc_html($cities[(int) $r['city']] ?? '?') . '<br><span class="sw-muted">' . esc_html(wp_date('j. M, H:i', (int) $r['created'])) . '</span></td>'
                    . '<td>' . ((int) $r['tipp'] ? 'hält stand' : 'fällt') . '</td><td>' . (int) $r['einsatz'] . '</td><td>' . sw_tp_fmt_quote((int) $r['quote']) . '</td>'
                    . '<td>' . ($won ? '✅ richtig' : '❌ daneben') . '</td><td>' . ($won ? '+' . (int) $r['gewinn'] : '–') . '</td></tr>';
            }
            $h .= '</tbody></table></div>';
        }
    }
    $h .= '<p class="sw-muted">So funktioniert es: Dein Einsatz wird sofort abgezogen. Entscheidend ist die erste Belagerung der Stadt, die nach deinem Tipp beginnt. '
        . 'Die Quote richtet sich nach der bisherigen Bilanz der Stadt und gilt so, wie sie beim Tippen angezeigt wurde. Pro Stadt kannst du einen offenen Tipp haben. '
        . 'Alle Belagerungen siehst du bei der <a href="' . esc_url(home_url('/stadtwache/')) . '">Stadtwache</a>.</p>';
    return $h . '</div>';
});
