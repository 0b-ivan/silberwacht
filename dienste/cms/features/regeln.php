<?php
/**
 * Silberwacht – Funktion „regeln“: Shortcode [sw_regeln] (Seite /regeln/), Serverregeln als nummerierte Karten.
 * Kontakt-E-Mail aus der Impressum-Option sw_imp_email (fehlt sie: Platzhalter bzw. Link aufs Impressum).
 * Entscheidung offen für den Betreiber: Multiboxing „höchstens 3 Accounts gleichzeitig“ (SW_RG_MULTIBOX).
 */
defined('ABSPATH') || exit;

const SW_RG_MULTIBOX = 3;

// ---------------------------------------------------------------- Gemeinsame Helfer der Pflicht-Seiten (auch in impressum/datenschutz/werkstatt)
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
    if (sw_sw_on('regeln')) $l[30] = ['Serverregeln', home_url('/regeln/')];
    return $l;
});

add_action('wp_enqueue_scripts', function () {
    if (is_page('regeln') && sw_sw_on('regeln')) sw_pf_enqueue();
});

function sw_rg_contact(): string {
    $v = trim((string) get_option('sw_imp_email', ''));
    if ($v !== '') {
        $e = antispambot($v);
        return '<a href="mailto:' . $e . '">' . $e . '</a>';
    }
    if (function_exists('sw_sw_on') && sw_sw_on('impressum') && !current_user_can('manage_options')) {
        return 'die Adresse im <a href="' . esc_url(home_url('/impressum/')) . '">Impressum</a>';
    }
    if (!current_user_can('manage_options')) return 'die Spielleitung per Ticket im Spiel';
    return '<mark class="sw-pf-ph">[E-Mail]</mark>';
}

// ---------------------------------------------------------------- Shortcode
add_shortcode('sw_regeln', function () {
    $site = esc_html(get_bloginfo('name') ?: 'Silberwacht');
    $mb = (int) SW_RG_MULTIBOX;
    $priv = function_exists('sw_sw_on') && sw_sw_on('datenschutz')
        ? ' (mehr dazu in der <a href="' . esc_url(home_url('/datenschutz/')) . '#ds-spiel">Datenschutzerklärung</a>)' : '';

    $rules = [
        ['Umgangston', '',
            '<p>Sei freundlich – zu allen. Hinter jedem echten Charakter sitzt ein Mensch, der Spaß haben will.</p><ul>'
            . '<li>Keine Beleidigungen, Drohungen oder Belästigung.</li>'
            . '<li>Keine Hetze und keine Witze auf Kosten von Herkunft, Religion, Geschlecht oder sexueller Orientierung.</li>'
            . '<li>Kein Spam und keine Werbung für andere Server.</li>'
            . '<li>Streit klärt ihr per Flüstern – oder ihr nutzt einfach <code>/ignorieren</code>.</li></ul>'],
        ['Namen', '',
            '<p>Charakter- und Gildennamen sollen in die Welt passen.</p><ul>'
            . '<li>Keine beleidigenden, anstößigen oder politischen Namen.</li>'
            . '<li>Keine Namen echter Personen und keine großen Figuren aus der Geschichte von Warcraft (Thrall, Arthas, Jaina …).</li>'
            . '<li>Unpassende Namen ändern wir. Du darfst dir dann einen neuen aussuchen.</li></ul>'],
        ['Fehler melden statt ausnutzen', '',
            '<p>Du hast einen Fehler gefunden, der Gold, Gegenstände oder Erfahrung bringt, oder kommst an Orte, die nicht erreichbar sein sollten? '
            . '<strong>Bitte melde ihn</strong>, statt ihn zu nutzen.</p>'
            . '<p>Wer Fehler absichtlich ausnutzt (z. B. Gegenstände verdoppeln, Bosse aus der Wand angreifen), verliert die so gewonnenen Vorteile und riskiert eine Sperre.</p>'],
        ['Cheats und fremde Programme', '',
            '<p>Verboten sind Cheats und Programme, die dir einen unfairen Vorteil verschaffen: Speed- und Teleport-Hacks, Speicher-Editoren, '
            . 'Bot-Programme und alles, was ohne dich spielt.</p>'
            . '<p>Erlaubt sind ganz normale Addons für die Benutzeroberfläche.</p>'
            . '<p>Die <strong>Bots von ' . $site . '</strong> sind gewollt. Sie gehören zum Server und beleben die Welt – damit sind keine fremden Bot-Programme gemeint.</p>'],
        ['Multiboxing', '',
            '<p>Mehrere Accounts gleichzeitig zu spielen ist erlaubt – mit <strong>höchstens ' . $mb . ' Accounts</strong> zur selben Zeit.</p>'
            . '<p>Jeden Account steuerst du selbst; Programme, die für dich spielen, sind auch hier tabu. '
            . 'Bots, die du über das Bot-System des Servers in deine Gruppe holst, zählen nicht mit.</p>'],
        ['Kein Handel gegen Echtgeld', '',
            '<p>Gold, Gegenstände, Charaktere oder Accounts gegen echtes Geld oder andere Gegenleistungen außerhalb des Spiels zu kaufen oder zu verkaufen ist verboten.</p>'
            . '<p>Auch Betrug beim Handeln im Spiel ist nicht erlaubt. Und: Gib dein Passwort niemandem – auch keinem, der sich als Spielleiter ausgibt.</p>'],
        ['Umgang mit den Bots', '',
            '<p>Die Bots sind deine Mitspieler. Behandle sie fair:</p><ul>'
            . '<li>Lock sie nicht absichtlich in den Tod und quäle sie nicht als Zeitvertreib.</li>'
            . '<li>Nutz keine Fehler im Verhalten der Bots aus, um an Gold, Gegenstände oder Ruhmespunkte zu kommen.</li>'
            . '<li>Versuch nicht, den KI-Bots anstößige Inhalte zu entlocken. Gespräche mit ihnen verarbeitet eine KI' . $priv . '.</li></ul>'],
        ['Shop und Ruhmespunkte', '',
            '<p>Ruhmespunkte sind eine Spielwährung. Du verdienst sie im Spiel und kannst sie <strong>nicht mit echtem Geld kaufen</strong> oder auszahlen lassen.</p><ul>'
            . '<li>Wer Ruhmespunkte über Fehler oder Regelverstöße erschleicht, verliert sie wieder.</li>'
            . '<li>Wirst du wegen eines Regelverstoßes gesperrt, gibt es <strong>keine Erstattung</strong> von Punkten oder eingetauschten Waren.</li>'
            . '<li>' . $site . ' ist ein Hobby-Projekt. Angebote im Shop und der Server selbst können sich jederzeit ändern.</li></ul>'],
        ['Strafen', 'is-strafen is-wide',
            '<p>Wir entscheiden mit Augenmaß und im Einzelfall. In der Regel gehen wir so vor:</p>'
            . '<ol class="sw-pf-steps"><li>Verwarnung</li><li>Stummschaltung</li><li>zeitweise Sperre</li><li>dauerhafte Sperre</li></ol>'
            . '<p>Bei schweren Verstößen – Cheats, Handel gegen Echtgeld, grobe Beleidigungen – können wir sofort sperren. '
            . 'Vorteile aus Regelverstößen nehmen wir zurück.</p>'],
        ['Kontakt', 'is-wide',
            '<p>Fragen, Fehlermeldungen oder Ärger mit jemandem?</p><ul>'
            . '<li><strong>Im Spiel:</strong> Schreib über das Hilfe-Fenster ein Ticket an die Spielleitung.</li>'
            . '<li><strong>Per E-Mail:</strong> ' . sw_rg_contact() . '</li></ul>'
            . '<p>Bitte schreib bei Meldungen dazu, wann und wo es passiert ist und welcher Charakter betroffen ist.</p>'],
    ];

    $h = '<div class="sw-pf sw-pf-rg" style="max-width:none">'
        . '<p class="sw-pf-lead">' . $site . ' soll ein gemütlicher Ort für alle sein. Die Regeln sind kurz – lies sie bitte trotzdem einmal.</p>'
        . '<ol class="sw-pf-rules">';
    foreach ($rules as [$title, $cls, $body]) {
        $h .= '<li class="sw-pf-rule' . ($cls !== '' ? ' ' . esc_attr($cls) : '') . '"><h2>' . esc_html($title) . '</h2>' . $body . '</li>';
    }
    $h .= '</ol><p class="sw-pf-stand">Wer auf ' . $site . ' spielt, hält sich an diese Regeln. Wir können sie anpassen; '
        . 'die aktuelle Fassung steht immer hier. Stand: November 2026.</p>';
    return $h . '</div>';
});
