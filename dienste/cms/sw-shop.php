<?php
/*
 * Plugin Name: SW Punkte-Shop
 * Description: Punkte-Shop mit Ruhmespunkten (Verdienen: sw-ruhm.php), schlanke Kasse für virtuelle Artikel,
 *              deutsche Texte für acore-cms, Guthaben-Shortcode [sw_guthaben].
 */
defined('ABSPATH') || exit;

// Verdienen (Spielzeit u. a.): sw-ruhm.php

// ---------------------------------------------------------------- Guthaben
function sw_balance_html(): string {
    if (!is_user_logged_in() || !function_exists('mycred_get_users_balance')) {
        return '';
    }
    return esc_html(mycred()->format_creds(mycred_get_users_balance(get_current_user_id())));
}
add_shortcode('sw_guthaben', 'sw_balance_html');

// ---------------------------------------------------------------- Kasse
// Nur virtuelle Artikel: keine Rechnungsadresse, nur E-Mail
add_filter('woocommerce_checkout_fields', function ($fields) {
    if (function_exists('WC') && WC()->cart && !WC()->cart->needs_shipping()) {
        foreach (array_keys($fields['billing']) as $k) {
            if ($k !== 'billing_email') {
                unset($fields['billing'][$k]);
            }
        }
        unset($fields['order']['order_comments']);
    }
    return $fields;
});
add_filter('woocommerce_enable_order_notes_field', '__return_false');

// Konto-Navigation: WooCommerce übersetzt „Dashboard“ nicht (Barrierefreiheits-/Sprachprüfung SW-783)
add_filter('woocommerce_account_menu_items', function ($items) {
    if (isset($items['dashboard'])) $items['dashboard'] = 'Übersicht';
    return $items;
}, 20);

// Bestellungen mit Ruhmespunkten sind sofort erledigt (virtuell, Lieferung per Spielpost)
add_filter('woocommerce_payment_complete_order_status', function ($status, $order_id, $order) {
    return ($order && $order->get_payment_method() === 'mycred') ? 'completed' : $status;
}, 10, 3);

// Hinweis, wenn das Guthaben nicht reicht (myCred blendet die Zahlungsart dann einfach aus)
add_action('woocommerce_review_order_before_payment', function () {
    if (!is_user_logged_in() || !function_exists('mycred_get_users_balance') || !WC()->cart) {
        return;
    }
    $bal = (float) mycred_get_users_balance(get_current_user_id());
    $total = (float) WC()->cart->get_total('edit');
    if ($bal < $total) {
        wc_print_notice(sprintf('Deine Ruhmespunkte (%s) reichen für diese Bestellung nicht. Wie du mehr bekommst, steht unter <a href="' . esc_url(home_url('/ruhm/')) . '">Ruhm verdienen</a>.',
            mycred()->format_creds($bal)), 'notice');
    }
});

// Rechnung (SW-363, Vorlage theme-sw/woocommerce/checkout/review-order.php): unter „Gesamt“ Guthaben und Rest nach dem Kauf.
// Die Zeile von myCred („Dein Guthaben“ ohne Rest) wird verschluckt; ihre Prüfung (Zahlungsart aus bei zu wenig Ruhm) läuft weiter.
add_action('woocommerce_review_order_after_order_total', fn() => ob_start(), 9);
add_action('woocommerce_review_order_after_order_total', function () {
    ob_end_clean();
    if (!is_user_logged_in() || !function_exists('mycred_get_users_balance') || !WC()->cart) return;
    $bal = (float) mycred_get_users_balance(get_current_user_id());
    $rest = $bal - (float) WC()->cart->get_total('edit');
    $fmt = fn($v) => esc_html(mycred()->format_creds($v));
    echo '<tr class="sw-rechnung-guthaben"><th>Dein Guthaben</th><td>' . $fmt($bal) . '</td></tr>';
    echo $rest >= 0
        ? '<tr class="sw-rechnung-rest"><th>Danach übrig</th><td>' . $fmt($rest) . '</td></tr>'
        : '<tr class="sw-rechnung-rest is-fehlt"><th>Es fehlen</th><td>' . $fmt(-$rest) . '</td></tr>';
}, 11);

// ---------------------------------------------------------------- Deutsche Texte für acore-cms
add_filter('gettext_acore-wp-plugin', function ($t, $text) {
    static $de = [
        'Or send it as a present for: ' => 'Oder als Geschenk an diesen Charakter schicken: ',
        'Show details' => 'Details anzeigen',
        'No character selected. Please select a character and try again.' => 'Bitte wähle einen Charakter aus.',
        'You must be logged to buy it!' => 'Bitte melde dich an, um einzukaufen.',
        'Sorry, the server seems to be offline, try again later!' => 'Der Spielserver ist gerade nicht erreichbar. Bitte versuch es später noch einmal.',
        // Übersetzungs-Audit 21.11.2026: alles, was Spieler im Shop, im Warenkorb und an der Kasse sehen
        'The server seems to be offline, try again later!' => 'Der Spielserver ist gerade nicht erreichbar. Bitte versuch es später noch einmal.',
        'You must be logged in to buy it!' => 'Bitte melde dich an, um einzukaufen.',
        'Gift Service' => 'Als Geschenk',
        'Character to gift this service to:' => 'Charakter, der den Dienst geschenkt bekommt:',
        'Gift to a character (optional — leave blank to unlock for your own account):' => 'An einen Charakter verschenken (optional – leer lassen, um es für dein eigenes Konto freizuschalten):',
        'Select a character!' => 'Bitte wähle einen Charakter aus.',
        'No item selected' => 'Kein Gegenstand ausgewählt.',
        'This character is not in your account!' => 'Dieser Charakter gehört nicht zu deinem Konto.',
        'This character is not available in your account!' => 'Dieser Charakter ist auf deinem Konto nicht verfügbar.',
        'This character is banned!' => 'Dieser Charakter ist gesperrt.',
        'This account is banned!' => 'Dieses Konto ist gesperrt.',
        'Account not found. Please reconnect and try again.' => 'Konto nicht gefunden. Bitte melde dich neu an und versuch es noch einmal.',
        'Destination account is banned!' => 'Das Empfängerkonto ist gesperrt.',
        'Destination account not valid!' => 'Das Empfängerkonto ist ungültig.',
        'Recipient account is banned.' => 'Das Empfängerkonto ist gesperrt.',
        'Recipient character is banned.' => 'Der Empfänger-Charakter ist gesperrt.',
        'Recipient character not found.' => 'Den Empfänger-Charakter gibt es nicht.',
        'Restorable item not found for that character.' => 'Für diesen Charakter gibt es diesen Gegenstand nicht zum Zurückholen.',
        'Restoring sold or disenchanted items is not available.' => 'Verkaufte oder entzauberte Gegenstände lassen sich nicht zurückholen.',
        'The character is not a guild master.' => 'Dieser Charakter ist kein Gildenmeister.',
        'Race (optional)' => 'Volk (optional)',
        'Gender (optional)' => 'Geschlecht (optional)',
        'Random' => 'Zufällig',
        'Male' => 'Männlich',
        'Female' => 'Weiblich',
        'Human' => 'Mensch', 'Dwarf' => 'Zwerg', 'Nightelf' => 'Nachtelf', 'Gnome' => 'Gnom', 'Draenei' => 'Draenei',
        'Orc' => 'Orc', 'Undead' => 'Untoter', 'Tauren' => 'Tauren', 'Troll' => 'Troll', 'Bloodelf' => 'Blutelf', 'Goblin' => 'Goblin',
    ];
    return $de[$text] ?? $t;
}, 10, 2);

// ---------------------------------------------------------------- Produktseite: „Category:“ und „SKU:“ (Übersetzungs-Audit 21.11.2026)
// Die WooCommerce-Blockvorlage single-product.html hat das Präfix „Category: “ fest drin (das de_DE-Paket greift dort nicht),
// die Artikelnummer ist ein interner Code (itemsend_…) und gehört nicht auf die Seite.
add_filter('render_block_data', function ($block) {
    if (($block['blockName'] ?? '') === 'core/post-terms' && ($block['attrs']['prefix'] ?? '') === 'Category: ') {
        $block['attrs']['prefix'] = 'Kategorie: ';
    }
    return $block;
});
add_filter('render_block_woocommerce/product-sku', '__return_empty_string');

// ---------------------------------------------------------------- Shop-Einleitung
function sw_shop_intro_html(): string {
    $rate = function_exists('sw_ruhm_rate') ? sw_ruhm_rate() : 10;
    $txt = 'Bezahlt wird mit <strong>Ruhmespunkten</strong>, nicht mit Geld. Du verdienst sie im Spiel: <strong>' . $rate . '</strong> pro Stunde Spielzeit '
         . '(an Festtagen doppelt), für Stufen, Erfolge, Bosse, ' . ((!function_exists('sw_system_an') || sw_system_an('belagerung')) ? 'Stadtbelagerungen ' : '') . 'und geworbene Freunde – '
         . '<a href="' . esc_url(home_url('/ruhm/')) . '">alle Wege im Überblick</a>. '
         . 'Gegenstände kommen per Post zu dem Charakter, den du beim Kauf auswählst; <a href="' . esc_url(is_wp_error($dl = get_term_link('dienste', 'product_cat')) ? home_url('/shop/') : $dl) . '">Dienste</a> werden direkt auf dem Server ausgeführt.';
    if (($z = sw_shop_zeitalter()) < 3) {
        $txt .= ' Angeboten wird, was es im laufenden Zeitalter (' . SW_SHOP_ZEITALTER[$z] . ') gibt; mit dem nächsten Zeitalter kommt Neues dazu.';
    }
    if (is_user_logged_in()) {
        $txt .= ' Dein Guthaben: <strong>' . sw_balance_html() . '</strong>.';
    } else {
        $txt .= ' <a href="' . esc_url(wp_login_url(get_permalink(wc_get_page_id('shop')))) . '">Melde dich an</a>, um einzukaufen.';
    }
    return '<p class="sw-shop-intro">' . $txt . '</p>';
}

// Kategorien als Reiter über dem Sortiment (Reihenfolge aus shop-catalog.json, Termmeta "order")
function sw_shop_cats_html(): string {
    $cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true, 'parent' => 0, 'orderby' => 'meta_value_num', 'meta_key' => 'order']);
    if (is_wp_error($cats) || !$cats) return '';
    $cur = is_product_category() ? (int) get_queried_object_id() : 0;
    $a = fn($url, $label, $n, $on) => '<a href="' . esc_url($url) . '"' . ($on ? ' class="is-active" aria-current="page"' : '') . '>'
        . esc_html($label) . ($n !== null ? ' <span>' . (int) $n . '</span>' : '') . '</a>';
    $h = '<nav class="sw-shop-cats" aria-label="Kategorien">' . $a(get_permalink(wc_get_page_id('shop')), 'Alles', null, !$cur);
    $n = sw_shop_cat_counts(); // nur Ware des laufenden Zeitalters
    foreach ($cats as $c) {
        if ($c->slug === 'uncategorized' || $c->slug === 'unkategorisiert') continue;
        if (!($n[(int) $c->term_id] ?? 0) && $cur !== (int) $c->term_id) continue;
        $h .= $a(get_term_link($c), $c->name, $n[(int) $c->term_id] ?? 0, $cur === (int) $c->term_id);
    }
    return $h . '</nav>';
}

add_action('woocommerce_before_shop_loop', function () {
    if (is_shop()) {
        echo sw_shop_intro_html();
    }
    if (is_shop() || is_product_category()) {
        echo sw_shop_cats_html();
    }
}, 5);

// Ganze Kategorie auf einer Seite statt Blättern (größtes Fach: Haustiere)
add_filter('loop_shop_per_page', fn() => 160);

// ---------------------------------------------------------------- Kauf nur über die Produktseite
// acore-cms braucht dort die Charakterwahl; "In den Warenkorb" in der Übersicht würde ohne Charakter bestellen
// Auf der Produktseite gilt der Kauf-Button nur für das Produkt selbst, nicht für "Ähnliche Produkte"
function sw_is_main_product($product): bool {
    return $product && is_product() && (int) get_queried_object_id() === (int) $product->get_id();
}
function sw_needs_character($product): bool {
    $sku = $product ? (string) $product->get_sku() : '';
    return (bool) preg_match('/^(itemsend_|char-|guild-|transmog-|item-restoration|name-unlock|smartstone_|carboncopy)/', $sku);
}
add_filter('woocommerce_product_add_to_cart_url', function ($url, $product) {
    return (!sw_is_main_product($product) && sw_needs_character($product)) ? $product->get_permalink() : $url;
}, 10, 2);
add_filter('woocommerce_product_add_to_cart_text', function ($text, $product) {
    return (!sw_is_main_product($product) && sw_needs_character($product)) ? 'Auswählen' : $text;
}, 10, 2);
add_filter('woocommerce_product_add_to_cart_description', function ($text, $product) {
    return (!sw_is_main_product($product) && sw_needs_character($product)) ? sprintf('„%s“ auswählen', $product->get_name()) : $text;
}, 10, 2);
add_filter('woocommerce_product_supports', function ($supports, $feature, $product) {
    return ($feature === 'ajax_add_to_cart' && sw_needs_character($product)) ? false : $supports;
}, 10, 3);

// ---------------------------------------------------------------- Kasse & Bestellung: Texte
add_filter('woocommerce_order_button_text', fn() => 'Mit Ruhmespunkten bezahlen');
// myCred hängt die Danke-Meldung zweimal ein (zwei Zahlungs-Integrationen) – nur die erste ausgeben, mit Guthaben danach (SW-363)
add_filter('mycred_woo_thank_you_message', function () {
    static $schon = false;
    if ($schon) return '';
    $schon = true;
    $bal = is_user_logged_in() && function_exists('mycred_get_users_balance') ? ' Dein Guthaben jetzt: <strong>' . esc_html(mycred()->format_creds(mycred_get_users_balance(get_current_user_id()))) . '</strong>.' : '';
    return '<p>Die Ruhmespunkte wurden von deinem Guthaben abgezogen.' . $bal . ' Gegenstände sind per Post unterwegs; Charakter-Dienste gelten beim nächsten Einloggen.</p>';
});
// Bestellbestätigung: „× 1“ weglassen, Spalten wie auf der Kasse
add_filter('woocommerce_order_item_quantity_html', fn($html, $item) => $item && (int) $item->get_quantity() === 1 ? '' : $html, 10, 2);
add_filter('render_block_woocommerce/order-confirmation-totals', fn($html) => strtr($html, [
    '<th class="wc-block-order-confirmation-totals__product">Produkt</th>' => '<th class="wc-block-order-confirmation-totals__product">Artikel</th>',
    '<th class="wc-block-order-confirmation-totals__total">Gesamtsumme</th>' => '<th class="wc-block-order-confirmation-totals__total">Preis</th>',
    'scope="row">Gesamt:</th>' => 'scope="row">Gesamt</th>',
]));
add_filter('gettext_mycred', function ($t, $text) {
    return $text === 'Your account has successfully been charged.'
        ? 'Die Ruhmespunkte wurden von deinem Guthaben abgezogen.' : $t;
}, 10, 2);

// Warenkorb: Angaben von acore-cms auf Deutsch, ohne Item-ID und externen Link
add_filter('woocommerce_get_item_data', function ($data) {
    $out = [];
    foreach ((array) $data as $row) {
        $name = $row['name'] ?? ($row['key'] ?? '');
        if (in_array($name, ['Item', 'Details'], true)) {
            continue;
        }
        if ($name === 'Character') {
            $row['name'] = 'Charakter';
            if (isset($row['key'])) {
                $row['key'] = 'Charakter';
            }
        }
        $out[] = $row;
    }
    return $out;
}, 50);

// Bestellung: nur den Charakter zeigen, interne Felder ausblenden
add_filter('woocommerce_order_item_get_formatted_meta_data', function ($meta) {
    foreach ($meta as $id => $m) {
        if ($m->key === 'acore_char_name') {
            $m->display_key = 'Charakter';
        } elseif ($m->key === 'acore_msg_dest' && trim((string) $m->value) !== '') {
            $m->display_key = 'Nachricht';
        } elseif (strpos($m->key, 'acore_') === 0) {
            unset($meta[$id]);
        }
    }
    return $meta;
});

// ---------------------------------------------------------------- Produktseite: Herkunft, 3D, Wissensdatenbank, Dienste
/** Spiel-ID eines Post-Artikels (SKU itemsend_<id>), sonst 0. */
function sw_shop_item_id($product): int {
    $sku = $product ? (string) $product->get_sku() : '';
    return preg_match('/^itemsend_(\d+)$/', $sku, $m) ? (int) $m[1] : 0;
}
function sw_shop_is_service($product): bool {
    return $product && sw_needs_character($product) && !sw_shop_item_id($product);
}

/** Wie ein Dienst abläuft – je SKU, damit niemand „kommt per Post“ erwartet, wo nichts verschickt wird. */
function sw_shop_service_steps(string $sku): array {
    $login = 'Beim nächsten Einloggen öffnet sich das passende Fenster in der Charakterauswahl.';
    return [
        'char-change-name'      => ['Charakter auswählen', 'Mit Ruhm bezahlen', $login . ' Dort gibst du den neuen Namen ein.'],
        'char-change-customize' => ['Charakter auswählen', 'Mit Ruhm bezahlen', $login . ' Du wählst Aussehen, Geschlecht und auf Wunsch einen neuen Namen.'],
        'char-change-race'      => ['Charakter auswählen', 'Mit Ruhm bezahlen', $login . ' Du wählst ein anderes Volk deiner Fraktion; Stufe, Ausrüstung und Quests bleiben.'],
        'char-change-faction'   => ['Charakter auswählen', 'Mit Ruhm bezahlen', $login . ' Du wechselst die Fraktion; Ruf und fraktionsgebundene Gegenstände werden umgewandelt.'],
        'guild-rename'          => ['Gildenmeister-Charakter und neuen Namen angeben', 'Mit Ruhm bezahlen', 'Die Gilde heißt sofort anders – auch für alle Mitglieder.'],
        'char-restore-delete'   => ['Gelöschten Charakter aus der Liste wählen', 'Mit Ruhm bezahlen', 'Der Charakter steht sofort wieder in deiner Charakterauswahl.'],
        'item-restoration'      => ['Charakter und Gegenstand wählen', 'Mit Ruhm bezahlen', 'Der Gegenstand kommt per Post zu diesem Charakter zurück.'],
    ][$sku] ?? [];
}

add_action('woocommerce_single_product_summary', function () {
    global $product;
    if (!$product) return;
    $id = sw_shop_item_id($product);
    $links = [];
    if ($id && function_exists('sw_wdb_item_url') && ($u = sw_wdb_item_url($id))) {
        $links[] = '<a href="' . esc_url($u) . '">📖 In der Wissensdatenbank</a>';
    }
    if ($id && function_exists('sw_bo_url')) {
        $links[] = '<a href="' . esc_url(add_query_arg(['ware' => $id], home_url('/boerse/angebote/'))) . '">Im Auktionshaus suchen</a>';
    }
    if ($links) echo '<p class="sw-shop-links">' . implode(' <span aria-hidden="true">·</span> ', $links) . '</p>';
    if (sw_shop_is_service($product) && ($st = sw_shop_service_steps((string) $product->get_sku()))) {
        echo '<div class="sw-shop-steps"><strong>So läuft der Dienst ab</strong><ol>';
        foreach ($st as $s) echo '<li>' . esc_html($s) . '</li>';
        echo '</ol><p>Kein Paket, keine Wartezeit: Der Dienst wird direkt auf dem Server ausgeführt, sobald die Bestellung bezahlt ist.</p></div>';
    }
}, 25);

// 3D-Ansicht unter dem Produktbild (echte Spielmodelle, lokal unter /zam3d/, nur nach Antippen)
add_action('woocommerce_product_thumbnails', function () {
    global $product;
    $d = $product ? (int) get_post_meta($product->get_id(), '_sw_npc', true) : 0;
    if ($d && function_exists('sw_npc_box')) {
        echo '<div class="sw-shop-3d"><p class="sw-shop-3d-title">So sieht es im Spiel aus</p>' . sw_npc_box($d, $product->get_name(), 'tap', 'sw-shop-3d-box') . '</div>';
    }
    $w = $product ? (string) get_post_meta($product->get_id(), '_sw_wear', true) : '';
    if ($w !== '' && preg_match('/^\d+,\d+$/', $w)) {
        // Darstellung wie im Spiel (Wrath-Daten, lokal unter /zam3d/ – werkzeuge/zam_lokal.py); sonst die Katalog-Darstellung,
        // die werkzeuge/zam_lokal_mehr.py ebenfalls lokal ablegt
        if (($iid = sw_shop_item_id($product)) && function_exists('sw_p_wrath_display') && ($wd = sw_p_wrath_display($iid))) {
            $w = explode(',', $w)[0] . ',' . $wd;
        }
        $races = ['1,0' => 'Mensch ♂', '1,1' => 'Mensch ♀', '3,0' => 'Zwerg ♂', '3,1' => 'Zwerg ♀', '4,0' => 'Nachtelf ♂', '4,1' => 'Nachtelf ♀',
            '7,1' => 'Gnom ♀', '11,1' => 'Draenei ♀', '2,0' => 'Orc ♂', '2,1' => 'Orc ♀', '5,0' => 'Untoter ♂', '6,0' => 'Tauren ♂', '8,0' => 'Troll ♂', '10,1' => 'Blutelf ♀'];
        $opt = '';
        foreach ($races as $k => $l) $opt .= '<option value="' . $k . '">' . esc_html($l) . '</option>';
        echo '<div class="sw-wear3d" data-sw-wear="' . esc_attr($w) . '"><p class="sw-shop-3d-title">So sieht es im Spiel aus</p>'
            . '<div class="sw-wear3d-stage"><span class="npc3d-hint">3D-Ansicht an einer Spielfigur</span></div>'
            . '<div class="sw-wear3d-bar"><label class="screen-reader-text" for="sw-wear3d-v">Volk</label><select id="sw-wear3d-v">' . $opt . '</select>'
            . '<button type="button" class="sw-wear3d-go">In 3D ansehen</button></div></div>';
    }
}, 30);
add_action('wp_enqueue_scripts', function () {
    if (function_exists('is_woocommerce') && is_woocommerce() && function_exists('sw_sw_asset')) {
        wp_enqueue_style('sw-shop', sw_sw_asset('shop.css'), [], null);
    }
    if (function_exists('is_product') && is_product() && function_exists('sw_sw_asset')) {
        wp_enqueue_script('sw-npc3d', sw_sw_asset('npc3d.js'), ['jquery'], null, true);
        wp_enqueue_script('sw-shop3d', sw_sw_asset('shop3d.js'), ['jquery'], null, true);
        wp_enqueue_style('sw-ehre', sw_sw_asset('ehre.css'), [], null);
    }
});

// Suche über dem Sortiment
add_action('woocommerce_before_shop_loop', function () {
    if (!is_shop() && !is_product_category() && !is_search()) return;
    $q = get_search_query();
    echo '<form class="sw-shop-search" role="search" method="get" action="' . esc_url(home_url('/')) . '">'
        . '<label class="screen-reader-text" for="sw-shop-s">Im Shop suchen</label>'
        . '<input id="sw-shop-s" type="search" name="s" value="' . esc_attr($q) . '" placeholder="Im Shop suchen, z. B. Katze, Wappenrock …">'
        . '<input type="hidden" name="post_type" value="product"><button type="submit">Suchen</button></form>';
}, 6);

// Dienste-Kategorie: kurzer Hinweis oben
add_action('woocommerce_before_shop_loop', function () {
    if (is_product_category('dienste')) {
        echo '<p class="sw-shop-intro">Dienste werden nicht verschickt, sondern direkt auf dem Server ausgeführt: Charakter wählen, mit Ruhm bezahlen – '
            . 'Namens-, Aussehens-, Volks- und Fraktionswechsel greifen beim nächsten Einloggen, alles andere sofort.</p>';
    }
}, 5);

// ---------------------------------------------------------------- Nur Ware des laufenden Zeitalters
// Jeder Artikel trägt sein Zeitalter (Meta _sw_zeitalter: 1 Classic, 2 TBC, 3 WotLK – aus shop-catalog.json, siehe dort).
// Artikel eines späteren Zeitalters sind ausgeblendet (Übersicht, Kategorien, Suche, Store-API, Sitemap, Produkt-URL → 404)
// und nicht kaufbar (auch nicht per ?add-to-cart= oder aus einem alten Warenkorb). Gelöscht wird nichts: Wechselt das
// Zeitalter, sind sie von selbst wieder da. Ohne Meta (Dienste) immer im Shop; selbst angelegte itemsend_-Artikel ohne
// Meta bekommen das Zeitalter grob aus der Item-ID (Grenzen wie in AHBot.lua).

const SW_SHOP_ZEITALTER = [1 => 'Classic', 2 => 'The Burning Crusade', 3 => 'Wrath of the Lich King'];

/** Laufendes Zeitalter (1–3) aus der Höchststufe der Website (sw_wg_phase: bis 60 Classic, bis 70 TBC, sonst WotLK).
 *  Ist die Phase gerade nicht lesbar, gilt das zuletzt bekannte, sonst Classic (lieber zu wenig als zu viel).
 *  Filter sw_shop_zeitalter, z. B. zum Testen: add_filter('sw_shop_zeitalter', fn() => 1). */
function sw_shop_zeitalter(): int {
    $max = function_exists('sw_wg_phase') ? (int) (sw_wg_phase()['max'] ?? 0) : 0;
    if ($max > 0) {
        $z = $max <= 60 ? 1 : ($max <= 70 ? 2 : 3);
        if ((int) get_option('sw_shop_zeitalter') !== $z) update_option('sw_shop_zeitalter', $z, true);
    } else {
        $z = (int) get_option('sw_shop_zeitalter', 1) ?: 1;
    }
    return max(1, min(3, (int) apply_filters('sw_shop_zeitalter', $z)));
}

/** Zeitalter je Produkt-ID (nur Artikel mit Zeitalter; Dienste fehlen). */
function sw_shop_zeitalter_alle(): array {
    $m = wp_cache_get('zeitalter', 'sw_shop');
    if (is_array($m)) return $m;
    global $wpdb;
    $rows = $wpdb->get_results("SELECT p.ID, z.meta_value AS z, s.meta_value AS sku FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->postmeta} z ON z.post_id = p.ID AND z.meta_key = '_sw_zeitalter'
        LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_sku'
        WHERE p.post_type = 'product'", ARRAY_A);
    $m = [];
    foreach ((array) $rows as $r) {
        $z = (int) $r['z'];
        if (!$z && preg_match('/^itemsend_(\d+)$/', (string) $r['sku'], $x)) $z = $x[1] >= 39657 ? 3 : ($x[1] >= 24284 ? 2 : 1);
        if ($z) $m[(int) $r['ID']] = $z;
    }
    wp_cache_set('zeitalter', $m, 'sw_shop', 300);
    return $m;
}
add_action('updated_post_meta', fn($mid, $pid, $key) => $key === '_sw_zeitalter' && wp_cache_delete('zeitalter', 'sw_shop'), 10, 3);
add_action('added_post_meta', fn($mid, $pid, $key) => $key === '_sw_zeitalter' && wp_cache_delete('zeitalter', 'sw_shop'), 10, 3);

/** Produkt-IDs, die im laufenden Zeitalter noch nicht zu haben sind oder die kein eigener Charakter benutzen kann (SW-360). */
function sw_shop_ausgeblendet(): array {
    $jetzt = sw_shop_zeitalter();
    return array_values(array_unique(array_merge(array_keys(array_filter(sw_shop_zeitalter_alle(), fn($z) => $z > $jetzt)), sw_shop_unbrauchbar())));
}
function sw_shop_zu_frueh(int $pid): bool {
    return (sw_shop_zeitalter_alle()[$pid] ?? 0) > sw_shop_zeitalter();
}
function sw_shop_ist_ausgeblendet(int $pid): bool {
    return sw_shop_zu_frueh($pid) || in_array($pid, sw_shop_unbrauchbar(), true);
}

/** Gilt die Sperre in dieser Anfrage? Ja für Besucher (Seiten, Ajax, Store-API, öffentliche REST-Routen); nein im WP-Admin,
 *  in WP-CLI (Katalog-Abgleich) und für Shop-Verwalter auf der Verwaltungs-REST-API (wc/v3, wp/v2 im Editor). */
function sw_shop_sperre_aktiv(): bool {
    if (defined('WP_CLI') && WP_CLI) return (bool) apply_filters('sw_shop_sperre_cli', false);
    if (is_admin() && !wp_doing_ajax()) return false;
    if (defined('REST_REQUEST') && REST_REQUEST) {
        $route = (string) ($GLOBALS['wp']->query_vars['rest_route'] ?? '');
        if (!str_starts_with($route, '/wc/store') && current_user_can('edit_products')) return false;
    }
    return true;
}

// Listen, Suche, Kategorien, Store-API, Sitemap, Produkt-URL (Hauptabfrage leer → 404)
add_action('pre_get_posts', function ($q) {
    if ($q->get('sw_alle_zeitalter') || !sw_shop_sperre_aktiv()) return;
    $pt = $q->get('post_type');
    $pt = $pt === '' || $pt === null ? ['any'] : (array) $pt;
    if (!array_intersect($pt, ['product', 'any'])) return;
    if ($weg = sw_shop_ausgeblendet()) $q->set('post__not_in', array_merge((array) $q->get('post__not_in'), $weg));
});
add_filter('woocommerce_related_products', fn($ids) => sw_shop_sperre_aktiv() ? array_values(array_diff((array) $ids, sw_shop_ausgeblendet())) : $ids, 20);
add_filter('woocommerce_product_is_visible', fn($v, $pid) => $v && !(sw_shop_sperre_aktiv() && sw_shop_ist_ausgeblendet((int) $pid)), 20, 2);

// Store-API: einzelnes Produkt per ID oder Slug
add_filter('rest_request_before_callbacks', function ($res, $handler, $req) {
    if (is_wp_error($res) || !preg_match('#^/wc/store(?:/v\d+)?/products/#', (string) $req->get_route()) || !sw_shop_sperre_aktiv()) return $res;
    $pid = (int) $req['id'];
    if (!$pid && ($slug = (string) $req['slug']) !== '' && ($p = get_page_by_path($slug, OBJECT, 'product'))) $pid = (int) $p->ID;
    return $pid && sw_shop_ist_ausgeblendet($pid)
        ? new WP_Error('woocommerce_rest_product_invalid_id', 'Ungültige Produkt-ID.', ['status' => 404]) : $res;
}, 10, 3);

// Nicht kaufbar: Warenkorb (Formular, ?add-to-cart=, Store-API) und alte Warenkörbe (WooCommerce entfernt sie beim Laden)
add_filter('woocommerce_is_purchasable', fn($ok, $product) => $ok && !($product && sw_shop_sperre_aktiv()
    && sw_shop_ist_ausgeblendet((int) ($product->get_parent_id() ?: $product->get_id()))), 20, 2);
add_filter('woocommerce_add_to_cart_validation', function ($ok, $pid) {
    if ($ok && sw_shop_sperre_aktiv() && sw_shop_ist_ausgeblendet((int) $pid)) {
        if (sw_shop_zu_frueh((int) $pid)) {
            $z = SW_SHOP_ZEITALTER[sw_shop_zeitalter_alle()[(int) $pid]] ?? '';
            wc_add_notice('Diesen Artikel gibt es im Shop erst ab ' . esc_html($z) . '.', 'error');
        } else {
            wc_add_notice('Keiner deiner Charaktere erfüllt die Voraussetzungen für diesen Gegenstand.', 'error');
        }
        return false;
    }
    return $ok;
}, 5, 2);

/** Sichtbare Artikel je Kategorie (für die Reiter; die Term-Zählung von WordPress kennt das Zeitalter nicht). */
function sw_shop_cat_counts(): array {
    global $wpdb;
    $weg = sw_shop_sperre_aktiv() ? array_map('intval', sw_shop_ausgeblendet()) : [];
    $not = $weg ? ' AND p.ID NOT IN (' . implode(',', $weg) . ')' : '';
    $out = [];
    foreach ((array) $wpdb->get_results("SELECT tt.term_id, COUNT(DISTINCT p.ID) AS n FROM {$wpdb->term_relationships} tr
        JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
        JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'
        WHERE 1 = 1$not GROUP BY tt.term_id", ARRAY_A) as $r) $out[(int) $r['term_id']] = (int) $r['n'];
    return $out;
}

// ---------------------------------------------------------------- Nur Ware, die ein eigener Charakter tragen/benutzen kann (SW-360)
// Gegenstände mit Anforderungen (Stufe, Volk, Klasse, Beruf, Ruf, Zauber aus acore_world.item_template) sind für Angemeldete
// ausgeblendet, wenn KEIN Charakter des Kontos sie erfüllt – wie die Zeitalter-Sperre (Liste, Suche, Produkt-URL, Kauf).
// Fehlende Ruhmespunkte blenden nichts aus. Gäste sehen alles. In der Charakterwahl stehen nur passende Charaktere.

const SW_SHOP_RUFRANG = [0 => -42000, 1 => -6000, 2 => -3000, 3 => 0, 4 => 3000, 5 => 9000, 6 => 21000, 7 => 42000];

/** Anforderungen je Produkt-ID (nur itemsend_-Artikel, die welche haben). */
function sw_shop_anforderungen(): array {
    static $m = null;
    if (is_array($m)) return $m;
    $m = get_transient('sw_shop_anf');
    if (is_array($m)) return $m;
    $m = [];
    global $wpdb;
    $ids = [];
    foreach ((array) $wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'itemsend\\_%'", ARRAY_A) as $r) {
        if (preg_match('/^itemsend_(\d+)/', (string) $r['meta_value'], $x)) $ids[(int) $x[1]][] = (int) $r['post_id'];
    }
    $db = $ids && function_exists('sw_lm_connect') ? sw_lm_connect() : null;
    if (!$db) return $m;   // ohne Spieldatenbank nichts ausblenden (und nichts zwischenspeichern)
    $n = sw_lm_db_names();
    foreach (sw_lm_rows($db, "SELECT entry, RequiredLevel AS lvl, AllowableClass AS klasse, AllowableRace AS volk, RequiredSkill AS skill,
            RequiredSkillRank AS skillrang, RequiredReputationFaction AS ruf, RequiredReputationRank AS rufrang, requiredspell AS zauber
        FROM {$n['world']}.item_template WHERE entry IN (" . implode(',', array_keys($ids)) . ")") as $r) {
        $a = array_map('intval', $r);
        $a['klasse'] = $a['klasse'] > 0 && ($a['klasse'] & 1535) !== 1535 ? $a['klasse'] : 0;   // alle 10 Klassen = keine Einschränkung
        $a['volk'] = $a['volk'] > 0 && ($a['volk'] & 1791) !== 1791 ? $a['volk'] : 0;           // alle 10 Völker
        if ($a['lvl'] <= 1 && !$a['klasse'] && !$a['volk'] && !$a['skill'] && !$a['ruf'] && !$a['zauber']) continue;
        foreach ($ids[$a['entry']] as $pid) $m[$pid] = $a;
    }
    mysqli_close($db);
    set_transient('sw_shop_anf', $m, 12 * HOUR_IN_SECONDS);
    return $m;
}

/** Charaktere des angemeldeten Kontos (nicht gelöscht, nicht gesperrt) samt Berufen/Ruf/Zaubern, die Artikel verlangen.
 *  null = nicht angemeldet, kein Spielkonto, Konto gesperrt oder Datenbank weg (dann wird nichts ausgeblendet). */
function sw_shop_konto_chars(): ?array {
    static $c = false;
    if ($c !== false) return $c;
    $c = null;
    if (!is_user_logged_in() || !function_exists('sw_lm_connect') || !($db = sw_lm_connect())) return $c;
    $n = sw_lm_db_names();
    $u = mysqli_real_escape_string($db, wp_get_current_user()->user_login);
    $acc = sw_lm_rows($db, "SELECT a.id, (SELECT COUNT(*) FROM {$n['auth']}.account_banned b WHERE b.id = a.id AND b.active = 1) AS gesperrt
        FROM {$n['auth']}.account a WHERE UPPER(a.username) = UPPER('$u') LIMIT 1")[0] ?? null;
    if (!$acc || (int) $acc['gesperrt']) { mysqli_close($db); return $c; }
    $c = [];
    foreach (sw_lm_rows($db, "SELECT c.guid, c.name, c.race, c.class, c.gender, c.level FROM {$n['char']}.characters c
        WHERE c.account = " . (int) $acc['id'] . " AND c.deleteInfos_Account IS NULL
          AND NOT EXISTS (SELECT 1 FROM {$n['char']}.character_banned cb WHERE cb.guid = c.guid AND cb.active = 1)
        ORDER BY c.level DESC, c.name") as $r) {
        $r = ['guid' => (int) $r['guid'], 'name' => $r['name'], 'race' => (int) $r['race'], 'class' => (int) $r['class'],
            'gender' => (int) $r['gender'], 'level' => (int) $r['level'], 'skill' => [], 'ruf' => [], 'zauber' => []];
        $c[$r['guid']] = $r;
    }
    $anf = sw_shop_anforderungen();
    if ($c && $anf) {
        $g = implode(',', array_keys($c));
        $want = fn($k) => implode(',', array_unique(array_filter(array_map(fn($a) => (int) $a[$k], $anf)))) ?: '0';
        foreach (sw_lm_rows($db, "SELECT guid, skill, value FROM {$n['char']}.character_skills WHERE guid IN ($g) AND skill IN (" . $want('skill') . ")") as $r)
            $c[(int) $r['guid']]['skill'][(int) $r['skill']] = (int) $r['value'];
        foreach (sw_lm_rows($db, "SELECT guid, faction, standing FROM {$n['char']}.character_reputation WHERE guid IN ($g) AND faction IN (" . $want('ruf') . ")") as $r)
            $c[(int) $r['guid']]['ruf'][(int) $r['faction']] = (int) $r['standing'];
        foreach (sw_lm_rows($db, "SELECT guid, spell FROM {$n['char']}.character_spell WHERE guid IN ($g) AND spell IN (" . $want('zauber') . ")") as $r)
            $c[(int) $r['guid']]['zauber'][(int) $r['spell']] = true;
    }
    mysqli_close($db);
    return $c;
}

/** Erfüllt der Charakter die Anforderungen? Ruf: gespeicherter Stand gegen die Rangschwelle (Grundruf des Volks nicht eingerechnet). */
function sw_shop_char_passt(array $ch, array $a): bool {
    if ($ch['level'] < $a['lvl']) return false;
    if ($a['klasse'] && !($a['klasse'] & (1 << ($ch['class'] - 1)))) return false;
    if ($a['volk'] && !($a['volk'] & (1 << ($ch['race'] - 1)))) return false;
    if ($a['skill'] && ($ch['skill'][$a['skill']] ?? 0) < max(1, $a['skillrang'])) return false;
    if ($a['ruf'] && ($ch['ruf'][$a['ruf']] ?? -PHP_INT_MAX) < (SW_SHOP_RUFRANG[$a['rufrang']] ?? 0)) return false;
    if ($a['zauber'] && empty($ch['zauber'][$a['zauber']])) return false;
    return true;
}

/** Produkt-IDs, die kein Charakter des angemeldeten Kontos benutzen kann (leer für Gäste). */
function sw_shop_unbrauchbar(): array {
    static $m = null;
    if (is_array($m)) return $m;
    $chars = sw_shop_konto_chars();
    $m = [];
    if ($chars === null) return $m;
    foreach (sw_shop_anforderungen() as $pid => $a) {
        $ok = false;
        foreach ($chars as $ch) if ($ok = sw_shop_char_passt($ch, $a)) break;
        if (!$ok) $m[] = (int) $pid;
    }
    return $m;
}

/** Aufgeräumte Charakterwahl für die Produktseite (ersetzt FieldElements::charList, siehe patches/0002).
 *  false = das Plugin rendert selbst (gelöschte Charaktere für die Wiederherstellung). */
function sw_shop_char_list(string $username, bool $deleted): bool {
    if ($deleted) return false;
    $out = static function (string $html): bool { echo '<div class="sw-charwahl">' . $html . '</div>'; return true; };
    if (!is_user_logged_in()) {
        return $out('<p class="sw-charwahl-hinweis">Zum Kaufen bitte <a href="' . esc_url(wp_login_url(get_permalink())) . '">anmelden</a> oder <a href="'
            . esc_url(wp_registration_url()) . '">registrieren</a>.</p>');
    }
    $chars = sw_shop_konto_chars();
    if ($chars === null) return false;   // kein Spielkonto/gesperrt/DB weg: Meldungen des Plugins
    if (!$chars) return $out('<p class="sw-charwahl-hinweis">Leg zuerst im Spiel einen Charakter an.</p>');
    global $product;
    $a = $product ? (sw_shop_anforderungen()[$product->get_id()] ?? null) : null;
    $passend = $a ? array_filter($chars, fn($ch) => sw_shop_char_passt($ch, $a)) : $chars;
    if (!$passend) return $out('<p class="sw-charwahl-hinweis">Keiner deiner Charaktere erfüllt die Voraussetzungen.</p>');
    $base = defined('ACORE_URL_PLG') ? ACORE_URL_PLG . 'web/assets/' : '';
    $opt = '';
    foreach ($passend as $ch) {
        $txt = $ch['name'] . ' – Stufe ' . $ch['level'] . ' ' . (SW_P_RACE[$ch['race']] ?? '') . ' ' . (SW_P_CLASS[$ch['class']][0] ?? '');
        $opt .= '<option value="' . $ch['guid'] . '" data-charicon="' . esc_url($base . 'race/' . $ch['race'] . ($ch['gender'] ? 'f' : 'm') . '.webp')
            . '" data-classicon="' . esc_url($base . 'class/' . $ch['class'] . '.webp') . '">' . esc_html(trim($txt)) . '</option>';
    }
    $erster = reset($passend);
    $weg = count($chars) - count($passend);
    $html = '<label for="acore_char_sel">Für welchen Charakter?</label><div class="sw-charwahl-zeile"><span class="sw-charwahl-bilder" aria-hidden="true">'
        . '<img id="char-icon" alt="" src="' . esc_url($base . 'race/' . $erster['race'] . ($erster['gender'] ? 'f' : 'm') . '.webp') . '">'
        . '<img id="class-icon" alt="" src="' . esc_url($base . 'class/' . $erster['class'] . '.webp') . '"></span>'
        . '<select id="acore_char_sel" class="acore_char_sel" name="acore_char_sel">' . $opt . '</select></div>'
        . ($weg ? '<p class="sw-charwahl-hinweis">' . ($weg === 1 ? 'Ein Charakter erfüllt' : $weg . ' Charaktere erfüllen') . ' die Voraussetzungen nicht und fehl' . ($weg === 1 ? 't' : 'en') . ' hier.</p>' : '')
        . '<script>document.getElementById("acore_char_sel").addEventListener("change",function(){var o=this.selectedOptions[0];'
        . 'document.getElementById("char-icon").src=o.dataset.charicon;document.getElementById("class-icon").src=o.dataset.classicon;});</script>';
    return $out($html);
}

// Kauf für einen eigenen Charakter, der die Anforderungen nicht erfüllt (Formular manipuliert/alter Tab) – Geschenke gehen durch
add_filter('woocommerce_add_to_cart_validation', function ($ok, $pid) {
    $a = sw_shop_anforderungen()[(int) $pid] ?? null;
    $guid = (int) ($_REQUEST['acore_char_sel'] ?? 0);
    if (!$ok || !$a || !$guid || trim((string) ($_REQUEST['acore_char_dest'] ?? '')) !== '') return $ok;
    $ch = (sw_shop_konto_chars() ?? [])[$guid] ?? null;
    if ($ch && !sw_shop_char_passt($ch, $a)) {
        wc_add_notice(esc_html($ch['name']) . ' erfüllt die Voraussetzungen für diesen Gegenstand nicht.', 'error');
        return false;
    }
    return $ok;
}, 6, 2);
