<?php
/*
 * Funktion „sportteil“ – zwei Rubriken im Azeroth-Kurier:
 *   „Sport“ = Arena: gewertete Kämpfe (log_arena_fights / log_arena_memberstats), Arena-Rangliste (arena_team) und das
 *            Wochenturnier aus mod-sw-turnier (sw_turnier*, nur echte Turniere, keine Tests).
 *   „Krieg und Politik“ = Schlachtfelder: pvpstats_battlegrounds / pvpstats_players (Kriegshymnenschlucht, Arathibecken …),
 *            Siege je Fraktion am Tag und in der Woche, gefährlichste Kämpfer.
 *   Fakten aus den 24 Stunden vor der Ausgabe; ein KI-Aufruf pro Ausgabe (höchstens ein zweiter Versuch), der nur aus den
 *   Fakten schreibt. Ergebnis in Post-Meta „sw_sp“, angezeigt per the_content nur mit sw_sw_on('sportteil').
 *   Gibt es für eine Rubrik keine Fakten, fällt sie weg. Namen echter Spieler wie in der Zeitung (sw_z_spielernamen),
 *   ausgeschlossene Charaktere (sw_z_ausgeschlossen) werden zu „ein Abenteurer“.
 *   WP-CLI: wp sw-kurier rubriken [<post-id>] [--neu] --nur=sport
 */
defined('ABSPATH') || exit;

const SW_SP_META = 'sw_sp';
const SW_SP_MAX_TRIES = 2;
const SW_SP_BG = [1 => 'Alteractal', 2 => 'Kriegshymnenschlucht', 3 => 'Arathibecken', 7 => 'Auge des Sturms', 9 => 'Strand der Uralten', 30 => 'Insel der Eroberung'];
const SW_SP_FRAKTION = [0 => 'Allianz', 1 => 'Horde', 2 => 'Unentschieden'];
const SW_SP_KLASSE = [1 => 'Krieger', 2 => 'Paladin', 3 => 'Jäger', 4 => 'Schurke', 5 => 'Priester', 6 => 'Todesritter', 7 => 'Schamane', 8 => 'Magier', 9 => 'Hexenmeister', 11 => 'Druide'];
const SW_SP_VOLK = [1 => 'Mensch', 2 => 'Orc', 3 => 'Zwerg', 4 => 'Nachtelf', 5 => 'Untoter', 6 => 'Tauren', 7 => 'Gnom', 8 => 'Troll', 10 => 'Blutelf', 11 => 'Draenei'];

function sw_sp_is_issue($post): bool {
    return function_exists('sw_iv_is_issue') ? sw_iv_is_issue($post)
        : (($p = get_post($post)) instanceof WP_Post && has_category(defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', $p));
}

/** guid → Anzeigename (Bots immer, echte Spieler je nach Zeitungs-Option, Ausgeschlossene anonym). */
function sw_sp_namen($db, array $guids): array {
    $guids = array_values(array_unique(array_filter(array_map('intval', $guids))));
    if (!$guids) return [];
    $n = sw_lm_db_names();
    $aus = function_exists('sw_z_ausgeschlossen') ? (array) sw_z_ausgeschlossen($db, $n) : []; // guid => true
    $namen = function_exists('sw_z_spielernamen') ? sw_z_spielernamen() : false;
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, (UPPER(a.username) LIKE 'RNDBOT%') AS bot FROM {$n['char']}.characters c
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE c.guid IN (" . implode(',', $guids) . ")") as $r) {
        $g = (int) $r['guid'];
        $zeig = !isset($aus[$g]) && ((int) $r['bot'] || $namen);
        $out[$g] = ['name' => $zeig ? (string) $r['name'] : 'ein Abenteurer', 'klasse' => SW_SP_KLASSE[(int) $r['class']] ?? '', 'volk' => SW_SP_VOLK[(int) $r['race']] ?? '',
            'fraktion' => in_array((int) $r['race'], [1, 3, 4, 7, 11], true) ? 'Allianz' : 'Horde'];
    }
    return $out;
}

// ---------------------------------------------------------------- Fakten
function sw_sp_fakten($db, int $from, int $to): array {
    $n = sw_lm_db_names();
    $c = $n['char'];
    $f = ['sport' => [], 'krieg' => []];

    // --- Arena (gewertet)
    $kf = sw_lm_rows($db, "SELECT f.fight_id, f.type, f.duration, f.winner_tr, f.loser_tr, f.winner_tr_change, f.loser_tr_change,
            tw.name AS sieger, tl.name AS verlierer FROM $c.log_arena_fights f
            LEFT JOIN $c.arena_team tw ON tw.arenaTeamId = f.winner LEFT JOIN $c.arena_team tl ON tl.arenaTeamId = f.loser
            WHERE f.time >= FROM_UNIXTIME($from) AND f.time < FROM_UNIXTIME($to)");
    foreach ($kf as &$k) $k['duration'] = sw_arena_dauer($k['duration']);   // ohne Vorbereitungszeit (SW-116)
    unset($k);
    if ($kf) {
        $proArt = [];
        foreach ($kf as $k) $proArt[$k['type'] . 'v' . $k['type']] = ($proArt[$k['type'] . 'v' . $k['type']] ?? 0) + 1;
        $f['sport']['kaempfe_gesamt'] = count($kf);
        $f['sport']['kaempfe_je_art'] = $proArt;
        usort($kf, fn($a, $b) => ((int) $b['loser_tr'] - (int) $b['winner_tr']) <=> ((int) $a['loser_tr'] - (int) $a['winner_tr']));
        $u = $kf[0];
        if ((int) $u['loser_tr'] > (int) $u['winner_tr']) {
            $f['sport']['ueberraschung'] = ['art' => $u['type'] . 'v' . $u['type'], 'sieger' => $u['sieger'], 'wertung_sieger' => (int) $u['winner_tr'],
                'verlierer' => $u['verlierer'], 'wertung_verlierer' => (int) $u['loser_tr'], 'dauer_sekunden' => (int) $u['duration']];
        }
        $mitDauer = array_values(array_filter($kf, fn($k) => (int) $k['duration'] > 0));
        usort($mitDauer, fn($a, $b) => (int) $a['duration'] <=> (int) $b['duration']);
        $q = $mitDauer[0] ?? $kf[0];
        $f['sport']['schnellster_sieg'] = ['art' => $q['type'] . 'v' . $q['type'], 'sieger' => $q['sieger'], 'verlierer' => $q['verlierer'], 'dauer_sekunden' => (int) $q['duration']];
        // Teams mit der besten Bilanz des Tages
        $bil = [];
        foreach ($kf as $k) {
            $bil[$k['sieger']]['s'] = ($bil[$k['sieger']]['s'] ?? 0) + 1;
            $bil[$k['sieger']]['p'] = ($bil[$k['sieger']]['p'] ?? 0) + (int) $k['winner_tr_change'];
            $bil[$k['verlierer']]['n'] = ($bil[$k['verlierer']]['n'] ?? 0) + 1;
            $bil[$k['verlierer']]['p'] = ($bil[$k['verlierer']]['p'] ?? 0) + (int) $k['loser_tr_change'];
        }
        uasort($bil, fn($a, $b) => ($b['p'] ?? 0) <=> ($a['p'] ?? 0));
        $f['sport']['formkurve'] = array_slice(array_map(fn($name, $b) => ['team' => $name, 'siege' => $b['s'] ?? 0, 'niederlagen' => $b['n'] ?? 0, 'wertung_veraenderung' => $b['p'] ?? 0],
            array_keys($bil), $bil), 0, 4);
        // beste Einzelkämpfer
        $ids = implode(',', array_map(fn($k) => (int) $k['fight_id'], $kf));
        $ms = sw_lm_rows($db, "SELECT guid, SUM(damage) AS schaden, SUM(heal) AS heilung, SUM(kblows) AS todesstoesse, COUNT(*) AS kaempfe
            FROM $c.log_arena_memberstats WHERE fight_id IN ($ids) GROUP BY guid ORDER BY SUM(kblows) DESC, SUM(damage) DESC LIMIT 4");
        $nm = sw_sp_namen($db, array_column($ms, 'guid'));
        $f['sport']['beste_kaempfer'] = array_map(fn($m) => ['name' => $nm[(int) $m['guid']]['name'] ?? '?', 'klasse' => $nm[(int) $m['guid']]['klasse'] ?? '',
            'kaempfe' => (int) $m['kaempfe'], 'todesstoesse' => (int) $m['todesstoesse'], 'schaden' => (int) $m['schaden'], 'heilung' => (int) $m['heilung']], $ms);
    }
    // Tabellenspitze
    foreach ([3, 2] as $typ) {
        $top = sw_lm_rows($db, "SELECT name, rating, seasonGames, seasonWins FROM $c.arena_team WHERE type = $typ AND seasonGames > 0 ORDER BY rating DESC LIMIT 3");
        if ($top) $f['sport']['tabellenspitze_' . $typ . 'v' . $typ] = array_map(fn($t) => ['team' => $t['name'], 'wertung' => (int) $t['rating'],
            'siege' => (int) $t['seasonWins'], 'niederlagen' => (int) $t['seasonGames'] - (int) $t['seasonWins']], $top);
    }
    // Turnier
    $tu = sw_lm_rows($db, "SELECT * FROM $c.sw_turnier WHERE test = 0 AND (beendet >= $from OR status NOT IN ('beendet','abgebrochen')) ORDER BY id DESC LIMIT 1")[0] ?? null;
    if ($tu) {
        $tid = (int) $tu['id'];
        $teams = [];
        foreach (sw_lm_rows($db, "SELECT id, name, art, mitglieder FROM $c.sw_turnier_team WHERE turnier = $tid") as $t) $teams[(int) $t['id']] = $t;
        $tf = ['name' => $tu['name'], 'qualifikation' => wp_date('l, j. F, H:i', (int) $tu['quali_start']) . ' Uhr',
            'hauptturnier' => wp_date('l, j. F, H:i', (int) $tu['haupt_start']) . ' Uhr', 'mannschaften' => count($teams),
            'spielerteams' => count(array_filter($teams, fn($t) => $t['art'] === 'spieler'))];
        $sp = sw_lm_rows($db, "SELECT phase, runde, team_a, team_b, sieger, status, notiz FROM $c.sw_turnier_spiel
            WHERE turnier = $tid AND ende >= $from AND ende < $to AND status IN ('beendet','kampflos') ORDER BY phase DESC, runde, slot");
        $runden = (int) $tu['haupt_runden'];
        foreach ($sp as $s) {
            $rn = $s['phase'] === 'quali' ? 'Qualifikation' : ([0 => 'Finale', 1 => 'Halbfinale', 2 => 'Viertelfinale'][$runden - (int) $s['runde']] ?? 'Runde ' . $s['runde']);
            $tf['ergebnisse'][] = ['runde' => $rn, 'sieger' => $teams[(int) $s['sieger']]['name'] ?? '?',
                'verlierer' => $teams[(int) ((int) $s['sieger'] === (int) $s['team_a'] ? $s['team_b'] : $s['team_a'])]['name'] ?? '?',
                'kampflos' => $s['status'] === 'kampflos'];
        }
        if ($tu['status'] === 'beendet' && (int) $tu['sieger'] && isset($teams[(int) $tu['sieger']])) {
            $w = $teams[(int) $tu['sieger']];
            $nm = sw_sp_namen($db, explode(',', $w['mitglieder']));
            $tf['turniersieger'] = ['team' => $w['name'], 'kaempen' => array_values(array_map(fn($x) => $x['name'] . ' (' . $x['volk'] . ' ' . $x['klasse'] . ')', $nm)),
                'preise' => 'Titel Gladiator, Wanderpokal von Silberwacht, Preisgeld'];
        }
        $f['sport']['turnier'] = $tf;
    }
    if (empty($f['sport']['kaempfe_gesamt']) && empty($f['sport']['turnier']['ergebnisse']) && empty($f['sport']['turnier']['turniersieger'])) {
        // nur Tabelle/Termine ohne Ereignis: reicht nicht für einen Artikel, aber für den Kasten
        $f['sport']['ruhig'] = true;
    }

    // --- Schlachtfelder
    $bg = sw_lm_rows($db, "SELECT id, type, winner_faction FROM $c.pvpstats_battlegrounds WHERE date >= FROM_UNIXTIME($from) AND date < FROM_UNIXTIME($to)");
    if ($bg) {
        $je = [];
        $ges = [0 => 0, 1 => 0, 2 => 0];
        foreach ($bg as $b) {
            $ort = SW_SP_BG[(int) $b['type']] ?? 'Schlachtfeld';
            $w = SW_SP_FRAKTION[(int) $b['winner_faction']] ?? '?';
            $je[$ort][$w] = ($je[$ort][$w] ?? 0) + 1;
            $ges[(int) $b['winner_faction']]++;
        }
        $f['krieg']['schlachten_gesamt'] = count($bg);
        $f['krieg']['siege'] = ['Allianz' => $ges[0], 'Horde' => $ges[1], 'Unentschieden' => $ges[2]];
        $f['krieg']['je_schlachtfeld'] = $je;
        $ids = implode(',', array_map(fn($b) => (int) $b['id'], $bg));
        $pl = sw_lm_rows($db, "SELECT character_guid AS guid, SUM(score_killing_blows) AS kb, SUM(score_deaths) AS tode, SUM(score_healing_done) AS heal,
                SUM(attr_1) AS a1, COUNT(*) AS n FROM $c.pvpstats_players WHERE battleground_id IN ($ids) GROUP BY character_guid ORDER BY SUM(score_killing_blows) DESC LIMIT 3");
        $hl = sw_lm_rows($db, "SELECT character_guid AS guid, SUM(score_healing_done) AS heal, COUNT(*) AS n FROM $c.pvpstats_players
                WHERE battleground_id IN ($ids) GROUP BY character_guid ORDER BY SUM(score_healing_done) DESC LIMIT 1");
        $nm = sw_sp_namen($db, array_merge(array_column($pl, 'guid'), array_column($hl, 'guid')));
        $f['krieg']['gefaehrlichste_kaempfer'] = array_map(fn($p) => ['name' => $nm[(int) $p['guid']]['name'] ?? '?', 'volk' => $nm[(int) $p['guid']]['volk'] ?? '',
            'klasse' => $nm[(int) $p['guid']]['klasse'] ?? '', 'fraktion' => $nm[(int) $p['guid']]['fraktion'] ?? '', 'schlachten' => (int) $p['n'], 'todesstoesse' => (int) $p['kb'], 'eigene_tode' => (int) $p['tode']], $pl);
        if ($hl) $f['krieg']['bester_heiler'] = ['name' => $nm[(int) $hl[0]['guid']]['name'] ?? '?', 'klasse' => $nm[(int) $hl[0]['guid']]['klasse'] ?? '', 'fraktion' => $nm[(int) $hl[0]['guid']]['fraktion'] ?? '',
            'heilung' => (int) $hl[0]['heal'], 'schlachten' => (int) $hl[0]['n']];
        $wk = sw_lm_rows($db, "SELECT winner_faction AS w, COUNT(*) AS n FROM $c.pvpstats_battlegrounds WHERE date >= FROM_UNIXTIME(" . ($to - 7 * DAY_IN_SECONDS) . ") AND date < FROM_UNIXTIME($to) GROUP BY winner_faction");
        $woche = ['Allianz' => 0, 'Horde' => 0, 'Unentschieden' => 0];
        foreach ($wk as $w) $woche[SW_SP_FRAKTION[(int) $w['w']] ?? 'Unentschieden'] = (int) $w['n'];
        $f['krieg']['siege_7_tage'] = $woche;
    }
    return $f;
}

// ---------------------------------------------------------------- Sprachmodell
function sw_sp_llm(array $facts) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_sp_z', 'sw_z_openrouter() fehlt.');
    $system = 'Du schreibst für den "Azeroth-Kurier", eine Tageszeitung in der Welt von World of Warcraft, zwei Rubriken. '
        . '"Sport": die Arena – Ringkämpfe von Mannschaften (2 gegen 2, 3 gegen 3, 5 gegen 5) mit Wertung und das wöchentliche Turnier '
        . 'von Silberwacht; schreib wie ein Sportreporter, lebendig, mit Tabellenlage, Favoriten und Überraschungen. '
        . '"Krieg und Politik": die Schlachtfelder (Kriegshymnenschlucht, Arathibecken …) als Frontbericht im Krieg zwischen Allianz und Horde – '
        . 'wer gewinnt an Boden, wie steht es um die Moral, wer sind die Helden der Front; ernst, aber mit Feder. '
        . 'Strenge Regeln: nur die gelieferten Fakten; Namen, Teamnamen, Orte und Zahlen exakt übernehmen; nichts erfinden (keine Zitate, keine '
        . 'zusätzlichen Personen, Orte oder Ereignisse), keine erfundene Reihenfolge oder Vorgeschichte zwischen Kämpfen. "ein Abenteurer" bleibt anonym. Keine Erwähnung von Bots, KI, Servern oder Technik. '
        . 'Fehlen Fakten für eine Rubrik, gib für sie null zurück. Antworte nur mit JSON.';
    $user = "Fakten der letzten 24 Stunden:\n" . wp_json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Antworte mit JSON {"sport": {"titel": "knackige Schlagzeile", "text": "2 bis 4 Absätze, getrennt durch Leerzeilen"} oder null, '
        . '"krieg": {"titel": "Schlagzeile", "text": "2 bis 3 Absätze, getrennt durch Leerzeilen"} oder null}.';
    $model = function_exists('sw_z_env') ? sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash') : (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
    $j = sw_z_openrouter(['model' => $model, 'temperature' => 0.7, 'max_tokens' => 2200, 'reasoning' => ['enabled' => false],
        'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]], 75);
    if (is_wp_error($j)) return new WP_Error('sw_sp_ki', $j->get_error_message());
    $txt = trim((string) preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $out = json_decode($txt, true);
    if (!is_array($out)) return new WP_Error('sw_sp_ki', 'Antwort war kein JSON: ' . mb_substr($txt, 0, 200));
    return ['data' => $out, 'kosten' => (float) ($j['usage']['cost'] ?? 0), 'modell' => $model];
}

function sw_sp_artikel($x): ?array {
    if (!is_array($x)) return null;
    $t = trim(preg_replace('/\s+/u', ' ', (string) ($x['titel'] ?? '')), " \"„“”'»«");
    $abs = array_values(array_filter(array_map(fn($p) => trim(preg_replace('/[ \t]+/u', ' ', $p)), preg_split('/\n\s*\n/u', (string) ($x['text'] ?? '')))));
    if ($t === '' || !$abs) return null;
    return ['titel' => mb_strimwidth($t, 0, 140, '…'), 'absaetze' => array_slice(array_map(fn($p) => mb_strimwidth($p, 0, 1200, ' …'), $abs), 0, 4)];
}

function sw_sp_generate(int $postId, bool $force = false) {
    if (!sw_sp_is_issue($postId)) return new WP_Error('sw_sp_post', 'Keine Ausgabe des Azeroth-Kurier: ' . $postId);
    $have = get_post_meta($postId, SW_SP_META, true);
    if (!$force && is_array($have) && (!empty($have['sport']) || !empty($have['krieg']))) return $have;
    $tries = (int) get_post_meta($postId, '_sw_sp_versuche', true);
    if (!$force && $tries >= SW_SP_MAX_TRIES) return new WP_Error('sw_sp_genug', 'Schon ' . $tries . ' Versuche für diese Ausgabe.');
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return new WP_Error('sw_sp_db', 'Spieldatenbank nicht erreichbar.');
    try {
        $to = (int) get_post_time('U', true, $postId);
        $facts = sw_sp_fakten($db, $to - DAY_IN_SECONDS, $to);
    } finally {
        mysqli_close($db);
    }
    $sportLeer = !empty($facts['sport']['ruhig']);
    $llmFacts = ['sport' => $sportLeer ? null : $facts['sport'], 'krieg' => $facts['krieg'] ?: null];
    $data = ['fakten' => $facts, 'sport' => null, 'krieg' => null, 'zeit' => time()];
    if ($llmFacts['sport'] || $llmFacts['krieg']) {
        update_post_meta($postId, '_sw_sp_versuche', $tries + 1);
        $r = sw_sp_llm($llmFacts);
        if (is_wp_error($r)) return $r;
        $data['sport'] = $llmFacts['sport'] ? sw_sp_artikel($r['data']['sport'] ?? null) : null;
        $data['krieg'] = $llmFacts['krieg'] ? sw_sp_artikel($r['data']['krieg'] ?? null) : null;
        $data['modell'] = $r['modell'];
        $data['kosten'] = $r['kosten'];
    }
    update_post_meta($postId, SW_SP_META, wp_slash($data));
    return $data;
}

// ---------------------------------------------------------------- Zeitplan
add_action('sw_zeitung_nach_erstellen', function ($postId) {
    try {
        $postId = (int) $postId;
        if ($postId > 0 && get_post_status($postId) === 'publish' && !wp_next_scheduled('sw_sp_erzeugen', [$postId])) {
            wp_schedule_single_event(time() + 150, 'sw_sp_erzeugen', [$postId]);
        }
    } catch (Throwable $e) {
        error_log('[sportteil] planen: ' . $e->getMessage());
    }
}, 10, 1);

add_action('sw_sp_erzeugen', function ($postId) {
    try {
        $postId = (int) $postId;
        if (time() - (int) get_post_time('U', true, $postId) > 2 * DAY_IN_SECONDS) return;
        $r = sw_sp_generate($postId);
        if (is_wp_error($r)) {
            error_log('[sportteil] Ausgabe ' . $postId . ': ' . $r->get_error_message());
            if ($r->get_error_code() === 'sw_sp_ki' && (int) get_post_meta($postId, '_sw_sp_versuche', true) < SW_SP_MAX_TRIES) {
                wp_schedule_single_event(time() + 30 * MINUTE_IN_SECONDS, 'sw_sp_erzeugen', [$postId]);
            }
        }
    } catch (Throwable $e) {
        error_log('[sportteil] erzeugen: ' . $e->getMessage());
    }
}, 10, 1);

if (defined('WP_CLI') && WP_CLI) {
    add_action('sw_kurier_rubriken', function ($postId, $force, $nur) {
        if ($nur !== '' && $nur !== 'sport') return;
        try {
            $r = sw_sp_generate((int) $postId, (bool) $force);
        } catch (Throwable $e) {
            $r = new WP_Error('sw_sp_fehler', $e->getMessage());
        }
        if (is_wp_error($r)) { WP_CLI::warning('Sportteil: ' . $r->get_error_message()); return; }
        foreach (['sport' => 'Sport', 'krieg' => 'Krieg und Politik'] as $k => $label) {
            if (empty($r[$k])) { WP_CLI::log("$label: – (keine Fakten)"); continue; }
            WP_CLI::log("$label: " . $r[$k]['titel']);
            foreach ($r[$k]['absaetze'] as $p) WP_CLI::log('  ' . $p);
        }
        WP_CLI::success('Sportteil gespeichert' . (!empty($r['kosten']) ? sprintf(' (%.4f $)', $r['kosten']) : '') . '.');
    }, 10, 3);
}

// ---------------------------------------------------------------- Anzeige
function sw_sp_kasten_sport(array $f): string {
    $h = '';
    if (!empty($f['tabellenspitze_3v3'])) {
        $h .= '<div class="sw-sp-box"><p class="sw-sp-boxt">Tabelle 3 gegen 3</p><ol>';
        foreach ($f['tabellenspitze_3v3'] as $t) $h .= '<li>' . esc_html($t['team']) . ' <span>' . (int) $t['wertung'] . '</span></li>';
        $h .= '</ol></div>';
    }
    if (!empty($f['turnier'])) {
        $t = $f['turnier'];
        $h .= '<div class="sw-sp-box"><p class="sw-sp-boxt">Turnier</p><p>' . (!empty($t['turniersieger']) ? 'Sieger: <b>' . esc_html($t['turniersieger']['team']) . '</b>'
            : 'Qualifikation ' . esc_html($t['qualifikation']) . '<br>Hauptturnier ' . esc_html($t['hauptturnier'])) . '</p>'
            . '<p><a href="' . esc_url(home_url('/arena/')) . '">Turnierbaum →</a></p></div>';
    }
    return $h;
}

function sw_sp_kasten_krieg(array $f): string {
    if (empty($f['siege'])) return '';
    $w = $f['siege_7_tage'] ?? $f['siege'];
    $a = (int) ($w['Allianz'] ?? 0); $ho = (int) ($w['Horde'] ?? 0);
    $pa = $a + $ho ? round(100 * $a / ($a + $ho)) : 50;
    return '<div class="sw-sp-box"><p class="sw-sp-boxt">Frontlage, 7 Tage</p><div class="sw-sp-bar"><span style="width:' . $pa . '%">Allianz ' . $a
        . '</span><span>Horde ' . $ho . '</span></div><p>Heute: Allianz ' . (int) $f['siege']['Allianz'] . ', Horde ' . (int) $f['siege']['Horde']
        . ((int) $f['siege']['Unentschieden'] ? ', unentschieden ' . (int) $f['siege']['Unentschieden'] : '') . '</p></div>';
}

function sw_sp_html(array $d): string {
    $h = '';
    foreach (['krieg' => 'Krieg und Politik', 'sport' => 'Sport'] as $k => $label) {
        if (empty($d[$k])) continue;
        $box = $k === 'sport' ? sw_sp_kasten_sport($d['fakten']['sport'] ?? []) : sw_sp_kasten_krieg($d['fakten']['krieg'] ?? []);
        $h .= '<section class="sw-sp sw-sp-' . $k . '" aria-label="' . esc_attr($label) . '"><p class="sw-z-rubrik">' . esc_html($label) . '</p>'
            . '<h3 class="sw-sp-title">' . esc_html($d[$k]['titel']) . '</h3><div class="sw-sp-cols">' . ($box ? '<aside class="sw-sp-aside">' . $box . '</aside>' : '') . '<div class="sw-sp-text">';
        foreach ($d[$k]['absaetze'] as $p) $h .= '<p>' . esc_html($p) . '</p>';
        $h .= '</div></div></section>';
    }
    if ($h === '') return '';
    return '<style>.sw-z .sw-sp{margin:1.6rem 0 .8rem;padding-top:.6rem;border-top:3px double var(--ink,#2b2116)}'
        . '.sw-z .sw-sp-title{margin:.1rem 0 .6rem;font-family:var(--wp--preset--font-family--vollkorn,serif);font-size:clamp(1.3rem,3.6vw,1.8rem);line-height:1.15;color:var(--ink,#2b2116)}'
        . '.sw-sp-cols{display:flex;gap:1.2rem;align-items:flex-start}.sw-sp-text{flex:1;min-width:0}.sw-sp-aside{flex:0 0 13rem}'
        . '.sw-sp-box{border:1px solid var(--ink,#2b2116);padding:.5rem .7rem;margin-bottom:.7rem;font-size:.88rem}.sw-z .sw-sp-box p{margin:.2rem 0;text-indent:0;text-align:left}'
        . '.sw-sp-boxt{font-weight:800;text-transform:uppercase;letter-spacing:.12em;font-size:.72rem;border-bottom:1px solid var(--rule,#2b211655);padding-bottom:.2rem}'
        . '.sw-sp-box ol{margin:.2rem 0 0 1.1rem;padding:0}.sw-sp-box li span{float:right;font-variant-numeric:tabular-nums}'
        . '.sw-sp-bar{display:flex;height:1.3rem;font-size:.7rem;color:#fff;margin:.35rem 0;border:1px solid var(--ink,#2b2116)}'
        . '.sw-sp-bar span{display:flex;align-items:center;padding:0 .35rem;white-space:nowrap;overflow:hidden;background:#7d1c12;flex:1}.sw-sp-bar span:first-child{background:#1d3a72;flex:none}'
        . '@media(max-width:640px){.sw-sp-cols{flex-direction:column}.sw-sp-aside{flex:none;width:100%}}</style>' . $h;
}

add_filter('the_content', function ($c) {
    try {
        if (!in_the_loop() || !is_main_query() || !function_exists('sw_sw_on') || !sw_sw_on('sportteil') || !is_singular('post')) return $c;
        $id = (int) get_queried_object_id();
        if (!$id || (int) get_the_ID() !== $id || !sw_sp_is_issue($id)) return $c;
        $d = get_post_meta($id, SW_SP_META, true);
        if (!is_array($d)) return $c;
        $html = sw_sp_html($d);
        if ($html === '') return $c;
        foreach (['<section class="sw-z-wanted-wrap"', '<section class="sw-z-short"', '<aside class="sw-z-diary"', '<footer class="sw-z-foot"'] as $a) {
            $pos = strpos($c, $a);
            if ($pos !== false) return substr_replace($c, $html, $pos, 0);
        }
        return $c . '<div class="sw-z">' . $html . '</div>';
    } catch (Throwable $e) {
        error_log('[sportteil] anzeigen: ' . $e->getMessage());
        return $c;
    }
}, 14);

add_action('template_redirect', function () {
    if (function_exists('sw_sw_state') && sw_sw_state('sportteil') === 'vorschau' && is_singular('post')) nocache_headers();
});
