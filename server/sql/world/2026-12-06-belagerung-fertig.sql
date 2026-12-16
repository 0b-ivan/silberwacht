-- SW-536/537/538/539 (Epic SW-464): Belagerung von Unterstadt fertig (mod-city-siege Patch 0020).
-- Bogenschützen und Kampfmagier (Mörser) im Heerlager, Zugführer der Front, unsichtbares Ziel für das Kommandozelt (Trümmer
-- nach Niederlage, gibt EP), Verteidiger im Innenhof (Todeswachen, Schreckenswachen, Monstrositäten), Gyrokopter (Bomben),
-- ab WotLK Katapulte und Glevenschleudern; unsichtbare Einschlagstelle (trägt den roten Warnkreis der Feuerbälle).
-- Hofwache bewusst stark (Heimvorteil): der Hof soll erst nach mehreren Wellen Nachschub fallen.
-- Lager-NPCs sind Kulisse (Fraktion 35, unit_flags 768); Fraktion, Angreifbarkeit und Stufe der Trümmer setzt das Modul.
SET NAMES utf8mb4;
-- Die Front kämpft jetzt (Sturm auf den Hof): Angriffstempo statt 0
UPDATE creature_template SET BaseAttackTime = 2000, RangeAttackTime = 2000 WHERE entry IN (9520110, 9520114) AND BaseAttackTime = 0;

DELETE FROM creature_template WHERE entry BETWEEN 9520118 AND 9520128;
INSERT INTO creature_template (entry, name, subname, minlevel, maxlevel, faction, npcflag, speed_walk, speed_run, `rank`,
  unit_class, unit_flags, type, AIName, MovementType, RegenHealth, flags_extra, ScriptName, HealthModifier, DamageModifier,
  BaseAttackTime, RangeAttackTime)
VALUES
 (9520118, 'Bogenschütze der Allianz',       'Heer der Allianz',    58, 58, 35, 0, 1,   1.14286, 0, 1, 768, 7,  '', 0, 1, 0, '', 1,   1,   2000, 2000),
 (9520119, 'Kampfmagier der Allianz',        'Heer der Allianz',    58, 58, 35, 0, 1,   1.14286, 0, 8, 768, 7,  '', 0, 1, 0, '', 1,   1,   2000, 2000),
 (9520120, 'Leutnant der Allianz',           'Zugführer',           61, 61, 35, 0, 1,   1.14286, 1, 1, 768, 7,  '', 0, 1, 0, '', 2,   1.5, 2000, 2000),
 (9520121, 'Kommandozelt der Allianz',       'Heer der Allianz',    60, 60, 35, 0, 1,   1.14286, 0, 1, 768, 10, '', 0, 0, 0, '', 1,   0,   2000, 2000),
 (9520122, 'Monstrosität von Unterstadt',    'Wächter des Hofes',   62, 62, 71, 0, 1,   1.14286, 1, 1, 0,   6,  '', 0, 1, 0, '', 12,  3,   2400, 2000),
 (9520123, 'Todeswache von Unterstadt',      'Wächter des Hofes',   61, 61, 71, 0, 1,   1.14286, 1, 1, 0,   6,  '', 0, 1, 0, '', 3,   1.5, 2000, 2000),
 (9520124, 'Königliche Schreckenswache',     'Wächter des Hofes',   62, 62, 71, 0, 1,   1.14286, 1, 1, 0,   6,  '', 0, 1, 0, '', 4,   2.5, 2000, 2000),
 (9520125, 'Gyrokopter der Allianz',         'Heer der Allianz',    60, 60, 35, 0, 1.2, 1.38571, 1, 1, 768, 9,  '', 0, 1, 0, '', 1,   1,   2000, 2000),
 (9520126, 'Katapult der Allianz',           'Heer der Allianz',    60, 60, 35, 0, 1.2, 1.14286, 1, 1, 768, 9,  '', 0, 1, 0, '', 1,   1,   2000, 2000),
 (9520127, 'Glevenschleuder der Allianz',    'Heer der Allianz',    60, 60, 35, 0, 1.2, 1.14286, 1, 1, 768, 9,  '', 0, 1, 0, '', 1,   1,   2000, 2000),
 (9520128, 'Einschlagstelle',                '',                    60, 60, 35, 0, 1,   1.14286, 0, 1, 33555202, 10, '', 0, 0, 0, '', 1, 0, 2000, 2000);
DELETE FROM creature_template_locale WHERE entry BETWEEN 9520118 AND 9520128;
INSERT INTO creature_template_locale (entry, locale, Name, Title) VALUES
 (9520118, 'deDE', 'Bogenschütze der Allianz',    'Heer der Allianz'),
 (9520119, 'deDE', 'Kampfmagier der Allianz',     'Heer der Allianz'),
 (9520120, 'deDE', 'Leutnant der Allianz',        'Zugführer'),
 (9520121, 'deDE', 'Kommandozelt der Allianz',    'Heer der Allianz'),
 (9520122, 'deDE', 'Monstrosität von Unterstadt', 'Wächter des Hofes'),
 (9520123, 'deDE', 'Todeswache von Unterstadt',   'Wächter des Hofes'),
 (9520124, 'deDE', 'Königliche Schreckenswache',  'Wächter des Hofes'),
 (9520125, 'deDE', 'Gyrokopter der Allianz',      'Heer der Allianz'),
 (9520126, 'deDE', 'Katapult der Allianz',        'Heer der Allianz'),
 (9520127, 'deDE', 'Glevenschleuder der Allianz', 'Heer der Allianz'),
 (9520128, 'deDE', 'Einschlagstelle',             '');
DELETE FROM creature_template_model WHERE CreatureID BETWEEN 9520118 AND 9520128;
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520118, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 17921; -- Alliance Rifleman (Mensch)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520119, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 17922; -- Alliance Sorceress
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520120, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 17920; -- Alliance Knight
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  VALUES (9520121, 0, 11686, 6, 1);                                                                            -- unsichtbar, groß
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520122, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 31308; -- Abomination (Pforte des Zorns)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520123, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 5624;  -- Undercity Guardian
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520124, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 13839; -- Royal Dreadguard
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520125, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 28625; -- Gyrokopter
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520126, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 34793; -- Katapult (WotLK)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  SELECT 9520127, Idx, CreatureDisplayID, DisplayScale, 1 FROM creature_template_model WHERE CreatureID = 34802; -- Glevenschleuder (WotLK)
INSERT INTO creature_template_model (CreatureID, Idx, CreatureDisplayID, DisplayScale, Probability)
  VALUES (9520128, 0, 11686, 1, 1);                                                                            -- unsichtbar, trägt den roten Warnkreis der Feuerbälle
