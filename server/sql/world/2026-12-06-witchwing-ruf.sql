SET NAMES utf8mb4;
-- SW-495: Witchwing Roguefeather (3277, Brachland) soll beim Kampfbeginn einen Satz aus creature_text 3277/0 rufen.
-- Die SmartAI-Zeile (On Aggro – Say Line 0) hatte target_type 7 (Auslöser) statt 1 (selbst): Der Core suchte den
-- Text beim angreifenden Spieler/Bot, fand keinen und schrieb bei jedem Kampf
-- „SMART_ACTION_TALK: EntryOrGuid 3277 … TargetType 7 using non-existent Text id 0 for talker …“ ins Fehlerlog.
-- Jetzt spricht die Harpyie selbst, das $R/$r/$c im Text bezieht sich weiter auf ihr Ziel.
UPDATE `smart_scripts`
   SET `target_type` = 1
 WHERE `entryorguid` = 3277 AND `source_type` = 0 AND `id` = 0
   AND `event_type` = 4 AND `action_type` = 1 AND `action_param1` = 0 AND `target_type` = 7;
