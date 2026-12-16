#!/usr/bin/env bash
# Config wie map_setup in sw, nur mit dem DB-Container. Den MySQL-Benutzer legt der Container db-users an.
set -euo pipefail
# Geheimnisse dieses Dienstes laden (erzeugt von init; eingebunden ist nur der eigene Unterordner)
if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi
[ -n "${PLAYERMAP_DB_PASS:-}" ] || { echo "PLAYERMAP_DB_PASS fehlt in .env" >&2; exit 1; }
# Spieleserver über den Compose-Dienstnamen „world“: die Regel steht hinter den DB-Namen, sonst würde = 'world' zu acore_world
sed -e 's/^\$language *= "english"/$language = "german"/' \
    -e "s/'PASSWORD'/'$PLAYERMAP_DB_PASS'/g" -e "s/= 'root'/= 'playermap'/g" \
    -e "s/127\.0\.0\.1:3306/db:3306/g" \
    -e "s/^\(\$server\[1\]\['addr_wan'\] *= *\)'127\.0\.0\.1'/\1'${SW_REALM_ADDRESS:-127.0.0.1}'/" \
    -e "s/= 'auth'/= 'acore_auth'/" -e "s/= 'world'/= 'acore_world'/" -e "s/= 'characters'/= 'acore_characters'/" \
    -e "s/^\(\$server\[1\]\['addr'\] *= *\)'127\.0\.0\.1'/\1'world'/" \
    config/playermap_config.php.conf > config/playermap_config.php
# display_errors=0: PHP-Deprecations landen sonst in den JS-Antworten
exec php -d display_errors=0 -d log_errors=1 -S 0.0.0.0:80
