<?php
/**
 * Silberwacht – Funktion „tickets“: Spiel-Tickets der Spielleitung, seit SW-646 im Arbeitsbrett (/aufgaben/).
 *
 * Früher eigene Seite /tickets/ (Kanban-Brett); die gibt es nicht mehr – /tickets/ leitet aufs Arbeitsbrett. Jede Aufgabe aus
 * einem Spiel-Ticket zeigt dort den Kasten „Spiel-Ticket“: übernehmen, Notiz, dem Spieler antworten, dringend, schließen,
 * wieder öffnen, löschen. Diese Datei liefert dafür die REST-Wege sw-tk/v1/ticket/<id> und sw-tk/v1/aktion sowie die
 * gemeinsame Grundlage für Spiel-DB und SOAP (aufgaben, clientberichte, erweiterung) und den Takt der Bot-Meldungen.
 *
 * Woher die Daten kommen: Der Worldserver hält die Tickets im Speicher (TicketMgr) und schreibt jede Änderung sofort in
 * acore_characters.gm_ticket. Gelesen wird deshalb direkt aus der Tabelle; geändert wird NIE per SQL (der Server würde
 * es überschreiben), sondern über SOAP mit denselben Befehlen wie im Spiel (.ticket assign/unassign/comment/
 * response append|appendln|delete/complete/close/escalate/viewid/delete). SOAP läuft als Konsole – die Sperre
 * „gehört einem anderen GM“ gilt dort nicht; wer was getan hat, steht im Verlauf (Tabelle wp_sw_tk_log).
 *
 * Grenzen des Cores: Ein beantwortetes Ticket („complete“) lässt sich nicht mehr schließen – es schließt sich, sobald
 * der Spieler die Antwort liest oder ein neues Ticket schreibt. „Eskalieren“ ist eine Einbahnstraße. Der Spieler
 * bekommt die Antwort sofort im Spiel, wenn er online ist, sonst beim nächsten Einloggen.
 */
defined('ABSPATH') || exit;

const SW_TK_PAGE = 'tickets';
const SW_TK_DB_VER = 1;
const SW_TK_MAX_ANTWORT = 3900;
const SW_TK_MAX_NOTIZ = 500;
const SW_TK_MAPS = [0 => 'Östliche Königreiche', 1 => 'Kalimdor', 530 => 'Scherbenwelt', 571 => 'Nordend'];

// ---------------------------------------------------------------- Speicher: Verlauf der Website-Aktionen
function sw_tk_log_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'sw_tk_log';
}

add_action('init', function () {
    if ((int) get_option('sw_tk_db', 0) >= SW_TK_DB_VER) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . sw_tk_log_table() . " (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        ticket int unsigned NOT NULL,
        zeit int unsigned NOT NULL,
        user_id bigint unsigned NOT NULL DEFAULT 0,
        wer varchar(64) NOT NULL DEFAULT '',
        aktion varchar(20) NOT NULL,
        text text NULL,
        PRIMARY KEY  (id),
        KEY ticket (ticket)
    ) " . $wpdb->get_charset_collate() . ';');
    update_option('sw_tk_db', SW_TK_DB_VER, false);
}, 5);

function sw_tk_log(int $ticket, string $aktion, string $text = ''): void {
    global $wpdb;
    $u = wp_get_current_user();
    $wpdb->insert(sw_tk_log_table(), ['ticket' => $ticket, 'zeit' => time(), 'user_id' => (int) $u->ID,
        'wer' => mb_substr((string) ($u->display_name ?: $u->user_login), 0, 64), 'aktion' => $aktion, 'text' => $text]);
}

// ---------------------------------------------------------------- Wer darf?
function sw_tk_db() {
    static $db = null;
    if ($db === null) $db = function_exists('sw_lm_connect') ? (sw_lm_connect() ?: false) : false;
    return $db ?: null;
}

function sw_tk_n(): array {
    return function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => '`acore_characters`', 'world' => '`acore_world`', 'auth' => '`acore_auth`'];
}

function sw_tk_rows(string $sql): array {
    $db = sw_tk_db();
    return $db && function_exists('sw_lm_rows') ? sw_lm_rows($db, $sql) : [];
}

function sw_tk_esc(string $s): string {
    $db = sw_tk_db();
    return $db ? mysqli_real_escape_string($db, $s) : addslashes($s);
}

/** GM-Stufe des Spielkontos, das zum angemeldeten Website-Konto gehört (gleicher Name), 0 = Spieler. */
function sw_tk_gm_level(): int {
    static $lvl = null;
    if ($lvl !== null) return $lvl;
    if (!is_user_logged_in()) return $lvl = 0;
    $n = sw_tk_n();
    $login = sw_tk_esc((string) wp_get_current_user()->user_login);
    $r = sw_tk_rows("SELECT MAX(aa.gmlevel) g FROM {$n['auth']}.account_access aa JOIN {$n['auth']}.account a ON a.id = aa.id
        WHERE UPPER(a.username) = UPPER('$login') AND aa.RealmID IN (-1, 1)");
    return $lvl = (int) ($r[0]['g'] ?? 0);
}

/** Darf der Besucher Spiel-Tickets sehen und bearbeiten (Kasten „Spiel-Ticket“ im Arbeitsbrett)? */
function sw_tk_allowed(): bool {
    if (!is_user_logged_in() || !function_exists('sw_sw_state') || sw_sw_state('tickets') === 'aus') return false;
    if (current_user_can('manage_options')) return true;
    if (sw_sw_state('tickets') !== 'an') return false;
    return sw_tk_gm_level() >= 1;
}

/** Löschen nur für Admins (WP-Admin oder GM-Stufe 3). */
function sw_tk_admin(): bool {
    return current_user_can('manage_options') || sw_tk_gm_level() >= 3;
}

/** Alle Charaktere auf GM-Konten (Ziele für „Zuweisen“): [guid => [...]]. */
function sw_tk_gm_chars(): array {
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    $n = sw_tk_n();
    $login = strtoupper((string) wp_get_current_user()->user_login);
    foreach (sw_tk_rows("SELECT c.guid, c.name, c.level, c.class, c.online, a.username, MAX(aa.gmlevel) g
            FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            JOIN {$n['auth']}.account_access aa ON aa.id = a.id AND aa.RealmID IN (-1, 1) AND aa.gmlevel >= 1
            WHERE c.deleteInfos_Account IS NULL AND a.username <> 'SOAPADMIN'
            GROUP BY c.guid ORDER BY a.username, c.level DESC, c.name") as $r) {
        $out[(int) $r['guid']] = ['guid' => (int) $r['guid'], 'name' => (string) $r['name'], 'level' => (int) $r['level'],
            'klasse' => (int) $r['class'], 'farbe' => sw_tk_class((int) $r['class'])[1], 'online' => (bool) $r['online'],
            'konto' => (string) $r['username'], 'eigen' => strtoupper((string) $r['username']) === $login];
    }
    return $out;
}

/** GUID, unter dem der Angemeldete Tickets übernimmt (gemerkt, sonst sein stärkster GM-Charakter). */
function sw_tk_my_char(): int {
    $gms = sw_tk_gm_chars();
    $saved = (int) get_user_meta(get_current_user_id(), 'sw_tk_char', true);
    if ($saved && isset($gms[$saved])) return $saved;
    foreach ($gms as $g => $c) if ($c['eigen']) return $g;
    return 0;
}

function sw_tk_class(int $c): array {
    return defined('SW_P_CLASS') && isset(SW_P_CLASS[$c]) ? SW_P_CLASS[$c] : ['', '#cdbfa4'];
}

// ---------------------------------------------------------------- Tickets lesen
function sw_tk_select(string $where, string $order = 't.id DESC', int $limit = 300): array {
    $n = sw_tk_n();
    return sw_tk_rows("SELECT t.*, c.level, c.class, c.race, c.gender, c.online, c.zone, a.username konto,
            ga.name a_name, gc.name c_name, gr.name r_name
        FROM {$n['char']}.gm_ticket t
        LEFT JOIN {$n['char']}.characters c ON c.guid = t.playerGuid
        LEFT JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.characters ga ON ga.guid = t.assignedTo AND t.assignedTo <> 0
        LEFT JOIN {$n['char']}.characters gc ON gc.guid = t.closedBy AND t.closedBy > 0
        LEFT JOIN {$n['char']}.characters gr ON gr.guid = t.resolvedBy AND t.resolvedBy > 0
        WHERE $where ORDER BY $order LIMIT $limit");
}

function sw_tk_raw(int $id): ?array {
    return sw_tk_select('t.id = ' . $id, 't.id', 1)[0] ?? null;
}

/** Spalte des Bretts aus dem Zustand im Spiel. */
function sw_tk_status(array $r): string {
    if ((int) $r['type'] !== 0) return 'erledigt';
    if ((int) $r['completed']) return 'beantwortet';
    if ((int) $r['assignedTo']) return 'arbeit';
    return 'neu';
}

function sw_tk_grund(array $r): string {
    if ((int) $r['type'] === 0) return '';
    $cb = (int) $r['closedBy'];
    if ($cb && $cb === (int) $r['playerGuid']) return (int) $r['completed'] ? 'Der Spieler hat die Antwort gelesen.' : 'Vom Spieler zurückgezogen.';
    if ($cb > 0) return 'Im Spiel geschlossen von ' . ($r['c_name'] ?: 'einem GM') . '.';
    return 'Von der Spielleitung geschlossen.';
}

function sw_tk_shape(array $r, ?array $meta = null, ?array $bot = null): array {
    $cls = sw_tk_class((int) $r['class']);
    $race = defined('SW_P_RACE') ? (SW_P_RACE[(int) $r['race']] ?? '') : '';
    $map = (int) $r['mapId'];
    $x = round((float) $r['posX'], 1);
    $y = round((float) $r['posY'], 1);
    $name = (string) $r['name'];
    return [
        'id' => (int) $r['id'],
        'status' => sw_tk_status($r),
        'text' => (string) $r['description'],
        'erstellt' => (int) $r['createTime'],
        'geaendert' => (int) $r['lastModifiedTime'],
        'spieler' => ['guid' => (int) $r['playerGuid'], 'name' => $name, 'level' => (int) $r['level'], 'klasse' => $cls[0],
            'farbe' => $cls[1], 'rasse' => $race, 'online' => (bool) $r['online'], 'konto' => (string) ($r['konto'] ?? ''),
            'gebiet' => (int) $r['zone'] && function_exists('sw_p_area') ? sw_p_area((int) $r['zone']) : '',
            'link' => $r['level'] !== null ? home_url('/charakter/' . rawurlencode($name) . '/') : ''],
        'ort' => ['name' => SW_TK_MAPS[$map] ?? 'Karte ' . $map, 'x' => $x, 'y' => $y,
            'link' => isset(SW_TK_MAPS[$map]) ? add_query_arg('ort', $map . ',' . $x . ',' . $y . ',' . $name, home_url('/karte/')) : ''],
        'zustaendig' => (int) $r['assignedTo'] ? ['guid' => (int) $r['assignedTo'], 'name' => (string) ($r['a_name'] ?: '#' . $r['assignedTo'])] : null,
        'notiz' => (string) $r['comment'],
        'antwort' => (string) preg_replace('/^\x{00A0}$/mu', '', (string) $r['response']),
        'gelesen' => (bool) $r['viewed'],
        'dringend' => (int) $r['escalated'] >= 2,
        'mehr_hilfe' => (bool) $r['needMoreHelp'],
        'grund' => sw_tk_grund($r),
        'lage' => $meta ? sw_tk_lage($meta) : [],
        'bot' => $bot ? sw_tk_bot_head($bot) : null,
    ];
}

function sw_tk_verlauf(int $id): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT zeit, wer, aktion, text FROM ' . sw_tk_log_table() . ' WHERE ticket = %d ORDER BY id', $id), ARRAY_A) ?: [];
    return array_map(fn($r) => ['zeit' => (int) $r['zeit'], 'wer' => (string) $r['wer'], 'aktion' => (string) $r['aktion'], 'text' => (string) $r['text']], $rows);
}

// ---------------------------------------------------------------- Ändern: SOAP
function sw_tk_soap(string $cmd): array {
    if (!class_exists('\ACore\Manager\ACoreServices')) return [false, 'acore-cms fehlt'];
    try {
        $res = (string) \ACore\Manager\ACoreServices::I()->getServerSoap()->executeCommand($cmd);
    } catch (Throwable $e) {
        return [false, mb_substr($e->getMessage(), 0, 200)];
    }
    // acore-cms gibt Verbindungsfehler als normalen Text zurück (z. B. Worldserver aus: „Could not connect to host“)
    if (preg_match('/^(Could not connect to host|Error Fetching http|Failed to connect|Connection refused|Unauthorized|SOAP-ERROR)/i', trim($res))) {
        return [false, trim($res)];
    }
    return [true, trim($res)];
}

/** Text für einen Befehl: keine Steuerzeichen, keine WoW-Escapes (|), keine Zeichen außerhalb der Schriften des Clients. */
function sw_tk_clean(string $s, int $max, bool $multiline): string {
    $s = str_replace(["\r\n", "\r", '|'], ["\n", "\n", '/'], $s);
    $s = (string) preg_replace('/[^\x{0009}\x{000A}\x{0020}-\x{FFFF}]/u', '', $s);
    $s = (string) preg_replace('/[\x{0080}-\x{009F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{FE00}-\x{FE0F}]/u', '', $s);
    $s = str_replace("\t", ' ', $s);
    if (!$multiline) $s = (string) preg_replace('/\s*\n\s*/', ' ', $s);
    $s = (string) preg_replace('/[ ]{2,}/', ' ', $s);
    $s = (string) preg_replace("/\n{3,}/", "\n\n", $s);
    $lines = array_map('rtrim', explode("\n", trim($s)));
    return mb_substr(implode("\n", $lines), 0, $max);
}

/**
 * Antwort als Folge von Befehlen: erste Zeile „append“, jede weitere „appendln“ (setzt den Zeilenumbruch davor).
 * Leere Zeilen werden zu einem geschützten Leerzeichen, weil ein leerer Befehlstext abgelehnt wird.
 */
function sw_tk_response_cmds(int $id, string $text): array {
    $cmds = [];
    foreach (explode("\n", $text) as $i => $line) {
        if ($line === '') $line = "\u{00A0}";
        $cmds[] = 'ticket response ' . ($i === 0 ? 'append' : 'appendln') . ' ' . $id . ' ' . $line;
    }
    return $cmds;
}

/** So steht die Antwort nach sw_tk_response_cmds() in der Tabelle. */
function sw_tk_response_stored(string $text): string {
    if ($text === '') return '';
    return implode("\n", array_map(fn($l) => $l === '' ? "\u{00A0}" : $l, explode("\n", $text)));
}

/** Wartet, bis die Tabelle den erwarteten Zustand zeigt (der Server schreibt asynchron). */
function sw_tk_wait(int $id, callable $ok, float $max = 3.0): ?array {
    $t0 = microtime(true);
    do {
        $r = sw_tk_raw($id);
        if ($ok($r)) return $r ?? [];
        usleep(150000);
    } while (microtime(true) - $t0 < $max);
    return null;
}

/** Führt eine Aktion aus. Rückgabe ['ok' => bool, 'meldung' => string, 'ticket' => ?array]. */
function sw_tk_aktion(int $id, string $aktion, array $p): array {
    $r = sw_tk_raw($id);
    if (!$r) return ['ok' => false, 'meldung' => 'Dieses Ticket gibt es nicht mehr.'];
    $st = sw_tk_status($r);
    $offen = $st === 'neu' || $st === 'arbeit';
    $cmds = [];
    $check = null;
    $log = '';
    $text = '';
    $ok_msg = 'Erledigt.';

    switch ($aktion) {
        case 'zuweisen':
            $g = (int) ($p['an'] ?? 0) ?: sw_tk_my_char();
            $gms = sw_tk_gm_chars();
            if (!isset($gms[$g])) return ['ok' => false, 'meldung' => 'Dafür brauchst du einen Charakter auf einem GM-Konto.'];
            if (!$offen) return ['ok' => false, 'meldung' => 'Nur offene Tickets lassen sich zuweisen.'];
            if ((int) $r['assignedTo'] === $g) return ['ok' => true, 'meldung' => 'Ist schon ' . $gms[$g]['name'] . ' zugewiesen.', 'ticket' => sw_tk_shape_one($r)];
            $cmds[] = 'ticket assign ' . $id . ' ' . $gms[$g]['name'];
            $check = fn($x) => $x && (int) $x['assignedTo'] === $g;
            $text = $gms[$g]['name'];
            $ok_msg = 'Zugewiesen an ' . $gms[$g]['name'] . '.';
            break;

        case 'freigeben':
            if (!$offen || !(int) $r['assignedTo']) return ['ok' => false, 'meldung' => 'Das Ticket ist niemandem zugewiesen.'];
            $cmds[] = 'ticket unassign ' . $id;
            $check = fn($x) => $x && !(int) $x['assignedTo'];
            $text = (string) $r['a_name'];
            $ok_msg = 'Wieder frei für alle.';
            break;

        case 'notiz':
            $text = sw_tk_clean((string) ($p['text'] ?? ''), SW_TK_MAX_NOTIZ, false);
            if ($text === '') return ['ok' => false, 'meldung' => 'Die Notiz ist leer. Ganz löschen kann das Spiel sie nicht – überschreib sie z. B. mit „–“.'];
            if ((int) $r['type'] !== 0) return ['ok' => false, 'meldung' => 'Erledigte Tickets bekommen keine Notiz mehr.'];
            $cmds[] = 'ticket comment ' . $id . ' ' . $text;
            $check = fn($x) => $x && (string) $x['comment'] === $text;
            $ok_msg = 'Notiz gespeichert.';
            break;

        case 'entwurf':
        case 'senden':
            $text = sw_tk_clean((string) ($p['text'] ?? ''), SW_TK_MAX_ANTWORT, true);
            if ((int) $r['type'] !== 0) return ['ok' => false, 'meldung' => 'Das Ticket ist schon erledigt.'];
            if ($aktion === 'senden' && $text === '') return ['ok' => false, 'meldung' => 'Schreib erst eine Antwort.'];
            if ($aktion === 'senden' && (int) $r['completed']) return ['ok' => false, 'meldung' => 'Die Antwort ist schon verschickt.'];
            $want = sw_tk_response_stored($text);
            if ((string) $r['response'] !== $want) {
                if ((string) $r['response'] !== '') $cmds[] = 'ticket response delete ' . $id;
                if ($text !== '') $cmds = array_merge($cmds, sw_tk_response_cmds($id, $text));
            }
            if ($aktion === 'senden') {
                $cmds[] = 'ticket complete ' . $id;
                $check = fn($x) => $x && (int) $x['completed'] && (string) $x['response'] === $want;
                $ok_msg = $r['online'] ? 'Antwort verschickt – ' . $r['name'] . ' sieht sie jetzt im Spiel.'
                    : 'Antwort verschickt – ' . $r['name'] . ' ist offline und bekommt sie beim nächsten Einloggen.';
            } else {
                $check = fn($x) => $x && (string) $x['response'] === $want;
                $ok_msg = (int) $r['completed'] ? 'Antwort geändert – der Spieler sieht die neue Fassung, wenn er das Ticket-Fenster öffnet oder sich neu einloggt.' : 'Entwurf gespeichert – der Spieler sieht ihn noch nicht.';
            }
            if (!$cmds) return ['ok' => true, 'meldung' => 'Keine Änderung.', 'ticket' => sw_tk_shape_one($r)];
            break;

        case 'dringend':
            if (!$offen) return ['ok' => false, 'meldung' => 'Nur offene Tickets lassen sich als dringend markieren.'];
            if ((int) $r['escalated'] >= 2) return ['ok' => true, 'meldung' => 'Ist schon dringend.', 'ticket' => sw_tk_shape_one($r)];
            // Der Core eskaliert nur Tickets ohne Zuständigen: kurz freigeben, eskalieren, wieder zuweisen
            $back = (int) $r['assignedTo'] ? (string) $r['a_name'] : '';
            if ($back !== '') $cmds[] = 'ticket unassign ' . $id;
            $cmds[] = 'ticket escalate ' . $id;
            $cmds[] = $back !== '' ? 'ticket assign ' . $id . ' ' . $back : 'ticket viewid ' . $id; // beides speichert
            $check = fn($x) => $x && (int) $x['escalated'] >= 2 && (int) $x['assignedTo'] === (int) $r['assignedTo'];
            $ok_msg = 'Als dringend markiert.';
            break;

        case 'schliessen':
            if ((int) $r['completed'] && (int) $r['type'] === 0) return ['ok' => false, 'meldung' => 'Beantwortete Tickets schließt das Spiel selbst, sobald der Spieler die Antwort liest.'];
            if (!$offen) return ['ok' => false, 'meldung' => 'Das Ticket ist schon erledigt.'];
            $cmds[] = 'ticket close ' . $id;
            $check = fn($x) => $x && (int) $x['type'] !== 0;
            $ok_msg = 'Geschlossen.' . ($r['online'] ? ' ' . $r['name'] . ' bekommt im Spiel Bescheid.' : '');
            break;

        case 'loeschen':
            if (!sw_tk_admin()) return ['ok' => false, 'meldung' => 'Löschen dürfen nur Admins.'];
            if ((int) $r['type'] === 0) return ['ok' => false, 'meldung' => 'Nur erledigte Tickets lassen sich löschen.'];
            $cmds[] = 'ticket delete ' . $id;
            $check = fn($x) => $x === null;
            $text = mb_substr((string) $r['name'] . ': ' . (string) $r['description'], 0, 300);
            $ok_msg = 'Gelöscht.';
            break;

        case 'oeffnen':
            return sw_tk_reopen($r, (int) ($p['an'] ?? 0));

        case 'gelesen':
            if (!$offen || (int) $r['viewed']) return ['ok' => true, 'meldung' => '', 'ticket' => sw_tk_shape_one($r)];
            $cmds[] = 'ticket viewid ' . $id;
            $check = fn($x) => $x && (int) $x['viewed'];
            $ok_msg = '';
            break;

        default:
            return ['ok' => false, 'meldung' => 'Unbekannte Aktion.'];
    }

    $out = [];
    foreach ($cmds as $c) {
        [$ok, $res] = sw_tk_soap($c);
        if (!$ok) return ['ok' => false, 'meldung' => 'Der Server ist gerade nicht erreichbar (' . $res . ').'];
        if ($res !== '') $out[] = $res;
    }
    $x = sw_tk_wait($id, $check);
    if ($x === null) {
        error_log('[sw-tickets] ' . $aktion . ' #' . $id . ' ohne Wirkung: ' . implode(' / ', $out));
        $last = sw_tk_raw($id);
        return ['ok' => false, 'meldung' => 'Das Spiel hat die Änderung nicht übernommen' . ($out ? ': ' . mb_substr(strip_tags(end($out)), 0, 160) : '.'),
            'ticket' => $last ? sw_tk_shape_one($last) : null];
    }
    sw_tk_log($id, $aktion, $text);
    do_action('sw_tk_geaendert', $r, $aktion);   // SW-710: Direktnachricht im Schankraum (features/schankraum-post.php)
    return ['ok' => true, 'meldung' => $ok_msg, 'ticket' => $x ? sw_tk_shape_one($x) : null];
}

/**
 * Wieder öffnen (nur erledigte Tickets). Der Core hat dafür keinen Befehl: Zeile in gm_ticket zurücksetzen
 * (offen, nicht beantwortet, nicht geschlossen) und `.reload gm_tickets` – der Server lädt dann alle Tickets neu aus der
 * Tabelle (alle anderen Änderungen stehen dort schon, er speichert jede sofort). Läuft der Server nicht, gilt die Zeile ab
 * dem nächsten Start. Zuständiger GM, Notiz und Antwort bleiben; eine frühere Antwort ist danach wieder ein Entwurf.
 * Gesperrt, wenn der Spieler schon ein anderes offenes Ticket hat – das Spiel kennt nur eines je Charakter.
 */
function sw_tk_reopen(array $r, int $an): array {
    $id = (int) $r['id'];
    $st = sw_tk_status($r);
    if ($st !== 'erledigt') return ['ok' => false, 'meldung' => 'Wieder öffnen geht nur bei erledigten Tickets.'];
    $n = sw_tk_n();
    $other = sw_tk_rows("SELECT id FROM {$n['char']}.gm_ticket WHERE playerGuid = " . (int) $r['playerGuid'] . " AND type = 0 AND id <> $id LIMIT 1")[0]['id'] ?? 0;
    if ($other) return ['ok' => false, 'meldung' => $r['name'] . ' hat schon ein offenes Ticket (#' . (int) $other . '). Das Spiel erlaubt nur eines je Charakter – erst #' . (int) $other . ' erledigen.'];
    $db = sw_tk_db();
    if (!$db || !@mysqli_query($db, "UPDATE {$n['char']}.gm_ticket SET type = 0, closedBy = 0, resolvedBy = 0, completed = 0,
            lastModifiedTime = UNIX_TIMESTAMP() WHERE id = $id")) {
        return ['ok' => false, 'meldung' => 'Die Spieldatenbank hat die Änderung abgelehnt.'];
    }
    [$sok, $res] = sw_tk_soap('reload gm_tickets');
    sw_tk_log($id, 'oeffnen');
    $msg = 'Wieder offen.' . ($sok ? '' : ' Der Worldserver läuft gerade nicht – im Spiel gilt es ab dem nächsten Start.');
    // Auf „In Bearbeitung“ gezogen: gleich übernehmen
    if ($an && $sok) {
        $a = sw_tk_aktion($id, 'zuweisen', ['an' => $an]);
        if (!empty($a['ticket'])) return ['ok' => true, 'meldung' => $msg . ' ' . $a['meldung'], 'ticket' => $a['ticket']];
    }
    $x = sw_tk_raw($id);
    return ['ok' => true, 'meldung' => $msg, 'ticket' => $x ? sw_tk_shape_one($x) : null];
}

// ---------------------------------------------------------------- Metadaten beim Erstellen (lua_scripts/TicketMeta.lua)
const SW_TK_LOCALES = [0 => 'Englisch', 1 => 'Koreanisch', 2 => 'Französisch', 3 => 'Deutsch', 4 => 'Chinesisch', 5 => 'Chinesisch (Taiwan)',
    6 => 'Spanisch', 7 => 'Spanisch (Mexiko)', 8 => 'Russisch'];

function sw_tk_table_exists(string $t): bool {
    static $c = [];
    if (!isset($c[$t])) {
        $n = sw_tk_n();
        $c[$t] = (bool) sw_tk_rows("SHOW TABLES FROM {$n['char']} LIKE '" . sw_tk_esc($t) . "'");
    }
    return $c[$t];
}

function sw_tk_shape_one(array $r): array {
    $id = (int) $r['id'];
    return sw_tk_shape($r, sw_tk_meta_rows([$id], false)[$id]['meta'] ?? null, sw_tk_bot_rows([$id])[$id] ?? null);
}

/** [ticket => ['meta' => array, 'ts' => int, 'chat' => string]] */
function sw_tk_meta_rows(array $ids, bool $withChat): array {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids || !sw_tk_table_exists('sw_ticket_meta')) return [];
    $n = sw_tk_n();
    $out = [];
    foreach (sw_tk_rows('SELECT ticket, ts, meta' . ($withChat ? ', chatlog' : '') . " FROM {$n['char']}.sw_ticket_meta WHERE ticket IN (" . implode(',', $ids) . ')') as $r) {
        $m = json_decode((string) $r['meta'], true);
        if (is_array($m)) $out[(int) $r['ticket']] = ['meta' => $m, 'ts' => (int) $r['ts'], 'chat' => (string) ($r['chatlog'] ?? '')];
    }
    return $out;
}

/** Kurze Lage-Merker für die Karte („Tot“, „Im Kampf“ …). */
function sw_tk_lage(array $m): array {
    $z = (array) ($m['zustand'] ?? []);
    $o = (array) ($m['ort'] ?? []);
    $l = [];
    if (!empty($z['geist'])) $l[] = 'Geist';
    elseif (!empty($z['tot'])) $l[] = 'Tot';
    if (!empty($z['kampf'])) $l[] = 'Im Kampf';
    if (!empty($z['faellt'])) $l[] = 'Fällt';
    if (!empty($z['flugroute'])) $l[] = 'Flugroute';
    if (!empty($z['unter_wasser'])) $l[] = 'Unter Wasser';
    if (!empty($o['schlachtfeld'])) $l[] = 'Schlachtfeld';
    elseif (!empty($o['arena'])) $l[] = 'Arena';
    elseif (!empty($o['instanz']) && !isset(SW_TK_MAPS[(int) ($o['map'] ?? 0)])) $l[] = 'Instanz';
    if (!empty($m['gruppe']['anzahl'])) $l[] = 'Gruppe (' . (int) $m['gruppe']['anzahl'] . ')';
    if (!empty($z['verwandelt'])) $l[] = 'Verwandelt';
    if (!empty($z['gm_modus'])) $l[] = 'GM-Modus';
    return $l;
}

function sw_tk_gold(int $c): string {
    return intdiv($c, 10000) . ' g ' . intdiv($c % 10000, 100) . ' s ' . ($c % 100) . ' k';
}

/** Metadaten als [Beschriftung, Text]-Zeilen für das Ticket-Fenster. */
function sw_tk_meta_view(array $m, int $ts): array {
    $s = (array) ($m['spieler'] ?? []);
    $o = (array) ($m['ort'] ?? []);
    $z = (array) ($m['zustand'] ?? []);
    $area = fn($id) => $id && function_exists('sw_p_area') ? sw_p_area((int) $id) : '';
    $dur = fn($sec) => function_exists('sw_p_duration') ? sw_p_duration((int) $sec) : round($sec / 3600) . ' Std';
    $rows = [];
    $ort = trim($area($o['gebiet'] ?? 0) . (($a = $area($o['zone'] ?? 0)) && $a !== $area($o['gebiet'] ?? 0) ? ', ' . $a : ''), ', ');
    $map = (int) ($o['map'] ?? 0);
    $rows[] = ['Ort', ($ort !== '' ? $ort . ' · ' : '') . (SW_TK_MAPS[$map] ?? 'Karte ' . $map)
        . sprintf(' (%.1f, %.1f, %.1f)', (float) ($o['x'] ?? 0), (float) ($o['y'] ?? 0), (float) ($o['z'] ?? 0))
        . (!empty($o['instanz']) ? ' · Instanz ' . (int) $o['instanz'] : '') . ((int) ($o['phase'] ?? 1) !== 1 ? ' · Phase ' . (int) $o['phase'] : '')];
    $lage = sw_tk_lage($m);
    $extra = [];
    if (isset($z['leben'])) $extra[] = 'Leben ' . round((float) $z['leben']) . ' %';
    foreach (['reittier' => 'beritten', 'fliegt' => 'fliegt', 'im_wasser' => 'im Wasser', 'afk' => 'AFK', 'dnd' => 'nicht stören', 'pvp' => 'PvP an', 'ffa' => 'Jeder gegen jeden'] as $k => $t) {
        if (!empty($z[$k]) && !($k === 'im_wasser' && !empty($z['unter_wasser']))) $extra[] = $t;
    }
    if (!empty($z['betrunken'])) $extra[] = 'betrunken';
    $rows[] = ['Zustand', implode(' · ', array_merge($lage, $extra)) ?: 'unauffällig'];
    if (!empty($m['ziel']['name'])) {
        $t = (array) $m['ziel'];
        $rows[] = ['Ziel', $t['name'] . ' (Stufe ' . (int) ($t['stufe'] ?? 0) . ', '
            . (($t['typ'] ?? '') === 'spieler' ? (!empty($t['bot']) ? 'Bot' : 'Spieler') : 'Kreatur #' . (int) ($t['entry'] ?? 0))
            . (!empty($t['tot']) ? ', tot' : (isset($t['leben']) ? ', ' . round((float) $t['leben']) . ' % Leben' : ''))
            . (isset($t['abstand']) ? ', ' . round((float) $t['abstand']) . ' m' : '') . ')'];
    }
    if (!empty($m['gruppe']['mitglieder'])) {
        $rows[] = ['Gruppe', implode(', ', array_map(fn($g) => ($g['name'] ?? '?') . ' ' . (int) ($g['stufe'] ?? 0)
            . (!empty($g['leiter']) ? ' (Leiter)' : '') . (!empty($g['bot']) ? ' [Bot]' : ''), (array) $m['gruppe']['mitglieder']))];
    }
    if (!empty($m['in_der_naehe'])) {
        $rows[] = ['In der Nähe', implode(', ', array_map(fn($g) => ($g['name'] ?? '?') . (!empty($g['bot']) ? ' [Bot]' : '')
            . (isset($g['abstand']) ? ' ' . round((float) $g['abstand']) . ' m' : ''), (array) $m['in_der_naehe']))];
    }
    if (!empty($m['gilde']['name'])) $rows[] = ['Gilde', $m['gilde']['name'] . ' (Rang ' . (int) ($m['gilde']['rang'] ?? 0) . ')'];
    if (isset($s['gold'])) $rows[] = ['Gold', sw_tk_gold((int) $s['gold'])];
    if (!empty($s['gespielt'])) $rows[] = ['Spielzeit', $dur($s['gespielt']) . (!empty($s['gespielt_stufe']) ? ', auf dieser Stufe ' . $dur($s['gespielt_stufe']) : '')];
    $con = [];
    if (isset($s['latenz'])) $con[] = (int) $s['latenz'] . ' ms Latenz';
    if (isset($s['sprache'])) $con[] = 'Client ' . (SW_TK_LOCALES[(int) $s['sprache']] ?? '#' . (int) $s['sprache']);
    if ($con) $rows[] = ['Verbindung', implode(' · ', $con)];
    $rows[] = ['Erfasst', wp_date('j. M Y, H:i:s', $ts)];
    return $rows;
}

/** Chatverlauf aus dem Client: Farb- und Link-Codes entfernen. */
function sw_tk_chat_clean(string $s): string {
    $s = (string) preg_replace('/\|c[0-9a-fA-F]{8}|\|r|\|H[^|]*\|h|\|h|\|T[^|]*\|t/', '', $s);
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return mb_check_encoding($s, 'UTF-8') ? trim($s) : trim(mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
}

// ---------------------------------------------------------------- Bot-Meldungen (lua_scripts/BotMeldungen.lua)
// Das Spiel sammelt Verdachtsfälle in acore_characters.sw_bot_meldung. Hier wird alle 5 Minuten entschieden:
// Beleidigung → KI-Urteil (ab Schwere 2 ein Ticket), Spam/Griefing → nach Regeln immer ein Ticket. Weitere Fälle desselben
// Täters landen 60 Minuten lang im offenen Ticket („gebündelt“). Geht kein Ticket (Tageslimit, kein Bot frei), kommt der Fall
// direkt als Aufgabe ins Arbeitsbrett (Status „aufgabe“, SW-646). Das Ticket legt ein Bot an, der dabei war (sonst ein Bot
// aus dem Gebiet): Zeile in gm_ticket + `.reload gm_tickets` (der Core hat keinen Befehl, Tickets anzulegen).
const SW_TK_BOT_ART = ['beleidigung' => 'Beleidigung', 'spam' => 'Spam', 'griefing' => 'Griefing'];
const SW_TK_KANAL = [1 => 'Allgemein', 2 => 'Handel', 22 => 'Lokale Verteidigung', 23 => 'Weltverteidigung', 26 => 'Suche nach Gruppe'];
const SW_TK_BOT_PRO_TAG = 20;
const SW_TK_BOT_BUENDEL = 3600;

function sw_tk_bots_on(): bool {
    return get_option('sw_tk_bots', 'an') !== 'aus';
}

function sw_tk_quelle(string $q, string $zeuge = ''): string {
    if (preg_match('/^kanal (-?\d+)$/', $q, $m)) return 'Kanal ' . (SW_TK_KANAL[(int) $m[1]] ?? ((int) $m[1] < 0 ? 'eigener Kanal' : '#' . $m[1]));
    return ['flüstern' => 'Flüstern' . ($zeuge !== '' ? ' an ' . $zeuge : ''), 'sagen' => 'Sagen', 'schreien' => 'Schreien', 'emote' => 'Emote',
        'gruppe' => 'Gruppenchat', 'gilde' => 'Gildenchat', 'kampf' => 'Kampf'][$q] ?? $q;
}

/** [ticket => [Zeilen aus sw_bot_meldung …]] mit Täter- und Zeugenangaben. */
function sw_tk_bot_rows(array $ids): array {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids || !sw_tk_table_exists('sw_bot_meldung')) return [];
    $n = sw_tk_n();
    $out = [];
    foreach (sw_tk_rows("SELECT m.*, c.level t_level, c.class t_class, c.online t_online, a.username t_konto, z.name z_name
            FROM {$n['char']}.sw_bot_meldung m
            JOIN {$n['char']}.gm_ticket gt ON gt.id = m.ticket AND m.ts >= gt.createTime - 86400 -- Nummer neu vergeben (SW-646): alte Meldungen nicht
            LEFT JOIN {$n['char']}.characters c ON c.guid = m.taeter_guid
            LEFT JOIN {$n['auth']}.account a ON a.id = c.account
            LEFT JOIN {$n['char']}.characters z ON z.guid = m.zeuge_guid AND m.zeuge_guid > 0
            WHERE m.ticket IN (" . implode(',', $ids) . ") AND m.status IN ('ticket', 'gebuendelt') ORDER BY m.id") as $r) {
        $out[(int) $r['ticket']][] = $r;
    }
    return $out;
}

function sw_tk_bot_head(array $rows): array {
    $r = $rows[0];
    $name = (string) $r['taeter_name'];
    return ['art' => SW_TK_BOT_ART[$r['art']] ?? $r['art'], 'anzahl' => count($rows),
        'taeter' => ['name' => $name, 'guid' => (int) $r['taeter_guid'], 'stufe' => (int) $r['t_level'], 'farbe' => sw_tk_class((int) $r['t_class'])[1],
            'online' => (bool) $r['t_online'], 'konto' => (string) ($r['t_konto'] ?? ''),
            'link' => $r['t_level'] !== null ? home_url('/charakter/' . rawurlencode($name) . '/') : '']];
}

function sw_tk_bot_view(array $rows): array {
    return array_map(function ($r) {
        $u = json_decode((string) $r['urteil'], true) ?: [];
        return ['zeit' => (int) $r['ts'], 'art' => SW_TK_BOT_ART[$r['art']] ?? $r['art'], 'quelle' => sw_tk_quelle((string) $r['quelle'], (string) ($r['z_name'] ?? '')),
            'text' => (string) $r['text'], 'kontext' => (string) $r['kontext'], 'zeuge' => (string) ($r['z_name'] ?? ''),
            'ki' => isset($u['schwere']) ? ['schwere' => (int) $u['schwere'], 'kategorie' => (string) ($u['kategorie'] ?? ''), 'grund' => (string) ($u['grund'] ?? '')] : null];
    }, $rows);
}

/** KI-Urteil zu einer Beleidigung: ['melden' => bool, 'schwere' => 0..3, 'kategorie' => …, 'grund' => …] oder WP_Error. */
function sw_tk_bot_urteil(array $r) {
    if (!function_exists('sw_z_openrouter')) return new WP_Error('sw_tk_ki', 'sw_z_openrouter fehlt');
    $system = 'Du hilfst der Spielleitung eines deutschen World-of-Warcraft-Servers (Rollenspiel, viele Mitspieler sind Bots). '
        . 'Entscheide, ob eine Chatnachricht eines Spielers ein Fall für die Spielleitung ist: Beleidigung oder Herabsetzung anderer, '
        . 'Belästigung, Drohung gegen echte Menschen, Hassrede (Rassismus, Homophobie, NS-Bezug), sexuelle Belästigung, Aufforderung zur Selbstverletzung. '
        . 'Kein Fall sind: Drohungen gegen Spielfiguren im Rollenspiel oder Kampf („Stirb, Ork!“), Spielbegriffe („der Boss stirbt“, „Opfergabe“), '
        . 'Fluchen ohne Ziel („verdammt“), Selbstironie, freundschaftliches Frotzeln ohne echte Herabsetzung, Zitate. '
        . 'Urteile streng nach dem Wortlaut und dem Verlauf; erfinde nichts. Antworte nur mit JSON.';
    $user = 'Wo: ' . sw_tk_quelle((string) $r['quelle'], (string) ($r['z_name'] ?? '')) . "\nSpieler: " . $r['taeter_name']
        . "\nNachricht: „" . mb_substr((string) $r['text'], 0, 600) . "“\n\nDie letzten Nachrichten dieses Spielers (älteste zuerst):\n"
        . mb_substr((string) $r['kontext'], 0, 2000)
        . "\n\nJSON mit genau diesen Feldern: {\"melden\": true oder false, \"schwere\": 0 bis 3 (0 harmlos, 1 grenzwertig, 2 klar unangemessen, "
        . "3 schwer: Drohung, Hassrede, sexuell), \"kategorie\": \"beleidigung|belaestigung|drohung|hassrede|sexuell|selbstverletzung|harmlos\", "
        . "\"grund\": \"ein kurzer sachlicher Satz für die Spielleitung, ohne den Wortlaut zu wiederholen\"}";
    $j = sw_z_openrouter(['model' => getenv('SW_LLM_OR_MODEL') ?: 'deepseek/deepseek-v4-flash', 'temperature' => 0, 'max_tokens' => 300,
        'reasoning' => ['enabled' => false], 'response_format' => ['type' => 'json_object'],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]], 60);
    if (is_wp_error($j)) return $j;
    $raw = trim((string) preg_replace('/^```(json)?|```$/i', '', trim((string) ($j['choices'][0]['message']['content'] ?? ''))));
    $d = json_decode($raw, true);
    if (!is_array($d) || !isset($d['schwere'])) return new WP_Error('sw_tk_ki', 'Antwort unbrauchbar: ' . mb_substr($raw, 0, 120));
    return ['melden' => !empty($d['melden']), 'schwere' => max(0, min(3, (int) $d['schwere'])),
        'kategorie' => sanitize_key((string) ($d['kategorie'] ?? '')), 'grund' => mb_substr(wp_strip_all_tags((string) ($d['grund'] ?? '')), 0, 240)];
}

/** Bot, der das Ticket anlegt: der Zeuge, sonst ein Bot im Gebiet, sonst irgendeiner – jeweils ohne eigenes offenes Ticket. */
function sw_tk_bot_zeuge(array $r): ?array {
    $n = sw_tk_n();
    $free = "NOT EXISTS (SELECT 1 FROM {$n['char']}.gm_ticket t WHERE t.playerGuid = c.guid AND t.type = 0)";
    $base = "SELECT c.guid, c.name, c.map, c.position_x x, c.position_y y, c.position_z z FROM {$n['char']}.characters c
        JOIN {$n['auth']}.account a ON a.id = c.account WHERE UPPER(a.username) LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL AND $free";
    $z = (int) $r['zeuge_guid'];
    if ($z && ($row = sw_tk_rows("$base AND c.guid = $z")[0] ?? null)) return $row;
    if ($row = sw_tk_rows("$base AND c.online = 1 AND c.zone = " . (int) $r['zone'] . ' ORDER BY RAND() LIMIT 1')[0] ?? null) return $row;
    return sw_tk_rows("$base AND c.online = 1 ORDER BY RAND() LIMIT 1")[0] ?? sw_tk_rows("$base ORDER BY RAND() LIMIT 1")[0] ?? null;
}

/** Ticket-Text, wie ihn GMs im Spiel und auf dem Brett sehen. */
function sw_tk_bot_text(array $r, string $grund, string $zeuge): string {
    $art = SW_TK_BOT_ART[$r['art']] ?? $r['art'];
    $t = '[Bot-Meldung] ' . $art . ' durch ' . $r['taeter_name'] . "\n";
    if ($r['art'] === 'griefing') return $t . $r['text'] . "\n" . $r['kontext'];
    if ($grund !== '') $t .= $grund . "\n";
    if ($r['art'] === 'spam') $t .= strtok((string) $r['kontext'], "\n") . ' – ';
    return $t . sw_tk_quelle((string) $r['quelle'], $zeuge) . ' um ' . wp_date('H:i', (int) $r['ts']) . ': „' . $r['text'] . '“';
}

/** Legt das Ticket an und lädt die Tickets im Worldserver neu. Gibt die Ticket-ID oder WP_Error zurück. */
function sw_tk_bot_ticket(array $r, string $grund) {
    $db = sw_tk_db();
    if (!$db) return new WP_Error('sw_tk_db', 'DB nicht erreichbar');
    $z = sw_tk_bot_zeuge($r);
    if (!$z) return new WP_Error('sw_tk_zeuge', 'kein Bot frei');
    $n = sw_tk_n();
    $text = sw_tk_clean(sw_tk_bot_text($r, $grund, (string) $z['name']), 2000, true);
    $esc = fn($s) => mysqli_real_escape_string($db, (string) $s);
    for ($try = 0; $try < 3; $try++) {
        $id = (int) (sw_tk_rows("SELECT COALESCE(MAX(id), 0) m FROM {$n['char']}.gm_ticket")[0]['m'] ?? 0) + 1;
        $ok = @mysqli_query($db, "INSERT INTO {$n['char']}.gm_ticket (id, type, playerGuid, name, description, createTime, mapId, posX, posY, posZ,
            lastModifiedTime, closedBy, assignedTo, comment, response, completed, escalated, viewed, needMoreHelp, resolvedBy)
            VALUES ($id, 0, " . (int) $z['guid'] . ", '" . $esc($z['name']) . "', '" . $esc($text) . "', UNIX_TIMESTAMP(), " . (int) $r['map'] . ', '
            . (float) $r['x'] . ', ' . (float) $r['y'] . ', ' . (float) $r['z'] . ", UNIX_TIMESTAMP(), 0, 0, '', '', 0, 0, 0, 0, 0)");
        if (!$ok) continue;
        [$sok, $res] = sw_tk_soap('reload gm_tickets');
        // Server aus (SOAP nicht erreichbar): Die Zeile steht in der Tabelle, der Server lädt sie beim nächsten Start.
        if (!$sok) {
            error_log('[sw-tickets] Bot-Ticket #' . $id . ' angelegt, Worldserver nicht erreichbar – wird beim Start geladen (' . $res . ')');
            return $id;
        }
        // Hat ein gleichzeitig geschriebenes Spieler-Ticket die Nummer überschrieben? Dann neu versuchen.
        $chk = sw_tk_rows("SELECT description FROM {$n['char']}.gm_ticket WHERE id = $id")[0]['description'] ?? null;
        if ($chk === $text) return $id;
    }
    return new WP_Error('sw_tk_insert', 'Ticket ließ sich nicht anlegen: ' . mysqli_error($db));
}

/**
 * SW-646: Kein Spiel-Ticket möglich (Tageslimit erreicht oder kein Bot frei) → der Fall kommt direkt als Aufgabe in den Eingang
 * des Arbeitsbretts. Gibt die Aufgaben-ID oder WP_Error zurück.
 */
function sw_tk_bot_aufgabe(array $r, ?array $urteil, string $warum) {
    if (!function_exists('sw_ag_create')) return new WP_Error('sw_tk_ag', 'Arbeitsbrett fehlt');
    $zeuge = (string) ($r['z_name'] ?? '');
    $text = sw_tk_bot_text($r, (string) ($urteil['grund'] ?? ''), $zeuge)
        . (!empty($urteil['schwere']) ? "\nKI: Schwere " . (int) $urteil['schwere'] . ' von 3' . (!empty($urteil['kategorie']) ? ' · ' . $urteil['kategorie'] : '') : '')
        . "\n\n(Kein Spiel-Ticket: $warum – Meldung " . (int) $r['id'] . ')';
    $kontext = ['ts' => (int) $r['ts'], 'meta' => null, 'ort' => ['map' => (int) $r['map'], 'x' => (float) $r['x'], 'y' => (float) $r['y'], 'z' => (float) $r['z']]];
    $x = sw_ag_create(['titel' => mb_substr('Bot-Meldung: ' . (SW_TK_BOT_ART[$r['art']] ?? $r['art']) . ' durch ' . $r['taeter_name'], 0, 120),
        'text' => sw_tk_clean($text, 4000, true), 'art' => 'aufgabe', 'bereich' => 'sonstiges', 'status' => 'eingang'], 'Spiel', [
        'quelle' => 'spiel', 'spieler' => $zeuge, 'kontext' => wp_json_encode($kontext, JSON_UNESCAPED_UNICODE), 'erstellt' => (int) $r['ts'],
        'log' => 'aus Bot-Meldung ' . (int) $r['id'] . ($zeuge !== '' ? ' von ' . $zeuge : '') . ' (' . $warum . ')',
    ]);
    return is_wp_error($x) ? $x : (int) $x['id'];
}

/** Verarbeitet neue Verdachtsfälle. Gibt Protokollzeilen zurück. */
function sw_tk_bot_takt(): array {
    $log = [];
    if (!sw_tk_db() || !sw_tk_table_exists('sw_bot_meldung')) return ['keine Tabelle sw_bot_meldung (BotMeldungen.lua noch nicht geladen?)'];
    if (!sw_sperre('tk_bot', 240)) return ['läuft schon'];   // SW-672: atomar
    try {
        $db = sw_tk_db();
        $n = sw_tk_n();
        $T = "{$n['char']}.sw_bot_meldung";
        $set = function (int $id, string $status, int $ticket = 0, ?array $urteil = null) use ($db, $T) {
            mysqli_query($db, "UPDATE $T SET status = '" . mysqli_real_escape_string($db, $status) . "', ticket = $ticket"
                . ($urteil !== null ? ", urteil = '" . mysqli_real_escape_string($db, (string) wp_json_encode($urteil, JSON_UNESCAPED_UNICODE)) . "'" : '')
                . " WHERE id = $id");
        };
        // Aufräumen: Verworfenes nach 30 Tagen, alles nach 90 Tagen
        mysqli_query($db, "DELETE FROM $T WHERE (status NOT IN ('ticket', 'gebuendelt', 'aufgabe') AND ts < UNIX_TIMESTAMP() - 30 * 86400) OR ts < UNIX_TIMESTAMP() - 90 * 86400");

        foreach (sw_tk_rows("SELECT m.*, z.name z_name FROM $T m LEFT JOIN {$n['char']}.characters z ON z.guid = m.zeuge_guid AND m.zeuge_guid > 0
                WHERE m.status = 'neu' ORDER BY m.id LIMIT 20") as $r) {
            $id = (int) $r['id'];
            $tag = 'Meldung ' . $id . ' (' . $r['art'] . ', ' . $r['taeter_name'] . ')';
            if (!sw_tk_bots_on()) { $set($id, 'aus'); $log[] = "$tag: Bot-Meldungen sind aus"; continue; }

            $urteil = null;
            if ($r['art'] === 'beleidigung') {
                $u = sw_tk_bot_urteil($r);
                if (is_wp_error($u)) {
                    if ((int) $r['ts'] < time() - DAY_IN_SECONDS) $set($id, 'fehler', 0, ['fehler' => $u->get_error_message()]);
                    $log[] = "$tag: KI-Fehler " . $u->get_error_message();
                    continue;
                }
                $urteil = $u;
                if (!$u['melden'] || $u['schwere'] < 2) { $set($id, 'harmlos', 0, $u); $log[] = "$tag: harmlos (Schwere {$u['schwere']})"; continue; }
            }

            // Schon ein offenes Bot-Ticket zu diesem Täter aus der letzten Stunde? Dann dazulegen.
            $open = sw_tk_rows("SELECT m.ticket FROM $T m JOIN {$n['char']}.gm_ticket t ON t.id = m.ticket AND t.type = 0
                WHERE m.taeter_guid = " . (int) $r['taeter_guid'] . " AND m.status = 'ticket' AND m.ts >= " . ((int) $r['ts'] - SW_TK_BOT_BUENDEL)
                . ' ORDER BY m.id DESC LIMIT 1')[0]['ticket'] ?? 0;
            if ($open) { $set($id, 'gebuendelt', (int) $open, $urteil); $log[] = "$tag: zu Ticket #$open gelegt"; continue; }
            // … oder eine Aufgabe ohne Spiel-Ticket (SW-646), die noch nicht erledigt ist? Dann als Kommentar dazu.
            foreach (sw_tk_rows("SELECT urteil FROM $T WHERE taeter_guid = " . (int) $r['taeter_guid'] . " AND status = 'aufgabe' AND ts >= "
                    . ((int) $r['ts'] - SW_TK_BOT_BUENDEL) . ' ORDER BY id DESC LIMIT 1') as $o) {
                $aid = (int) ((json_decode((string) $o['urteil'], true) ?: [])['aufgabe'] ?? 0);
                $ag = $aid && function_exists('sw_ag_row') ? sw_ag_row($aid) : null;
                if (!$ag || in_array((string) $ag['status'], ['erledigt', 'verworfen'], true) || !function_exists('sw_ag_comment')) break;
                $c = sw_ag_comment($aid, 'Weiterer Fall (Meldung ' . $id . '): ' . sw_tk_bot_text($r, (string) ($urteil['grund'] ?? ''), (string) ($r['z_name'] ?? '')), 'Spiel');
                if (is_wp_error($c)) break;
                $set($id, 'aufgabe', 0, ($urteil ?? []) + ['aufgabe' => $aid]);
                $log[] = "$tag: zu SW-$aid gelegt";
                continue 2;
            }

            $heute = (array) get_option('sw_tk_bot_heute', []);
            $d = wp_date('Y-m-d');
            if (($heute['tag'] ?? '') !== $d) $heute = ['tag' => $d, 'n' => 0];
            $warum = '';
            if ($heute['n'] >= SW_TK_BOT_PRO_TAG) $warum = 'Tageslimit von ' . SW_TK_BOT_PRO_TAG . ' Bot-Tickets erreicht';
            else {
                $tid = sw_tk_bot_ticket($r, (string) ($urteil['grund'] ?? ''));
                if (is_wp_error($tid) && $tid->get_error_code() === 'sw_tk_zeuge') $warum = 'kein Bot frei, der das Ticket anlegen kann';
                elseif (is_wp_error($tid)) { $log[] = "$tag: " . $tid->get_error_message(); continue; }
            }
            // SW-646: ohne Spiel-Ticket direkt ins Arbeitsbrett
            if ($warum !== '') {
                $aid = sw_tk_bot_aufgabe($r, $urteil, $warum);
                if (is_wp_error($aid)) {
                    if ($heute['n'] >= SW_TK_BOT_PRO_TAG) $set($id, 'limit', 0, $urteil); // sonst bleibt „neu“: nächster Takt versucht es wieder
                    $log[] = "$tag: $warum, Arbeitsbrett: " . $aid->get_error_message();
                    continue;
                }
                $set($id, 'aufgabe', 0, ($urteil ?? []) + ['aufgabe' => $aid]);
                $log[] = "$tag: $warum → SW-$aid";
                continue;
            }
            $heute['n']++;
            update_option('sw_tk_bot_heute', $heute, false);
            $set($id, 'ticket', $tid, $urteil);
            $log[] = "$tag: Ticket #$tid angelegt";
        }
    } finally {
        sw_sperre_frei('tk_bot');
    }
    return $log;
}

add_filter('cron_schedules', fn($s) => $s + ['sw_5min' => ['interval' => 300, 'display' => 'Alle 5 Minuten']]);
add_action('init', function () {
    if (!wp_next_scheduled('sw_tk_bot_takt')) wp_schedule_event(time() + 90, 'sw_5min', 'sw_tk_bot_takt');
});
add_action('sw_tk_bot_takt', function () {
    foreach (sw_tk_bot_takt() as $l) if (strpos($l, 'keine Tabelle') === false) error_log('[sw-tickets] ' . $l);
});
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('sw-tickets bots', function () {
        foreach (sw_tk_bot_takt() as $l) WP_CLI::log($l);
    });
}

// ---------------------------------------------------------------- REST
add_action('rest_api_init', function () {
    $perm = fn() => sw_tk_allowed();
    register_rest_route('sw-tk/v1', '/ticket/(?P<id>\d+)', ['methods' => 'GET', 'permission_callback' => $perm, 'callback' => function (WP_REST_Request $q) {
        $id = (int) $q['id'];
        $r = sw_tk_raw($id);
        if (!$r) return new WP_Error('sw_tk_404', 'Dieses Ticket gibt es nicht mehr.', ['status' => 404]);
        // Öffnet ein GM ein offenes Ticket zum ersten Mal, sieht der Spieler im Spiel „wurde gelesen“
        if (sw_tk_status($r) !== 'erledigt' && sw_tk_status($r) !== 'beantwortet' && !(int) $r['viewed']) {
            $a = sw_tk_aktion($id, 'gelesen', []);
            if (!empty($a['ticket'])) $r = sw_tk_raw($id) ?: $r;
        }
        $meta = sw_tk_meta_rows([$id], true)[$id] ?? null;
        $bot = sw_tk_bot_rows([$id])[$id] ?? null;
        $t = sw_tk_shape($r, $meta['meta'] ?? null, $bot);
        $t['erstellung'] = $meta ? sw_tk_meta_view($meta['meta'], (int) $meta['ts']) : [];
        $t['chat'] = $meta ? sw_tk_chat_clean((string) $meta['chat']) : '';
        $t['meldungen'] = $bot ? sw_tk_bot_view($bot) : [];
        $t['verlauf'] = sw_tk_verlauf($id);
        $t['gms'] = array_values(sw_tk_gm_chars());
        $t['ich'] = sw_tk_my_char();
        $t['admin'] = sw_tk_admin();
        $t['andere'] = array_map(fn($o) => ['id' => (int) $o['id'], 'status' => sw_tk_status($o), 'erstellt' => (int) $o['createTime'],
            'text' => mb_substr((string) $o['description'], 0, 120)], sw_tk_select('t.playerGuid = ' . (int) $r['playerGuid'] . ' AND t.id <> ' . $id, 't.id DESC', 10));
        $res = rest_ensure_response($t);
        $res->header('Cache-Control', 'no-store');
        return $res;
    }]);
    register_rest_route('sw-tk/v1', '/aktion', ['methods' => 'POST', 'permission_callback' => $perm, 'callback' => function (WP_REST_Request $q) {
        $aktion = sanitize_key((string) $q->get_param('aktion'));
        if ($aktion === 'als') {
            $g = (int) $q->get_param('an');
            if (!isset(sw_tk_gm_chars()[$g])) return new WP_Error('sw_tk_als', 'Unbekannter Charakter.', ['status' => 400]);
            update_user_meta(get_current_user_id(), 'sw_tk_char', $g);
            return ['ok' => true, 'meldung' => 'Du übernimmst Tickets jetzt als ' . sw_tk_gm_chars()[$g]['name'] . '.'];
        }
        $id = (int) $q->get_param('id');
        if ($id <= 0 || $aktion === 'gelesen') return new WP_Error('sw_tk_arg', 'Ungültige Anfrage.', ['status' => 400]);
        // Ein Ticket nach dem anderen (Befehlsfolgen wie „Antwort ersetzen“ dürfen sich nicht überholen)
        $lock = 'tk_' . $id;   // SW-672: atomar – vorher konnten sich zwei schnelle Befehle trotzdem überholen
        if (!sw_sperre($lock, 20)) return ['ok' => false, 'meldung' => 'Am Ticket wird gerade schon etwas geändert – gleich noch einmal versuchen.'];
        try {
            return sw_tk_aktion($id, $aktion, ['text' => (string) $q->get_param('text'), 'an' => (int) $q->get_param('an')]);
        } finally {
            sw_sperre_frei($lock);
        }
    }]);
});

// ---------------------------------------------------------------- Alte Seite /tickets/ (SW-646): Entwurf, Adresse leitet aufs Arbeitsbrett
add_action('init', function () {
    if (get_option('sw_tk_page') === '2') return;
    if (($p = get_page_by_path(SW_TK_PAGE, OBJECT, 'page')) && $p->post_status !== 'draft') {
        wp_update_post(['ID' => $p->ID, 'post_status' => 'draft']);
    }
    update_option('sw_tk_page', '2', false);
}, 25);

add_action('template_redirect', function () {
    $pfad = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
    if ($pfad !== SW_TK_PAGE) return;
    wp_safe_redirect(home_url('/aufgaben/'), 301);
    exit;
}, 1);
