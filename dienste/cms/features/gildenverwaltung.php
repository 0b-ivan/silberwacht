<?php
/**
 * Silberwacht – Funktion „gildenverwaltung“: Gilden auf der Website verwalten, Schatzmeister beauftragen.
 *
 *  - wp-admin → Website-Pflege → Gilden (Spielleitung): alle Gilden mit Mitgliedern, Rängen, Gildenlager, Wappen,
 *    Schatzmeister und Aufträgen; die Spielleitung darf alles (auch umbenennen, auflösen, Gold ändern).
 *  - Spielerbereich → Gilde: erscheint nur, wenn einer der eigenen Charaktere in einer Gilde ist. Was man darf,
 *    richtet sich nach dem Gildenrang (guild_rank.rights, Lagerfach-Rechte); der Gildenmeister darf alles außer
 *    Auflösen.
 *  - Auktionshaus-Seite: mit Schatzmeister in der Gilde gibt es den Gildenmodus – Lagerware „an Händler“ oder
 *    „über Auktionator“ verkaufen, Angebote für die Gilde kaufen, Kaufaufträge mit Höchstpreis, Händlerware kaufen.
 *
 * Woher/wohin: Gelesen wird direkt aus acore_characters (guild, guild_member, guild_rank, guild_bank_*). Geändert
 * wird NIE in diesen Tabellen – der Worldserver hält Gilden im Speicher. Die Website schreibt Befehle in
 * sw_gilde_befehl und Aufträge in sw_schatzmeister_auftrag; mod-playerbots (Patch 0020, SwGuildAdmin.cpp) liest
 * sie im World-Thread alle paar Sekunden, prüft die Rechte noch einmal und führt sie über die Guild-API aus. Die
 * Tabellen legt der Worldserver an (die Website darf keine Tabellen anlegen).
 */
defined('ABSPATH') || exit;

const SW_GV_RIGHTS = [
    0x1 => 'Gildenchat hören', 0x2 => 'Gildenchat sprechen', 0x4 => 'Offizierschat hören', 0x8 => 'Offizierschat sprechen',
    0x10 => 'Einladen', 0x20 => 'Entfernen', 0x80 => 'Befördern', 0x100 => 'Degradieren', 0x1000 => 'Nachricht des Tages',
    0x2000 => 'Öffentliche Notiz bearbeiten', 0x4000 => 'Offiziersnotiz lesen', 0x8000 => 'Offiziersnotiz bearbeiten',
    0x10000 => 'Gildeninfo ändern', 0x40000 => 'Reparatur aus der Gildenkasse', 0x80000 => 'Gold abheben (auch über den Schatzmeister)',
    0x100000 => 'Kalender-Ereignisse',
];
const SW_GV_ALL = 0x1DF1FF;
const SW_GV_R = ['invite' => 0x10, 'remove' => 0x20, 'promote' => 0x80, 'demote' => 0x100, 'motd' => 0x1000, 'epnote' => 0x2000,
    'viewoff' => 0x4000, 'eoffnote' => 0x8000, 'info' => 0x10000, 'gold' => 0x80000];
const SW_GV_TAB_COST = [100, 250, 500, 1000, 2500, 5000]; // Gold, wie im Spiel (GuildBankTabCost0–5)
// Heimatstädte des Schatzmeisters: Auktionshaus-Mitte (Karte, x, y) – Allianz, Horde, neutral
const SW_GV_HOME = ['A' => ['Sturmwind', 0, -8817.0, 659.0, 2], 'H' => ['Orgrimmar', 1, 1680.0, -4458.0, 6], 'N' => ['Beutebucht', 0, -14419.0, 430.0, 7]];
// Hauptstädte je Fraktion für Händlerware (Karte, x, y, Radius) – Klassik ohne Scherbenwelt
const SW_GV_CITIES = [
    'A' => [['Sturmwind', 0, -8830.0, 620.0, 600], ['Eisenschmiede', 0, -4900.0, -980.0, 450], ['Darnassus', 1, 9900.0, 2300.0, 600]],
    'H' => [['Orgrimmar', 1, 1650.0, -4400.0, 500], ['Unterstadt', 0, 1650.0, 240.0, 350], ['Donnerfels', 1, -1250.0, 100.0, 400]],
];
const SW_GV_ARTEN = ['verkauf_h' => 'An Händler verkaufen', 'verkauf_ah' => 'Über Auktionator verkaufen', 'kauf_ah' => 'Angebot kaufen',
    'kauf_auftrag' => 'Kaufauftrag mit Höchstpreis', 'kauf_h' => 'Beim Händler kaufen'];
const SW_GV_STATUS = ['offen' => 'wartet', 'unterwegs' => 'Schatzmeister ist unterwegs', 'laeuft' => 'läuft', 'erledigt' => 'erledigt',
    'fehler' => 'nicht geklappt', 'storniert' => 'storniert', 'abbruch' => 'wird abgebrochen', 'abgelaufen' => 'abgelaufen'];

// ---------------------------------------------------------------- Datenbank
function sw_gv_conn() {
    static $db = false;
    if ($db === false) {
        $db = function_exists('sw_lm_connect') ? (sw_lm_connect() ?: null) : null;
        if ($db) register_shutdown_function(function () use ($db) { @mysqli_close($db); });
    }
    return $db;
}
function sw_gv_q(string $sql): array {
    $db = sw_gv_conn();
    return $db ? sw_lm_rows($db, $sql) : [];
}
function sw_gv_x(string $sql): int {
    $db = sw_gv_conn();
    if (!$db || !@mysqli_query($db, $sql)) return 0;
    return (int) mysqli_insert_id($db) ?: max(1, (int) mysqli_affected_rows($db));
}
function sw_gv_e(string $s): string {
    $db = sw_gv_conn();
    return $db ? mysqli_real_escape_string($db, $s) : addslashes($s);
}
function sw_gv_n(): array { return sw_lm_db_names(); }

/** Tabellen da? (legt der Worldserver mit Patch 0020 an) */
function sw_gv_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        $n = sw_gv_n();
        $ok = (bool) sw_gv_q("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . "'" . sw_gv_e(trim($n['char'], '`')) . "' AND TABLE_NAME = 'sw_gilde_befehl'");
    }
    return $ok;
}

function sw_gv_team(int $race): string { return in_array($race, [1, 3, 4, 7, 11], true) ? 'A' : 'H'; }

// ---------------------------------------------------------------- Wer schaut?
/** Charaktere des angemeldeten Kontos (mit Gilde, falls vorhanden). */
function sw_gv_my_chars(): array {
    static $rows = null;
    if ($rows !== null) return $rows;
    $rows = [];
    if (!is_user_logged_in() || !sw_gv_conn()) return $rows;
    $n = sw_gv_n();
    $login = sw_gv_e(strtoupper(wp_get_current_user()->user_login));
    $rows = sw_gv_q("SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.account, m.guildid, m.`rank`, g.name AS gname
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        LEFT JOIN {$n['char']}.guild_member m ON m.guid = c.guid LEFT JOIN {$n['char']}.guild g ON g.guildid = m.guildid
        WHERE a.username = '$login' AND c.deleteDate IS NULL ORDER BY (m.guildid IS NULL), c.level DESC, c.name");
    return $rows;
}
function sw_gv_my_guild_chars(): array {
    return array_values(array_filter(sw_gv_my_chars(), fn($c) => (int) $c['guildid'] > 0));
}

// ---------------------------------------------------------------- Gilde laden
function sw_gv_guild(int $gid): ?array {
    if ($gid <= 0) return null;
    $n = sw_gv_n();
    $g = sw_gv_q("SELECT g.guildid, g.name, g.leaderguid, g.EmblemStyle, g.EmblemColor, g.BorderStyle, g.BorderColor, g.BackgroundColor,
        g.info, g.motd, g.createdate, g.BankMoney, l.name AS leader, l.class AS lclass, l.race AS lrace
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid WHERE g.guildid = $gid")[0] ?? null;
    if (!$g) return null;
    $g['ranks'] = [];
    foreach (sw_gv_q("SELECT rid, rname, rights, BankMoneyPerDay FROM {$n['char']}.guild_rank WHERE guildid = $gid ORDER BY rid") as $r) {
        $g['ranks'][(int) $r['rid']] = ['name' => (string) $r['rname'], 'rights' => (int) $r['rights'], 'money' => (int) $r['BankMoneyPerDay'], 'tabs' => []];
    }
    $g['tabs'] = [];
    foreach (sw_gv_q("SELECT TabId, TabName, TabIcon, TabText FROM {$n['char']}.guild_bank_tab WHERE guildid = $gid ORDER BY TabId") as $t) {
        $g['tabs'][(int) $t['TabId']] = ['name' => (string) $t['TabName'] ?: 'Fach ' . ((int) $t['TabId'] + 1), 'icon' => (string) $t['TabIcon'], 'text' => (string) $t['TabText']];
    }
    foreach (sw_gv_q("SELECT TabId, rid, gbright, SlotPerDay FROM {$n['char']}.guild_bank_right WHERE guildid = $gid") as $r) {
        if (isset($g['ranks'][(int) $r['rid']])) $g['ranks'][(int) $r['rid']]['tabs'][(int) $r['TabId']] = [(int) $r['gbright'], (int) $r['SlotPerDay']];
    }
    $g['members'] = sw_gv_q("SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.zone, c.logout_time, c.account, m.`rank`, m.pnote, m.offnote,
            (UPPER(a.username) LIKE 'RNDBOT%') AS is_bot
        FROM {$n['char']}.guild_member m JOIN {$n['char']}.characters c ON c.guid = m.guid JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE m.guildid = $gid ORDER BY m.`rank`, c.level DESC, c.name");
    $g['treasurer'] = null;
    if (sw_gv_ready()) {
        $t = sw_gv_q("SELECT s.guid, s.npc, s.seit, s.von_name, c.name, c.class, c.race, c.level, c.online, c.zone, c.account,
                (UPPER(a.username) LIKE 'RNDBOT%') AS is_bot
            FROM {$n['char']}.sw_schatzmeister s JOIN {$n['char']}.characters c ON c.guid = s.guid
            JOIN {$n['auth']}.account a ON a.id = c.account WHERE s.guildid = $gid")[0] ?? null;
        $g['treasurer'] = $t;
    }
    $g['trader'] = in_array($g['name'], ['Bank von Sturmwind', 'Zwergische Handelskammer', 'Gnomische Rechenmaschine', 'Basar von Orgrimmar', 'Goblin-Kartell'], true);
    $g['team'] = sw_gv_team((int) $g['lrace']);
    return $g;
}

function sw_gv_bank_items(int $gid): array {
    $n = sw_gv_n();
    return sw_gv_q("SELECT b.TabId, b.SlotId, ii.itemEntry, ii.count, t.Quality, t.SellPrice, t.BuyPrice, t.bonding, t.stackable,
            COALESCE(NULLIF(l.Name, ''), t.name) AS name, s.icon
        FROM {$n['char']}.guild_bank_item b JOIN {$n['char']}.item_instance ii ON ii.guid = b.item_guid
        JOIN {$n['world']}.item_template t ON t.entry = ii.itemEntry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = 'i' AND s.id = t.entry
        WHERE b.guildid = $gid ORDER BY b.TabId, b.SlotId");
}

function sw_gv_item(int $entry): ?array {
    if ($entry <= 0) return null;
    $n = sw_gv_n();
    return sw_gv_q("SELECT t.entry, t.Quality, t.SellPrice, t.BuyPrice, t.BuyCount, t.stackable, t.bonding,
            COALESCE(NULLIF(l.Name, ''), t.name) AS name, s.icon
        FROM {$n['world']}.item_template t LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = 'i' AND s.id = t.entry WHERE t.entry = $entry")[0] ?? null;
}

// ---------------------------------------------------------------- Rechte
/** Kontext des Handelnden: Spielleitung (admin) oder ein eigener Charakter in dieser Gilde. */
function sw_gv_kontext(array $g, ?array $char, bool $admin): array {
    $rank = $admin ? 0 : (int) ($char['rank'] ?? 99);
    $gm = $admin || ($char && ((int) $char['rank'] === 0 || (int) $char['guid'] === (int) $g['leaderguid']));
    $r = $g['ranks'][$rank] ?? ['rights' => 0, 'money' => 0, 'tabs' => []];
    return ['admin' => $admin, 'gm' => $gm, 'rank' => $rank, 'rights' => $gm ? SW_GV_ALL : (int) $r['rights'], 'money' => $gm ? -1 : (int) $r['money'],
        'tabs' => $r['tabs'], 'guid' => $admin ? 0 : (int) $char['guid'], 'name' => $admin ? 'Spielleitung' : (string) $char['name'],
        'konto' => $admin ? 0 : (int) $char['account'], 'leader' => $admin || ($char && (int) $char['guid'] === (int) $g['leaderguid']),
        'treasurer' => !$admin && $char && $g['treasurer'] && (int) $g['treasurer']['guid'] === (int) $char['guid'],
        'selbst' => $g['treasurer'] && !(int) $g['treasurer']['is_bot']];
}
function sw_gv_can(array $ctx, int $bit): bool { return $ctx['gm'] || ($ctx['rights'] & $bit) === $bit; }
function sw_gv_can_tab(array $ctx, int $tab): bool {
    if ($ctx['gm']) return true;
    [$r, $slots] = $ctx['tabs'][$tab] ?? [0, 0];
    return ($r & 1) && $slots !== 0;
}
function sw_gv_money_ok(array $ctx, int $copper): bool {
    return $ctx['money'] < 0 || $ctx['money'] === 0xFFFFFFFF || $copper <= $ctx['money'];
}

/** Viewer-Kontext für eine Gilde aus der Anfrage: admin=1 nur für manage_options, sonst ein eigener Charakter. */
function sw_gv_resolve(int $gid, int $charGuid, bool $wantAdmin): array {
    $g = sw_gv_guild($gid);
    if (!$g) return [null, null, 'Diese Gilde gibt es nicht.'];
    if ($wantAdmin) {
        if (!current_user_can('manage_options')) return [null, null, 'Nur für die Spielleitung.'];
        return [$g, sw_gv_kontext($g, null, true), ''];
    }
    foreach (sw_gv_my_guild_chars() as $c) {
        if ((int) $c['guildid'] === $gid && ($charGuid === 0 || (int) $c['guid'] === $charGuid)) return [$g, sw_gv_kontext($g, $c, false), ''];
    }
    return [null, null, 'Keiner deiner Charaktere ist in dieser Gilde.'];
}

// ---------------------------------------------------------------- Schreiben: Befehle und Aufträge
function sw_gv_cmd(array $ctx, int $gid, string $art, int $ziel = 0, int $wert = 0, string $text = ''): int {
    if (!sw_gv_ready()) return 0;
    $n = sw_gv_n();
    $text = (string) preg_replace('/[\x00-\x1F\x7F|]/u', ' ', $text);
    return sw_gv_x("INSERT INTO {$n['char']}.sw_gilde_befehl (guildid, art, ziel, wert, text, von_guid, von_konto, von_name, erstellt)
        VALUES ($gid, '" . sw_gv_e($art) . "', $ziel, $wert, '" . sw_gv_e(mb_substr($text, 0, 600)) . "', {$ctx['guid']}, {$ctx['konto']}, '"
        . sw_gv_e(mb_substr($ctx['admin'] ? 'Spielleitung (' . ($ctx['wer'] ?? wp_get_current_user()->user_login) . ')' : $ctx['name'], 0, 64)) . "', " . time() . ")");
}

/** Spawn-GUID des Auktionators bzw. Händlers nahe einer Stelle (für die Wege des Schatzmeisters). */
function sw_gv_npc_near(int $map, float $x, float $y, int $flag, int $entry = 0, float $radius = 400): int {
    $n = sw_gv_n();
    $join = $entry ? " JOIN {$n['world']}.npc_vendor v ON v.entry = t.entry AND v.item = $entry AND v.ExtendedCost = 0" : '';
    $r = sw_gv_q("SELECT c.guid, POW(c.position_x - ($x), 2) + POW(c.position_y - ($y), 2) AS d FROM {$n['world']}.creature c
        JOIN {$n['world']}.creature_template t ON t.entry = c.id $join
        WHERE c.map = $map AND (t.npcflag & $flag) = $flag AND POW(c.position_x - ($x), 2) + POW(c.position_y - ($y), 2) < " . ($radius * $radius)
        // keine Ereignis-Spawns und keine Stadtbürger/Wachen (9500000+, laufen per Stadtbuerger.lua/Wachdienst.lua umher)
        . " AND c.id NOT BETWEEN 9500000 AND 9599999 AND NOT EXISTS (SELECT 1 FROM {$n['world']}.game_event_creature e WHERE e.guid = c.guid)"
        . ($flag === 128 && !$entry ? ' AND (t.npcflag & 2097152) = 0' : '') . " ORDER BY d LIMIT 1");
    return (int) ($r[0]['guid'] ?? 0);
}

/** Händler einer Hauptstadt der Fraktion, der die Ware verkauft: [spawn, Stadt] oder [0, '']. */
function sw_gv_vendor_for(string $team, int $entry): array {
    foreach (SW_GV_CITIES[$team] ?? [] as [$city, $map, $x, $y, $rad]) {
        $s = sw_gv_npc_near($map, $x, $y, 128, $entry, $rad);
        if ($s) return [$s, $city];
    }
    return [0, ''];
}

function sw_gv_house_city(string $team, int $house): array {
    return $house === 7 ? SW_GV_HOME['N'] : SW_GV_HOME[$team];
}

/** Auftrag an den Schatzmeister prüfen und eintragen: [ok, Text/ID]. */
function sw_gv_order(array $g, array $ctx, array $in): array {
    if (!sw_gv_ready()) return [false, 'Die Gildenverwaltung wird nach dem nächsten Serverneustart freigeschaltet.'];
    $t = $g['treasurer'];
    if (!$t) return [false, 'Die Gilde hat noch keinen Schatzmeister.'];
    $art = (string) ($in['art'] ?? '');
    if (!isset(SW_GV_ARTEN[$art])) return [false, 'Unbekannter Auftrag.'];
    $team = sw_gv_team((int) $t['race']);
    $gid = (int) $g['guildid'];
    $n = sw_gv_n();
    $menge = max(1, min(5000, (int) ($in['menge'] ?? 1)));
    $fach = (int) ($in['fach'] ?? 0);
    $platz = isset($in['platz']) && $in['platz'] !== '' ? max(0, min(255, (int) $in['platz'])) : 255;
    $entry = (int) ($in['entry'] ?? 0);
    $haus = (int) ($in['haus'] ?? 0) === 7 ? 7 : SW_GV_HOME[$team][4];
    $f = ['art' => $art, 'entry' => $entry, 'menge' => $menge, 'fach' => $fach, 'platz' => $platz, 'preis' => 0, 'startgebot' => 0, 'dauer' => 24,
        'hoechst' => 0, 'auktion' => 0, 'haus' => 0, 'npc' => 0, 'ablauf' => 0];
    $buy = str_starts_with($art, 'kauf');
    if ($buy) {
        if (!sw_gv_can($ctx, SW_GV_R['gold'])) return [false, 'Dein Rang darf kein Gold aus der Gildenbank nehmen.'];
        if (!$g['tabs']) return [false, 'Die Gilde hat noch kein Lagerfach – dort legt der Schatzmeister die Ware ab.'];
        if (!isset($g['tabs'][$fach])) $f['fach'] = $fach = (int) array_key_first($g['tabs']);
    } else {
        if (!isset($g['tabs'][$fach])) return [false, 'Dieses Lagerfach gibt es nicht.'];
        if (!sw_gv_can_tab($ctx, $fach)) return [false, 'Dein Rang darf aus diesem Lagerfach nichts entnehmen.'];
        $have = 0;
        foreach (sw_gv_bank_items($gid) as $b) {
            if ((int) $b['TabId'] === $fach && (int) $b['itemEntry'] === $entry && ($platz === 255 || (int) $b['SlotId'] === $platz)) $have += (int) $b['count'];
        }
        if (!$have) return [false, 'Die Ware liegt nicht in diesem Lagerfach.'];
        $f['menge'] = $menge = min($menge, $have);
    }
    $it = $art === 'kauf_ah' ? null : sw_gv_item($entry);
    if ($art !== 'kauf_ah' && !$it) return [false, 'Unbekannte Ware.'];
    if (!$buy && (int) $it['bonding'] === 1) return [false, 'Seelengebundene Ware kann man nicht verkaufen.'];

    switch ($art) {
        case 'verkauf_h':
            if (!(int) $it['SellPrice']) return [false, 'Händler kaufen diese Ware nicht an.'];
            $h = SW_GV_HOME[$team];
            $f['npc'] = sw_gv_npc_near($h[1], $h[2], $h[3], 128);
            break;
        case 'verkauf_ah':
            $h = sw_gv_house_city($team, $haus);
            $f['haus'] = $haus;
            $f['npc'] = sw_gv_npc_near($h[1], $h[2], $h[3], 2097152);
            $f['preis'] = max(0, (int) ($in['preis'] ?? 0));
            $f['startgebot'] = max(0, (int) ($in['startgebot'] ?? 0));
            if ($f['startgebot'] && $f['preis'] && $f['startgebot'] > $f['preis']) $f['startgebot'] = $f['preis'];
            $f['dauer'] = in_array((int) ($in['dauer'] ?? 24), [12, 24, 48], true) ? (int) $in['dauer'] : 24;
            break;
        case 'kauf_ah':
            $aid = (int) ($in['auktion'] ?? 0);
            $a = sw_gv_q("SELECT ah.id, ah.houseid, ah.itemowner, ah.buyoutprice, ii.itemEntry, ii.count FROM {$n['char']}.auctionhouse ah
                JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ah.id = $aid")[0] ?? null;
            if (!$a) return [false, 'Das Angebot gibt es nicht mehr.'];
            if (!(int) $a['buyoutprice']) return [false, 'Dieses Angebot hat keinen Sofortkaufpreis.'];
            $house = (int) $a['houseid'];
            if ($house !== 7 && $house !== SW_GV_HOME[$team][4]) return [false, 'Das Angebot liegt im Auktionshaus der anderen Fraktion – dort kann euer Schatzmeister nicht kaufen.'];
            if ((int) $a['itemowner'] === (int) $t['guid']) return [false, 'Das ist ein Angebot eurer eigenen Gilde.'];
            $price = (int) $a['buyoutprice'];
            if ($price > (int) $g['BankMoney']) return [false, 'Die Gildenbank hat nicht genug Gold (' . wp_strip_all_tags(sw_p_money($price)) . ' nötig).'];
            if (!sw_gv_money_ok($ctx, $price)) return [false, 'Das ist mehr als das Tageslimit deines Rangs.'];
            $f['auktion'] = $aid;
            $f['entry'] = (int) $a['itemEntry'];
            $f['menge'] = (int) $a['count'];
            $f['hoechst'] = $price;
            $f['haus'] = $house;
            $h = sw_gv_house_city($team, $house);
            $f['npc'] = sw_gv_npc_near($h[1], $h[2], $h[3], 2097152);
            break;
        case 'kauf_auftrag':
            $f['hoechst'] = max(1, (int) ($in['hoechst'] ?? 0));
            if (!sw_gv_money_ok($ctx, $f['hoechst'] * $menge)) return [false, 'Höchstpreis × Menge liegt über dem Tageslimit deines Rangs.'];
            $tage = max(1, min(14, (int) ($in['tage'] ?? 7)));
            $f['ablauf'] = time() + $tage * DAY_IN_SECONDS;
            $f['haus'] = $haus;
            $h = sw_gv_house_city($team, $haus);
            $f['npc'] = sw_gv_npc_near($h[1], $h[2], $h[3], 2097152);
            break;
        case 'kauf_h':
            [$spawn, $city] = sw_gv_vendor_for($team, $entry);
            if (!$spawn) return [false, 'Kein Händler in euren Hauptstädten führt diese Ware.'];
            $cost = (int) $it['BuyPrice'] * (int) ceil($menge / max(1, (int) $it['BuyCount']));
            if ($cost > (int) $g['BankMoney']) return [false, 'Die Gildenbank hat nicht genug Gold (etwa ' . wp_strip_all_tags(sw_p_money($cost)) . ').'];
            if (!sw_gv_money_ok($ctx, $cost)) return [false, 'Das ist mehr als das Tageslimit deines Rangs.'];
            $f['npc'] = $spawn;
            $f['hoechst'] = (int) $it['BuyPrice'];
            break;
    }
    if (!$f['npc']) return [false, 'Der Schatzmeister findet in seiner Stadt keinen passenden NPC.'];
    $cols = implode(', ', array_keys($f));
    $vals = implode(', ', array_map(fn($v) => is_int($v) ? (string) $v : "'" . sw_gv_e((string) $v) . "'", array_values($f)));
    $id = sw_gv_x("INSERT INTO {$n['char']}.sw_schatzmeister_auftrag (guildid, $cols, status, von_guid, von_konto, von_name, erstellt, geaendert)
        VALUES ($gid, $vals, 'offen', {$ctx['guid']}, {$ctx['konto']}, '" . sw_gv_e(mb_substr($ctx['name'], 0, 64)) . "', " . time() . ', ' . time() . ')');
    return $id ? [true, $id] : [false, 'Der Auftrag ließ sich nicht speichern.'];
}

function sw_gv_orders(int $gid, int $limit = 40): array {
    if (!sw_gv_ready()) return [];
    $n = sw_gv_n();
    return sw_gv_q("SELECT o.*, COALESCE(NULLIF(l.Name, ''), t.name) AS iname, t.Quality, s.icon,
            (SELECT COUNT(*) FROM {$n['char']}.sw_schatzmeister_auktion a WHERE a.auftrag = o.id AND a.art = 'verkauf') AS auk_n,
            (SELECT COUNT(*) FROM {$n['char']}.sw_schatzmeister_auktion a WHERE a.auftrag = o.id AND a.status = 'verkauft') AS auk_verkauft,
            (SELECT COUNT(*) FROM {$n['char']}.sw_schatzmeister_auktion a WHERE a.auftrag = o.id AND a.status = 'laeuft') AS auk_laeuft
        FROM {$n['char']}.sw_schatzmeister_auftrag o LEFT JOIN {$n['world']}.item_template t ON t.entry = o.entry
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = 'i' AND s.id = t.entry
        WHERE o.guildid = $gid ORDER BY (o.status IN ('offen', 'unterwegs', 'laeuft', 'abbruch')) DESC, o.id DESC LIMIT $limit");
}

/** Auftrag stornieren (Auftraggeber, Gildenmeister, Spielleitung): [ok, Text]. */
function sw_gv_cancel(array $g, array $ctx, int $id): array {
    $n = sw_gv_n();
    $o = sw_gv_q("SELECT id, art, status, von_guid FROM {$n['char']}.sw_schatzmeister_auftrag WHERE id = $id AND guildid = " . (int) $g['guildid'])[0] ?? null;
    if (!$o) return [false, 'Diesen Auftrag gibt es nicht.'];
    if (!$ctx['gm'] && (int) $o['von_guid'] !== $ctx['guid']) return [false, 'Nur wer den Auftrag gab oder der Gildenmeister kann ihn zurückziehen.'];
    $st = (string) $o['status'];
    if (in_array($st, ['offen', 'unterwegs'], true) || ($st === 'laeuft' && $o['art'] === 'kauf_auftrag')) {
        sw_gv_x("UPDATE {$n['char']}.sw_schatzmeister_auftrag SET status = 'storniert', geaendert = " . time() . " WHERE id = $id AND status = '" . sw_gv_e($st) . "'");
        return [true, 'Auftrag zurückgezogen.'];
    }
    if ($st === 'laeuft' && $o['art'] === 'verkauf_ah') {
        sw_gv_x("UPDATE {$n['char']}.sw_schatzmeister_auftrag SET status = 'abbruch', geaendert = " . time() . " WHERE id = $id AND status = 'laeuft'");
        return [true, 'Der Schatzmeister holt die Ware beim nächsten Gang aus dem Auktionshaus zurück (Angebote ohne Gebot).'];
    }
    return [false, 'Dieser Auftrag ist schon abgeschlossen.'];
}

// ---------------------------------------------------------------- Formular-Annahme (admin-post) und REST
/** Ein Befehl aus der Website – Vorprüfung hier, endgültig prüft der Worldserver: [ok, Text, Befehls-ID]. */
function sw_gv_handle_cmd(array $g, array $ctx, array $in): array {
    if (!sw_gv_ready()) return [false, 'Die Gildenverwaltung wird nach dem nächsten Serverneustart freigeschaltet.', 0];
    $gid = (int) $g['guildid'];
    $art = (string) ($in['art'] ?? '');
    $ziel = (int) ($in['ziel'] ?? 0);
    $wert = (int) ($in['wert'] ?? 0);
    $text = trim(wp_unslash((string) ($in['text'] ?? '')));
    $members = array_column($g['members'], null, 'guid');
    $tm = $members[$ziel] ?? null;
    $gmOnly = ['rangname', 'rangrechte', 'rangtab', 'rang_neu', 'rang_weg', 'anfuehrer', 'schatzmeister', 'fach_neu', 'fach_info', 'wappen'];
    $adminOnly = ['umbenennen', 'aufloesen', 'gold'];
    if (in_array($art, $adminOnly, true) && !$ctx['admin']) return [false, 'Das darf nur die Spielleitung.', 0];
    if (in_array($art, $gmOnly, true) && !$ctx['gm']) return [false, 'Das darf nur der Gildenmeister.', 0];
    switch ($art) {
        case 'einladen':
            if (!sw_gv_can($ctx, SW_GV_R['invite'])) return [false, 'Dein Rang darf niemanden einladen.', 0];
            $name = ucfirst(mb_strtolower(preg_replace('/\s+/u', '', $text)));
            $n = sw_gv_n();
            $c = sw_gv_q("SELECT c.guid FROM {$n['char']}.characters c WHERE c.name = '" . sw_gv_e($name) . "' AND c.deleteDate IS NULL")[0] ?? null;
            if (!$c) return [false, "Einen Charakter „{$name}“ gibt es nicht.", 0];
            $ziel = (int) $c['guid'];
            $text = '';
            break;
        case 'entfernen':
            if (!$tm) return [false, 'Dieser Charakter ist nicht in der Gilde.', 0];
            if (!$ctx['gm'] && !(sw_gv_can($ctx, SW_GV_R['remove']) && (int) $tm['rank'] > $ctx['rank'])) return [false, 'Du kannst nur Mitglieder unter deinem Rang entfernen.', 0];
            break;
        case 'rang':
            if (!$tm) return [false, 'Dieser Charakter ist nicht in der Gilde.', 0];
            if (!$ctx['gm'] && ((int) $tm['rank'] <= $ctx['rank'] || $wert <= $ctx['rank'])) return [false, 'Du kannst nur Ränge unter deinem eigenen vergeben.', 0];
            break;
        case 'notiz':
            if (!$tm) return [false, 'Dieser Charakter ist nicht in der Gilde.', 0];
            if (!sw_gv_can($ctx, $wert === 1 ? SW_GV_R['eoffnote'] : SW_GV_R['epnote'])) return [false, 'Dafür fehlt deinem Rang das Recht.', 0];
            $text = mb_substr($text, 0, 31);
            break;
        case 'motd':
            if (!sw_gv_can($ctx, SW_GV_R['motd'])) return [false, 'Dafür fehlt deinem Rang das Recht.', 0];
            $text = mb_substr($text, 0, 127);
            break;
        case 'info':
            if (!sw_gv_can($ctx, SW_GV_R['info'])) return [false, 'Dafür fehlt deinem Rang das Recht.', 0];
            $text = mb_substr($text, 0, 500);
            break;
        case 'rangrechte':
            $bits = 0;
            foreach ((array) ($in['recht'] ?? []) as $b) $bits |= ((int) $b) & SW_GV_ALL;
            $gold = max(0, (int) round((float) str_replace(',', '.', (string) ($in['gold_tag'] ?? '0')) * 10000));
            $text = $bits . ';' . (!empty($in['gold_unbegrenzt']) ? 0xFFFFFFFF : $gold);
            break;
        case 'rangtab':
            $r = 0;
            foreach ((array) ($in['tabrecht'] ?? []) as $b) $r |= ((int) $b) & 7;
            $text = (int) ($in['fach'] ?? 0) . ';' . $r . ';' . max(0, min(1000, (int) ($in['slots'] ?? 0)));
            break;
        case 'anfuehrer':
            if (!$tm) return [false, 'Dieser Charakter ist nicht in der Gilde.', 0];
            if (!$ctx['leader']) return [false, 'Nur der Gildenmeister selbst kann sein Amt übergeben.', 0];
            break;
        case 'schatzmeister':
            if ($ziel) {
                if (!$tm) return [false, 'Dieser Charakter ist nicht in der Gilde.', 0];
                if (function_exists('sw_bo_is_wolf') && sw_bo_is_wolf((int) $tm['guid'], (int) $tm['race'])) return [false, $tm['name'] . ' ist ein Wolf der Beutebucht.', 0];
                $h = SW_GV_HOME[sw_gv_team((int) $tm['race'])];
                $wert = sw_gv_npc_near($h[1], $h[2], $h[3], 2097152);
            }
            break;
        case 'fach_neu':
            $tabs = count($g['tabs']);
            if ($tabs >= 6) return [false, 'Mehr als 6 Lagerfächer gehen nicht.', 0];
            if (!$ctx['admin'] && (int) $g['BankMoney'] < SW_GV_TAB_COST[$tabs] * 10000) return [false, 'Die Gildenbank hat nicht genug Gold (' . SW_GV_TAB_COST[$tabs] . ' g).', 0];
            break;
        case 'fach_info':
            $text = mb_substr(str_replace(';', ',', $text), 0, 15) . ';' . sanitize_text_field((string) ($in['icon'] ?? ''));
            break;
        case 'wappen':
            $text = implode(';', array_map(fn($k) => max(0, (int) ($in[$k] ?? 0)), ['st', 'cl', 'br', 'bc', 'bg']));
            if (!$ctx['admin'] && (int) $g['BankMoney'] < 100000) return [false, 'Die Gildenbank hat nicht genug Gold (10 g).', 0];
            break;
        case 'gold':
            $wert = (int) round((float) str_replace(',', '.', (string) ($in['gold'] ?? '0')) * 10000);
            break;
        case 'aufloesen':
            if ($text !== $g['name']) return [false, 'Zum Auflösen bitte den Gildennamen genau eintippen.', 0];
            break;
        case 'rangname': case 'rang_neu': case 'rang_weg': case 'umbenennen':
            break;
        default:
            return [false, 'Unbekannter Befehl.', 0];
    }
    $id = sw_gv_cmd($ctx, $gid, $art, $ziel, $wert, $text);
    // Spieler-Schatzmeister: auf Wunsch bekommt sein Rang Entnahmerecht in allen Lagerfächern (gilt für den ganzen Rang)
    if ($id && $art === 'schatzmeister' && $tm && !(int) $tm['is_bot'] && !empty($in['lagerrecht']) && (int) $tm['rank'] !== 0) {
        $rk = (int) $tm['rank'];
        foreach (array_keys($g['tabs']) as $tab) {
            [$r, $slots] = $g['ranks'][$rk]['tabs'][$tab] ?? [0, 0];
            $slots = $slots < 0 ? $slots : max($slots, 100);
            sw_gv_cmd($ctx, $gid, 'rangtab', 0, $rk, $tab . ';' . (((int) $r) | 3) . ';' . $slots);
        }
    }
    return $id ? [true, 'Wird im Spiel übernommen …', $id] : [false, 'Der Befehl ließ sich nicht speichern.', 0];
}

/** Spieler-Schatzmeister meldet einen Auftrag als selbst erledigt (Bot-Schatzmeister erledigen ihre im Spiel). */
function sw_gv_done(array $g, array $ctx, int $id, string $gold = ''): array {
    $n = sw_gv_n();
    $t = $g['treasurer'];
    if (!$t || (int) $t['is_bot']) return [false, 'Diese Aufträge erledigt der Bot-Schatzmeister im Spiel.'];
    if (!$ctx['treasurer'] && !$ctx['gm']) return [false, 'Als erledigt melden kann nur der Schatzmeister oder der Gildenmeister.'];
    $o = sw_gv_q("SELECT id, art, status FROM {$n['char']}.sw_schatzmeister_auftrag WHERE id = $id AND guildid = " . (int) $g['guildid'])[0] ?? null;
    if (!$o) return [false, 'Diesen Auftrag gibt es nicht.'];
    $st = (string) $o['status'];
    if (!in_array($st, ['offen', 'unterwegs'], true) && !($st === 'laeuft' && $o['art'] === 'kauf_auftrag')) return [false, 'Dieser Auftrag läuft schon im Spiel oder ist abgeschlossen.'];
    $betrag = max(0, (int) round((float) str_replace(',', '.', trim($gold)) * 10000));
    $col = in_array($o['art'], ['verkauf_ah', 'verkauf_h'], true) ? 'erloes' : 'kosten';
    $who = $ctx['treasurer'] ? $ctx['name'] : $t['name'];
    sw_gv_x("UPDATE {$n['char']}.sw_schatzmeister_auftrag SET status = 'erledigt', erledigt_menge = menge, geaendert = " . time()
        . ($betrag ? ", $col = $betrag" : '') . ", meldung = '" . sw_gv_e(mb_substr('Von ' . $who . ' selbst erledigt' . ($ctx['treasurer'] ? '.' : ' (gemeldet vom Gildenmeister ' . $ctx['name'] . ').'), 0, 250))
        . "' WHERE id = $id AND status = '" . sw_gv_e($st) . "'");
    return [true, 'Auftrag als erledigt gemeldet.'];
}

add_action('admin_post_sw_gv', function () {
    check_admin_referer('sw_gv');
    $back = wp_get_referer() ?: admin_url('admin.php?page=sw-gilde');
    $back = remove_query_arg(['gv_ok', 'gv_err', 'gv_befehl'], $back);
    [$g, $ctx, $err] = sw_gv_resolve((int) ($_POST['gilde'] ?? 0), (int) ($_POST['char'] ?? 0), !empty($_POST['admin']));
    if (!$g) { wp_safe_redirect(add_query_arg('gv_err', rawurlencode($err), $back)); exit; }
    $op = (string) ($_POST['op'] ?? 'befehl');
    if ($op === 'storno') {
        [$ok, $msg] = sw_gv_cancel($g, $ctx, (int) ($_POST['auftrag'] ?? 0));
        wp_safe_redirect(add_query_arg($ok ? 'gv_ok' : 'gv_err', rawurlencode($msg), $back)); exit;
    }
    if ($op === 'erledigt') {
        [$ok, $msg] = sw_gv_done($g, $ctx, (int) ($_POST['auftrag'] ?? 0), (string) ($_POST['betrag'] ?? ''));
        wp_safe_redirect(add_query_arg($ok ? 'gv_ok' : 'gv_err', rawurlencode($msg), $back)); exit;
    }
    if ($op === 'auftrag') {
        [$ok, $msg] = sw_gv_order($g, $ctx, wp_unslash($_POST));
        wp_safe_redirect(add_query_arg($ok ? 'gv_ok' : 'gv_err', rawurlencode($ok ? 'Auftrag an den Schatzmeister erteilt.' : $msg), $back)); exit;
    }
    [$ok, $msg, $id] = sw_gv_handle_cmd($g, $ctx, $_POST);
    wp_safe_redirect(add_query_arg($ok ? ['gv_befehl' => $id] : ['gv_err' => rawurlencode($msg)], $back));
    exit;
});

add_action('rest_api_init', function () {
    $ns = 'sw-gilde/v1';
    $logged = fn() => is_user_logged_in();
    register_rest_route($ns, '/befehl/(?P<id>\d+)', ['methods' => 'GET', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        $n = sw_gv_n();
        $r = sw_gv_ready() ? (sw_gv_q("SELECT id, guildid, status, ergebnis, von_konto FROM {$n['char']}.sw_gilde_befehl WHERE id = " . (int) $q['id'])[0] ?? null) : null;
        if (!$r) return new WP_Error('sw_gv', 'unbekannt', ['status' => 404]);
        $mine = current_user_can('manage_options') || in_array((int) $r['guildid'], array_map('intval', array_column(sw_gv_my_guild_chars(), 'guildid')), true);
        if (!$mine) return new WP_Error('sw_gv', 'nicht erlaubt', ['status' => 403]);
        return ['status' => $r['status'], 'ergebnis' => $r['ergebnis']];
    }]);
    // Gildenmodus der Auktionshaus-Seite
    register_rest_route($ns, '/lager', ['methods' => 'GET', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        $team = $g['treasurer'] ? sw_gv_team((int) $g['treasurer']['race']) : $g['team'];
        $items = sw_gv_bank_items((int) $g['guildid']);
        $market = sw_gv_market(array_unique(array_map(fn($b) => (int) $b['itemEntry'], $items)), SW_GV_HOME[$team][4]);
        return ['tabs' => array_map(fn($id, $t) => ['id' => $id, 'name' => $t['name'], 'darf' => sw_gv_can_tab($ctx, $id)], array_keys($g['tabs']), $g['tabs']),
            'gold' => (int) $g['BankMoney'],
            'items' => array_map(fn($b) => ['fach' => (int) $b['TabId'], 'platz' => (int) $b['SlotId'], 'entry' => (int) $b['itemEntry'], 'count' => (int) $b['count'],
                'name' => $b['name'], 'quality' => (int) $b['Quality'], 'sell' => (int) $b['SellPrice'], 'bound' => (int) $b['bonding'] === 1,
                'icon' => $b['icon'] ? home_url('/kacheln/icons/' . strtolower($b['icon']) . '.webp') : '', 'markt' => $market[(int) $b['itemEntry']] ?? null], $items)];
    }]);
    register_rest_route($ns, '/ware', ['methods' => 'GET', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        $s = trim((string) $q['q']);
        if (mb_strlen($s) < 2) return ['items' => []];
        $n = sw_gv_n();
        $like = sw_gv_e('%' . addcslashes($s, '%_') . '%');
        $team = $g['treasurer'] ? sw_gv_team((int) $g['treasurer']['race']) : $g['team'];
        $rows = sw_gv_q("SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality, t.BuyPrice, t.BuyCount, t.SellPrice, s.icon
            FROM {$n['world']}.item_template t LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
            LEFT JOIN {$n['world']}.sw_wdb_seite s ON s.typ = 'i' AND s.id = t.entry
            WHERE (l.Name LIKE '$like' OR t.name LIKE '$like') AND t.bonding <> 1 AND t.ItemLevel <= 90
            ORDER BY (COALESCE(NULLIF(l.Name, ''), t.name) = '" . sw_gv_e($s) . "') DESC, CHAR_LENGTH(COALESCE(NULLIF(l.Name, ''), t.name)), t.entry LIMIT 15");
        $market = sw_gv_market(array_map(fn($r) => (int) $r['entry'], $rows), SW_GV_HOME[$team][4]);
        return ['items' => array_map(function ($r) use ($team, $market) {
            [$spawn, $city] = sw_gv_vendor_for($team, (int) $r['entry']);
            return ['entry' => (int) $r['entry'], 'name' => $r['name'], 'quality' => (int) $r['Quality'],
                'icon' => $r['icon'] ? home_url('/kacheln/icons/' . strtolower($r['icon']) . '.webp') : '',
                'haendler' => $spawn ? ['stadt' => $city, 'preis' => (int) $r['BuyPrice'], 'je' => max(1, (int) $r['BuyCount'])] : null,
                'markt' => $market[(int) $r['entry']] ?? null];
        }, $rows)];
    }]);
    register_rest_route($ns, '/auftrag', ['methods' => 'POST', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        [$ok, $msg] = sw_gv_order($g, $ctx, $q->get_params());
        return $ok ? ['ok' => true, 'id' => $msg, 'text' => 'Auftrag erteilt – ' . $g['treasurer']['name'] . ' kümmert sich darum.'] : ['ok' => false, 'text' => $msg];
    }]);
    register_rest_route($ns, '/auftraege', ['methods' => 'GET', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        return ['items' => array_map(fn($o) => sw_gv_order_json($o, $ctx), sw_gv_orders((int) $g['guildid'], 30))];
    }]);
    register_rest_route($ns, '/storno', ['methods' => 'POST', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        [$ok, $msg] = sw_gv_cancel($g, $ctx, (int) $q['id']);
        return ['ok' => $ok, 'text' => $msg];
    }]);
    register_rest_route($ns, '/erledigt', ['methods' => 'POST', 'permission_callback' => $logged, 'callback' => function (WP_REST_Request $q) {
        [$g, $ctx, $err] = sw_gv_resolve((int) $q['gilde'], (int) $q['char'], false);
        if (!$g) return new WP_Error('sw_gv', $err, ['status' => 403]);
        [$ok, $msg] = sw_gv_done($g, $ctx, (int) $q['id'], (string) $q['betrag']);
        return ['ok' => $ok, 'text' => $msg];
    }]);
});

function sw_gv_order_json(array $o, array $ctx): array {
    $open = in_array($o['status'], ['offen', 'unterwegs'], true) || ($o['status'] === 'laeuft' && in_array($o['art'], ['kauf_auftrag', 'verkauf_ah'], true));
    return ['id' => (int) $o['id'], 'art' => $o['art'], 'artText' => SW_GV_ARTEN[$o['art']] ?? $o['art'], 'status' => $o['status'],
        'statusText' => SW_GV_STATUS[$o['status']] ?? $o['status'], 'meldung' => $o['meldung'], 'name' => $o['iname'] ?: 'Ware ' . $o['entry'],
        'entry' => (int) $o['entry'], 'quality' => (int) $o['Quality'], 'menge' => (int) $o['menge'], 'done' => (int) $o['erledigt_menge'],
        'erloes' => (int) $o['erloes'], 'kosten' => (int) $o['kosten'], 'preis' => (int) $o['preis'], 'hoechst' => (int) $o['hoechst'],
        'von' => $o['von_name'], 'zeit' => (int) $o['erstellt'], 'verkauft' => (int) $o['auk_verkauft'], 'imAH' => (int) $o['auk_laeuft'],
        'storno' => $open && ($ctx['gm'] || (int) $o['von_guid'] === $ctx['guid']),
        'erledigt' => !empty($ctx['selbst']) && ($ctx['treasurer'] || $ctx['gm'])
            && (in_array($o['status'], ['offen', 'unterwegs'], true) || ($o['status'] === 'laeuft' && $o['art'] === 'kauf_auftrag'))];
}

/** Marktlage je Ware in einem Haus: Angebote, billigstes und mittleres Angebot je Stück (Sofortkauf). */
function sw_gv_market(array $entries, int $house): array {
    $entries = array_values(array_filter(array_map('intval', $entries)));
    if (!$entries) return [];
    $n = sw_gv_n();
    $out = [];
    $rows = sw_gv_q("SELECT ii.itemEntry AS e, FLOOR(ah.buyoutprice / GREATEST(ii.count, 1)) AS u FROM {$n['char']}.auctionhouse ah
        JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ah.houseid = $house AND ah.buyoutprice > 0 AND ii.itemEntry IN ("
        . implode(',', array_slice($entries, 0, 300)) . ") ORDER BY e, u");
    $by = [];
    foreach ($rows as $r) $by[(int) $r['e']][] = (int) $r['u'];
    foreach ($by as $e => $u) $out[$e] = ['n' => count($u), 'min' => $u[0], 'median' => $u[intdiv(count($u), 2)]];
    return $out;
}

// ---------------------------------------------------------------- Darstellung (wp-admin)
function sw_gv_money(int $c): string { return function_exists('sw_p_money') ? sw_p_money($c) : number_format_i18n($c / 10000, 2) . ' g'; }

function sw_gv_form(array $g, array $ctx, string $art, string $inner, string $btn, string $class = '', string $confirm = ''): string {
    return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="sw-gv-inline ' . esc_attr($class) . '"'
        . ($confirm !== '' ? ' data-gv-confirm="' . esc_attr($confirm) . '"' : '') . '>'
        . wp_nonce_field('sw_gv', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="sw_gv"><input type="hidden" name="gilde" value="' . (int) $g['guildid'] . '">'
        . '<input type="hidden" name="char" value="' . (int) $ctx['guid'] . '">' . ($ctx['admin'] ? '<input type="hidden" name="admin" value="1">' : '')
        . ($art !== '' ? '<input type="hidden" name="art" value="' . esc_attr($art) . '">' : '') . $inner
        . '<button type="submit" class="button' . (str_contains($class, 'primary') ? ' button-primary' : '') . '">' . esc_html($btn) . '</button></form>';
}

/** Wappen als kleiner Schild: Hintergrundfarbe, Randfarbe, Symbol-Nummer (Farben aus den Client-Tabellen GuildColor*.dbc). */
function sw_gv_emblem(array $g, int $size = 56): string {
    // GuildColorBackground.dbc (51) – Näherung der Client-Farben, reihum
    $bg = ['#ffff00', '#ffb300', '#ff6200', '#ff2500', '#ff0000', '#ff0062', '#ff00b3', '#f700ff', '#b300ff', '#6a00ff', '#0000ff', '#006aff',
        '#00b3ff', '#00ffff', '#00ffb3', '#00ff6a', '#00ff00', '#62ff00', '#b3ff00', '#ffff7f', '#ffd27f', '#ffaa7f', '#ff8a7f', '#ff7f7f',
        '#ff7fb3', '#ff7fd9', '#f77fff', '#d27fff', '#ab7fff', '#7f7fff', '#7fabff', '#7fd2ff', '#7fffff', '#7fffd2', '#7fffab', '#7fff7f',
        '#abff7f', '#d2ff7f', '#7f7f00', '#7f5900', '#7f3100', '#7f1200', '#7f0000', '#7f0031', '#7f0059', '#7b007f', '#59007f', '#35007f',
        '#00007f', '#00357f', '#00597f'];
    $c17 = ['#ffbd00', '#ff7f00', '#ff3d00', '#ff0000', '#ff0062', '#d900ff', '#7f00ff', '#003dff', '#007fff', '#00d9ff', '#00ff7f', '#00ff00',
        '#7fff00', '#ffffff', '#7f7f7f', '#000000', '#4d2600'];
    $b = $bg[(int) $g['BackgroundColor']] ?? '#555';
    $r = $c17[(int) $g['BorderColor']] ?? '#999';
    $e = $c17[(int) $g['EmblemColor']] ?? '#fff';
    $tip = 'Wappen: Symbol ' . (int) $g['EmblemStyle'] . ', Rand ' . (int) $g['BorderStyle'] . ', Hintergrund ' . (int) $g['BackgroundColor'];
    return '<svg class="sw-gv-emblem" width="' . $size . '" height="' . round($size * 1.15) . '" viewBox="0 0 40 46" role="img" aria-label="' . esc_attr($tip) . '"><title>'
        . esc_html($tip) . '</title><path d="M3 3h34v20c0 11-8 18-17 21C11 41 3 34 3 23z" fill="' . esc_attr($b) . '" stroke="' . esc_attr($r) . '" stroke-width="3"/>'
        . '<text x="20" y="27" text-anchor="middle" font-size="13" font-weight="700" fill="' . esc_attr($e) . '" stroke="#000" stroke-width=".6">'
        . (int) $g['EmblemStyle'] . '</text></svg>';
}

function sw_gv_page(array $g, array $ctx, string $base, string $tab): string {
    $tabs = ['uebersicht' => 'Übersicht', 'mitglieder' => 'Mitglieder', 'lager' => 'Gildenlager', 'schatzmeister' => 'Schatzmeister', 'verlauf' => 'Verlauf'];
    if ($ctx['gm']) $tabs = array_slice($tabs, 0, 2, true) + ['raenge' => 'Ränge & Rechte'] + array_slice($tabs, 2, null, true);
    if (!isset($tabs[$tab])) $tab = 'uebersicht';
    $h = '<div class="sw-gv">';
    if (!sw_gv_ready()) {
        $h .= '<div class="notice notice-warning inline"><p>Die Gildenverwaltung ist eingebaut, wird aber erst nach dem nächsten Neustart des Spielservers aktiv. Bis dahin kannst du alles ansehen.</p></div>';
    }
    if (isset($_GET['gv_ok'])) $h .= '<div class="notice notice-success inline"><p>' . esc_html(wp_unslash(rawurldecode((string) $_GET['gv_ok']))) . '</p></div>';
    if (isset($_GET['gv_err'])) $h .= '<div class="notice notice-error inline"><p>' . esc_html(wp_unslash(rawurldecode((string) $_GET['gv_err']))) . '</p></div>';
    if (isset($_GET['gv_befehl'])) {
        $h .= '<div class="notice notice-info inline" data-gv-befehl="' . (int) $_GET['gv_befehl'] . '" data-gv-rest="' . esc_url(rest_url('sw-gilde/v1/befehl/')) . '"><p>Wird im Spiel übernommen …</p></div>';
    }
    $h .= '<div class="sw-gv-head">' . sw_gv_emblem($g) . '<div><h2>&lt;' . esc_html($g['name']) . '&gt;' . ($g['trader'] ? ' <span class="sw-gv-tag">Handelsgilde der Wölfe</span>' : '') . '</h2><p>'
        . count($g['members']) . ' Mitglieder · Gildenmeister ' . ($g['leader'] ? sw_p_class_span((int) $g['lclass'], $g['leader']) : '–')
        . ' · Gildenbank ' . sw_gv_money((int) $g['BankMoney']) . ' · ' . count($g['tabs']) . ' Lagerfächer'
        . ($g['treasurer'] ? ' · Schatzmeister ' . sw_p_class_span((int) $g['treasurer']['class'], $g['treasurer']['name']) : '') . '</p>'
        . '<p class="description">' . ($ctx['admin'] ? 'Du handelst als <strong>Spielleitung</strong> – alle Rechte.' : 'Du handelst als <strong>' . esc_html($ctx['name'])
            . '</strong>, Rang „' . esc_html($g['ranks'][$ctx['rank']]['name'] ?? '?') . '“' . ($ctx['gm'] ? ' – als Gildenmeister darfst du alles außer Auflösen.' : '.')) . '</p></div></div>';
    $h .= '<nav class="nav-tab-wrapper">';
    foreach ($tabs as $k => $label) $h .= '<a class="nav-tab' . ($k === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(add_query_arg('tab', $k, $base)) . '">' . esc_html($label) . '</a>';
    $h .= '</nav><div class="sw-gv-body">';
    $h .= match ($tab) {
        'mitglieder' => sw_gv_tab_members($g, $ctx),
        'raenge' => sw_gv_tab_ranks($g, $ctx),
        'lager' => sw_gv_tab_bank($g, $ctx),
        'schatzmeister' => sw_gv_tab_treasurer($g, $ctx),
        'verlauf' => sw_gv_tab_log($g, $ctx),
        default => sw_gv_tab_overview($g, $ctx),
    };
    return $h . '</div></div>';
}

function sw_gv_tab_overview(array $g, array $ctx): string {
    $motd = trim((string) $g['motd']);
    $h = '<div class="sw-gv-cols"><section><h3>Nachricht des Tages</h3>';
    if (sw_gv_can($ctx, SW_GV_R['motd'])) {
        $h .= sw_gv_form($g, $ctx, 'motd', '<input type="text" class="large-text" name="text" maxlength="127" value="' . esc_attr($motd === 'No message set.' ? '' : $motd) . '">', 'Speichern');
    } else {
        $h .= '<p class="sw-gv-quote">' . esc_html($motd !== '' && $motd !== 'No message set.' ? $motd : '–') . '</p>';
    }
    $h .= '<h3>Gildeninformation</h3>';
    if (sw_gv_can($ctx, SW_GV_R['info'])) {
        $h .= sw_gv_form($g, $ctx, 'info', '<textarea name="text" rows="5" class="large-text" maxlength="500">' . esc_textarea((string) $g['info']) . '</textarea>', 'Speichern');
    } else {
        $h .= '<p>' . nl2br(esc_html((string) $g['info'] ?: '–')) . '</p>';
    }
    $h .= '</section><section><h3>Deine Rechte</h3><ul class="sw-gv-rights">';
    foreach (SW_GV_RIGHTS as $bit => $label) {
        $h .= '<li class="' . (sw_gv_can($ctx, $bit) ? 'yes' : 'no') . '">' . esc_html($label) . '</li>';
    }
    $h .= '</ul>';
    if ($ctx['money'] > 0 && $ctx['money'] !== 0xFFFFFFFF) $h .= '<p>Gold je Tag: ' . sw_gv_money($ctx['money']) . '</p>';
    $h .= '</section></div>';
    if ($ctx['gm']) {
        $h .= '<h3>Wappen</h3><p class="description">Symbol 0–193 (dazu die eigenen Wappen 1, 48, 98, 109 der Handelsgilden), Farben 0–16, Rand 0–5, Hintergrund 0–50.'
            . ($ctx['admin'] ? '' : ' Kostet wie beim Wappenrock-Händler 10 Gold aus der Gildenbank.') . '</p>';
        $f = fn($k, $label, $v, $max) => '<label>' . esc_html($label) . ' <input type="number" name="' . $k . '" min="0" max="' . $max . '" value="' . (int) $v . '" class="small-text"></label> ';
        $h .= sw_gv_form($g, $ctx, 'wappen', $f('st', 'Symbol', $g['EmblemStyle'], 255) . $f('cl', 'Farbe', $g['EmblemColor'], 16) . $f('br', 'Rand', $g['BorderStyle'], 7)
            . $f('bc', 'Randfarbe', $g['BorderColor'], 16) . $f('bg', 'Hintergrund', $g['BackgroundColor'], 50), 'Wappen speichern');
    }
    if ($ctx['admin']) {
        $h .= '<h3>Spielleitung</h3><div class="sw-gv-admin">';
        $h .= sw_gv_form($g, $ctx, 'umbenennen', '<input type="text" name="text" maxlength="24" placeholder="Neuer Name">', 'Umbenennen');
        $h .= sw_gv_form($g, $ctx, 'gold', '<input type="text" name="gold" class="small-text" placeholder="± Gold"> ', 'Gildenbank ändern', '', 'Gold der Gildenbank wirklich ändern?');
        if (!$g['trader']) {
            $h .= sw_gv_form($g, $ctx, 'aufloesen', '<input type="text" name="text" placeholder="Gildenname zur Bestätigung">', 'Gilde auflösen', 'sw-gv-danger',
                'Die Gilde wird aufgelöst, das Gildenlager geht verloren. Wirklich?');
        }
        $h .= '</div>';
    }
    return $h;
}

function sw_gv_tab_members(array $g, array $ctx): string {
    $rankOpts = function (int $cur) use ($g, $ctx) {
        $o = '';
        foreach ($g['ranks'] as $rid => $r) {
            if ($rid === 0) continue;
            if (!$ctx['gm'] && $rid <= $ctx['rank']) continue;
            $o .= '<option value="' . $rid . '"' . selected($rid, $cur, false) . '>' . esc_html($r['name']) . '</option>';
        }
        return $o;
    };
    $h = '';
    if (sw_gv_can($ctx, SW_GV_R['invite'])) {
        $h .= '<div class="sw-gv-box"><h3>Einladen</h3><p class="description">Bots (Random-Bots ohne Gilde) und deine eigenen Charaktere nimmt die Website direkt auf. Echte Spieler lädst du im Spiel ein (<code>/ginvite Name</code>) – sie sollen selbst zustimmen.</p>'
            . sw_gv_form($g, $ctx, 'einladen', '<input type="text" name="text" placeholder="Charaktername" required> ', 'Einladen', 'primary') . '</div>';
    }
    $viewOff = sw_gv_can($ctx, SW_GV_R['viewoff']);
    $h .= '<table class="widefat striped sw-gv-table"><thead><tr><th>Name</th><th>Stufe</th><th>Rang</th><th>Notiz</th>' . ($viewOff ? '<th>Offiziersnotiz</th>' : '')
        . '<th>Status</th><th></th></tr></thead><tbody>';
    $tre = (int) ($g['treasurer']['guid'] ?? 0);
    foreach ($g['members'] as $m) {
        $guid = (int) $m['guid'];
        $rank = (int) $m['rank'];
        $isLeader = $guid === (int) $g['leaderguid'];
        $below = $ctx['gm'] || $rank > $ctx['rank'];
        $real = !(int) $m['is_bot'];
        $hide = $real && !$ctx['admin'] && !is_user_logged_in();
        if ($hide) continue;
        $h .= '<tr><td>' . sw_p_char_link($m, false) . ((int) $m['is_bot'] ? ' <span class="sw-gv-tag">Bot</span>' : ' <span class="sw-gv-tag gv-real">Spieler</span>')
            . ($guid === $tre ? ' <span class="sw-gv-tag gv-gold">Schatzmeister</span>' : '') . ($guid === $ctx['guid'] ? ' <span class="sw-gv-tag">du</span>' : '') . '</td>'
            . '<td>' . (int) $m['level'] . '</td><td>';
        $canRank = !$isLeader && $below && (($ctx['gm']) || sw_gv_can($ctx, SW_GV_R['promote']) || sw_gv_can($ctx, SW_GV_R['demote']));
        $h .= $canRank ? sw_gv_form($g, $ctx, 'rang', '<input type="hidden" name="ziel" value="' . $guid . '"><select name="wert">' . $rankOpts($rank) . '</select> ', '✓', 'gv-mini')
            : esc_html($g['ranks'][$rank]['name'] ?? $rank);
        $h .= '</td><td>' . (sw_gv_can($ctx, SW_GV_R['epnote'])
            ? sw_gv_form($g, $ctx, 'notiz', '<input type="hidden" name="ziel" value="' . $guid . '"><input type="hidden" name="wert" value="0"><input type="text" name="text" maxlength="31" value="' . esc_attr($m['pnote']) . '"> ', '✓', 'gv-mini')
            : esc_html($m['pnote']));
        if ($viewOff) {
            $h .= '<td>' . (sw_gv_can($ctx, SW_GV_R['eoffnote'])
                ? sw_gv_form($g, $ctx, 'notiz', '<input type="hidden" name="ziel" value="' . $guid . '"><input type="hidden" name="wert" value="1"><input type="text" name="text" maxlength="31" value="' . esc_attr($m['offnote']) . '"> ', '✓', 'gv-mini')
                : esc_html($m['offnote'])) . '</td>';
        }
        $h .= '</td><td>' . ((int) $m['online'] ? '<span class="sw-adm-online">online</span> ' . esc_html(sw_p_area((int) $m['zone']))
            : '<span class="description">' . ((int) $m['logout_time'] ? esc_html(date_i18n('j. M, H:i', (int) $m['logout_time'])) : '–') . '</span>') . '</td><td class="sw-gv-actions">';
        if (!$isLeader && $below && sw_gv_can($ctx, SW_GV_R['remove'])) {
            $h .= sw_gv_form($g, $ctx, 'entfernen', '<input type="hidden" name="ziel" value="' . $guid . '">', 'Entfernen', 'gv-mini', $m['name'] . ' wirklich aus der Gilde entfernen?');
        }
        if ($ctx['gm'] && $guid !== $tre) {
            $h .= sw_gv_form($g, $ctx, 'schatzmeister', '<input type="hidden" name="ziel" value="' . $guid . '">', 'Zum Schatzmeister', 'gv-mini',
                $m['name'] . ' zum Schatzmeister ernennen? ' . ((int) $m['is_bot'] ? 'Er geht dann selbst zum Auktionator und Händler.'
                    : 'Er sieht die Aufträge der Gilde und erledigt sie selbst (Lagerrechte vergibst du im Reiter „Schatzmeister“ oder „Ränge“).'));
        }
        if ($ctx['leader'] && !$isLeader) {
            $h .= sw_gv_form($g, $ctx, 'anfuehrer', '<input type="hidden" name="ziel" value="' . $guid . '">', 'Gildenmeister übergeben', 'gv-mini',
                'Dein Amt als Gildenmeister an ' . $m['name'] . ' übergeben? Du wirst Offizier.' . ((int) $m['is_bot'] ? ' Achtung: ' . $m['name'] . ' ist ein Bot.' : ''));
        }
        $h .= '</td></tr>';
    }
    return $h . '</tbody></table>';
}

function sw_gv_tab_ranks(array $g, array $ctx): string {
    $h = '<p class="description">Der Gildenmeister hat immer alle Rechte. Änderungen gelten sofort im Spiel.</p>';
    foreach ($g['ranks'] as $rid => $r) {
        $h .= '<div class="sw-gv-box"><h3>' . esc_html($r['name']) . ' <span class="description">(Rang ' . ($rid + 1) . ')</span></h3>';
        $h .= sw_gv_form($g, $ctx, 'rangname', '<input type="hidden" name="wert" value="' . $rid . '"><input type="text" name="text" maxlength="15" value="' . esc_attr($r['name']) . '"> ', 'Umbenennen', 'gv-mini');
        if ($rid === 0) { $h .= '</div>'; continue; }
        $boxes = '';
        foreach (SW_GV_RIGHTS as $bit => $label) {
            $boxes .= '<label class="gv-check"><input type="checkbox" name="recht[]" value="' . $bit . '"' . checked(($r['rights'] & $bit) === $bit, true, false) . '> ' . esc_html($label) . '</label>';
        }
        $unl = $r['money'] === 0xFFFFFFFF || $r['money'] < 0;
        $boxes .= '<p><label>Gold je Tag <input type="text" name="gold_tag" class="small-text" value="' . esc_attr($unl ? '' : rtrim(rtrim(number_format($r['money'] / 10000, 2, '.', ''), '0'), '.')) . '"> g</label> '
            . '<label><input type="checkbox" name="gold_unbegrenzt" value="1"' . checked($unl, true, false) . '> unbegrenzt</label></p>';
        $h .= sw_gv_form($g, $ctx, 'rangrechte', '<input type="hidden" name="wert" value="' . $rid . '"><div class="gv-checks">' . $boxes . '</div>', 'Rechte speichern');
        foreach ($g['tabs'] as $tid => $t) {
            [$tr, $slots] = $r['tabs'][$tid] ?? [0, 0];
            $h .= sw_gv_form($g, $ctx, 'rangtab', '<input type="hidden" name="wert" value="' . $rid . '"><input type="hidden" name="fach" value="' . $tid . '"><strong>' . esc_html($t['name']) . ':</strong> '
                . '<label class="gv-check"><input type="checkbox" name="tabrecht[]" value="1"' . checked($tr & 1, 1, false) . '> ansehen</label>'
                . '<label class="gv-check"><input type="checkbox" name="tabrecht[]" value="2"' . checked($tr & 2, 2, false) . '> einlagern</label>'
                . '<label class="gv-check"><input type="checkbox" name="tabrecht[]" value="4"' . checked($tr & 4, 4, false) . '> Text</label>'
                . '<label>Entnahmen/Tag <input type="number" name="slots" min="0" max="1000" class="small-text" value="' . (int) $slots . '"></label> ', 'Speichern', 'gv-mini');
        }
        $h .= '</div>';
    }
    $h .= '<div class="sw-gv-box">' . (count($g['ranks']) < 10 ? sw_gv_form($g, $ctx, 'rang_neu', '<input type="text" name="text" maxlength="15" placeholder="Name des neuen Rangs" required> ', 'Rang anlegen') : '')
        . (count($g['ranks']) > 5 ? sw_gv_form($g, $ctx, 'rang_weg', '', 'Untersten Rang entfernen', '', 'Den untersten Rang entfernen? Niemand darf ihn noch tragen.') : '') . '</div>';
    return $h;
}

function sw_gv_tab_bank(array $g, array $ctx): string {
    $items = sw_gv_bank_items((int) $g['guildid']);
    $h = '<p>Gildenbank: <strong>' . sw_gv_money((int) $g['BankMoney']) . '</strong></p>';
    if (!$g['tabs']) $h .= '<p>Die Gilde hat noch kein Lagerfach.</p>';
    $ah = home_url('/boerse/angebote/');
    foreach ($g['tabs'] as $tid => $t) {
        $mayTake = sw_gv_can_tab($ctx, $tid);
        $mayView = $ctx['gm'] || (($ctx['tabs'][$tid][0] ?? 0) & 1);
        $h .= '<div class="sw-gv-box"><h3>' . esc_html($t['name']) . '</h3>';
        if ($ctx['gm']) {
            $h .= sw_gv_form($g, $ctx, 'fach_info', '<input type="hidden" name="wert" value="' . $tid . '"><input type="text" name="text" maxlength="15" value="' . esc_attr($t['name']) . '"><input type="hidden" name="icon" value="' . esc_attr($t['icon']) . '"> ', 'Umbenennen', 'gv-mini');
        }
        if (!$mayView) { $h .= '<p class="description">Dieses Fach darf dein Rang nicht sehen.</p></div>'; continue; }
        $h .= '<ul class="sw-gv-bank">';
        $any = false;
        foreach ($items as $b) {
            if ((int) $b['TabId'] !== $tid) continue;
            $any = true;
            $q = SW_P_QUALITY[(int) $b['Quality']] ?? '#fff';
            $sell = $g['treasurer'] && $mayTake && (int) $b['bonding'] !== 1
                ? ' <a class="gv-sell" href="' . esc_url(add_query_arg(['gilde' => (int) $g['guildid'], 'char' => $ctx['guid'], 'modus' => 'lager', 'fach' => $tid, 'ware' => (int) $b['itemEntry']], $ah)) . '">verkaufen …</a>' : '';
            $h .= '<li>' . ($b['icon'] ? '<img src="' . esc_url(home_url('/kacheln/icons/' . strtolower($b['icon']) . '.webp')) . '" alt="" width="28" height="28" loading="lazy">' : '')
                . '<span style="color:' . esc_attr($q) . '">' . esc_html($b['name']) . '</span>' . ((int) $b['count'] > 1 ? ' ×' . (int) $b['count'] : '') . $sell . '</li>';
        }
        if (!$any) $h .= '<li class="description">leer</li>';
        $h .= '</ul></div>';
    }
    if ($ctx['gm'] && count($g['tabs']) < 6) {
        $cost = SW_GV_TAB_COST[count($g['tabs'])];
        $h .= sw_gv_form($g, $ctx, 'fach_neu', '', 'Lagerfach ' . (count($g['tabs']) + 1) . ($ctx['admin'] ? ' anlegen (kostenlos)' : ' kaufen (' . $cost . ' g aus der Gildenbank)'), 'primary',
            $ctx['admin'] ? '' : 'Ein neues Lagerfach für ' . $cost . ' Gold aus der Gildenbank kaufen?');
    }
    if ($g['treasurer']) {
        $h .= '<p><a class="button" href="' . esc_url(add_query_arg(['gilde' => (int) $g['guildid'], 'char' => $ctx['guid'], 'modus' => 'lager'], $ah)) . '">Im Auktionshaus der Website verkaufen oder kaufen →</a></p>';
    }
    return $h;
}

function sw_gv_tab_treasurer(array $g, array $ctx): string {
    $t = $g['treasurer'];
    $h = '<p class="description">Den Schatzmeister ernennt der Gildenmeister – es gibt ihn nur, wenn ihr ihn wollt. '
        . '<strong>Ein Bot</strong>, den ihr in die Gilde eingeladen habt, kehrt für jeden Auftrag per Ruhestein in seine Stadt heim, geht zum Auktionator oder Händler, '
        . 'verkauft Ware aus dem Gildenlager oder kauft mit Gold aus der Gildenbank ein – Erlöse und gekaufte Ware legt er wieder ins Gildenlager. Was er tut, sagt er im Gildenchat. '
        . '<strong>Ein Mitspieler</strong> (oder einer eurer eigenen Charaktere) sieht hier die Aufträge und erledigt sie selbst; ist er gerade als euer Bot unterwegs, '
        . 'erledigt er sie von allein, sobald ihr ihn zum Auktionator oder Händler mitnehmt.</p>';
    if ($t) {
        $team = sw_gv_team((int) $t['race']);
        $h .= '<div class="sw-gv-box"><h3>' . sw_p_char_link($t) . ((int) $t['is_bot'] ? ' <span class="sw-gv-tag">Bot – geht selbst</span>' : ' <span class="sw-gv-tag gv-real">Spieler – erledigt selbst</span>')
            . '</h3><p>' . ((int) $t['online'] ? '<span class="sw-adm-online">online</span> ' . esc_html(sw_p_area((int) $t['zone'])) : 'gerade nicht im Spiel')
            . ' · Heimatstadt ' . esc_html(SW_GV_HOME[$team][0]) . ' · Schatzmeister seit ' . esc_html(date_i18n('j. F Y', (int) $t['seit'])) . '</p>'
            . ($ctx['treasurer'] ? '<p><strong>Du bist der Schatzmeister.</strong> Erledige die Aufträge unten im Spiel (Ware aus dem Gildenlager holen, verkaufen, Erlös einzahlen – oder einkaufen und ins Lager legen) und melde sie dann mit „Erledigt“.</p>' : '');
        if ($ctx['gm']) $h .= sw_gv_form($g, $ctx, 'schatzmeister', '<input type="hidden" name="ziel" value="0">', 'Amt entziehen', 'gv-mini', 'Dem Schatzmeister das Amt entziehen? Offene Aufträge warten dann.');
        $h .= ' <a class="button" href="' . esc_url(add_query_arg(['gilde' => (int) $g['guildid'], 'char' => $ctx['guid'], 'modus' => 'lager'], home_url('/boerse/angebote/'))) . '">Aufträge im Auktionshaus erteilen →</a></div>';
    } else {
        $h .= '<div class="sw-gv-box"><h3>Noch kein Schatzmeister</h3>';
        if ($ctx['gm']) {
            $grp = ['Bots (gehen selbst)' => array_filter($g['members'], fn($m) => (int) $m['is_bot']),
                'Spieler (erledigen selbst)' => array_filter($g['members'], fn($m) => !(int) $m['is_bot'])];
            $opt = '';
            foreach ($grp as $label => $list) {
                if (!$list) continue;
                $opt .= '<optgroup label="' . esc_attr($label) . '">' . implode('', array_map(fn($m) => '<option value="' . (int) $m['guid'] . '">'
                    . esc_html($m['name'] . ' (Stufe ' . $m['level'] . ', ' . ($g['ranks'][(int) $m['rank']]['name'] ?? 'Rang ' . $m['rank']) . ')') . '</option>', $list)) . '</optgroup>';
            }
            $h .= sw_gv_form($g, $ctx, 'schatzmeister', '<select name="ziel">' . $opt . '</select> '
                . ($g['tabs'] ? '<label class="gv-check"><input type="checkbox" name="lagerrecht" value="1" checked> bei einem Spieler: seinem Rang Entnahmerecht für alle Lagerfächer geben (gilt für alle mit diesem Rang)</label> ' : ''),
                'Zum Schatzmeister ernennen', 'primary');
            if (!array_filter($g['members'], fn($m) => (int) $m['is_bot'])) $h .= '<p class="description">Ein Bot als Schatzmeister? Lade unter „Mitglieder“ einen Bot ein.</p>';
        } else {
            $h .= '<p>Ernennen kann ihn der Gildenmeister.</p>';
        }
        $h .= '</div>';
    }
    $orders = sw_gv_orders((int) $g['guildid']);
    if (!$orders) return $h . '<p>Noch keine Aufträge.</p>';
    $h .= '<h3>Aufträge</h3><table class="widefat striped sw-gv-table"><thead><tr><th>Auftrag</th><th>Ware</th><th>Stand</th><th>Erlös / Kosten</th><th>von</th><th></th></tr></thead><tbody>';
    foreach ($orders as $o) {
        $j = sw_gv_order_json($o, $ctx);
        $q = SW_P_QUALITY[$j['quality']] ?? '#fff';
        $prog = $j['art'] === 'verkauf_ah' ? $j['done'] . ' eingestellt' . ($j['verkauft'] ? ', ' . $j['verkauft'] . ' Auktionen verkauft' : '') . ($j['imAH'] ? ', ' . $j['imAH'] . ' laufen' : '')
            : $j['done'] . ' / ' . $j['menge'];
        $h .= '<tr><td>' . esc_html($j['artText']) . '<br><span class="description">' . esc_html(date_i18n('j. M, H:i', $j['zeit'])) . '</span></td><td><span style="color:' . esc_attr($q) . '">'
            . esc_html($j['name']) . '</span> ×' . $j['menge'] . ($j['hoechst'] && $j['art'] === 'kauf_auftrag' ? '<br><span class="description">höchstens ' . sw_gv_money($j['hoechst']) . ' je Stück</span>' : '')
            . '</td><td><strong>' . esc_html($j['statusText']) . '</strong><br>' . esc_html($prog) . ($j['meldung'] ? '<br><span class="description">' . esc_html($j['meldung']) . '</span>' : '')
            . '</td><td>' . ($j['erloes'] ? '+' . sw_gv_money($j['erloes']) : '') . ($j['kosten'] ? ' −' . sw_gv_money($j['kosten']) : '') . '</td><td>' . esc_html($j['von']) . '</td><td>'
            . ($j['erledigt'] ? sw_gv_done_form($g, $ctx, $j) : '') . ($j['storno'] ? sw_gv_storno_form($g, $ctx, $j['id']) : '') . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

function sw_gv_done_form(array $g, array $ctx, array $j): string {
    $sell = in_array($j['art'], ['verkauf_ah', 'verkauf_h'], true);
    return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="sw-gv-inline">' . wp_nonce_field('sw_gv', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="sw_gv"><input type="hidden" name="op" value="erledigt"><input type="hidden" name="auftrag" value="' . (int) $j['id'] . '">'
        . '<input type="hidden" name="gilde" value="' . (int) $g['guildid'] . '"><input type="hidden" name="char" value="' . (int) $ctx['guid'] . '">'
        . ($ctx['admin'] ? '<input type="hidden" name="admin" value="1">' : '')
        . '<input type="text" name="betrag" size="6" placeholder="' . ($sell ? 'Erlös g' : 'Kosten g') . '" title="' . ($sell ? 'Erlös' : 'Kosten') . ' in Gold (freiwillig, für den Verlauf)"> '
        . '<button class="button button-primary gv-mini">Erledigt</button></form>';
}

function sw_gv_storno_form(array $g, array $ctx, int $id): string {
    return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="sw-gv-inline">' . wp_nonce_field('sw_gv', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="sw_gv"><input type="hidden" name="op" value="storno"><input type="hidden" name="auftrag" value="' . $id . '">'
        . '<input type="hidden" name="gilde" value="' . (int) $g['guildid'] . '"><input type="hidden" name="char" value="' . (int) $ctx['guid'] . '">'
        . ($ctx['admin'] ? '<input type="hidden" name="admin" value="1">' : '') . '<button class="button gv-mini">Zurückziehen</button></form>';
}

function sw_gv_tab_log(array $g, array $ctx): string {
    $n = sw_gv_n();
    $gid = (int) $g['guildid'];
    $h = '';
    if (sw_gv_ready()) {
        $rows = sw_gv_q("SELECT b.art, b.status, b.ergebnis, b.von_name, b.erstellt FROM {$n['char']}.sw_gilde_befehl b WHERE b.guildid = $gid ORDER BY b.id DESC LIMIT 40");
        $h .= '<h3>Befehle über die Website</h3>';
        if ($rows) {
            $h .= '<table class="widefat striped"><thead><tr><th>Wann</th><th>Wer</th><th>Ergebnis</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $h .= '<tr><td>' . esc_html(date_i18n('j. M, H:i', (int) $r['erstellt'])) . '</td><td>' . esc_html($r['von_name']) . '</td><td>'
                    . ($r['status'] === 'neu' ? '<em>wartet auf den Spielserver …</em>' : ($r['status'] === 'fehler' ? '✗ ' : '✓ ') . esc_html($r['ergebnis'])) . '</td></tr>';
            }
            $h .= '</tbody></table>';
        } else {
            $h .= '<p>Noch nichts.</p>';
        }
    }
    // Gildenbank-Protokoll aus dem Spiel (Gold: Fach 100)
    $ev = [1 => 'legt ein', 2 => 'nimmt', 3 => 'verschiebt', 4 => 'zahlt ein', 5 => 'hebt ab', 6 => 'repariert für', 7 => 'verschiebt', 9 => 'kauft Lagerfach'];
    $rows = sw_gv_q("SELECT e.EventType, e.TabId, e.ItemOrMoney, e.ItemStackCount, e.TimeStamp, c.name, COALESCE(NULLIF(l.Name, ''), t.name) AS iname
        FROM {$n['char']}.guild_bank_eventlog e LEFT JOIN {$n['char']}.characters c ON c.guid = e.PlayerGuid
        LEFT JOIN {$n['world']}.item_template t ON t.entry = e.ItemOrMoney AND e.EventType IN (1, 2, 3, 7)
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE e.guildid = $gid ORDER BY e.TimeStamp DESC LIMIT 40");
    $h .= '<h3>Gildenbank-Protokoll</h3>';
    if (!$rows) return $h . '<p>Noch keine Einträge.</p>';
    $h .= '<table class="widefat striped"><thead><tr><th>Wann</th><th>Wer</th><th>Was</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $t = (int) $r['EventType'];
        $what = in_array($t, [4, 5, 6], true) ? sw_gv_money((int) $r['ItemOrMoney']) : esc_html(((int) $r['ItemStackCount'] > 1 ? (int) $r['ItemStackCount'] . '× ' : '') . ($r['iname'] ?: '?'));
        $h .= '<tr><td>' . esc_html(date_i18n('j. M, H:i', (int) $r['TimeStamp'])) . '</td><td>' . esc_html($r['name'] ?: '?') . '</td><td>' . esc_html($ev[$t] ?? '?') . ' ' . $what . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

// ---------------------------------------------------------------- Menüs
add_action('admin_menu', function () {
    // Spielerbereich: nur wenn ein eigener Charakter in einer Gilde ist
    if (sw_gv_my_guild_chars()) {
        add_menu_page('Gilde', 'Gilde', 'read', 'sw-gilde', 'sw_gv_player_page', 'dashicons-shield-alt', '3.05');
    }
}, 20);

function sw_gv_player_page() {
    $chars = sw_gv_my_guild_chars();
    echo '<div class="wrap"><h1>Gilde</h1>';
    if (!$chars) { echo '<p>Keiner deiner Charaktere ist in einer Gilde.</p></div>'; return; }
    $sel = (int) ($_GET['char'] ?? 0);
    $c = null;
    foreach ($chars as $x) if ((int) $x['guid'] === $sel) $c = $x;
    $c = $c ?: $chars[0];
    if (count($chars) > 1) {
        echo '<p class="sw-gv-chars">Charakter: ';
        foreach ($chars as $x) {
            echo '<a class="button' . ((int) $x['guid'] === (int) $c['guid'] ? ' button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=sw-gilde&char=' . (int) $x['guid'])) . '">'
                . esc_html($x['name'] . ' <' . $x['gname'] . '>') . '</a> ';
        }
        echo '</p>';
    }
    $g = sw_gv_guild((int) $c['guildid']);
    if (!$g) { echo '<p>Die Gilde ist gerade nicht lesbar.</p></div>'; return; }
    echo sw_gv_page($g, sw_gv_kontext($g, $c, false), admin_url('admin.php?page=sw-gilde&char=' . (int) $c['guid']), (string) ($_GET['tab'] ?? '')) . '</div>';
}

function sw_gv_admin_page() {
    echo '<div class="wrap"><h1>Gilden</h1>';
    $gid = (int) ($_GET['gilde'] ?? 0);
    if ($gid) {
        $g = sw_gv_guild($gid);
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=sw-gilden')) . '">← Alle Gilden</a></p>';
        echo $g ? sw_gv_page($g, sw_gv_kontext($g, null, true), admin_url('admin.php?page=sw-gilden&gilde=' . $gid), (string) ($_GET['tab'] ?? '')) : '<p>Diese Gilde gibt es nicht (mehr).</p>';
        echo '</div>';
        return;
    }
    $n = sw_gv_n();
    $tre = sw_gv_ready() ? "(SELECT c2.name FROM {$n['char']}.sw_schatzmeister s JOIN {$n['char']}.characters c2 ON c2.guid = s.guid WHERE s.guildid = g.guildid)" : 'NULL';
    $open = sw_gv_ready() ? "(SELECT COUNT(*) FROM {$n['char']}.sw_schatzmeister_auftrag o WHERE o.guildid = g.guildid AND o.status IN ('offen', 'unterwegs', 'laeuft', 'abbruch'))" : '0';
    $rows = sw_gv_q("SELECT g.guildid, g.name, g.BankMoney, g.EmblemStyle, g.EmblemColor, g.BorderStyle, g.BorderColor, g.BackgroundColor, g.createdate,
            l.name AS leader, l.class AS lclass,
            (SELECT COUNT(*) FROM {$n['char']}.guild_member m WHERE m.guildid = g.guildid) AS members,
            (SELECT COUNT(*) FROM {$n['char']}.guild_member m JOIN {$n['char']}.characters c ON c.guid = m.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE m.guildid = g.guildid AND " . sw_echt_sql() . ") AS players,
            (SELECT COUNT(*) FROM {$n['char']}.guild_bank_tab t WHERE t.guildid = g.guildid) AS tabs,
            (SELECT COUNT(*) FROM {$n['char']}.guild_bank_item b WHERE b.guildid = g.guildid) AS items,
            $tre AS treasurer, $open AS orders
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid ORDER BY players DESC, members DESC, g.name");
    if (!sw_gv_ready()) echo '<div class="notice notice-warning inline"><p>Ändern geht erst nach dem nächsten Neustart des Spielservers (Patch 0020). Ansehen geht schon.</p></div>';
    echo '<p class="description">Alle Gilden des Realms. Änderungen laufen als Befehl über den Spielserver – nie direkt in die Datenbank, solange er die Gilden im Speicher hält.</p>';
    echo '<table class="widefat striped sw-gv-table"><thead><tr><th></th><th>Gilde</th><th>Mitglieder</th><th>Spieler</th><th>Gildenmeister</th><th>Gildenbank</th><th>Lager</th><th>Schatzmeister</th></tr></thead><tbody>';
    $traders = ['Bank von Sturmwind', 'Zwergische Handelskammer', 'Gnomische Rechenmaschine', 'Basar von Orgrimmar', 'Goblin-Kartell'];
    foreach ($rows as $r) {
        echo '<tr><td>' . sw_gv_emblem($r, 26) . '</td><td><a href="' . esc_url(admin_url('admin.php?page=sw-gilden&gilde=' . (int) $r['guildid'])) . '"><strong>&lt;' . esc_html($r['name']) . '&gt;</strong></a>'
            . (in_array($r['name'], $traders, true) ? ' <span class="sw-gv-tag">Handelsgilde</span>' : '') . '<br><span class="description">seit ' . esc_html(date_i18n('j. M Y', (int) $r['createdate'])) . '</span></td>'
            . '<td>' . (int) $r['members'] . '</td><td>' . ((int) $r['players'] ?: '–') . '</td><td>' . ($r['leader'] ? sw_p_class_span((int) $r['lclass'], $r['leader']) : '–') . '</td>'
            . '<td>' . sw_gv_money((int) $r['BankMoney']) . '</td><td>' . (int) $r['tabs'] . ' Fächer · ' . (int) $r['items'] . ' Stapel</td><td>' . esc_html((string) ($r['treasurer'] ?? '–'))
            . ((int) $r['orders'] ? ' <span class="sw-gv-tag gv-gold">' . (int) $r['orders'] . ' offen</span>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

// Stile und das kleine Skript (Rückfragen, Befehl abwarten) nur auf den beiden Seiten
add_action('admin_enqueue_scripts', function ($hook) {
    if (!in_array((string) ($_GET['page'] ?? ''), ['sw-gilde', 'sw-gilden'], true)) return;
    wp_enqueue_style('sw-gv', sw_sw_asset('gildenverwaltung.css'), [], null);
    wp_enqueue_script('sw-gv', sw_sw_asset('gildenverwaltung.js'), [], null, true);
    wp_localize_script('sw-gv', 'SW_GV', ['nonce' => wp_create_nonce('wp_rest')]);
});

// ---------------------------------------------------------------- Auktionshaus-Seite: Gildenmodus
/** Gilden des Besuchers mit Schatzmeister (für portal.js). */
function sw_gv_ah_contexts(): array {
    $out = [];
    if (!is_user_logged_in() || !sw_gv_ready()) return $out;
    foreach (sw_gv_my_guild_chars() as $c) {
        $g = sw_gv_guild((int) $c['guildid']);
        if (!$g || !$g['treasurer']) continue;
        $ctx = sw_gv_kontext($g, $c, false);
        $team = sw_gv_team((int) $g['treasurer']['race']);
        $out[] = ['gilde' => (int) $g['guildid'], 'name' => $g['name'], 'char' => (int) $c['guid'], 'charName' => $c['name'],
            'schatzmeister' => $g['treasurer']['name'], 'online' => (bool) (int) $g['treasurer']['online'], 'stadt' => SW_GV_HOME[$team][0],
            'selbst' => !(int) $g['treasurer']['is_bot'], 'ichBins' => (bool) $ctx['treasurer'],
            'haus' => SW_GV_HOME[$team][4], 'gold' => (int) $g['BankMoney'], 'kaufen' => sw_gv_can($ctx, SW_GV_R['gold']),
            'tageslimit' => $ctx['money'], 'faecher' => array_map(fn($id, $t) => ['id' => $id, 'name' => $t['name']], array_keys($g['tabs']), $g['tabs']),
            'verkaufen' => array_values(array_filter(array_keys($g['tabs']), fn($id) => sw_gv_can_tab($ctx, $id)))];
    }
    return $out;
}

add_action('wp_enqueue_scripts', function () {
    $post = get_post();
    $angebote = function_exists('sw_bo_angebote_view') && sw_bo_angebote_view();   // Börse › Angebote (früher /auktionshaus/)
    if (!$angebote && (!$post || $post->post_name !== 'auktionshaus') || !is_user_logged_in()) return;
    $ctx = sw_gv_ah_contexts();
    if (!$ctx) return;
    wp_enqueue_style('sw-gv-ah', sw_sw_asset('gildenverwaltung.css'), [], null);
    wp_enqueue_script('sw-gv-ah', sw_sw_asset('gildenverwaltung-ah.js'), ['sw-portal'], null, true);
    wp_localize_script('sw-gv-ah', 'SW_GV_AH', ['rest' => rest_url('sw-gilde/v1/'), 'nonce' => wp_create_nonce('wp_rest'), 'gilden' => $ctx,
        'verwaltung' => admin_url('admin.php?page=sw-gilde'), 'icons' => home_url('/kacheln/icons/')]);
}, 20);

// ---------------------------------------------------------------- SW-807: Verwaltung (REST, nur mit Website-Schlüssel)
// Die Seite „Gilden“ liegt in der Verwaltung (/verwaltung/gildenverwaltung). Der Schlüssel gilt als Spielleitung
// (ctx admin); Rechteprüfung und Ausführung sind dieselben Funktionen wie auf der Spieler-Seite.
add_action('admin_init', function () {
    if (($_GET['page'] ?? '') !== 'sw-gilden' || !current_user_can('manage_options')) return;
    $q = [];
    if (!empty($_GET['gilde'])) $q['gilde'] = (int) $_GET['gilde'];
    if (!empty($_GET['tab'])) $q['tab'] = sanitize_key((string) $_GET['tab']);
    wp_safe_redirect(add_query_arg($q, home_url('/verwaltung/gildenverwaltung'))); exit;
});

function sw_gv_ctx(WP_REST_Request $r, array $g): array {
    return ['wer' => sw_vw_wer($r)] + sw_gv_kontext($g, null, true);
}
function sw_gv_gilde(WP_REST_Request $r): array {
    $g = sw_gv_guild((int) $r->get_param('gilde'));
    if (!$g) throw new InvalidArgumentException('Diese Gilde gibt es nicht (mehr).');
    return [$g, sw_gv_ctx($r, $g)];
}

sw_vw_route('gildenverwaltung', '', 'GET', function (WP_REST_Request $r) {
    $n = sw_gv_n();
    $tre = sw_gv_ready() ? "(SELECT c2.name FROM {$n['char']}.sw_schatzmeister s JOIN {$n['char']}.characters c2 ON c2.guid = s.guid WHERE s.guildid = g.guildid)" : 'NULL';
    $open = sw_gv_ready() ? "(SELECT COUNT(*) FROM {$n['char']}.sw_schatzmeister_auftrag o WHERE o.guildid = g.guildid AND o.status IN ('offen', 'unterwegs', 'laeuft', 'abbruch'))" : '0';
    $rows = sw_gv_q("SELECT g.guildid, g.name, g.BankMoney, g.EmblemStyle, g.EmblemColor, g.BorderStyle, g.BorderColor, g.BackgroundColor, g.createdate,
            l.name AS leader, l.class AS lclass,
            (SELECT COUNT(*) FROM {$n['char']}.guild_member m WHERE m.guildid = g.guildid) AS members,
            (SELECT COUNT(*) FROM {$n['char']}.guild_member m JOIN {$n['char']}.characters c ON c.guid = m.guid JOIN {$n['auth']}.account a ON a.id = c.account
                WHERE m.guildid = g.guildid AND " . sw_echt_sql() . ") AS players,
            (SELECT COUNT(*) FROM {$n['char']}.guild_bank_tab t WHERE t.guildid = g.guildid) AS tabs,
            (SELECT COUNT(*) FROM {$n['char']}.guild_bank_item b WHERE b.guildid = g.guildid) AS items,
            $tre AS treasurer, $open AS orders
        FROM {$n['char']}.guild g LEFT JOIN {$n['char']}.characters l ON l.guid = g.leaderguid ORDER BY players DESC, members DESC, g.name");
    $traders = ['Bank von Sturmwind', 'Zwergische Handelskammer', 'Gnomische Rechenmaschine', 'Basar von Orgrimmar', 'Goblin-Kartell'];
    return ['bereit' => sw_gv_ready(), 'gilden' => array_map(fn($x) => [
        'id' => (int) $x['guildid'], 'name' => $x['name'], 'gold' => (int) $x['BankMoney'], 'erstellt' => (int) $x['createdate'],
        'wappen' => ['symbol' => (int) $x['EmblemStyle'], 'farbe' => (int) $x['EmblemColor'], 'rand' => (int) $x['BorderStyle'], 'randfarbe' => (int) $x['BorderColor'], 'hintergrund' => (int) $x['BackgroundColor']],
        'meister' => $x['leader'], 'meisterKlasse' => (int) $x['lclass'], 'mitglieder' => (int) $x['members'], 'spieler' => (int) $x['players'],
        'faecher' => (int) $x['tabs'], 'stapel' => (int) $x['items'], 'schatzmeister' => $x['treasurer'], 'offeneAuftraege' => (int) $x['orders'],
        'handelsgilde' => in_array($x['name'], $traders, true),
    ], $rows)];
});

sw_vw_route('gildenverwaltung', 'gilde', 'GET', function (WP_REST_Request $r) {
    [$g, $ctx] = sw_gv_gilde($r);
    $gid = (int) $g['guildid'];
    $n = sw_gv_n();
    $t = $g['treasurer'];
    $mitglied = fn($m) => ['guid' => (int) $m['guid'], 'name' => $m['name'], 'klasse' => (int) $m['class'], 'volk' => (int) $m['race'], 'stufe' => (int) $m['level'],
        'online' => (bool) (int) $m['online'], 'gebiet' => sw_p_area((int) $m['zone']), 'abgemeldet' => (int) $m['logout_time'], 'rang' => (int) $m['rank'],
        'notiz' => (string) $m['pnote'], 'offiziersnotiz' => (string) $m['offnote'], 'bot' => (bool) (int) $m['is_bot']];
    $raenge = [];
    foreach ($g['ranks'] as $rid => $rk) {
        $tabs = [];
        foreach ($g['tabs'] as $tid => $_) { [$tr, $sl] = $rk['tabs'][$tid] ?? [0, 0]; $tabs[] = ['fach' => $tid, 'recht' => (int) $tr, 'entnahmen' => (int) $sl]; }
        $raenge[] = ['id' => $rid, 'name' => $rk['name'], 'rechte' => $rk['rights'], 'goldTag' => $rk['money'], 'unbegrenzt' => $rk['money'] === 0xFFFFFFFF || $rk['money'] < 0, 'faecher' => $tabs];
    }
    $items = sw_gv_bank_items($gid);
    $faecher = [];
    foreach ($g['tabs'] as $tid => $tb) {
        $faecher[] = ['id' => $tid, 'name' => $tb['name'], 'icon' => $tb['icon'], 'waren' => array_values(array_map(fn($b) => ['platz' => (int) $b['SlotId'], 'entry' => (int) $b['itemEntry'],
            'name' => $b['name'], 'anzahl' => (int) $b['count'], 'qualitaet' => (int) $b['Quality']], array_filter($items, fn($b) => (int) $b['TabId'] === $tid)))];
    }
    $befehle = sw_gv_ready() ? array_map(fn($b) => ['art' => $b['art'], 'status' => $b['status'], 'ergebnis' => (string) $b['ergebnis'], 'wer' => $b['von_name'], 'zeit' => (int) $b['erstellt']],
        sw_gv_q("SELECT b.art, b.status, b.ergebnis, b.von_name, b.erstellt FROM {$n['char']}.sw_gilde_befehl b WHERE b.guildid = $gid ORDER BY b.id DESC LIMIT 40")) : [];
    $ev = [1 => 'legt ein', 2 => 'nimmt', 3 => 'verschiebt', 4 => 'zahlt ein', 5 => 'hebt ab', 6 => 'repariert für', 7 => 'verschiebt', 9 => 'kauft Lagerfach'];
    $protokoll = array_map(function ($e) use ($ev) {
        $ty = (int) $e['EventType'];
        $geld = in_array($ty, [4, 5, 6], true);
        return ['zeit' => (int) $e['TimeStamp'], 'wer' => $e['name'] ?: '?', 'was' => $ev[$ty] ?? '?', 'geld' => $geld ? (int) $e['ItemOrMoney'] : null,
            'ware' => $geld ? null : ((int) $e['ItemStackCount'] > 1 ? (int) $e['ItemStackCount'] . '× ' : '') . ($e['iname'] ?: '?')];
    }, sw_gv_q("SELECT e.EventType, e.TabId, e.ItemOrMoney, e.ItemStackCount, e.TimeStamp, c.name, COALESCE(NULLIF(l.Name, ''), t.name) AS iname
        FROM {$n['char']}.guild_bank_eventlog e LEFT JOIN {$n['char']}.characters c ON c.guid = e.PlayerGuid
        LEFT JOIN {$n['world']}.item_template t ON t.entry = e.ItemOrMoney AND e.EventType IN (1, 2, 3, 7)
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE'
        WHERE e.guildid = $gid ORDER BY e.TimeStamp DESC LIMIT 40"));
    return ['bereit' => sw_gv_ready(), 'gilde' => [
        'id' => $gid, 'name' => $g['name'], 'info' => (string) $g['info'], 'motd' => (string) $g['motd'] === 'No message set.' ? '' : (string) $g['motd'], 'gold' => (int) $g['BankMoney'],
        'erstellt' => (int) $g['createdate'], 'meisterGuid' => (int) $g['leaderguid'], 'meister' => $g['leader'], 'meisterKlasse' => (int) $g['lclass'], 'handelsgilde' => $g['trader'],
        'wappen' => ['symbol' => (int) $g['EmblemStyle'], 'farbe' => (int) $g['EmblemColor'], 'rand' => (int) $g['BorderStyle'], 'randfarbe' => (int) $g['BorderColor'], 'hintergrund' => (int) $g['BackgroundColor']],
        'mitglieder' => array_map($mitglied, $g['members']),
        'schatzmeister' => $t ? $mitglied($t + ['rank' => 0, 'pnote' => '', 'offnote' => '', 'logout_time' => 0]) + ['seit' => (int) $t['seit'], 'heimat' => SW_GV_HOME[sw_gv_team((int) $t['race'])][0]] : null,
        'raenge' => $raenge, 'faecher' => $faecher, 'befehle' => $befehle, 'protokoll' => $protokoll,
        'auftraege' => array_map(fn($o) => sw_gv_order_json($o, $ctx), sw_gv_orders($gid)),
    ], 'rechte' => array_map(fn($bit, $label) => ['bit' => $bit, 'name' => $label], array_keys(SW_GV_RIGHTS), SW_GV_RIGHTS),
        'fachKosten' => SW_GV_TAB_COST];
});

// Befehle an den Spielserver (motd, info, wappen, rangname, rangrechte, rangtab, rang_neu, rang_weg, einladen, entfernen, rang,
// notiz, anfuehrer, schatzmeister, fach_neu, fach_info, umbenennen, aufloesen, gold) – wie das Formular, Vorprüfung in sw_gv_handle_cmd
sw_vw_route('gildenverwaltung', 'befehl', 'POST', function (WP_REST_Request $r) {
    [$g, $ctx] = sw_gv_gilde($r);
    [$ok, $msg, $id] = sw_gv_handle_cmd($g, $ctx, $r->get_params());
    if (!$ok) throw new InvalidArgumentException($msg);
    return ['befehl' => $id, 'text' => $msg];
});
sw_vw_route('gildenverwaltung', 'befehl-stand', 'GET', function (WP_REST_Request $r) {
    $n = sw_gv_n();
    $b = sw_gv_ready() ? (sw_gv_q("SELECT status, ergebnis FROM {$n['char']}.sw_gilde_befehl WHERE id = " . (int) $r->get_param('id'))[0] ?? null) : null;
    if (!$b) throw new InvalidArgumentException('Unbekannter Befehl.');
    return ['status' => $b['status'], 'ergebnis' => (string) $b['ergebnis']];
});
sw_vw_route('gildenverwaltung', 'storno', 'POST', function (WP_REST_Request $r) {
    [$g, $ctx] = sw_gv_gilde($r);
    [$ok, $msg] = sw_gv_cancel($g, $ctx, (int) $r->get_param('id'));
    if (!$ok) throw new InvalidArgumentException($msg);
    return ['text' => $msg];
});
sw_vw_route('gildenverwaltung', 'erledigt', 'POST', function (WP_REST_Request $r) {
    [$g, $ctx] = sw_gv_gilde($r);
    [$ok, $msg] = sw_gv_done($g, $ctx, (int) $r->get_param('id'), (string) $r->get_param('betrag'));
    if (!$ok) throw new InvalidArgumentException($msg);
    return ['text' => $msg];
});
