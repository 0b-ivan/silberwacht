#!/usr/bin/env bash
# Start des WordPress-CMS (sw-cms): WordPress beim ersten Start installieren, Plugins aktivieren,
# AzerothCore-Zugänge (DB + SOAP) bei jedem Start aus der Umgebung in die WP-Optionen schreiben, dann php-fpm.
set -euo pipefail
# Geheimnisse dieses Dienstes laden (erzeugt von init; eingebunden ist nur der eigene Unterordner)
if [ -f /geheim/env ]; then set -a; . /geheim/env; set +a; fi
if [ -f /ki/env ]; then set -a; . /ki/env; set +a; fi   # OpenRouter-Schlüssel aus dem Einrichtungsassistenten (Verwalter schreibt ihn)
cd /var/www/html

env_or() { local v="${!1:-}"; [ -n "$v" ] && printf "%s" "$v" || printf "%s" "$2"; }
wpc() { wp --allow-root --skip-themes "$@"; }
opt() { wpc option update "$1" "$2" >/dev/null; }

# Das offizielle WordPress-Image bekommt das DB-Passwort nur als Datei (WORDPRESS_DB_PASSWORD_FILE, nie zusammen mit der Variable);
# für dieses Skript liegt der Wert in einer eigenen, nicht exportierten Variable.
WORDPRESS_DB_PASSWORD="$(cat "${WORDPRESS_DB_PASSWORD_FILE:?WORDPRESS_DB_PASSWORD_FILE fehlt – hat der Dienst init gelaufen?}")"
: "${CMS_ADMIN_PASS:?CMS_ADMIN_PASS fehlt – hat der Dienst init gelaufen? (docker compose logs init)}"

# WP-URL folgt dem Host, mit dem man die Seite aufruft (localhost, LAN-IP, Domain).
# Hinter einem TLS-Proxy mit X-Forwarded-Proto wird https erkannt.
export WORDPRESS_CONFIG_EXTRA="
if (!empty(\$_SERVER['HTTP_X_FORWARDED_PROTO']) && \$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') { \$_SERVER['HTTPS'] = 'on'; }
if (!empty(\$_SERVER['HTTP_HOST'])) {
  define('WP_HOME', ((!empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . \$_SERVER['HTTP_HOST']);
  define('WP_SITEURL', WP_HOME);
}
define('DISALLOW_FILE_EDIT', true);
define('WP_AUTO_UPDATE_CORE', 'minor');
${WORDPRESS_CONFIG_EXTRA:-}"

# Offizieller Entrypoint: kopiert WordPress ins Volume und legt wp-config.php aus der Umgebung an
bash /usr/local/bin/docker-entrypoint.sh php-fpm -v >/dev/null

# AzerothCore-Plugin aus dem Image (bei jedem Start aktualisieren)
rm -rf wp-content/plugins/acore-wp-plugins
cp -a /opt/acore-wp-plugins wp-content/plugins/acore-wp-plugins
mkdir -p wp-content/mu-plugins && cp /opt/sw-mu-plugins/*.php wp-content/mu-plugins/
# SW-668: Redis-Objekt-Cache. Plugin aus dem Image; der Drop-in ist ein eigener Vorbau, der SW_REDIS_HOST aus der
# Umgebung liest (leer = kein Redis, dann lädt WordPress seinen eingebauten Cache und Transients liegen wieder in MariaDB).
rm -rf wp-content/plugins/redis-cache && cp -a /opt/sw-plugins/redis-cache wp-content/plugins/redis-cache
cp /opt/sw-redis/object-cache.php wp-content/object-cache.php
# SW-670: Schnellweg für Takt-Abfragen (/sw-takt.php?n=status|ticker|radio) – liest Redis ohne WordPress
cp /opt/sw-redis/sw-takt.php sw-takt.php
# SW-732: deutsche Seite, solange WordPress selbst im Wartungszustand ist (.maintenance bei automatischen Updates)
cp /opt/sw-wp/maintenance.php wp-content/maintenance.php
# Neue Funktionen (Schalter in sw-features.php): je Funktion eine Datei, geladen nur wenn nicht „aus“
rm -rf wp-content/mu-plugins/sw-features && mkdir -p wp-content/mu-plugins/sw-features
cp /opt/sw-features/* wp-content/mu-plugins/sw-features/ 2>/dev/null || true  # *.php + Daten (z. B. raetsel.json)
# Server-Theme (Child von Twenty Twenty-Five); Änderungen im Website-Editor liegen in der DB und bleiben
rm -rf wp-content/themes/sw && cp -a /opt/sw-theme wp-content/themes/sw

until php -r 'mysqli_report(MYSQLI_REPORT_OFF); exit(@mysqli_connect(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), file_get_contents(getenv("WORDPRESS_DB_PASSWORD_FILE")), getenv("WORDPRESS_DB_NAME")) ? 0 : 1);'; do
  echo "[cms] warte auf die Datenbank …"; sleep 3
done

url="$(env_or CMS_URL "http://$(env_or SW_REALM_ADDRESS localhost)")"
if ! wpc core is-installed 2>/dev/null; then
  echo "[cms] Erstinstallation ($url)"
  wpc core install --url="$url" --title="$(env_or CMS_TITLE 'Silberwacht')" \
    --admin_user="$(env_or CMS_ADMIN_USER admin)" --admin_password="$CMS_ADMIN_PASS" \
    --admin_email="$(env_or CMS_ADMIN_EMAIL admin@example.com)" --locale=de_DE --skip-email
  mkdir -p wp-content/languages/plugins && cp -a /opt/sw-languages/. wp-content/languages/   # aus dem Image, ohne Netz
  wpc site switch-language de_DE
  opt timezone_string Europe/Berlin
  opt date_format "j. F Y"
  opt time_format "H:i"
  opt users_can_register 1        # Registrierung auf der Seite = Spiel-Account (per SOAP)
  opt default_role subscriber
  opt default_comment_status closed
  wpc rewrite structure '/%postname%/' >/dev/null
  wpc post delete 1 2 --force >/dev/null 2>&1 || true   # "Hallo Welt!" und Beispielseite
fi

wpc plugin activate acore-wp-plugins >/dev/null || echo "[cms] WARNUNG: acore-wp-plugins ließ sich nicht aktivieren" >&2

# SW-668: Redis-Cache bei jedem Start leeren (nur Schlüssel cms:*). Stunde null und Rücksprung schreiben per SQL
# direkt in wp_options/wp_posts/wp_users und starten das CMS danach neu – ohne Leeren lieferte Redis den alten Stand.
if [ -n "${SW_REDIS_HOST:-}" ]; then
  wpc plugin activate redis-cache >/dev/null 2>&1 || true   # nur für „wp redis status“ und die Statusseite im WP-Admin
  if wpc eval '$c = $GLOBALS["wp_object_cache"] ?? null; exit($c && method_exists($c, "redis_status") && $c->redis_status() && wp_cache_flush() ? 0 : 1);' 2>/dev/null; then
    echo "[cms] Redis-Objekt-Cache an (${SW_REDIS_HOST}), beim Start geleert"
  else
    echo "[cms] WARNUNG: Redis ${SW_REDIS_HOST} nicht erreichbar – Website läuft ohne dauerhaften Cache" >&2
  fi
else
  wpc plugin deactivate redis-cache >/dev/null 2>&1 || true
  echo "[cms] Redis-Objekt-Cache aus (SW_REDIS_HOST leer)"
fi

# Zusatz-Plugins einmalig (Shop/Punkte, wie im acore-cms-Original); CMS_PLUGINS="" schaltet das ab
if [ ! -f wp-content/.sw-plugins-done ]; then
  ok=1
  for p in $(env_or CMS_PLUGINS "woocommerce mycred"); do
    if ! wpc plugin is-installed "$p" 2>/dev/null; then
      if [ -d "/opt/sw-plugins/$p" ]; then cp -a "/opt/sw-plugins/$p" "wp-content/plugins/$p"   # Golden Image
      else wpc plugin install "$p" || { ok=0; continue; }; fi                                   # andere Plugins: Netz
    fi
    wpc plugin activate "$p" || ok=0
  done
  cp -a /opt/sw-languages/plugins/. wp-content/languages/plugins/ 2>/dev/null || true
  [ "$ok" = 1 ] && touch wp-content/.sw-plugins-done
fi

# Website-Inhalte einmalig anlegen (danach im WP-Admin pflegen)
[ -f wp-content/.sw-site-v1 ] || bash /usr/local/bin/sw-cms-site-setup.sh || echo "[cms] WARNUNG: Website-Einrichtung fehlgeschlagen" >&2
# Neuigkeiten, auf die Werkstatt und Changelog fest verlinken: Slug|Titel|Datum, Text in content/news-<Slug>.html. Je einmalig, auch auf
# schon eingerichteten Seiten; ein vorhandener Beitrag bleibt, ein im WP-Admin gelöschter kommt nicht wieder (Merker in wp-content).
for p in "silberwacht-2-0|Silberwacht 2.0: Karte in Echtzeit, schnellere Website, Bilder statt Nullen|2026-12-13 11:13:59"; do
  IFS='|' read -r slug title datum <<< "$p"
  [ -f "wp-content/.sw-news-$slug" ] && continue
  if [ -z "$(wpc post list --post_type=post --name="$slug" --post_status=any --field=ID 2>/dev/null)" ]; then
    wpc post create "/opt/sw-content/news-$slug.html" --post_type=post --post_status=publish --post_name="$slug" \
      --post_title="$title" --post_date="$datum" >/dev/null || { echo "[cms] WARNUNG: Neuigkeit /$slug/ nicht angelegt" >&2; continue; }
    echo "[cms] Neuigkeit /$slug/ angelegt"
  fi
  touch "wp-content/.sw-news-$slug"
done
# Punkte-Shop einmalig (nur wenn WooCommerce und myCred aktiv sind)
if [ ! -f wp-content/.sw-shop-v1 ] && wpc plugin is-active woocommerce && wpc plugin is-active mycred; then
  bash /usr/local/bin/sw-cms-shop-setup.sh || echo "[cms] WARNUNG: Shop-Einrichtung fehlgeschlagen" >&2
fi
# Sortiment und Produktbilder aus shop-catalog.json (legt nur Fehlendes an, Preise gehören dem WP-Admin)
if wpc plugin is-active woocommerce 2>/dev/null; then
  wpc eval-file /opt/sw-shop/shop-catalog.php || echo "[cms] WARNUNG: Shop-Sortiment nicht abgeglichen" >&2
fi
# Seiten aus den Spieldaten (Shortcodes in sw-livemap.php/sw-portal.php), je einmalig: Slug|Titel|Shortcode
for p in "karte|Weltkarte|sw_karte" "chronik|Chronik|sw_chronik" "auktionshaus|Auktionshaus|sw_auktionshaus" \
         "kalender|Ereignis-Kalender|sw_kalender" "gilden|Gilden|sw_gilden" "charakter|Charakter|sw_charakter" \
         "gilde|Gilde|sw_gilde" "meine-charaktere|Meine Charaktere|sw_meine_charaktere" \
         "zeitung|Azeroth-Kurier|sw_zeitung_archiv" "stadtwache|Stadtwache|sw_stadtwache" "ruhm|Ruhm verdienen|sw_ruhm"; do
  IFS='|' read -r slug title sc <<< "$p"
  [ -n "$(wpc post list --post_type=page --name="$slug" --post_status=any --field=ID 2>/dev/null)" ] && continue
  printf '<!-- wp:shortcode -->\n[%s]\n<!-- /wp:shortcode -->\n' "$sc" > /tmp/sw-page.html
  wpc post create /tmp/sw-page.html --post_type=page --post_status=publish --post_name="$slug" --post_title="$title" >/dev/null \
    && echo "[cms] Seite /$slug/ angelegt"
done
rm -f /tmp/sw-page.html
# Umschreibregeln für /charakter/<Name>/ und /gilde/<Name>/
wpc rewrite flush >/dev/null 2>&1 || true

# Passwortfelder bei der Registrierung (mu-plugin sw-register.php) → acore-cms legt den Spiel-Account sofort an
opt alnuar_add_password_fields 1

# AzerothCore-Einstellungen (Einstellungen → ACore) – Quelle der Wahrheit ist .env
realm="$(env_or CMS_REALM_NAME 'Silberwacht')"
opt acore_realm_alias "$realm"
opt acore_org_name "$realm"
opt sw_soap_api_url "$(env_or SW_SOAP_API_URL http://soap-api:8080)"   # REST-Vermittler (dienste/soap-api); mit Schlüssel läuft sw_soap() darüber
opt sw_soap_api_key "$(env_or SW_SOAP_API_KEY '')"
opt acore_soap_host "$(env_or CMS_SOAP_HOST world)"
opt acore_soap_port "$(env_or CMS_SOAP_PORT 7878)"
opt acore_soap_user "$(env_or CMS_SOAP_USER '')"
opt acore_soap_pass "$(env_or CMS_SOAP_PASS '')"
for d in auth char world; do
  case $d in auth) n=acore_auth ;; char) n=acore_characters ;; world) n=acore_world ;; esac
  opt "acore_db_${d}_host" "${WORDPRESS_DB_HOST%%:*}"
  opt "acore_db_${d}_port" 3306
  opt "acore_db_${d}_user" "$WORDPRESS_DB_USER"
  opt "acore_db_${d}_pass" "$WORDPRESS_DB_PASSWORD"
  opt "acore_db_${d}_name" "$n"
done
[ -z "$(env_or CMS_SOAP_USER '')" ] && echo "[cms] WARNUNG: SW_SOAP_USER leer – Registrierung über WordPress legt dann keine Spiel-Accounts an" >&2

chown -R www-data:www-data wp-content
# Client-Berichte (features/clientberichte.php): eigenes Volume, gehört nach dem Anlegen root – nur die oberste Ebene
# umstellen (darunter legt PHP alles selbst als www-data an)
if [ -d /srv/clientberichte ]; then chown www-data:www-data /srv/clientberichte && chmod 0750 /srv/clientberichte; fi
# Schlüssel der mod-pbc-Tokens (pbc-Volume, nur root lesbar) für sw-apps.php (KI-Begleiter unter /begleiter/)
if [ -s /srv/pbc/http.key ]; then
  install -d -m 0750 -o root -g www-data /etc/sw
  install -m 0640 -o root -g www-data /srv/pbc/http.key /etc/sw/pbc-http.key
fi
# WP-Cron unabhängig von Besuchern (Ruhmespunkte, Zeitung …): stößt der Verwalter jede Minute an (Aufgabe cms-takt), keine Schleife mehr hier

echo "[cms] bereit"
exec "$@"
