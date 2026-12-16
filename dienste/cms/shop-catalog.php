<?php
/*
 * Sortiment des Punkte-Shops mit /opt/sw-shop/shop-catalog.json abgleichen (init.sh, bei jedem Start; wp eval-file).
 *  - fehlende Kategorien und Artikel anlegen; vorhandene Artikel behalten Preis/Text aus dem WP-Admin
 *  - beim Versionswechsel des Katalogs: Kategorie und Reihenfolge der bekannten Artikel neu setzen
 *  - Meta _sw_npc = Kreatur-Darstellung für die 3D-Ansicht (model.npc im Katalog)
 *  - Meta _sw_zeitalter = 1 Classic, 2 TBC, 3 WotLK (zeitalter im Katalog); sw-shop.php blendet Artikel späterer Zeitalter aus
 *  - Produktbild aus /opt/sw-shop/images/<sku>.jpg, ersetzt, sobald sich die Datei ändert (md5);
 *    eigene alte Bilder (auch die Symbol-Bilder aus Version 1) werden gelöscht
 */
defined('ABSPATH') || exit;
if (!function_exists('wc_get_product_id_by_sku')) {
    WP_CLI::warning('WooCommerce nicht aktiv – Sortiment übersprungen');
    return;
}
$dir = '/opt/sw-shop';
$cat = json_decode((string) file_get_contents("$dir/shop-catalog.json"), true);
if (!$cat) {
    WP_CLI::warning('shop-catalog.json fehlt oder ist ungültig');
    return;
}
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$version = (int) $cat['version'];
$migrate = (int) get_option('sw_shop_catalog_version', 1) < $version;
$mail = 'Kommt per Post zu dem Charakter, den du beim Kauf auswählst.';

$terms = [];
foreach ($cat['categories'] as $i => [$slug, $name]) {
    $t = get_term_by('slug', $slug, 'product_cat');
    $id = $t ? (int) $t->term_id : (int) (wp_insert_term($name, 'product_cat', ['slug' => $slug])['term_id'] ?? 0);
    if ($id) {
        update_term_meta($id, 'order', $i);
        if ($t && $t->name !== $name) wp_update_term($id, 'product_cat', ['name' => $name]);
    }
    $terms[$slug] = $id;
}

$created = $imaged = 0;
foreach ($cat['products'] as $i => $p) {
    $pid = (int) wc_get_product_id_by_sku($p['sku']);
    $new = !$pid;
    $prod = $new ? new WC_Product_Simple() : wc_get_product($pid);
    if (!$prod) continue;
    if ($new) {
        $prod->set_sku($p['sku']);
        $prod->set_name($p['name']);
        $prod->set_status('publish');
        $prod->set_virtual(true);
        $prod->set_regular_price((string) $p['price']);
        $prod->set_short_description($p['desc'] . (str_starts_with($p['sku'], 'itemsend_') ? " $mail" : ''));
        $prod->set_sold_individually(empty($p['multi'])); // Menge nur bei Verbrauchsgütern (Elixier, Feuerwerk)
        $prod->set_catalog_visibility('visible');
        $prod->set_reviews_allowed(false);
        $created++;
    }
    if ($new || $migrate) {
        $prod->set_category_ids([$terms[$p['cat']]]);
        $prod->set_menu_order($i);
        if (!$new && str_starts_with($p['sku'], 'itemsend_')) {
            // Texte aus Version 1 ("Haustier: …") gegen die neuen tauschen
            $prod->set_short_description($p['desc'] . " $mail");
        }
    }
    $pid = $prod->save();
    // echtes Spielmodell für die 3D-Ansicht auf der Produktseite (sw-shop.php)
    $npc = (int) ($p['model']['npc'] ?? 0);
    if ($npc) update_post_meta($pid, '_sw_npc', $npc); else delete_post_meta($pid, '_sw_npc');
    $wear = !empty($p['model']['wear']) ? (int) $p['model']['slot'] . ',' . (int) $p['model']['wear'] : '';
    if ($wear !== '') update_post_meta($pid, '_sw_wear', $wear); else delete_post_meta($pid, '_sw_wear');
    $za = ['classic' => 1, 'tbc' => 2, 'wotlk' => 3][$p['zeitalter'] ?? ''] ?? 0;
    if ($za) update_post_meta($pid, '_sw_zeitalter', $za); else delete_post_meta($pid, '_sw_zeitalter');

    $file = "$dir/images/{$p['sku']}.jpg";
    if (!is_readable($file)) continue;
    $md5 = md5_file($file);
    if (get_post_meta($pid, '_sw_img_md5', true) === $md5) continue;
    $old = (int) get_post_thumbnail_id($pid);
    $tmp = wp_tempnam($file);
    copy($file, $tmp);
    $att = media_handle_sideload(['name' => sanitize_title($p['sku']) . '.jpg', 'tmp_name' => $tmp], $pid, $p['name']);
    if (is_wp_error($att)) {
        @unlink($tmp);
        WP_CLI::warning("Bild {$p['sku']}: " . $att->get_error_message());
        continue;
    }
    update_post_meta($att, '_wp_attachment_image_alt', $p['name']);
    update_post_meta($att, '_sw_shop_img', 1);
    set_post_thumbnail($pid, $att);
    update_post_meta($pid, '_sw_img_md5', $md5);
    // altes eigenes Bild entfernen (Version-1-Symbole hatten keine Markierung, gehörten aber auch uns)
    if ($old && $old !== $att && (get_post_meta($old, '_sw_shop_img', true) || preg_match('#/(\d+|char-change-[a-z]+)(-\d+)?\.png$#', (string) get_attached_file($old)))) {
        wp_delete_attachment($old, true);
    }
    $imaged++;
}

if ($migrate) {
    // alte Sammelkategorie "Gegenstände" entfernen, wenn leer
    $g = get_term_by('slug', 'gegenstaende', 'product_cat');
    if ($g && !(new WP_Query(['post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => 1,
            'tax_query' => [['taxonomy' => 'product_cat', 'terms' => $g->term_id]]]))->have_posts()) {
        wp_delete_term($g->term_id, 'product_cat');
    }
    update_option('sw_shop_catalog_version', $version);
}
if ($created || $imaged || $migrate) {
    WP_CLI::log("[cms] Shop-Sortiment v$version: $created neu, $imaged Bilder aktualisiert");
}
