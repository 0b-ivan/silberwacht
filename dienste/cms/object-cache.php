<?php
/**
 * Plugin Name: Redis Object Cache Drop-In (Silberwacht-Vorbau)
 * Plugin URI: https://wordpress.org/plugins/redis-cache/
 * Description: Liest die Redis-Einstellungen aus der Umgebung und lädt dann den Drop-in des Plugins.
 * Version: 3.1.1
 *
 * (Plugin URI wie beim Original, damit „wp redis status“ den Vorbau als gültig erkennt; das automatische
 * Ersetzen des Drop-ins ist mit WP_REDIS_DISABLE_DROPIN_AUTOUPDATE abgeschaltet.)
 *
 * SW-668: Drop-in für den Redis-Objekt-Cache (init.sh kopiert diese Datei bei jedem Start nach wp-content/).
 *
 * Eigener Vorbau vor dem Drop-in des Plugins „Redis Object Cache“ (wp-content/plugins/redis-cache):
 * die Einstellungen kommen aus der Container-Umgebung (compose.yaml), damit php-fpm, der Cron-Takt in init.sh
 * und jedes `docker exec … wp` dieselben Werte sehen. WORDPRESS_CONFIG_EXTRA reicht dafür nicht: init.sh setzt
 * es nur für seine eigenen Kindprozesse.
 *
 * SW_REDIS_HOST leer → kein Redis, WordPress nutzt seinen eigenen Cache und speichert Transients wieder in MariaDB.
 *
 * Redis nicht erreichbar → derselbe Weg wie „leer“: Das Plugin selbst würde seit 3.1 die Seite mit „Error establishing
 * a Redis connection“ abbrechen (kein WP_REDIS_GRACEFUL mehr). Darum prüft dieser Vorbau vorher kurz die Verbindung
 * (0,25 s) und merkt sich den Ausfall in /tmp/sw-redis-ausfall. Während des Ausfalls gehen Optionen und Transients
 * in MariaDB; der erste Aufruf mit Redis danach leert den Redis-Teil cms:* einmal, sonst lieferte Redis den Stand von
 * vor dem Ausfall (z. B. alte Optionen) bis zu WP_REDIS_MAXTTL weiter aus.
 */
$sw_redis_host = getenv('SW_REDIS_HOST');
if (!$sw_redis_host || !is_file(WP_CONTENT_DIR . '/plugins/redis-cache/includes/object-cache.php') || !extension_loaded('redis')) {
    return;   // ohne wp_cache_init() lädt WordPress seinen eingebauten Cache
}
$sw_redis_port   = (int) (getenv('SW_REDIS_PORT') ?: 6379);
$sw_redis_ausfall = '/tmp/sw-redis-ausfall';
$sw_redis_sock   = @fsockopen($sw_redis_host, $sw_redis_port, $sw_en, $sw_es, 0.25);
if ($sw_redis_sock) {   // PING statt nur Verbindung: ein hängender Redis nimmt Verbindungen an, antwortet aber nicht
    stream_set_timeout($sw_redis_sock, 0, 250000);
    if (@fwrite($sw_redis_sock, "PING\r\n") === false || strncmp((string) @fgets($sw_redis_sock, 64), '+PONG', 5) !== 0) {
        fclose($sw_redis_sock);
        $sw_redis_sock = false;
        $sw_es = $sw_es ?: 'keine Antwort auf PING';
    }
}
if (!$sw_redis_sock) {
    if (!is_file($sw_redis_ausfall)) {
        error_log("[sw] Redis $sw_redis_host:$sw_redis_port nicht erreichbar ($sw_es) – Website nutzt MariaDB, bis Redis zurück ist");
    }
    @touch($sw_redis_ausfall);
    @chmod($sw_redis_ausfall, 0666);
    unset($sw_redis_host, $sw_redis_port, $sw_redis_ausfall, $sw_redis_sock, $sw_en, $sw_es);
    return;
}
fclose($sw_redis_sock);
if (is_file($sw_redis_ausfall) && function_exists('add_action')) {
    // Nach einem Ausfall einmal leeren – erst wenn der Cache steht (wp_cache_init läuft nach diesem Drop-in)
    add_action('muplugins_loaded', static function () use ($sw_redis_ausfall) {
        if (is_file($sw_redis_ausfall) && @unlink($sw_redis_ausfall)) {   // unlink gewinnt nur ein Prozess
            wp_cache_flush();
            error_log('[sw] Redis wieder erreichbar – Redis-Teil cms:* nach dem Ausfall geleert');
        }
    }, PHP_INT_MIN);
}
defined('WP_REDIS_HOST')           || define('WP_REDIS_HOST', $sw_redis_host);
defined('WP_REDIS_PORT')           || define('WP_REDIS_PORT', $sw_redis_port);
defined('WP_REDIS_DATABASE')       || define('WP_REDIS_DATABASE', (int) (getenv('SW_REDIS_DB') ?: 0));
defined('WP_REDIS_PREFIX')         || define('WP_REDIS_PREFIX', getenv('WP_REDIS_PREFIX') ?: 'cms:');
defined('WP_REDIS_SELECTIVE_FLUSH') || define('WP_REDIS_SELECTIVE_FLUSH', true);   // flush löscht nur cms:*, später teilen sich Website und Welt den Redis (SW-669)
defined('WP_REDIS_TIMEOUT')        || define('WP_REDIS_TIMEOUT', 1);
defined('WP_REDIS_READ_TIMEOUT')   || define('WP_REDIS_READ_TIMEOUT', 1);
defined('WP_REDIS_MAXTTL')         || define('WP_REDIS_MAXTTL', 7 * 86400);   // auch Einträge ohne Ablauf verfallen nach einer Woche
foreach (['WP_REDIS_DISABLE_DROPIN_AUTOUPDATE', 'WP_REDIS_DISABLE_DROPIN_CHECK', 'WP_REDIS_DISABLE_BANNERS',
          'WP_REDIS_DISABLE_DROPIN_BANNERS', 'WP_REDIS_DISABLE_COMMENT', 'WP_REDIS_DISABLE_METRICS', 'WP_REDIS_DISABLE_ADMINBAR'] as $sw_k) {
    defined($sw_k) || define($sw_k, true);
}
unset($sw_redis_host, $sw_redis_port, $sw_redis_ausfall, $sw_redis_sock, $sw_en, $sw_es, $sw_k);
require WP_CONTENT_DIR . '/plugins/redis-cache/includes/object-cache.php';
