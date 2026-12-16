-- SW-480 (Epic SW-464): Belagerungsportal Stufe 2 – Herolde an den Heerportalen in den Hauptstädten (mod-city-siege Patch 0017).
-- Fraktion, Angreifbarkeit und Ort setzt das Modul. Modelle: Grunzer Orgrimmar (3296) bzw. Stadtwache Sturmwind (68).
SET NAMES utf8mb4;
DELETE FROM creature_template WHERE entry IN (9520103, 9520104);
INSERT INTO creature_template (entry, name, subname, minlevel, maxlevel, faction, npcflag, speed_walk, speed_run, `rank`,
  unit_class, unit_flags, type, AIName, MovementType, RegenHealth, flags_extra, ScriptName)
VALUES
 (9520103, 'Herold der Horde',   'Heerportal', 60, 60, 35, 0, 1, 1.14286, 1, 1, 768, 7, '', 0, 1, 0, ''),
 (9520104, 'Herold der Allianz', 'Heerportal', 60, 60, 35, 0, 1, 1.14286, 1, 1, 768, 7, '', 0, 1, 0, '');
DELETE FROM creature_template_locale WHERE entry IN (9520103, 9520104);
INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9520103, 'deDE', 'Herold der Horde',   'Heerportal'),
 (9520104, 'deDE', 'Herold der Allianz', 'Heerportal');
DELETE FROM creature_template_model WHERE CreatureID IN (9520103, 9520104);
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520103, Idx, CreatureDisplayID, 1, 1 FROM creature_template_model WHERE CreatureID = 3296 AND Idx < 2;
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520104, Idx, CreatureDisplayID, 1, 1 FROM creature_template_model WHERE CreatureID = 68 AND Idx < 2;
