<?php
/*
 * Funktion „interview“ – Bot-Interview im Azeroth-Kurier.
 *   Jede Ausgabe bekommt ein kurzes Gespräch (4–6 Fragen) mit EINEM Bot über seinen Tag, gebaut aus seinen echten Erlebnissen der
 *   letzten 24 Stunden vor der Ausgabe: Ereignis-Feed (sw_livemap_feed), neue Erinnerungen (mod_pbc_memories, mod_ollama_chat_memories),
 *   neue Tagebuch-Kapitel (mod_pbc_chronicle), dazu Stufe, Ort, Gilde und Wesen (mod_ollama_chat_personality). Hintergrund (Lebensgeschichte,
 *   Bekanntschaften) kommt aus steckbriefe.php, wenn geladen.
 *   Wahl: Ist die Funktion „steckbriefe“ geladen, nehmen wir bevorzugt deren „Bot des Tages“ (wartet bis zu 3 h nach der Ausgabe auf ihn,
 *   braucht mindestens SW_IV_BOTD_MIN Erlebnisse) und verlinken seinen Steckbrief; sonst den Bot mit den meisten Erlebnissen.
 *   Porträt nur, wenn der Steckbrief schon eins hat – keine eigenen Bild-KI-Aufrufe.
 *   Nur Bots (RNDBOT-Konten). Namen echter Spieler werden in allem, was ans Sprachmodell geht und zurückkommt, durch „ein Abenteurer“ ersetzt;
 *   Gespräche mit Spielern (mod_pbc_history, mod_ollama_chat_history) gehen nur als Anzahl ein, nie als Text.
 *   Erzeugt wird NACH der Ausgabe per einmaligem Cron-Ereignis (Hook sw_zeitung_nach_erstellen). Ein KI-Aufruf pro Ausgabe
 *   (höchstens ein zweiter Versuch). Ergebnis in Post-Meta „sw_iv“. Anzeige per the_content nur mit sw_sw_on('interview').
 *   WP-CLI: wp sw-kurier rubriken [<post-id>] [--neu] [--nur=interview]
 */
defined('ABSPATH') || exit;

const SW_IV_META = 'sw_iv';
const SW_IV_MAX_TRIES = 2;
const SW_IV_BOTD_MIN = 2;      // so viele Erlebnisse (24 h) braucht der Bot des Tages, sonst wählen wir selbst
const SW_IV_WAIT = 3 * 3600;   // so lange nach der Ausgabe auf den Bot des Tages warten (der entsteht erst nach 06:20)
const SW_IV_AH_BOTS = [2, 3, 4]; // Auktionshaus-Vorlagen, keine Interviewpartner
const SW_IV_SKIN = ['human' => 1, 'orc' => 2, 'dwarf' => 3, 'nightelf' => 4, 'undead' => 5, 'tauren' => 6, 'gnome' => 7, 'troll' => 8, 'bloodelf' => 10, 'draenei' => 11];

// ---------------------------------------------------------------- Grundlagen
function sw_iv_is_issue($post): bool {
    $p = get_post($post);
    return $p instanceof WP_Post && $p->post_type === 'post' && has_category(defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', $p);
}
function sw_iv_issue_ts(int $postId): int {
    return (int) get_post_time('U', true, $postId);
}
function sw_iv_fix(string $s): string {
    return function_exists('sw_lm_fix_text') ? sw_lm_fix_text($s) : $s;
}
function sw_iv_area(int $zone): string {
    return function_exists('sw_p_area') ? sw_p_area($zone) : '';
}
function sw_iv_race(int $r): string {
    return defined('SW_P_RACE') ? (string) (SW_P_RACE[$r] ?? '') : '';
}
function sw_iv_class(int $c): string {
    return defined('SW_P_CLASS') ? (string) (SW_P_CLASS[$c][0] ?? '') : '';
}
function sw_iv_faction(int $race): string {
    return in_array($race, [1, 3, 4, 7, 11], true) ? 'Allianz' : 'Horde';
}
function sw_iv_pers_label(string $key): string {
    if ($key === '') return '';
    return function_exists('sw_sb_pers_label') ? sw_sb_pers_label($key) : ucfirst(strtolower(str_replace('_', ' ', $key)));
}
function sw_iv_icon(int $race, int $gender): string {
    $stem = array_search($race, SW_IV_SKIN, true) ?: 'human';
    return home_url('/zam/images/wow/icons/large/achievement_character_' . $stem . '_' . ($gender === 1 ? 'female' : 'male') . '.jpg');
}

/** Kleingeschriebene Namen echter Spieler (wie steckbriefe.php; ohne die Funktion: alle Nicht-RNDBOT-Charaktere). */
function sw_iv_player_names($db): array {
    if (function_exists('sw_sb_player_names')) return (array) sw_sb_player_names($db);
    $n = sw_lm_db_names();
    $set = [];
    foreach (sw_lm_rows($db, "SELECT c.name, c.deleteInfos_Name AS dn FROM {$n['char']}.characters c
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account LEFT JOIN {$n['auth']}.account d ON d.id = c.deleteInfos_Account
        WHERE NOT (UPPER(COALESCE(a.username, d.username, '')) LIKE 'RNDBOT%')") as $r) {
        foreach ([$r['name'], $r['dn']] as $x) {
            $x = mb_strtolower(trim((string) $x));
            if (mb_strlen($x) >= 2) $set[$x] = 1;
        }
    }
    return $set;
}

function sw_iv_scrub(string $text, array $set): string {
    $text = sw_iv_fix($text);
    if (!$set) return $text;
    if (function_exists('sw_sb_scrub')) return sw_sb_scrub($text, $set);
    return (string) preg_replace_callback('/\p{L}[\p{L}\'’]*/u', fn($m) => isset($set[mb_strtolower($m[0])]) ? 'ein Abenteurer' : $m[0], $text);
}

function sw_iv_scrub_deep($v, array $set) {
    if (is_string($v)) return sw_iv_scrub($v, $set);
    if (is_array($v)) {
        foreach ($v as $k => $x) $v[$k] = sw_iv_scrub_deep($x, $set);
    }
    return $v;
}

/** Erinnerungen ohne Privates oder Technisches (wie steckbriefe.php). */
function sw_iv_harmless(string $t): bool {
    if (function_exists('sw_sb_harmless')) return sw_sb_harmless($t);
    return !preg_match('/(echte[nr]?\s+name|telefon|handy|adresse|wohnst|wohne|discord|whatsapp|insta|e-?mail|@|https?:|www\.|\d{4,}|jahre\s+alt|schule|arbeit|job\b|'
        . 'passwort|account|konto|server|\bbot|\bki\b|künstlich|chatgpt|ollama|sex|nackt|kuss|küss|verliebt|heirat|\bbett\b|drogen|politik)/iu', $t);
}

// ---------------------------------------------------------------- Erlebnisse eines Bots
/** Die echten Erlebnisse eines Bots im Zeitraum (nur Fakten, schon ohne Spielernamen) und eine Punktzahl. */
function sw_iv_day($db, int $guid, int $from, int $to, array $set): array {
    $n = sw_lm_db_names();
    $d = ['stufenaufstiege' => [], 'erfolge' => [], 'seltene_gegner_erlegt' => [], 'bosse_besiegt' => [], 'zweikaempfe' => [],
        'niederlagen' => [], 'missgeschicke' => [], 'orte' => [], 'neue_erinnerungen' => [], 'neue_tagebuchkapitel' => []];
    $feed = sw_lm_rows($db, "SELECT f.type, f.ts, f.guid, f.name, f.is_bot, f.zone, f.target_guid, f.target_name, f.target_bot, f.value,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry AND f.type IN ('rare', 'boss', 'death', 'defeat')
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        WHERE (f.guid = $guid OR (f.target_guid = $guid AND f.type IN ('pvp', 'duel'))) AND f.ts BETWEEN $from AND $to ORDER BY f.ts");
    foreach ($feed as $e) {
        $ort = sw_iv_area((int) $e['zone']);
        $zeit = wp_date('H:i', (int) $e['ts']);
        $mine = (int) $e['guid'] === $guid;
        if ($mine && $ort !== '') $d['orte'][$ort] = 1;
        switch ($e['type']) {
            case 'level':
                $d['stufenaufstiege'][] = ['neue_stufe' => (int) $e['value'], 'ort' => $ort, 'uhrzeit' => $zeit];
                break;
            case 'achievement':
                if ($e['target_name'] !== '') $d['erfolge'][$e['target_name']] = 1;
                break;
            case 'rare':
                $d['seltene_gegner_erlegt'][] = ['gegner' => (string) $e['creature'], 'ort' => $ort, 'uhrzeit' => $zeit];
                break;
            case 'boss':
                $d['bosse_besiegt'][] = ['boss' => (string) $e['creature'], 'ort' => $ort, 'uhrzeit' => $zeit];
                break;
            case 'defeat':
            case 'death':
                $d['niederlagen'][] = ['besiegt_von' => (string) ($e['creature'] ?: 'unbekannt'), 'ort' => $ort, 'uhrzeit' => $zeit];
                break;
            case 'pvp':
            case 'duel':
                $art = $e['type'] === 'duel' ? 'Duell' : 'Kampf';
                if ($mine && (int) $e['target_guid'] === $guid) {
                    $d['missgeschicke'][] = ['was' => 'starb ohne Fremdeinwirkung, die genaue Ursache ist nicht überliefert', 'ort' => $ort, 'uhrzeit' => $zeit];
                } elseif ($mine) {
                    $d['zweikaempfe'][] = ['art' => $art, 'ausgang' => 'gewonnen', 'gegner' => $e['target_bot'] ? (string) $e['target_name'] : 'ein Abenteurer', 'ort' => $ort];
                } else {
                    $d['zweikaempfe'][] = ['art' => $art, 'ausgang' => 'verloren', 'gegner' => $e['is_bot'] ? (string) $e['name'] : 'ein Abenteurer', 'ort' => $ort];
                }
                break;
        }
    }
    $d['erfolge'] = array_slice(array_keys($d['erfolge']), -6);
    foreach (['stufenaufstiege', 'seltene_gegner_erlegt', 'bosse_besiegt', 'zweikaempfe', 'niederlagen', 'missgeschicke'] as $k) $d[$k] = array_slice($d[$k], -6);
    $d['orte'] = array_slice(array_keys($d['orte']), 0, 6);

    $fromSql = "FROM_UNIXTIME($from)";
    $toSql = "FROM_UNIXTIME($to)";
    foreach (sw_lm_rows($db, "SELECT memory_text AS t, importance FROM {$n['char']}.mod_pbc_memories WHERE bot_guid = $guid AND created_at BETWEEN $fromSql AND $toSql
        UNION ALL SELECT memory_text, importance FROM {$n['char']}.mod_ollama_chat_memories WHERE bot_guid = $guid AND created_at BETWEEN $fromSql AND $toSql
        ORDER BY importance DESC LIMIT 40") as $m) {
        $t = trim(sw_iv_fix((string) $m['t']));
        if ($t === '' || mb_strlen($t) > 420 || !sw_iv_harmless($t)) continue;
        $d['neue_erinnerungen'][] = sw_iv_scrub($t, $set);
        if (count($d['neue_erinnerungen']) >= 6) break;
    }
    foreach (sw_lm_rows($db, "SELECT title, chapter_text FROM {$n['char']}.mod_pbc_chronicle WHERE bot_guid = $guid AND created_at BETWEEN $fromSql AND $toSql
        ORDER BY created_at DESC LIMIT 2") as $k) {
        $title = function_exists('sw_p_title') ? sw_p_title((string) $k['title']) : (string) $k['title'];
        $d['neue_tagebuchkapitel'][] = ['titel' => sw_iv_scrub($title, $set),
            'auszug' => mb_strimwidth(sw_iv_scrub(preg_replace('/\s+/u', ' ', (string) $k['chapter_text']), $set), 0, 700, ' …')];
    }
    // Gespräche mit anderen nur als Anzahl – die Texte stammen auch von echten Spielern
    $talk = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.mod_pbc_history WHERE author_guid = $guid AND `timestamp` BETWEEN $fromSql AND $toSql")[0]['n'] ?? 0)
        + (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.mod_ollama_chat_history WHERE bot_guid = $guid AND `timestamp` BETWEEN $fromSql AND $toSql")[0]['n'] ?? 0);
    if ($talk > 0) $d['gespraeche_gefuehrt'] = $talk;

    $score = count($d['stufenaufstiege']) + min(5, count($d['erfolge'])) + 2 * count($d['seltene_gegner_erlegt']) + 5 * count($d['bosse_besiegt'])
        + 2 * count($d['zweikaempfe']) + 2 * min(3, count($d['niederlagen'])) + count($d['missgeschicke'])
        + 2 * count($d['neue_erinnerungen']) + 4 * count($d['neue_tagebuchkapitel']);
    return ['heute' => array_filter($d, fn($x) => $x !== [] && $x !== 0), 'score' => $score];
}

/** Bots mit den meisten Erlebnissen im Zeitraum (grob in SQL bewertet). */
function sw_iv_candidates($db, int $from, int $to, array $exclude): array {
    $n = sw_lm_db_names();
    $ex = implode(',', array_map('intval', array_merge(SW_IV_AH_BOTS, $exclude)));
    return sw_lm_rows($db, "SELECT c.guid, c.name,
            LEAST(s.ach, 5) + s.lvl + 5 * s.boss + 2 * LEAST(s.rare, 6) + 2 * LEAST(s.pvp, 6) + 2 * LEAST(s.defeat, 3)
            + 2 * LEAST(COALESCE(m.n, 0), 6) + 4 * LEAST(COALESCE(ch.n, 0), 2) AS score
        FROM (SELECT guid, SUM(type = 'boss') AS boss, SUM(type = 'rare') AS rare, SUM(type = 'achievement') AS ach, SUM(type = 'level') AS lvl,
                SUM(type IN ('pvp', 'duel') AND target_guid <> guid) AS pvp, SUM(type = 'defeat') AS defeat
            FROM {$n['char']}.sw_livemap_feed WHERE is_bot = 1 AND ts BETWEEN $from AND $to GROUP BY guid) s
        JOIN {$n['char']}.characters c ON c.guid = s.guid JOIN {$n['auth']}.account a ON a.id = c.account AND UPPER(a.username) LIKE 'RNDBOT%'
        LEFT JOIN (SELECT bot_guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_memories WHERE created_at BETWEEN FROM_UNIXTIME($from) AND FROM_UNIXTIME($to) GROUP BY bot_guid) m ON m.bot_guid = c.guid
        LEFT JOIN (SELECT bot_guid, COUNT(*) AS n FROM {$n['char']}.mod_pbc_chronicle WHERE created_at BETWEEN FROM_UNIXTIME($from) AND FROM_UNIXTIME($to) GROUP BY bot_guid) ch ON ch.bot_guid = c.guid
        WHERE c.deleteInfos_Account IS NULL AND c.guid NOT IN ($ex)
        ORDER BY score DESC LIMIT 8");
}

/** Stammdaten eines Bots (nur RNDBOT, nicht gelöscht) oder null. */
function sw_iv_char($db, int $guid): ?array {
    $n = sw_lm_db_names();
    $c = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, c.zone, g.name AS guild, p.personality, t.prompt AS pers_prompt
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = c.guid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality_templates t ON t.`key` = p.personality
        WHERE c.guid = $guid AND UPPER(a.username) LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL LIMIT 1");
    return $c[0] ?? null;
}

/** Wer wird interviewt? Bot des Tages (wenn genug erlebt) oder der Bot mit den meisten Erlebnissen. */
function sw_iv_pick($db, int $postId, int $from, int $to, array $set): ?array {
    $date = wp_date('Y-m-d', sw_iv_issue_ts($postId));
    if (function_exists('sw_sb_botd_view')) {
        $b = (array) get_option('sw_sb_botd', []);
        if (($b['date'] ?? '') === $date && !empty($b['guid'])) {
            $c = sw_iv_char($db, (int) $b['guid']);
            if ($c) {
                $day = sw_iv_day($db, (int) $c['guid'], $from, $to, $set);
                if ($day['score'] >= SW_IV_BOTD_MIN) return ['char' => $c, 'day' => $day, 'botd' => true];
            }
        }
    }
    $hist = (array) get_option('sw_iv_hist', []);
    $cut = wp_date('Y-m-d', time() - 30 * DAY_IN_SECONDS);
    $recent = array_keys(array_filter($hist, fn($d) => $d >= $cut));
    $best = null;
    foreach (array_slice(sw_iv_candidates($db, $from, $to, $recent), 0, 4) as $cand) { // grobe Wahl in SQL, genaue Punkte für die besten
        $c = sw_iv_char($db, (int) $cand['guid']);
        if (!$c) continue;
        $day = sw_iv_day($db, (int) $c['guid'], $from, $to, $set);
        if (!$best || $day['score'] > $best['day']['score']) $best = ['char' => $c, 'day' => $day, 'botd' => false];
    }
    return $best && $best['day']['score'] > 0 ? $best : null;
}

/** Fakten fürs Sprachmodell: heute (24 h) und etwas Hintergrund. */
function sw_iv_facts($db, array $pick, int $to, array $set): array {
    $c = $pick['char'];
    $f = ['datum_der_ausgabe' => wp_date('l, j. F Y', $to), 'name' => $c['name'], 'geschlecht' => (int) $c['gender'] === 1 ? 'weiblich' : 'männlich',
        'volk' => sw_iv_race((int) $c['race']), 'klasse' => sw_iv_class((int) $c['class']), 'stufe' => (int) $c['level'],
        'fraktion' => sw_iv_faction((int) $c['race']), 'gilde' => $c['guild'] ?: null, 'gerade_in' => sw_iv_area((int) $c['zone']) ?: null,
        // Wesen als erzählte Beschreibung (Steckbriefe), nicht als Sprechanweisung des Chat-Moduls
        'wesen' => $c['personality'] ? ((function_exists('sw_sb_wesen') ? sw_sb_wesen($c) : '') ?: sw_iv_pers_label($c['personality'])) : null,
        'heute' => $pick['day']['heute']];
    // Hintergrund aus den Steckbriefen (schon ohne Spielernamen), sonst ein paar ältere Erinnerungen
    $bg = [];
    if (function_exists('sw_sb_story_row')) {
        $s = sw_sb_story_row((int) $c['guid']);
        if (!empty($s['story'])) $bg['lebensgeschichte'] = (string) $s['story'];
    }
    if (function_exists('sw_sb_bot')) {
        $sb = sw_sb_bot($db, (string) $c['name']);
        if ($sb) {
            $bg['bekanntschaften'] = array_slice(array_map(fn($r) => ($r['dir'] === 'out' ? 'über ' . $r['other']['name'] . ': ' : 'was ' . $r['other']['name'] . ' über '
                . ((int) $c['gender'] === 1 ? 'sie' : 'ihn') . ' denkt: ') . mb_strimwidth((string) $r['text'], 0, 200, '…'), (array) $sb['rels']), 0, 3);
            if (empty($bg['lebensgeschichte'])) $bg['aeltere_erinnerungen'] = array_slice((array) $sb['memories'], 0, 3);
        }
    }
    $f['frueher'] = array_filter($bg);
    $f = array_filter($f, fn($x) => $x !== null && $x !== [] && $x !== '');
    // Doppelt hält besser: alles, was hinausgeht, ohne Spielernamen – Name/Volk/Klasse des Bots bleiben unangetastet
    foreach (['heute', 'frueher', 'gilde', 'gerade_in'] as $k) {
        if (isset($f[$k])) $f[$k] = sw_iv_scrub_deep($f[$k], $set);
    }
    return $f;
}

// ---------------------------------------------------------------- Sprachmodell
function sw_iv_llm(array $facts) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_iv_z', 'sw_z_openrouter() fehlt.');
    $system = 'Du bist Reporter des "Azeroth-Kurier", einer Tageszeitung in der Welt von World of Warcraft. Du führst ein kurzes, lebendiges Interview '
        . 'mit einem Bewohner Azeroths über seinen Tag. Auf Deutsch, mit Augenzwinkern; der Reporter duzt sein Gegenüber. Der Interviewte antwortet in '
        . 'der Ich-Form, ganz in seinem Wesen und passend zu Volk und Klasse. Strenge Regeln: Fragen und Antworten stützen sich nur auf die gelieferten Fakten. '
        . '"heute" sind seine echten Erlebnisse der letzten 24 Stunden – darum geht es vor allem. "frueher" ist nur Hintergrund und darf höchstens in einer '
        . 'Frage vorkommen (als "neulich"). Antworten dürfen Gefühle, Meinungen, Vermutungen, Pläne und Witze ÜBER die Fakten enthalten, aber keine neuen '
        . 'Erlebnisse: keine zusätzlichen Handlungen, Gegner, Tiere, Gegenstände, Orte, Personen oder Reaktionen anderer, keine ausgedachten Ursachen. '
        . 'Namen, Orte und Zahlen exakt übernehmen. Ist eine Ursache unbekannt, weiß der Interviewte sie selbst nicht. '
        . '"ein Abenteurer" bleibt anonym und wird nie näher beschrieben. Ist wenig passiert, stellt der Reporter nur 4 Fragen und der Interviewte scherzt '
        . 'darüber, dass wenig los war – statt etwas dazuzuerfinden. '
        . 'Keine Erwähnung von Bots, KI, Servern, Spielern als Menschen oder Technik – alle sind Bewohner Azeroths. Antworte nur mit JSON.';
    $user = "Fakten:\n" . wp_json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Antworte mit JSON {"titel": "Überschrift: ein kurzes, knackiges Zitat aus dem Interview, ohne Anführungszeichen", '
        . '"vorspann": "1 bis 2 Sätze Einleitung in der dritten Person: wer, wo, was heute los war", '
        . '"fragen": [{"frage": "kurze, neugierige Frage", "antwort": "1 bis 3 Sätze"}]} mit 4 bis 6 Fragen.';
    $model = function_exists('sw_z_env') ? sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash') : (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
    $j = sw_z_openrouter(['model' => $model, 'temperature' => 0.85, 'max_tokens' => 2000, 'reasoning' => ['enabled' => false],
        'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]], 75);
    if (is_wp_error($j)) return new WP_Error('sw_iv_ki', $j->get_error_message());
    $txt = trim((string) preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $out = json_decode($txt, true);
    if (!is_array($out)) return new WP_Error('sw_iv_ki', 'Antwort war kein JSON: ' . mb_substr($txt, 0, 200));
    return ['data' => $out, 'kosten' => (float) ($j['usage']['cost'] ?? 0), 'modell' => $model];
}

function sw_iv_clean(string $s, array $set, int $max): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_strimwidth(sw_iv_scrub($s, $set), 0, $max, ' …');
}

/** Erzeugt das Interview einer Ausgabe (einmal; $force = neu) und speichert es in Post-Meta. */
function sw_iv_generate(int $postId, bool $force = false) {
    if (!sw_iv_is_issue($postId)) return new WP_Error('sw_iv_post', 'Keine Ausgabe des Azeroth-Kurier: ' . $postId);
    $have = get_post_meta($postId, SW_IV_META, true);
    if (!$force && is_array($have) && !empty($have['fragen'])) return $have;
    $tries = (int) get_post_meta($postId, '_sw_iv_versuche', true);
    if (!$force && $tries >= SW_IV_MAX_TRIES) return new WP_Error('sw_iv_genug', 'Schon ' . $tries . ' Versuche für diese Ausgabe.');
    if (!function_exists('sw_lm_connect')) return new WP_Error('sw_iv_lm', 'sw_lm_connect() fehlt.');
    $db = sw_lm_connect();
    if (!$db) return new WP_Error('sw_iv_db', 'Spieldatenbank nicht erreichbar.');
    try {
        $to = sw_iv_issue_ts($postId);
        $from = $to - DAY_IN_SECONDS;
        $set = sw_iv_player_names($db);
        $pick = sw_iv_pick($db, $postId, $from, $to, $set);
        if (!$pick) return new WP_Error('sw_iv_none', 'Kein Bot mit Erlebnissen im Zeitraum gefunden.');
        $facts = sw_iv_facts($db, $pick, $to, $set);
    } finally {
        mysqli_close($db);
    }
    update_post_meta($postId, '_sw_iv_versuche', $tries + 1);
    $r = sw_iv_llm($facts);
    if (is_wp_error($r)) return $r;

    $c = $pick['char'];
    $qa = [];
    foreach ((array) ($r['data']['fragen'] ?? []) as $x) {
        if (!is_array($x)) continue;
        $q = sw_iv_clean((string) ($x['frage'] ?? ''), $set, 300);
        $a = sw_iv_clean((string) ($x['antwort'] ?? ''), $set, 700);
        if ($q !== '' && $a !== '') $qa[] = ['f' => $q, 'a' => $a];
    }
    if (count($qa) < 3) return new WP_Error('sw_iv_ki', 'Zu wenige Fragen in der Antwort (' . count($qa) . ').');
    $img = 0;
    if (function_exists('sw_sb_story_row')) $img = (int) (sw_sb_story_row((int) $c['guid'])['image_id'] ?? 0);
    if (!$img && $pick['botd']) $img = (int) (get_option('sw_sb_botd')['image_id'] ?? 0);
    $data = [
        'guid' => (int) $c['guid'], 'name' => (string) $c['name'], 'race' => (int) $c['race'], 'class' => (int) $c['class'], 'gender' => (int) $c['gender'],
        'level' => (int) $c['level'], 'guild' => sw_iv_scrub((string) $c['guild'], $set), 'personality' => (string) $c['personality'],
        'botd' => (bool) $pick['botd'], 'image_id' => $img, 'erlebnisse' => (int) $pick['day']['score'],
        'titel' => trim(sw_iv_clean((string) ($r['data']['titel'] ?? ''), $set, 140), " \"„“”'»«"),
        'vorspann' => sw_iv_clean((string) ($r['data']['vorspann'] ?? ''), $set, 500),
        'fragen' => array_slice($qa, 0, 6), 'zeit' => time(), 'modell' => $r['modell'], 'kosten' => $r['kosten'],
    ];
    update_post_meta($postId, SW_IV_META, wp_slash($data));
    $hist = (array) get_option('sw_iv_hist', []);
    $hist[(int) $c['guid']] = wp_date('Y-m-d', $to);
    update_option('sw_iv_hist', array_slice($hist, -200, null, true), false);
    return $data;
}

// ---------------------------------------------------------------- Zeitplan: nach der Ausgabe, nie beim Seitenaufruf
/** Steckbriefe aktiv, aber ihr Bot des Tages für den Ausgabetag fehlt noch? */
function sw_iv_wait_for_botd(int $postId): bool {
    if (!function_exists('sw_sb_make_botd') || !function_exists('sw_sw_state') || sw_sw_state('steckbriefe') === 'aus') return false;
    $b = (array) get_option('sw_sb_botd', []);
    return ($b['date'] ?? '') !== wp_date('Y-m-d', sw_iv_issue_ts($postId));
}

add_action('sw_zeitung_nach_erstellen', function ($postId) {
    try {
        $postId = (int) $postId;
        if ($postId > 0 && get_post_status($postId) === 'publish' && !wp_next_scheduled('sw_iv_erzeugen', [$postId, 0])) {
            wp_schedule_single_event(time() + 90, 'sw_iv_erzeugen', [$postId, 0]);
        }
    } catch (Throwable $e) {
        error_log('[interview] planen: ' . $e->getMessage());
    }
}, 10, 1);

add_action('sw_iv_erzeugen', function ($postId, $try = 0) {
    try {
        $postId = (int) $postId;
        $try = (int) $try;
        $ts = sw_iv_issue_ts($postId);
        if (time() - $ts > 2 * DAY_IN_SECONDS) return; // alte Ausgaben nicht nachträglich
        $have = get_post_meta($postId, SW_IV_META, true);
        if (is_array($have) && !empty($have['fragen'])) return;
        if ($try < 20 && time() < $ts + SW_IV_WAIT && sw_iv_wait_for_botd($postId)) {
            wp_schedule_single_event(time() + 15 * MINUTE_IN_SECONDS, 'sw_iv_erzeugen', [$postId, $try + 1]);
            return;
        }
        $r = sw_iv_generate($postId);
        if (is_wp_error($r)) {
            error_log('[interview] Ausgabe ' . $postId . ': ' . $r->get_error_message());
            if ($r->get_error_code() === 'sw_iv_ki' && (int) get_post_meta($postId, '_sw_iv_versuche', true) < SW_IV_MAX_TRIES) {
                wp_schedule_single_event(time() + 30 * MINUTE_IN_SECONDS, 'sw_iv_erzeugen', [$postId, $try + 21]);
            }
        }
    } catch (Throwable $e) {
        error_log('[interview] erzeugen: ' . $e->getMessage());
    }
}, 10, 2);

// ---------------------------------------------------------------- WP-CLI (gemeinsam mit horoskop.php)
if (defined('WP_CLI') && WP_CLI) {
    if (!function_exists('sw_kr_cli')) {
        function sw_kr_cli($args, $assoc): void {
            $id = (int) ($args[0] ?? 0);
            if (!$id) {
                $p = get_posts(['category_name' => defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', 'post_status' => 'publish', 'numberposts' => 1,
                    'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => true]);
                $id = $p ? (int) $p[0]->ID : 0;
            }
            if (!$id) WP_CLI::error('Keine Ausgabe gefunden.');
            WP_CLI::log('Ausgabe ' . $id . ': ' . get_the_title($id));
            do_action('sw_kurier_rubriken', $id, !empty($assoc['neu']), (string) ($assoc['nur'] ?? ''));
        }
        WP_CLI::add_command('sw-kurier rubriken', 'sw_kr_cli', [
            'shortdesc' => 'Erzeugt die Rubriken (Horoskop, Interview) für eine Ausgabe des Azeroth-Kurier, ohne die Ausgabe selbst zu ändern.',
            'synopsis' => [
                ['type' => 'positional', 'name' => 'post-id', 'optional' => true, 'description' => 'Beitrags-ID der Ausgabe (Standard: neueste)'],
                ['type' => 'flag', 'name' => 'neu', 'optional' => true, 'description' => 'auch wenn die Rubrik schon da ist (neuer KI-Aufruf)'],
                ['type' => 'assoc', 'name' => 'nur', 'optional' => true, 'options' => ['horoskop', 'interview', 'sport'], 'description' => 'nur eine Rubrik'],
            ],
        ]);
    }
    add_action('sw_kurier_rubriken', function ($postId, $force, $nur) {
        if ($nur !== '' && $nur !== 'interview') return;
        try {
            $r = sw_iv_generate((int) $postId, (bool) $force);
        } catch (Throwable $e) {
            $r = new WP_Error('sw_iv_fehler', $e->getMessage());
        }
        if (is_wp_error($r)) { WP_CLI::warning('Interview: ' . $r->get_error_message()); return; }
        WP_CLI::log('Interview mit ' . $r['name'] . ($r['botd'] ? ' (Bot des Tages)' : '') . ', ' . $r['erlebnisse'] . ' Erlebnis-Punkte – „' . $r['titel'] . '“');
        WP_CLI::log('  ' . $r['vorspann']);
        foreach ($r['fragen'] as $x) WP_CLI::log('  F: ' . $x['f'] . "\n  A: " . $x['a']);
        WP_CLI::success('Interview gespeichert' . (!empty($r['kosten']) ? sprintf(' (%.4f $)', $r['kosten']) : '') . '.');
    }, 10, 3);
}

// ---------------------------------------------------------------- Anzeige in der Ausgabe
function sw_iv_html(array $d): string {
    $name = (string) $d['name'];
    $img = (int) ($d['image_id'] ?? 0);
    if (!$img && function_exists('sw_sb_story_row')) $img = (int) (sw_sb_story_row((int) $d['guid'])['image_id'] ?? 0); // Porträt kam später
    $pic = $img ? wp_get_attachment_image($img, 'medium', false, ['class' => 'sw-iv-portrait', 'loading' => 'lazy', 'alt' => 'Porträt von ' . $name . ' (KI-Bild)']) : '';
    $pic = $pic ? '<figure class="sw-iv-fig">' . $pic . '<figcaption>KI-Porträt</figcaption></figure>'
        : '<figure class="sw-iv-fig is-icon"><img src="' . esc_url(sw_iv_icon((int) $d['race'], (int) $d['gender'])) . '" alt="" width="56" height="56" loading="lazy" decoding="async"></figure>';
    $meta = 'Stufe ' . (int) $d['level'] . ' ' . sw_iv_race((int) $d['race']) . ' ' . sw_iv_class((int) $d['class']) . ' · ' . sw_iv_faction((int) $d['race'])
        . ($d['guild'] !== '' ? ' · <' . $d['guild'] . '>' : '') . '';
    $h = '<section class="sw-iv" aria-label="Interview"><p class="sw-z-rubrik">Das Interview' . (!empty($d['botd']) ? ' · Bot des Tages' : '') . '</p>'
        . ($d['titel'] !== '' ? '<h3 class="sw-iv-title">„' . esc_html($d['titel']) . '“</h3>' : '')
        . '<div class="sw-iv-head">' . $pic . '<div class="sw-iv-id"><div class="sw-iv-who">' . esc_html($name) . '</div><div class="sw-iv-meta">' . esc_html($meta) . '</div></div></div>'
        . ($d['vorspann'] !== '' ? '<p class="sw-iv-lead">' . esc_html($d['vorspann']) . '</p>' : '') . '<div class="sw-iv-qa">';
    foreach ((array) $d['fragen'] as $x) {
        $h .= '<div class="sw-iv-pair"><p class="sw-iv-q"><span class="sw-iv-speaker">Kurier:</span> ' . esc_html($x['f']) . '</p>'
            . '<p class="sw-iv-a"><span class="sw-iv-speaker">' . esc_html($name) . ':</span> ' . esc_html($x['a']) . '</p></div>';
    }
    $h .= '</div>';
    // Name/Steckbriefzeile (oben), Verweise und Hinweis als <div>: die Vorlese-Funktion liest nur Überschriften, Absätze und Listen
    $links = [];
    if (function_exists('sw_sw_on') && sw_sw_on('steckbriefe') && function_exists('sw_sb_url')) {
        $links[] = '<a href="' . esc_url(sw_sb_url($name)) . '">' . ((int) $d['gender'] === 1 ? 'Ihr' : 'Sein') . ' Steckbrief →</a>';
    }
    $links[] = '<a href="' . esc_url(home_url('/charakter/' . rawurlencode($name) . '/')) . '">Ausrüstung und Erfolge →</a>';
    $h .= '<div class="sw-iv-foot"><span class="sw-iv-note">Aufgeschrieben aus ' . esc_html($name) . 's Erlebnissen der letzten 24 Stunden (KI).</span>'
        . '<span class="sw-iv-links">' . implode(' ', $links) . '</span></div>';
    return $h . '</section>';
}

function sw_iv_insert(string $c, string $html, array $anchors): string {
    foreach ($anchors as $a) {
        $pos = strpos($c, $a);
        if ($pos !== false) return substr_replace($c, $html, $pos, 0);
    }
    return $c . '<div class="sw-z">' . $html . '</div>';
}

function sw_iv_visible_here(): int {
    if (!function_exists('sw_sw_on') || !sw_sw_on('interview') || !is_singular('post')) return 0;
    $id = (int) get_queried_object_id();
    return sw_iv_is_issue($id) ? $id : 0;
}

add_filter('the_content', function ($c) {
    try {
        if (!in_the_loop() || !is_main_query()) return $c;
        $id = sw_iv_visible_here();
        if (!$id || (int) get_the_ID() !== $id) return $c;
        $d = get_post_meta($id, SW_IV_META, true);
        if (!is_array($d) || empty($d['fragen'])) return $c;
        // Nach den Artikeln, vor „Gesucht!“ – sonst so weit oben wie möglich vor dem Fuß
        return sw_iv_insert($c, sw_iv_html($d), ['<section class="sw-z-wanted-wrap"', '<section class="sw-z-short"', '<aside class="sw-z-diary"', '<footer class="sw-z-foot"']);
    } catch (Throwable $e) {
        error_log('[interview] anzeigen: ' . $e->getMessage());
        return $c;
    }
}, 15);

add_action('wp_enqueue_scripts', function () {
    $id = sw_iv_visible_here();
    if ($id && get_post_meta($id, SW_IV_META, true)) wp_enqueue_style('sw-kurier-rubriken', sw_sw_asset('kurier-rubriken.css'), [], null);
});

add_action('template_redirect', function () {
    if (function_exists('sw_sw_state') && sw_sw_state('interview') === 'vorschau' && sw_iv_visible_here()) nocache_headers();
});
