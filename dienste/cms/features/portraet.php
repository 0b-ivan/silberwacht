<?php
/*
 * Porträt des Bots des Tages aus dem 3D-Modellbetrachter (Teil von „steckbriefe“, eingebunden aus steckbriefe.php).
 * Seit 20.11.2026 auch für jeden Steckbrief ohne Bild: Ruft jemand /steckbriefe/?bot=<Name> auf und hat der Bot eine
 * Lebensgeschichte, aber kein Bild (kein KI-Porträt gewählt), zeichnet derselbe Ablauf sein Porträt. Der Bot des Tages
 * hat Vorrang.
 *
 * Warum so: Auf dem Server gibt es keinen Browser (CMS-Container ohne Chrome, wow-01 ohne Chromium, ein Chromium-Image
 * ließe sich ohne Internet nicht bauen) – WebGL zeichnen kann aber jeder Besucher-Browser. Darum:
 *   1. Hat der Bot des Tages kein Bild (KI-Weiche aus, --ohne-bild, Fehler), hängt die Startseite und /steckbriefe/
 *      theme-sw/features/portraet.js an.
 *   2. Ein geeigneter Besucher (Maus, breites Fenster, WebGL, kein Datensparmodus) holt per POST sw/v1/portraet/auftrag
 *      einen einmaligen Auftrag: zufälliger Schlüssel (nur sein Hash liegt im Transient, 150 s gültig, immer nur einer
 *      gleichzeitig, höchstens SW_PT_AUFTRAEGE pro Tag) + Aussehen und Ausrüstung aus der Spiel-DB (sw_p_model_data,
 *      dieselben Daten wie die 3D-Ansicht der Charakterseite).
 *   3. Der Browser zeichnet den Bot unsichtbar mit dem ZAM-Betrachter (/zam3d/, lokal), schneidet ein Brustbild 800×800
 *      mit durchsichtigem Hintergrund aus und schickt es an POST sw/v1/portraet.
 *   4. Der Server prüft Schlüssel (einmalig), Tag und Bot, Format (PNG, 800×800) und ob es nach einer freigestellten Figur
 *      aussieht (Ränder oben/seitlich durchsichtig, Figurenanteil plausibel), malt es neu (GD: Hintergrund, Kuwahara-
 *      Pinselstriche entlang der Formen, warme Farbgebung, Leinwand-Körnung, Vignette) und legt es als Anhang an → image_id des Bots des Tages.
 * Der Besucher lädt dabei Betrachter + Modelle (einige MB) – einmal am Tag, für genau einen Besucher.
 *   5. KI-Porträt (24.11.2026): Ist es gewünscht (Bot des Tages bei Bildquelle „ki“, einzelner Steckbrief über „mit KI-Porträt“),
 *      bleibt das GD-Gemälde nur vorläufig stehen. Ein WP-Cron-Ereignis schickt das Brustbild als Vorlage an das Bildmodell
 *      (sw_sb_portrait mit $vorlage) – so stimmt die Ausrüstung. Klappt das, ersetzt das KI-Bild das GD-Gemälde.
 * Zurücksetzen/Test: wp sw-steckbriefe portraet [--neu] [--datei=<png> [--probe=<jpg>]]
 */
defined('ABSPATH') || exit;

const SW_PT_GROESSE = 800;   // Kantenlänge Brustbild (Upload) und fertiges Gemälde
const SW_PT_AUFTRAEGE = 40;  // Aufträge pro Tag (fehlerhafte Browser sollen nicht endlos neu zeichnen)
const SW_PT_FRIST = 150;     // Sekunden, die ein Auftrag gilt (so lange bekommt kein anderer Besucher einen)

/** Heutiger Bot des Tages, wenn er noch ein Bild braucht, sonst null. */
function sw_pt_botd_offen(): ?array {
    $b = (array) get_option('sw_sb_botd', []);
    if (empty($b['guid']) || ($b['date'] ?? '') !== wp_date('Y-m-d') || (int) ($b['image_id'] ?? 0) > 0) return null;
    return $b + ['art' => 'botd'];
}

/** Steckbrief ohne Bild (Lebensgeschichte vorhanden, image_id 0) → ['guid','name','date','art'] oder null. */
function sw_pt_steckbrief_offen(int $guid): ?array {
    if ($guid <= 0 || !function_exists('sw_sb_table')) return null;
    global $wpdb;
    $r = $wpdb->get_row($wpdb->prepare('SELECT guid, name FROM ' . sw_sb_table() . ' WHERE guid = %d AND image_id = 0', $guid), ARRAY_A);
    return $r ? ['guid' => (int) $r['guid'], 'name' => (string) $r['name'], 'date' => wp_date('Y-m-d'), 'art' => 'steckbrief'] : null;
}

/** Was jetzt ein Bild braucht: der Bot des Tages (Vorrang), sonst der Steckbrief $guid. */
function sw_pt_offen(int $guid = 0): ?array {
    return sw_pt_botd_offen() ?? sw_pt_steckbrief_offen($guid);
}

/** guid des Steckbriefs, den die aktuelle Seite zeigt (/steckbriefe/?bot=<Name>), wenn er ein Bild braucht, sonst 0. */
function sw_pt_seiten_bot(): int {
    $name = isset($_GET['bot']) ? ucfirst(strtolower(sanitize_text_field(wp_unslash((string) $_GET['bot'])))) : '';
    if ($name === '' || !function_exists('sw_sb_table')) return 0;
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare('SELECT guid FROM ' . sw_sb_table() . ' WHERE name = %s AND image_id = 0', $name));
}

/** Aussehen + sichtbare Ausrüstung für den Betrachter (wie die Charakterseite) oder null. */
function sw_pt_modell(int $guid): ?array {
    if (!function_exists('sw_p_model_data') || !function_exists('sw_sb_db')) return null;
    $db = sw_sb_db();
    if (!$db) return null;
    $n = sw_sb_n();
    $c = sw_sb_rows($db, "SELECT class FROM {$n['char']}.characters WHERE guid = $guid");
    $m = $c ? sw_p_model_data($db, $guid, (int) $c[0]['class']) : null;
    mysqli_close($db);
    if (!$m) return null;
    $m['items'] = array_values(array_map(fn($i) => [(int) $i[0], (int) $i[1]], (array) ($m['items'] ?? [])));
    return $m;
}

// ---------------------------------------------------------------- Browser-Auftrag
add_action('wp_enqueue_scripts', function () {
    if (!is_front_page() && !is_page('steckbriefe')) return;
    sw_pt_skript_einbinden(is_page('steckbriefe') ? sw_pt_seiten_bot() : 0);
});

/**
 * portraet.js einbinden, wenn gerade ein Bild gebraucht wird. Auch aus dem Seiteninhalt aufrufbar (25.11.2026): Nach
 * „mit KI-Porträt“ entstehen Steckbrief-Zeile und Vormerkung erst im Shortcode – der Seitenkopf sah bei einem Bot ohne
 * bisherigen Steckbrief noch keinen offenen Auftrag, gezeichnet wurde erst beim nächsten Aufruf. Fußzeilen-Skripte lassen
 * sich bis wp_footer noch anmelden.
 */
function sw_pt_skript_einbinden(int $bot): void {
    if (!function_exists('sw_sw_asset') || wp_script_is('sw-portraet', 'enqueued')) return;
    if (!sw_pt_offen($bot)) return;
    if (sw_zaehler('pt_n_' . wp_date('Y-m-d')) >= SW_PT_AUFTRAEGE) return;
    wp_enqueue_script('sw-portraet', sw_sw_asset('portraet.js'), [], null, true);
    // nur Pfade: die Seite kann über eine andere Adresse als home_url aufgerufen werden (z. B. 172.22.2.50 im Heimnetz)
    $pfad = fn(string $u) => (string) wp_parse_url($u, PHP_URL_PATH);
    wp_localize_script('sw-portraet', 'SW_PORTRAET', [
        'rest' => $pfad(rest_url('sw/v1/')),
        'jquery' => $pfad(includes_url('js/jquery/jquery.min.js')),
        'optionen' => $pfad(home_url('/karte-app/charmodel-options.js')) . '?ver=20261124-formen',
        'viewer' => $pfad(home_url('/zam3d/viewer/viewer.min.js')),
        'zam' => $pfad(home_url('/zam3d/wrath/')),
        // Admins (und ?sw_portraet=1) zeichnen auch auf schmalen Fenstern/Touch-Geräten
        'immer' => current_user_can('manage_options') || isset($_GET['sw_portraet']),
        'bot' => $bot,   // Steckbrief dieser Seite (0 = nur der Bot des Tages)
    ]);
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/portraet/auftrag', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'sw_pt_rest_auftrag']);
    register_rest_route('sw/v1', '/portraet', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'sw_pt_rest_bild']);
});

function sw_pt_rest_auftrag(WP_REST_Request $req) {
    nocache_headers();
    $b = sw_pt_offen((int) $req->get_param('bot'));
    if (!$b) return new WP_REST_Response(null, 204);
    $k = get_transient('sw_pt_claim');   // schnelle Vorprüfung ohne Sperre, damit das Modell nicht umsonst gebaut wird
    if (is_array($k) && ($k['bis'] ?? 0) > time()) return new WP_REST_Response(null, 204); // zeichnet schon jemand
    if (sw_zaehler('pt_n_' . wp_date('Y-m-d')) >= SW_PT_AUFTRAEGE) return new WP_REST_Response(null, 204);
    $m = sw_pt_modell((int) $b['guid']);
    if (!$m) return new WP_REST_Response(null, 204);
    // SW-672: Vergabe unter Sperre – vorher konnten zwei Besucher gleichzeitig „frei“ sehen, beide zeichneten,
    // der zweite überschrieb den Auftrag des ersten; Tageszähler atomar reserviert
    if (!sw_sperre('pt_vergabe', 10)) return new WP_REST_Response(null, 204);
    try {
        $k = get_transient('sw_pt_claim');
        if (is_array($k) && ($k['bis'] ?? 0) > time()) return new WP_REST_Response(null, 204); // zeichnet schon jemand
        if (!sw_zaehler_reservieren('pt_n_' . wp_date('Y-m-d'), SW_PT_AUFTRAEGE, DAY_IN_SECONDS)) return new WP_REST_Response(null, 204);
        $schluessel = wp_generate_password(32, false);
        set_transient('sw_pt_claim', ['h' => hash('sha256', $schluessel), 'guid' => (int) $b['guid'], 'date' => $b['date'],
            'art' => $b['art'], 'bis' => time() + SW_PT_FRIST], SW_PT_FRIST);
    } finally {
        sw_sperre_frei('pt_vergabe');
    }
    return new WP_REST_Response(['auftrag' => $schluessel, 'modell' => $m, 'groesse' => SW_PT_GROESSE], 200);
}

function sw_pt_rest_bild(WP_REST_Request $req) {
    nocache_headers();
    $schluessel = (string) $req->get_param('auftrag');
    $k = get_transient('sw_pt_claim');
    if ($schluessel === '' || !is_array($k) || !hash_equals((string) $k['h'], hash('sha256', $schluessel))) {
        return new WP_Error('sw_pt_auftrag', 'Kein gültiger Auftrag.', ['status' => 403]);
    }
    delete_transient('sw_pt_claim'); // einmalig – auch wenn danach etwas schiefgeht
    $b = ($k['art'] ?? 'botd') === 'steckbrief' ? sw_pt_steckbrief_offen((int) $k['guid']) : sw_pt_botd_offen();
    if (!$b || (int) $b['guid'] !== (int) $k['guid'] || $b['date'] !== $k['date']) {
        return new WP_Error('sw_pt_vorbei', 'Der Auftrag ist überholt.', ['status' => 409]);
    }
    $daten = (string) $req->get_param('bild');
    if (strlen($daten) > 4 * 1024 * 1024 || !preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $daten, $m)) {
        return new WP_Error('sw_pt_format', 'Bild fehlt oder ist zu groß.', ['status' => 400]);
    }
    $id = sw_pt_verarbeiten((string) base64_decode($m[1], true), $b);
    if (is_wp_error($id)) {
        error_log('[portraet] ' . $id->get_error_message());
        return new WP_Error($id->get_error_code(), $id->get_error_message(), ['status' => 422]);
    }
    return new WP_REST_Response(['ok' => true], 200);
}

/** PNG-Brustbild prüfen, malen, als Anhang speichern und beim Bot des Tages eintragen → Anhang-ID. */
function sw_pt_verarbeiten(string $png, array $b) {
    $info = @getimagesizefromstring($png);
    if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] !== SW_PT_GROESSE || $info[1] !== SW_PT_GROESSE) {
        return new WP_Error('sw_pt_format', 'Erwartet wird ein PNG mit ' . SW_PT_GROESSE . '×' . SW_PT_GROESSE . ' Pixeln.');
    }
    // nur einer zugleich (zwei Uploads im selben Augenblick)
    if (!add_option('sw_pt_lauf', time(), '', false)) {
        if (time() - (int) get_option('sw_pt_lauf', 0) < 120) return new WP_Error('sw_pt_lauf', 'Es wird gerade schon ein Porträt gemalt.');
        update_option('sw_pt_lauf', time(), false);
    }
    try {
        $fig = @imagecreatefromstring($png);
        if (!$fig) return new WP_Error('sw_pt_format', 'Bild nicht lesbar.');
        $fehler = sw_pt_pruefen($fig);
        if ($fehler !== '') { imagedestroy($fig); return new WP_Error('sw_pt_pruefung', $fehler); }
        $bild = sw_pt_gemaelde($fig, (int) $b['guid'] * 7919 + (int) str_replace('-', '', (string) $b['date']));
        imagedestroy($fig);
        $id = sw_pt_speichern($bild, $b);
        if (!is_wp_error($id) && sw_pt_ki_gewuenscht($b)) sw_pt_ki_planen($png, $b, (int) $id);
        return $id;
    } finally {
        delete_option('sw_pt_lauf');
    }
}

/** Fertiges Gemälde (GD) → Mediathek, beim Bot des Tages (und, falls er noch keins hat, im Steckbrief) eintragen. */
function sw_pt_speichern($bild, array $b) {
    if (!function_exists('sw_z_gd_to_media')) { imagedestroy($bild); return new WP_Error('sw_pt', 'sw_z_gd_to_media() fehlt.'); }
    $titel = 'Porträt ' . $b['name'];
    $id = sw_z_gd_to_media($bild, $titel, 88);
    if (is_wp_error($id)) return $id;
    update_post_meta($id, '_wp_attachment_image_alt', $titel . ' (gemalt nach dem 3D-Modell)');
    update_post_meta($id, '_sw_portraet_quelle', '3d');
    $cur = (array) get_option('sw_sb_botd', []);
    if ((int) ($cur['guid'] ?? 0) === (int) $b['guid'] && ($cur['date'] ?? '') === $b['date']) {
        $cur['image_id'] = (int) $id;
        update_option('sw_sb_botd', $cur, false);
    }
    if (function_exists('sw_sb_table')) {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE ' . sw_sb_table() . ' SET image_id = %d WHERE guid = %d AND image_id = 0', (int) $id, (int) $b['guid']));
    }
    sw_pt_caches_leeren();
    return (int) $id;
}

// ---------------------------------------------------------------- KI-Porträt nach dem 3D-Brustbild
/** Soll für dieses Bild zusätzlich die KI malen? */
function sw_pt_ki_gewuenscht(array $b): bool {
    if (($b['art'] ?? 'botd') === 'botd') return !empty($b['ki']);
    return isset(((array) get_option('sw_pt_ki_wunsch', []))[(int) $b['guid']]);
}

/** Steckbrief für ein KI-Porträt vormerken: Bild zurücksetzen, damit der 3D-Betrachter neu zeichnet (Admins sofort). */
function sw_pt_ki_vormerken(int $guid): void {
    $w = (array) get_option('sw_pt_ki_wunsch', []);
    $w[$guid] = time();
    update_option('sw_pt_ki_wunsch', array_slice($w, -50, null, true), false);
    if (!function_exists('sw_sb_table')) return;
    global $wpdb;
    $alt = (int) $wpdb->get_var($wpdb->prepare('SELECT image_id FROM ' . sw_sb_table() . ' WHERE guid = %d', $guid));
    $wpdb->query($wpdb->prepare('UPDATE ' . sw_sb_table() . ' SET image_id = 0 WHERE guid = %d', $guid));
    if ($alt && in_array(get_post_meta($alt, '_sw_portraet_quelle', true), ['3d', 'ki3d'], true)) {
        $b = (array) get_option('sw_sb_botd', []);
        if ((int) ($b['image_id'] ?? 0) !== $alt) wp_delete_attachment($alt, true); // das Bild des Bots des Tages bleibt
    }
    sw_pt_caches_leeren();
}

/** Brustbild ablegen und die KI im Hintergrund beauftragen (der Besucher wartet nicht auf das Bildmodell). */
function sw_pt_ki_planen(string $png, array $b, int $gdId): void {
    $datei = sw_pt_ki_vorlage((int) $b['guid'], (string) $b['date'], true);
    if ($datei === '' || @file_put_contents($datei, $png) === false) { error_log('[portraet] KI-Vorlage nicht speicherbar'); return; }
    wp_schedule_single_event(time(), 'sw_pt_ki', [(int) $b['guid'], (string) $b['date'], (string) ($b['art'] ?? 'botd'), $gdId]);
    if (function_exists('spawn_cron')) spawn_cron();
}

/** Pfad der Vorlage (Brustbild) zwischen Upload und KI-Lauf: im Upload-Ordner, sonst im Temp-Ordner (z. B. wenn
 *  sw-portraet/ von wp-cli als root angelegt wurde und der Webserver dort nicht schreiben darf). '' = nirgends möglich. */
function sw_pt_ki_vorlage(int $guid, string $date, bool $schreiben = false): string {
    $name = 'vorlage-' . $guid . '-' . preg_replace('/\D/', '', $date) . '.png';
    foreach ([wp_upload_dir()['basedir'] . '/sw-portraet', rtrim(get_temp_dir(), '/') . '/sw-portraet'] as $dir) {
        if (!$schreiben) { if (is_readable($dir . '/' . $name)) return $dir . '/' . $name; continue; }
        if (wp_mkdir_p($dir) && is_writable($dir)) {
            if (!file_exists($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
            return $dir . '/' . $name;
        }
    }
    return '';
}

add_action('sw_pt_ki', 'sw_pt_ki_lauf', 10, 4);
function sw_pt_ki_lauf(int $guid, string $date, string $art, int $gdId) {
    $datei = sw_pt_ki_vorlage($guid, $date);
    $fig = $datei !== '' && is_readable($datei) ? @imagecreatefromstring((string) file_get_contents($datei)) : false;
    $fertig = function () use ($datei, $guid) {
        @unlink($datei);
        $w = (array) get_option('sw_pt_ki_wunsch', []);
        unset($w[$guid]);
        update_option('sw_pt_ki_wunsch', $w, false);
    };
    if (!$fig || !function_exists('sw_sb_portrait')) { $fertig(); return new WP_Error('sw_pt_ki', 'Vorlage fehlt.'); }
    // Vorlage: Figur auf ruhigem, dunklem Grund (Durchsichtiges würde das Bildmodell schwarz oder kariert sehen). Das Brustbild
    // stößt mit dem Kopf fast an den oberen Rand – die Bildmodelle übernehmen den Ausschnitt. Darum verkleinert und unten
    // angesetzt: Luft über dem Kopf, Kopf im oberen Drittel wie bei einem gemalten Porträt.
    $s = imagesx($fig);
    $v = imagecreatetruecolor($s, $s);
    imagefill($v, 0, 0, imagecolorallocate($v, 62, 56, 50));
    imagealphablending($v, true);
    $k = (int) round($s * 0.8);
    imagecopyresampled($v, $fig, intdiv($s - $k, 2), $s - $k, 0, 0, $k, $k, $s, $s);
    imagedestroy($fig);
    ob_start(); imagepng($v); $vorlage = (string) ob_get_clean(); imagedestroy($v);
    [$name, $desc] = sw_pt_ki_beschreibung($guid);
    $id = sw_sb_portrait($desc, 'Porträt ' . $name, $vorlage);
    $fertig();
    if (is_wp_error($id)) { error_log('[portraet] KI-Porträt ' . $name . ': ' . $id->get_error_message()); return $id; }
    update_post_meta($id, '_sw_portraet_quelle', 'ki3d');
    update_post_meta($id, '_wp_attachment_image_alt', 'Porträt ' . $name . ' (KI-Bild nach dem 3D-Modell)');
    // GD-Gemälde ersetzen – nur dort, wo es noch steht (inzwischen Neues bleibt unangetastet)
    $cur = (array) get_option('sw_sb_botd', []);
    if ((int) ($cur['guid'] ?? 0) === $guid && (int) ($cur['image_id'] ?? 0) === $gdId) {
        $cur['image_id'] = (int) $id;
        update_option('sw_sb_botd', $cur, false);
    }
    if (function_exists('sw_sb_table')) {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE ' . sw_sb_table() . ' SET image_id = %d WHERE guid = %d AND image_id IN (0, %d)', (int) $id, $guid, $gdId));
    }
    if ($gdId && get_post_meta($gdId, '_sw_portraet_quelle', true) === '3d') wp_delete_attachment($gdId, true);
    sw_pt_caches_leeren();
    return (int) $id;
}

/**
 * [Name, englische Anweisung für Bildausschnitt, Haltung und Umgebung]. Die Ausrüstung zeigt die Vorlage; hier nur, was die
 * Vorlage nicht weiß: wie ein gemaltes Porträt aufgebaut ist, eine zur Klasse passende Haltung und die Gegend, in der der
 * Bot gerade unterwegs ist.
 */
function sw_pt_ki_beschreibung(int $guid): array {
    $voelker = [1 => 'human', 2 => 'orc', 3 => 'dwarf', 4 => 'night elf', 5 => 'undead (Forsaken)', 6 => 'tauren', 7 => 'gnome', 8 => 'troll',
        10 => 'blood elf', 11 => 'draenei'];
    $klassen = [1 => 'warrior', 2 => 'paladin', 3 => 'hunter', 4 => 'rogue', 5 => 'priest', 6 => 'death knight', 7 => 'shaman', 8 => 'mage',
        9 => 'warlock', 11 => 'druid'];
    $haltung = [
        1 => 'gripping the weapon from the render, battle-ready and fearless',
        2 => 'standing tall and steadfast, a faint warm holy glow around them',
        3 => 'holding the bow or gun from the render ready at their side, alert and watchful',
        4 => 'a sly, watchful look, half in shadow, ready to strike',
        5 => 'calm and serene, a soft holy light glowing in one hand',
        6 => 'grim and menacing, eyes glowing cold blue, frost in the air',
        7 => 'a crackle of elemental lightning around one hand',
        8 => 'a small arcane spell glowing above one open hand',
        9 => 'sinister, a wisp of green fel fire curling in one hand',
        11 => 'calm and attuned to nature, a few leaves drifting around them',
    ];
    $name = '';
    $desc = '';
    if (function_exists('sw_sb_db') && function_exists('sw_sb_n') && ($db = sw_sb_db())) {
        $n = sw_sb_n();
        $c = sw_sb_rows($db, "SELECT name, race, class, gender, zone FROM {$n['char']}.characters WHERE guid = " . (int) $guid);
        mysqli_close($db);
        if ($c) {
            $c = $c[0];
            $name = (string) $c['name'];
            $er = (int) $c['gender'] === 1;
            $wer = 'a ' . ($er ? 'female' : 'male') . ' ' . ($voelker[(int) $c['race']] ?? 'adventurer') . ' ' . ($klassen[(int) $c['class']] ?? 'adventurer');
            $gegend = function_exists('sw_p_area') ? trim((string) sw_p_area((int) $c['zone'])) : '';
            $desc = 'Composition: a classic painted fantasy character portrait of ' . $wer . ', waist-up, three-quarter view, the head in the '
                . 'upper third with some space above it, looking confidently towards the viewer. Pose: '
                . ($haltung[(int) $c['class']] ?? 'proud and confident') . '. Setting: '
                . ($gegend !== '' ? 'the region "' . $gegend . '" of Azeroth, painted as its typical landscape' : 'a fitting landscape of Azeroth')
                . ', soft depth of field, dramatic rim light separating the figure from the background.';
            if ($er) $desc = str_replace('their', 'her', $desc);
            else $desc = str_replace('their', 'his', $desc);
            $desc = str_replace('around them', $er ? 'around her' : 'around him', $desc);
        }
    }
    return [$name ?: 'Bot', $desc];
}

function sw_pt_caches_leeren(): void {
    delete_transient('sw_sb_botd_view');
    // zwischengespeicherter Startseiten-Kasten (features/_widgets.php: sw_wg_<id>_<v|p><a|g>)
    foreach (['va', 'vg', 'pa', 'pg'] as $s) delete_transient('sw_wg_botd_' . $s);
}

/** Sieht das Bild nach einer freigestellten Figur aus? '' = ja, sonst der Grund. */
function sw_pt_pruefen($img): string {
    $w = imagesx($img);
    $h = imagesy($img);
    $a = fn($x, $y) => (imagecolorat($img, $x, $y) >> 24) & 127; // 127 = durchsichtig
    $rand = 0; $randN = 0;
    for ($x = 0; $x < $w; $x += 4) { $randN++; if ($a($x, 0) >= 120) $rand++; }
    for ($y = 0; $y < (int) ($h * 0.35); $y += 4) {
        foreach ([0, $w - 1] as $x) { $randN++; if ($a($x, $y) >= 120) $rand++; }
    }
    if ($rand < $randN * 0.85) return 'Hintergrund nicht freigestellt.';
    $voll = 0; $n = 0;
    for ($y = 0; $y < $h; $y += 4) for ($x = 0; $x < $w; $x += 4) { $n++; if ($a($x, $y) <= 10) $voll++; }
    $f = $voll / max(1, $n);
    if ($f < 0.08 || $f > 0.85) return sprintf('Figurenanteil unplausibel (%.0f %%).', $f * 100);
    return '';
}

// ---------------------------------------------------------------- Gemälde (GD)
/**
 * Freigestellte Figur (PNG mit Alpha) → warmes Ölgemälde SW_PT_GROESSE². $seed macht Hintergrund und Körnung
 * reproduzierbar (gleicher Bot, gleicher Tag → gleiches Bild).
 */
function sw_pt_gemaelde($fig, int $seed) {
    $s = SW_PT_GROESSE;
    mt_srand($seed);
    $bild = sw_pt_hintergrund($s);
    if (imagesx($fig) !== $s) {
        $f2 = imagescale($fig, $s, $s, IMG_BICUBIC);
        if ($f2) $fig = $f2;
    }
    // weiche, dunkle Kontur hinter der Figur, damit sie sich vom Grund löst
    $schatten = sw_pt_schatten($fig, $s);
    imagealphablending($bild, true);
    imagecopy($bild, $schatten, 0, 0, 0, 0, $s, $s);
    imagedestroy($schatten);
    imagecopy($bild, $fig, 0, 0, 0, 0, $s, $s);

    // Pinselstriche (20.11.2026, User: „fehlt der Filter, damit es wie ein Gemälde aussieht“ – der Kuwahara allein ließ
    // das 3D-Modell durchscheinen): Untermalung, dann Lagen großer → kleiner Striche entlang der Formen, Farbrelief
    $gemalt = sw_pt_striche($bild);
    imagedestroy($bild);
    $bild = $gemalt;

    // warme, leicht entsättigte Farbgebung (alter Firnis)
    $warm = imagecreatetruecolor($s, $s);
    imagecopy($warm, $bild, 0, 0, 0, 0, $s, $s);
    imagefilter($warm, IMG_FILTER_GRAYSCALE);
    imagefilter($warm, IMG_FILTER_COLORIZE, 70, 38, 0);
    imagecopymerge($bild, $warm, 0, 0, 0, 0, $s, $s, 20);
    imagedestroy($warm);

    // Leinwand: Körnung + feine Webstruktur (geprägt), schwach überlagert
    $lw = sw_pt_leinwand($s);
    imagecopymerge($bild, $lw, 0, 0, 0, 0, $s, $s, 11);
    imagedestroy($lw);

    // Vignette
    $v = sw_pt_vignette($s);
    imagealphablending($bild, true);
    imagecopy($bild, $v, 0, 0, 0, 0, $s, $s);
    imagedestroy($v);
    mt_srand();
    return $bild;
}

/** Pinselstriche über $ref malen: Unterbild grob, dann Lagen großer → kleiner Striche entlang der Formen. */
function sw_pt_striche($ref) {
    $s = imagesx($ref);
    // Farbvorlage: leicht geglättet (Kuwahara auf halber Größe), damit die Striche Farbflächen statt Rauschen treffen
    $vor = sw_pt_kuwahara($ref, 2);
    // Richtungsfeld aus der Helligkeit (Sobel auf 1/4, weich), Striche quer zum Gefälle = entlang der Kanten
    $n = intdiv($s, 4);
    $kl = imagescale($vor, $n, $n, IMG_BICUBIC);
    imagefilter($kl, IMG_FILTER_GAUSSIAN_BLUR);
    imagefilter($kl, IMG_FILTER_GAUSSIAN_BLUR);
    $L = [];
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) { $c = imagecolorat($kl, $x, $y); $L[$y * $n + $x] = ((($c >> 16) & 255) * 77 + (($c >> 8) & 255) * 150 + ($c & 255) * 29) >> 8; }
    imagedestroy($kl);
    $lum = fn($x, $y) => $L[max(0, min($n - 1, $y)) * $n + max(0, min($n - 1, $x))];
    $winkel = function (int $px, int $py) use ($lum, $s, $n) {
        $x = intdiv($px * $n, $s); $y = intdiv($py * $n, $s);
        $gx = $lum($x + 1, $y - 1) + 2 * $lum($x + 1, $y) + $lum($x + 1, $y + 1) - $lum($x - 1, $y - 1) - 2 * $lum($x - 1, $y) - $lum($x - 1, $y + 1);
        $gy = $lum($x - 1, $y + 1) + 2 * $lum($x, $y + 1) + $lum($x + 1, $y + 1) - $lum($x - 1, $y - 1) - 2 * $lum($x, $y - 1) - $lum($x + 1, $y - 1);
        $m = sqrt($gx * $gx + $gy * $gy);
        return [$m < 6 ? 0.75 + (mt_rand(-30, 30) / 100) : atan2($gy, $gx) + M_PI / 2, $m];
    };
    // Untermalung: grob verwischt (füllt Lücken zwischen den Strichen)
    $u = imagescale($vor, intdiv($s, 10), intdiv($s, 10), IMG_BICUBIC);
    $bild = imagescale($u, $s, $s, IMG_BICUBIC);
    imagedestroy($u);
    imagealphablending($bild, true);
    // Lagen: [Pinselbreite, Rasterabstand, Länge in Breiten, Deckkraft 0–127 (0 = deckend), nur wo es noch abweicht]
    $lagen = [[16, 11, 2.6, 24, 0], [9, 6, 2.6, 22, 0], [5, 3, 2.3, 16, 12], [3, 2, 2.0, 12, 9]];
    foreach ($lagen as [$br, $raster, $lang, $alpha, $nurAb]) {
        $punkte = [];
        for ($y = (int) ($raster / 2); $y < $s; $y += $raster) for ($x = (int) ($raster / 2); $x < $s; $x += $raster) {
            $px = min($s - 1, max(0, $x + mt_rand(-$raster, $raster) / 2)); $py = min($s - 1, max(0, $y + mt_rand(-$raster, $raster) / 2));
            $c = imagecolorat($vor, (int) $px, (int) $py);
            if ($nurAb) {
                $d = imagecolorat($bild, (int) $px, (int) $py);
                $diff = abs((($c >> 16) & 255) - (($d >> 16) & 255)) + abs((($c >> 8) & 255) - (($d >> 8) & 255)) + abs(($c & 255) - ($d & 255));
                if ($diff < $nurAb * 3) continue;
            }
            $punkte[] = [(int) $px, (int) $py, $c];
        }
        shuffle($punkte);
        imagesetthickness($bild, $br);
        foreach ($punkte as [$px, $py, $c]) {
            [$w, $m] = $winkel($px, $py);
            $j = mt_rand(-7, 7);
            $r = max(0, min(255, (($c >> 16) & 255) + $j)); $g = max(0, min(255, (($c >> 8) & 255) + $j)); $b = max(0, min(255, ($c & 255) + $j));
            $farbe = imagecolorallocatealpha($bild, $r, $g, $b, $alpha);
            $l = $br * $lang * (0.7 + mt_rand(0, 60) / 100) * ($m > 40 ? 0.8 : 1.0) / 2;
            $dx = cos($w) * $l; $dy = sin($w) * $l;
            imageline($bild, (int) ($px - $dx), (int) ($py - $dy), (int) ($px + $dx), (int) ($py + $dy), $farbe);
            imagefilledellipse($bild, (int) ($px + $dx), (int) ($py + $dy), $br, $br, $farbe);
        }
        imagesetthickness($bild, 1);
    }
    // ein Hauch der Vorlage über die Striche: Augen, Mund, Schnallen bleiben erkennbar
    imagecopymerge($bild, $vor, 0, 0, 0, 0, $s, $s, 16);
    imagedestroy($vor);
    imagefilter($bild, IMG_FILTER_CONTRAST, -12);
    // Farbrelief: Helligkeit der Striche leicht geprägt (pastoser Auftrag)
    $rel = imagecreatetruecolor($s, $s);
    imagecopy($rel, $bild, 0, 0, 0, 0, $s, $s);
    imagefilter($rel, IMG_FILTER_GRAYSCALE);
    imagefilter($rel, IMG_FILTER_EMBOSS);
    imagecopymerge($bild, $rel, 0, 0, 0, 0, $s, $s, 8);
    imagedestroy($rel);
    return $bild;
}

/** Dunkler, warmer Malgrund mit wolkigen Flecken und hellerem Licht hinter dem Kopf. */
function sw_pt_hintergrund(int $s) {
    $mk = function (int $n, int $amp) {
        $g = imagecreatetruecolor($n, $n);
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            $dx = ($x + 0.5) / $n - 0.5; $dy = ($y + 0.5) / $n - 0.33;
            $d = min(1.0, sqrt($dx * $dx * 1.3 + $dy * $dy) / 0.75);
            $t = 1 - $d * $d * (3 - 2 * $d);                       // 1 Mitte → 0 Rand
            $j = mt_rand(-$amp, $amp);
            $r = (int) (24 + 78 * $t + $j); $gg = (int) (17 + 54 * $t + $j * 0.8); $b = (int) (11 + 30 * $t + $j * 0.5);
            imagesetpixel($g, $x, $y, (max(0, min(255, $r)) << 16) | (max(0, min(255, $gg)) << 8) | max(0, min(255, $b)));
        }
        return $g;
    };
    $grob = $mk(7, 10);
    $bild = imagescale($grob, $s, $s, IMG_BICUBIC);
    imagedestroy($grob);
    $fein = $mk(28, 16);
    $f = imagescale($fein, $s, $s, IMG_BICUBIC);
    imagedestroy($fein);
    imagecopymerge($bild, $f, 0, 0, 0, 0, $s, $s, 35);
    imagedestroy($f);
    for ($i = 0; $i < 3; $i++) imagefilter($bild, IMG_FILTER_GAUSSIAN_BLUR);
    return $bild;
}

/** Weicher Schatten der Figur (dunkelbraun, halbdurchsichtig, breit verwischt) – löst sie vom Grund, ohne Kontur. */
function sw_pt_schatten($fig, int $s) {
    $n = 120;
    $m = imagescale($fig, $n, $n, IMG_BILINEAR_FIXED);
    $d = [];
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) $d[$y * $n + $x] = (127 - ((imagecolorat($m, $x, $y) >> 24) & 127)) / 127;
    imagedestroy($m);
    // zweimal Kastenunschärfe (Radius 3 ≈ 20 px bei voller Größe), getrennt nach Zeilen und Spalten
    for ($pass = 0; $pass < 2; $pass++) {
        foreach ([[1, $n], [$n, 1]] as [$st, $quer]) {
            $neu = $d;
            for ($a = 0; $a < $n; $a++) for ($b = 0; $b < $n; $b++) {
                $sum = 0; $c = 0;
                for ($k = max(0, $b - 3); $k <= min($n - 1, $b + 3); $k++) { $sum += $d[$a * $quer + $k * $st]; $c++; }
                $neu[$a * $quer + $b * $st] = $sum / $c;
            }
            $d = $neu;
        }
    }
    $sch = imagecreatetruecolor($n, $n);
    imagealphablending($sch, false);
    imagesavealpha($sch, true);
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
        $alpha = (int) round(127 - 127 * min(1.0, $d[$y * $n + $x] * 0.6));
        imagesetpixel($sch, $x, $y, ($alpha << 24) | 0x0d0805);
    }
    $out = imagescale($sch, $s, $s, IMG_BICUBIC);
    imagedestroy($sch);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    return $out;
}

/** Kuwahara-Filter (Ölfarben-Look): je Pixel der Mittelwert des ruhigsten der vier Quadranten (Radius $r). */
function sw_pt_kuwahara($img, int $r) {
    $w = imagesx($img);
    $h = imagesy($img);
    $W = $w + 1;
    $n = $W * ($h + 1);
    $sr = array_fill(0, $n, 0); $sg = $sr; $sb = $sr; $sl = $sr; $sq = $sr;
    for ($y = 0; $y < $h; $y++) {
        $ar = $ag = $ab = $al = $aq = 0;
        $o = ($y + 1) * $W + 1;
        $p = $y * $W + 1;
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $cr = ($c >> 16) & 255; $cg = ($c >> 8) & 255; $cb = $c & 255;
            $l = ($cr * 77 + $cg * 150 + $cb * 29) >> 8;
            $ar += $cr; $ag += $cg; $ab += $cb; $al += $l; $aq += $l * $l;
            $i = $o + $x; $j = $p + $x;
            $sr[$i] = $sr[$j] + $ar; $sg[$i] = $sg[$j] + $ag; $sb[$i] = $sb[$j] + $ab; $sl[$i] = $sl[$j] + $al; $sq[$i] = $sq[$j] + $aq;
        }
    }
    $out = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y++) {
        $ya = [max(0, $y - $r), $y, max(0, $y - $r), $y];
        $yb = [$y, min($h - 1, $y + $r), $y, min($h - 1, $y + $r)];
        for ($x = 0; $x < $w; $x++) {
            $xa = [max(0, $x - $r), max(0, $x - $r), $x, $x];
            $xb = [$x, $x, min($w - 1, $x + $r), min($w - 1, $x + $r)];
            $bestV = PHP_INT_MAX; $bi = 0; $bn = 1; $b0 = $b1 = $b2 = $b3 = 0;
            for ($q = 0; $q < 4; $q++) {
                $i1 = ($yb[$q] + 1) * $W + $xb[$q] + 1; $i2 = $ya[$q] * $W + $xb[$q] + 1;
                $i3 = ($yb[$q] + 1) * $W + $xa[$q];     $i4 = $ya[$q] * $W + $xa[$q];
                $cnt = ($yb[$q] - $ya[$q] + 1) * ($xb[$q] - $xa[$q] + 1);
                $L = $sl[$i1] - $sl[$i2] - $sl[$i3] + $sl[$i4];
                $Q = $sq[$i1] - $sq[$i2] - $sq[$i3] + $sq[$i4];
                $v = $Q * $cnt - $L * $L; // Varianz · cnt² (Vergleich reicht)
                $v = $v / ($cnt * $cnt);
                if ($v < $bestV) { $bestV = $v; $bn = $cnt; $b0 = $i1; $b1 = $i2; $b2 = $i3; $b3 = $i4; }
            }
            $cr = intdiv($sr[$b0] - $sr[$b1] - $sr[$b2] + $sr[$b3], $bn);
            $cg = intdiv($sg[$b0] - $sg[$b1] - $sg[$b2] + $sg[$b3], $bn);
            $cb = intdiv($sb[$b0] - $sb[$b1] - $sb[$b2] + $sb[$b3], $bn);
            imagesetpixel($out, $x, $y, ($cr << 16) | ($cg << 8) | $cb);
        }
    }
    return $out;
}

/** Leinwand: graue Körnung + feine Diagonal-Webstruktur, geprägt (um 127 grau). */
function sw_pt_leinwand(int $s) {
    $n = (int) ($s / 2);
    $g = imagecreatetruecolor($n, $n);
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
        $v = 128 + mt_rand(-38, 38) + (int) (14 * sin(($x + $y) * 1.9)) + (int) (10 * sin(($x - $y) * 2.3));
        $v = max(0, min(255, $v));
        imagesetpixel($g, $x, $y, ($v << 16) | ($v << 8) | $v);
    }
    imagefilter($g, IMG_FILTER_EMBOSS);
    $out = imagescale($g, $s, $s, IMG_BILINEAR_FIXED);
    imagedestroy($g);
    return $out;
}

/** Vignette: zum Rand hin dunkler (schwarz-braun mit Alpha). */
function sw_pt_vignette(int $s) {
    $n = 64;
    $v = imagecreatetruecolor($n, $n);
    imagealphablending($v, false);
    imagesavealpha($v, true);
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
        $dx = ($x + 0.5) / $n - 0.5; $dy = ($y + 0.5) / $n - 0.42;
        $d = sqrt($dx * $dx + $dy * $dy) / 0.62;
        $k = max(0.0, min(1.0, ($d - 0.45) / 0.6));
        $deck = $k * $k * 0.85; // 0 … 0.85
        imagesetpixel($v, $x, $y, ((int) round(127 * (1 - $deck)) << 24) | 0x0c0703);
    }
    $out = imagescale($v, $s, $s, IMG_BICUBIC);
    imagedestroy($v);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    return $out;
}
