-- SW-508 (Epic SW-464): im Spiel gesetzte Orte der Belagerungsportale (.citysiege portal), mod-city-siege Patch 0018.
-- art 0 = Heerportal in der Hauptstadt der Angreifer, 1 = Zielportal vor der belagerten Stadt.
-- stadt = Stadt-Id des Moduls: 0 Sturmwind, 1 Eisenschmiede, 2 Darnassus, 3 Exodar, 4 Orgrimmar, 5 Unterstadt, 6 Donnerfels, 7 Silbermond.
-- Läuft bei jedem Weltstart: Tabelle nie leeren, die Einträge setzt der GM im Spiel. Feste Orte für Live unten per INSERT IGNORE.
CREATE TABLE IF NOT EXISTS sw_belagerung_portal (
  stadt   TINYINT UNSIGNED  NOT NULL,
  art     TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  map     SMALLINT UNSIGNED NOT NULL,
  x       FLOAT NOT NULL,
  y       FLOAT NOT NULL,
  z       FLOAT NOT NULL,
  o       FLOAT NOT NULL,
  von     VARCHAR(12) NOT NULL DEFAULT '',
  gesetzt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (stadt, art)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- SW-513/539: Lagerpunkte vor Unterstadt (2 Zelt, 3/4 Nachhut, 5 Tor, 6 Innenhof), im Spiel gesetzt 6./7.12.
INSERT IGNORE INTO sw_belagerung_portal (stadt, art, map, x, y, z, o, von) VALUES
 (5, 2, 0, 2001.06, 285.476, 48.1343, 3.45022, 'Caintest'),
 (5, 3, 0, 2001.22, 212.111, 34.05,   5.09092, 'Caintest'),
 (5, 4, 0, 1946.43, 297.794, 38.465,  2.03415, 'Caintest'),
 (5, 5, 0, 1881,    240.1,   59.2347, 3.14,    'Caintest'),
 (5, 6, 0, 1815,    240,     60.8,    3.14159, 'Caintest');
