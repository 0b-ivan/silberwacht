-- SW Playerbots 0058 (Navi): laufende Bot-Routen für die Live-Karte. Schreibt der Weltserver (REPLACE je Bot alle 20 s,
-- DELETE am Ende der Reise). punkte = JSON [[karte, x, y, art], …], art g = zu Fuß, f = Flug, s = Schiff/Zeppelin,
-- p = Portal (Ziel). Läuft bei jedem Weltstart – darum IF NOT EXISTS; alte Zeilen vom letzten Lauf weg.
CREATE TABLE IF NOT EXISTS `sw_navi_route` (
  `guid` INT UNSIGNED NOT NULL,
  `grund` VARCHAR(32) NOT NULL DEFAULT '',
  `ziel_map` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `ziel_x` INT NOT NULL DEFAULT 0,
  `ziel_y` INT NOT NULL DEFAULT 0,
  `abschnitt` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `abschnitte` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `punkte` MEDIUMTEXT NOT NULL,
  `upd` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`guid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SW Navi: laufende Bot-Routen (Live-Karte)';
DELETE FROM `sw_navi_route`;
