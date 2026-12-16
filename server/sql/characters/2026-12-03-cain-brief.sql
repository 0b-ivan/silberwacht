SET NAMES utf8mb4;
-- Cains Brief „Was geschah, während Ihr fort wart“ (Arbeitsbrett SW-333, Epic SW-328): Wer nach mindestens 3 Tagen wieder
-- in die Welt kommt, bekommt von Deckard Cain einen Brief mit dem Wichtigsten seit dem letzten Besuch.
-- Die Website (docker/cms/features/_cain.php) schreibt alle 5 Minuten die geprüften Sätze nach sw_cain_ereignis,
-- lua_scripts/SW_CainBrief.lua merkt sich je Konto den letzten Besuch und verschickt den Brief. Idempotent.

-- Cains Sätze (reiner Text, Zeitwort fest: „Am 30. November …“). art „stand“ = wie es heute steht (Kapitel, Waage).
CREATE TABLE IF NOT EXISTS `sw_cain_ereignis` (
  `id`      int unsigned NOT NULL AUTO_INCREMENT,
  `ts`      int unsigned NOT NULL DEFAULT 0,
  `art`     varchar(16) NOT NULL,
  `gewicht` tinyint unsigned NOT NULL DEFAULT 1,
  `satz`    varchar(1000) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ts` (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Cains Sätze für den Brief (SW-333), schreibt features/_cain.php';

-- Je Konto: letzter Besuch (Ein- oder Ausloggen eines Charakters) und wann zuletzt ein Brief kam.
CREATE TABLE IF NOT EXISTS `sw_cain_gesehen` (
  `konto`   int unsigned NOT NULL,
  `zuletzt` int unsigned NOT NULL DEFAULT 0,
  `brief`   int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`konto`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Letzter Besuch je Konto für Cains Brief (SW-333)';
