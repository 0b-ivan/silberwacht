#!/usr/bin/env bash
# Startet auth- oder worldserver im Container. Die Configs entstehen bei jedem Start neu:
# konfig (Basis) + dieselben setup_*-Funktionen wie ./sw-pb start + Container-Pfade.
set -Eeuo pipefail
# Geheimnisse dieses Dienstes laden (erzeugt von init; eingebunden ist nur der eigene Unterordner)
if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi

ROLLE="${1:-world}"
# Die Welt bleibt aus, bis der Einrichtungsassistent „Fertig“ meldet (einrichtung.offen verschwindet): keine Bots, keine Spielzeit.
# Sie wartet VOR dem Erzeugen der Konfiguration, damit die Werte aus dem Assistenten (unten geladen) schon gelten.
if [ "$ROLLE" = world ]; then
  warte=0
  while [ -f /auftraege/einrichtung.offen ]; do
    if [ $((warte % 30)) = 0 ]; then echo "$(date +%T)  ·  Einrichtung   Die Welt wartet auf den Einrichtungsassistenten (Website öffnen, Schlüssel: Willkommensseite)"; fi
    warte=$((warte + 1)); sleep 10
  done
  # Zeitalterwechsel „zurück“ (Verwalter, dienste/verwalter/erweiterung.py): solange welt.halt liegt, spielt er die Sicherung ein
  warte=0
  while [ -f /auftraege/welt.halt ]; do
    if [ $((warte % 30)) = 0 ]; then echo "$(date +%T)  ·  Wartung       Die Welt ist angehalten: $(head -1 /auftraege/welt.halt)"; fi
    warte=$((warte + 1)); sleep 5
  done
fi
# Werte des Einrichtungsassistenten (Realm, Sprachchat, KI an/aus) und der KI-Schlüssel, geschrieben vom Verwalter
for f in /einstellungen/env /ki/env; do if [ -f "$f" ]; then set -a; . "$f"; set +a; fi; done
export SW_VARIANT=pb SW_HOME=/sw SW_SERVER_DIR=/sw/repo SW_NO_ENV=1 SW_LIB_ONLY=1
# Im Container gibt es kein Ollama: Standard ist OpenRouter (Key aus OPENROUTER_API_KEY)
: "${SW_LLM_PROVIDER:=openrouter}"
: "${SW_PBC_PROVIDER:=openrouter}"
: "${SW_DB_HOST:=db}"
: "${SW_DB_PASS:?SW_DB_PASS fehlt – hat der Dienst init gelaufen? (docker compose logs init)}"
: "${OLLAMA_HOST:=host.docker.internal:11434}"
# Voice-Chat: Clients schicken ihre Sprache an dieselbe Adresse wie an den Realm (nie die Container-IP)
: "${SW_VOICE_ADDRESS:=${SW_REALM_ADDRESS:-127.0.0.1}}"
if [[ ! "$SW_VOICE_ADDRESS" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "WARNUNG: SW_VOICE_ADDRESS '$SW_VOICE_ADDRESS' ist keine IPv4 (Hostname?) – Voice-Chat aus. In .env eine IP setzen." >&2
  SW_VOICE=0; export SW_VOICE
fi
export SW_LLM_PROVIDER SW_PBC_PROVIDER SW_DB_PASS SW_VOICE_ADDRESS
. /sw/repo/sw

. /sw/repo/lib.sh   # mysql/client.cnf für den Container, fill_defaults, wait_db

# SW-433: Bei der Welt gehen die Vorbereitungszeilen nach logs/start.log; weltlog_konsole zeichnet sie zusammengefasst in die
# Konsole. Bricht der Start vorher ab (die, Fehler), kommt start.log vollständig in die Konsole.
START_LOG=""
if [ "$ROLLE" = world ]; then
  mkdir -p "$RUN_DIR/logs"; START_LOG="$RUN_DIR/logs/start.log"
  exec 3>&1 4>&2 >"$START_LOG" 2>&1
  trap 'rc=$?; [ "$rc" -ne 0 ] && cat "$START_LOG" >&3; exit "$rc"' EXIT
fi

gen_configs() {
  local c="$RUN_DIR/configs" db="\"$SW_DB_HOST;3306;$SW_DB_USER;$SW_DB_PASS;" l
  rm -rf "$c"; mkdir -p "$c/modules" "$RUN_DIR/logs" "$SW_HOME/pbc"
  cp /sw/repo/konfig/*.conf "$c/"
  cp /sw/repo/konfig/modules/*.conf "$c/modules/"
  echo "${SW_PHASE:-off}" > "$SW_HOME/phase"
  ( umask 077; printf '%s\n' "${OPENROUTER_API_KEY:-}" > "$SW_HOME/pbc/openrouter.key" )

  setup_runtime
  # Version zentral aus /VERSION (Projektstamm): Titel des Spiel-Fensters und die Nummer in den Neuigkeiten der Charakterauswahl
  if [ -s /VERSION ]; then
    local ver; ver="$(tr -d '[:space:]' < /VERSION)"
    if [[ "$ver" =~ ^[0-9]+(\.[0-9]+)+$ ]]; then
      [ -f "$c/modules/breakingnews.conf" ] && conf_set "$c/modules/breakingnews.conf" BreakingNews.Title "\"Silberwacht $ver\""
      if [ -f /sw/repo/version.html ] && [ -e "$RUN_DIR/version.html" ]; then
        sed -E "s/Silberwacht [0-9]+(\.[0-9]+)+/Silberwacht $ver/g" /sw/repo/version.html > "$RUN_DIR/version.html.neu" && mv -f "$RUN_DIR/version.html.neu" "$RUN_DIR/version.html"
      fi
    else warn "VERSION ungültig ('$ver') – Titel und Neuigkeiten behalten ihren Stand."; fi
  fi
  # Nachrichten der Charakterauswahl: der Verwalter (Aufgabe charnews) schreibt daten/einstellungen/version.html, die Welt liest sie von dort
  [ -f /einstellungen/version.html ] && [ -e "$RUN_DIR/version.html" ] && ln -sfn /einstellungen/version.html "$RUN_DIR/version.html"
  fill_defaults "$c"   # nach setup_runtime: Overrides bleiben, eigene Werte werden nie überschrieben

  for l in worldserver authserver; do
    conf_set "$c/$l.conf" SourceDirectory "\"$SRC\""
    conf_set "$c/$l.conf" MySQLExecutable "\"/usr/bin/mysql\""
    conf_set "$c/$l.conf" LogsDir "\"logs\""
    conf_set "$c/$l.conf" LoginDatabaseInfo "${db}acore_auth\""
  done
  conf_set "$c/worldserver.conf" TempDir "\"logs\""
  # dbimport (offizielles AzerothCore-Werkzeug): legt die Datenbanken an und spielt Basis und Updates ein – vor dem ersten Serverstart
  if [ -f "$SRC/src/tools/dbimport/dbimport.conf.dist" ]; then
    cp "$SRC/src/tools/dbimport/dbimport.conf.dist" "$c/dbimport.conf"
    conf_set "$c/dbimport.conf" SourceDirectory "\"$SRC\""
    conf_set "$c/dbimport.conf" MySQLExecutable "\"/usr/bin/mysql\""
    conf_set "$c/dbimport.conf" LogsDir "\"logs\""
    conf_set "$c/dbimport.conf" TempDir "\"logs\""
    conf_set "$c/dbimport.conf" LoginDatabaseInfo "${db}acore_auth\""
    conf_set "$c/dbimport.conf" WorldDatabaseInfo "${db}acore_world\""
    conf_set "$c/dbimport.conf" CharacterDatabaseInfo "${db}acore_characters\""
    # alle Updates.*-Werte stammen aus der (bereits vervollständigten) worldserver.conf: dieselben Regeln für dbimport und Server
    while IFS='=' read -r k v; do
      k="${k//[[:space:]]/}"; v="${v#"${v%%[![:space:]]*}"}"
      [ -n "$k" ] && conf_set "$c/dbimport.conf" "$k" "$v"
    done < <(grep -E '^Updates\.[A-Za-z.]+[[:space:]]*=' "$c/worldserver.conf")
  fi
  # SW-2: Realm-Typ aus dem Einrichtungsassistenten (.env SW_GAME_TYPE: 0 PvE, 1 PvP, 6 RP, 8 RP-PvP) – ohne Wert gilt die Konfiguration
  case "${SW_GAME_TYPE:-}" in 0|1|6|8) conf_set "$c/worldserver.conf" GameType "$SW_GAME_TYPE" ;; "") ;; *) warn "SW_GAME_TYPE ungültig: $SW_GAME_TYPE" ;; esac
  conf_set "$c/worldserver.conf" WorldDatabaseInfo "${db}acore_world\""
  conf_set "$c/worldserver.conf" CharacterDatabaseInfo "${db}acore_characters\""
  conf_set "$c/modules/playerbots.conf" PlayerbotsDatabaseInfo "${db}acore_playerbots\""
  # SOAP für die Dashboard-Konsole: im Container auf allen Schnittstellen, compose veröffentlicht den Port nicht
  conf_set "$c/worldserver.conf" SOAP.Enabled "${SW_SOAP:-1}"
  conf_set "$c/worldserver.conf" SOAP.IP "\"0.0.0.0\""
  conf_set "$c/worldserver.conf" SOAP.Port 7878
  # mod-pbc-Weboberfläche: im Container auf allen Schnittstellen, erreichbar nur über den web-Container
  [ -f "$c/modules/playerbots_characters.conf" ] && conf_set "$c/modules/playerbots_characters.conf" PBC.HttpServerBind 0.0.0.0
  # SW-79: Spieler hinter den Bots im Chat – nur, wo die Umgebung es einschaltet (Staging .env SW_SPIELER_CHAT=1);
  # die Module-Konfiguration (overrides/pb) gilt für Staging und Live gleich und bleibt aus
  if [ "${SW_SPIELER_CHAT:-0}" = 1 ]; then
    [ -f "$c/modules/playerbots_characters.conf" ] && conf_set "$c/modules/playerbots_characters.conf" PBC.Spieler.Enable 1
    [ -f "$c/modules/mod_ollama_chat.conf" ] && conf_set "$c/modules/mod_ollama_chat.conf" OllamaChat.Spieler.Enable 1
  fi
  # falls doch Ollama (SW_*_PROVIDER=ollama): läuft auf dem Mac, nicht im Container
  { grep -rl '127.0.0.1:11434' "$c" "$SW_HOME/pbc/connections" 2>/dev/null || true; } | xargs -r sed -i "s/127\.0\.0\.1:11434/$OLLAMA_HOST/g"
}

gen_configs
# Logs: Appender-Flag 16 legt beim Start (und ab MaxFileSize) Server.log.<Zeit> usw. als Sicherung ab (F8);
# SW-433: nach 1 Tag gepackt, nach 30 Tagen weg (logs_aufraeumen in lib.sh)
logs_aufraeumen "$RUN_DIR/logs"
wait_db
# SW-2: Startwerte aus Einrichtungsassistent bzw. Verwaltung – Zeilen „Conf:<datei>:<Schlüssel>“ in
# acore_characters.sw_bot_einstellung (Raten, Fraktionsanteil, Bot-Zahl, Belagerungen …) gehen der Konfiguration vor.
# Nur Zahlen; fehlt die Tabelle (allererster Start), gilt die Konfiguration.
conf_aus_db() {
  local zeilen k w d f n=0
  zeilen="$(mysql --defaults-extra-file="$(client_cnf)" -N -B -e \
    "SELECT schluessel, wert FROM acore_characters.sw_bot_einstellung WHERE schluessel LIKE 'Conf:%'" 2>/dev/null)" || return 0
  while IFS=$'\t' read -r k w; do
    [ -n "$k" ] || continue
    d="${k#Conf:}"; f="${d%%:*}"; k="${d#*:}"
    if ! [[ "$f" =~ ^[A-Za-z_-]+\.conf$ && "$k" =~ ^[A-Za-z0-9.]+$ && "$w" =~ ^-?[0-9]+(\.[0-9]+)?$ ]]; then warn "Einstellung übersprungen: $d"; continue; fi
    if [ -f "$RUN_DIR/configs/$f" ]; then conf_set "$RUN_DIR/configs/$f" "$k" "$w"
    elif [ -f "$RUN_DIR/configs/modules/$f" ]; then conf_set "$RUN_DIR/configs/modules/$f" "$k" "$w"
    else warn "Einstellung ohne Konfigurationsdatei: $d"; continue; fi
    n=$((n + 1))
  done <<< "$zeilen"
  [ "$n" = 0 ] || log "Startwerte aus der Verwaltung: $n (sw_bot_einstellung Conf:*)"
}
conf_aus_db
ulimit -n 10240 2>/dev/null || true
cd "$RUN_DIR"

# Realm-Eintrag in acore_auth vorbereiten. Läuft vor authserver UND worldserver: der authserver beendet
# sich ohne gültigen Realm ("No valid realms specified"), und ein Dump/Backup hat nach dem Herunterfahren
# flag 3 (offline) und evtl. die alte Adresse – der worldserver wartet aber auf einen gesunden authserver.
realm_prepare() {
  local realm_id q realm_name realm_sql
  realm_id="$(sed -n 's/^RealmID *= *\([0-9]*\).*/\1/p' configs/worldserver.conf 2>/dev/null | head -1)"
  realm_id="${realm_id:-1}"
  # wie cmd_start: Realm-Flags zurücksetzen
  sql "UPDATE acore_auth.realmlist SET flag = flag & ~3, gamebuild = 12340;" || warn "realmlist-Reset fehlgeschlagen."
  # Adressen, die der authserver den Clients nennt: localAddress = LAN-IP der VM (für Clients aus
  # localSubnetMask), address = öffentliche Adresse (SW_REALM_PUBLIC_ADDRESS, z. B. Hetzner-Tunnel),
  # port = Welt-Port, den die Clients anwählen (SW_WORLD_PORT). DB-Benutzer: Container db-users.
  if [ -n "${SW_REALM_ADDRESS:-}" ]; then
    local realm_pub="${SW_REALM_PUBLIC_ADDRESS:-$SW_REALM_ADDRESS}" realm_port="${SW_WORLD_PORT:-8085}"
    [[ "$SW_REALM_ADDRESS" =~ ^[A-Za-z0-9.-]+$ ]] || die "SW_REALM_ADDRESS ungültig: $SW_REALM_ADDRESS"
    [[ "$realm_pub" =~ ^[A-Za-z0-9.-]+$ ]] || die "SW_REALM_PUBLIC_ADDRESS ungültig: $realm_pub"
    [[ "$realm_port" =~ ^[0-9]+$ ]] || die "SW_WORLD_PORT ungültig: $realm_port"
    sql "UPDATE acore_auth.realmlist SET address = '$realm_pub', localAddress = '$SW_REALM_ADDRESS',
         port = $realm_port WHERE id = $realm_id;" || warn "realmlist-Adresse nicht gesetzt."
  fi
  # SW-2: Symbol in der Realmliste passend zum Realm-Typ (icon = GameType)
  case "${SW_GAME_TYPE:-}" in 0|1|6|8) sql "UPDATE acore_auth.realmlist SET icon = $SW_GAME_TYPE WHERE id = $realm_id;" || warn "Realm-Typ nicht gesetzt." ;; esac
  # Name in der Realmliste des Spiels (höchstens 32 Zeichen)
  realm_name="${SW_REALM_NAME:-Silberwacht}"
  if [ "${#realm_name}" -le 32 ]; then
    q="'"; realm_sql="${realm_name//$q/$q$q}"
    sql "UPDATE acore_auth.realmlist SET name = '$realm_sql' WHERE id = $realm_id;" || warn "Realmname nicht gesetzt."
  else
    warn "SW_REALM_NAME ist länger als 32 Zeichen – Realmname unverändert."
  fi
}

case "$ROLLE" in
  dbimport)
    # Einmal-Dienst db-setup: erst die Datenbanken (Basis + Updates durch das offizielle dbimport), dann unsere Korrekturen daran.
    # Die Reihenfolge ist wichtig: Legen unsere Skripte vorher Tabellen an, hält der Server die Datenbank nicht mehr für leer und überspringt die Basis.
    /sw/dist/bin/dbimport -c configs/dbimport.conf
    realm_prepare
    # NPCBots-Befehle des Repacks entfernen
    sql "DELETE FROM acore_world.command WHERE name LIKE 'npcbot%';" || warn "npcbot-Befehle nicht entfernt."
    i18n_sql mysql --defaults-extra-file="$(client_cnf)"   # deutsche Texte in der characters-DB (sw)
    world_sql mysql --defaults-extra-file="$(client_cnf)"  # Korrekturen an der Welt-DB (sql/world, sw)
    exit 0 ;;
  auth)
    exec /sw/dist/bin/authserver -c configs/authserver.conf ;;
  world)
    # SW-433: Konsole wieder auf den Container, Renderer im Hintergrund (endet mit dem Container)
    trap - EXIT; exec 1>&3 2>&4 3>&- 4>&-
    if declare -F weltlog_konsole >/dev/null; then weltlog_konsole "$RUN_DIR/logs" "$START_LOG" & fi
    exec /sw/dist/bin/worldserver -c configs/worldserver.conf ;;
  *)
    exec "$@" ;;
esac
