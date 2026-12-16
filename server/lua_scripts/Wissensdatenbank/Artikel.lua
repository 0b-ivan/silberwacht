-- Inhalte der Wissensdatenbank (Hilfe-Fenster, Fragezeichen im Mikromenü).
-- Der Server schickt sie an das Client-Addon "Wissensdatenbank"; Wissensdatenbank.lua
-- liest diese Datei bei jeder Anfrage neu ein – Änderungen gelten ohne Neustart,
-- im Spiel genügt ein Klick auf "Oft gefragt".
--
-- Neuen Artikel anlegen: einen Block in "artikel" kopieren und anpassen.
--   kat / unter  = Nummer der Kategorie bzw. Unterkategorie aus "kategorien"
--   oft = true   = Startauswahl für "Oft gefragt" – welche Artikel dort wirklich stehen,
--                  ergibt sich aus Aufrufen und Suchen (Website + Spiel)
--   "Kürzlich aktualisiert" setzt die Website selbst, sobald sich ein Text ändert
--   (neu = true ist nur noch die Startauswahl für den allerersten Lauf)
--   stichworte   = zusätzliche Suchbegriffe
-- Im Text: "# Überschrift", "- Aufzählung", `Befehl` (wird blau hervorgehoben).
-- Platzhalter folgen der Höchststufe des Servers (Spiel und Website gleich), damit Texte in jeder Phase stimmen:
--   {stufe} = Höchststufe, {erweiterung} = aktuelle Erweiterung, {erlaubt} = alle freigeschalteten,
--   {gesperrt} = noch gesperrte, {welten} = bespielbare Kontinente. Bleibt ein Platzhalter leer
--   (z. B. {gesperrt}, wenn alles frei ist), fällt die ganze Zeile weg. Nie "Stufe 60" oder "Classic-Phase" fest schreiben.

WDB_DATA = {
	motd = "Willkommen auf Silberwacht – Hilfe, Befehle und Server-Infos findest du hier.",

	kategorien = {
		{ name = "Erste Schritte",     unter = { "Server", "Hilfe & Probleme" } },
		{ name = "Bots & Begleiter",   unter = { "Playerbots", "KI-Gespräche" } },
		{ name = "Komfort",            unter = { "Befehle", "Automatisch" } },
		{ name = "Fortschritt",        unter = { "Charakter", "Inhalte & PvP", "Völker", "Klassen" } },
		{ name = "Welt & Ereignisse",  unter = { "Gefahren & Kopfgeld", "Sammeln & Entdecken" } },
		{ name = "Silberwacht-Client", unter = { "Oberfläche", "Laden & Updates", "Addons" } },
		{ name = "Website",            unter = { "Konto & Ruhm", "Lesen & Mitmachen" } },
	},

	artikel = {
		{
			titel = "Willkommen auf Silberwacht",
			kat = 1, unter = 1, oft = true,
			stichworte = "server info raten übersicht azerothcore",
			text = [[
# Was ist das für ein Server?
Silberwacht ist ein privater Server für World of Warcraft 3.3.5a auf Basis von AzerothCore. Er erzählt die Geschichte ab Classic noch einmal und schaltet die Erweiterungen nach und nach frei – gerade läuft {erweiterung}. Die Welt wird von Playerbots belebt – computergesteuerten Spielern, die questen, handeln und mit dir in Gruppen gehen.

# Raten
- Erfahrung (Kills und Quests): 1x
- Ruf, Ehre, Gold-Beute: 1x
- Ausgeruht-Bonus: normal

# Besonderheiten
- Fortschritts-System: Die Welt beginnt in Classic, die Erweiterungen werden nach und nach freigeschaltet. Aktuell: {erweiterung}, Höchststufe {stufe}.
- KI-Begleiter, mit denen du dich auf Deutsch unterhalten kannst.
- Sprachchat in Gruppe, Schlachtzug und Schlachtfeld.
- Lebendiges Auktionshaus: Die Bots handeln dort selbst – sie stellen ihre Beute ein, bieten mit und kaufen.

Alle Artikel findest du über "Oft gefragt" oder die Suche oben.
]],
		},
		{
			titel = "Neu auf Silberwacht – was hat sich getan?",
			kat = 1, unter = 1, oft = true, neu = true,
			stichworte = "neu neuigkeiten änderungen update übersicht was ist neu",
			text = [[
Hier findest du alles, was in den letzten Wochen dazugekommen ist. Zu jedem Punkt gibt es einen eigenen Artikel – einfach den Namen oben in die Suche eingeben. Die ganze Liste mit Datum steht auf der Website unter /werkstatt/.

# Neu im Dezember
- Silberwacht 2.0: Die Live-Karte auf der Website zeigt Bots sekundengenau, Schlachtfelder und Arenen mit Spielstand und Werten, und die Website ist schneller
{seelenfaden}- Gerüchte tauschen die Bots jetzt beim Gastwirt und an den Brettern der Hauptstädte
{lebensglut}- Lebensglut: Kämpfe und Wege zehren an deiner Glut, Essen, Trinken und Schlaf im Gasthaus füllen sie – `.glut` zeigt deinen Stand (siehe "Lebensglut: Essen, Schlaf und Glut")
{seelenfaden}- Seelenfaden: Jeder Bot hat Wesen, Stimmung, Erinnerungen und Lebensziele und entscheidet selbst, was er tut (siehe "Die lebendige Welt: was die Bots tun")
{lebensglut}- Taschendiebe: Nimm den Dieb ins Ziel und tippe `.stellen` (siehe "Taschendiebe und die Stadtwache")
{belagerung}- Belagerung durchs Portal: Ab Stufe 20 ziehst du durch das Heerportal deiner Hauptstadt mit (siehe "Stadtbelagerungen")
- Waage der Chronik: Bei Deckard Cain entscheidest du mit, wann das nächste Kapitel beginnt (siehe "Die Waage der Chronik")
- Leben im Gasthaus: Krug, Würfelspiel, Zimmer für die Nacht und das eine oder andere Duell vor der Tür
- Bots halten Wort und verabreden sich mit dir zu einer Uhrzeit
- Deckard Cain grüßt dich beim Einloggen und schreibt dir, wenn du länger fort warst
- Aufgeräumter Chat mit Filterleiste, Ziehgriff und Chat-Knopf (siehe "Chatfenster einstellen")
- Baumeister: Neues vorab testen, zum Beispiel "Fragt Cain" (siehe "Baumeister: Neues vorab testen")
- Auf der Website: Ehrenhalle (/ehrenhalle/)
{lebensglut}- Auf der Website: Lebensglut-Seite (/lebensglut/)
{seelenfaden}- Im Steckbrief: Gemüt und Tagebuch

# Seit dem Neubeginn im Prolog
- Neubeginn am 21. November im Prolog: Die Höchststufe steigt Kapitel für Kapitel (jetzt {stufe}) – `.kapitel` zeigt, was gerade läuft (siehe "Welche Inhalte sind freigeschaltet?")
- Bots reisen wie echte Abenteurer: Schiffe, Zeppeline, Aufzüge, Flugmeister und Mondportal statt Teleport (siehe "Die lebendige Welt: was die Bots tun")
- "Fehler melden" und "Idee einreichen" unten im Hilfe-Fenster, den Stand siehst du unter /meine-meldungen/ (siehe "Einen GM kontaktieren / Probleme melden")
- Volle Questziele kommen schneller zurück, Bots lassen dir freie Questgegner
- Bots reden nur über das, was es im aktuellen Kapitel schon gibt
- Nichts geschenkt: Neue Bots beginnen auf Stufe 1, die Spielzeit-Belohnung ist abgeschaltet
- Auktionshaus und Handelskontor führen nur Waren der freigeschalteten Stufe

# In der Welt
- Bots kaufen ihr Essen, machen Feierabend im Gasthaus und unterbieten sich als Handwerker
- Mehr Wachen: Scheusal-Streifen in Unterstadt
- Erzfeinde (Nemesis) und Kopfgeld-Aufträge mit Totenkopf auf der Karte
{belagerung}- Stadtbelagerungen mit Bots auf beiden Seiten
- Arena für Bots auf Höchststufe und das Wochenturnier
- Lebendige Hauptstädte: Bürger mit Tagesablauf, Stadt-Bots, die mit dir handeln
- Ein Bot als fester Begleiter über die Freundesliste

# Im Client
- Akku-Anzeige und Energiesparen auf dem Laptop (siehe "Akku und Energiesparen")
- Weltkarte je Zeitalter, mit Mausrad-Zoom
- Das Ingame-Radio spielt wieder
- Almanach: Quests und Gegenstände nachschlagen (siehe "Almanach: wo finde ich was?")
- Ladestand der Spieldaten im Spielmenü, Updates kommen von selbst

# Auf der Website
- Post & Auktionen (/postfach/): Briefe und Auktionen deiner Charaktere
- Meine Statistik (/meine-statistik/): Spielzeit, Meilensteine, alle Spielzähler
- Begrüßung mit "Seit deinem letzten Besuch" auf der Startseite
- Börse mit Preisempfehlung für Verkäufer, Beziehungsnetz mit Filtern, Porträts aus dem 3D-Betrachter
- Bildarchiv und Bilder einsenden
- Azeroth-Build (werktags) und Azeroth-Kurier (sonntags)
- Wochenaufgaben, Rätsel, Tippspiel, Brief an einen Bot, Taverne]],
		},
		{
			titel = "Welche Inhalte sind freigeschaltet? (Fortschritts-Phasen)",
			kat = 4, unter = 2, oft = true,
			stichworte = "progression phase vanilla classic stufe level cap burning crusade wotlk",
			text = [[
# Fortschritts-System
Der Server spielt die Geschichte von WoW in Phasen nach: erst Classic, dann The Burning Crusade, zuletzt Wrath of the Lich King. Stufenobergrenze, Dungeons, Schlachtzüge und Händlerware richten sich nach der aktuellen Phase.

# Der aktuelle Stand
- Erweiterung: {erweiterung}
- Höchststufe: {stufe}
- Bespielbar: {welten}
- Noch gesperrt: {gesperrt}

# Was bedeutet das für mich?
- Inhalte aus {gesperrt} bleiben bis zur Freischaltung gesperrt – auch im Auktionshaus.
- Weltereignisse wie die Kriegsanstrengung von Ahn'Qiraj laufen in der Phase, in die sie gehören.
- Neue Phasen schaltet der Admin frei; das wird im Spiel angekündigt.
- Arena, Schlachtfelder und das Wochenturnier richten sich nach der Höchststufe der Phase.

# Kapitel der Geschichte
Jede Phase ist ein Kapitel. Classic beginnt mit einem Prolog ab Stufe 1, danach folgen Akte mit je mehreren Kapiteln. Beim Login steht im Chat, welches Kapitel läuft, und neue Charaktere sehen es im Intro ihres Volkes.
- `.kapitel` – Geschichte des laufenden Kapitels und was damit freigeschaltet wurde
- `.kapitel alle` – alle Kapitel des Zeitalters
Der Almanach kündigt Inhalte späterer Kapitel schon an ("ab Kapitel …").
]],
		},
		{
			titel = "Ich stecke fest – was tun?",
			kat = 1, unter = 2, oft = true,
			stichworte = "feststecken stuck unstuck hängen bleiben teleport ruhestein",
			text = [[
# Schnelle Hilfe
- Klicke unten im Hilfe-Fenster auf "Feststecken".
- Oder gib `.unstuck` in den Chat ein – das wirkt den Zauber "Festgesteckt" auf dich.
- Funktioniert beides nicht: Ruhestein benutzen.

# Immer noch nicht?
Melde dich über "Einen GM sprechen" – das Ticket landet direkt beim Server-Admin.
]],
		},
		{
			titel = "Almanach: wo finde ich was?",
			kat = 3, unter = 1, oft = true, neu = true,
			stichworte = "almanach quest hilfe questhilfe item gegenstand gegner npc gebiet atlas karte wowhead datenbank wo droppt koordinaten tipp tipps fundort",
			text = [[
Der Almanach ist das Nachschlagewerk zur Spielwelt – mit den Daten genau dieses Servers: zu jeder Quest und jedem Gegenstand eine Seite mit Questgebern und Abgabe samt Koordinaten, wo die Gegner stehen, wer was mit welcher Chance droppt, Händlern, Belohnungen und der Questreihe.

# So öffnest du ihn
- Questlog: Quest auswählen und unten auf "Almanach" klicken
- Gegenstände: mit gedrückter Alt-Taste anklicken (Taschen, Beute, Händler, Links im Chat)
- `/almanach` – Seite zur ausgewählten Quest, `/almanach Hogger` sucht nach Namen (kurz: `/alm`, weiterhin auch `/qh`)
- `/ih Leinenstoff` – Seite zu einem Gegenstand (auch mit Item-Link)
- `/wdb Wolf` – Suche über alle Quests und Gegenstände
- Hier im Hilfe-Fenster: Suchbegriff eingeben, dann "» Im Almanach nach … suchen"

Im Fenster sind Quests und Gegenstände anklickbar; fährst du mit der Maus darüber, erscheint der Tooltip. Shift-Klick fügt den Link in den Chat ein.

# Auf der Website
Den Almanach gibt es auch unter /wissen/ (Bereich "Almanach") – dort zusätzlich mit einer Seite zu jedem Gegner und Gebiet, Karten mit allen Fundorten und dem Azeroth-Atlas.

# Tipps
Unter jeder Seite stehen Tipps: ein KI-Tipp, der aus den Questdaten geschrieben wurde, und Tipps von Spielern. Über "Tipp ergänzen" schreibst du selbst einen (bis 300 Zeichen, 5 pro Tag). Er ist sofort für alle sichtbar; eigene Tipps kannst du wieder löschen.
]],
		},
		{
			titel = "Einen GM kontaktieren / Probleme melden",
			kat = 1, unter = 2,
			stichworte = "gm ticket support hilfe fehler bug melden admin idee vorschlag meldung",
			text = [[
# Ticket schreiben
Unten im Hilfe-Fenster:
- "Einen GM sprechen" – allgemeine Fragen und Probleme
- "Problem melden" – Fehler im Spiel, z. B. eine kaputte Quest
- "Lag melden" – Verzögerungen

Tickets gehen direkt an den Admin dieses Servers. Eine Antwort erscheint im Hilfe-Fenster unter "Gespeicherten Chat mit GM öffnen".

# Fehler melden oder Idee einreichen
Für Fehler im Spiel und Vorschläge gibt es unten im Hilfe-Fenster die Knöpfe "Fehler melden" und "Idee einreichen" (oder `/bug` und `/idee` im Chat). Dort wählst du die Art und den Bereich und kannst ausführlich schreiben – bis 4000 Zeichen, ein Ticket schneidet nach 500 ab. Jede Meldung bekommt eine Nummer (M-…) und landet direkt auf dem Arbeitsbrett der Spielleitung. "Fehler melden" macht beim Öffnen einen Screenshot von dem Moment, damit man sieht, was du gesehen hast.

# Meine Meldungen auf der Website
Unter /meine-meldungen/ (angemeldet, im Konto-Menü) siehst du alle deine Meldungen und wie weit sie sind. Dort kannst du Nachträge schreiben und Screenshots anhängen – hineinziehen, einfügen oder auswählen, bis zu 8 Bilder je Meldung.

# Was die Spielleitung sieht
Mit deinem Ticket wird gespeichert, wo du gerade bist und wie es um dich steht (Ort, Gruppe, Ziel, Spieler in der Nähe, der letzte Chat) – damit man dir schneller helfen kann. Deine IP-Adresse wird nicht gespeichert. Die Antwort kommt im Spiel an, sofort oder beim nächsten Einloggen.
]],
		},
		{
			titel = "Bots in die Gruppe holen",
			kat = 2, unter = 1, oft = true,
			stichworte = "playerbots bot gruppe einladen invite addclass add remove begleiter",
			text = [[
# Zufällige Bots einladen
Die Welt ist voller Bots. Du kannst sie wie echte Spieler mit Rechtsklick → "Einladen" oder `/einladen Name` in die Gruppe holen.

# Eigene Charaktere als Bot
- `.playerbots bot add Name` – loggt einen deiner eigenen Charaktere als Bot ein
- `.playerbots bot remove Name` – loggt ihn wieder aus

# Addon
Mit der Knopfleiste "UnBot" steuerst du Bots per Mausklick statt per Befehl – siehe "UnBot: Bots per Knopfleiste steuern".

Siehe auch: "Bots Aufträge geben (KI-Spielleiter)".
]],
		},
		{
			titel = "Bots steuern: die wichtigsten Befehle",
			kat = 2, unter = 1,
			stichworte = "playerbots befehle follow stay attack flee summon folgen warten angreifen",
			text = [[
Befehle schreibst du im Gruppenchat (an alle Bots) oder per Flüstern (an einen Bot).

# Bewegung
- `follow` – Bot folgt dir
- `stay` – Bot bleibt stehen
- `flee` – Bot zieht sich zurück
- `summon` – Bot zu dir holen

# Kampf
- `attack` – dein Ziel angreifen

Die vollständige Liste steht im Wiki von mod-playerbots. Viele Befehle erreichst du bequemer über die Knopfleiste "UnBot" (siehe "UnBot: Bots per Knopfleiste steuern").
]],
		},
		{
			titel = "KI-Begleiter: mit Bots sprechen",
			kat = 2, unter = 2, oft = true, neu = true,
			stichworte = "ki ai begleiter chat gespräch llm gedächtnis beziehung persönlichkeit chars pbc",
			text = [[
# Wie funktioniert das?
Viele Bots haben eine eigene Persönlichkeit und antworten dir auf Deutsch. Sprich sie per `/sagen` in ihrer Nähe oder per Flüstern an. Gruppenmitglieder antworten auch im Gruppenchat.

Feste Begleiter haben ein Gedächtnis: Sie erinnern sich an gemeinsame Erlebnisse und daran, wie ihr zueinander steht.

# Befehle
- `.chars info` – Infos zum Begleiter in deinem Ziel
- `.chars history` – bisheriger Gesprächsverlauf
- `.chars relationship` – Beziehung des Begleiters zu dir
- `.chars web` – Link zur Web-Oberfläche (Charakterkarten bearbeiten)

# Hinweis
Antworten werden von einer KI erzeugt und brauchen ein paar Sekunden.
]],
		},
		{
			titel = "Sprachchat benutzen",
			kat = 3, unter = 1, neu = true,
			stichworte = "voice sprachchat mikrofon reden sprechen headset",
			text = [[
# Einschalten
Hauptmenü (Esc) → "Sound & Sprache" → "Sprachchat aktivieren". Wähle dort Mikrofon und Lautsprecher.

# Wo funktioniert es?
Automatisch in Gruppe, Schlachtzug und Schlachtfeld – ein eigener Kanal ist nicht nötig.

# Probleme?
`.voice` zeigt, ob der Sprachchat auf dem Server läuft und in welchem Kanal du bist.
]],
		},
		{
			titel = "Flächenplündern, Verkaufen & weitere Befehle",
			kat = 3, unter = 1, oft = true,
			stichworte = "aoe loot plündern verkaufen sell grau müll befehle mythic",
			text = [[
# Flächenplündern
Beim Plündern einer Leiche bekommst du die Beute aller Leichen in der Nähe (55 Meter), auch in der Gruppe.
- `.aoeloot on` / `.aoeloot off` – an- bzw. ausschalten (gilt bis zum nächsten Server-Neustart)

# Gegenstände auf einmal verkaufen
Überall, auch ohne Händler:
- `.sell grey` – alle grauen Gegenstände aus Rucksack und Taschen
- ebenso `white`, `green`, `blue`, `purple`, `orange`
Handwerkswaren, Questgegenstände, Bank und Ausrüstung bleiben unberührt; Verkauftes kannst du beim Händler zurückkaufen.

# Sonstiges
- `.unstuck` – aus festgesteckten Positionen befreien
- `.mythic info` – Infos zum Mythisch+-System
- `.voice` – Stand des Sprachchats
]],
		},
		{
			titel = "Auktionshaus",
			kat = 3, unter = 2, neu = true,
			stichworte = "ah auktion auktionshaus kaufen verkaufen händler bot preis markt börse wolf wölfe beutebucht rothschild preismauerer spekulation",
			text = [[
Im Auktionshaus handeln Bots wie echte Spieler – du kaufst und verkaufst ganz normal mit.

# Wie entstehen die Preise?
- Hunderte Bots stellen ihre Beute selbst ein. Sie richten sich nach dem Marktwert, unterbieten knapp und gehen mit dem Preis herunter, wenn etwas liegen bleibt.
- Bots bieten mit und legen nach, bis ihnen eine Ware zu teuer wird. Gegen echte Spieler bieten sie nie.
- Lohnt sich das Auktionshaus für eine Ware nicht, verkaufen Bots sie gleich beim Händler.

# Die Wölfe der Beutebucht
Einige wenige Bots sind geborene Händler. Sie beobachten die Kurse, kaufen Schnäppchen und verkaufen mit Gewinn – für Haus Rothschild (Horde) oder Haus Preismauerer (Allianz). Der Handelsgewinn der Woche zählt im Fraktionskrieg.

# Nur Waren freigeschalteter Erweiterungen
Im Auktionshaus gibt es nur Waren aus Erweiterungen, die schon freigeschaltet sind – zurzeit {erlaubt}.
Waren aus {gesperrt} kommen erst mit der jeweiligen Erweiterung dazu.

# Auf der Website
- Auktionshaus durchsuchen: /boerse/angebote/
- Börse von Azeroth mit Kursverlauf jeder Ware: /boerse/
- Das Duell der Handelshäuser: /boerse/haeuser/]],
		},
		{
			titel = "Tod und Wiederbelebung",
			kat = 3, unter = 2,
			stichworte = "tod sterben geist leiche wiederbeleben instanz portal geschwindigkeit",
			text = [[
# Schneller als Geist
Als Geist läufst und schwimmst du doppelt so schnell, Nachtelfen sogar dreimal so schnell.

# Tod in Instanzen
Stirbst du in einer Instanz, erscheinst du als Geist direkt vor dem Instanzportal statt auf dem Friedhof.
]],
		},
		{
			titel = "Gildenkasse",
			kat = 3, unter = 2,
			stichworte = "gilde gildenbank gold kasse",
			text = [[
Bist du in einer Gilde, fließt ein Bonus in die Gildenbank:
- 10 % des Goldes, das du plünderst
- 3 % des Goldes aus Quests

Das Gold wird dir nicht abgezogen – es ist ein zusätzlicher Bonus.
]],
		},
		{
			titel = "Reiten: Stufen und Preise",
			kat = 4, unter = 1, oft = true,
			stichworte = "reiten reittier mount fliegen kaltwetterflug preis stufe",
			text = [[
# Reitfertigkeit
- Lehrling: ab Stufe 20, 4 Gold
- Geselle: ab Stufe 40, 50 Gold
- Experte (Fliegen): ab Stufe 60, 250 Gold
- Fachmann (schnelles Fliegen): ab Stufe 70, 5000 Gold
- Kaltwetterflug: ab Stufe 77, 1000 Gold

# Wo kann man fliegen?
Wie im Original geht Fliegen nur in der Scherbenwelt und in Nordend – in den Östlichen Königreichen und in Kalimdor bleibt jedes Reittier am Boden. Die Scherbenwelt öffnet sich mit The Burning Crusade, Nordend erst mit Wrath of the Lich King; dort brauchst du zusätzlich den Kaltwetterflug.
Zurzeit bespielbar: {welten}.

# Reittiere
- Volks-Reittier: ab Stufe 20 (1 Gold), schnelles ab Stufe 40 (10 Gold)
- Paladin- und Hexenmeister-Reittiere ab Stufe 20 bzw. 40

Werden Preise falsch angezeigt, hilft es, den Ordner "Cache" im Spielverzeichnis zu löschen.
]],
		},
		{
			titel = "Erfahrung durch Berufe",
			kat = 4, unter = 1,
			stichworte = "berufe erfahrung xp skill handwerk sammeln",
			text = [[
Jeder Fertigkeitspunkt in einem Beruf gibt dir etwas Erfahrung. Orange Rezepte bringen am meisten, gelbe normal, grüne weniger, graue nichts.
]],
		},
		{
			titel = "Mythisch+-Dungeons",
			kat = 4, unter = 2,
			stichworte = "mythic plus schlüsselstein keystone dungeon schwer",
			text = [[
Dungeons lassen sich mit Schlüsselsteinen auf erhöhter Schwierigkeit spielen. Nach einem abgeschlossenen Dungeon kann ein neuer Schlüsselstein fallen; einen Stein kaufen kannst du einmal pro Tag.

`.mythic info` zeigt die aktuellen Einstellungen.
]],
		},
		{
			titel = "PvP: Titel und Schlachtfelder",
			kat = 4, unter = 2,
			stichworte = "pvp titel ehre ehrenhafte siege schlachtfeld bg rang",
			text = [[
# Klassische PvP-Titel
Wie in Vanilla erhältst du Rangtitel (Gefreiter bzw. Späher und aufwärts) für ehrenhafte Siege.

# Schlachtfelder
Schlachtfelder werden auch mit Bots gefüllt, du musst also nicht lange warten. Bots spielen Kriegshymnenschlucht und Arathibecken auch dann, wenn gerade kein echter Spieler dabei ist.

# Arena
Bots auf Höchststufe tragen gewertete Arenakämpfe aus. Mehr im Artikel "Arena und Wochenturnier".]],
		},
		{
			titel = "Arena und Wochenturnier",
			kat = 4, unter = 2, oft = true, neu = true,
			stichworte = "arena turnier 3v3 2v2 5v5 wertung team pokal herold anmelden wochenende rangliste",
			text = [[
# Arena
Auf Höchststufe (zurzeit {stufe}) bilden Bots Arena-Teams (2v2, 3v3, 5v5) und tragen gewertete Kämpfe aus – auch ohne echte Spieler. Ranglisten und die letzten Kämpfe stehen auf der Website unter /arena/.

# Das Turnier von Silberwacht
Jedes Wochenende: 3v3, acht Teams, Sieger gegen Sieger, bis nur einer bleibt.
- Freitag, 18 Uhr: Einladung per Brief an alle, die die Höchststufe erreicht haben
- Samstag, 20 Uhr: Qualifikation (Anmeldeschluss eine halbe Stunde vorher)
- Sonntag, 20 Uhr: Hauptturnier im K.-o.-System

# Mitmachen
Bilde eine Gruppe aus drei Kämpfern auf Höchststufe ({stufe}) – eigene Söldner und Begleiter dürfen mit – und schreibe als Anführer:
- `.turnier anmelden <Teamname>`
- `.turnier info` – zeigt Termine und Stand

Turnierkämpfe zählen nicht für deine normale Arena-Wertung.

# Preise
Gold, Ruhmespunkte und ein Titel für die Besten, dazu der Wanderpokal für den Sieger. Den Turnierbaum siehst du live auf der Website (/arena/), die Termine stehen im Kalender.]],
		},
		{
			titel = "Erzfeinde (Nemesis): ein Gegner merkt sich dich",
			kat = 5, unter = 1, oft = true, neu = true,
			stichworte = "nemesis erzfeind rang affix eigenschaft rache gegner stärker steckbrief",
			text = [[
Tötet dich eine Kreatur in der offenen Welt, kann sie zu deinem Erzfeind werden. Sie wird größer und stärker, bekommt Eigenschaften (z. B. "Wütend", "Zauberschutz", "Regenerierend") und einen Rang von 1 bis 5. Mit jedem weiteren Opfer kann sie aufsteigen.

# Woran erkenne ich einen Erzfeind?
- Ein Rang-Leuchten um die Kreatur und ein neuer, auffälliger Name
- Erzfeinde lernen aus dem Kampf: Hast du sie z. B. lange mit Waffen bearbeitet, können sie "dickhäutig" werden – du bekommst dann eine Meldung.
- Ab Rang 2 werden Erzfeinde angekündigt.
- Erzfeinde kämpfen klüger als gewöhnliche Gegner: Sie unterbrechen Zauber, gehen auf Heiler und angeschlagene Ziele los und setzen ihre Fähigkeiten gezielt ein.

# Rache und Kopfgeld
- Erlegst du deinen eigenen Erzfeind (oder den eines Gruppenmitglieds), gibt es eine Rache-Belohnung: 1 Gold plus 25 Silber je Rang über 1.
- Erlegst du den Erzfeind eines anderen, gibt es Kopfgeld: 25 Silber plus 5 Silber je Rang.
- Bist du bis zu 10 Stufen niedriger, steigt die Belohnung bis aufs Doppelte; bist du 10 Stufen oder mehr höher, gibt es nichts.

# Wie lange bleibt ein Erzfeind?
Nach 48 Stunden verschwindet er wieder. Weltbosse und Gegner in Instanzen oder Schlachtfeldern werden keine Erzfeinde.

Siehe auch: "Kopfgeld-Aufträge auf Erzfeinde".
]],
		},
		{
			titel = "Kopfgeld-Aufträge auf Erzfeinde",
			kat = 5, unter = 1, neu = true,
			stichworte = "kopfgeld auftrag nemesis totenkopf karte ntrack nah bounty belohnung ruhm",
			text = [[
Du kannst einen Erzfeind gezielt jagen. Mit einem Auftrag bekommst du beim Erlegen 50 % mehr Belohnung, und er erscheint oben in deiner Ziele-Liste mit Gebiet und Entfernung.

# Auftrag annehmen
- Weltkarte öffnen und auf einen Totenkopf klicken
- oder `.nemesis nah` – zeigt die bis zu 6 nächsten Erzfeinde auf deinem Kontinent mit Nummer
- dann `.nemesis auftrag <Nummer>`

# Weitere Befehle
- `.nemesis auftrag` – zeigt deinen aktuellen Auftrag
- `.nemesis auftrag abbrechen` – Auftrag aufgeben
- `/ntrack` – Fenster des Addons NemesisTracker
- `/ntrack karte` bzw. `/ntrack minimap` – Totenköpfe auf Welt- bzw. Minikarte ein/aus

Du kannst immer nur einen Auftrag haben; ein neuer ersetzt den alten.

# Ruhm auf der Website
Ist dein Spielkonto mit der Website verbunden, gibt es für jeden erlegten Erzfeind zusätzlich Ruhmespunkte: 25 bis 100 je nach Rang und Eigenschaften. Die Steckbriefe aller Erzfeinde stehen auf dem Kopfgeldbrett der Website (/kopfgeld/).
]],
		},
		{
			titel = "Stadtbelagerungen",
			system = "belagerung",
			kat = 5, unter = 1, neu = true,
			stichworte = "belagerung siege stadt hauptstadt angriff verteidigen anführer thron ehre alarm stadtwache",
			text = [[
Alle 12 bis 24 Stunden greift ein Heer der anderen Fraktion eine Hauptstadt an: ein Anführer, Unterführer, Elitekämpfer und Fußvolk ziehen Richtung Thron. Die Wachen der Stadt halten dagegen.

# Bots kämpfen mit
Bis zu 75 Bots je Seite (ab Stufe 50) ziehen mit in die Schlacht: Die Verteidiger kommen aus der eigenen Fraktion, die Angreifer aus der anderen. Sie bleiben bis zum Ende dabei, feuern sich an und jubeln oder klagen, wenn es vorbei ist.

# Vorwarnung, Glocken und verriegelte Häuser
- 10 Minuten vorher melden Späher das anrückende Heer. Händler packen ein, die Bewohner schließen nach und nach ihre Häuser ab.
- 5 Minuten vorher lagert das Heer vor der Stadt und die Alarmglocken läuten – jede Stadt auf ihre Art: in Orgrimmar Kriegshörner und Trommeln, in Unterstadt die schiefe Glocke von Lordaeron, in Eisenschmiede die Zwergenhörner.
- Während der Belagerung sind alle Gebäude abseits des Kampfwegs verriegelt. Offen bleiben der Weg des Heeres und der Thronsaal.

# Das Heer kommt durchs Portal
- Am Sammelplatz vor der Stadt öffnen Kriegsmagier in einem Ritual ein Portal. Das Heer tritt in Wellen hindurch, schlägt sein Lager auf und zieht dann los.
- In jeder Hauptstadt der Angreifer öffnet sich dazu ein Heerportal, und ein Herold ruft die ganze Fraktion. Ab Stufe 20 läufst du einfach hinein und kommst am Sammelplatz heraus. Bots in der Nähe folgen dem Ruf zu Fuß.

# Wer gewinnt?
- Stirbt der Stadtanführer, haben die Angreifer gewonnen.
- Lebt er nach 30 Minuten noch, hat die Stadt gehalten.

# Belohnung
Hält die Stadt, bekommen Verteidiger in der Nähe 100 Ehre und Gold (50 Silber plus 50 Silber je Stufe). Die Angreifer sind Stufe 58 bis 63 – für niedrige Stufen gefährlich!

# Welche Städte?
Sturmwind, Eisenschmiede, Darnassus und Orgrimmar (dazu Exodar und Silbermond). Unterstadt und Donnerfels werden zur Zeit nicht belagert. Es läuft immer nur eine Belagerung.

# Bescheid wissen
- Addon: `/cs show` öffnet Karte und Status der Belagerung, mit den Gefallenen beider Seiten
- Auf der Website schlägt die Stadtwache auf jeder Seite Alarm, die Startseite zeigt einen Countdown.
- Wer während einer Belagerung in der Stadt ist, bekommt 50 Ruhmespunkte (Website-Konto nötig).]],
		},
		{
			titel = "Fraktionskrieg",
			kat = 5, unter = 1, neu = true,
			stichworte = "fraktionskrieg krieg allianz horde punkte wertung woche wochensieger moral stadtmoral hauptstadt belagerung",
			text = [[
Jede Woche (Montag bis Sonntag) ringen Allianz und Horde um die Vorherrschaft. Den Punktestand und die letzten Wochen siehst du auf der Website unter /fraktionskrieg/. Abgerechnet wird Sonntag um Mitternacht.

# Wofür gibt es Punkte?
{belagerung}- Belagerung abgewehrt: 250
{belagerung}- Stadt erobert: 400
- Boss besiegt: 10
- Erfolg errungen: 1
- Ehrenhafter Sieg: 3
- Börsengewinne der Wölfe der Beutebucht: 1 je 10 Gold (Haus Rothschild zählt für die Horde, Haus Preismauerer für die Allianz)

{belagerung}# Stadtmoral
{belagerung}Jede der acht Hauptstädte hat eine Moral von 0 bis 100. Sie beginnt bei 70, steigt um 10, wenn eine Belagerung abgewehrt wird, und fällt um 20, wenn die Stadt fällt. Mit jedem ruhigen Tag pendelt sie sich um 5 Punkte wieder Richtung 70 ein.

{belagerung}Mehr zu den Angriffen im Artikel "Stadtbelagerungen". Die Stadtwache (/stadtwache/) zeigt, wo gerade gekämpft wird.
]],
		},
		{
			titel = "Haustierkämpfe",
			kat = 5, unter = 2, oft = true, neu = true,
			stichworte = "haustier kampf petbattle haustierkampf trainer team haustiere sammlung",
			text = [[
Deine kleinen Haustiere können kämpfen – rundenbasiert, mit Teams aus bis zu drei Tieren. Jedes Haustier, das du kennst, wird beim Einloggen automatisch zum Kampfhaustier. Die Sammlung gilt für den ganzen Account, Haustiere steigen bis Stufe 25 auf.

# Trainer
- Liesel Pfotenfreund in Goldhain
- Grakk Krallenhand im Klingenhügel
- Elsbeth Federleicht in Sturmwind
- Zul'gor der Sammler in Orgrimmar
Sprich sie an und wähle "Ich fordere dich zu einem Haustierkampf heraus!". Der erste Sieg bringt Gold und einen Gegenstand, jeder weitere Sieg etwas Gold und Erfahrung.

# Bedienung
- `/haustiere` – öffnet dein Haustierbuch (Team zusammenstellen, Fähigkeiten wählen)
- Im Kampf: Fähigkeit wählen, Tier wechseln, passen oder aufgeben – im Kampffenster oder per Befehl
- Für jede Runde hast du 30 Sekunden, sonst wird gepasst. Entfernst du dich mehr als 30 Meter, endet der Kampf.

# Befehle ohne Addon
- `.petbattle list` – deine Kampfhaustiere
- `.petbattle team 1 2 3` – Team festlegen
- `.petbattle use 1` / `.petbattle swap 2` / `.petbattle pass` / `.petbattle forfeit`

Nicht möglich im Kampf, im Flug, auf Schlachtfeldern und in der Arena.
]],
		},
		{
			titel = "Lore-Kodex: die Geschichte Azeroths sammeln",
			kat = 5, unter = 2, neu = true,
			stichworte = "lore kodex codex geschichte entdecken sammeln einträge wissen",
			text = [[
Der Lore-Kodex füllt sich, während du spielst: Gebiete und Orte betreten, mit Figuren reden, Gegner besiegen, Quests annehmen und abschließen. Rund 970 Einträge warten darauf, entdeckt zu werden; gesperrte Einträge zeigen einen Hinweis, was noch fehlt.

# Öffnen
- `/codex` oder `/lore`
- Shift-L, das Symbol an der Minikarte oder der Knopf "Lore" auf der Weltkarte

Bei jeder Entdeckung erscheint ein Banner.

# Gut zu wissen
- Orte zählen nur, wenn du sie selbst betrittst – zu Fuß oder mit dem eigenen Reittier, nicht mit dem Greifen.
- Schon Erkundetes und erledigte Quests werden beim Einloggen nachgetragen.
- Gegner, die deine Gruppe in der Nähe besiegt, zählen für alle.

Auf der Website siehst du unter /kodex/ alles, was deine Charaktere entdeckt haben.
]],
		},
		{
			titel = "Bestiensammlung für Jäger",
			kat = 5, unter = 2, neu = true,
			stichworte = "jäger begleiter tier zähmen stall feldführer beasts shiny sammlung bestiarium",
			text = [[
Für Jäger gibt es eine Tier-Box ohne Platzgrenze und einen Feldführer mit jeder zähmbaren Tier-Optik.

# Tier-Box
- Zähmst du ein neues Tier, während schon eines bei dir ist, wandert das alte automatisch in die Box.
- Aus der Box rufst du jedes Tier außerhalb des Kampfs herbei – auch in Instanzen (10 Sekunden Abklingzeit).

# Feldführer
- Ziel anvisieren = gefunden, Wildtierkunde = studiert, Zähmen = gesammelt
- Er gilt für deinen ganzen Account.
- Mit 1 % Chance erscheint ein Tier als seltene "Shiny"-Variante.

# Belohnungen
Hemet Nesingwary Jr. schickt dir per Post Belohnungen: bei 10, 25, 50, 100 und 200 gezähmten Optiken, für das erste Shiny und für jede vollständige Tierfamilie.

# Öffnen
- `/beasts` – Box, Feldführer, Belohnungen
- `/fieldguide` – direkt zum Feldführer

Auf der Website zeigt das Bestiarium (/bestiarium/) seltene zähmbare Bestien.
]],
		},
		{
			titel = "Die lebendige Welt: was die Bots tun",
			kat = 2, unter = 1, neu = true,
			stichworte = "bots welt tagesablauf online stadt hauptstadt auktionshaus straßen reisen anzahl",
			text = [[
Die Bots leben einen Tagesablauf wie echte Spieler.

# Wann sind wie viele online?
Wie viele Bots gleichzeitig unterwegs sind, hängt von der Tageszeit ab: am wenigsten früh morgens (gegen 4–5 Uhr), am meisten am frühen Abend (18–19 Uhr). Die aktuelle Zahl zeigt der Serverstatus auf der Website. Ein Bot spielt 1 bis 4 Stunden und macht dann eine Pause. Bots aus deiner Gruppe loggen nie einfach aus.

# Stadtleben
- Ab Stufe 10 gehen Bots zwischendurch für 15 bis 30 Minuten in eine Hauptstadt – zur Bank, zum Händler, zum Lehrer oder ins Gasthaus. Dort stellen sie Waren her und bieten im Handelschannel an, was sie dabeihaben.
- Öffne mit einem Stadt-Bot ein Handelsfenster: Er legt Waren hinein und nennt dir den Preis.
- Wer gerade seine Besorgungen macht, lehnt Gruppeneinladungen freundlich ab.
- Dazu kommen rund 130 Bürger je Hauptstadt – Händler, Schmiede, Köche, Alchemisten, Angler, Portalmagier – mit eigenem Tagesablauf. Frag sie "Was gibt's Neues?".
- In Unterstadt fahren die Bots mit den Aufzügen.

# Handel
Bots verkaufen und kaufen selbst im Auktionshaus und richten sich dabei nach dem Marktwert. Mehr dazu im Artikel "Auktionshaus".

# Unterwegs
- Bots reisen wie echte Spieler: Ein Navi plant ihren Weg über Straßen und Pfade, mit Flugmeistern, Schiffen, Zeppelinen, Aufzügen und dem Mondportal. Am Kai warten sie auf das nächste Schiff und fahren an Deck mit.
- Teleportiert wird nur noch im Notfall und nie vor den Augen echter Spieler.
- Nach einem Stufenaufstieg ziehen Bots erst weiter, wenn ihr Gebiet nichts Passendes mehr bietet.

# An Questzielen
- Sind schon sechs Bots an derselben Quest, nehmen weitere sie vorerst nicht an. Wer am vollen Ziel nicht vorankommt, zieht ab und kommt später wieder.
- Braucht ein echter Spieler in der Nähe einen freien Questgegner, greifen Bots ihn nicht als Erste an (deine eigene Gruppe ausgenommen).
- Warten mehrere Abenteurer auf dasselbe Questziel, erscheint es schneller wieder – je mehr Wartende, desto schneller, frühestens nach 30 Sekunden. Grinden beschleunigt nichts.

# Nichts geschenkt
- Neue Bots beginnen auf Stufe 1 und leveln selbst.
- Essen und Trinken kaufen sie beim Händler. Abends machen sie Feierabend im Gasthaus.
{lebensglut}- Wer pleite ist, bettelt in der Stadt oder nimmt beim Dampfdruckkartell einen Kredit auf.
- Bots reden nur über Orte und Gegner, die es im aktuellen Kapitel schon gibt.

{seelenfaden}# Eigener Wille (Seelenfaden)
{seelenfaden}- Jeder Bot hat ein Wesen, eine Stimmung, Erinnerungen und Lebensziele. Daraus entscheidet er selbst, was er als Nächstes tut – questen, handeln, ausruhen oder Freunde treffen.
{seelenfaden}- Was ihn gerade bewegt, steht im Steckbrief auf der Website und im Bot-Fenster der Live-Karte, seine Tage erzählt der Reiter "Tagebuch".

# Im Gasthaus
- Abends sitzen Bots bei einem Krug im Gasthaus, plaudern und spielen um kleine Einsätze Würfel. Nachts nehmen sie ein Zimmer.
- Wer zu viel getrunken hat, wird streitlustig und fordert schon mal einen anderen zum Duell vor der Tür.

{seelenfaden}# Gerüchteküche
{seelenfaden}Bots erzählen sich, wo es gefährlich ist, was Waren kosten und wer eine Gruppe sucht – und richten sich danach.

# Bots halten Wort
Sagt dir ein Bot im Chat etwas zu, kommt er auch oder sagt ehrlich ab. Nennst du eine Uhrzeit, loggt er dafür ein und erscheint.

# Gruppen
Bots verlassen eine Gruppe, wenn der Spieler darin seit 10 Minuten offline ist. Lädt dich ein Bot ein, gibt er dir die Gruppenleitung und folgt dir.]],
		},
		{
			titel = "Ein Bot als fester Begleiter",
			kat = 2, unter = 1, neu = true,
			stichworte = "buddy begleiter freund freundesliste bot stufe mitleveln online",
			text = [[
Setz einen Bot auf deine Freundesliste, und er wird dein fester Begleiter.

# Was macht ein Begleiter?
- Er bleibt in deiner Stufenspanne: höchstens fünf Stufen über dir. Liegt er mehr als fünf Stufen zurück, holt er nach und nach auf.
- Er ist online, solange du online bist.
- Passt seine Stufe beim Hinzufügen noch nicht, wird er dein Begleiter, sobald du ihn eingeholt hast.

# Regeln
- Bis zu vier Begleiter je Account.
- Jeder Bot begleitet nur einen Spieler. Ist er schon vergeben, sagt er dir das.
- Nimmst du ihn von der Freundesliste, ist er wieder frei. Warst du 30 Tage nicht online, ebenfalls.

# Befehl
- `.buddy` – zeigt deine Begleiter]],
		},
		{
			titel = "Bots Aufträge geben (KI-Spielleiter)",
			kat = 2, unter = 2, neu = true,
			stichworte = "director auftrag bots befehlen ki gasthaus reisen quests farmen anweisung",
			text = [[
Bots in deiner Gruppe verstehen normale Sätze. Schreib im Gruppenchat oder flüstere einem Bot, zum Beispiel:
- "wartet hier kurz"
- "lasst uns die Wölfe hier jagen"
- "heil mal unseren Krieger"
- "greif den Zombie da rechts an"

Alle 30 Sekunden entscheidet die KI, ob die Bots folgen, jagen, warten oder verkaufen. Sie bleiben höchstens 45 Meter von dir weg.

# Aufträge
Größere Aufgaben dauern bis zu 2 Stunden:
- Quests erledigen, zu einem Ort reisen oder dich treffen
- trainieren, Ruhestein benutzen, Handwerk, angeln
- zum Gasthaus, Schmied, Händler, zur Bank, zum Flugmeister, Ausbilder, Stallmeister oder Auktionshaus gehen
- "zurück" oder "abbrechen" beendet den Auftrag

Heikle Dinge (Handel, Einladen, Talente) macht ein Bot erst, wenn du mit "ja" bestätigst. Benutzt du die klassischen Befehle wie `follow` oder `stay`, lässt die KI den Bot 5 Minuten in Ruhe.

# Befehle
- `.director` – Status
- `.director on` / `.director off` – für deine Bots ein- oder ausschalten
- `.director now` – sofort neu entscheiden
- `.director stop` – laufenden Auftrag beenden
]],
		},
		{
			titel = "Bots melden Fehlverhalten",
			kat = 1, unter = 2, neu = true,
			stichworte = "melden beleidigung spam griefing ticket regeln bots verhalten",
			text = [[
Die Bots sind nicht nur Mitspieler – sie achten auch auf den Ton. In drei Fällen schreiben sie selbst ein Ticket an die Spielleitung:
- Beleidigung: ein Bot liest eine beleidigende Nachricht (Flüstern, Sagen, Schreien, Gruppe, Gilde, Kanäle). Eine KI schätzt die Schwere ein; nur ernste Fälle werden zum Ticket.
- Spam: dieselbe Nachricht mindestens 4-mal in einer Minute
- Griefing: mindestens 3 getötete Bots, die 8 oder mehr Stufen niedriger sind, innerhalb von 15 Minuten (außer auf Schlachtfeldern und in der Arena)

Die Spielleitung entscheidet dann selbst. Die Serverregeln stehen auf der Website unter /regeln/.
]],
		},
		{
			titel = "Ansagen: Sensenmann, Stufenaufstieg, Gebiete, Anmeldungen",
			kat = 3, unter = 2, neu = true,
			stichworte = "ansage kanal channel sensenmann tod stufenaufstieg glückwunsch gebiete anmeldungen login join leave",
			text = [[
Der Server meldet manche Ereignisse in eigenen Chat-Kanälen. Du entscheidest selbst, welche du sehen willst.

# Die Kanäle
- Sensenmann – wer gestorben ist (durch Spieler oder Kreaturen)
- Stufenaufstieg – wer eine Stufe aufgestiegen ist
- Gebiete – wer welches Gebiet betritt
- Anmeldungen – wer die Welt betritt oder verlässt, neue Charaktere

# Ein- und ausschalten
- `/join Sensenmann` – Kanal betreten, die Meldungen erscheinen
- `/leave Sensenmann` – Kanal verlassen, keine Meldungen mehr
(ebenso mit Stufenaufstieg, Gebiete, Anmeldungen)

`.sensenmann`, `.stufenaufstieg`, `.gebiete` und `.anmeldungen` zeigen, wie die Ansage gerade eingestellt ist.

# Beim Einloggen
Du bekommst eine Begrüßung mit Latenz, Vermögen und neuer Post sowie eine Liste, wer gerade online ist. Mit `#who` im Chat holst du dir die Liste erneut.
]],
		},
		{
			titel = "Der Smartstone",
			kat = 3, unter = 1, neu = true,
			stichworte = "smartstone stein menü erfahrung ep aus kostüm haustier begleiter",
			text = [[
Jeder neue Charakter hat einen Smartstone in der Tasche. Benutzt du ihn, öffnet sich ein Menü (noch auf Englisch) mit Haustieren, Kampfbegleitern, Kostümen, Charakter-Einstellungen und Klassenvorteilen.

# Nützlich
- Charakter-Einstellungen: Erfahrungsgewinn ausschalten (z. B. für Twinks) und wieder einschalten, Anzeige- und Ansage-Optionen
- Infos zum Rückkehrer-Bonus
- Haustiere und Kostüme müssen erst freigeschaltet werden.

# Befehle
- `.smartstone` – Übersicht
- `.smartstone cooldowns` – Abklingzeiten

Im Kampf, auf Schlachtfeldern und in der Arena funktioniert der Stein nicht.
]],
		},
		{
			titel = "Rückkehrer-Bonus",
			kat = 4, unter = 1, neu = true,
			stichworte = "rückkehrer bonus erholt ausgeruht ep wiederkehr schriftrolle resurrection scroll pause",
			text = [[
Warst du mindestens 30 Tage nicht im Spiel, bekommst du 14 Tage lang einen Rückkehrer-Bonus: Bei jedem Einloggen und jedem Stufenaufstieg wird dein Erholungsbalken um eine volle Stufe aufgefüllt. Das gilt bis Stufe 69.

- `.rscroll info` – zeigt, ob und wie lange der Bonus noch läuft
- `.rscroll disable` – Bonus abschalten
]],
		},
		{
			titel = "Die Kriegsanstrengung von Ahn'Qiraj",
			kat = 4, unter = 2, neu = true,
			stichworte = "ahn qiraj aq kriegsanstrengung tore materialien abgabe quests sammeln",
			text = [[
Solange die Kriegsanstrengung läuft, sammeln beide Fraktionen Rohstoffe für den Krieg gegen Ahn'Qiraj – Metall, Kräuter, Leder, Verbände und Essen. Abgegeben wird über Quests bei den Sammel-Beauftragten deiner Fraktion.

Wie weit die Sammlung ist, erzählt dir der Befehlshaber, wenn du ihn ansprichst:
- Horde: Kriegsherr Gorchuk in Orgrimmar
- Allianz: Feldmarschall Schneefall in Eisenschmiede
]],
		},
		{
			titel = "Spieldaten, Ladestand und Updates",
			kat = 6, unter = 2, oft = true, neu = true,
			stichworte = "client streaming laden ladestand download spieldaten update neustart reload langsam texturen",
			text = [[
Der Silberwacht-Client ist klein, weil er nicht alles auf einmal mitbringt: Spieldaten, die du noch nicht hattest, lädt er beim ersten Besuch vom Server und behält sie dann auf der Festplatte.

# Ladestand ansehen
Fahre mit der Maus über den Spielmenü-Knopf (Computer-Symbol unten rechts). Im Tooltip stehen:
- wie viel der Spieldaten schon auf deinem Rechner ist
- ob gerade geladen wird und wie schnell
- der Stand der Updates
Während geladen wird, erscheint ein grüner Balken unter dem Knopf.

Fehlt die Anzeige, hilft `/reload`.

# Vor dem Spielen
- Bei der Charaktererstellung lädt das Startgebiet deines Volkes ("Startgebiet lädt … %").
- In der Charakterauswahl lädt die Umgebung deines Charakters vor ("Umgebung lädt … %"); erst danach geht "Welt betreten".

# Updates
Neuerungen holt der Client selbst vom Server. Geänderte Oberflächen-Dateien übernimmt er automatisch mit einem kurzen Neuladen; neue Addons, Archive und Programmdateien gelten erst nach einem Neustart des Spiels. Ein Hinweis im Chat sagt dir, was nötig ist.

# Beim ersten Besuch kurz unscharf?
Kommst du an einen neuen Ort, können Texturen und Figuren einen Moment später erscheinen. Das legt sich, sobald die Daten einmal geladen sind.
]],
		},
		{
			titel = "Akku und Energiesparen",
			kat = 6, unter = 1, neu = true,
			stichworte = "akku batterie laptop notebook energie sparen strom bildrate fps warnung verbindung lag ping laden",
			text = [[
Spielst du auf einem Laptop, zeigt der Silberwacht-Client unter der Uhr an der Minikarte ein Batteriesymbol: grün am Netz, weiß im Akkubetrieb, rot unter 20 %. Beim Laden blinkt ein kleiner Blitz. Der Tooltip nennt Prozent und Restzeit, ein Klick öffnet die Einstellungen. Am Desktop-PC ohne Akku bleibt alles aus.

# Energiesparen im Akkubetrieb
Einstellbar unter Interface → AddOns → Silberwacht, alles ist von Anfang an eingeschaltet:
- Bildrate höchstens 30 (Regler 20 bis 60), im Hintergrund 8
- Grafik schonen: Sichtweite, Bodendetails, Partikel, Wetter und Schatten werden gesenkt, nie angehoben
- Downloads pausieren: Updates und Vorladen warten, was das Spiel gerade braucht, kommt trotzdem sofort
Steckst du das Netzteil ein, kommen deine eigenen Einstellungen zurück.

# Warnungen
Groß in der Bildmitte, mit Ton und im Chat:
- Akku schwach (10 %) und fast leer (5 %)
- Verbindung zum Spielserver langsam oder gestört
- Der Spieldaten-Server antwortet nicht
]],
		},
		{
			titel = "Weltkarte zoomen und verschieben",
			kat = 6, unter = 3, neu = true,
			stichworte = "weltkarte karte zoom mausrad verschieben ziehen minikarte mapster koordinaten flugpunkte zeppelin schiff dungeon eingang gebietsstufen wdm fogclear instanzkarten",
			text = [[
Die Weltkarte ist ein eigenes, verschiebbares Fenster (Addon Mapster), das du mit dem Mausrad zoomen kannst (Addon Silberwacht-Karte).

# Zoomen und verschieben
- Mausrad über der Karte: zoomt um den Mauszeiger, bis 6-fach
- Ziehen (gezoomt): verschiebt den Kartenausschnitt
- Ziehen (nicht gezoomt): verschiebt das ganze Kartenfenster, auch die kleine Karte
- Alt + Ziehen: verschiebt immer das Fenster
- Alt gedrückt halten: macht die kleine Karte bedienbar, wenn sie Mausklicks durchlässt
- Ein Klick wechselt wie gewohnt ins Gebiet, Rechtsklick zoomt heraus.
- `/karte` – Kurzhilfe und aktueller Zoom, `/karte reset` – Zoom zurücksetzen

Questgebiete werden nach dem Zoomen neu gezeichnet. Die Totenköpfe der Erzfeinde siehst du ebenfalls auf der Karte.

# Große und kleine Karte
- Die Knöpfe oben rechts schalten zwischen großer Karte und Kleinformat um; jedes hat eigene Größe, Position und Transparenz.
- Unten rechts: Größe ziehen und die Auswahl "Questziele" (verstecken, nur Flächen, Flächen und Liste)
- Unten stehen die Koordinaten von Mauszeiger und Spieler.
- In der Kontinent-Auswahl gibt es zusätzlich Karten der Dungeons, Schlachtzüge und Schlachtfelder.
- Knopf "Mapster" auf der Karte oder `/mapster`: Einstellungen für Transparenz, Größe, Koordinaten, Gruppensymbole und "FogClear" (deckt unentdeckte Gebiete auf)

# Flugpunkte, Schiffe und Dungeons
Der runde Knopf oben rechts in der Weltkarte (Addon WoW Dungeon Maps) öffnet das Menü "Show:":
- Flugpunkte deiner Fraktion (die der anderen im Untermenü)
- Schiffe bzw. Zeppeline
- Dungeon-Eingänge
- "Zone Levels": Stufenbereich hinter dem Gebietsnamen, gefärbt nach deiner Stufe
`/wdm` öffnet die Einstellungen.

# Wenn etwas nicht stimmt
- Ausschnitt verrutscht: `/karte reset`
- Karte zeigt Unsinn: in den Mapster-Einstellungen "FogClear zurücksetzen", danach `/reload`
]],
		},
		{
			titel = "Schärfere Oberfläche und neue Charaktererstellung",
			kat = 6, unter = 1, neu = true,
			stichworte = "hd oberfläche symbole icons scharf auflösung charaktererstellung aussehen fertig weiter",
			text = [[
# Schärfere Oberfläche
Rahmen, Knöpfe, alle Symbole und die Weltkarte gibt es in doppelter Auflösung. Auf großen und hochauflösenden Bildschirmen sieht das Spiel dadurch deutlich schärfer aus, ohne anders auszusehen.

# Charaktererstellung
- Die Knöpfe heißen "Fertig" und "Weiter".
- Linksklick, Rechtsklick oder Mausrad auf einer Option blättern vor bzw. zurück.
- Das Geschlecht wählst du auf der zweiten Seite.
- Würfel und Name stehen rechts unter den Optionen.
- Die Kamera ist näher am Charakter.
]],
		},
		{
			titel = "Ingame-Radio",
			kat = 6, unter = 3, neu = true,
			stichworte = "radio musik sender stream hören lofi somafm server-radio minikarte url lautstärke addon",
			text = [[
Im Spiel kannst du Internetradio hören – Ambient, Lofi-Beats, Vaporwave und mehr. Die Sender kommen aus dem Internet, nicht vom Silberwacht-Server.

# Bedienung
- Symbol an der Minikarte (Ghettoblaster): Linksklick öffnet das Fenster, Rechtsklick startet oder stoppt, Ziehen verschiebt es
- `/radio` – Fenster öffnen oder schließen
- Im Fenster einen Sender anklicken; dazu "Abspielen", "Stopp" und der Lautstärke-Regler
- Der Status zeigt den laufenden Titel.

# Befehle
- `/radio play` / `/radio stop`
- `/radio vol 50` – Lautstärke 0 bis 100
- `/radio min` – Pause, wenn das Spiel im Hintergrund ist, an oder aus
- `/radio minimap` – Symbol an der Minikarte ein/aus
- `/radio reset` – Fenster und Symbol an die Standardposition

Einstellungen gibt es auch unter Esc › Interface › AddOns › Server-Radio.

# Eigener Sender
In das Feld "Eigene Stream-URL" passt jede Icecast-, Shoutcast-, MP3- oder OGG-Adresse. Enter startet sie, die Adresse bleibt gespeichert. Ein Klick auf einen Sender-Knopf schaltet wieder auf diesen Sender; "Abspielen" spielt das, was du zuletzt gewählt hast.

# Gut zu wissen
Steht im Fenster "dinput8.dll nicht aktiv", beende das Spiel ganz und starte es neu.

Dieselben Sender gibt es auf der Website unter /radio/.
]],
		},
		{
			titel = "Login-Bildschirm: Aktuelles, Intro, Passwort merken",
			kat = 6, unter = 2, neu = true,
			stichworte = "login anmelden aktuelles news intro video passwort merken automatisch",
			text = [[
# Aktuelles
Am Login-Bildschirm steht ein Fenster mit Neuigkeiten: Nachrichten der Spielleitung, ein Rückblick aus dem Azeroth-Kurier und die letzten Änderungen aus der Werkstatt.

# Intro
Beim ersten Start läuft das Intro der aktuellen Phase. Mit jeder neuen Erweiterung kommen ein neues Intro und ein neuer Login-Bildschirm. Über den Knopf "Videos" kannst du die Intros erneut ansehen.

# Passwort merken
Setzt du den Haken bei "Passwort merken", meldet dich der Client beim nächsten Start bis zur Charakterauswahl automatisch an.
]],
		},
		{
			titel = "Website-Konto und Spiel-Account",
			kat = 7, unter = 1, oft = true, neu = true,
			stichworte = "registrieren konto account website anmelden passwort client download herunterladen",
			text = [[
Website und Spiel benutzen dasselbe Konto.

# Registrieren
Auf der Website registrieren: Benutzername höchstens 16 Zeichen, Passwort 4 bis 16 Zeichen. Damit wird auch dein Spiel-Account angelegt – derselbe Name, dasselbe Passwort.

# Client herunterladen
Nach dem Anmelden auf der Website unter /client/: für Windows, Mac (Apple-Chip) und Linux. Der Server ist schon eingetragen, Updates kommen von selbst.

# Was bringt das Website-Konto?
- Ruhmespunkte sammeln und im Shop ausgeben
- deine Charaktere unter /meine-charaktere/
- Wochenaufgaben, Rätsel, Tippspiel, Brief an einen Bot, Taverne
]],
		},
		{
			titel = "Ruhmespunkte verdienen",
			kat = 7, unter = 1, oft = true, neu = true,
			stichworte = "ruhm ruhmespunkte punkte verdienen belohnung shop währung freunde werben",
			text = [[
Ruhmespunkte sind die Währung des Shops auf der Website. Sie werden stündlich gutgeschrieben; es zählt alles, was du seit dem Verbinden mit der Website im Spiel machst.

# Im Spiel
- Spielzeit: 10 pro Stunde (während eines Festes doppelt)
- Spieltag: 10 für jeden Tag, an dem du im Spiel warst
- Stufen (je Charakter einmal): Stufe 10 bringt 20, 20 → 40, 30 → 60, 40 → 80, 50 → 100, 60 → 200, 70 → 250, 80 → 300 – soweit die Höchststufe ({stufe}) es schon zulässt
- Erfolge: 3 je Erfolg, höchstens 60 am Tag
- Bosse: 10, seltene Gegner: 5
- Erzfeind erlegt: 25 bis 100
{belagerung}- In einer belagerten Hauptstadt: 50 je Belagerung

# Auf der Website
- 100 Willkommensbonus, 5 pro Tag fürs Anmelden
- Wochenaufgaben, Rätsel der Woche, Tippspiel, Festaktionen

# Freunde werben
Dein Werbe-Link steht unter /ruhm/. Erreicht ein Charakter deines Freundes Stufe 20, bekommst du 250 und er 100 Ruhmespunkte (bis zu 10 Freunde).

Guthaben und Buchungen siehst du unter /ruhm/.
]],
		},
		{
			titel = "Der Ruhm-Shop",
			kat = 7, unter = 1, neu = true,
			stichworte = "shop kaufen ruhm haustier wappenrock tasche umbenennen fraktion volk wechseln aussehen",
			text = [[
Im Shop auf der Website (/shop/) bezahlst du nur mit Ruhmespunkten, nie mit echtem Geld. Es gibt rund 70 Artikel von 10 bis 1500 Ruhm: Haustiere, Spielzeug, Wappenröcke, Kleidung, Taschen und Charakter-Dienste.

# Lieferung
- Beim Kauf wählst du den Charakter – auch als Geschenk an einen anderen.
- Gegenstände kommen per Spielpost.
- Charakter-Dienste wirken beim nächsten Einloggen: Umbenennen 300, Aussehen ändern 500, Volk wechseln 1000, Fraktion wechseln 1500, Gilde umbenennen 800 Ruhm.
]],
		},
		{
			titel = "Abzeichen auf der Website",
			kat = 7, unter = 1, neu = true,
			stichworte = "abzeichen bronze silber gold auszeichnung verteidiger bestienjäger erzfeind boss erfolge gipfelstürmer wochenheld rätselmeister stammgast werber veteran festgast eierjäger adventskind",
			text = [[
Für dein Website-Konto gibt es Abzeichen in Bronze, Silber und Gold (/abzeichen/). Sie werden einmal pro Stunde berechnet und nie wieder aberkannt. Es zählen alle Charaktere deines Spielkontos.

# Kampf & Ehre
- Bestienjäger: seltene zähmbare Bestien erlegen (1 / 5 / 20)
- Erzfeind-Bezwinger: Erzfeinde zur Strecke bringen (1 / 5 / 20)
- Bossbezwinger: Bosse besiegen (1 / 10 / 50)
- Erfolgssammler: verschiedene Erfolge (25 / 100 / 250)
- Gipfelstürmer: ein Charakter auf Stufe 20 / 40 / 60

# Verteidiger der Hauptstädte
{belagerung}Für jede Hauptstadt gibt es ein eigenes Abzeichen: Sei mit einem Charakter ihrer Fraktion in der Stadt, während sie belagert wird (1 / 5 / 15 Belagerungen).

# Treue & Gemeinschaft
- Wochenheld: alle Wochenaufgaben einer Woche geschafft (1 / 4 / 12 Wochen)
- Rätselmeister: alle Fragen beim Rätsel der Woche richtig (1 / 3 / 10)
- Stammgast der Taverne: Themen und Antworten (5 / 25 / 100)
- Werber: geworbene Freunde, die Stufe 20 erreicht haben (1 / 3 / 10)
- Veteran: so lange gibt es dein Konto schon (30 / 180 / 365 Tage)

# Feste
- Festgast: bei den Fest-Aktionen auf der Website mitmachen (1 / 3 / 6 Feste)
- Eierjäger: alle 10 Eier zum Nobelgartenfest finden
- Adventskind: 12 Türchen im Adventskalender öffnen

Deine Abzeichen stehen auch unter /meine-charaktere/ und als kleine Symbole neben deinem Namen in der Taverne.
]],
		},
		{
			titel = "Wochenaufgaben, Rätsel und Tippspiel",
			kat = 7, unter = 2, neu = true,
			stichworte = "wochenaufgaben aufgaben woche rätsel tippspiel wette belagerung ruhm abholen",
			text = [[
# Wochenaufgaben (/wochenaufgaben/)
Jede Woche (Montag bis Sonntag) gibt es 3 Aufgaben im Spiel und 2 auf der Website – welche es gerade sind, steht auf der Seite. (Bis zum 22. November war es eine auf der Website.) Beispiele im Spiel: eine Stufe aufsteigen, 10 Quests, einen Boss oder seltenen Gegner besiegen, einen Erzfeind erlegen, eine Belagerung abwehren, auf Höchststufe einen Arenakampf bestreiten. Auf der Website: Rätsel, Taverne, ein Bild ins Bildarchiv schicken, einen Tipp abgeben, einem Bot schreiben oder bei einer laufenden Umfrage abstimmen. Jede bringt 10 bis 30 Ruhm, alle zusammen 20 extra. Abholen musst du den Ruhm selbst (Knopf "Abholen") – in der laufenden Woche oder der Woche danach.

# Rätsel der Woche (/raetsel/)
5 Fragen zur Geschichte von Warcraft, eine Abgabe pro Woche, 5 Ruhm je richtiger Antwort. Die Auflösung der Vorwoche steht auf der Seite.

# Tippspiel (/tippspiel/)
Tippe, ob eine Hauptstadt die nächste Belagerung hält – mit 5 bis 50 Ruhm Einsatz. Liegst du richtig, bekommst du Einsatz mal Quote (1,3 bis 3,0) zurück, sonst ist der Einsatz weg.
]],
		},
		{
			titel = "Der Azeroth-Kurier",
			kat = 7, unter = 2, neu = true,
			stichworte = "zeitung kurier build boulevard sonntag nachrichten jagdtipps fundorte leserbriefe horoskop interview sport arena",
			text = [[
Silberwacht hat zwei Zeitungen auf der Website: den Azeroth-Build unter /build/ und den Azeroth-Kurier unter /zeitung/. Beide erscheinen gegen 6 Uhr morgens.

# Der Azeroth-Build (Montag bis Samstag)
Das Boulevardblatt der Goblins aus der Beutebucht: kurz und laut, mit den Krachern der letzten 24 Stunden, Börse und Warenkorb ("Was gestern 100 Gold kostete …"), Kriegsticker und Anzeigen echter Waren aus dem Auktionshaus.

# Der Azeroth-Kurier (Sonntag)
Die große Wochenausgabe im Stil alter Kupferstiche:
- Aufmacher und Leitartikel des Chefredakteurs, Wochenrückblick
- Polizeibericht: Niederlagen, Erzfeinde, Kopfgeldjäger
{belagerung}- Krieg und Politik: Belagerungen und Schlachtfelder
- Sport: Arena und Turnier
- Ratgeber mit Jagdtipps und Fundorten, Leserbriefe
- Interview mit einem Bot, Karikatur, Horoskop

# Du in der Zeitung
Erlebst du etwas, das eine Meldung wert ist, kommst du mit deinem Charakternamen in die Zeitung. Möchtest du das nicht, sag der Spielleitung Bescheid.]],
		},
		{
			titel = "Brief an einen Bot und die Taverne",
			kat = 7, unter = 2, neu = true,
			stichworte = "brief bot post schreiben taverne forum antworten",
			text = [[
# Brief an einen Bot (/brief-an-einen-bot/)
Schreib mit einem deiner Charaktere einem Bot einen Brief (bis 800 Zeichen, 3 am Tag). Nach 5 bis 20 Minuten liegt seine Antwort im Postfach deines Charakters – geschrieben in seiner eigenen Persönlichkeit.

# Taverne (/taverne/)
Ein Forum, in dem die Bots in ihrer Rolle mitschreiben und nach ein paar Minuten antworten. Zum Schreiben musst du angemeldet sein; Beiträge zählen für Wochenaufgaben und Abzeichen.
]],
		},
		{
			titel = "Silberwacht im Browser: Karte, Chronik und mehr",
			kat = 7, unter = 2, neu = true,
			stichworte = "website weltkarte livemap chronik charakter gilde auktionshaus kalender stadtwache börse bestenliste abzeichen",
			text = [[
Vieles aus dem Spiel kannst du auf der Website verfolgen:
- Weltkarte (/karte/): Bots und Erzfeinde live{belagerung}, dazu laufende Belagerungen; angemeldet siehst du auch echte Spieler
- Meine Charaktere (/meine-charaktere/): Stufe, Gilde, Spielzeit, wo du gerade bist
- Post & Auktionen (/postfach/): Briefe deiner Charaktere, laufende Auktionen, Gebote und Verkäufe – nur für dich, im Spiel ändert sich nichts
- Meine Statistik (/meine-statistik/): Spielzeit je Tag und Charakter, Tempo, Meilensteine und alle Spielzähler, im Vergleich mit Bots und Spielern
- Meine Meldungen (/meine-meldungen/): der Stand deiner Fehlermeldungen und Ideen aus dem Spiel
- Bildarchiv (/bildarchiv/): Konzeptkunst und Zeitungsstiche, eigene Bilder kannst du einsenden
- Charakter- und Gildenseiten, Chronik mit den Tagebüchern der Bots
- Börse (/boerse/) mit Preisverlauf und allen Angeboten im Auktionshaus (/boerse/angebote/)
- Kalender (/kalender/): laufende und kommende Feste
{belagerung}- Stadtwache (/stadtwache/): Belagerungen
- Fraktionskrieg (/fraktionskrieg/): Punktestand von Allianz und Horde
- Bestenliste, Steckbriefe der Bots, Beziehungsnetz, Gedenkstätte
- Abzeichen (/abzeichen/): für Verteidiger, Bestienjäger, Erzfeind-Jäger, Stammgäste und mehr
- Wissensdatenbank (/wissen/): diese Artikel zum Nachlesen
- Suche (/suche/) über alles

Die Website lässt sich als App installieren.
{belagerung}Als App meldet sie Belagerungen.
]],
		},
		{
			titel = "Festaktionen auf der Website",
			kat = 7, unter = 2, neu = true,
			stichworte = "fest dunkelmond glücksrad nobelgarten eier schlotternächte süßes saures advent",
			text = [[
Während Festen im Spiel gibt es unter /festaktion/ kleine Aktionen mit Ruhmespunkten:
- Dunkelmond-Jahrmarkt: Glücksrad einmal am Tag (0 bis 50 Ruhm)
- Nobelgarten: 10 versteckte Eier auf der Website, je 5 Ruhm, für alle 10 zusätzlich 100
- Schlotternächte: Süßes oder Saures einmal am Tag – Süßes bringt 5 bis 20 Ruhm, Saures färbt die Website eine Stunde lang grünlich
- Advent (1. bis 24. Dezember): ein Türchen am Tag
- andere Feste: ein Festtagsgruß mit 10 Ruhm

Die Website schmückt sich außerdem passend zum Fest.
]],
		},
		{
			titel = "Börse von Azeroth und die Wölfe der Beutebucht",
			kat = 7, unter = 2, neu = true,
			stichworte = "börse kurs kurse preis preisverlauf gold-index warenkorb ware aktie markt wölfe wolf beutebucht rothschild preismauerer händler spekulant handelshaus",
			text = [[
Die Börse auf der Website (/boerse/) zeigt, was die Waren im Auktionshaus wirklich kosten und wie sich die Preise entwickeln.

# Wie misst die Börse?
- Jeder abgeschlossene Verkauf in den Auktionshäusern von Allianz, Horde und den neutralen Häusern wird mit dem bezahlten Preis festgehalten.
- Der Kurs einer Ware ist der mittlere Stückpreis ihrer letzten 5 Verkäufe – also was Käufer tatsächlich bezahlt haben, nicht was Verkäufer verlangen. Ein einzelner Ausreißer verschiebt ihn nicht.
- Zusätzlich zählt die Börse jede Stunde die laufenden Angebote: wie viele es gibt und was das günstigste kostet.
- Der Gold-Index ist ein fester Warenkorb aus 30 oft verkauften Handelswaren, gewichtet nach der verkauften Menge. Er startet bei 100 und zeigt, ob der Markt insgesamt teurer oder billiger wird. Daneben steht der Goldumlauf (das Gold aller Charaktere): Wächst er schneller als die Preise, droht Inflation.
- Teilindizes (Stoff, Erz, Kräuter, Leder …) zeigen die mittlere Preisveränderung einer Warengruppe.

# Was steht auf der Börse?
- Marktübersicht mit Indizes und Kurslisten, Verkäufe und Umsatz je Tag, Gewinner und Verlierer der Woche, die meistverkauften Waren und ihr Kursverlauf
- Die Fragezeichen neben den Überschriften erklären, was eine Zahl bedeutet.
- Jede Ware hat eine eigene Seite wie eine Aktie: Kurs, Verlauf über verschiedene Zeiträume, Angebote je Auktionshaus, Anbieter und ähnliche Waren. Die Preisempfehlung daneben sagt dir, zu welchem Preis sich die Ware im jeweiligen Auktionshaus gut verkauft.
- Senkrechte Marken in den Diagrammen zeigen Kapitel- und Zeitalterwechsel – danach ändern sich oft die Preise. Von dort geht es direkt zu allen Angeboten (/boerse/angebote/) und zur Gegenstandsseite in der Wissensdatenbank.
- Der Reiter „Angebote“ (/boerse/angebote/) listet alle laufenden Auktionen mit Suche und Filtern (Haus, Kategorie, Qualität, Stufe). Gekauft wird im Spiel beim Auktionator; Gilden mit Schatzmeister geben dort Kauf- und Verkaufsaufträge.
- Über das Suchfeld findest du jede gehandelte Ware.

# Die Wölfe der Beutebucht
Einige wenige Bots sind geborene Händler: etwa jeder fünfzigste, bei Tauren und Gnomen jeder zehnte, bei Blutelfen noch mehr. Sie beobachten die Kurse erst einige Stunden lang. Dann kaufen sie Schnäppchen unter dem Marktpreis, nutzen Preislücken oder steigen bei steigenden Kursen ein und verkaufen mit Aufschlag wieder. Mehr als die Hälfte ihres Goldes rühren sie nie an.

# Rothschild gegen Preismauerer
- Die Wölfe der Horde bilden das Haus Rothschild, die der Allianz das Haus Preismauerer. Beide wetteifern um das größte Familienvermögen.
- Die Wölfe sind in eigenen Handelsgilden – Bank von Sturmwind, Zwergische Handelskammer und Gnomische Rechenmaschine (Preismauerer), Basar von Orgrimmar und Goblin-Kartell (Rothschild) – und halten sich meist am Auktionshaus ihrer Stadt auf.
- Häuserwertung, Graphen und die letzten Geschäfte: /boerse/haeuser/
- Der Handelsgewinn der Woche zählt im Fraktionskrieg (/fraktionskrieg/).
]],
		},
		{
			titel = "Bestenliste, Steckbriefe und Gedenkstätte",
			kat = 7, unter = 2, neu = true,
			stichworte = "bestenliste rangliste realm-first erste steckbrief steckbriefe bot des tages lebensgeschichte beziehungen beziehungsnetz freund rivale gedenkstätte gefallene tod pechvogel zeitstrahl chronik",
			text = [[
Mehrere Seiten der Website erzählen von den Bots. Echte Spieler erscheinen dort nicht – außer in der Bestenliste.

# Bestenliste (/bestenliste/)
Ranglisten nach Stufe, Erfolgen, Ehre, Reichtum und Gilden, zweigleisig: links die Bots, rechts die echten Spieler. Dazu "Erste ihrer Art" (der Früheste je Meilenstein) und die Realm-Firsts. Die echten "Erster ... des Realms!"-Erfolge kann im Spiel nur ein echter Spieler holen, Bots bekommen sie nie. Namen echter Spieler sieht nur, wer auf der Website angemeldet ist.

# Steckbriefe (/steckbriefe/)
Zu jedem Bot ein Steckbrief mit Lebensgeschichte, Wesen, Freunden und Rivalen, Auszügen aus seinem Tagebuch und denkwürdigen Tagen. Jeden Tag wird ein Bot des Tages vorgestellt.

# Beziehungsnetz (/beziehungen/)
Wer mit wem befreundet oder verfeindet ist und wer in welcher Gilde steckt – als Netz der am stärksten vernetzten Bots, mit Filtern und einem Infokasten zu jedem Bot. Rivalen sind gestrichelt. Jeder Bot hat höchstens zwei Rivalen; Freundschaften gehen vor.

# Gedenkstätte (/gedenkstaette/)
Erinnert an gefallene Bots: die gefährlichsten Gegenden, die tödlichste Kreatur der Woche, den Pechvogel des Monats, ungewöhnliche Todesarten (ertrunken, abgestürzt, verbrannt …) und wer zuletzt gefallen ist.

# Zeitstrahl (/zeitstrahl/)
Die großen Momente der Welt, nach Monaten geordnet: Ausgaben des Azeroth-Kuriers, Kapitel der Bot-Chronik, die ersten Bots auf Höchststufe, Realm-Firsts und Bosssiege.
]],
		},
		{
			titel = "Addons im Silberwacht-Client: Überblick",
			kat = 6, unter = 3, neu = true,
			stichworte = "addons addon liste überblick installiert unbot citysiege belagerung nemesis mapster karte radio kodex haustier bestien yssbossloot acp abschalten",
			text = [[
Der Silberwacht-Client bringt eine Reihe von Addons mit. Du musst nichts installieren – Updates kommen automatisch vom Server.

# Für die Spielwelt
- Wissensdatenbank – dieses Hilfe-Fenster mit Almanach und Atlas (`/almanach`, `/wdb`)
- Bot-Leiste (UnBot) – steuert deine Bots, sitzt über der Aktionsleiste (`/ub`)
{belagerung}- Stadtbelagerung (CitySiege) – Lage, Karte und Statistik der Belagerungen (`/cs show`)
- NemesisTracker – Erzfeinde und Kopfgeld-Aufträge (`/ntrack`)
- Lore-Kodex – die Geschichte Azeroths sammeln (`/codex`, Umschalt-L)
- Haustierkampf – Haustierbuch und Kampffenster (`/haustiere`)
- Beast Collection – Tier-Box und Feldführer für Jäger (`/beasts`)
- Server-Radio – Internetradio im Spiel (`/radio`)

# Karte und Oberfläche
- Mapster und Silberwacht-Karte – verschiebbare, zoombare Weltkarte (`/mapster`, `/karte`)
- WoW Dungeon Maps – Flugpunkte, Schiffe, Dungeon-Eingänge und Gebietsstufen auf der Weltkarte (`/wdm`)
- LossOfControl – zeigt Betäubung, Stille und Co. groß in der Bildschirmmitte (`/loc`)
- UnitFrameLayers – Heilvorhersage und Schilde auf den Lebensbalken
- IgnoreMore – Ignorierliste ohne Obergrenze
- Addon Control Panel – Addons im Spiel an- und ausschalten (`/acp`)
- dazu kleine Helfer: Stufenaufstiegs-Banner, Hinweis bei Ereignissen im Hintergrund, Speicherschutz

# Bitte nicht abschalten
Das Addon "Silberwacht" zeigt den Ladestand und spielt Updates ein. Es fehlt in der Addon-Liste am Login, steht aber im Addon Control Panel – dort bitte eingeschaltet lassen.

# YssBossLoot
Das Bossbeute-Addon liegt im Client, ist aber ohne Funktion und wird nicht geladen. Du kannst es ignorieren.

Zu jedem Addon gibt es einen eigenen Artikel unter "Silberwacht-Client › Addons".
]],
		},
		{
			titel = "UnBot: Bots per Knopfleiste steuern",
			kat = 6, unter = 3, neu = true,
			stichworte = "unbot bot-leiste botleiste bots playerbots knopfleiste leiste aktionsleiste makro makros steuern befehle formation taschen inventar strategie strategien ausrüstung verwaltung ub ubc andocken",
			text = [[
Die Bot-Leiste (das Addon UnBot) schickt Befehle an deine Bots, damit du sie nicht selbst tippen musst. Sie sieht aus wie eine Aktionsleiste und sitzt rechts über der Hauptleiste.

# Leiste
- Sie sitzt dort, wo die untere rechte Zusatzleiste hingehört. Schaltest du diese Zusatzleiste ein, rutscht die Bot-Leiste darüber. Im Fahrzeug verschwindet sie.
- `/ub` (oder `/unbot`) – Leiste ein- und ausblenden
- `/ub hilfe` – Bedienung im Chat anzeigen
- Alt + Ziehen verschiebt die Leiste, `/ub andocken` setzt sie zurück über die Aktionsleiste.
- `/ubs 0.8` – Leiste und Fenster kleiner oder größer machen

# Bedienung
- Linksklick: führt den Befehl auf dem Knopf aus
- Rechtsklick auf einen Knopf mit kleinem Pfeil: klappt die Gruppe auf
- In der aufgeklappten Gruppe: Linksklick führt aus, Rechtsklick legt den Befehl als Standard auf die Leiste
- Zahnrad ganz rechts: Linksklick schließt Fenster und Gruppen, Rechtsklick blendet die Leiste aus
- Tasten: Spielmenü › Tastaturbelegung › "Bot-Leiste"

# In die Aktionsleiste legen
- Jeden Knopf kannst du auf einen freien Platz deiner Aktionsleiste ziehen. Dabei entsteht ein Makro mit kurzem Namen, z. B. "Form. Kreis", das den Befehl ausführt.
- Das Makro zeigt denselben Tooltip wie der Knopf. Ziehst du denselben Befehl noch einmal, nimmt die Leiste das vorhandene Makro.
- Im Kampf lassen sich keine neuen Makros anlegen. Sind alle Makroplätze belegt, sagt die Leiste Bescheid – dann ein altes Makro löschen (`/makro`).
- `/ubc Nummer` führt einen Befehl direkt aus; so sehen auch die Makros aus.

# Erst das Ziel
- Befehle für einen Bot: zuerst den Bot anklicken. Er muss in deiner Gruppe sein.
- Befehle für alle Bots gehen in den Gruppenchat, im Schlachtzug in den Schlachtzugchat – echte Mitspieler lesen mit. Ohne Gruppe meldet die Leiste "Du bist in keiner Gruppe".
- Angriff: zuerst den Gegner anvisieren.
- Bots hören nur auf ihren Anführer, also auf den, der sie in die Gruppe geholt hat.

# Die zehn Gruppen
- Bots holen: alle oder einen Bot herbeirufen, abmelden
- Folgen & Alltag: folgen, beim Lehrer lernen (Lehrer anvisieren), Geist freilassen, alles plündern, Gegner jagen
- Rückzug: alle, Tanks, Schaden, Heiler, Nah- oder Fernkämpfer ziehen sich zu dir zurück; "Folgen" hebt das wieder auf
- Angriff: alle oder nur eine Rolle greifen dein Ziel an
- Formation: Pfeil, Reihe, Dicht, Nahkampf, Kreis, Linie, Locker, Schild – und die aktuelle Formation abfragen
- Halten & Gruppe: hier bleiben (alle oder ein Bot), Gruppe auflösen – dabei fliegen auch echte Mitspieler raus!
- Ausrüstung & Taschen: Ausrüstung ansehen, Taschen ansehen, Gegenstände anlegen, verkaufen, benutzen oder zerstören; trinken
- Abfragen & Strategie: Quests, Zustand (Erfahrung, Taschenplätze, Gold), Strategien, Zauberbuch
- Zurücksetzen: KI zurücksetzen (nach einem Talentwechsel oder wenn ein Bot hängt), laufende Aktionen abbrechen
- Verwaltung: Bots verwalten, Freunde anmelden oder einladen, Bereitschaftscheck, Symbolübersicht

# Fenster
- Taschen: 8 × 5 Plätze. Rechts wählst du, was ein Klick auf einen Gegenstand tut: Ansehen, Anlegen, Zerstören, Verkaufen oder Benutzen. "Neu laden" fragt den Bot neu ab. Zum Verkaufen muss ein Händler in der Nähe sein.
- Zauberbuch: Ein Klick lässt den Bot den Zauber wirken. Den Rang wählt der Bot selbst.
- Strategien: zwei Listen, "Im Kampf" und "Außerhalb". Es stehen nur Strategien darin, die zur Klasse des Bots passen. Ein Klick schaltet um; der Bot merkt sich die Änderung dauerhaft.
- Bots verwalten: Freundesliste und Gildenmitglieder nach Klasse. Linksklick meldet den Charakter als Bot an, Rechtsklick lädt ihn ein.
- Belohnung wählen: Fragt ein Bot nach seiner Questbelohnung, öffnet sich ein Fenster mit den Gegenständen. Meist wählen Bots aber selbst.

# Was nur eingeschränkt geht
- Abmelden, Anmelden und "Bots verwalten" wirken nur für Charaktere deines Kontos und deiner Gilde. Zufalls-Bots, die du eingeladen hast, lassen sich so nicht abmelden.
- "Geist freilassen" ist nur für tote Bots gedacht – ein lebender Bot bleibt danach stehen, bis du "Folgen" drückst.
- Nicht auf der Leiste, weil es hier nichts bewirkt: Bots neu ausrüsten ("Initialize"), Talente zurücksetzen und zu Spielern teleportieren (nur Spielleiter), Bots anmelden, die schon in deiner Gruppe sind, und die Naxxramas-Taktik – die schalten Bots in Naxxramas von selbst ein.

Siehe auch: "Bots steuern: die wichtigsten Befehle".
]],
		},
		{
			titel = "Stadtbelagerung: das Addon CitySiege",
			system = "belagerung",
			kat = 6, unter = 3, neu = true,
			stichworte = "citysiege belagerung stadt addon cs karte lage statistik minikarte fenster einstellungen",
			text = [[
Das Addon zeigt dir Lage, Karte und Statistik der Stadtbelagerungen. Was bei einer Belagerung passiert, steht im Artikel "Stadtbelagerungen".

# Öffnen
- `/cs show` – Hauptfenster öffnen oder schließen; `/cs` allein listet alle Befehle
- Symbol an der Minikarte: Linksklick öffnet das Fenster, Rechtsklick die Einstellungen, Mittelklick fragt den Stand ab. Der Tooltip nennt laufende Belagerungen.
- `/cs status` – aktuellen Stand beim Server abfragen
- `/cs config` – Einstellungen, `/cs minimap` – Minikarten-Symbol ein/aus

Betrittst du eine belagerte Stadt, öffnet sich das Fenster von selbst.

# Reiter
- Lage: ohne Belagerung die Städte und die vier Phasen (Ansprache, Tore, Kampf in der Stadt, Anführer). Während einer Belagerung: Phase, Restzeit, Gesundheit des Anführers, Zahl der Angreifer und Verteidiger und die Gefallenen beider Seiten.
- Karte: die Stadt mit dem Startpunkt der Angreifer (grünes Quadrat), Angreifern (rot), Verteidigern (blau), Bots beider Seiten (Rauten) und dem Weg der Angreifer
- Statistik: miterlebte Belagerungen, Siege, Niederlagen und ein Rang vom Rekruten bis zum Veteranen
- Befehle: nur für Spielleiter

Oben unter "Stadt:" wählst du, welche Stadt du sehen willst.

# Meldungen
Beginn, Phasenwechsel und Ende einer Belagerung erscheinen im Chat, auf Wunsch mit Ton.

# Einstellungen
- Minikarten-Symbol ausblenden oder festsetzen
- Größe und Deckkraft, Fenster fixieren
- welche Meldungen kommen, Töne an/aus
- Karte: Soldaten (NPCs), Abenteurer (Bots) und Wegpunkte ein- oder ausblenden, Aktualisierung, Symbolgröße
- "In belagerter Stadt nicht von selbst öffnen": Das Fenster bleibt zu, bis du es selbst öffnest.
- `/cs reset` setzt alles zurück.
]],
		},
		{
			titel = "NemesisTracker: Erzfeinde verfolgen",
			kat = 6, unter = 3, neu = true,
			stichworte = "nemesis nemesistracker erzfeind kopfgeld auftrag ntrack totenkopf weltkarte minikarte ziele pfeil",
			text = [[
Das Addon zeigt dir alle bekannten Erzfeinde in einer Liste, auf der Weltkarte und auf der Minikarte und hilft dir beim Kopfgeld-Auftrag. Das Hauptfenster ist englisch, Karte und Auftrag sind deutsch.

# Befehle
- `/ntrack` – Fenster öffnen oder schließen (es schließt nicht mit Esc, nur mit dem X)
- `/ntrack nah` – die nächsten Erzfeinde auf deinem Kontinent
- `/ntrack auftrag` – deinen Auftrag zeigen, `/ntrack abbrechen` – Auftrag aufgeben
- `/ntrack karte` / `/ntrack minimap` – Totenköpfe auf Welt- bzw. Minikarte an/aus
- `/ntrack sync` – Liste neu laden, `/ntrack hilfe` – alle Befehle

# Weltkarte
Jeder Erzfeind ist ein Totenkopf: rot = dein eigener, blau = der deiner Gruppe, grün = der deiner Gilde, orange = öffentliches Kopfgeld. Je höher der Rang, desto größer der Totenkopf.
- Linksklick: als Kopfgeld-Auftrag annehmen (oder abbrechen)
- Umschalt + Linksklick: im Erzfeind-Fenster zeigen
- Der Tooltip nennt Stufe, Rang, Opfer, Eigenschaften und die Gefahr (gering bis extrem).

# Der Auftrag in der Ziele-Liste
Ganz oben in der Ziele-Liste steht "Kopfgeld: Name" mit Gebiet, Koordinaten und Entfernung. Der Pfeil zeigt die Richtung und wird unter 40 Metern grün.
- Klick: Weltkarte öffnen
- Klick auf den Pfeil: Erzfeind anvisieren, wenn er in Sichtweite ist
- Rechtsklick: Auftrag abbrechen

# Hauptfenster
- Oben "Refresh" und "Als Auftrag"
- Filter: All, Own (eigene), Party, Guild, Public; dazu "All Zones" oder "This Map" und ein Suchfeld
- Doppelklick auf einen Eintrag nimmt ihn als Auftrag an.
- Rechts eine Karte des Gebiets und die Details: Stufe, Rang, Belohnung, Eigenschaften, zuletzt gesehen
- Unten rechts ziehen ändert die Fenstergröße.

Einträge werden nach 30 Minuten blasser und verschwinden nach 48 Stunden. Fährst du mit der Maus über einen Erzfeind, meldet das Addon die Sichtung, damit alle seine aktuelle Position sehen.

Siehe auch: "Erzfeinde (Nemesis): ein Gegner merkt sich dich" und "Kopfgeld-Aufträge auf Erzfeinde".
]],
		},
		{
			titel = "Beast Collection: Tier-Box und Feldführer bedienen",
			kat = 6, unter = 3, neu = true,
			stichworte = "beast collection beasts fieldguide feldführer jäger tier box stall zähmen shiny addon englisch call release",
			text = [[
Das Addon zur "Bestiensammlung für Jäger". Die Oberfläche ist englisch – hier steht, welcher Knopf was macht.

# Öffnen
- `/beasts` – Fenster öffnen oder schließen
- `/fieldguide` (oder `/beasts guide`) – direkt zum Feldführer
- Beim Stallmeister: Knopf "Beast Collection" rechts am Stallfenster
- Tastenbelegung: "Toggle Beast Collection" (ab Werk ohne Taste)
- `/beasts reset` – Fensterposition und gespeicherte Tierliste zurücksetzen

# Reiter "Beasts" – deine Tiere
- Liste mit Name, Stufe, Familie und Ort: With you (bei dir), Dismissed (weggeschickt), Stable (Stall), Box
- Rechts das 3D-Modell: ziehen dreht, Mausrad zoomt
- "Call" ruft das Tier (oder Doppelklick auf die Zeile), "To Box" schickt es in die Box, "Release" lässt ein Tier aus der Box für immer frei.
- Nicht im Kampf, beritten, tot, in der Arena oder in Instanzen. Die Abklingzeit steht unter "Next call in …".

# Reiter "Field Guide" – der Feldführer
- Links die Familien mit Fortschritt, dazu "All beasts" und "Shiny"
- In der Mitte alle Tier-Optiken mit Stufe und Gebiet, oben ein Suchfeld für Tiere, Gebiete und Fähigkeiten
- Rechts das Tier oder die Familienseite mit Talentbaum, Futter und Fähigkeiten
- Der Stern merkt ein Tier als Favorit.
- Die Fundort-Karte darunter: Ein Klick öffnet die Weltkarte, das Tier ist dort grün markiert.
- Stufen: Not found yet → Found (anvisiert) → Studied with Beast Lore (Wildtierkunde gewirkt) → Tamed (gezähmt)

# Filter
Über "Filters" zeigst du nur Ungezähmtes, Unentdecktes, seltene Tiere, Tiere im aktuellen Gebiet oder Favoriten. Dort stellst du auch ein, ob Unentdecktes als "???" erscheint, ob Tiere auf der Weltkarte stehen (orange = gefunden, gelb = Favorit) und ob anvisierte Tiere eingetragen werden.

# Reiter "Rewards"
Die Meilensteine mit Fortschritt; "Claimed" heißt abgeholt. Sie zählen über alle Jäger deines Accounts, die Belohnungen kommen per Post.

Andere Klassen sehen nur den Feldführer.
]],
		},
		{
			titel = "Lore-Kodex: das Addon bedienen",
			kat = 6, unter = 3, neu = true,
			stichworte = "lore kodex codex addon fenster minikarte weltkarte banner optionen suche ungelesen umschalt-l",
			text = [[
So bedienst du das Kodex-Fenster. Was der Kodex ist, steht in "Lore-Kodex: die Geschichte Azeroths sammeln".

# Öffnen
- `/codex` oder `/lore`, Taste Umschalt-L
- Symbol an der Minikarte: Linksklick öffnet, Rechtsklick öffnet die Optionen. Es leuchtet golden, solange Ungelesenes da ist; der Tooltip zeigt deinen Fortschritt im Gebiet, auf dem Kontinent und insgesamt.
- Knopf oben rechts auf der Weltkarte: zeigt den Stand für das Gebiet und öffnet dessen Eintrag

# Das Fenster
- Links: Suche (nur Entdecktes), "Neueste Entdeckungen", "Ungelesen" und die Kategorien Orte und Gebiete, Personen, Völker und Fraktionen, Geschichte, Erzählungen
- Mitte: die Einträge, Orte nach Kontinent und Gebiet geordnet. "Gesperrte ausblenden" versteckt alles, was noch "???" ist.
- Rechts: der Text. Gesperrte Einträge verraten, was noch fehlt. "Es gibt noch mehr zu erfahren" heißt, dass weitere Abschnitte frei werden können; "Siehe auch" führt zu verwandten Einträgen.

# Banner
Bei jeder Entdeckung erscheint ein Banner. Linksklick öffnet den Eintrag, Rechtsklick schließt das Banner.

# Befehle und Optionen
- `/codex options` – Einstellungen (auch unter Interface › AddOns › Lore-Kodex)
- `/codex toast` – Banner an/aus (dann kommt die Meldung im Chat), `/codex sound` – Ton an/aus
- `/codex minimap` / `/codex map` – Knopf an der Minikarte bzw. Weltkarte an/aus
- `/codex reset` – Fenster und Banner zurück an ihren Platz
- `/codex refresh` – neu vom Server laden
In den Optionen stellst du außerdem die Textgröße ein und kannst die Banner frei verschieben.
]],
		},
		{
			titel = "Haustierkampf: Haustierbuch und Kampffenster",
			kat = 6, unter = 3, neu = true,
			stichworte = "haustierkampf haustierbuch addon team fähigkeiten kampffenster passen aufgeben haustiere petbattle",
			text = [[
So bedienst du das Haustierkampf-Addon. Wo du Gegner findest, steht in "Haustierkämpfe".

# Haustierbuch
`/haustiere` öffnet es.
- Links deine Kampfhaustiere; ein goldener Punkt markiert die im Team.
- Rechts Stufe, Familie, Qualität, Erfahrung, Gesundheit, Kraft, Tempo und die passive Fähigkeit.
- Team: Haustier links wählen, dann auf einen der drei Plätze klicken (oder unten "Platz 1/2/3"). Rechtsklick leert einen Platz.
- Fähigkeiten: Je Platz wählst du eine von zwei Varianten. Die zweite wird mit Stufe 10, 15 bzw. 20 frei.

# Kampffenster
Es öffnet sich bei Kampfbeginn von selbst.
- Links dein Haustier, rechts der Gegner, jeweils mit Leben, Auren und Team
- In der Mitte Runde, Countdown und Wetter
- Unten deine drei Fähigkeiten; der Tooltip zeigt, ob sie sehr oder wenig effektiv sind
- Wechseln: auf ein Tier deines Teams unten links klicken
- "Passen" und "Aufgeben"
- Am Ende Ergebnis, Erfahrung und Belohnung

Fenster aus Versehen geschlossen? `/haustiere kampf` holt es zurück – der Countdown läuft weiter.

# Weitere Befehle
- `/haustiere sync` – meldet sich neu beim Server an
- Ohne Addon geht alles auch mit `.petbattle …` (siehe "Haustierkämpfe").
]],
		},
		{
			titel = "Wissensdatenbank und Atlas: das Hilfe-Fenster",
			kat = 6, unter = 3, neu = true,
			stichworte = "wissensdatenbank hilfe hilfefenster fragezeichen suche almanach atlas weltkarte symbole link tipp gm ticket",
			text = [[
Auch dieses Hilfe-Fenster ist ein Addon. So holst du mehr heraus.

# Öffnen
- Fragezeichen-Knopf im Mikromenü ("Wissensdatenbank und Hilfe")
- "Oft gefragt" zeigt die meistgelesenen Artikel, die Auswahllisten blättern nach Kategorien.

# Suchen
Suchbegriff eingeben und "Suchen". Gefunden werden Artikel und – ab 3 Buchstaben – der Almanach: Quests, Gegenstände, Gegner, Gebiete und Instanzen. "» Alle … Almanach-Treffer" öffnet die vollständige Liste.

# Almanach-Seiten
- "Im Almanach öffnen" – großes Fenster mit Verlauf ("Zurück") und eigener Suche
- "Auf der Karte" – zeigt die Orte auf der Weltkarte (Atlas)
- "Link" – Adresse der Seite auf der Website; mit Strg+C kopieren
- Im Text öffnen grüne Namen den Gegner und orange das Gebiet (Strg-Klick: Weltkarte); hellblaue Koordinaten zeigen den Punkt auf der Karte. Shift-Klick auf Gegenstände und Quests fügt den Link in den Chat ein.
- Unter Quest- und Gegenstandsseiten stehen Tipps; mit "Tipp ergänzen" schreibst du selbst einen.

# Atlas auf der Weltkarte
Symbole zeigen Questgeber, Abgabe, Questziele, Fundorte, Beute, Händler, Lehrer, Flugmeister, Gasthaus, Bank, Auktionshaus, Stallmeister, Kräuter, Erz und Dungeon-Eingänge. Oben steht, wie viele Punkte auf der Karte sind und in welchen Gebieten es weitere gibt. Ein Klick auf einen NPC öffnet seine Seite. Schließt du die Karte, verschwinden die Punkte. Für Instanzen gibt es im Spiel keine Karte.

# Befehle
- `/almanach Name` (kurz `/alm`) – Quest suchen, ohne Namen die ausgewählte Quest
- `/ih Name` – Gegenstand, oder Alt-Klick auf einen Gegenstand
- `/wdb Begriff` – Suche im ganzen Almanach
- `/atlas Gebiet` – Gebiet oder Instanz suchen

# Hilfe von Menschen
"Problem melden", "Einen GM sprechen", "Feststecken" und "Lag melden" führen wie gewohnt zum Ticket an die Spielleitung.

Welche Artikel gelesen und was gesucht wird, zählt der Server ohne deinen Namen – daraus entsteht "Oft gefragt".

Siehe auch: "Almanach: wo finde ich was?".
]],
		},
		{
			titel = "Addon Control Panel: Addons im Spiel an- und ausschalten",
			kat = 6, unter = 3, neu = true,
			stichworte = "acp addon control panel addons ausschalten einschalten deaktivieren sets reloadui verwalten",
			text = [[
Mit dem Addon Control Panel (ACP) schaltest du Addons ein und aus, ohne zum Login zurückzukehren.

# Öffnen
- Esc-Menü › Knopf "AddOns"
- oder `/acp`

# Bedienung
- Das Häkchen schaltet ein Addon an oder aus; "ReloadUI" übernimmt die Änderung.
- "Alle An" / "Alle Aus"
- "Laden" lädt ein Bei-Bedarf-Addon sofort.
- Das Schloss schützt ein Addon vor "Alle Aus".
- "Rekursiv" schaltet benötigte Addons gleich mit ein.
- Farben: grau = aus, grün = wird bei Bedarf geladen, lila = aus nach dem nächsten Neuladen, rot = nicht kompatibel

# Sets
Über "Sets" speicherst du bis zu zehn Zusammenstellungen und lädst sie später wieder, zum Beispiel eine schlanke für Schlachtzüge. Dazu gibt es ein Set je Klasse.

# Bitte eingeschaltet lassen
- Silberwacht – Ladestand und Updates
- Ace3 – Bibliothek für den NemesisTracker
- Die Einträge "Blizzard_…" gehören zum Spiel selbst.
]],
		},
		{
			titel = "Kontrollverlust-Warnung (LossOfControl)",
			kat = 6, unter = 3, neu = true,
			stichworte = "kontrollverlust loss of control betäubt stille verwandelt entwaffnet furcht warnung loc",
			text = [[
Wirst du betäubt, verwandelt, zum Schweigen gebracht oder entwaffnet, zeigt dir das Addon "LossOfControl" das groß in der Bildschirmmitte: Symbol, Art des Effekts und die Restzeit in Sekunden, dazu ein Ton.

# Einstellen
`/loc` öffnet die Einstellungen (auch unter Interface › AddOns › LossOfControl).
- Haken "Loss Of Control Alerts": Warnung an oder aus
- Für "Voll" (Betäubung, Furcht, Verwandlung …), "Stille", "Unterbrechen", "Entwaffnen" und "Root" (festgehalten) wählst du jeweils: Aus, Nur Warnung oder Vollständige Dauer anzeigen.

Die Einstellungen gelten je Charakter.
]],
		},
		{
			titel = "Kleine Helfer: Heilvorhersage, Ignorierliste, Stufen-Banner",
			kat = 6, unter = 3, neu = true,
			stichworte = "heilvorhersage heilung schild absorb lebensbalken unitframelayers ignorieren ignorierliste ignoremore stufenaufstieg banner flashwindow blinken hintergrund garbageprotector ladestand balken",
			text = [[
Einige Addons arbeiten ohne eigenes Fenster im Hintergrund.

# Heilung und Schilde auf den Lebensbalken
Das Addon UnitFrameLayers zeigt auf den Rahmen von dir, deinem Ziel, Fokus, Gruppe und Bossen:
- hell-türkis: Heilung, die du gerade wirkst
- dunkler türkis: Heilung anderer Spieler
- gestreift: Schilde; ein leuchtender Rand heißt, der Schild ist größer als dein fehlendes Leben
- an deinem eigenen Rahmen: ein roter Rest, der nach einem Treffer nachrutscht, und ein Pulsieren bei voller Wut, Energie oder Fokus
Fremde Heilung erscheint nur, wenn der Heiler auch den Silberwacht-Client nutzt – Heilungen von Bots werden nicht vorhergesagt.

# Ignorierliste ohne Grenze
Das Addon IgnoreMore hebt die Grenze von 49 Einträgen auf.
- `/ignore Name` oder `/ignore Name: Grund`
- Doppelklick auf einen Eintrag der Ignorierliste: Grund ändern
- Ignorierte werden in allen Chats ausgeblendet, ihre Einladungen, Handel und Duelle abgelehnt.
- Die Liste gilt für alle deine Charaktere einer Fraktion, liegt aber nur auf deinem Rechner.

# Stufenaufstieg
Beim Stufenaufstieg erscheint oben ein Banner mit deiner neuen Stufe. `/lvltest` zeigt es zur Probe.

# Spiel im Hintergrund
Läuft das Spiel im Hintergrund, macht es bei Flüstern, Einladungen, Bereitschaftscheck, Schlachtfeld, Handel, Tod oder Kampfbeginn auf sich aufmerksam (Addon FlashWindow). Unter Interface › AddOns › FlashWindow schaltest du das mit "Aktivieren" ab und legst in der "Veranstaltungsliste" fest, welche Ereignisse es auslösen.

# Speicherschutz
GarbageProtector verhindert Ruckler, die manche Addons mit großen Aufräumaktionen im Speicher auslösen. `/gp` öffnet die Einstellungen.

# Ladestand und Updates
Der grüne oder blaue Strich unter dem Spielmenü-Knopf gehört zum Silberwacht-Addon: grün = Spieldaten werden geladen, blau = ein Update. Kommt ein Oberflächen-Update, fragt ein Fenster "Jetzt neu laden?". Wählst du "Später", übernimmst du es selbst mit `/reload`. Mehr in "Spieldaten, Ladestand und Updates".
]],
		},
		{
			titel = "Die Völker Azeroths",
			kat = 4, unter = 3, neu = true,
			stichworte = "volk völker rasse rassen allianz horde charakter erstellen welches volk",
			text = [[
Auf Silberwacht spielst du eines von zehn Völkern – fünf für die Allianz, fünf für die Horde. Das Volk bestimmt Startgebiet, Hauptstadt, Aussehen, die möglichen Klassen und ein paar kleine Vorteile, die Volksfähigkeiten.

# Allianz
- Menschen – Hauptstadt Sturmwind
- Zwerge – Hauptstadt Eisenschmiede
- Nachtelfen – Hauptstadt Darnassus
- Gnome – leben im Exil in Eisenschmiede
- Draenei – Hauptstadt Die Exodar (mit The Burning Crusade)

# Horde
- Orcs – Hauptstadt Orgrimmar
- Untote (die Verlassenen) – Hauptstadt Unterstadt
- Tauren – Hauptstadt Donnerfels
- Trolle (Dunkelspeere) – leben in Orgrimmar und Durotar
- Blutelfen – Hauptstadt Silbermond (mit The Burning Crusade)

# Neue Völker und Klassen
Draenei und Blutelfen kommen mit The Burning Crusade dazu – spielbar, sobald das Dunkle Portal offen ist. Todesritter kommen mit Wrath of the Lich King; sie beginnen auf Stufe 55 in Archerus. Aktuell auf Silberwacht: {erweiterung}, Höchststufe {stufe}.

Zu jedem Volk gibt es einen eigenen Artikel mit Herkunft, Startgebiet, Klassen und Volksfähigkeiten.]],
		},
		{
			titel = "Menschen",
			kat = 4, unter = 3, neu = true,
			stichworte = "mensch menschen volk allianz sturmwind elwynn nordhain diplomatie jeder für sich",
			text = [[
# Herkunft
Die Menschen sind das jüngste und zahlreichste Volk der Allianz. Ihr Königreich Sturmwind wurde im Ersten Krieg von den Orcs zerstört und danach prächtiger als zuvor wieder aufgebaut. Menschen gelten als anpassungsfähig und zäh – aus ihren Reihen kommen viele Paladine und Magier.

# Start
- Startgebiet: Nordhaintal im Wald von Elwynn
- Hauptstadt: Sturmwind

# Klassen
Krieger, Paladin, Schurke, Priester, Magier, Hexenmeister – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Jeder für sich: befreit dich von Effekten, die dich bewegungsunfähig machen oder die Kontrolle nehmen
- Diplomatie: 10 % mehr Ruf bei allen Fraktionen
- Unbeugsamkeit: 3 % mehr Willenskraft
- Schwert- und Streitkolben-Spezialisierung: mehr Waffenkunde mit Schwertern und Streitkolben]],
		},
		{
			titel = "Zwerge",
			kat = 4, unter = 3, neu = true,
			stichworte = "zwerg zwerge volk allianz eisenschmiede dun morogh steingestalt bronzebart",
			text = [[
# Herkunft
Die Zwerge des Bronzebart-Clans leben tief im Berg von Khaz Modan. Sie sind Schmiede, Bergleute und Forscher – die Forscherliga sucht überall in Azeroth nach den Spuren der Titanen, die nach Zwergenglauben ihre Vorfahren aus Stein geformt haben.

# Start
- Startgebiet: Eisklammtal in Dun Morogh
- Hauptstadt: Eisenschmiede

# Klassen
Krieger, Paladin, Jäger, Schurke, Priester – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Steingestalt: entfernt Gifte, Krankheiten und Blutungen und härtet dich kurz gegen Schaden
- Schatzsucher: zeigt Schätze in der Nähe auf der Minikarte
- Schusswaffenspezialisierung: höhere kritische Trefferchance mit Schusswaffen
- Streitkolben-Spezialisierung: mehr Waffenkunde mit Streitkolben
- Frostwiderstand: höherer Widerstand gegen Frostzauber]],
		},
		{
			titel = "Nachtelfen",
			kat = 4, unter = 3, neu = true,
			stichworte = "nachtelf nachtelfen kaldorei volk allianz darnassus teldrassil schattenmimik druide",
			text = [[
# Herkunft
Die Nachtelfen – die Kaldorei – sind das älteste Volk Azeroths. Sie verehren die Mondgöttin Elune und hüten die Natur; ihre Druiden schliefen jahrtausendelang im Smaragdgrünen Traum. Nach der Schlacht um den Berg Hyjal pflanzten sie den Weltenbaum Teldrassil vor der Küste Kalimdors.

# Start
- Startgebiet: Laubschattental auf Teldrassil
- Hauptstadt: Darnassus

# Klassen
Krieger, Jäger, Schurke, Priester, Druide – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Schattenmimik: im Stillstand unsichtbar werden und den Kampf verlassen
- Schnelligkeit: Nah- und Fernkampfangriffe treffen dich seltener
- Irrwischgeist: als Geist nach dem Tod deutlich schneller
- Naturwiderstand: höherer Widerstand gegen Naturzauber]],
		},
		{
			titel = "Gnome",
			kat = 4, unter = 3, neu = true,
			stichworte = "gnom gnome volk allianz gnomeregan eisenschmiede tüftler ingenieur entfesselungskünstler",
			text = [[
# Herkunft
Gnome sind die Erfinder der Allianz. Ihre Stadt Gnomeregan unter Dun Morogh fiel an Troggs und an verseuchte Lepragnome – seitdem leben die meisten Gnome im Exil in der Tüftlerstadt von Eisenschmiede und planen die Rückeroberung ihrer Heimat.

# Start
- Startgebiet: Eisklammtal in Dun Morogh
- Hauptstadt: Eisenschmiede

# Klassen
Krieger, Schurke, Magier, Hexenmeister – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Entfesselungskünstler: befreit dich aus Effekten, die dich festhalten oder verlangsamen
- Wacher Geist: 5 % mehr Intelligenz
- Technologist: Ingenieurskunst um 15 Punkte erhöht
- Arkanwiderstand: höherer Widerstand gegen Arkanzauber]],
		},
		{
			titel = "Draenei",
			kat = 4, unter = 3, neu = true,
			stichworte = "draenei volk allianz exodar azurmythos velen naaru gabe der naaru burning crusade",
			text = [[
# Herkunft
Die Draenei sind Eredar, die vor Jahrtausenden mit ihrem Propheten Velen vor Sargeras und der Brennenden Legion flohen. Lange lebten sie auf Draenor – der heutigen Scherbenwelt –, bis die Orcs sie dort fast ausrotteten. Mit dem Dimensionsschiff Die Exodar stürzten sie schließlich vor der Küste Kalimdors ab und schlossen sich der Allianz an. Die Naaru, Wesen aus reinem Licht, sind ihre Verbündeten.

# Start
- Startgebiet: Am'mental auf der Azurmythosinsel
- Hauptstadt: Die Exodar
- Spielbar ab The Burning Crusade

# Klassen
Krieger, Paladin, Jäger, Priester, Schamane, Magier – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Gabe der Naaru: heilt ein Ziel über einige Sekunden
- Heldenhafte Präsenz: du und deine Gruppe in der Nähe trefft etwas häufiger
- Edelsteine schleifen: Juwelierskunst um 5 Punkte erhöht
- Schattenwiderstand: höherer Widerstand gegen Schattenzauber]],
		},
		{
			titel = "Orcs",
			kat = 4, unter = 3, neu = true,
			stichworte = "orc orcs volk horde orgrimmar durotar thrall kochendes blut",
			text = [[
# Herkunft
Die Orcs stammen aus Draenor. Von der Brennenden Legion verdorben, fielen sie als Horde über Azeroth her und wurden nach ihrer Niederlage in Internierungslager gesperrt. Thrall befreite sie, führte sie über das Meer nach Kalimdor und gründete dort im kargen Durotar die Stadt Orgrimmar – eine neue Horde mit Ehre statt Dämonenblut.

# Start
- Startgebiet: Das Tal der Prüfungen in Durotar
- Hauptstadt: Orgrimmar

# Klassen
Krieger, Jäger, Schurke, Schamane, Hexenmeister – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Kochendes Blut: mehr Angriffs- und Zauberkraft für kurze Zeit
- Befehlsgewalt: Begleiter (Tiere, Dämonen) richten mehr Schaden an
- Zähigkeit: Betäubungen wirken kürzer
- Axtspezialisierung: mehr Waffenkunde mit Äxten]],
		},
		{
			titel = "Untote",
			kat = 4, unter = 3, neu = true,
			stichworte = "untote untoter verlassene volk horde unterstadt tirisfal sylvanas wille der verlassenen",
			text = [[
# Herkunft
Die Verlassenen waren einst Menschen aus Lordaeron, die von der Geißel getötet und als Untote erweckt wurden. Als der Lichkönig seinen Griff lockern musste, gewannen viele ihren freien Willen zurück. Unter der Bansheekönigin Sylvanas Windläufer nahmen sie die Ruinen der Hauptstadt ein und bauten darunter Unterstadt; mit der Horde verbindet sie vor allem ein Zweckbündnis.

# Start
- Startgebiet: Todesend in Tirisfal
- Hauptstadt: Unterstadt

# Klassen
Krieger, Schurke, Priester, Magier, Hexenmeister – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Wille der Verlassenen: befreit dich von Furcht-, Schlaf- und Bezauberungseffekten
- Kannibalismus: an Leichen Gesundheit zurückgewinnen
- Unterwasseratmung: deutlich länger unter Wasser bleiben
- Schattenwiderstand: höherer Widerstand gegen Schattenzauber]],
		},
		{
			titel = "Tauren",
			kat = 4, unter = 3, neu = true,
			stichworte = "taure tauren volk horde donnerfels mulgore cairne bluthuf kriegsdonner",
			text = [[
# Herkunft
Die Tauren sind ein stolzes Nomadenvolk der Ebenen Kalimdors, das die Erdenmutter verehrt. Von Zentauren bedrängt, fanden sie unter Cairne Bluthuf im grünen Mulgore eine Heimat und bauten auf den Tafelbergen die Stadt Donnerfels. Für die Hilfe der Orcs schlossen sie sich der Horde an.

# Start
- Startgebiet: Camp Narache in Mulgore
- Hauptstadt: Donnerfels

# Klassen
Krieger, Jäger, Schamane, Druide – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Kriegsdonner: betäubt Gegner in der Nähe kurz
- Durchhaltevermögen: 5 % mehr Gesundheit
- Grüner Daumen: Kräuterkunde um 15 Punkte erhöht, Kräuter werden schneller gesammelt
- Naturwiderstand: höherer Widerstand gegen Naturzauber]],
		},
		{
			titel = "Trolle",
			kat = 4, unter = 3, neu = true,
			stichworte = "troll trolle dunkelspeer volk horde durotar echoinseln vol'jin berserker voodoo",
			text = [[
# Herkunft
Die Dunkelspeertrolle waren ein verstoßener Stamm, den Thrall vor Murlocs und einer Seehexe rettete. Seitdem sind sie der Horde treu ergeben. Unter ihrem Anführer Vol'jin leben sie in Durotar und auf den Echoinseln – bekannt für Voodoo, Jagd und ihre schnelle Wundheilung.

# Start
- Startgebiet: Das Tal der Prüfungen in Durotar
- Hauptstadt: Orgrimmar

# Klassen
Krieger, Jäger, Schurke, Priester, Schamane, Magier – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Berserker: für kurze Zeit schneller angreifen und zaubern
- Regeneration: höhere Gesundheitsregeneration, auch im Kampf
- Wildtierschlächter: mehr Schaden gegen Wildtiere
- Wurfwaffen- und Bogen-Spezialisierung: höhere kritische Trefferchance mit Wurfwaffen und Bögen
- Voodoocapoeira: Effekte, die dich verlangsamen, wirken kürzer]],
		},
		{
			titel = "Blutelfen",
			kat = 4, unter = 3, neu = true,
			stichworte = "blutelf blutelfen sin'dorei volk horde silbermond immersangwald quel'thalas arkaner strom burning crusade",
			text = [[
# Herkunft
Die Blutelfen – die Sin'dorei – sind die Überlebenden der Hochelfen von Quel'Thalas. Als Arthas mit der Geißel ihr Reich verwüstete und den Sonnenbrunnen zerstörte, verloren sie die Quelle ihrer Magie und leiden seitdem an Magiesucht. Unter Prinz Kael'thas Sonnenwanderer und Lor'themar Theron bauten sie Silbermond wieder auf und traten der Horde bei.

# Start
- Startgebiet: Insel der Sonnenwanderer im Immersangwald
- Hauptstadt: Silbermond
- Spielbar ab The Burning Crusade

# Klassen
Paladin, Jäger, Schurke, Priester, Magier, Hexenmeister – und Todesritter ab Wrath of the Lich King.

# Volksfähigkeiten
- Arkaner Strom: bringt Gegner in der Nähe kurz zum Schweigen und füllt Mana, Energie oder Runenmacht auf
- Magiewiderstand: Zauber treffen dich seltener
- Arkane Affinität: Verzauberkunst um 10 Punkte erhöht]],
		},
		{
			titel = "Die Klassen Azeroths",
			kat = 4, unter = 4, neu = true,
			stichworte = "klasse klassen rolle tank heiler schaden dps welche klasse charakter erstellen talente",
			text = [[
Die Klasse bestimmt, wie du kämpfst: welche Rüstung du trägst, welche Fähigkeiten du lernst und welche Rolle du in einer Gruppe übernimmst. Auf Silberwacht gibt es neun Klassen; mit Wrath of the Lich King kommt der Todesritter als zehnte dazu.

# Rollen in der Gruppe
- Tank: hält die Gegner auf sich – Krieger, Paladin, Druide (und Todesritter)
- Heiler: hält die Gruppe am Leben – Priester, Paladin, Schamane, Druide
- Schaden: alle Klassen; reine Schadensklassen sind Jäger, Schurke, Magier und Hexenmeister

# Die Klassen
- Krieger – Platte, Wut, Nahkampf und Tank
- Paladin – Platte, Mana, Heilung, Schutz und Vergeltung
- Jäger – Kette, Mana, Fernkampf mit Tierbegleiter
- Schurke – Leder, Energie, Verstohlenheit und Gifte
- Priester – Stoff, Mana, Heilung oder Schattenmagie
- Schamane – Kette, Mana, Totems und Elemente
- Magier – Stoff, Mana, Arkan-, Feuer- und Frostzauber
- Hexenmeister – Stoff, Mana, Dämonen und Flüche
- Druide – Leder, Gestaltwandler für jede Rolle
- Todesritter – Platte, Runen, ab Wrath of the Lich King

# Talente
Ab Stufe 10 bekommst du mit jeder Stufe einen Talentpunkt. Jede Klasse hat drei Talentbäume; wer umverteilen will, zahlt beim Klassenlehrer eine Gebühr, die mit jedem Mal steigt.

Zu jeder Klasse gibt es einen eigenen Artikel mit Rolle, Talentbäumen, möglichen Völkern und Tipps für den Anfang.]],
		},
		{
			titel = "Krieger",
			kat = 4, unter = 4, neu = true,
			stichworte = "krieger kriegerin klasse tank wut platte haltung waffen furor schutz",
			text = [[
# Die Klasse
Krieger sind Meister der Waffen und stehen immer vorne. Sie kämpfen mit Wut statt Mana: Wut entsteht, wenn du Schaden austeilst oder einsteckst, und verfliegt außerhalb des Kampfes.

# Rolle
Tank oder Nahkampfschaden. Mit Schild und Verteidigungshaltung hält der Krieger Gegner von der Gruppe fern; mit zwei Waffen oder einer großen Zweihandwaffe teilt er Schaden aus.

# Talentbäume
- Waffen: Zweihandwaffen und schwere Einzelschläge
- Furor: zwei Waffen, schnelle Angriffe und Raserei
- Schutz: Schild, Ausdauer und Bedrohung – der Tank-Baum

# Rüstung und Haltungen
Kette bis Stufe 39, ab Stufe 40 Platte. Der Krieger wechselt zwischen Kampfhaltung, Verteidigungshaltung (ab Stufe 10) und Berserkerhaltung (ab Stufe 30); die beiden späteren Haltungen gibt es über Klassenquests.

# Völker
Menschen, Zwerge, Nachtelfen, Gnome, Draenei, Orcs, Untote, Tauren und Trolle.

# Tipp für den Anfang
Sammle Wut schon vor dem Kampf mit Sturmangriff und spare dir Heiltränke für den Notfall – Krieger heilen sich nicht selbst.]],
		},
		{
			titel = "Paladin",
			kat = 4, unter = 4, neu = true,
			stichworte = "paladin klasse heilig schutz vergeltung platte aura siegel segen tank heiler",
			text = [[
# Die Klasse
Paladine sind heilige Streiter des Lichts: halb Krieger, halb Priester. Sie tragen schwere Rüstung, segnen ihre Verbündeten und wirken Siegel auf ihre Waffe.

# Rolle
Alle drei: Heiler, Tank oder Nahkampfschaden – je nach Talentbaum.

# Talentbäume
- Heilig: Heilung und Mana-Ausdauer
- Schutz: Schild, heilige Schadenszauber und Bedrohung – Tank
- Vergeltung: Zweihandwaffe und Nahkampfschaden

# Besonderes
- Auren stärken die ganze Gruppe, Segen einzelne Spieler oder Klassen
- Gottesschild macht dich kurz unverwundbar
- Eigenes Reittier beim Lehrer: Schlachtross ab Stufe 20, Streitross ab Stufe 40
- Kette bis Stufe 39, ab Stufe 40 Platte

# Völker
Menschen und Zwerge; Draenei und Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Halte immer ein Siegel aktiv und frische deinen Segen auf – beides vergisst man leicht.]],
		},
		{
			titel = "Jäger",
			kat = 4, unter = 4, neu = true,
			stichworte = "jäger jägerin klasse fernkampf tier begleiter zähmen aspekt falle bogen gewehr treffsicherheit überleben tierherrschaft",
			text = [[
# Die Klasse
Jäger kämpfen aus der Ferne mit Bogen, Armbrust oder Gewehr und haben einen Tierbegleiter an ihrer Seite, der Gegner bindet und mit ihnen auflevelt.

# Rolle
Fernkampfschaden. Mit Fallen und Tod stellen kann der Jäger Gegner kontrollieren und einem Kampf entkommen.

# Talentbäume
- Tierherrschaft: ein stärkerer Begleiter
- Treffsicherheit: Schaden mit der Fernkampfwaffe
- Überleben: Fallen, Beweglichkeit und Ausweichen

# Tierbegleiter
Ab Stufe 10 lernst du über eine Klassenquest „Tier zähmen“. Jedes zähmbare Tier hat eigene Fähigkeiten; seltene Tiere und wo sie stehen, findest du im Artikel Bestiensammlung für Jäger. Füttere deinen Begleiter, damit er zufrieden bleibt.

# Rüstung
Leder bis Stufe 39, ab Stufe 40 Kette.

# Völker
Zwerge, Nachtelfen, Orcs, Tauren und Trolle; Draenei und Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Lass den Begleiter zuerst angreifen und halte Abstand – im Nahkampf ist der Jäger schwach. Vergiss Munition und Tierfutter nicht.]],
		},
		{
			titel = "Schurke",
			kat = 4, unter = 4, neu = true,
			stichworte = "schurke schurkin klasse verstohlenheit energie kombopunkte gifte dolch meucheln kampf täuschung",
			text = [[
# Die Klasse
Schurken schleichen ungesehen heran, schlagen aus dem Schatten zu und verschwinden wieder. Sie kämpfen mit Energie, die sich schnell auflädt, und sammeln Kombopunkte für starke Abschlussangriffe.

# Rolle
Nahkampfschaden. Mit Kopfnuss, Blenden und Solarplexus setzt der Schurke Gegner außer Gefecht.

# Talentbäume
- Meucheln: Gifte und kritische Treffer
- Kampf: verlässlicher Schaden mit zwei Waffen
- Täuschung: Verstohlenheit und Tricks

# Besonderes
- Verstohlenheit macht dich nahezu unsichtbar
- Ab Stufe 20 Gifte für deine Waffen
- Taschendiebstahl und Schlösser knacken – Schurken öffnen verschlossene Kästchen
- Rüstung: Leder

# Völker
Menschen, Zwerge, Nachtelfen, Gnome, Orcs, Untote und Trolle; Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Greif aus der Verstohlenheit an und verbrauche Kombopunkte, bevor der Gegner fällt – sonst verfallen sie.]],
		},
		{
			titel = "Priester",
			kat = 4, unter = 4, neu = true,
			stichworte = "priester priesterin klasse heiler heilung schatten disziplin heilig stoff machtwort schild schattengestalt",
			text = [[
# Die Klasse
Priester dienen dem Licht – oder dem Schatten. Sie sind die bekanntesten Heiler Azeroths, können sich aber auch ganz der Schattenmagie verschreiben.

# Rolle
Heiler oder Zauberschaden.

# Talentbäume
- Disziplin: Schutzzauber und Mana-Ausdauer
- Heilig: reine Heilung
- Schatten: Schattenzauber, Gedankenkontrolle und Schattengestalt

# Besonderes
- Machtwort: Schild fängt Schaden ab, bevor er dich trifft
- Machtwort: Seelenstärke stärkt die Ausdauer der ganzen Gruppe
- Wiederbeleben gefallener Mitspieler
- Rüstung: Stoff

# Völker
Menschen, Zwerge, Nachtelfen, Untote und Trolle; Draenei und Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Allein spielt sich der Priester am leichtesten mit Schattenzaubern; heilen kannst du trotzdem jederzeit.]],
		},
		{
			titel = "Schamane",
			kat = 4, unter = 4, neu = true,
			stichworte = "schamane schamanin klasse totem elemente elementar verstärkung wiederherstellung kette geisterwolf reinkarnation",
			text = [[
# Die Klasse
Schamanen sprechen mit den Elementen – Erde, Feuer, Wasser und Luft. Sie stellen Totems auf, die die Gruppe stärken, und werfen Blitze oder schwingen schwere Waffen.

# Rolle
Heiler, Zauberschaden oder Nahkampfschaden.

# Talentbäume
- Elementar: Blitz- und Feuerzauber aus der Ferne
- Verstärkung: Nahkampf mit Waffenverzauberungen
- Wiederherstellung: Heilung, Kettenheilung

# Totems und Besonderes
- Die Totems für Erde, Feuer, Wasser und Luft bekommst du nach und nach über Klassenquests
- Geisterwolf ab Stufe 16 macht dich schneller
- Reinkarnation (ab Stufe 30) lässt dich nach dem Tod selbst wieder aufstehen
- Leder bis Stufe 39, ab Stufe 40 Kette

# Völker
Orcs, Tauren und Trolle; Draenei ab The Burning Crusade.

# Tipp für den Anfang
Stell vor dem Kampf deine Totems auf und frische sie nach – sie halten nicht ewig.]],
		},
		{
			titel = "Magier",
			kat = 4, unter = 4, neu = true,
			stichworte = "magier magierin klasse arkan feuer frost stoff teleport portal verwandlung wasser essen herbeizaubern",
			text = [[
# Die Klasse
Magier beherrschen arkane Kräfte, Feuer und Eis. Sie richten aus der Ferne großen Schaden an, halten aber wenig aus.

# Rolle
Zauberschaden und Kontrolle: Verwandlung macht einen Gegner für kurze Zeit zum harmlosen Schaf.

# Talentbäume
- Arkan: arkane Geschosse und Mana-Ausdauer
- Feuer: Feuerball, Flammenstoß und große kritische Treffer
- Frost: Frostblitz, verlangsamen und einfrieren

# Besonderes
- Essen und Wasser herbeizaubern – für dich und die Gruppe
- Teleportation in die Hauptstädte, später Portale für Mitspieler
- Arkane Intelligenz stärkt das Mana der Gruppe
- Rüstung: Stoff

# Völker
Menschen, Gnome, Untote und Trolle; Draenei und Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Friere Gegner mit Frostnova ein und geh auf Abstand – ein Magier gewinnt, wenn er nicht getroffen wird.]],
		},
		{
			titel = "Hexenmeister",
			kat = 4, unter = 4, neu = true,
			stichworte = "hexenmeister hexenmeisterin hexer klasse dämon wichtel leerwandler sukkubus teufelsjäger seelensplitter seelenstein fluch gebrechen dämonologie zerstörung",
			text = [[
# Die Klasse
Hexenmeister schöpfen ihre Macht aus Schatten und Feuer und binden Dämonen an ihren Willen. Sie zehren ihre Gegner mit Flüchen und Gebrechen aus.

# Rolle
Zauberschaden mit einem Dämon als Begleiter.

# Talentbäume
- Gebrechen: Schaden über Zeit, Flüche und Lebensentzug
- Dämonologie: stärkere Dämonen
- Zerstörung: Schattenblitz, Feuerbrand und direkter Schaden

# Dämonen
Wichtel von Anfang an, dann Leerwandler, Sukkubus und Teufelsjäger über Klassenquests. Der Leerwandler hält Gegner von dir fern – ideal zum Leveln allein.

# Besonderes
- Seelensplitter für Seelenstein, Gesundheitsstein und das Beschwören von Mitspielern
- Eigenes Reittier beim Lehrer: Teufelsross ab Stufe 20, Schreckensross ab Stufe 40
- Rüstung: Stoff

# Völker
Menschen, Gnome, Orcs und Untote; Blutelfen ab The Burning Crusade.

# Tipp für den Anfang
Leg vor einer Gruppe einen Seelenstein auf den Heiler – so kann er nach einem Tod sofort weitermachen.]],
		},
		{
			titel = "Druide",
			kat = 4, unter = 4, neu = true,
			stichworte = "druide druidin klasse gestalt bär katze reisegestalt wassergestalt gleichgewicht wilder kampf wiederherstellung leder tank heiler",
			text = [[
# Die Klasse
Druiden hüten die Natur und wandeln ihre Gestalt. Als Bär halten sie Treffer aus, als Katze schlagen sie aus dem Hinterhalt zu, in ihrer eigenen Gestalt heilen oder zaubern sie.

# Rolle
Alle vier: Tank, Nahkampfschaden, Zauberschaden oder Heiler.

# Talentbäume
- Gleichgewicht: Mond- und Naturzauber, Mondkingestalt
- Wilder Kampf: Bär und Katze – Tank oder Nahkampf
- Wiederherstellung: Heilung über Zeit

# Gestalten
Bärengestalt ab Stufe 10 über eine Klassenquest, Wasser- und Reisegestalt ab Stufe 16, Katzengestalt ab Stufe 20. Mit Wiedergeburt belebst du Mitspieler sogar mitten im Kampf.

# Rüstung
Leder.

# Völker
Nachtelfen und Tauren.

# Tipp für den Anfang
In Gestalt kannst du nicht heilen – verwandle dich zurück, wenn es eng wird, und dann wieder in die Gestalt.]],
		},
		{
			titel = "Lebensglut: Essen, Schlaf und Glut",
			system = "lebensglut",
			kat = 4, unter = 1, oft = true, neu = true,
			stichworte = "lebensglut glut hunger essen trinken schlaf schlafen gasthaus ausruhen erfahrung bonus bettler arm reich",
			text = [[
Jeder Abenteurer – Bot wie Spieler – hat eine Glut von 0 bis 100.

# Was zehrt, was nährt
- Kämpfe, Quests, lange Wege und Tode zehren an der Glut.
- Essen und Trinken fachen sie an, doch jede Mahlzeit seit dem letzten Schlaf wirkt schwächer.
- Erst der Schlaf entzündet sie neu: Wer im Gasthaus ausloggt, hat sie beim nächsten Mal wieder voll, unter freiem Himmel nur halb.

# Was du davon hast
- Bei voller Glut gibt es etwas mehr Erfahrung.
- `.glut` zeigt deinen Stand.

# Arm und Reich
Bots kaufen ihr Essen, zahlen ihr Zimmer und geraten auch mal in Schulden beim Dampfdruckkartell. Wer pleite ist, verkauft Grauzeug, nimmt Gelegenheitsarbeit an und bettelt in der Stadt – leg einem Bettler Gold ins Handelsfenster, und er erinnert sich an dich. Wer lange pleite bleibt, landet in Lumpen am Lagerfeuer.

Auf der Website zeigt /lebensglut/, wie es den Bewohnern geht.]],
		},
		{
			titel = "Taschendiebe und die Stadtwache",
			system = "lebensglut",
			kat = 5, unter = 1, neu = true,
			stichworte = "dieb taschendieb gestohlen stellen wache kerker arrest kopfgeld gesucht kriminalität",
			text = [[
In den Städten und an den Straßen treiben sich Diebe herum – auch echte Spieler verlieren mal ein paar Silber.

# Bestohlen?
- Du bekommst eine Beschreibung des Täters: Volk, Klasse, Kleidung und wohin er gelaufen ist. Bots in der Nähe haben vielleicht mehr gesehen.
- Hol ihn ein, nimm ihn ins Ziel (höchstens 5 Meter entfernt) und tippe `.stellen`.
- Ist es der Richtige, bekommst du dein Geld zurück und eine Belohnung, und zwei Wachen führen ihn in Ketten in den Kerker der nächsten Hauptstadt.
- Beschuldigst du einen Unschuldigen, zahlst du ihm eine Entschädigung, und die Wache verwarnt dich.

# Gesucht
Gesuchte Diebe stehen am Kopfgeldbrett auf der Website (/kopfgeld/), ihre Taten in Chronik und Zeitung.]],
		},
		{
			titel = "Die Waage der Chronik",
			kat = 4, unter = 2, neu = true,
			stichworte = "waage chronik deckard cain kapitel vorrücken verweilen abstimmen stimme kapitelwechsel",
			text = [[
Wann das nächste Kapitel beginnt, entscheiden die Spieler mit.

# So geht's
- Deckard Cain steht in der Bibliothek von Sturmwind und in der Feste Grommash in Orgrimmar.
- Ist die Waage offen, kannst du bei ihm "Vorrücken" oder "Verweilen" wählen. Wer zuerst vorrückt, öffnet das nächste Kapitel; wer verweilt, hält es offen.
- Jedes Konto hat eine Stimme je Kapitel. Auch die Bots stimmen mit, ihre Stimmen werden aber nur notiert.

Welches Kapitel gerade läuft, zeigt `.kapitel`. Den Verlauf siehst du auf der Website im Zeitstrahl (/zeitstrahl/).]],
		},
		{
			titel = "Baumeister: Neues vorab testen",
			kat = 1, unter = 1, neu = true,
			stichworte = "baumeister beta testen vorab neu mitmachen ehrenhalle fragt cain",
			text = [[
Neue Sachen gehen auf Silberwacht oft erst an einen kleinen Kreis: die Baumeister.

# Mitmachen
- Melde dich auf der Website auf deiner Startseite im Kasten "Baumeister" an (oder wieder ab). Die Teilnahme ist freiwillig.
- Beim Einloggen siehst du, welche Neuerungen du gerade mittestest.
- Wer testet oder Fehler meldet, die behoben werden, steht als Baumeister von Silberwacht in der Ehrenhalle.

# Gerade im Test
- "Fragt Cain": Frag Deckard Cain im Spiel nach Quests, Orten und Gegnern – mit `/cain` oder `/frag`, passend zum aktuellen Kapitel (siehe "Fragt Cain").
- Essen nach Güte und Schwäche bei leerer Glut
- Bots mit besserem Orientierungssinn

Fehler oder Eindrücke meldest du wie immer mit `/bug` und `/idee`.]],
		},
		{
			titel = "Fragt Cain",
			kat = 1, unter = 2, neu = true,
			stichworte = "cain fragt cain frage ratgeber ki hilfe quest wo finde ich",
			text = [[
Deckard Cain beantwortet deine Fragen zu Quests, Orten, Gegnern und Gegenständen – passend zum aktuellen Kapitel und ohne zu verraten, was noch kommt.

# So fragst du
- `/cain` oder `/frag` öffnet den Reiter "Fragt Cain", oder du schreibst die Frage gleich dahinter: `/cain Wo finde ich Kupfererz?`
- Cain kennt dein Questlog, deinen Ort und deine Stufe und merkt sich die letzten Fragen, du kannst also nachhaken.
- "Genauer" holt mehr Einzelheiten, Fundorte zeigt er im Atlas.

Zurzeit testen die Baumeister "Fragt Cain" (siehe "Baumeister: Neues vorab testen").]],
		},
		{
			titel = "Chatfenster einstellen",
			kat = 6, unter = 1, neu = true,
			stichworte = "chat chatfenster filter größe ausblenden einklappen knopf tab allgemein",
			text = [[
# Filterleiste
Über dem Tab "Allgemein" sitzt eine schmale Leiste: Alles, Gespräche, Gruppe & Gilde, Welt & System. Die Auswahl merkt sich jeder Charakter.

# Größe
Unten rechts im Chatfenster erscheint beim Darüberfahren ein Ziehgriff – damit ziehst du es größer oder kleiner.

# Ein- und ausklappen
- Doppelklick auf den Tab klappt das Fenster ein, neue Nachrichten lassen den Tab blinken.
- Mit dem Chat-Knopf verschwindet der Chat ganz bis auf den Knopf. Enter blendet ihn zum Schreiben ein, nach dem Abschicken verschwindet er wieder. Ein Klick auf den Knopf holt ihn dauerhaft zurück.]],
		},
		{
			titel = "Todesritter",
			kat = 4, unter = 4, neu = true,
			stichworte = "todesritter klasse runen runenmacht blut frost unheilig präsenz archerus helden klasse wrath of the lich king",
			text = [[
# Die Klasse
Todesritter waren einst Helden, die der Lichkönig erschlug und als seine Diener zurückholte. Sie kämpfen mit Runen und Runenmacht und gebieten über Krankheiten, Frost und untote Diener.

# Wann spielbar
Der Todesritter kommt mit Wrath of the Lich King. Er beginnt auf Stufe 55 in Archerus, der Schwarzen Festung über den Pestländern – dazu brauchst du bereits einen Charakter ab Stufe 55 auf Silberwacht. Aktuell: {erweiterung}.

# Rolle
Tank oder Nahkampfschaden.

# Talentbäume
- Blut: Lebensentzug und Ausdauer
- Frost: schnelle Schläge mit Frostschaden
- Unheilig: Krankheiten und ein ghulischer Diener

# Besonderes
- Todesgriff zieht einen Gegner zu dir heran
- Präsenzen statt Haltungen: Blut-, Frost- und Unheilige Präsenz
- Rüstung: Platte

# Völker
Alle Völker.]],
		},
	},
};
