<?php
/*
 * Plugin Name: Silberwacht – Der Azeroth-Build
 * Description: Boulevardblatt des Dampfdruckkartells, Montag bis Samstag um CMS_NEWS_HOUR (6 Uhr), eine Seite, dicht gesetzt.
 *              Reißerisch, aber mit echten Fakten der letzten 24 Stunden (Schnappschüsse aus sw-sonntag.php), Warenkorb mit
 *              täglicher Teuerung, Börse, Kriegsticker, Goblin-Tipp mit Kupferstich-Karte, darunter Gegner des Tages (Hintergrund aus dem Almanach),
 *              „Gewusst wie!“ (ein Artikel der Wissensdatenbank) und „Neu in Azeroth“ (neue echte Spieler, abschaltbar) und Anzeigen: Spieler-Kleinanzeigen
 *              (features/inserate.php) → echte Auktionshaus-Waren → Hausanzeigen. Ein Bild pro Tag (Gemini 3.1 Flash, ~6,7 ct).
 *              Kosten laufen ins Zeitungsbudget (sw_so_kosten, Grenze CMS_NEWS_BUDGET).
 *              Themenmischung (seit 2026-11-25): neben dem Kampf-Feed auch Buntes aus Handel, Geldbeutel, Gilden und Bekanntschaften
 *              (sw_build_buntes); Aufmacher, zweite und dritte Geschichte kommen aus verschiedenen Themen, der Aufmacher wechselt
 *              von Tag zu Tag das Thema (sw_build_mischen, Test: php dienste/cms/tests/build-mischen-test.php).
 * WP-CLI: wp sw-build erstellen [--entwurf] [--ohne-bilder] | neu_setzen <id> | korb
 */
defined('ABSPATH') || exit;

const SW_BUILD_STICH = ' Style: dramatic 19th-century tabloid newspaper engraving (copper/wood engraving): black engraved lines, hatching and cross-hatching on white paper, tones only from line density; natural proportions, not a cartoon, not a painting. One or two thin watercolour hand-tint accents (blood-red, fire or magic). No text, no letters, no frame. IMPORTANT: absolutely no writing anywhere – no signs, no labels, no inscriptions, no readable book pages or papers (SW-573).';

// ---------------------------------------------------------------- Zeitplan
add_action('init', function () {
    if (!wp_next_scheduled('sw_build_taeglich')) {
        $t = new DateTime('today ' . (int) sw_so_env('CMS_NEWS_HOUR', '6') . ':00', wp_timezone());
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sw_build_taeglich');
    }
});
// „letzte“ erst nach Erfolg setzen (seit 2026-11-20): Fällt die KI aus, gibt es nach 30 min einen neuen Versuch, höchstens 3 am Tag.
// Eine kurze Sperre verhindert, dass zwei Läufe gleichzeitig eine Ausgabe schreiben.
add_action('sw_build_taeglich', 'sw_build_lauf');
add_action('sw_build_nochmal', 'sw_build_lauf');
function sw_build_lauf() {
    if (wp_date('N') === '7' || get_option('sw_build_aus')) return; // sonntags erscheint der Kurier
    $heute = wp_date('Y-m-d');
    if (get_option('sw_build_letzte') === $heute) return;
    if (!sw_sperre('build', 20 * MINUTE_IN_SECONDS)) return;   // SW-672: atomar (Redis), sonst Transient
    try {
        $r = sw_build_erstellen([]);
    } finally {
        sw_sperre_frei('build');
    }
    if (!is_wp_error($r)) { update_option('sw_build_letzte', $heute, false); delete_option('sw_build_versuche'); return; }
    error_log('[sw-build] Ausgabe: ' . $r->get_error_message());
    $v = (array) get_option('sw_build_versuche', []);
    $n = ($v['tag'] ?? '') === $heute ? (int) $v['n'] + 1 : 1;
    update_option('sw_build_versuche', ['tag' => $heute, 'n' => $n], false);
    if ($n < 3 && !wp_next_scheduled('sw_build_nochmal')) wp_schedule_single_event(time() + 30 * MINUTE_IN_SECONDS, 'sw_build_nochmal');
}

// ---------------------------------------------------------------- Warenkorb: feste 12 Waren, täglicher Median-Stückpreis
function sw_build_korb($db, array $n): array {
    $waren = (array) get_option('sw_build_korb_waren', []);
    if (count($waren) < 8) {
        $waren = array_map('intval', array_column(sw_lm_rows($db, "SELECT t.entry FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
            JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry WHERE ah.buyoutprice > 0 AND t.class IN (0, 7) AND t.ItemLevel <= 60 AND t.entry < 22000
            GROUP BY t.entry ORDER BY COUNT(*) DESC LIMIT 12"), 'entry'));
        update_option('sw_build_korb_waren', $waren, false);
    }
    if (!$waren) return [];
    $rows = sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, ah.buyoutprice / GREATEST(ii.count, 1) AS p
        FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE ah.buyoutprice > 0 AND t.entry IN (" . implode(',', $waren) . ")");
    $preise = []; $namen = [];
    foreach ($rows as $r) { $preise[(int) $r['entry']][] = (float) $r['p']; $namen[(int) $r['entry']] = (string) $r['name']; }
    $korb = [];
    foreach ($preise as $e => $ps) { sort($ps); $korb[$e] = ['name' => $namen[$e], 'kupfer' => (int) round($ps[intdiv(count($ps), 2)])]; }
    if (count($korb) < 6 && empty($GLOBALS['sw_build_korb_neu'])) {   // die festen Waren sind kaum noch im Haus (24.11.: 3 von 12) – einmal neu wählen; der Index vergleicht ohnehin nur gemeinsame Waren
        delete_option('sw_build_korb_waren');
        $GLOBALS['sw_build_korb_neu'] = true;
        try { return sw_build_korb($db, $n); } finally { unset($GLOBALS['sw_build_korb_neu']); }
    }
    uasort($korb, fn($a, $b) => $b['kupfer'] <=> $a['kupfer']);
    // Tagesstand speichern und mit gestern vergleichen (nur Waren, die an beiden Tagen da waren)
    $verlauf = (array) get_option('sw_build_korb_verlauf', []);
    $heute = wp_date('Y-m-d');
    $verlauf[$heute] = array_map(fn($k) => $k['kupfer'], $korb);
    ksort($verlauf);
    update_option('sw_build_korb_verlauf', array_slice($verlauf, -40, null, true), false);
    $gestern = null;
    foreach (array_reverse(array_keys($verlauf)) as $d) if ($d < $heute) { $gestern = $verlauf[$d]; break; }
    $index = null;
    if ($gestern) {
        $a = 0; $b = 0;
        foreach ($korb as $e => $k) if (isset($gestern[$e]) && $gestern[$e] > 0) { $a += $gestern[$e]; $b += $k['kupfer']; }
        if ($a > 0) $index = round(100 * $b / $a, 1);
    }
    return ['waren' => $korb, 'summe' => array_sum(array_column($korb, 'kupfer')), 'index' => $index];
}

function sw_build_boerse($db, array $n): array {
    $angebote = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.auctionhouse")[0]['n'] ?? 0);
    $teuer = sw_lm_rows($db, "SELECT COALESCE(NULLIF(l.Name, ''), t.name) AS name, ah.buyoutprice FROM {$n['char']}.auctionhouse ah
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE t.RequiredLevel <= 60 AND t.entry < 22000 AND t.Quality >= 3 AND ah.buyoutprice < 50000000 ORDER BY ah.buyoutprice DESC LIMIT 2");
    $traenke = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry WHERE t.class = 0 AND t.subclass IN (1, 2)")[0]['n'] ?? 0);
    return ['angebote' => $angebote, 'teuerste' => array_map(fn($r) => ['name' => (string) $r['name'], 'gold' => (int) floor($r['buyoutprice'] / 10000)], $teuer), 'traenke' => $traenke,
        // Börse von Azeroth: Gold-Index, Kurssprünge, Marktreform, Wölfe der Beutebucht (Rothschild/Preismauerer) – features/boerse.php
        'markt' => function_exists('sw_bo_zeitung_fakten') ? sw_bo_zeitung_fakten() : []];
}

// ---------------------------------------------------------------- Redaktion (ein Aufruf: Fizzwick Kupferzahn und seine Leute)
function sw_build_texte(array $tag, array $sel, array $waren, array $korb, array $boerse, ?array $kopfgeld, array $rub = []) {
    $sys = sw_z_regeln() . ' ABWEICHEND: Du schreibst NICHT für den Kurier, sondern für den „Azeroth-Build“, das Boulevardblatt des Dampfdruckkartells aus Beutebucht '
        . '(Goblins, geizig, laut, geschäftstüchtig; Motto „Zeit ist Geld, Freund!“). Ton: reißerisch, populistisch, Ausrufezeichen, rhetorische Fragen, GROSSBUCHSTABEN für ein Wort pro Absatz, '
        . 'kurze Sätze, Werbung für Waren des Kartells – aber die FAKTEN bleiben echt und vollständig ungeschönt: keine erfundenen Zahlen, Namen, Orte oder Zitate. '
        . 'Nur Erwähnenswertes: keine Uhrzeiten, keine Opferlisten (höchstens ein Name als Beispiel), keine Titel- oder Erfolgsnamen. Neutral zwischen Allianz und Horde – das Kartell verkauft an beide. '
        . 'Chefredakteur ist der Goblin Fizzwick Kupferzahn. Antworte nur mit JSON.';
    $f = [
        'aufmacher' => $sel['erste'], 'zweite_geschichte' => $sel['zweite'], 'dritte_geschichte' => $sel['dritte'], 'weitere_fuer_klatsch' => $sel['weitere'],
        'belagerungen_heute' => $tag['belagerungen'] ?? [], 'schlachtfelder_heute' => $tag['schlachtfelder'] ?? [],
        'auktionshaus' => ['angebote' => $boerse['angebote'], 'teuerste' => $boerse['teuerste'], 'heiltraenke_im_angebot' => $boerse['traenke']],
        'boerse_und_woelfe' => $boerse['markt'] ?? [],
        'warenkorb' => ['summe' => sw_so_geld((int) ($korb['summe'] ?? 0)), 'gestern_100_gold_heute' => $korb['index'] ?? null, 'waren_im_korb' => count((array) ($korb['waren'] ?? [])),
            'bedeutung' => ($korb['index'] ?? null) === null ? 'erster Tag, noch kein Vergleich'
                : ($korb['index'] < 100 ? 'Waren ' . number_format_i18n(100 - $korb['index'], 1) . ' % BILLIGER als gestern – Gold ist heute MEHR wert, gut für Käufer'
                : ($korb['index'] > 100 ? 'Waren ' . number_format_i18n($korb['index'] - 100, 1) . ' % TEURER als gestern – Gold ist heute weniger wert' : 'Preise unverändert'))],
        'waren_fuer_anzeigen' => array_map(fn($w) => ['ware' => $w['name'], 'angebote' => $w['n'], 'ab' => $w['ab']], $waren),
        'rohstoff_tipp' => $tag['rohstoff'] ?? [],
        'schlachtfelder_ergebnisse' => $tag['schlachten'] ?? [], 'arena' => $tag['arena'] ?? [],
    ];
    // Rubriken unter der Karte (nur was es heute gibt)
    $mehr = '';
    if (!empty($rub['gegner']['hintergrund'])) {
        $f['gegner_des_tages'] = ['name' => $rub['gegner']['name'], 'stufe' => $rub['gegner']['stufe'], 'hintergrund' => $rub['gegner']['hintergrund']];
        $mehr .= '"gegner_tag":"20–35 Wörter: Wer ist das Biest? Nur aus gegner_des_tages.hintergrund, nichts dazuerfinden, reißerisch, ohne Opferzahl, nur echte deutsche Wörter",';
    }
    if (!empty($rub['tipp'])) {
        $f['wissensartikel'] = ['titel' => $rub['tipp']['titel'], 'text' => $rub['tipp']['text']];
        $mehr .= '"gewusst_wie":{"kicker":"3–7 Wörter, normale Groß- und Kleinschreibung","text":"45–60 Wörter: der nützlichste Tipp aus wissensartikel im Goblin-Ton – Befehle (mit Punkt, z. B. .sell grey), Zahlen und Namen exakt wie im Artikel, nichts erfinden, nichts weglassen, was man zum Benutzen braucht"},';
    }
    if (!empty($rub['neulinge'])) {
        $f['neulinge'] = array_map(fn($x) => ['name' => $x['name'], 'volk' => $x['volk'], 'klasse' => $x['klasse'], 'stufe' => $x['stufe'], 'gebiet' => $x['gebiet']], $rub['neulinge']);
        $mehr .= '"neulinge":[für JEDEN Eintrag aus neulinge genau einer: {"name":"exakt","text":"12–20 Wörter freundlich-frecher Willkommensgruß des Kartells, nur mit Volk, Klasse, Stufe und Gebiet aus den Fakten; keine Zauber, Gegenstände, Angebote oder Eigenschaften erfinden, nichts über Spielweise oder Person"}],';
    }
    if (!empty($rub['feste'])) {   // SW-632: laufende und kommende Feste – Stoff für Deck, Klatsch und Werbesprüche
        $f['feste_und_turniere'] = $rub['feste'] + ['hinweis' => 'Laufende und bald beginnende Feste und Turniere. Dürfen in Deck, Klatsch und Werbesprüchen vorkommen '
            . '(das Kartell verkauft Festwaren); Namen und Tage exakt wie hier, nichts über Ablauf oder Belohnungen erfinden.'];
    }
    // Bunte Themen (seit 2026-11-25): Die Auswahl steht fest – die Redaktion darf nicht doch wieder die Belagerung nach vorn schreiben.
    $user = "Schreibe die heutige Ausgabe. Die Themen sind bunt gemischt, nicht jede Geschichte ist ein Kampf: Schlagzeile, Zweitzeile und Aufmacher handeln von „aufmacher“, "
        . "„zweite“ von „zweite_geschichte“, „krimi“ von „dritte_geschichte“ – auch wenn es heute Belagerungen oder Arenakämpfe gab. Geld-, Gilden-, Freundschafts- und Alltagsgeschichten "
        . "genauso reißerisch aufziehen (Skandal, Neid, Sensation, Empörung), aber keinen Kampf, kein Blut und keinen Gegner hineindichten. Fakten der letzten 24 Stunden:\n"
        . sw_z_fakten_json(sw_so_bereinigen($f)) . "\n\nAntworte mit JSON:\n"
        . '{"aufmacher":{"schlagzeile":"2–3 Wörter mit Ausrufezeichen NUR zur Geschichte aus „aufmacher“ (nie zu einer anderen), z. B. „Harpyien-Horror!“, „Schulden-Schock!“ oder „Kaufrausch-Wahnsinn!“ – Verben und Adjektive klein, „erste“ oder „erstmals“ nur mit Beleg in den Fakten","zweitzeile":"3–6 Wörter, rote Zweitzeile mit der wichtigsten Zahl aus „aufmacher“",'
        . '"deck":"eine reißerische Zeile, 14–22 Wörter: zuerst der Aufmacher, danach darf sie die zweite Geschichte anreißen oder ein Kartell-Produkt bewerben",'
        . '"kicker":"2–4 Wörter","text1":"40–55 Wörter, Beginn der Geschichte","text2":"55–75 Wörter, Fortsetzung: Folgen, Empörung, Rat des Kartells","bild":"auf ENGLISCH: eine dramatische Szene zum Aufmacher – Ort und Geschehen; bei Geld-, Handels-, Gilden- oder Alltagsgeschichten eine passende Szene (Auktionshaus, Geldverleiher, Gildenhalle, Gasthaus) statt einer Schlacht; einen Gegner nur zeigen, wenn Volk oder Kreaturart in den Fakten steht","bildunterschrift":"8–16 Wörter"},'
        . '"zweite":{"kicker":"3–6 Wörter","text":"30–45 Wörter"},'
        . '"krimi":{"kicker":"3–7 Wörter","text":"35–50 Wörter zur dritten Geschichte"},'
        . '"klatsch":["vier Klatschzeilen aus weitere_fuer_klatsch, je 8–14 Wörter, mit Frage oder Ausruf, jede zu einem anderen Thema; höchstens ZWEI Zeilen über Kämpfe (Gegner, Erzfeinde, Arena, Schlachtfeld – Teamnamen exakt), die übrigen über Geld, Gilden, Freundschaften und Leute, soweit weitere_fuer_klatsch das hergibt"],'
        . '"boerse":"25–35 Wörter populistischer Kommentar zum Auktionshaus und zur Börse (Gold-Index, Kurssprünge, ggf. Marktreform aus boerse_und_woelfe); der Gold-Index ist ein PREISindex: fällt er, werden Waren billiger und Gold ist MEHR wert, steigt er, wird alles teurer – nie umgekehrt",' . $mehr
        . '"woelfe":"30–45 Wörter Börsentratsch über die Wölfe der Beutebucht: Haus Rothschild gegen Haus Preismauerer, wer horten, wer abgesahnt hat – nur mit Namen, Waren und Beträgen aus boerse_und_woelfe.woelfe_der_beutebucht; gibt es dort keine Geschäfte, über das Wettrennen der Familienvermögen","warenkorb":"18–28 Wörter Kommentar zur Teuerung – Richtung genau wie warenkorb.bedeutung, nie umgekehrt",'
        . '"goblin_tipp":{"kicker":"4–8 Wörter","text":"28–40 Wörter zum Rohstoff: wo, was es bringt"},'
        . '"anzeigen":[für JEDE Ware aus waren_fuer_anzeigen genau ein Eintrag: {"ware":"exakter Name","titel":"2–4 Wörter Werbezeile, normale Groß- und Kleinschreibung","spruch":"8–14 Wörter, darf zur Schlagzeile passen"}]}';
    $b = sw_z_anfrage($sys, $user, 0.9, 5000);   // mit den Rubriken unter der Karte reichten 3200 nicht mehr
    $b['model'] = sw_so_env('CMS_BUILD_TEXT_MODEL', 'deepseek/deepseek-v4-pro');
    // Schlagzeile, Zweitzeile und Deck stehen seit 2026-11-25 im Aufmacher-Objekt, damit sie zur Aufmacher-Geschichte gehören und nicht
    // zur lautesten anderen (im Probelauf rutschte sonst das Massaker der zweiten Geschichte in die Zweitzeile). Der Satz liest sie oben.
    $hoch = function ($r) {
        if (!is_array($r) || !is_array($r['aufmacher'] ?? null)) return $r;
        foreach (['schlagzeile', 'zweitzeile', 'deck'] as $k) if (empty($r[$k]) && !empty($r['aufmacher'][$k])) $r[$k] = $r['aufmacher'][$k];
        return $r;
    };
    $roh = sw_z_openrouter($b, 180);
    $r = $hoch(sw_z_json($roh));
    if (is_wp_error($r) || empty($r['schlagzeile'])) {   // einmal neu; die kaputte Antwort fürs Nachsehen ablegen (wp sw-build …)
        if (defined('WP_CLI') && WP_CLI && !is_wp_error($roh)) @file_put_contents(sys_get_temp_dir() . '/sw-build-roh.txt', (string) ($roh['choices'][0]['message']['content'] ?? ''));
        $r = $hoch(sw_z_json(sw_z_openrouter($b, 180)));
    }
    return $r;
}

// ---------------------------------------------------------------- Ausgabe
function sw_build_erstellen(array $o = []) {
    if (!function_exists('sw_so_schnappschuss')) return new WP_Error('sw_build', 'sw-sonntag.php fehlt.');
    $GLOBALS['sw_so_lauf'] = true;
    $vorher = (float) (((array) get_option('sw_so_kosten', []))[wp_date('Y-m')] ?? 0);
    try { $r = sw_build_erstellen_innen($o); } finally { $GLOBALS['sw_so_lauf'] = false; }
    $kosten = round((float) (((array) get_option('sw_so_kosten', []))[wp_date('Y-m')] ?? 0) - $vorher, 4);
    if (!is_wp_error($r)) update_post_meta($r, 'sw_zeitung_kosten', $kosten);
    sw_so_log($o, 'Kosten dieser Ausgabe: ' . $kosten . ' $');
    return $r;
}

function sw_build_erstellen_innen(array $o) {
    $to = time();
    $GLOBALS['sw_zg_entwurf'] = !empty($o['entwurf']);   // SW-632: Schalter zeitung-gassen auf „beta“ wirkt nur in Entwürfen
    sw_so_log($o, sw_so_schnappschuss($to)['text']);
    $w = sw_so_woche($to, DAY_IN_SECONDS);
    if (!$w['tage']) return new WP_Error('sw_build_leer', 'Keine Tagesdaten.');
    // Buntes aus Handel, Geldbeutel, Gilden und Bekanntschaften – als Geschichten neben dem Kampf-Feed (seit 2026-11-25)
    $bunt = [];
    if ($dbb = sw_lm_connect()) {
        try { $bunt = sw_build_buntes($dbb, sw_lm_db_names(), $to - DAY_IN_SECONDS, $to); } catch (Throwable $ex) { error_log('[sw-build] Buntes: ' . $ex->getMessage()); }
        mysqli_close($dbb);
    }
    foreach ($bunt as $g) $w['geschichten'][$g['key']] = $g;
    sw_so_log($o, 'Buntes: ' . (implode(', ', array_map(fn($g) => $g['art'], $bunt)) ?: '–'));

    // Geschichten: gewichtet, höchstens eine Spieler-Geschichte, nicht derselbe Spieler wie in den letzten 3 Ausgaben
    $hist = (array) get_option('sw_build_spieler_hist', []);
    $ein = false; $alle = []; $proArt = [];
    foreach ($w['geschichten'] as $g) {
        if (str_starts_with((string) $g['key'], 'spieler:')) {
            if ($ein || in_array($g['key'], $hist, true)) continue;
            $ein = true;
            update_option('sw_build_spieler_hist', array_slice(array_merge($hist, [$g['key']]), -3), false);
        }
        $a = (string) $g['art']; $proArt[$a] = ($proArt[$a] ?? 0) + 1;
        if ($proArt[$a] <= 2) $alle[] = sw_so_bereinigen(sw_so_kuerzen($g));
    }
    $erste = $alle[0] ?? [];
    $rest = array_slice($alle, 1);
    $zweite = null;
    foreach ($rest as $g) if ($g['art'] !== ($erste['art'] ?? '') || ($g['ort_'] ?? '') !== ($erste['ort_'] ?? '')) { $zweite = $g; break; }
    $zweite = $zweite ?: ($rest[0] ?? []);
    $rest = array_values(array_filter($rest, fn($g) => $g['key'] !== ($zweite['key'] ?? '')));
    $dritte = null;   // Krimi: am liebsten Kopfgeld/Nemesis/Gegner
    foreach ($rest as $g) if (in_array($g['art'], ['Kopfgeldjäger', 'Nemesis', 'Gegner des Tages', 'David gegen Goliath'], true)) { $dritte = $g; break; }
    $dritte = $dritte ?: ($rest[0] ?? []);
    $weitere = array_slice(array_values(array_filter($rest, fn($g) => $g['key'] !== ($dritte['key'] ?? ''))), 0, 6);
    if (function_exists('sw_rd_auswahl')) {   // Nachrichtenwert statt fester Punkte (sw-redaktion.php); höchstens eine Spieler-Geschichte je Ausgabe
        $aus = sw_rd_auswahl($w, 'sw_build_spieler_hist', 3, empty($o['entwurf']));
        // Mischung statt reiner Rangfolge: drei große Geschichten aus verschiedenen Themen, Klatsch halb friedlich (sw_build_mischen)
        $mix = sw_build_mischen((array) $aus['alle'], sw_build_themen_hist());
        $erste = $mix['erste']; $zweite = $mix['zweite']; $dritte = $mix['dritte']; $weitere = $mix['weitere'];
        sw_so_log($o, 'Mischung: ' . implode(' · ', array_map(fn($g) => $g ? ($g['art'] . ' [' . $g['_thema'] . ', ' . $g['nachrichtenwert'] . ']') : '–', [$erste, $zweite, $dritte]))
            . ' · Klatsch: ' . implode(', ', array_map(fn($g) => $g['art'], $weitere)));
    }
    if (function_exists('sw_ba_geschichte_anreichern')) {   // wer der Gegner ist (Titel aus der Datenbank) – sonst rät die Redaktion
        foreach (['erste', 'zweite', 'dritte'] as $v) if (is_array($$v) && $$v) $$v = sw_ba_geschichte_anreichern($$v);
        $weitere = array_map('sw_ba_geschichte_anreichern', $weitere);
    }

    // Angekündigter Erweiterungswechsel als Aufmacher (erweiterung.php, Schritt „build“, SW-302) – die anderen rücken eine Stelle nach
    $th = get_option('sw_build_thema');
    if (is_array($th) && time() < (int) ($th['bis'] ?? 0) && !empty($th['thema']['titel'])) {
        $tf = (array) ($th['thema']['fakten'] ?? []);
        $kern = $th['thema']['titel'] . ' – ' . ($tf['zeitpunkt'] ?? '') . '. ' . ($tf['was_sich_aendert'] ?? '')
            . (!empty($tf['freigeschaltet']) ? ' Neu: ' . implode(', ', (array) $tf['freigeschaltet']) . '.' : '') . ' ' . ($tf['ablauf'] ?? '');
        $weitere = array_slice(array_values(array_filter(array_merge([$dritte], $weitere))), 0, 6);
        $dritte = $zweite; $zweite = $erste;
        $erste = ['key' => 'wechsel:' . md5($kern), 'art' => 'Großes Ereignis', 'fakten' => ['kern' => trim($kern), 'namen' => []], 'ort_' => ''];
        if (empty($o['entwurf'])) delete_option('sw_build_thema');
        sw_so_log($o, 'Aufmacher: angekündigter Wechsel (' . $th['thema']['titel'] . ')');
    }

    $db = sw_lm_connect();
    if (!$db) return new WP_Error('sw_build_db', 'Spieldatenbank nicht erreichbar.');
    $n = sw_lm_db_names();
    $korb = sw_build_korb($db, $n);
    $boerse = sw_build_boerse($db, $n);
    $waren = sw_so_ah_waren($db, $n, 15);   // 11 feste Plätze + 4 Füller für kurze Spalten (sonst dehnt sich eine Anzeige zu einem leeren Kasten)
    $rub = ['gegner' => sw_build_gegner($db, $n, $w['geschichten'] ?? []), 'tipp' => sw_build_tipp(), 'neulinge' => sw_build_neulinge($db, $n)];
    if (function_exists('sw_zg_rubriken')) $rub += sw_zg_rubriken($to, 1);   // SW-632: Feste und Turniere, Polizeibericht (features/lebensglut.php, Schalter zeitung-gassen)
    mysqli_close($db);
    sw_so_log($o, 'Rubriken: Gegner ' . ($rub['gegner']['name'] ?? '–') . ', Tipp ' . ($rub['tipp']['titel'] ?? '–') . ', Neulinge ' . count($rub['neulinge']));
    $kopfgeld = sw_so_kopfgeld();
    $tag = ['belagerungen' => $w['belagerungen'] ?? [], 'rohstoff' => $w['letzte']['rohstoff'] ?? [], 'schlachtfelder' => [],
        'schlachten' => $w['schlachten'] ?? [], 'arena' => $w['arena'] ?? []];
    foreach ($w['zonen'] as $z => $fr) if (isset(SW_SO_SCHLACHTFELDER[$z])) $tag['schlachtfelder'][SW_SO_SCHLACHTFELDER[$z]] = $fr;

    sw_so_log($o, 'Redaktion …');
    // Die Redaktion bekommt Recherche-Zettel statt Rohfakten (keine Namenslisten, keine Uhrzeiten)
    $zt = function_exists('sw_rd_zettel') ? 'sw_rd_zettel' : fn($g) => $g;
    $t = sw_build_texte($tag, ['erste' => $zt($erste), 'zweite' => $zt($zweite), 'dritte' => $zt($dritte), 'weitere' => array_map($zt, $weitere)], $waren, $korb, $boerse, $kopfgeld, $rub);
    if ((is_wp_error($t) || empty($t['schlagzeile'])) && array_filter($rub)) {   // lieber ohne Rubrik-Texte erscheinen als gar nicht
        sw_so_log($o, 'Texte mit Rubriken fehlgeschlagen – noch einmal ohne.');
        $t = sw_build_texte($tag, ['erste' => $zt($erste), 'zweite' => $zt($zweite), 'dritte' => $zt($dritte), 'weitere' => array_map($zt, $weitere)], $waren, $korb, $boerse, $kopfgeld);
    }
    if (is_wp_error($t) || empty($t['schlagzeile'])) return new WP_Error('sw_build_text', 'Texte fehlgeschlagen: ' . (is_wp_error($t) ? $t->get_error_message() : 'leer'));

    // Karte für den Goblin-Tipp, Aufmacherbild
    $karte = null;
    $rk = (array) ($w['letzte']['rohstoff']['_karte'] ?? []);
    if (!empty($rk['gebiet']) && ($area = sw_so_gebiet_id((string) $rk['gebiet']))) {
        $karte = ['area' => $area, 'gebiet' => (string) $rk['gebiet'], 'ziel' => (string) ($w['letzte']['rohstoff']['rohstoff'] ?? ''),
            'ort' => [(int) $rk['map'], (float) $rk['x'], (float) $rk['y']], 'punkt' => sw_so_kartenpunkt($area, (float) $rk['x'], (float) $rk['y'])];
    }
    $bild = 0;
    $archiv = [];
    $bildTags = ['story:' . ($erste['key'] ?? ''), 'ort:' . ($erste['ort_'] ?? '')];
    $alt = sw_so_archiv_suchen(array_slice($bildTags, 0, 1), ['aufmacher', 'titel']);   // dieselbe Geschichte schon einmal gezeichnet?
    if ($alt) { $bild = $alt; $archiv['bild'] = sw_so_archiv_info($alt); sw_so_log($o, 'Archivbild: ' . $alt); }
    // Zweite Stufe: Symbolbild aus dem Bildvorrat (sw-bildarchiv.php), wenn das Motiv eindeutig passt (Harpyie, Wolf, Belagerung …)
    // oder die Wochengrenze für neue Build-Bilder (CMS_BUILD_NEUE_BILDER_WOCHE, Standard 6) erreicht ist – dann reicht eine lose Übereinstimmung.
    // Standard bis 25.11.: 2. Seit der Themenmischung zu wenig – für Kaufrausch, Schulden oder Gilden liegt nichts im Vorrat (nur Kampfmotive),
    // die Ausgabe erschiene ohne Bild. 6 = jeder Werktag darf ein neues Bild bekommen (~3,4 ct); der Budgetwächter (sw_so_budget_rest) gilt weiter.
    $baTags = function_exists('sw_ba_tags_fuer_geschichte') ? sw_ba_tags_fuer_geschichte($erste) : [];
    $neueBilder = array_filter((array) get_option('sw_build_neue_bilder', []), fn($ts) => (int) $ts > $to - 7 * DAY_IN_SECONDS);
    $grenze = count($neueBilder) >= (int) sw_so_env('CMS_BUILD_NEUE_BILDER_WOCHE', '6');
    if (!$bild && $baTags) {
        $sym = sw_ba_suchen($baTags, ['quelle' => ['vorrat'], 'min' => $grenze ? 3 : 6]);
        if ($sym) { $bild = (int) $sym['id']; $archiv['bild'] = ['seit' => 0, 'text' => '', 'symbol' => true]; sw_so_log($o, 'Symbolbild aus dem Vorrat: ' . $bild . ' (' . $sym['punkte'] . ' Punkte)'); }
    }
    if (!$bild && $grenze) sw_so_log($o, 'Wochengrenze für neue Bilder erreicht – ohne Bild.');
    if (empty($o['ohne_bilder'])) {
        $auf = [];
        $rest = sw_so_budget_rest();
        if (!$bild && !$grenze && !empty($t['aufmacher']['bild']) && $rest >= 0.04) {
            // Flash-Lite: halber Bildpreis (OpenRouter image_output 0,00003 statt 0,00006 $; gemessen 3,4 ct), Qualität für den Build ausreichend
            // SW-570: Figuren mit echtem Aussehen (Volk, Geschlecht, Ausrüstung, ggf. Porträt als Vorlage), Untote nicht als Skelett
            $fig = function_exists('sw_z_figuren') ? sw_z_figuren($erste) : [];
            $prompt = 'Front-page picture for a sensational fantasy tabloid in World of Warcraft: ' . $t['aufmacher']['bild'] . '.'
                . (function_exists('sw_z_bild_figuren') ? sw_z_bild_figuren((string) $t['aufmacher']['bild'], $fig) : '') . SW_BUILD_STICH;
            $auf['bild'] = [sw_so_env('CMS_BUILD_IMAGE_MODEL', 'google/gemini-3.1-flash-lite-image'), '3:2',
                function_exists('sw_z_bild_inhalt') ? sw_z_bild_inhalt($prompt, $fig) : [['type' => 'text', 'text' => $prompt]]];
            sw_so_log($o, 'Bildauftrag: ' . $prompt);
            $rest -= 0.07;
        }
        if ($karte && !sw_so_karte_id($karte['area']) && $rest >= 0.07 && ($a = sw_so_karte_auftrag($karte['area']))) $auf['karte:' . $karte['area']] = $a;
        if ($auf) {
            sw_so_log($o, 'Bilder (' . count($auf) . ') …');
            foreach (sw_so_bilder($auf) as $k => $img) {
                if (is_wp_error($img)) { sw_so_log($o, "Bild $k: " . $img->get_error_message()); continue; }
                if (str_starts_with($k, 'karte:')) {
                    $area = (int) substr($k, 6);
                    $id = sw_so_bild_speichern($img, 'Kupferstich-Karte ' . (sw_so_zonenkarten()[$area]['name'] ?? $area), 1100);
                    if (!is_wp_error($id)) { $kk = (array) get_option('sw_so_karten', []); $kk[$area] = $id; update_option('sw_so_karten', $kk, false); }
                } else {
                    $id = sw_so_bild_speichern($img, 'Azeroth-Build ' . wp_date('Y-m-d', $to), 1000);
                    if (!is_wp_error($id)) {
                        $bild = (int) $id;
                        sw_so_archiv_ablegen($bild, 'aufmacher', $bildTags, trim((string) ($t['aufmacher']['bildunterschrift'] ?? '')));
                        if (function_exists('sw_ba_registrieren')) sw_ba_registrieren($bild, $baTags, 'build', (string) ($t['aufmacher']['bild'] ?? ''));
                        if (empty($o['entwurf'])) update_option('sw_build_neue_bilder', array_values(array_merge($neueBilder, [$to])), false);
                    }
                }
            }
        } elseif (!$bild && !empty($t['aufmacher']['bild'])) sw_so_log($o, 'Budget erreicht – ohne Bild.');
    }
    if ($karte) $karte['bild'] = sw_so_karte_id($karte['area']);

    $nr = 1 + count(get_posts(['category_name' => SW_Z_CAT, 'numberposts' => -1, 'post_status' => 'publish', 'fields' => 'ids', 'meta_key' => 'sw_build', 'meta_value' => '1']));
    $d = ['to' => $to, 'nr' => $nr, 't' => $t, 'bild' => $bild, 'archiv' => $archiv, 'rueckblick' => function_exists('sw_ba_rueckblick') ? sw_ba_rueckblick($to, [30, 7]) : null, 'karte' => $karte, 'korb' => $korb, 'boerse' => $boerse, 'waren' => $waren, 'kopfgeld' => $kopfgeld, 'rubriken' => sw_build_rubriken_ohne_intern($rub),
        'zonen' => $w['zonen'], 'schlachten' => $w['schlachten'] ?? [], 'arena' => $w['arena'] ?? [], 'belagerungen' => $w['belagerungen'] ?? [], 'inserate' => function_exists('sw_in_aktuell') && function_exists('sw_sw_state') && sw_sw_state('inserate') === 'an' ? sw_in_aktuell(3) : []];
    $h = sw_build_satz($d);
    $cat = get_term_by('slug', SW_Z_CAT, 'category');
    $titel = trim((string) $t['schlagzeile'] . ' ' . (string) ($t['zweitzeile'] ?? ''));
    $post = wp_insert_post(['post_title' => 'Der Azeroth-Build: ' . $titel, 'post_name' => 'azeroth-build-' . wp_date('Y-m-d', $to) . (!empty($o['entwurf']) ? '-entwurf-' . wp_date('His', $to) : ''),   // Entwürfe bekommen von WordPress keinen eindeutigen Namen und verdecken sonst die echte Ausgabe (404)
        'post_content' => "<!-- wp:html -->\n" . $h . "\n<!-- /wp:html -->", 'post_excerpt' => (string) ($t['deck'] ?? ''),
        'post_status' => !empty($o['entwurf']) ? 'draft' : 'publish', 'post_category' => [(int) ($cat->term_id ?? 0)],
        'post_date' => wp_date('Y-m-d H:i:s', $to), 'post_date_gmt' => gmdate('Y-m-d H:i:s', $to)], true);
    if (is_wp_error($post)) return $post;
    if (empty($o['entwurf'])) {   // Wechsel nur bei echten Ausgaben merken
        sw_build_themen_merken((array) $erste, (array) $zweite, (array) $dritte, $bunt);
        if (!empty($rub['tipp']['_hist'])) update_option('sw_build_tipp_hist', $rub['tipp']['_hist'], false);
        if (!empty($rub['gegner']['id'])) update_option('sw_build_gegner_hist', array_slice(array_merge((array) get_option('sw_build_gegner_hist', []), [(int) $rub['gegner']['id']]), -30), false);
    }
    if ($bild) {
        set_post_thumbnail($post, $bild);
        if (!$archiv) wp_update_post(['ID' => $bild, 'post_parent' => $post]);
        if (empty($o['entwurf'])) { sw_so_archiv_benutzt([$bild]); if (function_exists('sw_ba_benutzt')) sw_ba_benutzt($bild); }
    }
    update_post_meta($post, 'sw_build', '1');
    update_post_meta($post, 'sw_zeitung_css', SW_SO_CSS);
    update_post_meta($post, 'sw_build_daten', wp_slash(wp_json_encode($d, JSON_UNESCAPED_UNICODE)));
    update_post_meta($post, 'sw_zeitung_texte', wp_slash(wp_json_encode(['schlagzeile' => 'Build: ' . $titel, 'unterzeile' => (string) ($t['deck'] ?? ''),
        'kurzmeldungen' => array_slice(array_values(array_filter(array_map('strval', (array) ($t['klatsch'] ?? [])))), 0, 3)], JSON_UNESCAPED_UNICODE)));
    return (int) $post;
}

function sw_build_neu_setzen(int $post) {
    $d = json_decode((string) get_post_meta($post, 'sw_build_daten', true), true);
    if (!is_array($d)) return new WP_Error('sw_build', 'Keine Satzdaten an Beitrag ' . $post);
    return wp_update_post(['ID' => $post, 'post_content' => "<!-- wp:html -->\n" . sw_build_satz($d) . "\n<!-- /wp:html -->"], true);
}

// ---------------------------------------------------------------- Rubriken unter der Karte: Gegner des Tages, Gewusst wie!, Neu in Azeroth
const SW_BUILD_MED = [1 => 'm-mensch', 2 => 'm-orc', 3 => 'm-zwerg', 4 => 'm-nachtelf', 5 => 'm-untot', 6 => 'm-tauren', 7 => 'm-gnom', 8 => 'm-troll', 10 => 'm-blutelf', 11 => 'm-draenei'];
const SW_BUILD_VOLK = [1 => ['Mensch', 'Mensch'], 2 => ['Orc', 'Orc'], 3 => ['Zwerg', 'Zwergin'], 4 => ['Nachtelf', 'Nachtelfe'], 5 => ['Untoter', 'Untote'],
    6 => ['Tauren', 'Tauren'], 7 => ['Gnom', 'Gnomin'], 8 => ['Troll', 'Troll'], 10 => ['Blutelf', 'Blutelfe'], 11 => ['Draenei', 'Draenei']];
const SW_BUILD_KLASSE = [1 => ['Krieger', 'Kriegerin'], 2 => ['Paladin', 'Paladin'], 3 => ['Jäger', 'Jägerin'], 4 => ['Schurke', 'Schurkin'], 5 => ['Priester', 'Priesterin'],
    6 => ['Todesritter', 'Todesritterin'], 7 => ['Schamane', 'Schamanin'], 8 => ['Magier', 'Magierin'], 9 => ['Hexenmeister', 'Hexenmeisterin'], 11 => ['Druide', 'Druidin']];
/** Startgebiet je Volk – frische Charaktere stehen bis zum ersten Einloggen auf Zone 0, dann bliebe „Neu in Azeroth“ ohne Gebiet (SW-633). */
const SW_BUILD_STARTGEBIET = [1 => 'Wald von Elwynn', 2 => 'Durotar', 3 => 'Dun Morogh', 4 => 'Teldrassil', 5 => 'Tirisfal', 6 => 'Mulgore',
    7 => 'Dun Morogh', 8 => 'Durotar', 10 => 'Immersangwald', 11 => 'Azurmythosinsel'];
/** Ersatzgruß des Kartells, wenn die KI den Schlüssel „neulinge“ weglässt (09.12.: erster Neuling überhaupt, Gruß fehlte). {g} nur mit Gebiet. */
const SW_BUILD_GRUSS = [
    'Willkommen in Azeroth! Das Kartell hat schon ein Konto eröffnet – die Gebühren erklären wir später.',
    'Noch Stufe {s}, aber das Kartell riecht Potenzial. Und Kundschaft. Vor allem Kundschaft.',
    'Herzlich willkommen! Erste Regel im Kartell: Alles hat einen Preis. Zweite Regel: siehe erste Regel.',
    'Frisch eingetroffen und schon im Kontobuch des Kartells – mit Bleistift, man weiß ja nie.',
];
const SW_BUILD_GRUSS_GEBIET = [
    'Ein neues Gesicht in {g}! Das Kartell wünscht viel Glück – und erinnert höflich an die Auktionsgebühren.',
    'Aus {g} meldet sich Kundschaft! Das Kartell legt schon mal den Rechnungsblock bereit.',
];

function sw_build_startgebiet(array $x): string {
    return (string) ($x['gebiet'] ?? '') !== '' ? (string) $x['gebiet'] : ((int) ($x['stufe'] ?? 0) <= 1 ? (SW_BUILD_STARTGEBIET[(int) ($x['race'] ?? 0)] ?? '') : '');
}

/** Die Volks-Medaillons der Sonntagsausgabe haben ein festes Geschlecht (nur m-nachtelf ist weiblich). Gegenstücke heißen m-<volk>-w/-m (SW-633). */
const SW_BUILD_MED_WEIBLICH = [4 => true];

/** 1 = weiblich, 0 = männlich, null = unbekannt; ältere Ausgaben speichern kein Geschlecht, dann aus Volk/Klasse ableiten. */
function sw_build_weiblich(array $x): ?int {
    if (isset($x['w'])) return (int) $x['w'];
    foreach ([[SW_BUILD_VOLK[(int) ($x['race'] ?? 0)] ?? null, 'volk'], [null, 'klasse']] as [$paar, $k]) {
        if ($k === 'klasse') foreach (SW_BUILD_KLASSE as $p) if (in_array((string) ($x['klasse'] ?? ''), $p, true)) { $paar = $p; break; }
        if (is_array($paar) && $paar[0] !== $paar[1]) return (string) ($x[$k] ?? '') === $paar[1] ? 1 : 0;
    }
    return null;
}

function sw_build_medaillon(array $x): string {
    $med = SW_BUILD_MED[(int) ($x['race'] ?? 0)] ?? '';
    $w = sw_build_weiblich($x);
    if ($med === '' || $w === null) return $med;
    $dir = get_stylesheet_directory() . '/' . SW_SO_ASSETS;
    if (is_file($dir . $med . ($w ? '-w' : '-m') . '.jpg')) return $med . ($w ? '-w' : '-m');
    return (int) !empty(SW_BUILD_MED_WEIBLICH[(int) $x['race']]) === $w ? $med : '';
}

function sw_build_ersatzgruss(array $x): string {
    $g = sw_build_startgebiet($x);
    $pool = $g !== '' ? array_merge(SW_BUILD_GRUSS, SW_BUILD_GRUSS_GEBIET) : SW_BUILD_GRUSS;
    $s = $pool[crc32((string) ($x['name'] ?? '')) % count($pool)];
    return strtr($s, ['{s}' => (string) (int) ($x['stufe'] ?? 1), '{g}' => $g]);
}

/** Option: Kontonamen (groß geschrieben), die „Neu in Azeroth“ nicht vorstellt – Schalter unter Mein Silberwacht → Meine Charaktere (features/dashboard.php). */
const SW_BUILD_OHNE_VORSTELLUNG = 'sw_build_nicht_vorstellen';

/** Abschnitt „# Hintergrund“ einer Almanach-Seite (sw_wdb_web, werkzeuge/wdb_seiten.py + wdb_lore.py): Text und Quellzeile. */
function sw_build_hintergrund(string $seite): array {
    $text = ''; $quelle = ''; $in = false;
    foreach (preg_split('/\R/u', $seite) as $l) {
        if (str_starts_with($l, '# ')) { if ($in) break; $in = trim(substr($l, 2)) === 'Hintergrund'; continue; }
        if (!$in) continue;
        if (str_starts_with($l, '> ')) { $quelle = trim(substr($l, 2)); continue; }
        $text = trim($text . ' ' . trim($l));
    }
    $rang = preg_match('/– Stufe [^,\n]+, ([^\n]+)/u', $seite, $m) ? trim($m[1]) : '';
    return ['text' => $text, 'quelle' => $quelle, 'rang' => $rang];
}

/** Gegner des Tages: die Geschichte mit den meisten Opfern (sw-zeitung.php), sonst ein seltener Gegner mit Hintergrund, jeden Tag ein anderer. */
function sw_build_gegner($db, array $n, array $geschichten): ?array {
    $kand = array_values(array_filter($geschichten, fn($g) => ($g['art'] ?? '') === 'Gegner des Tages' && str_starts_with((string) ($g['key'] ?? ''), 'gegner:')));
    usort($kand, fn($a, $b) => (int) ($b['score'] ?? 0) <=> (int) ($a['score'] ?? 0));
    foreach ($kand as $g) {
        $id = (int) substr((string) $g['key'], 7);
        $r = sw_lm_rows($db, "SELECT titel, stufe, text FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND id = $id")[0] ?? null;
        if (!$r) continue;
        $hg = sw_build_hintergrund((string) $r['text']);
        if ($hg['text'] === '') continue;
        $f = (array) ($g['fakten'] ?? $g);
        return ['id' => $id, 'name' => (string) ($f['gegner'] ?? $r['titel']), 'stufe' => (int) ($f['gegner_stufe'] ?? $r['stufe']), 'rang' => $hg['rang'],
            'opfer' => (int) ($f['anzahl_opfer'] ?? 0), 'hintergrund' => $hg['text'], 'quelle' => $hg['quelle']];
    }
    // Ersatz: Steckbrief ohne Opfer – seltene/Elite-Gegner der freigeschalteten Stufen, nicht in den letzten 30 Ausgaben
    $max = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 60) : 60;
    $alt = array_map('intval', (array) get_option('sw_build_gegner_hist', []));
    $ohne = $alt ? ' AND id NOT IN (' . implode(',', $alt) . ')' : '';
    $where = "typ = 'n' AND qual > 0 AND stufe BETWEEN 1 AND " . max(1, $max) . " AND text LIKE '%# Hintergrund%'" . $ohne
        . (function_exists('sw_wdb_erw_sql') ? ' AND ' . sw_wdb_erw_sql() : '');
    $zahl = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['world']}.sw_wdb_web WHERE $where")[0]['n'] ?? 0);
    if (!$zahl) return null;
    $r = sw_lm_rows($db, "SELECT id, titel, stufe, text FROM {$n['world']}.sw_wdb_web WHERE $where ORDER BY id LIMIT 1 OFFSET " . (crc32(wp_date('Y-m-d')) % $zahl))[0] ?? null;
    if (!$r) return null;
    $hg = sw_build_hintergrund((string) $r['text']);
    return $hg['text'] === '' ? null : ['id' => (int) $r['id'], 'name' => (string) $r['titel'], 'stufe' => (int) $r['stufe'], 'rang' => $hg['rang'], 'opfer' => 0,
        'hintergrund' => $hg['text'], 'quelle' => $hg['quelle']];
}

/** „Gewusst wie!“: ein Artikel der Wissensdatenbank (features/wissen.php), reihum, bis alle einmal dran waren. */
function sw_build_tipp(): ?array {
    if (!function_exists('sw_wdb_load') || !function_exists('sw_wdb_view') || !function_exists('sw_wdb_url')) return null;
    $data = sw_wdb_load()['data'] ?? null;
    if (!is_array($data)) return null;
    $arts = array_values(array_filter(sw_wdb_view($data)['artikel'], fn($a) => mb_strlen((string) ($a['plain'] ?? '')) >= 200
        && !preg_match('/^(Willkommen|Neu auf|Neuigkeiten|Was ist neu)/u', (string) $a['titel'])));
    if (!$arts) return null;
    $hist = array_values(array_filter((array) get_option('sw_build_tipp_hist', []), 'is_string'));
    $frei = array_values(array_filter($arts, fn($a) => !in_array($a['slug'], $hist, true)));
    if (!$frei) { $hist = []; $frei = $arts; }
    $a = $frei[(int) wp_date('z') % count($frei)];
    return ['slug' => (string) $a['slug'], 'titel' => (string) $a['titel'], 'url' => sw_wdb_url((string) $a['slug']), 'text' => mb_substr((string) $a['plain'], 0, 1400),
        '_hist' => array_slice(array_merge($hist, [(string) $a['slug']]), -max(1, count($arts) - 1))];
}

/** „Neu in Azeroth“: erster Charakter eines echten Kontos aus den letzten 24 Stunden, höchstens drei; Testkonten und Widerspruch bleiben draußen. */
function sw_build_neulinge($db, array $n): array {
    if (function_exists('sw_z_spielernamen') && !sw_z_spielernamen()) return [];
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $ohne = array_map('strtoupper', (array) get_option(SW_BUILD_OHNE_VORSTELLUNG, []));
    $rows = sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, c.zone, UPPER(a.username) AS konto
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE " . sw_echt_sql() . " AND c.deleteDate IS NULL AND c.creation_date > NOW() - INTERVAL 1 DAY
          AND NOT EXISTS (SELECT 1 FROM {$n['char']}.characters c2 WHERE c2.account = c.account AND c2.creation_date < c.creation_date)
        ORDER BY c.creation_date LIMIT 12");
    $out = [];
    foreach ($rows as $r) {
        if (isset($aus[(int) $r['guid']]) || in_array((string) $r['konto'], $ohne, true)) continue;
        $w = (int) $r['gender'] === 1 ? 1 : 0;
        $out[] = ['name' => (string) $r['name'], 'race' => (int) $r['race'], 'w' => $w, 'volk' => SW_BUILD_VOLK[(int) $r['race']][$w] ?? '', 'klasse' => SW_BUILD_KLASSE[(int) $r['class']][$w] ?? '',
            'stufe' => (int) $r['level'], 'gebiet' => function_exists('sw_z_area') ? sw_z_area((int) $r['zone']) : ''];
        $out[count($out) - 1]['gebiet'] = sw_build_startgebiet($out[count($out) - 1]);
        if (count($out) >= 3) break;
    }
    return $out;
}

/** Rubrik-Daten ohne interne Felder (für sw_build_daten). */
function sw_build_rubriken_ohne_intern(array $rub): array {
    unset($rub['tipp']['_hist'], $rub['tipp']['text']);
    return $rub;
}

/** Befehle wie „.sell grey“ im Fließtext als Code setzen (Text ist bereits maskiert). */
function sw_build_befehle(string $h): string {
    return (string) preg_replace('/(^|[\s(„"])(\.[a-z][a-z0-9]{1,20}(?: (?:on|off|grey|white|green|blue|purple|orange|add|remove|info|history|relationship|auftrag|nah))?)(?=$|[\s.,;:!?)“"])/u',
        '$1<code>$2</code>', $h);
}

function sw_build_rubriken_html(array $d, callable $e): string {
    $r = (array) ($d['rubriken'] ?? []);
    $t = (array) ($d['t'] ?? []);
    $vg = fn(string $f) => esc_url(sw_so_asset($f . '.jpg'));
    $h = '';
    $g = (array) ($r['gegner'] ?? []);
    if ($g && (!empty($t['gegner_tag']) || !empty($g['hintergrund']))) {
        $url = function_exists('sw_wdb_hilfe_url') ? sw_wdb_hilfe_url('n', (int) $g['id']) : '';
        $h .= '<aside class="rahmen rub gegner"><h3>' . ((int) ($g['opfer'] ?? 0) > 0 ? 'Gegner des Tages' : 'Steckbrief des Tages') . '</h3>'
            . '<div class="gk"><img src="' . $vg('vg-steckbrief') . '" alt=""><div><p class="gname">' . $e($g['name']) . '</p>'
            . '<p class="gstufe">Stufe ' . (int) $g['stufe'] . ($g['rang'] !== '' ? ' · ' . $e($g['rang']) : '') . '</p>'
            . ((int) $g['opfer'] > 0 ? '<p class="gzahl">' . number_format_i18n((int) $g['opfer']) . ' Abenteurer erwischt!</p>' : '<p class="gzahl">Gesucht vom Kartell!</p>') . '</div></div>'
            . '<p class="ohne">' . $e(!empty($t['gegner_tag']) ? $t['gegner_tag'] : $g['hintergrund']) . '</p>'
            . ($url ? '<p class="ohne mehr"><a href="' . esc_url($url) . '">☞ Steckbrief, Fundort &amp; Beute im Almanach</a></p>' : '')
            . (stripos((string) ($g['quelle'] ?? ''), 'Warcraft Wiki') !== false ? '<p class="quelle">Hintergrund frei nach dem Warcraft Wiki, CC BY-SA 3.0</p>' : '') . '</aside>';
    }
    $w = (array) ($t['gewusst_wie'] ?? []);
    $tp = (array) ($r['tipp'] ?? []);
    if (!empty($w['text']) && $tp) {
        $h .= '<aside class="rahmen rub tipp"><h3>Gewusst wie!</h3>' . (!empty($w['kicker']) ? '<p class="kicker rot">' . $e(sw_build_ruhig((string) $w['kicker'])) . '</p>' : '')
            . '<p class="ohne">' . sw_build_befehle($e($w['text'])) . '</p>'
            . '<p class="ohne mehr"><a href="' . esc_url($tp['url']) . '">☞ Wissensdatenbank: ' . $e($tp['titel']) . '</a></p></aside>';
    }
    $neu = (array) ($r['neulinge'] ?? []);
    if ($neu) {
        $gruss = [];
        foreach ((array) ($t['neulinge'] ?? []) as $x) if (!empty($x['name'])) $gruss[(string) $x['name']] = (string) ($x['text'] ?? '');
        $karten = '';
        foreach ($neu as $x) {
            $med = sw_build_medaillon($x);
            $geb = sw_build_startgebiet($x);   // ältere Ausgaben haben das Gebiet noch leer gespeichert (SW-633)
            $gr = trim((string) ($gruss[$x['name']] ?? '')) !== '' ? (string) $gruss[$x['name']] : sw_build_ersatzgruss($x);
            $karten .= '<div class="neuer">' . ($med ? '<img src="' . $vg($med) . '" alt="">' : '') . '<div><p class="nname">' . $e($x['name']) . '</p>'
                . '<p class="nart">' . $e(trim($x['volk'] . ' · ' . $x['klasse'], ' ·')) . ' · Stufe ' . (int) $x['stufe'] . ($geb !== '' ? ' · ' . $e($geb) : '') . '</p>'
                . '<p class="ohne ngruss">' . $e($gr) . '</p></div></div>';
        }
        $dash = function_exists('sw_db_url') ? sw_db_url() : '';
        $h .= '<aside class="rahmen rub neulinge"><h3>Neu in Azeroth</h3><p class="nkopf">Frischfleisch fürs Geschäft! Das Kartell begrüßt' . (count($neu) > 1 ? ' seine Neuzugänge' : '') . ':</p>'
            . '<div class="neue n' . count($neu) . '">' . $karten . '</div>'
            . '<p class="quelle">Wer nicht im Build vorgestellt werden will: ' . ($dash ? '<a href="' . esc_url($dash) . '">Mein Silberwacht</a>' : 'Mein Silberwacht') . ' → Meine Charaktere.</p></aside>';
    }
    return $h !== '' ? '<div class="build-rubriken">' . $h . '</div>' : '';
}

// ---------------------------------------------------------------- Buntes: Geschichten jenseits von Kampf und Krieg (seit 2026-11-25)
/**
 * Thema je Geschichtenart. Bis zum 24.11. kamen alle Geschichten aus dem Kampf-Feed (Belagerung, Gegner des Tages, Erzfeind, Kopfgeld,
 * Arena) – das Blatt las sich jeden Tag gleich. Seitdem sucht sw_build_buntes() auch in Handel, Geldbeutel, Gilden und Bekanntschaften,
 * und sw_build_mischen() holt Aufmacher, zweite und dritte Geschichte aus verschiedenen Themen. Unbekannte Arten zählen als „leute“.
 */
const SW_BUILD_THEMA = [
    'Belagerung' => 'krieg', 'Kämpfe zwischen den Fraktionen' => 'krieg', 'Arena-Sensation' => 'krieg',
    'Erzrivalen' => 'krieg',   // Rivalen entstehen aus Kämpfen (live: 86 Arenakämpfe zweier Bewohner) – als „friedlicher“ Aufmacher wäre das wieder Arena
    'Gegner des Tages' => 'gefahr', 'Nemesis' => 'gefahr', 'Kopfgeldjäger' => 'gefahr', 'David gegen Goliath' => 'gefahr', 'Boss bezwungen' => 'gefahr', 'Pechsträhne' => 'gefahr',
    'Senkrechtstarter' => 'leute', 'Weitgereist' => 'leute', 'Unterwegs gesichtet' => 'leute', 'Große Aufgabe erfüllt' => 'leute', 'Neue Gesichter' => 'leute', 'Wettlauf an die Spitze' => 'leute',
    'Kaufrausch' => 'geld', 'Schuldenberg' => 'geld', 'Reichenliste' => 'geld',
    'Großer Durst' => 'alltag', 'Taverne-Klatsch' => 'alltag',
    'Gildenleben' => 'gesellschaft', 'Dicke Freunde' => 'gesellschaft',
    'Taschendiebe' => 'krimi', 'Stadtwache greift durch' => 'krimi',   // SW-632 (features/lebensglut.php) – kein Kampfthema
];
const SW_BUILD_KAMPFTHEMEN = ['krieg', 'gefahr'];
/** Option: die letzten sechs Ausgaben, neueste zuerst – [['aufmacher' => ['key', 'art', 'thema'], 'arten' => [Arten der drei großen Geschichten]], …]. */
const SW_BUILD_THEMEN_HIST = 'sw_build_themen_hist';

function sw_build_thema(array $g): string {
    return SW_BUILD_THEMA[(string) ($g['art'] ?? '')] ?? 'leute';
}

/** Vor der ersten gemischten Ausgabe gilt: die letzten Aufmacher waren Belagerung und Gegner des Tages (so sah das Blatt bis zum 25.11. aus). */
function sw_build_themen_hist(): array {
    $h = get_option(SW_BUILD_THEMEN_HIST, null);
    if (!is_array($h)) return [['aufmacher' => ['key' => '', 'art' => 'Belagerung', 'thema' => 'krieg'], 'arten' => []],
        ['aufmacher' => ['key' => '', 'art' => 'Gegner des Tages', 'thema' => 'gefahr'], 'arten' => []]];
    return array_values($h);
}

/**
 * Buntes der letzten 24 Stunden als Geschichten (gleiche Form wie sw_z_geschichten): Kaufrausch im Auktionshaus, Schuldenberg beim Kartell,
 * großer Durst, Gildenleben, dicke Freunde, Erzrivalen, Reichenliste, Wettlauf an die Spitze. Jede bringt ihren fertigen Zettel-Kern
 * (fakten.kern), Besonderes und Nachrichtenwert (_wert) mit; sw_rd_bewerten/sw_rd_zettel übernehmen sie unverändert.
 * Fehlt eine Tabelle (Live ohne die jeweilige Funktion), bleibt die Abfrage leer und die Geschichte entfällt.
 * Geld ist Privatsache: Bei Vermögen, Schulden und Einkäufen stehen nur Bewohner mit Namen da, echte Abenteurer bleiben „ein Abenteurer“.
 * $woche (SW-118): dieselben Geschichten über die ganze Woche für die Sonntagszeitung – Vorräte als Wochensumme, Vergleich mit der Vorwoche,
 * keine Tageszahl aus dem 24-Stunden-Feed.
 */
function sw_build_buntes($db, array $n, int $from, int $to, bool $woche = false): array {
    $span = $woche ? 'in dieser Woche' : 'in 24 Stunden';
    $aus = function_exists('sw_z_ausgeschlossen') ? sw_z_ausgeschlossen($db, $n) : [];
    $c = $n['char'];
    $bot = "UPPER(a.username) LIKE 'RNDBOT%'";
    $geld = fn($k) => sw_so_geld((int) $k);
    $zahl = fn($v) => number_format_i18n((int) $v);
    $tag = wp_date('l, j. F', $to);
    $out = [];
    $neu = function (string $key, string $art, float $wert, string $kern, array $besonderes = [], array $namen = [], string $ort = '', array $merken = []) use (&$out, $tag) {
        $out[] = ['key' => $key, 'art' => $art, 'ressort' => 'buntes', 'score' => (int) round($wert * 3), '_wert' => round($wert, 1),
            'fakten' => ['kern' => $kern, 'besonderes' => array_values(array_filter($besonderes)),
                'namen' => array_values(array_unique(array_filter($namen, fn($x) => $x !== '' && $x !== 'ein Abenteurer')))],
            'subjekte' => [$key], 'fraktion' => 'beide', 'ort_' => $ort, 'an_tagen' => [$tag], '_merken' => $merken];
    };

    // --- Kaufrausch: echte Verkäufe im Auktionshaus (sw_ah_verkauf, sql/characters/2026-11-18-ah-verkauf.sql)
    $v = sw_lm_rows($db, "SELECT v.menge, v.preis, v.kaeufer, COALESCE(NULLIF(l.Name, ''), t.name) AS ware, k.name AS kname, $bot AS kbot
        FROM $c.sw_ah_verkauf v JOIN {$n['world']}.item_template t ON t.entry = v.entry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        LEFT JOIN $c.characters k ON k.guid = v.kaeufer LEFT JOIN {$n['auth']}.account a ON a.id = k.account
        WHERE v.zeit BETWEEN $from AND $to AND v.preis > 0 ORDER BY v.preis DESC");
    if (count($v) >= 5) {
        $umsatz = 0; $stueck = []; $kunden = [];
        foreach ($v as $r) {
            $umsatz += (int) $r['preis'];
            $stueck[(string) $r['ware']] = ($stueck[(string) $r['ware']] ?? 0) + (int) $r['menge'];
            $g = (int) $r['kaeufer'];
            if ($g && empty($aus[$g]) && (int) $r['kbot'] === 1) {
                $kunden[$g] = ['name' => (string) $r['kname'], 'summe' => ($kunden[$g]['summe'] ?? 0) + (int) $r['preis'], 'n' => ($kunden[$g]['n'] ?? 0) + 1];
            }
        }
        arsort($stueck);
        uasort($kunden, fn($x, $y) => $y['summe'] <=> $x['summe']);
        $top = $v[0];
        $wer = (int) $top['kbot'] === 1 && empty($aus[(int) $top['kaeufer']]) ? (string) $top['kname'] : 'ein Abenteurer';
        $kunde = $kunden ? reset($kunden) : null;
        $vorher = (int) (sw_lm_rows($db, "SELECT MAX(preis) AS p FROM $c.sw_ah_verkauf WHERE zeit BETWEEN " . ($from - ($woche ? 7 : 6) * DAY_IN_SECONDS) . ' AND ' . ($from - 1))[0]['p'] ?? 0);
        $rekord = $vorher > 0 && (int) $top['preis'] > $vorher;
        $kern = sprintf('Im Auktionshaus wechselten ' . $span . ' %s Posten für zusammen %s den Besitzer. Teuerster Kauf: %s zahlte %s für %s%s. Meistverkaufte Ware: %s (%s Stück).',
            $zahl(count($v)), $geld($umsatz), $wer, $geld($top['preis']), (int) $top['menge'] > 1 ? (int) $top['menge'] . ' Stück ' : '', $top['ware'], (string) array_key_first($stueck), $zahl(reset($stueck)));
        if ($kunde && $kunde['n'] >= 2) $kern .= sprintf(' Bester Kunde: %s gab bei %d Käufen zusammen %s aus.', $kunde['name'], $kunde['n'], $geld($kunde['summe']));
        $neu('kaufrausch', 'Kaufrausch', 6 + min(3.0, 1.5 * log10(1 + count($v))) + ($rekord ? 2 : 0), $kern,
            [$rekord ? ($woche ? 'teurer als jeder Kauf der Vorwoche' : 'der teuerste Kauf der letzten sieben Tage') : ''], [$wer, $kunde['name'] ?? ''], 'Auktionshaus');
    }

    // --- Schuldenberg und großer Durst: Tagesstatistik der Vorräte (sw_bot_essen, Playerbots 0033/0034) – der letzte volle Tag
    $gestern = wp_date('Y-m-d', $to - DAY_IN_SECONDS);
    $e = [];
    $tage = $woche ? "tag BETWEEN '" . wp_date('Y-m-d', $from) . "' AND '$gestern'" : "tag = '$gestern'";
    foreach (sw_lm_rows($db, "SELECT art, SUM(anzahl) AS anzahl, SUM(kupfer) AS kupfer FROM $c.sw_bot_essen WHERE $tage GROUP BY art") as $r) $e[(string) $r['art']] = [(int) $r['anzahl'], (int) $r['kupfer']];
    $wann = $woche ? 'In dieser Woche' : 'Gestern';
    $ea = fn(string $k) => (int) ($e[$k][0] ?? 0);
    $ek = fn(string $k) => (int) ($e[$k][1] ?? 0);
    if ($ea('pleite') >= 5 || $ea('kredit') >= 3) {
        $s = sw_lm_rows($db, "SELECT COUNT(*) AS n, COALESCE(SUM(schuld), 0) AS summe FROM $c.sw_bot_kredit WHERE schuld > 0")[0] ?? [];
        $gross = null;
        foreach (sw_lm_rows($db, "SELECT k.guid, k.schuld, ch.name FROM $c.sw_bot_kredit k JOIN $c.characters ch ON ch.guid = k.guid
            JOIN {$n['auth']}.account a ON a.id = ch.account WHERE k.schuld > 0 AND $bot ORDER BY k.schuld DESC LIMIT 5") as $r) {
            if (empty($aus[(int) $r['guid']])) { $gross = $r; break; }
        }
        $kern = sprintf($wann . ' standen Abenteurer %s-mal ohne Geld vor dem Händler.', $zahl($ea('pleite')));
        if ($ea('kredit')) $kern .= sprintf(' Das Dampfdruckkartell vergab %s Kredite über zusammen %s%s.', $zahl($ea('kredit')), $geld($ek('kredit')),
            $ea('tilgung') ? '; zurückgezahlt wurden ' . $geld($ek('tilgung')) : '');
        // SW-418: Die KI schrieb am 5.12. „nur 466 Gold flossen zurück“ – tatsächlich kam mehr zurück, als verliehen wurde.
        if ($ea('kredit') && $ek('tilgung') > $ek('kredit')) $kern .= ' Es floss also mehr Geld an das Kartell zurück, als es verliehen hat.';
        if ($ea('almosen')) $kern .= sprintf(' %s-mal half das Almosen eines wohlhabenden Mitbürgers.', $zahl($ea('almosen')));
        $summe = (int) ($s['summe'] ?? 0);
        if ((int) ($s['n'] ?? 0) > 0) $kern .= sprintf(' Zurzeit stehen %s Abenteurer beim Kartell in der Kreide, zusammen mit %s.', $zahl($s['n']), $geld($summe));
        if ($gross) $kern .= sprintf(' Größter Schuldner: %s mit %s.', $gross['name'], $geld($gross['schuld']));
        // SW-418: Neuigkeit statt Dauerzustand. Seit 1.12. gibt es täglich ~1.600 Pleiten – die alte Wertung (Menge, log10 bei 3
        // gedeckelt) gab dem Schuldenberg jeden Tag fast den Höchstwert. Jetzt zählt, was sich seit der letzten Ausgabe
        // (Build Mo–Sa, _merken) getan hat: Schuldsumme (±25 % = volle Neuigkeit) und ein neuer größter Schuldner (halbe Neuigkeit).
        $basis = 6 + min(3.0, log10(1 + $ea('pleite') + $ea('kredit'))) + ((int) ($s['n'] ?? 0) >= 50 ? 1 : 0);
        $merken = [];
        if (!$woche) {
            $vor = (array) get_option('sw_build_schulden_vortag', []);
            $neuheit = 1.0;
            if (!empty($vor['summe'])) {
                $aend = $summe / max(1, (int) $vor['summe']) - 1;
                $neuheit = min(1.0, abs($aend) / 0.25);
                if ($gross && (string) ($vor['gross'] ?? '') !== '' && (string) $vor['gross'] !== (string) $gross['name']) $neuheit = max($neuheit, 0.5);
                $kern .= sprintf(' Am %s waren es %s – %s.', wp_date('j. F', (int) ($vor['zeit'] ?? $to)), $geld((int) $vor['summe']),
                    abs($aend) < 0.02 ? 'kaum verändert' : sprintf('%s %s %%', $aend > 0 ? 'ein Plus von' : 'ein Minus von', number_format_i18n(abs($aend) * 100, 0)));
            }
            $basis -= 3 * (1 - $neuheit);
            $merken = ['sw_build_schulden_vortag' => ['summe' => $summe, 'gross' => (string) ($gross['name'] ?? ''), 'zeit' => $to]];
        }
        $neu('schulden', 'Schuldenberg', $basis, $kern,
            ['Gläubiger ist das Dampfdruckkartell selbst – der Verlag dieser Zeitung'], [(string) ($gross['name'] ?? '')], '', $merken);
    }
    if ($ea('kauf_trinken') + $ea('kauf_essen') >= 50) {
        $kern = sprintf($wann . ' kauften Abenteurer %s Getränke für %s und %s Mahlzeiten für %s.', $zahl($ea('kauf_trinken')), $geld($ek('kauf_trinken')), $zahl($ea('kauf_essen')), $geld($ek('kauf_essen')));
        if ($ea('gasthaus')) $kern .= sprintf(' %s-mal endete der Tag im Gasthaus%s.', $zahl($ea('gasthaus')), $ek('zimmer') ? '; für Zimmer wurden zusammen ' . $geld($ek('zimmer')) . ' bezahlt' : '');
        $not = $ea('notration_essen') + $ea('notration_trinken');
        if ($not) $kern .= sprintf(' %s-mal musste eine Notration herhalten, weil die Taschen leer waren.', $zahl($not));
        $neu('durst', 'Großer Durst', 5 + min(3.0, 0.65 * log10(1 + $ea('kauf_trinken') + $ea('kauf_essen'))), $kern,
            [$ea('kauf_trinken') > 2 * max(1, $ea('kauf_essen')) ? 'mehr als doppelt so viele Getränke wie Mahlzeiten' : '']);
    }

    // --- Gildenleben: Neugründung oder größter Zuwachs (guild_eventlog: 2 = Beitritt, 5 = Rauswurf, 6 = Austritt)
    $gilden = sw_lm_rows($db, "SELECT g.guildid, g.name, g.createdate, g.leaderguid, ch.name AS leiter, $bot AS lbot,
            (SELECT COUNT(*) FROM $c.guild_member m WHERE m.guildid = g.guildid) AS mitglieder,
            (SELECT COUNT(*) FROM $c.guild_eventlog x WHERE x.guildid = g.guildid AND x.EventType = 2 AND x.TimeStamp BETWEEN $from AND $to) AS neu,
            (SELECT COUNT(*) FROM $c.guild_eventlog x WHERE x.guildid = g.guildid AND x.EventType IN (5, 6) AND x.TimeStamp BETWEEN $from AND $to) AS weg
        FROM $c.guild g LEFT JOIN $c.characters ch ON ch.guid = g.leaderguid LEFT JOIN {$n['auth']}.account a ON a.id = ch.account");
    $gruendung = null; $zuwachs = null;
    foreach ($gilden as $g) {
        if ((int) $g['createdate'] >= $from && (int) $g['createdate'] <= $to && (int) $g['mitglieder'] >= 2 && (!$gruendung || (int) $g['mitglieder'] > (int) $gruendung['mitglieder'])) $gruendung = $g;
    }
    foreach ($gilden as $g) {
        if ($gruendung && $g['guildid'] === $gruendung['guildid']) continue;
        if ((int) $g['neu'] >= 3 && (!$zuwachs || (int) $g['neu'] > (int) $zuwachs['neu'])) $zuwachs = $g;
    }
    $gname = fn(array $g) => '„' . sw_so_de((string) $g['name']) . '“';
    if ($gruendung) {
        $leiter = !empty($gruendung['leiter']) && empty($aus[(int) $gruendung['leaderguid']]) ? sw_z_name($gruendung, 'leiter', 'lbot') : '';
        $neu('gilde:neu:' . (int) $gruendung['guildid'], 'Gildenleben', 8 + min(2.0, (int) $gruendung['mitglieder'] / 5),
            sprintf('Die Gilde %s wurde neu gegründet und zählt schon %d Mitglieder%s. In Azeroth gibt es damit %d Gilden.', $gname($gruendung),
                (int) $gruendung['mitglieder'], $leiter !== '' && $leiter !== 'ein Abenteurer' ? '; an der Spitze steht ' . $leiter : '', count($gilden)),
            ['eine Neugründung'], [$leiter]);
    }
    if ($zuwachs) {
        $neu('gilde:zuwachs:' . (int) $zuwachs['guildid'], 'Gildenleben', 6 + min(3.0, (int) $zuwachs['neu'] / 3),
            sprintf('Die Gilde %s nahm ' . $span . ' %d neue Mitglieder auf und zählt jetzt %d.%s', $gname($zuwachs), (int) $zuwachs['neu'], (int) $zuwachs['mitglieder'],
                (int) $zuwachs['weg'] ? ' ' . (int) $zuwachs['weg'] . ' kehrten ihr den Rücken.' : ''),
            ['keine Gilde wuchs in diesem Zeitraum stärker']);
    }

    // --- Dicke Freunde und Erzrivalen: Bindungen der Bewohner (mod_pbc_bot_bonds, mod-pbc 0009: kind 2 = Freund, 3 = Rivale; text_at = letzte Änderung)
    $bonds = sw_lm_rows($db, "SELECT bot_a, bot_b, kind, cross_faction, score, rival, place, grund, kills_ab, kills_ba FROM $c.mod_pbc_bot_bonds
        WHERE kind IN (2, 3) AND text_at BETWEEN $from AND $to ORDER BY score + 20 * rival DESC LIMIT 30");
    $helden = $bonds && function_exists('sw_z_helden') ? sw_z_helden($db, $n, array_merge(array_column($bonds, 'bot_a'), array_column($bonds, 'bot_b'))) : [];
    $steckbrief = fn(array $h) => trim($h['name'] . ' (' . trim(($h['volk'] ?? '') . ' ' . ($h['klasse'] ?? '')) . ', ' . ($h['fraktion'] ?? '') . ')');
    $fertig = [];
    foreach ($bonds as $r) {
        $kind = (int) $r['kind'];
        $x = $helden[(int) $r['bot_a']] ?? null; $y = $helden[(int) $r['bot_b']] ?? null;
        if (isset($fertig[$kind]) || !$x || !$y || !empty($aus[(int) $r['bot_a']]) || !empty($aus[(int) $r['bot_b']]) || !empty($x['echter_abenteurer']) || !empty($y['echter_abenteurer'])) continue;
        $fertig[$kind] = true;
        $grund = trim((string) preg_replace('/<([^<>]+)>/u', '„$1“', (string) $r['grund']));
        $ort = sw_so_de((string) $r['place']);
        $paar = min((int) $r['bot_a'], (int) $r['bot_b']) . ':' . max((int) $r['bot_a'], (int) $r['bot_b']);
        if ($kind === 2) {
            $neu('freunde:' . $paar, 'Dicke Freunde', 5.5 + min(2.5, (float) $r['score'] / 50) + ((int) $r['cross_faction'] ? 3 : 0),   // eher Klatsch als Aufmacher – außer über die Fraktionsgrenze
                sprintf('%s und %s sind dicke Freunde geworden.%s', $steckbrief($x), $steckbrief($y), $grund !== '' ? ' Der Grund: ' . $grund . '.' : ''),
                [(int) $r['cross_faction'] ? 'eine Freundschaft über die Fraktionsgrenze hinweg' : ''], [$x['name'], $y['name']], $ort);
        } else {
            $kills = (int) $r['kills_ab'] + (int) $r['kills_ba'];
            $neu('rivalen:' . $paar, 'Erzrivalen', 7.5 + min(3.0, 0.5 * $kills),
                sprintf('%s und %s sind erbitterte Rivalen.%s%s', $steckbrief($x), $steckbrief($y), $grund !== '' ? ' Der Grund: ' . $grund . '.' : '',
                    $kills && !preg_match('/siegte/u', $grund) ? sprintf(' %s bezwang %s %d-mal, umgekehrt %d-mal.', $x['name'], $y['name'], (int) $r['kills_ab'], (int) $r['kills_ba']) : ''),
                [], [$x['name'], $y['name']], $ort);
        }
    }

    // --- Reichenliste und Wettlauf an die Spitze (Wechsel an der Spitze nur mit Beleg: gemerkt wird der Führende der letzten echten Ausgabe)
    $reich = array_slice(array_values(array_filter(sw_lm_rows($db, "SELECT ch.guid, ch.name, ch.money, $bot AS bot FROM $c.characters ch JOIN {$n['auth']}.account a ON a.id = ch.account
        WHERE ch.deleteDate IS NULL ORDER BY ch.money DESC LIMIT 15"), fn($r) => empty($aus[(int) $r['guid']]))), 0, 3);
    if (count($reich) >= 3 && (int) $reich[0]['money'] >= 10000) {
        $nm = fn(array $r) => (int) $r['bot'] === 1 ? (string) $r['name'] : 'ein Abenteurer';
        $alt = (array) get_option('sw_build_reichster', []);
        $wechsel = !empty($alt['guid']) && (int) $alt['guid'] !== (int) $reich[0]['guid'];
        $neu('reichste', 'Reichenliste', 6 + ($wechsel ? 3 : 0),
            sprintf('Reichster Abenteurer Azeroths ist %s mit %s. Dahinter folgen %s (%s) und %s (%s).', $nm($reich[0]), $geld($reich[0]['money']), $nm($reich[1]), $geld($reich[1]['money']), $nm($reich[2]), $geld($reich[2]['money'])),
            [$wechsel ? 'Wechsel an der Spitze: in der letzten Ausgabe führte noch ' . (string) ($alt['name'] ?? 'ein anderer') : ''], [$nm($reich[0]), $nm($reich[1])], '',
            ['sw_build_reichster' => ['guid' => (int) $reich[0]['guid'], 'name' => $nm($reich[0])]]);
    }
    $hoch = array_slice(array_values(array_filter(sw_lm_rows($db, "SELECT ch.guid, ch.name, ch.level, $bot AS is_bot FROM $c.characters ch JOIN {$n['auth']}.account a ON a.id = ch.account
        WHERE ch.deleteDate IS NULL ORDER BY ch.level DESC, ch.xp DESC LIMIT 15"), fn($r) => empty($aus[(int) $r['guid']]))), 0, 3);
    $max = function_exists('sw_z_stufe_max') ? sw_z_stufe_max() : 60;
    if (count($hoch) >= 3 && (int) $hoch[2]['level'] < $max && (int) $hoch[0]['level'] >= 10) {   // stehen drei auf der Höchststufe, ist das Rennen gelaufen
        $alt = (array) get_option('sw_build_stufenerster', []);
        $wechsel = !empty($alt['guid']) && (int) $alt['guid'] !== (int) $hoch[0]['guid'];
        $knapp = (int) $hoch[0]['level'] - (int) $hoch[1]['level'] <= 1;
        $aufstiege = $woche ? 0 : (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM $c.sw_livemap_feed WHERE type = 'level' AND ts BETWEEN $from AND $to")[0]['n'] ?? 0);   // der Feed hält nur 24 h
        $neu('wettlauf', 'Wettlauf an die Spitze', 6 + ($wechsel ? 3 : 0) + ($knapp ? 1 : 0),
            sprintf('An der Spitze Azeroths steht %s auf Stufe %d. Die Verfolger: %s (Stufe %d) und %s (Stufe %d).%s', sw_z_name($hoch[0]), (int) $hoch[0]['level'],
                sw_z_name($hoch[1]), (int) $hoch[1]['level'], sw_z_name($hoch[2]), (int) $hoch[2]['level'], $aufstiege ? ' In 24 Stunden gab es in ganz Azeroth ' . $zahl($aufstiege) . ' Stufenaufstiege.' : ''),
            [$wechsel ? 'Wechsel an der Spitze: in der letzten Ausgabe führte noch ' . (string) ($alt['name'] ?? 'ein anderer') : '', $knapp ? 'Kopf-an-Kopf-Rennen: höchstens eine Stufe Abstand' : ''],
            [sw_z_name($hoch[0]), sw_z_name($hoch[1])], '', ['sw_build_stufenerster' => ['guid' => (int) $hoch[0]['guid'], 'name' => sw_z_name($hoch[0])]]);
    }
    // --- Taverne-Klatsch: das heißeste Thema am Stammtisch (features/taverne-web.php, SW-74)
    if (function_exists('sw_tav_web_klatsch') && function_exists('sw_sw_on') && sw_sw_on('taverne') && ($k = sw_tav_web_klatsch($from, $to))) {
        $neu($k['key'], 'Taverne-Klatsch', (float) $k['wert'], $woche ? str_replace('an einem Tag', 'in dieser Woche', $k['kern']) : $k['kern'], $k['besonderes'], $k['namen'], 'Taverne');
    }
    // SW-632: Taschendiebe und Stadtwache als Geschichte (features/lebensglut.php, Schalter zeitung-gassen)
    if (function_exists('sw_zg_geschichte') && ($k = sw_zg_geschichte($db, $n, $from, $to, $woche))) {
        $neu($k['key'], $k['art'], (float) $k['wert'], $k['kern'], $k['besonderes'], $k['namen'], $k['ort']);
    }
    return $out;
}

/**
 * Mischung der Ausgabe aus den bewerteten Geschichten (sw_rd_auswahl()['alle']) und den Themen der letzten Ausgaben.
 * – Aufmacher: höchster Nachrichtenwert nach Abzug. Abzug gibt es für das Thema der letzten Aufmacher (−4 gestern, −2 vorgestern),
 *   dieselbe Art wie gestern (−3) und einen dritten Kampf-Aufmacher in Folge (−5). Eine gefallene Hauptstadt bleibt davon frei.
 * – Kampfquote (SW-117, seit 29.11.): Kampf-Geschichten verlieren für den Aufmacher 1 Punkt je Kampf-Aufmacher der letzten drei
 *   Ausgaben – Gegner des Tages und Kopfgeld gibt es jeden Tag mit 12–14 Punkten, Kaufrausch, Reichenliste und Gilden kommen auf 8–10.
 * – Lange nicht vorn (SW-117): friedliche Themen bekommen für den Aufmacher +0,5 je Ausgabe, seit ihr Thema zuletzt vorn stand
 *   (höchstens +2; nie vorn = so viele Ausgaben, wie die Historie kennt). Im Test über 14 Tage: 9 statt 5 friedliche Aufmacher, 7 statt 5 Arten.
 * – Die Historie teilen sich Build und Sonntagszeitung (Feld „blatt“), damit nicht beide Blätter denselben Aufmacher bringen.
 * – Jede Art, die in den letzten drei Ausgaben groß im Blatt stand, verliert 3/2/1 Punkte – so wechseln auch die bunten Themen durch.
 * – Zweite und dritte Geschichte kommen aus anderen Themen als der Aufmacher; ist der Aufmacher ein Kampfthema, ist die zweite friedlich.
 * – Klatsch: friedliche und Kampf-Geschichten abwechselnd, die friedlichen zuerst.
 * Reine Funktion (keine Datenbank, keine Optionen) – geprüft von dienste/cms/tests/build-mischen-test.php.
 */
function sw_build_mischen(array $alle, array $hist, int $klatsch = 6): array {
    $kampf = fn(string $t) => in_array($t, SW_BUILD_KAMPFTHEMEN, true);
    $h0 = (array) ($hist[0]['aufmacher'] ?? []); $h1 = (array) ($hist[1]['aufmacher'] ?? []);
    $zweiKampf = count($hist) >= 2 && $kampf((string) ($h0['thema'] ?? '')) && $kampf((string) ($h1['thema'] ?? ''));
    $kampfVorn = count(array_filter(array_slice($hist, 0, 3), fn($x) => $kampf((string) ($x['aufmacher']['thema'] ?? ''))));
    $zuletztVorn = [];   // Thema → wie viele Ausgaben her (0 = gestern)
    foreach (array_values($hist) as $i => $x) { $th = (string) ($x['aufmacher']['thema'] ?? ''); if ($th !== '' && !isset($zuletztVorn[$th])) $zuletztVorn[$th] = $i; }
    $liste = [];
    foreach (array_values($alle) as $g) {
        if (!is_array($g) || empty($g['key'])) continue;
        $t = sw_build_thema($g);
        $art = (string) ($g['art'] ?? '');
        $wert = (float) ($g['nachrichtenwert'] ?? 0);
        $gedruckt = 0;
        foreach ([3, 2, 1] as $i => $p) if (in_array($art, (array) ($hist[$i]['arten'] ?? []), true)) $gedruckt += $p;
        $vorn = 0;
        if (!($art === 'Belagerung' && preg_match('/siegten|fiel/u', (string) ($g['fakten']['ausgang'] ?? '')))) {
            if (($h0['thema'] ?? '') === $t) $vorn += 4;
            if (($h1['thema'] ?? '') === $t) $vorn += 2;
            if (($h0['art'] ?? '') === $art) $vorn += 3;
            if ($zweiKampf && $kampf($t)) $vorn += 5;
            if ($kampf($t)) $vorn += $kampfVorn;
            else $vorn -= min(2, 0.5 * ($zuletztVorn[$t] ?? count($hist)));
            $vorn += $gedruckt;
            // SW-418: dieselbe Geschichte (gleicher Schlüssel, z. B. „schulden“) war in den letzten sechs Ausgaben schon Aufmacher –
            // gestern 6 Punkte, vor sechs Ausgaben 1. Feste Schlüssel des Bunten (schulden, kaufrausch, durst, reichste) kamen sonst
            // alle drei Tage wieder nach vorn, weil der Abzug für gedruckte Arten nur drei Ausgaben gilt.
            foreach (array_slice(array_values($hist), 0, 6) as $i => $x) if ((string) ($x['aufmacher']['key'] ?? '') === (string) $g['key']) { $vorn += 6 - $i; break; }
        }
        $liste[] = $g + ['_thema' => $t, '_rang' => $wert - $gedruckt, '_rang_vorn' => $wert - $vorn];
    }
    if (!$liste) return ['erste' => [], 'zweite' => [], 'dritte' => [], 'weitere' => []];
    $nimm = function (callable ...$wuensche) use (&$liste): array {   // beste Geschichte, die den ersten erfüllbaren Wunsch erfüllt
        foreach ($wuensche as $w) {
            $best = null;
            foreach ($liste as $i => $g) if ($w($g) && ($best === null || $g['_rang'] > $liste[$best]['_rang'])) $best = $i;
            if ($best !== null) { $g = $liste[$best]; unset($liste[$best]); return $g; }
        }
        return [];
    };
    $b = 0;
    foreach ($liste as $i => $g) if ($g['_rang_vorn'] > $liste[$b]['_rang_vorn'] || ($g['_rang_vorn'] == $liste[$b]['_rang_vorn'] && ($g['nachrichtenwert'] ?? 0) > ($liste[$b]['nachrichtenwert'] ?? 0))) $b = $i;
    $erste = $liste[$b]; unset($liste[$b]);
    $t1 = $erste['_thema'];
    $zweite = $nimm(fn($g) => $g['_thema'] !== $t1 && (!$kampf($t1) || !$kampf($g['_thema'])), fn($g) => $g['_thema'] !== $t1, fn($g) => true);
    $t2 = (string) ($zweite['_thema'] ?? '');
    $dritte = $nimm(fn($g) => $g['_thema'] !== $t1 && $g['_thema'] !== $t2, fn($g) => $g['_thema'] !== $t1, fn($g) => true);
    $rest = array_values($liste);
    usort($rest, fn($x, $y) => $y['_rang'] <=> $x['_rang']);
    $fried = array_values(array_filter($rest, fn($g) => !$kampf($g['_thema'])));
    $kmpf = array_values(array_filter($rest, fn($g) => $kampf($g['_thema'])));
    $weitere = [];
    while (count($weitere) < $klatsch && ($fried || $kmpf)) {
        if ($fried) $weitere[] = array_shift($fried);
        if ($kmpf && count($weitere) < $klatsch) $weitere[] = array_shift($kmpf);
    }
    return ['erste' => $erste, 'zweite' => $zweite, 'dritte' => $dritte, 'weitere' => $weitere];
}

/** Nach einer echten Ausgabe: Themen merken (für die Mischung der nächsten Tage) und die Führenden der Ranglisten festhalten. */
function sw_build_themen_merken(array $erste, array $zweite, array $dritte, array $bunt, string $blatt = 'build'): void {
    $h = get_option(SW_BUILD_THEMEN_HIST, null);
    $h = is_array($h) ? array_values($h) : sw_build_themen_hist();
    array_unshift($h, ['datum' => wp_date('Y-m-d'), 'blatt' => $blatt, 'aufmacher' => ['key' => (string) ($erste['key'] ?? ''), 'art' => (string) ($erste['art'] ?? ''), 'thema' => sw_build_thema($erste)],
        'arten' => array_values(array_filter(array_map(fn($g) => (string) ($g['art'] ?? ''), [$erste, $zweite, $dritte])))]);
    update_option(SW_BUILD_THEMEN_HIST, array_slice($h, 0, 6), false);
    foreach ($bunt as $g) foreach ((array) ($g['_merken'] ?? []) as $opt => $wert) update_option((string) $opt, $wert, false);
}

// ---------------------------------------------------------------- Satz
/** Ganz großgeschriebene Wörter in Anzeigen normal schreiben (in Fraktur unlesbar). */
function sw_build_ruhig(string $s): string {
    return (string) preg_replace_callback('/\b\p{Lu}{3,}\b/u', fn($m) => mb_convert_case(mb_strtolower($m[0]), MB_CASE_TITLE), $s);
}

const SW_BUILD_SPRUECHE = [['Zugreifen, Freund!', 'Nur solange der Vorrat reicht – und der reicht nie lange.'], ['Kartell-Knaller!', 'Wer zögert, zahlt morgen mehr.'],
    ['Zeit ist Geld!', 'Und Ware ist besser als beides.'], ['Heute im Angebot!', 'Gesehen, gekauft, gewonnen.'], ['Nur für Kenner!', 'Das Kartell empfiehlt – und verdient mit.'],
    ['Sonderposten!', 'Frisch aus dem Lager von Beutebucht.']];

function sw_build_satz(array $d): string {
    $d['t'] = sw_so_de_tief($d['t']);
    $t = $d['t'];
    $e = fn($s) => esc_html(sw_so_de(trim((string) $s)));
    $zahl = fn($v) => number_format_i18n((int) $v);
    $vg = fn(string $f) => esc_url(sw_so_asset($f . '.jpg'));
    $ah = home_url('/boerse/angebote/?q=');

    // Anzeigen-Vorrat: Spieler-Kleinanzeigen, dann Auktionshaus-Waren mit Werbespruch, dann Hausanzeigen
    $spruch = [];
    foreach ((array) ($t['anzeigen'] ?? []) as $a) if (!empty($a['ware'])) $spruch[(string) $a['ware']] = $a;
    $waren = array_values((array) $d['waren']);
    $ersatz = 0;
    $ware = function (string $form) use (&$waren, &$ersatz, $spruch, $ah, $vg, $e, $zahl): string {
        $x = array_shift($waren);
        if (!$x) return '';
        $s = $spruch[$x['name']] ?? [];
        if (empty($s['titel']) || empty($s['spruch'])) { $r = SW_BUILD_SPRUECHE[($ersatz++ + (int) wp_date('z')) % count(SW_BUILD_SPRUECHE)]; $s = ['titel' => $r[0], 'spruch' => $r[1]]; }
        $s = ['titel' => sw_build_ruhig((string) $s['titel']), 'spruch' => sw_build_ruhig((string) $s['spruch'])];
        $v = SW_SO_VIGNETTE[$x['gruppe']] ?? '';
        $titel = $s['titel'];
        $text = $s['spruch'] . ' ' . $x['name'] . ': ' . $zahl($x['n']) . ' im Haus, ab ' . $x['ab'] . '.';
        $href = esc_url($ah . rawurlencode($x['name']));
        $img = $v ? '<img src="' . $vg($v) . '" alt="">' : '';
        if ($form === 'ohr') return '<a href="' . $href . '" class="ohr">' . $img . '<div><p class="o1">' . $e($x['name']) . '</p><p class="o2">' . $e($titel) . '</p><p class="o3">' . $e((string) ($s['spruch'] ?? '')) . ' · ab ' . esc_html($x['ab']) . '</p><p class="wo">Auktionshaus</p></div></a>';
        if ($form === 'hoch') return '<a href="' . $href . '" class="anz hoch">' . $img . '<h4>' . $e($titel) . '</h4><p>' . $e($text) . '</p><p class="wo">Auktionshaus</p></a>';
        if ($form === 'quer') return '<a href="' . $href . '" class="anz quer">' . $img . '<div><h4>' . $e($titel) . '</h4><p>' . $e($text) . '</p></div><p class="wo">Auktionshaus</p></a>';
        return '<a href="' . $href . '" class="anz' . ($v ? '' : ' text') . '">' . $img . '<div><h4>' . $e($titel) . '</h4><p>' . $e($text) . '</p><p class="wo">Auktionshaus</p></div></a>';
    };
    $inserate = array_values((array) ($d['inserate'] ?? []));
    $inserat = function () use (&$inserate, $e): string {
        $x = array_shift($inserate);
        return $x ? '<a href="' . esc_url(home_url('/inserieren/')) . '" class="anz hoch"><h4>' . $e($x['titel']) . '</h4><p>' . $e($x['text']) . '</p><p class="wo">' . $e($x['char']) . '</p></a>' : '';
    };
    $raetsel = function_exists('sw_sw_state') && sw_sw_state('raetsel') === 'an';
    $inseratOn = function_exists('sw_sw_state') && sw_sw_state('inserate') === 'an';

    // ---------------- Kopf
    $ohrL = ($raetsel ? '<a href="' . esc_url(home_url('/raetsel/')) . '" class="ohr"><img src="' . $vg('v-goblin') . '" alt=""><div><p class="o1">Rätsel der Woche</p><p class="o2">Bis 25 Ruhm!</p><p class="o3">fünf Fragen, 5 Ruhm je richtige Antwort</p><p class="wo">Rätselecke</p></div></a>' : $ware('ohr')) . $ware('ohr');
    $ohrR = $ware('ohr') . $ware('ohr');
    $h = '<div class="sw-xb build dicht sw-build"><article class="seite"><header class="build-kopf2"><div class="emblem">'
        . '<svg viewBox="0 0 200 200" aria-hidden="true"><defs><path id="sw-build-ring" d="M100,100 m-93,0 a93,93 0 1,1 186,0 a93,93 0 1,1 -186,0"/></defs><text><textPath href="#sw-build-ring" startOffset="2%">Zeit ist Geld, Freund! ✦ Herausgegeben vom Dampfdruckkartell zu Beutebucht ✦ Gelesen von Gadgetzan bis zur Ewigen Warte ✦</textPath></text></svg>'
        . '<img src="' . $vg('goblin-emblem') . '" alt="Grinsender Goblin des Dampfdruckkartells"></div>'
        . '<p class="name bildkopf"><span class="vor">Der Azeroth</span><span class="kasten">BUILD</span></p>'
        . '<div class="ohren"><div class="ohr-spalte">' . $ohrL . '</div><div class="ohr-spalte">' . $ohrR . '</div></div></header>'
        . '<p class="balken">Boulevardzeitung für jedermann · Nr. ' . (int) $d['nr'] . ' · ' . esc_html(wp_date('l, j. F', (int) $d['to'])) . ' · 1 Kupfer (Weiterverkauf nur mit Lizenz des Kartells)</p>'
        . '<div class="schlag-wrap"><div class="stoerer">EXKLUSIV<br>IM BUILD!</div><h1 class="schlag">' . $e($t['schlagzeile']) . '</h1>'
        . (!empty($t['zweitzeile']) ? '<h1 class="schlag rot">' . $e($t['zweitzeile']) . '</h1>' : '') . '</div>'
        . (!empty($t['deck']) ? '<p class="deck">' . $e($t['deck']) . '</p>' : '') . '<hr class="dl" style="margin-bottom:.45rem">';

    // ---------------- Hauptteil oben
    $a = (array) ($t['aufmacher'] ?? []);
    $z = (array) ($t['zweite'] ?? []);
    $col1 = '<div><p class="kicker rot">' . $e($a['kicker'] ?? '') . '</p>' . sw_so_ini(sw_so_de((string) ($a['text1'] ?? '')))
        . '<p class="stempel">Build-Reporter vor Ort!</p>'
        . (!empty($z['text']) ? '<p class="kicker rot" style="margin-top:.4rem !important">' . $e($z['kicker'] ?? '') . '</p><p class="ohne">' . $e($z['text']) . '</p>' : '')
        . '<div class="anz-spalte">' . ($inserat() ?: $ware('hoch')) . $ware('hoch') . '</div></div>';
    $bildHtml = $d['bild'] ? '<figure class="bild"><img src="' . esc_url((string) wp_get_attachment_image_url((int) $d['bild'], 'full')) . '" alt="" loading="lazy"><figcaption>' . sw_so_bildtext($d, 'bild', $e($a['bildunterschrift'] ?? '') . (!isset($d['archiv']['bild']) ? ' Build-Zeichnung vom Tatort.' : '')) . '</figcaption></figure>' : '';
    $col2 = '<div class="s1-2 fl">' . $bildHtml . '<div class="umfluss" style="margin-top:.35rem"><p class="ohne">' . $e($a['text2'] ?? '') . '</p><p class="autor">Fizzwick Kupferzahn, Chefredakteur</p></div>'
        . '<div class="anz-spalte">' . $ware('quer') . $ware('quer') . '</div></div>';
    $klatsch = '';
    foreach (array_slice((array) ($t['klatsch'] ?? []), 0, 4) as $k) if (is_string($k) && $k !== '') $klatsch .= '<li>' . $e($k) . '</li>';
    $kg = $d['kopfgeld'];
    $rb = (array) ($d['rueckblick'] ?? []);
    $rueck = $rb ? '<aside class="rahmen"><h3>Aus dem Archiv</h3><p class="ohne"><b>Heute vor ' . ($rb['tage'] >= 28 ? 'einem Monat' : 'einer Woche') . ':</b> <a href="' . esc_url($rb['url']) . '">' . $e($rb['titel']) . '</a></p></aside>' : '';
    $col3 = '<div>' . ($klatsch ? '<aside class="rahmen"><h3>Klatsch &amp; Tratsch</h3><ul>' . $klatsch . '</ul></aside>' : '') . $rueck . '<div class="anz-spalte">'
        . ($kg ? '<a href="' . esc_url(home_url('/kopfgeld/')) . '" class="anz hoch"><img src="' . $vg('vg-steckbrief') . '" alt=""><h4>Kopfgeld: ' . (int) $kg['ruhm'] . ' Ruhm!</h4><p>' . $e($kg['name']) . ', Stufe ' . (int) $kg['stufe']
            . ' – wer ihn erlegt, kassiert. ' . $zahl($kg['anzahl']) . ' Steckbriefe hängen aus.</p><p class="wo">Kopfgeldbrett</p></a>' : '') . $ware('hoch') . '</div></div>';
    $h .= '<div class="mit-ticker"><div><section class="sp sp4">' . $col1 . $col2 . $col3 . '</section>';

    // ---------------- Gefahr, Geld & Gier
    $k = (array) ($t['krimi'] ?? []);
    $b = (array) $d['boerse'];
    $tab = '<tr><td>Angebote im Auktionshaus</td><td class="z">' . $zahl($b['angebote']) . '</td></tr>';
    foreach ((array) $b['teuerste'] as $x) $tab .= '<tr><td>' . $e($x['name']) . '</td><td class="z">' . $zahl($x['gold']) . ' G</td></tr>';
    $tab .= '<tr><td>Heiltränke im Angebot</td><td class="z">' . $zahl($b['traenke']) . '</td></tr>';
    $gi = $b['markt']['gold_index'] ?? null;
    if ($gi) $tab .= '<tr><td><a href="' . esc_url(home_url('/boerse/')) . '">Gold-Index</a></td><td class="z">' . esc_html(number_format_i18n((float) $gi['stand'], 1))
        . (isset($gi['veraenderung_24h_prozent']) ? ' (' . ((float) $gi['veraenderung_24h_prozent'] > 0 ? '+' : '') . esc_html(number_format_i18n((float) $gi['veraenderung_24h_prozent'], 1)) . ' %)' : '') . '</td></tr>';
    // Wölfe der Beutebucht: Familienvermögen der Häuser + Tratsch
    $wh = (array) ($b['markt']['woelfe_der_beutebucht']['haeuser'] ?? []);
    $wolf = '';
    if ($wh) {
        $wt = '';
        foreach (['Rothschild', 'Preismauerer'] as $fam) if (isset($wh[$fam])) $wt .= '<tr><td>Haus ' . $fam . '<br><i>' . (int) $wh[$fam]['mitglieder'] . ' Wölfe</i></td><td class="z">' . $e($wh[$fam]['familienvermoegen']) . '</td></tr>';
        $wolf = '<p class="kicker rot" style="margin-top:.45rem !important">Die Wölfe der Beutebucht</p><table class="boerse">' . $wt . '</table>'
            . (!empty($t['woelfe']) ? '<p class="ohne">' . $e($t['woelfe']) . '</p>' : '');
    }
    $u1 = '<div>' . (!empty($k['text']) ? '<p class="kicker rot">' . $e($k['kicker'] ?? '') . '</p><p class="ohne">' . $e($k['text']) . '</p><p class="autor">Grimma Eisenfaust</p>' : '')
        . '<p class="kicker rot" style="margin-top:.45rem !important">Börse in Kürze</p><table class="boerse">' . $tab . '</table>'
        . (!empty($t['boerse']) ? '<p class="ohne">' . $e($t['boerse']) . '</p>' : '') . '<div class="anz-spalte">' . $ware('hoch') . $ware('hoch') . '</div></div>';
    $korb = (array) $d['korb'];
    $ktab = '';
    $kw = array_values((array) ($korb['waren'] ?? []));
    foreach (array_slice($kw, 0, 4) as $x) $ktab .= '<tr><td>' . $e($x['name']) . '</td><td class="z">' . esc_html(number_format_i18n($x['kupfer'] / 10000, 2)) . ' G</td></tr>';
    if (count($kw) > 4) $ktab .= '<tr><td>… ' . (count($kw) - 4) . ' weitere</td><td class="z">' . esc_html(number_format_i18n(array_sum(array_column(array_slice($kw, 4), 'kupfer')) / 10000, 2)) . ' G</td></tr>';
    $idx = $korb['index'] ?? null;
    $u2 = '<div><p class="kicker rot">Der Build-Warenkorb</p><div class="gold100"><div class="g1">Heute: <b>' . esc_html(number_format_i18n(($korb['summe'] ?? 0) / 10000, 2)) . ' Gold</b></div><div class="g2">je ein Stück der ' . count($kw) . ' meistgehandelten Waren</div></div>'
        . '<table class="boerse">' . $ktab . '</table>'
        . ($idx !== null ? '<p class="ohne"><b>Was gestern 100 Gold kostete, kostet heute ' . esc_html(number_format_i18n((float) $idx, 1)) . ' Gold.</b> ' : '<p class="ohne"><b>Ab morgen:</b> Was gestern 100 Gold kostete – was kostet es heute? ')
        . $e($t['warenkorb'] ?? '') . '</p>' . $wolf . '<div class="anz-spalte">' . $ware('hoch')
        . '<a href="' . esc_url(home_url($inseratOn ? '/inserieren/' : '/zeitung/')) . '" class="anz klein"><h4>' . ($inseratOn ? 'Gratis!*' : 'Am Sonntag!') . '</h4><p>' . ($inseratOn ? 'Ihr Name im Build. *Gegen 30 Ruhm.' : 'Der Azeroth-Kurier – für alle mit Zeit.') . '</p></a></div></div>';
    $g = (array) ($t['goblin_tipp'] ?? []);
    $u3 = '<div class="s1-2">' . (!empty($g['text']) ? '<p class="kicker rot">' . $e($g['kicker'] ?? 'Goblin-Tipp') . '</p><p class="ohne" style="margin-bottom:.25rem">' . $e($g['text']) . '</p>' : '')
        . sw_so_karte_html($d['karte'] ?? null, (string) ($d['karte']['gebiet'] ?? ''), 'Hier liegt das Gold') . sw_build_rubriken_html($d, $e)
        . (function_exists('sw_zg_build_html') ? sw_zg_build_html((array) ($d['rubriken'] ?? [])) : '')   // SW-632
        . (($q = $ware('quer')) !== '' ? '<div class="anz-spalte">' . $q . '</div>' : '') . '</div>';
    $h .= '<h2 class="rubrik">Gefahr, Geld &amp; Gier</h2><section class="sp sp4">' . $u1 . $u2 . $u3 . '</section></div>';

    // Kriegsticker
    $tick = ['+++ Kriegsticker'];
    foreach ((array) ($d['schlachten'] ?? []) as $name => $x) {   // echte Ergebnisse
        $al = (int) ($x['siege']['Allianz'] ?? 0); $ho = (int) ($x['siege']['Horde'] ?? 0);
        $tick[] = $name . ': ' . ($al === $ho ? 'unentschieden ' . $al . ' : ' . $ho : ($al > $ho ? 'Allianz ' . $al . ' : ' . $ho : 'Horde ' . $ho . ' : ' . $al)) . ' Siege';
    }
    if (!empty($d['arena']['kampf'])) $tick[] = 'Arena: ' . $d['arena']['kampf']['sieger'] . ' schlägt ' . $d['arena']['kampf']['verlierer'];
    foreach ((array) $d['zonen'] as $zone => $fr) {
        if (!empty($d['schlachten'])) break;
        $name = SW_SO_SCHLACHTFELDER[(int) $zone] ?? '';
        if ($name === '') continue;
        $al = (int) ($fr['Allianz'] ?? 0); $ho = (int) ($fr['Horde'] ?? 0);
        $tick[] = $name . ' ' . $zahl(max($al, $ho)) . ' : ' . $zahl(min($al, $ho)) . ' für die ' . ($al >= $ho ? 'Allianz' : 'Horde');
    }
    foreach ((array) $d['belagerungen'] as $s) {
        $held = $s['helden'][0] ?? null;
        $tick[] = $s['stadt'] . ' ' . ($s['gefallen'] ? 'GEFALLEN' : 'hält stand')
            . (!empty($s['abenteurer_im_angriff']) || !empty($s['abenteurer_in_der_verteidigung'])
                ? ' (' . (int) ($s['abenteurer_im_angriff'] ?? 0) . ' gegen ' . (int) ($s['abenteurer_in_der_verteidigung'] ?? 0) . ' Abenteurer)' : '')
            . ($held ? ' – Held: ' . $held['name'] . ' mit ' . (int) $held['todesstoesse'] . ' Todesstößen' : '');
    }
    if (!$d['belagerungen'] && (!function_exists('sw_system_an') || sw_system_an('belagerung'))) $tick[] = 'Hauptstädte: Ruhe';   // SW-2
    $tick[] = 'Zeit ist Geld +++';
    $h .= '<div class="ticker">' . esc_html(implode(' +++ ', $tick)) . '</div></div>';

    // ---------------- Reklame unten
    $unten = [$ware('reklame'), $ware('reklame'),
        $inseratOn ? '<a href="' . esc_url(home_url('/inserieren/')) . '" class="anz text"><div><h4>Ihre Kleinanzeige im Build!</h4><p>Für 30 Ruhm, drei Tage lang – Absender ist Ihr Charakter.</p><p class="wo">Jetzt aufgeben</p></div></a>'
            : '<a href="' . esc_url(home_url('/zeitung/')) . '" class="anz text"><div><h4>Der Azeroth-Kurier</h4><p>Jeden Sonntag: Wochenrückblick, Kriegsbericht, Interview. Für alle, die Zeit zum Lesen haben.</p><p class="wo">Zeitungsarchiv</p></div></a>',
        $ware('reklame')];
    $h .= '<section class="reklame">' . implode('', array_filter($unten)) . '</section>'
        . '<p class="vorschau">' . (wp_date('N', (int) $d['to']) === '6' ? 'Morgen: der Azeroth-Kurier am Sonntag – für alle, die Zeit zum Lesen haben' : 'Morgen wieder: der Azeroth-Build – zuerst gedruckt, dann gedacht') . '</p>'
        . '<p class="druck">Ein Blatt des Dampfdruckkartells · Beutebucht · Gadgetzan · Ratschet · Ewige Warte</p></article></div>';
    if (function_exists('sw_rd_verlinken')) $h = sw_rd_verlinken($h, sw_rd_namen((array) $d['t'], (array) ($d['kopfgeld'] ?? [])));   // Charakternamen verlinken
    return $h;
}

// ---------------------------------------------------------------- Seite /build/: neueste Ausgabe groß, darunter das Archiv
add_shortcode('sw_build_archiv', function () {
    $q = get_posts(['category_name' => SW_Z_CAT, 'post_status' => 'publish', 'numberposts' => 30, 'meta_key' => 'sw_build', 'meta_value' => '1']);
    if (!$q) {
        $txt = 'Die erste Ausgabe des Azeroth-Builds erscheint am nächsten Werktag um ' . (int) sw_so_env('CMS_NEWS_HOUR', '6') . ' Uhr. Zeit ist Geld, Freund!';
        return function_exists('sw_leer') ? sw_leer('build', ['text' => $txt]) : '<p class="sw-notice">' . esc_html($txt) . '</p>';
    }
    $neu = array_shift($q);
    $h = '<p class="sw-lead">Das Boulevardblatt des Dampfdruckkartells – montags bis samstags um ' . (int) sw_so_env('CMS_NEWS_HOUR', '6') . ' Uhr, laut, geizig gesetzt und immer mit den besten Angeboten. '
        . 'Sonntags erscheint der <a href="' . esc_url(home_url('/zeitung/')) . '">Azeroth-Kurier</a>.</p>'
        . '<p class="sw-lead"><strong>Heute im Build:</strong> <a href="' . esc_url(get_permalink($neu)) . '">' . esc_html(preg_replace('/^Der Azeroth-Build: /u', '', $neu->post_title)) . ' →</a></p>';
    $q = array_merge([$neu], $q);
    $h .= '<div class="sw-cards">';
    foreach ($q as $p) {
        $h .= '<article class="sw-card-a sw-z-card">' . get_the_post_thumbnail($p, 'medium_large') . '<p class="sw-kicker">' . esc_html(get_the_date('l, j. F Y', $p)) . '</p><h3><a href="'
            . esc_url(get_permalink($p)) . '">' . esc_html(preg_replace('/^Der Azeroth-Build: /u', '', $p->post_title)) . '</a></h3><p class="sw-excerpt">' . esc_html(get_the_excerpt($p)) . '</p></article>';
    }
    return $h . '</div>';
});

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-build', new class {
        /**
         * Erstellt jetzt eine Ausgabe des Azeroth-Build.
         * [--entwurf]      als Entwurf
         * [--ohne-bilder]  ohne KI-Bild
         */
        public function erstellen($args, $assoc) {
            $r = sw_build_erstellen(['entwurf' => !empty($assoc['entwurf']), 'ohne_bilder' => !empty($assoc['ohne-bilder']), 'log' => true]);
            is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success('Ausgabe ' . $r . ' · Zeitungskosten diesen Monat: ' . wp_json_encode(get_option('sw_so_kosten')));
        }
        /** Setzt eine Ausgabe neu. <id> */
        public function neu_setzen($args) { $r = sw_build_neu_setzen((int) ($args[0] ?? 0)); is_wp_error($r) ? WP_CLI::error($r->get_error_message()) : WP_CLI::success('Neu gesetzt: ' . $r); }
        /**
         * Zeigt ohne KI und ohne Schreiben, welche Geschichten heute gewertet würden und wie die Mischung ausfiele (SW-117).
         * Liest nur – der Tages-Schnappschuss wird nicht neu gezogen.
         */
        public function mischung() {
            $to = time();
            $w = sw_so_woche($to, DAY_IN_SECONDS);
            if ($db = sw_lm_connect()) { foreach (sw_build_buntes($db, sw_lm_db_names(), $to - DAY_IN_SECONDS, $to) as $g) $w['geschichten'][$g['key']] = $g; mysqli_close($db); }
            $aus = sw_rd_auswahl($w, 'sw_build_spieler_hist', 3, false);
            foreach ($aus['alle'] as $g) WP_CLI::log(sprintf('%5.1f  %-12s %-30s %s', $g['nachrichtenwert'], sw_build_thema($g), mb_strimwidth((string) $g['art'], 0, 30), $g['key']));
            $hist = sw_build_themen_hist();
            WP_CLI::log('Historie: ' . implode(' · ', array_map(fn($h) => ($h['datum'] ?? '?') . ' ' . ($h['blatt'] ?? 'build') . ' ' . ($h['aufmacher']['art'] ?? ''), $hist)));
            $m = sw_build_mischen((array) $aus['alle'], $hist);
            foreach (['erste', 'zweite', 'dritte'] as $k) WP_CLI::log(sprintf('%-7s %s [%s] Wert %.1f, für vorn %.1f', $k, $m[$k]['art'] ?? '–', $m[$k]['_thema'] ?? '', $m[$k]['nachrichtenwert'] ?? 0, $m[$k]['_rang_vorn'] ?? 0));
        }
        /** Zeigt den heutigen Warenkorb. */
        public function korb() { $db = sw_lm_connect(); $k = sw_build_korb($db, sw_lm_db_names()); mysqli_close($db); WP_CLI::log(wp_json_encode($k, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }
    });
}
