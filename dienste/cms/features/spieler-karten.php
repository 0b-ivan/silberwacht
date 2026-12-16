<?php
/*
 * Spieler-Karten aus Baukasten + Pool (SW-77, eingebunden aus features/spieler.php).
 *
 * Wie die Begleiter-Karten der Charaktere (werkzeuge/pbc_cards.py + server/pbc/pool), aber für die SPIELER hinter den Bot-Konten:
 *   Kern-Karte   Wesen, Spielstil, Antrieb, Umgang, Denken und Reden; 150–250 Wörter, zweite Person, mit Platzhaltern
 *                {nick} {alter} {alltag} {gegend}. Liegt im Pool sw_spieler.karten_pool, Fach = <typ>-<stil>-<erfahrung>
 *                (5 × 8 × 3 = höchstens 120 Fächer, je bis zu SW_SPK_JE_FACH Karten). Einmal vom Modell geschrieben, danach 0 Credits.
 *                Der Pool überlebt auch „Spieler zurücksetzen“ (werkzeuge/sw-stunde-null.sh, SP_IMMER).
 *   Würfelteile  ohne Modell: Nick, Geschlecht, Alter, Alltag, Gegend, Dialekt, Macken, Spielzeiten, Schreibstil, Antriebe.
 *   Laufend      Main, Twinks, Gilde, Stimmung, Ziele – zur Laufzeit aus der Datenbank (sw_sp_main), nie in der Karte.
 *
 * Typ kommt aus acore_characters.sw_bot_spieler (Playerbots 0046: 1 Gelegenheit, 2 Stamm, 3 Viel, 4 Twinker, 5 Abbrecher);
 * ohne Eintrag nach den Anteilen 40/30/8/7/15 gewürfelt.
 * Nach Stunde null ohne Zurücksetzen haben Spieler kein Konto (konto NULL) – „karten“ teilt sie zuerst den neuen Konten zu
 * (gleicher Typ bevorzugt), erst danach entstehen neue Spieler.
 *
 * WP-CLI:  wp sw-spieler karten [--nur-pool] [--limit=<n>] [--parallel=<n>] [--trocken]
 *          wp sw-spieler zeige <nick|id>
 *          wp sw-spieler pool
 */
defined('ABSPATH') || exit;

const SW_SPK_JE_FACH = 3;
const SW_SPK_TYP = [1 => 'gelegenheit', 2 => 'stamm', 3 => 'viel', 4 => 'twinker', 5 => 'abbrecher'];
const SW_SPK_TYP_ANTEIL = [1 => 40, 2 => 30, 3 => 8, 4 => 7, 5 => 15];
const SW_SPK_TYP_TEXT = [
    'gelegenheit' => 'Gelegenheitsspieler: spielt ein paar Abende in der Woche, kurze Sitzungen, entspannt, das Spiel ist ein Hobby unter vielen',
    'stamm' => 'Stammspieler: fast jeden Abend online, verlässlich, kennt die Leute auf dem Server',
    'viel' => 'Vielspieler: sehr viele Stunden, auch nachts und am Wochenende, ehrgeizig, weiß sehr viel über das Spiel',
    'twinker' => 'Twinker: hat viele Charaktere und levelt lieber einen neuen, als einen hochzuspielen',
    'abbrecher' => 'Abbrecher: hat gerade erst angefangen, verliert aber schnell die Lust und hört vermutlich bald wieder auf',
];
const SW_SPK_STIL_TEXT = [
    'quester' => 'Quester und Entdecker: liebt Geschichten, Gebiete und Quests, erkundet gern jeden Winkel',
    'twinker' => 'Twink-Liebhaber: probiert Klassen und Völker aus, vergleicht sie, fängt gern neu an',
    'pvp' => 'PvP-Spieler: Duelle, Schlachtfelder, Belagerungen und Arena; misst sich gern mit anderen',
    'haendler' => 'Händler und Handwerker: Auktionshaus, Preise, Farmen, Berufe, Gold',
    'sammler' => 'Sammler: Erfolge, seltene Bestien, Reittiere, Haustiere und Kuriositäten',
    'rollenspieler' => 'Rollenspieler: spielt seine Charaktere in der Rolle, liebt Lore und Geschichte, spricht OOC nur in ((Klammern))',
    'gilde' => 'Gildenmensch: Gemeinschaft, Organisation, hilft Neuen, plant Termine und Treffen',
    'instanz' => 'Instanz- und Raidgänger: Gruppen, Taktiken, Bosse, Beute und Ausrüstung',
];
const SW_SPK_ERF_TEXT = [
    'neuling' => 'Neuling: spielt World of Warcraft zum ersten Mal, kennt viele Begriffe noch nicht, fragt viel und staunt',
    'veteran' => 'Veteran: spielt World of Warcraft seit vielen Jahren, kennt fast alles, vergleicht mit früher und erklärt gern (manchmal besserwisserisch)',
    'wiederkehrer' => 'Wiederkehrer: hat früher viel gespielt, dann lange Pause, findet sich gerade wieder ein und fragt „was ist neu?“',
];
const SW_SPK_ERF_GEWICHT = [
    'gelegenheit' => ['neuling' => 35, 'veteran' => 35, 'wiederkehrer' => 30],
    'stamm' => ['neuling' => 20, 'veteran' => 55, 'wiederkehrer' => 25],
    'viel' => ['neuling' => 10, 'veteran' => 75, 'wiederkehrer' => 15],
    'twinker' => ['neuling' => 15, 'veteran' => 60, 'wiederkehrer' => 25],
    'abbrecher' => ['neuling' => 60, 'veteran' => 15, 'wiederkehrer' => 25],
];
const SW_SPK_STIL_GEWICHT = [
    'gelegenheit' => ['quester' => 28, 'twinker' => 6, 'pvp' => 8, 'haendler' => 12, 'sammler' => 14, 'rollenspieler' => 8, 'gilde' => 16, 'instanz' => 8],
    'stamm' => ['quester' => 18, 'twinker' => 6, 'pvp' => 13, 'haendler' => 13, 'sammler' => 10, 'rollenspieler' => 8, 'gilde' => 17, 'instanz' => 15],
    'viel' => ['quester' => 8, 'twinker' => 6, 'pvp' => 20, 'haendler' => 14, 'sammler' => 12, 'rollenspieler' => 5, 'gilde' => 10, 'instanz' => 25],
    'twinker' => ['quester' => 10, 'twinker' => 55, 'pvp' => 8, 'haendler' => 6, 'sammler' => 6, 'rollenspieler' => 5, 'gilde' => 5, 'instanz' => 5],
    'abbrecher' => ['quester' => 35, 'twinker' => 10, 'pvp' => 10, 'haendler' => 8, 'sammler' => 10, 'rollenspieler' => 7, 'gilde' => 15, 'instanz' => 5],
];

// ---------------------------------------------------------------- Würfel-Listen (ohne Modell)
const SW_SPK_WORT = ['Brummbart', 'Krümel', 'Nebelfuchs', 'Eisenhuf', 'Mondhase', 'Kesselflicker', 'Waldschrat', 'Donnerkeil', 'Grummel',
    'Zwiebelritter', 'Pixelheld', 'Toastbrot', 'Schattenkatze', 'Nachteule', 'Rostbart', 'Glücksklee', 'Pfefferkorn', 'Flinkfuß', 'Dachs',
    'Igelchen', 'Schlafmütze', 'Spätschicht', 'Funkenflug', 'Sturmkind', 'Wolkenbruch', 'Kupferkessel', 'Heilfix', 'Manaflasche', 'Lootfee',
    'Wipeking', 'Afkönig', 'Tankstelle', 'Zuckerhut', 'Wurzelzwerg', 'Sockenmonster', 'Frostbeule', 'Honigdachs', 'Plüschbär', 'Krawallo',
    'Bratwurst', 'Nudelholz', 'Kaffeetasse', 'Brezel', 'Wühlmaus', 'Steinbeißer', 'Sumpfhuhn', 'Feuerkobold', 'Mampfred', 'Krawattenmann'];
const SW_SPK_RUF = [
    'm' => ['Bodo', 'Jojo', 'Mika', 'Ole', 'Finn', 'Benni', 'Kalle', 'Paule', 'Hannes', 'Momo', 'Tilo', 'Rudi', 'Jens', 'Matze', 'Basti', 'Flo', 'Kai', 'Jensi'],
    'w' => ['Leni', 'Kiki', 'Tessa', 'Jule', 'Lotte', 'Nele', 'Fritzi', 'Ronja', 'Uschi', 'Steffi', 'Anni', 'Sanne', 'Pia', 'Momo', 'Mika', 'Jojo', 'Flo'],
];
const SW_SPK_SILBE_A = ['Kir', 'Ash', 'Zor', 'Eli', 'Mor', 'Tha', 'Vel', 'Ryn', 'Dra', 'Ul', 'Nae', 'Syl', 'Gor', 'Fen', 'Lio', 'Kael', 'Bri', 'Tor'];
const SW_SPK_SILBE_B = ['ion', 'ara', 'eth', 'ox', 'ys', 'ani', 'el', 'or', 'wyn', 'ix', 'mir', 'dan', 'iel', 'ok', 'una'];
// Alltag in der zweiten Person, denn die Karte sagt „Du {alltag}.“
const SW_SPK_ALLTAG = [
    [16, 19, ['gehst noch zur Schule, Oberstufe', 'machst gerade eine Ausbildung im ersten Lehrjahr', 'gehst zur Berufsschule und jobbst nebenbei']],
    [20, 29, ['studierst Informatik', 'studierst auf Lehramt', 'machst eine Ausbildung zur Fachkraft für Lagerlogistik', 'arbeitest im Schichtdienst in der Pflege',
        'arbeitest im Einzelhandel', 'arbeitest als Koch in einem Restaurant', 'machst eine Ausbildung als Mechatroniker', 'arbeitest im IT-Support',
        'suchst gerade Arbeit', 'studierst Maschinenbau und jobbst im Lager', 'arbeitest im Callcenter']],
    [30, 45, ['arbeitest in Wechselschicht in einer Fabrik', 'arbeitest in der Krankenpflege', 'hast einen Bürojob in einer Versicherung',
        'bist Handwerksmeister mit eigener kleiner Firma', 'entwickelst Software', 'unterrichtest an einer Realschule', 'bist in Elternzeit mit einem kleinen Kind',
        'fährst LKW und bist oft die ganze Woche unterwegs', 'arbeitest als Erzieher in einer Kita', 'fährst Bus im Stadtverkehr', 'arbeitest in der Buchhaltung',
        'arbeitest im Rettungsdienst']],
    [46, 58, ['leitest eine Abteilung in einem Mittelständler', 'arbeitest als Hausmeister', 'bist Frührentner nach einem Bandscheibenvorfall', 'führst einen kleinen Hof',
        'arbeitest in der Buchhaltung', 'fährst Taxi, meist nachts', 'arbeitest in der Stadtverwaltung', 'bist Elektriker kurz vor der Rente']],
];
// Gegend => Gruß-/Dialektfärbung ('' = keine)
const SW_SPK_GEGEND = ['aus dem Ruhrpott' => 'ruhrpott', 'aus einem Dorf in Franken' => 'bayern', 'aus Hamburg' => 'norden', 'aus Leipzig' => 'sachsen',
    'aus dem Schwarzwald' => '', 'aus Berlin' => 'berlin', 'aus der Nähe von Wien' => 'oesterreich', 'aus Graz' => 'oesterreich', 'aus dem Allgäu' => 'bayern',
    'aus Ostfriesland' => 'norden', 'aus Köln' => 'koeln', 'aus einer Kleinstadt in Sachsen-Anhalt' => '', 'aus Zürich' => 'schweiz', 'aus Bern' => 'schweiz',
    'aus dem Saarland' => '', 'aus Dresden' => 'sachsen', 'aus München' => 'bayern', 'vom Bodensee' => '', 'aus der Eifel' => '', 'aus Rostock' => 'norden',
    'aus Kassel' => '', 'aus Tirol' => 'oesterreich', 'aus Bremen' => 'norden', 'aus dem Emsland' => 'norden', 'aus Mannheim' => '', 'aus Stuttgart' => '',
    'aus Nürnberg' => 'bayern', 'aus dem Sauerland' => '', 'aus Kiel' => 'norden', 'aus Frankfurt' => ''];
const SW_SPK_DIALEKT = [
    'ruhrpott' => 'Ab und zu rutscht dir Ruhrpott-Deutsch raus („wat“, „dat“, „Kollege“).',
    'bayern' => 'Du grüßt mit „Servus“ und sagst manchmal „passt scho“.',
    'norden' => 'Du grüßt mit „Moin“, egal zu welcher Uhrzeit, und machst nicht viele Worte.',
    'sachsen' => 'Ab und zu schreibst du sächsisch gefärbt („nu“, „ni“).',
    'berlin' => 'Du schreibst manchmal berlinerisch („ick“, „wat“, „jut“).',
    'oesterreich' => 'Du grüßt mit „Servus“ und sagst auch mal „oida“ oder „leiwand“.',
    'koeln' => 'Du bist rheinisch gut gelaunt und sagst gern „läuft“ oder „et hätt noch immer jot jejange“.',
    'schweiz' => 'Du grüßt mit „Grüezi“ oder „Hoi“ und schreibst „ss“ statt „ß“.',
];
const SW_SPK_MACKEN = ['rechnest alles in Gold um', 'hast eine Abneigung gegen Gnome und machst Witze darüber', 'entschuldigst dich ständig, auch wenn du nichts falsch gemacht hast',
    'kommentierst jeden Wipe mit einer Statistik', 'bist abergläubisch und hast Glücksrituale vor Bosskämpfen', 'redest gern über dein Essen',
    'vergisst ständig, deine Ausrüstung zu reparieren', 'bist sofort beleidigt, wenn jemand deine Klasse kritisiert', 'sammelst jeden grauen Gegenstand',
    'erzählst gern von deiner Katze', 'erzählst gern von deinem Hund', 'gähnst ständig, weil du zu wenig schläfst', 'zitierst gern alte Filme',
    'hast immer einen Spruch auf Lager', 'bist ungeduldig, wenn Gruppen lange brauchen', 'fragst nach jeder Quest, ob sie sich lohnt',
    'verläufst dich ständig und gibst das offen zu', 'hast Angst vor Spinnen, auch im Spiel', 'nennst Bosse bei Spitznamen', 'hasst Unterwasser-Quests',
    'feierst jeden Stufenaufstieg wie Weihnachten', 'beschwerst dich gern über Preise im Auktionshaus', 'liebst Angeln und redest zu viel darüber',
    'bist ein Ordnungsfanatiker mit sortierten Taschen', 'wechselst ständig die Meinung, welche Klasse die beste ist', 'erwähnst oft, dass früher alles schwerer war',
    'kennst jede Abkürzung und erklärst sie ungefragt', 'bist sehr hilfsbereit, aber manchmal aufdringlich', 'trinkst literweise Kaffee und erwähnst es',
    'hast immer Musik an und erzählst, was gerade läuft', 'bist ein schlechter Verlierer, aber ein großzügiger Gewinner', 'redest gern über das Wetter draußen',
    'bist schnell begeistert und genauso schnell wieder gelangweilt', 'misstraust jedem, der dich zu schnell anschreibt', 'bist stolz auf deine sparsame Spielweise',
    'machst gern Fotos (Screenshots) von schönen Orten', 'hast eine Schwäche für Reittiere', 'vergleichst alles mit Fußball'];
const SW_SPK_ANTRIEB = ['gold' => 'Gold', 'ruhm' => 'Ruhm', 'anerkennung' => 'Anerkennung', 'gemeinschaft' => 'Gemeinschaft', 'sammeln' => 'Sammeln', 'wettkampf' => 'Wettkampf', 'geschichte' => 'Geschichten'];

/** Gewichtete Wahl aus [wert => gewicht]. */
function sw_spk_wahl(array $gewichte) {
    $s = array_sum($gewichte);
    $r = mt_rand(1, max(1, (int) $s));
    foreach ($gewichte as $k => $g) { $r -= $g; if ($r <= 0) return $k; }
    return array_key_first($gewichte);
}

function sw_spk_eins(array $liste) {
    return $liste[mt_rand(0, count($liste) - 1)];
}

/** Ist dieser Nick frei? Nicht doppelt, kein Charaktername, kein Tavernenname, kein Anzeigename. */
function sw_spk_nick_frei(string $nick, array $vergeben): bool {
    if (isset($vergeben[mb_strtolower($nick)])) return false;
    if (sw_sp_rows('SELECT 1 FROM spieler WHERE nick = ' . sw_sp_q($nick) . ' LIMIT 1')) return false;
    if (function_exists('sw_lm_connect')) {
        $db = sw_lm_connect();
        if ($db) {
            $n = sw_lm_db_names();
            $hit = sw_lm_rows($db, "SELECT 1 FROM {$n['char']}.characters WHERE name = '" . mysqli_real_escape_string($db, $nick) . "' LIMIT 1");
            mysqli_close($db);
            if ($hit) return false;
        }
    }
    if (get_users(['meta_key' => 'sw_tav_name', 'meta_value' => $nick, 'fields' => 'ID', 'number' => 1])) return false;
    if (get_users(['search' => $nick, 'search_columns' => ['display_name', 'user_login'], 'fields' => 'ID', 'number' => 1])) return false;
    return true;
}

function sw_spk_nick(int $alter, string $geschlecht, array $vergeben): string {
    for ($i = 0; $i < 60; $i++) {
        $art = sw_spk_wahl(['wort' => 45, 'ruf' => 25, 'silbe' => 20, 'klein' => 10]);
        $jahr = sprintf('%02d', (2026 - $alter) % 100);
        switch ($art) {
            case 'wort': $n = sw_spk_eins(SW_SPK_WORT) . (mt_rand(0, 2) ? (mt_rand(0, 1) ? $jahr : (string) mt_rand(1, 99)) : ''); break;
            case 'ruf': $n = sw_spk_eins(SW_SPK_RUF[$geschlecht] ?? array_merge(...array_values(SW_SPK_RUF))) . (mt_rand(0, 1) ? $jahr : ''); break;
            case 'silbe': $n = sw_spk_eins(SW_SPK_SILBE_A) . sw_spk_eins(SW_SPK_SILBE_B) . (mt_rand(0, 3) ? '' : (string) mt_rand(1, 9)); break;
            default: $n = mb_strtolower(sw_spk_eins(SW_SPK_RUF[$geschlecht] ?? array_merge(...array_values(SW_SPK_RUF))) . sw_spk_eins(['', 'i', 'xx', 'x'])) . (mt_rand(0, 1) ? $jahr : '');
        }
        $n = mb_substr($n, 0, 24);
        if (mb_strlen($n) >= 3 && sw_spk_nick_frei($n, $vergeben)) return $n;
    }
    return 'Spieler' . mt_rand(1000, 99999);
}

/** Alle Würfelteile eines neuen Spielers (ohne Modell). */
function sw_spk_wuerfeln(string $typ, array $vergeben): array {
    $erf = sw_spk_wahl(SW_SPK_ERF_GEWICHT[$typ]);
    $stil = sw_spk_wahl(SW_SPK_STIL_GEWICHT[$typ]);
    $alter = $erf === 'veteran' ? mt_rand(26, 52) : ($erf === 'wiederkehrer' ? mt_rand(24, 50) : mt_rand(16, 44));
    if ($typ === 'viel' && mt_rand(0, 2) === 0) $alter = mt_rand(17, 26);
    $geschlecht = sw_spk_wahl(['m' => 68, 'w' => 30, 'd' => 2]);
    $alltag = 'lebst vom Ersparten';
    foreach (SW_SPK_ALLTAG as [$von, $bis, $liste]) if ($alter >= $von && $alter <= $bis) { $alltag = sw_spk_eins($liste); break; }
    $gegend = array_rand(SW_SPK_GEGEND);
    $dialekt = SW_SPK_GEGEND[$gegend] !== '' && mt_rand(0, 2) === 0 ? SW_SPK_GEGEND[$gegend] : '';
    $macken = (array) array_rand(array_flip(SW_SPK_MACKEN), mt_rand(1, 2));
    $schicht = str_contains($alltag, 'Schicht') || str_contains($alltag, 'nachts') || str_contains($alltag, 'Rettungsdienst') || str_contains($alltag, 'Pflege');
    $zeiten = [
        'gelegenheit' => ['ein paar Abende in der Woche, meist ab 20 Uhr', 'vor allem am Wochenende', 'mal hier, mal da, nie lange'],
        'stamm' => ['fast jeden Abend von 19 bis 23 Uhr', 'jeden Abend nach dem Essen, am Wochenende länger'],
        'viel' => ['jeden Tag viele Stunden, oft bis tief in die Nacht', 'nachmittags bis nachts, am Wochenende fast durchgehend'],
        'twinker' => ['fast jeden Abend, immer mit einem anderen Charakter', 'abends und am Wochenende'],
        'abbrecher' => ['unregelmäßig, mal ein langer Abend, dann tagelang nicht'],
    ][$typ];
    $zeit = $schicht ? 'je nach Schicht: mal vormittags, mal nachts, mal gar nicht' : sw_spk_eins($zeiten);
    $antriebe = SW_SPK_ANTRIEB;
    $gew = ['gold' => 3, 'ruhm' => 3, 'anerkennung' => 2, 'gemeinschaft' => 2, 'sammeln' => 2, 'wettkampf' => 2, 'geschichte' => 2];
    $plus = ['haendler' => 'gold', 'pvp' => 'wettkampf', 'sammler' => 'sammeln', 'gilde' => 'gemeinschaft', 'rollenspieler' => 'geschichte', 'quester' => 'geschichte', 'instanz' => 'ruhm', 'twinker' => 'sammeln'];
    $gew[$plus[$stil]] += 6;
    $a1 = sw_spk_wahl($gew); unset($gew[$a1]); $a2 = sw_spk_wahl($gew);
    $schreib = [
        'klein' => $alter < 30 ? (mt_rand(0, 1)) : (mt_rand(0, 4) === 0 ? 1 : 0),    // schreibt alles klein
        'tippfehler' => mt_rand(0, 3),                                                // 0 nie … 3 oft
        'abk' => $erf === 'neuling' ? mt_rand(0, 1) : mt_rand(0, 3),                  // kk, np, lol, afk, brb …
        'satz' => sw_spk_wahl(['kurz' => 45, 'mittel' => 40, 'lang' => 15]),
        'smiley' => mt_rand(0, 3),                                                    // Text-Smileys :D ^^ xD (nie Emojis)
        'ausruf' => mt_rand(0, 2),                                                    // !!! ???
    ];
    if ($stil === 'rollenspieler') { $schreib['klein'] = 0; $schreib['abk'] = min(1, $schreib['abk']); $schreib['satz'] = 'lang'; }
    $nick = sw_spk_nick($alter, $geschlecht, $vergeben);
    return ['typ' => $typ, 'stil' => $stil, 'erfahrung' => $erf, 'nick' => $nick, 'geschlecht' => $geschlecht, 'alter' => $alter,
        'alltag' => $alltag, 'gegend' => $gegend, 'dialekt' => $dialekt, 'macken' => array_values($macken), 'spielzeit' => $zeit,
        'antriebe' => [$a1, $a2], 'schreibstil' => $schreib];
}

/** Würfelteile → Sätze für den Prompt (Macken, Spielzeit, Antriebe, Schreibstil, Dialekt). */
function sw_spk_wuerfel_text(array $w): string {
    $s = $w['schreibstil'] ?? [];
    $t = [];
    if (!empty($s['klein'])) $t[] = 'Du schreibst fast alles klein.';
    $t[] = ['Du schreibst ordentlich und fast ohne Tippfehler.', 'Ab und zu vertippst du dich.', 'Du vertippst dich öfter und korrigierst selten.', 'Du tippst schnell und schlampig, Tippfehler sind normal.'][(int) ($s['tippfehler'] ?? 1)];
    $t[] = ['Abkürzungen nutzt du kaum.', 'Ab und zu nutzt du Abkürzungen wie kk oder afk.', 'Du nutzt gern Abkürzungen wie kk, np, lol, afk, brb.', 'Du schreibst voller Abkürzungen (kk, np, lol, afk, brb, ofc, imo).'][(int) ($s['abk'] ?? 1)];
    $t[] = ['kurz' => 'Deine Nachrichten sind kurz, oft nur ein paar Wörter.', 'mittel' => 'Du schreibst ein, zwei Sätze am Stück.', 'lang' => 'Du schreibst gern ausführlich in ganzen Sätzen.'][$s['satz'] ?? 'mittel'];
    $t[] = ['Smileys nutzt du nie.', 'Selten setzt du ein :) dahinter.', 'Du setzt gern :D oder ^^ dahinter.', 'Du hängst fast überall xD, :D oder ^^ an.'][(int) ($s['smiley'] ?? 1)] . ' Nie Emojis.';
    if ((int) ($s['ausruf'] ?? 0) === 2) $t[] = 'Wenn du dich aufregst oder freust, gibt es viele Ausrufezeichen!!!';
    if (!empty($w['dialekt']) && isset(SW_SPK_DIALEKT[$w['dialekt']])) $t[] = SW_SPK_DIALEKT[$w['dialekt']];
    $mak = $w['macken'] ?? [];
    $ant = array_map(fn($a) => SW_SPK_ANTRIEB[$a] ?? $a, $w['antriebe'] ?? []);
    return 'Deine Macken: du ' . implode(', und du ', $mak) . '. '
        . 'Du spielst ' . ($w['spielzeit'] ?? 'abends') . '. '
        . ($ant ? 'Am meisten treibt dich ' . implode(' und ', $ant) . ' an. ' : '')
        . 'So schreibst du im Chat: ' . implode(' ', $t);
}

/**
 * Kurzprofil für den Spieler-Block im Chat (SW-79, ~70–100 Token): wer, Spielweise, wie er redet (in der Rolle oder als Spieler),
 * Schreibstil, Macken. Steht in spieler.block_kopf; die Datenbankfunktion spieler_block setzt es vor jede Antwort.
 */
function sw_spk_kopf(array $w): string {
    $typ = ['gelegenheit' => 'Gelegenheitsspieler', 'stamm' => 'Stammspieler', 'viel' => 'Vielspieler', 'twinker' => 'Twinker mit vielen Charakteren',
        'abbrecher' => 'spielt erst seit kurzem und verliert schnell die Lust'][$w['typ'] ?? ''] ?? 'Spieler';
    $stil = ['quester' => 'liebt Quests und Erkunden', 'twinker' => 'probiert gern neue Klassen aus', 'pvp' => 'PvP und Belagerungen', 'haendler' => 'Handel, Berufe und Gold',
        'sammler' => 'sammelt Erfolge, Bestien und Reittiere', 'rollenspieler' => 'Rollenspieler', 'gilde' => 'Gildenmensch, hilft Neuen', 'instanz' => 'Instanzen und Raids'][$w['stil'] ?? ''] ?? '';
    $erf = ['neuling' => 'spielt WoW zum ersten Mal', 'veteran' => 'spielt WoW seit vielen Jahren', 'wiederkehrer' => 'ist nach langer Pause zurück'][$w['erfahrung'] ?? ''] ?? '';
    $rede = ($w['stil'] ?? '') === 'rollenspieler'
        ? 'Du spielst deine Figur in der Rolle (Charakterkarte); OOC nur in ((Klammern)), wenn dich jemand so anspricht.'
        : 'Im Chat redest du meist locker als Spieler (OOC), die Figur ist nur dein Charakter; Rollenspiel nur, wenn dein Gegenüber es tut.';
    $s = $w['schreibstil'] ?? [];
    $sch = array_filter([
        !empty($s['klein']) ? 'alles klein' : '',
        ['', 'ab und zu Tippfehler', 'öfter Tippfehler', 'viele Tippfehler'][(int) ($s['tippfehler'] ?? 0)] ?? '',
        ['', 'selten Abkürzungen', 'gern Abkürzungen (kk, lol, afk)', 'voller Abkürzungen'][(int) ($s['abk'] ?? 0)] ?? '',
        ['kurz' => 'kurze Nachrichten', 'mittel' => '', 'lang' => 'ganze Sätze'][$s['satz'] ?? 'mittel'] ?? '',
        ['', '', ':D und ^^', 'viele xD und :D'][(int) ($s['smiley'] ?? 0)] ?? '',
    ]);
    $dia = !empty($w['dialekt']) && isset(SW_SPK_DIALEKT[$w['dialekt']]) ? ' ' . SW_SPK_DIALEKT[$w['dialekt']] : '';
    return ($w['nick'] ?? '?') . ', ' . (int) ($w['alter'] ?? 0) . ', ' . ($w['gegend'] ?? '') . '; du ' . ($w['alltag'] ?? '') . '. '
        . trim("$typ, $stil, $erf", ', ') . '. ' . $rede
        . ($sch ? ' Schreibstil: ' . implode(', ', $sch) . ', nie Emojis.' : ' Nie Emojis.') . $dia
        . (!empty($w['macken']) ? ' Macke: du ' . $w['macken'][0] . '.' : '');
}

/** block_kopf für alle Spieler nachtragen, bei denen es fehlt (nach dem Umbau auf Version 3, neue Spieler setzt sw_spk_lauf). */
function sw_spk_kopf_alle(bool $alle = false): int {
    $n = 0;
    foreach (sw_sp_rows('SELECT id, wuerfel FROM spieler WHERE test = 0' . ($alle ? '' : ' AND block_kopf IS NULL')) as $r) {
        $w = json_decode((string) $r['wuerfel'], true);
        if (!is_array($w)) continue;
        if (sw_sp_exec('UPDATE spieler SET block_kopf = ' . sw_sp_q(sw_spk_kopf($w)) . ' WHERE id = ' . (int) $r['id'])) $n++;
    }
    return $n;
}

/** Platzhalter der Kern-Karte füllen. */
function sw_spk_einsetzen(string $karte, array $w): string {
    return strtr($karte, ['{nick}' => $w['nick'], '{alter}' => (string) $w['alter'], '{alltag}' => $w['alltag'], '{gegend}' => $w['gegend']]);
}

/** Vollständige Spieler-Karte für den Prompt: Kern-Karte + Würfelteile (+ laufende Teile kommen vom Aufrufer). */
function sw_spk_karte_text(array $spieler): string {
    $w = is_array($spieler['wuerfel'] ?? null) ? $spieler['wuerfel'] : (json_decode((string) ($spieler['wuerfel'] ?? ''), true) ?: []);
    return trim((string) ($spieler['karte'] ?? '')) . "\n\n" . sw_spk_wuerfel_text($w);
}

/** Main (meiste Spielzeit) und Twinks eines Kontos – laufend, nie in der Karte. */
function sw_sp_main(int $konto): array {
    if (!$konto || !function_exists('sw_lm_connect')) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT guid, name, race, class, level, totaltime, zone FROM {$n['char']}.characters
        WHERE account = $konto AND deleteDate IS NULL ORDER BY totaltime DESC, level DESC");
    mysqli_close($db);
    return ['main' => $rows[0] ?? null, 'twinks' => array_slice($rows, 1)];
}

// ---------------------------------------------------------------- Pool
function sw_spk_install(): void {
    sw_sp_exec("CREATE TABLE IF NOT EXISTS karten_pool (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        fach VARCHAR(48) NOT NULL COMMENT '<typ>-<stil>-<erfahrung>',
        text MEDIUMTEXT NOT NULL COMMENT 'Kern-Karte mit Platzhaltern {nick} {alter} {alltag} {gegend}',
        modell VARCHAR(64) NOT NULL DEFAULT '', seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        benutzt INT UNSIGNED NOT NULL DEFAULT 0, KEY idx_fach (fach)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Kartenpool der Spieler (SW-77), überlebt jedes Zurücksetzen'");
}

function sw_spk_warn(string $m): void {
    if (defined('WP_CLI') && WP_CLI) WP_CLI::warning($m); else error_log('[sw-spieler] ' . $m);
}
function sw_spk_log(string $m): void {
    if (defined('WP_CLI') && WP_CLI) WP_CLI::log($m);
}

const SW_SPK_SYSTEM = 'Du schreibst Spieler-Karten für einen deutschen World-of-Warcraft-Server. Eine Spieler-Karte beschreibt einen MENSCHEN, '
    . 'der World of Warcraft spielt – nicht seine Spielfigur – IMMER in der zweiten Person („Du bist …“, „du“, „dein“), nie in der Ich-Form. Sie wird später einem Sprachmodell gegeben, '
    . 'damit es als dieser Spieler denkt, handelt und im Chat schreibt. Schreibe auf Deutsch, lebendig, konkret und glaubwürdig, ohne Klischee-Übertreibung. '
    . 'Pflicht: Verwende die Platzhalter genau so, jeden mindestens einmal: {nick} (Spielername), {alter} (Lebensalter, nur so: „Du bist {alter} Jahre alt“ – '
    . 'nie als Spieldauer), {alltag} (Beruf oder Lebenslage in der Du-Form, nur so: „Du {alltag}.“), {gegend} (Herkunft mit Präposition, nur so: „Du kommst {gegend}.“). '
    . 'Nenne keinen anderen Wohnort, keine Stadt, kein Land und keinen Beruf außer über die Platzhalter. '
    . 'Verboten: echte Namen, echte Personen, Politik, Religion, Marken außer World of Warcraft, Charakternamen, Zahlen oder Regeln über den Server, '
    . 'eine bestimmte Erweiterung oder ein bestimmtes Zeitalter, Emojis, Markdown, Überschriften. '
    . 'Aufbau: 3 bis 4 kurze Absätze, zusammen 150 bis 230 Wörter (nicht mehr!): (1) wer du als Spieler bist und wie das Spiel in dein Leben passt; '
    . '(2) wie du spielst und was dich antreibt; (3) wie du mit anderen umgehst, in Gruppen, im Chat, was dich nervt und was dich freut; '
    . '(4) wie du denkst und redest, wann du locker außerhalb der Rolle plauderst und wie tief du deine Charaktere ausspielst. Nur der Kartentext.';

function sw_spk_prompt(string $fach, array $vorhanden): string {
    [$typ, $stil, $erf] = explode('-', $fach);
    $p = "Schreibe eine Spieler-Karte für dieses Fach:\n- Spielertyp: " . SW_SPK_TYP_TEXT[$typ] . "\n- Spielstil: " . SW_SPK_STIL_TEXT[$stil]
        . "\n- Erfahrung: " . SW_SPK_ERF_TEXT[$erf] . "\n";
    if ($vorhanden) {
        $p .= "\nEs gibt in diesem Fach schon Karten, die so anfangen – deine muss sich deutlich unterscheiden (anderes Temperament, andere Eigenheiten):\n";
        foreach ($vorhanden as $v) $p .= '- ' . mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $v)), 0, 160, ' …') . "\n";
    }
    return $p;
}

/** Prüft eine Kern-Karte: Länge, Platzhalter, keine Emojis/Markdown. Gibt den bereinigten Text oder '' zurück. */
function sw_spk_pruefen(string $t, string &$grund = ''): string {
    $t = trim(preg_replace('/^\s*#+.*$/mu', '', $t));
    $t = str_replace(['**', '__'], '', $t);
    $t = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '', $t);
    // Ich-Form statt zweiter Person: die Karte spricht den Spieler an („du“), sonst verwechselt das Modell später Karte und Rolle
    preg_match_all('/(?<!\p{L})(ich|mich|mir|mein\p{L}*)(?!\p{L})/iu', $t, $ich);
    preg_match_all('/(?<!\p{L})(du|dich|dir|dein\p{L}*)(?!\p{L})/iu', $t, $du);
    if (count($ich[0]) * 4 > count($du[0]) || preg_match('/(?<!\p{L})Ich bin(?!\p{L})/u', $t)) { $grund = 'Ich-Form'; return ''; }
    // „aus {gegend}“ / „von {gegend}“: der Platzhalter bringt die Präposition schon mit („aus Hamburg“, „vom Bodensee“)
    $t = preg_replace('/(?<!\p{L})(aus|von|vom|in|im)\s+(der\s+|dem\s+)?\{gegend\}/iu', '{gegend}', $t);
    // {alter} ist das Lebensalter – nicht Spieldauer; nur „{alter} Jahre alt“, „{alter}-jährig“, „mit {alter}“, „von {alter} Jahren“
    if (str_contains($t, '{alter}')) {
        $schlecht = preg_match('/seit\s+(etwa\s+|über\s+|fast\s+|ungefähr\s+|rund\s+)?\{alter\}|\{alter\}\s+Jahre(n)?\s+(lang|dabei|schon|im\s+Spiel)|(etwa|ungefähr|fast)\s+\{alter\}\s+Jahre(?!\s+alt)/u', $t);
        $gut = preg_match('/\{alter\}\s+Jahre(n)?\s+alt|\{alter\}-jährig|(?<!\p{L})mit\s+\{alter\}|(?<!\p{L})von\s+\{alter\}\s+Jahren/u', $t);
        if ($schlecht || !$gut) { $grund = '{alter} nicht als Lebensalter'; return ''; }
    }
    // fester Name statt {nick} („Du bist Elara, …“)
    if (preg_match_all('/(?<!\p{L})(Du bist|Du heißt|nennst dich)\s+(?!\{nick\})(\p{Lu}\p{Ll}+)(?=[,.]|\s+und|\s+–)/u', $t, $nm)) {
        foreach ($nm[2] as $wort) if (!in_array($wort, ['Teil', 'Mitglied', 'Spieler', 'Spielerin', 'Fan', 'Mensch', 'Familienvater', 'Familienmensch', 'Optimist', 'Perfektionist', 'Neuling', 'Veteran', 'Einzelgänger', 'Sammler', 'Händler'], true)) { $grund = "fester Name „{$wort}“"; return ''; }
    }
    // Herkunft und Wohnort nur über {gegend}; {alltag} nur als Satzteil nach „du“ („Du {alltag}.“, „und du {alltag}“)
    if (preg_match('/(?<!\p{L})(kommst|stammst)\s+(?!\{gegend\})(aus|vom|von)\b|(?<!\p{L})(wohnst|lebst)\s+(in|im|auf|bei)\s+(?!einer?\s+(Wohnung|WG|Haus))\p{Lu}/u', $t)) {
        $grund = 'Herkunft ohne Platzhalter'; return '';
    }
    if (preg_match_all('/\{alltag\}/u', $t) !== preg_match_all('/(?<!\p{L})du\s+\{alltag\}/iu', $t)) { $grund = '{alltag} nicht nach „du“'; return ''; }
    // feste Orte (Herkunft würfelt der Baukasten): keine Städte/Gegenden aus der Würfel-Liste im Text
    foreach (array_keys(SW_SPK_GEGEND) as $g) {
        $kern = preg_replace('/^(aus|vom)\s+(dem\s+|der\s+|einem\s+|einer\s+)?/u', '', $g);
        $kern = preg_replace('/^(Dorf|Kleinstadt) in /u', '', $kern);
        $kern = preg_replace('/^(der )?Nähe von /u', '', $kern);
        if (mb_strlen($kern) >= 4 && mb_stripos($t, $kern) !== false) { $grund = "fester Ort „{$kern}“"; return ''; }
    }
    // fehlende Platzhalter mit einem Satz ergänzen statt neu schreiben zu lassen (spart Aufrufe)
    $satz = ['{nick}' => 'Im Spiel nennst du dich {nick}.', '{alter}' => 'Du bist {alter} Jahre alt.', '{alltag}' => 'Im echten Leben: Du {alltag}.', '{gegend}' => 'Du kommst {gegend}.'];
    $fehlt = array_filter(array_keys($satz), fn($ph) => !str_contains($t, $ph));
    if (count($fehlt) > 2) { $grund = 'Platzhalter fehlen: ' . implode(' ', $fehlt); return ''; }
    if ($fehlt) $t = implode(' ', array_map(fn($ph) => $satz[$ph], $fehlt)) . ' ' . $t;
    $w = count(preg_split('/\s+/u', trim(strip_tags($t))));
    if ($w < 110 || $w > 400) { $grund = "$w Wörter"; return ''; }
    return $t;
}

/**
 * Schreibt bis zu $anzahl neue Kern-Karten für die angegebenen Fächer (je Fach höchstens SW_SPK_JE_FACH im Pool).
 * $bedarf: [fach => wie viele neue]. Gibt [fach => neue IDs] zurück.
 */
function sw_spk_pool_fuellen(array $bedarf, int $parallel = 6): array {
    $modell = sw_sp_modell();
    $auftraege = [];
    foreach ($bedarf as $fach => $n) {
        $vorh = array_map(fn($r) => $r['text'], sw_sp_rows('SELECT text FROM karten_pool WHERE fach = ' . sw_sp_q($fach) . ' ORDER BY id'));
        for ($i = 0; $i < $n; $i++) $auftraege[] = [$fach, $vorh];
    }
    $neu = [];
    foreach (array_chunk($auftraege, max(1, $parallel)) as $teil) {
        $bodies = [];
        foreach ($teil as $k => [$fach, $vorh]) {
            $bodies[$k] = ['model' => $modell, 'temperature' => 0.95, 'max_tokens' => 900, 'reasoning' => ['enabled' => false],
                'messages' => [['role' => 'system', 'content' => SW_SPK_SYSTEM], ['role' => 'user', 'content' => sw_spk_prompt($fach, $vorh)]]];
        }
        $antw = sw_spk_viele_roh($bodies);
        foreach ($teil as $k => [$fach]) {
            $j = $antw[$k] ?? null;
            if (!is_array($j) || is_wp_error($j)) { sw_spk_warn("Fach $fach: " . (is_wp_error($j) ? $j->get_error_message() : 'keine Antwort')); continue; }
            $u = $j['usage'] ?? [];
            sw_sp_kosten('karte', $modell, (int) ($u['prompt_tokens'] ?? 0), (int) ($u['completion_tokens'] ?? 0));
            $grund = '';
            $t = sw_spk_pruefen((string) ($j['choices'][0]['message']['content'] ?? ''), $grund);
            if ($t === '') { sw_spk_warn("Fach $fach: Karte verworfen ($grund)"); continue; }
            sw_sp_exec('INSERT INTO karten_pool (fach, text, modell) VALUES (' . sw_sp_q($fach) . ', ' . sw_sp_q($t) . ', ' . sw_sp_q($modell) . ')');
            $neu[$fach][] = (int) mysqli_insert_id(sw_sp_db());
        }
    }
    return $neu;
}

/**
 * Mehrere Anfragen gleichzeitig über die KI-Weiche (sw_or_basis), mit Kopf X-SW-Hintergrund: 1: Die Weiche wartet dann
 * KI_TIMEOUT_HINTERGRUND (240 s) statt 25 s und sperrt den Upstream bei einem Fehlschlag nicht für den Bot-Chat
 * (Staging 27.11.2026: lange v4-pro-Karten liefen in die 25 s und sperrten OpenRouter/Ollama 120 s für alle). Rohe Antwort mit usage.
 */
function sw_spk_viele_roh(array $bodies): array {
    $base = function_exists('sw_or_basis') ? sw_or_basis() : 'https://openrouter.ai/api/v1';
    $key = function_exists('sw_z_env') ? sw_z_env('OPENROUTER_API_KEY') : (string) getenv('OPENROUTER_API_KEY');
    if ($key === '') return array_map(fn() => new WP_Error('sw_spk', 'OPENROUTER_API_KEY fehlt'), $bodies);
    $h = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Spieler', 'X-SW-Hintergrund' => '1'];
    $out = array_fill_keys(array_keys($bodies), null);
    $reqs = [];
    foreach ($bodies as $k => $b) $reqs[$k] = ['url' => $base . '/chat/completions', 'type' => 'POST', 'headers' => $h, 'data' => wp_json_encode($b)];
    try {
        $res = \WpOrg\Requests\Requests::request_multiple($reqs, ['timeout' => 240, 'connect_timeout' => 20]);
    } catch (Throwable $e) {
        $res = [];
    }
    foreach ($bodies as $k => $b) {
        $r = $res[$k] ?? null;
        if (!$r instanceof \WpOrg\Requests\Response) { $out[$k] = new WP_Error('sw_spk', 'keine Verbindung'); continue; }
        $d = json_decode((string) $r->body, true);
        if ($r->status_code !== 200 || !is_array($d)) { $out[$k] = new WP_Error('sw_spk', 'HTTP ' . $r->status_code . ' ' . mb_substr((string) $r->body, 0, 200)); continue; }
        if (isset($d['usage']['cost'])) do_action('sw_z_kosten', (float) $d['usage']['cost'], (string) ($b['model'] ?? ''));
        $out[$k] = $d;
    }
    return $out;
}

/** Freie Karte eines Fachs (am wenigsten benutzt); ohne Karte im Fach: Nachbarfach (gleicher Typ+Stil, dann Stil, dann Typ, dann irgendeine). */
function sw_spk_karte_fuer(string $fach): ?array {
    [$typ, $stil, $erf] = explode('-', $fach);
    foreach ([sw_sp_q($fach), sw_sp_q("$typ-$stil-%"), sw_sp_q("%-$stil-%"), sw_sp_q("$typ-%"), "'%'"] as $i => $muster) {
        $op = $i === 0 ? '=' : 'LIKE';
        $r = sw_sp_rows("SELECT id, fach, text FROM karten_pool WHERE fach $op $muster ORDER BY benutzt, RAND() LIMIT 1");
        if ($r) return $r[0];
    }
    return null;
}

// ---------------------------------------------------------------- Ablauf
/**
 * Alle Bot-Konten bekommen einen Spieler: zuerst vorhandene ohne Konto zuteilen, dann neue würfeln, Karte aus dem Pool
 * (fehlt eine und kein --nur-pool: vom Modell schreiben lassen, höchstens $limit). Gibt eine Zusammenfassung zurück.
 */
/**
 * SW-730: Bot-Konten, die nach der Stunde null dazukommen (Zeitalterwechsel auf TBC: Draenei/Blutelfen, sw-erweiterung.sh
 * Phase 5), hatten keinen Spieler – die Zuteilung lief nur in der Stunde null. Der stündliche Hüter-Takt holt sie nach,
 * nur aus dem Kartenpool (0 Credits). Erst ab 1 Konto ohne Spieler, damit der Takt sonst nichts kostet.
 */
function sw_spk_nachzug(): void {
    $db = sw_lm_connect();
    if (!$db) return;
    $n = sw_lm_db_names();
    $ids = array_map(fn($r) => (int) $r['id'], sw_lm_rows($db, "SELECT id FROM {$n['auth']}.account WHERE UPPER(username) LIKE 'RNDBOT%'"));
    mysqli_close($db);
    if (!$ids) return;
    $haben = array_map(fn($r) => (int) $r['konto'], sw_sp_rows('SELECT konto FROM spieler WHERE konto IS NOT NULL'));
    $fehlen = count(array_diff($ids, $haben));
    if (!$fehlen) return;
    $e = sw_spk_lauf(true, 0, 1, false);
    error_log(sprintf('[sw-spieler] Nachzug: %d Bot-Konten ohne Spieler – %d zugeteilt, %d neu aus dem Pool%s', $fehlen,
        $e['zugeteilt'] ?? 0, $e['neu'] ?? 0, isset($e['fehler']) ? ' (' . $e['fehler'] . ')' : ''));
}
add_action('sw_sph_takt', 'sw_spk_nachzug', 5);   // vor dem Planen der Tagespläne (Priorität 10)

function sw_spk_lauf(bool $nurPool, int $limit, int $parallel, bool $trocken): array {
    sw_sp_install();
    sw_spk_install();
    $db = sw_lm_connect();
    if (!$db) return ['fehler' => 'Spieldatenbank nicht erreichbar'];
    $n = sw_lm_db_names();
    $hatTyp = (bool) sw_lm_rows($db, "SELECT 1 FROM information_schema.tables WHERE table_schema = " . "'" . trim($n['char'], '`') . "' AND table_name = 'sw_bot_spieler'");
    $konten = sw_lm_rows($db, "SELECT a.id, " . ($hatTyp ? 'IFNULL(s.typ, 0)' : '0') . " typ, COUNT(c.guid) chars
        FROM {$n['auth']}.account a LEFT JOIN {$n['char']}.characters c ON c.account = a.id
        " . ($hatTyp ? "LEFT JOIN {$n['char']}.sw_bot_spieler s ON s.account = a.id" : '') . "
        WHERE UPPER(a.username) LIKE 'RNDBOT%' GROUP BY a.id, typ ORDER BY a.id");
    mysqli_close($db);
    $haben = [];
    foreach (sw_sp_rows('SELECT konto FROM spieler WHERE konto IS NOT NULL') as $r) $haben[(int) $r['konto']] = 1;
    $frei = sw_sp_rows('SELECT id, typ FROM spieler WHERE konto IS NULL AND test = 0 ORDER BY aktiv DESC, id');
    $erg = ['konten' => count($konten), 'hatten' => count($haben), 'zugeteilt' => 0, 'neu' => 0, 'karten_neu' => 0, 'faecher' => []];

    // 1. Zuteilen (nach Stunde null ohne Zurücksetzen): gleicher Typ bevorzugt
    $offen = [];
    foreach ($konten as $k) {
        if (isset($haben[(int) $k['id']])) continue;
        $typ = (int) $k['typ'] ?: (int) sw_spk_wahl(SW_SPK_TYP_ANTEIL);
        $treffer = null;
        foreach ($frei as $i => $f) if ((int) $f['typ'] === $typ) { $treffer = $i; break; }
        if ($treffer === null && $frei) $treffer = array_key_first($frei);
        if ($treffer !== null) {
            if (!$trocken) {
                sw_sp_exec('UPDATE spieler SET konto = ' . (int) $k['id'] . ', aktiv = 1 WHERE id = ' . (int) $frei[$treffer]['id']);
                // Gewohnheiten ziehen mit um: Playerbots 0046 loggt das neue Konto nach dem Typ des Spielers ein
                $spTyp = (int) $frei[$treffer]['typ'];
                if ($hatTyp && $spTyp >= 1 && $spTyp <= 5 && ($cdb = sw_lm_connect())) {
                    @mysqli_query($cdb, "UPDATE {$n['char']}.sw_bot_spieler SET typ = $spTyp WHERE account = " . (int) $k['id']);
                    mysqli_close($cdb);
                }
            }
            unset($frei[$treffer]);
            $erg['zugeteilt']++;
            continue;
        }
        $offen[] = ['konto' => (int) $k['id'], 'typ' => $typ];
    }

    // 2. Neue Spieler würfeln
    $vergeben = [];
    $neu = [];
    foreach ($offen as $o) {
        $w = sw_spk_wuerfeln(SW_SPK_TYP[$o['typ']] ?? 'gelegenheit', $vergeben);
        $vergeben[mb_strtolower($w['nick'])] = 1;
        $fach = $w['typ'] . '-' . $w['stil'] . '-' . $w['erfahrung'];
        $neu[] = $o + ['w' => $w, 'fach' => $fach];
        $erg['faecher'][$fach] = ($erg['faecher'][$fach] ?? 0) + 1;
    }

    // 3. Pool: je Fach so viele Karten, wie Spieler hineinkommen (höchstens SW_SPK_JE_FACH)
    if (!$nurPool && !$trocken && $neu) {
        $bedarf = [];
        foreach ($erg['faecher'] as $fach => $anz) {
            $da = (int) (sw_sp_rows('SELECT COUNT(*) n FROM karten_pool WHERE fach = ' . sw_sp_q($fach))[0]['n'] ?? 0);
            $soll = min(SW_SPK_JE_FACH, $anz + (int) (sw_sp_rows('SELECT COUNT(*) n FROM spieler WHERE karte_fach = ' . sw_sp_q($fach))[0]['n'] ?? 0));
            if ($soll > $da) $bedarf[$fach] = $soll - $da;
        }
        arsort($bedarf);
        if ($limit > 0) {
            $rest = $limit; $b2 = [];
            foreach ($bedarf as $f => $x) { if ($rest <= 0) break; $b2[$f] = min($x, $rest); $rest -= $b2[$f]; }
            $bedarf = $b2;
        }
        if ($bedarf) {
            sw_spk_log('Pool: ' . array_sum($bedarf) . ' neue Kern-Karten für ' . count($bedarf) . ' Fächer werden geschrieben …');
            foreach (sw_spk_pool_fuellen($bedarf, $parallel) as $ids) $erg['karten_neu'] += count($ids);
        }
    }

    // 4. Spieler anlegen
    foreach ($neu as $x) {
        $karte = sw_spk_karte_fuer($x['fach']);
        if (!$karte) { sw_spk_warn('Kein Pool-Eintrag für ' . $x['fach'] . ' – Konto ' . $x['konto'] . ' bleibt ohne Spieler'); continue; }
        if ($trocken) { $erg['neu']++; continue; }
        $w = $x['w'] + ['karte_id' => (int) $karte['id'], 'karte_fach' => $karte['fach']];
        $ok = sw_sp_exec('INSERT INTO spieler (konto, nick, typ, aktiv, karte_fach, karte, wuerfel, block_kopf, welt_seit) VALUES (' . $x['konto'] . ', ' . sw_sp_q($w['nick']) . ', '
            . $x['typ'] . ', 1, ' . sw_sp_q($x['fach']) . ', ' . sw_sp_q(sw_spk_einsetzen((string) $karte['text'], $w)) . ', '
            . sw_sp_q(wp_json_encode($w, JSON_UNESCAPED_UNICODE)) . ', ' . sw_sp_q(sw_spk_kopf($w)) . ', ' . sw_sp_welt() . ')');
        if ($ok) {
            sw_sp_exec('UPDATE karten_pool SET benutzt = benutzt + 1 WHERE id = ' . (int) $karte['id']);
            $erg['neu']++;
        }
    }
    return $erg;
}

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Spieler für alle Bot-Konten: zuteilen, würfeln, Kern-Karte aus dem Pool.
     * ## OPTIONS
     * [--nur-pool]
     * : Kein Modell – fehlt eine Karte im Fach, kommt eine aus dem Nachbarfach.
     * [--limit=<n>]
     * : Höchstens so viele neue Kern-Karten schreiben lassen (0 = so viele wie nötig).
     * [--parallel=<n>]
     * : Gleichzeitige Anfragen an OpenRouter.
     * [--trocken]
     * : Nur zählen, nichts schreiben.
     */
    WP_CLI::add_command('sw-spieler karten', function ($args, $assoc) {
        $e = sw_spk_lauf(!empty($assoc['nur-pool']), (int) ($assoc['limit'] ?? 0), (int) ($assoc['parallel'] ?? 6), !empty($assoc['trocken']));
        if (isset($e['fehler'])) WP_CLI::error($e['fehler']);
        WP_CLI::success(sprintf('%d Bot-Konten: %d hatten schon einen Spieler, %d zugeteilt, %d neu (%d Fächer), %d neue Pool-Karten.',
            $e['konten'], $e['hatten'], $e['zugeteilt'], $e['neu'], count($e['faecher']), $e['karten_neu']));
    });

    /** Einen Spieler mit voller Karte zeigen. <nick|id> */
    WP_CLI::add_command('sw-spieler zeige', function ($args) {
        $a = (string) ($args[0] ?? '');
        $r = sw_sp_rows('SELECT * FROM spieler WHERE ' . (ctype_digit($a) ? 'id = ' . (int) $a : 'nick = ' . sw_sp_q($a)));
        if (!$r) WP_CLI::error('Kein Spieler ' . $a);
        $s = $r[0];
        $m = sw_sp_main((int) $s['konto']);
        WP_CLI::log("#{$s['id']} {$s['nick']} · Konto {$s['konto']} · Fach {$s['karte_fach']}" . (!empty($m['main']) ? " · Main {$m['main']['name']} (Stufe {$m['main']['level']}), " . count($m['twinks']) . ' Twinks' : '') . "\n");
        WP_CLI::log(sw_spk_karte_text($s));
    });

    /** Pool-Übersicht: Fächer, Karten, Nutzung. */
    WP_CLI::add_command('sw-spieler pool', function () {
        sw_spk_install();
        foreach (sw_sp_rows('SELECT fach, COUNT(*) karten, SUM(benutzt) benutzt FROM karten_pool GROUP BY fach ORDER BY fach') as $r) {
            WP_CLI::log(sprintf('  %-30s %d Karten, %d× vergeben', $r['fach'], (int) $r['karten'], (int) $r['benutzt']));
        }
        $k = sw_sp_rows("SELECT SUM(aufrufe) a, SUM(token_ein) e, SUM(token_aus) o FROM kosten WHERE funktion = 'karte'")[0] ?? [];
        WP_CLI::log(sprintf('Kosten bisher: %d Aufrufe, %d Token ein, %d Token aus', (int) ($k['a'] ?? 0), (int) ($k['e'] ?? 0), (int) ($k['o'] ?? 0)));
    });
}
