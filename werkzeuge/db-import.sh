#!/usr/bin/env bash
# Spielt einen Dump (aus ./sw-pb bzw. mysqldump --databases ...) in den DB-Container ein.
#   werkzeuge/db-import.sh backup/sw-db.sql.gz
# Nur für eine frische, leere Datenbank gedacht: vorhandene Tabellen werden überschrieben.
set -euo pipefail
cd "$(dirname "$0")/.."
dump="${1:?Pfad zum Dump (.sql oder .sql.gz)}"
[ -f "$dump" ] || { echo "Nicht gefunden: $dump" >&2; exit 1; }
cat_dump() { case "$dump" in *.gz) gunzip -c "$dump" ;; *) cat "$dump" ;; esac; }
n="$(cat_dump | grep -c '^CREATE DATABASE' || true)"
[ "$n" -ge 4 ] || { echo "Dump enthält nur $n von 4 Datenbanken (leer/abgebrochen?) – Abbruch." >&2; exit 1; }
pass="$(sed -n 's/^SW_DB_PASS=//p' .env 2>/dev/null)"; pass="${pass:-ascent}"

docker compose up -d db
until [ "$(docker inspect -f '{{.State.Health.Status}}' sw-db)" = healthy ]; do sleep 2; done

echo "==> Import $dump (dauert einige Minuten) …"
cat_dump | docker compose exec -T -e MYSQL_PWD="$pass" db mysql -uroot
docker compose exec -T -e MYSQL_PWD="$pass" db mysql -uroot -t -e "
  SELECT table_schema AS db, COUNT(*) AS tabellen FROM information_schema.tables
    WHERE table_schema LIKE 'acore%' GROUP BY 1;"
have="$(docker compose exec -T -e MYSQL_PWD="$pass" db mysql -uroot -N -e "
  SELECT COUNT(DISTINCT table_schema) FROM information_schema.tables
    WHERE table_schema IN ('acore_auth','acore_characters','acore_world','acore_playerbots');")"
[ "${have//[^0-9]/}" = 4 ] || { echo "Import unvollständig: nur ${have//[^0-9]/} von 4 Datenbanken vorhanden." >&2; exit 1; }
echo "==> Fertig. Server starten: docker compose up -d"
