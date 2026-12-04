<?php

/**
 * A subscription renewal is booked with the weekday and shed of its first
 * order, on a day Økoskabet offers for that shed or address.
 *
 * Through the real send path: the status change, the same delivery-day
 * endpoints the checkout asks, and the shipment that goes out. WooCommerce
 * Subscriptions is not installed on the test site, so which order a renewal
 * belongs to is answered through `okoskabet_subscription_first_order`, the way
 * oko_subscription_first_order() would answer it with the plugin in place.
 * The decision's own corners are in
 * tests/standalone/test-subscription-renewal-date.php.
 */
class SubscriptionRenewalDateTest extends \Codeception\TestCase\WPTestCase
{
	use ConfiguresMerchant;

	/** @var array<int,array<string,mixed>> Every shipment POSTed to Økoskabet. */
	private $sent = array();

	/** @var string[] Every delivery-day URL asked. */
	private $asked = array();

	/** @var string[] The days Økoskabet offers in this test. */
	private $offered = array();

	/** @var callable|null */
	private $first_order_filter;

	public function setUp(): void
	{
		parent::setUp();
		$this->a_merchant_with_an_account();
		$this->sent    = array();
		$this->asked   = array();
		$this->offered = $this->next_days(14);

		add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
	}

	public function tearDown(): void
	{
		if ($this->first_order_filter !== null) {
			remove_filter('okoskabet_subscription_first_order', $this->first_order_filter);
			$this->first_order_filter = null;
		}
		$this->forget_the_merchant();
		parent::tearDown();
	}

	public function test_a_shed_renewal_goes_on_the_first_orders_weekday_to_its_shed(): void
	{
		$first   = $this->order('hey_okoskabet_shipping_shed', $this->a_past_thursday(), '7');
		$renewal = $this->renewal_of($first, 'hey_okoskabet_shipping_shed');

		$this->send($renewal);

		$this->assertCount(1, $this->sent);
		$this->assertSame($this->first_offered_thursday(), $this->sent[0]['delivery_date'] ?? null);
		$this->assertSame('7', (string) ($this->sent[0]['reservation']['shed_id'] ?? ''));
		$this->assertStringContainsString('/api/v1/sheds/', $this->asked[0] ?? '');
		$this->assertSame($this->first_offered_thursday(), wc_get_order($renewal->get_id())->get_meta('_billing_okoskabet_delivery_date', true));
	}

	public function test_a_home_delivery_renewal_goes_on_the_first_orders_weekday_to_its_address(): void
	{
		$first   = $this->order('hey_okoskabet_shipping_home', $this->a_past_thursday(), '');
		$renewal = $this->renewal_of($first, 'hey_okoskabet_shipping_home');

		$this->send($renewal);

		$this->assertCount(1, $this->sent);
		$this->assertSame($this->first_offered_thursday(), $this->sent[0]['delivery_date'] ?? null);
		$this->assertSame('8620', $this->sent[0]['home_delivery']['postal_code'] ?? null);
		$this->assertStringContainsString('/api/v1/home_delivery', $this->asked[0] ?? '');
	}

	/** A subscription moved to home delivery goes home, though the first order went to a shed. */
	public function test_a_renewal_moved_to_home_delivery_is_not_sent_to_the_first_orders_shed(): void
	{
		$first   = $this->order('hey_okoskabet_shipping_shed', $this->a_past_thursday(), '7');
		$renewal = $this->renewal_of($first, 'hey_okoskabet_shipping_home');

		$this->send($renewal);

		$this->assertCount(1, $this->sent);
		$this->assertArrayNotHasKey('reservation', $this->sent[0]);
		$this->assertSame('8620', $this->sent[0]['home_delivery']['postal_code'] ?? null);
		$this->assertSame($this->first_offered_thursday(), $this->sent[0]['delivery_date'] ?? null);
	}

	/** Never dropped: sent without a date, and the order says why. */
	public function test_a_shed_closed_on_that_weekday_sends_it_without_a_date_and_says_so(): void
	{
		$this->offered = array_values(array_filter($this->offered, static function (string $day): bool {
			return (int) (new \DateTimeImmutable($day))->format('w') !== 4;
		}));
		$first   = $this->order('hey_okoskabet_shipping_shed', $this->a_past_thursday(), '7');
		$renewal = $this->renewal_of($first, 'hey_okoskabet_shipping_shed');

		$this->send($renewal);

		$this->assertCount(1, $this->sent, 'still sent');
		$this->assertArrayNotHasKey('delivery_date', $this->sent[0], 'with no date, not the copied one');
		$this->assertStringContainsString('without a delivery date', $this->notes_on($renewal));
	}

	/** An order that is not a renewal is sent as it always was, and nothing is asked. */
	public function test_an_order_that_is_not_a_renewal_is_left_as_it_was(): void
	{
		$order = $this->order('hey_okoskabet_shipping_shed', '', '7');

		$this->send($order);

		$this->assertCount(1, $this->sent);
		$this->assertArrayNotHasKey('delivery_date', $this->sent[0]);
		$this->assertSame(array(), $this->asked);
	}

	/**
	 * Økoskabet, as far as these tests go: the delivery days for shed 7 and for
	 * a postcode, and a shipment accepted.
	 *
	 * @param mixed  $preempt
	 * @param array  $args
	 * @param string $url
	 * @return mixed
	 */
	public function okoskabet($preempt, $args, $url)
	{
		$url = (string) $url;

		if (strpos($url, '/api/v1/sheds/') !== false) {
			$this->asked[] = $url;
			return $this->answer(200, array('sheds' => array(
				array('id' => 3, 'delivery_dates' => $this->next_days(14)),
				array('id' => 7, 'delivery_dates' => $this->offered),
			)));
		}
		if (strpos($url, '/api/v1/home_delivery') !== false) {
			$this->asked[] = $url;
			return $this->answer(200, array('delivery_dates' => $this->offered));
		}
		if (strpos($url, '/api/v1/shipments') !== false && ($args['method'] ?? 'GET') === 'POST') {
			$this->sent[] = (array) json_decode((string) ($args['body'] ?? ''), true);
			return $this->answer(201, array());
		}

		return $preempt;
	}

	/** @param array<string,mixed> $body */
	private function answer(int $code, array $body): array
	{
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode($body),
			'response' => array('code' => $code, 'message' => ''),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** What `woocommerce_order_status_changed` calls when the order is paid. */
	private function send(\WC_Order $order): void
	{
		hey_after_order_placed($order->get_id(), 'pending', 'processing', wc_get_order($order->get_id()));
	}

	/**
	 * A renewal as WooCommerce Subscriptions makes one: the first order's
	 * date and shed copied onto it, and the plugin told whose renewal it is.
	 */
	private function renewal_of(\WC_Order $first, string $method_id): \WC_Order
	{
		$renewal = $this->order(
			$method_id,
			(string) $first->get_meta('_billing_okoskabet_delivery_date', true),
			(string) $first->get_meta('_billing_okoskabet_shed_id', true)
		);

		$renewal_id = $renewal->get_id();
		$first_id   = $first->get_id();
		$this->first_order_filter = static function ($answer, \WC_Order $order) use ($renewal_id, $first_id) {
			return $order->get_id() === $renewal_id ? wc_get_order($first_id) : $answer;
		};
		add_filter('okoskabet_subscription_first_order', $this->first_order_filter, 10, 2);

		return $renewal;
	}

	private function order(string $method_id, string $date, string $shed_id): \WC_Order
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Grøntsagskasse');
		$product->set_regular_price('249');
		$product->save();

		$order = wc_create_order();
		$order->add_product($product, 1);

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id($method_id);
		$shipping->set_method_title('Levering');
		$shipping->set_total('49');
		$order->add_item($shipping);

		$order->set_billing_first_name('Birgitte');
		$order->set_billing_last_name('Bennedsen');
		$order->set_billing_email('birgitte@example.org');
		$order->set_shipping_address_1('Ådalen 4');
		$order->set_shipping_postcode('8620');
		$order->set_shipping_city('Kjellerup');
		if ($date !== '') {
			$order->update_meta_data('_billing_okoskabet_delivery_date', $date);
		}
		if ($shed_id !== '') {
			$order->update_meta_data('_billing_okoskabet_shed_id', $shed_id);
		}
		$order->calculate_totals(false);
		$order->save();

		return wc_get_order($order->get_id());
	}

	/** A Thursday some weeks gone: the first order's date, by renewal time. */
	private function a_past_thursday(): string
	{
		return (new \DateTimeImmutable('today', wp_timezone()))->modify('-8 weeks')->modify('thursday this week')->format('Y-m-d');
	}

	/** The first Thursday among the days offered. */
	private function first_offered_thursday(): string
	{
		foreach ($this->offered as $day) {
			if ((int) (new \DateTimeImmutable($day))->format('w') === 4) {
				return $day;
			}
		}

		$this->fail('the test offers no Thursday');
	}

	/** @return string[] Tomorrow and the days after it. */
	private function next_days(int $count): array
	{
		$days  = array();
		$today = new \DateTimeImmutable('today', wp_timezone());
		for ($i = 1; $i <= $count; $i++) {
			$days[] = $today->modify("+{$i} days")->format('Y-m-d');
		}

		return $days;
	}

	private function notes_on(\WC_Order $order): string
	{
		return implode("\n", array_map(static function ($note): string {
			return (string) $note->content;
		}, wc_get_order_notes(array('order_id' => $order->get_id()))));
	}
}
