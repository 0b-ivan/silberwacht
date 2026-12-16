<?php
/**
 * Registrierung nach Modus aus dem Einrichtungsassistenten (SW-2, sw-einrichtung.php):
 *   Option sw_registrierung = offen | einladung | geschlossen (fehlt sie, ändert dieses Modul nichts),
 *   sw_reg_einladungen = Liste gültiger Einladungscodes (Modus „einladung“).
 * „geschlossen“ setzt der Assistent über users_can_register = 0. Hier nur der Einladungscode im WordPress-Formular.
 * Hinweis: Die alte Registrierungsseite (Container register, Port 8092) kennt den Code nicht – sie ist nur im LAN erreichbar.
 */
defined('ABSPATH') || exit;

function sw_reg_modus(): string { return (string) get_option('sw_registrierung', ''); }
function sw_reg_norm(string $c): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)); }

add_action('register_form', function () {
    if (sw_reg_modus() !== 'einladung') return;
    $v = isset($_POST['sw_einladung']) ? sanitize_text_field(wp_unslash((string) $_POST['sw_einladung'])) : '';
    echo '<p><label for="sw_einladung">Einladungscode</label>'
        . '<input type="text" name="sw_einladung" id="sw_einladung" class="input" size="25" maxlength="32" autocomplete="off" required value="' . esc_attr($v) . '"></p>';
}, 5);

add_filter('registration_errors', function ($errors) {
    if (sw_reg_modus() !== 'einladung') return $errors;
    $c = sw_reg_norm(wp_unslash((string) ($_POST['sw_einladung'] ?? '')));
    $gueltig = array_map('sw_reg_norm', (array) get_option('sw_reg_einladungen', []));
    if ($c === '' || !in_array($c, $gueltig, true))
        $errors->add('sw_einladung', '<strong>Fehler</strong>: Der Einladungscode stimmt nicht. Frag die Person, die dich eingeladen hat.');
    return $errors;
}, 1);
