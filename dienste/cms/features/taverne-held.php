<?php
/*
 * Taverne – echte Spieler schreiben wahlweise als ihr eigener Held (SW-73, Epic SW-67).
 * Beim Schreiben: „Schreiben als“ Tavernenname oder einer der eigenen Charaktere. Welche das sind, prüft der Server über das
 * Spielkonto mit dem Namen des Website-Logins (sw_bp_own_chars, wie beim Brief an einen Bot) – nie, was das Formular schickt.
 * Gespeichert am Beitrag (Meta sw_tav_held, _name, _info, _class, _fraktion), angezeigt mit Stufe, Volk, Klasse, Abzeichen „Held“
 * und Link zur Charakterseite. Der Name des Spielkontos erscheint nirgends.
 * Die Bot-Spieler bekommen den Helden in den Faktenblock (sw_tav_held_fakten): Fraktion und Stufe, was IHRE Charaktere mit ihm
 * im Spiel erlebt haben (Gesprächsverlauf mod_pbc_history, Beziehungstext mod_pbc_relationships, Erinnerungen mod_pbc_memories,
 * OOC-Neigung aus sw_spieler.echt, SW-84) – und wer ihn kennt, wird eher gewählt (sw_tav_held_kennen). Sein Name darf in Fakten
 * und Taverne-Erinnerungen stehen (sonst „ein Spieler“).
 */
defined('ABSPATH') || exit;

/** Eigene Charaktere des angemeldeten Nutzers (guid => Zeile), leer ohne verknüpftes Spielkonto. */
function sw_tav_held_chars(int $uid): array {
    static $c = [];
    if (!$uid) return [];
    if (!isset($c[$uid])) $c[$uid] = function_exists('sw_bp_own_chars') ? sw_bp_own_chars($uid) : [];
    return $c[$uid];
}

function sw_tav_held_info(array $ch): string {
    return 'Stufe ' . (int) $ch['level'] . ' ' . trim((function_exists('sw_tav_sp_rasse') ? sw_tav_sp_rasse((int) $ch['race']) : '') . ' '
        . (function_exists('sw_tav_sp_klasse') ? sw_tav_sp_klasse((int) $ch['class']) : ''));
}

/** „Schreiben als“ – leer, wenn der Nutzer keine Charaktere hat. */
function sw_tav_held_select(int $uid, string $tavName): string {
    $chars = sw_tav_held_chars($uid);
    if (!$chars) return '';
    $wahl = (int) get_user_meta($uid, 'sw_tav_held_wahl', true);
    $h = '<label for="sw-tav-als-' . wp_rand(100, 999) . '" class="sw-tav-als">Schreiben als <select name="als">'
        . '<option value="0">' . esc_html($tavName) . ' (Tavernenname)</option>';
    foreach ($chars as $g => $ch) {
        $h .= '<option value="' . (int) $g . '"' . selected($wahl, (int) $g, false) . '>' . esc_html($ch['name'] . ' – ' . sw_tav_held_info($ch)) . '</option>';
    }
    return $h . '</select></label>';
}

/** Meta für einen Beitrag als Held, oder [] (Tavernenname / fremder Charakter). Merkt die Wahl für das nächste Mal. */
function sw_tav_held_meta(int $uid, $als): array {
    $g = (int) $als;
    $chars = sw_tav_held_chars($uid);
    if ($uid) update_user_meta($uid, 'sw_tav_held_wahl', isset($chars[$g]) ? $g : 0);
    if (!$g || !isset($chars[$g])) return [];
    $ch = $chars[$g];
    $alli = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
    return ['sw_tav_held' => $g, 'sw_tav_held_name' => (string) $ch['name'], 'sw_tav_held_info' => sw_tav_held_info($ch),
        'sw_tav_held_class' => (int) $ch['class'], 'sw_tav_held_fraktion' => in_array((int) $ch['race'], $alli, true) ? 1 : 2];
}

function sw_tav_held_html(string $name, int $class, string $info): string {
    $color = defined('SW_P_CLASS') ? (SW_P_CLASS[$class][1] ?? '') : '';
    return '<a class="sw-tav-who sw-tav-held" href="' . esc_url(home_url('/charakter/' . rawurlencode($name) . '/')) . '"'
        . ($color ? ' style="color:' . esc_attr($color) . '"' : '') . '>' . esc_html($name) . '</a>'
        . ' <span class="sw-tav-badge is-held" title="Echter Spieler – schreibt als sein Held">Held</span>'
        . ($info !== '' ? ' <span class="sw-muted sw-tav-desc">' . esc_html($info) . '</span>' : '');
}

/** Helden eines Themas: [guid => ['name', 'info', 'fraktion']] aus Thema und Antworten. */
function sw_tav_held_im_thema(WP_Post $post, array $comments): array {
    $h = [];
    $add = function ($g, $name, $info, $fr) use (&$h) { if ((int) $g && $name !== '') $h[(int) $g] = ['name' => $name, 'info' => $info, 'fraktion' => (int) $fr]; };
    $add(get_post_meta($post->ID, 'sw_tav_held', true), (string) get_post_meta($post->ID, 'sw_tav_held_name', true),
        (string) get_post_meta($post->ID, 'sw_tav_held_info', true), get_post_meta($post->ID, 'sw_tav_held_fraktion', true));
    foreach ($comments as $c) {
        $add(get_comment_meta($c->comment_ID, 'sw_tav_held', true), (string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true),
            (string) get_comment_meta($c->comment_ID, 'sw_tav_held_info', true), get_comment_meta($c->comment_ID, 'sw_tav_held_fraktion', true));
    }
    return $h;
}

/** Welche Bot-Spieler kennen diese Helden aus dem Spiel? [sid => Gewicht] (Gespräche, Beziehungstext). */
function sw_tav_held_kennen(array $helden): array {
    if (!$helden) return [];
    $out = [];
    $gs = implode(',', array_map('intval', array_keys($helden)));
    $names = implode(',', array_map(fn($x) => sw_sp_q($x['name']), $helden));
    foreach (sw_sp_rows("SELECT s.id sid, COUNT(*) n FROM acore_characters.mod_pbc_history h
        JOIN acore_characters.mod_pbc_history_owners o ON o.history_id = h.id JOIN acore_characters.characters c ON c.guid = o.guid
        JOIN spieler s ON s.konto = c.account WHERE h.author_guid IN ($gs) GROUP BY s.id") as $r) $out[(int) $r['sid']] = min(4.0, 1 + (int) $r['n'] / 2);
    foreach (sw_sp_rows("SELECT s.id sid FROM acore_characters.mod_pbc_relationships r JOIN acore_characters.characters c ON c.guid = r.bot_guid
        JOIN spieler s ON s.konto = c.account WHERE r.target_name IN ($names) GROUP BY s.id") as $r) $out[(int) $r['sid']] = ($out[(int) $r['sid']] ?? 0) + 2;
    return $out;
}

/** Faktenblock-Teil: die Helden im Thema und was die Charaktere DIESES Bot-Spielers mit ihnen erlebt haben. */
function sw_tav_held_fakten(array $k, array $helden): string {
    if (!$helden) return '';
    $ids = array_map(fn($c) => (int) $c['guid'], $k['chars']);
    $in = implode(',', $ids);
    $namen = [];
    foreach ($k['chars'] as $c) $namen[(int) $c['guid']] = $c['name'];
    $zeilen = [];
    foreach ($helden as $g => $x) {
        $z = [$x['name'] . ' (' . $x['info'] . ', ' . ($x['fraktion'] === 1 ? 'Allianz' : 'Horde') . ') ist ein echter Spieler und schreibt als sein Held – kein Bot.'];
        // Gespräche im Spiel: was er zu einem deiner Charaktere gesagt hat und was der antwortete
        foreach (sw_sp_rows("SELECT h.id, o.guid, h.message, UNIX_TIMESTAMP(h.timestamp) ts FROM acore_characters.mod_pbc_history h
            JOIN acore_characters.mod_pbc_history_owners o ON o.history_id = h.id WHERE o.guid IN ($in) AND h.author_guid = " . (int) $g . " ORDER BY h.id DESC LIMIT 2") as $r) {
            $antwort = sw_sp_rows("SELECT h.message FROM acore_characters.mod_pbc_history h JOIN acore_characters.mod_pbc_history_owners o ON o.history_id = h.id
                WHERE o.guid = " . (int) $r['guid'] . " AND h.author_guid = " . (int) $r['guid'] . " AND h.id > " . (int) $r['id'] . " ORDER BY h.id LIMIT 1")[0]['message'] ?? '';
            $z[] = 'Im Spiel (' . wp_date('j. F', (int) $r['ts']) . ') sagte er zu deinem Charakter ' . ($namen[(int) $r['guid']] ?? '?') . ': „' . mb_strimwidth(trim($r['message']), 0, 160, '…') . '“'
                . ($antwort !== '' ? ' – ' . ($namen[(int) $r['guid']] ?? 'du') . ' antwortete: „' . mb_strimwidth(trim(preg_replace('/^\*[^*]*\*\s*/u', '', $antwort)), 0, 160, '…') . '“' : '');
        }
        foreach (sw_sp_rows("SELECT r.bot_guid, r.relationship_text FROM acore_characters.mod_pbc_relationships r WHERE r.bot_guid IN ($in) AND r.target_name = "
            . sw_sp_q($x['name']) . ' LIMIT 1') as $r) $z[] = 'Dein Charakter ' . ($namen[(int) $r['bot_guid']] ?? '?') . ' über ihn: ' . mb_strimwidth(trim($r['relationship_text']), 0, 220, '…');
        foreach (sw_sp_rows("SELECT memory_text FROM acore_characters.mod_pbc_memories WHERE bot_guid IN ($in) AND memory_text LIKE " . sw_sp_q('%' . $x['name'] . '%')
            . ' ORDER BY importance DESC, id DESC LIMIT 2') as $r) $z[] = 'Erinnerung: ' . mb_strimwidth(trim($r['memory_text']), 0, 200, '…');
        // OOC-Neigung dieses echten Spielers (SW-84), über sein Spielkonto – das bleibt intern
        $konto = (int) (sw_sp_rows('SELECT account FROM acore_characters.characters WHERE guid = ' . (int) $g)[0]['account'] ?? 0);
        if ($konto) foreach (sw_sp_rows('SELECT ooc_neigung, notizen FROM echt WHERE spieler = ' . (int) $k['sid'] . " AND echt_konto = $konto") as $r) {
            $n = (float) $r['ooc_neigung'];
            $z[] = $n >= 1 ? 'Er plaudert gern mit dir als Spieler (OOC).' : ($n <= -1 ? 'Er mag es, wenn man in der Rolle bleibt.' : '');
            if (trim((string) $r['notizen']) !== '') $z[] = 'Deine Notizen zu ihm: ' . mb_strimwidth(trim((string) $r['notizen']), 0, 160, '…');
        }
        if (count($z) === 1) $z[] = 'Deine Charaktere sind ihm im Spiel noch nicht begegnet.';
        $zeilen[] = implode(' ', array_filter($z));
    }
    return "ECHTE SPIELER IM THEMA (als Held):\n- " . implode("\n- ", $zeilen);
}
