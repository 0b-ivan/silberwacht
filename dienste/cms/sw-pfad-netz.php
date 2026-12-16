<?php
defined('ABSPATH') || exit;
/**
 * SW-427 (Wunsch des Users 05.12.2026): Wegenetz der Live-Karte bereinigen und begradigen.
 *
 * Die Trampelpfade kommen aus einem 16-yd-Raster (sw_pfad_mittellinien/ketten). Das ergibt Treppen, kleine Kästchen und
 * Rauten an Kreuzungen, Leitern aus zwei parallelen Spuren und kurze Stummel. Hier wird daraus ein Wegenetz wie auf einer
 * gemalten Karte:
 *  1. Graph aus den Ketten (Knoten = Kreuzungen und Enden).
 *  2. Kreuzungen, die dicht beieinander liegen, werden ein Knoten (Rauten und Kästchen verschwinden).
 *  3. Kurze Stummel an Kreuzungen fallen weg.
 *  4. Überflüssige Verbindungen fallen weg: Gibt es zwischen den Enden einer schwachen Linie einen kaum längeren anderen
 *     Weg, ist sie eine Leitersprosse oder die zweite Seite eines Kästchens.
 *  5. Ketten über Knoten mit zwei Anschlüssen werden wieder eine Linie.
 *  6. Glätten: weicher Laplace-Tiefpass – Rasterzittern verschwindet, die großen Bögen des gelaufenen Wegs bleiben
 *     (die gespannte Schnur der ersten Fassung gab Geraden mit harten Knicken). Liegt eine gemalte Straße der Spielwelt (werkzeuge/roads/roads.txt, ADT-Bodentexturen)
 *     in der Nähe, rastet der Weg auf ihr ein – so liegen die Linien auf den Straßen der Kartenkacheln.
 *  7. Biom je Linie (Gebietsraster, werkzeuge/livemap_biome.py) für die Wegtextur. In Städten (Biom 11) gibt es keine Wege:
 *     die Linien werden vorab an der Stadtgrenze abgeschnitten.
 *
 * Ein- und Ausgabe wie sw_pfad_ketten: [[stufe, w, [x, y, x, y, …]], …] in Yards; Ausgabe hängt das Biom als 4. Feld an.
 */

const SW_PN_KNOTEN_R = 30.0;      // Kreuzungen näher als das werden ein Knoten
const SW_PN_KNOTEN_MAX = 56.0;    // … solange der Haufen nicht breiter wird
const SW_PN_STUMMEL = 90.0;       // Stichwege an Kreuzungen bis zu dieser Länge fallen weg
const SW_PN_LOSE = 260.0;         // lose Stücke (beide Enden offen) bis zu dieser Länge (schwache Pfade; Wege halb)
const SW_PN_UMWEG = [2 => 2.8, 3 => 2.3, 4 => 1.4];   // überflüssig bei Umweg bis Faktor × Länge + 70 yd, je Stufe
const SW_PN_UMWEG_MAXLEN = 700.0; // längere Linien (echte Schleifen) bleiben
const SW_PN_SCHRITT = 8.0;        // Punktabstand beim Glätten
const SW_PN_SCHLAUCH = 14.0;      // Kennwert „nicht eingerastet“ (früher Schlauchbreite der gespannten Schnur)
const SW_PN_GLATT = 40;           // Glättungsschritte (Laplace, 8-yd-Punkte)
const SW_PN_RAST = 26.0;          // Fangradius der gemalten Straßen
const SW_PN_RAST_TOL = 3.0;       // eingerastet: Abweichung von der Straßenmitte

function sw_pn_laenge(array $p): float {
    $s = 0.0;
    for ($i = 1, $n = count($p); $i < $n; $i++) $s += hypot($p[$i][0] - $p[$i - 1][0], $p[$i][1] - $p[$i - 1][1]);
    return $s;
}

/** Gemalte Straßen einer Karte als Segmente in einem Raster (Zelle 64 yd). Quelle wie Patch 0010: roads.txt. */
function sw_pn_strassen(int $map): array {
    static $cache = [];
    if (isset($cache[$map])) return $cache[$map];
    $dir = getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles';
    $fh = @fopen($dir . '/strassen.txt', 'r');
    $netz = ['zellen' => [], 'seg' => []];
    if (!$fh) return $cache[$map] = $netz;
    $drin = false; $nodes = [];
    while (($z = fgets($fh)) !== false) {
        $c = $z[0];
        if ($c === 'M') { if ($drin) break; $drin = ((int) substr($z, 2)) === $map; continue; }
        if (!$drin) continue;
        if ($c === 'N') { $t = explode(' ', $z); $nodes[] = [(float) $t[1], (float) $t[2]]; }
        elseif ($c === 'E') {
            $t = explode(' ', $z);
            $a = $nodes[(int) $t[1]] ?? null; $b = $nodes[(int) $t[2]] ?? null;
            if (!$a || !$b) continue;
            $i = count($netz['seg']);
            $netz['seg'][] = [$a[0], $a[1], $b[0], $b[1]];
            $r = SW_PN_RAST;
            for ($gx = (int) floor((min($a[0], $b[0]) - $r) / 64); $gx <= (int) floor((max($a[0], $b[0]) + $r) / 64); $gx++)
                for ($gy = (int) floor((min($a[1], $b[1]) - $r) / 64); $gy <= (int) floor((max($a[1], $b[1]) + $r) / 64); $gy++)
                    $netz['zellen'][$gx . ',' . $gy][] = $i;
        }
    }
    fclose($fh);
    return $cache[$map] = $netz;
}

/** Nächster Punkt auf einer gemalten Straße im Fangradius oder null. */
function sw_pn_rast(array $netz, float $x, float $y): ?array {
    $k = ((int) floor($x / 64)) . ',' . ((int) floor($y / 64));
    if (empty($netz['zellen'][$k])) return null;
    $best = null; $bd = SW_PN_RAST * SW_PN_RAST;
    foreach ($netz['zellen'][$k] as $i) {
        [$ax, $ay, $bx, $by] = $netz['seg'][$i];
        $dx = $bx - $ax; $dy = $by - $ay; $ll = $dx * $dx + $dy * $dy;
        $t = $ll > 0 ? max(0.0, min(1.0, (($x - $ax) * $dx + ($y - $ay) * $dy) / $ll)) : 0.0;
        $px = $ax + $dx * $t; $py = $ay + $dy * $t;
        $d = ($px - $x) * ($px - $x) + ($py - $y) * ($py - $y);
        if ($d < $bd) { $bd = $d; $best = [$px, $py]; }
    }
    return $best;
}

/** Biom-Raster (werkzeuge/livemap_biome.py): je Karte ein Byte je 33⅓-yd-Feld des Gebietsrasters. */
function sw_pn_biom_raster(int $map): ?array {
    static $cache = [];
    if (array_key_exists($map, $cache)) return $cache[$map];
    $dir = getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles';
    $d = @file_get_contents($dir . '/biome-' . $map . '.bin');
    if ($d === false || strlen($d) < 16 || substr($d, 0, 4) !== 'GBIO') return $cache[$map] = null;
    $h = unpack('Vx0/Vy0/Vn', substr($d, 4, 12));   // erstes Feld (Zelle) und Kantenlänge in Feldern
    return $cache[$map] = ['x0' => $h['x0'], 'y0' => $h['y0'], 'n' => $h['n'], 'd' => substr($d, 16)];
}

function sw_pn_biom(?array $r, float $x, float $y): int {
    if (!$r) return 0;
    // wie wdb_seiten.gebiet_an: Feld = (32 − x/533⅓) × 16, (32 − y/533⅓) × 16
    $fx = (int) floor((32 - $x / 533.33333) * 16) - $r['x0'];
    $fy = (int) floor((32 - $y / 533.33333) * 16) - $r['y0'];
    if ($fx < 0 || $fy < 0 || $fx >= $r['n'] || $fy >= $r['n']) return 0;
    return ord($r['d'][$fx * $r['n'] + $fy]);
}

const SW_PN_STADT = 11;   // Biom „Stadt“ (werkzeuge/livemap_biome.py): dort keine Wege

/**
 * Wunsch des Users (05.12.): In Städten entstehen keine Wege. Linien, die ein Stadtfeld berühren, werden an der
 * Stadtgrenze abgeschnitten; die Stücke draußen enden am Stadtrand (Tor), Reste unter 2 Punkten fallen weg.
 */
function sw_pn_staedte_schneiden(array $linien, ?array $bio): array {
    if (!$bio) return $linien;
    $out = [];
    foreach ($linien as $l) {
        $f = $l[2];
        $p = [];
        for ($i = 0; $i + 1 < count($f); $i += 2) $p[] = [(float) $f[$i], (float) $f[$i + 1]];
        if (count($p) < 2) continue;
        $q = sw_pn_neu_abtasten($p, 8.0);
        $drin = array_map(fn($r) => sw_pn_biom($bio, $r[0], $r[1]) === SW_PN_STADT, $q);
        if (!in_array(true, $drin, true)) { $out[] = $l; continue; }
        $stueck = [];
        $n = count($q);
        for ($i = 0; $i <= $n; $i++) {
            if ($i < $n && !$drin[$i]) {
                // Anfang und Ende der Originallinie behalten ihre genauen Koordinaten (Kreuzungsschlüssel)
                $stueck[] = $i === 0 ? [$f[0], $f[1]] : ($i === $n - 1 ? [$f[count($f) - 2], $f[count($f) - 1]] : [(int) round($q[$i][0]), (int) round($q[$i][1])]);
                continue;
            }
            if (count($stueck) >= 2) {
                $flach = [];
                foreach (sw_pfad_vereinfachen($stueck, 1.0) as $r) { $flach[] = $r[0]; $flach[] = $r[1]; }
                $out[] = [$l[0], $l[1], $flach];
            }
            $stueck = [];
        }
    }
    return $out;
}

function sw_pfad_netz(array $linien, int $map, array $st): array {
    $bio = sw_pn_biom_raster($map);
    $linien = sw_pn_staedte_schneiden($linien, $bio);
    // ---- 1. Graph
    $pos = [];    // Knoten => [x, y]
    $E = [];      // Kanten: a, b, p (Punkte), w, s, len
    foreach ($linien as $l) {
        $f = $l[2];
        $n = count($f);
        if ($n < 4) continue;
        $p = [];
        for ($i = 0; $i + 1 < $n; $i += 2) $p[] = [(float) $f[$i], (float) $f[$i + 1]];
        $a = $f[0] . ',' . $f[1];
        $b = $f[$n - 2] . ',' . $f[$n - 1];
        $pos[$a] = $p[0];
        $pos[$b] = end($p);
        $E[] = ['a' => $a, 'b' => $b, 'p' => $p, 'w' => (float) $l[1], 's' => (int) $l[0], 'len' => sw_pn_laenge($p)];
    }
    $grad = function () use (&$E) {
        $g = [];
        foreach ($E as $i => $e) { $g[$e['a']][] = $i; $g[$e['b']][] = $i; }
        return $g;
    };

    // ---- 2. Kreuzungen zusammenziehen (Union-Find mit Breitengrenze)
    $adj = $grad();
    $kreuz = [];
    foreach ($adj as $k => $es) if (count($es) >= 3) $kreuz[$k] = true;
    $paare = [];
    $zell = [];
    foreach ($kreuz as $k => $_) $zell[((int) floor($pos[$k][0] / SW_PN_KNOTEN_R)) . ',' . ((int) floor($pos[$k][1] / SW_PN_KNOTEN_R))][] = $k;
    foreach ($kreuz as $k => $_) {
        $cx = (int) floor($pos[$k][0] / SW_PN_KNOTEN_R); $cy = (int) floor($pos[$k][1] / SW_PN_KNOTEN_R);
        for ($dx = -1; $dx <= 1; $dx++) for ($dy = -1; $dy <= 1; $dy++) foreach ($zell[($cx + $dx) . ',' . ($cy + $dy)] ?? [] as $j) {
            if (strcmp($j, $k) <= 0) continue;
            $d = hypot($pos[$k][0] - $pos[$j][0], $pos[$k][1] - $pos[$j][1]);
            if ($d < SW_PN_KNOTEN_R) $paare[] = [$d, $k, $j];
        }
    }
    usort($paare, fn($u, $v) => $u[0] <=> $v[0]);
    $eltern = []; $box = [];
    $wurzel = function ($k) use (&$eltern) {
        while (isset($eltern[$k]) && $eltern[$k] !== $k) $k = $eltern[$k] = $eltern[$eltern[$k]] ?? $eltern[$k];
        return $k;
    };
    foreach ($kreuz as $k => $_) { $eltern[$k] = $k; $box[$k] = [$pos[$k][0], $pos[$k][1], $pos[$k][0], $pos[$k][1]]; }
    foreach ($paare as [, $k, $j]) {
        $rk = $wurzel($k); $rj = $wurzel($j);
        if ($rk === $rj) continue;
        $b = [min($box[$rk][0], $box[$rj][0]), min($box[$rk][1], $box[$rj][1]), max($box[$rk][2], $box[$rj][2]), max($box[$rk][3], $box[$rj][3])];
        if (hypot($b[2] - $b[0], $b[3] - $b[1]) > SW_PN_KNOTEN_MAX) continue;
        $eltern[$rj] = $rk;
        $box[$rk] = $b;
    }
    // Mittelpunkt je Haufen, gewichtet mit dem Verkehr der Anschlüsse
    $summe = [];
    foreach ($kreuz as $k => $_) {
        $r = $wurzel($k);
        $g = 0.0;
        foreach ($adj[$k] as $i) $g += $E[$i]['w'];
        $summe[$r] = $summe[$r] ?? [0.0, 0.0, 0.0, 0];
        $summe[$r][0] += $pos[$k][0] * $g; $summe[$r][1] += $pos[$k][1] * $g; $summe[$r][2] += $g; $summe[$r][3]++;
    }
    $neu = [];   // alter Knoten => neuer Knoten
    foreach ($kreuz as $k => $_) {
        $r = $wurzel($k);
        if ($summe[$r][3] < 2) continue;
        $nk = 'h' . $r;
        $neu[$k] = $nk;
        $pos[$nk] = [$summe[$r][0] / $summe[$r][2], $summe[$r][1] / $summe[$r][2]];
    }
    foreach ($E as $i => &$e) {
        $na = $neu[$e['a']] ?? null; $nb = $neu[$e['b']] ?? null;
        if ($na !== null && $na === $nb && $e['len'] < 2.5 * SW_PN_KNOTEN_MAX) { unset($E[$i]); continue; }   // innen im Haufen
        if ($na !== null) { $e['a'] = $na; $e['p'] = sw_pn_ende_ziehen($e['p'], $pos[$na], false); }
        if ($nb !== null) { $e['b'] = $nb; $e['p'] = sw_pn_ende_ziehen($e['p'], $pos[$nb], true); }
        $e['len'] = sw_pn_laenge($e['p']);
    }
    unset($e);

    // ---- 3.–5. Stummel, Überflüssiges, Ketten
    sw_pn_stummel($E, $grad);
    sw_pn_verketten($E, $grad);
    sw_pn_umwege($E, $grad);
    sw_pn_begleiter($E, $grad);
    sw_pn_stummel($E, $grad);
    sw_pn_verketten($E, $grad);

    // ---- 6. Glätten, an gemalten Straßen einrasten
    $netz = sw_pn_strassen($map);
    $knotRast = [];
    $adj = $grad();
    foreach ($adj as $k => $es) {
        $q = $pos[$k] ?? null;
        if ($q === null) continue;
        $r = sw_pn_rast($netz, $q[0], $q[1]);
        $knotRast[$k] = $r ?: $q;
    }
    // Abtasten und Anker (eingerastet: Punkt auf der gemalten Straße)
    $P = []; $A = []; $R = []; $enden = [];
    foreach ($E as $id => $e) {
        $p = sw_pn_neu_abtasten($e['p'], SW_PN_SCHRITT);
        $n = count($p);
        if ($n < 2) { unset($E[$id]); continue; }
        $p[0] = $knotRast[$e['a']] ?? $p[0];
        $p[$n - 1] = $knotRast[$e['b']] ?? $p[$n - 1];
        $A[$id] = []; $R[$id] = [];
        for ($i = 0; $i < $n; $i++) {
            $r = ($i > 0 && $i < $n - 1) ? sw_pn_rast($netz, $p[$i][0], $p[$i][1]) : null;
            if ($r) $p[$i] = $r;
            $A[$id][$i] = $p[$i]; $R[$id][$i] = $r !== null;
        }
        $P[$id] = $p;
        $enden[$e['a']][] = [$id, true];
        $enden[$e['b']][] = [$id, false];
    }
    // Knoten: Position und Durchgang. An Kreuzungen läuft der Weg durch die zwei Anschlüsse, die am geradesten
    // fortsetzen; die übrigen münden ein. Lose Enden bleiben fest.
    $nachbar = function ($id, $amAnfang, $tief) use (&$P) {
        $n = count($P[$id]);
        return $P[$id][$amAnfang ? min($tief, $n - 1) : max(0, $n - 1 - $tief)];
    };
    $kpos = []; $durch = [];
    foreach ($enden as $k => $es) {
        [$id0, $anf0] = $es[0];
        $kpos[$k] = $anf0 ? $P[$id0][0] : end($P[$id0]);
        if (count($es) < 2) continue;
        // Durchgang: die beiden stärksten Anschlüsse, wenn sie mehr als 60° auseinander liegen (Hauptstraße hat Vorrang,
        // Rückmeldung des Users 05.12.: Knicke an T-Kreuzungen); bei gleichem Verkehr das geradere Paar
        $best = null; $bc = 2.0; $bw = -1.0;
        for ($i = 0; $i < count($es); $i++) for ($j = $i + 1; $j < count($es); $j++) {
            $u = $nachbar($es[$i][0], $es[$i][1], 4); $v = $nachbar($es[$j][0], $es[$j][1], 4);
            $ux = $u[0] - $kpos[$k][0]; $uy = $u[1] - $kpos[$k][1]; $vx = $v[0] - $kpos[$k][0]; $vy = $v[1] - $kpos[$k][1];
            $c = ($ux * $vx + $uy * $vy) / max(1e-6, hypot($ux, $uy) * hypot($vx, $vy));   // −1 = gerade durch
            if ($c > 0.5) continue;
            $w = min($E[$es[$i][0]]['w'], $E[$es[$j][0]]['w']);
            if ($w > $bw * 1.25 || ($w >= $bw / 1.25 && $c < $bc)) { $bw = $w; $bc = $c; $best = [$es[$i], $es[$j]]; }
        }
        // kein Paar mit Winkel > 60°: alle Nachbarn mitteln
        $durch[$k] = $best ?: $es;
    }
    // Weich glätten über das ganze Netz (Wunsch des Users 05.12.: erst gab die gespannte Schnur Geraden mit Knicken, dann
    // blieb zwischen nahen Kreuzungen nur die gerade Sehne): Laplace-Tiefpass, 40 Schritte bei 8 yd. Rasterzittern
    // (Wellen < ~100 yd) verschwindet, große Bögen bleiben; Kreuzungen wandern mit, damit Wege fließend hindurchgehen.
    // Eingerastete Punkte werden je Schritt um 12 % zur gemalten Straße gezogen.
    for ($it = 0; $it < SW_PN_GLATT; $it++) {
        $alt = $P;
        foreach ($P as $id => &$p) {
            $n = count($p);
            for ($i = 1; $i < $n - 1; $i++) {
                $x = $alt[$id][$i][0] * 0.5 + ($alt[$id][$i - 1][0] + $alt[$id][$i + 1][0]) * 0.25;
                $y = $alt[$id][$i][1] * 0.5 + ($alt[$id][$i - 1][1] + $alt[$id][$i + 1][1]) * 0.25;
                if ($R[$id][$i]) { $x += ($A[$id][$i][0] - $x) * 0.12; $y += ($A[$id][$i][1] - $y) * 0.12; }
                $p[$i] = [$x, $y];
            }
        }
        unset($p);
        foreach ($durch as $k => $mit) {
            $q = $kpos[$k];
            $sx = 0.0; $sy = 0.0;
            foreach ($mit as [$id, $anf]) {
                $nb = $anf ? $alt[$id][1] : $alt[$id][count($alt[$id]) - 2];
                $sx += $nb[0]; $sy += $nb[1];
            }
            $x = $q[0] * 0.5 + $sx / count($mit) * 0.5;
            $y = $q[1] * 0.5 + $sy / count($mit) * 0.5;
            if (isset($knotRast[$k]) && $knotRast[$k] !== ($pos[$k] ?? null)) { $x += ($knotRast[$k][0] - $x) * 0.12; $y += ($knotRast[$k][1] - $y) * 0.12; }
            $kpos[$k] = [$x, $y];
            foreach ($enden[$k] as [$id, $anf]) { if ($anf) $P[$id][0] = $kpos[$k]; else $P[$id][count($P[$id]) - 1] = $kpos[$k]; }
        }
    }
    $out = [];
    foreach ($E as $id => $e) {
        $p = $P[$id];
        $p = sw_pfad_vereinfachen($p, 0.8);
        $flach = [];
        foreach ($p as $q) { $flach[] = (int) round($q[0]); $flach[] = (int) round($q[1]); }
        // ---- 7. Biom: häufigstes entlang der Linie
        $zahl = [];
        foreach ($p as $q) { $b = sw_pn_biom($bio, $q[0], $q[1]); $zahl[$b] = ($zahl[$b] ?? 0) + 1; }
        arsort($zahl);
        $s = sw_pfad_stufe($e['w'], $st);
        if (!$s) continue;
        $out[] = [$s, round($e['w'], 1), $flach, (int) array_key_first($zahl)];
    }
    return $out;
}

/** Linienende auf einen neuen Knoten legen; Punkte, die dann hinter dem Knoten lägen, fallen weg. */
function sw_pn_ende_ziehen(array $p, array $ziel, bool $hinten): array {
    if ($hinten) $p = array_reverse($p);
    $r = SW_PN_KNOTEN_MAX * 0.6;
    while (count($p) > 2 && hypot($p[1][0] - $ziel[0], $p[1][1] - $ziel[1]) < $r) array_shift($p);
    $p[0] = $ziel;
    return $hinten ? array_reverse($p) : $p;
}

/** Kurze Stichwege an Kreuzungen und kurze lose Stücke entfernen (wiederholt, Stummel an Stummeln). */
function sw_pn_stummel(array &$E, callable $grad): void {
    for ($runde = 0; $runde < 3; $runde++) {
        $adj = $grad();
        $weg = 0;
        foreach ($E as $i => $e) {
            $ga = count($adj[$e['a']]); $gb = count($adj[$e['b']]);
            if ($e['a'] === $e['b']) continue;
            $lose = ($ga === 1) + ($gb === 1);
            if (($lose === 2 && $e['len'] < SW_PN_LOSE * ($e['s'] <= 2 ? 1 : 0.5)) || ($lose === 1 && max($ga, $gb) >= 3 && $e['len'] < SW_PN_STUMMEL)) {
                unset($E[$i]); $weg++;
            }
        }
        if (!$weg) break;
    }
}

/** Knoten mit genau zwei Anschlüssen auflösen: zwei Linien gleicher Stufe werden eine. */
function sw_pn_verketten(array &$E, callable $grad): void {
    $adj = $grad();
    foreach (array_keys($adj) as $k) {
        $es = $adj[$k];
        if (count($es) !== 2) continue;
        [$i, $j] = $es;
        if ($i === $j || !isset($E[$i], $E[$j])) continue;
        $u = $E[$i]; $v = $E[$j];
        if ($u['s'] !== $v['s']) continue;
        // u endet in k, v beginnt in k
        if ($u['b'] !== $k) { $u['p'] = array_reverse($u['p']); [$u['a'], $u['b']] = [$u['b'], $u['a']]; }
        if ($v['a'] !== $k) { $v['p'] = array_reverse($v['p']); [$v['a'], $v['b']] = [$v['b'], $v['a']]; }
        $len = $u['len'] + $v['len'];
        $neu = ['a' => $u['a'], 'b' => $v['b'], 'p' => array_merge($u['p'], array_slice($v['p'], 1)),
            'w' => ($u['w'] * $u['len'] + $v['w'] * $v['len']) / max(1e-6, $len), 's' => $u['s'], 'len' => $len];
        unset($E[$j]);
        $E[$i] = $neu;
        // Nachbarknoten zeigen jetzt auf $i statt $j
        foreach ([$neu['a'], $neu['b']] as $n) if (isset($adj[$n])) $adj[$n] = array_values(array_unique(array_map(fn($x) => $x === $j ? $i : $x, $adj[$n])));
        $adj[$k] = [];
    }
}

/** Überflüssige Linien: schwächste zuerst; gibt es zwischen ihren Enden einen kaum längeren Weg, fällt sie weg. */
function sw_pn_umwege(array &$E, callable $grad, ?array $nur = null, float $faktor = 0, float $plus = 70.0): void {
    $adj = $grad();
    $ids = $nur !== null ? array_keys($nur) : array_keys($E);
    usort($ids, fn($a, $b) => [$E[$a]['w'], $E[$a]['len']] <=> [$E[$b]['w'], $E[$b]['len']]);
    foreach ($ids as $i) {
        if (!isset($E[$i])) continue;
        $e = $E[$i];
        if ($nur === null && $e['len'] > SW_PN_UMWEG_MAXLEN) continue;
        if ($e['a'] === $e['b'] && $nur === null) {   // kleiner Ring
            if ($e['len'] < SW_PN_UMWEG_MAXLEN * 0.6) { unset($E[$i]); $adj[$e['a']] = array_values(array_diff($adj[$e['a']], [$i])); }
            continue;
        }
        $grenze = ($faktor ?: (SW_PN_UMWEG[$e['s']] ?? 1.4)) * $e['len'] + $plus + ($nur === null && $e['s'] <= 2 ? 40.0 : 0.0);
        // Dijkstra ohne $i, abgebrochen ab $grenze
        $dist = [$e['a'] => 0.0];
        $heap = new SplPriorityQueue();
        $heap->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $heap->insert($e['a'], 0.0);
        $gefunden = false;
        while (!$heap->isEmpty()) {
            $t = $heap->extract();
            $k = $t['data']; $d = -$t['priority'];
            if ($d > ($dist[$k] ?? INF)) continue;
            if ($k === $e['b']) { $gefunden = true; break; }
            foreach ($adj[$k] ?? [] as $j) {
                if ($j === $i || !isset($E[$j])) continue;
                $f = $E[$j];
                $o = $f['a'] === $k ? $f['b'] : $f['a'];
                $nd = $d + $f['len'];
                if ($nd > $grenze || $nd >= ($dist[$o] ?? INF)) continue;
                $dist[$o] = $nd;
                $heap->insert($o, -$nd);
            }
        }
        if ($gefunden) {
            unset($E[$i]);
            $adj[$e['a']] = array_values(array_diff($adj[$e['a']], [$i]));
            $adj[$e['b']] = array_values(array_diff($adj[$e['b']], [$i]));
        }
    }
}

/**
 * Begleitlinien: Ein schwacher Weg, der fast ganz parallel neben einem deutlich stärkeren herläuft (≤ 50 yd), ist dieselbe
 * Strecke mit Versatz. Er fällt weg, wenn seine Enden danach noch verbunden sind (Umweg bis 3 × Länge + 80 yd).
 */
function sw_pn_begleiter(array &$E, callable $grad): void {
    $Z = 50.0;
    $zellen = [];
    $punkte = [];
    foreach ($E as $i => $e) {
        $p = sw_pn_neu_abtasten($e['p'], 8.0);
        $n = count($p);
        $pp = [];
        for ($k = 0; $k < $n; $k++) {
            $a = $p[max(0, $k - 1)]; $b = $p[min($n - 1, $k + 1)];
            $l = hypot($b[0] - $a[0], $b[1] - $a[1]) ?: 1.0;
            $pp[] = [$p[$k][0], $p[$k][1], ($b[0] - $a[0]) / $l, ($b[1] - $a[1]) / $l];
        }
        $punkte[$i] = $pp;
        foreach ($pp as $q) $zellen[((int) floor($q[0] / $Z)) . ',' . ((int) floor($q[1] / $Z))][] = [$i, $q];
    }
    $kand = [];
    foreach ($E as $i => $e) {
        if ($e['len'] < 40 || $e['len'] > 900) continue;
        $neben = 0;
        foreach ($punkte[$i] as $q) {
            $cx = (int) floor($q[0] / $Z); $cy = (int) floor($q[1] / $Z);
            $ja = false;
            for ($dx = -1; $dx <= 1 && !$ja; $dx++) for ($dy = -1; $dy <= 1 && !$ja; $dy++)
                foreach ($zellen[($cx + $dx) . ',' . ($cy + $dy)] ?? [] as [$j, $r]) {
                    if ($j === $i || $E[$j]['w'] < 2.0 * $e['w']) continue;
                    if (abs($q[2] * $r[2] + $q[3] * $r[3]) < 0.75) continue;          // nicht parallel
                    if (hypot($q[0] - $r[0], $q[1] - $r[1]) > 50) continue;
                    $ja = true; break;
                }
            if ($ja) $neben++;
        }
        if ($neben >= 0.75 * count($punkte[$i])) $kand[$i] = true;
    }
    $vor = count($E); if ($kand) sw_pn_umwege($E, $grad, $kand, 3.0, 80.0); if (getenv("SW_PN_DEBUG")) fprintf(STDERR, "begleiter: %d Kandidaten, %d weg\n", count($kand), $vor - count($E));
}

/** Punkte in gleichem Abstand entlang der Linie (Anfang und Ende bleiben). */
function sw_pn_neu_abtasten(array $p, float $schritt): array {
    $len = sw_pn_laenge($p);
    $n = max(1, (int) round($len / $schritt));
    $out = [$p[0]];
    $ziel = $len / $n; $acc = 0.0; $j = 1; $soll = $ziel;
    $cum = 0.0;
    for ($i = 1, $m = count($p); $i < $m && count($out) < $n; $i++) {
        $seg = hypot($p[$i][0] - $p[$i - 1][0], $p[$i][1] - $p[$i - 1][1]);
        while ($seg > 0 && $cum + $seg >= $soll && count($out) < $n) {
            $t = ($soll - $cum) / $seg;
            $out[] = [$p[$i - 1][0] + ($p[$i][0] - $p[$i - 1][0]) * $t, $p[$i - 1][1] + ($p[$i][1] - $p[$i - 1][1]) * $t];
            $soll += $ziel;
        }
        $cum += $seg;
    }
    $out[] = end($p);
    return $out;
}
