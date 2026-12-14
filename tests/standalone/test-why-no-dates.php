<?php
/**
 * "No delivery days" says which item is the reason, when it is an order
 * deadline (Gaardmester, 14/12-2026: "shouldn't it say it is because there are
 * vegetables in it?").
 *
 * The deadlines all close at 00:01, so every day they cover is already closed
 * whenever the suite runs — except in the first minute after midnight.
 *
 * @package okoskabet_woocommerce_plugin
 */

// phpcs:disable

use okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions;

describe( 'No delivery days: which item, and why' );

const OKO_WHY_CAT_VEG  = 41;
const OKO_WHY_CAT_WED  = 42;
const OKO_WHY_CARROTS  = 401;
const OKO_WHY_SALAMI   = 402;
const OKO_WHY_CHEESE   = 403;

function oko_why_shop( array $more = array() ): void {
	oko_test_add_product( OKO_WHY_CARROTS, 'Gulerødder', array( OKO_WHY_CAT_VEG ) );
	oko_test_add_product( OKO_WHY_SALAMI, 'Salami', array() );
	oko_test_add_product( OKO_WHY_CHEESE, 'Ost', array( OKO_WHY_CAT_WED ) );
	oko_test_set_exceptions( array_merge( array(
		'cutoff_enabled' => true,
		'cutoff_rules'   => array(
			array( 'label' => 'Grønt', 'days' => 3, 'time' => '00:01', 'enabled' => true, 'flip' => false, 'categories' => array( OKO_WHY_CAT_VEG ), 'tags' => array() ),
		),
	), $more ) );
}

/** The rules the box shows for one product, by name. */
function oko_why_rules_for( array $explanation, string $name ): array {
	foreach ( $explanation['product_rules'] as $row ) {
		if ( $row['product_name'] === $name ) {
			return $row['rules'];
		}
	}
	return array();
}

it( 'names the item whose order deadline closed the days on offer', function () {
	oko_why_shop();
	$offered = array( oko_test_date( 1 ), oko_test_date( 2 ), oko_test_date( 3 ) );
	$exp     = Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS, OKO_WHY_SALAMI ), $offered );

	assert_true( $exp['has_exceptions'], 'the box explains' );
	assert_same( array( 'must be ordered by 00:01 3 days before delivery (Grønt)' ), oko_why_rules_for( $exp, 'Gulerødder' ), 'the carrots, and their deadline' );
	assert_same( array(), oko_why_rules_for( $exp, 'Salami' ), 'not the salami' );
	assert_true( strpos( $exp['summary'], 'order deadline has passed' ) !== false, 'and says it is a deadline: ' . $exp['summary'] );
} );

it( 'says nothing about a deadline that closed none of the days', function () {
	oko_why_shop();
	$offered = array( oko_test_date( 10 ), oko_test_date( 11 ) );
	$exp     = Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS, OKO_WHY_SALAMI ), $offered );

	assert_false( $exp['has_exceptions'], 'not the reason, so not named' );
} );

it( 'says nothing about a deadline when no day was offered at all', function () {
	// A postcode outside every zone: Økoskabet offers nothing, and no rule of
	// the shop's is to blame.
	oko_why_shop();
	assert_false( Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS ), array() )['has_exceptions'], 'the current wording stands' );
} );

it( 'keeps the conflicting-rules wording when another kind of rule is in play', function () {
	oko_why_shop( array(
		'weekdays_enabled' => true,
		'weekdays'         => array(
			3 => array( 'enabled' => true, 'flip' => false, 'categories' => array( OKO_WHY_CAT_WED ), 'tags' => array() ),
		),
	) );
	$exp = Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS, OKO_WHY_CHEESE ), array( oko_test_date( 1 ) ) );

	assert_same( 1, count( oko_why_rules_for( $exp, 'Gulerødder' ) ), 'the deadline on the carrots' );
	assert_same( 1, count( oko_why_rules_for( $exp, 'Ost' ) ), 'the weekday on the cheese' );
	assert_true( strpos( $exp['summary'], 'conflicting delivery rules' ) !== false, 'both kinds: ' . $exp['summary'] );
} );

it( 'words a one-day and a same-day deadline in plain words', function () {
	oko_why_shop( array(
		'cutoff_rules' => array(
			array( 'label' => '', 'days' => 1, 'time' => '00:01', 'enabled' => true, 'flip' => false, 'categories' => array( OKO_WHY_CAT_VEG ), 'tags' => array() ),
			array( 'label' => 'Ost', 'days' => 0, 'time' => '00:01', 'enabled' => true, 'flip' => false, 'categories' => array( OKO_WHY_CAT_WED ), 'tags' => array() ),
		),
	) );
	$exp = Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS, OKO_WHY_CHEESE ), array( oko_test_date( 0 ), oko_test_date( 1 ) ) );

	assert_same( array( 'must be ordered by 00:01 the day before delivery' ), oko_why_rules_for( $exp, 'Gulerødder' ), 'no label, no brackets' );
	assert_same( array( 'must be ordered by 00:01 on the day of delivery (Ost)' ), oko_why_rules_for( $exp, 'Ost' ), 'same day' );
} );

it( 'leaves the explaining to the split banner when split checkout is on', function () {
	oko_why_shop();
	$GLOBALS['oko_test_settings']['_split_checkout_enabled'] = 'on';
	assert_false( Delivery_Exceptions::explanation_for_cart( array( OKO_WHY_CARROTS ), array( oko_test_date( 1 ) ) )['has_exceptions'], 'as before' );
} );
