-- Die Waage der Chronik (Arbeitsbrett SW-304): Spieler entscheiden bei Deckard Cain über den nächsten Kapitelwechsel.
-- lua_scripts/SW_Chronik.lua schreibt Briefe, Stimmen und Boni; die Website (docker/cms/features/erweiterung.php) öffnet
-- und schließt die Waage, plant den Wechsel und lässt die Bots abstimmen. Idempotent (bei jedem Start eingespielt).

-- Je Kapitel eine Waage: offen ab „ab“ (Mindesttage im Kapitel), geschlossen durch einen Spieler („Vorrücken“), den
-- Autotrigger oder einen Wechsel von Hand.
CREATE TABLE IF NOT EXISTS `sw_chronik_waage` (
  `phase`      varchar(16) NOT NULL,
  `ziel`       varchar(16) NOT NULL DEFAULT '',
  `an`         tinyint unsigned NOT NULL DEFAULT 0 COMMENT 'Ingame-Entscheidung eingeschaltet',
  `ab`         int unsigned NOT NULL DEFAULT 0 COMMENT 'frühestens ab (Unix-Zeit)',
  `geoeffnet`  int unsigned NOT NULL DEFAULT 0,
  `geschlossen` int unsigned NOT NULL DEFAULT 0,
  `wodurch`    varchar(16) NOT NULL DEFAULT '' COMMENT 'spieler | autotrigger | hand',
  `held`       varchar(24) NOT NULL DEFAULT '',
  `held_konto` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`phase`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 Waage der Chronik je Kapitel';

-- Eine Stimme je Konto und Kapitel (echte Spieler und – nur notiert – Bots)
CREATE TABLE IF NOT EXISTS `sw_chronik_stimme` (
  `phase`     varchar(16) NOT NULL,
  `konto`     int unsigned NOT NULL,
  `charakter` varchar(24) NOT NULL DEFAULT '',
  `guid`      int unsigned NOT NULL DEFAULT 0,
  `wahl`      enum('vor','bleib') NOT NULL,
  `bot`       tinyint unsigned NOT NULL DEFAULT 0,
  `stufe`     tinyint unsigned NOT NULL DEFAULT 0,
  `zeit`      int unsigned NOT NULL,
  PRIMARY KEY (`phase`, `konto`),
  KEY `idx_phase_bot` (`phase`, `bot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 Stimmen je Konto und Kapitel';

-- Brief von Deckard Cain: höchstens einer je Konto und Kapitel
CREATE TABLE IF NOT EXISTS `sw_chronik_brief` (
  `phase`     varchar(16) NOT NULL,
  `konto`     int unsigned NOT NULL,
  `charakter` varchar(24) NOT NULL DEFAULT '',
  `zeit`      int unsigned NOT NULL,
  PRIMARY KEY (`phase`, `konto`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 verschickte Briefe';

-- Bonus +10 % Erfahrung und Ruf für alle Charaktere eines Kontos: „bleib“ 7 Tage im laufenden Kapitel,
-- „vor“ 3 Tage im neuen Kapitel (bis = 0, bis das neue Kapitel beginnt)
CREATE TABLE IF NOT EXISTS `sw_chronik_bonus` (
  `konto`  int unsigned NOT NULL,
  `phase`  varchar(16) NOT NULL COMMENT 'gilt in dieser Phase',
  `art`    enum('vor','bleib') NOT NULL,
  `tage`   tinyint unsigned NOT NULL DEFAULT 3,
  `bis`    int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`konto`, `phase`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 Bonus nach der Entscheidung';

-- Merker für phase_sql (sw): bei neuer Phase werden die Chronik-Quests aller Charaktere zurückgesetzt
CREATE TABLE IF NOT EXISTS `sw_chronik_runde` (
  `id`    tinyint unsigned NOT NULL,
  `phase` varchar(16) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-304 letzte Phase der Chronik-Quests';

-- Siege über Endgegner ohne verlässlichen Erfolg (SW-577, z. B. Onyxia auf Stufe 60): jeder Spieler, der beim Tod in der
-- Instanz war. sw_chronik_kapitel.erfolge nennt sie als „k<Kreatur>“.
CREATE TABLE IF NOT EXISTS `sw_chronik_sieg` (
  `guid`    int unsigned NOT NULL,
  `kreatur` int unsigned NOT NULL,
  `zeit`    int unsigned NOT NULL,
  PRIMARY KEY (`guid`, `kreatur`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='SW-577 Waage der Chronik: Siege über Endgegner';
