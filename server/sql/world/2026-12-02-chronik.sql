-- Die Waage der Chronik (Arbeitsbrett SW-304): Deckard Cain, Chronist für beide Fraktionen, lässt die Helden über den
-- nächsten Kapitelwechsel entscheiden. Idempotent (bei jedem Start eingespielt). Skript: lua_scripts/SW_Chronik.lua.
--
-- IDs: Kreatur 9520001 (Spawns 9520001 Sturmwind, 9520002 Orgrimmar), Quests 95201–95206, Gegenstände 952001–952004,
--      Gesprächsmenü/Texte 95200/95201.
--   95201 Ein Brief von Deckard Cain     (Allianz: Brief 952001, Sturmwind)   95206 dasselbe für die Horde (Brief 952004, Orgrimmar)
--         SW-540: getrennt, damit Brief und Questziel nur die eigene Hauptstadt nennen
--   95202 Zeugnis (Allianz)  95203 Zeugnis (Horde)   – Zeuge je Kapitel, Abschluss per Skript (SpecialFlags 2)
--   95204 Die Waage: Das Tor aufstoßen    95205 Die Waage: Die Gegenwart bewahren   – schließen sich aus (ExclusiveGroup)
-- Texte, Zeugen, Gold und Erfolge je Kapitel stehen in sw_chronik_kapitel; das Startskript (sw phase_sql) schreibt sie
-- für die laufende Phase in die Quests.
SET NAMES utf8mb4;

-- ---------------------------------------------------------------- Texte je Kapitel (Phase = das laufende Kapitel)
DROP TABLE IF EXISTS `sw_chronik_kapitel`;   -- reine Textdaten, steht vollständig in dieser Datei
CREATE TABLE `sw_chronik_kapitel` (
  `phase`        varchar(16) NOT NULL,
  `ziel`         varchar(16) NOT NULL,
  `ziel_titel`   varchar(120) NOT NULL,
  `erfolge`      varchar(120) NOT NULL DEFAULT '' COMMENT 'Erfolgs-IDs (Komma), einer davon nötig: Endgegner des Kapitels; k<Kreatur> = Sieg, den SW_Chronik.lua festhält (SW-577)',
  `erfolge_text` varchar(255) NOT NULL DEFAULT '',
  `gold`         int unsigned NOT NULL DEFAULT 0 COMMENT 'Belohnung je Wahl in Kupfer',
  `cain_gruss`   text NOT NULL COMMENT 'Gesprächstext von Cain (npc_text 95200)',
  `kapitel_lore` text NOT NULL COMMENT '„Erzählt mir von diesem Kapitel“ (npc_text 95203)',
  `ziel_lore`    text NOT NULL COMMENT '„Was liegt hinter der Waage?“ (npc_text 95204)',
  `brief`        text NOT NULL,
  `empfang`      text NOT NULL COMMENT 'Abschluss von 95201',
  `a_zeuge`      int unsigned NOT NULL, `a_titel` varchar(120) NOT NULL, `a_details` text NOT NULL, `a_ziel` text NOT NULL, `a_zeuge_text` text NOT NULL, `a_abschluss` text NOT NULL,
  `h_zeuge`      int unsigned NOT NULL, `h_titel` varchar(120) NOT NULL, `h_details` text NOT NULL, `h_ziel` text NOT NULL, `h_zeuge_text` text NOT NULL, `h_abschluss` text NOT NULL,
  `waage`        text NOT NULL COMMENT 'Einleitung beider Waage-Quests',
  `vor_details`  text NOT NULL, `vor_abschluss` text NOT NULL,
  `bleib_details` text NOT NULL, `bleib_abschluss` text NOT NULL,
  PRIMARY KEY (`phase`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 Waage der Chronik: Texte je Kapitel';

-- Textmarken der Quests: $N Name, $B Zeilenumbruch. Im Brief: %s = Name, %o = Ort von Cain (je Fraktion), \n = Zeilenumbruch.
-- Der Brief ist ein Brief (SW-540): kein „Bleib eine Weile und hör zu“, nichts vom nächsten Kapitel verraten.
INSERT INTO sw_chronik_kapitel VALUES ('1_19', '20_29', 'Gnomeregan', '628,629', 'Edwin van Cleef in den Todesminen oder Taragaman den Hungerleider im Flammenschlund', 50000,
 -- cain_gruss
 'Bleib eine Weile und hör zu, Freund.$B$BIch habe Welten fallen sehen – diese hier steht erst am Anfang ihrer Chronik. In Westfall nagt der Zorn betrogener Steinmetze, unter Orgrimmar flüstert die Brennende Klinge, und überall brechen junge Helden zu ihren ersten Abenteuern auf.$B$BIhr kommt zur rechten Zeit. Bald entscheidet sich, wann das nächste Kapitel aufgeschlagen wird – und vielleicht entscheidet Ihr es.',
 -- kapitel_lore
 'Die Chronik dieses Kapitels: Die Bruderschaft der Defias.$B$BAls Sturmwind nach dem Krieg in Trümmern lag, bauten die Steinmetze die Stadt wieder auf, Stein um Stein. Der Adel verweigerte ihnen den Lohn. Ihr Meister, Edwin van Cleef, sammelte die Betrogenen und schwor Rache. Als Bruderschaft der Defias plündern sie heute Westfall, und tief in den Todesminen unter Mondbruch bauen sie an einem Kriegsschiff, das eines Tages gegen Sturmwind segeln soll.$B$BUnter Orgrimmar aber, im Flammenschlund, sammelt sich der Kult der Brennenden Klinge. Taragaman der Hungerleider nährt dort ein Feuer, das die Horde von innen verzehren will.$B$BWer van Cleef oder Taragaman bezwungen hat, hat dieses Kapitel bis zu seinem Ende gelesen. Solche Helden suche ich.',
 -- ziel_lore
 'Was hinter der Waage liegt: Gnomeregan.$B$BUnter dem Schnee von Dun Morogh lag einst die prächtigste Stadt der Gnome – Zahnräder, Dampf und Erfindergeist. Dann kamen die Troggs aus der Tiefe. In ihrer Not ließ Hochtüftler Mekkadrill eine Waffe zünden, die die Eindringlinge vernichten sollte. Sein Berater, Robogenieur Thermadraht, hatte dazu geraten – und verriet ihn. Die Strahlung verseuchte die eigene Stadt, ein großer Teil des Volkes kam um, die Überlebenden flohen nach Eisenschmiede. Heute herrscht Thermadraht über die Trümmer.$B$BSchlägt die Chronik dieses Kapitel auf, öffnen sich mit Gnomeregan auch andere Orte: Burg Schattenfang in Silberwald, wo Erzmagier Arugal seine Worgen hält; die Höhlen des Wehklagens im Brachland, in denen ein Albtraum die Druiden des Fangs verdreht; die Tiefschwarze Grotte an der Küste des Eschentals; der Kral der Klingenhauer und das Verlies von Sturmwind. Die Höchststufe steigt auf 29.',
 -- brief
 '%s,\n\nverzeiht einem alten Mann, dass er Euch ungefragt schreibt. Mein Name ist Deckard Cain. Im Auftrag des Bronzenen Drachenschwarms führe ich die Chronik dieser Welt.\n\nIn den Höhlen der Zeit laufen unzählige Schicksalsfäden zusammen. Die meisten verblassen, kaum dass sie begonnen haben. Der Eure aber leuchtet heller als die anderen. Ihr habt Euch in diesen Tagen als würdig erwiesen, und die Fäden haben Euch erwählt.\n\nWozu, das vertraue ich keinem Pergament an. Nur so viel: Die Chronik steht an einer Schwelle, und wohin sie sich wendet, sollt auch Ihr bestimmen.\n\nBrecht das Siegel und sucht mich auf, %o. Ich erwarte Euch.\n\nDer Sand rinnt.\n\n– Deckard Cain, der letzte der Horadrim',
 -- empfang
 'Ihr seid gekommen, $N. Setzt Euch – meine Knie sind alt, und was ich Euch zu erzählen habe, betrifft die ganze Welt.$B$BDieser Brief trägt das Siegel der Horadrim, doch der Sand darin stammt aus den Höhlen der Zeit. Nozdormu selbst hat mir aufgetragen, die Chronik dieser Welt zu führen. Die Bronzedrachen dürfen den Lauf der Zeit nicht lenken – aber jene, die ein Kapitel bis zum Ende gegangen sind, dürfen es.',
 -- Allianz: Zeuge Hochtüftler Mekkadrill
 7937, 'Zeugnis: Der König ohne Stadt',
 'Bevor Ihr über die Zukunft entscheidet, müsst Ihr sie kennen, $N.$B$BUnter dem Schnee von Dun Morogh liegt Gnomeregan, die verlorene Stadt der Gnome. Ihr König lebt seitdem als Gast in Eisenschmiede, in der Tüftlerstadt, und hütet die Erinnerung an das, was er verlor.$B$BGeht zu Hochtüftler Mekkadrill und lasst Euch erzählen, was dort unten wartet. Hört genau hin – dann kommt zu mir zurück.',
 'Sprecht mit Hochtüftler Mekkadrill in der Tüftlerstadt von Eisenschmiede.',
 'Gnomeregan … Ihr wisst nicht, wie es ist, die eigene Stadt nur noch auf Bauplänen zu sehen. Thermadraht hat mir geraten, die Waffe zu zünden – und dann hat er uns verraten. Die Troggs sind noch dort, die Strahlung auch. Aber wir haben Pläne, Freund. Eines Tages holen wir uns Gnomeregan zurück. Sagt dem alten Gelehrten: Wenn das Tor aufgeht, stehen die Gnome bereit.',
 'Ein König ohne Stadt und ein Verräter in der Tiefe. [Cain notiert etwas in einem dicken, abgegriffenen Buch.] So sieht es also aus, das nächste Kapitel.$B$BNun kennt Ihr beide Seiten der Waage, $N.',
 -- Horde: Zeuge Nogg
 3412, 'Zeugnis: Schrott und Gerüchte',
 'Bevor Ihr über die Zukunft entscheidet, müsst Ihr sie kennen, $N.$B$BUnter dem Schnee von Dun Morogh liegt Gnomeregan, die verlorene Stadt der Gnome – verstrahlt, verlassen und voller Technik, die niemand mehr bewacht. Die Goblins haben davon längst Wind bekommen.$B$BIm Tal der Ehre in Orgrimmar arbeitet der Ingenieurslehrling Nogg. Niemand kennt die Gerüchte aus Gnomeregan besser. Hört ihn an – und kommt dann zu mir zurück.',
 'Sprecht mit Nogg im Tal der Ehre von Orgrimmar.',
 'Gnomeregan? Hehe. Die Gnome haben ihre eigene Stadt verstrahlt, und jetzt liegt da unten Technik für ein Vermögen herum – Zahnräder, Kristalle, halbe Roboter. Thermadraht sitzt mittendrin und lässt niemanden rein. Noch nicht. Sobald die Tore aufgehen, wollen wir Goblins da rein, mit oder ohne Gnome. Richtet dem Alten aus: Die Horde ist dabei.',
 'Goblins und Gnome im selben verstrahlten Loch … [Cain schüttelt lächelnd den Kopf und notiert etwas in einem dicken Buch.] Das wird eine Geschichte.$B$BNun kennt Ihr beide Seiten der Waage, $N.',
 -- Waage
 'Ihr habt nun beide Seiten gehört, $N. [Cain hebt eine kleine bronzene Waage, in deren Schalen feiner Sand liegt.]$B$BDies ist die Waage der Chronik, ein Geschenk Nozdormus. Was Ihr hineinlegt, gilt für Euch und alle Eure Gefährten in diesem Kapitel – zurücknehmen lässt es sich nicht.',
 '$B$BLegt Ihr Euer Gewicht in diese Schale, schlage ich das nächste Kapitel auf. In einigen Tagen öffnet sich Gnomeregan, die Höchststufe steigt auf 29 – und überall in Azeroth wird man erzählen, wer das Tor aufgestoßen hat.',
 '[Der Sand rieselt in die linke Schale.] Es ist entschieden. Ich schreibe es in die Chronik: $N hat das Tor aufgestoßen.$B$BNehmt diesen Kompass. Seine Nadel zeigt stets dorthin, wo die Geschichte weitergeht. Und wenn das neue Kapitel beginnt, werdet Ihr und Eure Gefährten schneller lernen als andere – ein Geschenk der Bronzedrachen an jene, die vorangehen.',
 '$B$BLegt Ihr Euer Gewicht in jene Schale, hält die Chronik inne. Andere Helden sollen aufholen, Geschichten sollen zu Ende erzählt werden. Doch die Waage bleibt offen – nach Euch mag ein anderer Held anders entscheiden.',
 '[Der Sand rieselt in die rechte Schale.] Weise gesprochen, $N. Die Chronik hält inne – für den Augenblick.$B$BNehmt diese Sanduhr. Solange dieses Kapitel noch währt, lernt Ihr und Eure Gefährten schneller und gewinnt leichter Ansehen. Nutzt die Zeit, die Ihr der Welt geschenkt habt.');

-- ---------------------------------------------------------------- Deckard Cain (alter Gelehrter in Robe mit Wanderstab)
DELETE FROM creature_template WHERE entry = 9520001;
INSERT INTO creature_template (entry, name, subname, gossip_menu_id, minlevel, maxlevel, faction, npcflag, speed_walk, speed_run, `rank`,
  unit_class, unit_flags, type, AIName, MovementType, RegenHealth, flags_extra, ScriptName)
VALUES (9520001, 'Deckard Cain', 'Der letzte der Horadrim', 95200, 60, 60, 35, 3, 0.8, 1, 0, 8, 768, 7, '', 0, 1, 2, '');
DELETE FROM creature_template_locale WHERE entry = 9520001;
INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES (9520001, 'deDE', 'Deckard Cain', 'Der letzte der Horadrim');
DELETE FROM creature_template_model WHERE CreatureID = 9520001;
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability) VALUES (9520001, 0, 2968, 1, 1);   -- Modell von Erzmagier Malin: Glatze, grauer Bart, rote Robe
DELETE FROM creature_equip_template WHERE CreatureID = 9520001;
INSERT INTO creature_equip_template (CreatureID, ID, ItemID1, ItemID2, ItemID3) VALUES (9520001, 1, 2495, 0, 0);
DELETE FROM creature WHERE guid IN (9520001, 9520002);
INSERT INTO creature (guid,id,map,zoneId,areaId,spawnMask,phaseMask,equipment_id,position_x,position_y,position_z,orientation,spawntimesecs,wander_distance,currentwaypoint,curhealth,curmana,MovementType,npcflag,unit_flags,dynamicflags,ScriptName,VerifiedBuild,CreateObject,Comment) VALUES
 (9520001, 9520001, 0, 0, 0, 1, 1, 1, -8343.4, 381.4, 122.37, 2.24, 300, 0, 0, 1, 0, 0, 0, 0, 0, '', 0, 0, 'SW SW-304 Deckard Cain, Königliche Bibliothek Sturmwind'),
 (9520002, 9520001, 1, 0, 0, 1, 1, 1, 1908.2, -4160.1, 41.25, 3.60, 300, 0, 0, 1, 0, 0, 0, 0, 0, '', 0, 0, 'SW SW-304 Deckard Cain, Feste Grommash Orgrimmar');

DELETE FROM npc_text WHERE ID BETWEEN 95200 AND 95206;
INSERT INTO npc_text (ID, text0_0, text0_1, lang0, Probability0, em0_0) VALUES
 (95200, 'Bleib eine Weile und hör zu …', 'Bleib eine Weile und hör zu …', 0, 1, 1),
 (95201, 'Die Waage der Chronik hat sich geneigt – für dieses Kapitel ist entschieden. [Cain klappt sein Buch zu und lächelt müde.]$B$BKommt wieder, wenn das nächste Kapitel sich seinem Ende zuneigt. Bis dahin: Fragt mich ruhig, was Ihr wissen wollt.', 'Die Waage der Chronik hat sich geneigt – für dieses Kapitel ist entschieden. [Cain klappt sein Buch zu und lächelt müde.]$B$BKommt wieder, wenn das nächste Kapitel sich seinem Ende zuneigt. Bis dahin: Fragt mich ruhig, was Ihr wissen wollt.', 0, 1, 1),
 (95202, 'Mein Name ist Deckard Cain. In meiner Welt – man nannte sie Sanktuario – war ich der letzte der Horadrim, eines Ordens von Magiern, der einst die Drei Übel jagte. Ich habe Bücher gehütet, als alle anderen Schwerter hielten, und ich habe gesehen, was geschieht, wenn niemand die Geschichte aufschreibt.$B$BAls meine eigene Zeit ablief, fand mich eine kleine Gnomin mit einer viel zu großen Sanduhr: Chromie vom Schwarm der Bronzedrachen. Nozdormu, der Zeitlose, wacht in den Höhlen der Zeit über die Zeitlinien dieser Welt. Er bat mich, die Chronik Azeroths zu führen – Kapitel für Kapitel, so wie sie wirklich geschieht.$B$BDie Bronzedrachen dürfen den Lauf der Zeit nicht selbst lenken. Darum habe ich die Waage der Chronik aufgestellt: Wer ein Kapitel bis zu seinem Ende gegangen ist, entscheidet mit, wann das nächste beginnt.', 'Mein Name ist Deckard Cain. In meiner Welt – man nannte sie Sanktuario – war ich der letzte der Horadrim, eines Ordens von Magiern, der einst die Drei Übel jagte. Ich habe Bücher gehütet, als alle anderen Schwerter hielten, und ich habe gesehen, was geschieht, wenn niemand die Geschichte aufschreibt.$B$BAls meine eigene Zeit ablief, fand mich eine kleine Gnomin mit einer viel zu großen Sanduhr: Chromie vom Schwarm der Bronzedrachen. Nozdormu, der Zeitlose, wacht in den Höhlen der Zeit über die Zeitlinien dieser Welt. Er bat mich, die Chronik Azeroths zu führen – Kapitel für Kapitel, so wie sie wirklich geschieht.$B$BDie Bronzedrachen dürfen den Lauf der Zeit nicht selbst lenken. Darum habe ich die Waage der Chronik aufgestellt: Wer ein Kapitel bis zu seinem Ende gegangen ist, entscheidet mit, wann das nächste beginnt.', 0, 1, 1),
 (95206, '[Euer Gegenüber mustert Euch aufmerksam.] Deckard Cain schickt Euch? Dann wollt Ihr wissen, was auf uns zukommt. Fragt nur.', '[Euer Gegenüber mustert Euch aufmerksam.] Deckard Cain schickt Euch? Dann wollt Ihr wissen, was auf uns zukommt. Fragt nur.', 0, 1, 1),   -- Zeugen: eigener Gesprächstext statt Cains Gruß (SW-575)
 (95203, 'Die Chronik dieses Kapitels wird gerade geschrieben.', 'Die Chronik dieses Kapitels wird gerade geschrieben.', 0, 1, 1),
 (95204, 'Was hinter der Waage liegt, steht noch nicht in der Chronik.', 'Was hinter der Waage liegt, steht noch nicht in der Chronik.', 0, 1, 1),
 (95205, 'Die Waage der Chronik ist einfach – und unerbittlich.$B$BWer einen Helden auf der höchsten Stufe des Kapitels hat und dessen Endgegner bezwungen hat, erhält von mir einen versiegelten Brief. Folgt ihm: Ihr hört einen Zeugen an, der vom nächsten Kapitel berichtet, und dann legt Ihr Euer Gewicht in eine der beiden Schalen.$B$B„Das Tor aufstoßen“ – und das nächste Kapitel beginnt nach einigen Tagen der Vorbereitung. Ganz Azeroth erfährt Euren Namen.$B„Die Gegenwart bewahren“ – und die Welt verweilt. Die Waage bleibt offen, und der nächste Held darf erneut entscheiden.$B$BJeder Bund von Gefährten entscheidet nur einmal je Kapitel, ganz gleich, mit welchem Helden. Beide Wege werden belohnt. Auch die vielen Abenteurer, die nur ihren eigenen Pfaden folgen, haben eine Meinung – ich schreibe sie auf. Entscheiden aber dürfen nur jene, die mich aufsuchen.', 'Die Waage der Chronik ist einfach – und unerbittlich.$B$BWer einen Helden auf der höchsten Stufe des Kapitels hat und dessen Endgegner bezwungen hat, erhält von mir einen versiegelten Brief. Folgt ihm: Ihr hört einen Zeugen an, der vom nächsten Kapitel berichtet, und dann legt Ihr Euer Gewicht in eine der beiden Schalen.$B$B„Das Tor aufstoßen“ – und das nächste Kapitel beginnt nach einigen Tagen der Vorbereitung. Ganz Azeroth erfährt Euren Namen.$B„Die Gegenwart bewahren“ – und die Welt verweilt. Die Waage bleibt offen, und der nächste Held darf erneut entscheiden.$B$BJeder Bund von Gefährten entscheidet nur einmal je Kapitel, ganz gleich, mit welchem Helden. Beide Wege werden belohnt. Auch die vielen Abenteurer, die nur ihren eigenen Pfaden folgen, haben eine Meinung – ich schreibe sie auf. Entscheiden aber dürfen nur jene, die mich aufsuchen.', 0, 1, 1);
-- 95200, 95203, 95204 setzt sw phase_sql je Kapitel aus sw_chronik_kapitel
DELETE FROM gossip_menu WHERE MenuID BETWEEN 95200 AND 95206;
INSERT INTO gossip_menu (MenuID, TextID) VALUES (95200, 95200), (95201, 95201), (95202, 95202), (95203, 95203), (95204, 95204), (95205, 95205), (95206, 95206);

-- ---------------------------------------------------------------- Gegenstände
DELETE FROM item_template WHERE entry IN (952001, 952002, 952003, 952004);
INSERT INTO item_template (entry, class, subclass, name, displayid, Quality, Flags, BuyPrice, SellPrice, InventoryType, AllowableClass, AllowableRace,
  ItemLevel, RequiredLevel, maxcount, stackable, bonding, description, startquest, Material, sheath) VALUES
 (952001, 12, 0, 'Versiegelter Brief von Deckard Cain', 3020, 1, 0, 0, 0, 0, -1, -1, 1, 0, 1, 1, 4, 'Das Siegel zeigt das Zeichen der Horadrim.', 95201, 4, 0),   -- Allianz; 3020 = INV_Letter_15 (34749 fehlte im Client, SW-540)
 (952004, 12, 0, 'Versiegelter Brief von Deckard Cain', 3020, 1, 0, 0, 0, 0, -1, -1, 1, 0, 1, 1, 4, 'Das Siegel zeigt das Zeichen der Horadrim.', 95206, 4, 0),   -- Horde
 (952002, 15, 0, 'Kompass des Wegbereiters', 43092, 4, 0, 0, 0, 0, -1, -1, 1, 0, 1, 1, 1, 'Die Nadel zeigt stets dorthin, wo die Geschichte weitergeht. Ein Andenken an die Waage der Chronik.', 0, 1, 0),
 (952003, 15, 0, 'Sanduhr des Hüters', 43101, 4, 0, 0, 0, 0, -1, -1, 1, 0, 1, 1, 1, 'Der Sand rinnt langsamer, solange man ihn ansieht. Ein Andenken an die Waage der Chronik.', 0, 1, 0);
DELETE FROM item_template_locale WHERE ID IN (952001, 952002, 952003, 952004);
INSERT INTO item_template_locale (ID, locale, Name, Description) VALUES
 (952001, 'deDE', 'Versiegelter Brief von Deckard Cain', 'Das Siegel zeigt das Zeichen der Horadrim.'),
 (952004, 'deDE', 'Versiegelter Brief von Deckard Cain', 'Das Siegel zeigt das Zeichen der Horadrim.'),
 (952002, 'deDE', 'Kompass des Wegbereiters', 'Die Nadel zeigt stets dorthin, wo die Geschichte weitergeht. Ein Andenken an die Waage der Chronik.'),
 (952003, 'deDE', 'Sanduhr des Hüters', 'Der Sand rinnt langsamer, solange man ihn ansieht. Ein Andenken an die Waage der Chronik.');

-- ---------------------------------------------------------------- Quests (Texte setzt phase_sql je Kapitel)
DELETE FROM quest_template WHERE ID BETWEEN 95201 AND 95206;
-- QuestSortID -400 = eigene Questlog-Kategorie „Chronik“ (client/patches/dbc, patch-deDE-t.MPQ + Server-DBC; 0 zeigte „Missing header! (quest designers)“, SW-576)
INSERT INTO quest_template (ID, QuestType, QuestLevel, MinLevel, QuestSortID, QuestInfoID, Flags, AllowableRaces, RewardMoney, RewardItem1, RewardAmount1,
  LogTitle, LogDescription, QuestDescription, QuestCompletionLog) VALUES
 (95201, 2, -1, 1, -400, 0, 0, 1101, 0, 0, 0,      'Ein Brief von Deckard Cain', 'Sprecht mit Deckard Cain in der Königlichen Bibliothek von Sturmwind.', '', ''),
 (95206, 2, -1, 1, -400, 0, 0, 690,  0, 0, 0,      'Ein Brief von Deckard Cain', 'Sprecht mit Deckard Cain in der Feste Grommash in Orgrimmar.', '', ''),
 (95202, 2, -1, 1, -400, 0, 0, 1101, 0, 0, 0,      'Zeugnis', '', '', 'Kehrt zu Deckard Cain zurück.'),
 (95203, 2, -1, 1, -400, 0, 0, 690,  0, 0, 0,      'Zeugnis', '', '', 'Kehrt zu Deckard Cain zurück.'),
 (95204, 2, -1, 1, -400, 0, 0, 0,    0, 952002, 1, 'Die Waage der Chronik: Das Tor aufstoßen', 'Sagt Deckard Cain, dass das nächste Kapitel beginnen soll.', '', ''),
 (95205, 2, -1, 1, -400, 0, 0, 0,    0, 952003, 1, 'Die Waage der Chronik: Die Gegenwart bewahren', 'Sagt Deckard Cain, dass die Welt noch verweilen soll.', '', '');
DELETE FROM quest_template_addon WHERE ID BETWEEN 95201 AND 95206;
INSERT INTO quest_template_addon (ID, PrevQuestID, ExclusiveGroup, SpecialFlags) VALUES
 (95201, 0, 0, 0), (95206, 0, 0, 0), (95202, 95201, 0, 2), (95203, 95206, 0, 2), (95204, 0, 95204, 0), (95205, 0, 95204, 0);
DELETE FROM quest_template_locale WHERE ID BETWEEN 95201 AND 95206;
INSERT INTO quest_template_locale (ID, locale, Title, Details, Objectives, EndText, CompletedText) VALUES
 (95201, 'deDE', 'Ein Brief von Deckard Cain', '', 'Sprecht mit Deckard Cain in der Königlichen Bibliothek von Sturmwind.', '', ''),
 (95206, 'deDE', 'Ein Brief von Deckard Cain', '', 'Sprecht mit Deckard Cain in der Feste Grommash in Orgrimmar.', '', ''),
 (95202, 'deDE', 'Zeugnis', '', '', '', 'Kehrt zu Deckard Cain zurück.'),
 (95203, 'deDE', 'Zeugnis', '', '', '', 'Kehrt zu Deckard Cain zurück.'),
 (95204, 'deDE', 'Die Waage der Chronik: Das Tor aufstoßen', '', 'Sagt Deckard Cain, dass das nächste Kapitel beginnen soll.', '', ''),
 (95205, 'deDE', 'Die Waage der Chronik: Die Gegenwart bewahren', '', 'Sagt Deckard Cain, dass die Welt noch verweilen soll.', '', '');
DELETE FROM quest_offer_reward WHERE ID BETWEEN 95201 AND 95206;
INSERT INTO quest_offer_reward (ID, Emote1, RewardText) VALUES (95201, 1, ''), (95206, 1, ''), (95202, 1, ''), (95203, 1, ''), (95204, 1, ''), (95205, 1, '');
DELETE FROM quest_offer_reward_locale WHERE ID BETWEEN 95201 AND 95206;
INSERT INTO quest_offer_reward_locale (ID, locale, RewardText) VALUES (95201, 'deDE', ''), (95206, 'deDE', ''), (95202, 'deDE', ''), (95203, 'deDE', ''), (95204, 'deDE', ''), (95205, 'deDE', '');
DELETE FROM quest_request_items WHERE ID IN (95202, 95203);
INSERT INTO quest_request_items (ID, EmoteOnComplete, EmoteOnIncomplete, CompletionText) VALUES
 (95202, 1, 1, 'Habt Ihr mit dem Zeugen gesprochen?'), (95203, 1, 1, 'Habt Ihr mit dem Zeugen gesprochen?');
DELETE FROM quest_request_items_locale WHERE ID IN (95202, 95203);
INSERT INTO quest_request_items_locale (ID, locale, CompletionText) VALUES
 (95202, 'deDE', 'Habt Ihr mit dem Zeugen gesprochen?'), (95203, 'deDE', 'Habt Ihr mit dem Zeugen gesprochen?');

DELETE FROM creature_queststarter WHERE quest BETWEEN 95201 AND 95206;
INSERT INTO creature_queststarter (id, quest) VALUES (9520001, 95202), (9520001, 95203), (9520001, 95204), (9520001, 95205);
DELETE FROM creature_questender WHERE quest BETWEEN 95201 AND 95206;
INSERT INTO creature_questender (id, quest) VALUES (9520001, 95201), (9520001, 95206), (9520001, 95202), (9520001, 95203), (9520001, 95204), (9520001, 95205);

-- Die Waage erst nach dem Zeugnis (Allianz ODER Horde)
DELETE FROM conditions WHERE SourceTypeOrReferenceId = 19 AND SourceEntry IN (95204, 95205);
INSERT INTO conditions (SourceTypeOrReferenceId, SourceGroup, SourceEntry, SourceId, ElseGroup, ConditionTypeOrReference, ConditionTarget, ConditionValue1, ConditionValue2, ConditionValue3, NegativeCondition, ErrorType, ErrorTextId, ScriptName, Comment) VALUES
 (19, 0, 95204, 0, 0, 8, 0, 95202, 0, 0, 0, 0, 0, '', 'SW-304 Waage nach dem Zeugnis (Allianz)'),
 (19, 0, 95204, 0, 1, 8, 0, 95203, 0, 0, 0, 0, 0, '', 'SW-304 Waage nach dem Zeugnis (Horde)'),
 (19, 0, 95205, 0, 0, 8, 0, 95202, 0, 0, 0, 0, 0, '', 'SW-304 Waage nach dem Zeugnis (Allianz)'),
 (19, 0, 95205, 0, 1, 8, 0, 95203, 0, 0, 0, 0, 0, '', 'SW-304 Waage nach dem Zeugnis (Horde)');
