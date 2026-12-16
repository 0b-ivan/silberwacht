#!/bin/bash
# Alle Clients neu starten (20.11.2026) – eingeloggt oder nicht (Login-Bildschirm, Charakterauswahl), Windows/Linux/Mac.
# Der Beschleuniger (dinput8.dll) jedes Clients sieht alle 30 s (phase_poll) beim Realm-Host nach
# <Stream>/updates/neustart.txt. Ändert sich der Inhalt, holt er erst die Updates, schließt dann das Spielfenster
# (WM_CLOSE, Einstellungen und Addon-Daten werden geschrieben) und der Launcher startet ihn neu.
#   werkzeuge/sw-client-neustart.sh ["Grund"]     Kennung neu setzen → alle Clients starten binnen ~30 s neu
#   werkzeuge/sw-client-neustart.sh --zeigen      aktuelle Kennung
# Voraussetzung im Client: dinput8.dll ab 20.11.2026 (Neustart auf Zuruf) und ein Launcher mit Neustart-Wächter.
set -euo pipefail
cd "$(dirname "$0")/.."
st="$(sed -n 's/^SW_STREAM_DIR=//p' .env 2>/dev/null | tail -1)"; st="${st:-./daten/stream}"
f="$st/updates/neustart.txt"
if [ "${1:-}" = "--zeigen" ]; then cat "$f" 2>/dev/null || echo "(keine Kennung)"; exit 0; fi
grund="${1:-Neustart}"
mkdir -p "$st/updates"
printf '%s %s\n' "$(date +%Y%m%d-%H%M%S)" "$(printf '%s' "$grund" | tr -cd '[:alnum:] ._-' | cut -c1-60)" > "$f.neu"
mv "$f.neu" "$f"
echo "Neustart-Kennung gesetzt: $(cat "$f") – alle Clients starten binnen ~30 s neu."
