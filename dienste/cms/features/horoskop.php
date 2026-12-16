<?php
/*
 * Funktion „horoskop“ – Horoskop im Azeroth-Kurier.
 *   Tageshoroskop von „Madame Ysolde“: pro Volk ein Sternzeichen, zwei Sätze (Vorhersage + Rat), Sterne 1–5 und ein Glücksbringer.
 *   Höchstens drei Völker mit Bezug zu den Ereignissen des Tages; bewusst ohne Zahlen (Antworten mit Ziffern werden verworfen).
 *   Erzeugt wird NACH der Ausgabe: sw-zeitung.php ruft do_action('sw_zeitung_nach_erstellen', $postId, $fakten); hier wird nur ein
 *   einmaliges Cron-Ereignis geplant. Ein KI-Aufruf pro Ausgabe (höchstens ein zweiter Versuch bei Fehlern), nie beim Seitenaufruf.
 *   Ergebnis in Post-Meta „sw_hk“. Anzeige per the_content nur in Zeitungs-Ausgaben und nur mit sw_sw_on('horoskop');
 *   der gespeicherte Beitrag bleibt unverändert. Symbole: echte WoW-Volkssymbole, lokal unter /zam/ (werkzeuge/zam_lokal_mehr.py).
 *   WP-CLI: wp sw-kurier rubriken [<post-id>] [--neu] [--nur=horoskop]
 */
defined('ABSPATH') || exit;

const SW_HK_META = 'sw_hk';
const SW_HK_MAX_TRIES = 2;
// slug => [Rassen-ID, Name (Mehrzahl), Symbol-Stamm, Allianz?, Heimatstadt (SW_EV_CITIES-ID)]
const SW_HK_VOELKER = [
    'menschen'   => [1, 'Menschen', 'human', true, 0],
    'zwerge'     => [3, 'Zwerge', 'dwarf', true, 1],
    'nachtelfen' => [4, 'Nachtelfen', 'nightelf', true, 2],
    'gnome'      => [7, 'Gnome', 'gnome', true, 1],
    'draenei'    => [11, 'Draenei', 'draenei', true, 3],
    'orcs'       => [2, 'Orcs', 'orc', false, 4],
    'untote'     => [5, 'Untote', 'undead', false, 5],
    'tauren'     => [6, 'Tauren', 'tauren', false, 6],
    'trolle'     => [8, 'Trolle', 'troll', false, 4],
    'blutelfen'  => [10, 'Blutelfen', 'bloodelf', false, 7],
];
/**
 * Völker des aktiven Zeitalters (SW-118): Draenei und Blutelfen erst ab TBC (Höchststufe über 60) – vorher stand in Classic
 * ein Horoskop für Draenei („ein Kristall in der Exodar“) in der Sonntagszeitung.
 */
function sw_hk_voelker(): array {
    $max = function_exists('sw_z_stufe_max') ? sw_z_stufe_max() : 80;
    return $max > 60 ? SW_HK_VOELKER : array_diff_key(SW_HK_VOELKER, ['draenei' => 1, 'blutelfen' => 1]);
}

// Sternzeichen der Völker (fest, als „im Zeichen …“) – wie in einem echten Zeitungshoroskop
const SW_HK_ZEICHEN = [
    'menschen' => 'des Löwen', 'zwerge' => 'des Ambosses', 'nachtelfen' => 'der Eule', 'gnome' => 'des Zahnrads', 'draenei' => 'des Kristalls',
    'orcs' => 'der Axt', 'untote' => 'der Fledermaus', 'tauren' => 'des Kodos', 'trolle' => 'des Raptors', 'blutelfen' => 'des Phönix',
];
// Falls das Sprachmodell ein Volk vergisst oder Unbrauchbares liefert: [Text, Sterne 1–5, Glücksbringer]
const SW_HK_RESERVE = [
    'menschen'   => ['Ein Brief vom Amt in Sturmwind liegt in der Luft. Füll ihn aus, bevor er dich ausfüllt.', 3, 'ein frisch gespitzter Federkiel'],
    'zwerge'     => ['Der Bart sitzt, das Bier ist kalt, der Hammer liegt gut in der Hand. Mehr verlangen die Sterne heute nicht.', 4, 'ein Krug Dunkelbräu'],
    'nachtelfen' => ['Elune schenkt dir heute einen ruhigen Abend unter den Sternen. Verschlaf ihn nicht gleich um ein paar Jahrhunderte.', 4, 'eine Eulenfeder'],
    'gnome'      => ['Heute explodiert weniger als sonst. Verlass dich trotzdem nicht darauf und halte Abstand zu allem, was tickt.', 2, 'ein Schraubenschlüssel'],
    'draenei'    => ['Das Licht leuchtet dir den Weg. Achte nur darauf, wo du landest, wenn du dich verläufst.', 4, 'ein glatter Kristallsplitter'],
    'orcs'       => ['Stärke und Ehre sind heute mit dir, die Geduld eher nicht. Atme tief durch, bevor du die Axt ziehst.', 3, 'ein Wolfszahn'],
    'untote'     => ['Achte heute auf deine Knochen, sie haben eigene Pläne. Ein Stück Garn in der Tasche schadet nicht.', 2, 'eine Rolle Leinenfaden'],
    'tauren'     => ['Die Erdmutter lächelt dir zu. Schau trotzdem genau hin, wohin du deine Hufe setzt.', 5, 'ein Kodohorn'],
    'trolle'     => ['Die Geister flüstern dir zu: Bleib locker, Mann. Wer entspannt bleibt, trifft auch besser.', 4, 'ein bemalter Voodoo-Knochen'],
    'blutelfen'  => ['Dein Spiegelbild findet dich heute besonders gelungen. Das ist ein guter Anfang für einen langen Tag.', 3, 'ein Taschenspiegel'],
];

// ---------------------------------------------------------------- Grundlagen
function sw_hk_is_issue($post): bool {
    $p = get_post($post);
    return $p instanceof WP_Post && $p->post_type === 'post' && has_category(defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', $p);
}

/** Echte WoW-Volkssymbole; das Geschlecht wechselt von Ausgabe zu Ausgabe. */
function sw_hk_icon(string $slug, int $postId): string {
    $stem = SW_HK_VOELKER[$slug][2] ?? 'human';
    $g = (crc32($slug . '|' . $postId) & 1) ? 'female' : 'male';
    return home_url('/zam/images/wow/icons/large/achievement_character_' . $stem . '_' . $g . '.jpg');
}

/** Kleingeschriebene Namen echter Spieler (wie steckbriefe.php; ohne die Funktion: alle Nicht-RNDBOT-Charaktere). */
function sw_hk_player_names($db): array {
    if ($db && function_exists('sw_sb_player_names')) return (array) sw_sb_player_names($db);
    if (!$db || !function_exists('sw_lm_rows')) return [];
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

/** Spielernamen → „ein Abenteurer“. */
function sw_hk_scrub(string $text, array $set): string {
    if (!$set) return $text;
    if (function_exists('sw_sb_scrub')) return sw_sb_scrub($text, $set);
    return (string) preg_replace_callback('/\p{L}[\p{L}\'’]*/u', fn($m) => isset($set[mb_strtolower($m[0])]) ? 'ein Abenteurer' : $m[0], $text);
}

function sw_hk_scrub_deep($v, array $set) {
    if (is_string($v)) return sw_hk_scrub($v, $set);
    if (is_array($v)) {
        foreach ($v as $k => $x) $v[$k] = sw_hk_scrub_deep($x, $set);
    }
    return $v;
}

// ---------------------------------------------------------------- Fakten des Tages
function sw_hk_facts(int $postId, $db): array {
    $f = json_decode((string) get_post_meta($postId, 'sw_zeitung_fakten', true), true);
    if (!is_array($f)) $f = [];
    $to = (int) get_post_time('U', true, $postId);
    $from = $to - DAY_IN_SECONDS;
    $col = fn(string $list, string $key, int $max) => array_slice(array_values(array_unique(array_filter(array_map(
        fn($r) => is_array($r) ? trim((string) ($r[$key] ?? '')) : '', (array) ($f[$list] ?? []))))), 0, $max);

    $out = ['datum' => wp_date('l, j. F Y', $to)];
    $out['feste'] = array_values(array_filter((array) ($f['feste_laufend'] ?? []), 'is_string'));
    $out['belagerungen'] = array_map(fn($b) => ['stadt' => (string) ($b['stadt'] ?? ''), 'ausgang' => (string) ($b['ausgang'] ?? '')], (array) ($f['belagerungen'] ?? []));
    $out['besiegte_bosse'] = $col('bosse_besiegt', 'boss', 3);
    $out['erzfeinde_auf_freiem_fuss'] = array_values(array_filter(array_map(fn($n) => !empty($n['name']) ? ['name' => (string) $n['name'], 'ort' => (string) ($n['ort'] ?? '')] : null,
        array_slice((array) ($f['nemesis'] ?? []), 0, 3))));
    $out['seltene_gegner_erlegt'] = $col('seltene_gegner', 'gegner', 4);
    $out['gefaehrlichste_gegner'] = $col('niederlagen', 'gegner', 3);
    // Bewusst ohne Zahlen, Preise und Statistiken pro Volk – sonst schreibt das Sprachmodell Zahlen ab statt Vorhersagen
    $cities = defined('SW_EV_CITIES') ? SW_EV_CITIES : [];
    $out['voelker'] = [];
    foreach (sw_hk_voelker() as $slug => [$race, $name, , $alliance, $city]) {
        $v = ['volk' => $name, 'fraktion' => $alliance ? 'Allianz' : 'Horde', 'sternzeichen' => 'im Zeichen ' . SW_HK_ZEICHEN[$slug]];
        if (isset($cities[$city])) $v['heimatstadt'] = $cities[$city];
        $out['voelker'][$slug] = $v;
    }
    return array_filter($out, fn($x) => $x !== [] && $x !== '' && $x !== null);
}

// ---------------------------------------------------------------- Sprachmodell
function sw_hk_llm(array $facts) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_hk_z', 'sw_z_openrouter() fehlt.');
    $system = 'Du bist Madame Ysolde, die Sterndeuterin des "Azeroth-Kurier", einer Tageszeitung in der Welt von World of Warcraft. '
        . 'Du schreibst das Tageshoroskop für die ' . (count(sw_hk_voelker()) === 10 ? 'zehn' : 'acht') . ' Völker, so wie in einer echten Zeitung, auf Deutsch. Jedes Volk hat ein festes Sternzeichen. '
        . 'Für jedes Volk: genau zwei kurze Sätze, zusammen höchstens 32 Wörter, in der Du-Form. Satz 1 sagt, was die Sterne heute bringen '
        . '(Stimmung, eine Begegnung, eine Gelegenheit oder eine kleine Gefahr). Satz 2 ist ein konkreter Rat mit Augenzwinkern. '
        . 'Der Witz kommt aus bekannten Eigenheiten des Volkes: Menschen und ihre Ämter und Formulare, Zwerge und Bier und Bärte, Nachtelfen und ihr '
        . 'jahrtausendelanger Schlaf und Elune, Gnome und ihre explodierenden Erfindungen, ' . (isset(sw_hk_voelker()['draenei']) ? 'Draenei und ihr abgestürztes Schiff, ' : '') . 'Orcs und ihre Ehre und '
        . 'ihr Temperament, Untote und lose Knochen, Tauren und die Erdmutter, Trolle und Voodoo und ihre Gelassenheit' . (isset(sw_hk_voelker()['blutelfen']) ? ', Blutelfen und ihre Eitelkeit' : '') . '. '
        . 'Höchstens drei Völker bekommen zusätzlich einen Bezug zu den Ereignissen des Tages – nur wenn er sich natürlich einfügt '
        . '(z. B. ein laufendes Fest, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'eine Belagerung der eigenen Hauptstadt, ' : '') . 'ein gefürchteter Gegner) und nur mit Namen exakt aus den Fakten. '
        . 'Strenge Regeln: keine Ziffern, keine Zahlen, keine Preise, keine Statistiken. Jede Vorhersage ist für sich verständlich und stimmig – '
        . 'kein Wortsalat, keine Namen ohne Zusammenhang, nichts erfinden, was wie eine Tatsache klingt. Beginne nie mit dem Namen des Volkes. '
        . 'Jede Vorhersage anders gebaut. Keine Erwähnung von Bots, Servern, Spielern als Menschen oder Technik. '
        . 'So klingt es gut: „Jemand bittet dich heute um einen kleinen Gefallen, der größer wird, als er klingt. Sag zu – aber erst nach dem Frühstück.“ '
        . '„Ein alter Bekannter erkennt dich heute nicht wieder, und das liegt an dir. Sag einfach, du hättest abgenommen.“ '
        . 'Diese Beispiele nur als Ton – nie wörtlich übernehmen. Jeder Satz muss ein klares, nachvollziehbares Bild sein, das ein Leser sofort versteht; '
        . 'nur Dinge, die es in Azeroth gibt (kein Kaffee, keine Technik unserer Welt). Antworte nur mit JSON.';
    $schema = [];
    foreach (array_keys(sw_hk_voelker()) as $slug) $schema[] = '"' . $slug . '": {"text": "…", "sterne": 1-5, "gluecksbringer": "…"}';
    $user = "Fakten des Tages:\n" . wp_json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Antworte mit JSON {"voelker": {' . implode(', ', $schema) . '}}. '
        . '"sterne" = wie gut der Tag wird (ganze Zahl 1 bis 5; abwechslungsreich, mindestens ein Volk mit 1 oder 2 und eines mit 5). '
        . '"gluecksbringer" = ein Gegenstand aus Azeroth, zwei bis vier Wörter, passend zum Volk oder zur Vorhersage, ohne Zahl.';
    $model = function_exists('sw_z_env') ? sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash') : (getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash');
    $j = sw_z_openrouter(['model' => $model, 'temperature' => 0.75, 'max_tokens' => 2000, 'reasoning' => ['enabled' => false],
        'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]], 75);
    if (is_wp_error($j)) return new WP_Error('sw_hk_ki', $j->get_error_message());
    $txt = trim((string) preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $out = json_decode($txt, true);
    if (!is_array($out)) return new WP_Error('sw_hk_ki', 'Antwort war kein JSON: ' . mb_substr($txt, 0, 200));
    return ['data' => $out, 'kosten' => (float) ($j['usage']['cost'] ?? 0), 'modell' => $model];
}

/** Eine Vorhersage aus der KI-Antwort prüfen: [Text, Sterne, Glücksbringer] oder null (dann Ersatz). */
function sw_hk_take($e, string $name, array $names): ?array {
    if (!is_array($e)) return null;
    $t = trim((string) preg_replace('/\s+/u', ' ', (string) ($e['text'] ?? '')));
    $t = (string) preg_replace('/^' . preg_quote($name, '/') . '\s*[:–—-]\s*/u', '', $t);
    $b = trim((string) ($e['gluecksbringer'] ?? ''), " \t\n.\"„“”'");
    $st = (int) ($e['sterne'] ?? 0);
    if ($t === '' || preg_match('/\d/u', $t . $b) || mb_strlen($t) > 280 || $st < 1 || $st > 5) return null;
    // Enthält die Zeile ein Wort, das auch ein Spielername ist (z. B. „Test“), lieber verwerfen als „ein Abenteurer“ mitten in den Satz setzen
    if (sw_hk_scrub($t, $names) !== $t || ($b !== '' && sw_hk_scrub($b, $names) !== $b)) return null;
    return [$t, $st, $b !== '' ? mb_strimwidth($b, 0, 48, '…') : ''];
}

/** Erzeugt das Horoskop einer Ausgabe (einmal; $force = neu) und speichert es in Post-Meta. */
function sw_hk_generate(int $postId, bool $force = false) {
    if (!sw_hk_is_issue($postId)) return new WP_Error('sw_hk_post', 'Keine Ausgabe des Azeroth-Kurier: ' . $postId);
    $have = get_post_meta($postId, SW_HK_META, true);
    if (!$force && is_array($have) && !empty($have['voelker'])) return $have;
    $tries = (int) get_post_meta($postId, '_sw_hk_versuche', true);
    if (!$force && $tries >= SW_HK_MAX_TRIES) return new WP_Error('sw_hk_genug', 'Schon ' . $tries . ' Versuche für diese Ausgabe.');
    update_post_meta($postId, '_sw_hk_versuche', $tries + 1);

    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    $names = sw_hk_player_names($db ?: null);
    $facts = sw_hk_facts($postId, $db ?: null);
    if ($db) mysqli_close($db);
    foreach ($facts as $k => $v) {
        if ($k !== 'voelker') $facts[$k] = sw_hk_scrub_deep($v, $names);
    }
    // Bis zu zwei Anläufe; was danach noch unbrauchbar ist (Zahlen, leer), ersetzt die Reserve
    $best = null; $kosten = 0.0; $modell = ''; $err = null;
    for ($try = 0; $try < 2; $try++) {
        $r = sw_hk_llm($facts);
        if (is_wp_error($r)) { $err = $r; continue; }
        $kosten += $r['kosten']; $modell = $r['modell'];
        $v = is_array($r['data']['voelker'] ?? null) ? $r['data']['voelker'] : $r['data'];
        $got = []; $bad = 0;
        foreach (sw_hk_voelker() as $slug => [, $name]) {
            $x = sw_hk_take($v[$slug] ?? null, $name, $names);
            if ($x) $got[$slug] = $x; else $bad++;
        }
        if (!$best || $bad < $best[1]) $best = [$got, $bad];
        if ($bad === 0) break;
    }
    if (!$best) return $err ?: new WP_Error('sw_hk_ki', 'Keine Antwort.');
    [$got, $bad] = $best;
    if ($bad > 3) return new WP_Error('sw_hk_ki', 'Antwort unbrauchbar (' . $bad . ' Völker ohne brauchbare Vorhersage).');
    $voelker = [];
    foreach (sw_hk_voelker() as $slug => $_) {
        [$t, $st, $b] = $got[$slug] ?? SW_HK_RESERVE[$slug];
        $voelker[$slug] = ['text' => $t, 'sterne' => $st, 'gluecksbringer' => $b];
    }
    $data = ['voelker' => $voelker, 'zeit' => time(), 'modell' => $modell, 'kosten' => $kosten, 'ersatz' => $bad];
    update_post_meta($postId, SW_HK_META, wp_slash($data));
    return $data;
}

// ---------------------------------------------------------------- Zeitplan: nach der Ausgabe, nie beim Seitenaufruf
add_action('sw_zeitung_nach_erstellen', function ($postId) {
    try {
        $postId = (int) $postId;
        if ($postId > 0 && get_post_status($postId) === 'publish' && !wp_next_scheduled('sw_hk_erzeugen', [$postId])) {
            wp_schedule_single_event(time() + 60, 'sw_hk_erzeugen', [$postId]);
        }
    } catch (Throwable $e) {
        error_log('[horoskop] planen: ' . $e->getMessage());
    }
}, 10, 1);

add_action('sw_hk_erzeugen', function ($postId) {
    try {
        $postId = (int) $postId;
        if (time() - (int) get_post_time('U', true, $postId) > 2 * DAY_IN_SECONDS) return; // alte Ausgaben nicht nachträglich
        $r = sw_hk_generate($postId);
        if (is_wp_error($r)) {
            error_log('[horoskop] Ausgabe ' . $postId . ': ' . $r->get_error_message());
            if ($r->get_error_code() === 'sw_hk_ki' && (int) get_post_meta($postId, '_sw_hk_versuche', true) < SW_HK_MAX_TRIES) {
                wp_schedule_single_event(time() + 30 * MINUTE_IN_SECONDS, 'sw_hk_erzeugen', [$postId]);
            }
        }
    } catch (Throwable $e) {
        error_log('[horoskop] erzeugen: ' . $e->getMessage());
    }
});

// ---------------------------------------------------------------- WP-CLI (gemeinsam mit interview.php)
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
        if ($nur !== '' && $nur !== 'horoskop') return;
        try {
            $r = sw_hk_generate((int) $postId, (bool) $force);
        } catch (Throwable $e) {
            $r = new WP_Error('sw_hk_fehler', $e->getMessage());
        }
        if (is_wp_error($r)) { WP_CLI::warning('Horoskop: ' . $r->get_error_message()); return; }
        foreach ($r['voelker'] as $slug => $e) WP_CLI::log('  ' . SW_HK_VOELKER[$slug][1] . ' (' . str_repeat('*', (int) $e['sterne']) . '): ' . $e['text'] . ' | Glücksbringer: ' . $e['gluecksbringer']);
        WP_CLI::success('Horoskop gespeichert' . (!empty($r['kosten']) ? sprintf(' (%.4f $)', $r['kosten']) : '') . '.');
    }, 10, 3);
}

// ---------------------------------------------------------------- Anzeige in der Ausgabe
function sw_hk_html(int $postId, array $d): string {
    $zam = fn(string $n) => home_url('/zam/images/wow/icons/large/' . $n . '.jpg');
    $side = function (bool $alliance) use ($postId, $d, $zam) {
        $h = '<div class="sw-hk-side ' . ($alliance ? 'is-allianz' : 'is-horde') . '">'
            . '<p class="sw-hk-faction"><img src="' . esc_url($zam($alliance ? 'inv_bannerpvp_02' : 'inv_bannerpvp_01')) . '" alt="" width="26" height="26" loading="lazy">'
            . ($alliance ? 'Allianz' : 'Horde') . '</p>';
        foreach (SW_HK_VOELKER as $slug => [, $name, , $a]) {
            if ($a !== $alliance) continue;
            $e = $d['voelker'][$slug] ?? null;
            if (!is_array($e) || empty($e['text'])) continue;
            $st = max(1, min(5, (int) ($e['sterne'] ?? 3)));
            $h .= '<article class="sw-hk-entry">'
                . '<img class="sw-hk-ico" src="' . esc_url(sw_hk_icon($slug, $postId)) . '" alt="" width="48" height="48" loading="lazy" decoding="async">'
                . '<div class="sw-hk-body"><div class="sw-hk-headrow"><p class="sw-hk-head"><strong>' . esc_html($name) . '</strong> '
                . '<span class="sw-hk-sign">im Zeichen ' . esc_html(SW_HK_ZEICHEN[$slug]) . '</span></p>'
                // Sterne außerhalb von <p>, damit „Zeitung zum Hören“ sie nicht als Zeichen vorliest
                . '<div class="sw-hk-stars" role="img" aria-label="' . $st . ' von 5 Sternen">' . str_repeat('★', $st)
                . '<span class="is-off">' . str_repeat('★', 5 - $st) . '</span></div></div>'
                . '<p class="sw-hk-text">' . esc_html($e['text']) . '</p>'
                . (!empty($e['gluecksbringer']) ? '<p class="sw-hk-luck"><span>Glücksbringer:</span> ' . esc_html($e['gluecksbringer']) . '</p>' : '')
                . '</div></article>';
        }
        return $h . '</div>';
    };
    return '<section class="sw-hk" aria-label="Horoskop">'
        . '<header class="sw-hk-top"><img class="sw-hk-orb" src="' . esc_url($zam('inv_misc_orb_01')) . '" alt="" width="52" height="52" loading="lazy">'
        . '<div><p class="sw-z-rubrik">Horoskop</p><h3 class="sw-hk-title">Die Sterne über Azeroth</h3>'
        . '<p class="sw-hk-by">gedeutet von Madame Ysolde, Sterndeuterin aus Goldhain – wie immer ohne Gewähr</p></div></header>'
        . '<div class="sw-hk-cols">' . $side(true) . $side(false) . '</div></section>';
}

/** Kasten vor dem ersten gefundenen Anker einsetzen (innerhalb des Zeitungspapiers). */
function sw_hk_insert(string $c, string $html, array $anchors): string {
    foreach ($anchors as $a) {
        $pos = strpos($c, $a);
        if ($pos !== false) return substr_replace($c, $html, $pos, 0);
    }
    return $c . '<div class="sw-z">' . $html . '</div>';
}

function sw_hk_visible_here(): int {
    if (!function_exists('sw_sw_on') || !sw_sw_on('horoskop') || !is_singular('post')) return 0;
    $id = (int) get_queried_object_id();
    return sw_hk_is_issue($id) ? $id : 0;
}

add_filter('the_content', function ($c) {
    try {
        if (!in_the_loop() || !is_main_query()) return $c;
        $id = sw_hk_visible_here();
        if (!$id || (int) get_the_ID() !== $id) return $c;
        $d = get_post_meta($id, SW_HK_META, true);
        if (!is_array($d) || empty($d['voelker'])) return $c; // altes Format (nur Zeilen) wird nicht mehr gezeigt
        return sw_hk_insert($c, sw_hk_html($id, $d), ['<footer class="sw-z-foot"']);
    } catch (Throwable $e) {
        error_log('[horoskop] anzeigen: ' . $e->getMessage());
        return $c;
    }
}, 15);

add_action('wp_enqueue_scripts', function () {
    $id = sw_hk_visible_here();
    if ($id && !empty(get_post_meta($id, SW_HK_META, true)['voelker'])) wp_enqueue_style('sw-kurier-rubriken', sw_sw_asset('kurier-rubriken.css'), [], null);
});

// Vorschau nicht in Zwischenspeicher geraten lassen
add_action('template_redirect', function () {
    if (function_exists('sw_sw_state') && sw_sw_state('horoskop') === 'vorschau' && sw_hk_visible_here()) nocache_headers();
});
