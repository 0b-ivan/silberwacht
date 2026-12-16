#!/usr/bin/env bash
# STAGING (Mac, Docker Desktop): Startskript des Dienstes „auftraege“ (compose.staging.yaml). Ersetzt die
# systemd-Einheiten von wow-01, die es auf dem Mac nicht gibt – auf Live bleibt alles bei docker/systemd/:
#   sw-tabularasa.path      → Schleife alle 3 s:            werkzeuge/sw-tabularasa.sh
#   sw-nachtneustart.timer  → jede Minute (hh:mm:00):        werkzeuge/sw-nachtneustart.sh
#                              (Herzschlag host_lebenszeichen, Wartungsaufträge, Nachtsicherung, Nachtneustart)
#   sw-spuk.timer           → alle 5 Minuten (hh:m0/m5:30):  e2e/tools/spuk-nacht.sh
#   sw-weltwaechter.service → Dauerschleife:                 werkzeuge/sw-weltwaechter.sh (Wartungsmodus bei Weltausfall)
# Für die beiden Timer-Skripte (nicht für Tabula rasa) wird die Umgebung von wow-01 nachgestellt:
#   - docker-Shim: die festen Live-Namen sw-db/sw-dashboard/sw-cms/sw-web werden zu stg-*
#   - 127.0.0.1-Weiterleitungen (socat) auf die Compose-Dienste – wie die auf dem Host veröffentlichten Ports,
#     denn e2e/env.sh (DB, Web) und die Realmliste (Welt) zeigen auf 127.0.0.1
# Protokolle und Zustand: $SW_NEUSTART_DIR (nachtneustart.log, nachtspuk.log, letzte-nacht).
set -uo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
cd "$REPO"
git config --global --add safe.directory '*'
LOGS="${SW_NEUSTART_DIR:?SW_NEUSTART_DIR fehlt}"
mkdir -p "$LOGS"

envwert() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1 | sed -e 's/[[:space:]]*#.*$//' -e "s/^[\"']//" -e "s/[\"']$//"; }

# ---- docker-Shim (nur im PATH der Timer-Schleifen)
SHIM=/run/stg-bin
mkdir -p "$SHIM"
cat > "$SHIM/docker" <<'EOF'
#!/bin/sh
# Staging: Live-Containernamen auf stg-* umbiegen (nur Argumente, die genau so heißen)
for a; do
  shift
  case "$a" in sw-db|sw-dashboard|sw-cms|sw-web) a="stg-${a#sw-}" ;; esac
  set -- "$@" "$a"
done
exec /usr/local/bin/docker "$@"
EOF
chmod 755 "$SHIM/docker"

# ---- 127.0.0.1 wie auf dem Host
weiter() { # <lokaler Port> <dienst:port>
  ( while :; do socat TCP-LISTEN:"$1",bind=127.0.0.1,reuseaddr,fork TCP:"$2" 2>/dev/null; sleep 5; done ) &
}
DBPORT="$(envwert SW_DB_PORT_HOST)"
weiter "${DBPORT:-3307}" db:3306
weiter 3724 auth:3724
weiter 8085 world:8085          # Realmliste: 127.0.0.1:8085 (innen immer 8085)
for p in 80 8090 8091 8092; do weiter "$p" "web:$p"; done

# ---- Timer
warte() { # <Periode s> <Versatz s> – bis zum nächsten Takt wie OnCalendar
  local n; n=$(date +%s); sleep $(( $1 - (n - $2) % $1 ))
}
( export PATH="$SHIM:$PATH"
  while :; do
    warte 60 0
    timeout -k 30s 5m werkzeuge/sw-nachtneustart.sh >> "$LOGS/nachtneustart.log" 2>&1
  done ) &
( export PATH="$SHIM:$PATH"
  while :; do
    warte 300 30
    ( cd e2e && timeout -k 1m 3h nice -n 5 werkzeuge/spuk-nacht.sh ) >> "$LOGS/nachtspuk.log" 2>&1
  done ) &
( export PATH="$SHIM:$PATH"
  while :; do werkzeuge/sw-weltwaechter.sh >> "$LOGS/weltwaechter.log" 2>&1; sleep 10; done ) &
echo "[auftraege] Nachtneustart jede Minute, Nachtspuk alle 5 min, Weltwächter alle 5 s (Protokolle in $LOGS)"

# ---- Tabula rasa (wie bisher)
echo "[auftraege] wartet auf Aufträge in $SW_NULLPUNKT_DIR/auftraege"
while :; do werkzeuge/sw-tabularasa.sh || true; sleep 3; done
