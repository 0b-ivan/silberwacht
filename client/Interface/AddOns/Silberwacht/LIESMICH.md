# Silberwacht (Client-Addon)

Silberwacht-Oberfläche: Streaming-Ladestand, Update-Hinweise und ab Stand 9 die Weltkarte je Zeitalter.
Wird nicht über `patch-Z.mpq` verteilt, sondern über den Update-Kanal des Streaming-Beschleunigers.

- **Auslieferung:** Die Dateien liegen zum Verteilen unter
  `/Volumes/Offline/Games/world of warcraft 3.3.5a hd/_dist/stream/streamui/addon/Silberwacht/`
  und gehen mit `_dist/stream/mkupdate.py add <Datei> Interface/AddOns/Silberwacht/<Datei>` raus.
  Nur Staging: vorher `MKUPDATE_LOKAL=/Volumes/Offline/_staging/repo/data/stream/updates` setzen.
  Ohne diesen Schalter lädt `mkupdate.py` nach Live (wow-01).
- **Repo und `_dist` gleich halten:** Änderungen hier einchecken und nach `_dist` kopieren (oder umgekehrt).
- **`Karten/World{2,3,6,7}.tga`:** Azeroth-Übersicht ohne Nordend (Classic/TBC), gebaut mit
  `tools/weltkarte_zeitalter/bauen.sh`. Das Zeitalter meldet der Server mit `lua_scripts/SW_Zeitalter.lua`.
- **Deutsche Schrift auf HD-Karten** (Stand 10/11): Die HD-Kacheln aus `patch-deDE-u.MPQ` sind bei Scherbenwelt
  (`Expansion01`), Nordend (`Northrend`) und drei Schlachtfeldern (`ArathiBasin`, `WarsongGulch`, `NetherstormArena`)
  englisch beschriftet. `tools/weltkarte_zeitalter/beschriften.py <Karte> …` entfernt die Schrift und setzt die deutschen
  Namen (Friz Quadrata aus dem Client); die geänderten Kacheln liegen als `Karten/<Karte><i>.tga`, die Tabelle `DEUTSCH`
  in `Silberwacht.lua` nennt sie. Eingesetzt nur bei `GetLocale() == "deDE"`. Alle anderen Karten des HD-Archivs
  sind deutsch (Prüfung per Texterkennung gegen die deutschen Originale, 20.11.2026).
- **WDM deutsch** (Stand 12/13): Das Karten-Addon WDM im Streaming-Archiv `patch-dede-m.mpq` hat unvollständige deutsche
  Texte (Schiffe/Zeppeline erschienen englisch, z. B. „Ship to Auberdine“). Silberwacht ergänzt sie nach dem Laden von
  WDM; die Tabelle `WDM_DE` erzeugt `tools/wdm/wdm_deutsch.py`. Test: `kartentest/mock-wdm.lua`.
- **Test ohne Client:** `/Volumes/Offline/_staging/kartentest/mock-weltkarte.lua` prüft den Kartenblock gegen
  eine Attrappe der Karten-API (Anleitung dort in `LIESMICH.md`).
- **Kapitel im Volks-Intro** (Stand 14–21, 21.11.2026): Beim ersten Login eines neuen Charakters schickt
  `lua_scripts/SW_Kapitel.lua` „SWN KAPITEL1/KAPITEL2“. Das Addon zeigt zuerst „Willkommen auf Silberwacht“ und danach
  Akt und Kapitel; nach dem Intro schreibt es die Beschreibung in den Chat. Die goldenen Überschriften sind Bilder in
  `Kapitel/*.tga` (RLE-TGA, 2048 breit). Der Client rastert Schrift nur bis etwa 40 Bildpunkte, auf Retina also bis
  etwa Größe 15; größere Schrift wird pixelig. Die Bilder baut `tools/kapitel_bilder/bauen.sh` aus
  `lua_scripts/Wissensdatenbank/Kapitel.lua` (Schrift morpheus.ttf). Nach jeder Änderung an Titeln oder Akten neu bauen
  und alle `Kapitel/*.tga` mit `mkupdate.py add` ausliefern. Fehlt ein Bild, nimmt das Addon wieder Schrift.
- **Hilfe-Fenster mit HD-Interface** (Stand 28, 24.11.2026): `FrameXML\TutorialFrame.lua` gibt den Hilfe-Bildern
  (`TutorialFrameImage1–3`) keine Größe, der Client nimmt die Maße der Datei. Das HD-Archiv `patch-deDE-y.MPQ` hat alle
  45 Bilder doppelt so groß – sie ragten aus dem Fenster und lagen über dem Text. Das Addon setzt nach jedem
  `TutorialFrame_Update` die Originalmaße (Tabelle `MASSE`). Patch `client/patches/Silberwacht/0002-hilfe-bildgroesse.patch`
  (auf Stand 27 = Repo-Datei + 0001), Test `test-hilfe.lua`. Im Spiel prüfen: `/run TutorialFrame_NewTutorial(1)`.
  Wer das HD-Archiv neu baut: Texturen, die ohne feste Größe gezeigt werden, brauchen so eine Korrektur oder bleiben 1×.
- **Weitere HD-Texturen ohne feste Größe** (Stand 29, 24.11.2026): gleiche Ursache an sechs weiteren Stellen, im
  Staging-Client gemessen – Status-Symbol der Freundesliste (32 statt 16), drehendes Quadrat des Minimap-Pings (64 statt 32),
  Ecke hinter dem Kalender-Schließknopf (64 statt 32), Leuchten der Chat-Reiter bei neuer Nachricht (32 statt 16 hoch),
  Hervorhebung der Fenster-Reiter unten (64 statt 32 hoch, alle `CharacterFrameTabButtonTemplate`-Reiter) und Mittelteil
  des Auktions-Fortschrittsrahmens (128 statt 64 hoch). Das Addon setzt die Originalmaße (Tabelle `ORIGINAL`) nur dort,
  wo die Textur gerade das HD-Maß oder ungeladen 0 meldet: einmal beim Laden über alle Rahmen, nach jedem nachgeladenen
  `Blizzard_*`-Addon, und über Hooks auf `PanelTemplates_TabResize`, `FCF_StartAlertFlash`,
  `FCFDockOverflowListButton_SetValue` für später erzeugte Reiter/Chat-Fenster. Das Ruf-Fenster meldet zwar auch
  HD-Breiten, wird aber von zwei Ankern aufgespannt und ist nicht betroffen. Patch `0003-hd-texturgroessen.patch`
  (auf Stand 28), Test `test-hdgroessen.lua`. Gesucht wurde in FrameXML und den Blizzard-Addons (XML-Texturen mit
  höchstens einem Anker je Richtung und ohne Größe, alle `CreateTexture`-Stellen), nicht in fremden Addons.
- **Todesritter-Startgebiet** (Stand 30, 29.11.2026, SW-137): Karte 609 (Scharlachrote Enklave) hat bei Blizzard nur eine
  Gebietskarte, Herauszoomen war ausgegraut. Das Addon gibt den Knopf (und Rechtsklick) dort frei und schaltet auf die
  Östlichen Königreiche; dort und auf den Östlichen Pestländern setzt es Blizzards Spielerpfeil auf die umgerechnete
  Stelle (609 nutzt die Weltkoordinaten von Karte 0; Grenzen aus WorldMapArea.dbc 502/23/14). Die Lage wird aus Tempo
  und Blickrichtung fortgeschrieben, bis die Karte wieder auf der Enklave öffnet. Patch
  `client/patches/Silberwacht/0004-enklave-herauszoomen.patch` (auf Stand 29), Test `test-enklave.lua`.
- **Lebensglut am Spielerrahmen** (Stand 33, 05.12.2026, SW-414): Der Server (mod-playerbots 0111) schickt echten Spielern
  „SWN GLUT …“ (bei Änderung, sonst alle 5 min) und „SWN GLUTPLUS …“ (Essen, Trinken, Nickerchen). Das Addon zeigt eine
  schmale Leiste unter dem Spielerrahmen (rückt unter Runen, Totems und Druiden-Manaleiste) mit Bonusstrich, fünf
  Sättigungspunkten, Schimmer und schwebender Zahl, Tooltip mit den Regeln und einen Glutsaum an der EP-Leiste bei Bonus.
  Optionen unter Interface > AddOns > Silberwacht („Glut-Leiste“, „Knapp: nur die Zahl am Porträt“). Nach der ersten
  Nachricht blendet es die Chatzeilen „Lebensglut: …“ aus. Patch `client/patches/Silberwacht/0007-lebensglut.patch`
  (auf Stand 32), Test `test-lebensglut.lua`, Server-Test `e2e/suites/features/lebensglut_e2e_test.go`.
  Konzept: `docs/lebensglut-oberflaeche-konzept.md`.
- **Glut-Leiste und Flammenkranz** (Stand 35, 05.12.2026, SW-414; Stand 34 Feuerleiste verworfen): Leiste wie die Rufleiste
  über der Erfahrungsleiste (über der Rufleiste, falls sichtbar); die unteren Aktionsleisten rücken außerhalb von Kämpfen
  9 Punkte hoch (Haken an `FramePositionDelegate:UIParentManageFramePositions`). Am Porträt hinter dem Rahmen ein
  Flammenkranz (lodernd ab 90, brennend mit Bonus) bzw. Glutschein (warm, glimmend). Texturen `Glut/aura|schein|funke.tga`
  aus `client/patches/Silberwacht/glut.py <Ordner> [vorschau.png [bild.bmp cx cy skala]]`; Patches 0008 (Stand 34) + 0009.
- **Flammen nur oben, Glutsaum weg** (Stand 36, 05.12.2026, SW-414): Flammen nur im oberen Bogen des Porträts mit
  Glühen, der Glutschein fadet vom Ring nach außen aus (`glut.py`); der Glutsaum an der EP-Leiste ist entfernt, die Raute
  auf der Glut-Leiste zeigt die Bonusgrenze. Patch `0010-glutsaum-weg.patch`.
- **Glut-Leiste im Verlauf** (Stand 37, 05.12.2026, SW-414): Füllung von links schwarzrot nach rechts feuergelb,
  fester Verlauf über die ganze Breite (`SetGradient` an der Füllung), die Füllung zeigt das Stück bis zum Wert.
  Patch `0011-glut-verlauf.patch`.
- **Glut nach /reload sofort da** (Stand 38, 05.12.2026, SW-414): Das Addon merkt sich die letzte GLUT-Nachricht je
  Figur in `SilberwachtDB.glut.letzt`/`wer` und zeigt sie nach `/reload` und Einloggen, bis der Server neu schickt
  (vorher blieb die Leiste bis zu 5 min leer). Patch `0012-glut-merken.patch`.
- **Ruhiger Puls, Namensschild ohne Schein** (Stand 39, 05.12.2026, SW-414): Leiste, Glutschein und Flammen pulsieren
  halb so schnell; beim Ausruhen blendet ein Haken an `PlayerFrame_UpdateStatus` den gelben Schein am Namensschild
  (`PlayerStatusTexture`/`PlayerStatusGlow`) aus, das Zzz bleibt, der rote Kampfschein auch. Patch `0013-ruhiger-puls.patch`.
- **Flammen nur lodernd** (Stand 40, 05.12.2026, SW-414): Flammen am Porträt erst ab 90 Glut, von 75 bis 89 nur der
  Glutschein (wie das Feuer an der Figur, das der Server jetzt auch nur ab 90 zeigt). Patch `0014-flammen-nur-lodernd.patch`.
- **Glut als Buff-Symbol** (Stand 41, 05.12.2026, SW-414): die Lebensglut steht zusätzlich als Symbol bei den Buffs oben
  rechts (Feuerbrunst-Symbol, Glutwert darunter, unter 25 entsättigt, Tooltip wie an der Leiste). Blizzards Buffs werden
  nicht verschoben, das Symbol hängt links an den letzten Buff der obersten Reihe. Option „Glut als Symbol bei den Buffs“.
  Patch `0015-glut-buffsymbol.patch`.
- **Ausloggen-Text** (Stand 42, 05.12.2026, SW-414): der Tooltip sagt nicht mehr, Ausloggen entzünde die Glut ganz,
  sondern „füllt die Glut – ganz nach 6 Std.“, draußen nur halb (wie 0103: anteilig zur Offline-Zeit, Spieler.SchlafStunden 6,
  DraussenErholungProzent 50). Die 6 steht fest im Addon (SCHLAF_STD), weil die GLUT-Nachricht sie nicht mitschickt.
  Patch `0016-glut-ausloggen-text.patch`.
- **Ohne Feuer an der Figur** (Stand 43, 05.12.2026, SW-414): das Feuer an der Figur ist auf Wunsch des Users ganz weg
  (Server Lebensglut.Feuer.Enable = 0, kein patch-deDE-t.MPQ). Der Tooltip sagt statt „brennt dein Held sichtbar“ jetzt
  „flammt dein Porträt auf“. Patch `0017-glut-ohne-figurfeuer.patch`.
- **Kanal-Meldung „SucheNachGruppe“** (Stand 44, 06.12.2026, SW-485): Beim Betreten der Welt tritt der Client von selbst
  „SucheNachGruppe“ bei, der Server lehnt mit NOT_IN_LFG ab (Channel.RestrictedLfg = 1). Dem deDE-Client fehlt
  CHAT_NOT_IN_LFG_NOTICE, darum warf ChatFrame.lua:2802 bei jedem Einloggen einen Lua-Fehler. Das Addon reicht den Text
  nach und blendet die Meldung in den ersten 20 s nach dem Betreten der Welt aus (sonst bei jedem Einloggen im Chat).
  Patch `0018-lfg-kanal-meldung.patch`.
- **Turnier-Siegel im Herolds-Brief** (Stand 45, 11.12.2026, SW-715): Ist der geöffnete Brief vom „Turnierherold“ und liegt
  ihm der Siegelbrief (Item 93101) bei – oder trägt man ihn schon bei sich –, sitzt unten rechts auf dem Pergament ein
  pulsierendes Wachssiegel (INV_Letter_15, Puls per OnUpdate wie die Glut) mit „Siegel brechen“. Klick: Anhang nehmen
  (TakeInboxItem), Siegel bläht sich auf und zerfällt (0,35 s), dann `.turnier siegel` (wartet bis 3 s auf den Anhang).
  Der Server (mod-sw-turnier, Schalter turnier-siegel) öffnet die Meldeliste des Herolds mit Namensfeld. Takt in eigenem
  Rahmen, damit der Befehl auch bei geschlossenem Brief rausgeht. Patch `0019-turnier-siegel.patch` (auf Stand 44 = Live-
  Update-Objekt 15a7606d…), Test `test-turniersiegel.lua` (lua5.1). Lage des Knopfs im Staging-Client per Bildschirmfoto prüfen.
