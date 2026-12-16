<?php
/*
 * Silberwacht – Funktion „postfach“: Post & Auktionen der eigenen Charaktere ([sw_postfach], Seite /postfach/).
 * Nur für Angemeldete und nur für die Charaktere des eigenen Spielkontos (Spielkonto = Benutzername); der Held in der
 * Adresse (?held=Name) wird gegen diese Liste geprüft, nie direkt verwendet.
 *  - Postfach: alle zugestellten Briefe eines Charakters (Absender, Betreff, Text, Gold, Nachnahme, Anhänge, Verfall),
 *    Briefe des Auktionshauses in Klartext (verkauft / überboten / gewonnen / abgelaufen …), dazu Post, die noch unterwegs ist.
 *    Reine Anzeige: die Website ändert nichts im Spiel – gelesen/abgeholt wird weiter am Briefkasten.
 *    Briefe von NPCs mit Vorlagentext (mailTemplateId) haben ihren Text nur im Client, nicht in der Datenbank.
 *  - Auktionen: laufende eigene Auktionen (mit Gebot ja/nein), eigene Gebote, Verkäufe und Käufe der letzten 14 Tage
 *    (acore_characters.sw_ah_verkauf).
 *  - sw_pf_status(): Zahlen für die Startseite (features/willkommen.php) und das Kontomenü.
 */
defined('ABSPATH') || exit;

const SW_PF_PAGE = 'postfach';
// Antwort-Kennung in Briefen des Auktionshauses (Betreff „Ware:0:Antwort:Auktion:Menge“)
const SW_PF_AH = [0 => 'Überboten', 1 => 'Auktion gewonnen', 2 => 'Verkauft', 3 => 'Auktion abgelaufen', 4 => 'Auktion abgebrochen',
    5 => 'Auktion zurückgezogen', 6 => 'Verkauft – das Gold ist unterwegs'];
const SW_PF_HAUS = [2 => 'Allianz', 6 => 'Horde', 7 => 'Neutral'];

function sw_pf_url(string $held = '', string $anker = ''): string {
    $u = home_url('/' . SW_PF_PAGE . '/');
    if ($held !== '') $u = add_query_arg('held', rawurlencode($held), $u);
    return $u . ($anker !== '' ? '#' . $anker : '');
}

/** Eigene Charaktere [guid => Zeile], zuletzt gespielte zuerst. */
function sw_pf_chars(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $memo;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.class, c.race, c.level, c.online, c.logout_time, c.money
        FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
        WHERE UPPER(a.username) = UPPER('$u') AND UPPER(a.username) NOT LIKE 'RNDBOT%' AND c.deleteInfos_Account IS NULL
        ORDER BY c.online DESC, c.logout_time DESC, c.level DESC LIMIT 20") as $r) {
        $memo[(int) $r['guid']] = $r;
    }
    mysqli_close($db);
    return $memo;
}

/**
 * Stand von Post und Auktionen über alle eigenen Charaktere:
 * ['je' => [guid => [briefe, neu, unterwegs, auktionen, mit_gebot, gebote]], 'briefe', 'neu', 'unterwegs', 'auktionen', 'mit_gebot', 'gebote', 'erster' => Name mit Neuem]
 */
function sw_pf_status(): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $leer = ['briefe' => 0, 'neu' => 0, 'unterwegs' => 0, 'auktionen' => 0, 'mit_gebot' => 0, 'gebote' => 0];
    $memo = ['je' => [], 'erster' => ''] + $leer;
    $chars = sw_pf_chars();
    if (!$chars || !($db = sw_lm_connect())) return $memo;
    $n = sw_lm_db_names();
    $in = implode(',', array_keys($chars));
    foreach (array_keys($chars) as $g) $memo['je'][$g] = $leer;
    foreach (sw_lm_rows($db, "SELECT receiver AS g, SUM(deliver_time <= UNIX_TIMESTAMP()) AS n, SUM(deliver_time <= UNIX_TIMESTAMP() AND (checked & 1) = 0) AS neu,
            SUM(deliver_time > UNIX_TIMESTAMP()) AS weg FROM {$n['char']}.mail WHERE receiver IN ($in) AND expire_time > UNIX_TIMESTAMP() GROUP BY receiver") as $r) {
        $memo['je'][(int) $r['g']] = ['briefe' => (int) $r['n'], 'neu' => (int) $r['neu'], 'unterwegs' => (int) $r['weg']] + $memo['je'][(int) $r['g']];
    }
    foreach (sw_lm_rows($db, "SELECT itemowner AS g, COUNT(*) AS n, SUM(buyguid > 0) AS b FROM {$n['char']}.auctionhouse WHERE itemowner IN ($in) AND time > UNIX_TIMESTAMP() GROUP BY itemowner") as $r) {
        $memo['je'][(int) $r['g']] = ['auktionen' => (int) $r['n'], 'mit_gebot' => (int) $r['b']] + $memo['je'][(int) $r['g']];
    }
    foreach (sw_lm_rows($db, "SELECT buyguid AS g, COUNT(*) AS n FROM {$n['char']}.auctionhouse WHERE buyguid IN ($in) AND time > UNIX_TIMESTAMP() GROUP BY buyguid") as $r) {
        $memo['je'][(int) $r['g']] = ['gebote' => (int) $r['n']] + $memo['je'][(int) $r['g']];
    }
    mysqli_close($db);
    foreach ($memo['je'] as $g => $s) {
        foreach ($leer as $k => $_) $memo[$k] += $s[$k];
        if ($memo['erster'] === '' && $s['neu'] > 0) $memo['erster'] = (string) $chars[$g]['name'];
    }
    return $memo;
}

/** Kurzer Text zum Stand: ['post' => '2 neu · 5 Briefe', 'ah' => '3 laufen · 1 mit Gebot'] – für Startseite und Reiter. */
function sw_pf_status_text(array $s): array {
    $post = $s['briefe'] ? ($s['neu'] ? $s['neu'] . ' neu · ' : '') . $s['briefe'] . ($s['briefe'] === 1 ? ' Brief' : ' Briefe') : 'leer';
    if ($s['unterwegs']) $post .= ' · ' . $s['unterwegs'] . ' unterwegs';
    $ah = $s['auktionen'] ? $s['auktionen'] . ($s['auktionen'] === 1 ? ' läuft' : ' laufen') . ($s['mit_gebot'] ? ' · ' . $s['mit_gebot'] . ' mit Gebot' : '') : 'keine';
    if ($s['gebote']) $ah .= ' · ' . $s['gebote'] . ($s['gebote'] === 1 ? ' eigenes Gebot' : ' eigene Gebote');
    return ['post' => $post, 'ah' => $ah];
}

/** Spieltext säubern: Farbcodes, Verweise und $B-Umbrüche des Clients raus, dann sicher ausgeben. */
function sw_pf_text(string $t): string {
    if (function_exists('sw_lm_fix_text')) $t = sw_lm_fix_text($t);
    $t = preg_replace('/\|c[0-9a-fA-F]{8}|\|r|\|H[^|]*\|h|\|h|\|T[^|]*\|t/', '', $t);
    $t = preg_replace('/\$[Bb]/', "\n", (string) $t);
    return nl2br(esc_html(trim((string) $t)));
}

function sw_pf_geld(int $kupfer): string {
    return function_exists('sw_p_money') ? sw_p_money(max(0, $kupfer)) : number_format_i18n($kupfer / 10000, 2) . ' Gold';
}

function sw_pf_rest(int $sek): string {
    if ($sek <= 0) return 'abgelaufen';
    if ($sek < 3600) return max(1, intdiv($sek, 60)) . ' min';
    if ($sek < 2 * DAY_IN_SECONDS) return intdiv($sek, 3600) . ' Std';
    return intdiv($sek, DAY_IN_SECONDS) . ' Tage';
}

/** Ware als farbiger Name, verlinkt zur Börse (wenn sie an ist). */
function sw_pf_ware(array $w, int $menge = 1): string {
    $col = defined('SW_P_QUALITY') ? (SW_P_QUALITY[(int) ($w['q'] ?? 1)] ?? '#fff') : '#fff';
    $name = (string) ($w['name'] ?? 'Gegenstand');
    $span = '<span style="color:' . esc_attr($col) . '">' . esc_html($name) . '</span>' . ($menge > 1 ? ' <span class="sw-muted">×' . $menge . '</span>' : '');
    if (!empty($w['entry']) && function_exists('sw_bo_url') && function_exists('sw_sw_on') && sw_sw_on('boerse')) {
        return '<a class="sw-pf-ware" href="' . esc_url(sw_bo_url((int) $w['entry'], $name)) . '">' . $span . '</a>';
    }
    return '<span class="sw-pf-ware">' . $span . '</span>';
}

/** Namen und Qualität zu Waren-IDs: [entry => ['entry', 'name', 'q']] */
function sw_pf_waren($db, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT t.entry, COALESCE(NULLIF(l.Name, ''), t.name) AS name, t.Quality FROM {$n['world']}.item_template t
        LEFT JOIN {$n['world']}.item_template_locale l ON l.ID = t.entry AND l.locale = 'deDE' WHERE t.entry IN (" . implode(',', $ids) . ')') as $r) {
        $out[(int) $r['entry']] = ['entry' => (int) $r['entry'], 'name' => (string) $r['name'], 'q' => (int) $r['Quality']];
    }
    return $out;
}

// ---------------------------------------------------------------- Postfach
function sw_pf_post_html($db, int $guid): string {
    $n = sw_lm_db_names();
    $mails = sw_lm_rows($db, "SELECT m.id, m.messageType, m.stationery, m.mailTemplateId, m.sender, m.subject, m.body, m.has_items, m.expire_time, m.deliver_time,
            m.money, m.cod, m.checked, sc.name AS sname, sc.class AS sclass, (" . sw_p_bot_sql() . ") AS sbot, COALESCE(NULLIF(cl.Name, ''), ct.name) AS npc
        FROM {$n['char']}.mail m
        LEFT JOIN {$n['char']}.characters sc ON m.messageType = 0 AND sc.guid = m.sender
        LEFT JOIN {$n['auth']}.account a ON a.id = sc.account
        LEFT JOIN {$n['world']}.creature_template ct ON m.messageType = 3 AND ct.entry = m.sender
        LEFT JOIN {$n['world']}.creature_template_locale cl ON cl.entry = ct.entry AND cl.locale = 'deDE'
        WHERE m.receiver = $guid AND m.expire_time > UNIX_TIMESTAMP() ORDER BY m.deliver_time DESC, m.id DESC LIMIT 150");
    if (!$mails) return function_exists('sw_leer') ? sw_leer('postfach', ['klein' => true]) : '<p class="sw-pf-leer">Das Postfach ist leer.</p>';
    $anh = [];
    foreach (sw_lm_rows($db, "SELECT mi.mail_id, ii.itemEntry, ii.count FROM {$n['char']}.mail_items mi JOIN {$n['char']}.item_instance ii ON ii.guid = mi.item_guid
        WHERE mi.receiver = $guid") as $r) {
        $anh[(int) $r['mail_id']][] = [(int) $r['itemEntry'], (int) $r['count']];
    }
    // Briefe des Auktionshauses nennen die Ware nur als Nummer im Betreff
    $ids = [];
    foreach ($anh as $l) foreach ($l as [$e]) $ids[] = $e;
    foreach ($mails as $m) if ((int) $m['messageType'] === 2) $ids[] = (int) explode(':', (string) $m['subject'])[0];
    $waren = sw_pf_waren($db, $ids);
    $jetzt = time();
    $da = $weg = '';
    foreach ($mails as $m) {
        $id = (int) $m['id'];
        $typ = (int) $m['messageType'];
        $neu = ((int) $m['checked'] & 1) === 0;
        $text = '';
        if ($typ === 2) {
            $s = array_map('intval', explode(':', (string) $m['subject']) + [0, 0, 0, 0, 0]);
            $b = explode(':', trim((string) $m['body'])) + ['', 0, 0, 0, 0];
            $w = $waren[$s[0]] ?? ['entry' => $s[0], 'name' => 'Gegenstand ' . $s[0], 'q' => 1];
            $von = 'Auktionshaus' . (isset(SW_PF_HAUS[(int) $m['sender']]) ? ' (' . SW_PF_HAUS[(int) $m['sender']] . ')' : '');
            $betreff = esc_html((SW_PF_AH[$s[2]] ?? 'Auktionshaus') . ': ') . sw_pf_ware($w, max(1, $s[4]));
            $z = [];
            if ((int) $b[1] > 0) $z[] = ['Gebot', sw_pf_geld((int) $b[1])];
            if ((int) $b[2] > 0) $z[] = ['Sofortkauf', sw_pf_geld((int) $b[2])];
            if (in_array($s[2], [2, 6], true)) {
                if ((int) $b[3] > 0) $z[] = ['Einlage zurück', sw_pf_geld((int) $b[3])];
                if ((int) $b[4] > 0) $z[] = ['Gebühr des Auktionshauses', '− ' . sw_pf_geld((int) $b[4])];
            }
            $satz = [0 => 'Jemand hat mehr geboten – dein Gebot liegt diesem Brief bei.', 1 => 'Du hast die Auktion gewonnen, die Ware liegt bei.',
                2 => 'Deine Ware ist verkauft, der Erlös liegt bei.', 3 => 'Niemand hat gekauft – die Ware liegt wieder bei.',
                4 => 'Der Verkäufer hat die Auktion abgebrochen, dein Gebot liegt bei.', 5 => 'Du hast die Auktion zurückgezogen, die Ware liegt bei.',
                6 => 'Deine Ware ist verkauft. Das Gold kommt mit einem zweiten Brief, etwa eine Stunde später.'][$s[2]] ?? '';
            $text = ($satz !== '' ? '<p>' . esc_html($satz) . '</p>' : '');
            if ($z) $text .= '<dl class="sw-pf-dl">' . implode('', array_map(fn($x) => '<div><dt>' . esc_html($x[0]) . '</dt><dd>' . $x[1] . '</dd></div>', $z)) . '</dl>';
        } else {
            if ($typ === 0) {
                $von = $m['sname'] !== null ? ((int) $m['sbot'] ? '<a href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $m['sname']) . '/')) . '">'
                    . (function_exists('sw_p_class_span') ? sw_p_class_span((int) $m['sclass'], (string) $m['sname']) : esc_html($m['sname'])) . '</a>' : esc_html($m['sname'])) : 'Unbekannt';
                // Briefpapier der Spielleitung (z. B. Lieferungen aus dem Shop der Website – als Absender steht dort der Empfänger selbst)
                if ((int) $m['stationery'] === 61) $von = 'Silberwacht <span class="sw-pf-tag">Spielleitung</span>';
            } else {
                $von = $typ === 3 && $m['npc'] ? esc_html(sw_lm_fix_text((string) $m['npc'])) : ($typ === 5 ? 'Kalender' : 'Azeroth');
            }
            $roh = trim((string) $m['subject']);
            $betreff = $roh !== '' ? sw_pf_text($roh) : '<span class="sw-muted">' . ($typ === 3 ? 'Brief von ' . wp_strip_all_tags($von) : 'ohne Betreff') . '</span>';
            $koerper = trim((string) $m['body']);
            $text = $koerper !== '' ? '<p class="sw-pf-brief">' . sw_pf_text($koerper) . '</p>'
                : ((int) $m['mailTemplateId'] > 0 ? '<p class="sw-muted">Den Text dieses Briefs kennt nur das Spiel – du liest ihn am Briefkasten.</p>' : '');
        }
        $bei = [];
        foreach ($anh[$id] ?? [] as [$e, $cnt]) $bei[] = sw_pf_ware($waren[$e] ?? ['entry' => $e, 'name' => 'Gegenstand ' . $e, 'q' => 1], $cnt);
        if ($bei) $text .= '<p class="sw-pf-bei"><span>Anhang</span> ' . implode(' · ', $bei) . '</p>';
        if ((int) $m['money'] > 0) $text .= '<p class="sw-pf-bei"><span>Gold</span> ' . sw_pf_geld((int) $m['money']) . '</p>';
        if ((int) $m['cod'] > 0) $text .= '<p class="sw-pf-bei is-cod"><span>Nachnahme</span> ' . sw_pf_geld((int) $m['cod']) . ' – wird beim Abholen fällig</p>';
        $marken = ($bei ? '<span class="sw-pf-m" title="Anhang">◆ ' . count($bei) . '</span>' : '') . ((int) $m['money'] > 0 ? '<span class="sw-pf-m is-gold">' . sw_pf_geld((int) $m['money']) . '</span>' : '')
            . ((int) $m['cod'] > 0 ? '<span class="sw-pf-m is-cod">Nachnahme</span>' : '');
        $kommt = (int) $m['deliver_time'] > $jetzt;
        $zeile = '<details class="sw-pf-mail' . ($neu && !$kommt ? ' is-neu' : '') . ($typ === 2 ? ' is-ah' : '') . '"><summary>'
            . '<span class="sw-pf-punkt" aria-hidden="true"></span><span class="sw-pf-von">' . $von . '</span><span class="sw-pf-betreff">' . $betreff . '</span>'
            . '<span class="sw-pf-marken">' . $marken . '</span>'
            . '<time datetime="' . esc_attr(gmdate('c', (int) $m['deliver_time'])) . '">' . esc_html($kommt ? 'kommt ' . wp_date('G:i', (int) $m['deliver_time']) . ' Uhr' : wp_date('j. M, G:i', (int) $m['deliver_time'])) . '</time>'
            . '</summary><div class="sw-pf-innen">' . ($text !== '' ? $text : '<p class="sw-muted">Kein Text.</p>')
            . '<p class="sw-pf-fuss">' . ($neu ? 'Im Spiel noch ungelesen · ' : '') . 'verfällt in ' . esc_html(sw_pf_rest((int) $m['expire_time'] - $jetzt)) . '</p></div></details>';
        if ($kommt) $weg .= $zeile; else $da .= $zeile;
    }
    return ($da !== '' ? '<div class="sw-pf-liste">' . $da . '</div>' : (function_exists('sw_leer') ? sw_leer('postfach', ['klein' => true]) : '<p class="sw-pf-leer">Das Postfach ist leer.</p>'))
        . ($weg !== '' ? '<h3 class="sw-pf-h3">Noch unterwegs</h3><div class="sw-pf-liste is-weg">' . $weg . '</div>' : '');
}

// ---------------------------------------------------------------- Auktionen
function sw_pf_auktionen_html($db, int $guid): string {
    $n = sw_lm_db_names();
    $jetzt = time();
    $sel = "SELECT ah.id, ah.houseid, ah.buyoutprice, ah.startbid, ah.lastbid, ah.buyguid, ah.itemowner, ah.time, ii.count, ii.itemEntry
        FROM {$n['char']}.auctionhouse ah JOIN {$n['char']}.item_instance ii ON ii.guid = ah.itemguid WHERE ah.time > UNIX_TIMESTAMP() AND ";
    $eigene = sw_lm_rows($db, $sel . "ah.itemowner = $guid ORDER BY (ah.buyguid > 0) DESC, ah.time LIMIT 200");
    $gebote = sw_lm_rows($db, $sel . "ah.buyguid = $guid ORDER BY ah.time LIMIT 100");
    $seit = $jetzt - 14 * DAY_IN_SECONDS;
    $verk = sw_lm_rows($db, "SELECT zeit, haus, entry, menge, preis, (verkaeufer = $guid) AS meins FROM {$n['char']}.sw_ah_verkauf
        WHERE (verkaeufer = $guid OR kaeufer = $guid) AND zeit > $seit ORDER BY zeit DESC LIMIT 60");
    $waren = sw_pf_waren($db, array_merge(array_column($eigene, 'itemEntry'), array_column($gebote, 'itemEntry'), array_column($verk, 'entry')));
    $w = fn(int $e, int $cnt) => sw_pf_ware($waren[$e] ?? ['entry' => $e, 'name' => 'Gegenstand ' . $e, 'q' => 1], $cnt);
    $haus = fn(int $h) => esc_html(SW_PF_HAUS[$h] ?? '');
    $tab = fn(array $kopf, string $zeilen) => '<div class="sw-table-wrap"><table class="sw-table sw-pf-tab"><thead><tr>' . implode('', array_map(fn($k) => '<th>' . esc_html($k) . '</th>', $kopf))
        . '</tr></thead><tbody>' . $zeilen . '</tbody></table></div>';
    $h = '';

    $z = '';
    foreach ($eigene as $a) {
        $geb = (int) $a['buyguid'] > 0;
        $z .= '<tr' . ($geb ? ' class="is-gebot"' : '') . '><td>' . $w((int) $a['itemEntry'], (int) $a['count']) . '</td><td>' . ($geb ? sw_pf_geld((int) $a['lastbid']) . ' <span class="sw-pf-tag is-gut">Gebot</span>'
            : '<span class="sw-muted">ab ' . sw_pf_geld((int) $a['startbid']) . '</span>') . '</td><td>' . ((int) $a['buyoutprice'] > 0 ? sw_pf_geld((int) $a['buyoutprice']) : '–')
            . '</td><td>' . esc_html(sw_pf_rest((int) $a['time'] - $jetzt)) . '</td><td>' . $haus((int) $a['houseid']) . '</td></tr>';
    }
    $h .= '<h3 class="sw-pf-h3">Laufende Auktionen <small>' . count($eigene) . '</small></h3>'
        . ($z !== '' ? $tab(['Ware', 'Gebot', 'Sofortkauf', 'Läuft noch', 'Haus'], $z) : '<p class="sw-pf-leer">Dieser Held bietet gerade nichts an.</p>');

    if ($gebote) {
        $z = '';
        foreach ($gebote as $a) {
            $z .= '<tr><td>' . $w((int) $a['itemEntry'], (int) $a['count']) . '</td><td>' . sw_pf_geld((int) $a['lastbid']) . ' <span class="sw-pf-tag is-gut">Höchstgebot</span></td><td>'
                . ((int) $a['buyoutprice'] > 0 ? sw_pf_geld((int) $a['buyoutprice']) : '–') . '</td><td>' . esc_html(sw_pf_rest((int) $a['time'] - $jetzt)) . '</td><td>' . $haus((int) $a['houseid']) . '</td></tr>';
        }
        $h .= '<h3 class="sw-pf-h3">Deine Gebote <small>' . count($gebote) . '</small></h3>' . $tab(['Ware', 'Dein Gebot', 'Sofortkauf', 'Läuft noch', 'Haus'], $z);
    }

    if ($verk) {
        $z = '';
        $ein = $aus = 0;
        foreach ($verk as $v) {
            $meins = (int) $v['meins'] === 1;
            if ($meins) $ein += (int) $v['preis']; else $aus += (int) $v['preis'];
            $z .= '<tr><td>' . esc_html(wp_date('j. M, G:i', (int) $v['zeit'])) . '</td><td><span class="sw-pf-tag ' . ($meins ? 'is-gut">verkauft' : '">gekauft') . '</span></td><td>'
                . $w((int) $v['entry'], (int) $v['menge']) . '</td><td>' . sw_pf_geld((int) $v['preis']) . '</td><td>' . $haus((int) $v['haus']) . '</td></tr>';
        }
        $h .= '<h3 class="sw-pf-h3">Abgeschlossen <small>letzte 14 Tage</small></h3>'
            . '<p class="sw-muted">' . ($ein ? 'Verkauft für ' . sw_pf_geld($ein) . ' (vor der Gebühr des Auktionshauses)' : '') . ($ein && $aus ? ' · ' : '') . ($aus ? 'gekauft für ' . sw_pf_geld($aus) : '') . '</p>'
            . $tab(['Wann', '', 'Ware', 'Preis', 'Haus'], $z);
    }
    return $h;
}

// ---------------------------------------------------------------- Seite
add_shortcode('sw_postfach', function () {
    if (!function_exists('sw_sw_on') || !sw_sw_on('postfach')) return '';
    if (!is_user_logged_in()) {
        return sw_p_notice('Bitte <a href="' . esc_url(wp_login_url(sw_pf_url())) . '">melde dich an</a> – mit deinem Spiel-Account. Dann siehst du hier die Post und die Auktionen deiner Charaktere.');
    }
    if (!headers_sent()) nocache_headers();
    $chars = sw_pf_chars();
    if (!$chars) return function_exists('sw_leer') ? sw_leer('held', ['text' => 'Leg im Spiel einen Helden an – dann hat er auch ein Postfach.'])
        : sw_p_notice('Auf deinem Spiel-Account gibt es noch keine Charaktere. Leg im Spiel einen an – dann hat er auch ein Postfach.');
    $st = sw_pf_status();
    // Der Held aus der Adresse zählt nur, wenn er zu den eigenen gehört
    $wunsch = mb_strtolower(sanitize_text_field(rawurldecode((string) ($_GET['held'] ?? ''))));
    $guid = 0;
    foreach ($chars as $g => $c) if ($wunsch !== '' && mb_strtolower((string) $c['name']) === $wunsch) $guid = $g;
    if (!$guid) {
        foreach ($st['je'] as $g => $s) if ($s['neu'] > 0) { $guid = $g; break; }
        if (!$guid) foreach ($st['je'] as $g => $s) if ($s['briefe'] + $s['auktionen'] + $s['gebote'] + $s['unterwegs'] > 0) { $guid = $g; break; }
        if (!$guid) $guid = (int) array_key_first($chars);
    }
    $held = $chars[$guid];

    $reiter = '';
    foreach ($chars as $g => $c) {
        $s = $st['je'][$g] ?? [];
        $farbe = defined('SW_P_CLASS') ? (SW_P_CLASS[(int) $c['class']][1] ?? '') : '';
        $reiter .= '<a class="sw-pf-reiter' . ($g === $guid ? ' is-an' : '') . '" href="' . esc_url(sw_pf_url((string) $c['name'])) . '"' . ($g === $guid ? ' aria-current="page"' : '') . '>'
            . '<b' . ($farbe !== '' ? ' style="color:' . esc_attr($farbe) . '"' : '') . '>' . esc_html($c['name']) . '</b><small>Stufe ' . (int) $c['level'] . '</small>'
            . (($s['neu'] ?? 0) ? '<i class="is-neu" title="ungelesene Briefe">' . (int) $s['neu'] . '</i>' : '')
            . (($s['mit_gebot'] ?? 0) ? '<i class="is-gebot" title="Auktionen mit Gebot">' . (int) $s['mit_gebot'] . '</i>' : '') . '</a>';
    }
    $db = sw_lm_connect();
    if (!$db) return sw_p_notice('Die Spieldatenbank ist gerade nicht erreichbar.');
    $t = sw_pf_status_text($st['je'][$guid] ?? []);
    try {
        $post = sw_pf_post_html($db, $guid);
        $ah = sw_pf_auktionen_html($db, $guid);
    } catch (Throwable $e) {
        error_log('[sw-postfach] ' . $e->getMessage());
        $post = $ah = sw_p_notice('Das ließ sich gerade nicht laden.');
    }
    mysqli_close($db);
    return '<div class="sw-pf"><nav class="sw-pf-reiterleiste" aria-label="Deine Charaktere">' . $reiter . '</nav>'
        . '<p class="sw-pf-hinweis">Du siehst hier, was im Spiel im Briefkasten und im Auktionshaus von <a href="' . esc_url(home_url('/charakter/' . rawurlencode((string) $held['name']) . '/')) . '">'
        . esc_html($held['name']) . '</a> liegt. Die Website ändert nichts: Lesen, Abholen und Bieten geschieht weiter im Spiel.</p>'
        . '<section id="post" class="sw-pf-teil"><h2>Postfach <small>' . esc_html($t['post']) . '</small></h2>' . $post . '</section>'
        . '<section id="auktionen" class="sw-pf-teil"><h2>Auktionen <small>' . esc_html($t['ah']) . '</small></h2>' . $ah . '</section></div>';
});

add_action('wp_enqueue_scripts', function () {
    if (is_page(SW_PF_PAGE) && function_exists('sw_sw_asset')) wp_enqueue_style('sw-pf', sw_sw_asset('postfach.css'), [], null);
});
