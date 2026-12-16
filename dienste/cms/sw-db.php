<?php
/**
 * Plugin Name: Silberwacht DB-Zugang
 * Description: sw_db_passwort(): Passwort des CMS-Datenbankbenutzers. Es kommt aus der Datei, die init bereitstellt (WORDPRESS_DB_PASSWORD_FILE);
 *              eine Umgebungsvariable WORDPRESS_DB_PASSWORD gibt es nicht mehr (das offizielle Image verträgt beides nicht nebeneinander).
 */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

function sw_db_passwort(): string {
    static $p = null;
    if ($p === null) {
        $f = (string) getenv('WORDPRESS_DB_PASSWORD_FILE');
        $p = ($f !== '' && is_readable($f)) ? rtrim((string) file_get_contents($f), "\r\n") : (string) getenv('WORDPRESS_DB_PASSWORD');
    }
    return $p;
}
