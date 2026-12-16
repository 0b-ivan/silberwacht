-- SW-403: Startwarnungen der Welt-DB beseitigen, ohne das Verhalten zu ändern.
--
-- 1) NPCBots-Reste 70101–70595: Der Repack-Dump enthält die Kreaturvorlagen der NPCBots-Erweiterung
--    (Todesritter, Dreadlord, Necromancer, Dark Ranger … samt Begleitern). Die Erweiterung ist bei uns
--    nicht eingebaut, keine Vorlage ist gespawnt. Der Core meldete bei jedem Start 170× „invalid unit_class“
--    (NPCBots-Klassen 3,5,6,7,9,11 gibt es für Kreaturen nicht) und setzte selbst auf 1 (Krieger);
--    dazu rund 30× „Script named '…_bot' … has no code“. Wir schreiben genau das fest, was der Core ohnehin tut.
--    Nur der Bereich 70000–71000: npc_ulduar_emergency_fire_bot (34147) ist ein echtes Skript.
SET NAMES utf8mb4;

UPDATE `creature_template` SET `unit_class` = 1
 WHERE `entry` BETWEEN 70000 AND 71000 AND `unit_class` NOT IN (1, 2, 4, 8);

UPDATE `creature_template` SET `ScriptName` = ''
 WHERE `entry` BETWEEN 70000 AND 71000 AND `ScriptName` REGEXP '_bot$';

-- Dazu die Grundwerte je Stufe für die NPCBots-Klassen 3,5,6,7,9,11 (600 Zeilen): Der Core kennt nur 1,2,4,8
-- und überspringt den Rest mit „Creature base stats for level N has invalid class N“ – also ungenutzt.
DELETE FROM `creature_classlevelstats` WHERE `class` NOT IN (1, 2, 4, 8);

-- 2) Turnierherold 93100 (mod-sw-turnier) ist eine Kopie von „Herald“ 14848 und erbte dessen
--    difficulty_entry_1 = 22557 → „Creature (Entry: 22557) already listed as `difficulty_entry_1` for another entry“.
--    Der Herold verschickt nur Briefe, eine heroische Variante braucht er nicht.
UPDATE `creature_template` SET `difficulty_entry_1` = 0, `difficulty_entry_2` = 0, `difficulty_entry_3` = 0
 WHERE `entry` = 93100 AND (`difficulty_entry_1` <> 0 OR `difficulty_entry_2` <> 0 OR `difficulty_entry_3` <> 0);

-- 3) Gegenstand 70000 „Flightmaster Whistle“: Rest der Erweiterung mod-flightmaster-whistle (bei uns nicht eingebaut).
--    Kein Händler, kein Loot, niemand besitzt ihn → „Script named 'flightmaster_whistle' … has no code“.
UPDATE `item_template` SET `ScriptName` = '' WHERE `entry` = 70000 AND `ScriptName` = 'flightmaster_whistle';
