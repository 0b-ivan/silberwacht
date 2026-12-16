-- Tragbare Gruben (51809, epische 24er-Tasche aus WotLK) bei Bots und Handelskontor gegen Classic-Taschen tauschen.
-- Sie kamen über die Spielzeit-Belohnung (mod-reward-played-time-improved, seit 24.11.2026 aus) – auf Live trugen 12.343 Bots
-- eine, auch auf Stufe 5. Arbeitsbrett SW-4.
--   leer                → Grube weg
--   belegt bis Platz 6  → Leinentasche (4238)       bis 8  → Grüne Wolltasche (4241)   bis 10 → Kleines Seidenpack (4245)
--   bis 12              → Magiestofftasche (10050)  bis 14 → Runenstofftasche (14046)  sonst  → Reiserucksack (4500, 16 Plätze)
--   Was auf Platz 17–24 liegt (nur bei Reiserucksack-Fällen), wird gelöscht – Bots sammeln das neu.
-- Nur Gruben, die im Inventar eines Bots (RNDBOT…) oder des Handelskontors (AHBOT) stecken – nicht im Auktionshaus oder in Briefen.
-- Echte Spieler bleiben unberührt. Läuft bei jedem Start vor dem Worldserver (sw world_sql); danach gibt es nichts mehr zu tun.
SET NAMES utf8mb4;

DROP TEMPORARY TABLE IF EXISTS sw_grube;
CREATE TEMPORARY TABLE sw_grube (guid INT UNSIGNED NOT NULL PRIMARY KEY, n INT UNSIGNED NOT NULL, hoch INT UNSIGNED NOT NULL) ENGINE = MEMORY;
INSERT INTO sw_grube (guid, n, hoch)
SELECT ii.guid, COUNT(x.item), COALESCE(MAX(x.slot) + 1, 0)
  FROM item_instance ii
  JOIN character_inventory ci ON ci.item = ii.guid
  JOIN characters c ON c.guid = ci.guid
  JOIN acore_auth.account a ON a.id = c.account
  LEFT JOIN character_inventory x ON x.bag = ii.guid
 WHERE ii.itemEntry = 51809 AND (a.username LIKE 'RNDBOT%' OR a.username = 'AHBOT')
 GROUP BY ii.guid;

-- Überzähliges (Platz 17–24) samt Nebentabellen entfernen
DROP TEMPORARY TABLE IF EXISTS sw_grube_weg;
CREATE TEMPORARY TABLE sw_grube_weg (guid INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE = MEMORY;
INSERT INTO sw_grube_weg (guid)
SELECT x.item FROM character_inventory x JOIN sw_grube g ON g.guid = x.bag WHERE x.slot >= 16;
DELETE x FROM character_inventory x JOIN sw_grube_weg w ON w.guid = x.item;
DELETE r FROM item_refund_instance r JOIN sw_grube_weg w ON w.guid = r.item_guid;
DELETE s FROM item_soulbound_trade_data s JOIN sw_grube_weg w ON w.guid = s.itemGuid;
DELETE gi FROM character_gifts gi JOIN sw_grube_weg w ON w.guid = gi.item_guid;
DELETE ii FROM item_instance ii JOIN sw_grube_weg w ON w.guid = ii.guid;

-- Belegte Gruben werden zur kleinsten Classic-Tasche, in die der Inhalt passt (Inhalt bleibt, wo er ist)
UPDATE item_instance ii JOIN sw_grube g ON g.guid = ii.guid
   SET ii.itemEntry = CASE WHEN g.hoch <= 6 THEN 4238 WHEN g.hoch <= 8 THEN 4241 WHEN g.hoch <= 10 THEN 4245
                           WHEN g.hoch <= 12 THEN 10050 WHEN g.hoch <= 14 THEN 14046 ELSE 4500 END
 WHERE g.n > 0;

-- Leere Gruben entfernen
DELETE ci FROM character_inventory ci JOIN sw_grube g ON g.guid = ci.item WHERE g.n = 0;
DELETE r FROM item_refund_instance r JOIN sw_grube g ON g.guid = r.item_guid WHERE g.n = 0;
DELETE s FROM item_soulbound_trade_data s JOIN sw_grube g ON g.guid = s.itemGuid WHERE g.n = 0;
DELETE ii FROM item_instance ii JOIN sw_grube g ON g.guid = ii.guid WHERE g.n = 0;

DROP TEMPORARY TABLE IF EXISTS sw_grube_weg;
DROP TEMPORARY TABLE IF EXISTS sw_grube;
