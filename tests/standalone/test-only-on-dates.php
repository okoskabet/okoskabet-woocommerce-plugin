<?php
/**
 * "Delivery only on a specific day", and where that day is shown.
 *
 * The section pins its products to one date and to no other. Whether the
 * customer meets that date in the normal checkout or behind the pre-order
 * button is not something the shop ticks: a date further ahead than the normal
 * number of delivery days is a pre-order, a nearer one is simply the only day
 * on offer. The rule restricts either way, which is what the section heading
 * has always promised.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

use okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions;

const OKO_ONLY_CAT_XMAS  = 31;
const OKO_ONLY_CAT_FRESH = 32;

const OKO_ONLY_PRODUCT_BOX  = 301;
const OKO_ONLY_PRODUCT_MILK = 302;

/** A Christmas box and an everyday product to stand beside it. */
function oko_only_catalogue(): void {
	oko_test_add_product( OKO_ONLY_PRODUCT_BOX, 'Julekasse', array( OKO_ONLY_CAT_XMAS ) );
	oko_test_add_product( OKO_ONLY_PRODUCT_MILK, 'Mælk', array( OKO_ONLY_CAT_FRESH ) );
}

/**
 * One only-on rule for the Christmas box.
 *
 * @param string $date  The single date the box may be delivered on.
 * @param bool   $extend Write the retired per-row tick into the stored config,
 *                       the way a shop that saved this rule before would have.
 */
function oko_only_rule( string $date, bool $extend = false ): void {
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array(
				'label'      => 'Julelevering',
				'date'       => $date,
				'enabled'    => true,
				'extend'     => $extend,
				'flip'       => false,
				'categories' => array( OKO_ONLY_CAT_XMAS ),
				'tags'       => array(),
			),
		),
	) );
}

/** The dates a cart is offered, normally or behind the pre-order button. */
function oko_only_dates( array $product_ids, bool $pre_order ): array {
	return ( new Delivery_Exceptions() )->filter_dates_for_cart(
		oko_test_days_ahead( 40 ),
		$product_ids,
		$pre_order
	);
}

it( 'offers a near date as the only ordinary delivery day', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$day = oko_test_date( 3 );
	oko_only_rule( $day );

	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'that day and no other' );
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'nothing to pre-order' );
	assert_false(
		Delivery_Exceptions::cart_has_pre_order_days( array( OKO_ONLY_PRODUCT_BOX ) ),
		'so no pre-order button'
	);
} );

it( 'keeps a far-off date out of the normal checkout and behind the button', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$day = oko_test_date( 30 );
	oko_only_rule( $day );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'no ordinary day fits' );
	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'the pre-order day' );
	assert_true(
		Delivery_Exceptions::cart_has_pre_order_days( array( OKO_ONLY_PRODUCT_BOX ) ),
		'so the button is there to press'
	);
} );

it( 'never lets the products travel on another day, however wide the window', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$day = oko_test_date( 30 );
	// The section's own display override used to be how a far date was made
	// reachable at all. It must not turn the rule back into "this day too".
	oko_test_set_exceptions( array(
		'only_on_enabled'     => true,
		'only_on_limit_mode'  => 'special',
		'only_on_limit_value' => 100,
		'only_on'             => array(
			array( 'label' => 'Jul', 'date' => $day, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'still no ordinary day' );
	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'still the one day' );
} );

it( 'reads a rule saved with the retired tick as the restriction it always said it was', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$day = oko_test_date( 30 );
	oko_only_rule( $day, true );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'the tick no longer opens the normal days' );
	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'and the day is a pre-order' );
} );

it( 'leaves a basket of box and milk with no day they share', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_only_rule( oko_test_date( 30 ) );

	// This is what puts the split offer in front of the customer: the milk
	// cannot wait for the box's date, and the box cannot come sooner.
	$cart = array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK );
	assert_same( array(), oko_only_dates( $cart, false ), 'nothing ordinary suits both' );
	assert_same( array( oko_test_date( 30 ) ), oko_only_dates( $cart, true ), 'and pre-ordering is the box\'s day' );

	// The milk on its own is untouched by a rule that never mentions it.
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), false ) ) > 1, 'milk keeps its days' );
} );

it( 'turns around with the flip tick, which is the only tick left on a row', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$day = oko_test_date( 3 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array( 'label' => 'Alt andet end jul', 'date' => $day, 'enabled' => true, 'flip' => true, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), false ), 'the milk is the one pinned' );
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ) ) > 1, 'and the box is left alone' );
} );

it( 'follows the shop display window when the shop has set one', function () {
	oko_only_catalogue();
	// A merchant window of 3 days would call day 10 a pre-order; the shop's own
	// display setting of 14 days says it is an ordinary delivery day.
	oko_test_set_merchant_days( 3 );
	$day = oko_test_date( 10 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'display_mode'    => 'window',
		'display_value'   => 14,
		'only_on'         => array(
			array( 'label' => 'Jul', 'date' => $day, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_same( array( $day ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'inside the window, so ordinary' );
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'and nothing to pre-order' );
} );

it( 'knows a basket that can only be pre-ordered from one that cannot', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_only_rule( oko_test_date( 30 ) );

	assert_true(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ),
		'the box alone has no ordinary day'
	);
	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK ) ),
		'with the milk along, an ordinary order is still on the table — that is a split, not a pre-order'
	);
	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_MILK ) ),
		'and a product no rule mentions is never pre-order-only'
	);
} );

it( 'calls a basket pinned to a near date an ordinary one', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_only_rule( oko_test_date( 3 ) );

	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ),
		'the day is inside the normal window, so it is simply the only day'
	);
} );

it( 'calls a basket held by a window a pre-order-only one as well', function () {
	// The checkout hides the ordinary button when there is no ordinary order
	// to be had, because a button that leads to an empty date list is worse
	// than no button. That reckoning read the single dates only, so a product
	// held by a from/until window looked ordinary: the button stayed, and
	// pressing it answered "no delivery days available, contact the shop".
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Juleand', 'from' => oko_test_date( 30 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_true(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ),
		'the window opens past the ordinary days, so there is no ordinary order'
	);
	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK ) ),
		'with the milk along, an ordinary order is still on the table — that is a split'
	);

	// A window that is already open is simply a restriction on the ordinary
	// days, not a pre-order.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Juleand', 'from' => oko_test_date( 2 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ),
		'the window is already open, so the box has ordinary days'
	);

	// And "on top of the normal days" restricts nothing, however far out.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Juleand', 'from' => oko_test_date( 30 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'pre_order_mode' => 'extend', 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	assert_false(
		Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ),
		'an extending window pins nothing'
	);
} );

it( 'never offers a pre-order day to goods the shop will not hold', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$december = oko_test_date( 30 );
	oko_test_set_exceptions( array(
		'only_on_enabled'         => true,
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'only_on'                 => array(
			array( 'label' => 'Jul', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );

	// The box on its own pre-orders as before.
	assert_same( array( $december ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'the box is held' );

	// With the milk along, there is no day the basket shares as a pre-order —
	// which is what hands the customer the split instead of quietly sending
	// fresh milk out in December.
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK ), true ), 'not with the milk' );
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), true ), 'and the milk alone has nothing to pre-order' );

	// Ordinary delivery is untouched: this says nothing about today.
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), false ) ) > 1, 'the milk still travels now' );
} );

it( 'keeps goods the shop will not hold out of a from/until window too', function () {
	// "Kan ikke forudbestilles" is one list for the whole shop, not a setting
	// on each rule: the cut sits before the pre-order days are worked out, so
	// it catches every rule type. The single-date rule is covered above; this
	// is the same thing for a window in the new pre-order mode, which is what
	// Gaardmester sells the Christmas duck from.
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$from  = oko_test_date( 20 );
	$until = oko_test_date( 60 );
	oko_test_set_exceptions( array(
		'from_until_enabled'      => true,
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'from_until'              => array(
			array( 'label' => 'Jul', 'from' => $from, 'until' => $until, 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ) ) > 1, 'the box is held' );
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), true ), 'the milk waits for nothing' );

	// And one of them in the basket is enough: no day the whole of it shares,
	// which is what hands the customer the split instead of quietly sending
	// fresh milk out in December.
	assert_same(
		array(),
		oko_only_dates( array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK ), true ),
		'nor does a basket holding it'
	);
} );

it( 'shuts the whole shop when a pre-order window is set to every product', function () {
	// The trap in the mode picker. "Can be pre-ordered in the period" also
	// RESTRICTS what it covers, so on every product it closes the ordinary
	// checkout until the window opens — including the goods that can never
	// be pre-ordered, which are then left unbuyable. Only the old "on top of
	// the normal days" is harmless with every product.
	//
	// Written down because the setting reads like it only adds something.
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_test_set_exceptions( array(
		'from_until_enabled'      => true,
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'from_until'              => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 20 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), false ), 'the milk has no ordinary day left' );

	// On top of the normal days, the same window leaves it alone.
	oko_test_set_exceptions( array(
		'from_until_enabled'      => true,
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'from_until'              => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 20 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'pre_order_mode' => 'extend', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), false ) ) > 1, 'and this one still travels now' );
} );

it( 'leaves the pre-order alone when the shop has listed nothing', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_only_rule( oko_test_date( 30 ) );

	assert_same( array( oko_test_date( 30 ) ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'unchanged' );
} );

it( 'opens a from/until window to the whole catalogue when the shop says so', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	$from  = oko_test_date( 20 );
	$until = oko_test_date( 60 );
	oko_test_set_exceptions( array(
		'from_until_enabled'      => true,
		// Everything can be pre-ordered in the window; the milk is named once
		// as something the shop will not hold, and that is the only exception.
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'from_until'              => array(
			array( 'label' => 'Jul', 'from' => $from, 'until' => $until, 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	// A product no rule names by category or tag still gets the window.
	$pre = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true );
	assert_true( count( $pre ) > 1, 'the box can be pre-ordered' );
	assert_same( $from, $pre[0], 'from the first day of the window' );

	// And it still travels the ordinary way, so the checkout has both buttons.
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ) ) > 1, 'and it can also come now' );

	// The listed goods are still out of it.
	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_MILK ), true ), 'the milk waits for nothing' );
} );

it( 'keeps the near days of a long pre-order window ordinary, fee and all', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	// A shop that opens pre-ordering from today until Christmas. The far days
	// are pre-orders. Next week is still next week: the customer meets it in
	// the ordinary checkout, and what they pay there is the packaging fee.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 0 ), 'until' => oko_test_date( 40 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	$near = oko_test_date( 2 );
	$far  = oko_test_date( 30 );

	assert_true(
		in_array( $near, oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), true ),
		'day two is an ordinary delivery day'
	);
	assert_false(
		Delivery_Exceptions::date_is_pre_order( $near, array( OKO_ONLY_PRODUCT_BOX ) ),
		'so it owes the packaging fee, not the pre-order fee'
	);
	assert_false(
		in_array( $near, oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), true ),
		'and the pre-order list does not repeat it'
	);

	assert_true(
		in_array( $far, oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), true ),
		'the far day is still behind the button'
	);
	assert_true(
		Delivery_Exceptions::date_is_pre_order( $far, array( OKO_ONLY_PRODUCT_BOX ) ),
		'which is where the pre-order fee belongs'
	);
} );

it( 'counts the normal days off the days the shop drives, not off the account window', function () {
	oko_only_catalogue();
	// The checkout shows the first two delivery days. The account window is 14
	// days — the number the fee fell back on when nobody handed it a list of
	// days, which made day +3 to +14 ordinary for the fee and pre-order for
	// the list the customer was looking at.
	oko_test_set_merchant_days( 14 );
	oko_test_set_delivery_days( array(
		oko_test_date( 1 ),
		oko_test_date( 2 ),
		oko_test_date( 3 ),
		oko_test_date( 5 ),
		oko_test_date( 14 ),
		oko_test_date( 20 ),
	) );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'count',
		'display_value'      => 2,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 0 ), 'until' => oko_test_date( 40 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	foreach ( array( 1, 2 ) as $offset ) {
		assert_false(
			Delivery_Exceptions::date_is_pre_order( oko_test_date( $offset ), array( OKO_ONLY_PRODUCT_BOX ) ),
			"day +$offset is one of the two the checkout shows, so it owes the packaging fee"
		);
	}

	foreach ( array( 3, 5, 14, 20 ) as $offset ) {
		assert_true(
			Delivery_Exceptions::date_is_pre_order( oko_test_date( $offset ), array( OKO_ONLY_PRODUCT_BOX ) ),
			"day +$offset is only behind the pre-order button, so it owes the pre-order fee"
		);
	}
} );

it( 'charges the pre-order fee rather than lose it when the days cannot be counted', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 14 );
	oko_test_set_delivery_days( array( oko_test_date( 1 ), oko_test_date( 3 ), oko_test_date( 20 ) ) );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'count',
		'display_value'      => 2,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 0 ), 'until' => oko_test_date( 40 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	// No address yet, so Økoskabet cannot be asked which days it drives, and a
	// window counted in delivery days has nothing to count. The rule is then
	// left as the shop wrote it: the shop keeps the charge, and the cost is
	// that a near day inside the window is charged as a pre-order too. Losing
	// the fee silently is the worse of the two.
	oko_test_set_postcode( '' );

	assert_true(
		Delivery_Exceptions::date_is_pre_order( oko_test_date( 20 ), array( OKO_ONLY_PRODUCT_BOX ) ),
		'the far day still owes the pre-order fee'
	);
	assert_true(
		Delivery_Exceptions::date_is_pre_order( oko_test_date( 1 ), array( OKO_ONLY_PRODUCT_BOX ) ),
		'and so does a near one, because nothing here can tell them apart'
	);
} );

it( 'keeps a pre-order window out of the ordinary checkout until it comes within reach', function () {
	oko_only_catalogue();
	// Fourteen ordinary days, and a window that opens three weeks out. The
	// shop sells the goose today, delivers it in the window, and never before.
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'window',
		'display_value'      => 14,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => oko_test_date( 35 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	$normale = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false );
	$pre     = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true );

	assert_same( array(), $normale, 'today it cannot be had as an ordinary delivery at all' );
	assert_true( in_array( oko_test_date( 21 ), $pre, true ), 'the first day of the window is behind the button' );
	assert_true( in_array( oko_test_date( 35 ), $pre, true ), 'and so is the last' );
	assert_false( in_array( oko_test_date( 5 ), $pre, true ), 'a day before the window is nobody\'s business' );
} );

it( 'hands the window over to the ordinary checkout as the weeks pass', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 14 );
	// Same rule, except the window has now come within the fourteen days —
	// which is what happens by itself as the calendar moves. From here the
	// near days are an ordinary delivery, because by now that is what they are.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'window',
		'display_value'      => 14,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 3 ), 'until' => oko_test_date( 35 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	$normale = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false );
	$pre     = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true );

	assert_true( in_array( oko_test_date( 5 ), $normale, true ), 'a day inside both the window and the fourteen is ordinary' );
	assert_false( in_array( oko_test_date( 1 ), $normale, true ), 'a day before the window is still refused' );
	assert_true( in_array( oko_test_date( 35 ), $pre, true ), 'and the far end is still behind the button' );
} );

it( 'still offers the days when the window has no end date', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 14 );
	// The setting invites it: "Slut-dato er valgfri — undlad den hvis produktet
	// skal kunne leveres ubegrænset efter start-datoen." Without an end date
	// the window has no last day to pre-order up to, but it still takes the
	// ordinary days away — and a product with neither list is one nobody can
	// buy and nobody is told why.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'window',
		'display_value'      => 14,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => '', 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), 'still nothing in the ordinary checkout' );
	assert_true(
		in_array( oko_test_date( 21 ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), true ),
		'but the day the window opens can be pre-ordered'
	);
} );

it( 'never lets the same day be both an ordinary delivery and a pre-order', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 14 );
	// A display limit counted in DELIVERY days, not calendar days. It slices
	// the first fourteen dates off a list that the window has already narrowed
	// to November — so without a cut they would be offered in the ordinary
	// checkout and charged the pre-order fee at the same time.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'count',
		'display_value'      => 14,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => oko_test_date( 35 ), 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	$normale = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false );
	$pre     = oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true );

	assert_same( array(), array_values( array_intersect( $normale, $pre ) ), 'no day is in both lists' );
	assert_same( array(), $normale, 'and the window stays behind the button' );
} );

it( 'charges the pre-order fee on an open-ended window', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 14 );
	// The fee is worked out on the server, where nobody has sent a list of
	// days. An end date borrowed from that list would be missing there, and
	// the checkout and the fee would disagree about the very same date.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'display_mode'       => 'window',
		'display_value'      => 14,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => '', 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_true(
		Delivery_Exceptions::date_is_pre_order( oko_test_date( 25 ), array( OKO_ONLY_PRODUCT_BOX ) ),
		'a day in the open window owes the pre-order fee'
	);
} );

it( 'leaves "on top of the normal days" exactly as it was', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => oko_test_date( 35 ), 'enabled' => true, 'pre_order_mode' => 'extend', 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_true( in_array( oko_test_date( 2 ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), true ), 'next week is untouched' );
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ) ) > 1, 'and the window is open as well' );
} );

it( 'reads a rule saved with the old tick as "on top of the normal days"', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	// No pre_order_mode at all, just the boolean a shop saved before the
	// three states existed. Updating must not change what their rule does.
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Jul', 'from' => oko_test_date( 21 ), 'until' => oko_test_date( 35 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_true( in_array( oko_test_date( 2 ), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), false ), true ), 'next week survives the update' );
	assert_true( count( oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ) ) > 1, 'and so does the window' );
} );

it( 'leaves a window that names nothing inert, as it always was', function () {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Halvfærdig', 'from' => oko_test_date( 20 ), 'until' => oko_test_date( 60 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'categories' => array(), 'tags' => array() ),
		),
	) );

	assert_same( array(), oko_only_dates( array( OKO_ONLY_PRODUCT_BOX ), true ), 'an unfinished rule opens nothing' );
} );

describe( 'Which capture settings a shop is even shown' );

it( 'hides the capture events for a gateway that only charges on completion', function () {
	// Nexi authorises and puts the order in "processing", which WooCommerce
	// counts as paid; the card is charged when the order is completed. A
	// capture event would promise the shop money it never gets.
	foreach ( array( 'nets_easy', 'dibs_easy', 'nexi_checkout' ) as $gateway ) {
		assert_false(
			\okoskabet_woocommerce_plugin\Integrations\Payment_Capture::capture_events_are_useful( $gateway ),
			$gateway . ' charges on completion'
		);
	}
} );

it( 'keeps them for the gateways that charge when the order starts processing', function () {
	foreach ( array( 'quickpay_gateway', 'stripe', 'pensopay', 'fallback', 'auto' ) as $gateway ) {
		assert_true(
			\okoskabet_woocommerce_plugin\Integrations\Payment_Capture::capture_events_are_useful( $gateway ),
			$gateway . ' can be captured from a webhook'
		);
	}
} );

it( 'reads "automatic" from the methods the shop has switched on', function () {
	$useful = function ( array $enabled ) {
		return \okoskabet_woocommerce_plugin\Integrations\Payment_Capture::capture_events_are_useful_for_shop( 'auto', $enabled );
	};

	// Gaardmester: a Nexi checkout and a bank transfer. Nothing here can be
	// captured on a webhook, so the setting is hidden.
	assert_false( $useful( array( 'dibs_easy', 'bacs' ) ), 'Nexi and bank transfer' );

	// A shop with Quickpay alongside it can, so it is shown.
	assert_true( $useful( array( 'dibs_easy', 'quickpay_gateway' ) ), 'Quickpay is capturable' );

	// Offline only: no card was ever authorised, so there is nothing to take.
	assert_false( $useful( array( 'bacs', 'cod' ) ), 'nothing to capture at all' );

	// Something we have never heard of gets the benefit of the doubt.
	assert_true( $useful( array( 'some_new_gateway' ) ), 'unknown gateways keep the setting' );

	// An explicit choice still wins over what is switched on.
	assert_false(
		\okoskabet_woocommerce_plugin\Integrations\Payment_Capture::capture_events_are_useful_for_shop( 'nets_easy', array( 'quickpay_gateway' ) ),
		'the shop said Nets Easy'
	);
} );

// ---------------------------------------------------------------------------
// A pre-order with no day in it (Gaardmester, 13–14/12-2026): the customer
// pressed the button, the basket held goods the shop will not hold, and the
// date box said "no dates, contact the shop — a configuration error".
// ---------------------------------------------------------------------------

/** A December date for the box, and milk on the "cannot be pre-ordered" list. */
function oko_only_fresh_shop(): void {
	oko_only_catalogue();
	oko_test_set_merchant_days( 7 );
	oko_test_set_exceptions( array(
		'only_on_enabled'         => true,
		'no_pre_order_categories' => array( OKO_ONLY_CAT_FRESH ),
		'only_on'                 => array(
			array( 'label' => 'Jul', 'date' => oko_test_date( 30 ), 'enabled' => true, 'flip' => false, 'categories' => array( OKO_ONLY_CAT_XMAS ), 'tags' => array() ),
		),
	) );
}

it( 'offers no pre-order to a basket holding goods the shop will not hold', function () {
	oko_only_fresh_shop();

	oko_test_set_cart( array( 'a' => OKO_ONLY_PRODUCT_BOX ) );
	assert_true( oko_cart_can_pre_order(), 'the box alone can be held' );

	oko_test_set_cart( array( 'a' => OKO_ONLY_PRODUCT_BOX, 'b' => OKO_ONLY_PRODUCT_MILK ) );
	assert_false( oko_cart_can_pre_order(), 'not with the milk: the pre-order would have no day' );
	$_GET['oko_pre_order'] = '1';
	assert_false( oko_pre_order_checkout_requested(), 'nor can the customer be put in one' );
	unset( $_GET['oko_pre_order'] );
} );

it( 'leaves that basket to the split banner when split checkout is on', function () {
	oko_only_fresh_shop();
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	oko_test_set_cart( array( 'a' => OKO_ONLY_PRODUCT_BOX, 'b' => OKO_ONLY_PRODUCT_MILK ) );

	assert_true( oko_cart_can_pre_order(), 'the banner moves the milk out, and needs the pre-order to exist' );
} );

it( 'tells a pre-order with no day which goods to take out, and where to go instead', function () {
	oko_only_fresh_shop();
	$hint = Delivery_Exceptions::pre_order_hint_for_cart( array( OKO_ONLY_PRODUCT_BOX, OKO_ONLY_PRODUCT_MILK ), true );

	assert_same( 'No pre-order days', $hint['heading'] ?? '', 'a heading of its own' );
	assert_true( strpos( $hint['body'], 'Mælk cannot be pre-ordered' ) === 0, 'names the milk: ' . $hint['body'] );
	assert_true( strpos( $hint['body'], '"Normal order"' ) !== false, 'and the button back' );
	assert_false( strpos( $hint['body'], 'Julekasse' ) !== false, 'not the box, which can be held' );
} );

it( 'tells a pre-order with no day at all to go back to an ordinary order', function () {
	// Coffee has no rule of its own and is on no list: nothing to name, so
	// the hint just says there is no pre-order day and where to go instead.
	oko_only_fresh_shop();
	oko_test_add_product( 303, 'Kaffe', array() );
	$hint = Delivery_Exceptions::pre_order_hint_for_cart( array( 303 ), true );

	assert_true( strpos( $hint['body'] ?? '', 'no pre-order day right now' ) !== false, 'says there is none: ' . ( $hint['body'] ?? '' ) );
	assert_true( strpos( $hint['body'], '"Normal order"' ) !== false, 'and the button back' );
} );

it( 'sends nobody back to an ordinary order a basket does not have', function () {
	// The box is pinned to December: there is no ordinary order to go back
	// to, so the pre-order says nothing rather than point at an empty list.
	oko_only_fresh_shop();
	assert_true( Delivery_Exceptions::cart_is_pre_order_only( array( OKO_ONLY_PRODUCT_BOX ) ), 'the box is pre-order only' );
	assert_same( array(), Delivery_Exceptions::pre_order_hint_for_cart( array( OKO_ONLY_PRODUCT_BOX ), true ), 'no hint in the pre-order' );
} );
