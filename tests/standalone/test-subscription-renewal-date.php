<?php
/**
 * A subscription renewal is sent with a date: the first order's weekday and
 * shed, on the first coming day the shop's delivery days allow.
 *
 * WooCommerce Subscriptions is not installed here and need not be: the
 * decision is handed the first order and the offered days, and this file
 * stands in for both. Where the days come from — the same endpoints the
 * checkout asks — is covered by tests/wpunit/SubscriptionRenewalDateTest.php.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

if ( ! class_exists( 'WC_Order' ) ) {
	/** Just enough order for the renewal decision: meta, notes, shipping lines. */
	class WC_Order {
		/** @var int */
		private $id;
		/** @var array<string,mixed> */
		public $meta = array();
		/** @var string[] */
		public $notes = array();
		/** @var string[] */
		public $methods;
		/** @var string */
		public $postcode;
		/** @var int */
		public $saves = 0;

		public function __construct( int $id, array $meta = array(), array $methods = array( 'hey_okoskabet_shipping_shed' ), string $postcode = '8620' ) {
			$this->id       = $id;
			$this->meta     = $meta;
			$this->methods  = $methods;
			$this->postcode = $postcode;
		}

		public function get_id() { return $this->id; }
		public function get_order_number() { return (string) $this->id; }
		public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
		public function add_order_note( $note ) { $this->notes[] = $note; }
		public function save() { $this->saves++; return $this->id; }
		public function get_shipping_postcode() { return $this->postcode; }
		public function get_billing_postcode() { return ''; }

		public function get_shipping_methods() {
			return array_map( function ( string $id ) {
				return new class( $id ) {
					private $id;
					public function __construct( string $id ) { $this->id = $id; }
					public function get_method_id() { return $this->id; }
				};
			}, $this->methods );
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/functions/subscription-renewals.php';

/** A Thursday in the past, the way a first order's date is by renewal time. */
const OKO_RENEWAL_FIRST_THURSDAY = '2026-10-01';

/** Today in these tests: Friday 4 December 2026. */
const OKO_RENEWAL_TODAY = '2026-12-04';

/** The subscription's first order: a Thursday, to shed 7. */
function oko_renewal_test_first( array $meta = array() ): WC_Order {
	return new WC_Order( 100, array_merge( array(
		'_billing_okoskabet_delivery_date' => OKO_RENEWAL_FIRST_THURSDAY,
		'_billing_okoskabet_shed_id'       => '7',
	), $meta ) );
}

/** A renewal as WooCommerce Subscriptions makes it: the first order's meta, copied. */
function oko_renewal_test_renewal( array $methods = array( 'hey_okoskabet_shipping_shed' ) ): WC_Order {
	return new WC_Order( 200, array(
		'_billing_okoskabet_delivery_date' => OKO_RENEWAL_FIRST_THURSDAY,
		'_billing_okoskabet_shed_id'       => '7',
	), $methods );
}

/**
 * The days offered: whatever is given, recorded with what was asked for.
 *
 * @param string[]|null $days
 */
function oko_renewal_test_days( ?array $days, ?array &$asked = null ): callable {
	$asked = array();
	return function ( WC_Order $order, string $shed_id ) use ( $days, &$asked ): ?array {
		$asked[] = $shed_id;
		return $days;
	};
}

describe( 'A subscription renewal is given the weekday and shed of its first order' );

it( 'is dated on the first coming offered day on the first order\'s weekday', function () {
	$renewal = oko_renewal_test_renewal();
	// Friday to the next Friday: the Thursday in it is the 10th.
	$days = array( '2026-12-05', '2026-12-08', '2026-12-10', '2026-12-11', '2026-12-17' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( $days, $asked ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array( '7' ), $asked, 'asks for the first order\'s shed' );
	assert_same( 1, count( $renewal->notes ), 'says on the order what it did' );
	assert_contains( '2026-12-10', $renewal->notes[0] );
} );

it( 'the subscription\'s shed as it stands now wins over the first order\'s', function () {
	// Moved from shed 7 to shed 9 after the first order.
	$renewal      = oko_renewal_test_renewal();
	$subscription = new WC_Order( 50, array(
		'_billing_okoskabet_delivery_date' => OKO_RENEWAL_FIRST_THURSDAY,
		'_billing_okoskabet_shed_id'       => '9',
	) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY, $subscription );

	assert_same( array( '9' ), $asked );
	assert_same( '9', $renewal->get_meta( '_billing_okoskabet_shed_id' ) );
} );

it( 'without the subscription, the shed copied onto the renewal wins over the first order\'s', function () {
	// The copy is the subscription's, as it stood when the renewal was made.
	$renewal = oko_renewal_test_renewal();
	$renewal->update_meta_data( '_billing_okoskabet_shed_id', '9' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( array( '9' ), $asked );
} );

it( 'the first order\'s shed is used when the renewal and subscription have none', function () {
	$renewal = oko_renewal_test_renewal();
	$renewal->delete_meta_data( '_billing_okoskabet_shed_id' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( array( '7' ), $asked );
	assert_same( '7', $renewal->get_meta( '_billing_okoskabet_shed_id' ) );
} );

it( 'the subscription\'s changed weekday wins over the first order\'s', function () {
	// First order on a Thursday; the subscription since moved to Tuesdays.
	$renewal      = oko_renewal_test_renewal();
	$subscription = new WC_Order( 50, array(
		'_billing_okoskabet_delivery_date' => '2026-10-06',
		'_billing_okoskabet_shed_id'       => '7',
	) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-08', '2026-12-10' ) ), OKO_RENEWAL_TODAY, $subscription );

	assert_same( '2026-12-08', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_contains( 'Tuesday', $renewal->notes[0] ?? '' );
} );

it( 'a subscription date still to come is not delivered before', function () {
	// Set to deliver from Thursday the 17th: the 10th is too early.
	$renewal      = oko_renewal_test_renewal();
	$subscription = new WC_Order( 50, array(
		'_billing_okoskabet_delivery_date' => '2026-12-17',
		'_billing_okoskabet_shed_id'       => '7',
	) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10', '2026-12-17', '2026-12-24' ) ), OKO_RENEWAL_TODAY, $subscription );

	assert_same( '2026-12-17', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'a renewal moved to home delivery loses the copied shed when no day is found', function () {
	$renewal = oko_renewal_test_renewal( array( 'hey_okoskabet_shipping_home' ) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array() ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( '', $renewal->get_meta( '_billing_okoskabet_shed_id' ), 'or it would be sent to the old shed' );
} );

it( 'a renewal moved to home delivery loses the copied shed when its date is kept', function () {
	$renewal = oko_renewal_test_renewal( array( 'hey_okoskabet_shipping_home' ) );
	$renewal->update_meta_data( '_billing_okoskabet_delivery_date', '2026-12-12' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-12', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( '', $renewal->get_meta( '_billing_okoskabet_shed_id' ) );
	assert_true( $renewal->saves > 0 );
} );

it( 'skips a day the shop does not deliver on, rather than inventing one', function () {
	$renewal = oko_renewal_test_renewal();
	// The shed is closed on the 10th: it is not among the offered days.
	$days = array( '2026-12-08', '2026-12-15', '2026-12-17' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( $days ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-17', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'reads the weekday from the first order, not from the renewal\'s copied date', function () {
	$renewal = oko_renewal_test_renewal();
	// Copied from a subscription whose first order was a Tuesday.
	$renewal->update_meta_data( '_billing_okoskabet_delivery_date', '2026-09-29' );
	$days = array( '2026-12-08', '2026-12-10' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( $days ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ), 'Thursday, as the first order' );
} );

it( 'a renewal moved to home delivery goes home, not to the first order\'s shed', function () {
	// The first order went to shed 7; the subscription has since been moved to
	// home delivery, and the shed came along in the copy.
	$renewal = oko_renewal_test_renewal( array( 'hey_okoskabet_shipping_home' ) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( array( '' ), $asked, 'asks for the address\'s days' );
	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( '', $renewal->get_meta( '_billing_okoskabet_shed_id' ), 'the copied shed is gone, so it is sent home' );
} );

it( 'a home delivery asks for the address\'s days, with no shed', function () {
	$renewal = oko_renewal_test_renewal( array( 'hey_okoskabet_shipping_home' ) );
	$renewal->delete_meta_data( '_billing_okoskabet_shed_id' );
	$first = oko_renewal_test_first( array( '_billing_okoskabet_shed_id' => '' ) );

	oko_date_a_renewal( $renewal, $first, oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( array( '' ), $asked );
	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( '', $renewal->get_meta( '_billing_okoskabet_shed_id' ), 'no shed is written onto a home delivery' );
} );

it( 'never lands on the first order\'s own delivery day', function () {
	// A weekly subscription booked a fortnight ahead renews before the first
	// delivery has happened.
	$first   = oko_renewal_test_first( array( '_billing_okoskabet_delivery_date' => '2026-12-10' ) );
	$renewal = oko_renewal_test_renewal();
	$renewal->update_meta_data( '_billing_okoskabet_delivery_date', '2026-12-10' );

	oko_date_a_renewal( $renewal, $first, oko_renewal_test_days( array( '2026-12-10', '2026-12-17' ) ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-17', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'never picks a day already gone, even if it is offered', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-03', '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'is dated once: a resend does not move the delivery', function () {
	$renewal = oko_renewal_test_renewal();
	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-17' ), $asked ), '2026-12-08' );

	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $asked, 'not even asked' );
	assert_same( 1, count( $renewal->notes ) );
} );

it( 'is dated again when its own date has gone by before it was sent', function () {
	$renewal = oko_renewal_test_renewal();
	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	// The send failed, and the shop retries after the day.
	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-15', '2026-12-17' ) ), '2026-12-14' );

	assert_same( '2026-12-17', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'a mark copied from another order does not count as dated', function () {
	// The next renewal copies the subscription, and with it whatever mark the
	// subscription carries.
	$renewal = oko_renewal_test_renewal();
	$renewal->update_meta_data( OKO_RENEWAL_DATED_FOR_META, '150' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-10', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
} );

it( 'leaves a date set by hand even when the first order cannot be read', function () {
	$renewal = oko_renewal_test_renewal();
	$renewal->update_meta_data( '_billing_okoskabet_delivery_date', '2026-12-12' );

	oko_date_a_renewal( $renewal, null, oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );
	oko_date_a_renewal( $renewal, oko_renewal_test_first( array( '_billing_okoskabet_delivery_date' => '' ) ), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-12', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $renewal->notes );
} );

it( 'leaves a date somebody set on purpose', function () {
	$renewal = oko_renewal_test_renewal();
	$renewal->update_meta_data( '_billing_okoskabet_delivery_date', '2026-12-12' );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( '2026-12-12', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $asked );
	assert_same( array(), $renewal->notes );
} );

describe( 'When no day can be found, the renewal goes without one and the order says why' );

it( 'a shed closed on that weekday', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-08', '2026-12-15' ) ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ), 'the copied date is gone, so it is sent with none' );
	assert_same( 1, count( $renewal->notes ) );
	assert_contains( 'without a delivery date', $renewal->notes[0] );
	assert_contains( 'Thursday', $renewal->notes[0] );
	assert_contains( '7', $renewal->notes[0] );
	assert_true( $renewal->saves > 0, 'the removal is kept' );
} );

it( 'the shed is no longer offered for the address', function () {
	$renewal = oko_renewal_test_renewal();
	$no_such_shed = function () { return false; };

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), $no_such_shed, OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_contains( 'not among the sheds offered', $renewal->notes[0] ?? '' );
} );

it( 'says so once, however often it is sent again', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array() ), OKO_RENEWAL_TODAY );
	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array() ), OKO_RENEWAL_TODAY );

	assert_same( 1, count( $renewal->notes ) );
} );

it( 'no delivery days at all', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array() ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_contains( 'without a delivery date', $renewal->notes[0] ?? '' );
} );

it( 'Økoskabet could not be asked', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( null ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_contains( 'could not be asked', $renewal->notes[0] ?? '' );
} );

it( 'the first order cannot be found', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, null, oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $asked );
	assert_contains( 'first order could not be found', $renewal->notes[0] ?? '' );
} );

it( 'the first order has no date of its own', function () {
	$renewal = oko_renewal_test_renewal();

	oko_date_a_renewal( $renewal, oko_renewal_test_first( array( '_billing_okoskabet_delivery_date' => '' ) ), oko_renewal_test_days( array( '2026-12-10' ) ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_contains( 'has a delivery date to take the weekday from', $renewal->notes[0] ?? '' );
} );

it( 'a collection from the shop is not guessed at', function () {
	$renewal = oko_renewal_test_renewal( array( 'hey_okoskabet_shipping_store_pickup' ) );

	oko_date_a_renewal( $renewal, oko_renewal_test_first(), oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( '', $renewal->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $asked );
	assert_contains( 'collection', $renewal->notes[0] ?? '' );
} );

describe( 'An order that is not a renewal is left as it is' );

it( 'nothing changes, nothing is asked, nothing is noted', function () {
	$order = new WC_Order( 300, array( '_billing_okoskabet_delivery_date' => '2026-10-01' ) );

	oko_date_a_renewal( $order, false, oko_renewal_test_days( array( '2026-12-10' ), $asked ), OKO_RENEWAL_TODAY );

	assert_same( '2026-10-01', $order->get_meta( '_billing_okoskabet_delivery_date' ) );
	assert_same( array(), $asked );
	assert_same( array(), $order->notes );
	assert_same( 0, $order->saves );
} );

it( 'without WooCommerce Subscriptions, no order is a renewal', function () {
	assert_false( function_exists( 'wcs_order_contains_renewal' ), 'this suite runs without it' );
	assert_same( false, oko_subscription_first_order( new WC_Order( 301 ) ) );
} );
