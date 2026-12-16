#!/usr/bin/env bash
# Tabula rasa – Auftragsläufer: führt Aufträge der Website (wp-admin → Neue Funktionen → Tabula rasa) auf dem VM-Host aus.
#
# Die Website kann keine Container anhalten oder Datenbanken einspielen – sie legt nur eine Datei ab:
#   <ablage>/auftraege/<id>.auftrag      (Zeilen befehl=…, name=…, optionen=…, nutzer=…)
# systemd (sw-tabularasa.path) sieht die Datei und startet dieses Skript als Benutzer wow. Es führt genau einen der
# erlaubten Befehle aus (keine freien Kommandos!) und schreibt daneben:
#   <id>.status   zustand=laeuft|fertig|fehler, begonnen=, beendet=        <id>.log   Ausgabe des Skripts
#   <id>.fortschritt  Schritte (Zeit<TAB>Text, aus den log-Zeilen der Skripte), <id>.fortschritt.detail  Zwischenstand
#   liste         alle Nullpunkte (Tab-getrennt), Kopf: #stand=, #frei=   – die Website zeigt das an
# Der Ordner auftraege ist als /srv/nullpunkt-auftraege in sw-cms eingehängt (compose.yaml); mehr sieht die
# Website nicht (keine Dumps, keine .env-Kopien).
#
#   werkzeuge/sw-tabularasa.sh                 wartende Aufträge abarbeiten (macht systemd)
#   werkzeuge/sw-tabularasa.sh installieren    Ordner anlegen, systemd-Einheiten (docker/systemd/sw-tabularasa.*) einrichten
#   werkzeuge/sw-tabularasa.sh liste           Liste neu schreiben
#
# Befehle/Optionen (optionen = Wörter, durch Leerzeichen getrennt; alles Unbekannte wird ignoriert):
#   sichern <name>     [laufend]                      sw-nullpunkt.sh sichern
#   zurueck <name>     [ohne-welt] [ohne-volumes]     sw-nullpunkt.sh zurueck --ja
#   loeschen <name>                                   sw-nullpunkt.sh loeschen --ja
#   stunde-null <name> [chars-behalten] [logs-behalten] [nur-pool] [spieler-zuruecksetzen] [ehrenhalle-zuruecksetzen] [arbeitsbrett-zuruecksetzen] [phase<ziel>]  sw-stunde-null.sh komplett --ja --name=<name>
#                      phase<ziel>: Neubeginn auf einer früheren Phase, z. B. phase1_19 (Prolog ab Stufe 1)
#   werkzustand <-> [nullpunkte-loeschen] [nur-pool] [phase<ziel>] [spieladmin-<konto>] [wpadmin-<nutzer>]
#                     sw-stunde-null.sh werkzustand --ja --bedenkzeit=600 (SW-498/507). Nur mit gültiger Zeile signatur=
#                     (HMAC-SHA256 über „id|befehl|optionen|nutzer“ mit JWT_SECRET des dashboard-Containers) – die schreibt
#                     allein die Verwaltung (Freischalten, Passwort, Realm-Name). Abbruch in der Bedenkzeit: <id>.abbruch
#   einrichtung       (Zeilen code=, nutzer=<Admin-Konto>)   sw-stunde-null.sh einrichtung-abschliessen (SW-2): vom
#                     Einrichtungsassistenten der Website nach „Fertig“. Gültig nur mit dem Code, den der Werkzustand auf dem
#                     Host abgelegt hat (<ablage>/einrichtung/code) – die Website kennt nur seine Prüfsumme. Einstellungen
#                     (Realm, Adresse, Typ, Zeitalter, Wechselplan) in <id>.einstellungen daneben.
#   karten                                            sw-stunde-null.sh karten
#   liste                                             nur die Liste neu schreiben
#   erweiterung-pruefen <ziel>                        sw-erweiterung.sh pruefen (ändert nichts)
#   erweiterung-wechseln <ziel> [countdown<n>] [vorhut<n>] [ohne-vorhut] [konten<n>]   sw-erweiterung.sh wechseln --ja
#   erweiterung-sichern <vor-ereignisse-…> [countdown<n>]  sw-erweiterung.sh sichern-vorher (vor allen Ereignissen)
#   erweiterung-zurueck <vor-…|werkzustand-…>         sw-erweiterung.sh zurueck --ja
#   erweiterung-stand                                 sw-erweiterung.sh stand
#   wartung-an <minuten>  (Zeile grund=… optional)    sw-wartung.sh an – Besucher sehen die Wartungsseite, Admins/GMs nicht
#   wartung-aus                                       sw-wartung.sh aus (startet ein angehaltenes CMS wieder)
#   cms-stopp | cms-start | cms-neustart              sw-wartung.sh cms … (WordPress anhalten/starten)
set -euo pipefail
cd "$(dirname "$0")/.."
repo="$(pwd)"
ablage="${SW_NULLPUNKT_DIR:-$(cd .. && pwd)/nullpunkt}"
dir="$ablage/auftraege"
die() { echo "[x] $*" >&2; exit 1; }
log() { echo "==> $*"; }
umask 002   # Status/Log/Liste gruppenschreibbar, für alle lesbar (die Website liest als www-data)
shopt -s nullglob

mf() { sed -n "s/^$2=//p" "$1/MANIFEST" 2>/dev/null | head -1; }

liste_schreiben() {
  local tmp="$dir/liste.tmp" n
  {
    echo "#stand=$(date -Is)"
    echo "#frei=$(df -h --output=avail "$ablage" 2>/dev/null | tail -1 | tr -d ' ')"
    for n in "$ablage"/*/; do
      n="${n%/}"
      [ -f "$n/MANIFEST" ] || continue
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(basename "$n")" "$(du -sh "$n" 2>/dev/null | cut -f1)" \
        "$(mf "$n" erstellt)" "$(mf "$n" accounts)" "$(mf "$n" chars)" "$(mf "$n" git)" "$(mf "$n" laufend)"
    done
  } > "$tmp"
  mv "$tmp" "$dir/liste"
}

hat_opt() { [[ " $optionen " == *" $1 "* ]]; }
# Signatur eines Werkzustand-Auftrags prüfen (SW-507): Schlüssel aus dem laufenden dashboard-Container, nicht aus .env
signatur_ok() {
  local k c
  [ -n "$signatur" ] || return 1
  c="$(docker compose ps -q dashboard 2>/dev/null | head -1)"; [ -n "$c" ] || return 1
  k="$(docker exec "$c" printenv JWT_SECRET 2>/dev/null)"; [ "${#k}" -ge 16 ] || return 1
  [ "$(SW_K="$k" SW_M="$id|$befehl|$optionen_roh|$nutzer" python3 -c 'import hmac,hashlib,os; print(hmac.new(os.environ["SW_K"].encode(), os.environ["SW_M"].encode(), hashlib.sha256).hexdigest())')" = "$signatur" ]
}
opt_wert() { local w; for w in $optionen; do [[ "$w" =~ ^$1-([a-z0-9._@-]+)$ ]] && { echo "${BASH_REMATCH[1]}"; return 0; }; done; return 0; }
opt_phase() { local w; for w in $optionen; do [[ "$w" =~ ^phase([0-9_]+)$ ]] && { echo "--phase=${BASH_REMATCH[1]}"; return 0; }; done; return 0; }

ausfuehren() {  # schreibt nach stdout/stderr (wird ins Log geleitet)
  case "$befehl" in
    liste) echo "Liste aktualisiert." ;;
    sichern)
      [ -n "$name" ] || die "Name fehlt."
      werkzeuge/sw-nullpunkt.sh sichern "$name" $(hat_opt laufend && echo --laufend) ;;
    zurueck)
      [ -n "$name" ] || die "Name fehlt."
      werkzeuge/sw-nullpunkt.sh zurueck "$name" --ja $(hat_opt ohne-welt && echo --ohne-welt) $(hat_opt ohne-volumes && echo --ohne-volumes) ;;
    loeschen)
      [ -n "$name" ] || die "Name fehlt."
      werkzeuge/sw-nullpunkt.sh loeschen "$name" --ja ;;
    stunde-null)
      werkzeuge/sw-stunde-null.sh komplett --ja "--name=${name:-stunde-null}" \
        $(hat_opt chars-behalten && echo --chars-behalten) $(hat_opt logs-behalten && echo --logs-behalten) \
        $(hat_opt nur-pool && echo --nur-pool) $(hat_opt spieler-zuruecksetzen && echo --spieler-zuruecksetzen) \
        $(hat_opt ehrenhalle-zuruecksetzen && echo --ehrenhalle-zuruecksetzen) \
        $(hat_opt arbeitsbrett-zuruecksetzen && echo --arbeitsbrett-zuruecksetzen) $(opt_phase) ;;
    werkzustand)
      signatur_ok || { echo "[x] Werkzustand abgelehnt: Signatur fehlt oder passt nicht – auslösen nur in der Verwaltung → Sicherungen." >&2; return 1; }
      werkzeuge/sw-stunde-null.sh werkzustand --ja --bedenkzeit=600 "--abbruch-datei=$dir/$id.abbruch" "--von=$nutzer" \
        $(hat_opt nullpunkte-loeschen && echo --nullpunkte-loeschen) \
        $(hat_opt nur-pool && echo --nur-pool) $(opt_phase) \
        $([ -n "$(opt_wert spieladmin)" ] && echo "--admin=$(opt_wert spieladmin)") \
        $([ -n "$(opt_wert wpadmin)" ] && echo "--wp-admin=$(opt_wert wpadmin)") ;;
    einrichtung)
      # Einstellungen des Assistenten liegen daneben (<id>.einstellungen, k=v) – geprüft wird im Host-Skript (dienste/verwalter/einrichtung.py)
      werkzeuge/sw-stunde-null.sh einrichtung-abschliessen "--code=$code" "--admin=$nutzer" "--einstellungen=$dir/$id.einstellungen" ;;
    karten)
      werkzeuge/sw-stunde-null.sh karten ;;
    erweiterung-stand)
      werkzeuge/sw-erweiterung.sh stand ;;
    erweiterung-pruefen)
      [ -n "$name" ] || die "Ziel fehlt."
      werkzeuge/sw-erweiterung.sh pruefen "$name" ;;
    erweiterung-wechseln)
      [ -n "$name" ] || die "Ziel fehlt."
      # SW-2: Im Einrichtungsassistenten „Zeitalter bleibt fest“ gewählt – Wechsel erst nach Löschen der Datei
      [ ! -f "$ablage/zeitalter-fest" ] || die "Das Zeitalter ist fest eingestellt (Einrichtung). Freigeben: $ablage/zeitalter-fest löschen."
      local o extra=()
      for o in $optionen; do
        case "$o" in
          countdown[0-9]*) extra+=("--countdown=${o#countdown}") ;;
          vorhut[0-9]*) extra+=("--vorhut=${o#vorhut}") ;;
          ohne-vorhut) extra+=(--ohne-vorhut) ;;
          konten[0-9]*) extra+=("--bot-konten=${o#konten}") ;;
        esac
      done
      werkzeuge/sw-erweiterung.sh wechseln "$name" --ja "${extra[@]}" ;;
    erweiterung-sichern)
      [[ "$name" == vor-* ]] || die "Name muss mit vor- beginnen."
      local cd=5 o2
      for o2 in $optionen; do case "$o2" in countdown[0-9]*) cd="${o2#countdown}" ;; esac; done
      werkzeuge/sw-erweiterung.sh sichern-vorher "$name" "--countdown=$cd" ;;
    erweiterung-zurueck)
      [[ "$name" == vor-* || "$name" == werkzustand-* ]] || die "Nur vor-…- und werkzustand-…-Sicherungen."   # werkzustand-*: SW-733
      werkzeuge/sw-erweiterung.sh zurueck "$name" --ja ;;
    wartung-an)
      [[ "$name" =~ ^[0-9]{1,4}$ ]] || die "Dauer in Minuten fehlt."
      werkzeuge/sw-wartung.sh an "$name" "$grund" ;;
    wartung-aus) werkzeuge/sw-wartung.sh aus ;;
    cms-stopp) werkzeuge/sw-wartung.sh cms stopp ;;
    cms-start) werkzeuge/sw-wartung.sh cms start ;;
    cms-neustart) werkzeuge/sw-wartung.sh cms neustart ;;
    *) die "Unbekannter Befehl: $befehl" ;;
  esac
}

abarbeiten() {
  [ -d "$dir" ] || die "Auftragsordner fehlt: $dir (werkzeuge/sw-tabularasa.sh installieren)"
  exec 9>"$dir/.lock"
  flock -n 9 || exit 0   # läuft schon
  local f id befehl name optionen optionen_roh nutzer grund signatur code status log begonnen rc k v
  for f in "$dir"/*.auftrag; do
    id="$(basename "$f" .auftrag)"
    [[ "$id" =~ ^[A-Za-z0-9._-]+$ ]] || { rm -f -- "$f"; continue; }
    mv -- "$f" "$dir/$id.laeuft" 2>/dev/null || continue
    befehl=""; name=""; optionen=""; nutzer=""; grund=""; signatur=""; code=""
    while IFS='=' read -r k v; do
      case "$k" in befehl) befehl="$v" ;; name) name="$v" ;; optionen) optionen="$v" ;; nutzer) nutzer="$v" ;; grund) grund="$v" ;; signatur) signatur="$v" ;; code) code="$(printf '%s' "$v" | tr -cd 'A-Za-z0-9-' | cut -c1-32)" ;; esac
    done < "$dir/$id.laeuft"
    optionen_roh="$optionen"
    [[ "$name" =~ ^[A-Za-z0-9._-]{0,64}$ ]] || name=""
    optionen="$(echo "$optionen" | tr -c 'a-z0-9_ -' ' ')"
    grund="$(printf '%s' "$grund" | tr -d '\000-\037' | cut -c1-200)"   # freier Satz für die Wartungsseite, ohne Steuerzeichen
    status="$dir/$id.status"; log="$dir/$id.log"; begonnen="$(date -Is)"
    printf 'zustand=laeuft\nbefehl=%s\nname=%s\nnutzer=%s\nbegonnen=%s\n' "$befehl" "$name" "$nutzer" "$begonnen" > "$status"
    echo "[$begonnen] Auftrag $id: $befehl ${name:+„$name“ }${optionen:+($optionen) }von ${nutzer:-?}"
    rc=0
    export SW_FORTSCHRITT="$dir/$id.fortschritt"
    : > "$SW_FORTSCHRITT"
    ausfuehren > "$log" 2>&1 || rc=$?
    rm -f "$SW_FORTSCHRITT.detail"
    printf 'zustand=%s\nbefehl=%s\nname=%s\nnutzer=%s\nbegonnen=%s\nbeendet=%s\nrc=%s\n' \
      "$(case "$rc" in 0) echo fertig ;; 3) echo abgebrochen ;; *) echo fehler ;; esac)" "$befehl" "$name" "$nutzer" "$begonnen" "$(date -Is)" "$rc" > "$status.tmp"
    mv "$status.tmp" "$status"
    rm -f -- "$dir/$id.laeuft" "$dir/$id.abbruch" "$dir/$id.einstellungen"
    echo "[$(date -Is)] Auftrag $id: $([ "$rc" = 0 ] && echo fertig || echo "FEHLER (rc=$rc)")"
    liste_schreiben
  done
  # Alte Status/Logs aufräumen (30 Tage)
  find "$dir" -maxdepth 1 -type f \( -name '*.status' -o -name '*.log' -o -name '*.fortschritt' \) -mtime +30 -delete 2>/dev/null || true
}

installieren() {
  local me; me="$(id -un)"
  [ -d docker/systemd ] || die "docker/systemd fehlt."
  mkdir -p "$dir"
  # 33 = www-data im CMS-Container legt Aufträge an; Gruppe $me (setgid) darf lesen/umbenennen/schreiben
  sudo chown 33:"$(id -gn)" "$dir" && sudo chmod 2775 "$dir"
  local u
  for u in sw-tabularasa.service sw-tabularasa.path; do
    sed "s|/srv/sw/repo|$repo|g; s|/srv/sw/nullpunkt|$ablage|g; s|^User=.*|User=$me|; s|^Group=.*|Group=$(id -gn)|" \
      "docker/systemd/$u" | sudo tee "/etc/systemd/system/$u" >/dev/null
  done
  sudo systemctl daemon-reload
  sudo systemctl enable --now sw-tabularasa.path
  liste_schreiben
  log "Auftragsläufer eingerichtet: $dir (systemd sw-tabularasa.path). Danach: docker compose up -d cms (Einhängepunkt)."
  systemctl status sw-tabularasa.path --no-pager | head -5
}

case "${1:-}" in
  "")            abarbeiten ;;
  installieren)  installieren ;;
  liste)         [ -d "$dir" ] || die "Auftragsordner fehlt: $dir"; liste_schreiben; cat "$dir/liste" ;;
  *) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
