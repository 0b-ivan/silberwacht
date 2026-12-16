-- Fauler Peon (NPC 10556, Quest 5441 „Faule Peons“, Tal der Prüfungen):
-- Die Repack-Welt-DB hat AIName leer, obwohl die komplette SmartAI-Logik je Spawn
-- (smart_scripts entryorguid -3345 … -7376, Listen 334500/334501) vorhanden ist.
-- Ohne AIName = 'SmartAI' läuft der Peon mit Standard-KI, legt sich nie schlafen und
-- der Totschläger (Zauber 19938) findet keine Schlaf-Aura (17743). Upstream AzerothCore: SmartAI.
SET NAMES utf8mb4;
UPDATE creature_template SET AIName = 'SmartAI' WHERE entry = 10556 AND AIName = '' AND ScriptName = '';
