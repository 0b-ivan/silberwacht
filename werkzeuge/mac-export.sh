#!/usr/bin/env bash
# Läuft auf dem Mac: alles für den Umzug auf die Proxmox-VM kopieren – Repo (mit .git, data/zam-cache,
# daten/karten-kacheln), Client-Daten (dbc/maps/Cameras/vmaps/mmaps), Datenbank-Dump und die Docker-Volumes
# von WordPress und mod-pbc. Auf der VM geht es danach mit werkzeuge/vm-import.sh weiter.
#
#   werkzeuge/mac-export.sh --vorab ivan@192.168.1.50   Repo + Client-Daten vorab kopieren, Server darf laufen
#   werkzeuge/mac-export.sh ivan@192.168.1.50           alles (Spielserver vorher stoppen)
#   werkzeuge/mac-export.sh ivan@192.168.1.50 /opt/sw  anderes Ziel als /srv/sw
#   werkzeuge/mac-export.sh /Volumes/USB/sw            in einen Ordner statt per SSH (USB-Platte, NAS-Mount)
#   werkzeuge/mac-export.sh local                       nur Dump nach daten/sicherungen/
#
# Ablage im Ziel:  <ziel>/repo   Repo mit .env (aus der Mac-.env, Pfade/Adresse angepasst; .env.mac = Original)
#                  <ziel>/data   dbc, maps, Cameras, vmaps, mmaps
#                  <ziel>/import sw-db-*.sql.gz, volumes/cms.tar.gz, volumes/pbc.tar.gz
# Mehrfach aufrufbar: rsync überträgt nur Änderungen. Eine schon vorhandene .env auf der VM bleibt unangetastet.
# SW_VM_ADDRESS=<IP> setzt SW_REALM_ADDRESS/SW_WEB_BIND der neuen .env (Standard: IP aus dem SSH-Ziel).
# DB-Quelle: läuft der Container sw-db (Docker Desktop), wird dort gedumpt, sonst das native MySQL von ./sw-pb.
set -euo pipefail
cd "$(dirname "$0")/.."
repo="$(pwd)"
die() { echo "[x] $*" >&2; exit 1; }
log() { echo "==> $*"; }
envval() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1; }

vorab=0
if [ "${1:-}" = --vorab ]; then vorab=1; shift; fi
target="${1:?Ziel: ssh-Ziel (ivan@192.168.1.50), Ordner (/Volumes/USB/sw) oder local}"
if [ "$target" = local ]; then
  [ "$vorab" = 0 ] || die "--vorab ergibt mit local keinen Sinn."
  mode=local
elif [[ "$target" == /* ]]; then
  mode=dir; dest="${2:-$target}"
else
  mode=ssh; dest="${2:-/srv/sw}"
fi

: "${SW_SERVER_DIR:=$(cd .. && pwd)}"
: "${SW_HOME:=$HOME/GermanUnityCore-pb}"
repack="$(envval SW_REPACK_DATA)"; repack="${repack:-$SW_SERVER_DIR/_Logs/_Serverdateien}"   # dbc, maps, Cameras
maps="$(envval SW_MAPS_DATA)";     maps="${maps:-$SW_HOME/data}"                            # vmaps, mmaps von ./sw-pb extract
need_dbs="acore_auth acore_characters acore_world acore_playerbots"
opt_dbs="acore_dashboard acore_cms sw_spieler"   # gibt es nur im Docker-Stack (sw_spieler: SW-87)
dump_opts="--single-transaction --routines --triggers --events --set-gtid-purged=OFF --databases"
volumes="cms pbc"                     # sw_cms = WordPress samt Uploads, sw_pbc = mod-pbc-Zustand

docker_up() { docker ps --format '{{.Names}}' 2>/dev/null | grep -qx "$1"; }

tmp=""; envtmp=""; started=0
cleanup() {
  [ -z "$tmp" ] || rm -f "$tmp"
  [ -z "$envtmp" ] || rm -rf "$envtmp"
  if [ "$started" = 1 ]; then echo "==> natives MySQL wieder herunterfahren"; "$my/mysqladmin" --defaults-extra-file="$cnf" shutdown >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT

# ------------------------------------------------------------------ Ziel: Befehle und Kopieren
case "$mode" in
  ssh) on_target() { ssh "$target" "$@"; }; dst() { echo "$target:$1"; } ;;
  dir) on_target() { bash -c "$*"; };       dst() { echo "$1"; } ;;
  *)   on_target() { :; };                  dst() { :; } ;;
esac
copy() { rsync -a --partial "$@"; }

if [ "$mode" != local ]; then
  for d in dbc maps Cameras; do [ -d "$repack/$d" ] || die "Fehlt: $repack/$d"; done
  for d in vmaps mmaps; do [ -d "$maps/$d" ] || die "Fehlt: $maps/$d (erst ./sw-pb extract)"; done
  [ -f .env ] || die "Keine .env im Repo – ohne sie fehlen auf der VM alle Passwörter."
  if [ "$mode" = ssh ]; then
    ssh -o BatchMode=yes -o ConnectTimeout=10 "$target" true 2>/dev/null \
      || die "SSH nach $target geht nicht ohne Passwort-Abfrage – erst: ssh-copy-id $target"
    on_target 'command -v rsync >/dev/null' || die "Auf der VM fehlt rsync: sudo apt install rsync"
  fi
fi

# ------------------------------------------------------------------ Dump und Volumes (nicht bei --vorab)
dump=""
if [ "$vorab" = 0 ]; then
  pgrep -qf 'bin/worldserver' && die "Ein nativer worldserver läuft – erst ./sw-pb stop (MySQL muss weiterlaufen)."
  docker_up sw-world && die "Container sw-world läuft – erst: docker compose stop world auth"

  if docker_up sw-db; then
    src=docker
    pass="$(envval SW_DB_PASS)"; pass="${pass:-ascent}"
    mysqlc() { docker exec -i -e MYSQL_PWD="$pass" sw-db mysql -uroot "$@"; }
    dumpc()  { docker exec -i -e MYSQL_PWD="$pass" sw-db mysqldump -uroot "$@"; }
  else
    src=native
    cnf="$SW_HOME/mysql/client.cnf"
    [ -f "$cnf" ] || die "Weder Container sw-db noch $cnf gefunden."
    my="$(brew --prefix mysql@8.4)/bin"
    mysqlc() { "$my/mysql" --defaults-extra-file="$cnf" "$@"; }
    dumpc()  { "$my/mysqldump" --defaults-extra-file="$cnf" "$@"; }
    if ! "$my/mysqladmin" --defaults-extra-file="$cnf" ping >/dev/null 2>&1; then
      # ./sw-pb stop fährt auch MySQL herunter – für den Dump kurz allein starten
      log "Natives MySQL läuft nicht – starte es nur für den Dump …"
      "$my/mysqld" --defaults-file="$SW_HOME/mysql/my.cnf" >/dev/null 2>&1 &
      started=1
      for _ in $(seq 1 60); do "$my/mysqladmin" --defaults-extra-file="$cnf" ping >/dev/null 2>&1 && break; sleep 1; done
      "$my/mysqladmin" --defaults-extra-file="$cnf" ping >/dev/null 2>&1 || die "MySQL startet nicht (Log: $SW_HOME/mysql/mysqld.err)"
    fi
  fi

  have="$(mysqlc -N -e 'SHOW DATABASES' | tr '\n' ' ')"
  dbs=""
  for d in $need_dbs; do [[ " $have " == *" $d "* ]] || die "Datenbank $d fehlt in der Quelle ($src)."; dbs="$dbs $d"; done
  for d in $opt_dbs; do
    if [[ " $have " == *" $d "* ]]; then dbs="$dbs $d"; fi
  done

  mkdir -p backups
  dump="daten/sicherungen/sw-db-$(date +%Y%m%d-%H%M).sql.gz"
  tmp="$dump.part"
  log "Dump ($src):$dbs → $dump"
  # shellcheck disable=SC2086
  dumpc $dump_opts $dbs | gzip > "$tmp"
  gzip -t "$tmp"
  want="$(wc -w <<<"$dbs" | tr -d ' ')"
  n="$(gunzip -c "$tmp" | grep -c '^CREATE DATABASE' || true)"
  [ "$n" = "$want" ] || { die "Dump unvollständig ($n von $want Datenbanken) – nicht verwenden."; }
  mv "$tmp" "$dump"; tmp=""
  log "Dump: $(du -h "$dump" | cut -f1)"

  if [ "$mode" = local ]; then
    echo; echo "Fertig: $dump  (Einspielen in einen frischen Stack: werkzeuge/db-import.sh $dump)"
    exit 0
  fi

  voldir="daten/sicherungen/volumes-$(date +%Y%m%d-%H%M)"
  if [ "$src" = docker ]; then
    mkdir -p "$voldir"
    docker image inspect sw-cms:latest >/dev/null 2>&1 || die "Image sw-cms:latest fehlt (dient als tar-Werkzeug)."
    for v in $volumes; do
      docker volume inspect "sw_$v" >/dev/null 2>&1 || { echo "[!] Volume sw_$v fehlt – übersprungen" >&2; continue; }
      log "Volume sw_$v sichern"
      docker run --rm --entrypoint tar -v "sw_$v:/v:ro" sw-cms:latest --numeric-owner -czf - -C /v . > "$voldir/$v.tar.gz"
      gzip -t "$voldir/$v.tar.gz"
      echo "    $(du -h "$voldir/$v.tar.gz" | cut -f1)"
    done
  fi
fi

# ------------------------------------------------------------------ Kopieren
log "Zielordner anlegen: $(dst "$dest")"
if [ "$mode" = ssh ]; then
  ssh -t "$target" "sudo mkdir -p '$dest/data' '$dest/import/volumes' '$dest/repo' && sudo chown \"\$(id -u):\$(id -g)\" '$dest' '$dest/data' '$dest/import' '$dest/import/volumes' '$dest/repo'"
else
  mkdir -p "$dest/data" "$dest/import/volumes" "$dest/repo"
fi

log "Client-Daten kopieren (beim ersten Mal ~9 GB) …"
copy "$repack/dbc" "$repack/maps" "$repack/Cameras" "$(dst "$dest/data/")"
copy "$maps/vmaps" "$maps/mmaps" "$(dst "$dest/data/")"

log "Repo kopieren (mit .git, data/zam-cache und daten/karten-kacheln) …"
# --del räumt auf der VM weg, was es auf dem Mac nicht mehr gibt; ausgeschlossene Pfade (.env, backups) bleiben
copy --del --exclude=/.env --exclude=/.env.mac --exclude='/.env.bak*' --exclude=/backups/ \
  --exclude=.DS_Store --exclude=/e2e/out/ ./ "$(dst "$dest/repo/")"

# .env für die VM: Datenpfade auf <ziel>/data, Adresse auf die VM-IP. Nur anlegen, wenn dort noch keine liegt.
addr="${SW_VM_ADDRESS:-}"
if [ -z "$addr" ] && [ "$mode" = ssh ]; then
  h="${target#*@}"; [[ "$h" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] && addr="$h"
fi
envtmp="$(mktemp -d)"
setkey() {  # setkey DATEI KEY WERT – ersetzt die (letzte) Zeile KEY=… oder hängt sie an
  awk -v k="$2" -v v="$3" 'BEGIN{d=0} $0 ~ "^"k"=" {print k"="v; d=1; next} {print} END{if(!d) print k"="v}' "$1" > "$1.n" && mv "$1.n" "$1"
}
cp .env "$envtmp/.env.mac"; cp .env "$envtmp/.env"
setkey "$envtmp/.env" SW_REPACK_DATA "$dest/data"
setkey "$envtmp/.env" SW_MAPS_DATA "$dest/data"
if [ -n "$addr" ]; then
  setkey "$envtmp/.env" SW_REALM_ADDRESS "$addr"
  setkey "$envtmp/.env" SW_WEB_BIND "$addr"
  if [ -n "$(envval CMS_URL)" ]; then setkey "$envtmp/.env" CMS_URL "http://$addr"; fi
fi
chmod 600 "$envtmp/.env" "$envtmp/.env.mac"
copy "$envtmp/.env.mac" "$(dst "$dest/repo/")"
copy --ignore-existing "$envtmp/.env" "$(dst "$dest/repo/")"

if [ -n "$dump" ]; then
  log "Dump und Volumes kopieren"
  copy "$dump" "$(dst "$dest/import/")"
  if [ -d "${voldir:-/nonexistent}" ]; then copy "$voldir/" "$(dst "$dest/import/volumes/")"; fi
fi

echo
if [ "$vorab" = 1 ]; then
  cat <<EOF
Vorab-Kopie fertig. Auf der VM jetzt schon die Images bauen (dauert lange, der Mac-Server läuft weiter):
  cd $dest/repo && docker compose build
Zum Umzug: Spielserver stoppen (docker compose stop world auth) und dieses Skript ohne --vorab nochmal starten.
EOF
else
  [ -n "$addr" ] || echo "[!] Keine VM-IP bekannt: in $dest/repo/.env SW_REALM_ADDRESS und SW_WEB_BIND selbst setzen."
  cat <<EOF
Fertig. Weiter auf der VM:
  cd $dest/repo
  docker compose build          # falls noch nicht nach --vorab geschehen
  werkzeuge/vm-import.sh           # Dump + Volumes einspielen, starten, WordPress-Adresse umstellen
Den Mac-Stack danach NICHT mehr starten (docker compose stop) – sonst laufen zwei Welten mit denselben Accounts.
EOF
fi
