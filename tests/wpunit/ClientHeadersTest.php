<?php

use okoskabet_woocommerce_plugin\Integrations\Feature_Pricing;
use okoskabet_woocommerce_plugin\Integrations\Merchants;
use okoskabet_woocommerce_plugin\Rest\OkoRest;

/**
 * Every call to Økoskabet says which plugin, WordPress and WooCommerce the
 * shop runs.
 *
 * Økoskabet could not see which plugin version a shop ran. The three headers
 * are a contract with the backend, which reads exactly these names, so each
 * place that calls Økoskabet is checked here by what actually goes out on the
 * wire. That a new place cannot slip past `oko_api_request()` is the
 * standalone test's job (test-client-headers.php), as is a WooCommerce that
 * cannot say its version: here WC_VERSION is always defined.
 */
class ClientHeadersTest extends \Codeception\TestCase\WPTestCase
{
	/** @var array<int,array{url:string,headers:array<string,string>}> */
	private $sent = array();

	public function setUp(): void
	{
		parent::setUp();
		do_action('plugins_loaded');
		$this->sent = array();

		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		Merchants::save_config(array(
			'default_merchant_id' => 'default',
			'merchants'           => array(
				'default' => array('id' => 'default', 'label' => 'D', 'api_key' => 'test-key', 'staging' => true),
			),
		));
		delete_option(Feature_Pricing::CACHE_OPTION);
		Feature_Pricing::purge();

		add_filter('pre_http_request', function ($preempt, $args, $url) {
			$this->sent[] = array('url' => $url, 'headers' => (array) ($args['headers'] ?? array()));

			return array('response' => array('code' => 200), 'body' => '{}');
		}, 1, 3);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_http_request');
		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		delete_option(Feature_Pricing::CACHE_OPTION);
		Feature_Pricing::purge();
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/** The common way in: the key still goes, and the three versions with it. */
	public function test_a_call_through_oko_api_request_says_what_the_shop_runs(): void
	{
		oko_api_request(o_get_merchant('default'), 'GET', '/api/v1/shipments/87893');

		$headers = $this->only_call('/api/v1/shipments/87893');
		$this->assertSame('test-key', $headers['Authorization']);
		$this->assertSame($this->expected(), array_intersect_key($headers, $this->expected()));
	}

	/** The connection test on the accounts screen, the first call a new shop makes. */
	public function test_the_connection_test_says_what_the_shop_runs(): void
	{
		add_filter('wp_redirect', array($this, 'stop_at_the_redirect'));
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$_POST['merchant_id'] = 'default';
		$_POST['_wpnonce']    = wp_create_nonce(Merchants::ACTION_TEST_CONNECTION);
		$_REQUEST             = $_POST;

		try {
			( new \ReflectionClass(Merchants::class) )->newInstanceWithoutConstructor()->handle_test_connection();
			$this->fail('The handler ends in a redirect.');
		} catch (\RuntimeException $redirected) {
			$this->assertSame('redirect', $redirected->getMessage());
		} finally {
			remove_filter('wp_redirect', array($this, 'stop_at_the_redirect'));
		}

		$this->assert_versions_sent($this->only_call('/api/v1/configuration'));
	}

	/** The pricing panel fetches the configuration on its own. */
	public function test_the_pricing_panel_says_what_the_shop_runs(): void
	{
		Feature_Pricing::get_pricing('default');

		$this->assert_versions_sent($this->only_call('/api/v1/configuration'));
	}

	/**
	 * The four lookups the checkout makes while the customer picks a delivery.
	 *
	 * @dataProvider checkout_lookups
	 */
	public function test_a_checkout_lookup_says_what_the_shop_runs(string $handler, string $path): void
	{
		$request = new \WP_REST_Request('GET', '/wp/v2/okoskabet/' . $handler);
		$request->set_param('zip', '8000');

		( new OkoRest() )->{'get_' . $handler}($request);

		$this->assert_versions_sent($this->only_call($path));
	}

	/** @return array<string,array{0:string,1:string}> */
	public function checkout_lookups(): array
	{
		return array(
			'sheds'                     => array('sheds', '/api/v1/sheds/'),
			'home delivery'             => array('home_delivery', '/api/v1/home_delivery'),
			'store pickup'              => array('store_pickup', '/api/v1/store_pickup'),
			'delivery location options' => array('delivery_location_options', '/api/v1/delivery_location_options/'),
		);
	}

	/**
	 * WooCommerce's own object first, its constant when the object has no
	 * answer — the two are the same number in any WooCommerce there is.
	 */
	public function test_the_woocommerce_constant_stands_in_for_the_object(): void
	{
		$version          = WC()->version;
		WC()->version     = '';

		try {
			$headers = oko_client_headers();
		} finally {
			WC()->version = $version;
		}

		$this->assertSame(WC_VERSION, $headers['X-Okoskabet-WooCommerce-Version'] ?? null);
	}

	/** A version WordPress will not tell is left out, not sent empty. */
	public function test_a_version_that_cannot_be_told_is_left_out(): void
	{
		global $wp_version;
		$version    = $wp_version;
		$wp_version = '';

		try {
			$headers = oko_client_headers();
		} finally {
			$wp_version = $version;
		}

		$this->assertArrayNotHasKey('X-Okoskabet-WordPress-Version', $headers);
		$this->assertSame(O_VERSION, $headers['X-Okoskabet-Plugin-Version'] ?? null);
	}

	/** `redirect_back()` exits; a test cannot. */
	public function stop_at_the_redirect(): void
	{
		throw new \RuntimeException('redirect');
	}

	/** @return array<string,string> The three headers, as this shop should send them. */
	private function expected(): array
	{
		return array(
			'X-Okoskabet-Plugin-Version'      => O_VERSION,
			'X-Okoskabet-WordPress-Version'   => get_bloginfo('version'),
			'X-Okoskabet-WooCommerce-Version' => WC()->version,
		);
	}

	/** @param array<string,string> $headers */
	private function assert_versions_sent(array $headers): void
	{
		$this->assertSame($this->expected(), array_intersect_key($headers, $this->expected()));
		$this->assertSame('test-key', $headers['Authorization'] ?? null, 'The key goes along as before.');
	}

	/**
	 * The headers of the one call made to this path on Økoskabet.
	 *
	 * @return array<string,string>
	 */
	private function only_call(string $path): array
	{
		$calls = array_values(array_filter($this->sent, static function (array $call) use ($path): bool {
			return strpos((string) parse_url($call['url'], PHP_URL_PATH), $path) === 0
				&& strpos($call['url'], 'https://staging.okoskabet.dk') === 0;
		}));
		$this->assertCount(1, $calls, 'One call to ' . $path . ', got: ' . implode(', ', array_column($this->sent, 'url')));

		return $calls[0]['headers'];
	}
}
