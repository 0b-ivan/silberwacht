<?php
/*
 * Plugin Name: SW Registrierung mit Passwort
 * Description: Passwortfelder im WordPress-Registrierungsformular, damit acore-cms den Spiel-Account sofort anlegt
 *              (ohne Mailserver). Ersetzt das geschlossene Plugin "Auto Login New User After Registration";
 *              acore-wp-plugins liest dafür $_POST['password1'], wenn die Option alnuar_add_password_fields gesetzt ist.
 */
defined('ABSPATH') || exit;

const SW_REG_MAX_NAME = 16; // AzerothCore: Account-Name und Passwort höchstens 16 Zeichen

add_action('register_form', function () {
    ?>
    <p>
        <label for="password1">Passwort (4–16 Zeichen, gilt auch im Spiel)</label>
        <input type="password" name="password1" id="password1" class="input" size="25" maxlength="16" autocomplete="new-password" required />
    </p>
    <p>
        <label for="password2">Passwort wiederholen</label>
        <input type="password" name="password2" id="password2" class="input" size="25" maxlength="16" autocomplete="new-password" required />
    </p>
    <?php
});

// Vor allen Prüfungen: Passwort entschlüsseln (WordPress escaped $_POST) und für acore-cms als pass1 bereitstellen,
// dessen registration_errors-Filter die AzerothCore-Regeln (Länge, erlaubte Zeichen) prüft.
add_action('register_post', function () {
    foreach (['password1', 'password2'] as $k) {
        if (isset($_POST[$k])) {
            $_POST[$k] = wp_unslash($_POST[$k]);
        }
    }
    if (isset($_POST['password1'])) {
        $_POST['pass1'] = $_POST['password1'];
    }
}, 1);

add_filter('registration_errors', function ($errors, $login) {
    $p1 = $_POST['password1'] ?? '';
    $p2 = $_POST['password2'] ?? '';
    if ($p1 === '') {
        $errors->add('pass', '<strong>Fehler</strong>: Bitte ein Passwort eingeben.');
    } elseif ($p1 !== $p2) {
        $errors->add('pass', '<strong>Fehler</strong>: Die Passwörter stimmen nicht überein.');
    }
    if (strlen($login) > SW_REG_MAX_NAME) {
        $errors->add('invalid_username', '<strong>Fehler</strong>: Der Benutzername darf höchstens 16 Zeichen haben.');
    }
    return $errors;
}, 5, 2);

// WordPress-Passwort = Spiel-Passwort. Läuft vor dem user_register-Hook von acore-cms (Priorität 10),
// der danach mit demselben Passwort den Spiel-Account per SOAP anlegt.
add_action('user_register', function ($user_id) {
    if (!empty($_POST['password1']) && did_action('register_post')) {
        wp_set_password($_POST['password1'], $user_id);
    }
}, 5);

// Direkt anmelden statt "Passwort per E-Mail festlegen"
add_action('user_register', function ($user_id) {
    if (!empty($_POST['password1']) && did_action('register_post') && !is_user_logged_in()) {
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id);
    }
}, 99);

add_filter('wp_send_new_user_notification_to_user', function ($send) {
    return did_action('register_post') && !empty($_POST['password1']) ? false : $send;
});

// Nach der Registrierung (angemeldet) nach „Mein Silberwacht“ (features/dashboard.php), sonst ins Profil;
// das versteckte redirect_to-Feld entsteht schon beim Anzeigen des Formulars
add_filter('registration_redirect', function ($redirect) {
    if ($redirect) return $redirect;
    $db = function_exists('sw_db_url') ? sw_db_url() : '';
    return $db !== '' ? $db : admin_url('profile.php');
});

// acore-cms meldet SOAP-Fehler nicht (z. B. Worldserver aus) – dann fehlt der Spiel-Account.
// Es legt ihn bei der nächsten Anmeldung auf der Website an; bis dahin einen Hinweis zeigen.
function sw_reg_game_account_exists(WP_User $user): ?bool {
    try {
        return (bool) \ACore\Manager\ACoreServices::I()->getAccountRepo()->findOneByUsername($user->user_login);
    } catch (\Throwable $e) {
        return null;
    }
}

add_action('user_register', function ($user_id) {
    if (!empty($_POST['password1']) && did_action('register_post') && class_exists('\\ACore\\Manager\\ACoreServices')) {
        if (sw_reg_game_account_exists(get_user_by('id', $user_id)) === false) {
            update_user_meta($user_id, 'sw_game_account_pending', 1);
        }
    }
}, 50);

add_action('wp_login', function ($login, $user) {
    if (get_user_meta($user->ID, 'sw_game_account_pending', true) && sw_reg_game_account_exists($user)) {
        delete_user_meta($user->ID, 'sw_game_account_pending');
    }
}, 20, 2);

add_action('admin_notices', function () {
    $user = wp_get_current_user();
    if (!$user->ID || !get_user_meta($user->ID, 'sw_game_account_pending', true)) {
        return;
    }
    if (sw_reg_game_account_exists($user)) {
        delete_user_meta($user->ID, 'sw_game_account_pending');
        return;
    }
    echo '<div class="notice notice-warning"><p><strong>Dein Spiel-Account ist noch nicht angelegt</strong> – der Spielserver war bei der Registrierung nicht erreichbar. '
       . 'Melde dich ab und wieder an, sobald der Server läuft; dann wird er mit deinem Passwort angelegt.</p></div>';
});
