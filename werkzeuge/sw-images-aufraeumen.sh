#!/usr/bin/env bash
# Silberwacht: Lebenszyklus der Docker-Images – alte Rückweg-Images und Bau-Cache aufräumen (systemd sw-images.timer, täglich).
#
# Vor jedem Welt-/CMS-Bau wird das laufende Image als Rückweg getaggt (sw-server:vor-<thema>-<datum>). Ohne Aufräumen füllen
# diese Images die Platte (je ~2,7 GB eigene Schichten); ein Bau bricht ab ~95 % mit „No space left“ ab (21. und 24.11.2026).
#
# Regeln (je Image-Name sw-server, sw-cms, sw-dashboard, …):
#   - Rückweg-Image ist jedes sw-Image mit einem Tag außer :latest – „vor-*“ (vor dem Bau) ebenso wie Release-Tags „swNNN-datum“,
#     „release-*“ oder „*-probe“ (SW-663: Release-Tags ohne „vor-“ blieben bis dahin für immer liegen, 13 × 2,5 GB).
#     Es bleiben die neuesten SW_IMAGES_BEHALTEN (Standard 3). Gezählt wird nach Image, nicht nach Tag.
#   - Nie gelöscht wird ein Image, das :latest ist, das ein Container benutzt (auch ein gestoppter) oder das jünger ist als
#     SW_IMAGES_MIN_STUNDEN (Standard 24) – der Rückweg des letzten Releases bleibt also mindestens einen Tag.
#     Notfall: Ist die Platte ab SW_IMAGES_NOT_PROZENT (Standard 85) voll, gilt die Mindestzeit nicht (nur noch die neuesten,
#     :latest und benutzte bleiben).
#   - Danach: Images ohne Namen (docker image prune) und der Bau-Cache bis auf SW_IMAGES_CACHE (Standard 15g) – zuletzt
#     benutzte Schichten (Compiler-Cache, Quellen) bleiben, Älteres fällt weg (SW-663: ohne --all blieben 30 GB liegen).
#   - Warnt, wenn die Platte danach noch über SW_IMAGES_WARN_PROZENT (Standard 85) voll ist, und legt ab 90 % (einmal je Tag)
#     ein Ticket aufs Arbeitsbrett.
#   - Läuft stündlich (sw-images.timer) – es gibt Tage mit 9 Bauten.
#
# Ablagen (SW-663, Wunsch User 10.12.: „Backups und Nullpunkt auch regelmäßig abräumen“), älter als SW_ABLAGE_TAGE (Standard 14):
#   - /srv/sw/backups/* und <repo>/backups/* (Kopien vor Handänderungen, DB-Auszüge)
#   - von Hand angelegte Nullpunkte /srv/sw/nullpunkt/vor-* (über sw-nullpunkt.sh loeschen) und env-vor-* (.env-Kopien)
#   Nie: daten/nullpunkt/nacht-* (eigene Rotation in sw-nachtneustart.sh, Einstellung sicherung_behalten), stunde-null-*, auftraege.
#
#   werkzeuge/sw-images-aufraeumen.sh                 Probelauf: zeigt, was weg würde, löscht nichts
#   werkzeuge/sw-images-aufraeumen.sh --ja            ausführen (das macht der Timer)
#   werkzeuge/sw-images-aufraeumen.sh --einrichten    systemd-Timer installieren und einschalten (sudo)
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
BEHALTEN="${SW_IMAGES_BEHALTEN:-3}"
MIN_STUNDEN="${SW_IMAGES_MIN_STUNDEN:-24}"
ABLAGE_TAGE="${SW_ABLAGE_TAGE:-14}"
NP="${SW_NULLPUNKT_DIR:-/srv/sw/nullpunkt}"
WARN="${SW_IMAGES_WARN_PROZENT:-85}"
NOT="${SW_IMAGES_NOT_PROZENT:-85}"
CACHE="${SW_IMAGES_CACHE:-15g}"
JA=0

log() { echo "$(date '+%F %T') $*"; }

case "${1:-}" in
  --ja) JA=1 ;;
  --einrichten)
    sudo cp "$REPO/docker/systemd/sw-images.service" "$REPO/docker/systemd/sw-images.timer" /etc/systemd/system/
    sudo systemctl daemon-reload
    sudo systemctl enable --now sw-images.timer
    systemctl list-timers --all | grep sw-images || true
    exit 0 ;;
  "") ;;
  *) echo "Aufruf: $0 [--ja | --einrichten]" >&2; exit 2 ;;
esac

platte() { df -P / | awk 'NR == 2 { gsub("%", "", $5); print $5 }'; }

# Images, die ein Container benutzt (volle IDs)
declare -A benutzt=()
while read -r id; do [ -n "$id" ] && benutzt["$id"]=1; done < <(docker ps -aq | xargs -r docker inspect --format '{{.Image}}' 2>/dev/null)

jetzt=$(date +%s)
notfall=0
[ "$(platte)" -ge "$NOT" ] && notfall=1 && log "Notfall: Platte $(platte) % – Mindestalter $MIN_STUNDEN Std gilt nicht"
weg_tags=()
declare -A gesehen=()
while read -r repo; do
  # Alle Images dieses Namens: volle ID, Erstellzeit, Tags – neueste zuerst
  ids=$(docker image ls --no-trunc --format '{{.ID}}' "$repo" | sort -u)
  zeilen=()
  for id in $ids; do
    erstellt=$(docker image inspect --format '{{.Created}}' "$id")
    zeilen+=("$erstellt $id")
  done
  n=0
  while read -r erstellt id; do
    [ -n "$id" ] || continue
    tags=$(docker image inspect --format '{{range .RepoTags}}{{.}} {{end}}' "$id")
    vortags=""
    for t in $tags; do [[ "$t" == "$repo:"* && "$t" != "$repo:latest" ]] && vortags="$vortags $t"; done
    [ -n "$vortags" ] || continue          # kein Rückweg-Image (nur :latest)
    n=$((n + 1))
    alter=$(( (jetzt - $(date -d "$erstellt" +%s)) / 3600 ))
    grund=""
    if [ "$n" -le "$BEHALTEN" ]; then grund="eines der $BEHALTEN neuesten"
    elif [[ " $tags " == *" $repo:latest "* ]]; then grund="ist :latest"
    elif [ -n "${benutzt[$id]:-}" ]; then grund="von einem Container benutzt"
    elif [ "$alter" -lt "$MIN_STUNDEN" ] && [ "$notfall" -eq 0 ]; then grund="jünger als $MIN_STUNDEN Std"
    fi
    if [ -n "$grund" ]; then
      log "bleibt:$vortags (${alter} Std, $grund)"
    else
      log "weg:$vortags (${alter} Std)"
      for t in $vortags; do weg_tags+=("$t"); done
    fi
  done < <(printf '%s\n' "${zeilen[@]}" | sort -r)
done < <(docker image ls --format '{{.Repository}}' | grep -E '^sw-' | sort -u)

# Ablagen: was ist älter als ABLAGE_TAGE?
weg_ablage=()
for d in /srv/sw/backups "$REPO/backups"; do
  [ -d "$d" ] || continue
  while IFS= read -r f; do weg_ablage+=("$f"); done < <(find "$d" -mindepth 1 -maxdepth 1 -mtime +"$ABLAGE_TAGE" | sort)
done
weg_np=()
if [ -d "$NP" ]; then
  while IFS= read -r f; do weg_np+=("$f"); done < <(find "$NP" -mindepth 1 -maxdepth 1 \( -name 'vor-*' -o -name 'env-vor-*' \) -mtime +"$ABLAGE_TAGE" | sort)
fi
for f in "${weg_ablage[@]}" "${weg_np[@]}"; do log "Ablage weg: $f ($(du -sh "$f" 2>/dev/null | cut -f1), älter als $ABLAGE_TAGE Tage)"; done

vorher=$(platte)
if [ "$JA" -ne 1 ]; then
  log "Probelauf: ${#weg_tags[@]} Rückweg-Tags würden entfernt, dazu Images ohne Namen und der normale Bau-Cache. Platte jetzt ${vorher} %. Ausführen mit --ja."
  docker system df
  exit 0
fi

for t in "${weg_tags[@]}"; do docker rmi "$t" >/dev/null 2>&1 && log "entfernt: $t" || log "ließ sich nicht entfernen: $t"; done
# Ablagen löschen – nur unter den festen Ordnern; Dateien von root (DB-Auszüge) per sudo
for f in "${weg_ablage[@]}" "${weg_np[@]}"; do
  case "$f" in /srv/sw/backups/?*|"$REPO"/backups/?*|"$NP"/vor-?*|"$NP"/env-vor-?*) ;; *) log "Pfad nicht erlaubt: $f"; continue ;; esac
  if [ -d "$f" ] && [[ "$f" == "$NP"/vor-* ]]; then
    "$REPO/docker/sw-nullpunkt.sh" loeschen "$(basename "$f")" --ja >/dev/null 2>&1 && { log "entfernt: $f"; continue; }
  fi
  rm -rf -- "$f" 2>/dev/null || sudo -n rm -rf -- "$f" 2>/dev/null || true
  [ -e "$f" ] && log "ließ sich nicht entfernen: $f" || log "entfernt: $f"
done
docker image prune -f >/dev/null 2>&1 || true
docker builder prune -f --keep-storage "$CACHE" >/dev/null 2>&1 || true
nachher=$(platte)
log "Fertig: Platte ${vorher} % → ${nachher} %."
if [ "$nachher" -ge "$WARN" ]; then
  log "WARNUNG: Platte noch ${nachher} % voll (Grenze ${WARN} %) – ein Welt-Bau braucht rund 8 GB. SW_IMAGES_BEHALTEN senken oder Volumes prüfen."
fi
# Ab 90 %: einmal je Tag ein Ticket aufs Arbeitsbrett (Schlüssel liest aufgaben.py selbst)
merk=/srv/sw/.images-alarm
if [ "$nachher" -ge 90 ] && [ "$(cat "$merk" 2>/dev/null)" != "$(date +%F)" ]; then
  SW_AG_URL="${SW_AG_URL:-http://172.22.2.50/wp-json/sw-ag/v1/}" python3 "$REPO/tools/aufgaben.py" neu \
    "Platte auf wow-01 ${nachher} % voll – Aufräumer reicht nicht" --art fehler --bereich server --prio 4 \
    --text "sw-images-aufraeumen.sh: Platte nach dem Aufräumen ${nachher} %. docker system df: $(docker system df | tr '\n' ' ')" \
    >/dev/null 2>&1 && echo "$(date +%F)" > "$merk" && log "Ticket aufs Arbeitsbrett gelegt"
fi
