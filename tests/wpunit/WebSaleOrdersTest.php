<?php

/**
 * Commission sales through Økoskabet come into the shop as its own orders.
 *
 * The plugin fetches them with the shop's key, makes each one a paid order —
 * the shop's own product where Økoskabet names one, a line with the title and
 * price otherwise — and reports which order it became. The shipment is
 * Økoskabet's already, so the plugin never books one of these; a cancellation
 * deletes it under `web-<id>` like any other.
 */
class WebSaleOrdersTest extends \Codeception\TestCase\WPTestCase
{
	use ConfiguresMerchant;

	/** @var array<int,array{method:string,url:string,body:string}> */
	private array $requests = array();

	/** @var array<int,array<string,mixed>> What Økoskabet lists. */
	private array $sales = array();

	/** What Økoskabet answers a report with. */
	private int $report_answer = 200;

	/** What Økoskabet answers the list with. */
	private int $list_answer = 200;

	public function setUp(): void
	{
		parent::setUp();
		$this->a_merchant_with_an_account();
		update_option('woocommerce_manage_stock', 'yes');
		delete_option(OKO_WEB_SALE_LOCK_OPTION);
		delete_option(OKO_WEB_SALE_STATE_OPTION);

		add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
	}

	public function tearDown(): void
	{
		$this->forget_the_merchant();
		delete_option(OKO_WEB_SALE_LOCK_OPTION);
		delete_option(O_TEXTDOMAIN . '-settings');
		parent::tearDown();
	}

	/** Økoskabet, as far as these tests talk to it. */
	public function okoskabet($preempt, $args, $url)
	{
		$method = (string) ($args['method'] ?? 'GET');
		$this->requests[] = array('method' => $method, 'url' => (string) $url, 'body' => (string) ($args['body'] ?? ''));

		if ($method === 'GET' && strpos($url, '/api/v1/web_sale_orders') !== false) {
			return $this->answer($this->list_answer, $this->list_answer === 200 ? array('orders' => $this->sales) : array());
		}
		if ($method === 'POST' && preg_match('#/api/v1/web_sale_orders/[^/]+/created$#', $url)) {
			return $this->answer($this->report_answer, array());
		}
		if ($method === 'DELETE') {
			return $this->answer(204, null);
		}

		return $this->answer(201, array());
	}

	public function test_a_sale_becomes_a_paid_order_with_the_shops_product_and_a_line_of_its_own(): void
	{
		$product = $this->a_product_in_stock(10);
		$this->sales = array($this->a_sale('web-123', array(
			array('product_external_id' => (string) $product->get_id(), 'title' => 'Rugbrød', 'quantity' => 2, 'unit_price' => '45.00'),
			array('product_external_id' => null, 'title' => 'Æblemost fra gården', 'quantity' => 1, 'unit_price' => '160.00'),
		)));

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('web-123');
		$this->assertInstanceOf(\WC_Order::class, $order);
		$this->assertSame('processing', $order->get_status());
		$this->assertTrue($order->is_paid());
		$this->assertNotNull($order->get_date_paid());
		$this->assertSame('Foodshipper – Kommissionssalg Web', $order->get_payment_method_title());
		// The goods alone: the freight stays with Foodshipper.
		$this->assertSame('250.00', number_format((float) $order->get_total(), 2, '.', ''));

		$lines = array_values($order->get_items());
		$this->assertCount(2, $lines);
		$this->assertSame($product->get_id(), $lines[0]->get_product_id());
		$this->assertSame(2, $lines[0]->get_quantity());
		$this->assertSame(0, $lines[1]->get_product_id());
		$this->assertSame('Æblemost fra gården', $lines[1]->get_name());
		$this->assertEqualsWithDelta(160.0, (float) $lines[1]->get_total() + (float) $lines[1]->get_total_tax(), 0.01);

		$shipping = array_values($order->get_items('shipping'));
		$this->assertCount(1, $shipping);
		$this->assertContains($shipping[0]->get_method_title(), array('Delivered by Foodshipper', 'Leveres af Foodshipper'));
		$this->assertEqualsWithDelta(0.0, (float) $shipping[0]->get_total() + (float) $shipping[0]->get_total_tax(), 0.001);

		// Off the stock for the shop's own product, and only that.
		$this->assertSame(8, wc_get_product($product->get_id())->get_stock_quantity());

		$this->assertSame('Karen Blixen', $order->get_billing_first_name());
		$this->assertSame('Hansen', $order->get_billing_last_name());
		$this->assertSame('kunde@example.org', $order->get_billing_email());
		$this->assertSame('Eksempelvej 12', $order->get_shipping_address_1());
		$this->assertSame('8330', $order->get_shipping_postcode());
		$this->assertSame('2026-11-10', $order->get_meta('_billing_okoskabet_delivery_date', true));

		$notes = implode("\n", wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content'));
		$this->assertStringContainsString('web-123', $notes);
		$this->assertMatchesRegularExpression('/Shipping is paid to Foodshipper|Fragten er betalt til Foodshipper/', $notes);

		$reports = $this->requests_to('POST', '/api/v1/web_sale_orders/web-123/created');
		$this->assertCount(1, $reports);
		$this->assertSame(
			array('order_id' => (string) $order->get_id(), 'order_number' => (string) $order->get_order_number()),
			json_decode($reports[0]['body'], true)
		);
	}

	/**
	 * A variable product names no variant, so no stock is taken off any of
	 * them; a variation's own id names one, and its stock is taken.
	 */
	public function test_a_variable_product_is_a_line_of_its_own_and_a_variation_is_linked(): void
	{
		$parent = new \WC_Product_Variable();
		$parent->set_name('Æbler');
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id($parent->get_id());
		$variation->set_regular_price('30');
		$variation->set_manage_stock(true);
		$variation->set_stock_quantity(10);
		$variation->save();
		$other = new \WC_Product_Variation();
		$other->set_parent_id($parent->get_id());
		$other->set_regular_price('30');
		$other->set_manage_stock(true);
		$other->set_stock_quantity(10);
		$other->save();

		$this->sales = array($this->a_sale('web-123', array(
			array('product_external_id' => (string) $parent->get_id(), 'title' => 'Æbler, 1 kg', 'quantity' => 2, 'unit_price' => '30.00'),
			array('product_external_id' => (string) $variation->get_id(), 'title' => 'Æbler, 2 kg', 'quantity' => 1, 'unit_price' => '60.00'),
		)));
		$this->sales[0]['total'] = '120.00';

		oko_fetch_web_sale_orders();

		$lines = array();
		foreach (oko_web_sale_order('web-123')->get_items() as $line) {
			$lines[$line->get_name()] = $line;
		}
		$this->assertCount(2, $lines);
		$this->assertSame(0, $lines['Æbler, 1 kg']->get_product_id());
		$linked = array_values(array_diff_key($lines, array('Æbler, 1 kg' => true)));
		$this->assertSame($variation->get_id(), $linked[0]->get_variation_id());

		$this->assertSame(9, wc_get_product($variation->get_id())->get_stock_quantity());
		$this->assertSame(10, wc_get_product($other->get_id())->get_stock_quantity());
	}

	/** An answer with the full name only is split at its first space. */
	public function test_a_full_name_alone_is_split(): void
	{
		$sale = $this->a_sale('web-123');
		unset($sale['customer']['first_name'], $sale['customer']['last_name']);
		$this->sales = array($sale);

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('web-123');
		$this->assertSame('Karen', $order->get_billing_first_name());
		$this->assertSame('Blixen Hansen', $order->get_billing_last_name());
	}

	/**
	 * A sale to a shed has no delivery address; the customer's own address
	 * comes as `billing_address` and is the order's billing address only.
	 */
	public function test_a_sale_to_a_shed_is_billed_to_the_customers_own_address(): void
	{
		$sale                                = $this->a_sale('web-123');
		$sale['shipment_type']               = 'shed';
		$sale['shed_id']                     = 7;
		$sale['customer']['address']         = null;
		$sale['customer']['billing_address'] = array('street' => 'Bopælsvej 3', 'postal_code' => '8000', 'city' => 'Aarhus C', 'country' => 'DK');
		$this->sales                         = array($sale);

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('web-123');
		$this->assertSame('Bopælsvej 3', $order->get_billing_address_1());
		$this->assertSame('8000', $order->get_billing_postcode());
		$this->assertSame('Aarhus C', $order->get_billing_city());
		$this->assertSame('DK', $order->get_billing_country());
		$this->assertSame('', $order->get_shipping_address_1());
		$this->assertSame('', $order->get_shipping_city());
	}

	/** Without `billing_address` the delivery address is the billing address too. */
	public function test_without_a_billing_address_the_delivery_address_is_billed(): void
	{
		$this->sales = array($this->a_sale('web-123'));

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('web-123');
		$this->assertSame('Eksempelvej 12', $order->get_billing_address_1());
		$this->assertSame('Beder', $order->get_billing_city());
	}

	public function test_the_plugin_never_books_it_itself(): void
	{
		$this->sales = array($this->a_sale('web-123'));

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('web-123');
		$this->assertSame(array(), $this->requests_to('POST', '/api/v1/shipments'));
		$this->assertSame('web-123', oko_booked_reference($order));
		$this->assertSame('web-123', oko_shipment_reference($order));
		$this->assertNotEmpty($order->get_meta('billing_okoskabet_done', true));

		// Nor sends it again when the shop edits it: the shipment is Økoskabet's.
		$order->set_customer_note('Ring på');
		$order->save();
		$order->update_status('completed');
		$this->assertSame(array(), $this->requests_to('PUT', '/api/v1/shipments'));
	}

	/**
	 * A run that made the order and never heard back from the report lists the
	 * sale again. The same order is reported again, not made twice.
	 */
	public function test_a_sale_listed_again_is_not_made_twice(): void
	{
		$product = $this->a_product_in_stock(10);
		$this->sales = array($this->a_sale('web-123', array(
			array('product_external_id' => (string) $product->get_id(), 'title' => 'Rugbrød', 'quantity' => 2, 'unit_price' => '45.00'),
		)));

		$this->report_answer = 500;
		oko_fetch_web_sale_orders();
		$this->report_answer = 200;
		oko_fetch_web_sale_orders();

		$this->assertCount(1, oko_order_ids_with_meta(OKO_WEB_SALE_REFERENCE_META, 'web-123'));
		$this->assertSame(8, wc_get_product($product->get_id())->get_stock_quantity());

		$reports = $this->requests_to('POST', '/api/v1/web_sale_orders/web-123/created');
		$this->assertCount(2, $reports);
		$this->assertSame($reports[0]['body'], $reports[1]['body']);
	}

	/**
	 * A sale in the Track&Trace app comes under `app-<id>` and its own mark,
	 * and is taken in, reported and cancelled under that reference like one
	 * on okoskabet.dk.
	 */
	public function test_a_sale_in_the_app_is_taken_in_under_its_own_reference(): void
	{
		$sale         = $this->a_sale('app-77');
		$sale['mark'] = 'Kommissionssalg App';
		$this->sales  = array($sale, $this->a_sale('web-78'));

		oko_fetch_web_sale_orders();

		$order = oko_web_sale_order('app-77');
		$this->assertInstanceOf(\WC_Order::class, $order);
		$this->assertSame('processing', $order->get_status());
		$this->assertSame('Foodshipper – Kommissionssalg App', $order->get_payment_method_title());
		$this->assertSame('app-77', oko_booked_reference($order));
		$this->assertSame(array(), $this->requests_to('POST', '/api/v1/shipments'));
		$this->assertCount(1, $this->requests_to('POST', '/api/v1/web_sale_orders/app-77/created'));
		$this->assertInstanceOf(\WC_Order::class, oko_web_sale_order('web-78'));

		$order->update_status('cancelled');
		$deletes = $this->requests_to('DELETE', '/api/v1/shipments/');
		$this->assertCount(1, $deletes);
		$this->assertStringEndsWith('/api/v1/shipments/app-77', $deletes[0]['url']);
	}

	/** Cancelled in the shop, cancelled at Økoskabet, under the sale's reference. */
	public function test_cancelling_it_deletes_the_shipment_under_its_reference(): void
	{
		$this->sales = array($this->a_sale('web-123'));
		oko_fetch_web_sale_orders();

		oko_web_sale_order('web-123')->update_status('cancelled');

		$deletes = $this->requests_to('DELETE', '/api/v1/shipments/');
		$this->assertCount(1, $deletes);
		$this->assertStringEndsWith('/api/v1/shipments/web-123', $deletes[0]['url']);
	}

	/**
	 * Økoskabet has the sale as some other order. This one is then likely a
	 * second order for the same goods: on hold for the shop, said once.
	 */
	public function test_a_sale_reported_as_another_order_is_held_for_the_shop(): void
	{
		$this->sales = array($this->a_sale('web-123'));
		$this->report_answer = 409;

		oko_fetch_web_sale_orders();
		oko_fetch_web_sale_orders();

		$this->assertCount(1, oko_order_ids_with_meta(OKO_WEB_SALE_REFERENCE_META, 'web-123'));
		$order = oko_web_sale_order('web-123');
		$this->assertSame('on-hold', $order->get_status());
		$this->assertNotSame('', $order->get_meta(OKO_WEB_SALE_CONFLICT_META, true));

		// Held, not cancelled: a cancellation would release the customer's money.
		$this->assertSame(array(), $this->requests_to('DELETE', '/api/v1/shipments/'));

		// And the shipment is the other order's: this one does not keep its
		// reference, so cancelling the duplicate leaves the real sale alone.
		$this->assertSame('', oko_booked_reference($order));
		$order->update_status('cancelled');
		$this->assertSame(array(), $this->requests_to('DELETE', '/api/v1/shipments/'));

		$held = array_filter(
			wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content'),
			static fn(string $note): bool => strpos($note, 'another order') !== false || strpos($note, 'anden ordre') !== false
		);
		$this->assertCount(1, $held);
	}

	/** One sale that cannot be taken in leaves the rest to be. */
	public function test_one_bad_sale_does_not_stop_the_others(): void
	{
		$bad = $this->a_sale('web-1');
		$bad['lines'] = array();
		// A bare number is what the shop's own orders are booked under.
		$this->sales = array($bad, $this->a_sale('web-2/../x'), $this->a_sale('123'), $this->a_sale('web-2'));

		oko_fetch_web_sale_orders();

		$this->assertNull(oko_web_sale_order('web-1'));
		$this->assertNull(oko_web_sale_order('123'));
		$this->assertInstanceOf(\WC_Order::class, oko_web_sale_order('web-2'));
		$this->assertCount(1, $this->requests_to('POST', '/created'));
	}

	/**
	 * Another plugin that fails on the new order — an accounting plugin that
	 * falls over in `woocommerce_new_order` — stops the run after WooCommerce's
	 * first save. WooCommerce catches an `Exception` there itself, but not an
	 * `Error`, such as a plugin's TypeError. The order is there by then, under its reference, and the
	 * next run builds that one rather than making another.
	 */
	public function test_a_plugin_failing_on_the_new_order_does_not_make_another(): void
	{
		$product     = $this->a_product_in_stock(10);
		$this->sales = array($this->a_sale('web-123', array(
			array('product_external_id' => (string) $product->get_id(), 'title' => 'Rugbrød', 'quantity' => 2, 'unit_price' => '125.00'),
		)));
		$seen  = array();
		$throw = static function (int $order_id) use (&$seen): void {
			$seen[] = (string) wc_get_order($order_id)->get_meta(OKO_WEB_SALE_REFERENCE_META, true);
			throw new \Error('An accounting plugin fell over');
		};
		add_action('woocommerce_new_order', $throw);

		oko_fetch_web_sale_orders();
		remove_action('woocommerce_new_order', $throw);
		oko_fetch_web_sale_orders();
		oko_fetch_web_sale_orders();

		// The other plugin saw the order with its reference on it.
		$this->assertSame(array('web-123'), $seen);

		$made = wc_get_orders(array('created_via' => OKO_WEB_SALE_PAYMENT_METHOD, 'limit' => -1, 'return' => 'ids'));
		$this->assertCount(1, $made);
		$order = oko_web_sale_order('web-123');
		$this->assertSame($made[0], $order->get_id());
		$this->assertSame('processing', $order->get_status());
		$this->assertCount(1, $order->get_items());
		$this->assertCount(1, $order->get_items('shipping'));
		$this->assertSame('250.00', number_format((float) $order->get_total(), 2, '.', ''));
		$this->assertSame(8, wc_get_product($product->get_id())->get_stock_quantity());
		// Reported by the two runs after the one that stopped; Økoskabet here
		// lists the sale every time, and each report names the same order.
		$reports = $this->requests_to('POST', '/api/v1/web_sale_orders/web-123/created');
		$this->assertCount(2, $reports);
		$this->assertSame(array((string) $order->get_id()), array_unique(array_map(
			static fn(array $report): string => (string) (json_decode($report['body'], true)['order_id'] ?? ''),
			$reports
		)));
	}

	/**
	 * A site that is not production — a copy of the shop — takes sales only
	 * for an account on Økoskabet's staging, never for the live one.
	 */
	public function test_a_copy_of_the_shop_leaves_the_live_sales_alone(): void
	{
		\okoskabet_woocommerce_plugin\Integrations\Merchants::save_config(array(
			'default_merchant_id' => 'default',
			'merchants'           => array(
				'default' => array('id' => 'default', 'label' => 'D', 'api_key' => 'test-key', 'staging' => true),
				'live'    => array('id' => 'live', 'label' => 'L', 'api_key' => 'live-key', 'staging' => false),
			),
		));
		\okoskabet_woocommerce_plugin\Integrations\Merchants::purge_config_cache();

		$this->assertSame(array('default'), array_column(oko_web_sale_merchants('staging'), 'id'));
		$this->assertSame(array('default', 'live'), array_column(oko_web_sale_merchants('production'), 'id'));
	}

	/** A refused key is logged when it starts and when it ends, not every run. */
	public function test_a_failing_fetch_is_logged_when_it_changes(): void
	{
		$log      = (string) tempnam(sys_get_temp_dir(), 'oko');
		$previous = ini_set('error_log', $log);
		try {
			$this->list_answer = 401;
			oko_fetch_web_sale_orders();
			oko_fetch_web_sale_orders();
			$this->list_answer = 503;
			oko_fetch_web_sale_orders();
			oko_fetch_web_sale_orders();
			$this->list_answer = 200;
			oko_fetch_web_sale_orders();
			oko_fetch_web_sale_orders();
		} finally {
			ini_set('error_log', (string) $previous);
		}

		$lines = array_values(array_filter(
			explode("\n", (string) file_get_contents($log)),
			static fn(string $line): bool => strpos($line, 'Fetching commission sales') !== false
		));
		unlink($log);

		$this->assertCount(3, $lines, implode("\n", $lines));
		$this->assertStringContainsString('answered 401', $lines[0]);
		$this->assertStringContainsString('answered 503', $lines[1]);
		$this->assertStringContainsString('works again', $lines[2]);
	}

	/** A quantity that is not whole units is not guessed at: the sale waits. */
	public function test_a_line_in_part_units_is_not_taken_in(): void
	{
		$product = $this->a_product_in_stock(10);
		$this->sales = array($this->a_sale('web-123', array(
			array('product_external_id' => (string) $product->get_id(), 'title' => 'Rugbrød', 'quantity' => 0.5, 'unit_price' => '45.00'),
		)));

		oko_fetch_web_sale_orders();

		$this->assertNull(oko_web_sale_order('web-123'));
		$this->assertSame(10, wc_get_product($product->get_id())->get_stock_quantity());
		$this->assertSame(array(), $this->requests_to('POST', '/created'));
	}

	/** A run holding the fetch keeps a second out; one that died is taken over. */
	public function test_one_run_at_a_time(): void
	{
		$this->sales = array($this->a_sale('web-123'));

		$this->assertTrue(oko_take_hold(OKO_WEB_SALE_LOCK_OPTION, time() . ':other', OKO_WEB_SALE_LOCK_SECONDS));
		oko_fetch_web_sale_orders();
		$this->assertNull(oko_web_sale_order('web-123'));

		$stale = (time() - OKO_WEB_SALE_LOCK_SECONDS - 1) . ':dead';
		$GLOBALS['wpdb']->update($GLOBALS['wpdb']->options, array('option_value' => $stale), array('option_name' => OKO_WEB_SALE_LOCK_OPTION));
		oko_fetch_web_sale_orders();
		$this->assertInstanceOf(\WC_Order::class, oko_web_sale_order('web-123'));

		// Let go of after the run: the next one is not kept out.
		$this->assertTrue(oko_take_hold(OKO_WEB_SALE_LOCK_OPTION, time() . ':next', OKO_WEB_SALE_LOCK_SECONDS));
	}

	/** Økoskabet says a sale is waiting: it is an order by the time Økoskabet hears back. */
	public function test_a_wake_takes_the_sale_in_before_it_answers(): void
	{
		$this->sales = array($this->a_sale('web-123'));

		$response = $this->wake('web_sale_orders');

		$this->assertInstanceOf(\WP_REST_Response::class, $response);
		$this->assertSame(array('woke' => 'web_sale_orders'), $response->get_data());
		$this->assertInstanceOf(\WC_Order::class, oko_web_sale_order('web-123'));
		$this->assertCount(1, $this->requests_to('POST', '/api/v1/web_sale_orders/web-123/created'));
	}

	/** Another run fetching may have fetched before the sale: Økoskabet is told to ask again. */
	public function test_a_wake_while_another_run_fetches_is_answered_busy(): void
	{
		$this->sales = array($this->a_sale('web-123'));
		$this->assertTrue(oko_take_hold(OKO_WEB_SALE_LOCK_OPTION, time() . ':other', OKO_WEB_SALE_LOCK_SECONDS));

		$response = $this->wake('web_sale_orders');

		$this->assertInstanceOf(\WP_Error::class, $response);
		$this->assertSame('busy', $response->get_error_code());
		$this->assertSame(503, $response->get_error_data()['status']);
		$this->assertNull(oko_web_sale_order('web-123'));
	}

	/** Woken when there is a sale, the plugin asks by itself once an hour; a five-minute fetch is replaced. */
	public function test_the_fetch_by_itself_is_hourly_and_replaces_the_five_minute_one(): void
	{
		add_filter('wp_doing_cron', '__return_true');
		as_unschedule_all_actions(OKO_WEB_SALE_HOOK);
		delete_option(OKO_WEB_SALE_INTERVAL_OPTION);
		as_schedule_recurring_action(time() + 60, 300, OKO_WEB_SALE_HOOK, array(), OKO_WEB_SALE_GROUP);

		oko_schedule_web_sale_orders();

		$actions = as_get_scheduled_actions(array('hook' => OKO_WEB_SALE_HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING));
		$this->assertCount(1, $actions);
		$this->assertSame(HOUR_IN_SECONDS, (int) reset($actions)->get_schedule()->get_recurrence());

		// Asked again, the hourly one is left as it is.
		oko_schedule_web_sale_orders();
		$this->assertCount(1, as_get_scheduled_actions(array('hook' => OKO_WEB_SALE_HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING)));

		remove_all_filters('wp_doing_cron');
		as_unschedule_all_actions(OKO_WEB_SALE_HOOK);
		delete_option(OKO_WEB_SALE_INTERVAL_OPTION);
	}

	/** The customer has their receipt from Økoskabet; the shop still hears of the order. */
	public function test_the_shop_is_mailed_and_the_customer_is_not(): void
	{
		$this->sales = array($this->a_sale('web-123'));

		oko_fetch_web_sale_orders();
		$order = oko_web_sale_order('web-123');

		// Asked of the mails themselves rather than of what was sent. WooCommerce
		// builds its mailer once a request and says so with `woocommerce_email`,
		// which is where the plugin hooks in. In this suite the mailer outlives
		// the test that built it, while every hook added during a test is taken
		// off after it — WooCommerce's own triggers as well as ours — so here no
		// mail goes at all, and ours are hooked in again as on a fresh request.
		do_action('woocommerce_email', WC()->mailer());
		$emails = WC()->mailer()->get_emails();
		foreach ($emails as $email) {
			if ($email->is_customer_email()) {
				$email->object = $order;
				$this->assertFalse($email->is_enabled(), $email->id . ' would mail the customer.');
			}
		}
		$emails['WC_Email_New_Order']->object = $order;
		$this->assertTrue($emails['WC_Email_New_Order']->is_enabled(), 'The shop hears of the order.');

		// And only for these: a customer of the shop's own is mailed as ever.
		$own = wc_create_order();
		$emails['WC_Email_Customer_Processing_Order']->object = $own;
		$this->assertTrue($emails['WC_Email_Customer_Processing_Order']->is_enabled());
	}

	/** @param array<int,array<string,mixed>>|null $lines */
	private function a_sale(string $reference, ?array $lines = null): array
	{
		return array(
			'reference'     => $reference,
			'placed_at'     => '2026-11-04T10:12:00Z',
			'delivery_date' => '2026-11-10',
			'shipment_type' => 'home_delivery',
			'shed_id'       => null,
			'customer'      => array(
				'name'       => 'Karen Blixen Hansen',
				'first_name' => 'Karen Blixen',
				'last_name'  => 'Hansen',
				'email'      => 'kunde@example.org',
				'phone'      => '12345678',
				'address'    => array('street' => 'Eksempelvej 12', 'postal_code' => '8330', 'city' => 'Beder', 'country' => 'DK'),
			),
			'lines'          => $lines ?? array(array('product_external_id' => null, 'title' => 'Rugbrød', 'quantity' => 2, 'unit_price' => '125.00')),
			'shipping_price' => '0.00',
			'total'          => '250.00',
			'currency'       => 'DKK',
			'mark'           => 'Kommissionssalg Web',
		);
	}

	private function a_product_in_stock(int $stock): \WC_Product
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Rugbrød');
		$product->set_regular_price('45');
		$product->set_manage_stock(true);
		$product->set_stock_quantity($stock);
		$product->save();

		return $product;
	}

	/**
	 * Økoskabet waking the plugin, signed as it sends it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function wake(string $what)
	{
		update_option(O_TEXTDOMAIN . '-settings', array('_webhook_enabled' => 'on'));
		$config = get_option(\okoskabet_woocommerce_plugin\Integrations\Merchants::OPTION_KEY);
		$config['merchants']['default']['webhook_secret'] = 'hemmelighed';
		\okoskabet_woocommerce_plugin\Integrations\Merchants::save_config($config);

		$raw     = (string) wp_json_encode(array('wake' => $what, 'timestamp' => time()));
		$request = new \WP_REST_Request('POST', '/wp/v2/okoskabet/products/default');
		$request->set_url_params(array('merchant_id' => 'default'));
		$request->set_header('content-type', 'application/json');
		$request->set_header('x-hmac-sha256', hash_hmac('sha256', $raw, 'hemmelighed'));
		$request->set_body($raw);

		return (new \okoskabet_woocommerce_plugin\Rest\OkoRest())->handle_products($request);
	}

	/** @return array<int,array{method:string,url:string,body:string}> */
	private function requests_to(string $method, string $path): array
	{
		return array_values(array_filter(
			$this->requests,
			static fn(array $request): bool => $request['method'] === $method && strpos($request['url'], $path) !== false
		));
	}

	/** @param mixed $body */
	private function answer(int $code, $body): array
	{
		return array(
			'headers'  => array(),
			'body'     => $body === null ? '' : (string) wp_json_encode($body),
			'response' => array('code' => $code, 'message' => ''),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
