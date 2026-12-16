<?php
/*
 * Funktion „discord“: Meldungen in einen Discord-Kanal per Webhook.
 * wp-admin → Website-Pflege → Discord: Webhook-Adresse, was gemeldet wird, Testknopf.
 * Cron sw_dc_pruefen (alle 5 min) erkennt Neues über eigene Merker (Option sw_dc_marks):
 *   Belagerung beginnt (sw_livemap_events), Belagerung endet (sw_livemap_siege_history), neue Zeitungsausgabe
 *   (Kategorie tageszeitung), Realm-Firsts (character_achievement, Erfolge „… des Realms“). Echte Spieler nur als „ein Abenteurer“.
 * Aktion sw_dc_neu ($embeds): weitere Ziele, z. B. Aushang im Schankraum (features/schankraum.php, SW-722).
 *   SW-769: Steht „discord“ auf aus, lädt features/schankraum.php diese Datei selbst – gesammelt wird dann nur für den Aushang.
 *   Ein Lauf nach mehr als 1 h Pause gilt als Neustart (nur Merker setzen), damit nach langem Stillstand nichts Altes kommt.
 * Gepostet wird nur, wenn eine Adresse eingetragen ist UND der Schalter auf „an“ steht. Sonst werden nur die Merker
 * nachgeführt (keine HTTP-Aufrufe), damit beim Einschalten nichts Altes nachgepostet wird.
 */
defined('ABSPATH') || exit;

const SW_DC_TYPES = [
    'siege_start' => 'Belagerung beginnt',
    'siege_end'   => 'Belagerung endet (mit Ausgang)',
    'zeitung'     => 'Neue Ausgabe des Azeroth-Kurier',
    'realmfirst'  => 'Realm-Firsts (z. B. erster Charakter auf Stufe 80)',
    'taverne'     => 'Neue Themen in der Taverne',
];
const SW_DC_GOLD = 0xE2B04A;
const SW_DC_RED = 0x8F1D14;
const SW_DC_GREEN = 0x4E9A4E;
const SW_DC_CITIES = [0 => 'Sturmwind', 1 => 'Eisenschmiede', 2 => 'Darnassus', 3 => 'Die Exodar',
    4 => 'Orgrimmar', 5 => 'Unterstadt', 6 => 'Donnerfels', 7 => 'Silbermond'];

function sw_dc_url(): string {
    return (string) get_option('sw_dc_url', '');
}

function sw_dc_valid_url(string $u): bool {
    return (bool) preg_match('#^https://(?:(?:canary|ptb)\.)?discord(?:app)?\.com/api/webhooks/\d+/[\w-]+$#', $u);
}

/** Kann Discord die Adresse laden? (localhost, 127.x und private Netze nicht) */
function sw_dc_public(string $u): bool {
    $h = strtolower((string) wp_parse_url($u, PHP_URL_HOST));
    return $h !== '' && $h !== 'localhost' && !str_ends_with($h, '.localhost') && !str_ends_with($h, '.test')
        && !preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $h);
}

function sw_dc_enabled(string $type): bool {
    $t = get_option('sw_dc_types', null);
    if (!is_array($t)) $t = array_keys(SW_DC_TYPES); // Standard: alles
    return in_array($type, $t, true);
}

function sw_dc_city(int $id, string $fallback = ''): string {
    if (defined('SW_EV_CITIES') && isset(SW_EV_CITIES[$id])) return SW_EV_CITIES[$id];
    return SW_DC_CITIES[$id] ?? ($fallback !== '' ? $fallback : 'eine Hauptstadt');
}

/** Erfolgs-IDs der Realm-Firsts aus den Kartendaten (Name enthält „Realm“, 0 Punkte). */
function sw_dc_realmfirst_ids(): array {
    static $ids = null;
    if ($ids !== null) return $ids;
    $ids = [];
    $ach = function_exists('sw_p_data') ? (sw_p_data()['achievements'] ?? []) : [];
    foreach ($ach as $id => $a) {
        if ((int) ($a[1] ?? 1) === 0 && preg_match('/Realm/u', (string) ($a[0] ?? ''))) $ids[$id] = (string) $a[0];
    }
    return $ids;
}

// ---------------------------------------------------------------- Embeds
function sw_dc_footer(): array {
    return ['text' => 'Silberwacht · ' . wp_date('j. F Y, H:i') . ' Uhr'];
}

function sw_dc_embed_siege_start(array $s): array {
    $city = sw_dc_city((int) $s['city'], (string) ($s['name'] ?? ''));
    $f = [];
    if (!empty($s['attackers']) || !empty($s['defenders'])) {
        $f[] = ['name' => 'Angreifer', 'value' => (string) (int) $s['attackers'], 'inline' => true];
        $f[] = ['name' => 'Verteidiger', 'value' => (string) (int) $s['defenders'], 'inline' => true];
    }
    if (!empty($s['remaining'])) $f[] = ['name' => 'Dauer', 'value' => 'noch etwa ' . max(1, (int) round($s['remaining'] / 60)) . ' Minuten', 'inline' => true];
    return ['title' => '⚔️ ' . $city . ' wird belagert!', 'color' => SW_DC_RED,
        'description' => 'Feinde stehen vor den Toren von **' . $city . '**. Die Stadtwache ruft alle Verteidiger zu den Waffen!',
        'url' => add_query_arg('stadt', (int) $s['city'], home_url('/karte/')), 'fields' => $f, 'footer' => sw_dc_footer()];
}

function sw_dc_embed_siege_end(array $h): array {
    $city = sw_dc_city((int) $h['city'], (string) ($h['name'] ?? ''));
    $fell = ($h['outcome'] ?? '') === 'gefallen';
    $dur = max(60, (int) $h['ended'] - (int) $h['started']);
    return ['title' => ($fell ? '🔥 ' . $city . ' ist gefallen' : '🛡️ ' . $city . ' hat standgehalten'),
        'color' => $fell ? SW_DC_RED : SW_DC_GOLD,
        'description' => $fell ? 'Die Angreifer haben gesiegt – der Stadtanführer ist gefallen.' : 'Die Verteidiger haben die Angreifer zurückgeschlagen. Ehre den Tapferen!',
        'url' => home_url('/stadtwache/'),
        'fields' => [
            ['name' => 'Dauer', 'value' => function_exists('sw_p_duration') ? sw_p_duration($dur) : round($dur / 60) . ' min', 'inline' => true],
            ['name' => 'Angreifer', 'value' => 'bis zu ' . ((int) $h['max_attackers'] + (int) $h['max_attacker_bots']), 'inline' => true],
            ['name' => 'Verteidiger', 'value' => 'bis zu ' . ((int) $h['max_defenders'] + (int) $h['max_defender_bots']), 'inline' => true],
        ], 'footer' => sw_dc_footer()];
}

function sw_dc_embed_zeitung(WP_Post $p): array {
    $e = ['title' => '📰 ' . html_entity_decode(get_the_title($p), ENT_QUOTES, 'UTF-8'), 'color' => SW_DC_GOLD, 'url' => get_permalink($p),
        'description' => mb_strimwidth(trim(html_entity_decode(wp_strip_all_tags(get_the_excerpt($p)), ENT_QUOTES, 'UTF-8')), 0, 300, ' …')
            . "\n\n[Jetzt lesen →](" . get_permalink($p) . ')',
        'author' => ['name' => 'Azeroth-Kurier · ' . wp_date('l, j. F Y', get_post_timestamp($p) ?: time())], 'footer' => sw_dc_footer()];
    $img = get_the_post_thumbnail_url($p, 'large');
    if ($img && sw_dc_public($img)) $e['image'] = ['url' => $img];
    return $e;
}

function sw_dc_embed_realmfirst(array $r): array {
    $name = !empty($r['is_bot']) ? (string) $r['name'] : 'Ein Abenteurer';
    $ach = (string) ($r['ach_name'] ?? 'Realm-First');
    $e = ['title' => '🏆 Realm-First: ' . $ach, 'color' => SW_DC_GOLD,
        'description' => '**' . $name . '** hat es als Erste(r) auf Silberwacht geschafft!', 'footer' => sw_dc_footer()];
    if (!empty($r['is_bot'])) $e['url'] = home_url('/charakter/' . rawurlencode($name) . '/');
    return $e;
}

function sw_dc_payload(array $embeds): array {
    $p = ['username' => 'Silberwacht', 'embeds' => array_values(array_slice($embeds, 0, 10)), 'allowed_mentions' => ['parse' => []]];
    $icon = get_site_icon_url(256);
    if ($icon && sw_dc_public($icon)) $p['avatar_url'] = $icon;
    return $p;
}

/** Sendet eine Nachricht. Ohne gültige Adresse: kein Aufruf. */
function sw_dc_send(array $payload, string $url = '') {
    $url = $url !== '' ? $url : sw_dc_url();
    if (!sw_dc_valid_url($url)) return new WP_Error('sw_dc_url', 'Keine gültige Webhook-Adresse eingetragen.');
    $r = wp_remote_post($url, ['timeout' => 6, 'headers' => ['Content-Type' => 'application/json'],
        'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    if (is_wp_error($r)) return $r;
    $code = (int) wp_remote_retrieve_response_code($r);
    return $code >= 200 && $code < 300 ? true : new WP_Error('sw_dc_http', 'Discord antwortete mit HTTP ' . $code . ': ' . mb_substr(wp_remote_retrieve_body($r), 0, 200));
}

// ---------------------------------------------------------------- Erkennen
/**
 * Sammelt neue Ereignisse seit den Merkern und führt die Merker nach.
 * $post=false: nur Merker setzen (nichts senden). Gibt die (gesendeten oder zu sendenden) Embeds zurück.
 */
function sw_dc_collect(bool $post): array {
    $marks = get_option('sw_dc_marks', null);
    // SW-769: auch nach langer Pause (Funktion war aus, Cron stand) nur Merker setzen – sonst kämen alte Belagerungen/Zeitungen
    $first = !is_array($marks) || time() - (int) ($marks['lauf'] ?? 0) > 3600;
    $marks = is_array($marks) ? $marks : [];
    $marks += ['sieges' => [], 'hist' => 0, 'post' => 0, 'ach' => 0];
    $embeds = [];

    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if ($db) {
        $n = sw_lm_db_names();
        // Belagerung beginnt
        foreach (sw_lm_rows($db, "SELECT city, name, started, remaining, attackers + attacker_bots AS attackers, defenders + defender_bots AS defenders
            FROM {$n['char']}.sw_livemap_events WHERE type = 'siege' AND upd >= UNIX_TIMESTAMP() - 60") as $s) {
            $key = (int) $s['city'] . '-' . (int) $s['started'];
            if (in_array($key, $marks['sieges'], true)) continue;
            $marks['sieges'][] = $key;
            if (!$first && sw_dc_enabled('siege_start')) $embeds[] = sw_dc_embed_siege_start($s);
        }
        $marks['sieges'] = array_slice($marks['sieges'], -20);
        // Belagerung endet
        $hist = sw_lm_rows($db, "SELECT * FROM {$n['char']}.sw_livemap_siege_history WHERE id > " . (int) $marks['hist'] . " ORDER BY id LIMIT 10");
        foreach ($hist as $h) {
            $marks['hist'] = max((int) $marks['hist'], (int) $h['id']);
            if (!$first && sw_dc_enabled('siege_end')) $embeds[] = sw_dc_embed_siege_end($h);
        }
        if ($first) $marks['hist'] = (int) (sw_lm_rows($db, "SELECT MAX(id) AS m FROM {$n['char']}.sw_livemap_siege_history")[0]['m'] ?? 0);
        // Realm-Firsts
        $ids = sw_dc_realmfirst_ids();
        if ($ids) {
            $in = implode(',', array_map('intval', array_keys($ids)));
            $since = $first ? PHP_INT_MAX : (int) $marks['ach'];
            if ($first) {
                $marks['ach'] = max(time(), (int) (sw_lm_rows($db, "SELECT MAX(date) AS m FROM {$n['char']}.character_achievement WHERE achievement IN ($in)")[0]['m'] ?? 0));
            } else {
                foreach (sw_lm_rows($db, "SELECT ca.achievement, ca.date, c.name, UPPER(a.username) LIKE 'RNDBOT%' AS is_bot
                    FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
                    LEFT JOIN {$n['auth']}.account a ON a.id = c.account
                    WHERE ca.achievement IN ($in) AND ca.date > $since ORDER BY ca.date LIMIT 10") as $r) {
                    $marks['ach'] = max((int) $marks['ach'], (int) $r['date']);
                    $r['ach_name'] = $ids[$r['achievement']] ?? 'Realm-First';
                    if (sw_dc_enabled('realmfirst')) $embeds[] = sw_dc_embed_realmfirst($r);
                }
            }
        }
        mysqli_close($db);
    }
    // Zeitung
    $q = get_posts(['category_name' => 'tageszeitung', 'post_status' => 'publish', 'numberposts' => 3, 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true]);
    if ($first) {
        $marks['post'] = $q ? (int) $q[0]->ID : 0;
    } else {
        foreach (array_reverse($q) as $p) {
            if ((int) $p->ID <= (int) $marks['post']) continue;
            $marks['post'] = (int) $p->ID;
            if (sw_dc_enabled('zeitung')) $embeds[] = sw_dc_embed_zeitung($p);
        }
    }

    // Taverne: neue Themen (features/taverne-web.php, SW-74)
    if (function_exists('sw_tav_web_discord')) {
        $tav = sw_tav_web_discord($marks, $first);
        if (sw_dc_enabled('taverne')) $embeds = array_merge($embeds, $tav);
    }

    // Weitere Ziele (SW-722: Aushang im Schankraum) bekommen dieselben Meldungen, auch wenn Discord selbst nicht sendet
    if (!$first && $embeds) do_action('sw_dc_neu', $embeds);

    $sent = [];
    if ($post && $embeds) {
        foreach (array_chunk($embeds, 5) as $chunk) {
            $r = sw_dc_send(sw_dc_payload($chunk));
            sw_dc_log(is_wp_error($r) ? 'Fehler: ' . $r->get_error_message() : count($chunk) . ' Meldung(en) gesendet: ' . implode(' · ', array_column($chunk, 'title')));
            if (is_wp_error($r)) break;
            $sent = array_merge($sent, $chunk);
        }
    }
    $marks['lauf'] = time();
    update_option('sw_dc_marks', $marks, false);
    return $post ? $sent : $embeds;
}

function sw_dc_log(string $msg): void {
    $log = (array) get_option('sw_dc_log', []);
    array_unshift($log, wp_date('j.n. H:i') . ' – ' . $msg);
    update_option('sw_dc_log', array_slice($log, 0, 15), false);
}

// ---------------------------------------------------------------- Cron
add_action('init', function () {
    if (!wp_next_scheduled('sw_dc_pruefen') && isset(wp_get_schedules()['sw_5min'])) {
        wp_schedule_event(time() + 120, 'sw_5min', 'sw_dc_pruefen');
    }
});
add_action('sw_dc_pruefen', function () {
    $live = sw_sw_state('discord') === 'an' && sw_dc_valid_url(sw_dc_url());
    sw_dc_collect($live);
});

// ---------------------------------------------------------------- Admin (SW-807: Verwaltung → „Discord“, REST sw/v1/vw/discord; Vorschau + Test unten)
function sw_dc_samples(): array {
    $p = get_posts(['category_name' => 'tageszeitung', 'post_status' => 'publish', 'numberposts' => 1, 'suppress_filters' => true]);
    $out = [
        'Belagerung beginnt' => sw_dc_embed_siege_start(['city' => 4, 'name' => 'Orgrimmar', 'remaining' => 1500, 'attackers' => 42, 'defenders' => 35]),
        'Belagerung endet' => sw_dc_embed_siege_end(['city' => 0, 'name' => 'Sturmwind', 'started' => time() - 1700, 'ended' => time(), 'outcome' => 'gehalten',
            'max_attackers' => 3, 'max_attacker_bots' => 40, 'max_defenders' => 2, 'max_defender_bots' => 31]),
        'Realm-First' => sw_dc_embed_realmfirst(['name' => 'Beispielbot', 'is_bot' => 1, 'ach_name' => 'Erster Stufe-80-Charakter des Realms!']),
    ];
    if ($p) $out['Neue Zeitung'] = sw_dc_embed_zeitung($p[0]);
    return $out;
}

/** Zustand für die Verwaltung. Die Webhook-Adresse ist ein Geheimnis: nur „gesetzt“ + letzte 4 Zeichen, nie der Klartext. */
function sw_dc_zustand(): array {
    $url = sw_dc_url();
    $typen = [];
    foreach (SW_DC_TYPES as $k => $l) $typen[] = ['key' => $k, 'label' => $l, 'an' => sw_dc_enabled($k)];
    $proben = [];
    foreach (sw_dc_samples() as $label => $e) $proben[] = ['label' => $label, 'embed' => $e];
    return [
        'url_gesetzt' => $url !== '',
        'url_gueltig' => $url !== '' && sw_dc_valid_url($url),
        'url_ende' => $url !== '' ? mb_substr($url, -4) : '',
        'typen' => $typen,
        'schalter' => sw_sw_state('discord'),
        'verlauf' => array_values(array_map('strval', (array) get_option('sw_dc_log', []))),
        'proben' => $proben,
    ];
}
if (function_exists('sw_vw_route')) {
    sw_vw_route('discord', '', 'GET', fn() => sw_dc_zustand());
    sw_vw_route('discord', 'speichern', 'POST', function (WP_REST_Request $r) {
        // Adresse nur überschreiben, wenn ein neuer Wert kommt (oder ausdrücklich entfernt wird)
        $neu = trim(sanitize_text_field((string) $r->get_param('url')));
        $loeschen = (bool) $r->get_param('url_loeschen');
        if ($neu !== '' && !sw_dc_valid_url($neu)) throw new InvalidArgumentException('Das ist keine Discord-Webhook-Adresse (https://discord.com/api/webhooks/…). Nicht gespeichert.');
        $alt = sw_dc_url();
        $url = $loeschen ? '' : ($neu !== '' ? $neu : $alt);
        $types = array_values(array_intersect(array_keys(SW_DC_TYPES), array_map('sanitize_key', (array) $r->get_param('typen'))));
        update_option('sw_dc_url', $url, false);
        update_option('sw_dc_types', $types, false);
        if ($url !== $alt) { delete_option('sw_dc_marks'); sw_dc_collect(false); } // neuer Kanal: nichts Altes nachposten
        error_log('[discord] gespeichert von ' . sw_vw_wer($r) . ($url !== $alt ? ' (Adresse geändert)' : ''));
        return sw_dc_zustand() + ['text_meldung' => 'Gespeichert.'];
    });
    sw_vw_route('discord', 'test', 'POST', function (WP_REST_Request $r) {
        if (!sw_dc_valid_url(sw_dc_url())) throw new InvalidArgumentException('Keine gültige Webhook-Adresse eingetragen.');
        $res = sw_dc_send(sw_dc_payload([['title' => '✅ Testmeldung von Silberwacht', 'color' => SW_DC_GOLD, 'url' => home_url('/'),
            'description' => 'Wenn du das liest, ist der Discord-Webhook richtig eingerichtet. Ab jetzt kommen hier Belagerungen, Zeitungsausgaben und Realm-Firsts an.',
            'footer' => sw_dc_footer()]]));
        sw_dc_log(is_wp_error($res) ? 'Test fehlgeschlagen: ' . $res->get_error_message() : 'Testmeldung gesendet');
        if (is_wp_error($res)) throw new InvalidArgumentException($res->get_error_message());
        return sw_dc_zustand() + ['text_meldung' => 'Testmeldung gesendet – schau in deinen Discord-Kanal.'];
    });
}
if (function_exists('sw_vw_umleiten')) sw_vw_umleiten('sw-dc', 'discord');

/** Grobe Vorschau eines Embeds im Discord-Look (nur im Admin). */
function sw_dc_preview_html(string $label, array $e): string {
    $h = '<div style="flex:1 1 320px;max-width:460px"><p><strong>' . esc_html($label) . '</strong></p>'
        . '<div style="background:#2b2d31;color:#dbdee1;border-left:4px solid #' . sprintf('%06X', (int) ($e['color'] ?? 0)) . ';border-radius:4px;padding:.7rem .9rem;font:14px/1.4 sans-serif">';
    if (!empty($e['author']['name'])) $h .= '<div style="font-size:12px;font-weight:600;margin-bottom:.3rem">' . esc_html($e['author']['name']) . '</div>';
    $h .= '<div style="font-weight:600;color:#00a8fc;margin-bottom:.3rem">' . esc_html($e['title'] ?? '') . '</div>';
    if (!empty($e['description'])) $h .= '<div style="white-space:pre-line">' . esc_html(preg_replace('/\*\*(.+?)\*\*|\[(.+?)\]\(.+?\)/u', '$1$2', $e['description'])) . '</div>';
    if (!empty($e['fields'])) {
        $h .= '<div style="display:flex;flex-wrap:wrap;gap:.3rem 1.2rem;margin-top:.5rem">';
        foreach ($e['fields'] as $f) $h .= '<div><div style="font-size:12px;font-weight:600">' . esc_html($f['name']) . '</div><div>' . esc_html($f['value']) . '</div></div>';
        $h .= '</div>';
    }
    if (!empty($e['image']['url'])) $h .= '<img src="' . esc_url($e['image']['url']) . '" alt="" style="max-width:100%;border-radius:4px;margin-top:.5rem">';
    return $h . '<div style="font-size:11px;opacity:.7;margin-top:.5rem">' . esc_html($e['footer']['text'] ?? '') . '</div></div></div>';
}
