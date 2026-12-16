<?php
/*
 * Funktion „wachdienst“: 12 Stunden Wachkommando auf /stadtwache/.
 *   Keine Fraktionsbindung (ein Konto hat oft Charaktere beider Seiten): Wer antritt, wählt nur die Rolle und einen Charakter als
 *   Namensgeber. Der Wachhabende stellt seine Soldaten in einer der 6 Belagerungsstädte auf und verteidigt jede belagerte Stadt;
 *   die Soldaten tragen die Farben der Stadt, in der sie stehen. Er bekommt ein
 *   Kontingent Wachsoldaten (4, +1 je 2 ehrenhaft beendete Dienste, höchstens 10) mit Namen und Rang, die IM SPIEL aus der
 *   Kaserne der Stadt ausrücken und zu den Posten marschieren, die er auf der Stadtkarte zuweist (lua_scripts/Wachdienst.lua).
 *   Rufe (Benachrichtigung, app.js fragt jede Minute /sw-wache/v1/dienst ab):
 *   - jede neue Belagerung einer Stadt seiner Fraktion (Alarm) – „Zur Stelle!“ verlegt die Truppe dorthin,
 *   - ein bis zwei unangekündigte Appelle (nur 9–22 Uhr).
 *   Meldet er sich innerhalb von 15 Minuten, gibt es Ruhm; dazu Beute je von seinen Soldaten erschlagenem Belagerer,
 *   den Einsatz-Bonus, wenn er selbst im Spiel mitkämpft, und den Sold, wenn kein Ruf verpasst wurde.
 *   Gefallene Soldaten fehlen bis Dienstende und werden danach durch Rekruten ersetzt; Überlebende steigen mit Kills im Rang.
 * Speicher: Nutzer-Meta sw_wache (laufender bzw. letzter Dienst), sw_wache_bis (Dienstende bis zur Abrechnung),
 *   sw_wache_kader_A / _H (Soldaten je Fraktion: Name, Kills, Dienste).
 * Spiel ↔ Website über acore_characters: sw_wache_trupp (Website schreibt nur soll_*, name, kommandant, dienst, bis),
 *   sw_wache_posten (feste Posten, vom Lua-Skript angelegt), sw_wache_log (Wachbericht). Tabellen legt Wachdienst.lua an.
 * Ruhm über myCred (sw_ruhm_give, has_entry verhindert Doppelzahlung): sw_wache_appell (ref_id = Zeitpunkt des Appells),
 *   sw_wache_alarm + sw_wache_einsatz (ref_id = Beginn der Belagerung), sw_wache_sold + sw_wache_beute (ref_id = Dienstbeginn).
 * Abrechnung: bei jedem Abruf und alle 5 Minuten im Ruhm-Takt (nach der Belagerungs-Gutschrift).
 * Zweite Rolle „Kriegsherr“: gleiches Kontingent, aber als Angreifer. Läuft eine Belagerung einer gegnerischen Stadt (Kampfphase),
 *   schickt er seine Krieger einzeln oder als Welle vom Sammelplatz der Belagerer über deren Route in den Sturm (Lua: rolle 'heer').
 *   Fair: Stufe 58 normal (Wachsoldaten 60), Abklingzeit 15 s je losgeschicktem Krieger, höchstens 30 Kriegsherren-Krieger je Belagerung,
 *   ein Marschbefehl gilt nur für die laufende Belagerung, nach ihrem Ende ziehen sich Überlebende ins Heerlager zurück.
 * Test: wp eval 'print_r(sw_wache_public(<Nutzer-ID>, null, true));'
 */
defined('ABSPATH') || exit;

const SW_WACHE = [
    'dauer'          => 12 * HOUR_IN_SECONDS,
    'frist'          => 15 * MINUTE_IN_SECONDS, // so lange hat man Zeit, sich zu melden
    'appell'         => 5,   // Appell beantwortet
    'alarm'          => 25,  // Belagerung gemeldet
    'einsatz'        => 25,  // … und selbst im Spiel in der Stadt mitgekämpft (zusätzlich zu den 50 aus sw-ruhm.php)
    'sold'           => 15,  // Dienst ohne verpassten Ruf zu Ende gebracht
    'beute'          => 1,   // je Belagerer, den eigene Soldaten erschlagen haben …
    'beute_max'      => 30,  // … höchstens so viel je Dienst
    'kontingent'     => 4,   // Soldaten zu Beginn
    'kontingent_max' => 10,
    'je_dienste'     => 2,   // +1 Soldat je so viele ehrenhaft beendete Dienste
    'stadt_max'      => 60,  // Soldaten aller Kommandanten je Stadt (wie MAX_PRO_STADT in Wachdienst.lua)
    'heer_max'       => 30,  // Krieger aller Kriegsherren je Belagerung (wie MAX_HEER_PRO_STADT in Wachdienst.lua)
    'heer_takt'      => 15,  // Sekunden Abklingzeit je losgeschicktem Krieger (Welle von 6 → 90 s)
    'tag_von'        => 9,   // Appelle nur zwischen 9 …
    'tag_bis'        => 22,  // … und 22 Uhr (Europe/Berlin)
];

// Stadt-ID (wie mod-city-siege / SW_EV_CITIES) => [Fraktion, Zonenkarte (Area-ID in /kacheln/zonemaps/), WorldMapArea links, rechts, oben, unten]
// Alle acht Belagerungsstädte (Unterstadt/Donnerfels seit 16.11. über die Aufzüge, mod-city-siege Patch 0010).
const SW_WACHE_STAEDTE = [
    0 => ['A', 1519, [1722.9, -14.6, -7995.8, -9154.2]],
    1 => ['A', 1537, [-713.6, -1504.2, -4569.2, -5096.8]],
    2 => ['A', 1657, [2938.4, 1880.0, 10238.3, 9532.6]],
    3 => ['A', 3557, [-11066.4, -12123.1, -3609.7, -4314.4]],
    4 => ['H', 1637, [-3680.6, -5083.2, 2273.9, 1338.5]],
    5 => ['H', 1497, [873.2, -86.2, 1877.9, 1237.8]],
    6 => ['H', 1638, [516.7, -527.1, -850.0, -1545.8]],
    7 => ['H', 3487, [-6400.8, -7612.2, 10153.7, 9346.9]],
];
const SW_WACHE_RAENGE = [60 => 'Leutnant', 30 => 'Feldwebel', 15 => 'Korporal', 5 => 'Gefreiter', 0 => 'Rekrut'];
const SW_WACHE_RAENGE_HEER = [60 => 'Hauptmann', 30 => 'Veteran', 15 => 'Sturmkrieger', 5 => 'Krieger', 0 => 'Rekrut'];
const SW_WACHE_ALLIANZ_VOELKER = [1, 3, 4, 7, 11];
const SW_WACHE_NAMEN = [
    'A' => ['Brandt', 'Holm', 'Kessler', 'Marwen', 'Thorgrim', 'Eldric', 'Ansel', 'Dorran', 'Garrick', 'Hallis', 'Jorund', 'Kael', 'Lothar',
        'Merek', 'Norwin', 'Osric', 'Pellam', 'Roderik', 'Sigmar', 'Tobren', 'Ulric', 'Valen', 'Wendel', 'Bram', 'Darik', 'Fenwick', 'Gundar',
        'Hagan', 'Isolde', 'Liane', 'Mira', 'Talwyn', 'Elara', 'Shandris', 'Ilyara', 'Maladaar', 'Nobundo', 'Ravos', 'Kirsa', 'Durgan',
        'Brunhild', 'Tessa', 'Aldric', 'Corwin', 'Fiora', 'Gwenna', 'Jerrik', 'Morgan', 'Rowena', 'Stellan'],
    'H' => ['Grukk', 'Durotan', 'Mogra', 'Thrak', 'Zul\'jin', 'Rokhan', 'Garm', 'Kragg', 'Nazgrel', 'Urtha', 'Brakka', 'Drog', 'Gorza',
        'Haruk', 'Jorg', 'Karga', 'Lokra', 'Morg', 'Narga', 'Ogrim', 'Rakar', 'Shagg', 'Torga', 'Vroth', 'Zarga', 'Hamuul', 'Taku', 'Mahka',
        'Tonka', 'Sunah', 'Vol\'kar', 'Zen\'tai', 'Jin\'ka', 'Rakesh', 'Halduron', 'Lor\'themar', 'Aelthalyste', 'Sylvara', 'Tael', 'Varian',
        'Belestra', 'Kaelis', 'Morwen', 'Darion', 'Sedrin', 'Grimbak', 'Ruk', 'Skarr', 'Tagar', 'Ulgra'],
];

add_filter('mycred_all_references', function ($refs) {
    return $refs + ['sw_wache_appell' => 'Wachdienst: Appell', 'sw_wache_alarm' => 'Wachdienst: Alarm gemeldet',
        'sw_wache_einsatz' => 'Wachdienst: Einsatz', 'sw_wache_sold' => 'Wachdienst: Sold', 'sw_wache_beute' => 'Wachdienst: Beute'];
});

function sw_wache_get(int $uid): array {
    $w = get_user_meta($uid, 'sw_wache', true);
    return is_array($w) ? $w : [];
}

function sw_wache_put(int $uid, array $w): void {
    update_user_meta($uid, 'sw_wache', $w);
    if (empty($w['abgerechnet']) && !empty($w['ende'])) update_user_meta($uid, 'sw_wache_bis', (int) $w['ende']);
    else delete_user_meta($uid, 'sw_wache_bis');
}

function sw_wache_laeuft(array $w, ?int $now = null): bool {
    $now ??= time();
    return !empty($w['start']) && empty($w['abgerechnet']) && empty($w['abbruch']) && $now < (int) $w['ende'];
}

function sw_wache_stadtname(int $city): string {
    return defined('SW_EV_CITIES') ? (SW_EV_CITIES[$city] ?? 'einer Hauptstadt') : 'einer Hauptstadt';
}

// ---------------------------------------------------------------- Spieldaten
function sw_wache_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}

/** Eigene Charaktere des Website-Kontos (Login = Name des Spiel-Accounts): guid => [name, level, race, fraktion]. */
function sw_wache_chars(int $uid, $db = null): array {
    $u = get_userdata($uid);
    if (!$u) return [];
    $own = !$db;
    $db = $db ?: sw_wache_db();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $login = mysqli_real_escape_string($db, $u->user_login);
    $out = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.level, c.race FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE a.username = '$login' AND c.deleteDate IS NULL ORDER BY c.level DESC, c.name LIMIT 20") as $r) {
        $out[(int) $r['guid']] = ['name' => $r['name'], 'level' => (int) $r['level'], 'race' => (int) $r['race'],
            'fraktion' => in_array((int) $r['race'], SW_WACHE_ALLIANZ_VOELKER, true) ? 'A' : 'H'];
    }
    if ($own) mysqli_close($db);
    return $out;
}

/** Feste Posten je Stadt aus sw_wache_posten (legt Wachdienst.lua an): [city => [nr => [name, art, x, y, px, py]]] mit Kartenposition in %. */
function sw_wache_posten($db = null): array {
    $c = get_transient('sw_wache_posten');
    if (is_array($c) && $c) return $c;
    $own = !$db;
    $db = $db ?: sw_wache_db();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT city, nr, art, name, x, y FROM {$n['char']}.sw_wache_posten ORDER BY city, nr") as $r) {
        $city = (int) $r['city'];
        if (!isset(SW_WACHE_STAEDTE[$city])) continue;
        [$l, $ri, $t, $b] = SW_WACHE_STAEDTE[$city][2];
        $out[$city][(int) $r['nr']] = ['name' => $r['name'], 'art' => $r['art'], 'x' => (float) $r['x'], 'y' => (float) $r['y'],
            'px' => sw_wache_rand(($l - (float) $r['y']) / ($l - $ri) * 100), 'py' => sw_wache_rand(($t - (float) $r['x']) / ($t - $b) * 100)];
    }
    if ($own) mysqli_close($db);
    if ($out) set_transient('sw_wache_posten', $out, 10 * MINUTE_IN_SECONDS);
    return $out;
}

/** Weltkoordinate → Kartenposition in % (für die Soldaten-Punkte). */
function sw_wache_px(int $city, float $x, float $y): array {
    [$l, $r, $t, $b] = SW_WACHE_STAEDTE[$city][2];
    return [sw_wache_rand(($l - $y) / ($l - $r) * 100), sw_wache_rand(($t - $x) / ($t - $b) * 100)];
}

/** Kartenposition in % auf den Kartenrand begrenzen (Posten/Soldaten außerhalb der Stadtkarte). */
function sw_wache_rand(float $v): float {
    return round(max(1.0, min(99.0, $v)), 2);
}

function sw_wache_karte(int $city): string {
    return home_url('/kacheln/zonemaps/' . SW_WACHE_STAEDTE[$city][1] . '.webp');
}

/** Stand der eigenen Soldaten aus dem Spiel: slot => Zeile. */
function sw_wache_trupp(int $uid, $db = null): array {
    $own = !$db;
    $db = $db ?: sw_wache_db();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT slot, rolle, soll_city, soll_post, soll_aktiv, gesendet, dienst, ist_dienst, ist_zustand, ist_city, ist_post, wp, x, y, kills, kills_bel, upd
            FROM {$n['char']}.sw_wache_trupp WHERE user = " . (int) $uid) as $r) {
        $out[(int) $r['slot']] = $r;
    }
    if ($own) mysqli_close($db);
    return $out;
}

/** Schreibt die Befehle des Kommandanten (soll_*) für das Spiel. Gibt false zurück, wenn die Kaserne (Tabelle) fehlt. */
function sw_wache_befehl(int $uid, array $w, bool $aktiv = true): bool {
    $db = sw_wache_db();
    if (!$db) return false;
    $n = sw_lm_db_names();
    $t = "{$n['char']}.sw_wache_trupp";
    $ok = true;
    if ($aktiv && !empty($w['aufstellung'])) {
        $vals = [];
        $heer = ($w['rolle'] ?? 'wache') === 'heer';
        foreach ($w['aufstellung'] as $slot => $post) {
            // Kriegsherr: Zeilen nur anlegen, losgeschickt wird später einzeln (sw_wache_senden)
            $vals[] = sprintf("(%d,%d,'%s','%s','%s',%d,%d,%d,%d,%d,%d,0)", $uid, $slot, $heer ? 'heer' : 'wache', mysqli_real_escape_string($db, $w['namen'][$slot] ?? 'Wachsoldat'),
                mysqli_real_escape_string($db, $w['kommandant'] ?? ''), (int) ($w['kommandant_guid'] ?? 0), (int) $w['start'], (int) $w['ende'], $heer ? 0 : (int) $w['stadt'], $heer ? 1 : (int) $post, $heer ? 0 : 1);
        }
        $ok = (bool) @mysqli_query($db, "INSERT INTO $t (user, slot, rolle, name, kommandant, kguid, dienst, bis, soll_city, soll_post, soll_aktiv, gesendet) VALUES "
            . implode(',', $vals) . " ON DUPLICATE KEY UPDATE rolle = VALUES(rolle), name = VALUES(name), kommandant = VALUES(kommandant), kguid = VALUES(kguid),
              soll_city = IF(VALUES(rolle) = 'heer' AND dienst = VALUES(dienst), soll_city, VALUES(soll_city)),
              soll_aktiv = IF(VALUES(rolle) = 'heer' AND dienst = VALUES(dienst), soll_aktiv, VALUES(soll_aktiv)),
              gesendet = IF(VALUES(rolle) = 'heer' AND dienst = VALUES(dienst), gesendet, 0),
              dienst = VALUES(dienst), bis = VALUES(bis), soll_post = VALUES(soll_post)");
        if ($ok) @mysqli_query($db, "UPDATE $t SET soll_aktiv = 0 WHERE user = $uid AND slot >= " . count($w['aufstellung']));
    } else {
        $ok = (bool) @mysqli_query($db, "UPDATE $t SET soll_aktiv = 0 WHERE user = $uid");
    }
    mysqli_close($db);
    return $ok;
}

// ---------------------------------------------------------------- Kader (Soldaten mit Namen, Rang, Erfahrung)
function sw_wache_rang(int $kills, string $rolle = 'wache'): string {
    foreach ($rolle === 'heer' ? SW_WACHE_RAENGE_HEER : SW_WACHE_RAENGE as $ab => $r) if ($kills >= $ab) return $r;
    return 'Rekrut';
}

function sw_wache_kontingent(int $uid): int {
    $ehrenhaft = function_exists('sw_ruhm_count') ? sw_ruhm_count($uid, 'sw_wache_sold') : 0;
    return min(SW_WACHE['kontingent_max'], SW_WACHE['kontingent'] + intdiv($ehrenhaft, SW_WACHE['je_dienste']));
}

/** Kader einer Fraktion auf $n Soldaten auffüllen (neue Rekruten bekommen einen freien Namen). */
function sw_wache_kader_key(string $f, string $rolle = 'wache'): string {
    return 'sw_wache_kader_' . ($rolle === 'heer' ? 'heer' : 'wache'); // $f bleibt für alte Aufrufe, Kader gilt fraktionsübergreifend
}
function sw_wache_kader(int $uid, string $f, int $n, bool $speichern = true, string $rolle = 'wache'): array {
    $k = get_user_meta($uid, sw_wache_kader_key($f, $rolle), true);
    $k = is_array($k) ? $k : [];
    $vergeben = array_column($k, 'name');
    $pool = array_values(array_diff(array_merge(SW_WACHE_NAMEN['A'], SW_WACHE_NAMEN['H']), $vergeben));
    for ($i = 0; $i < $n; $i++) {
        if (isset($k[$i])) continue;
        $name = $pool ? $pool[random_int(0, count($pool) - 1)] : 'Wachsoldat ' . ($i + 1);
        $pool = array_values(array_diff($pool, [$name]));
        $k[$i] = ['name' => $name, 'kills' => 0, 'dienste' => 0, 'seit' => time()];
    }
    ksort($k);
    if ($speichern) update_user_meta($uid, sw_wache_kader_key($f, $rolle), $k);
    return $k;
}

function sw_wache_anzeigename(array $s, int $extra = 0, string $rolle = 'wache'): string {
    return sw_wache_rang((int) $s['kills'] + $extra, $rolle) . ' ' . $s['name'];
}

/** Belagerungen in Kampfphase (alle acht Belagerungsstädte): city => Belagerung. */
function sw_wache_ziele(array $w, ?array $sieges = null): array {
    $sieges ??= function_exists('sw_ev_state') ? sw_ev_state()['sieges'] : [];
    $out = [];
    foreach ($sieges as $s) {
        $c = (int) $s['city'];
        if (!isset(SW_WACHE_STAEDTE[$c]) || !empty($s['cinematic']) || !empty($s['preview'])) continue;
        $out[$c] = $s; // keine Fraktionsbindung: jede belagerte Stadt kann verteidigt bzw. angegriffen werden
    }
    return $out;
}

/** Standard-Aufstellung: Vorposten und Thronwache zuerst, dann die Mitte des Weges. */
function sw_wache_verteilung(int $n): array {
    $folge = [1, 8, 4, 2, 6, 3, 7, 5];
    $a = [];
    for ($i = 0; $i < $n; $i++) $a[$i] = $folge[$i % count($folge)];
    return $a;
}

// ---------------------------------------------------------------- Appelle
/** Ein bis zwei zufällige Appell-Zeitpunkte im Dienst, nur tagsüber, mindestens 30 min nach Antritt und 90 min auseinander. */
function sw_wache_appelle(int $start, int $ende): array {
    $tz = new DateTimeZone('Europe/Berlin');
    $a = $start + 30 * MINUTE_IN_SECONDS;
    $b = $ende - SW_WACHE['frist'];
    $fenster = [];
    $tag = (new DateTimeImmutable('@' . $a))->setTimezone($tz)->setTime(0, 0);
    for ($i = 0; $i < 3; $i++, $tag = $tag->modify('+1 day')) {
        $von = max($a, $tag->setTime(SW_WACHE['tag_von'], 0)->getTimestamp());
        $bis = min($b, $tag->setTime(SW_WACHE['tag_bis'], 0)->getTimestamp());
        if ($bis - $von >= 5 * MINUTE_IN_SECONDS) $fenster[] = [$von, $bis];
    }
    $summe = array_sum(array_map(fn($f) => $f[1] - $f[0], $fenster));
    if ($summe <= 0) return [];
    $n = $summe >= 4 * HOUR_IN_SECONDS ? 2 : 1;
    $zeit = function (int $off) use ($fenster): int { // Versatz im „Tageslicht-Maß“ → Uhrzeit
        foreach ($fenster as [$von, $bis]) {
            if ($off < $bis - $von) return $von + $off;
            $off -= $bis - $von;
        }
        return $fenster[count($fenster) - 1][1];
    };
    for ($try = 0; $try < 40; $try++) {
        $t = [];
        for ($k = 0; $k < $n; $k++) $t[] = $zeit(random_int(0, $summe - 1));
        sort($t);
        if ($n === 1 || $t[1] - $t[0] >= 90 * MINUTE_IN_SECONDS) return $t;
    }
    return [$t[0]];
}

// ---------------------------------------------------------------- Abgleich und Abrechnung
/** Bringt den Dienst auf den aktuellen Stand: neue Alarme aufnehmen, Fristen prüfen, Bonus, Beute und Sold zahlen. */
function sw_wache_sync(int $uid, ?array $sieges = null): array {
    $w = sw_wache_get($uid);
    if (empty($w['start']) || !empty($w['abgerechnet'])) return $w;
    $now = time();
    $changed = false;
    if (sw_wache_laeuft($w, $now)) {
        $sieges ??= function_exists('sw_ev_state') ? sw_ev_state()['sieges'] : [];
        foreach ($sieges as $s) {
            $started = (int) ($s['started'] ?? 0);
            $city = (int) $s['city'];
            if (!$started || $started < (int) $w['start'] || !empty($s['preview'])) continue; // lief schon vor Dienstantritt
            if (!isset(SW_WACHE_STAEDTE[$city])) continue; // unbekannte Stadt
            $key = $city . '-' . $started;
            if (isset($w['alarme'][$key])) continue;
            $w['alarme'][$key] = ['stadt' => $city, 'name' => (string) $s['name'], 'started' => $started, 't' => $now, 'ok' => 0];
            $changed = true;
        }
        // Kriegsherr: Marschbefehle für Städte, deren Belagerung vorbei ist, zurücknehmen
        if (($w['rolle'] ?? '') === 'heer' && !empty($w['im_feld'])) {
            $ziele = array_keys(sw_wache_ziele($w, $sieges));
            $db = sw_wache_db();
            if ($db) {
                $n = sw_lm_db_names();
                @mysqli_query($db, "UPDATE {$n['char']}.sw_wache_trupp SET soll_aktiv = 0 WHERE user = $uid AND rolle = 'heer' AND soll_aktiv = 1"
                    . ($ziele ? ' AND soll_city NOT IN (' . implode(',', array_map('intval', $ziele)) . ')' : ''));
                mysqli_close($db);
            }
            if (!$ziele) { $w['im_feld'] = 0; $changed = true; }
        }
    }
    // Einsatz-Bonus: selbst im Spiel in der Stadt gewesen (sw-ruhm.php bucht sw_belagerung mit ref_id = Belagerungsbeginn)
    if (function_exists('mycred')) {
        foreach ($w['alarme'] ?? [] as $key => $al) {
            if (!empty($al['einsatz']) || !mycred()->has_entry('sw_belagerung', (int) $al['started'], $uid)) continue;
            if (sw_ruhm_give('sw_wache_einsatz', $uid, SW_WACHE['einsatz'], sprintf('Wachdienst: in %s mitgekämpft', $al['name']), (int) $al['started'])) {
                $w['verdient'] = (int) ($w['verdient'] ?? 0) + SW_WACHE['einsatz'];
            }
            $w['alarme'][$key]['einsatz'] = 1;
            $changed = true;
        }
    }
    // Dienstende → abrechnen
    if (!sw_wache_laeuft($w, $now)) {
        // verpasst = Frist lief noch im Dienst ab (ein Alarm kurz vor Dienstschluss zählt nicht gegen dich)
        $schluss = (int) ($w['abbruch'] ?: $w['ende']);
        $verpasst = 0;
        foreach ($w['appelle'] ?? [] as $t => $ok) if (!$ok && $t + SW_WACHE['frist'] <= $schluss) $verpasst++;
        foreach ($w['alarme'] ?? [] as $al) if (empty($al['ok']) && $al['t'] + SW_WACHE['frist'] <= $schluss) $verpasst++;
        $w['verpasst'] = $verpasst;
        $w['sold'] = 0;
        if (empty($w['abbruch']) && !$verpasst
            && sw_ruhm_give('sw_wache_sold', $uid, SW_WACHE['sold'], 'Wachdienst ohne Fehl beendet', (int) $w['start'])) {
            $w['sold'] = SW_WACHE['sold'];
            $w['verdient'] = (int) ($w['verdient'] ?? 0) + SW_WACHE['sold'];
        }
        // Truppe: Beute, Erfahrung, Gefallene ersetzen
        if (!empty($w['aufstellung'])) {
            $trupp = sw_wache_trupp($uid);
            $beute = 0;
            $gefallen = [];
            $f = '';
            $rolle = $w['rolle'] ?? 'wache';
            $kader = sw_wache_kader($uid, $f, count($w['aufstellung']), false, $rolle);
            foreach ($w['aufstellung'] as $slot => $post) {
                $r = $trupp[$slot] ?? null;
                if (!$r || (int) $r['ist_dienst'] !== (int) $w['start']) continue;
                $beute += (int) $r['kills_bel'];
                $kader[$slot]['kills'] = (int) $kader[$slot]['kills'] + (int) $r['kills'];
                $kader[$slot]['dienste'] = (int) $kader[$slot]['dienste'] + 1;
                if ($r['ist_zustand'] === 'gefallen') {
                    $gefallen[] = $w['namen'][$slot] ?? $kader[$slot]['name'];
                    unset($kader[$slot]);
                }
            }
            update_user_meta($uid, sw_wache_kader_key($f, $rolle), $kader);
            if ($gefallen) sw_wache_kader($uid, $f, count($w['aufstellung']), true, $rolle); // Rekruten rücken nach
            $w['gefallene'] = $gefallen;
            $w['beute_kills'] = $beute;
            $b = min(SW_WACHE['beute_max'], $beute * SW_WACHE['beute']);
            $txt = $rolle === 'heer' ? 'Kriegsherr: %d Verteidiger von deinen Kriegern erschlagen' : 'Wachdienst: %d Belagerer von deinen Soldaten erschlagen';
            if ($b > 0 && sw_ruhm_give('sw_wache_beute', $uid, $b, sprintf($txt, $beute), (int) $w['start'])) {
                $w['verdient'] = (int) ($w['verdient'] ?? 0) + $b;
            }
            sw_wache_befehl($uid, $w, false);
        }
        $w['abgerechnet'] = $now;
        $changed = true;
    }
    if ($changed) sw_wache_put($uid, $w);
    return $w;
}

/** Offene Rufe: fällige, unbeantwortete Appelle und Alarme, deren Frist noch läuft. */
function sw_wache_offen(array $w, ?int $now = null): array {
    $now ??= time();
    if (!sw_wache_laeuft($w, $now)) return [];
    $out = [];
    foreach ($w['appelle'] ?? [] as $t => $ok) {
        if (!$ok && $t <= $now && $now < $t + SW_WACHE['frist']) $out[] = ['art' => 'appell', 'id' => 'a' . $t, 'bis' => $t + SW_WACHE['frist']];
    }
    foreach ($w['alarme'] ?? [] as $key => $al) {
        if (empty($al['ok']) && $now < $al['t'] + SW_WACHE['frist']) {
            $out[] = ['art' => 'alarm', 'id' => 'b' . $key, 'bis' => $al['t'] + SW_WACHE['frist'], 'stadt' => $al['stadt'], 'name' => $al['name'],
                'verlegen' => ($w['rolle'] ?? 'wache') === 'wache' && (int) $al['stadt'] !== (int) ($w['stadt'] ?? -1), 'heer' => ($w['rolle'] ?? '') === 'heer'];
        }
    }
    return $out;
}

// ---------------------------------------------------------------- Befehle
/** „Zur Stelle!“: beantwortet alle offenen Rufe; bei einem Alarm in einer anderen Stadt wird die Truppe dorthin verlegt. */
function sw_wache_melden(int $uid, int $ziel = -1): array {
    $w = sw_wache_sync($uid);
    $now = time();
    $plus = 0;
    $was = [];
    if (sw_wache_laeuft($w, $now)) {
        $verlegen = null;
        $alarmStaedte = [];
        foreach (sw_wache_offen($w, $now) as $o) {
            if ($o['art'] === 'appell') {
                $t = (int) substr($o['id'], 1);
                $w['appelle'][$t] = $now;
                if (sw_ruhm_give('sw_wache_appell', $uid, SW_WACHE['appell'], 'Wachdienst: beim Appell zur Stelle', $t)) $plus += SW_WACHE['appell'];
                $was[] = 'Appell';
            } else {
                $key = substr($o['id'], 1);
                $al = $w['alarme'][$key];
                $w['alarme'][$key]['ok'] = $now;
                if (sw_ruhm_give('sw_wache_alarm', $uid, SW_WACHE['alarm'], sprintf('Wachdienst: Alarm in %s gemeldet', $al['name']), (int) $al['started'])) $plus += SW_WACHE['alarm'];
                $was[] = 'Alarm ' . $al['name'];
                $alarmStaedte[] = (int) $al['stadt'];
            }
        }
        // Wohin verlegen? Gewählte Stadt (Knopf je Alarm) · sonst bleiben, wenn die Truppe schon in einer belagerten Stadt steht · sonst erster Alarm
        if (($w['rolle'] ?? 'wache') === 'wache' && !empty($w['aufstellung']) && !empty($alarmStaedte)) {
            $belagert = array_keys(sw_wache_ziele($w));
            if ($ziel >= 0 && isset(SW_WACHE_STAEDTE[$ziel]) && (in_array($ziel, $alarmStaedte, true) || in_array($ziel, $belagert, true))) $wohin = $ziel;
            elseif (in_array((int) $w['stadt'], $belagert, true) || in_array((int) $w['stadt'], $alarmStaedte, true)) $wohin = (int) $w['stadt'];
            else $wohin = $alarmStaedte[0];
            if ($wohin !== (int) $w['stadt']) $verlegen = $wohin;
        }
        if ($verlegen !== null) {
            $w['stadt'] = $verlegen;
            $w['aufstellung'] = sw_wache_verteilung(count($w['aufstellung']));
            sw_wache_befehl($uid, $w);
            $was[] = 'Verlegung nach ' . sw_wache_stadtname($verlegen);
        }
        if ($was) {
            $w['verdient'] = (int) ($w['verdient'] ?? 0) + $plus;
            sw_wache_put($uid, $w);
        }
    }
    return ['plus' => $plus, 'was' => $was] + sw_wache_public($uid, $w, true);
}

function sw_wache_fehler(string $text, int $uid, ?array $w = null): array {
    return ['fehler' => $text] + sw_wache_public($uid, $w, true);
}

function sw_wache_antreten(int $uid, int $kommandant = 0, int $stadt = -1, string $rolle = 'wache'): array {
    $rolle = $rolle === 'heer' ? 'heer' : 'wache';
    $w = sw_wache_sync($uid);
    if (sw_wache_laeuft($w)) return sw_wache_fehler('Du hast schon Wache.', $uid, $w);
    $chars = sw_wache_chars($uid);
    if (!isset($chars[$kommandant])) return sw_wache_fehler('Wähle einen deiner Charaktere als Kommandanten.', $uid, $w);
    $k = $chars[$kommandant];
    if ($rolle === 'heer') return sw_wache_antreten_heer($uid, $kommandant, $k, $w);
    if (!isset(SW_WACHE_STAEDTE[$stadt])) return sw_wache_fehler('Wähle eine der acht Städte, die belagert werden können.', $uid, $w);
    if (empty(sw_wache_posten()[$stadt])) return sw_wache_fehler('Die Kaserne ist gerade nicht erreichbar (Spielserver). Versuch es gleich noch einmal.', $uid, $w);
    $n = sw_wache_kontingent($uid);
    $db = sw_wache_db();
    if ($db) {
        $nm = sw_lm_db_names();
        $belegt = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$nm['char']}.sw_wache_trupp WHERE soll_aktiv = 1 AND bis > UNIX_TIMESTAMP()
            AND soll_city = $stadt AND user <> $uid AND ist_zustand <> 'gefallen'")[0]['n'] ?? 0);
        mysqli_close($db);
        if ($belegt + $n > SW_WACHE['stadt_max']) {
            return sw_wache_fehler('Die Kaserne von ' . sw_wache_stadtname($stadt) . ' ist voll belegt – wähle eine andere Stadt.', $uid, $w);
        }
    }
    $kader = sw_wache_kader($uid, '', $n);
    $start = time();
    $ende = $start + SW_WACHE['dauer'];
    $namen = [];
    for ($i = 0; $i < $n; $i++) $namen[$i] = sw_wache_anzeigename($kader[$i]);
    $neu = ['start' => $start, 'ende' => $ende, 'appelle' => array_fill_keys(sw_wache_appelle($start, $ende), 0),
        'alarme' => [], 'verdient' => 0, 'abbruch' => 0, 'abgerechnet' => 0,
        'kommandant' => $k['name'], 'kommandant_guid' => $kommandant, 'fraktion' => $k['fraktion'], 'stadt' => $stadt, 'rolle' => 'wache',
        'aufstellung' => sw_wache_verteilung($n), 'namen' => $namen];
    if (!empty($w['start'])) $neu['vorher'] = sw_wache_kurz($w);
    if (!sw_wache_befehl($uid, $neu)) return sw_wache_fehler('Die Kaserne ist gerade nicht erreichbar (Spielserver). Versuch es gleich noch einmal.', $uid, $w);
    sw_wache_put($uid, $neu);
    return sw_wache_public($uid, $neu, true);
}

function sw_wache_antreten_heer(int $uid, int $kommandant, array $k, array $w): array {
    if (empty(sw_wache_posten())) return sw_wache_fehler('Das Heerlager ist gerade nicht erreichbar (Spielserver). Versuch es gleich noch einmal.', $uid, $w);
    $n = sw_wache_kontingent($uid);
    $kader = sw_wache_kader($uid, '', $n, true, 'heer');
    $start = time();
    $ende = $start + SW_WACHE['dauer'];
    $namen = [];
    for ($i = 0; $i < $n; $i++) $namen[$i] = sw_wache_anzeigename($kader[$i], 0, 'heer');
    $neu = ['start' => $start, 'ende' => $ende, 'appelle' => array_fill_keys(sw_wache_appelle($start, $ende), 0),
        'alarme' => [], 'verdient' => 0, 'abbruch' => 0, 'abgerechnet' => 0, 'rolle' => 'heer',
        'kommandant' => $k['name'], 'kommandant_guid' => $kommandant, 'fraktion' => $k['fraktion'], 'stadt' => -1,
        'aufstellung' => array_fill(0, $n, 0), 'namen' => $namen, 'bereit_ab' => 0, 'im_feld' => 0];
    if (!empty($w['start'])) $neu['vorher'] = sw_wache_kurz($w);
    if (!sw_wache_befehl($uid, $neu)) return sw_wache_fehler('Das Heerlager ist gerade nicht erreichbar (Spielserver). Versuch es gleich noch einmal.', $uid, $w);
    sw_wache_put($uid, $neu);
    return sw_wache_public($uid, $neu, true);
}

/** Kriegsherr: Krieger aus dem Heerlager in die laufende Belagerung schicken (einzeln = 1 Platz, Welle = mehrere). */
function sw_wache_senden(int $uid, int $stadt, array $slots): array {
    $w = sw_wache_sync($uid);
    $now = time();
    if (!sw_wache_laeuft($w, $now) || ($w['rolle'] ?? '') !== 'heer') return sw_wache_fehler('Du führst gerade kein Heer.', $uid, $w);
    $ziele = sw_wache_ziele($w);
    if (!isset($ziele[$stadt])) return sw_wache_fehler('Dort tobt gerade keine Schlacht – losschicken geht nur während einer Belagerung.', $uid, $w);
    if ((int) ($w['bereit_ab'] ?? 0) > $now) return sw_wache_fehler('Deine Hauptleute ordnen noch die letzte Welle – gleich geht es weiter.', $uid, $w);
    $trupp = sw_wache_trupp($uid);
    $bereit = [];
    foreach (array_unique(array_map('intval', $slots)) as $slot) {
        $r = $trupp[$slot] ?? null;
        if (!$r || !isset($w['aufstellung'][$slot])) continue;
        $meins = (int) $r['ist_dienst'] === (int) $w['start'];
        if ($meins && $r['ist_zustand'] === 'gefallen') continue;
        if ($meins && in_array($r['ist_zustand'], ['angriff', 'kampf'], true)) continue;
        if ((int) $r['soll_aktiv'] === 1 && (int) $r['gesendet'] >= (int) ($ziele[$stadt]['started'] ?? 0)) continue; // schon unterwegs
        $bereit[] = $slot;
    }
    if (!$bereit) return sw_wache_fehler('Kein Krieger ist bereit – alle sind schon im Sturm oder gefallen.', $uid, $w);
    $db = sw_wache_db();
    if (!$db) return sw_wache_fehler('Das Heerlager ist gerade nicht erreichbar (Spielserver).', $uid, $w);
    $n = sw_lm_db_names();
    $t = "{$n['char']}.sw_wache_trupp";
    $im = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM $t WHERE rolle = 'heer' AND soll_aktiv = 1 AND soll_city = $stadt AND bis > $now
        AND ist_zustand NOT IN ('gefallen','lager','abgezogen')")[0]['n'] ?? 0);
    $frei = SW_WACHE['heer_max'] - $im;
    if ($frei <= 0) { mysqli_close($db); return sw_wache_fehler('Vor ' . sw_wache_stadtname($stadt) . ' stehen schon ' . SW_WACHE['heer_max'] . ' Krieger anderer Kriegsherren – warte, bis Platz ist.', $uid, $w); }
    $bereit = array_slice($bereit, 0, $frei);
    $ok = @mysqli_query($db, "UPDATE $t SET soll_city = $stadt, soll_aktiv = 1, gesendet = $now, dienst = " . (int) $w['start'] . ", bis = " . (int) $w['ende']
        . " WHERE user = $uid AND rolle = 'heer' AND slot IN (" . implode(',', $bereit) . ")");
    mysqli_close($db);
    if (!$ok) return sw_wache_fehler('Der Befehl kam nicht im Heerlager an. Versuch es noch einmal.', $uid, $w);
    $w['bereit_ab'] = $now + SW_WACHE['heer_takt'] * count($bereit);
    $w['im_feld'] = 1;
    $w['stadt'] = $stadt;
    sw_wache_put($uid, $w);
    return ['gesendet' => count($bereit)] + sw_wache_public($uid, $w, true);
}

/** Namensgeber wechseln (eigener Charakter) – die Truppe ruft im Spiel ab dem nächsten Takt den neuen Namen. */
function sw_wache_kommandant(int $uid, int $guid): array {
    $w = sw_wache_sync($uid);
    if (!sw_wache_laeuft($w)) return sw_wache_fehler('Du hast gerade keinen Dienst.', $uid, $w);
    $chars = sw_wache_chars($uid);
    if (!isset($chars[$guid])) return sw_wache_fehler('Wähle einen deiner Charaktere.', $uid, $w);
    $w['kommandant'] = $chars[$guid]['name'];
    $w['kommandant_guid'] = $guid;
    $db = sw_wache_db();
    if ($db) {
        $n = sw_lm_db_names();
        @mysqli_query($db, "UPDATE {$n['char']}.sw_wache_trupp SET kommandant = '" . mysqli_real_escape_string($db, $w['kommandant']) . "', kguid = $guid WHERE user = $uid");
        mysqli_close($db);
    }
    sw_wache_put($uid, $w);
    return sw_wache_public($uid, $w, true);
}

/** Einen Soldaten auf einen anderen Posten stellen. */
function sw_wache_aufstellen(int $uid, int $slot, int $post): array {
    $w = sw_wache_sync($uid);
    if (!sw_wache_laeuft($w) || ($w['rolle'] ?? 'wache') !== 'wache') return sw_wache_fehler('Du hast gerade keine Wache.', $uid, $w);
    if (!isset($w['aufstellung'][$slot]) || (sw_wache_posten()[$w['stadt']][$post]['art'] ?? '') !== 'posten') {
        return sw_wache_fehler('Diesen Posten gibt es nicht.', $uid, $w);
    }
    $w['aufstellung'][$slot] = $post;
    sw_wache_befehl($uid, $w);
    sw_wache_put($uid, $w);
    return sw_wache_public($uid, $w, true);
}

function sw_wache_abtreten(int $uid): array {
    $w = sw_wache_sync($uid);
    if (sw_wache_laeuft($w)) {
        $w['abbruch'] = time();
        sw_wache_put($uid, $w);
        $w = sw_wache_sync($uid);
    }
    return sw_wache_public($uid, $w, true);
}

// ---------------------------------------------------------------- Stand für Seite und Skript
/** Wie viele gerade Wache haben (für alle sichtbar, ohne Namen: Website-Login = Name des Spiel-Accounts). */
function sw_wache_anzahl(): int {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'sw_wache_bis' AND CAST(meta_value AS UNSIGNED) > %d", time()));
}

/** Soldaten aller Kommandanten je Stadt, die gerade auf den Beinen sind. */
function sw_wache_staerke(): array {
    $c = get_transient('sw_wache_staerke');
    if (is_array($c)) return $c;
    $out = [];
    $db = sw_wache_db();
    if ($db) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT ist_city, COUNT(*) AS n FROM {$n['char']}.sw_wache_trupp WHERE soll_aktiv = 1 AND bis > UNIX_TIMESTAMP()
                AND ist_zustand IN ('marsch','posten','kampf') GROUP BY ist_city") as $r) $out[(int) $r['ist_city']] = (int) $r['n'];
        mysqli_close($db);
    }
    set_transient('sw_wache_staerke', $out, 30);
    return $out;
}

function sw_wache_kurz(array $x): array {
    $k = ['start' => (int) $x['start'], 'ende' => (int) $x['ende'], 'abbruch' => (int) ($x['abbruch'] ?? 0),
        'verdient' => (int) ($x['verdient'] ?? 0), 'verpasst' => (int) ($x['verpasst'] ?? 0), 'sold' => (int) ($x['sold'] ?? 0),
        'kommandant' => (string) ($x['kommandant'] ?? ''), 'stadt' => isset($x['stadt']) ? sw_wache_stadtname((int) $x['stadt']) : '',
        'beute_kills' => (int) ($x['beute_kills'] ?? 0), 'gefallene' => array_values($x['gefallene'] ?? []), 'rolle' => (string) ($x['rolle'] ?? 'wache')];
    if (($x['rolle'] ?? '') === 'heer') $k['stadt'] = '';
    return $k;
}

/** Stand für Seite und Skript. $voll = mit Truppe, Karte, Wachbericht und Auswahl (nur /stadtwache/ und REST). */
function sw_wache_public(int $uid, ?array $w = null, bool $voll = false): array {
    $w ??= sw_wache_get($uid);
    $now = time();
    $on = sw_wache_laeuft($w, $now);
    $app = $w['appelle'] ?? [];
    $res = ['jetzt' => $now, 'on' => $on, 'wachen' => sw_wache_anzahl(),
        'werte' => array_intersect_key(SW_WACHE, array_flip(['appell', 'alarm', 'einsatz', 'sold', 'beute', 'beute_max', 'frist', 'dauer', 'tag_von', 'tag_bis']))];
    if ($on) {
        $res['dienst'] = ['start' => (int) $w['start'], 'ende' => (int) $w['ende'], 'verdient' => (int) ($w['verdient'] ?? 0),
            'kommandant' => (string) ($w['kommandant'] ?? ''), 'stadt' => (int) ($w['stadt'] ?? -1), 'stadtname' => sw_wache_stadtname((int) ($w['stadt'] ?? -1)),
            'rolle' => (string) ($w['rolle'] ?? 'wache'), 'fraktion' => (string) ($w['fraktion'] ?? ''), 'kommandant_guid' => (int) ($w['kommandant_guid'] ?? 0),
            'appelle' => count($app), 'appelle_ok' => count(array_filter($app)),
            'appelle_verpasst' => count(array_filter($app, fn($ok, $t) => !$ok && $t + SW_WACHE['frist'] <= $now, ARRAY_FILTER_USE_BOTH)),
            'alarme' => array_values(array_map(fn($a) => ['name' => $a['name'], 'ok' => (bool) $a['ok'], 'einsatz' => !empty($a['einsatz']),
                'verpasst' => !$a['ok'] && $a['t'] + SW_WACHE['frist'] <= $now], $w['alarme'] ?? []))];
        $res['offen'] = sw_wache_offen($w, $now);
        if (!empty($w['vorher'])) $res['letzter'] = $w['vorher'];
    } else {
        $res['offen'] = [];
        if (!empty($w['start'])) $res['letzter'] = sw_wache_kurz($w);
    }
    if (!$voll) return $res;

    $db = sw_wache_db();
    $posten = sw_wache_posten($db);
    $res['staedte'] = [];
    foreach (SW_WACHE_STAEDTE as $city => [$f]) {
        if (empty($posten[$city])) continue;
        $res['staedte'][$city] = ['name' => sw_wache_stadtname($city), 'fraktion' => $f, 'karte' => sw_wache_karte($city),
            'posten' => array_map(fn($p) => ['name' => $p['name'], 'art' => $p['art'], 'px' => $p['px'], 'py' => $p['py']], $posten[$city])];
    }
    $res['staerke'] = sw_wache_staerke();
    if ($on) $res['dienst']['chars'] = array_map(fn($g, $c) => ['guid' => $g, 'name' => $c['name'], 'level' => $c['level']], array_keys($ch = sw_wache_chars($uid, $db)), $ch);
    if ($on && ($w['rolle'] ?? '') === 'heer') {
        $trupp = sw_wache_trupp($uid, $db);
        $ziele = sw_wache_ziele($w);
        $res['dienst']['ziele'] = array_values(array_map(fn($c, $s) => ['stadt' => $c, 'name' => sw_wache_stadtname($c), 'remaining' => (int) $s['remaining'],
            'angreifer' => (int) $s['attackers'], 'verteidiger' => (int) $s['defenders']], array_keys($ziele), $ziele));
        $res['dienst']['bereit_ab'] = (int) ($w['bereit_ab'] ?? 0);
        $soldaten = [];
        $beute = 0;
        foreach ($w['aufstellung'] as $slot => $_) {
            $r = $trupp[$slot] ?? null;
            $mein = $r && (int) $r['ist_dienst'] === (int) $w['start'];
            $z = $mein ? ($r['ist_zustand'] ?: 'lager') : 'lager';
            if (!in_array($z, ['angriff', 'kampf', 'gefallen'], true)) $z = 'lager';
            // losgeschickt, aber das Spiel hat ihn noch nicht aufgestellt
            if ($z === 'lager' && $r && (int) $r['soll_aktiv'] === 1 && isset($ziele[(int) $r['soll_city']]) && (int) $r['gesendet'] >= (int) ($ziele[(int) $r['soll_city']]['started'] ?? 0)) $z = 'befohlen';
            if ($mein) $beute += (int) $r['kills_bel'];
            $s = ['slot' => $slot, 'name' => $w['namen'][$slot] ?? 'Krieger', 'zustand' => $z, 'kills' => $mein ? (int) $r['kills'] : 0,
                'kills_bel' => $mein ? (int) $r['kills_bel'] : 0, 'stadt' => $r ? (int) $r['ist_city'] : -1];
            if ($mein && in_array($z, ['angriff', 'kampf'], true) && isset(SW_WACHE_STAEDTE[(int) $r['ist_city']]) && ($r['x'] || $r['y'])) {
                [$s['px'], $s['py']] = sw_wache_px((int) $r['ist_city'], (float) $r['x'], (float) $r['y']);
            }
            $soldaten[] = $s;
        }
        $res['dienst']['soldaten'] = $soldaten;
        $res['dienst']['beute'] = min(SW_WACHE['beute_max'], $beute * SW_WACHE['beute']);
        $res['dienst']['beute_kills'] = $beute;
        if ($db) {
            $n = sw_lm_db_names();
            $res['dienst']['bericht'] = array_map(fn($r) => ['ts' => (int) $r['ts'], 'art' => $r['art'], 'text' => $r['text']],
                sw_lm_rows($db, "SELECT ts, art, text FROM {$n['char']}.sw_wache_log WHERE user = $uid AND ts >= " . (int) $w['start'] . " ORDER BY id DESC LIMIT 15"));
        }
    } elseif ($on && !empty($w['aufstellung'])) {
        $trupp = sw_wache_trupp($uid, $db);
        $soldaten = [];
        $beute = 0;
        foreach ($w['aufstellung'] as $slot => $post) {
            $r = $trupp[$slot] ?? null;
            $mein = $r && (int) $r['ist_dienst'] === (int) $w['start'];
            $zustand = $mein ? ($r['ist_zustand'] ?: 'bereit') : 'bereit';
            if ($mein && $zustand === 'verlegt') $zustand = 'bereit';
            if ($mein) $beute += (int) $r['kills_bel'];
            $s = ['slot' => $slot, 'name' => $w['namen'][$slot] ?? 'Wachsoldat', 'post' => (int) $post, 'zustand' => $zustand,
                'kills' => $mein ? (int) $r['kills'] : 0, 'kills_bel' => $mein ? (int) $r['kills_bel'] : 0];
            if ($mein && in_array($zustand, ['marsch', 'posten', 'kampf', 'abzug'], true) && (int) $r['ist_city'] === (int) $w['stadt'] && ($r['x'] || $r['y'])) {
                [$s['px'], $s['py']] = sw_wache_px((int) $w['stadt'], (float) $r['x'], (float) $r['y']);
            }
            $soldaten[] = $s;
        }
        $res['dienst']['soldaten'] = $soldaten;
        $res['dienst']['beute'] = min(SW_WACHE['beute_max'], $beute * SW_WACHE['beute']);
        $res['dienst']['beute_kills'] = $beute;
        if ($db) {
            $n = sw_lm_db_names();
            $res['dienst']['bericht'] = array_map(fn($r) => ['ts' => (int) $r['ts'], 'art' => $r['art'], 'text' => $r['text']],
                sw_lm_rows($db, "SELECT ts, art, text FROM {$n['char']}.sw_wache_log WHERE user = $uid AND ts >= " . (int) $w['start'] . " ORDER BY id DESC LIMIT 15"));
        }
    } elseif (!$on) {
        $chars = sw_wache_chars($uid, $db);
        $res['auswahl'] = ['chars' => array_map(fn($g, $c) => ['guid' => $g] + $c, array_keys($chars), $chars), 'kontingent' => sw_wache_kontingent($uid),
            'kader' => []];
        foreach (['wache', 'heer'] as $ro) {
            $res['auswahl']['kader'][$ro] = array_map(fn($s) => sw_wache_anzeigename($s, 0, $ro),
                array_slice(sw_wache_kader($uid, '', $res['auswahl']['kontingent'], false, $ro), 0, $res['auswahl']['kontingent']));
        }
        $res['auswahl']['zuletzt'] = ['kommandant' => (int) ($w['kommandant_guid'] ?? 0), 'stadt' => isset($w['stadt']) ? (int) $w['stadt'] : -1,
            'rolle' => (string) ($w['rolle'] ?? 'wache')];
    }
    if ($db) mysqli_close($db);
    return $res;
}

// ---------------------------------------------------------------- Für die Zeitungen (Build und Kurier)
const SW_WACHE_STADT_EN = [0 => 'Stormwind', 1 => 'Ironforge', 2 => 'Darnassus', 3 => 'Exodar', 4 => 'Orgrimmar', 5 => 'Undercity', 6 => 'ThunderBluff', 7 => 'Silvermoon'];

/**
 * Geschichten aus dem Wachbericht (acore_characters.sw_wache_log) eines Zeitraums – sw_z_geschichten() (sw-zeitung.php) hängt sie
 * in die Tagesfakten, daraus schöpfen der Build (Mo–Sa) und der Kurier (sonntags, über die Schnappschüsse).
 *   - je Kommandant und Stadt, wenn seine Truppe gekämpft oder Verluste hatte (Wachhabender bzw. Kriegsherr, Held = sein Charakter),
 *   - „Duell der Kommandanten“, wenn Wachhabende und Kriegsherren in derselben Stadt aufeinandertrafen,
 *   - je Stadt eine Zusammenfassung für die Belagerungsgeschichte ('je_stadt', Schlüssel = englischer Stadtname wie in siege_history).
 * Namen der Kommandanten folgen der Zeitungsregel für echte Spieler (sw_z_spielernamen), die Soldaten sind erfunden.
 * Rückgabe: ['geschichten' => [[key, art, ressort, score, fakten, subjekte, held]], 'je_stadt' => [...]]
 */
function sw_wache_geschichten($db, array $n, int $from, int $to): array {
    $out = ['geschichten' => [], 'je_stadt' => []];
    $rows = sw_lm_rows($db, "SELECT user, rolle, city, kommandant, kguid, art, text, slot FROM {$n['char']}.sw_wache_log
        WHERE ts >= $from AND ts < $to AND kguid > 0 AND city <> 255 ORDER BY ts");
    if (!$rows) return $out;
    $namen = !function_exists('sw_z_spielernamen') || sw_z_spielernamen();
    $g = [];
    foreach ($rows as $r) {
        $k = $r['user'] . ':' . $r['rolle'] . ':' . $r['city'];
        $x = &$g[$k];
        $x ??= ['user' => (int) $r['user'], 'rolle' => $r['rolle'], 'city' => (int) $r['city'], 'kommandant' => $r['kommandant'], 'kguid' => (int) $r['kguid'],
            'aus' => [], 'sieg' => 0, 'kampf' => 0, 'tot' => [], 'opfer' => [], 'helden' => [], 'posten' => 0, 'verlegt' => 0];
        $soldat = preg_match('/^(.+?) (hat|ist|rückt|stürmt|wird|kehrt|zieht|bricht) /u', $r['text'], $m) ? $m[1] : '';
        if ($r['art'] === 'aus') $x['aus'][$soldat] = true;
        if ($r['art'] === 'posten') $x['posten']++;
        if ($r['art'] === 'verlegt') $x['verlegt']++;
        if ($r['art'] === 'tot') $x['tot'][] = ['soldat' => $soldat, 'durch' => preg_match('/– durch (.+)\.$/u', $r['text'], $mm) ? $mm[1] : ''];
        if ($r['art'] === 'sieg' || $r['art'] === 'kampf') {
            $x[$r['art']]++;
            if ($soldat !== '') $x['helden'][$soldat] = ($x['helden'][$soldat] ?? 0) + 1;
            if (preg_match('/ hat (.+?) (in|bei) /u', $r['text'], $mm)) $x['opfer'][$mm[1]] = ($x['opfer'][$mm[1]] ?? 0) + 1;
        }
        unset($x);
    }
    $proStadt = [];
    foreach ($g as $x) {
        $stadt = sw_wache_stadtname($x['city']);
        $heer = $x['rolle'] === 'heer';
        $name = $namen ? $x['kommandant'] : ($heer ? 'ein Kriegsherr' : 'ein Wachhabender');
        arsort($x['helden']);
        arsort($x['opfer']);
        $bester = array_key_first($x['helden']);
        $summary = ['kommandant' => $name, 'soldaten_im_einsatz' => max(count($x['aus']), $x['posten']),
            ($heer ? 'erschlagene_verteidiger' : 'erschlagene_belagerer') => $heer ? $x['sieg'] + $x['kampf'] : $x['sieg'],
            'gefallene_soldaten' => count($x['tot'])];
        $proStadt[$x['city']][$heer ? 'kriegsherren' : 'wachhabende'][] = $summary;
        $gekaempft = $x['sieg'] + $x['kampf'] + count($x['tot']);
        if (!$gekaempft) continue; // nur Aufstellen/Marschieren ist keine Nachricht
        $fakten = [
            'rolle' => $heer ? 'Kriegsherr: führt ein eigenes Heer und schickt seine Krieger in Wellen in den Sturm auf eine belagerte Hauptstadt'
                : 'Wachhabender: befehligt einen Trupp Wachsoldaten der Stadtwache, die an festen Posten auf dem Weg der Belagerer stehen',
            'kommandant' => $name, 'stadt' => $stadt] + $summary;
        if ($bester !== null) $fakten[$heer ? 'tapferster_krieger' : 'tapferster_soldat'] = ['name' => $bester, 'erschlagen' => $x['helden'][$bester]];
        if ($x['opfer']) $fakten['gegner_beispiele'] = array_slice(array_keys($x['opfer']), 0, 3);
        if ($x['tot']) $fakten['gefallen'] = array_slice($x['tot'], 0, 4);
        if ($x['verlegt']) $fakten['eilte_aus_anderer_stadt_herbei'] = true;
        $score = 12 + 3 * ($heer ? $x['sieg'] + $x['kampf'] : $x['sieg']) + $x['kampf'] + 4 * count($x['tot']);
        $out['geschichten'][] = [($heer ? 'kriegsherr:' : 'wachhabender:') . $x['user'] . ':' . $x['city'], $heer ? 'Kriegsherr im Sturm' : 'Stadtwache im Einsatz',
            // nur eigene Subjekte: gemeinsame (z. B. stadt:) ließen die Redaktion sie gegen die Belagerungsgeschichte aussortieren
            'polizei', min(70, $score), $fakten, ['kommando:' . $x['user'] . ':' . $x['rolle']], $x['kguid']];
    }
    foreach ($proStadt as $city => $seiten) {
        $en = SW_WACHE_STADT_EN[$city] ?? sw_wache_stadtname($city);
        $out['je_stadt'][$en] = $seiten;
        if (!empty($seiten['wachhabende']) && !empty($seiten['kriegsherren'])) {
            $tote = array_sum(array_column($seiten['wachhabende'], 'gefallene_soldaten')) + array_sum(array_column($seiten['kriegsherren'], 'gefallene_soldaten'));
            $out['geschichten'][] = ['duell:' . $city, 'Duell der Kommandanten', 'chef', 30 + 3 * $tote,
                ['stadt' => sw_wache_stadtname($city), 'worum_es_geht' => 'In derselben Schlacht standen die Soldaten der Wachhabenden gegen die Krieger der Kriegsherren',
                    'wachhabende' => $seiten['wachhabende'], 'kriegsherren' => $seiten['kriegsherren']],
                ['duell:' . $city], 0];
        }
    }
    return $out;
}

// ---------------------------------------------------------------- Takt: nach der Belagerungs-Gutschrift (alle 5 min)
add_action('sw_ruhm_belagerung', function () {
    $users = get_users(['meta_key' => 'sw_wache_bis', 'fields' => 'ID', 'number' => -1]);
    if (!$users) return;
    $sieges = function_exists('sw_ev_state') ? sw_ev_state()['sieges'] : [];
    foreach ($users as $uid) sw_wache_sync((int) $uid, $sieges);
}, 20);

// ---------------------------------------------------------------- REST
add_action('rest_api_init', function () {
    $route = function (string $path, string $method, callable $fn) {
        register_rest_route('sw-wache/v1', $path, ['methods' => $method, 'permission_callback' => '__return_true',
            'callback' => function (WP_REST_Request $req) use ($fn) {
                $uid = get_current_user_id();
                $res = $uid ? new WP_REST_Response($fn($uid, $req), 200) : new WP_REST_Response(['fehler' => 'login'], 401);
                $res->header('Cache-Control', 'no-store, private');
                return $res;
            }]);
    };
    $route('/dienst', 'GET', fn($uid, $r) => sw_wache_public($uid, sw_wache_sync($uid), (bool) $r->get_param('voll')));
    $route('/antreten', 'POST', fn($uid, $r) => sw_wache_antreten($uid, (int) $r->get_param('kommandant'), (int) ($r->get_param('stadt') ?? -1), (string) $r->get_param('rolle')));
    $route('/senden', 'POST', fn($uid, $r) => sw_wache_senden($uid, (int) $r->get_param('stadt'), (array) ($r->get_param('slots') ?? [])));
    $route('/aufstellen', 'POST', fn($uid, $r) => sw_wache_aufstellen($uid, (int) $r->get_param('slot'), (int) $r->get_param('post')));
    $route('/melden', 'POST', fn($uid, $r) => sw_wache_melden($uid, (int) ($r->get_param('stadt') ?? -1)));
    $route('/abtreten', 'POST', fn($uid) => sw_wache_abtreten($uid));
    $route('/kommandant', 'POST', fn($uid, $r) => sw_wache_kommandant($uid, (int) $r->get_param('kommandant')));
});

/** Daten für app.js (nur angemeldet; sonst nur der Hinweis zum Anmelden). Auf /stadtwache/ mit Truppe und Karte. */
add_filter('sw_app_js', function (array $c) {
    $uid = get_current_user_id();
    $c['wache'] = $uid ? ['rest' => rest_url('sw-wache/v1/'), 'nonce' => wp_create_nonce('wp_rest'),
        'stand' => sw_wache_public($uid, sw_wache_sync($uid), is_page('stadtwache'))]
        : ['login' => wp_login_url(home_url('/stadtwache/'))];
    return $c;
});

add_action('wp_enqueue_scripts', function () {
    if (!is_page('stadtwache') || !sw_sw_on('app')) return;
    wp_enqueue_script('sw-wachdienst', sw_sw_asset('wachdienst.js'), ['sw-app'], null, ['strategy' => 'defer', 'in_footer' => true]);
});

/** Kasten oben auf /stadtwache/ (app.php ruft das auf, wenn diese Funktion an ist). Inhalt baut wachdienst.js. */
function sw_wache_box_html(): string {
    $W = SW_WACHE;
    $n = sw_wache_anzahl();
    return '<section class="sw-app-notify sw-wache-box" id="wachdienst" data-sw-wache>'
        . '<div class="sw-wache-kopf"><div class="sw-app-notify-text"><strong data-titel>Wachkommando der Stadtwache</strong>'
        . '<span data-msg>Übernimm 12 Stunden ein Kommando, das im Spiel wirklich handelt: Als Wachhabender verteidigst du mit deinen Soldaten die Städte, als Kriegsherr stürmst du mit den Belagerern. Bei Belagerung und Appell rufen wir dich – meldest du dich innerhalb von 15 Minuten, verdienst du Ruhm.</span></div>'
        . '<div class="sw-wache-btns" data-btns></div></div>'
        . '<div data-lage></div>'
        . '<ul class="sw-wache-sold">'
        . '<li><b>+' . $W['appell'] . '</b> je Appell, bei dem du zur Stelle bist</li>'
        . '<li><b>+' . $W['alarm'] . '</b> je gemeldeter Belagerung – <b>+' . $W['einsatz'] . '</b>, wenn du selbst im Spiel mitkämpfst</li>'
        . '<li><b>+' . $W['beute'] . '</b> je Belagerer, den deine Soldaten erschlagen (bis ' . $W['beute_max'] . ')</li>'
        . '<li><b>+' . $W['sold'] . '</b> Sold, wenn du den Dienst ohne verpassten Ruf beendest</li></ul>'
        . '<p class="sw-wache-fuss"><span data-wachen>' . ($n ? ($n === 1 ? 'Gerade führt 1 Kommandant eine Wache.' : "Gerade führen $n Kommandanten eine Wache.") : 'Gerade hat niemand Wache.') . '</span> '
        . 'Appelle nur zwischen ' . $W['tag_von'] . ' und ' . $W['tag_bis'] . ' Uhr. Die Rufe kommen, solange ein Tab mit Silberwacht offen ist (auch im Hintergrund) – am zuverlässigsten am Rechner.'
        . ' <button type="button" class="sw-wache-nur" data-nur hidden></button></p></section>';
}
