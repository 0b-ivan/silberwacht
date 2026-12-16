-- SW-512 (Epic SW-464): Heerlager der Angreifer vor der belagerten Stadt (mod-city-siege Patch 0019).
-- Vorlage: Aufmarsch der Allianz vor der Schlacht um Unterstadt (Tirisfal, Phase 16384, nur für GMs sichtbar).
-- Eigene Kopien 9520110–9520117, damit die Originale (Skripte, Phasen) unberührt bleiben. Reine Kulisse:
-- Fraktion, Angreifbarkeit, Flug und Ort setzt das Modul. Modelle aus den Vorlagen bzw. aus Classic (Dampfpanzer, Feldmarschall).
SET NAMES utf8mb4;
DELETE FROM creature_template WHERE entry BETWEEN 9520110 AND 9520117;
INSERT INTO creature_template (entry, name, subname, minlevel, maxlevel, faction, npcflag, speed_walk, speed_run, `rank`,
  unit_class, unit_flags, type, AIName, MovementType, RegenHealth, flags_extra, ScriptName)
VALUES
 (9520110, 'Elite von Sturmwind',              'Heer der Allianz',          60, 60, 35, 0, 1,   1.14286, 1, 1, 768, 7, '', 0, 1, 0, ''),
 (9520111, 'Belagerungsfahrzeug der Allianz',  'Heer der Allianz',          60, 60, 35, 0, 1,   1.14286, 1, 1, 768, 9, '', 0, 1, 0, ''),
 (9520112, 'Dampfpanzer der Allianz',          'Heer der Allianz',          60, 60, 35, 0, 1.2, 1.14286, 1, 1, 768, 9, '', 0, 1, 0, ''),
 (9520113, 'Flugmaschine der Allianz',         'Heer der Allianz',          60, 60, 35, 0, 1.2, 1.38571, 1, 1, 768, 9, '', 0, 1, 0, ''),
 (9520114, 'Feldmarschall der Allianz',        'Heer der Allianz',          60, 60, 35, 0, 1,   1.14286, 3, 1, 768, 7, '', 0, 1, 0, ''),
 (9520115, 'König Varian Wrynn',               'König von Sturmwind',       60, 60, 35, 0, 1,   1.42857, 3, 1, 768, 7, '', 0, 1, 0, ''),
 (9520116, 'Lady Jaina Prachtmeer',            'Herrscherin von Theramore', 60, 60, 35, 0, 1,   1,       3, 8, 768, 7, '', 0, 1, 0, ''),
 (9520117, 'Pionier der Allianz',              'Heer der Allianz',          60, 60, 35, 0, 1.2, 1.6,     0, 1, 768, 7, '', 0, 1, 0, '');
DELETE FROM creature_template_locale WHERE entry BETWEEN 9520110 AND 9520117;
INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9520110, 'deDE', 'Elite von Sturmwind',             'Heer der Allianz'),
 (9520111, 'deDE', 'Belagerungsfahrzeug der Allianz', 'Heer der Allianz'),
 (9520112, 'deDE', 'Dampfpanzer der Allianz',         'Heer der Allianz'),
 (9520113, 'deDE', 'Flugmaschine der Allianz',        'Heer der Allianz'),
 (9520114, 'deDE', 'Feldmarschall der Allianz',       'Heer der Allianz'),
 (9520115, 'deDE', 'König Varian Wrynn',              'König von Sturmwind'),
 (9520116, 'deDE', 'Lady Jaina Prachtmeer',           'Herrscherin von Theramore'),
 (9520117, 'deDE', 'Pionier der Allianz',             'Heer der Allianz');
DELETE FROM creature_template_model WHERE CreatureID BETWEEN 9520110 AND 9520117;
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520110, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 32387;  -- Stormwind Elite
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520111, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 31638;  -- Alliance Siege Vehicle (WotLK)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520112, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 2109;   -- Steam Tank (Classic)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520113, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 32388;  -- Alliance Flying Machine (WotLK)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520114, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 14721;  -- Feldmarschall Afrasiabi (Classic)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520115, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 32401;  -- King Varian Wrynn (BfU)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520116, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 32402;  -- Lady Jaina Proudmoore (BfU)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520117, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 28596;  -- Dwarven Construction Worker (SW-513: Pioniere bauen das Lager)
