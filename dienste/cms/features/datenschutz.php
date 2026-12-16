<?php
/**
 * Silberwacht – Funktion „datenschutz“: Shortcode [sw_datenschutz] (Seite /datenschutz/).
 * Beschreibt, was Website und Spielserver wirklich tun (geprüft im Code: Caddyfile, php-fpm-Protokoll, sw-register.php,
 * sw-ruhm.php, sw-shop.php, sw-zeitung.php, sw-livemap.php, ereignisse.js, livemap/app). Einige Absätze hängen vom
 * tatsächlichen Zustand ab (WooCommerce-Bestellherkunft, Emoji-Skript, Gravatar, HTTPS) und erscheinen nur, wenn das zutrifft.
 * Verantwortlicher = dieselben Optionen wie im Impressum (sw_imp_name, sw_imp_anschrift, sw_imp_email).
 * Zusätzlich: WordPress-Link „Datenschutzerklärung“ (z. B. auf der Anmeldeseite) zeigt auf diese Seite, solange sie sichtbar ist.
 */
defined('ABSPATH') || exit;

// ---------------------------------------------------------------- Gemeinsame Helfer der Pflicht-Seiten (auch in impressum/regeln/werkstatt)
if (!function_exists('sw_pf_enqueue')) {
    function sw_pf_enqueue(): void {
        wp_enqueue_style('sw-pflicht', sw_sw_asset('pflicht.css'), [], null);
    }
}
if (!function_exists('sw_pf_footer')) {
    /** Links zu Impressum, Datenschutz, Regeln … unten im Footer (nur, was für den Besucher sichtbar ist). */
    function sw_pf_footer($html, $block) {
        if (is_admin() || ($block['attrs']['slug'] ?? '') !== 'footer') return $html;
        $links = (array) apply_filters('sw_pf_links', []);
        if (!$links) return $html;
        ksort($links);
        $a = [];
        foreach ($links as $l) $a[] = '<a href="' . esc_url($l[1]) . '">' . esc_html($l[0]) . '</a>';
        $pos = strrpos($html, '</div>');
        return $pos === false ? $html
            : substr_replace($html, '<p class="has-small-font-size sw-pf-footlinks">' . implode(' · ', $a) . '</p>', $pos, 0);
    }
    add_filter('render_block_core/template-part', 'sw_pf_footer', 10, 2);
}
add_filter('sw_pf_links', function ($l) {
    if (sw_sw_on('datenschutz')) $l[20] = ['Datenschutz', home_url('/datenschutz/')];
    return $l;
});

add_action('wp_enqueue_scripts', function () {
    if (is_page('datenschutz') && sw_sw_on('datenschutz')) sw_pf_enqueue();
});

// WordPress-eigener Link „Datenschutzerklärung“ (Anmelde-/Registrierungsseite) → diese Seite
add_filter('privacy_policy_url', function ($url) {
    return sw_sw_on('datenschutz') ? home_url('/datenschutz/') : $url;
});
add_filter('the_privacy_policy_link', function ($link, $url) {
    if (!sw_sw_on('datenschutz')) return $link;
    return '<a class="privacy-policy-link" href="' . esc_url(home_url('/datenschutz/')) . '" rel="privacy-policy">Datenschutzerklärung</a>';
}, 10, 2);

// Öffentlich erst, wenn Name, Anschrift und E-Mail des Verantwortlichen eingetragen sind (sonst gelbe Platzhalter)
/** Absatz zu Seiten, die echte Spieler in Ranglisten führen (Bestenliste, Arena) – nur wenn diese Seiten sichtbar sind. */
function sw_ds_spielerlisten(): string {
    $on = fn(string $k) => !function_exists('sw_sw_on') || sw_sw_on($k);
    $bl = $on('bestenliste');
    $ar = $on('arena');
    if (!$bl && !$ar) return '';
    $wo = $bl && $ar ? 'der <strong>Bestenliste</strong> und der <strong>Arena</strong>' : ($bl ? 'der <strong>Bestenliste</strong>' : 'der <strong>Arena</strong>');
    return 'Ausnahme Ranglisten: In ' . $wo . ' stehen auch echte Spieler. Den Namen ihres Charakters sehen dort nur angemeldete Besucher, '
        . 'die dann auch seine Charakterseite öffnen können; für alle anderen heißt er „ein Abenteurer“. '
        . ($bl ? 'Stufe, Volk, Klasse und die Werte der Rangliste (etwa Spielzeit, Erfolge, Ehre, Vermögen, Gilde) sind in der Bestenliste für alle sichtbar. '
            . 'Konten mit Spielleiter-Rechten führen wir dort nicht.' : '');
}

function sw_ds_missing(): array {
    $m = [];
    foreach (['sw_imp_name' => 'Name', 'sw_imp_anschrift' => 'Anschrift', 'sw_imp_email' => 'E-Mail'] as $o => $l) {
        if (trim((string) get_option($o, '')) === '') $m[] = $l;
    }
    return $m;
}
add_filter('sw_sw_ready_datenschutz', fn() => !sw_ds_missing());
add_filter('sw_sw_waiting_datenschutz', fn() => sw_ds_missing() ? 'es fehlen ' . implode(', ', sw_ds_missing()) . ' des Verantwortlichen (Untermenü „Impressum“)' : '');

// ---------------------------------------------------------------- Helfer
function sw_ds_val(string $opt, string $label): string {
    $v = trim((string) get_option($opt, ''));
    if ($v === '') return '<mark class="sw-pf-ph">[' . esc_html($label) . ']</mark>';
    if ($opt === 'sw_imp_email') {
        $e = antispambot($v);
        return '<a href="mailto:' . $e . '">' . $e . '</a>';
    }
    return nl2br(esc_html($v));
}

/** Tabelle: [[Name, Zweck, Dauer], …] */
function sw_ds_table(array $head, array $rows): string {
    $h = '<div class="sw-pf-tablewrap"><table class="sw-pf-table"><thead><tr>';
    foreach ($head as $c) $h .= '<th>' . esc_html($c) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr><td><code>' . esc_html($r[0]) . '</code></td><td>' . esc_html($r[1]) . '</td><td>' . esc_html($r[2]) . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
}

// ---------------------------------------------------------------- Shortcode
add_shortcode('sw_datenschutz', function () {
    $zNamen = function_exists('sw_z_spielernamen') && sw_z_spielernamen(); // Zeitung nennt echte Spieler (sw-zeitung.php)
    $site = esc_html(get_bloginfo('name') ?: 'Silberwacht');
    $mail = sw_ds_val('sw_imp_email', 'E-Mail');
    $woo = class_exists('WooCommerce');
    $attrib = $woo && get_option('woocommerce_feature_order_attribution_enabled', 'no') === 'yes';
    $emoji = has_action('wp_head', 'print_emoji_detection_script') !== false;
    $avatars = (bool) get_option('show_avatars');
    $impOn = function_exists('sw_sw_on') && sw_sw_on('impressum');
    $regOn = function_exists('sw_sw_on') && sw_sw_on('regeln');
    $srOn = function_exists('sw_sw_on') && sw_sw_on('schankraum');   // SW-749: Schankraum (Chat, Stoat-Fork)

    $sec = [
        'kurz' => 'Das Wichtigste in Kürze',
        'verantwortlich' => 'Wer ist verantwortlich?',
        'aufruf' => 'Aufruf der Website und Server-Protokolle',
        'cookies' => 'Cookies und Speicher im Browser',
        'konto' => 'Benutzerkonto und Spiel-Account',
        'spiel' => 'Im Spiel',
        'schankraum' => 'Schankraum (Chat)',
        'ruhm' => 'Ruhmespunkte, Shop und Spielpost',
        'werben' => 'Freunde werben',
        'oeffentlich' => 'Weltkarte, Chronik und andere öffentliche Seiten',
        'ki' => 'KI-Dienst OpenRouter',
        'extern' => 'Verbindungen zu anderen Anbietern',
        'dauer' => 'Wie lange wir Daten speichern',
        'rechte' => 'Deine Rechte',
    ];

    $h = '<div class="sw-pf sw-pf-ds">';
    if (current_user_can('manage_options') && trim((string) get_option('sw_imp_name', '')) === '') {
        $h .= '<div class="sw-pf-admin"><strong>Nur für dich als Admin:</strong> Name, Anschrift und E-Mail des Verantwortlichen fehlen noch (gelb markiert). '
            . (function_exists('sw_imp_admin_page') ? '<a href="' . esc_url(admin_url('admin.php?page=sw-imp')) . '">Angaben eintragen</a>'
                : 'Eintragen mit <code>wp option update sw_imp_name "…"</code> (ebenso <code>sw_imp_anschrift</code>, <code>sw_imp_email</code>)')
            . ' – sie gelten auch für das Impressum.</div>';
    }
    $h .= '<p class="sw-pf-lead">Hier steht, welche Daten ' . $site . ' über dich verarbeitet, wozu und wie lange. '
        . 'Wir haben versucht, es so kurz und ehrlich wie möglich zu halten.</p>';

    // Neue Funktionen (Schaltgerüst): nur Absätze für Funktionen, die der Besucher gerade sehen kann
    $on = fn(string $slug) => function_exists('sw_sw_on') && sw_sw_on($slug);
    $neu = [];
    if ($on('taverne')) {
        $neu[] = '<strong>Taverne:</strong> Themen und Antworten, die du schreibst, sehen alle Besucher der Taverne zusammen mit deinem Tavernen- bzw. Anzeigenamen '
            . '(nie mit Benutzername oder E-Mail-Adresse). Deine IP-Adresse speichern wir dazu nicht. Damit Bots antworten können, schickt unser Server das Thema '
            . 'und die bisherigen Antworten an OpenRouter.';
    }
    if ($on('botpost')) {
        $neu[] = '<strong>Brief an einen Bot:</strong> Deinen Brief, den Namen deines absendenden Charakters und den Namen des Bots schickt unser Server an OpenRouter, '
            . 'damit der Bot antworten kann. Die Antwort kommt per Spielpost an deinen Charakter. Brief und Antwort speichern wir, solange dein Konto besteht.';
    }
    if ($on('radio')) {
        $neu[] = '<strong>Radio:</strong> Spielst du einen Sender ab, lädt dein Browser die Musik direkt beim jeweiligen Radioanbieter (z. B. SomaFM, Plaza One oder Zeno.FM). '
            . 'Dabei erfährt der Anbieter deine IP-Adresse; es gilt seine Datenschutzerklärung. Erst wenn du auf Abspielen drückst, wird eine Verbindung aufgebaut.';
    }
    if ($on('app')) {
        $neu[] = '<strong>Website als App:</strong> Installierst du die Website aufs Handy, legt dein Browser nur eine Offline-Seite im Speicher ab. '
            . 'Erlaubst du Benachrichtigungen, prüft die Website selbst, ob ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'eine Belagerung läuft' : 'etwas Wichtiges geschieht') . ', und zeigt dir dann einen Hinweis. '
            . 'Einen Push-Dienst anderer Anbieter nutzen wir dafür nicht. Deine Einstellungen merkt sich dein Browser (localStorage <code>sw-app-…</code>).';
    }
    if ($on('festaktionen')) {
        $neu[] = '<strong>Fest-Mitmachaktionen:</strong> Deine Teilnahme (z. B. am Glücksrad oder Adventskalender) vermerken wir an deinem Konto, damit jede Aktion nur einmal zählt. '
            . 'Bei „Süßes oder Saures“ merkt sich das Cookie <code>sw_fa_saures</code> eine Stunde lang, dass dir ein Streich gespielt wurde.';
    }
    // hinter „KI-Dienst“ einhängen (nach Schlüssel, nicht nach Position – der Schankraum-Abschnitt verschiebt sonst alles)
    if ($neu) $sec = array_slice($sec, 0, array_search('ki', array_keys($sec), true) + 1, true) + ['neu' => 'Weitere Funktionen der Website'] + $sec;

    if (!$srOn) unset($sec['schankraum']);
    $h .= '<nav aria-label="Inhalt"><ol class="sw-pf-toc">';
    foreach ($sec as $id => $t) $h .= '<li><a href="#ds-' . $id . '">' . esc_html($t) . '</a></li>';
    $h .= '</ol></nav>';

    // 1 Kurz
    $h .= '<h2 id="ds-kurz">' . $sec['kurz'] . '</h2><ul>'
        . '<li>' . $site . ' ist ein privates Hobby-Projekt. Es gibt kein echtes Geld, keine Werbung, und wir verkaufen keine Daten.</li>'
        . '<li>Wir nutzen keine Analyse- oder Werbedienste (kein Google Analytics, keine Facebook- oder Like-Knöpfe).</li>'
        . '<li>Schriftarten, Kartenbilder und 3D-Modelle kommen von unserem eigenen Server. Dein Browser lädt sie nicht bei Google, Wowhead oder anderen.</li>'
        . '<li>Auf den öffentlichen Seiten erscheinen nur die Bots. Deine Charaktere siehst nur du, wenn du angemeldet bist.</li>'
        . '<li>Die KI für die Zeitung bekommt Ereignisse aus dem Spiel, aber keine Konten, E-Mail- oder IP-Adressen.</li>'
        . ($srOn ? '<li>Im Schankraum (unserem Chat) sehen alle Mitglieder, was du in einen Kanal schreibst. Er läuft auf unserem eigenen Server.</li>' : '')
        . '</ul>';

    // 2 Verantwortlich
    $h .= '<h2 id="ds-verantwortlich">' . $sec['verantwortlich'] . '</h2>'
        . '<p>Verantwortlich im Sinne der Datenschutz-Grundverordnung (DSGVO) ist:</p>'
        . '<div class="sw-pf-box"><p><strong>' . sw_ds_val('sw_imp_name', 'Vor- und Nachname') . '</strong></p>'
        . '<p>' . sw_ds_val('sw_imp_anschrift', 'Anschrift') . '</p><p>E-Mail: ' . $mail . '</p></div>'
        . '<p>Einen Datenschutzbeauftragten gibt es nicht; für ein privates Projekt dieser Größe ist keiner vorgeschrieben. '
        . 'Fragen zum Datenschutz schickst du einfach an die E-Mail-Adresse oben.'
        . ($impOn ? ' Siehe auch das <a href="' . esc_url(home_url('/impressum/')) . '">Impressum</a>.' : '') . '</p>';

    // 3 Aufruf
    $h .= '<h2 id="ds-aufruf">' . $sec['aufruf'] . '</h2>'
        . '<p>Website und Spielserver laufen auf einem Server, den wir selbst betreiben. Wenn du eine Seite aufrufst, '
        . 'muss dein Browser dafür deine IP-Adresse übermitteln. Der Server vermerkt bei jedem Aufruf kurz:</p>'
        . '<ul><li>IP-Adresse, Datum und Uhrzeit,</li><li>die aufgerufene Adresse und die Art der Anfrage,</li><li>ob der Aufruf geklappt hat (Statuscode).</li></ul>'
        . '<p>Geht dabei etwas schief, schreibt der Webserver zusätzlich ein Fehlerprotokoll, das auch die Kennung deines Browsers (User-Agent) enthalten kann. '
        . 'Wir nutzen diese Protokolle nur, um Fehler zu finden und Angriffe abzuwehren. Wir werten sie nicht aus und legen keine Nutzerprofile an. '
        . 'Rechtsgrundlage ist unser berechtigtes Interesse an einem sicheren, funktionierenden Server (Art. 6 Abs. 1 lit. f DSGVO).</p>'
        . (is_ssl() ? '<p>Die Verbindung zur Website ist verschlüsselt (HTTPS).</p>' : '');

    // 4 Cookies
    $rows = [
        ['wordpress_logged_in_…, wordpress_sec_…', 'Hält dich angemeldet.', 'bis zum Schließen des Browsers, mit „Angemeldet bleiben“ 14 Tage'],
        ['wordpress_test_cookie', 'Prüft auf der Anmeldeseite, ob dein Browser Cookies annimmt.', 'bis zum Schließen des Browsers'],
        ['wp-settings-…, wp-settings-time-…', 'Merkt sich Ansichtseinstellungen in deinem Kontobereich.', '1 Jahr'],
    ];
    if ($woo) $rows[] = ['woocommerce_items_in_cart, woocommerce_cart_hash, wp_woocommerce_session_…', 'Merkt sich deinen Warenkorb im Shop.', '2 Tage, angemeldet 7 Tage'];
    if (function_exists('mycred')) $rows[] = ['mycred_site_visit und ein Cookie mit zufällig wirkendem Namen', 'Verhindert, dass dir der tägliche Besuchsbonus doppelt gutgeschrieben wird (nur angemeldet).', '1 Tag'];
    $rows[] = ['sw_werber', 'Speichert den Werbecode, wenn du über den Einladungslink eines Freundes kommst.', '30 Tage'];
    $rows[] = ['sw_vorschau', 'Nur für Betreiber und Tester: zeigt neue Funktionen vorab.', '30 Tage'];
    if (function_exists('sw_sw_on') && sw_sw_on('festaktionen')) $rows[] = ['sw_fa_saures', 'Fest-Aktion „Süßes oder Saures“: merkt sich einen Streich.', '1 Stunde'];
    if ($attrib) $rows[] = ['sbjs_…', 'WooCommerce: woher dein Besuch kam (siehe „Ruhmespunkte, Shop und Spielpost“).', 'wenige Minuten bzw. 30 Minuten Sitzung'];
    $h .= '<h2 id="ds-cookies">' . $sec['cookies'] . '</h2>'
        . '<p>Cookies sind kleine Textdateien, die dein Browser speichert. Wir setzen keine Cookies von Werbe- oder Analysediensten. '
        . ($attrib ? 'Bis auf die kurzlebigen WooCommerce-Cookies <code>sbjs_…</code> (siehe unten) sind alle Cookies für die jeweilige Funktion nötig '
            : 'Alle Cookies sind für die jeweilige Funktion nötig; ein Einwilligungs-Banner brauchen wir dafür nicht ')
        . '(§ 25 Abs. 2 Nr. 2 TDDDG, Art. 6 Abs. 1 lit. b und f DSGVO).</p>'
        . sw_ds_table(['Cookie', 'Wozu', 'Wie lange'], $rows)
        . '<p>Außerdem merkt sich die Website ein paar Einstellungen im Speicher deines Browsers (localStorage). '
        . 'Diese Werte bleiben auf deinem Gerät und werden nicht an uns geschickt:</p>'
        . sw_ds_table(['Eintrag', 'Wozu', 'Wie lange'], [
            ['sw-fx', 'Ob die Fest-Effekte (z. B. Schnee oder Feuerwerk) an oder aus sind.', 'bis du ihn im Browser löschst'],
            ['sw-livemap-map', 'Welchen Kontinent du zuletzt auf der Weltkarte angesehen hast.', 'bis du ihn im Browser löschst'],
            ['sw-3d', 'Ob 3D-Modelle auf Charakterseiten gleich geladen werden sollen.', 'bis du ihn im Browser löschst'],
        ] + ($srOn ? [['Schankraum (Adresse /schankraum/)', 'Deine Chat-Anmeldung und Einstellungen des Chats (z. B. Aussehen, Mikrofon) sowie zwischengespeicherte Nachrichten, damit der Chat schnell lädt.', 'bis du dich im Chat abmeldest oder die Daten im Browser löschst']] : []))
        . '<p>Du kannst Cookies und Website-Daten jederzeit in deinem Browser löschen. Ohne die Anmelde-Cookies kannst du dich aber nicht anmelden.</p>';

    // 5 Konto
    $h .= '<h2 id="ds-konto">' . $sec['konto'] . '</h2>'
        . '<p>Wenn du dich registrierst, speichern wir deinen <strong>Benutzernamen</strong>, deine <strong>E-Mail-Adresse</strong> und dein <strong>Passwort</strong> '
        . '(nur verschlüsselt als sogenannter Hash, wir können es nicht lesen). Gleichzeitig legt die Website automatisch deinen <strong>Spiel-Account</strong> '
        . 'mit demselben Namen, Passwort und derselben E-Mail-Adresse auf dem Spielserver an. Damit meldest du dich im Spiel an.</p>'
        . '<p>In deinem Kontobereich siehst und verwaltest du deine Charaktere (z. B. „Charakter befreien“ oder „Post zurückholen“). '
        . 'Rechtsgrundlage ist die Nutzung des Servers, die du mit der Registrierung beginnst (Art. 6 Abs. 1 lit. b DSGVO).</p>'
        . '<p>Wir schicken dir keine Werbe-E-Mails. Deine E-Mail-Adresse nutzen wir nur, wenn es um dein Konto geht.</p>';

    // 6 Spiel
    $h .= '<h2 id="ds-spiel">' . $sec['spiel'] . '</h2>'
        . '<p>Wenn du spielst, speichert der Spielserver, was zum Spielen gehört: deine Charaktere mit Stufe, Ausrüstung, Erfolgen, Gilde, Post und Spielzeit. '
        . 'Zu deinem Spiel-Account speichert er außerdem die IP-Adresse und den Zeitpunkt deiner letzten Anmeldung, die Zahl fehlgeschlagener Anmeldungen '
        . 'sowie gegebenenfalls Stummschaltungen oder Sperren. Das brauchen wir, um Missbrauch zu erkennen und die Serverregeln durchzusetzen '
        . '(Art. 6 Abs. 1 lit. b und f DSGVO).</p>'
        . '<p><strong>Gespräche mit den Bots:</strong> Viele Bots antworten mit Hilfe einer KI. Wenn du einem Bot etwas schreibst (flüstern, sagen, Gruppen-Chat), '
        . 'gehen deine Nachricht, der Name deines Charakters und Angaben aus dem Spiel (z. B. Stufe, Klasse, Gilde, Gruppe, Ort und der bisherige Gesprächsverlauf) an den KI-Dienst OpenRouter '
        . '(siehe unten), damit der Bot antworten kann. Gesprächsverläufe und „Erinnerungen“ der Bots speichern wir in der Spieldatenbank, '
        . 'damit sich die Bots später an dich erinnern. Wenn du das nicht möchtest, schreib den Bots einfach nichts – oder bitte uns, die Verläufe zu löschen.</p>'
        . '<p>Den Sprachchat im Spiel leitet der Server an die Mitglieder deiner Gruppe weiter.</p>';

    // 6a Schankraum (SW-749)
    if ($srOn) {
        $hueterOn = get_option('sw_srh_an', 'aus') === 'an' && (!function_exists('sw_system_an') || sw_system_an('hueter'));
        $bilderOn = (bool) get_option('sw_srb_an', false);
        $h .= '<h2 id="ds-schankraum">' . $sec['schankraum'] . '</h2>'
            . '<p>Der Schankraum ist unser Chat unter <code>/schankraum/</code>. Er beruht auf der freien Software Stoat und läuft vollständig auf unserem eigenen Server; '
            . 'Nachrichten, Bilder und Dateien liegen nur dort. Du meldest dich mit deinem Website-Konto an. Dafür übergibt die Website dem Chat deine Konto-Nummer, '
            . 'deinen Anzeigenamen, deine Rolle (Spieler oder Spielleitung), die Fraktion und die Gilden deines Haupt-Charakters sowie dessen Profilbild. '
            . 'Deine E-Mail-Adresse und dein Passwort bekommt der Chat nicht.</p>'
            . '<ul>'
            . '<li><strong>Nachrichten und Dateien:</strong> Was du in einen Kanal schreibst oder hochlädst, sehen alle, die diesen Kanal sehen dürfen (Fraktions- und Gildenkanäle nur die jeweilige Fraktion bzw. Gilde). '
            . 'Direktnachrichten sehen nur du und der Empfänger. Hochgeladene Dateien prüft unser Server automatisch auf Viren. Eigene Nachrichten kannst du jederzeit bearbeiten oder löschen.</li>'
            . '<li><strong>Linkvorschau:</strong> Schreibst du einen Link, ruft unser Server die Seite auf, um eine Vorschau zu zeigen. Die fremde Seite sieht dabei nur unseren Server, nicht dich.</li>'
            . '<li><strong>Sprach- und Videochat:</strong> Ton und Bild laufen über unseren Server zu den anderen im selben Sprachkanal. Wir zeichnen nichts auf.</li>'
            . '<li><strong>Verbindung zum Spiel:</strong> Ist sie eingeschaltet, erscheinen Gildenchat und die Fraktionskanäle aus dem Spiel im Schankraum und umgekehrt, jeweils mit dem Namen deines Charakters. '
            . 'Bist du im Spiel, zeigt der Chat bei deinem Namen „Im Spiel: Charaktername (Stufe)“ – nie, wo du gerade bist. '
            . 'Mit <code>.sr</code> im Spiel und Direktnachrichten im Chat könnt ihr euch zwischen Spiel und Chat Nachrichten schicken.</li>'
            . '<li><strong>Gebietschat und Handel:</strong> Ist er eingeschaltet, erscheint, was du im Spiel in die Kanäle „Allgemein“ und „Handel“ schreibst, '
            . 'im Schankraum – mit dem Namen deines Charakters und dem Gebiet des Kanals. Lesen können das nur angemeldete Mitglieder mit Zugang zum Schankraum '
            . 'und nur aus deiner eigenen Fraktion; die Zeilen bleiben höchstens einen Tag gespeichert. Was du im Fenster in einen Gebietschat schreibst, geht unter '
            . 'dem Namen deines Hauptcharakters ins Spiel.</li>'
            . '<li><strong>Flüstern an Bots:</strong> Flüsterst du über die Website einem Bot zu, geschieht das als dein Hauptcharakter. '
            . 'Das Gespräch (deine Zeilen und die Antworten) bewahren wir höchstens sieben Tage auf, damit du es im Fenster wiederfindest.</li>'
            . '<li><strong>Benachrichtigungen:</strong> Hast du den Schankraum schon einmal benutzt, schreibt dir der Systemnutzer „Silberwacht“ dort eine Direktnachricht, '
            . 'wenn es etwas Neues für dich gibt (Erwähnung oder Antwort in der Taverne, Antwort eines Bots auf deinen Brief, Antwort auf dein Ticket, Wochenaufgabe kurz vor dem Verfall). '
            . 'Jede Art kannst du in „Mein Silberwacht“ abschalten. Wir merken uns dafür nur, worüber wir dich schon benachrichtigt haben (höchstens sieben Tage).</li>'
            . '<li><strong>Befehle:</strong> <code>/wer</code> zeigt dir, wer im Spiel ist (Charaktername und Stufe, ohne Ort). '
            . 'Mit <code>/bug</code> legst du eine Meldung auf unserem Arbeitsbrett an; sie enthält deinen Text, deinen Chat-Namen und den Kanal und ist für die Spielleitung sichtbar.</li>'
            . ($hueterOn ? '<li><strong>Hüter (KI-Spieler):</strong> In den offenen Kanälen der Kategorie „Schankraum“ schreiben auch KI-gesteuerte Mitspieler mit. Damit sie antworten können, '
                . 'schickt unser Server die letzten Nachrichten dieses Kanals mit den Chat-Namen an den KI-Dienst OpenRouter (siehe unten). Gilden-, Fraktions- und Spielleitungskanäle und Direktnachrichten gehören nicht dazu.</li>' : '')
            . ($bilderOn ? '<li><strong>Bilder:</strong> Bilder, die du in den Chat stellst, prüft eine KI über OpenRouter auf verbotene Inhalte. Unpassende Bilder werden entfernt; '
                . 'passende können mit einer Beschreibung in unser Bildarchiv auf der Website kommen – mit deinem Namen nur, wenn du das in deinem Konto erlaubt hast, sonst als „Ein Abenteurer“.</li>' : '')
            . '<li><strong>Bilder aus Links:</strong> Bilder, Videos und GIFs, die über einen Link in den Chat kommen (z. B. von Tenor oder Giphy), lädt dein Browser über unseren Server, '
            . 'nie direkt beim fremden Anbieter. Eine GIF-Suche bei fremden Diensten gibt es im Schankraum nicht.</li>'
            . '<li><strong>Benachrichtigungen:</strong> Erlaubst du sie, stellt dein Browser sie über den Push-Dienst seines Herstellers zu (z. B. Google, Mozilla oder Apple). '
            . 'Der Inhalt ist dabei verschlüsselt; der Dienst erfährt nur, dass eine Benachrichtigung kommt.</li>'
            . '</ul>'
            . '<p>Rechtsgrundlage ist die Nutzung des Chats, die du mit der Anmeldung beginnst (Art. 6 Abs. 1 lit. b DSGVO), für die Virenprüfung, Bildprüfung und Linkvorschau '
            . 'unser berechtigtes Interesse an einem sicheren Chat (Art. 6 Abs. 1 lit. f DSGVO).</p>';
    }

    // 7 Ruhm / Shop
    $h .= '<h2 id="ds-ruhm">' . $sec['ruhm'] . '</h2>'
        . '<p>Ruhmespunkte sind eine reine Spielwährung. Du kannst sie nicht kaufen und nicht auszahlen lassen. '
        . 'Damit wir sie gutschreiben können, liest die Website aus dem Spiel, wie lange und an welchen Tagen deine Charaktere online waren, '
        . 'welche Stufen und Erfolge sie erreicht, welche Bosse und seltenen Gegner sie besiegt' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? ' und an welchen Belagerungen sie teilgenommen' : '') . ' haben. '
        . 'Jede Gutschrift und Abbuchung steht in deinem Punkte-Verlauf, den nur du und wir sehen.</p>'
        . '<p>Wenn du im Shop etwas eintauschst, speichern wir eine Bestellung: Bestellnummer, Datum, Artikel, Preis in Ruhmespunkten, deine E-Mail-Adresse, '
        . 'den Charakter, der die Ware bekommen soll, und deine optionale Nachricht. Gegenstände schickt der Server per <strong>Spielpost</strong> an diesen Charakter; '
        . 'Charakter-Dienste werden beim nächsten Einloggen ausgeführt. Bankdaten oder andere Zahlungsdaten fragen wir nie ab '
        . '(Art. 6 Abs. 1 lit. b DSGVO).</p>'
        . ($attrib ? '<p>Unser Shop-System WooCommerce merkt sich außerdem während deines Besuchs mit kurzlebigen Cookies (<code>sbjs_…</code>), '
            . 'woher du gekommen bist (z. B. direkt oder über einen Link), welches Gerät und welchen Browser du nutzt und wie viele Seiten du angesehen hast. '
            . 'Kaufst du etwas, wird das zusammen mit der Bestellung gespeichert. Diese Angaben bleiben auf unserem Server und gehen an niemanden weiter.</p>' : '');

    // 8 Werben
    $h .= '<h2 id="ds-werben">' . $sec['werben'] . '</h2>'
        . '<p>Lädt dich ein Freund mit seinem Link ein, speichert dein Browser seinen Werbecode für 30 Tage im Cookie <code>sw_werber</code>. '
        . 'Registrierst du dich, vermerken wir an deinem Konto, wer dich geworben hat. Erreicht einer deiner Charaktere Stufe 20, bekommt ihr beide Ruhmespunkte; '
        . 'dein Freund sieht dabei in seinem Punkte-Verlauf deinen Anzeigenamen und dass du Stufe 20 erreicht hast. Mehr erfährt er nicht.</p>';

    // 9 Öffentlich
    $h .= '<h2 id="ds-oeffentlich">' . $sec['oeffentlich'] . '</h2>'
        . '<p>Weltkarte, Chronik, Auktionshaus, Charakter- und Gildenseiten, Kalender, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Stadtwache ' : '') . 'und Zeitung zeigen das Leben auf dem Server. '
        . 'Mit Namen, Position oder Werten erscheinen dort nur die <strong>Bots</strong>. Echte Spieler zeigen wir nicht auf der Karte; '
        . 'in Meldungen heißen sie nur „ein Abenteurer“' . ($zNamen ? ' – mit einer Ausnahme: <strong>die Zeitung</strong> nennt auch echte Spieler mit dem Namen ihres Charakters '
            . '(siehe unten unter „KI-Dienst“)' : '') . '. Deine eigenen Charaktere siehst du, wenn du angemeldet bist, unter „Meine Charaktere“. '
        . 'Zahlen wie „Spieler online“ sind reine Summen.</p>'
        . (sw_ds_spielerlisten() ? '<p>' . sw_ds_spielerlisten() . '</p>' : '');

    // 10 KI
    $h .= '<h2 id="ds-ki">' . $sec['ki'] . '</h2>'
        . '<p>Für die Texte und Bilder des Azeroth-Kuriers und für die Antworten der Bots nutzen wir den Dienst <strong>OpenRouter</strong> '
        . '(OpenRouter, Inc., USA). OpenRouter leitet die Anfragen an den Anbieter des jeweiligen KI-Modells weiter (derzeit Modelle von DeepSeek und Google). '
        . 'Dabei können Daten in Länder außerhalb der EU gelangen, etwa in die USA oder nach China, wo es kein gleichwertiges Datenschutzniveau geben muss.</p>'
        . '<p><strong>Zeitung:</strong> Einmal am Tag schickt die Website eine Zusammenfassung der Ereignisse im Spiel: besiegte Bosse, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Belagerungen, ' : '') . 'Stufenaufstiege, '
        . 'Auktionshaus-Preise und Auszüge aus den Tagebüchern der Bots. '
        . ($zNamen
            ? 'Echte Spieler kommen darin mit dem <strong>Namen ihres Charakters</strong> vor, wenn sie etwas erlebt haben, das eine Meldung wert ist '
                . '(z. B. Stufenaufstiege, Siege, Niederlagen, Reisen, Angebote im Auktionshaus); dafür gehen Charaktername, Volk, Klasse, Stufe, Gilde und diese Ereignisse '
                . 'auch an OpenRouter. Die fertige Ausgabe ist öffentlich. Neue Spieler stellt der Azeroth-Build am Tag nach ihrem ersten Charakter kurz vor (Charaktername, Volk, Klasse, Stufe, Gebiet); '
                . 'das schaltest du unter „Mein Silberwacht“ → „Meine Charaktere“ ab. Wer gar nicht in der Zeitung stehen möchte, schreibt uns – dann lassen wir sein Konto dort weg. '
            : 'Echte Spieler stehen darin nur als „ein Abenteurer“. '
                . 'In einem Tagebuch kann allerdings ein Bot den Namen eines Charakters erwähnen, mit dem er unterwegs war. ')
        . 'Konten, E-Mail- und IP-Adressen werden nie übermittelt. Die Anfrage stellt unser Server, nicht dein Browser.</p>'
        . '<p><strong>Bots im Spiel:</strong> Was dabei übermittelt wird, steht oben unter „Im Spiel“.' . ($srOn ? ' Für den Chat steht es unter „Schankraum (Chat)“.' : '') . '</p>'
        . '<p>Rechtsgrundlage ist unser berechtigtes Interesse an einer lebendigen Spielwelt (Art. 6 Abs. 1 lit. f DSGVO).</p>';

    if ($neu) {
        $h .= '<h2 id="ds-neu">' . $sec['neu'] . '</h2><ul>';
        foreach ($neu as $n) $h .= '<li>' . $n . '</li>';
        $h .= '</ul>';
    }

    // 11 Extern
    $h .= '<h2 id="ds-extern">' . $sec['extern'] . '</h2><ul>'
        . '<li>Schriftarten liegen auf unserem Server; es werden keine Google Fonts geladen.</li>'
        . '<li>3D-Modelle der Charaktere holt unser Server einmal bei Wowhead und speichert sie. Dein Browser lädt sie nur von uns; Wowhead erfährt deine IP-Adresse nicht.</li>'
        . '<li>Im Shop verlinken wir Gegenstände auf eine fremde Datenbank-Seite. Erst wenn du so einen Link anklickst, verbindet sich dein Browser mit dieser Seite; dort gilt deren Datenschutzerklärung.</li>';
    if ($emoji) {
        $h .= '<li>Kann dein Browser bestimmte Emojis nicht selbst anzeigen, lädt WordPress die Emoji-Grafiken von einem Server von WordPress.org (s.w.org). '
            . 'Dabei wird deine IP-Adresse übermittelt. Aktuelle Browser brauchen das fast nie.</li>';
    }
    if ($avatars) {
        $h .= '<li>Bist du angemeldet, zeigt WordPress dein Profilbild über den Dienst Gravatar (Automattic Inc., USA). '
            . 'Dein Browser lädt es von gravatar.com; dabei werden deine IP-Adresse und ein verschlüsselter Wert (Hash) deiner E-Mail-Adresse übermittelt.</li>';
    }
    $h .= '</ul>';

    // 12 Dauer
    $h .= '<h2 id="ds-dauer">' . $sec['dauer'] . '</h2><ul>'
        . '<li><strong>Server-Protokolle:</strong> nur so lange, wie wir sie zur Fehlersuche brauchen. Sie werden gelöscht, wenn der Webserver aktualisiert oder neu aufgesetzt wird.</li>'
        . '<li><strong>Konto, Spiel-Account und Charaktere:</strong> bis du dein Konto löschen lässt oder wir den Server einstellen.</li>'
        . '<li><strong>Bestellungen und Punkte-Verlauf:</strong> solange dein Konto besteht. Da kein Geld fließt, gibt es keine steuerlichen Aufbewahrungspflichten.</li>'
        . '<li><strong>Gesprächsverläufe der Bots:</strong> solange der Charakter besteht oder bis du die Löschung verlangst.</li>'
        . ($srOn ? '<li><strong>Schankraum:</strong> Nachrichten und Dateien, bis du sie löschst oder dein Konto gelöscht wird. Die Zwischenablage für die Verbindung zum Spiel und für die KI-Mitspieler '
            . 'hält nur die letzten paar tausend Nachrichten im Arbeitsspeicher und ist nach einem Neustart leer. Gefundene unpassende Bilder vermerken wir ohne Bilddaten 30 Tage.</li>' : '')
        . '<li><strong>Cookies:</strong> siehe Tabelle oben.</li>'
        . '</ul><p>Willst du dein Konto löschen lassen, schreib uns an ' . $mail . '. Wir löschen dann Website-Konto, Spiel-Account und Charaktere' . ($srOn ? ' sowie dein Chat-Konto im Schankraum' : '') . '.</p>';

    // 13 Rechte
    $h .= '<h2 id="ds-rechte">' . $sec['rechte'] . '</h2>'
        . '<p>Du hast jederzeit das Recht auf</p><ul>'
        . '<li><strong>Auskunft</strong>, welche Daten wir über dich gespeichert haben (Art. 15 DSGVO),</li>'
        . '<li><strong>Berichtigung</strong> falscher Daten (Art. 16 DSGVO),</li>'
        . '<li><strong>Löschung</strong> deiner Daten (Art. 17 DSGVO),</li>'
        . '<li><strong>Einschränkung</strong> der Verarbeitung (Art. 18 DSGVO),</li>'
        . '<li><strong>Datenübertragbarkeit</strong>, also eine Kopie deiner Daten in einem gängigen Format (Art. 20 DSGVO),</li>'
        . '<li><strong>Widerspruch</strong> gegen Verarbeitungen, die auf unserem berechtigten Interesse beruhen (Art. 21 DSGVO).</li>'
        . '</ul><p>Eine kurze E-Mail an ' . $mail . ' genügt. Wir antworten so schnell wie möglich, spätestens innerhalb eines Monats.</p>'
        . '<p>Außerdem kannst du dich bei einer <strong>Datenschutz-Aufsichtsbehörde</strong> beschweren (Art. 77 DSGVO), '
        . 'zum Beispiel bei der Behörde des Bundeslandes, in dem du wohnst.</p>'
        . ($regOn ? '<p>Wie man sich auf dem Server verhält, steht in den <a href="' . esc_url(home_url('/regeln/')) . '">Serverregeln</a>.</p>' : '');

    $h .= '<p class="sw-pf-stand">Stand: Dezember 2026. Wenn sich an der Website etwas ändert, passen wir diese Erklärung an.</p>';
    return $h . '</div>';
});
