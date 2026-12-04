<?php

/**
 * A subscription renewal goes to Økoskabet with a delivery date of its own.
 *
 * WooCommerce Subscriptions makes a renewal order by itself, on a timer, with
 * nobody in the checkout to pick a date. It used to go to Økoskabet without
 * one and land among the unprocessable shipments, where somebody dated it by
 * hand — every renewal, every week. Halkær Ådal sells most of what they sell
 * as subscriptions, and Jonas Boyer, who builds their new shop, saw it first.
 *
 * Marc, 4 December 2026: the same weekday and the same shed as the
 * subscription's first order; for a home delivery the same weekday and the
 * same address. The date is the first coming delivery on that weekday that
 * the shop's delivery days allow for that shed or postcode — asked exactly as
 * the checkout asks, so the renewal is never given a day the checkout would
 * not have offered.
 *
 * And later the same day: "Hvis der ændres i et abonnement er det den sidste
 * rettelse der gælder." So the weekday and the shed are the subscription's
 * own as it stands now, and the first order's only where the subscription has
 * none. A subscription nobody has changed carries the first order's, copied
 * when it was made, so the two only differ once somebody has changed it.
 *
 * Never from the date the renewal carries. A renewal is a copy of the
 * subscription, so that date is the subscription's — the first delivery's, as
 * a rule, weeks or months gone by the time the renewal is made.
 *
 * When no date can be found — the shed is closed, the weekday is gone from the
 * shop's delivery days, Økoskabet could not be asked — the renewal goes
 * without one, as before, and the order says why. It is never dropped.
 *
 * Nothing here needs WooCommerce Subscriptions to be installed: whether an
 * order is a renewal, which order came first and which subscription it was
 * made from are asked through oko_subscription_first_order() and
 * oko_renewal_subscription(), which a test can answer instead.
 *
 * @package okoskabet_woocommerce_plugin
 */

/**
 * Meta holding the id of the order this plugin dated as a renewal.
 *
 * The same trick as OKO_SHIPMENT_REFERENCE_FOR_META: a renewal copies its
 * subscription's meta, so a mark that only said "dated" would be copied onto
 * the next renewal too. The id comes along in the copy unchanged, and a mark
 * whose id is not the order's own is not its own.
 */
const OKO_RENEWAL_DATED_FOR_META = '_okoskabet_renewal_dated_for';

/** Meta holding the id of the renewal the "sent without a date" note is on; same trick. */
const OKO_RENEWAL_UNDATED_FOR_META = '_okoskabet_renewal_undated_for';

/**
 * The subscription's first order, when this order is a renewal.
 *
 * Three answers, and the caller needs all three:
 *   - false:     not a renewal. Nothing about the order is changed.
 *   - null:      a renewal, but no first order to read a weekday from.
 *   - \WC_Order: the order the subscription started with.
 *
 * The first order is the subscription's parent. A subscription made by hand
 * or imported from another shop has none, and then the subscription itself
 * stands in: it was copied from the first order when it was made, and unlike
 * a renewal it is not copied again.
 *
 * Filtered through `okoskabet_subscription_first_order`, so the tests can say
 * what WooCommerce Subscriptions would have said without it installed.
 *
 * @param \WC_Order $order The order about to be sent.
 * @return \WC_Order|false|null
 */
function oko_subscription_first_order(\WC_Order $order)
{
	$first = false;

	if (function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order)) {
		$first         = null;
		$subscriptions = function_exists('wcs_get_subscriptions_for_renewal_order')
			? (array) wcs_get_subscriptions_for_renewal_order($order)
			: array();

		foreach ($subscriptions as $subscription) {
			if (! $subscription instanceof \WC_Order) {
				continue;
			}
			$parent = method_exists($subscription, 'get_parent') ? $subscription->get_parent() : false;
			$first  = $parent instanceof \WC_Order ? $parent : $subscription;
			break;
		}
	}

	return apply_filters('okoskabet_subscription_first_order', $first, $order);
}

/**
 * The subscription a renewal was made from, as it stands now; null when it
 * cannot be found.
 *
 * Its own delivery date and shed are the latest word on the subscription:
 * Marc, 4 December 2026, "Hvis der ændres i et abonnement er det den sidste
 * rettelse der gælder". The first order only speaks where the subscription
 * has nothing to say.
 *
 * Filtered through `okoskabet_renewal_subscription`, for the same reason as
 * oko_subscription_first_order().
 *
 * @param \WC_Order $order The renewal.
 */
function oko_renewal_subscription(\WC_Order $order): ?\WC_Order
{
	$found = null;

	if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
		foreach ((array) wcs_get_subscriptions_for_renewal_order($order) as $subscription) {
			if ($subscription instanceof \WC_Order) {
				$found = $subscription;
				break;
			}
		}
	}

	$found = apply_filters('okoskabet_renewal_subscription', $found, $order);

	return $found instanceof \WC_Order ? $found : null;
}

/**
 * Give a renewal a delivery date and shed, if it can be.
 *
 * Called on the send path, just before the shipment is built. Changes nothing
 * on an order that is not a renewal.
 *
 * Nothing in here may stop the shipment. A renewal sent without a date is
 * dated by hand; one that is not sent at all is a box nobody packs. So
 * anything thrown while working out the date sends the renewal without one,
 * with a note, as when no day is found — and anything thrown before it is
 * known to be a renewal leaves the order exactly as it would have gone before.
 *
 * @param \WC_Order           $order    The order about to be sent.
 * @param array<string,mixed> $merchant The account it is sent under.
 */
function oko_date_renewal_before_sending(\WC_Order $order, array $merchant): void
{
	try {
		$first = oko_subscription_first_order($order);
	} catch (\Throwable $e) {
		error_log('okoskabet_woocommerce_plugin: could not tell whether order ' . $order->get_id() . ' is a subscription renewal: ' . $e->getMessage());
		return;
	}
	if ($first === false) {
		return;
	}

	try {
		oko_date_a_renewal(
			$order,
			$first,
			static function (\WC_Order $renewal, string $shed_id) use ($merchant) {
				return oko_renewal_offered_dates($renewal, $shed_id, $merchant);
			},
			null,
			oko_renewal_subscription($order)
		);
	} catch (\Throwable $e) {
		error_log('okoskabet_woocommerce_plugin: could not date subscription renewal ' . $order->get_id() . ': ' . $e->getMessage());
		try {
			oko_renewal_goes_without_date($order, sprintf(
				/* translators: %s: the error. */
				__('the delivery date could not be worked out (%s)', O_TEXTDOMAIN),
				$e->getMessage()
			));
		} catch (\Throwable $again) {
			error_log('okoskabet_woocommerce_plugin: could not note it on renewal ' . $order->get_id() . ': ' . $again->getMessage());
		}
	}
}

/**
 * The decision itself, with the dates handed in.
 *
 * Kept apart from where the dates come from, so it can be tested without
 * WordPress, an API key or WooCommerce Subscriptions.
 *
 * The latest word wins: the subscription's own date and shed, as it stands
 * now, and the first order's where the subscription has none. A subscription
 * nobody has changed carries the first order's, copied when it was made, so
 * the two only differ once somebody has changed it.
 *
 * @param \WC_Order                                      $order         The renewal.
 * @param \WC_Order|false|null                           $first         As oko_subscription_first_order() answers.
 * @param callable(\WC_Order,string):(string[]|false|null) $offered_dates The days the checkout would offer this
 *                                                      order: for the shed named, or for its address when
 *                                                      the shed is ''. False when the shed is not among
 *                                                      those offered for the address; null when Økoskabet
 *                                                      could not be asked.
 * @param string|null                                    $today         Y-m-d; today in the shop's timezone when null.
 * @param \WC_Order|null                                 $subscription  As oko_renewal_subscription() answers.
 */
function oko_date_a_renewal(\WC_Order $order, $first, callable $offered_dates, ?string $today = null, ?\WC_Order $subscription = null): void
{
	if ($first === false) {
		return;
	}

	$today = $today ?? (new \DateTimeImmutable('today', wp_timezone()))->format('Y-m-d');

	// A shed copied onto a renewal that is not delivered to a shed would send
	// it to the shed, dated or not: the shipment reads any shed on the order as
	// the place to deliver to. A subscription moved from a shed to home
	// delivery carries the old shed along in the copy.
	$dropped_shed = oko_renewal_drop_copied_shed($order);

	$first_date = $first instanceof \WC_Order
		? oko_renewal_date((string) $first->get_meta('_billing_okoskabet_delivery_date', true))
		: null;
	$own_date   = $subscription instanceof \WC_Order
		? oko_renewal_date((string) $subscription->get_meta('_billing_okoskabet_delivery_date', true))
		: null;
	// The day the subscription is delivered on: its own, or the first order's.
	$source_date = $own_date ?? $first_date;
	// What a copy can be, and what the renewal must come after.
	$latest = max(
		$first_date !== null ? $first_date->format('Y-m-d') : '',
		$own_date !== null ? $own_date->format('Y-m-d') : ''
	);

	// A date that is still to come is left alone when it is not a copy: one we
	// gave this very renewal (a resend after a failure must not move a delivery
	// the customer has been told about), or one somebody set by hand. A copy is
	// the subscription's or the first order's date, so it is never after both;
	// with neither to hold it against, a date still to come can only have been
	// put there. A date already gone is no use whoever wrote it.
	$current = oko_renewal_date((string) $order->get_meta('_billing_okoskabet_delivery_date', true));
	$current = $current !== null ? $current->format('Y-m-d') : '';
	if ($current !== '' && $current >= $today) {
		$dated_for = $order->get_meta(OKO_RENEWAL_DATED_FOR_META, true);
		$ours      = is_numeric($dated_for) && (int) $dated_for === $order->get_id();
		if ($ours || $latest === '' || $current > $latest) {
			if ($dropped_shed) {
				$order->save();
			}
			return;
		}
	}

	if (! $first instanceof \WC_Order && $subscription === null) {
		oko_renewal_goes_without_date($order, __('the subscription\'s first order could not be found', O_TEXTDOMAIN));
		return;
	}

	if ($source_date === null) {
		oko_renewal_goes_without_date($order, __('neither the subscription nor its first order has a delivery date to take the weekday from', O_TEXTDOMAIN));
		return;
	}

	if (oko_renewal_has_method($order, 'hey_okoskabet_shipping_store_pickup')) {
		oko_renewal_goes_without_date($order, __('a collection from the shop is not dated automatically', O_TEXTDOMAIN));
		return;
	}

	// The shed follows the renewal's own shipping line, which is the
	// subscription's: a subscription moved to home delivery goes home. A shed
	// renewal goes to the subscription's shed as it stands now; then to the
	// one copied onto the renewal, which is the subscription's as it stood
	// when the renewal was made; and only then to the first order's.
	$is_shed = oko_renewal_has_method($order, 'hey_okoskabet_shipping_shed');
	$shed_id = '';
	if ($is_shed) {
		foreach (array($subscription, $order, $first instanceof \WC_Order ? $first : null) as $holder) {
			$shed_id = $holder instanceof \WC_Order ? trim((string) $holder->get_meta('_billing_okoskabet_shed_id', true)) : '';
			if ($shed_id !== '') {
				break;
			}
		}
		if ($shed_id === '') {
			oko_renewal_goes_without_date($order, __('there is no shed to deliver it to', O_TEXTDOMAIN));
			return;
		}
	}

	$weekday = (int) $source_date->format('w');

	$dates = $offered_dates($order, $shed_id);
	if ($dates === null) {
		oko_renewal_goes_without_date($order, __('Økoskabet could not be asked for delivery days', O_TEXTDOMAIN));
		return;
	}
	if ($dates === false) {
		oko_renewal_goes_without_date($order, sprintf(
			/* translators: 1: shed id, 2: postcode. */
			__('shed %1$s is not among the sheds offered for postcode %2$s', O_TEXTDOMAIN),
			$shed_id,
			oko_renewal_postcode($order)
		));
		return;
	}

	// After the first order's own delivery, so the renewal does not land on
	// it. Not after the subscription's date: a subscription set to deliver
	// from a coming Thursday should be given that Thursday.
	// And not before the subscription's own date, when that is still to come.
	$after = $first_date !== null ? $first_date->format('Y-m-d') : '';
	$from  = max($today, $own_date !== null ? $own_date->format('Y-m-d') : '');
	$date  = oko_renewal_first_date_on_weekday($dates, $weekday, $from, $after);
	if ($date === null) {
		oko_renewal_goes_without_date($order, sprintf(
			/* translators: 1: weekday, 2: shed id or postcode. */
			__('no %1$s (the subscription\'s delivery day) is open for delivery to %2$s', O_TEXTDOMAIN),
			oko_renewal_weekday_name($source_date),
			$shed_id !== '' ? $shed_id : oko_renewal_postcode($order)
		));
		return;
	}

	$order->update_meta_data('_billing_okoskabet_delivery_date', $date);
	if ($is_shed) {
		$order->update_meta_data('_billing_okoskabet_shed_id', $shed_id);
	}
	$order->update_meta_data(OKO_RENEWAL_DATED_FOR_META, (string) $order->get_id());
	$order->add_order_note(sprintf(
		/* translators: 1: delivery date, 2: weekday. */
		__('Subscription renewal: delivery date set to %1$s, a %2$s, the subscription\'s delivery day', O_TEXTDOMAIN),
		$date,
		oko_renewal_weekday_name($source_date)
	));
	$order->save();
}

/**
 * Take a copied shed off a renewal that is not delivered to a shed.
 *
 * @return bool Whether there was one to take off.
 */
function oko_renewal_drop_copied_shed(\WC_Order $order): bool
{
	if (oko_renewal_has_method($order, 'hey_okoskabet_shipping_shed')
		|| trim((string) $order->get_meta('_billing_okoskabet_shed_id', true)) === '') {
		return false;
	}
	$order->delete_meta_data('_billing_okoskabet_shed_id');

	return true;
}

/**
 * The earliest of the offered days that falls on the weekday, is not past, and
 * comes after the first order's own delivery ('' for none).
 *
 * After it, not on it: a weekly subscription whose first order was booked a
 * fortnight ahead renews before that first delivery has happened, and the
 * nearest such weekday would then be the first delivery's own day — two boxes
 * on one doorstep.
 *
 * @param string[] $dates   Y-m-d days, in any order.
 * @param int      $weekday 0 = Sunday … 6 = Saturday.
 */
function oko_renewal_first_date_on_weekday(array $dates, int $weekday, string $today, string $after): ?string
{
	$candidates = array();
	foreach ($dates as $date) {
		$day = is_string($date) ? oko_renewal_date($date) : null;
		if ($day === null || (int) $day->format('w') !== $weekday) {
			continue;
		}
		$ymd = $day->format('Y-m-d');
		if ($ymd >= $today && $ymd > $after) {
			$candidates[] = $ymd;
		}
	}
	sort($candidates);

	return $candidates[0] ?? null;
}

/**
 * The days the checkout would offer this renewal, asked the way the checkout
 * asks: the same endpoints, under the order's own account, for its goods, and
 * through the shop's own delivery rules. Never a pre-order's days.
 *
 * For a shed, the days of that shed in the list Økoskabet gives for the
 * renewal's address — the list the customer picked it from. A shed no longer
 * in that list has no days.
 *
 * @param array<string,mixed> $merchant
 * @return string[]|false|null False when the shed is not in the list; null when
 *                             Økoskabet could not be asked.
 */
function oko_renewal_offered_dates(\WC_Order $order, string $shed_id, array $merchant)
{
	$postcode = oko_renewal_postcode($order);
	if ($postcode === '' || ! class_exists('\\okoskabet_woocommerce_plugin\\Rest\\OkoRest')) {
		return null;
	}

	$product_ids = array();
	foreach ($order->get_items() as $item) {
		if ($item instanceof \WC_Order_Item_Product && $item->get_product_id() > 0) {
			$product_ids[] = (int) $item->get_product_id();
		}
	}

	$request = new \WP_REST_Request('GET');
	$request->set_param('zip', $postcode);
	$request->set_param('product_ids', implode(',', array_unique($product_ids)));
	$request->set_param('pre_order', '0');
	if (! empty($merchant['id'])) {
		$request->set_param('merchant_id', (string) $merchant['id']);
	}

	if ($shed_id === '') {
		$response = \okoskabet_woocommerce_plugin\Rest\OkoRest::home_delivery_response($request);
		$results  = $response instanceof \WP_REST_Response ? ($response->get_data()['results'] ?? null) : null;
		if (! is_array($results) || ! array_key_exists('delivery_dates', $results)) {
			return null;
		}

		return array_values(array_filter((array) $results['delivery_dates'], 'is_string'));
	}

	$request->set_param('address', trim((string) $order->get_shipping_address_1()) !== ''
		? (string) $order->get_shipping_address_1()
		: (string) $order->get_billing_address_1());
	$response = (new \okoskabet_woocommerce_plugin\Rest\OkoRest())->get_sheds($request);
	$results  = $response instanceof \WP_REST_Response ? ($response->get_data()['results'] ?? null) : null;
	if (! is_array($results) || ! is_array($results['sheds'] ?? null)) {
		return null;
	}

	foreach ($results['sheds'] as $shed) {
		if (is_array($shed) && (string) ($shed['id'] ?? '') === $shed_id) {
			return array_values(array_filter((array) ($shed['delivery_dates'] ?? array()), 'is_string'));
		}
	}

	return false;
}

/**
 * Send the renewal without a date, and say why on the order.
 *
 * A copied date goes too: it is the first order's, long past, and sent as it
 * stands it would put the renewal on a day that has been and gone instead of
 * among the shipments somebody dates by hand.
 */
function oko_renewal_goes_without_date(\WC_Order $order, string $why): void
{
	$order->delete_meta_data('_billing_okoskabet_delivery_date');
	oko_renewal_drop_copied_shed($order);

	// Said once. A renewal whose sending failed is sent again, and the same
	// reason a second and third time is noise in the order's history.
	$noted = $order->get_meta(OKO_RENEWAL_UNDATED_FOR_META, true);
	if (! is_numeric($noted) || (int) $noted !== $order->get_id()) {
		$order->update_meta_data(OKO_RENEWAL_UNDATED_FOR_META, (string) $order->get_id());
		$order->add_order_note(sprintf(
			/* translators: %s: why no date could be found. */
			__('Subscription renewal sent to Økoskabet without a delivery date: %s. Økoskabet dates it by hand.', O_TEXTDOMAIN),
			$why
		));
	}
	$order->save();
}

/** Whether the renewal's shipping line is this method of ours. */
function oko_renewal_has_method(\WC_Order $order, string $method_id): bool
{
	foreach ($order->get_shipping_methods() as $method) {
		if ($method->get_method_id() === $method_id) {
			return true;
		}
	}

	return false;
}

/** The postcode the renewal is delivered to, or billed to when it has none. */
function oko_renewal_postcode(\WC_Order $order): string
{
	$postcode = trim((string) $order->get_shipping_postcode());

	return $postcode !== '' ? $postcode : trim((string) $order->get_billing_postcode());
}

/** A Y-m-d date as a day in the shop's timezone, or null for anything else. */
function oko_renewal_date(string $value): ?\DateTimeImmutable
{
	$day = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), wp_timezone());

	return $day instanceof \DateTimeImmutable && $day->format('Y-m-d') === trim($value) ? $day : null;
}

/** The weekday's name, in the shop's language. */
function oko_renewal_weekday_name(\DateTimeImmutable $day): string
{
	return (string) wp_date('l', $day->getTimestamp(), wp_timezone());
}
