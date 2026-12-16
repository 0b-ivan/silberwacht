-- Datenbank der Verwaltung (acore_dashboard): Tabellen, die außer dem Dashboard auch andere Dienste brauchen.
-- Läuft bei jedem Start über db-users.sh, muss idempotent sein. Neue gemeinsame Tabellen hier, nicht im Dienst-Code.
CREATE DATABASE IF NOT EXISTS acore_dashboard CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE acore_dashboard;

-- Neustart-Plan: Dashboard plant (Seite „Neustart-Plan“), der Verwalter führt aus (dienste/verwalter/plan.py).
CREATE TABLE IF NOT EXISTS sw_plan_settings (
  k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(2000) NOT NULL DEFAULT ''   -- 2000: Testauswahl des Nachtspuks (spuk_nur)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE sw_plan_settings MODIFY v VARCHAR(2000) NOT NULL DEFAULT '';
CREATE TABLE IF NOT EXISTS sw_plan_auftrag (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  aktion ENUM('restart','shutdown','start') NOT NULL,
  zeit DATETIME NOT NULL,
  countdown INT UNSIGNED NOT NULL DEFAULT 300,
  grund VARCHAR(200) NOT NULL DEFAULT '',
  status ENUM('geplant','laeuft','erledigt','abgebrochen','fehler') NOT NULL DEFAULT 'geplant',
  meldung VARCHAR(255) NOT NULL DEFAULT '',
  erstellt_von VARCHAR(64) NOT NULL DEFAULT '',
  erstellt_am DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ausgefuehrt_am DATETIME NULL,
  KEY status_zeit (status, zeit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sw_plan_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  zeit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  text VARCHAR(500) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
