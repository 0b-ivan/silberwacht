#!/usr/bin/env bash
# Silberwacht: Neustart-Plan auf dem Host ausführen (systemd sw-nachtneustart.timer, jede Minute).
# Geschaltet und geplant wird in der Verwaltung unter „Neustart-Plan“ (Dashboard, Tabellen sw_plan_* in
# acore_dashboard); das Dashboard selbst hat keinen Docker-Zugriff, deshalb läuft die Ausführung hier.
#
# 1. Wartungsaufträge (sw_plan_auftrag): Neustart / Herunterfahren zu einem Zeitpunkt mit Countdown, Welt starten.
#    Herunterfahren: Restart-Policy des world-Containers auf „no“, dann SOAP „server shutdown“ – die Welt bleibt aus.
#    „Welt starten“ (oder docker compose up) stellt unless-stopped wieder her.
# 2. Nächtliche Sicherung (Seite „Sicherungen“): Tabula-rasa-Auftrag „sichern nacht-JJJJMMTT laufend“, alte nacht-* weg.
# 3. Nachtneustart – höchstens einmal pro Nacht:
#    - nur im Zeitfenster (Standard 02:30–05:00; laut Dashboard-Verlauf ist um ~03 Uhr am wenigsten los)
#    - nur wenn kein echter Spieler verbunden ist (SOAP „Verbundene Spieler“ UND keine Nicht-Bot-Charaktere online)
#    - bevorzugt bei höchstens MAX_BOTS Bots; in der letzten halben Stunde des Fensters zählt nur „kein Spieler“
#    - nicht, wenn die Welt kürzer als MIN_LAUFZEIT Stunden läuft, und nicht in einer ausgesetzten Nacht
#    Ist die ganze Nacht ein Spieler online, fällt der Neustart für diese Nacht aus.
#    Neustart: SOAP „server restart <Countdown>“ (Ansage im Spiel), Docker fährt den worldserver wieder hoch.
#
#   werkzeuge/sw-nachtneustart.sh               Prüfen und ausführen (das macht der Timer)
#   werkzeuge/sw-nachtneustart.sh --status      Nur anzeigen, was jetzt passieren würde
#   werkzeuge/sw-nachtneustart.sh --einrichten  systemd-Timer installieren und einschalten (sudo)
#
# Einstellungen kommen aus der Verwaltung; ohne Datenbank-Eintrag gelten .env (SW_NEUSTART, SW_NEUSTART_VON,
# _BIS, _MAX_BOTS, _COUNTDOWN, _MIN_LAUFZEIT, _BOTPREFIX) bzw. die Standardwerte.
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
STATE_DIR="${SW_NEUSTART_DIR:-/srv/sw/nachtneustart}"
cd "$REPO"

# Weltcontainer über seine Compose-Rolle finden – heißt seit 15.11.2026 silberwald-world (vorher $WELT),
# so funktioniert das Skript vor und nach dem Umbenennen
WELT="$(docker ps -a --filter label=com.docker.compose.oneoff=False --filter label=com.docker.compose.service=world --format '{{.Names}}' 2>/dev/null | head -1)"
WELT="${WELT:-silberwald-world}"

log() { printf '%s %s\n' "$(date '+%F %T')" "$*"; }

envwert() { # <key> <default> – Wert aus der Umgebung, sonst aus .env, sonst Standard
  local v="${!1:-}"
  if [ -z "$v" ] && [ -f .env ]; then
    v="$(sed -n "s/^$1=//p" .env | tail -1 | sed -e 's/[[:space:]]*#.*$//' -e "s/^[\"']//" -e "s/[\"']$//")"
  fi
  printf '%s' "${v:-$2}"
}

# DB-Container ebenso über die Compose-Rolle (Live sw-db, Staging stg-db)
DB="$(docker ps -a --filter label=com.docker.compose.oneoff=False --filter label=com.docker.compose.service=db --format '{{.Names}}' 2>/dev/null | head -1)"
DB="${DB:-sw-db}"

sql() { # <sql> – Ausgabe tab-getrennt ohne Kopfzeile
  docker exec -i "$DB" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 -N -B acore_dashboard' <<<"$1" 2>/dev/null
}
q() { local s="${1//\\/\\\\}"; printf "'%s'" "${s//\'/\'\'}"; } # SQL-String-Literal

# Protokoll: Datei (systemd) und Tabelle (Seite „Neustart-Plan“)
plog() { local t="$*"; log "$t"; sql "INSERT INTO sw_plan_log (text) VALUES ($(q "${t:0:500}"))" >/dev/null || true; }

tabellen() {
  sql "CREATE TABLE IF NOT EXISTS sw_plan_settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  CREATE TABLE IF NOT EXISTS sw_plan_auftrag (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    aktion ENUM('restart','shutdown','start') NOT NULL, zeit DATETIME NOT NULL, countdown INT UNSIGNED NOT NULL DEFAULT 300,
    grund VARCHAR(200) NOT NULL DEFAULT '', status ENUM('geplant','laeuft','erledigt','abgebrochen','fehler') NOT NULL DEFAULT 'geplant',
    meldung VARCHAR(255) NOT NULL DEFAULT '', erstellt_von VARCHAR(64) NOT NULL DEFAULT '',
    erstellt_am DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ausgefuehrt_am DATETIME NULL, KEY status_zeit (status, zeit)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  CREATE TABLE IF NOT EXISTS sw_plan_log (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    zeit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, text VARCHAR(500) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
}

declare -A S=()
einstellungen_laden() {
  local k v
  while IFS=$'\t' read -r k v; do [ -n "$k" ] && S[$k]="$v"; done < <(sql "SELECT k, v FROM sw_plan_settings" || true)
}
wert() { # <db-key> <env-key> <default>
  if [ -n "${S[$1]+x}" ] && [ -n "${S[$1]}" ]; then printf '%s' "${S[$1]}"; else envwert "$2" "$3"; fi
}
setze() { sql "INSERT INTO sw_plan_settings (k, v) VALUES ($(q "$1"), $(q "$2")) ON DUPLICATE KEY UPDATE v = VALUES(v)" >/dev/null || true; }

soap() { # <befehl> – Textausgabe des Befehls, Fehler → Rückgabe ≠ 0
  local user pass ip
  user="$(envwert SW_SOAP_USER '')"; pass="$(envwert SW_SOAP_PASS '')"
  [ -n "$user" ] && [ -n "$pass" ] || return 1
  ip="$(docker inspect $WELT -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' 2>/dev/null | awk '{print $1}')"
  [ -n "$ip" ] || return 1
  printf 'user = "%s:%s"\n' "$user" "$pass" | curl -sf -m 15 -K - -H 'Content-Type: text/xml' \
    --data "<?xml version=\"1.0\"?><SOAP-ENV:Envelope xmlns:SOAP-ENV=\"http://schemas.xmlsoap.org/soap/envelope/\" xmlns:ns1=\"urn:AC\"><SOAP-ENV:Body><ns1:executeCommand><command>$1</command></ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>" \
    "http://$ip:7878/" | sed -n 's/.*<result>//; s/<\/result>.*//; s/&#xD;//g; p'
}

# Dem Weltwächter (werkzeuge/sw-weltwaechter.sh) sagen, dass das gleich folgende Herunterfahren geplant ist – er schaltet dann
# die Website mit diesem Grund in den Wartungsmodus statt „unerwarteter Ausfall“
ansage() { "$REPO/docker/sw-weltwaechter.sh" ansage "$@" >/dev/null 2>&1 || true; }

welt_laeuft() { [ "$(docker inspect $WELT -f '{{.State.Running}}' 2>/dev/null)" = true ]; }
policy() { docker inspect $WELT -f '{{.HostConfig.RestartPolicy.Name}}' 2>/dev/null; }

laufzeit_stunden() {
  local start
  start="$(docker inspect $WELT -f '{{.State.StartedAt}}' 2>/dev/null)" || { echo 0; return; }
  echo $(( ($(date +%s) - $(date -d "$start" +%s)) / 3600 ))
}

zahlen() { # setzt SPIELER, BOTS, VERBUNDEN
  local db_spieler="" db_bots="" info
  read -r db_spieler db_bots < <(sql "SELECT COALESCE(SUM(UPPER(a.username) NOT LIKE CONCAT(UPPER($(q "$BOTPREFIX")), '%')),0),
      COALESCE(SUM(UPPER(a.username) LIKE CONCAT(UPPER($(q "$BOTPREFIX")), '%')),0)
    FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account WHERE c.online = 1") || true
  info="$(soap 'server info' || true)"
  VERBUNDEN="$(printf '%s\n' "$info" | sed -nE 's/^(Verbundene Spieler|Connected players): *([0-9]+).*/\2/p' | head -1)"
  if [ -z "$db_spieler" ] && [ -z "$VERBUNDEN" ]; then SPIELER=""; BOTS=""; return 1; fi
  SPIELER=$(( ${db_spieler:-0} > ${VERBUNDEN:-0} ? ${db_spieler:-0} : ${VERBUNDEN:-0} ))
  BOTS="${db_bots:-?}"
  DB_SPIELER="${db_spieler:-?}"
}

einrichten() {
  local src="$REPO/docker/systemd"
  sudo install -m 644 "$src/sw-nachtneustart.service" "$src/sw-nachtneustart.timer" /etc/systemd/system/
  sudo install -d -o "$(id -un)" -g "$(id -gn)" "$STATE_DIR"
  sudo systemctl daemon-reload
  sudo systemctl enable --now sw-nachtneustart.timer
  sudo systemctl restart sw-nachtneustart.timer
  systemctl list-timers sw-nachtneustart.timer --no-pager
}

# ---------------------------------------------------------------- Wartungsaufträge
auftrag_status() { # <id> <status> <meldung>
  sql "UPDATE sw_plan_auftrag SET status = $(q "$2"), meldung = $(q "${3:0:255}"),
       ausgefuehrt_am = COALESCE(ausgefuehrt_am, NOW()) WHERE id = $1" >/dev/null || true
}

auftraege() {
  local id aktion countdown rest grund von out zusatz
  # Laufende Herunterfahren-Aufträge abschließen, sobald die Welt steht
  while IFS=$'\t' read -r id aktion; do
    [ -n "$id" ] || continue
    if [ "$aktion" = shutdown ] && ! welt_laeuft; then auftrag_status "$id" erledigt "Welt heruntergefahren"; plog "Auftrag $id: Welt ist heruntergefahren und bleibt aus."
    elif [ "$aktion" = restart ]; then
      # erledigt, sobald die Welt nach dem Auftrag neu gestartet ist
      if welt_laeuft && [ "$(sql "SELECT $(date -d "$(docker inspect $WELT -f '{{.State.StartedAt}}')" +%s) > UNIX_TIMESTAMP(ausgefuehrt_am) FROM sw_plan_auftrag WHERE id = $id")" = 1 ]; then
        auftrag_status "$id" erledigt "Welt neu gestartet"; plog "Auftrag $id: Welt ist neu gestartet."
      fi
    fi
  done < <(sql "SELECT id, aktion FROM sw_plan_auftrag WHERE status = 'laeuft'" || true)

  # Fällige Aufträge: Countdown so wählen, dass die Welt zum geplanten Zeitpunkt runtergeht
  while IFS=$'\x1f' read -r id aktion countdown rest grund von; do
    [ -n "$id" ] || continue
    rest=$(( rest < 10 ? 10 : rest ))
    zusatz="${grund:+ – $grund}"
    case "$aktion" in
      start)
        if welt_laeuft; then auftrag_status "$id" erledigt "Welt lief schon"; plog "Auftrag $id (Welt starten, $von): Welt lief schon."
        else
          docker update --restart=unless-stopped $WELT >/dev/null
          if docker start $WELT >/dev/null; then auftrag_status "$id" erledigt "gestartet"; plog "Auftrag $id ($von): Welt wird gestartet."
          else auftrag_status "$id" fehler "docker start fehlgeschlagen"; plog "Auftrag $id: docker start $WELT fehlgeschlagen."; fi
        fi ;;
      restart|shutdown)
        if ! welt_laeuft; then auftrag_status "$id" fehler "Welt lief nicht"; plog "Auftrag $id ($aktion): Welt lief nicht – nichts getan."; continue; fi
        [ "$aktion" = shutdown ] && docker update --restart=no $WELT >/dev/null
        if [ "$aktion" = restart ]; then ansage --in "$rest" - "${grund:-Geplanter Neustart}"
        else # bleibt aus – zurück, wenn ein „Welt starten“-Auftrag geplant ist
          local start_um; start_um="$(sql "SELECT UNIX_TIMESTAMP(zeit) FROM sw_plan_auftrag WHERE status = 'geplant' AND aktion = 'start' AND zeit > NOW() ORDER BY zeit LIMIT 1" || true)"
          ansage --in "$rest" --aus ${start_um:+--bis "$start_um"} - "${grund:-Geplante Wartung}"
        fi
        if out="$(soap "server $aktion $rest")"; then
          auftrag_status "$id" laeuft "Countdown ${rest} s"
          plog "Auftrag $id von ${von:-?}: $( [ "$aktion" = restart ] && echo Neustart || echo Herunterfahren ) in ${rest} s${zusatz}"
        else
          [ "$aktion" = shutdown ] && docker update --restart=unless-stopped $WELT >/dev/null
          ansage --weg
          auftrag_status "$id" fehler "SOAP nicht erreichbar"; plog "Auftrag $id: SOAP nicht erreichbar – nichts getan."
        fi ;;
    esac
  done < <(sql "SELECT CONCAT_WS(CHAR(31), id, aktion, countdown, GREATEST(TIMESTAMPDIFF(SECOND, NOW(), zeit), 0),
                  REPLACE(REPLACE(grund, CHAR(31), ' '), '\n', ' '), erstellt_von)
                FROM sw_plan_auftrag WHERE status = 'geplant' AND zeit - INTERVAL countdown SECOND <= NOW() ORDER BY zeit, id" || true)

  # Restart-Policy reparieren (z. B. nach docker compose up), außer während eines Herunterfahrens
  if welt_laeuft && [ "$(policy)" != unless-stopped ] \
     && [ "$(sql "SELECT COUNT(*) FROM sw_plan_auftrag WHERE status = 'laeuft' AND aktion = 'shutdown'" || echo 1)" = 0 ]; then
    docker update --restart=unless-stopped $WELT >/dev/null && plog "Restart-Policy der Welt wieder auf unless-stopped."
  fi
}

# ---------------------------------------------------------------- Nachtneustart
minuten() { local h="${1%%:*}" m="${1##*:}"; echo $((10#$h * 60 + 10#$m)); }

nacht_vorbereiten() {
  AN="$(wert nacht_an SW_NEUSTART 1)"
  VON="$(wert nacht_von SW_NEUSTART_VON 02:30)"
  BIS="$(wert nacht_bis SW_NEUSTART_BIS 05:00)"
  MAX_BOTS="$(wert nacht_max_bots SW_NEUSTART_MAX_BOTS 150)"
  COUNTDOWN="$(wert nacht_countdown SW_NEUSTART_COUNTDOWN 60)"
  MIN_LAUFZEIT="$(wert nacht_min_laufzeit SW_NEUSTART_MIN_LAUFZEIT 6)"
  AUSGESETZT="${S[nacht_aussetzen]:-}"
  ERLEDIGT="${S[nacht_letzte]:-$(cat "$STATE_DIR/letzte-nacht" 2>/dev/null || true)}"

  local jetzt_min von_min bis_min
  jetzt_min="$(minuten "$(date +%H:%M)")"; von_min="$(minuten "$VON")"; bis_min="$(minuten "$BIS")"
  if [ "$von_min" -le "$bis_min" ]; then
    IM_FENSTER=$(( jetzt_min >= von_min && jetzt_min < bis_min )); REST_MIN=$(( bis_min - jetzt_min ))
  else # Fenster über Mitternacht
    IM_FENSTER=$(( jetzt_min >= von_min || jetzt_min < bis_min )); REST_MIN=$(( (bis_min - jetzt_min + 1440) % 1440 ))
  fi
  # „Nacht“ = Datum des Fensterbeginns (wie in der Verwaltung)
  if [ "$von_min" -gt "$bis_min" ] && [ "$jetzt_min" -lt "$bis_min" ]; then NACHT="$(date -d yesterday +%F)"
  elif [ "$von_min" -le "$bis_min" ] && [ "$jetzt_min" -ge "$bis_min" ]; then NACHT="$(date -d tomorrow +%F)"
  else NACHT="$(date +%F)"; fi
}

nacht_erledigt() { setze nacht_letzte "$NACHT"; echo "$NACHT" > "$STATE_DIR/letzte-nacht"; }

nachtneustart() {
  [ "$AN" != 0 ] || return 0
  [ "$IM_FENSTER" = 1 ] || return 0
  [ "$ERLEDIGT" != "$NACHT" ] || return 0
  if [ "$AUSGESETZT" = "$NACHT" ]; then plog "Nachtneustart: diese Nacht ausgesetzt."; nacht_erledigt; return 0; fi
  welt_laeuft || return 0
  # Nachtspuk (e2e/tools/spuk-nacht.sh) läuft gerade: abwarten
  [ -z "$(wert spuk_laeuft SW_SPUK_LAEUFT_UNBENUTZT "")" ] || return 0
  # keine Doppelung mit einem laufenden oder gleich fälligen Wartungsauftrag
  [ "$(sql "SELECT COUNT(*) FROM sw_plan_auftrag WHERE status = 'laeuft' OR (status = 'geplant' AND zeit < NOW() + INTERVAL 2 HOUR)" || echo 0)" = 0 ] || return 0

  local laufzeit; laufzeit="$(laufzeit_stunden)"
  if [ "$laufzeit" -lt "$MIN_LAUFZEIT" ]; then
    plog "Nachtneustart: Welt läuft erst ${laufzeit} h (< ${MIN_LAUFZEIT} h) – diese Nacht nicht nötig."; nacht_erledigt; return 0
  fi
  zahlen || { log "Weder Datenbank noch SOAP antworten – kein Neustart."; return 1; }
  local lage="Spieler ${SPIELER} (verbunden ${VERBUNDEN:-?}, DB ${DB_SPIELER}), Bots ${BOTS}, Laufzeit ${laufzeit} h"
  local halbstuendlich=$(( 10#$(date +%M) % 30 == 0 ))

  if [ "$SPIELER" -gt 0 ]; then
    [ "$halbstuendlich" = 1 ] && plog "Nachtneustart wartet: $lage"
    [ "$REST_MIN" -le 1 ] && plog "Nachtneustart fällt diese Nacht aus – bis zum Fensterende war ein Spieler online."
    return 0
  fi
  if [ "$BOTS" != "?" ] && [ "$BOTS" -gt "$MAX_BOTS" ] && [ "$REST_MIN" -gt 30 ]; then
    [ "$halbstuendlich" = 1 ] && plog "Nachtneustart wartet auf weniger Bots (> $MAX_BOTS): $lage"
    return 0
  fi

  nacht_erledigt
  local out
  ansage --in "$COUNTDOWN" - "Nächtlicher Routine-Neustart"
  if out="$(soap "server restart $COUNTDOWN")"; then
    plog "Nachtneustart in ${COUNTDOWN} s: $lage"
  else
    plog "Nachtneustart: SOAP nicht erreichbar – docker compose restart world ($lage)"
    ansage - "Nächtlicher Routine-Neustart"
    docker compose restart world
  fi
}

# ---------------------------------------------------------------- Nächtliche Sicherung (Seite „Sicherungen“)
# Legt einmal pro Tag ab sicherung_zeit einen Tabula-rasa-Auftrag „sichern nacht-JJJJMMTT laufend“ an (im Betrieb,
# ohne Unterbrechung); werkzeuge/sw-tabularasa.sh führt ihn aus. Danach bleiben die neuesten sicherung_behalten
# Nachtsicherungen, ältere nacht-* werden gelöscht – von Hand angelegte Nullpunkte nie.
NP_ABLAGE="${SW_NULLPUNKT_DIR:-/srv/sw/nullpunkt}"
NP_AUFTRAEGE="$NP_ABLAGE/auftraege"

np_beschaeftigt() { compgen -G "$NP_AUFTRAEGE/*.auftrag" >/dev/null || compgen -G "$NP_AUFTRAEGE/*.laeuft" >/dev/null; }

sicherung() {
  local an zeit behalten heute letzte id name n alte
  an="${S[sicherung_an]:-1}"; zeit="${S[sicherung_zeit]:-04:30}"; behalten="${S[sicherung_behalten]:-7}"
  heute="$(date +%F)"; letzte="${S[sicherung_letzte]:-}"
  [ -d "$NP_AUFTRAEGE" ] || return 0

  # Aufräumen: nur nacht-*, neueste zuerst, alles ab Nummer behalten+1 weg (einer pro Lauf, nur wenn nichts läuft)
  if ! np_beschaeftigt; then
    alte="$(find "$NP_ABLAGE" -mindepth 1 -maxdepth 1 -type d -name 'nacht-*' -printf '%f\n' | sort -r | tail -n +"$((behalten + 1))" | tail -1)"
    if [ -n "$alte" ]; then
      if "$REPO/docker/sw-nullpunkt.sh" loeschen "$alte" --ja >/dev/null 2>&1; then plog "Nachtsicherung $alte gelöscht (es bleiben $behalten)."
      else plog "Nachtsicherung $alte ließ sich nicht löschen."; fi
      "$REPO/docker/sw-tabularasa.sh" liste >/dev/null 2>&1 || true
    fi
  fi

  [ "$an" != 0 ] || return 0
  [ "$letzte" != "$heute" ] || return 0
  [ "$(minuten "$(date +%H:%M)")" -ge "$(minuten "$zeit")" ] || return 0
  np_beschaeftigt && return 0                                   # Tabula rasa läuft gerade – nächste Minute
  welt_laeuft || return 0
  [ "$(( ($(date +%s) - $(date -d "$(docker inspect $WELT -f '{{.State.StartedAt}}')" +%s)) / 60 ))" -ge 10 ] || return 0  # nicht direkt nach einem Neustart
  [ "$(sql "SELECT COUNT(*) FROM sw_plan_auftrag WHERE status = 'laeuft'" || echo 1)" = 0 ] || return 0

  name="nacht-$(date +%Y%m%d)"
  id="$(date -u +%Y%m%d-%H%M%S)-nacht"
  printf 'befehl=sichern\nname=%s\noptionen=laufend\nnutzer=Nachtsicherung\n' "$name" > "$NP_AUFTRAEGE/$id.tmp"
  chmod 664 "$NP_AUFTRAEGE/$id.tmp"
  mv "$NP_AUFTRAEGE/$id.tmp" "$NP_AUFTRAEGE/$id.auftrag"
  setze sicherung_letzte "$heute"
  plog "Nachtsicherung $name beauftragt (im Betrieb, es bleiben $behalten)."
}

# ---------------------------------------------------------------- Ablauf
modus="normal"
case "${1:-}" in
  --status) modus="status" ;;
  --einrichten) einrichten; exit 0 ;;
  "") ;;
  *) sed -n '2,24p' "$0"; exit 2 ;;
esac

mkdir -p "$STATE_DIR"
exec 9>"$STATE_DIR/.lock"
flock -n 9 || { log "Läuft schon."; exit 0; }

tabellen || { log "Datenbank nicht erreichbar."; exit 1; }
einstellungen_laden
BOTPREFIX="$(envwert SW_NEUSTART_BOTPREFIX RNDBOT)"
nacht_vorbereiten

if [ "$modus" = status ]; then
  zahlen || true
  echo "Nachtneustart: $( [ "$AN" = 0 ] && echo AUS || echo aktiv ) · Fenster $VON–$BIS (jetzt $( [ "$IM_FENSTER" = 1 ] && echo drin || echo draußen )) · max. $MAX_BOTS Bots · Countdown $COUNTDOWN s · Mindestlaufzeit $MIN_LAUFZEIT h"
  echo "Nächste Nacht: $NACHT$( [ "$AUSGESETZT" = "$NACHT" ] && echo ' (ausgesetzt)') · zuletzt: ${ERLEDIGT:-noch nie}"
  echo "Jetzt: Spieler ${SPIELER:-?} (verbunden ${VERBUNDEN:-?}), Bots ${BOTS:-?}, Welt $(welt_laeuft && echo "läuft seit $(laufzeit_stunden) h" || echo steht), Policy $(policy)"
  echo "Nachtsicherung: $( [ "${S[sicherung_an]:-1}" = 0 ] && echo AUS || echo aktiv ) · ab ${S[sicherung_zeit]:-04:30} · behalten ${S[sicherung_behalten]:-7} · zuletzt ${S[sicherung_letzte]:-noch nie} · vorhanden: $(find "$NP_ABLAGE" -mindepth 1 -maxdepth 1 -type d -name 'nacht-*' | wc -l)"
  echo "Offene Aufträge:"; sql "SELECT id, aktion, zeit, countdown, status, grund FROM sw_plan_auftrag WHERE status IN ('geplant','laeuft') ORDER BY zeit" | sed 's/^/  /'
  exit 0
fi

setze host_lebenszeichen "$(date '+%F %T')"
# SW-2: Bots kommen nach der Einrichtung in Wellen – Plan vom Einrichtungsassistenten, Bots.Max stufenweise
if [ -f "$NP_ABLAGE/bots-wellen.tsv" ]; then SW_NULLPUNKT_DIR="$NP_ABLAGE" werkzeuge/sw-stunde-null.sh bot-wellen || log "Bot-Wellen: Fehler (siehe oben)"; fi
auftraege
sicherung
nachtneustart
