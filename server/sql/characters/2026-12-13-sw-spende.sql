-- SW-829: Gold aus dem Schankraum verschenken – Website schreibt, Welt (mod-sw-schankraum, SwSchankraumHandel.cpp) bucht ab und schickt den Brief
CREATE TABLE IF NOT EXISTS `sw_handel_spende` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `von` INT UNSIGNED NOT NULL COMMENT 'GUID des schenkenden Charakters',
  `von_name` VARCHAR(12) NOT NULL DEFAULT '',
  `an` INT UNSIGNED NOT NULL COMMENT 'GUID des Empfängers',
  `an_name` VARCHAR(12) NOT NULL DEFAULT '',
  `wp` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Website-Konto des Schenkenden',
  `betrag` BIGINT UNSIGNED NOT NULL COMMENT 'Kupfer',
  `gruss` VARCHAR(200) NOT NULL DEFAULT '',
  `status` ENUM('offen','gesendet','fehler') NOT NULL DEFAULT 'offen',
  `antwort` VARCHAR(255) NOT NULL DEFAULT '',
  `zeit` INT UNSIGNED NOT NULL,
  `erledigt` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `status` (`status`),
  KEY `wp` (`wp`, `zeit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
