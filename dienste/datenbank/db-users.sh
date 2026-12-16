#!/usr/bin/env bash
# Legt die MySQL-Benutzer der Web-Dienste an (läuft bei jedem "docker compose up" als Einmal-Container).
# Jeder Benutzer bekommt nur die Rechte, die er braucht. Ohne Passwort in .env wird er übersprungen.
# Schlägt ein Block fehl (z. B. Tabellen fehlen noch vor dem ersten DB-Import), geht es trotzdem weiter.
set -uo pipefail
# Geheimnisse dieses Dienstes laden (erzeugt von init; eingebunden ist nur der eigene Unterordner)
if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi
export MYSQL_PWD="${SW_DB_PASS:?}"
fehler=0   # wird 1, sobald ein Schritt scheitert; der Dienst endet dann ≠ 0 und Compose startet die abhängigen Dienste nicht
m() { mysql -h db -uroot --connect-timeout=10 -e "$1"; }
q() { printf "%s" "$1" | sed "s/'/''/g"; } # SQL-String quoten

until mysqladmin -h db -uroot ping --silent 2>/dev/null; do sleep 2; done

user_block() { # <name> <passwort> <grants...>
  local u="$1" p; p="$(q "$2")"; shift 2
  local sql="CREATE USER IF NOT EXISTS '$u'@'%' IDENTIFIED BY '$p'; ALTER USER '$u'@'%' IDENTIFIED BY '$p';"
  local g; for g in "$@"; do sql="$sql GRANT $g TO '$u'@'%';"; done
  if m "$sql"; then echo "[db-users] $u: ok"; else echo "[db-users] $u: FEHLER (fehlen die Datenbanken noch?)" >&2; fehler=1; fi
}

if [ -n "${PLAYERMAP_DB_PASS:-}" ]; then
  user_block playermap "$PLAYERMAP_DB_PASS" \
    "SELECT ON acore_auth.realmlist" "SELECT ON acore_auth.account_access" "SELECT ON acore_auth.uptime" \
    "SELECT ON acore_characters.*"
fi

if [ -n "${REGISTER_DB_PASS:-}" ]; then
  user_block register "$REGISTER_DB_PASS" \
    "SELECT, INSERT, UPDATE ON acore_auth.account" "SELECT ON acore_characters.*"
fi

if [ -n "${DASHBOARD_DB_PASS:-}" ]; then
  # Das Dashboard kann beliebiges SQL ausführen und Backups ziehen – es ist faktisch Admin.
  # PROCESS braucht mysqldump für Tablespace-Infos.
  user_block dashboard "$DASHBOARD_DB_PASS" \
    "ALL PRIVILEGES ON acore_auth.*" "ALL PRIVILEGES ON acore_world.*" "ALL PRIVILEGES ON acore_characters.*" \
    "ALL PRIVILEGES ON acore_playerbots.*" "ALL PRIVILEGES ON acore_dashboard.*" "ALL PRIVILEGES ON sw_spieler.*" \
    "PROCESS ON *.*"
fi
# SW-87 (27.11.2026): eigene Datenbank der Spieler hinter den Bots (Identität, Gedächtnis, Beziehungen …).
# Liegt bewusst nicht in acore_characters, denn Stunde null leert dort alles (werkzeuge/sw-stunde-null.sh).
# Tabellen legt die Website an (features/spieler.php); Welt und CMS schreiben nur hier, nie in den Spielstand.
m "CREATE DATABASE IF NOT EXISTS sw_spieler CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" \
  || { echo "[db-users] sw_spieler: FEHLER" >&2; fehler=1; }

# Verwaltung (acore_dashboard): gemeinsame Tabellen, z. B. Neustart-Plan (Dashboard plant, Verwalter führt aus)
mysql -h db -uroot --connect-timeout=10 < /dashboard.sql && echo "[db-users] acore_dashboard: ok" \
  || { echo "[db-users] acore_dashboard: FEHLER" >&2; fehler=1; }
if [ -n "${CMS_DB_PASS:-}" ]; then
  # WordPress-CMS: eigene DB acore_cms; Spiel-DBs für Registrierung, Charakter-Tools und Shop.
  # Accounts legt es per SOAP an, Passwortänderungen und Charakter-Dienste schreiben direkt.
  m "CREATE DATABASE IF NOT EXISTS acore_cms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" \
    || { echo "[db-users] acore_cms: FEHLER" >&2; fehler=1; }
  user_block cms "$CMS_DB_PASS" \
    "ALL PRIVILEGES ON acore_cms.*" "ALL PRIVILEGES ON sw_spieler.*" \
    "SELECT, INSERT, UPDATE, DELETE ON acore_auth.*" "SELECT, INSERT, UPDATE, DELETE ON acore_characters.*" \
    "SELECT ON acore_world.*"
fi
exit "$fehler"
