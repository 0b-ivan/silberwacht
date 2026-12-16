<?php
/**
 * Silberwacht – Funktion „impressum“: Shortcode [sw_impressum] (Seite /impressum/).
 * Vorlage für einen privaten, nicht kommerziellen Hobby-Server. Die Angaben kommen aus den Optionen
 * sw_imp_name, sw_imp_anschrift, sw_imp_email (Pflicht) und sw_imp_telefon (freiwillig);
 * fehlen sie, erscheinen gelb markierte Platzhalter. Eintragen: wp-admin → Website-Pflege → Impressum-Angaben
 * oder  wp option update sw_imp_name "Vorname Nachname"
 */
defined('ABSPATH') || exit;

const SW_IMP_FIELDS = [
    'sw_imp_name'      => ['Vor- und Nachname', 'text', true],
    'sw_imp_anschrift' => ['Anschrift', 'textarea', true],
    'sw_imp_email'     => ['E-Mail', 'email', true],
    'sw_imp_telefon'   => ['Telefon (freiwillig)', 'text', false],
];

// ---------------------------------------------------------------- Gemeinsame Helfer der Pflicht-Seiten (auch in datenschutz/regeln/werkstatt)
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
    if (sw_sw_on('impressum')) $l[10] = ['Impressum', home_url('/impressum/')];
    return $l;
});

add_action('wp_enqueue_scripts', function () {
    if (is_page('impressum') && sw_sw_on('impressum')) sw_pf_enqueue();
});

// Auf „An“ geht das Impressum erst öffentlich, wenn alle Pflichtangaben eingetragen sind (sonst sähen Spieler gelbe Platzhalter)
add_filter('sw_sw_ready_impressum', fn() => !sw_imp_missing());
add_filter('sw_sw_waiting_impressum', fn() => sw_imp_missing() ? 'es fehlen ' . implode(', ', sw_imp_missing()) . ' (Untermenü „Impressum“)' : '');

// ---------------------------------------------------------------- Werte
function sw_imp_get(string $opt): string {
    return trim((string) get_option($opt, ''));
}

function sw_imp_ph(string $label): string {
    return '<mark class="sw-pf-ph">[' . esc_html($label) . ']</mark>';
}

/** Fehlen Pflichtangaben? Liste der Bezeichnungen. */
function sw_imp_missing(): array {
    $m = [];
    foreach (SW_IMP_FIELDS as $opt => [$label, , $req]) {
        if ($req && sw_imp_get($opt) === '') $m[] = $label;
    }
    return $m;
}

function sw_imp_val(string $opt): string {
    $v = sw_imp_get($opt);
    $label = SW_IMP_FIELDS[$opt][0] ?? $opt;
    if ($v === '') return sw_imp_ph($label);
    if ($opt === 'sw_imp_email') {
        $e = antispambot($v);
        return '<a href="mailto:' . $e . '">' . $e . '</a>';
    }
    return nl2br(esc_html($v));
}

function sw_imp_admin_hint(): string {
    if (!current_user_can('manage_options')) return '';
    $miss = sw_imp_missing();
    if (!$miss) return '';
    return '<div class="sw-pf-admin"><strong>Nur für dich als Admin:</strong> Es fehlen noch ' . esc_html(implode(', ', $miss))
        . '. Bis dahin stehen hier gelbe Platzhalter. <a href="' . esc_url(admin_url('admin.php?page=sw-imp')) . '">Angaben eintragen</a>'
        . ' (oder per WP-CLI: <code>wp option update sw_imp_name "Vorname Nachname"</code>, ebenso <code>sw_imp_anschrift</code>, <code>sw_imp_email</code>).'
        . ' Die Datenschutzerklärung und die Serverregeln nutzen dieselben Angaben.</div>';
}

// ---------------------------------------------------------------- Shortcode
add_shortcode('sw_impressum', function () {
    $name = sw_imp_val('sw_imp_name');
    $addr = sw_imp_val('sw_imp_anschrift');
    $tel = sw_imp_get('sw_imp_telefon');
    $site = esc_html(get_bloginfo('name') ?: 'Silberwacht');

    $h = '<div class="sw-pf sw-pf-imp">' . sw_imp_admin_hint();
    $h .= '<p class="sw-pf-lead">' . $site . ' ist ein privater, nicht kommerzieller Hobby-Spielserver. '
        . 'Wir verkaufen nichts, nehmen kein Geld und zeigen keine Werbung.</p>';

    $h .= '<h2>Anbieter</h2><p class="sw-muted">Angaben nach § 5 DDG und § 18 Abs. 1 MStV</p>';
    $h .= '<div class="sw-pf-box"><p><strong>' . $name . '</strong></p><p>' . $addr . '</p></div>';

    $h .= '<h2>Kontakt</h2><div class="sw-pf-box"><p>E-Mail: ' . sw_imp_val('sw_imp_email') . '</p>';
    if ($tel !== '') $h .= '<p>Telefon: ' . esc_html($tel) . '</p>';
    $h .= '</div>';

    $h .= '<h2>Verantwortlich für den Inhalt</h2><p class="sw-muted">nach § 18 Abs. 2 MStV</p>'
        . '<div class="sw-pf-box"><p><strong>' . $name . '</strong></p><p>' . $addr . '</p></div>';

    $h .= '<h2>Marken</h2><p>World of Warcraft® und Blizzard Entertainment® sind Marken oder eingetragene Marken von Blizzard Entertainment, Inc. '
        . $site . ' ist ein Fan-Projekt und steht in keiner Verbindung zu Blizzard Entertainment. '
        . 'Blizzard hat diesen Server weder genehmigt noch unterstützt. Alle Rechte an Spielinhalten, Namen und Bildern aus World of Warcraft liegen bei ihren Inhabern.</p>';

    $h .= '<h2>Technik und Inhalte</h2><ul>'
        . '<li>Der Spielserver beruht auf der freien Software AzerothCore.</li>'
        . '<li>Texte und Bilder des Azeroth-Kuriers entstehen automatisch mit KI aus Ereignissen im Spiel. Sie handeln von Figuren in der Spielwelt, nicht von echten Menschen.</li>'
        . '<li>Für Inhalte verlinkter fremder Seiten sind deren Betreiber verantwortlich. Erfahren wir von einem Rechtsverstoß auf einer verlinkten Seite, entfernen wir den Link.</li>'
        . '</ul>';

    if (function_exists('sw_sw_on') && sw_sw_on('datenschutz')) {
        $h .= '<p>Wie wir mit deinen Daten umgehen, steht in der <a href="' . esc_url(home_url('/datenschutz/')) . '">Datenschutzerklärung</a>.</p>';
    }
    return $h . '</div>';
});

// ---------------------------------------------------------------- Admin: Angaben eintragen (Untermenü von „Neue Funktionen“)
add_action('admin_menu', function () {
    add_submenu_page('sw-werkzeuge', 'Impressum-Angaben', 'Impressum-Angaben', 'manage_options', 'sw-imp', 'sw_imp_admin_page');
}, 20);

function sw_imp_admin_page(): void {
    if (!current_user_can('manage_options')) return;
    if (isset($_POST['sw_imp_save']) && check_admin_referer('sw_imp_save')) {
        foreach (SW_IMP_FIELDS as $opt => [, $type]) {
            $raw = wp_unslash((string) ($_POST[$opt] ?? ''));
            $val = $type === 'textarea' ? sanitize_textarea_field($raw) : ($type === 'email' ? sanitize_email($raw) : sanitize_text_field($raw));
            update_option($opt, $val);
        }
        echo '<div class="notice notice-success"><p>Gespeichert. Impressum, Datenschutzerklärung und Serverregeln zeigen jetzt diese Angaben.</p></div>';
    }
    echo '<div class="wrap"><h1>Impressum-Angaben</h1>'
        . '<p>Diese Angaben erscheinen im <a href="' . esc_url(home_url('/impressum/')) . '" target="_blank">Impressum</a>, '
        . 'als Verantwortlicher in der Datenschutzerklärung und als Kontakt in den Serverregeln. '
        . 'Name und Anschrift müssen ladungsfähig sein (keine Postfachadresse).</p><form method="post">';
    wp_nonce_field('sw_imp_save');
    echo '<table class="form-table"><tbody>';
    foreach (SW_IMP_FIELDS as $opt => [$label, $type]) {
        $v = sw_imp_get($opt);
        echo '<tr><th scope="row"><label for="' . esc_attr($opt) . '">' . esc_html($label) . '</label></th><td>';
        if ($type === 'textarea') {
            echo '<textarea class="large-text" rows="3" name="' . esc_attr($opt) . '" id="' . esc_attr($opt) . '" placeholder="Straße Hausnummer&#10;PLZ Ort">' . esc_textarea($v) . '</textarea>';
        } else {
            echo '<input class="regular-text" type="' . ($type === 'email' ? 'email' : 'text') . '" name="' . esc_attr($opt) . '" id="' . esc_attr($opt) . '" value="' . esc_attr($v) . '">';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    submit_button('Speichern', 'primary', 'sw_imp_save');
    echo '</form></div>';
}
