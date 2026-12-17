<?php
/**
 * Einrichtungsassistent nach dem Werkzustand (SW-2, Konzept Werkzustand Abschnitt 12, ADR 0032).
 *
 * Der Werkzustand (werkzeuge/sw-stunde-null.sh werkzustand) löscht alle Konten, lässt die Welt aus und legt
 * /srv/nullpunkt-auftraege/einrichtung.offen ab (Prüfsumme des Einrichtungscodes, Startphase). Solange die Datei liegt,
 * zeigt jede Anfrage an WordPress diesen Assistenten statt der Website:
 *   1. Code eingeben (steht nur auf dem Host: Willkommensseite auf 127.0.0.1 oder docker compose run --rm --no-deps init schluessel),
 *   2. Schritte durchgehen (Entwurf in der Option sw_einrichtung_entwurf, ohne Klartext-Passwörter),
 *   3. „Fertig“: Admin für Spiel (GM 3) und Website (Administrator) anlegen, Auftrag einrichtung schreiben;
 *      werkzeuge/sw-tabularasa.sh → sw-stunde-null.sh einrichtung-abschliessen eröffnet die Welt (Tag 1),
 *   4. Fortschritt live, bis der Host einrichtung.offen entfernt – dann ist die Website wieder normal.
 */
defined('ABSPATH') || exit;

const SW_EI_DIR     = '/srv/nullpunkt-auftraege';
const SW_EI_OFFEN   = SW_EI_DIR . '/einrichtung.offen';
const SW_EI_OPTION  = 'sw_einrichtung_entwurf';
const SW_EI_COOKIE  = 'sw_ei';
const SW_EI_DAUER   = 12 * HOUR_IN_SECONDS;
const SW_EI_GESPERRT = ['SOAPADMIN', 'AHBOT'];

/** Schritte in Reihenfolge. bereit=false: kommt mit einer späteren Ausbaustufe von SW-2, wird übersprungen. */
function sw_ei_schritte(): array {
    return [
        'admin'           => ['Admin', true],
        'server'          => ['Server', true],
        'zeitalter'       => ['Startzeitalter', true],
        'bots'            => ['Bots', true],
        'wirtschaft'      => ['Wirtschaft', true],
        'dienste'         => ['Dienste', true],
        'spieldaten'      => ['Spieldaten', true],
        'zusammenfassung' => ['Zusammenfassung', true],
    ];
}

function sw_ei_offen(): ?array {
    static $z = false;
    if ($z !== false) return $z;
    if (!is_readable(SW_EI_OFFEN)) return $z = null;
    $z = [];
    foreach (file(SW_EI_OFFEN, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        [$k, $v] = array_pad(explode('=', $l, 2), 2, '');
        $z[trim($k)] = trim($v);
    }
    return $z = (preg_match('/^[0-9a-f]{64}$/', $z['hash'] ?? '') ? $z : null);
}

function sw_ei_norm(string $c): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper($c)); }

function sw_ei_entwurf(): array { $e = get_option(SW_EI_OPTION); return is_array($e) ? $e : []; }
function sw_ei_speichern(array $e): void { update_option(SW_EI_OPTION, $e, false); }

/** Hat dieser Browser den Code eingegeben? (Cookie-Token gegen die Prüfsumme im Entwurf) */
function sw_ei_sitzung_ok(): bool {
    $e = sw_ei_entwurf();
    $t = (string) ($_COOKIE[SW_EI_COOKIE] ?? '');
    return $t !== '' && !empty($e['token']) && hash_equals($e['token'], hash('sha256', $t)) && ($e['bis'] ?? 0) > time();
}

function sw_ei_csrf(): string { return hash_hmac('sha256', 'csrf', (string) ($_COOKIE[SW_EI_COOKIE] ?? '') . wp_salt('nonce')); }
function sw_ei_csrf_ok(): bool { return hash_equals(sw_ei_csrf(), (string) ($_POST['sw_ei_csrf'] ?? '')); }

function sw_ei_ip(): string {
    $f = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    return trim(explode(',', $f)[0]) ?: (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Fehlversuche: je Adresse 8, insgesamt 40 in 15 Minuten. */
function sw_ei_gesperrt(): bool {
    return (int) get_transient('sw_ei_fehl_' . md5(sw_ei_ip())) >= 8 || (int) get_transient('sw_ei_fehl_alle') >= 40;
}
function sw_ei_fehlversuch(): void {
    foreach (['sw_ei_fehl_' . md5(sw_ei_ip()), 'sw_ei_fehl_alle'] as $k) set_transient($k, (int) get_transient($k) + 1, 15 * MINUTE_IN_SECONDS);
}

/** SRP6 wie AzerothCore (und WoWSimpleRegistration): v = g^H(salt ‖ H(NAME:PASS)) mod N, little-endian, 32 Byte. */
function sw_ei_srp6(string $name, string $pass, string $salt): string {
    $g = gmp_init(7);
    $N = gmp_init('894B645E89E1535BBDAD5B8B290650530801B18EBFBF5E8FAB3C82872A3E9BB7', 16);
    $h1 = sha1(strtoupper($name . ':' . $pass), true);
    $h2 = sha1($salt . $h1, true);
    $v = gmp_powm($g, gmp_import($h2, 1, GMP_LSW_FIRST), $N);
    return str_pad(gmp_export($v, 1, GMP_LSW_FIRST), 32, "\0", STR_PAD_RIGHT);
}

// ---------------------------------------------------------------- Eigenes Logo statt Silberwacht-Wappen (Schritt Server)
// Das Theme setzt das Wappen je Zeitalter als --sw-wappen (functions.php, wp_head Priorität 7); ein Logo aus der Einrichtung
// (Option site_logo) ersetzt es danach an allen Stellen – Kopfzeile und Startbild.
add_action('wp_head', function () {
    $id = (int) get_option('site_logo');
    if (!$id || !($k = wp_get_attachment_image_url($id, 'thumbnail')) || !($g = wp_get_attachment_image_url($id, 'medium'))) return;
    echo '<style id="sw-logo">:root{--sw-wappen:url("' . esc_url($k) . '");--sw-wappen-gross:url("' . esc_url($g) . '")}</style>' . "\n";
}, 8);

// ---------------------------------------------------------------- Tor: vor allem anderen
add_action('init', 'sw_ei_tor', 0);
function sw_ei_tor(): void {
    if (defined('WP_CLI') || wp_doing_cron() || !sw_ei_offen()) return;
    nocache_headers();
    // Caddy fragt per forward_auth (?sw_gate=…), ob Verwaltung/Begleiter durchdürfen – während der Einrichtung nie
    if (isset($_GET['sw_gate'])) { status_header(403); exit; }
    if (wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/wp-json/')) {
        status_header(503); header('Retry-After: 60'); wp_send_json(['code' => 'einrichtung', 'message' => 'Server wird eingerichtet.'], 503);
    }
    sw_ei_seite();
    exit;
}

// ---------------------------------------------------------------- Eingaben nach einem Fehler behalten
/**
 * Nach einem Fehler baut die Seite das Formular aus dem gespeicherten Entwurf neu auf; die eben getippten Werte wären weg.
 * Diese Funktion schreibt die abgeschickten Werte in das fertige Formular zurück (Textfelder, Auswahl, Haken, Textfelder mit Zeilen).
 * Passwörter, Dateien und die versteckten Sitzungsfelder bleiben bewusst leer bzw. unverändert.
 */
function sw_ei_formular_fuellen(string $html, array $p): string {
    $attr = static fn(string $tag, string $n): ?string => preg_match('/\s' . $n . '="([^"]*)"/', $tag, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
    $ohne = static fn(string $tag, string $n): string => (string) preg_replace('/\s' . $n . '(="[^"]*")?(?=[\s>\/])/', '', $tag);
    $mit = static fn(string $tag, string $zusatz): string => rtrim(substr($tag, 0, -1), "/ \t\n") . $zusatz . '>';
    $wert = static function (?string $name) use ($p) {   // „sys[a]“ liest $p['sys']['a']
        if ($name === null || in_array($name, ['sw_ei_schritt', 'sw_ei_csrf'], true)) return null;
        if (preg_match('/^([^\[]+)\[([^\]]*)\]$/', $name, $m)) return $p[$m[1]][$m[2]] ?? null;
        return $p[$name] ?? null;
    };
    $html = preg_replace_callback('/<input\b[^>]*>/i', static function ($m) use ($attr, $ohne, $mit, $wert) {
        $t = $m[0]; $name = $attr($t, 'name'); $typ = strtolower($attr($t, 'type') ?? 'text');
        if ($name === null || in_array($typ, ['password', 'file', 'hidden', 'submit', 'button'], true)) return $t;
        if ($typ === 'checkbox') { $t = $ohne($t, 'checked'); return $wert($name) !== null ? $mit($t, ' checked') : $t; }   // nicht angehakt = fehlt im POST
        $v = $wert($name);
        if (!is_string($v)) return $t;
        if ($typ === 'radio') { $t = $ohne($t, 'checked'); return $v === $attr($t, 'value') ? $mit($t, ' checked') : $t; }
        return $mit($ohne($t, 'value'), ' value="' . esc_attr($v) . '"');
    }, $html) ?? $html;
    $html = preg_replace_callback('/<textarea\b([^>]*)>(.*?)<\/textarea>/is', static function ($m) use ($attr, $wert) {
        $v = $wert($attr($m[0], 'name'));
        return is_string($v) ? '<textarea' . $m[1] . '>' . esc_textarea($v) . '</textarea>' : $m[0];
    }, $html) ?? $html;
    return preg_replace_callback('/<select\b([^>]*)>(.*?)<\/select>/is', static function ($m) use ($attr, $ohne, $mit, $wert) {
        $v = $wert($attr($m[0], 'name'));
        if (!is_string($v)) return $m[0];
        $opt = preg_replace_callback('/<option\b[^>]*>/i', static function ($o) use ($attr, $ohne, $mit, $v) {
            $t = $ohne($o[0], 'selected'); return $v === $attr($t, 'value') ? $mit($t, ' selected') : $t;
        }, $m[2]) ?? $m[2];
        return '<select' . $m[1] . '>' . $opt . '</select>';
    }, $html) ?? $html;
}

function sw_ei_seite(): void {
    $fehler = '';
    $e = sw_ei_entwurf();
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

    // Code eingeben
    if ($post && isset($_POST['sw_ei_code'])) {
        if (sw_ei_gesperrt()) $fehler = 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
        elseif (hash_equals(sw_ei_offen()['hash'], hash('sha256', sw_ei_norm((string) $_POST['sw_ei_code'])))) {
            $t = bin2hex(random_bytes(32));
            $e['token'] = hash('sha256', $t);
            $e['bis'] = time() + SW_EI_DAUER;
            $e['code'] = sw_ei_norm((string) $_POST['sw_ei_code']);
            sw_ei_speichern($e);
            setcookie(SW_EI_COOKIE, $t, ['expires' => $e['bis'], 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => is_ssl()]);
            wp_safe_redirect(home_url('/?schritt=admin'), 303);
            exit;
        } else { sw_ei_fehlversuch(); $fehler = 'Der Code stimmt nicht.'; }
    }
    if (!sw_ei_sitzung_ok()) {
        $form = sw_ei_html_code($fehler);
        if ($post && $fehler !== '') $form = sw_ei_formular_fuellen($form, wp_unslash($_POST));   // falsch getippten Code nicht verwerfen
        sw_ei_ausgabe('Silberwacht wird eingerichtet', $form);
        return;
    }

    // Läuft schon (nach „Fertig“)?
    if (!empty($e['auftrag'])) {
        $zustand = sw_ei_status((string) $e['auftrag'])['zustand'] ?? '';
        if ($post && in_array($zustand, ['fehler', 'abgebrochen'], true) && sw_ei_csrf_ok()) {
            if (isset($_POST['sw_ei_nochmal'])) sw_ei_auftrag_schreiben($e);
            if (isset($_POST['sw_ei_zurueck'])) { unset($e['auftrag']); sw_ei_speichern($e); }
            wp_safe_redirect(home_url(isset($_POST['sw_ei_zurueck']) ? '/?schritt=zusammenfassung' : '/'), 303);
            exit;
        }
        $fehlt = $zustand === 'fehler';
        sw_ei_ausgabe($fehlt ? 'Eröffnung fehlgeschlagen' : 'Die Welt wird eröffnet', sw_ei_html_fortschritt($e), $fehlt ? 0 : 10);
        return;
    }

    $schritte = sw_ei_schritte();
    $s = sanitize_key((string) ($_GET['schritt'] ?? 'admin'));
    if (!isset($schritte[$s]) || !$schritte[$s][1]) $s = 'admin';

    if ($post && isset($_POST['sw_ei_schritt'])) {
        if (!sw_ei_csrf_ok()) $fehler = 'Sitzung abgelaufen – bitte die Seite neu laden.';
        else {
            $s = sanitize_key((string) $_POST['sw_ei_schritt']);
            $fehler = match ($s) {
                'admin' => sw_ei_admin_speichern($e),
                'server' => sw_ei_server_speichern($e),
                'zeitalter' => sw_ei_zeitalter_speichern($e),
                'zeitalter_ok' => sw_ei_zeitalter_bestaetigen($e),
                'bots' => sw_ei_bots_speichern($e),
                'wirtschaft' => sw_ei_wirtschaft_speichern($e),
                'dienste' => sw_ei_dienste_speichern($e),
                'spieldaten' => sw_ei_spieldaten_speichern($e),
                'zusammenfassung' => sw_ei_fertig($e),
                default => 'Unbekannter Schritt.',
            };
            if ($s === 'zeitalter_ok') $s = $fehler === '' ? 'zeitalter_ok' : 'zeitalter';
            if ($fehler === '') {
                // „Prüfen“ zeigt erst die Folgen der Wahl, „Bestätigen“ geht weiter
                $weiter = $s === 'zeitalter' ? 'zeitalter' : sw_ei_naechster($s === 'zeitalter_ok' ? 'zeitalter' : $s);
                if ($s === 'spieldaten' && !empty($e['spieldaten']['_bleibe'])) {   // Daten werden geholt: hier bleiben und den Fortschritt zeigen
                    unset($e['spieldaten']['_bleibe']); sw_ei_speichern($e); $weiter = 'spieldaten';
                }
                wp_safe_redirect(home_url($weiter ? '/?schritt=' . $weiter : '/'), 303);
                exit;
            }
            if (!isset($schritte[$s]) || !$schritte[$s][1]) $s = 'admin';
        }
    }
    $html = sw_ei_html_leiste($s) . match ($s) {
        'admin' => sw_ei_html_admin($e, $fehler),
        'server' => sw_ei_html_server($e, $fehler),
        'zeitalter' => sw_ei_html_zeitalter($e, $fehler),
        'bots' => sw_ei_html_bots($e, $fehler),
        'wirtschaft' => sw_ei_html_wirtschaft($e, $fehler),
        'dienste' => sw_ei_html_dienste($e, $fehler),
        'spieldaten' => sw_ei_html_spieldaten($e, $fehler),
        'zusammenfassung' => sw_ei_html_zusammenfassung($e, $fehler),
    };
    // Nach einem Fehler im eben abgeschickten Schritt: Eingaben behalten (Passwörter ausgenommen)
    if ($post && $fehler !== '' && ($_POST['sw_ei_schritt'] ?? '') === $s) $html = sw_ei_formular_fuellen($html, wp_unslash($_POST));
    sw_ei_ausgabe('Einrichtung – ' . $schritte[$s][0], $html, $s === 'spieldaten' && sw_ei_spieldaten_laeuft($e) ? 10 : 0);
}

function sw_ei_naechster(string $s): string {
    $k = array_keys(array_filter(sw_ei_schritte(), fn($x) => $x[1]));
    $i = array_search($s, $k, true);
    return ($i !== false && isset($k[$i + 1])) ? $k[$i + 1] : '';
}

// ---------------------------------------------------------------- Schritt Admin
function sw_ei_admin_speichern(array &$e): string {
    $name = strtoupper(trim((string) ($_POST['name'] ?? '')));
    $pw = (string) ($_POST['pw'] ?? '');
    $mail = trim((string) ($_POST['mail'] ?? ''));
    if (!preg_match('/^[A-Z0-9]{3,16}$/', $name)) return 'Der Name braucht 3–16 Buchstaben oder Ziffern (ohne Umlaute und Leerzeichen).';
    if (in_array($name, SW_EI_GESPERRT, true) || str_starts_with($name, 'RNDBOT')) return 'Diesen Namen braucht der Server selbst.';
    if ($pw === '' && !empty($e['admin']['name']) && $e['admin']['name'] === $name) {
        $e['admin']['mail'] = is_email($mail) ? $mail : '';   // Passwort bleibt
        sw_ei_speichern($e);
        return '';
    }
    if (strlen($pw) < 8 || strlen($pw) > 16) return 'Das Passwort braucht 8–16 Zeichen (mehr nimmt das Spiel nicht an).';
    if (!preg_match('/^[\x21-\x7E]+$/', $pw)) return 'Im Passwort nur Buchstaben, Ziffern und Satzzeichen ohne Umlaute und Leerzeichen – das Spiel kennt nur diese.';
    if ($pw !== (string) ($_POST['pw2'] ?? '')) return 'Die beiden Passwörter sind verschieden.';
    if ($mail !== '' && !is_email($mail)) return 'Die E-Mail-Adresse sieht nicht gültig aus.';
    $salt = random_bytes(32);
    $e['admin'] = [
        'name' => $name, 'mail' => $mail, 'wp_hash' => wp_hash_password($pw),
        'salt' => bin2hex($salt), 'verifier' => bin2hex(sw_ei_srp6($name, $pw, $salt)),
    ];
    sw_ei_speichern($e);
    return '';
}

// ---------------------------------------------------------------- Schritt Server (Stufe 2)
const SW_EI_REALM_TYPEN = ['0' => 'PvE', '1' => 'PvP', '6' => 'RP', '8' => 'RP-PvP'];
const SW_EI_REG = ['einladung' => 'nur mit Einladungscode', 'offen' => 'offen für alle', 'geschlossen' => 'geschlossen'];
const SW_EI_WECHSEL = ['auto' => 'automatisch nach Plan', 'hand' => 'von Hand (Verwaltung)', 'nie' => 'nie – das Zeitalter bleibt fest'];

/** Heutiger Stand vom Host (einrichtung.stand): realm_name, realm_adresse, realm_typ, phase. */
function sw_ei_stand(): array {
    $z = [];
    foreach (@file(SW_EI_DIR . '/einrichtung.stand', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) { [$k, $v] = array_pad(explode('=', $l, 2), 2, ''); $z[$k] = $v; }
    return $z;
}

/** Startseiten-Inhalt: Überschrift (h1) und Einleitungssatz des Kopfbereichs (sw-hero). */
function sw_ei_hero(): array {
    $id = (int) get_option('page_on_front');
    $c = $id ? (string) get_post_field('post_content', $id) : '';
    $h1 = preg_match('~<h1[^>]*>(.*?)</h1>~s', $c, $m) ? wp_strip_all_tags($m[1]) : '';
    $p = preg_match('~<p class="[^"]*has-large-font-size[^"]*">(.*?)</p>~s', $c, $m) ? wp_strip_all_tags($m[1]) : '';
    return ['id' => $id, 'inhalt' => $c, 'h1' => html_entity_decode($h1), 'satz' => html_entity_decode($p)];
}

function sw_ei_server_speichern(array &$e): string {
    $v = fn($k) => trim(wp_unslash((string) ($_POST[$k] ?? '')));
    $srv = [
        'realm_name' => $v('realm_name'), 'realm_typ' => $v('realm_typ'), 'realm_adresse' => strtolower($v('realm_adresse')),
        'website_url' => untrailingslashit(strtolower($v('website_url'))), 'website_titel' => $v('website_titel'),
        'willkommen' => sanitize_textarea_field($v('willkommen')), 'registrierung' => $v('registrierung'),
        'einladung' => strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $v('einladung'))), 'logo' => (int) ($e['server']['logo'] ?? 0),
    ];
    foreach (['win', 'mac', 'linux'] as $k) {   // Client-Download: leer = die Seite sucht selbst unter daten/stream/downloads/
        $srv['dl_' . $k] = trim($v('dl_' . $k));
        if ($srv['dl_' . $k] !== '' && !preg_match('~^(https?://[^\s<>"]+|/[^\s<>"]*)$~', $srv['dl_' . $k])) return 'Download-Adresse ' . $k . ': eine Adresse mit https:// (oder ein Pfad ab /) – oder leer lassen.';
    }
    if (!preg_match("/^[0-9A-Za-zÄÖÜäöüß][0-9A-Za-zÄÖÜäöüß .'-]{0,31}$/u", $srv['realm_name'])) return 'Realm-Name: 1–32 Zeichen, Buchstaben, Ziffern, Leerzeichen, Punkt, Apostroph, Bindestrich.';
    if (!isset(SW_EI_REALM_TYPEN[$srv['realm_typ']])) return 'Bitte einen Realm-Typ wählen.';
    if (!preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $srv['realm_adresse'])) return 'Spiel-Adresse: nur Domain oder IP, ohne http:// und ohne Port.';
    if (!preg_match('~^https?://[a-z0-9.-]+(:[0-9]{1,5})?$~', $srv['website_url'])) return 'Website-Adresse: z. B. https://wow.example.org (ohne Pfad).';
    if ($srv['website_titel'] === '' || mb_strlen($srv['website_titel']) > 60) return 'Website-Titel: 1–60 Zeichen.';
    if (mb_strlen($srv['willkommen']) > 400) return 'Willkommenstext: höchstens 400 Zeichen.';
    if (!isset(SW_EI_REG[$srv['registrierung']])) return 'Bitte festlegen, wer sich registrieren darf.';
    if ($srv['registrierung'] === 'einladung' && !preg_match('/^[A-Z0-9-]{6,32}$/', $srv['einladung'])) return 'Einladungscode: 6–32 Buchstaben, Ziffern oder Bindestriche.';
    if (!empty($_POST['logo_weg'])) $srv['logo'] = 0;
    if (!empty($_FILES['logo']['name'])) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $typ = wp_check_filetype((string) $_FILES['logo']['name']);
        if (!in_array($typ['ext'], ['png', 'jpg', 'jpeg', 'webp'], true)) return 'Logo: bitte PNG, JPG oder WebP.';
        if ((int) $_FILES['logo']['size'] > 2 * MB_IN_BYTES) return 'Logo: höchstens 2 MB.';
        $id = media_handle_upload('logo', 0, [], ['test_form' => false]);
        if (is_wp_error($id)) return 'Logo nicht hochgeladen: ' . $id->get_error_message();
        $srv['logo'] = (int) $id;
    }
    // Erreichbarkeit nur als Hinweis: Im Heimnetz klappt der Rückweg über die eigene öffentliche Adresse oft nicht
    $hinweise = [];
    if (!filter_var($srv['realm_adresse'], FILTER_VALIDATE_IP) && gethostbyname($srv['realm_adresse']) === $srv['realm_adresse'])
        $hinweise[] = 'Die Spiel-Adresse „' . $srv['realm_adresse'] . '“ lässt sich (noch) nicht auflösen – stimmt der DNS-Eintrag?';
    $r = wp_remote_get($srv['website_url'] . '/_wartung/', ['timeout' => 5, 'redirection' => 0, 'sslverify' => false]);
    if (is_wp_error($r)) $hinweise[] = 'Die Website-Adresse antwortet von hier aus nicht (' . $r->get_error_message() . '). Von außen kann sie trotzdem gehen – bitte selbst prüfen.';
    $srv['hinweise'] = $hinweise;
    $e['server'] = $srv;
    sw_ei_speichern($e);
    return '';
}

function sw_ei_html_server(array $e, string $fehler): string {
    $st = sw_ei_stand(); $hero = sw_ei_hero();
    $srv = ($e['server'] ?? []) + [
        'realm_name' => $st['realm_name'] ?: 'Silberwacht', 'realm_typ' => $st['realm_typ'] ?? '1', 'realm_adresse' => $st['realm_adresse'] ?? '',
        'website_url' => untrailingslashit(home_url()), 'website_titel' => get_option('blogname'), 'willkommen' => $hero['satz'],
        'registrierung' => 'einladung', 'einladung' => strtoupper(substr(bin2hex(random_bytes(4)), 0, 4) . '-' . substr(bin2hex(random_bytes(4)), 0, 4)), 'logo' => 0,
    ];
    $typ = ''; foreach (SW_EI_REALM_TYPEN as $k => $t) $typ .= '<option value="' . esc_attr($k) . '"' . selected((string) $srv['realm_typ'], (string) $k, false) . '>' . esc_html($t) . '</option>';
    $reg = ''; foreach (SW_EI_REG as $k => $t) $reg .= '<label class="haken"><input type="radio" name="registrierung" value="' . esc_attr($k) . '"' . checked($srv['registrierung'], $k, false) . '> ' . esc_html(ucfirst($t)) . '</label>';
    $logo = $srv['logo'] ? wp_get_attachment_image((int) $srv['logo'], [64, 64], false, ['style' => 'max-height:48px;width:auto']) : '';
    $hinw = '';
    foreach ((array) ($srv['hinweise'] ?? []) as $h) $hinw .= '<p class="hinweis">⚠ ' . esc_html($h) . '</p>';
    return '<p>Wie der Server heißt, wo man ihn findet und wer mitspielen darf. Alles bleibt später in der Verwaltung änderbar.</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '') . $hinw
        . sw_ei_form('server',
            '<fieldset><legend>Spiel</legend>'
            . '<label>Realm-Name <small>(in der Serverliste des Spiels)</small><input name="realm_name" maxlength="32" required value="' . esc_attr($srv['realm_name']) . '"></label>'
            . '<label>Realm-Typ<select name="realm_typ">' . $typ . '</select></label>'
            . '<label>Spiel-Adresse <small>(Domain oder IP, unter der Spieler den Server erreichen)</small><input name="realm_adresse" required value="' . esc_attr($srv['realm_adresse']) . '"></label>'
            . '</fieldset><fieldset><legend>Website</legend>'
            . '<label>Website-Adresse<input name="website_url" type="url" required value="' . esc_attr($srv['website_url']) . '"></label>'
            . '<p class="hinweis">Launcher und Client holen ihre Updates von <code>' . esc_html(untrailingslashit($srv['website_url'])) . '/stream/</code>.</p>'
            . '<label>Website-Titel <small>(auch die große Überschrift der Startseite)</small><input name="website_titel" maxlength="60" required value="' . esc_attr($srv['website_titel']) . '"></label>'
            . '<label>Willkommenstext <small>(unter der Überschrift, höchstens 400 Zeichen)</small><textarea name="willkommen" rows="3" maxlength="400">' . esc_textarea($srv['willkommen']) . '</textarea></label>'
            . '<label>Logo <small>(PNG, JPG oder WebP, freiwillig)</small>' . ($logo ? '<span class="logo">' . $logo . '</span>' : '') . '<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>'
            . ($logo ? '<label class="haken"><input type="checkbox" name="logo_weg" value="1"> Logo entfernen</label>' : '')
            . '</fieldset><fieldset><legend>Client-Download</legend><p class="hinweis">Wo Spieler den Client laden. Leer lassen: Pakete in <code>daten/stream/downloads/&lt;Version&gt;/</code> (Dateiname mit win, mac oder linux) findet die Website selbst; solange keins da ist, steht dort „Bald verfügbar“.</p>'
            . '<label>Windows <small>(freiwillig)</small><input name="dl_win" type="text" placeholder="https://…/Silberwacht-win.zip" value="' . esc_attr((string) ($srv['dl_win'] ?? get_option('sw_dl_win', ''))) . '"></label>'
            . '<label>macOS <small>(freiwillig)</small><input name="dl_mac" type="text" placeholder="https://…/Silberwacht-mac.zip" value="' . esc_attr((string) ($srv['dl_mac'] ?? get_option('sw_dl_mac', ''))) . '"></label>'
            . '<label>Linux <small>(freiwillig)</small><input name="dl_linux" type="text" placeholder="https://…/Silberwacht-linux.tar.gz" value="' . esc_attr((string) ($srv['dl_linux'] ?? get_option('sw_dl_linux', ''))) . '"></label>'
            . '</fieldset><fieldset><legend>Registrierung</legend>' . $reg
            . '<label>Einladungscode für neue Spieler <small>(nur bei „Einladungscode“)</small><input name="einladung" maxlength="32" value="' . esc_attr($srv['einladung']) . '"></label>'
            . '</fieldset>',
            'Speichern und weiter', true);
}

// ---------------------------------------------------------------- Schritt Startzeitalter (Stufe 2)
function sw_ei_zeitalter_daten(): array {
    static $d = null;
    if ($d === null) { $j = json_decode((string) @file_get_contents(SW_EI_DIR . '/einrichtung.zeitalter.json'), true); $d = is_array($j) ? $j : ['zeitalter' => []]; }
    return $d;
}
function sw_ei_zeitalter_eins(string $ph): ?array {
    foreach (sw_ei_zeitalter_daten()['zeitalter'] as $z) if ($z['phase'] === $ph) return $z;
    return null;
}

function sw_ei_zeitalter_speichern(array &$e): string {
    $ph = sanitize_text_field(wp_unslash((string) ($_POST['phase'] ?? '')));
    $z = sw_ei_zeitalter_eins($ph);
    if (!$z) return 'Bitte ein Zeitalter wählen.';
    if (!$z['bereit']) return 'Dieses Zeitalter ist nicht bereit: ' . implode('; ', $z['gruende']);
    $w = (string) ($_POST['wechsel'] ?? '');
    if (!isset(SW_EI_WECHSEL[$w])) return 'Bitte festlegen, wie es mit dem Zeitalter weitergeht.';
    $e['zeitalter'] = ['phase' => $ph, 'wechsel' => $w, 'tage' => max(3, min(90, (int) ($_POST['tage'] ?? 14))), 'bestaetigt' => false];
    sw_ei_speichern($e);
    return '';
}
function sw_ei_zeitalter_bestaetigen(array &$e): string {
    if (empty($e['zeitalter']['phase'])) return 'Bitte zuerst ein Zeitalter wählen.';
    if (empty($_POST['verstanden'])) return 'Bitte bestätigen, dass du die Folgen gelesen hast.';
    $e['zeitalter']['bestaetigt'] = true;
    sw_ei_speichern($e);
    return '';
}

function sw_ei_html_zeitalter(array $e, string $fehler): string {
    $d = sw_ei_zeitalter_daten();
    $za = ($e['zeitalter'] ?? []) + ['phase' => sw_ei_offen()['phase'] ?? '1_19', 'wechsel' => 'auto', 'tage' => 14, 'bestaetigt' => false];
    $h = ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '');
    // Folgen der Wahl (nach „Prüfen“)
    if (!empty($e['zeitalter']['phase']) && ($z = sw_ei_zeitalter_eins($za['phase']))) {
        $neu = ''; foreach ($z['neu'] as $n) $neu .= '<li>' . esc_html($n) . '</li>';
        $folgen = [
            'Erweiterung' => $z['erweiterung'] . ' · Höchststufe ' . $z['hoechststufe'],
            'Kontinente' => implode(', ', $z['kontinente']),
            'Völker' => $z['neue_voelker'] ? 'alle, auch ' . implode(' und ', $z['neue_voelker']) : 'ohne Draenei und Blutelfen (erst ab The Burning Crusade)',
            'Klassen' => $z['todesritter'] ? 'alle, auch Todesritter (beginnen auf Stufe 55)' : 'ohne Todesritter (erst ab Wrath of the Lich King)',
            'Berufe' => $z['berufe'] ? 'auch ' . implode(' und ', $z['berufe']) : 'ohne Juwelierskunst und Inschriftenkunde',
            'Bots' => 'beginnen auf Stufe 1 in den Startgebieten ihrer Völker – nichts wird hochgestuft',
            'Weiter' => SW_EI_WECHSEL[$za['wechsel']] . ($za['wechsel'] === 'auto' ? ', frühestens nach ' . (int) $za['tage'] . ' Tagen je Kapitel' : ''),
            'Erprobt' => $z['erprobt'] ? 'zuletzt erfolgreich erreicht am ' . wp_date('j. n. Y', strtotime($z['erprobt'])) : 'auf diesem Server noch nie erreicht',
        ];
        $dl = '<dl>'; foreach ($folgen as $k => $v) $dl .= '<dt>' . esc_html($k) . '</dt><dd>' . esc_html($v) . '</dd>'; $dl .= '</dl>';
        $h .= '<section class="folgen"><h2>' . esc_html($z['phase'] . ' – ' . $z['titel']) . '</h2><p>' . esc_html($z['satz']) . '</p>' . $dl
            . ($neu ? '<p><strong>Neu in diesem Kapitel</strong></p><ul>' . $neu . '</ul>' : '')
            . ($za['bestaetigt'] ? '<p class="ok">✓ Bestätigt.</p>' . '<p><a href="' . esc_url(home_url('/?schritt=zusammenfassung')) . '">Weiter zur Zusammenfassung</a></p>'
                : sw_ei_form('zeitalter_ok', '<input type="hidden" name="phase" value="' . esc_attr($z['phase']) . '"><label class="haken"><input type="checkbox" name="verstanden" value="1" required> Ich habe die Folgen gelesen – so soll die Welt beginnen.</label>', 'Bestätigen und weiter'))
            . '</section><p class="hinweis">Anderes Zeitalter? Unten neu wählen und erneut prüfen.</p>';
    }
    // Auswahl
    $liste = ''; $grp = '';
    foreach ($d['zeitalter'] as $z) {
        if ($z['erweiterung'] !== $grp) { $liste .= ($grp ? '</div>' : '') . '<h3>' . esc_html($z['erweiterung']) . '</h3><div class="za">'; $grp = $z['erweiterung']; }
        $liste .= '<label class="za-eintrag' . ($z['bereit'] ? '' : ' aus') . '"' . ($z['bereit'] ? '' : ' title="' . esc_attr(implode('; ', $z['gruende'])) . '"') . '>'
            . '<input type="radio" name="phase" value="' . esc_attr($z['phase']) . '"' . checked($za['phase'], $z['phase'], false) . disabled(!$z['bereit'], true, false) . '>'
            . '<span><b>' . esc_html($z['phase']) . '</b> ' . esc_html($z['titel']) . ' <small>· Stufe ' . (int) $z['hoechststufe'] . '</small>'
            . ($z['bereit'] ? '' : '<br><small class="fehler">nicht bereit: ' . esc_html(implode('; ', $z['gruende'])) . '</small>') . '</span></label>';
    }
    $liste .= $grp ? '</div>' : '';
    if (empty($d['zeitalter'])) $liste = '<p class="fehler">Keine Zeitalter-Liste vom Server (einrichtung.zeitalter.json fehlt).</p>';
    $w = ''; foreach (SW_EI_WECHSEL as $k => $t) $w .= '<label class="haken"><input type="radio" name="wechsel" value="' . esc_attr($k) . '"' . checked($za['wechsel'], $k, false) . '> ' . esc_html(ucfirst($t)) . '</label>';
    $h .= '<p>Vorgabe ist der Prolog ab Stufe 1 (1_19). Angeboten werden nur Zeitalter, für die der Server alles hat.'
        . (empty($d['wegenetz_geprueft']) ? ' <small>(Das Wegenetz der Bots konnte nicht geprüft werden.)</small>' : '') . '</p>'
        . sw_ei_form('zeitalter', $liste . '<fieldset><legend>Danach</legend>' . $w
            . '<label>Mindestdauer je Kapitel bei „automatisch“ <small>(Tage)</small><input type="number" name="tage" inputmode="numeric" value="' . (int) $za['tage'] . '"></label><p class="hinweis">Mindestens 3 und höchstens 90 Tage. Ein kleinerer Wert wird auf 3 angehoben, ein größerer auf 90 gesenkt.</p></fieldset>',
            'Prüfen');
    return $h;
}

// ---------------------------------------------------------------- Website-Einstellungen bei „Fertig“ (sofort, ohne Host)
function sw_ei_website_anwenden(array $e): void {
    global $wpdb;
    $srv = $e['server']; $za = $e['zeitalter'];
    update_option('blogname', $srv['website_titel']);
    // Startseite: Überschrift und Einleitungssatz im Kopfbereich
    $hero = sw_ei_hero();
    if ($hero['id'] && $hero['inhalt'] !== '') {
        $c = preg_replace_callback('~(<h1[^>]*>)(.*?)(</h1>)~s', fn($m) => $m[1] . esc_html($srv['website_titel']) . $m[3], $hero['inhalt'], 1);
        if ($srv['willkommen'] !== '')
            $c = preg_replace_callback('~(<p class="[^"]*has-large-font-size[^"]*">)(.*?)(</p>)~s', fn($m) => $m[1] . esc_html($srv['willkommen']) . $m[3], $c, 1);
        if ($c !== $hero['inhalt']) $wpdb->update($wpdb->posts, ['post_content' => $c], ['ID' => $hero['id']]);
        clean_post_cache($hero['id']);
    }
    // Logo (Kopfzeile: Block site-logo) und Website-Symbol
    if ($srv['logo']) { update_option('site_logo', (int) $srv['logo']); set_theme_mod('custom_logo', (int) $srv['logo']); update_option('site_icon', (int) $srv['logo']); }
    else { delete_option('site_logo'); remove_theme_mod('custom_logo'); }
    // Registrierung (sw-registrierung.php)
    update_option('sw_registrierung', $srv['registrierung'], true);
    update_option('users_can_register', $srv['registrierung'] === 'geschlossen' ? 0 : 1);
    update_option('sw_reg_einladungen', $srv['registrierung'] === 'einladung' ? [$srv['einladung']] : [], false);
    update_option('sw_update_adresse', untrailingslashit($srv['website_url']) . '/stream/', false);
    foreach (['win', 'mac', 'linux'] as $k) {
        if (!empty($srv['dl_' . $k])) update_option('sw_dl_' . $k, $srv['dl_' . $k], false); else delete_option('sw_dl_' . $k);
    }
    // Bot-Systeme (sw-features.php SW_SYSTEME): aus = Funktionen, Seiten und Hinweise weg
    if (!empty($e['bots']['sys'])) update_option('sw_systeme', array_map('intval', $e['bots']['sys']), true);
    // Schankraum (Website-Funktion) und E-Mail (sw-mail.php)
    if (!empty($e['dienste'])) {
        $st = (array) get_option('sw_sw_state', []);
        $st['schankraum'] = $e['dienste']['schankraum'] ? 'an' : 'aus';
        update_option('sw_sw_state', $st);
        update_option('sw_srbs_an', ($e['dienste']['schankraum_bots'] ?? 1) ? 'an' : 'aus');   // Bot-Spieler im Schankraum (features/schankraum-spieler.php)
        if (!empty($e['dienste']['smtp'])) update_option('sw_smtp', $e['dienste']['smtp'], false); else delete_option('sw_smtp');
    }
    // Seiten folgen beim nächsten Aufruf (sw_sw_sync_pages erkennt die Änderung an der Signatur; hier wäre der Zustand noch zwischengespeichert)
    // Zeitalterwechsel (features/erweiterung.php, SW-303): automatisch = Autotrigger an und weiter durch alle Kapitel
    if (function_exists('sw_erw_auto')) {
        $a = sw_erw_auto();
        $a['an'] = $za['wechsel'] === 'auto'; $a['weiter'] = $za['wechsel'] === 'auto'; $a['phase'] = $za['phase']; $a['tage'] = (int) $za['tage'];
        update_option('sw_erw_auto', $a, false);
    }
}

// ---------------------------------------------------------------- Stufe 3: Bots, Wirtschaft, Dienste
/** Geheimnisse im Entwurf (KI-Schlüssel, SMTP-Passwort) nur verschlüsselt (sw-mail.php: sw_geheim_*). */
function sw_ei_vorschlag(array $st): array {
    $cpu = max(1, (int) ($st['cpu'] ?? 0)); $ram = max(0, (int) ($st['ram_mb'] ?? 0)); $grenze = max(50, (int) ($st['bots_grenze'] ?? 1500));
    // Messung SW-202 (wow-01): 925 Bots ≈ 6,4 GB und knapp 2 Kerne → ~7 MB je Bot, ~350 Bots je Kern; 60 % des Speichers für die Welt, 2 GB Grundlast
    $nach_ram = $ram ? (int) (($ram * 0.6 - 2048) / 7) : $grenze;
    $nach_cpu = $cpu * 350;
    $n = (int) (floor(max(50, min($nach_ram, $nach_cpu, $grenze)) / 50) * 50);
    return ['zahl' => $n, 'grenze' => $grenze, 'cpu' => $cpu, 'ram' => $ram, 'nach_ram' => $nach_ram, 'nach_cpu' => $nach_cpu];
}

function sw_ei_bots_speichern(array &$e): string {
    $st = sw_ei_stand(); $v = sw_ei_vorschlag($st);
    $n = (int) ($_POST['bots_zahl'] ?? -1); $h = (int) ($_POST['wellen'] ?? -1); $alli = (int) ($_POST['allianz'] ?? -1);
    if ($n < 0 || $n > $v['grenze']) return 'Bot-Zahl: 0 bis ' . $v['grenze'] . '.';
    if (!in_array($h, [0, 12, 24, 48], true)) return 'Bitte festlegen, wie die Bots ankommen.';
    if ($alli < 10 || $alli > 90) return 'Fraktionen: Allianz zwischen 10 und 90 %.';
    $sys = [];
    foreach (array_keys(SW_SYSTEME) as $k) $sys[$k] = !empty($_POST['sys'][$k]) ? 1 : 0;
    if ($sys['hueter'] && !$sys['seelenfaden']) return 'Die Hüter-KI braucht den Seelenfaden – bitte beide an oder die Hüter-KI aus.';
    $e['bots'] = ['zahl' => $n, 'wellen' => $h, 'allianz' => $alli, 'sys' => $sys];
    sw_ei_speichern($e);
    return '';
}

function sw_ei_html_bots(array $e, string $fehler): string {
    $st = sw_ei_stand(); $v = sw_ei_vorschlag($st);
    $z = !empty($e['zeitalter']['phase']) ? sw_ei_zeitalter_eins($e['zeitalter']['phase']) : null;
    $b = ($e['bots'] ?? []) + ['zahl' => $v['zahl'], 'wellen' => 24, 'allianz' => 50, 'sys' => []];
    $sys = '';
    foreach (SW_SYSTEME as $k => $d) {
        $an = $b['sys'][$k] ?? 1;
        $sys .= '<label class="haken"><input type="checkbox" name="sys[' . esc_attr($k) . ']" value="1"' . checked((int) $an, 1, false) . '> <span><strong>' . esc_html($d['titel']) . '</strong>'
            . '<br><small>' . esc_html($d['text']) . '</small></span></label>';
    }
    $hinw = '';
    if ($z && (int) $z['hoechststufe'] < (int) ($st['fernhandel_ab'] ?? 30))
        $hinw = '<p class="hinweis">Im gewählten Zeitalter (Höchststufe ' . (int) $z['hoechststufe'] . ') fahren noch keine Karawanen – sie beginnen ab Stufe '
            . (int) ($st['fernhandel_ab'] ?? 30) . '. Belagerungen gibt es von Anfang an.</p>';
    $wellen = '';
    foreach ([0 => 'alle sofort', 12 => 'in Wellen über 12 Stunden', 24 => 'in Wellen über 24 Stunden (empfohlen)', 48 => 'in Wellen über 48 Stunden'] as $k => $t)
        $wellen .= '<label class="haken"><input type="radio" name="wellen" value="' . $k . '"' . checked((int) $b['wellen'], $k, false) . '> ' . esc_html($t) . '</label>';
    return '<p>Wie viele Bots die Welt bevölkern, wie sie ankommen und was sie können. Alles bleibt später in der Verwaltung änderbar '
        . '(Bot-Zahl und Systeme sofort, Fraktionsanteil beim nächsten Weltstart).</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . sw_ei_form('bots',
            '<fieldset><legend>Anzahl</legend>'
            . '<p class="hinweis">Vorschlag für diesen Server: <strong>' . (int) $v['zahl'] . ' Bots</strong> – ' . (int) $v['cpu'] . ' Kerne, '
            . number_format_i18n($v['ram'] / 1024, 1) . ' GB Speicher (gemessen: etwa 350 Bots je Kern und 7 MB je Bot). Obergrenze ' . (int) $v['grenze'] . '.</p>'
            . '<label>Bots <output id="bz">' . (int) $b['zahl'] . '</output><input type="range" name="bots_zahl" min="0" max="' . (int) $v['grenze'] . '" step="50" value="' . (int) $b['zahl']
            . '" oninput="document.getElementById(\'bz\').value=this.value"></label>'
            . '</fieldset><fieldset><legend>Ankunft</legend>' . $wellen
            . '<p class="hinweis">Ein Viertel kommt gleich, der Rest Stunde für Stunde – so beginnt die Welt nicht überfüllt, und alle starten auf Stufe 1.</p>'
            . '</fieldset><fieldset><legend>Fraktionen</legend>'
            . '<label>Allianz <output id="fa">' . (int) $b['allianz'] . '</output> % · Horde <output id="fh">' . (100 - (int) $b['allianz']) . '</output> %'
            . '<input type="range" name="allianz" min="10" max="90" step="5" value="' . (int) $b['allianz']
            . '" oninput="document.getElementById(\'fa\').value=this.value;document.getElementById(\'fh\').value=100-this.value"></label>'
            . '</fieldset><fieldset><legend>Systeme</legend>' . $sys . $hinw
            . '<p class="hinweis">Ist ein System aus, verschwinden auch seine Seiten auf der Website und die Hinweise darauf.</p></fieldset>',
            'Speichern und weiter');
}

/** Wirtschaftsprofile: Raten (×), Kosten (×), Startgold (Gold), Börse, Dienste, Vorräte. */
const SW_EI_PROFILE = [
    'knapp'  => ['rate_xp' => 1, 'rate_gold' => 0.75, 'rate_beute' => 0.75, 'rate_ruf' => 1, 'rate_reparatur' => 1.5, 'ah_einlage' => 1.25, 'ah_anteil' => 1.25,
                 'startgold' => 0, 'haendler' => 1, 'echte_nachfrage' => 1, 'verbaende' => 5, 'verzaubern' => 1, 'herstellen' => 1, 'aufschlag' => 40,
                 'vorraete' => 1, 'respawn_nachfrage' => 1],
    'normal' => ['rate_xp' => 1, 'rate_gold' => 1, 'rate_beute' => 1, 'rate_ruf' => 1, 'rate_reparatur' => 1, 'ah_einlage' => 1, 'ah_anteil' => 1,
                 'startgold' => 0, 'haendler' => 1, 'echte_nachfrage' => 1, 'verbaende' => 10, 'verzaubern' => 1, 'herstellen' => 1, 'aufschlag' => 25,
                 'vorraete' => 1, 'respawn_nachfrage' => 1],
    'ueppig' => ['rate_xp' => 1, 'rate_gold' => 1.5, 'rate_beute' => 1.5, 'rate_ruf' => 1, 'rate_reparatur' => 0.5, 'ah_einlage' => 0.75, 'ah_anteil' => 0.75,
                 'startgold' => 0, 'haendler' => 1, 'echte_nachfrage' => 1, 'verbaende' => 15, 'verzaubern' => 1, 'herstellen' => 1, 'aufschlag' => 15,
                 'vorraete' => 1, 'respawn_nachfrage' => 1],
];
const SW_EI_PROFIL_NAMEN = ['knapp' => 'Knapp – Gold ist rar, Reparaturen teuer', 'normal' => 'Normal – wie im Original', 'ueppig' => 'Üppig – mehr Gold und Beute, günstiger Alltag', 'eigen' => 'Eigene Werte (unten)'];
// Feld => [Gruppe, Beschriftung, Art (x = Faktor, gold, prozent, stk, an), min, max]
const SW_EI_WFELDER = [
    'rate_xp' => ['Raten', 'Erfahrung', 'x', 0.25, 5], 'rate_gold' => ['Raten', 'Gold-Beute', 'x', 0.25, 5],
    'rate_beute' => ['Raten', 'Gegenstands-Beute', 'x', 0.25, 5], 'rate_ruf' => ['Raten', 'Ruf', 'x', 0.25, 5],
    'rate_reparatur' => ['Geldmenge & Kosten', 'Reparaturkosten', 'x', 0, 5], 'ah_einlage' => ['Geldmenge & Kosten', 'Auktionshaus: Einlage', 'x', 0, 5],
    'ah_anteil' => ['Geldmenge & Kosten', 'Auktionshaus: Anteil beim Verkauf', 'x', 0, 5], 'startgold' => ['Geldmenge & Kosten', 'Startgold neuer Charaktere', 'gold', 0, 100],
    'haendler' => ['Börse & Verbände', 'Händler-Bots und Spekulanten', 'an', 0, 1], 'echte_nachfrage' => ['Börse & Verbände', 'Händler kaufen nur, was wirklich gefragt ist', 'an', 0, 1],
    'verbaende' => ['Börse & Verbände', 'Verbände im Vorrat je Bot', 'stk', 0, 40],
    'verzaubern' => ['Dienste der Bots', 'Bots verzaubern gegen Bezahlung', 'an', 0, 1], 'herstellen' => ['Dienste der Bots', 'Bots stellen her und verkaufen im AH', 'an', 0, 1],
    'aufschlag' => ['Dienste der Bots', 'Aufschlag auf Dienste', 'prozent', 0, 200],
    'vorraete' => ['Vorräte & Respawn', 'Bots kaufen Vorräte (Essen, Munition, Verbände) selbst', 'an', 0, 1],
    'respawn_nachfrage' => ['Vorräte & Respawn', 'Gegner und Erze kommen schneller wieder, wo viele suchen', 'an', 0, 1],
];

function sw_ei_wirtschaft_speichern(array &$e): string {
    $p = sanitize_key((string) ($_POST['profil'] ?? ''));
    if (!isset(SW_EI_PROFIL_NAMEN[$p])) return 'Bitte ein Profil wählen.';
    $w = $p === 'eigen' ? [] : SW_EI_PROFILE[$p];
    if ($p === 'eigen') {
        foreach (SW_EI_WFELDER as $k => [$g, $t, $art, $lo, $hi]) {
            if ($art === 'an') { $w[$k] = !empty($_POST['w'][$k]) ? 1 : 0; continue; }
            $x = str_replace(',', '.', trim((string) ($_POST['w'][$k] ?? '')));
            if (!is_numeric($x) || (float) $x < $lo || (float) $x > $hi) return $t . ': ' . $lo . ' bis ' . $hi . '.';
            $w[$k] = in_array($art, ['x'], true) ? round((float) $x, 2) : (int) $x;
        }
    }
    $e['wirtschaft'] = ['profil' => $p, 'werte' => $w];
    sw_ei_speichern($e);
    return '';
}

function sw_ei_html_wirtschaft(array $e, string $fehler): string {
    $wi = ($e['wirtschaft'] ?? []) + ['profil' => 'normal', 'werte' => SW_EI_PROFILE['normal']];
    $w = $wi['werte'] + SW_EI_PROFILE['normal'];
    $prof = '';
    foreach (SW_EI_PROFIL_NAMEN as $k => $t)
        $prof .= '<label class="haken"><input type="radio" name="profil" value="' . esc_attr($k) . '"' . checked($wi['profil'], $k, false) . ' onchange="swWProfil(this.value)"> ' . esc_html($t) . '</label>';
    $gruppen = [];
    foreach (SW_EI_WFELDER as $k => [$g, $t, $art, $lo, $hi]) {
        $name = 'w[' . $k . ']';
        $feld = $art === 'an'
            ? '<label class="haken"><input type="checkbox" name="' . $name . '" value="1"' . checked((int) $w[$k], 1, false) . ' data-w="' . $k . '" onchange="swWEigen()"> ' . esc_html($t) . '</label>'
            : '<label>' . esc_html($t) . ' <small>(' . ($art === 'x' ? '×' : ($art === 'gold' ? 'Gold' : ($art === 'prozent' ? '%' : 'Stück'))) . ', ' . $lo . '–' . $hi . ')</small>'
              . '<input name="' . $name . '" inputmode="decimal" value="' . esc_attr((string) $w[$k]) . '" data-w="' . $k . '" oninput="swWEigen()"></label>';
        $gruppen[$g] = ($gruppen[$g] ?? '') . $feld;
    }
    $erw = '';
    foreach ($gruppen as $g => $f) $erw .= '<fieldset><legend>' . esc_html($g) . '</legend>' . $f . '</fieldset>';
    $js = '<script>var swWP=' . wp_json_encode(SW_EI_PROFILE) . ';'
        . 'function swWProfil(p){if(!swWP[p])return;document.querySelectorAll("[data-w]").forEach(function(f){var v=swWP[p][f.dataset.w];if(f.type==="checkbox")f.checked=!!v;else f.value=v;});}'
        . 'function swWEigen(){var r=document.querySelector("input[name=profil][value=eigen]");if(r)r.checked=true;}</script>';
    return '<p>Ein Profil setzt alle Werte auf einmal; unter „Einzelwerte“ lässt sich alles anpassen. Die Raten gelten für Spieler und Bots gleich. '
        . 'Händlerpreise bleiben wie im Original. Das Auktionshaus ist an Tag 1 leer und füllt sich nur durch echten Handel der Bots.</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . sw_ei_form('wirtschaft', '<fieldset><legend>Profil</legend>' . $prof . '</fieldset>'
            . '<details' . ($wi['profil'] === 'eigen' ? ' open' : '') . '><summary>Einzelwerte</summary>' . $erw . '</details>' . $js,
            'Speichern und weiter');
}

function sw_ei_dienste_speichern(array &$e): string {
    $st = sw_ei_stand(); $alt = $e['dienste'] ?? [];
    $v = fn($k) => trim(wp_unslash((string) ($_POST[$k] ?? '')));
    $d = ['ki' => in_array($v('ki'), ['aus', 'ollama'], true) ? $v('ki') : 'an', 'ollama_adresse' => strtolower($v('ollama_adresse')) ?: ($alt['ollama_adresse'] ?? 'host.docker.internal:11434'), 'ollama_modell' => $v('ollama_modell') ?: ($alt['ollama_modell'] ?? 'gemma3:12b'), 'ki_schluessel' => $alt['ki_schluessel'] ?? '', 'ki_info' => $alt['ki_info'] ?? '',
          'ki_grenze' => str_replace(',', '.', $v('ki_grenze')), 'sprachchat' => !empty($_POST['sprachchat']) ? 1 : 0,
          'schankraum' => (empty($st['schankraum_da']) || !empty($_POST['schankraum'])) ? 1 : 0 /* Vorgabe an; nur ein abgewähltes Häkchen schaltet aus (ein gesperrtes Häkchen sendet nichts) */,
          'schankraum_bots' => (!empty($_POST['schankraum_bots']) || empty($_POST['schankraum'])) ? 1 : 0, 'smtp' => $alt['smtp'] ?? []];
    if ($d['ki'] === 'ollama') {   // lokales Modell: keine Kosten, keine Grenze nötig
        if (!preg_match('/^[a-z0-9.-]{1,120}:[0-9]{2,5}$/', $d['ollama_adresse'])) return 'Ollama-Adresse: Rechner:Port, z. B. host.docker.internal:11434.';
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/', $d['ollama_modell'])) return 'Ollama-Modell: Name wie gemma3:12b.';
    }
    if ($d['ki'] !== 'an') $d['ki_grenze'] = (string) ($alt['ki_grenze'] ?? 2);   // Feld ist bei „Ohne KI“ ausgeblendet: Wert bleibt, nichts wird geprüft
    elseif (!is_numeric($d['ki_grenze']) || (float) $d['ki_grenze'] < 0 || (float) $d['ki_grenze'] > 1000) return 'KI-Kostengrenze: 0 bis 1000 US-$ am Tag (0 = keine Grenze).';
    $d['ki_grenze'] = round((float) $d['ki_grenze'], 2);
    $neu = $v('ki_schluessel');
    if ($d['ki'] === 'an' && $neu !== '') {
        if (!preg_match('/^sk-or-[A-Za-z0-9_-]{16,200}$/', $neu)) return 'Der KI-Schlüssel sieht nicht wie ein OpenRouter-Schlüssel aus (sk-or-…).';
        // Testabfrage: OpenRouter nennt zum Schlüssel Name, Grenze und Verbrauch (kostet nichts)
        $r = wp_remote_get('https://openrouter.ai/api/v1/key', ['timeout' => 10, 'headers' => ['Authorization' => 'Bearer ' . $neu]]);
        if (is_wp_error($r)) return 'OpenRouter nicht erreichbar: ' . $r->get_error_message();
        if (wp_remote_retrieve_response_code($r) !== 200) return 'OpenRouter lehnt den Schlüssel ab (Status ' . wp_remote_retrieve_response_code($r) . ').';
        $k = (array) (json_decode(wp_remote_retrieve_body($r), true)['data'] ?? []);
        $d['ki_info'] = 'geprüft' . (isset($k['label']) ? ': ' . $k['label'] : '') . (isset($k['limit']) && $k['limit'] !== null ? ', Grenze bei OpenRouter ' . $k['limit'] . ' $' : ', ohne Grenze bei OpenRouter')
            . (isset($k['usage']) ? ', bisher verbraucht ' . round((float) $k['usage'], 2) . ' $' : '');
        $d['ki_schluessel'] = sw_geheim_ver($neu);
    }
    if ($d['ki'] === 'aus' && !empty($e['bots']['sys']['hueter'])) $e['bots']['sys']['hueter'] = 0;   // die Hüter-KI braucht ein Sprachmodell
    if ($d['ki'] === 'an' && $d['ki_schluessel'] === '' && empty($st['ki_schluessel_da'])) return 'Für KI bitte einen OpenRouter-Schlüssel eintragen – oder „ohne KI“ wählen.';
    // E-Mail: leer = keine eigene Zustellung (WordPress-Standard)
    $host = strtolower($v('smtp_host'));
    if ($host === '') $d['smtp'] = [];
    else {
        $s = ['host' => $host, 'port' => (int) $v('smtp_port'), 'sicherheit' => $v('smtp_sicherheit'), 'nutzer' => $v('smtp_nutzer'),
              'von' => sanitize_email($v('smtp_von')), 'von_name' => sanitize_text_field($v('smtp_von_name')),
              'pass' => $v('smtp_pass') !== '' ? sw_geheim_ver($v('smtp_pass')) : ($alt['smtp']['pass'] ?? '')];
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $s['host'])) return 'SMTP-Server: nur Rechnername, z. B. smtp.example.org.';
        if ($s['port'] < 1 || $s['port'] > 65535) return 'SMTP-Port: z. B. 587.';
        if (!in_array($s['sicherheit'], ['tls', 'ssl', 'keine'], true)) return 'SMTP: bitte die Verschlüsselung wählen.';
        if (!is_email($s['von'])) return 'Absender-Adresse ungültig.';
        $d['smtp'] = $s;
        if (!empty($_POST['smtp_test'])) {
            $an = (string) ($e['admin']['mail'] ?? '');
            if (!is_email($an)) return 'Für die Testmail im Schritt „Admin“ eine E-Mail-Adresse angeben.';
            $GLOBALS['sw_smtp_einmal'] = $s;   // sw-mail.php nimmt diese Werte statt der gespeicherten
            $fehler = '';
            $f = function ($err) use (&$fehler) { $fehler = $err->get_error_message(); };
            add_action('wp_mail_failed', $f);
            $ok = wp_mail($an, 'Silberwacht: Testmail der Einrichtung', "Die E-Mail-Einstellungen funktionieren.\n");
            remove_action('wp_mail_failed', $f);
            unset($GLOBALS['sw_smtp_einmal']);
            if (!$ok) return 'Testmail nicht verschickt: ' . ($fehler ?: 'unbekannter Fehler');
            $d['smtp_test'] = 'Testmail an ' . $an . ' verschickt (' . wp_date('H:i') . ')';
        }
    }
    $e['dienste'] = $d;
    sw_ei_speichern($e);
    return '';
}

function sw_ei_html_dienste(array $e, string $fehler): string {
    $st = sw_ei_stand();
    $d = ($e['dienste'] ?? []) + ['ki' => 'an', 'ki_schluessel' => '', 'ki_info' => '', 'ki_grenze' => 2, 'sprachchat' => (int) ($st['sprachchat'] ?? 0),
        'schankraum' => 1 /* Vorgabe an; der Chat startet erst nach „Fertig“ und sobald die Geheimnisse da sind */, 'schankraum_bots' => 1, 'smtp' => [], 'ollama_adresse' => 'host.docker.internal:11434', 'ollama_modell' => 'gemma3:12b'];
    $s = $d['smtp'] + ['host' => '', 'port' => 587, 'sicherheit' => 'tls', 'nutzer' => '', 'von' => (string) ($e['admin']['mail'] ?? ''), 'von_name' => (string) ($e['server']['website_titel'] ?? 'Silberwacht'), 'pass' => ''];
    $hat_ki = $d['ki_schluessel'] !== '' || !empty($st['ki_schluessel_da']);
    $sich = '';
    foreach (['tls' => 'STARTTLS (Port 587)', 'ssl' => 'SSL (Port 465)', 'keine' => 'keine'] as $k => $t) $sich .= '<option value="' . $k . '"' . selected($s['sicherheit'], $k, false) . '>' . esc_html($t) . '</option>';
    return '<p>Dienste, die der Server von außen braucht. Alles ist freiwillig und bleibt später in der Verwaltung änderbar.</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . sw_ei_form('dienste',
            '<fieldset><legend>KI (OpenRouter)</legend>'
            . '<label class="haken"><input type="radio" name="ki" value="an"' . checked($d['ki'], 'an', false) . '> Mit KI: Bots reden frei, Zeitung, Hüter, Porträts</label>'
            . '<label class="haken"><input type="radio" name="ki" value="ollama"' . checked($d['ki'], 'ollama', false) . '> Lokal mit Ollama: Bot-Gespräche und Begleiter über ein eigenes Modell, keine Kosten</label>'
            . '<div class="ollama-felder"><label>Ollama-Adresse <small>(vom Docker-Host aus; Standard: Ollama auf diesem Rechner)</small><input name="ollama_adresse" value="' . esc_attr((string) $d['ollama_adresse']) . '"></label>'
            . '<label>Modell <small>(vorher mit <code>ollama pull</code> laden)</small><input name="ollama_modell" value="' . esc_attr((string) $d['ollama_modell']) . '"></label></div>'
            . '<label class="haken"><input type="radio" name="ki" value="aus"' . checked($d['ki'], 'aus', false) . '> Ohne KI: Bots antworten aus ihrem Vorrat, keine Kosten (die Hüter-KI wird dabei ausgeschaltet)</label>'
            . '<div class="ki-felder"><label>OpenRouter-Schlüssel' . ($hat_ki ? ' <small>(leer lassen = bleibt' . ($d['ki_info'] ? ' – ' . esc_html($d['ki_info']) : '') . ')</small>' : '')
            . '<input type="password" name="ki_schluessel" autocomplete="off" placeholder="sk-or-…"></label>'
            . '<label>Kostengrenze <small>(US-$ am Tag, 0 = keine; danach antworten die Bots bis Mitternacht aus ihrem Vorrat)</small>'
            . '<input name="ki_grenze" inputmode="decimal" value="' . esc_attr((string) $d['ki_grenze']) . '"></label>'
            . '<p class="hinweis">Der Schlüssel wird beim Speichern bei OpenRouter geprüft und steht danach nur in der Server-Konfiguration.</p></div>'
            . '</fieldset><fieldset><legend>Sprechen und Chatten</legend>'
            . '<label class="haken"><input type="checkbox" name="sprachchat" value="1"' . checked((int) $d['sprachchat'], 1, false) . '> Sprachchat im Spiel (Nähe, Funk' . (!empty($st['sprachchat_port']) ? '; UDP-Port ' . esc_html($st['sprachchat_port']) . ' muss von außen erreichbar sein' : '') . ')</label>'
            . '<label class="haken"><input type="checkbox" name="schankraum" value="1"' . checked((int) $d['schankraum'], 1, false) . (empty($st['schankraum_da']) ? ' disabled' : '') . '> <span>Schankraum: Chat mit Sprache und Video auf der Website, verbunden mit dem Spielchat'
            . (empty($st['schankraum_da']) ? '<br><small>Die Schankraum-Geheimnisse fehlen: <code>docker compose run --rm --no-deps init</code> erzeugt sie.</small>' : '<br><small>Startet nach „Fertig“ von selbst, ohne weiteren Handgriff. Der Chat braucht dann ein bis zwei Minuten, beim ersten Mal etwas länger (Virenprüfung).</small>') . '</span></label>'
            . '<label class="haken"><input type="checkbox" name="schankraum_bots" value="1"' . checked((int) $d['schankraum_bots'], 1, false) . '> <span>Bot-Spieler antworten im Schankraum<br><small>Wer im Chat schreibt, bekommt Antwort von den Spielern hinter den Bots (als Mensch, ohne Lore der Charaktere). Kostet KI, zählt zur Tagesgrenze oben.</small></span></label>'
            . '</fieldset><fieldset><legend>E-Mail</legend>'
            . '<p class="hinweis">Für Registrierung, Passwort vergessen und Benachrichtigungen. Ohne SMTP-Server verschickt die Website keine zuverlässigen E-Mails.</p>'
            . '<label>SMTP-Server <small>(leer = keine E-Mail)</small><input name="smtp_host" value="' . esc_attr($s['host']) . '" placeholder="smtp.example.org"></label>'
            . '<label>Port<input name="smtp_port" inputmode="numeric" value="' . esc_attr((string) $s['port']) . '"></label>'
            . '<label>Verschlüsselung<select name="smtp_sicherheit">' . $sich . '</select></label>'
            . '<label>Benutzer<input name="smtp_nutzer" value="' . esc_attr($s['nutzer']) . '" autocomplete="off"></label>'
            . '<label>Passwort' . ($s['pass'] !== '' ? ' <small>(leer lassen = bleibt)</small>' : '') . '<input type="password" name="smtp_pass" autocomplete="new-password"></label>'
            . '<label>Absender-Adresse<input type="email" name="smtp_von" value="' . esc_attr($s['von']) . '"></label>'
            . '<label>Absender-Name<input name="smtp_von_name" value="' . esc_attr($s['von_name']) . '"></label>'
            . '<label class="haken"><input type="checkbox" name="smtp_test" value="1"> Beim Speichern eine Testmail an die Admin-Adresse schicken</label>'
            . (!empty($d['smtp_test']) ? '<p class="hinweis">✓ ' . esc_html($d['smtp_test']) . '</p>' : '')
            . '</fieldset>',
            'Speichern und weiter');
}

// ---------------------------------------------------------------- Schritt Spieldaten (Stream aus der Storage Box)
const SW_EI_STREAM_QUELLE = '#^[A-Za-z0-9][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*:[A-Za-z0-9._/-]*$#';
const SW_EI_STREAM_SCHLUESSEL = '#^-----BEGIN (OPENSSH|RSA|EC) PRIVATE KEY-----\n[A-Za-z0-9+/=\n]+-----END (OPENSSH|RSA|EC) PRIVATE KEY-----$#';

/** '' = in Ordnung, sonst die Meldung. $schluessel leer = der gespeicherte bleibt (nur wenn $schluessel_da). */
function sw_ei_stream_pruefen(string $quelle, string $port, string $schluessel, bool $schluessel_da): string {
    if (!preg_match(SW_EI_STREAM_QUELLE, $quelle)) return 'Quelle bitte als benutzer@host: angeben, zum Beispiel u123456-sub1@u123456-sub1.your-storagebox.de:';
    if (!preg_match('/^\d{1,5}$/', $port) || (int) $port < 1 || (int) $port > 65535) return 'Port: eine Zahl zwischen 1 und 65535 (Storage Box: 23).';
    if ($schluessel === '') return $schluessel_da ? '' : 'Bitte den privaten SSH-Schlüssel für den Lesezugriff einfügen.';
    if (strlen($schluessel) > 8192 || !preg_match(SW_EI_STREAM_SCHLUESSEL, $schluessel)) return 'Das ist kein privater SSH-Schlüssel (er beginnt mit -----BEGIN OPENSSH PRIVATE KEY-----).';
    return '';
}

function sw_ei_spieldaten_speichern(array &$e): string {
    $alt = $e['spieldaten'] ?? [];
    if (!empty($_POST['ohne'])) {
        $e['spieldaten'] = ['ohne' => true] + array_intersect_key($alt, ['schluessel_da' => 1]);
        sw_ei_speichern($e);
        return '';
    }
    if (!empty($_POST['weiter'])) {   // nach erfolgreichem Holen
        return (sw_ei_status((string) ($alt['auftrag'] ?? ''))['zustand'] ?? '') === 'fertig' ? '' : 'Die Daten sind noch nicht vollständig geholt.';
    }
    $q = trim((string) ($_POST['quelle'] ?? ''));
    $p = trim((string) ($_POST['port'] ?? '')) ?: '23';
    $k = trim(str_replace("\r", '', (string) wp_unslash($_POST['schluessel'] ?? '')));
    $fehler = sw_ei_stream_pruefen($q, $p, $k, !empty($alt['schluessel_da']));
    if ($fehler !== '') return $fehler;
    $id = gmdate('Ymd-His') . '-st' . bin2hex(random_bytes(2));
    if ($k !== '') {   // privat und kurzlebig: der Verwalter legt ihn mit 0600 unter /einstellungen ab und löscht diese Datei
        $alt_umask = umask(022);
        $ok = @file_put_contents(SW_EI_DIR . "/$id.stream-schluessel", $k . "\n");
        umask($alt_umask);
        if ($ok === false) return 'Der Schlüssel konnte nicht abgelegt werden (' . SW_EI_DIR . ' nicht beschreibbar).';
    }
    $tmp = SW_EI_DIR . "/$id.tmp";
    $inhalt = "befehl=stream-holen\nquelle=$q\nport=$p\nnutzer=" . ($e['admin']['name'] ?? '') . "\n";
    if (@file_put_contents($tmp, $inhalt) === false || !@rename($tmp, SW_EI_DIR . "/$id.auftrag")) return 'Auftrag konnte nicht abgelegt werden (' . SW_EI_DIR . ' nicht beschreibbar).';
    $e['spieldaten'] = ['quelle' => $q, 'port' => $p, 'auftrag' => $id, 'schluessel_da' => true, '_bleibe' => true];
    sw_ei_speichern($e);
    return '';
}

function sw_ei_spieldaten_laeuft(array $e): bool {
    $id = (string) ($e['spieldaten']['auftrag'] ?? '');
    return $id !== '' && !in_array(sw_ei_status($id)['zustand'] ?? '', ['fertig', 'fehler', 'abgebrochen'], true);
}

function sw_ei_html_spieldaten(array $e, string $fehler): string {
    $sd = $e['spieldaten'] ?? [];
    $id = (string) ($sd['auftrag'] ?? '');
    $z = $id !== '' ? (sw_ei_status($id)['zustand'] ?? 'wartet') : '';
    $kopf = '<p>Die Spieldaten des Client-Streams (rund 25 GB) holt der Server aus einer Hetzner Storage Box. Das Herunterladen läuft fortsetzbar im Hintergrund '
        . 'und wird gegen das Manifest geprüft. Wer den Server nur ausprobiert, kann den Schritt überspringen und die Daten später in der Verwaltung holen.</p>';
    $stand = '';
    if ($id !== '') {
        $stand = '<h3>Stand: ' . esc_html(['wartet' => 'wartet auf den Verwalter', 'laeuft' => 'läuft', 'fertig' => 'fertig', 'fehler' => 'Fehler'][$z] ?? $z) . '</h3>';
        $zeilen = array_slice(@file(SW_EI_DIR . "/$id.fortschritt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -6);
        $stand .= '<ul class="fortschritt">';
        foreach ($zeilen as $l) $stand .= '<li>' . esc_html(str_replace("\t", '  ', $l)) . '</li>';
        $d = trim((string) @file_get_contents(SW_EI_DIR . "/$id.fortschritt.detail"));
        $stand .= '</ul>' . ($d !== '' ? '<p><small>' . esc_html($d) . '</small></p>' : '');
    }
    $weiter = $z === 'fertig' ? sw_ei_form('spieldaten', '<input type="hidden" name="weiter" value="1">', 'Weiter') : '';
    $form = sw_ei_form('spieldaten',
        '<label>Quelle <small>(benutzer@host: der Storage Box, Lesezugriff)</small><input name="quelle" value="' . esc_attr((string) ($sd['quelle'] ?? '')) . '" placeholder="u123456-sub1@u123456-sub1.your-storagebox.de:" autocomplete="off"></label>'
        . '<label>Port<input name="port" inputmode="numeric" value="' . esc_attr((string) ($sd['port'] ?? '23')) . '"></label>'
        . '<label>Privater SSH-Schlüssel' . (!empty($sd['schluessel_da']) ? ' <small>(leer lassen = bleibt)</small>' : '')
        . '<textarea name="schluessel" rows="5" autocomplete="off" spellcheck="false" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea></label>'
        . '<p class="hinweis">Der Schlüssel wird nur an den Verwalter übergeben und dort mit Leserechten nur für ihn abgelegt.</p>',
        $id !== '' && $z === 'fehler' ? 'Noch einmal versuchen' : 'Speichern und Daten holen');
    $ohne = sw_ei_form('spieldaten', '<input type="hidden" name="ohne" value="1">', 'Ohne Spieldaten weiter');
    return $kopf . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '') . $stand . $weiter . ($z === 'laeuft' || $z === 'wartet' ? '' : $form) . $ohne;
}

/** Einstellungen der Stufe 3 für den Host (k=v); der KI-Schlüssel nur entschlüsselt in die 0600-Datei. */
function sw_ei_einst_stufe3(array $e): array {
    $b = $e['bots'] ?? []; $w = $e['wirtschaft']['werte'] ?? []; $d = $e['dienste'] ?? [];
    $z = [];
    if ($b) {
        $z += ['bots_zahl' => $b['zahl'], 'bots_wellen_stunden' => $b['wellen'], 'bots_horde' => 100 - (int) $b['allianz']];
        foreach ($b['sys'] as $k => $an) $z['sys_' . $k] = $an;
    }
    foreach ($w as $k => $x) $z[$k] = $k === 'startgold' ? (int) $x * 10000 : $x;   // Gold → Kupfer
    if ($d) {
        $z += ['ki_tagesgrenze' => $d['ki_grenze'], 'sprachchat' => $d['sprachchat'], 'schankraum' => $d['schankraum']];
        if ($d['ki'] === 'aus') $z['ki_schluessel'] = 'aus';
        elseif ($d['ki'] === 'ollama') $z += ['ki_ollama' => $d['ollama_adresse'], 'ki_ollama_modell' => $d['ollama_modell']];
        elseif ($d['ki_schluessel'] !== '' && ($k = sw_geheim_ent($d['ki_schluessel'])) !== '') $z['ki_schluessel'] = $k;
    }
    return $z;
}

// ---------------------------------------------------------------- Fertig: Konten anlegen, Auftrag schreiben
function sw_ei_fertig(array &$e): string {
    $a = $e['admin'] ?? [];
    if (empty($a['name']) || empty($a['verifier'])) return 'Erst im Schritt „Admin“ Name und Passwort festlegen.';
    if (empty($e['server'])) return 'Erst den Schritt „Server“ ausfüllen.';
    if (empty($e['zeitalter']['bestaetigt'])) return 'Erst im Schritt „Startzeitalter“ die Folgen bestätigen.';
    foreach (['bots' => 'Bots', 'wirtschaft' => 'Wirtschaft', 'dienste' => 'Dienste'] as $k => $t)
        if (empty($e[$k])) return 'Erst den Schritt „' . $t . '“ ansehen und speichern.';
    $sd = $e['spieldaten'] ?? [];
    if (empty($sd)) return 'Erst den Schritt „Spieldaten“ ansehen: Daten holen oder bewusst überspringen.';
    if (empty($sd['ohne']) && (sw_ei_status((string) ($sd['auftrag'] ?? ''))['zustand'] ?? '') !== 'fertig')
        return 'Die Spieldaten sind noch nicht vollständig geholt (Schritt „Spieldaten“).';
    if (empty($_POST['bestaetigt'])) return 'Bitte bestätigen, dass die Welt jetzt eröffnet werden soll.';
    $f = sw_ei_konten_anlegen($a);
    if ($f !== '') return $f;
    sw_ei_website_anwenden($e);
    return sw_ei_auftrag_schreiben($e);
}

function sw_ei_konten_anlegen(array $a): string {
    global $wpdb;
    // Website: Administrator, Login in Kleinbuchstaben (wie bisher ivan ↔ IVAN; sw_apps_gm_level vergleicht ohne Groß/klein)
    $login = strtolower($a['name']);
    $uid = (int) username_exists($login);
    if (!$uid) {
        $uid = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(32), 'user_email' => $a['mail'],
            'display_name' => $a['name'], 'nickname' => $a['name'], 'role' => 'administrator']);
        if (is_wp_error($uid)) return 'Website-Konto nicht angelegt: ' . $uid->get_error_message();
    } else {
        (new WP_User($uid))->set_role('administrator');
    }
    $wpdb->update($wpdb->users, ['user_pass' => $a['wp_hash']], ['ID' => $uid]);
    clean_user_cache($uid);
    // Seiten, Produkte … gelöschter Nutzer hat der Werkzustand auf Autor 0 gesetzt (SW-733) – sie gehören jetzt dem Admin
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_author = %d WHERE post_author = 0", $uid));

    // Spiel: Konto mit GM-Stufe 3 auf allen Realms
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return 'Keine Verbindung zur Spieldatenbank.';
    $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['auth' => 'acore_auth'];
    $auth = preg_replace('/[^a-z0-9_]/', '', $n['auth']);
    $salt = hex2bin($a['salt']); $ver = hex2bin($a['verifier']); $mail = strtoupper($a['mail']); $name = $a['name'];
    $st = $db->prepare("INSERT INTO {$auth}.account (username, salt, verifier, email, reg_mail, joindate, expansion)
        VALUES (?, ?, ?, ?, ?, NOW(), 2) ON DUPLICATE KEY UPDATE salt = VALUES(salt), verifier = VALUES(verifier), email = VALUES(email)");
    if (!$st) { $db->close(); return 'Spielkonto: ' . $db->error; }
    $st->bind_param('sssss', $name, $salt, $ver, $mail, $mail);
    $ok = $st->execute(); $err = $st->error; $st->close();
    if (!$ok) { $db->close(); return 'Spielkonto nicht angelegt: ' . $err; }
    $st = $db->prepare("INSERT INTO {$auth}.account_access (id, gmlevel, RealmID, comment)
        SELECT id, 3, -1, 'Einrichtung' FROM {$auth}.account WHERE username = ? ON DUPLICATE KEY UPDATE gmlevel = 3");
    $st->bind_param('s', $name);
    $ok = $st->execute(); $err = $st->error; $st->close(); $db->close();
    return $ok ? '' : 'GM-Rechte nicht gesetzt: ' . $err;
}

function sw_ei_auftrag_schreiben(array &$e): string {
    $id = gmdate('Ymd-His') . '-ei' . bin2hex(random_bytes(2));
    $inhalt = "befehl=einrichtung\nnutzer={$e['admin']['name']}\ncode={$e['code']}\n";
    $tmp = SW_EI_DIR . "/$id.tmp";
    // Einstellungen für den Host zuerst (der Auftragsläufer liest sie, sobald die .auftrag-Datei da ist); keine Geheimnisse
    $srv = $e['server'] ?? []; $za = $e['zeitalter'] ?? [];
    $einst = '';
    foreach (['realm_name' => $srv['realm_name'] ?? '', 'realm_adresse' => $srv['realm_adresse'] ?? '', 'realm_typ' => $srv['realm_typ'] ?? '',
              'website_url' => $srv['website_url'] ?? '', 'phase' => $za['phase'] ?? '', 'wechsel' => $za['wechsel'] ?? ''] as $k => $v)
        if ((string) $v !== '') $einst .= $k . '=' . str_replace(["\n", "\r"], '', (string) $v) . "\n";
    foreach (sw_ei_einst_stufe3($e) as $k => $v) $einst .= $k . '=' . str_replace(["\n", "\r"], '', (string) $v) . "\n";
    // enthält ggf. den KI-Schlüssel. Der Verwalter liest die Datei als „nobody“ (der Assistent schreibt als www-data): 0644, nur für die
    // Dienste, die diesen Ordner einbinden, und der Verwalter löscht sie nach dem Lauf.
    $alt = umask(022);
    $ok = @file_put_contents(SW_EI_DIR . "/$id.einstellungen", $einst);
    umask($alt);
    if ($ok === false) return 'Einstellungen konnten nicht abgelegt werden.';
    if (@file_put_contents($tmp, $inhalt) === false || !@rename($tmp, SW_EI_DIR . "/$id.auftrag"))
        return 'Auftrag konnte nicht abgelegt werden (' . SW_EI_DIR . ' nicht beschreibbar).';
    $e['auftrag'] = $id;
    sw_ei_speichern($e);
    return '';
}

// ---------------------------------------------------------------- Ausgabe
function sw_ei_status(string $id): array {
    $z = [];
    foreach (@file(SW_EI_DIR . "/$id.status", FILE_IGNORE_NEW_LINES) ?: [] as $l) { [$k, $v] = array_pad(explode('=', $l, 2), 2, ''); $z[$k] = $v; }
    return $z;
}

function sw_ei_html_code(string $fehler): string {
    return '<p>Die Welt steht still, bis die Einrichtung abgeschlossen ist. Es gibt noch keine Bots, keine Spielzeit und keine Anmeldung.</p>'
        . '<p>Wer den Server betreibt, findet den Einrichtungscode auf dem Server: auf der Willkommensseite <code>http://127.0.0.1:' . (int) (getenv('SW_WILLKOMMEN_PORT') ?: 8099) . '</code> (nur von diesem Rechner aus; der Port steht in <code>SW_WILLKOMMEN_PORT</code>) oder mit diesem Befehl:</p><pre>docker compose run --rm --no-deps init schluessel</pre>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . '<form method="post" action="' . esc_url(home_url('/')) . '"><label>Einrichtungscode<input name="sw_ei_code" autocomplete="off" autocapitalize="characters" '
        . 'placeholder="XXXX-XXXX-XXXX-XXXX" required autofocus></label><button>Weiter</button></form>';
}

function sw_ei_html_leiste(string $aktiv): string {
    $h = '<ol class="leiste">';
    foreach (sw_ei_schritte() as $k => [$t, $bereit]) {
        $cls = $k === $aktiv ? 'aktiv' : ($bereit ? '' : 'spaeter');
        $h .= '<li class="' . $cls . '">' . ($bereit && $k !== $aktiv ? '<a href="' . esc_url(home_url('/?schritt=' . $k)) . '">' . esc_html($t) . '</a>' : esc_html($t))
            . ($bereit ? '' : ' <small>kommt noch</small>') . '</li>';
    }
    return $h . '</ol>';
}

function sw_ei_form(string $schritt, string $inhalt, string $knopf, bool $datei = false): string {
    $ziel = $schritt === 'zeitalter_ok' ? 'zeitalter' : $schritt;
    return '<form method="post"' . ($datei ? ' enctype="multipart/form-data"' : '') . ' action="' . esc_url(home_url('/?schritt=' . $ziel)) . '"><input type="hidden" name="sw_ei_schritt" value="' . esc_attr($schritt) . '">'
        . '<input type="hidden" name="sw_ei_csrf" value="' . esc_attr(sw_ei_csrf()) . '">' . $inhalt . '<button>' . esc_html($knopf) . '</button></form>';
}

function sw_ei_html_admin(array $e, string $fehler): string {
    $a = $e['admin'] ?? [];
    $hat = !empty($a['verifier']);
    return '<p>Ein Konto für beides: im Spiel GM-Stufe 3, auf der Website Administrator. Alle anderen Konten hat der Werkzustand gelöscht.</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . sw_ei_form('admin',
            '<label>Kontoname<input name="name" value="' . esc_attr($a['name'] ?? '') . '" maxlength="16" pattern="[A-Za-z0-9]{3,16}" required autocomplete="off" autocapitalize="off" spellcheck="false"></label>'
            . '<label>Passwort' . ($hat ? ' <small>(leer lassen = bleibt)</small>' : '') . '<input type="password" name="pw" maxlength="16" ' . ($hat ? '' : 'required ') . 'autocomplete="new-password"></label>'
            . '<label>Passwort wiederholen<input type="password" name="pw2" maxlength="16" autocomplete="new-password"></label>'
            . '<label>E-Mail <small>(freiwillig)</small><input type="email" name="mail" value="' . esc_attr($a['mail'] ?? '') . '"></label>'
            . '<p class="hinweis">Im Spiel zählt das Passwort ohne Groß- und Kleinschreibung, auf der Website mit.</p>',
            'Speichern und weiter');
}

function sw_ei_html_zusammenfassung(array $e, string $fehler): string {
    $a = $e['admin'] ?? []; $srv = $e['server'] ?? []; $za = $e['zeitalter'] ?? [];
    $fehlt = '<em>fehlt</em>';
    $z = !empty($za['phase']) ? sw_ei_zeitalter_eins($za['phase']) : null;
    $zeilen = [
        'Admin' => !empty($a['name']) ? esc_html($a['name'] . ' (Spiel GM 3, Website ' . strtolower($a['name']) . ')') : $fehlt,
        'Realm' => $srv ? esc_html($srv['realm_name'] . ' · ' . (SW_EI_REALM_TYPEN[$srv['realm_typ']] ?? '?')) : $fehlt,
        'Spiel-Adresse' => $srv ? esc_html($srv['realm_adresse']) : $fehlt,
        'Website' => $srv ? esc_html($srv['website_titel'] . ' · ' . $srv['website_url']) . (!empty($srv['logo']) ? ' · mit Logo' : '') : $fehlt,
        'Update-Adresse' => $srv ? esc_html(rtrim($srv['website_url'], '/') . '/stream/') . ' <small>(abgeleitet)</small>' : $fehlt,
        'Registrierung' => $srv ? esc_html(SW_EI_REG[$srv['registrierung']] . ($srv['registrierung'] === 'einladung' ? ' · Code ' . $srv['einladung'] : '')) : $fehlt,
        'Spieldaten' => !empty($e['spieldaten']['ohne']) ? 'übersprungen (später in der Verwaltung)' : (!empty($e['spieldaten']['quelle']) ? esc_html($e['spieldaten']['quelle']) : $fehlt),
        'Startzeitalter' => $z ? esc_html($z['phase'] . ' – ' . $z['titel'] . ' (' . $z['erweiterung'] . ', Stufe ' . $z['hoechststufe'] . ')')
            . (empty($za['bestaetigt']) ? ' <small>(Folgen noch nicht bestätigt)</small>' : '') : $fehlt,
        'Zeitalterwechsel' => $za ? esc_html(SW_EI_WECHSEL[$za['wechsel']] ?? '?') . ($za['wechsel'] === 'auto' ? esc_html(', frühestens nach ' . $za['tage'] . ' Tagen je Kapitel') : '') : $fehlt,
    ];
    $b = $e['bots'] ?? []; $wi = $e['wirtschaft'] ?? []; $d = $e['dienste'] ?? [];
    $zeilen['Bots'] = $b ? esc_html($b['zahl'] . ' Bots, ' . ($b['wellen'] ? 'in Wellen über ' . $b['wellen'] . ' Stunden' : 'alle sofort')
        . ', Allianz ' . $b['allianz'] . ' % · Horde ' . (100 - $b['allianz']) . ' %') : $fehlt;
    $an = []; $aus = [];
    foreach (SW_SYSTEME as $k => $x) { if (!empty($b['sys'][$k])) $an[] = $x['titel']; else $aus[] = $x['titel']; }
    $zeilen['Systeme'] = $b ? esc_html(($an ? 'an: ' . implode(', ', $an) : 'alle aus') . ($aus ? ' · aus: ' . implode(', ', $aus) : '')) : $fehlt;
    if ($wi) {
        $w = $wi['werte'];
        $zeilen['Wirtschaft'] = esc_html((SW_EI_PROFIL_NAMEN[$wi['profil']] ?? $wi['profil']) . ' · Erfahrung ×' . $w['rate_xp'] . ', Gold ×' . $w['rate_gold']
            . ', Beute ×' . $w['rate_beute'] . ', Reparatur ×' . $w['rate_reparatur'] . ', Startgold ' . $w['startgold'] . ' g, Aufschlag ' . $w['aufschlag'] . ' %');
    } else $zeilen['Wirtschaft'] = $fehlt;
    if ($d) {
        $zeilen['KI'] = esc_html($d['ki'] === 'aus' ? 'ohne KI' : ($d['ki'] === 'ollama' ? 'lokal: Ollama ' . $d['ollama_adresse'] . ', Modell ' . $d['ollama_modell'] : 'OpenRouter') . ($d['ki_schluessel'] !== '' ? ' (neuer Schlüssel, ' . $d['ki_info'] . ')' : ' (Schlüssel bleibt)')
            . ', Grenze ' . ($d['ki_grenze'] > 0 ? $d['ki_grenze'] . ' $ am Tag' : 'keine'));
        $zeilen['Sprechen/Chat'] = esc_html('Sprachchat ' . ($d['sprachchat'] ? 'an' : 'aus') . ' · Schankraum ' . ($d['schankraum'] ? 'an' : 'aus') . ' · Bot-Spieler im Chat ' . (($d['schankraum_bots'] ?? 1) ? 'an' : 'aus'));
        $zeilen['E-Mail'] = esc_html($d['smtp'] ? $d['smtp']['host'] . ':' . $d['smtp']['port'] . ' als ' . $d['smtp']['von'] . (!empty($d['smtp_test']) ? ' · Test ok' : ' · nicht getestet') : 'keine eigene Zustellung');
    } else { $zeilen['KI'] = $zeilen['Sprechen/Chat'] = $zeilen['E-Mail'] = $fehlt; }
    $tab = '<dl>';
    foreach ($zeilen as $k => $v) $tab .= '<dt>' . esc_html($k) . '</dt><dd>' . wp_kses($v, ['em' => [], 'small' => []]) . '</dd>';
    $tab .= '</dl>';
    return $tab . '<p>Mit „Fertig“ werden die Konten angelegt, und die Welt wird eröffnet: Stack starten, Bots erschaffen, Begleiter-Karten, '
        . 'erste Zeitung, Nullpunkt „werkzustand“, Selbsttest. Das dauert je nach Bot-Zahl 20–60 Minuten. Der Fortschritt erscheint hier.</p>'
        . ($fehler ? '<p class="fehler">' . esc_html($fehler) . '</p>' : '')
        . sw_ei_form('zusammenfassung', '<label class="haken"><input type="checkbox" name="bestaetigt" value="1" required> Welt jetzt eröffnen</label>', 'Fertig');
}

function sw_ei_html_fortschritt(array $e): string {
    $id = preg_replace('/[^A-Za-z0-9._-]/', '', (string) $e['auftrag']);
    $st = sw_ei_status($id);
    $zustand = $st['zustand'] ?? (is_file(SW_EI_DIR . "/$id.auftrag") ? 'wartet' : 'laeuft');
    $h = '<p>Auftrag <code>' . esc_html($id) . '</code>: <strong>' . esc_html(['wartet' => 'wartet auf den Server', 'laeuft' => 'läuft',
        'fertig' => 'fertig', 'fehler' => 'Fehler', 'abgebrochen' => 'abgebrochen'][$zustand] ?? $zustand) . '</strong></p>';
    $schritte = @file(SW_EI_DIR . "/$id.fortschritt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    if ($schritte) {
        $h .= '<ol class="fortschritt">';
        foreach (array_slice($schritte, -25) as $l) { [$t, $x] = array_pad(explode("\t", $l, 2), 2, ''); $h .= '<li><time>' . esc_html($t) . '</time> ' . esc_html($x) . '</li>'; }
        $h .= '</ol>';
    }
    $d = trim((string) @file_get_contents(SW_EI_DIR . "/$id.fortschritt.detail"));
    if ($d !== '') $h .= '<p class="hinweis">' . esc_html($d) . '</p>';
    if ($zustand === 'fehler') {
        $log = @file(SW_EI_DIR . "/$id.log", FILE_IGNORE_NEW_LINES) ?: [];
        $h .= '<p class="fehler">Die Eröffnung ist fehlgeschlagen. Letzte Zeilen des Protokolls:</p><pre>' . esc_html(implode("\n", array_slice($log, -15))) . '</pre>'
            . '<form method="post" action="' . esc_url(home_url('/')) . '"><input type="hidden" name="sw_ei_csrf" value="' . esc_attr(sw_ei_csrf()) . '">'
            . '<button name="sw_ei_nochmal" value="1">Erneut versuchen</button> <button name="sw_ei_zurueck" value="1" class="zweit">Zurück zu den Schritten</button></form>';
    } else {
        $h .= '<p class="hinweis">Die Seite lädt sich alle 10 Sekunden neu. Ist alles fertig, erscheint hier die Website. Anmelden kannst du dich dann mit dem Admin-Konto.</p>';
    }
    return $h;
}

function sw_ei_ausgabe(string $titel, string $html, int $neu_laden = 0): void {
    status_header(503);
    header('Retry-After: 60');
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . ($neu_laden ? '<meta http-equiv="refresh" content="' . $neu_laden . '">' : '')
        . '<title>' . esc_html($titel) . '</title><style>'
        . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#14110e;color:#e8dcc4;font:16px/1.5 system-ui,sans-serif;padding:16px}'
        . 'main{width:100%;max-width:40rem;background:#1c1813;border:1px solid #3a3128;border-radius:12px;padding:24px}'
        . 'h1{font:600 1.5rem Georgia,serif;color:#e2b04a;margin:0 0 .75rem}a{color:#e2b04a}'
        . 'label{display:block;margin:.75rem 0}input:not([type=checkbox]):not([type=radio]){display:block;width:100%;margin-top:.25rem;padding:.55rem .7rem;background:#14110e;color:#e8dcc4;border:1px solid #4a3f33;border-radius:8px;font:inherit}'
        . 'input:focus{outline:2px solid #e2b04a;outline-offset:1px}label.haken{display:flex;gap:.5rem;align-items:center}'
        . 'button{margin-top:1rem;padding:.6rem 1.2rem;background:#e2b04a;color:#14110e;border:0;border-radius:8px;font:600 1rem system-ui;cursor:pointer}'
        . 'button.zweit{background:none;color:#e2b04a;border:1px solid #e2b04a}'
        . 'pre{white-space:pre-wrap;word-break:break-word;background:#14110e;border:1px solid #3a3128;border-radius:8px;padding:.6rem .8rem;overflow:auto;font-size:.85rem}'
        . 'form:has(input[name=ki][value=aus]:checked) .ki-felder,form:has(input[name=ki][value=ollama]:checked) .ki-felder{display:none}form:not(:has(input[name=ki][value=ollama]:checked)) .ollama-felder{display:none}'
        . '.fehler{color:#ff9a7a;font-weight:600}.hinweis,small{color:#b3a68e}'
        . '.leiste{list-style:none;display:flex;flex-wrap:wrap;gap:.35rem;padding:0;margin:0 0 1.25rem;counter-reset:s}'
        . '.leiste li{counter-increment:s;padding:.2rem .6rem;border:1px solid #3a3128;border-radius:999px;font-size:.85rem}'
        . '.leiste li::before{content:counter(s) ". "}.leiste li.aktiv{background:#e2b04a;color:#14110e;border-color:#e2b04a}'
        . '.leiste li.spaeter{opacity:.5}.leiste small{display:none}'
        . 'dl{display:grid;grid-template-columns:max-content 1fr;gap:.35rem 1rem}dt{color:#b3a68e}dd{margin:0}'
        . 'fieldset{border:1px solid #3a3128;border-radius:10px;margin:1rem 0;padding:.25rem 1rem .75rem}legend{color:#e2b04a;padding:0 .4rem}'
        . 'select,textarea{display:block;width:100%;margin-top:.25rem;padding:.55rem .7rem;background:#14110e;color:#e8dcc4;border:1px solid #4a3f33;border-radius:8px;font:inherit}'
        . 'h2{font:600 1.15rem Georgia,serif;color:#e2b04a;margin:.25rem 0 .5rem}h3{font:600 1rem Georgia,serif;color:#e2b04a;margin:1rem 0 .4rem}'
        . '.folgen{border:1px solid #e2b04a;border-radius:10px;padding:.75rem 1rem;margin:0 0 1rem}.ok{color:#9fd98a;font-weight:600}'
        . '.za{display:grid;gap:.3rem}.za-eintrag{display:flex;gap:.6rem;align-items:flex-start;margin:0;padding:.35rem .5rem;border-radius:8px}'
        . '.za-eintrag:hover{background:#241e17}.za-eintrag input{margin-top:.3rem}.za-eintrag.aus{opacity:.55}.logo{display:block;margin:.3rem 0}'
        . '@media(max-width:480px){dl{grid-template-columns:1fr;gap:0}dd{margin-bottom:.45rem}main{padding:18px}}'
        . '.fortschritt{padding-left:1.2rem;font-size:.9rem}.fortschritt time{color:#b3a68e;font-variant-numeric:tabular-nums}'
        . '</style></head><body><main><h1>' . esc_html($titel) . '</h1>' . $html . '</main></body></html>';
}
