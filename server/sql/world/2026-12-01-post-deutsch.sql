SET NAMES utf8mb4;
-- Arbeitsbrett SW-230 (01.12.2026): Post auf Deutsch.
-- 1) Betreff der Briefe „Probleme beim Anlegen“ (LANG_NOT_EQUIPPED_ITEM, Kern schickt abgelegte Gegenstände per Post).
--    Die mitgelieferte deDE-Fassung war holprig: „Diese(s) Item(s) hat/haben Probleme mit dem ausrüsten/lagern im Inventar“.
UPDATE acore_string SET locale_deDE = 'Probleme beim Anlegen von Gegenständen'
 WHERE entry = 706 AND (locale_deDE IS NULL OR locale_deDE <> 'Probleme beim Anlegen von Gegenständen');
-- 2) Meilensteine der Tiersammlung (mod-beast-collection) – stehen im Betreff der Belohnungspost
--    („Tiersammlung: …“, Patch patches/pb/mod-beast-collection/0001). Nur die englischen Ausgangstexte ersetzen.
UPDATE mod_beast_collection_reward SET text = '10 Tiergestalten gezähmt'  WHERE id = 1 AND text = 'Tame 10 beast looks';
UPDATE mod_beast_collection_reward SET text = '25 Tiergestalten gezähmt'  WHERE id = 2 AND text = 'Tame 25 beast looks';
UPDATE mod_beast_collection_reward SET text = '50 Tiergestalten gezähmt'  WHERE id = 3 AND text = 'Tame 50 beast looks';
UPDATE mod_beast_collection_reward SET text = '100 Tiergestalten gezähmt' WHERE id = 4 AND text = 'Tame 100 beast looks';
UPDATE mod_beast_collection_reward SET text = '200 Tiergestalten gezähmt' WHERE id = 5 AND text = 'Tame 200 beast looks';
UPDATE mod_beast_collection_reward SET text = 'Ein schillerndes Tier gezähmt' WHERE id = 6 AND text = 'Tame a shiny beast';
UPDATE mod_beast_collection_reward SET text = 'Familie vervollständigt'   WHERE id = 7 AND text = 'Complete a family';
