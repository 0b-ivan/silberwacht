SET NAMES utf8mb4;
-- Arbeitsbrett SW-313 (02.12.2026, Nachttest F-129/F-168): englische Texte im deutschen Spiel.
-- 1) Rufe der Wachen im Höllenfeuerbollwerk (Knochenmalmer-Tobsüchtiger 17264, -Zerstörer 17271): creature_text ohne
--    BroadcastText und ohne deDE in creature_text_locale. Die orcischen Kampfrufe („Lok'tar Illadari!“ …) bleiben orcisch.
REPLACE INTO creature_text_locale (CreatureID, GroupID, ID, Locale, Text) VALUES
(17264, 0, 0, 'deDE', 'Für Kargath! Für den Sieg!'),
(17264, 0, 4, 'deDE', 'Das Blut ist unsere Stärke!'),
(17264, 0, 5, 'deDE', 'Diese Welt gehört UNS!'),
(17264, 0, 6, 'deDE', 'Wir sind die wahre Horde!'),
(17264, 1, 0, 'deDE', 'Ihr da! Behaltet das Bollwerk gut im Auge, Eindringlinge können jederzeit auftauchen!'),
(17271, 0, 0, 'deDE', 'Für Kargath! Für den Sieg!'),
(17271, 0, 1, 'deDE', 'Wir sind die wahre Horde!'),
(17271, 0, 2, 'deDE', 'Das Blut ist unsere Stärke!'),
(17271, 0, 5, 'deDE', 'Diese Welt gehört UNS!'),
(17271, 1, 0, 'deDE', 'Jawohl! Ich werde die Teufelshorde nicht enttäuschen!');

-- 2) Zugangsmeldungen der Dungeons (dungeon_access_requirements.requirement_note): der Kern zeigt den Text unverändert,
--    eine Locale-Tabelle gibt es dafür nicht – darum direkt auf Deutsch. Questnamen aus quest_template_locale deDE.
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Rückkehr zu Andormu“ abschließen, bevor Ihr den Schwarzen Morast betreten könnt.'
 WHERE dungeon_access_id = 17 AND requirement_id = 10285 AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Rückkehr zu Andormu“ abschließen und Stufe 70 erreicht haben, bevor Ihr den Schwarzen Morast auf heroisch betreten könnt.'
 WHERE dungeon_access_id = 18 AND requirement_id = 10285 AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Die Höhlen der Zeit“ abschließen, bevor Ihr das Vorgebirge des Alten Hügellands betreten könnt.'
 WHERE dungeon_access_id = 62 AND requirement_id = 10277 AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Die Höhlen der Zeit“ abschließen und Stufe 70 erreicht haben, bevor Ihr das Vorgebirge des Alten Hügellands auf heroisch betreten könnt.'
 WHERE dungeon_access_id = 63 AND requirement_id = 10277 AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Nicht totzukriegen“ abschließen und Stufe 70 erreicht haben, bevor Ihr die Terrasse der Magister auf heroisch betreten könnt.'
 WHERE dungeon_access_id = 77 AND requirement_id = 11492 AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Echos gequälter Seelen“ abschließen, bevor Ihr die Grube von Saron betreten könnt.'
 WHERE dungeon_access_id = 114 AND requirement_id IN (24499, 24511) AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Echos gequälter Seelen“ abschließen und Stufe 80 erreicht haben, bevor Ihr die Grube von Saron auf heroisch betreten könnt.'
 WHERE dungeon_access_id = 115 AND requirement_id IN (24499, 24511) AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Befreiung aus der Grube“ abschließen, bevor Ihr die Hallen der Reflexion betreten könnt.'
 WHERE dungeon_access_id = 116 AND requirement_id IN (24710, 24712) AND requirement_note LIKE 'You must%';
UPDATE dungeon_access_requirements SET requirement_note = 'Ihr müsst die Quest „Befreiung aus der Grube“ abschließen und Stufe 80 erreicht haben, bevor Ihr die Hallen der Reflexion auf heroisch betreten könnt.'
 WHERE dungeon_access_id = 117 AND requirement_id IN (24710, 24712) AND requirement_note LIKE 'You must%';
