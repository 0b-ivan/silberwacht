<?php
/*
 * Taverne → Spiel (SW-75, Epic SW-67): was ein Bot-Spieler in der Taverne schreibt oder liest, wird eine eigene Erinnerung mit
 * niedriger Wichtigkeit in sw_spieler.gedaechtnis (kanal 'taverne', von 'Taverne'). Der Spieler-Block (SW-79, Datenbankfunktion
 * spieler_block) findet sie im Spiel per Volltext, wenn man ihn darauf anspricht („hab im Forum gelesen, dass …“) – kein Welt-Neubau,
 * keine Ansage im Spielchat. Schalter: Option sw_tav_erinnern = an (Vorgabe aus), braucht sw_tav_wissen = an.
 *
 * Schreiben: sofort beim eigenen Beitrag/Thema (wichtig 3). Lesen (stündlicher Takt, also mit Verzögerung): wer im Thema schon
 *   geschrieben hat, liest die neuen Beiträge (wichtig 2, an ihn gerichtet – @Name eines seiner Charaktere oder direkte Antwort – 4);
 *   ein neues Thema lesen dazu bis zu zwei passende Mitleser (SW-69-Wahl). Jeder Spieler bekommt höchstens SW_TAV_LE_TAG
 *   Taverne-Erinnerungen am Tag – Lesen hört dann auf, das eigene Schreiben zählt mit, wird aber immer gemerkt.
 *   Echte Menschen heißen „jemand im Forum“ (Namen erst, wenn sie als Held schreiben, SW-73); Namen echter Spieler im Text → „ein Spieler“.
 *   Merker: Option sw_tav_le (bis zu welchem Kommentar/Thema gelesen wurde, Tageszähler je Spieler).
 *
 * WP-CLI:  wp sw-taverne lesen [--trocken]          Lese-Takt jetzt
 *          wp sw-taverne erinnerungen <spieler|name>  Taverne-Erinnerungen eines Spielers
 */
defined('ABSPATH') || exit;

const SW_TAV_LE_TAG = 6;            // Taverne-Erinnerungen je Spieler und Tag
const SW_TAV_LE_MITLESER = 2;       // Mitleser je neuem Thema

function sw_tav_le_an(): bool {
    return get_option('sw_tav_erinnern', 'aus') === 'an' && function_exists('sw_tav_sp_an') && sw_tav_sp_an();
}

function sw_tav_le_stand(): array {
    $s = get_option('sw_tav_le', []);
    $s = is_array($s) ? $s : [];
    $s += ['cid' => 0, 'pid' => 0, 'd' => '', 'n' => []];
    if ($s['d'] !== wp_date('Y-m-d')) { $s['d'] = wp_date('Y-m-d'); $s['n'] = []; }
    if (!$s['cid'] && !$s['pid']) {   // erster Lauf: nicht die ganze Vergangenheit nachlesen, nur die letzten 24 Stunden
        global $wpdb;
        $s['cid'] = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(comment_ID) FROM {$wpdb->comments} WHERE comment_date_gmt < %s", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
        $s['pid'] = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_date_gmt < %s", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
    }
    return $s;
}

/** Kurzfassung eines Beitrags: die ersten ein, zwei Sätze, höchstens $max Zeichen. */
function sw_tav_le_kurz(string $t, int $max = 220): string {
    $t = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(html_entity_decode($t, ENT_QUOTES))));
    if (mb_strlen($t) <= $max) return $t;
    $cut = mb_substr($t, 0, $max);
    $p = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '! '), (int) mb_strrpos($cut, '? '));
    return $p > $max / 3 ? mb_substr($cut, 0, $p + 1) : rtrim($cut) . ' …';
}

/** Stichwörter für den Volltext: Titelwörter, Verfasser, genannte Namen (höchstens 255 Zeichen). */
function sw_tav_le_stichworte(string $titel, string $autor, string $text): string {
    $w = array_merge([$autor], array_slice(sw_sp_woerter($titel), 0, 8), array_slice(sw_sp_woerter($text), 0, 8), ['taverne', 'forum']);
    return mb_substr(implode(' ', array_values(array_unique(array_filter($w)))), 0, 255);
}

/** Eine Taverne-Erinnerung (mit Tagesgrenze, außer $immer). */
function sw_tav_le_merke(int $sid, int $guid, string $text, int $wichtig, string $stichworte, bool $immer = false, ?array &$stand = null, array $erlaubt = []): int {
    $eigen = $stand === null;
    if ($eigen) $stand = sw_tav_le_stand();
    $n = (int) ($stand['n'][$sid] ?? 0);
    if (!$immer && $n >= SW_TAV_LE_TAG) return 0;
    $id = sw_sp_merke($sid, 'gespraech', sw_tav_sp_namen_weg($text, $erlaubt), ['wichtig' => $wichtig, 'guid' => $guid, 'kanal' => 'taverne', 'von' => 'Taverne',
        'stichworte' => $stichworte]);
    if ($id) $stand['n'][$sid] = $n + 1;
    if ($eigen) update_option('sw_tav_le', $stand, false);
    return $id;
}

/** Gleich beim Schreiben: „Ich hab in der Taverne geschrieben …“ (aus taverne-spieler.php / taverne-themen.php). */
function sw_tav_le_geschrieben(int $sid, int $guid, string $titel, string $text, string $an = '', bool $thema = false, bool $held = false): void {
    if (!sw_tav_le_an() || $sid <= 0) return;
    $an = $an !== '' && (!sw_tav_le_mensch_name($an) || $held) ? $an : ($an !== '' ? 'jemanden im Forum' : '');
    $null = null;
    $t = $thema ? "Ich hab in der Taverne (Forum der Server-Website) ein Thema aufgemacht: „{$titel}“ – " . sw_tav_le_kurz($text)
        : "Ich hab in der Taverne (Forum) im Thema „{$titel}“ geschrieben" . ($an !== '' ? " (an $an)" : '') . ': ' . sw_tav_le_kurz($text);
    sw_tav_le_merke($sid, $guid, $t, 3, sw_tav_le_stichworte($titel, $held ? $an : '', $text), true, $null, $held ? [$an] : []);
}

/** Ist dieser Forenname der eines Menschen (kein Bot-Charakter)? */
function sw_tav_le_mensch_name(string $name): bool {
    static $bots = null;
    if ($bots === null) {
        $bots = [];
        foreach (sw_tav_sp_konten() as $k) foreach ($k['chars'] as $c) $bots[mb_strtolower($c['name'])] = true;
    }
    return !isset($bots[mb_strtolower($name)]);
}

/** Beiträge seit dem letzten Lauf als Leseliste: [[pid, cid, sid des Verfassers, Autorname, Text, an (sid|0)], …]. */
function sw_tav_le_neu(array $stand): array {
    global $wpdb;
    $out = [];
    foreach ($wpdb->get_results($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT 50", $stand['pid'])) as $r) {
        $p = get_post((int) $r->ID);
        $out[] = ['pid' => $p->ID, 'cid' => 0, 'sid' => (int) get_post_meta($p->ID, 'sw_tav_spieler', true), 'autor' => sw_tav_post_author($p),
            'mensch' => get_post_meta($p->ID, 'sw_tav_bot', true) === '', 'held' => (string) get_post_meta($p->ID, 'sw_tav_held_name', true),
            'text' => $p->post_title . ': ' . $p->post_content, 'an' => 0];
    }
    foreach ($wpdb->get_results($wpdb->prepare("SELECT c.comment_ID FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        WHERE p.post_type = 'sw_taverne' AND c.comment_approved = '1' AND c.comment_ID > %d ORDER BY c.comment_ID LIMIT 200", $stand['cid'])) as $r) {
        $c = get_comment((int) $r->comment_ID);
        // an wen: der Verfasser des Beitrags davor (oder des Themas)
        global $wpdb;
        $vor = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(comment_ID) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1' AND comment_ID < %d",
            $c->comment_post_ID, $c->comment_ID));
        $an = $vor ? (int) get_comment_meta($vor, 'sw_tav_spieler', true) : (int) get_post_meta($c->comment_post_ID, 'sw_tav_spieler', true);
        $out[] = ['pid' => (int) $c->comment_post_ID, 'cid' => (int) $c->comment_ID, 'sid' => (int) get_comment_meta($c->comment_ID, 'sw_tav_spieler', true),
            'autor' => sw_tav_comment_author($c), 'mensch' => get_comment_meta($c->comment_ID, 'sw_tav_bot', true) === '',
            'held' => (string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true), 'text' => $c->comment_content, 'an' => $an];
    }
    return $out;
}

/** Spieler, die in einem Thema schon geschrieben haben (sid => Main-guid). */
function sw_tav_le_teilnehmer(int $pid, int $bisCid = PHP_INT_MAX): array {
    $t = [];
    $ps = (int) get_post_meta($pid, 'sw_tav_spieler', true);
    if ($ps) $t[$ps] = (int) get_post_meta($pid, 'sw_tav_bot_guid', true);
    foreach (get_comments(['post_id' => $pid, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC', 'number' => 300]) as $c) {
        if ((int) $c->comment_ID >= $bisCid) break;
        $s = (int) get_comment_meta($c->comment_ID, 'sw_tav_spieler', true);
        if ($s) $t[$s] = (int) get_comment_meta($c->comment_ID, 'sw_tav_bot_guid', true);
    }
    return $t;
}

/** Lese-Takt: neue Beiträge → Erinnerungen der Mitlesenden. Gibt Protokollzeilen zurück. */
function sw_tav_le_lauf(bool $trocken = false): array {
    $stand = sw_tav_le_stand();
    $konten = sw_tav_sp_konten();
    $log = [];
    foreach (sw_tav_le_neu($stand) as $b) {
        $post = get_post($b['pid']);
        if (!$post) continue;
        $titel = $post->post_title;
        $leser = sw_tav_le_teilnehmer($b['pid'], $b['cid'] ?: PHP_INT_MAX);
        if (!$b['cid']) {   // neues Thema: ein, zwei passende Mitleser
            for ($i = 0, $n = 0; $i < 6 && $n < SW_TAV_LE_MITLESER; $i++) {
                $w = sw_tav_sp_waehle($titel . ' ' . wp_strip_all_tags($post->post_content), '', $b['sid']);
                if ($w && !isset($leser[$w[0]['sid']])) { $leser[$w[0]['sid']] = (int) $w[0]['chars'][0]['guid']; $n++; }
            }
        }
        unset($leser[$b['sid']]);
        // SW-73: wer als Held schreibt, darf mit Namen in der Erinnerung stehen
        $autor = $b['held'] !== '' ? $b['held'] . ' (echter Spieler)' : ($b['mensch'] ? 'jemand im Forum' : $b['autor']);
        $kurz = sw_tav_le_kurz($b['cid'] ? $b['text'] : (string) preg_replace('/^[^:]*:\s*/u', '', $b['text']));
        foreach ($leser as $sid => $guid) {
            if (!isset($konten[$sid])) continue;
            $namen = array_map(fn($c) => mb_strtolower($c['name']), $konten[$sid]['chars']);
            $gerufen = (bool) array_filter($namen, fn($n) => mb_strlen($n) >= 3 && str_contains(mb_strtolower($b['text']), '@' . $n));
            $anMich = $gerufen || ($b['an'] && $b['an'] === $sid);
            $t = $b['cid']
                ? 'Im Forum (Taverne) gelesen, Thema „' . $titel . '“: ' . $autor . ($anMich ? ' hat mir geantwortet' : ' schrieb') . ' – ' . $kurz
                : 'Im Forum (Taverne) gelesen: ' . $autor . ' hat ein neues Thema aufgemacht, „' . $titel . '“ – ' . $kurz;
            $wichtig = $anMich ? 4 : 2;
            if ($trocken) { $log[] = sprintf('%s ← %s (wichtig %d)', $konten[$sid]['nick'], mb_strimwidth($t, 0, 140, '…'), $wichtig); continue; }
            $id = sw_tav_le_merke($sid, (int) $guid ?: (int) $konten[$sid]['chars'][0]['guid'], $t, $wichtig,
                sw_tav_le_stichworte($titel, $b['held'] !== '' ? $b['held'] : ($b['mensch'] ? '' : $b['autor']), $b['text']), false, $stand, array_filter([$b['held']]));
            $log[] = sprintf('%s %s ← %s (wichtig %d)', $id ? '+' : '·', $konten[$sid]['nick'], mb_strimwidth($t, 0, 140, '…'), $wichtig);
        }
        if ($b['cid']) $stand['cid'] = max($stand['cid'], $b['cid']); else $stand['pid'] = max($stand['pid'], $b['pid']);
    }
    if (!$trocken) update_option('sw_tav_le', $stand, false);
    return $log;
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_tav_le_takt')) wp_schedule_event(time() + 1800, 'hourly', 'sw_tav_le_takt');
});
add_action('sw_tav_le_takt', function () {
    if (sw_tav_le_an()) sw_tav_le_lauf();
});

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    /**
     * Lese-Takt jetzt: neue Taverne-Beiträge werden Erinnerungen der Mitlesenden.
     *
     * ## OPTIONS
     *
     * [--trocken]
     * : Nur zeigen, nichts merken.
     */
    WP_CLI::add_command('sw-taverne lesen', function ($args, $assoc) {
        $l = sw_tav_le_lauf(!empty($assoc['trocken']));
        foreach ($l as $z) WP_CLI::log($z);
        WP_CLI::log(count($l) . ' Leser-Einträge · Schalter sw_tav_erinnern = ' . get_option('sw_tav_erinnern', 'aus'));
    });

    /**
     * Taverne-Erinnerungen eines Spielers.
     *
     * <wer>
     * : Spieler-ID, Nick oder Name eines seiner Charaktere.
     */
    WP_CLI::add_command('sw-taverne erinnerungen', function ($args) {
        $q = sw_sp_q($args[0]);
        $sid = (int) (sw_sp_rows("SELECT s.id FROM spieler s LEFT JOIN acore_characters.characters c ON c.account = s.konto
            WHERE s.id = " . (int) $args[0] . " OR s.nick = $q OR c.name = $q LIMIT 1")[0]['id'] ?? 0);
        if (!$sid) WP_CLI::error('Spieler nicht gefunden');
        foreach (sw_sp_rows("SELECT id, wichtig, seit, text FROM gedaechtnis WHERE spieler = $sid AND kanal = 'taverne' ORDER BY id DESC LIMIT 20") as $r) {
            WP_CLI::log("#{$r['id']} [{$r['wichtig']}] {$r['seit']}  {$r['text']}");
        }
    });
}
