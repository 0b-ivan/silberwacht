#!/usr/bin/env bash
# Dashboard-Container: Frontend für Caddy bereitstellen, Docker-Agent und Backend starten.
set -euo pipefail
# Geheimnisse dieses Dienstes laden (erzeugt von init; eingebunden ist nur der eigene Unterordner)
if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi

: "${JWT_SECRET:?JWT_SECRET fehlt (.env: DASHBOARD_JWT_SECRET)}"
: "${AGENT_SECRET:?AGENT_SECRET fehlt (.env: DASHBOARD_AGENT_SECRET)}"
: "${DB_PASSWORD:?DB_PASSWORD fehlt (.env: DASHBOARD_DB_PASS)}"

# Gebautes Frontend ins gemeinsame Volume (Caddy liefert es aus) – bei jedem Start, damit Updates ankommen
if [ -d /web ]; then
  find /web -mindepth 1 -delete
  cp -a /app/frontend/dist/. /web/
fi
mkdir -p "${BACKUP_PATH:-/backups}" "${PDUMP_OUTPUT_PATH:-/backups/pdump}"

# Realm für Dashboard und Agent
node -e '
  const e = process.env;
  const list = [{ id: "worldserver", name: e.SW_REALM1_NAME || "Silberwacht", host: "world", port: 8085,
                  characterDb: "acore_characters", worldDb: "acore_world", soapHost: "world", logDir: "/sw/logs" }];
  require("fs").writeFileSync("/app/worldservers.json", JSON.stringify(list, null, 2) + "\n");
  console.log("[dashboard] Realms: " + list.map((w) => w.name).join(", "));
'

# Agent: bei Absturz oder "Restart Agent" (Exit 42) neu starten
( while :; do node /app/docker-agent.js || true; sleep 2; done ) &

# run.js startet server.js neu, wenn das Dashboard "Restart Backend" auslöst (Exit 42)
cd /app/backend
exec node run.js
