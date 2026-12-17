<?php
/*
 * Plugin Name: Silberwacht – Bildarchiv der Zeitungen
 * Description: Bilder wiederverwenden statt neu malen. Jedes Zeitungsbild trägt Schlagworte (Post-Meta _sw_ba_tag, je Schlagwort eine Zeile):
 *   geschichte:<key>, kreatur:<entry>, familie:<Wolf…>, typ:<Wildtier…>, motiv:<harpyie…>, stadt:<Name>, ort:<Gebiet>, art:<Geschichtenart>,
 *   fraktion:<Allianz|Horde>, bot:<guid>. Vor jedem neuen KI-Bild fragt die Zeitung sw_ba_suchen(): gleiche Geschichte/Kreatur/Stadt →
 *   „Archivbild“, passende Kategorie aus dem Bildvorrat → „Symbolbild“; erst wenn nichts passt, wird gemalt und das neue Bild hier eingetragen.
 *   Bildvorrat: SW_BA_VORRAT (≈ 40 gestochene Standardszenen), erzeugt NACHTS (Cron sw_ba_nacht 03:00, höchstens SW_BA_PRO_NACHT je Nacht,
 *   eigenes Monatsbudget CMS_ARCHIV_BUDGET, Standard 1,50 $), Modell CMS_ARCHIV_IMAGE_MODEL (Gemini 3.1 Flash-Lite, 3,4 ct).
 *   Rückblick: sw_ba_rueckblick() liefert die Ausgabe von vor einer Woche / einem Monat (Titel, Bild, Link) – kostet nichts.
 * WP-CLI: wp sw-bildarchiv vorrat [--max=<n>] | liste | suche <schlagwort>... | nachtragen | leerbilder | paket
 */
defined('ABSPATH') || exit;

/** Basis der OpenAI-kompatiblen KI-Schnittstelle (wie sw-zeitung.php): OpenRouter, in Staging lokales Ollama. */
if (!function_exists('sw_or_basis')) {
    function sw_or_basis(): string { $v = getenv('SW_OPENROUTER_BASE'); return rtrim(($v !== false && $v !== '') ? $v : 'https://openrouter.ai/api/v1', '/'); }
}

const SW_BA_PRO_NACHT = 10;
const SW_BA_STIL = ' Style: 19th-century newspaper wood engraving / copper engraving: black engraved lines, hatching and cross-hatching on white paper, tones only from line density; natural proportions, not a cartoon, not a painting. One or two thin watercolour hand-tint accents (blood-red, fire, magic or banners). No text, no letters, no frame. World of Warcraft setting.';
// Gewicht je Schlagwort-Art; Subjekt-Arten (mindestens eine muss passen)
const SW_BA_GEWICHT = ['figur' => 10, 'volk' => 4, 'erweiterung' => 1, 'geschichte' => 12, 'bot' => 12, 'kreatur' => 9, 'stadt' => 8, 'motiv' => 7, 'familie' => 6, 'typ' => 3, 'art' => 3, 'ort' => 2, 'fraktion' => 1];
const SW_BA_SUBJEKT = ['figur', 'volk', 'geschichte', 'bot', 'kreatur', 'stadt', 'motiv', 'familie', 'typ', 'art'];
const SW_BA_FAMILIE = [1 => 'Wolf', 2 => 'Raubkatze', 3 => 'Spinne', 4 => 'Bär', 5 => 'Eber', 6 => 'Krokilisk', 7 => 'Aasvogel', 8 => 'Krebs', 9 => 'Gorilla',
    11 => 'Raptor', 12 => 'Weitschreiter', 20 => 'Skorpid', 21 => 'Schildkröte', 24 => 'Fledermaus', 25 => 'Hyäne', 26 => 'Eule', 27 => 'Windnatter'];
const SW_BA_TYP = [1 => 'Wildtier', 2 => 'Drachkin', 3 => 'Dämon', 4 => 'Elementar', 5 => 'Riese', 6 => 'Untoter', 7 => 'Humanoider', 9 => 'Mechanisch'];
// Motive aus dem Kreaturnamen (deutsch)
const SW_BA_MOTIV = ['harpyie' => '/harpyie|sichelschwinge/iu', 'gnoll' => '/gnoll/iu', 'kobold' => '/kobold/iu', 'murloc' => '/murloc/iu', 'zentaur' => '/zentaur|kolkar|galak|magram|gelkis/iu',
    'stacheleber' => '/stacheleber|borstennacken|klingenmähne|klingenmaehne|klingenhauer|totenkopf/iu', 'oger' => '/oger/iu', 'troll' => '/troll|dunkelspeer|blutskalp|schädelspalter/iu',
    'satyr' => '/satyr/iu', 'naga' => '/naga|sirene/iu', 'trogg' => '/trogg/iu', 'furbolg' => '/furbolg|holzschlundfeste|totenwald/iu', 'bandit' => '/defias|syndikat|bandit|räuber|wegelagerer/iu',
    'scharlach' => '/scharlachrot/iu', 'skelett' => '/skelett|ghul|verseucht|seuchen|knochen/iu'];
const SW_BA_MOTIV_NAME = ['harpyie' => 'Harpyie', 'gnoll' => 'Gnoll', 'kobold' => 'Kobold', 'murloc' => 'Murloc', 'zentaur' => 'Zentaur', 'stacheleber' => 'Stacheleber',
    'oger' => 'Oger', 'troll' => 'Troll', 'satyr' => 'Satyr', 'naga' => 'Naga', 'trogg' => 'Trogg', 'furbolg' => 'Furbolg', 'bandit' => 'Bandit (Mensch)',
    'scharlach' => 'Scharlachroter Kreuzzug (Mensch)', 'skelett' => 'Untoter'];
const SW_BA_STAEDTE = ['Sturmwind' => 'Allianz', 'Eisenschmiede' => 'Allianz', 'Darnassus' => 'Allianz', 'Die Exodar' => 'Allianz',
    'Orgrimmar' => 'Horde', 'Unterstadt' => 'Horde', 'Donnerfels' => 'Horde', 'Silbermond' => 'Horde'];

// key => [Schlagworte, Szene (englisch)]
const SW_BA_VORRAT = [
    'wolf' => [['familie:Wolf', 'typ:Wildtier'], 'a pack of grey wolves surrounding a lone traveller on a forest road at dusk'],
    'raubkatze' => [['familie:Raubkatze', 'typ:Wildtier'], 'a huge panther stalking a hunter through dense jungle undergrowth'],
    'spinne' => [['familie:Spinne', 'typ:Wildtier'], 'giant spiders descending on threads onto a frightened adventurer in a dark web-covered forest'],
    'baer' => [['familie:Bär', 'typ:Wildtier'], 'an enormous bear rearing up on its hind legs before a terrified woodcutter in a pine forest'],
    'eber' => [['familie:Eber', 'typ:Wildtier'], 'a furious wild boar charging a stumbling adventurer across a field'],
    'krokilisk' => [['familie:Krokilisk', 'typ:Wildtier'], 'a crocolisk lunging from swamp water at a traveller on a wooden walkway'],
    'aasvogel' => [['familie:Aasvogel', 'typ:Wildtier'], 'vultures circling and landing beside a fallen adventurer in a scorched desert'],
    'krebs' => [['familie:Krebs', 'typ:Wildtier'], 'giant crabs scuttling out of the surf towards a fisherman on a rocky beach'],
    'gorilla' => [['familie:Gorilla', 'typ:Wildtier'], 'a massive gorilla beating its chest on a jungle ridge above fleeing explorers'],
    'raptor' => [['familie:Raptor', 'typ:Wildtier'], 'a pack of raptors chasing an adventurer across dry grassland'],
    'weitschreiter' => [['familie:Weitschreiter', 'typ:Wildtier'], 'long-legged tallstriders kicking at a hunter on a savanna'],
    'skorpid' => [['familie:Skorpid', 'typ:Wildtier'], 'giant scorpids rising from the desert sand around a lost caravan'],
    'harpyie' => [['motiv:harpyie', 'typ:Humanoider'], 'winged harpies with feathered arms and talons diving from cliffs onto travellers in a rocky mountain pass'],
    'gnoll' => [['motiv:gnoll', 'typ:Humanoider'], 'a band of hyena-headed gnolls raiding a farmstead at night with torches'],
    'kobold' => [['motiv:kobold', 'typ:Humanoider'], 'candle-helmeted kobolds swarming out of a mine tunnel at a miner'],
    'murloc' => [['motiv:murloc', 'typ:Humanoider'], 'gurgling murlocs leaping out of a lake at a fisherman on the shore'],
    'zentaur' => [['motiv:zentaur', 'typ:Humanoider'], 'centaur raiders charging across a dusty plain with spears and bows'],
    'stacheleber' => [['motiv:stacheleber', 'typ:Humanoider'], 'quillboar warriors with spiky backs ambushing a traveller among giant thorny brambles'],
    'oger' => [['motiv:oger', 'typ:Humanoider'], 'a two-headed ogre swinging a huge club at small adventurers in a rocky valley'],
    'troll' => [['motiv:troll', 'typ:Humanoider'], 'jungle trolls with tusks and spears springing an ambush near an overgrown ruined temple'],
    'satyr' => [['motiv:satyr', 'typ:Dämon'], 'goat-legged satyrs lurking in a corrupted burning forest'],
    'naga' => [['motiv:naga', 'typ:Humanoider'], 'serpent-tailed naga rising from the sea beside sunken ruins'],
    'bandit' => [['motiv:bandit', 'typ:Humanoider'], 'masked bandits in red bandanas ambushing a merchant cart on a country road'],
    'scharlach' => [['motiv:scharlach', 'typ:Humanoider'], 'zealous crusaders in red tabards guarding a monastery gate in a grim plagued land'],
    'skelett' => [['motiv:skelett', 'typ:Untoter'], 'skeletons and ghouls rising from a graveyard at night under a pale moon'],
    'untot' => [['typ:Untoter'], 'shambling undead creatures emerging from a misty haunted forest'],
    'daemon' => [['typ:Dämon'], 'a hulking demon with horns and fel flames stepping out of a burning portal'],
    'elementar' => [['typ:Elementar'], 'a towering rock elemental and a fire elemental awakening in a volcanic gorge'],
    'drache' => [['typ:Drachkin'], 'dragon whelps swooping over a mountain cave entrance, a great dragon silhouette behind'],
    'riese' => [['typ:Riese'], 'a giant striding over hills, small adventurers fleeing between its feet'],
    'belagerung-allianz' => [['art:Belagerung', 'fraktion:Allianz'], 'Horde warriors under red banners with the black Horde emblem storming the white stone walls and gate of a human capital city'],
    'belagerung-horde' => [['art:Belagerung', 'fraktion:Horde'], 'Alliance soldiers under blue banners with a golden lion assaulting the spiked iron and wood walls of an orcish capital in a red canyon'],
    'arathibecken' => [['art:Kämpfe zwischen den Fraktionen', 'ort:Arathibecken'], 'Alliance and Horde fighters clashing for a farmstead and a mill on green hills, blue lion banners against red Horde banners'],
    'schlucht' => [['art:Kämpfe zwischen den Fraktionen', 'ort:Kriegshymnenschlucht'], 'Alliance and Horde fighters chasing a flag carrier through a forested gulch between two wooden fortresses'],
    'arena' => [['art:Arena'], 'two small teams of gladiators duelling in a round stone arena before a cheering crowd of goblins'],
    'boss' => [['art:Große Aufgabe erfüllt', 'art:Boss'], 'a small group of heroes facing an enormous boss monster in a torch-lit dungeon hall'],
    'markt' => [['art:Markt', 'motiv:markt'], 'a grinning goblin auctioneer with a gavel before a crowded market hall full of crates and gold coins'],
    'pech' => [['art:Pechsträhne'], 'the ghost of an unlucky adventurer sitting dejected beside an angelic spirit healer in a graveyard'],
    'kopfgeld' => [['art:Kopfgeldjäger', 'art:Nemesis'], 'a grim bounty hunter nailing a wanted poster of a monster to a wooden notice board in a village'],
    'david' => [['art:David gegen Goliath'], 'a tiny gnome warrior standing triumphantly over a fallen giant ogre'],
    'weitgereist' => [['art:Weitgereist'], 'a lone traveller with a heavy backpack walking a long road through changing landscapes towards distant mountains'],
    'senkrechtstarter' => [['art:Senkrechtstarter'], 'a young hero raising a sword triumphantly on a hilltop at sunrise'],
    'gesichtet' => [['art:Unterwegs gesichtet'], 'an adventurer resting at a campfire by the roadside, pack animal grazing nearby'],
];

// ---------------------------------------------------------------- Schlagworte
/** Schlagworte zu einer Geschichte aus sw_z_geschichten (Kreatur, Familie, Typ, Motiv, Stadt, Ort, Art, Fraktion). */
function sw_ba_tags_fuer_geschichte(array $g): array {
    $t = [];
    if (!empty($g['key'])) $t[] = 'geschichte:' . $g['key'];
    if (!empty($g['art'])) $t[] = 'art:' . $g['art'];
    $f = (array) ($g['fakten'] ?? []);
    $ort = (string) ($g['ort_'] ?? ($f['ort'] ?? ''));
    if ($ort !== '') $t[] = 'ort:' . $ort;
    if (!empty($g['fraktion']) && in_array($g['fraktion'], ['Allianz', 'Horde'], true)) $t[] = 'fraktion:' . $g['fraktion'];
    $stadt = function_exists('sw_so_de') ? sw_so_de((string) ($f['stadt'] ?? '')) : (string) ($f['stadt'] ?? '');
    if ($stadt !== '') { $t[] = 'stadt:' . $stadt; if (isset(SW_BA_STAEDTE[$stadt])) $t[] = 'fraktion:' . SW_BA_STAEDTE[$stadt]; }
    $name = (string) ($f['gegner'] ?? $f['name'] ?? '');
    if (preg_match('/^(?:gegner|nemesis|rare):(\d+)$/', (string) ($g['key'] ?? ''), $m)) $t = array_merge($t, sw_ba_tags_fuer_kreatur((int) $m[1]));
    foreach (SW_BA_MOTIV as $mot => $rx) if ($name !== '' && preg_match($rx, $name)) $t[] = 'motiv:' . $mot;
    return array_values(array_unique($t));
}

/** Wer ist die Kreatur? Typ, Familie, deutscher Titel („Kundschafter der Allianz“), Motive – aus creature_template. */
function sw_ba_kreatur_info(int $entry): array {
    static $cache = [];
    if (isset($cache[$entry])) return $cache[$entry];
    $i = ['typ' => '', 'familie' => '', 'titel' => '', 'motive' => [], 'fraktion' => ''];
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        $r = sw_lm_rows($db, "SELECT t.type, t.family, t.subname, COALESCE(NULLIF(l.Name, ''), t.name) AS name, l.Title FROM {$n['world']}.creature_template t
            LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE' WHERE t.entry = $entry");
        if ($r) {
            $i['typ'] = SW_BA_TYP[(int) $r[0]['type']] ?? '';
            $i['familie'] = SW_BA_FAMILIE[(int) $r[0]['family']] ?? '';
            $i['titel'] = trim((string) ($r[0]['Title'] ?: ''));
            // Wer ist das? Name, Titel und – falls vorhanden – die Selbstbeschreibung im Almanach bis zur Ortsangabe
            // (Hauptmann Stumpfhauer heißt weder „Stacheleber“ noch steht es im Titel; im Almanach: „ein seltener Klingenhauer-Hauptmann der Schlachtwache“)
            $wer = (string) $r[0]['name'] . ' ' . $i['titel'];
            $alm = sw_lm_rows($db, "SELECT text FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND id = $entry")[0]['text'] ?? '';
            if (preg_match('/# Hintergrund\R[^\n]*? ist (?:ein|eine|einer|der|die|das) ([^.,\n]*?)(?= (?:in|im|auf|am|an|bei|aus|von|nahe|unter|über)\b|[.,\n]|$)/u', (string) $alm, $am)) $wer .= ' ' . $am[1];
            foreach (SW_BA_MOTIV as $mot => $rx) if (preg_match($rx, $wer)) $i['motive'][] = $mot;
            $sub = $i['titel'] . ' ' . (string) $r[0]['subname'];
            $i['fraktion'] = preg_match('/allianz|alliance/iu', $sub) ? 'Allianz' : (preg_match('/horde/iu', $sub) ? 'Horde' : '');
        }
        mysqli_close($db);
    }
    return $cache[$entry] = $i;
}

function sw_ba_tags_fuer_kreatur(int $entry): array {
    $i = sw_ba_kreatur_info($entry);
    $t = ['kreatur:' . $entry];
    if ($i['typ'] !== '') $t[] = 'typ:' . $i['typ'];
    if ($i['familie'] !== '') $t[] = 'familie:' . $i['familie'];
    foreach ($i['motive'] as $m) $t[] = 'motiv:' . $m;
    return $t;
}

/** Gegner-Geschichten bekommen eine Beschreibung aus der Datenbank, damit Text und Bild nicht raten („Kundschafter der Allianz, Humanoider“). */
function sw_ba_geschichte_anreichern(array $g): array {
    if (!preg_match('/^(?:gegner|nemesis|rare):(\d+)$/', (string) ($g['key'] ?? ''), $m)) return $g;
    $i = sw_ba_kreatur_info((int) $m[1]);
    $wer = $i['titel'] !== '' ? $i['titel'] : ($i['familie'] !== '' ? $i['familie'] : $i['typ']);   // Titel genügt („Kundschafter der Allianz“)
    if ($wer !== '') $g['fakten']['gegner_ist'] = $wer;
    if ($i['motive']) $g['fakten']['gegner_kreaturart'] = SW_BA_MOTIV_NAME[$i['motive'][0]] ?? $i['motive'][0];
    if ($i['fraktion'] !== '') $g['fakten']['gegner_gehoert_zu'] = $i['fraktion'];
    return $g;
}

// ---------------------------------------------------------------- Archiv
/** Bild ins Archiv eintragen. $quelle: vorrat | build | sonntag | kurier | kunst (fremde Kunst mit Erlaubnis, z. B. Wei Wang – Urheber in _sw_ba[urheber]) | upload (eingesandt, features/bildhochladen.php) */
function sw_ba_registrieren(int $att, array $tags, string $quelle, string $beschreibung = ''): void {
    if (!$att) return;
    delete_post_meta($att, '_sw_ba_tag');
    foreach (array_unique(array_filter($tags)) as $t) add_post_meta($att, '_sw_ba_tag', (string) $t);
    update_post_meta($att, '_sw_ba', ['quelle' => $quelle, 'beschreibung' => $beschreibung, 'erstellt' => time()]);
}

function sw_ba_benutzt(int $att): void {
    update_post_meta($att, '_sw_ba_zuletzt', time());
    update_post_meta($att, '_sw_ba_anzahl', (int) get_post_meta($att, '_sw_ba_anzahl', true) + 1);
}

/**
 * Bestes passendes Archivbild. $o: sperre_tage (nicht wieder, wenn kürzlich benutzt; gleiche Geschichte/Bot ausgenommen),
 * min (Mindestpunkte), quelle (nur diese Quellen), ohne (Anhang-IDs ausschließen).
 * Ergebnis: ['id', 'punkte', 'art' => 'archiv'|'symbol', 'datum'] oder null.
 */
function sw_ba_suchen(array $tags, array $o = []): ?array {
    $tags = array_values(array_unique(array_filter($tags)));
    if (!$tags) return null;
    global $wpdb;
    $in = implode(',', array_fill(0, count($tags), '%s'));
    $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag' AND meta_value IN ($in)", ...$tags), ARRAY_A);
    $treffer = [];
    foreach ($rows as $r) $treffer[(int) $r['post_id']][] = (string) $r['meta_value'];
    $sperre = (int) ($o['sperre_tage'] ?? 10) * DAY_IN_SECONDS;
    $best = null;
    foreach ($treffer as $id => $passend) {
        if (in_array($id, (array) ($o['ohne'] ?? []), true) || get_post_status($id) === false) continue;
        $meta = (array) get_post_meta($id, '_sw_ba', true);
        if (!empty($o['quelle']) && !in_array($meta['quelle'] ?? '', (array) $o['quelle'], true)) continue;
        if (in_array($meta['quelle'] ?? '', ['kunst', 'upload', 'leer'], true) && !in_array($meta['quelle'], (array) ($o['quelle'] ?? []), true)) continue;   // fremde Kunst und Eingesandtes nur auf ausdrücklichen Wunsch
        $punkte = 0; $subjekt = false; $genau = false;
        foreach ($passend as $t) {
            $art = strstr($t, ':', true);
            $punkte += SW_BA_GEWICHT[$art] ?? 0;
            if (in_array($art, SW_BA_SUBJEKT, true)) $subjekt = true;
            if (in_array($art, ['geschichte', 'bot', 'kreatur', 'stadt'], true)) $genau = true;
        }
        if (!$subjekt || $punkte < (int) ($o['min'] ?? 5)) continue;
        if (!$genau) {   // zeigt das Bild ein bestimmtes Wesen (Kobolde, Wölfe …), muss es auch in der Geschichte vorkommen – „Humanoider“ allein holte am 24.11. Kobolde für einen Stacheleber
            $wesen = array_filter((array) get_post_meta($id, '_sw_ba_tag'), fn($t) => str_starts_with((string) $t, 'familie:')
                || (str_starts_with((string) $t, 'motiv:') && isset(SW_BA_MOTIV[substr((string) $t, 6)])));
            if ($wesen && !array_intersect($wesen, $tags)) continue;
        }
        $zuletzt = (int) get_post_meta($id, '_sw_ba_zuletzt', true);
        if (!$genau && $zuletzt && time() - $zuletzt < $sperre) continue;        // Symbolbilder nicht zu oft hintereinander
        if ($genau && $zuletzt && time() - $zuletzt < DAY_IN_SECONDS) continue;  // dasselbe Bild nicht an zwei Tagen in Folge
        $punkte -= min(4, (int) get_post_meta($id, '_sw_ba_anzahl', true));    // oft benutzte leicht abwerten
        if (!$best || $punkte > $best['punkte']) {
            $best = ['id' => $id, 'punkte' => $punkte, 'art' => $genau && ($meta['quelle'] ?? '') !== 'vorrat' ? 'archiv' : 'symbol',
                'datum' => (int) ($meta['erstellt'] ?? 0)];
        }
    }
    return $best;
}

/** Bildunterschrift-Zusatz für wiederverwendete Bilder. */
function sw_ba_vermerk(?array $t): string {
    if (!$t) return '';
    return $t['art'] === 'archiv' ? 'Archivbild' . ($t['datum'] ? ' vom ' . wp_date('j. F', (int) $t['datum']) : '') : 'Symbolbild aus dem Archiv';
}

// ---------------------------------------------------------------- Bildvorrat (nachts)
function sw_ba_kosten_rest(): float {
    $k = (array) get_option('sw_ba_kosten', []);
    return (float) (function_exists('sw_so_env') ? sw_so_env('CMS_ARCHIV_BUDGET', '1.5') : '1.5') - (float) ($k[wp_date('Y-m')] ?? 0);
}

/** Bis zu $max fehlende Vorratsbilder erzeugen (gleichzeitig in Fünfergruppen). */
function sw_ba_vorrat_fuellen(int $max = SW_BA_PRO_NACHT, ?callable $log = null): array {
    $have = (array) get_option('sw_ba_vorrat', []);
    $fehlt = [];
    foreach (SW_BA_VORRAT as $k => $_) if (empty($have[$k]) || get_post_status((int) $have[$k]) === false) $fehlt[] = $k;
    $fehlt = array_slice($fehlt, 0, $max);
    $neu = 0;
    $modell = function_exists('sw_so_env') ? sw_so_env('CMS_ARCHIV_IMAGE_MODEL', 'google/gemini-3.1-flash-lite-image') : 'google/gemini-3.1-flash-lite-image';
    foreach (array_chunk($fehlt, 5) as $gruppe) {
        if (sw_ba_kosten_rest() < 0.04 * count($gruppe)) { if ($log) $log('Archiv-Budget dieses Monats erreicht.'); break; }
        $auf = [];
        foreach ($gruppe as $k) $auf[$k] = [$modell, '3:2', [['type' => 'text', 'text' => 'Newspaper illustration: ' . SW_BA_VORRAT[$k][1] . '.' . SW_BA_STIL]]];
        foreach (sw_ba_bilder($auf) as $k => $img) {
            if (is_wp_error($img)) { if ($log) $log("$k: " . $img->get_error_message()); continue; }
            if (function_exists('sw_z_ohne_rand')) $img = sw_z_ohne_rand($img);
            if (imagesx($img) > 1000) $img = imagescale($img, 1000, (int) round(imagesy($img) * 1000 / imagesx($img)), IMG_BICUBIC);
            $id = sw_z_gd_to_media($img, 'Zeitungsarchiv Vorrat ' . $k, 86);
            if (is_wp_error($id)) continue;
            sw_ba_registrieren((int) $id, SW_BA_VORRAT[$k][0], 'vorrat', SW_BA_VORRAT[$k][1]);
            $have[$k] = (int) $id;
            update_option('sw_ba_vorrat', $have, false);
            $neu++;
            if ($log) $log("Vorrat $k: Anhang $id");
        }
    }
    return ['neu' => $neu, 'fehlen' => count(SW_BA_VORRAT) - count(array_filter($have))];
}

/** Bildaufträge gleichzeitig (eigenes Kostenbuch sw_ba_kosten, zählt nicht ins Zeitungsbudget). */
function sw_ba_bilder(array $auftraege): array {
    $key = function_exists('sw_so_env') ? sw_so_env('OPENROUTER_API_KEY') : (string) getenv('OPENROUTER_API_KEY');
    if ($key === '') return array_map(fn() => new WP_Error('sw_ba', 'OPENROUTER_API_KEY fehlt.'), $auftraege);
    $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Zeitungsarchiv'];
    $reqs = [];
    foreach ($auftraege as $k => [$model, $ar, $content]) {
        $reqs[$k] = ['url' => sw_or_basis() . '/chat/completions', 'type' => 'POST', 'headers' => $headers,
            'data' => wp_json_encode(['model' => $model, 'modalities' => ['image', 'text'], 'image_config' => ['aspect_ratio' => $ar], 'messages' => [['role' => 'user', 'content' => $content]]])];
    }
    try { $res = \WpOrg\Requests\Requests::request_multiple($reqs, ['timeout' => 300, 'connect_timeout' => 20]); }
    catch (Throwable $e) { return array_map(fn() => new WP_Error('sw_ba', $e->getMessage()), $auftraege); }
    $out = [];
    foreach ($auftraege as $k => $_) {
        $r = $res[$k] ?? null;
        if (!$r instanceof \WpOrg\Requests\Response || $r->status_code !== 200) { $out[$k] = new WP_Error('sw_ba', 'HTTP ' . ($r instanceof \WpOrg\Requests\Response ? $r->status_code : 'Fehler')); continue; }
        $j = json_decode($r->body, true);
        if (isset($j['usage']['cost'])) {
            $kk = (array) get_option('sw_ba_kosten', []);
            $kk[wp_date('Y-m')] = round(($kk[wp_date('Y-m')] ?? 0) + (float) $j['usage']['cost'], 4);
            update_option('sw_ba_kosten', array_slice($kk, -12, null, true), false);
        }
        $url = $j['choices'][0]['message']['images'][0]['image_url']['url'] ?? '';
        $img = preg_match('#^data:image/\w+;base64,(.+)$#s', $url, $m) ? @imagecreatefromstring(base64_decode($m[1])) : false;
        $out[$k] = $img ?: new WP_Error('sw_ba', 'Kein Bild in der Antwort.');
    }
    return $out;
}

add_action('init', function () {
    if (!wp_next_scheduled('sw_ba_nacht')) {
        $t = new DateTime('today 03:00', wp_timezone());
        if ($t->getTimestamp() <= time()) $t->modify('+1 day');
        wp_schedule_event($t->getTimestamp(), 'daily', 'sw_ba_nacht');
    }
});
add_action('sw_ba_nacht', function () {
    try { sw_ba_vorrat_fuellen(SW_BA_PRO_NACHT); } catch (Throwable $e) { error_log('[sw-bildarchiv] Nacht: ' . $e->getMessage()); }
    if (sw_ba_erkennen_stufe() !== 'aus') try { foreach (sw_ba_ohne_erkennung(SW_BA_ERKENNEN_PRO_NACHT) as $id) sw_ba_erkennen($id); } catch (Throwable $e) { error_log('[sw-bildarchiv] Erkennung: ' . $e->getMessage()); }
});

// ---------------------------------------------------------------- Bilderkennung für Zeitungsstiche (SW-760)
/** Zeitungsstiche kommen mit Schlagworten aus ihrer Geschichte (meist intern: geschichte:, bot:, art:). Die Bilderkennung der
 *  eingesandten Bilder (features/bildhochladen.php) ergänzt die sichtbaren (Erweiterung, Volk, Klasse, Ort, Motiv …) und einen
 *  deutschen Titel. Nachts höchstens SW_BA_ERKENNEN_PRO_NACHT, nur wenn der Schalter stich-erkennung nicht „aus“ ist (beta wie an:
 *  ein Nachtlauf hat keinen Spieler); von Hand jederzeit: wp sw-bildarchiv erkennen. Erledigt = _sw_ba[erkannt]. */
const SW_BA_ERKENNEN_QUELLEN = ['vorrat', 'build', 'sonntag', 'kurier'];
const SW_BA_ERKENNEN_PRO_NACHT = 30;
const SW_BA_ERKENNEN_SCHALTER = 'stich-erkennung';

/** Stufe des Schalters (aus/beta/an); legt die Zeile beim ersten Mal mit „aus“ an. Ohne Tabelle: aus. */
function sw_ba_erkennen_stufe(): string {
    global $wpdb;
    $alt = $wpdb->suppress_errors(true);
    $wpdb->query($wpdb->prepare('INSERT IGNORE INTO acore_auth.sw_schalter (name, stufe, ticket, beschreibung, von) VALUES (%s, %s, %s, %s, %s)',
        SW_BA_ERKENNEN_SCHALTER, 'aus', 'SW-760', 'Bildarchiv: Zeitungsstiche nachts durch die Bilderkennung schicken', 'Website'));
    $stufe = (string) $wpdb->get_var($wpdb->prepare('SELECT stufe FROM acore_auth.sw_schalter WHERE name = %s', SW_BA_ERKENNEN_SCHALTER));
    $wpdb->suppress_errors($alt);
    return in_array($stufe, ['beta', 'an'], true) ? $stufe : 'aus';
}

/** Zeitungsstiche ohne Erkennung, älteste zuerst ($max 0 = alle). */
function sw_ba_ohne_erkennung(int $max = 0): array {
    global $wpdb;
    $aus = [];
    foreach ($wpdb->get_col("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag' ORDER BY post_id") as $id) {
        $m = (array) get_post_meta((int) $id, '_sw_ba', true);
        if (!in_array((string) ($m['quelle'] ?? ''), SW_BA_ERKENNEN_QUELLEN, true) || !empty($m['erkannt'])) continue;
        $aus[] = (int) $id;
        if ($max && count($aus) >= $max) break;
    }
    return $aus;
}

/** Werte einer Schlagwort-Art aus geprüften Quellen (Konzeptkunst, Einsendungen) – nicht aus Zeitungsstichen, die sich sonst selbst bestätigen. */
function sw_ba_gepruefte_werte(string $art): array {
    static $c = [];
    if (isset($c[$art])) return $c[$art];
    global $wpdb;
    $w = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT t.meta_value FROM {$wpdb->postmeta} t JOIN {$wpdb->postmeta} q ON q.post_id = t.post_id AND q.meta_key = '_sw_ba'
        WHERE t.meta_key = '_sw_ba_tag' AND t.meta_value LIKE %s AND (q.meta_value LIKE %s OR q.meta_value LIKE %s)", $art . ':%', '%"kunst"%', '%"upload"%'));
    $aus = [];
    foreach ($w as $v) $aus[mb_strtolower(substr($v, strlen($art) + 1))] = substr($v, strlen($art) + 1);
    return $c[$art] = $aus;
}

/** Zeitungsstiche sind gemalte Allerweltsszenen: das Modell erfindet dort gern Figuren („Krieger“, „Reisender“), Orte („Wald“)
 *  und Völker („Allianz“). Bleiben darf nur, was die Wissensdatenbank oder geprüfte Archivbilder kennen; keine Bildart. */
const SW_BA_KEIN_WESEN = ['mensch', 'menschen', 'ritter', 'reiter', 'reisender', 'abenteurer', 'held', 'soldat', 'händler', 'mann', 'frau', 'monster', 'holzfäller'];
// Deutsche Namensteile → englisch, wie sie in der (englischen) Bild-Anweisung stehen
const SW_BA_NAME_EN = ['höllschrei' => 'hellscream', 'sturmgrimm' => 'stormrage', 'prachtmeer' => 'proudmoore', 'lichkönig' => 'lich king', 'frostgram' => 'frostmourne',
    'windläufer' => 'windrunner', 'sonnenwanderer' => 'sunstrider', 'todesschwinge' => 'deathwing', 'bluthuf' => 'bloodhoof', 'graumähne' => 'greymane', 'aschenbringer' => 'ashbringer'];
const SW_BA_HOECHSTENS = ['wesen' => 3, 'volk' => 3, 'klasse' => 2, 'motiv' => 4, 'ort' => 2, 'stadt' => 1];

/** Steht der Name (oder ein Teil ab 4 Zeichen, auch auf Englisch) in der Bild-Anweisung? */
function sw_ba_genannt(string $name, string $anweisung): bool {
    if ($anweisung === '') return false;
    $a = mb_strtolower($anweisung);
    foreach (preg_split('/[\s\-]+/u', mb_strtolower($name)) as $teil) {
        if (mb_strlen($teil) < 4 || in_array($teil, ['der', 'die', 'das'], true)) continue;
        if (str_contains($a, $teil) || (isset(SW_BA_NAME_EN[$teil]) && str_contains($a, SW_BA_NAME_EN[$teil]))) return true;
    }
    return false;
}

function sw_ba_stich_filter(array $tags, string $anweisung = ''): array {
    $wert = fn($t) => substr($t, strpos($t, ':') + 1);
    $namen = $orte = [];
    foreach ($tags as $t) {
        if (str_starts_with($t, 'figur:')) $namen[] = $wert($t);
        if (str_starts_with($t, 'ort:') || str_starts_with($t, 'stadt:')) $orte[] = $wert($t);
    }
    $wdb = function_exists('sw_bh_wdb_namen') ? sw_bh_wdb_namen($namen, $orte, []) : ['n' => [], 'g' => []];
    $klassen = array_map('mb_strtolower', defined('SW_BH_KLASSEN') ? SW_BH_KLASSEN : []);
    $voelker = sw_ba_gepruefte_werte('volk') + ['orc' => 'Ork'];
    $geraten = in_array('ortsicher:geraten', $tags, true);
    $aus = $zahl = [];
    foreach ($tags as $t) {
        [$art] = explode(':', $t, 2);
        $v = $wert($t); $k = mb_strtolower($v);
        if ($art === 'bildart') continue;
        // Ein Stich zeigt eine benannte Figur oder Sache nur, wenn die Bild-Anweisung sie nennt; sonst hat das Modell sie dazugedichtet
        if (($art === 'figur' || $art === 'gegenstand') && !sw_ba_genannt($v, $anweisung)) continue;
        if ($art === 'figur' && !isset($wdb['n'][$k]) && !isset(sw_ba_gepruefte_werte('figur')[$k])) continue;
        if (($art === 'ort' || $art === 'stadt') && $geraten && !sw_ba_genannt($v, $anweisung)) continue;
        if ($art === 'ort' && !isset($wdb['g'][$k]) && !isset(sw_ba_gepruefte_werte('ort')[$k])) continue;
        if (isset(SW_BA_HOECHSTENS[$art]) && ($zahl[$art] = ($zahl[$art] ?? 0) + 1) > SW_BA_HOECHSTENS[$art]) continue;
        if ($art === 'volk') { if (!isset($voelker[$k])) continue; $t = 'volk:' . $voelker[$k]; }
        if ($art === 'wesen' && (in_array($k, $klassen, true) || in_array($k, SW_BA_KEIN_WESEN, true))) continue;
        // Kreatur/Motiv, das nur Volk oder Fraktion wiederholt (wesen:Ork, motiv:orks, motiv:allianz)
        $stamm = preg_replace('/(en|e|s|n)$/u', '', $k);
        if (($art === 'wesen' || $art === 'motiv') && (in_array($k, ['allianz', 'horde'], true) || isset($voelker[$k]) || isset($voelker[$stamm])
            || in_array($stamm, ['ork', 'orc', 'troll', 'tauren', 'zwerg', 'gnom', 'elf', 'untot', 'mensch'], true))) continue;
        $aus[] = $t;
    }
    if (!array_filter($aus, fn($t) => str_starts_with($t, 'ort:') || str_starts_with($t, 'stadt:'))) $aus = array_filter($aus, fn($t) => !str_starts_with($t, 'ortsicher:'));
    return array_values(array_unique($aus));
}

/** Erkennung für ein Archivbild nachholen. Vorhandene Schlagworte bleiben, neue kommen gefiltert dazu (sw_ba_stich_filter);
 *  ihre Liste steht in _sw_ba[erkannt_tags], ein neuer Lauf ersetzt sie.
 *  Ergebnis: Liste der neuen Schlagworte oder WP_Error. */
function sw_ba_erkennen(int $att) {
    if (!function_exists('sw_bh_erkennen') || !function_exists('sw_bh_schlagworte')) return new WP_Error('sw_ba', 'Bilderkennung (bildhochladen) nicht geladen');
    $pfad = get_attached_file($att);
    if (!$pfad || !is_file($pfad)) return new WP_Error('sw_ba', 'Bilddatei fehlt');
    $ed = wp_get_image_editor($pfad);
    if (is_wp_error($ed)) return $ed;
    $ed->resize(1024, 1024);
    $tmp = wp_tempnam('sw-ba');
    $s = $ed->save($tmp . '.jpg', 'image/jpeg');
    @unlink($tmp);
    if (is_wp_error($s)) return $s;
    $b64 = base64_encode((string) file_get_contents($s['path']));
    @unlink($s['path']);

    $m = (array) get_post_meta($att, '_sw_ba', true);
    $hinweis = 'Gestochenes Bild aus der Zeitung des Servers' . (($m['beschreibung'] ?? '') !== '' ? '; Bild-Anweisung: ' . $m['beschreibung'] : '');
    $e = sw_bh_erkennen($b64, null, mb_substr($hinweis, 0, 300), false);
    if (is_wp_error($e)) return $e;

    foreach ((array) ($m['erkannt_tags'] ?? []) as $t) delete_post_meta($att, '_sw_ba_tag', $t);   // neu erkennen: alte Ergänzung zuerst weg
    $alt = get_post_meta($att, '_sw_ba_tag');
    $neu = array_values(array_diff(sw_ba_stich_filter(sw_bh_schlagworte($e), (string) ($m['beschreibung'] ?? '')), $alt));
    foreach ($neu as $t) add_post_meta($att, '_sw_ba_tag', $t);
    $titel = mb_substr(trim(wp_strip_all_tags((string) ($e['titel'] ?? ''))), 0, 90);
    update_post_meta($att, '_sw_ba', ['titel' => $titel, 'zeigt' => mb_substr(trim((string) ($e['zeigt'] ?? '')), 0, 300),
        'erkannt' => time(), 'erkannt_tags' => $neu, 'modell' => (string) ($e['_modell'] ?? '')] + $m);
    if ($titel !== '' && !get_post_meta($att, '_wp_attachment_image_alt', true)) update_post_meta($att, '_wp_attachment_image_alt', $titel);
    delete_transient('sw_ba_galerie');
    return $neu;
}

// ---------------------------------------------------------------- Platzhalterbilder der leeren Seiten (SW-4)
/** Bilder aus theme-sw/features/leer/ (features/_leer.php) stehen auch im Archiv: je Datei ein Anhang (quelle leer).
 *  Schlagworte aus dem Dateinamen <thema>[-fassung…].jpg; die Zeitung nimmt sie nicht als Symbolbild (sw_ba_suchen). */
const SW_BA_LEER_FASSUNG = [
    'allianz' => ['Allianz', ['fraktion:Allianz']], 'horde' => ['Horde', ['fraktion:Horde']],
    'tbc' => ['Burning Crusade', ['erweiterung:The Burning Crusade']], 'wotlk' => ['Wrath of the Lich King', ['erweiterung:Wrath of the Lich King']],
    'sturmwind' => ['Sturmwind', ['stadt:Sturmwind', 'fraktion:Allianz']], 'eisenschmiede' => ['Eisenschmiede', ['stadt:Eisenschmiede', 'fraktion:Allianz']],
    'darnassus' => ['Darnassus', ['stadt:Darnassus', 'fraktion:Allianz']], 'exodar' => ['Die Exodar', ['stadt:Die Exodar', 'fraktion:Allianz']],
    'orgrimmar' => ['Orgrimmar', ['stadt:Orgrimmar', 'fraktion:Horde']], 'unterstadt' => ['Unterstadt', ['stadt:Unterstadt', 'fraktion:Horde']],
    'donnerfels' => ['Donnerfels', ['stadt:Donnerfels', 'fraktion:Horde']], 'silbermond' => ['Silbermond', ['stadt:Silbermond', 'fraktion:Horde']],
    'menschen' => ['Menschen', ['volk:Mensch', 'fraktion:Allianz']], 'zwerge' => ['Zwerge', ['volk:Zwerg', 'fraktion:Allianz']],
    'nachtelfen' => ['Nachtelfen', ['volk:Nachtelf', 'fraktion:Allianz']], 'nachtelf' => ['Nachtelfen', ['volk:Nachtelf', 'fraktion:Allianz']],
    'gnome' => ['Gnome', ['volk:Gnom', 'fraktion:Allianz']], 'draenei' => ['Draenei', ['volk:Draenei', 'fraktion:Allianz']],
    'orcs' => ['Orcs', ['volk:Ork', 'fraktion:Horde']], 'untote' => ['Untote', ['volk:Untoter', 'fraktion:Horde']],
    'tauren' => ['Tauren', ['volk:Tauren', 'fraktion:Horde']], 'trolle' => ['Trolle', ['volk:Troll', 'fraktion:Horde']],
    'blutelfen' => ['Blutelfen', ['volk:Blutelf', 'fraktion:Horde']],
];

/** Name der Seite zu einem Thema (Funktionsname, sonst das Thema mit großem Anfangsbuchstaben). */
function sw_ba_leer_seite(string $thema): string {
    if (defined('SW_SW_FEATURES')) {
        foreach (SW_SW_FEATURES as $slug => $f) if ($slug === $thema || $f[3] === $thema) return (string) $f[0];
    }
    return ['zeitung' => 'Azeroth-Kurier', 'build' => 'Azeroth-Build', 'krug' => 'Gasthaus', 'turnier' => 'Wochenturnier', 'held' => 'Ohne Helden', 'postfach' => 'Postfach', 'briefe' => 'Bot-Post'][$thema] ?? ucfirst($thema);
}

/** Archiv mit dem Ordner abgleichen: neue Bilder eintragen, geänderte ersetzen, entfernte löschen. Ergebnis [neu, ersetzt, entfernt]. */
function sw_ba_leer_abgleich(?callable $log = null): array {
    $dir = get_stylesheet_directory() . '/features/leer';
    $dateien = glob($dir . '/*.jpg') ?: [];
    global $wpdb;
    $da = [];   // Dateiname => [Anhang, md5]
    foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_leer'", ARRAY_A) as $r) {
        $da[(string) $r['meta_value']] = [(int) $r['post_id'], (string) get_post_meta((int) $r['post_id'], '_sw_ba_leer_md5', true)];
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $themen = function_exists('sw_leer_themen') ? sw_leer_themen() : [];
    $n = ['neu' => 0, 'ersetzt' => 0, 'entfernt' => 0];
    $gesehen = [];
    foreach ($dateien as $f) {
        $name = basename($f);
        $gesehen[$name] = true;
        $md5 = (string) md5_file($f);
        if (isset($da[$name]) && $da[$name][1] === $md5 && get_post_status($da[$name][0]) !== false) continue;
        if (isset($da[$name])) { wp_delete_attachment($da[$name][0], true); $n['ersetzt']++; } else { $n['neu']++; }
        $teile = explode('-', basename($name, '.jpg'));
        $thema = array_shift($teile);
        $tags = ['bildart:Gemälde'];
        $fassung = [];
        $erw = 'Classic';
        foreach ($teile as $t) {
            if (!isset(SW_BA_LEER_FASSUNG[$t])) continue;
            [$wort, $tt] = SW_BA_LEER_FASSUNG[$t];
            $fassung[] = $wort;
            foreach ($tt as $x) {
                if (str_starts_with($x, 'erweiterung:')) $erw = substr($x, 12); else $tags[] = $x;
            }
        }
        $tags[] = 'erweiterung:' . $erw;
        $titel = 'Leere Seite: ' . sw_ba_leer_seite($thema) . ($fassung ? ' – ' . implode(', ', array_unique($fassung)) : '');
        $tmp = wp_tempnam($name);
        copy($f, $tmp);
        $id = media_handle_sideload(['name' => 'leer-' . $name, 'tmp_name' => $tmp], 0, $titel);
        if (is_wp_error($id)) { @unlink($tmp); if ($log) $log('Fehler ' . $name . ': ' . $id->get_error_message()); continue; }
        sw_ba_registrieren((int) $id, $tags, 'leer', (string) ($themen[$thema]['titel'] ?? ''));
        update_post_meta((int) $id, '_sw_ba_leer', $name);
        update_post_meta((int) $id, '_sw_ba_leer_md5', $md5);
        if ($log) $log($name . ' → ' . $id . ' (' . implode(' ', $tags) . ')');
    }
    foreach ($da as $name => [$id]) {
        if (isset($gesehen[$name])) continue;
        wp_delete_attachment($id, true);
        $n['entfernt']++;
    }
    if (array_sum($n)) delete_transient('sw_ba_galerie');
    update_option('sw_ba_leer_sig', sw_ba_leer_sig(), false);
    return $n;
}

function sw_ba_leer_sig(): string {
    $s = '';
    foreach (glob(get_stylesheet_directory() . '/features/leer/*.jpg') ?: [] as $f) $s .= basename($f) . ':' . filesize($f) . ':' . filemtime($f) . ';';
    return md5($s);
}

// Höchstens alle 10 Minuten nachsehen, ob sich der Ordner geändert hat; abgeglichen wird dann im Hintergrund (WP-Cron).
add_action('init', function () {
    if (get_transient('sw_ba_leer_pruef')) return;
    set_transient('sw_ba_leer_pruef', 1, 10 * MINUTE_IN_SECONDS);
    if (get_option('sw_ba_leer_sig') !== sw_ba_leer_sig() && !wp_next_scheduled('sw_ba_leer')) wp_schedule_single_event(time(), 'sw_ba_leer');
});
add_action('sw_ba_leer', function () {
    try { sw_ba_leer_abgleich(); } catch (Throwable $e) { error_log('[sw-bildarchiv] Platzhalterbilder: ' . $e->getMessage()); }
});

// ---------------------------------------------------------------- Bilderpaket aus der Storage Box
/**
 * Der Verwalter (Aufgabe bildarchiv) holt das Bilderpaket nach /srv/bildarchiv und setzt zuletzt die Marke .fertig (Summe des Manifests).
 * Hier wird es in die Medienbibliothek eingespielt: je Bild ein Anhang mit Schlagworten und allen Metadaten aus dem Manifest, wiedererkannt
 * an der SHA-256 (_sw_ba_paket); schon vorhandene Bilder werden übersprungen. Höchstens SW_BA_PAKET_PRO_LAUF je Lauf, der Rest im nächsten.
 */
const SW_BA_PAKET_DIR = '/srv/bildarchiv';
const SW_BA_PAKET_PRO_LAUF = 25;

/** Marke des Verwalters, wenn das Paket vollständig und geprüft da ist; sonst null. */
function sw_ba_paket_marke(): ?array {
    $f = SW_BA_PAKET_DIR . '/.fertig';
    $m = is_readable($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($m) && !empty($m['manifest_sha256']) && is_readable(SW_BA_PAKET_DIR . '/manifest.json') ? $m : null;
}

/** Spielt bis zu $max neue Bilder des Pakets ein. Ergebnis: paket (gibt es eins), neu, vorhanden, offen (noch zu tun), fehler. */
function sw_ba_paket_import(int $max = SW_BA_PAKET_PRO_LAUF, ?callable $log = null): array {
    $n = ['paket' => false, 'neu' => 0, 'vorhanden' => 0, 'offen' => 0, 'fehler' => 0];
    $log = $log ?? function ($m) {};
    $marke = sw_ba_paket_marke();
    if (!$marke) return $n;
    $n['paket'] = true;
    $mf = SW_BA_PAKET_DIR . '/manifest.json';
    $man = json_decode((string) file_get_contents($mf), true);
    if (hash_file('sha256', $mf) !== $marke['manifest_sha256'] || !is_array($man) || ($man['format'] ?? 0) !== 1 || !is_array($man['bilder'] ?? null)) {
        $log('Manifest passt nicht zur Marke oder hat ein unbekanntes Format (lädt der Verwalter gerade?)');
        $n['fehler']++;
        return $n;
    }
    global $wpdb;
    $da = array_flip($wpdb->get_col("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_paket'"));
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    foreach ($man['bilder'] as $b) {
        $sha = (string) ($b['sha256'] ?? '');
        if (isset($da[$sha])) { $n['vorhanden']++; continue; }
        if ($n['neu'] >= $max) { $n['offen']++; continue; }
        $datei = (string) ($b['datei'] ?? '');
        $pfad = SW_BA_PAKET_DIR . '/' . $datei;
        if (!preg_match('#^[\w./ -]+$#u', $datei) || str_contains($datei, '..') || !is_file($pfad) || hash_file('sha256', $pfad) !== $sha) {
            $log('Übersprungen (Datei fehlt oder Summe falsch): ' . $datei);
            $n['fehler']++;
            continue;
        }
        $tmp = wp_tempnam(basename($datei));
        copy($pfad, $tmp);
        $id = media_handle_sideload(['name' => basename($datei), 'tmp_name' => $tmp], 0, (string) ($b['titel'] ?? ''));
        if (is_wp_error($id)) {
            @unlink($tmp);
            $log('Fehler ' . $datei . ': ' . $id->get_error_message());
            $n['fehler']++;
            continue;
        }
        $meta = array_merge(['quelle' => 'kunst', 'beschreibung' => '', 'erstellt' => time()], is_array($b['meta'] ?? null) ? $b['meta'] : []);
        sw_ba_registrieren((int) $id, array_map('strval', (array) ($b['tags'] ?? [])), (string) $meta['quelle'], (string) $meta['beschreibung']);
        update_post_meta((int) $id, '_sw_ba', $meta);   // vollständig: Urheber, Herkunft, Erkennung …
        foreach (['md5' => '_sw_ba_md5', 'phash' => '_sw_ba_phash'] as $k => $mk) if (!empty($b[$k])) update_post_meta((int) $id, $mk, (string) $b[$k]);
        if (!empty($b['alt'])) update_post_meta((int) $id, '_wp_attachment_image_alt', (string) $b['alt']);
        update_post_meta((int) $id, '_sw_ba_paket', $sha);
        $n['neu']++;
        $log($datei . ' → ' . $id);
    }
    if ($n['neu']) delete_transient('sw_ba_galerie');
    return $n;
}

// Alle 5 Minuten nachsehen, ob die Marke zu einem noch nicht eingespielten Stand gehört; eingespielt wird dann im Hintergrund (WP-Cron).
add_action('init', function () {
    if (get_transient('sw_ba_paket_pruef')) return;
    set_transient('sw_ba_paket_pruef', 1, 5 * MINUTE_IN_SECONDS);
    $m = sw_ba_paket_marke();
    if ($m && get_option('sw_ba_paket_sig') !== $m['manifest_sha256'] && !wp_next_scheduled('sw_ba_paket')) wp_schedule_single_event(time(), 'sw_ba_paket');
});
add_action('sw_ba_paket', function () {
    try {
        $n = sw_ba_paket_import(SW_BA_PAKET_PRO_LAUF, fn($m) => error_log('[sw-bildarchiv] Paket: ' . $m));
        error_log(sprintf('[sw-bildarchiv] Paket: %d neu, %d schon da, %d offen, %d Fehler', $n['neu'], $n['vorhanden'], $n['offen'], $n['fehler']));
        $marke = sw_ba_paket_marke();
        if ($n['offen'] > 0) {
            wp_schedule_single_event(time() + 60, 'sw_ba_paket');
        } elseif ($n['fehler'] > 0) {
            set_transient('sw_ba_paket_pruef', 1, HOUR_IN_SECONDS);   // Fehler nicht im Fünf-Minuten-Takt wiederholen
            if (function_exists('sw_hinweis_melden')) sw_hinweis_melden('bildarchiv-paket', 'Bildarchiv: ' . $n['fehler'] . ' Bilder des Pakets konnten nicht eingespielt werden (Protokoll der Website, „[sw-bildarchiv] Paket“).');
        } elseif ($marke) {
            update_option('sw_ba_paket_sig', $marke['manifest_sha256'], false);
            if (function_exists('sw_hinweis_ok')) sw_hinweis_ok('bildarchiv-paket');
        }
    } catch (Throwable $e) {
        error_log('[sw-bildarchiv] Paket: ' . $e->getMessage());
    }
});

// ---------------------------------------------------------------- Rückblick „Aus dem Archiv“
/**
 * Zeitungsausgabe von vor $tage Tagen (±1 Tag), bevorzugt mit Bild. Gibt ['tage', 'titel', 'auszug', 'url', 'bild', 'datum'] oder null.
 * $vorzug: Liste von Tagen in Reihenfolge der Vorliebe, z. B. [30, 7].
 */
function sw_ba_rueckblick(int $to, array $vorzug = [30, 7]): ?array {
    foreach ($vorzug as $tage) {
        $mitte = $to - $tage * DAY_IN_SECONDS;
        $q = get_posts(['category_name' => defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', 'post_status' => 'publish', 'numberposts' => 5,
            'date_query' => [['after' => wp_date('Y-m-d H:i:s', $mitte - DAY_IN_SECONDS), 'before' => wp_date('Y-m-d H:i:s', $mitte + DAY_IN_SECONDS), 'inclusive' => true]]]);
        usort($q, fn($a, $b) => ((int) has_post_thumbnail($b)) <=> ((int) has_post_thumbnail($a)));
        foreach ($q as $p) {
            if (str_contains($p->post_title, 'Extrablatt')) continue;
            return ['tage' => $tage, 'titel' => preg_replace('/^(?:Azeroth-Kurier(?: am Sonntag)?|Der Azeroth-Build): /u', '', $p->post_title),
                'auszug' => wp_strip_all_tags((string) $p->post_excerpt), 'url' => get_permalink($p), 'bild' => (int) get_post_thumbnail_id($p),
                'datum' => (int) get_post_time('U', true, $p)];
        }
    }
    return null;
}

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-bildarchiv', new class {
        /**
         * Fehlende Vorratsbilder jetzt erzeugen.
         * [--max=<n>]  höchstens so viele (Standard 10)
         */
        public function vorrat($args, $assoc) {
            $r = sw_ba_vorrat_fuellen((int) ($assoc['max'] ?? SW_BA_PRO_NACHT), fn($m) => WP_CLI::log($m));
            WP_CLI::success($r['neu'] . ' neu, ' . $r['fehlen'] . ' fehlen noch · Archivkosten: ' . wp_json_encode(get_option('sw_ba_kosten')));
        }
        /** Alle Archivbilder mit Schlagworten. */
        public function liste() {
            global $wpdb;
            foreach ($wpdb->get_col("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag'") as $id) {
                $m = (array) get_post_meta($id, '_sw_ba', true);
                WP_CLI::log(sprintf('%5d %-8s %s', $id, $m['quelle'] ?? '?', implode(' ', get_post_meta($id, '_sw_ba_tag'))));
            }
        }
        /** Bestes Bild zu Schlagworten. <schlagwort>... */
        /** Platzhalterbilder der leeren Seiten ins Archiv übernehmen (SW-4). */
        /** Bilderpaket aus /srv/bildarchiv einspielen (der Verwalter holt es aus der Storage Box). [--max=<n>] */
        public function paket($args, $assoc) {
            $n = sw_ba_paket_import((int) ($assoc['max'] ?? 1000000), fn($m) => WP_CLI::log($m));
            if (!$n['paket']) WP_CLI::error('Kein fertiges Paket in ' . SW_BA_PAKET_DIR . ' (Marke .fertig fehlt: Aufgabe bildarchiv im Verwalter).');
            WP_CLI::success($n['neu'] . ' neu, ' . $n['vorhanden'] . ' schon da, ' . $n['offen'] . ' offen, ' . $n['fehler'] . ' Fehler.');
        }
        public function leerbilder() {
            $n = sw_ba_leer_abgleich(fn($m) => WP_CLI::log($m));
            WP_CLI::success($n['neu'] . ' neu, ' . $n['ersetzt'] . ' ersetzt, ' . $n['entfernt'] . ' entfernt.');
        }
        public function suche($args) { WP_CLI::log(wp_json_encode(sw_ba_suchen($args, ['sperre_tage' => 0]))); }
        /**
         * Bilderkennung für Zeitungsstiche nachholen (SW-760).
         * [<id>...]   nur diese Anhänge (auch schon erkannte: neu erkennen)
         * [--max=<n>] höchstens so viele (Standard: alle noch nicht erkannten)
         */
        public function erkennen($args, $assoc) {
            $ids = $args ? array_map('intval', $args) : sw_ba_ohne_erkennung((int) ($assoc['max'] ?? 0));
            $ok = 0;
            foreach ($ids as $i => $id) {
                $r = sw_ba_erkennen($id);
                $m = (array) get_post_meta($id, '_sw_ba', true);
                WP_CLI::log(sprintf('[%d/%d] %d %s: %s', $i + 1, count($ids), $id, $m['titel'] ?? '', is_wp_error($r) ? 'FEHLER ' . $r->get_error_message() : '+ ' . implode(' ', $r)));
                if (!is_wp_error($r)) $ok++;
            }
            WP_CLI::success("$ok von " . count($ids) . ' erkannt, offen: ' . count(sw_ba_ohne_erkennung()));
        }
        /** Aufmacherbilder bisheriger Tagesausgaben mit ihren Geschichten ins Archiv eintragen. */
        public function nachtragen() {
            $n = 0;
            foreach (get_posts(['category_name' => SW_Z_CAT, 'numberposts' => 60, 'post_status' => 'publish']) as $p) {
                $bild = (int) get_post_thumbnail_id($p);
                if (!$bild || get_post_meta($bild, '_sw_ba', true)) continue;
                $gesch = json_decode((string) get_post_meta($p->ID, 'sw_zeitung_geschichten', true), true);
                $auf = null;
                foreach ((array) $gesch as $g) if (!empty($g['aufmacher'])) { $auf = $g; break; }
                $tags = $auf ? sw_ba_tags_fuer_geschichte($auf + ['key' => $auf['key'] ?? '']) : [];
                if (!$tags) continue;
                sw_ba_registrieren($bild, $tags, 'kurier', $p->post_title);
                $n++;
                WP_CLI::log($p->post_title . ': ' . implode(' ', $tags));
            }
            WP_CLI::success($n . ' Bilder eingetragen.');
        }
    });
}
