<?php
/*
 * Seelenfaden Stufe 5 (SW-470, setzt SW-82 um): Die Hüter steuern ihre Charaktere. Eingebunden aus features/spieler.php.
 *
 * Tagesplan je Spieler (Tabelle heute in sw_spieler): welcher Charakter heute spielt, mit welchem Vorhaben
 * (leveln, farmen, berufe, instanz, stadt, pvp, gesellig, erkunden) und wie lange (kurz, normal, lang, pause).
 * Gilt bis zum nächsten Morgen um SW_SPB_STUNDE. Die Welt liest ihn (playerbots 0144, SwSeelenfadenHueter.cpp):
 * Charakter des Tages loggt zuerst ein, andere Charaktere des Kontos selten, Pause = keiner; der Wille bevorzugt
 * Tätigkeiten, die zum Vorhaben passen.
 *
 * Woher der Plan kommt (Spalte quelle):
 *   ki      – die Besinnung (spieler-besinnung.php) wählt Charakter, Vorhaben, Dauer und schlägt ein Wochenziel aus dem
 *             Zielkatalog vor (sw_bot_ziel, stand vorschlag, quelle hueter). Das prüft der Spielleiter in der Welt
 *             (0140): Zeitalter, Stufe, Bedingungen; ein Ablehnungsgrund wird beim Bot ein Erlebnis und beim Hüter
 *             eine Erinnerung (sw_sph_abgelehnt_merken).
 *   vorlage – Lebensstil-Vorlage (Tabelle plan_vorlage): Was die KI für dieselbe Lage (Spielertyp, Stufenband 10er,
 *             Lebensziel, Zeitalter) schon einmal geplant hat, wird wiederverwendet – ohne KI-Aufruf. Verfällt nach
 *             SW_SPH_VORLAGE_MAX Einsätzen oder SW_SPH_VORLAGE_TAGE Tagen.
 *   regel   – ohne KI und ohne Vorlage: Charakter nach Spielertyp (Twinker wechseln, sonst meist der Main), Vorhaben aus
 *             dem Lebensziel.
 * Besteht eine Vorlage, lässt die Besinnung den Planungsteil weg (spart Token).
 *
 * WP-CLI:  wp sw-spieler heute [<id|nick>] [--planen] [--trocken]
 */
defined('ABSPATH') || exit;

const SW_SPH_VORHABEN = ['leveln', 'farmen', 'berufe', 'instanz', 'stadt', 'pvp', 'gesellig', 'erkunden'];
const SW_SPH_DAUER = ['kurz', 'normal', 'lang', 'pause'];
const SW_SPH_SATZ = ['leveln' => 'Stufen sammeln', 'farmen' => 'Gold verdienen', 'berufe' => 'Berufe üben', 'instanz' => 'eine Instanz',
    'stadt' => 'ein Tag in der Stadt', 'pvp' => 'Kämpfe suchen', 'gesellig' => 'Zeit mit anderen', 'erkunden' => 'Neues entdecken'];
const SW_SPH_VORLAGE_MAX = 30;
const SW_SPH_VORLAGE_TAGE = 28;
const SW_SPH_CHARS = 4;           // so viele Charaktere (meiste Spielzeit) bekommt die KI zur Wahl

function sw_sph_install(): void {
    sw_sp_exec("CREATE TABLE IF NOT EXISTS heute (
        spieler INT UNSIGNED NOT NULL,
        von INT UNSIGNED NOT NULL COMMENT 'Unixzeit, ab der der Plan gilt',
        bis INT UNSIGNED NOT NULL COMMENT 'gilt bis (nächster Morgen)',
        guid INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Charakter des Tages (0 bei Pause)',
        vorhaben VARCHAR(12) NOT NULL DEFAULT '',
        dauer VARCHAR(8) NOT NULL DEFAULT 'normal',
        grund VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Gedanke des Hüters (privat)',
        quelle VARCHAR(8) NOT NULL DEFAULT 'regel' COMMENT 'ki, vorlage, regel',
        PRIMARY KEY (spieler, von), KEY idx_bis (bis)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Charakter des Tages, Vorhaben, Dauer (SW-470); liest playerbots 0144'");
    sw_sp_exec("CREATE TABLE IF NOT EXISTS plan_vorlage (
        schluessel VARCHAR(64) NOT NULL PRIMARY KEY COMMENT 'typ|band|lebensziel|zeitalter',
        plan JSON NOT NULL COMMENT '{vorhaben, dauer, ziel, angabe}',
        einsaetze INT UNSIGNED NOT NULL DEFAULT 0,
        seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Lebensstil-Vorlagen gegen KI-Kosten (SW-470)'");
}

/** Plan gilt bis zum nächsten Morgen um SW_SPB_STUNDE (Ortszeit). */
function sw_sph_bis(int $jetzt): int {
    $tz = wp_timezone();
    $m = (new DateTimeImmutable('@' . $jetzt))->setTimezone($tz)->setTime(defined('SW_SPB_STUNDE') ? SW_SPB_STUNDE : 4, 0);
    if ($m->getTimestamp() <= $jetzt) $m = $m->modify('+1 day');
    return $m->getTimestamp();
}

/** 0 Classic, 1 TBC, 2 WotLK (aus dem Weltstand). */
function sw_sph_zeitalter(): int {
    $e = function_exists('sw_wg_stand') ? (string) (sw_wg_stand()['erweiterung'] ?? 'Classic') : 'Classic';
    return stripos($e, 'lich') !== false || stripos($e, 'wotlk') !== false ? 2 : (stripos($e, 'burning') !== false || stripos($e, 'tbc') !== false ? 1 : 0);
}

/** Zielkatalog (id → [name, gruppe, ab, min]) – min = Mindeststufe im aktuellen Zeitalter, 0 = gesperrt. */
function sw_sph_katalog($db): array {
    static $k = null;
    if ($k !== null) return $k;
    $k = [];
    $n = sw_lm_db_names();
    $ea = sw_sph_zeitalter();
    foreach (sw_lm_rows($db, "SELECT id, gruppe, name, ab, min_stufe FROM {$n['char']}.sw_zielkatalog ORDER BY id") as $r) {
        $min = explode('/', (string) $r['min_stufe'])[$ea] ?? '';
        $k[$r['id']] = [(string) $r['name'], (string) $r['gruppe'], (int) $r['ab'], (int) $r['ab'] <= $ea && ctype_digit($min) ? (int) $min : 0];
    }
    return $k;
}

/**
 * Charaktere eines Kontos mit Zielen (meiste Spielzeit zuerst, ohne Todesritter vor ihrem Start, höchstens SW_SPH_CHARS).
 * [guid => [name, stufe, klasse, leben, leben_pz, woche, abgelehnt[]]]
 */
function sw_sph_charaktere($db, int $konto): array {
    if (!$db || $konto <= 0) return [];
    $n = sw_lm_db_names();
    $c = $n['char'];
    $rows = sw_lm_rows($db, "SELECT guid, name, race, class, level FROM $c.characters WHERE account = $konto AND deleteDate IS NULL
        ORDER BY totaltime DESC, level DESC LIMIT " . SW_SPH_CHARS);
    if (!$rows) return [];
    $out = [];
    foreach ($rows as $r) {
        $cls = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $r['class']][0] ?? '') : '';
        $out[(int) $r['guid']] = ['name' => (string) $r['name'], 'stufe' => (int) $r['level'], 'klasse' => $cls,
            'leben' => '', 'leben_pz' => 0, 'leben_stockt' => 0, 'woche' => '', 'abgelehnt' => []];
    }
    $ids = implode(',', array_keys($out));
    $da = sw_lm_rows($db, "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . trim($c, '`') . "' AND TABLE_NAME = 'sw_bot_ziel'");
    if ((int) ($da[0]['n'] ?? 0) === 0) return $out;
    $kat = sw_sph_katalog($db);
    foreach (sw_lm_rows($db, "SELECT guid, ebene, katalog, fortschritt, stand, grund, GREATEST(fortschritt_ts, seit) zuletzt FROM $c.sw_bot_ziel WHERE guid IN ($ids)
            AND (stand IN ('aktiv', 'vorschlag') OR (stand = 'abgelehnt' AND quelle = 'hueter' AND ende >= UNIX_TIMESTAMP() - 7 * 86400))
            ORDER BY id") as $z) {
        $g = (int) $z['guid'];
        $name = $kat[$z['katalog']][0] ?? $z['katalog'];
        if ($z['stand'] === 'abgelehnt') { $out[$g]['abgelehnt'][] = "$name – " . $z['grund']; continue; }
        if ($z['ebene'] === 'leben') {
            $out[$g]['leben'] = (string) $z['katalog']; $out[$g]['leben_pz'] = (int) $z['fortschritt'];
            // SW-472: Tage ohne Fortschritt (nur aktive Ziele; ein offener Vorschlag zählt nicht)
            $out[$g]['leben_stockt'] = $z['stand'] === 'aktiv' && (int) $z['zuletzt'] > 0 ? intdiv(time() - (int) $z['zuletzt'], 86400) : 0;
        }
        else $out[$g]['woche'] = (string) $z['katalog'];
    }
    return $out;
}

function sw_sph_schluessel(array $sp, array $ch, int $ea): string {
    return (int) ($sp['typ'] ?? 0) . '|' . intdiv(max(1, (int) $ch['stufe']), 10) . '|' . ($ch['leben'] ?: '-') . '|' . $ea;
}

/** Fester Würfel je Spieler und Tag (0–99). */
function sw_sph_wurf(int $sid, string $salz = ''): int {
    return (int) (hexdec(substr(md5($sid . '|' . wp_date('Y-m-d') . '|' . $salz), 0, 6)) % 100);
}

/** Charakter des Tages ohne KI: Twinker (Typ 4) wechseln reihum, sonst meist der Main (70 %), sonst der zweite. */
function sw_sph_regel_char(array $sp, array $chars): int {
    $ids = array_keys($chars);
    if (!$ids) return 0;
    if ((int) ($sp['typ'] ?? 0) === 4) return $ids[(int) floor(time() / 86400) % count($ids)];
    return sw_sph_wurf((int) $sp['id'], 'char') < 70 || count($ids) < 2 ? $ids[0] : $ids[1];
}

/** Vorhaben aus dem Lebensziel (ohne KI). */
function sw_sph_regel_vorhaben(array $ch, int $hoechst): string {
    $l = (string) $ch['leben'];
    if (in_array($l, ['A6', 'D3', 'D4', 'D5', 'G2'], true)) return 'pvp';
    switch ($l[0] ?? '') {
        case 'B': return 'berufe';
        case 'C': return 'farmen';
        case 'E': return 'erkunden';
        case 'F': return 'gesellig';
        case 'G': return 'stadt';
        case 'A': return $ch['stufe'] < $hoechst ? 'leveln' : 'instanz';
    }
    return $ch['stufe'] < $hoechst ? 'leveln' : 'farmen';
}

function sw_sph_hoechst(int $ea): int { return [60, 70, 80][$ea] ?? 60; }

/** Plan speichern. */
function sw_sph_schreiben(int $sid, int $guid, string $vorhaben, string $dauer, string $grund, string $quelle): bool {
    $jetzt = time();
    return sw_sp_exec('INSERT INTO heute (spieler, von, bis, guid, vorhaben, dauer, grund, quelle) VALUES (' . $sid . ', ' . $jetzt . ', ' . sw_sph_bis($jetzt) . ', '
        . ($dauer === 'pause' ? 0 : $guid) . ', ' . sw_sp_q($vorhaben) . ', ' . sw_sp_q($dauer) . ', ' . sw_sp_q(mb_substr($grund, 0, 250)) . ', ' . sw_sp_q($quelle) . ')
        ON DUPLICATE KEY UPDATE guid = VALUES(guid), vorhaben = VALUES(vorhaben), dauer = VALUES(dauer), grund = VALUES(grund), quelle = VALUES(quelle)');
}

/** Wochenziel als Vorschlag des Hüters (prüft der Spielleiter in der Welt). Nur, wenn der Charakter keins hat. */
function sw_sph_wochenziel($db, int $guid, array $ch, string $ziel, string $angabe, string $grund): string {
    if ($ch['woche'] !== '') return 'hat schon eins';
    $kat = sw_sph_katalog($db);
    if (!isset($kat[$ziel])) return 'unbekannt';
    if ($kat[$ziel][3] === 0) return 'im Zeitalter gesperrt';
    $n = sw_lm_db_names();
    $angabe = preg_replace('/[^\p{L}\p{N} _\'-]/u', '', mb_substr($angabe, 0, 32));
    $ok = @mysqli_query($db, "INSERT INTO {$n['char']}.sw_bot_ziel (guid, ebene, katalog, param, stand, quelle, grund, seit) VALUES ($guid, 'woche', '"
        . mysqli_real_escape_string($db, $ziel) . "', '" . mysqli_real_escape_string($db, (string) $angabe) . "', 'vorschlag', 'hueter', '"
        . mysqli_real_escape_string($db, mb_substr($grund, 0, 250)) . "', UNIX_TIMESTAMP())");
    return $ok ? 'vorgeschlagen' : 'Fehler';
}

/** Vorlage holen (frisch genug) – null, wenn keine. */
function sw_sph_vorlage(string $key): ?array {
    $r = sw_sp_rows('SELECT plan, einsaetze FROM plan_vorlage WHERE schluessel = ' . sw_sp_q($key)
        . ' AND einsaetze < ' . SW_SPH_VORLAGE_MAX . ' AND seit >= NOW() - INTERVAL ' . SW_SPH_VORLAGE_TAGE . ' DAY')[0] ?? null;
    if (!$r) return null;
    $p = json_decode((string) $r['plan'], true);
    return is_array($p) && in_array($p['vorhaben'] ?? '', SW_SPH_VORHABEN, true) ? $p : null;
}

/**
 * Planungsteil für die Besinnung. Gibt ['text' => …, 'json' => …, 'chars' => …, 'db' => …] oder [] zurück
 * (keine Charaktere, Funktion aus, oder eine Vorlage passt – dann plant sw_sph_planen ohne KI).
 */
function sw_sph_prompt(array $sp): array {
    if (get_option('sw_sph_an', 'an') !== 'an' || !function_exists('sw_lm_connect')) return [];
    $db = sw_lm_connect();
    $chars = $db ? sw_sph_charaktere($db, (int) $sp['konto']) : [];
    if (!$chars) return [];
    $ea = sw_sph_zeitalter();
    $guid = sw_sph_regel_char($sp, $chars);
    // SW-472: stockt ein Lebensziel seit Wochen, darf die Besinnung es tauschen (dann auch mit passender Vorlage)
    $ab = max(7, (int) get_option('sw_sph_stockt_tage', 18));
    $stockt = array_keys(array_filter($chars, fn($c) => $c['leben'] !== '' && $c['leben_stockt'] >= $ab));
    if (!$stockt && sw_sph_vorlage(sw_sph_schluessel($sp, $chars[$guid], $ea))) return [];   // Vorlage passt → ohne KI
    $kat = sw_sph_katalog($db);
    $maxStufe = max(array_column($chars, 'stufe'));
    $liste = [];
    foreach ($kat as $id => [$name, , , $min]) if ($min > 0 && $min <= $maxStufe) $liste[] = "$id $name";
    $cs = [];
    foreach ($chars as $c) {
        $cs[] = ['name' => $c['name'], 'stufe' => $c['stufe'], 'klasse' => $c['klasse'],
            'lebensziel' => $c['leben'] !== '' ? ($kat[$c['leben']][0] ?? $c['leben']) . ' (' . $c['leben_pz'] . ' %)' : 'keins',
            'wochenziel' => $c['woche'] !== '' ? ($kat[$c['woche']][0] ?? $c['woche']) : 'keins']
            + ($c['abgelehnt'] ? ['ging_nicht' => array_slice($c['abgelehnt'], -2)] : [])
            + ($c['leben'] !== '' && $c['leben_stockt'] >= $ab ? ['lebensziel_stockt_seit_tagen' => $c['leben_stockt']] : []);
    }
    $text = "\n\nDEIN SPIELTAG HEUTE – deine Charaktere:\n" . wp_json_encode($cs, JSON_UNESCAPED_UNICODE)
        . "\nZIELKATALOG für Wochenziele (ID Name): " . implode('; ', $liste);
    $json = ',"heute":{"charakter":"Name eines deiner Charaktere","vorhaben":"' . implode('|', SW_SPH_VORHABEN) . '","dauer":"kurz|normal|lang|pause","grund":"1 kurzer Satz, warum"},'
        . '"wochenziel":{"charakter":"Name (nur einer ohne Wochenziel) oder leer","ziel":"ID aus dem Zielkatalog","angabe":"","grund":"1 kurzer Satz"}';
    $regel = "\nZum Spieltag: Entscheide wie ein Mensch, welchen Charakter du heute spielst (nach Frust lieber kurz oder pause, Twinker wechseln gern) und was du damit vorhast."
        . ' Ein Wochenziel nur für einen Charakter ohne Wochenziel, passend zu Stufe und Lebensziel; was unter ging_nicht steht, nicht noch einmal.';
    if ($stockt) {   // SW-472
        $json .= ',"lebensziel_wechsel":{"charakter":"Name (nur einer mit lebensziel_stockt_seit_tagen) oder leer","ziel":"ID aus dem Zielkatalog","satz":"1 Satz in der Ich-Form, warum du es aufgibst und was du jetzt willst"}';
        $regel .= ' Ein Lebensziel, das seit Wochen nicht vorangeht (lebensziel_stockt_seit_tagen), darfst du aufgeben und gegen ein anderes aus dem Katalog tauschen – nur, wenn es zu dir und zur Stufe passt; sonst lass lebensziel_wechsel leer.';
    }
    return ['text' => $text . $regel, 'json' => $json, 'chars' => $chars, 'db' => $db, 'stockt' => $stockt];
}

/** SW-472: neues Lebensziel als Vorschlag des Hüters (der Spielleiter prüft und löst das alte ab). */
function sw_sph_lebensziel($db, int $guid, array $ch, string $ziel, string $grund): string {
    if ($ziel === $ch['leben']) return 'dasselbe';
    $kat = sw_sph_katalog($db);
    if (!isset($kat[$ziel])) return 'unbekannt';
    if ($kat[$ziel][3] === 0 || $kat[$ziel][3] > max(1, (int) $ch['stufe']) + 10) return 'passt nicht zu Stufe oder Zeitalter';
    $n = sw_lm_db_names();
    $offen = sw_lm_rows($db, "SELECT COUNT(*) n FROM {$n['char']}.sw_bot_ziel WHERE guid = $guid AND ebene = 'leben' AND stand = 'vorschlag'");
    if ((int) ($offen[0]['n'] ?? 0) > 0) return 'schon vorgeschlagen';
    $ok = @mysqli_query($db, "INSERT INTO {$n['char']}.sw_bot_ziel (guid, ebene, katalog, param, stand, quelle, grund, seit) VALUES ($guid, 'leben', '"
        . mysqli_real_escape_string($db, $ziel) . "', '', 'vorschlag', 'hueter', '" . mysqli_real_escape_string($db, mb_substr($grund, 0, 250)) . "', UNIX_TIMESTAMP())");
    return $ok ? 'vorgeschlagen' : 'Fehler';
}

/** Antwort der Besinnung (heute, wochenziel) übernehmen. Gibt Kurzbericht zurück. */
function sw_sph_verarbeiten(array $sp, array $pl, array $j): string {
    if (!$pl) return '';
    $chars = $pl['chars'];
    $db = $pl['db'];
    $zuGuid = [];
    foreach ($chars as $g => $c) $zuGuid[mb_strtolower($c['name'])] = $g;
    $h = (array) ($j['heute'] ?? []);
    $guid = (int) ($zuGuid[mb_strtolower(trim((string) ($h['charakter'] ?? '')))] ?? 0);
    $dauer = in_array($h['dauer'] ?? '', SW_SPH_DAUER, true) ? $h['dauer'] : 'normal';
    $vorhaben = in_array($h['vorhaben'] ?? '', SW_SPH_VORHABEN, true) ? $h['vorhaben'] : '';
    $bericht = [];
    if ($dauer === 'pause' || ($guid && $vorhaben !== '')) {
        if (!$guid) $guid = sw_sph_regel_char($sp, $chars);
        if ($vorhaben === '') $vorhaben = sw_sph_regel_vorhaben($chars[$guid], sw_sph_hoechst(sw_sph_zeitalter()));
        sw_sph_schreiben((int) $sp['id'], $guid, $vorhaben, $dauer, trim((string) ($h['grund'] ?? '')), 'ki');
        $bericht[] = $dauer === 'pause' ? 'heute Pause' : 'heute ' . $chars[$guid]['name'] . " ($vorhaben, $dauer)";
    }
    $w = (array) ($j['wochenziel'] ?? []);
    $wg = (int) ($zuGuid[mb_strtolower(trim((string) ($w['charakter'] ?? '')))] ?? 0);
    $ziel = strtoupper(trim((string) ($w['ziel'] ?? '')));
    if ($wg && preg_match('/^[A-G]\d$/', $ziel)) {
        $r = sw_sph_wochenziel($db, $wg, $chars[$wg], $ziel, (string) ($w['angabe'] ?? ''), trim((string) ($w['grund'] ?? '')));
        $bericht[] = "Wochenziel $ziel: $r";
    } else $ziel = '';
    // SW-472: Lebensziel wechseln (nur ein angebotener Charakter mit stockendem Ziel)
    $lw = (array) ($j['lebensziel_wechsel'] ?? []);
    $lg = (int) ($zuGuid[mb_strtolower(trim((string) ($lw['charakter'] ?? '')))] ?? 0);
    $lz = strtoupper(trim((string) ($lw['ziel'] ?? '')));
    if ($lg && in_array($lg, $pl['stockt'] ?? [], true) && preg_match('/^[A-G]\d$/', $lz)) {
        $satz = trim(preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '', (string) ($lw['satz'] ?? '')));
        $r = sw_sph_lebensziel($db, $lg, $chars[$lg], $lz, $satz);
        $bericht[] = 'Lebensziel ' . $chars[$lg]['leben'] . " → $lz: $r";
        if ($r === 'vorgeschlagen' && mb_strlen($satz) >= 10) {
            sw_sp_merke((int) $sp['id'], 'ziel', mb_substr($satz, 0, 300), ['wichtig' => 7, 'stichworte' => $chars[$lg]['name'] . ' Lebensziel',
                'kanal' => 'besinnung', 'guid' => $lg]);
        }
    }
    // Vorlage für dieselbe Lage merken (Charakter des Tages zählt)
    if ($guid && $vorhaben !== '' && $dauer !== 'pause') {
        $key = sw_sph_schluessel($sp, $chars[$guid], sw_sph_zeitalter());
        $plan = ['vorhaben' => $vorhaben, 'dauer' => $dauer] + ($ziel !== '' && $wg === $guid ? ['ziel' => $ziel, 'angabe' => (string) ($w['angabe'] ?? '')] : []);
        sw_sp_exec('INSERT INTO plan_vorlage (schluessel, plan, einsaetze, seit) VALUES (' . sw_sp_q($key) . ', ' . sw_sp_q(wp_json_encode($plan, JSON_UNESCAPED_UNICODE)) . ', 0, NOW())
            ON DUPLICATE KEY UPDATE plan = IF(einsaetze >= ' . SW_SPH_VORLAGE_MAX . ' OR seit < NOW() - INTERVAL ' . SW_SPH_VORLAGE_TAGE . ' DAY, VALUES(plan), plan),
            einsaetze = IF(einsaetze >= ' . SW_SPH_VORLAGE_MAX . ' OR seit < NOW() - INTERVAL ' . SW_SPH_VORLAGE_TAGE . ' DAY, 0, einsaetze),
            seit = IF(einsaetze = 0, NOW(), seit)');
    }
    return $bericht ? implode(', ', $bericht) : '';
}

/** Ohne KI planen (Vorlage, sonst Regel). Gibt Kurzbericht zurück. */
function sw_sph_planen(array $sp, bool $trocken = false): string {
    $db = function_exists('sw_lm_connect') ? sw_lm_connect() : false;
    $chars = $db ? sw_sph_charaktere($db, (int) $sp['konto']) : [];
    if (!$chars) return 'keine Charaktere';
    $ea = sw_sph_zeitalter();
    $guid = sw_sph_regel_char($sp, $chars);
    $key = sw_sph_schluessel($sp, $chars[$guid], $ea);
    $v = sw_sph_vorlage($key);
    $quelle = $v ? 'vorlage' : 'regel';
    $vorhaben = $v['vorhaben'] ?? sw_sph_regel_vorhaben($chars[$guid], sw_sph_hoechst($ea));
    $dauer = in_array($v['dauer'] ?? '', ['kurz', 'normal', 'lang'], true) ? $v['dauer'] : 'normal';
    $r = $chars[$guid]['name'] . " ($vorhaben, $dauer, $quelle)";
    if ($trocken) return 'würde planen: ' . $r;
    sw_sph_schreiben((int) $sp['id'], $guid, $vorhaben, $dauer, '', $quelle);
    if ($v) {
        sw_sp_exec('UPDATE plan_vorlage SET einsaetze = einsaetze + 1 WHERE schluessel = ' . sw_sp_q($key));
        if (!empty($v['ziel'])) $r .= ', Wochenziel ' . $v['ziel'] . ': ' . sw_sph_wochenziel($db, $guid, $chars[$guid], (string) $v['ziel'], (string) ($v['angabe'] ?? ''), 'wie so oft');
    }
    return $r;
}

/** Abgelehnte Vorschläge des Hüters werden seine Erinnerung (einmal je Ablehnung). */
function sw_sph_abgelehnt_merken(): int {
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return 0;
    $n = sw_lm_db_names();
    $seit = (int) get_option('sw_sph_abgelehnt_bis', time() - 86400);
    $bis = time();
    $rows = sw_lm_rows($db, "SELECT z.guid, z.ebene, z.katalog, z.grund, z.ende, c.account, c.name FROM {$n['char']}.sw_bot_ziel z
        JOIN {$n['char']}.characters c ON c.guid = z.guid WHERE z.quelle = 'hueter' AND z.stand = 'abgelehnt' AND z.ende > $seit AND z.ende <= $bis LIMIT 500");
    $kat = $rows ? sw_sph_katalog($db) : [];
    $k = 0;
    foreach ($rows as $r) {
        $sid = (int) (sw_sp_rows('SELECT id FROM spieler WHERE konto = ' . (int) $r['account'] . ' AND test = 0')[0]['id'] ?? 0);
        if (!$sid) continue;
        $ziel = $kat[$r['katalog']][0] ?? $r['katalog'];
        $wann = $r['ebene'] === 'leben' ? 'künftig' : 'diese Woche';   // SW-472: auch abgelehnte Lebensziel-Wechsel
        sw_sp_merke($sid, 'ziel', "Mit {$r['name']} wollte ich $wann „{$ziel}“ angehen, aber das ging nicht: {$r['grund']}.", [
            'wichtig' => 4, 'stichworte' => $r['name'] . ' ' . $ziel, 'kanal' => 'spiel', 'guid' => (int) $r['guid']]);
        $k++;
    }
    update_option('sw_sph_abgelehnt_bis', $bis, false);
    return $k;
}

/** Stündlich: Spieler ohne gültigen Plan planen ohne KI; Ablehnungen merken. */
function sw_sph_takt(): void {
    if (get_option('sw_sph_an', 'an') !== 'an' || !sw_sp_db()) return;
    sw_sph_install();
    sw_sph_abgelehnt_merken();
    // Vor der Besinnung des Tages (ab SW_SPB_STUNDE) nicht vorgreifen – bis 2 h danach plant die Besinnung
    $h = (int) wp_date('G');
    $start = defined('SW_SPB_STUNDE') ? SW_SPB_STUNDE : 4;
    if ($h >= $start && $h < $start + 2) return;
    foreach (sw_sp_rows('SELECT s.* FROM spieler s WHERE s.test = 0 AND s.aktiv = 1 AND s.konto IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM heute h WHERE h.spieler = s.id AND h.bis > UNIX_TIMESTAMP()) ORDER BY s.id LIMIT 400') as $sp)
        sw_sph_planen($sp);
    sw_sp_exec('DELETE FROM heute WHERE bis < UNIX_TIMESTAMP() - 14 * 86400');
}
add_action('init', function () {
    if (!wp_next_scheduled('sw_sph_takt')) wp_schedule_event(time() + 600, 'hourly', 'sw_sph_takt');
});
add_action('sw_sph_takt', 'sw_sph_takt');

/** Gilt heute für diesen Charakter ein Plan seines Hüters? (Website) → [vorhaben, satz, dauer] oder []. */
function sw_sph_heute_von(int $guid): array {
    if ($guid <= 0 || !sw_sp_db()) return [];
    static $da = null;
    if ($da === null) $da = (bool) sw_sp_rows("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'heute'");
    if (!$da) return [];
    $r = sw_sp_rows("SELECT vorhaben, dauer FROM heute WHERE guid = $guid AND von <= UNIX_TIMESTAMP() AND bis > UNIX_TIMESTAMP() ORDER BY von DESC LIMIT 1")[0] ?? null;
    if (!$r || !isset(SW_SPH_SATZ[$r['vorhaben']])) return [];
    return ['vorhaben' => $r['vorhaben'], 'satz' => SW_SPH_SATZ[$r['vorhaben']], 'dauer' => (string) $r['dauer']];
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-spieler heute', function ($args, $assoc) {
        sw_sph_install();
        $trocken = !empty($assoc['trocken']);
        if (!empty($args[0])) {
            $sp = sw_spb_finde((string) $args[0])[0] ?? null;
            if (!$sp) WP_CLI::error('Spieler nicht gefunden.');
            if (!empty($assoc['planen'])) WP_CLI::log(sw_sph_planen($sp, $trocken));
            foreach (sw_sp_rows('SELECT FROM_UNIXTIME(von) von, FROM_UNIXTIME(bis) bis, guid, vorhaben, dauer, quelle, grund FROM heute WHERE spieler = '
                    . (int) $sp['id'] . ' ORDER BY von DESC LIMIT 5') as $r)
                WP_CLI::log(implode(' | ', $r));
            return;
        }
        if (!empty($assoc['planen'])) {
            $n = 0;
            foreach (sw_sp_rows('SELECT s.* FROM spieler s WHERE s.test = 0 AND s.aktiv = 1 AND s.konto IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM heute h WHERE h.spieler = s.id AND h.bis > UNIX_TIMESTAMP()) ORDER BY s.id') as $sp) {
                $r = sw_sph_planen($sp, $trocken);
                if ($n++ < 10) WP_CLI::log($sp['nick'] . ': ' . $r);
            }
            WP_CLI::success("$n Spieler geplant" . ($trocken ? ' (trocken)' : '') . '.');
        }
        foreach (sw_sp_rows('SELECT quelle, vorhaben, dauer, COUNT(*) n FROM heute WHERE bis > UNIX_TIMESTAMP() AND von <= UNIX_TIMESTAMP()
                GROUP BY quelle, vorhaben, dauer ORDER BY n DESC') as $r)
            WP_CLI::log(sprintf('%-8s %-9s %-7s %d', $r['quelle'], $r['vorhaben'], $r['dauer'], $r['n']));
        $v = sw_sp_rows('SELECT COUNT(*) n, COALESCE(SUM(einsaetze), 0) e FROM plan_vorlage')[0] ?? [];
        WP_CLI::log('Vorlagen: ' . (int) ($v['n'] ?? 0) . ', Einsätze: ' . (int) ($v['e'] ?? 0));
    });
}
