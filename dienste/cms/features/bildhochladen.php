<?php
/*
 * Funktion „bildhochladen“: Angemeldete laden eigene Bilder ins Bildarchiv – in der Galerie (/bildarchiv/) oder direkt unter einem
 * Artikel der Wissensdatenbank (Gegner, Gebiet, Instanz, Gegenstand, Volk, Klasse).
 *
 * Ablauf je Bild (REST POST sw/v1/bildarchiv/hochladen, Feld „bild“ ODER „url“ (Bild- oder Seitenadresse, der Server lädt selbst:
 * wp_safe_remote_get, keine internen Adressen, ≤ 15 MB, bei einer Webseite das og:image), optional „kontext“ = n:<id> | g:<id> | m:<id> | i:<id> | a:<slug>):
 *   1. Prüfen: Format jpg/png/webp, ≤ 15 MB, ≥ 300 px, Tageslimit, nicht schon im Archiv: genau gleich (MD5, _sw_ba_md5) oder
 *      dasselbe Bild in anderer Größe/Qualität (Bild-Fingerabdruck dHash, _sw_ba_phash, Abstand ≤ SW_BH_AEHNLICH Bits von 64).
 *   2. Bildmodell (OpenRouter, CMS_ARCHIV_VISION_MODEL, Vorgabe google/gemini-3.8-flash) sieht eine 1024-px-Fassung und liefert JSON:
 *      passt (Warcraft-Bezug, nichts Anstößiges), kontext_passt (zeigt es das Thema des Artikels?), Titel und Schlagworte.
 *   3. Verworfen → Meldung mit Grund, nichts wird gespeichert. Angenommen → Mediathek, quelle „upload“ (Herkunft „Eingesandt“),
 *      Schlagworte gegen Archiv und Wissensdatenbank geprüft, Thema des Artikels als Schlagwort dazu.
 * Ruhmespunkte (sw-ruhm.php/myCred): SW_BH_RUHM je aufgenommenem Bild (ref sw_bild, ref_id = Anhang), Bonus fürs erste Bild zu einem
 * Artikel-Thema, Tagesgrenze; wird das Bild gelöscht, gehen die Punkte wieder ab (ref sw_bild_entfernt) – kein Hochladen-Löschen-Kreislauf.
 * Zeitungen nehmen eingesandte Bilder nie von selbst (sw_ba_suchen). Löschen: Admins (eingesandt + Konzeptkunst) und wer es eingesandt hat.
 * Meta _sw_ba: quelle upload, beschreibung (Titel), zeigt (Satz des Modells), von (WP-Benutzer-ID, nie öffentlich), erstellt.
 */
defined('ABSPATH') || exit;

const SW_BH_MAX_MB = 15;
const SW_BH_AEHNLICH = 5;          // dHash-Abstand bis zu dem zwei Bilder als dasselbe gelten (gemessen am Archiv 19.11.: Abstand ≤ 5 = dasselbe Bild,
                                    // auch neu kodiert/leicht beschnitten; einzige Ausnahme hatte ein ganz anderes Seitenverhältnis → SW_BH_SEITEN)
const SW_BH_SEITEN = 0.12;         // Seitenverhältnisse dürfen höchstens 12 % abweichen
const SW_BH_RUHM = ['bild' => 10, 'erstes' => 10, 'tag' => 50];   // Ruhm je Bild, Bonus fürs erste Bild zu einem Artikel, höchstens am Tag
const SW_BH_PRO_TAG = 20;          // je Spieler und Tag (Admins frei)
const SW_BH_GESAMT_TAG = 300;      // alle zusammen, Kostenbremse
const SW_BH_BILDARTEN = ['Konzeptkunst', 'Skizze', 'Illustration', 'Gemälde', 'Screenshot', 'Fan-Kunst', 'Pergament', 'Karte', 'Modell', 'Packungsbild', 'Kinderbuch', 'Cosplay', 'Basteln'];
const SW_BH_ERWEITERUNG = ['Classic', 'The Burning Crusade', 'Wrath of the Lich King', 'Cataclysm', 'Mists of Pandaria', 'Warlords of Draenor', 'Legion'];
const SW_BH_ALLGEMEIN = ['hammer', 'schwert', 'axt', 'streitaxt', 'stab', 'schild', 'kugel', 'kugeln', 'buch', 'bogen', 'dolch', 'speer', 'helm', 'ring', 'kette', 'trank', 'fackel', 'laterne', 'kiste', 'flagge', 'banner', 'krone', 'umhang', 'rüstung', 'waffe', 'gewehr', 'zauberstab', 'kristall'];
const SW_BH_KLASSEN = ['Krieger', 'Paladin', 'Jäger', 'Schurke', 'Priester', 'Schamane', 'Magier', 'Hexenmeister', 'Druide', 'Todesritter', 'Mönch'];

add_action('wp_enqueue_scripts', function () {
    if (!is_user_logged_in() || !sw_sw_on('bildarchiv') || !sw_sw_on('bildhochladen')) return;
    if (is_page('bildarchiv') || (function_exists('sw_wdb_page_slug') && is_page(sw_wdb_page_slug()))) {
        wp_enqueue_style('sw-bildhochladen', sw_sw_asset('bildhochladen.css'), [], null);
        wp_enqueue_script('sw-bildhochladen', sw_sw_asset('bildhochladen.js'), [], null, ['strategy' => 'defer', 'in_footer' => true]);
    }
});

/** Hochlade-Feld (leer für Gäste). $kontext wie oben, '' = Galerie. */
function sw_bh_feld(string $kontext = '', string $thema = ''): string {
    if (!is_user_logged_in() || !sw_sw_on('bildhochladen')) return '';
    $admin = current_user_can('manage_options');
    $eigene = [];
    if (!$admin && $kontext === '') {   // in der Galerie: eigene Einsendungen dürfen gelöscht werden
        global $wpdb;
        foreach ($wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_von' AND meta_value = %s", (string) get_current_user_id())) as $id) $eigene[] = (int) $id;
    }
    $text = $kontext === '' ? 'Eigene Bilder beitragen: Konzeptkunst, Screenshots, Zeichnungen aus der Welt von Warcraft.'
        : 'Hast du ein Bild zu „' . $thema . '“? Lade es hoch – es wird erkannt und verschlagwortet.';
    return '<div class="ba-hoch" data-rest="' . esc_url(rest_url('sw/v1/bildarchiv/')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"'
        . ' data-kontext="' . esc_attr($kontext) . '" data-galerie="' . esc_url(home_url('/bildarchiv/')) . '"'
        . ' data-loeschen="' . esc_attr($admin ? 'alle' : implode(',', $eigene)) . '">'
        . '<label class="ba-hoch-feld"><input type="file" accept="image/jpeg,image/png,image/webp" multiple>'
        . '<span class="ba-hoch-knopf">Bild hochladen</span><span class="ba-hoch-text">' . esc_html($text)
        . ' Unpassendes wird automatisch verworfen. JPG, PNG oder WebP bis ' . SW_BH_MAX_MB . ' MB – oder hierher ziehen.'
        . (function_exists('sw_ruhm_give') ? ' Für jedes aufgenommene Bild gibt es <strong>' . SW_BH_RUHM['bild'] . ' Ruhm</strong>'
            . ($kontext !== '' ? ', fürs erste Bild zu einem Thema ' . (SW_BH_RUHM['bild'] + SW_BH_RUHM['erstes']) : '') . '.' : '') . '</span></label>'
        . '<form class="ba-hoch-link"><label><span class="screen-reader-text">Bild-Link</span><input type="url" inputmode="url" placeholder="… oder Link zu einem Bild einfügen: https://…" autocomplete="off"></label>'
        . '<button type="submit" class="ba-hoch-laden">Laden</button></form>'
        . '<ul class="ba-hoch-liste" aria-live="polite"></ul></div>';
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/bildarchiv/hochladen', ['methods' => 'POST', 'permission_callback' => fn() => is_user_logged_in(), 'callback' => 'sw_bh_rest_hochladen']);
    register_rest_route('sw/v1', '/bildarchiv/loeschen', ['methods' => 'POST', 'permission_callback' => fn() => is_user_logged_in(), 'callback' => 'sw_bh_rest_loeschen']);
});

function sw_bh_nein(string $grund, array $mehr = []): WP_REST_Response {
    return new WP_REST_Response(['ok' => false, 'grund' => $grund] + $mehr, 200);
}

/** Thema eines Artikels: ['tag' => Schlagwort, 'titel', 'beschreibung' für das Bildmodell] oder null. */
function sw_bh_kontext(string $k): ?array {
    if (!preg_match('/^([ngmia]):([a-z0-9-]+)$/', $k, $m)) return null;
    [, $typ, $id] = $m;
    if ($typ === 'a') {
        foreach (SW_BA_G_ARTIKEL as $t => [$slug, $name]) {
            if ($slug === $id) return ['tag' => $t, 'titel' => $name, 'was' => (str_starts_with($t, 'volk:') ? 'das Volk der ' : 'die Klasse ') . $name . ' (World of Warcraft)'];
        }
        return null;
    }
    if (!ctype_digit($id) || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return null;
    $n = sw_lm_db_names();
    $tab = $typ === 'i' ? 'sw_wdb_seite' : 'sw_wdb_web';
    $r = sw_lm_rows($db, "SELECT titel FROM {$n['world']}.$tab WHERE typ = '$typ' AND id = " . (int) $id . " LIMIT 1");
    if (!$r) return null;
    $titel = (string) $r[0]['titel'];
    return match ($typ) {
        'n' => ['tag' => 'kreatur:' . (int) $id, 'titel' => $titel, 'was' => 'die Kreatur bzw. Figur „' . $titel . '“ (oder ihre Art)'],
        'g' => ['tag' => (isset(SW_BA_STAEDTE[$titel]) ? 'stadt:' : 'ort:') . $titel, 'titel' => $titel, 'was' => 'das Gebiet „' . $titel . '“ (Landschaft, Orte, Bauwerke oder Bewohner dort)'],
        'm' => ['tag' => 'ort:' . $titel, 'titel' => $titel, 'was' => 'die Instanz bzw. den Schlachtzug „' . $titel . '“ (Räume, Bosse, Bewohner)'],
        'i' => ['tag' => 'gegenstand:' . $titel, 'titel' => $titel, 'was' => 'den Gegenstand „' . $titel . '“'],
    };
}

/** Tageszähler: [heute für diesen Benutzer, heute gesamt]; $plus zählt hoch. */
function sw_bh_zaehler(bool $plus = false): array {
    $tag = wp_date('Y-m-d');
    $g = (array) get_option('sw_bh_tag', []);
    if (($g['d'] ?? '') !== $tag) $g = ['d' => $tag, 'n' => 0];
    $uid = get_current_user_id();
    $u = (array) get_user_meta($uid, '_sw_bh_tag', true);
    if (($u['d'] ?? '') !== $tag) $u = ['d' => $tag, 'n' => 0];
    if ($plus) {
        $g['n']++; $u['n']++;
        update_option('sw_bh_tag', $g, false);
        update_user_meta($uid, '_sw_bh_tag', $u);
    }
    return [(int) $u['n'], (int) $g['n']];
}

function sw_bh_rest_hochladen(WP_REST_Request $req) {
    require_once ABSPATH . 'wp-admin/includes/file.php';    // wp_tempnam, media_handle_sideload: im REST-Aufruf nicht geladen
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    if (!sw_sw_on('bildarchiv') || !sw_sw_on('bildhochladen')) return sw_bh_nein('Das Bildarchiv nimmt gerade keine Bilder an.');
    $f = $req->get_file_params()['bild'] ?? null;
    $url = trim((string) $req->get_param('url'));
    if (!$f && $url !== '') {   // Link: der Server lädt das Bild selbst
        $admin = current_user_can('manage_options');
        [$ich] = sw_bh_zaehler();
        if (!$admin && $ich >= SW_BH_PRO_TAG) return sw_bh_nein('Für heute hast du genug Bilder eingesandt (' . SW_BH_PRO_TAG . '). Morgen geht es weiter.');
        $g = sw_bh_laden($url);
        if (is_wp_error($g)) return sw_bh_nein($g->get_error_message());
        try {
            return sw_bh_verarbeiten($req, ['tmp_name' => $g['pfad'], 'size' => (int) filesize($g['pfad']), 'hinweis' => $g['hinweis']], $g['url']);
        } finally {
            if (is_file($g['pfad'])) @unlink($g['pfad']);   // verworfen: Datei weg (angenommen hat sie media_handle_sideload schon verschoben)
        }
    }
    if (!$f || !empty($f['error']) || !(is_uploaded_file((string) $f['tmp_name']) || (defined('WP_CLI') && WP_CLI && is_file((string) $f['tmp_name'])))) return sw_bh_nein('Die Datei kam nicht an. Bitte noch einmal versuchen.');
    return sw_bh_verarbeiten($req, $f + ['hinweis' => 'Dateiname: ' . sanitize_file_name((string) ($f['name'] ?? ''))], '');
}

/**
 * Bild von einer Adresse laden. Webseiten (ArtStation, Wowhead, Foren …) liefern meist HTML: dann das og:image/twitter:image der Seite.
 * wp_safe_remote_get lehnt interne Adressen (LAN, localhost, andere Ports) ab. Ergebnis: ['pfad' => Zwischendatei, 'url' => Bildadresse] oder WP_Error.
 */
function sw_bh_laden(string $url, int $tiefe = 0) {
    if (!preg_match('~^https?://~i', $url) || !wp_http_validate_url($url)) return new WP_Error('sw_bh', 'Das ist keine gültige Internetadresse (https://…).');
    $tmp = wp_tempnam('sw-bh-url');
    $r = wp_safe_remote_get($url, ['timeout' => 25, 'redirection' => 4, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => SW_BH_MAX_MB * 1048576 + 1,
        'user-agent' => 'Mozilla/5.0 (compatible; Silberwacht-Bildarchiv/1.0)', 'headers' => ['Accept' => 'image/webp,image/png,image/jpeg,text/html;q=0.8,*/*;q=0.5']]);
    if (is_wp_error($r)) { @unlink($tmp); return new WP_Error('sw_bh', 'Die Adresse ließ sich nicht laden. Ist sie öffentlich erreichbar?'); }
    $code = (int) wp_remote_retrieve_response_code($r);
    if ($code === 401 || $code === 403) {   // Hotlink-Schutz (z. B. Fandom/Wowpedia): nicht umgehen, sondern zum Herunterladen raten
        @unlink($tmp);
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        return new WP_Error('sw_bh', ($host !== '' ? $host . ' lässt' : 'Die Seite lässt') . ' keine Abrufe durch andere Server zu. '
            . 'Speichere das Bild (Rechtsklick → „Bild speichern unter …“) und lade die Datei hoch.');
    }
    if ($code !== 200) { @unlink($tmp); return new WP_Error('sw_bh', 'Die Seite antwortet mit Fehler ' . $code . '. Ist der Link richtig?'); }
    if (filesize($tmp) > SW_BH_MAX_MB * 1048576) { @unlink($tmp); return new WP_Error('sw_bh', 'Das Bild ist größer als ' . SW_BH_MAX_MB . ' MB.'); }
    $typ = strtolower((string) wp_remote_retrieve_header($r, 'content-type'));
    $anfang = (string) file_get_contents($tmp, false, null, 0, 600000);
    if (str_contains($typ, 'html') || preg_match('/^\s*</', $anfang)) {
        @unlink($tmp);
        if ($tiefe > 0) return new WP_Error('sw_bh', 'Unter dem Link liegt kein Bild.');
        $bild = '';
        foreach (['og:image:secure_url', 'og:image', 'twitter:image', 'twitter:image:src'] as $p) {
            if (preg_match('~<meta[^>]+(?:property|name)=["\']' . preg_quote($p, '~') . '["\'][^>]*content=["\']([^"\']+)~i', $anfang, $m)
                || preg_match('~<meta[^>]+content=["\']([^"\']+)["\'][^>]*(?:property|name)=["\']' . preg_quote($p, '~') . '["\']~i', $anfang, $m)) { $bild = html_entity_decode($m[1]); break; }
        }
        if ($bild === '' && preg_match('~<link[^>]+rel=["\']image_src["\'][^>]*href=["\']([^"\']+)~i', $anfang, $m)) $bild = html_entity_decode($m[1]);
        if ($bild === '') return new WP_Error('sw_bh', 'Auf der Seite wurde kein Bild gefunden. Tipp: Rechtsklick aufs Bild → „Bildadresse kopieren“ und diese einfügen.');
        $titel = preg_match('~<meta[^>]+property=["\']og:title["\'][^>]*content=["\']([^"\']+)~i', $anfang, $m) || preg_match('~<title[^>]*>([^<]+)</title>~i', $anfang, $m)
            ? trim(html_entity_decode($m[1])) : '';
        $g = sw_bh_laden(WP_Http::make_absolute_url($bild, $url), 1);
        if (!is_wp_error($g)) $g['hinweis'] = trim($titel . ' · ' . $url, ' ·');
        return $g;
    }
    return ['pfad' => $tmp, 'url' => $url, 'hinweis' => $url];
}

/** Gemeinsamer Weg für hochgeladene und geladene Dateien ($f: tmp_name, size); $quelleUrl: woher das Bild stammt (nur intern gespeichert). */
function sw_bh_verarbeiten(WP_REST_Request $req, array $f, string $quelleUrl) {    if ((int) $f['size'] > SW_BH_MAX_MB * 1048576) return sw_bh_nein('Die Datei ist größer als ' . SW_BH_MAX_MB . ' MB.');
    $info = @getimagesize((string) $f['tmp_name']);
    $endung = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? '';
    if (!$info || $endung === '') return sw_bh_nein('Das ist kein Bild im Format JPG, PNG oder WebP.');
    if (min($info[0], $info[1]) < 300) return sw_bh_nein('Das Bild ist zu klein (' . $info[0] . ' × ' . $info[1] . ' Pixel, mindestens 300 an der kürzeren Seite). Ein Vorschaubild aus der Suche reicht nicht – öffne das Bild in voller Größe und lade das hoch.');
    $admin = current_user_can('manage_options');
    [$ich, $alle] = sw_bh_zaehler();
    if (!$admin && $ich >= SW_BH_PRO_TAG) return sw_bh_nein('Für heute hast du genug Bilder eingesandt (' . SW_BH_PRO_TAG . '). Morgen geht es weiter.');
    if (!$admin && $alle >= SW_BH_GESAMT_TAG) return sw_bh_nein('Das Archiv nimmt heute keine Bilder mehr an. Morgen geht es weiter.');

    $md5 = md5_file((string) $f['tmp_name']);
    global $wpdb;
    $schon = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_md5' AND meta_value = %s LIMIT 1", $md5));
    if ($schon && get_post($schon)) return sw_bh_nein('Dieses Bild ist schon im Archiv.', ['url' => sw_ba_g_url(['bild' => (string) $schon])]);
    $phash = sw_bh_dhash((string) $f['tmp_name']);
    if ($phash !== '' && (($schon = sw_bh_aehnlich($phash, $info[0] / max(1, $info[1])))
            || ($schon = sw_bh_aehnlich(sw_bh_dhash((string) $f['tmp_name'], true), $info[0] / max(1, $info[1]))))) {
        return sw_bh_nein('Dieses Bild ist schon im Archiv (in anderer Größe oder Qualität).', ['url' => sw_ba_g_url(['bild' => (string) $schon])]);
    }

    $kontext = null;
    if (($k = (string) $req->get_param('kontext')) !== '' && !($kontext = sw_bh_kontext($k))) return sw_bh_nein('Unbekannter Artikel.');

    // Fassung fürs Bildmodell (1024 px, JPEG)
    $ed = wp_get_image_editor((string) $f['tmp_name']);
    if (is_wp_error($ed)) return sw_bh_nein('Das Bild ließ sich nicht öffnen.');
    $ed->resize(1024, 1024);
    $vorschau = wp_tempnam('sw-bh') . '.jpg';
    $s = $ed->save($vorschau, 'image/jpeg');
    if (is_wp_error($s)) return sw_bh_nein('Das Bild ließ sich nicht umwandeln.');
    $b64 = base64_encode((string) file_get_contents($s['path']));
    @unlink($s['path']); @unlink($vorschau);

    sw_bh_zaehler(true);
    $e = sw_bh_erkennen($b64, $kontext, mb_substr((string) ($f['hinweis'] ?? ''), 0, 300));
    if (is_wp_error($e)) return sw_bh_nein($e->get_error_code() === 'sw_bh_antwort'
        ? 'Die Bilderkennung hat keine brauchbare Antwort geliefert. Bitte versuch es gleich noch einmal.'
        : 'Die Bilderkennung ist gerade nicht erreichbar. Bitte später noch einmal.');
    if (empty($e['passt'])) return sw_bh_nein(trim((string) ($e['grund'] ?? '')) ?: 'Das Bild passt nicht ins Archiv.');
    if ($kontext && isset($e['kontext_passt']) && $e['kontext_passt'] === false) {
        return sw_bh_nein((trim((string) ($e['kontext_grund'] ?? '')) ?: 'Das Bild zeigt nicht ' . $kontext['titel'] . '.')
            . ' Passt es woanders hin, lade es in der Galerie hoch.', ['galerie' => true]);
    }

    $tags = sw_bh_schlagworte($e);
    if ($kontext) $tags[] = $kontext['tag'];
    $tags = array_values(array_unique($tags));
    $titel = trim(wp_strip_all_tags((string) ($e['titel'] ?? ''))) ?: ($kontext['titel'] ?? 'Eingesandtes Bild');
    $titel = mb_substr($titel, 0, 90);

    $datei = ['name' => 'eingesandt-' . sanitize_title(remove_accents($titel)) . '-' . substr($md5, 0, 6) . '.' . $endung, 'tmp_name' => (string) $f['tmp_name']];
    // erstes Bild zu diesem Artikel? (vor dem Speichern prüfen)
    $erstes = $kontext && !$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_tag' AND meta_value = %s LIMIT 1", $kontext['tag']));
    $att = media_handle_sideload($datei, 0, $titel);
    if (is_wp_error($att)) return sw_bh_nein('Speichern ging schief: ' . $att->get_error_message());
    sw_ba_registrieren((int) $att, $tags, 'upload', $titel);
    $m = (array) get_post_meta($att, '_sw_ba', true);
    update_post_meta($att, '_sw_ba', $m + ['zeigt' => mb_substr(trim((string) ($e['zeigt'] ?? '')), 0, 300), 'von' => get_current_user_id(),
        'modell' => (string) ($e['_modell'] ?? ''), 'quelle_url' => esc_url_raw($quelleUrl)]
        // für die Wochenaufgaben: unter welchem Artikel der Wissensdatenbank, und ob es dessen erstes Bild war
        + ($kontext ? ['kontext' => (string) $kontext['tag'], 'erstes' => $erstes ? 1 : 0] : []));
    update_post_meta($att, '_sw_ba_md5', $md5);
    if ($phash !== '') update_post_meta($att, '_sw_ba_phash', $phash);
    update_post_meta($att, '_sw_ba_von', (string) get_current_user_id());
    delete_transient('sw_ba_galerie');
    $ruhm = sw_bh_ruhm_geben((int) $att, $titel, $erstes ? (string) $kontext['titel'] : '');

    $k = wp_get_attachment_image_src($att, 'medium_large') ?: wp_get_attachment_image_src($att, 'full');
    $sicht = array_values(array_filter($tags, fn($t) => isset(SW_BA_G_ARTEN[strstr($t, ':', true)])));
    return new WP_REST_Response(['ok' => true, 'id' => (int) $att, 'titel' => $titel, 'zeigt' => (string) ($e['zeigt'] ?? ''),
        'tags' => array_map(fn($t) => [SW_BA_G_ARTEN[strstr($t, ':', true)], sw_ba_g_wert(strstr($t, ':', true), substr(strstr($t, ':'), 1))], $sicht),
        'k' => $k ? $k[0] : '', 'kw' => $k ? (int) $k[1] : 0, 'kh' => $k ? (int) $k[2] : 0, 'url' => sw_ba_g_url(['bild' => (string) $att]), 'ruhm' => $ruhm], 200);
}

/** Bildmodell befragen. Ergebnis: JSON des Modells (+ _modell) oder WP_Error. */
/** $listen = false: ohne die Namenslisten des Archivs im Prompt – bei allgemeinen Szenen (Zeitungsstiche) schrieb das Modell sonst
 *  Namen aus der Liste ab (Rexxar, Jaina, Steingolem … in einer Belagerung, SW-760). */
function sw_bh_erkennen(string $b64, ?array $kontext, string $hinweis = '', bool $listen = true) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_bh', 'OpenRouter fehlt');
    $modell = function_exists('sw_so_env') ? sw_so_env('CMS_ARCHIV_VISION_MODEL', 'google/gemini-3.8-flash') : 'google/gemini-3.8-flash';
    $werte = [];
    foreach (['figur', 'wesen', 'ort', 'stadt', 'volk', 'motiv'] as $a) $werte[$a] = implode(', ', array_slice(sw_ba_g_werte($a), 0, 150));
    $sys = 'Du bist Archivar des Bildarchivs einer deutschen World-of-Warcraft-Fanseite (Server mit Classic, Burning Crusade und Wrath of the Lich King). '
        . "Jemand hat ein Bild eingesandt. Prüfe es und verschlagworte es. Antworte NUR mit einem JSON-Objekt.\n\n"
        . "Verwerfen (passt=false) mit kurzem, freundlichem deutschen Grund (ein Satz, Du-Form), wenn:\n"
        . "- kein Bezug zu Warcraft/World of Warcraft erkennbar ist (andere Spiele, Alltagsfotos, Selfies, Memes, Werbung, Bildschirmfotos von Chats, Text-Dokumente),\n"
        . "- reale Personen erkennbar sind (Ausnahme: Cosplay oder Basteleien zu Warcraft ohne private Details),\n"
        . "- Nacktheit, sexuelle Darstellung, extreme Gewalt, Hasssymbole oder Beleidigungen,\n"
        . "- das Bild unbrauchbar ist (fast leer, stark verpixelt, nur Benutzeroberfläche ohne Spielwelt).\n\n"
        . ($kontext ? "Das Bild wurde unter dem Artikel über {$kontext['was']} hochgeladen. kontext_passt=true nur, wenn es erkennbar genau das zeigt; "
            . "sonst kontext_passt=false mit kontext_grund (ein Satz, was es stattdessen zeigt).\n\n" : '')
        . "Schlagworte: deutsche Namen wie im deutschen Spielclient (z. B. Sturmwind, Unterstadt, Eschental, Illidan Sturmgrimm, Thrall). "
        . "Nur, was wirklich zu sehen oder sicher zu erkennen ist – nichts erfinden. Figuren nur, wenn sie beschriftet oder unverwechselbar sind "
        . "(im Zweifel weglassen: lieber nur Volk und Klasse als ein falscher Name). Orte nur mit erkennbarem Anhaltspunkt. "
        . "Gegenstände nur mit Eigennamen (Frostgram, Aschenbringer), nie allgemeine Dinge wie Hammer oder Schwert."
        . ($listen ? " Bevorzugte Schreibweisen aus dem Archiv:\n"
            . "Figuren: {$werte['figur']}\nKreaturen: {$werte['wesen']}\nOrte: {$werte['ort']}\nStädte: {$werte['stadt']}\nVölker: {$werte['volk']}\nMotive: {$werte['motiv']}\n\n"
            : " Eine Liste mit Namen bekommst du nicht: nenne nur, was du im Bild siehst oder was die Herkunftsangabe ausdrücklich nennt.\n\n")
        . 'Form: {"passt":bool,"grund":"","kontext_passt":bool|null,"kontext_grund":"","zeigt":"ein Satz, was zu sehen ist","titel":"kurzer deutscher Bildtitel",'
        . '"text_im_bild":"jede im Bild lesbare Schrift wörtlich, sonst leer","bildart":"eines von: ' . implode(', ', SW_BH_BILDARTEN) . '","erweiterung":"eines von: ' . implode(', ', SW_BH_ERWEITERUNG) . ' oder null",'
        . '"figur":["benannte Figuren – nur wenn du dir sicher bist"],"figur_sicher":bool,"wesen":["Kreaturenarten, z. B. Murloc, Drache"],"volk":["spielbare oder bekannte Völker, Einzahl: Ork, Nachtelf"],'
        . '"klasse":["eines von: ' . implode(', ', SW_BH_KLASSEN) . '"],"ort":["Gebiet, Stadt oder Instanz"],"ort_sicher":"beschriftet|indiz|geraten|keiner",'
        . '"gegenstand":["benannte Gegenstände, z. B. Frostgram"],"fraktion":["Allianz|Horde"],"motiv":["1–4 kurze Stichworte, kleingeschrieben"]}';
    // Gemini 3: Denken ist Pflicht (enabled=false → HTTP 400) und zählt zu max_tokens. Im JSON-Modus mit wenig Denken liefert es
    // gelegentlich kaputtes JSON (fehlende Anführungszeichen vor Schlüsseln) – darum Versuch 1 ohne JSON-Modus, Versuch 2 mit JSON-Modus
    // und Standard-Denken (beides je 3/3 sauber, 24.11.2026).
    $body = ['model' => $modell, 'temperature' => 0.2, 'max_tokens' => 3000, 'reasoning' => ['effort' => 'low'],
        'messages' => [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => ($kontext ? 'Eingesandt unter: ' . $kontext['titel'] : 'Eingesandt in der Galerie.')
                . ($hinweis !== '' ? "\nHerkunft (Seitentitel/Adresse/Dateiname – hilft beim Erkennen, aber prüfe es gegen das Bild): " . $hinweis : '')],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . $b64]]]]]];
    // Bild + Denken dauert oft über 25 s: als Hintergrund-Aufruf bekommt es in der KI-Weiche das lange Zeitlimit (SW-760)
    for ($versuch = 1; $versuch <= 2; $versuch++) {   // OpenRouter/Modell hakt gelegentlich: ein zweiter Versuch, anders eingestellt
        if ($versuch === 2) { unset($body['reasoning']); $body['response_format'] = ['type' => 'json_object']; }
        $j = sw_z_openrouter($body, 120, ['X-SW-Hintergrund' => '1']);
        if ($versuch === 1 && is_wp_error($j) && isset($body['reasoning']) && stripos($j->get_error_message(), 'support thinking') !== false) {
            unset($body['reasoning']);   // Modell kann kein Denken (gemini-3.8-flash, SW-724, 12.12.): abgelehnt = unbezahlt, Versuch 1 ohne reasoning
            $j = sw_z_openrouter($body, 120, ['X-SW-Hintergrund' => '1']);
        }
        $text = is_wp_error($j) ? '' : (string) ($j['choices'][0]['message']['content'] ?? '');
        if (preg_match('/\{.*\}/s', $text, $m)) $text = $m[0];
        $e = json_decode($text, true);
        if (is_array($e)) break;
        error_log('[bildhochladen] Erkennung Versuch ' . $versuch . ': ' . (is_wp_error($j) ? $j->get_error_message()
            : 'ohne JSON (Ende: ' . ($j['choices'][0]['finish_reason'] ?? '?') . ', Tokens: ' . wp_json_encode($j['usage'] ?? []) . '): '
                . str_replace("\n", ' ', mb_substr($text ?: wp_json_encode($j), 0, 900))));
    }
    // Netzfehler = „nicht erreichbar“; Antwort ohne verwertbares JSON (abgeschnitten oder fehlerhaft) eigens melden
    if (!is_array($e)) return new WP_Error(is_wp_error($j) ? 'sw_bh' : 'sw_bh_antwort', 'Erkennung fehlgeschlagen');
    $e['_modell'] = $modell;
    return $e;
}

/** Schlagworte aus der Antwort des Modells: feste Listen, Schreibweisen aus Archiv und Wissensdatenbank. */
function sw_bh_schlagworte(array $e): array {
    $liste = fn($k) => array_slice(array_values(array_filter(array_map(fn($v) => trim(wp_strip_all_tags((string) $v)), (array) ($e[$k] ?? [])),
        fn($v) => $v !== '' && mb_strlen($v) <= 60)), 0, 6);
    $fest = function (string $v, array $erlaubt): string { foreach ($erlaubt as $w) if (mb_strtolower($w) === mb_strtolower($v)) return $w; return ''; };
    $tags = [];
    if (($v = $fest((string) ($e['bildart'] ?? ''), SW_BH_BILDARTEN)) !== '') $tags[] = 'bildart:' . $v;
    if (($v = $fest((string) ($e['erweiterung'] ?? ''), SW_BH_ERWEITERUNG)) !== '') $tags[] = 'erweiterung:' . $v;
    foreach ($liste('klasse') as $v) if (($v = $fest($v, SW_BH_KLASSEN)) !== '') $tags[] = 'klasse:' . $v;
    foreach ($liste('fraktion') as $v) if (($v = $fest($v, ['Allianz', 'Horde'])) !== '') $tags[] = 'fraktion:' . $v;
    foreach ($liste('volk') as $v) $tags[] = 'volk:' . (($w = $fest($v, sw_ba_g_werte('volk'))) !== '' ? $w : mb_convert_case($v, MB_CASE_TITLE, 'UTF-8'));
    foreach (array_slice($liste('motiv'), 0, 4) as $v) {
        $v = preg_replace('/[^a-z]/', '', strtr(mb_strtolower($v), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
        if (strlen($v) >= 3 && strlen($v) <= 20) $tags[] = 'motiv:' . $v;
    }
    // Namen: Schreibweise aus dem Archiv oder der Wissensdatenbank; unbekannte Orte/Gegenstände nur, wenn das Modell sich sicher ist
    // „beschriftet“ gilt nur, wenn der Name wirklich als Schrift im Bild steht (Modelle behaupten das sonst gern)
    $schrift = mb_strtolower((string) ($e['text_im_bild'] ?? ''));
    if (($e['ort_sicher'] ?? '') === 'beschriftet') {
        $belegt = false;
        foreach (array_merge($liste('ort'), $liste('stadt')) as $v) if ($schrift !== '' && str_contains($schrift, mb_strtolower($v))) $belegt = true;
        if (!$belegt) $e['ort_sicher'] = 'geraten';
    }
    $sicher = in_array((string) ($e['ort_sicher'] ?? ''), ['beschriftet', 'indiz'], true);
    $wdb = sw_bh_wdb_namen(array_merge($liste('figur'), $liste('wesen')), array_merge($liste('ort'), $liste('stadt')), $liste('gegenstand'));
    $voelker = array_map('mb_strtolower', array_merge($liste('volk'), sw_ba_g_werte('volk')));
    if (array_key_exists('figur_sicher', $e) && $e['figur_sicher'] === false) $e['figur'] = [];   // lieber kein Name als ein falscher
    foreach (['figur' => 'n', 'wesen' => 'n'] as $art => $typ) foreach ($liste($art) as $v) {
        if ($art === 'figur' && in_array(mb_strtolower($v), $voelker, true)) continue;   // „Figur: Ork“ ist kein Name, sondern das Volk (wesen:Murloc bleibt, verknüpft Gegnerseiten)
        $tags[] = $art . ':' . (($w = $fest($v, sw_ba_g_werte($art))) !== '' ? $w : ($wdb[$typ][mb_strtolower($v)] ?? $v));
    }
    $ort = false;
    foreach (array_merge($liste('ort'), $liste('stadt')) as $v) {
        $w = $fest($v, array_keys(SW_BA_STAEDTE));
        if ($w !== '') { if ($sicher) { $tags[] = 'stadt:' . $w; $tags[] = 'fraktion:' . SW_BA_STAEDTE[$w]; $ort = true; } continue; }
        $w = $fest($v, sw_ba_g_werte('ort')) ?: ($wdb['g'][mb_strtolower($v)] ?? '');
        if ($w === '' && $sicher) $w = $v;
        if ($w !== '') { $tags[] = 'ort:' . $w; $ort = true; }
    }
    if ($ort) $tags[] = 'ortsicher:' . ($fest((string) ($e['ort_sicher'] ?? ''), ['beschriftet', 'indiz', 'geraten']) ?: 'geraten');
    foreach ($liste('gegenstand') as $v) {   // nur benannte Gegenstände aus der Wissensdatenbank, keine Allerweltswörter („Hammer“ gibt es dort auch)
        $w = $wdb['i'][mb_strtolower($v)] ?? '';
        if ($w !== '' && (str_contains($w, ' ') || !in_array(mb_strtolower($w), SW_BH_ALLGEMEIN, true))) $tags[] = 'gegenstand:' . $w;
    }
    return array_values(array_unique($tags));
}

/** Titel aus der Wissensdatenbank in richtiger Schreibweise: ['n' => [klein => Titel], 'g' => …, 'i' => …]. */
function sw_bh_wdb_namen(array $wesen, array $orte, array $dinge): array {
    $aus = ['n' => [], 'g' => [], 'i' => []];
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $aus;
    $n = sw_lm_db_names();
    $q = fn(array $l) => implode(',', array_map(fn($s) => "'" . mysqli_real_escape_string($db, (string) $s) . "'", $l));
    if ($wesen) foreach (sw_lm_rows($db, "SELECT titel FROM {$n['world']}.sw_wdb_web WHERE typ = 'n' AND titel IN (" . $q($wesen) . ")") as $r) $aus['n'][mb_strtolower($r['titel'])] = $r['titel'];
    if ($orte) foreach (sw_lm_rows($db, "SELECT titel FROM {$n['world']}.sw_wdb_web WHERE typ IN ('g','m') AND titel IN (" . $q($orte) . ")") as $r) $aus['g'][mb_strtolower($r['titel'])] = $r['titel'];
    if ($dinge) foreach (sw_lm_rows($db, "SELECT titel FROM {$n['world']}.sw_wdb_seite WHERE typ = 'i' AND titel IN (" . $q($dinge) . ")") as $r) $aus['i'][mb_strtolower($r['titel'])] = $r['titel'];
    return $aus;
}

function sw_bh_rest_loeschen(WP_REST_Request $req) {
    $id = (int) $req->get_param('id');
    $m = (array) get_post_meta($id, '_sw_ba', true);
    if (!$id || get_post_type($id) !== 'attachment' || !$m) return new WP_Error('sw_bh', 'Kein Archivbild.', ['status' => 404]);
    $quelle = (string) ($m['quelle'] ?? '');
    $darf = (current_user_can('manage_options') && in_array($quelle, ['upload', 'kunst'], true))
        || ($quelle === 'upload' && (int) ($m['von'] ?? 0) === get_current_user_id());
    if (!$darf) return new WP_Error('sw_bh', 'Dieses Bild darfst du nicht löschen.', ['status' => 403]);
    if ($quelle === 'upload') sw_bh_ruhm_zurueck($id, (int) ($m['von'] ?? 0), get_the_title($id));
    wp_delete_attachment($id, true);
    delete_transient('sw_ba_galerie');
    return new WP_REST_Response(['ok' => true], 200);
}

/**
 * Bild-Fingerabdruck (dHash, 64 Bit als 16 Hex-Zeichen): auf 9×8 Graustufen verkleinert, je Zeile „heller als rechts daneben?“.
 * Bleibt bei Verkleinern, Neu-Kodieren und leichten Farbänderungen fast gleich. '' wenn das Bild nicht lesbar ist.
 */
function sw_bh_dhash(string $pfad, bool $gespiegelt = false): string {
    $roh = @file_get_contents($pfad);
    $im = $roh !== false ? @imagecreatefromstring($roh) : false;
    unset($roh);
    if (!$im) return '';
    $k = imagecreatetruecolor(9, 8);
    imagecopyresampled($k, $im, 0, 0, 0, 0, 9, 8, imagesx($im), imagesy($im));
    imagedestroy($im);
    if ($gespiegelt) imageflip($k, IMG_FLIP_HORIZONTAL);   // gespiegelte Kopie eines Archivbilds erkennen
    $bits = '';
    for ($y = 0; $y < 8; $y++) {
        $grau = [];
        for ($x = 0; $x < 9; $x++) { $c = imagecolorat($k, $x, $y); $grau[] = (($c >> 16) & 255) * .299 + (($c >> 8) & 255) * .587 + ($c & 255) * .114; }
        for ($x = 0; $x < 8; $x++) $bits .= $grau[$x] > $grau[$x + 1] ? '1' : '0';
    }
    imagedestroy($k);
    $hex = '';
    foreach (str_split($bits, 4) as $n) $hex .= dechex(bindec($n));
    return $hex;
}

/** Abstand zweier Fingerabdrücke in Bit. */
function sw_bh_abstand(string $a, string $b): int {
    $d = 0;
    for ($i = 0; $i < 16; $i++) $d += substr_count(decbin(hexdec($a[$i]) ^ hexdec($b[$i])), '1');
    return $d;
}

/** Archivbild mit (fast) gleichem Fingerabdruck oder 0. */
function sw_bh_aehnlich(string $phash, float $seiten = 0, int $ohne = 0): int {
    global $wpdb;
    $best = 0; $min = SW_BH_AEHNLICH + 1;
    foreach ($wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sw_ba_phash'", ARRAY_A) as $r) {
        $id = (int) $r['post_id'];
        if ($id === $ohne || strlen((string) $r['meta_value']) !== 16) continue;
        $d = sw_bh_abstand($phash, (string) $r['meta_value']);
        if ($d >= $min || !get_post($id)) continue;
        if ($seiten > 0 && $d > 2) {   // fast gleich, aber ganz anderes Format → anderes Bild (z. B. zwei rote Himmel)
            $m = wp_get_attachment_metadata($id);
            $s2 = !empty($m['height']) ? $m['width'] / $m['height'] : 0;
            if ($s2 > 0 && abs($seiten - $s2) / max($seiten, $s2) > SW_BH_SEITEN) continue;
        }
        $min = $d; $best = $id;
    }
    return $best;
}

/** Ruhmespunkte für ein aufgenommenes Bild (Tagesgrenze SW_BH_RUHM['tag']). $erstesThema: Artikel, zu dem es das erste Bild ist. Ergebnis: gutgeschrieben. */
function sw_bh_ruhm_geben(int $att, string $titel, string $erstesThema = ''): int {
    $uid = get_current_user_id();
    if (!$uid || !function_exists('sw_ruhm_give') || !function_exists('mycred')) return 0;
    global $wpdb;
    $heute = (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(creds), 0) FROM ' . mycred()->log_table . " WHERE user_id = %d AND ref = 'sw_bild' AND time >= %d",
        $uid, strtotime('today', current_time('timestamp', true))));
    $punkte = min(SW_BH_RUHM['bild'] + ($erstesThema !== '' ? SW_BH_RUHM['erstes'] : 0), max(0, SW_BH_RUHM['tag'] - $heute));
    if ($punkte <= 0) return 0;
    $text = 'Bild ins Archiv aufgenommen: ' . $titel . ($erstesThema !== '' ? ' (erstes Bild zu ' . $erstesThema . ')' : '');
    return sw_ruhm_give('sw_bild', $uid, $punkte, $text, $att) ? $punkte : 0;
}

/** Wird ein eingesandtes Bild gelöscht, gehen seine Ruhmespunkte wieder ab. */
function sw_bh_ruhm_zurueck(int $att, int $uid, string $titel): void {
    if (!$uid || !function_exists('mycred') || !function_exists('mycred_subtract')) return;
    global $wpdb;
    $t = mycred()->log_table;
    $gab = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(creds), 0) FROM $t WHERE user_id = %d AND ref = 'sw_bild' AND ref_id = %d", $uid, $att));
    if ($gab <= 0 || mycred()->has_entry('sw_bild_entfernt', $att, $uid)) return;
    mycred_subtract('sw_bild_entfernt', $uid, $gab, 'Bild aus dem Archiv entfernt: ' . $titel, $att);
}
