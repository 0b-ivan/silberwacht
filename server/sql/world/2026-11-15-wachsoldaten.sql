SET NAMES utf8mb4;
-- Wachsoldaten für den Wachdienst der Website (/stadtwache/, lua_scripts/Wachdienst.lua).
-- Je Belagerungsstadt eine Vorlage 9510000 + Stadt-ID (wie mod-city-siege/SW_EV_CITIES), kopiert von der echten Stadtwache
-- (Aussehen, Ausrüstung, Fraktion), aber Stufe 60 statt 75, ohne Wegbeschreibungs-Gossip und ohne SmartAI.
-- Nicht in der creature-Tabelle gespawnt: Wachdienst.lua beschwört sie zur Laufzeit (PerformIngameSpawn, nicht gespeichert).
-- Neue Vorlagen lädt der Core nur beim Start → nach dem ersten Einspielen einmal den Worldserver neu starten.
-- 9510010 (Horde) / 9510011 (Allianz): Soldaten eines Kriegsherrn – Aussehen wie das Belagerungsheer (17932/17919),
-- Stufe 58 normal statt Elite, Fraktion 83/84 wie die Angreifer von mod-city-siege.
-- Achtung: 9500001–9509999 gehören den Stadtbürgern (deren SQL löscht den ganzen Bereich).
DELETE FROM creature_template_locale WHERE entry BETWEEN 9510000 AND 9510019;
DELETE FROM creature_template_model WHERE CreatureID BETWEEN 9510000 AND 9510019;
DELETE FROM creature_equip_template WHERE CreatureID BETWEEN 9510000 AND 9510019;
DELETE FROM creature_template WHERE entry BETWEEN 9510000 AND 9510019;

DROP TEMPORARY TABLE IF EXISTS sw_ws_map;
CREATE TEMPORARY TABLE sw_ws_map (stadt TINYINT UNSIGNED, basis INT UNSIGNED, titel VARCHAR(64), title_en VARCHAR(64));
INSERT INTO sw_ws_map VALUES
 (0, 68,    'Stadtwache von Sturmwind',     'Stormwind City Watch'),
 (1, 5595,  'Stadtwache von Eisenschmiede', 'Ironforge City Watch'),
 (2, 4262,  'Stadtwache von Darnassus',     'Darnassus City Watch'),
 (3, 16733, 'Stadtwache der Exodar',        'Exodar City Watch'),
 (4, 3296,  'Stadtwache von Orgrimmar',     'Orgrimmar City Watch'),
 (5, 5624,  'Stadtwache von Unterstadt',    'Undercity City Watch'),
 (6, 3084,  'Stadtwache von Donnerfels',    'Thunder Bluff City Watch'),
 (7, 16222, 'Stadtwache von Silbermond',    'Silvermoon City Watch');

DROP TEMPORARY TABLE IF EXISTS sw_ws_tpl;
CREATE TEMPORARY TABLE sw_ws_tpl AS SELECT t.* FROM creature_template t JOIN sw_ws_map m ON m.basis = t.entry;
UPDATE sw_ws_tpl t JOIN sw_ws_map m ON m.basis = t.entry SET
  t.entry = 9510000 + m.stadt, t.name = 'Wachsoldat', t.subname = m.title_en, t.IconName = '', t.gossip_menu_id = 0, t.npcflag = 0,
  t.minlevel = 60, t.maxlevel = 60, t.exp = 0, t.`rank` = 0, t.HealthModifier = 2.5, t.DamageModifier = 1.3, t.ArmorModifier = 1,
  t.detection_range = 25, t.AIName = '', t.ScriptName = '', t.MovementType = 0, t.lootid = 0, t.mingold = 0, t.maxgold = 0,
  t.KillCredit1 = 0, t.KillCredit2 = 0, t.RegenHealth = 1;
INSERT INTO creature_template SELECT * FROM sw_ws_tpl;

INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability, VerifiedBuild)
  SELECT 9510000 + m.stadt, x.Idx, x.CreatureDisplayID, x.DisplayScale, x.Probability, x.VerifiedBuild
  FROM creature_template_model x JOIN sw_ws_map m ON m.basis = x.CreatureID;
INSERT INTO creature_equip_template (CreatureID, ID, ItemID1, ItemID2, ItemID3, VerifiedBuild)
  SELECT 9510000 + m.stadt, x.ID, x.ItemID1, x.ItemID2, x.ItemID3, x.VerifiedBuild
  FROM creature_equip_template x JOIN sw_ws_map m ON m.basis = x.CreatureID;
INSERT INTO creature_template_locale (entry, locale, Name, Title, VerifiedBuild)
  SELECT 9510000 + stadt, 'deDE', 'Wachsoldat', titel, 0 FROM sw_ws_map;

DROP TEMPORARY TABLE sw_ws_tpl;
DROP TEMPORARY TABLE sw_ws_map;

DROP TEMPORARY TABLE IF EXISTS sw_ws_heer;
CREATE TEMPORARY TABLE sw_ws_heer (neu INT UNSIGNED, basis INT UNSIGNED, fraktion INT UNSIGNED, titel VARCHAR(64), title_en VARCHAR(64), name_de VARCHAR(64), name_en VARCHAR(64));
INSERT INTO sw_ws_heer VALUES
 (9510010, 17932, 83, 'Heerschar eines Kriegsherrn', 'Warlord''s Host', 'Krieger der Horde', 'Horde Warrior'),
 (9510011, 17919, 84, 'Heerschar eines Kriegsherrn', 'Warlord''s Host', 'Soldat der Allianz', 'Alliance Soldier');
DROP TEMPORARY TABLE IF EXISTS sw_ws_tpl;
CREATE TEMPORARY TABLE sw_ws_tpl AS SELECT t.* FROM creature_template t JOIN sw_ws_heer m ON m.basis = t.entry;
UPDATE sw_ws_tpl t JOIN sw_ws_heer m ON m.basis = t.entry SET
  t.entry = m.neu, t.name = m.name_en, t.subname = m.title_en, t.IconName = '', t.gossip_menu_id = 0, t.npcflag = 0, t.faction = m.fraktion,
  t.minlevel = 58, t.maxlevel = 58, t.exp = 0, t.`rank` = 0, t.HealthModifier = 2.5, t.DamageModifier = 1.2, t.ArmorModifier = 1,
  t.detection_range = 20, t.AIName = '', t.ScriptName = '', t.MovementType = 0, t.lootid = 0, t.mingold = 0, t.maxgold = 0,
  t.KillCredit1 = 0, t.KillCredit2 = 0, t.RegenHealth = 1, t.flags_extra = 0;
INSERT INTO creature_template SELECT * FROM sw_ws_tpl;
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability, VerifiedBuild)
  SELECT m.neu, x.Idx, x.CreatureDisplayID, x.DisplayScale, x.Probability, x.VerifiedBuild FROM creature_template_model x JOIN sw_ws_heer m ON m.basis = x.CreatureID;
INSERT INTO creature_equip_template (CreatureID, ID, ItemID1, ItemID2, ItemID3, VerifiedBuild)
  SELECT m.neu, x.ID, x.ItemID1, x.ItemID2, x.ItemID3, x.VerifiedBuild FROM creature_equip_template x JOIN sw_ws_heer m ON m.basis = x.CreatureID;
INSERT INTO creature_template_locale (entry, locale, Name, Title, VerifiedBuild) SELECT neu, 'deDE', name_de, titel, 0 FROM sw_ws_heer;
DROP TEMPORARY TABLE sw_ws_tpl;
DROP TEMPORARY TABLE sw_ws_heer;
