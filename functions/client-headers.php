<?php

/**
 * What the shop runs, told to Økoskabet on every call.
 *
 * In a file of its own so the standalone tests can load it without the rest
 * of the plugin, and so try it on a WooCommerce that cannot say its version.
 *
 * @package okoskabet_woocommerce_plugin
 */

/**
 * The plugin's, WordPress' and WooCommerce's versions, as request headers.
 *
 * Økoskabet could not see which plugin version a shop ran, so a fix shipped
 * in a release had no way of saying which shops still lacked it. The names
 * and the format are a contract with the backend, which reads exactly these:
 * change them only together with it.
 *
 * A version that cannot be told is left out rather than sent empty, so the
 * backend never has to tell "unknown" from "blank". Only version numbers go
 * out — nothing about the shop, its customers or its orders.
 *
 * @return array<string,string>
 */
function oko_client_headers(): array
{
	$woocommerce = function_exists('WC') && ! empty(WC()->version)
		? WC()->version
		: (defined('WC_VERSION') ? WC_VERSION : '');

	$headers = array(
		'X-Okoskabet-Plugin-Version'      => O_VERSION,
		'X-Okoskabet-WordPress-Version'   => get_bloginfo('version'),
		'X-Okoskabet-WooCommerce-Version' => $woocommerce,
	);

	return array_filter(array_map('strval', $headers), static function (string $version): bool {
		return $version !== '';
	});
}
