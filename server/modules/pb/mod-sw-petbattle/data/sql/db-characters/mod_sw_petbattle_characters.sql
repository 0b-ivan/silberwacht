-- Erzeugt von tools/petbattle_gen.py – nicht von Hand ändern.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `character_battlepet` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account` INT UNSIGNED NOT NULL,
  `species` INT UNSIGNED NOT NULL,
  `nickname` VARCHAR(32) NOT NULL DEFAULT '',
  `level` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `xp` INT UNSIGNED NOT NULL DEFAULT 0,
  `breed` TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `quality` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `ability_choice` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `flags` INT UNSIGNED NOT NULL DEFAULT 0,
  `created` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `account` (`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='mod-sw-petbattle: Kampfhaustiere (account-weit)';

CREATE TABLE IF NOT EXISTS `character_battlepet_team` (
  `account` INT UNSIGNED NOT NULL,
  `slot` TINYINT UNSIGNED NOT NULL,
  `pet` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`account`, `slot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='mod-sw-petbattle: Team (3 Plätze)';

CREATE TABLE IF NOT EXISTS `character_battlepet_trainer` (
  `account` INT UNSIGNED NOT NULL,
  `trainer` INT UNSIGNED NOT NULL,
  `wins` INT UNSIGNED NOT NULL DEFAULT 0,
  `first_win` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_win` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`account`, `trainer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='mod-sw-petbattle: besiegte Trainer';
