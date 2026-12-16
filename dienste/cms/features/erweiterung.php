<?php
/**
 * Erweiterungswechsel (Admin) – Server-Verwaltung → Server → Erweiterungswechsel (Rückfall: wp-admin/admin.php?page=sw-erweiterung).
 *
 * Fahrplan Classic → The Burning Crusade (61_64 → 65_69 → 70_1_1) → später Wrath of the Lich King. Der Admin legt
 * Ziel und Termin fest; ab dann läuft alles von selbst (Takt alle 5 Minuten, sw_5min):
 *  - ZUERST eine kalte Sicherung vor-ereignisse-<ziel>-<zeit> (Auftrag „erweiterung-sichern“); erst wenn sie fertig ist,
 *    beginnt irgendetwas Sichtbares – Neuigkeit, Invasion, Ansagen, Zeitung. Rücksprung dorthin macht alles ungeschehen.
 *  - sofort: Neuigkeit mit Ankündigung; Login-Bildschirm/Charakterauswahl, Ticker und Kalender zählen herunter
 *  - Invasion der Brennenden Legion (lua_scripts/SW_Legion.lua) im Zeitfenster vor dem Wechsel, Finale am Portal;
 *    echte Spieler bekommen Ruhm je erschlagenem Dämon (Tag für Tag, höchstens 60 am Tag)
 *  - Ansagen im Spiel 7 Tage, 3 Tage, 1 Tag, 6 Stunden und 1 Stunde vorher
 *  - Kurier-Sonderausgabe einige Tage vorher (Thema mit festen Fakten, sw_zeitung_erstellen 'thema')
 *  - 1 Tag vorher eine Vorab-Prüfung auf dem Host
 *  - zum Termin: Auftrag „erweiterung-wechseln“ an den Auftragsläufer (werkzeuge/sw-tabularasa.sh → werkzeuge/sw-erweiterung.sh):
 *    Countdown im Spiel, kalte Sicherung vor-<ziel>-…, Phase setzen, Bot-Konten, Konten anheben, Vorhut, Start, Kontrolle
 *  - danach: Neuigkeit „ist offen“, Kurier am nächsten Morgen, Login-Hinweis noch 3 Tage
 * Rücksprung nur über die Sicherung (Knopf auf der Seite) – das Fortschritts-Modul kann sein SQL nicht zurücknehmen.
 *
 * SW-302: Der Plan passt sich der Art des Ziels an (sw_erw_art: kapitel / zeitalter / portal) – Invasion nur beim Portal,
 * Vorhut nur bei neuem Zeitalter, neue Bot-Konten nur beim Portal. Weitere Wege: Breaking News im Client (client), Brief an alle
 * echten Spieler (post), Bots erfahren davon (bots: Taverne-Anlass + Eintrag im Bot-Wissen sw_wissen), Azeroth-Build mit dem
 * Wechsel als Aufmacher (build), Weltereignisse zum Termin (ereignisse: Start/Stopp per SOAP).
 * SW-303: Autotrigger je Phase (Option sw_erw_auto): sind genug Anzeichen erfüllt (sw_erw_reife), plant der Takt den Wechsel
 * zum nächsten Kapitel selbst – mit denselben Optionen wie von Hand – und legt ein Ticket aufs Arbeitsbrett.
 */
defined('ABSPATH') || exit;

/** ziel => [Titel, Erweiterung, Höchststufe, Was kommt, Portal-Öffnung?] – „Portal“ nur bei 61_64 (Dunkles Portal, Invasion der Legion) */
const SW_ERW_FAHRPLAN = [
    '61_64'  => ['Das Dunkle Portal öffnet sich', 'The Burning Crusade', 64,
        'Die Scherbenwelt ist offen, die Höchststufe steigt auf 64. Erste Dungeons: Höllenfeuerbollwerk, Blutkessel, Sklavenunterkünfte, Tiefensumpf und Managruft. Draenei und Blutelfen sind spielbar.', true],   // Onyxia, Pechschwingenhort, Zul'Gurub, Ahn'Qiraj öffnen schon in 60_2_1 … 60_3_3 (Kapitel.lua)
    '65_69'  => ['Tiefer in die Scherbenwelt', 'The Burning Crusade', 69,
        'Die Höchststufe steigt auf 69. Neue Dungeons: das Vorgebirge des Alten Hügellands in den Höhlen der Zeit, die Sethekkhallen und die Auchenaikrypta.', false],
    '70_1_1' => ['Stufe 70 – Flug über die Scherbenwelt', 'The Burning Crusade', 70,
        'Die Höchststufe steigt auf 70, in der Scherbenwelt darf geflogen werden, alle normalen Dungeons sind offen – auch der Schwarze Morast in den Höhlen der Zeit.', false],
    // WotLK (Nachttest 20.11.2026: ohne Einträge hieß der Wechsel überall nur „Neue Phase 71.74“)
    '71_74'  => ['Der Lichkönig erwacht', 'Wrath of the Lich King', 74,
        'Nordend ist offen, die Höchststufe steigt auf 74. Schiffe und Zeppeline bringen euch in die Boreanische Tundra und den Heulenden Fjord. Erste Dungeons: Burg Utgarde, der Nexus, Azjol-Nerub, Ahn\'kahet: Das Alte Königreich und Feste Drak\'Tharon.', false],   // kein Portal: keine Legion, keine Scherbenwelt-Texte (Kapiteltest 21.11.)
    '75_79'  => ['Tiefer nach Nordend', 'Wrath of the Lich King', 79,
        'Die Höchststufe steigt auf 79. Neue Dungeons: die Violette Festung, Gundrak und die Hallen des Steins.', false],
    '80_1_1' => ['Stufe 80 – Flug über Nordend', 'Wrath of the Lich King', 80,
        'Die Höchststufe steigt auf 80, mit Kaltwetterflug darf in Nordend geflogen werden, alle normalen Dungeons sind offen. Die ersten Schlachtzüge (Naxxramas, Obsidiansanktum, Auge der Ewigkeit, Archavons Kammer) folgen im Kapitel „Naxxramas und Malygos“.', false],
];
/** Reihenfolge aller Phasen (wie werkzeuge/sw-erweiterung.sh) – für Ziele außerhalb des Fahrplans. */
const SW_ERW_BRACKETS = ['0', '1_19', '20_29', '30_39', '40_49', '50_59_1', '50_59_2', '60_1_1', '60_1_2', '60_2_1', '60_2_2', '60_3_1',
    '60_3_2', '60_3_3', '61_64', '65_69', '70_1_1', '70_1_2', '70_2_1', '70_2_2', '70_2_3', '70_3_1', '70_3_2', '70_4_1', '70_4_2', '70_5',
    '70_6_1', '70_6_2', '70_6_3', '71_74', '75_79', '80_1_1', '80_1_2', '80_1_3', '80_2', '80_3', '80_4_1', '80_4_2'];
const SW_ERW_ANSAGEN = ['ansage_7t' => 7 * DAY_IN_SECONDS, 'ansage_3t' => 3 * DAY_IN_SECONDS, 'ansage_1t' => DAY_IN_SECONDS,
    'ansage_6h' => 6 * HOUR_IN_SECONDS, 'ansage_1h' => HOUR_IN_SECONDS];

// ---------------------------------------------------------------- Daten
function sw_erw_plan(): array {
    $p = get_option('sw_erw_plan', []);
    return is_array($p) ? $p : [];
}
function sw_erw_speichern(array $p): void {
    update_option('sw_erw_plan', $p, false);
}
function sw_erw_aktuell(): string {
    $ph = function_exists('sw_wg_phase') ? (string) (sw_wg_phase()['raw'] ?? '') : '';
    return $ph !== '' ? $ph : '60_1_2';
}
/** Titel, Erweiterung, Höchststufe, was kommt – aus SW_ERW_FAHRPLAN (Zeitalterwechsel) oder dem Kapitel
 *  (lua_scripts/Wissensdatenbank/Kapitel.lua über sw_gs_kapitel_info). 'kapitel' = das Kapitel des Ziels (oder null). */
function sw_erw_info(string $ziel): array {
    $kap = function_exists('sw_gs_kapitel_info') ? sw_gs_kapitel_info($ziel) : null;
    if (isset(SW_ERW_FAHRPLAN[$ziel])) {
        [$t, $e, $c, $w, $portal] = SW_ERW_FAHRPLAN[$ziel];
        return ['titel' => $t, 'erw' => $e, 'stufe' => $c, 'was' => $w, 'portal' => $portal, 'kapitel' => $kap];
    }
    $c = function_exists('sw_wg_cap') ? sw_wg_cap($ziel) : 60;
    $e = $c <= 60 ? 'Classic' : ($c <= 70 ? 'The Burning Crusade' : 'Wrath of the Lich King');
    if ($kap) {
        $was = $kap['satz'] . ($kap['neu'] ? ' Neu: ' . implode(' · ', $kap['neu']) . '.' : '');
        return ['titel' => 'Neues Kapitel: ' . $kap['titel'], 'erw' => $e, 'stufe' => $c, 'was' => $was, 'portal' => false, 'kapitel' => $kap];
    }
    return ['titel' => 'Neue Phase ' . str_replace('_', '.', $ziel), 'erw' => $e, 'stufe' => $c,
        'was' => 'Neue Inhalte werden freigeschaltet, Höchststufe ' . $c . '.', 'portal' => false, 'kapitel' => null];
}
/** Wechsel innerhalb eines Zeitalters (ein neues Kapitel, kein neues Zeitalter)? */
function sw_erw_kapitelwechsel(array $p): bool {
    return !empty($p['ziel']) && !sw_erw_neue_zeit($p) && !isset(SW_ERW_FAHRPLAN[(string) $p['ziel']]);
}
/** Wechselt der Plan das Zeitalter (Classic → TBC → WotLK)? Dann muss jeder Client einmal ganz neu starten
 *  (Intro, Login-Bildschirm und Daten der neuen Zeit holt der Beschleuniger beim Start). */
function sw_erw_neue_zeit(array $p): bool {
    if (!function_exists('sw_wg_cap') || empty($p['ziel'])) return false;
    $z = fn(int $c): int => $c <= 60 ? 0 : ($c <= 70 ? 1 : 2);
    return $z(sw_wg_cap((string) $p['ziel'])) > $z(sw_wg_cap((string) ($p['von'] ?? '60_1_2')));
}
const SW_ERW_NEUSTART = 'Wichtig: Nach dem Wechsel den Silberwacht-Client einmal ganz neu starten (beenden, nicht nur ausloggen).';

/** Art des Ziels (SW-302): 'portal' (Dunkles Portal, Invasion, neue Völker), 'zeitalter' (neue Erweiterung, Vorhut) oder 'kapitel'. */
function sw_erw_art(string $ziel, ?string $von = null): string {
    $von = $von ?? sw_erw_aktuell();
    // über 61_64 hinweg (von Classic aus): das Portal öffnet sich mit, auch beim Sprung direkt nach 65_69 oder 70_…
    $i = array_search('61_64', SW_ERW_BRACKETS, true); $iv = array_search($von, SW_ERW_BRACKETS, true); $iz = array_search($ziel, SW_ERW_BRACKETS, true);
    if ($iv !== false && $iz !== false && $iv < $i && $iz >= $i) return 'portal';
    return sw_erw_neue_zeit(['ziel' => $ziel, 'von' => $von]) ? 'zeitalter' : 'kapitel';
}
/** Empfohlene Plan-Optionen je Art (Vorbelegung im Formular und für den Autotrigger). */
/** Weltereignisse, die zu einem Kapitel passen (Ereignis-Nummer aus game_event, Start in Std. vor dem Termin – negativ =
 *  danach –, Dauer in Std., 0 = bleibt an) – zusätzlich zum Feuerwerk. */
const SW_ERW_EREIGNISSE = [
    '40_49'   => [[16, 'Beutelauf in der Gurubashi-Arena', -1, 3, 'Schlingendorntal und Zul\'Farrak – die Arena ruft zur Schatzjagd']],
    '60_1_2'  => [[13, 'Elementarinvasionen', 24, 72, 'Ragnaros\' Diener brechen schon vor der Öffnung des Kerns hervor']],
    '60_3_1'  => [[27, 'Rand des Wahnsinns: Gri\'lek', -0.5, 0, 'Die Hakkari-Priester am Rand des Wahnsinns gehören zu Zul\'Gurub']],
    '60_3_2'  => [[22, 'Krieg um Ahn\'Qiraj', 48, 0, 'Die Kriegsanstrengung beginnt vor den Ruinen – Allianz und Horde sammeln Vorräte']],
    '70_1_1'  => [[21, 'Ruf zu den Waffen: Auge des Sturms', -0.5, 104, 'Mit Stufe 70 ist das Auge des Sturms voll im Spiel']],
    '70_6_1'  => [[101, 'Sonnenwind-Rückeroberung: Phase 1', -0.5, 0, 'Die Offensive der Zerschmetterten Sonne beginnt auf Quel\'Danas']],
    '70_6_3'  => [[92, 'Was der kalte Wind bringt …', 72, 0, 'Der Herold der Seuche kündigt den Lichkönig an'], [17, 'Geißel-Invasion', 24, 0, 'Die Geißel greift die Städte an – der Schatten des Lichkönigs']],
    '80_1_3'  => [[17, 'Geißel-Invasion', 72, 72, 'Naxxramas schwebt über der Drachenöde – Kel\'Thuzads Diener schwärmen aus']],
];
function sw_erw_empfehlung(string $art, string $ziel = ''): array {
    $gross = $art !== 'kapitel';
    return ['news' => true, 'client' => true, 'ansagen' => true, 'post' => true, 'post_tage' => $gross ? 3 : 1, 'bots' => true,
        'sonder' => true, 'sonder_tage' => $gross ? 2 : 1, 'sonder_entwurf' => false, 'build' => true, 'build_tage' => 1,
        'invasion' => $art === 'portal', 'invasion_tage' => 7, 'finale_min' => 60,
        'countdown' => $gross ? 15 : 10, 'vorhut' => $art === 'kapitel' ? 0 : 120, 'konten' => $art === 'portal' ? 30 : 0,
        'sicherung_countdown' => 5,
        // Feuerwerk in den Hauptstädten eine halbe Stunde nach dem Termin (dann läuft die Welt wieder), 3 Stunden lang
        'ereignisse' => array_merge([['id' => 72, 'name' => 'Feuerwerk', 'vor_h' => -0.5, 'dauer_h' => 3, 'grund' => 'Feuerwerk in den Hauptstädten, wenn die Welt wieder läuft']],
            array_map(fn($e) => ['id' => $e[0], 'name' => $e[1], 'vor_h' => $e[2], 'dauer_h' => $e[3], 'grund' => $e[4]], SW_ERW_EREIGNISSE[$ziel] ?? []))];
}

/** Seit wann gilt die aktuelle Phase? [Unix-Zeit, geschätzt?] – aus dem Verlauf der Wechsel, sonst aus dem ersten
 *  Kapitel-Hinweis an ein Konto (acore_characters.sw_kapitel_gesehen). */
function sw_erw_seit(): array {
    $aktuell = sw_erw_aktuell();
    foreach (array_reverse((array) get_option('sw_erw_verlauf', [])) as $v) if (($v['nach'] ?? '') === $aktuell) return [(int) $v['zeit'], false];
    $c = get_transient('sw_erw_seit');
    if (is_array($c) && ($c[2] ?? '') === $aktuell) return [$c[0], $c[1]];
    $t = 0;
    if ($db = sw_erw_db()) {
        $n = sw_lm_db_names();
        $t = (int) (sw_lm_rows($db, sprintf("SELECT MIN(zeit) AS t FROM %s.sw_kapitel_gesehen WHERE phase = '%s'", $n['char'], mysqli_real_escape_string($db, $aktuell)))[0]['t'] ?? 0);
        mysqli_close($db);
    }
    set_transient('sw_erw_seit', [$t, true, $aktuell], HOUR_IN_SECONDS);
    return [$t, true];
}
/** Autotrigger-Einstellung (SW-303) mit Vorgaben. */
function sw_erw_auto(): array {
    $a = get_option('sw_erw_auto', []);
    return (is_array($a) ? $a : []) + ['an' => false, 'phase' => '', 'mindestens' => 3, 'tage' => 14, 'spieler' => 75, 'bots' => 40,
        'vorlauf' => 7, 'wochentag' => 6, 'uhrzeit' => '20:00', 'weiter' => false, 'optionen' => [], 'ausgeloest' => 0, 'von' => '',
        'ingame' => false, 'ingame_tage' => 14];   // SW-304: Waage der Chronik (Deckard Cain), frühestens nach ingame_tage im Kapitel
}
/** Anzeichen, dass die Welt bereit für das nächste Kapitel ist (für Anzeige und Autotrigger). */
function sw_erw_reife(): array {
    $a = sw_erw_auto();
    $cap = function_exists('sw_wg_cap') ? sw_wg_cap(sw_erw_aktuell()) : 60;
    [$seit, $geschaetzt] = sw_erw_seit();
    $tage = $seit ? (int) floor((time() - $seit) / DAY_IN_SECONDS) : null;
    $k = ['n' => 0, 'cap' => 0, 'knapp' => 0]; $b = ['n' => 0, 'cap' => 0];
    if ($db = sw_erw_db()) {
        $n = sw_lm_db_names();
        $echt = sw_echt_sql();
        $k = sw_lm_rows($db, "SELECT COUNT(*) AS n, COALESCE(SUM(s >= $cap), 0) AS cap, COALESCE(SUM(s >= $cap - 2), 0) AS knapp FROM (SELECT c.account, MAX(c.level) AS s
            FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE $echt AND (c.online = 1 OR c.logout_time >= UNIX_TIMESTAMP() - 14*86400) GROUP BY c.account) x")[0] ?? $k;
        $b = sw_lm_rows($db, "SELECT COUNT(*) AS n, COALESCE(SUM(c.level >= $cap), 0) AS cap FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE a.username LIKE 'RNDBOT%'")[0] ?? $b;
        mysqli_close($db);
    }
    $proz = fn($x, $n) => $n > 0 ? (int) round(100 * $x / $n) : 0;
    $ind = [
        ['k' => 'tage', 'name' => 'Zeit in diesem Kapitel', 'wert' => $tage === null ? '–' : $tage . ' Tage', 'ok' => $tage !== null && $tage >= (int) $a['tage'],
            'ist' => (int) $tage, 'soll' => (int) $a['tage'], 'einheit' => 'Tage',
            'text' => 'Ziel: mindestens ' . (int) $a['tage'] . ' Tage je Kapitel, damit Dungeons und Quests ausgespielt werden.'],
        ['k' => 'spieler', 'name' => 'Echte Spieler auf Höchststufe', 'wert' => (int) $k['n'] ? $k['cap'] . ' von ' . $k['n'] . ' (' . $proz($k['cap'], $k['n']) . ' %)' : 'keine aktiven Spieler',
            'ok' => (int) $k['n'] > 0 && $proz($k['cap'], $k['n']) >= (int) $a['spieler'], 'ist' => $proz($k['cap'], $k['n']), 'soll' => (int) $a['spieler'], 'einheit' => '%',
            'text' => 'Aktive Konten (14 Tage) mit einem Charakter auf Stufe ' . $cap . '; knapp davor (≥ ' . ($cap - 2) . '): ' . (int) $k['knapp'] . '. Ziel: ' . (int) $a['spieler'] . ' %.'],
        ['k' => 'bots', 'name' => 'Bots auf Höchststufe', 'wert' => $b['cap'] . ' von ' . $b['n'] . ' (' . $proz($b['cap'], $b['n']) . ' %)',
            'ok' => (int) $b['n'] > 0 && $proz($b['cap'], $b['n']) >= (int) $a['bots'], 'ist' => $proz($b['cap'], $b['n']), 'soll' => (int) $a['bots'], 'einheit' => '%',
            'text' => 'Bots stauen sich an der Höchststufe, der Ruhestand gleicht nur teilweise aus. Ziel: ' . (int) $a['bots'] . ' %.'],
    ];
    return ['seit' => $seit ? ['t' => $seit, 'geschaetzt' => $geschaetzt, 'text' => wp_date('j. n. Y', $seit)] : null, 'tage' => $tage, 'cap' => $cap,
        'indikatoren' => $ind, 'bereit' => count(array_filter($ind, fn($x) => $x['ok'])),
        // Füllstand 0–100: Mittel der Anzeichen, jedes bis höchstens 100 % seiner Grenze; „noetig“ = Anzeichen für den Autotrigger
        'fuellstand' => (int) round(100 * array_sum(array_map(fn($x) => $x['soll'] > 0 ? min(1, $x['ist'] / $x['soll']) : 1, $ind)) / max(1, count($ind))),
        'noetig' => max(1, min(3, (int) $a['mindestens']))];
}
/** Nächster passender Termin für den Autotrigger: Wochentag + Uhrzeit, frühestens nach dem Vorlauf. */
function sw_erw_auto_termin(array $a): int {
    $tz = wp_timezone();
    $d = new DateTime('@' . (time() + max(1, (int) $a['vorlauf']) * DAY_IN_SECONDS));
    $d->setTimezone($tz);
    [$h, $m] = array_map('intval', explode(':', (string) $a['uhrzeit'] . ':0'));
    for ($i = 0; $i < 8; $i++) {
        if ((int) $d->format('w') === ((int) $a['wochentag']) % 7) break;
        $d->modify('+1 day');
    }
    $d->setTime($h, $m);
    return $d->getTimestamp();
}
/** Autotrigger im Takt: bei Phasenwechsel übernehmen oder ausschalten; sind die Anzeichen erfüllt, Wechsel planen. */
function sw_erw_auto_takt(): void {
    $a = sw_erw_auto();
    if (empty($a['an'])) return;
    $aktuell = sw_erw_aktuell();
    if ($a['phase'] !== $aktuell) {   // die Phase hat gewechselt
        if (empty($a['weiter'])) { $a['an'] = false; update_option('sw_erw_auto', $a, false); return; }
        $a['phase'] = $aktuell; $a['ausgeloest'] = 0;
        update_option('sw_erw_auto', $a, false);
    }
    if (!empty($a['ausgeloest'])) return;
    $p = sw_erw_plan();
    if (in_array($p['status'] ?? '', ['geplant', 'umstellung'], true)) return;
    $ziel = sw_erw_ziele()[0] ?? '';
    if ($ziel === '') return;
    $r = sw_erw_reife();
    if ($r['bereit'] < max(1, min(3, (int) $a['mindestens']))) return;
    $t = sw_erw_auto_termin($a);
    $o = (array) $a['optionen'];
    $o['ereignisse'] = sw_erw_empfehlung(sw_erw_art($ziel), $ziel)['ereignisse'];   // Ereignisse passend zum jeweiligen Kapitel
    $in = array_merge(sw_erw_empfehlung(sw_erw_art($ziel), $ziel), $o,
        ['ziel' => $ziel, 'datum' => wp_date('Y-m-d', $t), 'zeit' => wp_date('H:i', $t), 'sicherung_wann' => 'sofort', 'auto_danach' => !empty($a['weiter'])]);
    if (sw_erw_art($ziel) !== 'portal') $in['invasion'] = false;
    [$ok, $text] = sw_erw_aktion('planen', $in, 'Autotrigger');
    $a['ausgeloest'] = time();
    update_option('sw_erw_auto', $a, false);
    $gruende = implode(', ', array_map(fn($x) => $x['name'] . ' ' . $x['wert'], array_filter($r['indikatoren'], fn($x) => $x['ok'])));
    $p = sw_erw_plan();
    if ($ok === 'ok') { $p['log'][] = [time(), 'Autotrigger: ' . $r['bereit'] . ' Anzeichen erfüllt (' . $gruende . ')']; sw_erw_speichern($p); }
    if (function_exists('sw_ag_create')) {
        sw_ag_create(['titel' => ($ok === 'ok' ? 'Autotrigger hat den Wechsel nach ' . $ziel . ' geplant: ' : 'Autotrigger konnte nicht planen: ') . sw_erw_info($ziel)['titel'],
            'text' => $text . "\n\nAnzeichen: " . $gruende . "\nPrüfen, ggf. verschieben oder absagen: Verwaltung → Erweiterungswechsel.",
            'art' => 'aufgabe', 'bereich' => 'zeitalter', 'status' => 'eingang', 'prio' => 1], 'Autotrigger');
    }
}

/** Ziele nach der aktuellen Phase: zuerst die aus dem Fahrplan, dann alle weiteren. */
function sw_erw_ziele(): array {
    $i = array_search(sw_erw_aktuell(), SW_ERW_BRACKETS, true);
    $i = $i === false ? 8 : $i;
    return array_slice(SW_ERW_BRACKETS, $i + 1);
}
/** Fahrplan (SW-301): das aktuelle Kapitel und alle danach, in der Reihenfolge von SW_ERW_BRACKETS. Zeitalterwechsel mit
 *  den Texten aus SW_ERW_FAHRPLAN, alle anderen Kapitel mit Titel und Inhalt aus Kapitel.lua (sw_erw_info). */
function sw_erw_fahrplan(): array {
    $aktuell = sw_erw_aktuell();
    $i = array_search($aktuell, SW_ERW_BRACKETS, true);
    $out = []; $vor = null; $zahlen = sw_erw_konfig_zahlen();
    foreach (array_slice(SW_ERW_BRACKETS, $i === false ? 1 : $i) as $z) {
        if ($z === '0') continue;
        $inf = sw_erw_info($z);
        $titel = isset(SW_ERW_FAHRPLAN[$z]) ? $inf['titel'] : (string) ($inf['kapitel']['titel'] ?? $inf['titel']);
        $out[] = ['phase' => $z, 'titel' => $titel, 'erw' => $inf['erw'], 'stufe' => $inf['stufe'], 'was' => $inf['was'],
            // Zeitalterwechsel gegenüber dem Kapitel davor (nicht gegenüber dem aktuellen – sonst wäre jedes TBC-Kapitel einer)
            'jetzt' => $z === $aktuell, 'zeitalterwechsel' => $vor !== null && sw_erw_neue_zeit(['von' => $vor, 'ziel' => $z]),
            // Details zum Aufklappen (Verwaltung): Akt, Geschichte, Freischaltungen, Art des Wechsels von hier aus
            'akt' => (string) ($inf['kapitel']['akt_label'] ?? ''), 'satz' => (string) ($inf['kapitel']['satz'] ?? ''), 'lore' => (string) ($inf['kapitel']['lore'] ?? ''),
            'neu' => (array) ($inf['kapitel']['neu'] ?? []), 'art' => $z === $aktuell ? '' : sw_erw_art($z, $aktuell),
            'konfig' => sw_erw_konfig($z, $zahlen)];
        $vor = $z;
    }
    return $out;
}
// ---------------------------------------------------------------- Die Waage der Chronik (SW-304)
/** Im Takt: Waage des laufenden Kapitels anlegen/nachführen, schließen wenn ein Wechsel geplant ist, nach „Vorrücken“ eines
 *  Spielers den Wechsel planen, Ruhm für Stimmen, Bot-Abstimmung (nur notiert). Spiel-Seite: lua_scripts/SW_Chronik.lua. */
function sw_erw_chronik_takt(): void {
    $db = sw_erw_db();
    if (!$db) return;
    $n = sw_lm_db_names(); $c = $n['char'];
    $da = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = 'acore_characters' AND table_name = 'sw_chronik_waage'")[0]['n'] ?? 0);
    if (!$da) { mysqli_close($db); return; }   // Tabellen kommen mit dem nächsten Weltstart (sql/characters/2026-12-02-chronik.sql)
    $aktuell = sw_erw_aktuell();
    $ph = mysqli_real_escape_string($db, $aktuell);
    $a = sw_erw_auto();
    $ziel = mysqli_real_escape_string($db, (string) (sw_erw_ziele()[0] ?? ''));
    [$seit] = sw_erw_seit();
    $ab = ($seit ?: time()) + (int) $a['ingame_tage'] * DAY_IN_SECONDS;
    $an = !empty($a['ingame']) ? 1 : 0;
    @mysqli_query($db, "INSERT IGNORE INTO $c.sw_chronik_waage (phase, ziel, an, ab, geoeffnet) VALUES ('$ph', '$ziel', $an, $ab, " . time() . ")");
    @mysqli_query($db, "UPDATE $c.sw_chronik_waage SET an = $an, ab = $ab, ziel = '$ziel' WHERE phase = '$ph' AND geschlossen = 0");
    $w = sw_lm_rows($db, "SELECT * FROM $c.sw_chronik_waage WHERE phase = '$ph'")[0] ?? null;
    $p = sw_erw_plan();
    $geplant = in_array($p['status'] ?? '', ['geplant', 'umstellung'], true) && ($p['von'] ?? '') === $aktuell;
    if ($w && !(int) $w['geschlossen'] && $geplant) {   // ein Wechsel ist geplant (Autotrigger oder von Hand): die Waage schließt
        $wodurch = ($p['von_nutzer'] ?? '') === 'Autotrigger' ? 'autotrigger' : 'hand';
        @mysqli_query($db, "UPDATE $c.sw_chronik_waage SET geschlossen = " . time() . ", wodurch = '$wodurch' WHERE phase = '$ph' AND geschlossen = 0");
    } elseif ($w && (int) $w['geschlossen'] && $w['wodurch'] === 'spieler' && !$geplant && empty(get_option('sw_erw_chronik_geplant', [])[$aktuell])) {
        // ein Held hat „Vorrücken“ gewählt: Wechsel planen wie der Autotrigger (Termin-Regel, Optionen), mit seinem Namen
        $zz = sw_erw_ziele()[0] ?? '';
        if ($zz !== '') {
            $t = sw_erw_auto_termin($a);
            $o = (array) $a['optionen'];
            $o['ereignisse'] = sw_erw_empfehlung(sw_erw_art($zz), $zz)['ereignisse'];
            $in = array_merge(sw_erw_empfehlung(sw_erw_art($zz), $zz), $o, ['ziel' => $zz, 'datum' => wp_date('Y-m-d', $t), 'zeit' => wp_date('H:i', $t),
                'sicherung_wann' => 'sofort', 'auto_danach' => !empty($a['weiter']) || !empty($a['an']), 'held' => (string) $w['held']]);
            if (sw_erw_art($zz) !== 'portal') $in['invasion'] = false;
            [$ok, $text] = sw_erw_aktion('planen', $in, 'Waage der Chronik (' . $w['held'] . ')');
            $g = (array) get_option('sw_erw_chronik_geplant', []); $g[$aktuell] = time(); update_option('sw_erw_chronik_geplant', $g, false);
            $pp = sw_erw_plan();
            if ($ok === 'ok') { $pp['log'][] = [time(), 'Waage der Chronik: ' . $w['held'] . ' hat das Tor aufgestoßen']; sw_erw_speichern($pp); }
            if (function_exists('sw_ag_create')) {
                sw_ag_create(['titel' => ($ok === 'ok' ? $w['held'] . ' hat vor Deckard Cain das Tor aufgestoßen – Wechsel nach ' . $zz . ' geplant' : 'Waage der Chronik: Wechsel konnte nicht geplant werden'),
                    'text' => $text . "\n\nPrüfen, ggf. verschieben: Verwaltung → Erweiterungswechsel.", 'art' => 'aufgabe', 'bereich' => 'zeitalter', 'status' => 'eingang', 'prio' => 1], 'Waage der Chronik');
            }
        }
    }
    // Ruhm für echte Stimmen (je Konto und Kapitel einmal)
    if (function_exists('sw_ruhm_give') && function_exists('sw_ruhm_accounts')) {
        $neu = sw_lm_rows($db, "SELECT konto, charakter, wahl, phase FROM $c.sw_chronik_stimme WHERE bot = 0 AND zeit >= UNIX_TIMESTAMP() - 3*86400");
        $konten = $neu ? sw_ruhm_accounts($db) : [];
        foreach ($neu as $s) {
            $u = $konten[(int) $s['konto']]['user'] ?? 0;
            if ($u) sw_ruhm_give('sw_chronik', $u, 50, 'Waage der Chronik: ' . $s['charakter'] . ($s['wahl'] === 'vor' ? ' hat das Tor aufgestoßen' : ' hat die Gegenwart bewahrt') . ' (' . $s['phase'] . ')',
                crc32('chronik-' . $s['phase'] . '-' . $s['konto']) & 0x7fffffff);
        }
    }
    // Bots stimmen auch ab – nur notiert, führt zu keinem Wechsel. Stündlich ein paar Bot-Konten mit Charakter auf Höchststufe;
    // je länger das Kapitel läuft, desto mehr wollen weiter.
    if ($w && (int) $w['an'] && !(int) $w['geschlossen'] && time() >= (int) $w['ab'] && !get_transient('sw_erw_chronik_bots')) {
        set_transient('sw_erw_chronik_bots', 1, HOUR_IN_SECONDS);
        $cap = function_exists('sw_wg_cap') ? sw_wg_cap($aktuell) : 60;
        $tage = $seit ? (time() - $seit) / DAY_IN_SECONDS : 0;
        $vor = max(0.15, min(0.9, 0.2 + $tage * 0.025));
        @mysqli_query($db, "INSERT IGNORE INTO $c.sw_chronik_stimme (phase, konto, charakter, guid, wahl, bot, stufe, zeit)
            SELECT '$ph', c.account, ANY_VALUE(c.name), ANY_VALUE(c.guid), IF(RAND() < $vor, 'vor', 'bleib'), 1, MAX(c.level), UNIX_TIMESTAMP()
            FROM $c.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE a.username LIKE 'RNDBOT%' AND c.level >= $cap AND RAND() < 0.04 GROUP BY c.account");
    }
    mysqli_close($db);
}
/** Statistik der Waage je Kapitel (Verwaltung): Status, echte Stimmen, Bot-Abstimmung, Briefe. */
function sw_erw_chronik(): array {
    $out = ['waagen' => [], 'stimmen' => []];
    $db = sw_erw_db();
    if (!$db) return $out;
    $n = sw_lm_db_names(); $c = $n['char'];
    $da = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = 'acore_characters' AND table_name = 'sw_chronik_waage'")[0]['n'] ?? 0);
    if ($da) {
        $out['waagen'] = sw_lm_rows($db, "SELECT w.*, 
              (SELECT COUNT(*) FROM $c.sw_chronik_stimme s WHERE s.phase = w.phase AND s.bot = 0 AND s.wahl = 'vor') AS vor,
              (SELECT COUNT(*) FROM $c.sw_chronik_stimme s WHERE s.phase = w.phase AND s.bot = 0 AND s.wahl = 'bleib') AS bleib,
              (SELECT COUNT(*) FROM $c.sw_chronik_stimme s WHERE s.phase = w.phase AND s.bot = 1 AND s.wahl = 'vor') AS bot_vor,
              (SELECT COUNT(*) FROM $c.sw_chronik_stimme s WHERE s.phase = w.phase AND s.bot = 1 AND s.wahl = 'bleib') AS bot_bleib,
              (SELECT COUNT(*) FROM $c.sw_chronik_brief b WHERE b.phase = w.phase) AS briefe
            FROM $c.sw_chronik_waage w ORDER BY w.geoeffnet DESC LIMIT 60");
        $out['stimmen'] = sw_lm_rows($db, "SELECT phase, charakter, wahl, stufe, zeit FROM $c.sw_chronik_stimme WHERE bot = 0 ORDER BY zeit DESC LIMIT 300");
    }
    mysqli_close($db);
    return $out;
}

/** Wie eine Phase konfiguriert ist (Soll) – dieselben Regeln wie das Startskript sw (setup_progression_conf,
 *  setup_phase_extras, phase_sql). Je Zeile: [Bereich, Einstellung, Wert, Datei, Schlüssel] – Datei/Schlüssel leer, wenn es
 *  keine Konfigurationszeile ist (z. B. Sperren in der Datenbank). Die Verwaltung legt bei der laufenden Phase den Wert
 *  daneben, der in der Welt wirklich gilt (Laufzeit-Spiegel). */
function sw_erw_konfig(string $z, array $zahlen): array {
    $cap = function_exists('sw_wg_cap') ? sw_wg_cap($z) : 60;
    $exp = $cap <= 60 ? 0 : ($cap <= 70 ? 1 : 2);
    $i = array_search($z, SW_ERW_BRACKETS, true);
    $sum = fn(array $m) => array_sum(array_filter($m, fn($n, $st) => (int) $st > $cap, ARRAY_FILTER_USE_BOTH));
    $r = [
        ['Grundlagen', 'Höchststufe', (string) $cap, 'worldserver', 'MaxPlayerLevel'],
        ['Grundlagen', 'Erweiterung', $exp . ' (' . ['Classic', 'The Burning Crusade', 'Wrath of the Lich King'][$exp] . ')', 'worldserver', 'Expansion'],
        ['Grundlagen', 'Fortschritts-Modul: freigeschaltete Abschnitte', ($i === false ? '?' : $i) . ' von ' . (count(SW_ERW_BRACKETS) - 1) . ' (bis ' . $z . ')', 'modules/progression_system', 'ProgressionSystem.Bracket_' . $z],
        ['Bots', 'Höchststufe der Bots', (string) $cap, 'modules/playerbots', 'Playerbots.RandomBotMaxLevel'],
        ['Bots', 'Kontinente der Bots', $exp === 0 ? '0,1' : ($exp === 1 ? '0,1,530' : '0,1,530,571'), 'modules/playerbots', 'Playerbots.RandomBotMaps'],
        ['Bots', 'Ankunft durchs Dunkle Portal', $cap > 60 ? '1 (an)' : '0 (aus)', 'modules/playerbots', 'Playerbots.Sw.Portal.Enable'],
        ['Bots', 'Überfahrt nach Nordend (Häfen)', $cap > 70 ? '1 (an)' : '0 (zu)', 'modules/playerbots', 'Playerbots.Sw.Nordend.Gate'],
        ['Bots', 'Flugreittier ab Stufe', $cap > 60 && $cap <= 70 ? '70' : '60', 'modules/playerbots', 'Playerbots.UseFlyMountAtMinLevel'],
        ['Bots', 'Todesritter', $cap > 70 ? '0 (erlaubt) – Anteil wächst ab 25 % je Tag um 5 Punkte bis 60 %' : '1 (gesperrt)', 'modules/playerbots', 'Playerbots.DisableDeathKnightLogin'],
        ['Welt', 'Belagerung von Exodar und Silbermond', $cap > 60 ? '1 (an)' : '0 (aus)', 'modules/mod_city_siege', 'CitySiege.Exodar.Enabled'],
    ];
    if ($cap > 60) $r[] = ['Welt', 'Belagerung: Stufe der Verteidiger / des Anführers', $cap . ' / ' . ($cap + 3), 'modules/mod_city_siege', 'CitySiege.Level.Defender'];
    $r[] = ['Welt', 'TBC-Vorposten am Dunklen Portal, Portale zu den Verwüsteten Landen', $cap > 60 ? 'sichtbar' : 'ruhen (Phase 16384)', '', ''];
    $r[] = ['Welt', 'Sturmwind regiert', $cap > 70 ? 'König Varian' : 'Bolvar Fordragon und Lady Prestor', '', ''];
    $r[] = ['Welt', 'NPCs späterer Zeitalter ruhen', (string) $sum($zahlen['npc'] ?? []), '', ''];
    $r[] = ['Welt', 'Quests späterer Zeitalter gesperrt', (string) $sum($zahlen['quest'] ?? []), '', ''];
    if ($cap < 60) $r[] = ['Wirtschaft', 'Ware ohne Stufe über Gegenstandsstufe', (string) ($cap + 6) . ' – geht beim Start aus den Taschen der Bots und aus dem Handelskontor', '', ''];
    $r[] = ['Wirtschaft', 'Ware mit Stufe über', (string) $cap . ' – nicht im Auktionshaus, aus den Taschen der Bots', '', ''];
    return $r;
}
/** Zahlen für sw_erw_konfig: NPCs und Quests späterer Zeitalter je erster Höchststufe (aus sw_zeitalter_npc/_quest). */
function sw_erw_konfig_zahlen(): array {
    $c = get_transient('sw_erw_konfig_zahlen');
    if (is_array($c)) return $c;
    $out = ['npc' => [], 'quest' => []];
    if ($db = sw_erw_db()) {
        $n = sw_lm_db_names();
        foreach (sw_lm_rows($db, "SELECT ab, COUNT(*) AS n FROM {$n['world']}.sw_zeitalter_npc GROUP BY ab") as $x) $out['npc'][(int) $x['ab']] = (int) $x['n'];
        foreach (sw_lm_rows($db, "SELECT ab, COUNT(*) AS n FROM {$n['world']}.sw_zeitalter_quest GROUP BY ab") as $x) $out['quest'][(int) $x['ab']] = (int) $x['n'];
        mysqli_close($db);
    }
    set_transient('sw_erw_konfig_zahlen', $out, HOUR_IN_SECONDS);
    return $out;
}
/** Was gerade los ist (laufende Phase, Verwaltung): echte Spieler (bester Charakter je Konto, 60 Tage), Bots je Stufe. */
function sw_erw_jetzt(): array {
    $out = ['spieler' => [], 'bots' => []];
    $db = sw_erw_db();
    if (!$db) return $out;
    $n = sw_lm_db_names();
    $out['spieler'] = sw_lm_rows($db, "SELECT ANY_VALUE(c.name) AS name, MAX(c.level) AS stufe, ANY_VALUE(c.class) AS klasse, ANY_VALUE(c.race) AS volk,
        ANY_VALUE(c.zone) AS zone, MAX(c.online) AS online, MAX(c.logout_time) AS zuletzt, COUNT(*) AS chars
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        JOIN (SELECT c2.account, MAX(c2.level) AS s FROM {$n['char']}.characters c2 GROUP BY c2.account) m ON m.account = c.account AND m.s = c.level
        WHERE " . sw_echt_sql() . "
          AND (c.online = 1 OR c.logout_time >= UNIX_TIMESTAMP() - 60*86400)
        GROUP BY c.account ORDER BY stufe DESC, zuletzt DESC LIMIT 50");
    $out['sperren'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM {$n['world']}.disables WHERE sourceType = 2")[0]['n'] ?? 0);
    // von Hand gesetzte Sperren (Kommentar „SW-…“, z. B. SW-236 Dungeons je Kapitel) – müssen beim passenden Wechsel weg
    $out['sperren_hand'] = sw_lm_rows($db, "SELECT entry AS karte, comment AS grund FROM {$n['world']}.disables WHERE sourceType = 2 AND comment LIKE 'SW-%' ORDER BY entry");
    $out['bots'] = sw_lm_rows($db, "SELECT c.level AS stufe, COUNT(*) AS n, SUM(c.online) AS online FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE a.username LIKE 'RNDBOT%' GROUP BY c.level ORDER BY c.level");
    mysqli_close($db);
    if (function_exists('sw_spb_zone')) foreach ($out['spieler'] as &$x) $x['gebiet'] = sw_spb_zone((int) $x['zone']);
    unset($x);
    return $out;
}
/** „in 5 Tagen“, „morgen um 20 Uhr“, „in 3 Stunden“, „in wenigen Minuten“. */
function sw_erw_spanne(int $ts): string {
    $s = $ts - time();
    if ($s <= 10 * MINUTE_IN_SECONDS) return 'in wenigen Minuten';
    if ($s < 2 * HOUR_IN_SECONDS) return 'in ' . max(1, (int) round($s / 60)) . ' Minuten';
    if ($s < 20 * HOUR_IN_SECONDS) return 'in ' . (int) round($s / 3600) . ' Stunden';
    $tage = (int) floor((strtotime(wp_date('Y-m-d', $ts)) - strtotime(wp_date('Y-m-d'))) / DAY_IN_SECONDS);
    if ($tage <= 1) return 'morgen um ' . wp_date('G:i', $ts) . ' Uhr';
    return 'in ' . $tage . ' Tagen';
}
function sw_erw_datum(int $ts): string {
    return wp_date('l, j. F', $ts) . ' um ' . wp_date('G:i', $ts) . ' Uhr';
}
/** Fällige Schritte mit Zeitpunkt (für Takt und Anzeige). */
function sw_erw_schritte(array $p): array {
    $t = (int) $p['termin'];
    $sz = (int) ($p['sicherung_zeit'] ?? $p['erstellt']);
    $s = ['sicherung' => ['Kalte Sicherung vor allen Ereignissen (' . (int) ($p['sicherung_countdown'] ?? 5) . ' min Ansage, ~5 min Pause)', $sz],
        'news' => ['Neuigkeit mit Ankündigung (nach der Sicherung)', max((int) $p['erstellt'], $sz) + 1]];
    if (!empty($p['invasion'])) {
        $s['invasion'] = ['Invasion der Legion beginnt', $t - (int) $p['invasion_tage'] * DAY_IN_SECONDS];
        $s['finale'] = ['Finale am Dunklen Portal, Vorhut sammelt sich', $t - (int) $p['finale_min'] * MINUTE_IN_SECONDS];
    }
    if (!empty($p['ansagen'])) {
        foreach (SW_ERW_ANSAGEN as $k => $vor) $s[$k] = ['Ansage im Spiel (' . sw_erw_vorher($vor) . ' vorher)', $t - $vor];
    }
    // Sonderausgabe am Morgen (06:30) des Tages, der sonder_tage vor dem Termin liegt – wie der Kurier
    if (!empty($p['sonder'])) $s['sonder'] = ['Kurier-Sonderausgabe' . (!empty($p['sonder_entwurf']) ? ' (als Entwurf)' : ''),
        strtotime(wp_date('Y-m-d', $t - (int) $p['sonder_tage'] * DAY_IN_SECONDS) . ' 06:30:00 ' . wp_timezone_string()) ?: $t - (int) $p['sonder_tage'] * DAY_IN_SECONDS];
    $morgens = fn(int $tage, string $uhr) => strtotime(wp_date('Y-m-d', $t - $tage * DAY_IN_SECONDS) . ' ' . $uhr . ' ' . wp_timezone_string()) ?: $t - $tage * DAY_IN_SECONDS;
    if (!empty($p['post'])) $s['post'] = ['Brief an alle echten Spieler (' . sw_erw_vorher((int) $p['post_tage'] * DAY_IN_SECONDS) . ' vorher)', $morgens((int) $p['post_tage'], '18:00:00')];
    if (!empty($p['bots'])) $s['bots'] = ['Bots erfahren davon (Taverne, Bot-Wissen)', max((int) $p['erstellt'], $sz) + 2];
    if (!empty($p['build'])) $s['build'] = ['Azeroth-Build mit dem Wechsel als Aufmacher (' . sw_erw_vorher((int) $p['build_tage'] * DAY_IN_SECONDS) . ' vorher)', $morgens((int) $p['build_tage'], '05:30:00')];
    foreach ((array) ($p['ereignisse'] ?? []) as $e) {
        $st = $t - (int) round((float) $e['vor_h'] * HOUR_IN_SECONDS);
        $s['ev_an_' . (int) $e['id']] = ['Weltereignis startet: ' . $e['name'], $st];
        if ((float) $e['dauer_h'] > 0) $s['ev_aus_' . (int) $e['id']] = ['Weltereignis endet: ' . $e['name'], $st + (int) round((float) $e['dauer_h'] * HOUR_IN_SECONDS)];
    }
    $s['pruefen'] = ['Vorab-Prüfung auf dem Host', $t - DAY_IN_SECONDS];
    $s['umstellung'] = ['Umstellung: Countdown ' . (int) $p['countdown'] . ' min, Sicherung, Neustart', $t - (int) $p['countdown'] * MINUTE_IN_SECONDS];
    $s['news_offen'] = ['Neuigkeit „ist offen“', $t];
    $s['kurier_danach'] = ['Kurier am Morgen danach', strtotime(wp_date('Y-m-d', $t + DAY_IN_SECONDS) . ' 06:30:00 ' . wp_timezone_string()) ?: $t + DAY_IN_SECONDS];
    uasort($s, fn($a, $b) => $a[1] <=> $b[1]);
    // Die Sicherung kommt immer zuerst – auch wenn bei einem kurzfristigen Plan Ereignisse schon „fällig“ sind
    // (der Takt geht der Reihe nach und hält beim ersten Schritt an, solange die Sicherung fehlt)
    return ['sicherung' => $s['sicherung']] + $s;
}
function sw_erw_vorher(int $s): string {
    return $s >= DAY_IN_SECONDS ? (int) ($s / DAY_IN_SECONDS) . ' ' . ($s >= 2 * DAY_IN_SECONDS ? 'Tage' : 'Tag') : (int) ($s / HOUR_IN_SECONDS) . ' Std';
}
function sw_erw_db() {
    return function_exists('sw_lm_connect') ? sw_lm_connect() : null;
}
/** Zeitfenster der Invasion in acore_characters.sw_legion (liest SW_Legion.lua jede Minute). */
function sw_erw_legion_sync(array $p): void {
    $db = sw_erw_db();
    if (!$db) return;
    $n = sw_lm_db_names();
    $ok = sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = 'acore_characters' AND table_name = 'sw_legion'")[0]['n'] ?? 0;
    if ((int) $ok) {
        $an = !empty($p['invasion']) && ($p['status'] ?? '') === 'geplant' && !empty($p['erledigt']['sicherung']);
        $t = (int) ($p['termin'] ?? 0);
        $start = $an ? $t - (int) $p['invasion_tage'] * DAY_IN_SECONDS : 0;
        $fin = $an ? $t - (int) $p['finale_min'] * MINUTE_IN_SECONDS : 0;
        $stufe = function_exists('sw_wg_cap') ? sw_wg_cap(sw_erw_aktuell()) : 60;
        @mysqli_query($db, sprintf("REPLACE INTO %s.sw_legion (id, ziel, start, ende, finale, stufe, aktiv, geaendert) VALUES (1, '%s', %d, %d, %d, %d, %d, %d)",
            $n['char'], mysqli_real_escape_string($db, (string) ($p['ziel'] ?? '')), $start, $an ? $t : 0, $fin, $stufe, $an ? 1 : 0, time()));
    }
    mysqli_close($db);
}
/** Stand der Invasion (Wellen, Dämonen, Gefallene, letzter Ort) aus sw_legion_stand. */
function sw_erw_legion_stand(): array {
    $db = sw_erw_db();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT k, v FROM {$n['char']}.sw_legion_stand") as $r) $out[$r['k']] = $r['v'];
    mysqli_close($db);
    return $out;
}

// ---------------------------------------------------------------- Texte
function sw_erw_news_text(array $p): array {
    $i = sw_erw_info($p['ziel']);
    $t = (int) $p['termin'];
    $k = $i['kapitel'];
    if ($k && sw_erw_kapitelwechsel($p)) {
        // Kapitelwechsel: Geschichte erzählen, dann sagen, was wirklich freigeschaltet wird
        $teile = ['<p><strong>' . esc_html(sw_erw_datum($t)) . '</strong> beginnt ein neues Kapitel der Geschichte'
            . ($k['akt_label'] !== '' ? ' (' . esc_html($k['akt_label']) . ')' : '') . ': <strong>' . esc_html($k['titel']) . '</strong>. ' . esc_html($k['satz']) . '</p>'];
        if ($k['lore'] !== '') $teile[] = '<p>' . esc_html($k['lore']) . '</p>';
        if ($k['neu']) $teile[] = '<p><strong>Das wird freigeschaltet:</strong></p><ul>' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', $k['neu'])) . '</ul>';
    } else {
        $teile = ['<p><strong>' . esc_html(sw_erw_datum($t)) . '</strong> ist es so weit: ' . esc_html($i['was']) . '</p>'];
        if ($k && $k['lore'] !== '') $teile[] = '<p>' . esc_html($k['lore']) . '</p>';
    }
    if (!empty($p['invasion'])) {
        $teile[] = '<p>Schon ab ' . esc_html(sw_erw_datum($t - (int) $p['invasion_tage'] * DAY_IN_SECONDS)) . ' wirft die Brennende Legion ihre Dämonen gegen Azeroth: '
            . 'Immer wieder fallen Trupps am Dunklen Portal und an den Grenzen der alten Welt ein, angeführt von Schreckenslords. Wer sie zurückschlägt, '
            . 'bekommt Ruhmespunkte für jeden erschlagenen Dämon. Eine Stunde vor der Öffnung stürmt die Legion das Portal selbst – dort sammeln sich die Helden, '
            . 'die als Erste hindurchgehen.</p>';
    }
    if (!empty($p['held'])) $teile[] = '<p>Den Weg geöffnet hat <strong>' . esc_html($p['held']) . '</strong>: Vor Deckard Cain hat ' . esc_html($p['held'])
        . ' die Waage der Chronik geneigt und entschieden, dass das nächste Kapitel beginnen soll.</p>';
    $teile[] = '<p>Zum Wechsel ist der Server etwa eine Viertelstunde nicht erreichbar; vorher wird alles gesichert. '
        . (sw_erw_neue_zeit($p) ? esc_html(SW_ERW_NEUSTART) : 'Der Silberwacht-Client bleibt, wie er ist – ihr müsst nichts tun.') . '</p>';
    if (!empty($p['sonder'])) $teile[] = '<p>Der Azeroth-Kurier erscheint ' . ((int) $p['sonder_tage'] === 1 ? 'einen Tag' : (int) $p['sonder_tage'] . ' Tage') . ' vorher mit einer Sonderausgabe.</p>';
    $titel = ($k && sw_erw_kapitelwechsel($p)) ? 'Neues Kapitel am ' . wp_date('j. F', $t) . ': ' . $k['titel'] : $i['titel'] . ': ' . wp_date('j. F', $t);
    return [$titel, implode("\n", $teile)];
}
function sw_erw_ansage(array $p): string {
    $i = sw_erw_info($p['ziel']);
    $t = (int) $p['termin'];
    if ($i['kapitel'] && sw_erw_kapitelwechsel($p)) {
        return $i['titel'] . ' ' . sw_erw_spanne($t) . ' (' . sw_erw_datum($t) . '). ' . $i['kapitel']['satz'];
    }
    return $i['titel'] . ' ' . sw_erw_spanne($t) . ' (' . sw_erw_datum($t) . '). ' . ($i['portal'] ? 'Die Scherbenwelt wartet!' : 'Höchststufe dann ' . $i['stufe'] . '.')
        . (!empty($p['held']) ? ' ' . $p['held'] . ' hat das Tor aufgestoßen.' : '');
}
function sw_erw_thema(array $p, bool $danach = false): array {
    $i = sw_erw_info($p['ziel']);
    $t = (int) $p['termin'];
    $f = ['ereignis' => $i['titel'], 'zeitpunkt' => sw_erw_datum($t), 'was_sich_aendert' => $i['was'], 'neue_hoechststufe' => $i['stufe'],
        'erweiterung' => $i['erw'], 'ablauf' => 'Der Server geht zum Wechsel für etwa eine Viertelstunde vom Netz, vorher wird alles gesichert.'
            . (sw_erw_neue_zeit($p) ? ' Danach muss jeder Spieler seinen Client einmal ganz neu starten.' : '')];
    if (!empty($p['held'])) $f['entschieden_von'] = $p['held'] . ' – hat vor Deckard Cain, dem Chronisten, die Waage der Chronik geneigt und das neue Kapitel eingeläutet';
    $k = $i['kapitel'];
    if ($k) {
        $f['kapitel'] = $k['titel'];
        if ($k['akt_label'] !== '') $f['akt'] = $k['akt_label'];
        if ($k['lore'] !== '') $f['geschichte'] = $k['lore'];
        if ($k['neu']) $f['freigeschaltet'] = $k['neu'];
    }
    $st = !empty($p['invasion']) ? sw_erw_legion_stand() : [];
    if ($st) $f['invasion_der_legion'] = ['einfaelle' => (int) ($st['wellen'] ?? 0), 'erschlagene_daemonen' => (int) ($st['daemonen'] ?? 0),
        'gefallene_verteidiger' => (int) ($st['gefallen'] ?? 0), 'zuletzt' => (string) ($st['letzter_ort'] ?? '')];
    if ($danach) {
        $f['geoeffnet_um'] = wp_date('G:i', (int) ($p['fertig'] ?? $t)) . ' Uhr';
        return ['titel' => $i['portal'] ? 'Das Dunkle Portal ist offen' : $i['titel'], 'fakten' => $f,
            'winkel' => 'Die ersten Stunden der neuen Zeit: wer zuerst hindurchging, was die Helden erwartet.'];
    }
    return ['titel' => $i['titel'], 'fakten' => $f,
        'winkel' => $i['portal'] ? 'Azeroth hält den Atem an: die Legion rennt gegen die alte Welt an, und bald öffnet sich das Tor zu einer neuen.'
            : ($k && sw_erw_kapitelwechsel($p) ? 'Ein neues Kapitel der Geschichte: die Sage dahinter und was die Helden erwartet.' : 'Was die neue Phase bringt.')];
}

// ---------------------------------------------------------------- Takt (alle 5 Minuten)
add_action('init', function () {
    if (!wp_next_scheduled('sw_erw_takt')) wp_schedule_event(time() + 60, 'sw_5min', 'sw_erw_takt');
});
add_action('sw_erw_takt', 'sw_erw_takt');
add_action('sw_erw_sonder_jetzt', function ($entwurf = true) {
    $p = sw_erw_plan();
    if (!$p || !function_exists('sw_zeitung_erstellen')) return;
    $r = sw_zeitung_erstellen(['bilder' => !$entwurf, 'entwurf' => (bool) $entwurf, 'sonder' => true, 'thema' => sw_erw_thema($p)]);
    $p = sw_erw_plan();
    $p['log'][] = [time(), is_wp_error($r) ? 'Sonderausgabe fehlgeschlagen: ' . $r->get_error_message() : 'Sonderausgabe ' . ($entwurf ? 'als Entwurf ' : '') . 'erstellt (Beitrag ' . $r . ')'];
    sw_erw_speichern($p);
});

function sw_erw_takt(): void {
    if (!sw_sperre('erw', 4 * MINUTE_IN_SECONDS)) return;   // SW-672: atomar
    try {
        $p = sw_erw_plan();
        // Rücksprung (werkzeuge/sw-erweiterung.sh zurueck) hat einen älteren Stand der Website eingespielt: der Plan darin
        // darf nicht weiterlaufen. Der Merker liegt im Auftragsordner, der nicht zur Sicherung gehört.
        $mk = defined('SW_NP_DIR') ? SW_NP_DIR . '/erweiterung-ruecksprung' : '';
        if ($mk !== '' && is_file($mk)) {
            $m = (array) parse_ini_file($mk);
            $z = (int) ($m['zeit'] ?? 0);
            if ($z > (int) get_option('sw_erw_ruecksprung_gesehen', 0)) {
                update_option('sw_erw_ruecksprung_gesehen', $z, false);
                if ($p && ($p['status'] ?? '') !== 'abgesagt') {
                    $p['status'] = 'zurueck';
                    $p['log'][] = [time(), 'Rücksprung auf ' . ($m['name'] ?? '?') . ' – Plan angehalten, bitte neu planen'];
                    sw_erw_speichern($p);
                    sw_erw_legion_sync($p);
                }
                return;
            }
        }
        if ($p && in_array($p['status'] ?? '', ['geplant', 'umstellung'], true)) sw_erw_takt_plan($p);
        elseif ($p && ($p['status'] ?? '') === 'fertig') sw_erw_takt_nachher($p);
        sw_erw_ruhm();
        try { sw_erw_chronik_takt(); } catch (Throwable $e) { error_log('[sw-erweiterung] Chronik: ' . $e->getMessage()); }
        try { sw_erw_auto_takt(); } catch (Throwable $e) { error_log('[sw-erweiterung] Autotrigger: ' . $e->getMessage()); }
    } finally {
        sw_sperre_frei('erw');
    }
}

function sw_erw_erledigt(array &$p, string $k, string $log): void {
    $p['erledigt'][$k] = time();
    $p['log'][] = [time(), $log];
}

function sw_erw_takt_plan(array $p): void {
    $jetzt = time();
    $t = (int) $p['termin'];
    foreach (sw_erw_schritte($p) as $k => [$label, $wann]) {
        if (!empty($p['erledigt'][$k])) continue;
        // Nichts vor der Sicherung: solange sie fehlt, bleibt alles andere stehen
        if ($k !== 'sicherung' && empty($p['erledigt']['sicherung'])) break;
        if ($jetzt < $wann) continue;
        if (in_array($k, ['news_offen', 'kurier_danach'], true)) continue;      // erst nach erfolgreichem Wechsel
        if ($k === 'sicherung') {
            $sa = $p['sicherung_auftrag'] ?? '';
            if ($sa === '') {
                if (!empty($p['sicherung_fehler'])) break;
                $name = 'vor-ereignisse-' . $p['ziel'] . '-' . wp_date('Ymd-Hi');
                $r = function_exists('sw_np_auftrag') ? sw_np_auftrag('erweiterung-sichern', $name, ['countdown' . (int) ($p['sicherung_countdown'] ?? 5)]) : new WP_Error('np', 'Tabula rasa fehlt');
                if (is_wp_error($r)) { $p['log'][] = [time(), 'Sicherung wartet: ' . $r->get_error_message()]; break; }
                $p['sicherung_auftrag'] = $r;
                $p['sicherung_name'] = $name;
                $p['log'][] = [time(), 'Sicherung gestartet: ' . $name . ' (Auftrag ' . $r . ')'];
                break;
            }
            $zu = '';
            foreach (function_exists('sw_np_auftraege') ? sw_np_auftraege(30) : [] as $a) if ($a['id'] === $sa) $zu = $a['zustand'];
            if ($zu === 'fertig') { sw_erw_erledigt($p, 'sicherung', 'Sicherung fertig: ' . ($p['sicherung_name'] ?? '')); continue; }
            if ($zu === 'fehler') {
                $p['sicherung_auftrag'] = '';
                $p['sicherung_fehler'] = time();
                $p['log'][] = [time(), 'Sicherung FEHLGESCHLAGEN – nichts wurde angekündigt. Log ansehen und „Sicherung erneut“ drücken.'];
                // nicht von selbst wiederholen – erst der Knopf „Sicherung erneut“ löscht sicherung_fehler
            }
            break;   // läuft noch (oder Fehler) – nichts anderes beginnt
        }
        if ($k === 'news') {
            if (!empty($p['news'])) {
                [$titel, $html] = sw_erw_news_text($p);
                $id = wp_insert_post(['post_title' => $titel, 'post_content' => "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->", 'post_status' => 'publish', 'post_type' => 'post'], true);
                sw_erw_erledigt($p, $k, is_wp_error($id) ? 'Neuigkeit fehlgeschlagen: ' . $id->get_error_message() : 'Neuigkeit veröffentlicht (Beitrag ' . $id . ')');
                if (!is_wp_error($id) && function_exists('sw_dc_send') && function_exists('sw_sw_on') && sw_sw_on('discord')) {
                    sw_dc_send(['content' => '**' . $titel . '** – ' . get_permalink($id)]);
                }
            } else {
                sw_erw_erledigt($p, $k, 'Neuigkeit abgewählt');
            }
        } elseif (str_starts_with($k, 'ansage_')) {
            // verspätete Ansagen (Plan kurzfristig angelegt) nicht nachholen – nur die jüngste zählt
            if ($jetzt - $wann > 3 * HOUR_IN_SECONDS) { sw_erw_erledigt($p, $k, 'Ansage übersprungen (zu spät geplant)'); continue; }
            $r = function_exists('sw_tk_soap') ? sw_tk_soap('announce ' . sw_erw_ansage($p)) : [false, 'SOAP fehlt'];
            sw_erw_erledigt($p, $k, $r[0] ? 'Ansage im Spiel: ' . sw_erw_ansage($p) : 'Ansage fehlgeschlagen: ' . $r[1]);
        } elseif ($k === 'sonder') {
            wp_schedule_single_event(time() + 5, 'sw_erw_sonder_jetzt', [!empty($p['sonder_entwurf'])]);
            sw_erw_erledigt($p, $k, 'Sonderausgabe angestoßen');
        } elseif ($k === 'pruefen') {
            $r = function_exists('sw_np_auftrag') ? sw_np_auftrag('erweiterung-pruefen', $p['ziel']) : new WP_Error('np', 'Tabula rasa fehlt');
            if (is_wp_error($r) && $jetzt - $wann < HOUR_IN_SECONDS) continue;   // Läufer belegt – im nächsten Takt noch einmal
            if (!is_wp_error($r)) $p['pruef_auftrag'] = $r;
            sw_erw_erledigt($p, $k, is_wp_error($r) ? 'Vorab-Prüfung nicht gestartet: ' . $r->get_error_message() : 'Vorab-Prüfung gestartet (' . $r . ')');
        } elseif ($k === 'umstellung') {
            $opt = ['countdown' . (int) $p['countdown'], 'konten' . (int) $p['konten']];
            $opt[] = (int) $p['vorhut'] > 0 ? 'vorhut' . (int) $p['vorhut'] : 'ohne-vorhut';
            $r = function_exists('sw_np_auftrag') ? sw_np_auftrag('erweiterung-wechseln', $p['ziel'], $opt) : new WP_Error('np', 'Tabula rasa fehlt');
            if (is_wp_error($r)) {
                // belegt (z. B. Nachtsicherung) – bis 2 Stunden nach dem Termin weiter versuchen, dann aufgeben
                if ($jetzt - $t < 2 * HOUR_IN_SECONDS) { $p['log'][] = [time(), 'Umstellung wartet: ' . $r->get_error_message()]; sw_erw_speichern($p); return; }
                $p['status'] = 'fehler';
                sw_erw_erledigt($p, $k, 'Umstellung nicht gestartet: ' . $r->get_error_message());
            } else {
                $p['status'] = 'umstellung';
                $p['auftrag'] = $r;
                sw_erw_erledigt($p, $k, 'Umstellung gestartet (Auftrag ' . $r . ')');
            }
        } elseif ($k === 'post' || $k === 'build' || str_starts_with($k, 'ev_')) {
            sw_erw_schritt_extra($p, $k, $label);
        } else {
            sw_erw_erledigt($p, $k, $label);   // invasion/finale/bots: laufen über SW_Legion.lua bzw. sw_erw_bots_eintrag (Verwaltung schreibt)
        }
    }
    // Auftrag fertig?
    if (($p['status'] ?? '') === 'umstellung' && !empty($p['auftrag']) && function_exists('sw_np_auftraege')) {
        foreach (sw_np_auftraege(20) as $a) {
            if ($a['id'] !== $p['auftrag']) continue;
            if ($a['zustand'] === 'fertig') { delete_transient('sw_wg_phase'); $ist = (string) (sw_wg_phase()['raw'] ?? ''); }
            if ($a['zustand'] === 'fertig' && $ist !== '' && $ist !== $p['ziel']) {
                // Läufer fertig, aber die Welt steht woanders – meist ein Rücksprung, der diesen Plan aus der Sicherung zurückgebracht hat
                $p['status'] = 'fehler';
                $p['log'][] = [time(), 'Wechsel nicht wirksam: die Welt steht auf ' . $ist . ' statt ' . $p['ziel'] . ' (Rücksprung?) – nichts nachgezogen'];
            } elseif ($a['zustand'] === 'fertig') {
                $p['status'] = 'fertig';
                $p['fertig'] = time();
                $p['nachher_bis'] = time() + 3 * DAY_IN_SECONDS;
                $p['log'][] = [time(), 'Wechsel abgeschlossen'];
                $v = (array) get_option('sw_erw_verlauf', []);
                $v[] = ['von' => $p['von'] ?? '', 'nach' => $p['ziel'], 'zeit' => time(), 'auftrag' => $p['auftrag']];
                update_option('sw_erw_verlauf', $v, false);
                if (!empty($p['auto_danach'])) {   // SW-303: Autotrigger für das neue Kapitel einschalten
                    $au = sw_erw_auto();
                    $au['an'] = true; $au['phase'] = $p['ziel']; $au['ausgeloest'] = 0; $au['weiter'] = true;
                    if (empty($au['optionen'])) $au['optionen'] = array_intersect_key($p, array_flip(['news', 'client', 'ansagen', 'post', 'post_tage', 'bots', 'sonder', 'sonder_tage', 'build', 'build_tage', 'countdown']));
                    update_option('sw_erw_auto', $au, false);
                    $p['log'][] = [time(), 'Autotrigger für ' . $p['ziel'] . ' eingeschaltet'];
                }
                delete_transient('sw_wg_phase');
                delete_transient('sw_erw_seit');
                delete_transient('sw_zs_items');   // Zeitstrahl: Meilenstein „Das Dunkle Portal ist offen“ sofort zeigen
            } elseif ($a['zustand'] === 'fehler') {
                $p['status'] = 'fehler';
                $p['log'][] = [time(), 'Wechsel FEHLGESCHLAGEN (rc ' . $a['rc'] . ') – Log auf der Seite, Rücksprung über die Sicherung möglich'];
            }
        }
    }
    sw_erw_speichern($p);
    sw_erw_legion_sync($p);
}

function sw_erw_takt_nachher(array $p): void {
    $schritte = sw_erw_schritte($p);
    foreach ($schritte as $k => [$label, $wann]) {   // Weltereignisse, die erst nach dem Wechsel starten oder enden
        if (str_starts_with($k, 'ev_') && empty($p['erledigt'][$k]) && time() >= $wann && time() - $wann < DAY_IN_SECONDS) sw_erw_schritt_extra($p, $k, $label);
    }
    if (empty($p['erledigt']['news_offen'])) {
        $i = sw_erw_info($p['ziel']);
        $k = sw_erw_kapitelwechsel($p) ? $i['kapitel'] : null;
        $titel = $i['portal'] ? 'Das Dunkle Portal ist offen!' : ($k ? 'Das neue Kapitel hat begonnen: ' . $k['titel'] : $i['titel'] . ': jetzt freigeschaltet');
        $html = ($k
                ? '<p>Seit ' . esc_html(wp_date('G:i', (int) $p['fertig'])) . ' Uhr ist es so weit' . ($k['akt_label'] !== '' ? ' – ' . esc_html($k['akt_label']) : '') . ': ' . esc_html($k['satz']) . '</p>'
                    . ($k['lore'] !== '' ? '<p>' . esc_html($k['lore']) . '</p>' : '')
                    . ($k['neu'] ? '<p><strong>Jetzt freigeschaltet:</strong></p><ul>' . implode('', array_map(fn($x) => '<li>' . esc_html($x) . '</li>', $k['neu'])) . '</ul>' : '')
                    . '<p>Im Spiel zeigt <code>.kapitel</code> die Geschichte jederzeit noch einmal.</p>'
                : '<p>Seit ' . esc_html(wp_date('G:i', (int) $p['fertig'])) . ' Uhr ist es so weit: ' . esc_html($i['was']) . '</p>')
            . ($i['portal'] ? '<p>Die ersten Helden stehen schon auf den Stufen des Schicksals auf der Höllenfeuerhalbinsel. Allianz sammelt sich in der Ehrenfeste, Horde in Thrallmar.</p>' : '')
            . (sw_erw_neue_zeit($p) ? '<p><strong>Wichtig:</strong> Startet euren Silberwacht-Client einmal ganz neu (beenden, nicht nur ausloggen).</p>' : '');
        $id = wp_insert_post(['post_title' => $titel, 'post_content' => "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->", 'post_status' => 'publish', 'post_type' => 'post'], true);
        sw_erw_erledigt($p, 'news_offen', is_wp_error($id) ? 'Neuigkeit fehlgeschlagen' : 'Neuigkeit „ist offen“ (Beitrag ' . $id . ')');
        if (!is_wp_error($id) && function_exists('sw_dc_send') && function_exists('sw_sw_on') && sw_sw_on('discord')) sw_dc_send(['content' => '**' . $titel . '** – ' . get_permalink($id)]);
    }
    if (empty($p['erledigt']['kurier_danach']) && time() >= ($schritte['kurier_danach'][1] ?? PHP_INT_MAX) && function_exists('sw_zeitung_erstellen')) {
        sw_erw_erledigt($p, 'kurier_danach', 'Kurier am Morgen danach angestoßen');
        sw_erw_speichern($p);
        $r = sw_zeitung_erstellen(['bilder' => true, 'thema' => sw_erw_thema($p, true)]);
        $p = sw_erw_plan();
        $p['log'][] = [time(), is_wp_error($r) ? 'Kurier fehlgeschlagen: ' . $r->get_error_message() : 'Kurier erschienen (Beitrag ' . $r . ')'];
    }
    sw_erw_speichern($p);
    sw_erw_legion_sync($p);
}

/** Zusätzliche Schritte (SW-302): Brief an echte Spieler, Build-Aufmacher, Weltereignisse. */
function sw_erw_schritt_extra(array &$p, string $k, string $label): void {
    if ($k === 'post') {
        [$n, $fehler] = sw_erw_brief($p);
        sw_erw_erledigt($p, $k, 'Brief an ' . $n . ' Spieler verschickt' . ($fehler ? ' (' . $fehler . ' fehlgeschlagen)' : ''));
    } elseif ($k === 'build') {
        update_option('sw_build_thema', ['bis' => time() + 26 * HOUR_IN_SECONDS, 'thema' => sw_erw_thema($p)], false);
        sw_erw_erledigt($p, $k, 'Azeroth-Build: der Wechsel ist Aufmacher der nächsten Ausgabe');
    } elseif (preg_match('/^ev_(an|aus)_(\d+)$/', $k, $m)) {
        $r = function_exists('sw_tk_soap') ? sw_tk_soap('event ' . ($m[1] === 'an' ? 'start' : 'stop') . ' ' . (int) $m[2]) : [false, 'SOAP fehlt'];
        sw_erw_erledigt($p, $k, $label . ($r[0] ? '' : ' – fehlgeschlagen: ' . $r[1]));
    }
}
/** Brief im Spiel an den besten Charakter jedes echten Kontos (in 60 Tagen gespielt). Rückgabe [verschickt, fehlgeschlagen]. */
function sw_erw_brief(array $p): array {
    $db = sw_erw_db();
    if (!$db || !function_exists('sw_tk_soap')) return [0, 0];
    $n = sw_lm_db_names();
    $rows = sw_lm_rows($db, "SELECT ANY_VALUE(c.name) AS name FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        JOIN (SELECT c2.account, MAX(c2.level) AS s FROM {$n['char']}.characters c2 GROUP BY c2.account) m ON m.account = c.account AND m.s = c.level
        WHERE " . sw_echt_sql() . "
          AND c.logout_time >= UNIX_TIMESTAMP() - 60*86400 GROUP BY c.account LIMIT 300");
    mysqli_close($db);
    $i = sw_erw_info($p['ziel']);
    $sauber = fn($x) => str_replace(['"', "\n", "\r"], ["'", ' ', ' '], $x);
    $betreff = $sauber(mb_substr($i['titel'] . ' – ' . wp_date('j. F', (int) $p['termin']), 0, 60));
    $text = $sauber(mb_substr(sw_erw_ansage($p) . ' Mehr dazu auf der Website unter Neuigkeiten. – Eure Silberwacht', 0, 900));
    $ok = 0; $f = 0;
    foreach ($rows as $r) {
        $res = sw_tk_soap('send mail ' . $r['name'] . ' "' . $betreff . '" "' . $text . '"');
        $res[0] ? $ok++ : $f++;
    }
    return [$ok, $f];
}
/** Bots erfahren vom geplanten Wechsel (SW-302): der Eintrag fürs Bot-Wissen (acore_world.sw_wissen, quelle 6) oder null.
 *  Schreiben darf die Website dort nicht – die Verwaltung holt ihn mit dem Zustand ab und legt ihn an bzw. räumt ihn weg
 *  (dienste/dashboard/serverplan/erweiterung.js, alle 5 Minuten; die Tabelle wird bei jedem Weltstart neu gebaut). */
function sw_erw_bots_eintrag(): ?array {
    $p = sw_erw_plan();
    $an = !empty($p['bots']) && !empty($p['erledigt']['bots'])
        && (in_array($p['status'] ?? '', ['geplant', 'umstellung'], true) || (($p['status'] ?? '') === 'fertig' && time() < (int) ($p['nachher_bis'] ?? 0)));
    if (!$an) return null;
    $i = sw_erw_info($p['ziel']);
    $fertig = ($p['status'] ?? '') === 'fertig';
    return ['ref' => crc32('erw:' . $p['ziel'] . ($fertig ? ':fertig' : '')) & 0x7fffffff, 'titel' => $i['titel'] . ' (neues Kapitel, Wechsel)',
        'namen' => 'Wechsel neues Kapitel Erweiterung Höchststufe Termin wann Freischaltung ' . ($i['kapitel']['titel'] ?? ''),
        'text' => $fertig ? 'Seit ' . wp_date('j. F', (int) ($p['fertig'] ?? $p['termin'])) . ' ist es so weit: ' . $i['was'] : sw_erw_ansage($p) . ' ' . $i['was']];
}
/** Taverne: Bot-Spieler reden über den angekündigten Wechsel (ein Anlass je Tag, hoher Nachrichtenwert). */
add_filter('sw_tav_th_anlaesse', function (array $out) {
    $p = sw_erw_plan();
    if (empty($p['bots']) || empty($p['erledigt']['bots']) || !in_array($p['status'] ?? '', ['geplant', 'umstellung', 'fertig'], true)) return $out;
    if (($p['status'] ?? '') === 'fertig' && time() > (int) ($p['nachher_bis'] ?? 0)) return $out;
    $i = sw_erw_info($p['ziel']);
    $out[] = ['key' => 'erw:' . $p['ziel'] . ':' . wp_date('Y-m-d'), 'art' => 'server', 'wert' => 9,
        'fakt' => (($p['status'] ?? '') === 'fertig' ? 'Gerade passiert: ' . $i['titel'] . ' – ' . $i['was'] : 'Angekündigt: ' . sw_erw_ansage($p)), 'guids' => [], 'fraktion' => 0, 'rolle' => 'gehoert'];
    return $out;
});

/** Ruhm für echte Spieler aus sw_legion_kill: je Dämon 2, je Schreckenslord 20, höchstens 60 am Tag; nur abgeschlossene Tage
 *  (nach dem Wechsel auch der letzte). myCRED verhindert doppelte Buchung (Eintrag je Tag und Konto). */
function sw_erw_ruhm(): void {
    if (!function_exists('sw_ruhm_give') || !function_exists('sw_ruhm_accounts')) return;
    $db = sw_erw_db();
    if (!$db) return;
    $n = sw_lm_db_names();
    $da = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = 'acore_characters' AND table_name = 'sw_legion_kill'")[0]['n'] ?? 0);
    if (!$da) { mysqli_close($db); return; }
    $p = sw_erw_plan();
    $bis = ($p['status'] ?? '') === 'fertig' ? 'CURDATE() + INTERVAL 1 DAY' : 'CURDATE()';
    $rows = sw_lm_rows($db, "SELECT k.tag, c.account, SUM(k.kills) AS kills, SUM(k.fuehrer) AS fuehrer FROM {$n['char']}.sw_legion_kill k
        JOIN {$n['char']}.characters c ON c.guid = k.guid WHERE k.bot = 0 AND k.tag < $bis AND k.tag >= CURDATE() - INTERVAL 30 DAY GROUP BY k.tag, c.account");
    $konten = $rows ? sw_ruhm_accounts($db) : [];
    mysqli_close($db);
    foreach ($rows as $r) {
        $u = $konten[(int) $r['account']]['user'] ?? 0;
        if (!$u) continue;
        $betrag = min(60, (int) $r['kills'] * 2 + (int) $r['fuehrer'] * 20);
        $ref = crc32('legion-' . $r['tag'] . '-' . $r['account']) & 0x7fffffff;
        sw_ruhm_give('sw_legion', $u, $betrag, 'Verteidigung gegen die Brennende Legion (' . wp_date('j. F', strtotime($r['tag'])) . ')', $ref);
    }
}
add_filter('mycred_all_references', fn($refs) => $refs + ['sw_legion' => 'Invasion der Legion', 'sw_chronik' => 'Waage der Chronik']);

// ---------------------------------------------------------------- Ausgaben: Login, Ticker, Kalender
/** Ist ein Plan öffentlich sichtbar? [Plan, 'vorher'|'nachher'] oder null. */
function sw_erw_oeffentlich(): ?array {
    $p = sw_erw_plan();
    $st = $p['status'] ?? '';
    if (!($p['client'] ?? true)) return null;   // SW-302: Breaking News/Login/Ticker/Kalender abgewählt
    if (in_array($st, ['geplant', 'umstellung'], true) && !empty($p['erledigt']['news'])) return [$p, 'vorher'];
    if ($st === 'fertig' && time() < (int) ($p['nachher_bis'] ?? 0)) return [$p, 'nachher'];
    return null;
}
add_filter('sw_ws_news_oben', function (array $bloecke) {
    $o = sw_erw_oeffentlich();
    if (!$o) return $bloecke;
    [$p, $wann] = $o;
    $i = sw_erw_info($p['ziel']);
    $t = (int) $p['termin'];
    if ($wann === 'vorher') {
        $text = $i['titel'] . ' ' . sw_erw_spanne($t) . ' – ' . sw_erw_datum($t) . ".\n" . $i['was'];
        if (!empty($p['invasion']) && time() >= $t - (int) $p['invasion_tage'] * DAY_IN_SECONDS) $text .= "\nDie Brennende Legion greift an: Dämonen am Dunklen Portal und an den Grenzen der alten Welt. Ruhm für jeden erschlagenen Dämon!";
        $bloecke[] = [$i['portal'] ? 'Das Dunkle Portal' : $i['titel'], $text];
    } else {
        $bloecke[] = [$i['portal'] ? 'Das Dunkle Portal ist offen' : $i['titel'], $i['was']
            . (sw_erw_neue_zeit($p) ? "\nWichtig: Den Client einmal ganz neu starten." : '')];
    }
    return $bloecke;
});
add_filter('sw_ticker_extra', function (string $h) {
    $o = sw_erw_oeffentlich();
    if (!$o) return $h;
    [$p, $wann] = $o;
    $i = sw_erw_info($p['ziel']);
    $text = $wann === 'vorher' ? $i['titel'] . ' ' . sw_erw_spanne((int) $p['termin']) : ($i['portal'] ? 'Das Dunkle Portal ist offen – die Scherbenwelt wartet' : $i['titel'] . ' – jetzt freigeschaltet');
    return '<li class="sw-tk-item t-erweiterung"><span class="sw-tk-ico" aria-hidden="true">🌀</span> <strong>' . esc_html($text) . '</strong></li>' . $h;
});
add_filter('sw_kalender_termine', function (array $l) {
    [$running, $next] = $l;
    $p = sw_erw_plan();
    if (!in_array($p['status'] ?? '', ['geplant', 'umstellung'], true) || empty($p['erledigt']['news']) || !($p['client'] ?? true)) return $l;
    $i = sw_erw_info($p['ziel']);
    $t = (int) $p['termin'];
    $now = time();
    $ev = [];
    if (!empty($p['invasion'])) $ev[] = ['name' => 'Invasion der Brennenden Legion', 'desc' => 'Dämonentrupps am Dunklen Portal und an den Grenzen der alten Welt – Ruhm für jeden erschlagenen Dämon.',
        'from' => $t - (int) $p['invasion_tage'] * DAY_IN_SECONDS, 'to' => $t, 'link' => home_url('/neuigkeiten/')];
    $ev[] = ['name' => $i['titel'], 'desc' => $i['was'], 'from' => $t, 'to' => $t + 1800, 'link' => home_url('/neuigkeiten/')];
    foreach ($ev as $e) {
        if ($e['from'] <= $now && $now < $e['to']) $running[] = $e;
        elseif ($e['from'] > $now) $next[] = $e;
    }
    return [$running, $next];
});

// ---------------------------------------------------------------- Admin
add_action('admin_menu', function () {
    // Oberfläche ist die Server-Verwaltung (Gruppe „Server“ → Erweiterungswechsel); diese Seite bleibt als Rückfall nur über die Adresse erreichbar
    add_submenu_page('', 'Erweiterungswechsel', 'Erweiterungswechsel', 'manage_options', 'sw-erweiterung', 'sw_erw_admin_page');
}, 21);

/** Weltereignisse aus dem Formular: [{id, name, vor_h, dauer_h}], höchstens 8. */
function sw_erw_ereignisse_in($l): array {
    $out = [];
    foreach (array_slice(is_array($l) ? $l : [], 0, 8) as $e) {
        if (!is_array($e) || (int) ($e['id'] ?? 0) <= 0) continue;
        $out[] = ['id' => (int) $e['id'], 'name' => mb_substr(sanitize_text_field((string) ($e['name'] ?? ('Ereignis ' . (int) $e['id']))), 0, 80),
            'vor_h' => max(-72, min(336, (float) ($e['vor_h'] ?? 0))), 'dauer_h' => max(0, min(336, (float) ($e['dauer_h'] ?? 0)))];
    }
    return $out;
}

/** Eine Aktion des Admins (wp-admin-Formular oder Server-Verwaltung über REST). $in = Formularfelder, Rückgabe [ok|fehler, Text]. */
function sw_erw_aktion(string $a, array $in, string $nutzer): array {
    $P = fn(string $k, $d = '') => is_array($in[$k] ?? null) ? $d : trim(sanitize_text_field((string) ($in[$k] ?? $d)));
    $msg = ['ok', ''];
    $p = sw_erw_plan();
    $laeuft = in_array($p['status'] ?? '', ['geplant', 'umstellung'], true);
    switch ($a) {
        case 'planen':
            $ziel = $P('ziel');
            $ts = strtotime($P('datum') . ' ' . $P('zeit') . ':00 ' . wp_timezone_string());
            if (($p['status'] ?? '') === 'umstellung') { $msg = ['fehler', 'Die Umstellung läuft gerade.']; break; }
            if (!in_array($ziel, sw_erw_ziele(), true)) { $msg = ['fehler', 'Ziel liegt nicht hinter der aktuellen Phase.']; break; }
            if (!$ts || $ts < time() + HOUR_IN_SECONDS) { $msg = ['fehler', 'Der Termin muss mindestens eine Stunde in der Zukunft liegen.']; break; }
            $alt = $laeuft ? $p : [];
            $p = ['ziel' => $ziel, 'von' => sw_erw_aktuell(), 'termin' => $ts, 'status' => 'geplant', 'erstellt' => time(),
                'von_nutzer' => $nutzer,
                'news' => !empty($in['news']), 'ansagen' => !empty($in['ansagen']),
                // Die Legion fällt nur vor der Öffnung des Dunklen Portals ein – nie bei einem Kapitel innerhalb von Classic oder bei WotLK
                'invasion' => !empty($in['invasion']) && !empty(sw_erw_info($ziel)['portal']), 'invasion_tage' => max(1, min(14, (int) $P('invasion_tage', '7'))), 'finale_min' => max(15, min(240, (int) $P('finale_min', '60'))),
                'sonder' => !empty($in['sonder']), 'sonder_tage' => max(1, min(10, (int) $P('sonder_tage', '2'))), 'sonder_entwurf' => !empty($in['sonder_entwurf']),
                'countdown' => max(1, min(60, (int) $P('countdown', '15'))),
                // Vorhut nur bei neuem Zeitalter, neue Bot-Konten nur beim Portal (sw-erweiterung.sh täte sonst ohnehin nichts)
                'vorhut' => sw_erw_art($ziel) === 'kapitel' ? 0 : max(0, min(300, (int) $P('vorhut', '120'))),
                'konten' => sw_erw_art($ziel) === 'portal' ? max(0, min(100, (int) $P('konten', '30'))) : 0,
                'client' => !array_key_exists('client', $in) || !empty($in['client']),
                'post' => !empty($in['post']), 'post_tage' => max(1, min(7, (int) $P('post_tage', '1'))),
                'bots' => !empty($in['bots']),
                'build' => !empty($in['build']), 'build_tage' => max(1, min(6, (int) $P('build_tage', '1'))),
                'ereignisse' => sw_erw_ereignisse_in($in['ereignisse'] ?? []),
                'auto_danach' => !empty($in['auto_danach']),
                'held' => mb_substr(sanitize_text_field((string) ($in['held'] ?? '')), 0, 24),   // SW-304: wer die Waage geneigt hat
                'sicherung_countdown' => max(1, min(30, (int) $P('sicherung_countdown', '5'))),
                'erledigt' => [], 'log' => [[time(), 'Plan angelegt: ' . $ziel . ' am ' . sw_erw_datum($ts)]]];
            // Sicherung vor allen Ereignissen: sofort oder zu einem Zeitpunkt – auf jeden Fall vor dem ersten Ereignis
            $sz = $P('sicherung_wann', 'sofort') === 'spaeter' ? strtotime($P('sicherung_datum') . ' ' . $P('sicherung_uhr') . ':00 ' . wp_timezone_string()) : time();
            // Nur ein späterer Zeitpunkt muss vor dem ersten Ereignis liegen – „sofort“ geht immer (alles wartet ohnehin auf die
            // Sicherung; schon fällige Ereignisse kommen direkt danach, verspätete Ansagen fallen weg). Die Vorab-Prüfung zählt nicht.
            if (!$sz || $sz < time() - 60) $sz = time();
            if ($P('sicherung_wann', 'sofort') === 'spaeter') {
                $erstes = min(array_map(fn($x) => $x[1], array_diff_key(sw_erw_schritte($p + ['sicherung_zeit' => time()]), ['sicherung' => 1, 'news' => 1, 'pruefen' => 1])));
                $erstes = max($erstes, time() + HOUR_IN_SECONDS);
                if ($sz > $erstes - HOUR_IN_SECONDS) { $msg = ['fehler', 'Die Sicherung muss mindestens eine Stunde vor dem ersten Ereignis liegen (' . sw_erw_datum($erstes) . ') – oder „sofort“ wählen.']; break; }
            }
            $p['sicherung_zeit'] = $sz;
            // Verschoben: bereits Veröffentlichtes nicht noch einmal (neue Neuigkeit nur, wenn das Ziel wechselt)
            if ($alt && $alt['ziel'] === $ziel && !empty($alt['erledigt']['sicherung'])) {   // gleiche Sicherung gilt weiter
                foreach (['sicherung_auftrag', 'sicherung_name', 'sicherung_zeit'] as $k) $p[$k] = $alt[$k] ?? ($p[$k] ?? '');
                $p['erledigt']['sicherung'] = $alt['erledigt']['sicherung'];
            }
            if ($alt && $alt['ziel'] === $ziel && !empty($alt['erledigt']['news'])) { $p['erledigt']['news'] = $alt['erledigt']['news']; $p['log'][] = [time(), 'Termin verschoben (Neuigkeit gab es schon – bitte von Hand ergänzen)']; }
            sw_erw_speichern($p);
            sw_erw_legion_sync($p);
            $h = (int) wp_date('G', $ts);
            $msg = ['ok', 'Plan gespeichert: ' . sw_erw_info($ziel)['titel'] . ' am ' . sw_erw_datum($ts) . '. Die Ankündigung erscheint mit dem nächsten Takt (≤ 5 min).'
                . ($h >= 3 && $h < 6 ? ' Achtung: Zwischen 3 und 6 Uhr laufen Nachtneustart und Nachtsicherung – lieber einen anderen Termin wählen.' : '')];
            break;
        case 'absagen':
            if (($p['status'] ?? '') !== 'geplant') { $msg = ['fehler', 'Kein geplanter Wechsel.']; break; }
            $p['status'] = 'abgesagt';
            $p['log'][] = [time(), 'Abgesagt von ' . $nutzer];
            sw_erw_speichern($p);
            sw_erw_legion_sync($p);
            $msg = ['ok', 'Abgesagt. Die Invasion endet mit dem nächsten Takt im Spiel. Eine schon veröffentlichte Ankündigung bitte von Hand ändern.'];
            break;
        case 'sicherung_neu':
            if (($p['status'] ?? '') !== 'geplant' || !empty($p['erledigt']['sicherung'])) { $msg = ['fehler', 'Keine offene Sicherung.']; break; }
            $p['sicherung_zeit'] = time();
            $p['sicherung_auftrag'] = '';
            unset($p['sicherung_fehler']);
            sw_erw_speichern($p);
            $msg = ['ok', 'Sicherung wird mit dem nächsten Takt erneut gestartet.'];
            break;
        case 'pruefen':
            $ziel = $P('ziel') ?: ($p['ziel'] ?? '');
            $r = sw_np_auftrag('erweiterung-pruefen', $ziel);
            if (!is_wp_error($r)) { $p['pruef_auftrag'] = $r; sw_erw_speichern($p); }
            $msg = is_wp_error($r) ? ['fehler', $r->get_error_message()] : ['ok', 'Prüfung läuft (' . $r . ').'];
            break;
        case 'sonder':
            wp_schedule_single_event(time() + 5, 'sw_erw_sonder_jetzt', [true]);
            $msg = ['ok', 'Sonderausgabe wird als Entwurf ohne Bilder geschrieben (≤ 5 min) – unter Beiträge → Entwürfe.'];
            break;
        case 'jetzt':
            if (!$laeuft || ($p['status'] ?? '') !== 'geplant') { $msg = ['fehler', 'Erst einen Plan anlegen.']; break; }
            if ($P('bestaetigung') !== $p['ziel']) { $msg = ['fehler', 'Zur Bestätigung das Ziel „' . $p['ziel'] . '“ genau eintippen.']; break; }
            $p['termin'] = time() + (int) $p['countdown'] * MINUTE_IN_SECONDS;
            // ohne Vorab-Sicherung gibt es auch keine Ereignisse – der Wechsel sichert selbst (vor-<ziel>-…)
            if (empty($p['erledigt']['sicherung'])) $p['erledigt']['sicherung'] = time();
            foreach (['news', 'invasion', 'finale'] as $k) $p['erledigt'][$k] = $p['erledigt'][$k] ?? time();
            foreach (SW_ERW_ANSAGEN as $k => $_) $p['erledigt'][$k] = $p['erledigt'][$k] ?? time();
            $p['erledigt']['pruefen'] = $p['erledigt']['pruefen'] ?? time();
            $p['erledigt']['sonder'] = $p['erledigt']['sonder'] ?? time();
            $p['log'][] = [time(), 'Sofort umstellen (von ' . $nutzer . ')'];
            sw_erw_speichern($p);
            sw_erw_takt();
            $msg = ['ok', 'Umstellung angestoßen – Countdown im Spiel läuft.'];
            break;
        case 'auto':   // SW-303: Autotrigger einstellen
            $a = sw_erw_auto();
            $a['an'] = !empty($in['an']);
            $a['phase'] = sw_erw_aktuell();
            $a['mindestens'] = max(1, min(3, (int) $P('mindestens', '3')));
            foreach (['tage' => [1, 120], 'spieler' => [0, 100], 'bots' => [0, 100], 'vorlauf' => [1, 21], 'wochentag' => [0, 6]] as $k => [$lo, $hi]) $a[$k] = max($lo, min($hi, (int) $P($k, (string) $a[$k])));
            $a['uhrzeit'] = preg_match('/^\d{1,2}:\d{2}$/', $P('uhrzeit')) ? $P('uhrzeit') : '20:00';
            $a['weiter'] = !empty($in['weiter']);
            $a['ingame'] = !empty($in['ingame']);
            $a['ingame_tage'] = max(0, min(120, (int) $P('ingame_tage', (string) $a['ingame_tage'])));
            if (is_array($in['optionen'] ?? null)) {
                $o = [];
                foreach (['news', 'client', 'ansagen', 'post', 'bots', 'sonder', 'build', 'invasion'] as $k) $o[$k] = !empty($in['optionen'][$k]);
                foreach (['post_tage', 'sonder_tage', 'build_tage', 'countdown'] as $k) if (isset($in['optionen'][$k])) $o[$k] = (int) $in['optionen'][$k];
                $o['ereignisse'] = sw_erw_ereignisse_in($in['optionen']['ereignisse'] ?? []);
                $a['optionen'] = $o;
            }
            if (!empty($in['neu_scharf'])) $a['ausgeloest'] = 0;
            $a['von'] = $nutzer;
            update_option('sw_erw_auto', $a, false);
            $msg = ['ok', $a['an'] ? 'Autotrigger an: plant den Wechsel, sobald ' . $a['mindestens'] . ' von 3 Anzeichen erfüllt sind.' : 'Autotrigger aus.'];
            break;
        case 'zurueck':
            $name = $P('name');
            if (mb_strtolower($P('bestaetigung')) !== 'rücksprung') { $msg = ['fehler', 'Zur Bestätigung „Rücksprung“ eintippen.']; break; }
            $r = sw_np_auftrag('erweiterung-zurueck', $name);
            if (!is_wp_error($r) && $p) { $p['status'] = 'zurueck'; $p['log'][] = [time(), 'Rücksprung auf ' . $name]; sw_erw_speichern($p); }
            $msg = is_wp_error($r) ? ['fehler', $r->get_error_message()] : ['ok', 'Rücksprung läuft (' . $r . '). Die Website ist dabei einige Minuten weg.'];
            break;
    }
    return $msg;
}

add_action('admin_init', function () {
    if (empty($_POST['sw_erw_aktion']) || !current_user_can('manage_options')) return;
    check_admin_referer('sw_erw');
    $msg = sw_erw_aktion(sanitize_key(wp_unslash($_POST['sw_erw_aktion'])), wp_unslash($_POST), wp_get_current_user()->user_login);
    set_transient('sw_erw_msg_' . get_current_user_id(), $msg, 60);
    wp_safe_redirect(admin_url('admin.php?page=sw-erweiterung'));
    exit;
});

function sw_erw_zeile(string $k, string $v): string {
    return '<tr><th scope="row" style="width:220px">' . esc_html($k) . '</th><td>' . $v . '</td></tr>';
}

function sw_erw_admin_page(): void {
    if (!current_user_can('manage_options')) return;
    $p = sw_erw_plan();
    $st = $p['status'] ?? '';
    $aktuell = sw_erw_aktuell();
    $cap = function_exists('sw_wg_cap') ? sw_wg_cap($aktuell) : 60;
    $nonce = wp_nonce_field('sw_erw', '_wpnonce', true, false);
    echo '<div class="wrap"><h1>Erweiterungswechsel</h1>';
    $m = get_transient('sw_erw_msg_' . get_current_user_id());
    if ($m && $m[1] !== '') { delete_transient('sw_erw_msg_' . get_current_user_id()); echo '<div class="notice notice-' . ($m[0] === 'ok' ? 'success' : 'error') . '"><p>' . esc_html($m[1]) . '</p></div>'; }
    if (!function_exists('sw_np_auftrag')) echo '<div class="notice notice-error"><p>Tabula rasa ist aus – ohne den Auftragsläufer kann diese Seite nichts umstellen.</p></div>';

    // ---- Stand + Fahrplan
    echo '<p>Jetzt: <strong>' . esc_html(sw_erw_info($aktuell)['erw']) . '</strong>, Phase <code>' . esc_html($aktuell) . '</code>, Höchststufe <strong>' . (int) $cap . '</strong>.</p>';
    echo '<h2>Fahrplan</h2><table class="widefat striped" style="max-width:1000px"><thead><tr><th>Phase</th><th>Was kommt</th><th>Stufe</th><th></th></tr></thead><tbody>';
    $erw_vorher = '';
    foreach (sw_erw_fahrplan() as $f) {
        if ($f['erw'] !== $erw_vorher) { echo '<tr><td colspan="4"><strong>' . esc_html($f['erw']) . '</strong></td></tr>'; $erw_vorher = $f['erw']; }
        $mark = $f['jetzt'] ? '● jetzt' : ((($p['ziel'] ?? '') === $f['phase'] && in_array($st, ['geplant', 'umstellung'], true)) ? '⏳ geplant: ' . esc_html(sw_erw_datum((int) $p['termin'])) : '');
        echo '<tr><td><code>' . esc_html($f['phase']) . '</code><br><strong>' . esc_html($f['titel']) . '</strong></td><td>' . esc_html($f['was']) . '</td><td>' . (int) $f['stufe'] . '</td><td>' . $mark . '</td></tr>';
    }
    echo '</tbody></table>';

    // ---- laufender Auftrag
    $akt = function_exists('sw_np_aktiv') ? sw_np_aktiv() : null;
    if ($akt && str_starts_with($akt['befehl'], 'erweiterung')) {
        echo '<h2>Läuft gerade</h2><div id="sw-np-live">' . sw_np_live_html($akt) . '</div>';
        echo '<script>(function(){var u=' . wp_json_encode(admin_url('admin-ajax.php?action=sw_np_status&n=' . wp_create_nonce('sw_np_status'))) . ',el=document.getElementById("sw-np-live"),weg=0;'
            . 'function tick(){fetch(u,{credentials:"same-origin",cache:"no-store"}).then(function(r){if(!r.ok)throw 0;return r.json()}).then(function(j){'
            . 'if(!j.success){throw 0}weg=0;if(!j.data.aktiv){location.replace(' . wp_json_encode(admin_url('admin.php?page=sw-erweiterung')) . ');return}'
            . 'el.innerHTML=j.data.html;setTimeout(tick,5000)}).catch(function(){weg++;var n=document.getElementById("sw-np-netz");'
            . 'if(n)n.textContent="– Website gerade nicht erreichbar (Dienste stehen), versuche weiter … "+weg;setTimeout(tick,5000)})}setTimeout(tick,5000)})()</script>';
    }

    // ---- aktueller Plan
    if ($p && $st !== '') {
        $farbe = ['geplant' => '#2271b1', 'umstellung' => '#dba617', 'fertig' => '#00a32a', 'fehler' => '#d63638', 'abgesagt' => '#8c8f94', 'zurueck' => '#8c8f94'][$st] ?? '#8c8f94';
        $i = sw_erw_info($p['ziel']);
        echo '<h2>Plan: ' . esc_html($i['titel']) . ' <span style="font-size:13px;color:#fff;background:' . $farbe . ';padding:2px 8px;border-radius:10px;vertical-align:middle">' . esc_html($st) . '</span></h2>';
        echo '<table class="form-table" style="max-width:1000px">'
            . sw_erw_zeile('Ziel', '<code>' . esc_html($p['ziel']) . '</code> – ' . esc_html($i['erw']) . ', Höchststufe ' . (int) $i['stufe'])
            . sw_erw_zeile('Termin', esc_html(sw_erw_datum((int) $p['termin'])) . ($st === 'geplant' ? ' (' . esc_html(sw_erw_spanne((int) $p['termin'])) . ')' : ''))
            . sw_erw_zeile('Sicherung vorab', !empty($p['erledigt']['sicherung']) ? '✓ ' . esc_html($p['sicherung_name'] ?? 'übersprungen (Sofort-Wechsel)')
                : (!empty($p['sicherung_auftrag']) ? '⏳ läuft (' . esc_html($p['sicherung_name'] ?? '') . ')' : (!empty($p['sicherung_fehler']) ? '<strong style="color:#d63638">fehlgeschlagen</strong> – bis zur Sicherung wird nichts angekündigt'
                : 'geplant ' . esc_html(sw_erw_datum((int) $p['sicherung_zeit'])))))
            . sw_erw_zeile('Umstellung', 'Countdown ' . (int) $p['countdown'] . ' min · Vorhut ' . (int) $p['vorhut'] . ' Bots · ' . (int) $p['konten'] . ' neue Bot-Konten (bei neuer Erweiterung) · vor dem Wechsel noch einmal kalt gesichert')
            . '</table>';
        echo '<h3>Ablauf</h3><table class="widefat striped" style="max-width:1000px"><tbody>';
        foreach (sw_erw_schritte($p) as $k => [$label, $wann]) {
            $done = $p['erledigt'][$k] ?? 0;
            echo '<tr><td style="width:24px">' . ($done ? '✓' : ($wann <= time() && $st === 'geplant' ? '⏳' : '·')) . '</td><td>' . esc_html($label) . '</td><td>'
                . esc_html($done ? 'erledigt ' . wp_date('j. M, G:i', $done) : wp_date('D j. M, G:i', $wann)) . '</td></tr>';
        }
        echo '</tbody></table>';
        if (!empty($p['invasion'])) {
            $ls = sw_erw_legion_stand();
            if ($ls) echo '<p>Invasion bisher: ' . (int) ($ls['wellen'] ?? 0) . ' Einfälle, ' . (int) ($ls['daemonen'] ?? 0) . ' Dämonen erschlagen, ' . (int) ($ls['gefallen'] ?? 0) . ' Verteidiger gefallen'
                . (!empty($ls['letzter_ort']) ? ', zuletzt ' . esc_html($ls['letzter_ort']) : '') . '.</p>';
        }
        if (!empty($p['log'])) {
            echo '<details style="margin-top:.8em"><summary>Protokoll (' . count($p['log']) . ')</summary><ul style="margin-left:1.4em;list-style:disc">';
            foreach (array_reverse(array_slice($p['log'], -40)) as [$z, $t]) echo '<li><code>' . esc_html(wp_date('j. M G:i', (int) $z)) . '</code> ' . esc_html($t) . '</li>';
            echo '</ul></details>';
        }
        $pr = $p['pruef_auftrag'] ?? '';
        if ($pr !== '' && function_exists('sw_np_log') && ($log = sw_np_log($pr, 30)) !== '') {
            echo '<h3>Letzte Prüfung</h3><pre style="max-width:1000px;white-space:pre-wrap;background:#1d2327;color:#dcdcde;padding:.6em .8em;font-size:12px">' . esc_html($log) . '</pre>';
        }
        if (in_array($st, ['umstellung', 'fertig', 'fehler'], true) && !empty($p['auftrag']) && function_exists('sw_np_log') && ($log = sw_np_log($p['auftrag'], 60)) !== '') {
            echo '<details' . ($st === 'fehler' ? ' open' : '') . '><summary>Log der Umstellung</summary><pre style="max-width:1000px;white-space:pre-wrap;background:#1d2327;color:#dcdcde;padding:.6em .8em;font-size:12px">' . esc_html($log) . '</pre></details>';
        }
        if ($st === 'geplant') {
            echo '<p style="margin-top:1em">'
                . (!empty($p['sicherung_fehler']) && empty($p['erledigt']['sicherung']) ? '<form method="post" style="display:inline">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="sicherung_neu"><button class="button button-primary">Sicherung erneut</button></form> ' : '')
                . '<form method="post" style="display:inline">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="pruefen"><button class="button">Jetzt prüfen</button></form> '
                . '<form method="post" style="display:inline">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="sonder"><button class="button">Sonderausgabe als Entwurf schreiben</button></form> '
                . '<form method="post" style="display:inline" onsubmit="return confirm(\'Wechsel absagen?\')">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="absagen"><button class="button button-link-delete">Absagen</button></form></p>';
            echo '<form method="post" style="margin-top:1em;padding:.8em 1em;border:1px solid #d63638;max-width:980px">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="jetzt">'
                . '<strong>Sofort umstellen</strong> (statt zum Termin): Countdown ' . (int) $p['countdown'] . ' min, dann Sicherung und Wechsel. Nicht rückgängig zu machen außer über die Sicherung. '
                . 'Zum Bestätigen <code>' . esc_html($p['ziel']) . '</code> eintippen: <input type="text" name="bestaetigung" size="10" autocomplete="off"> <button class="button button-primary">Jetzt umstellen</button></form>';
        }
    }

    // ---- neuer Plan
    if (!in_array($st, ['umstellung'], true)) {
        $ziele = sw_erw_ziele();
        $z0 = in_array($st, ['geplant'], true) ? $p['ziel'] : ($ziele[array_search('61_64', $ziele, true) !== false ? array_search('61_64', $ziele, true) : 0] ?? '');
        $ts0 = in_array($st, ['geplant'], true) ? (int) $p['termin'] : strtotime('next saturday 20:00:00 ' . wp_timezone_string()) + 7 * DAY_IN_SECONDS;
        $opts = '';
        foreach ($ziele as $z) $opts .= '<option value="' . esc_attr($z) . '"' . selected($z, $z0, false) . '>' . esc_html($z . ' – ' . sw_erw_info($z)['titel'] . ' (Stufe ' . sw_erw_info($z)['stufe'] . ')') . '</option>';
        $v = fn(string $k, $d) => esc_attr((string) ($st === 'geplant' ? ($p[$k] ?? $d) : $d));
        $c = fn(string $k, bool $d) => checked($st === 'geplant' ? !empty($p[$k]) : $d, true, false);
        echo '<h2>' . ($st === 'geplant' ? 'Plan ändern / verschieben' : 'Wechsel planen') . '</h2><form method="post">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="planen"><table class="form-table" style="max-width:1000px">'
            . sw_erw_zeile('Ziel', '<select name="ziel">' . $opts . '</select><p class="description">Alle Phasen bis zum Ziel werden auf einmal freigeschaltet (bei 61_64 also auch Onyxia, Pechschwingenhort, Zul\'Gurub, Ahn\'Qiraj).</p>')
            . sw_erw_zeile('Termin', '<input type="date" name="datum" value="' . esc_attr(wp_date('Y-m-d', $ts0)) . '"> <input type="time" name="zeit" value="' . esc_attr(wp_date('H:i', $ts0)) . '"><p class="description">Zu dieser Zeit geht das Portal auf (Countdown davor). Nicht zwischen 3 und 6 Uhr (Nachtneustart, Nachtsicherung).</p>')
            . sw_erw_zeile('Sicherung vorab', '<label><input type="radio" name="sicherung_wann" value="sofort" checked> sofort nach dem Speichern</label> &nbsp; '
                . '<label><input type="radio" name="sicherung_wann" value="spaeter"> am <input type="date" name="sicherung_datum" value="' . esc_attr(wp_date('Y-m-d')) . '"> um <input type="time" name="sicherung_uhr" value="' . esc_attr(wp_date('H:i', time() + 2 * HOUR_IN_SECONDS)) . '"></label> &nbsp; '
                . 'Ansage <input type="number" name="sicherung_countdown" min="1" max="30" value="' . $v('sicherung_countdown', 5) . '" style="width:4em"> min'
                . '<p class="description">Kalte Sicherung des ganzen Stands (Server ~5 min angehalten) – <strong>bevor</strong> irgendetwas angekündigt wird, die Invasion beginnt oder der Kurier schreibt. Alles andere wartet darauf. Spätestens eine Stunde vor dem ersten Ereignis.</p>')
            . sw_erw_zeile('Ankündigen', '<label><input type="checkbox" name="news"' . $c('news', true) . '> Neuigkeit sofort (dazu Login-Bildschirm, Charakterauswahl, Ticker, Kalender)</label><br>'
                . '<label><input type="checkbox" name="ansagen"' . $c('ansagen', true) . '> Ansagen im Spiel 7 T, 3 T, 1 T, 6 Std und 1 Std vorher</label>')
            . sw_erw_zeile('Invasion der Legion', '<label><input type="checkbox" name="invasion"' . $c('invasion', true) . '> Dämonen-Einfälle ab <input type="number" name="invasion_tage" min="1" max="14" value="' . $v('invasion_tage', 7) . '" style="width:4em"> Tage vorher, '
                . 'Finale am Portal <input type="number" name="finale_min" min="15" max="240" value="' . $v('finale_min', 60) . '" style="width:5em"> min vorher</label><p class="description">lua_scripts/SW_Legion.lua; Ruhm für echte Spieler (2 je Dämon, 20 je Schreckenslord, höchstens 60 am Tag).</p>')
            . sw_erw_zeile('Azeroth-Kurier', '<label><input type="checkbox" name="sonder"' . $c('sonder', true) . '> Sonderausgabe <input type="number" name="sonder_tage" min="1" max="10" value="' . $v('sonder_tage', 2) . '" style="width:4em"> Tage vorher</label> '
                . '<label><input type="checkbox" name="sonder_entwurf"' . $c('sonder_entwurf', false) . '> nur als Entwurf</label><p class="description">Am Morgen nach dem Wechsel erscheint außerdem eine Ausgabe mit den ersten Stunden der neuen Zeit.</p>')
            . sw_erw_zeile('Umstellung', 'Countdown <input type="number" name="countdown" min="1" max="60" value="' . $v('countdown', 15) . '" style="width:4em"> min · '
                . 'Vorhut <input type="number" name="vorhut" min="0" max="300" value="' . $v('vorhut', 120) . '" style="width:5em"> Bots · '
                . 'neue Bot-Konten <input type="number" name="konten" min="0" max="100" value="' . $v('konten', 30) . '" style="width:4em"><p class="description">Vorhut: Bots der bisherigen Höchststufe stehen nach dem Start auf der Höllenfeuerhalbinsel (WotLK: Boreanische Tundra). Neue Konten (je ~10 Charaktere) bringen die neuen Völker – nur, wenn eine neue Erweiterung beginnt.</p>')
            . '</table><p><button class="button button-primary">' . ($st === 'geplant' ? 'Plan aktualisieren' : 'Plan speichern') . '</button></p></form>';
    }

    // ---- Rücksprung
    if (function_exists('sw_np_liste')) {
        [$liste] = sw_np_liste();
        $vor = array_filter($liste, fn($n) => str_starts_with($n['name'], 'vor-') || str_starts_with($n['name'], 'werkzustand-'));   // SW-733
        if ($vor) {
            $o = '';
            foreach ($vor as $n) $o .= '<option value="' . esc_attr($n['name']) . '">' . esc_html($n['name'] . ' (' . $n['groesse'] . ')') . '</option>';
            echo '<h2>Rücksprung</h2><form method="post" style="padding:.8em 1em;border:1px solid #d63638;max-width:980px">' . $nonce . '<input type="hidden" name="sw_erw_aktion" value="zurueck">'
                . 'Spielt die Sicherung vor dem Wechsel wieder ein – <strong>alles seit dem Wechsel geht verloren</strong> (Spielstände, Website). <select name="name">' . $o . '</select> '
                . 'Zum Bestätigen <code>Rücksprung</code> eintippen: <input type="text" name="bestaetigung" size="12" autocomplete="off"> <button class="button">Zurückspringen</button></form>';
        }
    }

    // ---- was die Umstellung von selbst erledigt / was offen bleibt
    echo '<h2>Was beim Wechsel von selbst passiert</h2><ul style="list-style:disc;margin-left:1.4em;max-width:1000px">'
        . '<li>Höchststufe, Erweiterung, Bot-Höchststufe und Bot-Karten (Scherbenwelt 530, Nordend 571) aus der Phase (Startskript <code>sw</code>).</li>'
        . '<li>Stufenverteilung der Bots bis zur neuen Höchststufe, Arena- und Schlachtfeld-Stufen, Turnier-Stufe, Exodar und Silbermond fürs Stadtleben, Stadtbelagerung, Chat-Themen (TBC), Todesritter ab Stufe 71.</li>'
        . '<li>Wachsoldaten auf die neue Höchststufe; AH-Bot und Erweiterungssperre lassen die Waren der neuen Erweiterung zu.</li>'
        . '<li>Alle Konten auf die neue Erweiterung (sonst geht niemand durchs Portal); neue Bot-Konten für Draenei und Blutelfen; Vorhut.</li>'
        . '<li>Client: Intro und Login-Bildschirm der neuen Zeit (phase.txt), Scherbenwelt-Daten werden beim ersten Besuch gestreamt.</li>'
        . '<li>Website und Wissensdatenbank: Texte mit Platzhaltern folgen der neuen Höchststufe von selbst.</li></ul>'
        . '<h2>Bleibt noch von Hand</h2><ul style="list-style:disc;margin-left:1.4em;max-width:1000px">'
        . '<li>Neubau des Weltserver-Images für zwei feste Texte im Code: Turnier-Hilfe („Stufe 60“) und Direktor-Prompt („Classic-Zeit“).</li>'
        . '<li>Stadtbürger und Wachdienst kennen Shattrath, Exodar und Silbermond noch nicht (Orte einmessen).</li>'
        . '<li>Begleiter-Karten für die neuen Bots (Tabula rasa → „Begleiter-Karten nachholen“, kostet OpenRouter).</li>'
        . '<li>Auge des Sturms für Bots (RandomBotAutoJoinBGEYCount) ist aus; nach dem Wechsel prüfen, ob es sich lohnt.</li></ul>';
    echo '</div>';
}

// ---------------------------------------------------------------- Schnittstelle für die Server-Verwaltung
// Die Seite „Erweiterungswechsel“ der Server-Verwaltung (dienste/dashboard/serverplan/ErweiterungPage.jsx, Backend
// routes/erweiterung.js) ist die Oberfläche; ausgeführt wird hier (Takt, Neuigkeiten, Kurier). Sie ruft
//   GET  /wp-json/sw/v1/erweiterung          → sw_erw_zustand()
//   POST /wp-json/sw/v1/erweiterung          {aktion, nutzer, …Felder}  → sw_erw_aktion()
// mit dem Kopf X-SW-Token = Inhalt von <Auftragsordner>/.erweiterung-token (beide Container hängen den Ordner ein,
// die Website legt die Datei beim ersten Aufruf an). Nur aus dem Docker-Netz erreichbar (Caddy leitet /wp-json weiter,
// aber ohne Schlüssel lehnt die Route ab).
function sw_erw_token(): string {
    if (!defined('SW_NP_DIR') || !is_dir(SW_NP_DIR)) return '';
    $f = SW_NP_DIR . '/.erweiterung-token';
    $t = is_file($f) ? trim((string) file_get_contents($f)) : '';
    if (strlen($t) < 32 && is_writable(SW_NP_DIR)) {
        $t = bin2hex(random_bytes(24));
        if (file_put_contents($f . '.tmp', $t) !== false) { @chmod($f . '.tmp', 0640); rename($f . '.tmp', $f); }
    }
    return $t;
}
// Schlüssel gleich beim Laden anlegen (nicht erst beim ersten REST-Aufruf – den macht die Verwaltung nur MIT Schlüssel)
add_action('init', function () {
    if (defined('SW_NP_DIR') && is_dir(SW_NP_DIR) && !is_file(SW_NP_DIR . '/.erweiterung-token')) sw_erw_token();
});
function sw_erw_rest_ok(WP_REST_Request $r): bool {
    $t = sw_erw_token();
    return $t !== '' && hash_equals($t, (string) $r->get_header('x_sw_token'));
}

/** Alles, was die Oberfläche braucht – Zeiten als Unix-Zeit und fertig formatiert (Europe/Berlin). */
function sw_erw_zustand(): array {
    $p = sw_erw_plan();
    $aktuell = sw_erw_aktuell();
    $fz = fn(int $ts) => $ts > 0 ? wp_date('D j. M, G:i', $ts) : '';
    $out = [
        'aktuell' => ['phase' => $aktuell] + array_intersect_key(sw_erw_info($aktuell), array_flip(['erw', 'stufe'])),
        'fahrplan' => [], 'ziele' => [],
        'vorschlag' => ['datum' => wp_date('Y-m-d', strtotime('next saturday 20:00:00 ' . wp_timezone_string()) + 7 * DAY_IN_SECONDS), 'zeit' => '20:00',
            'heute' => wp_date('Y-m-d'), 'in2h' => wp_date('H:i', time() + 2 * HOUR_IN_SECONDS)],
        'plan' => null, 'aktiv' => null, 'sicherungen' => [], 'bereit' => function_exists('sw_np_bereit') && sw_np_bereit(),
    ];
    $ziele = sw_erw_ziele();
    $out['fahrplan'] = sw_erw_fahrplan();
    foreach ($ziele as $z) {
        $i = sw_erw_info($z); $art = sw_erw_art($z, $aktuell);
        $out['ziele'][] = ['phase' => $z, 'titel' => $i['titel'], 'stufe' => $i['stufe'], 'erw' => $i['erw'], 'art' => $art,
            'neu' => (array) ($i['kapitel']['neu'] ?? []), 'empfehlung' => sw_erw_empfehlung($art, $z)];
    }
    $out['reife'] = sw_erw_reife();
    $out['bots_wissen'] = sw_erw_bots_eintrag();
    $out['jetzt'] = sw_erw_jetzt();
    $out['chronik'] = sw_erw_chronik();
    $out['auto'] = sw_erw_auto();
    if ($p && ($p['status'] ?? '') !== '') {
        $i = sw_erw_info($p['ziel']);
        $schritte = [];
        foreach (sw_erw_schritte($p) as $k => [$label, $wann]) {
            $done = (int) ($p['erledigt'][$k] ?? 0);
            $schritte[] = ['k' => $k, 'label' => $label, 'wann' => $wann, 'wann_text' => $fz($wann), 'erledigt' => $done, 'erledigt_text' => $fz($done),
                'faellig' => !$done && $wann <= time() && ($p['status'] ?? '') === 'geplant'];
        }
        $log = [];
        foreach (array_reverse(array_slice((array) ($p['log'] ?? []), -40)) as [$z, $t]) $log[] = ['zeit' => wp_date('j. M G:i', (int) $z), 'text' => $t];
        $out['plan'] = array_intersect_key($p, array_flip(['ziel', 'von', 'termin', 'status', 'news', 'ansagen', 'invasion', 'invasion_tage', 'finale_min', 'sonder', 'sonder_tage',
            'sonder_entwurf', 'countdown', 'vorhut', 'konten', 'sicherung_countdown', 'client', 'post', 'post_tage', 'bots', 'build', 'build_tage', 'ereignisse', 'auto_danach', 'held', 'sicherung_name', 'sicherung_auftrag', 'sicherung_fehler', 'auftrag', 'pruef_auftrag', 'von_nutzer']))
            + ['titel' => $i['titel'], 'erw' => $i['erw'], 'stufe' => $i['stufe'], 'termin_text' => sw_erw_datum((int) $p['termin']),
               'spanne' => ($p['status'] ?? '') === 'geplant' ? sw_erw_spanne((int) $p['termin']) : '',
               'sicherung_text' => !empty($p['erledigt']['sicherung']) ? '✓ ' . ($p['sicherung_name'] ?? 'übersprungen (Sofort-Wechsel)')
                   : (!empty($p['sicherung_auftrag']) ? 'läuft: ' . ($p['sicherung_name'] ?? '') : (!empty($p['sicherung_fehler']) ? 'fehlgeschlagen' : 'geplant ' . sw_erw_datum((int) ($p['sicherung_zeit'] ?? 0)))),
               'sicherung_erledigt' => !empty($p['erledigt']['sicherung']),
               'schritte' => $schritte, 'log' => $log,
               'legion' => !empty($p['invasion']) ? sw_erw_legion_stand() : [],
               'pruef_log' => !empty($p['pruef_auftrag']) && function_exists('sw_np_log') ? sw_np_log($p['pruef_auftrag'], 40) : '',
               'umstellung_log' => !empty($p['auftrag']) && function_exists('sw_np_log') ? sw_np_log($p['auftrag'], 80) : ''];
    }
    $a = function_exists('sw_np_aktiv') ? sw_np_aktiv() : null;
    if ($a) {
        $fs = sw_np_fortschritt($a['id']);
        $out['aktiv'] = $a + ['label' => SW_NP_BEFEHLE[$a['befehl']] ?? $a['befehl'], 'plan' => sw_np_plan($a['befehl']), 'phase' => $fs['phase'],
            'schritte' => array_slice($fs['schritte'], -10), 'detail' => $fs['detail'], 'log' => sw_np_log($a['id'], 40)];
    }
    if (function_exists('sw_np_liste')) {
        // SW-733: auch der Werkzustand-Nullpunkt ist ein Rückweg (er enthält seitdem Phase und Bot-Overrides wie die vor-…-Sicherungen)
        foreach (sw_np_liste()[0] as $n) if (str_starts_with($n['name'], 'vor-') || str_starts_with($n['name'], 'werkzustand-')) $out['sicherungen'][] = ['name' => $n['name'], 'groesse' => $n['groesse'], 'erstellt' => $n['erstellt']];
    }
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/erweiterung', [
        ['methods' => 'GET', 'permission_callback' => 'sw_erw_rest_ok', 'callback' => function () {
            $r = new WP_REST_Response(sw_erw_zustand());
            $r->header('Cache-Control', 'no-store');
            return $r;
        }],
        ['methods' => 'POST', 'permission_callback' => 'sw_erw_rest_ok', 'callback' => function (WP_REST_Request $r) {
            $in = (array) $r->get_json_params();
            $a = sanitize_key((string) ($in['aktion'] ?? ''));
            $nutzer = sanitize_user((string) ($in['nutzer'] ?? 'verwaltung'), true) ?: 'verwaltung';
            [$ok, $text] = sw_erw_aktion($a, $in, $nutzer . ' (Verwaltung)');
            return new WP_REST_Response(['ok' => $ok === 'ok', 'text' => $text, 'zustand' => sw_erw_zustand()], $ok === 'ok' ? 200 : 400);
        }],
    ]);
});
