<?php

/**
 * How the plugin is set up in this shop, told to Økoskabet.
 *
 * When a shop wrote that something in the checkout was wrong, the first
 * question back was always how the plugin was set up there, and the answer
 * took screenshots of six pages. Marc, 19 December 2026: let us see the
 * settings ourselves. Økoskabet shows them on the shop's page in admin and to
 * its own MCP (`plugin_settings`), and keeps a snapshot only when it differs
 * from the one before, so the history says what the shop changed and when.
 *
 * Only settings: the plugin's own options, its shipping methods, the
 * category and tag names its rules point at, and the versions it runs. Never
 * an API key or a secret (stripped at any depth, see
 * oko_settings_snapshot_without_secrets()), and nothing about customers or
 * orders. Another plugin's shipping method is sent only as far as a price
 * goes (OKO_SETTINGS_SNAPSHOT_FOREIGN_FIELDS): what else it keeps is its own
 * business, and a carrier's password may sit under any name.
 *
 * Sent once a day, and a couple of minutes after one of these settings
 * changes — a couple of minutes, so a shop saving five pages in a row sends
 * one snapshot, not five.
 *
 * @package okoskabet_woocommerce_plugin
 */

/** The daily run. */
const OKO_SETTINGS_SNAPSHOT_HOOK = 'okoskabet_send_settings_snapshot';

/** The run a change schedules. */
const OKO_SETTINGS_SNAPSHOT_SOON_HOOK = 'okoskabet_send_settings_snapshot_soon';

/** Seconds from a change to the snapshot it sends. */
const OKO_SETTINGS_SNAPSHOT_DELAY = 120;

/** The snapshot's shape, for Økoskabet to tell an older one by. */
const OKO_SETTINGS_SNAPSHOT_SCHEMA = 1;

/** Most category or tag names sent; a rule points at a handful. */
const OKO_SETTINGS_SNAPSHOT_MAX_TERMS = 1000;

/**
 * A key with one of these in its name is never sent, at any depth, nor a row
 * whose id, key or name has one ({"id": "api_key", "value": …}).
 */
const OKO_SETTINGS_SNAPSHOT_SECRET_KEY = '/key|secret|token|pass|pwd|auth|cred|licen|sign|bearer|salt|hash|cookie|session/i';

/** The shipping methods whose settings are sent whole: WooCommerce's and ours. */
const OKO_SETTINGS_SNAPSHOT_KNOWN_METHODS = array(
	'flat_rate',
	'free_shipping',
	'local_pickup',
	'pickup_location',
	'hey_okoskabet_shipping_shed',
	'hey_okoskabet_shipping_home',
	'hey_okoskabet_shipping_store_pickup',
);

/** What is sent of another plugin's shipping method: its title, its prices. */
const OKO_SETTINGS_SNAPSHOT_FOREIGN_FIELDS = '/^(title|enabled|cost|min_amount|requires|ignore_discounts|tax_status|type|no_class_cost|class_cost_\d+)$/';

/**
 * The most a snapshot may be, envelope included. Økoskabet refuses one over
 * 256 KB; a snapshot that never fits would be refused every day, so the
 * longest parts are left out first (oko_settings_snapshot_that_fits()).
 */
const OKO_SETTINGS_SNAPSHOT_MAX_BYTES = 250000;

add_action('action_scheduler_init', 'oko_schedule_settings_snapshot');
add_action(OKO_SETTINGS_SNAPSHOT_HOOK, 'oko_send_settings_snapshot');
add_action(OKO_SETTINGS_SNAPSHOT_SOON_HOOK, 'oko_send_settings_snapshot');
add_action('updated_option', 'oko_settings_snapshot_note_change');
add_action('added_option', 'oko_settings_snapshot_note_change');

/**
 * Keep the daily run scheduled while there is an account to send to.
 *
 * Asked where the catalogue's run is asked (oko_schedule_catalogue), for the
 * same reasons.
 */
function oko_schedule_settings_snapshot(): void
{
	if (! is_admin() && ! wp_doing_cron()) {
		return;
	}

	if (! function_exists('as_has_scheduled_action') || ! function_exists('as_schedule_recurring_action')) {
		return;
	}

	if (oko_web_sale_merchants() === array()) {
		if (as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_HOOK)) {
			as_unschedule_all_actions(OKO_SETTINGS_SNAPSHOT_HOOK);
		}
		return;
	}

	if (! as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_HOOK, array(), OKO_WEB_SALE_GROUP)) {
		// A few minutes from now, so a shop that has just installed or
		// updated the plugin is seen today rather than tomorrow.
		as_schedule_recurring_action(time() + 300, DAY_IN_SECONDS, OKO_SETTINGS_SNAPSHOT_HOOK, array(), OKO_WEB_SALE_GROUP, true);
	}
}

/** Stop sending: the plugin is deactivated. Scheduled again on the next load once active. */
function oko_unschedule_settings_snapshot(): void
{
	if (! function_exists('as_unschedule_all_actions')) {
		return;
	}

	foreach (array(OKO_SETTINGS_SNAPSHOT_HOOK, OKO_SETTINGS_SNAPSHOT_SOON_HOOK) as $hook) {
		as_unschedule_all_actions($hook);
	}
}

/**
 * Whether an option is one the snapshot reads.
 *
 * The plugin's own rows, and WooCommerce's settings for a shipping method:
 * the shop's own add-on method is one of those, and so is every price.
 */
function oko_settings_snapshot_watches(string $option): bool
{
	$own = array(
		O_TEXTDOMAIN . '-settings',
		\okoskabet_woocommerce_plugin\Integrations\Merchants::OPTION_KEY,
		\okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::OPTION_KEY,
		\okoskabet_woocommerce_plugin\Integrations\Packaging_Fee::OPTION_KEY,
	);
	if (in_array($option, $own, true)) {
		return true;
	}

	// Any method id: another plugin's may have a hyphen or a capital letter.
	return (bool) preg_match('/^woocommerce_.+_\d+_settings$/', $option);
}

/**
 * A watched setting changed: send a snapshot in a couple of minutes, unless
 * one is already on its way.
 *
 * @param string $option The option's name.
 */
function oko_settings_snapshot_note_change($option): void
{
	if (! is_string($option) || ! oko_settings_snapshot_watches($option)) {
		return;
	}

	if (! function_exists('as_has_scheduled_action') || ! function_exists('as_schedule_single_action')) {
		return;
	}

	if (as_has_scheduled_action(OKO_SETTINGS_SNAPSHOT_SOON_HOOK)) {
		return;
	}

	as_schedule_single_action(time() + OKO_SETTINGS_SNAPSHOT_DELAY, OKO_SETTINGS_SNAPSHOT_SOON_HOOK, array(), OKO_WEB_SALE_GROUP);
}

/**
 * Send the snapshot to every account this shop has at Økoskabet.
 *
 * One snapshot, built once, to each account: two accounts are one shop, set
 * up once. A failure is logged and left for the next run; Økoskabet keeps the
 * last one it had meanwhile.
 */
function oko_send_settings_snapshot(): void
{
	$merchants = oko_web_sale_merchants();
	if ($merchants === array()) {
		return;
	}

	$body = (string) wp_json_encode(array('settings' => oko_settings_snapshot_that_fits(oko_settings_snapshot())));

	foreach ($merchants as $merchant) {
		$response = oko_api_request($merchant, 'POST', '/api/v1/plugin_settings', $body, 30);
		$code     = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

		// 404 is an Økoskabet without the endpoint yet: nothing to say, and
		// said once a day it would only bury the rest of the log.
		if ($code === 200 || $code === 404) {
			continue;
		}

		error_log(sprintf(
			'okoskabet_woocommerce_plugin: Could not send the plugin settings for merchant=%s: %s',
			(string) ($merchant['id'] ?? '?'),
			is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . $code
		));
	}
}

/**
 * How the plugin is set up here, as Økoskabet keeps it.
 *
 * @return array<string,mixed>
 */
function oko_settings_snapshot(): array
{
	return array(
		'schema' => OKO_SETTINGS_SNAPSHOT_SCHEMA,
		// Built here from versions and names, so nothing in it is a secret;
		// and an active plugin called "Two Factor Authentication" stays listed.
		'site'   => oko_settings_snapshot_site(),
	) + oko_settings_snapshot_without_secrets(array(
		'settings'            => (array) get_option(O_TEXTDOMAIN . '-settings', array()),
		'merchants'           => (array) get_option(\okoskabet_woocommerce_plugin\Integrations\Merchants::OPTION_KEY, array()),
		'delivery_exceptions' => (array) get_option(\okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::OPTION_KEY, array()),
		'packaging_fee'       => (array) get_option(\okoskabet_woocommerce_plugin\Integrations\Packaging_Fee::OPTION_KEY, array()),
		'shipping'            => oko_settings_snapshot_shipping(),
		'terms'               => array(
			'product_cat' => oko_settings_snapshot_terms('product_cat'),
			'product_tag' => oko_settings_snapshot_terms('product_tag'),
		),
	));
}

/**
 * The snapshot, made small enough for Økoskabet to take.
 *
 * Left out in this order until it fits: the category and tag names, then the
 * shipping methods' settings (their titles stay). What was left out is named
 * under `left_out`, so a missing part reads as left out and not as empty.
 *
 * @param array<string,mixed> $snapshot
 * @return array<string,mixed>
 */
function oko_settings_snapshot_that_fits(array $snapshot): array
{
	$cuts = array(
		'terms'             => static function (array $s): array {
			$s['terms'] = array();
			return $s;
		},
		'shipping.settings' => static function (array $s): array {
			foreach (array_keys((array) ($s['shipping'] ?? array())) as $i) {
				unset($s['shipping'][$i]['settings']);
			}
			return $s;
		},
	);

	foreach ($cuts as $name => $cut) {
		if (strlen((string) wp_json_encode(array('settings' => $snapshot))) <= OKO_SETTINGS_SNAPSHOT_MAX_BYTES) {
			break;
		}
		$snapshot               = $cut($snapshot);
		$snapshot['left_out'][] = $name;
	}

	return $snapshot;
}

/**
 * Everything but what may hold a secret, at any depth: a key whose name says
 * so, and a row whose id, key or name says so.
 *
 * By name, not by a list of the fields we know of: a field added next year
 * that holds a key is left out without anyone remembering to add it here.
 *
 * @param mixed $value
 * @return mixed
 */
function oko_settings_snapshot_without_secrets($value)
{
	if (! is_array($value)) {
		return $value;
	}

	$kept = array();
	foreach ($value as $key => $inner) {
		if (is_string($key) && preg_match(OKO_SETTINGS_SNAPSHOT_SECRET_KEY, $key)) {
			continue;
		}
		if (oko_settings_snapshot_names_a_secret($inner)) {
			continue;
		}
		$kept[$key] = oko_settings_snapshot_without_secrets($inner);
	}

	return $kept;
}

/**
 * Whether a row says by its id, key or name that it holds a secret.
 *
 * @param mixed $row
 */
function oko_settings_snapshot_names_a_secret($row): bool
{
	if (! is_array($row)) {
		return false;
	}

	foreach (array('id', 'key', 'name') as $field) {
		if (isset($row[$field]) && is_string($row[$field]) && preg_match(OKO_SETTINGS_SNAPSHOT_SECRET_KEY, $row[$field])) {
			return true;
		}
	}

	return false;
}

/**
 * What the shop runs: versions, the theme and the active plugins. A checkout
 * that behaves oddly is as often another plugin's doing as ours.
 *
 * @return array<string,mixed>
 */
function oko_settings_snapshot_site(): array
{
	if (! function_exists('get_plugins')) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$installed = get_plugins();
	$active    = array();
	foreach ((array) get_option('active_plugins', array()) as $file) {
		$active[] = array(
			'name'    => (string) ($installed[$file]['Name'] ?? $file),
			'version' => (string) ($installed[$file]['Version'] ?? ''),
		);
	}

	$theme = wp_get_theme();

	return array(
		'name'           => (string) get_bloginfo('name'),
		'url'            => (string) home_url(),
		'locale'         => (string) get_locale(),
		'timezone'       => (string) wp_timezone_string(),
		'php'            => PHP_VERSION,
		'wordpress'      => (string) get_bloginfo('version'),
		'woocommerce'    => defined('WC_VERSION') ? (string) WC_VERSION : '',
		'plugin'         => O_VERSION,
		'theme'          => trim((string) $theme->get('Name') . ' ' . (string) $theme->get('Version')),
		'active_plugins' => $active,
	);
}

/**
 * Every shipping method in every zone, with its settings: the shop's own
 * methods as well as ours, since the add-on method is one of the shop's.
 * Another plugin's method only as far as OKO_SETTINGS_SNAPSHOT_FOREIGN_FIELDS.
 *
 * @return array<int,array<string,mixed>>
 */
function oko_settings_snapshot_shipping(): array
{
	if (! class_exists('\\WC_Shipping_Zones')) {
		return array();
	}

	$zones = array();
	foreach (\WC_Shipping_Zones::get_zones() as $zone) {
		$zones[] = new \WC_Shipping_Zone((int) $zone['id']);
	}
	$zones[] = new \WC_Shipping_Zone(0);

	$methods = array();
	foreach ($zones as $zone) {
		foreach ($zone->get_shipping_methods() as $method) {
			$methods[] = array(
				'zone'        => (string) $zone->get_zone_name(),
				'method_id'   => (string) $method->id,
				'instance_id' => (int) $method->get_instance_id(),
				'title'       => (string) $method->get_title(),
				'enabled'     => $method->is_enabled(),
				'settings'    => oko_settings_snapshot_method_settings((string) $method->id, (array) $method->instance_settings),
			);
		}
	}

	return $methods;
}

/**
 * A shipping method's settings: all of them for WooCommerce's and ours, the
 * title and the prices for anyone else's.
 *
 * @param array<string,mixed> $settings
 * @return array<string,mixed>
 */
function oko_settings_snapshot_method_settings(string $method_id, array $settings): array
{
	if (in_array($method_id, OKO_SETTINGS_SNAPSHOT_KNOWN_METHODS, true)) {
		return $settings;
	}

	return array_filter($settings, static function ($key): bool {
		return is_string($key) && (bool) preg_match(OKO_SETTINGS_SNAPSHOT_FOREIGN_FIELDS, $key);
	}, ARRAY_FILTER_USE_KEY);
}

/**
 * A taxonomy's names by id, so the rules' category and tag ids can be read.
 *
 * @return array<string,string>
 */
function oko_settings_snapshot_terms(string $taxonomy): array
{
	$terms = get_terms(array(
		'taxonomy'   => $taxonomy,
		'hide_empty' => false,
		'fields'     => 'id=>name',
		'number'     => OKO_SETTINGS_SNAPSHOT_MAX_TERMS,
	));
	if (! is_array($terms)) {
		return array();
	}

	$names = array();
	foreach ($terms as $id => $name) {
		// String keys, so the JSON is an object even when the ids run 0, 1, 2.
		// WordPress keeps names HTML-escaped ("Frugt &amp; grønt"); read as written.
		$names[(string) $id] = html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8');
	}

	return $names;
}
