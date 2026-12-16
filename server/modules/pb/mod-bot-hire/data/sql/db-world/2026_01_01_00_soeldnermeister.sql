-- Söldnermeister (creature_template 70000) für mod-bot-hire: aus dem Datenbankstand des Repacks übernommen.
-- Die Datei sortiert vor mod_bot_hire_2026_11_04_00.sql, damit deren UPDATE (ScriptName script_bot_giver) die Zeile findet.
SET NAMES utf8mb4;
REPLACE INTO `creature_template` VALUES (70000,0,0,0,0,0,'Der Lichkönig','Söldnermeister','',0,83,83,2,35,1,1.4,1.14286,1,1,20,4,0,1,0,0,1,1,1,33088,2048,0,0,0,0,0,0,0,0,0,0,0,'',0,1,4.8,1,1,1,0,0,1,0,0,'script_bot_giver',-1);
REPLACE INTO `creature_template_model` VALUES (70000,0,27541,0.7,1,0);
REPLACE INTO `creature_template_locale` VALUES (70000,'deDE','Der Lichkönig','Söldnermeister',0);
