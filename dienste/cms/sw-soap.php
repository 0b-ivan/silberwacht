<?php
/**
 * Plugin Name: Silberwacht SOAP-Zugang
 * Description: sw_soap($befehl) schickt einen GM-Befehl an die Welt – über den REST-Vermittler (Dienst soap-api), sobald die
 *              Optionen sw_soap_api_url/-key gesetzt sind, sonst wie bisher über acore-cms. Wirft bei Verbindungsfehlern.
 */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

function sw_soap_einstellung(string $name, string $env): string {
    $v = function_exists('get_option') ? (string) get_option($name, '') : '';
    return $v !== '' ? $v : (string) getenv($env);
}

/** Ausgabe des Befehls als Text. Wirft RuntimeException, wenn die Welt nicht antwortet oder der Befehl abgelehnt wird. */
function sw_soap(string $befehl, int $timeout = 5): string {
    $key = sw_soap_einstellung('sw_soap_api_key', 'SW_SOAP_API_KEY');
    if ($key === '') {   // bisheriger Weg
        if (!class_exists('\ACore\Manager\ACoreServices')) throw new RuntimeException('acore-cms fehlt');
        return (string) \ACore\Manager\ACoreServices::I()->getServerSoap()->executeCommand($befehl);
    }
    $url = rtrim(sw_soap_einstellung('sw_soap_api_url', 'SW_SOAP_API_URL') ?: 'http://soap-api:8080', '/') . '/befehl';
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer $key\r\n",
        'content' => json_encode(['befehl' => $befehl], JSON_UNESCAPED_UNICODE),
    ]]);
    $roh = @file_get_contents($url, false, $ctx);
    if ($roh === false) throw new RuntimeException('Vermittler soap-api nicht erreichbar');
    $d = json_decode($roh, true);
    if (!is_array($d)) throw new RuntimeException('Vermittler antwortet unlesbar');
    if (empty($d['ok'])) throw new RuntimeException((string) ($d['fehler'] ?? 'Befehl abgelehnt'));
    return (string) ($d['ausgabe'] ?? '');
}
