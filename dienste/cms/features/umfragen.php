<?php
/*
 * Silberwacht – Umfragen: Seite /umfragen/ ([sw_umfragen]), Verwaltung im wp-admin unter „Website-Pflege → Umfragen“.
 * Admins legen Frage, 2–6 Antworten und ein Enddatum an. Angemeldete Nutzer stimmen je Umfrage genau einmal ab
 * (Primärschlüssel umfrage+user). Ergebnis als Balken – sichtbar nach der eigenen Stimme oder nach dem Ende.
 * Tabellen: {prefix}sw_umfrage, {prefix}sw_umfrage_stimme. Anlegen per Code: sw_uf_create($frage, [$a, $b, …], $endeTimestamp).
 */
defined('ABSPATH') || exit;

const SW_UF_DB = 1;

function sw_uf_t(string $which = 'umfrage'): string {
    global $wpdb;
    return $wpdb->prefix . ($which === 'stimme' ? 'sw_umfrage_stimme' : 'sw_umfrage');
}

add_action('init', function () {
    if ((int) get_option('sw_uf_db') >= SW_UF_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $cc = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE " . sw_uf_t() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  frage varchar(255) NOT NULL,
  antworten text NOT NULL,
  ende int(10) unsigned NOT NULL,
  created int(10) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY ende (ende)
) $cc;");
    dbDelta("CREATE TABLE " . sw_uf_t('stimme') . " (
  umfrage_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  antwort tinyint(3) unsigned NOT NULL,
  created int(10) unsigned NOT NULL,
  PRIMARY KEY  (umfrage_id,user_id)
) $cc;");
    update_option('sw_uf_db', SW_UF_DB, true);
});

function sw_uf_create(string $frage, array $antworten, int $ende): int {
    global $wpdb;
    $antworten = array_values(array_filter(array_map(fn($a) => trim(wp_strip_all_tags((string) $a)), $antworten), 'strlen'));
    $frage = trim(wp_strip_all_tags($frage));
    if ($frage === '' || count($antworten) < 2 || count($antworten) > 6 || $ende <= time()) return 0;
    $wpdb->insert(sw_uf_t(), ['frage' => mb_substr($frage, 0, 255), 'antworten' => wp_json_encode(array_map(fn($a) => mb_substr($a, 0, 120), $antworten), JSON_UNESCAPED_UNICODE),
        'ende' => $ende, 'created' => time()], ['%s', '%s', '%d', '%d']);
    return (int) $wpdb->insert_id;
}

function sw_uf_get(int $id): ?array {
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_uf_t() . ' WHERE id = %d', $id), ARRAY_A);
    if (!$r) return null;
    $r['antworten'] = (array) json_decode($r['antworten'], true);
    return $r;
}

/** Stimmen je Antwort-Index. */
function sw_uf_counts(int $id, int $n): array {
    global $wpdb;
    $c = array_fill(0, $n, 0);
    foreach ($wpdb->get_results($wpdb->prepare('SELECT antwort, COUNT(*) AS n FROM ' . sw_uf_t('stimme') . ' WHERE umfrage_id = %d GROUP BY antwort', $id), ARRAY_A) as $r) {
        if (isset($c[(int) $r['antwort']])) $c[(int) $r['antwort']] = (int) $r['n'];
    }
    return $c;
}

function sw_uf_my_vote(int $id, int $uid): ?int {
    global $wpdb;
    if (!$uid) return null;
    $v = $wpdb->get_var($wpdb->prepare('SELECT antwort FROM ' . sw_uf_t('stimme') . ' WHERE umfrage_id = %d AND user_id = %d', $id, $uid));
    return $v === null ? null : (int) $v;
}

/** Abstimmen. $dry = nur prüfen. */
function sw_uf_vote(int $uid, int $id, int $antwort, bool $dry = false): array {
    global $wpdb;
    if ($uid <= 0) return ['ok' => false, 'text' => 'Bitte melde dich zuerst an.'];
    $u = sw_uf_get($id);
    if (!$u) return ['ok' => false, 'text' => 'Diese Umfrage gibt es nicht.'];
    if ((int) $u['ende'] <= time()) return ['ok' => false, 'text' => 'Diese Umfrage ist schon beendet.'];
    if (!isset($u['antworten'][$antwort])) return ['ok' => false, 'text' => 'Bitte wähle eine Antwort.'];
    if (sw_uf_my_vote($id, $uid) !== null) return ['ok' => false, 'text' => 'Du hast hier schon abgestimmt.'];
    if ($dry) return ['ok' => true, 'dry' => true, 'text' => 'Trockenlauf: Stimme wäre gültig.'];
    $ok = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . sw_uf_t('stimme') . ' (umfrage_id, user_id, antwort, created) VALUES (%d, %d, %d, %d)', $id, $uid, $antwort, time()));
    return $ok ? ['ok' => true, 'text' => 'Danke für deine Stimme!'] : ['ok' => false, 'text' => 'Du hast hier schon abgestimmt.'];
}

// ---------------------------------------------------------------- Abstimmen (POST → Weiterleitung)
add_action('template_redirect', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['sw_uf_id']) || !is_page('umfragen')) return;
    if (!sw_sw_on('umfragen') || !is_user_logged_in()) return;
    $uid = get_current_user_id();
    $id = (int) $_POST['sw_uf_id'];
    $res = wp_verify_nonce((string) ($_POST['_sw_uf'] ?? ''), 'sw_uf_vote_' . $id)
        ? sw_uf_vote($uid, $id, isset($_POST['sw_uf_a']) ? (int) $_POST['sw_uf_a'] : -1)
        : ['ok' => false, 'text' => 'Die Seite war zu lange offen. Bitte versuch es noch einmal.'];
    set_transient('sw_uf_msg_' . $uid, $res + ['id' => $id], 120);
    wp_safe_redirect(get_permalink() . '#umfrage-' . $id, 303);
    exit;
}, 5);

add_action('wp_enqueue_scripts', function () {
    if (is_page('umfragen') && sw_sw_on('umfragen')) wp_enqueue_style('sw-mitmachen', sw_sw_asset('mitmachen.css'), [], null);
});

function sw_uf_bars(array $u, ?int $mine): string {
    $c = sw_uf_counts((int) $u['id'], count($u['antworten']));
    $total = array_sum($c);
    $max = $c ? max($c) : 0;
    $h = '<ul class="sw-uf-bars">';
    foreach ($u['antworten'] as $i => $a) {
        $pct = $total ? (int) round(100 * $c[$i] / $total) : 0;
        $h .= '<li class="' . ($max && $c[$i] === $max ? 'is-top' : '') . '"><span class="sw-uf-label">' . esc_html($a)
            . ($mine === $i ? ' <span class="sw-muted">(deine Stimme)</span>' : '') . '</span>'
            . '<span class="sw-mm-bar"><i style="width:' . $pct . '%"></i></span><span class="sw-uf-pct">' . $pct . ' %</span></li>';
    }
    return $h . '</ul><p class="sw-muted">' . $total . ' ' . ($total === 1 ? 'Stimme' : 'Stimmen') . '</p>';
}

add_shortcode('sw_umfragen', function () {
    if (!sw_sw_on('umfragen')) return '';
    global $wpdb;
    $uid = get_current_user_id();
    $now = time();
    $active = $wpdb->get_results($wpdb->prepare('SELECT id FROM ' . sw_uf_t() . ' WHERE ende > %d ORDER BY ende ASC, id DESC', $now), ARRAY_A);
    $ended = $wpdb->get_results($wpdb->prepare('SELECT id FROM ' . sw_uf_t() . ' WHERE ende <= %d ORDER BY ende DESC LIMIT 10', $now), ARRAY_A);
    $h = '<div class="sw-mm-wrap sw-uf"><p class="sw-lead">Hier fragen wir dich, wie es mit Silberwacht weitergehen soll. Jede Stimme zählt einmal – das Ergebnis siehst du, sobald du abgestimmt hast.</p>';
    $msg = $uid ? get_transient('sw_uf_msg_' . $uid) : null;
    if (is_array($msg)) delete_transient('sw_uf_msg_' . $uid);

    $render = function (int $id, bool $open) use ($uid, $msg) {
        $u = sw_uf_get($id);
        if (!$u) return '';
        $mine = sw_uf_my_vote($id, $uid);
        $h = '<article class="sw-card-a sw-uf-poll' . ($open ? '' : ' is-ended') . '" id="umfrage-' . $id . '"><p class="sw-kicker">'
            . ($open ? 'Läuft bis ' . esc_html(wp_date('j. F Y, H:i', (int) $u['ende'])) . ' Uhr' : 'Beendet am ' . esc_html(wp_date('j. F Y', (int) $u['ende']))) . '</p>'
            . '<h3>' . esc_html($u['frage']) . '</h3>';
        if (is_array($msg) && (int) ($msg['id'] ?? 0) === $id) {
            $h .= '<p class="sw-notice ' . ($msg['ok'] ? 'sw-mm-ok' : 'sw-mm-err') . '">' . esc_html($msg['text']) . '</p>';
        }
        if ($open && $mine === null) {
            if ($uid) {
                $h .= '<form method="post" class="sw-uf-form"><input type="hidden" name="sw_uf_id" value="' . $id . '">'
                    . '<input type="hidden" name="_sw_uf" value="' . esc_attr(wp_create_nonce('sw_uf_vote_' . $id)) . '"><fieldset><legend class="screen-reader-text">' . esc_html($u['frage']) . '</legend>';
                foreach ($u['antworten'] as $i => $a) {
                    $h .= '<label class="sw-rt-a"><input type="radio" name="sw_uf_a" value="' . $i . '" required> <span>' . esc_html($a) . '</span></label>';
                }
                $h .= '</fieldset><p><button type="submit" class="sw-fa-btn">Abstimmen</button></p></form>';
            } else {
                $h .= '<ul class="sw-uf-plain">';
                foreach ($u['antworten'] as $a) $h .= '<li>' . esc_html($a) . '</li>';
                $h .= '</ul><p class="sw-notice"><a href="' . esc_url(wp_login_url(get_permalink())) . '">Melde dich an</a>, um abzustimmen.</p>';
            }
        } else {
            $h .= sw_uf_bars($u, $mine);
        }
        return $h . '</article>';
    };

    if ($active) {
        $h .= '<h2>Laufende Umfragen</h2><div class="sw-uf-list">';
        foreach ($active as $r) $h .= $render((int) $r['id'], true);
        $h .= '</div>';
    } else {
        $h .= sw_leer('umfragen', $ended ? ['klein' => true] : []);   // SW-725
    }
    if ($ended) {
        $h .= '<h2>Abgeschlossen</h2><div class="sw-uf-list">';
        foreach ($ended as $r) $h .= $render((int) $r['id'], false);
        $h .= '</div>';
    }
    return $h . '</div>';
});

// ---------------------------------------------------------------- wp-admin: Website-Pflege → Umfragen
add_action('admin_menu', function () {
    add_submenu_page('sw-werkzeuge', 'Umfragen', 'Umfragen', 'manage_options', 'sw-umfragen', 'sw_uf_admin');
}, 20);

function sw_uf_admin(): void {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $notice = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['sw_uf_do'])) {
        check_admin_referer('sw_uf_admin');
        $do = sanitize_key($_POST['sw_uf_do']);
        $id = (int) ($_POST['id'] ?? 0);
        if ($do === 'neu') {
            $tz = new DateTimeZone('Europe/Berlin');
            $date = sanitize_text_field(wp_unslash($_POST['ende'] ?? ''));
            $d = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' 23:59', $tz);
            $new = $d ? sw_uf_create(wp_unslash((string) ($_POST['frage'] ?? '')), (array) wp_unslash($_POST['antwort'] ?? []), $d->getTimestamp()) : 0;
            $notice = $new ? 'Umfrage angelegt.' : 'Nicht angelegt: Frage, 2–6 Antworten und ein Enddatum in der Zukunft sind nötig.';
        } elseif ($do === 'beenden' && $id) {
            $wpdb->update(sw_uf_t(), ['ende' => time()], ['id' => $id], ['%d'], ['%d']);
            $notice = 'Umfrage beendet.';
        } elseif ($do === 'loeschen' && $id) {
            $wpdb->delete(sw_uf_t('stimme'), ['umfrage_id' => $id], ['%d']);
            $wpdb->delete(sw_uf_t(), ['id' => $id], ['%d']);
            $notice = 'Umfrage samt Stimmen gelöscht.';
        }
    }
    echo '<div class="wrap"><h1>Umfragen</h1>';
    if ($notice) echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
    echo '<p>Angemeldete Spieler stimmen auf <a href="' . esc_url(home_url('/umfragen/')) . '" target="_blank">/umfragen/</a> einmal pro Umfrage ab. '
        . 'Das Ergebnis sehen sie nach ihrer Stimme oder nach dem Ende.' . (sw_sw_state('umfragen') !== 'an' ? ' <strong>Die Seite ist noch nicht für alle freigeschaltet.</strong>' : '') . '</p>';

    echo '<h2>Neue Umfrage</h2><form method="post">';
    wp_nonce_field('sw_uf_admin');
    echo '<input type="hidden" name="sw_uf_do" value="neu"><table class="form-table"><tr><th><label for="sw-uf-frage">Frage</label></th>'
        . '<td><input type="text" id="sw-uf-frage" name="frage" class="large-text" maxlength="255" required></td></tr><tr><th>Antworten (2–6)</th><td>';
    for ($i = 0; $i < 6; $i++) {
        echo '<p><input type="text" name="antwort[]" class="regular-text" maxlength="120"' . ($i < 2 ? ' required' : '') . ' placeholder="Antwort ' . ($i + 1) . ($i < 2 ? '' : ' (optional)') . '"></p>';
    }
    echo '</td></tr><tr><th><label for="sw-uf-ende">Endet am</label></th><td><input type="date" id="sw-uf-ende" name="ende" required min="' . esc_attr(wp_date('Y-m-d')) . '" value="'
        . esc_attr(wp_date('Y-m-d', time() + 14 * DAY_IN_SECONDS)) . '"> <span class="description">um 23:59 Uhr</span></td></tr></table>';
    submit_button('Umfrage anlegen');
    echo '</form>';

    $rows = $wpdb->get_results('SELECT id FROM ' . sw_uf_t() . ' ORDER BY id DESC LIMIT 100', ARRAY_A);
    echo '<h2>Alle Umfragen</h2>';
    if (!$rows) { echo '<p>Noch keine.</p></div>'; return; }
    echo '<table class="widefat striped"><thead><tr><th>Frage</th><th>Ende</th><th>Ergebnis</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $u = sw_uf_get((int) $r['id']);
        $c = sw_uf_counts((int) $u['id'], count($u['antworten']));
        $total = array_sum($c);
        $res = [];
        foreach ($u['antworten'] as $i => $a) $res[] = esc_html($a) . ': <strong>' . $c[$i] . '</strong>' . ($total ? ' (' . round(100 * $c[$i] / $total) . ' %)' : '');
        $open = (int) $u['ende'] > time();
        echo '<tr><td><strong>' . esc_html($u['frage']) . '</strong></td><td>' . esc_html(wp_date('j. M Y, H:i', (int) $u['ende'])) . ($open ? '<br><em>läuft</em>' : '<br>beendet') . '</td>'
            . '<td>' . implode('<br>', $res) . '<br><em>' . $total . ' Stimmen</em></td><td>';
        foreach (array_filter(['beenden' => $open ? 'Jetzt beenden' : '', 'loeschen' => 'Löschen']) as $do => $label) {
            echo '<form method="post" style="display:inline-block;margin:0 .4em .4em 0"' . ($do === 'loeschen' ? ' onsubmit="return confirm(\'Umfrage samt allen Stimmen löschen?\')"' : '') . '>';
            wp_nonce_field('sw_uf_admin');
            echo '<input type="hidden" name="sw_uf_do" value="' . $do . '"><input type="hidden" name="id" value="' . (int) $u['id'] . '"><button class="button' . ($do === 'loeschen' ? ' button-link-delete' : '') . '">' . $label . '</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}
