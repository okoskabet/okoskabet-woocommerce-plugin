<?php

/**
 * okoskabet_woocommerce_plugin
 *
 * @package   okoskabet_woocommerce_plugin
 * @author    Kim Frederiksen <kim@heyrobot.com>
 * @copyright 2024 HeyRobot.AI aps
 * @license   GPL 2.0+
 * @link      https://heyrobot.ai
 */

namespace okoskabet_woocommerce_plugin\Rest;

use okoskabet_woocommerce_plugin\Engine\Base;
use okoskabet_woocommerce_plugin\Integrations\Merchants;
use okoskabet_woocommerce_plugin\Integrations\Merchant_Router;
use okoskabet_woocommerce_plugin\Integrations\Payment_Capture;

/**
 * Multi-merchant aware REST endpoints.
 *
 * Every customer-facing endpoint resolves the merchant from the request's
 * `product_ids` (or an explicit `merchant_id` override) and forwards the
 * call to THAT merchant's API using THAT merchant's credentials. The
 * legacy single-merchant settings (`o_get_settings()`) are no longer
 * consulted for credentials after the seed-default-merchant migration
 * has run — they're treated as global UX settings only.
 *
 * Webhook routes:
 *   - `/wp/v2/okoskabet/webhook/<merchant_id>` — preferred; signature is
 *     verified against the merchant's own webhook secret.
 *   - `/wp/v2/okoskabet/webhook` — legacy alias that routes to the
 *     default merchant. Kept indefinitely so existing webhook URLs
 *     configured at Økoskabet continue to work after the plugin is
 *     upgraded.
 */
class OkoRest extends Base
{

	public function initialize()
	{
		parent::initialize();

		\add_action('rest_api_init', array($this, 'add_routes'));
	}

	public function add_routes()
	{
		$this->add_custom_routes();
	}

	public function add_custom_routes()
	{
		\register_rest_route(
			'wp/v2',
			'okoskabet/sheds',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_sheds'),
				'args'                => array(
					'address'     => array('required' => false),
					'zip'         => array('required' => true),
					'product_ids' => array('required' => false),
					'merchant_id' => array('required' => false),
				),
			)
		);

		\register_rest_route(
			'wp/v2',
			'okoskabet/home_delivery',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_home_delivery'),
				'args'                => array(
					'zip'         => array('required' => true),
					'product_ids' => array('required' => false),
					'merchant_id' => array('required' => false),
				),
			)
		);

		// Where a merchant's store pickups are collected from. Mirrors the
		// `/sheds` shape (id, name, address) plus the weekdays a location
		// collects on, so the checkout can render either with one code path.
		\register_rest_route(
			'wp/v2',
			'okoskabet/store_pickup',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_store_pickup'),
				'args'                => array(
					'product_ids' => array('required' => false),
					'merchant_id' => array('required' => false),
				),
			)
		);

		\register_rest_route(
			'wp/v2',
			'okoskabet/delivery_location_options',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_delivery_location_options'),
				'args'                => array(
					'product_ids' => array('required' => false),
					'merchant_id' => array('required' => false),
				),
			)
		);

		\register_rest_route(
			'wp/v2',
			'okoskabet/filtered_dates',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_filtered_dates'),
				'args'                => array(
					'dates'       => array('required' => true),
					'product_ids' => array('required' => false),
				),
			)
		);

		// Read-only summary used by the checkout JS to show "your cart
		// is being routed to merchant X" and reveal conflicts before
		// the customer submits. Accepts an optional `zip` so the
		// frontend can preview which merchant a cart will route to
		// after a zip-code change, before WC's session has caught up.
		\register_rest_route(
			'wp/v2',
			'okoskabet/cart_resolution',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'get_cart_resolution'),
				'args'                => array(
					'product_ids' => array('required' => false),
					'zip'         => array('required' => false),
				),
			)
		);

		// Per-merchant webhook route — preferred. Each merchant has its
		// own URL/secret pair so signatures can never be cross-verified.
		\register_rest_route(
			'wp/v2',
			'okoskabet/webhook/(?P<merchant_id>[a-z0-9_\-]+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'handle_webhook'),
				'args'                => array(
					'event'              => array('required' => true),
					'shipment_reference' => array('required' => true),
					'data'               => array('required' => false),
				),
			)
		);

		// Catalogue lookup for Økoskabet's packing room. Keyed on the
		// merchant for the same reason the webhook is: one shop can host
		// several merchants, each with its own secret, and a signature must
		// never be verifiable against the wrong one.
		//
		// POST rather than GET because the signature covers the raw body,
		// and a GET has no body to cover. That also puts the timestamp
		// inside what is signed, so a replay cannot be given a fresh one.
		//
		// The same address takes stock from Økoskabet (`set_stock` in place
		// of `ids`), so `ids` is checked in the handler, not required here.
		\register_rest_route(
			'wp/v2',
			'okoskabet/products/(?P<merchant_id>[a-z0-9_\-]+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'handle_products'),
				'args'                => array(
					'timestamp' => array('required' => true),
				),
			)
		);

		// Legacy webhook route — kept for backward compatibility. Always
		// dispatches to the default merchant. New deployments should use
		// the per-merchant URL above.
		\register_rest_route(
			'wp/v2',
			'okoskabet/webhook',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array($this, 'handle_webhook'),
				'args'                => array(
					'event'              => array('required' => true),
					'shipment_reference' => array('required' => true),
					'data'               => array('required' => false),
				),
			)
		);
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Resolve the merchant the request should be served from.
	 *
	 * Precedence:
	 *   1. Explicit `merchant_id` parameter — useful for admin tools, but
	 *      always validated against the merchant registry.
	 *   2. Routing from `product_ids` (cart contents), zone-filtered by
	 *      the customer's live shipping destination.
	 *   3. Default merchant.
	 *
	 * @return array|null Merchant record, or null if nothing is configured.
	 */
	private static function resolve_request_merchant(\WP_REST_Request $request): ?array {
		$explicit = $request->get_param('merchant_id');
		if (is_string($explicit) && $explicit !== '') {
			$merchant = Merchants::get(Merchant_Router::sanitize_id($explicit));
			if ($merchant) {
				return $merchant;
			}
		}

		$product_ids = self::parse_product_ids($request->get_param('product_ids'));
		if (! empty($product_ids)) {
			$zone_id  = self::resolve_request_zone($request);
			$resolved = Merchant_Router::resolve_for_products($product_ids, $zone_id);
			if (! empty($resolved['merchant'])) {
				return $resolved['merchant'];
			}
		}

		return Merchants::get_default();
	}

	/**
	 * Resolve the WooCommerce shipping zone the request is shipping into.
	 *
	 * The customer's postcode is the only field that meaningfully changes
	 * during a single checkout session, and WC's checkout JS sends it as
	 * an explicit `zip` query parameter — that input is the freshest
	 * source we have (one step ahead of the session cache, which only
	 * updates after WC's `update_order_review` AJAX commits).
	 *
	 * Country and state are read from the WC customer session because
	 * the JS doesn't forward them as parameters. This is fine in
	 * practice: country/state change much less often than zip, and the
	 * session is reliably populated by `update_order_review` before our
	 * `updated_checkout`-triggered REST calls fire.
	 *
	 * Returns null if WC's zones API isn't loaded, no country is set
	 * (haven't reached the checkout form yet), or no rule matches —
	 * which the router interprets as "skip zone filtering".
	 */
	private static function resolve_request_zone(\WP_REST_Request $request): ?int {
		$zip = $request->get_param('zip');
		$zip = is_string($zip) ? trim($zip) : '';

		$country = '';
		$state   = '';
		if (function_exists('WC') && WC()->customer) {
			$country = (string) WC()->customer->get_shipping_country();
			$state   = (string) WC()->customer->get_shipping_state();
			if ($zip === '') {
				$zip = (string) WC()->customer->get_shipping_postcode();
			}
		}

		if ($country === '') {
			return null;
		}

		return Merchant_Router::shipping_zone_id_for_destination($country, $state, $zip);
	}

	/**
	 * Whether the checkout asked for pre-order days rather than normal ones.
	 * The checkout script says so in the request; the cookie the pre-order
	 * button sets says it too, for a checkout script a page cache is still
	 * serving from before the button existed.
	 */
	private static function is_pre_order_request(\WP_REST_Request $request): bool {
		// A caller that states the mode outright decides it. Split checkout has
		// to be able to ask what a product's NORMAL days are while the customer
		// is in the middle of a pre-order, and the cookie alone would make that
		// impossible. The checkout script only ever sends the parameter for a
		// pre-order, never to say "normal", so nothing existing lands here.
		$stated = $request->get_param('pre_order');
		if ($stated !== null && (string) $stated !== '') {
			return (string) $stated === '1';
		}

		return (string) ($_COOKIE['okoskabet_pre_order'] ?? '') === '1'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared, never output.
	}

	/**
	 * The merchant id the route itself names, or '' on the legacy route.
	 *
	 * From the URL and nowhere else: `get_param()` lets the query string and a
	 * JSON body speak over the route.
	 */
	private static function route_merchant_id(\WP_REST_Request $request): string {
		$id = $request->get_url_params()['merchant_id'] ?? '';

		return is_string($id) ? $id : '';
	}

	/**
	 * One query value as text, or nothing.
	 *
	 * `zip[]=1` is a request anyone can make, and casting the array that
	 * arrives to a string is a PHP warning in the shop's log and a lookup for
	 * a postcode called "Array".
	 *
	 * @param mixed $value
	 */
	private static function query_text($value): string {
		return is_scalar($value) ? (string) $value : '';
	}

	/**
	 * Parse a comma-separated list of integers into a sanitised array of
	 * positive product IDs. Defensive against any input shape.
	 */
	private static function parse_product_ids($raw): array {
		if (is_array($raw)) {
			$pieces = $raw;
		} elseif (is_string($raw) && $raw !== '') {
			$pieces = explode(',', $raw);
		} else {
			return array();
		}
		$out = array();
		foreach ($pieces as $piece) {
			$n = (int) trim((string) $piece);
			if ($n > 0) {
				$out[] = $n;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * Public settings block exposed to the frontend in every endpoint
	 * response. Includes the merchant we resolved to, so the JS knows
	 * whose descriptions / display options to render.
	 */
	private static function public_settings_payload(array $merchant, int $effective_window): array {
		return array(
			'_display_option'                  => self::global_display_option(),
			'_description_shipping_okoskabet'  => $merchant['description_shipping_okoskabet'] ?? '',
			'_description_shipping_private'    => $merchant['description_shipping_private']   ?? '',
			'_maximum_days_in_future'          => $effective_window,
			'merchant_id'                      => $merchant['id'] ?? '',
			'merchant_label'                   => $merchant['label'] ?? '',
		);
	}

	/**
	 * Display option (inline vs modal) is currently a single global
	 * choice. Could become per-merchant later — for now we read it from
	 * the legacy settings and let it be the same for every merchant.
	 */
	private static function global_display_option(): string {
		$global = \o_get_settings();
		return (string) ($global['_display_option'] ?? '');
	}

	// =========================================================================
	// Public endpoints
	// =========================================================================

	/**
	 * Get available sheds based on zip code and address.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_sheds(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		$merchant = self::resolve_request_merchant($request);
		if ($merchant === null || empty($merchant['api_key'])) {
			return new \WP_Error('missing_api_key', 'API key not configured for the resolved merchant', array('status' => 500));
		}

		$params       = $request->get_params();
		$default_days = (int) ($merchant['maximum_days_in_future'] ?? 3);
		$product_ids  = self::parse_product_ids($params['product_ids'] ?? '');

		if (class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')) {
			$maximum_days_in_future = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::effective_query_window($default_days, $product_ids, self::is_pre_order_request($request));
		} else {
			$maximum_days_in_future = $default_days;
		}

		// Encoded: `add_query_arg()` puts values in as they are, so a postcode
		// of "8000&maximum_days_in_future=366" from the public route became a
		// second parameter on our call to Økoskabet, made with the merchant's
		// key — and an address with an "&" in it was cut short.
		$request_path = \add_query_arg(array(
			'delivery_dates'         => 'true',
			'maximum_days_in_future' => $maximum_days_in_future,
			'zipcode'                => rawurlencode(self::query_text($params['zip'] ?? '')),
			'address'                => rawurlencode(self::query_text($params['address'] ?? '')),
		), '/api/v1/sheds/');

		$response = \oko_api_request($merchant, 'GET', $request_path);

		if (\is_wp_error($response)) {
			return new \WP_Error('api_error', $response->get_error_message(), array('status' => 502));
		}

		$body = \wp_remote_retrieve_body($response);
		$output_content = \json_decode($body, true);

		$any_dates_left = false;
		$days_offered   = array(); // Before the shop's rules: what a deadline can be said to have closed.
		if (is_array($output_content) && !empty($output_content['sheds']) && is_array($output_content['sheds'])) {
			foreach ($output_content['sheds'] as &$shed) {
				if (isset($shed['delivery_dates']) && is_array($shed['delivery_dates'])) {
					$days_offered = array_merge($days_offered, $shed['delivery_dates']);
					$shed['delivery_dates'] = apply_filters(
						'okoskabet_filtered_delivery_dates',
						$shed['delivery_dates'],
						$product_ids,
						self::is_pre_order_request($request)
					);
					if (!empty($shed['delivery_dates'])) {
						$any_dates_left = true;
					}
				}
			}
			unset($shed);
		}

		if (
			is_array($output_content)
			&& !$any_dates_left
			&& !empty($product_ids)
			&& class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')
		) {
			// Nothing left to pick, but the other kind of order has days: say
			// so, rather than leaving the customer with "contact the shop".
			$pre_order = self::is_pre_order_request($request);
			$hint      = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::pre_order_hint_for_cart($product_ids, $pre_order);
			if (!empty($hint)) {
				$output_content['pre_order_hint'] = $hint;
			}
			// In a pre-order the way out is the ordinary order, and the rule
			// list would be drawn over the hint that says so.
			if (!$pre_order || empty($hint)) {
				$explanation = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::explanation_for_cart($product_ids, $days_offered);
				if (!empty($explanation['has_exceptions'])) {
					$output_content['exceptions_explanation'] = $explanation;
				}
			}
		}

		return new \WP_REST_Response(array(
			'settings' => self::public_settings_payload($merchant, $maximum_days_in_future),
			'results'  => $output_content,
		), 200);
	}

	/**
	 * Get home delivery dates based on zip code.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_home_delivery(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint
		return self::home_delivery_response($request);
	}

	/**
	 * The home-delivery dates for a postcode and cart, as the checkout asks
	 * for them. Static so the checkout's own validation can ask the same
	 * question the picker did, without a round trip through HTTP.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function home_delivery_response(\WP_REST_Request $request)
	{
		$merchant = self::resolve_request_merchant($request);
		if ($merchant === null || empty($merchant['api_key'])) {
			return new \WP_Error('missing_api_key', 'API key not configured for the resolved merchant', array('status' => 500));
		}

		$params       = $request->get_params();
		$default_days = (int) ($merchant['maximum_days_in_future'] ?? 3);
		$product_ids  = self::parse_product_ids($params['product_ids'] ?? '');

		if (class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')) {
			$maximum_days_in_future = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::effective_query_window($default_days, $product_ids, self::is_pre_order_request($request));
		} else {
			$maximum_days_in_future = $default_days;
		}

		$request_path = \add_query_arg(array(
			'maximum_days_in_future' => $maximum_days_in_future,
			'postal_code'            => rawurlencode(self::query_text($params['zip'] ?? '')),
		), '/api/v1/home_delivery');

		$response = \oko_api_request($merchant, 'GET', $request_path);

		if (\is_wp_error($response)) {
			return new \WP_Error('api_error', $response->get_error_message(), array('status' => 502));
		}

		$body = \wp_remote_retrieve_body($response);
		$output_content = \json_decode($body, true);

		$days_offered = array(); // Before the shop's rules: what a deadline can be said to have closed.
		if (is_array($output_content) && !empty($output_content['delivery_dates']) && is_array($output_content['delivery_dates'])) {
			$days_offered = $output_content['delivery_dates'];
			$output_content['delivery_dates'] = apply_filters(
				'okoskabet_filtered_delivery_dates',
				$output_content['delivery_dates'],
				$product_ids,
				self::is_pre_order_request($request)
			);
		}

		if (
			is_array($output_content)
			&& empty($output_content['delivery_dates'])
			&& ! empty($product_ids)
			&& class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')
		) {
			// Nothing left to pick, but the other kind of order has days: say
			// so, rather than leaving the customer with "contact the shop".
			$pre_order = self::is_pre_order_request($request);
			$hint      = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::pre_order_hint_for_cart($product_ids, $pre_order);
			if (!empty($hint)) {
				$output_content['pre_order_hint'] = $hint;
			}
			// In a pre-order the way out is the ordinary order, and the rule
			// list would be drawn over the hint that says so.
			if (!$pre_order || empty($hint)) {
				$explanation = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::explanation_for_cart($product_ids, $days_offered);
				if (!empty($explanation['has_exceptions'])) {
					$output_content['exceptions_explanation'] = $explanation;
				}
			}
		}

		return new \WP_REST_Response(array(
			'settings' => self::public_settings_payload($merchant, $maximum_days_in_future),
			'results'  => $output_content,
		), 200);
	}

	/**
	 * Get the merchant's store-pickup locations, each with the dates a
	 * customer can collect on.
	 *
	 * The upstream endpoint answers in the same shape `/sheds` does — id,
	 * name, address — plus `days` (the weekdays that location collects on)
	 * and, when asked, `delivery_dates`. It answers 404 for a merchant who
	 * hasn't been sold store pickup, which we pass through as an empty list
	 * so the checkout simply shows no method rather than an error.
	 *
	 * Collection dates run through the same `okoskabet_filtered_delivery_dates`
	 * filter as sheds and home delivery, so the merchant's per-product cutoff
	 * rules apply to a collection exactly as they do to a delivery.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_store_pickup(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		$merchant = self::resolve_request_merchant($request);
		if ($merchant === null || empty($merchant['api_key'])) {
			return new \WP_Error('missing_api_key', 'API key not configured for the resolved merchant', array('status' => 500));
		}

		$params       = $request->get_params();
		$default_days = (int) ($merchant['maximum_days_in_future'] ?? 3);
		$product_ids  = self::parse_product_ids($params['product_ids'] ?? '');

		if (class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')) {
			$maximum_days_in_future = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::effective_query_window($default_days, $product_ids, self::is_pre_order_request($request));
		} else {
			$maximum_days_in_future = $default_days;
		}

		$request_path = \add_query_arg(array(
			'delivery_dates'         => 'true',
			'maximum_days_in_future' => $maximum_days_in_future,
		), '/api/v1/store_pickup');

		$response = \oko_api_request($merchant, 'GET', $request_path);

		if (\is_wp_error($response)) {
			return new \WP_Error('api_error', $response->get_error_message(), array('status' => 502));
		}

		$code = (int) \wp_remote_retrieve_response_code($response);
		$body = \wp_remote_retrieve_body($response);

		// 404 means this merchant doesn't offer store pickup at all. That's a
		// fact about the merchant, not a failure — answer with an empty list.
		if ($code === 404) {
			return new \WP_REST_Response(array(
				'settings' => self::public_settings_payload($merchant, $maximum_days_in_future),
				'results'  => array('pickup_locations' => array()),
			), 200);
		}

		$output_content = \json_decode($body, true);

		$any_dates_left = false;
		$days_offered   = array(); // Before the shop's rules: what a deadline can be said to have closed.
		if (is_array($output_content) && !empty($output_content['pickup_locations']) && is_array($output_content['pickup_locations'])) {
			foreach ($output_content['pickup_locations'] as &$location) {
				if (isset($location['delivery_dates']) && is_array($location['delivery_dates'])) {
					$days_offered = array_merge($days_offered, $location['delivery_dates']);
					$location['delivery_dates'] = apply_filters(
						'okoskabet_filtered_delivery_dates',
						$location['delivery_dates'],
						$product_ids,
						self::is_pre_order_request($request)
					);
					if (!empty($location['delivery_dates'])) {
						$any_dates_left = true;
					}
				}
			}
			unset($location);
		}

		if (
			is_array($output_content)
			&& !$any_dates_left
			&& !empty($product_ids)
			&& class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Delivery_Exceptions')
		) {
			// Nothing left to pick, but the other kind of order has days: say
			// so, rather than leaving the customer with "contact the shop".
			$pre_order = self::is_pre_order_request($request);
			$hint      = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::pre_order_hint_for_cart($product_ids, $pre_order);
			if (!empty($hint)) {
				$output_content['pre_order_hint'] = $hint;
			}
			// In a pre-order the way out is the ordinary order, and the rule
			// list would be drawn over the hint that says so.
			if (!$pre_order || empty($hint)) {
				$explanation = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::explanation_for_cart($product_ids, $days_offered);
				if (!empty($explanation['has_exceptions'])) {
					$output_content['exceptions_explanation'] = $explanation;
				}
			}
		}

		return new \WP_REST_Response(array(
			'settings' => self::public_settings_payload($merchant, $maximum_days_in_future),
			'results'  => $output_content,
		), 200);
	}

	/**
	 * Get delivery location options for home delivery, fetched from the
	 * resolved merchant's API.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_delivery_location_options(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		$merchant = self::resolve_request_merchant($request);
		if ($merchant === null || empty($merchant['api_key'])) {
			return new \WP_Error('missing_api_key', 'API key not configured for the resolved merchant', array('status' => 500));
		}

		// Cache key includes the merchant id so different merchants don't
		// share location-option caches. Locale and env (staging/prod) are
		// also factored in.
		$env           = ! empty($merchant['staging']) ? 'staging' : 'production';
		$locale        = function_exists('determine_locale') ? determine_locale() : (function_exists('get_locale') ? get_locale() : 'default');
		$transient_key = 'okoskabet_delivery_location_options_' . md5($merchant['id'] . '|' . $env . '|' . $locale);
		$cached        = get_transient($transient_key);

		if ($cached !== false) {
			return new \WP_REST_Response(array('options' => $cached), 200);
		}

		$response = \oko_api_request($merchant, 'GET', '/api/v1/delivery_location_options/');

		if (\is_wp_error($response)) {
			return new \WP_Error('api_error', $response->get_error_message(), array('status' => 502));
		}

		$http_code = \wp_remote_retrieve_response_code($response);

		if ($http_code === 200) {
			$body    = \wp_remote_retrieve_body($response);
			$decoded = \json_decode($body, true);
			$options = $decoded['options'] ?? array();
		} else {
			$options = array();
		}

		set_transient($transient_key, $options, 10 * MINUTE_IN_SECONDS);

		return new \WP_REST_Response(array('options' => $options), 200);
	}

	/**
	 * Get available delivery dates for the current cart, filtered by
	 * product date rules.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_filtered_dates(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		$params = $request->get_params();

		$raw_dates = $params['dates'] ?? array();
		if (is_string($raw_dates)) {
			$raw_dates = array_filter(array_map('trim', explode(',', $raw_dates)));
		}
		$raw_dates = array_map('sanitize_text_field', (array) $raw_dates);

		$product_ids = self::parse_product_ids($params['product_ids'] ?? '');
		$filtered    = apply_filters('okoskabet_filtered_delivery_dates', $raw_dates, $product_ids, self::is_pre_order_request($request));

		return new \WP_REST_Response(array('dates' => array_values($filtered)), 200);
	}

	/**
	 * Returns the merchant the cart resolves to. Informational fields
	 * (`is_mixed`, `fell_back_to_default`, `merchant_ids`) help the
	 * frontend explain what happened — but `merchant_id` is always a
	 * single, fully-resolved merchant. Mixed carts fall back to the
	 * default merchant; no conflict is ever surfaced.
	 *
	 * Intentionally non-sensitive — no API keys, no secrets.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return \WP_REST_Response
	 */
	public function get_cart_resolution(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		$product_ids = self::parse_product_ids($request->get_param('product_ids'));
		$zone_id     = self::resolve_request_zone($request);
		$resolved    = Merchant_Router::resolve_for_products($product_ids, $zone_id);

		$payload = array(
			'merchant_id'          => $resolved['merchant_id'],
			'merchant_label'       => $resolved['merchant']['label'] ?? '',
			'is_mixed'             => (bool) ($resolved['is_mixed'] ?? false),
			'fell_back_to_default' => (bool) ($resolved['fell_back_to_default'] ?? false),
			'merchant_ids'         => $resolved['merchant_ids'] ?? array(),
			'zone_filtered_out'    => $resolved['zone_filtered_out'] ?? array(),
			'shipping_zone_id'     => $zone_id,
		);

		return new \WP_REST_Response($payload, 200);
	}

	// =========================================================================
	// Webhook
	// =========================================================================

	/**
	 * Handle webhook requests from Økoskabet.
	 *
	 * Two route shapes feed into this:
	 *   - /webhook/<merchant_id> — preferred. Verifies against THAT
	 *     merchant's secret. 404 if the merchant ID is unknown.
	 *   - /webhook (legacy) — routes to the default merchant.
	 *
	 * @param \WP_REST_Request<array> $request
	 * @return array|\WP_Error
	 */
	/** How far a request's timestamp may be from ours before we refuse it. */
	const PRODUCTS_CLOCK_SKEW = 300;

	/** Most products Økoskabet may ask about in one request. */
	const PRODUCTS_MAX_IDS = 100;

	/**
	 * Tell Økoskabet what a handful of product ids are.
	 *
	 * Read-only, and the only endpoint here that Økoskabet calls of its own
	 * accord rather than in answer to a shop's request. The packing room uses
	 * it to turn order lines into something a person can pick: a name, a
	 * picture, and the tags that decide which zone a thing belongs to.
	 *
	 * Authenticated exactly like the webhook — HMAC-SHA256 over the raw body,
	 * against this merchant's own secret — so there is no second credential to
	 * issue, store and rotate.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_products(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		// From the route and nothing else; see handle_webhook().
		$merchant = Merchants::get(Merchant_Router::sanitize_id(self::route_merchant_id($request)));
		if (!$merchant) {
			return new \WP_Error('unknown_merchant', 'Unknown merchant', array('status' => 404));
		}

		// The same switch that stops incoming webhooks stops this. A merchant
		// who has turned Økoskabet's inbound calls off means all of them, and
		// one kill switch that does what it says beats two that each do half.
		$settings = \o_get_settings();
		if (empty($settings['_webhook_enabled'])) {
			return new \WP_Error('webhook_disabled', 'Økoskabet inbound calls are disabled', array('status' => 403));
		}

		$secret = (string) ($merchant['webhook_secret'] ?? '');
		if ($secret === '') {
			return new \WP_Error('webhook_secret_missing', 'Webhook secret not configured for this merchant', array('status' => 500));
		}

		$headers            = $request->get_headers();
		$received_signature = '';
		if (!empty($headers['x_hmac_sha256'])) {
			$received_signature = is_array($headers['x_hmac_sha256']) ? $headers['x_hmac_sha256'][0] : $headers['x_hmac_sha256'];
		}
		if ($received_signature === '') {
			return new \WP_Error('signature_missing', 'Missing signature header', array('status' => 401));
		}

		$expected_signature = hash_hmac('sha256', $request->get_body(), $secret);
		if (!hash_equals($expected_signature, strtolower($received_signature))) {
			return new \WP_Error('signature_invalid', 'Invalid HMAC signature', array('status' => 401));
		}

		// Inside the signature, not beside it, and read out of the signed body
		// rather than with `get_param()`: that merges the query
		// string in on top, and a body sent as text/plain is not parsed as JSON
		// at all, so the query string wins. A captured signed request could
		// otherwise be replayed with a fresh timestamp and any ids at all, and
		// answer with every product in the shop, drafts included.
		$signed = json_decode($request->get_body(), true);
		if (!is_array($signed)) {
			return new \WP_Error('invalid_body', 'Signed body must be JSON', array('status' => 400));
		}

		$timestamp = (int) ($signed['timestamp'] ?? 0);
		if (abs(time() - $timestamp) > self::PRODUCTS_CLOCK_SKEW) {
			return new \WP_Error('timestamp_out_of_range', 'Timestamp outside the accepted window', array('status' => 401));
		}

		// Økoskabet has something for the plugin to come for. Asked for by
		// name, never together with a lookup or stock.
		if (array_key_exists('wake', $signed)) {
			return self::wake($signed);
		}

		// Stock from Økoskabet, for a shop whose stock is kept there. Asked
		// for by name, never together with a lookup. Whether the shop's stock
		// is kept there is Økoskabet's admin's to say; the signature is what
		// says the call is Økoskabet's.
		if (array_key_exists('set_stock', $signed)) {
			return self::set_stock($signed);
		}

		if (!array_key_exists('ids', $signed)) {
			return new \WP_Error('rest_missing_callback_param', 'Missing parameter(s): ids', array('status' => 400, 'params' => array('ids')));
		}

		$ids = array();
		foreach ((array) ($signed['ids'] ?? array()) as $id) {
			$id = (int) $id;
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}
		$ids = array_slice(array_values($ids), 0, self::PRODUCTS_MAX_IDS);

		// Price and stock now, for Økoskabet's club, asked for by name in
		// the signed body. Which shops are in the club is Økoskabet's admin's
		// to say, as for the catalogue. Without `fields` the answer below is
		// the one it has always been.
		$fields = is_array($signed['fields'] ?? null) ? $signed['fields'] : array();
		if (in_array('stock', $fields, true)) {
			\oko_note_inbound_call('products');

			return new \WP_REST_Response(\oko_catalogue_stock_answer($ids), 200);
		}

		$products = array();
		foreach ($ids as $id) {
			$product = \function_exists('wc_get_product') ? \wc_get_product($id) : null;

			// A product the shop does not have is left out rather than
			// refused. An order line outlives the product it was bought from,
			// and Økoskabet caches the absence as an answer.
			if (!$product instanceof \WC_Product) {
				continue;
			}

			$products[] = array(
				'id'    => $id,
				'name'  => (string) $product->get_name(),
				// Read through the same helpers the order lines use, so the
				// two answers cannot drift apart. Økoskabet now gets these on
				// the line as well, and fills from the lookup only to refresh.
				'image' => \oko_product_image_url($product),
				'tags'  => \oko_product_tags($product),
				// Everything else the shop files this product under. A packing
				// slip has to name the producer and the country of origin, and
				// no two shops keep those in the same field — so the shop picks
				// which of these is which, at Økoskabet.
				'properties' => \oko_product_properties($product),
			);
		}

		\oko_note_inbound_call('products');

		return new \WP_REST_Response($products, 200);
	}

	/**
	 * Take the stock Økoskabet sets, from a signed body already checked.
	 *
	 * The whole call is refused if any of it is malformed, with 422 rather
	 * than 400: Økoskabet reads a 400 as an older plugin that does not know
	 * `set_stock`, and would stop sending.
	 *
	 * @param array<string,mixed> $signed
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function set_stock(array $signed)
	{
		\oko_note_inbound_call('products');

		if (array_key_exists('ids', $signed)) {
			return new \WP_Error('ids_and_set_stock', 'A call either asks (ids) or sets stock (set_stock), never both', array('status' => 422));
		}

		$entries = $signed['set_stock'];
		if (!is_array($entries) || !array_is_list($entries)) {
			return new \WP_Error('invalid_set_stock', 'set_stock must be a list', array('status' => 422));
		}
		if (count($entries) > self::PRODUCTS_MAX_IDS) {
			return new \WP_Error('too_many_products', 'At most ' . self::PRODUCTS_MAX_IDS . ' products per call', array('status' => 422));
		}

		$checked = array();
		foreach ($entries as $entry) {
			$id       = is_array($entry) ? ($entry['id'] ?? null) : null;
			$quantity = is_array($entry) ? ($entry['stock_quantity'] ?? null) : null;
			if (!(is_int($id) || (is_string($id) && $id !== '')) || !is_int($quantity) || $quantity < 0) {
				return new \WP_Error('invalid_set_stock', 'Each product needs an id and a whole stock_quantity of 0 or more', array('status' => 422));
			}
			$checked[] = array('id' => $id, 'stock_quantity' => $quantity);
		}

		return new \WP_REST_Response(\oko_catalogue_set_stock($checked, (int) $signed['timestamp']), 200);
	}

	/**
	 * Økoskabet says there is something to come for, from a signed body
	 * already checked: `web_sale_orders`, a commission sale waiting, fetched
	 * before this answers; or `catalogue`, the shop switched on for the club,
	 * whose catalogue is then sent from the start.
	 *
	 * `busy` (503) while another run is fetching commission sales, so
	 * Økoskabet asks again rather than the sale waiting for the hourly fetch.
	 * Refused with 422, not 400: Økoskabet reads a 400 as a plugin from
	 * before `wake`.
	 *
	 * @param array<string,mixed> $signed
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function wake(array $signed)
	{
		\oko_note_inbound_call('products');

		if (array_key_exists('ids', $signed) || array_key_exists('set_stock', $signed)) {
			return new \WP_Error('wake_and_more', 'A wake is a call of its own', array('status' => 422));
		}

		// Compared strictly: `switch` would let a signed `"wake": true` run
		// the fetch for commission sales.
		$wake = $signed['wake'];
		if ('web_sale_orders' === $wake) {
			if (!\oko_wake_web_sale_orders()) {
				return new \WP_Error('busy', 'Already fetching; ask again shortly', array('status' => 503));
			}
		} elseif ('catalogue' === $wake) {
			\oko_start_catalogue();
		} else {
			return new \WP_Error('unknown_wake', 'Nothing to wake for by that name', array('status' => 422));
		}

		return new \WP_REST_Response(array('woke' => $wake), 200);
	}

	public function handle_webhook(\WP_REST_Request $request)
	{ // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint

		if (defined('WP_DEBUG') && WP_DEBUG) {
			$diag_headers = $request->get_headers();
			$diag_params  = $request->get_params();
			$body_len     = strlen($request->get_body());
			$has_sig      = !empty($diag_headers['x_hmac_sha256']) || !empty($diag_headers['x-hmac-sha256']);
			$redacted = $diag_headers;
			foreach (array('x_hmac_sha256', 'x-hmac-sha256', 'authorization') as $sensitive) {
				if (isset($redacted[$sensitive])) {
					$redacted[$sensitive] = array('[REDACTED ' . strlen(is_array($diag_headers[$sensitive]) ? ($diag_headers[$sensitive][0] ?? '') : $diag_headers[$sensitive]) . ' chars]');
				}
			}
			error_log(sprintf(
				'Økoskabet webhook incoming: body=%d bytes, signature_present=%s, event=%s, shipment_reference=%s, merchant_id=%s',
				$body_len,
				$has_sig ? 'yes' : 'no',
				isset($diag_params['event']) ? $diag_params['event'] : '(none)',
				isset($diag_params['shipment_reference']) ? $diag_params['shipment_reference'] : '(none)',
				self::route_merchant_id($request) ?: '(default-route)'
			));
			error_log('Økoskabet webhook headers (redacted): ' . wp_json_encode($redacted));
		}

		// --- Step 0: Resolve which merchant the request is for ---
		// The merchant named in the URL, and only there. `get_param()` lets the
		// query string and a JSON body speak over the route, so
		// `/webhook/a?merchant_id=b` was checked against b's secret, and a
		// `merchant_id` field ever added to Økoskabet's body would have sent
		// every webhook to the wrong merchant.
		$merchant_id_param = self::route_merchant_id($request);
		if ($merchant_id_param !== '') {
			$merchant = Merchants::get(Merchant_Router::sanitize_id($merchant_id_param));
			if (!$merchant) {
				if (defined('WP_DEBUG') && WP_DEBUG) {
					error_log('Økoskabet webhook: REJECTED — unknown merchant_id in URL');
				}
				return new \WP_Error('unknown_merchant', 'Unknown merchant', array('status' => 404));
			}
		} else {
			// Legacy route — fall back to default merchant.
			$merchant = Merchants::get_default();

			// If no default merchant is configured (very early in setup),
			// fall back to legacy global settings so existing installations
			// keep working until the merchants migration has fired.
			if (!$merchant) {
				$legacy = \o_get_settings();
				$merchant = array(
					'id'             => Merchants::DEFAULT_MERCHANT_ID,
					'webhook_secret' => $legacy['_webhook_secret'] ?? '',
					'staging'        => ! empty($legacy['_staging_api']),
					'payment_gateway' => $legacy['_payment_gateway'] ?? 'auto',
					'capture_events'  => (array) ($legacy['_capture_events'] ?? array('label_printed')),
					'webhook_events'  => (array) ($legacy['_webhook_events'] ?? array('order_delivered')),
				);
			}
		}

		$settings = \o_get_settings();
		$headers  = $request->get_headers();
		$raw_body = $request->get_body();

		// --- Step 1: Webhook must be enabled in plugin settings ---
		// `_webhook_enabled` is a single global toggle — useful to switch
		// off webhook processing entirely without revoking every secret.
		if (empty($settings['_webhook_enabled'])) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log('Økoskabet webhook: REJECTED — webhook functionality is disabled in plugin settings');
			}
			return new \WP_Error('webhook_disabled', 'Webhook functionality is disabled', array('status' => 403));
		}

		// --- Step 2: HMAC signature verification against this merchant's secret ---
		$secret = (string) ($merchant['webhook_secret'] ?? '');
		if ($secret === '') {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf('Økoskabet webhook: REJECTED — no webhook secret configured for merchant %s', $merchant['id'] ?? '?'));
			}
			return new \WP_Error('webhook_secret_missing', 'Webhook secret not configured for this merchant', array('status' => 500));
		}

		$received_signature = '';
		if (!empty($headers['x_hmac_sha256'])) {
			$received_signature = is_array($headers['x_hmac_sha256']) ? $headers['x_hmac_sha256'][0] : $headers['x_hmac_sha256'];
		}
		if (empty($received_signature)) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log('Økoskabet webhook: REJECTED — missing x-hmac-sha256 signature header');
			}
			return new \WP_Error('signature_missing', 'Missing signature header', array('status' => 401));
		}

		$expected_signature = hash_hmac('sha256', $raw_body, $secret);
		if (!hash_equals($expected_signature, strtolower($received_signature))) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf(
					'Økoskabet webhook: REJECTED — HMAC signature mismatch for merchant %s. Received=%s',
					$merchant['id'] ?? '?',
					$received_signature
				));
			}
			return new \WP_Error('signature_invalid', 'Invalid HMAC signature', array('status' => 401));
		}

		// Økoskabet reached us and proved who it was. Noted here rather than at
		// the end: what the shop needs to know is whether the road is open,
		// and an event this shop does nothing with still came down it.
		\oko_note_inbound_call('webhook');

		// --- Step 3: Map Økoskabet's event semantics to internal names ---
		// Read out of the signed body and nothing else. `get_params()` merges
		// the query string in on top, and a body sent as text/plain is not
		// parsed as JSON at all, so the query string wins outright. Anyone
		// holding one captured signed request could therefore keep the
		// signature and replace the fields it was supposed to protect: point
		// it at another order, say the parcel was delivered, and have the
		// order completed and the card charged.
		$params = json_decode($raw_body, true);
		if (!is_array($params)) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log('Økoskabet webhook: REJECTED — signed body is not JSON');
			}
			return new \WP_Error('invalid_body', 'Signed body must be JSON', array('status' => 400));
		}

		$raw_event          = isset($params['event']) ? sanitize_text_field($params['event']) : '';
		$shipment_reference = isset($params['shipment_reference']) ? sanitize_text_field($params['shipment_reference']) : '';

		// A status is its own event, under the name Økoskabet reports it by.
		// It used to be three names translated by hand here, which meant a step
		// nobody had written a branch for could never reach a shop — and one of
		// the three, `delivered`, is a status Økoskabet has never sent, so the
		// choice built on it could not fire at all.
		$internal_event = null;
		if ($raw_event === 'reservation_updated') {
			$parcels_previous = isset($params['changes']['parcels']['previous']) ? $params['changes']['parcels']['previous'] : null;
			$parcels_value    = isset($params['changes']['parcels']['value']) ? $params['changes']['parcels']['value'] : null;
			if (is_array($parcels_previous) && is_array($parcels_value)
				&& count($parcels_previous) === 0 && count($parcels_value) > 0) {
				// Not a status: the moment the boxes come into being.
				$internal_event = 'label_printed';
			} elseif (!empty($params['changes']['status']['value'])) {
				$internal_event = sanitize_text_field($params['changes']['status']['value']);
			}
		}

		// The delivery itself, before anything about statuses. A shed, a date
		// or an address changed by hand in Økoskabet's backoffice is a change
		// the shop has to hear about whatever steps it has ticked — and until
		// it does, WooCommerce still holds what the customer ordered, and the
		// next edit in the shop sends that back over the correction.
		$delivery_written_back = array();
		if ($raw_event === 'reservation_updated'
			&& $shipment_reference !== ''
			&& isset($params['changes']) && is_array($params['changes'])
			&& \oko_changes_touch_the_delivery($params['changes'])) {
			$delivery_written_back = \oko_take_delivery_from_okoskabet($shipment_reference, $merchant);
		}

		// As the shop saved them. The old names are rewritten once, by the
		// migration, and translating again here would undo a shop's own
		// choice: a freshly ticked "I skabet" is the real `in_shed` step, and
		// rewriting it to `fulfilled` would mean that step could never be
		// chosen and never fire.
		$webhook_events = (array) ($merchant['webhook_events'] ?? array());
		$capture_events = (array) ($merchant['capture_events'] ?? array());

		if ($internal_event === null) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf(
					'Økoskabet webhook: ignored — no internal mapping for event=%s, status=%s',
					$raw_event,
					isset($params['changes']['status']['value']) ? $params['changes']['status']['value'] : '(none)'
				));
			}
			return array(
				'success'  => true,
				'message'  => 'Event acknowledged but not actionable',
				'event'    => $raw_event,
				'delivery' => $delivery_written_back,
			);
		}

		// --- Step 4: Read configured event settings ---
		$gateway_hint     = (string) ($merchant['payment_gateway'] ?? 'auto');
		$triggers_capture  = in_array($internal_event, $capture_events, true);
		$triggers_complete = in_array($internal_event, $webhook_events, true);

		if (!$triggers_capture && !$triggers_complete) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf(
					'Økoskabet webhook: ignored — internal event "%s" not enabled for merchant %s',
					$internal_event,
					$merchant['id'] ?? '?'
				));
			}
			return array(
				'success'  => true,
				'message'  => 'Event not configured for any action',
				'event'    => $internal_event,
				'order_id' => $shipment_reference,
				'delivery' => $delivery_written_back,
			);
		}

		// --- Step 5: Locate the WooCommerce order ---
		if (!function_exists('wc_get_order')) {
			return new \WP_Error('woocommerce_not_available', 'WooCommerce is not available', array('status' => 503));
		}

		// By the reference it was booked under — which is the order *number*,
		// not its id. Reading it as an id found nothing in a shop with a
		// numbering plugin, or found some other order that had that id.
		$order = oko_order_for_shipment_reference($shipment_reference);
		if (is_wp_error($order)) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf('Økoskabet webhook: %s for shipment_reference=%s', $order->get_error_message(), $shipment_reference));
			}
			return $order;
		}

		// --- Step 5b: Verify the order actually belongs to the merchant
		// the webhook claims it does. This is defence-in-depth — a valid
		// HMAC signature already proves the request came from Økoskabet,
		// but a multi-merchant deployment with two merchants both
		// configured for the same WooCommerce shop shouldn't allow
		// merchant A's webhook to mutate merchant B's order, even if
		// somehow signed correctly. (Practically impossible without
		// leaking the other secret, but cheap to enforce.) Orders
		// without a recorded merchant predate the migration — treat
		// those as belonging to the default merchant.
		// The same question the delivery write-back above asks, answered by
		// the same function, so the two halves of one webhook cannot disagree.
		if (! \oko_order_belongs_to_merchant($order, $merchant)) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log(sprintf(
					'Økoskabet webhook: REJECTED — order %s belongs to merchant "%s" but webhook came in for "%s"',
					$shipment_reference,
					\oko_order_merchant_id($order),
					$merchant['id']
				));
			}
			return new \WP_Error('merchant_mismatch', 'Order belongs to a different merchant', array('status' => 403));
		}

		$capture_result = self::settle_order($order, $internal_event, $gateway_hint, $triggers_capture, $triggers_complete, $webhook_events, $capture_events);

		// Every addition riding on this delivery is settled the same way. An
		// addition is its own WooCommerce order with its own payment, but it
		// has no shipment of its own, so no webhook ever names it: without
		// this its card was never charged on a capture-on-event gateway, and
		// it stayed "processing" after the box it was packed in was delivered.
		$additions = array();
		foreach (\oko_additions_to($order, $order) as $addition) {
			self::settle_order($addition, $internal_event, $gateway_hint, $triggers_capture, $triggers_complete, $webhook_events, $capture_events);
			$additions[(string) $addition->get_id()] = $addition->get_status();
		}

		if (defined('WP_DEBUG') && WP_DEBUG) {
			error_log(sprintf(
				'Økoskabet webhook processed: Merchant=%s, RawEvent=%s, InternalEvent=%s, Order=%s (id %d), Capture=%s, Complete=%s',
				$merchant['id'] ?? '?',
				$raw_event,
				$internal_event,
				$shipment_reference,
				$order->get_id(),
				$triggers_capture ? 'yes' : 'no',
				$triggers_complete ? 'yes' : 'no'
			));
		}

		return array(
			'success'        => true,
			'message'        => 'Webhook processed',
			'event'          => $internal_event,
			'raw_event'      => $raw_event,
			'order_id'       => $shipment_reference,
			'merchant_id'    => $merchant['id'] ?? '',
			'capture_result' => $capture_result,
			'new_status'     => $order->get_status(),
			'additions'      => $additions,
			'delivery'       => $delivery_written_back,
		);
	}

	/**
	 * Steps 6 and 7 for one order: capture if the event is a capture trigger,
	 * complete if it is a completion trigger — with every guard both steps
	 * have always had.
	 *
	 * The shop's two step lists come along whole, not only the two answers
	 * for this event: a completion that arrived before the capture is put to
	 * use only while its own step is still ticked, and is remembered only
	 * when some capture step could still come for it.
	 *
	 * @param \WC_Order $order
	 * @param string[] $webhook_events The steps that complete an order.
	 * @param string[] $capture_events The steps that capture its payment.
	 * @return array<string,mixed>|null The capture result, when one was tried.
	 */
	private static function settle_order(\WC_Order $order, string $internal_event, string $gateway_hint, bool $triggers_capture, bool $triggers_complete, array $webhook_events, array $capture_events): ?array
	{
		$capture_result = null;

		// --- Step 6: Capture payment if this event is a capture trigger ---
		if ($triggers_capture && !$order->is_paid()) {
			$capture_result = Payment_Capture::capture(
				$order,
				$gateway_hint
			);

			$order->add_order_note(sprintf(
				/* translators: %1$s = internal event name, %2$s = capture result message */
				__('Økoskabet webhook: betalingshåndtering via event "%1$s". Resultat: %2$s', O_TEXTDOMAIN),
				$internal_event,
				$capture_result['message']
			));
		}

		// --- Step 7: Mark order as completed if this event triggers completion ---
		// Økoskabet sends each step on its own and retries after a 5xx, so the
		// completion event can arrive before the capture event. It cannot be
		// used then — the order is not paid — but it has happened, and the
		// capture event that pays the order is the moment to use it. Nothing
		// else does: without the completion event, a capture only captures.
		// Only while the shop still has that step ticked: a completion step
		// switched off since must not go on completing orders.
		$completion_event = null;
		$waiting_event    = (string) $order->get_meta(Payment_Capture::COMPLETION_WAITING_META, true);

		// A refused capture ends the wait. Some gateways move the order to
		// processing before asking for the money, so the order can look paid
		// all the same, and the next event to come along would otherwise
		// finish an order whose money was never taken.
		if ($waiting_event !== '' && $capture_result !== null && empty($capture_result['success'])) {
			$order->delete_meta_data(Payment_Capture::COMPLETION_WAITING_META);
			$order->add_order_note(sprintf(
				/* translators: %s = completion event */
				__('Økoskabet webhook: betalingen blev ikke hævet, så ordren afsluttes ikke af event "%s", der kom før.', O_TEXTDOMAIN),
				$waiting_event
			));
			$order->save();
			$waiting_event = '';
		}

		$waiting_ticked = in_array($waiting_event, $webhook_events, true);
		if ($triggers_complete) {
			$completion_event = $internal_event;
		} elseif ($waiting_ticked) {
			// Not a completion event, so Step 4 let it through as a capture event.
			$completion_event = $waiting_event;
		}

		if ($completion_event !== null) {
			// A delivery says nothing about an order the shop has already
			// settled. Cancelled, refunded and failed orders are done with,
			// and an order nobody has paid for is not one to call finished:
			// completing it tells the customer their order is on its way and,
			// on a gateway that charges at completion, asks for the money
			// without anything behind it. The parcel can still arrive late in
			// a courier's feed long after a shop cancelled the order, so this
			// is an ordinary Tuesday rather than an edge case.
			$settled = array('cancelled', 'refunded', 'failed', 'trash');
			if (in_array($order->get_status(), $settled, true) || ! $order->is_paid()) {
				if (defined('WP_DEBUG') && WP_DEBUG) {
					error_log(sprintf(
						'Økoskabet webhook: not completing order %s — status "%s", paid: %s',
						$order->get_order_number(),
						$order->get_status(),
						$order->is_paid() ? 'yes' : 'no'
					));
				}

				// Remembered, not acted on: only a capture that actually pays
				// the order puts it to use, and the checks above run again then.
				// Once, however many times the event is retried — unless the
				// shop has since unticked the step that is waiting, which then
				// makes way for the one it ticks instead. Not when no capture
				// can come — no capture step chosen, an offline payment, an
				// order capture will not touch — since the note would promise
				// something that cannot happen.
				if ($triggers_complete && ! $waiting_ticked && ! empty($capture_events)
					&& Payment_Capture::can_capture($order)) {
					$order->update_meta_data(Payment_Capture::COMPLETION_WAITING_META, $internal_event);
					$order->add_order_note(sprintf(
						/* translators: %s = internal event name */
						__('Økoskabet webhook: event "%s" afslutter ordren, men betalingen er ikke hævet endnu. Ordren afsluttes, når betalingen hæves.', O_TEXTDOMAIN),
						$internal_event
					));
					$order->save();
				}
			} else {
				// Cleared before update_status(), which saves it in the same write.
				if ($waiting_event !== '') {
					$order->delete_meta_data(Payment_Capture::COMPLETION_WAITING_META);
				}
				if ($order->get_status() !== 'completed') {
					$note = $triggers_complete
						? sprintf(
							/* translators: %s = internal event name */
							__('Ordre markeret som afsluttet via Økoskabet webhook. Event: %s', O_TEXTDOMAIN),
							$completion_event
						)
						: sprintf(
							/* translators: %1$s = completion event, %2$s = capture event */
							__('Ordre markeret som afsluttet via Økoskabet webhook. Event: %1$s, som kom før betalingen blev hævet ved %2$s.', O_TEXTDOMAIN),
							$completion_event,
							$internal_event
						);
					$order->update_status('completed', $note);
				} elseif ($waiting_event !== '') {
					$order->save();
				}
			}
		}

		return $capture_result;
	}
}
