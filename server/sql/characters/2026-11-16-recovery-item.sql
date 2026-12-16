-- „Gegenstand zurückholen“ (Shop-Dienst item-restoration + wp-admin Item Restoration):
-- das acore-wp-Plugin fragt recovery_item.Source/Money und die Tabelle recovery_item_loot ab,
-- die dieser Core-Stand nicht kennt → Fatal „Unknown column Source“. Ergänzt nur, was fehlt.
-- Source 0 = zerstört/verkauft (alles, was dieser Core speichert), Money = Kupfer-Aufpreis.
SET NAMES utf8mb4;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recovery_item' AND COLUMN_NAME = 'Source') = 0,
  'ALTER TABLE `recovery_item` ADD COLUMN `Source` tinyint unsigned NOT NULL DEFAULT 0 AFTER `Count`', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recovery_item' AND COLUMN_NAME = 'Money') = 0,
  'ALTER TABLE `recovery_item` ADD COLUMN `Money` int unsigned NOT NULL DEFAULT 0 AFTER `Source`', 'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS `recovery_item_loot` (
  `RecoveryId` int unsigned NOT NULL,
  `ItemEntry`  int unsigned NOT NULL DEFAULT 0,
  `Count`      int unsigned NOT NULL DEFAULT 0,
  KEY `idx_recovery` (`RecoveryId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
