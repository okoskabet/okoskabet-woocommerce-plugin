<?php
/**
 * Økoskabet WooCommerce Plugin — Split Checkout integration.
 *
 * When a cart contains products whose delivery rules are mutually
 * incompatible (so no single delivery date works for all items), we
 * split checkout into N sequential orders — one per delivery date.
 *
 * Flow:
 *   1. On checkout page load, detect if a split is needed.
 *   2. If needed, render a banner above the checkout form listing the
 *      delivery groups and offering the customer two ways out:
 *        - "Opdel levering i to" — one order per delivery day (this class);
 *        - "Tøm fra kurven" — take the few items out of the basket that
 *          stand in the way, and everything else goes out together.
 *      Both button labels are the shop's to edit in the settings.
 *   3. The PHP `woocommerce_checkout_process` hook blocks order
 *      submission until either (a) no split is needed, or (b) the
 *      customer picked one of the two and the cart now holds only the
 *      items for the current step.
 *   4. When the customer picks the split, an AJAX endpoint stores the
 *      remaining groups in the WC session and replaces the cart with only
 *      the first group's items. When they pick the other button, the named
 *      items leave the cart and checkout carries on as usual.
 *   5. On the WooCommerce thank-you page, if there are pending groups
 *      in session, we show a "Order next delivery" banner. Clicking it
 *      restores the next group's items to the cart and redirects back
 *      to checkout.
 *   6. Each order is fully independent — no parent/child link, no
 *      payment coordination, no completion rollup. Each order
 *      gets a `_oko_split_token` post_meta (UUID v4) and a
 *      `_oko_split_step` (1, 2, 3...) so an admin can reconstruct
 *      the relationship by querying.
 *
 *      Independent also means each order pays its own shipping and its own
 *      packaging fee. That is intended, not an oversight: two deliveries are
 *      two vans and two boxes, and the second order is an ordinary
 *      WooCommerce order whose cart computes both from scratch. Nothing here
 *      suppresses the second charge, and nothing should start to.
 *
 * Out of scope for the MVP — see CHANGELOG.md and ROADMAP.md:
 *   - Email reminder if customer abandons mid-flow
 *   - Admin UI showing "this order is part of a split"
 *   - Custom emails that mention the split
 *   - Stock-rollback if step N fails after step N-1 succeeded
 *
 * @package okoskabet_woocommerce_plugin
 * @since   1.3.0
 */

namespace okoskabet_woocommerce_plugin\Integrations;

use okoskabet_woocommerce_plugin\Engine\Base;

class Split_Checkout extends Base {

	/** WC session key holding the active split state. */
	const SESSION_KEY = 'oko_split_state';

	/** Where the customer's moves between deliveries live, until they order. */
	const MOVES_KEY = 'oko_split_moves';

	/**
	 * And what those moves decided the order is, when they left one delivery.
	 *
	 * Written where the groups are already known, and read by the checkout on
	 * every later page. It cannot be worked out on the way in: the grouping
	 * asks what kind of order this is, so asking the grouping would be asking
	 * the question with the answer.
	 */
	const MOVES_MODE_KEY = 'oko_split_moves_mode';

	/** Hidden checkbox field name on checkout form. */
	const ACK_FIELD = 'oko_split_acknowledged';

	/** Post meta keys on each split order. */
	const META_TOKEN = '_oko_split_token';
	const META_STEP  = '_oko_split_step';
	const META_TOTAL = '_oko_split_total_steps';
	const META_MODE  = '_oko_split_mode';

	/**
	 * The two kinds of order a group can be. A split can now run across them —
	 * a pre-order for what can be held until December, an ordinary delivery for
	 * the rest of the basket this week — and each part keeps its own kind, its
	 * own date and its own fee.
	 */
	const MODE_PRE_ORDER = 'pre_order';
	const MODE_NORMAL    = 'normal';

	/** admin-post action behind the settings panel's save button. */
	const ACTION_SAVE_SETTINGS = 'oko_save_split_checkout';

	/** Who may change the panel — the same as every other extra on the page. */
	const SETTINGS_CAPABILITY = 'manage_woocommerce';

	/**
	 * The settings the panel owns, and the only ones its save touches.
	 *
	 * They stay in the plugin's main settings option, where they have been
	 * since the feature arrived: the panel moved on the page, the data did not.
	 * A shop that updates keeps what it had, and every reader —
	 * is_feature_enabled(), the button labels — keeps reading the same keys.
	 */
	const SETTING_KEYS = array(
		'_split_checkout_enabled',
		'_split_button_split_label',
		'_split_button_split_label_many',
		'_split_button_reduce_label',
		'_split_button_keep_label',
		'_split_banner_heading',
		'_split_banner_body',
		'_split_banner_heading_pre_order',
		'_split_banner_body_pre_order',
	);

	public function initialize() {
		parent::initialize();

		// The settings panel has to be there while the feature is off too —
		// it is where a shop switches it on. Priority 12 puts it straight
		// under the delivery exceptions (10) and above the packaging fee (15).
		add_action( 'okoskabet_after_settings_form', array( $this, 'render_settings_section' ), 12 );
		add_action( 'admin_post_' . self::ACTION_SAVE_SETTINGS, array( $this, 'handle_settings_save' ) );

		if ( ! $this->is_feature_enabled() ) {
			return;
		}

		// Render the conflict banner on checkout.
		add_action( 'woocommerce_before_checkout_form', array( $this, 'maybe_render_banner' ), 5 );

		// Block submission until acknowledged + cart is reduced to current step.
		add_action( 'woocommerce_checkout_process', array( $this, 'maybe_block_submission' ) );

		// Tag the order with split-token meta when it's the active step.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order_with_split_meta' ), 10, 2 );

		// Land each step in the kind of order it is. Priority 20 so it runs
		// after oko_checkout_starts_without_last_orders_choice() has blanked
		// the field, which is the right default everywhere but mid-split.
		add_filter( 'woocommerce_checkout_get_value', array( $this, 'checkout_value_for_step' ), 20, 2 );

		// AJAX endpoints to start, resume, and cancel a split.
		add_action( 'wp_ajax_oko_start_split',        array( $this, 'ajax_start_split' ) );
		add_action( 'wp_ajax_nopriv_oko_start_split', array( $this, 'ajax_start_split' ) );
		add_action( 'wp_ajax_oko_resume_split',        array( $this, 'ajax_resume_split' ) );
		add_action( 'wp_ajax_nopriv_oko_resume_split', array( $this, 'ajax_resume_split' ) );
		add_action( 'wp_ajax_oko_cancel_split',        array( $this, 'ajax_cancel_split' ) );
		add_action( 'wp_ajax_nopriv_oko_cancel_split', array( $this, 'ajax_cancel_split' ) );
		add_action( 'wp_ajax_oko_move_split_item',        array( $this, 'ajax_move_split_item' ) );
		add_action( 'wp_ajax_nopriv_oko_move_split_item', array( $this, 'ajax_move_split_item' ) );
		add_action( 'wp_ajax_oko_reduce_split',        array( $this, 'ajax_reduce_split' ) );
		add_action( 'wp_ajax_nopriv_oko_reduce_split', array( $this, 'ajax_reduce_split' ) );

		// Show "next delivery" banner ABOVE the order details on thank-you
		// page. We hook woocommerce_before_thankyou which fires before WC's
		// own "Thank you, your order has been received" headline + order
		// summary table — so the customer sees our banner first and is not
		// distracted by order details for the order they just placed when
		// they still have another to book.
		add_action( 'woocommerce_before_thankyou', array( $this, 'maybe_render_thankyou_banner' ), 5 );

		// Advance state once an order from the current step is created.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_order_processed' ), 10, 1 );
	}

	// ---------------------------------------------------------------------
	// Detection
	// ---------------------------------------------------------------------

	/**
	 * Is the split-checkout feature enabled in the plugin settings?
	 *
	 * Default is OFF. Merchants must explicitly opt in. When OFF, this
	 * class does not register any hooks and the legacy
	 * `Delivery_Exceptions` overlay is what the customer sees instead.
	 *
	 * Exposed as static so the Delivery_Exceptions filter can also check
	 * it (and skip the explanation overlay when the split-banner will
	 * cover the same UX).
	 */
	public static function is_feature_enabled(): bool {
		$settings = function_exists( 'o_get_settings' ) ? o_get_settings() : array();
		if ( ! is_array( $settings ) ) { return false; }
		$flag = $settings['_split_checkout_enabled'] ?? '';
		return $flag === 'on';
	}

	/**
	 * The days Økoskabet will deliver a single product to this customer.
	 *
	 * Økoskabet decides which days exist for an address; the merchant's
	 * exception rules only ever narrow that list. Asking the delivery-day
	 * endpoint — the same one the date picker asks, through the same function —
	 * is therefore the only way to get a date this class may put in front of a
	 * customer.
	 *
	 * An earlier version built its own 365-day calendar and ran the exception
	 * rules over that. Every date it produced was a guess. On Gaardmester's
	 * staging it offered "Levering 1 (17. september)" — the day the page
	 * happened to be loaded, and not a day the shop drives on at all — because
	 * no rule happened to forbid it. The rules say which of the shop's days a
	 * product may use; they cannot conjure a day the shop does not deliver on,
	 * and neither may we.
	 *
	 * Null when the question cannot be answered at all, which is not the same
	 * as "no days" — see oko_home_delivery_dates().
	 *
	 * Protected so a test can stand in for Økoskabet.
	 *
	 * @return string[]|null Sorted Y-m-d dates, or null when unanswerable.
	 */
	protected function delivery_days_for_product( int $product_id, bool $pre_order = false ): ?array {
		return $this->delivery_days_for_cart( array( $product_id ), $pre_order );
	}

	/**
	 * The days these products can be delivered on together.
	 *
	 * Asked of Økoskabet the same way the checkout's own date picker asks it,
	 * so a basket and the banner that talks about it cannot disagree.
	 *
	 * @param int[] $product_ids
	 */
	protected function delivery_days_for_cart( array $product_ids, bool $pre_order = false ): ?array {
		if ( ! function_exists( 'oko_home_delivery_dates' ) ) {
			return null;
		}

		$postcode = $this->customer_postcode();
		if ( $postcode === '' ) {
			return null;
		}

		$product_ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );
		if ( empty( $product_ids ) ) {
			return null;
		}
		sort( $product_ids );

		// One question per basket per mode per request. The banner, the removal
		// options and the submission guard all ask the same thing during a
		// single checkout render, and every miss is a round trip to Økoskabet.
		static $cache = array();
		$key = $postcode . '|' . implode( ',', $product_ids ) . '|' . ( $pre_order ? 'pre' : 'normal' );
		if ( ! array_key_exists( $key, $cache ) ) {
			$cache[ $key ] = \oko_home_delivery_dates( $postcode, $product_ids, $pre_order );
		}

		return $cache[ $key ];
	}

	/**
	 * Is the customer looking at pre-order days rather than ordinary ones?
	 *
	 * While a split is running, the step decides: step one may be the pre-order
	 * and step two the ordinary delivery, and each has to render as the kind of
	 * order it is regardless of which button the customer last pressed.
	 */
	private function is_pre_order_mode(): bool {
		$state = $this->get_state();
		if ( ! empty( $state['split_token'] ) ) {
			$mode = $state['groups'][ (int) ( $state['current_step'] ?? 0 ) - 1 ]['mode'] ?? null;
			if ( $mode !== null ) {
				return $mode === self::MODE_PRE_ORDER;
			}
		}

		// An action fired from the banner says which checkout it came from. Its
		// nonce is checked before anything is read, and without it the request
		// would be answered as an ordinary order — which is not the basket the
		// customer was looking at, so their choice would match nothing.
		// phpcs:ignore WordPress.Security.NonceVerification -- checked by the handler before this is read.
		if ( isset( $_POST['oko_pre_order'] ) ) {
			return (string) wp_unslash( $_POST['oko_pre_order'] ) === '1'; // phpcs:ignore
		}

		return function_exists( 'oko_pre_order_checkout_requested' ) && \oko_pre_order_checkout_requested();
	}

	/**
	 * The products in the basket right now.
	 *
	 * @return int[]
	 */
	private function cart_product_ids(): array {
		$ids = array();

		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$pid = (int) ( $item['product_id'] ?? 0 );
				if ( $pid > 0 ) {
					$ids[] = $pid;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/** Where the customer is having this delivered, as far as we know yet. */
	private function customer_postcode(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return '';
		}
		$postcode = trim( (string) WC()->customer->get_shipping_postcode() );
		if ( $postcode === '' ) {
			$postcode = trim( (string) WC()->customer->get_billing_postcode() );
		}

		return $postcode;
	}

	/**
	 * Every cart line with the kind of order it would have to travel as, and
	 * the days available to it that way.
	 *
	 * In an ordinary checkout that is simply each line's delivery days. In a
	 * pre-order it is the more interesting question, and the one the checkout
	 * used to duck: a customer who presses Forudbestilling means the whole
	 * basket, but only some goods can be pre-ordered. Rather than leaving them
	 * with no dates and no explanation — which is what a Gaardmester basket of
	 * cornflakes, Pak Choi and nougat ispinde got, plus a 50 kr fee — we work
	 * out which lines can be pre-ordered and put the rest on their ordinary
	 * days. The split then runs across the two kinds of order, not just across
	 * two dates.
	 *
	 * Empty when there is nothing to work out, and empty too when we cannot
	 * find out: with no answer from Økoskabet there is no honest banner to
	 * draw, so we draw none and leave the date picker to tell the customer
	 * what it finds. A banner full of invented dates is worse than no banner.
	 *
	 * @return array<string, array{mode:string, dates:string[]}> keyed by cart item key
	 */
	private function lines_with_modes(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return array();
		}

		// With no delivery rules configured at all, every product can go on
		// every day Økoskabet offers, so the cart never needs splitting. Saying
		// so up front keeps the cost of this feature at zero for the shops that
		// have not switched any rule on — which is most of them, and who would
		// otherwise pay for a round trip per product on every checkout render.
		if ( ! \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::is_in_use() ) {
			return array();
		}

		$pre_order_mode = $this->is_pre_order_mode();
		$out            = array();

		// Whether anything here could be pre-ordered at all. When nothing can,
		// there is only one kind of delivery to be had, nothing to move between,
		// and no reason to ask Økoskabet twice per product.
		$product_ids = $this->cart_product_ids();
		$two_kinds   = \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::cart_has_pre_order_days( $product_ids );

		// In a pre-order, ask about the basket as a whole before asking about
		// its lines. The date picker asks exactly this, and a line with no
		// pre-order rules of its own does not narrow the answer: it has no
		// window it must be held in, so it can travel on whichever day the rest
		// is being held for. Asking line by line reads that silence as "cannot
		// be pre-ordered" and pushes the line into an ordinary delivery, which
		// splits a basket the checkout was willing to deliver in one go and
		// charges the customer a second delivery for it.
		//
		// A line that must never be held — fresh produce on the shop's
		// "cannot be pre-ordered" list — still empties this answer, so a basket
		// holding one is split exactly as before.
		if ( $pre_order_mode ) {
			$together = $this->delivery_days_for_cart( $product_ids, true );
			if ( ! empty( $together ) ) {
				foreach ( WC()->cart->get_cart() as $key => $item ) {
					if ( (int) ( $item['product_id'] ?? 0 ) > 0 ) {
						$out[ $key ] = array( 'mode' => self::MODE_PRE_ORDER, 'dates' => $together );
					}
				}

				return $out;
			}
		}

		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$pid = (int) ( $item['product_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}

			if ( $pre_order_mode ) {
				$pre_days = $this->delivery_days_for_product( $pid, true );
				if ( $pre_days === null ) {
					return array();
				}
				if ( ! empty( $pre_days ) ) {
					$out[ $key ] = array( 'mode' => self::MODE_PRE_ORDER, 'dates' => $pre_days );
					continue;
				}
				// Nothing to pre-order here, so this line travels the ordinary
				// way — which is the whole reason the basket needs splitting.
			}

			$days = $this->delivery_days_for_product( $pid, false );
			if ( $days === null ) {
				return array();
			}

			// The mirror of the case above: an ordinary checkout holding
			// something that can only be pre-ordered. Without this the line has
			// no day at all, the basket cannot be split, and the only way on is
			// to take the goods out — while the very same basket splits cleanly
			// once the customer has pressed the pre-order button. The offer
			// should not depend on which side of that button they stand.
			if ( empty( $days ) && ! $pre_order_mode ) {
				$pre_days = $this->delivery_days_for_product( $pid, true );
				if ( $pre_days === null ) {
					return array();
				}
				if ( ! empty( $pre_days ) ) {
					$out[ $key ] = array( 'mode' => self::MODE_PRE_ORDER, 'dates' => $pre_days );
					continue;
				}
			}

			$out[ $key ] = array( 'mode' => self::MODE_NORMAL, 'dates' => $days );
		}

		// The days each line would have as the OTHER kind of delivery. Oats can
		// travel now and can also wait for December; carrots cannot wait at all.
		// This is what says which items the customer may move between the two.
		if ( $two_kinds ) {
			foreach ( $out as $key => $line ) {
				$pid = (int) ( WC()->cart->get_cart()[ $key ]['product_id'] ?? 0 );
				if ( $pid <= 0 ) {
					continue;
				}
				$alt_mode = $line['mode'] === self::MODE_PRE_ORDER ? self::MODE_NORMAL : self::MODE_PRE_ORDER;
				$alt      = $this->delivery_days_for_product( $pid, $alt_mode === self::MODE_PRE_ORDER );
				if ( ! empty( $alt ) ) {
					$out[ $key ]['alt_mode']  = $alt_mode;
					$out[ $key ]['alt_dates'] = $alt;
				}
			}
		}

		return $out;
	}

	/** The days this line could go out on as the given kind of delivery. */
	private static function line_dates_for_mode( array $line, string $mode ): array {
		if ( ( $line['mode'] ?? '' ) === $mode ) {
			return (array) ( $line['dates'] ?? array() );
		}
		if ( ( $line['alt_mode'] ?? '' ) === $mode ) {
			return (array) ( $line['alt_dates'] ?? array() );
		}

		return array();
	}

	/** What the customer has moved where: cart key => "mode|date". */
	private function moves(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}

		return (array) WC()->session->get( self::MOVES_KEY, array() );
	}

	private function set_moves( array $moves ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::MOVES_KEY, $moves );
		}
	}

	public function clear_moves(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( self::MOVES_KEY );
			WC()->session->__unset( self::MOVES_MODE_KEY );
		}
	}

	/**
	 * What the customer's arrangement decided: true for a pre-order, false for
	 * an ordinary order, null when they have arranged nothing that settles it.
	 *
	 * Reads only the session, so the checkout can ask it while working out what
	 * kind of order it is.
	 */
	public static function settled_mode(): ?bool {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}

		$stored = WC()->session->get( self::MOVES_MODE_KEY, null );

		// Only for the basket it was made for. An arrangement outlives the
		// basket in the session, and without this a customer who sent their
		// cornflakes to December and then came back with something else would
		// meet an ordinary checkout opening as a pre-order, fee and all.
		if ( ! is_array( $stored ) || ( $stored['cart'] ?? '' ) !== self::cart_signature() ) {
			return null;
		}

		$mode = (string) ( $stored['mode'] ?? '' );

		return $mode === '' ? null : ( $mode === self::MODE_PRE_ORDER );
	}

	/** The basket's lines, as a fingerprint an arrangement can be checked against. */
	private static function cart_signature(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$keys = array_map( 'strval', array_keys( WC()->cart->get_cart() ) );
		sort( $keys );

		return md5( implode( ',', $keys ) );
	}

	/** Forget the arrangement, but keep nothing about it half-remembered. */
	public static function forget_settled_mode(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( self::MOVES_KEY );
			WC()->session->__unset( self::MOVES_MODE_KEY );
		}
	}

	/**
	 * Whether this basket is a pre-order before anyone has said anything.
	 *
	 * Sausages that can travel now and ice tied to 10 December have no ordinary
	 * day between them — but they do share 10 December as a pre-order. That is
	 * not a basket that cannot be delivered; it is a basket that has to wait,
	 * and the checkout should open as the pre-order it is, with the ordinary
	 * button still there for a customer who would rather split it.
	 *
	 * False when an ordinary order works, and false when neither kind has a day
	 * the whole basket shares — that one belongs to the split banner.
	 *
	 * Answered from the products' own days, never from the current mode: this
	 * is read while the checkout is working out what mode it is in.
	 */
	public function basket_wants_pre_order(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return false;
		}
		if ( ! \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::is_in_use() ) {
			return false;
		}

		$product_ids = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$pid = (int) ( $item['product_id'] ?? 0 );
			if ( $pid > 0 ) {
				$product_ids[] = $pid;
			}
		}
		// Nothing to wait for: an ordinary order is the only kind there is.
		if ( ! \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::cart_has_pre_order_days( $product_ids ) ) {
			return false;
		}

		// The basket travels together today, so there is nothing to decide.
		if ( ! empty( $this->shared_days( $product_ids, false ) ) ) {
			return false;
		}

		return ! empty( $this->shared_days( $product_ids, true ) );
	}

	/**
	 * The days every one of these products could go out on, as one kind of
	 * order. Empty when they share none — or when Økoskabet could not be asked,
	 * which is not the same thing but leads to the same careful answer.
	 *
	 * @param int[] $product_ids
	 * @return string[]
	 */
	private function shared_days( array $product_ids, bool $pre_order ): array {
		$shared = null;
		foreach ( array_unique( $product_ids ) as $pid ) {
			$days = $this->delivery_days_for_product( (int) $pid, $pre_order );
			if ( $days === null ) {
				return array();
			}
			$shared = $shared === null ? $days : array_values( array_intersect( $shared, $days ) );
			if ( empty( $shared ) ) {
				return array();
			}
		}

		return (array) $shared;
	}

	/**
	 * Whether the arrangement has settled what kind of order this is: true for
	 * a pre-order, false for an ordinary one, null while the basket still needs
	 * more than one delivery and the question is open.
	 *
	 * Moving the last ordinary item in with a pre-order answers it — and the
	 * checkout has to follow, or the customer is left on a page with no date.
	 */
	public function mode_settled_by_moves(): ?bool {
		$groups = $this->compute_delivery_groups();
		if ( count( $groups ) !== 1 ) {
			return null;
		}

		return ( $groups[0]['mode'] ?? self::MODE_NORMAL ) === self::MODE_PRE_ORDER;
	}

	/**
	 * The checkout, as a pre-order, as an ordinary order, or with nothing said.
	 * Not oko_checkout_url_for_mode(): that lives in the plugin's front-end
	 * functions, which an admin-ajax request need not have loaded.
	 */
	private static function checkout_url( ?bool $pre_order ): string {
		$url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );
		$url = remove_query_arg( 'oko_pre_order', $url );

		return $pre_order === null ? $url : add_query_arg( 'oko_pre_order', $pre_order ? '1' : '0', $url );
	}

	/** A group's name in a move: the kind of delivery and the day it is on. */
	private static function group_id( array $group ): string {
		return (string) ( $group['mode'] ?? '' ) . '|' . (string) ( $group['date'] ?? $group['suggested_date'] ?? '' );
	}

	/**
	 * Move the lines the customer asked to move, and work out what each group
	 * can be delivered on afterwards. A move that no longer fits — the basket
	 * changed, or the day it pointed at is gone — is quietly dropped rather
	 * than obeyed: the groups on screen have to be ones that can be booked.
	 *
	 * @param array<int, array> $groups Raw groups: keys, date, dates, mode.
	 * @param array<string, array> $lines From lines_with_modes().
	 * @return array<int, array>
	 */
	private function apply_moves( array $groups, array $lines ): array {
		$moves = $this->moves();
		if ( empty( $moves ) ) {
			return $groups;
		}

		foreach ( $moves as $key => $target ) {
			if ( ! isset( $lines[ $key ] ) || ! is_string( $target ) ) {
				continue;
			}
			$moved = self::with_line_moved( $groups, $lines, (string) $key, $target );
			if ( $moved !== null ) {
				$groups = $moved;
			}
		}

		return $groups;
	}

	/**
	 * One move applied to a copy of the groups, or null when it cannot be: the
	 * target is gone, the line cannot travel on that day, or what is left of
	 * the group the line came from would have no day at all.
	 *
	 * @return array<int, array>|null
	 */
	private static function with_line_moved( array $groups, array $lines, string $key, string $target ): ?array {
		$to = null;
		foreach ( $groups as $i => $group ) {
			if ( self::group_id( $group ) === $target ) {
				$to = $i;
				break;
			}
		}
		if ( $to === null ) {
			return null;
		}

		$mode = (string) $groups[ $to ]['mode'];
		$days = self::line_dates_for_mode( $lines[ $key ], $mode );
		if ( empty( $days ) ) {
			return null;
		}

		foreach ( $groups as $i => $group ) {
			$groups[ $i ]['keys'] = array_values( array_diff( (array) $group['keys'], array( $key ) ) );
		}
		$groups[ $to ]['keys'][] = $key;

		// Every group has to keep a day the whole of it shares, or the move has
		// made an offer nobody can accept.
		foreach ( $groups as $i => $group ) {
			if ( empty( $group['keys'] ) ) {
				unset( $groups[ $i ] );
				continue;
			}
			$shared = null;
			foreach ( $group['keys'] as $member ) {
				$member_days = self::line_dates_for_mode( $lines[ $member ], (string) $group['mode'] );
				$shared      = $shared === null
					? $member_days
					: array_values( array_intersect( $shared, $member_days ) );
			}
			if ( empty( $shared ) ) {
				return null;
			}
			sort( $shared );
			$groups[ $i ]['dates'] = $shared;
			$groups[ $i ]['date']  = $shared[0];
		}

		return array_values( $groups );
	}

	/**
	 * For each cart line, the groups it could be moved to — by group id, as the
	 * buttons in the banner name them. A line that can only travel one way, or
	 * a basket with nothing to move it to, gets nothing.
	 *
	 * @param array<int, array> $groups Decorated groups, in display order.
	 * @return array<string, array<int, array{id:string, index:int}>>
	 */
	public function movable_targets( array $groups ): array {
		$lines = $this->lines_with_modes();
		$out   = array();
		if ( count( $groups ) < 2 ) {
			return $out;
		}

		foreach ( $groups as $index => $group ) {
			foreach ( (array) $group['keys'] as $key ) {
				if ( ! isset( $lines[ $key ] ) ) {
					continue;
				}
				foreach ( $groups as $other_index => $other ) {
					if ( $other_index === $index || ( $other['mode'] ?? '' ) === '' ) {
						continue;
					}
					$days = self::line_dates_for_mode( $lines[ $key ], (string) $other['mode'] );
					if ( ! in_array( (string) $other['suggested_date'], $days, true ) ) {
						continue;
					}
					$out[ $key ][] = array(
						'id'    => (string) ( $other['mode'] ) . '|' . (string) $other['suggested_date'],
						'index' => (int) $other_index + 1,
						// The delivery as the customer reads it above — "Levering 1",
						// "Forudbestilling 2" — so the button names what they see.
						'label' => $this->group_heading( $other, (int) $other_index + 1 ),
					);
				}
			}
		}

		return $out;
	}

	/**
	 * Split the current cart into as few delivery days as it can be delivered in.
	 *
	 * Always returns what the cart needs, even when that is a single group —
	 * callers that only care about conflicts use compute_split_groups().
	 *
	 * The grouping is greedy by coverage: take the date that can carry the most
	 * of the remaining lines, give that date those lines, repeat. Ties go to the
	 * earlier date, so the answer is the same on every render — important,
	 * because the customer is shown these groups and then clicks a button that
	 * recomputes them.
	 *
	 * The obvious alternative — walk the lines and drop each into the first
	 * group it fits — is what this replaces. It gave different answers depending
	 * on cart order and routinely reported three deliveries where two would do,
	 * because a line that could have bridged two groups had already been spent
	 * on the first one it touched.
	 *
	 * Lines that have NO deliverable date at all (a from/until window that has
	 * closed, say) cannot be helped by any split. They are gathered into one
	 * final group with an empty date, which is what hides the split button:
	 * there is no day to book that group on. The "remove these" options still
	 * list them, which is the way out.
	 *
	 * Each group has shape:
	 *   [
	 *     'keys'           => [ <cart_item_key>, ... ],
	 *     'items'          => [ <cart_item_key> => <full cart_item array>, ... ],
	 *     'product_ids'    => [ id, id, ... ],
	 *     'product_names'  => [ 'Mælk', 'Brød', ... ],
	 *     'suggested_date' => 'YYYY-MM-DD',  // '' when nothing can carry it
	 *     'possible_dates' => [ 'YYYY-MM-DD', ... ],  // every day that would do
	 *     'mode'           => 'pre_order' | 'normal' | '',
	 *   ]
	 *
	 * @return array<int, array>
	 */
	public function compute_delivery_groups(): array {
		$lines = $this->lines_with_modes();
		if ( empty( $lines ) ) {
			return array();
		}

		// A pre-order and an ordinary delivery are different kinds of order, so
		// they are grouped apart even when they could fall on the same day. One
		// order cannot be half pre-ordered.
		$undeliverable = array();
		$by_mode       = array();
		foreach ( $lines as $key => $line ) {
			if ( empty( $line['dates'] ) ) {
				$undeliverable[] = $key;
				continue;
			}
			$by_mode[ $line['mode'] ][ $key ] = $line['dates'];
		}

		$groups = array();
		foreach ( $by_mode as $mode => $remaining ) {
			foreach ( $this->group_by_coverage( $remaining ) as $group ) {
				$groups[] = array(
					'keys'  => $group['keys'],
					'date'  => $group['date'],
					'dates' => $group['dates'],
					'mode'  => (string) $mode,
				);
			}
		}

		// Chronological, so the customer reads them in the order they happen.
		usort( $groups, function ( $a, $b ) {
			return strcmp( (string) $a['date'], (string) $b['date'] );
		} );

		$groups = $this->apply_moves( $groups, $lines );

		// Moving can empty a group, and then the order of the rest is stale.
		usort( $groups, function ( $a, $b ) {
			return strcmp( (string) $a['date'], (string) $b['date'] );
		} );

		if ( ! empty( $undeliverable ) ) {
			$groups[] = array( 'keys' => $undeliverable, 'date' => '', 'dates' => array(), 'mode' => '' );
		}

		return array_map( function ( array $group ): array {
			return $this->decorate_group( $group['keys'], (string) $group['date'], (string) $group['mode'], (array) $group['dates'] );
		}, $groups );
	}

	/**
	 * Pack lines into as few days as they will go: take the day that carries
	 * the most of what is left, give it those lines, repeat.
	 *
	 * Ties go to the earlier day, so the answer is the same on every render —
	 * which matters, because the customer is shown these groups and then
	 * presses a button that works them out again.
	 *
	 * @param  array<string, string[]> $remaining cart item key => its days
	 * @return array<int, array{keys:string[], date:string}>
	 */
	private function group_by_coverage( array $remaining ): array {
		$groups = array();

		while ( ! empty( $remaining ) ) {
			// How many of the remaining lines each candidate date can carry.
			$coverage = array();
			foreach ( $remaining as $dates ) {
				foreach ( $dates as $date ) {
					$coverage[ $date ] = ( $coverage[ $date ] ?? 0 ) + 1;
				}
			}

			// Best date: most lines carried, earliest date breaking the tie.
			// ksort first so the tie-break falls out of the walk order.
			ksort( $coverage );
			$best      = '';
			$best_hits = 0;
			foreach ( $coverage as $date => $hits ) {
				if ( $hits > $best_hits ) {
					$best      = (string) $date;
					$best_hits = $hits;
				}
			}

			$keys   = array();
			$shared = null;
			foreach ( $remaining as $key => $dates ) {
				if ( in_array( $best, $dates, true ) ) {
					$keys[] = $key;
					// Every day this whole group could go out on, not only the
					// one we picked. What the customer may be told about the
					// group depends on how many there turn out to be.
					$shared = $shared === null ? $dates : array_values( array_intersect( $shared, $dates ) );
					unset( $remaining[ $key ] );
				}
			}

			$groups[] = array( 'keys' => $keys, 'date' => $best, 'dates' => (array) $shared );
		}

		return $groups;
	}

	/**
	 * Attach the product names and ids a group needs to be shown and re-added.
	 *
	 * @param string[] $keys Cart item keys.
	 * @param string   $date Y-m-d, or '' when the group has no deliverable day.
	 * @param string   $mode Which kind of order this group would be.
	 * @param string[] $dates Every day the whole group could go out on.
	 */
	private function decorate_group( array $keys, string $date, string $mode = self::MODE_NORMAL, array $dates = array() ): array {
		$cart_items    = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart() : array();
		$items_full    = array();
		$product_ids   = array();
		$product_names = array();

		foreach ( $keys as $key ) {
			if ( ! isset( $cart_items[ $key ] ) ) {
				continue;
			}
			$items_full[ $key ] = $cart_items[ $key ];
			$pid                = (int) ( $cart_items[ $key ]['product_id'] ?? 0 );
			if ( $pid > 0 ) {
				$product_ids[] = $pid;
				$prod          = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
				if ( $prod ) {
					$product_names[] = $prod->get_name();
				}
			}
		}

		return array(
			'keys'           => array_values( $keys ),
			'items'          => $items_full,
			'product_ids'    => array_values( array_unique( $product_ids ) ),
			'product_names'  => array_values( array_unique( $product_names ) ),
			'suggested_date' => $date,
			'possible_dates' => array_values( $dates ),
			'mode'           => $mode,
		);
	}

	/**
	 * The delivery groups when — and only when — the cart needs more than one.
	 *
	 * Empty array means one delivery day covers everything, which is the normal
	 * case and the one where this whole feature stays out of the way.
	 *
	 * @return array<int, array>
	 */
	public function compute_split_groups(): array {
		$groups = $this->compute_delivery_groups();

		return count( $groups ) < 2 ? array() : $groups;
	}

	/**
	 * Can every group the cart needs actually be booked?
	 *
	 * False when a line has no deliverable day at all — splitting would then
	 * produce an order the customer cannot pick a date for, so we don't offer it.
	 *
	 * @param array<int, array> $groups
	 */
	/**
	 * Does this split cross the two kinds of order — part pre-order, part
	 * ordinary delivery? That is a different thing to explain than a basket
	 * that simply needs two days.
	 *
	 * @param array<int, array> $groups
	 */
	private function groups_mix_modes( array $groups ): bool {
		$modes = array();
		foreach ( $groups as $group ) {
			$mode = (string) ( $group['mode'] ?? '' );
			if ( $mode !== '' ) {
				$modes[ $mode ] = true;
			}
		}

		return count( $modes ) > 1;
	}

	private function groups_are_bookable( array $groups ): bool {
		foreach ( $groups as $group ) {
			if ( (string) ( $group['suggested_date'] ?? '' ) === '' ) {
				return false;
			}
		}

		return ! empty( $groups );
	}

	// ---------------------------------------------------------------------
	// "Remove these and the rest travels together"
	// ---------------------------------------------------------------------

	/**
	 * The ways to get the whole remaining cart onto ONE delivery day.
	 *
	 * One option per delivery day the cart's groups point at. For each of those
	 * days we ask the *whole* cart — not just that day's group — which lines can
	 * make it, because a line that the grouping already spent on an earlier day
	 * may well be deliverable on this one too, and asking again keeps the
	 * "remove" list as short as it honestly can be.
	 *
	 * Options are sorted by how much they cost the customer: fewest items
	 * removed first, then the earliest delivery. No two of them can ask for the
	 * same items: each day keeps at least its own group, the groups share no
	 * lines, so the lists differ by construction.
	 *
	 * Each option has shape:
	 *   [
	 *     'date'          => 'YYYY-MM-DD',
	 *     'date_label'    => 'den 22. september 2026',
	 *     'remove_keys'   => [ <cart_item_key>, ... ],
	 *     'remove_names'  => [ 'Mælk', ... ],
	 *     'keep_names'    => [ 'Brød', ... ],
	 *     'mode'          => 'pre_order' | 'normal',
	 *     'text'          => 'Fjern Mælk, så kan resten leveres sammen den …',
	 *   ]
	 *
	 * Only days of the kind of order the customer is actually placing are
	 * offered. In a pre-order that means the pre-order days alone: the customer
	 * pressed Forudbestilling, and "remove these two and the rest can be
	 * delivered on Wednesday" would quietly take them back out of it. The way
	 * back to an ordinary order is the ordinary-order button, not a line in
	 * this list.
	 *
	 * @return array<int, array>
	 */
	public function compute_removal_options(): array {
		$lines = $this->lines_with_modes();
		if ( empty( $lines ) ) {
			return array();
		}

		// One candidate per delivery the basket would otherwise need, each with
		// the kind of order it is — both kinds, always. A basket split into a
		// melon now and a roast in December must be able to give up either
		// side, or whoever came for the roast is cornered, and whoever came for
		// the melon cannot have it on its own.
		//
		// Which of them the customer is SHOWN still depends on where they are:
		// the list under "take items out" keeps to the kind of order they asked
		// for, so it never quietly takes a pre-order away from them, while the
		// button beside each delivery may offer either — there it is the
		// delivery itself they are pointing at.
		$candidates = array();
		foreach ( $this->compute_delivery_groups() as $group ) {
			$date = (string) ( $group['suggested_date'] ?? '' );
			$mode = (string) ( $group['mode'] ?? self::MODE_NORMAL );
			if ( $date === '' ) {
				continue;
			}
			// The keys the group actually shows, so a line the customer moved
			// into this delivery counts as part of it. Matching only on the
			// line's own mode and dates would throw out what they just moved
			// in: they press "keep only this" on the delivery they built, and
			// the thing they built it out of is removed.
			$candidates[ $date ] = array(
				'mode' => $mode,
				'keys' => (array) ( $group['keys'] ?? array() ),
			);
		}

		$options = array();
		foreach ( $candidates as $date => $candidate ) {
			$mode   = (string) $candidate['mode'];
			$keep   = array();
			$remove = array();
			foreach ( $lines as $key => $line ) {
				// Either the customer put it in this delivery, or it can travel
				// on this day AS this kind of order. In a pre-order, a line that
				// has ordinary days but no pre-order day is what has to go.
				if ( in_array( $key, $candidate['keys'], true )
					|| ( $line['mode'] === $mode && in_array( $date, $line['dates'], true ) ) ) {
					$keep[] = $key;
				} else {
					$remove[] = $key;
				}
			}

			// Nothing to remove means this day already carries the cart, and
			// nothing to keep means the option empties the basket. Neither is
			// an offer worth making.
			if ( empty( $remove ) || empty( $keep ) ) {
				continue;
			}

			// Every day the kept items could go out on together, so the offer
			// can promise a day only where there is exactly one to promise.
			$shared = null;
			foreach ( $keep as $key ) {
				// The days this line has in the delivery's own kind of order,
				// which is not the same list as the one it was sorted under.
				$days   = self::line_dates_for_mode( $lines[ $key ], $mode );
				$shared = $shared === null
					? $days
					: array_values( array_intersect( $shared, $days ) );
			}

			$options[] = array(
				'date'           => (string) $date,
				'date_label'     => \okoskabet_woocommerce_plugin\Integrations\Delivery_Exceptions::format_date_human( (string) $date ),
				'possible_dates' => array_values( (array) $shared ),
				'mode'           => $mode,
				'remove_keys'    => $remove,
				'remove_names'   => $this->names_for_keys( $remove ),
				'keep_names'     => $this->names_for_keys( $keep ),
			);
		}

		// Cheapest first: fewest items given up, then the soonest delivery.
		usort( $options, function ( $a, $b ) {
			$by_cost = count( $a['remove_keys'] ) <=> count( $b['remove_keys'] );
			return $by_cost !== 0 ? $by_cost : strcmp( $a['date'], $b['date'] );
		} );

		foreach ( $options as $i => $option ) {
			$names     = self::format_name_list( $option['remove_names'] );
			$pre_order = $option['mode'] === self::MODE_PRE_ORDER;
			// What the offer can honestly promise is that the rest travels
			// together. Naming a day on top of that is only true when the kept
			// items have exactly one day left between them; otherwise the day
			// printed was the soonest of several and the customer still chooses.
			$one_day = count( $option['possible_dates'] ) === 1;

			if ( ! $one_day ) {
				$options[ $i ]['text'] = $pre_order
					/* translators: %s = product names ("Mælk og Brød") */
					? sprintf( __( 'Remove %s, and the rest can be pre-ordered together', O_TEXTDOMAIN ), $names )
					/* translators: %s = product names ("Mælk og Brød") */
					: sprintf( __( 'Remove %s, and the rest can be delivered together', O_TEXTDOMAIN ), $names );
				continue;
			}

			$options[ $i ]['text'] = $pre_order
				? sprintf(
					/* translators: 1 = product names ("Mælk og Brød"), 2 = date ("den 10. december 2026") */
					__( 'Remove %1$s, and the rest can be pre-ordered together for %2$s', O_TEXTDOMAIN ),
					$names,
					$option['date_label']
				)
				: sprintf(
					/* translators: 1 = product names ("Mælk og Brød"), 2 = date ("den 22. september 2026") */
					__( 'Remove %1$s, and the rest can be delivered together on %2$s', O_TEXTDOMAIN ),
					$names,
					$option['date_label']
				);
		}

		return $options;
	}

	/**
	 * Product names for a set of cart item keys, in cart order and de-duplicated.
	 *
	 * @param string[] $keys
	 * @return string[]
	 */
	private function names_for_keys( array $keys ): array {
		$cart_items = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart() : array();
		$names      = array();
		foreach ( $keys as $key ) {
			$pid = (int) ( $cart_items[ $key ]['product_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$prod = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
			if ( $prod ) {
				$names[] = $prod->get_name();
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Join names the way a person writes a list: "Mælk, Brød og Smør".
	 *
	 * @param string[] $names
	 */
	public static function format_name_list( array $names ): string {
		$names = array_values( array_filter( $names, function ( $n ) { return (string) $n !== ''; } ) );
		if ( empty( $names ) ) {
			return '';
		}
		if ( count( $names ) === 1 ) {
			return $names[0];
		}
		$last = array_pop( $names );

		return implode( ', ', $names ) . ' ' . __( 'and', O_TEXTDOMAIN ) . ' ' . $last;
	}

	// ---------------------------------------------------------------------
	// Button wording (shop-editable)
	// ---------------------------------------------------------------------

	/** Plugin settings, or an empty array before the plugin is configured. */
	private static function settings(): array {
		$settings = function_exists( 'o_get_settings' ) ? o_get_settings() : array();

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * What the "split it up" button says.
	 *
	 * Two deliveries get their own wording because that is what nearly every
	 * conflicting cart needs and "i to" reads far better than a number. Three or
	 * more falls back to a counted phrase — promising "i to" when the shop is
	 * about to ask for three orders would be a lie the customer finds out about
	 * one order in.
	 *
	 * @param int $group_count How many deliveries the cart needs.
	 */
	public static function split_button_label( int $group_count ): string {
		$settings = self::settings();

		if ( $group_count <= 2 ) {
			$label = trim( (string) ( $settings['_split_button_split_label'] ?? '' ) );
			return $label !== '' ? $label : __( 'Split the delivery in two', O_TEXTDOMAIN );
		}

		$template = trim( (string) ( $settings['_split_button_split_label_many'] ?? '' ) );
		if ( $template === '' ) {
			/* translators: %d = number of separate deliveries */
			$template = __( 'Split into %d deliveries', O_TEXTDOMAIN );
		}

		// A shop that drops the %d gets its wording verbatim rather than a
		// PHP warning, so a typo in a settings field cannot break a checkout.
		return strpos( $template, '%d' ) === false ? $template : sprintf( $template, $group_count );
	}

	/** What the "take things out of the basket" button says. */
	/**
	 * What the button beside each delivery says — the one that keeps that
	 * delivery and takes the rest out of the basket.
	 */
	public static function keep_button_label(): string {
		$label = trim( (string) ( self::settings()['_split_button_keep_label'] ?? '' ) );

		return $label !== '' ? $label : __( 'Keep only this one', O_TEXTDOMAIN );
	}

	/**
	 * The banner's headline and its explanation, as the shop wrote them or as
	 * they read out of the box. Two baskets need two stories: one that cannot
	 * travel on a single day, and one where only part of it can be pre-ordered.
	 *
	 * @param bool $mixes_modes Whether the basket crosses pre-order and ordinary.
	 */
	public static function banner_heading( bool $mixes_modes ): string {
		$key   = $mixes_modes ? '_split_banner_heading_pre_order' : '_split_banner_heading';
		$shop  = trim( (string) ( self::settings()[ $key ] ?? '' ) );
		if ( $shop !== '' ) {
			return $shop;
		}

		return $mixes_modes
			? __( 'Only part of your basket can be pre-ordered', O_TEXTDOMAIN )
			// The whole of it, in one line, and true without naming a single
			// day — which is what the list below no longer does.
			: __( 'Your items cannot all be delivered on the same day', O_TEXTDOMAIN );
	}

	/** The paragraph under that headline. See banner_heading(). */
	public static function banner_body( bool $mixes_modes ): string {
		$key  = $mixes_modes ? '_split_banner_body_pre_order' : '_split_banner_body';
		$shop = trim( (string) ( self::settings()[ $key ] ?? '' ) );
		if ( $shop !== '' ) {
			return $shop;
		}

		return $mixes_modes
			? __( 'You can split the order into a pre-order for the items that can be held, and an ordinary delivery for the rest — each with its own date and its own fee. Or take the items that cannot be pre-ordered out of the basket. Choose below.', O_TEXTDOMAIN )
			: __( 'You can split the order so each part is delivered on its own day, or take a few items out of the basket so everything else arrives together. Choose below.', O_TEXTDOMAIN );
	}

	public static function reduce_button_label(): string {
		$label = trim( (string) ( self::settings()['_split_button_reduce_label'] ?? '' ) );

		return $label !== '' ? $label : __( 'Empty from the basket', O_TEXTDOMAIN );
	}

	// ---------------------------------------------------------------------
	// Settings panel
	// ---------------------------------------------------------------------

	/**
	 * The feature's own panel on the settings page, among the other extras.
	 *
	 * It used to be four fields at the bottom of the main form, under
	 * "Webhook & Betaling", where nobody looking for it would look. It is an
	 * extra a shop chooses — like the delivery exceptions it works on top of —
	 * so it sits with them, and the main form is left holding what every shop
	 * needs.
	 */
	public function render_settings_section(): void {
		if ( ! current_user_can( self::SETTINGS_CAPABILITY ) ) {
			return;
		}

		$settings = self::settings();
		$value    = function ( string $key ) use ( $settings ): string {
			return (string) ( $settings[ $key ] ?? '' );
		};
		$saved = isset( $_GET['oko_split_saved'] ) && $_GET['oko_split_saved'] === '1'; // phpcs:ignore WordPress.Security.NonceVerification

		$texts = array(
			'_split_button_split_label'      => array(
				__( 'Button: split the delivery', O_TEXTDOMAIN ),
				__( 'What the first button says when the basket needs exactly two delivery days. The customer orders the first delivery now and the rest straight after. Leave empty for "Opdel levering i to".', O_TEXTDOMAIN ),
				'Opdel levering i to',
			),
			'_split_button_split_label_many' => array(
				__( 'Button: split into more than two', O_TEXTDOMAIN ),
				__( 'What that button says when the basket needs three or more delivery days, where "i to" would not be true. Write %d where the number belongs. Leave empty for "Opdel levering i 3 leveringer".', O_TEXTDOMAIN ),
				'Opdel levering i %d leveringer',
			),
			'_split_button_keep_label'       => array(
				__( 'Button: keep only this delivery', O_TEXTDOMAIN ),
				__( 'What the small button beside each delivery says. It keeps that delivery and takes the other items out of the basket. Leave empty for "Behold kun denne".', O_TEXTDOMAIN ),
				'Behold kun denne',
			),
			'_split_banner_heading'          => array(
				__( 'Headline: the basket needs more than one day', O_TEXTDOMAIN ),
				__( 'The headline above the two buttons when the items in the basket cannot be delivered on the same day. Leave empty for "Varerne i din kurv kan ikke leveres på samme dag".', O_TEXTDOMAIN ),
				'Varerne i din kurv kan ikke leveres på samme dag',
			),
			'_split_banner_body'             => array(
				__( 'Text under that headline', O_TEXTDOMAIN ),
				__( 'What the customer is being offered, in your own words. Leave empty for the built-in wording.', O_TEXTDOMAIN ),
				'Du kan dele ordren op, så hver del leveres på sin egen dag, eller tage et par varer ud af kurven, så alt det andet kommer samlet. Vælg nedenfor.',
				true,
			),
			'_split_banner_heading_pre_order' => array(
				__( 'Headline: only part of the basket can be pre-ordered', O_TEXTDOMAIN ),
				__( 'The headline when the basket crosses a pre-order and an ordinary delivery. Leave empty for "Kun en del af din kurv kan forudbestilles".', O_TEXTDOMAIN ),
				'Kun en del af din kurv kan forudbestilles',
			),
			'_split_banner_body_pre_order'   => array(
				__( 'Text under that headline', O_TEXTDOMAIN ),
				__( 'The same, for the pre-order case. Leave empty for the built-in wording.', O_TEXTDOMAIN ),
				'Du kan dele ordren op i en forudbestilling på de varer, der kan gemmes, og en almindelig levering på resten — hver med sin egen dato og sit eget gebyr. Eller du kan tage de varer ud af kurven, der ikke kan forudbestilles. Vælg nedenfor.',
				true,
			),
			'_split_button_reduce_label'     => array(
				__( 'Button: take items out of the basket', O_TEXTDOMAIN ),
				__( 'What the second button says. It shows the customer which items to give up for the rest of the basket to be delivered on one day, with the date, and removes them when they choose. Leave empty for "Tøm fra kurven".', O_TEXTDOMAIN ),
				'Tøm fra kurven',
			),
		);
		?>
		<div id="okoskabet-split-checkout" style="margin-top:32px;">
			<h2><?php esc_html_e( 'Split delivery', O_TEXTDOMAIN ); ?></h2>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Split delivery saved.', O_TEXTDOMAIN ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION_SAVE_SETTINGS ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE_SETTINGS ); ?>" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Allow split checkout', O_TEXTDOMAIN ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="_split_checkout_enabled" value="on" <?php checked( $value( '_split_checkout_enabled' ), 'on' ); ?> />
								<?php esc_html_e( 'When ON: a basket that cannot be delivered on one day gets two buttons at checkout — split it into one order per delivery day, or take the items in the way out of the basket so the rest is delivered together. Each part-order is an ordinary order and pays its own shipping and packaging fee. When OFF: a notice tells the customer to remove items so they all share at least one delivery date.', O_TEXTDOMAIN ); ?>
							</label>
						</td>
					</tr>
					<?php foreach ( $texts as $key => $field ) : ?>
						<?php list( $label, $help, $placeholder ) = $field; ?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( 'oko' . $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td>
								<?php if ( ! empty( $field[3] ) ) : ?>
									<textarea class="large-text" rows="3" id="<?php echo esc_attr( 'oko' . $key ); ?>" name="<?php echo esc_attr( $key ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>"><?php echo esc_textarea( $value( $key ) ); ?></textarea>
								<?php else : ?>
									<input type="text" class="regular-text" id="<?php echo esc_attr( 'oko' . $key ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value( $key ) ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" />
								<?php endif; ?>
								<p class="description"><?php echo esc_html( $help ); ?></p>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<?php submit_button( __( 'Save split delivery', O_TEXTDOMAIN ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	public function handle_settings_save(): void {
		if ( ! current_user_can( self::SETTINGS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have access.', O_TEXTDOMAIN ) );
		}
		check_admin_referer( self::ACTION_SAVE_SETTINGS );

		self::save_settings( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		wp_safe_redirect(
			add_query_arg(
				array( 'page' => O_TEXTDOMAIN, 'oko_split_saved' => '1' ),
				admin_url( 'admin.php' )
			) . '#okoskabet-split-checkout'
		);
		exit;
	}

	/**
	 * Write the panel's four settings into the main settings option, and
	 * nothing else.
	 *
	 * The option also holds the API key, the webhook secret and every other
	 * setting on the main form, so this reads the whole row and changes only
	 * its own keys — a save here must never be able to cost a shop its
	 * connection to Økoskabet.
	 *
	 * An empty value is stored the way the main form always stored it: as no
	 * key at all. Every reader already treats a missing key as "off" or "use
	 * the built-in wording".
	 *
	 * @param array $posted The submitted form, already unslashed.
	 */
	public static function save_settings( array $posted ): void {
		$option_key = O_TEXTDOMAIN . '-settings';
		$option     = (array) get_option( $option_key, array() );

		foreach ( self::SETTING_KEYS as $key ) {
			$raw = $posted[ $key ] ?? '';
			if ( $key === '_split_checkout_enabled' ) {
				$value = $raw === 'on' ? 'on' : '';
			} elseif ( substr( $key, -5 ) === '_body' || substr( $key, -15 ) === '_body_pre_order' ) {
				// The explanations run to a couple of sentences and may hold
				// line breaks, which sanitize_text_field() would eat.
				$value = sanitize_textarea_field( is_string( $raw ) ? $raw : '' );
			} else {
				$value = sanitize_text_field( is_string( $raw ) ? $raw : '' );
			}

			if ( $value === '' ) {
				unset( $option[ $key ] );
			} else {
				$option[ $key ] = $value;
			}
		}

		update_option( $option_key, $option );
	}

	// ---------------------------------------------------------------------
	// State management
	// ---------------------------------------------------------------------

	private function get_state(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) { return array(); }
		$state = WC()->session->get( self::SESSION_KEY, array() );
		return is_array( $state ) ? $state : array();
	}

	private function set_state( array $state ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) { return; }
		WC()->session->set( self::SESSION_KEY, $state );
	}

	/**
	 * Both the split in progress and the arrangement that led to it. Once an
	 * order is placed or the split is abandoned, yesterday's moves would only
	 * rearrange the next basket behind the customer's back.
	 */
	private function clear_state(): void {
		$this->clear_moves();
		if ( ! function_exists( 'WC' ) || ! WC()->session ) { return; }
		WC()->session->__unset( self::SESSION_KEY );
	}

	private function is_split_active(): bool {
		$state = $this->get_state();
		return ! empty( $state['split_token'] );
	}

	private function generate_token(): string {
		// Random 16-byte hex; UUID would also work but adds no value.
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return md5( microtime( true ) . wp_rand( 0, PHP_INT_MAX ) );
		}
	}

	// ---------------------------------------------------------------------
	// Banner (checkout page, before customer has acknowledged)
	// ---------------------------------------------------------------------

	public function maybe_render_banner(): void {
		// If a split is already active, render the "you're in step N of M"
		// banner instead of the conflict banner.
		if ( $this->is_split_active() ) {
			$this->render_active_step_banner();
			return;
		}

		$groups = $this->compute_split_groups();
		if ( count( $groups ) < 2 ) { return; }

		$options      = $this->compute_removal_options();
		$can_split    = $this->groups_are_bookable( $groups );
		$group_count  = count( $groups );



		// Neither way out is available: no bookable split and nothing that
		// could be removed to rescue the rest. Say so plainly rather than
		// showing two buttons that do nothing.
		if ( ! $can_split && empty( $options ) ) {
			$this->render_dead_end_banner( $groups );
			return;
		}

		// CSS: hide the rest of the checkout form while the conflict banner
		// is showing — there's no point letting the customer fill in
		// billing/shipping fields when they need to make a different
		// decision first. The banner itself sits above the form (we hook
		// woocommerce_before_checkout_form), so we just hide the form.
		echo '<style>
			form.checkout.woocommerce-checkout { display: none !important; }
			.oko-split-banner h3 { margin: 0 0 12px; font-size: 1.4em; }
			.oko-split-banner ol { margin: 0 0 20px; padding-left: 24px; }
			.oko-split-banner ol li { margin-bottom: 8px; line-height: 1.5; }
			.oko-split-banner .oko-split-actions {
				display: flex; flex-direction: column; gap: 14px;
				background: #fff; padding: 16px; border-radius: 4px;
				margin-top: 16px;
			}
			.oko-split-banner .oko-split-choices {
				display: flex; flex-wrap: wrap; gap: 12px;
			}
			.oko-split-banner .oko-split-cta {
				flex: 1 1 220px; padding: 14px 24px; font-size: 1.05em;
				font-weight: 600; background: #c44; color: #fff;
				border: none; border-radius: 4px; cursor: pointer;
				transition: opacity 0.2s, transform 0.1s;
			}
			.oko-split-banner .oko-split-cta:hover { opacity: 0.92; }
			.oko-split-banner .oko-split-cta:active { transform: translateY(1px); }
			.oko-split-banner .oko-split-cta[disabled] {
				background: #b78a8a; cursor: wait;
			}
			.oko-split-banner .oko-split-cta.is-secondary {
				background: #fff; color: #444; border: 2px solid #c44;
			}
			.oko-split-banner .oko-split-cta.is-secondary[aria-expanded=true] {
				background: #f7e9e9;
			}
			.oko-split-banner .oko-split-remove-panel {
				margin-top: 4px; border-top: 1px solid #f0c0c0; padding-top: 14px;
			}
			.oko-split-banner .oko-split-remove-panel[hidden] { display: none; }
			.oko-split-banner .oko-split-remove-option {
				display: flex; align-items: flex-start; gap: 10px;
				padding: 10px 12px; border: 1px solid #e4d7d7;
				border-radius: 4px; margin-bottom: 8px; cursor: pointer;
				line-height: 1.45;
			}
			.oko-split-banner .oko-split-remove-option:hover { background: #fdf7f7; }
			.oko-split-banner .oko-split-remove-option input[type=radio] {
				margin-top: 4px; transform: scale(1.2); flex: 0 0 auto;
			}
			.oko-split-banner .oko-split-move {
				margin-left: 6px; padding: 1px 8px; font-size: 0.8em;
				line-height: 1.6; border: 1px solid #b59; border-radius: 3px;
				background: #fff; color: #859; cursor: pointer; white-space: nowrap;
			}
			.oko-split-banner .oko-split-move:hover { background: #fbf5f9; }
			.oko-split-banner .oko-split-keep {
				margin-left: 8px; padding: 2px 10px; font-size: 0.85em;
				line-height: 1.6; border: 1px solid #c44; border-radius: 3px;
				background: #fff; color: #c44; cursor: pointer;
				white-space: nowrap; vertical-align: baseline;
			}
			.oko-split-banner .oko-split-keep:hover { background: #fdf0f0; }
			.oko-split-banner .oko-split-error {
				color: #c44; font-weight: 600; margin: 0;
				min-height: 1.2em;
			}
			.oko-split-banner .oko-split-leave {
				margin: 12px 0 0; font-size: 0.95em;
			}
			.oko-split-banner .oko-split-leave a {
				color: #6a4a4a; text-decoration: underline;
			}
		</style>';

		echo '<div class="oko-split-banner" id="oko-split-banner" style="background:#fff5f5;border:1px solid #f0c0c0;border-left:4px solid #c44;padding:20px;margin:0 0 24px;border-radius:4px;">';

		// A basket that has to cross the two kinds of order needs saying
		// differently: the customer asked to pre-order everything, and the
		// answer is that only part of it can be.
		$mixes_modes = $this->groups_mix_modes( $groups );

		echo '<h3>' . esc_html( self::banner_heading( $mixes_modes ) ) . '</h3>';

		echo '<p style="margin:0 0 16px;">'
			. nl2br( esc_html( self::banner_body( $mixes_modes ) ) )
			. '</p>';

		// Beside each delivery, the way to have just that one. The same offers
		// as the list further down, but read where the customer is already
		// looking — at the two deliveries, deciding which one they came for.
		$by_date = array();
		foreach ( $options as $option ) {
			$by_date[ (string) $option['date'] ] = $option;
		}

		$movable = $this->movable_targets( $groups );

		echo '<ol>';
		foreach ( $groups as $idx => $group ) {
			$date = (string) ( $group['suggested_date'] ?? '' );
			echo '<li><strong>'
				. esc_html( $this->group_heading( $group, $idx + 1 ) )
				. '</strong> — '
				. esc_html( implode( ', ', $group['product_names'] ) );

			// What can travel either way, the customer decides. A line is only
			// offered a delivery it could actually go out with.
			foreach ( (array) $group['keys'] as $key ) {
				foreach ( (array) ( $movable[ $key ] ?? array() ) as $option ) {
					printf(
						' <button type="button" class="oko-split-move" data-oko-move="%s" data-oko-target="%s">%s</button>',
						esc_attr( $key ),
						esc_attr( $option['id'] ),
						esc_html( sprintf(
							/* translators: 1 = product name, 2 = the delivery it would move to, as its heading reads */
							__( 'Move %1$s to %2$s', O_TEXTDOMAIN ),
							$this->names_for_keys( array( $key ) )[0] ?? '',
							(string) ( $option['label'] ?? '' )
						) )
					);
				}
			}

			if ( isset( $by_date[ $date ] ) && count( $groups ) > 1 ) {
				printf(
					' <button type="button" class="oko-split-keep" data-oko-keep="%s" title="%s">%s</button>',
					esc_attr( $date ),
					esc_attr( $by_date[ $date ]['text'] ),
					esc_html( self::keep_button_label() )
				);
			}

			echo '</li>';
		}
		echo '</ol>';

		echo '<div class="oko-split-actions">';

		echo '<div class="oko-split-choices">';

		if ( $can_split ) {
			echo '<button type="button" id="oko-split-continue" class="oko-split-cta">'
				. esc_html( self::split_button_label( $group_count ) )
				. '</button>';
		}

		if ( ! empty( $options ) ) {
			echo '<button type="button" id="oko-split-reduce-toggle" class="oko-split-cta is-secondary"'
				. ' aria-expanded="false" aria-controls="oko-split-remove-panel">'
				. esc_html( self::reduce_button_label() )
				. '</button>';
		}

		echo '</div>';

		if ( ! empty( $options ) ) {
			// Open by default when there is nothing else to click, so the
			// customer's only way forward isn't hidden behind a toggle.
			$this->render_removal_options( $options, ! $can_split );
		}

		// The way back out of a pre-order. The banner hides the checkout form,
		// and the ordinary-order button lives inside it, so without this the
		// customer who did not want a pre-order after all is stuck looking at
		// a choice between two ways of splitting one. Deliberately a link and
		// deliberately quiet: it is the third thing to consider, not the first,
		// and it works whether or not any script on the page does.
		if ( $this->is_pre_order_mode() ) {
			printf(
				'<p class="oko-split-leave"><a href="%s">%s</a></p>',
				esc_url( \oko_checkout_url_for_mode( false ) ),
				esc_html__( 'Choose an ordinary order instead', O_TEXTDOMAIN )
			);
		}

		echo '<p class="oko-split-error" id="oko-split-error" aria-live="polite"></p>';

		echo '</div>';
		echo '</div>';

		// Inline JS — uses event delegation on `document` so the listeners
		// survive WooCommerce's checkout re-renders.
		// The banner's fetch() carries the action, the nonce and the date, and
		// nothing else. A pre-order is not a field on the cart: it is something
		// the customer asked for on this page, which `oko_pre_order_checkout_requested()`
		// reads from the posted checkout form or from `oko_pre_order` in the URL.
		// An AJAX call has neither, so both handlers used to work the banner out
		// as an ordinary order: starting a split answered "No split needed", and
		// reducing one left the basket alone and re-rendered the same banner, over
		// and over. Carrying the mode in the URL is what the handlers already know
		// how to read.
		$ajax_url = admin_url( 'admin-ajax.php' . ( $this->is_pre_order_mode() ? '?oko_pre_order=1' : '' ) );
		$nonce    = wp_create_nonce( $this->nonce_action() );
		?>
		<script>
		(function () {
			"use strict";
			if (window._okoSplitBound) { return; }
			window._okoSplitBound = true;

			var AJAX_URL       = <?php echo wp_json_encode( $ajax_url ); ?>;
			var NONCE          = <?php echo wp_json_encode( $nonce ); ?>;
			var TXT_WORKING    = <?php echo wp_json_encode( __( 'Working…', O_TEXTDOMAIN ) ); ?>;
			<?php
			/* translators: %s: the shop's name. */
			$oko_did_not_work = sprintf( __( 'That did not work. Try again, or contact %s.', O_TEXTDOMAIN ), oko_shop_name( oko_resolve_checkout_merchant()['merchant'] ) );
			?>
			var TXT_ERR_START  = <?php echo wp_json_encode( $oko_did_not_work ); ?>;
			var TXT_ERR_REDUCE = <?php echo wp_json_encode( $oko_did_not_work ); ?>;
			var TXT_ERR_PICK   = <?php echo wp_json_encode( __( 'Choose one of the options first.', O_TEXTDOMAIN ) ); ?>;
			var TXT_ERR_MOVE   = <?php echo wp_json_encode( $oko_did_not_work ); ?>;
			var PRE_ORDER      = <?php echo wp_json_encode( $this->is_pre_order_mode() ? '1' : '0' ); ?>;

			function errorBox() { return document.getElementById('oko-split-error'); }

			function showError(message) {
				var err = errorBox();
				if (err) { err.textContent = message; } else { alert(message); }
			}

			function clearError() {
				var err = errorBox();
				if (err) { err.textContent = ''; }
			}

			// The banner is the decision; WooCommerce's own place-order button
			// must not offer a way around it.
			function lockPlaceOrder() {
				var placeOrder = document.querySelector('#place_order');
				if (placeOrder) {
					placeOrder.disabled = true;
					placeOrder.style.opacity = '0.5';
					placeOrder.style.cursor = 'not-allowed';
				}
			}

			function post(fields, button, fallbackMessage) {
				clearError();
				var original = button.textContent;
				button.disabled = true;
				button.textContent = TXT_WORKING;

				var fd = new FormData();
				fd.append('_wpnonce', NONCE);
				// Which checkout the customer is looking at. Without it the
				// request is answered as an ordinary order, and the option they
				// pressed — worked out for a pre-order — matches nothing.
				fd.append('oko_pre_order', PRE_ORDER);
				Object.keys(fields).forEach(function (name) {
					fd.append(name, fields[name]);
				});

				function restore() {
					button.textContent = original;
					button.disabled = false;
				}

				fetch(AJAX_URL, {
					method: 'POST',
					credentials: 'same-origin',
					body: fd
				}).then(function (r) {
					return r.json();
				}).then(function (data) {
					if (data && data.success) {
						// A move that leaves one delivery also decides whether
						// this is a pre-order; the answer travels in the URL.
						var to = data.data && data.data.redirect;
						if (to) { window.location.href = to; return; }
						window.location.reload();
						return;
					}
					showError((data && data.data && data.data.message) || fallbackMessage);
					restore();
				}).catch(function () {
					showError(fallbackMessage);
					restore();
				});
			}

			document.addEventListener('click', function (e) {
				var target = e.target;
				if (!target) { return; }

				// Ahead of the id check below: there is one of these per
				// delivery, so they are found by class rather than by id.
				var move = target.closest && target.closest('.oko-split-move');
				if (move) {
					e.preventDefault();
					post(
						{
							action: 'oko_move_split_item',
							key: move.getAttribute('data-oko-move'),
							target: move.getAttribute('data-oko-target')
						},
						move,
						TXT_ERR_MOVE
					);
					return;
				}

				var keep = target.closest && target.closest('.oko-split-keep');
				if (keep) {
					e.preventDefault();
					post(
						{ action: 'oko_reduce_split', date: keep.getAttribute('data-oko-keep') },
						keep,
						TXT_ERR_REDUCE
					);
					return;
				}

				if (!target.id) { return; }

				if (target.id === 'oko-split-continue') {
					e.preventDefault();
					post({ action: 'oko_start_split' }, target, TXT_ERR_START);
					return;
				}

				if (target.id === 'oko-split-reduce-toggle') {
					e.preventDefault();
					var panel = document.getElementById('oko-split-remove-panel');
					if (!panel) { return; }
					var open = panel.hasAttribute('hidden');
					if (open) { panel.removeAttribute('hidden'); } else { panel.setAttribute('hidden', ''); }
					target.setAttribute('aria-expanded', open ? 'true' : 'false');
					clearError();
					return;
				}

				if (target.id === 'oko-split-reduce-confirm') {
					e.preventDefault();
					var picked = document.querySelector('input[name="oko_split_remove_option"]:checked');
					if (!picked) {
						showError(TXT_ERR_PICK);
						return;
					}
					post(
						{ action: 'oko_reduce_split', date: picked.value },
						target,
						TXT_ERR_REDUCE
					);
				}
			});

			if (window.jQuery) {
				jQuery(document.body).on('updated_checkout', lockPlaceOrder);
			}
			if (document.readyState !== 'loading') {
				lockPlaceOrder();
			} else {
				document.addEventListener('DOMContentLoaded', lockPlaceOrder);
			}
		})();
		</script>
		<?php
	}

	/**
	 * The list of "remove these and the rest travels together" offers.
	 *
	 * @param array<int, array> $options From compute_removal_options().
	 * @param bool              $open    Whether the panel starts expanded.
	 */
	/**
	 * Every offer, both kinds of order. The list used to keep to the kind the
	 * customer was already in, for fear of quietly taking a pre-order away
	 * from them. It does not: each line says which it leads to — "the rest can
	 * be delivered together" against "the rest can be pre-ordered together" —
	 * and the handler sends them on to the checkout that offer belongs to. A
	 * customer who came for the roast and a customer who came for the melon
	 * are looking at the same basket, and only one of them was being served.
	 *
	 * It is also what keeps the button and the panel in step: the button is
	 * put up when there are offers, so narrowing the list afterwards could
	 * leave a button over an empty panel.
	 */
	private function render_removal_options( array $options, bool $open ): void {
		printf(
			'<div class="oko-split-remove-panel" id="oko-split-remove-panel"%s>',
			$open ? '' : ' hidden'
		);

		echo '<p style="margin:0 0 10px;">'
			. esc_html__( 'Choose what you would rather do without this time. We take those items out of the basket, and everything else is delivered on the same day.', O_TEXTDOMAIN )
			. '</p>';

		foreach ( $options as $option ) {
			echo '<label class="oko-split-remove-option">';
			printf(
				'<input type="radio" name="oko_split_remove_option" value="%s" />',
				esc_attr( $option['date'] )
			);
			echo '<span>' . esc_html( $option['text'] ) . '</span>';
			echo '</label>';
		}

		echo '<button type="button" id="oko-split-reduce-confirm" class="oko-split-cta" style="margin-top:6px;">'
			. esc_html__( 'Remove the items and continue', O_TEXTDOMAIN )
			. '</button>';

		echo '</div>';
	}

	/**
	 * Shown when the cart cannot be delivered at all and neither button helps:
	 * no day can carry a group, and removing items would not rescue the rest.
	 * In practice this is a rule that has closed on a product already in the
	 * basket, so the honest answer is to send the customer to the shop.
	 */
	private function render_dead_end_banner( array $groups ): void {
		// The items with no day at all are the ones to name: the rest could go.
		$stuck = array();
		foreach ( $groups as $group ) {
			if ( (string) ( $group['suggested_date'] ?? '' ) === '' ) {
				$stuck = array_merge( $stuck, (array) ( $group['product_names'] ?? array() ) );
			}
		}
		$stuck = self::format_name_list( array_values( array_unique( $stuck ) ) );
		$shop  = oko_shop_name( oko_resolve_checkout_merchant()['merchant'] );

		echo '<style>form.checkout.woocommerce-checkout { display: none !important; }</style>';
		echo '<div class="oko-split-banner" style="background:#fff5f5;border:1px solid #f0c0c0;border-left:4px solid #c44;padding:20px;margin:0 0 24px;border-radius:4px;">';
		echo '<h3 style="margin:0 0 12px;">' . esc_html__( 'We cannot find a delivery day for your basket', O_TEXTDOMAIN ) . '</h3>';
		echo '<p style="margin:0;">'
			. esc_html(
				$stuck !== ''
					/* translators: 1: the items, e.g. "Mælk og Brød", 2: the shop's name. */
					? sprintf( __( '%1$s cannot be delivered right now. Remove them from the basket, or contact %2$s.', O_TEXTDOMAIN ), $stuck, $shop )
					/* translators: %s: the shop's name. */
					: sprintf( __( 'One or more items in the basket cannot be delivered right now. Remove them from the basket, or contact %s.', O_TEXTDOMAIN ), $shop )
			)
			. '</p>';
		printf(
			'<p style="margin:12px 0 0;"><a class="button" href="%s">%s</a></p>',
			esc_url( wc_get_cart_url() ),
			esc_html__( 'Back to the basket', O_TEXTDOMAIN )
		);
		echo '</div>';
	}

	/**
	 * Render the "you're in step N of M" banner shown after the customer
	 * has clicked "Continue with delivery 1" — at that point the cart
	 * is already reduced to the current step's items.
	 */
	private function render_active_step_banner(): void {
		$state = $this->get_state();
		if ( empty( $state ) ) { return; }
		$current = (int) ( $state['current_step'] ?? 0 );
		$total   = (int) ( $state['total_steps'] ?? 0 );
		if ( $current < 1 || $total < 2 ) { return; }

		$nonce        = wp_create_nonce( $this->nonce_action() );
		$ajax_url     = admin_url( 'admin-ajax.php' );
		$cancel_label = __( 'Cancel split delivery and start over', O_TEXTDOMAIN );

		echo '<div class="oko-split-active-banner" style="background:#eaf5ea;border:1px solid #b3d8b3;border-left:4px solid #4a8;padding:14px;margin:0 0 24px;border-radius:4px;">';
		echo '<strong>'
			. esc_html( sprintf(
				/* translators: 1 = current step, 2 = total steps */
				__( 'You\'re ordering delivery %1$d of %2$d', O_TEXTDOMAIN ),
				$current,
				$total
			) )
			. '</strong><br>';
		echo esc_html__( 'After you complete this order, we\'ll guide you to the next delivery.', O_TEXTDOMAIN );
		echo '<div style="margin-top:10px;font-size:0.9em;">';
		echo '<a href="#" class="oko-split-cancel" style="color:#a44;text-decoration:underline;">'
			. esc_html( $cancel_label )
			. '</a>';
		echo '</div>';
		echo '</div>';

		// Inline JS — kept small and dependency-free so it works even when
		// the rest of the checkout JS hasn't loaded yet.
		?>
		<script>
			(function () {
				var links = document.querySelectorAll('.oko-split-cancel');
				if (!links.length) { return; }
				links.forEach(function (link) {
					link.addEventListener('click', function (ev) {
						ev.preventDefault();
						var formData = new FormData();
						formData.append('action', 'oko_cancel_split');
						formData.append('_wpnonce', <?php echo wp_json_encode( $nonce ); ?>);
						fetch(<?php echo wp_json_encode( $ajax_url ); ?>, {
							method: 'POST',
							credentials: 'same-origin',
							body: formData
						}).then(function (r) {
							return r.json().catch(function () { return null; });
						}).then(function (data) {
							var target = (data && data.data && data.data.redirect) || <?php echo wp_json_encode( wc_get_page_permalink( 'shop' ) ); ?>;
							window.location.href = target;
						}).catch(function () {
							// Even on error, send the customer somewhere safe so
							// they're not trapped on a stale checkout screen.
							window.location.href = <?php echo wp_json_encode( wc_get_page_permalink( 'shop' ) ); ?>;
						});
					});
				});
			})();
		</script>
		<?php
	}

	// ---------------------------------------------------------------------
	// AJAX: start the split (called from banner button click)
	// ---------------------------------------------------------------------

	/**
	 * Bind the split-checkout nonce to the current WC customer session.
	 *
	 * WP nonces are tied to user ID + tick, so for guest checkout (uid 0)
	 * the action key is shared across all anonymous browsers in the nonce
	 * window. Mixing in WC()->session->get_customer_id() — which is unique
	 * per browser session even for guests — closes that gap.
	 */
	private function nonce_action(): string {
		$cid = '0';
		if ( function_exists( 'WC' ) && WC()->session ) {
			$candidate = WC()->session->get_customer_id();
			if ( is_string( $candidate ) && $candidate !== '' ) {
				$cid = $candidate;
			}
		}
		return 'oko_split_' . $cid;
	}

	/**
	 * Force-init WC session/cart for AJAX requests.
	 *
	 * AJAX requests don't necessarily have WC session/cart bootstrapped
	 * the same way a normal page request does, and WC()->cart can be null
	 * for guests until we do this.
	 */
	private function ensure_wc_session(): void {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}
		if ( WC()->session === null && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	public function ajax_start_split(): void {
		// Bootstrap session BEFORE nonce check — the action key is bound
		// to WC()->session->get_customer_id().
		$this->ensure_wc_session();
		check_ajax_referer( $this->nonce_action(), '_wpnonce' );

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			error_log( 'okoskabet_woocommerce_plugin: split start failed — WC()->cart unavailable' );
			wp_send_json_error( array( 'message' => 'WooCommerce cart not available' ) );
		}
		if ( $this->is_split_active() ) {
			wp_send_json_error( array( 'message' => 'A split is already in progress' ) );
		}

		$groups = $this->compute_split_groups();
		if ( count( $groups ) < 2 ) {
			error_log( sprintf(
				'okoskabet_woocommerce_plugin: split start failed — only %d group(s) detected for cart with %d item(s)',
				count( $groups ),
				WC()->cart->get_cart_contents_count()
			) );
			wp_send_json_error( array( 'message' => __( 'No split needed', O_TEXTDOMAIN ) ) );
		}

		// A group with no deliverable day would become an order the customer
		// cannot pick a date for. Removing those items is the only way out,
		// and the banner offers exactly that instead of this button.
		if ( ! $this->groups_are_bookable( $groups ) ) {
			wp_send_json_error( array(
				'message' => __( 'Some items have no delivery day, so the order cannot be split. Remove them instead.', O_TEXTDOMAIN ),
			) );
		}

		// Snapshot every group's items in a serialisable shape so we can
		// rebuild the cart later. We can't store WC's full cart_item array
		// (it has runtime data + closures); we store a minimal recreation
		// recipe per item.
		$snapshot_groups = array();
		foreach ( $groups as $g ) {
			$items_recipe = array();
			foreach ( $g['items'] as $key => $item ) {
				$items_recipe[] = array(
					'product_id'    => (int) ( $item['product_id'] ?? 0 ),
					'quantity'      => (int) ( $item['quantity'] ?? 1 ),
					'variation_id'  => (int) ( $item['variation_id'] ?? 0 ),
					'variation'     => is_array( $item['variation'] ?? null ) ? $item['variation'] : array(),
					// Persist any cart_item_data we don't recognise; it
					// might be needed by other plugins (e.g. add-ons).
					'cart_item_data' => $this->extract_cart_item_data( $item ),
				);
			}
			$snapshot_groups[] = array(
				'product_names'  => $g['product_names'],
				'suggested_date' => $g['suggested_date'],
				// Which kind of order this step is. Step one may be a pre-order
				// and step two an ordinary delivery, and the checkout has to be
				// put back into the right one when the customer returns to it.
				'mode'           => $g['mode'] ?? self::MODE_NORMAL,
				'items'          => $items_recipe,
			);
		}

		// Rebuilding the cart empties it, and WooCommerce's empty_cart() takes
		// the applied coupons along. Write them down first: step one gets back
		// the ones that still hold for it, and a cancel before anything is
		// ordered gives all of them back.
		$coupons = WC()->cart->get_applied_coupons();

		$state = array(
			'split_token'      => $this->generate_token(),
			'total_steps'      => count( $groups ),
			'current_step'     => 1,
			'groups'           => $snapshot_groups,
			'completed_orders' => array(),
			'coupons'          => $coupons,
			'created_at'       => time(),
		);
		$this->set_state( $state );

		// Reduce the cart to ONLY the items in group 1.
		$this->load_cart_for_step( 1, $coupons );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf(
				'okoskabet_woocommerce_plugin: split started, token=%s, total_steps=%d',
				$state['split_token'],
				$state['total_steps']
			) );
		}

		wp_send_json_success( array( 'redirect' => wc_get_checkout_url() ) );
	}

	/**
	 * Put the checkout into an ordinary order or a pre-order.
	 *
	 * The customer's choice lives in a cookie the pre-order button sets and in
	 * the `billing_okoskabet_pre_order` field. A split can cross the two — the
	 * ice held until December, the cornflakes delivered this week — so moving
	 * to the next step has to move the checkout with it, or step two renders as
	 * the kind of order step one was and offers the wrong days.
	 *
	 * The cookie is what the date picker and the packaging fee read; the field
	 * is pinned separately, in checkout_value_for_step().
	 */
	private function apply_order_mode( string $mode ): void {
		$wanted = $mode === self::MODE_PRE_ORDER ? '1' : '';

		// Keep this request's own reads honest too: a cookie sent now is not
		// readable until the next request, and the code after this one still
		// has to see the mode it just moved into.
		$_COOKIE['okoskabet_pre_order'] = $wanted;

		if ( defined( 'COOKIEPATH' ) && ! headers_sent() ) {
			setcookie( 'okoskabet_pre_order', $wanted, array(
				'expires'  => $wanted === '1' ? time() + DAY_IN_SECONDS : time() - DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			) );
		}
	}

	/**
	 * Pin the checkout's pre-order field to the kind of order the current step
	 * is, so a page load lands in the right mode.
	 *
	 * WooCommerce asks this filter for each field's starting value, and the
	 * plugin already answers it to stop last year's Christmas pre-order coming
	 * back. During a split the answer is not "empty" but "whatever this step
	 * is" — otherwise the customer arrives at the pre-order step looking at
	 * ordinary days.
	 *
	 * @param  mixed  $value
	 * @param  string $input
	 * @return mixed
	 */
	public function checkout_value_for_step( $value, $input ) {
		if ( $input !== 'billing_okoskabet_pre_order' || ! $this->is_split_active() ) {
			return $value;
		}

		$state = $this->get_state();
		$mode  = $state['groups'][ (int) ( $state['current_step'] ?? 0 ) - 1 ]['mode'] ?? null;
		if ( $mode === null ) {
			return $value;
		}

		return $mode === self::MODE_PRE_ORDER ? '1' : '';
	}

	/**
	 * Pull through any non-internal keys from a cart-item — these are
	 * usually plugin-added (Product Add-Ons, etc.). We strip the keys WC
	 * itself manages to avoid re-injecting outdated copies.
	 */
	private function extract_cart_item_data( array $item ): array {
		$internal = array(
			'key', 'product_id', 'variation_id', 'variation', 'quantity',
			'data', 'data_hash', 'line_tax_data', 'line_subtotal',
			'line_subtotal_tax', 'line_total', 'line_tax',
		);
		return array_diff_key( $item, array_flip( $internal ) );
	}

	/**
	 * Rebuild WC()->cart from a stored group snapshot, and put the checkout
	 * into the kind of order that step is.
	 *
	 * @param string[] $coupons Coupon codes to put back on the rebuilt cart.
	 */
	private function load_cart_for_step( int $step, array $coupons = array() ): void {
		$state = $this->get_state();
		if ( empty( $state['groups'] ) ) { return; }
		$idx = $step - 1;
		if ( ! isset( $state['groups'][ $idx ] ) ) { return; }
		$group = $state['groups'][ $idx ];

		$this->apply_order_mode( (string) ( $group['mode'] ?? self::MODE_NORMAL ) );

		$added_count = $this->fill_cart_with( $group['items'], sprintf( 'split step %d', $step ), $coupons );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf(
				'okoskabet_woocommerce_plugin: loaded cart for split step %d — %d/%d items added, cart count now %d',
				$step,
				$added_count,
				count( $group['items'] ),
				WC()->cart->get_cart_contents_count()
			) );
		}
	}

	/**
	 * Replace the cart with the items these recipes describe, and make sure the
	 * change survives to the next page load.
	 *
	 * Returns how many of the recipes made it in: a product that has gone out
	 * of stock since the snapshot was taken is skipped, not fatal.
	 *
	 * @param string[] $coupons Coupon codes to put back once the items are in.
	 */
	private function fill_cart_with( array $recipes, string $context, array $coupons = array() ): int {
		// empty_cart() also forgets which delivery the customer picked, so the
		// rebuilt basket would come back on whichever method WooCommerce lists
		// first. Splitting is our doing, not theirs, and it should not quietly
		// move their order to another way of getting it. WooCommerce still has
		// the last word: a method this basket cannot have is dropped when the
		// rates are worked out again.
		$chosen = WC()->session ? WC()->session->get( 'chosen_shipping_methods' ) : null;

		WC()->cart->empty_cart( false );

		if ( is_array( $chosen ) && WC()->session ) {
			WC()->session->set( 'chosen_shipping_methods', $chosen );
		}

		$added_count = 0;
		foreach ( $recipes as $recipe ) {
			$result = WC()->cart->add_to_cart(
				$recipe['product_id'],
				$recipe['quantity'],
				$recipe['variation_id'],
				$recipe['variation'],
				$recipe['cart_item_data']
			);
			if ( $result !== false ) {
				$added_count++;
			} else {
				error_log( sprintf(
					'okoskabet_woocommerce_plugin: failed to add product %d (qty %d) when loading %s',
					(int) $recipe['product_id'],
					(int) $recipe['quantity'],
					$context
				) );
			}
		}
		WC()->cart->calculate_totals();

		if ( ! empty( $coupons ) && ! WC()->cart->is_empty() ) {
			$this->reapply_coupons( $coupons );
			WC()->cart->calculate_totals();
		}

		// Force-persist the cart to session so the page reload sees the
		// changed cart. WC's cart auto-saves on shutdown, but in AJAX we
		// can't always rely on shutdown firing predictably.
		if ( method_exists( WC()->cart, 'persistent_cart_update' ) ) {
			WC()->cart->persistent_cart_update();
		}
		if ( WC()->session ) {
			WC()->session->set( 'cart', WC()->cart->get_cart_for_session() );
			WC()->session->save_data();
		}

		return $added_count;
	}

	/**
	 * Put the customer's coupons back on a rebuilt cart, where they still hold.
	 *
	 * Whether a coupon holds is WooCommerce's question — minimum spend, which
	 * products it covers, usage limits — and WC_Discounts answers it against
	 * the cart as it is now. Part of a basket may not qualify for what the
	 * whole did: 400 kr is under a 500 kr minimum, and a coupon for the bread
	 * has nothing to discount when the bread goes out on the other day.
	 *
	 * Asking first, rather than letting apply_coupon() find out, keeps the
	 * customer to one notice per coupon: apply_coupon() would add its own error
	 * as well as returning false. A coupon that holds goes back without
	 * WooCommerce's "Coupon code applied successfully" — the customer applied it
	 * once already and has not done anything now.
	 *
	 * @param string[] $codes
	 */
	private function reapply_coupons( array $codes ): void {
		$quiet = static function ( $message, $code ) {
			return $code === \WC_Coupon::WC_COUPON_SUCCESS ? '' : $message;
		};

		foreach ( $codes as $code ) {
			$code  = (string) $code;
			$valid = ( new \WC_Discounts( WC()->cart ) )->is_coupon_valid( new \WC_Coupon( $code ) );

			$applied = false;
			if ( $valid === true ) {
				add_filter( 'woocommerce_coupon_message', $quiet, PHP_INT_MAX, 2 );
				$applied = WC()->cart->apply_coupon( $code );
				remove_filter( 'woocommerce_coupon_message', $quiet, PHP_INT_MAX );
			}

			if ( ! $applied ) {
				wc_add_notice(
					sprintf(
						/* translators: %s = coupon code */
						__( 'The coupon "%s" does not apply to what is in your basket now, so it has been taken off.', O_TEXTDOMAIN ),
						esc_html( $code )
					),
					'notice'
				);
			}
		}
	}

	// ---------------------------------------------------------------------
	// AJAX: resume to next step (called from thank-you banner button click)
	// ---------------------------------------------------------------------

	/**
	 * Abandon an active split-checkout flow.
	 *
	 * Without this, a customer who decides mid-flow that they don't want to
	 * continue with the planned multi-delivery order has no way out — the
	 * session-stored state lingers until the WC session itself expires
	 * (typically 48 hours), and any subsequent visit to checkout keeps
	 * surfacing the "you're ordering delivery N of N" banner.
	 *
	 * Starting over means starting over with the same basket, not with an empty
	 * one: the split took items out of the cart, and giving up on it has to put
	 * them back, or the way out of the flow costs the customer everything they
	 * had picked. We restore the steps that have not been ordered yet — a group
	 * already paid for is a placed order and must not come back — put the
	 * checkout into an ordinary order again, and send the customer back to the
	 * checkout with the whole remaining basket in front of them.
	 */
	public function ajax_cancel_split(): void {
		// Bootstrap session BEFORE nonce check — see ajax_start_split().
		$this->ensure_wc_session();
		check_ajax_referer( $this->nonce_action(), '_wpnonce' );

		$state   = $this->get_state();
		$current = max( 1, (int) ( $state['current_step'] ?? 1 ) );
		$groups  = is_array( $state['groups'] ?? null ) ? $state['groups'] : array();

		$this->clear_state();

		$restored = 0;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			// The coupons on the cart now are the customer's either way. The
			// ones they started the split with come back too, but only while
			// nothing has been ordered: once an order is placed it has used
			// them, and a second go on the rest of the basket would count a
			// fixed discount twice.
			$coupons = WC()->cart->get_applied_coupons();
			if ( empty( $state['completed_orders'] ) ) {
				$coupons = array_merge( (array) ( $state['coupons'] ?? array() ), $coupons );
			}
			$coupons = array_values( array_unique( array_map( 'strval', $coupons ) ) );

			$recipes = array();
			foreach ( array_slice( $groups, $current - 1 ) as $group ) {
				foreach ( (array) ( $group['items'] ?? array() ) as $recipe ) {
					$recipes[] = $recipe;
				}
			}

			$this->apply_order_mode( self::MODE_NORMAL );
			$restored = $this->fill_cart_with( $recipes, 'cancelled split', $coupons );
		}

		if ( $restored === 0 ) {
			wp_send_json_success( array( 'redirect' => wc_get_page_permalink( 'shop' ) ) );
		}

		wc_add_notice(
			__( 'The split delivery is cancelled, and your basket is back as it was.', O_TEXTDOMAIN ),
			'notice'
		);

		wp_send_json_success( array( 'redirect' => wc_get_checkout_url() ) );
	}

	/**
	 * Take the items a chosen option names out of the cart, so the rest of the
	 * basket can go out on one delivery day.
	 *
	 * The client sends only the delivery date it picked; which items that costs
	 * is recomputed here from the live cart. Trusting a list of cart keys from
	 * the browser would let a stale banner — one rendered before the customer
	 * changed the basket in another tab — empty items the customer never agreed
	 * to give up.
	 */
	/**
	 * Move one line to another delivery. Nothing is ordered here: the customer
	 * is arranging the two baskets before they start, so the answer is simply
	 * the page again, with the groups as they now stand.
	 */
	public function ajax_move_split_item(): void {
		$this->ensure_wc_session();
		check_ajax_referer( $this->nonce_action(), '_wpnonce' );

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce cart not available', O_TEXTDOMAIN ) ) );
		}
		if ( $this->is_split_active() ) {
			wp_send_json_error( array( 'message' => __( 'A split is already in progress', O_TEXTDOMAIN ) ) );
		}

		$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : '';
		$target = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['target'] ) ) : '';
		if ( $key === '' || $target === '' ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to move', O_TEXTDOMAIN ) ) );
		}

		// Only a move the groups on screen actually offer. Anything else is a
		// stale page or a hand-written request, and obeying it would build a
		// delivery that cannot be booked.
		$offered = $this->movable_targets( $this->compute_delivery_groups() );
		$allowed = false;
		foreach ( (array) ( $offered[ $key ] ?? array() ) as $option ) {
			if ( $option['id'] === $target ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'That item cannot go in that delivery.', O_TEXTDOMAIN ) ) );
		}

		$moves         = $this->moves();
		$moves[ $key ] = $target;
		$this->set_moves( $moves );

		// A move can settle the whole question: with everything in one delivery
		// there is nothing left to split, and the kind of order that delivery
		// is has to be the kind of order the checkout is. Otherwise the
		// customer lands back on a page with no date and no banner to explain
		// it — an ordinary checkout holding a basket they just sent to December.
		$settled = $this->mode_settled_by_moves();
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set(
				self::MOVES_MODE_KEY,
				array(
					'mode' => $settled === null ? '' : ( $settled ? self::MODE_PRE_ORDER : self::MODE_NORMAL ),
					'cart' => self::cart_signature(),
				)
			);
		}

		// Always somewhere, never back to the same address. The page the
		// customer came from may say oko_pre_order=0 from an earlier choice,
		// and reloading it would be them saying no to the very arrangement
		// they just made — which drops it again. So the move names the page:
		// the kind of order it settled on, or a plain checkout while the
		// question is still open.
		wp_send_json_success( array(
			'moved'    => true,
			'redirect' => self::checkout_url( $settled ),
		) );
	}

	public function ajax_reduce_split(): void {
		// Bootstrap session BEFORE nonce check — see ajax_start_split().
		$this->ensure_wc_session();
		check_ajax_referer( $this->nonce_action(), '_wpnonce' );

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_send_json_error( array( 'message' => __( 'WooCommerce cart not available', O_TEXTDOMAIN ) ) );
		}
		if ( $this->is_split_active() ) {
			wp_send_json_error( array( 'message' => __( 'A split is already in progress', O_TEXTDOMAIN ) ) );
		}

		$date = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['date'] ) ) : '';
		if ( $date === '' ) {
			wp_send_json_error( array( 'message' => __( 'No option chosen', O_TEXTDOMAIN ) ) );
		}

		$chosen = null;
		foreach ( $this->compute_removal_options() as $option ) {
			if ( $option['date'] === $date ) {
				$chosen = $option;
				break;
			}
		}
		if ( $chosen === null ) {
			// The basket, or the shop's rules, moved under an open checkout.
			// Refusing the stale choice is right — those are not the items the
			// customer agreed to give up any more — but refusing it and saying
			// "prøv igen" on a page still showing the old options is a dead
			// end: trying again does the same thing. Send them back to the
			// banner as it stands now, with a word about why it changed, so
			// "again" means something.
			wc_add_notice(
				__( 'Your basket has changed, so we have worked the options out again. Please choose once more.', O_TEXTDOMAIN ),
				'notice'
			);
			wp_send_json_success( array( 'redirect' => wc_get_checkout_url() ) );
		}

		foreach ( $chosen['remove_keys'] as $key ) {
			WC()->cart->remove_cart_item( $key );
		}
		WC()->cart->calculate_totals();

		if ( WC()->session ) {
			WC()->session->set( 'cart', WC()->cart->get_cart_for_session() );
			WC()->session->save_data();
		}

		$names = self::format_name_list( $chosen['remove_names'] );

		wc_add_notice(
			( $chosen['mode'] ?? self::MODE_NORMAL ) === self::MODE_PRE_ORDER
				/* translators: %s = product names ("Mælk og Brød") */
				? sprintf( __( 'We took %s out of your basket. The rest is pre-ordered together.', O_TEXTDOMAIN ), $names )
				/* translators: %s = product names ("Mælk og Brød") */
				: sprintf( __( 'We took %s out of your basket. The rest is delivered together.', O_TEXTDOMAIN ), $names ),
			'notice'
		);

		// What is left is the delivery the customer chose to keep, so the
		// checkout has to be the kind of order that delivery was. Keeping the
		// December one and landing in an ordinary checkout would show them a
		// basket with no day again.
		$this->clear_moves();

		wp_send_json_success( array(
			'redirect' => self::checkout_url( ( $chosen['mode'] ?? self::MODE_NORMAL ) === self::MODE_PRE_ORDER ),
		) );
	}

	public function ajax_resume_split(): void {
		// Bootstrap session BEFORE nonce check — see ajax_start_split().
		$this->ensure_wc_session();
		check_ajax_referer( $this->nonce_action(), '_wpnonce' );

		if ( ! $this->is_split_active() ) {
			wp_send_json_error( array( 'message' => 'No active split' ) );
		}
		$state = $this->get_state();
		$next  = (int) ( $state['current_step'] ?? 0 ) + 1;
		if ( $next > (int) ( $state['total_steps'] ?? 0 ) ) {
			// All steps done — clean up.
			$this->clear_state();
			wp_send_json_success( array( 'redirect' => wc_get_page_permalink( 'shop' ) ) );
		}

		$state['current_step'] = $next;
		$this->set_state( $state );

		// The customer's coupons travel with them, and WooCommerce judges each
		// one against this delivery. A coupon written for the bread holds where
		// the bread is, and a code that may only be used once has already been
		// spent on the first order, so `WC_Discounts::is_coupon_valid` turns it
		// down here — it counts usages. That is what keeps a once-only code to
		// a single delivery while a code meant to be used more than once
		// follows the goods it was written for.
		$this->load_cart_for_step( $next, (array) ( $state['coupons'] ?? array() ) );

		wp_send_json_success( array( 'redirect' => wc_get_checkout_url() ) );
	}

	// ---------------------------------------------------------------------
	// Order-time hooks
	// ---------------------------------------------------------------------

	/**
	 * Block submission if we have a split active but the customer somehow
	 * tries to submit while extra items are in the cart, or if a split is
	 * needed but the customer hasn't acknowledged.
	 */
	public function maybe_block_submission(): void {
		// If split is already active, the cart should already be reduced —
		// just let it through. We trust load_cart_for_step did its job.
		if ( $this->is_split_active() ) {
			return;
		}

		// Otherwise, see if a split would be required for the current cart.
		$groups = $this->compute_split_groups();
		if ( count( $groups ) < 2 ) {
			return;  // no split needed, normal flow
		}

		// A split IS needed but the customer isn't in split-flow yet.
		// They've bypassed the banner JS — block submission.
		wc_add_notice(
			__( 'Your basket needs more than one delivery day. Please choose one of the options above before you order.', O_TEXTDOMAIN ),
			'error'
		);
	}

	/**
	 * Tag the order being created with split-meta so admins can later
	 * reconstruct which orders belong to the same split.
	 */
	public function tag_order_with_split_meta( $order, $data ): void {
		$state = $this->get_state();
		if ( empty( $state['split_token'] ) ) { return; }
		$step = (int) ( $state['current_step'] ?? 0 );
		$order->update_meta_data( self::META_TOKEN, $state['split_token'] );
		$order->update_meta_data( self::META_STEP,  $step );
		$order->update_meta_data( self::META_TOTAL, (int) ( $state['total_steps'] ?? 0 ) );
		// Which kind of order this part was, so the shop can see at a glance why
		// one half of a split carries a pre-order fee and the other does not.
		$order->update_meta_data( self::META_MODE, (string) ( $state['groups'][ $step - 1 ]['mode'] ?? self::MODE_NORMAL ) );
	}

	/**
	 * After WooCommerce has processed the order, record its ID in our
	 * state so the thank-you banner knows what's been completed.
	 */
	public function on_order_processed( int $order_id ): void {
		if ( ! $this->is_split_active() ) {
			// Nothing was split, so nothing is half-done — but an arrangement
			// the customer made before ordering must not outlive the order.
			$this->clear_moves();
			return;
		}
		$state = $this->get_state();
		$state['completed_orders'][] = $order_id;
		$this->set_state( $state );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf(
				'okoskabet_woocommerce_plugin: split step %d/%d completed as order #%d (token=%s)',
				(int) ( $state['current_step'] ?? 0 ),
				(int) ( $state['total_steps'] ?? 0 ),
				$order_id,
				$state['split_token'] ?? '?'
			) );
		}
	}

	// ---------------------------------------------------------------------
	// Thank-you banner
	// ---------------------------------------------------------------------

	public function maybe_render_thankyou_banner( $order_id ): void {
		if ( ! $this->is_split_active() ) { return; }
		$state = $this->get_state();
		$current = (int) ( $state['current_step'] ?? 0 );
		$total   = (int) ( $state['total_steps'] ?? 0 );

		if ( $current >= $total ) {
			// All steps done — clear state and show a celebratory banner.
			$this->clear_state();
			echo '<div class="oko-split-done-banner" style="background:#eaf5ea;border:2px solid #4a8;padding:20px 24px;margin:0 0 32px;border-radius:6px;text-align:center;">';
			echo '<h2 style="margin:0 0 8px;color:#2a6a2a;">' . esc_html__( 'All deliveries booked!', O_TEXTDOMAIN ) . '</h2>';
			echo '<p style="margin:0;font-size:1.05em;">' . esc_html__( 'You\'ve completed all the orders for your split delivery.', O_TEXTDOMAIN ) . '</p>';
			echo '</div>';
			return;
		}

		$next = $current + 1;
		if ( ! isset( $state['groups'][ $next - 1 ] ) ) {
			$this->clear_state();
			return;
		}
		$next_group = $state['groups'][ $next - 1 ];

		// Big, prominent banner ABOVE the order details — designed so the
		// customer cannot miss it. The CTA button is full-width and bold.
		echo '<style>
			.oko-split-next-banner {
				background: linear-gradient(135deg, #fff3cd 0%, #ffe69c 100%);
				border: 2px solid #d4a017;
				padding: 24px 28px;
				margin: 0 0 32px;
				border-radius: 6px;
				box-shadow: 0 2px 8px rgba(212,160,23,0.2);
			}
			.oko-split-next-banner h2 {
				margin: 0 0 12px;
				font-size: 1.5em;
				color: #6d4c00;
			}
			.oko-split-next-banner .oko-split-progress {
				display: inline-block;
				background: #d4a017;
				color: #fff;
				padding: 3px 10px;
				border-radius: 12px;
				font-size: 0.85em;
				font-weight: 600;
				margin-bottom: 10px;
			}
			.oko-split-next-banner .oko-split-summary {
				background: #fff;
				border-radius: 4px;
				padding: 14px 16px;
				margin: 16px 0;
				font-size: 1.05em;
			}
			.oko-split-next-banner .oko-split-summary .label {
				font-size: 0.85em;
				color: #6d4c00;
				font-weight: 600;
				text-transform: uppercase;
				letter-spacing: 0.5px;
				display: block;
				margin-bottom: 4px;
			}
			.oko-split-next-banner .oko-split-resume-cta {
				display: block;
				width: 100%;
				padding: 16px 24px;
				font-size: 1.1em;
				font-weight: 600;
				background: #c44;
				color: #fff;
				border: none;
				border-radius: 4px;
				cursor: pointer;
				transition: opacity 0.2s, transform 0.1s;
				margin-top: 8px;
			}
			.oko-split-next-banner .oko-split-resume-cta:hover { opacity: 0.92; }
			.oko-split-next-banner .oko-split-resume-cta:active { transform: translateY(1px); }
			.oko-split-next-banner .oko-split-resume-cta:disabled {
				background: #b78a8a;
				cursor: wait;
			}
			.oko-split-next-banner .oko-split-help {
				font-size: 0.9em;
				color: #6d4c00;
				margin: 8px 0 0;
				text-align: center;
			}
		</style>';

		echo '<div class="oko-split-next-banner">';
		echo '<span class="oko-split-progress">'
			. esc_html( sprintf(
				/* translators: 1 = current step (just completed), 2 = total */
				__( 'Step %1$d of %2$d completed', O_TEXTDOMAIN ),
				$current,
				$total
			) )
			. '</span>';

		echo '<h2>' . esc_html__( 'You have more deliveries to book', O_TEXTDOMAIN ) . '</h2>';

		echo '<p style="margin:0 0 4px;font-size:1.05em;">';
		echo esc_html( sprintf(
			/* translators: 1 = next step, 2 = total steps */
			__( 'Thanks for your order. You still need to book delivery %1$d of %2$d.', O_TEXTDOMAIN ),
			$next, $total
		) );
		echo '</p>';

		echo '<div class="oko-split-summary">';
		echo '<span class="label">'
			. esc_html( sprintf(
				/* translators: %d = step number */
				__( 'Next: delivery %d', O_TEXTDOMAIN ),
				$next
			) )
			. '</span>';
		echo '<strong>' . esc_html( $this->format_date_for_display( $next_group['suggested_date'] ) ) . '</strong>';
		echo ' — ' . esc_html( implode( ', ', $next_group['product_names'] ) );
		echo '</div>';

		$ajax_url = admin_url( 'admin-ajax.php' );
		$nonce    = wp_create_nonce( $this->nonce_action() );
		echo '<button type="button" id="oko-split-resume" class="oko-split-resume-cta">'
			. esc_html__( 'Book next delivery now', O_TEXTDOMAIN )
			. '</button>';

		echo '<p class="oko-split-help">'
			. esc_html__( 'You can also scroll down to see your order confirmation first.', O_TEXTDOMAIN )
			. '</p>';

		echo '</div>';
		?>
		<script>
		(function () {
			"use strict";
			var btn = document.getElementById('oko-split-resume');
			if (!btn) { return; }
			btn.addEventListener('click', function () {
				btn.disabled = true;
				btn.textContent = <?php echo wp_json_encode( __( 'Working…', O_TEXTDOMAIN ) ); ?>;
				var fd = new FormData();
				fd.append('action', 'oko_resume_split');
				fd.append('_wpnonce', <?php echo wp_json_encode( $nonce ); ?>);
				fetch(<?php echo wp_json_encode( $ajax_url ); ?>, {
					method: 'POST',
					credentials: 'same-origin',
					body: fd
				}).then(function (r) { return r.json(); }).then(function (data) {
					if (data && data.success && data.data && data.data.redirect) {
						window.location.href = data.data.redirect;
					} else {
						alert(<?php echo wp_json_encode( __( 'Could not resume split checkout. Please add the items to your cart manually.', O_TEXTDOMAIN ) ); ?>);
						btn.disabled = false;
					}
				}).catch(function () {
					alert(<?php echo wp_json_encode( __( 'Could not resume split checkout.', O_TEXTDOMAIN ) ); ?>);
					btn.disabled = false;
				});
			});
		})();
		</script>
		<?php
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * How one group is announced in the banner.
	 *
	 * A basket split across a pre-order and an ordinary delivery has to say
	 * which is which. "Levering 2 (10. december)" reads as a very late
	 * delivery; "Forudbestilling 2 (10. december)" reads as what it is, and
	 * explains on sight why that part carries its own fee and its own date.
	 *
	 * @param array $group  From compute_delivery_groups().
	 * @param int   $number Its place in the list, counting from one.
	 */
	protected function group_heading( array $group, int $number ): string {
		$date = (string) ( $group['suggested_date'] ?? '' );
		if ( $date === '' ) {
			return __( 'No delivery day available', O_TEXTDOMAIN );
		}

		$pre_order = ( $group['mode'] ?? self::MODE_NORMAL ) === self::MODE_PRE_ORDER;

		// A day is named only when it is the ONLY day this part could go out
		// on. Where several would do, the one shown was merely the soonest of
		// them, and printing it read as a decision — one the customer had not
		// made and we had not taken, since they pick the real day in the date
		// picker a moment later. What the banner is for is that the basket
		// cannot travel together, and that needs no date to say.
		//
		// A pre-order day usually is the only one, and there the date is a
		// fact rather than one option among several, so it stays.
		if ( count( (array) ( $group['possible_dates'] ?? array() ) ) !== 1 ) {
			return $pre_order
				/* translators: %d = its number in the list */
				? sprintf( __( 'Pre-order %d', O_TEXTDOMAIN ), $number )
				/* translators: %d = its number in the list */
				: sprintf( __( 'Delivery %d', O_TEXTDOMAIN ), $number );
		}

		$formatted = $this->format_date_for_display( $date );

		if ( $pre_order ) {
			return sprintf(
				/* translators: 1 = its number in the list, 2 = formatted date */
				__( 'Pre-order %1$d (%2$s)', O_TEXTDOMAIN ),
				$number,
				$formatted
			);
		}

		return sprintf(
			/* translators: 1 = its number in the list, 2 = formatted date */
			__( 'Delivery %1$d (%2$s)', O_TEXTDOMAIN ),
			$number,
			$formatted
		);
	}

	private function format_date_for_display( string $ymd ): string {
		if ( empty( $ymd ) ) { return ''; }
		try {
			$dt = new \DateTimeImmutable( $ymd, wp_timezone() );
			return wp_date( get_option( 'date_format', 'l, F j, Y' ), $dt->getTimestamp() );
		} catch ( \Throwable $e ) {
			return $ymd;
		}
	}
}
