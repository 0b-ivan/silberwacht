<?php
/*
 * Silberwacht – Changelog ([sw_changelog], Seite /changelog/), SW-803.
 * Alle Software-Änderungen, die bisher in den Neuigkeiten (/neuigkeiten/) und im Änderungsprotokoll der Werkstatt standen,
 * an einem Ort: chronologisch nach Ausgabe (Datum der Neuigkeit), je Eintrag Bereich, Änderung und Ticket vom Arbeitsbrett,
 * wo es eins gibt (das Brett gibt es erst seit dem 23.11.2026, ältere Einträge haben keins).
 *
 * Neuigkeiten kürzen (Entscheidung des Users 13.12.2026): Steht die Funktion auf „an“, ersetzt sie in den Neuigkeiten-Beiträgen
 * die Software-Abschnitte einmalig durch eine kurze Zusammenfassung mit Verweis auf den Changelog (SW_CL_KUERZEN). Ersetzt wird nur,
 * wenn der Beitrag noch genau dem bekannten Stand entspricht (md5); von Hand geänderte Beiträge bleiben unangetastet. WordPress
 * hebt die alte Fassung als Revision auf. Von Hand: wp sw-changelog kuerzen [--trocken].
 *
 * Neue Einträge: oben in SW_CL_AUSGABEN, zusammen mit der Neuigkeit, die sie ankündigt.
 */
defined('ABSPATH') || exit;

// Bereiche: Schlüssel => [Name, Klasse]
const SW_CL_BEREICHE = [
    'spiel'   => 'Spiel',
    'bots'    => 'Bots',
    'handel'  => 'Handel',
    'website' => 'Website',
    'client'  => 'Client',
];

// Ausgaben, neueste zuerst: [Datum (Y-m-d), Titel, Slug der Neuigkeit oder '', [[Bereich, Titel, Text, [Tickets], Link], …]]
const SW_CL_AUSGABEN = [
    ['2026-12-13', 'Der Schankraum ist offen', 'der-schankraum-ist-offen', [
        ['website', 'Schankraum: der eigene Chat', 'Unter /schankraum/ gibt es einen Chat mit Kanälen für Allgemeines, Handel, Hilfe, Bilder, je Fraktion und dem Aushang (Ankündigungen, Chronik, Ruhmeshalle). Anmeldung mit dem Website-Konto.', ['SW-698', 'SW-818'], '/schankraum/'],
        ['website', 'Chat und Spielwelt verbunden', 'Nachrichten aus dem Chat kommen in der Welt an, als der gewählte Hauptcharakter; was in der Welt gerufen wird, steht im Chat. Klick auf einen Spieler oder Bot öffnet ein Flüsterfenster.', ['SW-813', 'SW-814', 'SW-826'], '/schankraum/'],
        ['bots', 'Bots im Chat', 'Bots, die online sind, lesen und antworten im Schankraum, auch im Flüstern. Hüter schreiben mit eigenem Konto und Namenskarte.', ['SW-780', 'SW-820'], ''],
        ['handel', 'Handeln im Chat', 'Auf Angebote im Handelskanal mit dem eigenen Charakter bieten und Spielern oder Bots Gold schenken; das Gold wird geprüft.', ['SW-824', 'SW-829'], ''],
        ['website', 'WoW-Emojis und Kurzzeichen', 'Über 60 Emojis der Halle, einige bewegt. Kurzzeichen wie o/ :) <3 werden zu Emojis, im Chat und im Website-Fenster.', ['SW-821', 'SW-828'], ''],
        ['website', 'Profil und Identität', 'Avatar aus der Galerie, Banner aus dem Bildarchiv, Hauptcharakter statt Pronomen; der Spitzname gilt für die ganze Website.', ['SW-823', 'SW-830', 'SW-833'], ''],
        ['website', 'Chatfenster auf jeder Seite', 'Ein kleines Chatfenster auf der Website, frei verschiebbar; ↗ öffnet direkt den Kanal im großen Chat.', ['SW-812', 'SW-816', 'SW-831'], ''],
        ['website', 'Melden mit Bildschirmfoto', 'Meldungen aus dem Chat kommen mit Bildschirmfoto direkt bei uns an.', ['SW-822'], ''],
    ]],
    ['2026-12-13', 'Silberwacht 2.0', 'silberwacht-2-0', [
        ['website', 'Karte in Echtzeit', 'Die Live-Karte bekommt die Positionen jede Sekunde und lässt die Bots gleichmäßig weiterlaufen, auch nach einem Tabwechsel. Infofenster bleiben offen, bis man sie schließt.', ['SW-688', 'SW-693'], '/karte/'],
        ['website', 'Schlachtfelder und Arenen auf der Karte', 'Laufende Schlachtfelder und Arenen zeigen auf der Karte Status, Spielzeit, Spielstand und die Werte beider Seiten.', ['SW-694'], '/karte/'],
        ['website', 'Bilder statt Nullen', 'Wo noch keine Zahlen da sind (Börse, Zeitung, Taverne, Tippspiel, Stadtwache …), zeigt die Website ein Bild passend zu Fraktion, Volk und Zeitalter.', ['SW-725'], ''],
        ['website', 'Schneller und stabiler', 'Die Website rechnet häufige Abfragen nur noch einmal und hält sie im Arbeitsspeicher (Redis) bereit.', ['SW-669', 'SW-668', 'SW-670', 'SW-672'], ''],
        ['bots', 'Lebensglut übersteht Neustarts', 'Tagwerk, Zimmerfrist, Duell, Tatvorsatz und Haft der Bots bleiben über einen Neustart der Welt erhalten.', ['SW-727'], ''],
        ['website', 'Feinschliff am Handy', 'Adventskalender, Stadtwache, Beziehungsnetz, Festband und Warenkorb passen aufs Handy, und das Tippspiel ist wieder zu sehen.', ['SW-797'], ''],
        ['website', 'Changelog', 'Diese Seite: alle Software-Änderungen nach Datum, mit Bereich und Ticket. Die Neuigkeiten erzählen kurz und verweisen hierher.', ['SW-803'], ''],
        ['website', 'Schalter erklärt (Verwaltung)', 'Die Seite „Schalter & Baumeister“ der Verwaltung erklärt jeden Schalter: was er macht und was bei aus, beta und an passiert.', ['SW-802'], ''],
    ]],
    ['2026-12-09', 'Lebensglut, Seelenfaden, Belagerung durchs Portal', 'lebensglut-seelenfaden-belagerung-durchs-portal-was-seit-dem-4-dezember-neu-ist', [
        ['spiel', 'Lebensglut für Spieler', 'Kämpfe, Quests, lange Wege und der Tod zehren an der Glut, Essen und Trinken fachen sie an, Ausloggen im Gasthaus entzündet sie neu. Bei voller Glut gibt es etwas mehr Erfahrung; .glut zeigt den Stand.', ['SW-392', 'SW-393', 'SW-395'], '/lebensglut/'],
        ['bots', 'Lebensglut für Bots', 'Bots kaufen ihr Essen, zahlen ihr Zimmer, verschulden sich beim Dampfdruckkartell und betteln, wenn es knapp wird. Ohne Glut gehen sie dem Tagwerk nach (Handwerk, Handel, Ausruhen). Die Lebensglut-Seite zeigt Glut, Lebenslagen und Chronik, die Glut-Leiste steht im Bot-Fenster der Karte.', ['SW-394', 'SW-396', 'SW-397', 'SW-398', 'SW-400'], '/lebensglut/'],
        ['bots', 'Leben im Gasthaus', 'Abends sitzen die Bots bei Krug und Würfelspiel im Gasthaus, nachts nehmen sie ein Zimmer. Betrunkene fordern sich zum Duell vor der Tür.', ['SW-549', 'SW-550', 'SW-551', 'SW-552'], ''],
        ['spiel', 'Taschendiebe und Stadtwache', 'Diebe nehmen auch echten Spielern ein paar Silber. Man bekommt eine Täterbeschreibung, nimmt den Dieb ins Ziel und tippt .stellen; zwei Wachen führen ihn in Ketten in den Kerker. Falsche Beschuldigung kostet. Gesuchte stehen am Kopfgeldbrett.', ['SW-399', 'SW-422', 'SW-423', 'SW-424', 'SW-426'], '/kopfgeld/'],
        ['bots', 'Seelenfaden: Bots mit eigenem Willen', 'Jeder Bot hat ein Wesen, eine Stimmung, Erinnerungen und Lebensziele und entscheidet selbst, was er als Nächstes tut. Gemüt und Ziel stehen im Steckbrief, der Reiter „Tagebuch“ erzählt seine Tage.', ['SW-461', 'SW-466', 'SW-467', 'SW-468', 'SW-469', 'SW-474'], '/steckbriefe/'],
        ['bots', 'Gerüchteküche', 'Bots erzählen sich, wo es gefährlich ist, was Waren kosten und wer eine Gruppe sucht, und richten sich danach.', ['SW-548', 'SW-553', 'SW-554', 'SW-555', 'SW-556'], ''],
        ['bots', 'Bots halten Wort', 'Sagt ein Bot im Chat etwas zu, kommt er auch oder sagt ehrlich ab. Für eine verabredete Uhrzeit loggt er ein.', ['SW-585', 'SW-586', 'SW-587'], ''],
        ['bots', 'Mehr Neulinge', 'Jeden Tag beginnen bis zu 200 neue Bots auf Stufe 1 in den Startgebieten. Der Azeroth-Build stellt sie unter „Neu in Azeroth“ vor.', [], '/build/'],
        ['spiel', 'Belagerung durchs Portal', 'Am Sammelplatz öffnen Kriegsmagier in einem Ritual ein Portal, das Heer tritt in Wellen hindurch und schlägt sein Lager vor der Stadt auf. In jeder Hauptstadt der Angreifer steht ein Heerportal; ab Stufe 20 ziehen Spieler einfach mit.', ['SW-464', 'SW-479', 'SW-480', 'SW-512'], '/stadtwache/'],
        ['spiel', 'Deckard Cain grüßt beim Einloggen', 'Cain erzählt beim Login vom jüngsten Ereignis. Wer länger fort war, findet einen Brief von ihm, mit „Deckard Cain“ als Absender und in gut lesbarer Schrift.', ['SW-454', 'SW-333', 'SW-335', 'SW-540'], ''],
        ['spiel', 'Die Waage der Chronik', 'In der Bibliothek von Sturmwind und in der Feste Grommash entscheiden Spieler bei Cain mit, ob die Welt im Kapitel verweilt oder vorrückt. Eine Stimme je Konto und Kapitel.', ['SW-304', 'SW-575'], '/zeitstrahl/'],
        ['website', 'Ehrenhalle', 'Tafeln, Büsten und Standbilder für Bots im Ruhestand und verdiente Abenteurer. Die Halle übersteht Zeitalterwechsel und Stunde null.', ['SW-338', 'SW-347', 'SW-348', 'SW-349', 'SW-350', 'SW-351', 'SW-353', 'SW-358'], '/ehrenhalle/'],
        ['client', 'Aufgeräumter Chat', 'Filterleiste im Tab „Allgemein“ (Gespräche, Gruppe & Gilde, Welt & System), Ziehgriff für die Größe, Chat-Knopf zum Einklappen. Beim Einloggen keine Technikmeldungen mehr. Kam als Update von selbst.', ['SW-453', 'SW-455', 'SW-456', 'SW-511'], ''],
        ['website', 'Baumeister', 'Neues geht zuerst an einen kleinen Kreis: Anmeldung im Kasten „Baumeister“ auf der Startseite, Hinweis beim Einloggen, Baumeister stehen in der Ehrenhalle. Erste Neuerung zum Mittesten: „Fragt Cain“ (/cain).', ['SW-592', 'SW-595', 'SW-598', 'SW-599'], '/'],
    ]],
    ['2026-12-04', 'Lebensglut – das Leben hinter den Abenteuern', 'lebensglut-das-leben-hinter-den-abenteuern', [
        ['bots', 'Bots würfeln mit', 'Seit dem 3. Dezember würfeln Bots in der Gruppe um die Beute: Bedarf auf das, was sie brauchen, Gier auf den Rest, Rezepte nach ihrem Beruf. Voraussetzung ist Gruppenplündern oder Plündern nach Bedarf.', ['SW-240'], ''],
    ]],
    ['2026-12-03', 'Silberwacht im neuen Gewand', 'silberwacht-im-neuen-gewand-eine-festung-drei-zeitalter', [
        ['website', 'Neues Gewand in drei Zeitaltern', 'Die Website sieht aus wie eine Festung, die mit der Welt altert: intakt in Classic, von Fel zerfressen in The Burning Crusade, vereist in Wrath of the Lich King. Rahmen, Farben, Knöpfe und Hintergründe wechseln von selbst.', [], ''],
        ['website', 'Anmelden am Tor', 'Anmelden und Registrieren geschehen direkt im Tor auf der Startseite; die Anmelde-Links aller Seiten führen dorthin. Am Handy füllt der Anmeldestein hochkant den ganzen Bildschirm.', ['SW-271', 'SW-307', 'SW-285', 'SW-311'], '/'],
        ['website', 'Deine Startseite', 'Angemeldet zeigt die Startseite den eigenen Helden, die Welt in Zahlen, den Marktbericht und was seit dem letzten Besuch passiert ist; Postfach, Auktionen und Tickets als Marken.', [], '/'],
        ['website', 'Einheitlicher Look', 'Börse, Wissensdatenbank, Wochenaufgaben, Taverne, Steckbriefe, Abzeichen und alle übrigen Seiten tragen dieselben Rahmen, Köpfe und Knöpfe.', [], ''],
        ['website', 'Karte im Spiel-Look', 'Die Live-Karte zeigt Symbole des Zeitalters, Instanzeingänge, Mondportale und markierte Orte und füllt den Platz.', ['SW-330'], '/karte/'],
        ['website', 'Realm-Firsts zum Aufklappen', 'Im Zeitstrahl zeigt jede Realm-First-Karte aufgeklappt, was verlangt war und wer es geschafft hat.', ['SW-308'], '/zeitstrahl/'],
        ['website', 'Besser am Handy', 'Knöpfe und Links sind groß genug zum Tippen, Eingabefelder zoomen nicht mehr ungefragt, das Menü funktioniert auch im Querformat.', ['SW-315'], ''],
        ['spiel', 'Mehr auf Deutsch', 'Die Wachen im Höllenfeuerbollwerk rufen auf Deutsch, die Meldungen an verschlossenen Dungeons nennen die nötige Quest auf Deutsch.', ['SW-313'], ''],
        ['spiel', 'Kapiteltexte berichtigt', 'Der Schwarze Morast gehört zum Kapitel um Arkatraz, die Feste Drak\'Tharon zum ersten Kapitel in Nordend.', ['SW-284'], ''],
        ['bots', 'Bots kaufen ihre Vorräte selbst', 'Tränke und Munition bekommen Bots nicht mehr geschenkt, sie kaufen sie beim Händler oder im Auktionshaus.', [], ''],
        ['website', 'Schiffe live auf der Karte', 'Schiffe, Zeppeline und Schildkröten fahren in Echtzeit über die Live-Karte, samt Reisenden an Bord; Seewege und Reiserouten der Bots sind eingezeichnet.', ['SW-20', 'SW-11'], '/karte/'],
        ['bots', 'Bots schlagen nach, statt zu raten', 'Fragt man einen Bot nach Orten, Personen oder Quests, schlägt er in seinem Weltwissen zum aktuellen Kapitel nach.', ['SW-8'], ''],
        ['spiel', 'NPC-Gespräche auf Deutsch', 'Rund 500 Gesprächstexte von NPCs, die es nur auf Englisch gab, sind übersetzt.', ['SW-23'], ''],
        ['spiel', 'Wache an der Handwerkerterrasse', 'In Darnassus geht eine Schildwache am Ufer der Handwerkerterrasse Streife.', ['SW-15'], ''],
    ]],
    ['2026-11-25', 'Neue Welt, Prolog und Bots auf Reisen', 'neue-welt-prolog-und-bots-auf-reisen-was-seit-dem-19-november-neu-ist', [
        ['spiel', 'Kapitel der Geschichte', 'Jede Phase ist ein Kapitel; Login, Volks-Intro und .kapitel zeigen, welches läuft. Mit jedem Kapitel steigt die Höchststufe, Arena, Schlachtfelder und Turnier folgen ihr, der Almanach kündigt spätere Inhalte an.', [], ''],
        ['handel', 'Nichts über der Phase', 'Auktionshaus und Handelskontor führen nur Waren, die zur freigeschalteten Stufe passen, Bots stellen nichts Höheres ein. Das Portal zu den Verwüsteten Landen bleibt bis zum passenden Zeitalter zu.', [], '/boerse/'],
        ['website', 'Weltkarte je Zeitalter', 'Die Weltkarte im Spiel und auf der Website zeigt, was im aktuellen Zeitalter erreichbar ist; beim Heranzoomen scharfe Gebietskarten, auch am Handy.', [], '/karte/'],
        ['spiel', 'Kein Geschenk mehr je Spielstunde', 'Die stündliche Spielzeit-Belohnung ist abgeschaltet, für Spieler wie für Bots. Sie hatte auch Gegenstände aus späteren Erweiterungen verteilt.', [], ''],
        ['bots', 'Bots fangen klein an', 'Neue Bots beginnen auf Stufe 1 und leveln selbst. Sie kaufen ihr Essen, machen abends Feierabend im Gasthaus und betteln, wenn das Gold knapp wird.', [], ''],
        ['bots', 'Bots reisen wie echte Abenteurer', 'Statt zu teleportieren nehmen Bots Schiffe, Zeppeline, Aufzüge, Flugmeister und das Mondportal, geplant mit einem eigenen Navi. Am Kai warten sie auf das nächste Schiff.', ['SW-13'], ''],
        ['bots', 'Bots wissen, welches Kapitel läuft', 'Bots erzählen nur noch von Orten und Gegnern, die es im aktuellen Kapitel schon gibt.', [], ''],
        ['spiel', 'Volle Questziele kommen schneller zurück', 'Warten mehrere Abenteurer auf denselben Questgegner, erscheint er schneller wieder. Bots meiden überlaufene Quests und lassen echten Spielern freie Questgegner.', [], ''],
        ['handel', 'Handwerker unterbieten sich', 'Bot-Handwerker senken ihre Preise im Wettbewerb bis knapp über die Herstellkosten; Barren und andere Handwerkswaren werden günstiger.', [], '/boerse/'],
        ['website', 'Beziehungsnetz aufgeräumt', 'Filter und Infokasten; jeder Bot hat höchstens zwei Rivalen, Freundschaften gehen vor.', [], '/beziehungen/'],
        ['client', 'Fehler melden und Ideen einreichen', 'Knöpfe „Fehler melden“ und „Idee einreichen“ im Hilfe-Fenster (oder /bug und /idee), mit Screenshot vom Moment. „Meine Meldungen“ zeigt den Stand jeder Meldung und nimmt weitere Bilder an.', [], '/meine-meldungen/'],
        ['website', 'Begrüßung für Angemeldete', 'Die Startseite zeigt den eigenen Helden und was seit dem letzten Besuch passiert ist, in der Welt und am Markt.', [], '/'],
        ['website', 'Meine Statistik', 'Spielzeit je Tag und Charakter, Tempo, Meilensteine und alle Spielzähler, im Vergleich mit Bots und anderen Spielern.', [], '/meine-statistik/'],
        ['website', 'Post und Auktionen auf der Website', 'Briefe der eigenen Charaktere lesen und laufende Auktionen, Gebote und Verkäufe sehen, nur lesend.', [], '/postfach/'],
        ['website', 'Preisempfehlung in der Börse', 'Jede Warenseite nennt den Preis, zu dem sich die Ware im jeweiligen Auktionshaus gut verkauft; die Diagramme markieren Kapitelwechsel.', [], '/boerse/'],
        ['website', 'Porträts aus dem 3D-Betrachter', 'Der 3D-Betrachter zeigt Gesichter, leuchtende Augen und Umhänge richtig; die Porträts in den Steckbriefen entstehen nach dem 3D-Brustbild.', [], '/steckbriefe/'],
        ['website', 'Der Azeroth-Build wird bunter', 'Neben Kämpfen berichtet das Goblin-Blatt auch über Handel, Geldbeutel, Gilden und neue Bekanntschaften.', [], '/build/'],
        ['website', 'Wartungsseite statt Fehlermeldung', 'Ist die Spielwelt kurz offline, zeigt die Website, warum und wann es weitergeht, mit Tipps zum aktuellen Kapitel.', [], ''],
        ['website', 'Bildarchiv und Bilder einsenden', 'Über 700 Bilder aus Azeroth zum Stöbern und Filtern; eigene Screenshots und Fan-Kunst einsenden, jedes aufgenommene Bild bringt Ruhm.', [], '/bildarchiv/'],
        ['website', 'Wochenaufgaben: Ruhm selbst abholen', 'Geschaffte Aufgaben mit einem Klick abholen; zwei Aufgaben auf der Website und neue Aufträge wie Bild einsenden, Tipp abgeben, Brief an einen Bot, Umfrage oder Arenakampf.', [], '/wochenaufgaben/'],
        ['website', 'Wissensdatenbank: Völker, Klassen, Questtexte', 'Artikel zu allen zehn Völkern und allen Klassen; Questtexte stehen mit dem Namen des eigenen Charakters statt „<Name>“.', [], '/wissen/'],
        ['client', 'Das Radio spielt wieder', 'Das Ingame-Radio braucht keine Proxy-Einstellung des Systems mehr und weicht bei Tonproblemen auf eine einfachere Ausgabe aus.', [], ''],
        ['client', 'Akku-Anzeige und Energiesparen', 'Auf dem Laptop zeigt der Client unter der Uhr den Akkustand; im Akkubetrieb senkt er Bildrate und Grafik und pausiert Downloads.', [], ''],
        ['spiel', 'Unterstadt besser bewacht', 'Vier Streifen der Scheusale ziehen durch den Kanalring und den Westgang.', ['SW-12'], ''],
    ]],
    ['2026-11-15', 'Die große Marktreform', 'die-grosse-marktreform', [
        ['handel', 'Die große Marktreform', 'Der Händler-Bot richtet sich nach dem Markt statt nach festen Aufschlägen (im Schnitt etwa das Zehnfache des Händlerpreises). Hunderte Bots stellen ihre Beute zum Marktwert ein, unterbieten knapp, werden bei Ladenhütern billiger und gehen sonst gleich zum Händler.', [], '/boerse/'],
        ['handel', 'Bieten mit Schmerzgrenze', 'Bots bieten mit, legen nach, wenn sie überboten werden, und steigen aus, sobald eine Ware zu teuer wird. Gegen echte Spieler bieten sie nie.', [], ''],
        ['handel', 'Die Wölfe der Beutebucht', 'Wenige Händler-Bots beobachten die Kurse, kaufen Schnäppchen und verkaufen mit Gewinn, je für ein Handelshaus (Rothschild für die Horde, Preismauerer für die Allianz). Der Wochengewinn bringt Punkte im Fraktionskrieg.', [], ''],
        ['handel', 'Nur Classic-Waren im Auktionshaus', 'Waren aus späteren Erweiterungen kommen erst mit der jeweiligen Erweiterung ins Auktionshaus.', [], '/boerse/angebote/'],
        ['website', 'Börse von Azeroth', 'Jede Ware hat ihre eigene Kursseite mit Verlauf (24 Std., 7 und 30 Tage), günstigsten Angeboten, Verkäufern und Händlerpreis; dazu Indizes je Warengruppe, Gewinner und Verlierer.', [], '/boerse/'],
        ['bots', 'Arena und Wochenturnier', 'Bots kämpfen ab Stufe 60 in der Arena und auf den Schlachtfeldern. Jedes Wochenende ein 3v3-Turnier; Anmeldung mit .turnier anmelden <Teamname>.', [], '/arena/'],
        ['bots', 'Leben in den Hauptstädten', 'Rund 130 Bürger je Hauptstadt mit eigenem Tagesablauf; besuchende Bots stellen Waren her und handeln über das Handelsfenster.', [], ''],
        ['bots', 'Ein Bot als fester Begleiter', 'Ein Bot auf der Freundesliste bleibt höchstens fünf Stufen entfernt und ist online, wenn man selbst es ist. Bis zu vier je Account, Übersicht mit .buddy.', [], ''],
        ['spiel', 'Belagerungen mit Bots – auf Deutsch', 'Bis zu 75 Bots je Seite ziehen in jede Stadtbelagerung. Ansagen und Addon sind auf Deutsch, die Website zeigt die Lage live.', [], '/stadtwache/'],
        ['client', 'Kein Ruckeln mehr im Kampf', 'Ein Fehler im Belagerungs-Addon ließ das Spiel bei jedem Treffer kurz hängen. Behoben, kam als Update von selbst.', [], ''],
        ['website', 'Zwei Zeitungen: Build und Kurier', 'Montags bis samstags um 6 Uhr „Der Azeroth-Build“, sonntags der Azeroth-Kurier als Wochenausgabe.', [], '/zeitung/'],
        ['bots', 'Erzfeinde lernen dazu', 'Erzfeinde passen sich an, wie man sie bekämpft, bekommen Beinamen und gehen gezielt auf Heiler und Angeschlagene los.', [], '/kopfgeld/'],
        ['client', 'Quest- & Item-Hilfe', 'Die Wissensdatenbank im Spielmenü erklärt alle Funktionen; neu die Quest- & Item-Hilfe mit Fundorten, Beute und Tipps im Questlog oder mit /qh.', [], '/wissen/'],
        ['spiel', 'Quest-Sackgassen beseitigt', 'Die Todespirscher-Reihe führt zur richtigen Fortsetzung; Quests, die niemand abnehmen konnte, sind entfernt.', [], ''],
        ['website', 'Azeroth-Kurier: Redaktion und Rubriken', 'Sechs Redakteure mit eigener Stimme, Ratgeber (Jagdgründe, Fundorte von Erzen und Kräutern), Leserbriefe und Kleinanzeigen aus echten Auktionen; Spieler mit besonderen Erlebnissen kommen mit Namen in die Zeitung.', [], '/zeitung/'],
        ['handel', 'Faire Preise bei den Bot-Händlern', 'Bots verkaufen im Auktionshaus nicht mehr unter dem Händlerpreis.', [], '/boerse/angebote/'],
        ['website', 'Live-Karte: alle Kontinente, richtige Zahl', 'Die Ansicht „Welt“ zeigt alle Kontinente nebeneinander, Reisen per Schiff, Zeppelin oder Portal ziehen einen Bogen übers Meer; die Karte zählt genau die Abenteurer, die unterwegs sind.', [], '/karte/'],
        ['client', 'Weltkarte zum Zoomen', 'Mausrad zoomt, gedrückte Maustaste verschiebt; Spielerpfeil, Gruppe und Questziele wandern mit (Hilfe mit /karte). Erzfeind-Schädel sind kleiner und verdecken keine Questziele mehr.', [], ''],
        ['client', 'Schärfere Oberfläche', 'Rahmen, Knöpfe, Symbole und Weltkarte in doppelter Auflösung; der Client lädt sie von selbst nach.', [], ''],
    ]],
    ['2026-11-07', 'Die neue Website ist da', 'die-neue-website-ist-da', [
        ['client', 'Server-Nachrichten auf dem Charakterbildschirm', 'Die Nachrichten des Servers erscheinen direkt auf dem Charakterbildschirm.', [], ''],
        ['client', 'Schlanker Client', 'Der Client für Windows, Mac und Linux ist rund 1 GB groß und lädt die übrigen Spieldaten beim Spielen nach.', [], '/client/'],
        ['client', 'Updates kommen von selbst', 'Oberflächen-Updates gelten sofort, alles andere beim nächsten Start; den Ladestand zeigt der Spielmenü-Knopf.', [], ''],
        ['client', 'Intro und Login-Bildschirm je Phase', 'Jede freigeschaltete Erweiterung bringt ihr eigenes Intro und einen eigenen Login-Bildschirm.', [], ''],
        ['website', 'Von unterwegs erreichbar', 'Website und Spielwelt sind auch außerhalb des Heimnetzes erreichbar, verschlüsselt und samt Sprachchat.', [], '/spielen/'],
        ['website', 'Website und Realm heißen Silberwacht', 'Website und Spielwelt tragen denselben Namen; die Seite der KI-Begleiter öffnet man mit dem Website-Konto.', [], '/'],
        ['website', 'Shop und Ruhmespunkte', 'Shop mit neuen Bildern nach Kategorien; die Shop-Währung heißt Ruhmespunkte, verdient mit Spielzeit, Stufen, Erfolgen, Bossen, Belagerungen und Freunde werben.', [], '/ruhm/'],
        ['website', 'Stadtwache mit Belagerungsalarm', 'Wird eine Hauptstadt angegriffen, schlägt die Website auf jeder Seite und auf der Weltkarte Alarm.', [], '/stadtwache/'],
        ['website', 'Fest-Themes', 'Die Website schmückt sich von selbst zum Fest im Spiel.', [], ''],
        ['website', 'Azeroth-Kurier', 'Die Zeitung von Silberwacht mit Bildern, Erzfeinden, Belagerungen und besiegten Bossen.', [], '/zeitung/'],
        ['website', 'Spielerbereich überarbeitet', 'Konto und Charaktere übersichtlicher, alle Texte auf Deutsch.', [], '/meine-charaktere/'],
    ]],
];

// ---------------------------------------------------------------- Seite
/** Ticket-Doku (content/tickets/SW-n.md, Export vom Arbeitsbrett): einfache Darstellung, nichts wird als HTML durchgelassen. */
function sw_cl_ticket_datei(string $nr): string {
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $nr) && is_file("/opt/sw-content/tickets/$nr.md") ? "/opt/sw-content/tickets/$nr.md" : '';
}
function sw_cl_ticket_seite(string $nr, string $zurueck): string {
    $h = '<div class="sw-pf swcl"><p><a href="' . esc_url($zurueck) . '">← Zurück zum Changelog</a></p>';
    $liste = false;
    foreach (explode("\n", (string) file_get_contents(sw_cl_ticket_datei($nr))) as $z) {
        $e = esc_html($z);
        $e = preg_replace_callback('/\[([A-Za-z0-9][A-Za-z0-9_-]*)\]\([A-Za-z0-9_-]+\.md\)/', fn($m) => '<a href="' . esc_url(add_query_arg('ticket', $m[1], $zurueck)) . '">' . $m[1] . '</a>', $e);
        $punkt = strncmp($z, '- ', 2) === 0;
        if ($liste && !$punkt) { $h .= '</ul>'; $liste = false; }
        if ($punkt) { if (!$liste) { $h .= '<ul>'; $liste = true; } $h .= '<li>' . substr($e, 2) . '</li>'; }
        elseif (strncmp($z, '## ', 3) === 0) $h .= '<h3>' . substr($e, 3) . '</h3>';
        elseif (strncmp($z, '# ', 2) === 0) $h .= '<h2>' . substr($e, 2) . '</h2>';
        elseif (trim($z) !== '') $h .= '<p>' . $e . '</p>';
    }
    return $h . ($liste ? '</ul>' : '') . '</div>';
}

add_shortcode('sw_changelog', function () {
    $tk = isset($_GET['ticket']) ? sanitize_text_field((string) $_GET['ticket']) : '';
    if ($tk !== '' && sw_cl_ticket_datei($tk) !== '') return sw_cl_ticket_seite($tk, get_permalink());
    $bereich = isset($_GET['bereich']) ? sanitize_key((string) $_GET['bereich']) : '';
    if (!isset(SW_CL_BEREICHE[$bereich])) $bereich = '';
    $url = get_permalink();

    $h = sw_cl_stil() . '<div class="sw-pf swcl">'
        . '<p class="sw-pf-lead">Alle Änderungen an der Software von Silberwacht – Spiel, Bots, Handel, Website und Client – nach Datum. '
        . 'Was die Welt erlebt, steht in den <a href="' . esc_url(home_url('/neuigkeiten/')) . '">Neuigkeiten</a>, was gerade in Arbeit ist, in der '
        . '<a href="' . esc_url(home_url('/werkstatt/')) . '">Werkstatt</a>.</p>';

    $h .= '<nav class="swcl-filter" aria-label="Nach Bereich filtern"><a href="' . esc_url($url) . '"' . ($bereich === '' ? ' aria-current="true"' : '') . '>Alle</a>';
    foreach (SW_CL_BEREICHE as $k => $name) {
        $h .= '<a href="' . esc_url(add_query_arg('bereich', $k, $url)) . '"' . ($bereich === $k ? ' aria-current="true"' : '') . '>' . esc_html($name) . '</a>';
    }
    $h .= '</nav>';

    $n = 0;
    foreach (SW_CL_AUSGABEN as [$datum, $titel, $slug, $eintraege]) {
        if ($bereich !== '') $eintraege = array_values(array_filter($eintraege, fn($e) => $e[0] === $bereich));
        if (!$eintraege) continue;
        $ts = (int) strtotime($datum . ' 12:00');
        $beitrag = $slug !== '' ? get_page_by_path($slug, OBJECT, 'post') : null;
        $h .= '<section class="swcl-ausgabe" id="d-' . esc_attr($datum) . '">'
            . '<h2><time datetime="' . esc_attr($datum) . '">' . esc_html(wp_date('j. F Y', $ts)) . '</time> <span>' . esc_html($titel) . '</span></h2>';
        if ($beitrag && $beitrag->post_status === 'publish') {
            $h .= '<p class="swcl-quelle">Aus der Neuigkeit <a href="' . esc_url(get_permalink($beitrag)) . '">„' . esc_html(get_the_title($beitrag)) . '“</a></p>';
        }
        $h .= '<ul class="swcl-liste">';
        foreach ($eintraege as [$b, $t, $text, $tickets, $link]) {
            $n++;
            $titel_html = esc_html($t);
            if ($link !== '') $titel_html = '<a href="' . esc_url(home_url($link)) . '">' . $titel_html . '</a>';
            $tk = '';
            foreach ($tickets as $nr) {
                $tk .= sw_cl_ticket_datei($nr) !== ''
                    ? '<a class="swcl-ticket" href="' . esc_url(add_query_arg('ticket', $nr, $url)) . '">' . esc_html($nr) . '</a>'
                    : '<span class="swcl-ticket">' . esc_html($nr) . '</span>';
            }
            $h .= '<li><span class="swcl-bereich is-' . esc_attr($b) . '">' . esc_html(SW_CL_BEREICHE[$b] ?? $b) . '</span>'
                . '<div><strong>' . $titel_html . '</strong><p>' . esc_html($text) . '</p>' . ($tk !== '' ? '<p class="swcl-tickets">' . $tk . '</p>' : '') . '</div></li>';
        }
        $h .= '</ul></section>';
    }
    if (!$n) $h .= function_exists('sw_leer') ? sw_leer('changelog') : '<p class="sw-muted">In diesem Bereich gibt es noch keine Einträge.</p>';
    $h .= '<p class="sw-muted swcl-fuss">Die Tickets sind als Dokumentation abgelegt (Arbeitsbrett seit dem 23. November 2026). Fehler und Ideen meldest du im Spiel mit /bug und /idee.</p>';
    return $h . '</div>';
});

function sw_cl_stil(): string {
    return '<style>
.swcl-filter{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 22px}
.swcl-filter a{padding:6px 14px;border-radius:999px;border:1px solid var(--sw-rand,rgba(255,255,255,.18));text-decoration:none;font-size:.9rem;min-height:32px;display:inline-flex;align-items:center}
.swcl-filter a[aria-current]{background:var(--sw-accent,#c9a227);color:#1a1408;border-color:var(--sw-accent,#c9a227);font-weight:600}
.swcl-ausgabe{margin:0 0 30px;scroll-margin-top:90px}
.swcl-ausgabe h2{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 12px;margin:0 0 4px}
.swcl-ausgabe h2 span{font-size:.75em;font-weight:400;color:var(--sw-muted,#b9ad94)}
.swcl-quelle{margin:0 0 12px;font-size:.9rem;color:var(--sw-muted,#b9ad94)}
.swcl-liste{list-style:none;margin:0;padding:0;border-left:2px solid var(--sw-rand,rgba(255,255,255,.15))}
.swcl-liste li{display:grid;grid-template-columns:86px minmax(0,1fr);gap:12px;padding:10px 0 10px 14px;border-bottom:1px solid var(--sw-rand,rgba(255,255,255,.08))}
.swcl-liste li:last-child{border-bottom:0}
.swcl-liste p{margin:2px 0 0}
.swcl-bereich{align-self:start;text-align:center;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;padding:3px 6px;border-radius:4px;border:1px solid currentColor;margin-top:2px}
.swcl-bereich.is-spiel{color:#e0b84c}.swcl-bereich.is-bots{color:#8fc27a}.swcl-bereich.is-handel{color:#d9965b}
.swcl-bereich.is-website{color:#7fb0e0}.swcl-bereich.is-client{color:#c494e0}
.swcl-tickets{display:flex;flex-wrap:wrap;gap:4px}
.swcl-ticket{font:600 .72rem/1.6 ui-monospace,Menlo,monospace;padding:0 6px;border-radius:4px;background:rgba(255,255,255,.07);text-decoration:none}
.swcl-fuss{margin-top:24px}
.swcl-liste li>div{min-width:0;overflow-wrap:anywhere}
@media (max-width:600px){.swcl-liste li{grid-template-columns:minmax(0,1fr);gap:4px;padding-left:10px}.swcl-bereich{justify-self:start}}
</style>';
}

// ---------------------------------------------------------------- Neuigkeiten kürzen (einmalig, nur bei „an“)
// Daten: changelog-kuerzen.json neben dieser Datei, Slug => {md5 (des bekannten Inhalts, rtrim), inhalt (gekürzte Fassung)}.
// Erzeugt aus den Live-Fassungen vom 13.12.2026 (SW-803). Ersetzt wird nur, wenn der Beitrag noch genau so aussieht.
const SW_CL_KUERZEN_OPTION = 'sw_cl_gekuerzt';

/** @return array<string,string> Slug => Ergebnis (gekürzt | schon gekürzt | fehlt | geändert – bleibt | Fehler …) */
function sw_cl_kuerzen(bool $trocken = false): array {
    $daten = json_decode((string) @file_get_contents(__DIR__ . '/changelog-kuerzen.json'), true);
    if (!is_array($daten)) return ['*' => 'Fehler: changelog-kuerzen.json fehlt oder ist kaputt'];
    $erledigt = (array) get_option(SW_CL_KUERZEN_OPTION, []);
    $out = [];
    foreach ($daten as $slug => $d) {
        $post = get_page_by_path((string) $slug, OBJECT, 'post');
        if (!$post) { $out[$slug] = 'fehlt'; continue; }
        $jetzt = rtrim((string) $post->post_content);
        if ($jetzt === rtrim((string) $d['inhalt'])) { $out[$slug] = 'schon gekürzt'; $erledigt[$slug] = $erledigt[$slug] ?? time(); continue; }
        if (md5($jetzt) !== (string) $d['md5']) { $out[$slug] = 'von Hand geändert – bleibt'; continue; }
        if ($trocken) { $out[$slug] = 'würde gekürzt'; continue; }
        $r = wp_update_post(['ID' => $post->ID, 'post_content' => wp_slash((string) $d['inhalt'])], true);
        if (is_wp_error($r)) { $out[$slug] = 'Fehler: ' . $r->get_error_message(); continue; }
        $erledigt[$slug] = time();
        $out[$slug] = 'gekürzt';
    }
    if (!$trocken) update_option(SW_CL_KUERZEN_OPTION, $erledigt, false);
    return $out;
}

// Automatisch erst, wenn die Funktion für alle an ist (sonst zeigten Gäste Links auf eine Seite, die sie nicht sehen).
// Läuft einmal; danach nur wieder, wenn neue Slugs in der Datei stehen.
add_action('init', function () {
    if (!function_exists('sw_sw_state') || sw_sw_state('changelog') !== 'an') return;
    $daten = json_decode((string) @file_get_contents(__DIR__ . '/changelog-kuerzen.json'), true);
    if (!is_array($daten)) return;
    $offen = array_diff(array_keys($daten), array_keys((array) get_option(SW_CL_KUERZEN_OPTION, [])));
    if (!$offen || get_transient('sw_cl_kuerzen_sperre')) return;
    set_transient('sw_cl_kuerzen_sperre', 1, 10 * MINUTE_IN_SECONDS);
    foreach (sw_cl_kuerzen() as $slug => $r) error_log("[SW Changelog] Neuigkeit $slug: $r");
}, 30);

if (defined('WP_CLI') && WP_CLI) {
    /** wp sw-changelog kuerzen [--trocken] – Software-Teile der Neuigkeiten durch Verweis auf /changelog/ ersetzen (SW-803). */
    WP_CLI::add_command('sw-changelog kuerzen', function ($args, $assoc) {
        foreach (sw_cl_kuerzen(isset($assoc['trocken'])) as $slug => $r) WP_CLI::log(str_pad($r, 28) . $slug);
    });
}
