<?php
/*
 * Funktion „suche“ – Suche über alles.
 *  - Nav-Leiste: [sw_navsuche] in theme-sw/parts/header.html. Feld mit Sofort-Vorschlägen (REST modus=schnell), Tastatur ↑ ↓ Enter Esc,
 *    „/“ oder Strg+K springt ins Feld; auf schmalen Bildschirmen ein Lupen-Knopf, der eine Suchzeile unter der Kopfzeile öffnet.
 *  - Seite /suche/ ([sw_suche]): Ergebnisse nach Bereichen, Reiter je Bereich (Einzelbereich mit Blättern), erweiterte Suche mit Filtern
 *    (Bereiche, Stufe, Gegenstandsqualität, Klasse, Fraktion, Zeitraum, Volltext, nur Auktionshaus, Sortierung) und „Meintest du …“.
 *  - REST sw/v1/suche?q=…&b[]=…&lv_von=…&modus=schnell – dieselben Parameter wie das Formular, ohne Skript geht alles per GET.
 * Bereiche: Website-Seiten, Wissensdatenbank-Artikel, Quests, Gegenstände (→ Wissensdatenbank, Börse, Auktionshaus), Gegner & NPCs,
 * Gebiete & Instanzen, Börse (gehandelte Waren mit Kurs + Wölfe der Beutebucht), Charaktere und Gilden (nur Bots), Azeroth-Kurier,
 * Neuigkeiten, Chronik der Bots.
 * Datenschutz: Charaktere/Gilden/Chronik/Wölfe nur Bots; Chronik-Text wird nicht durchsucht, wenn der Begriff ein Spielername ist.
 * Suchsyntax: mehrere Wörter = alle müssen vorkommen, "genaue Wortfolge" in Anführungszeichen, #12345 = ID (Gegenstand/Quest/NPC).
 */
defined('ABSPATH') || exit;

const SW_SU_MIN = 3;
// Bereich => [Titel, Kurzbeschreibung, Filter, die der Bereich kennt, Funktions-Schalter (leer = immer)]
const SW_SU_GROUPS = [
    'seiten'  => ['Website', 'Seiten und Funktionen', [], ''],
    'wissen'  => ['Wissensdatenbank', 'Ratgeber-Artikel', [], 'wissen'],
    'items'   => ['Gegenstände', 'alle Gegenstände', ['stufe', 'qual', 'ah'], ''],
    'npcs'    => ['Gegner & NPCs', 'Wissensdatenbank', ['stufe'], 'wissen'],
    'quests'  => ['Quests', 'Wissensdatenbank', ['stufe'], 'wissen'],
    'gebiete' => ['Gebiete & Instanzen', 'Wissensdatenbank', [], 'wissen'],
    'boerse'  => ['Börse', 'Waren mit Kurs, Wölfe', ['qual', 'ah'], 'boerse'],
    'chars'   => ['Charaktere', 'nur Bots', ['stufe', 'klasse', 'fraktion'], ''],
    'gilden'  => ['Gilden', 'mit Bot-Anführer', ['fraktion'], ''],
    'zeitung' => ['Azeroth-Kurier', 'Zeitungsausgaben', ['zeit'], ''],
    'news'    => ['Neuigkeiten', 'Beiträge', ['zeit'], ''],
    'chronik' => ['Chronik der Bots', 'Tagebücher', ['zeit'], ''],
    'taverne' => ['Taverne', 'Themen und Antworten', ['zeit'], 'taverne'],   // features/taverne-web.php (SW-74)
];
const SW_SU_FILTER_NAME = ['stufe' => 'Stufe', 'qual' => 'Qualität', 'ah' => 'nur Auktionshaus', 'klasse' => 'Klasse', 'fraktion' => 'Fraktion', 'zeit' => 'Zeitraum'];
const SW_SU_SORT = ['relevanz' => 'Beste Treffer zuerst', 'name' => 'Name A–Z', 'stufe_ab' => 'Stufe absteigend', 'stufe_auf' => 'Stufe aufsteigend', 'neu' => 'Neueste zuerst'];
const SW_SU_ZEIT = [1 => 'letzte 24 Stunden', 7 => 'letzte 7 Tage', 30 => 'letzte 30 Tage', 365 => 'letztes Jahr'];
const SW_SU_QNAME = ['Schlecht', 'Verbreitet', 'Selten', 'Rar', 'Episch', 'Legendär'];
const SW_SU_ALLIANZ = [1, 3, 4, 7, 11];
const SW_SU_HORDE = [2, 5, 6, 8, 10];
const SW_SU_CLASS_ICON = [1 => 'warrior', 2 => 'paladin', 3 => 'hunter', 4 => 'rogue', 5 => 'priest', 6 => 'deathknight', 7 => 'shaman', 8 => 'mage',
    9 => 'warlock', 11 => 'druid'];
const SW_SU_ICON = ['gilden' => 'inv_misc_tabardpvp_01', 'zeitung' => 'inv_scroll_03', 'news' => 'inv_letter_15', 'chronik' => 'inv_misc_book_09',
    'wissen' => 'inv_misc_book_11', 'seiten' => 'inv_misc_map_01', 'wolf' => 'inv_misc_coin_17'];

// ================================================================ Eingaben
function sw_su_norm(string $q): string {
    $q = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($q)));
    return mb_substr($q, 0, 60);
}

/** Suchbegriff ohne Anführungszeichen (für „beginnt mit“-Sortierung und Ausschnitte). */
function sw_su_plain(string $q): string {
    return trim(preg_replace('/\s+/u', ' ', str_replace(['"', '„', '“', '”'], ' ', $q)));
}

/** Suchwörter: "genaue Wortfolge" bleibt zusammen, sonst einzelne Wörter (mind. 2 Zeichen), höchstens 6. */
function sw_su_terms(string $q): array {
    $t = [];
    if (preg_match_all('/["„“”]([^"„“”]+)["„“”]/u', $q, $m)) foreach ($m[1] as $x) $t[] = trim($x);
    $rest = preg_replace('/["„“”][^"„“”]*["„“”]/u', ' ', $q);
    foreach (preg_split('/[\s,;]+/u', str_replace(['"', '„', '“', '”'], ' ', $rest), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) $t[] = $w;
    $t = array_values(array_unique(array_filter($t, fn($w) => mb_strlen($w) >= 2)));
    return array_slice($t, 0, 6);
}

/** ID-Suche „#12345“ oder „12345“ → Zahl, sonst 0. */
function sw_su_id(string $q): int {
    return preg_match('/^#?(\d{1,7})$/', trim($q), $m) ? (int) $m[1] : 0;
}

/** Filter und Optionen aus GET/REST, bereinigt. */
function sw_su_opts(array $s): array {
    $o = ['q' => sw_su_norm((string) ($s['q'] ?? '')), 'b' => [], 'lv_von' => 0, 'lv_bis' => 0, 'qual' => [], 'klasse' => 0, 'fraktion' => '',
        'zeit' => 0, 'text' => false, 'ah' => false, 'sort' => 'relevanz', 'seite' => 1, 'modus' => ''];
    $b = $s['b'] ?? [];
    if (is_string($b)) $b = explode(',', $b);
    foreach ((array) $b as $k) if (is_string($k) && isset(SW_SU_GROUPS[$k]) && !in_array($k, $o['b'], true)) $o['b'][] = $k;
    $o['lv_von'] = max(0, min(255, (int) ($s['lv_von'] ?? 0)));
    $o['lv_bis'] = max(0, min(255, (int) ($s['lv_bis'] ?? 0)));
    if ($o['lv_von'] && $o['lv_bis'] && $o['lv_von'] > $o['lv_bis']) [$o['lv_von'], $o['lv_bis']] = [$o['lv_bis'], $o['lv_von']];
    $qual = $s['qual'] ?? [];
    if (is_string($qual)) $qual = explode(',', $qual);
    foreach ((array) $qual as $x) if (is_scalar($x) && ctype_digit((string) $x) && (int) $x <= 5) $o['qual'][] = (int) $x;
    $o['qual'] = array_values(array_unique($o['qual']));
    sort($o['qual']);
    if (count($o['qual']) === 6) $o['qual'] = []; // alle = keine Einschränkung
    $k = (int) ($s['klasse'] ?? 0);
    $o['klasse'] = isset(SW_SU_CLASS_ICON[$k]) ? $k : 0;
    $f = (string) ($s['fraktion'] ?? '');
    $o['fraktion'] = in_array($f, ['a', 'h'], true) ? $f : '';
    $z = (int) ($s['zeit'] ?? 0);
    $o['zeit'] = isset(SW_SU_ZEIT[$z]) ? $z : 0;
    $o['text'] = !empty($s['text']);
    $o['ah'] = !empty($s['ah']);
    $sort = (string) ($s['sort'] ?? '');
    $o['sort'] = isset(SW_SU_SORT[$sort]) ? $sort : 'relevanz';
    $o['seite'] = max(1, min(40, (int) ($s['seite'] ?? 1)));
    $o['modus'] = ($s['modus'] ?? '') === 'schnell' ? 'schnell' : '';
    return $o;
}

/** Gesetzte Filter, die Bereiche einschränken (stufe, qual, …). */
function sw_su_filters(array $o): array {
    $f = [];
    if ($o['lv_von'] || $o['lv_bis']) $f[] = 'stufe';
    if ($o['qual']) $f[] = 'qual';
    if ($o['ah']) $f[] = 'ah';
    if ($o['klasse']) $f[] = 'klasse';
    if ($o['fraktion']) $f[] = 'fraktion';
    if ($o['zeit']) $f[] = 'zeit';
    return $f;
}

/** Bereiche, die es für diesen Besucher gibt (Funktions-Schalter). */
function sw_su_available(): array {
    $out = [];
    foreach (SW_SU_GROUPS as $k => $g) {
        if ($g[3] !== '' && !(function_exists('sw_sw_on') && sw_sw_on($g[3]))) continue;
        if ($g[3] === 'wissen' && !function_exists('sw_wdb_hilfe_url')) continue;
        if ($g[3] === 'boerse' && !function_exists('sw_bo_url')) continue;
        $out[] = $k;
    }
    return $out;
}

/** Bereiche, die durchsucht werden: gewählte (oder alle) – ohne Wahl fallen Bereiche weg, die einen gesetzten Filter nicht kennen. */
function sw_su_active(array $o): array {
    $avail = sw_su_available();
    $sel = $o['b'] ? array_values(array_intersect($avail, $o['b'])) : $avail;
    $need = sw_su_filters($o);
    if ($need && !$o['b']) $sel = array_values(array_filter($sel, fn($k) => !array_diff($need, SW_SU_GROUPS[$k][2])));
    return $sel;
}

function sw_su_page_url(): string {
    $slug = defined('SW_SW_FEATURES') && !empty(SW_SW_FEATURES['suche'][3]) ? SW_SW_FEATURES['suche'][3] : 'suche';
    return home_url('/' . $slug . '/');
}

/** Link auf /suche/ mit diesen Optionen (leere Werte weggelassen). */
function sw_su_url(array $o, array $over = []): string {
    $o = array_merge($o, $over);
    $p = [];
    if ($o['q'] !== '') $p[] = 'q=' . rawurlencode($o['q']);
    foreach ($o['b'] as $b) $p[] = 'b%5B%5D=' . rawurlencode($b);
    foreach (['lv_von', 'lv_bis', 'klasse', 'zeit'] as $k) if ($o[$k]) $p[] = $k . '=' . (int) $o[$k];
    foreach ($o['qual'] as $x) $p[] = 'qual%5B%5D=' . (int) $x;
    if ($o['fraktion'] !== '') $p[] = 'fraktion=' . $o['fraktion'];
    if ($o['text']) $p[] = 'text=1';
    if ($o['ah']) $p[] = 'ah=1';
    if ($o['sort'] !== 'relevanz') $p[] = 'sort=' . $o['sort'];
    if ($o['seite'] > 1) $p[] = 'seite=' . (int) $o['seite'];
    return sw_su_page_url() . ($p ? '?' . implode('&', $p) : '');
}

// ================================================================ SQL-Helfer
function sw_su_esc($db, string $s): string {
    return mysqli_real_escape_string($db, $s);
}

/** Alle Suchwörter müssen in $col vorkommen. */
function sw_su_cond($db, string $col, array $terms): string {
    $p = [];
    foreach ($terms as $w) $p[] = "$col LIKE '" . sw_su_esc($db, '%' . addcslashes($w, '%_\\') . '%') . "'";
    return $p ? '(' . implode(' AND ', $p) . ')' : '0';
}

function sw_su_prefix($db, string $q): string {
    return sw_su_esc($db, addcslashes($q, '%_\\') . '%');
}

function sw_su_level_sql(array $o, string $col): string {
    $w = '';
    if ($o['lv_von']) $w .= " AND $col >= " . (int) $o['lv_von'];
    if ($o['lv_bis']) $w .= " AND $col <= " . (int) $o['lv_bis'];
    return $w;
}

/** Kurzer Textausschnitt um den Treffer herum. */
function sw_su_snippet(string $text, string $q, int $len = 160): string {
    $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($text)));
    $pos = $q !== '' ? mb_stripos($text, $q) : false;
    if ($pos === false) {
        foreach (sw_su_terms($q) as $w) if (($pos = mb_stripos($text, $w)) !== false) break;
    }
    if ($pos === false || $pos < 60) return mb_strimwidth($text, 0, $len, ' …');
    return '… ' . mb_strimwidth(mb_substr($text, $pos - 50), 0, $len, ' …');
}

function sw_su_gold(int $copper): string {
    $gold = intdiv($copper, 10000);
    $silver = intdiv($copper % 10000, 100);
    return $gold ? number_format_i18n($gold) . ' G' . ($silver ? ' ' . $silver . ' S' : '') : ($silver ? $silver . ' S' : ($copper % 100) . ' K');
}

function sw_su_icon(string $icon): string {
    if ($icon === '' || !preg_match('/^[a-z0-9_\-]+$/', $icon)) return '';
    return '<img class="sw-su-ico" src="' . esc_url(home_url('/zam/images/wow/icons/medium/' . $icon . '.jpg')) . '" alt="" width="36" height="36" loading="lazy" decoding="async">';
}

function sw_su_fold(string $s): string {
    return remove_accents(mb_strtolower($s, 'UTF-8'));
}

// ================================================================ Bereiche
/** Website-Seiten: Menüseiten (Titel + Kurzbeschreibung + Funktionsbeschreibung), dazu die WordPress-Seitensuche. */
function sw_su_g_seiten(array $o, array $terms, int $lim, int $off): array {
    $hits = [];
    $folded = array_map('sw_su_fold', $terms);
    $paths = defined('SW_NAV_INFO') ? array_keys(SW_NAV_INFO) : [];
    foreach ($paths as $p) {
        if (function_exists('sw_sw_nav_visible') && !sw_sw_nav_visible('/' . $p . '/')) continue;
        $page = get_page_by_path($p);
        if (!$page || $page->post_status !== 'publish') continue;
        $feat = function_exists('sw_sw_feature_of_page') ? sw_sw_feature_of_page($p) : '';
        $fdesc = $feat !== '' && defined('SW_SW_FEATURES') ? (SW_SW_FEATURES[$feat][0] ?? '') . ' ' . (SW_SW_FEATURES[$feat][2] ?? '') : '';
        [$ico, $desc] = SW_NAV_INFO[$p];
        $title = get_the_title($page);
        $hay = sw_su_fold($title . ' ' . $desc . ' ' . $fdesc . ' ' . $p);
        $ok = true;
        foreach ($folded as $w) if (mb_strpos($hay, $w) === false) { $ok = false; break; }
        if (!$ok) continue;
        $score = (mb_strpos(sw_su_fold($title), $folded[0] ?? '') === 0 ? 3 : 0) + (mb_strpos(sw_su_fold($title), $folded[0] ?? '') !== false ? 2 : 0);
        $hits['/' . $p . '/'] = ['title' => $title, 'url' => '/' . $p . '/', 'meta' => $desc, 'icon' => sw_su_icon($ico), 's' => $score];
    }
    // weitere Seiten (ohne Menüeintrag) über die WordPress-Suche
    foreach (get_posts(['s' => $o['q'], 'post_type' => 'page', 'post_status' => 'publish', 'posts_per_page' => 12, 'no_found_rows' => true,
        'suppress_filters' => false]) as $pg) {
        $url = wp_make_link_relative(get_permalink($pg));
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        if (isset($hits[$url]) || (function_exists('sw_sw_nav_visible') && !sw_sw_nav_visible($url))) continue;
        if (in_array($path, ['suche', 'checkout', 'warenkorb', 'mein-konto'], true)) continue;
        $hits[$url] = ['title' => get_the_title($pg), 'url' => $url, 'meta' => 'Seite', 'icon' => sw_su_icon(SW_SU_ICON['seiten']), 's' => 0,
            'snippet' => sw_su_snippet(strip_shortcodes((string) $pg->post_content), sw_su_plain($o['q']))];
        if (($hits[$url]['snippet'] ?? '') === '') unset($hits[$url]['snippet']);
    }
    $hits = array_values($hits);
    if ($o['sort'] === 'name') usort($hits, fn($a, $b) => strcoll($a['title'], $b['title']));
    else usort($hits, fn($a, $b) => $b['s'] <=> $a['s']);
    return array_slice($hits, $off, $lim);
}

/** Artikel der Wissensdatenbank (Volltext über Titel und Text, features/wissen.php). */
function sw_su_g_wissen(array $o, array $terms, int $lim, int $off): array {
    if (!function_exists('sw_wdb_find') || !function_exists('sw_wdb_load')) return [];
    $st = sw_wdb_load();
    if (!$st['data']) return [];
    $out = [];
    foreach (sw_wdb_find(sw_wdb_view($st['data']), sw_su_plain($o['q']), $off + $lim) as [$a, , $snip]) {
        $out[] = ['title' => $a['titel'], 'url' => '/' . sw_wdb_page_slug() . '/?artikel=' . rawurlencode($a['slug']),
            'meta' => 'Artikel · ' . implode(' › ', array_filter($a['pfad'], 'strlen')), 'snippet' => $snip, 'icon' => sw_su_icon(SW_SU_ICON['wissen'])];
    }
    if ($o['sort'] === 'name') usort($out, fn($a, $b) => strcoll($a['title'], $b['title']));
    return array_slice($out, $off, $lim);
}

/** Seiten der Wissensdatenbank aus sw_wdb_seite (q, i) bzw. sw_wdb_web (n, g, m). */
function sw_su_wdb_rows($db, array $n, string $table, string $typIn, array $o, array $terms, int $lim, int $off, bool $text, string $extra = ''): array {
    $id = sw_su_id($o['q']);
    $plain = sw_su_plain($o['q']);
    $cond = sw_su_cond($db, 'titel', $terms);
    if ($text) $cond = "($cond OR " . sw_su_cond($db, 'text', $terms) . ')';
    if ($id) $cond = "(id = $id OR $cond)";
    $w = "typ IN ($typIn) AND $cond" . (in_array('stufe', SW_SU_GROUPS[$o['_g']][2], true) ? sw_su_level_sql($o, 'stufe') : '')
        . (function_exists('sw_wdb_erw_sql') ? ' AND ' . sw_wdb_erw_sql() : '');   // nur Seiten der aktuellen Epoche
    $order = match ($o['sort']) {
        'name' => 'titel',
        'stufe_ab' => 'stufe DESC, titel',
        'stufe_auf' => 'stufe, titel',
        default => ($id ? "(id = $id) DESC, " : '') . "(titel LIKE '" . sw_su_prefix($db, $plain) . "') DESC, (titel LIKE '%"
            . sw_su_esc($db, addcslashes($plain, '%_\\')) . "%') DESC, CHAR_LENGTH(titel), stufe DESC",
    };
    return sw_lm_rows($db, "SELECT typ, id, titel, stufe, qual, icon" . ($text ? ', text' : '') . $extra . " FROM {$n['world']}.$table WHERE $w ORDER BY $order LIMIT "
        . (int) $off . ', ' . (int) $lim);
}

function sw_su_wdb_item(array $r, array $o, bool $withText): array {
    $it = ['title' => (string) $r['titel'], 'url' => wp_make_link_relative(sw_wdb_hilfe_url((string) $r['typ'], (int) $r['id'])),
        'meta' => sw_wdb_hilfe_meta($r), 'icon' => sw_su_icon((string) $r['icon'])];
    if ($withText && !empty($r['text']) && mb_stripos((string) $r['titel'], sw_su_terms($o['q'])[0] ?? '') === false) {
        $it['snippet'] = sw_su_snippet(preg_replace('/\{[a-z]:([^}]*)\}/u', '$1', (string) $r['text']), sw_su_plain($o['q']));
    }
    if ($r['typ'] === 'n' && (int) $r['qual'] >= 1) $it['badge'] = [1 => 'Elite', 2 => 'Rar-Elite', 3 => 'Boss', 4 => 'Rar'][(int) $r['qual']] ?? '';
    return $it;
}

function sw_su_g_quests($db, array $n, array $o, array $terms, int $lim, int $off): array {
    return array_map(fn($r) => sw_su_wdb_item($r, $o, $o['text']), sw_su_wdb_rows($db, $n, 'sw_wdb_seite', "'q'", $o, $terms, $lim, $off, $o['text']));
}

/**
 * Gegner & NPCs: gleichnamige Fassungen (z. B. Thrall in Orgrimmar, Hyjal, Kolosseum, Questphasen) unterscheidbar machen –
 * Ort/Instanz/Questphase hinter die Stufe (sw_wdb_npc_orte, features/wissen.php), gleicher Name + Ort + Stufe + Rang zu einem Treffer
 * zusammengefasst („3 Fassungen“), je Name erst offene Welt, dann Instanz, Questphase/Ereignis, zuletzt ohne festen Fundort.
 * Zum Zusammenfassen werden mehr Zeilen geholt und erst danach auf die Seite geschnitten.
 */
function sw_su_g_npcs($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $rows = sw_su_wdb_rows($db, $n, 'sw_wdb_web', "'n'", $o, $terms, min(2000, ($off + $lim) * 3 + 10), 0, $o['text'], ', links');
    if (!$rows) return [];
    $orte = function_exists('sw_wdb_npc_orte') ? sw_wdb_npc_orte($rows, fn(string $sql) => sw_lm_rows($db, $sql)) : [];
    $gruppen = [];
    foreach ($rows as $i => $r) {
        $ort = $orte[(int) $r['id']] ?? ['label' => '', 'rang' => 0];
        $t = sw_su_fold((string) $r['titel']);
        $k = $ort['label'] . '|' . (int) $r['stufe'] . '|' . (int) $r['qual'];
        if (isset($gruppen[$t][$k])) { $gruppen[$t][$k]['n']++; continue; }
        $gruppen[$t][$k] = ['r' => $r, 'ort' => $ort, 'n' => 1, 'i' => $i];
    }
    $liste = [];
    if (in_array($o['sort'], ['relevanz', 'name'], true)) {
        // Namen in der Reihenfolge des ersten Treffers, darin nach Rang
        foreach ($gruppen as $g) {
            uasort($g, fn($a, $b) => [$a['ort']['rang'], $a['i']] <=> [$b['ort']['rang'], $b['i']]);
            array_push($liste, ...array_values($g));
        }
    } else {
        foreach ($gruppen as $g) array_push($liste, ...array_values($g));
        usort($liste, fn($a, $b) => $a['i'] <=> $b['i']);
    }
    $out = [];
    foreach (array_slice($liste, $off, $lim) as $e) {
        $it = sw_su_wdb_item($e['r'], $o, $o['text']);
        if ($e['ort']['label'] !== '') $it['meta'] .= ' · ' . $e['ort']['label'];
        if ($e['n'] > 1) $it['meta'] .= ' · ' . $e['n'] . ' Fassungen';
        $out[] = $it;
    }
    return $out;
}

function sw_su_g_gebiete($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $out = [];
    foreach (sw_su_wdb_rows($db, $n, 'sw_wdb_web', "'g','m'", $o, $terms, $lim, $off, false) as $r) {
        $out[] = sw_su_wdb_item($r, $o, false);
    }
    return $out;
}

/** Börsen-Pool: Waren mit Kursverlauf (7 Tage) oder aktuell im Auktionshaus. [entry => Anzahl Angebote jetzt], 10 min gespeichert. */
function sw_su_bo_pool($db, array $n): array {
    static $pool = null;
    if ($pool !== null) return $pool;
    $c = get_transient('sw_su_bo_pool');
    if (is_array($c)) return $pool = $c;
    global $wpdb;
    $pool = [];
    foreach (sw_lm_rows($db, "SELECT ii.itemEntry AS e, COUNT(*) AS c FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid
        GROUP BY ii.itemEntry") as $r) $pool[(int) $r['e']] = (int) $r['c'];
    if (function_exists('sw_bo_t')) {
        $H = (int) $wpdb->get_var('SELECT MAX(hour) FROM ' . sw_bo_t('hours'));
        if ($H) foreach ($wpdb->get_col($wpdb->prepare('SELECT DISTINCT item FROM ' . sw_bo_t('prices') . ' WHERE hour >= %d', $H - 7 * DAY_IN_SECONDS)) as $e) {
            $pool[(int) $e] ??= 0;
        }
    }
    set_transient('sw_su_bo_pool', $pool, 600);
    return $pool;
}

/** Letzter Kurs (Median) je Ware aus der Börse. */
function sw_su_bo_kurs(array $ids): array {
    if (!$ids || !function_exists('sw_bo_t')) return [];
    global $wpdb;
    $ids = implode(',', array_map('intval', $ids));
    $out = [];
    foreach ($wpdb->get_results('SELECT p.item, p.median FROM ' . sw_bo_t('prices') . ' p JOIN (SELECT item, MAX(hour) h FROM ' . sw_bo_t('prices')
        . " WHERE item IN ($ids) GROUP BY item) m ON m.item = p.item AND m.h = p.hour", ARRAY_A) as $k) $out[(int) $k['item']] = (int) $k['median'];
    return $out;
}

/** Gegenstände: deutscher Name (englischer als Rückfall), Link auf die Wissensdatenbank, dazu Börse/Auktionshaus. */
function sw_su_g_items($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $name = "COALESCE(NULLIF(l.Name, ''), t.name)";
    $id = sw_su_id($o['q']);
    $plain = sw_su_plain($o['q']);
    $cond = '(' . sw_su_cond($db, 'l.Name', $terms) . " OR (COALESCE(l.Name, '') = '' AND " . sw_su_cond($db, 't.name', $terms) . '))';
    $wdbOn = function_exists('sw_wdb_hilfe_url');
    if ($o['text'] && $wdbOn) $cond = "($cond OR " . sw_su_cond($db, 's.text', $terms) . ')';
    if ($id) $cond = "(t.entry = $id OR $cond)";
    $w = "$cond AND t.name NOT LIKE 'Monster -%' AND t.name NOT LIKE '%[PH]%' AND t.name NOT LIKE '%Deprecated%' AND t.name NOT LIKE 'Test %'
        AND t.name NOT LIKE 'OLD%' AND t.name NOT LIKE '%(old)%' AND t.name NOT LIKE '%QA%'" . sw_su_level_sql($o, 't.RequiredLevel');
    if ($o['qual']) $w .= ' AND t.Quality IN (' . implode(',', $o['qual']) . ')';
    if ($o['ah']) {
        $live = array_keys(array_filter(sw_su_bo_pool($db, $n)));
        if (!$live) return [];
        $w .= ' AND t.entry IN (' . implode(',', $live) . ')';
    }
    $order = match ($o['sort']) {
        'name' => "$name",
        'stufe_ab' => 't.RequiredLevel DESC, t.ItemLevel DESC',
        'stufe_auf' => 't.RequiredLevel, t.ItemLevel',
        default => ($id ? "(t.entry = $id) DESC, " : '') . "($name LIKE '" . sw_su_prefix($db, $plain) . "') DESC, CHAR_LENGTH($name), t.Quality DESC",
    };
    $join = $wdbOn ? "LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = 'i' AND s.id = t.entry" : '';
    if ($wdbOn && function_exists('sw_wdb_epoche')) $w .= ' AND (s.erw IS NULL OR s.erw <= ' . sw_wdb_epoche() . ')';   // spätere Epochen ausblenden
    $rows = sw_lm_rows($db, "SELECT t.entry, $name AS name, t.Quality, t.ItemLevel, t.RequiredLevel" . ($wdbOn ? ', s.id AS wdb, s.icon' . ($o['text'] ? ', s.text' : '') : '')
        . " FROM {$n['world']}.item_template t LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' $join
        WHERE $w ORDER BY $order LIMIT " . (int) $off . ', ' . (int) $lim);
    if (!$rows) return [];
    $pool = sw_su_bo_pool($db, $n);
    $boOn = function_exists('sw_bo_url') && function_exists('sw_sw_on') && sw_sw_on('boerse');
    $ahOn = function_exists('sw_bo_ah_url') && function_exists('sw_sw_on') && sw_sw_on('auktionshaus');
    $qual = defined('SW_P_QUALITY') ? SW_P_QUALITY : [];
    $min = [];
    $ids = implode(',', array_map(fn($r) => (int) $r['entry'], $rows));
    foreach (sw_lm_rows($db, "SELECT ii.itemEntry AS e, MIN(NULLIF(ah.buyoutprice, 0)) AS p FROM {$n['char']}.auctionhouse ah
            JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ii.itemEntry IN ($ids) GROUP BY ii.itemEntry") as $r) $min[(int) $r['e']] = (int) $r['p'];
    $out = [];
    foreach ($rows as $r) {
        $e = (int) $r['entry'];
        $meta = (SW_SU_QNAME[(int) $r['Quality']] ?? '') . ' · Gegenstandsstufe ' . (int) $r['ItemLevel'] . ((int) $r['RequiredLevel'] ? ' · ab Stufe ' . (int) $r['RequiredLevel'] : '');
        $live = $pool[$e] ?? null;
        if ($live) $meta .= ' · ' . $live . '× im Auktionshaus' . (!empty($min[$e]) ? ' ab ' . sw_su_gold($min[$e]) : '');
        $links = [];
        $url = !empty($r['wdb']) ? wp_make_link_relative(sw_wdb_hilfe_url('i', $e)) : '';
        if ($boOn && $live !== null) {
            $bo = wp_make_link_relative(sw_bo_url($e, (string) $r['name']));
            if ($url === '') $url = $bo; else $links[] = ['Börse', $bo];
        }
        if ($ahOn && $live) $links[] = ['Auktionshaus', wp_make_link_relative(sw_bo_ah_url($e, (string) $r['name']))];
        $it = ['title' => (string) $r['name'], 'url' => $url, 'meta' => $meta, 'color' => $qual[(int) $r['Quality']] ?? '',
            'icon' => sw_su_icon((string) ($r['icon'] ?? '')), 'links' => $links];
        if ($o['text'] && !empty($r['text']) && mb_stripos((string) $r['name'], sw_su_terms($o['q'])[0] ?? '') === false) {
            $it['snippet'] = sw_su_snippet(preg_replace('/\{[a-z]:([^}]*)\}/u', '$1', (string) $r['text']), $plain);
        }
        $out[] = $it;
    }
    return $out;
}

/** Börse: gehandelte Waren mit Kurs (Link auf die Warenseite) und Wölfe der Beutebucht (Bots). */
function sw_su_g_boerse($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $pool = sw_su_bo_pool($db, $n);
    if ($o['ah']) $pool = array_filter($pool);
    $out = [];
    if ($pool) {
        $name = "COALESCE(NULLIF(l.Name, ''), t.name)";
        $w = 't.entry IN (' . implode(',', array_keys($pool)) . ') AND (' . sw_su_cond($db, 'l.Name', $terms) . ' OR ' . sw_su_cond($db, 't.name', $terms) . ')';
        if ($o['qual']) $w .= ' AND t.Quality IN (' . implode(',', $o['qual']) . ')';
        $rows = sw_lm_rows($db, "SELECT t.entry, $name AS name, t.Quality FROM {$n['world']}.item_template t
            LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE $w
            ORDER BY ($name LIKE '" . sw_su_prefix($db, sw_su_plain($o['q'])) . "') DESC, " . ($o['sort'] === 'name' ? $name : "CHAR_LENGTH($name)") . ' LIMIT 200');
        $kurs = sw_su_bo_kurs(array_column($rows, 'entry'));
        if ($o['sort'] === 'relevanz') {
            // genau der Name > beginnt damit > liegt gerade im Auktionshaus > Anzahl Angebote
            $pq = mb_strtolower(sw_su_plain($o['q']));
            $key = fn($r) => [mb_strtolower($r['name']) === $pq, str_starts_with(mb_strtolower($r['name']), $pq), ($pool[(int) $r['entry']] ?? 0) > 0, $pool[(int) $r['entry']] ?? 0];
            usort($rows, fn($a, $b) => $key($b) <=> $key($a));
        }
        $qual = defined('SW_P_QUALITY') ? SW_P_QUALITY : [];
        foreach ($rows as $r) {
            $e = (int) $r['entry'];
            $meta = 'Ware' . (isset($kurs[$e]) ? ' · Kurs ' . sw_su_gold($kurs[$e]) : '') . ' · ' . ((int) ($pool[$e] ?? 0) ? (int) $pool[$e] . ((int) $pool[$e] === 1 ? ' Angebot' : ' Angebote') . ' jetzt' : 'gerade kein Angebot');
            $out[] = ['title' => (string) $r['name'], 'url' => wp_make_link_relative(sw_bo_url($e, (string) $r['name'])), 'meta' => $meta,
                'color' => $qual[(int) $r['Quality']] ?? '', 'icon' => '', '_e' => $e];
        }
        // Symbole aus der Wissensdatenbank
        $ids = array_column($out, '_e');
        if ($ids && function_exists('sw_wdb_hilfe_url')) {
            $ic = [];
            foreach (sw_lm_rows($db, "SELECT id, icon FROM {$n['world']}.sw_wdb_seite WHERE typ = 'i' AND id IN (" . implode(',', array_map('intval', $ids)) . ')') as $r) $ic[(int) $r['id']] = $r['icon'];
            foreach ($out as &$it) $it['icon'] = sw_su_icon((string) ($ic[$it['_e']] ?? ''));
            unset($it);
        }
    }
    // Wölfe der Beutebucht (Bots, gleiche Formel wie die Börse)
    if (function_exists('sw_bo_wolf_sql') && !$o['qual'] && !$o['ah']) {
        $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
        foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.level FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE " . sw_su_cond($db, 'c.name COLLATE utf8mb4_unicode_ci', $terms) . " AND c.deleteInfos_Account IS NULL AND $bot AND " . sw_bo_wolf_sql()
                . " ORDER BY (c.name COLLATE utf8mb4_unicode_ci LIKE '" . sw_su_prefix($db, sw_su_plain($o['q'])) . "') DESC, c.name LIMIT 20") as $r) {
            $fam = function_exists('sw_bo_family') ? sw_bo_family((int) $r['race']) : '';
            $out[] = ['title' => (string) $r['name'], 'url' => wp_make_link_relative(sw_bo_wolf_url((string) $r['name'])),
                'meta' => 'Wolf der Beutebucht' . ($fam !== '' ? ' · Haus ' . $fam : '') . ' · Stufe ' . (int) $r['level'],
                'color' => $fam === 'Rothschild' ? '#e05a4f' : '#5a9be0', 'icon' => sw_su_icon(SW_SU_ICON['wolf']),
                'links' => [['Steckbrief', '/charakter/' . rawurlencode((string) $r['name']) . '/']]];
        }
    }
    return array_slice($out, $off, $lim);
}

/** Charaktere (nur Bots). */
function sw_su_g_chars($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $col = 'c.name COLLATE utf8mb4_unicode_ci';
    $w = sw_su_cond($db, $col, $terms) . " AND c.deleteInfos_Account IS NULL AND $bot" . sw_su_level_sql($o, 'c.level');
    if ($o['klasse']) $w .= ' AND c.class = ' . (int) $o['klasse'];
    if ($o['fraktion']) $w .= ' AND c.race IN (' . implode(',', $o['fraktion'] === 'a' ? SW_SU_ALLIANZ : SW_SU_HORDE) . ')';
    $order = match ($o['sort']) {
        'name' => 'c.name',
        'stufe_auf' => 'c.level, c.name',
        'stufe_ab' => 'c.level DESC, c.name',
        default => "($col LIKE '" . sw_su_prefix($db, sw_su_plain($o['q'])) . "') DESC, c.level DESC, c.name",
    };
    $cls = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $race = defined('SW_P_RACE') ? SW_P_RACE : [];
    $boOn = function_exists('sw_bo_is_wolf') && function_exists('sw_sw_on') && sw_sw_on('boerse');
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE $w ORDER BY $order LIMIT " . (int) $off . ', ' . (int) $lim) as $r) {
        $links = [];
        if ($boOn && sw_bo_is_wolf((int) $r['guid'], (int) $r['race'])) $links[] = ['Wolf der Beutebucht', wp_make_link_relative(sw_bo_wolf_url((string) $r['name']))];
        $fr = in_array((int) $r['race'], SW_SU_HORDE, true) ? 'Horde' : 'Allianz';
        $out[] = ['title' => (string) $r['name'], 'url' => '/charakter/' . rawurlencode((string) $r['name']) . '/',
            'meta' => 'Stufe ' . (int) $r['level'] . ' ' . ($race[(int) $r['race']] ?? '') . ' ' . ($cls[(int) $r['class']][0] ?? '') . ' · ' . $fr,
            'color' => $cls[(int) $r['class']][1] ?? '', 'icon' => sw_su_icon('classicon_' . (SW_SU_CLASS_ICON[(int) $r['class']] ?? 'warrior')), 'links' => $links];
    }
    return $out;
}

/** Gilden (nur mit Bot-Anführer). */
function sw_su_g_gilden($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $w = sw_su_cond($db, 'g.name', $terms) . " AND $bot";
    if ($o['fraktion']) $w .= ' AND l.race IN (' . implode(',', $o['fraktion'] === 'a' ? SW_SU_ALLIANZ : SW_SU_HORDE) . ')';
    $order = $o['sort'] === 'name' ? 'g.name' : "(g.name LIKE '" . sw_su_prefix($db, sw_su_plain($o['q'])) . "') DESC, members DESC";
    $out = [];
    foreach (sw_lm_rows($db, "SELECT g.name, l.name AS leader, l.race, (SELECT COUNT(*) FROM {$n['char']}.guild_member m WHERE m.guildid = g.guildid) AS members
            FROM {$n['char']}.guild g JOIN {$n['char']}.characters l ON l.guid = g.leaderguid JOIN {$n['auth']}.account a ON a.id = l.account
            WHERE $w ORDER BY $order LIMIT " . (int) $off . ', ' . (int) $lim) as $r) {
        $out[] = ['title' => '<' . $r['name'] . '>', 'url' => '/gilde/' . rawurlencode((string) $r['name']) . '/',
            'meta' => (int) $r['members'] . ' Mitglieder · Anführer ' . $r['leader'] . ' · ' . (in_array((int) $r['race'], SW_SU_HORDE, true) ? 'Horde' : 'Allianz'),
            'icon' => sw_su_icon(SW_SU_ICON['gilden'])];
    }
    return $out;
}

/** Chronik-Kapitel (nur Bots). Ist der Suchbegriff ein Spielername, wird der Tagebuchtext nicht durchsucht. */
function sw_su_g_chronik($db, array $n, array $o, array $terms, int $lim, int $off): array {
    $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $plain = sw_su_plain($o['q']);
    $isPlayer = (bool) sw_lm_rows($db, "SELECT 1 FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE c.name COLLATE utf8mb4_unicode_ci = '" . sw_su_esc($db, $plain) . "' AND NOT ($bot) LIMIT 1");
    $m = [sw_su_cond($db, 'ch.title', $terms), sw_su_cond($db, 'c.name COLLATE utf8mb4_unicode_ci', $terms)];
    if (!$isPlayer && $o['modus'] !== 'schnell') $m[] = sw_su_cond($db, 'ch.chapter_text', $terms);
    $w = "$bot AND (" . implode(' OR ', $m) . ')' . ($o['zeit'] ? ' AND ch.created_at >= NOW() - INTERVAL ' . (int) $o['zeit'] . ' DAY' : '');
    $order = match ($o['sort']) { 'name' => 'ch.title', 'stufe_ab' => 'c.level DESC, ch.created_at DESC', 'stufe_auf' => 'c.level, ch.created_at DESC', default => 'ch.created_at DESC' };
    $out = [];
    foreach (sw_lm_rows($db, "SELECT ch.id, ch.chapter, ch.title, ch.chapter_text, ch.created_at, c.name, c.class
            FROM {$n['char']}.mod_pbc_chronicle ch JOIN {$n['char']}.characters c ON c.guid = ch.bot_guid JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE $w ORDER BY $order LIMIT " . (int) $off . ', ' . (int) $lim) as $r) {
        $title = function_exists('sw_p_title') ? sw_p_title((string) $r['title']) : (string) $r['title'];
        $text = function_exists('sw_lm_fix_text') ? sw_lm_fix_text((string) $r['chapter_text']) : (string) $r['chapter_text'];
        $out[] = ['title' => $title, 'url' => '/chronik/?kapitel=' . (int) $r['id'],
            'meta' => 'Tagebuch von ' . $r['name'] . ' · Kapitel ' . (int) $r['chapter'] . ' · ' . date_i18n('j. M Y', strtotime((string) $r['created_at'])),
            'snippet' => $o['modus'] === 'schnell' ? '' : sw_su_snippet($text, $plain), 'icon' => sw_su_icon(SW_SU_ICON['chronik'])];
    }
    return $out;
}

/** Zeitung und Neuigkeiten (WordPress-Suche). */
function sw_su_g_posts(string $key, array $o, int $lim, int $off): array {
    $cat = get_term_by('slug', defined('SW_Z_CAT') ? SW_Z_CAT : 'tageszeitung', 'category');
    if ($key === 'zeitung' && !$cat) return [];
    $args = ['s' => $o['q'], 'post_type' => 'post', 'post_status' => 'publish', 'no_found_rows' => true, 'ignore_sticky_posts' => true,
        'suppress_filters' => false, 'posts_per_page' => $lim, 'offset' => $off];
    if ($key === 'zeitung') $args['cat'] = (int) $cat->term_id;
    elseif ($cat) $args['category__not_in'] = [(int) $cat->term_id];
    if ($o['zeit']) $args['date_query'] = [['after' => $o['zeit'] . ' days ago', 'inclusive' => true]];
    if ($o['sort'] === 'neu') { $args['orderby'] = 'date'; $args['order'] = 'DESC'; }
    if ($o['sort'] === 'name') { $args['orderby'] = 'title'; $args['order'] = 'ASC'; }
    $out = [];
    foreach (get_posts($args) as $p) {
        $out[] = ['title' => preg_replace('/^Azeroth-Kurier: /', '', get_the_title($p)), 'url' => wp_make_link_relative(get_permalink($p)),
            'meta' => get_the_date('l, j. F Y', $p), 'icon' => sw_su_icon(SW_SU_ICON[$key]),
            'snippet' => $o['modus'] === 'schnell' ? '' : sw_su_snippet($p->post_excerpt !== '' ? $p->post_excerpt : $p->post_content, sw_su_plain($o['q']))];
    }
    return $out;
}

// ================================================================ Suche
/**
 * Ergebnis: ['groups' => [key => ['title', 'items' => [...], 'more' => bool]], 'active' => [...], 'single' => key|'' , 'suggest' => [...]].
 * Eintrag: title, url (relativ), meta, color, icon (HTML), snippet, links [[Text, URL]], badge.
 */
function sw_su_search(array $o): array {
    $res = ['groups' => [], 'active' => sw_su_active($o), 'single' => '', 'suggest' => []];
    $plain = sw_su_plain($o['q']);
    $terms = sw_su_terms($o['q']);
    if ((mb_strlen($plain) < SW_SU_MIN && !sw_su_id($o['q'])) || !$terms || !$res['active']) return $res;
    $single = count($res['active']) === 1 && $o['modus'] !== 'schnell';
    $res['single'] = $single ? $res['active'][0] : '';
    $lim = $o['modus'] === 'schnell' ? 3 : ($single ? 25 : 6);
    $off = $single ? ($o['seite'] - 1) * $lim : 0;

    $ck = 'sw_su2_' . md5(serialize([$o, $res['active']]));
    $cached = get_transient($ck);
    if (is_array($cached)) return $cached;

    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : [];
    foreach ($res['active'] as $key) {
        $o['_g'] = $key;
        $items = match ($key) {
            'seiten' => sw_su_g_seiten($o, $terms, $lim + 1, $off),
            'wissen' => sw_su_g_wissen($o, $terms, $lim + 1, $off),
            'zeitung', 'news' => sw_su_g_posts($key, $o, $lim + 1, $off),
            'taverne' => function_exists('sw_su_g_taverne') ? sw_su_g_taverne($o, $terms, $lim + 1, $off) : [],
            default => $db ? ('sw_su_g_' . $key)($db, $n, $o, $terms, $lim + 1, $off) : [],
        };
        if (!$items) continue;
        $res['groups'][$key] = ['title' => SW_SU_GROUPS[$key][0], 'items' => array_slice($items, 0, $lim), 'more' => count($items) > $lim];
    }
    if (!$res['groups'] && $db && $o['seite'] === 1) $res['suggest'] = sw_su_suggest($db, $n, $o);
    if ($db) mysqli_close($db);
    set_transient($ck, $res, 120);
    return $res;
}

/**
 * „Meintest du …“: nichts gefunden → Namen, die mit dem Wortanfang beginnen oder auf das Wortende enden
 * (z. B. „Gruftspinne“ → Gruftkriecher, Gruftbestie … und Blutspinne, Giftweberspinne …).
 */
function sw_su_suggest($db, array $n, array $o): array {
    if (!function_exists('sw_wdb_hilfe_url') || sw_su_id($o['q'])) return [];
    $words = sw_su_terms(sw_su_plain($o['q']));
    usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $w = $words[0] ?? '';
    if (mb_strlen($w) < 5) return [];
    $e = fn(string $x) => addcslashes($x, '%_\\');
    $frags = [$e(mb_substr($w, 0, max(4, min(6, (int) floor(mb_strlen($w) / 2))))) . '%'];
    if (mb_strlen($w) >= 7) $frags[] = '%' . $e(mb_substr($w, -max(4, min(7, (int) ceil(mb_strlen($w) / 2)))));
    if (count($words) > 1 && mb_strlen($words[1]) >= 4) $frags[] = $e($words[1]) . '%';
    $out = [];
    $seen = [];
    $erw = function_exists('sw_wdb_erw_sql') ? sw_wdb_erw_sql() : '1';   // nur Seiten der aktuellen Epoche
    foreach ($frags as $f) {
        $like = sw_su_esc($db, $f);
        $rows = sw_lm_rows($db, "(SELECT typ, id, titel, stufe, qual, icon FROM {$n['world']}.sw_wdb_web WHERE titel LIKE '$like' AND typ IN ('n','g','m') AND $erw)
            UNION ALL (SELECT typ, id, titel, stufe, qual, icon FROM {$n['world']}.sw_wdb_seite WHERE titel LIKE '$like' AND $erw)
            ORDER BY CHAR_LENGTH(titel), typ LIMIT 40");
        foreach ($rows as $r) {
            $k = mb_strtolower((string) $r['titel']);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = ['title' => (string) $r['titel'], 'url' => wp_make_link_relative(sw_wdb_hilfe_url((string) $r['typ'], (int) $r['id'])),
                'meta' => sw_wdb_hilfe_meta($r), 'icon' => sw_su_icon((string) $r['icon']),
                'color' => $r['typ'] === 'i' && defined('SW_P_QUALITY') ? (SW_P_QUALITY[(int) $r['qual']] ?? '') : '',
                '_d' => levenshtein(sw_su_fold($k), sw_su_fold($w))];
        }
    }
    // ähnlichste zuerst (Tippfehler-Abstand)
    usort($out, fn($a, $b) => [$a['_d'], mb_strlen($a['title'])] <=> [$b['_d'], mb_strlen($b['title'])]);
    return array_slice($out, 0, 10);
}

// ================================================================ Ausgabe
function sw_su_item_html(array $it, string $cls = 'sw-su-it'): string {
    $style = !empty($it['color']) ? ' style="color:' . esc_attr($it['color']) . '"' : '';
    $name = '<span class="sw-su-t"' . $style . '>' . esc_html($it['title']) . '</span>'
        . (!empty($it['badge']) ? ' <span class="sw-su-badge">' . esc_html($it['badge']) . '</span>' : '');
    $ico = $it['icon'] ?? '';
    $h = '<li class="' . $cls . '">' . ($ico !== '' ? $ico : '<span class="sw-su-ico sw-su-ico-leer" aria-hidden="true"></span>') . '<div class="sw-su-body">'
        . ($it['url'] !== '' ? '<a class="sw-su-a" href="' . esc_url(home_url($it['url'])) . '">' . $name . '</a>' : $name)
        . ($it['meta'] !== '' ? '<span class="sw-su-meta">' . esc_html($it['meta']) . '</span>' : '');
    if (!empty($it['links'])) {
        $h .= '<span class="sw-su-links">';
        foreach ($it['links'] as [$l, $u]) $h .= '<a href="' . esc_url(home_url($u)) . '">' . esc_html($l) . ' →</a>';
        $h .= '</span>';
    }
    if (!empty($it['snippet'])) $h .= '<span class="sw-su-snip">' . esc_html($it['snippet']) . '</span>';
    return $h . '</div></li>';
}

function sw_su_render(array $o): string {
    $plain = sw_su_plain($o['q']);
    if ($o['q'] === '') return '<p class="sw-muted">Gib mindestens ' . SW_SU_MIN . ' Zeichen ein – einen Namen, eine Gilde, einen Gegenstand, einen Gegner, ein Gebiet oder ein Stichwort.</p>';
    if (mb_strlen($plain) < SW_SU_MIN && !sw_su_id($o['q'])) return '<p class="sw-muted">Bitte mindestens ' . SW_SU_MIN . ' Zeichen eingeben.</p>';
    $r = sw_su_search($o);
    if (!$r['active']) {
        return '<p class="sw-notice">Kein Bereich passt zu dieser Filterkombination (' . esc_html(implode(', ', array_map(fn($f) => SW_SU_FILTER_NAME[$f], sw_su_filters($o))))
            . '). Wähle andere Filter oder Bereiche.</p>';
    }
    $r['groups'] = sw_su_rank_groups($r['groups'], $plain);
    $h = sw_su_tabs($o, $r);
    $filters = sw_su_filters($o);
    if ($filters && !$o['b']) {
        $h .= '<p class="sw-muted sw-su-fnote">Filter aktiv (' . esc_html(implode(', ', array_map(fn($f) => SW_SU_FILTER_NAME[$f], $filters)))
            . ') – gezeigt werden nur Bereiche, die dazu passen.</p>';
    }
    if (!$r['groups']) {
        $h .= '<p class="sw-notice">Nichts gefunden zu „' . esc_html($o['q']) . '“' . ($o['seite'] > 1 ? ' auf dieser Seite' : '') . '.</p>';
        if ($r['suggest']) {
            $h .= '<section class="sw-su-group sw-su-suggest"><h2>Meintest du vielleicht …</h2><ul>';
            foreach ($r['suggest'] as $it) $h .= sw_su_item_html($it);
            $h .= '</ul></section>';
        }
        if (sw_su_filters($o) || $o['b']) $h .= '<p><a href="' . esc_url(sw_su_url(sw_su_opts(['q' => $o['q']]))) . '">Ohne Filter in allen Bereichen suchen →</a></p>';
        return $h;
    }
    foreach ($r['groups'] as $key => $g) {
        $count = count($g['items']) . ($g['more'] ? '+' : '');
        $h .= '<section class="sw-su-group sw-su-' . esc_attr($key) . '"><h2>' . esc_html($g['title']) . ' <span class="sw-su-n">' . esc_html($count) . '</span>';
        if (!$r['single'] && $g['more']) {
            $h .= '<a class="sw-su-alle" data-su-link href="' . esc_url(sw_su_url($o, ['b' => [$key], 'seite' => 1])) . '">Alle anzeigen →</a>';
        }
        $h .= '</h2><ul>';
        foreach ($g['items'] as $it) $h .= sw_su_item_html($it);
        $h .= '</ul></section>';
    }
    if ($r['single'] && ($o['seite'] > 1 || ($r['groups'][$r['single']]['more'] ?? false))) {
        $h .= '<nav class="sw-su-pager" aria-label="Seiten">';
        if ($o['seite'] > 1) $h .= '<a data-su-link href="' . esc_url(sw_su_url($o, ['seite' => $o['seite'] - 1])) . '">← Zurück</a>';
        $h .= '<span>Seite ' . (int) $o['seite'] . '</span>';
        if ($r['groups'][$r['single']]['more'] ?? false) $h .= '<a data-su-link href="' . esc_url(sw_su_url($o, ['seite' => $o['seite'] + 1])) . '">Weiter →</a>';
        $h .= '</nav>';
    }
    return $h;
}

/** Reiter: „Alle“ + Bereiche mit Treffern (im Einzelbereich alle Bereiche). */
function sw_su_tabs(array $o, array $r): string {
    $h = '<nav class="sw-su-tabs" aria-label="Bereiche">';
    $allCur = count($o['b']) !== 1;
    $h .= '<a data-su-link href="' . esc_url(sw_su_url($o, ['b' => [], 'seite' => 1])) . '"' . ($allCur ? ' aria-current="true"' : '') . '>Alle'
        . ($allCur && $r['groups'] ? ' <span>' . array_sum(array_map(fn($g) => count($g['items']), $r['groups'])) . '</span>' : '') . '</a>';
    $picked = count($o['b']) === 1 ? $o['b'][0] : '';
    $keys = $picked !== '' ? sw_su_available() : array_keys($r['groups']);
    foreach ($keys as $k) {
        $cur = $picked === $k;
        $g = $r['groups'][$k] ?? null;
        $h .= '<a data-su-link href="' . esc_url(sw_su_url($o, ['b' => [$k], 'seite' => 1])) . '"' . ($cur ? ' aria-current="true"' : '') . '>'
            . esc_html(SW_SU_GROUPS[$k][0]) . ($g && !$cur ? ' <span>' . count($g['items']) . ($g['more'] ? '+' : '') . '</span>' : '') . '</a>';
    }
    return $h . '</nav>';
}

/** Bereiche mit exaktem Namenstreffer (z. B. Gebiet „Westfall“, Gegenstand „Runenstoff“) zuerst, sonst feste Reihenfolge. */
function sw_su_rank_groups(array $groups, string $plain): array {
    $pq = sw_su_fold($plain);
    $order = array_flip(array_keys(SW_SU_GROUPS));
    $rank = [];
    foreach ($groups as $k => $g) {
        $rank[$k] = 0;
        foreach ($g['items'] as $it) if (sw_su_fold(trim($it['title'], '<>')) === $pq) { $rank[$k] = 1; break; }
    }
    uksort($groups, fn($a, $b) => ($rank[$b] <=> $rank[$a]) ?: ($order[$a] <=> $order[$b]));
    return $groups;
}

/** Sofort-Vorschläge für das Suchfeld in der Kopfzeile. */
function sw_su_render_quick(array $o): string {
    $o['modus'] = 'schnell';
    $o['seite'] = 1;
    $plain = sw_su_plain($o['q']);
    $all = '<a class="sw-ns-opt sw-ns-all" role="option" href="' . esc_url(sw_su_url(array_merge($o, ['modus' => '']))) . '"><span>'
        . ($o['q'] !== '' ? 'Alle Treffer für „' . esc_html($o['q']) . '“ · erweiterte Suche' : 'Erweiterte Suche mit Filtern') . '</span><span aria-hidden="true">→</span></a>';
    if (mb_strlen($plain) < SW_SU_MIN && !sw_su_id($o['q'])) return '<p class="sw-ns-hint">Mindestens ' . SW_SU_MIN . ' Zeichen …</p>' . $all;
    $r = sw_su_search($o);
    $r['groups'] = sw_su_rank_groups($r['groups'], $plain);
    $h = '';
    $shown = 0;
    foreach ($r['groups'] as $key => $g) {
        if ($shown >= 12) break;
        $h .= '<div class="sw-ns-g" role="group" aria-label="' . esc_attr($g['title']) . '"><div class="sw-ns-gt">' . esc_html($g['title'])
            . ($g['more'] ? '<a class="sw-ns-more" tabindex="-1" href="' . esc_url(sw_su_url(array_merge($o, ['modus' => '', 'b' => [$key]]))) . '">alle</a>' : '') . '</div>';
        foreach ($g['items'] as $it) {
            if ($shown++ >= 12 || $it['url'] === '') continue;
            $style = !empty($it['color']) ? ' style="color:' . esc_attr($it['color']) . '"' : '';
            $h .= '<a class="sw-ns-opt" role="option" href="' . esc_url(home_url($it['url'])) . '">' . ($it['icon'] ?? '')
                . '<span class="sw-ns-tx"><span class="sw-ns-t"' . $style . '>' . esc_html($it['title']) . '</span><span class="sw-ns-m">' . esc_html($it['meta']) . '</span></span></a>';
        }
        $h .= '</div>';
    }
    if ($h === '') {
        $h = '<p class="sw-ns-hint">Nichts gefunden zu „' . esc_html($o['q']) . '“.</p>';
        if ($r['suggest']) {
            $h .= '<div class="sw-ns-g" role="group" aria-label="Meintest du"><div class="sw-ns-gt">Meintest du …</div>';
            foreach (array_slice($r['suggest'], 0, 6) as $it) {
                $style = !empty($it['color']) ? ' style="color:' . esc_attr($it['color']) . '"' : '';
                $h .= '<a class="sw-ns-opt" role="option" href="' . esc_url(home_url($it['url'])) . '">' . ($it['icon'] ?? '')
                    . '<span class="sw-ns-tx"><span class="sw-ns-t"' . $style . '>' . esc_html($it['title']) . '</span><span class="sw-ns-m">' . esc_html($it['meta']) . '</span></span></a>';
            }
            $h .= '</div>';
        }
    }
    return $h . $all;
}

// ---------------------------------------------------------------- REST: /wp-json/sw/v1/suche?q=…
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/suche', [
        'methods' => 'GET',
        'permission_callback' => fn() => function_exists('sw_sw_on') && sw_sw_on('suche'),
        'callback' => function (WP_REST_Request $req) {
            $o = sw_su_opts($req->get_query_params());
            $html = $o['modus'] === 'schnell' ? sw_su_render_quick($o) : sw_su_render($o);
            $r = new WP_REST_Response(['q' => $o['q'], 'html' => $html, 'url' => sw_su_url($o)]);
            $r->header('Cache-Control', 'no-store');
            return $r;
        },
    ]);
});

// ---------------------------------------------------------------- Seite /suche/ mit erweiterter Suche
function sw_su_form(array $o): string {
    $open = sw_su_filters($o) || $o['b'] || $o['text'] || $o['sort'] !== 'relevanz';
    $nActive = count(sw_su_filters($o)) + ($o['b'] ? 1 : 0) + ($o['text'] ? 1 : 0) + ($o['sort'] !== 'relevanz' ? 1 : 0);
    $h = '<form class="sw-su-form sw-su-wide alignwide" method="get" action="' . esc_url(sw_su_page_url()) . '" role="search" data-sw-su>'
        . '<div class="sw-su-row"><label for="sw-su-q" class="screen-reader-text">Suchbegriff</label>'
        . '<input id="sw-su-q" type="search" name="q" value="' . esc_attr($o['q']) . '" maxlength="60" autocomplete="off" '
        . 'placeholder="Name, Gilde, Gegenstand, Gegner, Gebiet, Stichwort …" aria-describedby="sw-su-hint">'
        . '<button type="submit" class="wp-element-button">Suchen</button></div>'
        . '<details class="sw-su-adv"' . ($open ? ' open' : '') . '><summary>Erweiterte Suche'
        . '<span class="sw-su-adv-n" data-su-nactive>' . ($nActive ? $nActive . ' aktiv' : '') . '</span></summary><div class="sw-su-adv-body">';

    // Bereiche
    $h .= '<fieldset class="sw-su-fs"><legend>Bereiche <span class="sw-muted">– nichts gewählt = alle</span></legend><div class="sw-su-chips">';
    foreach (sw_su_available() as $k) {
        $h .= '<label class="sw-su-chip"><input type="checkbox" name="b[]" value="' . esc_attr($k) . '"' . (in_array($k, $o['b'], true) ? ' checked' : '') . '>'
            . '<span>' . esc_html(SW_SU_GROUPS[$k][0]) . '</span></label>';
    }
    $h .= '</div></fieldset>';

    // Stufe, Klasse, Fraktion, Zeitraum, Sortierung
    $sel = function (string $name, array $opts, $cur): string {
        $s = '<select name="' . esc_attr($name) . '">';
        foreach ($opts as $v => $l) $s .= '<option value="' . esc_attr((string) $v) . '"' . ((string) $v === (string) $cur ? ' selected' : '') . '>' . esc_html($l) . '</option>';
        return $s . '</select>';
    };
    $cls = ['0' => 'alle Klassen'];
    $dk = (function_exists('sw_wg_stand') && (int) sw_wg_stand()['stufe'] > 70);   // Todesritter erst mit Wrath of the Lich King (Höchststufe über 70)
    foreach (SW_SU_CLASS_ICON as $id => $x) if (isset(SW_P_CLASS[$id]) && ($id !== 6 || $dk || (int) $o['klasse'] === 6)) $cls[$id] = SW_P_CLASS[$id][0];
    $h .= '<div class="sw-su-grid">'
        . '<div class="sw-su-field"><span class="sw-su-lab">Stufe</span><span class="sw-su-range">'
        . '<input type="number" name="lv_von" min="1" max="80" inputmode="numeric" placeholder="von" aria-label="Stufe von" value="' . ($o['lv_von'] ?: '') . '">'
        . '<span aria-hidden="true">–</span><input type="number" name="lv_bis" min="1" max="80" inputmode="numeric" placeholder="bis" aria-label="Stufe bis" value="' . ($o['lv_bis'] ?: '') . '">'
        . '</span><small>Charaktere, Gegenstände, Quests, Gegner</small></div>'
        . '<label class="sw-su-field"><span class="sw-su-lab">Klasse</span>' . $sel('klasse', $cls, $o['klasse']) . '<small>Charaktere</small></label>'
        . '<label class="sw-su-field"><span class="sw-su-lab">Fraktion</span>' . $sel('fraktion', ['' => 'beide', 'a' => 'Allianz', 'h' => 'Horde'], $o['fraktion'])
        . '<small>Charaktere, Gilden</small></label>'
        . '<label class="sw-su-field"><span class="sw-su-lab">Zeitraum</span>' . $sel('zeit', ['0' => 'jederzeit'] + SW_SU_ZEIT, $o['zeit'])
        . '<small>Kurier, Neuigkeiten, Chronik</small></label>'
        . '<label class="sw-su-field"><span class="sw-su-lab">Sortierung</span>' . $sel('sort', SW_SU_SORT, $o['sort']) . '<small>in jedem Bereich</small></label>'
        . '</div>';

    // Qualität
    $qc = defined('SW_P_QUALITY') ? SW_P_QUALITY : [];
    $h .= '<fieldset class="sw-su-fs"><legend>Gegenstandsqualität <span class="sw-muted">– Gegenstände, Börse</span></legend><div class="sw-su-chips">';
    foreach (SW_SU_QNAME as $i => $l) {
        $h .= '<label class="sw-su-chip sw-su-q"><input type="checkbox" name="qual[]" value="' . $i . '"' . (in_array($i, $o['qual'], true) ? ' checked' : '') . '>'
            . '<span style="--q:' . esc_attr($qc[$i] ?? '#fff') . '">' . esc_html($l) . '</span></label>';
    }
    $h .= '</div></fieldset>';

    $h .= '<div class="sw-su-checks">'
        . '<label><input type="checkbox" name="text" value="1"' . ($o['text'] ? ' checked' : '') . '> Auch in Quest-, Gegner- und Gegenstandstexten suchen</label>'
        . '<label><input type="checkbox" name="ah" value="1"' . ($o['ah'] ? ' checked' : '') . '> Nur Waren, die gerade im Auktionshaus liegen</label></div>'
        . '<p class="sw-muted sw-su-syntax">Tipps: mehrere Wörter – alle müssen vorkommen · <code>"genaue Wortfolge"</code> in Anführungszeichen · '
        . '<code>#4306</code> sucht nach der ID eines Gegenstands, einer Quest oder eines Gegners · <kbd>/</kbd> springt von überall ins Suchfeld oben.</p>'
        . '<div class="sw-su-actions"><button type="submit" class="wp-element-button">Filter anwenden</button>'
        . '<a class="sw-su-reset" data-su-reset href="' . esc_url(sw_su_url(sw_su_opts(['q' => $o['q']]))) . '">Filter zurücksetzen</a></div>'
        . '</div></details><input type="hidden" name="seite" value="' . (int) $o['seite'] . '"></form>';
    return $h;
}

function sw_su_enqueue(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (is_readable(get_stylesheet_directory() . '/features/suche.css')) wp_enqueue_style('sw-suche', sw_sw_asset('suche.css'), [], null);
    if (is_readable(get_stylesheet_directory() . '/features/navsuche.js')) {
        wp_enqueue_script('sw-navsuche', sw_sw_asset('navsuche.js'), [], null, ['in_footer' => true, 'strategy' => 'defer']);
        wp_localize_script('sw-navsuche', 'SW_NS', ['rest' => rest_url('sw/v1/suche'), 'min' => SW_SU_MIN, 'page' => sw_su_page_url(),
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '']);
    }
}

// Kopfzeile: Suchfeld auf jeder Seite (Stil + Skript früh laden, damit nichts springt)
add_action('wp_enqueue_scripts', function () {
    if (function_exists('sw_sw_on') && sw_sw_on('suche')) sw_su_enqueue();
});

add_shortcode('sw_navsuche', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('suche')) return '';
    sw_su_enqueue();
    $q = is_page(SW_SW_FEATURES['suche'][3] ?? 'suche') ? sw_su_norm((string) wp_unslash($_GET['q'] ?? '')) : '';
    $lupe = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.5" fill="none" stroke="currentColor" stroke-width="2"/>'
        . '<path d="M15.5 15.5 21 21" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>';
    return '<div class="sw-ns" data-sw-ns>'
        . '<button type="button" class="sw-ns-toggle" aria-label="Suche öffnen" aria-expanded="false" data-sw-ns-toggle>' . $lupe . '</button>'
        . '<form class="sw-ns-form" role="search" method="get" action="' . esc_url(sw_su_page_url()) . '">'
        . '<label for="sw-ns-q" class="screen-reader-text">Website durchsuchen</label>' . $lupe
        . '<input id="sw-ns-q" type="search" name="q" value="' . esc_attr($q) . '" placeholder="Suchen …" maxlength="60" autocomplete="off" spellcheck="false" '
        . 'role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="sw-ns-pop">'
        . '<kbd class="sw-ns-key" aria-hidden="true">/</kbd></form>'
        . '<div class="sw-ns-pop" id="sw-ns-pop" role="listbox" aria-label="Suchvorschläge" hidden></div></div>';
});

add_shortcode('sw_suche', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('suche')) return '';
    $o = sw_su_opts(wp_unslash($_GET));
    sw_su_enqueue();
    if (is_readable(get_stylesheet_directory() . '/features/suche.js')) {
        wp_enqueue_script('sw-suche', sw_sw_asset('suche.js'), [], null, ['in_footer' => true, 'strategy' => 'defer']);
        wp_localize_script('sw-suche', 'SW_SU', ['rest' => rest_url('sw/v1/suche'), 'min' => SW_SU_MIN,
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '']);
    }
    $avail = array_map(fn($k) => SW_SU_GROUPS[$k][0], sw_su_available());
    return sw_su_form($o)
        . '<p id="sw-su-hint" class="sw-muted sw-su-hint sw-su-wide alignwide">Durchsucht ' . esc_html(implode(', ', array_slice($avail, 0, -1)) . ' und ' . end($avail)) . '.</p>'
        . '<div class="sw-su-result sw-su-wide alignwide" data-sw-su-result aria-live="polite">' . ($o['q'] !== '' ? sw_su_render($o) : '') . '</div>';
});
