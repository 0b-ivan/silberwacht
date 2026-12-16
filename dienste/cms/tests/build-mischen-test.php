<?php
/*
 * Prüft die Themenmischung des Azeroth-Build (sw_build_mischen in sw-build.php) ohne WordPress und ohne Datenbank.
 * Aufruf: php dienste/cms/tests/build-mischen-test.php   (Ende mit Code 1 bei Fehlern)
 */
define('ABSPATH', '/');
function add_action(...$a) {}
function add_shortcode(...$a) {}
require __DIR__ . '/../sw-build.php';

$fehler = 0; $n = 0;
function pruefe(bool $ok, string $was): void {
    global $fehler, $n;
    $n++;
    if (!$ok) { $fehler++; echo "FEHLER: $was\n"; }
}
function g(string $key, string $art, float $wert, array $fakten = []): array {
    return ['key' => $key, 'art' => $art, 'nachrichtenwert' => $wert, 'fakten' => $fakten];
}
$kampf = fn(array $s) => in_array(sw_build_thema($s), SW_BUILD_KAMPFTHEMEN, true);
$hist0 = [['aufmacher' => ['key' => '', 'art' => 'Belagerung', 'thema' => 'krieg'], 'arten' => []],
    ['aufmacher' => ['key' => '', 'art' => 'Gegner des Tages', 'thema' => 'gefahr'], 'arten' => []]];
$tag = [g('belagerung:Darnassus', 'Belagerung', 16, ['ausgang' => 'Die Stadt hielt stand']), g('gegner:5824', 'Gegner des Tages', 15), g('nemesis:1', 'Nemesis', 12),
    g('kopfgeld:1', 'Kopfgeldjäger', 11), g('schulden', 'Schuldenberg', 10.8), g('kaufrausch', 'Kaufrausch', 10), g('freunde:1:2', 'Dicke Freunde', 9.5),
    g('durst', 'Großer Durst', 8.7), g('aufstieg:1', 'Senkrechtstarter', 6.4), g('pech:1', 'Pechsträhne', 5)];

// 1. Nach zwei Kampf-Aufmachern führt ein friedliches Thema; die drei großen Geschichten haben drei verschiedene Themen
$m = sw_build_mischen($tag, $hist0);
pruefe($m['erste']['key'] === 'schulden', 'nach Belagerung + Gegner des Tages führt die stärkste friedliche Geschichte, ist: ' . $m['erste']['key']);
pruefe(count(array_unique([$m['erste']['_thema'], $m['zweite']['_thema'], $m['dritte']['_thema']])) === 3, 'drei verschiedene Themen vorn');
pruefe($m['zweite']['key'] === 'belagerung:Darnassus', 'zweite = stärkste Geschichte eines anderen Themas, ist: ' . $m['zweite']['key']);
pruefe(count($m['weitere']) === 6, 'sechs Geschichten für den Klatsch');
pruefe(count(array_filter($m['weitere'], $kampf)) <= 3, 'Klatsch höchstens zur Hälfte Kampf');
pruefe(!$kampf($m['weitere'][0]), 'Klatsch beginnt friedlich');
$keys = array_merge([$m['erste']['key'], $m['zweite']['key'], $m['dritte']['key']], array_column($m['weitere'], 'key'));
pruefe(count($keys) === count(array_unique($keys)), 'keine Geschichte doppelt');

// 2. Eine gefallene Hauptstadt bleibt Aufmacher, auch nach zwei Kriegstagen
$fall = $tag; $fall[0] = g('belagerung:Darnassus', 'Belagerung', 19, ['ausgang' => 'Die Angreifer siegten, der Stadtanführer fiel']);
$hk = [['aufmacher' => ['key' => 'belagerung:Orgrimmar', 'art' => 'Belagerung', 'thema' => 'krieg'], 'arten' => ['Belagerung']], $hist0[0]];
pruefe(sw_build_mischen($fall, $hk)['erste']['key'] === 'belagerung:Darnassus', 'gefallene Stadt bleibt Aufmacher');
pruefe(sw_build_mischen($tag, $hk)['erste']['key'] !== 'belagerung:Darnassus', 'gehaltene Stadt wird nach zwei Kriegstagen nicht wieder Aufmacher');

// 3. Ist der Aufmacher ein Kampfthema, ist die zweite Geschichte friedlich; gestern Gedrucktes rückt nach hinten
$h = [['aufmacher' => ['key' => 'schulden', 'art' => 'Schuldenberg', 'thema' => 'geld'], 'arten' => ['Schuldenberg', 'Belagerung', 'Gegner des Tages']], $hist0[0]];
$m = sw_build_mischen($tag, $h);
pruefe($kampf($m['erste']), 'nach einem friedlichen Aufmacher darf wieder ein Kampfthema führen, ist: ' . $m['erste']['key']);
pruefe(!$kampf($m['zweite']), 'zweite Geschichte friedlich, ist: ' . $m['zweite']['key']);
pruefe($m['zweite']['key'] !== 'schulden', 'gestern gedruckter Schuldenberg ist nicht gleich wieder zweite Geschichte');

// 3b. SW-418: Dieselbe Geschichte (gleicher Schlüssel) war vor drei Ausgaben Aufmacher – sie führt nicht schon wieder,
//     solange eine andere friedliche Geschichte fast so stark ist (5.12.: Schuldenberg wie am 2.12.)
$h3 = [['aufmacher' => ['key' => 'gegner:1', 'art' => 'Gegner des Tages', 'thema' => 'gefahr'], 'arten' => ['Gegner des Tages', 'Kaufrausch']],
    ['aufmacher' => ['key' => 'freunde:9:8', 'art' => 'Dicke Freunde', 'thema' => 'gesellschaft'], 'arten' => ['Dicke Freunde']],
    ['aufmacher' => ['key' => 'schulden', 'art' => 'Schuldenberg', 'thema' => 'geld'], 'arten' => ['Schuldenberg']]];
$t3 = [g('schulden', 'Schuldenberg', 11), g('durst', 'Großer Durst', 9), g('gegner:5', 'Gegner des Tages', 14), g('nemesis:2', 'Nemesis', 12)];
$m3 = sw_build_mischen($t3, $h3);
pruefe($m3['erste']['key'] !== 'schulden', 'Schuldenberg drei Ausgaben nach dem letzten Aufmacher nicht wieder vorn, ist: ' . $m3['erste']['key']);
$h3o = [$h3[0], $h3[1], ['aufmacher' => ['key' => 'durst', 'art' => 'Großer Durst', 'thema' => 'alltag'], 'arten' => ['Großer Durst']]];
pruefe(sw_build_mischen($t3, $h3o)['erste']['key'] === 'schulden', 'ohne Schuldenberg in der Historie darf er führen, ist: ' . sw_build_mischen($t3, $h3o)['erste']['key']);

// 4. Nur Kampf im Angebot: es erscheint trotzdem eine volle Ausgabe
$nur = array_values(array_filter($tag, $kampf));
$m = sw_build_mischen($nur, $hist0);
pruefe($m['erste'] && $m['zweite'] && $m['dritte'], 'nur Kampfgeschichten: alle drei Plätze besetzt');
pruefe($m['erste']['_thema'] !== $m['zweite']['_thema'], 'nur Kampfgeschichten: wenigstens Krieg und Gefahr getrennt');

// 5. Wenig oder nichts
$m = sw_build_mischen([], $hist0);
pruefe($m === ['erste' => [], 'zweite' => [], 'dritte' => [], 'weitere' => []], 'leere Liste');
$m = sw_build_mischen([g('durst', 'Großer Durst', 8)], []);
pruefe($m['erste']['key'] === 'durst' && $m['zweite'] === [] && $m['dritte'] === [] && $m['weitere'] === [], 'eine einzige Geschichte');
pruefe(sw_build_thema(g('x', 'Unbekannte Art', 1)) === 'leute', 'unbekannte Art zählt als leute');
// Rivalitäten kommen aus Kämpfen (Arena) und dürfen nicht als friedlicher Aufmacher durchgehen
$m = sw_build_mischen(array_merge($tag, [g('rivalen:1:2', 'Erzrivalen', 11.5)]), $hist0);
pruefe(!$kampf($m['erste']) && $m['erste']['key'] !== 'rivalen:1:2', 'Erzrivalen führen nicht nach zwei Kampf-Aufmachern, ist: ' . $m['erste']['key']);

// 6. Zwei Wochen mit jeden Tag demselben Angebot (täglich Belagerung + Massaker): Das Blatt wechselt durch
$hist = $hist0; $folge = [];
for ($t = 0; $t < 14; $t++) {
    $m = sw_build_mischen($tag, $hist);
    $folge[] = $m['erste']['art'];
    pruefe(count(array_filter([$m['erste'], $m['zweite'], $m['dritte']], $kampf)) <= 2, "Tag $t: höchstens zwei von drei großen Geschichten sind Kampf");
    pruefe(count(array_filter([$m['erste'], $m['zweite'], $m['dritte']], fn($s) => !$kampf($s))) >= 1, "Tag $t: mindestens eine friedliche große Geschichte");
    array_unshift($hist, ['aufmacher' => ['key' => $m['erste']['key'], 'art' => $m['erste']['art'], 'thema' => $m['erste']['_thema']],
        'arten' => [$m['erste']['art'], $m['zweite']['art'], $m['dritte']['art']]]);
    $hist = array_slice($hist, 0, 6);
}
for ($t = 1; $t < 14; $t++) pruefe($folge[$t] !== $folge[$t - 1], "Tag $t: nicht dieselbe Aufmacher-Art wie am Vortag ({$folge[$t]})");
$fried = count(array_filter($folge, fn($a) => !in_array(SW_BUILD_THEMA[$a] ?? 'leute', SW_BUILD_KAMPFTHEMEN, true)));
pruefe($fried >= 4 && $fried <= 10, "in 14 Tagen 4–10 friedliche Aufmacher, sind: $fried");
pruefe(count(array_unique($folge)) >= 5, 'in 14 Tagen mindestens fünf verschiedene Aufmacher-Arten, sind: ' . count(array_unique($folge)));
if (in_array('-v', $argv, true)) echo implode("\n", $folge) . "\n";

// 7. Live 29.11. (SW-117): Gegner des Tages 14, Kopfgeld 12 – nach Belagerung (28.) und Kaufrausch (27.) führt etwas Friedliches
$live = [g('gegner:5824', 'Gegner des Tages', 14), g('kopfgeld:4026', 'Kopfgeldjäger', 12), g('nemesis:20720', 'Nemesis', 12), g('rivalen:148:627', 'Erzrivalen', 11.5),
    g('reichste', 'Reichenliste', 10), g('kaufrausch', 'Kaufrausch', 10), g('schulden', 'Schuldenberg', 9.6), g('freunde:54:2281', 'Dicke Freunde', 9), g('gilde:zuwachs:24', 'Gildenleben', 8)];
$hl = [['blatt' => 'build', 'aufmacher' => ['key' => 'belagerung:Orgrimmar', 'art' => 'Belagerung', 'thema' => 'krieg'], 'arten' => ['Belagerung', 'Schuldenberg', 'Kopfgeldjäger']],
    ['blatt' => 'build', 'aufmacher' => ['key' => 'kaufrausch', 'art' => 'Kaufrausch', 'thema' => 'geld'], 'arten' => ['Kaufrausch', 'Belagerung', 'Gegner des Tages']]];
$m = sw_build_mischen($live, array_merge($hl, $hist0));
pruefe(!$kampf($m['erste']), 'Live 29.11.: friedlicher Aufmacher statt Gegner des Tages, ist: ' . $m['erste']['key']);
pruefe($m['erste']['key'] !== 'kaufrausch', 'Live 29.11.: nicht schon wieder Kaufrausch, ist: ' . $m['erste']['key']);

// 8. Gemeinsame Historie: Der Sonntagsaufmacher zählt für den Montags-Build als „gestern“
$hs = [['blatt' => 'sonntag', 'aufmacher' => ['key' => 'schulden', 'art' => 'Schuldenberg', 'thema' => 'geld'], 'arten' => ['Schuldenberg', 'Nemesis']], $hist0[0]];
pruefe(sw_build_mischen($tag, $hs)['erste']['key'] !== 'schulden', 'Montag bringt nicht den Sonntagsaufmacher noch einmal');

echo "$n Prüfungen, $fehler Fehler\n";
exit($fehler ? 1 : 0);
