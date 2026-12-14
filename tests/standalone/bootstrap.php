<?php
/**
 * A WordPress-shaped room just big enough for the delivery rules to stand up in.
 *
 * The split-checkout grouping and the delivery-exception matching are ordinary
 * date and set arithmetic. They read the shop's configuration and the products'
 * categories, and that is the whole of their contact with WordPress — so they
 * can be exercised without a database, a WooCommerce install or a web server,
 * and this file is what lets that happen. `php tests/standalone/run.php` and you
 * have an answer in under a second, which is the difference between checking the
 * grouping while you are changing it and checking it at the end of the day.
 *
 * The wpunit suite still covers the parts that genuinely need WordPress — real
 * terms, a real cart, the packaging fee's hook. This is not a replacement for it.
 *
 * Nothing here is loaded by the plugin itself.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

define( 'O_TEXTDOMAIN', 'okoskabet-woocommerce-plugin' );
define( 'O_NAME', 'Økoskabet' );
define( 'ABSPATH', __DIR__ );
define( 'O_VERSION', '9.8.7' );

// ---------------------------------------------------------------------------
// The shop's own state
// ---------------------------------------------------------------------------

/** @var array<string,mixed> Stand-in for the wp_options table. */
$GLOBALS['oko_test_options'] = array();

/** @var array<int,array{name:string,cats:int[],tags:int[]}> Stand-in for the catalogue. */
$GLOBALS['oko_test_products'] = array();

/** @var array<string,mixed> Stand-in for the plugin's settings row. */
$GLOBALS['oko_test_settings'] = array();

/** @var array<int,array{hook:string,callback:mixed}> Every hook the code registers. */
$GLOBALS['oko_test_hooks'] = array();

/**
 * Put a product in the catalogue.
 *
 * @param int      $id
 * @param string   $name
 * @param int[]    $cats
 * @param int[]    $tags
 */
function oko_test_add_product( int $id, string $name, array $cats = array(), array $tags = array() ): void {
	$GLOBALS['oko_test_products'][ $id ] = array( 'name' => $name, 'cats' => $cats, 'tags' => $tags );
}

/** Forget everything between tests, including the classes' own static caches. */
function oko_test_reset(): void {
	$GLOBALS['oko_test_options']  = array();
	$GLOBALS['oko_test_products'] = array();
	$GLOBALS['oko_test_settings'] = array();
	$GLOBALS['oko_test_hooks']    = array();
	$GLOBALS['oko_test_notices']  = array();
	// A month of daily deliveries unless a test says otherwise. Tests about the
	// grouping want the rules to be the only thing narrowing the days; tests
	// about the dates themselves set a sparse, realistic calendar.
	$GLOBALS['oko_test_delivery_days'] = oko_test_days_ahead( 28 );
	// As many normal days ahead as there are deliveries, so a date a test names
	// is an ordinary delivery day unless the test says otherwise. Tests about
	// pre-orders set their own window with oko_test_set_merchant_days().
	oko_test_set_merchant_days( 28 );
	oko_test_set_pre_order( false );
	\okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::purge_rules_cache();
	oko_test_set_cart( array() );
	// A fresh session too. Without this a test that starts a split leaves its
	// state behind, and every test after it runs as though the customer were
	// mid-split — which is both wrong and very hard to read in the output.
	$GLOBALS['oko_test_wc']->session = new Oko_Test_Session();
	// A customer who has got as far as a postcode: the fee is worked out at
	// checkout, where one has been typed. Tests about a basket with no address
	// yet clear it themselves.
	oko_test_set_postcode( '2791' );
	$GLOBALS['oko_test_wp_version'] = '6.9';
	$GLOBALS['oko_test_wc']->version = '';
}

/**
 * The occurrence of a weekday in the week AFTER the next one.
 *
 * Tests about where dates come from use this rather than the next occurrence,
 * and the difference is the whole test: a shop's delivery days are a subset of
 * the days its rules allow, never the same set. Code that builds its own
 * calendar lands on the nearest allowed day, which is usually sooner than any
 * day the van actually comes — and a test whose offered days start at the
 * nearest one cannot tell the two apart.
 */
function oko_test_weekday_next_week( int $weekday ): string {
	return ( new DateTimeImmutable( oko_test_next_weekday( $weekday ), wp_timezone() ) )
		->modify( '+7 days' )
		->format( 'Y-m-d' );
}

/** Today's weekday, 0=Sun..6=Sat. */
function oko_test_today_weekday(): int {
	return (int) ( new DateTimeImmutable( 'today', wp_timezone() ) )->format( 'w' );
}

/** Every date from today up to N days out. */
function oko_test_days_ahead( int $count ): array {
	$days = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$days[] = oko_test_date( $i );
	}
	return $days;
}

// ---------------------------------------------------------------------------
// WordPress
// ---------------------------------------------------------------------------

function __( $text, $domain = null ) { return $text; }
function _e( $text, $domain = null ) { echo $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_attr__( $text, $domain = null ) { return $text; }
function esc_html_e( $text, $domain = null ) { echo $text; }
function esc_attr_e( $text, $domain = null ) { echo $text; }
function esc_html( $text ) { return $text; }
function esc_attr( $text ) { return $text; }
function esc_url( $url ) { return $url; }
function esc_textarea( $text ) { return $text; }
function _n( $single, $plural, $number, $domain = null ) { return $number === 1 ? $single : $plural; }
function wp_kses( $string, $allowed ) { return $string; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function sanitize_textarea_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function absint( $n ) { return abs( (int) $n ); }
function wp_rand( $min = 0, $max = 0 ) { return random_int( $min, $max ?: PHP_INT_MAX ); }
function wp_unslash( $value ) { return $value; }
function is_admin() { return false; }
function current_user_can( $cap ) { return true; }
function checked( $a, $b = true, $echo = true ) { return ''; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function wp_create_nonce( $action ) { return 'nonce'; }

/** What get_bloginfo('version') answers: `$GLOBALS['oko_test_wp_version']`, reset per test. */
function get_bloginfo( $show = '', $filter = 'raw' ) { return $show === 'version' ? $GLOBALS['oko_test_wp_version'] : ''; }

/** WordPress own date formatter, so headings format as they do live. */
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$dt = new DateTimeImmutable( "@" . (int) $timestamp );
	return $dt->setTimezone( $timezone instanceof DateTimeZone ? $timezone : wp_timezone() )->format( $format );
}

function wp_timezone(): DateTimeZone {
	return new DateTimeZone( 'Europe/Copenhagen' );
}

function get_option( $name, $default = false ) {
	return $GLOBALS['oko_test_options'][ $name ] ?? $default;
}

function update_option( $name, $value ) {
	$GLOBALS['oko_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['oko_test_options'][ $name ] );
	return true;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['oko_test_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['oko_test_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
	return true;
}

function apply_filters( $hook, $value ) { return $value; }
function do_action( $hook ) {}

function wp_get_post_terms( $post_id, $taxonomy, $args = array() ) {
	$product = $GLOBALS['oko_test_products'][ (int) $post_id ] ?? null;
	if ( $product === null ) {
		return array();
	}
	return $taxonomy === 'product_cat' ? $product['cats'] : $product['tags'];
}

function get_post( $id ) {
	$product = $GLOBALS['oko_test_products'][ (int) $id ] ?? null;
	return $product === null ? null : (object) array( 'post_title' => $product['name'], 'post_type' => 'product', 'post_status' => 'publish' );
}

// ---------------------------------------------------------------------------
// WooCommerce
// ---------------------------------------------------------------------------

/** @var array<int,string> Customer-facing notices raised during a test. */
$GLOBALS['oko_test_notices'] = array();

function wc_add_notice( $message, $type = 'success' ) {
	$GLOBALS['oko_test_notices'][] = $message;
}

function wc_get_checkout_url() { return 'https://example.test/kassen'; }
function wc_get_cart_url() { return 'https://example.test/kurv'; }
function wc_get_page_permalink( $page ) { return 'https://example.test/' . $page; }
function wc_get_price_decimals() { return 2; }

function wc_get_product( $id ) {
	$product = $GLOBALS['oko_test_products'][ (int) $id ] ?? null;
	if ( $product === null ) {
		return null;
	}
	return new class( $product['name'] ) {
		private $name;
		public function __construct( string $name ) { $this->name = $name; }
		public function get_name() { return $this->name; }
	};
}

/** The plugin's own settings accessor. */
function o_get_settings() {
	return $GLOBALS['oko_test_settings'];
}

/**
 * The merchant record. The exceptions only ever read the normal number of days
 * ahead from it — the window the checkout asks Økoskabet for, and the line
 * between an ordinary delivery day and a pre-order.
 */
function o_get_merchant( ?string $id = null ) {
	return array(
		'id'                     => 'default',
		'maximum_days_in_future' => max( 1, (int) ( $GLOBALS['oko_test_settings']['_maximum_days_in_future'] ?? 3 ) ),
	);
}

/** The shop's name, as the checkout's texts give it. */
function oko_shop_name(): string {
	return 'Testbutikken';
}

/** Set the shop's normal number of delivery days ahead. */
function oko_test_set_merchant_days( int $days ): void {
	$GLOBALS['oko_test_settings']['_maximum_days_in_future'] = $days;
}

/** A cart that answers the handful of questions the code under test asks it. */
class Oko_Test_Cart {

	/** @var array<string,array> */
	public $contents;

	/** @var string[] Keys removed through remove_cart_item(). */
	public $removed = array();

	public function __construct( array $contents = array() ) {
		$this->contents = $contents;
	}

	public function is_empty() { return empty( $this->contents ); }
	public function get_cart() { return $this->contents; }
	public function get_cart_contents_count() { return count( $this->contents ); }
	public function get_applied_coupons() { return array(); }
	public function calculate_totals() {}
	public function get_cart_for_session() { return $this->contents; }

	public function remove_cart_item( $key ) {
		if ( isset( $this->contents[ $key ] ) ) {
			$this->removed[] = $key;
			unset( $this->contents[ $key ] );
		}
		return true;
	}

	public function empty_cart( $clear_persistent = true ) {
		$this->contents = array();
	}

	/** Enough of WooCommerce's signature for the split to rebuild a cart. */
	public function add_to_cart( $product_id, $quantity = 1, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		$key = md5( $product_id . '|' . $variation_id . '|' . wp_json_encode( $variation ) );
		$this->contents[ $key ] = array_merge(
			array(
				'key'          => $key,
				'product_id'   => (int) $product_id,
				'quantity'     => (int) $quantity,
				'variation_id' => (int) $variation_id,
				'variation'    => (array) $variation,
				'line_total'   => 0.0,
				'line_tax'     => 0.0,
			),
			(array) $cart_item_data
		);
		return $key;
	}
}

/**
 * What an AJAX handler answered with. The real ones end the request; here we
 * unwind to the test with the payload, which is the same thing said politely.
 */
class Oko_Test_Json_Response extends Exception {

	/** @var bool */
	public $success;

	/** @var array */
	public $payload;

	public function __construct( bool $success, array $payload ) {
		parent::__construct( $success ? 'success' : 'error' );
		$this->success = $success;
		$this->payload = $payload;
	}
}

function check_ajax_referer( $action, $field = false, $die = true ) { return true; }
function wc_load_cart() {}

function wp_send_json_success( $data = array() ) {
	throw new Oko_Test_Json_Response( true, (array) $data );
}

function wp_send_json_error( $data = array() ) {
	throw new Oko_Test_Json_Response( false, (array) $data );
}

/** A session that remembers what it is given, like the real one. */
class Oko_Test_Session {

	/** @var array<string,mixed> */
	private $data = array();

	public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
	public function set( $key, $value ) { $this->data[ $key ] = $value; }
	public function __unset( $key ) { unset( $this->data[ $key ] ); }
	public function save_data() {}
	public function has_session() { return true; }
	public function get_customer_id() { return 'test-customer'; }
	public function set_customer_session_cookie( $set ) {}
}

class Oko_Test_WooCommerce {
	public $cart;
	public $session;
	/** @var string WooCommerce's version; empty, as if it could not say, unless a test sets one. */
	public $version = '';
}

/** Just enough customer for the code that reads a postcode off one. */
class Oko_Test_Customer {

	/** @var string */
	public $postcode = '';

	public function get_shipping_postcode() { return $this->postcode; }
	public function get_billing_postcode() { return $this->postcode; }
}

$GLOBALS['oko_test_wc']           = new Oko_Test_WooCommerce();
$GLOBALS['oko_test_wc']->cart     = new Oko_Test_Cart();
$GLOBALS['oko_test_wc']->session  = new Oko_Test_Session();
$GLOBALS['oko_test_wc']->customer = new Oko_Test_Customer();

/** The postcode the customer has typed, or '' for none yet. */
function oko_test_set_postcode( string $postcode ): void {
	$GLOBALS['oko_test_wc']->customer->postcode = $postcode;
}

/**
 * Økoskabet's delivery-day endpoint, as the server-side callers reach it.
 *
 * The raw days the shop drives on, before any rule narrows them — which is
 * what the real one returns, and what a horizon counted in delivery days has
 * to be counted from. `null` is "could not be asked".
 */
function oko_home_delivery_dates( string $postcode, array $product_ids, ?bool $pre_order = null ): ?array {
	if ( $postcode === '' ) {
		return null;
	}

	return $GLOBALS['oko_test_delivery_days'];
}

function WC() {
	return $GLOBALS['oko_test_wc'];
}

/**
 * Put a cart together from a list of [cart_item_key, product_id] pairs.
 *
 * @param array<string,int> $items key => product id
 */
function oko_test_set_cart( array $items ): void {
	$contents = array();
	foreach ( $items as $key => $product_id ) {
		$contents[ $key ] = array(
			'key'          => $key,
			'product_id'   => (int) $product_id,
			'quantity'     => 1,
			'variation_id' => 0,
			'variation'    => array(),
			'line_total'   => 0.0,
			'line_tax'     => 0.0,
		);
	}
	$GLOBALS['oko_test_wc']->cart = new Oko_Test_Cart( $contents );
}

// ---------------------------------------------------------------------------
// The code under test
// ---------------------------------------------------------------------------

require_once dirname( __DIR__, 2 ) . '/engine/Base.php';
require_once dirname( __DIR__, 2 ) . '/integrations/Delivery_Exceptions.php';
require_once dirname( __DIR__, 2 ) . '/integrations/Split_Checkout.php';
// Only the gateway table is exercised here; the capture calls themselves need
// a live gateway and belong to the wpunit suite.
require_once dirname( __DIR__, 2 ) . '/integrations/Payment_Capture.php';

/**
 * The days the shop drives on, as Økoskabet would answer for this address.
 *
 * Null stands for "Økoskabet could not be asked" — no postcode yet, or the API
 * unreachable. That is a different answer from "no days", and the banner has to
 * treat it differently.
 *
 * @var string[]|null
 */
$GLOBALS['oko_test_delivery_days'] = array();

/** Say which days the shop delivers on, or null for "cannot be asked". */
function oko_test_set_delivery_days( ?array $days ): void {
	$GLOBALS['oko_test_delivery_days'] = $days;
}

/** The days the source was told to offer, for tests that check against them. */
function oko_test_delivery_days(): ?array {
	return $GLOBALS['oko_test_delivery_days'];
}

/**
 * Split checkout with Økoskabet's delivery-day endpoint stood in for.
 *
 * The stand-in does what the real endpoint does, in the same order: Økoskabet
 * names the days it drives on, and the merchant's exception rules narrow that
 * list. What it will not do — and this is the whole point of it — is invent a
 * day the shop does not deliver on, so a test can hold every date the banner
 * shows against the days that were actually offered.
 */
class Oko_Test_Split_Checkout extends \okoskabet_woocommerce_plugin\Integrations\Split_Checkout {

	/** @var string[] Every product+mode the source was asked about. */
	public $asked = array();

	protected function delivery_days_for_product( int $product_id, bool $pre_order = false ): ?array {
		return $this->delivery_days_for_cart( array( $product_id ), $pre_order );
	}

	protected function delivery_days_for_cart( array $product_ids, bool $pre_order = false ): ?array {
		$product_ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );
		sort( $product_ids );

		$this->asked[] = implode( ',', $product_ids ) . '|' . ( $pre_order ? 'pre' : 'normal' );

		$days = $GLOBALS['oko_test_delivery_days'];
		if ( $days === null ) {
			return null;
		}

		return ( new \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions() )
			->filter_dates_for_cart( $days, $product_ids, $pre_order );
	}

	/**
	 * Move a line the way the AJAX endpoint does, without the HTTP request:
	 * the endpoint itself only checks the nonce and answers in JSON.
	 */
	public function ajax_move_split_item_for_test( string $key, string $target ): void {
		$moves         = (array) $GLOBALS['oko_test_wc']->session->get( 'oko_split_moves', array() );
		$moves[ $key ] = $target;
		$GLOBALS['oko_test_wc']->session->set( 'oko_split_moves', $moves );
	}

	/** The banner's own wording for a group, which is otherwise internal. */
	public function heading_for( array $group, int $number ): string {
		return $this->group_heading( $group, $number );
	}
}

/** What the banner would call this group. */
function oko_split_heading( array $group, int $number ): string {
	return ( new Oko_Test_Split_Checkout() )->heading_for( $group, $number );
}

/** The banner's own HTML, as the customer would be served it. */
function oko_split_render_banner(): string {
	ob_start();
	( new Oko_Test_Split_Checkout() )->maybe_render_banner();

	return (string) ob_get_clean();
}

/**
 * The customer asking for a pre-order on this page: they pressed the button and
 * the page reloaded carrying `oko_pre_order`.
 */
function oko_test_set_pre_order( bool $on ): void {
	unset( $_POST['billing_okoskabet_pre_order'], $_GET['oko_pre_order'], $_COOKIE['okoskabet_pre_order'] );
	if ( $on ) {
		$_GET['oko_pre_order'] = '1';
	}
}

/**
 * A pre-order left over from an earlier visit: the cookie is still set, and
 * nothing on this page asks for one.
 */
function oko_test_set_stale_pre_order_cookie(): void {
	unset( $_POST['billing_okoskabet_pre_order'], $_GET['oko_pre_order'] );
	$_COOKIE['okoskabet_pre_order'] = '1';
}

/**
 * The rule itself, kept here rather than stubbed away.
 *
 * What this decides IS which signals count, so a stub that simply answered a
 * boolean would test nothing — and it was exactly such a stub that let the
 * stale-cookie bug through the tests and onto Gaardmester's staging. It stays
 * in step with functions.php by being the same few lines.
 */
function oko_pre_order_checkout_requested(): bool {
	if ( isset( $_POST['billing_okoskabet_pre_order'] ) ) {
		$wanted = (string) $_POST['billing_okoskabet_pre_order'] === '1';
	} elseif ( isset( $_GET['oko_pre_order'] ) ) {
		$wanted = (string) $_GET['oko_pre_order'] === '1';
	} else {
		$wanted = false;
	}

	return $wanted && oko_cart_can_pre_order();
}

function oko_is_pre_order_checkout(): bool {
	return isset( $_POST['billing_okoskabet_pre_order'] )
		&& (string) $_POST['billing_okoskabet_pre_order'] === '1';
}

/** Whether anything in the basket could be pre-ordered at all. */
function oko_cart_can_pre_order(): bool {
	if ( ! WC()->cart ) {
		return false;
	}
	$product_ids = array();
	foreach ( WC()->cart->get_cart() as $item ) {
		$pid = (int) ( $item['product_id'] ?? 0 );
		if ( $pid > 0 ) {
			$product_ids[] = $pid;
		}
	}

	if ( ! \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::cart_has_pre_order_days( $product_ids ) ) {
		return false;
	}
	if ( \okoskabet_woocommerce_plugin\Integrations\Split_Checkout::is_feature_enabled() ) {
		return true;
	}

	// The real one also asks Økoskabet for a home delivery's pre-order days;
	// that half needs the REST route and is covered in wpunit, not here.
	return ! \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::cart_has_goods_that_cannot_wait( $product_ids );
}

function oko_checkout_url_for_mode( bool $pre_order ): string {
	return 'https://example.test/kassen' . ( $pre_order ? '?oko_pre_order=1' : '' );
}

// ---------------------------------------------------------------------------
// A test runner, as small as it can be and still say what broke
// ---------------------------------------------------------------------------

$GLOBALS['oko_test_passed'] = 0;
$GLOBALS['oko_test_failed'] = array();
$GLOBALS['oko_test_current'] = '';

function it( string $description, callable $body ): void {
	oko_test_reset();
	$GLOBALS['oko_test_current'] = $description;
	try {
		$body();
		$GLOBALS['oko_test_passed']++;
		echo "  ok   $description\n";
	} catch ( Throwable $e ) {
		$GLOBALS['oko_test_failed'][] = array( 'name' => $description, 'why' => $e->getMessage() );
		echo "  FAIL $description\n       " . $e->getMessage() . "\n";
	}
}

function describe( string $heading ): void {
	echo "\n$heading\n";
}

function fail( string $why ): void {
	throw new RuntimeException( $why );
}

function assert_same( $expected, $actual, string $what = '' ): void {
	if ( $expected !== $actual ) {
		fail( sprintf(
			'%sexpected %s, got %s',
			$what === '' ? '' : $what . ': ',
			var_export( $expected, true ),
			var_export( $actual, true )
		) );
	}
}

function assert_true( $actual, string $what = '' ): void {
	if ( $actual !== true ) {
		fail( ( $what === '' ? '' : $what . ': ' ) . 'expected true, got ' . var_export( $actual, true ) );
	}
}

function assert_false( $actual, string $what = '' ): void {
	if ( $actual !== false ) {
		fail( ( $what === '' ? '' : $what . ': ' ) . 'expected false, got ' . var_export( $actual, true ) );
	}
}

function assert_contains( string $needle, string $haystack, string $what = '' ): void {
	if ( strpos( $haystack, $needle ) === false ) {
		fail( sprintf(
			'%sexpected to find "%s" in "%s"',
			$what === '' ? '' : $what . ': ',
			$needle,
			$haystack
		) );
	}
}

function oko_test_summary(): int {
	$failed = $GLOBALS['oko_test_failed'];
	echo "\n";
	if ( empty( $failed ) ) {
		printf( "%d passed.\n", $GLOBALS['oko_test_passed'] );
		return 0;
	}
	printf( "%d passed, %d FAILED:\n", $GLOBALS['oko_test_passed'], count( $failed ) );
	foreach ( $failed as $failure ) {
		printf( "  - %s\n    %s\n", $failure['name'], $failure['why'] );
	}
	return 1;
}

// ---------------------------------------------------------------------------
// Shorthands for building a shop
// ---------------------------------------------------------------------------

/** Write the delivery-exceptions configuration and drop the caches. */
function oko_test_set_exceptions( array $config ): void {
	update_option( \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::OPTION_KEY, $config );
	\okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::purge_rules_cache();
}

/** Write the plugin settings row. */
function oko_test_set_settings( array $settings ): void {
	$GLOBALS['oko_test_settings'] = $settings;
}

/** A Y-m-d date this many days from today, in the shop's timezone. */
function oko_test_date( int $days_from_today ): string {
	$dt = new DateTimeImmutable( 'today', wp_timezone() );
	return $dt->modify( sprintf( '%+d days', $days_from_today ) )->format( 'Y-m-d' );
}

/** The next date on or after today that falls on the given weekday (0=Sun). */
function oko_test_next_weekday( int $weekday ): string {
	$dt = new DateTimeImmutable( 'today', wp_timezone() );
	for ( $i = 0; $i < 14; $i++ ) {
		if ( (int) $dt->format( 'w' ) === $weekday ) {
			return $dt->format( 'Y-m-d' );
		}
		$dt = $dt->modify( '+1 day' );
	}
	return $dt->format( 'Y-m-d' );
}

/**
 * The first date at least this many days from today that falls on the given
 * weekday (0=Sun).
 *
 * For a far-off day in a shop that also has weekday rules. "Today plus 80" is
 * a different weekday every day the suite runs, so once a week it lands on the
 * day a weekday rule allows, and the test quietly runs a different basket from
 * the one it describes. Pinning the weekday makes the fixture say the same
 * thing on every day of the week.
 */
function oko_test_date_on_weekday( int $days_from_today, int $weekday ): string {
	$dt = new DateTimeImmutable( oko_test_date( $days_from_today ), wp_timezone() );
	while ( (int) $dt->format( 'w' ) !== $weekday ) {
		$dt = $dt->modify( '+1 day' );
	}
	return $dt->format( 'Y-m-d' );
}
