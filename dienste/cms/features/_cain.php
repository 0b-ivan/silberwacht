<?php
/*
 * Silberwacht – Deckard Cain, der Hüter der Welt (Epic SW-328, Baustein SW-332).
 *
 * Eine Stimme für alle Seiten und für die Welt: Cain ist der letzte der Horadrim aus Sanktuario, von Chromie geholt, im
 * Auftrag Nozdormus Chronist der Höhlen der Zeit und Hüter der Waage der Chronik (Spiel: lua_scripts/SW_Chronik.lua).
 * Er weiß alles, was in der Welt geschieht, aber nichts von Technik. Was er sagt, geht durch den Lore-Wächter
 * (sw_cain_lore_ok): Sätze mit Wörtern aus SW_CAIN_SPERRE fallen still weg.
 *
 * - Ereignisse: sw_cain_ereignisse() – [ts, art, satz] aus dem Zeitstrahl (features/zeitstrahl.php, Feld 6 der Einträge).
 *   Ein Satz beginnt mit „{wann}“; sw_cain_satz() setzt „Heute“, „Gestern“ … oder „Am 30. November“ ein.
 * - Randnotiz: sw_cain_notiz() bzw. [sw_cain_notiz] – laufendes Kapitel, Waage, jüngstes großes Ereignis, jüngstes Tagebuch.
 * - Welt: sw_cain_welt_takt() schreibt alle 5 Minuten die geprüften Sätze als reinen Text nach acore_characters.sw_cain_ereignis;
 *   lua_scripts/SW_CainBrief.lua schickt daraus den Brief „Was geschah, während Ihr fort wart“ (SW-333).
 * - Prüfen: wp sw-cain pruefen (alle aktuellen Sätze gegen die Wortsperre), wp sw-cain takt (Tabelle jetzt schreiben).
 */
defined('ABSPATH') || exit;

/** Wörter, die Cain nie sagt (ganze Wörter, ohne Groß/klein). „Seite der Chronik“ ist Lore und bleibt erlaubt. */
const SW_CAIN_SPERRE = ['bots?', 'server[ns]?', 'ki', 'k\.\s?i\.', 'websites?', 'webseiten?', 'homepage', 'internet', 'online', 'offline',
    'spieler(?:n|s|in|innen)?', 'level(?:n|s)?', 'realms?', 'patch(?:es)?', 'updates?', 'neustarts?', 'wartung', 'clients?',
    'kontos?', 'konten', 'accounts?', 'logins?', 'einloggen', 'discord', 'datenbank(?:en)?', 'admins?', 'gms?', 'npcs?', 'addons?',
    'lags?', 'bugs?', 'computer', 'skripte?', 'cache'];
const SW_CAIN_GEWICHT = ['kapitel' => 3, 'akt' => 3, 'meilenstein' => 3, 'belagerung' => 3, 'erster' => 3, 'realmfirst' => 3,
    'chronik' => 2, 'boss' => 1, 'selten' => 1, 'kurier' => 1];

/** Verbotene Wörter im Text (klein geschrieben, ohne Doppelte) – leer heißt: Lore-gerecht. */
function sw_cain_lore_verstoesse(string $text): array {
    $t = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
    if (!preg_match_all('/(?<![\p{L}\p{N}])(' . implode('|', SW_CAIN_SPERRE) . ')(?![\p{L}\p{N}])/iu', $t, $m)) return [];
    return array_values(array_unique(array_map('mb_strtolower', $m[1])));
}
function sw_cain_lore_ok(string $text): bool {
    $v = sw_cain_lore_verstoesse($text);
    if ($v) {   // SW-562: Lore-Sieb ins Log (Verwaltungskonsole „Chronist“) – derselbe Satz höchstens einmal am Tag
        $k = 'sw_cain_sieb_' . md5($text);
        if (!get_transient($k)) {
            set_transient($k, 1, DAY_IN_SECONDS);
            error_log('[sw-cain] Lore-Sieb verwirft (' . implode(', ', $v) . '): ' . mb_substr(trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8')), 0, 200));
        }
    }
    return !$v;
}

/** Name in Cains Sätzen (fett, ohne Link). */
function sw_cain_cn(string $name): string {
    return '<b>' . esc_html($name) . '</b>';
}

/** „Heute“, „Gestern“, „Vorgestern“, „Vor 5 Tagen“, „Am 12. November“ – oder mit $fest immer „Am 12. November“ (für Briefe). */
function sw_cain_wann(int $ts, bool $fest = false): string {
    if ($fest) return 'Am ' . wp_date('j. F', $ts);
    $tz = wp_timezone();
    $a = (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->setTime(0, 0);
    $b = (new DateTimeImmutable('now', $tz))->setTime(0, 0);
    $d = (int) $a->diff($b)->format('%r%a');
    if ($d <= 0) return 'Heute';
    if ($d === 1) return 'Gestern';
    if ($d === 2) return 'Vorgestern';
    if ($d < 14) return 'Vor ' . $d . ' Tagen';
    return 'Am ' . wp_date('j. F', $ts);
}

/** Satz mit eingesetztem Zeitwort (HTML). */
function sw_cain_satz(string $satz, int $ts, bool $fest = false): string {
    return str_replace('{wann}', esc_html(sw_cain_wann($ts, $fest)), $satz);
}

/** Alle Ereignisse mit Cains Satz, neueste zuerst: [ts, art, satz] – nur Lore-gerechte. */
function sw_cain_ereignisse(): array {
    if (!function_exists('sw_zs_items')) return [];
    $out = [];
    foreach (sw_zs_items() as $it) {
        $s = (string) ($it[6] ?? '');
        if ($s !== '' && sw_cain_lore_ok($s)) $out[] = [(int) $it[0], (string) $it[1], $s];
    }
    return $out;
}

/** Wo die Geschichte steht – „Seit 11 Tagen schreibe ich am Kapitel …“ (HTML, '' ohne Kapitel). $kurz ohne Lore-Satz und Ausblick. */
function sw_cain_kapitel_satz(bool $kurz = false): string {
    $st = function_exists('sw_gs_stand') ? sw_gs_stand() : [];
    if (($st['kapitel'] ?? '') === '') return '';
    [$seit] = function_exists('sw_erw_seit') ? sw_erw_seit() : [0];
    $tage = $seit > 0 ? intdiv(time() - $seit, DAY_IN_SECONDS) : -1;
    $z = ($tage >= 2 ? 'Seit ' . number_format_i18n($tage) . ' Tagen schreibe ich' : ($tage >= 0 ? 'Erst seit Kurzem schreibe ich' : 'Ich schreibe'))
        . ' am Kapitel ' . sw_cain_cn('„' . $st['kapitel'] . '“') . '.';
    if ($kurz) return $z;
    if (($st['satz'] ?? '') !== '') $z .= ' ' . esc_html((string) $st['satz']);
    if (($st['naechstes'] ?? '') !== '') $z .= ' Die Bronzedrachen flüstern bereits von dem, was danach kommt: ' . sw_cain_cn((string) $st['naechstes']) . '.';
    return $z;
}

/** Die Waage der Chronik (SW-304) des laufenden Kapitels – nur, wenn sie an ist oder schon entschieden wurde (HTML, sonst ''). */
function sw_cain_waage_satz(): string {
    $waagen = get_transient('sw_zs_waage');
    if (!is_array($waagen)) {
        $waagen = function_exists('sw_erw_chronik') ? (array) (sw_erw_chronik()['waagen'] ?? []) : [];
        set_transient('sw_zs_waage', $waagen, 10 * MINUTE_IN_SECONDS);   // leer zählt auch: nicht bei jedem Aufruf die Welt fragen
    }
    $aktuell = function_exists('sw_erw_aktuell') ? sw_erw_aktuell() : '';
    $w = null;
    foreach ($waagen as $x) if (($x['phase'] ?? '') === $aktuell) { $w = $x; break; }
    if (!$w) return '';
    $echt = (int) $w['vor'] + (int) $w['bleib'];
    $andere = (int) $w['bot_vor'] + (int) $w['bot_bleib'];
    $z = '';
    if ((int) $w['geschlossen']) {
        $z = $w['wodurch'] === 'spieler' && $w['held'] !== ''
            ? sw_cain_cn((string) $w['held']) . ' trat vor die Waage der Chronik und stieß das Tor auf. Der Sand ist gefallen – das nächste Kapitel naht.'
            : 'Die Waage der Chronik ruht. Der Sand ist gefallen – das nächste Kapitel naht.';
    } elseif ((int) $w['an']) {
        $z = (int) $w['ab'] > time()
            ? 'Die Waage der Chronik steht bereit. Ab dem ' . esc_html(wp_date('j. F', (int) $w['ab'])) . ' dürfen jene, die dieses Kapitel bis zu seinem Ende gegangen sind, vor mir entscheiden, ob die Welt weiterzieht oder noch verweilt.'
            : 'Die Waage der Chronik steht offen. Wer dieses Kapitel bis zu seinem Ende gegangen ist, findet mich in der Königlichen Bibliothek von Sturmwind oder in der Feste Grommash.'
              . ($echt ? ' ' . number_format_i18n($echt) . ' ' . ($echt === 1 ? 'Held hat' : 'Helden haben') . ' bereits gesprochen' . ((int) $w['bleib'] ? ', ' . number_format_i18n((int) $w['bleib']) . ' davon für das Verweilen' : '') . '.' : '');
    }
    if ($z !== '' && $andere >= 5) {
        $z .= ' Draußen im Land höre ich die Abenteurer reden: ' . number_format_i18n((int) round(100 * (int) $w['bot_vor'] / $andere)) . ' von hundert drängen voran.';
    }
    return $z;
}

/** Das jüngste große Ereignis und das jüngste Tagebuch: Belagerungen, Erste, Wendepunkte wiegen drei Tage mehr als Bosse und
 *  seltene Gegner; Kapitel, Akte und Kurier stehen schon im Kapitel-Satz bzw. haben eigene Seiten. */
function sw_cain_juengstes(array $ereignisse): array {
    $best = null; $wert = 0; $tagebuch = null;
    foreach ($ereignisse as $e) {
        if (in_array($e[1], ['kapitel', 'akt', 'kurier'], true)) continue;
        if ($e[1] === 'chronik') { if (!$tagebuch || $e[0] > $tagebuch[0]) $tagebuch = $e; continue; }
        $w = $e[0] + (in_array($e[1], ['boss', 'selten'], true) ? 0 : 3 * DAY_IN_SECONDS);
        if ($w > $wert) { $best = $e; $wert = $w; }
    }
    return array_values(array_filter([$best, $tagebuch]));
}

/** Cains Randnotiz (HTML) – leere Teile und Sätze, die der Lore-Wächter ablehnt, fallen weg. */
function sw_cain_notiz(array $opt = []): string {
    $zeilen = [sw_cain_kapitel_satz(!empty($opt['kurz'])), sw_cain_waage_satz()];
    foreach (sw_cain_juengstes(sw_cain_ereignisse()) as $e) $zeilen[] = sw_cain_satz($e[2], $e[0]);
    $zeilen = array_filter($zeilen, fn($z) => $z !== '' && sw_cain_lore_ok($z));
    if (!$zeilen) return '';
    return '<aside class="sw-zs-notiz" aria-label="Randnotiz des Chronisten"><p class="sw-zs-notiz-kopf"><span>Randnotiz des Chronisten</span>'
        . '<time datetime="' . esc_attr(wp_date('Y-m-d')) . '">' . esc_html(wp_date('j. F')) . '</time></p>'
        . implode('', array_map(fn($z) => '<p>' . $z . '</p>', $zeilen)) . '<p class="sw-zs-notiz-gez">– D. C.</p></aside>';
}
add_shortcode('sw_cain_notiz', fn($a) => sw_cain_notiz(['kurz' => !empty($a['kurz'])]));

// ---------------------------------------------------------------- Welt: Sätze für Cains Briefe (SW-333)
/** Reiner Text für die Spielpost: Tags weg, Entities aufgelöst, Zeitwort fest („Am 30. November“). */
function sw_cain_text(string $html, int $ts = 0): string {
    $t = $ts ? sw_cain_satz($html, $ts, true) : $html;
    return trim(html_entity_decode(wp_strip_all_tags($t), ENT_QUOTES, 'UTF-8'));
}

/** Schreibt die geprüften Sätze der letzten 60 Tage nach acore_characters.sw_cain_ereignis (SW_CainBrief.lua liest sie).
 *  art „stand“ = wie es heute steht (Kapitel, Waage), immer am Briefende. Je Art begrenzt: Tagebücher nur das neueste,
 *  Kurier die zwei neuesten. Gibt die Zahl der Zeilen zurück (-1 = keine Verbindung oder Schreibfehler, steht im PHP-Log).
 *  Die Tabelle legt sql/characters/2026-12-03-cain-brief.sql an (der Website-Nutzer darf das nicht überall). */
function sw_cain_welt_takt(): int {
    if (!function_exists('sw_lm_connect')) return -1;
    $db = sw_lm_connect();
    if (!$db) return -1;
    $c = sw_lm_db_names()['char'];
    @mysqli_query($db, "CREATE TABLE IF NOT EXISTS $c.sw_cain_ereignis (
        id int unsigned NOT NULL AUTO_INCREMENT, ts int unsigned NOT NULL DEFAULT 0, art varchar(16) NOT NULL,
        gewicht tinyint unsigned NOT NULL DEFAULT 1, satz varchar(1000) NOT NULL, PRIMARY KEY (id), KEY ts (ts)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Cains Sätze für den Brief (SW-333), schreibt features/_cain.php'");
    $rows = [];
    foreach ([sw_cain_kapitel_satz(true), sw_cain_waage_satz()] as $s) {   // im Brief kurz – die Briefschrift ist schwer zu lesen
        if ($s !== '' && sw_cain_lore_ok($s)) $rows[] = [0, 'stand', 9, sw_cain_text($s)];
    }
    $je = [];
    $grenze = time() - 60 * DAY_IN_SECONDS;
    foreach (sw_cain_ereignisse() as [$ts, $art, $satz]) {   // neueste zuerst
        if ($ts < $grenze) continue;
        $je[$art] = ($je[$art] ?? 0) + 1;
        if (($art === 'chronik' && $je[$art] > 1) || ($art === 'kurier' && $je[$art] > 2)) continue;
        $rows[] = [$ts, $art, SW_CAIN_GEWICHT[$art] ?? 1, sw_cain_text($satz, $ts)];
    }
    $werte = implode(',', array_map(fn($r) => sprintf("(%d, '%s', %d, '%s')", $r[0], mysqli_real_escape_string($db, $r[1]), $r[2],
        mysqli_real_escape_string($db, mb_substr($r[3], 0, 1000))), $rows));
    mysqli_begin_transaction($db);
    $ok = @mysqli_query($db, "DELETE FROM $c.sw_cain_ereignis") && ($werte === '' || @mysqli_query($db, "INSERT INTO $c.sw_cain_ereignis (ts, art, gewicht, satz) VALUES $werte"));
    if (!$ok) error_log('[sw-cain] Welt-Takt: ' . mysqli_error($db));
    $ok ? mysqli_commit($db) : mysqli_rollback($db);
    mysqli_close($db);
    if ($ok && get_option('sw_cain_takt_hash') !== ($h = md5($werte))) {   // SW-562: nur wenn sich Cains Sätze ändern
        update_option('sw_cain_takt_hash', $h, false);
        $arten = array_count_values(array_column($rows, 1));
        error_log('[sw-cain] ' . count($rows) . ' Sätze für Cains Briefe neu (' . implode(', ', array_map(fn($a, $n) => "$n $a", array_keys($arten), $arten)) . ')');
    }
    return $ok ? count($rows) : -1;
}
add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_cain_welt_takt')) wp_schedule_event(time() + 120, 'sw_5min', 'sw_cain_welt_takt');
});
add_action('sw_cain_welt_takt', 'sw_cain_welt_takt');

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-cain', new class {
        /** Alle aktuellen Cain-Sätze gegen die Wortsperre prüfen. Endet mit Fehler, wenn ein Satz durchfiele. */
        public function pruefen() {
            delete_transient('sw_zs_items');
            $alle = ['Kapitel' => sw_cain_kapitel_satz(), 'Waage' => sw_cain_waage_satz()];
            foreach (function_exists('sw_zs_items') ? sw_zs_items() : [] as $i => $it) {
                if (($it[6] ?? '') !== '') $alle[$it[1] . ' #' . $i] = sw_cain_satz((string) $it[6], (int) $it[0]);
            }
            $fehl = 0;
            foreach ($alle as $wo => $s) {
                if ($s === '') continue;
                $v = sw_cain_lore_verstoesse($s);
                if ($v) { $fehl++; WP_CLI::log("VERSTOSS [$wo] (" . implode(', ', $v) . '): ' . sw_cain_text($s)); }
            }
            WP_CLI::log(count(array_filter($alle)) . ' Sätze geprüft, ' . $fehl . ' Verstöße (fallen auf der Website und im Brief weg).');
            WP_CLI::log('Randnotiz: ' . sw_cain_text(sw_cain_notiz()));
            $fehl ? WP_CLI::warning('Lore-Wächter hat Sätze aussortiert.') : WP_CLI::success('Alles Lore-gerecht.');
        }
        /** Sätze für Cains Briefe jetzt in die Welt schreiben. */
        public function takt() {
            $n = sw_cain_welt_takt();
            $n < 0 ? WP_CLI::error('Keine Verbindung oder Schreibfehler (PHP-Log: [sw-cain]).') : WP_CLI::success("$n Zeilen in sw_cain_ereignis.");
        }
    });
}
