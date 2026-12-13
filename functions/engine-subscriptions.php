<?php

/**
 * Subscriptions run by Økoskabet's own engine, not by WooCommerce Subscriptions.
 *
 * Marc, 6 December 2026: "Jeg vil rigtig gerne have vores egen motor med
 * også." Spireli has run it since 9 November in a plugin of its own; this is
 * the same, for any shop with this plugin.
 *
 * Who does what:
 *   - The shop marks the products that can be bought as a subscription, and
 *     the customer picks once or a rhythm on the product page. The rhythms and
 *     the discount are the ones the shop has switched on with Økoskabet
 *     (GET /api/v1/subscriptions/offer); without an offer there is no choice.
 *   - Frisbii Pay (Flatpay) takes the first payment in the checkout and saves
 *     the card, because the order says it holds a subscription.
 *   - When the order is paid and booked, the subscription is created in the
 *     engine (POST /api/v1/subscriptions) with the card, the lines at the
 *     price paid, and the order's own shipment as the first delivery. From
 *     then on the engine books every delivery and charges the card on the
 *     shop's own Frisbii account. WooCommerce makes no renewal orders.
 *   - The customer skips, pauses, changes rhythm and cancels under My account
 *     → Subscriptions, through the engine's own endpoints.
 *
 * Off until the shop turns it on (`_engine_subscriptions`). Against
 * production, a subscription books real shipments at every delivery, so the
 * choice is only shown where the card can be saved: Frisbii Pay's card
 * gateway is enabled. Against staging it is shown without, and a subscription
 * is created without a card, so the plan can be seen before the keys are in.
 *
 * A product WooCommerce Subscriptions sells is left to WooCommerce
 * Subscriptions (functions/subscription-renewals.php); the two never meet on
 * one product.
 *
 * @package okoskabet_woocommerce_plugin
 */

/** The setting that turns it all on. */
const OKO_ENGINE_SUBSCRIPTIONS_SETTING = '_engine_subscriptions';

/** Product meta: 'yes' when the product can be bought as a subscription. */
const OKO_ENGINE_SUBSCRIPTION_PRODUCT_META = '_okoskabet_subscription';

/** The rhythm on a cart item and, with a leading underscore, on an order line. */
const OKO_ENGINE_RHYTHM_KEY = 'okoskabet_rhythm';

/** Order meta: per rhythm, the engine's subscription id or why there is none. */
const OKO_ENGINE_ORDER_META = '_okoskabet_engine_subscriptions';

/** Order meta: how many times the order has waited for its first shipment. */
const OKO_ENGINE_TRIES_META = '_okoskabet_engine_subscription_tries';

/** User meta: the engine's subscriptions the customer has, as id => merchant id. */
const OKO_ENGINE_USER_META = '_okoskabet_engine_subscription_ids';

/** The My account endpoint. */
const OKO_ENGINE_ACCOUNT_ENDPOINT = 'abonnementer';

/** Frisbii Pay's card gateway: the one that saves a card the engine can charge. */
const OKO_ENGINE_CARD_GATEWAY = 'reepay_checkout';

/** How often a paid order waits ten minutes for its first shipment, at most. */
const OKO_ENGINE_MOST_TRIES = 12;

/** Has the shop turned subscriptions through Økoskabet on? */
function oko_engine_subscriptions_on(): bool
{
	return ! empty(o_get_settings()[OKO_ENGINE_SUBSCRIPTIONS_SETTING]);
}

/**
 * The account a product is sold under, as the checkout will route it.
 *
 * The same routing the order is sent with (oko_merchant_for_order()), so
 * the rhythms, the discount and staging are the account's that the
 * subscription is created under, not the default's.
 */
function oko_engine_product_merchant(int $product_id): array
{
	$resolved = \okoskabet_woocommerce_plugin\Integrations\Merchant_Router::resolve_for_product($product_id);

	return is_array($resolved['merchant'] ?? null) ? $resolved['merchant'] : o_get_merchant();
}

/** The account the cart is sent under. */
function oko_engine_cart_merchant(): array
{
	$resolved = \okoskabet_woocommerce_plugin\Integrations\Merchant_Router::resolve_for_cart();

	return is_array($resolved['merchant'] ?? null) ? $resolved['merchant'] : o_get_merchant();
}

/**
 * Must a subscription under this account have a saved card?
 *
 * Against production, yes: the engine charges it for every delivery after
 * the first. Against staging a subscription is created without one, so the
 * plan can be seen before the shop's Frisbii keys are in.
 */
function oko_engine_requires_card(array $merchant): bool
{
	return empty($merchant['staging']);
}

/**
 * Can the checkout save a card the engine can charge, where one is needed?
 *
 * Frisbii Pay's card gateway, enabled — read from its saved settings, which
 * WooCommerce autoloads, rather than by building every gateway.
 */
function oko_engine_can_save_card(array $merchant): bool
{
	if (! oko_engine_requires_card($merchant)) {
		return true;
	}

	$settings = get_option('woocommerce_' . OKO_ENGINE_CARD_GATEWAY . '_settings');

	return is_array($settings) && ($settings['enabled'] ?? '') === 'yes';
}

/**
 * A call to the engine under a merchant's key.
 *
 * @param array<string,mixed>      $merchant The account.
 * @param string                   $method   HTTP method.
 * @param string                   $path     Under the API root.
 * @param array<string,mixed>|null $body     Sent as JSON.
 * @return array{status:int, body:array<mixed>, error:string}
 */
function oko_engine_request(array $merchant, string $method, string $path, ?array $body = null, int $timeout = 20): array
{
	if (empty($merchant['api_key'])) {
		return array('status' => 0, 'body' => array(), 'error' => 'no_api_key');
	}

	$response = oko_api_request($merchant, $method, $path, $body === null ? null : (string) wp_json_encode($body), $timeout);
	if (is_wp_error($response)) {
		return array('status' => 0, 'body' => array(), 'error' => 'no_answer');
	}

	$status  = (int) wp_remote_retrieve_response_code($response);
	$decoded = json_decode((string) wp_remote_retrieve_body($response), true);
	$body    = is_array($decoded) ? $decoded : array();
	$error   = is_string($body['error'] ?? null) ? $body['error'] : 'http_' . $status;

	return array('status' => $status, 'body' => $body, 'error' => $status >= 300 ? $error : '');
}

/**
 * What the shop offers: the rhythms by value, the discount in percent, the
 * delivery types a subscription can have, and the freight on each delivery
 * by type, in kroner.
 *
 * The freight is what Økoskabet adds to every delivery it charges after the
 * first; the first is this order, and its freight is the checkout's own.
 *
 * Asked of Økoskabet and kept an hour. It is asked while a visitor waits, so
 * briefly, and when Økoskabet does not answer, the last offer it gave stands
 * for five minutes before it is asked again. No rhythms means no
 * subscription can be bought.
 *
 * @return array{rhythms:array<string,string>, discount:int, types:string[], shipping:array<string,float>}
 */
function oko_engine_offer(array $merchant): array
{
	$key    = 'oko_engine_offer_' . md5((string) ($merchant['id'] ?? '') . '|' . (string) ($merchant['api_key'] ?? ''));
	$cached = get_transient($key);
	if (is_array($cached) && isset($cached['rhythms'], $cached['discount'], $cached['types'], $cached['shipping'])) {
		return $cached;
	}

	$offer    = array('rhythms' => array(), 'discount' => 0, 'types' => array(), 'shipping' => array());
	$response = oko_engine_request($merchant, 'GET', '/api/v1/subscriptions/offer', null, 5);
	if ($response['status'] !== 200) {
		$last = get_option($key . '_last');
		// An offer kept from before the freight was asked has none.
		$last = is_array($last) && isset($last['rhythms'], $last['discount'], $last['types']) ? $last + array('shipping' => array()) : $offer;
		set_transient($key, $last, 5 * MINUTE_IN_SECONDS);

		return $last;
	}

	foreach ((array) ($response['body']['rhythms'] ?? array()) as $rhythm) {
		$value = is_array($rhythm) ? (string) ($rhythm['value'] ?? '') : '';
		$label = oko_engine_rhythm_label($value);
		if ($label !== '') {
			$offer['rhythms'][$value] = $label;
		}
	}
	$offer['discount'] = max(0, min(100, (int) ($response['body']['discount_percent'] ?? 0)));
	$offer['types']    = array_values(array_filter(array_map('strval', (array) ($response['body']['delivery_types'] ?? array()))));
	foreach ((array) ($response['body']['shipping'] ?? array()) as $type => $kroner) {
		if (in_array((string) $type, $offer['types'], true) && is_numeric($kroner) && (float) $kroner >= 0) {
			$offer['shipping'][(string) $type] = (float) $kroner;
		}
	}

	set_transient($key, $offer, HOUR_IN_SECONDS);
	update_option($key . '_last', $offer, false);

	return $offer;
}

/** An amount as the shop shows its prices, as plain text: "29,00 kr.". */
function oko_engine_kroner(float $kroner): string
{
	return html_entity_decode(wp_strip_all_tags(wc_price($kroner)), ENT_QUOTES, 'UTF-8');
}

/**
 * A sentence that may end in an amount, with one full stop: kroner written
 * "49,50 kr." already carry it, and "%s." would give them two.
 */
function oko_engine_sentence(string $sentence): string
{
	return (string) preg_replace('/\.\.$/u', '.', $sentence);
}

/**
 * The freight on the deliveries after the first, in words, or '' when there
 * is none. One price when every type costs the same; otherwise each type
 * that costs anything, by name.
 *
 * @param array<string,float> $shipping The offer's freight by delivery type.
 */
function oko_engine_shipping_text(array $shipping): string
{
	$priced = array_filter($shipping, static function (float $kroner): bool {
		return $kroner > 0;
	});
	if (! $priced) {
		return '';
	}

	if (count(array_unique($shipping)) === 1) {
		/* translators: %s: the freight, e.g. "29,00 kr.". */
		return oko_engine_sentence(sprintf(__('Freight on each delivery after the first: %s.', O_TEXTDOMAIN), oko_engine_kroner(reset($shipping))));
	}

	$names = array(
		/* translators: %s: the freight, e.g. "29,00 kr.". */
		'shed_reservation' => __('%s to an Økoskab', O_TEXTDOMAIN),
		/* translators: %s: the freight, e.g. "49,00 kr.". */
		'home_delivery'    => __('%s to your door', O_TEXTDOMAIN),
		/* translators: %s: the freight, e.g. "10,00 kr.". */
		'store_pickup'     => __('%s picked up in the shop', O_TEXTDOMAIN),
	);
	// Always a shed, the door, the shop, in that order, whatever order Økoskabet answered in.
	$parts = array();
	foreach ($names as $type => $name) {
		if (isset($priced[$type])) {
			$parts[] = sprintf($name, oko_engine_kroner($priced[$type]));
		}
	}

	/* translators: %s: the freight by delivery type, e.g. "29,00 kr. to an Økoskab, 49,00 kr. to your door". */
	return $parts ? oko_engine_sentence(sprintf(__('Freight on each delivery after the first: %s.', O_TEXTDOMAIN), implode(', ', $parts))) : '';
}

/**
 * "every 2 weeks" for `week:2`, or '' for a value the engine does not write.
 *
 * Days, weeks and months, as the engine's `Okoskabet.Subscriptions.Rhythm`
 * has them: a shop may offer every day or every other day.
 */
function oko_engine_rhythm_label(string $value): string
{
	if (! preg_match('/\A(day|week|month):([1-9][0-9]?)\z/', $value, $parts)) {
		return '';
	}

	$count = (int) $parts[2];
	if ($parts[1] === 'day') {
		if ($count === 1) {
			return __('every day', O_TEXTDOMAIN);
		}
		/* translators: %d: how many days between deliveries, 2 or more. */
		return sprintf(__('every %d days', O_TEXTDOMAIN), $count);
	}

	if ($parts[1] === 'week') {
		if ($count === 1) {
			return __('every week', O_TEXTDOMAIN);
		}
		/* translators: %d: how many weeks between deliveries, 2 or more. */
		return sprintf(__('every %d weeks', O_TEXTDOMAIN), $count);
	}

	if ($count === 1) {
		return __('every month', O_TEXTDOMAIN);
	}
	/* translators: %d: how many months between deliveries, 2 or more. */
	return sprintf(__('every %d months', O_TEXTDOMAIN), $count);
}

/** A date as the customer reads it, in the shop's language: "12 December". */
function oko_engine_date(string $date, bool $with_weekday = false): string
{
	$format = $with_weekday
		/* translators: PHP date format for a date with its weekday, e.g. "Friday 12 December". */
		? _x('l j F', 'subscription date with weekday', O_TEXTDOMAIN)
		/* translators: PHP date format for a date, e.g. "12 December". */
		: _x('j F', 'subscription date', O_TEXTDOMAIN);

	return (string) wp_date($format, (int) strtotime($date . ' 12:00'));
}

/**
 * Can this product be bought as a subscription through Økoskabet here?
 *
 * The shop has turned it on and marked the product (a variation by its
 * parent), the product is not one WooCommerce Subscriptions sells, and the
 * card can be saved.
 */
function oko_engine_product_takes_subscription($product): bool
{
	if (! $product instanceof \WC_Product || ! oko_engine_subscriptions_on()) {
		return false;
	}

	if ($product->is_type(array('subscription', 'variable-subscription', 'subscription_variation'))) {
		return false;
	}

	$holder = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : $product;

	return $holder instanceof \WC_Product
		&& $holder->get_meta(OKO_ENGINE_SUBSCRIPTION_PRODUCT_META, true) === 'yes'
		&& oko_engine_can_save_card(oko_engine_product_merchant($holder->get_id()));
}

/**
 * The rhythm a cart item is bought with, or '' for once.
 *
 * Only while the shop still sells the product so: a cart kept from before the
 * setting was switched off or the tick taken off the product is a one-time
 * purchase at the full price, not a discount and a saved card for a
 * subscription that is never created.
 */
function oko_engine_cart_item_rhythm(array $item): string
{
	$rhythm = is_string($item[OKO_ENGINE_RHYTHM_KEY] ?? null) ? $item[OKO_ENGINE_RHYTHM_KEY] : '';

	return $rhythm !== '' && oko_engine_product_takes_subscription($item['data'] ?? null) ? $rhythm : '';
}

/** Is there a subscription in the cart? */
function oko_engine_cart_has_subscription(): bool
{
	if (! function_exists('WC') || ! WC()->cart) {
		return false;
	}

	foreach (WC()->cart->get_cart() as $item) {
		if (oko_engine_cart_item_rhythm($item) !== '') {
			return true;
		}
	}

	return false;
}

// --- The product -------------------------------------------------------------

add_action('woocommerce_product_options_general_product_data', 'oko_engine_product_field');

/** The tick box on the product's General tab, only once the shop has turned it on. */
function oko_engine_product_field(): void
{
	if (! oko_engine_subscriptions_on()) {
		return;
	}

	woocommerce_wp_checkbox(array(
		'id'          => OKO_ENGINE_SUBSCRIPTION_PRODUCT_META,
		'label'       => __('Subscription through Økoskabet', O_TEXTDOMAIN),
		'description' => __('The customer can buy this product as a subscription, with the rhythms and the discount you have switched on with Økoskabet.', O_TEXTDOMAIN),
	));
}

add_action('woocommerce_admin_process_product_object', 'oko_engine_save_product_field');

/** Saved only while the box is shown, so turning the setting off forgets nothing. */
function oko_engine_save_product_field(\WC_Product $product): void
{
	if (! oko_engine_subscriptions_on()) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the product form's nonce.
	$product->update_meta_data(OKO_ENGINE_SUBSCRIPTION_PRODUCT_META, isset($_POST[OKO_ENGINE_SUBSCRIPTION_PRODUCT_META]) ? 'yes' : 'no');
}

add_action('woocommerce_before_add_to_cart_button', 'oko_engine_render_choice');

/** Once or a subscription, above the add-to-cart button. */
function oko_engine_render_choice(): void
{
	global $product;
	if (! oko_engine_product_takes_subscription($product)) {
		return;
	}

	$offer = oko_engine_offer(oko_engine_product_merchant($product->get_id()));
	if (! $offer['rhythms']) {
		return;
	}

	$heading = $offer['discount'] > 0
		/* translators: %d: the discount in percent. */
		? sprintf(__('Subscription, save %d%%', O_TEXTDOMAIN), $offer['discount'])
		: __('Subscription', O_TEXTDOMAIN);
	?>
	<?php // One choice to a line, whatever the theme does with labels in the cart form. ?>
	<fieldset class="okoskabet-subscription-choice" style="flex-basis:100%;margin:0 0 1em;">
		<label style="display:block;"><input type="radio" name="okoskabet_purchase" value="once" checked> <?php echo esc_html__('One-time purchase', O_TEXTDOMAIN); ?></label>
		<label style="display:block;"><input type="radio" name="okoskabet_purchase" value="subscription"> <?php echo esc_html($heading); ?></label>
		<label class="okoskabet-subscription-rhythm" style="display:block;margin-top:.5em;"><?php echo esc_html__('Delivered', O_TEXTDOMAIN); ?>
			<select name="<?php echo esc_attr(OKO_ENGINE_RHYTHM_KEY); ?>">
				<?php foreach ($offer['rhythms'] as $value => $label) : ?>
					<option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php $freight = oko_engine_shipping_text($offer['shipping']); ?>
		<?php if ($freight !== '') : ?>
			<small class="okoskabet-subscription-freight" style="display:block;margin-top:.25em;"><?php echo esc_html($freight); ?></small>
		<?php endif; ?>
	</fieldset>
	<?php
}

/** The rhythm the product form asks for, or '' for once. */
function oko_engine_posted_rhythm(): string
{
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- the add-to-cart form carries none.
	if (($_POST['okoskabet_purchase'] ?? '') !== 'subscription') {
		return '';
	}

	return sanitize_text_field(wp_unslash((string) ($_POST[OKO_ENGINE_RHYTHM_KEY] ?? '')));
	// phpcs:enable
}

add_filter('woocommerce_add_to_cart_validation', 'oko_engine_validate_add_to_cart', 10, 2);

/** A rhythm the shop does not offer, or on a product that takes none, is refused. */
function oko_engine_validate_add_to_cart($passed, $product_id)
{
	$rhythm = oko_engine_posted_rhythm();
	if (! $passed || $rhythm === '') {
		return $passed;
	}

	if (! oko_engine_product_takes_subscription(wc_get_product((int) $product_id))
		|| ! isset(oko_engine_offer(oko_engine_product_merchant((int) $product_id))['rhythms'][$rhythm])) {
		wc_add_notice(
			__('This product cannot be bought as a subscription with that rhythm.', O_TEXTDOMAIN) . ' ' . sprintf(
				/* translators: %s: the shop's name. */
				__('Contact %s if you think it should be.', O_TEXTDOMAIN),
				oko_shop_name(oko_engine_product_merchant((int) $product_id))
			),
			'error'
		);
		return false;
	}

	// One subscription per order: the order's shipment is its first delivery,
	// and one shipment can be the first of one subscription only.
	foreach (WC()->cart ? WC()->cart->get_cart() : array() as $item) {
		$other = oko_engine_cart_item_rhythm($item);
		if ($other !== '' && $other !== $rhythm) {
			wc_add_notice(sprintf(
				/* translators: %s: the rhythm already in the cart, e.g. "every 2 weeks". */
				__('Your cart already has a subscription %s. One order can hold one rhythm: choose the same, or order the other separately.', O_TEXTDOMAIN),
				oko_engine_rhythm_label($other) ?: $other
			), 'error');
			return false;
		}
	}

	return $passed;
}

add_filter('woocommerce_add_cart_item_data', 'oko_engine_cart_item_data', 10, 2);

/** The rhythm goes with the item, so the same product once and as a subscription are two lines. */
function oko_engine_cart_item_data(array $data, $product_id): array
{
	$rhythm = oko_engine_posted_rhythm();
	if ($rhythm !== '' && oko_engine_product_takes_subscription(wc_get_product((int) $product_id))) {
		$data[OKO_ENGINE_RHYTHM_KEY] = $rhythm;
	}

	return $data;
}

add_filter('woocommerce_get_item_data', 'oko_engine_show_rhythm_in_cart', 10, 2);

/** "Subscription: every 2 weeks" under the item in the cart and the checkout. */
function oko_engine_show_rhythm_in_cart(array $shown, array $item): array
{
	$rhythm = oko_engine_cart_item_rhythm($item);
	if ($rhythm !== '') {
		$shown[] = array('key' => __('Subscription', O_TEXTDOMAIN), 'value' => oko_engine_rhythm_label($rhythm));
	}

	return $shown;
}

add_action('woocommerce_before_calculate_totals', 'oko_engine_price_subscriptions', 20);

/**
 * The discount on a subscription line, taken off the product's own price.
 *
 * From the product's price as loaded each time, never from the line's
 * current price, which the last calculation has already discounted.
 */
function oko_engine_price_subscriptions($cart): void
{
	if (! $cart instanceof \WC_Cart) {
		return;
	}

	$discount = null;
	foreach ($cart->get_cart() as $item) {
		if (oko_engine_cart_item_rhythm($item) === '' || ! ($item['data'] ?? null) instanceof \WC_Product) {
			continue;
		}

		$discount = $discount ?? oko_engine_offer(oko_engine_cart_merchant())['discount'];
		if ($discount > 0) {
			// The price as loaded: set_price() only writes the changes.
			$price = (float) ($item['data']->get_data()['price'] ?? 0);
			$item['data']->set_price(round($price * (100 - $discount) / 100, wc_get_price_decimals()));
		}
	}
}

add_action('woocommerce_checkout_create_order_line_item', 'oko_engine_rhythm_on_line', 10, 3);

/** The rhythm goes on the order line, where the order and the mails show it. */
function oko_engine_rhythm_on_line($line, $key, array $values): void
{
	$rhythm = oko_engine_cart_item_rhythm($values);
	if ($rhythm !== '' && $line instanceof \WC_Order_Item_Product) {
		$line->add_meta_data('_' . OKO_ENGINE_RHYTHM_KEY, $rhythm, true);
	}
}

add_filter('woocommerce_order_item_get_formatted_meta_data', 'oko_engine_show_rhythm_on_line', 10, 2);

/** The hidden rhythm, shown in words on the order, in mails and on the thank-you page. */
function oko_engine_show_rhythm_on_line(array $shown, $line): array
{
	$rhythm = $line instanceof \WC_Order_Item_Product ? (string) $line->get_meta('_' . OKO_ENGINE_RHYTHM_KEY, true) : '';
	if ($rhythm !== '') {
		$shown['okoskabet_rhythm'] = (object) array(
			'key'           => 'okoskabet_rhythm',
			'value'         => $rhythm,
			'display_key'   => __('Subscription', O_TEXTDOMAIN),
			'display_value' => esc_html(oko_engine_rhythm_label($rhythm)),
		);
	}

	return $shown;
}

// --- The checkout ------------------------------------------------------------

add_filter('woocommerce_checkout_registration_required', 'oko_engine_account_required');

/** A subscription is managed under My account, so it needs one. A one-time purchase does not. */
function oko_engine_account_required($required)
{
	return oko_engine_cart_has_subscription() ? true : $required;
}

add_filter('woocommerce_checkout_registration_enabled', 'oko_engine_account_can_be_made');

/**
 * And the checkout can make that account, whatever the shop has set.
 *
 * WooCommerce's default is no account creation at checkout. An account
 * required and none allowed is a checkout that only says "log in", and a new
 * customer has nowhere to make one.
 */
function oko_engine_account_can_be_made($enabled)
{
	return oko_engine_cart_has_subscription() ? true : $enabled;
}

add_filter('woocommerce_available_payment_gateways', 'oko_engine_card_gateway_only');

/**
 * With a subscription in the cart, only the gateway that saves the card.
 *
 * Anything else would take the first payment and leave the engine nothing to
 * charge for the next. Against staging every gateway stays: a subscription is
 * created there without a card.
 */
function oko_engine_card_gateway_only($gateways)
{
	// The pay-for-order page pays an order of its own, not the visitor's cart.
	if (! is_array($gateways) || is_admin() || is_checkout_pay_page() || ! oko_engine_cart_has_subscription() || ! oko_engine_requires_card(oko_engine_cart_merchant())) {
		return $gateways;
	}

	return array_intersect_key($gateways, array(OKO_ENGINE_CARD_GATEWAY => true));
}

add_filter('order_contains_reepay_subscription', 'oko_engine_frisbii_saves_card', 10, 2);

/** Frisbii Pay saves the card when the order holds a subscription. */
function oko_engine_frisbii_saves_card($recurring, $order)
{
	return $recurring || ($order instanceof \WC_Order && oko_engine_order_lines($order) !== array());
}

add_action('woocommerce_check_cart_items', 'oko_engine_check_cart_rhythms');

/** A rhythm the shop has stopped offering cannot be ordered: the engine would refuse it. */
function oko_engine_check_cart_rhythms(): void
{
	if (! oko_engine_cart_has_subscription()) {
		return;
	}

	$offered = oko_engine_offer(oko_engine_cart_merchant())['rhythms'];
	$rhythms = array();
	foreach (WC()->cart->get_cart() as $item) {
		$rhythm = oko_engine_cart_item_rhythm($item);
		if ($rhythm !== '') {
			$rhythms[$rhythm] = true;
		}
		if ($rhythm !== '' && ! isset($offered[$rhythm])) {
			wc_add_notice(sprintf(
				/* translators: %s: the rhythm, e.g. "every 2 weeks". */
				__('A subscription %s can no longer be chosen. Remove the product and add it again with another rhythm.', O_TEXTDOMAIN),
				oko_engine_rhythm_label($rhythm) ?: $rhythm
			) . ' ' . sprintf(
				/* translators: %s: the shop's name. */
				__('Contact %s for other options.', O_TEXTDOMAIN),
				oko_shop_name(oko_engine_cart_merchant())
			), 'error');
		}
	}

	// The cart allows one rhythm already; this is for one that got two anyway.
	if (count($rhythms) > 1) {
		wc_add_notice(__('One order can hold one subscription rhythm. Remove the products with the other rhythm, or order them separately.', O_TEXTDOMAIN), 'error');
	}
}

/** The engine's name for one of the plugin's shipping methods, or ''. */
function oko_engine_delivery_type(string $method_id): string
{
	$kind = OKO_SHIPPING_METHOD_KINDS[$method_id] ?? '';

	return $kind === 'shed' ? 'shed_reservation' : $kind;
}

add_action('woocommerce_after_checkout_validation', 'oko_engine_check_delivery_type', 10, 2);
add_action('woocommerce_store_api_cart_errors', 'oko_engine_check_delivery_type_in_blocks');

/**
 * A subscription only with a delivery the engine runs for the shop.
 *
 * Asked before the customer pays, so nobody pays for a first box whose
 * subscription Økoskabet would then refuse (`delivery_type_not_live`). The
 * classic checkout asks here; the block checkout below.
 */
function oko_engine_check_delivery_type($data, $errors): void
{
	oko_engine_add_delivery_type_error($errors, false);
}

/** The same for the block checkout, whose Store API never fires the classic validation. */
function oko_engine_check_delivery_type_in_blocks($errors): void
{
	oko_engine_add_delivery_type_error($errors, true);
}

/**
 * Refuse a subscription in the cart that goes a way the engine does not run.
 *
 * @param bool $only_when_chosen True while the customer may not have picked a
 *                               delivery yet: nothing chosen is not refused.
 */
function oko_engine_add_delivery_type_error($errors, bool $only_when_chosen): void
{
	if (! $errors instanceof \WP_Error || ! oko_engine_cart_has_subscription()) {
		return;
	}

	$methods = (array) (WC()->session ? WC()->session->get('chosen_shipping_methods') : array());
	$chosen  = (string) strtok((string) end($methods), ':');
	if ($chosen === '' && $only_when_chosen) {
		return;
	}

	if (! in_array(oko_engine_delivery_type($chosen), oko_engine_offer(oko_engine_cart_merchant())['types'], true)) {
		$errors->add('okoskabet_subscription', __('A subscription cannot be delivered this way. Choose another of Økoskabet\'s deliveries, or buy the products once.', O_TEXTDOMAIN));
	}
}

/** The terms, in short, where the customer pays. */
function oko_engine_terms(): string
{
	return '<p class="okoskabet-subscription-terms">' . esc_html__('Subscription: you pay for the first delivery now. The next ones are charged to your card before each delivery. You can skip a delivery, pause and cancel under My account.', O_TEXTDOMAIN) . '</p>';
}

add_action('woocommerce_review_order_before_submit', 'oko_engine_terms_in_classic_checkout');

/** The terms above the classic checkout's order button. */
function oko_engine_terms_in_classic_checkout(): void
{
	if (oko_engine_cart_has_subscription()) {
		echo oko_engine_terms(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}
}

add_filter('render_block_woocommerce/checkout-actions-block', 'oko_engine_terms_in_block_checkout');

/** The terms above the block checkout's order button: the block that holds it. */
function oko_engine_terms_in_block_checkout($html)
{
	return oko_engine_cart_has_subscription() ? oko_engine_terms() . $html : $html;
}

// --- To the engine -----------------------------------------------------------

/**
 * The order's subscription lines, by rhythm, as the engine takes them.
 *
 * At the line's price before coupons, tax included, per unit: the engine
 * charges the sum of the lines at every delivery, and a coupon is for the
 * order it was used on, not for every box after it. The subscription's own
 * discount is in the line's price already.
 *
 * @return array<string,array<int,array<string,mixed>>>
 */
function oko_engine_order_lines(\WC_Order $order): array
{
	$by_rhythm = array();
	foreach ($order->get_items() as $line) {
		if (! $line instanceof \WC_Order_Item_Product) {
			continue;
		}

		$rhythm = (string) $line->get_meta('_' . OKO_ENGINE_RHYTHM_KEY, true);
		if ($rhythm === '') {
			continue;
		}

		$quantity = max(1, (int) $line->get_quantity());
		$paid     = (float) $line->get_subtotal() + (float) $line->get_subtotal_tax();

		$by_rhythm[$rhythm][] = array(
			'title'               => $line->get_name(),
			'quantity'            => $quantity,
			'external_product_id' => (string) $line->get_product_id(),
			'external_variant_id' => (string) ($line->get_variation_id() ?: $line->get_product_id()),
			'unit_price'          => sprintf('%.2f', $paid / $quantity),
		);
	}

	return $by_rhythm;
}

/**
 * Where and on which weekday: the place the order's own shipment went to.
 *
 * Decided as oko_shipment_payload() decides it, so the subscription follows
 * the first delivery it is tied to: a collection by oko_collection_place(),
 * a shed by the shipping line or by a shed Økoskabet moved the order into,
 * and an address otherwise. An addition has no shipment of its own, and an
 * order the shop's own courier carries is not Økoskabet's.
 *
 * @return array<string,mixed>|null Null for an order with no Økoskabet delivery and date.
 */
function oko_engine_order_delivery(\WC_Order $order): ?array
{
	$date = oko_renewal_date((string) $order->get_meta('_billing_okoskabet_delivery_date', true));
	if (! $date || ! oko_order_is_ours($order) || (int) $order->get_meta(OKO_ADDON_PARENT_ID_META, true) !== 0) {
		return null;
	}
	$weekday = (int) $date->format('N');

	$place = oko_collection_place($order);
	if ($place !== null) {
		return $place === '' ? null : array('type' => 'store_pickup', 'weekday' => $weekday, 'pickup_location_id' => $place);
	}

	$shed = trim((string) $order->get_meta('_billing_okoskabet_shed_id', true));
	if ($shed !== '' || oko_renewal_has_method($order, 'hey_okoskabet_shipping_shed')) {
		return $shed === '' ? null : array('type' => 'shed_reservation', 'weekday' => $weekday, 'shed_id' => $shed);
	}

	return array('type' => 'home_delivery', 'weekday' => $weekday, 'address' => oko_engine_address($order));
}

/**
 * The delivery address in the register's parts.
 *
 * WooCommerce has a street line; the engine wants street and number apart.
 * "Eksempelvej 12B, 1. tv" is street "Eksempelvej", number "12B", and the rest
 * with the second line as the floor, which the register reads the door from.
 *
 * @return array<string,string>
 */
function oko_engine_address(\WC_Order $order): array
{
	$street = trim($order->get_shipping_address_1() ?: $order->get_billing_address_1());
	$parts  = array();
	preg_match('/^(.*?)\s+(\d+\s?[A-Za-z]?)(?:[,\s]+(.*))?$/u', $street, $parts);

	return array(
		'recipient_name' => oko_recipient_name($order) ?: $order->get_formatted_billing_full_name(),
		'street_name'    => $parts[1] ?? $street,
		'house_number'   => isset($parts[2]) ? str_replace(' ', '', $parts[2]) : '',
		'floor'          => trim(($parts[3] ?? '') . ' ' . oko_second_address_line($order)),
		'door'           => '',
		'postal_code'    => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
		'city'           => $order->get_shipping_city() ?: $order->get_billing_city(),
	);
}

/** Økoskabet's refusal in words, so the note on the order says what to do. */
function oko_engine_error_text(string $code): string
{
	$texts = array(
		'subscriptions_not_enabled'  => __('subscriptions are not switched on for the shop with Økoskabet', O_TEXTDOMAIN),
		'delivery_type_not_live'     => __('Økoskabet does not run subscriptions for that delivery type yet', O_TEXTDOMAIN),
		'delivery_differs'           => __('the customer already has a subscription to another place or on another weekday', O_TEXTDOMAIN),
		'shed_out_of_service'        => __('the locker is out of service', O_TEXTDOMAIN),
		'weekday_not_delivered'      => __('there is no delivery on that weekday', O_TEXTDOMAIN),
		'no_date'                    => __('there is no delivery date to start on', O_TEXTDOMAIN),
		'rhythm_not_offered'         => __('the rhythm is no longer offered', O_TEXTDOMAIN),
		'invalid_rhythm'             => __('the rhythm is not valid', O_TEXTDOMAIN),
		'invalid'                    => __('Økoskabet refused the details', O_TEXTDOMAIN),
		'first_delivery_invalid'     => __('the first shipment cannot be the subscription\'s first delivery', O_TEXTDOMAIN),
		'frisbii_not_connected'      => __('the shop has not connected its Flatpay (Frisbii) account with Økoskabet', O_TEXTDOMAIN),
		'first_delivery_not_found'   => __('the first shipment was not found at Økoskabet', O_TEXTDOMAIN),
		'address_lookup_unavailable' => __('the address register did not answer; send it again', O_TEXTDOMAIN),
		'no_api_key'                 => __('the API key is missing', O_TEXTDOMAIN),
		'no_answer'                  => __('Økoskabet did not answer; send it again', O_TEXTDOMAIN),
		'no_card'                    => __('the order was not paid with Flatpay (Frisbii) by card, so there is no saved card to charge', O_TEXTDOMAIN),
		'no_delivery'                => __('the order has no Økoskabet delivery with a date', O_TEXTDOMAIN),
		'reference_taken'            => __('Økoskabet already has a subscription with this reference for another customer; a copy of the shop may be using the same API key', O_TEXTDOMAIN),
	);

	return $texts[$code] ?? __('Økoskabet refused it', O_TEXTDOMAIN);
}

add_action('woocommerce_order_status_changed', 'oko_engine_after_status', 20, 4);

/**
 * Paid: after the plugin has booked the order (priority 10), its subscriptions go to the engine.
 */
function oko_engine_after_status($order_id, $old_status, $new_status, $order): void
{
	if (! $order instanceof \WC_Order) {
		return;
	}

	if (in_array($new_status, array('processing', 'completed'), true)) {
		oko_engine_send_subscriptions($order);
	} elseif ($new_status === 'cancelled' && $old_status !== 'completed') {
		oko_engine_cancel_subscriptions($order);
	} elseif ($new_status === 'cancelled') {
		// A completed order cancelled later is a tidy-up, not the customer
		// changing their mind: the subscription has run on from it since.
		oko_engine_note_still_running($order, true);
	} elseif ($new_status === 'refunded') {
		oko_engine_note_still_running($order);
	}
}

/**
 * A cancelled order ends the subscriptions it started.
 *
 * Its shipment, the first delivery, is deleted with Økoskabet when the order
 * is cancelled; a subscription left running would book and charge the next
 * box for an order that is not there. Ended in the engine, so it charges
 * nothing more, and noted on the order.
 */
function oko_engine_cancel_subscriptions(\WC_Order $order): void
{
	$merchant = oko_merchant_for_order($order);
	foreach (oko_engine_sent($order) as $entry) {
		$id = (int) ($entry['id'] ?? 0);
		if ($id <= 0) {
			continue;
		}

		$error = oko_engine_request($merchant, 'POST', "/api/v1/subscriptions/$id/cancel")['error'];
		$order->add_order_note(sprintf(
			$error === '' || $error === 'ended'
				/* translators: %d: the engine's id. */
				? __('The order is cancelled, so its subscription with Økoskabet (#%d) is cancelled too.', O_TEXTDOMAIN)
				/* translators: 1: the engine's id, 2: Økoskabet's code. */
				: __('The order is cancelled, but its subscription with Økoskabet (#%1$d) could not be cancelled (%2$s). Cancel it in Økoskabet\'s backoffice.', O_TEXTDOMAIN),
			$id,
			$error
		));
	}
}

/**
 * A refund is the shop's own matter — a damaged box is refunded, and the
 * subscription goes on — so it is only said that the subscription runs.
 */
function oko_engine_note_still_running(\WC_Order $order, bool $cancelled_after_completed = false): void
{
	foreach (oko_engine_sent($order) as $entry) {
		$id = (int) ($entry['id'] ?? 0);
		if ($id > 0) {
			$order->add_order_note(sprintf(
				$cancelled_after_completed
					/* translators: %d: the engine's id. */
					? __('The order was completed before it was cancelled. Its subscription with Økoskabet (#%d) still runs: cancel it in Økoskabet\'s backoffice if it should stop.', O_TEXTDOMAIN)
					/* translators: %d: the engine's id. */
					: __('The order is refunded. Its subscription with Økoskabet (#%d) still runs: cancel the order, or cancel the subscription in Økoskabet\'s backoffice, if it should stop.', O_TEXTDOMAIN),
				$id
			));
		}
	}
}

add_action('oko_engine_send_again', 'oko_engine_send_again');

/** The scheduled retry, by order id. */
function oko_engine_send_again($order_id): void
{
	$order = wc_get_order((int) $order_id);
	// Only an order still paid for: one refunded or cancelled while it waited
	// is no subscription.
	if ($order instanceof \WC_Order && $order->has_status(array('processing', 'completed'))) {
		oko_engine_send_subscriptions($order);
	}
}

/**
 * What was sent for the order so far: per rhythm, the engine's id or why not.
 *
 * @return array<string,array<string,mixed>>
 */
function oko_engine_sent(\WC_Order $order): array
{
	return (array) ($order->get_meta(OKO_ENGINE_ORDER_META, true) ?: array());
}

/**
 * The card Frisbii saved on the order, or ''.
 *
 * Frisbii keeps more than one as a comma-separated list; the engine takes
 * one `ca_` id.
 */
function oko_engine_card(\WC_Order $order): string
{
	foreach (explode(',', (string) $order->get_meta('_reepay_token', true)) as $token) {
		$token = trim($token);
		if (strpos($token, 'ca_') === 0) {
			return $token;
		}
	}

	return '';
}

/** Paid through Frisbii Pay: a card may still be on its way to the order. */
function oko_engine_paid_with_frisbii(\WC_Order $order): bool
{
	return strpos((string) $order->get_payment_method(), 'reepay_') === 0;
}

/**
 * This site, in the subscription's reference: a copy of the shop on another
 * address that sends its own order 1001 is not taken for this one's.
 */
function oko_engine_site(): string
{
	return strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
}

/**
 * Create the order's subscriptions in the engine, once each.
 *
 * Sending again is safe: the reference is the site, the order and the
 * rhythm, and the engine answers an existing reference with the subscription
 * it already has — taken only when it is this order's customer's. A rhythm
 * already created is not asked about again either.
 */
function oko_engine_send_subscriptions(\WC_Order $order): void
{
	$groups = oko_engine_order_lines($order);
	if (! $groups || ! oko_engine_subscriptions_on()) {
		return;
	}

	$merchant = oko_merchant_for_order($order);
	$sent     = oko_engine_sent($order);
	$delivery = oko_engine_order_delivery($order);
	$token       = oko_engine_card($order);
	$merchant_id = (string) ($merchant['id'] ?? '');
	$changed     = false;

	foreach ($groups as $rhythm => $lines) {
		if (! empty($sent[$rhythm]['id'])) {
			continue;
		}

		$label   = oko_engine_rhythm_label($rhythm) ?: $rhythm;
		$error   = '';
		$details = '';
		if (! $delivery) {
			$error = 'no_delivery';
		} elseif ($token === '' && oko_engine_requires_card($merchant)) {
			$error = 'no_card';
		}

		if ($error === '') {
			$body = array(
				'reference'      => sprintf('woo-%s-%d-%s', oko_engine_site(), $order->get_id(), str_replace(':', '-', $rhythm)),
				'customer'       => array(
					'email'      => $order->get_billing_email(),
					'first_name' => $order->get_billing_first_name(),
					'last_name'  => $order->get_billing_last_name(),
					'phone'      => $order->get_billing_phone(),
				),
				'delivery'       => $delivery,
				'rhythm'         => $rhythm,
				'lines'          => $lines,
				// The first delivery is the shipment this order was booked as.
				// It was paid in the checkout; the engine charges the next.
				'first_delivery' => array('shipment_reference' => oko_shipment_reference($order)),
			);
			// Without a card (staging only) the engine takes it with the shop
			// as the payer, so the plan can be seen before Frisbii is set up.
			if ($token !== '') {
				$body['payment'] = array(
					'provider'        => 'frisbii',
					'source'          => $token,
					'customer_handle' => (string) $order->get_meta('_reepay_customer', true),
				);
			}

			$response = oko_engine_request($merchant, 'POST', '/api/v1/subscriptions', $body);
			$error    = $response['error'];
			$details  = oko_engine_refusal_details($response['body']);

			// Økoskabet answers a reference it knows with the subscription it
			// has. One that is another customer's is never this order's: a copy
			// of the shop on the same key counts its orders from the same number.
			$theirs = strtolower(trim((string) ($response['body']['customer']['email'] ?? '')));
			if ($error === '' && $theirs !== strtolower(trim($order->get_billing_email()))) {
				$error = 'reference_taken';
			}
		}

		if ($error === '') {
			$id             = (int) ($response['body']['id'] ?? 0);
			$sent[$rhythm] = array('id' => $id, 'merchant' => $merchant_id);
			$changed       = true;
			oko_engine_remember_for_customer($order, $id, $merchant_id);
			$next = oko_engine_next_delivery_date((array) ($response['body']['deliveries'] ?? array()), oko_shipment_reference($order));
			$order->add_order_note(sprintf(
				/* translators: 1: the rhythm, 2: the engine's id, 3: " Next delivery 12 December." or nothing. */
				__('Subscription %1$s created with Økoskabet (#%2$d).%3$s', O_TEXTDOMAIN),
				$label,
				$id,
				/* translators: %s: a date, e.g. "12 December". */
				$next !== '' ? ' ' . sprintf(__('Next delivery %s.', O_TEXTDOMAIN), oko_engine_date($next)) : ''
			));
			continue;
		}

		// The order is not booked with Økoskabet yet, or Frisbii has not put the
		// card on it yet: its token can come after the status. Wait, a while.
		// Nor when Økoskabet did not answer, or could not look the address up.
		$waits = in_array($error, array('first_delivery_not_found', 'no_answer', 'address_lookup_unavailable'), true)
			|| strpos($error, 'http_5') === 0
			|| ($error === 'no_card' && oko_engine_paid_with_frisbii($order));
		$tries = (int) $order->get_meta(OKO_ENGINE_TRIES_META, true);
		if ($waits && $tries < OKO_ENGINE_MOST_TRIES) {
			$order->update_meta_data(OKO_ENGINE_TRIES_META, $tries + 1);
			$changed = true;
			if (! wp_next_scheduled('oko_engine_send_again', array($order->get_id()))) {
				wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, 'oko_engine_send_again', array($order->get_id()));
			}
			continue;
		}

		// Noted once per reason, not on every status change.
		if (($sent[$rhythm]['error'] ?? '') !== $error) {
			$sent[$rhythm] = array('error' => $error);
			$changed       = true;
			$order->add_order_note(sprintf(
				in_array($error, array('no_card', 'no_delivery', 'reference_taken'), true)
					/* translators: 1: the rhythm, 2: why, 3: Økoskabet's code. */
					? __('Subscription %1$s cannot be created with Økoskabet from this order: %2$s (%3$s).', O_TEXTDOMAIN)
					/* translators: 1: the rhythm, 2: why, 3: Økoskabet's code. */
					: __('Subscription %1$s was not created with Økoskabet: %2$s (%3$s). Send it again from Order actions once it is put right.', O_TEXTDOMAIN),
				$label,
				oko_engine_error_text($error) . $details,
				$error
			));
		}
	}

	if ($changed) {
		$order->update_meta_data(OKO_ENGINE_ORDER_META, $sent);
		$order->save();
	}
}

/**
 * What a 422 `invalid` says was wrong, as " (field: message)", or ''.
 *
 * @param array<mixed> $body The refusal.
 */
function oko_engine_refusal_details(array $body): string
{
	$said = array();
	foreach ((array) ($body['errors'] ?? array()) as $field => $messages) {
		$said[] = oko_short_reason((string) $field . ': ' . implode(', ', array_map('strval', (array) $messages)));
	}

	return $said ? ' (' . implode('; ', $said) . ')' : '';
}

/**
 * The first delivery after the order's own: the engine lists the order's
 * shipment as the subscription's first delivery, and that one is paid.
 *
 * @param array<int,array<string,mixed>> $deliveries As the engine answers them.
 */
function oko_engine_next_delivery_date(array $deliveries, string $own_reference): string
{
	foreach ($deliveries as $delivery) {
		if (is_array($delivery) && ($delivery['shipment_reference'] ?? null) !== $own_reference && ! empty($delivery['delivery_date'])) {
			return (string) $delivery['delivery_date'];
		}
	}

	return '';
}

/** The subscription is kept on the customer, so My account can find it without asking for every one. */
function oko_engine_remember_for_customer(\WC_Order $order, int $id, string $merchant_id): void
{
	$user_id = (int) $order->get_customer_id();
	if ($user_id <= 0 || $id <= 0) {
		return;
	}

	$known      = (array) (get_user_meta($user_id, OKO_ENGINE_USER_META, true) ?: array());
	$known[$id] = $merchant_id;
	update_user_meta($user_id, OKO_ENGINE_USER_META, $known);
}

add_filter('woocommerce_order_actions', 'oko_engine_order_action', 10, 2);

/** "Send the subscription to Økoskabet again", on an order that has one. */
function oko_engine_order_action(array $actions, $order = null): array
{
	if ($order instanceof \WC_Order && oko_engine_subscriptions_on() && oko_engine_order_lines($order)) {
		$actions['okoskabet_send_subscription'] = __('Send the subscription to Økoskabet again', O_TEXTDOMAIN);
	}

	return $actions;
}

add_action('woocommerce_order_action_okoskabet_send_subscription', 'oko_engine_send_by_hand');

/**
 * Sent again from the order: what went wrong last time is forgotten, so the
 * order says what happened this time, also when it is the same.
 */
function oko_engine_send_by_hand(\WC_Order $order): void
{
	$sent = oko_engine_sent($order);
	$order->update_meta_data(OKO_ENGINE_ORDER_META, array_filter($sent, static function ($entry): bool {
		return ! empty($entry['id']);
	}));
	$order->delete_meta_data(OKO_ENGINE_TRIES_META);
	$order->save();

	oko_engine_send_subscriptions($order);
}

// --- My account --------------------------------------------------------------

add_filter('woocommerce_get_query_vars', 'oko_engine_account_query_var');

/** The endpoint, as WooCommerce's own: registered with its rewrite rules. */
function oko_engine_account_query_var(array $vars): array
{
	if (oko_engine_subscriptions_on()) {
		$vars[OKO_ENGINE_ACCOUNT_ENDPOINT] = OKO_ENGINE_ACCOUNT_ENDPOINT;
	}

	return $vars;
}

add_action('init', 'oko_engine_flush_rewrite_once', 20);

/** A new endpoint needs the rewrite rules written again, once, after WooCommerce has added it. */
function oko_engine_flush_rewrite_once(): void
{
	// Forgotten while off, so switching on again writes the rules again: they
	// may have been rebuilt without the endpoint in between.
	// Kept as 'off' rather than deleted: an option that is there is
	// autoloaded, one that is not is a query on every request.
	if (! oko_engine_subscriptions_on()) {
		if (get_option('oko_engine_account_endpoint') !== 'off') {
			update_option('oko_engine_account_endpoint', 'off', true);
		}
		return;
	}

	if (get_option('oko_engine_account_endpoint') !== OKO_ENGINE_ACCOUNT_ENDPOINT) {
		flush_rewrite_rules(false);
		update_option('oko_engine_account_endpoint', OKO_ENGINE_ACCOUNT_ENDPOINT, true);
	}
}

add_filter('woocommerce_account_menu_items', 'oko_engine_account_menu_item');

/** "Subscriptions", after Orders, for a customer who has one. */
function oko_engine_account_menu_item(array $items): array
{
	if (! oko_engine_subscriptions_on() || ! oko_engine_customer_subscription_refs(get_current_user_id())) {
		return $items;
	}

	$at = array_search('orders', array_keys($items), true);
	$at = $at === false ? count($items) : $at + 1;

	return array_slice($items, 0, $at, true)
		+ array(OKO_ENGINE_ACCOUNT_ENDPOINT => __('Subscriptions', O_TEXTDOMAIN))
		+ array_slice($items, $at, null, true);
}

/**
 * The customer's subscriptions with Økoskabet, as id => merchant id: the ones
 * kept on the customer when they were created. The engine's list cannot be
 * asked for one customer, and going through all of a shop's is not for a
 * page a customer waits on.
 *
 * @return array<int,string>
 */
function oko_engine_customer_subscription_refs(int $user_id): array
{
	if ($user_id <= 0) {
		return array();
	}

	$refs = array();
	foreach ((array) (get_user_meta($user_id, OKO_ENGINE_USER_META, true) ?: array()) as $id => $merchant_id) {
		if ((int) $id > 0) {
			$refs[(int) $id] = (string) $merchant_id;
		}
	}

	return $refs;
}

/**
 * The customer's subscriptions as the engine has them now, ended last.
 *
 * Asked while the customer waits, so briefly: one that does not answer in
 * time is left off the page rather than holding it up.
 *
 * @return array<int,array<string,mixed>> Each with `merchant` added: the account it is under.
 */
function oko_engine_customer_subscriptions(int $user_id): array
{
	$found = array();
	foreach (oko_engine_customer_subscription_refs($user_id) as $id => $merchant_id) {
		$merchant = o_get_merchant($merchant_id !== '' ? $merchant_id : null);
		$response = oko_engine_request($merchant, 'GET', '/api/v1/subscriptions/' . $id, null, 8);
		if ($response['status'] === 0) {
			// Not answering: the next would not either, and each waits.
			break;
		}
		if ($response['status'] === 200 && (int) ($response['body']['id'] ?? 0) === $id) {
			$found[] = $response['body'] + array('merchant' => $merchant_id);
		}
	}

	usort($found, static function (array $a, array $b): int {
		return (($a['status'] ?? '') === 'ended') <=> (($b['status'] ?? '') === 'ended');
	});

	return $found;
}

add_action('woocommerce_account_' . OKO_ENGINE_ACCOUNT_ENDPOINT . '_endpoint', 'oko_engine_render_account');

/** The customer's subscriptions, with what they can do about each. */
function oko_engine_render_account(): void
{
	$user_id       = get_current_user_id();
	$subscriptions = oko_engine_customer_subscriptions($user_id);
	if (count($subscriptions) < count(oko_engine_customer_subscription_refs($user_id))) {
		echo '<p>' . esc_html__('Not all of your subscriptions could be fetched from Økoskabet just now. Try again in a moment.', O_TEXTDOMAIN) . '</p>';
	}
	if (! $subscriptions) {
		if (! oko_engine_customer_subscription_refs($user_id)) {
			echo '<p>' . esc_html__('You have no subscriptions.', O_TEXTDOMAIN) . '</p>';
		}
		return;
	}

	$states = array(
		'active'        => __('Active', O_TEXTDOMAIN),
		'paused'        => __('Paused', O_TEXTDOMAIN),
		'ended'         => __('Cancelled', O_TEXTDOMAIN),
		'awaiting_card' => __('Waiting for a card', O_TEXTDOMAIN),
	);
	foreach ($subscriptions as $subscription) {
		$offer   = oko_engine_offer(o_get_merchant($subscription['merchant'] !== '' ? $subscription['merchant'] : null));
		$offered = $offer['rhythms'];
		$freight = (float) ($offer['shipping'][(string) ($subscription['delivery']['type'] ?? '')] ?? 0);
		$id      = (int) $subscription['id'];
		$status = (string) ($subscription['status'] ?? '');
		$rhythm = (string) ($subscription['rhythm']['value'] ?? '');
		// The next box on its way, whatever state it is in, and the first one
		// that can still be skipped or brought back: a planned or skipped one.
		// After a checkout the next is the order's own, already booked, so the
		// one to skip is the one after it. While paused, the deliveries ahead
		// stand skipped for the pause, and "Start again" is the button. A
		// cancelled one has no deliveries ahead, whatever runs it still lists.
		$next      = null;
		$skippable = null;
		foreach ($status === 'ended' ? array() : (array) ($subscription['deliveries'] ?? array()) as $delivery) {
			if (! is_array($delivery) || in_array($delivery['status'] ?? '', array('delivered', 'failed'), true)) {
				continue;
			}
			$next = $next ?? $delivery;
			if ($status !== 'paused' && in_array($delivery['status'] ?? '', array('planned', 'skipped'), true)) {
				$skippable = $delivery;
				break;
			}
		}
		?>
		<section class="okoskabet-subscription">
			<h3><?php
				/* translators: %s: the rhythm, e.g. "every 2 weeks". */
				echo esc_html(sprintf(__('Subscription, %s', O_TEXTDOMAIN), oko_engine_rhythm_label($rhythm) ?: $rhythm));
			?> <mark><?php echo esc_html($states[$status] ?? $status); ?></mark></h3>
			<ul>
				<?php foreach ((array) ($subscription['lines'] ?? array()) as $line) : ?>
					<li><?php echo esc_html((string) ($line['title'] ?? '')); ?> × <?php echo (int) ($line['quantity'] ?? 0); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ($freight > 0 && $status !== 'ended') : ?>
				<p><?php
					/* translators: %s: the freight, e.g. "49,00 kr.". */
					echo esc_html(oko_engine_sentence(sprintf(__('Freight on each delivery: %s.', O_TEXTDOMAIN), oko_engine_kroner($freight))));
				?></p>
			<?php endif; ?>
			<?php if ($next && $next['status'] !== 'skipped') : ?>
				<p><?php
					/* translators: %s: a date. */
					echo esc_html(sprintf(__('Next delivery %s.', O_TEXTDOMAIN), oko_engine_date((string) $next['delivery_date'], true)));
				?></p>
			<?php endif; ?>
			<?php if ($skippable && $skippable['status'] === 'skipped') : ?>
				<p><?php
					/* translators: %s: a date. */
					echo esc_html(sprintf(__('The delivery %s is skipped.', O_TEXTDOMAIN), oko_engine_date((string) $skippable['delivery_date'], true)));
				?></p>
			<?php endif; ?>
			<?php if ($status !== 'ended') : ?>
				<form method="post" action="<?php echo esc_url(wc_get_account_endpoint_url(OKO_ENGINE_ACCOUNT_ENDPOINT)); ?>" style="display:flex;flex-wrap:wrap;gap:.5em;align-items:center;">
					<?php wp_nonce_field('okoskabet_subscription_' . $id); ?>
					<input type="hidden" name="action" value="okoskabet_subscription">
					<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
					<?php if ($skippable) : ?>
						<input type="hidden" name="delivery" value="<?php echo (int) $skippable['id']; ?>">
						<button type="submit" class="button" name="do" value="<?php echo $skippable['status'] === 'skipped' ? 'unskip' : 'skip'; ?>"><?php
							$day = oko_engine_date((string) $skippable['delivery_date']);
							echo esc_html($skippable['status'] === 'skipped'
								/* translators: %s: a date. */
								? sprintf(__('Deliver %s after all', O_TEXTDOMAIN), $day)
								/* translators: %s: a date. */
								: sprintf(__('Skip the delivery %s', O_TEXTDOMAIN), $day));
						?></button>
					<?php endif; ?>
					<?php if (count($offered) > 1 && isset($offered[$rhythm])) : ?>
						<select name="rhythm">
							<?php foreach ($offered as $value => $label) : ?>
								<option value="<?php echo esc_attr($value); ?>" <?php selected($value, $rhythm); ?>><?php echo esc_html($label); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button" name="do" value="rhythm"><?php echo esc_html__('Change rhythm', O_TEXTDOMAIN); ?></button>
					<?php endif; ?>
					<button type="submit" class="button" name="do" value="<?php echo $status === 'paused' ? 'resume' : 'pause'; ?>"><?php
						echo esc_html($status === 'paused' ? __('Start again', O_TEXTDOMAIN) : __('Pause', O_TEXTDOMAIN));
					?></button>
					<button type="submit" class="button" name="do" value="cancel" onclick="return confirm(<?php echo esc_attr(wp_json_encode(__('Cancel the subscription?', O_TEXTDOMAIN))); ?>)"><?php echo esc_html__('Cancel subscription', O_TEXTDOMAIN); ?></button>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	if (array_filter($subscriptions, static function (array $subscription): bool {
		return ($subscription['status'] ?? '') !== 'ended';
	})) {
		echo '<p>' . esc_html__('Changes apply from the next delivery that is not packed yet.', O_TEXTDOMAIN) . '</p>';
	}
}

add_action('template_redirect', 'oko_engine_handle_account_action');

/**
 * A button under My account, posted back to the page itself.
 *
 * On the front end, as WooCommerce's own account forms are: through
 * admin-post.php WooCommerce has not loaded its notices, and the customer got
 * a critical error for a change that had gone through.
 */
function oko_engine_handle_account_action(): void
{
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer below.
	if (($_POST['action'] ?? '') !== 'okoskabet_subscription') {
		return;
	}

	$id = (int) ($_POST['id'] ?? 0);
	check_admin_referer('okoskabet_subscription_' . $id);
	oko_engine_account_action(get_current_user_id(), $id, wp_unslash($_POST));
	// phpcs:enable

	wp_safe_redirect(wc_get_account_endpoint_url(OKO_ENGINE_ACCOUNT_ENDPOINT));
	exit;
}

/**
 * Sends one of the customer's buttons on to the engine, for a subscription
 * that is their own, and says on the page how it went.
 *
 * @param array<string,mixed> $posted The form, unslashed.
 */
function oko_engine_account_action(int $user_id, int $id, array $posted): void
{
	$refs = oko_engine_customer_subscription_refs($user_id);
	if (! isset($refs[$id])) {
		wp_die(esc_html__('That subscription is not yours.', O_TEXTDOMAIN), '', array('response' => 403));
	}

	$do       = sanitize_key((string) ($posted['do'] ?? ''));
	$delivery = (int) ($posted['delivery'] ?? 0);
	$rhythm   = sanitize_text_field((string) ($posted['rhythm'] ?? ''));

	$calls = array(
		'skip'   => array('POST', "/api/v1/subscriptions/$id/deliveries/$delivery/skip", null),
		'unskip' => array('POST', "/api/v1/subscriptions/$id/deliveries/$delivery/unskip", null),
		'pause'  => array('POST', "/api/v1/subscriptions/$id/pause", null),
		'resume' => array('POST', "/api/v1/subscriptions/$id/resume", null),
		'cancel' => array('POST', "/api/v1/subscriptions/$id/cancel", null),
		'rhythm' => array('PATCH', "/api/v1/subscriptions/$id", array('rhythm' => $rhythm)),
	);

	$merchant = o_get_merchant($refs[$id] !== '' ? $refs[$id] : null);
	if (! isset($calls[$do]) || ($do === 'rhythm' && ! isset(oko_engine_offer($merchant)['rhythms'][$rhythm]))) {
		return;
	}

	[$method, $path, $body] = $calls[$do];
	$error                  = oko_engine_request($merchant, $method, $path, $body)['error'];

	// Økoskabet's code is for us, not for the customer: it goes in the log,
	// and the customer is told who to ask.
	if ($error !== '') {
		error_log(sprintf('okoskabet_woocommerce_plugin: subscription %s %s refused: %s', $do, (string) $id, $error));
	}

	wc_add_notice(
		$error === ''
			? __('Saved. Økoskabet has been told.', O_TEXTDOMAIN)
			: sprintf(
				/* translators: %s: the shop's name. */
				__('That did not work. Try again, or contact %s.', O_TEXTDOMAIN),
				oko_shop_name($merchant)
			),
		$error === '' ? 'success' : 'error'
	);
}
