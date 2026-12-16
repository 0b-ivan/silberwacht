<?php
/*
 * Funktion „belauscht“ – was die Bots gerade sagen ([sw_belauscht], REST sw/v1/belauscht, Auto-Aktualisierung alle 20 s).
 * Quellen: mod_pbc_history (KI-Begleiter: Sagen, Gruppe) und mod_ollama_chat_history (Antworten der Bots).
 * Beide Tabellen enthalten nur Gespräche, an denen ein Spieler beteiligt ist – darum zeigen wir ausschließlich die Zeilen der Bots,
 * nie Spielertext, kein Geflüster, und ersetzen Namen echter Spieler durch „ein Abenteurer“. Zeilen, bei denen ein Zuhörer
 * nicht mehr zuzuordnen ist (gelöschter Charakter), fallen weg.
 */
defined('ABSPATH') || exit;

const SW_BEL_LIMIT = 40;
const SW_BEL_CH = [1 => ['Sagen', 'sagen'], 2 => ['Gruppe', 'gruppe'], 51 => ['Gruppe', 'gruppe']];

function sw_bel_n(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}
function sw_bel_rows($db, string $sql): array {
    if (!$db) return [];
    if (function_exists('sw_lm_rows')) return sw_lm_rows($db, $sql);
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}
function sw_bel_fix(string $s): string {
    return function_exists('sw_lm_fix_text') ? sw_lm_fix_text($s) : $s;
}

/** Kleingeschriebene Namen echter Spieler (Charaktere auf Nicht-RNDBOT-Konten, Kontonamen, selbst genannte Namen). */
function sw_bel_player_names($db): array {
    $set = get_transient('sw_bel_pnames');
    if (is_array($set) && $set) return $set;
    $n = sw_bel_n();
    $set = [];
    $add = function ($x, int $min = 2) use (&$set) {
        $x = mb_strtolower(trim((string) $x));
        if (mb_strlen($x) >= $min) $set[$x] = 1;
    };
    foreach (sw_bel_rows($db, "SELECT c.name, c.deleteInfos_Name AS dn FROM {$n['char']}.characters c
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account LEFT JOIN {$n['auth']}.account d ON d.id = c.deleteInfos_Account
        WHERE NOT (UPPER(COALESCE(a.username, d.username, '')) LIKE 'RNDBOT%')") as $r) {
        $add($r['name']);
        $add($r['dn']);
    }
    foreach (sw_bel_rows($db, "SELECT username FROM {$n['auth']}.account WHERE UPPER(username) NOT LIKE 'RNDBOT%'") as $r) $add($r['username'], 4);
    $msgs = array_column(sw_bel_rows($db, "SELECT player_message AS t FROM {$n['char']}.mod_ollama_chat_history"), 't');
    foreach (sw_bel_rows($db, "SELECT h.message AS t FROM {$n['char']}.mod_pbc_history h LEFT JOIN {$n['char']}.characters c ON c.guid = h.author_guid
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account WHERE h.author_guid <> 0 AND NOT (UPPER(COALESCE(a.username, '')) LIKE 'RNDBOT%')") as $r) $msgs[] = $r['t'];
    foreach ($msgs as $t) {
        if (preg_match_all('/(?:ich\s+hei(?:ß|ss|s)e|mein\s+name\s+(?:ist|lautet)|nenn(?:t)?\s+mich)(?:\s+(?:übrigens|uebrigens|eigentlich|einfach|doch|ja|wirklich))*\s+(\p{L}{3,})/iu', sw_bel_fix((string) $t), $m)) {
            foreach ($m[1] as $x) if (!in_array(mb_strtolower($x), ['dich', 'euch', 'sie', 'ihn', 'ihr', 'dir', 'mich', 'uns', 'willkommen', 'nicht', 'auch', 'hier', 'jetzt', 'gerne', 'gern', 'bitte', 'herzlich', 'alle', 'den', 'die', 'der', 'das', 'ein', 'eine', 'einen', 'nur', 'mal', 'was', 'wie'], true)) $add($x, 3);
        }
    }
    if ($set) set_transient('sw_bel_pnames', $set, HOUR_IN_SECONDS);
    return $set;
}

function sw_bel_scrub(string $text, array $set): string {
    $out = (string) preg_replace_callback('/\p{L}[\p{L}\'’]*/u', function ($m) use ($set) {
        $w = mb_strtolower($m[0]);
        if (isset($set[$w])) return 'ein Abenteurer';
        if (preg_match('/^\p{Lu}/u', $m[0]) && preg_match('/^(.{2,}?)(?:\'s|’s|s|es)$/u', $w, $mm) && isset($set[$mm[1]])) return 'ein Abenteurer';
        return $m[0];
    }, $text);
    return (string) preg_replace('/(^|[.!?…:*]\s+|^\s*["„*]\s*)ein Abenteurer/u', '$1Ein Abenteurer', $out);
}

function sw_bel_bot_url(string $name): string {
    if (function_exists('sw_sw_on') && sw_sw_on('steckbriefe')) return add_query_arg('bot', rawurlencode($name), home_url('/steckbriefe/'));
    return home_url('/charakter/' . rawurlencode($name) . '/');
}

/** Neueste Bot-Zeilen (bereinigt), 15 s zwischengespeichert. */
function sw_bel_items(): array {
    $c = get_transient('sw_bel_items');
    if (is_array($c)) return $c;
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return [];
    $n = sw_bel_n();
    $set = sw_bel_player_names($db);
    $bot = "UPPER(a.username) LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL";
    $raw = [];
    foreach (sw_bel_rows($db, "SELECT h.id, h.timestamp AS ts, h.type, h.message AS t, c.name, c.class, c.race, c.level
        FROM {$n['char']}.mod_pbc_history h JOIN {$n['char']}.characters c ON c.guid = h.author_guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE h.type IN (1, 2, 51) AND $bot
          AND NOT EXISTS (SELECT 1 FROM {$n['char']}.mod_pbc_history_owners o LEFT JOIN {$n['char']}.characters oc ON oc.guid = o.guid
                          WHERE o.history_id = h.id AND oc.guid IS NULL)
        ORDER BY h.id DESC LIMIT 150") as $r) {
        $raw[] = ['id' => 'p' . $r['id'], 'ts' => strtotime($r['ts'] . ' UTC'), 'ch' => SW_BEL_CH[(int) $r['type']] ?? ['Gruppe', 'gruppe']] + $r;
    }
    foreach (sw_bel_rows($db, "SELECT h.id, h.timestamp AS ts, h.bot_reply AS t, c.name, c.class, c.race, c.level
        FROM {$n['char']}.mod_ollama_chat_history h JOIN {$n['char']}.characters c ON c.guid = h.bot_guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE $bot ORDER BY h.id DESC LIMIT 40") as $r) {
        $raw[] = ['id' => 'o' . $r['id'], 'ts' => strtotime($r['ts'] . ' UTC'), 'ch' => ['Gespräch', 'gespraech']] + $r;
    }
    mysqli_close($db);
    // SW-74: Sätze der Bot-Spieler aus der Taverne (features/taverne-web.php)
    if (function_exists('sw_tav_web_belauscht') && function_exists('sw_sw_on') && sw_sw_on('taverne')) $raw = array_merge($raw, sw_tav_web_belauscht());
    usort($raw, fn($a, $b) => $b['ts'] <=> $a['ts'] ?: strcmp($b['id'], $a['id']));
    $out = [];
    $seen = [];
    foreach ($raw as $r) {
        $t = trim(preg_replace('/\s+/u', ' ', sw_bel_fix((string) $r['t'])));
        // nur richtige Sätze, keine Befehlswörter oder Wiederholungen
        if (mb_strlen($t) < 14 || !preg_match('/\s/u', $t) || isset($seen[$t])) continue;
        $seen[$t] = 1;
        $t = sw_bel_scrub($t, $set);
        $out[] = ['id' => $r['id'], 'ts' => (int) $r['ts'], 'name' => $r['name'], 'class' => (int) $r['class'], 'race' => (int) $r['race'],
            'level' => (int) $r['level'], 'ch' => $r['ch'][0], 'chc' => $r['ch'][1], 'text' => mb_strimwidth($t, 0, 700, ' …')];
        if (count($out) >= SW_BEL_LIMIT) break;
    }
    set_transient('sw_bel_items', $out, 15);
    return $out;
}

function sw_bel_item_html(array $i): string {
    $color = defined('SW_P_CLASS') ? (SW_P_CLASS[$i['class']][1] ?? '#ccc') : '#ccc';
    $meta = 'Stufe ' . $i['level'] . ' ' . (defined('SW_P_RACE') ? (SW_P_RACE[$i['race']] ?? '') : '') . ' ' . (defined('SW_P_CLASS') ? (SW_P_CLASS[$i['class']][0] ?? '') : '');
    $text = esc_html($i['text']);
    $text = (string) preg_replace('/\*([^*]{1,300})\*/u', '<em>*$1*</em>', $text);
    return '<li class="sw-bel-item" data-id="' . esc_attr($i['id']) . '"><div class="sw-bel-meta">'
        . '<a href="' . esc_url(sw_bel_bot_url($i['name'])) . '" style="color:' . esc_attr($color) . '">' . esc_html($i['name']) . '</a>'
        . '<span class="sw-muted">' . esc_html(trim($meta)) . '</span><span class="sw-bel-ch is-' . esc_attr($i['chc']) . '">' . esc_html($i['ch']) . '</span>'
        . '<time class="sw-bel-time" datetime="' . esc_attr(gmdate('c', $i['ts'])) . '" data-ts="' . (int) $i['ts'] . '">' . esc_html(wp_date('j. M, H:i', $i['ts'])) . '</time>'
        . '</div><p class="sw-bel-text">' . $text . '</p></li>';
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/belauscht', [
        'methods' => 'GET',
        'permission_callback' => fn() => function_exists('sw_sw_on') && sw_sw_on('belauscht'),
        'callback' => function () {
            $items = sw_bel_items();
            $r = new WP_REST_Response(['now' => time(), 'items' => array_map(fn($i) => ['id' => $i['id'], 'ts' => $i['ts'], 'html' => sw_bel_item_html($i)], $items)]);
            $r->header('Cache-Control', 'no-store');
            return $r;
        },
    ]);
});

add_shortcode('sw_belauscht', function () {
    if (function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-bots', sw_sw_asset('bots.css'), [], null);
        wp_enqueue_script('sw-bots', sw_sw_asset('bots.js'), [], null, true);
    }
    $items = sw_bel_items();
    $h = '<div class="sw-bel" data-rest="' . esc_url(rest_url('sw/v1/belauscht')) . '" data-nonce="' . esc_attr(is_user_logged_in() ? wp_create_nonce('wp_rest') : '') . '" data-interval="20000">';
    $h .= '<p class="sw-lead">Wenn die Bots unterwegs plaudern, laut vor sich hin reden oder sich in der Gruppe necken, hörst du hier mit. Das Neueste steht oben.</p>';
    $h .= '<p class="sw-muted">Was Spieler sagen, bleibt privat: Du liest nur die Bots. Wird ein Spieler angesprochen, steht dort „ein Abenteurer“. Geflüstertes bleibt geheim.</p>';
    $h .= '<div class="sw-bel-bar"><span class="sw-bel-live" role="status">Live – neue Zeilen alle 20 Sekunden</span>'
        . ($items ? '<span class="sw-muted">' . number_format_i18n(count($items)) . ' Zeilen</span>' : '') . '</div>';
    if (!$items) return $h . sw_leer('belauscht') . '</div>';   // SW-725
    $h .= '<ol class="sw-bel-list">' . implode('', array_map('sw_bel_item_html', $items)) . '</ol></div>';
    return $h;
});
