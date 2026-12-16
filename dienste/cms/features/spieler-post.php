<?php
/*
 * Spieler hinter den Bots – der Bus (SW-80): Beziehungen zwischen den Spielern und Flüsterpost.
 *
 * Beziehungen (Tabelle beziehung, je Spielerpaar a < b): aus den Bindungen der Charaktere (mod_pbc_bot_bonds: gemeinsame
 *   Gruppen, Instanzen, Gasthäuser, Rivalen, Kills), gleicher Gilde und Taverne-Antworten, über ALLE Charaktere beider Konten.
 *   Dazu das Startnetz: wer weniger als zwei Bekannte hat, bekommt 2–5 schwache (gleiche Fraktion, am liebsten gleiche Gilde
 *   und ähnlicher Spielertyp), damit die Flüsterpost nicht bei null beginnt. Neu berechnet einmal am Tag (sw_spp_beziehungen).
 *   staerke −10…+10 → art: gilde, freund (≥ 6), oft_zusammen (≥ 3), bekannt, rivale, abneigung (≤ −4).
 *
 * Flüsterpost kopiert KEINE Erinnerung (Konzept 2a): Wichtige frische Erinnerungen eines Spielers (Erlebnis, Gerücht, Wissen,
 *   nie etwas über echte Spieler) wandern mit Verzögerung zu Freunden, Gilde und Bekannten (post, „wartet“). Bei der Zustellung
 *   schreibt ein Aufruf je Empfänger daraus eine EIGENE, abgeschwächte Erinnerung des Empfängers („hat mir A erzählt …“), manchmal
 *   verzerrt (übertrieben, Zahl oder Ort verwechselt, ungenauer). ursprung/kette in gedaechtnis verfolgen die Neuigkeit, bis
 *   SW_SPP_KETTE Stationen. Grenzen: je Absender SW_SPP_RAUS, je Empfänger SW_SPP_REIN am Tag in einem Aufruf je SW_SPP_RUHE_H
 *   Stunden (~480 Token; höchstens ~85 000 Token am Tag bei 170 Spielern).
 *   Über echte Spieler geht nur die abgeschwächte OOC-Vorliebe (SW-84) an Freunde und Gilde, nie ein Gesprächsinhalt.
 *
 * Verzögerung: Freund/Gilde 4–30 h („einen Tag später ungefähr“), oft zusammen 8–36 h, Bekannte 24–60 h und seltener.
 *   Fremde erfahren es nur aus der Taverne (die liest die Besinnung).
 *
 * WP-CLI:  wp sw-spieler beziehungen [<spieler>] [--neu]
 *          wp sw-spieler post lauf [--sofort] [--trocken] [--nur=<id>]   streuen + zustellen (--sofort: Verzögerung ignorieren)
 *          wp sw-spieler post saat <spieler> "<text>" [--wichtig=<n>] [--stichworte=<s>]   Test-Neuigkeit anlegen
 *          wp sw-spieler post verfolgen <erinnerung-id>        wie eine Neuigkeit gewandert ist
 */
defined('ABSPATH') || exit;

const SW_SPP_KETTE = 3;      // höchstens so viele Stationen nach dem Ursprung
const SW_SPP_RAUS = 4;       // neue Flüsterpost je Absender und Tag
const SW_SPP_REIN = 3;       // Zustellungen je Empfänger und Tag, in EINEM Aufruf gebündelt
const SW_SPP_RUHE_H = 20;    // je Empfänger höchstens ein Aufruf in so vielen Stunden (~480 Token je Aufruf)
const SW_SPP_EMPF = 3;       // Empfänger je Neuigkeit und Station
const SW_SPP_ALTER_H = 72;   // nur frische Erinnerungen wandern

function sw_spp_install(): void {
    sw_sp_exec("CREATE TABLE IF NOT EXISTS beziehung (
        a INT UNSIGNED NOT NULL, b INT UNSIGNED NOT NULL COMMENT 'Spieler-IDs, a < b',
        staerke DECIMAL(4,1) NOT NULL DEFAULT 0 COMMENT '-10 kann den nicht leiden … +10 enge Freunde',
        art VARCHAR(16) NOT NULL DEFAULT 'bekannt' COMMENT 'gilde, freund, oft_zusammen, bekannt, rivale, abneigung',
        gilde TINYINT UNSIGNED NOT NULL DEFAULT 0, zusammen FLOAT NOT NULL DEFAULT 0 COMMENT 'Summe der Bindungen (pbc)',
        rival FLOAT NOT NULL DEFAULT 0, kills SMALLINT UNSIGNED NOT NULL DEFAULT 0, taverne SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        start TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 = Startnetz',
        grund VARCHAR(160) NOT NULL DEFAULT '', seit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        geaendert TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (a, b), KEY idx_b (b)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Beziehungen zwischen den Spielern (SW-80)'");
    sw_sp_exec("CREATE TABLE IF NOT EXISTS post (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ursprung BIGINT UNSIGNED NOT NULL COMMENT 'Erinnerung, mit der die Neuigkeit begann',
        quelle BIGINT UNSIGNED NOT NULL COMMENT 'Erinnerung des Absenders',
        von INT UNSIGNED NOT NULL, zu INT UNSIGNED NOT NULL, weg VARCHAR(16) NOT NULL DEFAULT 'bekannt',
        kette TINYINT UNSIGNED NOT NULL DEFAULT 1, verzerren VARCHAR(16) NOT NULL DEFAULT '',
        faellig DATETIME NOT NULL, versuche TINYINT UNSIGNED NOT NULL DEFAULT 0,
        status ENUM('wartet','zugestellt','verworfen') NOT NULL DEFAULT 'wartet', ergebnis BIGINT UNSIGNED NULL,
        grund VARCHAR(120) NOT NULL DEFAULT '', erstellt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, zugestellt DATETIME NULL,
        UNIQUE KEY uq_zu_ursprung (zu, ursprung), KEY idx_status_faellig (status, faellig), KEY idx_von (von, erstellt)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Flüsterpost zwischen den Spielern (SW-80)'");
    foreach (['ursprung' => "BIGINT UNSIGNED NULL COMMENT 'Flüsterpost: Erinnerung, mit der die Neuigkeit begann (SW-80)'",
              'kette' => "TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Flüsterpost: Stationen seit dem Ursprung'",
              'gestreut' => "DATETIME NULL COMMENT 'Flüsterpost: schon weitererzählt'"] as $sp => $def) {
        if (!sw_sp_rows("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'gedaechtnis' AND column_name = '$sp'")) {
            sw_sp_exec("ALTER TABLE gedaechtnis ADD COLUMN $sp $def");
        }
    }
    // SW-471: was jeder vom anderen hält (1 Satz, erneuert in der Besinnung) – statt Gesprächsverläufe mitzuschicken
    foreach (['eindruck_a' => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT 'was a von b hält (SW-471)'",
              'eindruck_b' => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT 'was b von a hält (SW-471)'"] as $sp => $def) {
        if (!sw_sp_rows("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'beziehung' AND column_name = '$sp'")) {
            sw_sp_exec("ALTER TABLE beziehung ADD COLUMN $sp $def");
        }
    }
}

// ---------------------------------------------------------------- Beziehungen

/** Art aus Stärke und Herkunft. */
function sw_spp_art(float $s, int $gilde, float $rival): string {
    if ($s <= -4) return 'abneigung';
    if ($rival > 0 && $s < 2) return 'rivale';
    if ($gilde && $s >= 0) return 'gilde';
    if ($s >= 6) return 'freund';
    if ($s >= 3) return 'oft_zusammen';
    return 'bekannt';
}

/**
 * Beziehungen neu berechnen (täglich): Bindungen der Charaktere über beide Konten summiert, gleiche Gilde, Taverne-Antworten
 * zwischen den Bots; Startnetz für Spieler mit weniger als zwei Bekannten. Gibt Zahlen zurück.
 */
function sw_spp_beziehungen(bool $trocken = false): array {
    sw_spp_install();
    $paare = [];
    $add = function (int $x, int $y, string $k, float $v) use (&$paare) {
        if ($x === $y || !$x || !$y) return;
        [$a, $b] = $x < $y ? [$x, $y] : [$y, $x];
        $paare["$a-$b"][$k] = ($paare["$a-$b"][$k] ?? 0) + $v;
    };
    // Bindungen der Charaktere (pbc 0009): je Kontopaar summiert
    foreach (sw_sp_rows("SELECT sa.id x, sb.id y, SUM(b.score) sc, SUM(b.rival) rv, SUM(b.kills_ab + b.kills_ba) k,
            MAX(b.kind = 2) fr, MAX(b.kind = 3) ri
        FROM acore_characters.mod_pbc_bot_bonds b
        JOIN acore_characters.characters ca ON ca.guid = b.bot_a JOIN acore_characters.characters cb ON cb.guid = b.bot_b
        JOIN spieler sa ON sa.konto = ca.account AND sa.aktiv = 1 JOIN spieler sb ON sb.konto = cb.account AND sb.aktiv = 1
        WHERE ca.account <> cb.account GROUP BY sa.id, sb.id") as $r) {
        $add((int) $r['x'], (int) $r['y'], 'zusammen', (float) $r['sc']);
        $add((int) $r['x'], (int) $r['y'], 'rival', (float) $r['rv'] + ($r['ri'] ? 4 : 0));
        $add((int) $r['x'], (int) $r['y'], 'kills', (float) $r['k']);
        if ($r['fr']) $add((int) $r['x'], (int) $r['y'], 'zusammen', 20);
    }
    // gleiche Gilde (irgendein Charakter beider Konten)
    foreach (sw_sp_rows("SELECT DISTINCT LEAST(sa.id, sb.id) x, GREATEST(sa.id, sb.id) y FROM acore_characters.guild_member g1
        JOIN acore_characters.guild_member g2 ON g2.guildid = g1.guildid AND g2.guid > g1.guid
        JOIN acore_characters.characters ca ON ca.guid = g1.guid JOIN acore_characters.characters cb ON cb.guid = g2.guid
        JOIN spieler sa ON sa.konto = ca.account AND sa.aktiv = 1 JOIN spieler sb ON sb.konto = cb.account AND sb.aktiv = 1
        WHERE sa.id <> sb.id") as $r) {
        $paare[$r['x'] . '-' . $r['y']]['gilde'] = 1;
    }
    // Taverne: ein Bot antwortet auf den Beitrag eines anderen Bots (Kommentar mit Eltern-Kommentar)
    global $wpdb;
    $tav = $wpdb->get_results("SELECT m1.meta_value g1, m2.meta_value g2, COUNT(*) n FROM {$wpdb->comments} c
        JOIN {$wpdb->commentmeta} m1 ON m1.comment_id = c.comment_ID AND m1.meta_key = 'sw_tav_bot_guid'
        JOIN {$wpdb->commentmeta} m2 ON m2.comment_id = c.comment_parent AND m2.meta_key = 'sw_tav_bot_guid'
        WHERE c.comment_parent > 0 GROUP BY m1.meta_value, m2.meta_value", ARRAY_A) ?: [];
    if ($tav) {
        $guids = implode(',', array_unique(array_map('intval', array_merge(array_column($tav, 'g1'), array_column($tav, 'g2'))))) ?: '0';
        $zu = [];
        foreach (sw_sp_rows("SELECT c.guid g, s.id s FROM acore_characters.characters c JOIN spieler s ON s.konto = c.account WHERE c.guid IN ($guids)") as $r) $zu[(int) $r['g']] = (int) $r['s'];
        foreach ($tav as $t) if (isset($zu[(int) $t['g1']], $zu[(int) $t['g2']])) $add($zu[(int) $t['g1']], $zu[(int) $t['g2']], 'taverne', (float) $t['n']);
    }
    // Startnetz behalten (einmal gewürfelt, schwach)
    $start = [];
    foreach (sw_sp_rows('SELECT a, b FROM beziehung WHERE start = 1') as $r) $start[$r['a'] . '-' . $r['b']] = 1;
    foreach ($start as $k => $_) $paare[$k]['start'] = 1;

    $zeilen = [];
    foreach ($paare as $k => $p) {
        [$a, $b] = array_map('intval', explode('-', $k));
        $z = (float) ($p['zusammen'] ?? 0); $rv = (float) ($p['rival'] ?? 0); $ki = (int) ($p['kills'] ?? 0);
        $g = (int) ($p['gilde'] ?? 0); $t = (int) ($p['taverne'] ?? 0); $st = (int) ($p['start'] ?? 0);
        $s = 9 * (1 - exp(-$z / 40)) - min(8, 0.6 * $rv + 0.4 * $ki) + ($g ? 3 : 0) + min(2, 0.5 * $t) + ($st ? 1 : 0);
        $s = round(max(-10, min(10, $s)), 1);
        if (abs($s) < 0.5 && !$g && !$st) continue;   // zu schwach, um etwas zu erzählen
        $grund = implode(', ', array_filter([$g ? 'gleiche Gilde' : '', $z >= 1 ? 'zusammen unterwegs (' . round($z) . ')' : '', $rv > 0 ? 'Rivalen' : '',
            $ki ? "$ki Kills" : '', $t ? "$t× Taverne" : '', $st ? 'Startnetz' : '']));
        $zeilen[] = [$a, $b, $s, sw_spp_art($s, $g, $rv), $g, $z, $rv, $ki, $t, $st, mb_substr($grund, 0, 160)];
    }
    $n = ['paare' => count($zeilen), 'startnetz_neu' => 0];
    if ($trocken) return $n;
    sw_sp_exec('UPDATE beziehung SET gilde = 0');   // Gilden können sich geändert haben; Zeilen ohne Grund bleiben schwach stehen
    foreach (array_chunk($zeilen, 300) as $teil) {
        sw_sp_exec('INSERT INTO beziehung (a, b, staerke, art, gilde, zusammen, rival, kills, taverne, start, grund) VALUES '
            . implode(',', array_map(fn($z) => '(' . $z[0] . ',' . $z[1] . ',' . $z[2] . ',' . sw_sp_q($z[3]) . ',' . $z[4] . ',' . $z[5] . ',' . $z[6] . ',' . $z[7] . ',' . $z[8] . ',' . $z[9] . ',' . sw_sp_q($z[10]) . ')', $teil))
            . ' ON DUPLICATE KEY UPDATE staerke = VALUES(staerke), art = VALUES(art), gilde = VALUES(gilde), zusammen = VALUES(zusammen),
                rival = VALUES(rival), kills = VALUES(kills), taverne = VALUES(taverne), grund = VALUES(grund)');
    }
    $n['startnetz_neu'] = sw_spp_startnetz();
    return $n;
}

/** Fraktion des Mains je Spieler (1 Allianz, 2 Horde) und Gilden je Spieler. */
function sw_spp_profil(): array {
    $p = [];
    foreach (sw_sp_rows("SELECT s.id, s.typ, s.nick,
            (SELECT c.race FROM acore_characters.characters c WHERE c.account = s.konto AND c.deleteDate IS NULL ORDER BY c.totaltime DESC, c.level DESC LIMIT 1) race,
            (SELECT GROUP_CONCAT(DISTINCT g.guildid) FROM acore_characters.guild_member g JOIN acore_characters.characters c ON c.guid = g.guid WHERE c.account = s.konto) gilden
        FROM spieler s WHERE s.aktiv = 1 AND s.test = 0 AND s.konto IS NOT NULL") as $r) {
        if ($r['race'] === null) continue;
        $p[(int) $r['id']] = ['typ' => (int) $r['typ'], 'nick' => $r['nick'], 'fraktion' => in_array((int) $r['race'], [1, 3, 4, 7, 11], true) ? 1 : 2,
            'gilden' => array_filter(explode(',', (string) $r['gilden']))];
    }
    return $p;
}

/** Startnetz (entschieden 27.11.): wer weniger als zwei Bekannte hat, bekommt 2–5 schwache – gleiche Fraktion, gern Gilde/Typ. */
function sw_spp_startnetz(): int {
    $prof = sw_spp_profil();
    if (count($prof) < 3) return 0;
    $zahl = array_fill_keys(array_keys($prof), 0);
    foreach (sw_sp_rows('SELECT a, b FROM beziehung WHERE staerke > 0') as $r) {
        if (isset($zahl[(int) $r['a']])) $zahl[(int) $r['a']]++;
        if (isset($zahl[(int) $r['b']])) $zahl[(int) $r['b']]++;
    }
    $neu = 0;
    foreach ($prof as $id => $p) {
        if ($zahl[$id] >= 2) continue;
        mt_srand(crc32('startnetz' . $p['nick']));   // gleich bei jedem Lauf: kein Würfeln jeden Tag neu
        $ziel = mt_rand(2, 5) - $zahl[$id];
        $kand = [];
        foreach ($prof as $o => $q) {
            if ($o === $id || $q['fraktion'] !== $p['fraktion']) continue;
            $w = 1 + (array_intersect($p['gilden'], $q['gilden']) ? 4 : 0) + ($q['typ'] === $p['typ'] ? 1.5 : 0) + mt_rand(0, 100) / 100;
            $kand[$o] = $w;
        }
        arsort($kand);
        foreach (array_slice(array_keys($kand), 0, max(0, $ziel)) as $o) {
            [$a, $b] = $id < $o ? [$id, $o] : [$o, $id];
            if (sw_sp_exec("INSERT IGNORE INTO beziehung (a, b, staerke, art, start, grund) VALUES ($a, $b, 1, 'bekannt', 1, 'Startnetz')")
                && (int) (sw_sp_rows('SELECT ROW_COUNT() n')[0]['n'] ?? 0) > 0) {
                $neu++; $zahl[$id]++; $zahl[$o]++;
            }
        }
    }
    mt_srand();
    return $neu;
}

/** Wem ein Spieler etwas erzählt: Beziehungen mit Stärke > 0 (keine Rivalen, keine Abneigung), stärkste zuerst. */
function sw_spp_nachbarn(int $sid): array {
    return sw_sp_rows("SELECT IF(a = $sid, b, a) o, staerke, art FROM beziehung WHERE (a = $sid OR b = $sid) AND staerke > 0
        AND art NOT IN ('rivale', 'abneigung') ORDER BY staerke DESC LIMIT 12");
}

// ---------------------------------------------------------------- Flüsterpost

/** Namen der Charaktere echter Spieler (Konten ohne eigenen Spieler, keine Bot-Konten) – solche Erinnerungen wandern nie. */
function sw_spp_echte_namen(): array {
    static $n = null;
    if ($n !== null) return $n;
    $n = array_map(fn($r) => mb_strtolower($r['name']), sw_sp_rows("SELECT c.name FROM acore_characters.characters c
        JOIN acore_auth.account a ON a.id = c.account WHERE " . sw_echt_sql() . "
        AND NOT EXISTS (SELECT 1 FROM spieler s WHERE s.konto = c.account)"));
    return $n;
}

function sw_spp_ueber_echte(string $text): bool {
    $t = mb_strtolower($text);
    foreach (sw_spp_echte_namen() as $name) if ($name !== '' && preg_match('/\b' . preg_quote($name, '/') . '\b/u', $t)) return true;
    return false;
}

/**
 * Streuen: frische, wichtige Erinnerungen werden als Flüsterpost an Freunde/Gilde/Bekannte geplant. $sofort: fällig jetzt.
 * Gibt die Zahl neuer Post zurück.
 */
function sw_spp_streuen(bool $sofort = false, bool $trocken = false, int $nur = 0): int {
    $kand = sw_sp_rows("SELECT g.id, g.spieler, g.text, g.wichtig, g.kette, COALESCE(g.ursprung, g.id) ursprung, g.von, g.kanal
        FROM gedaechtnis g JOIN spieler s ON s.id = g.spieler AND s.aktiv = 1 AND s.test = 0
        WHERE g.gestreut IS NULL AND g.verdichtet_in IS NULL AND g.seit > NOW() - INTERVAL " . SW_SPP_ALTER_H . " HOUR
          AND g.art IN ('erlebnis', 'geruecht', 'wissen') AND g.von NOT LIKE 'konto:%' AND g.kanal NOT IN ('gespraech', 'leben')
          AND g.kette < " . SW_SPP_KETTE . " AND g.wichtig >= IF(g.kette = 0, 6, 5)" . ($nur ? " AND (g.id = $nur OR g.ursprung = $nur)" : '') . "
        ORDER BY g.wichtig DESC, g.seit DESC LIMIT 200");
    $raus = [];
    foreach (sw_sp_rows('SELECT von, COUNT(*) n FROM post WHERE erstellt > NOW() - INTERVAL 1 DAY GROUP BY von') as $r) $raus[(int) $r['von']] = (int) $r['n'];
    $neu = 0;
    foreach ($kand as $e) {
        $sid = (int) $e['spieler'];
        if (!$trocken) sw_sp_exec('UPDATE gedaechtnis SET gestreut = NOW() WHERE id = ' . (int) $e['id']);
        if (sw_spp_ueber_echte($e['text'])) continue;   // über echte Spieler wird nichts erzählt (nur die Vorliebe, siehe zustellen)
        if (($raus[$sid] ?? 0) >= SW_SPP_RAUS) continue;
        $kette = (int) $e['kette'] + 1;
        $wer = 0;
        foreach (sw_spp_nachbarn($sid) as $nb) {
            if ($wer >= SW_SPP_EMPF || ($raus[$sid] ?? 0) >= SW_SPP_RAUS) break;
            $o = (int) $nb['o']; $st = (float) $nb['staerke']; $art = $nb['art'];
            // schon gehört (eigener Ursprung oder schon Post dazu)?
            if (sw_sp_rows('SELECT 1 FROM gedaechtnis WHERE spieler = ' . $o . ' AND (id = ' . (int) $e['ursprung'] . ' OR ursprung = ' . (int) $e['ursprung'] . ') LIMIT 1')) continue;
            if (sw_sp_rows("SELECT 1 FROM post WHERE zu = $o AND ursprung = " . (int) $e['ursprung'])) continue;
            $p = min(1.0, (int) $e['wichtig'] / 10 * (0.35 + $st / 10)) * (0.65 ** ($kette - 1)) * ($art === 'bekannt' ? 0.5 : 1);
            if (mt_rand() / mt_getrandmax() > $p) continue;
            [$min, $max] = in_array($art, ['freund', 'gilde'], true) ? [4, 30] : ($art === 'oft_zusammen' ? [8, 36] : [24, 60]);
            $faellig = $sofort ? 0 : mt_rand($min * 60, $max * 60);
            $vz = mt_rand() / mt_getrandmax() < 0.15 + 0.15 * ($kette - 1) + ($st < 3 ? 0.15 : 0)
                ? ['uebertreiben', 'verwechseln', 'ungenau'][mt_rand(0, 2)] : '';
            $wer++; $raus[$sid] = ($raus[$sid] ?? 0) + 1; $neu++;
            if ($trocken) continue;
            sw_sp_exec('INSERT IGNORE INTO post (ursprung, quelle, von, zu, weg, kette, verzerren, faellig) VALUES (' . (int) $e['ursprung'] . ', '
                . (int) $e['id'] . ", $sid, $o, " . sw_sp_q($art) . ", $kette, " . sw_sp_q($vz) . ", NOW() + INTERVAL $faellig MINUTE)");
        }
    }
    return $neu;
}

/** Anfrage für einen Empfänger mit allen fälligen Posts. */
function sw_spp_body(array $sp, array $posts): array {
    $welt = function_exists('sw_z_aera') ? sw_z_aera() : 'Classic';
    $vz = ['uebertreiben' => 'übertreib dabei ein wenig (größer, gefährlicher, mehr)', 'verwechseln' => 'verwechsle dabei eine Kleinigkeit (eine Zahl, einen Ort oder wer genau dabei war)',
        'ungenau' => 'erinnere es nur ungefähr, Einzelheiten fehlen'];
    $liste = array_map(fn($p) => ['id' => (int) $p['id'], 'erzaehlt_von' => $p['vnick'], 'wie_ihr_euch_kennt' => ['freund' => 'Freund', 'gilde' => 'aus deiner Gilde',
        'oft_zusammen' => 'spielt oft mit dir', 'bekannt' => 'flüchtiger Bekannter'][$p['weg']] ?? 'Bekannter',
        'was_er_erzaehlt' => $p['qtext'], 'hinweis' => $vz[$p['verzerren']] ?? 'gib es sinngemäß wieder']
        + (($p['eindruck'] ?? '') !== '' ? ['was_du_von_ihm_haeltst' => $p['eindruck']] : []), $posts);
    $system = 'Du bist ' . $sp['nick'] . ', ein Spieler auf dem deutschen World-of-Warcraft-Server Silberwacht (' . $welt . '). Kurzprofil: '
        . ($sp['block_kopf'] ?: $sp['nick']) . "\n\n"
        . 'Andere Spieler haben dir im Chat etwas erzählt. Schreib für jede Neuigkeit EINE eigene Erinnerung in der Ich-Form, so wie du sie dir merken würdest: '
        . 'kurz (1 Satz), in deinen Worten, mit dem Namen dessen, der es erzählt hat (z. B. „Hat mir X erzählt: …“ oder „X meinte, …“). '
        . 'Du warst selbst nicht dabei: abgeschwächt, aus zweiter Hand. Erfinde nichts dazu außer dem, was der Hinweis erlaubt. Keine Emojis. Antworte nur mit JSON.';
    $user = "Neuigkeiten:\n" . wp_json_encode($liste, JSON_UNESCAPED_UNICODE)
        . "\n\nAntworte mit genau diesem JSON:\n" . '{"erinnerungen":[{"id":…,"text":"1 Satz, Ich-Form"}]}';
    $denken = getenv('SW_SPIELER_DENKEN') ?: ((string) get_option('sw_sp_denken', '') ?: 'low');
    $body = ['model' => sw_sp_modell(), 'temperature' => 0.8, 'max_tokens' => 600,
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
    $body['reasoning'] = $denken === 'aus' ? ['enabled' => false] : ['effort' => $denken];
    return $body;
}

/**
 * Zustellen: fällige Post je Empfänger in einem Aufruf zu eigenen Erinnerungen machen. $sofort: auch nicht Fällige.
 * Gibt [zugestellt, verworfen, aufrufe] zurück.
 */
function sw_spp_zustellen(bool $sofort = false, int $parallel = 4, int $nur = 0): array {
    $rein = [];
    $ruhe = [];
    foreach (sw_sp_rows('SELECT zu, COUNT(*) n, MAX(zugestellt) > NOW() - INTERVAL ' . SW_SPP_RUHE_H . ' HOUR r FROM post WHERE status = \'zugestellt\' AND zugestellt > NOW() - INTERVAL 1 DAY GROUP BY zu') as $r) {
        $rein[(int) $r['zu']] = (int) $r['n'];
        $ruhe[(int) $r['zu']] = (int) $r['r'];
    }
    // zu alte Post verfällt (der Empfänger war zu lange nicht ansprechbar)
    sw_sp_exec("UPDATE post SET status = 'verworfen', grund = 'zu alt' WHERE status = 'wartet' AND (faellig < NOW() - INTERVAL 3 DAY OR versuche >= 3)");
    $faellig = sw_sp_rows("SELECT p.*, q.text qtext, q.wichtig qw, q.stichworte qst, q.ort qort, sv.nick vnick,
        IFNULL(IF(p.zu < p.von, bz.eindruck_a, bz.eindruck_b), '') eindruck FROM post p
        JOIN gedaechtnis q ON q.id = p.quelle JOIN spieler sv ON sv.id = p.von
        LEFT JOIN beziehung bz ON bz.a = LEAST(p.zu, p.von) AND bz.b = GREATEST(p.zu, p.von)
        WHERE p.status = 'wartet'" . ($sofort ? '' : ' AND p.faellig <= NOW()') . ($nur ? " AND p.ursprung = $nur" : '') . ' ORDER BY p.faellig LIMIT 120');
    $je = [];
    foreach ($faellig as $p) {
        $z = (int) $p['zu'];
        if (!$nur && !empty($ruhe[$z])) continue;   // schon ein Aufruf heute: Rest kommt gebündelt beim nächsten Mal
        if (($rein[$z] ?? 0) + count($je[$z] ?? []) >= SW_SPP_REIN) continue;   // morgen weiter
        $je[$z][] = $p;
    }
    if (!$je) return [0, 0, 0];
    $sp = [];
    foreach (sw_sp_rows('SELECT id, nick, block_kopf FROM spieler WHERE id IN (' . implode(',', array_keys($je)) . ')') as $r) $sp[(int) $r['id']] = $r;
    $auftraege = [];
    foreach ($je as $z => $posts) if (isset($sp[$z])) $auftraege[] = [$z, $posts, sw_spp_body($sp[$z], $posts)];
    $ok = 0; $weg = 0; $aufrufe = 0;
    foreach (array_chunk($auftraege, max(1, $parallel)) as $teil) {
        if (function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) break;
        $antw = sw_spk_viele_roh(array_map(fn($a) => $a[2], $teil));
        foreach ($teil as $k => [$z, $posts]) {
            $aufrufe++;
            $a = $antw[$k] ?? null;
            $ids = implode(',', array_map(fn($p) => (int) $p['id'], $posts));
            if (is_wp_error($a) || !is_array($a)) { sw_sp_exec("UPDATE post SET versuche = versuche + 1 WHERE id IN ($ids)"); continue; }
            $u = $a['usage'] ?? [];
            sw_sp_kosten('fluesterpost', (string) ($a['model'] ?? ''), (int) ($u['prompt_tokens'] ?? 0), (int) ($u['completion_tokens'] ?? 0));
            $j = function_exists('sw_z_json') ? sw_z_json($a) : json_decode((string) ($a['choices'][0]['message']['content'] ?? ''), true);
            $texte = [];
            if (is_array($j)) foreach ((array) ($j['erinnerungen'] ?? []) as $e) $texte[(int) ($e['id'] ?? 0)] = trim(preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}]/u', '', (string) ($e['text'] ?? '')));
            foreach ($posts as $p) {
                $t = $texte[(int) $p['id']] ?? '';
                // eigene Worte, aus zweiter Hand: der Erzähler muss genannt sein, sonst klingt es wie selbst erlebt
                if (mb_strlen($t) < 15 || mb_stripos($t, (string) $p['vnick']) === false) {
                    sw_sp_exec('UPDATE post SET versuche = versuche + 1, grund = ' . sw_sp_q(mb_strlen($t) < 15 ? 'kein Text' : 'Erzähler fehlt') . ' WHERE id = ' . (int) $p['id']);
                    continue;
                }
                $mid = sw_sp_merke($z, 'geruecht', mb_substr($t, 0, 400), ['wichtig' => max(2, (int) $p['qw'] - 2), 'stichworte' => (string) $p['qst'],
                    'kanal' => 'fluesterpost', 'von' => (string) $p['vnick'], 'ort' => (int) $p['qort']]);
                if (!$mid) continue;
                sw_sp_exec("UPDATE gedaechtnis SET ursprung = " . (int) $p['ursprung'] . ', kette = ' . (int) $p['kette'] . " WHERE id = $mid");
                sw_sp_exec("UPDATE post SET status = 'zugestellt', zugestellt = NOW(), ergebnis = $mid, grund = '' WHERE id = " . (int) $p['id']);
                sw_spp_vorliebe((int) $p['von'], $z, (string) $p['weg']);
                $ok++;
            }
        }
    }
    $weg = (int) (sw_sp_rows("SELECT COUNT(*) n FROM post WHERE status = 'verworfen' AND erstellt > NOW() - INTERVAL 1 HOUR")[0]['n'] ?? 0);
    return [$ok, $weg, $aufrufe];
}

/**
 * SW-84 über die Flüsterpost: Freunde und Gilde erfahren abgeschwächt, wie ein echter Spieler zu OOC steht – nur die Vorliebe,
 * nie Gesprächsinhalte. Nur, wenn der Empfänger diesen echten Spieler noch nicht kennt (dann zählt sein eigenes Erleben).
 */
function sw_spp_vorliebe(int $von, int $zu, string $weg): void {
    if (!in_array($weg, ['freund', 'gilde'], true)) return;
    sw_sp_exec("INSERT IGNORE INTO echt (spieler, echt_konto, ooc_neigung, start, zusammen, nachrichten)
        SELECT $zu, e.echt_konto, GREATEST(-2, LEAST(2, ROUND(e.ooc_neigung) / 2)), GREATEST(-2, LEAST(2, ROUND(e.ooc_neigung) / 2)), 0, 0
        FROM echt e WHERE e.spieler = $von AND ABS(e.ooc_neigung) >= 2");
}

/** Ein Lauf: streuen und zustellen. */
function sw_spp_lauf(bool $sofort = false, bool $trocken = false, int $nur = 0): string {
    sw_spp_install();
    $s = sw_spp_streuen($sofort, $trocken, $nur);
    if ($trocken) return "$s würden gestreut";
    [$ok, $weg, $auf] = sw_spp_zustellen($sofort, 4, $nur);
    return "$s neu geplant, $ok zugestellt ($auf Aufrufe), $weg verworfen";
}

// Stündlicher Takt: einmal am Tag Beziehungen, dann streuen + zustellen. Schalter sw_sp_post (an/aus), Stunden wie die Besinnung
// über sw_spp_stunden "von-bis" (Staging: 4-8, ein Ollama für alles; Live: leer = rund um die Uhr).
add_action('init', function () {
    if (!wp_next_scheduled('sw_spp_takt')) wp_schedule_event(time() + 600, 'hourly', 'sw_spp_takt');
});
add_action('sw_spp_takt', 'sw_spp_takt');

function sw_spp_darf(): bool {
    global $wpdb;
    $an = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'sw_sp_post'");
    if ($an !== null && $an !== 'an') return false;
    $st = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'sw_spp_stunden'");
    if (!preg_match('/^(\d+)-(\d+)$/', $st, $m)) return true;
    $h = (int) wp_date('G');
    return $h >= (int) $m[1] && $h < (int) $m[2];
}

function sw_spp_takt(): void {
    if (!sw_spp_darf() || !sw_sp_db()) return;
    $heute = wp_date('Y-m-d');
    if (get_option('sw_spp_tag') !== $heute) {
        update_option('sw_spp_tag', $heute, false);
        sw_spp_beziehungen();
    }
    if (function_exists('sw_spb_budget_frei') && !sw_spb_budget_frei()) return;
    sw_spp_lauf();
}

// ---------------------------------------------------------------- WP-CLI
if (defined('WP_CLI') && WP_CLI) {
    /**
     * Beziehungen eines Spielers zeigen oder alle neu berechnen.
     *
     * ## OPTIONS
     *
     * [<spieler>]
     * : ID oder Nick.
     *
     * [--neu]
     * : Vorher alle Beziehungen neu berechnen (wie der tägliche Lauf).
     */
    WP_CLI::add_command('sw-spieler beziehungen', function ($args, $assoc) {
        if (!empty($assoc['neu'])) {
            $n = sw_spp_beziehungen();
            WP_CLI::log("{$n['paare']} Beziehungen, {$n['startnetz_neu']} neu im Startnetz.");
        }
        if (empty($args[0])) {
            foreach (sw_sp_rows('SELECT art, COUNT(*) n, ROUND(AVG(staerke), 1) s FROM beziehung GROUP BY art ORDER BY n DESC') as $r) WP_CLI::log(sprintf('%-13s %5d  ⌀ %+.1f', $r['art'], $r['n'], $r['s']));
            return;
        }
        $s = sw_spb_finde((string) $args[0])[0] ?? null;
        if (!$s) WP_CLI::error('Spieler nicht gefunden.');
        $sid = (int) $s['id'];
        WP_CLI::log($s['nick'] . ':');
        foreach (sw_sp_rows("SELECT IF(a = $sid, b, a) o, staerke, art, grund FROM beziehung WHERE a = $sid OR b = $sid ORDER BY staerke DESC LIMIT 30") as $r) {
            $o = sw_sp_rows('SELECT nick FROM spieler WHERE id = ' . (int) $r['o'])[0]['nick'] ?? '?';
            WP_CLI::log(sprintf('  %+5.1f %-13s %-18s %s', $r['staerke'], $r['art'], $o, $r['grund']));
        }
    });

    /**
     * Flüsterpost: lauf | saat <spieler> "<text>" | verfolgen <erinnerung-id>
     *
     * ## OPTIONS
     *
     * <was>
     * : lauf, saat oder verfolgen.
     *
     * [<a>]
     * : saat: Spieler (ID oder Nick); verfolgen: ID der Ursprungs-Erinnerung.
     *
     * [<b>]
     * : saat: Text der Neuigkeit (Ich-Form).
     *
     * [--sofort]
     * : lauf: Verzögerung ignorieren (Test).
     *
     * [--trocken]
     * : lauf: nur zählen.
     *
     * [--nur=<id>]
     * : lauf: nur diese Neuigkeit (Ursprungs-Erinnerung) weitertragen (Test).
     *
     * [--wichtig=<n>]
     * : saat: Wichtigkeit (Standard 8).
     *
     * [--stichworte=<s>]
     * : saat: Stichworte.
     */
    WP_CLI::add_command('sw-spieler post', function ($args, $assoc) {
        sw_spp_install();
        $was = $args[0] ?? '';
        if ($was === 'lauf') { WP_CLI::success(sw_spp_lauf(!empty($assoc['sofort']), !empty($assoc['trocken']), (int) ($assoc['nur'] ?? 0))); return; }
        if ($was === 'saat') {
            $s = sw_spb_finde((string) ($args[1] ?? ''))[0] ?? null;
            if (!$s || empty($args[2])) WP_CLI::error('wp sw-spieler post saat <spieler> "<text>"');
            $id = sw_sp_merke((int) $s['id'], 'erlebnis', (string) $args[2], ['wichtig' => (int) ($assoc['wichtig'] ?? 8), 'stichworte' => (string) ($assoc['stichworte'] ?? ''), 'kanal' => 'besinnung']);
            WP_CLI::success("Erinnerung $id bei {$s['nick']} angelegt.");
            return;
        }
        if ($was === 'verfolgen') {
            $u = (int) ($args[1] ?? 0);
            $o = sw_sp_rows("SELECT g.*, s.nick FROM gedaechtnis g JOIN spieler s ON s.id = g.spieler WHERE g.id = $u")[0] ?? null;
            if (!$o) WP_CLI::error('Erinnerung nicht gefunden.');
            WP_CLI::log("Ursprung #$u {$o['nick']} ({$o['seit']}): {$o['text']}");
            foreach (sw_sp_rows("SELECT g.id, g.kette, g.seit, g.von, g.text, s.nick, p.weg, p.verzerren FROM gedaechtnis g JOIN spieler s ON s.id = g.spieler
                    LEFT JOIN post p ON p.ergebnis = g.id WHERE g.ursprung = $u ORDER BY g.kette, g.seit") as $r) {
                WP_CLI::log(sprintf("%s#%d %s ← %s (%s%s, %s): %s", str_repeat('  ', (int) $r['kette']), $r['id'], $r['nick'], $r['von'], $r['weg'] ?? '?',
                    $r['verzerren'] ? ', ' . $r['verzerren'] : '', $r['seit'], $r['text']));
            }
            foreach (sw_sp_rows("SELECT p.*, sv.nick v, sz.nick z FROM post p JOIN spieler sv ON sv.id = p.von JOIN spieler sz ON sz.id = p.zu
                    WHERE p.ursprung = $u AND p.status <> 'zugestellt' ORDER BY p.faellig") as $p) {
                WP_CLI::log(sprintf('  … %s → %s (%s, Station %d) %s %s %s', $p['v'], $p['z'], $p['weg'], $p['kette'], $p['status'], $p['faellig'], $p['grund']));
            }
            return;
        }
        WP_CLI::error('lauf | saat | verfolgen');
    });
}
