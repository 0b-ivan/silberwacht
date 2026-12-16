SET NAMES utf8mb4;
-- SW-136 (Staging 29.11.2026): Acherus-Teleporter nur für Einheiten auf der Etage des Auslösers.
-- Ursache: Der Auslöser-NPC (29580 unten / 29581 oben) wirkt jede Sekunde 54699 bzw. 54725 auf alle Einheiten im
-- 3-yd-Kreis (TARGET_UNIT_SRC_AREA_ENTRY, ohne Bedingungen). Der Kern misst bei ENTRY-Flächenzielen nur waagrecht
-- (Spell.cpp, WorldObjectSpellAreaTargetCheck: GetExactDist2d) – der Kreis wird zur Säule durch beide Etagen.
-- Bedingung: Ziel muss ≤ 5 yd (3D) am eigenen Auslöser stehen → die andere Etage (43 yd höher/tiefer) fällt raus.
DELETE FROM `conditions` WHERE `SourceTypeOrReferenceId` = 13 AND `SourceEntry` IN (54699, 54725);
INSERT INTO `conditions` (`SourceTypeOrReferenceId`, `SourceGroup`, `SourceEntry`, `SourceId`, `ElseGroup`, `ConditionTypeOrReference`, `ConditionTarget`, `ConditionValue1`, `ConditionValue2`, `ConditionValue3`, `NegativeCondition`, `ErrorType`, `ErrorTextId`, `ScriptName`, `Comment`) VALUES
(13, 1, 54699, 0, 0, 29, 0, 29580, 5, 0, 0, 0, 0, '', 'SW-136: Teleport to Heart of Acherus nur am unteren Auslöser (nicht durch die Decke)'),
(13, 1, 54725, 0, 0, 29, 0, 29581, 5, 0, 0, 0, 0, '', 'SW-136: Teleport to Hall of Command nur am oberen Auslöser (nicht durch den Boden)');
