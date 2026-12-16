<?php
/**
 * SW-710 (Teil 2): Persönliche Benachrichtigungen als Direktnachricht vom Systemnutzer „Silberwacht“ im Schankraum.
 *
 * Quellen rufen do_action('sw_benachrichtigung', $wp_nutzer, $art, $daten):
 *   taverne_erwaehnung  features/taverne-erwaehnung.php (sw_tav_er_melden: @Name im Beitrag)
 *   taverne_antwort     ebenda (Antwort auf den eigenen Beitrag)
 *   taverne_thema       hier (comment_post: neue Antwort im eigenen Thema; je Thema höchstens alle 3 h, außer man war inzwischen dort)
 *   botpost             features/botpost.php (Bot hat auf einen Brief geantwortet, Brief liegt im Briefkasten)
 *   ticket              features/tickets.php (Spielleitung hat geantwortet oder das Ticket geschlossen; Aktion sw_tk_geaendert)
 *   wochenaufgabe       hier (stündlich: erledigte Aufgabe der Vorwoche noch nicht abgeholt, unter 48 h bis zum Verfall; einmal je Woche)
 *
 * Zugestellt wird nur an Spieler mit Schankraum-Konto (sie waren schon einmal dort); alles bleibt zusätzlich auf der Website.
 * Jede Art lässt sich in „Mein Silberwacht“ (Kachel „Schankraum-Benachrichtigungen“) abschalten (User-Meta sw_srn_aus).
 * Höchstens SW_SRN_TAG Nachrichten je Spieler und Tag. Senden sofort (eine Sitzung, höchstens 20 s), Rest per WP-Cron.
 *
 * Schalter: Option sw_srn_an (aus | an, Vorgabe aus) und Website-Schalter „schankraum“: an = alle, vorschau = nur Admins.
 */

if (!defined('ABSPATH')) exit;

const SW_SRN_ARTEN = [
    'taverne_erwaehnung' => 'Jemand erwähnt dich in der Taverne',
    'taverne_antwort'    => 'Antwort auf deinen Beitrag in der Taverne',
    'taverne_thema'      => 'Neue Antworten in deinem Taverne-Thema',
    'botpost'            => 'Ein Bot hat auf deinen Brief geantwortet',
    'ticket'             => 'Antwort der Spielleitung auf dein Ticket',
    'wochenaufgabe'      => 'Belohnung einer Wochenaufgabe verfällt bald',
];
const SW_SRN_TAG = 20;
const SW_SRN_THEMA_PAUSE = 3 * HOUR_IN_SECONDS;

/** Grundschalter (ohne Empfänger). */
function sw_srn_an(): bool {
    return get_option('sw_srn_an', 'aus') === 'an' && function_exists('sw_sw_state') && sw_sw_state('schankraum') !== 'aus'
        && function_exists('sw_srb_sitzung') && function_exists('sw_sr_zuordnung');
}

/** Bekommt dieser Spieler Benachrichtigungen dieser Art? */
function sw_srn_fuer(int $uid, string $art): bool {
    if (!$uid || !isset(SW_SRN_ARTEN[$art]) || !sw_srn_an() || !get_userdata($uid)) return false;
    if (sw_sw_state('schankraum') !== 'an' && !user_can($uid, 'manage_options')) return false;   // vorschau: nur Admins
    return empty(sw_srn_abgeschaltet($uid)[$art]);
}

function sw_srn_abgeschaltet(int $uid): array {
    $a = get_user_meta($uid, 'sw_srn_aus', true);
    return is_array($a) ? $a : [];
}

function sw_srn_log(string $msg): void {
    $log = (array) get_option('sw_srn_log', []);
    array_unshift($log, wp_date('j.n. H:i:s') . ' – ' . mb_substr($msg, 0, 300));
    update_option('sw_srn_log', array_slice($log, 0, 40), false);
}

/** Schon gemeldet? Merkt Schlüssel je Spieler 7 Tage (User-Meta sw_srn_gemeldet: schluessel => zeit). */
function sw_srn_gemeldet(int $uid, string $schluessel, int $pause = 0): bool {
    $g = get_user_meta($uid, 'sw_srn_gemeldet', true);
    $g = is_array($g) ? $g : [];
    if (isset($g[$schluessel]) && ($pause === 0 || time() - (int) $g[$schluessel] < $pause)) return true;
    $g[$schluessel] = time();
    $g = array_filter($g, fn($t) => time() - (int) $t < 7 * DAY_IN_SECONDS);
    update_user_meta($uid, 'sw_srn_gemeldet', $g);
    return false;
}

/** Text der Direktnachricht (Markdown) oder '' (nicht melden). */
function sw_srn_text(string $art, array $d): string {
    $thema = fn() => '„' . html_entity_decode(get_the_title((int) ($d['thema'] ?? 0)), ENT_QUOTES) . '“';
    $wer = trim((string) ($d['wer'] ?? '')) ?: 'Jemand';
    $link = fn(string $text, string $url) => '[' . $text . '](' . $url . ')';
    $beitrag = function () use ($d) {
        $c = (int) ($d['kommentar'] ?? 0);
        $u = function_exists('sw_tav_url') ? sw_tav_url((int) ($d['thema'] ?? 0)) : home_url('/taverne/');
        return $c ? $u . '#comment-' . $c : $u;
    };
    switch ($art) {
        case 'taverne_erwaehnung':
            return '🍺 **Taverne:** ' . $wer . ' hat dich im Thema ' . $thema() . ' erwähnt. ' . $link('Zum Beitrag →', $beitrag());
        case 'taverne_antwort':
            return '🍺 **Taverne:** ' . $wer . ' hat dir im Thema ' . $thema() . ' geantwortet. ' . $link('Zur Antwort →', $beitrag());
        case 'taverne_thema':
            return '🍺 **Taverne:** Neue Antwort von ' . $wer . ' in deinem Thema ' . $thema() . '. ' . $link('Ansehen →', $beitrag());
        case 'botpost':
            return '✉️ **Post:** ' . ($d['bot'] ?? 'Ein Bot') . ' hat auf deinen Brief geantwortet – die Antwort liegt im Briefkasten von '
                . ($d['char'] ?? 'deinem Charakter') . '. ' . $link('Postfach →', home_url('/postfach/'));
        case 'ticket':
            return '🛡️ **Ticket:** ' . ($d['geschlossen'] ? 'Die Spielleitung hat dein Ticket' . (!empty($d['char']) ? ' von ' . $d['char'] : '') . ' geschlossen.'
                : 'Die Spielleitung hat auf dein Ticket' . (!empty($d['char']) ? ' von ' . $d['char'] : '') . ' geantwortet – du siehst die Antwort im Spiel im Ticket-Fenster'
                    . (!empty($d['online']) ? '.' : ', sobald du dich einloggst.'));
        case 'wochenaufgabe':
            return '🏆 **Wochenaufgaben:** Du hast ' . ((int) $d['anzahl'] === 1 ? 'eine erledigte Aufgabe' : (int) $d['anzahl'] . ' erledigte Aufgaben')
                . ' aus KW ' . (int) $d['kw'] . ' noch nicht abgeholt. Die Belohnung verfällt ' . ($d['frist'] ?? 'bald') . '. '
                . $link('Jetzt abholen →', home_url('/wochenaufgaben/'));
    }
    return '';
}

/** Benachrichtigung annehmen: prüfen, einreihen, gleich senden. */
add_action('sw_benachrichtigung', function ($uid, $art, $d = []) {
    $uid = (int) $uid;
    $d = is_array($d) ? $d : [];
    if (!sw_srn_fuer($uid, (string) $art)) return;
    $schluessel = (string) ($d['schluessel'] ?? '');
    if ($schluessel !== '' && sw_srn_gemeldet($uid, $schluessel, (int) ($d['pause'] ?? 0))) return;
    $text = sw_srn_text((string) $art, $d);
    if ($text === '') return;
    $tag = 'sw_srn_tag_' . $uid . '_' . wp_date('Ymd');
    $n = (int) get_transient($tag);
    if ($n >= SW_SRN_TAG) return;
    set_transient($tag, $n + 1, DAY_IN_SECONDS);
    $w = (array) get_option('sw_srn_warte', []);
    $w[] = ['uid' => $uid, 'art' => (string) $art, 'text' => $text, 'zeit' => time()];
    update_option('sw_srn_warte', array_slice($w, -200), false);
    if (!get_transient('sw_srn_sendet')) do_action('sw_srn_senden');
    elseif (!wp_next_scheduled('sw_srn_senden')) wp_schedule_single_event(time() + 30, 'sw_srn_senden');
}, 10, 3);

/** Warteschlange abarbeiten: eine Sitzung als „Silberwacht“, je Spieler den DM-Kanal öffnen (gemerkt), höchstens 20 s. */
add_action('sw_srn_senden', function () {
    $w = (array) get_option('sw_srn_warte', []);
    if (!$w || get_transient('sw_srn_sendet')) return;
    if (!sw_srn_an()) { delete_option('sw_srn_warte'); return; }
    set_transient('sw_srn_sendet', 1, 40);
    $start = microtime(true);
    $t = '';
    try {
        if (!sw_srb_sitzung($t)) { sw_srn_log('Anmeldung des Systemnutzers fehlgeschlagen – warten'); return; }
        while ($w && microtime(true) - $start < 20) {
            $m = array_shift($w);
            update_option('sw_srn_warte', $w, false);
            if (time() - (int) $m['zeit'] > DAY_IN_SECONDS) continue;   // zu alt
            $uid = (int) $m['uid'];
            $chat = (string) (sw_sr_zuordnung([], [$uid])['nutzer'][$uid] ?? '');
            if (!preg_match('/^[0-9A-Z]{26}$/', $chat)) { sw_srn_log('Kein Schankraum-Konto: Website-Nutzer ' . $uid . ' (' . $m['art'] . ')'); continue; }
            $dm = (string) get_user_meta($uid, 'sw_srn_dm', true);
            if (!preg_match('/^[0-9A-Z]{26}$/', $dm)) {
                [$c, $k] = sw_sr_api('GET', '/users/' . $chat . '/dm', null, $t);
                $dm = $c === 200 && is_array($k) ? (string) ($k['_id'] ?? '') : '';
                if ($dm === '') { sw_srn_log('Kein DM-Kanal (HTTP ' . $c . '): Website-Nutzer ' . $uid); continue; }
                update_user_meta($uid, 'sw_srn_dm', $dm);
            }
            $erste = !get_user_meta($uid, 'sw_srn_hinweis', true);   // Hinweis aufs Abschalten nur unter der ersten Nachricht
            $text = $m['text'] . ($erste ? "\n\n*Ich melde mich hier, wenn es etwas Neues für dich gibt. Was genau, stellst du in [Mein Silberwacht]("
                . home_url('/mein-silberwacht/#sw-srn') . ') ein.*' : '');
            if (sw_srb_senden($t, $dm, ['content' => mb_substr($text, 0, 1900)])) {
                sw_srn_log('Gesendet an ' . $uid . ': ' . $m['art']);
                if ($erste) update_user_meta($uid, 'sw_srn_hinweis', time());
            } else {
                delete_user_meta($uid, 'sw_srn_dm');   // Kanal weg (Stunde null): nächstes Mal neu öffnen
                sw_srn_log('Senden fehlgeschlagen an ' . $uid . ': ' . $m['art']);
            }
        }
    } catch (Throwable $e) {
        sw_srn_log('Abgebrochen: ' . $e->getMessage());
    } finally {
        delete_transient('sw_srn_sendet');
        if ($t !== '') { try { sw_sr_api('POST', '/auth/session/logout', null, $t); } catch (Throwable $e) {} }
    }
    if (get_option('sw_srn_warte') && !wp_next_scheduled('sw_srn_senden')) wp_schedule_single_event(time() + 30, 'sw_srn_senden');
});

// ---------------------------------------------------------------- Quellen hier
// Neue Antwort im eigenen Taverne-Thema (Erwähnung/Antwort auf einen Beitrag meldet taverne-erwaehnung.php selbst)
add_action('comment_post', function ($cid, $ok) {
    if ((string) $ok !== '1' || !sw_srn_an()) return;
    $c = get_comment((int) $cid);
    $p = $c ? get_post((int) $c->comment_post_ID) : null;
    if (!$p || $p->post_type !== 'sw_taverne' || (int) $p->post_author === (int) $c->user_id || !(int) $p->post_author) return;
    $uid = (int) $p->post_author;
    if (sw_srn_gemeldet($uid, 'k:' . (int) $cid)) return;   // schon als Erwähnung/Antwort gemeldet
    $gesehen = get_user_meta($uid, 'sw_tav_gesehen', true);
    $gesehen = is_array($gesehen) ? (int) ($gesehen[$p->ID] ?? 0) : 0;
    $zuletzt = get_user_meta($uid, 'sw_srn_gemeldet', true);
    $zuletzt = is_array($zuletzt) ? (int) ($zuletzt['thema:' . $p->ID] ?? 0) : 0;
    if ($zuletzt && $gesehen < $zuletzt && time() - $zuletzt < SW_SRN_THEMA_PAUSE) return;   // noch nicht nachgesehen: nicht nachlegen
    $g = get_user_meta($uid, 'sw_srn_gemeldet', true);
    $g = is_array($g) ? $g : [];
    $g['thema:' . $p->ID] = time();
    update_user_meta($uid, 'sw_srn_gemeldet', $g);
    do_action('sw_benachrichtigung', $uid, 'taverne_thema', ['thema' => $p->ID, 'kommentar' => (int) $cid, 'wer' => (string) $c->comment_author]);
}, 20, 2);

// Ticket: Antwort verschickt oder geschlossen (tickets.php ruft sw_tk_geaendert mit der Zeile aus gm_ticket)
add_action('sw_tk_geaendert', function ($r, $aktion) {
    if (!in_array($aktion, ['senden', 'schliessen'], true) || !is_array($r) || !sw_srn_an()) return;
    $konto = (string) ($r['konto'] ?? '');
    $wp = $konto !== '' ? (get_user_by('login', strtolower($konto)) ?: get_user_by('login', $konto)) : null;
    if (!$wp) return;
    do_action('sw_benachrichtigung', (int) $wp->ID, 'ticket', ['geschlossen' => $aktion === 'schliessen', 'char' => (string) ($r['name'] ?? ''),
        'online' => (bool) ($r['online'] ?? false), 'schluessel' => 'ticket:' . (int) ($r['id'] ?? 0) . ':' . $aktion]);
}, 10, 2);

// Wochenaufgaben: stündlich, erledigt aber nicht abgeholt, weniger als 48 h bis zum Verfall – einmal je Woche und Spieler
add_filter('cron_schedules', fn($s) => $s + ['sw_srn_stunde' => ['interval' => HOUR_IN_SECONDS, 'display' => 'Stündlich (Schankraum-Post)']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_srn_wochenaufgaben')) wp_schedule_event(time() + 300, 'sw_srn_stunde', 'sw_srn_wochenaufgaben');
});
add_action('sw_srn_wochenaufgaben', 'sw_srn_wochenaufgaben');
function sw_srn_wochenaufgaben(): int {
    if (!sw_srn_an() || !function_exists('sw_wa_week') || !function_exists('sw_wa_done_rows') || !function_exists('sw_wa_frist_ts')) return 0;
    $key = (int) sw_wa_week(-1)['key'];
    $rest = sw_wa_frist_ts($key) - time();
    if ($rest <= 0 || $rest > 2 * DAY_IN_SECONDS) return 0;
    $n = 0;
    foreach (sw_wa_done_rows($key) as $uid => $rows) {
        $offen = 0;
        foreach ($rows as $nr => $row) if (!sw_wa_is_claimed((int) $uid, $key, (int) $nr, $row)) $offen++;
        if (!$offen || !sw_srn_fuer((int) $uid, 'wochenaufgabe')) continue;
        do_action('sw_benachrichtigung', (int) $uid, 'wochenaufgabe', ['anzahl' => $offen, 'kw' => $key % 100,
            'frist' => 'am ' . wp_date('l, j. F, H:i', sw_wa_frist_ts($key)) . ' Uhr', 'schluessel' => 'wa:' . $key]);
        $n++;
    }
    return $n;
}

// ---------------------------------------------------------------- Einstellungen in „Mein Silberwacht“
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-post', [
        'methods' => 'POST',
        'permission_callback' => fn() => is_user_logged_in(),   // mit REST-Nonce aus der Kachel
        'callback' => function (WP_REST_Request $req) {
            $uid = get_current_user_id();
            $art = (string) $req->get_param('art');
            if (!isset(SW_SRN_ARTEN[$art])) return new WP_REST_Response(['fehler' => 'Unbekannte Art'], 400);
            $aus = sw_srn_abgeschaltet($uid);
            if (rest_sanitize_boolean($req->get_param('an'))) unset($aus[$art]); else $aus[$art] = 1;
            $aus ? update_user_meta($uid, 'sw_srn_aus', $aus) : delete_user_meta($uid, 'sw_srn_aus');
            return new WP_REST_Response(['aus' => array_keys($aus)], 200);
        },
    ]);
});

add_action('init', function () {
    if (!function_exists('sw_wg_register')) return;
    sw_wg_register('schankraum-post', ['title' => 'Schankraum: Benachrichtigungen', 'render' => 'sw_srn_w_kachel', 'auth' => true,
        'group' => 'mein', 'size' => 4, 'sizes' => [4, 8], 'feature' => 'schankraum', 'cache' => 0, 'icon' => 'inv_letter_15',
        'desc' => 'Worüber dich „Silberwacht“ im Schankraum per Direktnachricht benachrichtigt, und ob andere sehen, dass du ihr Flüstern gelesen hast.']);
}, 20);

function sw_srn_w_kachel() {
    if (!sw_sw_on('schankraum')) return '';
    $uid = get_current_user_id();
    $aus = sw_srn_abgeschaltet($uid);
    // SW-763: Lesebestätigung („Gesehen“ beim Flüstern), gegenseitig
    $h = '<div id="sw-srn" data-url="' . esc_url(rest_url('sw/v1/schankraum-post')) . '" data-gesehen="' . esc_url(rest_url('sw/v1/schankraum-gesehen-einstellung'))
        . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"><label style="display:flex;gap:.5rem;align-items:center;padding:.2rem 0 .5rem">'
        . '<input type="checkbox" value="__gesehen"' . (get_user_meta($uid, 'sw_sr_gesehen_aus', true) ? '' : ' checked') . '> Lesebestätigung beim Flüstern'
        . ' <span class="sw-muted">(„Gesehen“ – aus heißt: du siehst es bei anderen auch nicht)</span></label>';
    if (get_option('sw_srn_an', 'aus') !== 'an') return $h . '</div>' . sw_srn_w_skript();
    $h .= '<p class="sw-muted">Darüber schreibt dir „Silberwacht“ im <a href="' . esc_url(home_url('/schankraum/')) . '">Schankraum</a> eine Direktnachricht'
        . ' – auf dem Handy auch als Benachrichtigung, wenn du sie dort erlaubst:</p><ul style="list-style:none;margin:0;padding:0">';
    foreach (SW_SRN_ARTEN as $k => $name) {
        $h .= '<li><label style="display:flex;gap:.5rem;align-items:center;padding:.2rem 0"><input type="checkbox" value="' . esc_attr($k) . '"'
            . (empty($aus[$k]) ? ' checked' : '') . '> ' . esc_html($name) . '</label></li>';
    }
    return $h . '</ul></div>' . sw_srn_w_skript();
}

function sw_srn_w_skript(): string {
    return '<script>(function(){var w=document.getElementById("sw-srn");if(!w)return;'
        . 'w.addEventListener("change",function(e){var b=e.target;if(b.type!=="checkbox")return;b.disabled=true;var g=b.value==="__gesehen";'
        . 'fetch(g?w.dataset.gesehen:w.dataset.url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":w.dataset.nonce},'
        . 'body:JSON.stringify(g?{an:b.checked}:{art:b.value,an:b.checked})}).then(function(r){if(!r.ok)b.checked=!b.checked;})'
        . '.catch(function(){b.checked=!b.checked;}).then(function(){b.disabled=false;});});})();</script>';
}
