#!/usr/bin/env bash
# Prüft die Dateien, die Git aufnehmen würde, auf Blizzard-Inhalte, Geheimnisse und zu große Dateien.
# Aufruf im Projektordner: werkzeuge/git-pruefen.sh        (vor dem Commit: vorgemerkte + noch nicht vorgemerkte Dateien)
#                          werkzeuge/git-pruefen.sh --alle (alle verfolgten Dateien, so läuft es in der GitHub-Aktion)
# Exit 1 bei Funden. Freigegebene eigene Bilder (Entscheidung 16.12., .claude/docs/offen.md) meldet das Skript nicht.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

if [ "${1:-}" = "--alle" ]; then
  liste=$(git ls-files)
else
  liste=$( (git diff --cached --name-only --diff-filter=ACMR; git add --dry-run --all . | sed -n "s/^add '\(.*\)'$/\1/p") | sort -u)
fi

funde=0
melde() { echo "FUND: $1"; funde=$((funde + 1)); }

# 1. Endungen und Namen, die nur aus dem Spiel stammen können
spiel='\.(mpq|dll|exe|blp|dbc|db2|adt|wdt|wdl|wmo|m2|skin|anim|bone|vmtile|vmtree|vmo|mmtile|mmap)$'
schriften='(^|/)(morpheus|frizqt__|friz.*quadrata|skurri|arialn)\.ttf$'
while IFS= read -r f; do
  [ -n "$f" ] || continue
  if echo "$f" | grep -qiE "$spiel"; then melde "Spieldatei: $f"; fi
  if echo "$f" | grep -qiE "$schriften"; then melde "Client-Schrift: $f"; fi
  if echo "$f" | grep -qiE '(^|/)GlueXML/|(^|/)\.env$|\.(pem|key|p12)$'; then melde "Verboten: $f"; fi
  case "$f" in
    daten/*/.gitkeep|daten/wdb-lore/*|daten/wdb-wiki/*) ;;
    daten/*) melde "daten/ gehört nicht ins Git: $f" ;;
  esac
done <<< "$liste"

# 2. Größe: GitHub lehnt über 100 MB ab, ab 20 MB lieber nach daten/ oder ins Release-Paket
while IFS= read -r f; do
  [ -f "$f" ] || continue
  groesse=$(wc -c < "$f")
  if [ "$groesse" -gt 20000000 ]; then melde "Zu groß ($((groesse / 1000000)) MB): $f"; fi
done <<< "$liste"

# 3. Geheimnisse (nur Textdateien; Beispielwerte in .env.example sind leer oder Platzhalter)
muster='(sk-or-v1-[0-9a-f]{20,}|sk-ant-[A-Za-z0-9_-]{20,}|sk-[A-Za-z0-9]{32,}|gh[pousr]_[A-Za-z0-9]{30,}|AKIA[0-9A-Z]{16}|^-----BEGIN [A-Z ]*PRIVATE KEY-----|xox[baprs]-[A-Za-z0-9-]{10,})'
treffer=$(echo "$liste" | tr '\n' '\0' | xargs -0 grep -IlE "$muster" 2>/dev/null || true)
if [ -n "$treffer" ]; then
  while IFS= read -r f; do melde "Mögliches Geheimnis: $f"; done <<< "$treffer"
fi

anzahl=$(echo "$liste" | grep -c . || true)
if [ "$funde" -gt 0 ]; then
  echo "git-pruefen: $funde Fund(e) in $anzahl Dateien."
  exit 1
fi
echo "git-pruefen: $anzahl Dateien, keine Funde."
