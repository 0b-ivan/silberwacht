-- SW-39 Karawanen Stufe 1: Lasttiere der Fernhändler (Playerbots 0069 Fernhandel).
-- Ein Fernhändler der Handelshäuser führt auf der Fahrt zum neutralen Auktionshaus ein Lasttier mit seiner Ware:
-- Horde einen Lastkodo (Modell Karawanen-Kodo von Gizelton, 11564), Allianz ein Packpferd (Caravan Packhorse, 5525).
-- In Stufe 1 nicht angreifbar und freundlich zu allen (Fraktion 35); Überfälle kommen erst mit Stufe 3 (SW-41).
SET NAMES utf8mb4;

DELETE FROM creature_template        WHERE entry IN (9510100, 9510101);
DELETE FROM creature_template_model  WHERE CreatureID IN (9510100, 9510101);
DELETE FROM creature_template_locale WHERE entry IN (9510100, 9510101);

DROP TEMPORARY TABLE IF EXISTS tmp_fh_ct;
CREATE TEMPORARY TABLE tmp_fh_ct SELECT * FROM creature_template WHERE entry = 11564;
UPDATE tmp_fh_ct SET entry=9510100, name='Pack Kodo', subname='Long-Distance Trade', minlevel=30, maxlevel=30,
  faction=35, npcflag=0, unit_flags=2, flags_extra=0, lootid=0, mingold=0, maxgold=0, ExperienceModifier=0,
  AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_fh_ct;
DROP TEMPORARY TABLE tmp_fh_ct;

CREATE TEMPORARY TABLE tmp_fh_ct SELECT * FROM creature_template WHERE entry = 5525;
UPDATE tmp_fh_ct SET entry=9510101, name='Packhorse', subname='Long-Distance Trade', minlevel=30, maxlevel=30,
  faction=35, npcflag=0, unit_flags=2, flags_extra=0, lootid=0, mingold=0, maxgold=0, ExperienceModifier=0,
  AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_fh_ct;
DROP TEMPORARY TABLE tmp_fh_ct;

INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability) VALUES
 (9510100, 0, 7933, 1, 1),
 (9510101, 0, 14550, 1, 1);

INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9510100, 'deDE', 'Lastkodo', 'Fernhandel'),
 (9510101, 'deDE', 'Packpferd', 'Fernhandel');

-- SW-40 Zivilisten größerer Gespanne (Playerbots 0070): Reisende ziehen mit, können sterben, gehen am Ziel ihrer Wege.
-- Allianz: Bauern (Peasant 351, Bäuerin 65, Ostvale 11328, Tarren-Mill mit Sack 18645); Horde: Peon (14901), Trolle (40256/40257).
DELETE FROM creature_template        WHERE entry IN (9510102, 9510103);
DELETE FROM creature_template_model  WHERE CreatureID IN (9510102, 9510103);
DELETE FROM creature_template_locale WHERE entry IN (9510102, 9510103);

DROP TEMPORARY TABLE IF EXISTS tmp_fh_ct;
CREATE TEMPORARY TABLE tmp_fh_ct SELECT * FROM creature_template WHERE entry = 351;
UPDATE tmp_fh_ct SET entry=9510102, name='Traveler', subname='Caravan', minlevel=12, maxlevel=18, faction=35, npcflag=0,
  unit_flags=0, flags_extra=0, lootid=0, mingold=0, maxgold=0, ExperienceModifier=0, HealthModifier=1.5,
  AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_fh_ct;
DROP TEMPORARY TABLE tmp_fh_ct;

CREATE TEMPORARY TABLE tmp_fh_ct SELECT * FROM creature_template WHERE entry = 14901;
UPDATE tmp_fh_ct SET entry=9510103, name='Traveler', subname='Caravan', minlevel=12, maxlevel=18, faction=35, npcflag=0,
  unit_flags=0, flags_extra=0, lootid=0, mingold=0, maxgold=0, ExperienceModifier=0, HealthModifier=1.5,
  AIName='', ScriptName='', VerifiedBuild=0;
INSERT INTO creature_template SELECT * FROM tmp_fh_ct;
DROP TEMPORARY TABLE tmp_fh_ct;

INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability) VALUES
 (9510102, 0, 87, 1, 1), (9510102, 1, 13, 1, 1), (9510102, 2, 310, 1, 1), (9510102, 3, 18040, 1, 1),
 (9510103, 0, 10038, 1, 1), (9510103, 1, 2589, 1, 1), (9510103, 2, 2588, 1, 1);

INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9510102, 'deDE', 'Reisender', 'Karawane'),
 (9510103, 'deDE', 'Reisender', 'Karawane');
