-- SW-437: Startwarnungen der Welt-DB beseitigen, ohne das Verhalten zu ändern (Fortsetzung von SW-403).
--
-- 1) Lydros (Düsterbruch), Gossip-Menü 5747: zwei Bedingungen vom Typ 15 (Gossip-Option) zeigen auf
--    SourceEntry 60040 – das ist die Text-ID (Typ 14), keine Option; Menü 5747 hat nur Option 0, und deren
--    Bedingungen (Foror's Compendium / The Forging of Quel'Serrar) gibt es schon. Der Core verwarf die zwei
--    Zeilen bei jedem Start („GossipMenuId 5747 Item 60040 not found“ + „Not handled grouped condition“).
-- 2) Quest 50000 „The Time is Nigh!“ (Schlotternächte, mod-progression Bracket_1_19) ist als Tagesquest markiert
--    (Flags 4096), hat aber keine Zeile in quest_template_addon. Der Core setzte bei jedem Start selbst
--    SpecialFlags |= 1 („Daily Quest 50000 not marked as repeatable … added“) – wir schreiben das fest.
--
-- Absichtlich NICHT hier (Zeitalter-Folgen, siehe docker/configs/weltlog/bekannt.json):
--    Windsor 12580 (Gossip ohne Flag, Skript erst ab Bracket_60_2_1) und Bedingung 527000
--    (Amani-Kriegsbär, Beutetabelle erst mit Bracket_70_5).
SET NAMES utf8mb4;

DELETE FROM `conditions`
 WHERE `SourceTypeOrReferenceId` = 15 AND `SourceGroup` = 5747 AND `SourceEntry` = 60040;

INSERT INTO `quest_template_addon` (`ID`, `SpecialFlags`)
SELECT 50000, 1 FROM `quest_template` WHERE `ID` = 50000 AND (`Flags` & 4096)
ON DUPLICATE KEY UPDATE `SpecialFlags` = `SpecialFlags` | 1;
