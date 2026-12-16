#!/usr/bin/env bash
# Läuft auf der VM im Repo-Ordner, nach werkzeuge/mac-export.sh und docker compose build:
# Dump einspielen, Volumes (WordPress, mod-pbc) zurückspielen, Stack starten, WordPress-Adresse umstellen.
#   werkzeuge/vm-import.sh                  neuesten Dump aus <ziel>/import nehmen (Ordner neben dem Repo)
#   werkzeuge/vm-import.sh <dump.sql.gz>    bestimmten Dump nehmen
# Nur für eine leere Datenbank: hat sw-db schon Spieldaten, bricht das Skript ab.
set -euo pipefail
cd "$(dirname "$0")/.."
die() { echo "[x] $*" >&2; exit 1; }
log() { echo "==> $*"; }
envval() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1; }

imp="${SW_IMPORT_DIR:-$(cd .. && pwd)/import}"
dump="${1:-$(ls -1t "$imp"/sw-db-*.sql.gz 2>/dev/null | head -1 || true)}"
[ -f .env ] || die "Keine .env – die legt werkzeuge/mac-export.sh an (Vorlage: .env.example)."
[ -n "$dump" ] && [ -f "$dump" ] || die "Kein Dump gefunden (gesucht: $imp/sw-db-*.sql.gz)."
for img in sw-server sw-cms sw-dashboard sw-register sw-playermap; do
  docker image inspect "$img:latest" >/dev/null 2>&1 || die "Image $img:latest fehlt – erst: docker compose build"
done
addr="$(envval SW_REALM_ADDRESS)"
case "$addr" in ""|127.0.0.1|localhost) die "SW_REALM_ADDRESS in .env ist '$addr' – die LAN-IP der VM eintragen." ;; esac
pass="$(envval SW_DB_PASS)"; pass="${pass:-ascent}"

log "Container und Volumes anlegen (es startet noch nichts)"
docker compose create

docker compose up -d db
until [ "$(docker inspect -f '{{.State.Health.Status}}' sw-db)" = healthy ]; do sleep 2; done
if docker compose exec -T -e MYSQL_PWD="$pass" db mysql -uroot -N -e "SHOW DATABASES LIKE 'acore_world'" | grep -q .; then
  die "sw-db enthält schon acore_world – das Skript ist nur für eine leere Datenbank gedacht."
fi
werkzeuge/db-import.sh "$dump"

for v in cms pbc; do
  f="$imp/volumes/$v.tar.gz"
  [ -f "$f" ] || { echo "[!] $f fehlt – Volume sw_$v bleibt leer" >&2; continue; }
  # "docker compose create" füllt sw_cms schon mit dem WordPress-Kern aus dem Image. Ohne wp-content/uploads
  # ist das nur dieser Kern (keine Seite eingerichtet) und wird ersetzt; sonst nichts überschreiben.
  probe='find /v -mindepth 1 -print -quit'
  [ "$v" = cms ] && probe='[ -d /v/wp-content/uploads ] && echo belegt || true'
  if docker run --rm --entrypoint sh -v "sw_$v:/v" sw-cms:latest -c "$probe" | grep -q .; then
    echo "[!] Volume sw_$v ist nicht leer – nicht überschrieben" >&2; continue
  fi
  docker run --rm --entrypoint sh -v "sw_$v:/v" sw-cms:latest -c 'find /v -mindepth 1 -delete'
  log "Volume sw_$v zurückspielen"
  docker run --rm -i --entrypoint tar -v "sw_$v:/v" sw-cms:latest --numeric-owner -xzf - -C /v < "$f"
done

mkdir -p backups   # Dashboard-Backups (SW_BACKUP_DIR), sonst legt Docker den Ordner als root an
log "Stack starten"
docker compose up -d

# WordPress speichert seine Adresse in der DB (vom Mac: http://127.0.0.1) – auf die neue umstellen
new="$(envval CMS_URL)"; new="${new:-http://$addr}"
log "Warte auf WordPress …"
for _ in $(seq 1 100); do
  docker exec sw-cms wp --allow-root core is-installed >/dev/null 2>&1 && break; sleep 3
done
old="$(docker exec sw-cms wp --allow-root option get siteurl 2>/dev/null || true)"
if [ -z "$old" ]; then
  echo "[!] WordPress antwortet nicht – Adresse später selbst umstellen:" >&2
  echo "    docker exec sw-cms wp --allow-root search-replace <alt> $new --all-tables --skip-columns=guid" >&2
elif [ "$old" != "$new" ]; then
  log "WordPress-Adresse: $old → $new"
  docker exec sw-cms wp --allow-root search-replace "$old" "$new" --all-tables --skip-columns=guid --report-changed-only
  docker exec sw-cms wp --allow-root cache flush >/dev/null 2>&1 || true
fi

cat <<EOF

Fertig. Prüfen:
  docker compose ps                   alle Container "Up", sw-world braucht beim ersten Start einige Minuten
  docker logs -f sw-world            DB-Updater und Modul-SQL laufen beim ersten Start
  http://$addr                        Website, :8091 Dashboard, :8092 Registrierung
Client: in realmlist.wtf  set realmlist $addr
EOF
