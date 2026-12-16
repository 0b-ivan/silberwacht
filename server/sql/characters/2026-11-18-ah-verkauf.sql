-- Börse von Azeroth: echte Verkaufspreise statt Angebotspreise (SW 18.11.2026).
-- Problem: Gold-Index und Kurse rechneten nur mit den Sofortkaufpreisen laufender Angebote – was tatsächlich
-- bezahlt wurde, speicherte niemand. Der ALE-Hook für erfolgreiche Auktionen feuert nur, wenn der Verkäufer online
-- ist (Handelskontor und Offline-Spieler fehlen), taugt also nicht.
-- Lösung: Jeder Verkauf erzeugt beim Verkäufer eine Auktionspost (messageType 2), Betreff
-- "Ware:Zufallseigenschaft:2:AuktionsId:Anzahl", Text "Käufer(hex):Gebot:Sofortkauf:Anzahlung:Gebühr:…".
-- Das Gebot ist der bezahlte Preis (bei Sofortkauf = Sofortkaufpreis). Ein Trigger schreibt daraus sw_ah_verkauf.
-- Die Post wird mit MailDeliveryDelay (3600 s) Verzögerung zugestellt, beim Einfügen ist aber gerade verkauft worden.
-- Nachtrag aus der vorhandenen Auktionspost (zeit = Zustellung − 3600 s). Fehler im Trigger werden geschluckt,
-- damit nie eine Auktionspost verloren geht.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sw_ah_verkauf` (
  `auktion` int unsigned NOT NULL,
  `zeit`    int unsigned NOT NULL,
  `haus`    tinyint unsigned NOT NULL,
  `entry`   int unsigned NOT NULL,
  `menge`   int unsigned NOT NULL,
  `preis`   bigint unsigned NOT NULL,
  `kaeufer` int unsigned NOT NULL DEFAULT 0,
  `verkaeufer` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`auktion`),
  KEY `entry_zeit` (`entry`, `zeit`),
  KEY `zeit` (`zeit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO sw_ah_verkauf (auktion, zeit, haus, entry, menge, preis, kaeufer, verkaeufer)
SELECT CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(subject, ':', 4), ':', -1) AS UNSIGNED),
       GREATEST(CAST(deliver_time AS SIGNED) - 3600, 0), sender,
       CAST(SUBSTRING_INDEX(subject, ':', 1) AS UNSIGNED),
       GREATEST(CAST(SUBSTRING_INDEX(subject, ':', -1) AS UNSIGNED), 1),
       CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(body, ':', 2), ':', -1) AS UNSIGNED),
       IFNULL(CONV(TRIM(SUBSTRING_INDEX(body, ':', 1)), 16, 10), 0) & 0xFFFFFFFF, receiver
FROM mail
WHERE messageType = 2 AND subject REGEXP '^[0-9]+:[0-9]+:2:[0-9]+:[0-9]+$'
  AND body REGEXP '^ *[0-9A-Fa-f]+:[0-9]+:';

DROP TRIGGER IF EXISTS sw_ah_verkauf_mail;
DELIMITER //
CREATE TRIGGER sw_ah_verkauf_mail AFTER INSERT ON mail FOR EACH ROW
BEGIN
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
  IF NEW.messageType = 2 AND NEW.subject REGEXP '^[0-9]+:[0-9]+:2:[0-9]+:[0-9]+$'
     AND NEW.body REGEXP '^ *[0-9A-Fa-f]+:[0-9]+:' THEN
    INSERT IGNORE INTO sw_ah_verkauf (auktion, zeit, haus, entry, menge, preis, kaeufer, verkaeufer)
    VALUES (CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(NEW.subject, ':', 4), ':', -1) AS UNSIGNED),
            UNIX_TIMESTAMP(), NEW.sender,
            CAST(SUBSTRING_INDEX(NEW.subject, ':', 1) AS UNSIGNED),
            GREATEST(CAST(SUBSTRING_INDEX(NEW.subject, ':', -1) AS UNSIGNED), 1),
            CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(NEW.body, ':', 2), ':', -1) AS UNSIGNED),
            IFNULL(CONV(TRIM(SUBSTRING_INDEX(NEW.body, ':', 1)), 16, 10), 0) & 0xFFFFFFFF, NEW.receiver);
  END IF;
END//
DELIMITER ;
