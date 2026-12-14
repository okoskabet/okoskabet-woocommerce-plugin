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

	/** @var int What Økoskabet answers a PUT with. */
	private $put_answer = 200;

	public function setUp(): void
	{
		parent::setUp();
		$this->a_merchant_with_an_account();
		update_option('woocommerce_weight_unit', 'kg');
		$this->puts       = array();
		$this->put_answer = 200;

		$puts   = &$this->puts;
		$answer = &$this->put_answer;
		add_filter('pre_http_request', static function ($preempt, $args, $url) use (&$puts, &$answer) {
			if (strpos((string) $url, '/api/v1/shipments/') === false) {
				return array('response' => array('code' => 200), 'body' => '{}');
			}
			if (($args['method'] ?? 'GET') === 'PUT') {
				$puts[] = json_decode((string) $args['body'], true);

				return array('response' => array('code' => $answer), 'body' => $answer < 300 ? '{}' : '{"error_message":"nej"}');
			}

			return array('response' => array('code' => 200), 'body' => '{}');
		}, 1, 3);
	}

	public function tearDown(): void
	{
		remove_all_filters('oko_order_weight_g');
		update_option('woocommerce_weight_unit', 'kg');
		update_option('woocommerce_price_decimal_sep', '.');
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
		// Hashed as 1.6.0 hashed it, not with today's function, which leaves
		// the weight out itself and so would prove nothing.
		$order->update_meta_data(OKO_SENT_FINGERPRINT_META, md5((string) wp_json_encode(oko_comparable_payload($old))));

		$held = oko_sent_according_to_the_fingerprint($order, $payload, $this->merchant());

		$this->assertIsArray($held);
		$this->assertArrayNotHasKey('order_weight_g', $held);
	}

	/** A tonne is the most Økoskabet takes; the plugin's own figure past it is not sent. */
	public function test_more_than_a_tonne_is_not_sent(): void
	{
		// Weights typed in grams in a shop that weighs in kilograms.
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('500', 3)));

		$given = array();
		add_filter('oko_order_weight_g', static function ($grams) use (&$given) {
			$given[] = $grams;
			return $grams;
		});

		$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()));
		$this->assertSame(array(0), $given, 'The filter is handed 0, not a figure past the limit.');
	}

	/** Nor is the filter's, however large, and it is bounded before it becomes an integer. */
	public function test_a_filter_answer_past_a_tonne_is_not_sent(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('1', 1)));

		foreach (array(1000000 => 1000000, 1000001 => null) as $answer => $sent) {
			$this->answer_the_filter($answer);
			$this->assertSame($sent, oko_shipment_payload($order, $this->merchant())['order_weight_g'] ?? null, (string) $answer);
		}

		foreach (array(1e9, 1e20, '1e20', INF, NAN, PHP_INT_MAX) as $answer) {
			$this->answer_the_filter($answer);
			$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()), var_export($answer, true));
		}
	}

	/** A weight that went past a tonne is cleared with the next change, as one gone is. */
	public function test_a_weight_past_a_tonne_is_cleared_with_the_next_change(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		$this->answer_the_filter(1500000);
		$order->set_billing_phone('+4531223344');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertArrayHasKey('order_weight_g', $this->puts[0]);
		$this->assertNull($this->puts[0]['order_weight_g']);
	}

	/** A product weight of nothing or less is no weight, and leaves the order without one. */
	public function test_a_weight_below_nothing_is_no_weight(): void
	{
		foreach (array('0', '-0.5') as $weight) {
			$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1), array($weight, 1)));

			$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()), $weight);
		}
	}

	/**
	 * All or nothing: one product without a weight leaves the order without
	 * one, or the weighed rest would go as the whole of it — a 500 g pack
	 * beside an unweighed box of meat went as 500 g (11/12-2026).
	 */
	public function test_one_product_without_a_weight_sends_no_weight(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('0.5', 1), array('', 1)));

		$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload($order, $this->merchant()));
	}

	/** A line refunded in full is no longer delivered, and needs no weight. */
	public function test_a_refunded_line_without_a_weight_does_not_count(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1), array('', 1)));
		$items = array_values($order->get_items('line_item'));

		$refund = wc_create_refund(array(
			'order_id'       => $order->get_id(),
			'amount'         => 100,
			'line_items'     => array($items[1]->get_id() => array('qty' => 1, 'refund_total' => 100)),
			'refund_payment' => false,
			'restock_items'  => false,
		));
		$this->assertNotWPError($refund);

		$this->assertSame(2000, oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant())['order_weight_g']);
	}

	/** A product that is not shipped weighs nothing and needs no weight. */
	public function test_a_virtual_product_needs_no_weight(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1)));

		$gift = new \WC_Product_Simple();
		$gift->set_name('Gavekort');
		$gift->set_regular_price('100');
		$gift->set_virtual(true);
		$gift->save();
		$order->add_product($gift, 1);
		$order->save();

		$this->assertSame(2000, oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant())['order_weight_g']);
	}

	/** A variation without a weight of its own has its parent's. */
	public function test_a_variation_has_its_parents_weight(): void
	{
		$variation = $this->a_variation('1.5', '');
		$order     = $this->an_order('hey_okoskabet_shipping_home', array());
		$order->add_product($variation, 2);
		$order->save();

		$this->assertSame(3000, oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant())['order_weight_g']);
	}

	/** An addition with a product without a weight leaves the delivery without one. */
	public function test_an_addition_without_a_weight_leaves_the_delivery_without_one(): void
	{
		$parent   = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1)));
		$addition = $this->an_order('hey_okoskabet_shipping_home', array(array('', 1)));

		$this->assertNull(oko_weight_for($parent, array($addition)));
		$this->assertNull(oko_weight_for($addition, array($parent)));
	}

	/** Without a full weight of its own the shop's filter may still answer. */
	public function test_the_filter_is_given_0_and_may_answer_without_a_full_weight(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1), array('', 1)));
		$given = array();
		add_filter('oko_order_weight_g', static function ($grams) use (&$given) {
			$given[] = $grams;

			return 7000;
		});

		$this->assertSame(7000, oko_shipment_payload($order, $this->merchant())['order_weight_g']);
		$this->assertSame(array(0), $given);
	}

	/**
	 * The settings page names the products that keep orders from carrying a
	 * weight: shipped products without one, a variable product by its
	 * variations, at most five of them by name.
	 */
	public function test_the_products_without_a_weight_are_counted(): void
	{
		$before = oko_products_without_weight()['count'];

		$this->a_product('Uden vægt', '', false);
		$this->a_product('Med vægt', '2', false);
		$this->a_product('Gavekort', '', true);
		$this->a_variation('1.5', '');
		$this->a_variation('', '');

		$counted = oko_products_without_weight();

		$this->assertSame($before + 2, $counted['count']);
		$names = array_column($counted['examples'], 'name');
		$this->assertContains('Uden vægt', $names);
		$this->assertNotContains('Med vægt', $names);
		$this->assertNotContains('Gavekort', $names);
		$this->assertLessThanOrEqual(5, count($counted['examples']));
	}

	/**
	 * The count reads the whole catalogue, so it is kept between views of the
	 * settings page, and forgotten as soon as a product changes.
	 */
	public function test_the_count_is_kept_until_a_product_changes(): void
	{
		global $wpdb;

		$product = $this->a_product('Uden vægt', '', false);
		$before  = oko_products_without_weight();

		$queries = $wpdb->num_queries;
		$this->assertSame($before, oko_products_without_weight());
		$this->assertLessThanOrEqual(2, $wpdb->num_queries - $queries, 'Kept, not counted again.');

		// Written past WooCommerce, as an import does: kept until it runs out.
		update_post_meta($product->get_id(), '_weight', '3');
		$this->assertSame($before['count'], oko_products_without_weight()['count']);

		// Saved in WooCommerce: counted again at once.
		$product = wc_get_product($product->get_id());
		$product->set_weight('3');
		$product->save();
		$this->assertSame($before['count'] - 1, oko_products_without_weight()['count']);

		// Trashed: gone from the count too.
		$other = $this->a_product('Også uden vægt', '', false);
		$with  = oko_products_without_weight()['count'];
		wp_trash_post($other->get_id());
		$this->assertSame($with - 1, oko_products_without_weight()['count']);
	}

	/**
	 * A Danish shop types "1,5". WooCommerce's own setter turns it into "1.5"
	 * with the shop's decimal separator, and so does reading a weight written
	 * straight into the meta; either way it is 1.5 kg.
	 */
	public function test_a_decimal_comma_is_read_as_woocommerce_reads_it(): void
	{
		update_option('woocommerce_price_decimal_sep', ',');

		$set = new \WC_Product_Simple();
		$set->set_name('Sat med komma');
		$set->set_weight('1,5');
		$set->save();

		$imported = new \WC_Product_Simple();
		$imported->set_name('Importeret med komma');
		$imported->save();
		update_post_meta($imported->get_id(), '_weight', '1,5');

		$order = $this->an_order('hey_okoskabet_shipping_home', array());
		$order->add_product(wc_get_product($set->get_id()), 1);
		$order->add_product(wc_get_product($imported->get_id()), 2);
		$order->save();

		$this->assertSame(4500, oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant())['order_weight_g']);
	}

	/**
	 * With a full stop as the shop's decimal separator WooCommerce reads "1,5"
	 * as 15, and so does the carrier's weight: what the changelog tells shops.
	 */
	public function test_a_comma_in_a_full_stop_shop_is_read_as_woocommerce_reads_it(): void
	{
		update_option('woocommerce_price_decimal_sep', '.');

		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('1,5', 1)));

		$items = $order->get_items('line_item');
		$this->assertSame('15', wc_get_product(reset($items)->get_product_id())->get_weight());
		$this->assertSame(15000, oko_shipment_payload($order, $this->merchant())['order_weight_g']);
	}

	/**
	 * A product deleted after the order has no weight any more: the order goes
	 * without one rather than without that product's, and nothing breaks.
	 */
	public function test_a_deleted_product_leaves_the_order_without_a_weight(): void
	{
		$order = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1), array('3', 1)));
		$items = $order->get_items('line_item');
		wp_delete_post(end($items)->get_product_id(), true);

		$this->assertArrayNotHasKey('order_weight_g', oko_shipment_payload(wc_get_order($order->get_id()), $this->merchant()));
	}

	/** A move from the door to a shed sends the whole order, its weight included. */
	public function test_a_change_of_shape_carries_the_weight(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		$this->answer_the_filter(14250);
		$order->update_meta_data('_billing_okoskabet_shed_id', 'SKAB-1');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertArrayHasKey('reservation', $this->puts[0]);
		$this->assertSame(14250, $this->puts[0]['order_weight_g']);
	}

	/** And clears a weight the order no longer has, which leaving it out would not. */
	public function test_a_change_of_shape_clears_a_weight_that_is_gone(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		$this->answer_the_filter(0);
		$order->update_meta_data('_billing_okoskabet_shed_id', 'SKAB-1');
		$order->save();

		$this->assertCount(1, $this->puts);
		$this->assertArrayHasKey('reservation', $this->puts[0]);
		$this->assertArrayHasKey('order_weight_g', $this->puts[0]);
		$this->assertNull($this->puts[0]['order_weight_g']);
	}

	/** A weight Økoskabet took is written down as sent, so it is not sent again. */
	public function test_a_weight_taken_is_recorded(): void
	{
		$order = $this->an_order_already_at_okoskabet(5000);

		$this->answer_the_filter(14250);
		$order->set_billing_phone('+4531223344');
		$order->save();

		$fresh = wc_get_order($order->get_id());
		$this->assertSame(14250, $fresh->get_meta(OKO_SENT_META, true)['order_weight_g']);
	}

	/** A weight refused is not, so the record still says what Økoskabet holds. */
	public function test_a_weight_refused_is_not_recorded(): void
	{
		$order            = $this->an_order_already_at_okoskabet(5000);
		$this->put_answer = 422;

		$this->answer_the_filter(14250);
		$order->set_billing_phone('+4531223344');
		$order->save();

		$fresh = wc_get_order($order->get_id());
		$this->assertCount(1, $this->puts);
		$this->assertSame(5000, $fresh->get_meta(OKO_SENT_META, true)['order_weight_g']);
	}

	/** An addition written onto the delivery takes the delivery's new weight with its goods. */
	public function test_an_addition_write_carries_the_new_weight(): void
	{
		$parent   = $this->an_order_already_at_okoskabet(5000);
		$addition = $this->an_order('hey_okoskabet_shipping_home', array(array('2', 1)));

		$this->assertSame(200, $this->write_addition($parent, $addition));

		$this->assertCount(1, $this->puts, 'The write, and no resend after it.');
		$this->assertSame(7000, $this->puts[0]['order_weight_g']);
		$this->assertSame(7000, wc_get_order($parent->get_id())->get_meta(OKO_SENT_META, true)['order_weight_g']);
	}

	/**
	 * Written as a real addition is: under the hold on the order's additions,
	 * and remembered on the order afterwards. Without the hold, a save in
	 * between (which HPOS makes of saving the meta) resends the order before
	 * it knows of its addition.
	 */
	private function write_addition(\WC_Order $parent, \WC_Order $addition): int
	{
		$hold = oko_lock_additions_to($parent->get_id());
		$this->assertNotSame('', $hold);

		try {
			$code = oko_write_shipment_contents($parent, array($addition), $this->merchant(), 'Tillæg');
			oko_remember_addition($parent, $addition);
		} finally {
			oko_unlock_additions_to($parent->get_id(), $hold);
		}

		return $code;
	}

	/** And an order that never had a weight gets no weight key at all. */
	public function test_an_addition_write_without_weights_sends_no_weight(): void
	{
		$parent = $this->an_order('hey_okoskabet_shipping_home', array(array('', 1)));
		oko_remember_what_was_sent($parent, oko_shipment_payload($parent, $this->merchant()));
		$parent->save_meta_data();
		$addition = $this->an_order('hey_okoskabet_shipping_home', array(array('', 1)));

		$this->write_addition($parent, $addition);

		$this->assertCount(1, $this->puts);
		$this->assertArrayNotHasKey('order_weight_g', $this->puts[0]);
	}

	private function answer_the_filter($answer): void
	{
		remove_all_filters('oko_order_weight_g');
		add_filter('oko_order_weight_g', static function () use ($answer) {
			return $answer;
		});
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
	private function a_product(string $name, string $weight, bool $virtual): \WC_Product_Simple
	{
		$product = new \WC_Product_Simple();
		$product->set_name($name);
		$product->set_regular_price('100');
		$product->set_weight($weight);
		$product->set_virtual($virtual);
		$product->set_status('publish');
		$product->save();

		return $product;
	}

	/** A published variable product's one variation, with these weights. */
	private function a_variation(string $parent_weight, string $own_weight): \WC_Product_Variation
	{
		$parent = new \WC_Product_Variable();
		$parent->set_name('Variabel ' . wp_generate_password(6, false));
		$parent->set_weight($parent_weight);
		$parent->set_status('publish');
		$parent->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id($parent->get_id());
		$variation->set_regular_price('100');
		$variation->set_weight($own_weight);
		$variation->set_status('publish');
		$variation->save();

		return wc_get_product($variation->get_id());
	}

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
