<?php
/*
 * Schankraum (Chat, Stoat-Fork) – Deckard Cain sitzt in der Haupthalle und lässt sich ansprechen (SW-767, Epic SW-698).
 * Antworten kommen aus „Fragt Cain“ (features/fragt_cain.php: Wissensindex, feste Antworten, Lore-Sieb, Zwischenspeicher, Tagesbudget).
 *
 * Schalter: Option sw_src_an = an (Vorgabe aus) UND Funktion „schankraum“ nicht aus UND Spielschalter „fragt-cain“ nicht aus.
 *
 * Wann Cain antwortet (nie auf Bots, Spiegelungen aus dem Spiel, den Systemnutzer oder sich selbst; nie in „Aushang“):
 *   - Erwähnung (<@Cain-ID>), „@Cain“/„@Deckard Cain“ im Text oder ein Satz, der mit „Cain,“ beginnt,
 *   - eine Antwort auf eine seiner Nachrichten,
 *   - jede Direktnachricht an ihn (Flüstern).
 * Eingang: Halle über den Redis-Strom sw:schankraum:verlauf (eigener Merker sw_src_letzte), Direktnachrichten über sein eigenes
 *   Bot-Konto (GET /users/dms, Merker sw_src_dm). Anstoß: POST /wp-json/sw/v1/schankraum-cain-anstoss (Chatfenster, Brücke) –
 *   antwortet sofort und arbeitet danach; sonst WP-Cron alle 60 s. Nach einem Gespräch hört der Takt 3 min lang alle 5 s hin.
 * Frage → Zeile in acore_characters.sw_cain_frage (guid/konto/Fraktion des gewählten Helden der Website; ohne Helden guid
 *   4 000 000 000 + Website-ID, konto 0, Fraktion 0 = beide) und
 *   sw_cain_eine() wie im Spiel: dieselbe Tageskasse, derselbe Zwischenspeicher, dasselbe Gedächtnis je Charakter. Die Zeile wird
 *   gleich beim Einfügen als „arbeit“ markiert, damit der Spiel-Takt sie nicht auch nimmt; das Lua liefert nur eigene IDs aus.
 * Grenzen: je Chat-Nutzer und Tag sw_src_je_nutzer (Vorgabe 30), je Lauf 4 Antworten.
 * Konto: Stoat-Bot des Systemnutzers („Cain“, Anzeigename „Deckard Cain“, Bild aus dem Theme), lazy beim ersten Lauf, Option sw_src_bot.
 *
 * WP-CLI:  wp eval 'sw_src_lauf();'                       einen Lauf jetzt
 *          wp eval 'print_r(sw_src_bot_konto(true));'      Konto anlegen/prüfen
 */
defined('ABSPATH') || exit;

const SW_SRC_STROM = 'sw:schankraum:verlauf';
const SW_SRC_JE_LAUF = 4;
const SW_SRC_SPERR_KAT = ['Aushang'];
const SW_SRC_HOEREN = 180;   // s nach der letzten Antwort: Takt hört öfter hin (Direktnachrichten aus dem großen Client)

function sw_src_an(): bool {
    // Hintergrundarbeit: Stand „nicht aus“ wie Meldungen/Post – sw_sw_on() hinge bei „vorschau“ am Besucher (Brücke, Cron = anonym)
    if (get_option('sw_src_an', 'aus') !== 'an' || !function_exists('sw_sw_state') || sw_sw_state('schankraum') === 'aus') return false;
    if (!function_exists('sw_sr_api') || !function_exists('sw_cain_eine') || !function_exists('sw_cain_mysql')) return false;
    $db = sw_cain_mysql();
    return $db && sw_cain_schalter($db) !== 'aus';
}

function sw_src_log(string $art, string $text): void {
    $l = get_option('sw_src_log', []);
    $l = is_array($l) ? $l : [];
    array_unshift($l, ['t' => time(), 'art' => $art, 'text' => mb_substr($text, 0, 300)]);
    update_option('sw_src_log', array_slice($l, 0, 50), false);
}

// ---------------------------------------------------------------- Takt
add_filter('cron_schedules', function ($s) {
    $s['sw_src_60'] = ['interval' => 60, 'display' => 'Schankraum-Cain (60 s)'];
    return $s;
});
add_action('init', function () {
    if (!wp_next_scheduled('sw_src_takt')) wp_schedule_event(time() + 30, 'sw_src_60', 'sw_src_takt');
});
add_action('sw_src_takt', function () {
    if (!sw_src_an()) return;
    $ende = time() + 50;
    do {
        sw_src_lauf();
        if (time() - (int) get_option('sw_src_zuletzt', 0) > SW_SRC_HOEREN) break;   // ruhig: einmal je Minute reicht
        sleep(5);
    } while (time() < $ende);
});

add_action('rest_api_init', function () {
    // Löst nur „neue Nachrichten an Cain abarbeiten“ aus und gibt nichts heraus – darum ohne Anmeldung (wie sw-cain/v1/anstoss).
    register_rest_route('sw/v1', '/schankraum-cain-anstoss', ['methods' => ['POST'], 'permission_callback' => '__return_true',
        'callback' => function () {
            if (!sw_src_an()) return new WP_REST_Response(['ok' => false], 200);
            // höchstens alle 2 s ein Lauf; das Warten auf den Strom (Brücke schreibt nach ~1–3 s) übernimmt der Lauf selbst
            if (get_transient('sw_src_anstoss')) return new WP_REST_Response(['ok' => true, 'spaeter' => true], 202);
            set_transient('sw_src_anstoss', 1, 2);
            add_action('shutdown', function () {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                ignore_user_abort(true);
                for ($i = 0; $i < 4; $i++) {   // Brücke und Strom brauchen einen Moment – kurz nachsehen, bis etwas kam
                    if (sw_src_lauf() > 0) break;
                    sleep(2);
                }
            });
            return new WP_REST_Response(['ok' => true], 202);
        }]);
});

// ---------------------------------------------------------------- Konto
function sw_src_api_bot(string $methode, string $pfad, $daten, string $token): array {
    $r = wp_remote_request('http://schankraum-api:14702' . $pfad, ['method' => $methode, 'timeout' => 8,
        'headers' => ['Content-Type' => 'application/json', 'X-Bot-Token' => $token],
        'body' => $daten === null ? null : wp_json_encode($daten, JSON_UNESCAPED_UNICODE)]);
    if (is_wp_error($r)) return [0, $r->get_error_message()];
    return [(int) wp_remote_retrieve_response_code($r), json_decode(wp_remote_retrieve_body($r), true)];
}

/** Systemsitzung (wie die Hüter); $t wird gesetzt, der Aufrufer meldet ab. */
function sw_src_sitzung(string &$t): bool {
    if ($t !== '') return true;
    [$c, $s] = sw_sr_api('POST', '/auth/session/silberwacht', null, '', ['X-Sw-Nutzer' => '0', 'X-Sw-Name' => 'Silberwacht']);
    if ($c !== 200 || ($s['result'] ?? '') !== 'Success' || empty($s['token'])) { sw_src_log('fehler', 'Systemanmeldung fehlgeschlagen (HTTP ' . $c . ')'); return false; }
    $t = (string) $s['token'];
    return true;
}

/** Cains Chat-Konto [id, token]; legt es beim ersten Mal an (Bot des Systemnutzers), lädt in die Haupthalle ein, setzt Name/Bild/Profil. */
function sw_src_bot_konto(bool $pruefen = false): ?array {
    $b = get_option('sw_src_bot', []);
    $b = is_array($b) ? $b : [];
    if (!$pruefen && !empty($b['id']) && !empty($b['token']) && empty($b['offen'])) return [(string) $b['id'], (string) $b['token']];
    if (function_exists('sw_sperre') && !sw_sperre('src:konto', 30)) return null;
    $t = '';
    try {
        if (empty($b['id'])) {
            if (!sw_src_sitzung($t)) return null;
            [$c, $d] = sw_sr_api('POST', '/bots/create', ['name' => 'Cain'], $t);
            if ($c !== 200 || empty($d['_id']) || empty($d['token'])) { sw_src_log('fehler', 'Bot anlegen fehlgeschlagen (HTTP ' . $c . ')'); return null; }
            $b = ['id' => (string) $d['_id'], 'token' => (string) $d['token'], 'offen' => 1];
            update_option('sw_src_bot', $b, false);
        }
        if (!empty($b['offen'])) {
            if (!sw_src_sitzung($t)) return null;
            $halle = sw_sr_env('SW_SCHANKRAUM_HAUPTHALLE');
            [$c2] = preg_match('/^[0-9A-Z]{26}$/', $halle) ? sw_sr_api('POST', '/bots/' . $b['id'] . '/invite', ['server' => $halle], $t) : [0];
            if (!in_array($c2, [200, 204, 409], true)) { sw_src_log('fehler', 'Einladung in die Haupthalle fehlgeschlagen (HTTP ' . $c2 . ')'); return null; }
            // Anzeigename, Profiltext, Bild (Bild ist Kür: scheitert das Hochladen, bleibt Cain ohne)
            $profil = ['display_name' => 'Deckard Cain', 'profile' => ['content' => "Chronist und Gelehrter, letzter der Horadrim.\n"
                . "Sprecht mich mit @Cain an oder flüstert mir – ich schlage für Euch in meinen Büchern nach: Quests, Orte, Gegner, Beute und die alten Geschichten."]];
            if ($av = sw_src_bild_hochladen((string) $b['token'])) $profil['avatar'] = $av;
            [$c3] = sw_src_api_bot('PATCH', '/users/@me', $profil, (string) $b['token']);
            if ($c3 !== 200) sw_src_log('fehler', 'Profil setzen: HTTP ' . $c3);
            unset($b['offen']);
            update_option('sw_src_bot', $b, false);
            sw_src_log('konto', 'Chat-Konto „Deckard Cain“ bereit (' . $b['id'] . ')');
        }
        return [(string) $b['id'], (string) $b['token']];
    } finally {
        if ($t !== '') { try { sw_sr_api('POST', '/auth/session/logout', null, $t); } catch (Throwable $e) {} }
        if (function_exists('sw_sperre_frei')) sw_sperre_frei('src:konto');
    }
}

/** Cains Bild aus dem Theme an den Datei-Dienst (Ablage avatars). Rückgabe Datei-ID oder ''. */
function sw_src_bild_hochladen(string $token): string {
    $datei = get_theme_root() . '/sw/assets/chronist/deckard-cain.jpg';
    if (!is_readable($datei)) return '';
    $g = 'swgrenze' . bin2hex(random_bytes(6));
    $koerper = "--$g\r\nContent-Disposition: form-data; name=\"file\"; filename=\"deckard-cain.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n"
        . file_get_contents($datei) . "\r\n--$g--\r\n";
    $r = wp_remote_post('http://schankraum-autumn:14704/avatars', ['timeout' => 15, 'body' => $koerper,
        'headers' => ['X-Bot-Token' => $token, 'Content-Type' => 'multipart/form-data; boundary=' . $g]]);
    $d = is_wp_error($r) ? [] : (array) json_decode(wp_remote_retrieve_body($r), true);
    if (empty($d['id'])) sw_src_log('fehler', 'Bild hochladen: ' . (is_wp_error($r) ? $r->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($r)));
    return (string) ($d['id'] ?? '');
}

/** Chat-ID von Cain ('' solange es kein Konto gibt) – fürs Chatfenster. */
function sw_src_id(): string {
    $b = get_option('sw_src_bot', []);
    return is_array($b) ? (string) ($b['id'] ?? '') : '';
}

// ---------------------------------------------------------------- Eingang
/** Neue Einträge aus dem Verlaufsstrom ab dem eigenen Merker (beim ersten Mal nur das Ende merken). */
function sw_src_strom(): array {
    if (!function_exists('sw_atom_redis') || !($r = sw_atom_redis())) return [];
    try {
        $pre = $r->getOption(Redis::OPT_PREFIX);
        if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, '');
        try {
            $letzte = (string) get_option('sw_src_letzte', '');
            if ($letzte === '') {
                $e = $r->xRevRange(SW_SRC_STROM, '+', '-', 1);
                update_option('sw_src_letzte', is_array($e) && $e ? (string) array_key_first($e) : '0-0', false);
                return [];
            }
            $x = $r->xRead([SW_SRC_STROM => $letzte], 100);
        } finally {
            if ($pre !== '' && $pre !== false) $r->setOption(Redis::OPT_PREFIX, $pre);
        }
    } catch (Throwable $e) {
        error_log('[sw-src] Redis: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ((array) ($x[SW_SRC_STROM] ?? []) as $id => $f) $out[(string) $id] = (array) $f;
    if ($out) update_option('sw_src_letzte', (string) array_key_last($out), false);
    return $out;
}

/** Ist Cain gemeint? $cain = seine Chat-ID. Gibt die Frage ohne Anrede zurück oder null. */
function sw_src_gemeint(string $text, string $erwaehnt, string $cain): ?string {
    $text = trim($text);
    $ja = $cain !== '' && (strpos($erwaehnt, $cain) !== false || strpos($text, '<@' . $cain . '>') !== false);
    $ja = $ja || preg_match('/(^|\s)@(deckard[\s_]*)?cain\b/iu', $text) || preg_match('/^\s*(deckard\s+)?cain\s*[,:!]/iu', $text);
    if (!$ja) return null;
    return sw_src_frage_saeubern($text, $cain);
}

function sw_src_frage_saeubern(string $text, string $cain): string {
    $t = $cain !== '' ? str_replace('<@' . $cain . '>', ' ', $text) : $text;
    $t = preg_replace('/(^|\s)@(deckard[\s_]*)?cain\b[,:!]?/iu', ' ', $t);
    $t = preg_replace('/^\s*(deckard\s+)?cain\s*[,:!]/iu', ' ', $t);
    $t = preg_replace('/<@[0-9A-Z]{26}>/', '', $t);   // andere Erwähnungen
    return trim(preg_replace('/\s+/u', ' ', $t));
}

// ---------------------------------------------------------------- Lauf
/** Ein Lauf: Halle + Direktnachrichten. Rückgabe: Zahl der Antworten. */
function sw_src_lauf(): int {
    if (!sw_src_an()) return 0;
    if (function_exists('sw_sperre') && !sw_sperre('src:lauf', 120)) return 0;
    $n = 0;
    $t = '';
    try {
        $bot = sw_src_bot_konto();
        if (!$bot) return 0;
        [$cain, $token] = $bot;
        $plan = [];   // [kanal, nachricht, autor, wp, frage, art]

        // Halle (Redis-Strom); Antwort auf eine Cain-Nachricht erkennt der Lauf an der Autor-ID der Bezugsnachricht
        foreach (sw_src_strom() as $id => $f) {
            $text = (string) ($f['text'] ?? '');
            if ($text === '' || !empty($f['bot']) && $f['bot'] !== '0' || ($f['maske'] ?? '') !== '' || ($f['autor_name'] ?? '') === 'Silberwacht') continue;
            if (($f['autor'] ?? '') === $cain || in_array((string) ($f['kategorie'] ?? ''), SW_SRC_SPERR_KAT, true) || empty($f['kanal'])) continue;
            if (time() - (int) floor(((int) explode('-', $id)[0]) / 1000) > 600) continue;   // nichts Altes nachholen
            $frage = sw_src_gemeint($text, (string) ($f['erwaehnt'] ?? ''), $cain);
            if ($frage === null && !empty($f['antwort_auf'])) {
                [$c, $m] = sw_src_api_bot('GET', '/channels/' . $f['kanal'] . '/messages/' . explode(',', (string) $f['antwort_auf'])[0], null, $token);
                if ($c === 200 && ($m['author'] ?? '') === $cain) $frage = sw_src_frage_saeubern($text, $cain);
            }
            if ($frage !== null) $plan[] = [(string) $f['kanal'], (string) $f['nachricht'], (string) $f['autor'], (int) ($f['wp'] ?? 0), $frage, 'halle'];
        }

        // Direktnachrichten an Cain (sein eigenes Konto)
        $merker = get_option('sw_src_dm', []);
        $merker = is_array($merker) ? $merker : [];
        [$c, $dms] = sw_src_api_bot('GET', '/users/dms', null, $token);
        foreach ($c === 200 && is_array($dms) ? $dms : [] as $k) {
            if (($k['channel_type'] ?? '') !== 'DirectMessage' || empty($k['last_message_id'])) continue;
            $cid = (string) $k['_id'];
            $stand = (string) ($merker[$cid] ?? '');
            if ($stand === '') {   // neuer Kanal: ab jetzt zuhören, die letzte Nachricht aber beantworten, wenn sie frisch ist
                $stand = '00000000000000000000000000';
            }
            if ((string) $k['last_message_id'] <= $stand) continue;
            [$c2, $liste] = sw_src_api_bot('GET', '/channels/' . $cid . '/messages?after=' . $stand . '&sort=Oldest&limit=10', null, $token);
            $liste = is_array($liste) ? ($liste['messages'] ?? $liste) : [];
            foreach ($c2 === 200 ? $liste : [] as $m) {
                $merker[$cid] = max((string) ($merker[$cid] ?? ''), (string) $m['_id']);
                if (($m['author'] ?? '') === $cain || !empty($m['system']) || trim((string) ($m['content'] ?? '')) === '') continue;
                if (time() - (int) floor(sw_src_ulid_ms((string) $m['_id']) / 1000) > 600) continue;
                $plan[] = [$cid, (string) $m['_id'], (string) $m['author'], 0, sw_src_frage_saeubern((string) $m['content'], $cain), 'dm'];
            }
            $merker[$cid] = max((string) ($merker[$cid] ?? ''), (string) $k['last_message_id']);
        }
        update_option('sw_src_dm', $merker, false);

        foreach ($plan as [$kanal, $nachricht, $autor, $wp, $frage, $art]) {
            if ($n >= SW_SRC_JE_LAUF) { sw_src_log('aus', 'mehr als ' . SW_SRC_JE_LAUF . ' Fragen in einem Lauf – Rest bleibt liegen'); break; }
            if (sw_src_antworten($kanal, $nachricht, $autor, $wp, $frage, $art, $token)) $n++;
        }
    } catch (Throwable $e) {
        error_log('[sw-src] ' . $e->getMessage());
        sw_src_log('fehler', 'Lauf abgebrochen: ' . $e->getMessage());
    } finally {
        if (function_exists('sw_sperre_frei')) sw_sperre_frei('src:lauf');
    }
    if ($n) update_option('sw_src_zuletzt', time(), false);
    return $n;
}

function sw_src_ulid_ms(string $id): int {
    $z = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $n = 0;
    foreach (str_split(strtoupper(substr($id, 0, 10))) as $ch) {
        $i = strpos($z, $ch);
        if ($i === false) return 0;
        $n = $n * 32 + $i;
    }
    return $n;
}

/** Eine Frage beantworten und als Cain senden (in der Halle als Antwort auf die Nachricht). */
function sw_src_antworten(string $kanal, string $nachricht, string $autor, int $wp, string $frage, string $art, string $token): bool {
    if (!$wp && function_exists('sw_sr_zuordnung')) $wp = (int) (sw_sr_zuordnung([$autor])['chat'][$autor] ?? 0);
    $heute = wp_date('Ymd');
    $schluessel = 'src:n:' . ($wp ?: $autor) . ':' . $heute;
    $zahl = (int) get_transient($schluessel);
    $grenze = (int) get_option('sw_src_je_nutzer', 30);
    $senden = function (string $txt) use ($kanal, $nachricht, $art, $token) {
        $body = ['content' => mb_substr($txt, 0, 1900)];
        if ($art === 'halle') $body['replies'] = [['id' => $nachricht, 'mention' => true]];
        $r = wp_remote_post('http://schankraum-api:14702/channels/' . $kanal . '/messages', ['timeout' => 8,
            'headers' => ['Content-Type' => 'application/json', 'X-Bot-Token' => $token, 'Idempotency-Key' => substr(md5('cain' . $nachricht), 0, 20)],
            'body' => wp_json_encode($body, JSON_UNESCAPED_UNICODE)]);
        return !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200;
    };
    if ($zahl >= $grenze) {
        if ($zahl === $grenze) $senden('Verzeiht, mein Freund – für heute habe ich Euch genug aus meinen Büchern vorgelesen. Kommt morgen wieder.');
        set_transient($schluessel, $zahl + 1, DAY_IN_SECONDS);
        return false;
    }
    if (mb_strlen($frage) < 3) {
        $ok = $senden('Ja, mein Freund? Fragt mich nach einer Quest, einem Ort, einem Gegner oder einer alten Geschichte – ich schlage für Euch nach.');
        return $ok;
    }
    set_transient($schluessel, $zahl + 1, DAY_IN_SECONDS);

    $held = $wp && function_exists('sw_srsp_held') ? sw_srsp_held($wp) : null;
    $r = sw_src_fragen($frage, $held, $wp);
    if (!$r) return false;
    $txt = sw_src_text($r);
    if (!$senden($txt)) { sw_src_log('fehler', 'Senden fehlgeschlagen in ' . $kanal); return false; }
    sw_src_log($art, mb_substr($frage, 0, 80) . ' → ' . mb_substr((string) $r['text'], 0, 120) . ' [' . ($r['weg'] ?? '') . ']');
    return true;
}

/** Frage über die Tabelle von „Fragt Cain“ beantworten lassen (Kasse, Zwischenspeicher, Gedächtnis je Charakter). */
function sw_src_fragen(string $frage, ?array $held, int $wp = 0): ?array {
    $db = sw_cain_mysql();
    if (!$db) return null;
    $tab = sw_cain_tab();
    if (!@mysqli_query($db, "SELECT 1 FROM $tab LIMIT 0")) { sw_src_log('fehler', 'Tabelle sw_cain_frage fehlt (legt das Spiel an)'); return null; }
    $guid = (int) ($held['guid'] ?? 0);
    $konto = 0;
    if ($guid) {
        $z = mysqli_fetch_row(mysqli_query($db, 'SELECT account FROM ' . sw_lm_db_names()['char'] . '.characters WHERE guid = ' . $guid));
        $konto = (int) ($z[0] ?? 0);
    }
    // Ohne Helden: eigene Kennung je Website-Konto (4 000 000 000 + ID), sonst teilten sich alle „guid 0“ ein Gedächtnis (Anschlussfragen)
    if (!$guid && $wp > 0) $guid = 4000000000 + $wp;
    $fraktion = $held ? ((int) $held['fraktion'] === 0 ? 1 : 2) : 0;   // sw_srsp_held: 0 Allianz, 1 Horde → Cain: 1/2, 0 = beide
    $marke = bin2hex(random_bytes(8));
    $esc = fn($s) => "'" . mysqli_real_escape_string($db, (string) $s) . "'";
    // Name mit Kennung „Chat:“, damit Auswertungen Chat und Spiel trennen können
    $ok = mysqli_query($db, "INSERT INTO $tab (konto, guid, name, fraktion, stufe, zone, frage, zustand, arbeiter, versuche, ts, ts_antwort) VALUES ("
        . $konto . ', ' . $guid . ', ' . $esc(mb_substr('Chat:' . ($held['name'] ?? ''), 0, 24)) . ', ' . $fraktion . ', 0, 0, ' . $esc(mb_substr($frage, 0, 1200))
        . ", 'arbeit', '$marke', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())");
    if (!$ok) { sw_src_log('fehler', 'Frage speichern: ' . mysqli_error($db)); return null; }
    $id = (int) mysqli_insert_id($db);
    $z = mysqli_fetch_assoc(mysqli_query($db, "SELECT * FROM $tab WHERE id = $id"));
    if (!$z) return null;
    sw_cain_eine($db, $z);
    $fertig = mysqli_fetch_assoc(mysqli_query($db, "SELECT antwort, weg FROM $tab WHERE id = $id"));
    mysqli_query($db, "UPDATE $tab SET zustand = 'geliefert' WHERE id = $id AND zustand = 'fertig'");
    $a = json_decode((string) ($fertig['antwort'] ?? ''), true);
    return is_array($a) && !empty($a['text']) ? $a : null;
}

/** Chat-Text aus Cains Antwort: Text, darunter bis zu drei Belege als Links auf die Website. */
function sw_src_text(array $r): string {
    $txt = trim((string) $r['text']);
    $links = [];
    foreach (array_slice((array) ($r['belege'] ?? []), 0, 3) as $b) {
        $titel = trim((string) ($b['titel'] ?? ''));
        if ($titel === '') continue;
        $titel = str_replace(['[', ']'], ['(', ')'], $titel);
        $links[] = function_exists('sw_sr_verweis_url')
            ? '[' . $titel . '](' . home_url(sw_src_verweis_pfad($titel, (string) ($b['verweis'] ?? ''))) . ')'
            : $titel;
    }
    if ($links) $txt .= "\n📖 " . implode(' · ', $links);
    return $txt;
}

/** Website-Weg zu einem Beleg: Gegenstände über die Gegenstandssuche, alles andere über die allgemeine Suche (schankraum-verweis). */
function sw_src_verweis_pfad(string $titel, string $verweis): string {
    $b = str_starts_with($verweis, 'i:') ? '&b=items' : '';
    return '/wp-json/sw/v1/schankraum-verweis?q=' . rawurlencode($titel) . $b;
}
