<?php
/**
 * Silberwacht – Funktion „werkstatt“: Shortcode [sw_werkstatt] (Seite /werkstatt/).
 * Oben „Zuletzt neu“ (frisch freigeschaltete Funktionen mit „Neu“, dann das Änderungsprotokoll als Zeitstrahl),
 * darunter „Schon da“ (alle übrigen freigeschalteten Funktionen) und die Roadmap „In Arbeit / Geplant / Ideen“.
 * Daten: SW_WS_LOG und SW_WS_IDEEN unten. „In Arbeit“ kommt automatisch aus SW_SW_FEATURES (Schalter „vorschau“),
 * freigeschaltete Funktionen (Schalter „an“) tragen SW_WS_NEU_TAGE lang „Neu“, danach stehen sie unter „Schon da“;
 * ausgeschaltete fehlen. Pflicht-Seiten (Impressum, Datenschutz, 404, Werkstatt selbst) und reine Admin-Werkzeuge bleiben draußen.
 */
defined('ABSPATH') || exit;

// Änderungsprotokoll: Monat => [[Titel, Text, Link oder ''], …] – neueste zuerst.
// Kurz halten (ein, höchstens zwei Sätze): die ersten drei Einträge zeigt auch das Fenster „Aktuelles“ im Spiel (sw_ws_news_html).
const SW_WS_LOG = [
    'Dezember 2026' => [
        ['Der Schankraum ist offen', 'Unser eigener Chat unter /schankraum/: Anmeldung mit dem Website-Konto, Kanäle für Allgemeines, Handel, Hilfe und je Fraktion. Was du dort schreibst, kommt als dein Hauptcharakter in der Welt an, und die Bots antworten auch.', '/schankraum/'],
        ['Silberwacht 2.0', 'Die Live-Karte in Echtzeit, Schlachtfelder und Arenen mit Spielstand, eine schnellere Website und Bilder statt leerer Nullen. Alles dazu in den Neuigkeiten.', '/silberwacht-2-0/'],
        ['Karte in Echtzeit', 'Die Live-Karte bekommt die Positionen jede Sekunde und lässt die Bots gleichmäßig weiterlaufen, auch nach einem Tabwechsel. Infofenster bleiben offen, bis du sie schließt.', '/karte/'],
        ['Schlachtfelder und Arenen auf der Karte', 'Laufende Schlachtfelder und Arenen zeigen auf der Karte Status, Spielzeit, Spielstand und die Werte beider Seiten.', '/karte/'],
        ['Bilder statt Nullen', 'Wo noch keine Zahlen da sind, etwa an der Börse, in der Zeitung, der Taverne, beim Tippspiel oder in der Stadtwache, zeigt die Website ein Bild passend zu Fraktion, Volk und Zeitalter.', ''],
        ['Schneller und stabiler', 'Die Website rechnet häufige Abfragen nur noch einmal und hält sie im Arbeitsspeicher bereit. Die Lebensglut der Bots übersteht jetzt auch einen Neustart der Welt.', ''],
        ['Feinschliff am Handy', 'Adventskalender, Stadtwache, Beziehungsnetz, Festband und Warenkorb passen jetzt auch aufs Handy, und das Tippspiel ist wieder zu sehen.', ''],
        ['Lebensglut ist da', 'Kämpfe, Quests, lange Wege und der Tod zehren an deiner Glut, Essen und Trinken fachen sie an, und wer im Gasthaus ausloggt, entzündet sie neu. Bei voller Glut gibt es etwas mehr Erfahrung, .glut zeigt deinen Stand.', '/lebensglut/'],
        ['Seelenfaden: Bots mit eigenem Willen', 'Jeder Bot hat ein Wesen, eine Stimmung, Erinnerungen und Lebensziele und entscheidet selbst, was er als Nächstes tut. Im Steckbrief und im Bot-Fenster der Karte steht, was ihn gerade bewegt.', '/steckbriefe/'],
        ['Werde Baumeister', 'Melde dich auf deiner Startseite als Baumeister und teste Neues vor allen anderen, zum Beispiel „Fragt Cain“, den Ratgeber im Spiel. Wer mittestet, kommt in die Ehrenhalle.', '/'],
        ['Die Ehrenhalle', 'Tafeln, Büsten und Standbilder für Bots im Ruhestand und verdiente Abenteurer. Die Halle bleibt über Zeitalter und Stunde null hinweg stehen.', '/ehrenhalle/'],
        ['Belagerung durchs Portal', 'Kriegsmagier öffnen am Sammelplatz ein Portal, das Heer tritt in Wellen hindurch und schlägt sein Lager vor der Stadt auf. In jeder Hauptstadt der Angreifer steht ein Heerportal: Ab Stufe 20 läufst du einfach hindurch und ziehst mit.', '/stadtwache/'],
        ['Leben im Gasthaus', 'Abends sitzen die Bots bei Krug und Würfelspiel im Gasthaus, nachts nehmen sie ein Zimmer. Wer zu tief ins Glas geschaut hat, fordert schon mal zum Duell vor der Tür.', ''],
        ['Taschendiebe und Stadtwache', 'Diebe ziehen auch dir ein paar Silber aus der Tasche. Du bekommst eine Beschreibung des Täters, nimmst ihn ins Ziel und tippst .stellen – die Wache führt ihn in den Kerker. Wer Unschuldige beschuldigt, zahlt.', '/kopfgeld/'],
        ['Gerüchteküche', 'Bots erzählen sich, wo es gefährlich ist, was Waren kosten und wer eine Gruppe sucht, und richten sich danach.', ''],
        ['Bots halten Wort', 'Sagt dir ein Bot im Chat etwas zu, kommt er auch oder sagt ehrlich ab. Verabredest du eine Uhrzeit, loggt er dafür ein.', ''],
        ['Deckard Cain grüßt dich', 'Beim Einloggen erzählt Cain vom jüngsten Ereignis, wer länger fort war, findet einen Brief von ihm. Seine Briefe tragen seinen Namen und sind gut lesbar.', ''],
        ['Die Waage der Chronik', 'In der Bibliothek von Sturmwind und in der Feste Grommash entscheidest du bei Deckard Cain mit, ob die Welt im Kapitel verweilt oder vorrückt. Eine Stimme je Konto und Kapitel.', '/zeitstrahl/'],
        ['Aufgeräumter Chat', 'Eine Filterleiste im Tab „Allgemein“, ein Ziehgriff für die Größe und ein Chat-Knopf, der alles bis auf sich selbst einklappt. Beim Einloggen keine Technikmeldungen mehr.', ''],
        ['Mehr Neulinge in den Startgebieten', 'Jeden Tag beginnen bis zu 200 neue Bots auf Stufe 1. Der Azeroth-Build stellt sie in der Rubrik „Neu in Azeroth“ vor.', '/build/'],
        ['Angekündigt: Seelenfaden', 'Die Bots bekommen ein Wesen, eine Stimmung, Erinnerungen, Lebensziele und einen eigenen Willen. Auf der Karte und im Steckbrief siehst du, was sie fühlen und gerade vorhaben.', '/seelenfaden-bots-mit-eigenem-willen/'],
        ['Angekündigt: Lebensglut', 'Hunger, Müdigkeit, Arm und Reich: Bald brauchen Abenteurer Essen und Schlaf, Bots betteln, handeln und stehlen auch mal. Alles dazu in der Ankündigung.', '/lebensglut-das-leben-hinter-den-abenteuern/'],
        ['Bots würfeln mit', 'In deiner Gruppe würfeln die Bots jetzt um die Beute: Bedarf auf das, was sie wirklich brauchen, Gier auf den Rest, Rezepte nach ihrem Beruf.', ''],
        ['Neues Gewand in drei Zeitaltern', 'Die Website sieht aus wie eine Festung, die mit der Welt altert: intakt in Classic, von Fel zerfressen in The Burning Crusade, vereist in Wrath of the Lich King. Rahmen, Farben und Hintergründe wechseln mit jedem Zeitalter.', '/neuigkeiten/'],
        ['Anmelden am Tor', 'Anmelden und Registrieren geschehen direkt im Tor auf der Startseite, von jeder Seite aus. Am Handy füllt der Anmeldestein den ganzen Bildschirm.', '/'],
        ['Deine Startseite', 'Angemeldet begrüßt dich die Startseite mit deinem Helden, der Welt in Zahlen, dem Marktbericht und allem, was seit deinem letzten Besuch passiert ist.', '/'],
        ['Karte im Spiel-Look', 'Die Live-Karte trägt Rahmen und Symbole des Zeitalters und zeigt Instanzeingänge, Mondportale und markierte Orte.', '/karte/'],
        ['Besser am Handy', 'Knöpfe und Links sind am Handy groß genug zum Tippen, Eingabefelder zoomen nicht mehr ungefragt, und das Menü funktioniert auch im Querformat.', ''],
        ['Realm-Firsts zum Aufklappen', 'Im Zeitstrahl zeigt jede Realm-First-Karte aufgeklappt, was genau verlangt war und wer es geschafft hat.', '/zeitstrahl/'],
        ['Mehr auf Deutsch', 'Die Wachen im Höllenfeuerbollwerk rufen auf Deutsch, und die Meldungen am Eingang verschlossener Dungeons nennen die nötige Quest auf Deutsch.', ''],
    ],
    'November 2026' => [
        ['Bots kaufen ihre Vorräte selbst', 'Tränke und Munition bekommen Bots nicht mehr geschenkt – sie kaufen sie beim Händler oder im Auktionshaus.', ''],
        ['Schiffe live auf der Karte', 'Schiffe, Zeppeline und Schildkröten fahren in Echtzeit über die Live-Karte, samt Reisenden an Bord. Ist jemand unterwegs, erscheint der Seeweg, und die Reiserouten der Bots sind fein gestrichelt eingezeichnet.', '/karte/'],
        ['Bots schlagen nach, statt zu raten', 'Fragst du einen Bot im Flüstern, mit /s oder in der Gruppe nach Orten, Personen oder Quests, schlägt er in seinem Weltwissen zum aktuellen Kapitel nach.', ''],
        ['NPC-Gespräche auf Deutsch', 'Rund 500 Gesprächstexte von NPCs, die es bisher nur auf Englisch gab, sind übersetzt.', ''],
        ['Wache an der Handwerkerterrasse', 'In Darnassus geht jetzt eine Schildwache am Ufer der Handwerkerterrasse Streife.', ''],
        ['Bots reisen wie echte Abenteurer', 'Statt sich quer durch die Welt zu teleportieren, nehmen die Bots Schiffe, Zeppeline, Aufzüge, Flugmeister und das Mondportal – geplant mit einem eigenen Navi. Am Kai warten sie wie du auf das nächste Schiff.', ''],
        ['Bots wissen, welches Kapitel läuft', 'Bots erzählen nur noch von Orten und Gegnern, die es im aktuellen Kapitel schon gibt – kein Gerede mehr vom Geschmolzenen Kern im Prolog.', ''],
        ['Fehler melden und Ideen einreichen', 'Im Hilfe-Fenster gibt es die Knöpfe „Fehler melden“ und „Idee einreichen“ (oder /bug und /idee), samt Screenshot vom Moment. Unter „Meine Meldungen“ siehst du, wie weit jede Meldung ist, und hängst weitere Bilder an.', '/meine-meldungen/'],
        ['Handwerker unterbieten sich', 'Bot-Handwerker senken ihre Preise im Wettbewerb bis knapp über die Herstellkosten – Barren und andere Handwerkswaren werden dadurch günstiger.', '/boerse/'],
        ['Beziehungsnetz aufgeräumt', 'Das Beziehungsnetz der Bots ist übersichtlicher, mit Filtern und Infokasten. Jeder Bot hat höchstens zwei Rivalen, Freundschaften gehen vor.', '/beziehungen/'],
        ['Der Azeroth-Build wird bunter', 'Neben Kämpfen berichtet das Goblin-Blatt jetzt auch über Handel, Geldbeutel, Gilden und neue Bekanntschaften.', '/build/'],
        ['Unterstadt besser bewacht', 'Vier Streifen der Scheusale ziehen jetzt durch den Kanalring und den Westgang.', ''],
        ['Das Radio spielt wieder', 'Das Ingame-Radio braucht keine Proxy-Einstellung des Systems mehr und weicht bei Tonproblemen auf eine einfachere Ausgabe aus. Die Korrektur kam als Update von selbst.', ''],
        ['Porträts aus dem 3D-Betrachter', 'Der 3D-Betrachter zeigt Gesichter, leuchtende Augen und Umhänge richtig. Die Porträts in den Steckbriefen entstehen nach dem 3D-Brustbild des Bots, mit passender Haltung und Gegend.', '/steckbriefe/'],
        ['Nichts über der Phase', 'Auktionshaus und Handelskontor führen nur Waren, die zur freigeschalteten Stufe passen, und Bots stellen Höheres nicht mehr ein. Das Portal zu den Verwüsteten Landen bleibt bis zum passenden Zeitalter zu.', '/boerse/angebote/'],
        ['Kein Geschenk mehr je Spielstunde', 'Die stündliche Spielzeit-Belohnung ist abgeschaltet: Auf Silberwacht wird nichts geschenkt, weder Bots noch Spielern. Sie hatte auch Gegenstände aus späteren Erweiterungen verteilt.', ''],
        ['Preisempfehlung in der Börse', 'Jede Warenseite sagt dir, zu welchem Preis sich die Ware im jeweiligen Auktionshaus gut verkauft. Die Diagramme markieren Kapitelwechsel.', '/boerse/'],
        ['Meine Statistik', 'Spielzeit je Tag und Charakter, Tempo, Meilensteine und alle Spielzähler deiner Charaktere – im Vergleich mit Bots und anderen Spielern.', '/meine-statistik/'],
        ['Post und Auktionen auf der Website', 'Lies die Briefe deiner Charaktere und sieh laufende Auktionen, Gebote und Verkäufe – nur für dich, ohne im Spiel etwas zu verändern.', '/postfach/'],
        ['Akku-Anzeige und Energiesparen', 'Auf dem Laptop zeigt der Client unter der Uhr den Akkustand. Im Akkubetrieb senkt er Bildrate und Grafik und pausiert Downloads; Warnungen melden schwachen Akku oder eine langsame Verbindung.', ''],
        ['Volle Questziele kommen schneller zurück', 'Warten mehrere Abenteurer auf denselben Questgegner, erscheint er schneller wieder. Bots meiden überlaufene Quests und lassen echten Spielern freie Questgegner.', ''],
        ['Begrüßung für Angemeldete', 'Angemeldet zeigt die Startseite deinen Helden und was seit deinem letzten Besuch passiert ist – in der Welt und am Markt.', '/'],
        ['Neubeginn im Prolog', 'Am 21. November hat die Welt im Prolog neu begonnen: Höchststufe 19, und sie steigt Kapitel für Kapitel. Was gerade läuft, zeigt im Spiel der Befehl .kapitel.', '/neuigkeiten/'],
        ['Kapitel der Geschichte', 'Jede Phase ist ein Kapitel mit eigener Geschichte – beim Login und im Volks-Intro siehst du, welches gerade läuft. Der Almanach kündigt spätere Inhalte an, Arena, Schlachtfelder und Turnier folgen der Höchststufe.', '/wissen/'],
        ['Bots fangen klein an', 'Neue Bots beginnen auf Stufe 1 und leveln selbst. Sie kaufen ihr Essen, machen abends Feierabend im Gasthaus und betteln, wenn das Gold knapp wird.', ''],
        ['Weltkarte je Zeitalter', 'Die Weltkarte im Spiel und auf der Website zeigt, was im aktuellen Zeitalter erreichbar ist. Auf der Website kommen beim Heranzoomen scharfe Gebietskarten, auch am Handy.', '/karte/'],
        ['Wartungsseite statt Fehlermeldung', 'Ist die Spielwelt kurz offline, zeigt die Website, warum und wann es weitergeht – mit Tipps zum aktuellen Kapitel.', ''],
        ['Neue Welt am 19. November', 'Azeroth hat noch einmal von vorn begonnen: Alle Charaktere fingen frisch in Classic an, Bestenlisten, Ruhm und Zeitung starteten bei null.', '/neuigkeiten/'],
        ['Bildarchiv und Bilder einsenden', 'Über 700 Bilder aus Azeroth – Konzeptkunst und Zeitungsstiche – zum Stöbern und Filtern. Eigene Screenshots und Fan-Kunst kannst du einsenden; jedes aufgenommene Bild bringt Ruhm.', '/bildarchiv/'],
        ['Questtexte mit deinem Namen', 'In der Wissensdatenbank stehen Questtexte jetzt mit dem Namen deines Charakters statt „<Name>“ – wähle oben, als wer du liest.', '/wissen/'],
        ['Völker und Klassen erklärt', 'Die Wissensdatenbank hat Artikel zu allen zehn Völkern und allen Klassen, und die Website verlinkt sie überall, wo sie erwähnt werden.', '/wissen/'],
        ['Wochenaufgaben: Ruhm selbst abholen', 'Geschaffte Wochenaufgaben holst du jetzt mit einem Klick ab. Ab dem 23. November gibt es zwei Aufgaben auf der Website und neue Aufträge wie Bild einsenden, Tipp abgeben, Brief an einen Bot, Umfrage oder Arenakampf.', '/wochenaufgaben/'],
        ['Die große Marktreform', 'Das Auktionshaus lebt: Hunderte Bots handeln ihre Beute zum Marktpreis, statt dass ein Händler-Bot die Preise diktiert. Spekulanten aus zwei Handelshäusern kaufen günstig und verkaufen mit Gewinn – für ihre Fraktion.', '/boerse/haeuser/'],
        ['Arena und Wochenturnier', 'Bots kämpfen ab Stufe 60 in der Arena und auf den Schlachtfeldern. Jedes Wochenende steigt das 3v3-Turnier mit Gold, Ruhm, Titel und Wanderpokal – das erste am 21. und 22. November.', '/arena/'],
        ['Leben in den Hauptstädten', 'Rund 130 Bürger je Hauptstadt arbeiten, handeln und plaudern nach eigenem Tagesablauf. Besuchende Bots stellen Waren her und handeln mit dir – öffne einfach ein Handelsfenster.', ''],
        ['Börse von Azeroth', 'Jede Ware hat ihre eigene Kursseite mit Verlauf, günstigsten Angeboten und Händlerpreis, dazu Indizes, Gewinner und Verlierer.', '/boerse/'],
        ['Ein Bot als fester Begleiter', 'Setz einen Bot auf deine Freundesliste, und er levelt mit dir mit – höchstens fünf Stufen entfernt und online, solange du es bist. Bis zu vier je Account, Übersicht mit .buddy.', ''],
        ['Belagerungen mit Bots – und auf Deutsch', 'Bis zu 75 Bots je Seite ziehen in jede Stadtbelagerung. Ansagen und Addon sind auf Deutsch, und die Website zeigt die Lage live in Blau und Rot.', '/stadtwache/'],
        ['Kein Ruckeln mehr im Kampf', 'Ein Fehler im Belagerungs-Addon ließ das Spiel bei jedem Treffer kurz hängen. Er ist behoben und kam als Update von selbst.', ''],
        ['Zwei Zeitungen: Build und Kurier', 'Montags bis samstags um 6 Uhr erscheint der „Azeroth-Build“, das laute Goblin-Blatt. Sonntags kommt der Azeroth-Kurier als große Wochenausgabe im Kupferstich-Stil.', '/zeitung/'],
        ['Erzfeinde lernen dazu', 'Erzfeinde passen sich an, wie man sie bekämpft, bekommen Beinamen und gehen im Kampf gezielt auf Heiler und Angeschlagene los.', '/kopfgeld/'],
        ['Nur Classic-Waren im Auktionshaus', 'Waren aus späteren Erweiterungen kommen erst mit der jeweiligen Erweiterung ins Auktionshaus.', '/boerse/angebote/'],
        ['Mehr Hilfe im Spiel', 'Die Wissensdatenbank im Spielmenü erklärt alle Funktionen. Neu: die Quest- & Item-Hilfe mit Fundorten, Beute und Tipps – im Questlog oder mit /qh.', '/wissen/'],
        ['Quest-Sackgassen beseitigt', 'Die Todespirscher-Reihe führt zur richtigen Fortsetzung, und Quests, die niemand abnehmen konnte, sind verschwunden.', ''],
        ['Der Azeroth-Kurier hat eine Redaktion', 'Sechs Redakteure mit eigener Stimme erzählen Geschichten statt Stufenlisten – und setzen sie fort, wenn es weitergeht.', '/zeitung/'],
        ['Ratgeber: Jagdtipps und Fundorte', 'Die besten Jagdgründe je Stufenbereich und „Wo findet man …?“ für Erze und Kräuter, mit Karte und Preis.', '/zeitung/'],
        ['Leserbriefe und Kleinanzeigen', 'Bewohner Azeroths schreiben an den Kurier, und echte Auktionshaus-Angebote erscheinen als Kleinanzeigen.', '/zeitung/'],
        ['Du stehst in der Zeitung', 'Wer etwas Besonderes erlebt, kommt mit seinem Charakternamen in den Kurier. Wer das nicht möchte, schreibt uns.', '/zeitung/'],
        ['Faire Preise bei den Bot-Händlern', 'Bots verkaufen im Auktionshaus nicht mehr unter dem Händlerpreis.', '/boerse/angebote/'],
        ['Weltkarte zählt richtig', 'Die Weltkarte zeigt genau so viele Abenteurer, wie tatsächlich unterwegs sind.', '/karte/'],
        ['Live-Karte mit allen Kontinenten', 'Die Ansicht „Welt“ zeigt alle Kontinente nebeneinander, gestochen scharf. Reisen per Schiff, Zeppelin oder Portal ziehen einen Bogen übers Meer.', '/karte/'],
        ['Erzfeinde dezenter auf der Karte', 'Die Schädel der Erzfeinde auf Welt- und Minikarte sind kleiner und verdecken keine Questziele mehr.', ''],
        ['Weltkarte zum Zoomen', 'Mausrad zoomt, gedrückte Maustaste verschiebt – Spielerpfeil, Gruppe und Questziele wandern mit. Hilfe mit /karte.', ''],
        ['Schärfere Oberfläche', 'Rahmen, Knöpfe, Symbole und Weltkarte gibt es in doppelter Auflösung; der Client lädt sie von selbst nach.', ''],
        ['Silberwacht startet – alle beginnen neu', 'Zum ersten Release wurde die Welt zurückgesetzt: Alle starten in der Classic-Phase mit Höchststufe 60.', '/spielen/'],
        ['Schlanker Client', 'Der Client für Windows, Mac und Linux ist rund 1 GB groß und lädt die übrigen Spieldaten beim Spielen nach.', '/client/'],
        ['Updates kommen von selbst', 'Oberflächen-Updates gelten sofort, alles andere beim nächsten Start. Den Ladestand zeigt der Spielmenü-Knopf.', ''],
        ['Intro und Login-Bildschirm je Phase', 'Jede freigeschaltete Erweiterung bringt ihr eigenes Intro und einen neuen Login-Bildschirm.', ''],
        ['Silberwacht jetzt auch von unterwegs', 'Website und Spielwelt sind über eine öffentliche Domain auch außerhalb des Heimnetzes erreichbar, verschlüsselt und samt Sprachchat.', '/spielen/'],
        ['KI-Begleiter auf der Website', 'Die Seite deiner KI-Begleiter öffnest du direkt hier mit deinem Website-Konto.', ''],
        ['Website und Realm heißen jetzt Silberwacht', 'Website und Spielwelt tragen denselben Namen.', '/'],
        ['Shop überarbeitet', 'Alle Artikel mit neuen Bildern, übersichtlich nach Kategorien sortiert.', '/shop/'],
        ['Ruhmespunkte statt Unity-Marken', 'Die Shop-Währung heißt Ruhmespunkte – verdient mit Spielzeit, Stufen, Erfolgen, Bossen, Belagerungen und Freunde werben.', '/ruhm/'],
        ['Stadtwache mit Belagerungsalarm', 'Wird eine Hauptstadt angegriffen, schlägt die Website auf jeder Seite und auf der Weltkarte Alarm.', '/stadtwache/'],
        ['Fest-Themes', 'Die Website schmückt sich von selbst zum Fest im Spiel.', ''],
        ['Azeroth-Kurier', 'Die Zeitung von Silberwacht mit Bildern, Erzfeinden, Belagerungen und besiegten Bossen.', '/zeitung/'],
        ['Spielerbereich überarbeitet', 'Konto und Charaktere übersichtlicher, alle Texte auf Deutsch.', '/meine-charaktere/'],
    ],
];

// Erweiterungswechsel (features/erweiterung.php, Verlauf sw_erw_verlauf) erscheinen von selbst oben in ihrem Monat –
// nur, solange die Welt wirklich in dieser Phase oder weiter ist (nach einem Rücksprung fallen sie weg).
const SW_WS_PHASE_TEXT = [
    // ziel => [Titel, Text mit %s = Datum und Uhrzeit]; sonst Titel und erster Satz aus SW_ERW_FAHRPLAN
    '61_64' => ['Das Dunkle Portal ist offen', 'Seit dem %s ist The Burning Crusade freigeschaltet: Die Scherbenwelt ist offen, die Höchststufe liegt bei 64.'],
];
/** SW_WS_LOG samt Einträgen zu Erweiterungswechseln (neueste zuerst). */
function sw_ws_log(): array {
    $log = SW_WS_LOG;
    if (function_exists('sw_system_text_aus')) {   // SW-2: nichts über abgeschaltete Bot-Systeme
        foreach ($log as $monat => $eintraege) {
            $log[$monat] = array_values(array_filter($eintraege, fn($e) => !sw_system_text_aus($e[0] . ' ' . $e[1])));
            if (!$log[$monat]) unset($log[$monat]);
        }
    }
    if (!defined('SW_ERW_FAHRPLAN') || !defined('SW_ERW_BRACKETS') || !function_exists('sw_wg_phase')) return $log;
    $jetzt = array_search((string) (sw_wg_phase()['raw'] ?? ''), SW_ERW_BRACKETS, true);
    if ($jetzt === false) return $log;
    $neu = [];
    foreach ((array) get_option('sw_erw_verlauf', []) as $v) {
        $ziel = (string) ($v['nach'] ?? '');
        $zeit = (int) ($v['zeit'] ?? 0);
        $i = array_search($ziel, SW_ERW_BRACKETS, true);
        // Kapitel innerhalb eines Zeitalters (lua_scripts/Wissensdatenbank/Kapitel.lua) erscheinen auch, mit ihrem Satz
        $kap = (!isset(SW_ERW_FAHRPLAN[$ziel]) && function_exists('sw_gs_kapitel_info')) ? sw_gs_kapitel_info($ziel) : null;
        if (!$zeit || (!isset(SW_ERW_FAHRPLAN[$ziel]) && !$kap) || $i === false || $i > $jetzt) continue;
        if ($kap) {
            [$titel, $text] = ['Neues Kapitel: ' . $kap['titel'], 'Seit dem %s: ' . str_replace('%', '%%', $kap['satz'])];
        } else {
            $f = SW_ERW_FAHRPLAN[$ziel];
            [$titel, $text] = SW_WS_PHASE_TEXT[$ziel] ?? [(string) $f[0], 'Seit dem %s: ' . (preg_match('/^.*?\./u', (string) $f[3], $m) ? $m[0] : (string) $f[3])];
        }
        $neu[$zeit] = [wp_date('F Y', $zeit), [$titel, sprintf($text, wp_date('j. F, G:i', $zeit) . ' Uhr'), '/neuigkeiten/']];
    }
    ksort($neu);   // älteste zuerst, damit der jüngste Wechsel ganz oben landet
    foreach ($neu as [$monat, $eintrag]) {
        if (isset($log[$monat])) array_unshift($log[$monat], $eintrag);
        else $log = [$monat => [$eintrag]] + $log;
    }
    return $log;
}

// In Arbeit, aber ohne Schalter im Schaltgerüst (erscheint zusätzlich unter „In Arbeit“).
// Mit drittem Wert (Slug) nur, solange dieser Schalter hier noch fehlt (Funktion noch nicht ausgeliefert) – danach zeigt ihn der Schalter.
const SW_WS_ARBEIT = [
    ['Seelenfaden: Bots mit eigenem Willen', 'Was die Bewohner fühlen, wollen und gerade vorhaben: Stimmung, Wesen, Lebens- und Wochenziel und die nächste Absicht mit Grund – im Bot-Fenster der Karte und im Steckbrief.', 'seelenfaden'],
    ['Lebensglut', 'Hunger, Müdigkeit, Arm und Reich: Abenteurer brauchen Essen und Schlaf, Bots betteln, handeln und stehlen auch mal.', 'lebensglut'],
    ['Ehrenhalle', 'Tafeln, Büsten und Standbilder für verdiente Bots und Spieler im Ruhestand – sie bleiben über Zeitalter und Stunde null hinweg stehen.', 'ehrenhalle'],
    // Neuerungen im Beta-Kreis (Weltschalter auf „beta“, docs/schalter.md) – Baumeister testen sie schon
    ['Fragt Cain', 'Frag Deckard Cain im Spiel nach Quests, Orten und Gegnern – mit /cain oder im Reiter der Wissensdatenbank, immer passend zum aktuellen Kapitel. Baumeister testen es schon.'],
    ['Essen nach Güte, Schwäche bei leerer Glut', 'Ein Festmahl füllt die Glut stärker als trockenes Brot, Alkohol gibt es im Gasthaus, und wer die Glut ganz verliert, wird schwach. Baumeister testen es schon.'],
    ['Trunksucht', 'Mancher Bot verfällt dem Krug – vom Gelegenheitstrinker bis zum Penner auf der Straße. Zu sehen im Steckbrief und unter „Am Krug“ auf der Lebensglut-Seite.'],
    ['Navi mit Gedächtnis', 'Bots merken sich, wo sie hängen bleiben und wie lange ein Weg dauert, und wählen nur noch Ziele, die sie auch erreichen.'],
    ['Polizeibericht und Feste in der Zeitung', 'Build und Kurier berichten über Taschendiebe, die Stadtwache und laufende wie kommende Feste.'],
];

// Freigeschaltete Funktionen, die schon einen eigenen Eintrag im Protokoll haben: nicht zusätzlich unter „Gerade freigeschaltet“
const SW_WS_IM_LOG = ['postfach', 'spielstatistik', 'willkommen', 'lebensglut', 'seelenfaden', 'ehrenhalle'];

// Geplant (fest vorgenommen, gerade nicht in Arbeit) als [Titel, Kurztext] – leer = Abschnitt wird nicht gezeigt; Ideen von unten hierher verschieben
const SW_WS_GEPLANT = [
    ['Schärfere Charaktere', 'Haut und Kleidung doppelt so fein, Untote mit wählbarem Verwesungsgrad – kommt, sobald alle Völker fertig sind.'],
];
// Funktionen mit Schalter „vorschau“, die ruhen: stehen unter „Geplant“ statt „In Arbeit“
const SW_WS_GEPLANT_FEAT = ['inserate', 'wachdienst'];

// Ideen für später (noch nicht begonnen)
const SW_WS_IDEEN = [
    // erledigt und darum gestrichen: Screenshot-Galerie (= Bilder einsenden), Admin-Zentrale (intern); Gildenbank: Verwaltung gibt es schon
    'Saison-Pass', 'Abzeichen auf der Charakterseite', 'Signaturbilder', 'Tickets von der Website',
    'Karten-Zeitraffer & Heatmap', 'Wahl des Stadtvogts', 'Wo ist der Bot?', 'Gildenbörse', 'Handwerker-Verzeichnis',
    'Gildenbank zum Durchblättern', 'Gruppenplaner',
];

// Öffentliche Kurztexte, wo die Beschreibung im Schaltgerüst (SW_SW_FEATURES, auch fürs wp-admin) Technik enthält
const SW_WS_TEXT = [
    'werkstatt'  => ['Werkstatt', 'Was zuletzt neu kam und was geplant ist.'],
    'bildhochladen' => ['Bilder einsenden', 'Eigene Screenshots und Fan-Kunst ins Bildarchiv oder unter einen Artikel der Wissensdatenbank – jedes aufgenommene Bild bringt Ruhm.'],
    'teilen'     => ['Vorschaubilder beim Teilen', 'Schöne Bildkarten, wenn du eine Seite im Chat teilst.'],
    'startlage'  => ['Neue Startseite', 'In drei Schritten ins Spiel, dazu Bot des Tages, Termine, Neuigkeiten und die Live-Karte.'],
    'wachdienst' => ['Wachdienst der Stadtwache', '12 Stunden Wachkommando: Dein eigener Trupp rückt im Spiel aus der Kaserne aus und bezieht Posten, die du auf der Stadtkarte zuweist. Ruhm für Rufe, Beute und Sold.'],
];

// Pflichtseiten und reine Admin-Werkzeuge gehören nicht auf die öffentliche Roadmap
const SW_WS_SKIP = ['impressum', 'datenschutz', 'fehlerseite', 'werkstatt', 'statistik', 'tabularasa', 'erweiterung', 'tickets', 'aufgaben', 'spieler'];

// ---------------------------------------------------------------- Gemeinsame Helfer der Pflicht-Seiten (auch in impressum/datenschutz/regeln)
if (!function_exists('sw_pf_enqueue')) {
    function sw_pf_enqueue(): void {
        wp_enqueue_style('sw-pflicht', sw_sw_asset('pflicht.css'), [], null);
    }
}
if (!function_exists('sw_pf_footer')) {
    /** Links zu Impressum, Datenschutz, Regeln … unten im Footer (nur, was für den Besucher sichtbar ist). */
    function sw_pf_footer($html, $block) {
        if (is_admin() || ($block['attrs']['slug'] ?? '') !== 'footer') return $html;
        $links = (array) apply_filters('sw_pf_links', []);
        if (!$links) return $html;
        ksort($links);
        $a = [];
        foreach ($links as $l) $a[] = '<a href="' . esc_url($l[1]) . '">' . esc_html($l[0]) . '</a>';
        $pos = strrpos($html, '</div>');
        return $pos === false ? $html
            : substr_replace($html, '<p class="has-small-font-size sw-pf-footlinks">' . implode(' · ', $a) . '</p>', $pos, 0);
    }
    add_filter('render_block_core/template-part', 'sw_pf_footer', 10, 2);
}
add_filter('sw_pf_links', function ($l) {
    if (sw_sw_on('werkstatt')) $l[40] = ['Werkstatt', home_url('/werkstatt/')];
    return $l;
});

add_action('wp_enqueue_scripts', function () {
    if (is_page('werkstatt') && sw_sw_on('werkstatt')) sw_pf_enqueue();
});

// Seitentitel deutsch (die Seite wurde als „Werkstatt (Roadmap & Änderungen)“ angelegt; einmalig umbenennen, eigene Titel bleiben)
const SW_WS_TITEL = 'Werkstatt – Neues und Pläne';
add_action('init', function () {
    if (get_option('sw_ws_titel') === '4') return;
    $p = get_page_by_path('werkstatt');
    if ($p && in_array(html_entity_decode($p->post_title, ENT_QUOTES, 'UTF-8'), ['Werkstatt (Roadmap & Änderungen)', 'Werkstatt – Neues & Geplantes'], true)) {
        wp_update_post(['ID' => $p->ID, 'post_title' => SW_WS_TITEL]);
    }
    update_option('sw_ws_titel', '4', true);
}, 30);

/**
 * Funktionen aus dem Schaltgerüst nach Zustand: ['an' => [...], 'vorschau' => [...], 'neu' => [...], 'da' => [...]] mit [Titel, Text, Link].
 * 'neu' = höchstens SW_WS_NEU_TAGE Tage „an“, 'da' = die übrigen freigeschalteten. Seit wann eine Funktion da ist: SW_WS_SEIT
 * (bekannte Daten), sonst merkt es sich sw_ws_an_seit (Slug → Zeit, beim ersten Aufruf gelten alle schon freigeschalteten als alt).
 */
const SW_WS_NEU_TAGE = 14;
// Nach dem Start der Website (7. November 2026) dazugekommen – alles andere war von Anfang an da
const SW_WS_SEIT = [
    'arena' => '2026-11-15', 'sportteil' => '2026-11-15', 'dashboard' => '2026-11-16', 'startlage' => '2026-11-16',
    'gildenverwaltung' => '2026-11-17', 'bildarchiv' => '2026-11-19', 'bildhochladen' => '2026-11-19',
    'willkommen' => '2026-11-21', 'postfach' => '2026-11-22', 'spielstatistik' => '2026-11-22',
];
function sw_ws_features(): array {
    $out = ['an' => [], 'vorschau' => [], 'geplant' => [], 'neu' => [], 'da' => []];
    if (!defined('SW_SW_FEATURES') || !function_exists('sw_sw_state')) return $out;
    $seit = get_option('sw_ws_an_seit', null);
    $erst = !is_array($seit);
    $seit = $erst ? [] : $seit;
    $neu = false;
    foreach (SW_SW_FEATURES as $slug => $f) {
        if (in_array($slug, SW_WS_SKIP, true)) continue;
        $st = sw_sw_state($slug);
        if ($st === 'an' && !isset($seit[$slug])) {
            $seit[$slug] = $erst ? 0 : time();
            $neu = true;
        }
        if (!isset($out[$st])) continue;
        [$titel, $text] = SW_WS_TEXT[$slug] ?? [(string) $f[0], (string) $f[2]];
        // Link nur, wenn der Besucher die Seite auch sehen darf
        $link = ($f[3] !== '' && sw_sw_on($slug)) ? '/' . $f[3] . '/' : '';
        $out[$st === 'vorschau' && in_array($slug, SW_WS_GEPLANT_FEAT, true) ? 'geplant' : $st][] = [$titel, $text, $link];
        if ($st !== 'an') continue;
        $ab = isset(SW_WS_SEIT[$slug]) ? (int) strtotime(SW_WS_SEIT[$slug] . ' 12:00') : (int) $seit[$slug];
        $frisch = $ab >= time() - SW_WS_NEU_TAGE * DAY_IN_SECONDS && !in_array($slug, SW_WS_IM_LOG, true);
        $out[$frisch ? 'neu' : 'da'][] = [$titel, $text, $link, $ab];
    }
    if ($erst || $neu) update_option('sw_ws_an_seit', $seit, false);
    usort($out['neu'], fn($a, $b) => $b[3] <=> $a[3]);   // Neuestes zuerst
    return $out;
}

function sw_ws_item(string $title, string $text, string $link, string $tag = ''): string {
    $t = esc_html($title);
    if ($link !== '') $t = '<a href="' . esc_url(home_url($link)) . '">' . $t . '</a>';
    return '<li><strong>' . $t . '</strong>' . $tag . ($text !== '' ? '<p>' . esc_html($text) . '</p>' : '') . '</li>';
}

// ---------------------------------------------------------------- Shortcode
add_shortcode('sw_werkstatt', function () {
    $site = esc_html(get_bloginfo('name') ?: 'Silberwacht');
    $feat = sw_ws_features();

    $h = '<div class="sw-pf sw-pf-ws">'
        . '<p class="sw-pf-lead">Hier siehst du, woran auf ' . $site . ' zuletzt geschraubt wurde und was als Nächstes kommt.</p>';

    // Zuletzt neu
    $h .= '<h2>Zuletzt neu</h2><ol class="sw-pf-tl">';
    if ($feat['neu']) {
        $h .= '<li class="is-month"><p class="sw-pf-month">Gerade freigeschaltet</p></li>';
        foreach ($feat['neu'] as [$t, $x, $l]) $h .= sw_ws_item($t, $x, $l, '<span class="sw-pf-tag is-new">Neu</span>');
    }
    foreach (sw_ws_log() as $month => $items) {
        $h .= '<li class="is-month"><p class="sw-pf-month">' . esc_html($month) . '</p></li>';
        foreach ($items as [$t, $x, $l]) $h .= sw_ws_item($t, $x, $l);
    }
    $h .= '</ol>';

    // Schon da: alle übrigen freigeschalteten Funktionen, knapp (Titel mit Link, Kurztext als Tooltip)
    if ($feat['da']) {
        $h .= '<h2>Schon da</h2><ul class="sw-pf-ideas sw-ws-da">';
        foreach ($feat['da'] as [$t, $x, $l]) {
            $h .= '<li title="' . esc_attr($x) . '">' . ($l !== '' ? '<a href="' . esc_url(home_url($l)) . '">' . esc_html($t) . '</a>' : esc_html($t)) . '</li>';
        }
        $h .= '</ul>';
        if (get_page_by_path('entdecken')) {
            $h .= '<p class="sw-muted">Mit ein paar Worten zu jeder Seite: <a href="' . esc_url(home_url('/entdecken/')) . '">Alles auf einen Blick</a>.</p>';
        }
    }

    // Roadmap
    $h .= '<h2>Was als Nächstes kommt</h2>';
    foreach (SW_WS_ARBEIT as $a) {
        if (isset($a[2]) && defined("SW_SW_FEATURES") && isset(SW_SW_FEATURES[$a[2]])) continue;
        if (function_exists('sw_system_text_aus') && sw_system_text_aus($a[0] . ' ' . $a[1])) continue;   // SW-2
        $feat['vorschau'][] = [$a[0], $a[1], ''];
    }
    $h .= '<h3>In Arbeit <span class="sw-pf-tag">' . count($feat['vorschau']) . '</span></h3>';
    if ($feat['vorschau']) {
        $h .= '<ul class="sw-pf-work">';
        foreach ($feat['vorschau'] as [$t, $x, $l]) {
            $tt = $l !== '' ? '<a href="' . esc_url(home_url($l)) . '">' . esc_html($t) . '</a>' : esc_html($t);
            $h .= '<li><strong>' . $tt . '</strong><small>' . esc_html($x) . '</small></li>';
        }
        $h .= '</ul>';
    } else {
        $h .= '<p class="sw-muted">Gerade ist nichts in Arbeit – aber das ändert sich bestimmt bald.</p>';
    }
    foreach (SW_WS_GEPLANT as [$t, $x]) $feat['geplant'][] = [$t, $x, ''];
    if ($feat['geplant']) {
        $h .= '<h3>Geplant <span class="sw-pf-tag">' . count($feat['geplant']) . '</span></h3><ul class="sw-pf-work">';
        foreach ($feat['geplant'] as [$t, $x, $l]) {
            $tt = $l !== '' ? '<a href="' . esc_url(home_url($l)) . '">' . esc_html($t) . '</a>' : esc_html($t);
            $h .= '<li><strong>' . $tt . '</strong><small>' . esc_html($x) . '</small></li>';
        }
        $h .= '</ul>';
    }

    $h .= '<h3>Ideen für später</h3><ul class="sw-pf-ideas">';
    foreach (SW_WS_IDEEN as $i) $h .= '<li>' . esc_html($i) . '</li>';
    $h .= '</ul>';

    $mail = trim((string) get_option('sw_imp_email', ''));
    $h .= '<p class="sw-notice">Du hast selbst eine Idee? '
        . ($mail !== '' ? 'Schreib sie uns an <a href="mailto:' . antispambot($mail) . '">' . antispambot($mail) . '</a> oder schick ' : 'Schick ')
        . 'im Spiel ein Ticket an die Spielleitung.</p>';
    return $h . '</div>';
});

// ---------------------------------------------------------------- Login-Bildschirm des WoW-Clients: /serveralert
// Die wow.exe lädt beim Start SERVER_ALERT_URL (GlueStrings.lua im Client-Patch patch-deDE-z.MPQ); im Streaming-Client
// holt zusätzlich der Beschleuniger (dinput8.dll, news_path) denselben Pfad und die Login-Oberfläche zeigt ihn über
// SW_News() im Fenster „Aktuelles“. Format: erste Zeile „SERVERALERT:“, danach SimpleHTML (wohlgeformtes XML,
// nur h1/h2/p/br/a). Der Client spricht nur http – darum auf Hetzner (dl-caddy) eine http-Ausnahme für diesen Pfad.
// Aufbau: 1. Rubrik aus dem wp-admin („Neue Funktionen → Login-Nachricht“), 2. Tagesrückblick aus der jüngsten
// Zeitungsausgabe (Azeroth-Build Mo–Sa, Azeroth-Kurier So, jeweils 6 Uhr), 3. die neuesten Werkstatt-Einträge.
const SW_WS_ALERT_MAX  = 3;   // Werkstatt-Einträge
const SW_WS_ALERT_KURZ = 4;   // Kurzmeldungen aus der Zeitung
const SW_WS_ALERT_TAGE = 3;
   // ältere Zeitungen bleiben draußen (dann steht die Rubrik „Zuletzt im Kurier“ nicht mehr für „gestern“)

/** Jüngste Kurier-Ausgabe als [datum, schlagzeile, unterzeile, kurzmeldungen[], link] oder null. */
function sw_ws_alert_zeitung(): ?array {
    if (!defined('SW_Z_CAT')) return null;
    $p = get_posts(['category_name' => SW_Z_CAT, 'post_status' => 'publish', 'post_type' => 'post', 'numberposts' => 1, 'suppress_filters' => true]);
    if (!$p) return null;
    $p = $p[0];
    if (get_post_time('U', true, $p) < time() - SW_WS_ALERT_TAGE * DAY_IN_SECONDS) return null;
    $t = json_decode((string) get_post_meta($p->ID, 'sw_zeitung_texte', true), true);
    if (!is_array($t)) {   // ältere Ausgaben ohne Text-Meta: aus dem Beitrag lesen
        $t = ['schlagzeile' => preg_replace('/^Azeroth-Kurier: /u', '', $p->post_title), 'unterzeile' => $p->post_excerpt, 'kurzmeldungen' => []];
        if (preg_match('~class="sw-z-short".*?<ul>(.*?)</ul>~s', $p->post_content, $m) && preg_match_all('~<li>(.*?)</li>~s', $m[1], $li)) {
            $t['kurzmeldungen'] = array_map(fn($x) => html_entity_decode(wp_strip_all_tags($x), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $li[1]);
        }
    }
    return [get_post_time('U', true, $p), trim((string) ($t['schlagzeile'] ?? '')), trim((string) ($t['unterzeile'] ?? '')),
        array_slice(array_values(array_filter(array_map('trim', (array) ($t['kurzmeldungen'] ?? [])))), 0, SW_WS_ALERT_KURZ), get_permalink($p)];
}

/**
 * Nachrichten als SimpleHTML. $client = 'login' (Fenster „Aktuelles“ am Login, nur h1/h2/p/br/a, keine Farbcodes)
 * oder 'charwahl' (Fenster der Charakterauswahl über mod-breaking-news: version.html, WoW-Farbcodes |cff…|r erlaubt, keine Links).
 */
function sw_ws_news_html(string $client = 'login'): string {
    $farbe = $client === 'charwahl';
    $x = fn(string $s): string => htmlspecialchars(trim(preg_replace('/\s+/u', ' ', $s)), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $c = fn(string $hex, string $s): string => $farbe ? '|cff' . $hex . $s . '|r' : $s;   // Farbe nur in der Charakterauswahl
    $pub  = getenv('SW_REALM_PUBLIC_ADDRESS');
    $base = ($pub !== false && $pub !== '') ? 'https://' . $pub : rtrim(home_url(), '/');
    $abs  = fn(string $url): string => preg_match('~^https?://~', $url) ? preg_replace('~^https?://[^/]+~', $base, $url) : $base . $url;
    $link = fn(string $url, string $text): string => $farbe
        ? '<p>' . $c('aaaaaa', $x($text) . ': ' . $x(preg_replace('~^https?://~', '', $abs($url)))) . '</p>'
        : '<p><a href="' . $x($abs($url)) . '">' . $x($text) . '</a></p>';
    $h1 = fn(string $t): string => '<h1>' . $c('FF6F51', $x($t)) . '</h1>';
    $h2 = fn(string $t): string => '<h2>' . $c('ffd100', $x($t)) . '</h2>';
    $li = fn(string $t): string => '<p>' . $c('40c040', '•') . ' ' . $x($t) . '</p>';
    $h = '<html><body>';
    $stand = $x(trim('Silberwacht ' . (function_exists('sw_silberwacht_version') ? sw_silberwacht_version() : '')) . ' – ' . wp_date('l, j. F Y'));
    if ($farbe) $h .= $h1('Silberwacht') . '<p>' . $c('aaaaaa', $stand) . '</p><br/>';
    // Login: Stand als erste Zeile – die Login-Oberfläche liest daraus auch die Versionsbezeichnung unten links
    // („Silberwacht 1.2“, AccountLogin.lua sucht „Silberwacht <Nummer>“ in SW_News; SW-251)
    else $h .= '<p>' . $stand . '</p><br/>';

    // 0. Blöcke anderer Funktionen ganz oben (z. B. Erweiterungswechsel: Countdown zum Dunklen Portal) – [[Titel, Text], …]
    foreach ((array) apply_filters('sw_ws_news_oben', []) as $blk) {
        [$bt, $bx] = array_pad((array) $blk, 2, '');
        if (trim((string) $bx) === '') continue;
        $h .= ($farbe ? $h2 : $h1)((string) $bt);
        foreach (preg_split('/\R/u', trim((string) $bx)) as $zeile) if (trim($zeile) !== '') $h .= '<p>' . $x($zeile) . '</p>';
        $h .= '<br/>';
    }

    // 1. Rubrik aus dem wp-admin
    $rt = trim((string) get_option('sw_ws_login_titel', ''));
    $rx = trim((string) get_option('sw_ws_login_text', ''));
    if ($rx !== '') {
        $h .= ($farbe ? $h2 : $h1)($rt !== '' ? $rt : 'Vom Gildenrat');
        foreach (preg_split('/\R\s*\R/u', $rx) as $para) {
            $para = trim($para);
            if ($para !== '') $h .= '<p>' . implode('<br/>', array_map($x, preg_split('/\R/u', $para))) . '</p>';
        }
        $h .= '<br/>';
    }

    // 2. Tagesrückblick aus dem Azeroth-Kurier
    if ($z = sw_ws_alert_zeitung()) {
        [$ts, $schlag, $unter, $kurz, $url] = $z;
        $heute = wp_date('Y-m-d', $ts) === wp_date('Y-m-d');
        $h .= ($farbe ? $h2 : $h1)($heute ? 'Gestern auf Silberwacht' : 'Zuletzt im Azeroth-Kurier (' . wp_date('j. F', $ts) . ')');
        if ($schlag !== '') $h .= $farbe ? '<p>' . $c('ffffff', $x($schlag)) . '</p>' : '<h2>' . $x($schlag) . '</h2>';
        if ($unter !== '')  $h .= '<p>' . ($farbe ? $c('aaaaaa', $x($unter)) : $x($unter)) . '</p>';
        foreach ($kurz as $k) $h .= $li($k);
        $h .= $link($url, 'Die ganze Ausgabe im Azeroth-Kurier') . '<br/>';
    }

    // 3. Werkstatt
    $h .= ($farbe ? $h2 : $h1)('Neu auf Silberwacht');
    $n = 0;
    foreach (sw_ws_log() as $items) {
        foreach ($items as [$t, $txt]) {
            if ($n++ >= SW_WS_ALERT_MAX) break 2;
            $h .= $farbe ? '<p>' . $c('ff4040', $x($t) . ':') . ' ' . $x($txt) . '</p>' : '<h2>' . $x($t) . '</h2><p>' . $x($txt) . '</p>';
        }
    }
    $h .= $link('/werkstatt/', 'Alle Neuigkeiten in der Werkstatt');
    if ($farbe) $h .= '<br/><p>' . $c('aaaaaa', $x('Hilfe im Spiel: Fragezeichen-Menü → Wissensdatenbank. Fragen oder Fehler? Melde dich im Schankraum (Chat auf der Website), im Discord oder im Forum.')) . '</p>';
    return $h . '</body></html>';
}

function sw_ws_alert_html(): string { return sw_ws_news_html('login'); }

// ---------------------------------------------------------------- Login-Nachricht pflegen (SW-807: Verwaltung → „Login-Nachricht“, REST sw/v1/vw/login-nachricht)
function sw_ws_login_zustand(): array {
    $z = sw_ws_alert_zeitung();
    return [
        'titel' => (string) get_option('sw_ws_login_titel', ''),
        'text' => (string) get_option('sw_ws_login_text', ''),
        'rueckblick' => $z ? [
            'datum' => wp_date('j. F Y', $z[0]), 'titel' => (string) $z[1], 'kurzmeldungen' => count($z[3]),
        ] : null,
        'rueckblick_tage' => SW_WS_ALERT_TAGE,
        'vorschau' => ['login' => home_url('/serveralert'), 'charwahl' => home_url('/charnews')],
    ];
}
if (function_exists('sw_vw_route')) {
    sw_vw_route('login-nachricht', '', 'GET', fn() => sw_ws_login_zustand());
    sw_vw_route('login-nachricht', 'speichern', 'POST', function (WP_REST_Request $r) {
        $titel = sanitize_text_field((string) $r->get_param('titel'));
        $text = sanitize_textarea_field((string) $r->get_param('text'));
        if (mb_strlen($titel) > 120) throw new InvalidArgumentException('Die Überschrift ist zu lang (höchstens 120 Zeichen).');
        if (mb_strlen($text) > 3000) throw new InvalidArgumentException('Die Nachricht ist zu lang (höchstens 3000 Zeichen).');
        update_option('sw_ws_login_titel', $titel);
        update_option('sw_ws_login_text', $text);
        error_log('[login-nachricht] gespeichert von ' . sw_vw_wer($r));
        return sw_ws_login_zustand() + ['text_meldung' => 'Gespeichert. Login-Bildschirm: beim nächsten Start des Clients. Charakterauswahl: innerhalb von 5 Minuten.'];
    });
}
if (function_exists('sw_vw_umleiten')) sw_vw_umleiten('sw-login', 'login-nachricht');

add_action('init', function () {
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/');
    if ($path !== '/serveralert' && $path !== '/charnews') return;
    // /charnews: Inhalt für version.html (Charakterauswahl, mod-breaking-news) – holt werkzeuge/charnews-sync.sh auf dem Host
    $body = $path === '/charnews' ? sw_ws_news_html('charwahl') . "\n" : "SERVERALERT:\n" . sw_ws_news_html('login') . "\n";
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache, max-age=0');
    header('Content-Length: ' . strlen($body));   // feste Länge: kein chunked für den alten Client
    echo $body;
    exit;
}, 1);
