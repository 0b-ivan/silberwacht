SET NAMES utf8mb4;
-- Die Totenpforte (eigener Inhalt, 2026-11-11)
-- Verwalter Caice (2307) in Todesend bekommt Dialog + Quest 92300. Das Mausoleum hinter ihm
-- ist die „Totenpforte“ in die Grüfte von Karazhan. Caice begleitet den Spieler hinunter
-- (Phase 2, damit die Stufe-70-Geister der Quest 9824 unsichtbar bleiben), dort Hinterhalt,
-- Särge mit Registerseiten und Endgegnerin Hedda Brandt. Ablauf: lua_scripts/Totenpforte.lua.
-- Eigene IDs: creature/item/gameobject/quest 92300–92303, npc_text/page_text 923000–923011.
-- Punkte 2026-11-11 auf Wegpunkte der Blizzard-Geister (Unliving Resident) gelegt: in diesem Teil
-- der Grüfte fehlt die mmaps-Kachel 0005235, das Navmesh weiter westlich liegt unter dem Gebirge.
-- Idempotent: eigene Einträge werden gelöscht und neu geschrieben; Punkte-Tabelle bleibt.

-- ---------------------------------------------------------------- Punkte (per GM-Befehl änderbar)
CREATE TABLE IF NOT EXISTS sw_totenpforte_punkt (
  name VARCHAR(32) NOT NULL PRIMARY KEY,
  x FLOAT NOT NULL, y FLOAT NOT NULL, z FLOAT NOT NULL, o FLOAT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO sw_totenpforte_punkt (name,x,y,z,o) VALUES
 ('ankunft',   -11165.0, -1966.0, 22.9, 5.9),
 ('hinterhalt',-11100.6, -1966.5,  2.6, 0),
 ('grab',      -11094.6, -1892.8,  2.2, 0),
 ('sarg1',     -11106.1, -1917.0,  1.9, 0),
 ('sarg2',     -11071.2, -1893.6, -0.6, 0),
 ('sarg3',     -11052.0, -1932.3, -5.2, 0),
 ('kammer',    -11134.2, -1905.9, -13.2, 0),
 ('rueckkehr',   1702.0,  1556.0, 124.0, 3.14);

-- ---------------------------------------------------------------- Caice in Todesend
-- Abgeschaltet seit 2026-11-11 (Wunsch des Users). Zum Einschalten: diese Zeile durch
--   UPDATE creature_template SET npcflag = npcflag | 3 WHERE entry = 2307 AND (npcflag & 3) <> 3;
-- ersetzen, die beiden Quest-Zuordnungen für Caice unten wieder einkommentieren, den disables-Eintrag
-- unten entfernen und in lua_scripts/Totenpforte.lua AKTIV = true setzen.
UPDATE creature_template SET npcflag = npcflag & ~3 WHERE entry = 2307 AND (npcflag & 3) <> 0;

-- ---------------------------------------------------------------- Kreaturen
DELETE FROM creature_template       WHERE entry BETWEEN 92300 AND 92303;
DELETE FROM creature_template_model WHERE CreatureID BETWEEN 92300 AND 92303;
DELETE FROM creature_template_locale WHERE entry BETWEEN 92300 AND 92303;

DROP TEMPORARY TABLE IF EXISTS tmp_tp_ct;
CREATE TEMPORARY TABLE tmp_tp_ct SELECT * FROM creature_template WHERE entry = 2307;
UPDATE tmp_tp_ct SET entry=92300, name='Caretaker Caice', subname=NULL, minlevel=12, maxlevel=12,
  faction=68, npcflag=1, unit_flags=0, unit_flags2=2048, flags_extra=0, detection_range=0,
  HealthModifier=6, DamageModifier=1.6, ArmorModifier=1.5, ExperienceModifier=0, lootid=0,
  AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_tp_ct;

DROP TEMPORARY TABLE tmp_tp_ct;
CREATE TEMPORARY TABLE tmp_tp_ct SELECT * FROM creature_template WHERE entry = 1520;
UPDATE tmp_tp_ct SET entry=92301, name='Rattling Bones', subname=NULL, minlevel=10, maxlevel=11,
  faction=21, npcflag=0, unit_flags=0, AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_tp_ct;

DROP TEMPORARY TABLE tmp_tp_ct;
CREATE TEMPORARY TABLE tmp_tp_ct SELECT * FROM creature_template WHERE entry = 1532;
UPDATE tmp_tp_ct SET entry=92302, name='Restless Refugee', subname=NULL, minlevel=10, maxlevel=11,
  faction=21, npcflag=0, unit_flags=0, lootid=0, mingold=0, maxgold=0, AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_tp_ct;

DROP TEMPORARY TABLE tmp_tp_ct;
CREATE TEMPORARY TABLE tmp_tp_ct SELECT * FROM creature_template WHERE entry = 1532;
UPDATE tmp_tp_ct SET entry=92303, name='Hedda Brandt', subname='The Walled-In', minlevel=12, maxlevel=12,
  faction=21, npcflag=0, unit_flags=0, `rank`=1, unit_class=8, HealthModifier=3.5, DamageModifier=1.3,
  ManaModifier=3, lootid=0, mingold=300, maxgold=700, AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_tp_ct;
DROP TEMPORARY TABLE tmp_tp_ct;

INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability) VALUES
 (92300, 0, 3522, 1, 1),
 (92301, 0, 200, 1, 1),
 (92302, 0, 10478, 1, 1), (92302, 1, 10483, 1, 1),
 (92303, 0, 8782, 1, 1);

INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (92300, 'deDE', 'Verwalter Caice', NULL),
 (92301, 'deDE', 'Klappernde Gebeine', NULL),
 (92302, 'deDE', 'Ruheloser Flüchtling', NULL),
 (92303, 'deDE', 'Hedda Brandt', 'Die Eingemauerte');

-- ---------------------------------------------------------------- Gegenstände
DELETE FROM item_template        WHERE entry BETWEEN 92300 AND 92302;
DELETE FROM item_template_locale WHERE ID    BETWEEN 92300 AND 92302;

DROP TEMPORARY TABLE IF EXISTS tmp_tp_it;
CREATE TEMPORARY TABLE tmp_tp_it SELECT * FROM item_template WHERE entry = 916;
UPDATE tmp_tp_it SET entry=92300, name='Page from the Register of the Dead',
  description='Written in a careful, old-fashioned hand.', PageText=923000, startquest=0,
  bonding=4, maxcount=3, stackable=3, VerifiedBuild=0;
INSERT INTO item_template SELECT * FROM tmp_tp_it;

DROP TEMPORARY TABLE tmp_tp_it;
CREATE TEMPORARY TABLE tmp_tp_it SELECT * FROM item_template WHERE entry = 4701;
UPDATE tmp_tp_it SET entry=92301, name='Morvanne Burial Shroud', description='It smells of candle wax and dust.',
  bonding=1, Flags=0, stat_type1=7, stat_value1=2, stat_type2=3, stat_value2=2, VerifiedBuild=0;
INSERT INTO item_template SELECT * FROM tmp_tp_it;

DROP TEMPORARY TABLE tmp_tp_it;
CREATE TEMPORARY TABLE tmp_tp_it SELECT * FROM item_template WHERE entry = 20906;
UPDATE tmp_tp_it SET entry=92302, name='Signet of House Morvanne', description='A raven above a closed door.',
  bonding=1, Flags=0, stat_type1=5, stat_value1=2, stat_type2=6, stat_value2=2, VerifiedBuild=0;
INSERT INTO item_template SELECT * FROM tmp_tp_it;
DROP TEMPORARY TABLE tmp_tp_it;

INSERT INTO item_template_locale (ID, locale, Name, Description) VALUES
 (92300, 'deDE', 'Seite aus dem Totenregister', 'In sorgfältiger, altmodischer Handschrift.'),
 (92301, 'deDE', 'Leichentuch der Morvannes', 'Es riecht nach Kerzenwachs und Staub.'),
 (92302, 'deDE', 'Siegelring des Hauses Morvanne', 'Ein Rabe über einer geschlossenen Tür.');

DELETE FROM page_text        WHERE ID = 923000;
DELETE FROM page_text_locale WHERE ID = 923000;
INSERT INTO page_text (ID, Text, NextPageID) VALUES (923000,
'Register of the Dead of Deathknell, kept by Caice, caretaker of House Morvanne.\n\nPassed through the gate in the year of the plague:\n\nOstwald, miller, with his wife Grete and the children Jan and Lieschen.\n\nFather Lindhorst, who rang the bell.\n\nHedda Brandt, teacher. Afraid of the dark. I gave her a candle.\n\nThe remaining lines have been eaten by damp and mould.', 0);
INSERT INTO page_text_locale (ID, locale, Text) VALUES (923000, 'deDE',
'Totenregister von Todesend, geführt von Caice, Verwalter des Hauses Morvanne.\n\nDurch die Pforte gegangen im Jahr der Seuche:\n\nOstwald, Müller, mit Frau Grete und den Kindern Jan und Lieschen.\n\nPater Lindhorst, der die Totenglocke läutete.\n\nHedda Brandt, Lehrerin. Fürchtet die Dunkelheit. Ich habe ihr eine Kerze mitgegeben.\n\nDie übrigen Zeilen hat der Moder gefressen.');

-- ---------------------------------------------------------------- Sarg (wird vom Skript beschworen)
DELETE FROM gameobject_template        WHERE entry = 92300;
DELETE FROM gameobject_template_addon  WHERE entry = 92300;
DELETE FROM gameobject_template_locale WHERE entry = 92300;
DELETE FROM gameobject_loot_template   WHERE Entry = 92300;
DROP TEMPORARY TABLE IF EXISTS tmp_tp_go;
CREATE TEMPORARY TABLE tmp_tp_go SELECT * FROM gameobject_template WHERE entry = 184810;
UPDATE tmp_tp_go SET entry=92300, name='Dusty Coffin', Data1=92300, Data2=0, Data3=1, Data8=92300, VerifiedBuild=0;
INSERT INTO gameobject_template SELECT * FROM tmp_tp_go;
DROP TEMPORARY TABLE tmp_tp_go;
INSERT INTO gameobject_template_addon (entry, faction, flags, mingold, maxgold) VALUES (92300, 0, 4, 0, 0);
INSERT INTO gameobject_template_locale (entry, locale, name, castBarCaption) VALUES (92300, 'deDE', 'Verstaubter Sarg', '');
INSERT INTO gameobject_loot_template (Entry, Item, Reference, Chance, QuestRequired, LootMode, GroupId, MinCount, MaxCount, Comment)
VALUES (92300, 92300, 0, 100, 1, 1, 0, 1, 1, 'Totenpforte - Seite aus dem Totenregister');

-- ---------------------------------------------------------------- Gossip-Texte
DELETE FROM npc_text        WHERE ID BETWEEN 923000 AND 923011;
DELETE FROM npc_text_locale WHERE ID BETWEEN 923000 AND 923011;
INSERT INTO npc_text (ID, text0_0, text0_1, Probability0) VALUES
 (923000, 'You are staring at the mausoleum. Everyone does. But nobody ever asks why the door has no handle.', 'You are staring at the mausoleum. Everyone does. But nobody ever asks why the door has no handle.', 1),
 (923001, 'It is not a tomb. It is a gate.\n\nHouse Morvanne once danced at the court of Karazhan, back when there was still music in the tower. The master of Karazhan gave Lady Isolde Morvanne a strange gift: a passage. Whoever was laid to rest in this mausoleum would sleep in the crypts beneath his tower, far away from wars and grave robbers.\n\nI was their caretaker. For eighteen years I oiled this door and wrote every name into the register of the dead.', 'It is not a tomb. It is a gate.\n\nHouse Morvanne once danced at the court of Karazhan, back when there was still music in the tower. The master of Karazhan gave Lady Isolde Morvanne a strange gift: a passage. Whoever was laid to rest in this mausoleum would sleep in the crypts beneath his tower, far away from wars and grave robbers.\n\nI was their caretaker. For eighteen years I oiled this door and wrote every name into the register of the dead.', 1),
 (923002, 'The people of Deathknell came to me. Ostwald the miller and his family. Father Lindhorst, who rang our bell. Hedda Brandt, the teacher, who was afraid of the dark.\n\nThe Scourge was already at the mill. So I opened the gate. Down in Karazhan, I thought, they would be safe. Then I locked the seal so nothing could follow them.\n\nThree days later I was dead. I still wear the key around my neck. The plague took my flesh. It did not take the key.', 'The people of Deathknell came to me. Ostwald the miller and his family. Father Lindhorst, who rang our bell. Hedda Brandt, the teacher, who was afraid of the dark.\n\nThe Scourge was already at the mill. So I opened the gate. Down in Karazhan, I thought, they would be safe. Then I locked the seal so nothing could follow them.\n\nThree days later I was dead. I still wear the key around my neck. The plague took my flesh. It did not take the key.', 1),
 (923003, 'So you hear it too. Ever since the magic in Karazhan grew restless again, it gets louder every night.\n\nBut you are still too green to come down there with me. Whatever waits below has torn apart stronger folk than you. Come back when you have reached level 10.', 'So you hear it too. Ever since the magic in Karazhan grew restless again, it gets louder every night.\n\nBut you are still too green to come down there with me. Whatever waits below has torn apart stronger folk than you. Come back when you have reached level 10.', 1),
 (923004, 'Caice touches the key on its cord around his neck.\n\n"Say the word and I open it. Stay close to me down there."', 'Caice touches the key on its cord around his neck.\n\n"Say the word and I open it. Stay close to me down there."', 1),
 (923005, 'Every night I read their names aloud. Since then it has been quiet behind the door.', 'Every night I read their names aloud. Since then it has been quiet behind the door.', 1),
 (923006, 'So you hear it too. Ever since the magic in Karazhan grew restless again, it gets louder every night. The lords in the Undercity laugh at me.\n\nBut you... you look like someone who could help an old caretaker.', 'So you hear it too. Ever since the magic in Karazhan grew restless again, it gets louder every night. The lords in the Undercity laugh at me.\n\nBut you... you look like someone who could help an old caretaker.', 1),
 (923010, 'Caice holds up his lantern. Its light barely reaches the walls.\n\n"Stay close. And when you have had enough, say so. The key opens the gate in both directions."', 'Caice holds up his lantern. Its light barely reaches the walls.\n\n"Stay close. And when you have had enough, say so. The key opens the gate in both directions."', 1),
 (923011, '"They are sleeping. For the first time in years, they are sleeping."\n\nCaice wipes at the corner of his eye, although there have been no tears there for a long time.\n\n"Let us go home."', '"They are sleeping. For the first time in years, they are sleeping."\n\nCaice wipes at the corner of his eye, although there have been no tears there for a long time.\n\n"Let us go home."', 1);

INSERT INTO npc_text_locale (ID, Locale, Text0_0, Text0_1) VALUES
 (923000, 'deDE', 'Ihr starrt das Mausoleum an. Alle tun das. Aber niemand fragt je, warum die Tür keine Klinke hat.', 'Ihr starrt das Mausoleum an. Alle tun das. Aber niemand fragt je, warum die Tür keine Klinke hat.'),
 (923001, 'deDE', 'Es ist kein Grab. Es ist eine Pforte.\n\nDas Haus Morvanne tanzte einst am Hof von Karazhan, damals, als im Turm noch Musik spielte. Der Herr von Karazhan machte Lady Isolde Morvanne ein seltsames Geschenk: einen Durchgang. Wer in diesem Mausoleum beigesetzt wurde, sollte in den Grüften unter seinem Turm ruhen – weit fort von Kriegen und Grabräubern.\n\nIch war ihr Verwalter. Achtzehn Jahre lang habe ich diese Tür geölt und jeden Namen ins Totenregister geschrieben.', 'Es ist kein Grab. Es ist eine Pforte.\n\nDas Haus Morvanne tanzte einst am Hof von Karazhan, damals, als im Turm noch Musik spielte. Der Herr von Karazhan machte Lady Isolde Morvanne ein seltsames Geschenk: einen Durchgang. Wer in diesem Mausoleum beigesetzt wurde, sollte in den Grüften unter seinem Turm ruhen – weit fort von Kriegen und Grabräubern.\n\nIch war ihr Verwalter. Achtzehn Jahre lang habe ich diese Tür geölt und jeden Namen ins Totenregister geschrieben.'),
 (923002, 'deDE', 'Die Leute aus Todesend kamen zu mir. Ostwald, der Müller, mit seiner Familie. Pater Lindhorst, der unsere Glocke läutete. Hedda Brandt, die Lehrerin, die sich vor der Dunkelheit fürchtete.\n\nDie Geißel stand schon an der Mühle. Also öffnete ich die Pforte. Unten in Karazhan, dachte ich, sind sie sicher. Dann verschloss ich das Siegel, damit ihnen nichts folgen konnte.\n\nDrei Tage später war ich tot. Den Schlüssel trage ich noch immer um den Hals. Die Seuche hat mir das Fleisch genommen. Den Schlüssel nicht.', 'Die Leute aus Todesend kamen zu mir. Ostwald, der Müller, mit seiner Familie. Pater Lindhorst, der unsere Glocke läutete. Hedda Brandt, die Lehrerin, die sich vor der Dunkelheit fürchtete.\n\nDie Geißel stand schon an der Mühle. Also öffnete ich die Pforte. Unten in Karazhan, dachte ich, sind sie sicher. Dann verschloss ich das Siegel, damit ihnen nichts folgen konnte.\n\nDrei Tage später war ich tot. Den Schlüssel trage ich noch immer um den Hals. Die Seuche hat mir das Fleisch genommen. Den Schlüssel nicht.'),
 (923003, 'deDE', 'Ihr hört es also auch. Seit die Magie in Karazhan wieder unruhig ist, wird es jede Nacht lauter.\n\nAber Ihr seid noch zu grün, um mit mir hinunterzusteigen. Was da unten wartet, hat schon Stärkere als Euch zerrissen. Kommt wieder, wenn Ihr Stufe 10 erreicht habt.', 'Ihr hört es also auch. Seit die Magie in Karazhan wieder unruhig ist, wird es jede Nacht lauter.\n\nAber Ihr seid noch zu grün, um mit mir hinunterzusteigen. Was da unten wartet, hat schon Stärkere als Euch zerrissen. Kommt wieder, wenn Ihr Stufe 10 erreicht habt.'),
 (923004, 'deDE', 'Caice berührt den Schlüssel, der an einer Schnur um seinen Hals hängt.\n\n„Ein Wort von Euch, und ich schließe auf. Bleibt dort unten dicht bei mir.“', 'Caice berührt den Schlüssel, der an einer Schnur um seinen Hals hängt.\n\n„Ein Wort von Euch, und ich schließe auf. Bleibt dort unten dicht bei mir.“'),
 (923005, 'deDE', 'Jede Nacht lese ich ihre Namen vor. Seitdem ist es still hinter der Tür.', 'Jede Nacht lese ich ihre Namen vor. Seitdem ist es still hinter der Tür.'),
 (923006, 'deDE', 'Ihr hört es also auch. Seit die Magie in Karazhan wieder unruhig ist, wird es jede Nacht lauter. Die Herren in Unterstadt lachen mich aus.\n\nAber Ihr ... Ihr seht aus, als könntet Ihr einem alten Verwalter helfen.', 'Ihr hört es also auch. Seit die Magie in Karazhan wieder unruhig ist, wird es jede Nacht lauter. Die Herren in Unterstadt lachen mich aus.\n\nAber Ihr ... Ihr seht aus, als könntet Ihr einem alten Verwalter helfen.'),
 (923010, 'deDE', 'Caice hebt seine Laterne. Ihr Licht reicht kaum bis an die Wände.\n\n„Bleibt dicht bei mir. Und wenn Ihr genug habt, sagt es. Der Schlüssel öffnet die Pforte in beide Richtungen.“', 'Caice hebt seine Laterne. Ihr Licht reicht kaum bis an die Wände.\n\n„Bleibt dicht bei mir. Und wenn Ihr genug habt, sagt es. Der Schlüssel öffnet die Pforte in beide Richtungen.“'),
 (923011, 'deDE', '„Sie schlafen. Zum ersten Mal seit Jahren schlafen sie.“\n\nCaice wischt sich über den Augenwinkel, obwohl dort längst keine Tränen mehr sind.\n\n„Lasst uns nach Hause gehen.“', '„Sie schlafen. Zum ersten Mal seit Jahren schlafen sie.“\n\nCaice wischt sich über den Augenwinkel, obwohl dort längst keine Tränen mehr sind.\n\n„Lasst uns nach Hause gehen.“');

-- ---------------------------------------------------------------- Quest
DELETE FROM quest_template               WHERE ID = 92300;
DELETE FROM quest_template_addon         WHERE ID = 92300;
DELETE FROM quest_template_locale        WHERE ID = 92300;
DELETE FROM quest_request_items          WHERE ID = 92300;
DELETE FROM quest_request_items_locale   WHERE ID = 92300;
DELETE FROM quest_offer_reward           WHERE ID = 92300;
DELETE FROM quest_offer_reward_locale    WHERE ID = 92300;
DELETE FROM creature_queststarter        WHERE quest = 92300;
DELETE FROM creature_questender          WHERE quest = 92300;

INSERT INTO quest_template (ID, QuestType, QuestLevel, MinLevel, QuestSortID, RewardXPDifficulty, RewardMoney,
  Flags, RewardChoiceItemID1, RewardChoiceItemQuantity1, RewardChoiceItemID2, RewardChoiceItemQuantity2,
  RewardFactionID1, RewardFactionValue1, AllowableRaces, LogTitle, LogDescription, QuestDescription,
  QuestCompletionLog, RequiredNpcOrGo1, RequiredNpcOrGoCount1, RequiredItemId1, RequiredItemCount1, ObjectiveText1)
VALUES (92300, 2, 12, 10, 85, 5, 1500, 8, 92301, 1, 92302, 1, 68, 5, 0,
  'The Gate of the Dead',
  'Accompany Caretaker Caice through the gate of the dead into the crypts of Karazhan. Find 3 Pages from the Register of the Dead and lay to rest whatever is scratching behind the gate.',
  'I locked them in down there, $N. I wanted to save them - and I buried them alive, in a crypt at the other end of the world.$B$BFor weeks now something has been scratching at the gate. The lords in the Undercity only laugh: a caretaker who is afraid of ghosts.$B$BI have the key. What I lack is the courage to go down alone. Come with me. We will see what is wrong, we will find the pages of my register so I know their names again - and then we will see who is scratching.',
  'Return to Caretaker Caice in Deathknell.',
  92303, 1, 92300, 3, 'Hedda Brandt laid to rest');

INSERT INTO quest_template_locale (ID, locale, Title, Details, Objectives, EndText, CompletedText, ObjectiveText1) VALUES
 (92300, 'deDE', 'Die Totenpforte',
  'Ich habe sie da unten eingeschlossen, $N. Ich wollte sie retten – und habe sie lebendig begraben, in einer Gruft am anderen Ende der Welt.$B$BSeit Wochen kratzt etwas an der Pforte. Die Herren in Unterstadt lachen nur: ein Verwalter, der sich vor Gespenstern fürchtet.$B$BIch habe den Schlüssel. Was mir fehlt, ist der Mut, allein hinunterzugehen. Begleitet mich. Wir sehen nach dem Rechten, wir suchen die Seiten meines Totenregisters, damit ich ihre Namen wieder weiß – und dann sehen wir nach, wer da kratzt.',
  'Begleitet Verwalter Caice durch die Totenpforte in die Grüfte von Karazhan. Findet 3 Seiten aus dem Totenregister und erlöst, was hinter der Pforte kratzt.',
  '', 'Kehrt zu Verwalter Caice in Todesend zurück.', 'Hedda Brandt erlöst');

INSERT INTO quest_request_items (ID, EmoteOnComplete, EmoteOnIncomplete, CompletionText) VALUES
 (92300, 1, 1, 'Do you have the pages? I can still see their faces. Only the names... the names are gone.');
INSERT INTO quest_request_items_locale (ID, locale, CompletionText) VALUES
 (92300, 'deDE', 'Habt Ihr die Seiten? Ich sehe ihre Gesichter noch vor mir. Nur die Namen ... die Namen sind fort.');
INSERT INTO quest_offer_reward (ID, Emote1, RewardText) VALUES
 (92300, 1, 'Hedda Brandt. I promised her she would be home again within a week.$B$BNow I remember every name. I will write them into a new register and read them aloud every night. This time I will lock no one in.$B$BTake this. It has lain with the dead long enough.');
INSERT INTO quest_offer_reward_locale (ID, locale, RewardText) VALUES
 (92300, 'deDE', 'Hedda Brandt. Ich habe ihr versprochen, dass sie in einer Woche wieder zu Hause ist.$B$BJetzt weiß ich wieder jeden Namen. Ich schreibe sie in ein neues Register und lese sie jede Nacht vor. Diesmal schließe ich niemanden mehr ein.$B$BNehmt das hier. Es hat lange genug bei den Toten gelegen.');

-- Solange Caice abgeschaltet ist (npcflag ohne Questgeber), keine Zuordnung – sonst warnt der Core bei
-- jedem Start „npcflag does not include UNIT_NPC_FLAG_QUESTGIVER“ (SW-403). Zum Einschalten wieder aktiv machen:
-- INSERT INTO creature_queststarter (id, quest) VALUES (2307, 92300);
-- INSERT INTO creature_questender   (id, quest) VALUES (2307, 92300);

-- ---------------------------------------------------------------- Teleportziel für Tests: .tele Totenpforte
DELETE FROM game_tele WHERE id = 92300 OR name = 'Totenpforte';
INSERT INTO game_tele (id, position_x, position_y, position_z, orientation, map, name)
VALUES (92300, 1702.0, 1556.0, 124.0, 3.14, 0, 'Totenpforte');

-- ---------------------------------------------------------------- Quest gesperrt (abgeschaltet)
DELETE FROM disables WHERE sourceType = 1 AND entry = 92300;
INSERT INTO disables (sourceType, entry, flags, params_0, params_1, comment)
VALUES (1, 92300, 0, '', '', 'Totenpforte - vorerst abgeschaltet');
