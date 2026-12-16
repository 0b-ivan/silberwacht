-- SW-824: Handel im Schankraum – Angebote aus dem Handelskanal und Gebote darauf (Website schreibt, Welt arbeitet ab)
CREATE TABLE IF NOT EXISTS `sw_handel_angebot` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `msg` VARCHAR(26) NOT NULL DEFAULT '' COMMENT 'Chat-Nachricht (Stoat-ID) des Rufs',
  `art` ENUM('wts','wtb') NOT NULL DEFAULT 'wts',
  `verkaeufer` INT UNSIGNED NOT NULL COMMENT 'GUID des rufenden Charakters',
  `verkaeufer_name` VARCHAR(12) NOT NULL DEFAULT '',
  `fraktion` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 Allianz, 1 Horde',
  `entry` INT UNSIGNED NOT NULL,
  `anzahl` INT UNSIGNED NOT NULL,
  `rest` INT UNSIGNED NOT NULL,
  `preis_stueck` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Kupfer je Stück aus dem Ruf, 0 = unbekannt',
  `text` VARCHAR(255) NOT NULL DEFAULT '',
  `zeit` INT UNSIGNED NOT NULL,
  `bis` INT UNSIGNED NOT NULL,
  `status` ENUM('offen','verkauft','weg') NOT NULL DEFAULT 'offen',
  PRIMARY KEY (`id`),
  UNIQUE KEY `msg` (`msg`),
  KEY `status` (`status`, `bis`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_handel_gebot` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `angebot` INT UNSIGNED NOT NULL,
  `kaeufer` INT UNSIGNED NOT NULL COMMENT 'GUID des bietenden Charakters',
  `kaeufer_name` VARCHAR(12) NOT NULL DEFAULT '',
  `ist_bot` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `wp` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Website-Konto des Bieters (0 = Bot)',
  `anzahl` INT UNSIGNED NOT NULL,
  `preis` BIGINT UNSIGNED NOT NULL COMMENT 'Gebot in Kupfer für alle',
  `status` ENUM('offen','angenommen','abgelehnt','fehler') NOT NULL DEFAULT 'offen',
  `antwort` VARCHAR(255) NOT NULL DEFAULT '',
  `gegen` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Gegenangebot des Verkäufers in Kupfer',
  `zeit` INT UNSIGNED NOT NULL,
  `erledigt` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `status` (`status`),
  KEY `angebot` (`angebot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
