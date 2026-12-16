#!/usr/bin/env bash
# Wartungsmodus der Website (Caddy: dienste/web/Caddyfile, Seite: dienste/web/wartung/).
#
#   werkzeuge/sw-wartung.sh an <minuten> ["Grund in einem Satz, ohne Technik"]
#        Besucher und normale Spieler sehen die Wartungsseite; Website-Admins und GMs kommen weiter durch
#        (modus.json → Caddy fragt WordPress, sw-apps.php ?sw_gate=wartung). Login und Verwaltung bleiben offen.
#   werkzeuge/sw-wartung.sh aus            Wartung vorbei – startet auch ein angehaltenes CMS wieder
#   werkzeuge/sw-wartung.sh cms stopp      WordPress ganz anhalten (alle sehen die Wartungsseite, die Verwaltung bleibt
#                                        über ihren eigenen Login erreichbar: cms-aus.json)
#   werkzeuge/sw-wartung.sh cms start|neustart
#   werkzeuge/sw-wartung.sh status         Zustand als JSON (für die Verwaltung)
#   werkzeuge/sw-wartung.sh phase          Zeitalter aus .env für Farben/Bilder der Wartungsseite merken
#
# Sicherung, Rücksprung und Erweiterungswechsel schreiben stand.json selbst (sw-nullpunkt.sh, sw-erweiterung.sh).
set -euo pipefail
cd "$(dirname "$0")/.."
d=dienste/web/wartung
stand=$d/stand.json
modus=$d/modus.json
cmsaus=$d/cms-aus.json

json_text() { python3 -c 'import json,sys; print(json.dumps(sys.argv[1], ensure_ascii=False))' "$1" 2>/dev/null \
  || printf '"%s"' "$(printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g')"; }
schreiben() { printf '%s\n' "$2" > "$1.tmp" && mv "$1.tmp" "$1"; }
uhr() { date -r "$1" +%H:%M 2>/dev/null || date -d "@$1" +%H:%M; }

phase() {
  local ph; ph="$(grep -E '^SW_PHASE=' .env 2>/dev/null | tail -1 | cut -d= -f2)"
  [ -n "$ph" ] || { echo "SW_PHASE fehlt in .env" >&2; return 1; }
  schreiben "$d/phase.json" "{\"phase\":\"$ph\"}"
  echo "Zeitalter für die Wartungsseite: $ph"
}

cms_ctr() { docker compose ps -q cms 2>/dev/null | head -1; }
cms_laeuft() { local c; c="$(cms_ctr)"; [ -n "$c" ] && [ "$(docker inspect -f '{{.State.Running}}' "$c" 2>/dev/null)" = true ]; }
# WordPress antwortet wieder (php-fpm im CMS-Container nimmt Anfragen an)? höchstens <sekunden> warten
cms_warten() {
  local bis=$(( $(date +%s) + ${1:-180} )) c
  while [ "$(date +%s)" -lt "$bis" ]; do
    c="$(cms_ctr)"
    if [ -n "$c" ] && docker exec "$c" sh -c 'php -r "exit(@fsockopen(\"127.0.0.1\", 9000) ? 0 : 1);"' >/dev/null 2>&1; then
      return 0
    fi
    sleep 3
  done
  return 1
}

cms() {
  case "${1:-}" in
    stopp)
      # erst die Verwaltung vom WordPress-Torwächter lösen, dann anhalten – sonst sperrt sich der Admin aus
      schreiben "$cmsaus" "{\"seit\":$(date +%s)}"
      [ -f "$stand" ] || schreiben "$stand" "{\"art\":\"wartung\",\"ziel\":\"\",\"seit\":$(date +%s),\"grund\":\"\"}"
      docker compose stop cms
      echo "CMS angehalten – alle Besucher sehen die Wartungsseite, die Verwaltung bleibt über ihren eigenen Login erreichbar." ;;
    start|neustart)
      schreiben "$cmsaus" "{\"seit\":$(date +%s)}"
      if [ "$1" = neustart ] && cms_laeuft; then docker compose restart cms; else docker compose up -d --no-deps cms; fi
      if cms_warten 180; then
        rm -f "$cmsaus"
        echo "CMS läuft wieder."
      else
        echo "CMS antwortet nach 3 min noch nicht – die Verwaltung bleibt ohne WordPress-Torwächter erreichbar." >&2
        return 1
      fi ;;
    *) echo "Aufruf: $0 cms stopp|start|neustart" >&2; return 2 ;;
  esac
}

status() {
  local m=false c=false
  [ -f "$modus" ] && m=true
  cms_laeuft && c=true
  printf '{"modus":%s,"cms":%s,"cms_aus":%s,"stand":%s,"sperre":%s}\n' "$m" "$c" \
    "$([ -f "$cmsaus" ] && echo true || echo false)" "$(cat "$stand" 2>/dev/null || echo null)" "$(cat "$modus" 2>/dev/null || echo null)"
}

case "${1:-}" in
  an)
    min="${2:-}"; [[ "$min" =~ ^[0-9]+$ ]] && [ "$min" -ge 1 ] && [ "$min" -le 1440 ] \
      || { echo "Aufruf: $0 an <minuten 1–1440> [\"Grund\"]" >&2; exit 2; }
    grund="${3:-}"; grund="${grund:0:200}"; jetzt=$(date +%s); bis=$((jetzt + min * 60))
    schreiben "$stand" "{\"art\":\"wartung\",\"ziel\":\"\",\"seit\":$jetzt,\"bis\":$bis,\"grund\":$(json_text "$grund")}"
    schreiben "$modus" "{\"seit\":$jetzt,\"bis\":$bis}"
    phase >/dev/null || true
    echo "Wartungsmodus an bis $(uhr $bis) Uhr${grund:+ – $grund}. Admins und GMs kommen weiter auf die Website." ;;
  aus)
    rm -f "$modus"
    # Zustand nur löschen, wenn er von hier stammt (nicht mitten in einer Sicherung oder einem Erweiterungswechsel)
    # (oder vom Weltwächter: der schaltet ihn für diesen Ausfall dann nicht wieder ein)
    grep -qE '"art":"wartung"|"quelle":"welt"' "$stand" 2>/dev/null && rm -f "$stand"
    if ! cms_laeuft || [ -f "$cmsaus" ]; then cms start; fi
    phase >/dev/null || true
    echo "Wartungsmodus aus." ;;
  cms) cms "${2:-}" ;;
  status) status ;;
  phase) phase ;;
  *) sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
