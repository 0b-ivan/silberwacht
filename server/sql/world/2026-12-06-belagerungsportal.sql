-- SW-479 (Epic SW-464): Belagerungsportal, Stufe 1 – Ritualkreis, Heerportale und Portalwirker für mod-city-siege (Patch 0016).
-- IDs: Objekte 950650–950652, Kreaturen 9520101–9520102.
-- Modelle nur aus Classic: Ritualkreis = Beschwörungswirbel (1327), Heerportale = Magierportale Orgrimmar (4395) / Sturmwind (4396),
-- Portalwirker = Magierlehrer der Hauptstädte.
SET NAMES utf8mb4;

-- ---------------------------------------------------------------- Objekte (Typ 5, nicht anklickbar)
REPLACE INTO gameobject_template SELECT 950650, type, displayId, 'Ritualkreis der Belagerer', IconName, castBarCaption, unk1, 2.5,
  Data0, Data1, Data2, Data3, Data4, Data5, Data6, Data7, Data8, Data9, Data10, Data11, Data12, Data13, Data14, Data15, Data16,
  Data17, Data18, Data19, Data20, Data21, Data22, Data23, '', '', VerifiedBuild FROM gameobject_template WHERE entry = 179705;
REPLACE INTO gameobject_template SELECT 950651, type, displayId, 'Heerportal der Horde', IconName, castBarCaption, unk1, 2.5,
  Data0, Data1, Data2, Data3, Data4, Data5, Data6, Data7, Data8, Data9, Data10, Data11, Data12, Data13, Data14, Data15, Data16,
  Data17, Data18, Data19, Data20, Data21, Data22, Data23, '', '', VerifiedBuild FROM gameobject_template WHERE entry = 193427;
REPLACE INTO gameobject_template SELECT 950652, type, displayId, 'Heerportal der Allianz', IconName, castBarCaption, unk1, 2.5,
  Data0, Data1, Data2, Data3, Data4, Data5, Data6, Data7, Data8, Data9, Data10, Data11, Data12, Data13, Data14, Data15, Data16,
  Data17, Data18, Data19, Data20, Data21, Data22, Data23, '', '', VerifiedBuild FROM gameobject_template WHERE entry = 193956;
REPLACE INTO gameobject_template_addon (entry, faction, flags) VALUES (950650, 114, 48), (950651, 114, 48), (950652, 114, 48);
DELETE FROM gameobject_template_locale WHERE entry IN (950650, 950651, 950652);
INSERT INTO gameobject_template_locale (entry, locale, name, castBarCaption) VALUES
 (950650, 'deDE', 'Ritualkreis der Belagerer', ''),
 (950651, 'deDE', 'Heerportal der Horde', ''),
 (950652, 'deDE', 'Heerportal der Allianz', '');

-- ---------------------------------------------------------------- Portalwirker (Stufe, Fraktion, Angreifbarkeit setzt das Modul)
DELETE FROM creature_template WHERE entry IN (9520101, 9520102);
INSERT INTO creature_template (entry, name, subname, minlevel, maxlevel, faction, npcflag, speed_walk, speed_run, `rank`,
  unit_class, unit_flags, type, AIName, MovementType, RegenHealth, flags_extra, ScriptName)
VALUES
 (9520101, 'Portalwirker der Horde',   'Belagerungsheer', 60, 60, 35, 0, 1, 1.14286, 1, 8, 768, 7, '', 0, 1, 0, ''),
 (9520102, 'Portalwirker der Allianz', 'Belagerungsheer', 60, 60, 35, 0, 1, 1.14286, 1, 8, 768, 7, '', 0, 1, 0, '');
DELETE FROM creature_template_locale WHERE entry IN (9520101, 9520102);
INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9520101, 'deDE', 'Portalwirker der Horde',   'Belagerungsheer'),
 (9520102, 'deDE', 'Portalwirker der Allianz', 'Belagerungsheer');
DELETE FROM creature_template_model WHERE CreatureID IN (9520101, 9520102);
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability) VALUES
 (9520101, 0, 4523, 1, 1),   -- Deino (Orgrimmar)
 (9520101, 1, 4524, 1, 1),   -- Pephredo (Orgrimmar)
 (9520101, 2, 2135, 1, 1),   -- Thurston Xane (Unterstadt)
 (9520102, 0, 3292, 1, 1),   -- Jennea Cannon (Sturmwind)
 (9520102, 1, 1470, 1, 1),   -- Larimaine Purdue (Portallehrerin Sturmwind)
 (9520102, 2, 10214, 1, 1);  -- Juli Sturmkessel (Eisenschmiede)
