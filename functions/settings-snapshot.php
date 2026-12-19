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
 * orders.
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

/** A key with one of these in its name is never sent, at any depth. */
const OKO_SETTINGS_SNAPSHOT_SECRET_KEY = '/key|secret|token|password/i';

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

	return (bool) preg_match('/^woocommerce_[a-z0-9_]+_\d+_settings$/', $option);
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

	$body = (string) wp_json_encode(array('settings' => oko_settings_snapshot()));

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
	return oko_settings_snapshot_without_secrets(array(
		'schema'              => OKO_SETTINGS_SNAPSHOT_SCHEMA,
		'site'                => oko_settings_snapshot_site(),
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
 * Everything but the keys that may hold a secret, at any depth.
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
		$kept[$key] = oko_settings_snapshot_without_secrets($inner);
	}

	return $kept;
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
				'settings'    => (array) $method->instance_settings,
			);
		}
	}

	return $methods;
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
