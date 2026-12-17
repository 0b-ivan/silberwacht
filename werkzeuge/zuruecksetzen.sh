#!/usr/bin/env bash
# Setzt die Installation auf NULL: Stack und Volumes weg, aller erzeugte Stand in daten/ beiseite.
#   werkzeuge/zuruecksetzen.sh                    auf null (fragt nach), startet NICHT
#   werkzeuge/zuruecksetzen.sh --ja               ohne Rückfrage
#   werkzeuge/zuruecksetzen.sh --nur-einrichtung  leichter: nur nullpunkt + einstellungen (Assistent wieder öffnen)
# `docker compose down -v` löscht nur Volumes; was in daten/ liegt, bleibt sonst stehen
# (z. B. einrichtung.fertig: dann öffnet `init` die Einrichtung nie wieder).
# Startet NICHTS: nur zurücksetzen.
# Verschoben (nicht gelöscht) nach daten/_vorher-<Zeit>/: alles, was der Stack selbst erzeugt.
# Bleibt liegen (Quelldaten, nicht neu erzeugbar): welt, karten-kacheln, wowhead, wdb-lore, wdb-wiki, zam-lokal.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."   # Compose nur aus dem Projektordner starten (Projektname)
[ -f compose.yaml ] || { echo "Fehler: compose.yaml nicht gefunden (Projektordner?)" >&2; exit 1; }

ERZEUGT="nullpunkt einstellungen charaktere protokolle schankraum sicherungen stream bildarchiv torwache wartung wissen wissen-artikel"
NUR_EINRICHTUNG="nullpunkt einstellungen"

ja=0; ordner="$ERZEUGT"; modus="auf NULL"
for a in "$@"; do
  case "$a" in
    --ja) ja=1 ;;
    --nur-einrichtung) ordner="$NUR_EINRICHTUNG"; modus="nur Einrichtung" ;;
    *) echo "Unbekannte Option: $a (erlaubt: --ja, --nur-einrichtung)" >&2; exit 2 ;;
  esac
done

if [ "$ja" -ne 1 ]; then
  echo "Zurücksetzen ($modus):"
  echo " - ALLE Volumes des Stacks werden unwiderruflich gelöscht (Datenbank, Geheimnisse, CMS, Logs …)"
  echo " - nach daten/_vorher-<Zeit>/ verschoben: $ordner"
  read -r -p "Wirklich zurücksetzen? [ja/N] " antwort
  [ "$antwort" = "ja" ] || { echo "Abgebrochen."; exit 1; }
fi

echo "[1/3] Stack stoppen, Volumes löschen"
docker compose down -v --remove-orphans

echo "[2/3] Stand in daten/ beiseite legen"
ziel="daten/_vorher-$(date +%Y%m%d-%H%M%S)"
mkdir -p "$ziel"
for o in $ordner; do
  if [ -e "daten/$o" ]; then mv "daten/$o" "$ziel/$o"; fi
  mkdir -p "daten/$o"   # leer neu anlegen (nicht einzelne Dateien löschen: Docker Desktop hält sonst veraltete Einträge)
  if [ -e "$ziel/$o/.gitkeep" ]; then mv "$ziel/$o/.gitkeep" "daten/$o/.gitkeep"; fi   # Platzhalter aus Git bleibt (sonst fehlt der Ordner im Repo)
done
echo "      alt liegt in $ziel (bei Bedarf von Hand löschen)"

echo "[3/3] Fertig. Zustand: $modus."
echo "Starten mit: docker compose up -d   (Schlüssel: docker compose run --rm --no-deps init schluessel)"
