<?php
/*
 * Funktion „beziehungen“ – Beziehungsnetz der Bots ([sw_beziehungen]).
 * Kanten: mod_pbc_relationships und mod_ollama_chat_relationships (nur Bot ↔ Bot), dazu Gildenzugehörigkeit.
 * Gezeichnet als SVG mit eigenem Kräfte-Layout (theme-sw/features/bots.js), darunter eine barrierearme Liste.
 * Höchstens SW_BZ_MAX Bots (die meistvernetzten). Daten 10 min zwischengespeichert.
 */
defined('ABSPATH') || exit;

const SW_BZ_MAX = 60;
const SW_BZ_LABEL = ['freund' => 'Freund', 'rivale' => 'Rivale', 'bekannt' => 'Flüchtig bekannt'];
/** Gewicht je Art für die Auswahl der Bots im Netz (je Richtung). */
const SW_BZ_WEIGHT = ['freund' => 10, 'bekannt' => 6, 'rivale' => 2];

function sw_bz_n(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}
function sw_bz_rows($db, string $sql): array {
    if (!$db) return [];
    if (function_exists('sw_lm_rows')) return sw_lm_rows($db, $sql);
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}

/** Art einer Beziehung aus dem Text: Treffer gewichten, Verneinung („nicht“, „kein“, „nie“ davor oder „… nicht“ dahinter) dreht die Wirkung, Teil nach „aber/doch/trotzdem“ zählt doppelt. */
function sw_bz_kind(string $t): string {
    static $neg = [
        'misstrau', 'verachte', 'verabscheu', '\bhass', 'hasst', 'abneig', 'eifersücht', 'unausstehlich', 'zwielicht', 'konkurren',
        'rivale', '\bfeind(?!lich)', 'feindlich', 'nervt', 'lügner', 'betrüger', 'feigling', 'aufschneider', 'arrogan', 'überheblich',
        'unwohl', '\bgierig', 'nicht\s+sicher', 'unheimlich', 'bestohlen', 'belogen', 'verzeihen', 'abstand', 'leichtsinnig', 'zweifel', 'keine\s+zeit\s+für', 'groll',
        'distrust', 'hate', 'lied\b',
    ];
    static $pos = [
        'freund(?!lich)', 'kumpel', 'vertrau', 'traust', 'trauen', 'schätz', '\bmag\b', '\bmagst\b', '\bgern\b', 'wertvoll', 'zuverlässig',
        'partner', 'verbündet', 'bewunder', 'geteilt', 'treu', 'kamerad', 'waffenbruder', '\bheld', 'gerettet', 'angenehm', 'in\s+seiner\s+schuld',
        'in\s+ihrer\s+schuld', 'liebst', 'eine[rn]?\s+von\s+uns', 'anständig', 'fähig', 'respekt', 'zählen', 'auf\s+deiner\s+seite', 'trust', 'decent',
    ];
    $t = mb_strtolower($t);
    $score = 0.0;
    foreach ([[$neg, -1], [$pos, 1]] as [$list, $sign]) {
        foreach ($list as $p) {
            if (!preg_match_all('/' . $p . '/u', $t, $m, PREG_OFFSET_CAPTURE)) continue;
            foreach ($m[0] as [$w, $off]) {
                $vor = substr($t, max(0, $off - 40), min($off, 40));
                $nach = substr($t, $off, 60);
                $verneint = preg_match('/\b(nicht|kein\w*|nie|kaum)\b(?:\s+\S+){0,3}\s*$/u', $vor)
                    || preg_match('/^\S*(?:\s+\S+){0,3}?\s+nicht\b/u', $nach);
                // „kaum kennen“ ist keine Verneinung einer Wertung
                $w8 = $sign;
                if ($verneint) $w8 = $sign > 0 ? -0.8 : 0.3;
                if (preg_match('/\b(aber|doch|trotzdem|im\s+gegenteil)\b/u', substr($t, 0, $off))) $w8 *= 2;
                $score += $w8;
            }
        }
    }
    if ($score >= 0.9) return 'freund';
    if ($score <= -0.7) return 'rivale';
    return 'bekannt';
}

function sw_bz_bot_url(string $name): string {
    if (function_exists('sw_sw_on') && sw_sw_on('steckbriefe')) return add_query_arg('bot', rawurlencode($name), home_url('/steckbriefe/'));
    return home_url('/charakter/' . rawurlencode($name) . '/');
}

/**
 * Echte Spielerkonten: weder Zufallsbot noch AH-Bot noch Testsuite. Die e2e-Tests legen Konten wie GULD200958C1D80,
 * SMLOGIN005BABEBD0 oder QALIVE007706B070 an (Präfix + Kennung aus Ziffer und mind. 5 weiteren Hex-Zeichen) – über 3000 Stück, die niemand sehen will.
 */
function sw_bz_real_player_sql(string $a = 'a'): string {
    return sw_echt_sql("$a.username")
        . " AND NOT (UPPER($a.username) REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}\$')";
}

/** Eine Zeile der Gesamtübersicht: [guid, name, bot, stufe, volk, klasse, gilde, online, gebiet, logout, bekannte]. */
function sw_bz_roster_pack(array $r, int $bot, int $rels): array {
    $on = (int) $r['online'] ? 1 : 0;
    return [(int) $r['guid'], (string) $r['name'], $bot, (int) $r['level'], (int) $r['race'], (int) $r['class'], (string) ($r['guild'] ?? ''), $on,
        $on && function_exists('sw_p_area') ? sw_p_area((int) $r['zone']) : '', $on ? 0 : (int) $r['logout_time'], $rels];
}

/** Alle Bots (2 min zwischengespeichert) und – nur wenn $players – die echten Spielercharaktere (nie zwischengespeichert). */
function sw_bz_roster(bool $players): array {
    $bots = get_transient('sw_bz_roster');
    $need = !is_array($bots) || $players;
    $db = $need && function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return is_array($bots) ? $bots : [];
    $n = sw_bz_n();
    $sel = "SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.zone, c.logout_time, g.name AS guild
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE c.deleteInfos_Account IS NULL AND ";
    if (!is_array($bots)) {
        $rels = [];
        foreach (sw_bz_rows($db, "SELECT bot_guid AS g, COUNT(*) AS n FROM {$n['char']}.mod_pbc_relationships GROUP BY bot_guid") as $r)
            $rels[(int) $r['g']] = (int) $r['n'];
        foreach (sw_bz_rows($db, "SELECT t.guid AS g, COUNT(*) AS n FROM {$n['char']}.mod_pbc_relationships r
            JOIN {$n['char']}.characters t ON t.name = r.target_name GROUP BY t.guid") as $r)
            $rels[(int) $r['g']] = ($rels[(int) $r['g']] ?? 0) + (int) $r['n'];
        $bots = [];
        foreach (sw_bz_rows($db, $sel . "UPPER(a.username) LIKE 'RNDBOT%'") as $r) $bots[] = sw_bz_roster_pack($r, 1, $rels[(int) $r['guid']] ?? 0);
        set_transient('sw_bz_roster', $bots, 2 * MINUTE_IN_SECONDS);
    }
    $pl = [];
    // Bekanntschaften von Spielern sind privat (siehe „Deine Bekanntschaften“) → hier keine Zahl (-1)
    if ($players) foreach (sw_bz_rows($db, $sel . sw_bz_real_player_sql()) as $r) $pl[] = sw_bz_roster_pack($r, 0, -1);
    mysqli_close($db);
    return array_merge($bots, $pl);
}

/** Abschnitt „Alle Charaktere“: Daten als JSON, Tabelle, Filter und Sortierung baut theme-sw/features/bots.js. */
function sw_bz_roster_html(array $netGuids): string {
    $players = is_user_logged_in();
    $rows = sw_bz_roster($players);
    if (!$rows) return '';
    $nb = count(array_filter($rows, fn($r) => $r[2]));
    $np = count($rows) - $nb;
    $on = count(array_filter($rows, fn($r) => $r[7]));
    $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $h = '<section class="sw-bz-all" id="alle-charaktere" data-src="sw-bz-roster"><h2>Alle Charaktere</h2>'
        . '<p class="sw-muted">' . number_format_i18n($nb) . ' Bots' . ($players ? ' und ' . number_format_i18n($np) . ' Spieler-Charaktere' : '')
        . ', davon ' . number_format_i18n($on) . ' gerade online.'
        . ($players ? '' : ' Spieler-Charaktere siehst du nach dem <a href="' . esc_url(wp_login_url(get_permalink() ?: home_url('/beziehungen/'))) . '">Anmelden</a>.')
        . ' ◎ zeigt einen Bot im Netz oben.</p>';
    $h .= '<form class="sw-sb-filter sw-bz-filter" role="search" onsubmit="return false">'
        . '<label class="is-wide"><span>Name oder Gilde</span><input type="search" name="q" placeholder="z. B. Dalish" autocomplete="off"></label>';
    if ($players) $h .= '<label><span>Art</span><select name="art"><option value="">Alle</option><option value="1">Bots</option><option value="0">Spieler</option></select></label>';
    $h .= '<label><span>Fraktion</span><select name="fraktion"><option value="">Beide</option><option value="a">Allianz</option><option value="h">Horde</option></select></label>'
        . '<label><span>Klasse</span><select name="klasse"><option value="0">Alle</option>';
    $dk = (function_exists('sw_wg_stand') && (int) sw_wg_stand()['stufe'] > 70);   // Todesritter erst mit Wrath of the Lich King (Höchststufe über 70)
    foreach ($cls as $id => [$cn]) if ((int) $id !== 6 || $dk) $h .= '<option value="' . (int) $id . '">' . esc_html($cn) . '</option>';
    $h .= '</select></label><label class="sw-sb-check"><input type="checkbox" name="online" value="1"> nur online</label>'
        . '<label class="sw-sb-check"><input type="checkbox" name="netz" value="1"> nur im Netz</label></form>';
    $th = fn($k, $t, $c = '') => '<th scope="col"' . ($c ? ' class="' . $c . '"' : '') . ' data-k="' . $k . '"><button type="button">' . $t . '</button></th>';
    $h .= '<p class="sw-bz-count sw-muted" aria-live="polite"></p><div class="sw-table-wrap"><table class="sw-table sw-bz-table"><thead><tr>'
        . $th('name', 'Name') . ($players ? $th('art', 'Art', 'is-opt') : '') . $th('level', 'Stufe') . $th('race', 'Volk', 'is-opt')
        . $th('class', 'Klasse') . $th('guild', 'Gilde', 'is-opt') . $th('status', 'Status') . $th('rels', 'Bekannte', 'is-opt')
        . '</tr></thead><tbody></tbody></table></div><p class="sw-bz-morep"><button type="button" class="sw-bz-more" hidden>Weitere zeigen</button></p>'
        . '<noscript><p class="sw-notice">Die Übersicht braucht JavaScript. Alle Bots findest du auch unter <a href="'
        . esc_url(home_url('/steckbriefe/')) . '">Steckbriefe</a>.</p></noscript>';
    $data = ['rows' => $rows, 'net' => array_values(array_map('intval', $netGuids)), 'players' => $players,
        'cls' => array_map(fn($c) => [$c[0], $c[1]], $cls), 'race' => defined('SW_P_RACE') ? SW_P_RACE : [],
        'ally' => defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11],
        'sb' => function_exists('sw_sw_on') && sw_sw_on('steckbriefe') ? home_url('/steckbriefe/') : '',
        'ch' => home_url('/charakter/'), 'gi' => home_url('/gilde/')];
    $h .= '<script type="application/json" id="sw-bz-roster">' . wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>';
    return $h . '</section>';
}

/** Rohdaten (ohne URLs, die vom Besucher abhängen). */
function sw_bz_data(): array {
    $c = get_transient('sw_bz_data');
    if (is_array($c)) return $c;
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return [];
    $n = sw_bz_n();
    $bot = fn($x, $a) => "UPPER($a.username) LIKE 'RNDBOT%' AND $x.deleteInfos_Account IS NULL";
    $bots = [];
    $note = function (array $r, string $p) use (&$bots) {
        $g = (int) $r[$p . 'guid'];
        if (!isset($bots[$g])) $bots[$g] = ['guid' => $g, 'name' => $r[$p . 'name'], 'class' => (int) $r[$p . 'class'], 'race' => (int) $r[$p . 'race'],
            'level' => (int) $r[$p . 'level'], 'rel' => 0, 'w' => 0, 'interesting' => 0];
        return $g;
    };
    // Bot-Bot-Beziehungen (gerichtet)
    $rels = [];
    $sel = 'b.guid AS bguid, b.name AS bname, b.class AS bclass, b.race AS brace, b.level AS blevel,
            t.guid AS tguid, t.name AS tname, t.class AS tclass, t.race AS trace, t.level AS tlevel';
    $rows = array_merge(
        sw_bz_rows($db, "SELECT $sel, r.relationship_text AS txt FROM {$n['char']}.mod_pbc_relationships r
            JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['auth']}.account ba ON ba.id = b.account
            JOIN {$n['char']}.characters t ON t.name = r.target_name JOIN {$n['auth']}.account ta ON ta.id = t.account
            WHERE " . $bot('b', 'ba') . ' AND ' . $bot('t', 'ta') . ' AND b.guid <> t.guid'),
        sw_bz_rows($db, "SELECT $sel, r.description AS txt FROM {$n['char']}.mod_ollama_chat_relationships r
            JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['auth']}.account ba ON ba.id = b.account
            JOIN {$n['char']}.characters t ON t.guid = r.other_guid JOIN {$n['auth']}.account ta ON ta.id = t.account
            WHERE " . $bot('b', 'ba') . ' AND ' . $bot('t', 'ta') . ' AND b.guid <> t.guid')
    );
    foreach ($rows as $r) {
        $a = $note($r, 'b');
        $b = $note($r, 't');
        $txt = function_exists('sw_lm_fix_text') ? sw_lm_fix_text((string) $r['txt']) : (string) $r['txt'];
        $kind = sw_bz_kind($txt);
        $rels[] = ['s' => $a, 't' => $b, 'kind' => $kind];
        $bots[$a]['rel']++;
        $bots[$b]['rel']++;
        $bots[$a]['w'] += SW_BZ_WEIGHT[$kind];
        $bots[$b]['w'] += SW_BZ_WEIGHT[$kind];
    }
    // Bots mit Tagebuch oder Erinnerungen als Gilden-Kandidaten
    foreach (sw_bz_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE " . $bot('c', 'a') . " AND c.guid IN (SELECT bot_guid FROM {$n['char']}.mod_pbc_chronicle UNION SELECT bot_guid FROM {$n['char']}.mod_pbc_memories)") as $r) {
        $g = $note($r, '');
        $bots[$g]['interesting'] = 1;
    }
    $members = [];
    $guilds = [];
    if ($bots) {
        $ids = implode(',', array_map('intval', array_keys($bots)));
        foreach (sw_bz_rows($db, "SELECT gm.guid, g.guildid, g.name FROM {$n['char']}.guild_member gm JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
            WHERE gm.guid IN ($ids)") as $r) {
            $members[(int) $r['guid']] = (int) $r['guildid'];
            $guilds[(int) $r['guildid']] = ['id' => (int) $r['guildid'], 'name' => $r['name']];
        }
    }
    mysqli_close($db);
    $gcount = array_count_values($members);
    // Rangfolge nach Art gewichtet (SW_BZ_WEIGHT): Freunde und Bekannte vor Rivalen, sonst füllen Schlachtfeld-Rivalen das Netz (SW-7).
    // Gildenanteil höchstens 4,5 – ein Bot mit einem Freund steht vor allen nur über die Gilde verbundenen.
    foreach ($bots as $g => &$b) {
        $gid = $members[$g] ?? 0;
        $b['guild'] = $gid;
        $b['score'] = $b['w'] + ($gid && ($gcount[$gid] ?? 0) >= 2 ? 1 + min(3, $gcount[$gid] / 4) : 0) + $b['interesting'] * 0.5;
    }
    unset($b);
    $bots = array_filter($bots, fn($b) => $b['score'] >= 1);
    uasort($bots, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));
    $bots = array_slice($bots, 0, SW_BZ_MAX, true);
    // Gilden nur, wenn mindestens zwei gewählte Bots darin sind
    $inG = [];
    foreach ($bots as $g => $b) if ($b['guild']) $inG[$b['guild']][] = $g;
    $inG = array_filter($inG, fn($l) => count($l) >= 2);
    foreach ($bots as $g => &$b) if (!isset($inG[$b['guild']])) $b['guild'] = 0;
    unset($b);
    // Bots ohne jede Kante fallen weg
    $rels = array_values(array_filter($rels, fn($r) => isset($bots[$r['s']], $bots[$r['t']])));
    $hasRel = [];
    foreach ($rels as $r) { $hasRel[$r['s']] = 1; $hasRel[$r['t']] = 1; }
    $bots = array_filter($bots, fn($b) => $b['guild'] || isset($hasRel[$b['guid']]));
    $out = ['bots' => array_values($bots), 'rels' => $rels, 'guilds' => array_values(array_intersect_key($guilds, $inG))];
    set_transient('sw_bz_data', $out, 10 * MINUTE_IN_SECONDS);
    return $out;
}

add_shortcode('sw_beziehungen', function () {
    if (function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-bots', sw_sw_asset('bots.css'), [], null);
        wp_enqueue_script('sw-bots', sw_sw_asset('bots.js'), [], null, true);
    }
    $d = sw_bz_data();
    $h = '<div class="sw-bz">';
    $h .= '<p class="sw-lead">Wer kennt wen? Die Bots merken sich, wem sie begegnet sind – manche werden Freunde, andere können sich nicht ausstehen. '
        . 'Dazu kommen ihre Gilden.</p>';
    $h .= '<details class="sw-bz-how"><summary>Wie entstehen Beziehungen?</summary><ul>'
        . '<li><b class="is-freund">Freunde</b> sind oft und lange zusammen unterwegs – in einer Gruppe, im Dungeon oder in derselben Gilde.</li>'
        . '<li><b class="is-bekannt">Flüchtig bekannt</b> wird man nach ein paar gemeinsamen Stunden, im Gasthaus oder Seite an Seite beim Questen.</li>'
        . '<li><b class="is-rivale">Rivalen</b> kommen aus verschiedenen Fraktionen und treffen auf Schlachtfeldern oder in der Arena immer wieder aufeinander.</li>'
        . '<li>Ohne Kontakt verblasst jede Beziehung wieder. Manche Bots erzählen auch selbst, was sie von anderen halten.</li></ul></details>';
    // Daten gelesen, aber noch keine Beziehung und keine gemeinsame Gilde: Bild statt Hinweis (Datenbank weg: weiter der Hinweis)
    if (isset($d['bots']) && !$d['bots'] && function_exists('sw_leer')) return $h . sw_leer('beziehungen') . '</div>';
    if (empty($d['bots'])) return $h . '<p class="sw-notice">Noch hat sich niemand angefreundet. Schau bald wieder vorbei.</p></div>';
    $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $byId = [];
    foreach ($d['bots'] as $b) $byId[$b['guid']] = $b;
    $gName = [];
    foreach ($d['guilds'] as $g) $gName[$g['id']] = $g['name'];

    // Beziehungen je Paar zusammenfassen (Rivale > Freund > bekannt)
    $prio = ['rivale' => 3, 'freund' => 2, 'bekannt' => 1];
    $pairs = [];
    foreach ($d['rels'] as $r) {
        $k = min($r['s'], $r['t']) . '-' . max($r['s'], $r['t']);
        if (!isset($pairs[$k]) || $prio[$r['kind']] > $prio[$pairs[$k]['kind']]) $pairs[$k] = ['s' => $r['s'], 't' => $r['t'], 'kind' => $r['kind']];
    }
    $deg = [];
    foreach ($pairs as $p) { $deg[$p['s']] = ($deg[$p['s']] ?? 0) + 1; $deg[$p['t']] = ($deg[$p['t']] ?? 0) + 1; }

    $nodes = $edges = [];
    foreach ($d['bots'] as $b) {
        $label = $b['name'] . ' – Stufe ' . $b['level'] . ' ' . (defined('SW_P_RACE') ? (SW_P_RACE[$b['race']] ?? '') : '') . ' ' . ($cls[$b['class']][0] ?? '')
            . ($b['guild'] ? ', <' . $gName[$b['guild']] . '>' : '');
        $nodes[] = ['id' => 'b' . $b['guid'], 'kind' => 'bot', 'name' => $b['name'], 'label' => $label, 'url' => sw_bz_bot_url($b['name']),
            'color' => $cls[$b['class']][1] ?? '#cccccc', 'deg' => $deg[$b['guid']] ?? 0, 'rel' => $deg[$b['guid']] ?? 0];
        if ($b['guild']) $edges[] = ['s' => 'b' . $b['guid'], 't' => 'g' . $b['guild'], 'kind' => 'gilde', 'title' => $b['name'] . ' gehört zu <' . $gName[$b['guild']] . '>'];
    }
    foreach ($d['guilds'] as $g) {
        $nodes[] = ['id' => 'g' . $g['id'], 'kind' => 'guild', 'name' => $g['name'], 'label' => 'Gilde <' . $g['name'] . '>',
            'url' => home_url('/gilde/' . rawurlencode($g['name']) . '/')];
    }
    foreach ($pairs as $p) {
        $edges[] = ['s' => 'b' . $p['s'], 't' => 'b' . $p['t'], 'kind' => $p['kind'],
            'title' => $byId[$p['s']]['name'] . ' und ' . $byId[$p['t']]['name'] . ': ' . SW_BZ_LABEL[$p['kind']]];
    }

    // Angemeldet: eigene Charaktere und die Bots, die sie kennen (nur in dieser Ansicht, nie zwischengespeichert)
    $mineBox = '';
    if (is_user_logged_in() && function_exists('sw_sb_my_rels') && function_exists('sw_sb_db') && ($sdb = sw_sb_db())) {
        try {
            $mine = sw_sb_my_chars($sdb);
            $my = $mine ? sw_sb_my_rels($sdb) : [];
            $have = array_flip(array_column($nodes, 'id'));
            $li = [];
            foreach ($my as $mr) {
                $b = $mr['bot'];
                $bid = 'b' . (int) $b['guid'];
                if (!isset($have[$bid])) {
                    $nodes[] = ['id' => $bid, 'kind' => 'bot', 'name' => $b['name'], 'label' => $b['name'] . ' – Stufe ' . (int) $b['level'],
                        'url' => sw_bz_bot_url((string) $b['name']), 'color' => $cls[(int) $b['class']][1] ?? '#cccccc', 'deg' => 1, 'rel' => 1];
                    $have[$bid] = 1;
                }
                $mn = sw_sb_me_node($mine[$mr['me']]);
                if (!isset($have[$mn['id']])) { $nodes[] = $mn; $have[$mn['id']] = 1; }
                $edges[] = ['s' => $bid, 't' => $mn['id'], 'kind' => $mr['kind'], 'title' => $b['name'] . ' und dein Charakter ' . $mr['me'] . ': ' . SW_BZ_LABEL[$mr['kind']]];
                $li[] = '<li class="is-' . esc_attr($mr['kind']) . '"><a href="' . esc_url(sw_bz_bot_url((string) $b['name'])) . '">' . esc_html($b['name']) . '</a> – '
                    . esc_html(SW_BZ_LABEL[$mr['kind']]) . ' von <a href="' . esc_url(home_url('/charakter/' . rawurlencode($mr['me']) . '/')) . '">' . esc_html($mr['me']) . '</a></li>';
            }
            if ($mine) {
                $mineBox = '<section class="sw-bz-mine"><h2>Deine Bekanntschaften</h2>'
                    . ($li ? '<p class="sw-muted">Nur du siehst das. Deine Charaktere sind im Netz blau umrandet.</p><ul>' . implode('', $li) . '</ul>'
                        : '<p class="sw-muted">Noch kennt keiner der Bots deine Charaktere näher. Sprich mit ihnen – in der Gruppe, im Flüsterchat oder in der Taverne.</p>')
                    . '</section>';
            }
        } catch (Throwable $e) {
            error_log('[beziehungen] eigene: ' . $e->getMessage());
        }
        mysqli_close($sdb);
    }
    $h .= $mineBox;

    $cnt = ['freund' => 0, 'bekannt' => 0, 'rivale' => 0];
    foreach ($pairs as $p) $cnt[$p['kind']]++;
    $gEdges = count(array_filter($edges, fn($e) => $e['kind'] === 'gilde'));
    $h .= '<section class="sw-bz-stage" aria-label="Beziehungsnetz">';
    $h .= '<div class="sw-bz-bar"><p class="sw-bz-sum"><b>' . number_format_i18n(count($d['bots'])) . '</b> Bots im Netz</p>'
        . '<div class="sw-bz-chips" data-for="sw-bz-data" role="group" aria-label="Im Netz zeigen">';
    $chip = fn($k, $t, $n, $on = true) => '<button type="button" class="is-' . $k . '" data-k="' . $k . '" aria-pressed="' . ($on ? 'true' : 'false') . '"><i aria-hidden="true"></i>'
        . $t . ' <span>' . number_format_i18n($n) . '</span></button>';
    if ($cnt['freund']) $h .= $chip('freund', 'Freunde', $cnt['freund']);
    if ($cnt['bekannt']) $h .= $chip('bekannt', 'Bekannte', $cnt['bekannt']);
    if ($cnt['rivale']) $h .= $chip('rivale', 'Rivalen', $cnt['rivale']);
    if ($gEdges) $h .= $chip('gilde', 'Gilden', count($d['guilds']));
    $h .= '</div></div>';
    $h .= '<div class="sw-bz-wrap" data-src="sw-bz-data"><p class="sw-bz-hint">Tippe auf einen Bot: Seine Beziehungen leuchten auf, ein zweites Tippen öffnet den Steckbrief. '
        . 'Die Knöpfe oben blenden Arten ein und aus. Punkte lassen sich verschieben, zoomen geht mit + und − oder Strg + Mausrad – beim Zoomen erscheinen weitere Namen.</p></div>';
    $h .= '<script type="application/json" id="sw-bz-data">' . wp_json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>';
    $h .= '<ul class="sw-bz-legend" aria-label="Legende"><li><i class="is-dot" aria-hidden="true"></i>Farbe = Klasse, Größe = Zahl der Beziehungen</li>'
        . '<li><i class="is-guild-node" style="background:#E2B04A" aria-hidden="true"></i>Gilde</li>' . ($mineBox !== '' ? '<li><i class="is-me" aria-hidden="true"></i>dein Charakter</li>' : '')
        . '</ul></section>';

    // Gesamtübersicht aller Bots (und angemeldet: Spieler)
    $h .= sw_bz_roster_html(array_column($d['bots'], 'guid'));

    // Barrierearme Liste: jeder Bot im Netz mit seinen Verbindungen (zugeklappt)
    $h .= '<details class="sw-bz-conn"><summary><h2>Alle Verbindungen im Netz</h2></summary><p class="sw-muted">' . number_format_i18n(count($d['bots'])) . ' Bots, ' . number_format_i18n(count($pairs))
        . ' Bekanntschaften, ' . number_format_i18n(count($d['guilds'])) . ' Gilden.</p><ul class="sw-bz-list">';
    $list = $d['bots'];
    usort($list, fn($a, $b) => strcmp($a['name'], $b['name']));
    foreach ($list as $b) {
        $color = $cls[$b['class']][1] ?? '#ccc';
        $h .= '<li><a href="' . esc_url(sw_bz_bot_url($b['name'])) . '" style="color:' . esc_attr($color) . '">' . esc_html($b['name']) . '</a> '
            . '<span class="sw-muted">Stufe ' . (int) $b['level'] . ' ' . esc_html($cls[$b['class']][0] ?? '') . '</span>';
        $sub = [];
        if ($b['guild']) $sub[] = '<li>Gilde <a href="' . esc_url(home_url('/gilde/' . rawurlencode($gName[$b['guild']]) . '/')) . '">&lt;' . esc_html($gName[$b['guild']]) . '&gt;</a></li>';
        foreach ($pairs as $p) {
            if ($p['s'] !== $b['guid'] && $p['t'] !== $b['guid']) continue;
            $o = $byId[$p['s'] === $b['guid'] ? $p['t'] : $p['s']];
            $sub[] = '<li class="is-' . esc_attr($p['kind']) . '">' . esc_html(SW_BZ_LABEL[$p['kind']]) . ': <a href="' . esc_url(sw_bz_bot_url($o['name'])) . '">'
                . esc_html($o['name']) . '</a></li>';
        }
        $h .= '<ul>' . implode('', $sub) . '</ul></li>';
    }
    return $h . '</ul></details></div>';
});
