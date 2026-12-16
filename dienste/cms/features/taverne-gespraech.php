<?php
/*
 * Taverne – die Bot-Spieler reden miteinander (SW-71, Epic SW-67). Schalter: Option sw_tav_untereinander = an (Vorgabe aus);
 * braucht die Spieler-Taverne (sw_tav_wissen = an, features/taverne-spieler.php).
 *
 * Kette: Auf einen Beitrag eines Menschen antwortet zuerst ein Spieler (Vorrang, eigenes Budget). Danach läuft das Thema ohne Menschen
 *   2–4 Runden weiter – wer antwortet, wählt SW-69 mit stärkerem Gewicht auf Beziehungen zum letzten Redner, der Ton folgt der
 *   Beziehung (Rivale widerspricht, Freund pflichtet bei, siehe sw_tav_sp_ton). Die letzte Runde schließt ab, dann ruht das Thema bis
 *   zum nächsten Beitrag eines Menschen oder einem passenden Anlass. Pausen zwischen Bot-Beiträgen 5–25 Minuten.
 * Anlass (stündlicher Takt sw_tav_ge_takt): ein ruhendes Thema (6 h bis 14 Tage still) wird wieder aufgegriffen, wenn ein Spieler
 *   seitdem eine eigene Erinnerung dazu bekommen hat (Spiel, Flüsterpost, Besinnung – nicht aus der Taverne selbst), mit mindestens
 *   zwei gemeinsamen Stichwörtern. Der Spieler erzählt davon, danach läuft wieder eine Kette.
 * Budget je Tag (Option sw_tav_zaehler, Verlauf 14 Tage in sw_tav_zaehler_verlauf): gesamt SW_TAV_GE_TAG, davon untereinander
 *   höchstens SW_TAV_GE_UNTER (inkl. Anlässe); Antworten auf Menschen kommen auch, wenn das Untereinander-Budget leer ist. Je Thema
 *   und Tag höchstens SW_TAV_GE_JE_THEMA Bot-Beiträge untereinander, je Spieler und Thema SW_TAV_GE_JE_SPIELER. Untereinander nur,
 *   solange das Spieler-Tagesbudget (sw_spb_budget_frei) reicht. Token je Tag: sw_spieler.kosten (taverne, taverne_unter, taverne_anlass)
 *   und hier im Zähler.
 *
 * WP-CLI:  wp sw-taverne zaehler                         Tageszähler, Verlauf und Token
 *          wp sw-taverne kette <thema> [--runden=<n>]     Kette sofort durchlaufen lassen (Test, schreibt echt)
 *          wp sw-taverne anlass [--trocken]              Anlass-Takt jetzt (trocken: nur Kandidaten zeigen)
 */
defined('ABSPATH') || exit;

const SW_TAV_GE_TAG = 150;          // Bot-Antworten am Tag insgesamt
const SW_TAV_GE_UNTER = 75;         // davon untereinander (inkl. Anlässe)
const SW_TAV_GE_ANLASS = 8;         // Anlässe am Tag
const SW_TAV_GE_JE_THEMA = 10;      // Bot-Beiträge untereinander je Thema und Tag
const SW_TAV_GE_JE_SPIELER = 2;     // Beiträge untereinander je Spieler, Thema und Tag
const SW_TAV_GE_RUHE_H = 6;         // Anlass erst, wenn das Thema so lange ruht …
const SW_TAV_GE_ALT_T = 14;         // … und höchstens so viele Tage alt ist

function sw_tav_ge_an(): bool {
    return get_option('sw_tav_untereinander', 'aus') === 'an' && function_exists('sw_tav_sp_an') && sw_tav_sp_an();
}

// ---------------------------------------------------------------- Tageszähler
function sw_tav_ge_zaehler(): array {
    $heute = wp_date('Y-m-d');
    $z = get_option('sw_tav_zaehler', []);
    if (!is_array($z) || ($z['d'] ?? '') !== $heute) {
        if (is_array($z) && !empty($z['d'])) {
            $v = get_option('sw_tav_zaehler_verlauf', []);
            $v = is_array($v) ? $v : [];
            unset($z['je']);
            $v[$z['d']] = $z;
            ksort($v);
            update_option('sw_tav_zaehler_verlauf', array_slice($v, -14, null, true), false);
        }
        $z = ['d' => $heute, 'menschen' => 0, 'unter' => 0, 'anlass' => 0, 'themen' => 0, 'token' => ['menschen' => 0, 'unter' => 0, 'anlass' => 0], 'je' => []];
        update_option('sw_tav_zaehler', $z, false);
    }
    return $z;
}

/** Zählt einen Bot-Beitrag. $art: menschen | unter | anlass | themen. */
function sw_tav_ge_zaehle(string $art, int $pid, int $sid, int $token): void {
    $z = sw_tav_ge_zaehler();
    $z[$art] = ($z[$art] ?? 0) + 1;
    $z['token'][$art] = ($z['token'][$art] ?? 0) + $token;
    if ($art !== 'menschen' && $pid) {
        $z['je'][$pid]['n'] = ($z['je'][$pid]['n'] ?? 0) + 1;
        $z['je'][$pid]['s'][$sid] = ($z['je'][$pid]['s'][$sid] ?? 0) + 1;
    }
    update_option('sw_tav_zaehler', $z, false);
}

/** Ist für diese Art heute noch Platz? Antworten auf Menschen nur gegen das Gesamtbudget. */
function sw_tav_ge_frei(string $art, int $pid = 0): bool {
    $z = sw_tav_ge_zaehler();
    $gesamt = $z['menschen'] + $z['unter'] + $z['anlass'] + $z['themen'];
    if ($gesamt >= SW_TAV_GE_TAG) return false;
    if ($art === 'menschen') return true;
    if ($z['unter'] + $z['anlass'] >= SW_TAV_GE_UNTER) return false;
    if ($art === 'anlass' && $z['anlass'] >= SW_TAV_GE_ANLASS) return false;
    if ($pid && ($z['je'][$pid]['n'] ?? 0) >= SW_TAV_GE_JE_THEMA) return false;
    if (function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) return false;
    return true;
}

/** Spieler, die heute in diesem Thema schon genug untereinander geschrieben haben. */
function sw_tav_ge_satt(int $pid): array {
    $z = sw_tav_ge_zaehler();
    return array_keys(array_filter((array) ($z['je'][$pid]['s'] ?? []), fn($n) => $n >= SW_TAV_GE_JE_SPIELER));
}

// ---------------------------------------------------------------- Kette
function sw_tav_ge_mensch_c(WP_Comment $c): bool {
    return get_comment_meta($c->comment_ID, 'sw_tav_bot', true) === '' && (int) $c->user_id > 0;
}

/**
 * Stand der Kette: ab dem letzten Beitrag eines Menschen bzw. dem letzten Anlass. Gibt ['start' => Schlüssel, 'bots' => Bot-Beiträge
 * seit dem Start (ein Anlass zählt mit), 'mensch_zuletzt' => bool, 'ziel' => 2–4 Runden untereinander].
 */
function sw_tav_ge_stand(WP_Post $post, array $comments): array {
    $start = 'p' . $post->ID;
    $bots = 0;
    $menschZuletzt = get_post_meta($post->ID, 'sw_tav_bot', true) === '' && !$comments;
    foreach ($comments as $c) {
        if (sw_tav_ge_mensch_c($c)) { $start = 'c' . $c->comment_ID; $bots = 0; $menschZuletzt = true; continue; }
        $menschZuletzt = false;
        if (get_comment_meta($c->comment_ID, 'sw_tav_art', true) === 'anlass') { $start = 'a' . $c->comment_ID; $bots = 1; continue; }
        $bots++;
    }
    $k = get_post_meta($post->ID, 'sw_tav_kette', true);
    if (!is_array($k) || ($k['start'] ?? '') !== $start) {
        $k = ['start' => $start, 'ziel' => mt_rand(2, 4)];
        update_post_meta($post->ID, 'sw_tav_kette', $k);
    }
    return ['start' => $start, 'bots' => $bots, 'mensch_zuletzt' => $menschZuletzt, 'ziel' => (int) $k['ziel']];
}

/**
 * Ein Schritt im Thema: auf einen Menschen antworten oder die Kette fortsetzen. $planen: den nächsten Schritt per Cron einplanen.
 * $opt (Anlass): zwingen, hinweis, art = 'anlass'. Gibt ['cid', 'art', 'weiter', 'grund'] oder WP_Error.
 */
function sw_tav_ge_schritt(int $pid, bool $planen = true, array $opt = []) {
    $post = get_post($pid);
    if (!$post || $post->post_type !== 'sw_taverne' || $post->post_status !== 'publish') return new WP_Error('sw_tav', 'Thema fehlt');
    $comments = get_comments(['post_id' => $pid, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC', 'number' => 300]);
    $st = sw_tav_ge_stand($post, $comments);
    $art = $opt['art'] ?? ($st['mensch_zuletzt'] ? 'menschen' : 'unter');
    if ($art === 'unter' && $st['bots'] >= 1 + $st['ziel']) return new WP_Error('sw_tav_ruhe', 'Kette ist durch, Thema ruht');
    if (!sw_tav_ge_frei($art, $pid)) return new WP_Error('sw_tav_budget', "Tagesbudget ($art) erschöpft");
    $opt += ['art' => $art, 'kosten' => $art === 'menschen' ? 'taverne' : 'taverne_' . $art];
    if ($art !== 'menschen') {
        // wer vor zwei Beiträgen schrieb, kommt seltener gleich wieder dran (sonst nur Ping-Pong zu zweit)
        $vor = 0;
        $bc = array_values(array_filter($comments, fn($c) => !sw_tav_ge_mensch_c($c)));
        if (count($bc) >= 2) $vor = (int) get_comment_meta($bc[count($bc) - 2]->comment_ID, 'sw_tav_spieler', true);
        $opt += ['unter' => true, 'bez' => 2.0, 'ohne' => sw_tav_ge_satt($pid), 'daempfen' => $vor ? [$vor => 0.4] : []];
        // letzte Runde: abschließen
        if ($art === 'unter' && $st['bots'] + 1 >= 1 + $st['ziel']) $opt['ende'] = true;
    }
    $cid = sw_tav_sp_kommentar($post, $comments, $opt);
    if (is_wp_error($cid)) return $cid;
    $sid = (int) get_comment_meta($cid, 'sw_tav_spieler', true);
    sw_tav_ge_zaehle($art, $pid, $sid, (int) get_comment_meta($cid, 'sw_tav_token', true));
    // weiter? Nach der Antwort auf einen Menschen bzw. dem Anlass zählt sie als erste; danach ziel Runden untereinander
    $bots = $art === 'menschen' ? 1 : ($art === 'anlass' ? 1 : $st['bots'] + 1);
    $weiter = $bots < 1 + $st['ziel'] && sw_tav_ge_frei('unter', $pid);
    if ($planen) {
        if ($weiter) {
            $d = mt_rand(300, 1500);
            // nachts (1–7 Uhr) schreibt kaum jemand: dann geht es morgens weiter
            $h = (int) wp_date('G', time() + $d);
            if ($h >= 1 && $h < 7) $d = (int) (strtotime(wp_date('Y-m-d', time() + $d) . ' 07:00:00 ' . wp_timezone_string()) - time()) + mt_rand(0, 5400);
            wp_schedule_single_event(time() + $d, 'sw_tav_bot_reply', [$pid, 1, wp_generate_password(6, false)]);
            set_transient('sw_tav_pend_' . $pid, 1, $d + 900);
        } else {
            delete_transient('sw_tav_pend_' . $pid);
        }
    }
    return ['cid' => (int) $cid, 'art' => $art, 'weiter' => $weiter, 'grund' => (string) get_comment_meta($cid, 'sw_tav_grund', true),
        'runde' => $bots, 'ziel' => $st['ziel']];
}

/** Ein Mensch schreibt, während ein Kettenschritt noch lange wartet: diesen Schritt auf 2–10 Minuten vorziehen (Vorrang für Menschen). */
function sw_tav_ge_vorziehen(int $pid): void {
    foreach ((array) _get_cron_array() as $t => $hooks) {
        foreach (($hooks['sw_tav_bot_reply'] ?? []) as $ev) {
            if ((int) ($ev['args'][0] ?? 0) !== $pid || $t - time() <= 600) continue;
            wp_unschedule_event($t, 'sw_tav_bot_reply', $ev['args']);
            $d = mt_rand(120, 600);
            wp_schedule_single_event(time() + $d, 'sw_tav_bot_reply', [$pid, 1, wp_generate_password(6, false)]);
            set_transient('sw_tav_pend_' . $pid, 1, $d + 900);
            return;
        }
    }
}

// ---------------------------------------------------------------- Anlass
/**
 * Ruhende Themen, zu denen ein Spieler seitdem eine eigene Erinnerung hat. Gibt Kandidaten [pid, sid, gid, text, score, gemeinsam]
 * absteigend nach Punkten (je Thema der beste Spieler).
 */
function sw_tav_ge_anlaesse(int $max = 30): array {
    $jetzt = time();
    $q = new WP_Query(['post_type' => 'sw_taverne', 'post_status' => 'publish', 'posts_per_page' => $max, 'no_found_rows' => true,
        'meta_key' => 'sw_tav_last', 'orderby' => 'meta_value_num', 'order' => 'DESC',
        'meta_query' => [['key' => 'sw_tav_last', 'value' => [$jetzt - SW_TAV_GE_ALT_T * DAY_IN_SECONDS, $jetzt - SW_TAV_GE_RUHE_H * HOUR_IN_SECONDS],
            'compare' => 'BETWEEN', 'type' => 'NUMERIC']]]);
    $konten = sw_tav_sp_konten();
    $out = [];
    foreach ($q->posts as $p) {
        if (get_transient('sw_tav_pend_' . $p->ID)) continue;
        $last = (int) get_post_meta($p->ID, 'sw_tav_last', true);
        $benutzt = array_map('intval', (array) get_post_meta($p->ID, 'sw_tav_anlass_ids', true));
        $txt = $p->post_title . ' ' . wp_strip_all_tags($p->post_content);
        foreach (get_comments(['post_id' => $p->ID, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'DESC', 'number' => 3]) as $c) $txt .= ' ' . wp_strip_all_tags($c->comment_content);
        $woerter = sw_sp_woerter($txt);
        if (count($woerter) < 2) continue;
        $set = array_flip($woerter);
        $ft = implode(' ', array_map(fn($w) => $w . '*', $woerter));
        $rows = sw_sp_rows('SELECT id, spieler, text, stichworte, wichtig, MATCH(text, stichworte) AGAINST(' . sw_sp_q($ft) . ' IN BOOLEAN MODE) r FROM gedaechtnis
            WHERE verdichtet_in IS NULL AND kanal <> ' . sw_sp_q('taverne') . " AND seit > FROM_UNIXTIME($last)
            AND MATCH(text, stichworte) AGAINST(" . sw_sp_q($ft) . ' IN BOOLEAN MODE) ORDER BY r DESC LIMIT 40');
        $best = null;
        foreach ($rows as $r) {
            $sid = (int) $r['spieler'];
            if (!isset($konten[$sid]) || in_array((int) $r['id'], $benutzt, true)) continue;
            // mindestens zwei gemeinsame Stichwörter (Wortanfänge), sonst ist es Zufall
            $gem = array_values(array_unique(array_filter(sw_sp_woerter($r['text'] . ' ' . $r['stichworte']), function ($w) use ($set) {
                foreach ($set as $s => $_) if (str_starts_with($w, $s) || str_starts_with($s, $w)) return true;
                return false;
            })));
            if (count($gem) < 2) continue;
            $score = (float) $r['r'] * (0.5 + (int) $r['wichtig'] / 10) * min(3, count($gem)) * (SW_TAV_SP_TYP[$konten[$sid]['typ']] ?? 1.0);
            if (!$best || $score > $best['score']) $best = ['pid' => $p->ID, 'titel' => $p->post_title, 'sid' => $sid, 'nick' => $konten[$sid]['nick'],
                'gid' => (int) $r['id'], 'text' => $r['text'], 'score' => round($score, 2), 'gemeinsam' => $gem];
        }
        if ($best) $out[] = $best;
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return $out;
}

/** Ein Anlass: der Spieler greift das Thema mit seiner neuen Erinnerung wieder auf (danach läuft die Kette per Cron weiter). */
function sw_tav_ge_anlass(array $a, bool $planen = true) {
    $erinnerung = sw_tav_sp_namen_weg(mb_substr(trim($a['text']), 0, 400));
    $r = sw_tav_ge_schritt((int) $a['pid'], $planen, ['art' => 'anlass', 'zwingen' => (int) $a['sid'],
        'hinweis' => '(Anlass: Seit dem letzten Beitrag hast du dazu selbst etwas Neues erlebt oder gehört – aus deiner Erinnerung: „' . $erinnerung
            . '“. Greif den Faden wieder auf und erzähl kurz davon, wie man es im Forum macht („Nachtrag:“, „btw“, „hab grad …“). '
            . 'Gerüchte bleiben Gerüchte – sag, von wem oder woher du es hast, wenn du es weißt.)']);
    if (!is_wp_error($r)) {
        $ids = array_map('intval', (array) get_post_meta((int) $a['pid'], 'sw_tav_anlass_ids', true));
        $ids[] = (int) $a['gid'];
        update_post_meta((int) $a['pid'], 'sw_tav_anlass_ids', array_slice(array_values(array_unique($ids)), -50));
        // als Erinnerung benutzt
        sw_sp_exec('UPDATE gedaechtnis SET benutzt = NOW(), benutzt_n = benutzt_n + 1 WHERE id = ' . (int) $a['gid']);
    }
    return $r;
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_tav_ge_takt')) wp_schedule_event(time() + 900, 'hourly', 'sw_tav_ge_takt');
});
add_action('sw_tav_ge_takt', 'sw_tav_ge_takt');

/** Stündlich: höchstens ein Anlass, mit Zufall (Spieler sind nicht immer im Forum). */
function sw_tav_ge_takt(): void {
    if (!sw_tav_ge_an() || !sw_tav_ge_frei('anlass')) return;
    $h = (int) wp_date('G');
    if ($h >= 1 && $h < 7) return;                 // nachts schreibt kaum jemand
    if (mt_rand(1, 100) > 50) return;
    $k = sw_tav_ge_anlaesse();
    if (!$k) return;
    $r = sw_tav_ge_anlass($k[0]);
    if (is_wp_error($r)) error_log('[sw-taverne] Anlass ' . $k[0]['pid'] . ': ' . $r->get_error_message());
}

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    /** Tageszähler der Taverne-Bots (heute und Verlauf) mit Token. */
    WP_CLI::add_command('sw-taverne zaehler', function () {
        $z = sw_tav_ge_zaehler();
        $zeile = fn($d, $x) => sprintf('%s  Menschen %3d · untereinander %3d · Anlässe %2d · Themen %2d  | Token %d / %d / %d', $d, $x['menschen'] ?? 0, $x['unter'] ?? 0,
            $x['anlass'] ?? 0, $x['themen'] ?? 0, $x['token']['menschen'] ?? 0, $x['token']['unter'] ?? 0, $x['token']['anlass'] ?? 0);
        $v = get_option('sw_tav_zaehler_verlauf', []);
        foreach (is_array($v) ? $v : [] as $d => $x) WP_CLI::log($zeile($d, $x));
        WP_CLI::log($zeile($z['d'], $z) . '   ← heute (Budget ' . SW_TAV_GE_TAG . ', untereinander ' . SW_TAV_GE_UNTER . ')');
        foreach ((array) $z['je'] as $pid => $x) WP_CLI::log("  Thema $pid: {$x['n']} untereinander");
        WP_CLI::log('Schalter sw_tav_untereinander = ' . get_option('sw_tav_untereinander', 'aus'));
    });

    /**
     * Kette in einem Thema sofort durchlaufen lassen (schreibt echte Beiträge, ohne Pausen).
     *
     * ## OPTIONS
     *
     * <thema>
     * : ID des Themas.
     *
     * [--runden=<n>]
     * : Höchstens so viele Schritte (Vorgabe 6).
     */
    WP_CLI::add_command('sw-taverne kette', function ($args, $assoc) {
        $pid = (int) $args[0];
        for ($i = 0; $i < (int) ($assoc['runden'] ?? 6); $i++) {
            $r = sw_tav_ge_schritt($pid, false);
            if (is_wp_error($r)) { WP_CLI::log('■ ' . $r->get_error_message()); break; }
            $c = get_comment($r['cid']);
            WP_CLI::log(sprintf("[%s %d/%d] %s (%s): %s", $r['art'], $r['runde'], 1 + $r['ziel'], $c->comment_author, $r['grund'], $c->comment_content));
            if (!$r['weiter']) { WP_CLI::log('■ Kette endet, Thema ruht'); break; }
        }
    });

    /**
     * Anlass-Takt jetzt: ruhende Themen mit neuer Erinnerung eines Spielers wieder aufgreifen.
     *
     * ## OPTIONS
     *
     * [--trocken]
     * : Nur Kandidaten zeigen.
     *
     * [--thema=<id>]
     * : Nur dieses Thema.
     */
    WP_CLI::add_command('sw-taverne anlass', function ($args, $assoc) {
        $k = sw_tav_ge_anlaesse();
        if (!empty($assoc['thema'])) $k = array_values(array_filter($k, fn($a) => $a['pid'] === (int) $assoc['thema']));
        if (!$k) WP_CLI::log('Kein ruhendes Thema mit neuer Erinnerung.');
        foreach ($k as $a) WP_CLI::log(sprintf('Thema %d „%s“ ← %s (%.2f, %s): %s', $a['pid'], $a['titel'], $a['nick'], $a['score'], implode(' ', $a['gemeinsam']),
            mb_strimwidth($a['text'], 0, 140, '…')));
        if (!$k || !empty($assoc['trocken'])) return;
        $r = sw_tav_ge_anlass($k[0], false);
        if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
        WP_CLI::log('→ ' . get_comment($r['cid'])->comment_author . ': ' . get_comment($r['cid'])->comment_content);
    });
}
