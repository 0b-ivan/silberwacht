<?php
/**
 * E-Mail über einen eigenen SMTP-Server (SW-2, Einrichtungsassistent Schritt „Dienste“).
 * Option sw_smtp = [host, port, sicherheit tls|ssl|keine, nutzer, pass (verschlüsselt), von, von_name];
 * fehlt sie, verschickt WordPress wie bisher (ändert auf Live nichts).
 *
 * Dazu die Geheimnis-Hilfen des Assistenten: sw_geheim_ver/_ent verschlüsseln mit libsodium (secretbox) und einem
 * Schlüssel aus den WordPress-Salts – damit stehen Passwörter nicht lesbar in der Datenbank oder in Sicherungen.
 */
defined('ABSPATH') || exit;

function sw_geheim_schluessel(): string {
    return sodium_crypto_generichash('sw-geheim|' . wp_salt('auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function sw_geheim_ver(string $klar): string {
    $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'sg1:' . base64_encode($n . sodium_crypto_secretbox($klar, $n, sw_geheim_schluessel()));
}

/** Entschlüsselt; '' bei falschem Format oder anderem Schlüssel (z. B. nach neuen Salts). */
function sw_geheim_ent(string $geheim): string {
    if (strncmp($geheim, 'sg1:', 4) !== 0) return '';
    $roh = base64_decode(substr($geheim, 4), true);
    if ($roh === false || strlen($roh) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
    $klar = sodium_crypto_secretbox_open(substr($roh, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($roh, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), sw_geheim_schluessel());
    return $klar === false ? '' : $klar;
}

add_action('phpmailer_init', function ($m) {
    // Testmail im Assistenten: Werte, die noch nicht gespeichert sind
    $s = $GLOBALS['sw_smtp_einmal'] ?? get_option('sw_smtp');
    if (!is_array($s) || empty($s['host'])) return;
    $m->isSMTP();
    $m->Host = (string) $s['host'];
    $m->Port = (int) ($s['port'] ?? 587);
    $m->SMTPSecure = ($s['sicherheit'] ?? 'tls') === 'keine' ? '' : (string) $s['sicherheit'];
    $m->SMTPAutoTLS = ($s['sicherheit'] ?? 'tls') !== 'keine';
    $m->SMTPAuth = (string) ($s['nutzer'] ?? '') !== '';
    if ($m->SMTPAuth) {
        $m->Username = (string) $s['nutzer'];
        $m->Password = sw_geheim_ent((string) ($s['pass'] ?? ''));
    }
    $m->Timeout = 15;
    if (!empty($s['von']) && is_email($s['von'])) {
        $m->setFrom((string) $s['von'], (string) ($s['von_name'] ?? ''), false);
        $m->Sender = (string) $s['von'];
    }
});
