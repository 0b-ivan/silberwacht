-- Legt die vier Spiel-Datenbanken leer an (läuft einmal, beim ersten Start des DB-Volumes).
-- Den Inhalt (Tabellen, Weltdaten) spielt der Server selbst ein (Updates.AutoSetup); er fragt sonst interaktiv nach dem Anlegen.
CREATE DATABASE IF NOT EXISTS acore_auth       DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_characters DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_world      DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS acore_playerbots DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
