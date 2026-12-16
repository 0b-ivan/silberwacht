<?php
/*
 * Funktion „tabularasa“ – Tabula rasa: Nullpunkt & Stunde null aus dem wp-admin (nur manage_options):
 * Seite „Tabula rasa“ (admin.php?page=sw-tabularasa, ohne Menüeintrag; Oberfläche: Server-Verwaltung → Sicherungen). Die Website führt nichts selbst aus: sie legt Aufträge als Datei in
 * /srv/nullpunkt-auftraege ab (Bind-Mount von <ablage>/auftraege, compose.yaml). Auf dem VM-Host nimmt systemd
 * (sw-tabularasa.path → werkzeuge/sw-tabularasa.sh) den Auftrag an und ruft sw-nullpunkt.sh bzw. sw-stunde-null.sh auf.
 * Status, Schritte (Fortschritt), Log und die Liste der Nullpunkte kommen als Dateien zurück; ein Live-Block fragt per AJAX nach. Einrichten: werkzeuge/sw-tabularasa.sh installieren
 */
defined('ABSPATH') || exit;

const SW_NP_DIR = '/srv/nullpunkt-auftraege';
const SW_NP_BEFEHLE = [
    'liste'       => 'Liste aktualisieren',
    'sichern'     => 'Nullpunkt sichern',
    'zurueck'     => 'Zurücksetzen',
    'loeschen'    => 'Nullpunkt löschen',
    'stunde-null' => 'Stunde null',
    'werkzustand' => 'Werkzustand',
    'karten'      => 'Begleiter-Karten nachholen',
    // Erweiterungswechsel (features/erweiterung.php → werkzeuge/sw-erweiterung.sh)
    'erweiterung-stand'    => 'Erweiterung: Stand',
    'erweiterung-pruefen'  => 'Erweiterung: Vorab-Prüfung',
    'erweiterung-sichern'  => 'Erweiterung: Sicherung vor den Ereignissen',
    'erweiterung-wechseln' => 'Erweiterungswechsel',
    'erweiterung-zurueck'  => 'Erweiterung: Rücksprung',
];

function sw_np_bereit(): bool {
    return is_dir(SW_NP_DIR) && is_writable(SW_NP_DIR);
}

/** Aufträge (neueste zuerst): id, zustand (wartet|laeuft|fertig|fehler), befehl, name, nutzer, begonnen, beendet, rc. */
function sw_np_auftraege(int $max = 10): array {
    $out = [];
    foreach (glob(SW_NP_DIR . '/*.{auftrag,laeuft,status}', GLOB_BRACE) ?: [] as $f) {
        $ext = substr(strrchr($f, '.'), 1);
        $id = basename($f, '.' . $ext);
        $a = $out[$id] ?? ['id' => $id, 'zustand' => '', 'befehl' => '', 'name' => '', 'nutzer' => '', 'begonnen' => '', 'beendet' => '', 'rc' => ''];
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            [$k, $v] = array_pad(explode('=', $l, 2), 2, '');
            if (array_key_exists($k, $a) && $k !== 'id') $a[$k] = $v;
        }
        if ($ext === 'auftrag' && $a['zustand'] === '') $a['zustand'] = 'wartet';
        if ($ext === 'laeuft' && $a['zustand'] === '') $a['zustand'] = 'laeuft';
        $out[$id] = $a;
    }
    krsort($out);
    return array_slice($out, 0, $max, true);
}

function sw_np_aktiv(): ?array {
    foreach (sw_np_auftraege(5) as $a) if (in_array($a['zustand'], ['wartet', 'laeuft'], true)) return $a;
    return null;
}

/** Liste der Nullpunkte aus <dir>/liste (schreibt der Auftragsläufer): [[name, groesse, erstellt, accounts, chars, git, laufend]], Kopf. */
function sw_np_liste(): array {
    $f = SW_NP_DIR . '/liste';
    $kopf = ['stand' => '', 'frei' => ''];
    $rows = [];
    foreach (is_file($f) ? (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $l) {
        if ($l[0] === '#') { [$k, $v] = array_pad(explode('=', substr($l, 1), 2), 2, ''); $kopf[$k] = $v; continue; }
        $t = array_pad(explode("\t", $l), 7, '');
        $rows[] = ['name' => $t[0], 'groesse' => $t[1], 'erstellt' => $t[2], 'accounts' => $t[3], 'chars' => $t[4], 'git' => $t[5], 'laufend' => $t[6]];
    }
    return [$rows, $kopf];
}

/** Auftrag ablegen – atomar (erst .tmp, dann umbenennen; der Pfad-Wächter reagiert erst auf *.auftrag). */
function sw_np_auftrag(string $befehl, string $name = '', array $optionen = []) {
    if (!isset(SW_NP_BEFEHLE[$befehl])) return new WP_Error('np', 'Unbekannter Befehl.');
    if ($name !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name)) return new WP_Error('np', 'Name nur aus Buchstaben, Ziffern, Punkt und Strich (höchstens 64 Zeichen).');
    if (!sw_np_bereit()) return new WP_Error('np', 'Der Auftragsordner fehlt oder ist nicht beschreibbar – auf der VM: werkzeuge/sw-tabularasa.sh installieren, dann docker compose up -d cms.');
    if (sw_np_aktiv()) return new WP_Error('np', 'Es läuft schon ein Auftrag – bitte warten, bis er fertig ist.');
    $id = gmdate('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6);
    $opt = implode(' ', array_filter(array_map('sanitize_key', $optionen)));
    $inhalt = "befehl=$befehl\nname=$name\noptionen=$opt\nnutzer=" . sanitize_user(wp_get_current_user()->user_login, true) . "\n";
    $tmp = SW_NP_DIR . "/$id.tmp";
    if (file_put_contents($tmp, $inhalt) === false || !rename($tmp, SW_NP_DIR . "/$id.auftrag")) {
        @unlink($tmp);
        return new WP_Error('np', 'Der Auftrag konnte nicht geschrieben werden.');
    }
    return $id;
}

function sw_np_log(string $id, int $zeilen = 40): string {
    $f = SW_NP_DIR . '/' . preg_replace('/[^A-Za-z0-9._-]/', '', $id) . '.log';
    if (!is_file($f)) return '';
    $l = file($f, FILE_IGNORE_NEW_LINES) ?: [];
    return implode("\n", array_slice($l, -$zeilen));
}

/** Schritte eines Auftrags aus <id>.fortschritt (Zeit<TAB>Text) und Zwischenstand aus .detail; phase = [n, m] aus „Phase n/m“. */
function sw_np_fortschritt(string $id): array {
    $id = preg_replace('/[^A-Za-z0-9._-]/', '', $id);
    $f = SW_NP_DIR . "/$id.fortschritt";
    $schritte = [];
    foreach (is_file($f) ? (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $l) {
        [$zeit, $text] = array_pad(explode("\t", $l, 2), 2, '');
        $schritte[] = ['zeit' => $zeit, 'text' => $text];
    }
    $phase = null;
    foreach (array_reverse($schritte) as $st) {
        if (preg_match('~Phase (\d+)/(\d+)~', $st['text'], $m)) { $phase = [(int) $m[1], (int) $m[2]]; break; }
    }
    $detail = is_file("$f.detail") ? trim((string) file_get_contents("$f.detail")) : '';
    return ['schritte' => $schritte, 'detail' => $detail, 'phase' => $phase];
}

/** Erwartete Phasen je Befehl – damit man vorher sieht, was noch kommt. */
function sw_np_plan(string $befehl): array {
    return [
        'stunde-null' => ['Vorbereiten (Sicherung vor-stunde-null, Karten in den Kartenpool, Datenbanken leeren, Dateien aufräumen)', 'Stack starten', 'Playerbots erschafft die Bots', 'Begleiter-Karten aus dem Kartenpool, Rest über OpenRouter', 'Weltbeginn (Geschichte des Warmlaufens löschen, Neuigkeit anlegen)', 'Einfrieren als Nullpunkt'],
        'werkzustand' => ['Klassen-Register prüfen', 'Sicherung vor-werkzustand (dazu das Arbeitsbrett als Datei)', 'Ältere Nullpunkte löschen bzw. behalten', 'Stunde null mit allem: Konten, Spieler, Ehrenhalle, Arbeitsbrett, Startphase', 'Tag 1 (Prolog nach Warcraft III folgt mit SW-499)', 'Selbsttest'],
        'zurueck'     => ['Dienste anhalten', 'Datenbanken löschen und einspielen', 'Volumes und Karten ersetzen', 'Stack starten'],
        'sichern'     => ['Dienste anhalten (entfällt bei „im Betrieb“)', 'Datenbanken dumpen', 'Volumes und Karten packen', 'Dienste starten'],
        'karten'      => ['Karten für Bots ohne Karte schreiben', 'Verwaiste Karten entfernen'],
        'erweiterung-wechseln' => ['Prüfen', 'Countdown im Spiel', 'Kalte Sicherung', 'Phase setzen', 'Bot-Konten', 'Konten anheben, Vorhut', 'Start', 'Kontrolle', 'Ansage'],
        'erweiterung-sichern'  => ['Ansage', 'Kalte Sicherung', 'Dienste starten'],
        'erweiterung-zurueck'  => ['Phase zurücksetzen', 'Dienste anhalten', 'Datenbanken einspielen', 'Volumes ersetzen', 'Stack starten'],
    ][$befehl] ?? [];
}

/** HTML des Live-Blocks für einen laufenden Auftrag (Seite und AJAX). */
function sw_np_live_html(array $a): string {
    $lbl = SW_NP_BEFEHLE[$a['befehl']] ?? $a['befehl'];
    $fs = sw_np_fortschritt($a['id']);
    $h = '<div class="notice notice-warning inline" style="padding:.8em 1em"><p style="margin:0 0 .5em"><span class="spinner is-active" style="float:none;margin:0 .4em 0 0"></span>'
        . '<strong>' . esc_html($lbl) . ($a['name'] !== '' ? ' „' . esc_html($a['name']) . '“' : '') . '</strong> ';
    if ($a['zustand'] === 'wartet') {
        $h .= 'wartet auf den Host (Auftrag ' . esc_html($a['id']) . '). Dauert das länger als eine Minute, läuft <code>sw-tabularasa.path</code> auf der VM nicht.';
    } else {
        $t = strtotime($a['begonnen']);
        $h .= 'läuft seit ' . esc_html(sw_np_zeit($a['begonnen'])) . ($t ? ' (' . esc_html(human_time_diff($t)) . ')' : '') . '.';
    }
    $h .= ' <span id="sw-np-netz"></span></p>';
    if ($fs['phase']) {
        [$n, $m] = $fs['phase'];
        $pct = max(3, (int) round(($n - 1) / max(1, $m) * 100 + 100 / max(1, $m) * 0.5));
        $h .= '<div style="background:#dcdcde;border-radius:4px;height:14px;overflow:hidden;margin:.3em 0 .6em;max-width:640px"><div style="background:#2271b1;height:100%;width:' . $pct . '%;transition:width .5s"></div></div>'
            . '<p style="margin:0 0 .5em"><strong>Phase ' . $n . ' von ' . $m . '</strong></p>';
    }
    $plan = sw_np_plan($a['befehl']);
    if ($plan && !$fs['phase']) {
        $h .= '<p style="margin:0 0 .3em"><em>Geplante Schritte:</em> ' . esc_html(implode(' → ', $plan)) . '</p>';
    }
    if ($fs['schritte']) {
        $h .= '<ol style="margin:.2em 0 .4em 1.4em;max-height:14em;overflow:auto">';
        $last = count($fs['schritte']) - 1;
        foreach ($fs['schritte'] as $i => $st) {
            $akt = $i === $last;
            $h .= '<li style="margin:.1em 0;' . ($akt ? 'font-weight:600' : 'color:#50575e') . '"><code style="font-size:11px;background:none;padding:0">' . esc_html($st['zeit']) . '</code> '
                . ($akt ? '⏳ ' : '✓ ') . esc_html($st['text']);
            if ($akt && $fs['detail'] !== '') $h .= '<br><span style="font-weight:400;color:#1d2327">↳ ' . esc_html($fs['detail']) . '</span>';
            $h .= '</li>';
        }
        $h .= '</ol>';
    } elseif ($a['zustand'] !== 'wartet') {
        $h .= '<p style="margin:0 0 .4em">Noch keine Schrittmeldung – das Skript startet gerade.</p>';
    }
    $log = sw_np_log($a['id'], 15);
    if ($log !== '') $h .= '<details><summary>Letzte Log-Zeilen</summary><pre style="max-height:12em;overflow:auto;background:#1d2327;color:#dcdcde;padding:.6em .8em;font-size:12px;margin:.3em 0 0">' . esc_html($log) . '</pre></details>';
    $h .= '<p class="description" style="margin:.5em 0 0">Beim Zurücksetzen und bei Stunde null ist die Website zwischendurch einige Minuten nicht erreichbar; diese Anzeige holt sich alle 5 Sekunden den Stand und wartet so lange. '
        . 'Nach einem Zurücksetzen bist du abgemeldet (die Anmeldesitzung gehört zum alten Stand) – einfach neu anmelden.</p></div>';
    return $h;
}

add_action('wp_ajax_sw_np_status', function () {
    if (!current_user_can('manage_options') || !check_ajax_referer('sw_np_status', 'n', false)) wp_send_json_error('nicht erlaubt', 403);
    $a = sw_np_bereit() ? sw_np_aktiv() : null;
    wp_send_json_success(['aktiv' => (bool) $a, 'html' => $a ? sw_np_live_html($a) : '']);
});

// ---------------------------------------------------------------- Admin
add_action('admin_menu', function () {
    // ohne Menüeintrag (seit 21.11.2026), nur über admin.php?page=sw-tabularasa – Oberfläche: Server-Verwaltung → Sicherungen
    add_submenu_page('', 'Tabula rasa', 'Tabula rasa', 'manage_options', 'sw-tabularasa', 'sw_np_admin_page');
}, 20);

/** POST verarbeiten (vor der Ausgabe, damit danach umgeleitet werden kann – kein doppeltes Absenden per F5). */
add_action('admin_init', function () {
    if (empty($_POST['sw_np_aktion']) || !current_user_can('manage_options')) return;
    check_admin_referer('sw_np');
    $aktion = sanitize_key(wp_unslash($_POST['sw_np_aktion']));
    $name = trim(sanitize_text_field(wp_unslash($_POST['sw_np_name'] ?? '')));
    $best = trim(sanitize_text_field(wp_unslash($_POST['sw_np_bestaetigung'] ?? '')));
    $opt = array_map('sanitize_key', (array) wp_unslash($_POST['sw_np_opt'] ?? []));
    $r = null;
    switch ($aktion) {
        case 'liste':  $r = sw_np_auftrag('liste'); break;
        case 'karten': $r = sw_np_auftrag('karten'); break;
        case 'sichern':
            $r = sw_np_auftrag('sichern', $name !== '' ? $name : gmdate('Ymd-Hi'), $opt);
            break;
        case 'loeschen':
            $r = $best === $name && $name !== '' ? sw_np_auftrag('loeschen', $name) : new WP_Error('np', 'Zum Löschen den Namen des Nullpunkts genau eintippen.');
            break;
        case 'zurueck':
            $r = mb_strtolower($best) === 'nullpunkt' && $name !== '' ? sw_np_auftrag('zurueck', $name, $opt) : new WP_Error('np', 'Zur Bestätigung „Nullpunkt“ eintippen.');
            break;
        case 'werkzustand':
            // SW-507: nur noch in der Verwaltung (Freischalten, Passwort, Realm-Name, signierter Auftrag, Bedenkzeit)
            $r = new WP_Error('np', 'Den Werkzustand gibt es nur in der Verwaltung → Sicherungen (mit Freischalten, Passwort und Bedenkzeit).');
            break;
        case 'stunde-null':
            $r = mb_strtolower($best) === 'nullpunkt' ? sw_np_auftrag('stunde-null', $name !== '' ? $name : 'stunde-null', $opt)
                : new WP_Error('np', 'Zur Bestätigung „Nullpunkt“ eintippen.');
            break;
        default: $r = new WP_Error('np', 'Unbekannte Aktion.');
    }
    set_transient('sw_np_msg_' . get_current_user_id(), is_wp_error($r) ? ['fehler', $r->get_error_message()]
        : ['ok', 'Auftrag „' . SW_NP_BEFEHLE[$aktion] . '“ angenommen (' . $r . '). Der Host nimmt ihn innerhalb weniger Sekunden an.'], 60);
    wp_safe_redirect(admin_url('admin.php?page=sw-tabularasa'));
    exit;
});

function sw_np_zeit(string $iso): string {
    $t = strtotime($iso);
    return $t ? wp_date('d.m.Y H:i', $t) : $iso;
}

function sw_np_admin_page(): void {
    if (!current_user_can('manage_options')) return;
    $msg = get_transient('sw_np_msg_' . get_current_user_id());
    if ($msg) delete_transient('sw_np_msg_' . get_current_user_id());
    $aktiv = sw_np_bereit() ? sw_np_aktiv() : null;
    $auftraege = sw_np_bereit() ? sw_np_auftraege(8) : [];
    [$liste, $kopf] = sw_np_bereit() ? sw_np_liste() : [[], ['stand' => '', 'frei' => '']];
    $dis = $aktiv ? ' disabled' : '';
    $nonce = wp_nonce_field('sw_np', '_wpnonce', true, false);

    echo '<div class="wrap"><h1>Tabula rasa</h1>';
    if ($msg) echo '<div class="notice notice-' . ($msg[0] === 'ok' ? 'success' : 'error') . ' is-dismissible"><p>' . esc_html($msg[1]) . '</p></div>';
    echo '<p><strong>Tabula rasa</strong> setzt den Server auf einen sauberen Stand zurück. Ein <strong>Nullpunkt</strong> ist ein eingefrorener Stand des ganzen Servers: alle Datenbanken (Spiel, Bots, Website, Dashboard), '
        . 'WordPress-Dateien, Begleiter-Karten und -Schlüssel. <strong>Zurücksetzen</strong> bringt genau diesen Stand zurück – alles, was seitdem '
        . 'im Spiel und auf der Website passiert ist, ist dann weg. <strong>Stunde null</strong> macht aus dem laufenden Server einen frisch '
        . 'aufgesetzten (Bots neu gewürfelt, keine Geschichte) und friert ihn als Nullpunkt ein.</p>';
    if (!sw_np_bereit()) {
        echo '<div class="notice notice-error inline"><p>Der Auftragsordner <code>' . esc_html(SW_NP_DIR) . '</code> fehlt oder ist nicht beschreibbar. '
            . 'Auf der VM einmalig: <code>werkzeuge/sw-tabularasa.sh installieren</code>, danach <code>docker compose up -d cms</code>.</p></div></div>';
        return;
    }

    // ---- laufender Auftrag (Live-Block, holt sich per AJAX alle 5 s den Stand – auch über die Zeit, in der die Website steht)
    echo '<div id="sw-np-live">' . ($aktiv ? sw_np_live_html($aktiv) : '') . '</div>';
    if ($aktiv) {
        echo '<script>(function(){var u=' . wp_json_encode(admin_url('admin-ajax.php?action=sw_np_status&n=' . wp_create_nonce('sw_np_status'))) . ',el=document.getElementById("sw-np-live"),weg=0;'
            . 'function tick(){fetch(u,{credentials:"same-origin",cache:"no-store"}).then(function(r){if(!r.ok)throw 0;return r.json()}).then(function(j){'
            . 'if(!j.success){throw 0}weg=0;if(!j.data.aktiv){location.replace(' . wp_json_encode(admin_url('admin.php?page=sw-tabularasa')) . ');return}'
            . 'el.innerHTML=j.data.html;setTimeout(tick,5000)}).catch(function(){weg++;var n=document.getElementById("sw-np-netz");'
            . 'if(n)n.textContent="– Website gerade nicht erreichbar (Dienste stehen), versuche weiter … "+weg;setTimeout(tick,5000)})}'
            . 'setTimeout(tick,5000)})()</script>';
    }

    // ---- Liste der Nullpunkte
    echo '<h2>Vorhandene Nullpunkte</h2>';
    echo '<p class="description">Stand der Liste: ' . ($kopf['stand'] ? esc_html(sw_np_zeit($kopf['stand'])) : 'noch nie geschrieben')
        . ($kopf['frei'] ? ' · frei auf der Platte: ' . esc_html($kopf['frei']) : '') . ' &nbsp; '
        . '<form method="post" style="display:inline">' . $nonce . '<input type="hidden" name="sw_np_aktion" value="liste">'
        . '<button class="button button-small"' . $dis . '>Liste aktualisieren</button></form></p>';
    if (!$liste) {
        echo '<p>Noch kein Nullpunkt vorhanden.</p>';
    } else {
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Name</th><th>Erstellt</th><th>Größe</th><th>Accounts</th><th>Charaktere</th><th>Code-Stand</th><th></th></tr></thead><tbody>';
        foreach ($liste as $n) {
            echo '<tr><td><strong>' . esc_html($n['name']) . '</strong>' . ($n['laufend'] === '1' ? '<br><small>im Betrieb gesichert (nicht ganz konsistent)</small>' : '') . '</td>'
                . '<td>' . esc_html(sw_np_zeit($n['erstellt'])) . '</td><td>' . esc_html($n['groesse']) . '</td><td>' . esc_html($n['accounts']) . '</td>'
                . '<td>' . esc_html($n['chars']) . '</td><td><code>' . esc_html($n['git']) . '</code></td>'
                . '<td><form method="post" onsubmit="return confirm(' . esc_attr(wp_json_encode('Nullpunkt „' . $n['name'] . '“ endgültig löschen?')) . ')">' . $nonce
                . '<input type="hidden" name="sw_np_aktion" value="loeschen"><input type="hidden" name="sw_np_name" value="' . esc_attr($n['name']) . '">'
                . '<input type="hidden" name="sw_np_bestaetigung" value="' . esc_attr($n['name']) . '">'
                . '<button class="button button-small button-link-delete"' . $dis . '>Löschen</button></form></td></tr>';
        }
        echo '</tbody></table>';
    }

    echo '<div style="display:flex;flex-wrap:wrap;gap:1.5rem;margin-top:1.5rem;align-items:flex-start">';

    // ---- Sichern
    echo '<div class="card" style="max-width:420px;flex:1 1 320px"><h2>Nullpunkt sichern</h2>'
        . '<p>Friert den jetzigen Stand ein. Spielserver und Website stehen dabei etwa 3–5 Minuten (der Weltserver braucht beim Anhalten bis zu 3 Minuten).</p>'
        . '<form method="post">' . $nonce . '<input type="hidden" name="sw_np_aktion" value="sichern">'
        . '<p><label>Name<br><input type="text" name="sw_np_name" class="regular-text" pattern="[A-Za-z0-9._-]{1,64}" placeholder="' . esc_attr(gmdate('Ymd-Hi')) . '"></label></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="laufend"> Im Betrieb sichern (nichts anhalten; schneller, aber Bots schreiben währenddessen weiter – gut für Proben, nicht für den echten Nullpunkt)</label></p>'
        . '<p><button class="button button-primary"' . $dis . '>Nullpunkt sichern</button></p></form></div>';

    // ---- Zurücksetzen
    echo '<div class="card" style="max-width:420px;flex:1 1 320px"><h2>Auf einen Nullpunkt zurücksetzen</h2>'
        . '<p><strong>Alles seit dem Nullpunkt geht verloren</strong> – Charaktere, Erfolge, Post, Zeitungsausgaben, Ruhmespunkte, Konten, die seitdem dazukamen. '
        . 'Dauer etwa 5–10 Minuten, Spielserver und Website sind dabei nicht erreichbar. Danach bitte neu anmelden.</p>'
        . '<form method="post">' . $nonce . '<input type="hidden" name="sw_np_aktion" value="zurueck">'
        . '<p><label>Nullpunkt<br><select name="sw_np_name">';
    foreach ($liste as $n) echo '<option value="' . esc_attr($n['name']) . '">' . esc_html($n['name'] . ' (' . sw_np_zeit($n['erstellt']) . ')') . '</option>';
    echo '</select></label></p>'
        . '<p><label>Zur Bestätigung <code>Nullpunkt</code> eintippen<br><input type="text" name="sw_np_bestaetigung" class="regular-text" autocomplete="off"></label></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="ohne-welt" checked> Weltdatenbank nicht neu einspielen (Stammdaten, ändern sich im Betrieb nicht – spart Minuten)</label></p>'
        . '<p><button class="button button-primary"' . $dis . ($liste ? '' : ' disabled') . '>Zurücksetzen</button></p></form></div>';

    // ---- Stunde null
    echo '<div class="card" style="max-width:420px;flex:1 1 320px"><h2>Stunde null</h2>'
        . '<p>Macht aus dem laufenden Server einen frisch aufgesetzten: alle Spielkonten außer ADM, IVAN, SOAPADMIN, AHBOT und MEDVIDEC weg, alle Charaktere außer den '
        . 'AH-Bot-Vorlagen weg, keine Erfolge, Post, Gilden, Chroniken; Website ohne Zeitung, Taverne, Statistik und Ruhm (Nutzer admin, ivan, medvidec bleiben). '
        . 'Dann startet der Server, Playerbots erschafft neue Bots, die Begleiter-Karten kommen aus dem Kartenpool (alte Karten werden vorher eingelagert; '
        . 'eine Karte hängt nur an Rasse, Klasse, Geschlecht und Persönlichkeit) – nur was dem Pool fehlt, schreibt OpenRouter (unter 1 €), der „Weltbeginn“ löscht die Geschichte des Warmlaufens (Website zählt ab da, erste Zeitung wird eine leise Erste Ausgabe) und der Stand wird als Nullpunkt eingefroren. '
        . 'Vorher entsteht automatisch die Sicherung <code>vor-stunde-null-…</code>.</p>'
        . '<p><strong>Dauer 20–40 Minuten.</strong> Spielserver und Website stehen am Anfang und am Ende je einige Minuten.</p>'
        . '<form method="post">' . $nonce . '<input type="hidden" name="sw_np_aktion" value="stunde-null">'
        . '<p><label>Name des neuen Nullpunkts<br><input type="text" name="sw_np_name" class="regular-text" pattern="[A-Za-z0-9._-]{1,64}" value="stunde-null"></label>'
        . '<br><span class="description">Gibt es den Namen schon, bricht der Auftrag ab – vorher löschen oder anders nennen.</span></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="chars-behalten"> Charaktere der behaltenen Konten behalten (samt Ausrüstung; Post und Erfolge gehen trotzdem)</label></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="nur-pool"> Ohne OpenRouter – nur Karten aus dem Kartenpool (fehlt etwas, bekommt ein Bot eine Karte, die schon ein anderer Bot gleicher Rasse/Klasse hat)</label></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="spieler-zuruecksetzen"> Spieler zurücksetzen – die Spieler hinter den Bots (Identität, Gedächtnis, Beziehungen) beginnen neu. '
        . 'Ohne Haken bleiben sie, erinnern sich an die alte Welt („vor dem Neustart“) und bekommen die neuen Bot-Konten zugeteilt. Ihre Beiträge, Kommentare und Tipps auf der Website gehen in beiden Fällen.</label></p>'
        . '<p><label><input type="checkbox" name="sw_np_opt[]" value="ehrenhalle-zuruecksetzen"> Ehrenhalle zurücksetzen – alle Tafeln, Büsten und Standbilder verschwinden. '
        . 'Ohne Haken bleibt die Ehrenhalle stehen und bekommt einen neuen Abschnitt im Saal der Zeitalter.</label></p>'
        . '<p><label>Zur Bestätigung <code>Nullpunkt</code> eintippen<br><input type="text" name="sw_np_bestaetigung" class="regular-text" autocomplete="off"></label></p>'
        . '<p><button class="button button-primary"' . $dis . '>Stunde null ausführen</button></p></form></div>';

    // ---- Werkzustand (SW-498; auslösen nur in der Verwaltung, SW-507)
    echo '<div class="card" style="max-width:420px;flex:1 1 320px;border-left:4px solid #b32d2e"><h2>Werkzustand</h2>'
        . '<p>Setzt den Server zurück, als wäre er gerade ausgeliefert: <strong>Tag 1</strong>. Es bleiben nur ein Spielkonto als Admin (ohne Charaktere), '
        . 'die technischen Konten SOAPADMIN und AHBOT und <strong>du</strong> als einziger Website-Nutzer. Dazu bleiben Software, Stammdaten, KI-Vorräte '
        . '(Kartenpool, WDB-Tipps), Einstellungen sowie Seiten und Shop-Aufbau.</p>'
        . '<p>Alles andere geht: alle anderen Konten und Charaktere, das ganze Spielgeschehen und die Weltgeschichte, die Ehrenhalle, die Spieler hinter den Bots, '
        . '<strong>das Arbeitsbrett</strong> samt Meldungen, GM-Tickets und Anhängen, die Client-Berichte, der Kostenverlauf, alle Neuigkeiten, die Shop-Bestellungen und die Logs.</p>'
        . '<p>Vorher entsteht die Sicherung <code>vor-werkzustand-…</code>, das Arbeitsbrett liegt darin zusätzlich als <code>arbeitsbrett.sql</code>. '
        . 'Danach laufen die Schritte der Stunde null, am Ende kommen der Nullpunkt <code>werkzustand-…</code> und ein Selbsttest. '
        . 'Noch nicht dabei: Prolog nach Warcraft III (SW-499), Website aus der Vorlage (SW-503).</p>'
        . '<p><strong>Dauer 25–45 Minuten.</strong></p>'
        . '<p><strong>Auslösen nur in der Verwaltung → Sicherungen</strong> (SW-507). Dort sichern ihn mehrere Stufen ab: erst freischalten (gilt eine Stunde), '
        . 'dann das Passwort des eigenen Spielkontos und den Realm-Namen eingeben; danach laufen 10 Minuten Bedenkzeit mit Ansage im Spiel, in denen jeder GM abbrechen kann. '
        . 'Aufträge ohne Signatur der Verwaltung führt der Server nicht aus.</p></div>';

    // ---- Karten
    echo '<div class="card" style="max-width:420px;flex:1 1 320px"><h2>Begleiter-Karten nachholen</h2>'
        . '<p>Erzeugt Karten und Persönlichkeiten für alle Bots, die noch keine haben (OpenRouter). Nichts wird angehalten; geladen werden sie beim nächsten Weltstart.</p>'
        . '<form method="post">' . $nonce . '<input type="hidden" name="sw_np_aktion" value="karten">'
        . '<p><button class="button"' . $dis . '>Karten erzeugen</button></p></form></div>';
    echo '</div>';

    // ---- Verlauf
    echo '<h2 style="margin-top:2rem">Letzte Aufträge</h2>';
    if (!$auftraege) {
        echo '<p class="description">Noch keine Aufträge.</p>';
    } else {
        $farbe = ['fertig' => '#00a32a', 'fehler' => '#d63638', 'laeuft' => '#dba617', 'wartet' => '#8c8f94'];
        $wort = ['fertig' => 'fertig', 'fehler' => 'Fehler', 'laeuft' => 'läuft', 'wartet' => 'wartet'];
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Begonnen</th><th>Auftrag</th><th>Von</th><th>Zustand</th><th>Beendet</th><th>Log</th></tr></thead><tbody>';
        foreach ($auftraege as $a) {
            $z = $a['zustand'];
            echo '<tr><td>' . esc_html($a['begonnen'] ? sw_np_zeit($a['begonnen']) : '–') . '</td>'
                . '<td>' . esc_html((SW_NP_BEFEHLE[$a['befehl']] ?? $a['befehl']) . ($a['name'] !== '' ? ' „' . $a['name'] . '“' : '')) . '</td>'
                . '<td>' . esc_html($a['nutzer']) . '</td>'
                . '<td><span style="color:' . ($farbe[$z] ?? '#000') . ';font-weight:600">' . esc_html($wort[$z] ?? $z) . '</span>' . ($z === 'fehler' && $a['rc'] !== '' ? ' (rc ' . esc_html($a['rc']) . ')' : '') . '</td>'
                . '<td>' . esc_html($a['beendet'] ? sw_np_zeit($a['beendet']) : '–') . '</td>'
                . '<td><details><summary>anzeigen</summary>';
            $fs = sw_np_fortschritt($a['id']);
            if ($fs['schritte']) {
                echo '<ol style="margin:.3em 0 .3em 1.4em;font-size:12px">';
                foreach ($fs['schritte'] as $st) echo '<li><code style="background:none;padding:0">' . esc_html($st['zeit']) . '</code> ' . esc_html($st['text']) . '</li>';
                echo '</ol>';
            }
            echo '<pre style="max-height:20em;overflow:auto;font-size:12px;white-space:pre-wrap">' . esc_html(sw_np_log($a['id'], 60) ?: '(kein Log)') . '</pre></details></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<p class="description" style="margin-top:1.5rem">Technik: Die Website schreibt nur eine Auftragsdatei; ausgeführt wird auf dem VM-Host durch <code>docker/sw-tabularasa.sh</code> '
        . '(systemd <code>sw-tabularasa.path</code>), der ausschließlich <code>sw-nullpunkt.sh</code> und <code>sw-stunde-null.sh</code> aufruft. '
        . 'Dieselben Befehle gehen auch per SSH auf der VM.</p></div>';
}
