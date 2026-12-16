<?php
/*
 * Silberwacht – Bestenliste & Realm-Firsts ([sw_bestenliste], Seite /bestenliste/).
 * Zweigleisig: jede Liste je für Bots (Accounts RNDBOT%) und echte Spieler („Abenteurer“) nebeneinander.
 * Echte Spieler = weder Bot noch AH-Bot noch e2e-Testkonto (Regel wie sw_bz_real_player_sql) und ohne GM-Rechte.
 * Ihre Namen sehen nur angemeldete Besucher, sonst steht dort „ein Abenteurer“ (wie Arena und Charakterseite).
 * Ranglisten: Stufe, Erfolge, Ehre, Reichtum, Gilden; „Erste ihrer Art“: der Früheste je Meilenstein laut character_achievement.date.
 * SW-716: Stufen-Meilensteine zählen erst ab dem letzten Neubeginn (Option sw_erw_neubeginn, z. B. Big Bang 21.11.2026) und nur bis
 * zur aktuellen Höchststufe – sonst stehen dort Stufen, die die Bots beim Erschaffen/Auswürfeln vor dem Prolog bekommen haben.
 * Realm-Firsts (Erfolge „… des Realms!“ aus portal.json) gibt es im Spiel nur für echte Spieler: mod-playerbots verweigert sie
 * Zufallsbots (OnPlayerBeforeAchievementComplete). 10 Minuten gecacht.
 */
defined('ABSPATH') || exit;

const SW_BL_TOP = 15;
const SW_BL_LEVELS = [13 => 80, 12 => 70, 11 => 60, 10 => 50, 9 => 40, 8 => 30, 7 => 20, 6 => 10]; // Erfolg „Stufe N“ (Namen in portal.json geprüft)
// Wörter je Gruppe: [Einzahl, Mehrzahl, Dativ Einzahl, Dativ Mehrzahl]
const SW_BL_WORT = ['bots' => ['Bot', 'Bots', 'weiterem Bot', 'weiteren Bots'],
    'spieler' => ['Abenteurer', 'Abenteurer', 'weiterem Abenteurer', 'weiteren Abenteurern']];

add_action('wp_enqueue_scripts', function () {
    if ((is_page('bestenliste') || (function_exists('sw_rh_im') && sw_rh_im('bestenliste'))) && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-zahlen', sw_sw_asset('zahlen.css'), [], null);
    }
});

/** Erfolgsnamen aus der Karte: id => [Name, Punkte, Beschreibung] */
function sw_bl_achievements(): array {
    return function_exists('sw_p_data') ? (array) (sw_p_data()['achievements'] ?? []) : [];
}

function sw_bl_bot(): string {
    return function_exists('sw_p_bot_sql') ? sw_p_bot_sql() : "UPPER(a.username) LIKE 'RNDBOT%'";
}

/** Echte Spieler: kein Bot, kein AH-Bot, kein e2e-Testkonto, keine GM-Rechte (die könnten sich Stufen und Gold geben). */
function sw_bl_spieler(string $auth): string {
    $real = function_exists('sw_bz_real_player_sql') ? sw_bz_real_player_sql('a')
        : sw_echt_sql() . " AND NOT (UPPER(a.username) REGEXP '^(GU|SM|QA)[A-Z]*[0-9][0-9A-F]{5,}\$')";
    return "($real AND a.locked = 0 AND NOT EXISTS (SELECT 1 FROM $auth.account_access aa WHERE aa.id = a.id AND aa.gmlevel > 0))";
}

/** Alle Listen für eine Gruppe ($wer = SQL-Bedingung auf a/c). */
function sw_bl_gruppe($db, array $n, string $wer, int $istBot, string $seit, array $ach, array $rf, string $seitStufe = ''): array {
    $base = "FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account WHERE $wer AND c.deleteInfos_Account IS NULL";
    $cols = "c.guid, c.name, c.class, c.race, c.level, c.gender, $istBot AS bot";
    $top = SW_BL_TOP;
    $d = [];
    $d['level'] = sw_lm_rows($db, "SELECT $cols, c.totaltime $base ORDER BY c.level DESC, c.totaltime DESC, c.guid LIMIT $top");
    $d['ehre'] = sw_lm_rows($db, "SELECT $cols, c.totalKills, c.totalHonorPoints $base AND (c.totalKills > 0 OR c.totalHonorPoints > 0)
        ORDER BY c.totalKills DESC, c.totalHonorPoints DESC, c.guid LIMIT $top");
    $d['geld'] = sw_lm_rows($db, "SELECT $cols, c.money $base AND c.money > 0 ORDER BY c.money DESC, c.guid LIMIT $top");
    $d['anzahl'] = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n $base")[0]['n'] ?? 0);
    // SW-30: Weitgereist – zu Fuß gelaufen (mod-sw-livemap), gesamt und diese Woche (ab Montag)
    $d['weit'] = sw_lm_rows($db, "SELECT $cols, ls.fuss_m, ls.reiten_m FROM {$n['char']}.sw_laufstrecke ls JOIN {$n['char']}.characters c ON c.guid = ls.guid
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE $wer AND c.deleteInfos_Account IS NULL AND ls.fuss_m >= 1 ORDER BY ls.fuss_m DESC, c.guid LIMIT $top");
    $montag = wp_date('Y-m-d', strtotime('monday this week', current_time('timestamp')));
    $d['weit_woche'] = sw_lm_rows($db, "SELECT $cols, SUM(t.fuss_m) AS fuss_m, SUM(t.reiten_m) AS reiten_m
        FROM {$n['char']}.sw_laufstrecke_tag t JOIN {$n['char']}.characters c ON c.guid = t.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE $wer AND c.deleteInfos_Account IS NULL AND t.tag >= '$montag' GROUP BY c.guid ORDER BY fuss_m DESC, c.guid LIMIT $top") ?: [];

    // Erfolge: Anzahl und Punkte je Charakter – nur ab Weltbeginn (davor: Erschaffung der Bots, keine Geschichte)
    $achBase = "FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE $wer AND c.deleteInfos_Account IS NULL$seit";
    $per = [];
    foreach (sw_lm_rows($db, "SELECT ca.guid, ca.achievement $achBase") as $r) {
        $g = (int) $r['guid'];
        $per[$g]['n'] = ($per[$g]['n'] ?? 0) + 1;
        $per[$g]['p'] = ($per[$g]['p'] ?? 0) + (int) ($ach[(string) $r['achievement']][1] ?? 0);
    }
    uasort($per, fn($x, $y) => [$y['p'], $y['n']] <=> [$x['p'], $x['n']]);
    $per = array_slice($per, 0, $top, true);
    $d['erfolge'] = [];
    if ($per) {
        $info = [];
        foreach (sw_lm_rows($db, "SELECT $cols FROM {$n['char']}.characters c WHERE c.guid IN (" . implode(',', array_keys($per)) . ')') as $r) $info[(int) $r['guid']] = $r;
        foreach ($per as $g => $v) if (isset($info[$g])) $d['erfolge'][] = $info[$g] + ['anz' => $v['n'], 'punkte' => $v['p']];
    }

    // Gilden: nur Mitglieder dieser Gruppe zählen; der Anführer kann aus der anderen Gruppe sein
    $d['gilden'] = sw_lm_rows($db, "SELECT g.guildid, g.name, COUNT(*) AS members, AVG(c.level) AS lvl, g.createdate,
            lc.name AS leader, lc.class AS lclass, lc.race AS lrace, lc.level AS llevel, UPPER(la.username) LIKE 'RNDBOT%' AS lbot
        FROM {$n['char']}.guild g JOIN {$n['char']}.guild_member m ON m.guildid = g.guildid JOIN {$n['char']}.characters c ON c.guid = m.guid
        JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.characters lc ON lc.guid = g.leaderguid LEFT JOIN {$n['auth']}.account la ON la.id = lc.account
        WHERE $wer GROUP BY g.guildid, g.name, g.createdate, lc.name, lc.class, lc.race, lc.level, la.username
        ORDER BY members DESC, lvl DESC, g.name LIMIT 20");

    // Erste ihrer Art: Früheste je Stufen-Erfolg (gesamt) und je Klasse auf der aktuellen Höchststufe (60/70/80)
    // SW-716: ab dem letzten Neubeginn ($seitStufe), Erfolge davor stammen aus einer gelöschten Welt
    $achErste = $seitStufe !== '' ? "FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE $wer AND c.deleteInfos_Account IS NULL$seitStufe" : $achBase;
    $first = function (int $achId, string $extra = '', bool $stufe = true) use ($db, $cols, $achBase, $achErste) {
        $w = ($stufe ? $achErste : $achBase) . " AND ca.achievement = $achId $extra";
        $r = sw_lm_rows($db, "SELECT ca.date, $cols $w ORDER BY ca.date, c.guid LIMIT 1");
        if (!$r) return null;
        $same = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n $w AND ca.date = " . (int) $r[0]['date'])[0]['n'] ?? 1);
        $all = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n $w")[0]['n'] ?? 1);
        return $r[0] + ['gleichzeitig' => max(0, $same - 1), 'alle' => $all];
    };
    $d['erste'] = [];
    $capErste = function_exists('sw_wg_stand') ? (int) sw_wg_stand()['stufe'] : 80;
    foreach (SW_BL_LEVELS as $aid => $lvl) {
        if ($lvl > $capErste) continue;   // SW-716: Stufen über der Höchststufe gibt es in dieser Welt (noch) nicht
        $f = $first($aid);
        if ($f) $d['erste'][] = ['stufe' => $lvl, 'ach' => $aid] + $f;
    }
    $d['klasse'] = [];
    $classes = defined('SW_P_CLASS') ? SW_P_CLASS : [];
    $capStufe = function_exists('sw_wg_stand') ? (int) sw_wg_stand()['stufe'] : 60;
    $capAch = array_search($capStufe, SW_BL_LEVELS, true);
    foreach ($classes as $cid => $cl) {
        if ($capAch !== false) {
            $f = $first((int) $capAch, 'AND c.class = ' . (int) $cid);
            if ($f) $d['klasse'][] = ['titel' => $cl[0], 'ach' => (int) $capAch] + $f;
            continue;
        }
        // Höchststufe ohne eigenen Erfolg (z. B. 64 in 61_64): kein Datum – wer am längsten (Spielzeit c.leveltime) auf ihr steht
        $r = sw_lm_rows($db, "SELECT $cols, c.leveltime $base AND c.level = $capStufe AND c.class = " . (int) $cid . " ORDER BY c.leveltime DESC, c.guid LIMIT 1");
        if (!$r) continue;
        $all = (int) (sw_lm_rows($db, "SELECT COUNT(*) AS n $base AND c.level = $capStufe AND c.class = " . (int) $cid)[0]['n'] ?? 1);
        $d['klasse'][] = ['titel' => $cl[0], 'gleichzeitig' => max(0, $all - 1), 'alle' => $all] + $r[0];
    }
    // Seltene Erfolge: die wenigsten Träger dieser Gruppe, mit dem jeweils Ersten
    $rare = sw_lm_rows($db, "SELECT ca.achievement, COUNT(*) AS n, MIN(ca.date) AS first $achBase GROUP BY ca.achievement ORDER BY n ASC, first ASC LIMIT 60");
    $d['selten'] = [];
    foreach ($rare as $r) {
        $id = (int) $r['achievement'];
        if (!isset($ach[(string) $id]) || isset(SW_BL_LEVELS[$id]) || in_array($id, $rf, true)) continue;
        $f = $first($id, '', false);
        if ($f) $d['selten'][] = ['ach' => $id, 'aname' => (string) $ach[(string) $id][0], 'adesc' => (string) ($ach[(string) $id][2] ?? '')] + $f;
        if (count($d['selten']) >= 12) break;
    }
    return $d;
}

function sw_bl_data(): array {
    $c = get_transient('sw_bl_daten');
    if (is_array($c) && isset($c['bots'], $c['spieler'])) return $c;
    if (!function_exists('sw_lm_connect') || !function_exists('sw_lm_rows')) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $seit = function_exists('sw_weltbeginn') && sw_weltbeginn() > 0 ? ' AND ca.date >= ' . sw_weltbeginn() : '';
    // SW-716: Stufen-Meilensteine erst ab dem letzten Neubeginn (Big Bang), sonst ab Weltbeginn
    $nb = function_exists('sw_weltbeginn') ? sw_weltbeginn() : 0;
    foreach ((array) get_option('sw_erw_neubeginn', []) as $e) $nb = max($nb, (int) ($e['zeit'] ?? 0));
    $seitStufe = $nb > 0 ? ' AND ca.date >= ' . $nb : '';
    $ach = sw_bl_achievements();
    $rf = [];
    foreach ($ach as $id => $a) {
        if (is_array($a) && preg_match('/des Realms/u', (string) ($a[0] ?? ''))) $rf[] = (int) $id;
    }
    $capStufe = function_exists('sw_wg_stand') ? (int) sw_wg_stand()['stufe'] : 60;
    // Je Klasse zählt die Höchststufe der Phase; nur Stufen mit eigenem Erfolg (60/70/80) haben ein Datum
    $d = ['t' => time(), 'klasse_stufe' => $capStufe, 'klasse_datum' => in_array($capStufe, SW_BL_LEVELS, true), 'rf_alle' => count($rf)];
    $d['bots'] = sw_bl_gruppe($db, $n, sw_bl_bot(), 1, $seit, $ach, $rf, $seitStufe);
    $d['spieler'] = sw_bl_gruppe($db, $n, sw_bl_spieler($n['auth']), 0, $seit, $ach, $rf, $seitStufe);

    // Echte Realm-Firsts: wer sie im Spiel hat (Bots bekommen sie nicht, GM-Konten schon – dann zeigen wir sie trotzdem, so steht es im Spiel)
    $d['realmfirst'] = $rf ? sw_lm_rows($db, "SELECT ca.achievement, ca.date, c.guid, c.name, c.class, c.race, c.level, c.gender, " . sw_bl_bot() . " AS bot
        FROM {$n['char']}.character_achievement ca JOIN {$n['char']}.characters c ON c.guid = ca.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE ca.achievement IN (" . implode(',', $rf) . ")$seit ORDER BY ca.date") : [];
    mysqli_close($db);
    set_transient('sw_bl_daten', $d, 10 * MINUTE_IN_SECONDS);
    return $d;
}

/** Name mit Klassenfarbe; echte Spieler nur für angemeldete Besucher, sonst „ein Abenteurer“ (Stufe/Volk/Klasse bleiben sichtbar). */
function sw_bl_link(array $c, bool $meta = false): string {
    if (!(int) ($c['bot'] ?? 1) && !is_user_logged_in()) {
        $h = '<span class="sw-muted">ein Abenteurer</span>';
        if ($meta && isset($c['level']) && defined('SW_P_CLASS')) {
            $h .= ' <span class="sw-muted">Stufe ' . (int) $c['level'] . ' ' . esc_html(SW_P_RACE[(int) ($c['race'] ?? 0)] ?? '') . ' '
                . esc_html(SW_P_CLASS[(int) $c['class']][0] ?? '') . '</span>';
        }
        return $h;
    }
    if (function_exists('sw_p_char_link')) return sw_p_char_link($c, $meta);
    return esc_html((string) $c['name']);
}

/** Leere Spalte im Duo: welche Gruppe gerade dran ist, setzt sw_bl_duo (SW-6). */
function sw_bl_leer(): string {
    return '<p class="sw-muted">' . (($GLOBALS['sw_bl_g'] ?? '') === 'spieler' ? 'Noch kein echter Abenteurer hier – der Platz ist frei.' : 'Noch kein Bot hier.') . '</p>';
}

function sw_bl_table(array $rows, array $head, callable $cells): string {
    if (!$rows) return sw_bl_leer();
    $h = '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>#</th>';
    foreach ($head as $th) $h .= '<th' . ($th[1] ? ' class="num"' : '') . '>' . esc_html($th[0]) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach (array_values($rows) as $i => $r) {
        $h .= '<tr' . ($i < 3 ? ' class="gz-top"' : '') . '><td class="rk">' . ($i + 1) . '</td>' . $cells($r) . '</tr>';
    }
    return $h . '</tbody></table></div>';
}

function sw_bl_dur(int $s): string {
    return function_exists('sw_p_duration') ? sw_p_duration($s) : (intdiv($s, 3600) . ' Std');
}

function sw_bl_first_card(array $f, string $title, string $g): string {
    $w = SW_BL_WORT[$g];
    $when = $f['date'] ? wp_date('j. F Y, H:i', (int) $f['date']) : '';
    $same = (int) $f['gleichzeitig'];
    $all = (int) $f['alle'];
    return '<div class="gz-card"><p class="gz-label">' . esc_html($title) . '</p><h3>' . sw_bl_link($f) . '</h3>'
        . '<p class="gz-sub">' . esc_html($when) . ($same ? ' · zeitgleich mit ' . number_format_i18n($same) . ' ' . ($same === 1 ? $w[2] : $w[3]) : '')
        . '</p><p class="gz-sub">Inzwischen ' . number_format_i18n($all) . ' ' . ($all === 1 ? $w[0] : $w[1]) . '</p></div>';
}

/** Zwei Spalten nebeneinander (schmal untereinander): $fn($gruppe, $daten) liefert den Inhalt je Spalte. */
function sw_bl_duo(array $d, callable $fn): string {
    $h = '<div class="gz-duo">';
    foreach (['bots' => 'Bots', 'spieler' => 'Abenteurer'] as $g => $t) {
        $GLOBALS['sw_bl_g'] = $g;
        $h .= '<section class="gz-duo-col gz-duo-' . $g . '"><p class="gz-duo-h"><span class="gz-pill' . ($g === 'spieler' ? ' gold' : '') . '">' . $t . '</span></p>'
            . $fn($g, $d[$g]) . '</section>';
    }
    return $h . '</div>';
}

add_shortcode('sw_bestenliste', function () {
    $d = sw_bl_data();
    if (!$d) return '<p class="sw-notice">Die Spieldatenbank ist gerade nicht erreichbar.</p>';
    $ach = sw_bl_achievements();
    $cls = fn($r) => esc_html(defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']][0] ?? '') : '');
    $nf = fn($v) => number_format_i18n((int) $v);
    $money = fn($c) => function_exists('sw_p_money') ? sw_p_money((int) $c) : $nf(intdiv((int) $c, 10000)) . ' g';
    $sp = (int) $d['spieler']['anzahl'];

    // Alle Ranglisten beider Gruppen leer (auch keine Realm-Firsts): Bild statt „Noch keine Einträge.“ in jedem Abschnitt
    $leer = !$d['realmfirst'];
    foreach (['bots', 'spieler'] as $g) {
        foreach (['level', 'ehre', 'geld', 'erfolge', 'gilden', 'erste', 'klasse', 'selten', 'weit'] as $k) $leer = $leer && empty($d[$g][$k]);
    }
    if ($leer && function_exists('sw_leer')) {
        return '<div class="gz-wrap gz-bl alignwide"><p class="sw-lead">Wer ist der Stärkste, Reichste, Fleißigste auf Silberwacht? '
            . 'Hier stehen Bots und echte Abenteurer nebeneinander – und wer bei den großen Meilensteinen als Erster da war.</p>'
            . sw_leer('bestenliste') . '</div>';
    }

    $out ='<div class="gz-wrap gz-bl alignwide"><p class="sw-lead">Wer ist der Stärkste, Reichste, Fleißigste auf Silberwacht? Links stehen die ' . $nf($d['bots']['anzahl'])
        . ' Bots, rechts ' . ($sp === 1 ? 'der eine echte Abenteurer' : 'die ' . $nf($sp) . ' Charaktere echter Abenteurer') . ' – jede Liste doppelt, '
        . 'dazu wer bei den großen Meilensteinen als Erster da war.</p>';
    $out .= '<nav class="sw-chips"><a class="sw-chip" href="#realm-firsts">Realm-Firsts</a><a class="sw-chip" href="#stufe">Stufe</a>'
        . '<a class="sw-chip" href="#erfolge">Erfolge</a><a class="sw-chip" href="#ehre">Ehre</a><a class="sw-chip" href="#reichtum">Reichtum</a>'
        . '<a class="sw-chip" href="#gilden">Gilden</a><a class="sw-chip" href="#weitgereist">Weitgereist</a></nav>';

    // Realm-Firsts (im Spiel nur für echte Spieler)
    $out .= '<h2 id="realm-firsts">Realm-Firsts</h2><p class="sw-muted">Die echten „Erster … des Realms!“-Erfolge vergibt das Spiel nur an echte Abenteurer – '
        . 'Bots können sie nicht holen. Jeder davon geht genau einmal an den ganzen Realm.</p>';
    if ($d['realmfirst']) {
        $out .= '<div class="gz-first">';
        foreach ($d['realmfirst'] as $r) {
            $a = $ach[(string) $r['achievement']] ?? ['Realm-First'];
            $out .= '<div class="gz-card"><p class="gz-label"><span class="gz-pill gold">Realm-First</span></p><h3>' . esc_html((string) $a[0]) . '</h3><p>'
                . sw_bl_link($r, true) . '</p><p class="gz-sub">' . esc_html(wp_date('j. F Y, H:i', (int) $r['date'])) . '</p></div>';
        }
        $out .= '</div>';
        $offen = (int) $d['rf_alle'] - count($d['realmfirst']);
        if ($offen > 0) $out .= '<p class="sw-muted">Noch ' . $nf($offen) . ' Realm-Firsts sind zu haben.</p>';
    } else {
        $rfText = 'Alle ' . $nf($d['rf_alle']) . ' sind noch zu haben. Bis dahin zählt, wer zuerst da war – gleich darunter.';
        $out .= function_exists('sw_leer') ? sw_leer('bestenliste', ['titel' => 'Noch hat niemand einen Realm-First.', 'text' => $rfText])
            : '<p class="sw-muted">' . esc_html($rfText) . '</p>';
    }

    $out .= '<h3>Erste ihrer Art</h3><p class="sw-muted">Wer jede Stufe als Erster erreicht hat – gezählt seit dem letzten Neubeginn der Welt. '
        . 'Höhere Stufen kommen dazu, sobald ein neues Kapitel sie freigibt.</p>';
    $out .= sw_bl_duo($d, function ($g, $x) {
        if (!$x['erste']) return sw_bl_leer();
        $h = '<div class="gz-first">';
        foreach ($x['erste'] as $f) $h .= sw_bl_first_card($f, 'Erster ' . SW_BL_WORT[$g][0] . ' auf Stufe ' . (int) $f['stufe'], $g);
        return $h . '</div>';
    });

    $kst = (int) $d['klasse_stufe'];
    $datum = !empty($d['klasse_datum']) || !isset($d['klasse_datum']);   // alter Cache ohne Feld: wie bisher
    if ($datum) {
        $out .= '<h3>Zuerst auf Stufe ' . $kst . ' – je Klasse</h3>';
    } else {
        $out .= '<h3>Schon auf Höchststufe ' . $kst . ' – je Klasse</h3><p class="sw-muted">Für Stufe ' . $kst . ' gibt es keinen Erfolg mit Datum. '
            . 'Darum steht hier je Klasse, wer am längsten (in Spielzeit) auf Stufe ' . $kst . ' ist, und wie viele es schon geschafft haben.</p>';
    }
    $out .= sw_bl_duo($d, function ($g, $x) use ($datum, $kst) {
        if (!$x['klasse']) return sw_bl_leer();
        $h = '<div class="sw-table-wrap"><table class="sw-table"><thead><tr><th>Klasse</th><th>' . SW_BL_WORT[$g][0] . '</th><th>'
            . ($datum ? 'Wann' : 'Spielzeit auf Stufe ' . $kst) . '</th></tr></thead><tbody>';
        foreach ($x['klasse'] as $f) {
            $mehr = (int) $f['gleichzeitig'] ? ' <span class="sw-muted">+' . (int) $f['gleichzeitig'] . ($datum ? ' zeitgleich' : ' weitere') . '</span>' : '';
            $h .= '<tr><td>' . esc_html($f['titel']) . '</td><td>' . sw_bl_link($f) . $mehr . '</td><td>'
                . esc_html($datum ? wp_date('j. M Y, H:i', (int) $f['date']) : sw_bl_dur((int) ($f['leveltime'] ?? 0))) . '</td></tr>';
        }
        return $h . '</tbody></table></div>';
    });

    $out .= '<h3>Seltene Erfolge – wer hatte sie zuerst?</h3>';
    $out .= sw_bl_duo($d, function ($g, $x) use ($nf) {
        if (!$x['selten']) return sw_bl_leer();
        // Gleichnamige Erfolge je Fraktion (z. B. „Nicht in meinem Haus“): Fraktion des Ersten dazuschreiben
        $namen = array_count_values(array_map(fn($f) => (string) $f['aname'], $x['selten']));
        $allianz = defined('SW_P_ALLIANCE') ? SW_P_ALLIANCE : [1, 3, 4, 7, 11];
        $h = '<ul class="gz-list">';
        foreach ($x['selten'] as $f) {
            $fr = ($namen[(string) $f['aname']] ?? 0) > 1 ? ' (' . (in_array((int) ($f['race'] ?? 0), $allianz, true) ? 'Allianz' : 'Horde') . ')' : '';
            $h .= '<li><b>' . esc_html($f['aname'] . $fr) . '</b>' . ($f['adesc'] !== '' ? ' <span class="sw-muted">– ' . esc_html($f['adesc']) . '</span>' : '')
                . '<br>' . sw_bl_link($f) . ' <span class="sw-muted">· ' . esc_html(wp_date('j. M Y', (int) $f['date'])) . ' · '
                . ((int) $f['alle'] === 1 ? 'bisher als Einziger' : 'bisher ' . $nf($f['alle']) . ' ' . SW_BL_WORT[$g][1]) . '</span></li>';
        }
        return $h . '</ul>';
    });

    $out .= '<h2 id="stufe">Höchste Stufe</h2><p class="sw-muted">Bei gleicher Stufe zählt die längere Spielzeit.</p>'
        . sw_bl_duo($d, fn($g, $x) => sw_bl_table($x['level'], [[SW_BL_WORT[$g][0], false], ['Stufe', true], ['Spielzeit', true]],
            fn($r) => '<td>' . sw_bl_link($r) . ' <span class="sw-muted">' . $cls($r) . '</span></td><td class="num">' . (int) $r['level'] . '</td><td class="num">'
                . esc_html(sw_bl_dur((int) $r['totaltime'])) . '</td>'));

    // SW-30: Weitgereist (zu Fuß gelaufen), gesamt und diese Woche
    if (function_exists('sw_lm_km')) {
        $weitTab = fn(string $was) => fn($g, $x) => sw_bl_table($x[$was] ?? [], [[SW_BL_WORT[$g][0], false], ['zu Fuß', true], ['Schritte', true], ['geritten', true]],
            fn($r) => '<td>' . sw_bl_link($r) . ' <span class="sw-muted">' . $cls($r) . '</span></td><td class="num"><b>' . esc_html(sw_lm_km((float) $r['fuss_m'])) . '</b></td><td class="num">'
                . esc_html(sw_lm_schritte((float) $r['fuss_m'])) . '</td><td class="num sw-muted">' . esc_html(sw_lm_km((float) $r['reiten_m'])) . '</td>');
        $out .= '<h2 id="weitgereist">Weitgereist</h2><p class="sw-muted">Zu Fuß gelaufene Strecke – Reiten steht daneben, Flugmeister, Schiff und Teleport zählen nicht. Ein Schritt = 0,75 m.</p>'
            . sw_bl_duo($d, $weitTab('weit')) . '<h3>Diese Woche <small class="sw-muted">seit Montag</small></h3>' . sw_bl_duo($d, $weitTab('weit_woche'));
    }

    $out .= '<h2 id="erfolge">Meiste Erfolge</h2><p class="sw-muted">Sortiert nach Erfolgspunkten, dann nach Anzahl.</p>'
        . sw_bl_duo($d, fn($g, $x) => sw_bl_table($x['erfolge'], [[SW_BL_WORT[$g][0], false], ['Punkte', true], ['Erfolge', true]],
            fn($r) => '<td>' . sw_bl_link($r, true) . '</td><td class="num">' . $nf($r['punkte']) . '</td><td class="num">' . $nf($r['anz']) . '</td>'));

    $out .= '<h2 id="ehre">Ehre</h2><p class="sw-muted">Ehrenhafte Siege im Kampf gegen die andere Fraktion und die gesammelte Ehre.</p>'
        . sw_bl_duo($d, fn($g, $x) => sw_bl_table($x['ehre'], [[SW_BL_WORT[$g][0], false], ['Siege', true], ['Ehre', true]],
            fn($r) => '<td>' . sw_bl_link($r, true) . '</td><td class="num">' . $nf($r['totalKills']) . '</td><td class="num">' . $nf($r['totalHonorPoints']) . '</td>'));

    $out .= '<h2 id="reichtum">Die Reichsten</h2>'
        . sw_bl_duo($d, fn($g, $x) => sw_bl_table($x['geld'], [[SW_BL_WORT[$g][0], false], ['Vermögen', true]],
            fn($r) => '<td>' . sw_bl_link($r, true) . '</td><td class="num">' . $money($r['money']) . '</td>'));

    $out .= '<h2 id="gilden">Gilden</h2><p class="sw-muted">Links zählen die Bot-Mitglieder, rechts die echten Abenteurer; bei Gleichstand entscheidet die Durchschnittsstufe.</p>'
        . sw_bl_duo($d, fn($g, $x) => sw_bl_table($x['gilden'], [['Gilde', false], ['Mitgl.', true], ['Ø Stufe', true], ['Anführer', false]],
            fn($r) => '<td><a href="' . esc_url(home_url('/gilde/' . rawurlencode($r['name']) . '/')) . '">&lt;' . esc_html($r['name']) . '&gt;</a></td><td class="num">'
                . $nf($r['members']) . '</td><td class="num">' . number_format_i18n((float) $r['lvl'], 1) . '</td><td>'
                . ($r['leader'] !== null ? sw_bl_link(['name' => $r['leader'], 'class' => $r['lclass'], 'race' => $r['lrace'], 'level' => $r['llevel'], 'bot' => (int) $r['lbot']]) : '–') . '</td>'));

    $out .= '<p class="sw-muted">Echte Abenteurer erscheinen mit Namen nur für angemeldete Besucher, sonst als „ein Abenteurer“. Konten mit Spielleiter-Rechten zählen nicht mit. '
        . 'Stand: ' . esc_html(wp_date('H:i', (int) $d['t'])) . ' Uhr, die Listen werden alle zehn Minuten neu berechnet.</p>';
    return $out . '</div>';
});
