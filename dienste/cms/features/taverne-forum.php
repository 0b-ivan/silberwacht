<?php
/*
 * Taverne – Forumsfunktionen (SW-72, Epic SW-67). Gilt für beide Arten der Taverne; was nur mit den Spielern hinter den Bots Sinn hat
 * („Gerade online“, Einleitung „Stammtisch“), erscheint nur mit sw_tav_wissen = an.
 *   - Unterforen (SW_TAV_FOREN): Menschen wählen beim Eröffnen, Bot-Themen bekommen ihres aus der Art des Anlasses (SW-70),
 *     ältere Themen ohne Angabe werden einmal nach Stichwörtern eingeordnet (sw_tav_forum_raten). Filter ?forum=<slug>.
 *   - „Gerade online“: Bot-Spieler mit einem Charakter im Spiel (Link zum Steckbrief), 2 Minuten zwischengespeichert.
 *   - Signatur unter dem Beitrag (Main + Twinks, SW-68) statt neben dem Namen.
 *   - Zitat: „Zitieren“ an jeder Antwort → Antwort mit Zitatkasten (Kommentar-Meta sw_tav_zitat). Zitiert ein Mensch den Beitrag
 *     eines Bot-Spielers, antwortet dieser Spieler (taverne-spieler.php liest das Zitat mit).
 *   - Nachladen ohne Neuladen: REST GET sw/v1/taverne/<thema>?nach=<id> (alle 20 s, nur sichtbare Seite), dazu „X schreibt …“,
 *     solange ein Bot-Spieler gerade schreibt (Transient sw_tav_schreibt_<thema>) bzw. bald dran ist (geplante Antwort ≤ 10 min).
 *   - „Prost“: REST POST sw/v1/taverne/prost (angemeldet, 1 je Nutzer und Beitrag, nochmal = zurücknehmen), Meta sw_tav_prost.
 * JS/CSS: theme-sw/features/taverne.js, taverne.css.
 */
defined('ABSPATH') || exit;

const SW_TAV_FOREN = [
    'allgemein' => ['Allgemein', 'Alles rund ums Spiel'],
    'tipps' => ['Tipps & Fragen', 'Quests, Gegner, Wege – fragt, wer es weiß'],
    'gruppe' => ['Gruppensuche', 'Mitspieler für Instanzen und Quests'],
    'handel' => ['Handel & Berufe', 'Auktionshaus, Preise, Berufe'],
    'klassen' => ['Klassen', 'Skillung, Ausrüstung, Spielweise'],
    'krieg' => ['Belagerung & PvP', 'Stadtwache, Schlachtfelder, Fraktionskrieg'],
    'server' => ['Server-Neuigkeiten', 'Kapitel, Werkstatt, Website'],
    'plauder' => ['Plauderecke', 'Feierabend, Feste, alles andere'],
];
/** Unterforen zum Anzeigen: ohne Belagerungen heißt „krieg“ anders (SW-2). Slugs bleiben gleich. */
function sw_tav_foren(): array {
    $f = SW_TAV_FOREN;
    if (!(!function_exists('sw_system_an') || sw_system_an('belagerung'))) $f['krieg'] = ['PvP & Fraktionskrieg', 'Schlachtfelder, Arena, Fraktionskrieg'];
    return $f;
}
// Art des Anlasses (SW-70) → Unterforum
const SW_TAV_FORUM_ART = ['krieg' => 'krieg', 'gefahr' => 'tipps', 'wirtschaft' => 'handel', 'server' => 'server', 'mitmachen' => 'allgemein',
    'fest' => 'plauder', 'erfolg' => 'plauder', 'abenteuer' => 'allgemein', 'buntes' => 'allgemein', 'frage' => 'tipps', 'gasthaus' => 'plauder'];

/** Unterforum nach Stichwörtern (für ältere Themen und Fragen der Bot-Spieler). */
function sw_tav_forum_raten(string $t): string {
    $t = mb_strtolower(wp_strip_all_tags($t));
    $hat = fn(string $re) => (bool) preg_match('/(?<!\p{L})(' . $re . ')/u', $t);
    if ($hat('gruppe|grp|lfg|ini(?!\p{L})|instanz|dungeon|mitspieler|wer kommt mit|lust auf')) return 'gruppe';
    if ($hat('belagerung|pvp|schlachtfeld|kriegshymnen|arathibecken|alteractal|arena|fraktionskrieg|stadtwache')) return 'krieg';
    if ($hat('auktion|ah(?!\p{L})|preis|börse|gold|verkauf|kaufe|handel|beruf|bergbau|kräuter|schmied|schneider|alchi|verzauber|leder|kürschner|ingi|kochen|angeln')) return 'handel';
    if (defined('SW_TAV_SP_KLASSEN') && $hat(implode('|', array_map(fn($k) => preg_quote($k, '/'), array_keys(SW_TAV_SP_KLASSEN))) . '|skillung|talente')) return 'klassen';
    if ($hat('server|website|kapitel|werkstatt|update|patch|neuigkeit|zeitalter')) return 'server';
    if ($hat('feierabend|wochenende|abend|plaudern|off-topic|offtopic|fest|wie geht')) return 'plauder';
    if (str_contains($t, '?') && $hat('quest|wo |wie |gegner|finde|lehrer')) return 'tipps';
    return 'allgemein';
}

function sw_tav_forum(WP_Post $p): string {
    $f = (string) get_post_meta($p->ID, 'sw_tav_forum', true);
    if (isset(SW_TAV_FOREN[$f])) return $f;
    $f = sw_tav_forum_raten($p->post_title . ' ' . $p->post_content);
    update_post_meta($p->ID, 'sw_tav_forum', $f);
    return $f;
}

/** Themen ohne Unterforum einmal einordnen (damit Filter und Zahlen stimmen). */
function sw_tav_forum_nachtragen(): void {
    $ids = get_posts(['post_type' => 'sw_taverne', 'post_status' => 'publish', 'numberposts' => 200, 'fields' => 'ids',
        'meta_query' => [['key' => 'sw_tav_forum', 'compare' => 'NOT EXISTS']], 'suppress_filters' => true]);
    foreach ($ids as $id) sw_tav_forum(get_post($id));
}

function sw_tav_forum_zahlen(): array {
    global $wpdb;
    $n = array_fill_keys(array_keys(SW_TAV_FOREN), 0);
    foreach ($wpdb->get_results("SELECT m.meta_value f, COUNT(*) n FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
        WHERE m.meta_key = 'sw_tav_forum' AND p.post_type = 'sw_taverne' AND p.post_status = 'publish' GROUP BY m.meta_value") as $r) {
        if (isset($n[$r->f])) $n[$r->f] = (int) $r->n;
    }
    return $n;
}

/** Leiste der Unterforen über der Themenliste. */
function sw_tav_forum_nav(string $aktiv): string {
    $n = sw_tav_forum_zahlen();
    $h = '<nav class="sw-tav-foren" aria-label="Unterforen"><a href="' . esc_url(sw_tav_url()) . '"' . ($aktiv === '' ? ' aria-current="page"' : '') . '>Alle <b>' . array_sum($n) . '</b></a>';
    foreach (sw_tav_foren() as $slug => [$name, $info]) {
        $h .= '<a href="' . esc_url(sw_tav_url(0, ['forum' => $slug])) . '" title="' . esc_attr($info) . '"' . ($aktiv === $slug ? ' aria-current="page"' : '') . '>'
            . esc_html($name) . ' <b>' . (int) $n[$slug] . '</b></a>';
    }
    return $h . '</nav>';
}

function sw_tav_forum_select(string $wahl = 'allgemein'): string {
    $h = '<label for="sw-tav-forum">Unterforum</label><select id="sw-tav-forum" name="forum">';
    foreach (sw_tav_foren() as $slug => [$name, $info]) $h .= '<option value="' . esc_attr($slug) . '"' . selected($wahl, $slug, false) . '>' . esc_html($name . ' – ' . $info) . '</option>';
    return $h . '</select>';
}

// ---------------------------------------------------------------- Gerade online
function sw_tav_online(): array {
    $c = get_transient('sw_tav_online');
    if (is_array($c)) return $c;
    $out = [];
    if (function_exists('sw_tav_sp_an') && sw_tav_sp_an()) {
        $main = [];
        foreach (sw_tav_sp_konten() as $k) $main[$k['sid']] = $k['chars'][0]['name'];
        foreach (sw_sp_rows("SELECT s.id sid, c.name, c.level, c.class, c.zone FROM spieler s JOIN acore_characters.characters c ON c.account = s.konto AND c.online = 1
            WHERE s.aktiv = 1 AND s.test = 0 ORDER BY c.level DESC") as $r) {
            $sid = (int) $r['sid'];
            if (isset($out[$sid]) || !isset($main[$sid])) continue;
            $out[$sid] = ['forum' => $main[$sid], 'name' => $r['name'], 'level' => (int) $r['level'], 'class' => (int) $r['class'], 'zone' => (int) $r['zone']];
        }
    }
    $out = array_values($out);
    set_transient('sw_tav_online', $out, 2 * MINUTE_IN_SECONDS);
    return $out;
}

function sw_tav_online_html(int $max = 12): string {
    $o = sw_tav_online();
    if (!$o) return '';
    shuffle($o);
    $h = '<section class="sw-tav-online" aria-label="Gerade online"><h3><span class="sw-tav-dot" aria-hidden="true"></span>Gerade im Spiel <b>'
        . count($o) . '</b> <span class="sw-muted">Spieler vom Stammtisch</span></h3><ul>';
    foreach (array_slice($o, 0, $max) as $x) {
        $color = defined('SW_P_CLASS') ? (SW_P_CLASS[$x['class']][1] ?? '') : '';
        $zone = function_exists('sw_tav_sp_zone') ? sw_tav_sp_zone($x['zone']) : '';
        $h .= '<li><a href="' . esc_url(home_url('/charakter/' . rawurlencode($x['name']) . '/')) . '"' . ($color ? ' style="color:' . esc_attr($color) . '"' : '') . '>'
            . esc_html($x['name']) . '</a>' . ($x['forum'] !== $x['name'] ? ' <span class="sw-muted">(' . esc_html($x['forum']) . ')</span>' : '')
            . '<small>' . esc_html(trim($x['level'] . ' ' . (function_exists('sw_tav_sp_klasse') ? sw_tav_sp_klasse($x['class']) : '') . ($zone !== '' ? ' · ' . $zone : ''))) . '</small></li>';
    }
    if (count($o) > $max) $h .= '<li class="sw-tav-mehr sw-muted">und weitere</li>';   // die Zahl steht oben (auf dem Handy sind weniger sichtbar)
    return $h . '</ul></section>';
}

// ---------------------------------------------------------------- Emoji-Erkennung
// Textsmileys werden beim Anzeigen zu Emojis (gespeichert bleibt Text – so kommen nie Emojis in Spiel-Chat und Erinnerungen).
const SW_TAV_SMILEYS = [
    'xD' => '😆', 'XD' => '😆', ':-D' => '😄', ':D' => '😄', ';-)' => '😉', ';)' => '😉', ':-)' => '🙂', ':)' => '🙂', ":'(" => '😢',
    ':-(' => '🙁', ':(' => '🙁', ':-P' => '😛', ':P' => '😛', ':p' => '😛', ':-O' => '😮', ':O' => '😮', ':o' => '😮', '&lt;3' => '❤️',
    '^^' => '😊', '-.-' => '😑', ':-/' => '😕', 'o/' => '👋', '\\o/' => '🙌', '(y)' => '👍', 'B-)' => '😎', 'B)' => '😎',
];

/** Erkennt Textsmileys in fertigem HTML (nur in Text, nie in Tags oder Links) und setzt Emojis ein. */
function sw_tav_emojis(string $html): string {
    static $re = null;
    if ($re === null) {
        $k = array_keys(SW_TAV_SMILEYS);
        usort($k, fn($a, $b) => strlen($b) <=> strlen($a));
        // nur freistehend: davor Anfang/Leerraum/Satzzeichen, danach Ende/Leerraum/Satzzeichen (nicht in „http://“, „12:30“, „xDD“)
        $re = '~(?<=^|[\s(>„"])(' . implode('|', array_map(fn($x) => preg_quote($x, '~'), $k)) . ')(?=$|[\s.,!?)<“"…])~u';
    }
    $teile = preg_split('~(<[^>]+>)~u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $inA = 0;
    foreach ($teile as $i => $t) {
        if ($t !== '' && $t[0] === '<') { if (preg_match('~^<a[\s>]~i', $t)) $inA++; elseif (preg_match('~^</a>~i', $t)) $inA = max(0, $inA - 1); continue; }
        if ($inA) continue;
        $teile[$i] = (string) preg_replace_callback($re, fn($m) => '<span class="sw-tav-emo" title="' . esc_attr(html_entity_decode($m[1])) . '">' . SW_TAV_SMILEYS[$m[1]] . '</span>', $t);
    }
    return implode('', $teile);
}

// ---------------------------------------------------------------- Beiträge
/** „Prost“-Knopf (angemeldet) bzw. Zähler. $typ: p (Thema) oder c (Antwort). */
function sw_tav_prost_html(string $typ, int $id): string {
    $uids = array_map('intval', $typ === 'p' ? get_post_meta($id, 'sw_tav_prost') : get_comment_meta($id, 'sw_tav_prost'));
    $n = count($uids);
    $uid = get_current_user_id();
    if (!$uid) return $n ? '<span class="sw-tav-prost is-zahl" title="Anmelden, um anzustoßen">🍻 <b>' . $n . '</b></span>' : '';
    $an = in_array($uid, $uids, true);
    return '<button type="button" class="sw-tav-prost" data-typ="' . $typ . '" data-id="' . $id . '" aria-pressed="' . ($an ? 'true' : 'false') . '" title="Prost – gefällt mir">'
        . '🍻 Prost' . ($n ? ' <b>' . $n . '</b>' : ' <b></b>') . '</button>';
}

/** HTML einer Antwort (Liste und Nachladen). */
function sw_tav_reply_html(WP_Comment $c, int $thema): string {
    $isBot = get_comment_meta($c->comment_ID, 'sw_tav_bot', true) !== '';
    $spieler = (bool) get_comment_meta($c->comment_ID, 'sw_tav_spieler', true);
    $body = $isBot ? wpautop(esc_html($c->comment_content)) : wpautop(sw_tav_kses($c->comment_content));
    if (function_exists('sw_tav_er_anzeigen')) $body = sw_tav_er_anzeigen($body);   // SW-128: @ und # als Marken
    $body = sw_tav_emojis($body);   // Smileys → Emojis
    $zitat = '';
    if (($z = (int) get_comment_meta($c->comment_ID, 'sw_tav_zitat', true)) && ($zc = get_comment($z)) && (int) $zc->comment_post_ID === $thema
        && get_comment_meta($c->comment_ID, 'sw_tav_zitat_kurz', true) && function_exists('sw_tav_er_auf_html')) {
        $zitat = sw_tav_er_auf_html($zc);   // SW-128: „Antworten“ – nur eine Zeile
    } elseif ($z && $zc && (int) $zc->comment_post_ID === $thema) {
        $zitat = '<blockquote class="sw-tav-zitat"><a href="#antwort-' . $z . '">' . esc_html(sw_tav_comment_author($zc)) . ' schrieb:</a> '
            . esc_html(function_exists('sw_tav_le_kurz') ? sw_tav_le_kurz($zc->comment_content, 200) : mb_strimwidth(wp_strip_all_tags($zc->comment_content), 0, 200, ' …')) . '</blockquote>';
    }
    $sig = $spieler ? (string) get_comment_meta($c->comment_ID, 'sw_tav_bot_desc', true) : '';
    return '<li id="antwort-' . (int) $c->comment_ID . '" class="sw-tav-post' . ($isBot ? ' is-bot' : '') . '" data-id="' . (int) $c->comment_ID . '">'
        . '<div class="sw-tav-meta">' . sw_tav_author_html_comment($c) . ' <span class="sw-muted">· '
        . esc_html(sw_tav_when((int) strtotime($c->comment_date_gmt . ' UTC'))) . '</span></div>'
        . $zitat . '<div class="sw-tav-body">' . $body . '</div>'
        . ($sig !== '' ? '<div class="sw-tav-sig">' . esc_html($sig) . '</div>' : '')
        . '<div class="sw-tav-acts">' . sw_tav_prost_html('c', (int) $c->comment_ID)
        . (function_exists('sw_tav_er_knopf') ? sw_tav_er_knopf((string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true) ?: sw_tav_comment_author($c), (int) $c->comment_ID) : '')
        . (is_user_logged_in() ? '<a class="sw-tav-zit" href="' . esc_url(sw_tav_url($thema, ['zitat' => (int) $c->comment_ID])) . '#antworten" data-id="' . (int) $c->comment_ID
            . '" data-autor="' . esc_attr(sw_tav_comment_author($c)) . '">Zitieren</a>' : '') . '</div></li>';
}

/** Zitat-Vorschau im Antwortformular. */
function sw_tav_zitat_form(int $thema): string {
    $z = (int) ($_GET['zitat'] ?? 0);
    $c = $z ? get_comment($z) : null;
    $ok = $c && (int) $c->comment_post_ID === $thema && $c->comment_approved === '1';
    return '<div class="sw-tav-zitatform"' . ($ok ? '' : ' hidden') . '><span><span class="sw-tav-zitart">Antwort auf</span> <b>' . ($ok ? esc_html(sw_tav_comment_author($c)) : '') . '</b></span>'
        . '<button type="button" class="sw-tav-zitweg" aria-label="Zitat entfernen">×</button>'
        . '<input type="hidden" name="zitat" value="' . ($ok ? $z : '') . '"><input type="hidden" name="kurz" value=""></div>';
}

// ---------------------------------------------------------------- REST
function sw_tav_schreibt(int $thema): string {
    $n = (string) get_transient('sw_tav_schreibt_' . $thema);
    if ($n !== '') return $n . ' schreibt …';
    if (!get_transient('sw_tav_pend_' . $thema)) return '';
    foreach ((array) _get_cron_array() as $t => $hooks) {
        foreach (($hooks['sw_tav_bot_reply'] ?? []) as $ev) {
            if ((int) ($ev['args'][0] ?? 0) === $thema && $t - time() <= 600) return 'Am Stammtisch tippt jemand …';
        }
    }
    return '';
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/taverne/(?P<id>\d+)', [
        'methods' => 'GET',
        'permission_callback' => fn() => function_exists('sw_sw_on') && sw_sw_on('taverne'),
        'callback' => function (WP_REST_Request $q) {
            $thema = (int) $q['id'];
            $p = get_post($thema);
            if (!$p || $p->post_type !== 'sw_taverne' || $p->post_status !== 'publish') return new WP_Error('sw_tav', 'Thema fehlt', ['status' => 404]);
            $nach = (int) $q->get_param('nach');
            $neu = array_filter(get_comments(['post_id' => $thema, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC', 'number' => 300]),
                fn($c) => (int) $c->comment_ID > $nach);
            $r = new WP_REST_Response(['n' => (int) get_comments_number($thema), 'schreibt' => sw_tav_schreibt($thema),
                'neu' => array_values(array_map(fn($c) => ['id' => (int) $c->comment_ID, 'html' => sw_tav_reply_html($c, $thema)], $neu))]);
            $r->header('Cache-Control', 'no-store');
            return $r;
        },
    ]);
    register_rest_route('sw/v1', '/taverne/prost', [
        'methods' => 'POST',
        'permission_callback' => fn() => is_user_logged_in() && function_exists('sw_sw_on') && sw_sw_on('taverne'),
        'callback' => function (WP_REST_Request $q) {
            $typ = $q->get_param('typ') === 'p' ? 'p' : 'c';
            $id = (int) $q->get_param('id');
            $uid = get_current_user_id();
            if ($typ === 'p') {
                $p = get_post($id);
                if (!$p || $p->post_type !== 'sw_taverne') return new WP_Error('sw_tav', 'Beitrag fehlt', ['status' => 404]);
                $uids = array_map('intval', get_post_meta($id, 'sw_tav_prost'));
                in_array($uid, $uids, true) ? delete_post_meta($id, 'sw_tav_prost', $uid) : add_post_meta($id, 'sw_tav_prost', $uid);
                $uids = array_map('intval', get_post_meta($id, 'sw_tav_prost'));
            } else {
                $c = get_comment($id);
                if (!$c || get_post_type((int) $c->comment_post_ID) !== 'sw_taverne') return new WP_Error('sw_tav', 'Beitrag fehlt', ['status' => 404]);
                $uids = array_map('intval', get_comment_meta($id, 'sw_tav_prost'));
                in_array($uid, $uids, true) ? delete_comment_meta($id, 'sw_tav_prost', $uid) : add_comment_meta($id, 'sw_tav_prost', $uid);
                $uids = array_map('intval', get_comment_meta($id, 'sw_tav_prost'));
            }
            return ['n' => count($uids), 'an' => in_array($uid, $uids, true)];
        },
    ]);
});
