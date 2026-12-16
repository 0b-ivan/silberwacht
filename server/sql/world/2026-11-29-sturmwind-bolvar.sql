-- Sturmwind bis WotLK: Hochlord Bolvar Fordragon und Lady Katrana Prestor im Thronsaal (Arbeitsbrett SW-135).
--
-- Seit SW-113 ruht König Varian Wrynn (29611) bis zum WotLK-Zeitalter. In Classic und TBC regiert an seiner Stelle Bolvar
-- als Reichsverweser, Prestor berät ihn – beide hatten auf dem Server bisher keinen Spawn. Damit fehlten auch ihre Quests
-- (Onyxia-Kette 4185/4186/6182/6403/6501, Nefarian 7496/7782, Prestor 396) und die Belagerung hatte in Sturmwind keinen
-- sichtbaren Stadtanführer (mod-city-siege Patch 0014 nimmt Bolvar bis Stufe 70).
--
-- Die Phase stellt sw phase_sql nach dem Zeitalter: bis Höchststufe 70 sichtbar (1), ab WotLK Phase 16384 (Bolvar zieht
-- nach Nordend, Varian ist zurück). Hier steht immer der Classic-Stand. Idempotent: bei jedem Weltstart neu geschrieben.

DELETE FROM creature_addon WHERE guid IN (9510100, 9510101);
DELETE FROM creature WHERE guid IN (9510100, 9510101);

-- Vor dem Thron (Varian 29611 steht bei -8442.6, 334.6, 122.5 auf dem Podest; Boden davor 121.75 laut zone_undercity.cpp), Blick zum Eingang des Thronsaals
INSERT INTO creature (guid,id,map,zoneId,areaId,spawnMask,phaseMask,equipment_id,position_x,position_y,position_z,orientation,spawntimesecs,wander_distance,currentwaypoint,curhealth,curmana,MovementType,npcflag,unit_flags,dynamicflags,ScriptName,VerifiedBuild,CreateObject,Comment) VALUES
 (9510100,1748,0,1519,1519,1,1,1,-8444.6,336.9,121.75,2.30,300,0,0,1,0,0,0,0,0,'',0,0,'SW SW-135 Bolvar Fordragon bis WotLK'),
 (9510101,1749,0,1519,1519,1,1,0,-8446.8,334.8,121.75,2.30,300,0,0,1,0,0,0,0,0,'',0,0,'SW SW-135 Katrana Prestor bis WotLK');
