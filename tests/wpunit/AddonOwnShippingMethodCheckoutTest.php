<?php

use okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions;
use okoskabet_woocommerce_plugin\Integrations\Merchants;

/**
 * The shop's own add-on method, through WooCommerce's own checkout.
 *
 * AddonOwnShippingMethodTest calls our hook with a shipping line it built
 * itself. This posts a form to `WC_Checkout::process_checkout()` with a real
 * local pickup rate chosen, so the key the settings page stores
 * ("method_id:instance_id", from `oko_all_shipping_method_choices()`) is
 * compared with the shipping line WooCommerce actually writes — and then
 * moves the order on to processing, so what reaches Økoskabet is what the
 * shop would see.
 *
 * Every case but the first must leave Økoskabet untouched. On the ticked
 * method an order that cannot be linked to a delivery is refused at the
 * checkout: the method is the shop's price for riding along (0 kr. at
 * Gaardmester), and without an order to ride along with it was free freight
 * for an order nobody delivers — Gaardmester's 92264 of 3 December 2026.
 *
 * Except an order of the customer's that is past its cutoff. That goes
 * through on the shop's method and is not put on the delivery, as before
 * 1.7.0; refusing it stopped Gaardmester's customers from ordering at all
 * (13 December 2026).
 */
class AddonOwnShippingMethodCheckoutTest extends \Codeception\TestCase\WPTestCase
{
	/** What the ticked method is refused with when no number is written. */
	private const ASK_FOR_THE_NUMBER = 'This shipping method is for adding to an order you have already placed. Write the order number in the field for it, or choose another shipping method.';

	/** The shop's name: what the site is called in WordPress. */
	private const SHOP = 'Gaardmester & Co';

	/** @var int What Økoskabet answers a shipment lookup with. */
	private $shipment_code = 200;

	/** @var string The shipment's status in that answer. */
	private $shipment_status = 'registered';

	/** @var int The shop's "Tillæg til en igangværende ordre", ticked. */
	private $addon_pickup = 0;

	/** @var int Another local pickup of the shop's, not ticked. */
	private $other_pickup = 0;

	/** @var array<int,string> Every write to Økoskabet, as "METHOD path". */
	private $writes = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->writes          = array();
		$this->shipment_code   = 200;
		$this->shipment_status = 'registered';

		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		Merchants::save_config(array(
			'default_merchant_id' => 'default',
			'merchants'           => array(
				'default' => array('id' => 'default', 'label' => 'A', 'api_key' => 'key-a', 'staging' => true),
			),
		));
		$this->configure();
		update_option('blogname', self::SHOP);

		// Økoskabet has every shipment and takes every write; nothing leaves the test.
		add_filter('pre_http_request', function ($preempt, $args, $url) {
			if (strpos((string) $url, '/api/v1/') === false) {
				return $preempt;
			}
			$method = $args['method'] ?? 'GET';
			if ($method !== 'GET') {
				$this->writes[] = $method . ' ' . (string) wp_parse_url($url, PHP_URL_PATH);
			}

			if ($method === 'GET' && strpos((string) $url, '/api/v1/shipments/') !== false && $this->shipment_code !== 200) {
				return array('response' => array('code' => $this->shipment_code), 'body' => '{}');
			}

			return array(
				'response' => array('code' => 200),
				'body'     => wp_json_encode(array('shipment_reference' => 'x', 'status' => $this->shipment_status, 'notes' => '')),
			);
		}, 1, 3);

		// Two local pickups at 0 kr., in the zone every address falls into.
		$zone               = new \WC_Shipping_Zone(0);
		$this->addon_pickup = (int) $zone->add_shipping_method('local_pickup');
		$this->other_pickup = (int) $zone->add_shipping_method('local_pickup');
		foreach (array($this->addon_pickup => 'Tillæg til en igangværende ordre', $this->other_pickup => 'Afhentning på gården') as $id => $title) {
			update_option('woocommerce_local_pickup_' . $id . '_settings', array('title' => $title, 'cost' => '0', 'enabled' => 'yes'));
		}
		update_option('woocommerce_bacs_settings', array('enabled' => 'yes'));
		update_option('woocommerce_calc_taxes', 'no');

		// As the settings page stores it: the key oko_all_shipping_method_choices() offers.
		$this->assertArrayHasKey('local_pickup:' . $this->addon_pickup, oko_all_shipping_method_choices());
		$this->store_settings(array(
			'_ask_for_addition_order' => 'on',
			'_addon_shipping_methods' => array('local_pickup:' . $this->addon_pickup),
		));

		wc_load_cart();
		WC()->payment_gateways()->init();
		WC()->shipping()->load_shipping_methods();
		WC()->cart->empty_cart();
		WC()->session->set('order_awaiting_payment', 0);
		WC()->customer->set_billing_country('DK');
		WC()->customer->set_shipping_country('DK');
		WC()->customer->set_billing_postcode('8000');
		WC()->customer->set_shipping_postcode('8000');

		add_filter('wp_doing_ajax', '__return_true');
		add_filter('wp_die_ajax_handler', static function () {
			return static function ($message) {
				throw new \WPDieException(is_string($message) ? $message : '');
			};
		});
	}

	public function tearDown(): void
	{
		remove_all_filters('wp_doing_ajax');
		remove_all_filters('wp_die_ajax_handler');
		remove_all_filters('pre_http_request');
		$zone = new \WC_Shipping_Zone(0);
		$zone->delete_shipping_method($this->addon_pickup);
		$zone->delete_shipping_method($this->other_pickup);
		WC()->cart->empty_cart();
		delete_transient(o_configuration_transient_key('default'));
		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		delete_option(Delivery_Exceptions::OPTION_KEY);
		Delivery_Exceptions::purge_rules_cache();
		foreach (array_keys($_POST) as $key) {
			unset($_POST[$key], $_REQUEST[$key]);
		}
		parent::tearDown();
	}

	/** The ticked method and a number that counts: the goods go on that delivery. */
	public function test_the_ticked_method_with_a_good_number_rides_along(): void
	{
		$parent = $this->a_booked_order('+5 days');
		$order  = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number());

		$this->assertSame((string) $parent->get_id(), (string) $order->get_meta(OKO_ADDON_PARENT_ID_META, true));
		$this->assertSame(
			(string) $parent->get_meta('_billing_okoskabet_delivery_date', true),
			(string) $order->get_meta('_billing_okoskabet_delivery_date', true)
		);

		$order->update_status('processing');

		$this->assertCount(1, $this->writes, 'Written onto the earlier order\'s shipment, and nothing else.');
		$this->assertStringStartsWith('PUT ', $this->writes[0]);
		$this->assertSame(array($order->get_id()), oko_addition_ids(wc_get_order($parent->get_id())));
	}

	/**
	 * The ticked method, but nothing that links it: the checkout refuses it,
	 * says why, and no order is made.
	 *
	 * @dataProvider numbers_that_do_not_count
	 */
	public function test_the_ticked_method_without_a_number_that_counts_is_refused(string $case, string $said): void
	{
		$parent = $this->a_booked_order('+5 days');
		$number = array(
			'no number'      => '',
			'unknown number' => '70000001',
			'wrong email'    => (string) $parent->get_order_number(),
		)[$case];
		$email  = $case === 'wrong email' ? 'en-anden@example.com' : 'kunde@example.com';
		$this->assertSame(
			array('no number' => '', 'unknown number' => 'unknown', 'wrong email' => 'unknown')[$case],
			oko_addon_parent_order($number, $email)['reason'],
			'Refused for the reason this case is about.'
		);
		$orders_before = count(wc_get_orders(array('limit' => -1, 'return' => 'ids')));

		$reply = $this->checkout_reply($this->addon_pickup, $number, null, $email);

		$this->assert_refused($reply, $said);
		$this->assertCount($orders_before, wc_get_orders(array('limit' => -1, 'return' => 'ids')), 'No order made.');
		$this->assertSame(array(), $this->writes, 'Nothing sent to Økoskabet.');
		$this->assertSame(array(), oko_addition_ids(wc_get_order($parent->get_id())));
	}

	/** @return array<string,array{string,string}> */
	public function numbers_that_do_not_count(): array
	{
		return array(
			'no number'      => array('no number', self::ASK_FOR_THE_NUMBER),
			'unknown number' => array('unknown number', self::no_match()),
			'wrong email'    => array('wrong email', self::no_match()),
		);
	}

	/**
	 * An unknown number and another customer's answer word for word alike, so
	 * the checkout does not tell anybody whether a number exists.
	 */
	public function test_an_unknown_number_and_another_customers_are_told_the_same(): void
	{
		$parent = $this->a_booked_order('+5 days');

		$unknown = $this->messages_in($this->checkout_reply($this->addon_pickup, '70000001'));
		$theirs  = $this->messages_in($this->checkout_reply($this->addon_pickup, (string) $parent->get_order_number(), null, 'en-anden@example.com'));

		$this->assertSame($unknown, $theirs);
		$this->assertStringNotContainsString((string) $parent->get_order_number(), $theirs);
	}

	/**
	 * Every reason the customer's own order cannot take more goes through on
	 * the shop's method, and the checkout says which reason it was, the
	 * order's number and the shop to contact. Nothing reaches Økoskabet.
	 *
	 * @dataProvider reasons_it_goes_through
	 */
	public function test_each_reason_goes_through_and_says_why(string $reason, string $day, callable $arrange, callable $said): void
	{
		$parent = $this->a_booked_order($day);
		$arrange($this);
		$number = (string) $parent->get_order_number();
		$this->assertSame($reason, oko_addon_parent_order($number, 'kunde@example.com')['reason']);

		$notice = $this->notice_for_number($this->addon_pickup, $number);
		$this->assertStringContainsString(esc_html($said($number)), $notice);
		$this->assertStringContainsString(esc_html(self::SHOP), $notice);

		$order = $this->checkout_posting($this->addon_pickup, $number);
		$this->assert_the_shops_own($order, $parent);
	}

	/** @return array<string,array{string,string,callable,callable}> */
	public function reasons_it_goes_through(): array
	{
		$why = static function (string $sentence, string $tail): callable {
			return static function (string $number) use ($sentence, $tail): string {
				return sprintf(__($sentence, O_TEXTDOMAIN), $number) . ' ' . sprintf(__($tail, O_TEXTDOMAIN), self::SHOP);
			};
		};
		$nothing = static function (): void {
		};
		$tail = 'The goods therefore do not come with that delivery automatically. Contact %s if they should.';

		return array(
			'past the deadline' => array('cutoff', '-1 day', $nothing, static function (string $number): string {
				$last = oko_cutoff_for(gmdate('Y-m-d', strtotime('-1 day')), o_get_merchant());
				return sprintf(__('The deadline for adding more to order %1$s was %2$s.', O_TEXTDOMAIN), $number, oko_addon_deadline($last));
			}),
			'packed'            => array('sent', '+5 days', static function ($t): void {
				$t->shipment_status = 'ready_for_dispatch';
			}, static function (string $number): string {
				return sprintf(__('Order %1$s is already %2$s.', O_TEXTDOMAIN), $number, __('packed', O_TEXTDOMAIN));
			}),
			'delivered'         => array('sent', '+5 days', static function ($t): void {
				$t->shipment_status = 'fulfilled';
			}, static function (string $number): string {
				return sprintf(__('Order %1$s is already %2$s.', O_TEXTDOMAIN), $number, __('delivered', O_TEXTDOMAIN));
			}),
			'cancelled'         => array('cancelled', '+5 days', static function ($t): void {
				$t->shipment_status = 'cancelled';
			}, static function (string $number): string {
				return sprintf(__('Order %1$s is cancelled, so the goods cannot be added to it. Contact %2$s.', O_TEXTDOMAIN), $number, self::SHOP);
			}),
			'not at Økoskabet'  => array('not_at_okoskabet', '+5 days', static function ($t): void {
				$t->shipment_code = 404;
			}, $why('We cannot find the delivery for order %s.', 'The goods therefore do not come with it automatically. Contact %s.')),
			'could not ask'     => array('unreachable', '+5 days', static function ($t): void {
				$t->shipment_code = 503;
			}, $why('We cannot see right now whether order %s can take more.', $tail)),
		);
	}

	/** "Could not ask" never claims a deadline, whatever the date. */
	public function test_could_not_ask_does_not_claim_a_deadline(): void
	{
		$parent = $this->a_booked_order('+5 days');
		$this->shipment_code = 503;

		$notice = $this->notice_for_number($this->addon_pickup, (string) $parent->get_order_number());

		$this->assertStringNotContainsString(esc_html(__('The deadline for adding more to order %1$s was %2$s.', O_TEXTDOMAIN)), $notice);
		$this->assertStringNotContainsString('deadline', $notice);
		$this->assertStringNotContainsString('Fristen', $notice);
	}

	/** In Danish, as Gaardmester's customers read it: the deadline with "kl." and a dot in the time. */
	public function test_in_danish_the_deadline_reads_as_approved(): void
	{
		$parent = $this->a_booked_order('-1 day');
		load_textdomain(O_TEXTDOMAIN, dirname(__DIR__, 2) . '/languages/okoskabet-woocommerce-plugin-da_DK.mo');

		try {
			$notice = $this->notice_for_number($this->addon_pickup, (string) $parent->get_order_number());
		} finally {
			unload_textdomain(O_TEXTDOMAIN);
		}

		$this->assertStringContainsString('Fristen for at lægge mere til ordre ' . $parent->get_order_number() . ' var ', $notice);
		$this->assertMatchesRegularExpression('~ \d{1,2}/\d{1,2} kl\. 12\.00\. Varerne kommer derfor ikke automatisk med på den levering\. Kontakt ~u', $notice);
		$this->assertStringContainsString(esc_html(self::SHOP) . ', hvis de skal med.', $notice);
	}

	/**
	 * The shop is what the site is called in WordPress, whatever Økoskabet's
	 * configuration says, and "the shop" when the site has no name.
	 */
	public function test_the_shop_is_called_what_the_site_is_called(): void
	{
		$this->configure(array('name' => 'Navnet hos Økoskabet'));
		$this->assertSame(self::SHOP, oko_shop_name(), 'Read as written, not HTML-escaped.');

		update_option('blogname', '');
		$this->assertSame(__('the shop', O_TEXTDOMAIN), oko_shop_name());
		$this->assertStringContainsString(__('the shop', O_TEXTDOMAIN), self::no_match(oko_shop_name()));
	}

	/**
	 * The ticked method and the customer's own order, but past its cutoff: the
	 * checkout goes through on the shop's method, as before 1.7.0. Nothing is
	 * put on the earlier delivery and nothing is booked on its own — no
	 * delivery date of ours, so no shipment without one either. The shop
	 * handles it as the order it is.
	 */
	public function test_the_ticked_method_on_an_order_too_late_goes_through_on_its_own(): void
	{
		$parent = $this->a_booked_order('-1 day');
		$number = (string) $parent->get_order_number();
		$this->assertSame('cutoff', oko_addon_parent_order($number, 'kunde@example.com')['reason']);

		$order = $this->checkout_posting($this->addon_pickup, $number);

		$this->assert_the_shops_own($order, $parent);
		$order = wc_get_order($order->get_id());
		$this->assertSame('processing', $order->get_status(), 'Not held for the shop: it never rode along.');
		$this->assertSame('', (string) $order->get_meta(OKO_ADDITION_HELD_META, true));
	}

	/**
	 * Known by the rate chosen, not by the shape of its id: a shipping plugin
	 * may call its rates something other than "method:instance".
	 */
	public function test_the_ticked_method_under_another_rate_id_is_refused_too(): void
	{
		$addon = $this->addon_pickup;
		add_filter('woocommerce_package_rates', static function ($rates) use ($addon) {
			$renamed = array();
			foreach ($rates as $id => $rate) {
				if ($rate->get_instance_id() === $addon) {
					$rate->set_id('gaardmester-tillaeg');
					$id = 'gaardmester-tillaeg';
				}
				$renamed[$id] = $rate;
			}
			return $renamed;
		}, 5);

		$reply = $this->checkout_reply($this->addon_pickup, '', 'gaardmester-tillaeg');
		remove_all_filters('woocommerce_package_rates', 5);

		$this->assert_refused($reply, self::ASK_FOR_THE_NUMBER);
	}

	/** An order of the customer's that has no delivery of ours is not one to ride along with. */
	/**
	 * An order on the shop's own freight was never sent to Økoskabet, so it has
	 * no reference to be found by. Its customer was told the number and email
	 * did not match, when they did; they are told it is not one of ours
	 * (found in the full checkout test on :8090, 13 December 2026).
	 */
	public function test_an_order_on_the_shops_own_freight_is_not_a_delivery_of_ours(): void
	{
		$order = $this->an_order_on_the_shops_own_freight();

		$this->assertSame('not_a_delivery', oko_addon_parent_order((string) $order->get_order_number(), 'kunde@example.com')['reason']);
		$this->assertSame('unknown', oko_addon_parent_order((string) $order->get_order_number(), 'en-anden@example.com')['reason']);

		$reply = $this->checkout_reply($this->addon_pickup, (string) $order->get_order_number());
		$this->assert_refused($reply, sprintf(
			__('Order %1$s is not delivered by us, so nothing can be added to it here. Choose another shipping method, or contact %2$s.', O_TEXTDOMAIN),
			(string) $order->get_order_number(),
			self::SHOP
		));
	}

	/**
	 * An addition is never found by its own number. Its goods went onto the
	 * earlier order's delivery, and Økoskabet does not know it under a number
	 * of its own, so found here it would answer "not at Økoskabet" and go
	 * through at the addition's price on a delivery nobody makes, while the
	 * real order is still open (the mill on #115, 14 December 2026). It is
	 * unknown, as in 1.7.0; the customer writes the first order's number.
	 */
	public function test_an_additions_own_number_is_unknown(): void
	{
		$parent   = $this->a_booked_order('+5 days');
		$addition = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number());
		$this->assertSame((string) $parent->get_id(), (string) $addition->get_meta(OKO_ADDON_PARENT_ID_META, true));
		$this->writes = array();

		// Økoskabet knows the earlier order, not the addition.
		$this->shipment_code = 404;
		$number              = (string) $addition->get_order_number();
		$this->assertSame('unknown', oko_addon_parent_order($number, 'kunde@example.com')['reason']);

		$orders_before = count(wc_get_orders(array('limit' => -1, 'return' => 'ids')));
		$this->assert_refused($this->checkout_reply($this->addon_pickup, $number), self::no_match());
		$this->assertCount($orders_before, wc_get_orders(array('limit' => -1, 'return' => 'ids')), 'No order made.');
		$this->assertSame(array(), $this->writes, 'Nothing sent to Økoskabet.');

		// The earlier order still takes more, by its own number.
		$this->shipment_code = 200;
		$this->assertSame($parent->get_id(), oko_addon_parent_order((string) $parent->get_order_number(), 'kunde@example.com')['order']->get_id());
	}

	/**
	 * An earlier order with a delivery date that never reached Økoskabet —
	 * waiting for payment, or a booking that failed — goes through on the
	 * shop's method as "not at Økoskabet": its own order at the method's
	 * price, linked to nothing, nothing sent. In 1.7.0 it was refused as
	 * unknown. Marc's word on #115, 14 December 2026: let it go through.
	 */
	public function test_an_earlier_order_never_booked_goes_through_on_its_own(): void
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Kartofler');
		$product->set_regular_price('30');
		$product->save();

		$earlier = wc_create_order();
		$earlier->add_product($product, 1);
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id('hey_okoskabet_shipping_home');
		$shipping->set_method_title('Økoskabet');
		$earlier->add_item($shipping);
		$earlier->set_billing_email('kunde@example.com');
		$earlier->update_meta_data('_billing_okoskabet_delivery_date', gmdate('Y-m-d', strtotime('+5 days')));
		$earlier->set_status('pending');
		$earlier->save();
		$this->shipment_code = 404;

		$number = (string) $earlier->get_order_number();
		$this->assertSame('not_at_okoskabet', oko_addon_parent_order($number, 'kunde@example.com')['reason']);

		$notice = $this->notice_for_number($this->addon_pickup, $number);
		$this->assertStringContainsString(esc_html(sprintf(__('We cannot find the delivery for order %s.', O_TEXTDOMAIN), $number)), $notice);

		$order = $this->checkout_posting($this->addon_pickup, $number);
		$this->assertSame(0.0, (float) $order->get_shipping_total(), 'The shop\'s own method, at its own price.');
		$this->assert_the_shops_own($order, $earlier);
	}

	/**
	 * Late is full freight on Økoskabet's methods. Only an order that can take
	 * more rides along for nothing; one that was found but cannot (too late,
	 * sent, cancelled) is the shop's ordinary price, which the checkout has
	 * just told the customer.
	 */
	public function test_on_our_methods_too_late_costs_the_full_freight(): void
	{
		$late = $this->a_booked_order('-1 day');
		$open = $this->a_booked_order('+5 days');
		$_POST['billing_email'] = 'kunde@example.com';

		$cost = function (string $number): float {
			$_POST['billing_order_id'] = $number;
			$rate = new \WC_Shipping_Rate('hey_okoskabet_shipping_home', 'Økoskabet', 49, array(), 'hey_okoskabet_shipping_home');
			$out  = oko_addon_rides_along_for_free(array($rate->get_id() => $rate), array());

			return (float) reset($out)->get_cost();
		};

		$this->assertNotNull(oko_addon_parent_order((string) $late->get_order_number(), 'kunde@example.com')['found'], 'Found, so the two fields differ.');
		$this->assertSame(49.0, $cost((string) $late->get_order_number()), 'Too late: the full freight.');
		$this->assertSame(0.0, $cost((string) $open->get_order_number()), 'On time: along for nothing.');
	}

	/**
	 * Found by the number it prints, never by an id that happens to equal what
	 * was typed: with a numbering plugin those are different orders.
	 */
	public function test_an_order_is_not_found_by_an_id_that_is_not_its_number(): void
	{
		$order    = $this->an_order_on_the_shops_own_freight();
		$numbered = static function ($number, $o) {
			return 'GM' . $o->get_id();
		};
		add_filter('woocommerce_order_number', $numbered, 10, 2);

		try {
			$this->assertSame('unknown', oko_addon_parent_order((string) $order->get_id(), 'kunde@example.com')['reason']);
			$this->assertSame('not_a_delivery', oko_addon_parent_order('GM' . $order->get_id(), 'kunde@example.com')['reason']);
		} finally {
			remove_filter('woocommerce_order_number', $numbered, 10);
		}
	}

	public function test_the_ticked_method_on_an_order_without_a_delivery_is_refused(): void
	{
		$parent = $this->a_booked_order('+5 days');
		$parent->delete_meta_data('_billing_okoskabet_delivery_date');
		$parent->save();

		$reply = $this->checkout_reply($this->addon_pickup, (string) $parent->get_order_number());

		$this->assert_refused($reply, sprintf(
			__('Order %1$s is not delivered by us, so nothing can be added to it here. Choose another shipping method, or contact %2$s.', O_TEXTDOMAIN),
			(string) $parent->get_order_number(),
			self::SHOP
		));
	}

	/** Another local pickup, not ticked, with a good number: the shop's own. */
	public function test_a_method_that_is_not_ticked_is_the_shops_own(): void
	{
		$parent = $this->a_booked_order('+5 days');
		$order  = $this->checkout_posting($this->other_pickup, (string) $parent->get_order_number());

		$this->assert_the_shops_own($order, $parent);
	}

	/** Additions turned off: the ticked method and a good number are the shop's own. */
	public function test_with_additions_off_the_ticked_method_is_the_shops_own(): void
	{
		$this->store_settings(array(
			'_ask_for_addition_order' => '',
			'_addon_shipping_methods' => array('local_pickup:' . $this->addon_pickup),
		));
		$parent = $this->a_booked_order('+5 days');
		$order  = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number());

		$this->assert_the_shops_own($order, $parent);
	}

	/**
	 * Saved with nothing ticked and never saved at all are the same thing.
	 * CMB2 drops an empty multicheck from the option; an older save may have
	 * left an empty string.
	 *
	 * @dataProvider nothing_ticked
	 */
	public function test_nothing_ticked_is_the_shops_own($stored): void
	{
		$settings = array('_ask_for_addition_order' => 'on');
		if ($stored !== null) {
			$settings['_addon_shipping_methods'] = $stored;
		}
		$this->store_settings($settings);

		$parent = $this->a_booked_order('+5 days');
		$order  = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number());

		$this->assert_the_shops_own($order, $parent);
	}

	/** @return array<string,array{mixed}> */
	public function nothing_ticked(): array
	{
		return array(
			'never saved'        => array(null),
			'saved empty'        => array(''),
			'saved as no ticks'  => array(array()),
		);
	}

	// --- What the checkout says -------------------------------------------

	/**
	 * On the ticked method the checkout says, before the button is pressed,
	 * what it will refuse: not a delivery of its own, which it will not get,
	 * but what is missing and that another method will do.
	 *
	 * @dataProvider refusals
	 */
	public function test_on_the_ticked_method_the_checkout_promises_no_delivery(string $case, string $said, string $not_said): void
	{
		$notice = $this->notice_for($this->addon_pickup, $case);

		$this->assertStringContainsString('okoskabet-addon-notice', $notice);
		$this->assertStringContainsString(esc_html($said), $notice);
		$this->assertStringNotContainsString(esc_html($not_said), $notice);
	}

	/**
	 * On a method that is not ticked the order does go on its own, so the
	 * checkout says so as before — and the case above is not passing because
	 * the notice changed for everyone.
	 *
	 * @dataProvider refusals
	 */
	public function test_on_another_method_the_checkout_still_says_it_goes_on_its_own(string $case, string $not_said, string $said): void
	{
		$notice = $this->notice_for($this->other_pickup, $case);

		$this->assertStringContainsString(esc_html($said), $notice);
		$this->assertStringNotContainsString(esc_html($not_said), $notice);
	}

	/** @return array<string,array{string,string,string}> Case, on the ticked method, otherwise. */
	public function refusals(): array
	{
		return array(
			'unknown number' => array(
				'unknown number',
				self::no_match(),
				sprintf(__('Order number and email address do not match, so this is ordered on its own, with its own delivery and freight. Contact %s if it should go with another order.', O_TEXTDOMAIN), self::SHOP),
			),
			'too late'       => array(
				'too late',
				sprintf(__('The goods therefore do not come with that delivery automatically. Contact %s if they should.', O_TEXTDOMAIN), self::SHOP),
				__('This is ordered on its own, with its own delivery and freight.', O_TEXTDOMAIN),
			),
		);
	}

	/** What the ticked method is refused with for a number that does not match the email. */
	private static function no_match(string $shop = self::SHOP): string
	{
		return sprintf(__('Order number and email address do not match. Check both, or contact %s.', O_TEXTDOMAIN), $shop);
	}

	/** Past the cutoff on the ticked method the checkout no longer tells the customer to choose another method. */
	public function test_on_the_ticked_method_too_late_is_not_told_to_choose_another(): void
	{
		$notice = $this->notice_for($this->addon_pickup, 'too late');

		$this->assertStringNotContainsString(esc_html(__('Choose another shipping method.', O_TEXTDOMAIN)), $notice);
		$this->assertStringNotContainsString('choose another shipping method', $notice);
	}

	/** On the ticked method with no number yet, the checkout says what the method is for. */
	public function test_on_the_ticked_method_without_a_number_the_checkout_asks_for_one(): void
	{
		$this->a_basket();
		WC()->session->set('chosen_shipping_methods', array('local_pickup:' . $this->addon_pickup));
		$_POST['billing_order_id'] = '';
		$_POST['billing_email']    = 'kunde@example.com';
		WC()->cart->calculate_totals();

		ob_start();
		oko_addon_say_if_it_is_too_late();
		$notice = (string) ob_get_clean();

		$this->assertStringContainsString(esc_html(__(self::ASK_FOR_THE_NUMBER, O_TEXTDOMAIN)), $notice);
	}

	/**
	 * Fresh produce past the shop's own deadline for it is refused on the
	 * ticked method, even though the earlier order is still open: the
	 * customer is told which goods, the delivery, the deadline, and that
	 * removing them lets the rest ride along. Gaardmester, order 94031:
	 * fruit and vegetables added at 16.21 to a delivery whose fresh-produce
	 * deadline was 09.00 (16 December 2026).
	 */
	public function test_goods_past_their_own_deadline_are_refused(): void
	{
		$parent = $this->a_booked_order('+2 days');
		$number = (string) $parent->get_order_number();
		$this->fresh_produce_closes(3);
		$orders_before = count(wc_get_orders(array('limit' => -1, 'return' => 'ids')));

		$reply = $this->checkout_reply($this->addon_pickup, $number, null, 'kunde@example.com', array('Gulerødder' => true, 'Rugbrød' => false));

		$this->assertStringContainsString('"result":"failure"', $reply);
		$said = $this->messages_in($reply);
		$this->assertStringContainsString('Gulerødder for delivery on ', $said);
		$this->assertStringNotContainsString('Rugbrød', $said, 'Only the goods the deadline holds back.');
		$this->assertStringContainsString(' had to be ordered by ', $said);
		$this->assertStringContainsString(sprintf(__('Remove them from the basket to add the rest to order %s, or choose another shipping method.', O_TEXTDOMAIN), $number), $said);
		$this->assertCount($orders_before, wc_get_orders(array('limit' => -1, 'return' => 'ids')), 'No order made.');
		$this->assertSame(array(), $this->writes, 'Nothing sent to Økoskabet.');
		$this->assertSame(array(), oko_addition_ids(wc_get_order($parent->get_id())));
	}

	/** Without the held-back goods, the rest rides along as before. */
	public function test_without_the_late_goods_the_rest_rides_along(): void
	{
		$parent = $this->a_booked_order('+2 days');
		$this->fresh_produce_closes(3);

		$order = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number(), array('Rugbrød' => false));

		$this->assertSame((string) $parent->get_id(), (string) $order->get_meta(OKO_ADDON_PARENT_ID_META, true));
	}

	/** Before the deadline for them, fresh produce rides along too. */
	public function test_goods_before_their_deadline_ride_along(): void
	{
		$parent = $this->a_booked_order('+5 days');
		$this->fresh_produce_closes(1);

		$order = $this->checkout_posting($this->addon_pickup, (string) $parent->get_order_number(), array('Gulerødder' => true));

		$this->assertSame((string) $parent->get_id(), (string) $order->get_meta(OKO_ADDON_PARENT_ID_META, true));
	}

	/** On one of our own methods it is not refused: it goes on its own, and the checkout says why. */
	public function test_on_another_method_late_goods_go_on_their_own(): void
	{
		$parent = $this->a_booked_order('+2 days');
		$this->fresh_produce_closes(3);

		$notice = $this->notice_for_number($this->other_pickup, (string) $parent->get_order_number(), array('Gulerødder' => true));

		$this->assertStringContainsString('Gulerødder for delivery on ', $notice);
		$this->assertStringContainsString(esc_html(__('This is ordered on its own, with its own delivery and freight.', O_TEXTDOMAIN)), $notice);
	}

	/** In Danish, as Gaardmester's customers read it. */
	public function test_in_danish_late_goods_read_as_approved(): void
	{
		$parent = $this->a_booked_order('+2 days');
		$number = (string) $parent->get_order_number();
		$this->fresh_produce_closes(3);
		load_textdomain(O_TEXTDOMAIN, dirname(__DIR__, 2) . '/languages/okoskabet-woocommerce-plugin-da_DK.mo');

		try {
			$notice = $this->notice_for_number($this->addon_pickup, $number, array('Gulerødder' => true));
		} finally {
			unload_textdomain(O_TEXTDOMAIN);
		}

		$this->assertMatchesRegularExpression(
			'~Gulerødder til levering \d{1,2}/\d{1,2} skulle være bestilt senest \S+ \d{1,2}/\d{1,2} kl\. 09\.00\. Fjern dem fra kurven for at lægge resten til ordre ' . preg_quote($number, '~') . ', eller vælg en anden fragtmetode\.~u',
			$notice
		);
	}

	// --- Helpers ------------------------------------------------------------

	/** The shop's fresh-produce rule: ordered by 09.00, this many days before delivery. */
	private function fresh_produce_closes(int $days): void
	{
		update_option(Delivery_Exceptions::OPTION_KEY, array(
			'cutoff_enabled' => true,
			'cutoff_rules'   => array(
				array('label' => 'Frisk frugt og grønt', 'days' => $days, 'time' => '09:00', 'enabled' => true, 'categories' => array($this->fresh_produce()), 'tags' => array()),
			),
		));
		Delivery_Exceptions::purge_rules_cache();
	}

	/** The category the fresh-produce rule is for. */
	private function fresh_produce(): int
	{
		$term = term_exists('Frugt og grønt', 'product_cat');
		if (! $term) {
			$term = wp_insert_term('Frugt og grønt', 'product_cat');
		}

		return (int) $term['term_id'];
	}

	/** Økoskabet's `/configuration` for the merchant: the cutoff, and what else is given. */
	private function configure(array $more = array()): void
	{
		Merchants::purge_config_cache();
		set_transient(o_configuration_transient_key('default'), array_merge(array(
			'order_cutoff' => array('time' => '12:00:00', 'days_before_delivery' => 1, 'time_zone' => 'Europe/Copenhagen'),
		), $more), 60);
	}

	/** The checkout's notice, with one of the pickups chosen and a refused number. */
	private function notice_for(int $instance_id, string $case): string
	{
		$number = $case === 'too late'
			? (string) $this->a_booked_order('-1 day')->get_order_number()
			: '70000001';

		return $this->notice_for_number($instance_id, $number);
	}

	/** The checkout's notice, with one of the pickups chosen and this number written. */
	private function notice_for_number(int $instance_id, string $number, ?array $goods = null): string
	{
		$this->a_basket($goods);
		WC()->session->set('chosen_shipping_methods', array('local_pickup:' . $instance_id));
		$_POST['billing_order_id'] = $number;
		$_POST['billing_email']    = 'kunde@example.com';
		WC()->cart->calculate_totals();

		ob_start();
		oko_addon_say_if_it_is_too_late();

		return (string) ob_get_clean();
	}

	private function assert_the_shops_own(\WC_Order $order, \WC_Order $parent): void
	{
		$this->assertSame('', (string) $order->get_meta(OKO_ADDON_PARENT_ID_META, true), 'Not linked.');
		$this->assertSame('', (string) $order->get_meta('_billing_okoskabet_delivery_date', true), 'No delivery of ours.');

		$order->update_status('processing');

		$this->assertSame(array(), $this->writes, 'Nothing sent to Økoskabet: not booked, not added.');
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta('billing_okoskabet_done', true));
		$this->assertSame(array(), oko_addition_ids(wc_get_order($parent->get_id())));
	}

	/** @param array<string,mixed> $values */
	private function store_settings(array $values): void
	{
		$settings = (array) get_option(O_TEXTDOMAIN . '-settings', array());
		unset($settings['_ask_for_addition_order'], $settings['_addon_shipping_methods']);
		update_option(O_TEXTDOMAIN . '-settings', array_merge($settings, $values));
	}

	/** Post a checkout with one of the local pickups chosen, and return the order. */
	private function checkout_posting(int $instance_id, string $number, ?array $goods = null): \WC_Order
	{
		$reply = $this->checkout_reply($instance_id, $number, null, 'kunde@example.com', $goods);

		$this->assertSame(1, preg_match('/"order_id":(\d+)/', $reply, $match), 'The checkout made an order: ' . $reply);

		$order = wc_get_order((int) $match[1]);
		$lines = array_values($order->get_shipping_methods());
		$this->assertSame('local_pickup', $lines[0]->get_method_id(), 'The pickup the form chose.');
		$this->assertSame($instance_id, (int) $lines[0]->get_instance_id());

		return $order;
	}

	/** The checkout said no, and said why, in the customer's words. */
	private function assert_refused(string $reply, string $said): void
	{
		$this->assertStringContainsString('"result":"failure"', $reply);
		$this->assertStringContainsString(__($said, O_TEXTDOMAIN), $this->messages_in($reply));
	}

	/** The notices a refused checkout answered with, as the customer reads them. */
	private function messages_in(string $reply): string
	{
		return html_entity_decode(wp_strip_all_tags((string) (json_decode($reply, true)['messages'] ?? '')), ENT_QUOTES);
	}

	/** Post a checkout with one of the local pickups chosen, and return what it answered. */
	private function checkout_reply(int $instance_id, string $number, ?string $rate_id = null, string $email = 'kunde@example.com', ?array $goods = null): string
	{
		$this->a_basket($goods);
		$rate_id = $rate_id ?? 'local_pickup:' . $instance_id;
		WC()->session->set('chosen_shipping_methods', array($rate_id));

		$form = array(
			'billing_first_name' => 'Kunde',
			'billing_last_name'  => 'Eksempel',
			'billing_address_1'  => 'Eksempelvej 1',
			'billing_city'       => 'Aarhus',
			'billing_postcode'   => '8000',
			'billing_country'    => 'DK',
			'billing_phone'      => '12345678',
			'billing_email'      => $email,
			'billing_order_id'   => $number,
			'shipping_method'    => array($rate_id),
			'payment_method'     => 'bacs',
			'terms'              => '1',
			'terms-field'        => '1',
			'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
		);
		foreach ($form as $key => $value) {
			$_POST[$key]    = $value;
			$_REQUEST[$key] = $value;
		}

		ob_start();
		try {
			WC()->checkout()->process_checkout();
		} catch (\WPDieException $e) {
			// wp_send_json() at the end of a checkout.
		}
		$reply = (string) ob_get_clean();
		wc_clear_notices();

		return $reply;
	}

	/**
	 * A basket of the named goods, each true when it is fresh produce. A loaf
	 * of rye bread when none are named.
	 *
	 * @param array<string,bool>|null $goods
	 */
	private function a_basket(?array $goods = null): void
	{
		WC()->cart->empty_cart();
		foreach ($goods ?? array('Rugbrød' => false) as $name => $fresh) {
			$product = new \WC_Product_Simple();
			$product->set_name($name);
			$product->set_regular_price('45');
			if ($fresh) {
				$product->set_category_ids(array($this->fresh_produce()));
			}
			$product->save();
			WC()->cart->add_to_cart($product->get_id(), 1);
		}
	}

	/** An earlier order, booked with Økoskabet, delivered on the given day. */
	/** An order of the customer's that went on the shop's own freight: no reference, no date. */
	private function an_order_on_the_shops_own_freight(): \WC_Order
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Pærer');
		$product->set_regular_price('30');
		$product->save();

		$order = wc_create_order();
		$order->add_product($product, 1);
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id('flat_rate');
		$shipping->set_method_title('Butikkens egen fragt');
		$order->add_item($shipping);
		$order->set_billing_email('kunde@example.com');
		$order->save();

		return $order;
	}

	private function a_booked_order(string $day): \WC_Order
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Æbler');
		$product->set_regular_price('30');
		$product->save();

		$order = wc_create_order();
		$order->add_product($product, 1);
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id('hey_okoskabet_shipping_home');
		$shipping->set_method_title('Økoskabet');
		$order->add_item($shipping);
		$order->set_billing_email('kunde@example.com');
		$order->update_meta_data('_billing_okoskabet_delivery_date', gmdate('Y-m-d', strtotime($day)));
		$order->update_meta_data('billing_okoskabet_done', 'yes');
		oko_keep_booked_reference($order, (string) $order->get_order_number());
		$order->save();

		return $order;
	}
}
