#!/usr/bin/env bash
# Erweiterungswechsel – schaltet die Fortschritts-Phase (mod-progression-system) eine Stufe weiter, mit kalter Sicherung davor.
# Gestartet wird es normalerweise von der Website (wp-admin → Verwaltung → Erweiterungswechsel) über den Auftragsläufer
# werkzeuge/sw-tabularasa.sh; von Hand geht es genauso.
#
#   werkzeuge/sw-erweiterung.sh stand                          aktuelle Phase, Höchststufe, mögliche nächste Phasen
#   werkzeuge/sw-erweiterung.sh pruefen <ziel>                 Vorab-Prüfung (ändert nichts)
#   werkzeuge/sw-erweiterung.sh wechseln <ziel> --ja [--countdown=15] [--ohne-vorhut] [--vorhut=120] [--bot-konten=30]
#   werkzeuge/sw-erweiterung.sh sichern-vorher <name> [--countdown=5]   kalte Sicherung VOR allen Ereignissen (Ankündigung,
#                                                            Invasion, Zeitung) – Name vor-ereignisse-<ziel>-<zeit>, Dienste laufen danach weiter
#   werkzeuge/sw-erweiterung.sh zurueck <sicherung> --ja       Rücksprung auf eine vor-…-Sicherung (Phase + alle Daten)
#   werkzeuge/sw-erweiterung.sh rueckweg-merken <nullpunkt>     Phase + Bot-Overrides in einen Nullpunkt legen (Werkzustand, SW-733)
#   werkzeuge/sw-erweiterung.sh neubeginn <ziel> --ja          Neubeginn auf einer FRÜHEREN Phase (z. B. Prolog 1_19) – nur bei
#                                                            angehaltener Welt, gedacht zwischen „sw-stunde-null.sh vorbereiten“
#                                                            und „docker compose up -d“ (Ablauf unten bei neubeginn)
#
# Ablauf „wechseln“ (9 Phasen, Fortschritt für die Website in $SW_FORTSCHRITT):
#   1 Prüfen · 2 Countdown im Spiel · 3 Kalte Sicherung vor-<ziel>-<zeit> (sw-nullpunkt.sh, alle Dienste stehen)
#   4 Phase in .env · 5 Bot-Konten für neue Völker · 6 Konten anheben + Vorhut · 7 Start · 8 Kontrolle · 9 Ansage
# Rückgängig machen lässt sich der Wechsel NUR über die Sicherung: das Fortschritts-Modul spielt beim Start SQL in die
# Welt-DB ein und kann es nicht wieder entfernen. Alles, was die Phase sonst berührt (Stufenbereiche, Arena, Turnier,
# Belagerung, Chat-Themen, Wachen, Client-Intro), leitet sich beim Start aus SW_PHASE ab (sw: setup_phase_extras,
# phase_sql; Caddy: phase.txt/bracket.txt).
set -euo pipefail
cd "$(dirname "$0")/.."
die() { echo "[x] $*" >&2; exit 1; }
fortschritt() { [ -n "${SW_FORTSCHRITT:-}" ] || return 0; printf '%s\t%s\n' "$(date +%H:%M:%S)" "$*" >> "$SW_FORTSCHRITT" 2>/dev/null || true; }
detail() { [ -n "${SW_FORTSCHRITT:-}" ] || return 0; printf '%s\n' "$*" > "$SW_FORTSCHRITT.detail" 2>/dev/null || true; }
log() { echo "==> $*"; fortschritt "$*"; }
warn() { echo "[!] $*" >&2; fortschritt "Hinweis: $*"; }
envval() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -1; }
# Dunkles Portal je Zeitalter (20.11.2026): Der grüne Wirbel steckt im Client. In Classic liefert der Stream
# Data/patch-p.mpq „ruhend“ aus (Portal ohne Wirbel), ab TBC ein Platzhalter-Archiv (HD-Original gilt wieder). Der
# Beschleuniger holt beim Zeitalterwechsel die Updates vor dem Neustart, das neue Portal ist also gleich da.
# Quellen: client/portal/patch-p-{classic,offen}.mpq (Bau: werkzeuge/portal_ruhend/bauen.sh). Stream: SW_STREAM_DIR.
portal_datei() {
  local ph="$1" var src md5 groesse st man
  case "$ph" in 60_*|[1-5]_*|[1-5][0-9]_*|0|off|"") var=classic ;; *) var=offen ;; esac   # Prolog 1_19 … 50_59_2 = Classic
  src="client/portal/patch-p-$var.mpq"
  st="$(envval SW_STREAM_DIR)"; st="${st:-./daten/stream}"; man="$st/updates/manifest.txt"
  [ -f "$src" ] && [ -f "$man" ] || { echo "    Portal-Datei: übersprungen ($src oder $man fehlt)"; return 0; }
  md5="$(md5sum "$src" 2>/dev/null | cut -d' ' -f1)"; [ -n "$md5" ] || md5="$(md5 -q "$src")"
  groesse="$(wc -c < "$src" | tr -d ' ')"
  mkdir -p "$st/updates/obj"; [ -f "$st/updates/obj/$md5" ] || cp "$src" "$st/updates/obj/$md5"
  if grep -q $'^datei=Data/patch-p.mpq\t' "$man"; then
    sed -i.portal-alt "s|^datei=Data/patch-p.mpq\t.*|datei=Data/patch-p.mpq\t$groesse\t$md5|" "$man" && rm -f "$man.portal-alt"
  else
    printf 'datei=Data/patch-p.mpq\t%s\t%s\n' "$groesse" "$md5" >> "$man"
  fi
  echo "    Portal-Datei: Data/patch-p.mpq = $var ($md5)"
}

pass="$(envval SW_DB_PASS)"; pass="${pass:-ascent}"
ablage="${SW_NULLPUNKT_DIR:-$(cd .. && pwd)/nullpunkt}"
verlauf="$ablage/erweiterung-verlauf.tsv"     # Zeit, von, nach, Sicherung, Ergebnis
# Container über compose finden (Live sw-db/silberwald-world, Staging stg-db/stg-world)
db_ctr() { local c; c="$(docker compose ps -a -q db 2>/dev/null | head -1)"; echo "${c:-sw-db}"; }
mysqlc() { docker exec -i -e MYSQL_PWD="$pass" "$(db_ctr)" mysql -uroot "$@"; }
q() { mysqlc -N -B -e "$1" < /dev/null; }   # stdin frei lassen (sonst frisst docker exec -i den Aufrufer)
soap() { sh werkzeuge/soap.sh "$1" 2>/dev/null || true; }
laeuft() { docker compose ps --status running --services 2>/dev/null | grep -qx "$1"; }
# Wartungsseite (Caddy zeigt dienste/web/wartung bei 502): „Die Welt wird auf … vorbereitet“, solange der Wechsel läuft
wartung_datei="dienste/web/wartung/stand.json"
wartung_modus="dienste/web/wartung/modus.json"
wartung_modus_eigen=0
wartung_setzen() {  # <art> <ziel>  – „bis“: die Umstellung dauert etwa 9–12 min
  [ -d "$(dirname "$wartung_datei")" ] || return 0
  local jetzt; jetzt=$(date +%s)
  printf '{"art":"%s","ziel":"%s","seit":%s,"bis":%s}\n' "$1" "$2" "$jetzt" "$((jetzt + 720))" > "$wartung_datei.tmp" 2>/dev/null && mv "$wartung_datei.tmp" "$wartung_datei" || true
  # Wartungsmodus vor die Website (Caddy-Sperre modus.json, 19.11.): Besucher sehen während des ganzen Wechsels die
  # Wartungsseite, auch wenn das CMS läuft (vorher nur bei 502). Admins/GMs kommen wie beim Wartungsmodus weiter durch.
  # Ein schon laufender Wartungsmodus (von Hand) bleibt unangetastet.
  if [ ! -f "$wartung_modus" ]; then
    printf '{"seit":%s,"bis":%s}\n' "$jetzt" "$((jetzt + 720))" > "$wartung_modus.tmp" 2>/dev/null && mv "$wartung_modus.tmp" "$wartung_modus" && wartung_modus_eigen=1 || true
  fi
}
# danach das gültige Zeitalter (aus .env – nach Erfolg das neue, nach Abbruch das alte) für Farben/Bilder der Wartungsseite
realm_gesperrt=0
realm_zu() { q "UPDATE acore_auth.realmlist SET flag = flag | 2" && realm_gesperrt=1 || warn "Realm nicht gesperrt"; }
realm_auf() { [ "$realm_gesperrt" = 1 ] || return 0; q "UPDATE acore_auth.realmlist SET flag = flag & ~2" && realm_gesperrt=0 || warn "Realm nicht freigegeben – realmlist.flag prüfen"; }
wartung_loeschen() {
  realm_auf   # auch bei Abbruch nie einen gesperrten Realm zurücklassen
  rm -f "$wartung_datei"
  [ "$wartung_modus_eigen" = 1 ] && rm -f "$wartung_modus"
  wartung_modus_eigen=0
  local d ph; d="$(dirname "$wartung_datei")"; ph="$(grep -E '^SW_PHASE=' .env 2>/dev/null | tail -1 | cut -d= -f2)"
  [ -d "$d" ] && [ -n "$ph" ] && printf '{"phase":"%s"}\n' "$ph" > "$d/phase.json.tmp" 2>/dev/null && mv "$d/phase.json.tmp" "$d/phase.json" || true
}

# Reihenfolge wie im Modul (src/ProgressionSystem.h); aus dem laufenden Weltcontainer, sonst die bekannte Liste
BRACKETS_FEST="0 1_19 20_29 30_39 40_49 50_59_1 50_59_2 60_1_1 60_1_2 60_2_1 60_2_2 60_3_1 60_3_2 60_3_3 61_64 65_69
  70_1_1 70_1_2 70_2_1 70_2_2 70_2_3 70_3_1 70_3_2 70_4_1 70_4_2 70_5 70_6_1 70_6_2 70_6_3 71_74 75_79
  80_1_1 80_1_2 80_1_3 80_2 80_3 80_4_1 80_4_2"
brackets() {
  local b
  b="$(docker compose exec -T world sh -c "sed -n '/ProgressionBracketsNames/,/};/p' /sw/src/azerothcore/modules/mod-progression-system/src/ProgressionSystem.h" 2>/dev/null | grep -oE '"[0-9_]+"' | tr -d '"' | tr '\n' ' ')"
  echo "${b:-$BRACKETS_FEST}"
}
index() { local n=0 b; for b in $(brackets); do n=$((n + 1)); [ "$b" = "$1" ] && { echo "$n"; return; }; done; echo 0; }
cap() { local a="${1%%_*}" r="${1#*_}"; case "$a" in 60|70|80) echo "$a" ;; *) echo "${r%%_*}" ;; esac; }   # wie ps_cap in sw
erw() { local c; c="$(cap "$1")"; if [ "$c" -le 60 ]; then echo 0; elif [ "$c" -le 70 ]; then echo 1; else echo 2; fi; }
name_erw() { case "$1" in 0) echo Classic ;; 1) echo "The Burning Crusade" ;; *) echo "Wrath of the Lich King" ;; esac; }
# Titel des Kapitels zur Phase aus server/lua_scripts/Wissensdatenbank/Kapitel.lua (phase und titel stehen in einer Zeile) – leer, wenn keins
kapitel_titel() {
  awk -F'"' -v ph="$1" '/phase = "/ && $2 == ph { for (i = 1; i < NF; i++) if ($i ~ /titel = $/) { print $(i + 1); exit } }' \
    server/lua_scripts/Wissensdatenbank/Kapitel.lua 2>/dev/null
}

stand() {
  local ph; ph="$(envval SW_PHASE)"; ph="${ph:-off}"
  echo "phase=$ph"
  echo "stufe=$(cap "$ph")"
  echo "erweiterung=$(name_erw "$(erw "$ph")")"
  local i n=0 b nxt=""; i="$(index "$ph")"
  for b in $(brackets); do n=$((n + 1)); [ "$n" -gt "$i" ] && nxt="$nxt $b"; done
  echo "naechste=${nxt# }"
  echo "frei=$(df -h --output=avail "$ablage" 2>/dev/null | tail -1 | tr -d ' ')"
}

# ------------------------------------------------------------------ prüfen
pruefen() {
  local ziel="${1:-}" ph fehler=0 frei git
  [ -n "$ziel" ] || die "Ziel-Phase fehlt (z. B. 61_64)."
  ph="$(envval SW_PHASE)"; ph="${ph:-off}"
  log "Prüfen: $ph → $ziel"
  [ "$(index "$ziel")" -gt 0 ] || { echo "[x] Unbekannte Phase: $ziel"; fehler=1; }
  [ "$(index "$ziel")" -gt "$(index "$ph")" ] || { echo "[x] $ziel liegt nicht hinter der aktuellen Phase $ph"; fehler=1; }
  frei="$(df -k --output=avail "$ablage" | tail -1)"
  if [ "$frei" -lt 3000000 ]; then echo "[x] Nur $((frei / 1024)) MB frei in $ablage (Sicherung braucht ~0,5 GB, Puffer 3 GB)"; fehler=1
  else echo "    Speicher frei: $((frei / 1024 / 1024)) GB"; fi
  [ -x werkzeuge/sw-nullpunkt.sh ] || { echo "[x] werkzeuge/sw-nullpunkt.sh fehlt"; fehler=1; }
  for d in db world auth web; do laeuft "$d" || { echo "[x] Dienst $d läuft nicht"; fehler=1; }; done
  [ "$(soap 'server info' | grep -c 'AzerothCore\|Players online\|Spieler')" -gt 0 ] && echo "    SOAP antwortet" || warn "SOAP antwortet nicht – Countdown-Ansagen fallen aus"
  git="$(git status --porcelain 2>/dev/null | wc -l)"
  [ "$git" -eq 0 ] && echo "    Repo sauber" || warn "$git nicht committete Änderungen im Repo – die Sicherung enthält kein Repo; vorher committen empfohlen"
  echo "    Höchststufe danach: $(cap "$ziel") · Erweiterung: $(name_erw "$(erw "$ziel")") · Bot-Karten: $( [ "$(erw "$ziel")" -ge 2 ] && echo 0,1,530,571 || { [ "$(erw "$ziel")" -ge 1 ] && echo 0,1,530 || echo 0,1; })"
  echo "    Online: $(q "SELECT COUNT(*) FROM acore_characters.characters c JOIN acore_auth.account a ON a.id=c.account WHERE c.online=1 AND a.username NOT LIKE 'RNDBOT%'") echte Spieler, $(q "SELECT COUNT(*) FROM acore_characters.characters WHERE online=1") Charaktere gesamt"
  [ "$fehler" = 0 ] && log "Prüfung bestanden" || { log "Prüfung NICHT bestanden"; return 1; }
}

# ------------------------------------------------------------------ Vorhut: Bots der bisherigen Höchststufe ziehen beim Start durchs Portal
vorhut_sql() {  # <alte cap> <neue erw> <anzahl>
  local alt="$1" e="$2" n="$3" ali hor min
  # Mindeststufe: TBC alte Höchststufe − 2 (58), WotLK 68 – ab da geht es nach Nordend (Patch 0042; vorher alte
  # Höchststufe − 2, im Zeitraffer 61_64 → 71_74 nur 12 Bots)
  if [ "$e" = 1 ]; then min=$((alt - 2)); else min=68; fi
  # Allianz-Völker 1 3 4 7 11, Horde 2 5 6 8 10; nur Zufallsbots, nicht in Gruppe mit echten Spielern
  local basis="FROM acore_characters.characters c JOIN acore_auth.account a ON a.id = c.account
    WHERE a.username LIKE 'RNDBOT%' AND c.level >= $min AND c.online = 0
      AND c.guid NOT IN (SELECT gm.memberGuid FROM acore_characters.group_member gm JOIN acore_characters.\`groups\` g ON g.guid = gm.guid
        JOIN acore_characters.characters l ON l.guid = g.leaderGuid JOIN acore_auth.account la ON la.id = l.account WHERE la.username NOT LIKE 'RNDBOT%')"
  if [ "$e" = 1 ]; then
    # Vor dem Dunklen Portal in den Verwüsteten Landen (Zone 4, Bereich 72), auf dem Platz unterhalb der Treppe. Seit Patch
    # mod-playerbots 0021 gehen Bots selbst durchs Portal, sobald sie eingeloggt sind (vorher: direkt auf die Stufen des
    # Schicksals gesetzt – dort standen sie ausgeloggt und wurden beim Login in beliebige Gasthäuser teleportiert).
    echo "UPDATE acore_characters.characters SET map = 0, position_x = -11815.1 + (RAND() * 30 - 15), position_y = -3190.4 + (RAND() * 30 - 15),
      position_z = -30.7, orientation = 3.0, zone = 4, instance_id = 0
      WHERE guid IN (SELECT guid FROM (SELECT c.guid $basis ORDER BY RAND() LIMIT $n) x);"
  else
    # Nach Nordend fährt man (Patch 0045): die Vorhut steht an den vier Häfen in Azeroth, der Server loggt sie nach dem Start
    # ein, sie nimmt die erste Überfahrt. Je Fraktion zwei Häfen (Tundra/Fjord), je ein Viertel.
    # Allianz: Hafen von Sturmwind (Zone 1519) → Valianzfeste, Menethil (Zone 11) → Valgarde
    # Horde: Zeppelinturm Orgrimmar/Durotar (Karte 1, Zone 14) → Kriegshymnenfeste, Zeppelinturm Tirisfal (Zone 85) → Vengeance Landing
    local v=$((n / 4)) # je Hafen
    hafen() {  # <map> <x> <y> <z> <zone> <rassen> <anzahl>
      echo "UPDATE acore_characters.characters SET map = $1, position_x = $2 + (RAND() * 6 - 3), position_y = $3 + (RAND() * 6 - 3),
        position_z = $4, orientation = 0, zone = $5, instance_id = 0
        WHERE guid IN (SELECT guid FROM (SELECT c.guid $basis AND c.race IN ($6) AND c.map NOT IN (571) ORDER BY RAND() LIMIT $7) x);"
    }
    hafen 0 -8302.7 1402.0 5.6 1519 "1,3,4,7,11" "$v"
    hafen 0 -3726.6 -576.8 4.9 11 "1,3,4,7,11" "$v"
    hafen 1 1174.1 -4152.4 52.0 14 "2,5,6,8,10" "$v"
    hafen 0 2058.0 357.8 82.9 85 "2,5,6,8,10" "$((n - 3 * v))"
  fi
}

override_setzen() {  # <key> <wert>  in server/overrides/pb/playerbots.conf (ersetzen oder anhängen)
  local f=server/overrides/pb/playerbots.conf
  if grep -q "^$1 *=" "$f"; then sed -i "s|^$1 *=.*|$1 = $2|" "$f"; else printf '\n# Erweiterungswechsel %s\n%s = %s\n' "$(date +%F)" "$1" "$2" >> "$f"; fi
}

warten_welt() {  # bis SOAP antwortet (max. 15 min)
  local i
  for i in $(seq 1 90); do
    soap 'server info' | grep -q 'AzerothCore\|online' && return 0
    detail "Weltserver startet … $((i * 10)) s"
    sleep 10
  done
  return 1
}

# ------------------------------------------------------------------ wechseln
wechseln() {
  local ziel="" ja=0 countdown=15 vorhut=120 konten=30 ph alt_cap neu_cap alt_e neu_e name t i neu_konten kap wechsel
  for a in "$@"; do
    case "$a" in
      --ja) ja=1 ;;
      --countdown=*) countdown="${a#*=}" ;;
      --ohne-vorhut) vorhut=0 ;;
      --vorhut=*) vorhut="${a#*=}" ;;
      --bot-konten=*) konten="${a#*=}" ;;
      -*) die "Unbekannte Option $a" ;;
      *) ziel="$a" ;;
    esac
  done
  [ "$ja" = 1 ] || die "Wechsel ist nicht rückgängig zu machen (nur über die Sicherung) – mit --ja bestätigen."
  [[ "$countdown" =~ ^[0-9]+$ && "$vorhut" =~ ^[0-9]+$ && "$konten" =~ ^[0-9]+$ ]] || die "Zahlen-Optionen ungültig"
  ph="$(envval SW_PHASE)"; ph="${ph:-off}"
  alt_cap="$(cap "$ph")"; neu_cap="$(cap "$ziel")"; alt_e="$(erw "$ph")"; neu_e="$(erw "$ziel")"
  name="vor-$ziel-$(date +%Y%m%d-%H%M)"

  log "Phase 1/9: Prüfen ($ph → $ziel)"
  pruefen "$ziel"

  log "Phase 2/9: Countdown im Spiel ($countdown min)"
  # Neue Erweiterung: der Client muss einmal ganz neu starten (Intro, Login-Bildschirm und Daten der neuen Zeit holt der
  # Beschleuniger beim Start) – das steht in jeder Ansage
  neustart=""
  [ "$neu_e" -gt "$alt_e" ] && neustart=" Danach bitte den Silberwacht-Client einmal ganz beenden und neu starten."
  # Innerhalb eines Zeitalters heißt es Kapitelwechsel (Titel aus Kapitel.lua), sonst Erweiterungswechsel
  kap="$(kapitel_titel "$ziel")"; wechsel="Erweiterungswechsel"
  [ "$neu_e" = "$alt_e" ] && wechsel="Kapitelwechsel${kap:+ („$kap“)}"
  # Silberwacht-Addon (Stand 8): Fenster mit Restzeit; den Neustart selbst macht der Client, sobald phase.txt wechselt
  # (server/lua_scripts/SW_Neustart.lua schickt die Nachricht alle 15 s an alle echten Spieler)
  [ -n "$neustart" ] && soap "neustart $((countdown * 60 + 10)) $ziel"
  t="$countdown"
  while [ "$t" -gt 0 ]; do
    case "$t" in 60|30|15|10|5|3|2|1)
      soap "announce Der Server wird in $t Minute$([ "$t" = 1 ] || echo n) für den $wechsel kurz heruntergefahren. Bitte begebt euch an einen sicheren Ort.$neustart"
      soap "notify ${wechsel%% (*} in $t Minute$([ "$t" = 1 ] || echo n)" ;;
    esac
    detail "noch $t min"
    sleep 60; t=$((t - 1))
  done
  soap "announce Der Server wird jetzt heruntergefahren. Bis gleich!$neustart"
  soap "saveall"; sleep 5
  wartung_setzen erweiterung "$ziel"
  trap wartung_loeschen EXIT

  log "Phase 3/9: Kalte Sicherung $name"
  if ! werkzeuge/sw-nullpunkt.sh sichern "$name" --stehen-lassen; then
    warn "Sicherung fehlgeschlagen – Wechsel abgebrochen, Dienste starten wieder"
    docker compose up -d >/dev/null 2>&1 || true
    printf '%s\t%s\t%s\t%s\tabgebrochen-sicherung\n' "$(date -Is)" "$ph" "$ziel" "$name" >> "$verlauf"
    return 1
  fi
  [ -f "$ablage/$name/MANIFEST" ] || die "Sicherung $name ohne MANIFEST"
  for d in world auth; do laeuft "$d" && die "Dienst $d läuft noch – Sicherung war nicht kalt"; done
  # was der Rücksprung zusätzlich braucht (die Sicherung enthält die Datenbanken, nicht das Repo)
  { echo "SW_PHASE=$ph"; echo "SW_PHASE_SEIT=$(envval SW_PHASE_SEIT)"; grep -E '^Playerbots.RandomBotAccountCount *=' server/overrides/pb/playerbots.conf || echo "Playerbots.RandomBotAccountCount = (nicht gesetzt)"; } > "$ablage/$name/erweiterung.vorher"

  log "Phase 4/9: Phase $ph → $ziel in .env"
  cp .env "$ablage/$name/env.vorher"
  # Bot-Overrides genau so sichern, wie sie sind: der Rücksprung legt sie byte-gleich zurück (vorher blieben Leerzeilen)
  cp server/overrides/pb/playerbots.conf "$ablage/$name/playerbots.conf.vorher"
  if grep -q '^SW_PHASE=' .env; then sed -i "s/^SW_PHASE=.*/SW_PHASE=$ziel/" .env; else echo "SW_PHASE=$ziel" >> .env; fi
  [ "$(envval SW_PHASE)" = "$ziel" ] || die ".env wurde nicht geändert"
  portal_datei "$ziel"
  # Öffnungszeitpunkt (Tage seit dem Wechsel; seit Patch 0042 nur noch für Log und Todesritter-Wellen, die Stufen würfelt niemand mehr)
  if [ "$neu_e" -gt "$alt_e" ]; then
    seit="$(date +%s)"
    if grep -q '^SW_PHASE_SEIT=' .env; then sed -i "s/^SW_PHASE_SEIT=.*/SW_PHASE_SEIT=$seit/" .env; else echo "SW_PHASE_SEIT=$seit" >> .env; fi
  fi

  log "Phase 5/9: Bot-Konten für neue Völker"
  # Nur für TBC (neue Völker). Todesritter entstehen ab WotLK auf alten Konten (Patch 0043), frisches Blut kommt über den
  # Vorrat (sw setup_retire_conf) – keine +30 Konten mehr beim WotLK-Wechsel.
  if [ "$neu_e" -gt "$alt_e" ] && [ "$neu_e" = 1 ] && [ "$konten" -gt 0 ]; then
    neu_konten=$(( $(q "SELECT COUNT(*) FROM acore_auth.account WHERE username LIKE 'RNDBOT%'") + konten ))
    override_setzen Playerbots.RandomBotAccountCount "$neu_konten"
    echo "    RandomBotAccountCount = $neu_konten (+$konten Konten, Playerbots erschafft sie beim Start – mit $(name_erw "$neu_e")-Völkern)"
  else
    echo "    Keine neuen Konten (nur beim Wechsel nach TBC; ab WotLK Todesritter auf alten Konten)"
  fi

  log "Phase 6/9: Konten auf Erweiterung $neu_e anheben, Vorhut"
  q "UPDATE acore_auth.account SET expansion = $((neu_e < 2 ? neu_e : 2)) WHERE expansion < $neu_e; SELECT ROW_COUNT();" | sed 's/^/    Konten angehoben: /'
  # Kaltwetterflug (54197) gab Playerbots bis 20.11. jedem Zufallsbot (RandomBotSpellIds) – ab Patch 0042 kaufen Bots ihn ab 77
  q "DELETE FROM acore_characters.character_spell WHERE spell = 54197 AND guid IN (SELECT c.guid FROM acore_characters.characters c
     JOIN acore_auth.account a ON a.id = c.account WHERE c.level < 77 AND a.username LIKE 'RNDBOT%');
     SELECT ROW_COUNT();" | sed 's/^/    Kaltwetterflug entzogen (Bots unter 77): /'
  if [ "$neu_e" -gt "$alt_e" ] && [ "$vorhut" -gt 0 ]; then
    vorhut_sql "$alt_cap" "$neu_e" "$vorhut" | mysqlc
    echo "    Vorhut: bis zu $vorhut Bots ab Stufe $( [ "$neu_e" = 1 ] && echo $((alt_cap - 2)) || echo 68) stehen beim Start $( [ "$neu_e" = 1 ] && echo 'vor dem Dunklen Portal (gehen selbst hindurch)' || echo 'an den Häfen von Sturmwind, Menethil, Orgrimmar und Unterstadt')"
  fi

  log "Phase 7/9: Start (world und web werden mit der neuen Phase neu erstellt)"
  # web zuletzt: Caddy liefert updates/phase.txt aus SW_PHASE – sobald web neu erstellt ist, sehen die Clients das neue Zeitalter
  # und starten neu (Beschleuniger). Vorher muss der Realm stehen, sonst landen sie an der Realmauswahl (Staging 18.11. 02:46).
  # web läuft während des Wechsels mit der alten Phase weiter (die Sicherung hält es nicht an) und zeigt die Wartungsseite.
  # Realm für Spieler „offline“ (realmlist.flag 2), bis web die neue Phase ausliefert: sonst loggen sich Clients mit dem
  # alten Zeitalter ein, sobald die Welt steht und bevor phase.txt wechselt (Staging 19.11. 23:26). Der Authserver liest
  # die Realmliste alle ~20 s – nach dem Freigeben bleibt Zeit, bis die neu gestarteten Clients ankommen.
  realm_zu
  # shellcheck disable=SC2046
  docker compose up -d $(docker compose config --services | grep -vx web) 2>&1 | tail -5
  warten_welt || { docker compose up -d web >/dev/null 2>&1 || true; die "Weltserver antwortet nach 15 min nicht – Log: docker compose logs world. Rücksprung: $0 zurueck $name --ja"; }
  # Neue Bot-Konten (Phase 5) legt Playerbots beim ersten Start an – in diesem Start bleiben der AddClass-Cache und mod-bot-hire leer
  # (Söldner-Menü leer, Nachttest 18.11. 03:09). Ein zweiter Start der Welt lädt beides mit den neuen Charakteren.
  if [ "$neu_e" -gt "$alt_e" ] && [ "$neu_e" = 1 ] && [ "$konten" -gt 0 ]; then
    echo "    Neue Bot-Konten angelegt – Welt einmal neu starten (AddClass-Cache, Söldner)"
    docker compose restart world >/dev/null 2>&1
    warten_welt || { docker compose up -d web >/dev/null 2>&1 || true; die "Weltserver antwortet nach dem zweiten Start nicht – Log: docker compose logs world"; }
  fi
  realm_auf
  docker compose up -d web 2>&1 | tail -2
  # cms lief schon vor dem neuen web und hat die alte Phase (bracket.txt) für 1 Std. gemerkt – vergessen lassen
  docker compose exec -T cms wp transient delete sw_wg_phase --allow-root >/dev/null 2>&1 || true

  log "Phase 8/9: Kontrolle"
  i="$(q "SELECT COUNT(*) FROM acore_world.updates WHERE name LIKE '%progression%'")"
  echo "    Fortschritts-SQL in acore_world.updates: $i Einträge"
  # Die Lua-Skripte (AH-Bot) melden sich erst einige Minuten nach SOAP – bis zu 5 Minuten darauf warten
  # grep -c liest das ganze Log: grep -q/-m1 hören beim ersten Treffer auf, docker compose logs bekommt SIGPIPE und
  # pipefail meldet dann einen Fehlschlag – die Meldung wurde so nie „gefunden“ (Staging-Lauf 17.11.)
  # SW-433: aus dem Weltlog (welt.jsonl, sonst Server.log) statt aus docker logs – die Konsole bündelt und kürzt
  welt_log_hat() { docker compose exec -T world perl /sw/repo/weltlog/konsole.pl --text --seit 30m 2>/dev/null | grep -c -- "$1" >/dev/null; }   # nicht grep -q: SIGPIPE + pipefail (Nachttest 11.12.)
  for i in $(seq 1 30); do
    welt_log_hat "MaxPlayerLevel $neu_cap" && break
    detail "warte auf die Lua-Skripte … $((i * 10)) s"; sleep 10
  done
  welt_log_hat "MaxPlayerLevel $neu_cap" \
    && echo "    MaxPlayerLevel $neu_cap bestätigt (AH-Bot-Log)" || warn "MaxPlayerLevel $neu_cap nicht im Log gefunden – bitte prüfen"
  docker compose exec -T world grep -q "^MaxPlayerLevel = $neu_cap" /sw/server/configs/worldserver.conf \
    && echo "    worldserver.conf: MaxPlayerLevel = $neu_cap" || warn "worldserver.conf zeigt nicht MaxPlayerLevel $neu_cap"
  echo "    Client-Phase: $(docker compose exec -T cms curl -s http://web/stream/updates/phase.txt 2>/dev/null || echo ?) · echte Phase: $(docker compose exec -T cms curl -s http://web/stream/updates/bracket.txt 2>/dev/null || echo ?)"

  log "Phase 9/9: Ansage"
  case "$ziel" in
    61_64) soap "announce Das Dunkle Portal ist offen! Die Scherbenwelt erwartet euch – Höchststufe jetzt $neu_cap.${neustart:+ Wichtig: Startet euren Silberwacht-Client jetzt einmal ganz neu.}" ;;
    7*|80*) soap "announce Eine neue Zeit beginnt: $(name_erw "$neu_e"), Höchststufe jetzt $neu_cap.${neustart:+ Wichtig: Startet euren Silberwacht-Client jetzt einmal ganz neu.}" ;;
    *) if [ -n "$kap" ]; then soap "announce Ein neues Kapitel beginnt: $kap. Mit .kapitel erfahrt ihr die Geschichte."
       else soap "announce Neue Phase freigeschaltet – Höchststufe jetzt $neu_cap."; fi ;;
  esac
  printf '%s\t%s\t%s\t%s\tfertig\n' "$(date -Is)" "$ph" "$ziel" "$name" >> "$verlauf"
  log "Fertig: Phase $ziel aktiv (Höchststufe $neu_cap). Rücksprung nur über die Sicherung $name."
}

# ------------------------------------------------------------------ Sicherung vor den Ereignissen
# Der erste Schritt jedes Plans: bevor die Website etwas ankündigt, die Invasion beginnt oder der Kurier schreibt, wird der
# ganze Stand kalt gesichert. Der Rücksprung dorthin macht auch Invasion, Ruhm und Zeitungen ungeschehen.
sichern_vorher() {
  local name="" countdown=5 t frei
  for a in "$@"; do case "$a" in --countdown=*) countdown="${a#*=}" ;; -*) die "Unbekannte Option $a" ;; *) name="$a" ;; esac; done
  [[ "$name" =~ ^vor-[A-Za-z0-9._-]+$ ]] || die "Name muss mit vor- beginnen (z. B. vor-ereignisse-61_64-20261201-1800)."
  [[ "$countdown" =~ ^[0-9]+$ ]] || die "Countdown ungültig"
  [ ! -e "$ablage/$name" ] || die "Sicherung $name gibt es schon."
  frei="$(df -k --output=avail "$ablage" | tail -1)"
  [ "$frei" -ge 3000000 ] || die "Nur $((frei / 1024)) MB frei in $ablage."
  log "Phase 1/3: Ansage ($countdown min)"
  t="$countdown"
  while [ "$t" -gt 0 ]; do
    case "$t" in 10|5|3|2|1) soap "announce Kurze Pause in $t Minute$([ "$t" = 1 ] || echo n): Der Server wird für eine Sicherung etwa fünf Minuten angehalten." ;; esac
    detail "noch $t min"; sleep 60; t=$((t - 1))
  done
  soap "saveall"; sleep 5
  log "Phase 2/3: Kalte Sicherung $name"
  werkzeuge/sw-nullpunkt.sh sichern "$name" || die "Sicherung fehlgeschlagen"
  [ -f "$ablage/$name/MANIFEST" ] || die "Sicherung $name ohne MANIFEST"
  rueckweg_merken "$name"
  log "Phase 3/3: Dienste laufen wieder"
  warten_welt || warn "Weltserver antwortet noch nicht – bitte prüfen"
  printf '%s\t%s\t%s\t%s\tsicherung-vorher\n' "$(date -Is)" "$(envval SW_PHASE)" "-" "$name" >> "$verlauf"
  log "Fertig: $name"
}

# ------------------------------------------------------------------ zurück
# Was „zurueck“ außer den Datenbanken braucht (die Sicherung enthält das Repo nicht): Phase und Öffnungszeitpunkt aus
# .env, die Bot-Overrides byte-gleich (vorher blieben Leerzeilen). Für sichern-vorher und die Sicherung vor dem Rücksprung.
rueckweg_merken() {  # <name>
  { echo "SW_PHASE=$(envval SW_PHASE)"; echo "SW_PHASE_SEIT=$(envval SW_PHASE_SEIT)"; grep -E '^Playerbots.RandomBotAccountCount *=' server/overrides/pb/playerbots.conf || echo "Playerbots.RandomBotAccountCount = (nicht gesetzt)"; } > "$ablage/$1/erweiterung.vorher"
  cp .env "$ablage/$1/env.vorher"
  cp server/overrides/pb/playerbots.conf "$ablage/$1/playerbots.conf.vorher"
}

zurueck() {
  local name="" ja=0 ph
  for a in "$@"; do case "$a" in --ja) ja=1 ;; -*) die "Unbekannte Option $a" ;; *) name="$a" ;; esac; done
  [ -n "$name" ] && [ -f "$ablage/$name/erweiterung.vorher" ] || die "Keine Erweiterungs-Sicherung: $name (vor-…)"
  [ "$ja" = 1 ] || die "Rücksprung überschreibt ALLES seit der Sicherung (Spielstände, Website) – mit --ja bestätigen."
  ph="$(sed -n 's/^SW_PHASE=//p' "$ablage/$name/erweiterung.vorher")"
  log "Rücksprung auf $name (Phase $ph)"
  # Wartungsseite und Sperre für den ganzen Rücksprung (SW-321) – auch über die Schutz-Sicherung hinweg, die sonst ihre eigene
  # „Sicherung“-Meldung hinterließ; aufgehoben erst nach dem Zurückspielen (EXIT, auch bei Abbruch)
  wartung_setzen ruecksprung "$ph"
  trap wartung_loeschen EXIT
  # Erst den jetzigen Stand sichern (20.11.2026): Ein Rücksprung spielt ALLE Datenbanken zurück, auch Website (acore_cms)
  # und Verwaltung (acore_dashboard). Was seit der Sicherung nur in der Datenbank stand (Seiten, Menüs, Schalter,
  # Einstellungen, Medien), war danach ohne Spur weg. So lässt es sich aus vor-ruecksprung-<zeit> zurückholen.
  local schutz="vor-ruecksprung-$(date +%Y%m%d-%H%M)"
  log "Sicherung des jetzigen Stands: $schutz"
  werkzeuge/sw-nullpunkt.sh sichern "$schutz" --stehen-lassen || die "Sicherung vor dem Rücksprung fehlgeschlagen – Rücksprung abgebrochen"
  # Phase, Öffnungszeitpunkt und Bot-Overrides des jetzigen Stands dazu – noch bevor .env unten umgestellt wird. Ohne sie
  # ließ sich vor-ruecksprung-<zeit> mit „zurueck“ nicht wieder einspielen („Keine Erweiterungs-Sicherung“, Staging 21.11.)
  rueckweg_merken "$schutz"
  soap "announce Der Server wird für einen Rücksprung heruntergefahren."
  sed -i "s/^SW_PHASE=.*/SW_PHASE=$ph/" .env
  portal_datei "$ph"
  local seit; seit="$(sed -n 's/^SW_PHASE_SEIT=//p' "$ablage/$name/erweiterung.vorher")"
  sed -i '/^SW_PHASE_SEIT=/d' .env; [ -n "$seit" ] && echo "SW_PHASE_SEIT=$seit" >> .env
  local k; k="$(grep -E '^Playerbots.RandomBotAccountCount *= *[0-9]+' "$ablage/$name/erweiterung.vorher" || true)"
  if [ -f "$ablage/$name/playerbots.conf.vorher" ]; then cp "$ablage/$name/playerbots.conf.vorher" server/overrides/pb/playerbots.conf
  elif [ -n "$k" ]; then override_setzen Playerbots.RandomBotAccountCount "${k##*= }"
  else sed -i '/^# Erweiterungswechsel /{N;/RandomBotAccountCount/d}' server/overrides/pb/playerbots.conf; sed -i '/^Playerbots.RandomBotAccountCount *=/d' server/overrides/pb/playerbots.conf; fi
  # Merker für die Website (liegt im Auftragsordner, der NICHT zur Sicherung gehört): der eingespielte Plan stammt aus der
  # Zeit vor dem Rücksprung und darf nicht weiterlaufen (features/erweiterung.php setzt ihn auf „zurueck“)
  printf 'name=%s\nzeit=%s\n' "$name" "$(date +%s)" > "$ablage/auftraege/erweiterung-ruecksprung.tmp" && mv "$ablage/auftraege/erweiterung-ruecksprung.tmp" "$ablage/auftraege/erweiterung-ruecksprung"
  werkzeuge/sw-nullpunkt.sh zurueck "$name" --ja
  q "UPDATE acore_characters.sw_legion SET aktiv = 0" 2>/dev/null || true
  printf '%s\t%s\t%s\t%s\trueckgesprungen\n' "$(date -Is)" "?" "$ph" "$name" >> "$verlauf"
  log "Fertig: zurück auf Phase $ph."
}

# ------------------------------------------------------------------ Neubeginn auf einer früheren Phase (21.11.2026)
# Die Welt beginnt mit einer Stunde Null neu – auch die Geschichte: z. B. im Prolog bei Phase 1_19 (Höchststufe 19).
# Das Fortschritts-Modul nimmt sein SQL nicht zurück, aber seine Grundstufe (Bracket_0) sperrt alle Instanzen, versteckt
# Weltbosse usw., und jede Phase schaltet nur ihren Teil wieder frei. Darum: alle Modul-Einträge aus acore_world.updates
# löschen – beim nächsten Start spielt der Server Bracket_0 bis <ziel> neu ein, spätere Phasen wieder bei ihrem Wechsel.
# Was nur spätere Phasen ändern und Bracket_0 nicht zurückstellt (z. B. Wasser im Geschmolzenen Kern), liegt hinter
# gesperrten Instanzen und wird beim jeweiligen Wechsel ohnehin neu geschrieben.
# Ablauf (Staging wie Live):
#   werkzeuge/sw-stunde-null.sh vorbereiten …     (Sicherung, Konten/Charaktere/Website leeren, Dienste angehalten)
#   werkzeuge/sw-erweiterung.sh neubeginn 1_19 --ja
#   docker compose up -d                       (Welt mit Höchststufe 19, Bots werden erschaffen) → karten, stille, nullpunkt
neubeginn() {
  local ziel="" ja=0 a ph i
  for a in "$@"; do case "$a" in --ja) ja=1 ;; -*) die "Unbekannte Option $a" ;; *) ziel="$a" ;; esac; done
  [ -n "$ziel" ] && [ "$ziel" != 0 ] || die "Ziel fehlt (z. B. 1_19)."
  [ "$(index "$ziel")" -gt 0 ] || die "Unbekannte Phase $ziel."
  [ "$ja" = 1 ] || die "Neubeginn setzt die Phase zurück – mit --ja bestätigen (vorher Stunde Null vorbereiten)."
  laeuft world && die "Die Welt läuft noch – erst anhalten (sw-stunde-null.sh vorbereiten hält alles an)."
  ph="$(envval SW_PHASE)"
  if ! laeuft db; then
    log "Datenbank starten"
    docker compose up -d db >/dev/null 2>&1
    for i in $(seq 1 60); do q "SELECT 1" >/dev/null 2>&1 && break; sleep 2; done
  fi
  q "SELECT 1" >/dev/null 2>&1 || die "Datenbank antwortet nicht."
  log "Neubeginn: Phase ${ph:-?} → $ziel (Höchststufe $(cap "$ziel"))"
  q "DELETE FROM acore_world.updates WHERE state = 'MODULE' AND name LIKE 'progression\_%'; SELECT ROW_COUNT();" | sed 's/^/    Modul-Einträge gelöscht (spielt der Start neu ein): /'
  if grep -q '^SW_PHASE=' .env; then sed -i "s/^SW_PHASE=.*/SW_PHASE=$ziel/" .env; else echo "SW_PHASE=$ziel" >> .env; fi
  if grep -q '^SW_PHASE_SEIT=' .env; then sed -i "s/^SW_PHASE_SEIT=.*/SW_PHASE_SEIT=$(date +%s)/" .env; else echo "SW_PHASE_SEIT=$(date +%s)" >> .env; fi
  [ "$(envval SW_PHASE)" = "$ziel" ] || die ".env wurde nicht geändert"
  portal_datei "$ziel"
  printf '%s\t%s\t%s\t%s\tneubeginn\n' "$(date -Is)" "${ph:-?}" "$ziel" "-" >> "$verlauf"
  log "Fertig: SW_PHASE=$ziel. Jetzt die Dienste starten (docker compose up -d) – die Welt spielt Bracket_0 bis $ziel neu ein."
}

case "${1:-}" in
  stand)    stand ;;
  neubeginn) shift; neubeginn "$@" ;;
  pruefen)  shift; pruefen "$@" ;;
  wechseln) shift; wechseln "$@" ;;
  sichern-vorher) shift; sichern_vorher "$@" ;;
  zurueck)  shift; zurueck "$@" ;;
  rueckweg-merken) shift; [ -n "${1:-}" ] && [ -d "$ablage/$1" ] || die "Nullpunkt fehlt: ${1:-}"; rueckweg_merken "$1" ;;   # SW-733 (Werkzustand)
  portal)   shift; portal_datei "${1:-$(envval SW_PHASE)}" ;;
  *) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
