#!/usr/bin/env bash
# Schankraum leeren (SW-719): der Chat beginnt mit der Welt neu – aufgerufen von docker/sw-stunde-null.sh
# (Stunde null und Werkzustand), von Hand: dienste/schankraum/leeren.sh --ja [--konten]
# --konten (nur Werkzustand): auch alle Chat-Konten außer dem Systemnutzer löschen. Ohne: Konten bleiben (ADR 0030).
# Was bleibt und was geht: dienste/schankraum/zuruecksetzen.js. Danach: Upload-Objekte löschen, Valkey leeren,
# API und Ereignisdienst neu starten (Zwischenspeicher), Abgleich anstoßen (Gildenrollen kommen mit der Website wieder).
# Ohne Schankraum-Dienste (Live vor dem Start) tut das Skript nichts.
set -euo pipefail
cd "$(dirname "$0")/.."
[ "${1:-}" = "--ja" ] || { sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//'; exit 1; }
konten=false; [ "${2:-}" = "--konten" ] && konten=true
ctr() { docker compose --project-directory . ps -a --format '{{.Name}}' "$1" 2>/dev/null | head -1; }
db="$(ctr schankraum-db)"
if [ -z "$db" ]; then echo "Schankraum: nicht eingerichtet – nichts zu leeren."; exit 0; fi
halle="$(sed -n 's/^SW_SCHANKRAUM_HAUPTHALLE=//p' daten/schankraum/schankraum.env 2>/dev/null | tail -1)"
[[ "$halle" =~ ^[0-9A-Z]{26}$ ]] || { echo "Schankraum: keine Haupthalle in daten/schankraum/schankraum.env – nichts zu leeren."; exit 0; }
docker start "$db" >/dev/null
for _ in $(seq 30); do docker exec "$db" mongosh --quiet --eval 'db.runCommand({ping:1}).ok' >/dev/null 2>&1 && break; sleep 2; done

aus="$(docker exec "$db" mongosh --quiet revolt --eval "const HALLE='$halle', KONTEN=$konten; $(cat dienste/schankraum/zuruecksetzen.js)")"
s3="$(ctr schankraum-s3)"; n=0
for pfad in $(printf '%s\n' "$aus" | sed -n 's/^S3 \([0-9a-f]\{64\}\)$/\1/p'); do
  [ -n "$s3" ] && docker exec "$s3" rm -rf "/data/revolt-uploads/$pfad" && n=$((n + 1))
done
v="$(ctr schankraum-valkey)"; [ -n "$v" ] && docker exec "$v" valkey-cli FLUSHALL >/dev/null 2>&1 || true
for d in schankraum-api schankraum-events; do c="$(ctr $d)"; [ -n "$c" ] && docker restart "$c" >/dev/null || true; done
# Website-Merker auf Chat-Konten/-Kanäle, die es danach nicht mehr gibt (SW-783): Cains DM-Kanäle immer, mit --konten auch
# die Bot-Konten von Cain und den Hütern – sonst posten sie mit gelöschten Konten ins Leere; beide entstehen bei Bedarf neu
cms="$(ctr cms)"
if [ -n "$cms" ]; then
  opt="sw_src_dm"; $konten && opt="$opt sw_src_bot sw_srh_bots"
  for o in $opt; do   # einzeln: ein fehlender Schlüssel darf das Löschen der übrigen nicht verhindern
    out="$(docker exec "$cms" wp --allow-root --path=/var/www/html option delete "$o" 2>&1)" \
      || { echo "$out" | grep -q -i 'could not delete\|does not exist' || echo "Warnung: Option $o nicht gelöscht: ${out:0:120}" >&2; }
  done
fi
mkdir -p daten/schankraum
rm -f daten/schankraum/zustand.json
echo '{"art":"vorlage","von":"Stunde null"}' > daten/schankraum/auftrag.json
echo "Schankraum geleert: $(printf '%s\n' "$aus" | sed -n 's/^FERTIG //p'), $n Upload-Objekte gelöscht"
