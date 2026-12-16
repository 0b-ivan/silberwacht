#!/usr/bin/env bash
# Nullpunkt („Tag 1“) des Silberwacht-Stacks sichern und wiederherstellen – läuft auf der VM im Repo-Ordner.
#
#   werkzeuge/sw-nullpunkt.sh sichern [name] [--laufend] [--stehen-lassen]
#       Spielserver (world/auth) und Web-Dienste anhalten, alle Datenbanken je einzeln dumpen, die Volumes
#       sw_cms (WordPress samt Uploads) und sw_pbc (Begleiter-Schlüssel) sowie daten/charaktere (Karten)
#       packen, .env und Git-Stand merken → <ablage>/<name>/. Danach starten die Dienste wieder.
#         --laufend        nichts anhalten (Dump mit --single-transaction; Bots schreiben währenddessen weiter,
#                          für Tests gut genug, für den echten Nullpunkt besser ohne)
#         --stehen-lassen  Dienste nach dem Sichern nicht wieder starten
#   werkzeuge/sw-nullpunkt.sh zurueck <name|neuester> [--ohne-welt] [--ohne-volumes] [--ja]
#       Dienste anhalten, jede gesicherte Datenbank löschen und neu einspielen, Volumes und Karten ersetzen,
#       Stack starten. Alles, was seit dem Nullpunkt im Spiel und auf der Website passiert ist, ist danach weg.
#         --ohne-welt      acore_world nicht anfassen (Stammdaten, ändern sich im Betrieb kaum – spart Minuten)
#         --ohne-volumes   WordPress-Dateien, Begleiter-Schlüssel und Karten behalten, nur Datenbanken
#         --ja             keine Rückfrage
#   werkzeuge/sw-nullpunkt.sh liste                 vorhandene Nullpunkte
#   werkzeuge/sw-nullpunkt.sh loeschen <name> [--ja] einen Nullpunkt entfernen
#
# Ablage: SW_NULLPUNKT_DIR oder <ordner neben dem repo>/nullpunkt (auf der VM: /srv/sw/nullpunkt).
# Nicht enthalten: Images (bleiben, mit ihnen alle Code-Fixes), ./daten/welt (Karten-/Client-Daten),
# sw_logs (Logs bleiben), das Repo selbst (Git!). Vor einem Proxmox-Snapshot das Repo committen.
set -euo pipefail
cd "$(dirname "$0")/.."
die() { echo "[x] $*" >&2; exit 1; }
# Fortschritt für die Tabula-rasa-Seite: jede log-Zeile auch nach $SW_FORTSCHRITT (setzt werkzeuge/sw-tabularasa.sh)
fortschritt() { [ -n "${SW_FORTSCHRITT:-}" ] || return 0; printf '%s\t%s\n' "$(date +%H:%M:%S)" "$*" >> "$SW_FORTSCHRITT" 2>/dev/null || true; }
log() { echo "==> $*"; fortschritt "$*"; }
envval() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1; }

ablage="${SW_NULLPUNKT_DIR:-$(cd .. && pwd)/nullpunkt}"
pass="$(envval SW_DB_PASS)"; pass="${pass:-ascent}"
# Datenbanken in Import-Reihenfolge; optionale fehlen ggf. (ältere Stände)
dbs_pflicht="acore_auth acore_characters acore_playerbots acore_world"
dbs_optional="acore_dashboard acore_cms sw_spieler"   # sw_spieler: Spieler hinter den Bots (SW-87), kommen beim Zurücksetzen mit
volumes="cms pbc"                 # <projekt>_cms, <projekt>_pbc
karten="daten/charaktere"           # Bind-Mount: Begleiter-Karten (mod-pbc)
# Dienste, die in die Datenbanken schreiben – stehen während Sichern/Zurück. db, web, zam laufen weiter.
dienste="world auth cms dashboard register map"
# Wartungsseite (Caddy zeigt dienste/web/wartung bei 502): was gerade geschieht. Hat sw-erweiterung.sh schon „erweiterung“
# hineingeschrieben, bleibt das stehen – wir räumen nur weg, was wir selbst angelegt haben.
wartung_datei="dienste/web/wartung/stand.json"
wartung_eigen=0
wartung_modus="dienste/web/wartung/modus.json"
wartung_modus_eigen=0
wartung_an() {  # <art>  – „bis“ = voraussichtliches Ende (Sicherung ~5 min, Rücksprung ~12 min)
  # eine Meldung des Weltwächters ("quelle":"welt", z. B. Absturz) überschreiben – die Sicherung erklärt jetzt, was geschieht
  [ -d "$(dirname "$wartung_datei")" ] && { [ ! -f "$wartung_datei" ] || grep -q '"quelle":"welt"' "$wartung_datei"; } || return 0
  local jetzt dauer; jetzt=$(date +%s); dauer=300; [ "$1" = ruecksprung ] && dauer=720
  printf '{"art":"%s","ziel":"","seit":%s,"bis":%s}\n' "$1" "$jetzt" "$((jetzt + dauer))" > "$wartung_datei.tmp" 2>/dev/null \
    && mv "$wartung_datei.tmp" "$wartung_datei" && wartung_eigen=1 || true
  # Rücksprung (SW-321): auch die Sperre modus.json – sonst ist die Website offen, sobald das CMS wieder läuft, obwohl web noch
  # das alte Zeitalter hat, die Welt startet und die WordPress-Adresse noch nicht umgeschrieben ist. Eine Sperre von Hand bleibt.
  if [ "$1" = ruecksprung ] && [ ! -f "$wartung_modus" ]; then
    printf '{"seit":%s,"bis":%s}\n' "$jetzt" "$((jetzt + dauer))" > "$wartung_modus.tmp" 2>/dev/null \
      && mv "$wartung_modus.tmp" "$wartung_modus" && wartung_modus_eigen=1 || true
  fi
}
# Zeitalter für die Wartungsseite (Farben, Bilder): steht auch dann bereit, wenn WordPress nicht antwortet
wartung_phase() {
  local d; d="$(dirname "$wartung_datei")"; [ -d "$d" ] || return 0
  local ph; ph="$(grep -E '^SW_PHASE=' .env 2>/dev/null | tail -1 | cut -d= -f2)"
  [ -n "$ph" ] && printf '{"phase":"%s"}\n' "$ph" > "$d/phase.json.tmp" 2>/dev/null && mv "$d/phase.json.tmp" "$d/phase.json" || true
}
wartung_aus() { [ "$wartung_eigen" = 1 ] && rm -f "$wartung_datei"; wartung_eigen=0
  [ "$wartung_modus_eigen" = 1 ] && rm -f "$wartung_modus"; wartung_modus_eigen=0; wartung_phase; return 0; }
# Container und Volumes über compose finden statt über feste Namen (Live: sw-db, sw_cms …; Staging: stg-db, sw-staging_cms …)
projekt="$(docker compose config 2>/dev/null | sed -n 's/^name: //p' | head -1)"; projekt="${projekt:-sw}"
ctr() { docker compose ps -a -q "$1" 2>/dev/null | head -1; }
db_ctr() { local c; c="$(ctr db)"; echo "${c:-sw-db}"; }
dump_opts="--single-transaction --routines --triggers --events --hex-blob --set-gtid-purged=OFF --databases"

mysqlc() { docker exec -i -e MYSQL_PWD="$pass" "$(db_ctr)" mysql -uroot "$@"; }
dumpc()  { docker exec -i -e MYSQL_PWD="$pass" "$(db_ctr)" mysqldump -uroot "$@"; }
db_up()  { [ "$(docker inspect -f '{{.State.Health.Status}}' "$(db_ctr)" 2>/dev/null)" = healthy ]; }
# nach Dienstname (compose), nicht Containername – der Weltcontainer heißt seit 15.11.2026 silberwald-world
laeuft() { docker compose ps --status running --services 2>/dev/null | grep -qx "$1"; }
tarbild() { local b; b="$(docker inspect -f '{{.Config.Image}}' "$(ctr cms)" 2>/dev/null)"; echo "${b:-sw-cms:latest}"; }   # Image des cms-Dienstes
tarwerk() { docker image inspect "$(tarbild)" >/dev/null 2>&1 || die "Image $(tarbild) fehlt (dient als tar-Werkzeug)."; }

db_sicherstellen() {
  db_up && return
  log "sw-db starten"
  docker compose up -d db
  until db_up; do sleep 2; done
}

anhalten() {  # hält die schreibenden Dienste an und merkt sich, welche liefen
  gestoppt=""
  for d in $dienste; do laeuft "$d" && gestoppt="$gestoppt $d"; done
  [ -n "$gestoppt" ] || return 0
  wartung_an "${wartung_art:-sicherung}"
  log "Dienste anhalten:$gestoppt (world braucht bis zu 3 Minuten)"
  # shellcheck disable=SC2086
  docker compose stop $gestoppt
}

weiter() {  # startet, was vorher lief (zurueck startet ohnehin alles)
  wartung_aus
  [ -n "${gestoppt:-}" ] || return 0
  log "Dienste wieder starten:$gestoppt"
  # shellcheck disable=SC2086
  docker compose up -d $gestoppt
}

groesse() { du -sh "$1" 2>/dev/null | cut -f1; }

# ------------------------------------------------------------------ sichern
sichern() {
  local name="" laufend=0 stehen=0 a
  for a in "$@"; do
    case "$a" in
      --laufend) laufend=1 ;;
      --stehen-lassen) stehen=1 ;;
      --*) die "Unbekannte Option: $a" ;;
      *) [ -z "$name" ] || die "Nur ein Name erlaubt."; name="$a" ;;
    esac
  done
  name="${name:-$(date +%Y%m%d-%H%M)}"
  [[ "$name" =~ ^[A-Za-z0-9._-]+$ ]] || die "Name nur aus Buchstaben, Ziffern, Punkt, Strich: $name"
  local ziel="$ablage/$name"
  [ ! -e "$ziel" ] || die "Gibt es schon: $ziel (anderen Namen wählen oder erst loeschen)"
  [ -f .env ] || die "Keine .env im Repo."
  tarwerk
  db_sicherstellen

  local have dbs="" d
  have="$(mysqlc -N -e 'SHOW DATABASES' | tr '\n' ' ')"
  for d in $dbs_pflicht; do [[ " $have " == *" $d "* ]] || die "Datenbank $d fehlt."; dbs="$dbs $d"; done
  for d in $dbs_optional; do [[ " $have " == *" $d "* ]] && dbs="$dbs $d"; done

  mkdir -p "$ziel/db" "$ziel/volumes"
  fertig=0; gestoppt=""
  sichern_ende() {
    [ "$fertig" = 1 ] && return
    echo "[x] abgebrochen – unvollständigen Nullpunkt $ziel entfernen" >&2
    rm -rf "$ziel"; weiter
  }
  trap sichern_ende EXIT

  if [ "$laufend" = 1 ]; then
    log "Sichern im laufenden Betrieb (--laufend): Spielstand kann zwischen den Datenbanken minimal abweichen"
    gestoppt=""
  else
    anhalten
  fi

  for d in $dbs; do
    log "Dump $d"
    # shellcheck disable=SC2086
    dumpc $dump_opts "$d" | gzip > "$ziel/db/$d.sql.gz"
    gzip -t "$ziel/db/$d.sql.gz"
    # grep -c liest bis zum Ende (kein SIGPIPE für gunzip unter pipefail)
    [ "$(gunzip -c "$ziel/db/$d.sql.gz" | grep -c '^CREATE DATABASE' || true)" -ge 1 ] \
      || die "Dump $d enthält kein CREATE DATABASE – kaputt."
    echo "    $(groesse "$ziel/db/$d.sql.gz")"
  done

  local v
  for v in $volumes; do
    docker volume inspect "${projekt}_$v" >/dev/null 2>&1 || { echo "[!] Volume ${projekt}_$v fehlt – übersprungen" >&2; continue; }
    log "Volume ${projekt}_$v packen"
    docker run --rm --entrypoint tar -v "${projekt}_$v:/v:ro" "$(tarbild)" --numeric-owner -czf - -C /v . > "$ziel/volumes/$v.tar.gz"
    gzip -t "$ziel/volumes/$v.tar.gz"
    echo "    $(groesse "$ziel/volumes/$v.tar.gz")"
  done
  if [ -d "$karten" ]; then
    log "Begleiter-Karten packen ($(ls "$karten" | wc -l | tr -d ' ') Dateien)"
    tar -czf "$ziel/volumes/karten.tar.gz" -C "$karten" .
  fi

  cp .env "$ziel/env"; chmod 600 "$ziel/env"
  {
    echo "name=$name"
    echo "erstellt=$(date -Iseconds)"
    echo "laufend=$laufend"
    echo "datenbanken=${dbs# }"
    echo "git=$(git rev-parse --short HEAD 2>/dev/null || echo unbekannt)$(git diff --quiet 2>/dev/null || echo '+lokal')"
    # Images der laufenden Container (nach einem Bau ohne Deploy zeigt sw-server:latest sonst das falsche)
    echo "images=$(docker ps --filter name=sw- --format '{{.Names}}' | sort | while read -r c; do printf '%s:%s ' "$c" "$(docker inspect -f '{{.Image}}' "$c" | cut -d: -f2 | cut -c1-12)"; done)"
    echo "siteurl=$(mysqlc -N -e "SELECT option_value FROM acore_cms.wp_options WHERE option_name='siteurl'" 2>/dev/null || true)"
    echo "accounts=$(mysqlc -N -e 'SELECT COUNT(*) FROM acore_auth.account')"
    echo "chars=$(mysqlc -N -e 'SELECT COUNT(*) FROM acore_characters.characters')"
  } > "$ziel/MANIFEST"
  fertig=1; trap - EXIT

  [ "$stehen" = 1 ] || weiter
  echo
  log "Nullpunkt „$name“ gesichert: $ziel ($(groesse "$ziel"))"
  sed 's/^/    /' "$ziel/MANIFEST"
  [ "$stehen" = 0 ] || echo "    Dienste stehen (--stehen-lassen). Start: docker compose up -d"
}

# ------------------------------------------------------------------ zurueck
zurueck() {
  local name="" ohne_welt=0 ohne_vol=0 ja=0 a
  for a in "$@"; do
    case "$a" in
      --ohne-welt) ohne_welt=1 ;;
      --ohne-volumes) ohne_vol=1 ;;
      --ja) ja=1 ;;
      --*) die "Unbekannte Option: $a" ;;
      *) [ -z "$name" ] || die "Nur ein Name erlaubt."; name="$a" ;;
    esac
  done
  [ -n "$name" ] || die "Welcher Nullpunkt? (werkzeuge/sw-nullpunkt.sh liste)"
  if [ "$name" = neuester ]; then
    name="$(ls -1t "$ablage" 2>/dev/null | head -1 || true)"
    [ -n "$name" ] || die "Keine Nullpunkte in $ablage."
  fi
  local quelle="$ablage/$name"
  [ -f "$quelle/MANIFEST" ] || die "Kein Nullpunkt: $quelle"
  tarwerk

  local dbs d n
  dbs="$(sed -n 's/^datenbanken=//p' "$quelle/MANIFEST")"
  for d in $dbs; do [ -f "$quelle/db/$d.sql.gz" ] || die "Dump fehlt: $quelle/db/$d.sql.gz"; done
  [ "$ohne_welt" = 0 ] || dbs="${dbs//acore_world/}"

  echo "Nullpunkt „$name“ zurückspielen:"
  sed 's/^/    /' "$quelle/MANIFEST"
  echo "    Datenbanken neu: $dbs"
  [ "$ohne_vol" = 1 ] && echo "    Volumes/Karten: bleiben (--ohne-volumes)" || echo "    Volumes/Karten: werden ersetzt"
  echo "    ALLES seit diesem Stand (Spielstände, Accounts, Website-Inhalte) geht verloren."
  if [ "$ja" = 0 ]; then
    [ -t 0 ] || die "Keine Konsole für die Rückfrage – mit --ja bestätigen."
    read -r -p "Zum Bestätigen den Namen eingeben: " antwort
    [ "$antwort" = "$name" ] || die "Abgebrochen."
  fi

  db_sicherstellen
  wartung_art=ruecksprung
  anhalten
  gestoppt=""   # zurueck startet am Ende den ganzen Stack
  fertig=0
  zurueck_ende() {
    [ "$fertig" = 1 ] && return
    echo "[x] Zurücksetzen unvollständig – Dienste stehen. Fehler beheben und erneut: werkzeuge/sw-nullpunkt.sh zurueck $name --ja" >&2
  }
  trap zurueck_ende EXIT

  for d in $dbs; do
    log "Datenbank $d löschen und einspielen ($(groesse "$quelle/db/$d.sql.gz"))"
    mysqlc -e "DROP DATABASE IF EXISTS \`$d\`"
    gunzip -c "$quelle/db/$d.sql.gz" | mysqlc
    n="$(mysqlc -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$d'")"
    [ "${n//[^0-9]/}" -gt 0 ] || die "$d ist nach dem Import leer."
  done

  if [ "$ohne_vol" = 0 ]; then
    local v
    for v in $volumes; do
      [ -f "$quelle/volumes/$v.tar.gz" ] || { echo "[!] $v.tar.gz fehlt – Volume ${projekt}_$v bleibt" >&2; continue; }
      log "Volume ${projekt}_$v ersetzen"
      docker run --rm --entrypoint sh -v "${projekt}_$v:/v" "$(tarbild)" -c 'find /v -mindepth 1 -delete'
      docker run --rm -i --entrypoint tar -v "${projekt}_$v:/v" "$(tarbild)" --numeric-owner -xzf - -C /v < "$quelle/volumes/$v.tar.gz"
    done
    if [ -f "$quelle/volumes/karten.tar.gz" ]; then
      log "Begleiter-Karten ersetzen"
      mkdir -p "$karten"
      find "$karten" -mindepth 1 -delete
      tar -xzf "$quelle/volumes/karten.tar.gz" -C "$karten"
    fi
  fi

  mkdir -p backups
  log "Stack starten"
  # web zuletzt: Caddy liefert updates/phase.txt aus SW_PHASE; wechselt das Zeitalter, starten die Clients neu (Beschleuniger) –
  # das darf erst passieren, wenn der Realm steht, sonst hängen sie an der Realmauswahl (Staging 18.11. 03:24). Bis zu 15 min warten.
  # shellcheck disable=SC2046
  docker compose up -d $(docker compose config --services | grep -vx web)
  local w
  for w in $(seq 1 90); do
    sh werkzeuge/soap.sh "server info" 2>/dev/null | grep -c 'AzerothCore\|online' >/dev/null && break
    sleep 10
  done
  docker compose up -d web
  # cms lief schon vor dem neuen web und hat die alte Phase (bracket.txt) für 1 Std. gemerkt – vergessen lassen
  docker compose exec -T cms wp transient delete sw_wg_phase --allow-root >/dev/null 2>&1 || true

  # WordPress-Adresse: stammt der Nullpunkt von einer anderen Adresse, umschreiben (wie vm-import.sh)
  local addr new old
  addr="$(envval SW_REALM_ADDRESS)"
  new="$(envval CMS_URL)"; new="${new:-http://$addr}"
  old="$(sed -n 's/^siteurl=//p' "$quelle/MANIFEST")"
  if [ -n "$old" ] && [ "$old" != "$new" ]; then
    log "Warte auf WordPress …"
    for _ in $(seq 1 100); do docker compose exec -T cms wp --allow-root core is-installed >/dev/null 2>&1 && break; sleep 3; done
    log "WordPress-Adresse: $old → $new"
    docker compose exec -T cms wp --allow-root search-replace "$old" "$new" --all-tables --skip-columns=guid --report-changed-only || true
    docker compose exec -T cms wp --allow-root cache flush >/dev/null 2>&1 || true
  fi
  # Wartung erst jetzt aufheben (SW-321): Welt steht, web hat das Zeitalter, Adressen stimmen
  wartung_aus

  fertig=1; trap - EXIT
  echo
  local welt; welt="$(docker inspect -f '{{.Name}}' "$(ctr world)" 2>/dev/null)"; welt="${welt#/}"; welt="${welt:-silberwald-world}"
  log "Zurück auf „$name“. $welt braucht einige Minuten (DB-Updater, Bot-Anmeldung): docker logs -f $welt"
}

# ------------------------------------------------------------------ liste / loeschen
liste() {
  [ -d "$ablage" ] && [ -n "$(ls -A "$ablage" 2>/dev/null)" ] || { echo "Keine Nullpunkte in $ablage."; return; }
  local n
  for n in $(ls -1t "$ablage"); do
    [ -f "$ablage/$n/MANIFEST" ] || continue
    printf '%-24s %6s  %s  Accounts %s, Chars %s, Git %s%s\n' "$n" "$(groesse "$ablage/$n")" \
      "$(sed -n 's/^erstellt=//p' "$ablage/$n/MANIFEST" | cut -c1-16)" \
      "$(sed -n 's/^accounts=//p' "$ablage/$n/MANIFEST")" "$(sed -n 's/^chars=//p' "$ablage/$n/MANIFEST")" \
      "$(sed -n 's/^git=//p' "$ablage/$n/MANIFEST")" \
      "$([ "$(sed -n 's/^laufend=//p' "$ablage/$n/MANIFEST")" = 1 ] && echo ' (im Betrieb gesichert)')"
  done
}

loeschen() {
  local name="${1:?Name}" a
  [ -f "$ablage/$name/MANIFEST" ] || die "Kein Nullpunkt: $ablage/$name"
  if [ "${2:-}" != "--ja" ]; then
    [ -t 0 ] || die "Keine Konsole für die Rückfrage – mit --ja bestätigen."
    read -r -p "Nullpunkt „$name“ ($(groesse "$ablage/$name")) löschen? [j/N] " a
    [ "$a" = j ] || die "Abgebrochen."
  fi
  rm -rf "${ablage:?}/$name"
  log "gelöscht."
}

case "${1:-}" in
  sichern)  shift; sichern "$@" ;;
  zurueck)  shift; zurueck "$@" ;;
  liste)    liste ;;
  loeschen) shift; loeschen "$@" ;;
  *) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
