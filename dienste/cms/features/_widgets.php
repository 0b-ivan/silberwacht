<?php
/*
 * Silberwacht – Widget-System (keine schaltbare Funktion: sw-features.php lädt diese Datei vor allen Funktionen).
 *
 * Registry:  sw_wg_register('id', ['title' => …, 'render' => callable, 'auth' => bool, 'size' => 4, 'sizes' => [4, 8, 12],
 *                                   'feature' => 'slug', 'page' => 'seiten-slug', 'url' => …, 'icon' => 'wow_icon', 'desc' => …,
 *                                   'group' => welt|mit|mein, 'cache' => Sekunden, 'dashboard' => bool])
 *   render() liefert '' (nichts zu zeigen → Widget fällt weg) oder HTML oder
 *   ['html' => …, 'badge' => …, 'more' => [[Text, URL], …], 'class' => …, 'bare' => bool (ohne Kopf), 'title' => …, 'url' => …].
 * Raster: 12 Spalten (3 Viertel, 4 Drittel, 6 Hälfte, 8 zwei Drittel, 12 ganz). sw_wg_grid() packt die Widgets zeilenweise
 *   und verteilt den Rest einer Zeile auf ihre Widgets – es bleiben keine Löcher. Tablet: 2 Spalten (eigene Packung), Handy: 1.
 * Benutzt von: Startseite (features/startlage.php) und „Mein Silberwacht“ (features/dashboard.php).
 *
 * Außerdem: sw_wg_guest_ok() – Seiten, die Gästen nur eine Anmelde-Aufforderung zeigen, verschwinden für Gäste aus Menü,
 *   Fußzeile, /entdecken/ und Startseite (SW_WG_NUR_ANGEMELDET; die Seite selbst bleibt per Adresse erreichbar).
 */
defined('ABSPATH') || exit;

const SW_WG_SIZES = [3 => 'Viertel', 4 => 'Drittel', 6 => 'Hälfte', 8 => 'Zwei Drittel', 12 => 'Ganze Breite'];
/** Größen im Dashboard: S = ein Drittel, M = zwei Drittel, L = ganze Breite. */
const SW_WG_SML = [4 => 'S', 8 => 'M', 12 => 'L'];
/** Symbol für Ruhm (Spielwährung Gold hat Münzen – Ruhm bekommt die Ehrenmedaille). */
const SW_WG_RUHM_ICON = 'achievement_guildperk_honorablemention';
const SW_WG_GROUPS = ['mein' => 'Für dich', 'welt' => 'Lage in Azeroth', 'mit' => 'Mitmachen'];

if (!function_exists('sw_echt_sql')) {
    /**
     * SW-305: SQL-Bedingung „echtes Spielerkonto“ für alle Zählungen und Listen echter Spieler. Nicht echt sind die
     * Zufallsbots (RNDBOT…), der Auktionshaus-Bot (AHBOT, Charaktere Patchova/Krelor/Leawe), die Nachtspuk-Geister (SPUK…)
     * und die Prüfkonten (SWPRUEF…). $spalte = Kontonamen-Spalte, z. B. 'a.username' oder 'username'.
     * Nur zur Laufzeit aufrufen (Datei lädt vor allen Funktionen, aber nach einigen mu-plugins).
     */
    function sw_echt_sql(string $spalte = 'a.username'): string {
        $u = "UPPER($spalte)";
        return "($u NOT LIKE 'RNDBOT%' AND $u <> 'AHBOT' AND $u NOT LIKE 'SPUK%' AND $u NOT LIKE 'SWPRUEF%')";
    }
}

/** Seiten ohne Sinn für Gäste (geprüft 16.11.2026: zeigen ohne Anmeldung nur „Melde dich an“). */
const SW_WG_NUR_ANGEMELDET = [
    'kodex',               // Lore-Kodex: nur Entdecktes der eigenen Charaktere
    'brief-an-einen-bot',  // nur Formular, ohne Anmeldung nur Hinweis
    'tippspiel',           // Einsatz in Ruhm, Gäste können nicht tippen
    'umfragen',            // Abstimmen nur angemeldet
    'inserieren',          // Kleinanzeige aufgeben kostet Ruhm
    'meine-charaktere',
    'mein-silberwacht',
    'client',              // Download nur für Angemeldete
];

/** Darf ein Gast diese Seite in Menüs/Listen sehen? (Angemeldete: immer) */
function sw_wg_guest_ok(string $page): bool {
    $page = trim($page, '/');
    if ($page === '' || is_user_logged_in()) return true;
    $ok = !in_array($page, SW_WG_NUR_ANGEMELDET, true);
    // Taverne: Gäste können mitlesen – solange das Brett leer ist, gibt es aber nichts zu lesen
    if ($ok && $page === 'taverne' && post_type_exists('sw_taverne')) {
        $ok = (int) (wp_count_posts('sw_taverne')->publish ?? 0) > 0;
    }
    return (bool) apply_filters('sw_wg_guest_ok', $ok, $page);
}

// ---------------------------------------------------------------- Registry
function sw_wg_register(string $id, array $a): void {
    $GLOBALS['sw_wg_registry'][$id] = $a + [
        'title' => $id, 'render' => null, 'auth' => false, 'size' => 4, 'sizes' => [4, 8, 12], 'feature' => '', 'page' => '',
        'url' => '', 'icon' => '', 'desc' => '', 'group' => 'welt', 'cache' => 0, 'dashboard' => true,
    ];
}

function sw_wg_def(string $id): ?array {
    return $GLOBALS['sw_wg_registry'][$id] ?? null;
}

/** Darf der aktuelle Besucher dieses Widget sehen? */
function sw_wg_allowed(string $id): bool {
    $w = sw_wg_def($id);
    if (!$w || !is_callable($w['render'])) return false;
    if ($w['auth'] && !is_user_logged_in()) return false;
    if ($w['feature'] !== '' && !(function_exists('sw_sw_on') && sw_sw_on($w['feature']))) return false;
    if ($w['page'] !== '' && !sw_wg_guest_ok($w['page'])) return false;
    return true;
}

/** Alle Widgets, die der Besucher sehen darf: [id => Definition]. */
function sw_wg_all(bool $dashboardOnly = false): array {
    $out = [];
    foreach (array_keys($GLOBALS['sw_wg_registry'] ?? []) as $id) {
        if (!sw_wg_allowed($id)) continue;
        $w = sw_wg_def($id);
        if ($dashboardOnly && !$w['dashboard']) continue;
        $out[$id] = $w;
    }
    return $out;
}

/** Inhalt eines Widgets (zwischengespeichert, wenn öffentlich und 'cache' gesetzt) oder null. */
function sw_wg_body(string $id): ?array {
    if (!sw_wg_allowed($id)) return null;
    $w = sw_wg_def($id);
    // Phase im Schlüssel: nach einem Kapitelwechsel zeigt kein Kasten mehr die alte Höchststufe (Kapiteltest 21.11.)
    $ck = ($w['cache'] && !$w['auth']) ? 'sw_wg_' . $id . '_' . (sw_sw_previewer() ? 'v' : 'p') . (is_user_logged_in() ? 'a' : 'g')
        . '_' . (string) (sw_wg_phase()['raw'] ?? '') : '';
    if ($ck !== '') {
        $c = get_transient($ck);
        if (is_array($c)) return $c ?: null;
    }
    try {
        $r = call_user_func($w['render'], $w);
    } catch (Throwable $e) {
        error_log('[sw-widgets] ' . $id . ': ' . $e->getMessage());
        $r = '';
    }
    if (is_string($r)) $r = $r === '' ? [] : ['html' => $r];
    if (!is_array($r) || (($r['html'] ?? '') === '')) $r = [];
    if ($ck !== '') set_transient($ck, $r, (int) $w['cache']);
    return $r ?: null;
}

/** Zeilen packen: [Schlüssel => Spalten] → [Schlüssel => Spalten mit verteiltem Rest]. Reihenfolge bleibt. */
function sw_wg_pack(array $sizes, int $cols = 12): array {
    $out = [];
    $row = [];
    $used = 0;
    $flush = function () use (&$out, &$row, &$used, $cols) {
        if (!$row) return;
        $left = $cols - $used;
        $n = count($row);
        $each = intdiv($left, $n);
        $extra = $left - $each * $n;
        foreach ($row as $i => $k) $out[$k] += $each + ($i >= $n - $extra ? 1 : 0);
        $row = [];
        $used = 0;
    };
    foreach ($sizes as $k => $s) {
        $s = max(1, min($cols, (int) $s));
        if ($used + $s > $cols) $flush();
        $out[$k] = $s;
        $row[] = $k;
        $used += $s;
        if ($used === $cols) $flush();
    }
    $flush();
    return $out;
}

function sw_wg_icon_url(string $name, string $size = 'large'): string {
    return home_url('/zam/images/wow/icons/' . $size . '/' . rawurlencode($name) . '.jpg');
}

/** Ein Widget als Karte. */
function sw_wg_card(string $id, array $r, int $span, int $spanT, int $size = 0): string {
    $w = sw_wg_def($id) ?? [];
    $title = (string) ($r['title'] ?? $w['title'] ?? $id);
    $url = (string) ($r['url'] ?? $w['url'] ?? '');
    $h = '<article class="sw-wg sw-wg--' . esc_attr($id) . ($span >= 8 ? ' is-wide' : '') . ($span >= 12 ? ' is-full' : '')
        . (!empty($r['class']) ? ' ' . esc_attr($r['class']) : '') . '" style="--span:' . $span . ';--span-t:' . $spanT . '" data-wg="' . esc_attr($id) . '"'
        . ' data-size="' . ($size ?: $span) . '" data-sizes="' . esc_attr(implode(',', array_map('intval', (array) ($w['sizes'] ?? [])))) . '"'
        . ' data-title="' . esc_attr($title) . '">';
    if (empty($r['bare'])) {
        $h .= '<header class="sw-wg-head">'
            . (!empty($w['icon']) ? '<img class="sw-wg-ico" src="' . esc_url(sw_wg_icon_url($w['icon'], 'medium')) . '" alt="" width="28" height="28" loading="lazy">' : '')
            . '<h3>' . ($url !== '' ? '<a href="' . esc_url($url) . '">' . esc_html($title) . '</a>' : esc_html($title)) . '</h3>'
            . (!empty($r['badge']) ? '<span class="sw-wg-badge">' . $r['badge'] . '</span>' : '') . '</header>';
    }
    $h .= '<div class="sw-wg-body">' . $r['html'] . '</div>';
    if (!empty($r['more'])) {
        $h .= '<footer class="sw-wg-more">';
        foreach ($r['more'] as [$l, $u]) $h .= '<a href="' . esc_url($u) . '">' . esc_html($l) . ' <span aria-hidden="true">→</span></a>';
        $h .= '</footer>';
    }
    return $h . '</article>';
}

/** Raster aus [[id, Spalten], …]; leere Widgets fallen weg, die Zeilen werden lückenlos gepackt. */
/** $bare: Widgets ohne eigenen Kopf (wenn der Abschnitt schon so heißt). $pack false: Breiten wie gewählt (Dashboard, Mauerwerk-Raster). */
function sw_wg_grid(array $items, string $class = '', bool $bare = false, bool $pack = true): string {
    sw_wg_assets();
    $bodies = [];
    $sizes = [];
    foreach ($items as $i => $it) {
        [$id, $size] = $it + [1 => 0];
        $w = sw_wg_def($id);
        if (!$w) continue;
        $b = sw_wg_body($id);
        if (!$b) continue;
        if ($bare) $b['bare'] = true;
        $bodies[$i] = [$id, $b];
        $sizes[$i] = (int) ($size ?: $w['size']);
    }
    if (!$bodies) return '';
    $span = $pack ? sw_wg_pack($sizes, 12) : $sizes;
    $spanT = $pack ? sw_wg_pack(array_map(fn($s) => $s >= 8 ? 12 : 6, $sizes), 12) : array_map(fn($s) => $s >= 8 ? 12 : 6, $sizes);
    $h = '<div class="sw-wg-grid' . ($class !== '' ? ' ' . esc_attr($class) : '') . '">';
    foreach ($bodies as $i => [$id, $b]) $h .= sw_wg_card($id, $b, $span[$i], $spanT[$i], $sizes[$i]);
    return $h . '</div>';
}

/** Abschnitt mit Überschrift und Raster (für die Startseite). */
function sw_wg_section(string $hid, string $title, string $sub, string $grid, string $class = ''): string {
    if ($grid === '') return '';
    return '<section class="sw-wg-sec alignfull' . ($class !== '' ? ' ' . esc_attr($class) : '') . '" aria-labelledby="' . esc_attr($hid) . '"><div class="sw-wg-sec-in">'
        . '<h2 id="' . esc_attr($hid) . '" class="sw-wg-sec-title">' . esc_html($title) . ($sub !== '' ? ' <small>' . esc_html($sub) . '</small>' : '') . '</h2>'
        . $grid . '</div></section>';
}

function sw_wg_assets(): void {
    static $done = false;
    if ($done || !function_exists('sw_sw_asset')) return;
    $done = true;
    wp_enqueue_style('sw-wg', sw_sw_asset('widgets.css'), [], null);
    wp_enqueue_script('sw-wg', sw_sw_asset('widgets.js'), [], null, ['in_footer' => true, 'strategy' => 'defer']);
}

// ---------------------------------------------------------------- Kleine Bausteine
/** Verlaufslinie (SVG, füllt ihren Kasten) aus [[ts, wert], …]; Mindestspanne ±4 %, damit Rauschen flach bleibt. */
function sw_wg_spark(array $pts, string $color, string $label): string {
    if (count($pts) < 2) return '';
    $W = 300; $H = 80; $P = 3;
    $t0 = $pts[0][0]; $t1 = end($pts)[0];
    if ($t1 <= $t0) return '';
    $vals = array_column($pts, 1);
    $lo = min($vals); $hi = max($vals);
    $min = max(abs($hi), abs($lo)) * 0.08;
    if ($hi - $lo < $min) { $c = ($hi + $lo) / 2; $lo = $c - $min / 2; $hi = $c + $min / 2; }
    if ($hi - $lo < 1e-9) { $lo -= 1; $hi += 1; }
    $xy = [];
    foreach ($pts as [$t, $v]) {
        $xy[] = round($P + ($W - 2 * $P) * ($t - $t0) / ($t1 - $t0), 1) . ',' . round($P + ($H - 2 * $P) * (1 - ($v - $lo) / ($hi - $lo)), 1);
    }
    $line = implode(' ', $xy);
    $area = $P . ',' . ($H - $P) . ' ' . $line . ' ' . ($W - $P) . ',' . ($H - $P);
    return '<div class="sw-wg-fill"><svg class="sw-wg-spark" viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr($label) . '">'
        . '<polygon points="' . $area . '" fill="' . esc_attr($color) . '" opacity=".14"/>'
        . '<polyline points="' . $line . '" fill="none" stroke="' . esc_attr($color) . '" stroke-width="1.8" vector-effect="non-scaling-stroke" stroke-linejoin="round"/></svg></div>';
}

/** Prozent mit Vorzeichen und Pfeil: „▲ +1,4 %“ */
function sw_wg_pct(float $p, int $dec = 1): string {
    $p = round($p, $dec);
    $cls = $p > 0.0001 ? 'is-up' : ($p < -0.0001 ? 'is-down' : 'is-flat');
    $arrow = $p > 0.0001 ? '▲' : ($p < -0.0001 ? '▼' : '■');
    return '<span class="sw-wg-chg ' . $cls . '">' . $arrow . ' ' . ($p > 0 ? '+' : ($p < 0 ? '−' : '')) . esc_html(number_format_i18n(abs($p), $dec)) . ' %</span>';
}

function sw_wg_gold(int $c): string {
    return number_format_i18n(intdiv(max(0, $c), 10000)) . ' Gold';
}

function sw_wg_ago(int $ts): string {
    return $ts ? 'vor ' . human_time_diff($ts, time()) : '';
}

/** Kurzer Text: erste Sätze bis $len Zeichen, an einer Wortgrenze. */
function sw_wg_cut(string $t, int $len): string {
    $t = trim((string) preg_replace('/\s+/u', ' ', $t));
    if (mb_strlen($t) <= $len) return $t;
    $cut = mb_substr($t, 0, $len);
    $dot = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '! '));
    if ($dot > $len * 0.4) return mb_substr($cut, 0, $dot + 1);
    return rtrim(mb_substr($cut, 0, (int) mb_strrpos($cut, ' ')), ' ,;:–-') . ' …';
}

// ---------------------------------------------------------------- Daten (zwischengespeichert)
/** Höchststufe aus dem Bracket-Namen wie ps_cap() im Startskript sw: 60_x/70_x/80_x → 60/70/80, sonst die zweite Zahl (61_64 → 64, 65_69 → 69). */
function sw_wg_cap(string $br): int {
    $t = explode('_', $br);
    return in_array($t[0], ['60', '70', '80'], true) ? (int) $t[0] : (int) ($t[1] ?? $t[0]);
}

/** Phase des Fortschritts-Systems (z. B. „60_1_2“) aus /stream/updates/phase.txt (Caddy, SW_PHASE) – 1 Stunde gemerkt. */
function sw_wg_phase(): array {
    $c = get_transient('sw_wg_phase');
    if (!is_array($c)) {
        $raw = '';
        // bracket.txt = echte Phase (phase.txt ist für den Client umgeschrieben: 61_64 → 70_61_64)
        foreach (['bracket', 'phase'] as $datei) {
            $r = wp_remote_get('http://web/stream/updates/' . $datei . '.txt', ['timeout' => 2]);
            if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) $raw = trim((string) wp_remote_retrieve_body($r));
            if (preg_match('/^\d{1,2}(_\d+)*$/', $raw)) break;
            $raw = '';
        }
        $max = $raw !== '' ? sw_wg_cap($raw) : 0;
        if (!$max && function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
            // Ersatz: höchste Stufe, die ein Bot erreicht hat (Bots steigen bis zur Obergrenze)
            $n = sw_lm_db_names();
            $max = (int) (sw_lm_rows($db, "SELECT MAX(c.level) AS m FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE UPPER(a.username) LIKE 'RNDBOT%'")[0]['m'] ?? 0);
            mysqli_close($db);
        }
        $c = ['raw' => $raw, 'max' => $max];
        set_transient('sw_wg_phase', $c, MINUTE_IN_SECONDS);   // kurz: der Verwalter wechselt die Phase ohne Zugriff auf WordPress
    }
    $m = (int) $c['max'];
    $c['era'] = $m <= 0 ? '' : ($m <= 60 ? 'Classic' : ($m <= 70 ? 'The Burning Crusade' : 'Wrath of the Lich King'));
    return $c;
}

/** Stand der Erweiterungen aus der Höchststufe (60 → Classic, 70 → TBC, sonst WotLK), damit Texte mit jeder Phase stimmen.
 *  Gleiche Regeln wie Stand() in lua_scripts/Wissensdatenbank/Wissensdatenbank.lua. */
function sw_wg_stand(): array {
    $max = (int) (sw_wg_phase()['max'] ?? 0) ?: 60;
    $n = $max <= 60 ? 1 : ($max <= 70 ? 2 : 3);
    $alle = ['Classic', 'The Burning Crusade', 'Wrath of the Lich King'];
    $und = fn(array $l): string => count($l) > 1 ? implode(', ', array_slice($l, 0, -1)) . ' und ' . end($l) : (string) ($l[0] ?? '');
    return ['stufe' => (string) $max, 'erweiterung' => $alle[$n - 1], 'erlaubt' => $und(array_slice($alle, 0, $n)),
        'gesperrt' => $und(array_slice($alle, $n)), 'welten' => $und(array_slice(['Östliche Königreiche', 'Kalimdor', 'Scherbenwelt', 'Nordend'], 0, $n + 1))];
}

/** Platzhalter in Texten (Wissensdatenbank, Startseite …): {stufe} {erweiterung} {erlaubt} {gesperrt} {welten}.
 *  Eine Zeile, in der ein Platzhalter leer bleibt (z. B. {gesperrt}, wenn alles frei ist), fällt ganz weg.
 *  Bot-Systeme (SW-2): {lebensglut} {seelenfaden} {belagerung} {hueter} verschwinden selbst; ist das System aus,
 *  fällt die ganze Zeile weg. */
function sw_wg_platzhalter(string $t): string {
    if (strpos($t, '{') === false) return $t;
    $s = sw_wg_stand();
    $out = [];
    foreach (explode("\n", $t) as $z) {
        $leer = false;
        $z = preg_replace_callback('/\{(stufe|erweiterung|erlaubt|gesperrt|welten|lebensglut|seelenfaden|belagerung|hueter)\}/', function ($m) use ($s, &$leer) {
            if (!isset($s[$m[1]])) {   // Bot-System
                if (function_exists('sw_system_an') && !sw_system_an($m[1])) $leer = true;
                return '';
            }
            if ($s[$m[1]] === '') $leer = true;
            return $s[$m[1]];
        }, $z);
        if (!$leer) $out[] = $z;
    }
    return implode("\n", $out);
}

// ---------------------------------------------------------------- Kapitel der Geschichte (Startseite, Serverstatus)
/** Ersatz, falls lua_scripts/Wissensdatenbank/Kapitel.lua nicht lesbar ist: Phase → [Kapitel, ein Satz dazu].
 *  Maßgeblich ist Kapitel.lua (sw_gs_kapitel) – dort stehen auch Akte, Lore und was freigeschaltet wird. */
const SW_GS_KAPITEL = [
    '60_1_1' => ['Die Schwarzfelsspitze', 'Am Schwarzfels sammeln sich die ersten Helden der Stufe 60 gegen Drakkisath und die Legion der Schwarzfaust.'],
    '60_1_2' => ['Der Geschmolzene Kern', 'Unter dem Schwarzfels regt sich Ragnaros, der Feuerfürst – die ersten Schlachtzüge steigen in den Kern hinab.'],
    '60_2_1' => ['Onyxias Hort', 'Die Brutmutter der schwarzen Drachen zeigt in den Düstermarschen ihr wahres Gesicht.'],
    '60_2_2' => ['Der Pechschwingenhort', 'Auf dem Gipfel des Schwarzfels sammelt Nefarian seine Brut für den Krieg gegen die Völker Azeroths.'],
    '60_3_1' => ['Zul\'Gurub', 'Im Schlingendorntal erhebt sich der Blutgott Hakkar, und die Gurubashi folgen seinem Ruf.'],
    '60_3_2' => ['Die Ruinen von Ahn\'Qiraj', 'Der Gong in Silithus ist geschlagen: Die Tore von Ahn\'Qiraj öffnen sich für die Heere Azeroths.'],
    '60_3_3' => ['Der Tempel von Ahn\'Qiraj', 'Tief im Tempel erwacht der Alte Gott C\'Thun – das letzte Kapitel der alten Welt.'],
    '61_64'  => ['Höllenfeuer und Zangarmarschen', 'Das Dunkle Portal ist offen: Ehrenfeste und Thrallmar halten die Stellung auf der Höllenfeuerhalbinsel.'],
    '65_69'  => ['Nagrand und die Wälder von Terokkar', 'Tiefer in der Scherbenwelt rufen Shattrath, Nagrand, der Schergrat und das Schattenmondtal.'],
    '70_1_1' => ['Die Lüfte der Scherbenwelt', 'Die Helden erreichen Stufe 70 und erheben sich auf Flugtieren über die Scherbenwelt.'],
    '70_1_2' => ['Heroische Pfade', 'Die Verliese der Scherbenwelt werden heroisch – die Fraktionen verlangen nach ihren Besten.'],
    '70_2_1' => ['Gruul und Magtheridon', 'Gruul der Drachenschlächter und der gefangene Grubenlord Magtheridon fordern die ersten Schlachtzüge heraus.'],
    '70_2_2' => ['Karazhan', 'Medivhs Turm im Gebirgspass der Totenwinde öffnet seine Tore – Geister und Erinnerungen warten.'],
    '70_2_3' => ['Ogri\'la', 'Die Oger von Ogri\'la bitten die Helden im Schergrat um Hilfe gegen die Legion.'],
    '70_3_1' => ['Die Höhle des Schlangenschreins', 'Lady Vashj sammelt die Naga im Echsenkessel – Illidans Dienerin muss fallen.'],
    '70_3_2' => ['Die Festung der Stürme', 'Kael\'thas Sonnenwanderer herrscht über das Auge, die Himmelswache der Sha\'tari steigt in die Lüfte.'],
    '70_4_1' => ['Die Schlacht um den Berg Hyjal', 'In den Höhlen der Zeit stehen die Helden an der Seite von Jaina und Thrall gegen Archimonde.'],
    '70_4_2' => ['Der Schwarze Tempel', 'Illidan Sturmgrimm erwartet die Helden im Schwarzen Tempel im Schattenmondtal.'],
    '70_5'   => ['Zul\'Aman', 'Zul\'jin ruft die Amani zum Krieg gegen die Elfen der Geisterlande.'],
    '70_6_1' => ['Die Insel von Quel\'Danas', 'Die Offensive der Zerschmetterten Sonne beginnt auf der Insel von Quel\'Danas.'],
    '70_6_2' => ['Das Sonnenbrunnenplateau', 'Kil\'jaeden will durch den Sonnenbrunnen nach Azeroth – das letzte Gefecht der Scherbenwelt.'],
    '70_6_3' => ['Das Sonnenbrunnenplateau', 'Kil\'jaeden will durch den Sonnenbrunnen nach Azeroth – das letzte Gefecht der Scherbenwelt.'],
    '71_74'  => ['Heulender Fjord und Boreanische Tundra', 'Die Flotten der Allianz und der Horde landen in Nordend – der Krieg gegen den Lichkönig beginnt.'],
    '75_79'  => ['Von Zul\'Drak bis zur Eiskrone', 'Durch Sturmgipfel, Zul\'Drak und das Sholazarbecken rücken die Helden auf die Eiskrone vor.'],
    '80_1_1' => ['Stufe 80 – Dalaran über Nordend', 'Die Helden erreichen Stufe 80, und Dalaran schwebt über dem Kristallsangwald.'],
    '80_1_2' => ['Heroische Pfade Nordends', 'Die Verliese Nordends werden heroisch – die Argentumdämmerung braucht jede Klinge.'],
    '80_1_3' => ['Naxxramas und Malygos', 'Kel\'Thuzads Nekropole schwebt über der Drachenöde, und Malygos zieht im Nexus seine Kreise.'],
    '80_2'   => ['Die Geheimnisse von Ulduar', 'Unter den Sturmgipfeln regt sich in Ulduar der Alte Gott Yogg-Saron.'],
    '80_3'   => ['Die Prüfung des Kreuzfahrers', 'Tirion Fordring ruft das Argentumturnier aus, um Champions für den letzten Sturm zu finden.'],
    '80_4_1' => ['Der Fall des Lichkönigs', 'Die Eiskronenzitadelle öffnet sich: Arthas erwartet die Helden auf dem Frostthron.'],
    '80_4_2' => ['Das Rubinsanktum', 'Halion greift das Rubinsanktum an – das letzte Kapitel im Zeitalter des Lichkönigs.'],
];
const SW_GS_ZEITALTER = [['Classic', 'Die alte Welt', 'classic'], ['The Burning Crusade', 'Die Scherbenwelt', 'tbc'], ['Wrath of the Lich King', 'Nordend', 'wotlk']];

/** Römische Zahl für Akte (1–39). */
function sw_gs_roemisch(int $n): string {
    $out = '';
    foreach (['X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $z => $w) { while ($n >= $w) { $out .= $z; $n -= $w; } }
    return $out;
}

/** Alle Kapitel in Phasen-Reihenfolge: phase => [titel, satz, lore, neu[], akt (Nummer, 0 = ohne), akt_name, akt_label].
 *  Quelle: lua_scripts/Wissensdatenbank/Kapitel.lua (im CMS-Container /srv/wissensdatenbank, dieselbe Datei liest das Spiel);
 *  gelesen mit dem Lua-Leser der Wissensdatenbank (features/wissen.php), je Dateistand 1 Tag gemerkt. Ohne Datei: SW_GS_KAPITEL. */
function sw_gs_kapitel(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $datei = (defined('SW_WDB_DIR') ? SW_WDB_DIR : '/srv/wissensdatenbank') . '/Kapitel.lua';
    $roh = null;
    if (class_exists('Sw_Wdb_Lua') && @is_readable($datei)) {
        $key = 'sw_gs_kap_' . md5($datei . '|' . @filemtime($datei) . '|' . @filesize($datei));
        $roh = get_transient($key);
        if (!is_array($roh)) {
            try {
                $roh = (array) (Sw_Wdb_Lua::parse((string) file_get_contents($datei))['SW_KAPITEL_DATEN'] ?? []);
            } catch (Throwable $e) {
                error_log('[sw] Kapitel.lua: ' . $e->getMessage());
                $roh = [];
            }
            set_transient($key, $roh, DAY_IN_SECONDS);
        }
    }
    $out = [];
    $akte = (array) ($roh['akte'] ?? []);
    $zaehler = [];   // Kapitelnummer je Akt und Zeitalter (wie SW_Kapitel.lua und werkzeuge/kapitel_bilder/liste.lua)
    foreach ((array) ($roh['kapitel'] ?? []) as $k) {
        if (!is_array($k) || empty($k['phase']) || empty($k['titel'])) continue;
        // akt fehlt = ohne Akt; Akt 0 ist der Prolog (label in „akte“ statt „Akt 0“)
        $hat = isset($k['akt']);
        $a = (int) ($k['akt'] ?? 0);
        $aname = $hat ? (string) ($akte[$a]['name'] ?? '') : '';
        $kurz = $hat ? (string) ($akte[$a]['label'] ?? ('Akt ' . sw_gs_roemisch($a))) : '';
        $cap = function_exists('sw_wg_cap') ? sw_wg_cap((string) $k['phase']) : 60;
        $z = $cap <= 60 ? 0 : ($cap <= 70 ? 1 : 2);
        $nr = $hat ? ($zaehler[$z . '_' . $a] = ($zaehler[$z . '_' . $a] ?? 0) + 1) : 0;
        $out[(string) $k['phase']] = ['titel' => (string) $k['titel'], 'satz' => (string) ($k['satz'] ?? ''), 'lore' => trim((string) ($k['lore'] ?? '')),
            'neu' => array_values(array_filter(array_map('strval', (array) ($k['neu'] ?? [])), 'strlen')),
            'akt' => $a, 'hat_akt' => $hat, 'nr' => $nr, 'zeitalter' => $z, 'akt_name' => $aname,
            'akt_label' => $kurz !== '' ? $kurz . ($aname !== '' ? ' – ' . $aname : '') : ''];
    }
    if (!$out) {
        foreach (SW_GS_KAPITEL as $ph => [$t, $s]) {
            $cap = function_exists('sw_wg_cap') ? sw_wg_cap((string) $ph) : 60;
            $out[$ph] = ['titel' => $t, 'satz' => $s, 'lore' => '', 'neu' => [], 'akt' => 0, 'hat_akt' => false, 'nr' => 0,
                'zeitalter' => $cap <= 60 ? 0 : ($cap <= 70 ? 1 : 2), 'akt_name' => '', 'akt_label' => ''];
        }
    }
    return $cache = $out;
}

/** Ein Kapitel (oder null) – für Ankündigungen beim Wechsel (features/erweiterung.php). */
function sw_gs_kapitel_info(string $phase): ?array {
    return sw_gs_kapitel()[$phase] ?? null;
}

/** Wo steht die Geschichte? Zeitalter (0–2), Akt, Kapitel, Satz, Lore, Höchststufe, nächstes Kapitel. */
function sw_gs_stand(): array {
    $ph = sw_wg_phase();
    $raw = (string) ($ph['raw'] ?? '');
    $max = (int) ($ph['max'] ?? 0) ?: 60;
    $z = $max <= 60 ? 0 : ($max <= 70 ? 1 : 2);
    $alle = sw_gs_kapitel();
    $k = $alle[$raw] ?? ($max < 60 ? ['titel' => 'Die Welt erwacht', 'satz' => 'Azeroth ist jung, die Helden sind noch auf dem Weg zur Stufe 60.'] : []);
    $kap = (string) ($k['titel'] ?? '');
    $keys = array_keys($alle);
    $i = array_search($raw, $keys, true);
    $next = '';
    if ($i !== false) {
        for ($j = $i + 1; $j < count($keys); $j++) {
            if ($alle[$keys[$j]]['titel'] !== $kap) { $next = $alle[$keys[$j]]['titel']; break; }
        }
    }
    return ['raw' => $raw, 'stufe' => $max, 'z' => $z, 'zeitalter' => SW_GS_ZEITALTER[$z][0], 'welt' => SW_GS_ZEITALTER[$z][1],
        'slug' => SW_GS_ZEITALTER[$z][2], 'kapitel' => $kap, 'satz' => (string) ($k['satz'] ?? ''), 'naechstes' => $next,
        'akt' => (string) ($k['akt_label'] ?? ''), 'lore' => (string) ($k['lore'] ?? ''), 'neu' => (array) ($k['neu'] ?? [])];
}

/** Was gerade mit der Welt geschieht (Erweiterungswechsel aus features/erweiterung.php) – oder null. */
function sw_gs_ereignis(): ?array {
    if (!function_exists('sw_erw_plan') || !function_exists('sw_erw_info')) return null;
    $p = sw_erw_plan();
    $st = $p['status'] ?? '';
    if (!$p || !in_array($st, ['geplant', 'umstellung', 'fertig'], true)) return null;
    $i = sw_erw_info((string) $p['ziel']);
    $t = (int) $p['termin'];
    $link = home_url('/neuigkeiten/');
    if ($st === 'umstellung') {
        return ['art' => 'umstellung', 'titel' => 'Die Welt wird gerade umgestellt',
            'text' => 'Silberwacht wechselt in diesen Minuten ' . ($i['erw'] !== sw_gs_stand()['zeitalter'] ? 'nach ' . $i['erw'] . ' – „' . $i['titel'] . '“' : 'ins nächste Kapitel – „' . ($i['kapitel']['titel'] ?? $i['titel']) . '“')
                . '. Der Server ist kurz nicht erreichbar, danach geht es mit Höchststufe ' . (int) $i['stufe'] . ' weiter.'
                . (function_exists('sw_erw_neue_zeit') && sw_erw_neue_zeit($p) ? ' Startet euren Client danach einmal ganz neu.' : ''), 'link' => $link];
    }
    if ($st === 'geplant') {
        if (empty($p['erledigt']['news'])) return null;   // noch nicht angekündigt
        $text = $i['titel'] . ' ' . (function_exists('sw_erw_spanne') ? sw_erw_spanne($t) : '') . ' (' . (function_exists('sw_erw_datum') ? sw_erw_datum($t) : wp_date('j. F, G:i', $t)) . ').';
        $inv = !empty($p['invasion']) && time() >= $t - (int) ($p['invasion_tage'] ?? 0) * DAY_IN_SECONDS;
        if ($inv) $text .= ' Die Brennende Legion greift an: Dämonen fallen am Dunklen Portal und an den Grenzen der alten Welt ein.';
        if (function_exists('sw_erw_neue_zeit') && sw_erw_neue_zeit($p)) $text .= ' Nach dem Wechsel startet ihr den Client einmal ganz neu.';
        $bald = $i['erw'] !== sw_gs_stand()['zeitalter'] ? $i['erw'] : 'Neues Kapitel – ' . ($i['kapitel']['titel'] ?? $i['titel']);
        return ['art' => $inv ? 'invasion' : 'geplant', 'titel' => $inv ? 'Die Legion greift an' : 'Bald: ' . $bald, 'text' => $text, 'link' => $link];
    }
    if (time() < (int) ($p['nachher_bis'] ?? 0)) {
        return ['art' => 'offen', 'titel' => $i['portal'] ? 'Das Dunkle Portal ist offen' : $i['titel'],
            'text' => 'Seit ' . wp_date('j. F, G:i', (int) ($p['fertig'] ?? $t)) . ' Uhr: ' . $i['was']
                . (function_exists('sw_erw_neue_zeit') && sw_erw_neue_zeit($p) ? ' Wichtig: Den Silberwacht-Client einmal ganz neu starten (beenden, nicht nur ausloggen).' : ''), 'link' => $link];
    }
    return null;
}

/** Band „Kapitel der Geschichte“: Zeitleiste Classic → TBC → WotLK, Kapitel mit Satz, laufendes Ereignis. */
function sw_gs_band(bool $klein = false): string {
    $s = sw_gs_stand();
    $e = sw_gs_ereignis();
    $h = '<div class="sw-gs-box"><div class="sw-gs is-' . esc_attr($s['slug']) . ($klein ? ' is-klein' : '') . '"><ol class="sw-gs-zeit" aria-label="Zeitalter">';
    foreach (SW_GS_ZEITALTER as $n => [$name, $welt]) {
        $cls = $n < $s['z'] ? 'is-vorbei' : ($n === $s['z'] ? 'is-jetzt' : 'is-bald');
        $h .= '<li class="' . $cls . '"' . ($n === $s['z'] ? ' aria-current="step"' : '') . '><b>' . esc_html($name) . '</b><span>' . esc_html($welt) . '</span></li>';
    }
    $mehr = '';
    if (!$klein && ($s['lore'] !== '' || $s['neu'])) {
        $mehr = '<details class="sw-gs-lore"><summary>Die Geschichte dieses Kapitels</summary>'
            . ($s['lore'] !== '' ? '<p>' . esc_html($s['lore']) . '</p>' : '')
            . ($s['neu'] ? '<p class="sw-gs-neu-titel">Mit diesem Kapitel freigeschaltet:</p><ul>' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', $s['neu'])) . '</ul>' : '')
            . '</details>';
    }
    $h .= '</ol><div class="sw-gs-text"><p class="sw-gs-kicker">Kapitel der Geschichte' . ($s['akt'] !== '' ? ' · ' . esc_html($s['akt']) : '') . ' · Höchststufe ' . (int) $s['stufe'] . '</p>'
        . ($s['kapitel'] !== '' ? '<p class="sw-gs-kap">' . esc_html($s['kapitel']) . '</p>' : '')
        . ($s['satz'] !== '' ? '<p class="sw-gs-satz">' . esc_html($s['satz']) . '</p>' : '')
        . ($s['naechstes'] !== '' && !$e ? '<p class="sw-gs-next">Als Nächstes: ' . esc_html($s['naechstes']) . '</p>' : '')
        . $mehr . '</div>';
    if ($e) {
        $h .= '<div class="sw-gs-ereignis is-' . esc_attr($e['art']) . '"><b>' . esc_html($e['titel']) . '</b><span>' . esc_html($e['text']) . '</span>'
            . '<a class="sw-gs-mehr" href="' . esc_url($e['link']) . '">Zur Neuigkeit →</a></div>';
    }
    $h .= '</div></div>';
    // Dungeons, Gebiete, Schlachtfelder … → Almanach/Wissensdatenbank (features/wissen.php)
    return function_exists('sw_wdb_begriffe_verlinken') ? sw_wdb_begriffe_verlinken($h) : $h;
}

/** Farbwelt des Zeitalters für die ganze Website: body.sw-era-tbc / sw-era-wotlk (Farben in theme-sw/style.css).
 *  Classic (seit 20.11.2026): body.sw-zeitalter-classic – nur für das Kopfbild der Startseite. Bewusst nicht „sw-era-classic“,
 *  denn body[class*="sw-era-"] schaltet Schimmer und Zeitalter-Leuchten ein, die es in Classic nicht gibt. */
add_filter('body_class', function ($c) {
    if (function_exists('sw_gs_stand')) {
        $slug = function_exists('sw_zeitalter_slug') ? sw_zeitalter_slug() : sw_gs_stand()['slug']; // SW-253: ?sw_za= zur Vorschau
        $c[] = $slug === 'classic' ? 'sw-zeitalter-classic' : 'sw-era-' . $slug;
    }
    return $c;
});

/** Online-Charaktere nach Kontinent, Gebiet und Hauptstadt (nur Summen, Bots mitgezählt), 60 s gemerkt. */
function sw_wg_world(): array {
    $c = get_transient('sw_wg_world');
    if (is_array($c)) return $c;
    $w = ['n' => 0, 'maps' => [], 'inst' => 0, 'zones' => [], 'cities' => [], 'ts' => time()];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $rows = sw_lm_rows($db, "SELECT c.map, c.zone, COUNT(*) AS n FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE c.online = 1 AND a.username NOT REGEXP '^SPUK[0-9A-F]{10}$' GROUP BY c.map, c.zone");
        mysqli_close($db);
        $cityZone = defined('SW_RUHM_CITY_ZONES') ? array_flip(SW_RUHM_CITY_ZONES) : [];
        foreach ($rows as $r) {
            $map = (int) $r['map']; $zone = (int) $r['zone']; $k = (int) $r['n'];
            $w['n'] += $k;
            if (in_array($map, [0, 1, 530, 571], true)) $w['maps'][$map] = ($w['maps'][$map] ?? 0) + $k;
            else $w['inst'] += $k;
            if ($zone > 0) $w['zones'][$zone] = ($w['zones'][$zone] ?? 0) + $k;
            if (isset($cityZone[$zone])) $w['cities'][$cityZone[$zone]] = ($w['cities'][$cityZone[$zone]] ?? 0) + $k;
        }
        arsort($w['zones']);
        arsort($w['maps']);
    }
    set_transient('sw_wg_world', $w, 60);
    return $w;
}

/** Laufende und nächste Ereignisse wie auf /kalender/ (gleiche Quelle, gleicher Filter sw_kalender_termine), 5 min gemerkt. */
function sw_wg_events(): array {
    $c = get_transient('sw_wg_events');
    if (is_array($c)) return $c;
    $running = [];
    $next = [];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $rows = sw_lm_rows($db, "SELECT holiday, description, start, end_time, occurence, length, active FROM {$n['char']}.sw_livemap_gameevents
            WHERE holiday <> 0 AND upd >= UNIX_TIMESTAMP() - 600");
        mysqli_close($db);
        $hol = function_exists('sw_p_data') ? (sw_p_data()['holidays'] ?? []) : [];
        $now = time();
        $seen = [];
        foreach ($rows as $r) {
            $occ = (int) $r['occurence'] * 60; $len = (int) $r['length'] * 60; $start = (int) $r['start']; $end = (int) $r['end_time'];
            if ($occ <= 0 || $len <= 0 || $start <= 0 || !isset($hol[(string) $r['holiday']])) continue;
            if (function_exists('sw_kal_phase_ok') && !sw_kal_phase_ok((int) $r['holiday'])) continue;   // nur Termine der laufenden Erweiterung
            if (stripos((string) $r['description'], 'Building') !== false) continue;   // Aufbau des Dunkelmond-Jahrmarkts (gleiche Feiertags-ID) nicht doppelt
            $name = $hol[(string) $r['holiday']][0];
            $k = $now >= $start ? intdiv($now - $start, $occ) : -1;
            $cur = $k >= 0 ? $start + $k * $occ : null;
            if ($r['active'] && $cur !== null) $running[] = ['name' => $name, 'from' => $cur, 'to' => $cur + $len];
            $nx = $k >= 0 ? $start + ($k + 1) * $occ : $start;
            if ($end && $nx > $end) continue;
            if (isset($seen[$name . '|' . $nx])) continue;
            $seen[$name . '|' . $nx] = true;
            $next[] = ['name' => $name, 'from' => $nx, 'to' => $nx + $len];
        }
    }
    [$running, $next] = apply_filters('sw_kalender_termine', [$running, $next]);
    usort($running, fn($a, $b) => $a['to'] <=> $b['to']);
    usort($next, fn($a, $b) => $a['from'] <=> $b['from']);
    $c = ['running' => array_slice($running, 0, 3), 'next' => array_slice(array_values(array_filter($next, fn($e) => $e['from'] > time())), 0, 6)];
    set_transient('sw_wg_events', $c, 5 * MINUTE_IN_SECONDS);
    return $c;
}

/** Wertung des Fraktionskriegs mit allem, was das Band braucht; 2 min gemerkt. */
function sw_wg_fk_data(): ?array {
    if (!function_exists('sw_fk_score') || !function_exists('sw_fk_week')) return null;
    $c = get_transient('sw_wg_fk');
    if (is_array($c)) return $c;
    if (function_exists('sw_fk_install')) sw_fk_install();
    $now = time();
    $week = sw_fk_week($now);
    $prev = sw_fk_week($week - 3 * DAY_IN_SECONDS);
    $sieges = [];
    $running = [];
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $sieges = sw_lm_rows($db, "SELECT city, outcome, started, ended, max_attackers, max_defenders, max_attacker_bots, max_defender_bots FROM {$n['char']}.sw_livemap_siege_history
            ORDER BY ended DESC LIMIT 60");
        foreach (sw_lm_rows($db, "SELECT city FROM {$n['char']}.sw_livemap_events WHERE type = 'siege' AND upd >= UNIX_TIMESTAMP() - 30") as $e) $running[] = (int) $e['city'];
        mysqli_close($db);
    }
    $s = sw_fk_score($week, $sieges);
    global $wpdb;
    $first = function_exists('sw_fk_table') ? (int) $wpdb->get_var('SELECT MIN(woche) FROM ' . sw_fk_table()) : 0;
    $p = ($first && $prev >= $first) ? sw_fk_score($prev, $sieges) : null;
    $m = function_exists('sw_fk_moral_get') ? sw_fk_moral_get() : ['v' => []];
    $c = ['week' => $week, 'end' => $week + 7 * DAY_IN_SECONDS, 'a' => $s['a'], 'h' => $s['h'], 'sum' => $s['sum'],
        'prev' => $p ? $p['sum'] : null, 'moral' => $m['v'] ?? [], 'running' => $running, 'last' => array_slice($sieges, 0, 3), 'total' => count($sieges)];
    set_transient('sw_wg_fk', $c, 2 * MINUTE_IN_SECONDS);
    return $c;
}

/** Neueste Beiträge: Kurier (Tageszeitung ohne Build), Build und Neuigkeiten der Serverleitung. */
function sw_wg_posts(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $cat = get_category_by_slug(defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung');
    $cid = $cat ? (int) $cat->term_id : 0;
    $memo = ['kurier' => null, 'build' => null, 'news' => []];
    if ($cid) {
        $memo['kurier'] = get_posts(['post_type' => 'post', 'numberposts' => 1, 'category' => $cid,
            'meta_query' => [['key' => 'sw_build', 'compare' => 'NOT EXISTS']]])[0] ?? null;
        $memo['build'] = get_posts(['post_type' => 'post', 'numberposts' => 1, 'category' => $cid, 'meta_key' => 'sw_build', 'meta_value' => '1'])[0] ?? null;
    }
    $memo['news'] = get_posts(['post_type' => 'post', 'numberposts' => 3, 'category__not_in' => $cid ? [$cid] : []]);
    return $memo;
}

/** Schlagzeile/Unterzeile einer Ausgabe (aus sw_zeitung_texte), sonst Titel/Auszug. */
function sw_wg_issue_text(WP_Post $p): array {
    $t = json_decode((string) get_post_meta($p->ID, 'sw_zeitung_texte', true), true);
    $head = is_array($t) && !empty($t['schlagzeile']) ? (string) $t['schlagzeile'] : get_the_title($p);
    $head = trim((string) preg_replace('/^(Der Azeroth-Build|Build|Azeroth-Kurier( am Sonntag)?)\s*:\s*/u', '', html_entity_decode($head, ENT_QUOTES)));
    $sub = is_array($t) && !empty($t['unterzeile']) ? (string) $t['unterzeile'] : wp_trim_words(wp_strip_all_tags(strip_shortcodes($p->post_content)), 24, ' …');
    return [$head, $sub];
}

// ================================================================ Öffentliche Widgets
function sw_wg_w_server(): array {
    if (!function_exists('sw_ss_live')) return [];
    $live = sw_ss_live();
    $r = $live[1] ?? (reset($live) ?: null);
    if (!$r) return [];
    $up = !empty($r['up']);
    $on = $r['online'] ?? null;
    $pts = [];
    if (function_exists('sw_ss_table')) {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare('SELECT FLOOR(ts / 1800) * 1800 AS t, AVG(bots_online) AS b FROM ' . sw_ss_table()
            . ' WHERE realm = %d AND ts >= %d AND up = 1 GROUP BY t ORDER BY t', (int) $r['id'], time() - DAY_IN_SECONDS), ARRAY_A) as $p) {
            $pts[] = [(int) $p['t'], (float) $p['b']];
        }
    }
    $lauf = $up && $r['start'] ? (function_exists('sw_ss_dur') ? sw_ss_dur(time() - (int) $r['start']) : human_time_diff((int) $r['start'])) : '';
    $h = '<div class="sw-wg-kpis">';
    if ($on) {
        $h .= '<p><strong>' . esc_html(number_format_i18n((int) $on['spieler'])) . '</strong><span>Spieler</span></p>'
            . '<p><strong>' . esc_html(number_format_i18n((int) $on['bots'])) . '</strong><span>Bots unterwegs</span></p>';
    }
    if ($lauf !== '') $h .= '<p><strong>' . esc_html($lauf) . '</strong><span>ohne Neustart</span></p>';
    $h .= '</div>';
    if ($on && ((int) ($on['allianz'] ?? 0) + (int) ($on['horde'] ?? 0)) > 0) {
        $a = (int) $on['allianz']; $ho = (int) $on['horde'];
        $pct = round(100 * $a / ($a + $ho));
        $h .= '<div class="sw-wg-split"><span class="is-a">Allianz ' . esc_html(number_format_i18n($a)) . '</span>'
            . '<span class="sw-wg-bar" role="img" aria-label="Allianz ' . $pct . ' Prozent der Online-Charaktere"><i style="width:' . $pct . '%"></i></span>'
            . '<span class="is-h">' . esc_html(number_format_i18n($ho)) . ' Horde</span></div>';
    }
    if ($pts) $h .= sw_wg_spark($pts, '#E2B04A', 'Bots online in den letzten 24 Stunden') . '<p class="sw-wg-cap">Bots online, letzte 24 Stunden</p>';
    return ['html' => $h, 'badge' => '<span class="sw-wg-state ' . ($up ? 'is-on' : 'is-off') . '"><i></i>' . ($up ? 'online' : 'offline') . '</span>',
        'more' => [['Verlauf & Neustarts', home_url('/serverstatus/')]]];
}

/** Fraktionskrieg als Band: Wappen, Punkte, Seil, Aufschlüsselung, Stadtmoral, Vorwoche, letzte Belagerungen. */
function sw_wg_w_fk(): array {
    $d = sw_wg_fk_data();
    if (!$d) return [];
    $a = (int) $d['sum']['a']; $hp = (int) $d['sum']['h'];
    $pct = ($a + $hp) > 0 ? round(100 * $a / ($a + $hp), 1) : 50;
    $lead = $a === $hp ? 'Gleichstand – noch ist alles offen.'
        : (($a > $hp ? 'Die Allianz' : 'Die Horde') . ' führt mit ' . number_format_i18n(abs($a - $hp)) . ' Punkten.');
    $cities = defined('SW_EV_CITIES') ? SW_EV_CITIES : [];
    $ally = fn(int $c) => function_exists('sw_fk_city_alliance') ? sw_fk_city_alliance($c) : $c < 4;
    $h = '<div class="sw-fk2-top">'
        . '<div class="sw-fk2-side is-a"><img src="' . esc_url(sw_wg_icon_url('inv_bannerpvp_02')) . '" alt="Banner der Allianz" width="64" height="64" loading="lazy">'
        . '<p><span>Allianz</span><strong>' . esc_html(number_format_i18n($a)) . '</strong></p></div>'
        . '<div class="sw-fk2-mid"><div class="sw-fk2-rope" role="img" aria-label="Allianz ' . $pct . ' Prozent, Horde ' . (100 - $pct) . ' Prozent">'
        . '<i style="width:' . $pct . '%"></i><b style="left:' . $pct . '%"></b></div>'
        . '<p class="sw-fk2-lead">' . esc_html($lead) . '</p>'
        . '<p class="sw-fk2-when">Abrechnung in ' . esc_html(human_time_diff(time(), (int) $d['end'])) . ' · Sonntag, Mitternacht</p></div>'
        . '<div class="sw-fk2-side is-h"><p><span>Horde</span><strong>' . esc_html(number_format_i18n($hp)) . '</strong></p>'
        . '<img src="' . esc_url(sw_wg_icon_url('inv_bannerpvp_01')) . '" alt="Banner der Horde" width="64" height="64" loading="lazy"></div></div>';

    // Aufschlüsselung: je Art ein gespiegelter Balken (Punkte Allianz | Horde)
    $icons = ['gehalten' => 'inv_shield_06', 'erobert' => 'inv_sword_27', 'boss' => 'inv_misc_head_dragon_01', 'erfolg' => 'achievement_general',
        'ehre' => 'achievement_bg_killxenemies_generalsroom', 'handel' => 'inv_misc_coin_17'];
    $rows = '';
    $max = 1;
    foreach (array_keys(defined('SW_FK_ARTEN') ? SW_FK_ARTEN : []) as $art) {
        $max = max($max, ($d['a'][$art] ?? 0) * (SW_FK_PUNKTE[$art] ?? 0), ($d['h'][$art] ?? 0) * (SW_FK_PUNKTE[$art] ?? 0));
    }
    foreach ((function_exists('sw_fk_arten') ? sw_fk_arten() : []) as $art => $label) {
        $pa = (int) ($d['a'][$art] ?? 0) * (int) (SW_FK_PUNKTE[$art] ?? 0);
        $ph = (int) ($d['h'][$art] ?? 0) * (int) (SW_FK_PUNKTE[$art] ?? 0);
        if ($art === 'handel') $label = 'Börsengewinne der Wölfe';
        $rows .= '<li><img src="' . esc_url(sw_wg_icon_url($icons[$art] ?? 'inv_misc_note_06', 'medium')) . '" alt="" width="22" height="22" loading="lazy">'
            . '<span class="sw-fk2-art" title="' . esc_attr((int) SW_FK_PUNKTE[$art] . ' Punkte je Ereignis') . '">' . esc_html($label) . '</span>'
            . '<span class="sw-fk2-n is-a">' . esc_html(number_format_i18n($pa)) . '</span>'
            . '<span class="sw-fk2-bars"><i class="is-a" style="width:' . round(50 * $pa / $max, 1) . '%"></i><i class="is-h" style="width:' . round(50 * $ph / $max, 1) . '%"></i></span>'
            . '<span class="sw-fk2-n is-h">' . esc_html(number_format_i18n($ph)) . '</span></li>';
    }
    $h .= '<div class="sw-fk2-cols"><section><h4>Woher die Punkte kommen</h4><ul class="sw-fk2-arten">' . $rows . '</ul>'
        . (isset($d['h']['handel']) ? '<p class="sw-wg-cap">Börse: Haus Rothschild punktet für die Horde, Haus Preismauerer für die Allianz (je 10 Gold Gewinn 1 Punkt).</p>' : '')
        . '</section>';

    // Stadtmoral
    $mor = '';
    foreach ($cities as $id => $name) {
        $v = (int) round($d['moral'][$id] ?? 70);
        $word = $v >= 85 ? 'Feierlaune' : ($v >= 65 ? 'zuversichtlich' : ($v >= 45 ? 'besorgt' : ($v >= 25 ? 'verängstigt' : 'verzweifelt')));
        $mor .= '<li class="' . ($ally((int) $id) ? 'is-a' : 'is-h') . (in_array((int) $id, $d['running'], true) ? ' is-siege' : '') . '">'
            . '<span class="sw-fk2-city">' . esc_html($name) . (in_array((int) $id, $d['running'], true) ? ' <b>belagert!</b>' : '') . '</span>'
            . '<span class="sw-fk2-meter" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $v . '" aria-label="Moral ' . esc_attr($name) . ': ' . esc_attr($word) . '"><i style="width:' . $v . '%"></i></span>'
            . '<span class="sw-fk2-v" title="' . esc_attr($word) . '">' . $v . '</span></li>';
    }
    $bel = (!function_exists('sw_system_an') || sw_system_an('belagerung'));   // SW-2
    if ($mor !== '' && $bel) $h .= '<section><h4>Stadtmoral</h4><ul class="sw-fk2-moral">' . $mor . '</ul></section>';

    // Vorwoche und letzte Belagerungen
    $side = '';
    if ($d['prev']) {
        $va = (int) $d['prev']['a']; $vh = (int) $d['prev']['h'];
        $side .= '<p class="sw-fk2-prev"><span>Vorwoche</span> ' . ($va === $vh ? 'Unentschieden' : '<b class="' . ($va > $vh ? 'is-a">Allianz' : 'is-h">Horde') . '</b> gewann')
            . ' · ' . esc_html(number_format_i18n($va)) . ' zu ' . esc_html(number_format_i18n($vh)) . '</p>';
    }
    $li = '';
    foreach ($d['last'] as $s) {
        $name = $cities[(int) $s['city']] ?? '';
        if ($name === '') continue;
        $held = $s['outcome'] !== 'gefallen';
        $li .= '<li><span class="sw-fk2-tag ' . ($held ? 'is-held' : 'is-lost') . '">' . ($held ? 'gehalten' : 'gefallen') . '</span> '
            . '<strong>' . esc_html($name) . '</strong> <span class="sw-wg-muted">' . esc_html(sw_wg_ago((int) $s['ended'])) . ' · '
            . esc_html(function_exists('sw_z_belagerung_staerke') ? sw_z_belagerung_staerke($s) : 'bis zu ' . (int) $s['max_attackers'] . ' gegen ' . (int) $s['max_defenders']) . '</span></li>';
    }
    if ($li !== '') $side .= '<h4>Letzte Belagerungen</h4><ul class="sw-fk2-last">' . $li . '</ul>';
    elseif ($d['running'] === [] && $bel) $side .= '<p class="sw-wg-muted">Noch keine Belagerung – die Städte sind ruhig.</p>';
    if ($side !== '') $h .= '<section>' . $side . '</section>';
    $h .= '</div>';
    return ['html' => $h, 'class' => 'sw-fk2', 'badge' => 'Woche ab ' . esc_html(wp_date('j. F', (int) $d['week'])),
        'more' => [[$bel ? 'Punkte & Stadtmoral' : 'Punkte der Woche', home_url('/fraktionskrieg/')], ...(function_exists('sw_sw_nav_visible') && sw_sw_nav_visible('/stadtwache/') ? [['Stadtwache', home_url('/stadtwache/')]] : [])]];
}

function sw_wg_ware_link(array $w): string {
    $u = function_exists('sw_bo_url') ? sw_bo_url($w['id'], $w['name']) : home_url('/boerse/');
    return '<a class="q' . (int) $w['q'] . '" href="' . esc_url($u) . '">' . esc_html($w['name']) . '</a>';
}

function sw_wg_w_boerse(): array {
    $d = function_exists('sw_bo_kennzahlen') ? sw_bo_kennzahlen() : [];
    if (!isset($d['idx'])) return ['html' => '<p class="sw-wg-muted">Noch keine Preise – sobald im Auktionshaus gehandelt wird, steht hier der Gold-Index.</p>'];
    $h = '<div class="sw-wg-quote"><p><span>Gold-Index</span><strong>' . esc_html(number_format_i18n($d['idx'], 1)) . '</strong></p>'
        . ($d['chg'] !== null ? sw_wg_pct($d['chg']) . '<small>in 24 Std</small>' : '') . '</div>'
        . sw_wg_spark($d['spark'] ?? [], ($d['chg'] ?? 0) < 0 ? '#e0645a' : '#5fbf6a', 'Gold-Index der letzten 24 Stunden');
    $h .= '<ul class="sw-wg-movers">';
    if (!empty($d['top'])) $h .= '<li><span>Gewinner</span>' . sw_wg_ware_link($d['top']) . sw_wg_pct($d['top']['chg'], 0) . '</li>';
    if (!empty($d['flop'])) $h .= '<li><span>Verlierer</span>' . sw_wg_ware_link($d['flop']) . sw_wg_pct($d['flop']['chg'], 0) . '</li>';
    $h .= '</ul>';
    $r = $d['haeuser']['Rothschild'] ?? null; $p = $d['haeuser']['Preismauerer'] ?? null;
    if ($r || $p) {
        $rg = $r['gold'] ?? 0; $pg = $p['gold'] ?? 0;
        $share = ($rg + $pg) > 0 ? round(100 * $rg / ($rg + $pg), 1) : 50;
        $h .= '<a class="sw-wg-houses" href="' . esc_url(home_url('/boerse/haeuser/')) . '"><span class="sw-wg-houses-lbl">Wölfe der Beutebucht</span>'
            . '<span class="sw-wg-houses-row"><b class="is-r">Rothschild ' . esc_html(sw_wg_gold($rg)) . '</b>'
            . '<b class="is-p">' . esc_html(sw_wg_gold($pg)) . ' Preismauerer</b></span>'
            . '<span class="sw-wg-houses-bar" role="img" aria-label="Familienvermögen: Rothschild ' . $share . ' Prozent"><i style="width:' . $share . '%"></i></span></a>';
    }
    return ['html' => $h, 'badge' => esc_html(number_format_i18n($d['waren'])) . ' Waren', 'more' => [['Kurse & Marktübersicht', home_url('/boerse/')]]];
}

function sw_wg_w_neu(): array {
    if (!defined('SW_WS_LOG')) return [];
    $h = '<ol class="sw-wg-neu">';
    $i = 0;
    foreach ((function_exists('sw_ws_log') ? sw_ws_log() : SW_WS_LOG) as $list) {   // SW-2: gefiltert
        foreach ($list as [$t, $x, $l]) {
            $first = preg_split('/(?<=[.!?])\s+/u', trim((string) $x), 2)[0] ?? '';
            $title = esc_html($t);
            if ($l !== '') $title = '<a href="' . esc_url(home_url($l)) . '">' . $title . '</a>';
            $h .= '<li><strong>' . $title . '</strong><p>' . esc_html(sw_wg_cut($first, 110)) . '</p></li>';
            if (++$i >= 3) break 2;
        }
    }
    if (!$i) return [];
    return ['html' => $h . '</ol>', 'more' => [['Alle Änderungen & Pläne', home_url('/werkstatt/')]]];
}

function sw_wg_w_events(): array {
    $e = sw_wg_events();
    if (!$e['running'] && !$e['next']) return [];
    $h = '<ul class="sw-wg-events">';
    foreach ($e['running'] as $x) {
        $name = !empty($x['link']) ? '<a href="' . esc_url($x['link']) . '">' . esc_html($x['name']) . '</a>' : esc_html($x['name']);
        $h .= '<li class="is-live"><span class="sw-wg-when"><b>läuft</b> bis ' . esc_html(wp_date('j. M', (int) $x['to'])) . '</span><strong>' . $name . '</strong></li>';
    }
    foreach (array_slice($e['next'], 0, max(1, 4 - count($e['running']))) as $x) {
        $name = !empty($x['link']) ? '<a href="' . esc_url($x['link']) . '">' . esc_html($x['name']) . '</a>' : esc_html($x['name']);
        $h .= '<li><span class="sw-wg-when">' . esc_html(wp_date('D, j. M', (int) $x['from'])) . '</span><strong>' . $name . '</strong>'
            . '<small>in ' . esc_html(human_time_diff(time(), (int) $x['from'])) . '</small></li>';
    }
    return ['html' => $h . '</ul>', 'more' => [['Zum Kalender', home_url('/kalender/')]]];
}

function sw_wg_w_botd(): array {
    if (!function_exists('sw_sb_botd_view')) return [];
    $v = sw_sb_botd_view();
    if (!$v) return ['html' => '<p class="sw-wg-muted">Noch kein Bot des Tages – sobald Steckbriefe da sind, wird hier einer vorgestellt.</p>'];
    $he = (int) $v['gender'] === 1;
    $img = function_exists('sw_sb_img') ? sw_sb_img((int) $v['image_id'], 'medium_large', 'sw-wg-botd-img') : '';
    $h = '<div class="sw-wg-botd' . ($img === '' ? ' no-img' : '') . '">'
        . ($img !== '' ? '<a class="sw-wg-botd-fig" href="' . esc_url(sw_sb_url($v['name'])) . '" tabindex="-1" aria-hidden="true">' . $img . '<span>' . esc_html(function_exists('sw_sb_bild_label') ? sw_sb_bild_label((int) $v['image_id']) : 'Porträt') . '</span></a>' : '')
        . '<div class="sw-wg-botd-txt"><p class="sw-wg-kicker">Bot des Tages · ' . esc_html(date_i18n('j. F', strtotime((string) $v['date']))) . '</p>'
        . '<h3 class="sw-wg-botd-name"><a href="' . esc_url(sw_sb_url($v['name'])) . '">' . sw_sb_name_span($v) . '</a></h3>'
        . '<p class="sw-wg-muted">' . esc_html(sw_sb_meta_line($v)) . ' · ' . esc_html(sw_sb_faction((int) $v['race']))
        . (!empty($v['guild']) ? ' · &lt;' . esc_html($v['guild']) . '&gt;' : '') . '</p>'
        . (!empty($v['personality']) ? '<p class="sw-wg-tag">' . esc_html(sw_sb_pers_label((string) $v['personality'])) . '</p>' : '')
        . '<p class="sw-wg-botd-story">' . esc_html(wp_trim_words((string) $v['story'], 55, ' …')) . '</p>'
        . '<p class="sw-wg-more"><a href="' . esc_url(sw_sb_url($v['name'])) . '">' . ($he ? 'Ihr' : 'Sein') . ' Steckbrief <span aria-hidden="true">→</span></a>'
        . '<a href="' . esc_url(sw_sb_url()) . '">Alle Steckbriefe <span aria-hidden="true">→</span></a></p></div></div>';
    return ['html' => $h, 'bare' => true];
}

/** Karten „Diese Woche“ (sw_sw_home_cards() in sw-features.php) nach ihrer Seite. */
function sw_wg_week_card(string $path): array {
    static $cards = null;
    if ($cards === null) {
        $cards = [];
        foreach (function_exists('sw_sw_home_cards') ? sw_sw_home_cards() : [] as $c) {
            $cards[trim((string) parse_url((string) $c['url'], PHP_URL_PATH), '/')] = $c;
        }
    }
    $c = $cards[$path] ?? null;
    if (!$c) return [];
    $h = '<div class="sw-wg-wk"><img src="' . esc_url($c['icon']) . '" alt="" width="44" height="44" loading="lazy"><div><p class="sw-wg-kicker">' . esc_html($c['kicker']) . '</p>'
        . '<h3><a href="' . esc_url($c['url']) . '">' . esc_html($c['title']) . '</a></h3></div></div>'
        . '<div class="sw-wg-wk-body">' . $c['body'] . '</div>' . ($c['foot'] !== '' ? '<p class="sw-wg-cap">' . $c['foot'] . '</p>' : '');
    return ['html' => $h, 'bare' => true, 'more' => [[$c['cta'], $c['url']]]];
}

function sw_wg_w_news(): array {
    $p = sw_wg_posts();
    $items = [];
    if ($p['kurier']) $items[] = ['Azeroth-Kurier', 'is-kurier', $p['kurier']];
    if ($p['build']) $items[] = ['Der Azeroth-Build', 'is-build', $p['build']];
    foreach ($p['news'] as $n) $items[] = ['Neuigkeiten', 'is-news', $n];
    if (!$items) return [];
    $h = '<div class="sw-wg-news">';
    foreach (array_slice($items, 0, 4) as $i => [$rubrik, $cls, $post]) {
        $issue = $cls !== 'is-news';
        [$head, $sub] = $issue ? sw_wg_issue_text($post) : [get_the_title($post), wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), $i === 0 ? 40 : 18, ' …')];
        $img = get_the_post_thumbnail_url($post, $i === 0 ? 'medium_large' : 'medium');
        $h .= '<a class="sw-wg-post ' . $cls . ($i === 0 ? ' is-lead' : '') . ($img ? '' : ' no-img') . '" href="' . esc_url(get_permalink($post)) . '">'
            . ($img ? '<span class="sw-wg-post-img"><img src="' . esc_url($img) . '" alt="" loading="lazy"></span>' : '')
            . '<span class="sw-wg-post-txt"><span class="sw-wg-rubrik">' . esc_html($rubrik) . ' · ' . esc_html(get_the_date('j. F', $post)) . '</span>'
            . '<strong>' . esc_html($head) . '</strong><span class="sw-wg-post-sub">' . esc_html($sub) . '</span></span></a>';
    }
    return ['html' => $h . '</div>', 'more' => [['Zur Zeitung', home_url('/zeitung/')], ['Der Azeroth-Build', home_url('/build/')], ['Alle Neuigkeiten', home_url('/neuigkeiten/')]]];
}

function sw_wg_w_kurier(): array {
    $p = sw_wg_posts();
    if (!$p['kurier'] && !$p['build']) return ['html' => '<p class="sw-wg-muted">Noch keine Ausgabe erschienen.</p>'];
    $h = '';
    foreach ([['Azeroth-Kurier', $p['kurier']], ['Der Azeroth-Build', $p['build']]] as $i => [$rubrik, $post]) {
        if (!$post) continue;
        [$head, $sub] = sw_wg_issue_text($post);
        $img = $i === 0 ? get_the_post_thumbnail_url($post, 'medium_large') : '';
        $h .= '<a class="sw-wg-post is-' . ($i === 0 ? 'kurier' : 'build') . ' is-compact' . ($img ? '' : ' no-img') . '" href="' . esc_url(get_permalink($post)) . '">'
            . ($img ? '<span class="sw-wg-post-img"><img src="' . esc_url($img) . '" alt="" loading="lazy"></span>' : '')
            . '<span class="sw-wg-post-txt"><span class="sw-wg-rubrik">' . esc_html($rubrik) . ' · ' . esc_html(get_the_date('j. F', $post)) . '</span>'
            . '<strong>' . esc_html($head) . '</strong>' . ($i === 0 ? '<span class="sw-wg-post-sub">' . esc_html(sw_wg_cut($sub, 140)) . '</span>' : '') . '</span></a>';
    }
    return ['html' => '<div class="sw-wg-kurier">' . $h . '</div>', 'more' => [['Alle Ausgaben', home_url('/zeitung/')]]];
}

function sw_wg_w_karte(): array {
    if (!function_exists('sw_karte_src')) return [];
    $w = sw_wg_world();
    $names = [0 => 'Östliche Königreiche', 1 => 'Kalimdor', 530 => 'Scherbenwelt', 571 => 'Nordend'];
    $tabs = '';
    // Ab TBC gehört die Scherbenwelt dazu (oft das belebteste Gebiet), ab WotLK Nordend
    $cap = (int) (sw_wg_phase()['max'] ?? 0);
    $karten = array_merge([0, 1], $cap > 60 ? [530] : [], $cap > 70 ? [571] : []);
    foreach ($karten as $m) {
        $tabs .= '<button type="button" class="sw-wg-tab" data-map="' . $m . '" aria-pressed="' . ($m === 0 ? 'true' : 'false') . '">'
            . esc_html($names[$m]) . ' <b>' . esc_html(number_format_i18n((int) ($w['maps'][$m] ?? 0))) . '</b></button>';
    }
    $stats = '<p class="sw-wg-big"><strong>' . esc_html(number_format_i18n((int) $w['n'])) . '</strong> Spieler und Bots gerade unterwegs</p>';
    $extra = [];
    foreach (array_diff([530, 571], $karten) as $m) if (!empty($w['maps'][$m])) $extra[] = esc_html($names[$m]) . ' ' . number_format_i18n((int) $w['maps'][$m]);
    if ($w['inst']) $extra[] = 'in Dungeons &amp; Schlachtfeldern ' . number_format_i18n((int) $w['inst']);
    if ($extra) $stats .= '<p class="sw-wg-muted">' . implode(' · ', $extra) . '</p>';
    $zl = '';
    $i = 0;
    $cityZones = defined('SW_RUHM_CITY_ZONES') ? array_flip(SW_RUHM_CITY_ZONES) : [];
    foreach ($w['zones'] as $z => $k) {
        if (isset($cityZones[$z])) continue;
        $name = function_exists('sw_p_area') ? sw_p_area((int) $z) : '';
        if ($name === '') continue;
        $zl .= '<li><span>' . esc_html($name) . '</span><b>' . esc_html(number_format_i18n((int) $k)) . '</b></li>';
        if (++$i >= 5) break;
    }
    if ($zl !== '') $stats .= '<h4>Belebteste Gebiete</h4><ul class="sw-wg-zones">' . $zl . '</ul>';
    $cl = '';
    foreach ((defined('SW_EV_CITIES') ? SW_EV_CITIES : []) as $id => $name) {
        $k = (int) ($w['cities'][$id] ?? 0);
        $cl .= '<li class="' . (in_array((int) $id, defined('SW_EV_ALLIANCE') ? SW_EV_ALLIANCE : [0, 1, 2, 3], true) ? 'is-a' : 'is-h') . '"><span>' . esc_html($name) . '</span><b>' . esc_html(number_format_i18n($k)) . '</b></li>';
    }
    if ($cl !== '') $stats .= '<h4>In den Hauptstädten</h4><ul class="sw-wg-zones is-cities">' . $cl . '</ul>';
    $src = sw_karte_src(['embed' => '1', 'map' => '0', 'open' => home_url('/karte/')]);
    $h = '<div class="sw-wg-map"><div class="sw-wg-map-stats">' . $stats . '</div>'
        . '<div class="sw-wg-map-view"><div class="sw-wg-tabs" role="group" aria-label="Kontinent">' . $tabs . '</div>'
        . '<iframe class="sw-wg-map-frame" src="' . esc_url($src) . '" title="Live-Karte – Klick öffnet die große Weltkarte" loading="lazy"></iframe></div></div>';
    return ['html' => $h, 'badge' => '<span class="sw-wg-state is-on"><i></i>live</span>'];
}

// Shortcodes der Startseite (features/startlage.php) – ist die Funktion aus, bleibt die Stelle leer statt „[sw_home_news]“
add_action('init', function () {
    foreach (['sw_home_erwartet', 'sw_home_news', 'sw_dashboard'] as $sc) if (!shortcode_exists($sc)) add_shortcode($sc, '__return_empty_string');
}, 99);

// ---------------------------------------------------------------- Registrieren
sw_wg_register('botd', ['title' => 'Bot des Tages', 'render' => 'sw_wg_w_botd', 'feature' => 'steckbriefe', 'size' => 8, 'sizes' => [8, 12],
    'url' => '/steckbriefe/', 'icon' => 'achievement_character_human_female', 'desc' => 'Jeden Tag ein Bot im Rampenlicht – mit Porträt und Lebensgeschichte.', 'cache' => 300]);
sw_wg_register('server', ['title' => 'Serverstatus', 'render' => 'sw_wg_w_server', 'feature' => 'serverstatus', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/serverstatus/', 'icon' => 'spell_nature_lightning', 'desc' => 'Online, Spieler und Bots, Verlauf der letzten 24 Stunden.', 'cache' => 120]);
sw_wg_register('fraktionskrieg', ['title' => 'Fraktionskrieg', 'render' => 'sw_wg_w_fk', 'feature' => 'fraktionskrieg', 'size' => 12, 'sizes' => [8, 12],
    'url' => '/fraktionskrieg/', 'icon' => 'inv_bannerpvp_01', 'desc' => 'Allianz gegen Horde: Punkte der Woche, Stadtmoral und letzte Belagerungen.', 'cache' => 120]);
sw_wg_register('boerse', ['title' => 'Börse von Azeroth', 'render' => 'sw_wg_w_boerse', 'feature' => 'boerse', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/boerse/', 'icon' => 'inv_misc_coin_17', 'desc' => 'Gold-Index, Gewinner und Verlierer, die Wölfe der Beutebucht.', 'cache' => 120]);
sw_wg_register('ereignisse', ['title' => 'Demnächst', 'render' => 'sw_wg_w_events', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/kalender/', 'icon' => 'spell_holy_borrowedtime', 'desc' => 'Laufende und nächste Feste und Turniere.', 'cache' => 300]);
sw_wg_register('neu', ['title' => 'Zuletzt neu', 'render' => 'sw_wg_w_neu', 'feature' => 'werkstatt', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/werkstatt/', 'icon' => 'trade_engineering', 'desc' => 'Die drei neuesten Änderungen am Server.', 'cache' => 600]);
sw_wg_register('kurier', ['title' => 'Neueste Ausgabe', 'render' => 'sw_wg_w_kurier', 'size' => 4, 'sizes' => [4, 8],
    'url' => '/zeitung/', 'icon' => 'inv_scroll_03', 'desc' => 'Schlagzeilen aus Azeroth-Kurier und Azeroth-Build.', 'cache' => 300]);
sw_wg_register('neuigkeiten', ['title' => 'Neuigkeiten & Zeitung', 'render' => 'sw_wg_w_news', 'size' => 12, 'sizes' => [8, 12],
    'url' => '/neuigkeiten/', 'icon' => 'inv_letter_15', 'desc' => 'Kurier, Build und Mitteilungen der Serverleitung.', 'cache' => 300]);
sw_wg_register('karte', ['title' => 'Wer ist wo?', 'render' => 'sw_wg_w_karte', 'size' => 12, 'sizes' => [8, 12],
    'url' => '/karte/', 'icon' => 'inv_misc_map02', 'desc' => 'Live-Karte mit Zahlen je Kontinent, Gebiet und Hauptstadt.', 'cache' => 60]);
foreach ([
    'wochenaufgaben' => ['Wochenaufgaben', 'wochenaufgaben', 'achievement_quests_completed_06', 'Die Aufgaben dieser Woche und ihr Ruhm.'],
    'kopfgeld' => ['Gesucht', 'kopfgeld', 'inv_misc_bone_humanskull_01', 'Der gefährlichste Erzfeind mit Kopfgeld.'],
    'raetsel' => ['Rätsel der Woche', 'raetsel', 'inv_misc_book_09', 'Lore-Quiz mit Ruhm für richtige Antworten.'],
    'festaktion' => ['Fest-Aktion', 'festaktionen', 'inv_misc_gift_02', 'Mitmachen, solange ein Fest läuft.'],
    'umfragen' => ['Umfrage', 'umfragen', 'inv_misc_note_02', 'Die laufende Abstimmung.'],
] as $wid => [$wt, $feat, $ico, $desc]) {
    sw_wg_register('woche-' . $wid, ['title' => $wt, 'render' => fn() => sw_wg_week_card($wid), 'feature' => $feat, 'page' => $wid,
        'size' => 4, 'sizes' => [4, 8], 'url' => '/' . $wid . '/', 'icon' => $ico, 'desc' => $desc, 'group' => 'mit', 'cache' => 300]);
}
unset($wid, $wt, $feat, $ico, $desc);
