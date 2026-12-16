<?php
/*
 * Seelenfaden Stufe 6 (SW-471): Tagebuch der Bots – das „innere Selbst“.
 *
 * Jede Nacht (ab SW_SFT_STUNDE, im Zeitfenster der Besinnung) bekommt jeder Bot, der gestern etwas erlebt hat
 * (sw_bot_erlebnis, Seelenfaden Stufe 2), einen Eintrag in sw_spieler.tagebuch (eigene Datenbank: das CMS darf in
 * acore_characters keine Tabellen anlegen; übersteht die Stunde null – ein Eintrag gilt nur, solange guid UND Name passen):
 *   vorlage – ohne KI, eine Zeile aus seinen wichtigsten Erlebnissen („Gruppe mit Crovgiz, Stufe 23 in Dämmerwald.“)
 *   ki      – für bemerkenswerte Tage (ein Erlebnis ab Wichtigkeit 7 oder Kontakt mit einem echten Spieler), höchstens
 *             sw_sft_max (300) je Tag, die bemerkenswertesten zuerst: 3–5 Sätze in Ich-Form im Ton seines Wesens.
 * Lore-Sieb (sw_sft_sieb): kein Bezug auf Technik, Spieler als Menschen, KI, echte Welt; mindestens ein Wort aus den
 * Fakten. Was durchfällt, bleibt bei der Vorlage (sieb = 0, Grund im Log).
 * Der KI-Eintrag gibt außerdem einen Merksatz für mod-pbc (mod_pbc_memories, zweite Person) – den liest die Besinnung
 * des Hüters, und pbc 0020 zeigt den letzten Eintrag im Gemüt-Block des Chats.
 * Website: Steckbrief-Abschnitt „Tagebuch“ (14 Tage, nur für Angemeldete – SW-461 Entscheidung 4).
 *
 * WP-CLI:  wp sw-seelenfaden tagebuch [--tag=<JJJJ-MM-TT>] [--name=<Bot>] [--ki=<n>] [--trocken]
 *          wp sw-seelenfaden tagebuch-zeigen <Bot> [--n=<n>]
 */
defined('ABSPATH') || exit;

const SW_SFT_STUNDE = 2;        // frühestens ab 2 Uhr für gestern (Vorlagen); KI im Zeitfenster der Besinnung
const SW_SFT_HAEPPCHEN = 12;    // KI-Einträge je Runde (parallel)
const SW_SFT_ERLEBNISSE = 14;   // so viele Erlebnisse bekommt die KI höchstens
// groß/klein beachten: „lag“ (liegen) ist erlaubt, „KI“ nicht
const SW_SFT_VERBOTEN = '/\b(KI|AI|Bots?|Server|Spieler(?:in|innen)?|Account|Login|[Ee]inloggen|[Aa]usloggen|[Oo]ffline|[Oo]nline|Internet|Handy|Computer|Discord|Algorithmus|Sprachmodell|Emojis?|Level-?[Uu]p|NPCs?|Addons?|Patch)\b/u';

function sw_sft_db() {
    if (!function_exists('sw_lm_connect')) return false;
    static $db = null;
    if ($db === null) $db = sw_lm_connect() ?: false;
    return $db;
}

function sw_sft_c(): string {
    return sw_lm_db_names()['char'];
}

/** Gibt es die Erlebnisse (Seelenfaden gebaut) und die Spieler-Datenbank? Legt dann die Tagebuch-Tabelle an. */
function sw_sft_da($db): bool {
    static $da = null;
    if ($da !== null) return $da;
    $c = sw_sft_c();
    $r = sw_lm_rows($db, "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . trim($c, '`') . "' AND TABLE_NAME = 'sw_bot_erlebnis'");
    if ((int) ($r[0]['n'] ?? 0) !== 1 || !function_exists('sw_sp_exec')) return $da = false;
    return $da = sw_sp_exec("CREATE TABLE IF NOT EXISTS tagebuch (
        guid INT UNSIGNED NOT NULL, tag DATE NOT NULL, name VARCHAR(12) NOT NULL DEFAULT '' COMMENT 'Charaktername (guid wird nach Stunde null neu vergeben)',
        text VARCHAR(1200) NOT NULL, quelle ENUM('vorlage','ki') NOT NULL DEFAULT 'vorlage',
        wichtig TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'höchste Erlebnis-Wichtigkeit des Tages', echt TINYINT UNSIGNED NOT NULL DEFAULT 0,
        sieb TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0 = KI-Text vom Lore-Sieb verworfen', erstellt INT UNSIGNED NOT NULL,
        PRIMARY KEY (guid, tag), KEY tag_wichtig (tag, wichtig)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Seelenfaden SW-471: Tagebuch der Bots (CMS schreibt, pbc 0020 liest)'");
}

/** [von, bis] eines Tages in Ortszeit als Unixzeit. */
function sw_sft_spanne(string $tag): array {
    $d = new DateTimeImmutable($tag . ' 00:00:00', wp_timezone());
    return [$d->getTimestamp(), $d->modify('+1 day')->getTimestamp()];
}

function sw_sft_gestern(): string {
    return (new DateTimeImmutable('yesterday', wp_timezone()))->format('Y-m-d');
}

/** Erlebnisse eines Tages je Bot: guid => [[zeit, art, wichtig, echt, zone, text], …] (nur Zufallsbots mit Text). */
function sw_sft_erlebnisse($db, string $tag, array $nur = []): array {
    [$von, $bis] = sw_sft_spanne($tag);
    $c = sw_sft_c();
    $w = $nur ? ' AND guid IN (' . implode(',', array_map('intval', $nur)) . ')' : '';
    $out = [];
    foreach (sw_lm_rows($db, "SELECT e.guid, e.zeit, e.art, e.wichtig, e.partner_echt, e.zone, e.text, c.name FROM $c.sw_bot_erlebnis e
            JOIN $c.characters c ON c.guid = e.guid WHERE e.zeit >= $von AND e.zeit < $bis AND e.text <> ''" . str_replace('guid', 'e.guid', $w) . " ORDER BY e.guid, e.zeit") as $r)
        $out[(int) $r['guid']][] = [(int) $r['zeit'], (string) $r['art'], (int) $r['wichtig'], (int) $r['partner_echt'], (int) $r['zone'], (string) $r['text'], (string) $r['name']];
    return $out;
}

/** Zeile ohne KI aus den wichtigsten Erlebnissen (bis zu drei, gleiche Arten zusammengefasst). */
function sw_sft_vorlage(array $er): string {
    usort($er, fn($a, $b) => [$b[2], $a[0]] <=> [$a[2], $b[0]]);
    $teile = []; $arten = []; $orte = [];
    foreach ($er as $e) {
        if (isset($arten[$e[1]])) { $arten[$e[1]]++; continue; }
        $arten[$e[1]] = 1;
        if (count($teile) < 3) $teile[] = $e[5];
        if ($e[4] && count($orte) < 2 && function_exists('sw_spb_zone') && ($z = sw_spb_zone($e[4])) !== '') $orte[$z] = 1;
    }
    $n = count($er);
    $kopf = $n >= 15 ? 'Ein voller Tag' : ($n >= 5 ? 'Ein bewegter Tag' : 'Ein ruhiger Tag');
    $ort = $orte ? ' in ' . implode(' und ', array_keys($orte)) : '';
    $t = $kopf . $ort . '. ' . ucfirst(implode('; ', $teile)) . '.';
    return mb_substr(preg_replace('/\.\.+$/', '.', $t), 0, 400);
}

/** Lore-Sieb: '' = in Ordnung, sonst Grund. */
function sw_sft_sieb(string $text, string $fakten): string {
    if (mb_strlen($text) < 40) return 'zu kurz';
    if (preg_match('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', $text)) return 'Emoji';
    if (preg_match(SW_SFT_VERBOTEN, $text, $m)) return 'Wort „' . $m[0] . '“';
    if (preg_match('/\b(19|20)\d\d\b|https?:|www\./iu', $text)) return 'echte Welt';
    // Zahlen nur, wenn sie in den Fakten stehen (Modelle erfinden gern Gold, Stunden, Gegner)
    preg_match_all('/\d+/u', $text, $z);
    foreach ($z[0] as $zahl) if (!preg_match('/(?<!\d)' . $zahl . '(?!\d)/', $fakten)) return 'Zahl ' . $zahl . ' erfunden';
    // mindestens ein großgeschriebenes Wort ab 4 Buchstaben (Name, Ort, Gegner) aus den Fakten
    preg_match_all('/\p{Lu}[\p{L}\'’-]{3,}/u', $text, $w);
    $f = mb_strtolower($fakten);
    foreach ($w[0] as $wort) if (str_contains($f, mb_strtolower($wort))) return '';
    return 'nichts aus den Fakten';
}

/** Was die KI über den Bot wissen soll (Name, Volk, Klasse, Stufe, Wesen, Stimmung, Ziele). */
function sw_sft_steckbrief($db, int $guid): array {
    $c = sw_sft_c();
    $r = sw_lm_rows($db, "SELECT name, race, class, gender, level FROM $c.characters WHERE guid = $guid")[0] ?? null;
    if (!$r) return [];
    $cls = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']][0] ?? '') : '';
    $race = defined('SW_P_RACE') ? (SW_P_RACE[(int) $r['race']] ?? '') : '';
    $s = ['name' => (string) $r['name'], 'wer' => trim("$race $cls") . ', Stufe ' . (int) $r['level'], 'gender' => (int) $r['gender']];
    if (function_exists('sw_sf_seele')) {
        $seele = sw_sf_seele($db, $guid, (int) $r['gender'], true);
        if (!empty($seele['wesen'])) $s['wesen'] = trim(implode(', ', $seele['wesen']['zuege']) . '; am wichtigsten: ' . $seele['wesen']['wert'], '; ');
        if (!empty($seele['gemuet'])) $s['stimmung'] = $seele['gemuet']['text'];
        foreach ($seele['ziele'] ?? [] as $z) if ($z['stand'] === 'aktiv') $s[$z['ebene'] === 'leben' ? 'lebensziel' : 'wochenziel'] = $z['name'];
    }
    return $s;
}

function sw_sft_body(array $s, array $er, string $tag, string $vorher): array {
    usort($er, fn($a, $b) => $b[2] <=> $a[2]);
    $er = array_slice($er, 0, SW_SFT_ERLEBNISSE);
    usort($er, fn($a, $b) => $a[0] <=> $b[0]);
    $liste = array_map(fn($e) => wp_date('H:i', $e[0]) . (function_exists('sw_spb_zone') && $e[4] && ($z = sw_spb_zone($e[4])) !== '' ? " ($z)" : '') . ': ' . $e[5], $er);
    $welt = function_exists('sw_z_aera') ? sw_z_aera() : 'Classic';
    $system = "Du bist {$s['name']}, {$s['wer']}, ein Bewohner Azeroths ($welt). "
        . (!empty($s['wesen']) ? "Dein Wesen: {$s['wesen']}. " : '')
        . (!empty($s['stimmung']) ? "Deine Stimmung: {$s['stimmung']}. " : '')
        . (!empty($s['lebensziel']) ? "Dein Lebensziel: {$s['lebensziel']}. " : '') . (!empty($s['wochenziel']) ? "Diese Woche: {$s['wochenziel']}. " : '')
        . 'Du schreibst abends in dein Tagebuch. Regeln: Nur die gelieferten Erlebnisse, nichts erfinden (keine weiteren Ereignisse, Zahlen, Orte, Namen). '
        . 'Ich-Form, 3 bis 5 Sätze, im Ton deines Wesens (mutige prahlen, vorsichtige zweifeln, gesellige erzählen von anderen …), was dich bewegt hat und was du vorhast. '
        . 'Du lebst in Azeroth: keine Spieler, Server, Technik, KI, Stufen-Zahlen als Spielbegriff, keine Emojis, keine echte Welt. Antworte nur mit JSON.';
    $user = 'Deine Erlebnisse am ' . wp_date('l, j. F', sw_sft_spanne($tag)[0]) . ":\n- " . implode("\n- ", $liste)
        . ($vorher !== '' ? "\n\nDein letzter Eintrag: " . mb_strimwidth($vorher, 0, 300, '…') : '')
        . "\n\nJSON: {\"text\":\"3–5 Sätze Tagebuch\",\"merke\":\"1 Satz in der zweiten Person (Du …), was dir von gestern bleibt\",\"wichtig\":1-10}";
    $body = ['model' => function_exists('sw_sp_modell') ? sw_sp_modell() : '', 'temperature' => 0.85, 'max_tokens' => 500,
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], 'reasoning' => ['enabled' => false]];
    return $body;
}

/**
 * Tagebuch eines Tages schreiben. $ki = höchstens so viele KI-Einträge in diesem Lauf (null = bis zur Tagesgrenze).
 * Gibt [vorlagen, ki, gesiebt, fehler] zurück.
 */
function sw_sft_lauf(string $tag, ?int $ki = null, array $nur = [], bool $trocken = false): array {
    $db = sw_sft_db();
    if (!$db || !sw_sft_da($db)) return [0, 0, 0, 0];
    $c = sw_sft_c();
    $alle = sw_sft_erlebnisse($db, $tag, $nur);
    $vorl = 0;
    // 1. Vorlagen für alle, die noch keinen Eintrag haben
    $hat = [];
    if ($alle) foreach (sw_sp_rows("SELECT guid FROM tagebuch WHERE tag = '$tag' AND guid IN (" . implode(',', array_keys($alle)) . ')') as $r) $hat[(int) $r['guid']] = 1;
    $werte = [];
    foreach ($alle as $g => $er) {
        if (isset($hat[$g])) continue;
        $max = max(array_column($er, 2));
        $echt = (int) (max(array_column($er, 3)) > 0);
        $werte[] = "($g, '$tag', " . sw_sp_q($er[0][6]) . ', ' . sw_sp_q(sw_sft_vorlage($er)) . ", 'vorlage', $max, $echt, 1, " . time() . ')';
    }
    if (!$trocken) foreach (array_chunk($werte, 200) as $teil) {
        if (sw_sp_exec('INSERT IGNORE INTO tagebuch (guid, tag, name, text, quelle, wichtig, echt, sieb, erstellt) VALUES ' . implode(',', $teil))) $vorl += count($teil);
    }
    else $vorl = count($werte);
    // 2. KI für Bemerkenswerte (Erlebnis ≥ 7 oder echter Spieler), die bemerkenswertesten zuerst
    $grenze = (int) get_option('sw_sft_max', 300);
    $schon = (int) (sw_sp_rows("SELECT COUNT(*) n FROM tagebuch WHERE tag = '$tag' AND (quelle = 'ki' OR sieb = 0)")[0]['n'] ?? 0);
    $frei = max(0, min($ki ?? PHP_INT_MAX, $grenze - $schon));
    $wahl = $frei ? sw_sp_rows("SELECT guid FROM tagebuch WHERE tag = '$tag' AND quelle = 'vorlage' AND sieb = 1 AND (wichtig >= 7 OR echt = 1)"
        . ($nur ? ' AND guid IN (' . implode(',', array_map('intval', $nur)) . ')' : '') . " ORDER BY echt DESC, wichtig DESC, guid LIMIT $frei") : [];
    if ($trocken) return [$vorl, count($wahl), 0, 0];
    $kiN = 0; $sieb = 0; $fehler = 0;
    foreach (array_chunk(array_column($wahl, 'guid'), SW_SFT_HAEPPCHEN) as $teil) {
        if (function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) break;
        $auftr = [];
        foreach ($teil as $g) {
            $g = (int) $g;
            $s = sw_sft_steckbrief($db, $g);
            if (!$s || empty($alle[$g])) continue;
            $vorher = (string) (sw_sp_rows("SELECT text FROM tagebuch WHERE guid = $g AND name = " . sw_sp_q($s['name']) . " AND tag < '$tag' AND quelle = 'ki' ORDER BY tag DESC LIMIT 1")[0]['text'] ?? '');
            // ohne den eigenen Namen – sonst „belegt“ schon jedes „Ich, Ougik, …“
            $fakten = implode(' ', array_map(fn($e) => $e[5] . ' ' . (function_exists('sw_spb_zone') ? sw_spb_zone($e[4]) : ''), $alle[$g]));
            $auftr[$g] = [sw_sft_body($s, $alle[$g], $tag, $vorher), $fakten];
        }
        if (!$auftr) continue;
        $antw = sw_spk_viele_roh(array_map(fn($a) => $a[0], $auftr));
        foreach ($auftr as $g => [$b, $fakten]) {
            $a = $antw[$g] ?? null;
            if (is_wp_error($a) || !is_array($a)) { $fehler++; continue; }
            $u = $a['usage'] ?? [];
            if (function_exists('sw_sp_kosten')) sw_sp_kosten('tagebuch', (string) ($a['model'] ?? ''), (int) ($u['prompt_tokens'] ?? 0), (int) ($u['completion_tokens'] ?? 0));
            $j = function_exists('sw_z_json') ? sw_z_json($a) : json_decode((string) ($a['choices'][0]['message']['content'] ?? ''), true);
            if (is_array($j) && array_is_list($j) && is_array($j[0] ?? null)) $j = $j[0];   // manche Modelle antworten mit [ {…} ]
            $text = is_array($j) ? trim(preg_replace('/\s+/u', ' ', (string) ($j['text'] ?? ''))) : '';
            if ($text === '') { $fehler++; continue; }   // kein JSON – nächster Lauf versucht es wieder
            $grund = sw_sft_sieb($text, $fakten);
            if ($grund !== '') {
                $sieb++;
                sw_sp_exec("UPDATE tagebuch SET sieb = 0 WHERE guid = $g AND tag = '$tag'");
                error_log("[sw-tagebuch] $g $tag gesiebt: $grund – " . mb_substr($text, 0, 160));
                continue;
            }
            sw_sp_exec('UPDATE tagebuch SET text = ' . sw_sp_q(mb_substr($text, 0, 1200)) . ", quelle = 'ki', erstellt = " . time() . " WHERE guid = $g AND tag = '$tag'");
            $kiN++;
            // Merksatz für mod-pbc (zweite Person) – nur, wenn er auch durchs Sieb geht
            $merke = trim((string) ($j['merke'] ?? ''));
            if ($merke !== '' && sw_sft_sieb($merke . ' ' . $text, $fakten) === '' && !preg_match(SW_SFT_VERBOTEN, $merke)) {
                $w = max(3, min(9, (int) ($j['wichtig'] ?? 5)));
                @mysqli_query($db, "INSERT INTO $c.mod_pbc_memories (bot_guid, memory_text, importance) VALUES ($g, '"
                    . mysqli_real_escape_string($db, mb_substr($merke, 0, 300)) . "', $w)");
            }
        }
    }
    return [$vorl, $kiN, $sieb, $fehler];
}

/** Stündlich: gestern nachtragen (Vorlagen ab SW_SFT_STUNDE, KI im Zeitfenster der Besinnung). */
function sw_sft_takt(): void {
    if (get_option('sw_sft_an', 'an') !== 'an' || (int) wp_date('G') < SW_SFT_STUNDE) return;
    $tag = sw_sft_gestern();
    $darf = function_exists('sw_spb_darf') && sw_spb_darf();
    for ($runde = 0; $runde < 6; $runde++) {
        [$v, $k, $s, $f] = sw_sft_lauf($tag, $darf ? SW_SFT_HAEPPCHEN * 2 : 0);
        if (!$darf || $k + $s + $f === 0) break;
    }
}
add_action('init', function () {
    if (!wp_next_scheduled('sw_sft_takt')) wp_schedule_event(time() + 1200, 'hourly', 'sw_sft_takt');
});
add_action('sw_sft_takt', 'sw_sft_takt');

/** Einträge eines Bots (neueste zuerst). */
function sw_sft_eintraege($db, int $guid, int $n = 14, string $name = ''): array {
    if (!$db || !sw_sft_da($db)) return [];
    if ($name === '') $name = (string) (sw_lm_rows($db, 'SELECT name FROM ' . sw_sft_c() . ".characters WHERE guid = $guid")[0]['name'] ?? '');
    if ($name === '') return [];
    return sw_sp_rows("SELECT tag, text, quelle FROM tagebuch WHERE guid = $guid AND name = " . sw_sp_q($name) . ' ORDER BY tag DESC LIMIT ' . max(1, $n));
}

/** Steckbrief-Abschnitt „Tagebuch“ (nur Angemeldete). */
function sw_sft_kasten($db, array $c): string {
    if (!function_exists('sw_sw_on') || !sw_sw_on('seelenfaden') || !$db) return '';
    $e = sw_sft_eintraege($db, (int) $c['guid'], 14, (string) $c['name']);
    if (!$e) return '';
    $h = '<section class="sw-sb-sec gsf-tagebuch"><h3>Tagebuch</h3>';
    if (!is_user_logged_in()) return $h . '<p class="sw-muted">' . esc_html((string) $c['name']) . ' führt Tagebuch. Lesen können es nur angemeldete Abenteurer.</p></section>';
    $h .= '<ol class="gsf-tb">';
    foreach ($e as $r) {
        $ts = sw_sft_spanne((string) $r['tag'])[0];
        $h .= '<li class="gsf-tb-' . ($r['quelle'] === 'ki' ? 'ki' : 'kurz') . '"><time datetime="' . esc_attr((string) $r['tag']) . '">' . esc_html(wp_date('D, j. M', $ts)) . '</time>'
            . '<p>' . esc_html((string) $r['text']) . '</p></li>';
    }
    return $h . '</ol></section>';
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-seelenfaden tagebuch', function ($args, $assoc) {
        $db = sw_sft_db();
        if (!$db || !sw_sft_da($db)) WP_CLI::error('Keine Erlebnisse (Seelenfaden nicht gebaut?).');
        $tag = (string) ($assoc['tag'] ?? sw_sft_gestern());
        if (!preg_match('/^\d{4}-\d\d-\d\d$/', $tag)) WP_CLI::error('--tag=JJJJ-MM-TT');
        $nur = [];
        if (!empty($assoc['name'])) {
            $r = sw_lm_rows($db, "SELECT guid FROM " . sw_sft_c() . ".characters WHERE name = '" . mysqli_real_escape_string($db, (string) $assoc['name']) . "'");
            if (!$r) WP_CLI::error('Bot nicht gefunden.');
            $nur = [(int) $r[0]['guid']];
        }
        $t = time();
        [$v, $k, $s, $f] = sw_sft_lauf($tag, isset($assoc['ki']) ? (int) $assoc['ki'] : null, $nur, !empty($assoc['trocken']));
        WP_CLI::success(sprintf('%s: %d Vorlagen, %d KI-Einträge, %d vom Sieb verworfen, %d Fehler (%d s)%s', $tag, $v, $k, $s, $f, time() - $t, !empty($assoc['trocken']) ? ' – trocken' : ''));
    });
    WP_CLI::add_command('sw-seelenfaden tagebuch-zeigen', function ($args, $assoc) {
        $db = sw_sft_db();
        $r = sw_lm_rows($db, "SELECT guid FROM " . sw_sft_c() . ".characters WHERE name = '" . mysqli_real_escape_string($db, (string) ($args[0] ?? '')) . "'");
        if (!$r) WP_CLI::error('Bot nicht gefunden.');
        foreach (sw_sft_eintraege($db, (int) $r[0]['guid'], (int) ($assoc['n'] ?? 5)) as $e) WP_CLI::log("{$e['tag']} [{$e['quelle']}] {$e['text']}");
    });
}
