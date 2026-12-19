<?php

use okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions;
use okoskabet_woocommerce_plugin\Integrations\Merchants;

/**
 * How the plugin is set up, told to Økoskabet (Marc, 19 December 2026).
 *
 * Once a day and a couple of minutes after a change, to every account, and
 * never a key or a secret. Nothing here leaves the building: Økoskabet is
 * `pre_http_request`.
 */
class SettingsSnapshotTest extends \Codeception\TestCase\WPTestCase
{
	use ConfiguresMerchant;

	/** @var array<int,array{method:string,url:string,body:string}> */
	private array $requests = array();

	/** What Økoskabet answers. */
	private int $answer = 200;

	public function setUp(): void
	{
		parent::setUp();
		$this->a_merchant_with_an_account();
		$this->unschedule();
		add_filter('pre_http_request', array($this, 'okoskabet'), 1, 3);
	}

	public function tearDown(): void
	{
		$this->unschedule();
		remove_all_filters('wp_doing_cron');
		$this->forget_the_merchant();
		delete_option(O_TEXTDOMAIN . '-settings');
		delete_option(Delivery_Exceptions::OPTION_KEY);
		parent::tearDown();
	}

	/** Økoskabet, as far as these tests talk to it. */
	public function okoskabet($preempt, $args, $url)
	{
		$this->requests[] = array(
			'method' => (string) ($args['method'] ?? 'GET'),
			'url'    => (string) $url,
			'body'   => (string) ($args['body'] ?? ''),
		);

		return array('response' => array('code' => $this->answer), 'body' => '{"stored":true}', 'headers' => array(), 'cookies' => array());
	}

	/** The snapshot goes to the settings endpoint, with the plugin's settings and rules in it. */
	public function test_the_snapshot_is_posted_with_the_settings_and_the_rules(): void
	{
		update_option(O_TEXTDOMAIN . '-settings', array('_ask_for_addition_order' => 'on', '_maximum_days_in_future' => '14'));
		update_option(Delivery_Exceptions::OPTION_KEY, array('cutoff_enabled' => true, 'cutoff_rules' => array(array('label' => 'Frisk frugt og grønt', 'days' => 1, 'time' => '09:00'))));
		$this->requests = array();

		oko_send_settings_snapshot();

		$calls = $this->snapshot_calls();
		$this->assertCount(1, $calls);
		$this->assertSame('POST', $calls[0]['method']);

		$sent = json_decode($calls[0]['body'], true)['settings'];
		$this->assertSame(OKO_SETTINGS_SNAPSHOT_SCHEMA, $sent['schema']);
		$this->assertSame('on', $sent['settings']['_ask_for_addition_order']);
		$this->assertSame('14', $sent['settings']['_maximum_days_in_future']);
		$this->assertSame('Frisk frugt og grønt', $sent['delivery_exceptions']['cutoff_rules'][0]['label']);
		$this->assertSame(O_VERSION, $sent['site']['plugin']);
		$this->assertArrayHasKey('active_plugins', $sent['site']);
		$this->assertIsArray($sent['shipping']);
		$this->assertArrayHasKey('product_cat', $sent['terms']);
	}

	/** Category names as the shop wrote them, not as WordPress stores them. */
	public function test_term_names_are_read_as_written(): void
	{
		$term = wp_insert_term('Frugt & grønt', 'product_cat');

		$this->assertSame('Frugt & grønt', oko_settings_snapshot_terms('product_cat')[(string) $term['term_id']]);
	}

	/** Never a key or a secret, wherever it sits: the plugin's settings and every account. */
	public function test_no_key_or_secret_is_ever_sent(): void
	{
		update_option(O_TEXTDOMAIN . '-settings', array('_api_key' => 'gammel-nøgle', '_webhook_secret' => 'gammel-hemmelighed', '_display_option' => 'dropdown'));
		$config = get_option(Merchants::OPTION_KEY);
		$config['merchants']['default']['webhook_secret'] = 'hemmelighed';
		Merchants::save_config($config);
		$this->requests = array();

		oko_send_settings_snapshot();

		$body = $this->snapshot_calls()[0]['body'];
		foreach (array('test-key', 'gammel-nøgle', 'gammel-hemmelighed', 'hemmelighed') as $secret) {
			$this->assertStringNotContainsString($secret, $body);
		}

		$sent = json_decode($body, true)['settings'];
		$this->assertSame('dropdown', $sent['settings']['_display_option'], 'The rest of the settings are there.');
		$this->assertArrayNotHasKey('api_key', $sent['merchants']['merchants']['default']);
		$this->assertSame('default', $sent['merchants']['merchants']['default']['id'], 'The account itself is there, without its key.');
	}

	/** Stripped by name at any depth, so a field added later cannot slip through. */
	public function test_secrets_are_stripped_by_name_at_any_depth(): void
	{
		$this->assertSame(
			array('a' => array('b' => array('title' => 'x')), 'list' => array(array('ok' => 1))),
			oko_settings_snapshot_without_secrets(array(
				'a'    => array('b' => array('title' => 'x', 'access_token' => 't', 'Password' => 'p')),
				'list' => array(array('ok' => 1, 'client_secret' => 's')),
				'api_key' => 'k',
			))
		);
	}

	/** A secret by any of its usual names, and a row that names one, as another plugin might keep them. */
	public function test_secrets_under_other_names_and_named_rows_are_stripped(): void
	{
		$kept = oko_settings_snapshot_without_secrets(array(
			'api_pass'    => 'v1',
			'pwd'         => 'v2',
			'auth'        => 'v3',
			'credentials' => array('pass' => 'v4'),
			'license'     => 'v5',
			'bearer'      => 'v6',
			'signature'   => 'v7',
			'salt'        => 'v8',
			'hash'        => 'v9',
			'cookie'      => 'v10',
			'session_id'  => 'v11',
			'fields'      => array(
				array('id' => 'api_key', 'value' => 'v12'),
				array('key' => 'Password', 'value' => 'v13'),
				array('name' => 'client_secret', 'value' => 'v14'),
				array('id' => 'title', 'value' => 'Pakkeshop'),
			),
			'title'       => 'GLS',
		));

		$this->assertSame(array('fields' => array(3 => array('id' => 'title', 'value' => 'Pakkeshop')), 'title' => 'GLS'), $kept);
	}

	/** Another plugin's shipping method: its title and prices, nothing else. WooCommerce's and ours whole. */
	public function test_another_plugins_method_is_sent_only_as_far_as_its_prices(): void
	{
		$settings = array('title' => 'GLS Pakkeshop', 'cost' => '49', 'class_cost_12' => '10', 'customer_no' => '123456', 'gls_user' => 'butik');

		$this->assertSame(
			array('title' => 'GLS Pakkeshop', 'cost' => '49', 'class_cost_12' => '10'),
			oko_settings_snapshot_method_settings('shipmondo-gls', $settings)
		);
		$this->assertSame($settings, oko_settings_snapshot_method_settings('flat_rate', $settings));
		$this->assertSame($settings, oko_settings_snapshot_method_settings('hey_okoskabet_shipping_home', $settings));
	}

	/** Too large for Økoskabet: the names go first, then the methods' settings, and the snapshot says so. */
	public function test_a_snapshot_too_large_leaves_the_longest_parts_out(): void
	{
		$small = array('schema' => 1, 'terms' => array('product_cat' => array('1' => 'Frugt')), 'shipping' => array(array('title' => 'Hjem', 'settings' => array('cost' => '49'))));
		$this->assertSame($small, oko_settings_snapshot_that_fits($small), 'Small enough: sent as it is.');

		$many_names = $small;
		$many_names['terms']['product_cat'] = array_fill(1, 20000, str_repeat('x', 20));
		$fitted = oko_settings_snapshot_that_fits($many_names);
		$this->assertSame(array(), $fitted['terms']);
		$this->assertSame(array('terms'), $fitted['left_out']);
		$this->assertSame('49', $fitted['shipping'][0]['settings']['cost'], 'The methods stay while the names were enough.');

		$many_methods = $many_names;
		$many_methods['shipping'] = array_fill(0, 2000, array('title' => 'Hjem', 'settings' => array('note' => str_repeat('y', 200))));
		$fitted = oko_settings_snapshot_that_fits($many_methods);
		$this->assertSame(array('terms', 'shipping.settings'), $fitted['left_out']);
		$this->assertSame(array('title' => 'Hjem'), $fitted['shipping'][0]);
		$this->assertLessThanOrEqual(OKO_SETTINGS_SNAPSHOT_MAX_BYTES, strlen((string) wp_json_encode(array('settings' => $fitted))));
	}

	/** Deactivated, the plugin stops sending: neither run is left to fail every day. */
	public function test_deactivation_unschedules_both_runs(): void
	{
		as_schedule_recurring_action(time() + 300, DAY_IN_SECONDS, OKO_SETTINGS_SNAPSHOT_HOOK, array(), OKO_WEB_SALE_GROUP);
		as_schedule_single_action(time() + 120, OKO_SETTINGS_SNAPSHOT_SOON_HOOK, array(), OKO_WEB_SALE_GROUP);

		$deactivate = new \ReflectionMethod(\okoskabet_woocommerce_plugin\Backend\ActDeact::class, 'single_deactivate');
		$deactivate->setAccessible(true);
		$deactivate->invoke(null);

		$this->assertFalse(as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_HOOK));
		$this->assertFalse(as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_SOON_HOOK));
	}

	/** Another plugin's method id may have a hyphen or a capital letter. */
	public function test_any_shipping_methods_settings_are_watched(): void
	{
		$this->assertTrue(oko_settings_snapshot_watches('woocommerce_shipmondo-gls_3_settings'));
		$this->assertTrue(oko_settings_snapshot_watches('woocommerce_GLS_Pakkeshop_12_settings'));
		$this->assertFalse(oko_settings_snapshot_watches('woocommerce_cod_settings'));
	}

	/** A change to a watched setting sends one snapshot a couple of minutes later, however many changes. */
	public function test_a_change_schedules_one_snapshot_soon(): void
	{
		update_option(O_TEXTDOMAIN . '-settings', array('_display_option' => 'map'));
		update_option(Delivery_Exceptions::OPTION_KEY, array('cutoff_enabled' => false));
		update_option('woocommerce_local_pickup_7_settings', array('title' => 'Tillæg'));

		$this->assertSame(1, count(as_get_scheduled_actions(array('hook' => OKO_SETTINGS_SNAPSHOT_SOON_HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING), 'ids')));
	}

	/** Other options are none of the snapshot's business. */
	public function test_an_unrelated_option_schedules_nothing(): void
	{
		update_option('blogdescription', 'Økologisk');
		update_option('woocommerce_currency', 'DKK');

		$this->assertFalse(as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_SOON_HOOK));
	}

	/** The daily run is kept while there is an account, and dropped without one. */
	public function test_the_daily_run_follows_the_accounts(): void
	{
		add_filter('wp_doing_cron', '__return_true');

		oko_schedule_settings_snapshot();
		$this->assertNotFalse(as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_HOOK, array(), OKO_WEB_SALE_GROUP));

		delete_option(Merchants::OPTION_KEY);
		Merchants::purge_config_cache();
		oko_schedule_settings_snapshot();
		$this->assertFalse(as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_HOOK));
	}

	/** Two accounts are one shop: the same snapshot to each. */
	public function test_each_account_gets_the_snapshot(): void
	{
		Merchants::save_config(array(
			'default_merchant_id' => 'a',
			'merchants'           => array(
				'a' => array('id' => 'a', 'label' => 'A', 'api_key' => 'key-a', 'staging' => true),
				'b' => array('id' => 'b', 'label' => 'B', 'api_key' => 'key-b', 'staging' => true),
			),
		));
		$this->requests = array();

		oko_send_settings_snapshot();

		$calls = $this->snapshot_calls();
		$this->assertCount(2, $calls);
		$this->assertSame($calls[0]['body'], $calls[1]['body']);
	}

	/** @return array<int,array{method:string,url:string,body:string}> */
	private function snapshot_calls(): array
	{
		return array_values(array_filter($this->requests, static function (array $request): bool {
			return strpos($request['url'], '/api/v1/plugin_settings') !== false;
		}));
	}

	private function unschedule(): void
	{
		foreach (array(OKO_SETTINGS_SNAPSHOT_HOOK, OKO_SETTINGS_SNAPSHOT_SOON_HOOK) as $hook) {
			as_unschedule_all_actions($hook);
		}
	}
}
