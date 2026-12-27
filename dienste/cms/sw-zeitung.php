<?php
/*
 * Plugin Name: SW Tageszeitung
 * Description: "Azeroth-Kurier" – jeden Morgen (CMS_NEWS_HOUR, Standard 6 Uhr) eine Ausgabe über die letzten 24 Stunden:
 *              Fakten aus Ereignis-Feed, Belagerungen, Nemesis, Tagebüchern, Auktionshaus und Festkalender; Texte per LLM,
 *              Illustrationen per Bildmodell (beides OpenRouter), Tatort-Karten und Steckbriefe aus den Kartenkacheln.
 *              Redaktion (CMS_NEWS_REDAKTION, Standard an): Geschichten-Suche im Feed → Themenkonferenz → sechs Redakteure mit eigener
 *              Stimme (parallel, CMS_NEWS_WRITER_MODEL) → Lektorat; Ratgeber (Jagdtipps, „Wo findet man …?“ aus dem Weltatlas),
 *              Leserbriefe von Bots, Kleinanzeigen aus dem Auktionshaus, Fortsetzungen über Post-Meta sw_zeitung_geschichten.
 *              Öffentlich: Bots und echte Spieler mit Namen (Option sw_zeitung_spielernamen = '0' → echte Spieler anonym;
 *              sw_zeitung_ohne_konten = Kontonamen, die nie vorkommen). Seite /zeitung/ mit [sw_zeitung_archiv].
 *              Von Hand: wp sw-zeitung erstellen [--ohne-bilder] [--entwurf]
 */
defined('ABSPATH') || exit;

const SW_Z_CAT = 'tageszeitung';
const SW_Z_TILES = '/srv/livemap/tiles';

function sw_z_env(string $k, string $d = ''): string {
    $v = getenv($k);
    return ($v !== false && $v !== '') ? $v : $d;
}

/** Basis der OpenAI-kompatiblen KI-Schnittstelle: OpenRouter, in Staging lokales Ollama (SW_OPENROUTER_BASE). */
if (!function_exists('sw_or_basis')) {
    function sw_or_basis(): string { return rtrim(sw_z_env('SW_OPENROUTER_BASE', 'https://openrouter.ai/api/v1'), '/'); }
}

// ---------------------------------------------------------------- Zeitplan
add_action('init', function () {
    if (!wp_next_scheduled('sw_zeitung_taeglich')) {
        $tz = wp_timezone();
        $next = new DateTime('today ' . (int) sw_z_env('CMS_NEWS_HOUR', '6') . ':00', $tz);
        if ($next->getTimestamp() <= time()) $next->modify('+1 day');
        wp_schedule_event($next->getTimestamp(), 'daily', 'sw_zeitung_taeglich');
    }
});
add_action('sw_zeitung_taeglich', function () {
    // Pause (z. B. nach dem Extrablatt vom 14. 11.: Tagesausgabe eingestellt):  wp option update sw_zeitung_taeglich_aus 1  /  delete
    if (get_option('sw_zeitung_taeglich_aus')) return;
    $today = wp_date('Y-m-d');
    if (get_option('sw_zeitung_letzte') === $today) return; // nie zweimal am selben Tag
    $r = sw_zeitung_erstellen(['bilder' => true]);
    if (!is_wp_error($r)) update_option('sw_zeitung_letzte', $today, false);
});

// ---------------------------------------------------------------- Lauf mit Nachversuchen (Azeroth-Build und Sonntags-Kurier)
const SW_Z_LETZTER_VERSUCH = 20;   // Stunde, nach der heute kein neuer Versuch mehr beginnt
const SW_Z_BLAETTER = [   // blatt => Name, Schlüssel am Beitrag, Anfang des Beitragsnamens; Optionen sw_<blatt>_aus|letzte|versuche, Ereignis sw_<blatt>_nochmal
    'build' => ['name' => 'Azeroth-Build', 'meta' => 'sw_build_daten', 'slug' => 'azeroth-build-'],
    'so' => ['name' => 'Azeroth-Kurier am Sonntag', 'meta' => 'sw_so_daten', 'slug' => 'azeroth-kurier-'],
];

/** Welches Blatt heute erscheint, '' = keines (abgeschaltet). */
function sw_z_blatt_heute(): string {
    $blatt = wp_date('N') === '7' ? 'so' : 'build';
    return get_option('sw_' . $blatt . '_aus') ? '' : $blatt;
}

/** Ab dieser Stunde gilt eine fehlende Ausgabe als Störung. */
function sw_z_frist(): int {
    return (int) sw_z_env('CMS_NEWS_HOUR', '6') + 2;
}

/**
 * Erstellt die heutige Ausgabe, höchstens eine am Tag. Scheitert sie (KI oder Internet weg), folgt stündlich ein neuer Versuch bis SW_Z_LETZTER_VERSUCH Uhr.
 * Der nächste Versuch wird VOR dem Lauf eingeplant: So geht es auch weiter, wenn PHP mittendrin abbricht.
 */
function sw_z_lauf(string $blatt, callable $erstellen): void {
    $heute = wp_date('Y-m-d');
    if (sw_z_blatt_heute() !== $blatt || get_option('sw_' . $blatt . '_letzte') === $heute) return;
    if (!sw_sperre($blatt, 45 * MINUTE_IN_SECONDS)) return;   // SW-672: atomar (Redis), sonst Transient
    try {
        if (!sw_z_schon_erschienen($blatt, $heute)) {   // z. B. PHP-Abbruch erst nach dem Veröffentlichen
            $v = (array) get_option('sw_' . $blatt . '_versuche', []);
            $n = ($v['tag'] ?? '') === $heute ? (int) $v['n'] + 1 : 1;
            update_option('sw_' . $blatt . '_versuche', ['tag' => $heute, 'n' => $n], false);
            $weiter = sw_z_nochmal_planen($blatt);
            try {
                $r = $erstellen();
            } catch (Throwable $e) {
                $r = new WP_Error('sw_z_abbruch', $e->getMessage());
            }
            if (is_wp_error($r)) {
                error_log('[sw-' . ($blatt === 'so' ? 'sonntag' : $blatt) . '] Ausgabe: ' . $r->get_error_message() . ' (Versuch ' . $n . ($weiter ? ', nächster ' . wp_date('H:i', $weiter) . ' Uhr)' : ', heute kein weiterer)'));
                sw_z_stoerung($blatt, $r);
                return;
            }
        }
        update_option('sw_' . $blatt . '_letzte', $heute, false);
        delete_option('sw_' . $blatt . '_versuche');
        wp_clear_scheduled_hook('sw_' . $blatt . '_nochmal');
        sw_z_stoerung_vorbei($blatt);
    } finally {
        sw_sperre_frei($blatt);
    }
}

function sw_z_schon_erschienen(string $blatt, string $heute): bool {
    return (bool) get_posts(['name' => SW_Z_BLAETTER[$blatt]['slug'] . $heute, 'meta_key' => SW_Z_BLAETTER[$blatt]['meta'], 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids']);
}

/** Plant den nächsten Versuch in einer Stunde. Rückgabe: Zeitpunkt, 0 = heute keiner mehr. */
function sw_z_nochmal_planen(string $blatt): int {
    $hook = 'sw_' . $blatt . '_nochmal';
    wp_clear_scheduled_hook($hook);
    $t = time() + HOUR_IN_SECONDS;
    if (sw_z_env('OPENROUTER_API_KEY') === '' || wp_date('Y-m-d', $t) !== wp_date('Y-m-d') || (int) wp_date('G', $t) > SW_Z_LETZTER_VERSUCH) return 0;
    return wp_schedule_single_event($t, $hook) ? $t : 0;
}

/** Fehlt die Ausgabe nach der Frist, kommt eine Karte aufs Arbeitsbrett. Eine längere Störung bleibt eine Karte und bekommt je Tag einen Kommentar. */
function sw_z_stoerung(string $blatt, WP_Error $f): void {
    if ((int) wp_date('G') < sw_z_frist() || !function_exists('sw_ag_create')) return;
    if (sw_z_env('OPENROUTER_API_KEY') === '' || str_ends_with((string) $f->get_error_code(), '_leer')) return;   // Welt ohne KI oder noch ohne Tagesdaten: keine Störung
    $heute = wp_date('Y-m-d');
    $s = (array) get_option('sw_zeitung_stoerung', []);
    if (($s['tag'] ?? '') === $heute) return;
    $text = SW_Z_BLAETTER[$blatt]['name'] . ' vom ' . wp_date('d.m.Y') . ' ist um ' . wp_date('H:i') . " Uhr noch nicht erschienen.\nLetzter Fehler: " . $f->get_error_message()
        . "\nDie Website versucht es stündlich bis " . SW_Z_LETZTER_VERSUCH . ' Uhr weiter.';
    $r = !empty($s['karte']) ? sw_ag_comment((int) $s['karte'], $text, 'Zeitung') : null;
    if (!is_array($r)) $r = sw_ag_create(['titel' => 'Zeitung erscheint nicht', 'text' => $text, 'art' => 'fehler', 'bereich' => 'website', 'prio' => 3], 'Zeitung');
    if (!is_array($r)) { error_log('[sw-zeitung] Karte auf dem Arbeitsbrett: ' . (is_wp_error($r) ? $r->get_error_message() : 'nicht angelegt')); return; }
    update_option('sw_zeitung_stoerung', ['tag' => $heute, 'karte' => (int) $r['id']], false);
}

function sw_z_stoerung_vorbei(string $blatt): void {
    $s = (array) get_option('sw_zeitung_stoerung', []);
    if (empty($s['karte'])) return;
    if (function_exists('sw_ag_comment')) sw_ag_comment((int) $s['karte'], SW_Z_BLAETTER[$blatt]['name'] . ' ist um ' . wp_date('H:i') . ' Uhr wieder erschienen.', 'Zeitung');
    delete_option('sw_zeitung_stoerung');
}

/** Text für den Administrator-Hinweis (sw-hinweise.php), '' = alles gut. Wird beim Anzeigen berechnet und fällt darum auch auf, wenn der Zeitplan selbst steht. */
function sw_z_fehlt(): string {
    $blatt = sw_z_blatt_heute();
    if ($blatt === '' || sw_z_env('OPENROUTER_API_KEY') === '' || (int) wp_date('G') < sw_z_frist() || get_option('sw_' . $blatt . '_letzte') === wp_date('Y-m-d')) return '';
    $v = (array) get_option('sw_' . $blatt . '_versuche', []);
    $n = ($v['tag'] ?? '') === wp_date('Y-m-d') ? (int) $v['n'] : 0;
    return SW_Z_BLAETTER[$blatt]['name'] . ' von heute fehlt, ' . ($n ? $n . ' Versuch' . ($n === 1 ? '' : 'e') . ' gescheitert.' : 'es gab noch keinen Versuch. Läuft die Verwalter-Aufgabe „cms-takt“?');
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-zeitung', new class {
        /**
         * Erstellt jetzt eine Ausgabe über die letzten 24 Stunden.
         * [--ohne-bilder]  keine KI-Bilder (spart Kosten beim Testen)
         * [--entwurf]      als Entwurf statt veröffentlicht
         * [--sonder]       Kopfzeile „Sonderausgabe“ statt „Ausgabe Nr. …“
         * [--thema=<datei>] JSON {"titel": "…", "fakten": {…}, "winkel": "…"} – wird der Aufmacher (Sonderausgabe mit festen Fakten)
         */
        public function erstellen($args, $assoc) {
            $thema = null;
            if (!empty($assoc['thema'])) {
                $thema = json_decode((string) @file_get_contents($assoc['thema']), true);
                if (!is_array($thema) || empty($thema['titel'])) WP_CLI::error('Thema-Datei unlesbar oder ohne "titel".');
            }
            $r = sw_zeitung_erstellen(['bilder' => empty($assoc['ohne-bilder']), 'entwurf' => !empty($assoc['entwurf']), 'sonder' => !empty($assoc['sonder']) || $thema, 'thema' => $thema, 'log' => true]);
            if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
            WP_CLI::success('Ausgabe erstellt: ' . get_permalink($r) . ' (Beitrag ' . $r . ')');
        }
        /** Setzt eine Ausgabe mit dem aktuellen Layout neu (gleiche Texte und Bilder). <id> = Beitrags-ID */
        public function neu_setzen($args) {
            $r = sw_z2_neu_setzen((int) ($args[0] ?? 0));
            if (is_wp_error($r)) WP_CLI::error($r->get_error_message());
            WP_CLI::success('Neu gesetzt: ' . get_permalink($r));
        }
    });
}

function sw_z_log(array $o, string $m): void {
    if (!empty($o['log']) && class_exists('WP_CLI')) WP_CLI::log($m);
}

// ---------------------------------------------------------------- Fakten
function sw_z_name(array $r, string $key = 'name', string $botKey = 'is_bot'): string {
    return (!empty($r[$botKey]) || sw_z_spielernamen()) ? (string) $r[$key] : 'ein Abenteurer';
}

/** Echte Spieler erscheinen mit Charakternamen (Option sw_zeitung_spielernamen = '0' → wieder nur „ein Abenteurer“). */
function sw_z_spielernamen(): bool {
    return get_option('sw_zeitung_spielernamen', '1') !== '0';
}

/** Charaktere, die nie in die Zeitung gehören: AH-Bot (2/3/4), gesperrte Konten (e2e sperrt seine Testkonten nach jedem Test),
 *  e2e-Kontonamen (GU…/SM… mit langem Anhang), SOAP und die Kommaliste der Option sw_zeitung_ohne_konten (Kontonamen). */
function sw_z_ausgeschlossen($db, array $n): array {
    $extra = array_filter(array_map(fn($s) => strtoupper(trim($s)), explode(',', (string) get_option('sw_zeitung_ohne_konten', ''))));
    $in = $extra ? " OR UPPER(a.username) IN ('" . implode("','", array_map(fn($s) => mysqli_real_escape_string($db, $s), $extra)) . "')" : '';
    $out = [2 => true, 3 => true, 4 => true];
    foreach (sw_lm_rows($db, "SELECT c.guid FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) NOT LIKE 'RNDBOT%' AND (a.locked = 1 OR NOT " . sw_echt_sql() . " OR UPPER(a.username) LIKE 'SOAP%'
            OR UPPER(a.username) REGEXP '^(GU|SM)[0-9A-Z_]{6,}$' $in)") as $r) {
        $out[(int) $r['guid']] = true;
    }
    return $out;
}

function sw_z_area(int $id): string {
    return function_exists('sw_p_area') ? sw_p_area($id) : '';
}

/** Belagerte Städte (mod-city-siege g_Cities): Karte, Stadtmitte x/y, Startpunkt der Angreifer x/y, Fraktion der Stadt. */
const SW_Z_SIEGE_STADT = [
    0 => [0, -8913.23, 554.633, -9161.16, 353.365, 'Allianz'],     // Stormwind
    1 => [0, -4981.25, -881.542, -5174.09, -594.361, 'Allianz'],   // Ironforge
    2 => [1, 9947.52, 2482.73, 9887.36, 1856.49, 'Allianz'],       // Darnassus
    3 => [530, -3864.92, -11643.7, -4080.80, -12193.2, 'Allianz'], // Exodar
    4 => [1, 1633.75, -4439.39, 1114.96, -4374.63, 'Horde'],       // Orgrimmar
    5 => [0, 1633.75, 240.167, 1982.26, 226.674, 'Horde'],         // Undercity
    6 => [1, -1043.11, 285.809, -1558.61, -5.071, 'Horde'],        // Thunder Bluff
    7 => [530, 9338.74, -7277.27, 9230.47, -6962.67, 'Horde'],     // Silvermoon
];

/**
 * Kreaturen der Belagerung (mod-city-siege: Heer 17919–17921/17932–17934, Anführer-Pools, Stadtwachen aus mod_city_siege.conf).
 * Nur wer von ihnen fiel, ist ein Gefallener der Belagerung – nicht, wen ein Eber vor den Toren erwischte.
 */
const SW_Z_SIEGE_KREATUREN = [17919 => 1, 17920 => 1, 17921 => 1, 17932 => 1, 17933 => 1, 17934 => 1,
    29611 => 1, 2784 => 1, 7999 => 1, 17468 => 1, 4949 => 1, 3057 => 1, 10181 => 1, 16802 => 1,
    68 => 1, 1756 => 1, 5595 => 1, 15442 => 1, 4262 => 1, 2041 => 1, 16733 => 1, 20674 => 1,
    3296 => 1, 14304 => 1, 5624 => 1, 13839 => 1, 3084 => 1, 3083 => 1];

function sw_z_fraktion_volk(int $race): string {
    return in_array($race, [1, 3, 4, 7, 11], true) ? 'Allianz' : 'Horde';
}

/**
 * Truppenstärke einer Belagerung (Zeile aus sw_livemap_siege_history) – überall gleich gezählt (SW-115).
 * mod-sw-livemap merkt sich je Seite den HÖCHSTSTAND gleichzeitig im Feld: das Heer aus mod-city-siege (feste Stärke,
 * Gefallene rücken nach – Angreifer immer 23, Stadtwachen immer 10) plus die Abenteurer, die das Modul dazuholt
 * (erst ab CitySiege.Playerbots.MinLevel). Eine Gesamtzahl der Teilnehmer gibt es nicht – darum „bis zu … gleichzeitig“.
 */
function sw_z_belagerung_zahlen(array $s): array {
    $ha = (int) ($s['max_attackers'] ?? 0); $hv = (int) ($s['max_defenders'] ?? 0);
    $ba = (int) ($s['max_attacker_bots'] ?? 0); $bv = (int) ($s['max_defender_bots'] ?? 0);
    return ['angreifer' => $ha + $ba, 'verteidiger' => $hv + $bv, 'heer_der_angreifer' => $ha, 'stadtwachen' => $hv,
        'abenteurer_im_angriff' => $ba, 'abenteurer_in_der_verteidigung' => $bv];
}

/** Kurztext zur Truppenstärke für Seiten und Taverne, z. B. „bis zu 23 gegen 10 gleichzeitig“. */
function sw_z_belagerung_staerke(array $s): string {
    $z = sw_z_belagerung_zahlen($s);
    return 'bis zu ' . $z['angreifer'] . ' gegen ' . $z['verteidiger'] . ' gleichzeitig';
}

/** Hinweis an die Schreiber, was die Zahlen bedeuten (Build „23 gegen 10“ las sie als Gesamtzahl und als Übermacht). */
const SW_Z_BELAGERUNG_ZAEHLWEISE = 'angreifer und verteidiger sind Höchststände GLEICHZEITIG im Feld, keine Gesamtzahl – schreibe „bis zu“. '
    . 'Das Heer der Angreifer und die Stadtwachen haben bei JEDER Belagerung dieselbe Stärke (Gefallene rücken nach); dieses Verhältnis ist '
    . 'keine Übermacht und kein Ereignis. Besonders sind nur Abenteurer, Gefallene, Helden und der Ausgang. '
    . 'Die Heerführer in kaempfer_der_heere stehen auf der Seite, die bei „seite“ steht.';

/**
 * Heerführer, die mod-city-siege auch vor ihrem Zeitalter ins Feld schickt (der Anführer-Pool kennt kein Zeitalter, vgl. SW-113):
 * deutscher Name wie im Feed → nötige Höchststufe. Davor schreibt die Zeitung „ein Heerführer der …“ (Velen in Classic, SW-115).
 */
const SW_Z_ANFUEHRER_AB = ['Prophet Velen' => 61, "Lor'themar Theron" => 61, 'König Varian Wrynn' => 71, 'King Varian Wrynn' => 71];

function sw_z_zeitgemaess(string $name, string $fraktion): string {
    $ab = SW_Z_ANFUEHRER_AB[$name] ?? 0;
    return $ab && sw_z_stufe_max() < $ab ? 'ein Heerführer der ' . $fraktion : $name;
}

/**
 * Ältere Einträge in sw_z_belagerungen (vor SW-115) kannten nur „gefallene“ je Fraktion und „toedlichste_belagerer“ ohne Seite.
 * Hier auf Angreifer/Verteidiger umrechnen; die Seite eines Heerführers ist die Gegenseite der Gefallenen, wenn nur eine Seite Tote hatte.
 */
function sw_z_belagerung_alt(array $d): array {
    if (isset($d['gefallene']['Allianz']) || isset($d['gefallene']['Horde'])) {
        $ang = (string) ($d['angreifer_fraktion'] ?? 'Horde'); $ver = (string) ($d['verteidiger_fraktion'] ?? 'Allianz');
        $ga = (int) ($d['gefallene'][$ang] ?? 0); $gv = (int) ($d['gefallene'][$ver] ?? 0);
        $d['gefallene'] = ['angreifer' => $ga, 'verteidiger' => $gv];
        $seite = $gv && !$ga ? 'Angreifer (' . $ang . ')' : ($ga && !$gv ? 'Verteidiger (' . $ver . ')' : '');
        if ($seite !== '' && !empty($d['toedlichste_belagerer'])) {
            $fr = str_contains($seite, 'Allianz') ? 'Allianz' : 'Horde';
            $d['kaempfer_der_heere'] = array_map(fn($k) => ['name' => sw_z_zeitgemaess((string) $k['name'], $fr), 'seite' => $seite,
                'besiegte_abenteurer' => (int) $k['opfer']], (array) $d['toedlichste_belagerer']);
        }
        unset($d['toedlichste_belagerer']);
    }
    if (isset($d['belagerungstruppen'])) { $d['heer_der_angreifer'] = (int) $d['belagerungstruppen']; unset($d['belagerungstruppen']); }
    return $d;
}

/**
 * Für eine gefallene Stadt (Zeile aus sw_livemap_siege_history): Wie oft fiel diese Stadt bzw. irgendeine Hauptstadt schon vorher
 * (seit Weltbeginn)? Damit schreiben Build und Kurier „erstmals“ nur, wenn es stimmt. Gehaltene Städte: [].
 */
function sw_z_eroberungen_vorher($db, array $n, array $s): array {
    if (($s['outcome'] ?? '') !== 'gefallen') return [];
    static $alle = null;
    if ($alle === null) {
        $wb = function_exists('sw_weltbeginn') ? (int) sw_weltbeginn() : 0;
        $alle = sw_lm_rows($db, "SELECT name, ended FROM {$n['char']}.sw_livemap_siege_history WHERE outcome = 'gefallen' AND ended >= $wb");
    }
    $stadt = 0; $vorher = 0;
    foreach ($alle as $v) {
        if ((int) $v['ended'] >= (int) $s['ended']) continue;
        $vorher++;
        if ($v['name'] === $s['name']) $stadt++;
    }
    return ['eroberungen_vorher' => ['diese_stadt' => $stadt, 'alle_hauptstaedte' => $vorher,
        'hinweis' => 'Nur wenn diese_stadt 0 ist, fiel die Stadt zum ersten Mal; nur wenn alle_hauptstaedte 0 ist, ist es die erste Eroberung überhaupt.']];
}

/**
 * Einzelheiten einer Belagerung (Zeile aus sw_livemap_siege_history) für Build und Kurier: Fraktionen, Dauer, Truppen,
 * Abenteurer je Seite (seit 15.11. holt mod-city-siege bis zu 75 Abenteurer je Seite), Helden mit den meisten Todesstößen
 * im Stadtgebiet, Gefallene je Fraktion und die tödlichsten Kämpfer der Belagerungstruppen.
 * Der Ereignis-Feed hält nur 24 h – darum merkt sich die Option sw_z_belagerungen das Ergebnis je Belagerung
 * (der Tagesschnappschuss 05:30 füllt sie, die Sonntagszeitung liest dann von dort).
 */
function sw_z_belagerung_details($db, array $n, array $s): array {
    $id = (int) ($s['id'] ?? 0);
    $cache = (array) get_option('sw_z_belagerungen', []);
    if ($id && isset($cache[$id])) return sw_z_belagerung_alt((array) $cache[$id]);

    $c = SW_Z_SIEGE_STADT[(int) $s['city']] ?? null;
    $verteidiger = $c[5] ?? 'Allianz';
    $angreifer = $verteidiger === 'Allianz' ? 'Horde' : 'Allianz';
    $z = sw_z_belagerung_zahlen($s);
    $d = ['angreifer_fraktion' => $angreifer, 'verteidiger_fraktion' => $verteidiger,
        'dauer_minuten' => max(1, (int) round(((int) $s['ended'] - (int) $s['started']) / 60)),
        'heer_der_angreifer' => $z['heer_der_angreifer'], 'stadtwachen' => $z['stadtwachen'],
        'abenteurer_im_angriff' => $z['abenteurer_im_angriff'], 'abenteurer_in_der_verteidigung' => $z['abenteurer_in_der_verteidigung']];
    // Feed älter als ~24 h ist weg: dann nur die Zahlen aus der History, nichts merken
    if (!$c || time() - (int) $s['ended'] > 23 * HOUR_IN_SECONDS) return $d;

    [$map, $cx, $cy, $sx, $sy] = $c;
    $r = sqrt(($cx - $sx) ** 2 + ($cy - $sy) ** 2) + 200;   // Stadtmitte bis hinter den Startpunkt der Angreifer
    $from = (int) $s['started'];
    $to = (int) $s['ended'] + 60;
    $feed = sw_lm_rows($db, "SELECT f.type, f.guid, f.name, f.is_bot, f.target_guid, f.target_bot, f.target_entry, c.race,
            COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['char']}.characters c ON c.guid = f.guid
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry AND f.type = 'defeat'
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        WHERE f.ts BETWEEN $from AND $to AND f.map = $map AND f.type IN ('pvp', 'defeat')
          AND POW(f.x - ($cx), 2) + POW(f.y - ($cy), 2) <= " . (int) ($r * $r));
    $aus = sw_z_ausgeschlossen($db, $n);
    $helden = $gefallen = $truppen = [];
    foreach ($feed as $e) {
        if (!empty($aus[(int) $e['guid']]) || !empty($aus[(int) $e['target_guid']])) continue;
        $seite = sw_z_fraktion_volk((int) $e['race']);
        if ($e['type'] === 'pvp') {   // name = Sieger, target = Opfer der anderen Fraktion
            $g = (int) $e['guid'];
            $helden[$g] = ['name' => sw_z_name($e), 'volk' => function_exists('sw_so_volk') ? sw_so_volk((int) $e['race']) : '',
                'fraktion' => $seite, 'todesstoesse' => ($helden[$g]['todesstoesse'] ?? 0) + 1];
            $opfer = $seite === 'Allianz' ? 'Horde' : 'Allianz';
            $gefallen[$opfer] = ($gefallen[$opfer] ?? 0) + 1;
        } else {                       // defeat: name = gefallener Spieler/Abenteurer, Sieger = Kreatur der Gegenseite
            if (!isset(SW_Z_SIEGE_KREATUREN[(int) $e['target_entry']])) continue;   // Eber vor den Toren zählen nicht zur Belagerung
            $gefallen[$seite] = ($gefallen[$seite] ?? 0) + 1;
            $k = (string) ($e['creature'] ?? '');
            // Die Kreatur kämpft für die andere Fraktion: tötet Velen Hordler in Orgrimmar, gehört er zu den Angreifern (Build 28.11.)
            $gegen = $seite === 'Allianz' ? 'Horde' : 'Allianz';
            if ($k !== '') {
                $key = $gegen . '|' . $k;
                $truppen[$key] = ($truppen[$key] ?? 0) + 1;
            }
        }
    }
    uasort($helden, fn($a, $b) => $b['todesstoesse'] <=> $a['todesstoesse']);
    arsort($truppen);
    $d['helden'] = array_slice(array_values($helden), 0, 3);
    // Gefallene Abenteurer je Seite (Heer und Stadtwachen stehen nicht im Feed)
    $d['gefallene'] = ['angreifer' => (int) ($gefallen[$angreifer] ?? 0), 'verteidiger' => (int) ($gefallen[$verteidiger] ?? 0)];
    $d['kaempfer_der_heere'] = [];
    foreach (array_slice($truppen, 0, 2, true) as $key => $v) {
        [$fr, $k] = explode('|', $key, 2);
        $d['kaempfer_der_heere'][] = ['name' => sw_z_zeitgemaess($k, $fr), 'seite' => ($fr === $angreifer ? 'Angreifer' : 'Verteidiger') . ' (' . $fr . ')',
            'besiegte_abenteurer' => $v];
    }

    if ($id && time() - (int) $s['ended'] > 120) {   // laufend nachrückende Feed-Zeilen abwarten
        $cache[$id] = $d;
        if (count($cache) > 60) $cache = array_slice($cache, -60, null, true);
        update_option('sw_z_belagerungen', $cache, false);
    }
    return $d;
}

/** Veröffentlichte Ausgaben – gezählt, nicht aus dem Term-Zähler (der stimmt nach SQL-Löschungen wie bei Stunde null nicht). */
function sw_z_anzahl_ausgaben(): int {
    return count(get_posts(['category_name' => SW_Z_CAT, 'post_status' => 'publish', 'post_type' => 'post', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true]));
}

function sw_zeitung_fakten(int $from, int $to): array {
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    // Weltbeginn (Tabula rasa): nichts von davor; ohne vorhandene Ausgabe ist dies die leise „Erste Ausgabe“
    $wb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    if ($wb > 0 && $from < $wb) $from = $wb;
    $erste = $wb > 0 && sw_z_anzahl_ausgaben() === 0;
    $f = ['zeitraum' => ['von' => wp_date('j. F Y, H:i', $from), 'bis' => wp_date('j. F Y, H:i', $to)]];
    if ($erste) $f['erste_ausgabe'] = ['hinweis' => 'Die Welt ist am ' . wp_date('j. F Y', $wb) . ' neu entstanden. Dies ist die allererste Ausgabe; es gibt keine Vergangenheit, keine Rekorde, keine berühmten Helden.'];
    $area = fn($id) => function_exists('sw_p_area') ? sw_p_area((int) $id) : '';

    // Ereignis-Feed (lua_scripts/LivemapFeed.lua)
    $feed = sw_lm_rows($db, "SELECT f.*, COALESCE(NULLIF(cl.Name, ''), ct.name) AS creature, ct.`rank` AS crank, ct.maxlevel AS clevel
        FROM {$n['char']}.sw_livemap_feed f
        LEFT JOIN {$n['world']}.creature_template ct ON ct.entry = f.target_entry AND f.type IN ('rare','boss','elite','death','defeat')
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        WHERE f.ts BETWEEN $from AND $to ORDER BY f.ts");
    $aus = sw_z_ausgeschlossen($db, $n);
    $feed = array_values(array_filter($feed, fn($e) => empty($aus[(int) $e['guid']])));
    // Ruhestand, Rückkehr und Neulinge (Zufallsbots): nicht an die KI – nur feste Rubrik „Abschied und Ankunft“ im Satz (sw_z2_abschied)
    $feed = array_values(array_filter($feed, fn($e) => !in_array($e['type'], ['ruhestand', 'rueckkehr', 'neuling'], true)));
    $count = [];
    foreach ($feed as $e) $count[$e['type']] = ($count[$e['type']] ?? 0) + 1;
    $f['zahlen'] = $count;
    $ev = function (array $types, int $limit, callable $map) use ($feed) {
        $out = [];
        foreach (array_reverse($feed) as $e) {
            if (in_array($e['type'], $types, true)) $out[] = $map($e);
            if (count($out) >= $limit) break;
        }
        return $out;
    };
    $f['bosse_besiegt'] = $ev(['boss'], 12, fn($e) => ['held' => sw_z_name($e), 'stufe' => (int) $e['level'], 'boss' => $e['creature'],
        'ort' => $area($e['zone']), 'zeit' => wp_date('H:i', (int) $e['ts']), '_map' => [(int) $e['map'], (float) $e['x'], (float) $e['y']]]);
    $f['niederlagen'] = $ev(['defeat', 'death'], 12, fn($e) => ['held' => sw_z_name($e), 'stufe' => (int) $e['level'],
        'gegner' => $e['creature'] ?: 'unbekannt', 'gegner_boss' => (int) $e['crank'] === 3, 'ort' => $area($e['zone']), 'zeit' => wp_date('H:i', (int) $e['ts'])]);
    $f['seltene_gegner'] = $ev(['rare'], 10, fn($e) => ['held' => sw_z_name($e), 'gegner' => $e['creature'], 'ort' => $area($e['zone'])]);
    $feed = array_values(array_filter($feed, fn($e) => !in_array($e['type'], ['pvp', 'duel'], true) || (int) $e['target_guid'] !== (int) $e['guid'])); // Selbsttötungen (Sturz o. Ä.)
    $f['pvp'] = $ev(['pvp', 'duel'], 8, fn($e) => ['art' => $e['type'] === 'duel' ? 'Duell' : 'Kampf', 'sieger' => sw_z_name($e),
        'verlierer' => ($e['target_bot'] || sw_z_spielernamen()) && empty($aus[(int) $e['target_guid']]) ? $e['target_name'] : 'ein Abenteurer', 'ort' => $area($e['zone'])]);
    $f['aufsteiger'] = $ev(['level'], 15, fn($e) => ['held' => sw_z_name($e), 'neue_stufe' => (int) $e['value'], 'ort' => $area($e['zone'])]);
    $f['aufsteiger'] = array_values(array_filter($f['aufsteiger'], fn($a) => $a['neue_stufe'] % 10 === 0 || $a['neue_stufe'] >= 55 || ($erste && $a['neue_stufe'] <= 10)));
    if ($erste) {
        // Erste Schritte: die kleinen Stufenaufstiege des ersten Tages und ein paar neue Gesichter (Stufe 1–5), bunt gemischt
        $f['erste_schritte'] = array_values(array_filter($ev(['level'], 40, fn($e) => ['held' => sw_z_name($e), 'neue_stufe' => (int) $e['value'], 'ort' => $area($e['zone'])]),
            fn($a) => $a['neue_stufe'] <= 10));
        $f['erste_schritte'] = array_slice($f['erste_schritte'], 0, 12);
        $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
        $rac = defined('SW_P_RACE') ? SW_P_RACE : [];
        $f['neue_gesichter'] = array_map(fn($r) => ['name' => $r['name'], 'stufe' => (int) $r['level'],
            'klasse' => (string) ($cls[(int) $r['class']][0] ?? ''), 'volk' => (string) ($rac[(int) $r['race']] ?? ''), 'ort' => $area($r['zone'])],
            array_filter(sw_lm_rows($db, "SELECT c.guid, c.name, c.level, c.class, c.race, c.zone FROM {$n['char']}.characters c
                JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE c.level <= 5 AND c.deleteInfos_Account IS NULL AND c.guid NOT IN (2,3,4)" . (sw_z_spielernamen() ? '' : " AND UPPER(a.username) LIKE 'RNDBOT%'")
                . " ORDER BY RAND() LIMIT 12"), fn($r) => empty($aus[(int) $r['guid']])));
        $f['neue_gesichter'] = array_slice(array_values($f['neue_gesichter']), 0, 8);
    }
    $ach = $ev(['achievement'], 40, fn($e) => ['held' => sw_z_name($e), 'erfolg' => $e['target_name']]);
    $f['erfolge'] = array_slice(array_values(array_filter($ach, fn($a) => !preg_match('/^(Stufe \d+|.*geselle|Experte.*)$/iu', $a['erfolg']))), 0, 10);

    // Belagerungen (mod-sw-livemap); gefallene mit eroberungen_vorher, damit „erstmals“ nur mit Beleg dasteht
    $f['belagerungen'] = array_map(fn($s) => ['stadt' => $s['name'], 'ausgang' => $s['outcome'] === 'gefallen'
        ? 'Die Angreifer siegten, der Stadtanführer fiel' : 'Die Stadt hielt stand', 'beginn' => wp_date('H:i', (int) $s['started']),
        'ende' => wp_date('H:i', (int) $s['ended']), 'angreifer' => sw_z_belagerung_zahlen($s)['angreifer'],
        'verteidiger' => sw_z_belagerung_zahlen($s)['verteidiger'], 'zaehlweise' => SW_Z_BELAGERUNG_ZAEHLWEISE] + sw_z_eroberungen_vorher($db, $n, $s)
        + sw_z_belagerung_details($db, $n, $s),
        sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_livemap_siege_history WHERE ended BETWEEN $from AND $to ORDER BY ended"));

    // Nemesis (Steckbriefe)
    $f['nemesis'] = array_map(fn($r) => ['id' => (int) $r['guid'], 'name' => $r['name'], 'rang' => (int) $r['rank'],
        'eigenschaften' => function_exists('sw_lm_affixes') ? sw_lm_affixes((int) $r['affix_mask']) : [], 'ort' => $area($r['zone_id']),
        'opfer' => ($r['tbot'] || sw_z_spielernamen()) && $r['target'] && empty($aus[(int) $r['nemesis_target_guid']]) ? $r['target'] : 'einen Abenteurer', 'zuletzt' => $r['last_seen_at'] ? wp_date('j. M, H:i', (int) $r['last_seen_at']) : '',
        'neu' => strtotime($r['creation_date']) >= $from, '_map' => [(int) $r['map_id'], (float) $r['pos_x'], (float) $r['pos_y']],
        '_entry' => (int) $r['creature_entry']],
        sw_lm_rows($db, "SELECT n.*, COALESCE(NULLIF(l.Name, ''), t.name) AS name, c.name AS target, UPPER(a.username) LIKE 'RNDBOT%' AS tbot
            FROM {$n['char']}.character_nemesis n LEFT JOIN {$n['world']}.creature_template t ON t.entry = n.creature_entry
            LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = n.creature_entry AND l.locale = 'deDE'
            LEFT JOIN {$n['char']}.characters c ON c.guid = n.nemesis_target_guid LEFT JOIN {$n['auth']}.account a ON a.id = c.account
            ORDER BY n.`rank` DESC, n.last_seen_at DESC LIMIT 6"));

    // Tagebücher der KI-Begleiter (nur Bots)
    $f['tagebuch'] = array_map(fn($r) => ['autor' => $r['name'], 'titel' => function_exists('sw_p_title') ? sw_p_title($r['title']) : $r['title'],
        'auszug' => mb_strimwidth(preg_replace('/\s+/', ' ', $r['chapter_text']), 0, 600, ' …'), '_id' => (int) $r['id']],
        sw_lm_rows($db, "SELECT ch.id, ch.title, ch.chapter_text, c.name FROM {$n['char']}.mod_pbc_chronicle ch
            JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE UNIX_TIMESTAMP(ch.created_at) BETWEEN $from AND $to AND UPPER(a.username) LIKE 'RNDBOT%' ORDER BY ch.created_at DESC LIMIT 3"));
    // Begleiter-Bots schreiben über ihre Spieler: ohne Spielernamen-Freigabe Namen echter Spielercharaktere raus (öffentlich + an OpenRouter)
    if ($f['tagebuch'] && !sw_z_spielernamen()) {
        $real = array_column(sw_lm_rows($db, "SELECT DISTINCT c.name FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE UPPER(a.username) NOT LIKE 'RNDBOT%' AND CHAR_LENGTH(c.name) >= 2"), 'name');
        if ($real) {
            usort($real, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $rx = [];
            foreach (array_chunk($real, 400) as $chunk) {
                $rx[] = '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(fn($x) => preg_quote($x, '/'), $chunk)) . ')(?![\p{L}\p{N}])/u';
            }
            $ok = true;
            foreach ($f['tagebuch'] as &$t) {
                foreach (['titel', 'auszug'] as $key) {
                    $clean = preg_replace($rx, 'ein Abenteurer', (string) $t[$key]);
                    if (is_string($clean)) $t[$key] = $clean; else $ok = false;
                }
            }
            unset($t);
            if (!$ok) $f['tagebuch'] = []; // lieber ohne Tagebuch als mit Spielernamen
        }
    }

    // Auktionshaus
    $f['auktionshaus'] = ['hinweis' => 'Laufende Angebote, noch nicht verkauft', 'angebote' => (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['char']}.auctionhouse")[0]['n'] ?? 0),
        'teuerste_angebote' => $erste ? [] : array_map(fn($r) => ['gegenstand' => $r['name'], 'sofortkaufpreis_gold' => (int) floor($r['buyoutprice'] / 10000)],
            sw_lm_rows($db, "SELECT COALESCE(NULLIF(l.Name, ''), t.name) AS name, ah.buyoutprice FROM {$n['char']}.auctionhouse ah
                JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
                LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
                WHERE t.RequiredLevel <= 60 AND t.Quality >= 3 AND ah.buyoutprice < 50000000 ORDER BY ah.buyoutprice DESC LIMIT 3"))]; // nur Seltenes/Episches; über 5000 Gold: Ausreißer

    // Welt im Moment
    $live = sw_lm_rows($db, "SELECT SUM(is_bot = 0) AS spieler, SUM(is_bot = 1) AS bots FROM {$n['char']}.sw_livemap WHERE upd >= UNIX_TIMESTAMP() - 30");
    // Spieler und Bots zusammen – getrennt las das Modell „0 Spieler“ als „keine Abenteurer unterwegs“
    $f['welt'] = ['abenteurer_gerade_unterwegs' => (int) ($live[0]['spieler'] ?? 0) + (int) ($live[0]['bots'] ?? 0)];
    $hol = function_exists('sw_p_data') ? (sw_p_data()['holidays'] ?? []) : [];
    $f['feste_laufend'] = array_values(array_unique(array_filter(array_map(fn($r) => $hol[(string) $r['holiday']][0] ?? null,
        sw_lm_rows($db, "SELECT holiday FROM {$n['char']}.sw_livemap_gameevents WHERE holiday <> 0 AND active = 1")))));

    // Redaktion: Geschichten statt Listen, Ratgeber-Rubriken, Kleinanzeigen, Leserbrief-Schreiber
    try {
        $f['geschichten'] = sw_z_geschichten($db, $n, $feed, $f, $from, $aus);
        $atlas = sw_z_atlas($db, $n);
        $spieler = [];
        $echt = sw_z_helden($db, $n, array_map(fn($e) => (int) $e['guid'], array_filter($feed, fn($e) => !(int) $e['is_bot'])));
        foreach ($echt as $h) if (!empty($h['echter_abenteurer'])) $spieler[$h['name']] = (int) $h['stufe'];
        $f['jagdtipp'] = sw_z_jagdtipp($db, $n, $atlas, $feed, $to, $spieler);
        $f['rohstoff'] = sw_z_rohstoff($db, $n, $atlas, $to);
        $f['kleinanzeigen'] = sw_z_kleinanzeigen($db, $n, $aus);
        $f['leserbrief_schreiber'] = sw_z_briefschreiber($db, $n, $feed, $f['geschichten']);
    } catch (Throwable $e) {
        error_log('[sw-zeitung] Redaktions-Fakten: ' . $e->getMessage());
    }
    // Abschied und Ankunft: Schlüssel mit _ → nie im Prompt (sw_z_texte / sw_z_fakten_json), nur für den Satz und die gespeicherten Fakten
    try {
        $ab = sw_z_abschied($db, $n, $from, $to, $aus);
        if ($ab) $f['_abschied'] = $ab;
    } catch (Throwable $e) {
        error_log('[sw-zeitung] Abschied und Ankunft: ' . $e->getMessage());
    }
    mysqli_close($db);
    return $f;
}

/**
 * Ruheständler, Rückkehrer und Neulinge im Zeitraum (Tabellen sw_bot_ruhestand / sw_bot_neuling, nur Bot-Konten).
 * Fehlen die Tabellen (z. B. Live ohne Ruhestand), bleibt das Ergebnis leer.
 */
function sw_z_abschied($db, array $n, int $from, int $to, array $aus): array {
    $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $rac = defined('SW_P_RACE') ? SW_P_RACE : [];
    $bot = "JOIN {$n['char']}.characters c ON c.guid = r.guid JOIN {$n['auth']}.account a ON a.id = c.account AND UPPER(a.username) LIKE 'RNDBOT%'";
    $map = fn(array $r) => ['name' => (string) $r['name'], 'stufe' => (int) $r['stufe'], 'volk' => (string) ($rac[(int) $r['race']] ?? ''),
        'klasse' => (string) ($cls[(int) $r['class']][0] ?? ''), 'stunden' => (int) round((int) ($r['played'] ?? 0) / 3600)];
    $ok = fn(array $r) => empty($aus[(int) $r['guid']]);
    $out = [
        'ruhestand' => array_map($map, array_values(array_filter(sw_lm_rows($db, "SELECT r.guid, r.name, r.race, r.class, r.level AS stufe, r.played
            FROM {$n['char']}.sw_bot_ruhestand r $bot WHERE r.aktiv = 1 AND r.seit BETWEEN $from AND $to ORDER BY r.played DESC LIMIT 60"), $ok))),
        'rueckkehr' => array_map($map, array_values(array_filter(sw_lm_rows($db, "SELECT r.guid, r.name, r.race, r.class, c.level AS stufe, r.played
            FROM {$n['char']}.sw_bot_ruhestand r $bot WHERE r.aktiv = 0 AND r.zurueck BETWEEN $from AND $to ORDER BY r.zurueck DESC LIMIT 20"), $ok))),
        'neulinge' => array_map($map, array_values(array_filter(sw_lm_rows($db, "SELECT r.guid, r.name, r.race, r.class, r.stufe, 0 AS played
            FROM {$n['char']}.sw_bot_neuling r $bot WHERE r.platziert BETWEEN $from AND $to ORDER BY r.stufe DESC, r.platziert LIMIT 60"), $ok))),
    ];
    return ($out['ruhestand'] || $out['rueckkehr'] || $out['neulinge']) ? $out : [];
}

// ---------------------------------------------------------------- Themenkonferenz: Geschichten aus den Ereignissen
/** Erfolge, die Bots beim Einrichten automatisch bekommen (Berufsstufen, Stufe N, Reiten) – keine Nachricht. */
const SW_Z_TRIVIAL = '/(^Stufe \d+$|geselle|experte|fachmann|lehrling|angler|koch|erste[rn]? hilfe|^traber$|^reiter|aufsatteln|repräsentant)/iu';

/** Ein Feed-Ereignis als kurzer Satzbaustein (für Leserbriefe und Spieler-Porträts). */
function sw_z_erlebnis(array $e): string {
    $ort = sw_z_area((int) $e['zone']);
    $in = $ort !== '' ? " in $ort" : '';
    switch ($e['type']) {
        case 'level': return 'Stufe ' . (int) $e['value'] . " erreicht$in";
        case 'defeat': case 'death': return 'unterlag ' . ($e['creature'] ?: 'einem Gegner') . $in;
        case 'rare': return 'besiegte den seltenen Gegner ' . ($e['creature'] ?: $e['target_name']) . $in;
        case 'boss': return 'bezwang ' . ($e['creature'] ?: $e['target_name']) . $in;
        case 'quest': return 'erfüllte die Aufgabe „' . $e['target_name'] . '“' . $in;
        case 'achievement': return 'Erfolg „' . $e['target_name'] . '“';
        case 'pvp': return 'besiegte ' . ($e['target_name'] ?: 'einen Gegner') . " im Kampf$in";
        case 'duel': return 'gewann ein Duell gegen ' . ($e['target_name'] ?: 'jemanden') . $in;
    }
    return '';
}

/** Steckbrief-Angaben zu Charakteren (Wesen nur erzählt, nie der KI-Prompt). Echte Spieler: Name nur mit Freigabe. */
/** Völker der Horde (alle anderen spielbaren Völker: Allianz). */
const SW_Z_HORDE_VOELKER = [2, 5, 6, 8, 10];
/** Heimatgebiete der Fraktionen (Gebiets-ID → Fraktion); alles andere ist umkämpft. */
const SW_Z_GEBIET_FRAKTION = [1 => 'Allianz', 12 => 'Allianz', 141 => 'Allianz', 40 => 'Allianz', 38 => 'Allianz', 148 => 'Allianz',
    14 => 'Horde', 215 => 'Horde', 85 => 'Horde', 17 => 'Horde', 130 => 'Horde'];
const SW_Z_HORDE_STAEDTE = ['Orgrimmar', 'Undercity', 'Unterstadt', 'Thunder Bluff', 'Donnerfels', 'Silvermoon', 'Silbermond'];

function sw_z_fraktion(int $race): string {
    return in_array($race, SW_Z_HORDE_VOELKER, true) ? 'Horde' : 'Allianz';
}

// ---------------------------------------------------------------- Figuren im Bild (SW-570)
// Das Textmodell schreibt die Bildszene frei („a creepy Undead rogue …“), das Bildmodell malte daraus ein Skelett und aus einer
// Trollin einen Mann. Darum hängen Build und Sonntag an jeden Bildauftrag: (1) eine feste Beschreibung jedes Volks, das in der Szene
// vorkommt – Untote ausdrücklich NICHT als Skelett –, (2) für die Figuren der Geschichte ihr echtes Aussehen aus der Spiel-DB
// (Volk, Geschlecht, Klasse, sichtbare Ausrüstung) und (3) ein vorhandenes Porträt des Steckbriefs als Vorlagebild.
const SW_Z_VOLK_BILD = [
    1 => ['human man', 'human woman'],
    2 => ['muscular green-skinned orc man with tusks', 'green-skinned orc woman with small tusks, athletic build'],
    3 => ['short, stout dwarf man with a long braided beard', 'short, sturdy dwarf woman with braided hair and no beard'],
    4 => ['tall night elf man with purple skin, glowing eyes and very long ears', 'tall, slender night elf woman with purple skin, glowing eyes and very long ears'],
    5 => ['Forsaken undead man', 'Forsaken undead woman'],
    6 => ['huge bull-headed tauren man with horns, hooves and fur', 'large cow-headed tauren woman with small horns, hooves and fur'],
    7 => ['tiny gnome man, only half the height of a human, with an oversized head, big nose, large ears and wild hair',
        'tiny gnome woman, only half the height of a human, with an oversized head, large ears and pigtails'],
    8 => ['tall blue-skinned jungle troll man with big tusks, long ears and a hunched posture',
        'tall, lanky blue-skinned jungle troll woman with small tusks, long ears and a tall mane of hair'],
    10 => ['slender blood elf man with long ears and glowing green eyes', 'slender blood elf woman with long ears and glowing green eyes'],
    11 => ['tall blue-skinned draenei man with horns, tendrils on the chin and hooves', 'tall blue-skinned draenei woman with small horns, a tail and hooves'],
];
// Untote der Horde sind Verlassene: verwesende Menschen mit Haut, keine Skelette (Rückmeldung User 07.12.2026).
const SW_Z_UNTOT_BILD = 'Forsaken undead are NOT skeletons and NOT skulls: they are dead humans who walk again – the whole body and face are still '
    . 'covered by grey-green, rotting skin, with sunken cheeks, a lipless or torn jaw, thin stringy hair and small glowing yellow eyes; '
    . 'bone shows only in a few small torn places (a patch of ribs, a forearm, the jawline). Gaunt and hunched, but clearly a person with a face.';
const SW_Z_VOLK_WORTE = [1 => 'humans?', 2 => 'orcs?', 3 => 'dwarf|dwarves', 4 => 'night ?elf|night ?elves|kaldorei', 5 => 'undead|forsaken|zombies?', 6 => 'tauren',
    7 => 'gnomes?', 8 => 'trolls?', 10 => 'blood ?elf|blood ?elves|sin.dorei', 11 => 'draenei'];

/**
 * Ergänzung für einen Bildauftrag: Volksbeschreibungen zu allen Völkern, die in $szene vorkommen (oder deren Figuren in $figuren stehen),
 * dazu die Figuren selbst. $figuren aus sw_z_figuren(). Liefert Text, der an den Prompt angehängt wird ('' = nichts zu ergänzen).
 */
function sw_z_bild_figuren(string $szene, array $figuren = []): string {
    $voelker = [];
    foreach (SW_Z_VOLK_WORTE as $race => $re) if (preg_match('/\b(' . $re . ')\b/i', $szene)) $voelker[$race] = true;
    foreach ($figuren as $f) $voelker[(int) $f['race']] = true;
    $t = '';
    if ($figuren) {
        $t .= ' The characters in this picture must look exactly like this (gender, race and gear are fixed; where the scene above names a different race or gender, these descriptions win): '
            . implode('; ', array_map(fn($f) => $f['text'], $figuren)) . '.';
    }
    if (isset($voelker[5])) $t .= ' ' . SW_Z_UNTOT_BILD;
    if (isset($voelker[7])) $t .= ' Gnomes are tiny, about half the height of a human.';
    return $t;
}

/**
 * Figuren einer Geschichte (Namen aus fakten.namen bzw. namen) mit Aussehen aus der Spiel-DB, höchstens $max.
 * [['guid','name','race','gender','text' => englische Beschreibung,'bild' => Anhang-ID eines Porträts oder 0], …]
 */
function sw_z_figuren(array $geschichte, int $max = 3): array {
    $namen = array_values(array_unique(array_filter(array_map('strval', array_merge((array) ($geschichte['fakten']['namen'] ?? []), (array) ($geschichte['namen'] ?? []))),
        fn($x) => $x !== '' && $x !== 'ein Abenteurer')));
    if (!$namen || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return [];
    $n = sw_lm_db_names();
    $in = implode(',', array_map(fn($x) => "'" . mysqli_real_escape_string($db, $x) . "'", array_slice($namen, 0, $max)));
    $klassen = [1 => 'warrior', 2 => 'paladin', 3 => 'hunter', 4 => 'rogue', 5 => 'priest', 6 => 'death knight', 7 => 'shaman', 8 => 'mage', 9 => 'warlock', 11 => 'druid'];
    $ruestung = [1 => 'cloth', 2 => 'leather', 3 => 'mail', 4 => 'plate'];
    $out = [];
    foreach (sw_lm_rows($db, "SELECT guid, name, race, class, gender FROM {$n['char']}.characters WHERE deleteDate IS NULL AND name IN ($in)") as $c) {
        $guid = (int) $c['guid'];
        $w = (int) $c['gender'] === 1;
        // sichtbare Ausrüstung (englische Namen, das Bildmodell kennt die Gegenstände eher englisch): Kopf, Schultern, Brust, Umhang, Waffen
        $teile = []; $art = '';
        foreach (sw_lm_rows($db, "SELECT ci.slot, t.name, t.class, t.subclass FROM {$n['char']}.character_inventory ci
                JOIN {$n['char']}.item_instance ii ON ii.guid = ci.item JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
                WHERE ci.guid = $guid AND ci.bag = 0 AND ci.slot IN (0, 2, 4, 14, 15, 16" . ((int) $c['class'] === 3 ? ', 17' : '') . ") ORDER BY ci.slot") as $it) {
            $teile[] = (string) $it['name'];
            if ((int) $it['slot'] === 4 && (int) $it['class'] === 4) $art = $ruestung[(int) $it['subclass']] ?? '';
        }
        if ($art === '' && in_array((int) $c['class'], [5, 8, 9], true)) $art = 'cloth';
        $volk = SW_Z_VOLK_BILD[(int) $c['race']][$w ? 1 : 0] ?? 'adventurer';
        $text = $c['name'] . ' (' . ($w ? 'FEMALE' : 'MALE') . ' ' . ($klassen[(int) $c['class']] ?? 'adventurer') . '): a ' . $volk
            . ($w ? ' – clearly a woman: feminine face, female figure and bust, no beard' : '')   // Probe 07.12.: „FEMALE“ allein malte die Trollin als Mann
            . ($art !== '' ? ", in $art armour" : '') . ($teile ? ' – gear: ' . implode(', ', $teile) : '');
        $bild = 0;
        if (function_exists('sw_sb_table')) {
            global $wpdb;
            $bild = (int) $wpdb->get_var($wpdb->prepare('SELECT image_id FROM ' . sw_sb_table() . ' WHERE guid = %d', $guid));
            if ($bild && !get_attached_file($bild)) $bild = 0;
        }
        $out[array_search((string) $c['name'], $namen, true)] = ['guid' => $guid, 'name' => (string) $c['name'], 'race' => (int) $c['race'],
            'gender' => (int) $c['gender'], 'text' => $text, 'bild' => $bild];
    }
    mysqli_close($db);
    ksort($out);
    return array_values($out);
}

/**
 * Bildauftrag (Inhalt für sw_so_bilder) aus Prompt + Figuren: liegen Porträts vor, gehen sie als Vorlagebilder mit
 * (nur für Gesicht, Hautfarbe, Haare und Ausrüstung – den Stil gibt der Text vor).
 */
function sw_z_bild_inhalt(string $prompt, array $figuren): array {
    $teile = [['type' => 'text', 'text' => $prompt]];
    $refs = [];
    foreach ($figuren as $f) {
        if (empty($f['bild']) || !function_exists('sw_so_datei_b64')) continue;
        $b64 = sw_so_datei_b64((string) get_attached_file((int) $f['bild']));
        if ($b64 !== '') { $refs[] = $f['name']; $teile[] = ['type' => 'image_url', 'image_url' => ['url' => $b64]]; }
    }
    if ($refs) $teile[0]['text'] .= ' Reference image(s) in this order: ' . implode(', ', $refs)
        . ' – use them only for face, skin, hair and armour colours of these characters; redraw everything in the style described above.';
    return $teile;
}

function sw_z_helden($db, array $n, array $guids): array {
    $guids = array_values(array_unique(array_filter(array_map('intval', $guids))));
    if (!$guids) return [];
    $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $rac = defined('SW_P_RACE') ? SW_P_RACE : [];
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level, c.zone, g.name AS gilde,
            UPPER(a.username) LIKE 'RNDBOT%' AS bot, p.personality
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member gm ON gm.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = gm.guildid
        LEFT JOIN {$n['char']}.mod_ollama_chat_personality p ON p.guid = c.guid
        WHERE c.guid IN (" . implode(',', $guids) . ")") as $r) {
        $bot = (int) $r['bot'] === 1;
        $named = $bot || sw_z_spielernamen();
        $h = ['name' => $named ? (string) $r['name'] : 'ein Abenteurer', 'volk' => (string) ($rac[(int) $r['race']] ?? ''),
            'klasse' => (string) ($cls[(int) $r['class']][0] ?? ''), 'stufe' => (int) $r['level'],
            'geschlecht' => (int) $r['gender'] === 1 ? 'weiblich' : 'männlich', 'haelt_sich_gerade_auf_in' => sw_z_area((int) $r['zone']),
            'fraktion' => sw_z_fraktion((int) $r['race'])];
        if ($named && !empty($r['gilde'])) $h['gilde'] = (string) $r['gilde'];
        if (!$bot) $h['echter_abenteurer'] = true;
        elseif (!empty($r['personality']) && function_exists('sw_sb_wesen')) {
            $w = sw_sb_wesen(['name' => $r['name'], 'gender' => $r['gender'], 'personality' => $r['personality']]);
            if ($w !== '') $h['wesen'] = $w;
        }
        $out[(int) $r['guid']] = $h;
    }
    return $out;
}

/**
 * Geschichten der letzten Ausgaben (gegen Wiederholungen und für echte Fortsetzungen).
 * "alter" = 0 für die jüngste Ausgabe; "aufmacher" = war dort der Aufmacher (ältere Ausgaben ohne Kennung: erste Geschichte).
 */
function sw_z_frueher(int $anzahl = 3): array {
    $out = [];
    foreach (get_posts(['category_name' => SW_Z_CAT, 'post_status' => 'publish', 'numberposts' => $anzahl, 'fields' => 'ids', 'suppress_filters' => true]) as $alter => $id) {
        $liste = array_values(array_filter((array) json_decode((string) get_post_meta($id, 'sw_zeitung_geschichten', true), true), 'is_array'));
        $mitKennung = (bool) array_filter($liste, fn($s) => array_key_exists('aufmacher', $s));
        foreach ($liste as $i => $s) {
            $out[] = ['datum' => get_the_date('j. F', $id), 'alter' => $alter, 'aufmacher' => $mitKennung ? !empty($s['aufmacher']) : $i === 0] + $s;
        }
    }
    return $out;
}

/**
 * Sucht im Feed nach Geschichten (Pechsträhne, Gegner des Tages, David gegen Goliath, Senkrechtstarter, Weitgereist,
 * Nemesis, Kopfgeld, Belagerung, echte Abenteurer unterwegs …), bewertet sie und hängt Vorgeschichten früherer Ausgaben an.
 */
function sw_z_geschichten($db, array $n, array $feed, array $f, int $from, array $aus): array {
    $zeit = fn($e) => wp_date('H:i', (int) $e['ts']);
    $by = [];
    $echt = [];
    foreach ($feed as $e) {
        $by[(int) $e['guid']][] = $e;
        if (!(int) $e['is_bot']) $echt[(int) $e['guid']] = true;
    }
    $st = [];
    $add = function (string $key, string $art, string $ressort, int $score, array $fakten, array $subjekte, int $held = 0) use (&$st) {
        if (!isset($st[$key]) || $st[$key]['score'] < $score) $st[$key] = compact('key', 'art', 'ressort', 'score', 'fakten', 'subjekte') + ['_held' => $held];
    };
    $trivial = SW_Z_TRIVIAL;

    foreach ($by as $g => $evs) {
        $nd = array_values(array_filter($evs, fn($e) => in_array($e['type'], ['defeat', 'death'], true)));
        if (count($nd) >= 2) {
            $add("pech:$g", 'Pechsträhne', 'polizei', 8 * min(6, count($nd)), ['anzahl_niederlagen' => count($nd),
                'niederlagen' => array_map(fn($e) => ['gegner' => $e['creature'] ?: 'unbekannt', 'gegner_stufe' => (int) $e['clevel'],
                    'eigene_stufe' => (int) $e['level'], 'ort' => sw_z_area((int) $e['zone']), 'zeit' => $zeit($e)], array_slice($nd, 0, 6))],
                array_merge(["held:$g"], array_values(array_unique(array_map(fn($e) => 'gegner:' . (int) $e['target_entry'], array_filter($nd, fn($e) => (int) $e['target_entry'] > 0))))), $g);
        }
        $lv = array_values(array_filter($evs, fn($e) => $e['type'] === 'level'));
        if (count($lv) >= 4) {
            $add("aufstieg:$g", 'Senkrechtstarter', 'abenteuer', 3 * count($lv), ['von_stufe' => (int) $lv[0]['value'] - 1, 'bis_stufe' => (int) end($lv)['value'],
                'orte' => array_values(array_unique(array_filter(array_map(fn($e) => sw_z_area((int) $e['zone']), $lv))))], ["held:$g"], $g);
        }
        $orte = array_values(array_unique(array_filter(array_map(fn($e) => sw_z_area((int) $e['zone']), $evs))));
        if (count($orte) >= 3) $add("reise:$g", 'Weitgereist', 'abenteuer', 4 * count($orte), ['orte_in_reihenfolge' => array_slice($orte, 0, 8)], ["held:$g"], $g);
        // Echte Abenteurer kommen vor, sobald sie etwas erlebt haben (Porträt, wenn keine andere Geschichte sie trägt)
        if (!empty($echt[$g])) {
            $mehr = array_values(array_filter($evs, fn($e) => in_array($e['type'], ['level', 'rare', 'boss', 'quest', 'defeat', 'death', 'pvp', 'duel'], true)
                || ($e['type'] === 'achievement' && !preg_match($trivial, (string) $e['target_name']))));
            if ($mehr) {
                $add("spieler:$g", 'Unterwegs gesichtet', 'abenteuer', 18 + 2 * min(10, count($mehr)), ['erlebnisse' => array_values(array_unique(array_map('sw_z_erlebnis', array_slice($mehr, -10)))),
                    'orte' => array_slice($orte, 0, 6)], ["held:$g"], $g);
            }
        }
    }

    $foes = [];
    foreach ($feed as $e) if (in_array($e['type'], ['defeat', 'death'], true) && (int) $e['target_entry'] > 0) $foes[(int) $e['target_entry']][] = $e;
    foreach ($foes as $entry => $evs) {
        // Gezähmte Tiere von Jäger-Bots behalten die Kreatur-ID: Ein Löwe der Stufe 23, der auf dem Schlachtfeld Stufe-60-Spieler
        // erlegt, ist ein Begleiter und kein Gegner. Solche Opfer zählen nicht (Schlachtfelder ganz, sonst mehr als 12 Stufen Abstand).
        $evs = array_values(array_filter($evs, fn($e) => !(defined('SW_SO_SCHLACHTFELDER') && isset(SW_SO_SCHLACHTFELDER[(int) $e['zone']]))
            && (int) $e['level'] <= (int) $e['clevel'] + 12));
        if (count($evs) < 2) continue;
        $add("gegner:$entry", 'Gegner des Tages', 'polizei', 5 * min(16, count($evs)) + ((int) $evs[0]['crank'] > 0 ? 8 : 0), ['gegner' => $evs[0]['creature'],
            'gegner_stufe' => (int) $evs[0]['clevel'], 'elite_oder_boss' => (int) $evs[0]['crank'] > 0, 'anzahl_opfer' => count($evs),
            'opfer' => array_map(fn($e) => ['name' => sw_z_name($e), 'stufe' => (int) $e['level'], 'ort' => sw_z_area((int) $e['zone']), 'zeit' => $zeit($e)], array_slice($evs, 0, 8))],
            ["gegner:$entry"]);
    }

    foreach ($feed as $e) {
        $g = (int) $e['guid'];
        if ($e['type'] === 'rare' || $e['type'] === 'boss') {
            $boss = $e['type'] === 'boss';
            $diff = (int) $e['clevel'] - (int) $e['level'];
            if (!$boss && $diff < 2) continue;
            $add(($boss ? 'boss:' : 'david:') . $g . ':' . (int) $e['target_entry'], $boss ? 'Boss bezwungen' : 'David gegen Goliath', 'abenteuer',
                ($boss ? 30 : 8) + max(0, $diff) * 3, ['gegner' => $e['creature'] ?: $e['target_name'], 'gegner_stufe' => (int) $e['clevel'], 'eigene_stufe' => (int) $e['level'],
                    'gegner_art' => $boss ? 'Boss' : 'seltener Gegner', 'ort' => sw_z_area((int) $e['zone']), 'zeit' => $zeit($e)],
                ["held:$g", 'gegner:' . (int) $e['target_entry']], $g);
        } elseif ($e['type'] === 'quest') {
            $add("quest:$g:" . (int) $e['target_entry'], 'Große Aufgabe erfüllt', 'abenteuer', 7, ['aufgabe' => $e['target_name'], 'eigene_stufe' => (int) $e['level'],
                'ort' => sw_z_area((int) $e['zone']), 'zeit' => $zeit($e)], ["held:$g", 'quest:' . (int) $e['target_entry']], $g);
        }
    }

    foreach ($f['belagerungen'] ?? [] as $s) {
        $add('belagerung:' . $s['stadt'], 'Belagerung', 'chef', 50, $s, ['stadt:' . $s['stadt']]);
    }
    if (!empty($f['pvp'])) $add('pvp', 'Kämpfe zwischen den Fraktionen', 'polizei', 10 + 4 * count($f['pvp']), ['kaempfe' => $f['pvp']], ['pvp']);
    foreach ($f['nemesis'] ?? [] as $nm) {
        if ($nm['rang'] < 2 && !$nm['neu']) continue;
        $add('nemesis:' . $nm['id'], 'Nemesis', 'polizei', 8 + 4 * $nm['rang'] + ($nm['neu'] ? 6 : 0), array_intersect_key($nm, array_flip(['name', 'rang', 'eigenschaften', 'ort', 'opfer', 'zuletzt', 'neu'])),
            ['nemesis:' . $nm['id']]);
    }
    foreach (sw_lm_rows($db, "SELECT k.character_guid AS guid, k.character_name AS name, k.kill_count, k.bounty_kill_count, k.revenge_kill_count, k.highest_rank_killed,
            UPPER(a.username) LIKE 'RNDBOT%' AS is_bot
        FROM {$n['char']}.character_nemesis_monthly_kills k LEFT JOIN {$n['auth']}.account a ON a.id = k.account_id
        WHERE k.last_kill_at >= $from ORDER BY k.kill_count DESC LIMIT 3") as $k) {
        if (!empty($aus[(int) $k['guid']])) continue;
        $add('kopfgeld:' . (int) $k['guid'], 'Kopfgeldjäger', 'polizei', 10 + 3 * (int) $k['kill_count'], ['jaeger' => sw_z_name($k),
            'nemesis_erlegt_diesen_monat' => (int) $k['kill_count'], 'davon_mit_kopfgeld' => (int) $k['bounty_kill_count'], 'davon_rache' => (int) $k['revenge_kill_count'],
            'hoechster_rang_erlegt' => (int) $k['highest_rank_killed']], ['held:' . (int) $k['guid']], (int) $k['guid']);
    }
    if (!empty($f['erste_ausgabe']) && !empty($f['neue_gesichter'])) {
        $add('neue_gesichter', 'Neue Gesichter', 'abenteuer', 12, ['neue_gesichter' => $f['neue_gesichter']], ['neue_gesichter']);
    }

    // Fraktion je Geschichte: Held → sein Volk; Gegner des Tages → Mehrheit der Opfer; Belagerung → Stadt; sonst beide
    $rassen = [];
    $fguids = array_values(array_unique(array_map(fn($e) => (int) $e['guid'], array_filter($feed, fn($e) => in_array($e['type'], ['defeat', 'death'], true)))));
    if ($fguids) foreach (sw_lm_rows($db, "SELECT guid, race FROM {$n['char']}.characters WHERE guid IN (" . implode(',', $fguids) . ")") as $r) $rassen[(int) $r['guid']] = (int) $r['race'];
    foreach ($st as &$s) {
        $s['fraktion'] = 'beide';
        if (str_starts_with($s['key'], 'gegner:')) {
            $z = ['Horde' => 0, 'Allianz' => 0];
            foreach ($foes[(int) substr($s['key'], 7)] ?? [] as $e) if (isset($rassen[(int) $e['guid']])) $z[sw_z_fraktion($rassen[(int) $e['guid']])]++;
            $sum = array_sum($z);
            if ($sum) $s['fraktion'] = $z['Horde'] >= 0.7 * $sum ? 'Horde' : ($z['Allianz'] >= 0.7 * $sum ? 'Allianz' : 'beide');
        } elseif (str_starts_with($s['key'], 'belagerung:')) {
            $s['fraktion'] = in_array(substr($s['key'], 11), SW_Z_HORDE_STAEDTE, true) ? 'Horde' : 'Allianz';
        }
    }
    unset($s);

    // Helden-Steckbriefe, Bonus für echte Abenteurer, Vorgeschichten aus früheren Ausgaben
    $helden = sw_z_helden($db, $n, array_column($st, '_held'));
    $frueher = sw_z_frueher();
    foreach ($st as $k => &$s) {
        $g = (int) $s['_held'];
        if ($g) {
            if (empty($helden[$g])) { unset($st[$k]); continue; }
            // Porträts nur für echte Abenteurer (entscheidend ist das Konto, nicht die Feed-Kennung)
            if (str_starts_with($s['key'], 'spieler:') && empty($helden[$g]['echter_abenteurer'])) { unset($st[$k]); continue; }
            $s['held'] = $helden[$g];
            $s['fraktion'] = $helden[$g]['fraktion'];
            $erf = array_values(array_unique(array_filter(array_map(fn($e) => $e['type'] === 'achievement' && !preg_match($trivial, (string) $e['target_name']) ? $e['target_name'] : null, $by[$g] ?? []))));
            if ($erf) $s['held']['erfolge_heute'] = array_slice($erf, 0, 5);
            if (!empty($helden[$g]['echter_abenteurer'])) $s['score'] += 25;
        }
        // Neues schlägt Altes: wer in den letzten Ausgaben schon stand, verliert Gewicht; nach zwei Tagen in Folge macht er Pause,
        // ein früherer Aufmacher wird es nicht noch einmal (siehe sw_z_redaktion)
        $tage = [];
        foreach ($frueher as $p) {
            if (array_intersect((array) ($p['subjekte'] ?? []), $s['subjekte'])) {
                $tage[(int) $p['alter']] = true;
                if (!empty($p['aufmacher'])) $s['war_aufmacher'] = true;
                $s['vorgeschichte'][] = ['ausgabe_vom' => $p['datum'], 'titel' => (string) ($p['titel'] ?? '')];
            }
        }
        if ($tage) {
            if (isset($tage[0], $tage[1])) { unset($st[$k]); continue; }
            $s['wiederholung'] = count($tage);
            $s['score'] -= (!empty($s['held']['echter_abenteurer']) ? 12 : 25) * count($tage) + (!empty($s['war_aufmacher']) ? 20 : 0);
        }
        if (!empty($s['vorgeschichte'])) $s['vorgeschichte'] = array_slice($s['vorgeschichte'], 0, 2);
    }
    unset($s);
    usort($st, fn($a, $b) => $b['score'] <=> $a['score']);
    // je Held höchstens zwei Geschichten, je Art höchstens drei (echte Abenteurer immer)
    $proHeld = [];
    $proArt = [];
    $st = array_values(array_filter($st, function ($s) use (&$proHeld, &$proArt) {
        $g = (int) $s['_held'];
        if ($g) {
            $proHeld[$g] = ($proHeld[$g] ?? 0) + 1;
            if ($proHeld[$g] > 2) return false;
        }
        if (!empty($s['held']['echter_abenteurer'])) return true;
        $proArt[$s['art']] = ($proArt[$s['art']] ?? 0) + 1;
        return $proArt[$s['art']] <= 3;
    }));
    // Allianz und Horde ausgewogen: eine Seite liegt höchstens eine Geschichte vorn, solange die andere noch Kandidaten hat
    // (Horde-Figuren verlieren im Feed deutlich öfter, sonst kippt die Zeitung zur Horde)
    $out = [];
    $z = ['Horde' => 0, 'Allianz' => 0];
    while ($st && count($out) < 16) {
        foreach ($st as $i => $s) {
            $fr = $s['fraktion'] ?? 'beide';
            if (isset($z[$fr])) {
                $ander = $fr === 'Horde' ? 'Allianz' : 'Horde';
                if ($z[$fr] > $z[$ander] && array_filter($st, fn($x) => ($x['fraktion'] ?? '') === $ander)) continue;
                $z[$fr]++;
            }
            $out[] = $s;
            unset($st[$i]);
            continue 2;
        }
        break;
    }
    return $out;
}

// ---------------------------------------------------------------- Weltatlas (Gegner und Sammelstellen je Gebiet, wöchentlich neu)
/** Sammelbare Rohstoffe: Item → [Beruf, nötige Fertigkeit]. */
const SW_Z_ROHSTOFFE = [
    2770 => ['Bergbau', 1], 2771 => ['Bergbau', 65], 2775 => ['Bergbau', 75], 2772 => ['Bergbau', 125], 2776 => ['Bergbau', 155],
    3858 => ['Bergbau', 175], 7911 => ['Bergbau', 230], 11370 => ['Bergbau', 230], 10620 => ['Bergbau', 245],
    2447 => ['Kräuterkunde', 1], 765 => ['Kräuterkunde', 1], 2449 => ['Kräuterkunde', 15], 785 => ['Kräuterkunde', 50], 2450 => ['Kräuterkunde', 70],
    3820 => ['Kräuterkunde', 85], 2453 => ['Kräuterkunde', 100], 3355 => ['Kräuterkunde', 115], 3369 => ['Kräuterkunde', 120], 3356 => ['Kräuterkunde', 125],
    3357 => ['Kräuterkunde', 150], 3818 => ['Kräuterkunde', 160], 3821 => ['Kräuterkunde', 170], 3358 => ['Kräuterkunde', 185], 3819 => ['Kräuterkunde', 195],
    4625 => ['Kräuterkunde', 205], 8831 => ['Kräuterkunde', 210], 8836 => ['Kräuterkunde', 220], 8838 => ['Kräuterkunde', 230], 8839 => ['Kräuterkunde', 235],
    8845 => ['Kräuterkunde', 245], 8846 => ['Kräuterkunde', 250], 13464 => ['Kräuterkunde', 260], 13463 => ['Kräuterkunde', 270],
    13465 => ['Kräuterkunde', 280], 13466 => ['Kräuterkunde', 285], 13467 => ['Kräuterkunde', 290], 13468 => ['Kräuterkunde', 300],
];
const SW_Z_KREATURTYP = [1 => 'Wildtier', 2 => 'Drachkin', 3 => 'Dämon', 4 => 'Elementar', 5 => 'Riese', 6 => 'Untoter', 7 => 'Humanoider', 9 => 'Mechanisch', 10 => 'Wesen'];
const SW_Z_BAENDER = [[1, 10], [10, 20], [20, 30], [30, 40], [40, 50], [50, 60]];

/** Höchste freigeschaltete Stufe (Zeitalter-Phase, features/_widgets.php) – Tipps sollen nur Erreichbares empfehlen. */
function sw_z_stufe_max(): int {
    $m = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 0) : 0;
    return $m > 0 ? $m : 60;   // Phase unbekannt: keine Grenze
}

/** Höchste Berufsfertigkeit, die man mit dieser Stufe lernen kann (Geselle ab 10, Experte ab 20, Fachmann ab 35). */
function sw_z_fertigkeit_max(int $stufe): int {
    return $stufe >= 35 ? 300 : ($stufe >= 20 ? 225 : ($stufe >= 10 ? 150 : 75));
}

/** Gebiete der Livemap (meta.json: bounds = [y1, y2, x1, x2] aus WorldMapArea). */
function sw_z_zonen(): array {
    $out = [];
    foreach ((function_exists('sw_p_meta') ? sw_p_meta()['zones'] ?? [] : []) as $z) {
        $b = $z['bounds'] ?? null;
        if (!is_array($b) || count($b) < 4) continue;
        $out[] = ['map' => (int) $z['map'], 'area' => (int) $z['area'], 'name' => (string) $z['name'], 'x' => [min($b[2], $b[3]), max($b[2], $b[3])],
            'y' => [min($b[0], $b[1]), max($b[0], $b[1])], 'f' => abs(($b[0] - $b[1]) * ($b[2] - $b[3]))];
    }
    return $out;
}

/** Kleinstes Gebiet, dessen Rechteck den Punkt enthält. */
function sw_z_zone_at(array $zonen, int $map, float $x, float $y): ?int {
    $best = null;
    foreach ($zonen as $i => $z) {
        if ($z['map'] !== $map || $x < $z['x'][0] || $x > $z['x'][1] || $y < $z['y'][0] || $y > $z['y'][1]) continue;
        if ($best === null || $z['f'] < $zonen[$best]['f']) $best = $i;
    }
    return $best;
}

function sw_z_atlas($db, array $n): array {
    $a = get_option('sw_z_atlas');
    if (is_array($a) && (int) ($a['v'] ?? 0) === 3 && (int) ($a['ts'] ?? 0) > time() - 7 * 86400) return $a;
    $zonen = sw_z_zonen();
    if (!$zonen) return [];
    $C = 200;
    // Gebietsraster aus echten Ortsangaben: Weltobjekte mit zoneId und Feed-Ereignisse (Mehrheit je Zelle).
    // Die Rechtecke aus WorldMapArea überlappen stark und dienen nur noch als Rückfall.
    $byArea = [];
    foreach ($zonen as $i => $zz) $byArea[$zz['area']] ??= $i;
    $votes = [];
    foreach ([
        "SELECT map, ROUND(position_x / $C) AS gx, ROUND(position_y / $C) AS gy, zoneId AS a, COUNT(*) AS n FROM {$n['world']}.gameobject
            WHERE map IN (0, 1) AND zoneId <> 0 GROUP BY map, gx, gy, a",
        "SELECT map, ROUND(x / $C) AS gx, ROUND(y / $C) AS gy, zone AS a, COUNT(*) AS n FROM {$n['char']}.sw_livemap_feed
            WHERE map IN (0, 1) AND zone <> 0 GROUP BY map, gx, gy, a",
    ] as $q) {
        foreach (sw_lm_rows($db, $q) as $r) {
            $votes["{$r['map']}:{$r['gx']}:{$r['gy']}"][(int) $r['a']] = ($votes["{$r['map']}:{$r['gx']}:{$r['gy']}"][(int) $r['a']] ?? 0) + (int) $r['n'];
        }
    }
    $grid = [];
    foreach ($votes as $k => $v) { arsort($v); $grid[$k] = (int) array_key_first($v); }
    $wo = function (int $map, int $gx, int $gy) use ($grid, $byArea, $zonen, $C): ?int {
        foreach ([[0, 0], [1, 0], [-1, 0], [0, 1], [0, -1], [1, 1], [-1, -1], [1, -1], [-1, 1]] as [$dx, $dy]) {
            $a = $grid["$map:" . ($gx + $dx) . ':' . ($gy + $dy)] ?? null;
            if ($a !== null) return $byArea[$a] ?? null; // Städte/Instanzen ohne eigenes Gebiet: nicht zählen
        }
        return sw_z_zone_at($zonen, $map, $gx * $C, $gy * $C);
    };
    $z = [];
    foreach (sw_lm_rows($db, "SELECT c.map, ROUND(c.position_x / $C) AS gx, ROUND(c.position_y / $C) AS gy, t.entry, t.minlevel, t.maxlevel, t.type, t.`rank`, COUNT(*) AS n
        FROM {$n['world']}.creature c JOIN {$n['world']}.creature_template t ON t.entry = c.id
        WHERE c.map IN (0, 1) AND t.npcflag = 0 AND t.type NOT IN (8, 11, 12, 13) AND t.minlevel BETWEEN 1 AND 63 AND t.maxlevel > 1
        GROUP BY c.map, gx, gy, t.entry") as $r) {
        $i = $wo((int) $r['map'], (int) $r['gx'], (int) $r['gy']);
        if ($i === null) continue;
        $cnt = (int) $r['n'];
        $e = (int) $r['entry'];
        $rank = (int) $r['rank'];
        $z[$i]['total'] = ($z[$i]['total'] ?? 0) + $cnt;
        if ($rank === 1 || $rank === 3) { $z[$i]['elite'] = ($z[$i]['elite'] ?? 0) + $cnt; continue; }
        if ($rank === 2 || $rank === 4) {
            $z[$i]['rares'][$e] ??= [$e, (int) $r['minlevel'], (int) $r['maxlevel'], $rank, (int) $r['map'], $r['gx'] * $C, $r['gy'] * $C];
            continue;
        }
        $z[$i]['lv'][(int) $r['minlevel']] = ($z[$i]['lv'][(int) $r['minlevel']] ?? 0) + $cnt;
        $m = &$z[$i]['mobs'][$e];
        $m = [$e, ($m[1] ?? 0) + $cnt, (int) $r['minlevel'], (int) $r['maxlevel'], (int) $r['type']];
        unset($m);
        if ((int) $r['type'] === 1) $z[$i]['beast'] = ($z[$i]['beast'] ?? 0) + $cnt;
    }
    $out = ['v' => 3, 'ts' => time(), 'zonen' => [], 'rohstoffe' => []];
    foreach ($z as $i => $d) {
        if (empty($d['lv']) || array_sum($d['lv']) < 30) continue;
        ksort($d['lv']);
        $sum = array_sum($d['lv']);
        $acc = 0; $p = [];
        foreach ($d['lv'] as $l => $c) {
            $acc += $c;
            foreach ([20, 50, 80] as $q) if (!isset($p[$q]) && $acc >= $sum * $q / 100) $p[$q] = $l;
        }
        $mobs = array_values($d['mobs']);
        usort($mobs, fn($a, $b) => $b[1] <=> $a[1]);
        $out['zonen'][$i] = ['name' => $zonen[$i]['name'], 'area' => $zonen[$i]['area'], 'map' => $zonen[$i]['map'], 'p20' => $p[20], 'p50' => $p[50], 'p80' => $p[80],
            'gegner' => $sum, 'wildtiere' => (int) ($d['beast'] ?? 0), 'elite' => (int) ($d['elite'] ?? 0), 'mobs' => array_slice($mobs, 0, 10),
            'rares' => array_values($d['rares'] ?? [])];
    }
    $ids = implode(',', array_keys(SW_Z_ROHSTOFFE));
    $roh = [];
    foreach (sw_lm_rows($db, "SELECT g.map, ROUND(g.position_x / $C) AS gx, ROUND(g.position_y / $C) AS gy, lt.Item AS item, COUNT(DISTINCT g.guid) AS n
        FROM {$n['world']}.gameobject g JOIN {$n['world']}.gameobject_template gt ON gt.entry = g.id AND gt.type = 3
        JOIN {$n['world']}.gameobject_loot_template lt ON lt.Entry = gt.Data1 AND lt.Item IN ($ids) AND lt.Chance >= 50
        WHERE g.map IN (0, 1) GROUP BY g.map, gx, gy, lt.Item") as $r) {
        $i = $wo((int) $r['map'], (int) $r['gx'], (int) $r['gy']);
        if ($i === null) continue;
        $it = (int) $r['item'];
        $c = &$roh[$it][$i];
        $c = $c ?? [$i, 0, 0, 0.0, 0.0];
        $c[1] += (int) $r['n'];
        if ((int) $r['n'] > $c[2]) $c = [$i, $c[1], (int) $r['n'], $r['gx'] * $C, $r['gy'] * $C];
        unset($c);
    }
    foreach ($roh as $it => $zs) {
        $zs = array_values($zs);
        usort($zs, fn($a, $b) => $b[1] <=> $a[1]);
        $out['rohstoffe'][$it] = array_slice($zs, 0, 6);
    }
    if ($out['zonen']) update_option('sw_z_atlas', $out, false);
    return $out;
}

function sw_z_namen($db, array $n, string $art, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $rows = $art === 'item'
        ? sw_lm_rows($db, "SELECT t.entry AS id, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.SellPrice AS vk FROM {$n['world']}.item_template t
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN ($in)")
        : sw_lm_rows($db, "SELECT t.entry AS id, COALESCE(NULLIF(l.Name, ''), t.name) AS name FROM {$n['world']}.creature_template t
            LEFT JOIN {$n['world']}.creature_template_locale l ON l.entry = t.entry AND l.locale = 'deDE' WHERE t.entry IN ($in)");
    $out = [];
    foreach ($rows as $r) $out[(int) $r['id']] = $r;
    return $out;
}

function sw_z_geld(int $c): string {
    $g = intdiv($c, 10000); $s = intdiv($c % 10000, 100); $k = $c % 100;
    return trim(($g ? "$g Gold " : '') . ($s ? "$s Silber " : '') . ($k || (!$g && !$s) ? "$k Kupfer" : ''));
}

/**
 * Jagdtipp: ein Stufenband (jeden Tag das nächste), je ein Gebiet der Allianz, der Horde und ein umkämpftes (die ergiebigsten),
 * Seltene, Gefahren von heute. Keine Abenteurer mit Namen – der Ratgeber spricht alle Leser an.
 */
function sw_z_jagdtipp($db, array $n, array $atlas, array $feed, int $to, array $spieler = []): array {
    if (empty($atlas['zonen'])) return [];
    $tag = (int) wp_date('z', $to);
    $max = sw_z_stufe_max();   // 24.11.: Stufe 19 freigeschaltet, der Tipp empfahl trotzdem Gebiete für 50–60
    $baender = array_values(array_filter(SW_Z_BAENDER, fn($b) => $b[0] <= $max)) ?: [SW_Z_BAENDER[0]];
    $band = $baender[$tag % count($baender)];
    $band[1] = min($band[1], max($band[0], $max));
    // Städte (wenige Gegner) sind keine Jagdgründe
    $alle = array_filter($atlas['zonen'], fn($z) => $z['gegner'] >= 300 && $z['p50'] >= $band[0] && $z['p50'] <= $band[1]);
    uasort($alle, fn($a, $b) => $b['gegner'] <=> $a['gegner']);
    $kand = [];
    foreach (['Allianz', 'Horde', ''] as $seite) {
        foreach ($alle as $k => $z) {
            if (isset($kand[$k]) || (SW_Z_GEBIET_FRAKTION[(int) $z['area']] ?? '') !== $seite) continue;
            $kand[$k] = $z;
            break;
        }
    }
    foreach ($alle as $k => $z) if (count($kand) < 3 && !isset($kand[$k])) $kand[$k] = $z;
    if (!$kand) return [];
    $ent = [];
    foreach ($kand as $z) {
        foreach (array_slice($z['mobs'], 0, 4) as $m) $ent[] = $m[0];
        foreach ($z['rares'] as $r) $ent[] = $r[0];
    }
    $nm = sw_z_namen($db, $n, 'creature', $ent);
    $gebiete = [];
    $karte = null;
    foreach ($kand as $z) {
        $rares = array_values(array_filter($z['rares'], fn($r) => $r[2] >= $band[0] - 3 && $r[1] <= $band[1] + 3));
        $heute = array_values(array_filter($feed, fn($e) => (int) $e['zone'] === (int) $z['area']));
        $nied = array_count_values(array_filter(array_map(fn($e) => in_array($e['type'], ['defeat', 'death'], true) ? ($e['creature'] ?: null) : null, $heute)));
        arsort($nied);
        $gebiete[] = ['gebiet' => $z['name'], 'gegnerstufen' => $z['p20'] . '–' . $z['p80'], 'anteil_wildtiere_prozent' => (int) round(100 * $z['wildtiere'] / max(1, $z['gegner'])),
            'elitegegner_vorhanden' => $z['elite'] > 0,
            'haeufigste_gegner' => array_map(fn($m) => ['name' => $nm[$m[0]]['name'] ?? '', 'stufe' => $m[2] === $m[3] ? (string) $m[2] : "{$m[2]}–{$m[3]}",
                'art' => SW_Z_KREATURTYP[$m[4]] ?? ''], array_slice($z['mobs'], 0, 4)),
            'seltene' => array_map(fn($r) => ['name' => $nm[$r[0]]['name'] ?? '', 'stufe' => $r[1] === $r[2] ? (string) $r[1] : "{$r[1]}–{$r[2]}",
                'art' => $r[3] === 2 ? 'seltener Elitegegner' : 'seltener Gegner'], array_slice($rares, 0, 3)),
            'gebiet_gehoert_zu' => SW_Z_GEBIET_FRAKTION[(int) $z['area']] ?? 'umkämpft',
            'heute_niederlagen_von_abenteurern_hier' => array_sum($nied), 'heute_die_meisten_niederlagen_durch' => (string) (array_key_first($nied) ?? ''),
            'heute_von_abenteurern_erlegte_seltene_gegner' => count(array_filter($heute, fn($e) => $e['type'] === 'rare'))];
        if (!$karte && $rares) $karte = ['map' => $rares[0][4], 'x' => $rares[0][5], 'y' => $rares[0][6], 'name' => $nm[$rares[0][0]]['name'] ?? '', 'gebiet' => $z['name']];
    }
    return ['stufen' => $band[0] . '–' . $band[1], 'gebiete' => $gebiete, '_karte' => $karte];
}

/** Rohstoff des Tages: reihum Erz und Kraut, beste Fundgebiete, Marktpreis im Auktionshaus. */
function sw_z_rohstoff($db, array $n, array $atlas, int $to): array {
    $items = array_values(array_filter(array_keys(SW_Z_ROHSTOFFE), fn($i) => !empty($atlas['rohstoffe'][$i])));
    if (!$items) return [];
    // Nur Erreichbares (24.11.: Traumblatt, Kräuterkunde 270, Gegner 54–57 – bei freigeschalteter Stufe 19)
    $max = sw_z_stufe_max();
    $machbar = fn(array $c) => ($z = $atlas['zonen'][$c[0]] ?? null) && (int) $z['p20'] <= $max;
    $erreichbar = array_values(array_filter($items, fn($i) => SW_Z_ROHSTOFFE[$i][1] <= sw_z_fertigkeit_max($max)
        && array_filter($atlas['rohstoffe'][$i], $machbar)));
    if ($erreichbar) {
        $items = $erreichbar;
        foreach ($items as $i) $atlas['rohstoffe'][$i] = array_values(array_filter($atlas['rohstoffe'][$i], $machbar));   // nur Fundgebiete in Reichweite
    }
    $berg = array_values(array_filter($items, fn($i) => SW_Z_ROHSTOFFE[$i][0] === 'Bergbau'));
    $kraut = array_values(array_filter($items, fn($i) => SW_Z_ROHSTOFFE[$i][0] !== 'Bergbau'));
    $tag = (int) wp_date('z', $to);
    $liste = ($tag % 2 === 0 && $berg) || !$kraut ? $berg : $kraut;
    $it = $liste[intdiv($tag, 2) % count($liste)];
    $nm = sw_z_namen($db, $n, 'item', [$it]);
    $ah = sw_lm_rows($db, "SELECT COUNT(*) AS n, SUM(ii.count) AS stueck, MIN(ah.buyoutprice / GREATEST(ii.count, 1)) AS je FROM {$n['char']}.auctionhouse ah
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ii.itemEntry = $it AND ah.buyoutprice > 0")[0] ?? [];
    $orte = [];
    foreach ($atlas['rohstoffe'][$it] as $c) {
        $z = $atlas['zonen'][$c[0]] ?? null;
        $orte[] = ['gebiet' => $z['name'] ?? (sw_z_zonen()[$c[0]]['name'] ?? ''), 'fundstellen' => $c[1], 'gegnerstufen_dort' => $z ? $z['p20'] . '–' . $z['p80'] : ''];
    }
    $top = $atlas['rohstoffe'][$it][0];
    $zon = sw_z_zonen();
    return ['rohstoff' => $nm[$it]['name'] ?? '', 'beruf' => SW_Z_ROHSTOFFE[$it][0], 'noetige_fertigkeit' => SW_Z_ROHSTOFFE[$it][1],
        'fundstellen_gesamt' => array_sum(array_column($atlas['rohstoffe'][$it], 1)), 'beste_gebiete' => array_slice($orte, 0, 4),
        'auktionshaus' => ['angebote' => (int) ($ah['n'] ?? 0), 'stueck' => (int) ($ah['stueck'] ?? 0),
            'guenstigster_preis_je_stueck' => !empty($ah['je']) ? sw_z_geld((int) ceil((float) $ah['je'])) : ''],
        'haendler_zahlt_beim_verkauf_je_stueck' => sw_z_geld((int) ($nm[$it]['vk'] ?? 0)),
        '_karte' => ['map' => $zon[$top[0]]['map'] ?? 0, 'x' => $top[3], 'y' => $top[4], 'gebiet' => $orte[0]['gebiet'] ?? '']];
}

/** Kleinanzeigen aus echten Auktionen: zuerst Angebote echter Abenteurer (falls Namen frei), dann Bots. */
function sw_z_kleinanzeigen($db, array $n, array $aus): array {
    $sql = fn(string $wer, int $lim) => "SELECT c.guid, c.name, COALESCE(NULLIF(l.Name, ''), t.name) AS item, GREATEST(ii.count, 1) AS stueck, ah.buyoutprice, ah.startbid
        FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.characters c ON c.guid = ah.itemowner JOIN {$n['auth']}.account a ON a.id = c.account
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE ah.buyoutprice > 0 AND t.Quality >= 1 AND c.guid NOT IN (2,3,4) AND $wer ORDER BY RAND() LIMIT $lim";
    $rows = sw_z_spielernamen() ? array_filter(sw_lm_rows($db, $sql(sw_echt_sql(), 4)), fn($r) => empty($aus[(int) $r['guid']])) : [];
    $rows = array_merge(array_slice(array_values($rows), 0, 2), sw_lm_rows($db, $sql("UPPER(a.username) LIKE 'RNDBOT%'", 6)));
    return array_map(fn($r, $i) => ['nr' => $i + 1, 'verkaeufer' => $r['name'], 'ware' => $r['item'], 'stueck' => (int) $r['stueck'],
        'sofortkauf' => sw_z_geld((int) $r['buyoutprice']), 'mindestgebot' => sw_z_geld((int) $r['startbid'])], array_slice($rows, 0, 5), array_keys(array_slice($rows, 0, 5)));
}

/** Drei Bots, die heute etwas erlebt haben, schreiben Leserbriefe (nur Bots – echten Abenteurern legen wir keine Worte in den Mund). */
function sw_z_briefschreiber($db, array $n, array $feed, array $geschichten): array {
    $by = [];
    foreach ($feed as $e) {
        if (!(int) $e['is_bot'] || in_array($e['type'], ['login', 'logout'], true)) continue;
        if ($e['type'] === 'achievement' && preg_match(SW_Z_TRIVIAL, (string) $e['target_name'])) continue;
        $by[(int) $e['guid']][] = $e;
    }
    $by = array_filter($by, fn($evs) => count($evs) >= 2);
    if (!$by) return [];
    $schon = array_flip(array_map(fn($s) => (int) $s['_held'], array_slice($geschichten, 0, 8)));
    $g = array_keys(array_diff_key($by, $schon)) ?: array_keys($by);
    shuffle($g);
    $helden = sw_z_helden($db, $n, array_slice($g, 0, 12));
    $out = [];
    foreach (array_slice($g, 0, 12) as $guid) {
        if (empty($helden[$guid]['wesen'])) continue;
        // Bots, deren Stufe neu ausgewürfelt wurde (Feed-Stufen passen nicht zur jetzigen), erzählen sonst von „plötzlichen“ Sprüngen
        $lv = array_map(fn($e) => (int) $e['value'], array_filter($by[$guid], fn($e) => $e['type'] === 'level'));
        $fl = array_map(fn($e) => (int) $e['level'], $by[$guid]);
        if (($lv && abs(max($lv) - $helden[$guid]['stufe']) > 2) || ($fl && max($fl) - min($fl) > 6)) continue;
        $out[] = $helden[$guid] + ['erlebnisse_heute' => array_values(array_unique(array_filter(array_map('sw_z_erlebnis', array_slice($by[$guid], -8)))))];
        if (count($out) >= 3) break;
    }
    return $out;
}

// ---------------------------------------------------------------- OpenRouter
/** $koepfe: zusätzliche Köpfe, z. B. ['X-SW-Hintergrund' => '1'] – die KI-Weiche gibt dann 240 s statt 25 s und sperrt bei Fehlern nicht den Bot-Chat (SW-760). */
function sw_z_openrouter(array $body, int $timeout = 180, array $koepfe = []) {
    $key = sw_z_env('OPENROUTER_API_KEY');
    if ($key === '') { $f = new WP_Error('sw_z_key', 'OPENROUTER_API_KEY fehlt im CMS-Container.'); sw_z_ki_hinweis($f); return $f; }
    $r = wp_remote_post(sw_or_basis() . '/chat/completions', [
        'timeout' => $timeout,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json',
            'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Azeroth-Kurier'] + $koepfe,
        'body' => wp_json_encode($body),
    ]);
    if (is_wp_error($r)) { sw_z_ki_hinweis($r); return $r; }
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if (isset($j['usage']['cost'])) do_action('sw_z_kosten', (float) $j['usage']['cost'], (string) ($body['model'] ?? '')); // Kostenbuch (sw-sonntag.php)
    if (wp_remote_retrieve_response_code($r) !== 200 || !is_array($j)) {
        $f = new WP_Error('sw_z_api', 'OpenRouter: HTTP ' . wp_remote_retrieve_response_code($r) . ' ' . mb_substr(wp_remote_retrieve_body($r), 0, 300));
        sw_z_ki_hinweis($f); return $f;
    }
    sw_z_ki_hinweis(null);
    return $j;
}

/** Aufruf der KI gelungen (null) oder gescheitert (WP_Error): merkt es für den Administrator-Hinweis (sw-hinweise.php). Nie werfend. */
function sw_z_ki_hinweis($fehler): void {
    if (!function_exists('sw_hinweis_melden')) return;
    if ($fehler === null) sw_hinweis_ok('ki'); else sw_hinweis_melden('ki', $fehler->get_error_message());
}

function sw_z_texte(array $fakten) {
    $clean = json_decode(wp_json_encode($fakten), true);
    $strip = function (&$a) use (&$strip) {
        foreach ($a as $k => &$v) {
            if (is_string($k) && $k[0] === '_') { unset($a[$k]); continue; }
            if (is_array($v)) $strip($v);
        }
    };
    $strip($clean);
    $system = 'Du bist Chefredakteur des "Azeroth-Kurier", einer Tageszeitung, die in der Welt von World of Warcraft (' . sw_z_aera() . ') erscheint. Du schreibst auf Deutsch, lebendig und mit Augenzwinkern, im Ton einer '
        . 'Fantasy-Zeitung: Ausrufer, Gerüchte, Lob für Helden, Spott für Pechvögel. Strenge Regeln: Verwende ausschließlich die gelieferten '
        . 'Fakten. Erfinde keine Ereignisse, Namen, Zahlen oder Orte. Namen exakt übernehmen. "ein Abenteurer" bleibt anonym. '
        . 'Wenn ein Bereich leer ist, lass ihn weg. Keine Erwähnung von Bots, Servern, Spielern als Menschen oder Technik – '
        . 'alle sind Bewohner Azeroths. Antworte nur mit JSON.';
    $erste = !empty($fakten['erste_ausgabe']);
    if ($erste) {
        $system .= ' WICHTIG: Dies ist die allererste Ausgabe einer gerade erst entstandenen Welt. Schreibe leise, warm und erwartungsvoll statt '
            . 'laut: eine neue Welt erwacht, die Städte öffnen die Tore, das Auktionshaus hängt die ersten Angebote aus, kleine Abenteurer machen '
            . 'ihre ersten Schritte (erste_schritte, neue_gesichter). Keine Rekorde, keine "Ersten des Realms", keine großen Schlachten, kein Prahlen '
            . 'mit hohen Stufen oder Erfolgen – wer heute schon stark ist, war es einfach schon immer, das ist keine Nachricht. Rubrik "Eine neue Welt" '
            . 'als Aufmacher.';
    }
    $user = ($erste ? "Fakten des ersten Tages einer neu entstandenen Welt:\n" : "Fakten der letzten 24 Stunden:\n") . wp_json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Schreibe die heutige Ausgabe als JSON mit genau diesen Feldern: '
        . '{"schlagzeile": "kurz, packend", "unterzeile": "ein Satz", '
        . '"aufmacher": {"titel": "...", "text": "3 Absätze, durch \n\n getrennt", "bild": "englischer Bild-Prompt für eine gemalte Illustration der Szene"}, '
        . '"artikel": [{"rubrik": "Eine neue Welt|' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Belagerungen|' : '') . 'Bosse & Beute|Niederlagen|Neue Helden|Aus den Tagebüchern|Markt & Handel|Feste", '
        . '"titel": "...", "text": "1-2 Absätze", "bild": "englischer Bild-Prompt oder leer"}], '
        . '"steckbriefe": [{"id": Nemesis-id aus den Fakten, "text": "2 Sätze Warnung im Stil eines Steckbriefs"}], '
        . '"kurzmeldungen": ["3-6 Einzeiler"]}. '
        . 'Höchstens 6 Artikel; nur Rubriken, zu denen es Fakten gibt. Höchstens 2 Artikel mit Bild-Prompt (die wichtigsten). '
        . 'Bild-Prompts: Szene ohne Text und ohne Schrift, Stil "painted fantasy illustration, World of Warcraft art style, dramatic lighting".';
    $j = sw_z_openrouter(['model' => sw_z_env('CMS_NEWS_TEXT_MODEL', sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash')),
        'temperature' => 0.8, 'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]]);
    if (is_wp_error($j)) return $j;
    $txt = (string) ($j['choices'][0]['message']['content'] ?? '');
    $txt = trim(preg_replace('/^```(?:json)?|```$/m', '', $txt));
    $out = json_decode($txt, true);
    return is_array($out) && !empty($out['schlagzeile']) ? $out : new WP_Error('sw_z_json', 'Antwort des Sprachmodells war kein gültiges JSON: ' . mb_substr($txt, 0, 200));
}

// ---------------------------------------------------------------- Redaktion: Konferenz → Redakteure (parallel) → Lektorat
const SW_Z_REDAKTION = [
    'chef' => ['name' => 'Aldric Federkiel', 'titel' => 'Chefredakteur', 'rubrik' => 'Aufmacher',
        'stimme' => 'gewichtig und bildhaft, mit einem Schuss Pathos und trockenem Humor; ordnet ein, statt aufzuzählen; im Leitartikel mit klarer, augenzwinkernder Meinung'],
    'polizei' => ['name' => 'Grimma Eisenfaust', 'titel' => 'Polizeireporterin', 'rubrik' => 'Polizeibericht',
        'stimme' => 'Zwergin aus Eisenschmiede; knapp, trocken, im Ton eines Polizeiberichts mit schwarzem Humor; Tatort, Tathergang, Lage; warnt die Leser'],
    'abenteuer' => ['name' => 'Lyrael Sternwind', 'titel' => 'Reporterin für Abenteuer', 'rubrik' => 'Abenteuer & Heldentaten',
        'stimme' => 'Nachtelfe; erzählt spannend in Szenen, mit Landschaft, Stimmung und Wendepunkten; begeistert sich für Mut und große Wege'],
    'markt' => ['name' => 'Fizzwick Kupferzahn', 'titel' => 'Marktreporter', 'rubrik' => 'Markt & Handel',
        'stimme' => 'Goblin; schnell, geschäftstüchtig, liebt Preise und Schnäppchen, Sprüche wie „Zeit ist Geld, Freund!“'],
    'jagd' => ['name' => 'Brannoc Wildfährte', 'titel' => 'Jagdmeister', 'rubrik' => 'Jagdtipps',
        'stimme' => 'alter Tauren-Jäger; ruhig, erfahren, gibt handfeste Ratschläge wie ein Mentor, mit einer Prise Jägerweisheit'],
    'rohstoff' => ['name' => 'Mira Moosgrund', 'titel' => 'Kräuterkundige und Bergfrau', 'rubrik' => 'Wo findet man …?',
        'stimme' => 'Gnomin mit Spitzhacke und Kräuterbeutel; munter, praktisch, liebt Fundstellen und Zahlen'],
    'post' => ['name' => 'Die Redaktion', 'titel' => '', 'rubrik' => 'Leserbriefe', 'stimme' => ''],
];

/** Zeit und Kontinente für die Prompts – folgen der Höchststufe (sw_wg_stand in features/_widgets.php). */
function sw_z_aera(): string {
    $s = function_exists('sw_wg_stand') ? sw_wg_stand() : ['erweiterung' => 'Classic', 'welten' => 'Östliche Königreiche und Kalimdor'];
    return 'Zeit von ' . $s['erweiterung'] . ', ' . $s['welten'];
}

function sw_z_regeln(): string {
    return 'Du schreibst für den "Azeroth-Kurier", eine Tageszeitung in der Welt von World of Warcraft (' . sw_z_aera() . '). '
        . 'Sprache: Deutsch. Strenge Regeln: Verwende ausschließlich die gelieferten Fakten. Erfinde keine Ereignisse, Namen, Zahlen, Orte, Beute oder wörtlichen Zitate. '
        . 'Keine erfundenen Zeugen, Zitate, Wachen, Motive, Aussehen oder Volk eines Gegners und keine Ortsnamen außer denen in den Fakten (deutsche Namen, nie englische). '
        . 'Namen exakt übernehmen. "ein Abenteurer" bleibt anonym. Keine Erwähnung von Bots, Servern, KI, Spielern als Menschen oder Technik – alle sind Bewohner Azeroths. '
        . 'Keine Aufzählungen im Stil "X erreichte Stufe Y, Z erreichte Stufe W" – erzähle Szenen, Zusammenhänge, Folgen und was das Besondere ist. Zahlen sparsam einsetzen. '
        . 'Ein angegebenes "wesen" prägt, wie du über die Figur schreibst; schreibe es nicht ab und zitiere es nicht. '
        . 'Figuren mit "echter_abenteurer" sind Bewohner wie alle anderen: würdige sie gern, Spott nur freundlich. '
        . 'Der Kurier ist neutral zwischen Allianz und Horde: keine Seite ist "wir", "unsere" oder die Guten, beide werden mit gleichem Respekt beschrieben. '
        . 'Gibt es eine "vorgeschichte", stand das Thema schon in der Zeitung: erzähle nur, was seitdem neu ist, kurz und mit ganz neuen Worten – '
        . 'keine Sätze, Bilder, Wendungen oder Überschriften der früheren Ausgaben wiederholen, kein "traurige Routine". '
        . 'Schreibe "erstmals", "zum ersten Mal" oder "erste … aller Zeiten" nur, wenn die Fakten es belegen (bei Belagerungen: eroberungen_vorher). '
        . 'Belagerungen: Truppenzahlen sind Höchststände gleichzeitig („bis zu“), das Verhältnis von Heer und Stadtwachen ist immer gleich und keine Übermacht; '
        . 'jeder Heerführer kämpft auf der Seite, die bei „seite“ steht – nie die Seiten vertauschen, keine Anführer nennen, die nicht in den Fakten stehen. '
        . 'Überschriften in normaler deutscher Rechtschreibung: Verben und Adjektive klein (z. B. „Arenakampf-Chaos enthüllt!“). Antworte nur mit JSON.';
}

function sw_z_modell(string $env = 'CMS_NEWS_WRITER_MODEL'): string {
    return sw_z_env($env, sw_z_env('CMS_NEWS_TEXT_MODEL', sw_z_env('SW_LLM_OR_MODEL', 'deepseek/deepseek-v4-flash')));
}

function sw_z_anfrage(string $system, string $user, float $temp, int $max = 3000, string $env = 'CMS_NEWS_WRITER_MODEL'): array {
    return ['model' => sw_z_modell($env), 'temperature' => $temp, 'max_tokens' => $max, 'reasoning' => ['enabled' => false],
        'response_format' => ['type' => 'json_object'], 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
}

/** Antwort → JSON-Array (oder WP_Error). */
function sw_z_json($j) {
    if (is_wp_error($j)) return $j;
    $txt = trim(preg_replace('/^```(?:json)?|```$/m', '', (string) ($j['choices'][0]['message']['content'] ?? '')));
    $out = json_decode($txt, true);
    // Modelle schreiben gelegentlich echte Zeilenumbrüche in JSON-Zeichenketten → maskieren und erneut lesen
    if (!is_array($out)) $out = json_decode(preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"/s', fn($m) => str_replace(["\r", "\n", "\t"], ['\\r', '\\n', '\\t'], $m[0]), $txt), true);
    return is_array($out) ? $out : new WP_Error('sw_z_json', 'Kein gültiges JSON: ' . mb_substr($txt, 0, 160));
}

/** Mehrere OpenRouter-Anfragen gleichzeitig (Requests::request_multiple), sonst nacheinander. Schlüssel bleiben erhalten. */
function sw_z_openrouter_viele(array $bodies, int $timeout = 240): array {
    $key = sw_z_env('OPENROUTER_API_KEY');
    if ($key === '') return array_map(fn() => new WP_Error('sw_z_key', 'OPENROUTER_API_KEY fehlt im CMS-Container.'), $bodies);
    if (!class_exists('\WpOrg\Requests\Requests')) return array_map(fn($b) => sw_z_json(sw_z_openrouter($b, $timeout)), $bodies);
    $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json', 'HTTP-Referer' => home_url('/'), 'X-Title' => 'Silberwacht – Azeroth-Kurier'];
    $reqs = [];
    foreach ($bodies as $k => $b) $reqs[$k] = ['url' => sw_or_basis() . '/chat/completions', 'type' => 'POST', 'headers' => $headers, 'data' => wp_json_encode($b)];
    $out = [];
    try {
        $res = \WpOrg\Requests\Requests::request_multiple($reqs, ['timeout' => $timeout, 'connect_timeout' => 20]);
    } catch (Throwable $e) {
        return array_map(fn($b) => sw_z_json(sw_z_openrouter($b, $timeout)), $bodies);
    }
    foreach ($bodies as $k => $b) {
        $r = $res[$k] ?? null;
        if (!$r instanceof \WpOrg\Requests\Response || $r->status_code !== 200) {
            // ein Ausfall wird einzeln wiederholt
            $out[$k] = sw_z_json(sw_z_openrouter($b, $timeout));
            continue;
        }
        $dec = json_decode($r->body, true);
        if (isset($dec['usage']['cost'])) do_action('sw_z_kosten', (float) $dec['usage']['cost'], (string) ($b['model'] ?? ''));
        $out[$k] = sw_z_json($dec);
        // unbrauchbare Antwort (kaputtes oder abgeschnittenes JSON) → einmal einzeln neu anfragen
        if (is_wp_error($out[$k])) $out[$k] = sw_z_json(sw_z_openrouter($b, $timeout));
    }
    return $out;
}

/** Fakten ohne interne Schlüssel (_…) als JSON für den Prompt. */
function sw_z_fakten_json($v): string {
    $clean = json_decode(wp_json_encode($v), true);
    $strip = function (&$a) use (&$strip) {
        if (!is_array($a)) return;
        foreach ($a as $k => &$x) {
            if (is_string($k) && $k !== '' && $k[0] === '_') { unset($a[$k]); continue; }
            $strip($x);
        }
    };
    $strip($clean);
    return wp_json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

function sw_z_persona(string $r): string {
    $p = SW_Z_REDAKTION[$r];
    return sw_z_regeln() . ' Du bist ' . $p['name'] . ', ' . $p['titel'] . ' des Azeroth-Kurier. Deine Stimme: ' . $p['stimme'] . '.';
}

/**
 * Die ganze Ausgabe: Themenkonferenz wählt Geschichten und Winkel, sechs Redakteure schreiben gleichzeitig ihre Ressorts,
 * das Lektorat prüft gegen die Fakten und schreibt die Kurzmeldungen. Gibt dieselbe Struktur wie sw_z_texte() plus Extras zurück.
 */
function sw_z_redaktion(array $f, array $o = []) {
    $gesch = array_values($f['geschichten'] ?? []);
    $byKey = array_column($gesch, null, 'key');
    $erste = !empty($f['erste_ausgabe']);
    $lage = ['zeitraum' => $f['zeitraum'] ?? [], 'zahlen' => $f['zahlen'] ?? [], 'welt' => $f['welt'] ?? [], 'feste_laufend' => $f['feste_laufend'] ?? [],
        'belagerungen' => $f['belagerungen'] ?? [], 'bosse_besiegt' => $f['bosse_besiegt'] ?? []] + ($erste ? ['erste_ausgabe' => $f['erste_ausgabe']] : [])
        + (!empty($f['sonderthema']) ? ['sonderausgabe' => 'Heute erscheint eine Sonderausgabe zum Thema: ' . $f['sonderthema'] . ' – der Aufmacher handelt davon.'] : []);

    // 1. Themenkonferenz
    $plan = null;
    if ($gesch) {
        sw_z_log($o, 'Themenkonferenz …');
        $kurz = array_map(fn($s) => ['key' => $s['key'], 'art' => $s['art'], 'ressort' => $s['ressort'], 'gewicht' => $s['score'],
            'held' => isset($s['held']) ? array_intersect_key($s['held'], array_flip(['name', 'volk', 'klasse', 'stufe', 'echter_abenteurer'])) : null,
            'betrifft' => $s['subjekte'], 'fakten' => $s['fakten'], 'vorgeschichte' => $s['vorgeschichte'] ?? null,
            'schon_berichtet_tage' => $s['wiederholung'] ?? 0, 'war_schon_aufmacher' => !empty($s['war_aufmacher']), 'fraktion' => $s['fraktion'] ?? 'beide'], $gesch);
        $gesternAuf = '';
        foreach (sw_z_frueher(1) as $p) if (!empty($p['aufmacher'])) $gesternAuf = (string) ($p['fraktion'] ?? '');
        $sys = sw_z_persona('chef') . ' Jetzt leitest du die morgendliche Themenkonferenz.';
        $usr = "Lage des Tages:\n" . sw_z_fakten_json($lage) . "\n\nGeschichten-Kandidaten:\n" . sw_z_fakten_json($kurz) . "\n\n"
            . 'Wähle 5 bis 8 Geschichten für die heutige Ausgabe, die stärkste als Aufmacher. Achte auf Abwechslung (nicht drei Pechvögel; jedes "betrifft" – '
            . 'derselbe Held oder derselbe Gegner – höchstens einmal, die anderen gehören in die Kurzmeldungen). Die Leser wollen jeden Tag Neues: '
            . 'Geschichten mit "schon_berichtet_tage" > 0 standen bereits in der Zeitung – nimm sie nur, wenn die Fakten wirklich Neues bringen, '
            . 'nie als Aufmacher, wenn "war_schon_aufmacher" gilt; frische Themen gehen vor. Der Kurier ist neutral und wird in Sturmwind wie in Orgrimmar gelesen: '
            . 'wähle etwa gleich viele Geschichten über Allianz und Horde (Feld "fraktion")'
            . ($gesternAuf === 'Horde' || $gesternAuf === 'Allianz' ? ', und der Aufmacher handelt möglichst nicht wieder von der ' . $gesternAuf . ' wie gestern' : '') . '. Beachte '
            . 'Geschichten echter Abenteurer (echter_abenteurer) – die nimmst du auf, wann immer sie etwas hergeben. Verteile auf die Ressorts '
            . '"polizei" (Niederlagen, Gefahren, Nemesis, Kopfgeld, Kämpfe) und "abenteuer" (Heldentaten, Reisen, Aufstiege, Aufgaben); den Aufmacher schreibst du selbst. '
            . 'Gib jeder Geschichte einen Winkel: einen Satz, welcher Dreh sie erzählenswert macht. '
            . ($erste ? 'Dies ist die allererste Ausgabe einer neu entstandenen Welt: Aufmacher leise, warm und erwartungsvoll, keine Rekorde. ' : '')
            . 'JSON: {"aufmacher": "key", "auswahl": [{"key": "...", "ressort": "polizei|abenteuer", "winkel": "..."}], "arbeitstitel": "..."}';
        $plan = sw_z_json(sw_z_openrouter(sw_z_anfrage($sys, $usr, 0.5, 1500, 'CMS_NEWS_TEXT_MODEL')));
        if (is_wp_error($plan)) { sw_z_log($o, 'Konferenz: ' . $plan->get_error_message() . ' – nehme die Gewichtung.'); $plan = null; }
    }
    // Ein früherer Aufmacher wird es nicht noch einmal – dann die stärkste frische Geschichte
    $frisch = array_values(array_filter($gesch, fn($s) => empty($s['war_aufmacher'])));
    if ($plan && !empty($byKey[$plan['aufmacher'] ?? '']['war_aufmacher'])) {
        $plan['aufmacher'] = $frisch[0]['key'] ?? '';
        sw_z_log($o, 'Konferenz wollte einen alten Aufmacher – nehme ' . ($plan['aufmacher'] ?: 'die Lage des Tages') . '.');
    }
    if (!$plan || empty($byKey[$plan['aufmacher'] ?? ''])) {
        $plan = ['aufmacher' => $frisch[0]['key'] ?? '', 'auswahl' => array_map(fn($s) => ['key' => $s['key'], 'ressort' => $s['ressort'] === 'chef' ? 'abenteuer' : $s['ressort'], 'winkel' => ''],
            array_slice($gesch, 1, 6)), 'arbeitstitel' => ''];
    }
    if (!empty($f['sonderthema']) && isset($byKey['sonder'])) {   // Sonderausgabe: das Thema ist immer der Aufmacher
        $plan['aufmacher'] = 'sonder';
        $plan['auswahl'] = array_values(array_filter((array) ($plan['auswahl'] ?? []), fn($a) => ($a['key'] ?? '') !== 'sonder'));
    }
    $auf = $byKey[$plan['aufmacher']] ?? null;
    $ress = ['polizei' => [], 'abenteuer' => []];
    $gewaehlt = $auf ? [$auf['key'] => true] : [];
    $belegt = $auf ? array_flip($auf['subjekte']) : [];
    foreach ((array) ($plan['auswahl'] ?? []) as $a) {
        $k = (string) ($a['key'] ?? '');
        if (!isset($byKey[$k]) || isset($gewaehlt[$k])) continue;
        // derselbe Held oder Gegner nur einmal in der Ausgabe
        if (array_intersect_key(array_flip($byKey[$k]['subjekte']), $belegt)) continue;
        $belegt += array_flip($byKey[$k]['subjekte']);
        $r = ($a['ressort'] ?? '') === 'polizei' ? 'polizei' : 'abenteuer';
        $ress[$r][] = $byKey[$k] + ['winkel' => (string) ($a['winkel'] ?? '')];
        $gewaehlt[$k] = true;
        if (count($gewaehlt) >= 9) break;
    }

    // 2. Redakteure gleichzeitig
    sw_z_log($o, 'Redakteure schreiben …');
    $artikelForm = '"artikel": [{"key": "key der Geschichte", "titel": "packende Überschrift", "text": "1-3 Absätze, durch \n\n getrennt", "bild": "englischer Bild-Prompt einer gemalten Szene oder leer"}]';
    $bilder = 'Bild-Prompts: Szene ohne Text und ohne Schrift, Stil "painted fantasy illustration, World of Warcraft art style, dramatic lighting"; höchstens einer.';
    $b = [];
    $b['chef'] = sw_z_anfrage(sw_z_persona('chef'), "Lage des Tages:\n" . sw_z_fakten_json($lage) . "\n\nAufmacher-Geschichte:\n" . sw_z_fakten_json($auf ?? ['hinweis' => 'keine besondere Geschichte – schreibe über die Lage des Tages'])
        . "\n\nWeitere Themen der Ausgabe (nur zur Einordnung, nicht nacherzählen):\n" . sw_z_fakten_json(array_map(fn($s) => $s['art'] . ': ' . ($s['held']['name'] ?? ($s['fakten']['gegner'] ?? '')), array_merge($ress['polizei'], $ress['abenteuer'])))
        . "\n\nSchreibe den Aufmacher und einen kurzen Leitartikel („Ein Wort zum Tag“: deine Meinung zum Tag, 1 Absatz). "
        . ($erste ? 'Allererste Ausgabe: leise, warm, erwartungsvoll, keine Rekorde. ' : '')
        . 'JSON: {"knaller": "Titelzeile in 2 bis 4 Wörtern, knapp und knallig wie ein Ausrufer auf dem Marktplatz, darf mit Ausrufezeichen enden", "schlagzeile": "kurz, packend", "unterzeile": "ein Satz", "aufmacher": {"titel": "...", "text": "3 Absätze, durch \n\n getrennt", "bild": "englischer Bild-Prompt der Szene"}, '
        . '"leitartikel": {"titel": "...", "text": "..."}}. ' . $bilder, 0.85);
    foreach (['polizei', 'abenteuer'] as $r) {
        $extra = '';
        if ($r === 'polizei' && !empty($f['nemesis'])) {
            $extra = "\n\nAußerdem hängen drei Steckbriefe aus; schreibe zu jedem zwei Sätze Warnung im Stil eines Steckbriefs:\n" . sw_z_fakten_json(array_slice($f['nemesis'], 0, 3));
        }
        if (!$ress[$r] && $extra === '') continue;
        $b[$r] = sw_z_anfrage(sw_z_persona($r), "Deine Geschichten (mit Winkel aus der Konferenz):\n" . sw_z_fakten_json($ress[$r]) . $extra . "\n\n"
            . 'Schreibe zu jeder Geschichte einen eigenen Artikel in deiner Stimme. JSON: {' . $artikelForm
            . ($r === 'polizei' ? ', "steckbriefe": [{"id": Nemesis-id aus den Fakten, "text": "..."}]' : '') . '}. ' . $bilder, 0.9);
    }
    $markt = ['auktionshaus' => $f['auktionshaus'] ?? [], 'boerse' => function_exists('sw_bo_zeitung_fakten') ? sw_bo_zeitung_fakten() : [],
        'kleinanzeigen' => $f['kleinanzeigen'] ?? [], 'rohstoff_des_tages' => isset($f['rohstoff']['rohstoff'])
        ? ['rohstoff' => $f['rohstoff']['rohstoff'], 'auktionshaus' => $f['rohstoff']['auktionshaus'], 'haendler_zahlt_beim_verkauf_je_stueck' => $f['rohstoff']['haendler_zahlt_beim_verkauf_je_stueck']] : null];
    $b['markt'] = sw_z_anfrage(sw_z_persona('markt'), "Marktlage:\n" . sw_z_fakten_json($markt) . "\n\n"
        . 'Schreibe einen kurzen Marktbericht (1-2 Absätze): Lage im Auktionshaus und an der Börse von Azeroth (Gold-Index, auffällige Kurssprünge, ggf. die Marktreform). '
        . 'Gibt es in "boerse" Angaben zu den Wölfen der Beutebucht, widme ihnen ein paar Sätze: das Wettrennen der Häuser Rothschild und Preismauerer um das größte '
        . 'Familienvermögen und, falls vorhanden, ihre auffälligsten Geschäfte des Tages (Namen, Waren und Beträge exakt aus den Fakten, nichts erfinden). '
        . 'Mache außerdem aus jedem Eintrag in "kleinanzeigen" eine witzige Kleinanzeige von 1-2 Sätzen in der Stimme des Verkäufers '
        . '(Ware, Stückzahl und Preis exakt aus den Fakten, Verkäufername nicht in den Text – er steht darunter). '
        . 'JSON: {"artikel": {"titel": "...", "text": "..."}, "kleinanzeigen": [{"nr": nr aus den Fakten, "text": "..."}]}', 0.9);
    if (!empty($f['jagdtipp']['gebiete'])) {
        $b['jagd'] = sw_z_anfrage(sw_z_persona('jagd'), "Jagdgründe für die Stufen " . $f['jagdtipp']['stufen'] . ":\n" . sw_z_fakten_json($f['jagdtipp']) . "\n\n"
            . 'Schreibe die Rubrik "Jagdtipps": wo man in diesem Stufenbereich gut jagt, welche Gegner dort häufig sind, wo Seltene lauern und wovor man sich heute hüten sollte. '
            . 'Sprich die Leser allgemein an, nenne keine einzelnen Abenteurer mit Namen. Gebiete beider Fraktionen gleichwertig behandeln. Keine erfundenen Beute- oder Ortsangaben. '
            . 'JSON: {"titel": "...", "text": "2 kurze Absätze mit je höchstens 5 Sätzen, durch \n\n getrennt", "merksaetze": ["3 kurze, praktische Jägerregeln zu diesen Gebieten"]}', 0.8);
    }
    if (!empty($f['rohstoff']['rohstoff'])) {
        $b['rohstoff'] = sw_z_anfrage(sw_z_persona('rohstoff'), "Rohstoff des Tages:\n" . sw_z_fakten_json($f['rohstoff']) . "\n\n"
            . 'Schreibe die Rubrik "Wo findet man …?": wofür man diesen Rohstoff braucht (nur allgemein bekanntes Handwerkswissen, keine erfundenen Rezepte mit Zahlen), '
            . 'ab welcher Fertigkeit man ihn sammeln kann, in welchen Gebieten es die meisten Fundstellen gibt (und wie gefährlich die Gegner dort sind) und ob sich Sammeln oder Kaufen lohnt. '
            . 'JSON: {"titel": "...", "text": "2 kurze Absätze mit je höchstens 5 Sätzen, durch \n\n getrennt"}', 0.8);
    }
    if (!empty($f['leserbrief_schreiber'])) {
        $b['post'] = sw_z_anfrage(sw_z_regeln() . ' Du schreibst die Leserbriefe, die Bewohner Azeroths an die Redaktion schicken – jeder in seiner eigenen Stimme.',
            "Absender:\n" . sw_z_fakten_json($f['leserbrief_schreiber']) . "\n\n"
            . 'Schreibe für jeden Absender einen Leserbrief in der Ich-Form, 3-5 Sätze, an die Redaktion gerichtet: geprägt von seinem Wesen, über das, was ihm heute passiert ist '
            . '(erlebnisse_heute) – er darf sich beschweren, prahlen, um Rat fragen, warnen oder grüßen. Keine erfundenen Ereignisse, '
            . 'ganze verständliche Sätze, keine Geräusche oder Regieanweisungen in Sternchen. '
            . 'JSON: {"briefe": [{"autor": "Name exakt", "text": "..."}]}', 0.95);
    }
    $r = sw_z_openrouter_viele($b);
    if (is_wp_error($r['chef'] ?? null) || empty($r['chef']['schlagzeile'])) {
        return new WP_Error('sw_z_chef', 'Chefredakteur: ' . (is_wp_error($r['chef'] ?? null) ? $r['chef']->get_error_message() : 'keine Schlagzeile'));
    }
    foreach ($r as $k => $v) if (is_wp_error($v)) sw_z_log($o, "Redakteur $k: " . $v->get_error_message());

    // Ergebnis einsammeln
    $t = ['schlagzeile' => (string) $r['chef']['schlagzeile'], 'unterzeile' => (string) ($r['chef']['unterzeile'] ?? ''),
        'aufmacher' => (array) ($r['chef']['aufmacher'] ?? []) + ['autor' => 'chef', 'key' => $auf['key'] ?? ''], 'leitartikel' => (array) ($r['chef']['leitartikel'] ?? []),
        'artikel' => [], 'steckbriefe' => [], 'kurzmeldungen' => [], 'jagd' => null, 'rohstoff' => null, 'markt' => null, 'kleinanzeigen' => [], 'briefe' => []];
    foreach (['polizei', 'abenteuer'] as $rs) {
        if (empty($r[$rs]) || is_wp_error($r[$rs])) continue;
        foreach ((array) ($r[$rs]['artikel'] ?? []) as $a) {
            if (!is_array($a) || empty($a['text']) || !isset($byKey[$a['key'] ?? ''])) continue;
            $t['artikel'][] = $a + ['autor' => $rs, 'rubrik' => SW_Z_REDAKTION[$rs]['rubrik'] . ' · ' . $byKey[$a['key']]['art']];
        }
        if ($rs === 'polizei') $t['steckbriefe'] = (array) ($r[$rs]['steckbriefe'] ?? []);
    }
    if (!empty($r['markt']) && !is_wp_error($r['markt'])) {
        $t['markt'] = (array) ($r['markt']['artikel'] ?? []) + ['autor' => 'markt'];
        $anz = array_column($f['kleinanzeigen'] ?? [], null, 'nr');
        foreach ((array) ($r['markt']['kleinanzeigen'] ?? []) as $k) {
            $nr = (int) ($k['nr'] ?? 0);
            if (isset($anz[$nr]) && !empty($k['text'])) $t['kleinanzeigen'][] = ['text' => (string) $k['text']] + $anz[$nr];
        }
    }
    foreach (['jagd', 'rohstoff'] as $rs) if (!empty($r[$rs]) && !is_wp_error($r[$rs]) && !empty($r[$rs]['text'])) $t[$rs] = $r[$rs] + ['autor' => $rs];
    if (!empty($r['post']) && !is_wp_error($r['post'])) {
        $abs = array_column($f['leserbrief_schreiber'], null, 'name');
        foreach ((array) ($r['post']['briefe'] ?? []) as $br) {
            $a = $abs[$br['autor'] ?? ''] ?? null;
            if ($a && !empty($br['text'])) $t['briefe'][] = ['text' => (string) $br['text'], 'autor' => $a['name'],
                'unterschrift' => trim($a['name'] . ', ' . trim($a['volk'] . ' ' . $a['klasse']) . ' (Stufe ' . $a['stufe'] . ')' . ($a['haelt_sich_gerade_auf_in'] ? ', ' . $a['haelt_sich_gerade_auf_in'] : ''))];
        }
    }

    // 3. Lektorat: Fakten prüfen, Wiederholungen streichen, Kurzmeldungen aus den übrigen Geschichten
    sw_z_log($o, 'Lektorat …');
    $texte = ['aufmacher' => $t['aufmacher'], 'leitartikel' => $t['leitartikel']];
    foreach ($t['artikel'] as $i => $a) $texte["artikel:$i"] = ['titel' => $a['titel'] ?? '', 'text' => $a['text']];
    foreach (['markt', 'jagd', 'rohstoff'] as $k) if ($t[$k]) $texte[$k] = ['titel' => $t[$k]['titel'] ?? '', 'text' => $t[$k]['text'] ?? ''];
    $texte = array_map(fn($x) => array_intersect_key((array) $x, array_flip(['titel', 'text'])), $texte);
    $belege = ['lage' => $lage, 'geschichten' => array_values(array_intersect_key($byKey, $gewaehlt)), 'markt' => $markt, 'jagdtipp' => $f['jagdtipp'] ?? null, 'rohstoff' => $f['rohstoff'] ?? null];
    // Kurzmeldungen nur aus Geschichten, deren Held/Gegner nicht schon gedruckt ist
    $uebrig = array_values(array_filter(array_diff_key($byKey, $gewaehlt), fn($s) => !array_intersect_key(array_flip($s['subjekte']), $belegt)));
    $lek = sw_z_json(sw_z_openrouter(sw_z_anfrage(sw_z_regeln() . ' Du bist der Schlussredakteur. Du prüfst, kürzt Wiederholungen und schützt die Stimmen der Autoren.',
        "Belege (nur das ist wahr):\n" . sw_z_fakten_json($belege) . "\n\nTexte der Ausgabe:\n" . sw_z_fakten_json($texte)
        . "\n\nNicht gedruckte Geschichten:\n" . sw_z_fakten_json(array_map(fn($s) => ['art' => $s['art'], 'held' => $s['held']['name'] ?? null, 'fakten' => $s['fakten']], $uebrig))
        . "\n\nAufgaben: 1. Prüfe jeden Satz gegen die Belege. Korrigiere oder streiche falsche Namen, Zahlen, Orte, Stufen, erfundene Ereignisse, Zeugen, Zitate, Wachen, "
        . 'Motive, Gegner-Völker und Orte, die nicht in den Belegen stehen; ändere sonst nichts am Stil. '
        . '2. Wenn zwei Texte dasselbe erzählen, streiche den schwächeren (Schlüssel in "streichen", nie den Aufmacher). '
        . '3. Schreibe 3-6 Kurzmeldungen (je ein Satz) aus den nicht gedruckten Geschichten und der Lage. '
        . '4. Schlagzeile und Unterzeile: verbessere sie nur, wenn sie nicht zum Aufmacher passen. '
        . 'JSON: {"korrekturen": [{"schluessel": "aufmacher|leitartikel|artikel:N|markt|jagd|rohstoff", "titel": "...", "text": "vollständiger korrigierter Text"}], '
        . '"streichen": ["artikel:N"], "kurzmeldungen": ["..."], "schlagzeile": "...", "unterzeile": "..."}', 0.2, 5000, 'CMS_NEWS_TEXT_MODEL')));
    if (is_wp_error($lek)) {
        sw_z_log($o, 'Lektorat: ' . $lek->get_error_message() . ' – Ausgabe ohne Lektorat.');
    } else {
        foreach ((array) ($lek['korrekturen'] ?? []) as $k) {
            $s = (string) ($k['schluessel'] ?? '');
            $neu = trim((string) ($k['text'] ?? ''));
            $ziel = null;
            if (preg_match('/^artikel:(\d+)$/', $s, $m) && isset($t['artikel'][(int) $m[1]])) $ziel = &$t['artikel'][(int) $m[1]];
            elseif (in_array($s, ['aufmacher', 'leitartikel', 'markt', 'jagd', 'rohstoff'], true) && is_array($t[$s])) $ziel = &$t[$s];
            // abgeschnittene Korrekturen nicht übernehmen
            if ($ziel !== null && $neu !== '' && mb_strlen($neu) >= 0.6 * mb_strlen((string) ($ziel['text'] ?? ''))) {
                $ziel['text'] = $neu;
                if (!empty($k['titel'])) $ziel['titel'] = (string) $k['titel'];
            }
            unset($ziel);
        }
        $weg = [];
        foreach ((array) ($lek['streichen'] ?? []) as $s) if (preg_match('/^artikel:(\d+)$/', (string) $s, $m)) $weg[(int) $m[1]] = true;
        if (count($weg) < count($t['artikel'])) $t['artikel'] = array_values(array_diff_key($t['artikel'], $weg));
        $t['kurzmeldungen'] = array_values(array_filter(array_map('strval', (array) ($lek['kurzmeldungen'] ?? []))));
        if (!empty($lek['schlagzeile'])) $t['schlagzeile'] = (string) $lek['schlagzeile'];
        if (!empty($lek['unterzeile'])) $t['unterzeile'] = (string) $lek['unterzeile'];
    }

    // Erfundene wörtliche Rede raus (Leserbriefe und Kleinanzeigen dürfen sprechen)
    foreach (['aufmacher', 'leitartikel', 'markt', 'jagd', 'rohstoff'] as $k) if (!empty($t[$k]['text'])) $t[$k]['text'] = sw_z_ohne_zitate((string) $t[$k]['text']);
    foreach ($t['artikel'] as &$a) $a['text'] = sw_z_ohne_zitate((string) $a['text']);
    unset($a);
    // Englische Ortsnamen auch in Überschriften, Kurzmeldungen und Leserbriefen (bisher nur in den Artikeltexten)
    $orte = fn($x) => strtr((string) $x, SW_Z_ORTE_EN);
    foreach (['schlagzeile', 'unterzeile'] as $k) if (isset($t[$k])) $t[$k] = $orte($t[$k]);
    foreach (['aufmacher', 'leitartikel', 'markt', 'jagd', 'rohstoff'] as $k) if (!empty($t[$k]['titel'])) $t[$k]['titel'] = $orte($t[$k]['titel']);
    foreach ($t['artikel'] as &$a) if (isset($a['titel'])) $a['titel'] = $orte($a['titel']);
    unset($a);
    $t['kurzmeldungen'] = array_map($orte, (array) ($t['kurzmeldungen'] ?? []));
    foreach ((array) ($t['briefe'] ?? []) as $i => $br) $t['briefe'][$i]['text'] = $orte($br['text'] ?? '');

    // Gedächtnis für die nächsten Ausgaben
    $t['geschichten'] = [];
    foreach (array_merge([$t['aufmacher']], $t['artikel']) as $i => $a) {
        $s = $byKey[$a['key'] ?? ''] ?? null;
        if (!$s) continue;
        $satz = preg_split('/(?<=[.!?])\s/u', trim((string) ($a['text'] ?? '')), 2)[0] ?? '';
        $t['geschichten'][] = ['key' => $s['key'], 'art' => $s['art'], 'subjekte' => $s['subjekte'], 'aufmacher' => $i === 0, 'fraktion' => $s['fraktion'] ?? 'beide',
            'titel' => (string) ($a['titel'] ?? ''), 'satz' => mb_strimwidth($satz, 0, 240, '…')];
    }
    return $t;
}

/** Englische Ortsnamen, die Sprachmodelle gern einstreuen → deutsche Namen des deDE-Clients. */
const SW_Z_ORTE_EN = ['Razor Hill' => 'Klingenhügel', 'Crossroads' => 'Wegekreuz', 'Goldshire' => 'Goldhain', 'Booty Bay' => 'Beutebucht',
    'Stormwind' => 'Sturmwind', 'Ironforge' => 'Eisenschmiede', 'Undercity' => 'Unterstadt', 'Thunder Bluff' => 'Donnerfels', 'Brill' => 'Brill',
    'Sen\'jin' => 'Sen\'jin', 'Elwynn Forest' => 'Wald von Elwynn', 'Westfall' => 'Westfall', 'The Barrens' => 'Brachland', 'Ashenvale' => 'Eschental',
    'Tirisfal Glades' => 'Tirisfal', 'Silverpine Forest' => 'Silberwald', 'Stranglethorn' => 'Schlingendorntal', 'Badlands' => 'Ödland', 'Felwood' => 'Teufelswald'];

/** Streicht Sätze mit wörtlicher Rede (erfundene Zeugen): „…“ bzw. "…" mit mindestens vier Wörtern. */
function sw_z_ohne_zitate(string $text): string {
    $abs = [];
    foreach (preg_split('/\n\s*\n/u', $text) as $p) {
        $saetze = preg_split('/(?<=[.!?…])\s+(?=[„"A-ZÄÖÜ])/u', trim($p));
        $saetze = array_filter($saetze, fn($x) => !preg_match('/[„"“][^„"“”]*(\s+\S+){3,}[^„"“”]*[“"”]/u', $x));
        if ($saetze) $abs[] = implode(' ', $saetze);
    }
    return strtr($abs ? implode("\n\n", $abs) : $text, SW_Z_ORTE_EN);
}

function sw_z_byline(string $r): string {
    $p = SW_Z_REDAKTION[$r] ?? null;
    return $p && $p['titel'] !== '' ? '<p class="sw-z-by">Von ' . esc_html($p['name']) . ', ' . esc_html($p['titel']) . '</p>' : '';
}

/** Bildstil der Zeitung: Kupferstich wie im alten Zeitungsdruck (CMS_NEWS_IMAGE_STIL=gemaelde → wie früher gemalt). */
function sw_z_bildstil(string $prompt): string {
    if (sw_z_env('CMS_NEWS_IMAGE_STIL', 'stich') === 'gemaelde') return $prompt;
    $prompt = preg_replace('/painted fantasy illustration,?\s*|dramatic lighting,?\s*|World of Warcraft art style,?\s*/i', '', $prompt);
    return 'Antique wood engraving / copperplate etching for a 19th-century newspaper, World of Warcraft setting: ' . trim($prompt, ' .,')
        . '. Monochrome dark brown ink on warm cream paper, fine cross-hatching and line shading, no color, no painting, no photo look';
}

/** KI-Bild → Mediathek (JPEG). Gibt Anhang-ID zurück. */
function sw_z_bild(string $prompt, string $titel) {
    // Das Bildmodell antwortet gelegentlich nur mit Text → einmal mit deutlicherer Anweisung wiederholen
    $err = null;
    foreach (['', 'Generate an image (do not answer with text only): '] as $prefix) {
        $j = sw_z_openrouter(['model' => sw_z_env('CMS_NEWS_IMAGE_MODEL', 'google/gemini-2.5-flash-image'), 'modalities' => ['image', 'text'],
            'image_config' => ['aspect_ratio' => '16:9'],
            'messages' => [['role' => 'user', 'content' => $prefix . sw_z_bildstil($prompt) . '. Wide 16:9 composition filling the whole frame, no borders. No text, no letters, no watermark.']]], 240);
        if (is_wp_error($j)) { $err = $j; continue; }
        $url = $j['choices'][0]['message']['images'][0]['image_url']['url'] ?? '';
        if (!preg_match('#^data:image/\w+;base64,(.+)$#s', $url, $m)) { $err = new WP_Error('sw_z_bild', 'Kein Bild in der Antwort.'); continue; }
        $img = @imagecreatefromstring(base64_decode($m[1]));
        if (!$img) { $err = new WP_Error('sw_z_bild', 'Bild nicht lesbar.'); continue; }
        return sw_z_gd_to_media(sw_z_ohne_rand($img), $titel, 86);
    }
    return $err;
}

/** Schneidet einfarbige weiße oder schwarze Balken oben/unten/links/rechts ab (weißes Quadrat um Breitbilder, schwarze Kino-Balken). */
function sw_z_ohne_rand($img) {
    $w = imagesx($img);
    $h = imagesy($img);
    // Balken = durchgehend fast weiß oder durchgehend fast schwarz (eine dunkle Nachtszene hat nie eine ganze Zeile unter 14)
    $weiss = function (int $x, int $y) use ($img): bool {
        $c = imagecolorat($img, $x, $y);
        $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
        return ($r > 235 && $g > 235 && $b > 235) || ($r < 14 && $g < 14 && $b < 14);
    };
    $zeile = function (int $y) use ($w, $weiss): bool {
        for ($i = 0; $i < 32; $i++) if (!$weiss((int) (($i + 0.5) * $w / 32), $y)) return false;
        return true;
    };
    $spalte = function (int $x) use ($h, $weiss): bool {
        for ($i = 0; $i < 32; $i++) if (!$weiss($x, (int) (($i + 0.5) * $h / 32))) return false;
        return true;
    };
    $o = 0; while ($o < $h / 3 && $zeile($o)) $o++;
    $u = $h - 1; while ($u > $h * 2 / 3 && $zeile($u)) $u--;
    $l = 0; while ($l < $w / 3 && $spalte($l)) $l++;
    $r = $w - 1; while ($r > $w * 2 / 3 && $spalte($r)) $r--;
    // nur echte Balken (mindestens 2 % der Kante), plus 2 Pixel Sicherheitsabstand gegen helle Kanten
    $o = $o >= $h * 0.02 ? $o + 2 : 0;
    $u = $h - 1 - $u >= $h * 0.02 ? $u - 2 : $h - 1;
    $l = $l >= $w * 0.02 ? $l + 2 : 0;
    $r = $w - 1 - $r >= $w * 0.02 ? $r - 2 : $w - 1;
    if ($o === 0 && $l === 0 && $u === $h - 1 && $r === $w - 1) return $img;
    $neu = imagecrop($img, ['x' => $l, 'y' => $o, 'width' => $r - $l + 1, 'height' => $u - $o + 1]);
    if (!$neu) return $img;
    imagedestroy($img);
    return $neu;
}

function sw_z_gd_to_media($img, string $titel, int $q = 85) {
    ob_start();
    imagejpeg($img, null, $q);
    $bytes = ob_get_clean();
    imagedestroy($img);
    $up = wp_upload_bits(sanitize_title($titel) . '-' . wp_generate_password(6, false) . '.jpg', null, $bytes);
    if (!empty($up['error'])) return new WP_Error('sw_z_upload', $up['error']);
    $id = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => $titel, 'post_status' => 'inherit'], $up['file']);
    require_once ABSPATH . 'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $up['file']));
    return $id;
}

// ---------------------------------------------------------------- Tatort-Karte aus den Kacheln
function sw_z_karte(int $map, float $x, float $y, string $titel, int $zoom = 5) {
    $meta = function_exists('sw_p_meta') ? sw_p_meta() : [];
    $cont = null;
    foreach ($meta['continents'] ?? [] as $c) if ((int) $c['map'] === $map) $cont = $c;
    if (!$cont) return null;
    $adt = (float) $meta['adt'];
    $scale = 2 ** ($zoom - 6);
    $px = (32 - $y / $adt) * 256 * $scale;
    $py = (32 - $x / $adt) * 256 * $scale;
    $w = 640; $h = 360;
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 2, 28, 40));
    $x0 = $px - $w / 2; $y0 = $py - $h / 2;
    for ($tx = (int) floor($x0 / 256); $tx <= (int) floor(($x0 + $w) / 256); $tx++) {
        for ($ty = (int) floor($y0 / 256); $ty <= (int) floor(($y0 + $h) / 256); $ty++) {
            $f = SW_Z_TILES . "/{$cont['dir']}/$zoom/$tx/$ty.webp";
            if (!is_readable($f)) continue;
            $t = @imagecreatefromwebp($f);
            if (!$t) continue;
            imagecopy($img, $t, (int) round($tx * 256 - $x0), (int) round($ty * 256 - $y0), 0, 0, 256, 256);
            imagedestroy($t);
        }
    }
    // Markierung: roter Ring mit goldenem Kern
    imagesetthickness($img, 4);
    $cx = $w / 2; $cy = $h / 2;
    imageellipse($img, (int) $cx, (int) $cy, 46, 46, imagecolorallocate($img, 192, 57, 43));
    imagefilledellipse($img, (int) $cx, (int) $cy, 14, 14, imagecolorallocate($img, 226, 176, 74));
    imagesetthickness($img, 6);
    imagerectangle($img, 0, 0, $w - 1, $h - 1, imagecolorallocate($img, 42, 35, 27));
    return sw_z_gd_to_media($img, $titel, 82);
}

// ---------------------------------------------------------------- Ausgabe zusammensetzen
function sw_z_p(string $text): string {
    return implode('', array_map(fn($p) => '<p>' . esc_html(trim($p)) . '</p>', array_filter(preg_split('/\n\s*\n/', $text))));
}

/**
 * Aufmacher-Bild mit Rückfallebenen: die Szene des Chefredakteurs; lehnt das Modell sie ab (Gewalt) oder fehlt der Prompt,
 * eine ruhige Fassung ohne Blut und Kampf; zuletzt eine Stimmungslandschaft zur Schlagzeile. Fehler landen im PHP-Log.
 */
function sw_z_aufmacher_bild(array $t, string $titel, array $o = []) {
    $szene = trim((string) ($t['aufmacher']['bild'] ?? ''));
    $thema = trim((string) ($t['aufmacher']['titel'] ?? $t['schlagzeile'] ?? ''));
    $stil = 'Painted fantasy illustration, World of Warcraft art style, dramatic lighting';
    $versuche = [];
    if ($szene !== '') {
        $versuche[] = $szene;
        $versuche[] = $stil . '. A calm, non-violent newspaper illustration of the place and mood of this scene: ' . $szene
            . '. No blood, no corpses, no wounds, no fighting – only the landscape, buildings and atmosphere.';
    }
    $versuche[] = $stil . '. A peaceful, atmospheric landscape in Azeroth that suits the newspaper headline "' . $thema
        . '" (German). No people fighting, no blood.';
    foreach ($versuche as $i => $prompt) {
        $id = sw_z_bild($prompt, $titel);
        if (!is_wp_error($id)) return $id;
        $msg = 'Aufmacher-Bild, Versuch ' . ($i + 1) . ': ' . $id->get_error_message();
        sw_z_log($o, $msg);
        error_log('[sw-zeitung] ' . $msg);
    }
    return null;
}

function sw_z_figure($att, string $caption = '', string $class = ''): string {
    if (!$att || is_wp_error($att)) return '';
    return '<figure class="sw-z-fig ' . esc_attr($class) . '">' . wp_get_attachment_image($att, 'large') . ($caption ? '<figcaption>' . esc_html($caption) . '</figcaption>' : '') . '</figure>';
}

// ---------------------------------------------------------------- Satz „Kupferstich“ (Titelseite nach ChatGPT-Vorlage, 14.11.)
const SW_Z2_ASSETS = 'zeitung/';   // im Theme: Wappen, Initialrahmen, Bildrahmen, Schriftrolle, Schriften

function sw_z2_asset(string $f): string {
    return esc_url(get_stylesheet_directory_uri() . '/' . SW_Z2_ASSETS . $f);
}

/** Absätze mit Zierinitiale im ersten Absatz (nur wenn er mit einem Buchstaben beginnt). */
function sw_z2_p(string $text, bool $ini = false): string {
    $h = sw_z_p($text);
    if (!$ini) return $h;
    return preg_replace_callback('/^<p>(\p{Lu}|\p{Ll})/u', fn($m) => '<p class="z2-mi"><span class="z2-ini" aria-hidden="true"><b>' . mb_strtoupper($m[1]) . '</b></span>'
        . '<span class="z2-sr">' . $m[1] . '</span>', $h, 1);
}

function sw_z2_autor(string $r): string {
    $p = SW_Z_REDAKTION[$r] ?? null;
    return $p && $p['titel'] !== '' ? '<p class="z2-autor">' . esc_html($p['name']) . '</p>' : '';
}

function sw_z2_stich($att, string $caption = '', string $link = ''): string {
    if (!$att || is_wp_error($att)) return '';
    $img = wp_get_attachment_image($att, 'large');
    if ($link === '') return '<figure class="z2-stich">' . $img . ($caption ? '<figcaption>' . esc_html($caption) . '</figcaption>' : '') . '</figure>';
    // Kartenausschnitt: Klick öffnet die Weltkarte an genau dieser Stelle (mit Markierung und Gebietskarte)
    return '<figure class="z2-stich z2-karte"><a href="' . esc_url($link) . '" title="Auf der Weltkarte zeigen">' . $img . '</a><figcaption>'
        . ($caption ? esc_html($caption) . ' · ' : '') . '<a href="' . esc_url($link) . '">☞ Auf der Weltkarte zeigen</a></figcaption></figure>';
}

/** Link auf die Weltkarte (/karte/), die an den Ort springt und ihn markiert (livemap.js: ?ort=map,x,y,Beschriftung). */
function sw_z2_ort_link(int $map, float $x, float $y, string $label): string {
    $label = mb_substr(trim(preg_replace('/[<>",]+/u', ' ', $label)), 0, 60);
    return add_query_arg(['ort' => rawurlencode($map . ',' . round($x, 1) . ',' . round($y, 1) . ',' . $label), 'gebietskarte' => '1'], home_url('/karte/'));
}

/** Dachzeile für den Aufmacher: der Ort der Geschichte, sonst ihre Art. */
function sw_z2_ort(array $t, array $f): string {
    $key = (string) ($t['aufmacher']['key'] ?? '');
    foreach ((array) ($f['geschichten'] ?? []) as $s) {
        if (($s['key'] ?? '') !== $key) continue;
        $fa = (array) ($s['fakten'] ?? []);
        $ort = $fa['ort'] ?? ($fa['opfer'][0]['ort'] ?? ($fa['stadt'] ?? ($fa['orte'][0] ?? ($s['held']['haelt_sich_gerade_auf_in'] ?? ''))));
        return (string) ($ort ?: ($s['art'] ?? ''));
    }
    return 'Aus aller Welt';
}

/** Artikel auf Spalten verteilen: jeder kommt in die bisher kürzeste Spalte (Textlänge, ein Bild zählt wie 700 Zeichen). */
function sw_z2_spalten(array $artikel, int $n, callable $html, array $bild = []): array {
    $k = max(1, min($n, count($artikel)));
    $sp = array_fill(0, $k, '');
    $len = array_fill(0, $k, 0);
    foreach (array_values($artikel) as $i => $a) {
        $z = array_keys($len, min($len))[0];
        $sp[$z] .= $html($a, $i);
        $len[$z] += mb_strlen((string) ($a['text'] ?? '')) + 160 + (!empty($bild[$a['_i'] ?? '']) ? 700 : 0);
    }
    return $sp;
}

/**
 * Setzt eine Ausgabe im Kupferstich-Stil. $t = Texte der Redaktion, $f = Fakten, $bild = Anhang-IDs je Artikel-Index,
 * $lead = Aufmacher-Bild, $karteBoss = Tatort-Karte. Klassen sw-z-wanted-wrap / sw-z-foot bleiben als Anker für Interview und Horoskop.
 */
function sw_z2_satz(array $t, array $f, $lead, array $bild, $karteBoss, string $nrText, int $to): string {
    $datum = wp_date('l, j. F', $to);
    $bossLink = [];
    $art = function (array $a, int $i, bool $ini) use (&$bild, &$bossLink) {
        // Ressort steht schon in der Rubrik-Überschrift → nur die Art der Geschichte zeigen
        $rub = trim(preg_replace('/^(Polizeibericht|Abenteuer & Heldentaten)\s*·?\s*/u', '', (string) ($a['rubrik'] ?? '')));
        return '<article class="z2-art">' . ($rub !== '' ? '<p class="z2-rubrik">' . esc_html($rub) . '</p>' : '')
            . '<h3 class="z2-titel">' . esc_html($a['titel'] ?? '') . '</h3>' . sw_z2_stich($bild[$a['_i']] ?? null, '', $bossLink[$a['_i']] ?? '')
            . sw_z2_p((string) ($a['text'] ?? ''), $ini && empty($bild[$a['_i']])) . sw_z2_autor((string) ($a['autor'] ?? '')) . '</article>';
    };
    $alle = [];
    foreach (array_slice((array) ($t['artikel'] ?? []), 0, 8) as $i => $a) $alle[] = $a + ['_i' => $i];
    if (!empty($t['markt']['text'])) $alle[] = $t['markt'] + ['rubrik' => SW_Z_REDAKTION['markt']['rubrik'], 'autor' => 'markt', '_i' => 'markt'];
    if ($karteBoss) foreach ($alle as $a) if (str_starts_with((string) ($a['key'] ?? ''), 'boss:') && empty($bild[$a['_i']])) {
        $bild[$a['_i']] = $karteBoss;
        if (!empty($f['bosse_besiegt'][0]['_map'])) { [$bm, $bx, $by] = $f['bosse_besiegt'][0]['_map']; $bossLink[$a['_i']] = sw_z2_ort_link((int) $bm, (float) $bx, (float) $by, 'Tatort: ' . ($f['bosse_besiegt'][0]['boss'] ?? '')); }
        break;
    }
    $wache = array_values(array_filter($alle, fn($a) => ($a['autor'] ?? '') === 'polizei'));
    $welt = array_values(array_filter($alle, fn($a) => ($a['autor'] ?? '') !== 'polizei'));

    $h = '<div class="sw-z sw-z2">';
    // Kopf: Wappentiere beider Fraktionen, Fraktur-Titel
    $h .= '<header class="z2-kopf"><div class="z2-mast"><img src="' . sw_z2_asset('wappen-allianz.png') . '" alt="Löwe der Allianz" width="140" height="140">'
        . '<p class="z2-name">Der Azeroth-Kurier</p><img src="' . sw_z2_asset('wappen-horde.png') . '" alt="Wolf der Horde" width="140" height="140"></div>'
        . '<div class="z2-meta"><span>' . esc_html($nrText) . ' · ein Kupferstück</span><span>' . esc_html($datum) . ' · im Jahre 25 nach dem Dunklen Portal</span></div></header>';
    $knall = trim((string) ($t['knaller'] ?? '')) ?: (string) $t['schlagzeile'];
    $h .= '<h2 class="z2-schlag' . (mb_strlen($knall) > 22 ? ' lang' : '') . '">' . esc_html($knall) . '</h2>';
    if ($knall !== (string) $t['schlagzeile'] || !empty($t['unterzeile'])) {
        $h .= '<p class="z2-unter">' . esc_html($knall !== (string) $t['schlagzeile'] ? $t['schlagzeile'] . (!empty($t['unterzeile']) ? ' – ' . $t['unterzeile'] : '') : $t['unterzeile']) . '</p>';
    }

    // Aufmacher | Bild | Ein Wort zum Tag
    $h .= '<section class="z2-lead z2-raster' . ($lead ? '' : ' ohne-bild') . '"><div><p class="z2-dach">' . esc_html(sw_z2_ort($t, $f)) . '</p>'
        . (in_array(mb_strtolower(trim((string) ($t['aufmacher']['titel'] ?? ''))), [mb_strtolower($knall), mb_strtolower((string) $t['schlagzeile']), ''], true)
            ? '' : '<h3 class="z2-titel">' . esc_html($t['aufmacher']['titel']) . '</h3>')
        . sw_z2_p((string) ($t['aufmacher']['text'] ?? ''), true) . sw_z2_autor((string) ($t['aufmacher']['autor'] ?? 'chef')) . '</div>';
    if ($lead) $h .= '<figure class="z2-gerahmt">' . wp_get_attachment_image($lead, 'large') . '<figcaption>' . esc_html($t['aufmacher']['titel'] ?? '') . '</figcaption></figure>';
    if (!empty($t['leitartikel']['text'])) {
        $h .= '<div><p class="z2-dach">Ein Wort zum Tag</p><h3 class="z2-titel">' . esc_html(preg_replace('/^Ein Wort zum Tag:\s*/u', '', (string) ($t['leitartikel']['titel'] ?? ''))) . '</h3>'
            . sw_z2_p((string) $t['leitartikel']['text'], true) . '<p class="z2-autor">' . esc_html(SW_Z_REDAKTION['chef']['name']) . ', ' . esc_html(SW_Z_REDAKTION['chef']['titel']) . '</p></div>';
    }
    $h .= '</section>';

    // Aus den Akten der Wache (+ Schriftrolle „Kurz gemeldet“)
    $rolle = !empty($t['kurzmeldungen']) ? '<aside class="z2-rolle"><h3>Kurz gemeldet</h3><ul>'
        . implode('', array_map(fn($k) => '<li>' . esc_html($k) . '</li>', array_slice((array) $t['kurzmeldungen'], 0, 6))) . '</ul></aside>' : '';
    if ($wache) {
        $sp = sw_z2_spalten($wache, 2, fn($a, $i) => $art($a, $i, $i === 0), $bild);
        $h .= '<h2 class="z2-sektion">Aus den Akten der Wache</h2><section class="z2-raster z2-n' . (count($sp) + ($rolle ? 1 : 0)) . ($rolle ? ' mit-rolle' : '') . '">'
            . implode('', array_map(fn($s) => '<div>' . $s . '</div>', $sp)) . ($rolle ? '<div>' . $rolle . '</div>' : '') . '</section>';
        $rolle = '';
    }
    if ($welt) {
        $sp = sw_z2_spalten($welt, $rolle ? 2 : 3, fn($a, $i) => $art($a, $i, $i === 0), $bild);
        $h .= '<h2 class="z2-sektion">' . ($wache ? 'Abenteuer &amp; Heldentaten' : 'Aus aller Welt') . '</h2><section class="z2-raster z2-n' . (count($sp) + ($rolle ? 1 : 0)) . ($rolle ? ' mit-rolle' : '') . '">'
            . implode('', array_map(fn($s) => '<div>' . $s . '</div>', $sp)) . ($rolle ? '<div>' . $rolle . '</div>' : '') . '</section>';
        $rolle = '';
    }
    if ($rolle) $h .= '<section class="z2-raster z2-n1">' . '<div>' . $rolle . '</div></section>';

    // Ratgeber
    if (!empty($t['jagd']) || !empty($t['rohstoff'])) {
        $h .= '<h2 class="z2-sektion">Ratgeber</h2><section class="z2-raster z2-n' . ((!empty($t['jagd']) && !empty($t['rohstoff'])) ? 2 : 1) . '">';
        if (!empty($t['jagd'])) {
            $jt = $f['jagdtipp'];
            $k = !empty($jt['_karte']) ? sw_z_karte((int) $jt['_karte']['map'], (float) $jt['_karte']['x'], (float) $jt['_karte']['y'], 'Jagdtipp: ' . $jt['_karte']['name']) : null;
            $h .= '<div><p class="z2-rubrik">Jagdtipps · Stufe ' . esc_html($jt['stufen']) . '</p><h3 class="z2-titel">' . esc_html($t['jagd']['titel'] ?? '') . '</h3>'
                . sw_z2_p((string) $t['jagd']['text'])
                . '<table class="z2-tab"><tr><th>Gebiet</th><th>Gegner</th><th>Seltene</th></tr>'
                . implode('', array_map(fn($g) => '<tr><td>' . esc_html($g['gebiet']) . '</td><td>' . esc_html($g['gegnerstufen']) . '</td><td>'
                    . esc_html(implode(', ', array_map(fn($s) => $s['name'], $g['seltene'])) ?: '–') . '</td></tr>', $jt['gebiete'])) . '</table>'
                . (!empty($t['jagd']['merksaetze']) ? '<ul class="z2-merk">' . implode('', array_map(fn($m) => '<li>' . esc_html((string) $m) . '</li>', array_slice((array) $t['jagd']['merksaetze'], 0, 3))) . '</ul>' : '')
                . sw_z2_stich($k, $k ? 'Hier lauert ' . $jt['_karte']['name'] . ' (' . $jt['_karte']['gebiet'] . ')' : '',
                    !empty($jt['_karte']) ? sw_z2_ort_link((int) $jt['_karte']['map'], (float) $jt['_karte']['x'], (float) $jt['_karte']['y'], $jt['_karte']['name'] . ' (' . $jt['_karte']['gebiet'] . ')') : '')
                . sw_z2_autor('jagd') . '</div>';
        }
        if (!empty($t['rohstoff'])) {
            $rs = $f['rohstoff'];
            $k = !empty($rs['_karte']) ? sw_z_karte((int) $rs['_karte']['map'], (float) $rs['_karte']['x'], (float) $rs['_karte']['y'], 'Fundort: ' . $rs['rohstoff']) : null;
            $h .= '<div><p class="z2-rubrik">Wo findet man …? · ' . esc_html($rs['rohstoff']) . '</p><h3 class="z2-titel">' . esc_html($t['rohstoff']['titel'] ?? '') . '</h3>'
                . sw_z2_p((string) $t['rohstoff']['text'])
                . '<table class="z2-tab"><tr><th>Gebiet</th><th>Fundstellen</th><th>Gegner</th></tr>'
                . implode('', array_map(fn($g) => '<tr><td>' . esc_html($g['gebiet']) . '</td><td>' . (int) $g['fundstellen'] . '</td><td>' . esc_html($g['gegnerstufen_dort'] ?: '–') . '</td></tr>', $rs['beste_gebiete']))
                . '</table><p class="z2-fakt">' . esc_html($rs['beruf'] . ' ab Fertigkeit ' . $rs['noetige_fertigkeit'] . ' · Händler zahlt ' . $rs['haendler_zahlt_beim_verkauf_je_stueck'] . ' je Stück'
                    . ($rs['auktionshaus']['angebote'] ? ' · Auktionshaus ab ' . $rs['auktionshaus']['guenstigster_preis_je_stueck'] : '')) . '</p>'
                . sw_z2_stich($k, $k ? 'Dichteste Fundstelle: ' . $rs['_karte']['gebiet'] : '',
                    !empty($rs['_karte']) ? sw_z2_ort_link((int) $rs['_karte']['map'], (float) $rs['_karte']['x'], (float) $rs['_karte']['y'], $rs['rohstoff'] . ' (' . $rs['_karte']['gebiet'] . ')') : '')
                . sw_z2_autor('rohstoff') . '</div>';
        }
        $h .= '</section>';
    }

    // Steckbriefe (Klasse sw-z-wanted-wrap = Anker für das Interview)
    $texts = [];
    foreach ((array) ($t['steckbriefe'] ?? []) as $s) $texts[(int) ($s['id'] ?? 0)] = (string) ($s['text'] ?? '');
    if (!empty($f['nemesis'])) {
        $h .= '<section class="sw-z-wanted-wrap"><h2 class="z2-sektion">Gesucht – tot oder lebendig</h2><div class="z2-gesucht">';
        $ndisp = function_exists('sw_npc_displays') ? sw_npc_displays(array_column(array_slice($f['nemesis'], 0, 3), '_entry')) : [];
        foreach (array_slice($f['nemesis'], 0, 3) as $nm) {
            $h .= '<article class="z2-brief"><p class="w-kopf">Gesucht</p><p class="w-unter">tot oder lebendig</p>'
                . (!empty($ndisp[$nm['_entry'] ?? 0]) ? sw_npc_box($ndisp[$nm['_entry']], $nm['name'], '', 'w-bild') : '')
                . '<h3>' . esc_html($nm['name']) . '</h3>'
                . '<p class="w-rang">Nemesis · Rang ' . (int) $nm['rang'] . ' · ' . esc_html($nm['ort']) . '</p>'
                . (!empty($nm['_map']) ? '<p class="w-karte"><a href="' . esc_url(sw_z2_ort_link((int) $nm['_map'][0], (float) $nm['_map'][1], (float) $nm['_map'][2], $nm['name'])) . '">☞ Zuletzt gesehen – auf der Weltkarte</a></p>' : '')
                . ($nm['eigenschaften'] ? '<p class="w-eig">' . esc_html(implode(' · ', $nm['eigenschaften'])) . '</p>' : '')
                . '<p class="w-text">' . esc_html($texts[$nm['id']] ?? ('Jagt ' . $nm['opfer'] . '. Vorsicht ist geboten!')) . '</p>'
                . '<p class="w-preis">Belohnung: Ruhm und Ehre</p></article>';
        }
        $h .= '</div></section>';
    }

    // Abschied und Ankunft: feste Vorlagen, kein KI-Text (Fakten unter _abschied)
    if (!empty($f['_abschied'])) $h .= sw_z2_abschied((array) $f['_abschied'], $to);

    if (!empty($t['briefe'])) {
        $h .= '<h2 class="z2-sektion">Leserbriefe</h2><section class="z2-raster z2-n' . min(3, count($t['briefe'])) . '">'
            . implode('', array_map(fn($b) => '<div>' . sw_z2_p($b['text']) . '<p class="z2-autor">' . esc_html($b['unterschrift']) . '</p></div>', array_slice($t['briefe'], 0, 3)))
            . '</section>';
    }
    if (!empty($t['kleinanzeigen'])) {
        $h .= '<h2 class="z2-sektion">Kleinanzeigen</h2><section class="z2-anzeigen">'
            . implode('', array_map(fn($a) => '<div class="z2-anzeige"><p class="ware">' . esc_html($a['ware']) . '</p><p>' . esc_html($a['text']) . '</p>'
                . '<p class="preis">' . esc_html(($a['stueck'] > 1 ? $a['stueck'] . '× · ' : '') . $a['sofortkauf']) . '</p><p class="wer">Auktionshaus · ' . esc_html($a['verkaeufer']) . '</p></div>', $t['kleinanzeigen']))
            . '</section>';
    }
    if (!empty($f['tagebuch'])) {
        $k = $f['tagebuch'][0];
        $h .= '<aside class="z2-tagebuch"><p class="z2-rubrik">Aus dem Tagebuch von ' . esc_html($k['autor']) . '</p><h3 class="z2-titel">' . esc_html($k['titel']) . '</h3>'
            . '<p>' . esc_html($k['auszug']) . '</p><p class="z2-weiter"><a href="' . esc_url(add_query_arg('kapitel', $k['_id'], home_url('/chronik/'))) . '">Ganzes Kapitel lesen →</a></p></aside>';
    }
    $team = !empty($t['geschichten']) ? '<p class="z2-team">Es schrieben: ' . esc_html(implode(' · ', array_map(fn($p) => $p['name'] . ' (' . $p['titel'] . ')',
        array_filter(SW_Z_REDAKTION, fn($p) => $p['titel'] !== '')))) . '</p>' : '';
    $h .= '<footer class="sw-z-foot">' . $team . '<p class="z2-sponsor">Gedruckt mit freundlicher Unterstützung des Dampfdruckkartells – Beutebucht · Gadgetzan · Ratschet · Ewige Warte</p>'
        . '<p class="z2-stand">Der Azeroth-Kurier berichtet über die letzten 24 Stunden bis ' . esc_html(wp_date('j. F, H:i', $to)) . ' Uhr. Alle Angaben ohne Gewähr – Ausrufer können irren.</p></footer></div>';
    return $h;
}

// ---------------------------------------------------------------- Rubrik „Abschied und Ankunft“ (feste Vorlagen, ohne KI)
/** Satzvorlagen: {name} = verlinkter Name mit (Stufe, Volk, Klasse), {stunden} = „68 Stunden“. Gewählt per Hash aus Name und Tag. */
const SW_Z_ABSCHIED_SAETZE = [
    'ruhestand' => [
        '{name} hängt nach {stunden} Abenteuer die Waffen an den Nagel.',
        'Nach {stunden} auf Azeroths Straßen zieht sich {name} in den wohlverdienten Ruhestand zurück.',
        'Ein letzter Gruß an {name}: {stunden} voller Abenteuer – nun ist Feierabend.',
        'Die Taverne hebt den Krug auf {name}: Nach {stunden} Abenteuer beginnt der Ruhestand.',
        'Abschied von {name}: Nach {stunden} unterwegs ruft endlich die Hängematte.',
        '{name} legt nach {stunden} Abenteuer Rüstung und Reisebündel ab und genießt fortan die Ruhe.',
        'Genug Staub geschluckt: {name} verabschiedet sich nach {stunden} Abenteuer in den Ruhestand.',
    ],
    'rueckkehr' => [
        '{name} hält es im Ruhestand nicht aus und ist zurück auf Abenteuerfahrt.',
        'Totgesagte leben länger: {name} kehrt aus dem Ruhestand zurück.',
        'Doch noch nicht alles gesehen: {name} schnürt nach dem Ruhestand wieder die Stiefel.',
    ],
    'neulinge' => [
        'Frisch in Azeroth: {name} beginnt das große Abenteuer.',
        'Willkommen, {name}! Die Welt wartet schon.',
        'Ein neues Gesicht auf den Straßen: {name} hat sich auf den Weg gemacht.',
        'Kaum angekommen, schon unterwegs: {name}.',
        '{name} schnürt die Stiefel und zieht voller Tatendrang los.',
        'Neu im Land und schon neugierig: {name} sieht sich in der Welt um.',
        'Der Kurier begrüßt {name} – möge der Weg kurz und die Beute reich sein.',
    ],
];
const SW_Z_ABSCHIED_TITEL = [
    'ruhestand' => ['Lebt wohl, alte Haudegen', 'Der wohlverdiente Ruhestand', 'Abschied mit Ehren'],
    'neulinge' => ['Willkommen in Azeroth', 'Neue Gesichter', 'Frisch eingetroffen'],
];
const SW_Z_ABSCHIED_SAETZE_MAX = 5; // je Spalte ausformuliert; die übrigen nur als Namensliste

/** Link auf den Steckbrief (wenn die Funktion öffentlich an ist), sonst auf die Charakterseite. */
function sw_z_bot_url(string $name): string {
    if (function_exists('sw_sb_url') && function_exists('sw_sw_state') && sw_sw_state('steckbriefe') === 'an') return sw_sb_url($name);
    return home_url('/charakter/' . rawurlencode($name) . '/');
}

/** Wählt per Hash eine Vorlage, möglichst keine zweimal hintereinander in derselben Ausgabe. */
function sw_z_vorlage(array $liste, string $schluessel, array &$benutzt): string {
    $n = count($liste);
    $i = (int) (crc32($schluessel) % $n);
    for ($k = 0; $k < $n; $k++) {
        if (!isset($benutzt[($i + $k) % $n])) { $i = ($i + $k) % $n; break; }
    }
    $benutzt[$i] = true;
    if (count($benutzt) >= $n) $benutzt = [$i => true];
    return $liste[$i];
}

function sw_z2_abschied(array $a, int $to): string {
    $tag = wp_date('Y-m-d', $to);
    $link = fn(array $x) => '<a href="' . esc_url(sw_z_bot_url((string) $x['name'])) . '">' . esc_html($x['name']) . '</a>';
    $wer = function (array $x) use ($link): string {
        $info = array_filter(['Stufe ' . (int) $x['stufe'], (string) ($x['volk'] ?? ''), (string) ($x['klasse'] ?? '')]);
        return $link($x) . ' (' . esc_html(implode(', ', $info)) . ')';
    };
    $saetze = function (string $art, array $liste) use ($tag, $wer, $link): string {
        $benutzt = [];
        $h = '';
        foreach (array_slice($liste, 0, SW_Z_ABSCHIED_SAETZE_MAX) as $x) {
            $std = max(1, (int) ($x['stunden'] ?? 0));
            $h .= '<p>' . strtr(esc_html(sw_z_vorlage(SW_Z_ABSCHIED_SAETZE[$art], $art . $x['name'] . $tag, $benutzt)),
                ['{name}' => $wer($x), '{stunden}' => esc_html(number_format_i18n($std) . ($std === 1 ? ' Stunde' : ' Stunden'))]) . '</p>';
        }
        $rest = array_slice($liste, SW_Z_ABSCHIED_SAETZE_MAX);
        if ($rest) {
            $zeigen = count($rest) <= 21 ? $rest : array_slice($rest, 0, 20); // nie „und 1 weitere“
            $mehr = count($rest) - count($zeigen);
            $h .= '<p class="z2-fakt">' . (['ruhestand' => 'Ebenfalls verabschiedet: ', 'rueckkehr' => 'Ebenfalls zurück: ', 'neulinge' => 'Ebenfalls neu: '][$art] ?? '')
                . implode(', ', array_map(fn($x) => $link($x) . ' (' . (int) $x['stufe'] . ')', $zeigen))
                . ($mehr > 0 ? ' und ' . number_format_i18n($mehr) . ' weitere' : '') . '.</p>';
        }
        return $h;
    };
    $titel = fn(string $art) => SW_Z_ABSCHIED_TITEL[$art][crc32($art . $tag) % count(SW_Z_ABSCHIED_TITEL[$art])];
    $ruhe = (array) ($a['ruhestand'] ?? []);
    $zur = (array) ($a['rueckkehr'] ?? []);
    $neu = (array) ($a['neulinge'] ?? []);
    $sp = [];
    if ($ruhe || $zur) {
        $s = '<div>';
        if ($ruhe) $s .= '<p class="z2-rubrik">In den Ruhestand · ' . number_format_i18n(count($ruhe)) . '</p><h3 class="z2-titel">' . esc_html($titel('ruhestand')) . '</h3>'
            . $saetze('ruhestand', $ruhe);
        if ($zur) $s .= '<p class="z2-rubrik">Zurück aus dem Ruhestand</p>' . $saetze('rueckkehr', $zur);
        $sp[] = $s . '</div>';
    }
    if ($neu) {
        $sp[] = '<div><p class="z2-rubrik">Neu in Azeroth · ' . number_format_i18n(count($neu)) . '</p><h3 class="z2-titel">' . esc_html($titel('neulinge')) . '</h3>'
            . $saetze('neulinge', $neu) . '</div>';
    }
    if (!$sp) return '';
    return '<h2 class="z2-sektion">Abschied und Ankunft</h2><section class="z2-raster z2-abschied z2-n' . count($sp) . '">' . implode('', $sp) . '</section>';
}

/** Eine gespeicherte Ausgabe neu setzen (nach Layout-Änderungen), ohne neue Texte oder Bilder. */
function sw_z2_neu_setzen(int $post) {
    $s = json_decode((string) get_post_meta($post, 'sw_zeitung_satz', true), true);
    $f = json_decode((string) get_post_meta($post, 'sw_zeitung_fakten', true), true);
    if (!is_array($s) || !is_array($f)) return new WP_Error('sw_z_satz', 'Für diese Ausgabe sind keine Satzdaten gespeichert (vor dem 14.11. erstellt).');
    $h = sw_z2_satz($s['t'], $f, $s['lead'] ?: null, (array) $s['bild'], $s['karte'] ?: null, (string) $s['nr'], (int) $s['to']);
    $r = wp_update_post(['ID' => $post, 'post_content' => "<!-- wp:html -->\n" . $h . "\n<!-- /wp:html -->"], true);
    return is_wp_error($r) ? $r : $post;
}

function sw_zeitung_erstellen(array $o = []) {
    $to = time();
    $from = $to - 86400;
    sw_z_log($o, 'Sammle Fakten …');
    $f = sw_zeitung_fakten($from, $to);
    if (!$f) return new WP_Error('sw_z_db', 'Spieldatenbank nicht erreichbar.');
    // Sonderausgabe: ein vorgegebenes Thema mit festen Fakten (z. B. Erweiterungswechsel) wird der Aufmacher
    if (!empty($o['thema']['titel'])) {
        $th = $o['thema'];
        array_unshift($f['geschichten'], ['key' => 'sonder', 'art' => 'sonderthema', 'ressort' => 'chef', 'score' => 1000,
            'subjekte' => ['sonder'], 'fraktion' => 'beide', 'titel' => (string) $th['titel'],
            'fakten' => (array) ($th['fakten'] ?? []) + ['thema' => (string) $th['titel']], 'winkel' => (string) ($th['winkel'] ?? '')]);
        $f['sonderthema'] = (string) $th['titel'];
        sw_z_log($o, 'Sonderthema: ' . $th['titel']);
    }
    $t = null;
    if (sw_z_env('CMS_NEWS_REDAKTION', '1') !== '0' && !empty($f['geschichten'])) {
        $t = sw_z_redaktion($f, $o);
        if (is_wp_error($t)) { sw_z_log($o, 'Redaktion: ' . $t->get_error_message() . ' – schreibe wie früher in einem Zug.'); $t = null; }
    }
    if (!$t) {
        sw_z_log($o, 'Schreibe Texte …');
        $t = sw_z_texte($f);
        if (is_wp_error($t)) return $t;
    }
    $bilder = !empty($o['bilder']) ? max(0, (int) sw_z_env('CMS_NEWS_IMAGES', '3')) : 0;

    $nr = sw_z_anzahl_ausgaben() + 1;
    $nrText = !empty($o['sonder']) ? 'Sonderausgabe' : 'Ausgabe Nr. ' . $nr;
    $datum = wp_date('l, j. F Y', $to);
    $lead = null;
    if ($bilder > 0) {
        sw_z_log($o, 'Male Aufmacher-Bild …');
        $lead = sw_z_aufmacher_bild($t, 'Azeroth-Kurier ' . $datum, $o);
        $bilder--;
    }

    // Belagerungen und Bosse bekommen eine Tatort-Karte, wenn es einen Ort gibt
    $karteBoss = !empty($f['bosse_besiegt'][0]['_map']) ? sw_z_karte(...array_merge($f['bosse_besiegt'][0]['_map'], ['Tatort: ' . ($f['bosse_besiegt'][0]['boss'] ?? '')])) : null;
    // Bilder der Artikel (die wichtigsten zuerst, so viele wie CMS_NEWS_IMAGES erlaubt)
    $bild = [];
    foreach (array_slice((array) ($t['artikel'] ?? []), 0, 8) as $i => $a) {
        if ($bilder <= 0 || empty($a['bild'])) continue;
        sw_z_log($o, 'Male Bild: ' . ($a['titel'] ?? ''));
        $img = sw_z_bild($a['bild'], $a['titel'] ?? 'Azeroth-Kurier');
        if (is_wp_error($img)) { sw_z_log($o, 'Bild fehlgeschlagen: ' . $img->get_error_message()); } else { $bild[$i] = $img; }
        $bilder--;
    }
    $h = sw_z2_satz($t, $f, $lead, $bild, $karteBoss, $nrText, $to);

    $cat = get_term_by('slug', SW_Z_CAT, 'category') ?: (object) ['term_id' => wp_insert_term('Tageszeitung', 'category', ['slug' => SW_Z_CAT])['term_id'] ?? 0];
    $post = wp_insert_post([
        'post_title' => 'Azeroth-Kurier: ' . $t['schlagzeile'],
        'post_name' => 'azeroth-kurier-' . (!empty($f['sonderthema']) ? 'sonderausgabe-' : '') . wp_date('Y-m-d', $to),
        'post_content' => "<!-- wp:html -->\n" . $h . "\n<!-- /wp:html -->",
        'post_excerpt' => (string) ($t['unterzeile'] ?? ''),
        'post_status' => !empty($o['entwurf']) ? 'draft' : 'publish',
        'post_category' => [(int) $cat->term_id],
    ], true);
    if (is_wp_error($post)) return $post;
    if ($lead) set_post_thumbnail($post, $lead);
    // Satzdaten: damit die Ausgabe nach Layout-Änderungen neu gesetzt werden kann (wp sw-zeitung neu_setzen <id>)
    update_post_meta($post, 'sw_zeitung_satz', wp_slash(wp_json_encode(['t' => $t, 'lead' => $lead ?: 0, 'bild' => $bild, 'karte' => $karteBoss ?: 0, 'nr' => $nrText, 'to' => $to], JSON_UNESCAPED_UNICODE)));
    update_post_meta($post, 'sw_zeitung_fakten', wp_slash(wp_json_encode($f, JSON_UNESCAPED_UNICODE)));
    // Gedächtnis: gedruckte Geschichten, damit spätere Ausgaben Fortsetzungen erkennen
    if (!empty($t['geschichten'])) update_post_meta($post, 'sw_zeitung_geschichten', wp_slash(wp_json_encode($t['geschichten'], JSON_UNESCAPED_UNICODE)));
    // Schlagzeile + Kurzmeldungen für den Login-Bildschirm des Clients (features/werkstatt.php, /serveralert)
    update_post_meta($post, 'sw_zeitung_texte', wp_slash(wp_json_encode(['schlagzeile' => (string) ($t['schlagzeile'] ?? ''), 'unterzeile' => (string) ($t['unterzeile'] ?? ''),
        'kurzmeldungen' => array_values((array) ($t['kurzmeldungen'] ?? []))], JSON_UNESCAPED_UNICODE)));
    // Zusatz-Rubriken (features/horoskop.php, interview.php) planen hier nur ihre eigenen Aufrufe – die Ausgabe hängt nie davon ab
    try { do_action('sw_zeitung_nach_erstellen', (int) $post, $f); } catch (Throwable $e) { error_log('[sw-zeitung] Rubriken: ' . $e->getMessage()); }
    return $post;
}

// Ausgaben mit eigenem Satz (z. B. Extrablatt): Post-Meta sw_zeitung_css = Datei in theme/zeitung/, nur auf dieser Seite geladen
add_action('wp_enqueue_scripts', function () {
    if (!is_singular('post')) return;
    $css = (string) get_post_meta(get_queried_object_id(), 'sw_zeitung_css', true);
    $f = get_stylesheet_directory() . '/' . SW_Z2_ASSETS . $css;
    if (!preg_match('/^[a-z0-9-]+\.css$/', $css) || !is_file($f)) return;
    wp_enqueue_style('sw-zeitung-' . basename($css, '.css'), get_stylesheet_directory_uri() . '/' . SW_Z2_ASSETS . $css, [], (string) filemtime($f));
});

// ---------------------------------------------------------------- Archiv-Seite
add_shortcode('sw_zeitung_archiv', function () {
    $q = new WP_Query(['category_name' => SW_Z_CAT, 'posts_per_page' => 30, 'post_status' => 'publish',
        'meta_query' => [['key' => 'sw_build', 'compare' => 'NOT EXISTS']]]); // der Build hat seine eigene Seite /build/
    if (!$q->have_posts()) {
        $h = (int) sw_z_env('CMS_NEWS_HOUR', '6');
        $txt = get_option('sw_zeitung_taeglich_aus')   // Tagesausgabe eingestellt: nur noch die Sonntagsausgabe (sw-sonntag.php)
            ? 'Der Azeroth-Kurier erscheint sonntags um ' . $h . ' Uhr, mit dem Rückblick auf die Woche. Montags bis samstags gibt es den Azeroth-Build.'
            : 'Die erste Ausgabe des Azeroth-Kuriers erscheint am nächsten Morgen um ' . $h . ' Uhr.';
        return function_exists('sw_leer') ? sw_leer('zeitung', ['text' => $txt, 'link' => [home_url('/build/'), 'Zum Azeroth-Build']])
            : '<p class="sw-notice">' . esc_html($txt) . '</p>';
    }
    $out = '<div class="sw-cards">';
    foreach ($q->posts as $p) {
        $out .= '<article class="sw-card-a sw-z-card">' . get_the_post_thumbnail($p, 'medium_large') . '<p class="sw-kicker">'
            . esc_html(get_the_date('l, j. F Y', $p)) . '</p><h3><a href="' . esc_url(get_permalink($p)) . '">' . esc_html(preg_replace('/^Azeroth-Kurier: /', '', $p->post_title))
            . '</a></h3><p class="sw-excerpt">' . esc_html(get_the_excerpt($p)) . '</p></article>';
    }
    return $out . '</div>';
});

// ---------------------------------------------------------------- WP-CLI `sw-kurier rubriken` (einziger Ort; die Handler dazu liegen in features/horoskop.php und features/interview.php)
if (defined('WP_CLI') && WP_CLI) {
    function sw_kr_cli($args, $assoc): void {
        $id = (int) ($args[0] ?? 0);
        if (!$id) {
            $p = get_posts(['category_name' => SW_Z_CAT, 'post_status' => 'publish', 'numberposts' => 1,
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
