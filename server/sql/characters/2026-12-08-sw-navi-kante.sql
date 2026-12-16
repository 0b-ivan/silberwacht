SET NAMES utf8mb4;
-- SW-611 Navi-Gedächtnis (Patch mod-playerbots 0153, Schalter „navi-lernen“): Erfahrung der Bots je Fußweg des Navi-Netzes.
-- Schlüssel sind die Netz-Koordinaten (gerundete yd beider Knoten), weil sich die Knotennummern mit jedem Netzaufbau ändern.
-- versuche/haenger/ist_sek/soll_sek verblassen beim Schreiben und Lesen mit Playerbots.Sw.Navi.Lernen.Halbwertszeit
-- (Bezug: stand = Unixzeit des letzten Schreibens). Stunde Null leert die Tabelle (sw-stunde-null.sh, CH_RAUSCHEN).
CREATE TABLE IF NOT EXISTS sw_navi_kante (
  map      INT UNSIGNED NOT NULL,
  x1       INT NOT NULL,
  y1       INT NOT NULL,
  x2       INT NOT NULL,
  y2       INT NOT NULL,
  versuche FLOAT NOT NULL DEFAULT 0,
  haenger  FLOAT NOT NULL DEFAULT 0,
  ist_sek  FLOAT NOT NULL DEFAULT 0,
  soll_sek FLOAT NOT NULL DEFAULT 0,
  stand    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (map, x1, y1, x2, y2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
