-- Gegenstände von Zufallsbots, die nirgends mehr liegen (Arbeitsbrett SW-279, Nachtspuk „Item ohne Ort“).
-- Eine Zeile in item_instance ohne Platz in Inventar/Bank/Taschen, Post, Auktionshaus oder Gildenbank. Auf Live 3.12.:
-- 1602 Zeilen, alle von RNDBOT-Charakteren (rund 850 Bots), fast nur Handwerkswaren (Bronzebarren, Aquamarin, Leinenstoff …),
-- etwa 100 neue am Tag. Die Quelle sitzt irgendwo in der Bot-Wirtschaft; die Reste stören nur, weil sie die Tabelle füllen.
-- Läuft bei jedem Start vor dem Worldserver (sw world_sql) – dann ist niemand online und kein Gegenstand nur im Speicher.
-- Echte Spieler und das Handelskontor (AHBOT) bleiben unberührt.
DROP TEMPORARY TABLE IF EXISTS sw_ohne_ort;
CREATE TEMPORARY TABLE sw_ohne_ort (guid INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE = MEMORY;

INSERT IGNORE INTO sw_ohne_ort (guid)
SELECT ii.guid
  FROM item_instance ii
  JOIN characters c ON c.guid = ii.owner_guid
  JOIN acore_auth.account a ON a.id = c.account
 WHERE a.username LIKE 'RNDBOT%'
   AND NOT EXISTS (SELECT 1 FROM character_inventory ci WHERE ci.item = ii.guid)
   AND NOT EXISTS (SELECT 1 FROM mail_items mi WHERE mi.item_guid = ii.guid)
   AND NOT EXISTS (SELECT 1 FROM auctionhouse ah WHERE ah.itemguid = ii.guid)
   AND NOT EXISTS (SELECT 1 FROM guild_bank_item g WHERE g.item_guid = ii.guid);

DELETE r FROM item_refund_instance r JOIN sw_ohne_ort o ON o.guid = r.item_guid;
DELETE s FROM item_soulbound_trade_data s JOIN sw_ohne_ort o ON o.guid = s.itemGuid;
DELETE gi FROM character_gifts gi JOIN sw_ohne_ort o ON o.guid = gi.item_guid;
DELETE ii FROM item_instance ii JOIN sw_ohne_ort o ON o.guid = ii.guid;

DROP TEMPORARY TABLE IF EXISTS sw_ohne_ort;
