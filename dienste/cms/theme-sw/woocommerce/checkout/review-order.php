<?php
/**
 * Rechnung auf der Kasse (SW-363) – ersetzt woocommerce/templates/checkout/review-order.php.
 * Nur virtuelle Artikel mit Ruhm: kein Versand, keine Steuern, keine doppelte Zwischensumme. Je Artikel der Charakter darunter,
 * Menge nur ab 2. Unter „Gesamt“ hängt sw-shop.php Guthaben und Rest nach dem Kauf an (woocommerce_review_order_after_order_total).
 *
 * @version 11.2.2
 */
defined('ABSPATH') || exit;
?>
<table class="shop_table woocommerce-checkout-review-order-table sw-rechnung">
	<thead>
		<tr><th class="product-name">Artikel</th><th class="product-total">Preis</th></tr>
	</thead>
	<tbody>
		<?php
		do_action('woocommerce_review_order_before_cart_contents');
		foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
			$_product = apply_filters('woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key);
			if (!$_product || !$_product->exists() || $cart_item['quantity'] <= 0 || !apply_filters('woocommerce_checkout_cart_item_visible', true, $cart_item, $cart_item_key)) {
				continue;
			}
			$angaben = array_filter(array_map('trim', explode("\n", wp_strip_all_tags(wc_get_formatted_cart_item_data($cart_item, true)))));
			?>
			<tr class="<?php echo esc_attr(apply_filters('woocommerce_cart_item_class', 'cart_item', $cart_item, $cart_item_key)); ?>">
				<td class="product-name">
					<span class="sw-rechnung-name"><?php echo wp_kses_post(apply_filters('woocommerce_cart_item_name', $_product->get_name(), $cart_item, $cart_item_key)); ?></span>
					<?php if ($cart_item['quantity'] > 1) : ?><span class="product-quantity">× <?php echo (int) $cart_item['quantity']; ?></span><?php endif; ?>
					<?php if ($angaben) : ?><span class="sw-rechnung-angaben"><?php echo esc_html(implode(' · ', $angaben)); ?></span><?php endif; ?>
				</td>
				<td class="product-total"><?php echo apply_filters('woocommerce_cart_item_subtotal', WC()->cart->get_product_subtotal($_product, $cart_item['quantity']), $cart_item, $cart_item_key); // phpcs:ignore ?></td>
			</tr>
			<?php
		}
		do_action('woocommerce_review_order_after_cart_contents');
		?>
	</tbody>
	<tfoot>
		<?php foreach (WC()->cart->get_coupons() as $code => $coupon) : ?>
			<tr class="cart-discount coupon-<?php echo esc_attr(sanitize_title($code)); ?>">
				<th><?php wc_cart_totals_coupon_label($coupon); ?></th>
				<td><?php wc_cart_totals_coupon_html($coupon); ?></td>
			</tr>
		<?php endforeach; ?>
		<?php foreach (WC()->cart->get_fees() as $fee) : ?>
			<tr class="fee"><th><?php echo esc_html($fee->name); ?></th><td><?php wc_cart_totals_fee_html($fee); ?></td></tr>
		<?php endforeach; ?>
		<?php do_action('woocommerce_review_order_before_order_total'); ?>
		<tr class="order-total">
			<th>Gesamt</th>
			<td><?php wc_cart_totals_order_total_html(); ?></td>
		</tr>
		<?php do_action('woocommerce_review_order_after_order_total'); ?>
	</tfoot>
</table>
