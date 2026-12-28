<?php
// Probelauf ohne WordPress: sw_z_lauf() und sw_z_fehlt() (sw-zeitung.php) – Nachversuche bei Ausfall, Warnung, höchstens eine Ausgabe am Tag.
//   php tests/zeitung-nachversuch-test.php
date_default_timezone_set('UTC');
const HOUR_IN_SECONDS = 3600, MINUTE_IN_SECONDS = 60;
class WP_Error { function __construct(private $c, private $m) {} function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } }
$uhr = 0; $opt = $plan = $karten = $kommentare = $beitraege = $sperren = [];
function get_option($k, $d = false) { global $opt; return $opt[$k] ?? $d; }
function update_option($k, $v, $a = null) { global $opt; $opt[$k] = $v; }
function delete_option($k) { global $opt; unset($opt[$k]); }
function wp_schedule_single_event($t, $h) { global $plan; $plan[$h] = $t; return true; }
function wp_clear_scheduled_hook($h) { global $plan; unset($plan[$h]); }
function get_posts($a) { global $beitraege; return in_array($a['name'], $beitraege, true) ? [1] : []; }
function is_wp_error($x) { return $x instanceof WP_Error; }
function sw_sperre($n, $t) { global $sperren; if (isset($sperren[$n])) return false; return $sperren[$n] = true; }
function sw_sperre_frei($n) { global $sperren; unset($sperren[$n]); }
function sw_z_env($k, $d = '') { global $env; return $env[$k] ?? $d; }
function sw_ag_create($p, $w) { global $karten; $karten[] = $p; return ['id' => (string) count($karten)]; }
function sw_ag_comment($id, $t, $w) { global $kommentare; $kommentare[] = [$id, $t]; return ['id' => (string) $id]; }
$q = file_get_contents(__DIR__ . '/../sw-zeitung.php');
$a = strpos($q, 'const SW_Z_LETZTER_VERSUCH'); $b = strpos($q, "if (defined('WP_CLI')", $a);
if (!$a || !$b) exit("Abschnitt nicht gefunden\n");
ini_set('error_log', '/dev/null');
// time() und wp_date() folgen der Testuhr
eval('namespace T; function time() { return $GLOBALS["uhr"]; } function wp_date($f, $t = null) { return \gmdate($f, $t ?? $GLOBALS["uhr"]); } use \WP_Error, \Throwable; ' . substr($q, $a, $b - $a));

$fehler = 0;
function pruefe(string $name, $ist, $soll) { global $fehler; $ok = $ist === $soll; echo ($ok ? 'ok    ' : 'FEHLER ') . $name . ($ok ? '' : ' – ist: ' . var_export($ist, true) . ', soll: ' . var_export($soll, true)) . "\n"; if (!$ok) $fehler++; }
function neu() { global $opt, $plan, $karten, $kommentare, $beitraege, $sperren, $env; $opt = $plan = $karten = $kommentare = $beitraege = $sperren = []; $env = ['OPENROUTER_API_KEY' => 'x']; }
function uhr(string $s) { global $uhr; $uhr = strtotime($s); }
/** Spielt einen Tag ab 06:00 durch: erst der Tageslauf, dann jeder geplante Nachversuch. Rückgabe: Zahl der Versuche. */
function tag(string $datum, string $blatt, callable $erstellen): int {
    global $uhr, $plan; $n = 0; uhr($datum . ' 06:00');
    $f = function () use (&$n, $erstellen) { $n++; return $erstellen($n); };
    \T\sw_z_lauf($blatt, $f);
    while (isset($plan["sw_{$blatt}_nochmal"])) { $uhr = $plan["sw_{$blatt}_nochmal"]; unset($plan["sw_{$blatt}_nochmal"]); \T\sw_z_lauf($blatt, $f); }
    return $n;
}
$aus = fn() => new WP_Error('sw_build_text', 'OpenRouter: HTTP 502');

neu(); pruefe('Erfolg: ein Versuch', tag('2026-12-21', 'build', fn() => 5), 1);
pruefe('Erfolg: als erschienen gemerkt, keine Karte', [$opt['sw_build_letzte'], count($karten), $sperren], ['2026-12-21', 0, []]);
\T\sw_z_lauf('build', function () { pruefe('zweite Ausgabe am selben Tag', true, false); });

neu(); pruefe('Ausfall den ganzen Tag: stündlich von 6 bis 20 Uhr', tag('2026-12-21', 'build', $aus), 15);
pruefe('eine Karte, letzte nicht gesetzt', [count($karten), isset($opt['sw_build_letzte'])], [1, false]);
pruefe('Hinweis nennt die Versuche', \T\sw_z_fehlt(), 'Azeroth-Build von heute fehlt, 15 Versuche gescheitert.');
pruefe('zweiter Tag kaputt: Kommentar statt neuer Karte', [tag('2026-12-22', 'build', $aus), count($karten), count($kommentare)], [15, 1, 1]);
pruefe('dritter Tag klappt um 9 Uhr: Karte bekommt Entwarnung', [tag('2026-12-23', 'build', fn($n) => $n < 4 ? new WP_Error('x', 'y') : 7), count($karten), str_contains(end($kommentare)[1], 'um 09:00 Uhr wieder erschienen'), isset($opt['sw_zeitung_stoerung'])], [4, 1, true, false]);

neu(); pruefe('Erfolg um 7 Uhr: keine Karte', [tag('2026-12-21', 'build', fn($n) => $n < 2 ? new WP_Error('x', 'y') : 7), count($karten)], [2, 0]);
neu(); pruefe('Sonntag: der Kurier versucht es ebenfalls weiter', [tag('2026-12-20', 'so', $aus), $karten[0]['titel']], [15, 'Zeitung erscheint nicht']);
neu(); pruefe('Build läuft sonntags nicht', tag('2026-12-20', 'build', $aus), 0);
neu(); pruefe('Kurier läuft werktags nicht', tag('2026-12-21', 'so', $aus), 0);
neu(); $opt['sw_build_aus'] = 1; pruefe('abgeschaltet: kein Lauf, kein Hinweis', [tag('2026-12-21', 'build', $aus), (function () { uhr('2026-12-21 12:00'); return \T\sw_z_fehlt(); })()], [0, '']);
neu(); $env = []; pruefe('ohne KI-Schlüssel: ein Versuch, keine Karte', [tag('2026-12-21', 'build', $aus), count($karten)], [1, 0]);
neu(); tag('2026-12-21', 'build', fn() => new WP_Error('sw_build_leer', 'Keine Tagesdaten.')); pruefe('noch keine Tagesdaten: keine Karte', count($karten), 0);
neu(); pruefe('Abbruch im Lauf (Throwable) gilt als Fehler, Sperre ist frei', [tag('2026-12-21', 'build', fn($n) => $n < 2 ? throw new RuntimeException('kaputt') : 7), $sperren], [2, []]);
neu(); $beitraege = ['azeroth-build-2026-12-21']; pruefe('schon veröffentlicht: nichts doppelt', [tag('2026-12-21', 'build', fn() => 5), $opt['sw_build_letzte']], [0, '2026-12-21']);
neu(); $sperren['build'] = true; pruefe('läuft schon: kein zweiter Lauf, Sperre bleibt', [tag('2026-12-21', 'build', fn() => 5), $sperren], [0, ['build' => true]]);
neu(); uhr('2026-12-21 07:59'); pruefe('vor der Frist: kein Hinweis', \T\sw_z_fehlt(), '');
uhr('2026-12-21 08:00'); pruefe('Zeitplan steht: Hinweis trotzdem', str_contains(\T\sw_z_fehlt(), 'noch keinen Versuch'), true);
echo $fehler ? "$fehler Fehler\n" : "Alles ok\n";
exit($fehler ? 1 : 0);
