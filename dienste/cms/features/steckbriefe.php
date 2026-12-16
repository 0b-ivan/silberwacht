<?php
/*
 * Funktion „steckbriefe“ – Bot-Steckbriefe & Bot des Tages.
 *   [sw_steckbriefe]  Übersicht (Suche/Filter) und Detailansicht ?bot=<Name>
 *   Lebensgeschichten per KI (OpenRouter, Textmodell SW_LLM_OR_MODEL) – nur per Cron oder für Admins auf Knopfdruck,
 *   dauerhaft in der Tabelle {prefix}sw_sb_story. Bilder (20.11.2026): Ein KI-Porträt gibt es nur, wenn es gewählt ist – beim Bot
 *   des Tages über „Neue Funktionen“ → Bot-Steckbriefe → „KI-Porträt“ (Option sw_sb_bildquelle = ki), bei einzelnen
 *   Steckbriefen über den Haken „mit KI-Porträt“ beim Neuschreiben. Sonst (und wenn die KI kein Bild liefert) malt
 *   features/portraet.php automatisch ein Porträt nach dem 3D-Modell („Aus dem 3D-Viewer“).
 *   Kasten „Bot des Tages“ auf der Startseite (nur wenn sw_sw_on('steckbriefe')).
 *   WP-CLI: wp sw-steckbriefe bot-des-tages [--neu] [--ohne-bild]  ·  wp sw-steckbriefe geschichte <Name>
 *           wp sw-steckbriefe portraet [--neu] [--datei=<png> [--probe=<jpg>]]  ·  wp option update sw_sb_bildquelle ki|3d
 * Datenschutz: nur Bots (RNDBOT-Konten). Namen echter Spieler werden in allen Texten durch „ein Abenteurer“ ersetzt.
 */
defined('ABSPATH') || exit;

require_once __DIR__ . '/portraet.php'; // Porträt aus dem 3D-Modellbetrachter (Bot des Tages ohne KI-Bild)

const SW_SB_DB_VER = 2; // 2: Spalte extra (Wesen, denkwürdige Tage, Beziehungen – von der KI nacherzählt)
const SW_SB_STORIES_PER_DAY = 40; // zusätzliche Steckbrief-Texte pro Tag (Cron, höchstens 3 je Stunde), neben dem Bot des Tages
const SW_SB_ALLIANCE = [1, 3, 4, 7, 11];
const SW_SB_PERS = [
    'ANCIENT_WISE_ONE' => 'Uralter Weiser', 'BARD' => 'Barde', 'CASUAL' => 'Gemütlicher Abenteurer', 'CHEF' => 'Koch mit Leib und Seele',
    'CONSPIRACY_THEORIST' => 'Verschwörungsfreund', 'EDGE_LORD' => 'Finsterer Grübler', 'FANATIC' => 'Eiferer', 'FLIRT' => 'Charmeur',
    'FOOL' => 'Tollpatsch', 'GAMER' => 'Zahlenfuchs', 'GLITCHED_AI' => 'Verwirrter Automat', 'GOBLIN_MERCHANT' => 'Goblinhafter Krämer',
    'GRUMPY_VETERAN' => 'Grantiger Veteran', 'HEROIC_LEADER' => 'Heldenhafter Anführer', 'HYPE_MAN' => 'Großmaul mit Begeisterung',
    'JOLLY_BEER_LOVER' => 'Fröhlicher Zecher', 'LONE_WOLF' => 'Einzelgänger', 'LOOTGOBLIN' => 'Schatzjäger', 'MENTOR' => 'Lehrmeister',
    'NPC_IMPERSONATOR' => 'Selbsternannter Questgeber', 'PARANOID' => 'Misstrauischer Geist', 'PIRATE' => 'Pirat', 'POET' => 'Dichter',
    'PVP_HARDCORE' => 'Kampfhahn', 'RAGER' => 'Hitzkopf', 'RAIDER' => 'Schlachtzugsveteran', 'ROLEPLAYER' => 'Geschichtenweber',
    'SCHOLAR' => 'Gelehrter', 'STONER' => 'Tiefenentspannter', 'TRADER' => 'Händler', 'TRICKSTER' => 'Schelm',
    'WANNABE_VILLAIN' => 'Möchtegern-Bösewicht', 'YOUNG_APPRENTICE' => 'Junger Lehrling',
];

/**
 * Wesen in Worten, wie ein Bekannter es erzählen würde – statt der Sprechanweisung des Chat-Moduls.
 * {n} = Name, {er} = er/sie, {ihn} = ihn/sie. Dient als Fakt für die KI und als Ersatz, solange nichts nacherzählt ist.
 */
const SW_SB_WESEN = [
    'ANCIENT_WISE_ONE' => '{n} wirkt älter als die Berge und antwortet gern in Rätseln – wer genau hinhört, findet darin oft einen klugen Rat.',
    'BARD' => '{n} hat immer ein Lied auf den Lippen und macht aus fast allem einen Reim – manchmal anstrengend, aber nie langweilig.',
    'CASUAL' => '{n} nimmt das Leben gelassen: ein bisschen erkunden, ein paar Aufträge erledigen, Hauptsache, es macht Freude.',
    'CHEF' => '{n} denkt am liebsten ans Essen – ob nach der Schlacht oder auf der Wanderung, am Ende landet {er} doch beim nächsten Eintopf.',
    'CONSPIRACY_THEORIST' => '{n} wittert hinter allem eine Verschwörung und erzählt die wildesten Geschichten, als wären sie längst bewiesen.',
    'EDGE_LORD' => '{n} gibt sich gern finster und grüblerisch und macht aus jeder Kleinigkeit ein düsteres Drama.',
    'FANATIC' => '{n} glüht für die eigene Sache – wer {ihn} auf die Fraktion anspricht, sollte Zeit mitbringen.',
    'FLIRT' => '{n} hat für jeden ein charmantes Wort übrig, ganz gleich, ob gerade ein Oger angreift.',
    'FOOL' => '{n} ist etwas tollpatschig und versteht manches falsch, dafür aber herzlich, neugierig und mit Begeisterung bei der Sache.',
    'GAMER' => '{n} rechnet gern alles durch – welche Klinge am härtesten trifft und welcher Weg der schnellste ist. Zeit verschwenden mag {er} gar nicht.',
    'GLITCHED_AI' => '{n} wirkt manchmal, als hätte ein Gnomenapparat einen Kurzschluss: Die Sätze kommen bruchstückhaft und mit merkwürdigem Knistern.',
    'GOBLIN_MERCHANT' => '{n} denkt wie ein Goblinhändler: Jede Begegnung ist ein mögliches Geschäft, und Gold riecht {er} auf hundert Schritt.',
    'GRUMPY_VETERAN' => '{n} ist ein grantiger alter Haudegen, für den früher alles besser war – doch wenn es ernst wird, ist auf {ihn} Verlass.',
    'HEROIC_LEADER' => '{n} ist eine geborene Anführernatur und hält bei jeder Gelegenheit eine flammende Rede für die eigene Fraktion.',
    'HYPE_MAN' => '{n} ist für alles Feuer und Flamme – in den Erzählungen wird selbst ein gewöhnlicher Wolf zur Legende.',
    'JOLLY_BEER_LOVER' => '{n} ist ein fröhlicher Zecher, lacht laut und gern und hat meist einen Krug in Reichweite.',
    'LONE_WOLF' => '{n} ist ein Einzelgänger, sagt nur das Nötigste und zieht lieber allein los.',
    'LOOTGOBLIN' => '{n} hat stets ein Auge auf seltene Beute und kennt jedes Gerücht über verborgene Schätze.',
    'MENTOR' => '{n} erklärt geduldig und hilft Neulingen gern – ein Lehrmeister, wie man ihn sich wünscht.',
    'NPC_IMPERSONATOR' => '{n} spielt gern den Auftraggeber und hat für jeden, der vorbeikommt, eine kleine Aufgabe parat.',
    'PARANOID' => '{n} traut niemandem und fühlt sich ständig beobachtet – hinter jedem Busch könnte ein Spion stecken.',
    'PIRATE' => '{n} redet wie ein waschechter Pirat, mit viel „Arrr!“ und wenig Respekt vor Landratten.',
    'POET' => '{n} ist eine Dichterseele und spricht in feinen, manchmal rätselhaften Bildern.',
    'PVP_HARDCORE' => '{n} ist ein Kampfhahn, der keinem Duell aus dem Weg geht und am liebsten von Schlachtfeldern erzählt.',
    'RAGER' => '{n} ist ein Hitzkopf, der schnell aufbraust – über Kleinigkeiten, über das Wetter, über alles.',
    'RAIDER' => '{n} hat schon viele mächtige Gegner gesehen und redet über kluge Taktik, bis die Fackeln ausgehen.',
    'ROLEPLAYER' => '{n} lebt ganz in den alten Geschichten Azeroths und flicht gern Sagen und Legenden ins Gespräch.',
    'SCHOLAR' => '{n} ist ein Gelehrter durch und durch, voller Wissen und mit einer Vorliebe für gründliche Erklärungen.',
    'STONER' => '{n} ist tiefenentspannt – so schnell bringt {ihn} nichts aus der Ruhe.',
    'TRADER' => '{n} ist ein geschickter Händler, der immer weiß, wo man günstig kauft und teuer verkauft.',
    'TRICKSTER' => '{n} ist ein Schelm mit spitzer Zunge, der andere gern ein wenig an der Nase herumführt.',
    'WANNABE_VILLAIN' => '{n} gibt sich als finsterer Schurke mit großen Plänen – ganz ernst nehmen muss man das nicht.',
    'YOUNG_APPRENTICE' => '{n} ist noch jung und unerfahren, aber wissbegierig und stellt mehr Fragen, als andere beantworten können.',
];

function sw_sb_wesen(array $c): string {
    $t = SW_SB_WESEN[(string) ($c['personality'] ?? '')] ?? '';
    if ($t === '') return '';
    $she = (int) ($c['gender'] ?? 0) === 1;
    return strtr($t, ['{n}' => (string) $c['name'], '{er}' => $she ? 'sie' : 'er', '{ihn}' => $she ? 'sie' : 'ihn']);
}

/** Von der KI nacherzählte Teile (wesen, erlebnisse[], beziehungen{Name: Satz}) einer gespeicherten Geschichte. */
function sw_sb_extra(?array $row): array {
    $x = $row ? json_decode((string) ($row['extra'] ?? ''), true) : null;
    return is_array($x) ? $x : [];
}

// ---------------------------------------------------------------- Grundlagen
function sw_sb_n(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}
function sw_sb_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}
function sw_sb_rows($db, string $sql): array {
    if (!$db) return [];
    if (function_exists('sw_lm_rows')) return sw_lm_rows($db, $sql);
    $res = @mysqli_query($db, $sql);
    $out = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) $out[] = $r;
    return $out;
}
function sw_sb_fix(string $s): string {
    return function_exists('sw_lm_fix_text') ? sw_lm_fix_text($s) : $s;
}
function sw_sb_bot_sql(string $a = 'a'): string {
    return "UPPER($a.username) LIKE 'RNDBOT%'";
}
function sw_sb_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_sb_story';
}
function sw_sb_url(string $bot = ''): string {
    $u = home_url('/steckbriefe/');
    return $bot === '' ? $u : add_query_arg('bot', rawurlencode($bot), $u);
}
function sw_sb_class_name(int $c): string {
    return defined('SW_P_CLASS') ? (string) (SW_P_CLASS[$c][0] ?? '') : '';
}
function sw_sb_class_color(int $c): string {
    return defined('SW_P_CLASS') ? (string) (SW_P_CLASS[$c][1] ?? '#ccc') : '#ccc';
}
function sw_sb_race_name(int $r): string {
    return defined('SW_P_RACE') ? (string) (SW_P_RACE[$r] ?? '') : '';
}
function sw_sb_faction(int $race): string {
    return in_array($race, SW_SB_ALLIANCE, true) ? 'Allianz' : 'Horde';
}
function sw_sb_pers_label(string $key): string {
    return SW_SB_PERS[$key] ?? ucfirst(strtolower(str_replace('_', ' ', $key)));
}
function sw_sb_name_span(array $c): string {
    return '<span style="color:' . esc_attr(sw_sb_class_color((int) $c['class'])) . '">' . esc_html($c['name']) . '</span>';
}
function sw_sb_meta_line(array $c): string {
    return 'Stufe ' . (int) $c['level'] . ' ' . sw_sb_race_name((int) $c['race']) . ' ' . sw_sb_class_name((int) $c['class']);
}

// ---------------------------------------------------------------- Ruhestand und Neulinge (Tabellen sw_bot_ruhestand / sw_bot_neuling)
const SW_SB_NEU_TAGE = 30; // so lange heißt ein Neuling „Neu in Azeroth“

/** Ruhestand-Status eines Bots: ['art' => ruhestand|rueckkehr|neuling, 'seit' => Unix-Zeit, 'stunden' => int] oder null (auch ohne Tabellen). */
function sw_sb_status($db, int $guid): ?array {
    if (!$db || $guid <= 0) return null;
    $n = sw_sb_n();
    $r = sw_sb_rows($db, "SELECT aktiv, seit, zurueck, played FROM {$n['char']}.sw_bot_ruhestand WHERE guid = $guid LIMIT 1");
    if ($r && (int) $r[0]['aktiv'] === 1) return ['art' => 'ruhestand', 'seit' => (int) $r[0]['seit'], 'stunden' => (int) round((int) $r[0]['played'] / 3600)];
    if ($r && (int) $r[0]['zurueck'] > 0) return ['art' => 'rueckkehr', 'seit' => (int) $r[0]['zurueck'], 'stunden' => 0];
    $q = sw_sb_rows($db, "SELECT seit, platziert FROM {$n['char']}.sw_bot_neuling WHERE guid = $guid LIMIT 1");
    $seit = $q ? ((int) $q[0]['platziert'] ?: (int) $q[0]['seit']) : 0;
    if ($seit > 0 && $seit >= time() - SW_SB_NEU_TAGE * DAY_IN_SECONDS) return ['art' => 'neuling', 'seit' => $seit, 'stunden' => 0];
    return null;
}

/** Feste Zeile zum Status (keine KI): „Im Ruhestand seit … – nach N Stunden Abenteuer“ bzw. „Neu in Azeroth seit …“. */
function sw_sb_status_text(?array $st): string {
    if (!$st) return '';
    $tag = wp_date('j. F Y', (int) $st['seit']);
    if ($st['art'] === 'ruhestand') {
        $h = max(1, (int) $st['stunden']);
        return 'Im Ruhestand seit ' . $tag . ' – nach ' . number_format_i18n($h) . ($h === 1 ? ' Stunde' : ' Stunden') . ' Abenteuer';
    }
    if ($st['art'] === 'rueckkehr') return 'Zurück aus dem Ruhestand seit ' . $tag;
    return 'Neu in Azeroth seit ' . $tag;
}
function sw_sb_status_html(?array $st): string {
    $t = sw_sb_status_text($st);
    return $t === '' ? '' : '<p class="sw-muted sw-sb-status is-' . esc_attr($st['art']) . '">' . esc_html($t) . '</p>';
}

/** Die erfahrensten Bots im Ruhestand (nach Spielzeit) und ihre Gesamtzahl; 10 min zwischengespeichert. */
function sw_sb_veteranen($db, int $limit = 12): array {
    $v = get_transient('sw_sb_veteranen');
    if (is_array($v)) return $v;
    $n = sw_sb_n();
    $rows = sw_sb_rows($db, "SELECT r.guid, r.name, r.race, r.class, r.level, r.played, r.seit FROM {$n['char']}.sw_bot_ruhestand r
        JOIN {$n['char']}.characters c ON c.guid = r.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE r.aktiv = 1 AND " . sw_sb_bot_sql() . " AND c.deleteInfos_Account IS NULL ORDER BY r.played DESC LIMIT " . max(1, $limit));
    $sum = sw_sb_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.sw_bot_ruhestand WHERE aktiv = 1");
    $v = ['liste' => $rows, 'gesamt' => (int) ($sum[0]['n'] ?? count($rows))];
    if ($rows) set_transient('sw_sb_veteranen', $v, 10 * MINUTE_IN_SECONDS);
    return $v;
}

add_action('init', function () {
    if ((int) get_option('sw_sb_db_ver') === SW_SB_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_sb_table() . " (
        guid bigint(20) unsigned NOT NULL,
        name varchar(64) NOT NULL DEFAULT '',
        story text NOT NULL,
        facts_hash char(32) NOT NULL DEFAULT '',
        image_id bigint(20) unsigned NOT NULL DEFAULT 0,
        extra longtext NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (guid)
    ) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_sb_db_ver', SW_SB_DB_VER, false);
}, 5);

// ---------------------------------------------------------------- Datenschutz: Spielernamen
/** Kleingeschriebene Namen echter Spieler (Charaktere auf Nicht-RNDBOT-Konten, Kontonamen, selbst genannte Namen). */
function sw_sb_player_names($db): array {
    $set = get_transient('sw_sb_pnames');
    if (is_array($set) && $set) return $set;
    $n = sw_sb_n();
    $set = [];
    $add = function ($x, int $min = 2) use (&$set) {
        $x = mb_strtolower(trim((string) $x));
        if (mb_strlen($x) >= $min) $set[$x] = 1;
    };
    foreach (sw_sb_rows($db, "SELECT c.name, c.deleteInfos_Name AS dn FROM {$n['char']}.characters c
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account LEFT JOIN {$n['auth']}.account d ON d.id = c.deleteInfos_Account
        WHERE NOT (UPPER(COALESCE(a.username, d.username, '')) LIKE 'RNDBOT%')") as $r) {
        $add($r['name']);
        $add($r['dn']);
    }
    foreach (sw_sb_rows($db, "SELECT username FROM {$n['auth']}.account WHERE UPPER(username) NOT LIKE 'RNDBOT%'") as $r) $add($r['username'], 4);
    // Namen, mit denen sich Spieler im Gespräch vorgestellt haben („ich heiße …“)
    $msgs = array_column(sw_sb_rows($db, "SELECT player_message AS t FROM {$n['char']}.mod_ollama_chat_history"), 't');
    foreach (sw_sb_rows($db, "SELECT h.message AS t FROM {$n['char']}.mod_pbc_history h LEFT JOIN {$n['char']}.characters c ON c.guid = h.author_guid
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account WHERE h.author_guid <> 0 AND NOT (UPPER(COALESCE(a.username, '')) LIKE 'RNDBOT%')") as $r) $msgs[] = $r['t'];
    foreach ($msgs as $t) {
        if (preg_match_all('/(?:ich\s+hei(?:ß|ss|s)e|mein\s+name\s+(?:ist|lautet)|nenn(?:t)?\s+mich)(?:\s+(?:übrigens|uebrigens|eigentlich|einfach|doch|ja|wirklich))*\s+(\p{L}{3,})/iu', sw_sb_fix((string) $t), $m)) {
            foreach ($m[1] as $x) if (!in_array(mb_strtolower($x), ['dich', 'euch', 'sie', 'ihn', 'ihr', 'dir', 'mich', 'uns', 'willkommen', 'nicht', 'auch', 'hier', 'jetzt', 'gerne', 'gern', 'bitte', 'herzlich', 'alle', 'den', 'die', 'der', 'das', 'ein', 'eine', 'einen', 'nur', 'mal', 'was', 'wie'], true)) $add($x, 3);
        }
    }
    if ($set) set_transient('sw_sb_pnames', $set, HOUR_IN_SECONDS);
    return $set;
}

function sw_sb_scrub(string $text, array $set, string $repl = 'ein Abenteurer'): string {
    $text = sw_sb_fix($text);
    $out = (string) preg_replace_callback('/\p{L}[\p{L}\'’]*/u', function ($m) use ($set, $repl) {
        $w = mb_strtolower($m[0]);
        if (isset($set[$w])) return $repl;
        if (preg_match('/^\p{Lu}/u', $m[0]) && preg_match('/^(.{2,}?)(?:\'s|’s|s|es)$/u', $w, $mm) && isset($set[$mm[1]])) return $repl;
        return $m[0];
    }, $text);
    // am Satzanfang groß
    return $repl === 'ein Abenteurer' ? (string) preg_replace('/(^|[.!?…:*]\s+|\n\s*|^\s*["„*]\s*)ein Abenteurer/u', '$1Ein Abenteurer', $out) : $out;
}

function sw_sb_mentions(string $text, array $set): bool {
    return sw_sb_scrub($text, $set, "\x01") !== sw_sb_fix($text);
}

/** Erinnerungen, die nichts Privates oder Technisches enthalten. */
function sw_sb_harmless(string $t): bool {
    return !preg_match('/(echte[nr]?\s+name|telefon|handy|adresse|wohnst|wohne|discord|whatsapp|insta|e-?mail|@|https?:|www\.|\d{4,}|jahre\s+alt|schule|arbeit|job\b|'
        . 'passwort|account|konto|server|\bbot|\bki\b|künstlich|chatgpt|ollama|sex|nackt|kuss|küss|verliebt|heirat|\bbett\b|drogen|politik)/iu', $t);
}

/** Art einer Beziehung aus dem Text (für Farben und Wortwahl). */
function sw_sb_rel_kind(string $t): string {
    if (preg_match('/(nicht\s+traust|misstrau|keine\s+zeit\s+für|verachte|feind|rivale|nervt|ärger|hass|verabscheu|konkurren|eifersücht|abneig|unausstehlich|zwielicht|gefährlich)/iu', $t)) return 'rivale';
    if (preg_match('/(freund|kumpel|vertrau|schätz|\bmag\b|\bgern\b|wertvoll|zuverlässig|eine\s+von\s+uns|einer\s+von\s+uns|partner|gesellschaft|verbündet|bewunder|interessant|teilen)/iu', $t)) return 'freund';
    return 'bekannt';
}
const SW_SB_REL_LABEL = ['freund' => 'Freund', 'rivale' => 'Rivale', 'bekannt' => 'Flüchtig bekannt'];

// ---------------------------------------------------------------- Daten
/** Alle „interessanten“ Bots (Chronik, Erinnerungen oder Beziehungen zu Bots) mit Kennzahlen; 10 min zwischengespeichert. */
function sw_sb_list($db): array {
    $l = get_transient('sw_sb_list');
    if (is_array($l)) return $l;
    $n = sw_sb_n();
    $botT = "JOIN {$n['char']}.characters t ON t.name = r.target_name JOIN {$n['auth']}.account ta ON ta.id = t.account AND " . sw_sb_bot_sql('ta');
    $rows = sw_sb_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, g.name AS guild, p.personality,
            COALESCE(ch.n, 0) AS chapters, COALESCE(m.n, 0) AS memories, COALESCE(ro.n, 0) + COALESCE(ri.n, 0) AS rels
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN (SELECT bot_guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_chronicle GROUP BY bot_guid) ch ON ch.bot_guid = c.guid
        LEFT JOIN (SELECT bot_guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_memories GROUP BY bot_guid) m ON m.bot_guid = c.guid
        LEFT JOIN (SELECT r.bot_guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_relationships r $botT GROUP BY r.bot_guid) ro ON ro.bot_guid = c.guid
        LEFT JOIN (SELECT t.guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_relationships r $botT GROUP BY t.guid) ri ON ri.guid = c.guid
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = c.guid
        WHERE " . sw_sb_bot_sql() . " AND c.deleteInfos_Account IS NULL AND (ch.n IS NOT NULL OR m.n IS NOT NULL OR ro.n IS NOT NULL OR ri.n IS NOT NULL)");
    foreach ($rows as &$r) {
        $r['score'] = 3 * (int) $r['chapters'] + min(10, (int) $r['memories']) + 2 * (int) $r['rels'] + ($r['personality'] ? 1 : 0);
    }
    unset($r);
    usort($rows, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));
    if ($rows) set_transient('sw_sb_list', $rows, 10 * MINUTE_IN_SECONDS);
    return $rows;
}

/** Ein Bot mit allen Fakten (nur RNDBOT, nicht gelöscht) oder null. */
function sw_sb_bot($db, string $name): ?array {
    $n = sw_sb_n();
    $e = mysqli_real_escape_string($db, $name);
    $c = sw_sb_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, c.zone, c.online, g.name AS guild, g.guildid
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        WHERE c.name = '$e' AND " . sw_sb_bot_sql() . " AND c.deleteInfos_Account IS NULL LIMIT 1");
    if (!$c) return null;
    $c = $c[0];
    $g = (int) $c['guid'];
    $set = sw_sb_player_names($db);
    $p = sw_sb_rows($db, "SELECT p.personality, t.prompt FROM {$n['char']}.mod_ollama_chat_personality p
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality_templates t ON t.`key` = p.personality WHERE p.guid = $g LIMIT 1");
    $c['personality'] = $p[0]['personality'] ?? '';
    $c['pers_prompt'] = sw_sb_fix((string) ($p[0]['prompt'] ?? ''));

    // Erinnerungen: unverfängliche zuerst ohne Spielernamen, dann mit ersetzten Namen
    $mem = sw_sb_rows($db, "SELECT memory_text AS t, importance FROM {$n['char']}.mod_pbc_memories WHERE bot_guid = $g
        UNION ALL SELECT memory_text, importance FROM {$n['char']}.mod_ollama_chat_memories WHERE bot_guid = $g
        ORDER BY importance DESC LIMIT 80");
    $clean = $named = [];
    foreach ($mem as $m) {
        $t = trim(sw_sb_fix((string) $m['t']));
        if ($t === '' || mb_strlen($t) > 400 || !sw_sb_harmless($t)) continue;
        if (sw_sb_mentions($t, $set)) $named[] = sw_sb_scrub($t, $set);
        else $clean[] = $t;
    }
    $c['memories'] = array_slice(array_values(array_unique(array_merge($clean, $named))), 0, 6);

    // Beziehungen nur zu Bots – eigene Sicht und was andere über ihn denken
    $rel = [];
    foreach (sw_sb_rows($db, "SELECT t.name, t.class, t.race, t.level, r.relationship_text AS t FROM {$n['char']}.mod_pbc_relationships r
        JOIN {$n['char']}.characters t ON t.name = r.target_name JOIN {$n['auth']}.account ta ON ta.id = t.account
        WHERE r.bot_guid = $g AND " . sw_sb_bot_sql('ta') . " AND t.deleteInfos_Account IS NULL ORDER BY r.updated_at DESC LIMIT 12") as $r) {
        $txt = sw_sb_scrub((string) $r['t'], $set);
        $rel[] = ['dir' => 'out', 'other' => $r, 'text' => $txt, 'kind' => sw_sb_rel_kind($txt)];
    }
    foreach (sw_sb_rows($db, "SELECT t.name, t.class, t.race, t.level, r.description AS t FROM {$n['char']}.mod_ollama_chat_relationships r
        JOIN {$n['char']}.characters t ON t.guid = r.other_guid JOIN {$n['auth']}.account ta ON ta.id = t.account
        WHERE r.bot_guid = $g AND " . sw_sb_bot_sql('ta') . " ORDER BY r.mentions DESC LIMIT 6") as $r) {
        $txt = sw_sb_scrub((string) $r['t'], $set);
        $rel[] = ['dir' => 'out', 'other' => $r, 'text' => $txt, 'kind' => sw_sb_rel_kind($txt)];
    }
    $e2 = mysqli_real_escape_string($db, $c['name']);
    foreach (sw_sb_rows($db, "SELECT b.name, b.class, b.race, b.level, r.relationship_text AS t FROM {$n['char']}.mod_pbc_relationships r
        JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['auth']}.account ba ON ba.id = b.account
        WHERE r.target_name = '$e2' AND " . sw_sb_bot_sql('ba') . " AND b.deleteInfos_Account IS NULL ORDER BY r.updated_at DESC LIMIT 12") as $r) {
        $txt = sw_sb_scrub((string) $r['t'], $set);
        $rel[] = ['dir' => 'in', 'other' => $r, 'text' => $txt, 'kind' => sw_sb_rel_kind($txt)];
    }
    $c['rels'] = $rel;
    // Bot-Bindungen aus Spieldaten (mod-pbc PBC.BotBonds, ohne KI): kurzer Grund in dritter Person, Name => Grund
    $c['grund'] = [];
    foreach (sw_sb_rows($db, "SELECT o.name, b.grund FROM {$n['char']}.mod_pbc_bot_bonds b
        JOIN {$n['char']}.characters o ON o.guid = IF(b.bot_a = $g, b.bot_b, b.bot_a)
        WHERE (b.bot_a = $g OR b.bot_b = $g) AND b.kind > 0 AND b.grund <> '' LIMIT 24") as $r) {
        $c['grund'][(string) $r['name']] = sw_sb_scrub((string) $r['grund'], $set);
    }

    $c['chapters'] = array_map(fn($k) => ['id' => (int) $k['id'], 'chapter' => (int) $k['chapter'],
        'title' => sw_sb_scrub(function_exists('sw_p_title') ? sw_p_title((string) $k['title']) : (string) $k['title'], $set),
        'text' => sw_sb_scrub((string) $k['chapter_text'], $set), 'date' => $k['created_at']],
        sw_sb_rows($db, "SELECT id, chapter, title, chapter_text, created_at FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $g ORDER BY chapter DESC LIMIT 3"));
    $c['zone_name'] = function_exists('sw_p_area') ? sw_p_area((int) $c['zone']) : '';
    return $c;
}

/** Fakten für das Sprachmodell – genau das, was auch im Steckbrief steht. */
function sw_sb_facts(array $c): array {
    $he = (int) $c['gender'] === 1 ? 'weiblich' : 'männlich';
    return [
        'name' => $c['name'], 'geschlecht' => $he, 'volk' => sw_sb_race_name((int) $c['race']), 'klasse' => sw_sb_class_name((int) $c['class']),
        'stufe' => (int) $c['level'], 'fraktion' => sw_sb_faction((int) $c['race']), 'gilde' => $c['guild'] ?: null,
        'zuletzt_gesehen_in' => $c['zone_name'] ?: null,
        'wesen' => sw_sb_wesen($c) ?: null,
        'erinnerungen_in_du_form' => $c['memories'],
        'beziehungen' => array_map(fn($r) => ($r['dir'] === 'out' ? $c['name'] . ' über ' : 'was ' ) . $r['other']['name'] . ($r['dir'] === 'out' ? ' (Du = ' . $c['name'] . '): ' : ' über ' . $c['name'] . ' denkt (Du = ' . $r['other']['name'] . '): ') . mb_strimwidth($r['text'], 0, 240, '…'), $c['rels']),
        'tagebuch' => array_map(fn($k) => 'Kapitel ' . $k['chapter'] . ' „' . $k['title'] . '“: ' . mb_strimwidth($k['text'], 0, 420, '…'), $c['chapters']),
    ];
}

function sw_sb_story_row(int $guid): ?array {
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sw_sb_table() . ' WHERE guid = %d', $guid), ARRAY_A);
    return $r ?: null;
}

/** Lebensgeschichte, Wesen, denkwürdige Tage, Beziehungen (und optional einen englischen Bildprompt) vom Sprachmodell. */
function sw_sb_llm(array $facts, bool $withImage) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_sb', 'sw_z_openrouter() fehlt.');
    $aera = function_exists('sw_z_aera') ? sw_z_aera() : 'Zeit von Classic, Östliche Königreiche und Kalimdor';
    $system = 'Du schreibst Steckbriefe über Bewohner Azeroths (World of Warcraft, ' . $aera . ') auf Deutsch, im Ton einer '
        . 'Rollenspiel-Chronik: bildhaft, warm, mit leichtem Augenzwinkern, in der dritten Person. Strenge Regeln: Verwende ausschließlich '
        . 'die gelieferten Fakten. Erfinde keine neuen Namen, Orte, Taten oder Zahlen. Namen exakt übernehmen. "ein Abenteurer" bleibt anonym '
        . 'und wird nie näher beschrieben. Erinnerungen und Beziehungsnotizen sind in Du-Form aus Sicht einer Figur notiert – erzähle sie in der '
        . 'dritten Person nach, nie in Du-Form. Kein Blick hinter die Kulissen: keine Erwähnung von Bots, KI, Servern, Spielern als Menschen, Technik, '
        . 'Notizen, Einträgen, Erinnerungsspeichern oder Anweisungen; zähle keine Einträge, Kapitel oder Wiederholungen; beschreibe Eigenheiten so, '
        . 'wie ein guter Bekannter von der Figur erzählen würde (z. B. „Thyssa ist etwas tollpatschig, dafür aber herzlich und neugierig.“), '
        . 'nie als Befehl wie „Sprich in Reimen“. Lass Motive weg, die nach einer Endlosschleife klingen (gezählte Wiederholungen, immer gleiche Fragen, '
        . 'Echos, eine Welt wie eine kaputte Spieldose) – erzähl lieber das, was die Figur wirklich erlebt, gesehen und getan hat. '
        . 'Bleib in dieser Zeit: nichts aus späteren Erweiterungen (' . sw_sb_spaeter_text() . '). Passend zur Stufe: eine Figur auf niedriger Stufe '
        . 'ist eine Anfängerin oder ein Anfänger, keine Legende – keine „unzähligen Schlachten“, kein „einer der besten“. Keine Floskeln wie '
        . '„tiefe Narbe in der Seele“; jedes Wort nur einmal, saubere Rechtschreibung (z. B. „Nachtelfenjägerin“). Antworte nur mit JSON.';
    // „Bot über Anderer (…)“ bzw. „was Anderer über Bot denkt (…)“ → Name des anderen
    $rel = array_values(array_unique(array_map(fn($b) => (string) preg_replace('/^(?:was |\S+ über )(\S+).*$/su', '$1', $b), $facts['beziehungen'] ?? [])));
    $user = "Fakten:\n" . wp_json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Antworte mit JSON {'
        . '"wesen": "1 bis 2 Sätze: Wie ist ' . $facts['name'] . ' so? Natürlich erzählt, gern mit einem „dafür aber …“", '
        . '"geschichte": "3 bis 4 Sätze Lebensgeschichte, höchstens 70 Wörter", '
        . '"erlebnisse": ["3 bis 5 denkwürdige Erlebnisse aus Erinnerungen und Tagebuch, je ein anschaulicher Satz in der Vergangenheit, dritte Person; leer, wenn es keine gibt"], '
        . '"beziehungen": {' . ($rel ? '"' . implode('": "ein Satz, wie die beiden zueinander stehen", "', $rel) . '": "…"' : '') . '}'
        . ($withImage ? ', "bild": "englische Beschreibung für ein gemaltes Porträt: Volk, Geschlecht, Klasse, Kleidung/Ausrüstung, Gesichtsausdruck, Umgebung – ohne Namen"' : '')
        . '}.';
    $model = function_exists('sw_z_env') ? sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash') : (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
    $j = sw_z_openrouter(['model' => $model, 'temperature' => 0.8, 'max_tokens' => 3000, 'reasoning' => ['enabled' => false], 'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]], 150);
    if (is_wp_error($j)) return $j;
    $txt = trim((string) preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $out = json_decode($txt, true);
    $story = trim((string) ($out['geschichte'] ?? ''));
    if ($story === '' || mb_strlen($story) > 2000) {
        return new WP_Error('sw_sb_json', 'Antwort unbrauchbar (' . ($j['choices'][0]['finish_reason'] ?? '?') . ', '
            . (int) ($j['usage']['completion_tokens'] ?? 0) . ' Token): ' . mb_substr($txt, 0, 300));
    }
    $clean = fn($t) => trim(mb_substr((string) $t, 0, 600));
    $erl = array_values(array_filter(array_map($clean, is_array($out['erlebnisse'] ?? null) ? $out['erlebnisse'] : []),
        fn($t) => $t !== '' && !preg_match('/\bdu\b|\bdein|wiederhol|spieldose|endlosschleife/iu', $t)));
    $bez = [];
    foreach ((is_array($out['beziehungen'] ?? null) ? $out['beziehungen'] : []) as $k => $v) {
        $v = $clean($v);
        if (in_array((string) $k, $rel, true) && $v !== '' && $v !== '…' && !preg_match('/\bdu\b|\bdein/iu', $v)) $bez[(string) $k] = $v;
    }
    $wesen = $clean($out['wesen'] ?? '');
    return ['story' => $story, 'bild' => trim((string) ($out['bild'] ?? '')),
        'extra' => ['wesen' => preg_match('/\bdu\b|\bdein/iu', $wesen) ? '' : $wesen, 'erlebnisse' => array_slice($erl, 0, 5), 'beziehungen' => $bez]];
}

/** Erzeugt (oder erneuert) die Lebensgeschichte eines Bots und speichert sie. */
function sw_sb_generate($db, string $name, bool $withImage = false) {
    $c = sw_sb_bot($db, $name);
    if (!$c) return new WP_Error('sw_sb_bot', 'Bot nicht gefunden: ' . $name);
    $facts = sw_sb_facts($c);
    $r = sw_sb_llm($facts, $withImage);
    if (is_wp_error($r)) return $r;
    $set = sw_sb_player_names($db);
    $story = sw_sb_scrub($r['story'], $set);
    $extra = $r['extra'] ?? [];
    $extra['wesen'] = sw_sb_scrub((string) ($extra['wesen'] ?? ''), $set);
    $extra['erlebnisse'] = array_map(fn($t) => sw_sb_scrub((string) $t, $set), (array) ($extra['erlebnisse'] ?? []));
    $extra['beziehungen'] = array_map(fn($t) => sw_sb_scrub((string) $t, $set), (array) ($extra['beziehungen'] ?? []));
    $old = sw_sb_story_row((int) $c['guid']);
    $img = (int) ($old['image_id'] ?? 0);
    if ($withImage && $r['bild'] !== '') {
        $id = sw_sb_portrait($r['bild'], 'Porträt ' . $c['name']);
        if (!is_wp_error($id)) $img = (int) $id;
        elseif (class_exists('WP_CLI')) WP_CLI::warning($id->get_error_message());
    }
    global $wpdb;
    $wpdb->replace(sw_sb_table(), ['guid' => (int) $c['guid'], 'name' => $c['name'], 'story' => $story,
        'facts_hash' => md5(wp_json_encode($facts)), 'image_id' => $img, 'extra' => wp_json_encode($extra, JSON_UNESCAPED_UNICODE),
        'created_at' => current_time('mysql')]);
    return ['guid' => (int) $c['guid'], 'name' => $c['name'], 'story' => $story, 'image_id' => $img];
}

/**
 * Ein KI-Porträt (Fantasy-Ölgemälde, ohne Schrift) → Mediathek.
 * $vorlage (24.11.2026): PNG-Brustbild aus dem 3D-Betrachter (features/portraet.php) – dann malt die KI genau diese Figur
 * mit ihrer echten Ausrüstung nach, statt sie nach der Textbeschreibung zu erfinden.
 */
function sw_sb_portrait(string $desc, string $titel, string $vorlage = '') {
    if (!function_exists('sw_z_openrouter') || !function_exists('sw_z_gd_to_media')) return new WP_Error('sw_sb', 'Zeitungs-Helfer fehlen.');
    $model = function_exists('sw_z_env') ? sw_z_env('CMS_NEWS_IMAGE_MODEL', 'google/gemini-2.5-flash-image') : 'google/gemini-2.5-flash-image';
    $desc = preg_replace('/[^\p{L}\p{N}\s,.\-\'()]/u', '', mb_substr($desc, 0, 900));
    $stil = 'World of Warcraft art style, visible brushstrokes, rich warm colours, dramatic candle light, dark painted background. '
        . 'Square composition: the painting fills the whole canvas edge to edge. No text, no letters, no writing, no watermark, '
        . 'no frame, no border, no white margins.';
    if ($vorlage !== '') {
        // Porträts nach Vorlage (24.11.2026, Vergleich auf Live): nano-banana-2.1 malt bei gleichem Preis wie 2.5-flash
        // deutlich sauberer (2.5 zog einen Leuchtrand um die Figur); gemini-3-pro-image noch feiner, kostet ~3,5×.
        $model = function_exists('sw_z_env') ? sw_z_env('CMS_PORTRAET_IMAGE_MODEL', 'google/gemini-nano-banana-2.1') : 'google/gemini-nano-banana-2.1';
        $prompt = 'Paint a fantasy oil painting of the character from the attached 3D game render. The render is the authoritative '
            . 'reference for the character: keep the same race, body shape, face, beard, hair style and hair colour, and exactly the same '
            . 'armour, clothing, colours, shoulder pieces, cloak, belt, bracers and visible weapons. Do not invent, add or remove equipment. '
            . $desc . ' World of Warcraft art style, painterly, visible brushstrokes, rich warm colours. Square composition: the painting '
            . 'fills the whole canvas edge to edge. No text, no letters, no watermark, no frame, no border, no white margins.';
        $inhalt = [['type' => 'text', 'text' => $prompt],
                   ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode($vorlage)]]];
    } else {
        $prompt = 'Fantasy oil painting, head-and-shoulders portrait of ' . $desc . '. ' . $stil;
    }
    $err = null;
    foreach (['', 'Generate an image (do not answer with text only): '] as $prefix) {
        $content = $vorlage !== '' ? $inhalt : $prefix . $prompt;
        if ($vorlage !== '' && $prefix !== '') $content[0]['text'] = $prefix . $prompt;
        $j = sw_z_openrouter(['model' => $model, 'modalities' => ['image', 'text'], 'image_config' => ['aspect_ratio' => '1:1'],
            'messages' => [['role' => 'user', 'content' => $content]]], 240);
        if (is_wp_error($j)) { $err = $j; continue; }
        $url = $j['choices'][0]['message']['images'][0]['image_url']['url'] ?? '';
        if (!preg_match('#^data:image/\w+;base64,(.+)$#s', $url, $m)) { $err = new WP_Error('sw_sb_bild', 'Kein Bild in der Antwort.'); continue; }
        $img = @imagecreatefromstring(base64_decode($m[1]));
        if (!$img) { $err = new WP_Error('sw_sb_bild', 'Bild nicht lesbar.'); continue; }
        $img = sw_sb_rand_weg($img);
        if (imagesx($img) > 900) {
            $s = imagescale($img, 900);
            if ($s) { imagedestroy($img); $img = $s; }
        }
        $id = sw_z_gd_to_media($img, $titel, 86);
        if (!is_wp_error($id)) update_post_meta($id, '_wp_attachment_image_alt', $titel . ' (KI-Bild)');
        return $id;
    }
    return $err;
}

/**
 * Weiße (oder schwarze) Balken am Rand abschneiden und quadratisch zuschneiden (24.11.2026, User: „die weißen Streifen
 * sehen kacke aus“). Das Bildmodell liefert manchmal ein Gemälde mit eingebautem Rand oder Balken oben/unten. Nur sehr
 * helle bzw. reinschwarze, gleichmäßige Zeilen/Spalten zählen als Rand – ein dunkler gemalter Hintergrund bleibt stehen.
 * Gibt das (ggf. neue) Bild zurück; das alte wird dann freigegeben.
 */
function sw_sb_rand_weg($img) {
    $w = imagesx($img); $h = imagesy($img);
    $px = function (int $x, int $y) use ($img) { $c = imagecolorat($img, $x, $y); return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255]; };
    $randfarbe = fn(array $c) => min($c) >= 200 || max($c) <= 10;
    $nah = fn(array $a, array $b) => abs($a[0] - $b[0]) + abs($a[1] - $b[1]) + abs($a[2] - $b[2]) <= 54;
    // Ist Zeile/Spalte $i (horizontal: Zeile) ein Randstreifen in der Farbe $ref?
    $streifen = function (bool $zeile, int $i, array $ref) use ($px, $w, $h, $nah): bool {
        $n = $zeile ? $w : $h; $treffer = 0; $proben = 0;
        for ($k = 0; $k < $n; $k += 2) { $proben++; if ($nah($zeile ? $px($k, $i) : $px($i, $k), $ref)) $treffer++; }
        return $treffer >= $proben * 0.96;
    };
    $grenze = fn(int $n) => (int) ($n * 0.3);
    $oben = 0; $unten = 0; $links = 0; $rechts = 0;
    foreach ([[0, 0], [$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]] as [$cx, $cy]) {
        $ref = $px($cx, $cy);
        if (!$randfarbe($ref)) continue;
        if ($cy === 0) { while ($oben < $grenze($h) && $streifen(true, $oben, $ref)) $oben++; }
        else { while ($unten < $grenze($h) && $streifen(true, $h - 1 - $unten, $ref)) $unten++; }
        if ($cx === 0) { while ($links < $grenze($w) && $streifen(false, $links, $ref)) $links++; }
        else { while ($rechts < $grenze($w) && $streifen(false, $w - 1 - $rechts, $ref)) $rechts++; }
    }
    // Antialiasing-Saum an der Kante gleich mit weg
    foreach (['oben', 'unten', 'links', 'rechts'] as $k) if ($$k > 0) $$k += 3;
    $x0 = $links; $y0 = $oben; $bw = $w - $links - $rechts; $bh = $h - $oben - $unten;
    if ($bw < $w * 0.4 || $bh < $h * 0.4) return $img; // so viel Rand wäre verdächtig – lieber nichts tun
    // quadratisch: bei hohen Bildern eher oben anschneiden (Kopf), bei breiten mittig
    $q = min($bw, $bh);
    if ($bh > $q) $y0 += (int) (($bh - $q) * 0.3);
    if ($bw > $q) $x0 += intdiv($bw - $q, 2);
    if ($x0 === 0 && $y0 === 0 && $q === $w && $q === $h) return $img;
    $neu = imagecrop($img, ['x' => $x0, 'y' => $y0, 'width' => $q, 'height' => $q]);
    if (!$neu) return $img;
    imagedestroy($img);
    return $neu;
}

/** Begriffe späterer Erweiterungen (gemessen am laufenden Zeitalter): [Text für die Anweisung, Regex zum Prüfen]. */
function sw_sb_spaeter(): array {
    $z = function_exists('sw_gs_stand') ? (int) (sw_gs_stand()['z'] ?? 0) : 0;
    $tbc = ['Scherbenwelt', 'Outland', 'Illidan', 'Draenei', 'Blutelf', 'Shattrath'];
    $wotlk = ['Lichkönig', 'Nordend', 'Eiskrone', 'Kalu\'ak', 'Todesritter'];
    $w = $z >= 2 ? [] : ($z === 1 ? $wotlk : array_merge($tbc, $wotlk));
    return [implode(', ', $w), $w ? '/' . implode('|', array_map(fn($x) => preg_quote($x, '/'), $w)) . '/iu' : ''];
}
function sw_sb_spaeter_text(): string {
    $t = sw_sb_spaeter()[0];
    return $t !== '' ? 'z. B. ' . $t : 'nichts nach Wrath of the Lich King';
}
/** Erwähnt ein Text Dinge, die es im laufenden Zeitalter noch nicht gibt? */
function sw_sb_zu_frueh(string $t): bool {
    $re = sw_sb_spaeter()[1];
    return $re !== '' && preg_match($re, $t) === 1;
}

// ---------------------------------------------------------------- Bot des Tages
function sw_sb_pick($db): ?array {
    $list = array_values(array_filter(sw_sb_list($db), fn($r) => (int) $r['chapters'] > 0 || (int) $r['memories'] >= 3 || (int) $r['rels'] > 0));
    if (!$list) return null;
    $hist = (array) get_option('sw_sb_botd_hist', []);
    $cut = wp_date('Y-m-d', time() - 60 * DAY_IN_SECONDS);
    $fresh = array_values(array_filter($list, fn($r) => ($hist[(int) $r['guid']] ?? '0') < $cut));
    if ($fresh) $list = $fresh;
    $list = array_slice($list, 0, 60); // die interessantesten
    $sum = 0;
    foreach ($list as $r) $sum += max(1, (int) $r['score']);
    $x = (abs(crc32('botd' . wp_date('Y-m-d'))) % max(1, $sum));
    foreach ($list as $r) {
        $x -= max(1, (int) $r['score']);
        if ($x < 0) return $r;
    }
    return $list[0];
}

function sw_sb_make_botd(bool $withImage = true, bool $force = false) {
    $today = wp_date('Y-m-d');
    $cur = (array) get_option('sw_sb_botd', []);
    if (!$force && ($cur['date'] ?? '') === $today) return $cur;
    $db = sw_sb_db();
    if (!$db) return new WP_Error('sw_sb_db', 'Spieldatenbank nicht erreichbar.');
    $pick = sw_sb_pick($db);
    if (!$pick) { mysqli_close($db); return new WP_Error('sw_sb_none', 'Kein passender Bot gefunden.'); }
    // Der Bot des Tages ist das Aushängeschild: Geschichte mit Begriffen späterer Erweiterungen (Lichkönig in Classic) noch einmal schreiben lassen
    // Das Bild kommt immer aus dem 3D-Betrachter (portraet.php, image_id 0 = Auftrag offen). Bei Bildquelle „ki“ malt die KI
    // danach dieses Brustbild nach (24.11.2026: vorher nach einer erfundenen Textbeschreibung – Ausrüstung stimmte nicht).
    // $withImage = false (--ohne-bild): auch dann kein KI-Bild.
    for ($try = 0; $try < 3; $try++) {
        $r = sw_sb_generate($db, (string) $pick['name'], false);
        if (is_wp_error($r) || !sw_sb_zu_frueh((string) $r['story'])) break;
    }
    mysqli_close($db);
    if (is_wp_error($r)) return $r;
    $b = ['date' => $today, 'guid' => $r['guid'], 'name' => $r['name'], 'image_id' => 0, 'ki' => $withImage && sw_sb_bildquelle() === 'ki'];
    update_option('sw_sb_botd', $b, false);
    $hist = (array) get_option('sw_sb_botd_hist', []);
    $hist[$r['guid']] = $today;
    update_option('sw_sb_botd_hist', array_slice($hist, -200, null, true), false);
    return $b;
}

/** Woher das Porträt des Bots des Tages kommt: 'ki' nur, wenn ausdrücklich gewählt (KI-Weiche, sonst 3D-Modell);
 *  ohne Wahl '3d' (automatisch nach dem 3D-Modell). */
function sw_sb_bildquelle(): string {
    return get_option('sw_sb_bildquelle', '3d') === 'ki' ? 'ki' : '3d';
}

// Auswahl in „Neue Funktionen“ (sw-features.php) neben dem Schalter der Funktion
// Zusatzeinstellung in der Verwaltung → Schalter & Baumeister (SW-804, sw_schalter_extras in sw-features.php)
add_filter('sw_schalter_extras', function (array $e) {
    $e['steckbriefe-ki'] = ['steckbriefe', 'Bot des Tages mit KI-Porträt', 'Ohne Haken (Standard) wird das Porträt automatisch aus dem 3D-Viewer '
        . 'gemalt – ebenso bei jedem Steckbrief ohne Bild. Ein KI-Porträt kostet einen Bildaufruf über die KI-Weiche.', sw_sb_bildquelle() === 'ki'];
    return $e;
});
add_action('sw_schalter_extra_setzen', function (string $name, bool $an) {
    if ($name === 'steckbriefe-ki') update_option('sw_sb_bildquelle', $an ? 'ki' : '3d', false);
}, 10, 2);

/** Beschriftung eines Porträts: „Aus dem 3D-Viewer“ (portraet.php) oder „KI-Porträt“. */
function sw_sb_bild_label(int $id): string {
    return $id && get_post_meta($id, '_sw_portraet_quelle', true) === '3d' ? 'Aus dem 3D-Viewer' : 'KI-Porträt';
}

/** Bot des Tages zum Anzeigen (mit aktuellen Daten) oder null. Kurz zwischengespeichert. */
function sw_sb_botd_view(): ?array {
    $b = (array) get_option('sw_sb_botd', []);
    if (empty($b['guid'])) return null;
    $v = get_transient('sw_sb_botd_view');
    if (is_array($v) && ($v['date'] ?? '') === ($b['date'] ?? '') && (int) $v['guid'] === (int) $b['guid']) return $v;
    $db = sw_sb_db();
    if (!$db) return null;
    $n = sw_sb_n();
    $g = (int) $b['guid'];
    $c = sw_sb_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, g.name AS guild, p.personality
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = c.guid
        WHERE c.guid = $g AND " . sw_sb_bot_sql() . " AND c.deleteInfos_Account IS NULL");
    mysqli_close($db);
    $s = sw_sb_story_row($g);
    if (!$c || !$s) return null;
    $v = $c[0] + ['date' => $b['date'], 'story' => $s['story'], 'image_id' => (int) ($b['image_id'] ?: $s['image_id'])];
    set_transient('sw_sb_botd_view', $v, 10 * MINUTE_IN_SECONDS);
    return $v;
}

function sw_sb_img(int $id, string $size = 'medium_large', string $class = ''): string {
    if (!$id) return '';
    return (string) wp_get_attachment_image($id, $size, false, ['class' => $class, 'loading' => 'lazy']);
}

// ---------------------------------------------------------------- Cron
add_action('init', function () {
    if (!wp_next_scheduled('sw_sb_cron')) wp_schedule_event(time() + 600, 'hourly', 'sw_sb_cron');
});
add_action('sw_sb_cron', 'sw_sb_cron_run');
function sw_sb_cron_run(): void {
    $hm = (int) wp_date('Hi');
    if ($hm >= 545 && $hm <= 620) return; // Zeitung um 06:00 nicht stören
    if (!sw_sperre('sb', 15 * MINUTE_IN_SECONDS)) return;   // SW-672: atomar
    $today = wp_date('Y-m-d');
    $b = (array) get_option('sw_sb_botd', []);
    if (($b['date'] ?? '') !== $today) {
        $tries = (int) get_transient('sw_sb_tries_' . $today);
        if ($tries < 3) {
            set_transient('sw_sb_tries_' . $today, $tries + 1, DAY_IN_SECONDS);
            $r = sw_sb_make_botd(true);
            if (is_wp_error($r)) error_log('[steckbriefe] Bot des Tages: ' . $r->get_error_message());
            delete_transient('sw_sb_botd_view');
        }
    }
    // Vorrat an Lebensgeschichten langsam auffüllen (eine pro Stunde, wenige pro Tag)
    $done = (int) get_transient('sw_sb_done_' . $today);
    if ($done < SW_SB_STORIES_PER_DAY && ($db = sw_sb_db())) {
        global $wpdb;
        $have = array_flip(array_map('intval', (array) $wpdb->get_col('SELECT guid FROM ' . sw_sb_table() . ' WHERE extra IS NOT NULL')));
        $n = 0;
        foreach (array_slice(sw_sb_list($db), 0, 200) as $r) {
            if (isset($have[(int) $r['guid']])) continue;
            if ($done >= SW_SB_STORIES_PER_DAY || ++$n > 3) break;
            set_transient('sw_sb_done_' . $today, ++$done, DAY_IN_SECONDS);
            $x = sw_sb_generate($db, (string) $r['name'], false);
            if (is_wp_error($x)) error_log('[steckbriefe] ' . $r['name'] . ': ' . $x->get_error_message());
        }
        mysqli_close($db);
    }
    sw_sperre_frei('sb');
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-steckbriefe', new class {
        /**
         * Wählt den heutigen Bot des Tages und erzeugt Geschichte + Porträt.
         * [--neu]        auch wenn es heute schon einen gibt
         * [--ohne-bild]  kein KI-Bild (dann malt portraet.php nach dem 3D-Modell, sobald ein Besucher die Startseite öffnet)
         */
        public function bot_des_tages($args, $assoc) {
            $r = sw_sb_make_botd(empty($assoc['ohne-bild']), !empty($assoc['neu']));
            delete_transient('sw_sb_botd_view');
            if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
            WP_CLI::success('Bot des Tages: ' . $r['name'] . ' (Bild ' . (int) $r['image_id'] . ')');
        }
        /**
         * Porträt des Bots des Tages nach dem 3D-Modell (features/portraet.php). Ohne Optionen: Stand anzeigen.
         * [--neu]           heutiges Bild verwerfen (ein 3D-Bild wird gelöscht) und den Auftrag wieder freigeben
         * [--datei=<png>]   Brustbild 800×800 mit durchsichtigem Hintergrund selbst liefern: malen und setzen
         * [--probe=<jpg>]   mit --datei: nur malen und hierhin schreiben, nichts setzen
         */
        public function portraet($args, $assoc) {
            $b = (array) get_option('sw_sb_botd', []);
            if (!empty($assoc['datei'])) {
                $png = (string) @file_get_contents((string) $assoc['datei']);
                $fig = $png !== '' ? @imagecreatefromstring($png) : false;
                if (!$fig) WP_CLI::error('Datei nicht lesbar.');
                $f = sw_pt_pruefen($fig);
                if ($f !== '') WP_CLI::warning('Prüfung: ' . $f);
                if (!empty($assoc['probe'])) {
                    $t = microtime(true);
                    $bild = sw_pt_gemaelde($fig, (int) ($b['guid'] ?? 1) * 7919 + (int) str_replace('-', '', (string) ($b['date'] ?? '0')));
                    imagejpeg($bild, (string) $assoc['probe'], 88);
                    WP_CLI::success(sprintf('Gemalt in %.1f s → %s', microtime(true) - $t, $assoc['probe']));
                    return;
                }
                if (empty($b['guid']) || ($b['date'] ?? '') !== wp_date('Y-m-d')) WP_CLI::error('Heute gibt es noch keinen Bot des Tages.');
                $id = sw_pt_verarbeiten($png, $b);
                if (is_wp_error($id)) WP_CLI::error($id->get_error_message());
                WP_CLI::success('Porträt gesetzt: Anhang ' . $id);
                return;
            }
            if (!empty($assoc['neu'])) {
                $alt = (int) ($b['image_id'] ?? 0);
                if ($alt && in_array(get_post_meta($alt, '_sw_portraet_quelle', true), ['3d', 'ki3d'], true)) {
                    global $wpdb;
                    $wpdb->query($wpdb->prepare('UPDATE ' . sw_sb_table() . ' SET image_id = 0 WHERE image_id = %d', $alt));
                    wp_delete_attachment($alt, true);
                }
                $b['image_id'] = 0;
                update_option('sw_sb_botd', $b, false);
                delete_transient('sw_pt_claim');
                sw_zaehler_loeschen('pt_n_' . wp_date('Y-m-d'));
                sw_pt_caches_leeren();
                WP_CLI::success('Auftrag freigegeben – der nächste geeignete Besucher der Startseite zeichnet ' . ($b['name'] ?? '?') . '.');
                return;
            }
            $k = get_transient('sw_pt_claim');
            WP_CLI::log('Bot des Tages: ' . ($b['name'] ?? '–') . ' (' . ($b['date'] ?? '–') . '), Bild ' . (int) ($b['image_id'] ?? 0)
                . ($b['image_id'] ?? 0 ? ' (' . sw_sb_bild_label((int) $b['image_id']) . ')' : '') . ', Bildquelle ' . sw_sb_bildquelle());
            WP_CLI::log('Auftrag offen: ' . (sw_pt_offen() ? 'ja' : 'nein') . ', vergeben heute: ' . sw_zaehler('pt_n_' . wp_date('Y-m-d'))
                . (is_array($k) ? ', gerade in Arbeit (noch ' . max(0, $k['bis'] - time()) . ' s)' : ''));
        }
        /**
         * Weiße/schwarze Ränder aus vorhandenen KI-Porträts schneiden (sw_sb_rand_weg) und quadratisch zuschneiden.
         * [--probe]  nur anzeigen, was sich ändern würde
         */
        public function raender($args, $assoc) {
            global $wpdb;
            $ids = array_map('intval', (array) $wpdb->get_col('SELECT DISTINCT image_id FROM ' . sw_sb_table() . ' WHERE image_id > 0'));
            $b = (array) get_option('sw_sb_botd', []);
            if (!empty($b['image_id'])) $ids[] = (int) $b['image_id'];
            $n = 0;
            foreach (array_unique($ids) as $id) {
                if (in_array(get_post_meta($id, '_sw_portraet_quelle', true), ['3d'], true)) continue;
                $datei = get_attached_file($id);
                $img = $datei && is_readable($datei) ? @imagecreatefromstring((string) file_get_contents($datei)) : false;
                if (!$img) continue;
                [$w, $h] = [imagesx($img), imagesy($img)];
                $neu = sw_sb_rand_weg($img);
                if (imagesx($neu) === $w && imagesy($neu) === $h) { imagedestroy($neu); continue; }
                $n++;
                WP_CLI::log(sprintf('Anhang %d (%s): %d×%d → %d×%d', $id, get_the_title($id), $w, $h, imagesx($neu), imagesy($neu)));
                if (!empty($assoc['probe'])) { imagedestroy($neu); continue; }
                imagejpeg($neu, $datei, 88);
                imagedestroy($neu);
                require_once ABSPATH . 'wp-admin/includes/image.php';
                wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $datei));
            }
            if (function_exists('sw_pt_caches_leeren')) sw_pt_caches_leeren();
            WP_CLI::success($n . ' Porträt(s) ' . (!empty($assoc['probe']) ? 'hätten Ränder.' : 'zugeschnitten.'));
        }
        /**
         * Erzeugt die Lebensgeschichte eines Bots.
         * <name>
         */
        public function geschichte($args) {
            $db = sw_sb_db();
            $r = sw_sb_generate($db, ucfirst(strtolower((string) $args[0])), false);
            if ($db) mysqli_close($db);
            if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
            WP_CLI::log($r['story']);
        }
    });
}

// ---------------------------------------------------------------- Darstellung
function sw_sb_assets(): void {
    if (!function_exists('sw_sw_asset')) return;
    wp_enqueue_style('sw-bots', sw_sw_asset('bots.css'), [], null);
}

function sw_sb_botd_html(array $v, bool $big): string {
    $he = (int) $v['gender'] === 1;
    $img = sw_sb_img((int) $v['image_id'], $big ? 'medium_large' : 'medium', 'sw-sb-portrait');
    $story = $big ? $v['story'] : wp_trim_words($v['story'], 34, ' …');
    $h = '<section class="sw-sb-botd' . ($big ? '' : ' is-small') . '">';
    if ($img) $h .= '<figure class="sw-sb-fig">' . $img . '<figcaption>' . esc_html(sw_sb_bild_label((int) $v['image_id'])) . '</figcaption></figure>';
    $h .= '<div class="sw-sb-botd-body"><p class="sw-kicker">Bot des Tages · ' . esc_html(date_i18n('j. F', strtotime($v['date']))) . '</p>'
        . '<h2 class="sw-sb-botd-name"><a href="' . esc_url(sw_sb_url($v['name'])) . '">' . sw_sb_name_span($v) . '</a></h2>'
        . '<p class="sw-muted">' . esc_html(sw_sb_meta_line($v)) . ' · ' . sw_sb_faction((int) $v['race'])
        . ($v['guild'] ? ' · &lt;' . esc_html($v['guild']) . '&gt;' : '') . '</p>'
        . ($v['personality'] ? '<p class="sw-sb-pers">' . esc_html(sw_sb_pers_label($v['personality'])) . '</p>' : '')
        . '<p class="sw-sb-story">' . esc_html($story) . '</p>'
        . '<p><a class="sw-sb-more" href="' . esc_url(sw_sb_url($v['name'])) . '">' . ($he ? 'Ihr' : 'Sein') . ' Steckbrief →</a>'
        . ($big ? '' : ' <a class="sw-sb-more sw-muted" href="' . esc_url(sw_sb_url()) . '">Alle Steckbriefe</a>') . '</p></div></section>';
    return $h;
}

add_shortcode('sw_steckbriefe', function () {
    sw_sb_assets();
    $db = sw_sb_db();
    if (!$db) return '<p class="sw-notice">Die Spieldatenbank ist gerade nicht erreichbar.</p>';
    $bot = isset($_GET['bot']) ? ucfirst(mb_strtolower(sanitize_text_field(wp_unslash((string) $_GET['bot'])))) : '';
    $out = $bot !== '' ? sw_sb_detail($db, $bot) : sw_sb_overview($db);
    mysqli_close($db);
    return '<div class="sw-sb">' . $out . '</div>';
});

function sw_sb_overview($db): string {
    $h = '';
    $v = sw_sb_botd_view();
    if ($v) $h .= sw_sb_botd_html($v, true);
    $list = sw_sb_list($db);
    global $wpdb;
    $have = array_flip(array_map('intval', (array) $wpdb->get_col('SELECT guid FROM ' . sw_sb_table())));
    $q = trim(sanitize_text_field(wp_unslash((string) ($_GET['q'] ?? ''))));
    $kl = (int) ($_GET['klasse'] ?? 0);
    $fr = sanitize_key((string) ($_GET['fraktion'] ?? ''));
    $nurG = !empty($_GET['geschichte']);
    $f = array_values(array_filter($list, function ($r) use ($q, $kl, $fr, $nurG, $have) {
        if ($q !== '' && mb_stripos($r['name'], $q) === false && mb_stripos((string) $r['guild'], $q) === false) return false;
        if ($kl && (int) $r['class'] !== $kl) return false;
        if ($fr === 'allianz' && sw_sb_faction((int) $r['race']) !== 'Allianz') return false;
        if ($fr === 'horde' && sw_sb_faction((int) $r['race']) !== 'Horde') return false;
        if ($nurG && !isset($have[(int) $r['guid']])) return false;
        return true;
    }));
    $h .= '<p class="sw-lead">Manche Bots haben mehr erlebt als andere: Sie führen Tagebuch, merken sich Gespräche und haben Freunde und Rivalen. '
        . 'Hier stehen ihre Steckbriefe – ' . number_format_i18n(count($list)) . ' bisher.</p>';
    $classes = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $h .= '<form class="sw-sb-filter" method="get" action="' . esc_url(sw_sb_url()) . '" role="search">'
        . '<label><span>Name oder Gilde</span><input type="search" name="q" value="' . esc_attr($q) . '" placeholder="z. B. Ougal"></label>'
        . '<label><span>Klasse</span><select name="klasse"><option value="0">Alle</option>';
    $dk = (function_exists('sw_wg_stand') && (int) sw_wg_stand()['stufe'] > 70);   // Todesritter erst mit Wrath of the Lich King (Höchststufe über 70)
    foreach ($classes as $id => [$cn]) if ((int) $id !== 6 || $dk || $kl === 6) $h .= '<option value="' . (int) $id . '"' . selected($kl, $id, false) . '>' . esc_html($cn) . '</option>';
    $h .= '</select></label><label><span>Fraktion</span><select name="fraktion"><option value="">Beide</option>'
        . '<option value="allianz"' . selected($fr, 'allianz', false) . '>Allianz</option><option value="horde"' . selected($fr, 'horde', false) . '>Horde</option></select></label>'
        . '<label class="sw-sb-check"><input type="checkbox" name="geschichte" value="1"' . checked($nurG, true, false) . '> nur mit Lebensgeschichte</label>'
        . '<button type="submit">Suchen</button></form>';
    if (!$f) {   // Platzhalterbild wie auf den anderen leeren Seiten (features/_leer.php, Thema „steckbriefe“)
        $gesucht = $q !== '' || $kl || $fr !== '' || $nurG;
        return $h . (function_exists('sw_leer') ? sw_leer('steckbriefe', $gesucht ? ['text' => 'Kein Bot passt zu deiner Suche. Versuch es mit weniger Filtern.'] : [])
            : '<p class="sw-notice">Kein Bot passt zu deiner Suche.</p>');
    }
    $per = 24;
    $pages = (int) ceil(count($f) / $per);
    $page = min($pages, max(1, (int) ($_GET['seite'] ?? 1)));
    $h .= '<p class="sw-muted">' . number_format_i18n(count($f)) . ' Steckbriefe</p><div class="sw-sb-grid">';
    foreach (array_slice($f, ($page - 1) * $per, $per) as $r) {
        $bits = [];
        if ((int) $r['chapters']) $bits[] = (int) $r['chapters'] . ' Kapitel';
        if ((int) $r['memories']) $bits[] = (int) $r['memories'] . ' Erinnerungen';
        if ((int) $r['rels']) $bits[] = (int) $r['rels'] . ((int) $r['rels'] === 1 ? ' Bekanntschaft' : ' Bekanntschaften');
        $h .= '<a class="sw-sb-item" href="' . esc_url(sw_sb_url($r['name'])) . '"><strong>' . sw_sb_name_span($r) . '</strong>'
            . (isset($have[(int) $r['guid']]) ? '<span class="sw-sb-tag" title="Lebensgeschichte vorhanden">Geschichte</span>' : '')
            . '<span class="sw-muted">' . esc_html(sw_sb_meta_line($r)) . ' · ' . sw_sb_faction((int) $r['race']) . '</span>'
            . ($r['guild'] ? '<span class="sw-sb-guild">&lt;' . esc_html($r['guild']) . '&gt;</span>' : '')
            . ($r['personality'] ? '<span class="sw-sb-pers">' . esc_html(sw_sb_pers_label($r['personality'])) . '</span>' : '')
            . '<span class="sw-sb-count">' . esc_html(implode(' · ', $bits)) . '</span></a>';
    }
    $h .= '</div>';
    if ($pages > 1) {
        $h .= '<nav class="sw-pager">';
        if ($page > 1) $h .= '<a href="' . esc_url(add_query_arg('seite', $page - 1)) . '">← Vorige</a>';
        $h .= '<span class="sw-muted">Seite ' . $page . ' von ' . $pages . '</span>';
        if ($page < $pages) $h .= '<a href="' . esc_url(add_query_arg('seite', $page + 1)) . '">Nächste →</a>';
        $h .= '</nav>';
    }
    if ($page === 1 && $q === '' && !$kl && $fr === '' && !$nurG) $h .= sw_sb_veteranen_html($db);
    return $h;
}

/** Abschnitt „Veteranen im Ruhestand“ unter der Übersicht (leer ohne Ruheständler). */
function sw_sb_veteranen_html($db): string {
    $v = sw_sb_veteranen($db);
    if (empty($v['liste'])) return '';
    $h = '<section class="sw-sb-sec sw-sb-veteranen"><h3>Veteranen im Ruhestand</h3><p class="sw-muted">'
        . ($v['gesamt'] === 1 ? 'Ein Bot hat' : number_format_i18n($v['gesamt']) . ' Bots haben') . ' sich nach langen Abenteuern zur Ruhe gesetzt'
        . ($v['gesamt'] > count($v['liste']) ? ' – hier die erfahrensten.' : '.') . '</p><div class="sw-sb-grid">';
    foreach ($v['liste'] as $r) {
        $st = ['art' => 'ruhestand', 'seit' => (int) $r['seit'], 'stunden' => (int) round((int) $r['played'] / 3600)];
        $h .= '<a class="sw-sb-item" href="' . esc_url(sw_sb_url($r['name'])) . '"><strong>' . sw_sb_name_span($r) . '</strong>'
            . '<span class="sw-muted">' . esc_html(sw_sb_meta_line($r)) . ' · ' . sw_sb_faction((int) $r['race']) . '</span>'
            . '<span class="sw-sb-count">' . esc_html(sw_sb_status_text($st)) . '</span></a>';
    }
    return $h . '</div></section>';
}

/** Charaktere des angemeldeten Website-Nutzers (Spielkonto = Benutzername), sonst []. Nur für die eigene Ansicht – nie zwischenspeichern. */
function sw_sb_my_chars($db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    if (!$db || !is_user_logged_in()) return $cache;
    $n = sw_sb_n();
    $login = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    foreach (sw_sb_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.gender FROM {$n['char']}.characters c
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) = UPPER('$login') AND NOT (" . sw_sb_bot_sql() . ")
            AND c.deleteInfos_Account IS NULL ORDER BY c.level DESC LIMIT 20") as $r) {
        $cache[(string) $r['name']] = $r;
    }
    return $cache;
}

/**
 * Bekanntschaften von Bots zu den eigenen Charakteren des Angemeldeten: [['bot' => Zeile, 'me' => Name, 'kind' => freund|rivale|bekannt]].
 * Der Notiztext (Du-Form) wird nicht ausgegeben, nur die Art der Beziehung. $bots schränkt auf bestimmte Bot-GUIDs ein.
 */
function sw_sb_my_rels($db, ?array $bots = null, ?string $onlyMe = null): array {
    $mine = sw_sb_my_chars($db);
    if ($onlyMe !== null) $mine = array_intersect_key($mine, [$onlyMe => 1]);
    if (!$mine) return [];
    $n = sw_sb_n();
    $in = implode(',', array_map(fn($v) => "'" . mysqli_real_escape_string($db, (string) $v) . "'", array_keys($mine)));
    $gids = implode(',', array_map(fn($r) => (int) $r['guid'], $mine));
    $where = $bots ? ' AND b.guid IN (' . implode(',', array_map('intval', $bots)) . ')' : '';
    $rows = array_merge(
        sw_sb_rows($db, "SELECT b.guid, b.name, b.class, b.race, b.level, r.target_name AS me, r.relationship_text AS t
            FROM {$n['char']}.mod_pbc_relationships r JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['auth']}.account ba ON ba.id = b.account
            WHERE r.target_name IN ($in) AND " . sw_sb_bot_sql('ba') . $where . ' LIMIT 300'),
        sw_sb_rows($db, "SELECT b.guid, b.name, b.class, b.race, b.level, o.name AS me, r.description AS t
            FROM {$n['char']}.mod_ollama_chat_relationships r JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['auth']}.account ba ON ba.id = b.account
            JOIN {$n['char']}.characters o ON o.guid = r.other_guid WHERE r.other_guid IN ($gids) AND " . sw_sb_bot_sql('ba') . $where . ' LIMIT 300'));
    $prio = ['rivale' => 3, 'freund' => 2, 'bekannt' => 1];
    $out = [];
    foreach ($rows as $r) {
        if (!isset($mine[$r['me']])) continue;
        $k = $r['guid'] . '|' . $r['me'];
        $kind = sw_sb_rel_kind((string) $r['t']);
        if (!isset($out[$k]) || $prio[$kind] > $prio[$out[$k]['kind']]) $out[$k] = ['bot' => $r, 'me' => (string) $r['me'], 'kind' => $kind];
    }
    return array_values($out);
}

/** Knoten für einen eigenen Charakter (wird im Graphen besonders markiert). */
function sw_sb_me_node(array $m): array {
    return ['id' => 'me' . substr(md5((string) $m['name']), 0, 10), 'kind' => 'bot', 'me' => true, 'name' => $m['name'] . ' (du)',
        'url' => home_url('/charakter/' . rawurlencode((string) $m['name']) . '/'), 'label' => 'Dein Charakter ' . $m['name'] . ' – Stufe ' . (int) $m['level']
        . ' ' . sw_sb_race_name((int) $m['race']) . ' ' . sw_sb_class_name((int) $m['class']), 'color' => sw_sb_class_color((int) $m['class']), 'deg' => 2];
}

/**
 * Beziehungsgraph eines Bots für den Steckbrief: der Bot in der Mitte, seine Freunde, Rivalen und Bekannten (nur Bots),
 * deren Verbindungen untereinander und die gemeinsame Gilde. Gezeichnet von theme-sw/features/bots.js (zoom-/verschiebbar).
 */
function sw_sb_relnet($db, array $c, array $x): string {
    $myRels = sw_sb_my_rels($db, [(int) $c['guid']]); // nur für den Angemeldeten: kennt dieser Bot einen deiner Charaktere?
    if (empty($c['rels']) && empty($c['guildid']) && !$myRels) return '';
    $n = sw_sb_n();
    $prio = ['rivale' => 3, 'freund' => 2, 'bekannt' => 1];
    $others = [];
    foreach ($c['rels'] as $r) {
        $o = $r['other'];
        $nm = (string) $o['name'];
        if ($nm === '' || $nm === $c['name']) continue;
        if (!isset($others[$nm])) $others[$nm] = ['o' => $o, 'kind' => $r['kind']];
        elseif ($prio[$r['kind']] > $prio[$others[$nm]['kind']]) $others[$nm]['kind'] = $r['kind'];
        if (count($others) >= 24) break;
    }
    $names = array_merge([$c['name']], array_keys($others));
    $in = implode(',', array_map(fn($v) => "'" . mysqli_real_escape_string($db, $v) . "'", $names));
    $id = fn($nm) => 'b' . substr(md5($nm), 0, 10);

    // Mit Bekanntschaften steht der Bot fest in der Mitte; nur mit Gilde ist die Gilde die Mitte (sonst liegen Raute und Bot übereinander)
    $nodes = [['id' => $id($c['name']), 'kind' => 'bot', 'center' => true, 'fixed' => (bool) $others, 'name' => $c['name'], 'url' => sw_sb_url($c['name']),
        'label' => $c['name'] . ' – ' . sw_sb_meta_line($c), 'color' => sw_sb_class_color((int) $c['class']), 'deg' => count($others)]];
    $edges = [];
    foreach ($others as $nm => $v) {
        $o = $v['o'];
        $nodes[] = ['id' => $id($nm), 'kind' => 'bot', 'name' => $nm, 'url' => sw_sb_url($nm), 'rel' => 1,
            'label' => $nm . ' – ' . SW_SB_REL_LABEL[$v['kind']] . ' · Stufe ' . (int) $o['level'] . ' ' . sw_sb_race_name((int) $o['race']) . ' ' . sw_sb_class_name((int) $o['class']),
            'color' => sw_sb_class_color((int) $o['class']), 'deg' => 1];
        $t = (string) ($x['beziehungen'][$nm] ?? '');
        $gr = (string) ($c['grund'][$nm] ?? '');
        $edges[] = ['s' => $id($c['name']), 't' => $id($nm), 'kind' => $v['kind'], 'title' => $t !== '' ? $t
            : $c['name'] . ' und ' . $nm . ': ' . SW_SB_REL_LABEL[$v['kind']] . ($gr !== '' ? ' – ' . $gr : '')];
    }
    // Verbindungen der Bekannten untereinander (beide Richtungen, beide Quellen)
    $pairs = [];
    $rows = array_merge(
        sw_sb_rows($db, "SELECT b.name AS s, r.target_name AS t, r.relationship_text AS txt FROM {$n['char']}.mod_pbc_relationships r
            JOIN {$n['char']}.characters b ON b.guid = r.bot_guid WHERE b.name IN ($in) AND r.target_name IN ($in) LIMIT 300"),
        sw_sb_rows($db, "SELECT b.name AS s, o.name AS t, r.description AS txt FROM {$n['char']}.mod_ollama_chat_relationships r
            JOIN {$n['char']}.characters b ON b.guid = r.bot_guid JOIN {$n['char']}.characters o ON o.guid = r.other_guid
            WHERE b.name IN ($in) AND o.name IN ($in) LIMIT 300"));
    foreach ($rows as $r) {
        $a = (string) $r['s']; $b = (string) $r['t'];
        if ($a === $b || $a === $c['name'] || $b === $c['name'] || !isset($others[$a]) || !isset($others[$b])) continue;
        $k = strcmp($a, $b) < 0 ? "$a|$b" : "$b|$a";
        $kind = sw_sb_rel_kind((string) $r['txt']);
        if (!isset($pairs[$k]) || $prio[$kind] > $prio[$pairs[$k]]) $pairs[$k] = $kind;
    }
    foreach ($pairs as $k => $kind) {
        [$a, $b] = explode('|', $k, 2);
        $edges[] = ['s' => $id($a), 't' => $id($b), 'kind' => $kind, 'title' => $a . ' und ' . $b . ': ' . SW_SB_REL_LABEL[$kind]];
    }
    // Gilde des Bots; Bekannte aus derselben Gilde hängen ebenfalls daran
    if (!empty($c['guildid'])) {
        $gid = 'g' . (int) $c['guildid'];
        $nodes[] = ['id' => $gid, 'kind' => 'guild', 'fixed' => !$others, 'name' => (string) $c['guild'], 'label' => 'Gilde <' . $c['guild'] . '>',
            'url' => home_url('/gilde/' . rawurlencode((string) $c['guild']) . '/')];
        $edges[] = ['s' => $id($c['name']), 't' => $gid, 'kind' => 'gilde', 'title' => $c['name'] . ' gehört zu <' . $c['guild'] . '>'];
        foreach (sw_sb_rows($db, "SELECT c.name FROM {$n['char']}.characters c JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid
                WHERE gm.guildid = " . (int) $c['guildid'] . " AND c.name IN ($in)") as $r) {
            if (isset($others[$r['name']])) $edges[] = ['s' => $id($r['name']), 't' => $gid, 'kind' => 'gilde', 'title' => $r['name'] . ' gehört zu <' . $c['guild'] . '>'];
        }
        // Weitere Gildenmitglieder (nur Bots), damit auch Bots ohne Bekanntschaften ihr Umfeld zeigen
        foreach (sw_sb_rows($db, "SELECT c.name, c.class, c.race, c.level FROM {$n['char']}.guild_member gm JOIN {$n['char']}.characters c ON c.guid = gm.guid
                JOIN {$n['auth']}.account a ON a.id = c.account WHERE gm.guildid = " . (int) $c['guildid'] . ' AND ' . sw_sb_bot_sql() . "
                AND c.deleteInfos_Account IS NULL AND c.name NOT IN ($in) ORDER BY c.level DESC LIMIT " . ($others ? 8 : 14)) as $r) {
            $nodes[] = ['id' => $id($r['name']), 'kind' => 'bot', 'name' => $r['name'], 'url' => sw_sb_url($r['name']), 'rel' => 0,
                'label' => $r['name'] . ' – Gildenmitglied · Stufe ' . (int) $r['level'] . ' ' . sw_sb_race_name((int) $r['race']) . ' ' . sw_sb_class_name((int) $r['class']),
                'color' => sw_sb_class_color((int) $r['class']), 'deg' => 0];
            $edges[] = ['s' => $id($r['name']), 't' => $gid, 'kind' => 'gilde', 'title' => $r['name'] . ' gehört zu <' . $c['guild'] . '>'];
        }
    }
    // Deine Charaktere, die dieser Bot kennt (nur in deiner Ansicht)
    $mine = sw_sb_my_chars($db);
    foreach ($myRels as $mr) {
        $mn = sw_sb_me_node($mine[$mr['me']]);
        $nodes[] = $mn;
        $edges[] = ['s' => $id($c['name']), 't' => $mn['id'], 'kind' => $mr['kind'], 'title' => $c['name'] . ' und dein Charakter ' . $mr['me'] . ': ' . SW_SB_REL_LABEL[$mr['kind']]];
    }
    if (count($nodes) < 2) return '';
    if (function_exists('sw_sw_asset')) wp_enqueue_script('sw-bots', sw_sw_asset('bots.js'), [], null, true);
    $sid = 'sw-sb-net-' . (int) $c['guid'];
    return '<div class="sw-bz-wrap sw-sb-relnet" data-src="' . esc_attr($sid) . '"><p class="sw-bz-hint">Tippe auf einen Bot für seinen Steckbrief. '
        . 'Punkte lassen sich verschieben, die Ansicht mit den Knöpfen oder Strg + Mausrad zoomen.</p></div>'
        . '<script type="application/json" id="' . esc_attr($sid) . '">'
        . wp_json_encode(['mode' => 'ego', 'nodes' => $nodes, 'edges' => $edges], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>'
        . '<div class="sw-sb-relnet-foot"><ul class="sw-bz-legend" aria-label="Legende"><li><i style="border-color:#6fbf5a"></i>Freund</li>'
        . '<li><i style="border-color:#d0483b"></i>Rivale</li><li><i style="border-color:#9c8f76"></i>flüchtig bekannt</li>'
        . (!empty($c['guildid']) ? '<li><i class="is-gilde" style="border-color:#E2B04A"></i>Gilde</li>' : '')
        . ($myRels ? '<li><i class="is-me"></i>dein Charakter</li>' : '') . '</ul>'
        . (function_exists('sw_sw_on') && sw_sw_on('beziehungen') ? '<a href="' . esc_url(home_url('/beziehungen/')) . '">Ganzes Beziehungsnetz →</a>' : '')
        . '</div>';
}

function sw_sb_detail($db, string $name): string {
    $back = '<p class="sw-muted"><a href="' . esc_url(sw_sb_url()) . '">← Alle Steckbriefe</a></p>';
    $msg = '';
    // Admin: Lebensgeschichte jetzt (neu) schreiben lassen
    if (isset($_POST['sw_sb_gen']) && current_user_can('manage_options') && check_admin_referer('sw_sb_gen_' . $name, 'sw_sb_nonce')) {
        $r = sw_sb_generate($db, $name, false);
        $msg = is_wp_error($r) ? '<p class="sw-notice">Fehler: ' . esc_html($r->get_error_message()) . '</p>' : '<p class="sw-notice">Lebensgeschichte gespeichert.</p>';
        if (!is_wp_error($r) && !empty($_POST['sw_sb_img']) && function_exists('sw_pt_ki_vormerken')) {
            sw_pt_ki_vormerken((int) $r['guid']);
            $msg .= '<p class="sw-notice">KI-Porträt vorgemerkt: Diese Seite zeichnet jetzt das 3D-Modell, danach malt die KI es nach (etwa eine Minute, dann neu laden).</p>';
        }
        // Bild ohne Steckbrief-Zeile im Seitenkopf nicht erkannt → hier nachholen (3D-Bild oder Vorlage fürs KI-Porträt)
        if (!is_wp_error($r) && function_exists('sw_pt_skript_einbinden')) sw_pt_skript_einbinden((int) $r['guid']);
        delete_transient('sw_sb_botd_view');
    }
    $c = sw_sb_bot($db, $name);
    if (!$c) return $back . '<p class="sw-notice">Diesen Bot gibt es nicht. Steckbriefe gibt es nur für die Bewohner Azeroths, nicht für Spieler.</p>';
    $she = (int) $c['gender'] === 1;
    $er = $she ? 'sie' : 'er';
    $s = sw_sb_story_row((int) $c['guid']);
    $h = $back . $msg . '<article class="sw-sb-detail">';
    $img = $s ? sw_sb_img((int) $s['image_id'], 'medium', 'sw-sb-portrait') : '';
    $h .= '<header class="sw-sb-head">' . ($img ? '<figure class="sw-sb-fig">' . $img . '<figcaption>' . esc_html(sw_sb_bild_label((int) $s['image_id'])) . '</figcaption></figure>' : '')
        . '<div><p class="sw-kicker">Steckbrief</p><h2 class="sw-sb-name">' . sw_sb_name_span($c) . '</h2>'
        . '<p>' . esc_html(sw_sb_meta_line($c)) . ' · ' . sw_sb_faction((int) $c['race'])
        . ($c['guild'] ? ' · <a href="' . esc_url(home_url('/gilde/' . rawurlencode($c['guild']) . '/')) . '">&lt;' . esc_html($c['guild']) . '&gt;</a>' : '') . '</p>'
        . sw_sb_status_html(sw_sb_status($db, (int) $c['guid']))
        . ($c['zone_name'] ? '<p class="sw-muted">' . ($c['online'] ? 'Gerade unterwegs in ' : 'Zuletzt gesehen in ') . esc_html($c['zone_name']) . '</p>' : '')
        . '</div></header>';
    $x = sw_sb_extra($s);
    $wesen = trim((string) ($x['wesen'] ?? '')) ?: sw_sb_wesen($c);
    if ($wesen !== '') {
        $h .= '<section class="sw-sb-sec"><h3>Wesen</h3><p class="sw-sb-wesen">' . esc_html($wesen) . '</p></section>';
    }
    $h .= '<section class="sw-sb-sec"><h3>Lebensgeschichte</h3>';
    $h .= $s ? '<p class="sw-sb-story">' . esc_html($s['story']) . '</p><p class="sw-muted sw-sb-small">Aus den bekannten Fakten aufgeschrieben (KI), '
        . esc_html(date_i18n('j. F Y', strtotime($s['created_at']))) . '.</p>'
        : '<p class="sw-muted">Noch nicht aufgeschrieben. Die Chronisten holen das nach und nach nach.</p>';
    if (current_user_can('manage_options')) {
        $h .= '<form method="post" class="sw-sb-admin">' . wp_nonce_field('sw_sb_gen_' . $c['name'], 'sw_sb_nonce', true, false)
            . '<label title="Ohne Haken malt der 3D-Viewer das Bild, sobald jemand diesen Steckbrief aufruft. Mit Haken malt die KI das 3D-Modell nach."><input type="checkbox" name="sw_sb_img" value="1"> mit KI-Porträt</label> '
            . '<button type="submit" name="sw_sb_gen" value="1">' . ($s ? 'Neu schreiben lassen' : 'Jetzt schreiben lassen') . '</button>'
            . ' <span class="sw-muted">(nur für Admins, kostet einen KI-Aufruf; ohne KI-Porträt kommt das Bild automatisch aus dem 3D-Viewer)</span></form>';
    }
    $h .= '</section>';
    if (!empty($x['erlebnisse'])) { // nur nacherzählt – die Notizen in Du-Form bleiben intern
        $h .= '<section class="sw-sb-sec"><h3>Denkwürdige Tage von ' . esc_html($c['name']) . '</h3><ul class="sw-sb-mem">';
        foreach ($x['erlebnisse'] as $m) $h .= '<li>' . esc_html((string) $m) . '</li>';
        $h .= '</ul></section>';
    }
    if ($c['rels']) {
        $h .= '<section class="sw-sb-sec"><h3>Freunde und Rivalen</h3>' . sw_sb_relnet($db, $c, $x) . '<ul class="sw-sb-rels">';
        $seen = [];
        foreach ($c['rels'] as $r) {
            $o = $r['other'];
            if (isset($seen[$o['name']])) continue;
            $seen[$o['name']] = true;
            // nur nacherzählt, nie die Notiz in Du-Form; sonst der Grund aus den Spieldaten (Bot-Bindungen)
            $txt = (string) ($x['beziehungen'][$o['name']] ?? '') ?: (string) ($c['grund'][$o['name']] ?? '');
            $h .= '<li class="is-' . esc_attr($r['kind']) . '"><span class="sw-sb-rel-kind">' . esc_html(SW_SB_REL_LABEL[$r['kind']]) . '</span> '
                . '<a href="' . esc_url(sw_sb_url($o['name'])) . '">' . sw_sb_name_span($o) . '</a>'
                . ($txt !== '' ? '<span class="sw-sb-rel-text">' . esc_html(mb_strimwidth($txt, 0, 320, ' …')) . '</span>' : '') . '</li>';
        }
        $h .= '</ul></section>';
    } elseif (($net = sw_sb_relnet($db, $c, $x)) !== '') {
        // Keine Bekanntschaften, aber eine Gilde: dann das Umfeld in der Gilde zeigen
        $h .= '<section class="sw-sb-sec"><h3>' . (!empty($c['guildid']) ? 'Umfeld in der Gilde' : 'Bekanntschaften') . '</h3>' . $net . '</section>';
    }
    if (function_exists('sw_lg_kasten')) $h .= sw_lg_kasten($db, $c);  // SW-400 Lebensglut
    if (function_exists('sw_sf_kasten')) $h .= sw_sf_kasten($db, $c);  // SW-474 Seelenfaden
    if (function_exists('sw_sft_kasten')) $h .= sw_sft_kasten($db, $c);  // SW-471 Tagebuch
    if ($c['chapters']) {
        $h .= '<section class="sw-sb-sec"><h3>Aus ' . ($she ? 'ihrem' : 'seinem') . ' Tagebuch</h3><div class="sw-cards">';
        foreach ($c['chapters'] as $k) {
            $h .= '<article class="sw-card-a"><p class="sw-kicker">Kapitel ' . $k['chapter'] . '</p><h3><a href="'
                . esc_url(add_query_arg('kapitel', $k['id'], home_url('/chronik/'))) . '">' . esc_html($k['title']) . '</a></h3>'
                . '<p class="sw-excerpt">' . esc_html(mb_strimwidth($k['text'], 0, 240, ' …')) . '</p>'
                . '<p class="sw-muted">' . esc_html(date_i18n('j. F Y', strtotime($k['date']))) . '</p></article>';
        }
        $h .= '</div></section>';
    }
    $h .= '<p class="sw-sb-links"><a href="' . esc_url(home_url('/charakter/' . rawurlencode($c['name']) . '/')) . '">Zur Charakterseite (Ausrüstung, Erfolge) →</a>'
        . ($c['chapters'] ? ' · <a href="' . esc_url(add_query_arg('held', (int) $c['guid'], home_url('/chronik/'))) . '">Alle Kapitel</a>' : '') . '</p>';
    return $h . '</article>';
}

// ---------------------------------------------------------------- Startseite: Kasten „Bot des Tages“
add_filter('render_block', function ($html, $block) {
    static $done = false;
    if ($done || is_admin() || ($block['blockName'] ?? '') !== 'core/group') return $html;
    if (strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') === false || !is_front_page()) return $html;
    if (!function_exists('sw_sw_on') || !sw_sw_on('steckbriefe')) return $html;
    $done = true;
    if (sw_sw_on('startlage')) return $html; // Startseite aus Widgets zeigt den Bot des Tages im Raster (features/_widgets.php)
    $v = sw_sb_botd_view();
    if (!$v) return $html;
    sw_sb_assets();
    if (sw_sw_state('steckbriefe') !== 'an' && !headers_sent()) nocache_headers();
    return $html . '<div class="sw-sb-home"><div class="sw-sb-home-in">' . sw_sb_botd_html($v, false) . '</div></div>';
}, 10, 2);

// ---------------------------------------------------------------- Charakterseite (/charakter/<Name>/): Wesen und Beziehungsgraph
add_filter('sw_charakter_wesen', function ($html, $p) {
    if (empty($p['bot']) || empty($p['personality']['key']) || !sw_sw_on('steckbriefe')) return $html;
    $x = sw_sb_extra(sw_sb_story_row((int) $p['guid']));
    return trim((string) ($x['wesen'] ?? '')) ?: sw_sb_wesen(['name' => $p['name'], 'gender' => $p['gender'], 'personality' => $p['personality']['key']]);
}, 10, 2);

/** Graph für einen eigenen Charakter: Bots, die ihn kennen, und Bots aus seiner Gilde (nur für den Besitzer). */
function sw_sb_mynet($db, string $name): string {
    $mine = sw_sb_my_chars($db);
    if (!isset($mine[$name])) return '';
    $n = sw_sb_n();
    $me = sw_sb_me_node($mine[$name]) + ['center' => true, 'fixed' => true];
    $nodes = [$me];
    $edges = [];
    $id = fn($nm) => 'b' . substr(md5($nm), 0, 10);
    $seen = [];
    foreach (sw_sb_my_rels($db, null, $name) as $mr) {
        $b = $mr['bot'];
        if (!isset($seen[$b['name']])) {
            $seen[$b['name']] = 1;
            $nodes[] = ['id' => $id($b['name']), 'kind' => 'bot', 'name' => $b['name'], 'url' => sw_sb_url((string) $b['name']), 'rel' => 1,
                'label' => $b['name'] . ' – ' . SW_SB_REL_LABEL[$mr['kind']] . ' · Stufe ' . (int) $b['level'] . ' ' . sw_sb_race_name((int) $b['race']) . ' ' . sw_sb_class_name((int) $b['class']),
                'color' => sw_sb_class_color((int) $b['class']), 'deg' => 1];
        }
        $edges[] = ['s' => $me['id'], 't' => $id($b['name']), 'kind' => $mr['kind'], 'title' => $b['name'] . ' und du (' . $name . '): ' . SW_SB_REL_LABEL[$mr['kind']]];
    }
    $known = count($seen);
    $g = sw_sb_rows($db, "SELECT g.guildid, g.name FROM {$n['char']}.guild_member gm JOIN {$n['char']}.guild g ON g.guildid = gm.guildid WHERE gm.guid = " . (int) $mine[$name]['guid']);
    if ($g) {
        $gid = 'g' . (int) $g[0]['guildid'];
        $nodes[] = ['id' => $gid, 'kind' => 'guild', 'name' => (string) $g[0]['name'], 'label' => 'Gilde <' . $g[0]['name'] . '>',
            'url' => home_url('/gilde/' . rawurlencode((string) $g[0]['name']) . '/')];
        $edges[] = ['s' => $me['id'], 't' => $gid, 'kind' => 'gilde', 'title' => 'Du gehörst zu <' . $g[0]['name'] . '>'];
        foreach (sw_sb_rows($db, "SELECT c.name, c.class, c.race, c.level FROM {$n['char']}.guild_member gm JOIN {$n['char']}.characters c ON c.guid = gm.guid
                JOIN {$n['auth']}.account a ON a.id = c.account WHERE gm.guildid = " . (int) $g[0]['guildid'] . ' AND ' . sw_sb_bot_sql() . '
                AND c.deleteInfos_Account IS NULL ORDER BY c.level DESC LIMIT 10') as $r) {
            if (!isset($seen[$r['name']])) {
                $seen[$r['name']] = 1;
                $nodes[] = ['id' => $id($r['name']), 'kind' => 'bot', 'name' => $r['name'], 'url' => sw_sb_url((string) $r['name']), 'rel' => 0,
                    'label' => $r['name'] . ' – Gildenmitglied', 'color' => sw_sb_class_color((int) $r['class']), 'deg' => 0];
            }
            $edges[] = ['s' => $id($r['name']), 't' => $gid, 'kind' => 'gilde', 'title' => $r['name'] . ' gehört zu <' . $g[0]['name'] . '>'];
        }
    }
    if (count($nodes) < 2) {
        return '<p class="sw-muted">Noch kennt dich kein Bot näher. Sprich mit ihnen – in der Gruppe, im Flüsterchat oder in der Taverne –, dann merken sie sich dich.</p>';
    }
    if (function_exists('sw_sw_asset')) wp_enqueue_script('sw-bots', sw_sw_asset('bots.js'), [], null, true);
    $sid = 'sw-sb-mynet-' . (int) $mine[$name]['guid'];
    return '<p class="sw-muted">Nur du siehst diesen Abschnitt. ' . ($known ? $known . ' Bot' . ($known === 1 ? ' kennt' : 's kennen') . ' dich.' : 'Noch kennt dich kein Bot näher.') . '</p>'
        . '<div class="sw-bz-wrap sw-sb-relnet" data-src="' . esc_attr($sid) . '"><p class="sw-bz-hint">Tippe auf einen Bot für seinen Steckbrief. '
        . 'Punkte lassen sich verschieben, die Ansicht mit den Knöpfen oder Strg + Mausrad zoomen.</p></div>'
        . '<script type="application/json" id="' . esc_attr($sid) . '">'
        . wp_json_encode(['mode' => 'ego', 'nodes' => $nodes, 'edges' => $edges], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>';
}

// Ruhestand/Neuling-Hinweis (nur Bots) direkt unter den Kennzahlen – vor dem Beziehungsgraph (Priorität 10)
add_filter('sw_charakter_nach_werten', function ($html, $p) {
    if (empty($p['bot']) || !sw_sw_on('steckbriefe')) return $html;
    try {
        $db = sw_sb_db();
        $st = $db ? sw_sb_status($db, (int) $p['guid']) : null;
        if ($db) mysqli_close($db);
    } catch (Throwable $e) {
        error_log('[steckbriefe] Ruhestand: ' . $e->getMessage());
        return $html;
    }
    return sw_sb_status_html($st) . $html;
}, 5, 2);

add_filter('sw_charakter_nach_werten', function ($html, $p) {
    // Eigener Charakter des Angemeldeten: „Bots, die dich kennen“ (nur für ihn)
    if (empty($p['bot']) && is_user_logged_in() && sw_sw_on('steckbriefe')) {
        try {
            $db = sw_sb_db();
            $net = $db ? sw_sb_mynet($db, (string) $p['name']) : '';
            if ($db) mysqli_close($db);
        } catch (Throwable $e) {
            error_log('[steckbriefe] eigener Charakter: ' . $e->getMessage());
            $net = '';
        }
        if ($net === '') return $html;
        sw_sb_assets();
        return $html . '<section class="sw-sb sw-char-rel"><h2>Bots, die dich kennen</h2>' . $net . '</section>';
    }
    if (empty($p['bot']) || !sw_sw_on('steckbriefe')) return $html; // fremde Spielercharaktere: nichts
    try {
        $db = sw_sb_db();
        if (!$db) return $html;
        $c = sw_sb_bot($db, (string) $p['name']);
        $net = $c ? sw_sb_relnet($db, $c, sw_sb_extra(sw_sb_story_row((int) $c['guid']))) : '';
        mysqli_close($db);
    } catch (Throwable $e) {
        error_log('[steckbriefe] Charakterseite: ' . $e->getMessage());
        return $html;
    }
    if ($net === '') return $html;
    sw_sb_assets();
    return $html . '<section class="sw-sb sw-char-rel"><h2>' . ($c['rels'] ? 'Freunde und Rivalen' : (!empty($c['guildid']) ? 'Umfeld in der Gilde' : 'Bekanntschaften')) . '</h2>' . $net
        . '<p class="sw-muted"><a href="' . esc_url(sw_sb_url((string) $p['name'])) . '">Steckbrief von ' . esc_html($p['name']) . ' →</a></p></section>';
}, 10, 2);
