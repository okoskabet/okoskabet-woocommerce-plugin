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
