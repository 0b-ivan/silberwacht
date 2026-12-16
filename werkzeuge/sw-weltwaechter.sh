#!/usr/bin/env bash
# Silberwacht: Weltwächter – schaltet die Website in den Wartungsmodus, sobald der worldserver weg ist, und nennt den Grund.
#
# Prüft alle 5 s, ob die Welt erreichbar ist (Port 8085 des world-Containers). Ist sie weg, ordnet er ein:
#   geplant     Ansage liegt vor (Nachtneustart, Auftrag aus „Neustart-Plan“, von Hand: ansage …) oder der worldserver hat
#               sich sauber beendet (Exit 0/2: .server restart/shutdown, Verwaltung, docker compose stop)
#               → Wartungsmodus mit Grund und „Zurück gegen“ (Ansage oder übliche Startdauer)
#   unerwartet  Absturz (Signal, Speicher voll, Fehlercode ≠ 0/2) → Wartungsmodus „Unerwarteter Ausfall“; steht die Welt
#               danach, startet er sie selbst wieder (db/auth mit, höchstens 5 Versuche). Docker startet sie meist schon selbst.
#   störung     Welt läuft, aber die Datenbank (db: läuft, nicht „unhealthy“) oder die Anmeldung (auth: Port 3724) nicht
#               → Wartungsmodus „Störung“; nach einem Absturz startet er den Dienst selbst (wie oben, sauber beendet nicht).
# Ist die Welt wieder erreichbar, nimmt er seinen Wartungsmodus zurück und merkt sich die Startdauer (für die nächste Schätzung).
# Vorrang haben Sicherung/Rücksprung/Erweiterungswechsel (stand.json ohne "quelle":"welt", Tabula-rasa-Auftrag) und ein von
# Hand gesetzter Wartungsmodus – dann hält er still. Schaltet ein Admin seinen Wartungsmodus ab (sw-wartung.sh aus), bleibt er
# für diesen Ausfall aus. Protokoll: Ausgabe (Datei) und Seite „Neustart-Plan“ der Verwaltung (sw_plan_log).
#
#   werkzeuge/sw-weltwaechter.sh                Dauerschleife (Live: systemd sw-weltwaechter.service, Staging: Dienst „auftraege“)
#   werkzeuge/sw-weltwaechter.sh --einmal       ein Prüfschritt
#   werkzeuge/sw-weltwaechter.sh --status       Zustand anzeigen
#   werkzeuge/sw-weltwaechter.sh ansage [--in <s>] [--aus] [--bis <epoch>] <minuten|-> ["Grund"]
#        Das nächste Herunterfahren ist geplant: in <s> Sekunden (Standard: jetzt), die Welt ist <minuten> weg („-“: übliche
#        Startdauer). --aus: sie bleibt aus, kein automatischer Neustart. --bis: Welt soll zu diesem Zeitpunkt wieder starten.
#        Beispiel vor dem Bauen:  werkzeuge/sw-weltwaechter.sh ansage --aus 30 "Server-Update" && docker compose stop -t 90 world
#   werkzeuge/sw-weltwaechter.sh ansage --weg   Ansage zurücknehmen
#   werkzeuge/sw-weltwaechter.sh --einrichten   systemd-Dienst installieren und starten (sudo, Live)
set -uo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
cd "$REPO"
STATE_DIR="${SW_NEUSTART_DIR:-/srv/sw/nachtneustart}"
NP_AUFTRAEGE="${SW_NULLPUNKT_DIR:-/srv/sw/nullpunkt}/auftraege"
W="${SW_WAECHTER_WARTUNG:-dienste/web/wartung}"   # Test: anderer Ordner, SW_WAECHTER_WELT=<Container>, SW_WAECHTER_TEST=1 (kein DB-Protokoll)
ZUSTAND="$STATE_DIR/weltwaechter.zustand"
ANSAGE="$STATE_DIR/welt-ansage"
DAUERN="$STATE_DIR/welt-startdauer"
TAKT="${SW_WAECHTER_TAKT:-5}"
MAX_VERSUCHE=5
# SW-356: Läuft derselbe Container weiter (kein Neustart, keine Ansage) und antwortet nur der Port nicht (Last beim
# Nachtspuk-Start, .reload ale, Platte), sperrt der Wächter die Website erst nach so vielen Sekunden.
GNADE="${SW_WAECHTER_GNADE:-60}"

log() { printf '%s %s\n' "$(date '+%F %T')" "$*"; }
envwert() { local v="${!1:-}"; [ -n "$v" ] || v="$(sed -n "s/^$1=//p" .env 2>/dev/null | tail -1 | sed -e 's/[[:space:]]*#.*$//' -e "s/^[\"']//" -e "s/[\"']$//")"; printf '%s' "${v:-$2}"; }
# SW-817: Nur Container, die compose selbst angelegt hat (oneoff=False). Das Server-Image trägt die Compose-Labels
# (service=world), darum zählte am 13.12. ein „docker run --rm sw-server:latest“ (gdb) als Welt → Fehlalarm „fährt herunter“.
rolle() { docker ps -a --filter label=com.docker.compose.oneoff=False --filter "label=com.docker.compose.service=$1" --format '{{.Names}}' 2>/dev/null | head -1; }
sql() { local db; db="$(rolle db)"; [ -n "$db" ] || return 1
  docker exec -i "${db}" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 -N -B acore_dashboard' <<<"$1" 2>/dev/null; }
q() { local s="${1//\\/\\\\}"; printf "'%s'" "${s//\'/\'\'}"; }
plog() { local t="Weltwächter: $*"; log "$t"; [ -n "${SW_WAECHTER_TEST:-}" ] && return 0; sql "INSERT INTO sw_plan_log (text) VALUES ($(q "${t:0:500}"))" >/dev/null || true; }
json_text() { python3 -c 'import json,sys; print(json.dumps(sys.argv[1], ensure_ascii=False))' "$1" 2>/dev/null \
  || printf '"%s"' "$(printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g')"; }
schreiben() { [ "$(cat "$1" 2>/dev/null)" = "$2" ] && return 0; printf '%s\n' "$2" > "$1.tmp" && mv "$1.tmp" "$1"; }
ts() { case "$1" in ''|0001-*) echo 0 ;; *) date -d "$1" +%s 2>/dev/null || echo 0 ;; esac; }
uhr() { date -d "@$1" +%H:%M; }
minuten_text() { local m=$(( ($1 + 30) / 60 )); [ "$m" -ge 1 ] && echo "$m min" || echo "$1 s"; }

# ---------------------------------------------------------------- Zustand (key=value, eine Zeile je Wert)
declare -A Z=() A=()
laden() { # <datei> <array>
  local -n ziel=$2; local k v; ziel=()
  [ -f "$1" ] || return 1
  while IFS='=' read -r k v; do [ -n "$k" ] && ziel[$k]="$v"; done < "$1"
}
merken() { local k t=""; for k in "${!Z[@]}"; do t+="$k=${Z[$k]//$'\n'/ }"$'\n'; done; printf '%s' "$t" > "$ZUSTAND.tmp" && mv "$ZUSTAND.tmp" "$ZUSTAND"; }
neu() { Z=([zustand]="$1" [online_ende]="${ENDE:-0}" [online_start]="${START:-0}"); }

# ---------------------------------------------------------------- Welt
lesen() { # setzt DA LAEUFT NEUSTARTET START ENDE CODE OOM POLICY IP
  local z s e
  WELT="${SW_WAECHTER_WELT:-$(rolle world)}"
  z="$( [ -n "$WELT" ] && docker inspect "$WELT" -f '{{.State.Running}}|{{.State.Restarting}}|{{.State.StartedAt}}|{{.State.FinishedAt}}|{{.State.ExitCode}}|{{.State.OOMKilled}}|{{.HostConfig.RestartPolicy.Name}}|{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' 2>/dev/null)"
  if [ -z "$z" ]; then DA=0 LAEUFT=false NEUSTARTET=false START=0 ENDE=0 CODE="" OOM=false POLICY="" IP=""; return; fi
  IFS='|' read -r LAEUFT NEUSTARTET s e CODE OOM POLICY IP <<<"$z"
  DA=1; START="$(ts "$s")"; ENDE="$(ts "$e")"; IP="${IP%% *}"
}
# Exit-Code der letzten Beendigung aus den Docker-Ereignissen: hat Docker die Welt schon wieder gestartet, steht in
# inspect wieder 0 (ein Absturz sähe sonst wie ein sauberer Neustart aus)
exit_holen() {
  local z c
  z="$(timeout 10 docker events --since $(( ENDE - 5 )) --until "$(date +%s)" --filter "container=$WELT" \
        --filter event=die --filter event=oom --format '{{.Action}} {{.Actor.Attributes.exitCode}}' 2>/dev/null)"
  printf '%s\n' "$z" | grep -q '^oom' && OOM=true
  c="$(printf '%s\n' "$z" | awk '$1 == "die" { c = $2 } END { print c }')"
  [ -n "$c" ] && CODE="$c"
}
erreichbar() { [ "$LAEUFT" = true ] && [ -n "$IP" ] && timeout 3 bash -c "exec 3<>/dev/tcp/$IP/8085" 2>/dev/null; }

# ---------------------------------------------------------------- Datenbank und Anmeldung
# Ohne sie kommt niemand ins Spiel, auch wenn die Welt läuft. Datenbank zuerst – ist sie weg, scheitert auch die Anmeldung.
dienst_lesen() { # <rolle> → D_NAME D_LAEUFT D_NEU D_HEALTH D_ENDE D_CODE D_IP; 1 = kein Container
  local z s
  D_NAME="$(rolle "$1")"; D_LAEUFT="" D_NEU="" D_HEALTH="" D_ENDE=0 D_CODE="" D_IP=""
  z="$( [ -n "$D_NAME" ] && docker inspect "$D_NAME" -f '{{.State.Running}}|{{.State.Restarting}}|{{if .State.Health}}{{.State.Health.Status}}{{end}}|{{.State.FinishedAt}}|{{.State.ExitCode}}|{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' 2>/dev/null)"
  [ -n "$z" ] || return 1
  IFS='|' read -r D_LAEUFT D_NEU D_HEALTH s D_CODE D_IP <<<"$z"
  D_ENDE="$(ts "$s")"; D_IP="${D_IP%% *}"
}
dienst_ok() { # <rolle>: läuft, nicht „unhealthy“, Anmeldung nimmt Verbindungen an
  dienst_lesen "$1" || return 1
  [ "$D_LAEUFT" = true ] && [ "$D_HEALTH" != unhealthy ] || return 1
  case "$1" in
    auth) [ -n "$D_IP" ] && timeout 3 bash -c "exec 3<>/dev/tcp/$D_IP/3724" 2>/dev/null ;;
    *) return 0 ;;
  esac
}
DIENSTE="${SW_WAECHTER_DIENSTE-db auth}"   # Test: SW_WAECHTER_DIENSTE="" prüft nur die Welt
dienste_pruefen() { # setzt STOERUNG (Grund, leer = alles gut) und STOER_ROLLE
  local r; STOERUNG="" STOER_ROLLE=""
  for r in $DIENSTE; do
    dienst_ok "$r" && continue
    STOER_ROLLE=$r
    case "$r" in
      db)   STOERUNG="Die Datenbank des Spiels antwortet nicht" ;;
      auth) STOERUNG="Die Anmeldung am Spiel ist gestört" ;;
      *)    STOERUNG="Ein Spieldienst ($r) ist gestört" ;;
    esac
    return 1
  done
}

startdauer() { # Median der letzten Startdauern (s), sonst SW_WELT_STARTDAUER bzw. 4 min
  local d; d="$(tail -5 "$DAUERN" 2>/dev/null | sort -n | awk '{a[NR]=$1} END {if (NR) print a[int((NR+1)/2)]}')"
  echo "${d:-$(envwert SW_WELT_STARTDAUER 240)}"
}

# Exit des worldservers deuten: setzt BOES (1 = unerwartet) und TEXT
exit_deuten() {
  BOES=1
  if [ "$OOM" = true ]; then TEXT="Der Weltserver hatte keinen Arbeitsspeicher mehr"; return; fi
  case "$CODE" in
    0|2|143) BOES=0; TEXT="" ;;                                   # sauber beendet (restart = 2, SIGTERM)
    137) TEXT="Der Weltserver wurde hart beendet" ;;
    139) TEXT="Der Weltserver ist abgestürzt (Speicherzugriffsfehler)" ;;
    134) TEXT="Der Weltserver ist abgestürzt (interner Fehler)" ;;
    1)   TEXT="Der Weltserver hat sich mit einem Fehler beendet" ;;
    *)   TEXT="Der Weltserver hat sich unerwartet beendet (Code ${CODE:-?})" ;;
  esac
}

# ---------------------------------------------------------------- Vorrang anderer
eigen() { grep -q '"quelle":"welt"' "$1" 2>/dev/null; }
np_beschaeftigt() { # Tabula rasa mit Anhalten der Welt (eine Sicherung „laufend“ hält nichts an)
  local f
  for f in "$NP_AUFTRAEGE"/*.auftrag "$NP_AUFTRAEGE"/*.laeuft; do
    [ -f "$f" ] && ! grep -q '^optionen=.*laufend' "$f" 2>/dev/null && return 0
  done
  return 1
}
skript_laeuft() { # läuft gerade eine Sicherung, ein Wechsel, eine Stunde Null oder Tabula rasa?
  pgrep -f 'sw-(nullpunkt|erweiterung|stunde-null|tabularasa)\.sh' >/dev/null 2>&1
}
# Eine fremde stand.json ohne laufendes Skript, deren „bis“ über 10 min (ohne „bis“: „seit“ über 3 h) zurückliegt, ist
# liegen geblieben – z. B. „sw-nullpunkt.sh sichern --stehen-lassen“ (21.11.2026: Sicherung vor dem Prolog-Schnitt). Sie
# hielt den Wächter stumm, ein späterer Neustart lief ohne Wartungsseite. Solche Reste räumt er weg.
fremd_veraltet() {
  local f="$W/stand.json" jetzt bis seit
  [ -f "$f" ] && ! eigen "$f" || return 1
  skript_laeuft && return 1
  np_beschaeftigt && return 1
  jetzt="$(date +%s)"
  bis="$(sed -n 's/.*"bis":\([0-9]*\).*/\1/p' "$f")"; seit="$(sed -n 's/.*"seit":\([0-9]*\).*/\1/p' "$f")"
  if [ -n "$bis" ]; then [ $((bis + 600)) -lt "$jetzt" ]; else [ -n "$seit" ] && [ $((seit + 10800)) -lt "$jetzt" ]; fi
}
fremd() {
  if fremd_veraltet; then
    plog "Liegen gebliebene Wartungsanzeige entfernt ($(cat "$W/stand.json" 2>/dev/null | tr -d '\n' | cut -c1-120))."
    rm -f "$W/stand.json"
  fi
  { [ -f "$W/stand.json" ] && ! eigen "$W/stand.json"; } && return 0
  { [ -f "$W/modus.json" ] && ! eigen "$W/modus.json"; } && return 0
  np_beschaeftigt
}

# ---------------------------------------------------------------- Wartungsseite
wartung_setzen() {
  local bis="" lage="${Z[lage]:-}" b=""
  [ -n "${Z[bis]:-}" ] && bis=",\"bis\":${Z[bis]}"
  schreiben "$W/stand.json" "{\"art\":\"${Z[art]}\",\"ziel\":\"\",\"seit\":${Z[seit]}${bis},\"grund\":$(json_text "${Z[grund]}"),\"lage\":$(json_text "$lage"),\"quelle\":\"welt\"}"
  schreiben "$W/modus.json" "{\"seit\":${Z[seit]}${bis},\"quelle\":\"welt\"}"
  [ "${Z[aktiv]:-0}" = 1 ] || { b="${Z[bis]:+, zurück gegen $(uhr "${Z[bis]}")}"; plog "Wartungsmodus an – ${Z[grund]}${b}."; }
  Z[aktiv]=1
}
wartung_weg() {
  eigen "$W/stand.json" && rm -f "$W/stand.json"
  eigen "$W/modus.json" && rm -f "$W/modus.json"
  Z[aktiv]=0
}

# ---------------------------------------------------------------- Ansage
ansage_faellig() { # angesagter Zeitpunkt steht bevor oder ist eben vorbei (ohne die Ansage zu verbrauchen)
  local -A a=(); local k v jetzt; jetzt=$(date +%s)
  [ -f "$ANSAGE" ] || return 1
  while IFS='=' read -r k v; do [ -n "$k" ] && a[$k]="$v"; done < "$ANSAGE"
  [ "$jetzt" -ge $(( ${a[ab]:-0} - 600 )) ] && [ "$jetzt" -le $(( ${a[ab]:-0} + 1800 )) ]
}
# SW-356: nur ein Aussetzer? Container läuft seit demselben Start weiter, keine Ansage, noch keine GNADE Sekunden stumm
aussetzer() {
  [ "$WELT_OK" = 0 ] && [ "$LAEUFT" = true ] && [ "$START" -le "${Z[online_start]:-0}" ] && ! ansage_faellig \
    && [ $(( $1 - ${Z[fehl_seit]:-$1} )) -lt "$GNADE" ]
}

ansage_uebernehmen() { # liegt eine gültige Ansage vor, gilt dieser Ausfall als geplant
  laden "$ANSAGE" A || return 1
  local jetzt; jetzt=$(date +%s)
  if [ "$jetzt" -gt $(( ${A[ab]:-0} + 1800 )) ]; then rm -f "$ANSAGE"; log "Alte Ansage verworfen (${A[grund]:-})."; return 1; fi
  [ "$jetzt" -ge $(( ${A[ab]:-0} - 600 )) ] || return 1            # gilt erst kurz vor dem angesagten Zeitpunkt
  Z[geplant]=1; Z[aus]="${A[aus]:-0}"; Z[grund]="${A[grund]:-Geplanter Neustart}"
  Z[dauer]="${A[dauer]:-}"; Z[bis_fest]="${A[bis]:-}"
  rm -f "$ANSAGE"
  return 0
}

# ---------------------------------------------------------------- Neustartversuche nach Absturz
abhaengige_starten() {
  local r c
  for r in db auth; do
    c="$(rolle "$r")"
    [ -n "$c" ] && [ "$(docker inspect "$c" -f '{{.State.Running}}' 2>/dev/null)" != true ] \
      && { docker start "$c" >/dev/null 2>&1 && plog "$r war aus – gestartet." || plog "$r ließ sich nicht starten."; }
  done
}
neu_starten() {
  local jetzt; jetzt=$(date +%s)
  [ "$DA" = 1 ] && [ "$LAEUFT" != true ] && [ "$NEUSTARTET" != true ] || return 0
  [ $(( jetzt - ENDE )) -ge 20 ] && [ "$jetzt" -ge "${Z[naechster]:-0}" ] || return 0   # Docker zuerst lassen
  local n=$(( ${Z[versuche]:-0} + 1 ))
  if [ "$n" -gt "$MAX_VERSUCHE" ]; then
    [ "${Z[aufgegeben]:-0}" = 1 ] || plog "Welt nach $MAX_VERSUCHE Versuchen nicht wieder hochgekommen – bitte von Hand nachsehen."
    Z[aufgegeben]=1; return 0
  fi
  Z[versuche]=$n; Z[naechster]=$(( jetzt + 60 * n ))
  abhaengige_starten
  docker update --restart=unless-stopped "$WELT" >/dev/null 2>&1
  if docker start "$WELT" >/dev/null 2>&1; then plog "Welt stand nach dem Absturz – Neustart, Versuch $n/$MAX_VERSUCHE."
  else plog "Neustart der Welt fehlgeschlagen (Versuch $n/$MAX_VERSUCHE)."; fi
  lesen
}
dienst_starten() { # gestörte Datenbank/Anmeldung nach einem Absturz selbst starten, wenn Docker es nicht tut
  local jetzt n; jetzt=$(date +%s)
  dienst_lesen "$STOER_ROLLE" || return 0
  [ "$D_LAEUFT" != true ] && [ "$D_NEU" != true ] || return 0
  case "$D_CODE" in 0|143) return 0 ;; esac                                       # sauber beendet: gewollt
  [ $(( jetzt - D_ENDE )) -ge 20 ] && [ "$jetzt" -ge "${Z[naechster]:-0}" ] || return 0
  n=$(( ${Z[versuche]:-0} + 1 ))
  if [ "$n" -gt "$MAX_VERSUCHE" ]; then
    [ "${Z[aufgegeben]:-0}" = 1 ] || plog "$STOER_ROLLE nach $MAX_VERSUCHE Versuchen nicht wieder hochgekommen – bitte von Hand nachsehen."
    Z[aufgegeben]=1; return 0
  fi
  Z[versuche]=$n; Z[naechster]=$(( jetzt + 60 * n ))
  if docker start "$D_NAME" >/dev/null 2>&1; then plog "$STOER_ROLLE stand nach einem Absturz (Exit $D_CODE) – gestartet, Versuch $n/$MAX_VERSUCHE."
  else plog "Start von $STOER_ROLLE fehlgeschlagen (Versuch $n/$MAX_VERSUCHE)."; fi
}

# ---------------------------------------------------------------- ein Prüfschritt
ausfall_beginnt() {
  local ende="${Z[online_ende]:-0}" start="${Z[online_start]:-0}"
  Z=([zustand]=weg [seit]=$(date +%s) [online_ende]="$ende" [online_start]="$start" [ende_gesehen]="$ende" [versuche]=0 [abstuerze]=0)
  ansage_uebernehmen || true
}

ausfall() {
  local jetzt sd b; jetzt=$(date +%s)
  # neue Beendigung des worldservers seit dem letzten Blick?
  if [ "$DA" = 1 ] && [ "$ENDE" -gt "${Z[ende_gesehen]:-0}" ]; then
    Z[ende_gesehen]=$ENDE
    exit_holen
    exit_deuten
    # angesagt und hart beendet (z. B. docker compose stop -t 90 lief ab): erwartet, kein Absturz. SW-817: ebenso ein
    # Absturz beim Herunterfahren (139/134 nach „Halting process…“, Staging 13.12. 13:32) – sonst startet der Wächter die
    # Welt trotz „ansage --aus“ mitten im Bau wieder.
    if [ "${Z[geplant]:-0}" = 1 ] && [ "$OOM" != true ]; then
      case "$CODE" in
        137) BOES=0 ;;
        139|134) BOES=0; log "Angesagtes Herunterfahren endete mit Exit $CODE (Absturz beim Beenden) – gilt als geplant." ;;
      esac
    fi
    if [ "$BOES" = 1 ]; then
      Z[abstuerze]=$(( ${Z[abstuerze]:-0} + 1 ))
      [ "${Z[art]:-}" = absturz ] || plog "Unerwarteter Ausfall: $TEXT (Exit ${CODE}${OOM:+, OOM $OOM})."
      Z[art]=absturz; Z[grund]="$TEXT"
    elif [ -z "${Z[art]:-}" ] && [ "${Z[geplant]:-0}" != 1 ]; then
      log "Welt hat sich sauber beendet (Exit $CODE) ohne Ansage – gilt als gewollt (Spielleitung, Verwaltung oder docker stop)."
    fi
  fi
  # Ansage während des Ausfalls (z. B. „bleibt aus“ nach einem Absturz): gilt ab jetzt
  if [ -f "$ANSAGE" ] && ansage_uebernehmen; then
    log "Ansage übernommen: ${Z[grund]}."
    [ "${Z[aus]:-0}" = 1 ] && Z[art]=""
  fi

  # Art bestimmen (ein Absturz bleibt ein Absturz bis die Welt wieder da ist). Läuft die Welt, fehlt Datenbank oder Anmeldung:
  # Störung – außer der Ausfall war angesagt (dann startet die Anmeldung meist nur mit neu).
  if [ "$WELT_OK" = 1 ]; then
    if [ "${Z[geplant]:-0}" = 1 ]; then
      { [ -n "${Z[art]:-}" ] && [ "${Z[art]}" != absturz ]; } || Z[art]=$([ "${Z[aus]:-0}" = 1 ] && echo wartung || echo neustart)
    else
      [ "${Z[art]:-}" = stoerung ] || { Z[versuche]=0; Z[naechster]=0; Z[aufgegeben]=0; }
      Z[art]=stoerung; Z[grund]="$STOERUNG"
    fi
  elif [ "${Z[art]:-}" != absturz ]; then
    if [ "${Z[geplant]:-0}" = 1 ]; then
      Z[art]=$([ "${Z[aus]:-0}" = 1 ] && echo wartung || echo neustart)
    elif [ "${Z[ende_gesehen]}" -gt "${Z[online_ende]:-0}" ]; then   # sauber beendet ohne Ansage
      if [ "$LAEUFT" = true ] || [ "$NEUSTARTET" = true ]; then Z[art]=neustart; Z[grund]="Neustart durch die Spielleitung"
      else Z[art]=wartung; Z[grund]="Wartungsarbeiten am Server"; fi
    elif [ "$DA" = 0 ]; then Z[art]=wartung; Z[grund]="Der Weltserver ist abgeschaltet"
    elif [ "$LAEUFT" = true ] && [ "$START" -le "${Z[online_start]:-0}" ]; then   # SW-356: hängt, ohne neu zu starten
      Z[art]=neustart; Z[grund]="${Z[grund]:-Der Weltserver antwortet gerade nicht}"
    else Z[art]=neustart; Z[grund]="${Z[grund]:-Der Weltserver fährt herunter}"; fi
  fi

  # bei Absturz: selbst neu starten, wenn Docker es nicht tut
  [ "${Z[art]}" = absturz ] && neu_starten
  [ "${Z[art]}" = stoerung ] && dienst_starten

  # voraussichtliches Ende
  sd="$(startdauer)"; b=""
  if [ -n "${Z[bis_fest]:-}" ]; then b=$(( Z[bis_fest] + sd ))
  elif [ -n "${Z[dauer]:-}" ]; then b=$(( Z[seit] + Z[dauer] ))
  elif [ "${Z[art]}" = wartung ] || [ "${Z[art]}" = stoerung ]; then b=""
  elif [ "${Z[aufgegeben]:-0}" = 1 ] || [ "${Z[abstuerze]:-0}" -ge 5 ]; then b=""
  elif [ "$LAEUFT" = true ] && [ "$START" -gt "${Z[online_start]:-0}" ]; then b=$(( START + sd ))
  else b=$(( jetzt + sd + 30 )); fi
  [ -n "$b" ] && b=$(( (b + 59) / 60 * 60 ))            # auf die Minute – sonst ändert sich die Datei bei jedem Blick
  Z[bis]="$b"

  # was gerade geschieht (Zeile unter dem Text der Wartungsseite)
  case "${Z[art]}" in
    absturz)
      if [ "${Z[aufgegeben]:-0}" = 1 ]; then Z[lage]="Der automatische Neustart hat nicht geklappt – wir kümmern uns darum …"
      elif [ "${Z[abstuerze]:-0}" -ge 5 ]; then Z[lage]="Der Weltserver stürzt beim Starten immer wieder ab – wir sehen nach …"
      elif [ "$LAEUFT" = true ]; then Z[lage]="Die Welt startet automatisch neu …"
      else Z[lage]="Automatischer Neustart wird versucht …"; fi ;;
    stoerung)
      if [ "${Z[aufgegeben]:-0}" = 1 ]; then Z[lage]="Der automatische Neustart hat nicht geklappt – wir kümmern uns darum …"
      elif [ "$STOER_ROLLE" = db ]; then Z[lage]="Wir bringen die Datenbank wieder in Gang …"
      else Z[lage]="Die Welt läuft – nur das Einloggen klappt gerade nicht. Wir sind dran …"; fi ;;
    neustart) if [ "$LAEUFT" = true ] && [ "$START" -gt "${Z[online_start]:-0}" ]; then Z[lage]="Die Welt fährt wieder hoch …"
              elif [ "$LAEUFT" = true ] && [ "${Z[geplant]:-0}" != 1 ]; then Z[lage]="Die Welt läuft, antwortet aber gerade nicht …"  # SW-356
              else Z[lage]="Die Welt fährt herunter …"; fi ;;
    *) Z[lage]="" ;;
  esac

  # Admin hat den Wartungsmodus abgeschaltet? Dann für diesen Ausfall nicht wieder einschalten
  if [ "${Z[aktiv]:-0}" = 1 ] && [ ! -f "$W/modus.json" ]; then Z[abgeschaltet]=1; Z[aktiv]=0; wartung_weg; plog "Wartungsmodus von Hand beendet – bleibt für diesen Ausfall aus."; fi
  [ "${Z[abgeschaltet]:-0}" = 1 ] || wartung_setzen
}

schritt() {
  laden "$ZUSTAND" Z || true
  lesen
  local zu="${Z[zustand]:-}" jetzt; jetzt=$(date +%s)
  WELT_OK=0; erreichbar && WELT_OK=1
  dienste_pruefen || true

  if [ "$WELT_OK" = 1 ] && [ -z "$STOERUNG" ]; then
    if [ "$zu" = weg ]; then
      [ "$START" -gt "${Z[online_start]:-0}" ] && [ "$START" -ge $(( Z[seit] - 5 )) ] && echo $(( jetzt - START )) >> "$DAUERN"
      if [ "${Z[art]:-}" = stoerung ]; then plog "Störung behoben nach $(minuten_text $(( jetzt - Z[seit] ))) (${Z[grund]:-?}) – Wartungsmodus aus."
      else plog "Welt wieder online nach $(minuten_text $(( jetzt - Z[seit] ))) (${Z[art]:-?}: ${Z[grund]:-?}) – Wartungsmodus aus."; fi
      wartung_weg
    fi
    [ "$zu" = online ] || [ "$zu" = weg ] || log "Welt erreichbar."
    neu online
    # alte Ansage, deren Zeitpunkt längst vorbei ist, aufräumen
    laden "$ANSAGE" A && [ "$jetzt" -gt $(( ${A[ab]:-0} + 1800 )) ] && rm -f "$ANSAGE"
    merken; return
  fi

  if fremd; then
    if [ "$zu" != fremd ]; then
      [ "$zu" = weg ] && { wartung_weg; plog "Sicherung/Wechsel/Wartung von Hand übernimmt – Weltwächter hält still."; }
      neu fremd
    fi
    merken; return
  fi

  # Welt läuft, aber Datenbank/Anmeldung nicht: zählen wie aus „online“ heraus (auch direkt nach dem Wächter-Start)
  if [ "$WELT_OK" = 1 ] && [ "$zu" != online ] && [ "$zu" != weg ]; then neu online; zu=online; fi

  case "$zu" in
    online)
      # zwei Fehlversuche hintereinander, damit ein Aussetzer nicht gleich die Website sperrt; läuft der Container einfach
      # weiter, wartet er bis GNADE Sekunden (SW-356)
      Z[fehl]=$(( ${Z[fehl]:-0} + 1 )); Z[fehl_seit]="${Z[fehl_seit]:-$jetzt}"
      if [ "${Z[fehl]}" -ge 2 ] && aussetzer "$jetzt"; then
        [ "${Z[fehl]}" = 2 ] && log "Welt antwortet nicht, Container läuft weiter – warte bis ${GNADE} s (Aussetzer?)."
      elif [ "${Z[fehl]}" -ge 2 ]; then
        ausfall_beginnt
        if [ "$WELT_OK" = 1 ]; then log "Welt läuft, aber: $STOERUNG."; else log "Welt nicht erreichbar."; fi
        ausfall
      fi ;;
    weg) ausfall ;;
    *)
      # Erster Blick (Wächter gerade gestartet) oder eben noch Sicherung/Wechsel: Welt startet vermutlich gerade.
      # Still bleiben, bis sie sich erneut beendet.
      if [ "$zu" != still ]; then neu still; log "Welt nicht erreichbar – warte (Start nach Wächter-Start, Sicherung oder Wechsel)."; fi
      if [ "$DA" = 1 ] && [ "$ENDE" -gt "${Z[online_ende]:-0}" ]; then ausfall_beginnt; ausfall; fi ;;
  esac
  merken
}

# ---------------------------------------------------------------- Befehle
ansage() {
  local in=0 aus=0 bis="" min grund jetzt
  if [ "${1:-}" = --weg ]; then rm -f "$ANSAGE"; echo "Ansage zurückgenommen."; return 0; fi
  while [ $# -gt 0 ]; do
    case "$1" in
      --in) in="${2:-}"; shift 2 ;;
      --aus) aus=1; shift ;;
      --bis) bis="${2:-}"; shift 2 ;;
      *) break ;;
    esac
  done
  min="${1:-}"; grund="${2:-}"
  [[ "$in" =~ ^[0-9]+$ ]] && { [ "$min" = - ] || [[ "$min" =~ ^[0-9]+$ ]]; } && { [ -z "$bis" ] || [[ "$bis" =~ ^[0-9]+$ ]]; } \
    || { echo "Aufruf: $0 ansage [--in <s>] [--aus] [--bis <epoch>] <minuten|-> [\"Grund\"]" >&2; return 2; }
  jetzt=$(date +%s); grund="${grund//$'\n'/ }"
  # SW-318: kein Neustart mitten im Wochenturnier (29.11.: beide Halbfinals mussten neu angesetzt werden)
  if [ "${SW_TURNIER_EGAL:-}" != 1 ]; then
    local n erst letzt von=$(( jetzt + in - 3600 )) bis_t=$(( jetzt + in + $([ "$min" = - ] && echo 7200 || echo $(( min * 60 ))) + 600 )) kaempfe
    kaempfe="$(sql "SELECT COUNT(*), FROM_UNIXTIME(MIN(s.geplant),'%H:%i'), FROM_UNIXTIME(MAX(s.geplant),'%H:%i')
      FROM acore_characters.sw_turnier_spiel s JOIN acore_characters.sw_turnier t ON t.id = s.turnier
      WHERE t.status IN ('quali','haupt') AND t.test = 0 AND s.status NOT IN ('beendet','kampflos','freilos','leer')
        AND (s.status = 'laeuft' OR s.geplant BETWEEN $von AND $bis_t)" || true)"
    if [ -n "$kaempfe" ] && [ "${kaempfe%%$'\t'*}" != 0 ]; then
      IFS=$'\t' read -r n erst letzt <<<"$kaempfe"
      echo "Nicht angesagt: Das Wochenturnier hat $n Kampf/Kämpfe in diesem Zeitraum ($erst–$letzt Uhr). Nach dem Turnier neu starten oder mit SW_TURNIER_EGAL=1 bewusst übergehen." >&2
      return 3
    fi
  fi
  mkdir -p "$STATE_DIR"
  printf 'ab=%s\ndauer=%s\nbis=%s\naus=%s\ngrund=%s\ngesetzt=%s\n' $(( jetzt + in )) "$([ "$min" = - ] || echo $(( min * 60 )))" \
    "$bis" "$aus" "${grund:0:200}" "$jetzt" > "$ANSAGE.tmp" && mv "$ANSAGE.tmp" "$ANSAGE"
  echo "Angesagt: Welt geht um $(uhr $(( jetzt + in ))) Uhr runter$([ "$aus" = 1 ] && echo ' und bleibt aus')$([ "$min" != - ] && echo ", ca. $min min")${grund:+ – $grund}."
}

status() {
  laden "$ZUSTAND" Z || true; lesen
  echo "Welt: $( [ "$DA" = 1 ] && echo "$WELT, läuft=$LAEUFT, startet neu=$NEUSTARTET, Policy $POLICY, letzter Exit ${CODE:-?} (OOM $OOM)" || echo 'kein Container')"
  echo "Erreichbar: $(erreichbar && echo ja || echo nein) · übliche Startdauer $(minuten_text "$(startdauer)")"
  dienste_pruefen && echo "Datenbank/Anmeldung: in Ordnung${DIENSTE:+ ($DIENSTE)}" || echo "Datenbank/Anmeldung: $STOERUNG"
  echo "Zustand: $(for k in "${!Z[@]}"; do printf '%s=%s  ' "$k" "${Z[$k]}"; done)"
  laden "$ANSAGE" A && echo "Ansage: $(for k in "${!A[@]}"; do printf '%s=%s  ' "$k" "${A[$k]}"; done)"
  echo "Wartungsseite: $(cat "$W/stand.json" 2>/dev/null || echo '–')"
}

einrichten() {
  local src="$REPO/docker/systemd"
  sudo install -m 644 "$src/sw-weltwaechter.service" /etc/systemd/system/
  sudo install -d -o "$(id -un)" -g "$(id -gn)" "$STATE_DIR"
  sudo systemctl daemon-reload
  sudo systemctl enable --now sw-weltwaechter.service
  systemctl status sw-weltwaechter.service --no-pager | head -5
}

case "${1:-}" in
  ansage) shift; ansage "$@"; exit $? ;;
  --status) status; exit 0 ;;
  --einrichten) einrichten; exit 0 ;;
  --einmal|"") ;;
  *) sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac

mkdir -p "$STATE_DIR"
exec 9>"$STATE_DIR/.weltwaechter.lock"
flock -n 9 || { [ "${1:-}" = --einmal ] && echo "Weltwächter läuft schon (Schleife) – kein zweiter Schritt." >&2; exit 0; }
if [ "${1:-}" = --einmal ]; then schritt; exit 0; fi
log "Weltwächter gestartet (alle ${TAKT} s, Zustand $ZUSTAND)."
selbst="$(stat -c %Y "$0" 2>/dev/null)"
while :; do
  schritt; sleep "$TAKT"
  # Skript geändert (git pull, Übertrag)? Neu starten, damit der neue Stand gilt – der Zustand liegt in der Datei
  [ "$(stat -c %Y "$0" 2>/dev/null)" = "$selbst" ] || { log "Skript geändert – lade neu."; exec 9>&-; exec "$0"; }
done
