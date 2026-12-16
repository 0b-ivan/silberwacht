SET NAMES utf8mb4;
-- Quests ohne Abnehmer (AzerothGhost-Probelauf TBC, 2026-11-20)
--
-- 1) „The Alliance Needs Your Help!“ (Werber der Kriegsanstrengung von Ahn'Qiraj: Fizzlebolt 15707 in Ironforge,
--    Moonshadow 15709 in Darnassus, Thelaana 21156): Die Horde-Fassungen 8792–8794 und 10500 gibt man bei
--    Kriegsfürst Gorchuk (15700) ab. Bei den Allianz-Fassungen 8795–8797 und 10501 fehlt der Abnehmer, auch im
--    AzerothCore-Original. Wer sie annimmt, hat eine Quest im Log, die er nie abgeben kann.
--    → Abgabe beim Gegenstück, Feldmarschall Schneefall (15701, Ironforge).
INSERT IGNORE INTO creature_questender (id, quest) VALUES (15701, 8795), (15701, 8796), (15701, 8797), (15701, 10501);
-- 2) „A Distraction for Akama“: Nach „Entry Into the Black Temple“ (10949, Abgabe bei Xi'ri) zeigt die Kette auf
--    13429, die weder einen Geber noch einen Abnehmer hat. Die gleichlautende 10985 hat beides (Xi'ri 18528) und
--    führt weiter zu 10958. → Kette auf 10985 umbiegen, damit Xi'ri die richtige Quest gleich anbietet.
UPDATE quest_template SET RewardNextQuest = 10985 WHERE ID = 10949 AND RewardNextQuest = 13429;
