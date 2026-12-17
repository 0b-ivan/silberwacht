<?php
/*
 * Plugin Name: Silberwacht – Neue Funktionen (Schalter)
 * Description: Jede neue Website-Funktion liegt als eigene Datei in mu-plugins/sw-features/<slug>.php und hat einen
 *              Schalter: aus (nicht geladen, Seite Entwurf) · vorschau (nur Admins bzw. mit Vorschau-Schlüssel) · an (alle).
 *              Umschalten: wp-admin → „Neue Funktionen“, oder  wp option patch update sw_sw_state <slug> an
 *              Übersichtsseite /entdecken/ ([sw_entdecken]) zeigt, was der Besucher sehen darf.
 */
defined('ABSPATH') || exit;

/** Geheimnis oder ID des Schankraums (SW_SCHANKRAUM_TOR, SW_SCHANKRAUM_HAUPTHALLE): aus der Umgebung, sonst bei Bedarf aus daten/schankraum
 *  (eingebunden unter /schankraum). So braucht es weder ein Neuanlegen des Containers noch einen Neustart, wenn init oder der Abgleich die Dateien
 *  erst nach dem Start des CMS schreiben. */
function sw_sr_env(string $name): string {
    $v = getenv($name);
    if (is_string($v) && $v !== '') return $v;
    static $datei = null;
    if ($datei === null) {
        $datei = [];
        foreach (['geheim-tor.env', 'schankraum.env'] as $f) {
            $z = @file('/schankraum/' . $f, FILE_IGNORE_NEW_LINES);
            foreach ($z ?: [] as $l) if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $l, $m)) $datei[$m[1]] = trim($m[2], " \t\"'");
        }
    }
    return $datei[$name] ?? '';
}

const SW_SW_GROUPS = [
    'pflicht' => 'Pflicht & Info',
    'zahlen'  => 'Welt in Zahlen',
    'bots'    => 'Die Bots',
    'ehre'    => 'Kampf & Ehre',
    'mit'     => 'Mitmachen',
    'fein'    => 'Feinschliff',
];

// slug => [Titel, Gruppe, Kurzbeschreibung, Seite (Slug) oder '', Shortcode der Seite oder '']
const SW_SW_FEATURES = [
    'impressum'     => ['Impressum', 'pflicht', 'Vorlage für die Anbieterkennzeichnung – deine Angaben fehlen noch.', 'impressum', 'sw_impressum'],
    'datenschutz'   => ['Datenschutz', 'pflicht', 'Datenschutzerklärung passend zu Registrierung, Shop, Cookies und KI-Bildern.', 'datenschutz', 'sw_datenschutz'],
    'regeln'        => ['Serverregeln', 'pflicht', 'Verhalten, Bots, Bugs, Multiboxing, Strafen – klar und kurz.', 'regeln', 'sw_regeln'],
    'fehlerseite'   => ['Eigene 404-Seite', 'pflicht', '„Du hast dich verlaufen“ im Silberwacht-Stil mit Wegweisern.', '', ''],
    'werkstatt'     => ['Werkstatt (Roadmap & Änderungen)', 'pflicht', 'Was zuletzt neu kam und was geplant ist.', 'werkstatt', 'sw_werkstatt'],
    'changelog'     => ['Changelog', 'pflicht', 'Alle Software-Änderungen nach Datum, mit Bereich und Ticket – getrennt von den Neuigkeiten (SW-803).', 'changelog', 'sw_changelog'],
    'wissen'        => ['Wissensdatenbank', 'pflicht', 'Hilfe, Befehle und Server-Infos – dieselben Artikel wie im Hilfe-Fenster im Spiel.', 'wissen', 'sw_wissen'],
    'fragt_cain'    => ['Fragt Cain (KI-Ratgeber im Spiel)', 'mit', 'Deckard Cain beantwortet im Spiel Fragen zu Quests, Gegenständen, Orten und Lore – aus Almanach, Atlas und Wissensdatenbank (SW-599). Im Spiel zusätzlich hinter dem Schalter „fragt-cain“.', '', ''],
    'serverstatus'  => ['Serverstatus mit Verlauf', 'zahlen', 'Der Realm Silberwacht: online, Laufzeit, Neustarts, Bots und Spieler über die letzten Tage.', 'serverstatus', 'sw_serverstatus'],
    'bestenliste'   => ['Bestenliste & Realm-Firsts', 'zahlen', 'Ranglisten von Bots und echten Spielern nebeneinander, dazu die Realm-Firsts.', 'bestenliste', 'sw_bestenliste'],
    'boerse'        => ['Börse von Azeroth', 'zahlen', 'Auktionshaus-Preise im Verlauf, Gewinner & Verlierer, Gold-Index.', 'boerse', 'sw_boerse'],
    'zeitstrahl'    => ['Zeitstrahl der Chronik', 'zahlen', 'Die großen Momente des Servers auf einem Zeitstrahl.', 'zeitstrahl', 'sw_zeitstrahl'],
    'steckbriefe'   => ['Bot-Steckbriefe & Bot des Tages', 'bots', 'Lebensgeschichte, Eigenheiten und Taten einzelner Bots; jeden Tag einer im Rampenlicht.', 'steckbriefe', 'sw_steckbriefe'],
    'taverne'       => ['Taverne (Forum mit Bots)', 'bots', 'Spieler schreiben, Bots antworten in ihrer Rolle.', 'taverne', 'sw_taverne'],
    'lebensglut'    => ['Lebensglut', 'bots', 'Wie es den Bewohnern geht: Glut, Hunger und Schlaf, Bettler, Landstreicher und Schulden beim Kartell – mit Kasten im Bot-Steckbrief und Rubrik im Kurier (nur für Angemeldete).', 'lebensglut', 'sw_lebensglut'],
    'seelenfaden'   => ['Seelenfaden: Bots mit eigenem Willen', 'bots', 'Was die Bewohner fühlen, wollen und gerade vorhaben: Stimmung, Wesen, Lebens- und Wochenziel, die nächste Absicht mit Grund und was sie bewegt hat – im Bot-Fenster der Karte und im Steckbrief.', '', ''],
    'botpost'       => ['Brief an einen Bot', 'bots', 'Einen Bot anschreiben – die Antwort kommt per Spielpost.', 'brief-an-einen-bot', 'sw_botpost'],
    'belauscht'     => ['Belauscht', 'bots', 'Was die Bots gerade miteinander reden – live mitgelesen.', 'belauscht', 'sw_belauscht'],
    'beziehungen'   => ['Beziehungsnetz der Bots', 'bots', 'Wer mit wem befreundet, verfeindet oder unterwegs ist.', 'beziehungen', 'sw_beziehungen'],
    'spieler'       => ['Spieler hinter den Bots (Grundlage)', 'bots', 'Eigene Datenbank sw_spieler mit Gedächtnis und Suche je Spieler – Grundlage für Taverne, Chat und Website (SW-76/87).', '', ''],
    'interview'     => ['Bot-Interview im Azeroth-Kurier', 'bots', 'Jede Ausgabe ein kurzes Gespräch mit einem Bot über seinen Tag – aus seinen echten Erlebnissen.', '', ''],
    'kopfgeld'      => ['Kopfgeldbrett', 'ehre', 'Steckbriefe der Erzfeinde (Nemesis) mit Ruhm als Belohnung.', 'kopfgeld', 'sw_kopfgeld'],
    'kodex'         => ['Lore-Kodex', 'mit', 'Der Lore-Kodex aus dem Spiel zum Nachlesen – nur, was die eigenen Charaktere schon entdeckt haben.', 'kodex', 'sw_kodex'],
    'bestiarium'    => ['Bestiarium', 'ehre', 'Seltene Bestien: Fundort, letzte Sichtung, wer sie erlegt hat.', 'bestiarium', 'sw_bestiarium'],
    'gedenkstaette' => ['Gedenkstätte der Gefallenen', 'ehre', 'Tode pro Zone, tödlichste Kreatur, Pechvogel des Monats.', 'gedenkstaette', 'sw_gedenkstaette'],
    'ruhmeshalle'   => ['Ruhmeshalle (Reiter)', 'ehre', 'Bestenliste, Ehrenhalle, Gedenkstätte und Abzeichen auf einer Seite mit Reitern (SW-661). Bei „an“ leiten die alten Seiten auf ihren Reiter.', 'ruhmeshalle', 'sw_ruhmeshalle'],
    'ehrenhalle'    => ['Ehrenhalle', 'ehre', 'Tafeln, Büsten und Standbilder für Bots im Ruhestand – eingefroren und über Zeitalter und Stunde null hinweg (SW-338).', 'ehrenhalle', 'sw_ehrenhalle'],
    'sportteil'     => ['Sport & Krieg im Azeroth-Kurier', 'ehre', 'Rubriken „Sport“ (Arena und Turnier) und „Krieg und Politik“ (Schlachtfelder) in jeder Ausgabe.', '', ''],
    'arena'         => ['Arena & Turnier', 'ehre', 'Wöchentliches 3v3-Turnier mit Turnierbaum, Arena-Rangliste und Ruhmeshalle.', 'arena', 'sw_arena'],
    'fraktionskrieg' => ['Fraktionskrieg', 'ehre', 'Wöchentlicher Punktestand Allianz gegen Horde.', 'fraktionskrieg', 'sw_fraktionskrieg'],
    'wochenaufgaben' => ['Wochenaufgaben', 'ehre', 'Jede Woche kleine Herausforderungen im Spiel, belohnt mit Ruhm.', 'wochenaufgaben', 'sw_wochenaufgaben'],
    'abzeichen'     => ['Abzeichen', 'ehre', 'Abzeichen fürs Konto wie „Verteidiger von Orgrimmar“ oder „Bestienjäger“, auch an Taverne-Beiträgen.', 'abzeichen', 'sw_abzeichen'],
    'festaktionen'  => ['Fest-Mitmachaktionen', 'mit', 'Glücksrad, Adventskalender, Eiersuche, Süßes oder Saures – je nach Fest.', 'festaktion', 'sw_festaktion'],
    'tippspiel'     => ['Tippspiel', 'mit', 'Mit Ruhmespunkten auf den Ausgang der nächsten Belagerung tippen.', 'tippspiel', 'sw_tippspiel'],
    'inserate'      => ['Kleinanzeigen im Azeroth-Build', 'mit', 'Eigene Kleinanzeige für Ruhm in der Tageszeitung aufgeben – geprüft und drei Tage lang gedruckt.', 'inserieren', 'sw_inserieren'],
    'raetsel'       => ['Rätsel der Woche', 'mit', 'Lore-Quiz mit Ruhm für richtige Antworten.', 'raetsel', 'sw_raetsel'],
    'umfragen'      => ['Umfragen', 'mit', 'Abstimmungen für die Spieler (z. B. nächstes Fest-Event).', 'umfragen', 'sw_umfragen'],
    'horoskop'      => ['Horoskop im Azeroth-Kurier', 'mit', 'Jeden Sonntag ein Augenzwinkern pro Volk in der Wochenausgabe.', '', ''],
    'vorlesen'      => ['Zeitung zum Hören', 'fein', 'Vorlese-Knopf für den Azeroth-Kurier (Sprachausgabe im Browser).', '', ''],
    'radio'         => ['Radio im Browser', 'fein', 'Die Sender der Ingame-Radio-Mod als Player auf der Website.', 'radio', 'sw_radio'],
    'startlage'     => ['Startseite aus Widgets', 'fein', 'Startseite: Bot des Tages, Serverstatus, Fraktionskrieg, Börse, Termine, Neues, Wochenkarten, „Was dich erwartet“ und Live-Karte – alles live (features/_widgets.php).', '', ''],
    'willkommen'    => ['Begrüßung für Angemeldete', 'fein', 'Kopfbild der Startseite für Angemeldete: persönliche Begrüßung, der eigene Held und „Seit deinem letzten Besuch“ statt „Jetzt registrieren“.', '', ''],
    'postfach'      => ['Post & Auktionen', 'mit', 'Postfach und Auktionen der eigenen Charaktere auf der Website: Briefe lesen, laufende Auktionen, Gebote und Verkäufe – nur für den Besitzer, ohne etwas im Spiel zu ändern.', 'postfach', 'sw_postfach'],
    'spielstatistik' => ['Meine Statistik', 'mit', 'Spielzeit je Tag und je Charakter, Tempo, Taten, Vergleich mit Bots und Spielern, Meilensteine und alle Spielzähler der eigenen Charaktere – dazu ein Streifen auf der Startseite.', 'meine-statistik', 'sw_meine_statistik'],
    'dashboard'     => ['Mein Silberwacht', 'mit', 'Deine persönliche Startseite: Charaktere, Ruhm, Wochenaufgaben, Bots, die dich kennen, und die Lage in Azeroth – frei zusammenstellbar.', 'mein-silberwacht', 'sw_dashboard'],
    'meinbereich'   => ['Mein Silberwacht als Bereich (Reiter)', 'mit', 'Übersicht, Charaktere, Statistik, Post & Auktionen, Meldungen und Shop-Konto mit einer gemeinsamen Reiterleiste; bei „an“ ein Eintrag im Namensmenü statt vieler (SW-662).', '', ''],
    'ticker'        => ['Live-Ticker', 'fein', 'Laufband mit den neuesten Ereignissen ganz oben auf jeder Seite.', '', ''],
    'teilen'        => ['Vorschaubilder beim Teilen', 'fein', 'Schöne Bildkarten, wenn Seiten in Discord/WhatsApp geteilt werden.', '', ''],
    'app'           => ['Website als App & Hinweise', 'fein', 'Installierbar aufs Handy, mit Benachrichtigungen.', '', ''],
    'wachdienst'    => ['Wachdienst der Stadtwache', 'ehre', '12 Stunden Wachkommando: eigener Trupp Wachsoldaten rückt im Spiel aus der Kaserne aus und bezieht Posten, die man auf der Stadtkarte zuweist; Ruhm für Rufe, Beute und Sold (auf /stadtwache/, braucht „Website als App“, Spielseite lua_scripts/Wachdienst.lua).', '', ''],
    'discord'       => ['Discord-Meldungen', 'fein', 'Belagerung, Zeitung und Realm-Firsts automatisch in einen Discord-Kanal. In den Schankraum (Aushang › Meldungen) kommen sie auch, wenn das hier aus ist.', '', ''],
    'schankraum'    => ['Schankraum (Chat)', 'mit', 'Eigener Chat mit Sprache und Video unter /schankraum/ – Anmeldung mit dem Website-Konto (SW-698).', '', ''],
    'profilbild'    => ['Profilbild', 'mit', 'Gemalten Avatar wählen – Profilbild im Schankraum und auf der Website (SW-768).', 'mein-profilbild', 'sw_profilbild'],
    'bildhochladen' => ['Bilder einsenden', 'mit', 'Angemeldete laden Bilder in die Galerie oder unter Artikel der Wissensdatenbank – automatisch erkannt und verschlagwortet, Unpassendes wird mit Meldung verworfen.', '', ''],
    'bildarchiv'    => ['Bildarchiv', 'fein', 'Konzeptkunst und Zeitungsstiche zum Stöbern – nach Erweiterung, Figur, Volk oder Ort gefiltert, mit Verweisen in die Wissensdatenbank.', 'bildarchiv', 'sw_bildarchiv'],
    'suche'         => ['Suche über alles', 'fein', 'Charaktere, Gilden, Items, Zeitung und Chronik in einem Suchfeld.', 'suche', 'sw_suche'],
    'statistik'     => ['Statistik für den Admin', 'fein', 'Ruhmespunkte im Umlauf, Shop-Käufe, Besucher – im wp-admin.', '', ''],
    'tabularasa'    => ['Tabula rasa (Admin)', 'fein', 'Server einfrieren, zurücksetzen oder auf Stunde null bringen – Nullpunkte im wp-admin.', '', ''],
    'erweiterung'   => ['Erweiterungswechsel (Admin)', 'fein', 'Fahrplan Classic → TBC → WotLK: Termin, Ankündigungen (Neuigkeit, Login, Ticker, Kalender, Ansagen), Invasion der Legion, Kurier-Sonderausgabe, kalte Sicherung und Umstellung über den Auftragsläufer.', '', ''],
    // Seit SW-646 ohne eigene Seite: Spiel-Tickets stehen im Arbeitsbrett /aufgaben/ (tickets.php liefert Logik, REST und Spiel-DB-Grundlage)
    // Gildenverwaltung: wp-admin (Website-Pflege → Gilden, Spielerbereich → Gilde) und Gildenmodus im Auktionshaus – ohne eigene Seite
    'gildenverwaltung' => ['Gildenverwaltung & Schatzmeister', 'mit', 'Gilde im Spielerbereich verwalten (nach Gildenrang), Schatzmeister-Bot verkauft und kauft für die Gilde – über das Auktionshaus der Website.', '', ''],
    'tickets'       => ['Spiel-Tickets im Arbeitsbrett', 'fein', 'GMs übernehmen, beantworten und schließen die Tickets aus dem Spiel im Arbeitsbrett (Kasten „Spiel-Ticket“); dazu Bot-Meldungen und die Spiel-Anbindung (SOAP, Spiel-DB) für andere Funktionen. Bei „aus“ fehlen Ticket-Aktionen und Import.', '', ''],
    // Seite /aufgaben/ legt aufgaben.php selbst an (nur für GMs/Admins)
    'clientberichte' => ['Client-Berichte (Logs, Abstürze, Systeme)', 'fein', 'Die Spiel-Clients schicken bei jedem Start Logs, Absturzberichte und Systemangaben; Auswertung in wp-admin → Werkzeuge → Client-Berichte.', '', ''],
    'aufgaben'      => ['Arbeitsbrett der Spielleitung', 'fein', 'Fehler, Ideen und Aufgaben als Kanban (Eingang → Geplant → In Arbeit → Test Staging → Live → Erledigt) mit Screenshots, Kommentaren und Commits – Spiel-Tickets landen von selbst im Eingang, Werkzeuge kommen per Schlüssel dran.', '', ''],
];

/** Bot-Systeme (SW-2, Einrichtungsassistent): Ist ein System aus, sind auch seine Funktionen („aus“, Seite Entwurf)
 *  und Seiten (404, aus dem Menü) weg, und andere Seiten fragen sw_system_an(), bevor sie es erwähnen.
 *  Speicher: Option sw_systeme [system => 0|1]; fehlt ein Eintrag, ist das System an (ändert auf Live nichts).
 *  Im Spiel schalten dieselben Systeme acore_characters.sw_bot_einstellung (Schlüssel je System, siehe 'welt'). */
const SW_SYSTEME = [
    'lebensglut'  => ['titel' => 'Lebensglut & Kriminalität', 'funktionen' => ['lebensglut'], 'seiten' => [],
                      'welt' => ['Lebensglut.Enable'], 'text' => 'Hunger, Schlaf, Armut, Bettler, Diebstahl, Haft und Steckbriefe.'],
    'seelenfaden' => ['titel' => 'Seelenfaden & Gerüchteküche', 'funktionen' => ['seelenfaden'], 'seiten' => [],
                      'welt' => ['Seelenfaden.Enable'], 'text' => 'Bots mit Gefühlen, Wünschen und eigenen Zielen; sie tragen Neuigkeiten weiter.'],
    'belagerung'  => ['titel' => 'Belagerungen & Karawanen', 'funktionen' => ['tippspiel', 'wachdienst'], 'seiten' => ['stadtwache'],
                      'welt' => ['Fernhandel.Enable'], 'text' => 'Angriffe auf Hauptstädte, Handelsfahrten mit Söldnern und Überfällen.'],
    'hueter'      => ['titel' => 'Hüter-KI (Spieler hinter den Bots)', 'funktionen' => ['spieler'], 'seiten' => [],
                      'welt' => ['Seelenfaden.Hueter.Enable'], 'text' => 'Jedes Bot-Konto hat einen Menschen dahinter, der sich einloggt, plant und erzählt. Braucht den Seelenfaden.'],
];

/** Ist das Bot-System an? (fehlt die Einstellung: ja) */
function sw_system_an(string $sys): bool {
    static $st = null;
    if ($st === null) $st = (array) get_option('sw_systeme', []);
    if ($sys === 'hueter' && !sw_system_an('seelenfaden')) return false;
    return !isset($st[$sys]) || (bool) $st[$sys];
}

/** System, zu dem eine Funktion bzw. Seite gehört und das aus ist – sonst ''. */
function sw_system_aus_fuer(string $funktion = '', string $seite = ''): string {
    foreach (SW_SYSTEME as $sys => $d) {
        if (($funktion !== '' && in_array($funktion, $d['funktionen'], true)) || ($seite !== '' && in_array($seite, $d['seiten'], true)))
            if (!sw_system_an($sys)) return $sys;
    }
    return '';
}

/** Erwähnt ein fester Text (Neuigkeit, Werkstatt, Katalog) ein abgeschaltetes System? Grobe Wortsuche für Listen,
 *  deren Einträge kein eigenes Systemfeld haben (SW-2). */
const SW_SYSTEM_WOERTER = [
    'lebensglut'  => '/lebensglut|\\bglut\\b|taschendieb|trunksucht|betteln|polizeibericht/iu',
    'seelenfaden' => '/seelenfaden|gerüchteküche/iu',
    'belagerung'  => '/belager|karawane|fernhandel/iu',
    'hueter'      => '/hüter-ki|spieler hinter den bots/iu',
];
function sw_system_text_aus(string $text): bool {
    foreach (SW_SYSTEM_WOERTER as $sys => $re) if (!sw_system_an($sys) && preg_match($re, $text)) return true;
    return false;
}

/** Weltbeginn (Tabula rasa → Stunde null → stille): Unix-Zeit, ab der die Website Ereignisse zählt; 0 = nie gesetzt.
 *  Erfolge/Stufen davor stammen aus der Erschaffung der Bots und sind keine Geschichte. */
function sw_weltbeginn(): int { return (int) get_option('sw_weltbeginn', 0); }

/** Vorgabe je Funktion, solange für sie nichts gespeichert ist (frische Installation). Stand des Referenzsystems (Staging, 15.12.2026): fertige Funktionen „an“,
 *  Discord, Horoskop und Umfragen „aus“ (brauchen Zusatz-Einrichtung), Changelog „vorschau“. Neue Funktionen fehlen hier und starten wie immer als Vorschau. */
const SW_SW_VORGABE = [
    'abzeichen' => 'an', 'app' => 'an', 'arena' => 'an', 'aufgaben' => 'an',
    'belauscht' => 'an', 'bestenliste' => 'an', 'bestiarium' => 'an', 'beziehungen' => 'an',
    'bildarchiv' => 'an', 'bildhochladen' => 'an', 'boerse' => 'an', 'botpost' => 'an',
    'changelog' => 'an', 'clientberichte' => 'an', 'dashboard' => 'an', 'datenschutz' => 'an',
    'discord' => 'aus', 'ehrenhalle' => 'an', 'erweiterung' => 'an', 'fehlerseite' => 'an',
    'festaktionen' => 'an', 'fragt_cain' => 'an', 'fraktionskrieg' => 'an', 'gedenkstaette' => 'an',
    'gildenverwaltung' => 'an', 'horoskop' => 'aus', 'impressum' => 'an', 'inserate' => 'an',
    'interview' => 'an', 'kodex' => 'an', 'kopfgeld' => 'an', 'lebensglut' => 'an',
    'meinbereich' => 'an', 'postfach' => 'an', 'profilbild' => 'an', 'radio' => 'an',
    'raetsel' => 'an', 'regeln' => 'an', 'ruhmeshalle' => 'an', 'schankraum' => 'an',
    'seelenfaden' => 'an', 'serverstatus' => 'an', 'spieler' => 'an', 'spielstatistik' => 'an',
    'sportteil' => 'an', 'startlage' => 'an', 'statistik' => 'an', 'steckbriefe' => 'an',
    'suche' => 'an', 'tabularasa' => 'an', 'taverne' => 'an', 'teilen' => 'an',
    'ticker' => 'an', 'tickets' => 'an', 'tippspiel' => 'an', 'umfragen' => 'aus',
    'vorlesen' => 'an', 'wachdienst' => 'an', 'werkstatt' => 'an', 'willkommen' => 'an',
    'wissen' => 'an', 'wochenaufgaben' => 'an', 'zeitstrahl' => 'an',
];

/** Gespeicherter Zustand: aus | vorschau | an (Standard: vorschau). */
function sw_sw_state(string $slug): string {
    static $st = null;
    if ($st === null) $st = (array) get_option('sw_sw_state', []);
    $s = $st[$slug] ?? (SW_SW_VORGABE[$slug] ?? 'vorschau');
    $s = in_array($s, ['aus', 'vorschau', 'an'], true) ? $s : 'vorschau';
    if (sw_system_aus_fuer($slug) !== '') return 'aus';   // Bot-System aus (SW-2)
    // Eine Funktion kann „an“ zurückhalten, solange ihr etwas fehlt (z. B. Impressum ohne Anschrift): dann bleibt sie Vorschau
    if ($s === 'an' && !apply_filters('sw_sw_ready_' . $slug, true)) $s = 'vorschau';
    return $s;
}

/** Warum eine „an“-Funktion noch zurückgehalten wird (für die Admin-Seite), sonst ''. */
function sw_sw_waiting(string $slug): string {
    return (string) apply_filters('sw_sw_waiting_' . $slug, '');
}

/** Antwortet der Schankraum-Dienst (Profil „schankraum“ in compose)? Eine Minute zwischengespeichert, damit die Website nie auf ihn wartet. */
function sw_schankraum_erreichbar(): bool {
    $t = get_transient('sw_schankraum_da');
    if ($t !== false) return $t === 'ja';
    $f = @fsockopen('schankraum-api', 14702, $en, $es, 1.0);
    if ($f) fclose($f);
    set_transient('sw_schankraum_da', $f ? 'ja' : 'nein', MINUTE_IN_SECONDS);
    return (bool) $f;
}
// Alle Schankraum-Funktionen bleiben Vorschau (für Gäste unsichtbar), solange ihr Dienst nicht antwortet – sonst Fenster „Verbinde …“ und 502 in jeder Seite.
foreach (array_keys(SW_SW_FEATURES) as $sw_slug) {
    if (str_starts_with($sw_slug, 'schankraum')) add_filter('sw_sw_ready_' . $sw_slug, 'sw_schankraum_erreichbar');
}

function sw_sw_key(): string {
    $k = (string) get_option('sw_sw_key', '');
    if ($k === '') {
        $k = wp_generate_password(20, false);
        update_option('sw_sw_key', $k, false);
    }
    return $k;
}

/** Darf der aktuelle Besucher Vorschau-Funktionen sehen? */
function sw_sw_previewer(): bool {
    static $p = null;
    if ($p !== null) return $p;
    if (defined('WP_CLI') && WP_CLI) return $p = true;
    $given = (string) ($_GET['sw_vorschau'] ?? ($_COOKIE['sw_vorschau'] ?? ''));
    if ($given !== '' && hash_equals(sw_sw_key(), $given)) return $p = true;
    if (!did_action('set_current_user')) return false; // zu früh: Benutzer noch unbekannt, nicht merken
    return $p = current_user_can('manage_options');
}

/** Ist die Funktion für den aktuellen Besucher sichtbar/aktiv? */
function sw_sw_on(string $slug): bool {
    $s = sw_sw_state($slug);
    // Schankraum erst, wenn der Spieler seinen ersten Charakter angelegt hat (Admins und Vorschau ausgenommen)
    if ($s === 'an' && str_starts_with($slug, 'schankraum') && !sw_sw_previewer() && !sw_spieler_hat_char()) return false;
    return $s === 'an' || ($s === 'vorschau' && sw_sw_previewer());
}

/** Hat der angemeldete Spieler mindestens einen Charakter angelegt (auch einen später gelöschten)? Ein „ja“ bleibt als Benutzer-Meta
 *  für immer, ein „nein“ gilt nur 60 Sekunden, damit der erste Charakter fast sofort freischaltet und die Seite nie auf die DB wartet. */
function sw_spieler_hat_char(): bool {
    static $memo = [];
    if (!did_action('set_current_user') || !is_user_logged_in()) return false;   // Gäste: nein; zu früh: nicht merken
    $uid = get_current_user_id();
    if (isset($memo[$uid])) return $memo[$uid];
    if (get_user_meta($uid, 'sw_hat_char', true) === '1') return $memo[$uid] = true;
    $t = get_transient('sw_hat_char_nein_' . $uid);
    if ($t !== false) return $memo[$uid] = false;
    $ja = false;
    if (function_exists('sw_lm_connect') && ($db = sw_lm_connect())) {
        $n = sw_lm_db_names();
        $login = mysqli_real_escape_string($db, (string) wp_get_current_user()->user_login);
        $ja = (bool) sw_lm_rows($db, "SELECT 1 AS x FROM {$n['char']}.characters c JOIN {$n['auth']}.account a ON a.id = c.account
            WHERE UPPER(a.username) = UPPER('$login') LIMIT 1");
    }
    if ($ja) update_user_meta($uid, 'sw_hat_char', '1');
    else set_transient('sw_hat_char_nein_' . $uid, 1, MINUTE_IN_SECONDS);
    return $memo[$uid] = $ja;
}

/** URL einer Datei aus theme-sw/features/ mit Version aus dem Änderungsdatum. */
function sw_sw_asset(string $file): string {
    $path = get_stylesheet_directory() . '/features/' . $file;
    return get_stylesheet_directory_uri() . '/features/' . $file . '?ver=' . (is_file($path) ? filemtime($path) : '1');
}

// ---------------------------------------------------------------- Laden
// Widget-System (Startseite, „Mein Silberwacht“) vor den Funktionen, damit sie Widgets registrieren können
if (is_file(__DIR__ . '/sw-features/_widgets.php')) {
    try { include_once __DIR__ . '/sw-features/_widgets.php'; } catch (Throwable $e) { error_log('[sw-features] _widgets: ' . $e->getMessage()); }
}
// Deckard Cain, der Hüter der Welt (SW-328/SW-332): eine Stimme mit Lore-Wächter für alle Seiten und Cains Briefe im Spiel
if (is_file(__DIR__ . '/sw-features/_cain.php')) {
    try { include_once __DIR__ . '/sw-features/_cain.php'; } catch (Throwable $e) { error_log('[sw-features] _cain: ' . $e->getMessage()); }
}
// Leere Seiten (Bild mit Spruch statt Nullen) – von vielen Funktionen genutzt
if (is_file(__DIR__ . '/sw-features/_leer.php')) {
    try { include_once __DIR__ . '/sw-features/_leer.php'; } catch (Throwable $e) { error_log('[sw-features] _leer: ' . $e->getMessage()); }
}
foreach (SW_SW_FEATURES as $sw_sw_slug => $sw_sw_f) {
    if (sw_sw_state($sw_sw_slug) === 'aus') continue;
    $sw_sw_file = __DIR__ . '/sw-features/' . $sw_sw_slug . '.php';
    if (!is_file($sw_sw_file)) continue;
    try {
        include_once $sw_sw_file;
    } catch (Throwable $e) {
        error_log('[sw-features] ' . $sw_sw_slug . ': ' . $e->getMessage());
    }
}
unset($sw_sw_slug, $sw_sw_f, $sw_sw_file);

// Vorschau-Schlüssel aus der Adresse merken (dann geht die Vorschau auch ohne Anmeldung, z. B. am Handy)
add_action('init', function () {
    if (isset($_GET['sw_vorschau']) && hash_equals(sw_sw_key(), (string) $_GET['sw_vorschau'])) {
        setcookie('sw_vorschau', sw_sw_key(), time() + 30 * DAY_IN_SECONDS, COOKIEPATH ?: '/', '', is_ssl(), true);
    }
});

// ---------------------------------------------------------------- Seiten
/** Seiten anlegen und ihren Status an den Schalter koppeln (aus → Entwurf). Läuft nur, wenn sich etwas geändert hat. */
/** Frühere Seitentitel, die der Abgleich auf den heutigen Funktionsnamen bringt (von Hand umbenannte Seiten bleiben). */
const SW_SEITEN_ALTTITEL = ['fraktionskrieg' => ['Fraktionskrieg & Stadtmoral', 'Fraktionskrieg &amp; Stadtmoral']];   // SW-2

function sw_sw_sync_pages(bool $force = false): void {
    $sig = md5(wp_json_encode([get_option('sw_sw_state', []), array_keys(SW_SW_FEATURES), 4, get_option('sw_systeme', [])]));
    if (!$force && get_option('sw_sw_pages_sig') === $sig) return;
    $pages = ['entdecken' => ['Alles auf einen Blick', 'sw_entdecken', 'publish'], 'build' => ['Der Azeroth-Build', 'sw_build_archiv', 'publish']];
    foreach (SW_SW_FEATURES as $slug => $f) {
        if ($f[3] === '') continue;
        $pages[$f[3]] = [$f[0], $f[4], sw_sw_state($slug) === 'aus' ? 'draft' : 'publish'];
    }
    foreach ($pages as $pslug => [$title, $sc, $status]) {
        $p = get_page_by_path($pslug, OBJECT, 'page');
        if (!$p) {
            $p = get_posts(['post_type' => 'page', 'name' => $pslug, 'post_status' => 'any', 'numberposts' => 1])[0] ?? null;
        }
        if (!$p) {
            wp_insert_post(['post_type' => 'page', 'post_name' => $pslug, 'post_title' => $title, 'post_status' => $status,
                'post_content' => "<!-- wp:shortcode -->\n[$sc]\n<!-- /wp:shortcode -->", 'comment_status' => 'closed']);
        } else {
            $upd = [];
            if ($p->post_status !== $status && in_array($p->post_status, ['publish', 'draft'], true)) $upd['post_status'] = $status;
            if (in_array($p->post_title, SW_SEITEN_ALTTITEL[$pslug] ?? [], true)) $upd['post_title'] = $title;
            if ($upd) wp_update_post(['ID' => $p->ID] + $upd);
        }
    }
    update_option('sw_sw_pages_sig', $sig, false);
}
add_action('init', fn() => sw_sw_sync_pages(), 20);

/** Feature-Slug zu einer Seite (oder ''). */
function sw_sw_feature_of_page(string $pslug): string {
    foreach (SW_SW_FEATURES as $slug => $f) {
        if ($f[3] !== '' && $f[3] === $pslug) return $slug;
    }
    return '';
}

/** Mindestens eine Funktion sichtbar? (sonst ist /entdecken/ für Spieler leer → 404) */
function sw_sw_any_visible(): bool {
    foreach (array_keys(SW_SW_FEATURES) as $slug) {
        if (sw_sw_on($slug)) return true;
    }
    return false;
}

// Vorschau-Seiten für alle anderen: 404
add_action('template_redirect', function () {
    if (!is_page()) return;
    $post = get_queried_object();
    if (!$post instanceof WP_Post) return;
    $feat = sw_sw_feature_of_page($post->post_name);
    $hidden = $feat !== '' ? !sw_sw_on($feat) : ($post->post_name === 'entdecken' && !sw_sw_any_visible());
    if (sw_system_aus_fuer('', $post->post_name) !== '') $hidden = true;   // Seite eines Bot-Systems, das aus ist (SW-2)
    if ($hidden) {
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    } elseif ($feat !== '' && sw_sw_state($feat) === 'vorschau') {
        nocache_headers();
    }
}, 1);

// Nicht freigegebene Seiten nicht in Suche und Sitemap
function sw_sw_hidden_page_ids(): array {
    $ids = [];
    foreach (SW_SW_FEATURES as $slug => $f) {
        if ($f[3] === '' || sw_sw_state($slug) === 'an') continue;
        $p = get_page_by_path($f[3], OBJECT, 'page');
        if ($p) $ids[] = $p->ID;
    }
    return $ids;
}
add_filter('wp_sitemaps_posts_query_args', function ($args) {
    $args['post__not_in'] = array_merge($args['post__not_in'] ?? [], sw_sw_hidden_page_ids());
    return $args;
});
add_action('pre_get_posts', function ($q) {
    if (!is_admin() && $q->is_main_query() && $q->is_search() && !sw_sw_previewer()) {
        $q->set('post__not_in', array_merge((array) $q->get('post__not_in'), sw_sw_hidden_page_ids()));
    }
});

// Hinweis oben auf Vorschau-Seiten
add_filter('the_content', function ($c) {
    if (!is_page() || !in_the_loop() || !is_main_query()) return $c;
    $feat = sw_sw_feature_of_page((string) get_post_field('post_name'));
    if ($feat === '' || sw_sw_state($feat) !== 'vorschau') return $c;
    $link = current_user_can('manage_options') ? ' <a href="' . esc_url(home_url(SW_SCHALTER_SEITE)) . '">Freischalten</a>' : '';
    return '<p class="sw-sw-preview">Vorschau – nur für dich sichtbar.' . $link . '</p>' . $c;
}, 1);

// ---------------------------------------------------------------- Startseite: „Diese Woche auf Silberwacht“
// Kurzer Überblick unter dem Kopf der Startseite (nach dem „Bot des Tages“): Wochenaufgaben, gefährlichster Erzfeind,
// Rätsel der Woche, Fest-Aktion oder Umfrage – jeweils nur, wenn die Funktion für den Besucher sichtbar ist.
function sw_sw_home_cards(): array {
    $zam = fn(string $n) => home_url('/zam/images/wow/icons/large/' . $n . '.jpg');
    $cards = [];
    try {
        if (sw_sw_on('wochenaufgaben') && function_exists('sw_wa_week') && function_exists('sw_wa_tasks')) {
            $w = sw_wa_week();
            $t = sw_wa_tasks($w);
            if ($t) {
                $sum = array_sum(array_map(fn($x) => (int) ($x['ruhm'] ?? 0), $t)) + (defined('SW_WA_BONUS') ? SW_WA_BONUS : 0);
                $li = '';
                foreach (array_slice($t, 0, 4) as $x) {
                    $li .= '<li><img src="' . esc_url($zam((string) ($x['icon'] ?? 'inv_misc_questionmark'))) . '" alt="" width="20" height="20" loading="lazy">'
                        . esc_html((string) $x['titel']) . '</li>';
                }
                $cards[] = ['icon' => $zam('achievement_quests_completed_06'), 'kicker' => 'Wochenaufgaben · KW ' . (int) $w['kw'],
                    'title' => 'Bis zu ' . $sum . ' Ruhm', 'body' => '<ul class="sw-wk-list">' . $li . '</ul>',
                    'foot' => 'Noch ' . esc_html(function_exists('sw_p_duration') ? sw_p_duration(max(0, (int) $w['bis'] - time())) : ''),
                    'url' => home_url('/wochenaufgaben/'), 'cta' => 'Aufgaben ansehen'];
            }
        }
        if (sw_sw_on('kopfgeld') && function_exists('sw_kg_table')) {
            global $wpdb;
            $r = $wpdb->get_row('SELECT * FROM ' . sw_kg_table() . " WHERE status = 'aktiv' ORDER BY rang DESC, affixe DESC, zuletzt DESC LIMIT 1", ARRAY_A);
            if ($r) {
                $ort = function_exists('sw_p_area') ? sw_p_area((int) $r['zone']) : '';
                $map = (float) $r['x'] || (float) $r['y'] ? add_query_arg('ort', (int) $r['map'] . ',' . round((float) $r['x'], 1) . ',' . round((float) $r['y'], 1) . ',' . $r['name'], home_url('/karte/')) : '';
                $cards[] = ['icon' => $zam('inv_misc_bone_humanskull_01'), 'kicker' => 'Gesucht – tot oder lebendig', 'title' => (string) $r['name'],
                    'body' => '<p>Stufe ' . (int) $r['stufe'] . ' · Rang ' . (int) $r['rang'] . ' von 5' . ($ort ? ' · zuletzt in ' . esc_html($ort) : '') . '</p>'
                        . '<p class="sw-wk-big">' . (function_exists('sw_kg_bounty') ? sw_kg_bounty((int) $r['rang'], (int) $r['affixe']) : '') . ' <small>Ruhm Kopfgeld</small></p>',
                    'foot' => $map ? '<a href="' . esc_url($map) . '">Auf der Karte zeigen</a>' : '', 'url' => home_url('/kopfgeld/'), 'cta' => 'Zum Kopfgeldbrett'];
            }
        }
        if (sw_sw_on('raetsel') && function_exists('sw_rt_week') && function_exists('sw_rt_fragen')) {
            $w = sw_rt_week();
            $n = count(sw_rt_fragen($w));
            if ($n) {
                $cards[] = ['icon' => $zam('inv_misc_book_09'), 'kicker' => 'Rätsel der Woche', 'title' => $n . ' Fragen zur Geschichte Azeroths',
                    'body' => '<p>Je richtige Antwort gibt es ' . (defined('SW_RT_PRO_FRAGE') ? SW_RT_PRO_FRAGE : 5) . ' Ruhm. Wer kennt sich aus?</p>',
                    'foot' => '', 'url' => home_url('/raetsel/'), 'cta' => 'Mitraten'];
            }
        }
        $fest = function_exists('sw_fa_shown_fest') && sw_sw_on('festaktionen') ? sw_fa_shown_fest() : null;
        if ($fest) {
            $cards[] = ['icon' => $zam('inv_misc_gift_02'), 'kicker' => 'Fest-Aktion', 'title' => (string) ($fest['name'] ?? 'Ein Fest läuft'),
                'body' => '<p>Mitmachen und Ruhm einsammeln, solange das Fest läuft.</p>', 'foot' => '', 'url' => home_url('/festaktion/'), 'cta' => 'Mitmachen'];
        } elseif (sw_sw_on('umfragen') && function_exists('sw_uf_t')) {
            global $wpdb;
            $u = $wpdb->get_row('SELECT id, frage, ende FROM ' . sw_uf_t() . ' WHERE ende > UNIX_TIMESTAMP() ORDER BY id DESC LIMIT 1', ARRAY_A);
            if ($u) {
                $cards[] = ['icon' => $zam('inv_letter_15'), 'kicker' => 'Umfrage', 'title' => (string) $u['frage'], 'body' => '',
                    'foot' => 'Läuft bis ' . esc_html(date_i18n('j. F', (int) $u['ende'])), 'url' => home_url('/umfragen/'), 'cta' => 'Abstimmen'];
            }
        }
    } catch (Throwable $e) {
        error_log('[sw-features] Startseite: ' . $e->getMessage());
    }
    return $cards;
}

add_filter('render_block', function ($html, $block) {
    static $done = false;
    if ($done || is_admin() || ($block['blockName'] ?? '') !== 'core/group') return $html;
    if (strpos((string) ($block['attrs']['className'] ?? ''), 'sw-hero') === false || !is_front_page()) return $html;
    $done = true;
    if (sw_sw_on('startlage')) return $html; // Startseite aus Widgets (features/startlage.php) zeigt diese Karten selbst
    $cards = sw_sw_home_cards();
    if (!$cards) return $html;
    $h = '<section class="sw-wk" aria-labelledby="sw-wk-h"><div class="sw-wk-in"><h2 id="sw-wk-h">Diese Woche auf Silberwacht</h2><div class="sw-wk-grid">';
    foreach ($cards as $c) {
        $h .= '<article class="sw-wk-card"><div class="sw-wk-top"><img src="' . esc_url($c['icon']) . '" alt="" width="40" height="40" loading="lazy">'
            . '<div><p class="sw-wk-kicker">' . esc_html($c['kicker']) . '</p><h3><a href="' . esc_url($c['url']) . '">' . esc_html($c['title']) . '</a></h3></div></div>'
            . $c['body'] . '<p class="sw-wk-foot">' . ($c['foot'] !== '' ? '<span>' . $c['foot'] . '</span>' : '<span></span>')
            . '<a class="sw-wk-cta" href="' . esc_url($c['url']) . '">' . esc_html($c['cta']) . ' →</a></p></article>';
    }
    return $html . $h . '</div></div></section>';
}, 20, 2);

// ---------------------------------------------------------------- Menü: Einträge zu verborgenen Funktionen ausblenden
// Das Menü (theme-sw/parts/header.html) nennt alle Funktionsseiten; sichtbar ist nur, was für den Besucher an ist.
function sw_sw_nav_visible(string $href): bool {
    $path = trim((string) parse_url($href, PHP_URL_PATH), '/');
    if ($path === '' || strpos($path, '/') !== false) return true;
    if ($path === 'entdecken') return sw_sw_any_visible();
    if (sw_system_aus_fuer('', $path) !== '') return false;
    if (function_exists('sw_wg_guest_ok') && !sw_wg_guest_ok($path)) return false; // Gäste: Seiten, die nur „Melde dich an“ zeigen
    $f = sw_sw_feature_of_page($path);
    return $f === '' || sw_sw_on($f);
}
// Symbol und Kurzbeschreibung je Seite für die Aufklappmenüs (Pfad ohne Schrägstriche => [WoW-Symbol, Text])
const SW_NAV_INFO = [
    'zeitung' => ['inv_scroll_03', 'Die Sonntagszeitung mit Wochenrückblick'], 'build' => ['inv_misc_coin_03', 'Das Boulevardblatt, montags bis samstags'], 'neuigkeiten' => ['inv_letter_15', 'Neues vom Server'],
    'zeitstrahl' => ['inv_misc_pocketwatch_01', 'Die großen Momente'], 'werkstatt' => ['trade_engineering', 'Was neu ist und was kommt'], 'changelog' => ['inv_misc_note_01', 'Alle Software-Änderungen nach Datum'],
    'karte' => ['inv_misc_map02', 'Wo die Bots gerade sind'], 'chronik' => ['inv_misc_book_09', 'Tagebücher der Bots'],
    'gilden' => ['inv_misc_tabardpvp_01', 'Alle Gilden im Überblick'], 'kalender' => ['spell_holy_borrowedtime', 'Feste und Ereignisse'],
    'stadtwache' => ['ability_townwatch', 'Belagerungen der Hauptstädte'], 'fraktionskrieg' => ['inv_bannerpvp_01', 'Allianz gegen Horde'], 'arena' => ['achievement_arena_3v3_7', 'Turnierbaum und Rangliste'],
    'ruhmeshalle' => ['inv_misc_trophy_argent', 'Bestenliste, Ehrenhalle, Gedenkstätte, Abzeichen'],
    'gedenkstaette' => ['spell_holy_resurrection', 'Wer wo gefallen ist'], 'ehrenhalle' => ['inv_misc_statue_02', 'Ehre für verdiente Laufbahnen'], 'serverstatus' => ['spell_nature_lightning', 'Online, Laufzeit, Verlauf'],
    'steckbriefe' => ['achievement_character_human_female', 'Wer die Bots sind'], 'lebensglut' => ['spell_fire_fire', 'Wie es den Bewohnern geht'], 'beziehungen' => ['spell_holy_prayerofspirit', 'Freunde und Rivalen'],
    'taverne' => ['inv_drink_04', 'Plaudern mit den Bots'], 'brief-an-einen-bot' => ['inv_letter_02', 'Antwort kommt per Spielpost'],
    'bestenliste' => ['achievement_level_80', 'Ranglisten und Realm-Firsts'], 'belauscht' => ['spell_holy_silence', 'Was die Bots reden'],
    'wochenaufgaben' => ['achievement_quests_completed_06', 'Ruhm für kleine Aufgaben'], 'kopfgeld' => ['inv_misc_bone_humanskull_01', 'Erzfeinde jagen'],
    'bestiarium' => ['ability_hunter_pet_bear', 'Seltene Bestien'], 'kodex' => ['inv_misc_book_07', 'Was deine Helden erfahren haben'], 'abzeichen' => ['achievement_general', 'Deine Auszeichnungen'],
    'raetsel' => ['inv_misc_questionmark', 'Lore-Quiz der Woche'], 'inserieren' => ['inv_scroll_11', 'Kleinanzeige im Build aufgeben'], 'festaktion' => ['inv_misc_gift_02', 'Mitmachen beim Fest'],
    'umfragen' => ['inv_misc_note_02', 'Deine Stimme zählt'], 'tippspiel' => ['inv_misc_dice_01', 'Auf Belagerungen tippen'],
    'shop' => ['inv_misc_bag_10', 'Belohnungen für Ruhm'], 'ruhm' => ['achievement_guildperk_honorablemention', 'So verdienst du Ruhm'],
    'auktionshaus' => ['inv_misc_coin_01', 'Aktuelle Angebote'], 'boerse' => ['inv_misc_coin_17', 'Preise im Verlauf'],
    'spielen' => ['spell_arcane_portalstormwind', 'In wenigen Schritten ins Spiel'], 'client' => ['inv_misc_enggizmos_27', 'Für Windows, Mac und Linux'], 'wissen' => ['inv_misc_book_11', 'Hilfe und Befehle'],
    'regeln' => ['inv_scroll_08', 'Was auf Silberwacht gilt'], 'radio' => ['inv_misc_drum_01', 'Musik im Browser'],
    'suche' => ['inv_misc_spyglass_02', 'Charaktere, Gilden, Items'], 'bildarchiv' => ['inv_misc_spyglass_03', 'Konzeptkunst und Zeitungsstiche'], 'entdecken' => ['inv_misc_map_01', 'Alle Funktionen'],
];

/** Gehört die aktuelle Seite zu diesem Menüeintrag? (Unterseiten wie /charakter/… zählen zu „Gilden“, Ausgaben zur Zeitung) */
function sw_nav_is_current(string $href): bool {
    static $cur = null;
    if ($cur === null) $cur = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
    $p = trim((string) parse_url($href, PHP_URL_PATH), '/');
    if ($p === '') return is_front_page();
    if ($cur === $p) return true;
    if ($p === 'gilden' && preg_match('#^(gilde|charakter)/#', $cur)) return true;
    if (is_singular('post')) {
        $issue = function_exists('sw_hk_is_issue') && sw_hk_is_issue(get_queried_object_id());
        return $p === ($issue ? 'zeitung' : 'neuigkeiten');
    }
    return false;
}

add_filter('render_block_core/navigation-link', function ($html, $block) {
    if (is_admin()) return $html;
    $url = (string) ($block['attrs']['url'] ?? '');
    if ($url !== '' && !sw_sw_nav_visible($url)) return '';
    $p = trim((string) parse_url($url, PHP_URL_PATH), '/');
    if (isset(SW_NAV_INFO[$p]) && strpos($html, 'sw-nav-ico') === false) {
        [$ico, $desc] = SW_NAV_INFO[$p];
        $html = (string) preg_replace('#(<a[^>]*wp-block-navigation-item__content[^>]*>)\s*(<span class="wp-block-navigation-item__label">.*?</span>)#s',
            '$1<img class="sw-nav-ico" src="' . esc_url(home_url('/zam/images/wow/icons/medium/' . $ico . '.jpg')) . '" alt="" width="28" height="28" loading="lazy">'
            . '<span class="sw-nav-txt">$2<span class="sw-nav-desc">' . esc_html($desc) . '</span></span>', $html, 1);
    }
    if ($url !== '' && sw_nav_is_current($url)) {
        $html = (string) preg_replace('#class="wp-block-navigation-item #', 'class="wp-block-navigation-item sw-nav-current ', $html, 1);
        $html = (string) preg_replace('#<a #', '<a aria-current="page" ', $html, 1);
    }
    return $html;
}, 10, 2);
// Fußzeile: Listeneinträge mit Link auf eine verborgene Funktionsseite weglassen (theme-sw/parts/footer.html, Spalte „Mitmachen“)
add_filter('render_block_core/list-item', function ($html) {
    if (is_admin() || strpos($html, 'href="/') === false) return $html;
    return preg_match('#href="(/[a-z0-9-]+/)"#', $html, $m) && !sw_sw_nav_visible($m[1]) ? '' : $html;
});
// Unten in der Fußzeile: „Alles auf einen Blick“ (die Wissensdatenbank steht seit 2026-11-20 in der Spalte „Spielen“)
add_filter('sw_pf_links', function ($l) {
    if (sw_sw_any_visible()) $l[45] = ['Alles auf einen Blick', home_url('/entdecken/')];
    return $l;
});
add_filter('render_block_core/navigation-submenu', function ($html, $block) {
    if (is_admin()) return $html;
    $ul = strpos($html, '<ul');
    if ($ul === false || strpos(substr($html, $ul), '<li') === false) return ''; // keine sichtbaren Einträge
    $url = (string) ($block['attrs']['url'] ?? '');
    if ($url !== '' && !sw_sw_nav_visible($url) && preg_match('#<a[^>]+href="([^"]+)"#', substr($html, $ul), $first)) {
        // Kopf-Link zeigt auf eine verborgene Seite → auf den ersten sichtbaren Eintrag umbiegen
        $head = preg_replace('#href="[^"]*"#', 'href="' . $first[1] . '"', substr($html, 0, $ul), 1);
        $html = $head . substr($html, $ul);
    }
    // Bereich der aktuellen Seite hervorheben
    if (strpos(substr($html, $ul), 'sw-nav-current') !== false) {
        $html = (string) preg_replace('#class="wp-block-navigation-item #', 'class="wp-block-navigation-item sw-nav-current ', $html, 1);
    }
    return $html;
}, 10, 2);

// ---------------------------------------------------------------- Menü: „Entdecken“, sobald etwas sichtbar ist
add_filter('render_block_core/navigation', function ($html) {
    if (is_admin() || !sw_sw_any_visible() || strpos($html, '/entdecken/') !== false) return $html;
    $li = '<li class="wp-block-navigation-item wp-block-navigation-link sw-sw-nav"><a class="wp-block-navigation-item__content" href="'
        . esc_url(home_url('/entdecken/')) . '"><span class="wp-block-navigation-item__label">Entdecken</span></a></li>';
    $pos = strrpos($html, '</ul>');
    return $pos === false ? $html : substr_replace($html, $li . '</ul>', $pos, 5);
});

// ---------------------------------------------------------------- Übersicht /entdecken/ („Alles auf einen Blick“)
// Alle Bereiche der Website mit ein paar Worten (SW_ENTDECKEN_BEREICHE) – ausführlicher als das schlanke Kopfmenü.
// Texte: SW_ENTDECKEN_TEXT, sonst Beschreibung der Funktion, sonst SW_NAV_INFO.
const SW_ENTDECKEN_TEXT = [
    'zeitung'      => 'Der Azeroth-Kurier: jeden Sonntag die große Ausgabe mit Wochenrückblick, Interview, Sport und Horoskop.',
    'build'        => 'Das Boulevardblatt von Montag bis Samstag – Klatsch, Kleinanzeigen und das Neueste aus den Städten.',
    'neuigkeiten'  => 'Ankündigungen und Neuerungen vom Server.',
    'werkstatt'    => 'Was zuletzt neu kam und woran gerade gebaut wird.',
    'changelog'    => 'Jede Software-Änderung mit Datum, Bereich und Ticket – zum Nachschlagen, was sich wann geändert hat.',
    'karte'        => 'Live-Weltkarte: wo Bots und Spieler gerade unterwegs sind, mit Gebietskarten und Reisewegen.',
    'chronik'      => 'Die Tagebücher der Bots – was sie erlebt, erbeutet und erlitten haben.',
    'gilden'       => 'Alle Gilden mit Mitgliedern, dazu die Seite jedes Charakters.',
    'kalender'     => 'Feste, Turniere und Ereignisse der Welt im Kalender.',
    'stadtwache'   => 'Belagerungen der Hauptstädte – und das Wachkommando, mit dem du echte Wachsoldaten aufstellst.',
    'shop'         => 'Belohnungen für deine Ruhmespunkte.',
    'ruhm'         => 'Wofür es Ruhmespunkte gibt und wie du sie sammelst.',
    'auktionshaus' => 'Alle aktuellen Angebote im Auktionshaus – mit Gildenmodus für den Schatzmeister.',
    'spielen'      => 'Konto anlegen, Client laden, einloggen – in wenigen Schritten ins Spiel.',
    'client'       => 'Der Silberwacht-Client für Windows, Mac und Linux (nach der Anmeldung).',
    'suche'        => 'Charaktere, Gilden, Items, Zeitung und Chronik durchsuchen.',
];
// Funktionen ohne eigene Seite, die Spieler trotzdem sehen: [Funktion, Ziel-Seite]
const SW_ENTDECKEN_AUCH = [
    ['interview', 'zeitung'], ['sportteil', 'zeitung'], ['horoskop', 'zeitung'], ['vorlesen', 'zeitung'],
    ['ticker', ''], ['app', ''], ['wachdienst', 'stadtwache'], ['gildenverwaltung', 'auktionshaus'],
];

/**
 * Bereiche der Übersicht /entdecken/: [[Name, [[Titel, Pfad], …]], …]. Das Kopfmenü (theme-sw/parts/header.html) zeigt seit
 * 20.11.2026 nur noch die wichtigsten Einträge – hier steht weiter alles. Neue Seiten hier eintragen.
 */
const SW_ENTDECKEN_BEREICHE = [
    ['Spielen', [['So geht\'s los', 'spielen'], ['Client herunterladen', 'client'], ['Wissensdatenbank', 'wissen'], ['Serverregeln', 'regeln'],
        ['Radio', 'radio'], ['Erweiterte Suche', 'suche']]],
    ['Zeitung', [['Azeroth-Kurier', 'zeitung'], ['Der Azeroth-Build', 'build'], ['Neuigkeiten', 'neuigkeiten'], ['Zeitstrahl', 'zeitstrahl'],
        ['Bildarchiv', 'bildarchiv'], ['Werkstatt', 'werkstatt'], ['Changelog', 'changelog']]],
    ['Welt', [['Weltkarte', 'karte'], ['Chronik der Bots', 'chronik'], ['Gilden', 'gilden'], ['Ereignis-Kalender', 'kalender'], ['Stadtwache', 'stadtwache'],
        ['Fraktionskrieg', 'fraktionskrieg'], ['Arena & Turnier', 'arena'], ['Gedenkstätte', 'gedenkstaette'], ['Ehrenhalle', 'ehrenhalle'], ['Serverstatus', 'serverstatus']]],
    ['Bots', [['Steckbriefe', 'steckbriefe'], ['Lebensglut', 'lebensglut'], ['Beziehungsnetz', 'beziehungen'], ['Taverne', 'taverne'], ['Brief an einen Bot', 'brief-an-einen-bot'],
        ['Bestenliste', 'bestenliste'], ['Belauscht', 'belauscht']]],
    ['Mitmachen', [['Wochenaufgaben', 'wochenaufgaben'], ['Kopfgeldbrett', 'kopfgeld'], ['Bestiarium', 'bestiarium'], ['Lore-Kodex', 'kodex'],
        ['Abzeichen', 'abzeichen'], ['Rätsel der Woche', 'raetsel'], ['Fest-Aktion', 'festaktion'], ['Umfragen', 'umfragen'], ['Tippspiel', 'tippspiel']]],
    ['Handel', [['Shop', 'shop'], ['Ruhm verdienen', 'ruhm'], ['Börse von Azeroth', 'boerse']]],
];

// Zusätzlich zu SW_WG_NUR_ANGEMELDET (features/_widgets.php): Seiten, die ein Gast nicht öffnen kann (Download und Shop brauchen ein Konto, Stadtwache bedient Angemeldete)
const SW_ENTDECKEN_NUR_ANGEMELDET = ['client', 'stadtwache', 'shop', 'ruhm', 'boerse'];

function sw_entdecken_sections(): array {
    return (array) apply_filters('sw_entdecken_bereiche', SW_ENTDECKEN_BEREICHE); // z. B. Ruhmeshalle fasst Seiten zusammen (SW-661)
}

function sw_entdecken_card(string $title, string $text, string $path, string $badge = ''): string {
    $ico = SW_NAV_INFO[$path][0] ?? 'inv_misc_questionmark';
    $inner = '<img src="' . esc_url(home_url('/zam/images/wow/icons/medium/' . $ico . '.jpg')) . '" alt="" width="36" height="36" loading="lazy">'
        . '<div><strong>' . esc_html($title) . '</strong>' . $badge . '<span>' . esc_html($text) . '</span></div>';
    return '<a class="sw-sw-card" href="' . esc_url(home_url('/' . $path . '/')) . '">' . $inner . '</a>';
}

add_shortcode('sw_entdecken', function () {
    $guest = !is_user_logged_in();
    $h = '<p class="sw-sw-intro">Alle Bereiche der Website auf einer Seite – so wie im Menü oben, nur mit ein paar Worten dazu.</p>';
    foreach (sw_entdecken_sections() as [$name, $items]) {
        $cards = '';
        foreach ($items as [$title, $p]) {
            $feat = sw_sw_feature_of_page($p);
            if ($feat !== '' && !sw_sw_on($feat)) continue;
            $badge = '';
            // Gäste sehen nur, was sie auch öffnen können: Seiten, die eine Anmeldung brauchen, fehlen für sie (angemeldet bleibt alles sichtbar)
            if ($guest && (in_array($p, SW_ENTDECKEN_NUR_ANGEMELDET, true) || (defined('SW_WG_NUR_ANGEMELDET') && in_array($p, SW_WG_NUR_ANGEMELDET, true)))) continue;
            if (!sw_sw_nav_visible('/' . $p . '/')) continue;
            if ($feat !== '' && sw_sw_state($feat) === 'vorschau') $badge .= '<span class="sw-sw-badge">Vorschau</span>';
            $text = SW_ENTDECKEN_TEXT[$p] ?? ($feat !== '' ? SW_SW_FEATURES[$feat][2] : (SW_NAV_INFO[$p][1] ?? ''));
            $cards .= sw_entdecken_card($title, $text, $p, $badge);
        }
        if ($cards !== '') $h .= '<h2 class="sw-sw-group">' . esc_html($name) . '</h2><div class="sw-sw-grid">' . $cards . '</div>';
    }
    // Für angemeldete Spieler: die persönliche Startseite (steht nicht im Kopfmenü, sondern im Namensmenü)
    if (!$guest && sw_sw_on('dashboard')) {
        $h .= '<h2 class="sw-sw-group">Für dich</h2><div class="sw-sw-grid">'
            . sw_entdecken_card('Mein Silberwacht', SW_SW_FEATURES['dashboard'][2], 'mein-silberwacht')
            . (sw_sw_on('inserate') ? sw_entdecken_card('Kleinanzeige aufgeben', SW_SW_FEATURES['inserate'][2], 'inserieren',
                sw_sw_state('inserate') === 'vorschau' ? '<span class="sw-sw-badge">Vorschau</span>' : '') : '')
            . '</div>';
    }
    $auch = '';
    foreach (SW_ENTDECKEN_AUCH as [$feat, $p]) {
        if (!sw_sw_on($feat)) continue;
        $t = esc_html(SW_SW_FEATURES[$feat][0]) . ' – ' . esc_html(SW_SW_FEATURES[$feat][2]);
        $auch .= '<li>' . ($p !== '' ? '<a href="' . esc_url(home_url('/' . $p . '/')) . '">' . $t . '</a>' : $t) . '</li>';
    }
    if ($auch !== '') $h .= '<h2 class="sw-sw-group">Außerdem</h2><ul class="sw-sw-auch">' . $auch . '</ul>';
    return $h;
});

add_action('wp_head', function () {
    if (!is_page('entdecken') && !sw_sw_previewer()) return;
    echo '<style>
.sw-sw-preview{background:repeating-linear-gradient(135deg,rgba(226,176,74,.14) 0 12px,rgba(226,176,74,.06) 12px 24px);border:1px solid var(--wp--preset--color--accent-1);border-radius:6px;padding:.5rem .9rem;font-size:.9rem}
.sw-sw-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:1rem;margin:1rem 0 2rem}
.sw-sw-card{display:flex;gap:.8rem;align-items:flex-start;padding:1rem 1.1rem;border:1px solid rgba(205,191,164,.25);border-radius:8px;background:var(--wp--preset--color--accent-5);color:inherit;text-decoration:none;transition:border-color .15s,transform .15s}
a.sw-sw-card:hover{border-color:var(--wp--preset--color--accent-1);transform:translateY(-2px)}
.sw-sw-card strong{font-family:var(--wp--preset--font-family--vollkorn,serif);font-size:1.15rem;color:var(--wp--preset--color--accent-1)}
.sw-sw-card img{flex:none;border-radius:6px;border:1px solid rgba(205,191,164,.35)}
.sw-sw-card div{display:flex;flex-direction:column;gap:.3rem;min-width:0}
.sw-sw-card span{font-size:.92rem;opacity:.85}
.sw-sw-auch{margin:1rem 0 2rem;padding-left:1.2rem;line-height:1.6}.sw-sw-auch a{color:inherit}
.sw-sw-badge.is-login{background:transparent;color:var(--wp--preset--color--accent-1);border:1px solid currentColor}
.sw-sw-badge{align-self:flex-start;font-size:.7rem!important;text-transform:uppercase;letter-spacing:.06em;background:var(--wp--preset--color--accent-2);color:#fff;border-radius:3px;padding:.05rem .4rem;opacity:1!important}
</style>';
});

// ---------------------------------------------------------------- Admin: Schalter (Verwaltung) und Website-Pflege
// wp-admin pflegt die Website, die Server-Verwaltung (/verwaltung/) betreibt den Spielserver.
// Schalter (Bot-Systeme, Funktionen aus/vorschau/an) stehen seit SW-804 nur noch in der Verwaltung auf „Schalter & Baumeister“
// (REST sw/v1/schalter weiter unten); die alte Adresse page=sw-features leitet dorthin um.
// „Website-Pflege“ (page=sw-werkzeuge) = Pflege-Seiten einzelner Funktionen (Unterseiten hängen sich mit
// add_submenu_page('sw-werkzeuge', …) ein). Slugs nie umbenennen.
// Priorität 9: das Elternmenü muss vor den Unterseiten stehen, sonst passen deren Hook-Namen nicht.
const SW_SCHALTER_SEITE = '/verwaltung/schalter';
add_action('admin_init', function () {
    if (($_GET['page'] ?? '') === 'sw-features') { wp_safe_redirect(home_url(SW_SCHALTER_SEITE)); exit; }
});
// SW-807: Server- und Spiel-Seiten liegen in der Verwaltung (/verwaltung/<seite>). WordPress liefert nur noch die Daten:
// REST sw/v1/vw/<seite>/<pfad>, nur mit dem Schlüssel aus <Auftragsordner>/.erweiterung-token (die Verwaltung reicht
// weiter, dienste/dashboard/serverplan/wpseite.js). Wer es war, steht im Kopf X-SW-Wer (sw_vw_wer()).
// Alte wp-admin-Adressen (page=<slug>) leiten mit sw_vw_umleiten() auf die neue Seite um.
function sw_vw_route(string $seite, string $pfad, string $methode, callable $cb): void {
    add_action('rest_api_init', function () use ($seite, $pfad, $methode, $cb) {
        register_rest_route('sw/v1', '/vw/' . $seite . ($pfad !== '' ? '/' . ltrim($pfad, '/') : ''), [
            'methods' => $methode,
            'permission_callback' => fn(WP_REST_Request $r) => function_exists('sw_erw_rest_ok') && sw_erw_rest_ok($r),
            'callback' => function (WP_REST_Request $r) use ($cb) {
                try {
                    $aus = $cb($r);
                    if ($aus instanceof WP_REST_Response || $aus instanceof WP_Error) return $aus;
                    return new WP_REST_Response(is_array($aus) ? $aus + ['ok' => true] : ['ok' => true, 'daten' => $aus], 200);
                } catch (InvalidArgumentException $e) {
                    return new WP_REST_Response(['ok' => false, 'fehler' => $e->getMessage()], 400);
                } catch (Throwable $e) {
                    return new WP_REST_Response(['ok' => false, 'fehler' => $e->getMessage()], 500);
                }
            },
        ]);
    });
}
function sw_vw_wer(?WP_REST_Request $r = null): string {
    $w = $r ? preg_replace('/[^\w .@-]/u', '', (string) $r->get_header('x_sw_wer')) : '';
    return ($w !== '' ? mb_substr($w, 0, 40) : '?') . ' (Verwaltung)';
}
function sw_vw_umleiten(string $slug, string $seite): void {
    add_action('admin_init', function () use ($slug, $seite) {
        if (($_GET['page'] ?? '') === $slug && current_user_can('manage_options')) { wp_safe_redirect(home_url('/verwaltung/' . $seite)); exit; }
    });
}

add_action('admin_menu', function () {
    add_menu_page('Website-Pflege', 'Website-Pflege', 'manage_options', 'sw-werkzeuge', 'sw_sw_werkzeuge_page', 'dashicons-admin-tools', '3.01');
    add_submenu_page('sw-werkzeuge', 'Website-Pflege', 'Übersicht', 'manage_options', 'sw-werkzeuge', 'sw_sw_werkzeuge_page');
}, 9);
// Website-Pflege alphabetisch, „Übersicht“ bleibt oben (Name nicht „Werkzeuge“: so heißt schon tools.php)
add_action('admin_menu', function () {
    global $submenu;
    if (empty($submenu['sw-werkzeuge'])) return;
    $alle = array_values($submenu['sw-werkzeuge']);
    $kopf = array_shift($alle);
    usort($alle, fn($a, $b) => strcoll(wp_strip_all_tags($a[0]), wp_strip_all_tags($b[0])));
    $submenu['sw-werkzeuge'] = array_merge([$kopf], $alle);
}, 998);
add_action('admin_bar_menu', function ($bar) {
    if (!current_user_can('manage_options')) return;
    $bar->add_node(['id' => 'sw-features', 'title' => 'Schalter', 'href' => home_url(SW_SCHALTER_SEITE)]);
    $bar->add_node(['id' => 'sw-werkzeuge', 'title' => 'Website-Pflege', 'href' => admin_url('admin.php?page=sw-werkzeuge')]);
}, 80);

function sw_sw_werkzeuge_page(): void {
    global $submenu;
    if (!current_user_can('manage_options')) return;
    echo '<div class="wrap"><h1>Website-Pflege</h1><p>Pflege-Seiten einzelner Website-Funktionen. Funktionen ein- und ausschalten: '
        . '<a href="' . esc_url(home_url(SW_SCHALTER_SEITE)) . '">Server-Verwaltung → Schalter &amp; Baumeister</a>. Den Spielserver betreibt die '
        . '<a href="' . esc_url(admin_url('admin.php?page=sw-verwaltung')) . '">Server-Verwaltung</a>.</p><ul class="ul-disc">';
    foreach ($submenu['sw-werkzeuge'] ?? [] as $s) {
        if ($s[2] === 'sw-werkzeuge' || !current_user_can($s[1])) continue;
        echo '<li><a href="' . esc_url(admin_url('admin.php?page=' . $s[2])) . '">' . esc_html(wp_strip_all_tags($s[3] ?: $s[0])) . '</a></li>';
    }
    // SW-807: Server- und Spiel-Seiten sind in die Verwaltung umgezogen
    $vw = ['wissen' => 'Wissensdatenbank', 'login-nachricht' => 'Login-Nachricht', 'discord' => 'Discord-Meldungen',
        'gildenverwaltung' => 'Gilden verwalten', 'eingangstor' => 'Eingangstor', 'client-download' => 'Client-Download',
        'ruhm-statistik' => 'Ruhm & Shop (Statistik)', 'clientberichte' => 'Client-Berichte'];
    echo '</ul><h2>In der Server-Verwaltung</h2><p>Was Server oder Spiel betrifft, liegt jetzt in der Verwaltung:</p><ul class="ul-disc">';
    foreach ($vw as $id => $name) echo '<li><a href="' . esc_url(home_url('/verwaltung/' . $id)) . '">' . esc_html($name) . '</a></li>';
    echo '</ul><p class="description">Nicht im Menü, aber weiter über die Adresse erreichbar: '
        . '<a href="' . esc_url(admin_url('admin.php?page=sw-tabularasa')) . '">Tabula rasa</a> (Oberfläche: Server-Verwaltung → Sicherungen), '
        . '<a href="' . esc_url(admin_url('admin.php?page=sw-erweiterung')) . '">Erweiterungswechsel</a> (Oberfläche: Server-Verwaltung → Welt &amp; Fahrplan).</p></div>';
}

/** Bot-Systeme speichern: Website (Option sw_systeme) und Welt (sw_bot_einstellung; Belagerungen beim nächsten Weltstart). */
function sw_systeme_speichern(array $an, string $von): string {
    $neu = [];
    foreach (array_keys(SW_SYSTEME) as $k) $neu[$k] = !empty($an[$k]) ? 1 : 0;
    if ($neu['hueter'] && !$neu['seelenfaden']) $neu['hueter'] = 0;
    update_option('sw_systeme', $neu, true);
    foreach (['sw_fk_html', 'sw_tk_data', 'sw_wdb_rang'] as $t) delete_transient($t);   // zwischengespeicherte Seitenteile ohne Systemstand im Schlüssel
    if (!function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return 'Website gespeichert, Spieldatenbank nicht erreichbar – die Welt folgt erst nach erneutem Speichern.';
    $n = function_exists('sw_lm_db_names') ? sw_lm_db_names() : ['char' => 'acore_characters'];
    $char = preg_replace('/[^a-z0-9_]/', '', $n['char']);
    $st = $db->prepare("INSERT INTO {$char}.sw_bot_einstellung (schluessel, wert, von) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE wert = VALUES(wert), von = VALUES(von)");
    if (!$st) { $db->close(); return 'Welt nicht umgestellt: ' . $db->error; }
    foreach (SW_SYSTEME as $k => $d) {
        foreach ($d['welt'] as $key) {
            $w = (string) $neu[$k]; $v = mb_substr($von, 0, 40);
            $st->bind_param('sss', $key, $w, $v); $st->execute();
        }
    }
    $key = 'Conf:mod_city_siege.conf:CitySiege.Enabled'; $w = (string) $neu['belagerung']; $v = mb_substr($von, 0, 40);
    $st->bind_param('sss', $key, $w, $v); $st->execute();
    $st->close(); $db->close();
    return '';
}

// SW-804: Schnittstelle für die Verwaltung (Seite „Schalter & Baumeister“, Dashboard routes/schalter.js reicht weiter)
//   GET  /wp-json/sw/v1/schalter → sw_schalter_zustand()
//   POST /wp-json/sw/v1/schalter {art: 'systeme', an: {system: 0|1}, nutzer}
//                                 {art: 'funktion', slug, stand: aus|vorschau|an, nutzer}
//                                 {art: 'extra', name, an: bool, nutzer}
// Schlüssel wie beim Erweiterungswechsel: Kopf X-SW-Token = <Auftragsordner>/.erweiterung-token.
// Zusatzeinstellungen einer Funktion (z. B. Steckbriefe: KI-Porträt) melden sich über den Filter sw_schalter_extras
// ([name => [funktion, titel, hilfe, an]]) und speichern über die Aktion sw_schalter_extra_setzen($name, $an).
function sw_schalter_rest_ok(WP_REST_Request $r): bool {
    if (function_exists('sw_erw_rest_ok')) return sw_erw_rest_ok($r);
    $f = (defined('SW_NP_DIR') ? SW_NP_DIR : '/srv/nullpunkt-auftraege') . '/.erweiterung-token';
    $t = is_file($f) ? trim((string) file_get_contents($f)) : '';
    return strlen($t) >= 32 && hash_equals($t, (string) $r->get_header('x_sw_token'));
}

/** SW-806: Kopfkommentar einer Funktionsdatei (features/<slug>.php) als Text – technische Beschreibung für die Verwaltung. */
function sw_schalter_kopf(string $slug): string {
    $f = WPMU_PLUGIN_DIR . '/sw-features/' . $slug . '.php';
    if (!is_file($f)) $f = __DIR__ . '/features/' . $slug . '.php';   // Repo-Ansicht ohne Container
    if (!is_file($f)) return '';
    $code = (string) file_get_contents($f, false, null, 0, 20000);
    foreach (token_get_all($code) as $tok) {
        if (!is_array($tok) || $tok[0] === T_OPEN_TAG || $tok[0] === T_WHITESPACE) continue;
        if ($tok[0] !== T_COMMENT && $tok[0] !== T_DOC_COMMENT) return '';
        $z = preg_split('/\R/', $tok[1]);
        $z = array_map(fn($l) => preg_replace('#^\s*(/\*+|\*/|\*\s?|//\s?)#', '', rtrim($l)), $z);
        $txt = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $z)));
        return mb_strlen($txt) > 1800 ? mb_substr($txt, 0, 1800) . ' …' : $txt;
    }
    return '';
}

function sw_schalter_zustand(): array {
    $sys = (array) get_option('sw_systeme', []);
    $systeme = [];
    foreach (SW_SYSTEME as $k => $d) {
        $systeme[] = ['key' => $k, 'titel' => $d['titel'], 'text' => $d['text'], 'an' => !isset($sys[$k]) || (bool) $sys[$k],
            'funktionen' => $d['funktionen'], 'seiten' => $d['seiten'], 'welt' => $d['welt']];
    }
    $st = (array) get_option('sw_sw_state', []);
    $extras = (array) apply_filters('sw_schalter_extras', []);
    $gruppen = [];
    foreach (SW_SW_GROUPS as $g => $gname) {
        $liste = [];
        foreach (SW_SW_FEATURES as $slug => $f) {
            if ($f[1] !== $g) continue;
            $cur = in_array($st[$slug] ?? '', ['aus', 'vorschau', 'an'], true) ? $st[$slug] : 'vorschau';
            $ex = [];
            foreach ($extras as $name => $e) if (($e[0] ?? '') === $slug) $ex[] = ['name' => $name, 'titel' => $e[1], 'hilfe' => $e[2], 'an' => (bool) $e[3]];
            $liste[] = ['slug' => $slug, 'titel' => $f[0], 'text' => $f[2], 'seite' => $f[3] !== '' ? '/' . $f[3] . '/' : '',
                'stand' => $cur, 'gebaut' => is_file(WPMU_PLUGIN_DIR . '/sw-features/' . $slug . '.php'),
                'system_aus' => sw_system_aus_fuer($slug),
                'system' => (string) (array_key_first(array_filter(SW_SYSTEME, fn($d) => in_array($slug, $d['funktionen'], true))) ?? ''),
                'kopf' => sw_schalter_kopf($slug),
                'wartet' => ($cur === 'an' && sw_sw_state($slug) !== 'an') ? (sw_sw_waiting($slug) ?: 'es fehlen Angaben') : '',
                'extras' => $ex];
        }
        if ($liste) $gruppen[] = ['key' => $g, 'name' => $gname, 'funktionen' => $liste];
    }
    return ['systeme' => $systeme, 'gruppen' => $gruppen,
        'entdecken' => home_url('/entdecken/'), 'vorschau' => home_url('/entdecken/?sw_vorschau=' . sw_sw_key())];
}

function sw_schalter_setzen(WP_REST_Request $r) {
    $b = (array) $r->get_json_params();
    $von = mb_substr('Verwaltung ' . sanitize_text_field((string) ($b['nutzer'] ?? '?')), 0, 40);
    $art = (string) ($b['art'] ?? '');
    if ($art === 'systeme') {
        $f = sw_systeme_speichern((array) ($b['an'] ?? []), $von);
        sw_sw_sync_pages(true);
        return ['ok' => true, 'text' => $f ?: 'Bot-Systeme gespeichert. Im Spiel wirkt es binnen einer Minute, Belagerungen ab dem nächsten Weltstart.',
            'warnung' => $f !== '', 'zustand' => sw_schalter_zustand()];
    }
    if ($art === 'funktion') {
        $slug = sanitize_key((string) ($b['slug'] ?? ''));
        $stand = (string) ($b['stand'] ?? '');
        if (!isset(SW_SW_FEATURES[$slug]) || !in_array($stand, ['aus', 'vorschau', 'an'], true))
            return new WP_REST_Response(['ok' => false, 'text' => 'Unbekannte Funktion oder Stufe'], 400);
        $st = (array) get_option('sw_sw_state', []);
        $alt = $st[$slug] ?? 'vorschau';
        $st[$slug] = $stand;
        update_option('sw_sw_state', $st);
        sw_sw_sync_pages(true);
        error_log("SW-804: Funktion $slug $alt → $stand ($von)");
        $txt = 'Gespeichert.' . ($stand === 'aus' ? ' Ihre Seiten sind jetzt Entwürfe.' : '');
        return ['ok' => true, 'text' => $txt, 'zustand' => sw_schalter_zustand()];
    }
    if ($art === 'extra') {
        $name = sanitize_key((string) ($b['name'] ?? ''));
        if (!isset(((array) apply_filters('sw_schalter_extras', []))[$name]))
            return new WP_REST_Response(['ok' => false, 'text' => 'Unbekannte Einstellung'], 400);
        do_action('sw_schalter_extra_setzen', $name, !empty($b['an']));
        return ['ok' => true, 'text' => 'Gespeichert.', 'zustand' => sw_schalter_zustand()];
    }
    return new WP_REST_Response(['ok' => false, 'text' => 'Unbekannte Art'], 400);
}

add_action('rest_api_init', function () {
    register_rest_route('sw/v1', '/schalter', [
        ['methods' => 'GET', 'callback' => fn() => sw_schalter_zustand(), 'permission_callback' => 'sw_schalter_rest_ok'],
        ['methods' => 'POST', 'callback' => 'sw_schalter_setzen', 'permission_callback' => 'sw_schalter_rest_ok'],
    ]);
});

// ---------------------------------------------------------------- Bilder und 3D-Modelle von Kreaturen (lokal, Caddy /zam3d/)
/** Erste Anzeige-ID (CreatureDisplayID) je Kreatur-Eintrag: [entry => displayId]. */
function sw_npc_displays(array $entries): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $entries))));
    if (!$ids || !function_exists('sw_lm_connect')) return [];
    $db = sw_lm_connect();
    if (!$db) return [];
    $n = sw_lm_db_names();
    $out = [];
    foreach (sw_lm_rows($db, "SELECT CreatureID, CreatureDisplayID FROM {$n['world']}.creature_template_model
        WHERE CreatureID IN (" . implode(',', $ids) . ") ORDER BY CreatureID, Idx") as $r) {
        $out[(int) $r['CreatureID']] ??= (int) $r['CreatureDisplayID'];
    }
    return $out;
}

/** Gerendertes Bild (Wowhead-Webthumb, transparent, 300×300) – relativ, weil die Seiten zwischengespeichert werden
 *  und sowohl über die LAN-Adresse als auch über die öffentliche Domain aufgerufen werden. Liegt lokal
 *  (werkzeuge/zam_lokal_mehr.py → daten/zam-lokal/wrath/webthumbs); fehlt eines, liefert Caddy ein leeres Bild. */
function sw_npc_thumb(int $display): string {
    return '/zam3d/wrath/webthumbs/npc/' . ($display % 256) . '/' . $display . '.webp';
}

/** Was es lokal zu einer Darstellung gibt: 1 Bild, 2 3D-Modell, 3 beides (npc-wrath.json von werkzeuge/zam_lokal_mehr.py).
 *  Ohne die Liste (altes Kachel-Verzeichnis) gilt alles als vorhanden. */
function sw_npc_local(int $display): int {
    static $map = false;
    if ($map === false) {
        $f = (getenv('SW_LIVEMAP_TILES_DIR') ?: '/srv/livemap/tiles') . '/npc-wrath.json';
        $map = is_readable($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : null;
    }
    return $map === null ? 3 : (int) ($map[(string) $display] ?? 0);
}

/** Bildkasten; $mode 'auto' (3D sobald sichtbar), 'tap' (3D nach Antippen) oder '' (nur Bild). Braucht npc3d.js. */
function sw_npc_box(int $display, string $name, string $mode = '', string $class = ''): string {
    $da = $display ? sw_npc_local($display) : 0;
    if (!$da) return '';
    if (!($da & 2)) $mode = '';                                    // kein Modell lokal → nur das Bild
    if (!($da & 1) && $mode === '') return '';
    $img = $da & 1 ? '<img src="' . esc_attr(sw_npc_thumb($display)) . '" alt="" width="300" height="300" loading="lazy">' : '';
    if ($mode === '') return '<div class="npc-pic ' . esc_attr($class) . '" role="img" aria-label="' . esc_attr($name) . '">' . $img . '</div>';
    $tap = $mode === 'tap';
    return '<div class="npc3d ' . esc_attr($class) . '" data-npc3d="' . $display . '" data-npc3d-mode="' . $mode . '"'
        . ($tap ? ' role="button" tabindex="0" aria-label="' . esc_attr($name) . ' in 3D ansehen"' : ' role="img" aria-label="3D-Modell von ' . esc_attr($name) . '"')
        . '>' . $img . '<span class="npc3d-hint">' . ($tap ? 'Antippen für 3D' : '') . '</span></div>';
}

