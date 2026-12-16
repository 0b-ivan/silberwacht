-- mod-sw-turnier: wöchentliches 3v3-Arenaturnier (Qualifikation + K.-o.-Hauptturnier)
-- Gelesen auch von der Website (Turnierbaum, Ranking, Kalender, Zeitung) und vom Ruhm-System (Preise).

CREATE TABLE IF NOT EXISTS `sw_turnier` (
  `id`              INT UNSIGNED     NOT NULL,
  `name`            VARCHAR(100)     NOT NULL,
  `status`          VARCHAR(16)      NOT NULL DEFAULT 'angekuendigt', -- angekuendigt|anmeldung|quali|haupt|beendet|abgebrochen
  `einladung`       INT UNSIGNED     NOT NULL DEFAULT 0,  -- Unix-Zeit: Briefe gehen raus
  `anmeldeschluss`  INT UNSIGNED     NOT NULL DEFAULT 0,  -- Unix-Zeit: Auslosung
  `quali_start`     INT UNSIGNED     NOT NULL DEFAULT 0,
  `haupt_start`     INT UNSIGNED     NOT NULL DEFAULT 0,
  `runden_abstand`  SMALLINT UNSIGNED NOT NULL DEFAULT 15, -- Minuten zwischen zwei Runden
  `feld`            TINYINT UNSIGNED NOT NULL DEFAULT 8,  -- Teams im Hauptturnier
  `gesetzt`         TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- direkt gesetzte Teams
  `quali_runden`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `haupt_runden`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `eingeladen`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `sieger`          INT UNSIGNED     NOT NULL DEFAULT 0,  -- sw_turnier_team.id
  `test`            TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- Testturnier: keine Briefe, keine Preise
  `erstellt`        INT UNSIGNED     NOT NULL DEFAULT 0,
  `beendet`         INT UNSIGNED     NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_turnier_team` (
  `id`          INT UNSIGNED     NOT NULL,
  `turnier`     INT UNSIGNED     NOT NULL,
  `name`        VARCHAR(64)      NOT NULL,
  `art`         VARCHAR(8)       NOT NULL,              -- bot|spieler
  `arena_team`  INT UNSIGNED     NOT NULL DEFAULT 0,    -- arena_team.arenaTeamId (Bot-Teams)
  `kapitaen`    INT UNSIGNED     NOT NULL,              -- characters.guid
  `mitglieder`  VARCHAR(64)      NOT NULL,              -- guids, Komma-getrennt
  `wertung`     INT UNSIGNED     NOT NULL DEFAULT 0,    -- Arena-Wertung bei der Auslosung
  `setzplatz`   TINYINT UNSIGNED NOT NULL DEFAULT 0,    -- Setzplatz im Hauptturnier
  `quali_setz`  TINYINT UNSIGNED NOT NULL DEFAULT 0,    -- Setzplatz in der Qualifikation
  `gesetzt`     TINYINT UNSIGNED NOT NULL DEFAULT 0,    -- direkt im Hauptturnier
  `status`      VARCHAR(16)      NOT NULL DEFAULT 'angemeldet', -- angemeldet|quali|haupt|ausgeschieden|sieger
  `platz`       TINYINT UNSIGNED NOT NULL DEFAULT 0,    -- 1 Sieger, 2 Finale, 3 Halbfinale, 5 Viertelfinale …
  `angemeldet`  INT UNSIGNED     NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `turnier` (`turnier`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_turnier_spiel` (
  `id`         INT UNSIGNED     NOT NULL,
  `turnier`    INT UNSIGNED     NOT NULL,
  `phase`      VARCHAR(8)       NOT NULL,               -- quali|haupt
  `runde`      TINYINT UNSIGNED NOT NULL,               -- 1 = erste Runde der Phase
  `slot`       TINYINT UNSIGNED NOT NULL,               -- Position in der Runde (0 = oben)
  `team_a`     INT UNSIGNED     NOT NULL DEFAULT 0,
  `team_b`     INT UNSIGNED     NOT NULL DEFAULT 0,
  `sieger`     INT UNSIGNED     NOT NULL DEFAULT 0,
  `status`     VARCHAR(12)      NOT NULL DEFAULT 'offen', -- offen|geplant|aufruf|laeuft|beendet|freilos|kampflos|leer
  `geplant`    INT UNSIGNED     NOT NULL DEFAULT 0,
  `start`      INT UNSIGNED     NOT NULL DEFAULT 0,
  `ende`       INT UNSIGNED     NOT NULL DEFAULT 0,
  `karte`      INT UNSIGNED     NOT NULL DEFAULT 0,     -- Map-ID der Arena
  `schaden_a`  INT UNSIGNED     NOT NULL DEFAULT 0,
  `schaden_b`  INT UNSIGNED     NOT NULL DEFAULT 0,
  `heilung_a`  INT UNSIGNED     NOT NULL DEFAULT 0,
  `heilung_b`  INT UNSIGNED     NOT NULL DEFAULT 0,
  `notiz`      VARCHAR(255)     NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `platz` (`turnier`, `phase`, `runde`, `slot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_turnier_kaempfer` (
  `spiel`        INT UNSIGNED      NOT NULL,
  `guid`         INT UNSIGNED      NOT NULL,
  `team`         INT UNSIGNED      NOT NULL,
  `name`         VARCHAR(12)       NOT NULL,
  `klasse`       TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `rasse`        TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `schaden`      INT UNSIGNED      NOT NULL DEFAULT 0,
  `heilung`      INT UNSIGNED      NOT NULL DEFAULT 0,
  `todesstoesse` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `tode`         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`spiel`, `guid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_turnier_preis` (
  `id`            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `turnier`       INT UNSIGNED     NOT NULL,
  `team`          INT UNSIGNED     NOT NULL,
  `guid`          INT UNSIGNED     NOT NULL,
  `art`           VARCHAR(8)       NOT NULL,             -- titel|gold|ruhm|pokal
  `wert`          INT UNSIGNED     NOT NULL DEFAULT 0,   -- Kupfer, Ruhmespunkte, Titel-ID, Item-Entry
  `platz`         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `echt`          TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- 1 = echter Spieler (kein Zufallsbot)
  `web_vergeben`  TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- Ruhmespunkte von der Website gutgeschrieben
  `zeit`          INT UNSIGNED     NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `turnier` (`turnier`),
  KEY `offen` (`art`, `web_vergeben`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_turnier_einladung` (
  `turnier` INT UNSIGNED NOT NULL,
  `guid`    INT UNSIGNED NOT NULL,
  `zeit`    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`turnier`, `guid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
