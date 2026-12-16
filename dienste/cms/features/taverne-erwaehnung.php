<?php
/*
 * Taverne – Erwähnen, Verlinken und Antworten wie in Confluence (SW-128, Epic SW-67).
 *   - Im Textfeld öffnet „@“ eine Vorschlagsliste mit Personen: zuerst die Leute aus dem Thema, dann Bot-Spieler (Main + Twinks),
 *     Menschen (Tavernenname) und Helden (SW-73). „#“ öffnet „Verlinken“: Kalender-Termine, Gegenstände, Gegner, Quests, Gebiete,
 *     Gilden, Charaktere, Taverne-Themen, Kurier, Wissen, Seiten – dazu ein Datum. Werkzeugleiste über dem Feld (JS:
 *     theme-sw/features/taverne-erw.js). REST GET sw/v1/taverne/vorschlag?art=leute|dinge&q=&b=&thema=.
 *   - Im Textfeld stehen lesbare Marken: @Name, @[Name mit Leerzeichen], [[Titel]], [[d:2026-12-03]]. Die Ziele der [[Titel]]
 *     schickt das Formular als JSON im Feld „refs“ mit; fehlt eins (Entwurf nach Fehler), sucht der Server den Titel selbst.
 *     Gespeichert wird HTML: <a class="sw-tav-at" href="/charakter/…">@Name</a> (Bot/Held), <span class="sw-tav-at" data-uid>
 *     (Mensch), <a class="sw-tav-ref" data-k href="/…">Titel</a>, <time class="sw-tav-ref" data-k="datum">. wp_strip_all_tags
 *     ergibt weiter „@Name“ bzw. „Titel“ – Bot-Auswahl (SW-69), Prompts, Suche, Belauscht, Discord bleiben unverändert.
 *   - Anzeige: Marken als farbige Chips (sw_tav_er_anzeigen); auch einfache „@Name“ in Bot-Texten und älteren Beiträgen werden
 *     erkannt. Wer selbst erwähnt ist, sieht seine Marke hervorgehoben.
 *   - Benachrichtigung: erwähnte Menschen (auch über ihren Helden) bekommen einen Eintrag (User-Meta sw_tav_erw): Kasten
 *     „Du wurdest erwähnt“ in der Taverne, Zähler im Kontomenü, Kachel „Erwähnungen“. Gelesen, sobald das Thema geöffnet wird.
 *   - „Antworten“ an jedem Beitrag: wie Zitieren, aber nur eine kurze Zeile „↪ an X“ (Kommentar-Meta sw_tav_zitat_kurz) und
 *     @Autor vorbelegt. Bot-Spieler antworten darauf wie auf ein Zitat (taverne-spieler.php).
 */
defined('ABSPATH') || exit;

// Bereiche der #-Liste: Schlüssel => [Reiter, Symbol]; die Schlüssel außer termin/datum sind Suchbereiche (features/suche.php)
const SW_TAV_ER_DINGE = [
    'termin' => ['Termine', '📅'], 'items' => ['Gegenstände', '🗡'], 'npcs' => ['Gegner & NPCs', '👹'], 'quests' => ['Quests', '❗'],
    'gebiete' => ['Gebiete', '🗺'], 'gilden' => ['Gilden', '🛡'], 'chars' => ['Charaktere', '👤'], 'taverne' => ['Taverne', '🍺'],
    'zeitung' => ['Kurier', '📰'], 'wissen' => ['Wissen', '📖'], 'boerse' => ['Börse', '💰'], 'seiten' => ['Website', '🔗'],
    'news' => ['Neuigkeiten', '📣'], 'chronik' => ['Chronik', '📜'], 'datum' => ['Datum', '🗓'],
];
const SW_TAV_ER_MAX = 50;   // Einträge je Nutzer

// ================================================================ Personen
/** Marke für eine Person: @Name, mit Leerzeichen/Bindestrich @[Name]. */
function sw_tav_er_marke(string $name): string {
    return preg_match("/^[\p{L}][\p{L}'’]*$/u", $name) ? '@' . $name : '@[' . $name . ']';
}

/**
 * Alle bekannten Personen der Taverne: kleingeschriebener Name => [name, typ bot|mensch|held, uid, url, class, sub, main].
 * Bot-Spieler mit allen Charakteren, Menschen mit Tavernennamen, Helden, die schon in der Taverne geschrieben haben, dazu die
 * Bewohner der alten Taverne (sw_tav_bot). 10 Minuten zwischengespeichert.
 */
function sw_tav_er_leute(): array {
    static $m = null;
    if ($m !== null) return $m;
    $c = get_transient('sw_tav_er_leute');
    if (is_array($c)) return $m = $c;
    global $wpdb;
    $m = [];
    $add = function (string $name, array $x) use (&$m) {
        $k = mb_strtolower(trim($name));
        if ($k === '' || isset($m[$k])) return;
        $m[$k] = $x + ['name' => $name, 'uid' => 0, 'url' => '', 'class' => 0, 'sub' => '', 'main' => ''];
    };
    // Helden zuerst (gehören einem Menschen → Benachrichtigung), danach Menschen, dann Bots
    foreach ($wpdb->get_results("SELECT m.meta_value n, MAX(c.user_id) uid, MAX(k.meta_value) cl FROM {$wpdb->commentmeta} m
        JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id LEFT JOIN {$wpdb->commentmeta} k ON k.comment_id = m.comment_id AND k.meta_key = 'sw_tav_held_class'
        WHERE m.meta_key = 'sw_tav_held_name' AND c.user_id > 0 GROUP BY m.meta_value
        UNION SELECT m.meta_value n, MAX(p.post_author) uid, MAX(k.meta_value) cl FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
        LEFT JOIN {$wpdb->postmeta} k ON k.post_id = m.post_id AND k.meta_key = 'sw_tav_held_class'
        WHERE m.meta_key = 'sw_tav_held_name' AND p.post_type = 'sw_taverne' GROUP BY m.meta_value") as $r) {
        $add((string) $r->n, ['typ' => 'held', 'uid' => (int) $r->uid, 'class' => (int) $r->cl, 'url' => '/charakter/' . rawurlencode((string) $r->n) . '/',
            'sub' => 'Held von ' . sw_tav_user_name((int) $r->uid)]);
    }
    $uids = array_map('intval', $wpdb->get_col("SELECT DISTINCT c.user_id FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
        WHERE p.post_type = 'sw_taverne' AND c.user_id > 0 UNION SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'sw_taverne' AND post_author > 0
        UNION SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'sw_tav_name' AND meta_value <> ''"));
    foreach (array_unique($uids) as $uid) {
        $n = sw_tav_user_name($uid);
        if ($n !== '') $add($n, ['typ' => 'mensch', 'uid' => $uid, 'sub' => 'Spieler in der Taverne']);
    }
    if (function_exists('sw_tav_sp_an') && sw_tav_sp_an() && function_exists('sw_tav_sp_konten')) {
        foreach (sw_tav_sp_konten() as $k) {
            $main = $k['chars'][0]['name'];
            foreach ($k['chars'] as $i => $ch) {
                $add($ch['name'], ['typ' => 'bot', 'class' => (int) $ch['class'], 'url' => '/charakter/' . rawurlencode($ch['name']) . '/', 'main' => $main,
                    'sub' => trim($ch['level'] . ' ' . sw_tav_sp_klasse((int) $ch['class'])) . ($i ? ' · Twink von ' . $main : ' · Main') . ' · Bot-Spieler']);
            }
        }
    }
    foreach ($wpdb->get_results("SELECT m.meta_value n, MAX(k.meta_value) cl FROM {$wpdb->commentmeta} m
        LEFT JOIN {$wpdb->commentmeta} k ON k.comment_id = m.comment_id AND k.meta_key = 'sw_tav_bot_class'
        WHERE m.meta_key = 'sw_tav_bot' AND m.meta_value <> '' GROUP BY m.meta_value ORDER BY MAX(m.meta_id) DESC LIMIT 500") as $r) {
        $add((string) $r->n, ['typ' => 'bot', 'class' => (int) $r->cl, 'url' => '/charakter/' . rawurlencode((string) $r->n) . '/', 'sub' => 'Stammgast (Bot)']);
    }
    set_transient('sw_tav_er_leute', $m, 10 * MINUTE_IN_SECONDS);
    return $m;
}

// neuer Tavernenname → Liste neu aufbauen
foreach (['added_user_meta', 'updated_user_meta'] as $h) add_action($h, function ($mid, $uid, $key) {
    if ($key === 'sw_tav_name') delete_transient('sw_tav_er_leute');
}, 10, 3);
add_action('profile_update', fn() => delete_transient('sw_tav_er_leute'));

function sw_tav_er_person(string $name): ?array {
    return sw_tav_er_leute()[mb_strtolower(trim($name))] ?? null;
}

/** Namen der Leute, die in einem Thema schreiben (neueste zuerst). */
function sw_tav_er_im_thema(int $thema): array {
    $p = $thema ? get_post($thema) : null;
    if (!$p || $p->post_type !== 'sw_taverne') return [];
    $n = [];
    foreach (array_reverse(get_comments(['post_id' => $thema, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC', 'number' => 300])) as $c) {
        $n[] = (string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true) ?: sw_tav_comment_author($c);
    }
    $n[] = (string) get_post_meta($thema, 'sw_tav_held_name', true) ?: sw_tav_post_author($p);
    return array_values(array_unique(array_filter($n)));
}

function sw_tav_er_fold(string $s): string {
    return function_exists('sw_su_fold') ? sw_su_fold(mb_strtolower($s)) : mb_strtolower(remove_accents($s));
}

/** Vorschläge für @: [t, s, k, c, ins, url]. */
function sw_tav_er_vorschlag_leute(string $q, int $thema, int $lim = 8): array {
    $leute = sw_tav_er_leute();
    $q = sw_tav_er_fold(trim($q, " @[]"));
    $farbe = fn(array $p) => defined('SW_P_CLASS') && $p['class'] ? (SW_P_CLASS[$p['class']][1] ?? '') : '';
    $eintrag = fn(array $p, bool $hier) => ['t' => $p['name'], 's' => ($hier ? 'schreibt hier · ' : '') . $p['sub'], 'k' => $p['typ'], 'c' => $farbe($p),
        'ins' => sw_tav_er_marke($p['name']), 'url' => $p['url']];
    $ich = function_exists('sw_tav_user_name') ? mb_strtolower(sw_tav_user_name(get_current_user_id())) : '';
    $out = [];
    $seen = [$ich => true];
    foreach (sw_tav_er_im_thema($thema) as $n) {   // Leute aus dem Thema zuerst (auch ohne Eintrag: alter Bewohner-Name)
        $k = mb_strtolower($n);
        if (isset($seen[$k]) || ($q !== '' && !str_contains(sw_tav_er_fold($n), $q))) continue;
        $seen[$k] = true;
        $out[] = $eintrag($leute[$k] ?? ['name' => $n, 'typ' => 'bot', 'class' => 0, 'url' => '', 'sub' => ''], true);
    }
    $vorn = [];
    $mitte = [];
    foreach ($leute as $k => $p) {
        if (isset($seen[$k])) continue;
        $f = sw_tav_er_fold($p['name']);
        if ($q === '') { if ($p['typ'] !== 'bot' || $p['main'] === $p['name']) $mitte[] = $p; continue; }
        if (str_starts_with($f, $q)) $vorn[] = $p;
        elseif (mb_strlen($q) >= 2 && str_contains($f, $q)) $mitte[] = $p;
        if (count($vorn) >= $lim) break;
    }
    // Menschen und Helden vor Bots, dann kürzere Namen
    $sort = fn($a, $b) => [$a['typ'] === 'bot', mb_strlen($a['name'])] <=> [$b['typ'] === 'bot', mb_strlen($b['name'])];
    usort($vorn, $sort);
    if ($q === '') shuffle($mitte); else usort($mitte, $sort);
    foreach (array_merge($vorn, $mitte) as $p) $out[] = $eintrag($p, false);
    return array_slice($out, 0, $lim);
}

// ================================================================ Dinge
/** Termine aus dem Ereignis-Kalender (laufende und die nächsten neun, wie auf /kalender/). */
function sw_tav_er_termine(string $q, int $lim = 8): array {
    if (!function_exists('sw_kal_termine')) return [];
    $t = sw_kal_termine();
    $q = sw_tav_er_fold($q);
    $out = [];
    $seen = [];
    foreach ([[$t['running'], true], [array_slice($t['next'], 0, 9), false]] as [$liste, $live]) {
        foreach ($liste as $e) {
            $name = (string) $e['name'];
            if (isset($seen[$name]) || ($q !== '' && !str_contains(sw_tav_er_fold($name), $q))) continue;
            $seen[$name] = true;
            $wann = $live ? 'läuft bis ' . wp_date('D, j. M, H:i', (int) $e['to']) : wp_date('D, j. M, H:i', (int) $e['from']);
            $out[] = ['t' => $name, 's' => $wann, 'k' => 'termin', 'c' => '', 'i' => SW_TAV_ER_DINGE['termin'][1],
                'ins' => $name . ' (' . ($live ? 'bis ' . wp_date('j. M', (int) $e['to']) : wp_date('j. M', (int) $e['from'])) . ')',
                'url' => !empty($e['link']) ? wp_make_link_relative((string) $e['link']) : '/kalender/#' . sw_kal_anker($name)];
        }
    }
    return array_slice($out, 0, $lim);
}

/** Vorschläge für #: Termine + Website-Suche. $b = ein Bereich aus SW_TAV_ER_DINGE oder '' (alle). */
function sw_tav_er_vorschlag_dinge(string $q, string $b = '', int $lim = 10): array {
    $q = trim($q);
    $out = [];
    if ($b === '' || $b === 'termin') $out = sw_tav_er_termine($q, $b === 'termin' ? $lim : 4);
    if ($b === 'termin' || $b === 'datum' || !function_exists('sw_su_search') || mb_strlen($q) < SW_SU_MIN) return array_slice($out, 0, $lim);
    $o = sw_su_opts(['q' => $q, 'b' => $b !== '' ? [$b] : [], 'modus' => $b !== '' ? '' : 'schnell']);
    foreach (sw_su_search($o)['groups'] as $key => $g) {
        foreach ($g['items'] as $it) {
            if (empty($it['url'])) continue;
            $t = trim(str_replace(['<', '>'], '', wp_strip_all_tags((string) $it['title'])));   // Gilden heißen „<Name>“
            $out[] = ['t' => $t, 's' => trim(($b === '' ? SW_TAV_ER_DINGE[$key][0] ?? $g['title'] : '') . (($it['meta'] ?? '') !== '' ? ' · ' . $it['meta'] : ''), ' ·'),
                'k' => $key, 'c' => (string) ($it['color'] ?? ''), 'i' => (string) ($it['icon'] ?? '') ?: (SW_TAV_ER_DINGE[$key][1] ?? '🔗'),
                'ins' => $t, 'url' => (string) $it['url']];
        }
    }
    return array_slice($out, 0, $lim);
}

/** Ein [[Titel]] ohne mitgeschicktes Ziel: genau dieser Titel in Terminen oder der Suche, sonst null. */
function sw_tav_er_finden(string $titel): ?array {
    $f = sw_tav_er_fold($titel);
    $kurz = sw_tav_er_fold(preg_replace('/\s*\([^)]*\)$/u', '', $titel));   // „Dunkelmond-Jahrmarkt (2. Dez.)“
    foreach (sw_tav_er_vorschlag_dinge($kurz, '', 30) as $x) {
        if (sw_tav_er_fold($x['t']) === $f || sw_tav_er_fold($x['t']) === $kurz) return ['k' => $x['k'], 'u' => $x['url'], 'c' => $x['c']];
    }
    return null;
}

// ================================================================ Speichern
/** Relativer Pfad dieser Website? (keine fremden Ziele, kein „//host“, kein javascript:) */
function sw_tav_er_pfad_ok(string $u): bool {
    return (bool) preg_match('~^/(?!/)[^\s"\'<>\\\\]{0,300}$~', $u);
}

function sw_tav_er_farbe_ok(string $c): string {
    return preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) ? $c : '';
}

/** Wendet $fn auf alle Textstücke außerhalb von Tags und außerhalb von <a>/<time>/<span class="sw-tav-at"> an. */
function sw_tav_er_im_text(string $html, callable $fn): string {
    $teile = preg_split('~(<[^>]+>)~u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $tief = 0;
    foreach ($teile as $i => $t) {
        if ($t !== '' && $t[0] === '<') {
            if (preg_match('~^<(a|time)[\s>]|^<span[^>]*sw-tav-at~i', $t)) $tief++;
            elseif ($tief && preg_match('~^</(a|time|span)>~i', $t)) $tief--;
            continue;
        }
        if (!$tief && $t !== '') $teile[$i] = $fn($t);
    }
    return implode('', $teile);
}

/** HTML einer Personen-Marke. */
function sw_tav_er_at_html(array $p): string {
    $txt = esc_html('@' . $p['name']);
    if ($p['typ'] === 'mensch') return '<span class="sw-tav-at" data-uid="' . (int) $p['uid'] . '">' . $txt . '</span>';
    if ($p['url'] === '') return '<span class="sw-tav-at">' . $txt . '</span>';
    return '<a class="sw-tav-at" href="' . esc_attr($p['url']) . '">' . $txt . '</a>';
}

/** Regex für @Name und @[Name mit Leerzeichen] (Name 2–24 Zeichen), nur nach Anfang/Leerraum/Klammer/Satzzeichen. */
const SW_TAV_ER_AT_RE = "/(?<![\p{L}\p{N}@])@(?:\[([\p{L}][\p{L} '’\-]{0,22}[\p{L}])\]|([\p{L}][\p{L}'’]{1,23}))/u";

/** Wandelt @-Marken in Text um (nur bekannte Personen). */
function sw_tav_er_at_umwandeln(string $text): string {
    return (string) preg_replace_callback(SW_TAV_ER_AT_RE, function ($m) {
        $name = html_entity_decode(($m[1] ?? '') !== '' ? $m[1] : $m[2], ENT_QUOTES);
        $p = sw_tav_er_person($name);
        if (!$p && ($m[1] ?? '') === '') {   // „@Grimbart,“ – Apostroph am Ende gehört nicht zum Namen
            $p = sw_tav_er_person(rtrim($name, "'’"));
        }
        if ($p) return sw_tav_er_at_html($p);
        return ($m[1] ?? '') !== '' ? '@' . $m[1] : $m[0];   // unbekannt: @[Max Muster] → @Max Muster
    }, $text);
}

/** Datum als <time>. */
function sw_tav_er_datum_html(string $ymd): string {
    $ts = strtotime($ymd . ' 12:00:00');
    if (!$ts || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) return esc_html($ymd);
    $txt = wp_date(wp_date('Y', $ts) === wp_date('Y') ? 'D, j. F' : 'D, j. F Y', $ts, wp_timezone());   // im laufenden Jahr ohne Jahreszahl
    return '<time class="sw-tav-ref" data-k="datum" datetime="' . esc_attr($ymd) . '">' . esc_html($txt) . '</time>';
}

/**
 * Beim Speichern (nach sw_tav_kses): Marken im Text → HTML. $refs = JSON {"Titel": {"k": …, "u": "/…", "c": "#…"}} aus dem Formular.
 * Höchstens 20 Verlinkungen je Beitrag; was nicht aufgelöst werden kann, bleibt als Text (ohne Klammern).
 */
function sw_tav_er_speichern(string $text, string $refs = ''): string {
    $map = [];
    $j = json_decode($refs, true);
    if (is_array($j)) {
        foreach (array_slice($j, 0, 40, true) as $t => $r) {
            if (!is_array($r) || !sw_tav_er_pfad_ok((string) ($r['u'] ?? ''))) continue;
            $map[sw_tav_er_fold(trim((string) $t))] = ['k' => sanitize_key((string) ($r['k'] ?? '')), 'u' => (string) $r['u'], 'c' => sw_tav_er_farbe_ok((string) ($r['c'] ?? ''))];
        }
    }
    $n = 0;
    return sw_tav_er_im_text($text, function (string $t) use ($map, &$n) {
        $t = (string) preg_replace_callback('/\[\[d:(\d{4}-\d{2}-\d{2})\]\]/u', fn($m) => sw_tav_er_datum_html($m[1]), $t);
        $t = (string) preg_replace_callback('/\[\[([^\[\]|<>\n]{2,90})\]\]/u', function ($m) use ($map, &$n) {
            $titel = trim(html_entity_decode($m[1], ENT_QUOTES));
            $r = $map[sw_tav_er_fold($titel)] ?? null;
            if (!$r && $n < 20) $r = sw_tav_er_finden($titel);
            if (!$r || ++$n > 20) return esc_html($titel);
            $k = isset(SW_TAV_ER_DINGE[$r['k']]) ? $r['k'] : 'seiten';
            return '<a class="sw-tav-ref" data-k="' . esc_attr($k) . '"' . ($r['c'] !== '' ? ' data-c="' . esc_attr($r['c']) . '"' : '')
                . ' href="' . esc_attr($r['u']) . '">' . esc_html($titel) . '</a>';
        }, $t);
        return sw_tav_er_at_umwandeln($t);
    });
}

/**
 * kses-Nachlauf (wird von sw_tav_kses aufgerufen): <a> nur mit relativem Ziel und unseren Klassen, sonst bleibt nur der Text;
 * <span>/<time> nur als unsere Marken.
 */
function sw_tav_er_kses(string $t): string {
    $t = (string) preg_replace_callback('~<a\b([^>]*)>(.*?)</a>~is', function ($m) {
        $href = preg_match('~\bhref="([^"]*)"~', $m[1], $h) ? html_entity_decode($h[1], ENT_QUOTES) : '';
        $cls = preg_match('~\bclass="(sw-tav-(?:at|ref))"~', $m[1], $c) ? $c[1] : '';
        if ($cls === '' || !sw_tav_er_pfad_ok($href)) return $m[2];
        $k = preg_match('~\bdata-k="([a-z]+)"~', $m[1], $x) && isset(SW_TAV_ER_DINGE[$x[1]]) ? ' data-k="' . $x[1] . '"' : '';
        $col = preg_match('~\bdata-c="(#[0-9a-fA-F]{3,8})"~', $m[1], $x) ? ' data-c="' . $x[1] . '"' : '';
        return '<a class="' . $cls . '"' . $k . $col . ' href="' . esc_attr($href) . '">' . $m[2] . '</a>';
    }, $t);
    $t = (string) preg_replace_callback('~<span\b([^>]*)>(.*?)</span>~is', function ($m) {
        if (!preg_match('~\bclass="sw-tav-at"~', $m[1])) return $m[2];
        return '<span class="sw-tav-at"' . (preg_match('~\bdata-uid="(\d+)"~', $m[1], $u) ? ' data-uid="' . (int) $u[1] . '"' : '') . '>' . $m[2] . '</span>';
    }, $t);
    return (string) preg_replace_callback('~<time\b([^>]*)>(.*?)</time>~is', function ($m) {
        if (!preg_match('~\bdatetime="(\d{4}-\d{2}-\d{2})"~', $m[1], $d)) return $m[2];
        return '<time class="sw-tav-ref" data-k="datum" datetime="' . $d[1] . '">' . $m[2] . '</time>';
    }, $t);
}

// ================================================================ Anzeige
/**
 * Fertiges Beitrags-HTML (nach esc_html bzw. sw_tav_kses): einfache @Name zu Marken, eigene Erwähnung hervorheben,
 * Farbe der Gegenstände setzen, Symbol vor Verlinkungen.
 */
function sw_tav_er_anzeigen(string $html): string {
    if (!str_contains($html, '@') && !str_contains($html, 'sw-tav-ref')) return $html;
    if (str_contains($html, '@')) $html = sw_tav_er_im_text($html, 'sw_tav_er_at_umwandeln');
    $uid = get_current_user_id();
    if ($uid) {
        $html = (string) preg_replace_callback('~<(a|span) class="sw-tav-at"([^>]*)>@([^<]+)</\1>~u', function ($m) use ($uid) {
            $ich = preg_match('~data-uid="(\d+)"~', $m[2], $u) ? (int) $u[1] === $uid : (int) (sw_tav_er_person(html_entity_decode($m[3], ENT_QUOTES))['uid'] ?? 0) === $uid;
            return $ich ? '<' . $m[1] . ' class="sw-tav-at is-ich" title="Du bist gemeint"' . $m[2] . '>@' . $m[3] . '</' . $m[1] . '>' : $m[0];
        }, $html);
    }
    return (string) preg_replace_callback('~<(a|time) class="sw-tav-ref" data-k="([a-z]+)"([^>]*)>~', function ($m) {
        $sym = SW_TAV_ER_DINGE[$m[2]][1] ?? '🔗';
        $col = preg_match('~data-c="(#[0-9a-fA-F]{3,8})"~', $m[3], $c) ? ' style="color:' . $c[1] . '"' : '';
        $tip = SW_TAV_ER_DINGE[$m[2]][0] ?? '';
        return '<' . $m[1] . ' class="sw-tav-ref" data-k="' . $m[2] . '"' . $m[3] . $col . ($m[1] === 'a' ? ' title="' . esc_attr($tip) . '"' : '')
            . '><span class="sw-tav-ref-i" aria-hidden="true">' . $sym . '</span>';
    }, $html);
}

/** Kurze Zeile „↪ an X“ statt Zitatkasten (Antworten-Knopf). */
function sw_tav_er_auf_html(WP_Comment $zc): string {
    $n = (string) get_comment_meta($zc->comment_ID, 'sw_tav_held_name', true) ?: sw_tav_comment_author($zc);
    return '<p class="sw-tav-auf"><span aria-hidden="true">↪</span> Antwort an <a href="#antwort-' . (int) $zc->comment_ID . '">' . esc_html($n) . '</a></p>';
}

/** „Antworten“-Knopf (an Antworten mit Kommentar-ID, am Eröffnungsbeitrag ohne). */
function sw_tav_er_knopf(string $autor, int $cid = 0): string {
    if (!is_user_logged_in()) return '';
    return '<button type="button" class="sw-tav-antw" data-id="' . $cid . '" data-autor="' . esc_attr($autor) . '" data-marke="' . esc_attr(sw_tav_er_marke($autor)) . '">Antworten</button>';
}

// ================================================================ Benachrichtigen
/** Menschen (uid), die in diesem HTML erwähnt sind – direkt (data-uid) oder über ihren Helden. */
function sw_tav_er_erwaehnte(string $html): array {
    $uids = [];
    if (preg_match_all('~data-uid="(\d+)"~', $html, $m)) foreach ($m[1] as $u) $uids[] = (int) $u;
    if (preg_match_all(SW_TAV_ER_AT_RE, html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES), $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $p = sw_tav_er_person(($x[1] ?? '') !== '' ? $x[1] : $x[2]);
            if ($p && $p['uid']) $uids[] = (int) $p['uid'];
        }
    }
    return array_values(array_unique(array_filter($uids)));
}

/**
 * Trägt die Erwähnung bei den Erwähnten ein (nicht beim Schreiber selbst). $an = Mensch, dessen Beitrag beantwortet wurde
 * („Antworten“/Zitat, auch durch Bot-Spieler) – bekommt einen Eintrag mit a = 1 („antwortet dir“), auch ohne @.
 */
function sw_tav_er_melden(int $thema, int $cid, string $html, int $von, int $an = 0): void {
    $uids = sw_tav_er_erwaehnte($html);
    if ($an && !in_array($an, $uids, true)) $uids[] = $an;
    foreach ($uids as $uid) {
        if ($uid === $von || !get_userdata($uid)) continue;
        $l = get_user_meta($uid, 'sw_tav_erw', true);
        $l = is_array($l) ? $l : [];
        foreach ($l as $e) if ((int) $e['t'] === $thema && (int) $e['c'] === $cid) continue 2;
        array_unshift($l, ['t' => $thema, 'c' => $cid, 'z' => time(), 'g' => 0, 'a' => $uid === $an ? 1 : 0]);
        update_user_meta($uid, 'sw_tav_erw', array_slice($l, 0, SW_TAV_ER_MAX));
        // SW-710: Direktnachricht im Schankraum (features/schankraum-post.php, eigener Schalter)
        $c = $cid ? get_comment($cid) : null;
        do_action('sw_benachrichtigung', $uid, $uid === $an ? 'taverne_antwort' : 'taverne_erwaehnung', ['thema' => $thema, 'kommentar' => $cid,
            'wer' => $c ? (string) $c->comment_author : (string) get_the_author_meta('display_name', (int) get_post_field('post_author', $thema)),
            'schluessel' => 'k:' . ($cid ?: 't' . $thema)]);
    }
}

add_action('wp_insert_comment', function ($id, $c) {
    if (!$c instanceof WP_Comment || $c->comment_approved !== '1' || get_post_type((int) $c->comment_post_ID) !== 'sw_taverne') return;
    // Antwort auf einen Beitrag: Zitat-Meta steht schon (wp_insert_comment legt comment_meta vor dieser Aktion an); bei Menschen
    // setzt sw_tav_handle sie erst danach → dort meldet sw_tav_er_antwort_melden nach.
    $z = (int) get_comment_meta((int) $id, 'sw_tav_zitat', true);
    $zc = $z ? get_comment($z) : null;
    sw_tav_er_melden((int) $c->comment_post_ID, (int) $id, (string) $c->comment_content, (int) $c->user_id, $zc ? (int) $zc->user_id : 0);
}, 20, 2);

/** Nach dem Speichern einer Menschen-Antwort mit Zitat/„Antworten“ (Meta kommt nach wp_insert_comment). */
function sw_tav_er_antwort_melden(int $cid): void {
    $c = get_comment($cid);
    $z = (int) get_comment_meta($cid, 'sw_tav_zitat', true);
    if (!$c || !$z || !($zc = get_comment($z)) || !(int) $zc->user_id) return;
    sw_tav_er_melden((int) $c->comment_post_ID, $cid, '', (int) $c->user_id, (int) $zc->user_id);
}

/**
 * SW-128: Bot-Spieler sprechen Menschen mit @Name an. Namen von Menschen aus dem Thema werden im Antworttext zu @Name
 * (erstes Vorkommen); antwortet der Bot auf den Beitrag eines Menschen und sitzen mindestens drei am Tisch, steht @Name vorn,
 * falls der Name nicht schon vorkommt. Gibt [Text, Kommentar-Meta] zurück – Meta sw_tav_zitat/_kurz („↪ Antwort an X“
 * und Benachrichtigung), wenn der neueste Beitrag von einem Menschen ist.
 */
function sw_tav_er_bot_an(string $text, WP_Post $post, array $comments): array {
    $wer = fn(WP_Comment $c) => (string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true) ?: sw_tav_comment_author($c);
    $opMensch = (int) $post->post_author > 0 && (string) get_post_meta($post->ID, 'sw_tav_bot', true) === '';
    $opName = (string) get_post_meta($post->ID, 'sw_tav_held_name', true) ?: sw_tav_post_author($post);
    $menschen = $opMensch ? [$opName] : [];
    $alle = [$opName];
    foreach ($comments as $c) {
        $alle[] = $wer($c);
        if ((int) $c->user_id > 0) $menschen[] = $wer($c);
    }
    $menschen = array_values(array_unique(array_filter($menschen, fn($n) => $n !== '' && $n !== 'Ein Wanderer')));
    $last = $comments ? end($comments) : null;
    $ziel = '';
    $meta = [];
    if ($last && (int) $last->user_id > 0) {
        $ziel = $wer($last);
        $meta = ['sw_tav_zitat' => (int) $last->comment_ID, 'sw_tav_zitat_kurz' => 1];
    } elseif (!$comments && $opMensch) {
        $ziel = $opName;
    }
    // Namen im Text → @Name (längere zuerst, nur ganze Wörter, nicht schon mit @)
    usort($menschen, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($menschen as $n) {
        if (str_contains($text, sw_tav_er_marke($n))) continue;
        $text = (string) preg_replace('/(?<![@\p{L}\[])' . preg_quote($n, '/') . '(?![\p{L}\]])/u', sw_tav_er_marke($n), $text, 1);
    }
    $marke = $ziel !== '' ? sw_tav_er_marke($ziel) : '';
    if ($marke !== '' && !str_contains($text, $marke) && count(array_unique($alle)) >= 3) $text = $marke . ' ' . $text;
    return [$text, $meta];
}
add_action('wp_insert_post', function ($id, $p, $update) {
    if ($update || !$p instanceof WP_Post || $p->post_type !== 'sw_taverne' || $p->post_status !== 'publish') return;
    sw_tav_er_melden((int) $id, 0, (string) $p->post_content, (int) $p->post_author);
}, 20, 3);

/** Erwähnungen eines Nutzers (neueste zuerst), nur noch vorhandene Beiträge. */
function sw_tav_er_liste(int $uid): array {
    $l = $uid ? get_user_meta($uid, 'sw_tav_erw', true) : [];
    return array_values(array_filter(is_array($l) ? $l : [], fn($e) => get_post_status((int) $e['t']) === 'publish'
        && (!(int) $e['c'] || (($c = get_comment((int) $e['c'])) && $c->comment_approved === '1'))));
}

function sw_tav_er_ungelesen(int $uid): int {
    static $n = [];
    return $n[$uid] ??= count(array_filter(sw_tav_er_liste($uid), fn($e) => !$e['g']));
}

/** Thema geöffnet → Erwähnungen darin gelesen. */
function sw_tav_er_gesehen(int $uid, int $thema): void {
    $l = $uid ? get_user_meta($uid, 'sw_tav_erw', true) : [];
    if (!is_array($l) || !$l) return;
    $neu = false;
    foreach ($l as &$e) if ((int) $e['t'] === $thema && !$e['g']) { $e['g'] = time(); $neu = true; }
    unset($e);
    if ($neu) update_user_meta($uid, 'sw_tav_erw', $l);
}

/** Liste der Erwähnungen als HTML (Kasten in der Taverne, Kachel). */
function sw_tav_er_liste_html(int $uid, int $max = 5, bool $nurNeu = false): string {
    $l = sw_tav_er_liste($uid);
    if ($nurNeu) $l = array_filter($l, fn($e) => !$e['g']);
    if (!$l) return '';
    $h = '<ul class="sw-tav-erw-l">';
    foreach (array_slice($l, 0, $max) as $e) {
        $c = (int) $e['c'] ? get_comment((int) $e['c']) : null;
        $wer = $c ? ((string) get_comment_meta($c->comment_ID, 'sw_tav_held_name', true) ?: sw_tav_comment_author($c))
            : ((string) get_post_meta((int) $e['t'], 'sw_tav_held_name', true) ?: sw_tav_post_author(get_post((int) $e['t'])));
        $text = wp_strip_all_tags($c ? $c->comment_content : get_post_field('post_content', (int) $e['t']));
        $h .= '<li' . ($e['g'] ? '' : ' class="is-neu"') . '><a href="' . esc_url(sw_tav_url((int) $e['t']) . ($c ? '#antwort-' . (int) $c->comment_ID : '')) . '"><b>' . esc_html($wer) . '</b> ' . (!empty($e['a']) ? 'antwortet dir' : 'erwähnt dich') . ' in „'
            . esc_html(mb_strimwidth(get_the_title((int) $e['t']), 0, 60, '…')) . '“</a> <span class="sw-muted">' . esc_html(sw_tav_when((int) $e['z'])) . '</span>'
            . '<small>' . esc_html(mb_strimwidth(trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES))), 0, 120, ' …')) . '</small></li>';
    }
    return $h . '</ul>';
}

/** Kasten „Neu für dich“ oben in der Taverne (nur ungelesene Erwähnungen und Antworten). */
function sw_tav_er_box(int $uid): string {
    $n = sw_tav_er_ungelesen($uid);
    if (!$n) return '';
    return '<section class="sw-tav-erw" aria-label="Erwähnungen und Antworten"><h3><span aria-hidden="true">@</span> Neu für dich: '
        . ($n === 1 ? 'eine Erwähnung oder Antwort' : $n . ' Erwähnungen und Antworten') . '</h3>'
        . sw_tav_er_liste_html($uid, 5, true) . '</section>';
}

// Kontomenü-Zähler + Kachel
add_filter('sw_konto_neu', fn($n) => (int) $n + (function_exists('sw_sw_on') && sw_sw_on('taverne') ? sw_tav_er_ungelesen(get_current_user_id()) : 0));
add_filter('sw_konto_links', function ($links) {
    if (!function_exists('sw_sw_on') || !sw_sw_on('taverne') || !($n = sw_tav_er_ungelesen(get_current_user_id()))) return $links;
    $links[] = ['Erwähnt (' . $n . ' neu)', home_url('/taverne/')];
    return $links;
});
function sw_tav_er_w_kachel() {
    $uid = get_current_user_id();
    $h = sw_tav_er_liste_html($uid, 6);
    $n = sw_tav_er_ungelesen($uid);
    if ($h === '') $h = '<p class="sw-wg-muted">Noch hat dich niemand mit @ erwähnt. Schreib mit – am Stammtisch ruft man sich beim Namen.</p>';
    return ['html' => $h, 'badge' => $n ? $n . ' neu' : '', 'more' => [['Zur Taverne', home_url('/taverne/')]]];
}
add_action('init', function () {
    if (!function_exists('sw_wg_register')) return;
    sw_wg_register('taverne-erwaehnt', ['title' => 'Erwähnungen', 'render' => 'sw_tav_er_w_kachel', 'auth' => true, 'feature' => 'taverne', 'group' => 'mein',
        'size' => 4, 'sizes' => [4, 8], 'url' => '/taverne/', 'icon' => 'inv_letter_15', 'desc' => 'Wer dich in der Taverne mit @ erwähnt oder dir antwortet.']);
}, 20);

// ================================================================ Eingabe
/** Werkzeugleiste + verstecktes refs-Feld über einem Textfeld. */
function sw_tav_er_leiste(string $fuer, int $thema = 0): string {
    return '<div class="sw-tav-tools" role="toolbar" aria-label="Einfügen" data-fuer="' . esc_attr($fuer) . '" data-thema="' . $thema . '">'
        . '<button type="button" data-tool="leute" title="Person erwähnen (@)"><b>@</b> Erwähnen</button>'
        . '<button type="button" data-tool="dinge" title="Etwas verlinken (#)"><b>#</b> Verlinken</button>'
        . '<button type="button" data-tool="termin" title="Kalender-Termin verlinken">📅 Termin</button>'
        . '<button type="button" data-tool="datum" title="Datum einfügen">🗓 Datum</button>'
        . '<input type="hidden" name="refs" value=""></div>';
}

function sw_tav_er_hinweis(): string {
    return ' Mit <b>@</b> erwähnst du jemanden, mit <b>#</b> verlinkst du Termine, Gegenstände, Gebiete und mehr.';
}

function sw_tav_er_enqueue(int $thema = 0): void {
    wp_enqueue_script('sw-taverne-erw', sw_sw_asset('taverne-erw.js'), [], null, true);
    wp_localize_script('sw-taverne-erw', 'swTavErw', ['rest' => esc_url_raw(rest_url('sw/v1/taverne/vorschlag')), 'nonce' => wp_create_nonce('wp_rest'),
        'thema' => $thema, 'reiter' => array_map(fn($x) => ['k' => $x, 'n' => SW_TAV_ER_DINGE[$x][0], 'i' => SW_TAV_ER_DINGE[$x][1]],
            array_values(array_filter(array_keys(SW_TAV_ER_DINGE), fn($k) => in_array($k, ['termin', 'datum'], true)
                || (function_exists('sw_su_available') && in_array($k, sw_su_available(), true)))))]);
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/taverne/vorschlag', [
        'methods' => 'GET',
        'permission_callback' => fn() => is_user_logged_in() && function_exists('sw_sw_on') && sw_sw_on('taverne'),
        'callback' => function (WP_REST_Request $q) {
            $text = mb_substr(sanitize_text_field((string) $q->get_param('q')), 0, 60);
            $b = sanitize_key((string) $q->get_param('b'));
            if (!isset(SW_TAV_ER_DINGE[$b])) $b = '';
            $liste = $q->get_param('art') === 'dinge' ? sw_tav_er_vorschlag_dinge($text, $b) : sw_tav_er_vorschlag_leute($text, (int) $q->get_param('thema'));
            $r = new WP_REST_Response(['q' => $text, 'liste' => $liste]);
            $r->header('Cache-Control', 'no-store');
            return $r;
        },
    ]);
});
