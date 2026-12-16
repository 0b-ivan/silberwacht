<?php
/**
 * SW-670: Takt-Abfragen ohne WordPress (init.sh kopiert diese Datei nach /var/www/html/sw-takt.php).
 *
 * /sw-takt.php?n=status|ticker|radio liefert den Stand, den die REST-Route über sw_takt() (dienste/cms/sw-atom.php)
 * in Redis unter sw:takt:<n> abgelegt hat – ohne WordPress zu starten (~1 ms statt ~65 ms PHP je Abruf).
 *
 * Ist der Stand älter als „frisch“, schickt genau ein Abruf (Anstoß-Sperre, 5 s) per 307 an die REST-Route, die neu
 * rechnet; alle anderen bekommen bis dahin den letzten Stand. Ist er älter als 3 × frisch (Funktion abgeschaltet,
 * WordPress steht) oder fehlt Redis, gehen alle an die REST-Route – die entscheidet dann wie bisher.
 */
$wege = ['status' => '/wp-json/sw/v1/status', 'ticker' => '/wp-json/sw/v1/ticker', 'radio' => '/wp-json/sw/v1/radio',
    'karte' => '/wp-json/sw/v1/livemap', 'pos' => '/wp-json/sw/v1/livemap/pos'];
$zeit = ['status' => 'now', 'radio' => 't'];   // Felder, die jeder Abruf mit der aktuellen Zeit bekommt (wie die REST-Route)
$n = (string) ($_GET['n'] ?? '');
if (!isset($wege[$n])) {
    http_response_code(404);
    exit;
}

function sw_takt_rest(string $weg): void {
    $q = $_GET;
    unset($q['n']);
    header('Cache-Control: no-store');
    header('Location: ' . $weg . ($q ? '?' . http_build_query($q) : ''), true, 307);
    exit;
}

$host = getenv('SW_REDIS_HOST');
if (!$host || !class_exists('Redis')) sw_takt_rest($wege[$n]);
if ($n === 'pos') sw_takt_pos($host);

/**
 * SW-688: Live-Positionen der Weltkarte, jede Sekunde vom Weltserver geschrieben (mod-sw-livemap, sw_karte_redis.cpp),
 * unverändert ausgeliefert. Gäste: nur Bots. Angemeldete/GMs mit Marke aus sw_karte_pos_url() (12 h gültig, Schlüssel
 * sw:karte:geheim) – ohne gültige Marke 403, die Karte fragt dann /wp-json/sw/v1/livemap/pos.
 * Kein Stand (Welt aus, Schalter aus): {"t":0}, die Karte nimmt dann die Positionen aus dem vollen Abruf.
 */
function sw_takt_pos(string $host): void {
    $s = (string) ($_GET['s'] ?? 'gast');
    if (!in_array($s, ['gast', 'angemeldet', 'gm'], true)) { http_response_code(404); exit; }
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        $r = new Redis();
        if (!$r->connect($host, (int) (getenv('SW_REDIS_PORT') ?: 6379), 0.2, null, 0, 0.2)) throw new RuntimeException('connect');
        if ($s !== 'gast') {
            $bis = (int) ($_GET['b'] ?? 0);
            $geheim = $r->get('sw:karte:geheim');
            if ($bis < time() || !is_string($geheim) || $geheim === ''
                || !hash_equals(hash_hmac('sha256', $s . '|' . $bis, $geheim), (string) ($_GET['k'] ?? ''))) {
                http_response_code(403);
                exit;
            }
        }
        $roh = $r->get('sw:karte:pos:' . $s);
    } catch (Throwable $e) {
        $roh = false;
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo is_string($roh) && $roh !== '' ? $roh : '{"t":0}';
    exit;
}
try {
    $r = new Redis();
    if (!$r->connect($host, (int) (getenv('SW_REDIS_PORT') ?: 6379), 0.2, null, 0, 0.2)) sw_takt_rest($wege[$n]);
    $roh = $r->get('sw:takt:' . $n);
    $d = is_string($roh) ? json_decode($roh, true) : null;
    if (!is_array($d) || !array_key_exists('v', $d)) sw_takt_rest($wege[$n]);
    $alter = time() - (int) ($d['t'] ?? 0);
    $frisch = max(1, (int) ($d['f'] ?? 10));
    if ($alter >= 3 * $frisch) sw_takt_rest($wege[$n]);
    if ($alter >= $frisch && $r->set('sw:takt-anstoss:' . $n, '1', ['nx', 'ex' => 5])) sw_takt_rest($wege[$n]);
} catch (Throwable $e) {
    sw_takt_rest($wege[$n]);
}
$v = $d['v'];
if (isset($zeit[$n]) && is_array($v)) $v[$zeit[$n]] = time();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-SW-Takt: ' . $alter);
echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
