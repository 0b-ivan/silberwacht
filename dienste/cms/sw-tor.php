<?php
/*
 * Plugin Name: SW Eingangstor
 * Description: Losungswörter für das Tor vor der öffentlichen Domain (Verwaltung → Eingangstor, SW-807).
 *              Das Tor selbst sitzt im Caddy auf Hetzner (~/dl-caddy, Seite /data/sw-tor/index.html): Ohne Cookie
 *              sw_tor = sha256("silberwacht-tor|" + Wort normalisiert) gibt es nur die Eingangsseite.
 *              Hetzner holt jede Minute /?sw_tor_liste=1 (Kopfzeile X-SW-Tor = Option sw_tor_geheim) ab:
 *              Zeile 1 „an“/„aus“, danach ein Hash je Wort. Die Wörter selbst verlassen WordPress nie.
 *              Abgleich auf Hetzner: ~/sw-tor/sync.sh (cron), schreibt /data/sw-tor/regel.caddy und lädt Caddy neu.
 *
 *              Nutzung: WordPress sieht das Cookie bei jedem Seitenaufruf und zählt je Wort und Tag Eintritte
 *              (neuer Browser, Merker-Cookie sw_tor_z), Seitenaufrufe und angelegte Konten (Tabelle sw_tor_nutzung).
 *              Gast-Wörter (art = gast): Wer damit eingetreten ist, sieht alles, kann aber kein Konto anlegen –
 *              die Registrierung ist für ihn aus. Wörter mit „bis“ fallen nach dem Tag aus der Liste für Hetzner.
 */
defined('ABSPATH') || exit;

const SW_TOR_SALZ = 'silberwacht-tor|';

/** Gleiche Normalisierung wie die Eingangsseite (JS): NFC, klein, ä→ae ö→oe ü→ue ß→ss, nur a–z und 0–9. */
function sw_tor_norm(string $w): string {
    if (class_exists('Normalizer')) $w = (string) Normalizer::normalize($w, Normalizer::FORM_C);
    $w = mb_strtolower(trim($w), 'UTF-8');
    $w = strtr($w, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    return (string) preg_replace('/[^a-z0-9]/', '', $w);
}

function sw_tor_hash(string $w): string {
    return hash('sha256', SW_TOR_SALZ . sw_tor_norm($w));
}

/** ['aktiv' => bool, 'woerter' => [['wort' => …, 'notiz' => …, 'seit' => ts], …]] */
function sw_tor_get(): array {
    $o = get_option('sw_tor', []);
    $o = is_array($o) ? $o : [];
    return ['aktiv' => (bool) ($o['aktiv'] ?? true), 'woerter' => array_values((array) ($o['woerter'] ?? []))];
}

/** Abgelaufen ist ein Wort nach dem Ende des Tages „bis“ (Y-m-d, Zeitzone der Website). */
function sw_tor_abgelaufen(array $w): bool {
    $bis = (string) ($w['bis'] ?? '');
    return $bis !== '' && wp_date('Y-m-d') > $bis;
}

function sw_tor_gueltige(array $t): array {
    return array_values(array_filter($t['woerter'], fn($w) => !sw_tor_abgelaufen((array) $w)));
}

/** Genau der Text, den Hetzner abholt. */
function sw_tor_liste(array $t): string {
    $zeilen = [$t['aktiv'] ? 'an' : 'aus'];
    foreach (sw_tor_gueltige($t) as $w) $zeilen[] = sw_tor_hash((string) $w['wort']);
    return implode("\n", $zeilen) . "\n";
}

// ---------------------------------------------------------------- Wer ist da? (Cookie vom Tor)
/** Das Wort, mit dem dieser Browser eingetreten ist (+ 'hash'), sonst null. Im Heimnetz ohne Tor meist null. */
function sw_tor_besucher(): ?array {
    static $r = false;
    if ($r !== false) return $r;
    $r = null;
    $c = (string) ($_COOKIE['sw_tor'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $c)) return $r;
    foreach (sw_tor_get()['woerter'] as $w) {
        if (hash_equals(sw_tor_hash((string) $w['wort']), $c)) {
            $r = (array) $w + ['hash' => $c];
            break;
        }
    }
    return $r;
}

function sw_tor_ist_gast(): bool {
    $b = sw_tor_besucher();
    return $b !== null && ($b['art'] ?? 'voll') === 'gast';
}

// ---------------------------------------------------------------- Nutzung zählen
function sw_tor_tabelle(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_tor_nutzung';
}

function sw_tor_db(): void {
    if (get_option('sw_tor_db') === '1') return;
    global $wpdb;
    $wpdb->query('CREATE TABLE IF NOT EXISTS ' . sw_tor_tabelle() . ' (hash CHAR(64) NOT NULL, tag DATE NOT NULL, '
        . 'eintritte INT UNSIGNED NOT NULL DEFAULT 0, aufrufe INT UNSIGNED NOT NULL DEFAULT 0, konten INT UNSIGNED NOT NULL DEFAULT 0, '
        . 'zuletzt DATETIME NOT NULL, PRIMARY KEY (hash, tag)) ' . $wpdb->get_charset_collate());
    update_option('sw_tor_db', '1', true);
}

function sw_tor_zaehle(string $hash, string $spalte): void {
    if (!in_array($spalte, ['eintritte', 'aufrufe', 'konten'], true)) return;
    sw_tor_db();
    global $wpdb;
    $wpdb->query($wpdb->prepare('INSERT INTO ' . sw_tor_tabelle() . " (hash, tag, $spalte, zuletzt) VALUES (%s, %s, 1, %s) "
        . "ON DUPLICATE KEY UPDATE $spalte = $spalte + 1, zuletzt = VALUES(zuletzt)", $hash, wp_date('Y-m-d'), current_time('mysql')));
}

/** Seitenaufruf mit Tor-Cookie: zählt den Aufruf und beim ersten Mal in diesem Browser einen Eintritt. */
function sw_tor_besuch(): void {
    static $fertig = false;
    if ($fertig || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return;
    $fertig = true;
    $b = sw_tor_besucher();
    if ($b === null) return;
    $kurz = substr($b['hash'], 0, 16);
    if (($_COOKIE['sw_tor_z'] ?? '') !== $kurz) {
        sw_tor_zaehle($b['hash'], 'eintritte');
        if (!headers_sent()) {
            setcookie('sw_tor_z', $kurz, ['expires' => time() + YEAR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
        }
    }
    sw_tor_zaehle($b['hash'], 'aufrufe');
}
add_action('template_redirect', function () {
    if (is_feed() || is_robots() || is_favicon()) return;
    sw_tor_besuch();
}, 0);
add_action('login_init', 'sw_tor_besuch', 0);

// Konto angelegt: dem Wort gutschreiben und am Konto merken, über welches Wort es kam
add_action('user_register', function ($user_id) {
    $b = sw_tor_besucher();
    if ($b === null) return;
    sw_tor_zaehle($b['hash'], 'konten');
    update_user_meta((int) $user_id, 'sw_tor_wort', (string) $b['wort']);
}, 20);

// ---------------------------------------------------------------- Gast-Wörter: umsehen ja, Konto anlegen nein
add_filter('pre_option_users_can_register', function ($v) {
    return (!is_admin() && sw_tor_ist_gast()) ? 0 : $v;
});
add_filter('registration_errors', function ($errors) {
    if (sw_tor_ist_gast()) $errors->add('sw_tor_gast', '<strong>Fehler</strong>: Mit einem Gast-Losungswort kann man kein Konto anlegen.');
    return $errors;
}, 1);
// fest in Seiteninhalten stehende „Registrieren“-Links für Gäste ausblenden
add_action('wp_head', function () {
    if (sw_tor_ist_gast() && !is_user_logged_in()) echo '<style>a[href*="action=register"]{display:none!important}</style>' . "\n";
});
add_filter('login_message', function ($m) {
    if (!sw_tor_ist_gast() || is_user_logged_in()) return $m;
    return $m . '<p class="message">Du bist als Gast hier: Umsehen geht, ein Konto anlegen nicht. Für ein Konto brauchst du ein anderes Losungswort.</p>';
});

// ---------------------------------------------------------------- Abholung durch Hetzner
add_action('plugins_loaded', function () {
    if (!isset($_GET['sw_tor_liste'])) return;
    $geheim = (string) get_option('sw_tor_geheim', '');
    $kopf = (string) ($_SERVER['HTTP_X_SW_TOR'] ?? '');
    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex');
    if ($geheim === '' || !hash_equals($geheim, $kopf)) {
        status_header(403);
        echo "nein\n";
        exit;
    }
    // Hetzner meldet mit, welcher Stand bei ihm gerade gilt (sha256 der zuletzt übernommenen Liste)
    update_option('sw_tor_hetzner', [
        'zeit' => time(),
        'stand' => preg_replace('/[^0-9a-f]/', '', (string) ($_SERVER['HTTP_X_SW_TOR_STAND'] ?? '')),
    ], false);
    echo sw_tor_liste(sw_tor_get());
    exit;
}, 0);

// ---------------------------------------------------------------- Verwaltung (SW-807): /verwaltung/eingangstor
// Die Seite „Eingangstor“ liegt in der Verwaltung; WordPress liefert nur noch die Daten (REST sw/v1/vw/eingangstor/…).
// Das Geheimnis sw_tor_geheim und der Abruf /?sw_tor_liste=1 für Hetzner bleiben unberührt (Geheimnis wird nie ausgegeben).
// sw-features.php (sw_vw_route) wird vor diesem Plugin geladen; muplugins_loaded sichert die Reihenfolge zusätzlich ab.
add_action('muplugins_loaded', function () {
    if (!function_exists('sw_vw_route')) return;
    sw_vw_umleiten('sw-tor', 'eingangstor');
    sw_vw_route('eingangstor', '', 'GET', fn(WP_REST_Request $r) => sw_tor_rest_daten());
    sw_vw_route('eingangstor', 'neu', 'POST', function (WP_REST_Request $r) {
        $t = sw_tor_get();
        $wort = trim((string) $r->get_param('wort'));
        $notiz = sanitize_text_field((string) $r->get_param('notiz'));
        $art = sanitize_key((string) $r->get_param('art')) === 'gast' ? 'gast' : 'voll';
        $bis = (string) $r->get_param('bis');
        $bis = preg_match('/^\d{4}-\d{2}-\d{2}$/', $bis) ? $bis : '';
        $n = sw_tor_norm($wort);
        foreach ($t['woerter'] as $w) if (sw_tor_norm((string) $w['wort']) === $n) throw new InvalidArgumentException('Dieses Losungswort gibt es schon.');
        if (strlen($n) < 8) throw new InvalidArgumentException('Das Losungswort braucht mindestens 8 Buchstaben oder Ziffern (Leerzeichen und Satzzeichen zählen nicht).');
        if ($bis !== '' && $bis < wp_date('Y-m-d')) throw new InvalidArgumentException('„Gültig bis“ liegt in der Vergangenheit.');
        $t['woerter'][] = ['wort' => $wort, 'notiz' => $notiz, 'seit' => time(), 'art' => $art, 'bis' => $bis];
        update_option('sw_tor', $t, false);
        error_log('[sw-tor] Losungswort angelegt (' . $art . ') von ' . sw_vw_wer($r));
        return sw_tor_rest_daten() + ['meldung' => ($art === 'gast' ? 'Gast-Losungswort' : 'Losungswort') . ' „' . $wort . '“ angelegt.'];
    });
    sw_vw_route('eingangstor', 'weg', 'POST', function (WP_REST_Request $r) {
        $t = sw_tor_get();
        $i = (int) $r->get_param('nr');
        if (!isset($t['woerter'][$i])) throw new InvalidArgumentException('Dieses Losungswort gibt es nicht mehr.');
        if ($t['aktiv'] && !sw_tor_abgelaufen($t['woerter'][$i]) && count(sw_tor_gueltige($t)) <= 1) {
            throw new InvalidArgumentException('Das letzte gültige Losungswort kann nicht weg, solange das Tor an ist – sonst käme niemand mehr herein, auch du nicht.');
        }
        $alt = (string) $t['woerter'][$i]['wort'];
        array_splice($t['woerter'], $i, 1);
        update_option('sw_tor', $t, false);
        error_log('[sw-tor] Losungswort entfernt von ' . sw_vw_wer($r));
        return sw_tor_rest_daten() + ['meldung' => 'Losungswort „' . $alt . '“ entfernt. Wer damit eingetreten ist, muss beim nächsten Besuch ein anderes eingeben.'];
    });
    sw_vw_route('eingangstor', 'schalter', 'POST', function (WP_REST_Request $r) {
        $t = sw_tor_get();
        $an = filter_var($r->get_param('aktiv'), FILTER_VALIDATE_BOOLEAN);
        if ($an && !sw_tor_gueltige($t)) throw new InvalidArgumentException('Lege zuerst ein Losungswort an.');
        $t['aktiv'] = $an;
        update_option('sw_tor', $t, false);
        error_log('[sw-tor] Tor ' . ($an ? 'an' : 'aus') . ' durch ' . sw_vw_wer($r));
        return sw_tor_rest_daten() + ['meldung' => $an ? 'Das Tor ist an.' : 'Das Tor ist aus – die Website ist wieder für alle offen, auch für Suchmaschinen-Besuche (indexiert wird trotzdem nicht).'];
    });
});

/** Zustand für die Verwaltung: an/aus, Hetzner-Abgleich, Losungswörter mit Nutzungszahlen (ohne Geheimnis, ohne Hashes). */
function sw_tor_rest_daten(): array {
    $t = sw_tor_get();
    $h = (array) get_option('sw_tor_hetzner', []);
    $zeit = (int) ($h['zeit'] ?? 0);
    $uebernommen = ($h['stand'] ?? '') === hash('sha256', sw_tor_liste($t));
    if (!$zeit) {
        $status = ['rot', 'Hetzner hat die Liste noch nie abgeholt – Änderungen hier wirken nicht.'];
    } elseif (time() - $zeit > 300) {
        $status = ['rot', 'Hetzner hat die Liste seit ' . human_time_diff($zeit) . ' nicht mehr abgeholt (Tunnel oder Abgleich gestört). Am Tor gilt der letzte übernommene Stand.'];
    } elseif ($uebernommen) {
        $status = ['gruen', 'Am Tor aktiv. Zuletzt abgeglichen vor ' . human_time_diff($zeit) . '.'];
    } else {
        $status = ['gelb', 'Wird übernommen – Hetzner holt die Liste jede Minute ab.'];
    }
    sw_tor_db();
    global $wpdb;
    $seit7 = wp_date('Y-m-d', time() - 6 * DAY_IN_SECONDS);
    $nutz = [];
    foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT hash, SUM(eintritte) e, SUM(aufrufe) a, SUM(konten) k, MAX(zuletzt) z, '
        . 'SUM(IF(tag >= %s, eintritte, 0)) e7, SUM(IF(tag >= %s, aufrufe, 0)) a7 FROM ' . sw_tor_tabelle() . ' GROUP BY hash', $seit7, $seit7), ARRAY_A) as $r) {
        $nutz[$r['hash']] = $r;
    }
    $woerter = [];
    foreach ($t['woerter'] as $i => $w) {
        $n = $nutz[sw_tor_hash((string) $w['wort'])] ?? [];
        $woerter[] = [
            'nr' => $i, 'wort' => (string) $w['wort'], 'notiz' => (string) ($w['notiz'] ?? ''), 'art' => ($w['art'] ?? 'voll') === 'gast' ? 'gast' : 'voll',
            'seit' => (int) ($w['seit'] ?? 0), 'bis' => (string) ($w['bis'] ?? ''), 'abgelaufen' => sw_tor_abgelaufen((array) $w),
            'eintritte' => (int) ($n['e'] ?? 0), 'aufrufe' => (int) ($n['a'] ?? 0), 'eintritte7' => (int) ($n['e7'] ?? 0), 'aufrufe7' => (int) ($n['a7'] ?? 0),
            'konten' => (int) ($n['k'] ?? 0), 'zuletzt' => !empty($n['z']) ? (int) strtotime(get_gmt_from_date($n['z']) . ' UTC') : 0,
        ];
    }
    return ['aktiv' => (bool) $t['aktiv'], 'status' => ['farbe' => $status[0], 'text' => $status[1]], 'woerter' => $woerter, 'heute' => wp_date('Y-m-d')];
}
