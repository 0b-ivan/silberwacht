-- Kapitel der Geschichte – eine Quelle für Spiel und Website.
-- Jede Phase des Fortschritts-Systems (SW_PHASE in .env, z. B. 60_2_1) ist ein Kapitel; Kapitel gehören zu einem Akt,
-- Akte zu einem Zeitalter (Classic, The Burning Crusade, Wrath of the Lich King).
--
-- Wer liest das?
--   Spiel:   lua_scripts/Kapitel.lua (Login-Hinweis „Neues Kapitel“, Befehl .kapitel, Nachricht des Tages)
--   Website: docker/cms/features/_widgets.php (Band „Kapitel der Geschichte“) und features/erweiterung.php
--            (Neuigkeit, Kurier, Ansagen, Login-Bildschirm, Kalender beim Kapitelwechsel); im CMS-Container unter
--            /srv/wissensdatenbank/Kapitel.lua. Änderungen gelten auf der Website sofort, im Spiel nach „.reload ale“
--            oder dem nächsten Neustart.
--   Wartungsseite: docker/web/wartung/kapitel.json – nach Änderungen hier `python3 tools/wartung_kapitel.py` ausführen
--   Host:    docker/sw-erweiterung.sh liest titel (eine Zeile je Feld, siehe unten) für Countdown und Ansage.
--
-- Felder je Kapitel (Reihenfolge = Reihenfolge der Phasen):
--   phase  Bracket-Name wie im Fortschritts-System        akt   Nummer aus „akte“ (Platz in der Liste; fehlt = ohne Akt)
--   titel  Name des Kapitels (kurz)                       satz  ein Satz für Band und Ansagen
--   lore   ein paar Sätze Geschichte (Neuigkeit, Kurier, .kapitel)
--   neu    Liste: was mit dem Kapitel wirklich freigeschaltet wird (aus mod-progression-system, Bracket_<phase>)
-- Format bleibt einfach: NAME = Wert, Texte, Zahlen, Tabellen – kein Code (die Website liest die Datei selbst).
-- titel und phase stehen immer in einer Zeile „phase = "…", … titel = "…",“ – das Host-Skript liest sie mit awk.

SW_KAPITEL_DATEN = {
	-- Akt 0 ist der Prolog (label statt „Akt 0“); die übrigen Akte zählen ab 1. Ab TBC trägt jeder Akt ein label,
	-- weil die Nummer in der Liste weiterläuft (Akt 4 = TBC „Akt I“).
	akte = {
		[0] = { zeitalter = "Classic", label = "Prolog", name = "Die Welt erwacht" },
		{ zeitalter = "Classic", name = "Der Schwarzfels" },
		{ zeitalter = "Classic", name = "Der schwarze Drachenschwarm" },
		{ zeitalter = "Classic", name = "Erwachende Götter" },
		-- The Burning Crusade (label: die Akte zählen je Zeitalter wieder ab I)
		{ zeitalter = "The Burning Crusade", label = "Akt I", name = "Jenseits des Portals" },
		{ zeitalter = "The Burning Crusade", label = "Akt II", name = "Die Herren der Scherbenwelt" },
		{ zeitalter = "The Burning Crusade", label = "Akt III", name = "Illidans Diener" },
		{ zeitalter = "The Burning Crusade", label = "Akt IV", name = "Der Verräter" },
		{ zeitalter = "The Burning Crusade", label = "Akt V", name = "Der Zorn der Amani" },
		{ zeitalter = "The Burning Crusade", label = "Akt VI", name = "Die Sonne fällt" },
		-- Wrath of the Lich King
		{ zeitalter = "Wrath of the Lich King", label = "Akt I", name = "Die Landung in Nordend" },
		{ zeitalter = "Wrath of the Lich King", label = "Akt II", name = "Der Schatten von Naxxramas" },
		{ zeitalter = "Wrath of the Lich King", label = "Akt III", name = "Die Geheimnisse von Ulduar" },
		{ zeitalter = "Wrath of the Lich King", label = "Akt IV", name = "Das Argentumturnier" },
		{ zeitalter = "Wrath of the Lich King", label = "Akt V", name = "Der Fall des Lichkönigs" },
	},

	kapitel = {
		-- ============================================================ Classic – Prolog: Die Welt erwacht (Stufe 1 bis 59)
		{
			phase = "1_19", akt = 0, titel = "Die Bruderschaft der Defias",
			satz = "Azeroth ist jung, die Helden stehen am Anfang – und in Westfall schmiedet die Bruderschaft der Defias ihre Pläne.",
			lore = [[
Die Steinmetze, die Sturmwind nach dem Krieg wieder aufbauten, wurden nie bezahlt. Unter Edwin VanCleef wurden sie zur Bruderschaft der Defias, und in den Todesminen unter Mondbruch bauen sie an einem Schiff für ihre Rache. Überall in der Welt beginnen junge Helden ihren Weg, und unter Orgrimmar sammelt sich im Flammenschlund der Kult der Brennenden Klinge.]],
			neu = {
				"Höchststufe 19",
				"Dungeons: Todesminen, Flammenschlund",
				"Feste im Jahreslauf: Braufest, Schlotternächte, Liebe liegt in der Luft, Sonnenwende mit Ahune",
			},
		},
		{
			phase = "20_29", akt = 0, titel = "Gnomeregan",
			satz = "Die Hauptstadt der Gnome liegt verstrahlt unter Dun Morogh – und ihr Verräter wartet in den Tiefen.",
			lore = [[
Als die Troggs aus der Tiefe kamen, setzten die Gnome eine Waffe gegen sie ein, die ihre eigene Stadt verseuchte. Gnomeregan ist seitdem verloren, und Robogenieur Thermadraht, der den Verrat beging, herrscht über die Trümmer. In Silberwald hat sich der Erzmagier Arugal in Burg Schattenfang verschanzt, im Brachland verdreht ein Albtraum die Druiden des Fangs, und an der Küste des Eschentals hüten die Naga der Tiefschwarzen Grotte einen alten Tempel. Im Brachland graben die Klingenhauer ihr Kral aus Dornen, und im Verlies von Sturmwind proben die gefangenen Defias den Aufstand.]],
			neu = {
				"Höchststufe 29",
				"Dungeons: Gnomeregan, Burg Schattenfang, Höhlen des Wehklagens, Tiefschwarze Grotte, Kral der Klingenhauer, das Verlies",
			},
		},
		{
			phase = "30_39", akt = 0, titel = "Der Scharlachrote Kreuzzug",
			satz = "In Tirisfal führt der Scharlachrote Kreuzzug seinen Feldzug gegen alles, was die Seuche berührt hat.",
			lore = [[
Aus dem Orden der Silbernen Hand ist eine Bewegung von Eiferern geworden. Im Scharlachroten Kloster wachen Hochinquisitorin Weißsträhne und Scharlachkommandant Mograine über einen Kreuzzug, der Lebende wie Untote verdächtigt. Weiter im Süden graben Forscher in Uldaman nach dem Erbe der Titanen, und in den Hügeln der Klingenhauer erhebt sich Amnennar der Kältebringer.]],
			neu = {
				"Höchststufe 39",
				"Dungeons: Scharlachrotes Kloster, Uldaman, Hügel der Klingenhauer",
			},
		},
		{
			phase = "40_49", akt = 0, titel = "Der versunkene Tempel",
			satz = "Im Sumpf des Elends regt sich der Blutgott Hakkar – noch ist er nur ein Schatten im versunkenen Tempel.",
			lore = [[
Vor langer Zeit versenkten die grünen Drachen den Tempel von Atal'Hakkar im Sumpf des Elends, um die Rückkehr des Blutgottes zu verhindern. Doch seine Priester rufen ihn noch immer. In Tanaris erheben sich die Sandwüter von Zul'Farrak, und in Desolace wuchert Maraudon, das Grab des Zentauren-Vaters Zaetar. Wer hier besteht, hat von Hakkar zum ersten Mal gehört – nicht zum letzten Mal.]],
			neu = {
				"Höchststufe 49",
				"Dungeons: Tempel von Atal'Hakkar, Zul'Farrak, Maraudon",
				"Duale Talentspezialisierung ab Stufe 40 für 500 Gold",
			},
		},
		{
			phase = "50_59_1", akt = 0, titel = "Pest und Dunkeleisen",
			satz = "In den Pestländern herrscht die Geißel, unter dem Schwarzfels Imperator Thaurissan – die alte Welt zeigt ihre dunkelsten Orte.",
			lore = [[
In Stratholme, wo Arthas einst die Bürger richtete, regiert Baron Totenschwur über die Untoten, und in der Scholomance unterrichtet Dunkelmeister Gandling die Nekromanten der Geißel. Tief im Schwarzfels herrscht Imperator Dagran Thaurissan über die Dunkeleisenzwerge – an seiner Seite eine entführte Prinzessin aus Eisenschmiede. Und in Feralas warten die Ruinen von Düsterbruch, wo die Hochgeborenen einst einen Dämon bannten.]],
			neu = {
				"Höchststufe 59",
				"Dungeons: Schwarzfelstiefen, Düsterbruch, Scholomance, Stratholme",
				"Duale Talentspezialisierung ab Stufe 50 für 600 Gold",
			},
		},
		{
			phase = "50_59_2", akt = 0, titel = "Die Schwarzfelsspitze",
			satz = "Über den Schwarzfelstiefen öffnet sich die Spitze – Drakkisath und die Legion der Schwarzfaust warten.",
			lore = [[
Mitten in der Brennenden Steppe ragt der Schwarzfels auf, ein Berg aus erkaltetem Feuer. In seinen oberen Hallen hat Generaloberst Drakkisath die Legion der Schwarzfaust um sich geschart, tief darunter herrschen die Dunkeleisenzwerge. Wer den Weg in die Spitze findet, steht vor der letzten Probe des Prologs – und vor den ersten Hinweisen auf eine Macht, die noch tiefer im Berg schläft.]],
			neu = {
				"Dungeon: Untere und Obere Schwarzfelsspitze",
				"Neue PvP-Ausrüstung bei den Rüstmeistern",
			},
		},

		-- ============================================================ Classic – Akt I: Der Schwarzfels
		{
			phase = "60_1_1", akt = 1, titel = "Die Helden der Stufe 60",
			satz = "Die ersten Helden erreichen Stufe 60 und jagen in Schwarzfels, Scholomance und Stratholme nach ihrer ersten großen Rüstung.",
			lore = [[
Die Welt ist erkundet, die Höchststufe erreicht – doch die eigentliche Geschichte beginnt erst. Am Schwarzfels sammeln sich die Helden, um Drakkisath zu stürzen, und in den Pestländern ziehen sie gegen Baron Totenschwur. Aus den Hallen der Dunkeleisenzwerge dringt Hitze herauf: Etwas noch Älteres als Thaurissan wartet im Herzen des Berges.]],
			neu = {
				"Höchststufe 60 – die Jagd nach der ersten Ausrüstung der Stufe 60 beginnt",
				"Duale Talentspezialisierung kostet ab Stufe 60 800 Gold",
				"Neue PvP-Rangausrüstung bei den Rüstmeistern",
			},
		},
		{
			phase = "60_1_2", akt = 1, titel = "Der Geschmolzene Kern",
			satz = "Unter dem Schwarzfels regt sich Ragnaros, der Feuerfürst – die ersten Schlachtzüge steigen in den Kern hinab.",
			lore = [[
Vor langer Zeit rief der Zauberwirker Thaurissan Ragnaros, den Feuerfürsten, aus den Elementarebenen herbei – und machte sein Volk damit zu Dienern des Feuers. Seitdem brennt unter dem Schwarzfels der Geschmolzene Kern. Majordomus Exekutus wacht über die Feuerfürsten, und mit jedem Tag gewinnt Ragnaros an Kraft. Nur ein Schlachtzug von vierzig Helden kann ihn zurück in die Glut schicken.]],
			neu = {
				"Schlachtzug Geschmolzener Kern (40 Spieler) – Ragnaros und Majordomus Exekutus",
				"Feuerfürsten-Runen und vergiftetes Wasser im Kern",
			},
		},

		-- ============================================================ Classic – Akt II: Der schwarze Drachenschwarm
		{
			phase = "60_2_1", akt = 2, titel = "Onyxias Hort",
			satz = "Die Brutmutter der schwarzen Drachen zeigt in den Düstermarschen ihr wahres Gesicht.",
			lore = [[
In Sturmwind flüstert Lady Katrana Prestor dem jungen König ins Ohr – doch hinter der Edeldame verbirgt sich Onyxia, die Brutmutter der schwarzen Drachen. Marschall Windsor kommt ihrer Maskerade auf die Spur. In ihrem Hort in den Düstermarschen wartet Onyxia auf jene, die es wagen, sie herauszufordern. Zugleich erheben sich zwei Mächte, die lange ruhten: Lord Kazzak sammelt die Reste der Legion in den Verwüsteten Landen, und der blaue Drache Azuregos durchstreift Azshara.]],
			neu = {
				"Schlachtzug Onyxias Hort (40 Spieler)",
				"Weltboss Lord Kazzak in den Verwüsteten Landen",
				"Weltboss Azuregos in Azshara",
				"Questreihe „Die große Maskerade“ und Gefängnisausbruch – die Einstimmung der Allianz auf Onyxia",
				"Neue PvP-Ausrüstung und Belohnungen des Arathibeckens",
			},
		},
		{
			phase = "60_2_2", akt = 2, titel = "Der Pechschwingenhort",
			satz = "Auf dem Gipfel des Schwarzfels sammelt Nefarian seine Brut für den Krieg gegen die Völker Azeroths.",
			lore = [[
Onyxia ist gefallen, doch ihr Bruder lebt. Auf dem Gipfel des Schwarzfels herrscht Nefarian, in Menschengestalt als Lord Victor Nefarius bekannt. In seinem Hort züchtet er chromatische Drachen, Geschöpfe aus dem Blut aller Drachenschwärme. Die Legion der Schwarzfaust dient ihm, und wer gegen ihn zieht, muss erst durch Feuer, Schatten und Chromaggus' Brut.]],
			neu = {
				"Schlachtzug Pechschwingenhort (40 Spieler) – Nefarian, Chromaggus und die chromatische Brut",
				"Neue PvP-Ausrüstung bei den Rüstmeistern",
			},
		},

		-- ============================================================ Classic – Akt III: Erwachende Götter
		{
			phase = "60_3_1", akt = 3, titel = "Zul'Gurub",
			satz = "Im Schlingendorntal erhebt sich der Blutgott Hakkar, und die Gurubashi folgen seinem Ruf.",
			lore = [[
Im Dschungel des Schlingendorntals haben die Priester der Gurubashi Hakkar den Seelenschinder zurückgeholt, den Blutgott, der ihr Reich einst fast vernichtet hätte. Die Stämme der Trolle beugen sich seinem Willen, und die Hohepriester der alten Tiergötter stehen in seinem Dienst. Zugleich verlassen vier grüne Drachen den Smaragdgrünen Traum: Ysondre, Lethon, Smariss und Taerar sind vom Alptraum befallen und erscheinen an den großen Bäumen Azeroths.]],
			neu = {
				"Schlachtzug Zul'Gurub (20 Spieler) – Hakkar der Seelenschinder",
				"Die Drachen des Alptraums: Ysondre, Lethon, Smariss und Taerar als Weltbosse",
			},
		},
		{
			phase = "60_3_2", akt = 3, titel = "Die Ruinen von Ahn'Qiraj",
			satz = "Der Gong in Silithus ist geschlagen: Die Tore von Ahn'Qiraj öffnen sich für die Heere Azeroths.",
			lore = [[
Tief unter den Wüsten von Silithus regt sich das Reich der Qiraji. Tausend Jahre hielt der Skarabäuswall sie gefangen, doch nun bebt die Erde. Allianz und Horde rufen zur Kriegsanstrengung: Erz, Leinen und Vorräte für die Heere, die in die Wüste ziehen sollen. Der Cenarius-Zirkel und die Brut von Nozdormu wachen über das Tor, und in den Ruinen von Ahn'Qiraj wartet Ossirian der Narbenlose.]],
			neu = {
				"Schlachtzug Ruinen von Ahn'Qiraj (20 Spieler)",
				"Die Kriegsanstrengung von Ahn'Qiraj und die Questreihe zum Skarabäusfürsten",
				"Ruf bei der Brut von Nozdormu",
				"Die Einstimmung auf Onyxias Hort entfällt",
			},
		},
		{
			phase = "60_3_3", akt = 3, titel = "Der Tempel von Ahn'Qiraj",
			satz = "Tief im Tempel erwacht der Alte Gott C'Thun – das letzte Kapitel der alten Welt.",
			lore = [[
Hinter den Ruinen erhebt sich der Tempel von Ahn'Qiraj. Die Zwillingsimperatoren herrschen über die Qiraji – doch sie sind nur Diener. Im Herzen des Tempels schlägt das Auge von C'Thun, einem der Alten Götter, die schon vor allen Völkern Azeroths da waren. Wer ihn besiegt, beendet das letzte Kapitel der alten Welt. Danach öffnet sich das Dunkle Portal.]],
			neu = {
				"Schlachtzug Tempel von Ahn'Qiraj (40 Spieler) – die Zwillingsimperatoren und C'Thun",
			},
		},

		-- ============================================================ The Burning Crusade – Akt I: Jenseits des Portals
		{
			phase = "61_64", akt = 4, titel = "Höllenfeuer und Zangarmarschen",
			satz = "Das Dunkle Portal ist offen: Ehrenfeste und Thrallmar halten die Stellung auf der Höllenfeuerhalbinsel.",
			lore = [[
Das Dunkle Portal in den Verwüsteten Landen flammt wieder auf, und die Brennende Legion strömt hindurch. Allianz und Horde schlagen zurück und stoßen in die Scherbenwelt vor – die zerrissenen Reste Draenors, der Heimat der Orcs. Auf der Höllenfeuerhalbinsel halten die Ehrenfeste und Thrallmar die Stellung gegen die Höllenorcs, in den Zangarmarschen saugen die Naga das Wasser ab. Mit den Draenei und den Blutelfen schließen sich zwei neue Völker dem Kampf an.]],
			neu = {
				"Höchststufe 64",
				"Die Scherbenwelt: Höllenfeuerhalbinsel und Zangarmarschen",
				"Dungeons: Höllenfeuerbollwerk, Blutkessel, Sklavenunterkünfte, Tiefensumpf, Managruft",
				"Draenei und Blutelfen sind spielbar",
			},
		},
		{
			phase = "65_69", akt = 4, titel = "Nagrand und die Wälder von Terokkar",
			satz = "Tiefer in der Scherbenwelt rufen Shattrath, Nagrand, der Schergrat und das Schattenmondtal.",
			lore = [[
In den Wäldern von Terokkar liegt Shattrath, die Stadt des Lichts, in der der Naaru A'dal Flüchtlinge aller Völker aufnimmt – und in der Aldor und Seher um seine Gunst streiten. Südlich davon ragen die Ruinen von Auchindoun auf, wo die Toten keine Ruhe finden. In Nagrand grasen noch die Herden der alten Welt, und in den Höhlen der Zeit schicken die Bronzedrachen Helden in die Vergangenheit, um den Lauf der Geschichte zu bewahren.]],
			neu = {
				"Höchststufe 69",
				"Dungeons: Auchenaikrypta, Sethekkhallen, Vorgebirge des Alten Hügellands",
			},
		},
		{
			phase = "70_1_1", akt = 4, titel = "Die Lüfte der Scherbenwelt",
			satz = "Die Helden erreichen Stufe 70 und erheben sich auf Flugtieren über die Scherbenwelt.",
			lore = [[
Mit Stufe 70 stehen den Helden die höchsten Gipfel offen: Auf Flugtieren erheben sie sich über den Schergrat, den Nethersturm und das Schattenmondtal. Im Nethersturm schweben die Festungen von Kael'thas Sonnenwanderer, und am Horizont des Schattenmondtals wacht der Schwarze Tempel – der Sitz Illidans, des Verräters.]],
			neu = {
				"Höchststufe 70",
				"Fliegen in der Scherbenwelt (Expertenreiten)",
				"Alle normalen Dungeons: Zerschmetterte Hallen, Dampfkammer, Schattenlabyrinth, Mechanar, Botanika, Arkatraz, der Schwarze Morast",
				"PvP-Tagesquests und das Braufest",
			},
		},
		{
			phase = "70_1_2", akt = 4, titel = "Heroische Pfade",
			satz = "Die Verliese der Scherbenwelt werden heroisch – die Fraktionen verlangen nach ihren Besten.",
			lore = [[
Die Fraktionen der Scherbenwelt – die Ehrenfeste und Thrallmar, die Expedition des Cenarius, das Untere Viertel, die Sha'tar und die Hüter der Zeit – vertrauen ihren besten Verbündeten die Schlüssel zu den gefährlichsten Wegen an. Wer sie bei ehrfürchtigem Ruf erhält, betritt die Verliese ein zweites Mal: härter, tödlicher und mit reicherer Beute.]],
			neu = {
				"Heroische Dungeons der Scherbenwelt – die Schlüssel geben die Fraktionen bei ehrfürchtigem Ruf",
			},
		},

		-- ============================================================ The Burning Crusade – Akt II: Die Herren der Scherbenwelt
		{
			phase = "70_2_1", akt = 5, titel = "Gruul und Magtheridon",
			satz = "Gruul der Drachenschlächter und der gefangene Grubenlord Magtheridon fordern die ersten Schlachtzüge heraus.",
			lore = [[
Im Schergrat herrscht Gruul der Drachenschlächter über die Gronn und hängt die Knochen seiner Beute an die Wände seines Unterschlupfs. Tief unter der Höllenfeuerzitadelle liegt Magtheridon in Ketten, der einstige Herr der Scherbenwelt – Illidans Krieger zapfen ihm das Blut ab, um daraus die Teufelsorcs zu machen. Zugleich wandeln zwei Riesen durch das Land: Verdammnislord Kazzak und der Verdammniswandler.]],
			neu = {
				"Schlachtzüge: Gruuls Unterschlupf und Magtheridons Kammer (25 Spieler)",
				"Weltbosse Verdammnislord Kazzak und der Verdammniswandler",
				"Abzeichen der Gerechtigkeit aus den heroischen Dungeons",
				"Arena-Saison 1",
			},
		},
		{
			phase = "70_2_2", akt = 5, titel = "Karazhan",
			satz = "Medivhs Turm im Gebirgspass der Totenwinde öffnet seine Tore – Geister und Erinnerungen warten.",
			lore = [[
Im Gebirgspass der Totenwinde steht Karazhan, der Turm des letzten Wächters Medivh. Seit seinem Tod spuken dort die Gäste eines endlosen Festes, auf der Bühne der Oper wird jeden Abend ein anderes Stück gespielt, und in den oberen Stockwerken hat sich Prinz Malchezaar eingenistet, ein Fürst der Legion. Auf dem Turm wartet Schrecken der Nacht, ein Drache, den nur die geschwärzte Urne herbeiruft.]],
			neu = {
				"Schlachtzug Karazhan (10 Spieler) – Prinz Malchezaar",
				"Die geschwärzte Urne ruft Schrecken der Nacht",
			},
		},
		{
			phase = "70_2_3", akt = 5, titel = "Ogri'la",
			satz = "Die Oger von Ogri'la bitten die Helden im Schergrat um Hilfe gegen die Legion.",
			lore = [[
Auf den Gipfeln des Schergrats haben die Oger von Ogri'la eine Erleuchtung erfahren: Die Apexis-Kristalle haben sie klüger gemacht als alle ihre Verwandten. Nun verteidigen sie die Kristalle gegen Dämonen und die Schergen der Legion – und tauschen ihr Wissen gegen die Hilfe tapferer Helden.]],
			neu = {
				"Ruf bei Ogri'la mit Tagesquests auf den Gipfeln des Schergrats",
			},
		},

		-- ============================================================ The Burning Crusade – Akt III: Illidans Diener
		{
			phase = "70_3_1", akt = 6, titel = "Die Höhle des Schlangenschreins",
			satz = "Lady Vashj sammelt die Naga im Echsenkessel – Illidans Dienerin muss fallen.",
			lore = [[
Unter dem Echsenkessel in den Zangarmarschen pumpen die Naga das Wasser der Scherbenwelt ab. In der Höhle des Schlangenschreins wacht Lady Vashj, Illidans treueste Dienerin, über ihr Reich – umgeben von Leotheras dem Blinden, dem Fischerkönig Lurker und den Ungeheuern der Tiefe.]],
			neu = {
				"Schlachtzug Höhle des Schlangenschreins (25 Spieler) – Lady Vashj",
				"Rüstungssets der Stufe 5",
			},
		},
		{
			phase = "70_3_2", akt = 6, titel = "Die Festung der Stürme",
			satz = "Kael'thas Sonnenwanderer herrscht über das Auge, die Himmelswache der Sha'tari steigt in die Lüfte.",
			lore = [[
Hoch über dem Nethersturm schwebt die Festung der Stürme, ein Raumschiff der Naaru, das Kael'thas Sonnenwanderer erobert hat. Im Auge thront der Prinz der Blutelfen, begleitet vom Phönix Al'ar. Unterdessen erhebt sich über den Wäldern von Terokkar die Himmelswache der Sha'tari gegen die Arakkoa von Skettis.]],
			neu = {
				"Schlachtzug Festung der Stürme: Das Auge (25 Spieler) – Kael'thas Sonnenwanderer",
				"Ruf bei der Himmelswache der Sha'tari",
			},
		},

		-- ============================================================ The Burning Crusade – Akt IV: Der Verräter
		{
			phase = "70_4_1", akt = 7, titel = "Die Schlacht um den Berg Hyjal",
			satz = "In den Höhlen der Zeit stehen die Helden an der Seite von Jaina und Thrall gegen Archimonde.",
			lore = [[
Die Bronzedrachen schicken die Helden zurück in die größte Schlacht der alten Zeit: Am Berg Hyjal stellen sich Jaina Prachtmeer, Thrall und Tyrande Wisperwind dem Dämonenfürsten Archimonde entgegen, der den Weltenbaum verschlingen will. Im Schattenmondtal bitten zugleich die Netherschwingen um Hilfe – Drachen aus reiner Energie, die sich gegen die Legion stellen.]],
			neu = {
				"Schlachtzug Die Schlacht um den Berg Hyjal (25 Spieler) – Archimonde",
				"Ruf bei den Netherschwingen mit Tagesquests und Netherdrachen",
				"Arena-Saison 2",
			},
		},
		{
			phase = "70_4_2", akt = 7, titel = "Der Schwarze Tempel",
			satz = "Illidan Sturmgrimm erwartet die Helden im Schwarzen Tempel im Schattenmondtal.",
			lore = [[
Einst war er ein Tempel der Draenei, dann eine Festung der Legion, nun ist er Illidans Thron. Mit Hilfe Akamas und seiner Aschenzungen dringen die Helden in den Schwarzen Tempel vor, vorbei an Gurtogg Siedeblut, der Mutter Shahraz und dem Rat der Illidari. Ganz oben wartet der Verräter selbst – und er sagt, sie seien nicht vorbereitet.]],
			neu = {
				"Schlachtzug Der Schwarze Tempel (25 Spieler) – Illidan Sturmgrimm",
			},
		},

		-- ============================================================ The Burning Crusade – Akt V: Der Zorn der Amani
		{
			phase = "70_5", akt = 8, titel = "Zul'Aman",
			satz = "Zul'jin ruft die Amani zum Krieg gegen die Elfen der Geisterlande.",
			lore = [[
In den Geisterlanden sammelt Zul'jin, der Kriegsherr der Waldtrolle, die Amani zum Rachefeldzug gegen die Elfen, die ihm einst ein Auge nahmen. In der Stadt Zul'Aman hat er die Kraft der Tiergötter – Bär, Adler, Luchs und Drachenfalke – in seine Krieger fahren lassen. Wer schnell genug ist, rettet die Gefangenen und gewinnt den Amani-Kriegsbär.]],
			neu = {
				"Schlachtzug Zul'Aman (10 Spieler) – Zul'jin",
				"Der Amani-Kriegsbär für die schnellsten Gruppen",
				"Arena-Saison 3",
			},
		},

		-- ============================================================ The Burning Crusade – Akt VI: Die Sonne fällt
		{
			phase = "70_6_1", akt = 9, titel = "Die Insel von Quel'Danas",
			satz = "Die Offensive der Zerschmetterten Sonne beginnt auf der Insel von Quel'Danas.",
			lore = [[
Aldor und Seher legen ihren Streit bei: Als Offensive der Zerschmetterten Sonne landen sie auf der Insel von Quel'Danas, wo Kael'thas den Sonnenbrunnen für die Ankunft seines Meisters vorbereitet. Jeden Tag rückt die Front ein Stück vor, und in der Terrasse der Magister stellt sich der Prinz der Blutelfen ein letztes Mal.]],
			neu = {
				"Die Insel von Quel'Danas mit den Tagesquests der Offensive der Zerschmetterten Sonne",
				"Dungeon Terrasse der Magister (normal und heroisch)",
				"Die Einstimmungen für die Schlachtzüge der Scherbenwelt entfallen",
			},
		},
		{
			phase = "70_6_2", akt = 9, titel = "Das Sonnenbrunnenplateau",
			satz = "Kil'jaeden will durch den Sonnenbrunnen nach Azeroth – das letzte Gefecht der Scherbenwelt.",
			lore = [[
Auf dem Sonnenbrunnenplateau öffnet die Legion ein Tor für Kil'jaeden, den Betrüger, der einst die Orcs verführte. M'uru, ein gefangener Naaru, wird zum Werkzeug der Dämonen gemacht, und die Drachen Kalecgos und Sathrovarr ringen in einer anderen Welt. Fällt Kil'jaeden, ist die Scherbenwelt gerettet – und Azeroth ahnt nicht, was im Norden erwacht.]],
			neu = {
				"Schlachtzug Sonnenbrunnenplateau (25 Spieler) – Kil'jaeden",
				"Arena-Saison 4",
			},
		},
		{
			phase = "70_6_3", akt = 9, titel = "Der Schatten des Lichkönigs",
			satz = "Kil'jaeden ist geschlagen – doch aus dem Norden weht ein eisiger Wind, und in den Städten Azeroths geht eine Seuche um.",
			lore = [[
Die Legion ist zurückgeschlagen, und für einen Augenblick herrscht Ruhe. Doch über den Hauptstädten tauchen Nekropolen der Geißel auf, Kisten mit verseuchtem Getreide werden verteilt, und wer davon isst, steht als Untoter wieder auf. Im Norden, auf seinem Thron aus Eis, regt sich der Lichkönig. Die Helden rüsten sich für die Reise nach Nordend.]],
			neu = {
				"Expertenreiten (Fliegen) schon ab Stufe 60 für 250 Gold",
			},
		},

		-- ============================================================ Wrath of the Lich King – Akt I: Die Landung in Nordend
		{
			phase = "71_74", akt = 10, titel = "Heulender Fjord und Boreanische Tundra",
			satz = "Die Flotten der Allianz und der Horde landen in Nordend – der Krieg gegen den Lichkönig beginnt.",
			lore = [[
Schiffe und Zeppeline bringen die Heere nach Nordend. In der Boreanischen Tundra errichten Valianzfeste und Kriegshymnenfeste ihre Mauern, im Heulenden Fjord kämpfen Valgarde und der Rachenhafen gegen die Vrykul von Utgarde. Weiter im Landesinneren liegt die Drachenöde, der Friedhof der Drachen, und unter dem Eis wartet das gefallene Reich der Nerubier. Auf alten Konten erheben sich die ersten Todesritter.]],
			neu = {
				"Höchststufe 74",
				"Nordend: Boreanische Tundra, Heulender Fjord, Drachenöde, Grizzlyhügel – mit Schiffen und Zeppelinen",
				"Dungeons: Burg Utgarde, der Nexus, Azjol-Nerub, Ahn'kahet: Das Alte Königreich, Feste Drak'Tharon",
				"Todesritter auf Konten mit einem Charakter ab Stufe 55",
			},
		},
		{
			phase = "75_79", akt = 10, titel = "Von Zul'Drak bis zur Eiskrone",
			satz = "Durch Sturmgipfel, Zul'Drak und das Sholazarbecken rücken die Helden auf die Eiskrone vor.",
			lore = [[
In Zul'Drak opfern die Trolle der Drakkari ihre eigenen Götter, um gegen die Geißel zu bestehen. Im Sholazarbecken wuchert ein Garten der Titanen, auf den Sturmgipfeln wachen die Steinriesen von Ulduar, und über dem Kristallsangwald schwebt die Magierstadt Dalaran. Vor den Helden erhebt sich die Eiskrone, das Reich des Lichkönigs.]],
			neu = {
				"Höchststufe 79",
				"Dungeons: die Violette Festung, Gundrak, die Hallen des Steins, Turm Utgarde, das Oculus, die Hallen der Blitze, das Ausmerzen von Stratholme",
			},
		},
		{
			phase = "80_1_1", akt = 10, titel = "Stufe 80 – Dalaran über Nordend",
			satz = "Die Helden erreichen Stufe 80, und Dalaran schwebt über dem Kristallsangwald.",
			lore = [[
Mit Stufe 80 sind die Helden den Verliesen Nordends gewachsen – Turm Utgarde, dem Oculus, den Hallen der Blitze und dem Ausmerzen von Stratholme, in denen die mächtigsten Gegner des Kontinents warten. Die Kirin Tor öffnen ihnen Dalaran, und mit dem Kaltwetterflug erheben sie sich über die eisigen Gipfel.]],
			neu = {
				"Höchststufe 80",
				"Kaltwetterflug: Fliegen in Nordend",
			},
		},
		{
			phase = "80_1_2", akt = 10, titel = "Heroische Pfade Nordends",
			satz = "Die Verliese Nordends werden heroisch – die Argentumdämmerung braucht jede Klinge.",
			lore = [[
Die Verliese Nordends öffnen sich ein zweites Mal, gefährlicher als zuvor. Die Argentumdämmerung, die Ritter der Schwarzen Klinge und die Kirin Tor belohnen jeden, der sich ihnen stellt, mit Emblemen des Heldentums – Grundstein für die Rüstungen, die den Schlachtzügen gegen den Lichkönig standhalten.]],
			neu = {
				"Heroische Dungeons Nordends",
				"Embleme des Heldentums und neue PvP-Händler",
			},
		},

		-- ============================================================ Wrath of the Lich King – Akt II: Der Schatten von Naxxramas
		{
			phase = "80_1_3", akt = 11, titel = "Naxxramas und Malygos",
			satz = "Kel'Thuzads Nekropole schwebt über der Drachenöde, und Malygos zieht im Nexus seine Kreise.",
			lore = [[
Über der Drachenöde schwebt Naxxramas, die Nekropole des Lichs Kel'Thuzad, mit ihren vier Vierteln voller Seuche, Spinnen und Todesritter. Im Nexus führt Malygos, der Aspekt der Magie, seinen Krieg gegen alle Sterblichen, die Magie wirken. Im Obsidiansanktum brütet Sartharion die Eier des schwarzen Drachenschwarms aus, und in Archavons Kammer wacht ein Steinriese über die Beute des Krieges um Tausendwinter.]],
			neu = {
				"Schlachtzüge: Naxxramas, das Obsidiansanktum, das Auge der Ewigkeit, Archavons Kammer (10 und 25 Spieler)",
			},
		},

		-- ============================================================ Wrath of the Lich King – Akt III: Die Geheimnisse von Ulduar
		{
			phase = "80_2", akt = 12, titel = "Die Geheimnisse von Ulduar",
			satz = "Unter den Sturmgipfeln regt sich in Ulduar der Alte Gott Yogg-Saron.",
			lore = [[
In den Sturmgipfeln liegt Ulduar, eine Stadt der Titanen, und in ihrem Kerker der Alte Gott Yogg-Saron. Sein Flüstern hat die Wächter der Stadt verdorben – Flammenleviathan, Ignis, XT-002, die Versammlung des Eisens und Freya. Zugleich lädt das Argentumturnier die Champions der Völker zur Prüfung ein, und auf dem Turnierplatz wird gebaut.]],
			neu = {
				"Schlachtzug Ulduar (10 und 25 Spieler) – Yogg-Saron",
				"Das Argentumturnier wird aufgebaut",
				"Arena-Saison 6",
			},
		},

		-- ============================================================ Wrath of the Lich King – Akt IV: Das Argentumturnier
		{
			phase = "80_3", akt = 13, titel = "Die Prüfung des Kreuzfahrers",
			satz = "Tirion Fordring ruft das Argentumturnier aus, um Champions für den letzten Sturm zu finden.",
			lore = [[
Tirion Fordring vereint die Argentumdämmerung und die Ritter der Silbernen Hand zum Argentumkreuzzug. Im Kolosseum vor der Eiskrone sucht er die stärksten Helden für den Sturm auf die Zitadelle – gegen Bestien, Champions und den Herrn der Nerubier, Anub'arak. Und in den Düstermarschen erwacht Onyxia aufs Neue, stärker als je zuvor.]],
			neu = {
				"Schlachtzug Prüfung des Kreuzfahrers (10 und 25 Spieler)",
				"Dungeon Prüfung des Champions",
				"Onyxias Hort kehrt zurück – für Stufe 80",
				"Das Argentumturnier mit allen Tagesquests",
				"Arena-Saison 7",
			},
		},

		-- ============================================================ Wrath of the Lich King – Akt V: Der Fall des Lichkönigs
		{
			phase = "80_4_1", akt = 14, titel = "Der Fall des Lichkönigs",
			satz = "Die Eiskronenzitadelle öffnet sich: Arthas erwartet die Helden auf dem Frostthron.",
			lore = [[
Der Argentumkreuzzug und die Ritter der Schwarzen Klinge rüsten zum letzten Sturm. Durch die Seelenschmiede, die Grube von Saron und die Hallen der Reflexion bahnen sich die Helden den Weg, dann steigen sie in die Eiskronenzitadelle auf: vorbei an Lord Mark'gar, an Professor Seuchenmord und an Sindragosa bis hinauf zum Frostthron. Dort wartet Arthas Menethil, der Lichkönig.]],
			neu = {
				"Schlachtzug Eiskronenzitadelle (10 und 25 Spieler) – der Lichkönig",
				"Dungeons: die Seelenschmiede, die Grube von Saron, die Hallen der Reflexion",
				"Arena-Saison 8",
			},
		},
		{
			phase = "80_4_2", akt = 14, titel = "Das Rubinsanktum",
			satz = "Halion greift das Rubinsanktum an – das letzte Kapitel im Zeitalter des Lichkönigs.",
			lore = [[
Der Lichkönig ist gefallen, doch unter dem Wyrmruhtempel greift der Zwielichtdrache Halion das Rubinsanktum der roten Drachen an. Er ist ein Vorbote einer Macht, die bald die ganze Welt erschüttern wird. Mit diesem Kampf endet das Zeitalter des Lichkönigs.]],
			neu = {
				"Schlachtzug Das Rubinsanktum (10 und 25 Spieler) – Halion",
			},
		},
	},
}
