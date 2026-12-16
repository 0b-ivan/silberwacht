#!/usr/bin/env bash
# Einmalige Einrichtung des Punkte-Shops (von init.sh aufgerufen, solange wp-content/.sw-shop-v1 fehlt):
# myCred-Punkte "Ruhmespunkte" (Verdienen: sw-ruhm.php), Regeln für Registrierung/Besuch, WooCommerce mit myCred als einziger Zahlungsart.
# Danach gehört alles dem WP-Admin (Produkte, Preise, Regeln).
set -euo pipefail
cd /var/www/html
wpc() { wp --allow-root "$@"; }
php_opt() { wpc eval "$1" >/dev/null; } # Arrays in Optionen setzen

# ---------------------------------------------------------------- Punkte (myCred)
php_opt '
$c = get_option("mycred_pref_core", []);
$c["name"] = ["singular" => "Ruhmespunkt", "plural" => "Ruhmespunkte"];
$c["before"] = ""; $c["after"] = "Ruhm";
$c["format"] = ["type" => "bigint", "decimals" => 0, "separators" => ["decimal" => ",", "thousand" => "."]];
update_option("mycred_pref_core", $c);

$a = get_option("mycred_pref_addons", []);
$a["active"] = array_values(array_unique(array_merge($a["active"] ?? [], ["gateway"])));
update_option("mycred_pref_addons", $a);

$h = get_option("mycred_pref_hooks", []);
$h["active"] = array_values(array_unique(array_merge($h["active"] ?? [], ["registration", "logging_in"])));
$h["hook_prefs"] = $h["hook_prefs"] ?? [];
$h["hook_prefs"]["registration"] = ["creds" => 100, "log" => "Willkommensbonus"];
$h["hook_prefs"]["logging_in"]   = ["creds" => 5, "log" => "Täglicher Besuch auf der Website", "limit" => "1/d"];
update_option("mycred_pref_hooks", $h);
'
# myCred führt nur Regeln aus, die in "installed" stehen – das füllt sonst erst ein Speichern im Admin
php_opt '
$m = new myCRED_Hooks_Module(); $m->set_settings();
$o = mycred_get_option("mycred_pref_hooks"); $o["installed"] = $m->get(false);
mycred_update_option("mycred_pref_hooks", $o);
'

# ---------------------------------------------------------------- WooCommerce
for kv in "woocommerce_coming_soon=no" "woocommerce_store_pages_only=no" \
          "woocommerce_currency=MYC" "woocommerce_currency_pos=right_space" "woocommerce_price_num_decimals=0" \
          "woocommerce_price_thousand_sep=." "woocommerce_price_decimal_sep=," \
          "woocommerce_default_country=DE" "woocommerce_calc_taxes=no" "woocommerce_ship_to_countries=disabled" \
          "woocommerce_enable_guest_checkout=no" "woocommerce_enable_checkout_login_reminder=yes" \
          "woocommerce_enable_signup_and_login_from_checkout=no" "woocommerce_enable_myaccount_registration=no" \
          "woocommerce_enable_reviews=no" "woocommerce_allow_tracking=no" "woocommerce_show_marketplace_suggestions=no" \
          "woocommerce_manage_stock=no" "woocommerce_cart_redirect_after_add=yes" "woocommerce_enable_coupons=no" \
          "woocommerce_checkout_privacy_policy_text=Deine Daten nutzen wir nur, um die Bestellung auszuführen." \
          "woocommerce_registration_privacy_policy_text="; do
  wpc option update "${kv%%=*}" "${kv#*=}" >/dev/null
done
php_opt '
foreach (["bacs","cheque","cod"] as $g) { $s = get_option("woocommerce_{$g}_settings", []); $s["enabled"] = "no"; update_option("woocommerce_{$g}_settings", $s); }
update_option("woocommerce_mycred_settings", [
  "enabled" => "yes", "title" => "Ruhmespunkte",
  "description" => "Der Betrag wird von deinen Ruhmespunkten abgezogen.",
  "log_template" => "Einkauf im Shop (Bestellung #%order_id%)",
  "log_template_refund" => "Erstattung für Bestellung #%order_id%",
  "point_type" => "mycred_default", "exchange_rate" => 1,
  "show_total" => "both", "total_label" => "Summe in Ruhmespunkten", "balance_format" => "Dein Guthaben",
  "profit_sharing_percent" => 0, "profit_sharing_log" => "", "profit_sharing_refund_log" => "",
]);
'

# Klassischer Warenkorb/Kasse: die Block-Kasse löst die Hooks von acore-cms (Lieferung) nicht aus
for p in "woocommerce_cart_page_id|woocommerce_cart" "woocommerce_checkout_page_id|woocommerce_checkout"; do
  id="$(wpc option get "${p%%|*}")"
  printf '<!-- wp:shortcode -->\n[%s]\n<!-- /wp:shortcode -->\n' "${p#*|}" > /tmp/sw-sc.html
  wpc post update "$id" /tmp/sw-sc.html >/dev/null
done
rm -f /tmp/sw-sc.html

# Sortiment und Produktbilder: shop-catalog.php (init.sh, bei jedem Start)

touch wp-content/.sw-shop-v1
echo "[cms] Punkte-Shop eingerichtet"
