# Gemeinsame Funktionen für entrypoint.sh.
# Wird nach /sw/repo/sw gesourct und biegt dessen Mac-Pfade auf den Container um.

# Pfade/Programme aus sw auf den Container umbiegen
mysql_bin() { echo "/usr/bin/$1"; }
client_cnf() {
  local f=/tmp/client.cnf
  [ -f "$f" ] || ( umask 077
    printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=3306\n' "$SW_DB_USER" "$SW_DB_PASS" "$SW_DB_HOST" > "$f" )
  echo "$f"
}
sql() { mysql --defaults-extra-file="$(client_cnf)" -e "$1"; }

fill_defaults() { # <configs-dir> – Keys, die der Core kennt, die Repack-Configs aber nicht, mit Standardwert ergänzen
  local dir="$1" f d add total=0
  for f in "$dir"/*.conf "$dir"/modules/*.conf; do
    [ -f "$f" ] || continue
    d="$DIST/configs/${f#"$dir"/}.dist"
    [ -f "$d" ] || continue
    add="$(awk '
      function key(s) { sub(/[ \t]*=.*/, "", s); return s }
      NR == FNR { if ($0 ~ /^[A-Za-z][A-Za-z0-9_.]*[ \t]*=/) have[key($0)] = 1; next }
      $0 ~ /^[A-Za-z][A-Za-z0-9_.]*[ \t]*=/ { k = key($0)
        if (k ~ /^(Appender|Logger)\./) next   # Logging bleibt wie konfiguriert, keine neuen Logdateien
        if (!(k in have)) { print; have[k] = 1 } }
    ' "$f" "$d")"
    [ -n "$add" ] || continue
    printf '\n# ---- ergänzt beim Containerstart aus %s (Standardwerte dieses Core-Stands)\n%s\n' "${d##*/}" "$add" >> "$f"
    total=$((total + $(printf '%s\n' "$add" | wc -l)))
  done
  [ "$total" -eq 0 ] || log "Config: $total fehlende Einstellungen mit Standardwerten des Cores ergänzt"
}

wait_db() {
  local i
  for i in $(seq 1 120); do db_ping && return 0; sleep 2; done
  die "Datenbank $SW_DB_HOST antwortet nicht."
}

# ---------------------------------------------------------------------------------------------------------------------
# SW-433 Weltlog: Die Konsole (docker logs) ist das Lagebild, die Dateien in logs/ behalten jede Zeile.
# logs_aufraeumen: alte Stände (Server.log.<Zeit>, Errors.log.<Zeit> …) nach 1 Tag packen, nach 30 Tagen löschen.
logs_aufraeumen() { # <logs-dir>
  local d="$1"
  find "$d" -maxdepth 1 -type f \( -name "*.log.20*" -o -name "*.jsonl.20*" \) ! -name "*.gz" -mtime +0 -exec gzip -q {} \; 2>/dev/null || true
  find "$d" -maxdepth 1 -type f \( -name "*.log.20*" -o -name "*.jsonl.20*" \) -mtime +30 -delete 2>/dev/null || true
}

# weltlog_konsole (SW-433): die Konsole (docker logs) der Welt. Läuft im Hintergrund neben dem worldserver, der selbst nur
# noch FATAL in die Konsole schreibt. Zeichnet Logo + Kopfblock (Zahlen aus der DB) + Vorbereitung (start.log) und folgt
# dann dem kanonischen Weltlog logs/welt.jsonl (weltlog/konsole.pl: Start-Checkliste, Lagebild, Laufbetrieb mit
# Bündeln). SW_KONSOLE_STIL=segmente|schlicht|roh – roh (oder kaputtes konsole.pl) zeigt Server.log unverändert.
weltlog_konsole() { # <logs-dir> [start.log]
  local d="$1" start="${2:-}" f="$1/welt.jsonl" pl=/sw/repo/weltlog/konsole.pl alt neu i
  alt="$(stat -c %i "$f" 2>/dev/null || true)"
  if [ "${SW_KONSOLE_STIL:-}" = roh ] || ! perl -c "$pl" >/dev/null 2>&1; then
    [ "${SW_KONSOLE_STIL:-}" = roh ] || echo "[SW Konsole] $pl lässt sich nicht starten – zeige logs/Server.log unverändert"
    [ -n "$start" ] && [ -s "$start" ] && cat "$start"
    tail -n 0 -F "$d/Server.log" 2>/dev/null
    return 0
  fi
  SW_MYSQL_CNF="$(client_cnf)" perl "$pl" --kopf ${start:+--start "$start"} </dev/null || true
  # neues welt.jsonl abwarten (Flag 16 legt das alte beim Start als welt.jsonl.<Zeit> ab), höchstens 10 min
  for (( i = 0; i < 600; i++ )); do
    neu="$(stat -c %i "$f" 2>/dev/null || true)"
    [ -n "$neu" ] && [ "$neu" != "$alt" ] && break
    sleep 1
  done
  tail -n +1 -F "$f" 2>/dev/null | perl "$pl" || true
}
