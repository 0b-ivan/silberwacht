<?php
/*
 * Tägliche Besinnung der Spieler hinter den Bots (SW-78, eingebunden aus features/spieler.php).
 *
 * Einmal am Tag (ab SW_SPB_STUNDE Ortszeit, in Häppchen über WP-Cron) denkt jeder Spieler, der seit der letzten Besinnung
 * etwas erlebt hat, über seinen Tag nach – EIN Aufruf des klügeren Spieler-Modells (SW_SPIELER_MODEL, mit Nachdenken
 * SW_SPIELER_DENKEN) über die KI-Weiche mit Kopf X-SW-Hintergrund: 1.
 *   Fakten (ohne Modell, nur aus den Daten, über ALLE Charaktere seines Kontos):
 *     Ereignis-Feed (Stufen, seltene Gegner, Bosse, Tode, Kämpfe, Erfolge, Quests, Orte), Gold je Charakter (Unterschied
 *     zur letzten Besinnung), Erinnerungen von mod-pbc und mod-ollama-chat, Gespräche mit echten Spielern
 *     (mod_ollama_chat_history), Taverne (Beiträge seiner Bots), Briefe an seine Bots (Brief an einen Bot).
 *   Das Modell schreibt daraus in SEINEN Worten (je nach Wesen übertrieben, nüchtern …): bis zu 6 Erinnerungen,
 *   Stimmung, 1–3 Ziele, eine Statuszeile und Zusammenfassungen alter Erinnerungen (Verdichten, Stufe 2).
 *   Wann: nicht mehr täglich, sondern nach Wichtigkeits-Schwelle (sw_spb_faellig_sql, SW-461 Entscheidung 9).
 *   Vergessen ohne Modell: Unwichtiges, Altes, nie Gebrauchtes verschwindet – je Spieler verschieden schnell.
 * Echte Spieler: Erinnerungen an sie tragen von = 'konto:<Spielkonto>' – so erkennt ein Bot-Spieler sie über alle
 *   Charaktere wieder (SW-79/84). Diese Erinnerungen sind privat (kanal 'gespraech'), nie öffentlich zeigen.
 * Kosten: sw_sp_kosten('besinnung', …); Tagesgrenze SW_SPIELER_BUDGET bzw. Option sw_sp_budget (Token, alle Spieler-Funktionen).
 *
 * WP-CLI:  wp sw-spieler faellig
 *          wp sw-spieler besinnung [--spieler=<id|nick>] [--faellig] [--alle] [--limit=<n>] [--parallel=<n>] [--seit=<stunden>] [--trocken]
 *          wp sw-spieler gedaechtnis <id|nick> [--alle]
 *          wp sw-spieler vergessen [--trocken]
 */
defined('ABSPATH') || exit;

const SW_SPB_STUNDE = 4;          // ab 4 Uhr Ortszeit (nach dem Tag, vor der Zeitung um 6)
const SW_SPB_HAEPPCHEN = 12;      // Spieler je Cron-Lauf
const SW_SPB_ERINNERUNGEN = 6;    // höchstens so viele neue Erinnerungen je Besinnung
const SW_SPB_VERDICHTEN = 15;     // so viele alte Erinnerungen werden zum Verdichten angeboten
const SW_SPB_ALT_TAGE = 7;        // ab diesem Alter dürfen rohe Erinnerungen verdichtet werden

function sw_spb_install(): void {
    sw_sp_exec("CREATE TABLE IF NOT EXISTS zustand (
        spieler INT UNSIGNED NOT NULL PRIMARY KEY,
        stimmung VARCHAR(255) NOT NULL DEFAULT '',
        ziele JSON NULL,
        status VARCHAR(255) NOT NULL DEFAULT '',
        besonnen DATETIME NULL,
        fenster_bis INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Unixzeit: bis hierhin ist der Tag schon bedacht',
        geld JSON NULL COMMENT 'guid → Kupfer bei der letzten Besinnung',
        tage INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Stimmung, Ziele, Stand der Besinnung je Spieler (SW-78)'");
}

function sw_spb_budget_frei(): bool {
    // Umgebung SW_SPIELER_BUDGET, sonst Option sw_sp_budget (Live 28.11.2026: 200000 mit deepseek-v4-flash), sonst 600000
    $grenze = (int) (getenv('SW_SPIELER_BUDGET') ?: ((int) get_option('sw_sp_budget', 0) ?: 600000));
    // SW-738: die Schankraum-Hüter haben ihre eigene Grenze (sw_srh_budget) und zählen hier nicht mit
    $r = sw_sp_rows("SELECT COALESCE(SUM(token_ein + token_aus), 0) t FROM kosten WHERE tag = CURDATE() AND funktion <> 'schankraum'");
    return (int) ($r[0]['t'] ?? 0) < $grenze;
}

function sw_spb_gold(int $kupfer): string {
    $g = intdiv(abs($kupfer), 10000); $s = intdiv(abs($kupfer) % 10000, 100); $k = abs($kupfer) % 100;
    $t = trim(($g ? "{$g}g " : '') . ($s ? "{$s}s " : '') . (!$g && !$s ? "{$k}k" : ''));
    return ($kupfer < 0 ? '-' : '') . ($t === '' ? '0k' : $t);
}

function sw_spb_zone(int $z): string {
    return $z && function_exists('sw_p_area') ? sw_p_area($z) : '';
}

/**
 * Fakten eines Spielers im Fenster [$von, $bis] – nur aus den Daten, über alle Charaktere seines Kontos.
 * Gibt ['fakten' => array, 'chars' => [guid => name], 'orte' => [name => zone], 'geld' => [guid => kupfer], 'leer' => bool] zurück.
 */
function sw_spb_fakten(array $sp, int $von, int $bis, array $geldAlt): array {
    $leer = ['fakten' => [], 'chars' => [], 'orte' => [], 'geld' => [], 'leer' => true];
    $konto = (int) $sp['konto'];
    $db = $konto ? sw_lm_connect() : false;
    if (!$db) return $leer;
    $n = sw_lm_db_names();
    $chars = sw_lm_rows($db, "SELECT guid, name, race, class, level, money, zone, totaltime FROM {$n['char']}.characters WHERE account = $konto AND deleteDate IS NULL ORDER BY totaltime DESC, level DESC");
    if (!$chars) { mysqli_close($db); return $leer; }
    $ids = implode(',', array_map(fn($c) => (int) $c['guid'], $chars));
    $name = []; $geld = []; $orte = [];
    $f = ['zeitraum' => wp_date('D d.m. H:i', $von) . ' bis ' . wp_date('D d.m. H:i', $bis), 'charaktere' => []];
    foreach ($chars as $i => $c) {
        $name[(int) $c['guid']] = $c['name'];
        $geld[(int) $c['guid']] = (int) $c['money'];
        $cls = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][0] ?? '') : '';
        $race = defined('SW_P_RACE') ? (SW_P_RACE[(int) $c['race']] ?? '') : '';
        $f['charaktere'][$c['name']] = ['rolle' => $i === 0 ? 'Main' : 'Twink', 'stufe' => (int) $c['level'], 'klasse' => trim("$race $cls"),
            'gold' => sw_spb_gold((int) $c['money'])] + (isset($geldAlt[$c['guid']]) && (int) $geldAlt[$c['guid']] !== (int) $c['money']
                ? ['gold_seit_gestern' => sw_spb_gold((int) $c['money'] - (int) $geldAlt[$c['guid']])] : []);
    }
    // Ereignis-Feed (eigene Taten und Kämpfe gegen sie)
    $feed = sw_lm_rows($db, "SELECT f.type, f.ts, f.guid, f.zone, f.target_guid, f.target_name, f.target_bot, f.value, f.name,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS kreatur
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry AND f.type IN ('rare', 'boss', 'death', 'defeat')
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        WHERE (f.guid IN ($ids) OR (f.target_guid IN ($ids) AND f.type IN ('pvp', 'duel'))) AND f.ts BETWEEN $von AND $bis ORDER BY f.ts LIMIT 2000");
    $je = [];
    foreach ($feed as $e) {
        $mein = isset($name[(int) $e['guid']]);
        $g = $mein ? (int) $e['guid'] : (int) $e['target_guid'];
        $cn = $name[$g] ?? '';
        if ($cn === '') continue;
        $j = &$je[$cn];
        $ort = sw_spb_zone((int) $e['zone']);
        if ($mein && $ort !== '') { $j['orte'][$ort] = 1; $orte[$ort] = (int) $e['zone']; }
        switch ($e['type']) {
            case 'level': $j['stufen'][] = (int) $e['value']; break;
            case 'rare': $j['seltene_gegner'][] = (string) $e['kreatur'] . ($ort ? " ($ort)" : ''); break;
            case 'boss': $j['bosse'][] = (string) $e['kreatur'] . ($ort ? " ($ort)" : ''); break;
            case 'death': case 'defeat': $j['tode'][] = ($e['kreatur'] ?: 'unbekannt') . ($ort ? " ($ort)" : ''); break;
            case 'achievement': $j['erfolge_n'] = ($j['erfolge_n'] ?? 0) + 1; if ($e['target_name'] !== '' && count($j['erfolge'] ?? []) < 3) $j['erfolge'][] = (string) $e['target_name']; break;
            case 'quest': $j['quests_n'] = ($j['quests_n'] ?? 0) + 1; break;
            case 'pvp': case 'duel':
                $art = $e['type'] === 'duel' ? 'duelle' : 'kaempfe';
                if ($mein && (int) $e['target_guid'] === (int) $e['guid']) break;
                $gegner = $mein ? ($e['target_bot'] ? (string) $e['target_name'] : 'ein Abenteurer') : ((string) $e['name'] ?: 'jemand');
                $k = $mein ? 'gewonnen' : 'verloren';
                $j[$art][$k] = ($j[$art][$k] ?? 0) + 1;
                if (count($j[$art]['gegner'] ?? []) < 3) $j[$art]['gegner'][$gegner] = 1;
                break;
        }
        unset($j);
    }
    foreach ($je as $cn => $j) {
        if (!empty($j['stufen'])) $j['stufen'] = 'auf ' . max($j['stufen']) . (count($j['stufen']) > 1 ? ' (' . count($j['stufen']) . ' Stufen)' : '');
        foreach (['seltene_gegner', 'bosse', 'tode'] as $k) if (!empty($j[$k])) $j[$k] = array_slice(array_values(array_unique($j[$k])), 0, 5);
        foreach (['kaempfe', 'duelle'] as $k) if (!empty($j[$k]['gegner'])) $j[$k]['gegner'] = array_keys($j[$k]['gegner']);
        if (!empty($j['orte'])) $j['orte'] = array_slice(array_keys($j['orte']), 0, 5);
        $f['charaktere'][$cn]['heute'] = $j;
    }
    // Erinnerungen der Charaktere (mod-pbc, mod-ollama-chat) – das, was die Figur im Spiel erlebt und geredet hat
    $erin = [];
    foreach (["SELECT bot_guid g, memory_text t, importance w FROM {$n['char']}.mod_pbc_memories WHERE bot_guid IN ($ids) AND created_at BETWEEN FROM_UNIXTIME($von) AND FROM_UNIXTIME($bis)",
                 "SELECT bot_guid g, memory_text t, importance w FROM {$n['char']}.mod_ollama_chat_memories WHERE bot_guid IN ($ids) AND created_at BETWEEN FROM_UNIXTIME($von) AND FROM_UNIXTIME($bis)"] as $q) {
        foreach (sw_lm_rows($db, $q . ' ORDER BY w DESC LIMIT 8') as $m) $erin[] = ($name[(int) $m['g']] ?? '?') . ': ' . mb_strimwidth(trim((string) $m['t']), 0, 300, ' …');
    }
    if ($erin) $f['erinnerungen_deiner_charaktere'] = array_slice($erin, 0, 8);
    // Gespräche mit echten Spielern (wer: Charaktername + Spielkonto, damit er sie wiedererkennt)
    $gespr = [];
    foreach (sw_lm_rows($db, "SELECT h.bot_guid g, h.player_guid p, h.player_message m, h.bot_reply r, c.name pn, c.account pa
            FROM {$n['char']}.mod_ollama_chat_history h JOIN {$n['char']}.characters c ON c.guid = h.player_guid
            JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE h.bot_guid IN ($ids) AND h.timestamp BETWEEN FROM_UNIXTIME($von) AND FROM_UNIXTIME($bis) AND " . sw_echt_sql() . "
            ORDER BY h.id DESC LIMIT 6") as $h) {
        $gespr[] = ['mit' => $h['pn'], 'wer' => 'konto:' . (int) $h['pa'], 'dein_charakter' => $name[(int) $h['g']] ?? '?',
            'er_sagte' => mb_strimwidth((string) $h['m'], 0, 160, '…'), 'du_sagtest' => mb_strimwidth((string) $h['r'], 0, 160, '…')];
    }
    // mod-pbc (Flüstern, /s, Gruppe): was echte Spieler im Verlauf seiner Charaktere gesagt haben (SW-79: zurück ins Gedächtnis)
    foreach (sw_lm_rows($db, "SELECT o.guid g, h.author_guid p, h.message m, c.name pn, c.account pa
            FROM {$n['char']}.mod_pbc_history_owners o JOIN {$n['char']}.mod_pbc_history h ON h.id = o.history_id
            JOIN {$n['char']}.characters c ON c.guid = h.author_guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE o.guid IN ($ids) AND h.author_guid NOT IN ($ids) AND " . sw_echt_sql() . "
              AND h.timestamp BETWEEN FROM_UNIXTIME($von) AND FROM_UNIXTIME($bis) ORDER BY h.id DESC LIMIT 8") as $h) {
        if (count($gespr) >= 8) break;
        $gespr[] = ['mit' => $h['pn'], 'wer' => 'konto:' . (int) $h['pa'], 'dein_charakter' => $name[(int) $h['g']] ?? '?',
            'er_sagte' => mb_strimwidth((string) $h['m'], 0, 160, '…')];
    }
    if ($gespr) $f['gespraeche_mit_echten_spielern'] = $gespr;
    mysqli_close($db);
    // Taverne (Beiträge seiner Bots) und Briefe an seine Bots
    global $wpdb;
    $br = [];
    $tav = $wpdb->get_results($wpdb->prepare("SELECT c.comment_content t, p.post_title th FROM {$wpdb->comments} c JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'sw_tav_bot_guid'
        JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE m.meta_value IN ($ids) AND c.comment_date_gmt BETWEEN %s AND %s ORDER BY c.comment_ID DESC LIMIT 4",
        gmdate('Y-m-d H:i:s', $von), gmdate('Y-m-d H:i:s', $bis)), ARRAY_A) ?: [];
    if ($tav) $f['taverne'] = array_map(fn($r) => '„' . $r['th'] . '“: ' . mb_strimwidth(wp_strip_all_tags($r['t']), 0, 200, '…'), $tav);
    $bp = $wpdb->prefix . 'sw_botpost';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $bp)) === $bp) {
        $br = $wpdb->get_results($wpdb->prepare("SELECT char_name, bot_name, letter FROM $bp WHERE bot_guid IN ($ids) AND created BETWEEN %d AND %d ORDER BY id DESC LIMIT 3", $von, $bis), ARRAY_A) ?: [];
        if ($br) $f['briefe_an_deine_charaktere'] = array_map(fn($r) => "{$r['char_name']} an {$r['bot_name']}: " . mb_strimwidth((string) $r['letter'], 0, 200, '…'), $br);
    }
    // SW-471: Tagebücher seiner Charaktere (nur KI-Einträge, die bemerkenswerten Tage)
    $tb = [];
    if (sw_sp_rows("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tagebuch'")) {
        $tb = array_values(array_filter(sw_sp_rows("SELECT guid, name, tag, text FROM tagebuch WHERE guid IN ($ids) AND quelle = 'ki' AND erstellt BETWEEN $von AND $bis ORDER BY tag DESC LIMIT 8"),
            fn($r) => ($name[(int) $r['guid']] ?? '') === $r['name']));
        $tb = array_slice($tb, 0, 4);
        if ($tb) $f['tagebuch_deiner_charaktere'] = array_map(fn($r) => ($name[(int) $r['guid']] ?? '?') . ' (' . wp_date('j.n.', strtotime((string) $r['tag'])) . '): ' . mb_strimwidth((string) $r['text'], 0, 400, '…'), $tb);
    }
    $was = !empty($je) || !empty($erin) || !empty($gespr) || !empty($tav) || !empty($br) || !empty($tb);
    return ['fakten' => $f, 'chars' => $name, 'orte' => $orte, 'geld' => $geld, 'leer' => !$was,
        'mitspieler' => $was ? sw_spb_mitspieler((int) $sp['id'], $f) : []];
}

/**
 * SW-471: Mitspieler (andere Hüter mit Beziehung), deren Charaktere oder Nick in den Fakten des Spieltags vorkommen –
 * höchstens 3, stärkste Beziehung zuerst. Nur zu ihnen darf die Besinnung einen Eindruck schreiben.
 */
function sw_spb_mitspieler(int $sid, array $fakten): array {
    $bz = sw_sp_rows("SELECT IF(b.a = $sid, b.b, b.a) o, b.art, IF(b.a = $sid, b.eindruck_a, b.eindruck_b) e, s.nick, s.konto
        FROM beziehung b JOIN spieler s ON s.id = IF(b.a = $sid, b.b, b.a) AND s.test = 0
        WHERE b.a = $sid OR b.b = $sid ORDER BY ABS(b.staerke) DESC LIMIT 60");
    if (!$bz) return [];
    $text = mb_strtolower(wp_json_encode($fakten, JSON_UNESCAPED_UNICODE));
    $namen = [];
    $konten = array_filter(array_map(fn($r) => (int) $r['konto'], $bz));
    $db = $konten ? sw_lm_connect() : false;
    if ($db) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT account, name FROM {$n['char']}.characters WHERE account IN (" . implode(',', $konten) . ') AND deleteDate IS NULL') as $c) {
            $namen[(int) $c['account']][] = $c['name'];
        }
        mysqli_close($db);
    }
    $out = [];
    foreach ($bz as $r) {
        $treffer = [];
        foreach (array_merge([$r['nick']], $namen[(int) $r['konto']] ?? []) as $nm) {
            if (mb_strlen($nm) >= 3 && preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_strtolower($nm), '/') . '(?![\p{L}\p{N}])/u', $text)) $treffer[] = $nm;
        }
        if (!$treffer) continue;
        $out[] = ['o' => (int) $r['o'], 'wer' => $r['nick'], 'art' => $r['art'], 'eindruck' => (string) $r['e'], 'namen' => $treffer];
        if (count($out) >= 3) break;
    }
    return $out;
}

/** SW-471: Eindrücke aus der Antwort speichern (nur angebotene Mitspieler). Gibt die Zahl zurück. */
function sw_spb_eindruecke(int $sid, array $mit, array $j): int {
    if (!$mit) return 0;
    $je = [];
    foreach ($mit as $m) $je[mb_strtolower($m['wer'])] = $m;
    $n = 0;
    foreach (array_slice((array) ($j['eindruecke'] ?? []), 0, 3) as $e) {
        $m = $je[mb_strtolower(trim((string) ($e['wer'] ?? '')))] ?? null;
        $t = trim(preg_replace(['/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '/\s+/u'], ['', ' '], (string) ($e['eindruck'] ?? '')));
        if (!$m || mb_strlen($t) < 8 || preg_match('#https?://|\b(19|20)\d\d\b#u', $t)) continue;
        $t = mb_strimwidth($t, 0, 200, '…');
        $o = (int) $m['o'];
        $sp = $sid < $o ? 'eindruck_a' : 'eindruck_b';
        if (sw_sp_exec("UPDATE beziehung SET $sp = " . sw_sp_q($t) . ' WHERE a = ' . min($sid, $o) . ' AND b = ' . max($sid, $o))) $n++;
        unset($je[mb_strtolower($m['wer'])]);
    }
    return $n;
}

/** Anfrage für einen Spieler bauen. */
function sw_spb_body(array $sp, array $zu, array $fx, array $alte, array $pl = []): array {
    $modell = sw_sp_modell();
    $denken = getenv('SW_SPIELER_DENKEN') ?: ((string) get_option('sw_sp_denken', '') ?: 'low');   // Staging (Ollama/Gemma): aus
    $welt = function_exists('sw_z_aera') ? sw_z_aera() : 'Classic';
    $system = sw_spk_karte_text($sp) . "\n\n"
        . 'Du bist dieser Spieler – ein Mensch, der auf dem deutschen Server Silberwacht World of Warcraft spielt (' . $welt . '). '
        . 'Gleich besinnst du dich auf deinen Spieltag. Regeln: Nutze nur die gelieferten Fakten, erfinde keine Ereignisse, Zahlen, Gegner, Orte oder Gespräche. '
        . 'Erinnerungen schreibst du in der Ich-Form, so wie DU dir das merken würdest – passend zu deinem Wesen (übertrieben, nüchtern, stolz, genervt …). '
        . 'Namen echter Spieler dürfen in Erinnerungen stehen, nie in der Statuszeile. Keine echten Personen, keine Politik, keine Emojis. Antworte nur mit JSON.';
    $user = 'Heute ist ' . wp_date('l, j. F Y') . '. Dein Stand vorher: '
        . wp_json_encode(['stimmung' => $zu['stimmung'] ?? '', 'ziele' => json_decode((string) ($zu['ziele'] ?? '[]'), true) ?: []], JSON_UNESCAPED_UNICODE)
        . "\n\nFAKTEN deines Spieltags (alle deine Charaktere):\n" . wp_json_encode($fx['fakten'], JSON_UNESCAPED_UNICODE)
        . ($alte ? "\n\nALTE ERINNERUNGEN (zum Verdichten, mit id):\n" . wp_json_encode($alte, JSON_UNESCAPED_UNICODE) : '')
        . ($pl ? $pl['text'] : '')   // SW-470: Spieltag (Charakter des Tages, Vorhaben, Wochenziel)
        . (!empty($fx['mitspieler'])   // SW-471: Mitspieler, die heute vorkamen
            ? "\n\nMITSPIELER aus deinem Tag (andere Spieler, die du kennst; ihre Charaktere in Klammern; dein bisheriger Eindruck):\n"
                . wp_json_encode(array_map(fn($m) => ['wer' => $m['wer'], 'charaktere' => $m['namen'], 'beziehung' => $m['art']] + ($m['eindruck'] !== '' ? ['bisher' => $m['eindruck']] : []), $fx['mitspieler']), JSON_UNESCAPED_UNICODE)
            : '')
        . "\n\nAntworte mit genau diesem JSON:\n"
        . '{"erinnerungen":[{"text":"1 Satz, Ich-Form","art":"erlebnis|gespraech|gefuehl|ziel|wissen","wichtig":1-10,"stichworte":"Namen, Orte, Waren","charakter":"Name deines Charakters oder leer","ort":"Gebiet aus den Fakten oder leer","wer":"konto:… bei Gesprächen mit echten Spielern, sonst leer"}],'
        . '"stimmung":"1 Satz, wie du gerade drauf bist","ziele":["1 bis 3 kurze, realistische Ziele für die nächsten Tage"],'
        . '"status":"1 kurze Zeile, wie du sie öffentlich posten würdest, ohne echte Spieler","verdichten":[{"ids":[…],"text":"1–2 Sätze, Ich-Form"}]'
        . ($pl ? $pl['json'] : '')
        . (!empty($fx['mitspieler']) ? ',"eindruecke":[{"wer":"Nick aus MITSPIELER","eindruck":"1 Satz, was du jetzt von ihm hältst – nur wenn der Tag etwas über ihn zeigt"}]' : '') . '}'
        . (!empty($fx['fakten']['gespraeche_mit_echten_spielern'])
            ? "\nWenn du über einen echten Spieler aus den Gesprächen etwas über seine Art gelernt hast, ergänze \"echte_spieler\":[{\"wer\":\"konto:…\",\"notiz\":\"wenige Wörter, wie er ist oder was er mag (z. B. redet gern über seinen Schichtdienst, will in Instanzen ernstes Rollenspiel)\"}] – nur, was die Gespräche zeigen."
            : '')
        . "\nHöchstens " . SW_SPB_ERINNERUNGEN . ' Erinnerungen – nur, was DIR wichtig ist; Alltägliches darfst du weglassen. Wichtigkeit ehrlich: 1–3 Kleinkram, 4–6 normal, 7–8 besonders, 9–10 unvergesslich.'
        . ($alte ? ' Fasse die alten Erinnerungen zu wenigen Gruppen zusammen (jede id höchstens einmal); was unwichtig ist, lass einfach weg.' : ' verdichten bleibt leer.');
    $body = ['model' => $modell, 'temperature' => 0.8, 'max_tokens' => 2000,
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
    $body['reasoning'] = $denken === 'aus' ? ['enabled' => false] : ['effort' => $denken];
    return $body;
}

/** Antwort eines Spielers verarbeiten: Erinnerungen, Zustand, Verdichten. Gibt Kurzbericht zurück. */
function sw_spb_verarbeiten(array $sp, array $fx, array $alte, $antwort, int $bis, array $pl = []): string {
    $sid = (int) $sp['id'];
    if (is_wp_error($antwort) || !is_array($antwort)) return 'Fehler: ' . (is_wp_error($antwort) ? $antwort->get_error_message() : 'keine Antwort');
    $u = $antwort['usage'] ?? [];
    sw_sp_kosten('besinnung', (string) ($antwort['model'] ?? ''), (int) ($u['prompt_tokens'] ?? 0), (int) ($u['completion_tokens'] ?? 0));
    $j = function_exists('sw_z_json') ? sw_z_json($antwort) : json_decode((string) ($antwort['choices'][0]['message']['content'] ?? ''), true);
    if (is_wp_error($j) || !is_array($j)) return 'kein JSON';
    $zuGuid = array_flip(array_map('mb_strtolower', $fx['chars']));
    $faktenText = mb_strtolower(wp_json_encode($fx['fakten'], JSON_UNESCAPED_UNICODE));
    $hatGespraech = !empty($fx['fakten']['gespraeche_mit_echten_spielern']) || !empty($fx['fakten']['taverne']) || !empty($fx['fakten']['briefe_an_deine_charaktere'])
        || !empty($fx['fakten']['erinnerungen_deiner_charaktere']);
    $n = 0; $weg = 0;
    foreach (array_slice((array) ($j['erinnerungen'] ?? []), 0, SW_SPB_ERINNERUNGEN) as $e) {
        $text = trim(preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '', (string) ($e['text'] ?? '')));
        if (mb_strlen($text) < 8) continue;
        $art = in_array($e['art'] ?? '', SW_SP_ARTEN, true) && ($e['art'] ?? '') !== 'zusammenfassung' ? $e['art'] : 'erlebnis';
        // Schranken gegen Erfundenes: Gespräche nur, wenn die Fakten welche enthalten; Erlebnisse/Wissen müssen etwas aus den
        // Fakten nennen (Charakter, Ort, Gegner, Erfolg – ein großgeschriebenes Wort ab 4 Buchstaben, das in den Fakten steht)
        if ($art === 'gespraech' && !$hatGespraech) $art = 'gefuehl';
        if (in_array($art, ['erlebnis', 'wissen'], true)) {
            preg_match_all('/\p{Lu}[\p{L}\'’-]{3,}/u', $text, $w);
            $belegt = false;
            foreach ($w[0] as $wort) if (!in_array($wort, ['Ich', 'Heute', 'Gestern', 'Endlich', 'Stufe', 'Erfolge', 'Gold', 'Main', 'Twink'], true) && str_contains($faktenText, mb_strtolower($wort))) { $belegt = true; break; }
            if (!$belegt) { $weg++; continue; }
        }
        $wer = (string) ($e['wer'] ?? '');
        $von = preg_match('/^konto:\d+$/', $wer) && str_contains(wp_json_encode($fx['fakten']), '"' . $wer . '"') ? $wer : '';
        sw_sp_merke($sid, $von !== '' ? 'gespraech' : $art, mb_substr($text, 0, 400), [
            'wichtig' => (int) ($e['wichtig'] ?? 5), 'stichworte' => (string) ($e['stichworte'] ?? ''), 'kanal' => $von !== '' ? 'gespraech' : 'besinnung',
            'guid' => (int) ($zuGuid[mb_strtolower((string) ($e['charakter'] ?? ''))] ?? 0), 'ort' => (int) ($fx['orte'][(string) ($e['ort'] ?? '')] ?? 0), 'von' => $von,
        ]);
        $n++;
    }
    // Verdichten: nur ids, die wir angeboten haben, jede höchstens einmal
    $angeboten = array_flip(array_map(fn($a) => (int) $a['id'], $alte));
    $v = 0;
    foreach ((array) ($j['verdichten'] ?? []) as $g) {
        $ids = array_values(array_filter(array_map('intval', (array) ($g['ids'] ?? [])), fn($i) => isset($angeboten[$i])));
        foreach ($ids as $i) unset($angeboten[$i]);
        $t = trim((string) ($g['text'] ?? ''));
        if ($ids && mb_strlen($t) >= 10 && sw_sp_verdichte($sid, $ids, mb_substr($t, 0, 500), 2)) $v += count($ids);
    }
    // SW-84: Notizen über echte Spieler (nur Konten, die in den Fakten vorkommen); die letzten drei bleiben, neueste zuerst
    $notiz = 0;
    if (!empty($fx['fakten']['gespraeche_mit_echten_spielern'])) {
        foreach (array_slice((array) ($j['echte_spieler'] ?? []), 0, 3) as $e) {
            $wer = (string) ($e['wer'] ?? '');
            $t = trim(preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '', (string) ($e['notiz'] ?? '')), " .\t\n");
            if (!preg_match('/^konto:(\d+)$/', $wer, $m) || !str_contains(wp_json_encode($fx['fakten']), '"' . $wer . '"') || mb_strlen($t) < 4) continue;
            $alt = (string) (sw_sp_rows("SELECT notizen FROM echt WHERE spieler = $sid AND echt_konto = " . (int) $m[1])[0]['notizen'] ?? '');
            $liste = array_values(array_filter(array_map('trim', explode(' · ', $alt)), fn($x) => $x !== '' && mb_strtolower($x) !== mb_strtolower($t)));
            $neu = implode(' · ', array_slice(array_merge([mb_substr($t, 0, 120)], $liste), 0, 3));
            if (sw_sp_exec('INSERT INTO echt (spieler, echt_konto, notizen) VALUES (' . $sid . ', ' . (int) $m[1] . ', ' . sw_sp_q(mb_substr($neu, 0, 400)) . ')
                ON DUPLICATE KEY UPDATE notizen = VALUES(notizen)')) $notiz++;
        }
    }
    $ziele = array_slice(array_values(array_filter(array_map(fn($z) => mb_substr(trim((string) $z), 0, 120), (array) ($j['ziele'] ?? [])))), 0, 3);
    sw_sp_exec('INSERT INTO zustand (spieler, stimmung, ziele, status, besonnen, fenster_bis, geld, tage) VALUES (' . $sid . ', '
        . sw_sp_q(mb_substr(trim((string) ($j['stimmung'] ?? '')), 0, 250)) . ', ' . sw_sp_q(wp_json_encode($ziele, JSON_UNESCAPED_UNICODE)) . ', '
        . sw_sp_q(mb_substr(trim((string) ($j['status'] ?? '')), 0, 250)) . ', NOW(), ' . $bis . ', ' . sw_sp_q(wp_json_encode($fx['geld'])) . ', 1)
        ON DUPLICATE KEY UPDATE stimmung = VALUES(stimmung), ziele = VALUES(ziele), status = VALUES(status), besonnen = NOW(),
        fenster_bis = VALUES(fenster_bis), geld = VALUES(geld), tage = tage + 1');
    // SW-470: Spieltag übernehmen; ohne Antwort dazu plant die Regel bzw. Vorlage
    $tag = function_exists('sw_sph_verarbeiten') ? sw_sph_verarbeiten($sp, $pl, $j) : '';
    if ($tag === '' && function_exists('sw_sph_planen')) $tag = sw_sph_planen($sp);
    $ein = sw_spb_eindruecke($sid, $fx['mitspieler'] ?? [], $j);
    return "$n Erinnerungen" . ($tag !== '' ? ", $tag" : '') . ($ein ? ", $ein Eindrücke" : '') . ($weg ? " ($weg unbelegt verworfen)" : '') . ($v ? ", $v verdichtet" : '') . ($notiz ? ", $notiz Notizen über echte Spieler" : '');
}

/** Alte rohe Erinnerungen eines Spielers zum Verdichten. */
function sw_spb_alte(int $sid): array {
    return array_map(fn($r) => ['id' => (int) $r['id'], 'wann' => wp_date('d.m.', (int) $r['ts']), 'text' => $r['text']],
        sw_sp_rows("SELECT id, text, UNIX_TIMESTAMP(seit) ts FROM gedaechtnis WHERE spieler = $sid AND stufe = 0 AND verdichtet_in IS NULL
            AND seit < NOW() - INTERVAL " . SW_SPB_ALT_TAGE . ' DAY AND art <> \'gespraech\' ORDER BY seit LIMIT ' . SW_SPB_VERDICHTEN));
}

/**
 * Besinnung für eine Liste von Spielern (parallel). $seitStunden: Fenster für Spieler ohne vorige Besinnung.
 * Gibt [spieler-id => Bericht] zurück; Spieler ohne Erlebnisse werden ohne Aufruf übersprungen (Fenster rückt trotzdem vor).
 */
function sw_spb_lauf(array $spieler, int $parallel = 6, int $seitStunden = 24, bool $trocken = false): array {
    sw_spb_install();
    $bis = time();
    $out = [];
    $auftraege = [];
    foreach ($spieler as $sp) {
        $zu = sw_sp_rows('SELECT * FROM zustand WHERE spieler = ' . (int) $sp['id'])[0] ?? [];
        $von = (int) ($zu['fenster_bis'] ?? 0) ?: $bis - $seitStunden * 3600;
        $fx = sw_spb_fakten($sp, $von, $bis, json_decode((string) ($zu['geld'] ?? ''), true) ?: []);
        if ($fx['leer']) {
            $out[(int) $sp['id']] = 'nichts erlebt' . (!$trocken && function_exists('sw_sph_planen') ? ', ' . sw_sph_planen($sp) : '');
            if (!$trocken) sw_sp_exec('INSERT INTO zustand (spieler, fenster_bis, geld) VALUES (' . (int) $sp['id'] . ", $bis, " . sw_sp_q(wp_json_encode($fx['geld'])) . ')
                ON DUPLICATE KEY UPDATE fenster_bis = VALUES(fenster_bis), geld = VALUES(geld)');
            continue;
        }
        $alte = sw_spb_alte((int) $sp['id']);
        $pl = !$trocken && function_exists('sw_sph_prompt') ? sw_sph_prompt($sp) : [];   // SW-470
        $auftraege[] = [$sp, $zu, $fx, $alte, sw_spb_body($sp, $zu, $fx, $alte, $pl), $pl];
    }
    if ($trocken) {
        foreach ($auftraege as [$sp, , $fx, $alte, $b]) $out[(int) $sp['id']] = 'würde besinnen: ~' . sw_sp_token($b['messages'][0]['content'] . $b['messages'][1]['content']) . ' Token Anfrage, ' . count($alte) . ' alte';
        return $out;
    }
    foreach (array_chunk($auftraege, max(1, $parallel)) as $teil) {
        if (!sw_spb_budget_frei()) { foreach ($teil as [$sp]) $out[(int) $sp['id']] = 'Tagesgrenze erreicht – morgen'; continue; }
        $antw = sw_spk_viele_roh(array_map(fn($a) => $a[4], $teil));
        foreach ($teil as $k => [$sp, $zu, $fx, $alte, , $pl]) $out[(int) $sp['id']] = sw_spb_verarbeiten($sp, $fx, $alte, $antw[$k] ?? null, $bis, $pl);
    }
    return $out;
}

// ---------------------------------------------------------------- Vergessen (ohne Modell)
/** Je Spieler verschieden schnell (0,7–1,4 aus dem Nick). Gesprächserinnerungen an echte Spieler halten doppelt so lange. */
function sw_spb_vergessen(bool $trocken = false): int {
    $weg = 0;
    foreach (sw_sp_rows('SELECT id, nick FROM spieler WHERE test = 0') as $s) {
        $f = 0.7 + (crc32((string) $s['nick']) % 71) / 100;
        $t1 = (int) round(14 * $f); $t2 = (int) round(45 * $f); $t3 = (int) round(120 * $f);
        $wo = "spieler = {$s['id']} AND verdichtet_in IS NULL AND ("
            . "(wichtig <= 3 AND benutzt_n = 0 AND seit < NOW() - INTERVAL $t1 DAY AND art <> 'gespraech')"
            . " OR (wichtig <= 5 AND benutzt_n <= 1 AND seit < NOW() - INTERVAL $t2 DAY AND art <> 'gespraech')"
            . " OR (wichtig <= 5 AND benutzt_n <= 1 AND seit < NOW() - INTERVAL " . ($t2 * 2) . " DAY)"
            . " OR (wichtig <= 7 AND benutzt_n = 0 AND stufe = 0 AND seit < NOW() - INTERVAL $t3 DAY))";
        $n = (int) (sw_sp_rows("SELECT COUNT(*) n FROM gedaechtnis WHERE $wo")[0]['n'] ?? 0);
        if ($n && !$trocken) sw_sp_exec("DELETE FROM gedaechtnis WHERE $wo");
        $weg += $n;
    }
    // Einträge, die in eine Zusammenfassung aufgegangen sind, nach 60 Tagen löschen (die Zusammenfassung bleibt)
    if (!$trocken) sw_sp_exec('DELETE FROM gedaechtnis WHERE verdichtet_in IS NOT NULL AND seit < NOW() - INTERVAL 60 DAY');
    return $weg;
}

// ---------------------------------------------------------------- Zeitplan: täglich ab 4 Uhr, in Häppchen
add_action('init', function () {
    if (!wp_next_scheduled('sw_spb_takt')) wp_schedule_event(time() + 900, 'hourly', 'sw_spb_takt');
});
add_action('sw_spb_takt', 'sw_spb_takt');
/** Darf die Besinnung jetzt laufen? Schalter frisch aus der Datenbank (ein langer Cron-Lauf sieht sonst keine Änderung) und Zeitfenster
 *  [SW_SPB_STUNDE, sw_spb_ende) – auf Staging (ein Ollama für alles) z. B. bis 8 Uhr, damit sie den Bot-Chat tagsüber nicht verdrängt. */
function sw_spb_darf(): bool {
    global $wpdb;
    $an = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'sw_sp_besinnung'");
    if ($an !== null && $an !== 'an') return false;
    $ende = (int) ($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'sw_spb_ende'") ?? 24) ?: 24;
    $h = (int) wp_date('G');
    return $h >= SW_SPB_STUNDE && $h < $ende;
}

function sw_spb_takt(): void {
    if (!sw_spb_darf() || !sw_sp_db()) return;
    $heute = wp_date('Y-m-d');
    if (get_option('sw_spb_tag') !== $heute) {
        sw_spb_install();
        update_option('sw_spb_tag', $heute, false);
        sw_spb_vergessen();
    }
    // wer fällig ist (aktive Spieler mit Konto), höchstens ein Häppchen je Stunde … und gleich weiter, solange Budget da ist
    $sql = sw_spb_faellig_sql($heute);
    for ($runde = 0; $runde < 4; $runde++) {
        $sp = sw_sp_rows($sql . ' ORDER BY s.id LIMIT ' . SW_SPB_HAEPPCHEN);
        if (!$sp || !sw_spb_budget_frei() || !sw_spb_darf()) return;
        sw_spb_lauf($sp, 6);
    }
}

/**
 * Wer ist mit der Besinnung dran? (SW-461 Entscheidung 9, umgesetzt 6.12.2026 mit SW-470)
 * Nach Wichtigkeits-Schwelle statt täglich: Summe der Erlebnis-Wichtigkeiten aller Charaktere des Kontos seit der letzten
 * Besinnung (sw_bot_erlebnis, Seelenfaden Stufe 2) ≥ sw_spb_schwelle (40) ODER sw_spb_max_tage (3) vergangen;
 * frühestens sw_spb_min_stunden (20) nach der letzten. Es zählen nur Erlebnisse ab sw_spb_ab_wichtig (7 = besonders):
 * Messung 6.12. – alle Erlebnisse zusammen kamen auf ~230 je Konto in 5 h (Gruppen, Tode, PvP), die Schwelle wäre
 * immer erreicht; ab 7 hatten 256 von 391 Konten in 5 h nichts. 20 statt 24 h, damit der Lauf im Zeitfenster
 * (sw_spb_ende) nicht von Tag zu Tag später rutscht. Ohne sw_bot_erlebnis (Seelenfaden nicht gebaut) oder mit
 * sw_spb_schwelle = 0: täglich wie bisher. Gibt SQL ohne ORDER/LIMIT zurück (Spalten von spieler s).
 */
function sw_spb_faellig_sql(string $heute): string {
    $basis = "SELECT s.* FROM spieler s LEFT JOIN zustand z ON z.spieler = s.id WHERE s.test = 0 AND s.aktiv = 1 AND s.konto IS NOT NULL";
    $schwelle = (int) get_option('sw_spb_schwelle', 40);
    $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : [];
    $c = $n['char'] ?? '';
    $da = $c !== '' && $schwelle > 0 && sw_sp_rows("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . sw_sp_q(trim($c, '`'))
        . " AND TABLE_NAME = 'sw_bot_erlebnis'");
    if (!$da) return $basis . " AND (z.fenster_bis IS NULL OR z.fenster_bis < UNIX_TIMESTAMP(" . sw_sp_q($heute . ' 00:00:00') . '))';
    $min = max(1, (int) get_option('sw_spb_min_stunden', 20)) * 3600;
    $ab = max(1, (int) get_option('sw_spb_ab_wichtig', 7));
    $max = max(1, (int) get_option('sw_spb_max_tage', 3)) * 86400;
    return $basis . " AND (z.fenster_bis IS NULL OR (z.fenster_bis < UNIX_TIMESTAMP() - $min AND (z.fenster_bis < UNIX_TIMESTAMP() - $max
        OR (SELECT COALESCE(SUM(e.wichtig), 0) FROM $c.sw_bot_erlebnis e JOIN $c.characters ch ON ch.guid = e.guid
            WHERE ch.account = s.konto AND e.wichtig >= $ab AND e.zeit > z.fenster_bis) >= $schwelle)))";
}

// ---------------------------------------------------------------- WP-CLI
function sw_spb_finde(string $a): array {
    return sw_sp_rows('SELECT * FROM spieler WHERE ' . (ctype_digit($a) ? 'id = ' . (int) $a : 'nick = ' . sw_sp_q($a)));
}

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Besinnung jetzt laufen lassen.
     *
     * ## OPTIONS
     *
     * [--spieler=<id|nick>]
     * : Nur dieser Spieler.
     *
     * [--alle]
     * : Alle aktiven Spieler mit Konto.
     *
     * [--limit=<n>]
     * : So viele zufällige Spieler (Standard 5).
     *
     * [--parallel=<n>]
     * : Gleichzeitige Anfragen.
     *
     * [--seit=<stunden>]
     * : Fenster für Spieler ohne vorige Besinnung (Standard 24).
     *
     * [--trocken]
     * : Nur zählen.
     */
    // Wer wäre jetzt mit der Besinnung dran (Schwelle), wer nach der alten Tagesregel?
    WP_CLI::add_command('sw-spieler faellig', function () {
        $heute = wp_date('Y-m-d');
        $neu = sw_sp_rows('SELECT COUNT(*) n FROM (' . sw_spb_faellig_sql($heute) . ') x')[0]['n'] ?? '?';
        $alt = sw_sp_rows("SELECT COUNT(*) n FROM spieler s LEFT JOIN zustand z ON z.spieler = s.id WHERE s.test = 0 AND s.aktiv = 1 AND s.konto IS NOT NULL
            AND (z.fenster_bis IS NULL OR z.fenster_bis < UNIX_TIMESTAMP(" . sw_sp_q($heute . ' 00:00:00') . '))')[0]['n'] ?? '?';
        WP_CLI::log(sprintf('Jetzt fällig: %s (Schwelle %d ab Wichtigkeit %d, max. %d Tage, min. %d h) – nach der alten Tagesregel: %s',
            $neu, (int) get_option('sw_spb_schwelle', 40), (int) get_option('sw_spb_ab_wichtig', 7), (int) get_option('sw_spb_max_tage', 3),
            (int) get_option('sw_spb_min_stunden', 20), $alt));
    });

    WP_CLI::add_command('sw-spieler besinnung', function ($args, $assoc) {
        sw_spb_install();
        if (!empty($assoc['spieler'])) $sp = sw_spb_finde((string) $assoc['spieler']);
        elseif (!empty($assoc['faellig'])) $sp = sw_sp_rows(sw_spb_faellig_sql(wp_date('Y-m-d')) . ' ORDER BY s.id' . (empty($assoc['alle']) ? ' LIMIT ' . max(1, (int) ($assoc['limit'] ?? 5)) : ''));
        else $sp = sw_sp_rows('SELECT * FROM spieler WHERE test = 0 AND aktiv = 1 AND konto IS NOT NULL ORDER BY RAND()' . (empty($assoc['alle']) ? ' LIMIT ' . max(1, (int) ($assoc['limit'] ?? 5)) : ''));
        if (!$sp) WP_CLI::error('Keine Spieler.');
        $nick = array_column($sp, 'nick', 'id');
        $t = time();
        $r = sw_spb_lauf($sp, (int) ($assoc['parallel'] ?? 6), (int) ($assoc['seit'] ?? 24), !empty($assoc['trocken']));
        foreach ($r as $id => $bericht) WP_CLI::log(sprintf('  %-16s %s', $nick[$id] ?? $id, $bericht));
        $k = sw_sp_rows("SELECT SUM(aufrufe) a, SUM(token_ein) e, SUM(token_aus) o FROM kosten WHERE tag = CURDATE() AND funktion = 'besinnung'")[0] ?? [];
        WP_CLI::success(sprintf('%d Spieler in %d s. Besinnung heute: %d Aufrufe, %d Token ein, %d aus.', count($r), time() - $t, (int) ($k['a'] ?? 0), (int) ($k['e'] ?? 0), (int) ($k['o'] ?? 0)));
    });

    /**
     * Gedächtnis, Stimmung und Ziele eines Spielers.
     *
     * ## OPTIONS
     *
     * <spieler>
     * : id oder Nick.
     *
     * [--alle]
     * : Auch verdichtete Einträge.
     */
    WP_CLI::add_command('sw-spieler gedaechtnis', function ($args, $assoc) {
        $s = sw_spb_finde((string) ($args[0] ?? ''))[0] ?? null;
        if (!$s) WP_CLI::error('Kein Spieler.');
        sw_spb_install();
        $z = sw_sp_rows('SELECT * FROM zustand WHERE spieler = ' . (int) $s['id'])[0] ?? [];
        WP_CLI::log("{$s['nick']} · Stimmung: " . ($z['stimmung'] ?? '–') . "\n  Ziele: " . implode(' · ', json_decode((string) ($z['ziele'] ?? '[]'), true) ?: []) . "\n  Status: " . ($z['status'] ?? '–') . "\n");
        foreach (sw_sp_rows('SELECT id, art, wichtig, stufe, kanal, von, verdichtet_in, UNIX_TIMESTAMP(seit) ts, text FROM gedaechtnis WHERE spieler = ' . (int) $s['id']
            . (empty($assoc['alle']) ? ' AND verdichtet_in IS NULL' : '') . ' ORDER BY seit DESC LIMIT 60') as $g) {
            WP_CLI::log(sprintf('  #%-5d %s %-12s w%-2d s%d %-10s %s%s', $g['id'], wp_date('d.m. H:i', (int) $g['ts']), $g['art'], $g['wichtig'], $g['stufe'],
                $g['von'] ?: $g['kanal'], $g['verdichtet_in'] ? '[→#' . $g['verdichtet_in'] . '] ' : '', $g['text']));
        }
    });

    /**
     * Vergessen jetzt laufen lassen.
     *
     * ## OPTIONS
     *
     * [--trocken]
     * : Nur zählen.
     */
    WP_CLI::add_command('sw-spieler vergessen', function ($args, $assoc) {
        WP_CLI::success(sw_spb_vergessen(!empty($assoc['trocken'])) . ' Erinnerungen ' . (empty($assoc['trocken']) ? 'vergessen.' : 'würden vergessen.'));
    });

    /**
     * Was die Spieler über echte Spieler wissen (SW-84): OOC-Neigung, Notizen, Treffen.
     *
     * ## OPTIONS
     *
     * [--spieler=<id|nick>]
     * : Nur dieser Bot-Spieler.
     *
     * [--konto=<id>]
     * : Nur dieses echte Spielkonto.
     */
    WP_CLI::add_command('sw-spieler echt', function ($args, $assoc) {
        $wo = [];
        if (!empty($assoc['spieler'])) $wo[] = 'e.spieler = ' . (int) (sw_spb_finde((string) $assoc['spieler'])[0]['id'] ?? 0);
        if (!empty($assoc['konto'])) $wo[] = 'e.echt_konto = ' . (int) $assoc['konto'];
        $r = sw_sp_rows('SELECT e.*, s.nick FROM echt e JOIN spieler s ON s.id = e.spieler' . ($wo ? ' WHERE ' . implode(' AND ', $wo) : '')
            . ' ORDER BY e.zuletzt DESC LIMIT 50');
        if (!$r) { WP_CLI::log('Keine Einträge.'); return; }
        foreach ($r as $e) WP_CLI::log(sprintf("%-16s Konto %-5d Neigung %+5.1f (Start %+.1f) · %d× zusammen, %d Nachr. · gefordert %d, gefördert %d, überhört %d, Rolle %d%s%s",
            $e['nick'], $e['echt_konto'], $e['ooc_neigung'], $e['start'], $e['zusammen'], $e['nachrichten'], $e['n_gefordert'], $e['n_gefoerdert'],
            $e['n_ueberhoert'], $e['n_rolle'], $e['letzte_ooc'] ? ' · OOC ' . $e['letzte_ooc'] : '', $e['notizen'] !== '' ? "\n    Notizen: " . $e['notizen'] : ''));
    });
}
