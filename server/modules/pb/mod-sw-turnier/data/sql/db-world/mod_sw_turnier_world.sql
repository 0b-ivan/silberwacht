-- mod-sw-turnier: Turnierherold (Absender der Briefe) und Wanderpokal.
-- Beide als Kopie vorhandener Einträge, damit der Client Modell und Symbol schon kennt (kein Client-Patch nötig).
SET NAMES utf8mb4;

-- Turnierherold 93100 = Kopie von „Herald“ (14848)
DROP TEMPORARY TABLE IF EXISTS `sw_t_ct`;
CREATE TEMPORARY TABLE `sw_t_ct` SELECT * FROM `creature_template` WHERE `entry` = 14848;
UPDATE `sw_t_ct` SET `entry` = 93100, `name` = 'Turnierherold', `subname` = 'Arena von Silberwacht', `npcflag` = 0, `ScriptName` = '', `difficulty_entry_1` = 0, `difficulty_entry_2` = 0, `difficulty_entry_3` = 0;
INSERT IGNORE INTO `creature_template` SELECT * FROM `sw_t_ct`;
DROP TEMPORARY TABLE `sw_t_ct`;

DROP TEMPORARY TABLE IF EXISTS `sw_t_ctm`;
CREATE TEMPORARY TABLE `sw_t_ctm` SELECT * FROM `creature_template_model` WHERE `CreatureID` = 14848;
UPDATE `sw_t_ctm` SET `CreatureID` = 93100;
INSERT IGNORE INTO `creature_template_model` SELECT * FROM `sw_t_ctm`;
DROP TEMPORARY TABLE `sw_t_ctm`;

-- Wanderpokal 93100 = Kopie von „Trophy of the Crusade“ (47242), legendär, seelengebunden, einzigartig, wertlos
DROP TEMPORARY TABLE IF EXISTS `sw_t_it`;
CREATE TEMPORARY TABLE `sw_t_it` SELECT * FROM `item_template` WHERE `entry` = 47242;
UPDATE `sw_t_it` SET `entry` = 93100, `name` = 'Wanderpokal von Silberwacht', `Quality` = 5, `bonding` = 1,
  `maxcount` = 1, `stackable` = 1, `BuyPrice` = 0, `SellPrice` = 0, `ItemLevel` = 1, `RequiredLevel` = 0,
  `spellid_1` = 0, `spellid_2` = 0, `spellid_3` = 0, `spellid_4` = 0, `spellid_5` = 0, `startquest` = 0,
  `description` = 'Getragen vom Kapitän des letzten Turniersiegers. Wandert zum nächsten Sieger.', `ScriptName` = '';
INSERT IGNORE INTO `item_template` SELECT * FROM `sw_t_it`;
DROP TEMPORARY TABLE `sw_t_it`;
