<?php
/**
 * Split checkout: detecting the conflict, grouping the basket, and working out
 * what the customer would have to give up to keep one delivery.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

use okoskabet_woocommerce_plugin\Integrations\Split_Checkout;

const OKO_SPLIT_CAT_MON = 31;
const OKO_SPLIT_CAT_WED = 32;
const OKO_SPLIT_CAT_FRI = 33;

const OKO_SPLIT_MILK   = 201; // Monday
const OKO_SPLIT_BREAD  = 202; // Wednesday
const OKO_SPLIT_CHEESE = 203; // Friday
const OKO_SPLIT_APPLES = 204; // no rules at all

/**
 * A shop where three categories each have their own delivery weekday, plus one
 * product with no rules on it that can therefore travel on any of them.
 */
function oko_split_weekday_shop(): void {
	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	oko_test_add_product( OKO_SPLIT_CHEESE, 'Ost', array( OKO_SPLIT_CAT_FRI ) );
	oko_test_add_product( OKO_SPLIT_APPLES, 'Æbler', array() );

	oko_test_set_exceptions( array(
		'weekdays_enabled' => true,
		'weekdays'         => array(
			1 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ),
			3 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
			5 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_FRI ), 'tags' => array() ),
		),
	) );
}

function oko_split(): Oko_Test_Split_Checkout {
	return new Oko_Test_Split_Checkout();
}

/** The product names in a group, sorted so the assertion does not mind order. */
function oko_split_names( array $group ): array {
	$names = $group['product_names'];
	sort( $names );
	return $names;
}

describe( 'Split checkout: detection and grouping' );

it( 'leaves a basket alone when one day carries all of it', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_APPLES ) );

	assert_same( array(), oko_split()->compute_split_groups(), 'no split' );
	assert_same( 1, count( oko_split()->compute_delivery_groups() ), 'one delivery group' );
} );

it( 'does no work at all when the shop has no delivery rules', function () {
	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	assert_same( array(), oko_split()->compute_delivery_groups(), 'nothing to group' );
} );

it( 'splits a basket whose items share no delivery day', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$groups = oko_split()->compute_split_groups();
	assert_same( 2, count( $groups ), 'two deliveries' );

	// One item each, and which of them comes first depends on the weekday the
	// suite happens to run — Monday's milk leads on a Sunday, Wednesday's bread
	// on a Tuesday. The order is its own test, just below.
	$names = array( oko_split_names( $groups[0] ), oko_split_names( $groups[1] ) );
	sort( $names );
	assert_same( array( array( 'Brød' ), array( 'Mælk' ) ), $names, 'the milk alone and the bread alone' );
} );

it( 'puts the groups in the order they will happen', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_BREAD, 'b' => OKO_SPLIT_MILK ) );

	$groups = oko_split()->compute_split_groups();
	assert_true(
		$groups[0]['suggested_date'] < $groups[1]['suggested_date'],
		'the earlier delivery comes first'
	);
} );

it( 'offers each group the soonest day it can have, not just any day that fits', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// Every Monday in the year ahead suits the milk equally well as far as the
	// rules are concerned. The customer is being shown one of them and asked to
	// commit, so it has to be the next one — a date eleven months out fits the
	// rules and is no use to anybody.
	$dates = array();
	foreach ( oko_split()->compute_split_groups() as $group ) {
		$dates[] = $group['suggested_date'];
	}
	sort( $dates );

	$expected = array( oko_test_next_weekday( 1 ), oko_test_next_weekday( 3 ) );
	sort( $expected );

	assert_same( $expected, $dates, 'the next Monday and the next Wednesday' );
} );

it( 'names a day each group can actually be delivered on', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	foreach ( oko_split()->compute_split_groups() as $group ) {
		$weekday = ( new DateTimeImmutable( $group['suggested_date'], wp_timezone() ) )->format( 'w' );
		$expected = $group['product_names'] === array( 'Mælk' ) ? '1' : '3';
		assert_same( $expected, $weekday, 'the group lands on its own weekday' );
	}
} );

it( 'uses as few deliveries as the basket allows, whatever order it was filled in', function () {
	oko_split_weekday_shop();

	// Æbler can travel on any day, so it must join one of the two existing
	// groups rather than opening a third — no matter where in the basket it
	// sits. Dropping each line into the first group it touches used to report
	// three deliveries here, depending on the order.
	foreach ( array(
		array( 'a' => OKO_SPLIT_MILK,  'b' => OKO_SPLIT_BREAD, 'c' => OKO_SPLIT_APPLES ),
		array( 'a' => OKO_SPLIT_APPLES, 'b' => OKO_SPLIT_MILK, 'c' => OKO_SPLIT_BREAD ),
		array( 'a' => OKO_SPLIT_MILK,  'b' => OKO_SPLIT_APPLES, 'c' => OKO_SPLIT_BREAD ),
	) as $i => $cart ) {
		oko_test_set_cart( $cart );
		assert_same( 2, count( oko_split()->compute_split_groups() ), "cart arrangement #$i" );
	}
} );

it( 'gives the same answer every time it is asked', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD, 'c' => OKO_SPLIT_CHEESE, 'd' => OKO_SPLIT_APPLES ) );

	$first = oko_split()->compute_split_groups();
	assert_same( $first, oko_split()->compute_split_groups(), 'stable across calls' );
	assert_same( 3, count( $first ), 'three weekdays, three deliveries' );
} );

it( 'gathers items with no delivery day at all into a group that has no date', function () {
	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	oko_test_set_exceptions( array(
		'weekdays_enabled'   => true,
		'weekdays'           => array(
			1 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ),
		),
		// A window that closed yesterday: nothing in that category can go out.
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'from' => oko_test_date( -30 ), 'until' => oko_test_date( -1 ), 'enabled' => true, 'extend' => false, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$groups = oko_split()->compute_split_groups();
	assert_same( 2, count( $groups ), 'two groups' );
	$last = $groups[ count( $groups ) - 1 ];
	assert_same( '', $last['suggested_date'], 'the undeliverable group has no date' );
	assert_same( array( 'Brød' ), oko_split_names( $last ) );
} );

describe( 'Split checkout: what to take out of the basket instead' );

it( 'offers one way out per delivery day, naming the products and the date', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$options = oko_split()->compute_removal_options();
	assert_same( 2, count( $options ), 'one option per day' );

	$by_removed = array();
	foreach ( $options as $option ) {
		$by_removed[ implode( ',', $option['remove_names'] ) ] = $option;
	}

	assert_true( isset( $by_removed['Mælk'] ), 'an option that gives up the milk' );
	assert_true( isset( $by_removed['Brød'] ), 'an option that gives up the bread' );

	// Giving up the milk must leave a Wednesday, which is the bread's day.
	$without_milk = $by_removed['Mælk'];
	assert_same( '3', ( new DateTimeImmutable( $without_milk['date'], wp_timezone() ) )->format( 'w' ) );
	assert_same( array( 'Brød' ), $without_milk['keep_names'] );
} );

it( 'writes the offer the way a person would say it', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	foreach ( oko_split()->compute_removal_options() as $option ) {
		if ( $option['remove_names'] !== array( 'Mælk' ) ) {
			continue;
		}
		assert_contains( 'Remove Mælk,', $option['text'] );
		assert_contains( 'rest can be delivered together', $option['text'], 'it promises what is true' );

		// The bread has every Wednesday to choose from, so the offer must not
		// pick one of them on the customer's behalf. What it promises is that
		// the rest travels together, which is the part we actually know.
		assert_true( count( $option['possible_dates'] ) > 1, 'several days would do' );
		assert_false( strpos( $option['text'], $option['date_label'] ) !== false, 'so no day is named' );
		assert_false( strpos( $option['text'], 'den ' ) !== false, 'no Danish date either' );
		return;
	}
	fail( 'no option that gives up the milk' );
} );

it( 'names the day in an offer only when exactly one day is left', function () {
	// Each item pinned to a single day, and no other day will do — so the day
	// the offer names is a fact, not the soonest of several.
	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	$milk_day  = oko_test_date( 4 );
	$bread_day = oko_test_date( 6 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array( 'date' => $milk_day, 'enabled' => true, 'extend' => false, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ),
			array( 'date' => $bread_day, 'enabled' => true, 'extend' => false, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( $milk_day, $bread_day, oko_test_date( 8 ) ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$options = oko_split()->compute_removal_options();
	assert_true( count( $options ) > 0, 'there are offers' );

	foreach ( $options as $option ) {
		assert_same( 1, count( $option['possible_dates'] ), 'exactly one day left' );
		assert_contains( $option['date_label'], $option['text'], 'so the day is named' );
	}
} );

it( 'leaves the day out of a group heading when several days would do', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// The day printed beside a group was only one of the days that would work,
	// and printing it read as a decision nobody had made.
	foreach ( oko_split()->compute_split_groups() as $i => $group ) {
		assert_true( count( $group['possible_dates'] ) > 1, 'several days would do' );

		// Exactly the dateless form and nothing else. Asking only that some
		// particular date spelling is absent lets any other spelling through,
		// and the heading formats dates however the shop has WordPress set up.
		assert_same( 'Delivery ' . ( $i + 1 ), oko_split_heading( $group, $i + 1 ) );
	}
} );

it( 'says the basket cannot travel together, without naming a day', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// With the days gone from the list, the headline is what has to carry the
	// meaning — otherwise the banner never says what is actually wrong.
	assert_contains( 'cannot all be delivered on the same day', oko_split_render_banner() );
} );

it( 'counts an item that could travel either way as kept, not removed', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD, 'c' => OKO_SPLIT_APPLES ) );

	// Æbler has no rules, so every option must keep it: it is never in the way.
	foreach ( oko_split()->compute_removal_options() as $option ) {
		assert_false( in_array( 'Æbler', $option['remove_names'], true ), 'the apples are never the problem' );
		assert_true( in_array( 'Æbler', $option['keep_names'], true ), 'the apples always travel' );
	}
} );

it( 'puts the offer that costs the customer least first', function () {
	oko_split_weekday_shop();
	// Two Monday items against one Wednesday item: giving up the bread costs
	// one item, giving up the milk costs two.
	oko_test_add_product( 205, 'Smør', array( OKO_SPLIT_CAT_MON ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => 205, 'c' => OKO_SPLIT_BREAD ) );

	$options = oko_split()->compute_removal_options();
	assert_same( array( 'Brød' ), $options[0]['remove_names'], 'the cheapest option first' );
	assert_same( 2, count( $options[1]['remove_names'] ), 'the dearer option second' );
} );

it( 'has nothing to offer when the basket already fits one day', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_APPLES ) );

	// There is a delivery day here, and it carries everything — so the only
	// "offer" that could be built would be to remove nothing, which reads as
	// "Fjern , så kan resten leveres sammen…" and is not a sentence.
	assert_same( array(), oko_split()->compute_removal_options() );
} );

it( 'never offers to empty the whole basket', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	foreach ( oko_split()->compute_removal_options() as $option ) {
		assert_true( count( $option['keep_names'] ) > 0, 'something always survives' );
		assert_true( count( $option['remove_names'] ) > 0, 'something is always given up' );
	}
} );

it( 'offers a way out even when a group can never be delivered', function () {
	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	oko_test_set_exceptions( array(
		'weekdays_enabled'   => true,
		'weekdays'           => array(
			1 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ),
		),
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'from' => oko_test_date( -30 ), 'until' => oko_test_date( -1 ), 'enabled' => true, 'extend' => false, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$options = oko_split()->compute_removal_options();
	assert_same( 1, count( $options ), 'the one Monday option' );
	assert_same( array( 'Brød' ), $options[0]['remove_names'], 'the undeliverable item is what goes' );
} );

it( 'sends the customer back to fresh options when the basket moved underneath them', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// A day that is no longer one of the options — the basket or the shop's
	// rules changed under an open checkout. Refusing the stale choice is right:
	// those are not the items the customer agreed to give up any more.
	$_POST['date'] = oko_test_date( 300 );

	try {
		oko_split()->ajax_reduce_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		// But refusing it with "prøv igen" on a page still showing the old
		// options is a dead end: trying again does the very same thing. Send
		// them back to the banner as it stands now, so "again" means something.
		assert_true( $answer->success, 'the customer is sent somewhere, not stopped' );
		assert_contains( 'kassen', (string) ( $answer->payload['redirect'] ?? '' ), 'back to the checkout' );
	}

	assert_same( array(), WC()->cart->removed, 'and nothing was taken out of the basket' );
	assert_true( count( $GLOBALS['oko_test_notices'] ) > 0, 'with a word about why it changed' );

	unset( $_POST['date'] );
} );

it( 'takes exactly the chosen option out of the basket', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD, 'c' => OKO_SPLIT_APPLES ) );

	$split   = oko_split();
	$options = $split->compute_removal_options();

	$chosen = null;
	foreach ( $options as $option ) {
		if ( $option['remove_names'] === array( 'Mælk' ) ) {
			$chosen = $option;
		}
	}
	assert_true( $chosen !== null, 'found the option that gives up the milk' );

	foreach ( $chosen['remove_keys'] as $key ) {
		WC()->cart->remove_cart_item( $key );
	}

	assert_same( array( 'a' ), WC()->cart->removed, 'only the milk left the basket' );
	assert_same( array(), $split->compute_split_groups(), 'the rest now fits one day' );
} );

describe( 'Split checkout: every date comes from Økoskabet, none from us' );

/**
 * Every date the customer would be shown — in the group list and in the
 * "remove these" offers alike.
 *
 * @return string[]
 */
function oko_split_shown_dates( $split ): array {
	$dates = array();
	foreach ( $split->compute_delivery_groups() as $group ) {
		if ( (string) $group['suggested_date'] !== '' ) {
			$dates[] = $group['suggested_date'];
		}
	}
	foreach ( $split->compute_removal_options() as $option ) {
		$dates[] = $option['date'];
		// The sentence the customer reads has to carry the same date as the
		// option behind it, or the banner and the button disagree.
		assert_contains( $option['date_label'], $option['text'], 'the offer names its own date' );
	}
	return $dates;
}

/** Nothing shown may be a day the delivery-day source did not offer. */
function oko_split_assert_dates_are_real( $split ): array {
	$offered = oko_test_delivery_days();
	$shown   = oko_split_shown_dates( $split );

	foreach ( $shown as $date ) {
		if ( ! in_array( $date, $offered, true ) ) {
			fail( sprintf(
				'the banner shows %s, which Økoskabet did not offer (it offered %s)',
				$date,
				implode( ', ', $offered )
			) );
		}
	}

	return $shown;
}

it( 'shows no date the shop does not actually deliver on', function () {
	oko_split_weekday_shop();

	// A real shop drives on a handful of days, not every day, and the soonest
	// day its rules allow is usually not one of them — lead time, a full van,
	// a holiday. Deliberately a week out, so code that builds its own calendar
	// and takes the nearest allowed day lands somewhere the van never goes.
	oko_test_set_delivery_days( array(
		oko_test_weekday_next_week( 1 ),
		oko_test_weekday_next_week( 3 ),
		oko_test_weekday_next_week( 5 ),
	) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD, 'c' => OKO_SPLIT_CHEESE ) );

	$shown = oko_split_assert_dates_are_real( oko_split() );
	assert_true( count( $shown ) > 0, 'the banner did show some dates' );
} );

it( 'never shows today just because no rule forbids it', function () {
	// Gaardmester's staging, Thursday 17 September 2026. The ice was
	// Thursday-only, so a rules-only calendar found today allowed and offered
	// "Levering 1 (17. september)" — a day the shop does not drive on. Pinning
	// one product's rule to today's own weekday reproduces that whatever day
	// the tests are run on.
	$today_weekday = oko_test_today_weekday();
	$other_weekday = ( $today_weekday + 2 ) % 7;

	oko_test_add_product( OKO_SPLIT_MILK, 'Mælk', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Brød', array( OKO_SPLIT_CAT_WED ) );
	oko_test_set_exceptions( array(
		'weekdays_enabled' => true,
		'weekdays'         => array(
			$today_weekday => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ),
			$other_weekday => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	) );

	// The shop's own days start next week, so today is allowed by the rules and
	// still not a delivery day.
	oko_test_set_delivery_days( array(
		oko_test_weekday_next_week( $today_weekday ),
		oko_test_weekday_next_week( $other_weekday ),
	) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	foreach ( oko_split_shown_dates( oko_split() ) as $date ) {
		assert_false( $date === oko_test_date( 0 ), 'today is not offered as a delivery day' );
	}
	oko_split_assert_dates_are_real( oko_split() );
} );

it( 'reproduces the Gaardmester basket: grønt on Tuesday, is on Thursday', function () {
	// Two weekday rules with no day in common, against the shop's real week.
	oko_test_add_product( OKO_SPLIT_MILK, 'Danske økologiske oxheart gulerødder', array( OKO_SPLIT_CAT_MON ) );
	oko_test_add_product( OKO_SPLIT_BREAD, 'Økologisk rabarber isvafler', array( OKO_SPLIT_CAT_WED ) );
	oko_test_set_exceptions( array(
		'weekdays_enabled' => true,
		'weekdays'         => array(
			2 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_MON ), 'tags' => array() ), // Tue
			4 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ), // Thu
		),
	) );

	$tuesday  = oko_test_weekday_next_week( 2 );
	$thursday = oko_test_weekday_next_week( 4 );
	oko_test_set_delivery_days( array( $tuesday, oko_test_weekday_next_week( 3 ), $thursday, oko_test_weekday_next_week( 5 ) ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$groups = oko_split()->compute_split_groups();
	assert_same( 2, count( $groups ), 'two deliveries' );

	$by_date = array();
	foreach ( $groups as $group ) {
		$by_date[ $group['suggested_date'] ] = $group['product_names'];
	}
	assert_same( array( 'Danske økologiske oxheart gulerødder' ), $by_date[ $tuesday ] ?? null, 'the veg goes on the Tuesday' );
	assert_same( array( 'Økologisk rabarber isvafler' ), $by_date[ $thursday ] ?? null, 'the ice goes on the Thursday' );

	oko_split_assert_dates_are_real( oko_split() );
} );

it( 'draws no banner at all when Økoskabet cannot be asked', function () {
	oko_split_weekday_shop();
	oko_test_set_delivery_days( null ); // no postcode yet, or the API is down
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// Better a checkout with no banner than a banner full of invented dates.
	assert_same( array(), oko_split()->compute_delivery_groups(), 'no groups' );
	assert_same( array(), oko_split()->compute_removal_options(), 'no offers' );
} );

it( 'says a group has no day rather than inventing one', function () {
	oko_split_weekday_shop();
	// The shop drives on Mondays and Wednesdays. Nothing the cheese is allowed
	// on (Fridays) is among them, so its group genuinely has no day.
	oko_test_set_delivery_days( array( oko_test_weekday_next_week( 1 ), oko_test_weekday_next_week( 3 ) ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_CHEESE ) );

	$groups = oko_split()->compute_split_groups();
	$last   = $groups[ count( $groups ) - 1 ];
	assert_same( '', $last['suggested_date'], 'no date is made up for it' );
	assert_same( array( 'Ost' ), oko_split_names( $last ) );

	oko_split_assert_dates_are_real( oko_split() );
} );

it( 'asks the delivery-day source once per product, however often it is consulted', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// Each miss is an HTTP round trip to Økoskabet, and one checkout render
	// consults this three times over.
	$split = oko_split();
	$split->compute_delivery_groups();
	$split->compute_removal_options();
	$split->compute_split_groups();

	assert_same( 2, count( array_unique( $split->asked ) ), 'two distinct products' );
} );

describe( 'Split checkout: a basket only half of which can be pre-ordered' );

const OKO_SPLIT_CAT_ICE = 34;

const OKO_SPLIT_CORNFLAKES = 211;
const OKO_SPLIT_ICE        = 212;
const OKO_SPLIT_PAK_CHOI   = 213;

/**
 * Gaardmester's basket. Cornflakes and Pak Choi are ordinary goods; the nougat
 * ispinde can be held until December. In an ordinary order all three share a
 * day, so nothing is wrong. Press Forudbestilling and only the ice has a day —
 * which is the case the checkout used to answer with an empty page and a fee.
 *
 * The pre-order day is a Thursday, as 10 December 2026 is. It must not be a
 * Wednesday: Pak Choi travels on Wednesdays and is on no "cannot be
 * pre-ordered" list, so on a Wednesday it may go with the ice, the basket
 * shares a day, and there is nothing to split. "Today plus 80" was that
 * Wednesday whenever the suite ran on a Sunday, and fourteen tests went red
 * every Sunday from 11 October. Pass a weekday to build that basket on purpose.
 *
 * @param int   $pre_order_weekday 0=Sun..6=Sat.
 * @param array $exceptions        Merged over the shop's exception settings.
 * @return array{pre_order_day:string, normal_days:string[]}
 */
function oko_split_pre_order_shop( int $pre_order_weekday = 4, array $exceptions = array() ): array {
	$december = oko_test_date_on_weekday( 80, $pre_order_weekday );

	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Cornflakes', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_add_product( OKO_SPLIT_PAK_CHOI, 'Pak Choi', array( OKO_SPLIT_CAT_WED ) );

	oko_test_set_exceptions( array_merge( array(
		// The ice is the only thing that can be pre-ordered, for one day — and
		// it still sells on the normal days, which is what a from/until rule
		// marked as a pre-order says. ("Delivery only on a specific day" would
		// pin the ice to December and take it out of the ordinary checkout.)
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Julelevering', 'from' => $december, 'until' => $december, 'enabled' => true, 'extend' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
		// Pak Choi only travels on Wednesdays, as it does on staging.
		'weekdays_enabled' => true,
		'weekdays'         => array(
			3 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	), $exceptions ) );

	$normal_days = array(
		oko_test_weekday_next_week( 2 ),
		oko_test_weekday_next_week( 3 ),
		oko_test_weekday_next_week( 5 ),
	);
	oko_test_set_delivery_days( array_merge( $normal_days, array( $december ) ) );

	return array( 'pre_order_day' => $december, 'normal_days' => $normal_days );
}

it( 'leaves an ordinary order alone when every item shares a day', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );

	// Nothing is wrong with this basket until the customer asks to pre-order it.
	assert_same( array(), oko_split()->compute_split_groups(), 'no banner in an ordinary order' );
} );

it( 'raises the buttons when only part of the basket can be pre-ordered', function () {
	$shop = oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$groups = oko_split()->compute_split_groups();
	assert_same( 2, count( $groups ), 'a pre-order and an ordinary delivery' );

	$by_mode = array();
	foreach ( $groups as $group ) {
		$by_mode[ $group['mode'] ] = $group;
	}

	assert_true( isset( $by_mode['pre_order'] ), 'one part is a pre-order' );
	assert_true( isset( $by_mode['normal'] ), 'one part is an ordinary delivery' );

	assert_same( array( 'Nougat ispinde' ), $by_mode['pre_order']['product_names'], 'only the ice can be held' );
	assert_same( $shop['pre_order_day'], $by_mode['pre_order']['suggested_date'], 'on its pre-order day' );

	$ordinary = oko_split_names( $by_mode['normal'] );
	assert_same( array( 'Cornflakes', 'Pak Choi' ), $ordinary, 'the rest goes the ordinary way' );
	assert_true(
		in_array( $by_mode['normal']['suggested_date'], $shop['normal_days'], true ),
		'on one of the shop\'s ordinary days'
	);
} );

it( 'offers to remove exactly the items that cannot be pre-ordered', function () {
	$shop = oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	// Both ways out are worked out — the buttons beside each delivery offer
	// either — and this is the one that keeps the pre-order.
	$options = array();
	foreach ( oko_split()->compute_removal_options() as $option ) {
		$options[ $option['mode'] ] = $option;
	}
	assert_true( isset( $options['pre_order'] ), 'a way to keep the pre-order' );
	$option = $options['pre_order'];

	$names = $option['remove_names'];
	sort( $names );
	assert_same( array( 'Cornflakes', 'Pak Choi' ), $names, 'the two that cannot be held' );
	assert_same( array( 'Nougat ispinde' ), $option['keep_names'] );
	assert_same( $shop['pre_order_day'], $option['date'] );

	// And it says pre-order, not delivery — the customer is choosing to keep a
	// pre-order, not to be delivered on 10 December.
	assert_contains( 'pre-ordered together for', $option['text'] );
	assert_contains( $option['date_label'], $option['text'] );
} );

it( 'lists every way out, and says which order each one leaves behind', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	// This list used to keep to the kind of order the customer stood in, for
	// fear of quietly taking their pre-order away. It does not: each line
	// says which it leads to, and the handler sends them on to that checkout.
	// Marc, 11 October: "jeg skal kunne have mulighed for at fjerne alle
	// varer og ikke kun fra den ene kurv."
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	$banner = oko_split_render_banner();

	$modes = array();
	foreach ( oko_split()->compute_removal_options() as $option ) {
		$modes[ $option['mode'] ] = true;
		assert_true(
			strpos( $banner, 'value="' . $option['date'] . '"' ) !== false,
			'every offer is a line in the list'
		);
	}

	assert_true( isset( $modes['pre_order'] ), 'keeping the pre-order is one of them' );
	assert_true( isset( $modes['normal'] ), 'and keeping the ordinary delivery is the other' );
} );

it( 'names which part is a pre-order and which is an ordinary delivery', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$headings = array();
	foreach ( oko_split()->compute_split_groups() as $i => $group ) {
		$headings[ $group['mode'] ] = oko_split_heading( $group, $i + 1 );
	}

	assert_contains( 'Pre-order', $headings['pre_order'] ?? '', 'the held part says so' );
	assert_contains( 'Delivery', $headings['normal'] ?? '', 'the ordinary part says so' );
} );

it( 'keeps the day in a group heading when that is the only day', function () {
	// A pre-order is the obvious case: one day, and it is a fact.
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	foreach ( oko_split()->compute_split_groups() as $i => $group ) {
		if ( $group['mode'] !== 'pre_order' ) {
			continue;
		}
		assert_same( 1, count( $group['possible_dates'] ), 'the one day it can be held for' );

		// The heading formats the day the way the shop has WordPress set up,
		// so what matters is that it carries one at all, not which wording.
		$heading = oko_split_heading( $group, $i + 1 );
		assert_contains( '(', $heading, 'so the heading names it' );
		assert_false( $heading === 'Pre-order ' . ( $i + 1 ), 'not the dateless form' );
		return;
	}
	fail( 'no pre-order group' );
} );

it( 'keeps every pre-order date inside the days Økoskabet offered', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	oko_split_assert_dates_are_real( oko_split() );
} );

it( 'carries each step\'s kind of order through the split', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$groups = oko_split()->compute_split_groups();

	// Each order keeps its own kind, which is what decides its days and its
	// fee. A step that forgot it would offer the customer the wrong calendar.
	$modes = array();
	foreach ( $groups as $group ) {
		$modes[] = $group['mode'];
	}
	sort( $modes );
	assert_same( array( 'normal', 'pre_order' ), $modes );
} );

it( 'starts the split with the right items and the right kind in each step', function () {
	$shop = oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$split = oko_split();
	try {
		$split->ajax_start_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split started' );
	}

	$state = WC()->session->get( 'oko_split_state' );
	assert_same( 2, (int) $state['total_steps'], 'two steps' );
	assert_same( 1, (int) $state['current_step'], 'starting at the first' );

	// What is stored is what each step will be rebuilt from, so the kind of
	// order has to survive the round trip. Without it, step two would render
	// as whatever step one was and offer the wrong days.
	$steps = array();
	foreach ( $state['groups'] as $group ) {
		$steps[ $group['mode'] ] = $group;
	}

	assert_true( isset( $steps['pre_order'] ), 'a pre-order step was stored' );
	assert_true( isset( $steps['normal'] ), 'an ordinary step was stored' );
	assert_same( array( 'Nougat ispinde' ), $steps['pre_order']['product_names'] );
	assert_same( $shop['pre_order_day'], $steps['pre_order']['suggested_date'] );

	$ordinary = $steps['normal']['product_names'];
	sort( $ordinary );
	assert_same( array( 'Cornflakes', 'Pak Choi' ), $ordinary );

	// And the cart is now only what the first step is for.
	$in_cart = array();
	foreach ( WC()->cart->get_cart() as $line ) {
		$in_cart[] = (int) $line['product_id'];
	}
	sort( $in_cart );

	$expected = array();
	foreach ( $state['groups'][0]['items'] as $recipe ) {
		$expected[] = (int) $recipe['product_id'];
	}
	sort( $expected );

	assert_same( $expected, $in_cart, 'the cart holds step one and nothing else' );
} );

it( 'gives the whole basket back when the customer gives up on the split', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$split = oko_split();
	try {
		$split->ajax_start_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split started' );
	}

	// The split took the other step's items out of the cart. Backing out has
	// to put them back: a way out that costs the customer their basket is not
	// a way out, it is a punishment for changing their mind.
	try {
		$split->ajax_cancel_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split was cancelled' );
		assert_contains( 'kassen', (string) ( $answer->payload['redirect'] ?? '' ), 'back to the checkout' );
	}

	$in_cart = array();
	foreach ( WC()->cart->get_cart() as $line ) {
		$in_cart[] = (int) $line['product_id'];
	}
	sort( $in_cart );

	$expected = array( OKO_SPLIT_CORNFLAKES, OKO_SPLIT_ICE, OKO_SPLIT_PAK_CHOI );
	sort( $expected );
	assert_same( $expected, $in_cart, 'everything the customer had picked is back' );

	assert_same( null, WC()->session->get( 'oko_split_state' ), 'and the flow is over' );
} );

it( 'leaves an already ordered step out of the basket it gives back', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	$split = oko_split();
	try {
		$split->ajax_start_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split started' );
	}

	// Step one has been paid for and the customer is standing on step two.
	$state = WC()->session->get( 'oko_split_state' );
	$state['current_step'] = 2;
	WC()->session->set( 'oko_split_state', $state );

	try {
		$split->ajax_cancel_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split was cancelled' );
	}

	$in_cart = array();
	foreach ( WC()->cart->get_cart() as $line ) {
		$in_cart[] = (int) $line['product_id'];
	}
	sort( $in_cart );

	$expected = array();
	foreach ( $state['groups'][1]['items'] as $recipe ) {
		$expected[] = (int) $recipe['product_id'];
	}
	sort( $expected );

	// A group that is already a placed order must not come back into the cart
	// and be bought a second time.
	assert_same( $expected, $in_cart, 'only what was never ordered comes back' );
} );

it( 'tells the handlers it is a pre-order, because only the banner knows', function () {
	// The banner's fetch() sends the action, the nonce and the date, and nothing
	// else. Being in a pre-order is not part of the basket: it is something the
	// customer asked for on this page, and the handlers read it from the posted
	// checkout form or from `oko_pre_order` in the URL. An AJAX call has no form,
	// so unless the banner writes it into the URL it posts to, both handlers work
	// the request out as an ordinary order.
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	ob_start();
	oko_split()->maybe_render_banner();
	$html = (string) ob_get_clean();

	assert_true(
		strpos( $html, 'oko_pre_order=1' ) !== false,
		'the banner posts back to a URL that carries the pre-order'
	);
} );

it( 'never puts up "take items out" over a panel with nothing in it', function () {
	// Gaardmester, 11 October. A Christmas duck that can only be delivered in
	// a window five weeks out, and vegetables that have no delivery day at
	// all. The customer is in an ordinary checkout, so the single offer that
	// exists — drop the vegetables and pre-order the duck — belongs to the
	// other kind of order, and the list deliberately leaves it out.
	//
	// The button that opens that list was decided on the unfiltered offers,
	// so it appeared over an empty panel: the customer pressed it, had nothing
	// to choose, pressed "remove the items and continue", and was told to pick
	// one of the options first. Forever.
	//
	// A Thursday, never a Wednesday: on a Wednesday the vegetables would have
	// a day after all ("today plus 40" was one whenever the suite ran on a
	// Friday), and the test would describe a basket it was not building.
	$december = oko_test_date_on_weekday( 40, 4 );

	oko_test_add_product( OKO_SPLIT_ICE, 'Juleand', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_add_product( OKO_SPLIT_PAK_CHOI, 'Guleroedder', array( OKO_SPLIT_CAT_WED ) );

	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Juleforudbestilling', 'from' => $december, 'until' => $december, 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
		// The vegetables travel on Wednesdays, and there is no Wednesday on
		// the list, so they have no day at all.
		'weekdays_enabled' => true,
		'weekdays'         => array(
			3 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_WED ), 'tags' => array() ),
		),
	) );

	oko_test_set_delivery_days( array( oko_test_weekday_next_week( 2 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_ICE, 'b' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( false );

	// The basket this test is about, checked rather than assumed: the
	// assertions below hold for other baskets too, so they cannot notice.
	$exceptions = new \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions();
	foreach ( array( false, true ) as $pre_order ) {
		assert_same(
			array(),
			$exceptions->filter_dates_for_cart( oko_test_delivery_days(), array( OKO_SPLIT_PAK_CHOI ), $pre_order ),
			'the vegetables have no day at all'
		);
	}

	ob_start();
	oko_split()->maybe_render_banner();
	$html = (string) ob_get_clean();

	// Matched on the markup, not on the names: the inline script mentions
	// every one of these ids, so a plain substring finds them whether or not
	// anything was rendered.
	$button = strpos( $html, '<button type="button" id="oko-split-reduce-toggle"' ) !== false;
	$panel  = strpos( $html, '<div class="oko-split-remove-panel"' ) !== false;
	$choice = strpos( $html, '<input type="radio" name="oko_split_remove_option"' ) !== false;

	assert_false( $panel && ! $choice, 'the panel is never shown with nothing in it' );
	assert_false( $button && ! $choice, 'nor the button that opens it' );

	// And the customer is not stranded: the pre-order delivery still carries
	// its own way of having just that one.
	assert_true(
		strpos( $html, 'class="oko-split-keep"' ) !== false,
		'the delivery keeps its own "keep only this"'
	);
} );

it( 'offers to give up either side, not only the one the customer stands in', function () {
	// Gaardmester, 11 October: almonds and carrots that travel now, and a
	// duck that can only be pre-ordered. Standing in the ordinary checkout,
	// the customer used to be shown one way out — drop the duck — because the
	// list kept to the kind of order they were already in. Someone who came
	// for the duck had to work out for themselves that dropping the other two
	// was allowed.
	$december = oko_test_date( 40 );

	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Tamari mandler', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Juleand', array( OKO_SPLIT_CAT_ICE ) );

	oko_test_set_exceptions( array(
		'from_until_enabled' => true,
		'from_until'         => array(
			// The duck is held to the window; the almonds are named by no
			// rule, so they travel now and only now.
			array( 'label' => 'Juleand', 'from' => $december, 'until' => $december, 'enabled' => true, 'pre_order_mode' => 'pre_order', 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
	) );

	oko_test_set_delivery_days( array( oko_test_weekday_next_week( 2 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );

	oko_test_set_pre_order( false );

	ob_start();
	oko_split()->maybe_render_banner();
	$html = (string) ob_get_clean();

	assert_same(
		2,
		substr_count( $html, '<input type="radio" name="oko_split_remove_option"' ),
		'both ways out are listed'
	);

	// And each one says which kind of order it leaves behind, so neither is a
	// surprise — the handler sends the customer on to that checkout.
	assert_true(
		strpos( $html, 'Remove Juleand, and the rest can be delivered together' ) !== false,
		'drop the duck and keep the ordinary delivery'
	);
	assert_true(
		strpos( $html, 'Remove Tamari mandler, and the rest can be pre-ordered together' ) !== false,
		'or drop the almonds and keep the pre-order'
	);
} );

it( 'says nothing about pre-orders when the split is an ordinary one', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );
	oko_test_set_pre_order( false );

	ob_start();
	oko_split()->maybe_render_banner();
	$html = (string) ob_get_clean();

	// The banner's buttons also post `oko_pre_order` with the mode (the field
	// that kun-denne-dato added), so the name alone appears in every banner.
	// What must not appear is a pre-order: not in the URL, not in the field.
	assert_false(
		strpos( $html, 'oko_pre_order=1' ) !== false,
		'an ordinary split carries no pre-order in the URL'
	);
	assert_true(
		strpos( $html, 'var PRE_ORDER      = "0";' ) !== false,
		'and posts an ordinary order from its buttons'
	);
} );

it( 'starts the split when driven from the URL the banner actually rendered', function () {
	// The test above proves the URL says it. This one proves it is enough: the
	// handler is called the way the browser calls it, with nothing but what the
	// banner put in the URL. Driving the handler from a pre-order the test set up
	// itself is what hid this: the browser never sets that.
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	ob_start();
	oko_split()->maybe_render_banner();
	$html = (string) ob_get_clean();

	assert_true(
		preg_match( '/var AJAX_URL\\s*=\\s*"([^"]+)"/', $html, $found ) === 1,
		'the banner names the URL it posts to'
	);

	// Forget everything this page knew, and keep only what travels in that URL.
	$query = (string) parse_url( str_replace( '\\/', '/', $found[1] ), PHP_URL_QUERY );
	oko_test_set_pre_order( false );
	if ( $query !== '' ) {
		parse_str( $query, $carried );
		foreach ( (array) $carried as $key => $value ) {
			$_GET[ $key ] = $value;
		}
	}

	try {
		oko_split()->ajax_start_split();
		fail( 'the handler should have answered' );
	} catch ( Oko_Test_Json_Response $answer ) {
		assert_true( $answer->success, 'the split started from the rendered URL' );
	}

	$state = WC()->session->get( 'oko_split_state' );
	assert_same( 2, (int) $state['total_steps'], 'two steps' );
} );

describe( 'Split checkout: a pre-order is a choice about this visit' );

it( 'starts a returning visitor in an ordinary order, whatever the old cookie says', function () {
	// Gaardmester, staging. The customer had chosen Forudbestilling on some
	// earlier visit and the cookie was still set. They came back with a
	// different basket — a galia melon and some rabarber isvafler — went to the
	// checkout, and landed straight in "kun en del af din kurv kan
	// forudbestilles", with the form hidden behind the banner and no way back.
	oko_split_pre_order_shop();
	oko_test_add_product( 214, 'Galia melon', array() );
	oko_test_set_cart( array( 'a' => 214, 'b' => OKO_SPLIT_ICE ) );

	oko_test_set_stale_pre_order_cookie();

	assert_false( oko_pre_order_checkout_requested(), 'a remembered cookie starts nothing' );
	assert_same( array(), oko_split()->compute_split_groups(), 'and so there is no banner' );

	// Asking on this page is what starts a pre-order, and this basket needs no
	// splitting for one: the melon has no window it must be held in, so it
	// travels with the ice.
	oko_test_set_pre_order( true );
	assert_true( oko_pre_order_checkout_requested(), 'asking on this page still works' );
	assert_same( array(), oko_split()->compute_split_groups(), 'and the basket goes in one delivery' );
} );

it( 'lets a product with no rules of its own travel with a pre-order', function () {
	// The basket is asked about as a basket, which is how the date picker in
	// the checkout asks. Cornflakes have no pre-order window to be held in, so
	// they do not narrow the answer: the whole basket can be held for a day in
	// December. Asking line by line read that silence as "cannot be
	// pre-ordered" and split the basket, so the customer paid for a second
	// delivery to get something the checkout had already offered in one.
	$shop = oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_ICE, 'b' => OKO_SPLIT_CORNFLAKES ) );
	oko_test_set_pre_order( true );

	assert_same( array(), oko_split()->compute_split_groups(), 'one delivery, not two' );

	$groups = oko_split()->compute_delivery_groups();
	assert_same( 1, count( $groups ), 'and it is a single group' );
	assert_same( $shop['pre_order_day'], $groups[0]['suggested_date'], 'held for the pre-order day' );

	$names = oko_split_names( $groups[0] );
	sort( $names );
	assert_same( array( 'Cornflakes', 'Nougat ispinde' ), $names, 'both travel together' );
} );

it( 'still splits a basket holding something that must never be held', function () {
	// Pak Choi is on the shop's "cannot be pre-ordered" list. One such line
	// empties the basket's answer, and then the lines are asked one by one as
	// before. The rule that fresh produce is never saved for later is what the
	// splitting is for, and it has to survive the change above.
	//
	// The pre-order day is a Wednesday, Pak Choi's own day, so the list is the
	// only thing that can keep it out. On any other day its weekday rule does
	// that by itself — which is how this test used to pass without the list
	// being set at all.
	oko_split_pre_order_shop( 3, array( 'no_pre_order_categories' => array( OKO_SPLIT_CAT_WED ) ) );
	// Split checkout on: without it the pre-order is not offered to this
	// basket at all (oko_cart_can_pre_order()), and there is nothing to split.
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	oko_test_set_cart( array( 'a' => OKO_SPLIT_ICE, 'b' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	assert_same( 2, count( oko_split()->compute_split_groups() ), 'two deliveries' );
} );

it( 'lets a line with a weekday of its own travel with a pre-order that falls on it', function () {
	// The basket fourteen tests built by accident every Sunday, when "today
	// plus 80" was a Wednesday. Pak Choi travels on Wednesdays and is on no
	// "cannot be pre-ordered" list. A weekday rule says which day goods can
	// come, not whether they can be held — that is the list's job — so on a
	// Wednesday pre-order day the whole basket goes together, and the date
	// picker, asking about the same basket, offers that day too.
	$shop = oko_split_pre_order_shop( 3 );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	assert_same( array(), oko_split()->compute_split_groups(), 'one delivery, not two' );

	$groups = oko_split()->compute_delivery_groups();
	assert_same( 1, count( $groups ), 'a single group' );
	assert_same( $shop['pre_order_day'], $groups[0]['suggested_date'], 'held for the pre-order day' );
	assert_same( array( 'Cornflakes', 'Nougat ispinde', 'Pak Choi' ), oko_split_names( $groups[0] ), 'all three travel together' );
} );

it( 'ignores a pre-order for a basket that has nothing to pre-order', function () {
	oko_split_pre_order_shop();
	// No ice: nothing here can be held, so the button is not even offered.
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_PAK_CHOI ) );

	oko_test_set_pre_order( true );

	assert_false( oko_pre_order_checkout_requested(), 'not a state this basket can be in' );
	assert_same( array(), oko_split()->compute_split_groups(), 'and no banner about it' );
} );

it( 'offers a way back out of the pre-order, to a checkout that needs no split', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );

	oko_test_set_pre_order( true );
	assert_same( 2, count( oko_split()->compute_split_groups() ), 'the banner is up' );

	// The link the banner shows goes to the checkout without the pre-order.
	$way_back = oko_checkout_url_for_mode( false );
	assert_false( strpos( $way_back, 'oko_pre_order' ) !== false, 'it carries no pre-order' );

	// Following it: an ordinary order, and this basket fits one day, so the
	// banner is gone and the customer has their checkout form back.
	oko_test_set_pre_order( false );
	assert_false( oko_pre_order_checkout_requested(), 'out of the pre-order' );
	assert_same( array(), oko_split()->compute_split_groups(), 'and no banner left' );
	assert_same( 1, count( oko_split()->compute_delivery_groups() ), 'one ordinary delivery covers it' );
} );

it( 'puts that way back in the banner itself, where the form is hidden', function () {
	oko_split_pre_order_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE, 'c' => OKO_SPLIT_PAK_CHOI ) );
	oko_test_set_pre_order( true );

	// The banner hides the checkout form, and the ordinary-order button lives
	// inside it. If the banner does not carry the way out, there is none.
	$banner = oko_split_render_banner();

	// The wording, not the class name: the stylesheet mentions the class on
	// every render, so looking for that would pass without any link at all.
	assert_contains( 'Choose an ordinary order instead', $banner, 'the banner offers a way out' );
	assert_contains( 'href="' . oko_checkout_url_for_mode( false ) . '"', $banner, 'pointing at an ordinary order' );
} );

it( 'does not offer that way out of an ordinary order it was never in', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	$banner = oko_split_render_banner();

	assert_contains( 'oko-split-banner', $banner, 'the banner is there' );
	assert_false( strpos( $banner, 'Choose an ordinary order instead' ) !== false, 'but nothing to leave' );
} );

describe( 'Split checkout: the wording on the buttons' );

it( 'says "i to" for two deliveries and counts honestly beyond that', function () {
	assert_same( 'Split the delivery in two', Split_Checkout::split_button_label( 2 ) );
	assert_same( 'Split into 3 deliveries', Split_Checkout::split_button_label( 3 ) );
	assert_same( 'Split into 4 deliveries', Split_Checkout::split_button_label( 4 ) );
} );

it( 'lets the shop write its own wording', function () {
	oko_test_set_settings( array(
		'_split_button_split_label'      => 'Del min levering op',
		'_split_button_split_label_many' => 'Del op i %d gange',
		'_split_button_reduce_label'     => 'Fjern varer i stedet',
	) );

	assert_same( 'Del min levering op', Split_Checkout::split_button_label( 2 ) );
	assert_same( 'Del op i 3 gange', Split_Checkout::split_button_label( 3 ) );
	assert_same( 'Fjern varer i stedet', Split_Checkout::reduce_button_label() );
} );

it( 'falls back to the built-in wording when the shop clears a field', function () {
	oko_test_set_settings( array(
		'_split_button_split_label'  => '   ',
		'_split_button_reduce_label' => '',
	) );

	assert_same( 'Split the delivery in two', Split_Checkout::split_button_label( 2 ) );
	assert_same( 'Empty from the basket', Split_Checkout::reduce_button_label() );
} );

it( 'survives a shop that drops the number from the wording', function () {
	oko_test_set_settings( array( '_split_button_split_label_many' => 'Flere leveringer' ) );

	assert_same( 'Flere leveringer', Split_Checkout::split_button_label( 3 ) );
} );

it( 'joins product names the way Danish reads', function () {
	assert_same( 'Mælk', Split_Checkout::format_name_list( array( 'Mælk' ) ) );
	assert_same( 'Mælk and Brød', Split_Checkout::format_name_list( array( 'Mælk', 'Brød' ) ) );
	assert_same( 'Mælk, Brød and Ost', Split_Checkout::format_name_list( array( 'Mælk', 'Brød', 'Ost' ) ) );
	assert_same( '', Split_Checkout::format_name_list( array() ) );
} );

describe( 'Split checkout: each part-order pays its own way' );

it( 'never touches shipping or fees, so a second order is charged like a first', function () {
	oko_test_set_settings( array( '_split_checkout_enabled' => 'on' ) );
	$split = new Split_Checkout();
	$split->initialize();

	// Each part-order is an ordinary WooCommerce order, and its cart works the
	// shipping and the packaging fee out from scratch. That is the point: two
	// deliveries are two vans and two boxes. If this class ever starts
	// listening to the hooks that decide those amounts, it has grown the power
	// to waive the second charge — which is the bug this test exists to catch.
	$forbidden = array(
		'woocommerce_cart_calculate_fees',
		'woocommerce_package_rates',
		'woocommerce_cart_needs_shipping',
		'woocommerce_cart_shipping_packages',
		'woocommerce_shipping_free_shipping_is_available',
		'woocommerce_calculated_total',
		'woocommerce_cart_get_total',
	);

	foreach ( $GLOBALS['oko_test_hooks'] as $registered ) {
		if ( in_array( $registered['hook'], $forbidden, true ) ) {
			fail( 'split checkout hooks ' . $registered['hook'] . ', which decides what an order is charged' );
		}
	}

	assert_true( count( $GLOBALS['oko_test_hooks'] ) > 0, 'the class did register its own hooks' );
} );

it( 'stays out of the checkout entirely until the shop switches it on', function () {
	oko_test_set_settings( array() );
	( new Split_Checkout() )->initialize();

	// The settings panel is the one thing that must be there while the
	// feature is off — it is where the shop switches it on. Nothing else: not
	// a banner, not an AJAX endpoint, not a checkout hook.
	$registered = array_map( function ( $h ) { return $h['hook']; }, $GLOBALS['oko_test_hooks'] );
	sort( $registered );
	assert_same(
		array( 'admin_post_' . Split_Checkout::ACTION_SAVE_SETTINGS, 'okoskabet_after_settings_form' ),
		$registered,
		'only the settings panel while the feature is off'
	);
	assert_false( Split_Checkout::is_feature_enabled() );
} );

describe( 'Split checkout: its settings panel' );

it( 'saves its own settings and leaves the rest of the main settings alone', function () {
	// The panel writes into the same option as the main form, which holds the
	// API key and the webhook secret. A save here that rebuilt the option from
	// the panel's four fields would cost the shop its connection to Økoskabet.
	$GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'] = array(
		'_api_key'                  => 'kept-key',
		'_webhook_secret'           => 'kept-secret',
		'_hide_wc_order_comments'   => 'on',
		'_split_button_reduce_label' => 'Gammel tekst',
	);

	Split_Checkout::save_settings( array(
		'_split_checkout_enabled'   => 'on',
		'_split_button_split_label' => '  Del op i to  ',
		'_api_key'                  => 'should-not-be-written',
	) );

	$saved = $GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'];

	assert_same( 'kept-key', $saved['_api_key'], 'the API key is untouched, whatever the form sent' );
	assert_same( 'kept-secret', $saved['_webhook_secret'], 'the webhook secret is untouched' );
	assert_same( 'on', $saved['_hide_wc_order_comments'], 'a main-form setting is untouched' );

	assert_same( 'on', $saved['_split_checkout_enabled'], 'the feature is switched on' );
	assert_same( 'Del op i to', $saved['_split_button_split_label'], 'the wording is stored, trimmed' );
	assert_false( isset( $saved['_split_button_reduce_label'] ), 'a field left empty goes back to the built-in wording' );
} );

it( 'switches the feature off when the box is unticked', function () {
	$GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'] = array(
		'_split_checkout_enabled' => 'on',
	);

	// An unticked checkbox is not sent at all — that absence is the "off".
	Split_Checkout::save_settings( array() );

	$saved = $GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'];
	assert_false( isset( $saved['_split_checkout_enabled'] ), 'stored as no key, as the main form always did' );
} );

it( 'accepts nothing but "on" as switching the feature on', function () {
	Split_Checkout::save_settings( array( '_split_checkout_enabled' => 'yes please' ) );

	$saved = $GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'];
	assert_false( isset( $saved['_split_checkout_enabled'] ), 'anything else is off' );
} );

it( 'offers the same split to an ordinary checkout as to a pre-order', function () {
	// The ice is held to one December day and to no other, so an ordinary
	// checkout has nothing to offer it. The basket still splits: the carrots
	// travel now, the ice in December. Before, the customer standing in the
	// ordinary checkout was told to take the ice out of the basket, and only
	// found the split by pressing a button they had no reason to press.
	$december = oko_test_date( 80 );
	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Cornflakes', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array( 'label' => 'Julelevering', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( oko_test_date( 3 ), oko_test_date( 5 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );
	oko_test_set_pre_order( false );

	$groups = oko_split()->compute_split_groups();
	assert_same( 2, count( $groups ), 'two deliveries, not one delivery and a demand' );

	$modes = array();
	foreach ( $groups as $group ) {
		$modes[ implode( ',', oko_split_names( $group ) ) ] = $group['mode'] . '|' . $group['suggested_date'];
	}
	assert_same( 'normal|' . oko_test_date( 3 ), $modes['Cornflakes'], 'the cornflakes go the ordinary way, as soon as they can' );
	assert_same( 'pre_order|' . $december, $modes['Nougat ispinde'], 'and the ice is a pre-order for its one day' );
} );

it( 'lets the shop write the banner in its own words', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	$GLOBALS['oko_test_settings']['_split_banner_heading']   = 'Din kurv skal deles';
	$GLOBALS['oko_test_settings']['_split_banner_body']      = 'Sådan gør du hos os.';

	$banner = oko_split_render_banner();
	assert_contains( 'Din kurv skal deles', $banner, 'the shop headline' );
	assert_contains( 'Sådan gør du hos os.', $banner, 'and its own explanation' );
	assert_false(
		strpos( $banner, 'cannot all be delivered on the same day' ) !== false,
		'the built-in wording steps aside'
	);
} );

it( 'falls back to the built-in wording when the shop wrote nothing', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	$GLOBALS['oko_test_settings']['_split_banner_heading']   = '   ';

	assert_contains(
		'cannot all be delivered on the same day',
		oko_split_render_banner(),
		'whitespace is not a headline'
	);
} );

it( 'keeps the line breaks in an explanation the shop wrote', function () {
	$GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings'] = array();

	Split_Checkout::save_settings( array(
		'_split_checkout_enabled' => 'on',
		'_split_banner_body'      => "Første linje.\nAnden linje.",
	) );

	assert_same(
		"Første linje.\nAnden linje.",
		$GLOBALS['oko_test_options']['okoskabet-woocommerce-plugin-settings']['_split_banner_body'],
		'a sentence per line survives the save'
	);
} );

it( 'offers a way out of either delivery, so the customer is not cornered', function () {
	// Carrots now, ice in December. The list used to offer only "remove the
	// ice" — which is no help at all to the customer who came for the ice.
	$december = oko_test_date( 80 );
	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Cornflakes', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array( 'label' => 'Julelevering', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( oko_test_date( 3 ), oko_test_date( 5 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );
	oko_test_set_pre_order( false );

	$given_up = array();
	foreach ( oko_split()->compute_removal_options() as $option ) {
		$given_up[ implode( ',', $option['remove_names'] ) ] = $option['mode'];
	}

	assert_same( 'normal', $given_up['Nougat ispinde'] ?? '', 'keep the cornflakes, as before' );
	assert_same( 'pre_order', $given_up['Cornflakes'] ?? '', 'or keep the ice, as a pre-order' );
} );

it( 'puts the way to keep a delivery beside the delivery itself', function () {
	$december = oko_test_date( 80 );
	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Cornflakes', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'only_on_enabled' => true,
		'only_on'         => array(
			array( 'label' => 'Julelevering', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( oko_test_date( 3 ), oko_test_date( 5 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );
	oko_test_set_pre_order( false );
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	$GLOBALS['oko_test_settings']['_split_button_keep_label'] = 'Behold kun denne';

	$banner = oko_split_render_banner();

	// One button per delivery, each carrying the day it keeps — which is what
	// the server matches the customer's choice on.
	assert_same( 2, substr_count( $banner, 'oko-split-keep' ) - substr_count( $banner, '.oko-split-keep' ), 'a button on each delivery' );
	assert_contains( 'data-oko-keep="' . oko_test_date( 3 ) . '"', $banner, 'the ordinary delivery' );
	assert_contains( 'data-oko-keep="' . $december . '"', $banner, 'and the pre-order' );
	assert_contains( 'Behold kun denne', $banner, 'with the shop\'s own wording' );
} );

it( 'leaves the keep button off when there is only one delivery', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_APPLES ) );
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';

	assert_false(
		strpos( oko_split_render_banner(), 'data-oko-keep' ) !== false,
		'nothing to choose between'
	);
} );

describe( 'Split checkout: moving an item between the two deliveries' );

/** Carrots that cannot wait, oats that can, and a box tied to one December day. */
function oko_move_shop(): array {
	$december = oko_test_date( 80 );
	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Cornflakes', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'only_on_enabled'    => true,
		'only_on'            => array(
			array( 'label' => 'Julelevering', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
		// Everything but the ice can also be pre-ordered, right up to Christmas.
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Forudbestilling', 'from' => oko_test_date( 20 ), 'until' => oko_test_date( 90 ), 'enabled' => true, 'extend' => true, 'flip' => true, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( oko_test_date( 3 ), oko_test_date( 5 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );
	oko_test_set_pre_order( false );

	return array( 'december' => $december );
}

it( 'offers to move only what could travel the other way', function () {
	oko_move_shop();

	$split   = oko_split();
	$targets = $split->movable_targets( $split->compute_delivery_groups() );

	assert_true( isset( $targets['a'] ), 'the cornflakes can wait, so they can move' );
	assert_false( isset( $targets['b'] ), 'the ice has one day and one only' );
} );

it( 'puts the moved item in the delivery the customer chose', function () {
	$shop = oko_move_shop();

	$split   = oko_split();
	$targets = $split->movable_targets( $split->compute_delivery_groups() );
	$split->ajax_move_split_item_for_test( 'a', $targets['a'][0]['id'] );

	$groups = oko_split()->compute_delivery_groups();
	assert_same( 1, count( $groups ), 'one delivery now carries the basket' );
	assert_same( array( 'Cornflakes', 'Nougat ispinde' ), oko_split_names( $groups[0] ), 'both of them' );
	assert_same( 'pre_order', $groups[0]['mode'], 'as a pre-order' );
	assert_same( $shop['december'], $groups[0]['suggested_date'], 'on the day the ice is tied to' );
} );

it( 'forgets a move once the basket can no longer honour it', function () {
	oko_move_shop();

	$split   = oko_split();
	$targets = $split->movable_targets( $split->compute_delivery_groups() );
	$split->ajax_move_split_item_for_test( 'a', $targets['a'][0]['id'] );

	// The ice leaves the basket, and with it the December delivery the
	// cornflakes were moved into. What is left is an ordinary order.
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES ) );

	$groups = oko_split()->compute_delivery_groups();
	assert_same( 1, count( $groups ), 'one delivery' );
	assert_same( 'normal', $groups[0]['mode'], 'and it is an ordinary one again' );
} );

it( 'lets a move settle what kind of order the checkout is', function () {
	oko_move_shop();

	// Two deliveries: the question is still open.
	assert_same( null, oko_split()->mode_settled_by_moves(), 'nothing settled yet' );

	$split   = oko_split();
	$targets = $split->movable_targets( $split->compute_delivery_groups() );
	$split->ajax_move_split_item_for_test( 'a', $targets['a'][0]['id'] );

	// With the cornflakes sent to December, the basket is one pre-order — and
	// an ordinary checkout would have no day at all to show for it.
	assert_true( oko_split()->mode_settled_by_moves(), 'the basket is a pre-order now' );
} );

it( 'calls a basket that only shares a pre-order day what it is', function () {
	// Sausages that can travel now and can also wait; ice tied to one December
	// day. No ordinary day carries both — but December carries all of it.
	$december = oko_test_date( 80 );
	oko_test_add_product( OKO_SPLIT_CORNFLAKES, 'Grillpølser', array() );
	oko_test_add_product( OKO_SPLIT_ICE, 'Nougat ispinde', array( OKO_SPLIT_CAT_ICE ) );
	oko_test_set_merchant_days( 14 );
	oko_test_set_exceptions( array(
		'only_on_enabled'    => true,
		'only_on'            => array(
			array( 'label' => 'Julelevering', 'date' => $december, 'enabled' => true, 'flip' => false, 'categories' => array( OKO_SPLIT_CAT_ICE ), 'tags' => array() ),
		),
		'from_until_enabled' => true,
		'from_until'         => array(
			array( 'label' => 'Forudbestilling', 'from' => oko_test_date( 20 ), 'until' => oko_test_date( 90 ), 'enabled' => true, 'extend' => true, 'flip' => false, 'all' => true, 'categories' => array(), 'tags' => array() ),
		),
	) );
	oko_test_set_delivery_days( array( oko_test_date( 3 ), oko_test_date( 5 ), $december ) );
	oko_test_set_cart( array( 'a' => OKO_SPLIT_CORNFLAKES, 'b' => OKO_SPLIT_ICE ) );
	oko_test_set_pre_order( false );

	assert_true( oko_split()->basket_wants_pre_order(), 'the basket is a pre-order, not an impossibility' );
} );

it( 'leaves a basket that can be delivered today alone', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_APPLES ) );

	assert_false( oko_split()->basket_wants_pre_order(), 'an ordinary day carries it' );
} );

it( 'leaves a basket with no day at all to the split banner', function () {
	oko_split_weekday_shop();
	oko_test_set_cart( array( 'a' => OKO_SPLIT_MILK, 'b' => OKO_SPLIT_BREAD ) );

	// Monday and Wednesday, and nothing to pre-order: two deliveries, and the
	// banner is the one that has something to say about it.
	assert_false( oko_split()->basket_wants_pre_order(), 'not a pre-order either' );
} );
