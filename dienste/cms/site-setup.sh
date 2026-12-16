#!/usr/bin/env bash
# Einmalige Einrichtung der Website (von init.sh aufgerufen, solange wp-content/.sw-site-v1 fehlt):
# Theme, Start-/Spielen-/Neuigkeiten-Seite, erster Beitrag, deutsche Shop-Seiten. Danach gehört der Inhalt dem WP-Admin.
set -euo pipefail
cd /var/www/html
wpc() { wp --allow-root "$@"; }
C=/opt/sw-content

page_id() { wpc post list --post_type=page --name="$1" --field=ID --posts_per_page=1 2>/dev/null | head -1; }
ensure_page() { # slug title file
  local id; id="$(page_id "$1")"
  if [ -z "$id" ]; then
    if [ -n "${3:-}" ]; then
      id="$(wpc post create "$3" --post_type=page --post_status=publish --post_name="$1" --post_title="$2" --porcelain)"
    else
      id="$(wpc post create --post_type=page --post_status=publish --post_name="$1" --post_title="$2" --porcelain)"
    fi
  fi
  echo "$id"
}

wpc theme activate sw
wpc option update blogdescription "Deutscher WoW-3.3.5a-Server mit Spieler-Bots und KI-Begleitern" >/dev/null

start="$(ensure_page startseite "Startseite" "$C/startseite.html")"
ensure_page spielen "So geht's los" "$C/spielen.html" >/dev/null
news="$(ensure_page neuigkeiten "Neuigkeiten")"
wpc option update show_on_front page >/dev/null
wpc option update page_on_front "$start" >/dev/null
wpc option update page_for_posts "$news" >/dev/null

if [ -z "$(wpc post list --post_type=post --name=die-neue-website-ist-da --field=ID 2>/dev/null)" ]; then
  wpc post create "$C/news-willkommen.html" --post_type=post --post_status=publish \
    --post_name=die-neue-website-ist-da --post_title="Die neue Website ist da" >/dev/null
fi

# WooCommerce-Seiten wurden vor dem Sprachpaket angelegt → deutsche Titel
for p in "woocommerce_shop_page_id|Shop" "woocommerce_cart_page_id|Warenkorb" \
         "woocommerce_checkout_page_id|Kasse" "woocommerce_myaccount_page_id|Mein Shop-Konto"; do
  id="$(wpc option get "${p%%|*}" 2>/dev/null || true)"
  [ -n "$id" ] && [ "$id" != 0 ] && wpc post update "$id" --post_title="${p#*|}" >/dev/null || true
done

# myCred-„Reward Program“-Schaltfläche aus (Bild-URLs zeigten auf eine alte Adresse)
wpc option patch update mycred_loyalty_widget_settings general enableWidget false --format=json >/dev/null 2>&1 || true

wpc rewrite flush >/dev/null
touch wp-content/.sw-site-v1
echo "[cms] Website eingerichtet (Startseite $start, Neuigkeiten $news)"
