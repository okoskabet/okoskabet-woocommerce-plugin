<?php

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

require_once __DIR__ . '/BooksWithOkoskabet.php';

/**
 * Cancelling an order asks Økoskabet to delete its shipment only where there
 * can be one.
 *
 * An order on the shop's own shipping that was never sent to us has nothing
 * at Økoskabet. Asking anyway answered 404 and wrote "Error trying to delete
 * order" in the log for every such order the shop cancelled — seen 4/12-2026
 * in the plugin test against staging. An order of ours, or one that was sent
 * all the same, is still asked about.
 */
class CancellingAnOrderNeverSentTest extends \Codeception\TestCase\WPTestCase
{
	use BooksWithOkoskabet;

	/** @var array<int,string> Every DELETE to Økoskabet, by path. */
	private array $deletes = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->deletes = array();
		add_filter('o_get_settings', array($this, 'with_a_key'));
		add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
	}

	public function tearDown(): void
	{
		remove_filter('o_get_settings', array($this, 'with_a_key'));
		remove_filter('pre_http_request', array($this, 'okoskabet'), 1);
		parent::tearDown();
	}

	/** @param mixed $settings */
	public function with_a_key($settings): array
	{
		$settings = (array) $settings;
		if (empty($settings['_api_key'])) {
			$settings['_api_key'] = 'test-key';
		}

		return $settings;
	}

	/** Økoskabet, as far as cancelling goes. */
	public function okoskabet($preempt, $args, $url)
	{
		if (($args['method'] ?? 'GET') === 'DELETE') {
			$this->deletes[] = (string) wp_parse_url((string) $url, PHP_URL_PATH);
		}

		return array('headers' => array(), 'body' => '{}', 'response' => array('code' => 204, 'message' => ''), 'cookies' => array(), 'filename' => null);
	}

	public function test_an_order_on_the_shops_own_shipping_never_sent_asks_nothing(): void
	{
		$order = $this->an_order_on('flat_rate');

		$this->cancel($order);

		$this->assertSame(array(), $this->deletes);
	}

	public function test_an_order_of_ours_is_deleted_at_okoskabet(): void
	{
		$order = $this->book_with_okoskabet($this->an_order_on(null));
		$this->deletes = array();

		$this->cancel($order);

		$this->assertSame(array('/api/v1/shipments/' . oko_shipment_reference($order)), $this->deletes);
	}

	/** Sent all the same — an older plugin, a method since changed: asked about, as before. */
	public function test_an_order_on_own_shipping_that_was_sent_is_still_deleted(): void
	{
		$order = $this->an_order_on('flat_rate');
		$order->update_meta_data('billing_okoskabet_done', 'yes');
		$order->save();

		$this->cancel($order);

		$this->assertCount(1, $this->deletes);
	}

	/**
	 * Versions before March 2026 wrote the mark with `update_post_meta()`,
	 * which on WooCommerce's own order tables puts it beside the order, not
	 * on it. Such an order was sent, and is asked about too. On the posts
	 * table both are the same place, so this runs on the order tables.
	 */
	public function test_an_order_on_own_shipping_marked_by_a_very_old_version_is_still_deleted(): void
	{
		update_option(CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes');
		$order = $this->an_order_on('flat_rate');
		update_post_meta($order->get_id(), 'billing_okoskabet_done', true);

		$this->cancel($order);

		$this->assertCount(1, $this->deletes);
	}

	private function cancel(\WC_Order $order): void
	{
		$order = wc_get_order($order->get_id());
		hey_after_order_placed($order->get_id(), $order->get_status(), 'cancelled', $order);
	}

	/** An order with a shipping line of the given method, or none yet. */
	private function an_order_on(?string $method_id): \WC_Order
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Rugbrød');
		$product->set_regular_price('45');
		$product->save();

		$order = wc_create_order();
		$order->add_product($product, 1);
		if ($method_id !== null) {
			$shipping = new \WC_Order_Item_Shipping();
			$shipping->set_method_id($method_id);
			$shipping->set_method_title('Butikkens egen fragt');
			$order->add_item($shipping);
		}
		$order->set_billing_email('kunde@example.com');
		$order->set_status('processing');
		$order->save();

		return $order;
	}
}
