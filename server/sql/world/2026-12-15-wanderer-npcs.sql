-- Service-NPCs 700001–700005 (Talentmeister, Herr Gene, Waffenmeister, Verzauberungen, Charakterservice) für die Lua-Skripte *_DE_DerWanderer.lua.
-- Aus dem Datenbankstand des Repacks übernommen; ohne Spawns (die Skripte hängen sich an die Vorlagen, gesetzt wird im Spiel mit .npc add). Wiederholbar (REPLACE).
SET NAMES utf8mb4;
REPLACE INTO `creature_template` VALUES (700001,0,0,0,0,0,'Talentmeister','Talenteservice','Directions',50009,71,71,0,35,3,1,1.14286,1,1,20,0,0,1,0,0,1,1,1,1,0,0,0,7,138936390,0,0,0,0,0,0,0,'',0,1,1,1,1,1,0,0,1,0,2,'',NULL);
REPLACE INTO `creature_template` VALUES (700002,0,0,0,0,0,'Herr Gene','Volksfähigkeiten','Directions',50009,71,71,0,35,3,1,1.14286,1,1,20,0,0,1,0,0,1,1,1,1,0,0,0,7,138936390,0,0,0,0,0,0,0,'',0,1,1,1,1,1,0,0,1,0,2,'',NULL);
REPLACE INTO `creature_template` VALUES (700003,0,0,0,0,0,'Varian Wynn','Waffenmeister','Directions',50009,71,71,0,35,3,1,1.14286,1,1,20,0,0,1,0,0,1,1,1,1,0,0,0,7,138936390,0,0,0,0,0,0,0,'',0,1,1,1,1,1,0,0,1,0,2,'',NULL);
REPLACE INTO `creature_template` VALUES (700004,0,0,0,0,0,'Jaina','Verzauberungen','Directions',50009,71,71,0,35,3,1,1.14286,1,1,20,0,0,1,0,0,1,1,1,1,0,0,0,7,138936390,0,0,0,0,0,0,0,'',0,1,1,1,1,1,0,0,1,0,2,'',NULL);
REPLACE INTO `creature_template` VALUES (700005,0,0,0,0,0,'Charakterservice','Service','Directions',50009,71,71,0,35,3,1,1.14286,1,1,20,0,0,1,0,0,1,1,1,1,0,0,0,7,138936390,0,0,0,0,0,0,0,'',0,1,1,1,1,1,0,0,1,0,2,'',NULL);
REPLACE INTO `creature_template_model` VALUES (700001,0,25580,1,1,0);
REPLACE INTO `creature_template_model` VALUES (700002,0,25577,1,1,0);
REPLACE INTO `creature_template_model` VALUES (700003,0,28127,1,1,0);
REPLACE INTO `creature_template_model` VALUES (700004,0,30865,1,1,0);
REPLACE INTO `creature_template_model` VALUES (700005,0,24935,1,1,0);
