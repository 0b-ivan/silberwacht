#!/usr/bin/env bash
# Altlasten zu SW-1: Tagebuchkapitel (mod_pbc_chronicle) und Erinnerungen (mod_pbc_memories) der Bots, die Inhalte
# späterer Kapitel nennen (z. B. Silithus-Tagebücher von vor dem Prolog-Neustart). mod-pbc gibt sie sonst als
# „letzte Kapitel“ bzw. Erinnerungen wieder ins Prompt – die Bots reden dann trotz Weltstand vom Geschmolzenen Kern.
#
#   werkzeuge/sw-weltwissen-altlasten.sh [phase]            zeigt nur an (Vorgabe: Phase aus .env, SW_PHASE)
#   werkzeuge/sw-weltwissen-altlasten.sh [phase] --loeschen sichert die Zeilen nach daten/sicherungen/ und löscht sie
#
# Löschen nur bei gestopptem Weltserver (mod-pbc hält Tagebuch und Erinnerungen im Speicher und schreibt sie zurück).
# Erkennung: werkzeuge/weltwissen.py zeilen <phase> (Sperrliste der Phase, gleiche Regeln wie im Server).
# Datenbank-Container: sw-db (Live) bzw. stg-db (Staging), per SW_DB_CONTAINER überschreibbar.
set -euo pipefail
cd "$(dirname "$0")/.."
phase="${1:-}"; [ "${phase:-}" = --loeschen ] && phase=""
[ -n "$phase" ] || phase="$(sed -n 's/^SW_PHASE=//p' .env | tail -1)"
loeschen=0; for a in "$@"; do [ "$a" = --loeschen ] && loeschen=1; done
db="${SW_DB_CONTAINER:-}"
[ -n "$db" ] || for c in sw-db stg-db; do docker inspect "$c" >/dev/null 2>&1 && { db="$c"; break; }; done
[ -n "$db" ] || { echo "kein Datenbank-Container gefunden" >&2; exit 1; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT

sql() { docker exec -i "$db" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 -N -B acore_characters' 2>/dev/null; }

echo "Phase $phase, Datenbank $db"
echo "select id, replace(replace(concat(title, ' ', chapter_text), char(10), ' '), char(9), ' ') from mod_pbc_chronicle" | sql > "$tmp/chron.tsv"
echo "select id, replace(replace(memory_text, char(10), ' '), char(9), ' ') from mod_pbc_memories" | sql > "$tmp/mem.tsv"
python3 werkzeuge/weltwissen.py zeilen "$phase" < "$tmp/chron.tsv" > "$tmp/chron.hits"
python3 werkzeuge/weltwissen.py zeilen "$phase" < "$tmp/mem.tsv" > "$tmp/mem.hits"
echo "Tagebuchkapitel: $(wc -l < "$tmp/chron.hits" | tr -d ' ') von $(wc -l < "$tmp/chron.tsv" | tr -d ' ')," \
     "Erinnerungen: $(wc -l < "$tmp/mem.hits" | tr -d ' ') von $(wc -l < "$tmp/mem.tsv" | tr -d ' ')"
for t in chron mem; do
  [ -s "$tmp/$t.hits" ] && { echo "  häufigste Namen ($t):"; cut -f2 "$tmp/$t.hits" | sort | uniq -c | sort -rn | head -8; }
done
[ "$loeschen" = 1 ] || { echo "(nur angezeigt – mit --loeschen sichern und löschen)"; exit 0; }

if docker ps --format '{{.Names}}' | grep -qx 'silberwald-world\|stg-world'; then
  echo "Weltserver läuft – erst stoppen (mod-pbc schreibt Tagebuch und Erinnerungen sonst zurück)" >&2; exit 1
fi
ziel="daten/sicherungen/weltwissen-altlasten-$(date +%Y%m%d-%H%M).sql"; mkdir -p backups
ids_c="$(cut -f1 "$tmp/chron.hits" | paste -sd, -)"; ids_m="$(cut -f1 "$tmp/mem.hits" | paste -sd, -)"
{
  echo "-- SW-1 Altlasten, Phase $phase, $(date '+%d.%m.%Y %H:%M') – zurückspielen: mysql acore_characters < diese Datei"
  for x in "mod_pbc_chronicle:$ids_c" "mod_pbc_memories:$ids_m"; do
    tab="${x%%:*}"; ids="${x#*:}"; [ -n "$ids" ] || continue
    docker exec "$db" sh -c "mysqldump -uroot -p\"\$MYSQL_ROOT_PASSWORD\" --default-character-set=utf8mb4 --no-create-info --skip-triggers --compact acore_characters $tab --where='id in ($ids)'" 2>/dev/null
  done
} > "$ziel"
[ -n "$ids_c" ] && echo "delete from mod_pbc_chronicle where id in ($ids_c);" | sql
[ -n "$ids_m" ] && echo "delete from mod_pbc_memories where id in ($ids_m);" | sql
echo "gesichert in $ziel und gelöscht"
