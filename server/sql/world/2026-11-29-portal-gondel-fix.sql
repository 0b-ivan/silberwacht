SET NAMES utf8mb4;
-- SW-199: zwei Weltfehler aus AzerothCore, gefunden bei den Bot-Reisewegen (SW-131, SW-134). Wirkt beim nächsten Weltstart.
--
-- 1) Kriegshymnenfeste: „Portal to Orgrimmar“ (193206) wirkte Zauber 59064 – der hat nur Skript-/Dummy-Effekte und in
--    AzerothCore weder Ziel noch Skript, das Portal tat nichts. Jetzt der Portalzauber von Dalaran → Orgrimmar (17609,
--    Ziel aus spell_target_position: Orgrimmar 1469,9 / -4221,5) und Horde-Fraktion wie dort (1735).
UPDATE gameobject_template SET Data0 = 17609 WHERE entry = 193206;
UPDATE gameobject_template_addon SET faction = 1735 WHERE entry = 193206;
--
-- 2) Gegen-Gondel Kamagua ↔ Uralter Aufzug (190587): Die Drehung des Spawns war um 2,7° falsch (-3,10342 statt 3,13286
--    wie Gondel 1, 188360). Über 936 yd Seil hielt die Kabine unten 44 yd seitlich neben dem Bahnsteig in der Luft
--    (x ≈ 574 statt am Ostrand des Bahnsteigs x ≈ 616–618; Gondel 1 hält am Westrand x ≈ 596). Oben steht sie wie bisher
--    neben Gondel 1. Dieselbe Kopie auf Karte 575 (Turm Utgarde, Kulisse) gleich mit.
UPDATE gameobject SET orientation = 3.13286, rotation0 = 0, rotation1 = 0, rotation2 = 0.99999, rotation3 = 0.00436634
 WHERE id = 190587 AND guid IN (59160, 65436);
