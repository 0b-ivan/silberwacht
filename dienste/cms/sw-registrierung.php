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

/** Name und Passwort sind auch das Spielkonto: nur Buchstaben und Ziffern (ein Leerzeichen kappt das Konto beim Anlegen), Passwort 4–16 Zeichen. */
add_filter('registration_errors', function ($errors, $login = '') {
    if ($login !== '' && !preg_match('/^[A-Za-z0-9]{1,16}$/', (string) $login))
        $errors->add('sw_name', '<strong>Fehler</strong>: Der Name darf nur Buchstaben (ohne Umlaute) und Ziffern enthalten, höchstens 16 Zeichen, ohne Leerzeichen. Er ist auch dein Spielkonto.');
    if (isset($_POST['password1'])) {
        $pw = (string) wp_unslash($_POST['password1']);
        if (strlen($pw) < 4 || strlen($pw) > 16)
            $errors->add('sw_passwort', '<strong>Fehler</strong>: Das Passwort braucht 4 bis 16 Zeichen, es gilt auch im Spiel.');
    }
    return $errors;
}, 1, 2);

add_filter('registration_errors', function ($errors) {
    if (sw_reg_modus() !== 'einladung') return $errors;
    $c = sw_reg_norm(wp_unslash((string) ($_POST['sw_einladung'] ?? '')));
    $gueltig = array_map('sw_reg_norm', (array) get_option('sw_reg_einladungen', []));
    if ($c === '' || !in_array($c, $gueltig, true))
        $errors->add('sw_einladung', '<strong>Fehler</strong>: Der Einladungscode stimmt nicht. Frag die Person, die dich eingeladen hat.');
    return $errors;
}, 1);
