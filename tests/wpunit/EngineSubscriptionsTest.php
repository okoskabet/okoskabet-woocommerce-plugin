<?php

use okoskabet_woocommerce_plugin\Integrations\Merchants;

/**
 * Subscriptions run by Økoskabet's own engine (functions/engine-subscriptions.php).
 *
 * Økoskabet is stubbed: the offer answers two rhythms and 10 % off, and every
 * other call is recorded and answered as the test says.
 */
class EngineSubscriptionsTest extends \Codeception\TestCase\WPTestCase
{
	/** @var array<string,mixed> */
	private array $setup = array();

	/** @var array<int,array{method:string,url:string,body:mixed}> */
	private array $calls = array();

	/** @var array{0:int,1:array<string,mixed>} What a POST to /subscriptions answers. */
	private array $create_answer = array(201, array('id' => 77, 'deliveries' => array(array('delivery_date' => '2026-11-06'))));

	/** @var array<string,mixed> What a GET of one subscription answers. */
	private array $subscription_answer = array();

	/** @var array<string,mixed> The offer's delivery types and freight, as Økoskabet answers them. */
	private array $offer_delivery = array('delivery_types' => array('shed_reservation'), 'shipping' => array('shed_reservation' => '0.00'));

	public function setUp(): void
	{
		parent::setUp();
		$this->setup = array('_engine_subscriptions' => 'on');
		$this->calls = array();
		add_filter('o_get_settings', array($this, 'settings'));
		$this->account(true);
		add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
	}

	public function tearDown(): void
	{
		remove_filter('o_get_settings', array($this, 'settings'));
		remove_filter('pre_http_request', array($this, 'okoskabet'), 1);
		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		if (WC()->cart) {
			WC()->cart->empty_cart();
		}
		parent::tearDown();
	}

	/** @param mixed $settings */
	public function settings($settings): array
	{
		return array_merge((array) $settings, $this->setup);
	}

	private function account(bool $staging): void
	{
		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		Merchants::save_config(array(
			'default_merchant_id' => 'default',
			'merchants'           => array('default' => array('id' => 'default', 'label' => 'D', 'api_key' => 'test-key', 'staging' => $staging)),
		));
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%oko_engine_offer_%'");
	}

	/** Økoskabet, as far as these tests need it. */
	public function okoskabet($preempt, $args, $url)
	{
		$url    = (string) $url;
		$method = (string) ($args['method'] ?? 'GET');
		if (strpos($url, '/api/v1/subscriptions') === false && strpos($url, '/api/v1/shipments') === false) {
			return $preempt;
		}

		$this->calls[] = array('method' => $method, 'url' => $url, 'body' => isset($args['body']) ? json_decode((string) $args['body'], true) : null);

		if (strpos($url, '/api/v1/subscriptions/offer') !== false) {
			return $this->answer(200, array('rhythms' => array(array('value' => 'week:2'), array('value' => 'month:1')), 'discount_percent' => 10) + $this->offer_delivery);
		}
		if (strpos($url, '/api/v1/subscriptions') !== false && $method === 'POST' && preg_match('#/api/v1/subscriptions/?$#', $url)) {
			[$code, $answer] = $this->create_answer;
			if ($code === 0) {
				return new \WP_Error('http_request_failed', 'timed out');
			}
			// Økoskabet answers with the customer it has: the one asked for,
			// unless the test says otherwise.
			if ($code < 300 && ! isset($answer['customer'])) {
				$asked              = json_decode((string) ($args['body'] ?? ''), true);
				$answer['customer'] = array('email' => (string) ($asked['customer']['email'] ?? ''));
			}

			return $this->answer($code, $answer);
		}
		if (strpos($url, '/api/v1/shipments') !== false) {
			return $this->answer($method === 'POST' ? 201 : 200, array());
		}
		if ($method === 'GET' && preg_match('#/api/v1/subscriptions/\d+$#', $url)) {
			return $this->answer(200, $this->subscription_answer);
		}

		return $this->answer(200, array());
	}

	private function answer(int $code, array $body): array
	{
		return array('headers' => array(), 'body' => (string) wp_json_encode($body), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null);
	}

	/** @return array<int,array{method:string,url:string,body:mixed}> */
	private function creates(): array
	{
		return array_values(array_filter($this->calls, static function (array $call): bool {
			return $call['method'] === 'POST' && (bool) preg_match('#/api/v1/subscriptions/?$#', $call['url']);
		}));
	}

	private function a_product(string $price = '100', bool $marked = true): \WC_Product_Simple
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Grøntkasse');
		$product->set_regular_price($price);
		if ($marked) {
			$product->update_meta_data(OKO_ENGINE_SUBSCRIPTION_PRODUCT_META, 'yes');
		}
		$product->save();

		return $product;
	}

	/** A paid order to a locker on Friday 23 October, with one line as a subscription every 2 weeks. */
	private function an_order_with_a_subscription(string $rhythm = 'week:2'): \WC_Order
	{
		$product = $this->a_product();
		$order   = wc_create_order(array('customer_id' => self::factory()->user->create()));
		$line    = new \WC_Order_Item_Product();
		$line->set_product($product);
		$line->set_quantity(2);
		$line->set_subtotal('180');
		$line->set_total('180');
		$line->set_subtotal_tax('45');
		$line->set_taxes(array('subtotal' => array(1 => '45'), 'total' => array(1 => '45')));
		$line->add_meta_data('_' . OKO_ENGINE_RHYTHM_KEY, $rhythm, true);
		$order->add_item($line);

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id('hey_okoskabet_shipping_shed');
		$order->add_item($shipping);
		$order->set_billing_email('kunde@example.org');
		$order->set_billing_first_name('Kim');
		$order->update_meta_data('_billing_okoskabet_delivery_date', '2026-10-23');
		$order->update_meta_data('_billing_okoskabet_shed_id', '42');
		$order->update_meta_data('billing_okoskabet_done', '1');
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function paid(\WC_Order $order): \WC_Order
	{
		oko_engine_after_status($order->get_id(), 'pending', 'processing', wc_get_order($order->get_id()));

		return wc_get_order($order->get_id());
	}

	/** @return string[] */
	private function notes(\WC_Order $order): array
	{
		return array_map(static function ($note): string {
			return (string) $note->content;
		}, wc_get_order_notes(array('order_id' => $order->get_id())));
	}

	// --- Off -----------------------------------------------------------------

	public function test_off_nothing_is_offered_and_nothing_is_sent(): void
	{
		$this->setup = array();
		$order       = $this->an_order_with_a_subscription();

		$this->assertFalse(oko_engine_product_takes_subscription($this->a_product()));
		$this->paid($order);
		$this->assertSame(array(), $this->creates());
	}

	public function test_a_product_not_ticked_takes_no_subscription(): void
	{
		$this->assertFalse(oko_engine_product_takes_subscription($this->a_product('100', false)));
		$this->assertTrue(oko_engine_product_takes_subscription($this->a_product()));
	}

	// --- The offer -----------------------------------------------------------

	public function test_the_offer_is_the_shops_own_in_words(): void
	{
		$offer = oko_engine_offer(o_get_merchant());

		$this->assertSame(array('week:2' => oko_engine_rhythm_label('week:2'), 'month:1' => oko_engine_rhythm_label('month:1')), $offer['rhythms']);
		$this->assertSame(10, $offer['discount']);
	}

	public function test_the_offer_is_asked_once_and_then_kept(): void
	{
		oko_engine_offer(o_get_merchant());
		oko_engine_offer(o_get_merchant());

		$this->assertCount(1, array_filter($this->calls, static function (array $call): bool {
			return strpos($call['url'], '/offer') !== false;
		}));
	}

	public function test_when_okoskabet_does_not_answer_the_last_offer_stands(): void
	{
		$merchant = o_get_merchant();
		oko_engine_offer($merchant);
		delete_transient('oko_engine_offer_' . md5((string) $merchant['id'] . '|' . (string) $merchant['api_key']));

		remove_filter('pre_http_request', array($this, 'okoskabet'), 1);
		$down = static function () {
			return new \WP_Error('http_request_failed', 'down');
		};
		add_filter('pre_http_request', $down, 1);
		try {
			$this->assertSame(10, oko_engine_offer($merchant)['discount']);
		} finally {
			remove_filter('pre_http_request', $down, 1);
			add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
		}
	}

	public function test_a_shed_okoskabet_moved_the_order_into_is_where_the_subscription_goes(): void
	{
		$order = $this->an_order_with_a_subscription();
		foreach ($order->get_shipping_methods() as $line) {
			$line->set_method_id('hey_okoskabet_shipping_home');
			$line->save();
		}
		$order = wc_get_order($order->get_id());

		$this->assertSame(array('type' => 'shed_reservation', 'weekday' => 5, 'shed_id' => '42'), oko_engine_order_delivery($order));
	}

	public function test_rhythms_in_words(): void
	{
		$this->assertSame('every week', oko_engine_rhythm_label('week:1'));
		$this->assertSame('every 2 weeks', oko_engine_rhythm_label('week:2'));
		$this->assertSame('every month', oko_engine_rhythm_label('month:1'));
		$this->assertSame('every 3 months', oko_engine_rhythm_label('month:3'));
		$this->assertSame('every day', oko_engine_rhythm_label('day:1'));
		$this->assertSame('every 3 days', oko_engine_rhythm_label('day:3'));
		$this->assertSame('', oko_engine_rhythm_label('year:1'));
		$this->assertSame('', oko_engine_rhythm_label('week:0'));
	}

	// --- The cart ------------------------------------------------------------

	private function add_to_cart(\WC_Product $product, string $purchase, string $rhythm = ''): bool
	{
		wc_load_cart();
		$_POST = array('okoskabet_purchase' => $purchase, OKO_ENGINE_RHYTHM_KEY => $rhythm);
		try {
			if (! apply_filters('woocommerce_add_to_cart_validation', true, $product->get_id(), 1)) {
				return false;
			}

			return (bool) WC()->cart->add_to_cart($product->get_id(), 1);
		} finally {
			$_POST = array();
		}
	}

	public function test_a_subscription_goes_in_the_cart_with_its_rhythm_and_the_discount(): void
	{
		$product = $this->a_product('100');
		$this->assertTrue($this->add_to_cart($product, 'subscription', 'week:2'));
		$this->assertTrue($this->add_to_cart($product, 'once'));
		WC()->cart->calculate_totals();

		$by_rhythm = array();
		foreach (WC()->cart->get_cart() as $item) {
			$by_rhythm[oko_engine_cart_item_rhythm($item)] = (float) $item['data']->get_price();
		}
		$this->assertSame(array('week:2' => 90.0, '' => 100.0), $by_rhythm);

		// A second calculation does not take the discount off twice.
		WC()->cart->calculate_totals();
		foreach (WC()->cart->get_cart() as $item) {
			if (oko_engine_cart_item_rhythm($item) !== '') {
				$this->assertSame(90.0, (float) $item['data']->get_price());
			}
		}
		$this->assertTrue(oko_engine_cart_has_subscription());
	}

	public function test_a_rhythm_the_shop_does_not_offer_is_refused(): void
	{
		$this->assertFalse($this->add_to_cart($this->a_product(), 'subscription', 'week:1'));
		$this->assertFalse(oko_engine_cart_has_subscription());
	}

	public function test_a_product_not_ticked_cannot_be_put_in_as_a_subscription(): void
	{
		$this->assertFalse($this->add_to_cart($this->a_product('100', false), 'subscription', 'week:2'));
	}

	// --- The checkout --------------------------------------------------------

	public function test_against_production_only_the_card_gateway_is_left_for_a_subscription(): void
	{
		$product = $this->a_product();
		$this->assertTrue($this->add_to_cart($product, 'subscription', 'week:2'));
		$this->account(false);
		update_option('woocommerce_reepay_checkout_settings', array('enabled' => 'yes'));
		$gateways = array('reepay_checkout' => 'card', 'bacs' => 'bank', 'dibs_easy' => 'nexi');

		$this->assertSame(array('reepay_checkout' => 'card'), oko_engine_card_gateway_only($gateways));
		$this->assertTrue(oko_engine_account_required(false));

		$this->account(true);
		$this->assertSame($gateways, oko_engine_card_gateway_only($gateways), 'against staging every gateway stays');
	}

	public function test_without_a_subscription_the_checkout_is_as_before(): void
	{
		wc_load_cart();
		$gateways = array('reepay_checkout' => 'card', 'bacs' => 'bank');
		$this->account(false);

		$this->assertSame($gateways, oko_engine_card_gateway_only($gateways));
		$this->assertFalse(oko_engine_account_required(false));
	}

	public function test_frisbii_saves_the_card_for_an_order_with_a_subscription(): void
	{
		$this->assertTrue(oko_engine_frisbii_saves_card(false, $this->an_order_with_a_subscription()));
		$this->assertFalse(oko_engine_frisbii_saves_card(false, wc_create_order()));
	}

	// --- To the engine -------------------------------------------------------

	public function test_the_offer_says_which_deliveries_a_subscription_can_have(): void
	{
		$this->assertSame(array('shed_reservation'), oko_engine_offer(o_get_merchant())['types']);
	}

	// --- The freight ----------------------------------------------------------

	public function test_the_freight_is_read_for_the_types_offered_and_none_other(): void
	{
		$this->offer_delivery = array(
			'delivery_types' => array('shed_reservation', 'home_delivery'),
			'shipping'       => array('shed_reservation' => '29.00', 'home_delivery' => '49.50', 'store_pickup' => '10.00'),
		);

		$this->assertSame(array('shed_reservation' => 29.0, 'home_delivery' => 49.5), oko_engine_offer(o_get_merchant())['shipping']);
	}

	public function test_an_offer_kept_from_before_the_freight_is_asked_again(): void
	{
		$merchant = o_get_merchant();
		$key      = 'oko_engine_offer_' . md5((string) $merchant['id'] . '|' . (string) $merchant['api_key']);
		set_transient($key, array('rhythms' => array('week:2' => 'x'), 'discount' => 10, 'types' => array('shed_reservation')), HOUR_IN_SECONDS);
		$this->offer_delivery['shipping'] = array('shed_reservation' => '29.00');

		$this->assertSame(array('shed_reservation' => 29.0), oko_engine_offer($merchant)['shipping']);
	}

	public function test_the_last_offer_from_before_the_freight_stands_with_none(): void
	{
		$merchant = o_get_merchant();
		$key      = 'oko_engine_offer_' . md5((string) $merchant['id'] . '|' . (string) $merchant['api_key']);
		update_option($key . '_last', array('rhythms' => array('week:2' => 'x'), 'discount' => 10, 'types' => array('shed_reservation')), false);

		remove_filter('pre_http_request', array($this, 'okoskabet'), 1);
		$down = static function () {
			return new \WP_Error('http_request_failed', 'down');
		};
		add_filter('pre_http_request', $down, 1);
		try {
			$offer = oko_engine_offer($merchant);
		} finally {
			remove_filter('pre_http_request', $down, 1);
			add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
		}

		$this->assertSame(10, $offer['discount']);
		$this->assertSame(array(), $offer['shipping']);
	}

	public function test_the_freight_in_words(): void
	{
		$this->assertSame('', oko_engine_shipping_text(array()));
		$this->assertSame('', oko_engine_shipping_text(array('shed_reservation' => 0.0, 'home_delivery' => 0.0)));

		$one = oko_engine_shipping_text(array('shed_reservation' => 29.0, 'home_delivery' => 29.0));
		$this->assertStringContainsString(oko_engine_kroner(29.0), $one);
		$this->assertStringNotContainsString('door', $one);

		// Answered door first, said shed first.
		$each = oko_engine_shipping_text(array('home_delivery' => 49.5, 'store_pickup' => 0.0, 'shed_reservation' => 29.0));
		$this->assertStringContainsString(sprintf('%s to an Økoskab, %s to your door', oko_engine_kroner(29.0), oko_engine_kroner(49.5)), $each);
		$this->assertStringNotContainsString('shop', $each);
	}

	public function test_the_product_says_the_freight_beside_the_subscription(): void
	{
		$this->offer_delivery['shipping'] = array('shed_reservation' => '29.00');
		$this->assertStringContainsString(oko_engine_kroner(29.0), $this->choice());
	}

	public function test_without_freight_the_product_says_none(): void
	{
		$this->assertStringNotContainsString('okoskabet-subscription-freight', $this->choice());
	}

	public function test_my_account_says_the_freight_for_where_the_subscription_goes(): void
	{
		$this->offer_delivery = array(
			'delivery_types' => array('shed_reservation', 'home_delivery'),
			'shipping'       => array('shed_reservation' => '29.00', 'home_delivery' => '49.50'),
		);
		$html = $this->account_page(array('type' => 'home_delivery'));

		$this->assertStringContainsString(sprintf('Freight on each delivery: %s.', oko_engine_kroner(49.5)), $html);
		$this->assertStringNotContainsString(oko_engine_kroner(29.0), $html);
	}

	public function test_a_cancelled_subscription_says_no_freight(): void
	{
		$this->offer_delivery['shipping'] = array('shed_reservation' => '29.00');
		$html = $this->account_page(array('type' => 'shed_reservation'), 'ended');

		$this->assertStringNotContainsString('Freight on each delivery', $html);
	}

	public function test_kroner_that_end_in_a_full_stop_get_no_second_one(): void
	{
		// Danish kroner, "29,00 kr.", as the shops write them.
		$symbol = static function (): string {
			return 'kr.';
		};
		$position = get_option('woocommerce_currency_pos');
		add_filter('woocommerce_currency_symbol', $symbol);
		update_option('woocommerce_currency_pos', 'right_space');
		try {
			$this->assertStringEndsWith('kr.', oko_engine_kroner(29.0));
			$this->offer_delivery['shipping'] = array('shed_reservation' => '29.00');

			$this->assertStringContainsString('Freight on each delivery after the first: ' . oko_engine_kroner(29.0) . '<', $this->choice());
			$this->assertStringNotContainsString('kr..', $this->choice());
			$this->assertStringNotContainsString('kr..', $this->account_page(array('type' => 'shed_reservation')));
		} finally {
			remove_filter('woocommerce_currency_symbol', $symbol);
			update_option('woocommerce_currency_pos', $position);
		}
	}

	public function test_my_account_says_no_freight_where_there_is_none(): void
	{
		$this->assertStringNotContainsString('Freight on each delivery', $this->account_page(array('type' => 'shed_reservation')));
	}

	private function choice(): string
	{
		global $product;
		$product = $this->a_product();
		ob_start();
		oko_engine_render_choice();

		return (string) ob_get_clean();
	}

	/** @param array<string,mixed> $delivery */
	private function account_page(array $delivery, string $status = 'active'): string
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));
		wp_set_current_user($user);
		$this->subscription_answer = array(
			'id'         => 77,
			'status'     => $status,
			'rhythm'     => array('value' => 'week:2'),
			'delivery'   => $delivery,
			'lines'      => array(array('title' => 'Grøntkasse', 'quantity' => 1)),
			'deliveries' => array(array('id' => 2, 'status' => 'planned', 'delivery_date' => '2026-12-21')),
		);
		ob_start();
		oko_engine_render_account();

		return (string) ob_get_clean();
	}

	private function checkout_errors(string $chosen_rate): \WP_Error
	{
		WC()->session->set('chosen_shipping_methods', array($chosen_rate));
		$errors = new \WP_Error();
		oko_engine_check_delivery_type(array(), $errors);

		return $errors;
	}

	public function test_a_subscription_is_refused_before_payment_for_a_delivery_the_engine_does_not_run(): void
	{
		$this->assertTrue($this->add_to_cart($this->a_product(), 'subscription', 'week:2'));

		$this->assertFalse($this->checkout_errors('hey_okoskabet_shipping_shed:3')->has_errors(), 'the locker is run');
		$this->assertTrue($this->checkout_errors('hey_okoskabet_shipping_home:4')->has_errors(), 'home delivery is not');
		$this->assertTrue($this->checkout_errors('flat_rate:1')->has_errors(), 'nor is the shop\'s own shipping');
	}

	public function test_a_one_time_purchase_is_never_refused_for_its_delivery(): void
	{
		$this->assertTrue($this->add_to_cart($this->a_product(), 'once'));

		$this->assertFalse($this->checkout_errors('flat_rate:1')->has_errors());
	}

	public function test_a_coupon_on_the_first_order_is_not_charged_again_on_every_delivery(): void
	{
		$order = $this->an_order_with_a_subscription();
		foreach ($order->get_items() as $line) {
			$line->set_total('150');
			$line->set_taxes(array('subtotal' => array(1 => '45'), 'total' => array(1 => '37.50')));
			$line->save();
		}

		$lines = oko_engine_order_lines(wc_get_order($order->get_id()));
		$this->assertSame('112.50', $lines['week:2'][0]['unit_price']);
	}

	public function test_the_next_delivery_is_the_one_after_the_orders_own(): void
	{
		$deliveries = array(
			array('delivery_date' => '2026-10-23', 'shipment_reference' => '1001'),
			array('delivery_date' => '2026-11-06', 'shipment_reference' => null),
		);

		$this->assertSame('2026-11-06', oko_engine_next_delivery_date($deliveries, '1001'));
		$this->assertSame('', oko_engine_next_delivery_date(array(), '1001'));
	}

	public function test_what_okoskabet_found_wrong_is_on_the_note(): void
	{
		$this->create_answer = array(422, array('error' => 'invalid', 'errors' => array('address' => array('must match only 1 address'))));
		$order               = $this->paid($this->an_order_with_a_subscription());

		$this->assertStringContainsString('address: must match only 1 address', implode("\n", $this->notes($order)));
	}

	public function test_against_staging_the_subscription_is_created_without_a_card(): void
	{
		$order = $this->paid($this->an_order_with_a_subscription());

		$creates = $this->creates();
		$this->assertCount(1, $creates);
		$body = $creates[0]['body'];
		$this->assertSame('woo-' . wp_parse_url(home_url(), PHP_URL_HOST) . '-' . $order->get_id() . '-week-2', $body['reference']);
		$this->assertSame('week:2', $body['rhythm']);
		$this->assertSame(array('type' => 'shed_reservation', 'weekday' => 5, 'shed_id' => '42'), $body['delivery']);
		$this->assertSame('kunde@example.org', $body['customer']['email']);
		$this->assertSame(array('shipment_reference' => oko_shipment_reference($order)), $body['first_delivery']);
		$this->assertSame('112.50', $body['lines'][0]['unit_price'], '(180 + 45) / 2, tax included');
		$this->assertSame(2, $body['lines'][0]['quantity']);
		$this->assertArrayNotHasKey('payment', $body);

		$this->assertSame(array('week:2' => array('id' => 77, 'merchant' => 'default')), $order->get_meta(OKO_ENGINE_ORDER_META, true));
		$this->assertSame(array(77 => 'default'), oko_engine_customer_subscription_refs($order->get_customer_id()));
		$this->assertStringContainsString('#77', implode("\n", $this->notes($order)));
	}

	public function test_the_card_frisbii_saved_goes_with_it(): void
	{
		$this->account(false);
		$order = $this->an_order_with_a_subscription();
		$order->update_meta_data('_reepay_token', 'ca_1234abcd');
		$order->update_meta_data('_reepay_customer', 'cust-9');
		$order->save();
		$this->paid($order);

		$this->assertSame(
			array('provider' => 'frisbii', 'source' => 'ca_1234abcd', 'customer_handle' => 'cust-9'),
			$this->creates()[0]['body']['payment']
		);
	}

	public function test_against_production_without_a_card_nothing_is_sent_and_the_order_says_why_once(): void
	{
		$this->account(false);
		$order = $this->paid($this->an_order_with_a_subscription());
		$order = $this->paid($order);

		$this->assertSame(array(), $this->creates());
		$this->assertSame(array('week:2' => array('error' => 'no_card')), $order->get_meta(OKO_ENGINE_ORDER_META, true));
		$this->assertCount(1, array_filter($this->notes($order), static function (string $note): bool {
			return strpos($note, 'no_card') !== false;
		}));
	}

	public function test_a_subscription_created_is_never_sent_again(): void
	{
		$order = $this->paid($this->an_order_with_a_subscription());
		oko_engine_after_status($order->get_id(), 'processing', 'completed', $order);
		oko_engine_send_by_hand(wc_get_order($order->get_id()));

		$this->assertCount(1, $this->creates());
	}

	public function test_a_refusal_is_noted_once_and_again_when_sent_by_hand(): void
	{
		$this->create_answer = array(409, array('error' => 'delivery_differs'));
		$order               = $this->paid($this->an_order_with_a_subscription());
		$order               = $this->paid($order);

		$refusals = static function (array $notes): int {
			return count(array_filter($notes, static function (string $note): bool {
				return strpos($note, 'delivery_differs') !== false;
			}));
		};
		$this->assertSame(1, $refusals($this->notes($order)));

		oko_engine_send_by_hand($order);
		$this->assertSame(2, $refusals($this->notes($order)));
		$this->assertCount(3, $this->creates());
	}

	public function test_before_the_first_shipment_is_there_it_waits_and_tries_again(): void
	{
		$this->create_answer = array(422, array('error' => 'first_delivery_not_found'));
		$order               = $this->paid($this->an_order_with_a_subscription());

		$this->assertSame(1, (int) $order->get_meta(OKO_ENGINE_TRIES_META, true));
		$this->assertNotFalse(wp_next_scheduled('oko_engine_send_again', array($order->get_id())));
		$this->assertEmpty($order->get_meta(OKO_ENGINE_ORDER_META, true), 'nothing noted while it waits');

		wp_clear_scheduled_hook('oko_engine_send_again', array($order->get_id()));
	}

	public function test_one_order_holds_one_rhythm(): void
	{
		$product = $this->a_product();
		$this->assertTrue($this->add_to_cart($product, 'subscription', 'week:2'));
		$this->assertTrue($this->add_to_cart($this->a_product(), 'subscription', 'week:2'), 'the same rhythm again is fine');
		$this->assertFalse($this->add_to_cart($product, 'subscription', 'month:1'), 'another rhythm is not');
		$this->assertTrue($this->add_to_cart($product, 'once'), 'nor is a one-time purchase stopped');
	}

	public function test_the_block_checkout_refuses_a_delivery_the_engine_does_not_run_once_one_is_chosen(): void
	{
		$this->assertTrue($this->add_to_cart($this->a_product(), 'subscription', 'week:2'));

		WC()->session->set('chosen_shipping_methods', array());
		$errors = new \WP_Error();
		oko_engine_check_delivery_type_in_blocks($errors);
		$this->assertFalse($errors->has_errors(), 'nothing chosen yet');

		WC()->session->set('chosen_shipping_methods', array('hey_okoskabet_shipping_home:4'));
		oko_engine_check_delivery_type_in_blocks($errors);
		$this->assertTrue($errors->has_errors());
	}

	public function test_a_cancelled_order_cancels_its_subscription(): void
	{
		$order = $this->paid($this->an_order_with_a_subscription());
		oko_engine_after_status($order->get_id(), 'processing', 'cancelled', $order);

		$cancels = array_filter($this->calls, static function (array $call): bool {
			return $call['method'] === 'POST' && substr($call['url'], -strlen('/api/v1/subscriptions/77/cancel')) === '/api/v1/subscriptions/77/cancel';
		});
		$this->assertCount(1, $cancels);
		$this->assertStringContainsString('#77) is cancelled too', implode("\n", $this->notes($order)));
	}

	public function test_a_refunded_order_leaves_the_subscription_running_and_says_so(): void
	{
		$order = $this->paid($this->an_order_with_a_subscription());
		$calls = count($this->calls);
		oko_engine_after_status($order->get_id(), 'processing', 'refunded', $order);

		$this->assertCount($calls, $this->calls, 'nothing asked of Økoskabet');
		$this->assertStringContainsString('#77) still runs', implode("\n", $this->notes($order)));
	}

	public function test_a_frisbii_order_whose_card_is_not_there_yet_waits_for_it(): void
	{
		$this->account(false);
		$order = $this->an_order_with_a_subscription();
		$order->set_payment_method('reepay_checkout');
		$order->save();
		$order = $this->paid($order);

		$this->assertSame(array(), $this->creates());
		$this->assertSame(1, (int) $order->get_meta(OKO_ENGINE_TRIES_META, true));
		$this->assertNotFalse(wp_next_scheduled('oko_engine_send_again', array($order->get_id())));
		wp_clear_scheduled_hook('oko_engine_send_again', array($order->get_id()));

		$order->update_meta_data('_reepay_token', 'ca_late');
		$order->set_status('processing');
		$order->save();
		oko_engine_send_again($order->get_id());
		$this->assertSame('ca_late', $this->creates()[0]['body']['payment']['source']);
	}

	public function test_the_card_is_one_of_frisbiis_list(): void
	{
		$order = wc_create_order();
		$order->update_meta_data('_reepay_token', 'ca_first, ca_second');
		$this->assertSame('ca_first', oko_engine_card($order));

		$order->update_meta_data('_reepay_token', '');
		$this->assertSame('', oko_engine_card($order));
	}

	public function test_an_order_with_no_okoskabet_delivery_is_not_sent(): void
	{
		$order = $this->an_order_with_a_subscription();
		$order->delete_meta_data('_billing_okoskabet_delivery_date');
		$order->save();
		$order = $this->paid($order);

		$this->assertSame(array(), $this->creates());
		$this->assertSame(array('week:2' => array('error' => 'no_delivery')), $order->get_meta(OKO_ENGINE_ORDER_META, true));
	}

	public function test_an_order_without_a_subscription_is_left_alone(): void
	{
		$order = $this->an_order_with_a_subscription();
		foreach ($order->get_items() as $line) {
			$line->delete_meta_data('_' . OKO_ENGINE_RHYTHM_KEY);
			$line->save();
		}
		$this->paid(wc_get_order($order->get_id()));

		$this->assertSame(array(), $this->calls);
	}

	public function test_a_home_delivery_address_in_the_registers_parts(): void
	{
		$order = wc_create_order();
		$order->set_shipping_first_name('Kim');
		$order->set_shipping_last_name('Hansen');
		$order->set_shipping_address_1('Eksempelvej 12B, 1. tv');
		$order->set_shipping_postcode('8000');
		$order->set_shipping_city('Aarhus C');

		$address = oko_engine_address($order);
		$this->assertSame('Eksempelvej', $address['street_name']);
		$this->assertSame('12B', $address['house_number']);
		$this->assertSame('1. tv', $address['floor']);
		$this->assertSame('8000', $address['postal_code']);
		$this->assertSame('Kim Hansen', $address['recipient_name']);
	}

	public function test_a_new_customer_can_make_the_account_a_subscription_needs_at_checkout(): void
	{
		update_option('woocommerce_enable_signup_and_login_from_checkout', 'no');
		$this->assertFalse(WC()->checkout()->is_registration_enabled());

		WC()->cart->add_to_cart($this->a_product()->get_id(), 1, 0, array(), array(OKO_ENGINE_RHYTHM_KEY => 'week:2'));

		$this->assertTrue(WC()->checkout()->is_registration_required());
		$this->assertTrue(WC()->checkout()->is_registration_enabled());
	}

	public function test_the_customer_can_skip_the_delivery_after_the_one_already_booked(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));
		wp_set_current_user($user);
		$this->subscription_answer = array(
			'id'         => 77,
			'status'     => 'active',
			'rhythm'     => array('value' => 'week:2'),
			'lines'      => array(array('title' => 'Grøntkasse', 'quantity' => 1)),
			'deliveries' => array(
				array('id' => 1, 'status' => 'booked', 'delivery_date' => '2026-12-07'),
				array('id' => 2, 'status' => 'planned', 'delivery_date' => '2026-12-21'),
			),
		);

		ob_start();
		oko_engine_render_account();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('Next delivery Monday 7 December.', $html);
		$this->assertStringContainsString('name="delivery" value="2"', $html);
		$this->assertStringContainsString('value="skip">Skip the delivery 21 December</button>', $html);
	}

	public function test_a_button_under_my_account_reaches_the_engine_and_says_so(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));
		wc_clear_notices();

		oko_engine_account_action($user, 77, array('do' => 'skip', 'delivery' => '2'));

		$this->assertSame('POST', end($this->calls)['method']);
		$this->assertStringEndsWith('/api/v1/subscriptions/77/deliveries/2/skip', end($this->calls)['url']);
		$this->assertCount(1, wc_get_notices('success'));
	}

	public function test_a_button_for_someone_elses_subscription_is_refused(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));

		$this->expectException(\WPDieException::class);
		try {
			oko_engine_account_action($user, 78, array('do' => 'cancel'));
		} finally {
			$this->assertSame(array(), $this->calls);
		}
	}

	public function test_a_paused_subscription_offers_to_start_again_not_to_skip(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));
		wp_set_current_user($user);
		$this->subscription_answer = array(
			'id'         => 77,
			'status'     => 'paused',
			'rhythm'     => array('value' => 'week:2'),
			'lines'      => array(),
			'deliveries' => array(array('id' => 2, 'status' => 'skipped', 'delivery_date' => '2026-12-21')),
		);

		ob_start();
		oko_engine_render_account();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString('value="unskip"', $html);
		$this->assertStringNotContainsString('is skipped', $html);
		$this->assertStringContainsString('value="resume"', $html);
	}

	public function test_a_cancelled_subscription_shows_no_deliveries_ahead(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default'));
		wp_set_current_user($user);
		$this->subscription_answer = array(
			'id'         => 77,
			'status'     => 'ended',
			'rhythm'     => array('value' => 'week:2'),
			'lines'      => array(),
			'deliveries' => array(
				array('id' => 1, 'status' => 'booked', 'delivery_date' => '2026-12-07'),
				array('id' => 2, 'status' => 'skipped', 'delivery_date' => '2026-12-21'),
			),
		);

		ob_start();
		oko_engine_render_account();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('Cancelled', $html);
		$this->assertStringNotContainsString('Next delivery', $html);
		$this->assertStringNotContainsString('is skipped', $html);
		$this->assertStringNotContainsString('<form', $html);
		$this->assertStringNotContainsString('Changes apply', $html);
	}

	// --- After the review (the mill, 6/12) ----------------------------------

	public function test_a_subscription_answered_for_another_customer_is_not_taken(): void
	{
		$this->create_answer = array(200, array('id' => 77, 'customer' => array('email' => 'en.anden@example.org'), 'deliveries' => array()));
		$order               = $this->paid($this->an_order_with_a_subscription());

		$this->assertSame(array('week:2' => array('error' => 'reference_taken')), $order->get_meta(OKO_ENGINE_ORDER_META, true));
		$this->assertSame(array(), oko_engine_customer_subscription_refs($order->get_customer_id()));
		$this->assertStringContainsString('reference_taken', implode("\n", $this->notes($order)));
	}

	public function test_a_cart_kept_from_before_the_setting_was_switched_off_is_a_one_time_purchase(): void
	{
		$product = $this->a_product('100');
		WC()->cart->add_to_cart($product->get_id(), 1, 0, array(), array(OKO_ENGINE_RHYTHM_KEY => 'week:2'));
		$this->assertTrue(oko_engine_cart_has_subscription());

		$this->setup = array();
		// As the next page load has it: the product read afresh.
		foreach (WC()->cart->get_cart() as $key => $item) {
			WC()->cart->cart_contents[$key]['data'] = wc_get_product($product->get_id());
		}
		WC()->cart->calculate_totals();

		$this->assertFalse(oko_engine_cart_has_subscription());
		$this->assertEquals(100, WC()->cart->get_subtotal());
		$this->assertFalse(oko_engine_account_required(false), 'no account demanded for it');
	}

	public function test_a_cart_line_whose_product_lost_its_tick_is_a_one_time_purchase(): void
	{
		$product = $this->a_product('100');
		WC()->cart->add_to_cart($product->get_id(), 1, 0, array(), array(OKO_ENGINE_RHYTHM_KEY => 'week:2'));

		$product->update_meta_data(OKO_ENGINE_SUBSCRIPTION_PRODUCT_META, 'no');
		$product->save();
		foreach (WC()->cart->get_cart() as $key => $item) {
			WC()->cart->cart_contents[$key]['data'] = wc_get_product($product->get_id());
		}
		WC()->cart->calculate_totals();

		$this->assertFalse(oko_engine_cart_has_subscription());
		$this->assertEquals(100, WC()->cart->get_subtotal());
	}

	public function test_when_okoskabet_does_not_answer_it_waits_and_tries_again(): void
	{
		$this->create_answer = array(0, array());
		$order               = $this->paid($this->an_order_with_a_subscription());

		$this->assertSame(1, (int) $order->get_meta(OKO_ENGINE_TRIES_META, true));
		$this->assertNotFalse(wp_next_scheduled('oko_engine_send_again', array($order->get_id())));

		wp_clear_scheduled_hook('oko_engine_send_again', array($order->get_id()));
	}

	public function test_an_order_refunded_while_it_waits_gets_no_subscription(): void
	{
		$this->create_answer = array(422, array('error' => 'first_delivery_not_found'));
		$order               = $this->paid($this->an_order_with_a_subscription());
		$order->set_status('refunded');
		$order->save();

		$this->create_answer = array(201, array('id' => 77, 'deliveries' => array()));
		$this->calls         = array();
		oko_engine_send_again($order->get_id());

		$this->assertSame(array(), $this->creates());
		wp_clear_scheduled_hook('oko_engine_send_again', array($order->get_id()));
	}

	public function test_a_completed_order_cancelled_later_leaves_the_subscription_running(): void
	{
		$order = $this->paid($this->an_order_with_a_subscription());
		oko_engine_after_status($order->get_id(), 'completed', 'cancelled', $order);

		$this->assertSame(array(), array_filter($this->calls, static function (array $call): bool {
			return substr($call['url'], -strlen('/cancel')) === '/cancel';
		}));
		$this->assertStringContainsString('#77) still runs', implode("\n", $this->notes($order)));
	}

	public function test_my_account_stops_asking_when_okoskabet_does_not_answer(): void
	{
		$user = self::factory()->user->create(array('role' => 'customer'));
		update_user_meta($user, OKO_ENGINE_USER_META, array(77 => 'default', 78 => 'default'));
		wp_set_current_user($user);
		$no_answer = static function ($preempt, $args, $url) {
			return preg_match('#/api/v1/subscriptions/\d+$#', (string) $url) ? new \WP_Error('http_request_failed', 'timed out') : $preempt;
		};
		add_filter('pre_http_request', $no_answer, 2, 3);
		$asked = 0;
		$count = static function ($preempt, $args, $url) use (&$asked) {
			$asked += preg_match('#/api/v1/subscriptions/\d+$#', (string) $url);
			return $preempt;
		};
		add_filter('pre_http_request', $count, -1, 3);

		ob_start();
		oko_engine_render_account();
		$html = (string) ob_get_clean();
		remove_filter('pre_http_request', $no_answer, 2);
		remove_filter('pre_http_request', $count, -1);

		$this->assertSame(1, $asked);
		$this->assertStringContainsString('could be fetched from Økoskabet just now', $html);
		$this->assertStringNotContainsString('You have no subscriptions', $html);
	}
}
