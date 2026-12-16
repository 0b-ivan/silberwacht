-- Die Basis-Datenbank von AzerothCore enthält drei Wegpunkt-Skripte (6873300, 8014900, 8025100), die den Befehl 35 benutzen. Diesen Befehl kennt
-- der Kern nicht: jede Ausführung schreibt „Unknown command: 35 ('waypoint_scripts' script id: …) source object is nullptr“ ins Fehlerprotokoll.
-- Die Skripte tun nichts. Verweise aus waypoint_data lösen, Skripte ganz entfernen. Wiederholbar (feste Nummern).
SET NAMES utf8mb4;
UPDATE `waypoint_data` SET `action` = 0 WHERE `action` IN (6873300, 8014900, 8025100);
DELETE FROM `waypoint_scripts` WHERE `id` IN (6873300, 8014900, 8025100);
