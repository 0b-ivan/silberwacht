SET NAMES utf8mb4;
-- Verriegelte Türen für die Stadtbelagerung (lua_scripts/Belagerung_Tueren.lua, SW 17.11.2026).
-- Während einer Belagerung sperren Händler und Bewohner ihre Häuser zu: vor jeden Eingang eines unbeteiligten
-- Gebäudes (tools/siege_doors/gebaeude.py) kommt eine geschlossene Tür im Stil der Stadt. Größe je Eingangsbreite:
-- Vorlage 9520000 + Modell*100 + Größenstufe (Stufe i = Größe i/20, 4..24 = 0,20..1,20).
--   Modell 1 Sturmwind (STORMWINDDOOR 4413)        2 Eisenschmiede (DWARVENTUNNELPORTCULLIS 401)
--   Modell 3 Darnassus (BFD_BRASSDOORS 460)         4 Orgrimmar/Donnerfels (ORGRIMMARDOOR 4412)
--   Modell 5 Unterstadt (WROUGHTIRONDOOR 3771)
-- Typ 0 (Tür), geschlossen gespawnt -> der Client kollidiert; Flags 0x32 = gesperrt + nicht anwählbar + bleibt stehen.
-- Nicht in der gameobject-Tabelle: das Skript beschwört die Türen zur Laufzeit und sie verschwinden von selbst.
-- Neue Vorlagen lädt der Core nur beim Start -> nach dem ersten Einspielen den Worldserver neu starten.
DELETE FROM gameobject_template_addon  WHERE entry BETWEEN 9520000 AND 9520999;
DELETE FROM gameobject_template_locale WHERE entry BETWEEN 9520000 AND 9520999;
DELETE FROM gameobject_template        WHERE entry BETWEEN 9520000 AND 9520999;

INSERT INTO gameobject_template (entry, type, displayId, name, IconName, castBarCaption, unk1, size, AIName, ScriptName, VerifiedBuild)
WITH RECURSIVE stufe (i) AS (SELECT 4 UNION ALL SELECT i + 1 FROM stufe WHERE i < 24),
modell (nr, display) AS (SELECT 1, 4413 UNION ALL SELECT 2, 401 UNION ALL SELECT 3, 460 UNION ALL SELECT 4, 4412 UNION ALL SELECT 5, 3771)
SELECT 9520000 + m.nr * 100 + s.i, 0, m.display, 'Verriegelte Tür', '', '', '', s.i / 20, '', '', 0
FROM modell m CROSS JOIN stufe s;

INSERT INTO gameobject_template_addon (entry, faction, flags, mingold, maxgold)
SELECT entry, 0, 0x32, 0, 0 FROM gameobject_template WHERE entry BETWEEN 9520000 AND 9520999;

INSERT INTO gameobject_template_locale (entry, locale, name, castBarCaption, VerifiedBuild)
SELECT entry, 'deDE', 'Verriegelte Tür', '', 0 FROM gameobject_template WHERE entry BETWEEN 9520000 AND 9520999;
