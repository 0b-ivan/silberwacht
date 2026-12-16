SET NAMES utf8mb4;
-- Darnassus: eine Schildwache (4262) geht auf der unteren Uferstrecke der Handwerkerterrasse hin und her – die einzige Stelle der Stadt,
-- an der keine Streife vorbeikommt (Arbeitsbrett SW-15, Plan _staging/darnassus-streifen/). Die Knoten stammen
-- aus dem Staging-Test 25.11. (Boden per .gps geprüft). Die obere Terrasse ist bewusst ausgelassen: Das Wegnetz hat bei x≈10133 eine Naht (Kacheln 0011227/0011327), über die keine Wegfindung führt. GUID 9510030, Pfad 95100300.
-- Achtung: 9510020–9510029 gehören den Unterstadt-Streifen. Neue Spawns lädt der Worldserver erst beim Start.
DELETE FROM creature_addon WHERE guid BETWEEN 9510030 AND 9510039;
DELETE FROM creature WHERE guid BETWEEN 9510030 AND 9510039;
DELETE FROM waypoint_data WHERE id BETWEEN 95100300 AND 95100399;
INSERT INTO creature (guid,id,map,zoneId,areaId,spawnMask,phaseMask,equipment_id,position_x,position_y,position_z,orientation,spawntimesecs,wander_distance,currentwaypoint,curhealth,curmana,MovementType,npcflag,unit_flags,dynamicflags,ScriptName,VerifiedBuild,CreateObject,Comment) VALUES (9510030,4262,1,1657,0,1,1,1,10048.5,2342.2,1317.0,2.399,300,0,0,15952,0,2,0,0,0,'',0,0,'SW Darnassus-Streife');
INSERT INTO creature_addon (guid,path_id,mount,bytes1,bytes2,emote,visibilityDistanceType,auras) VALUES (9510030,95100300,0,0,1,0,0,NULL);
INSERT INTO waypoint_data (id,point,position_x,position_y,position_z,orientation,velocity,delay,smoothTransition,move_type,action,action_chance,wpguid) VALUES
 (95100300,1,10048.5,2342.2,1317.0,NULL,0,15000,0,0,0,100,0),
 (95100300,2,10021.5,2367.0,1317.0,NULL,0,0,0,0,0,100,0),
 (95100300,3,10014.8,2385.0,1315.5,NULL,0,0,0,0,0,100,0),
 (95100300,4,10060.5,2388.8,1316.8,NULL,0,0,0,0,0,100,0),
 (95100300,5,10098.8,2392.4,1316.6,NULL,0,10000,0,0,0,100,0),
 (95100300,6,10060.5,2388.8,1316.8,NULL,0,0,0,0,0,100,0),
 (95100300,7,10014.8,2385.0,1315.5,NULL,0,0,0,0,0,100,0),
 (95100300,8,10021.5,2367.0,1317.0,NULL,0,0,0,0,0,100,0);
