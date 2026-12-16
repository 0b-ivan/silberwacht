<?php
/*
 * SW-774: Aushang im Schankraum mit drei Kanälen (Kategorie „Aushang“ der Haupthalle, schankraum/grundgeruest.json):
 *   Ankündigungen – Server (Welt nicht erreichbar / wieder offen), dazu schreibt die Spielleitung dort selbst.
 *   Chronik       – neue Kapitel, Akte und Zeitalter (Zeitstrahl), Feste beginnen/enden; Belagerungen, Kurier und Taverne
 *                   kommen weiter über features/discord.php (Aktion sw_dc_neu, schankraum.php).
 *   Ruhmeshalle   – Realm-Firsts, „Als Erster auf Stufe …“ (Zeitstrahl), erstmals besiegte Bosse und seltene Gegner (Bots),
 *                   Erfolge echter Spieler ab 10 Punkten. Echte Spieler nur mit Häkchen in „Mein Silberwacht“ (User-Meta
 *                   sw_sr_ruhm_namentlich) und nicht verborgenem Charakter mit Namen, sonst „Ein Abenteurer“. Bots immer mit Namen.
 * Cron sw_sra_takt alle 5 Minuten, Merker in Option sw_sra_marks. Erster Lauf und Lauf nach mehr als 1 h Pause setzen nur Merker
 * (wie SW-769), damit nach Stillstand nichts Altes kommt. Gesendet wird über sw_sr_aushang_lauf (schankraum.php), je Meldung
 * mit '_kanal' (ankuendigungen|chronik|ruhm). Läuft, solange die Funktion „schankraum“ nicht aus ist (sonst lädt die Datei nicht).
 */
defined('ABSPATH') || exit;

const SW_SRA_ERFOLG_PUNKTE = 10;   // Erfolge echter Spieler ab so vielen Punkten (kleine Erfolge fluten sonst den Kanal)
const SW_SRA_JE_LAUF = 8;          // höchstens so viele Meldungen je Lauf und Quelle

add_action('init', function () {
    if (!wp_next_scheduled('sw_sra_takt') && isset(wp_get_schedules()['sw_5min'])) wp_schedule_event(time() + 90, 'sw_5min', 'sw_sra_takt');
});
add_action('sw_sra_takt', 'sw_sra_lauf');

/** Ein Lauf: alle Quellen prüfen, Merker nachführen, Neues zum Senden einplanen. Gibt die Meldungen zurück (für Tests). */
function sw_sra_lauf(bool $senden = true): array {
    $marks = get_option('sw_sra_marks', null);
    $erst = !is_array($marks) || time() - (int) ($marks['lauf'] ?? 0) > 3600;
    $marks = (is_array($marks) ? $marks : []) + ['zs' => 0, 'zse' => 0, 'ach' => 0, 'fest' => '', 'srv' => []];
    $neu = [];
    foreach (['sw_sra_zeitstrahl', 'sw_sra_erstbesiegt', 'sw_sra_erfolge', 'sw_sra_fest', 'sw_sra_server'] as $f) {
        try {
            $neu = array_merge($neu, $f($marks, $erst));
        } catch (Throwable $e) {
            if (function_exists('sw_dc_log')) sw_dc_log("Schankraum-Aushang: $f abgebrochen (" . $e->getMessage() . ')');
        }
    }
    $marks['lauf'] = time();
    update_option('sw_sra_marks', $marks, false);
    if ($erst) return [];
    if ($senden && $neu) {
        foreach (array_chunk($neu, 10) as $teil) wp_schedule_single_event(time() + 5, 'sw_sr_aushang_lauf', [$teil]);
    }
    return $neu;
}

/** Ziel eines Ereignisses (SW-774: Ereignisse anklickbar): Wissensseite über die Verweis-Suche, sonst $sonst. */
function sw_sra_verweis(string $q, string $sonst): string {
    $u = function_exists('sw_sr_verweis_url') ? sw_sr_verweis_url($q, '') : '';
    return $u !== '' && !str_contains($u, '/suche/') ? $u : home_url($sonst);
}

/** HTML des Zeitstrahls → Text für den Chat (Absätze bleiben, Listen werden zu Strichen). */
function sw_sra_text(string $html): string {
    $html = preg_replace(['#<li[^>]*>#i', '#</(p|li|div|h\d)>#i', '#<br\s*/?>#i'], ["\n– ", "\n", "\n"], $html);
    $t = html_entity_decode(wp_strip_all_tags($html, false), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace(["/[ \t]+/", "/\n{3,}/"], [' ', "\n\n"], $t));
}

/** Kapitel, Akte, Zeitalter-Meilensteine (Chronik) und „Als Erster auf Stufe …“ (Ruhmeshalle) aus dem Zeitstrahl. */
function sw_sra_zeitstrahl(array &$marks, bool $erst): array {
    if (!function_exists('sw_zs_items')) return [];
    $arten = ['kapitel' => ['chronik', '📜'], 'akt' => ['chronik', '📖'], 'meilenstein' => ['chronik', '⏳'], 'erster' => ['ruhm', '🥇']];
    $aus = [];
    $max = (int) $marks['zs'];
    $jetzt = time() + 120;
    $items = array_filter(sw_zs_items(), fn($i) => isset($arten[$i[1]]) && (int) $i[0] <= $jetzt);
    usort($items, fn($a, $b) => (int) $a[0] <=> (int) $b[0]);
    foreach ($items as $i) {
        $ts = (int) $i[0];
        if ($ts <= (int) $marks['zs']) continue;
        $max = max($max, $ts);
        if ($erst || count($aus) >= SW_SRA_JE_LAUF) continue;
        [$kanal, $zeichen] = $arten[$i[1]];
        $text = sw_sra_text((string) ($i[3] ?? ''));
        // Cains Satz (Feld 6) steht über dem Eintrag, wenn es einen gibt – „{wann}“ heißt im Chat „Soeben“
        if (!empty($i[6])) $text = '*„' . sw_sra_text(str_replace('{wann}', 'Soeben', (string) $i[6])) . '“* – Deckard Cain' . ($text !== '' ? "\n\n" . $text : '');
        $aus[] = ['_kanal' => $kanal, 'title' => $zeichen . ' ' . sw_sra_text((string) $i[2]), 'description' => $text,
            'color' => $kanal === 'ruhm' ? 0xE2B04A : 0x8C6239, 'url' => home_url('/zeitstrahl/')];
    }
    $marks['zs'] = $erst ? max($max, time()) : $max;
    return $aus;
}

/** Erstmals besiegte Bosse und seltene Gegner (Bots, Zeitstrahl-Tabelle; je Kreatur nur der erste Sieg). */
function sw_sra_erstbesiegt(array &$marks, bool $erst): array {
    if (!function_exists('sw_zs_table')) return [];
    global $wpdb;
    $t = sw_zs_table();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return [];
    if ($erst) { $marks['zse'] = (int) $wpdb->get_var("SELECT MAX(id) FROM $t"); return []; }
    $aus = [];
    $mehr = 0;
    foreach ($wpdb->get_results($wpdb->prepare("SELECT id, ts, kind, data FROM $t WHERE id > %d AND kind IN ('boss', 'selten') ORDER BY id LIMIT 200", (int) $marks['zse']), ARRAY_A) as $r) {
        $marks['zse'] = max((int) $marks['zse'], (int) $r['id']);
        $x = json_decode((string) $r['data'], true) ?: [];
        $entry = (int) ($x['entry'] ?? 0);
        // seltene Gegner stehen je Kreatur nur einmal in der Tabelle, Bosse bei jedem Sieg: nur der erste zählt
        if ($r['kind'] === 'boss' && $entry && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE kind = 'boss' AND id < %d AND JSON_EXTRACT(data, '$.entry') = %d", (int) $r['id'], $entry))) continue;
        if (count($aus) >= SW_SRA_JE_LAUF) { $mehr++; continue; }
        $gegner = (string) ($x['creature'] ?? '') !== '' ? (string) $x['creature'] : 'Ein mächtiger Gegner';
        $wer = (string) ($x['name'] ?? '');
        $ort = function_exists('sw_zs_area') ? sw_zs_area((int) ($x['zone'] ?? 0)) : '';
        $aus[] = ['_kanal' => 'ruhm', 'title' => ($r['kind'] === 'boss' ? '⚔️ ' : '💎 ') . $gegner,
            'description' => ($r['kind'] === 'boss' ? 'Zum ersten Mal besiegt' : 'Seltener Gegner, zum ersten Mal bezwungen') . ' – von '
                . ($wer !== '' ? '**[' . $wer . '](' . home_url('/charakter/' . rawurlencode($wer) . '/') . ')**' : 'jemandem') . ' (Stufe ' . (int) ($x['level'] ?? 0) . ')'
                . ($ort !== '' ? ' in ' . $ort : '') . '.',
            'color' => 0xE2B04A, 'url' => sw_sra_verweis($gegner, '/zeitstrahl/')];
    }
    if ($mehr) $aus[] = ['_kanal' => 'ruhm', 'title' => '⚔️ … und ' . $mehr . ' weitere erste Siege', 'description' => 'Alle stehen im Zeitstrahl der Chronik.',
        'color' => 0xE2B04A, 'url' => home_url('/zeitstrahl/')];
    return $aus;
}

/** Name eines echten Spielers für die Ruhmeshalle: mit Häkchen und sichtbarem Charakter der Charaktername, sonst anonym. */
function sw_sra_spielername(string $login, int $guid, string $name): string {
    $wp = get_user_by('login', strtolower($login)) ?: get_user_by('login', $login);
    if (!$wp || !get_user_meta($wp->ID, 'sw_sr_ruhm_namentlich', true)) return '';
    if (function_exists('sw_sr_verborgen') && in_array($guid, sw_sr_verborgen((int) $wp->ID), true)) return '';
    return $name;
}

/** Erfolge: Realm-Firsts (alle) und Erfolge echter Spieler ab SW_SRA_ERFOLG_PUNKTE Punkten. */
function sw_sra_erfolge(array &$marks, bool $erst): array {
    if (!function_exists('sw_lm_connect') || !function_exists('sw_p_data')) return [];
    $daten = sw_p_data()['achievements'] ?? [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    if ($erst) {
        $marks['ach'] = max(time(), (int) (sw_lm_rows($db, "SELECT MAX(date) AS m FROM {$n['char']}.character_achievement")[0]['m'] ?? 0));
        mysqli_close($db);
        return [];
    }
    $bot = function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
    $rows = sw_lm_rows($db, "SELECT ca.guid, ca.achievement, ca.date, c.name, c.race, a.username, $bot AS bot
        FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE ca.date > " . (int) $marks['ach'] . " ORDER BY ca.date LIMIT 2000");
    mysqli_close($db);
    $aus = [];
    $mehr = 0;
    foreach ($rows as $r) {
        $marks['ach'] = max((int) $marks['ach'], (int) $r['date']);
        $d = $daten[(int) $r['achievement']] ?? null;
        if (!$d) continue;
        $punkte = (int) ($d[1] ?? 0);
        $realmFirst = $punkte === 0 && preg_match('/Realm/u', (string) $d[0]);
        $istBot = (bool) (int) $r['bot'];
        if (!$realmFirst && ($istBot || $punkte < SW_SRA_ERFOLG_PUNKTE)) continue;
        if (count($aus) >= SW_SRA_JE_LAUF) { $mehr++; continue; }
        $name = $istBot ? (string) $r['name'] : sw_sra_spielername((string) $r['username'], (int) $r['guid'], (string) $r['name']);
        $wer = $name !== '' ? '**[' . $name . '](' . home_url('/charakter/' . rawurlencode($name) . '/') . ')**' : '**Ein Abenteurer**';
        $aus[] = ['_kanal' => 'ruhm', 'title' => ($realmFirst ? '🏆 Realm-First: ' : '🎖️ ') . (string) $d[0],
            'description' => $wer . ($realmFirst ? ' hat es als Erste(r) auf Silberwacht geschafft!' : ' hat den Erfolg errungen'
                . ($punkte ? ' (' . $punkte . ' Punkte)' : '') . '.') . (!empty($d[2]) ? "\n*" . (string) $d[2] . '*' : ''),
            'color' => $realmFirst ? 0xE2B04A : 0xC0C6CF,
            'url' => $name !== '' ? home_url('/charakter/' . rawurlencode($name) . '/') : home_url('/bestenliste/#erfolge')];
    }
    if ($mehr) $aus[] = ['_kanal' => 'ruhm', 'title' => '🎖️ … und ' . $mehr . ' weitere Erfolge', 'description' => 'Die Bestenliste zeigt, wer vorn liegt.',
        'color' => 0xC0C6CF, 'url' => home_url('/bestenliste/#erfolge')];
    return $aus;
}

/** Feste und Ereignisse: beginnt / ist vorbei (Festkalender des Spielservers, sw-ereignisse.php). */
function sw_sra_fest(array &$marks, bool $erst): array {
    if (!function_exists('sw_ev_state') || !defined('SW_FESTE')) return [];
    $f = sw_ev_state()['fest'] ?? null;
    $slug = is_array($f) ? (string) $f['slug'] : '';
    $vorher = (string) $marks['fest'];
    $marks['fest'] = $slug;
    if ($erst || $slug === $vorher) return [];
    $aus = [];
    if ($vorher !== '' && isset(SW_FESTE[$vorher])) {
        $aus[] = ['_kanal' => 'chronik', 'title' => SW_FESTE[$vorher]['icon'] . ' ' . SW_FESTE[$vorher]['name'] . ' ist vorbei',
            'description' => 'Bis zum nächsten Mal!', 'color' => 0x8C6239, 'url' => home_url('/kalender/')];
    }
    if ($slug !== '') {
        $satz = sprintf((string) $f['satz'], (string) $f['name']);
        $aus[] = ['_kanal' => 'chronik', 'title' => $f['icon'] . ' ' . $f['name'],
            'description' => $satz . ((int) $f['to'] > time() ? ' – bis ' . wp_date('l, j. F, H:i', (int) $f['to']) . ' Uhr.' : '.'),
            'color' => 0x9B59B6, 'url' => sw_sra_verweis((string) $f['name'], '/kalender/')];
    }
    return $aus;
}

/** Server: Welt nicht erreichbar / wieder offen (Serverstatus, je Realm). */
function sw_sra_server(array &$marks, bool $erst): array {
    if (!function_exists('sw_ss_live')) return [];
    $aus = [];
    foreach (sw_ss_live(true) as $id => $r) {
        $alt = $marks['srv'][$id] ?? null;
        $marks['srv'][$id] = ['up' => (bool) $r['up'], 'start' => (int) $r['start'], 'weg' => (int) ($alt['weg'] ?? 0)];
        if ($erst || !$alt) continue;
        $name = (string) $r['name'];
        if ($alt['up'] && !$r['up']) {
            $marks['srv'][$id]['weg'] = time();
            $aus[] = ['_kanal' => 'ankuendigungen', 'title' => '⚠️ ' . $name . ' ist gerade nicht erreichbar',
                'description' => 'Die Welt antwortet nicht. Wir kümmern uns – den Stand siehst du im Serverstatus.', 'color' => 0x8F1D14,
                'url' => home_url('/serverstatus/')];
        } elseif ($r['up'] && ((int) $r['start'] !== (int) $alt['start'] || !$alt['up']) && (int) $r['start'] > 0) {
            $pause = !$alt['up'] && (int) ($alt['weg'] ?? 0) ? ' nach ' . human_time_diff((int) $alt['weg'], time()) . ' Pause' : '';
            $marks['srv'][$id]['weg'] = 0;
            $aus[] = ['_kanal' => 'ankuendigungen', 'title' => '✅ ' . $name . ' ist wieder offen',
                'description' => ($pause !== '' ? 'Die Welt ist' . $pause . ' wieder da.' : 'Die Welt wurde neu gestartet und ist wieder da.'), 'color' => 0x4E9A4E,
                'url' => home_url('/serverstatus/')];
        }
    }
    return $aus;
}

/*
 * SW-778: Infokarte zu einem Ereignis. Ein Klick auf eine Meldung im Aushang öffnet im Client (Web-Patch 0029) eine kleine Karte:
 * GET sw/v1/schankraum-info?url=<Ziel der Meldung> liefert Zusammenfassung und weiterführende Links auf der Website.
 * Nur Adressen der eigenen Website; erkannt werden Wissensseiten (?npc=, ?fraktion=, ?quest= …), Charakterseiten, Feste im
 * Kalender, Serverstatus und Zeitstrahl, sonst Titel und Auszug der WordPress-Seite.
 */
add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schankraum-info', [
        'methods' => 'GET',
        'permission_callback' => function_exists('sw_sr_rest_leser') ? 'sw_sr_rest_leser' : fn() => is_user_logged_in(),
        'callback' => function (WP_REST_Request $req) {
            $info = sw_sra_info((string) $req->get_param('url'));
            return new WP_REST_Response($info, $info ? 200 : 404, ['Cache-Control' => 'private, max-age=60']);
        },
    ]);
});

/** Wissensdatenbank-Text → kurze Zusammenfassung ({n:Name} → Name, {c:x / y} weg, Markup raus). */
function sw_sra_kurz(string $t, int $max = 320): string {
    $t = preg_replace(['/\{[a-z]:([^}|]*)(\|[^}]*)?\}/u', '/\[\/?[a-z]+[^\]]*\]/u', '/\s+/u'], ['$1', '', ' '], wp_strip_all_tags($t));
    $t = trim(html_entity_decode((string) $t, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1), " ,.;:") . ' …' : $t;
}

function sw_sra_info(string $url): ?array {
    $u = wp_parse_url($url);
    if (!$u || (!empty($u['host']) && $u['host'] !== wp_parse_url(home_url(), PHP_URL_HOST))) return null;
    $pfad = '/' . trim((string) ($u['path'] ?? '/'), '/') . '/';
    parse_str((string) ($u['query'] ?? ''), $q);
    $frag = (string) ($u['fragment'] ?? '');
    $ziel = home_url($pfad) . (!empty($u['query']) ? '?' . $u['query'] : '') . ($frag !== '' ? '#' . $frag : '');
    $info = ['titel' => '', 'untertitel' => '', 'bild' => '', 'text' => '', 'zeilen' => [], 'links' => []];
    $link = fn(string $text, string $href) => ['text' => $text, 'url' => $href];

    // Wissensdatenbank
    if (function_exists('sw_wdb_page_slug') && $pfad === '/' . sw_wdb_page_slug() . '/' && defined('SW_WDB_HILFE_TYP')) {
        foreach (SW_WDB_HILFE_TYP as $typ => $p) {
            if (!isset($q[$p]) || ($id = (int) $q[$p]) <= 0) continue;
            $n = sw_lm_db_names();
            $tab = in_array($typ, ['q', 'i'], true) ? 'sw_wdb_seite' : 'sw_wdb_web';
            $r = sw_wdb_hilfe_rows("SELECT titel, stufe, icon, text FROM {$n['world']}.$tab WHERE typ = '$typ' AND id = $id AND " . sw_wdb_erw_sql())[0] ?? null;
            if (!$r) return null;
            $art = ['q' => 'Quest', 'i' => 'Gegenstand', 'n' => 'Gegner / NPC', 'g' => 'Gebiet', 'm' => 'Instanz', 'f' => 'Fraktion', 'r' => 'Questreihe', 'e' => 'Fest'][$typ] ?? '';
            $info['titel'] = (string) $r['titel'];
            $info['untertitel'] = $art . ((int) $r['stufe'] ? ' · Stufe ' . (int) $r['stufe'] : '');
            if (preg_match('/^[a-z0-9_\-]+$/', (string) $r['icon'])) $info['bild'] = home_url('/zam/images/wow/icons/medium/' . $r['icon'] . '.jpg');
            // Abschnitte des Seitentexts („# Hintergrund“ …): Zusammenfassung aus Hintergrund/Beschreibung, Fundort als Zeile
            $teile = [];
            foreach (preg_split('/^# /mu', "\n" . (string) $r['text']) as $abs) {
                $zeilen = explode("\n", trim($abs));
                $kopf = trim((string) array_shift($zeilen));
                if ($kopf !== '') $teile[$kopf] = implode("\n", array_filter($zeilen, fn($z) => !str_starts_with(ltrim($z), '>')));
            }
            $haupt = $teile['Hintergrund'] ?? $teile['Beschreibung'] ?? $teile['Überblick'] ?? (string) $r['text'];
            $info['text'] = sw_sra_kurz($haupt);
            foreach (['Fundorte' => 'Fundort', 'Ort' => 'Ort', 'Belohnung' => 'Belohnung', 'Anführer' => 'Anführer'] as $k => $name) {
                if (!empty($teile[$k]) && ($z = sw_sra_kurz(ltrim(strtok(trim($teile[$k]), "\n"), '- '), 90)) !== '') $info['zeilen'][] = ['name' => $name, 'wert' => $z];
            }
            $info['links'][] = $link('Ganze Seite in der Wissensdatenbank', $ziel);
            if ($typ === 'n') $info['links'][] = $link('Auf der Weltkarte suchen', add_query_arg('suche', rawurlencode((string) $r['titel']), home_url('/karte/')));
            return $info;
        }
    }
    // Charakter
    if (preg_match('#^/charakter/([^/]+)/$#u', $pfad, $m) && function_exists('sw_srf_figur')) {
        $f = sw_srf_figur(rawurldecode($m[1]), '');
        if (!$f) return null;
        $info['titel'] = $f['name'];
        $info['untertitel'] = 'Stufe ' . $f['stufe'] . ' ' . $f['rasse'] . ' ' . $f['klasse'];
        $info['zeilen'][] = ['name' => 'Fraktion', 'wert' => $f['fraktion']];
        if ($f['gilde'] !== '') $info['zeilen'][] = ['name' => 'Gilde', 'wert' => '<' . $f['gilde'] . '>'];
        $info['zeilen'][] = ['name' => 'Status', 'wert' => ($f['online'] ? 'im Spiel' : 'offline') . (!empty($f['ort']) ? ' · ' . $f['ort'] : '')];
        foreach (array_slice($f['mehr']['abschnitte'] ?? [], 0, 1) as $a) foreach (array_slice($a['eintraege'], 0, 3) as $e) $info['zeilen'][] = ['name' => $e['name'], 'wert' => $e['wert']];
        $info['links'][] = $link('Charakterseite', $ziel);
        return $info;
    }
    // Fest im Kalender
    if ($pfad === '/kalender/' && defined('SW_FESTE')) {
        foreach (SW_FESTE as $slug => $fe) {
            if ($frag !== 'termin-' . sanitize_title($fe['name']) && $frag !== 'termin-' . $slug) continue;
            $jetzt = function_exists('sw_ev_state') ? (sw_ev_state()['fest'] ?? null) : null;
            $laeuft = is_array($jetzt) && $jetzt['slug'] === $slug;
            $info['titel'] = $fe['icon'] . ' ' . $fe['name'];
            $info['untertitel'] = $laeuft ? 'läuft gerade' : 'Fest';
            $info['text'] = sprintf((string) $fe['satz'], (string) $fe['name']) . '.';
            if ($laeuft && (int) $jetzt['to'] > time()) $info['zeilen'][] = ['name' => 'Endet', 'wert' => wp_date('l, j. F, H:i', (int) $jetzt['to']) . ' Uhr (in ' . human_time_diff(time(), (int) $jetzt['to']) . ')'];
            $wiki = function_exists('sw_sr_verweis_url') ? sw_sr_verweis_url((string) $fe['name'], '') : '';
            if ($wiki !== '' && str_contains($wiki, '?ereignis=')) $info['links'][] = $link('Alles über das Fest', $wiki);
            $info['links'][] = $link('Festkalender', $ziel);
            return $info;
        }
    }
    // Serverstatus
    if ($pfad === '/serverstatus/' && function_exists('sw_ss_live')) {
        $info['titel'] = 'Serverstatus';
        foreach (sw_ss_live() as $r) {
            $o = (array) ($r['online'] ?? []);
            $info['zeilen'][] = ['name' => (string) $r['name'], 'wert' => ($r['up'] ? 'offen seit ' . human_time_diff((int) $r['start'], time()) : 'nicht erreichbar')
                . ($r['up'] && $o ? ' · ' . (int) ($o['spieler'] ?? 0) . ' Spieler, ' . (int) ($o['bots'] ?? 0) . ' Bots' : '')];
        }
        $info['links'][] = $link('Serverstatus mit Verlauf', $ziel);
        return $info;
    }
    // Zeitstrahl: das laufende Kapitel
    if ($pfad === '/zeitstrahl/') {
        $info['titel'] = 'Zeitstrahl der Chronik';
        $info['text'] = 'Die großen Momente dieser Welt, erzählt von Deckard Cain: Kapitel, Belagerungen, Erstlinge und Bezwungene.';
        if (function_exists('sw_cain_phase_aktuell') && function_exists('sw_erw_info')) {
            $e = sw_erw_info((string) sw_cain_phase_aktuell());
            $info['zeilen'][] = ['name' => 'Jetzt', 'wert' => preg_replace('/^Neues Kapitel: /u', '', (string) $e['titel']) . ' · ' . $e['erw'] . ' · Höchststufe ' . (int) $e['stufe']];
        }
        $info['links'][] = $link('Zum Zeitstrahl', $ziel);
        return $info;
    }
    // sonst: WordPress-Seite
    $pid = url_to_postid($ziel);
    if ($pid) {
        $p = get_post($pid);
        $info['titel'] = html_entity_decode(get_the_title($p), ENT_QUOTES, 'UTF-8');
        $info['text'] = sw_sra_kurz(has_excerpt($p) ? $p->post_excerpt : wp_trim_words(strip_shortcodes($p->post_content), 60, ' …'));
    }
    $info['links'][] = $link('Auf der Website öffnen', $ziel);
    return $info;
}
