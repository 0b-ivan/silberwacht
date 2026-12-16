-- utf8mb4 erzwingen: sonst landen Umlaute wieder doppelt kodiert in der DB
SET NAMES utf8mb4;

-- mod-bot-hire: Söldnermeister = NPCBots-Bot-Geber aus der Repack-DB (creature_template 70000)
-- Name/Untertitel liegen in der Repack-DB doppelt UTF-8-kodiert vor ("LichkÃ¶nig") – hier korrekt setzen.
UPDATE `creature_template`
   SET `name` = 'Der Lichkönig',
       `subname` = 'Söldnermeister',
       `npcflag` = `npcflag` | 1,
       `ScriptName` = 'script_bot_giver'
 WHERE `entry` = 70000;

DELETE FROM `creature_template_locale` WHERE `entry` = 70000 AND `locale` = 'deDE';
INSERT INTO `creature_template_locale` (`entry`, `locale`, `Name`, `Title`, `VerifiedBuild`)
VALUES (70000, 'deDE', 'Der Lichkönig', 'Söldnermeister', 0);

DELETE FROM `npc_text` WHERE `ID` = 7100000;
INSERT INTO `npc_text` (`ID`, `text0_0`, `text0_1`, `Probability0`)
VALUES (7100000,
        'Lebende, Tote, Ruhelose – für genug Gold kämpfen sie alle an deiner Seite, $N.$B$BWen soll ich dir zur Seite stellen?',
        'Lebende, Tote, Ruhelose – für genug Gold kämpfen sie alle an deiner Seite, $N.$B$BWen soll ich dir zur Seite stellen?',
        1);
