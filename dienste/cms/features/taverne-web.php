<?php
/*
 * Taverne ↔ Website (SW-74, Epic SW-67). Was hier steht, holen andere Teile der Website ab:
 *   - Mein Silberwacht: Kachel „Neu in deinen Themen“ (sw_wg_register 'taverne-neu') + Zähler im Kontomenü (Filter sw_konto_neu,
 *     sw_konto_links in sw-site.php) + Zeile „Seit deinem letzten Besuch“ (features/willkommen.php). „Gesehen“ merkt sich die
 *     Themenansicht je Nutzer (User-Meta sw_tav_gesehen).
 *   - Azeroth-Kurier am Sonntag: Rubrik „Aus der Taverne“ (meistgeprosteter bzw. bester Satz der Woche, sw_tav_web_zitat, in
 *     sw-sonntag.php); Azeroth-Build: Klatsch über das heißeste Thema des Tages (sw_tav_web_klatsch, in sw_build_buntes).
 *   - Belauscht: Sätze der Bot-Spieler aus der Taverne (sw_tav_web_belauscht, Kanal „Taverne“).
 *   - Discord: neue Themen (Art 'taverne' in SW_DC_TYPES, abschaltbar wie die übrigen; sw_tav_web_discord).
 *   - Charakterseite: „Zuletzt in der Taverne gesagt“ (Filter sw_charakter_nach_werten) – Bots: was ihr Spieler unter dem Main
 *     schreibt; echte Charaktere: was als Held geschrieben wurde.
 *   - Suche: Bereich „Taverne“ (sw_su_g_taverne in features/suche.php).
 *   - Wochenaufgabe „Schreib in der Taverne“ und Abzeichen „Stammgast der Taverne“ gab es schon (wochenaufgaben.php, abzeichen.php).
 */
defined('ABSPATH') || exit;

// ---------------------------------------------------------------- Neu in deinen Themen
/** Merkt, dass der Nutzer ein Thema jetzt gesehen hat (Themenansicht). */
function sw_tav_web_gesehen(int $uid, int $pid): void {
    if (!$uid || !$pid) return;
    $g = get_user_meta($uid, 'sw_tav_gesehen', true);
    $g = is_array($g) ? $g : [];
    $g[$pid] = time();
    arsort($g);
    update_user_meta($uid, 'sw_tav_gesehen', array_slice($g, 0, 150, true));
    delete_transient('sw_tav_neu_' . $uid);
}

/** Themen, in denen der Nutzer in den letzten 30 Tagen mitgeschrieben hat, mit Zahl neuer Antworten anderer: [[pid, titel, neu, zuletzt], …]. */
function sw_tav_web_meine(int $uid): array {
    if (!$uid) return [];
    $c = get_transient('sw_tav_neu_' . $uid);
    if (is_array($c)) return $c;
    global $wpdb;
    $seit = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
    $pids = array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_status = 'publish' AND post_author = %d AND post_date_gmt > %s
         UNION SELECT DISTINCT c.comment_post_ID FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
         WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.user_id = %d AND c.comment_date_gmt > %s", $uid, $seit, $uid, $seit)));
    $g = get_user_meta($uid, 'sw_tav_gesehen', true);
    $g = is_array($g) ? $g : [];
    $out = [];
    foreach (array_slice($pids, 0, 60) as $pid) {
        // ab wann ist „neu“: zuletzt gesehen, sonst der eigene letzte Beitrag
        $ab = (int) ($g[$pid] ?? 0);
        if (!$ab) $ab = (int) strtotime((string) $wpdb->get_var($wpdb->prepare("SELECT MAX(comment_date_gmt) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND user_id = %d", $pid, $uid)) . ' UTC')
            ?: (int) get_post_time('U', true, $pid);
        $r = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) n, MAX(comment_date_gmt) z FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1'
            AND user_id <> %d AND comment_date_gmt > %s", $pid, $uid, gmdate('Y-m-d H:i:s', $ab)));
        $out[] = ['pid' => $pid, 'titel' => get_the_title($pid), 'neu' => (int) $r->n, 'zuletzt' => $r->z ? (int) strtotime($r->z . ' UTC') : (int) get_post_meta($pid, 'sw_tav_last', true)];
    }
    usort($out, fn($a, $b) => [$b['neu'] > 0, $b['zuletzt']] <=> [$a['neu'] > 0, $a['zuletzt']]);
    set_transient('sw_tav_neu_' . $uid, $out, MINUTE_IN_SECONDS);
    return $out;
}

function sw_tav_web_neu_summe(int $uid): int {
    return array_sum(array_column(sw_tav_web_meine($uid), 'neu'));
}

/** Kachel „Neu in deinen Themen“. */
function sw_tav_web_w_neu() {
    $uid = get_current_user_id();
    $l = sw_tav_web_meine($uid);
    if (!$l) return '<p class="sw-wg-muted">Du schreibst noch in keinem Thema mit. Am Stammtisch ist immer ein Platz frei.</p>'
        . '<p><a href="' . esc_url(home_url('/taverne/')) . '">Zur Taverne →</a></p>';
    $neu = array_sum(array_column($l, 'neu'));
    $h = '<ul class="sw-db-tav">';
    foreach (array_slice($l, 0, 6) as $x) {
        $h .= '<li' . ($x['neu'] ? ' class="is-neu"' : '') . '><a href="' . esc_url(sw_tav_url($x['pid'])) . '">' . (function_exists('sw_tav_emojis') ? sw_tav_emojis(esc_html($x['titel'])) : esc_html($x['titel'])) . '</a>'
            . ' <span class="sw-wg-muted">' . ($x['neu'] ? '<b>' . $x['neu'] . ' neu</b> · ' : '') . esc_html(sw_tav_when($x['zuletzt'])) . '</span></li>';
    }
    return ['html' => $h . '</ul>', 'badge' => $neu ? $neu . ' neu' : '', 'more' => [['Zur Taverne', home_url('/taverne/')]]];
}

add_action('init', function () {
    if (!function_exists('sw_wg_register')) return;
    sw_wg_register('taverne-neu', ['title' => 'Neu in deinen Themen', 'render' => 'sw_tav_web_w_neu', 'auth' => true, 'feature' => 'taverne', 'group' => 'mein',
        'size' => 4, 'sizes' => [4, 8], 'url' => '/taverne/', 'icon' => 'inv_drink_04', 'desc' => 'Neue Antworten in Taverne-Themen, in denen du mitschreibst.']);
}, 20);

// Kontomenü: Zähler und Link
add_filter('sw_konto_neu', fn($n) => (int) $n + (function_exists('sw_sw_on') && sw_sw_on('taverne') ? sw_tav_web_neu_summe(get_current_user_id()) : 0));
add_filter('sw_konto_links', function ($links) {
    if (!function_exists('sw_sw_on') || !sw_sw_on('taverne')) return $links;
    $n = sw_tav_web_neu_summe(get_current_user_id());
    $links[] = [$n ? 'Taverne (' . $n . ' neu)' : 'Taverne', home_url('/taverne/')];
    return $links;
});

// ---------------------------------------------------------------- Zitat und Klatsch
/** Ein guter Satz aus einem Beitrag: der längste zwischen 30 und 180 Zeichen, sonst der Anfang. */
function sw_tav_web_satz(string $t): string {
    $t = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(html_entity_decode($t, ENT_QUOTES))));
    $saetze = preg_split('/(?<=[.!?])\s+/u', $t);
    usort($saetze, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($saetze as $s) if (mb_strlen($s) >= 30 && mb_strlen($s) <= 180) return $s;
    return mb_strimwidth($t, 0, 180, ' …');
}

/** Meistgeprosteter (sonst bester) Beitrag im Zeitraum: ['satz', 'name', 'titel', 'url', 'prost'] oder null. */
function sw_tav_web_zitat(int $von, int $bis): ?array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT c.comment_ID id, c.comment_post_ID pid, c.comment_content t,
        (SELECT COUNT(*) FROM {$wpdb->commentmeta} m WHERE m.comment_id = c.comment_ID AND m.meta_key = 'sw_tav_prost') prost
        FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.comment_approved = '1' AND c.comment_date_gmt BETWEEN %s AND %s
          AND CHAR_LENGTH(c.comment_content) BETWEEN 40 AND 900 AND p.post_title NOT LIKE 'e2e:%%'",
        gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)));
    if (!$rows) return null;
    foreach ($rows as $r) $r->s = 3 * (int) $r->prost + (crc32((string) $r->id) % 100) / 100 + (preg_match('/[!?]/u', $r->t) ? 0.5 : 0);
    usort($rows, fn($a, $b) => $b->s <=> $a->s);
    $c = get_comment((int) $rows[0]->id);
    return ['satz' => sw_tav_web_satz($c->comment_content), 'name' => sw_tav_comment_author($c), 'titel' => get_the_title((int) $c->comment_post_ID),
        'url' => sw_tav_url((int) $c->comment_post_ID) . '#antwort-' . (int) $c->comment_ID, 'prost' => (int) $rows[0]->prost];
}

/** Klatsch fürs Build: das Thema mit den meisten Antworten im Zeitraum (mindestens 3). Gibt [kern, besonderes, namen, wert, key] oder null. */
function sw_tav_web_klatsch(int $von, int $bis): ?array {
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare("SELECT c.comment_post_ID pid, COUNT(*) n, COUNT(DISTINCT COALESCE(NULLIF(m.meta_value, ''), CONCAT('u', c.user_id))) leute
        FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'sw_tav_bot'
        WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.comment_approved = '1' AND c.comment_date_gmt BETWEEN %s AND %s
          AND p.post_title NOT LIKE 'e2e:%%' GROUP BY c.comment_post_ID ORDER BY n DESC LIMIT 1", gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)));
    if (!$r || (int) $r->n < 3) return null;
    $pid = (int) $r->pid;
    $z = sw_tav_web_zitat($von, $bis);
    $namen = [];
    foreach (get_comments(['post_id' => $pid, 'status' => 'approve', 'number' => 30]) as $c) if (get_comment_meta($c->comment_ID, 'sw_tav_bot', true) !== '') $namen[] = sw_tav_comment_author($c);
    return ['key' => 'taverne:' . $pid . ':' . wp_date('Y-m-d', $bis), 'wert' => 3 + min(4, (int) $r->n / 3),
        'kern' => 'Am Stammtisch der Taverne (dem Forum auf der Website) reden ' . (int) $r->leute . ' Gäste über „' . get_the_title($pid) . '“ – ' . (int) $r->n . ' Antworten an einem Tag.',
        'besonderes' => array_filter([$z && $z['titel'] === get_the_title($pid) ? $z['name'] . ' meinte: „' . $z['satz'] . '“' : '']),
        'namen' => array_slice(array_values(array_unique($namen)), 0, 2)];
}

/**
 * Wochenrückblick der Taverne für die Sonntagszeitung (SW-118): die drei Stammtischthemen mit den meisten Antworten,
 * je Thema Gäste und die zwei eifrigsten Redner, dazu der meistgeprostete Satz. Leer, wenn es keine Antworten gab.
 */
function sw_tav_web_woche(int $von, int $bis): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT c.comment_post_ID pid, COUNT(*) n, COUNT(DISTINCT COALESCE(NULLIF(m.meta_value, ''), CONCAT('u', c.user_id))) leute
        FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'sw_tav_bot'
        WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.comment_approved = '1' AND c.comment_date_gmt BETWEEN %s AND %s
          AND p.post_title NOT LIKE 'e2e:%%' GROUP BY c.comment_post_ID ORDER BY n DESC LIMIT 3", gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)));
    if (!$rows) return [];
    $themen = [];
    foreach ($rows as $r) {
        $pid = (int) $r->pid;
        $wer = [];
        foreach (get_comments(['post_id' => $pid, 'status' => 'approve', 'number' => 200, 'date_query' => [['after' => gmdate('Y-m-d H:i:s', $von), 'column' => 'comment_date_gmt']]]) as $c) {
            // nur Bewohner (Bot-Spieler) und gewählte Helden – nie Website-Benutzernamen
            $a = (string) get_comment_meta($c->comment_ID, 'sw_tav_bot', true) ?: (string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true);
            if ($a !== '') $wer[$a] = ($wer[$a] ?? 0) + 1;
        }
        arsort($wer);
        $themen[] = ['titel' => get_the_title($pid), 'antworten' => (int) $r->n, 'gaeste' => (int) $r->leute, 'eifrigste' => array_slice(array_keys($wer), 0, 2), 'url' => sw_tav_url($pid)];
    }
    $antworten = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        WHERE p.post_type = 'sw_taverne' AND c.comment_approved = '1' AND c.comment_date_gmt BETWEEN %s AND %s", gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)));
    return ['themen' => $themen, 'antworten_woche' => $antworten, 'zitat' => sw_tav_web_zitat($von, $bis)];
}

// ---------------------------------------------------------------- Belauscht, Discord
/** Rohzeilen für Belauscht: Sätze der Bot-Spieler aus der Taverne (letzte 24 Stunden). */
function sw_tav_web_belauscht(): array {
    global $wpdb;
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT c.comment_ID id, c.comment_date_gmt ts, c.comment_content t, m.meta_value guid FROM {$wpdb->comments} c
        JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'sw_tav_bot_guid'
        WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.comment_approved = '1' AND c.comment_date_gmt > %s AND p.post_title NOT LIKE 'e2e:%%'
        ORDER BY c.comment_ID DESC LIMIT 10", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS))) as $r) {
        $ch = function_exists('sw_sp_rows') ? (sw_sp_rows('SELECT name, class, race, level FROM acore_characters.characters WHERE guid = ' . (int) $r->guid)[0] ?? null) : null;
        if (!$ch) continue;
        $out[] = ['id' => 't' . $r->id, 'ts' => (int) strtotime($r->ts . ' UTC'), 'ch' => ['Taverne', 'taverne'], 't' => $r->t] + $ch;
    }
    return $out;
}

/** Discord: neue Themen seit dem letzten Lauf (Merker $marks['tav'] = höchste Themen-ID). */
function sw_tav_web_discord(array &$marks, bool $first): array {
    global $wpdb;
    $max = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_status = 'publish'");
    if ($first || !isset($marks['tav'])) { $marks['tav'] = $max; return []; }
    $out = [];
    $neu = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_status = 'publish' AND ID > %d
        ORDER BY ID LIMIT 5", (int) $marks['tav'])));
    foreach (array_map('get_post', $neu) as $p) {
        if ($p->ID <= (int) $marks['tav'] || str_starts_with($p->post_title, 'e2e:')) continue;
        $marks['tav'] = max((int) $marks['tav'], $p->ID);
        $forum = function_exists('sw_tav_forum') ? (sw_tav_foren()[sw_tav_forum($p)][0] ?? '') : '';
        $out[] = ['title' => '🍺 ' . html_entity_decode($p->post_title, ENT_QUOTES, 'UTF-8'), 'color' => 0xE2B04A, 'url' => sw_tav_url($p->ID),
            'description' => mb_strimwidth(trim(html_entity_decode(wp_strip_all_tags($p->post_content), ENT_QUOTES, 'UTF-8')), 0, 280, ' …') . "\n\n[Mitreden →](" . sw_tav_url($p->ID) . ')',
            'author' => ['name' => 'Taverne' . ($forum !== '' ? ' · ' . $forum : '') . ' · ' . sw_tav_post_author($p)], 'footer' => function_exists('sw_dc_footer') ? sw_dc_footer() : []];
    }
    $marks['tav'] = max((int) $marks['tav'], $max);
    return $out;
}

// ---------------------------------------------------------------- Charakterseite
add_filter('sw_charakter_nach_werten', function ($html, $p) {
    if (!function_exists('sw_sw_on') || !sw_sw_on('taverne') || empty($p['guid'])) return $html;
    global $wpdb;
    $g = (int) $p['guid'];
    // Bot: was sein Spieler schreibt (unter dem Main); echter Charakter: was als Held geschrieben wurde
    $sid = !empty($p['bot']) && function_exists('sw_tav_sp_von_guid') ? sw_tav_sp_von_guid($g) : 0;
    $where = $sid ? $wpdb->prepare("(m.meta_key = 'sw_tav_spieler' AND m.meta_value = %d)", $sid) : $wpdb->prepare("(m.meta_key = 'sw_tav_held' AND m.meta_value = %d)", $g);
    $ids = $wpdb->get_col("SELECT c.comment_ID FROM {$wpdb->comments} c JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        WHERE $where AND c.comment_approved = '1' AND p.post_status = 'publish' AND p.post_title NOT LIKE 'e2e:%' ORDER BY c.comment_ID DESC LIMIT 3");
    if (!$ids) return $html;
    $main = $sid ? get_comment_meta((int) $ids[0], 'sw_tav_bot', true) : '';
    $h = '<section class="sw-tav-char"><h2>Zuletzt in der Taverne gesagt</h2>'
        . ($sid && $main !== '' && $main !== $p['name'] ? '<p class="sw-muted">Sein Spieler schreibt dort unter dem Namen seines Mains ' . esc_html($main) . '.</p>' : '') . '<ul>';
    foreach ($ids as $id) {
        $c = get_comment((int) $id);
        $h .= '<li><q>' . (function_exists('sw_tav_emojis') ? sw_tav_emojis(esc_html(sw_tav_web_satz($c->comment_content))) : esc_html(sw_tav_web_satz($c->comment_content))) . '</q> '
            . '<span class="sw-muted">– im Thema <a href="' . esc_url(sw_tav_url((int) $c->comment_post_ID) . '#antwort-' . (int) $c->comment_ID) . '">„' . esc_html(get_the_title((int) $c->comment_post_ID))
            . '“</a>, ' . esc_html(sw_tav_when((int) strtotime($c->comment_date_gmt . ' UTC'))) . '</span></li>';
    }
    return $html . $h . '</ul></section>';
}, 20, 2);

// ---------------------------------------------------------------- Suche
/** Suchbereich „Taverne“: Themen und Antworten (nur Veröffentlichtes), für features/suche.php. */
function sw_su_g_taverne(array $o, array $terms, int $lim, int $off): array {
    global $wpdb;
    $q = function_exists('sw_su_plain') ? sw_su_plain($o['q']) : trim((string) $o['q']);
    if (mb_strlen($q) < 2) return [];
    $like = '%' . $wpdb->esc_like($q) . '%';
    $zeit = !empty($o['zeit']) ? $wpdb->prepare(' AND d > %s', gmdate('Y-m-d H:i:s', time() - (int) $o['zeit'] * DAY_IN_SECONDS)) : '';
    $sql = $wpdb->prepare("SELECT * FROM (
        SELECT p.ID pid, 0 cid, p.post_title titel, p.post_content t, p.post_date_gmt d, IF(p.post_title LIKE %s, 2, 1) r FROM {$wpdb->posts} p
         WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND (p.post_title LIKE %s OR p.post_content LIKE %s)
        UNION ALL
        SELECT p.ID, c.comment_ID, p.post_title, c.comment_content, c.comment_date_gmt, 0 FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
         WHERE p.post_type = 'sw_taverne' AND p.post_status = 'publish' AND c.comment_approved = '1' AND c.comment_content LIKE %s) x
        WHERE titel NOT LIKE 'e2e:%%'", $like, $like, $like, $like) . $zeit
        . ($o['sort'] === 'neu' ? ' ORDER BY d DESC' : ($o['sort'] === 'name' ? ' ORDER BY titel ASC' : ' ORDER BY r DESC, d DESC')) . $wpdb->prepare(' LIMIT %d OFFSET %d', $lim, $off);
    $out = [];
    foreach ($wpdb->get_results($sql) as $r) {
        $wer = $r->cid ? sw_tav_comment_author(get_comment((int) $r->cid)) : sw_tav_post_author(get_post((int) $r->pid));
        $out[] = ['title' => ($r->cid ? 'Antwort von ' . $wer . ' – ' : '') . $r->titel, 'url' => wp_make_link_relative(sw_tav_url((int) $r->pid) . ($r->cid ? '#antwort-' . (int) $r->cid : '')),
            'meta' => ($r->cid ? 'Antwort' : 'Thema von ' . $wer) . ' · ' . wp_date('j. F Y', (int) strtotime($r->d . ' UTC')),
            'icon' => function_exists('sw_su_icon') ? sw_su_icon('inv_drink_04') : '',
            'snippet' => $o['modus'] === 'schnell' || !function_exists('sw_su_snippet') ? '' : sw_su_snippet((string) $r->t, $q)];
    }
    return $out;
}
