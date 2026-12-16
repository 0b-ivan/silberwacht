-- SW-8 (Prototyp, nur Staging): Nachschlagewerk für die Bot-Gespräche (RAG-Stufe).
-- Eine Zeile je Wissenskarte, durchsucht mit MySQL-FULLTEXT; der Kapitel-Filter steckt in min_state/max_state
-- (Zählung wie mod-individual-progression und mod_lore_codex_entry.RequiredState: 0 Classic, 1 Pechschwingenhort,
-- 3 Zul'Gurub, 4 Ahn'Qiraj, 8 Scherbenwelt, 9 SSC/FdS, 10 Hyjal/Schwarzer Tempel, 12 Zul'Aman/Sonnenbrunnen,
-- 13 Nordend, 14 Ulduar, 15 Argentumturnier, 16 Eiskronenzitadelle, 17 Rubinsanktum) und in min_stufe (Quests).
-- Welche Phase welchem Zustand entspricht, steht in tools/wissen_rag.py (PHASE_STATE). Die Sperrliste des Kapitels
-- (weltwissen.tsv) gilt beim Suchen zusätzlich für jeden Treffer.
--
-- Quellen: mod_lore_codex_entry (+ _part)  = Orte, Personen, Völker, Geschichte (deutsch, 970 Einträge)
--          quest_template(_locale deDE)    = Quests: Stufe, Gebiet, Questgeber, Ziel, Auftragstext (gekürzt)
--          sw_wissen_extra                = NPC-Dienste je Gebiet und Reisewege (tools/wissen_karten.py)
--          sw_wissen_namen                = Zweitnamen je Titel: englisch, Kürzel als kz<kürzel> (ebenso)
--          sw_wissen_zonen                = Zone → Kontinent (ebenso, aus AreaTable.dbc)
-- Die Hilfstabellen schreibt sql/world/2026-11-25-sw-wissen-karten.sql, das vorher läuft. Fehlen sie, entstehen
-- sie hier leer und es gibt nur Kodex + Quests.
-- Läuft bei jedem Weltstart (sw world_sql) und baut die Tabelle neu – idempotent, ~3 s.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_wissen_namen` (`titel` varchar(200) NOT NULL, `namen` varchar(1000) NOT NULL,
  PRIMARY KEY (`titel`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE IF NOT EXISTS `sw_wissen_extra` (`quelle` tinyint unsigned NOT NULL, `ref` int unsigned NOT NULL,
  `art` tinyint unsigned NOT NULL, `zone` int unsigned NOT NULL, `fraktion` tinyint unsigned NOT NULL,
  `min_state` tinyint unsigned NOT NULL, `max_state` tinyint unsigned NOT NULL, `min_stufe` tinyint unsigned NOT NULL,
  `titel` varchar(200) NOT NULL, `namen` varchar(1000) NOT NULL, `text` text NOT NULL)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE IF NOT EXISTS `sw_wissen_zonen` (`zone` int unsigned NOT NULL, `karte` smallint unsigned NOT NULL,
  PRIMARY KEY (`zone`)) ENGINE=InnoDB;

DROP TABLE IF EXISTS `sw_wissen_neu`;
CREATE TABLE `sw_wissen_neu` (
  `id`        int unsigned NOT NULL AUTO_INCREMENT,
  `quelle`    tinyint unsigned NOT NULL COMMENT '1 Kodex-Eintrag, 2 Kodex-Teil, 3 Quest, 4 NPC-Dienst, 5 Reiseweg',
  `ref`       int unsigned NOT NULL COMMENT 'Kodex-ID, Quest-ID, Kreatur-Eintrag bzw. laufende Nummer',
  `art`       tinyint unsigned NOT NULL COMMENT 'Kodex: 0 Gebiet, 1 Ort, 2 Person, 4 Volk/Fraktion, 5 Geschichte; 10 Quest, 20 NPC, 21 Reise',
  `zone`      int unsigned NOT NULL DEFAULT 0 COMMENT 'AreaTable-Zone, 0 = überall',
  `karte`     smallint unsigned NOT NULL DEFAULT 65535 COMMENT 'Kontinent der Zone (sw_wissen_zonen), 65535 = unbekannt',
  `fraktion`  tinyint unsigned NOT NULL DEFAULT 0 COMMENT '0 beide, 1 Allianz, 2 Horde',
  `min_state` tinyint unsigned NOT NULL DEFAULT 0,
  `max_state` tinyint unsigned NOT NULL DEFAULT 255,
  `min_stufe` tinyint unsigned NOT NULL DEFAULT 0 COMMENT 'Quests: MinLevel – über der Höchststufe des Kapitels unsichtbar',
  `titel`     varchar(200) NOT NULL,
  `namen`     varchar(1000) NOT NULL DEFAULT '' COMMENT 'Zweitnamen für die Suche (nie im Prompt)',
  `text`      text NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_zone` (`zone`, `art`),
  KEY `idx_ref` (`quelle`, `ref`),
  FULLTEXT KEY `ft_titel` (`titel`, `namen`),
  FULLTEXT KEY `ft_alles` (`titel`, `namen`, `text`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='SW-8: Nachschlagewerk der Bots (FULLTEXT), erzeugt aus sql/world/2026-11-25-sw-wissen.sql';

-- Kodex-Einträge. Die Startgebiete der Blutelfen und Draenei stehen im Kodex auf Zustand 0, gehören auf Silberwacht
-- aber zur Scherbenwelt-Erweiterung (die Sperrliste nennt Draenei, Exodar, Silbermond, Immersangwald …).
INSERT INTO `sw_wissen_neu` (quelle, ref, art, zone, fraktion, min_state, titel, namen, text)
SELECT 1, e.ID, e.Kind, e.Zone, e.Faction,
       IF(e.Zone IN (3430, 3433, 3487, 3524, 3525, 3557), GREATEST(e.RequiredState, 8), e.RequiredState),
       e.Title, COALESCE(n.namen, ''), e.Body
  FROM mod_lore_codex_entry e LEFT JOIN sw_wissen_namen n ON n.titel = e.Title;

-- Kodex-Teile (spätere Absätze, teils auf Zustände begrenzt); Zweitnamen nur am Eintrag selbst
INSERT INTO `sw_wissen_neu` (quelle, ref, art, zone, fraktion, min_state, max_state, titel, text)
SELECT 2, p.Entry, e.Kind, e.Zone, e.Faction,
       GREATEST(p.MinState, IF(e.Zone IN (3430, 3433, 3487, 3524, 3525, 3557), GREATEST(e.RequiredState, 8), e.RequiredState)),
       p.MaxState, e.Title, p.Body
  FROM mod_lore_codex_part p JOIN mod_lore_codex_entry e ON e.ID = p.Entry;

-- Quests mit deutschem Text, als Karte: „Stufe 12, Westfall, Questgeber Gryan Starkmantel: <Ziel> <Auftrag>“.
-- Zone = QuestSortID (> 0), Zustand der Zone aus ihrem Kodex-Gebietseintrag, sonst nach Questlevel (über 70 Nordend,
-- über 60 Scherbenwelt). Fraktion aus AllowableRaces (Allianz 0x44D, Horde 0x2B2). Zweitname: englischer Titel.
-- SW-447: Zustand je Gebiet und erster Questgeber je Quest vorab in Hilfstabellen mit Schlüssel – vorher je Quest zwei
-- Unterabfragen ohne Index (creature_queststarter hat nur den Schlüssel (id, quest)): ~6–9 s je Weltstart, jetzt <1 s.
-- (Je Gebiet gibt es höchstens einen Kodex-Gebietseintrag, geprüft 6.12.2026 – gleiches Ergebnis wie das frühere LIMIT 1.)
DROP TEMPORARY TABLE IF EXISTS sw_wq_zone, sw_wq_geber;
CREATE TEMPORARY TABLE sw_wq_zone (Zone int unsigned NOT NULL PRIMARY KEY, st tinyint unsigned NOT NULL)
SELECT Zone, MAX(IF(Zone IN (3430, 3433, 3487, 3524, 3525, 3557), GREATEST(RequiredState, 8), RequiredState)) st
  FROM mod_lore_codex_entry WHERE Kind = 0 AND Zone > 0 GROUP BY Zone;
CREATE TEMPORARY TABLE sw_wq_geber (quest int unsigned NOT NULL PRIMARY KEY, id int unsigned NOT NULL)
SELECT quest, MIN(id) id FROM creature_queststarter GROUP BY quest;
INSERT INTO `sw_wissen_neu` (quelle, ref, art, zone, fraktion, min_state, min_stufe, titel, namen, text)
SELECT 3, q.ID, 10, IF(q.QuestSortID > 0, q.QuestSortID, 0),
       CASE WHEN q.AllowableRaces & 0x44D AND NOT q.AllowableRaces & 0x2B2 THEN 1
            WHEN q.AllowableRaces & 0x2B2 AND NOT q.AllowableRaces & 0x44D THEN 2 ELSE 0 END,
       GREATEST(
         COALESCE(gz.st, 0),
         CASE WHEN q.QuestLevel > 70 OR q.MinLevel > 70 THEN 13 WHEN q.QuestLevel > 60 OR q.MinLevel > 60 THEN 8 ELSE 0 END),
       LEAST(q.MinLevel, 255),
       l.Title,
       TRIM(CONCAT(COALESCE(q.LogTitle, ''), ' ', COALESCE(n.namen, ''))),
       TRIM(CONCAT(
         CONCAT_WS(', ',
           IF(q.QuestLevel > 0, CONCAT('Stufe ', q.QuestLevel), NULL),
           (SELECT zn.Name FROM mod_lore_codex_zone_name zn WHERE zn.Zone = q.QuestSortID AND q.QuestSortID > 0),
           IF(ct.entry IS NULL, NULL, CONCAT('Questgeber ', COALESCE(NULLIF(cl.Name, ''), ct.name)))),
         ': ', COALESCE(l.Objectives, ''), ' ', LEFT(COALESCE(l.Details, ''), 500)))
  FROM quest_template q
  JOIN quest_template_locale l ON l.ID = q.ID AND l.locale = 'deDE'
  LEFT JOIN sw_wissen_namen n ON n.titel = l.Title COLLATE utf8mb4_0900_ai_ci   -- quest_template_locale ist unicode_ci
  LEFT JOIN sw_wq_zone gz ON gz.Zone = q.QuestSortID AND q.QuestSortID > 0
  LEFT JOIN sw_wq_geber qs ON qs.quest = q.ID
  LEFT JOIN creature_template ct ON ct.entry = qs.id
  LEFT JOIN creature_template_locale cl ON cl.entry = qs.id AND cl.locale = 'deDE'
 WHERE l.Title <> '' AND (q.Flags & 0x1000) = 0                    -- 0x1000 = QUEST_FLAGS_TRACKING (unsichtbare Hilfsquests)
   AND TRIM(CONCAT(COALESCE(l.Objectives, ''), COALESCE(l.Details, ''))) <> ''
   -- SW-735: Platzhalter-Quests der Core-Daten (nie erreichbar, englisch): <UNUSED>, <NYI>, <TEST>, [PH], ZZOLD …
   AND q.LogTitle NOT REGEXP '<(NYI|UNUSED|TXT|TEST|DEPRECATED)>|\\[(PH|DEPRECATED)\\]|ZZ ?OLD|klajsd'
   AND l.Title NOT REGEXP '<(NYI|UNUSED|TXT|TEST|DEPRECATED)>|\\[(PH|DEPRECATED)\\]|ZZ ?OLD|klajsd';

-- NPC-Dienste und Reisewege (tools/wissen_karten.py); Zweitnamen aus der Liste kommen dazu
INSERT INTO `sw_wissen_neu` (quelle, ref, art, zone, fraktion, min_state, max_state, min_stufe, titel, namen, text)
SELECT x.quelle, x.ref, x.art, x.zone, x.fraktion, x.min_state, x.max_state, x.min_stufe, x.titel,
       TRIM(CONCAT(x.namen, ' ', COALESCE(n.namen, ''))), x.text
  FROM sw_wissen_extra x LEFT JOIN sw_wissen_namen n ON n.titel = x.titel;

-- Zeitalter nachschärfen (SW-101): Startgebiete der Blutelfen/Draenei samt Startinseln (3431 Insel der Sonnenwanderer,
-- 3526 Ammental) erst ab TBC, Quests nur für Blutelfen/Draenei (AllowableRaces ⊆ 512|1024, z. B. Klassenquests ohne Gebiet)
-- ebenso; die Scharlachrote Enklave der Todesritter (4298) erst ab WotLK. Sonst schlagen Bots in Classic Blutelfen-Quests nach.
UPDATE `sw_wissen_neu` SET min_state = GREATEST(min_state, 8) WHERE zone IN (3430, 3431, 3433, 3487, 3524, 3525, 3526, 3557);
UPDATE `sw_wissen_neu` w JOIN quest_template q ON q.ID = w.ref SET w.min_state = GREATEST(w.min_state, 8)
 WHERE w.quelle = 3 AND q.AllowableRaces <> 0 AND (q.AllowableRaces & ~1536) = 0;
UPDATE `sw_wissen_neu` SET min_state = GREATEST(min_state, 13) WHERE zone = 4298;
-- SW-731: Die Startkette der Todesritter steht großteils nicht unter dem Gebiet 4298, sondern unter der Klassen-Sortierung
-- -372 (QUEST_SORT_DEATH_KNIGHT, zone 0) – 56 Quests (Stufe 55) waren ab 50_59_1 sichtbar und verrieten Nordend und Acherus.
UPDATE `sw_wissen_neu` w JOIN quest_template q ON q.ID = w.ref LEFT JOIN quest_template_addon qa ON qa.ID = q.ID
   SET w.min_state = GREATEST(w.min_state, 13)
 WHERE w.quelle = 3 AND (q.QuestSortID = -372 OR qa.AllowableClasses = 32);

-- Kontinent je Zone (Bonus in der Suche: Flugmeister in Sturmwind statt im Eschental)
UPDATE `sw_wissen_neu` w JOIN `sw_wissen_zonen` z ON z.zone = w.zone SET w.karte = z.karte;
DROP TEMPORARY TABLE sw_wq_zone, sw_wq_geber;

-- atomar tauschen: laufende Suchen sehen nie eine halbe Tabelle
DROP TABLE IF EXISTS `sw_wissen_alt`;
CREATE TABLE IF NOT EXISTS `sw_wissen` (`id` int unsigned NOT NULL) ENGINE=InnoDB;
RENAME TABLE `sw_wissen` TO `sw_wissen_alt`, `sw_wissen_neu` TO `sw_wissen`;
DROP TABLE `sw_wissen_alt`;
