<?php
/*
 * Funktion „dashboard“: „Mein Silberwacht“ (/mein-silberwacht/, [sw_dashboard]) – persönliche Startseite nach Anmeldung und Registrierung.
 *  - Widgets aus dem Widget-System (features/_widgets.php): persönliche (hier registriert) und alle öffentlichen.
 *  - Anpassen: Widgets hinzufügen/entfernen, Reihenfolge (Ziehen oder Pfeile), Breite. Gespeichert im User-Meta sw_dashboard
 *    über POST /wp-json/sw/v1/dashboard (Cookie + X-WP-Nonce). Ohne eigene Auswahl gilt eine Vorauswahl (sw_db_default()).
 *  - Nach dem Anmelden (login_redirect, nur ohne ausdrückliches Ziel) und nach der Registrierung (sw-register.php) landet man hier.
 *  - Gäste sehen Anmelden/Registrieren.
 */
defined('ABSPATH') || exit;

const SW_DB_META = 'sw_dashboard';
const SW_DB_PAGE = 'mein-silberwacht';
const SW_DB_MAX = 30;
const SW_DB_CLASS_ICON = [1 => 'classicon_warrior', 2 => 'classicon_paladin', 3 => 'classicon_hunter', 4 => 'classicon_rogue', 5 => 'classicon_priest',
    6 => 'classicon_deathknight', 7 => 'classicon_shaman', 8 => 'classicon_mage', 9 => 'classicon_warlock', 11 => 'classicon_druid'];

/** Adresse des Dashboards, solange es öffentlich an ist (sonst ''). */
function sw_db_url(): string {
    return function_exists('sw_sw_state') && sw_sw_state('dashboard') === 'an' ? home_url('/' . SW_DB_PAGE . '/') : '';
}

// ---------------------------------------------------------------- Daten des Angemeldeten
/** Eigene Charaktere (Spielkonto = Benutzername) mit Gebiet und Online-Stand; pro Aufruf einmal. */
function sw_db_my_chars(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $memo;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    $memo = sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.gender, c.level, c.online, c.zone, c.logout_time, g.name AS guild
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE UPPER(a.username) = UPPER('$u') AND c.deleteInfos_Account IS NULL ORDER BY c.online DESC, c.level DESC, c.name LIMIT 20");
    mysqli_close($db);
    return $memo;
}

// ---------------------------------------------------------------- Persönliche Widgets
/** Kurzer, verständlicher Text zu einer Ruhm-Buchung (nach Referenz, sonst der Buchungstext). */
const SW_DB_RUHM_REF = ['logging_in' => 'Tägliche Anmeldung', 'registration' => 'Willkommensbonus', 'sw_playtime' => 'Spielzeit', 'sw_spieltag' => 'Spieltag',
    'sw_stufe' => 'Stufenaufstieg', 'sw_erfolg' => 'Erfolg', 'sw_boss' => 'Boss besiegt', 'sw_selten' => 'Seltener Gegner', 'sw_belagerung' => 'Stadtbelagerung',
    'sw_werben' => 'Freund geworben', 'sw_kopfgeld' => 'Kopfgeld', 'sw_wochenaufgabe' => 'Wochenaufgabe', 'sw_wochenheld' => 'Wochenaufgaben-Bonus'];

function sw_db_ruhm_label(string $ref, string $entry): string {
    if (isset(SW_DB_RUHM_REF[$ref])) {
        if ($ref === 'sw_playtime' && preg_match('/^\d+ Stunden? Spielzeit/u', $entry, $m)) return $m[0];
        return SW_DB_RUHM_REF[$ref];
    }
    if (strpos($ref, 'sw_wache') === 0) return 'Wachdienst';
    if (strpos($ref, 'sw_tipp') === 0) return 'Tippspiel';
    if (strpos($ref, 'sw_raetsel') === 0) return 'Rätsel der Woche';
    if (strpos($ref, 'woocommerce') !== false || strpos($ref, 'buy') !== false) return 'Einkauf im Shop';
    $refs = function_exists('mycred_get_all_references') ? mycred_get_all_references() : [];
    return (string) ($refs[$ref] ?? sw_wg_cut(wp_strip_all_tags($entry), 40));
}

function sw_db_w_ruhm(): array {
    if (!function_exists('mycred') || !function_exists('mycred_get_users_balance')) return [];
    $uid = get_current_user_id();
    global $wpdb;
    $t = mycred()->log_table;
    $bal = (int) mycred_get_users_balance($uid);
    $week = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(creds), 0) FROM $t WHERE user_id = %d AND creds > 0 AND time >= %d", $uid, time() - 7 * DAY_IN_SECONDS));
    $log = $wpdb->get_results($wpdb->prepare("SELECT ref, creds, entry, time FROM $t WHERE user_id = %d ORDER BY time DESC, id DESC LIMIT 5", $uid));
    $h = '<div class="sw-db-bal"><img src="' . esc_url(sw_wg_icon_url(SW_WG_RUHM_ICON)) . '" alt="" width="48" height="48">'
        . '<p><strong>' . esc_html(number_format_i18n($bal)) . '</strong><span>Ruhm auf deinem Konto</span></p></div>'
        . '<p class="sw-db-week">' . ($week > 0 ? '<b>+' . esc_html(number_format_i18n($week)) . '</b> in den letzten 7 Tagen' : 'In den letzten 7 Tagen kam noch nichts dazu.') . '</p>';
    if ($log) {
        $h .= '<ul class="sw-db-log">';
        foreach ($log as $l) {
            $h .= '<li><b class="' . ($l->creds >= 0 ? 'is-plus' : 'is-minus') . '">' . ($l->creds >= 0 ? '+' : '−') . esc_html(number_format_i18n(abs((float) $l->creds))) . '</b>'
                . '<span>' . esc_html(sw_db_ruhm_label((string) $l->ref, (string) $l->entry)) . '</span><small>' . esc_html(date_i18n('j. M', (int) $l->time)) . '</small></li>';
        }
        $h .= '</ul>';
    }
    return ['html' => $h, 'more' => [['Ruhm ausgeben im Shop', home_url('/shop/')], ['Ruhm verdienen', home_url('/ruhm/')]]];
}

/** Symbol des Volks (WoW-Icon race_<volk>_<geschlecht>). */
function sw_db_race_icon(int $race, int $gender): string {
    $r = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'nightelf', 5 => 'scourge', 6 => 'tauren', 7 => 'gnome', 8 => 'troll', 10 => 'bloodelf', 11 => 'draenei'][$race] ?? '';
    return $r !== '' ? 'race_' . $r . '_' . ($gender === 1 ? 'female' : 'male') : 'inv_misc_questionmark';
}

function sw_db_w_chars(): array {
    $chars = sw_db_my_chars();
    if (!$chars) {
        $txt = 'Starte den Client, melde dich mit deinem Kontonamen an und erschaffe deinen ersten Helden.';
        return ['html' => (function_exists('sw_leer') ? sw_leer('held', ['klein' => true, 'text' => $txt]) : '<p>Auf deinem Spielkonto gibt es noch keinen Charakter. ' . $txt . '</p>') . sw_db_vorstellen_html(),
            'more' => [['So geht’s los', home_url('/spielen/')]]];
    }
    $max = max(1, (int) (sw_wg_phase()['max'] ?: 80));
    $h = '<ul class="sw-db-chars">';
    foreach (array_slice($chars, 0, 6) as $c) {
        $cls = (int) $c['class'];
        $col = defined('SW_P_CLASS') ? (SW_P_CLASS[$cls][1] ?? '#ccc') : '#ccc';
        $area = function_exists('sw_p_area') ? sw_p_area((int) $c['zone']) : '';
        $lvl = (int) $c['level'];
        $on = (int) $c['online'] === 1;
        $h .= '<li class="sw-db-ch' . ($on ? ' is-on' : '') . '" style="--cls:' . esc_attr($col) . '">'
            . '<span class="sw-db-ch-ico"><img src="' . esc_url(sw_wg_icon_url(sw_db_race_icon((int) $c['race'], (int) $c['gender']))) . '" alt="" width="52" height="52" loading="lazy">'
            . '<img class="sw-db-ch-cls" src="' . esc_url(sw_wg_icon_url(SW_DB_CLASS_ICON[$cls] ?? 'inv_misc_questionmark', 'medium')) . '" alt="" width="24" height="24" loading="lazy">'
            . ($on ? '<i class="sw-db-ch-dot" title="online"></i>' : '') . '</span>'
            . '<span class="sw-db-ch-txt"><a class="sw-db-char" href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $c['name']) . '/')) . '">' . esc_html($c['name']) . '</a>'
            . '<span class="sw-db-lvl">' . esc_html(trim((defined('SW_P_RACE') ? (SW_P_RACE[(int) $c['race']] ?? '') : '') . ' ' . (defined('SW_P_CLASS') ? (SW_P_CLASS[$cls][0] ?? '') : '')))
            . ($c['guild'] ? ' · &lt;' . esc_html($c['guild']) . '&gt;' : '') . '</span>'
            . '<span class="sw-db-xp" role="img" aria-label="Stufe ' . $lvl . ' von ' . $max . '"><i style="width:' . min(100, round(100 * $lvl / $max)) . '%"></i><b>Stufe ' . $lvl . '</b></span>'
            . '<span class="sw-db-where">' . ($on ? '<span class="sw-db-on">online</span>' : ((int) $c['logout_time'] > 0 ? 'zuletzt ' . esc_html(sw_wg_ago((int) $c['logout_time'])) : 'offline'))
            . ($area !== '' ? ' · ' . esc_html($area) : '') . '</span></span></li>';
    }
    $h .= '</ul>' . sw_db_vorstellen_html();
    $on = count(array_filter($chars, fn($c) => (int) $c['online'] === 1));
    return ['html' => $h, 'badge' => $on ? '<span class="sw-wg-state is-on"><i></i>' . $on . ' online</span>' : count($chars) . ' Charakter' . (count($chars) === 1 ? '' : 'e'),
        'more' => [['Alle Charaktere', home_url('/meine-charaktere/')]]];
}

/** Schalter „Im Azeroth-Build vorstellen“ (Rubrik „Neu in Azeroth“, sw-build.php). Gespeichert als Kontoname in der Option sw_build_nicht_vorstellen. */
function sw_db_vorstellen_html(): string {
    if (!defined('SW_BUILD_OHNE_VORSTELLUNG') || !is_user_logged_in()) return '';
    $konto = strtoupper((string) wp_get_current_user()->user_login);
    $aus = in_array($konto, array_map('strtoupper', (array) get_option(SW_BUILD_OHNE_VORSTELLUNG, [])), true);
    return '<form class="sw-db-vorstellen" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="sw_db_vorstellen"><input type="hidden" name="aus" value="' . ($aus ? '0' : '1') . '">'
        . wp_nonce_field('sw_db_vorstellen', '_wpnonce', true, false)
        . '<p><b>Zeitung:</b> ' . ($aus ? 'Der Azeroth-Build stellt deine neuen Charaktere <strong>nicht</strong> vor.'
            : 'Der Azeroth-Build stellt neue Spieler am Tag nach ihrem ersten Charakter kurz vor (Name, Volk, Klasse, Stufe, Gebiet).') . '</p>'
        . '<button type="submit" class="sw-db-btn is-quiet">' . ($aus ? 'Vorstellen wieder erlauben' : 'Mich nicht vorstellen') . '</button></form>';
}

add_action('admin_post_sw_db_vorstellen', function () {
    if (!is_user_logged_in() || !check_admin_referer('sw_db_vorstellen') || !defined('SW_BUILD_OHNE_VORSTELLUNG')) wp_die('Nicht erlaubt.', '', ['response' => 403]);
    $konto = strtoupper((string) wp_get_current_user()->user_login);
    $liste = array_values(array_diff(array_map('strtoupper', (array) get_option(SW_BUILD_OHNE_VORSTELLUNG, [])), [$konto]));
    if (!empty($_POST['aus']) && $_POST['aus'] === '1') $liste[] = $konto;
    update_option(SW_BUILD_OHNE_VORSTELLUNG, $liste, false);
    wp_safe_redirect(wp_get_referer() ?: (sw_db_url() ?: home_url('/')));
    exit;
});

function sw_db_w_wa(): array {
    if (!function_exists('sw_wa_week') || !function_exists('sw_wa_tasks')) return [];
    $uid = get_current_user_id();
    $w = sw_wa_week();
    $tasks = sw_wa_tasks($w);
    if (!$tasks) return [];
    $prog = get_option('sw_wa_prog');
    $mine = (is_array($prog) && (int) ($prog['woche'] ?? 0) === $w['key']) ? (array) ($prog['u'][$uid] ?? []) : [];
    $done = function_exists('sw_wa_done_rows') ? (sw_wa_done_rows($w['key'], $uid)[$uid] ?? []) : [];
    $an = sw_sw_state('wochenaufgaben') === 'an';
    $nDone = 0;
    $claim = 0;
    $h = '<ul class="sw-db-wa">';
    foreach ($tasks as $nr => $t) {
        $p = $mine[$nr] ?? ['n' => 0];
        $d = $done[$nr] ?? null;
        $ziel = max(1, (int) $t['ziel']);
        $ok = $d || (int) $p['n'] >= $ziel;
        $cur = $ok ? $ziel : min((int) $p['n'], $ziel);
        $st = $ok && function_exists('sw_wa_reward_state') ? sw_wa_reward_state($uid, $w['key'], $nr, $d, $an) : '';
        if ($ok) $nDone++;
        if ($st === 'abholbar') $claim += (int) ($d['ruhm'] ?? 0) ?: (int) $t['ruhm'];
        $state = $st === 'abholbar' ? '<a class="sw-db-claim" href="' . esc_url(home_url('/wochenaufgaben/#wa-' . $w['key'] . '-' . $nr)) . '">abholen</a>'
            : ($st === 'abgeholt' ? '<span class="sw-db-ok">✔</span>' : '<span class="sw-wg-muted">' . $cur . '/' . $ziel . '</span>');
        $h .= '<li class="' . ($ok ? 'is-done' : '') . '"><img src="' . esc_url(sw_wg_icon_url((string) ($t['icon'] ?? 'inv_misc_questionmark'), 'medium')) . '" alt="" width="28" height="28" loading="lazy">'
            . '<div><span class="sw-db-wa-t">' . esc_html($t['titel']) . ' <small>' . (int) $t['ruhm'] . ' Ruhm</small></span>'
            . '<span class="sw-wg-bar is-gold" role="progressbar" aria-valuemin="0" aria-valuemax="' . $ziel . '" aria-valuenow="' . $cur . '"><i style="width:' . round(100 * $cur / $ziel) . '%"></i></span></div>'
            . $state . '</li>';
    }
    $h .= '</ul>';
    if ($claim) $h .= '<p class="sw-db-note">+' . $claim . ' Ruhm warten aufs Abholen.</p>';
    $h .= '<p class="sw-wg-cap">Neue Aufgaben in ' . esc_html(human_time_diff(time(), (int) $w['bis'])) . '.</p>';
    return ['html' => $h, 'badge' => $nDone . ' von ' . count($tasks), 'more' => [['Zu den Wochenaufgaben', home_url('/wochenaufgaben/')]]];
}

function sw_db_w_bekannte(): array {
    if (!function_exists('sw_sb_db') || !function_exists('sw_sb_my_rels')) return [];
    $db = sw_sb_db();
    if (!$db) return [];
    $mine = sw_sb_my_chars($db);
    $rels = $mine ? sw_sb_my_rels($db) : [];
    mysqli_close($db);
    if (!$mine) return ['html' => '<p class="sw-wg-muted">Sobald du einen Charakter hast und mit Bots sprichst, merken sie sich dich – hier siehst du dann, wer dich kennt.</p>'];
    if (!$rels) return ['html' => '<p class="sw-wg-muted">Noch kennt dich kein Bot näher. Sprich mit ihnen – in der Gruppe, im Flüsterchat oder in der Taverne –, dann merken sie sich dich.</p>'];
    $prio = ['rivale' => 0, 'freund' => 1, 'bekannt' => 2];
    usort($rels, fn($a, $b) => ($prio[$a['kind']] ?? 3) <=> ($prio[$b['kind']] ?? 3) ?: ((int) $b['bot']['level'] <=> (int) $a['bot']['level']));
    $h = '<ul class="sw-db-rels">';
    foreach (array_slice($rels, 0, 6) as $r) {
        $b = $r['bot'];
        $h .= '<li><a href="' . esc_url(sw_sb_url((string) $b['name'])) . '">' . sw_sb_name_span($b) . '</a>'
            . '<span class="sw-db-rel is-' . esc_attr($r['kind']) . '">' . esc_html(SW_SB_REL_LABEL[$r['kind']] ?? $r['kind']) . '</span>'
            . '<small>kennt ' . esc_html($r['me']) . ' · Stufe ' . (int) $b['level'] . '</small></li>';
    }
    $h .= '</ul>';
    return ['html' => $h, 'badge' => count($rels) . ' Bot' . (count($rels) === 1 ? '' : 's'), 'more' => [['Beziehungsnetz von ' . $rels[0]['me'], home_url('/charakter/' . rawurlencode((string) $rels[0]['me']) . '/')]]];
}

function sw_db_w_start(): array {
    $u = wp_get_current_user();
    $chars = sw_db_my_chars();
    $pending = (bool) get_user_meta($u->ID, 'sw_game_account_pending', true);
    $dl = '';
    if (function_exists('sw_dl_targets')) {
        foreach (sw_dl_targets() as $k => [$label]) {
            if (function_exists('sw_dl_url') && sw_dl_url($k) !== '') $dl .= '<a class="sw-db-btn" href="' . esc_url(add_query_arg('sw_dl', $k, home_url('/'))) . '">' . esc_html($label) . '</a>';
        }
    }
    if ($dl === '') $dl = '<a href="' . esc_url(home_url('/client/')) . '">Zum Download →</a>';
    $steps = [
        [!$pending, 'Konto angelegt', $pending ? 'Dein Spielkonto wird beim nächsten Anmelden angelegt, sobald der Spielserver läuft.'
            : 'Dein Kontoname <code>' . esc_html($u->user_login) . '</code> und dein Passwort gelten auch im Spiel.'],
        [(bool) $chars, 'Client herunterladen', 'Der Silberwacht-Client lädt den Rest der Welt beim Spielen nach. <span class="sw-db-dl">' . $dl . '</span>'],
        [(bool) $chars, 'Starten & ersten Charakter erschaffen', 'Entpacken, starten, mit deinem Kontonamen anmelden – der Realm ist schon eingetragen.'],
    ];
    $h = '<ol class="sw-db-steps">';
    foreach ($steps as [$ok, $t, $x]) $h .= '<li class="' . ($ok ? 'is-done' : '') . '"><strong>' . esc_html($t) . '</strong><p>' . $x . '</p></li>';
    $h .= '</ol>';
    $more = [['Ausführliche Anleitung', home_url('/spielen/')]];
    if (function_exists('sw_sw_on') && sw_sw_on('wissen')) $more[] = ['Hilfe & Befehle', home_url('/wissen/')];
    return ['html' => $h, 'title' => $chars ? 'Client & Hilfe' : 'Erste Schritte', 'more' => $more];
}

function sw_db_w_begleiter(): array {
    if (!function_exists('sw_apps_pbc_key') || sw_apps_pbc_key() === '') return [];
    return ['html' => '<p>Deine KI-Begleiter haben ein Gedächtnis: In ihrer Web-Oberfläche siehst du, was sie über euch wissen, und bearbeitest ihre Charakterkarten.</p>'
        . '<p><a class="sw-db-btn" href="' . esc_url(home_url('/begleiter-login/')) . '">Begleiter öffnen</a></p>',
        'more' => function_exists('sw_sw_on') && sw_sw_on('wissen') ? [['Wie die KI-Gespräche funktionieren', home_url('/wissen/')]] : []];
}

sw_wg_register('start', ['title' => 'Erste Schritte', 'render' => 'sw_db_w_start', 'auth' => true, 'group' => 'mein', 'size' => 8, 'sizes' => [4, 8, 12],
    'url' => '/spielen/', 'icon' => 'spell_arcane_portalstormwind', 'desc' => 'Client herunterladen und ins Spiel – mit Häkchen, was schon geschafft ist.']);
sw_wg_register('meine-charaktere', ['title' => 'Meine Charaktere', 'render' => 'sw_db_w_chars', 'auth' => true, 'group' => 'mein', 'size' => 8, 'sizes' => [4, 8, 12],
    'url' => '/meine-charaktere/', 'icon' => 'achievement_character_human_female', 'desc' => 'Stufe, Gebiet und wer gerade online ist.']);
sw_wg_register('ruhm', ['title' => 'Dein Ruhm', 'render' => 'sw_db_w_ruhm', 'auth' => true, 'group' => 'mein', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/ruhm/', 'icon' => SW_WG_RUHM_ICON, 'desc' => 'Guthaben und letzte Buchungen.']);
sw_wg_register('meine-wochenaufgaben', ['title' => 'Deine Wochenaufgaben', 'render' => 'sw_db_w_wa', 'auth' => true, 'feature' => 'wochenaufgaben', 'group' => 'mein',
    'size' => 4, 'sizes' => [4, 8], 'url' => '/wochenaufgaben/', 'icon' => 'achievement_quests_completed_06', 'desc' => 'Dein Fortschritt diese Woche und was abzuholen ist.']);
sw_wg_register('bekannte', ['title' => 'Bots, die dich kennen', 'render' => 'sw_db_w_bekannte', 'auth' => true, 'feature' => 'steckbriefe', 'group' => 'mein',
    'size' => 4, 'sizes' => [4, 8], 'url' => '/steckbriefe/', 'icon' => 'spell_holy_prayerofspirit', 'desc' => 'Freunde, Rivalen und Bekannte deiner Charaktere.']);
sw_wg_register('begleiter', ['title' => 'KI-Begleiter', 'render' => 'sw_db_w_begleiter', 'auth' => true, 'group' => 'mein', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/begleiter-login/', 'icon' => 'spell_holy_divinespirit', 'desc' => 'Zur Web-Oberfläche deiner KI-Begleiter.']);

// ---------------------------------------------------------------- Baumeister (SW-595, Epic SW-592, docs/schalter.md)
// Baumeister testen Neuerungen, bevor alle sie bekommen (Schalter-Stufe „beta“). Anmelden und Abmelden selbst, hier.
// Tabellen acore_auth.sw_baumeister/sw_schalter legen Welt bzw. Verwaltung an; das CMS darf dort nur Zeilen schreiben.

/** Konto-ID des Angemeldeten, ob Baumeister, und Neuerungen auf „beta“. null = Tabellen noch nicht da. */
function sw_db_baumeister_stand(): ?array {
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return null;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    $konto = sw_lm_rows($db, "SELECT id FROM {$n['auth']}.account WHERE UPPER(username) = UPPER('$u')");
    $dabei = $konto ? @mysqli_query($db, "SELECT 1 FROM {$n['auth']}.sw_baumeister WHERE konto = " . (int) $konto[0]['id']) : false;
    if ($konto && $dabei === false) { mysqli_close($db); return null; }
    $neu = sw_lm_rows($db, "SELECT name, beschreibung, ticket FROM {$n['auth']}.sw_schalter WHERE stufe = 'beta' ORDER BY geaendert DESC");
    $anzahl = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['auth']}.sw_baumeister");
    mysqli_close($db);
    return ['konto' => $konto ? (int) $konto[0]['id'] : 0, 'dabei' => $dabei && mysqli_num_rows($dabei) > 0, 'neu' => $neu,
        'anzahl' => (int) ($anzahl[0]['n'] ?? 0)];
}

function sw_db_w_baumeister(): array {
    $s = sw_db_baumeister_stand();
    if ($s === null) return ['html' => '<p class="sw-wg-muted">Der Baumeister-Kreis öffnet bald – dann kannst du hier Neuerungen vor allen anderen ausprobieren.</p>'];
    if (!$s['konto']) return ['html' => '<p class="sw-wg-muted">Dein Spielkonto wird gerade angelegt. Danach kannst du hier Baumeister werden.</p>'];
    $h = '<p>' . ($s['dabei']
        ? '<strong>Du bist Baumeister.</strong> Neuerungen bekommst du, bevor sie für alle freigeschaltet werden. Was dir auffällt, meldest du im Spiel über „Fehler melden“ oder in der Taverne.'
        : 'Baumeister bauen an Silberwacht mit: Sie bekommen Neuerungen, bevor alle sie bekommen, und sagen uns, was hakt. Manches ist dann noch nicht fertig.') . '</p>';
    if ($s['dabei']) {
        if ($s['neu']) {
            $h .= '<p><b>Gerade für dich neu:</b></p><ul>';
            foreach ($s['neu'] as $r) $h .= '<li>' . esc_html((string) ($r['beschreibung'] !== '' ? $r['beschreibung'] : $r['name'])) . '</li>';
            $h .= '</ul>';
        } else {
            $h .= '<p class="sw-wg-muted">Gerade wird nichts erprobt – sobald es Neues gibt, siehst du es hier und beim Einloggen.</p>';
        }
    }
    $h .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="sw_db_baumeister"><input type="hidden" name="dabei" value="' . ($s['dabei'] ? '0' : '1') . '">'
        . wp_nonce_field('sw_db_baumeister', '_wpnonce', true, false)
        . '<button type="submit" class="sw-db-btn' . ($s['dabei'] ? ' is-quiet' : '') . '">' . ($s['dabei'] ? 'Kein Baumeister mehr sein' : 'Baumeister werden') . '</button></form>';
    return ['html' => $h, 'badge' => $s['anzahl'] . ' Baumeister'];
}

add_action('admin_post_sw_db_baumeister', function () {
    if (!is_user_logged_in() || !check_admin_referer('sw_db_baumeister')) wp_die('Nicht erlaubt.', '', ['response' => 403]);
    $s = sw_db_baumeister_stand();
    if ($s && $s['konto'] && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        if (($_POST['dabei'] ?? '') === '1') @mysqli_query($db, "INSERT IGNORE INTO {$n['auth']}.sw_baumeister (konto, von) VALUES ({$s['konto']}, 'Website')");
        else @mysqli_query($db, "DELETE FROM {$n['auth']}.sw_baumeister WHERE konto = {$s['konto']}");
        mysqli_close($db);
    }
    wp_safe_redirect(wp_get_referer() ?: (sw_db_url() ?: home_url('/')));
    exit;
});

sw_wg_register('baumeister', ['title' => 'Baumeister', 'render' => 'sw_db_w_baumeister', 'auth' => true, 'group' => 'mein', 'size' => 4, 'sizes' => [4, 8],
    'icon' => 'inv_misc_wrench_01', 'desc' => 'Neuerungen vor allen anderen ausprobieren und mitbauen.']);

// ---------------------------------------------------------------- Auswahl
/** Vorauswahl: neue Spieler zuerst „Erste Schritte“, wer schon spielt, seine Charaktere. */
function sw_db_default(): array {
    $has = (bool) sw_db_my_chars();
    $l = $has
        ? [['meine-charaktere', 8], ['ruhm', 4], ['meine-wochenaufgaben', 4], ['taverne-neu', 4], ['bekannte', 4], ['baumeister', 4], ['kurier', 4], ['fraktionskrieg', 12], ['server', 4], ['ereignisse', 4], ['boerse', 4]]
        : [['start', 8], ['ruhm', 4], ['botd', 8], ['server', 4], ['kurier', 4], ['ereignisse', 4], ['meine-wochenaufgaben', 4], ['fraktionskrieg', 12]];
    return array_values(array_filter($l, fn($x) => sw_wg_allowed($x[0])));
}

/** Gespeicherte Auswahl, bereinigt: [[id, Spalten], …]. */
function sw_db_config(int $uid): array {
    $c = get_user_meta($uid, SW_DB_META, true);
    if (!is_array($c) || !$c) return sw_db_default();
    return sw_db_clean($c);
}

function sw_db_clean(array $list): array {
    $out = [];
    $seen = [];
    foreach ($list as $x) {
        $id = sanitize_key((string) (is_array($x) ? ($x['id'] ?? $x[0] ?? '') : $x));
        if ($id === '' || isset($seen[$id]) || !sw_wg_allowed($id)) continue;
        $w = sw_wg_def($id);
        if (!$w['dashboard']) continue;
        $s = (int) (is_array($x) ? ($x['s'] ?? $x[1] ?? 0) : 0);
        if (!in_array($s, $w['sizes'], true)) $s = (int) $w['size'];
        $seen[$id] = true;
        $out[] = [$id, $s];
        if (count($out) >= SW_DB_MAX) break;
    }
    return $out;
}

add_action('rest_api_init', function () {
    // Auswahl speichern (oder mit reset=1 auf die Vorauswahl zurück)
    register_rest_route('sw/v1', '/dashboard', ['methods' => 'POST', 'permission_callback' => fn() => is_user_logged_in(),
        'callback' => function (WP_REST_Request $r) {
            $uid = get_current_user_id();
            if ($r->get_param('reset')) {
                delete_user_meta($uid, SW_DB_META);
                return ['ok' => true, 'widgets' => sw_db_default()];
            }
            $list = $r->get_param('widgets');
            if (!is_array($list)) return new WP_Error('sw_db', 'Ungültige Auswahl.', ['status' => 400]);
            $clean = sw_db_clean($list);
            update_user_meta($uid, SW_DB_META, array_map(fn($x) => ['id' => $x[0], 's' => $x[1]], $clean));
            return ['ok' => true, 'widgets' => $clean];
        }]);
    // Ein Widget fertig gerendert (zum Hinzufügen ohne Neuladen)
    register_rest_route('sw/v1', '/dashboard/widget', ['methods' => 'GET', 'permission_callback' => fn() => is_user_logged_in(),
        'callback' => function (WP_REST_Request $r) {
            $id = sanitize_key((string) $r->get_param('id'));
            $w = sw_wg_def($id);
            if (!$w || !$w['dashboard'] || !sw_wg_allowed($id)) return new WP_Error('sw_db', 'Unbekanntes Widget.', ['status' => 404]);
            $s = (int) $r->get_param('s');
            if (!in_array($s, $w['sizes'], true)) $s = (int) $w['size'];
            $b = sw_wg_body($id) ?? ['html' => '<p class="sw-wg-muted">Gerade gibt es hier nichts zu zeigen – schau später wieder vorbei.</p>'];
            return ['ok' => true, 'html' => sw_wg_card($id, $b, $s, $s >= 8 ? 12 : 6, $s)];
        }]);
});

// ---------------------------------------------------------------- Seite
/** Katalog „Widgets hinzufügen“: Kacheln je Gruppe. */
function sw_db_catalog(array $active): string {
    $all = sw_wg_all(true);
    $h = '';
    foreach (SW_WG_GROUPS as $g => $gname) {
        $tiles = '';
        foreach ($all as $id => $w) {
            if ($w['group'] !== $g) continue;
            $on = in_array($id, $active, true);
            $tiles .= '<li class="sw-db-tile' . ($on ? ' is-active' : '') . '" data-id="' . esc_attr($id) . '" data-size="' . (int) $w['size'] . '">'
                . '<img src="' . esc_url(sw_wg_icon_url($w['icon'] ?: 'inv_misc_note_06')) . '" alt="" width="40" height="40" loading="lazy">'
                . '<div><strong>' . esc_html($w['title']) . '</strong><span>' . esc_html($w['desc']) . '</span></div>'
                . '<button type="button" class="sw-db-addbtn"' . ($on ? ' disabled' : '') . ' aria-label="' . esc_attr($w['title'] . ' hinzufügen') . '">'
                . ($on ? 'Schon dabei' : '+ Hinzufügen') . '</button></li>';
        }
        if ($tiles !== '') $h .= '<h3 class="sw-db-cat-h">' . esc_html($gname) . '</h3><ul class="sw-db-tiles">' . $tiles . '</ul>';
    }
    return $h;
}

add_shortcode('sw_dashboard', function () {
    sw_wg_assets();
    $self = home_url('/' . SW_DB_PAGE . '/');
    if (!is_user_logged_in()) {
        $li = '';
        foreach ($GLOBALS['sw_wg_registry'] ?? [] as $id => $w) {
            if (!$w['auth'] || ($w['feature'] !== '' && !sw_sw_on($w['feature']))) continue;
            $li .= '<li><img src="' . esc_url(sw_wg_icon_url($w['icon'] ?: 'inv_misc_note_06')) . '" alt="" width="40" height="40" loading="lazy"><span><strong>'
                . esc_html($w['title']) . '</strong> ' . esc_html($w['desc']) . '</span></li>';
        }
        return '<div class="sw-db alignfull"><div class="sw-db-in sw-db-guest"><p class="sw-wg-kicker">Mein Silberwacht</p><h2 class="sw-db-title">Deine persönliche Startseite</h2>'
            . '<p class="sw-db-lead">Deine Charaktere, dein Ruhm, deine Wochenaufgaben und die Bots, die dich kennen – dazu die Lage in Azeroth, so wie du sie sehen willst.</p>'
            . ($li !== '' ? '<ul class="sw-db-preview">' . $li . '</ul>' : '')
            . '<p class="sw-db-cta"><a class="sw-db-btn is-primary" href="' . esc_url(wp_login_url($self)) . '">Anmelden</a>'
            . (get_option('users_can_register') ? '<a class="sw-db-btn" href="' . esc_url(wp_registration_url()) . '">Kostenlos registrieren</a>' : '') . '</p>'
            . '<p class="sw-wg-muted">Dein Website-Konto ist zugleich dein Spielkonto.</p></div></div>';
    }
    $u = wp_get_current_user();
    $uid = (int) $u->ID;
    $cfg = sw_db_config($uid);
    $saved = get_user_meta($uid, SW_DB_META, true);
    $custom = is_array($saved) && $saved;
    $grid = sw_wg_grid($cfg, 'sw-db-grid is-masonry', false, false);
    $chars = sw_db_my_chars();
    $online = count(array_filter($chars, fn($c) => (int) $c['online'] === 1));
    $name = $u->display_name ?: $u->user_login;
    $hour = (int) wp_date('G');
    $gruss = $hour < 5 ? 'Noch wach' : ($hour < 11 ? 'Guten Morgen' : ($hour < 18 ? 'Willkommen zurück' : 'Guten Abend'));   // wie willkommen.php (SW-783)
    $bal = function_exists('mycred_get_users_balance') ? (int) mycred_get_users_balance($uid) : null;

    $h = '<div class="sw-db alignfull" data-rest="' . esc_url(rest_url('sw/v1/dashboard')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"><div class="sw-db-in">'
        . '<header class="sw-db-head"><span class="sw-db-av" aria-hidden="true">' . esc_html(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>'
        . '<div class="sw-db-hello"><p class="sw-wg-kicker">Mein Silberwacht</p><h1 class="sw-db-title">' . esc_html($gruss . ', ' . $name) . '</h1></div>'
        . '<ul class="sw-db-stats">'
        . ($bal !== null ? '<li><a href="' . esc_url(home_url('/ruhm/')) . '"><img src="' . esc_url(sw_wg_icon_url(SW_WG_RUHM_ICON, 'medium')) . '" alt="" width="26" height="26"><b>'
            . esc_html(number_format_i18n($bal)) . '</b> Ruhm</a></li>' : '')
        . '<li><a href="' . esc_url(home_url('/meine-charaktere/')) . '"><b>' . count($chars) . '</b> Charakter' . (count($chars) === 1 ? '' : 'e')
        . ($online ? ' · <span class="sw-db-on">' . $online . ' online</span>' : '') . '</a></li></ul>'
        . '<button type="button" class="sw-db-btn sw-db-toggle" aria-pressed="false">Anpassen</button></header>'
        . '<div class="sw-db-bar" hidden><p><strong>Anpassen:</strong> Ziehe Widgets am Griff <span aria-hidden="true">⠿</span> an eine andere Stelle oder nimm die Pfeile. '
        . 'S, M, L ändern die Breite, ✕ entfernt. Unten kommen neue dazu.' . ($custom ? '' : ' Gerade siehst du die Vorauswahl.') . '</p>'
        . '<span class="sw-db-status" role="status" aria-live="polite"></span>'
        . '<button type="button" class="sw-db-btn is-quiet sw-db-reset">Zurücksetzen</button>'
        . '<button type="button" class="sw-db-btn is-primary sw-db-done">Fertig</button></div>'
        . ($grid !== '' ? $grid : '<div class="sw-wg-grid sw-db-grid is-masonry"></div>')
        . '<p class="sw-db-empty"' . ($grid !== '' ? ' hidden' : '') . '>Noch keine Widgets ausgewählt – mit „Anpassen“ legst du los.</p>'
        . '<section class="sw-db-cat" hidden aria-labelledby="sw-db-cat-h"><h2 id="sw-db-cat-h">Widgets hinzufügen</h2>'
        . '<p class="sw-wg-muted">Neue Widgets erscheinen am Ende deiner Seite und lassen sich dann verschieben.</p>'
        . sw_db_catalog(array_column($cfg, 0)) . '</section>'
        . '</div></div>';
    return $h;
});

// Seitentitel ausblenden – die Kopfleiste des Dashboards ist die Überschrift
add_filter('render_block_core/post-title', function ($html) {
    return is_page(SW_DB_PAGE) ? '' : $html;
});

add_action('wp_enqueue_scripts', function () {
    if (is_page(SW_DB_PAGE) && sw_sw_on('dashboard')) sw_wg_assets();
});

// Seite ohne Zwischenspeicher (persönlich)
add_action('template_redirect', function () {
    if (is_page(SW_DB_PAGE)) nocache_headers();
});

// ---------------------------------------------------------------- Nach dem Anmelden hierher
// wp-login.php schickt ohne redirect_to im Formular admin_url() mit – das zählt als „kein Ziel“. Ein ausdrückliches Ziel
// (Link mit ?redirect_to=…, auch der Umweg über /wp-admin/) steht in der Adresse der Anmeldeseite (Referer) und bleibt.
add_filter('login_redirect', function ($to, $requested, $user) {
    if (!($user instanceof WP_User) || sw_db_url() === '') return $to;
    $req = (string) $requested;
    $isDefault = $req === '' || untrailingslashit($req) === untrailingslashit(admin_url());
    if (!$isDefault) return $to;
    $ref = (string) wp_parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_QUERY);
    if ($ref !== '' && (strpos($ref, 'redirect_to=') !== false || strpos($ref, 'reauth=') !== false)) return $to;
    return sw_db_url();
}, 20, 3);
