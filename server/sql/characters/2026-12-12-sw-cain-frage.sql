-- SW-752 (12.12.2026): Tabelle für „Fragt Cain“ (lua_scripts/Wissensdatenbank/FragtCain.lua, Brücke SW-602).
-- Vorher legte nur das Lua sie an – asynchron (CharDBExecute) und direkt danach synchron abgefragt: Fehlte sie, brach die
-- Welt beim ersten Einloggen mit freigeschaltetem Schalter fragt-cain mit „[1146] Table … sw_cain_frage doesn't exist“ hart
-- ab (Staging 12.12. 16:10). Jetzt besteht sie ab dem Start. Idempotent.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS sw_cain_frage (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  konto INT UNSIGNED NOT NULL,
  guid INT UNSIGNED NOT NULL,
  name VARCHAR(24) NOT NULL,
  fraktion TINYINT UNSIGNED NOT NULL,
  stufe TINYINT UNSIGNED NOT NULL,
  zone INT UNSIGNED NOT NULL DEFAULT 0,
  frage VARCHAR(1200) NOT NULL,
  genauer TINYINT NOT NULL DEFAULT 0,
  ohne_ki TINYINT NOT NULL DEFAULT 0,
  zustand ENUM('neu','arbeit','fertig','geliefert','fehler') NOT NULL DEFAULT 'neu',
  arbeiter CHAR(16) NOT NULL DEFAULT '',
  versuche TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ts INT UNSIGNED NOT NULL,
  ts_antwort INT UNSIGNED NOT NULL DEFAULT 0,
  phase VARCHAR(16) NOT NULL DEFAULT '',
  schluessel CHAR(40) NOT NULL DEFAULT '',
  weg VARCHAR(24) NOT NULL DEFAULT '',
  antwort MEDIUMTEXT NULL,
  paket MEDIUMTEXT NULL,
  kosten DECIMAL(10,6) NOT NULL DEFAULT 0,
  ms INT UNSIGNED NOT NULL DEFAULT 0,
  bewertung TINYINT NOT NULL DEFAULT 0,
  KEY zustand (zustand, ts),
  KEY konto (konto, ts),
  KEY schluessel (schluessel, zustand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
