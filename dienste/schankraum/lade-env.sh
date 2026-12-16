#!/bin/sh
# Lädt die Geheimnisse des Schankraums beim START des Containers statt beim Anlegen: compose liest env_file-Dateien, bevor `init` sie bei
# der ersten Installation erzeugt hat (RabbitMQ legte dann seinen Benutzer ohne Passwort an). Die Dateien liegen in daten/schankraum und sind
# unter /schankraum eingebunden. Die erste Datei muss da sein (der Start wartet bis zu 2 Minuten darauf, init schreibt sie), weitere sind
# freiwillig (schankraum.env legt erst der Abgleich an). Format wie bei Docker: KEY=Wert, Werte dürfen Leerzeichen enthalten.
#   Aufruf: lade-env.sh <Datei> [<Datei> …] -- <Befehl> [Argumente …]
PATH="$PATH:/sr"   # /sr/sleep: busybox aus dem Werkzeug-Volume, für Images ohne eigene Werkzeuge
erste="$1"; n=0
while [ ! -f "/schankraum/$erste" ] && [ "$n" -lt 120 ]; do n=$((n + 1)); sleep 1; done
[ -f "/schankraum/$erste" ] || echo "lade-env: /schankraum/$erste fehlt (init gelaufen?) – starte ohne" >&2
while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do
  if [ -f "/schankraum/$1" ]; then
    while IFS= read -r zeile || [ -n "$zeile" ]; do
      case "$zeile" in ''|'#'*) ;; *=*) export "$zeile" ;; esac
    done < "/schankraum/$1"
  fi
  shift
done
[ "$#" -gt 0 ] && shift
exec "$@"
