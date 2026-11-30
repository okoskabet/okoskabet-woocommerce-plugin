<?php

/**
 * The order's weight, sent beside its goods as `order_weight_g`.
 *
 * Økoskabet only knew a shop's standard box, so the carrier was told 5 kg for
 * a box of 14 kg (Jysk Naturkød, 30/11-2026). The shop knows what it sold:
 * each product's weight times what is left of its line, the additions
 * included — or its own figure, through the `oko_order_weight_g` filter.
 */
class OrderWeightTest extends \Codeception\TestCase\WPTestCase
{
	use ConfiguresMerchant;

	/** @var array<int,array<string,mixed>> Every PUT body, decoded. */
	private $puts = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->a_merchant_with_an_account();
		update_option('woocommerce_weight_unit', 'kg');
		$this->puts = array();

		$puts = &$this->puts;
		add_filter('pre_http_request', static function ($preempt, $args, $url) use (&$puts) {
			if (strpos((string) $url, '/api/v1/shipments/') === false) {
				return array('response' => array('code' => 200), 'body' => '{}');
			}
			if (($args['method'] ?? 'GET') === 'PUT') {
				$puts[] = json_decode((string) $args['body'], true);
			}

			return array('response' => array('code' => 200), 'body' => '{}');
		}, 1, 3);
	}

	public function tearDown(): void
	{
		remove_all_filters('oko_order_weight_g');
		update_option('woocommerce_weight_unit', 'kg');
		$this->forget_the_merchant();
		parent::tearDown();
	}

	/** Weight times quantity, in grams, for each shape of delivery. */
	public function test_every_shape_carries_the_goods_weight_in_grams(): void
	{
		foreach (array('hey_okoskabet_shipping_home', 'hey_okoskabet_shipping_shed', 'hey_okoskabet_shipping_store_pickup') as $method) {
			$order = $this->an_order($method, array(array('1.25', 2), array('0.5', 1)));

			$payload = oko_shipment_payload($order, $this->merchant());

			$this->assertSame(3000, $payload['order_weight_g'], $method);
		}
	}

	/** A shop that weighs in grams is converted by WooCommerce, not by us. */
	public function test_the_shops_weight_unit_is_converted(): void
	{
		update_option('woocommerce_weight_unit', 'g');
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('400', 3)));

		$this->assertSame(1200, oko_shipment_payload($order, $this->merchant())['order_weight_g']);
	}

	/** A refunded line is goods taken off, and its weight with it. */
	public function test_a_refunded_quantity_weighs_nothing(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 3)));
		$items = $order->get_items('line_item');
		$item  = reset($items);

		$refund = wc_create_refund(array(
			'order_id'       => $order->get_id(),
			'amount'         => 100,
			'line_items'     => array($item->get_id() => array('qty' => 1, 'refund_total' => 100)),
			'refund_payment' => false,
			'restock_items'  => false,
		));
		$this->assertNotWPError($refund);

		$this->assertSame(4000, oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant())['order_weight_g']);
	}

	/** Products with no weight say nothing, and nothing is sent. */
	public function test_no_weight_leaves_the_key_out(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('', 2)));

		$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()));
	}

	/** The shop's own figure goes in place of ours. */
	public function test_the_filter_supplies_the_shops_own_figure(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('1', 1)));

		add_filter('oko_order_weight_g', static function ($grams, $order) {
			return $order instanceof \WC_Order ? 14250 : $grams;
		}, 10, 2);

		$this->assertSame(14250, oko_shipment_payload($order, $this->merchant())['order_weight_g']);
	}

	/** An answer that is not a positive number sends no weight at all. */
	public function test_a_filter_answer_that_is_not_positive_sends_nothing(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('1', 1)));

		foreach (array(0, -5, 'tung', null) as $answer) {
			remove_all_filters('oko_order_weight_g');
			add_filter('oko_order_weight_g', static function () use ($answer) {
				return $answer;
			});

			$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()), var_export($answer, true));
		}
	}

	/** An addition's goods ride along with the delivery, and so does their weight. */
	public function test_an_addition_adds_its_weight(): void
	{
		$parent   = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1)));
		$addition = $this->an_order('hey_okoskabet_shipping_home', array(array('0.75', 2)));

		$this->assertSame(3500, oko_weight_for($parent, array($addition)));
	}

	/** A changed line sends the goods, and the weight that changed with them. */
	public function test_a_changed_line_sends_the_new_weight_with_the_goods(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);
		$items = $order->get_items('line_item');
		$item  = reset($items);
		$item->set_quantity(3);
		$item->save();

		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertSame(array('line_items', 'order_weight_g'), array_keys($this->puts[0]));
		$this->assertSame(15000, $this->puts[0]['order_weight_g']);
	}

	/** An order whose weight has not moved sends no weight with a change. */
	public function test_an_unchanged_weight_is_not_sent_with_a_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		$order->set_billing_phone('+4531223344');
		$order->save();

		$this->assertSame(array(array('customer' => array('phone' => '+4531223344'))), $this->puts);
	}

	/**
	 * A weight that moved with nothing else — a product reweighed in the
	 * catalogue, a filter's answer — does not send the order by itself: every
	 * open order with that product would be sent on its next save, and a locked
	 * one would get a note about an edit nobody made.
	 */
	public function test_a_weight_that_moved_alone_sends_nothing(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		add_filter('oko_order_weight_g', static function () {
			return 14250;
		});
		$order->save();

		$this->assertSame(array(), $this->puts);
	}

	/** And goes with the next change. */
	public function test_a_weight_that_moved_alone_goes_with_the_next_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		add_filter('oko_order_weight_g', static function () {
			return 14250;
		});
		$order->set_billing_phone('+4531223344');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertSame(14250, $this->puts[0]['order_weight_g']);
	}

	/** A record from before the weight was sent does not make the next save send one. */
	public function test_a_record_without_a_weight_is_not_a_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(null);

		$order->save();

		$this->assertSame(array(), $this->puts);
	}

	/** But it goes with the next real change. */
	public function test_a_record_without_a_weight_sends_it_with_the_next_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(null);

		$order->set_billing_phone('+4531223344');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertSame(5000, $this->puts[0]['order_weight_g']);
		$this->assertSame(array('phone' => '+4531223344'), $this->puts[0]['customer']);
	}

	/** A weight the order no longer has is cleared with the next change. */
	public function test_a_weight_that_is_gone_is_cleared_with_the_next_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		add_filter('oko_order_weight_g', static function () {
			return 0;
		});
		$order->set_billing_phone('+4531223344');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertArrayHasKey('order_weight_g', $this->puts[0]);
		$this->assertNull($this->puts[0]['order_weight_g']);
	}

	/** An order with only a fingerprint from an older version is not resent for its weight. */
	public function test_a_fingerprint_without_a_weight_still_matches(): void
	{
		$order   = $this->an_order('hey_okoskabet_shipping_home', array(array('5', 1)));
		$payload = oko_shipment_payload($order, $this->merchant());
		$old     = $payload;
		unset($old['order_weight_g']);
		$order->update_meta_data(OKO_SENT_FINGERPRINT_META, oko_shipment_fingerprint($old));

		$held = oko_sent_according_to_the_fingerprint($order, $payload, $this->merchant());

		$this->assertIsArray($held);
		$this->assertArrayNotHasKey('order_weight_g', $held);
	}

	// ------------------------------------------------------------- helpers

	/** @return array<string,mixed> */
	private function merchant(): array
	{
		return array('id' => 'default', 'api_key' => 'test-key', 'staging' => true);
	}

	/**
	 * An order on this shipping line, of these products.
	 *
	 * @param array<int,array{0:string,1:int}> $products Weight in the shop's unit, quantity.
	 */
	private function an_order(string $method, array $products): \WC_Order
	{
		$order = wc_create_order();

		foreach ($products as $i => list($weight, $quantity)) {
			$product = new \WC_Product_Simple();
			$product->set_name('Vare ' . $i);
			$product->set_regular_price('100');
			$product->set_weight($weight);
			$product->save();
			$order->add_product($product, $quantity);
		}

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id($method);
		$shipping->set_method_title($method);
		$shipping->set_total('49');
		$order->add_item($shipping);
		$order->set_billing_first_name('Test');
		$order->set_billing_last_name('Kunde');
		$order->set_billing_phone('+4520600078');
		$order->set_billing_email('kunde@example.test');
		$order->set_shipping_first_name('Test');
		$order->set_shipping_last_name('Kunde');
		$order->set_shipping_address_1('Eksempelvej 12');
		$order->set_shipping_city('Eksempelby');
		$order->set_shipping_postcode('2200');
		$order->update_meta_data('_billing_okoskabet_delivery_date', '2026-12-08');
		if ($method === 'hey_okoskabet_shipping_shed') {
			$order->update_meta_data('_billing_okoskabet_shed_id', 'SKAB-1');
		}
		if ($method === 'hey_okoskabet_shipping_store_pickup') {
			$order->update_meta_data('_billing_okoskabet_pickup_location_id', '7');
		}
		$order->calculate_totals(false);
		$order->save();
		oko_keep_booked_reference($order, (string) $order->get_order_number());
		$order->save();

		return wc_get_order($order->get_id());
	}

	/**
	 * A home delivery of one 5 kg product, sent, with the record of what was
	 * sent — holding this weight, or, for null, a record from before the
	 * weight was sent at all.
	 */
	private function an_order_already_at_okoskabet(?int $recorded_weight): \WC_Order
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('5', 1)));
		$order->update_meta_data('billing_okoskabet_done', true);

		$payload = oko_shipment_payload($order, $this->merchant());
		if ($recorded_weight === null) {
			unset($payload['order_weight_g']);
		} else {
			$payload['order_weight_g'] = $recorded_weight;
		}
		oko_remember_what_was_sent($order, $payload);
		$order->save();
		$this->puts = array();

		return wc_get_order($order->get_id());
	}
}
