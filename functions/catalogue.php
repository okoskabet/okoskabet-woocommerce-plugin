<?php

/**
 * The shop's catalogue, sent to Økoskabet.
 *
 * Members of Økoskabet's club buy goods across the shops' own webshops, and
 * what they can buy is what the shop's webshop sends: name, price with VAT,
 * stock, picture, link, categories and the visible attributes
 * (`POST /api/v1/products`, docs/klubben-katalogvarer.md in delivery_backend).
 * Marc, 24 November 2026: stock is fetched live from the plugin where it can
 * be, and what is sent here is the fallback, so it has to be fresh — the whole
 * catalogue once a day, and a product as soon as it or its stock changes.
 *
 * Whether Økoskabet wants it is Økoskabet's to say, per account, where admin
 * switches the shop on for the club (Marc, 1 December 2026: "det skal hænge
 * sammen og indstilles af admin"); there is nothing to tick here. An account
 * not switched on answers `catalogue_off`, and is sent nothing more until the
 * next day's run tries again, or until Økoskabet wakes the plugin to send
 * (`wake: catalogue` on the products route). The live lookup and the stock
 * Økoskabet sets need only the signature.
 *
 * What a product id *is* — for sale, gone, a variable product standing for its
 * variations — is decided when it is sent, never when it is noted. A product
 * deleted before the queue runs is then simply not there, and is sent as
 * `deleted`; a product changed five times in one save is sent once, as it ended.
 *
 * @package okoskabet_woocommerce_plugin
 */

/** Accounts that answered `catalogue_off`, by oko_merchant_account_key(), and when. */
const OKO_CATALOGUE_OFF_OPTION = '_oko_catalogue_off';

/** The daily run, which starts a chain of pages. */
const OKO_CATALOGUE_HOOK = 'okoskabet_send_catalogue';

/** One page of the whole catalogue. Argument: the last product id the chain has done. */
const OKO_CATALOGUE_PAGE_HOOK = 'okoskabet_send_catalogue_page';

/** Products that changed. Arguments: their ids, and how many times they have been tried. */
const OKO_CATALOGUE_PRODUCTS_HOOK = 'okoskabet_send_catalogue_products';

/** Seconds between whole catalogues. */
const OKO_CATALOGUE_INTERVAL = DAY_IN_SECONDS;

/** Products per page of the catalogue, and per call to Økoskabet (whose limit is 500). */
const OKO_CATALOGUE_BATCH = 100;

/** Tries at a list of changes Økoskabet did not take, before it is given up. */
const OKO_CATALOGUE_ATTEMPTS = 5;

/** Seconds before the first try again; each one after waits twice as long. */
const OKO_CATALOGUE_RETRY_SECONDS = 300;

/** Held while a page is sent, so two chains cannot run over each other. */
const OKO_CATALOGUE_LOCK_OPTION = '_oko_catalogue_lock';

/** What a page that died is given before its hold counts as abandoned. */
const OKO_CATALOGUE_LOCK_SECONDS = 600;

/** Most category names per product; Økoskabet cuts off beyond it. */
const OKO_CATALOGUE_MAX_CATEGORIES = 20;

/** On a product: when the stock Økoskabet last set on it was counted, in unix seconds. */
const OKO_CATALOGUE_STOCK_SET_AT_META = '_oko_stock_set_at';

add_action('action_scheduler_init', 'oko_schedule_catalogue');
add_action(OKO_CATALOGUE_HOOK, 'oko_start_catalogue');
add_action(OKO_CATALOGUE_PAGE_HOOK, 'oko_send_catalogue_page');
add_action(OKO_CATALOGUE_PRODUCTS_HOOK, 'oko_send_catalogue_products');

// A product, or its stock, changed.
add_action('woocommerce_new_product', 'oko_catalogue_note_product');
add_action('woocommerce_update_product', 'oko_catalogue_note_product');
add_action('woocommerce_new_product_variation', 'oko_catalogue_note_product');
add_action('woocommerce_update_product_variation', 'oko_catalogue_note_product');
add_action('woocommerce_product_set_stock', 'oko_catalogue_note_product');
add_action('woocommerce_variation_set_stock', 'oko_catalogue_note_product');
add_action('woocommerce_product_set_stock_status', 'oko_catalogue_note_product');
add_action('woocommerce_variation_set_stock_status', 'oko_catalogue_note_product');

// A product going away: its variations are noted while they can still be found.
add_action('wp_trash_post', 'oko_catalogue_note_post_going');
add_action('before_delete_post', 'oko_catalogue_note_post_going');
add_action('woocommerce_before_delete_product_variation', 'oko_catalogue_note_product');
add_action('transition_post_status', 'oko_catalogue_note_status_change', 10, 3);

/**
 * Whether Økoskabet said `catalogue_off` to this account within the day.
 *
 * Within the day only, so an account is tried again even if the daily run
 * that should clear it did not run.
 *
 * @param array<string,mixed> $merchant
 */
function oko_catalogue_off(array $merchant): bool
{
	$off = (array) get_option(OKO_CATALOGUE_OFF_OPTION, array());
	$at  = (int) ($off[oko_merchant_account_key($merchant)] ?? 0);

	return $at > time() - OKO_CATALOGUE_INTERVAL;
}

/**
 * Whether any account is to have the catalogue: one with a key that has not
 * said `catalogue_off` within the day.
 */
function oko_catalogue_wanted(): bool
{
	foreach (oko_web_sale_merchants() as $merchant) {
		if (! oko_catalogue_off($merchant)) {
			return true;
		}
	}

	return false;
}

/**
 * Økoskabet does not want this account's catalogue: nothing more is sent to
 * it until the next day's run.
 *
 * @param array<string,mixed> $merchant
 */
function oko_catalogue_mark_off(array $merchant): void
{
	$off = (array) get_option(OKO_CATALOGUE_OFF_OPTION, array());
	$off[oko_merchant_account_key($merchant)] = time();
	update_option(OKO_CATALOGUE_OFF_OPTION, $off, true);
}

/** Every account asked again, as the day's run and a wake from Økoskabet do. */
function oko_catalogue_clear_off(): void
{
	delete_option(OKO_CATALOGUE_OFF_OPTION);
}

/**
 * Keep the daily run scheduled while there is an account to send to, and
 * nothing at all while there is none.
 *
 * Asked where the commission-sale fetch is asked (oko_schedule_web_sale_orders),
 * for the same reasons: a shop that clears its scheduled actions would
 * otherwise stop sending without a word, and not on the shop's own pages.
 */
function oko_schedule_catalogue(): void
{
	if (! is_admin() && ! wp_doing_cron()) {
		return;
	}

	if (! function_exists('as_has_scheduled_action') || ! function_exists('as_unschedule_all_actions')) {
		return;
	}

	if (oko_web_sale_merchants() === array()) {
		// Asked on every admin page, so one question, not three: without the
		// daily run nothing schedules a page, and a page or a list of changes
		// left behind sends to no account.
		if (as_has_scheduled_action(OKO_CATALOGUE_HOOK)) {
			oko_unschedule_catalogue();
		}
		return;
	}

	if (! as_has_scheduled_action(OKO_CATALOGUE_HOOK, array(), OKO_WEB_SALE_GROUP)) {
		// A minute from now, so a shop that has just put in its key asks
		// straight away rather than tomorrow.
		as_schedule_recurring_action(time() + 60, OKO_CATALOGUE_INTERVAL, OKO_CATALOGUE_HOOK, array(), OKO_WEB_SALE_GROUP, true);
	}
}

/** Everything the catalogue has scheduled, gone. */
function oko_unschedule_catalogue(): void
{
	if (! function_exists('as_unschedule_all_actions')) {
		return;
	}

	// By hook alone: with a group and no arguments Action Scheduler cancels
	// only actions that have no arguments, and a page or a list of ids has
	// them. The hooks are this plugin's own.
	foreach (array(OKO_CATALOGUE_HOOK, OKO_CATALOGUE_PAGE_HOOK, OKO_CATALOGUE_PRODUCTS_HOOK) as $hook) {
		if (! function_exists('as_has_scheduled_action') || as_has_scheduled_action($hook)) {
			as_unschedule_all_actions($hook);
		}
	}
}

/**
 * The daily run, and a wake's: every account asked again, and the first page,
 * unless a chain is already on its way.
 *
 * A catalogue too big to send in a day would otherwise have a second chain
 * started behind the first, every day, each sending everything. An account
 * that is not to have it says so to the first page, and the chain stops there:
 * one call a day.
 */
function oko_start_catalogue(): void
{
	oko_catalogue_clear_off();

	if (! function_exists('as_has_scheduled_action') || as_has_scheduled_action(OKO_CATALOGUE_PAGE_HOOK)) {
		return;
	}

	as_enqueue_async_action(OKO_CATALOGUE_PAGE_HOOK, array(0), OKO_WEB_SALE_GROUP);
}

/**
 * One page of the whole catalogue: the products after the last one done, until
 * a hundred are sent, and the next page scheduled while there is one.
 *
 * Each page is an action of its own, so a catalogue of thousands is never one
 * request that runs out of time halfway, and a page that fails is only that page.
 *
 * Counted in what is sent, not in products: a variable product is all its
 * variations, and a page of a hundred of those is thousands of entries — one
 * action that runs out of time in the same place every day, and the chain
 * never gets past it. Picked up after the last id done, not at an offset: a
 * product taken off sale halfway would otherwise move every later one a place
 * forward, and one would be skipped that day.
 *
 * @param int|string $after As Action Scheduler hands it back from its arguments.
 */
function oko_send_catalogue_page($after = 0): void
{
	// Every account has said it does not want it: the chain ends here.
	if (! oko_catalogue_wanted()) {
		return;
	}

	$after = max(0, (int) $after);

	$hold = time() . ':' . wp_generate_uuid4();
	if (! oko_take_hold(OKO_CATALOGUE_LOCK_OPTION, $hold, OKO_CATALOGUE_LOCK_SECONDS)) {
		// Another page is being sent. This one waits its turn.
		as_schedule_single_action(time() + 60, OKO_CATALOGUE_PAGE_HOOK, array($after), OKO_WEB_SALE_GROUP);
		return;
	}

	try {
		$ids = oko_catalogue_page_ids($after);
		// For the product types below, and the posts wc_get_product() reads.
		_prime_post_caches($ids, true, true);
		$variations = oko_catalogue_variation_counts($ids);

		$page    = array();
		$entries = 0;
		$last    = $after;
		foreach ($ids as $id) {
			$last = $id;
			// Grouped, external and the like are not sold through Økoskabet,
			// and a day's run need not say so of each one every day; a change
			// to one is still sent, as gone.
			if (in_array(\WC_Product_Factory::get_product_type($id), array('simple', 'variable'), true)) {
				$page[]   = $id;
				$entries += 1 + ($variations[$id] ?? 0);
			}
			if ($entries >= OKO_CATALOGUE_BATCH) {
				break;
			}
		}

		// Stopped short of what was read, or read a full page: there may be
		// more. Scheduled before this page is sent, so a page that dies — a
		// product that will not be read, a product of thousands of variations
		// that runs out of time — is only that page, and the chain goes on.
		if ($ids !== array() && ($last !== end($ids) || count($ids) === OKO_CATALOGUE_BATCH)) {
			as_enqueue_async_action(OKO_CATALOGUE_PAGE_HOOK, array($last), OKO_WEB_SALE_GROUP);
		}

		if ($page !== array()) {
			oko_send_catalogue_ids($page);
		}
	} finally {
		oko_let_go_of_hold(OKO_CATALOGUE_LOCK_OPTION, $hold);
	}
}

/**
 * The next hundred published products after `$after`, by id.
 *
 * @return int[]
 */
function oko_catalogue_page_ids(int $after): array
{
	global $wpdb;

	return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
		$after,
		OKO_CATALOGUE_BATCH
	)));
}

/**
 * How many variations each of these products has, counted as
 * oko_catalogue_variation_ids() lists them: what a variable product comes to
 * on a page.
 *
 * @param int[] $parent_ids
 * @return array<int,int>
 */
function oko_catalogue_variation_counts(array $parent_ids): array
{
	global $wpdb;

	if ($parent_ids === array()) {
		return array();
	}

	$in   = implode(',', array_map('intval', $parent_ids));
	$rows = (array) $wpdb->get_results(
		"SELECT post_parent, COUNT(*) AS variations FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status NOT IN ('trash', 'auto-draft') AND post_parent IN ($in) GROUP BY post_parent"
	);

	$counts = array();
	foreach ($rows as $row) {
		$counts[(int) $row->post_parent] = (int) $row->variations;
	}

	return $counts;
}

/**
 * The products noted as changed, sent. Scheduled by oko_catalogue_flush().
 *
 * Tried again, later and later, while Økoskabet cannot be reached. Unlike a
 * page, a list of changes may say that a product is gone, and the daily run
 * never says so again: a deleted product is not in it, and Økoskabet would sell
 * it on.
 *
 * @param mixed      $ids
 * @param int|string $attempt How many times these have been tried before.
 */
function oko_send_catalogue_products($ids = array(), $attempt = 0): void
{

	$ids = array_values(array_filter(array_map('intval', (array) $ids), static fn(int $id): bool => $id > 0));
	if ($ids === array() || oko_send_catalogue_ids($ids)) {
		return;
	}

	$attempt = max(0, (int) $attempt) + 1;
	if ($attempt < OKO_CATALOGUE_ATTEMPTS) {
		as_schedule_single_action(
			time() + OKO_CATALOGUE_RETRY_SECONDS * 2 ** ($attempt - 1),
			OKO_CATALOGUE_PRODUCTS_HOOK,
			array($ids, $attempt),
			OKO_WEB_SALE_GROUP
		);
	}
}

/**
 * Products by id, as Økoskabet is to have them, to each account they belong to.
 *
 * @param int[] $ids
 * @return bool False where a call is worth trying again: Økoskabet could not be
 *              reached, or was not able to take it just then.
 */
function oko_send_catalogue_ids(array $ids): bool
{
	$merchants = oko_web_sale_merchants();
	if ($merchants === array()) {
		return true;
	}

	$ids = array_values(array_unique($ids));
	// One query for the posts and their meta, not one per product.
	_prime_post_caches($ids, true, true);

	// By id within each account, so each is in it once. A variable product
	// and its variations are noted together whenever it is saved, and the
	// variations then come twice — once by their own id, once by the
	// parent's — and Økoskabet refuses a call that names one product twice.
	$by_account = array();
	foreach ($ids as $id) {
		foreach (oko_catalogue_entries_for($id) as $entry) {
			$entry_id = (int) $entry['entry']['id'];

			if (! empty($entry['entry']['deleted'])) {
				// Gone is said to every account: what the product was filed
				// under, and so whose it was, may be gone with it.
				foreach (array_keys($merchants) as $index) {
					$by_account[$index][$entry_id] = $entry['entry'];
				}
				continue;
			}

			$index = oko_catalogue_account_index($entry['product'], $merchants);
			if ($index !== null) {
				$by_account[$index][$entry_id] = $entry['entry'];
			}
		}
	}

	$taken = true;
	foreach ($by_account as $index => $entries) {
		// Routed among every account, then left out for one that does not
		// want it: with one of two accounts left, every product would
		// otherwise go to that one.
		if (oko_catalogue_off($merchants[$index])) {
			continue;
		}
		foreach (array_chunk(array_values($entries), OKO_CATALOGUE_BATCH) as $chunk) {
			$taken = oko_post_catalogue($merchants[$index], $chunk) && $taken;
		}
	}

	return $taken;
}

/**
 * What one id is sent as: itself, its variations, or that it is gone.
 *
 * @return array<int,array{product:?\WC_Product,entry:array<string,mixed>}>
 */
function oko_catalogue_entries_for(int $id): array
{
	$product = wc_get_product($id);

	if (! $product instanceof \WC_Product) {
		return array(array('product' => null, 'entry' => oko_catalogue_gone($id)));
	}

	if ($product->is_type('variable')) {
		// The variable product is not sold itself; its variations are, each
		// under its own id. All of them, published or not, so one switched
		// off is said to be gone. And the product's own id is said to be gone
		// too: it may have been sold as a simple product until it became
		// variable, and Økoskabet ignores `deleted` for an id it never had.
		$entries  = array(array('product' => $product, 'entry' => oko_catalogue_gone($id)));
		$children = oko_catalogue_variation_ids($id);
		_prime_post_caches($children, false, true);
		foreach ($children as $child_id) {
			$child     = wc_get_product((int) $child_id);
			$entries[] = $child instanceof \WC_Product
				? array('product' => $child, 'entry' => oko_catalogue_entry($child))
				: array('product' => null, 'entry' => oko_catalogue_gone((int) $child_id));
		}
		return $entries;
	}

	if (! $product->is_type(array('simple', 'variation'))) {
		// Grouped, external and the like are not sent — but one that was
		// simple until a moment ago is still for sale at Økoskabet, and only
		// `deleted` takes it off.
		return array(array('product' => $product, 'entry' => oko_catalogue_gone($id)));
	}

	return array(array('product' => $product, 'entry' => oko_catalogue_entry($product)));
}

/**
 * One product as Økoskabet is to have it, or as gone.
 *
 * @return array<string,mixed>
 */
function oko_catalogue_entry(\WC_Product $product): array
{
	$price = oko_catalogue_selling_price($product);
	if ($price === null) {
		return oko_catalogue_gone((int) $product->get_id());
	}

	$entry = array(
		'id'             => (int) $product->get_id(),
		'name'           => oko_catalogue_name($product),
		'price'          => $price,
		'stock_quantity' => oko_catalogue_stock_quantity($product),
		'stock_status'   => (string) $product->get_stock_status(),
		'image'          => oko_product_image_url($product),
		'link'           => (string) $product->get_permalink(),
		'categories'     => oko_catalogue_categories($product),
		'properties'     => oko_product_properties($product),
	);

	// Only from a shop that has said where its batches are: a key left out
	// keeps what Økoskabet has, an empty list says the product has none.
	$batches = oko_product_batches($product);
	if ($batches !== null) {
		$entry['batches'] = $batches;
	}

	return $entry;
}

/**
 * The name a customer tells this product apart by.
 *
 * WooCommerce writes a variation's choices into its name only when it has
 * fewer than three attributes; with more, every variation is called what the
 * product is, and the club would list them all under one name at different
 * prices. The choices are added then, as the cart shows them.
 */
function oko_catalogue_name(\WC_Product $product): string
{
	$name = (string) $product->get_name();

	if ($product instanceof \WC_Product_Variation) {
		$choices = (string) wc_get_formatted_variation($product, true, false, false);
		if ($choices !== '' && strpos($name, $choices) === false) {
			$name .= ' - ' . $choices;
		}
	}

	return oko_plain_text($name);
}

/**
 * The price a product is sold at, or null where it is not for sale.
 *
 * One rule for the catalogue and the live lookup alike. A variation without a
 * price cannot be put in the basket, so it is not for sale either — and is
 * said to be gone rather than left out: one that had a price yesterday would
 * otherwise stay for sale at Økoskabet at that price, since only `deleted`
 * takes a product off.
 */
function oko_catalogue_selling_price(\WC_Product $product): ?string
{
	if (! oko_catalogue_for_sale($product)) {
		return null;
	}

	$price = oko_catalogue_price($product);

	return $price === '' && $product->is_type('variation') ? null : $price;
}

/** @return array{id:int,deleted:true} */
function oko_catalogue_gone(int $id): array
{
	return array('id' => $id, 'deleted' => true);
}

/**
 * Whether the shop sells this to anybody who comes by.
 *
 * Published, not hidden from the shop, and without a password; for a
 * variation, its parent as well. Marc, 24 November 2026: hidden and
 * password-protected goods are not for sale.
 */
function oko_catalogue_for_sale(\WC_Product $product): bool
{
	if ($product->get_status() !== 'publish') {
		return false;
	}

	if ($product->is_type('variation')) {
		$parent = wc_get_product($product->get_parent_id());

		return $parent instanceof \WC_Product && oko_catalogue_for_sale($parent);
	}

	if ($product->get_catalog_visibility() === 'hidden') {
		return false;
	}

	return (string) $product->get_post_password() === '';
}

/**
 * What a guest pays now, with VAT, as "49.00"; an empty string for no price.
 *
 * `get_price()` is the sale price while a sale runs. The VAT is the shop's own,
 * at its own address, whoever is asking. Not `wc_get_price_including_tax()`:
 * that reckons at the current customer's address, and under cron there is no
 * customer, so a shop that keeps its prices without VAT, with tax worked out
 * by the customer's address (WooCommerce's default), sent them without any.
 */
function oko_catalogue_price(\WC_Product $product): string
{
	if ((string) $product->get_price() === '') {
		return '';
	}

	$price = (float) $product->get_price();
	if (wc_tax_enabled() && $product->is_taxable() && ! wc_prices_include_tax()) {
		$taxes  = \WC_Tax::calc_tax($price, \WC_Tax::get_base_tax_rates($product->get_tax_class('unfiltered')), false);
		$price += array_sum($taxes);
	}

	return number_format(round($price, 2), 2, '.', '');
}

/** The count on the shelf, or null where the shop does not count this one. */
function oko_catalogue_stock_quantity(\WC_Product $product): ?int
{
	// managing_stock() is true for a variation whose parent counts for it,
	// and get_stock_quantity() then answers the parent's count.
	if (! $product->managing_stock()) {
		return null;
	}

	$quantity = $product->get_stock_quantity();

	return $quantity === null ? null : (int) $quantity;
}

/**
 * The product's own categories by name, without the shop's default one.
 *
 * A variation has none of its own; WooCommerce files the parent.
 *
 * @return string[]
 */
function oko_catalogue_categories(\WC_Product $product): array
{
	$id      = $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $product->get_id();
	$default = (int) get_option('default_product_cat', 0);

	// From the term cache: every variation of a product asks for the same.
	$terms = get_the_terms($id, 'product_cat');
	if (! is_array($terms)) {
		return array();
	}

	$names = array();
	foreach ((array) $terms as $term) {
		if (! $term instanceof \WP_Term || (int) $term->term_id === $default) {
			continue;
		}
		$name = oko_plain_text((string) $term->name);
		if ($name !== '') {
			$names[] = $name;
		}
	}

	return array_slice(array_values(array_unique($names)), 0, OKO_CATALOGUE_MAX_CATEGORIES);
}

/**
 * Which of the accounts a product is sent to.
 *
 * One account: that one. Several: the one the shop routes the product to at
 * checkout, by the parent for a variation, which is where the shop files it.
 *
 * @param array<int,array<string,mixed>> $merchants As oko_web_sale_merchants() has them.
 */
function oko_catalogue_account_index(?\WC_Product $product, array $merchants): ?int
{
	if (count($merchants) === 1) {
		return (int) array_key_first($merchants);
	}

	if (! $product instanceof \WC_Product || ! class_exists('\\okoskabet_woocommerce_plugin\\Integrations\\Merchant_Router')) {
		return null;
	}

	$owner_id = $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $product->get_id();
	$owner    = \okoskabet_woocommerce_plugin\Integrations\Merchant_Router::resolve_for_product($owner_id)['merchant'] ?? null;
	if (! is_array($owner)) {
		return null;
	}

	// The account by its key, as the list is: two records on one key are one
	// account at Økoskabet.
	$key = oko_merchant_account_key($owner);
	foreach ($merchants as $index => $merchant) {
		if (oko_merchant_account_key($merchant) === $key) {
			return (int) $index;
		}
	}

	return null;
}

/**
 * One call to Økoskabet with up to a hundred products.
 *
 * A failure is logged. Whether it is tried again is the caller's: a page is
 * sent again by the next whole catalogue, and Økoskabet counts stock older
 * than 48 hours as unconfirmed meanwhile.
 *
 * @param array<string,mixed>            $merchant
 * @param array<int,array<string,mixed>> $entries
 * @return bool False where trying again later may go better: no answer, too
 *              many calls, or Økoskabet failing. A refusal is not that.
 */
function oko_post_catalogue(array $merchant, array $entries): bool
{
	if ($entries === array()) {
		return true;
	}

	$merchant_id = (string) ($merchant['id'] ?? '?');
	$response    = oko_api_request(
		$merchant,
		'POST',
		'/api/v1/products',
		(string) wp_json_encode(
			array(
				// Where to ask live; the order carries the same, see there.
				'webshop_products_url' => oko_webshop_products_url($merchant),
				'products'             => array_values($entries),
			)
		),
		30
	);

	if (is_wp_error($response)) {
		error_log('okoskabet_woocommerce_plugin: Could not send the catalogue for merchant=' . $merchant_id . ': ' . $response->get_error_message());
		return false;
	}

	$code = (int) wp_remote_retrieve_response_code($response);

	// The account is not switched on for the club in Økoskabet's admin: not
	// a failure, and not logged, since a shop not in the club says so every
	// day.
	if ($code === 403 && oko_catalogue_refused_as($response) === 'catalogue_off') {
		oko_catalogue_mark_off($merchant);
		return true;
	}

	// 404 is an Økoskabet without the endpoint; said once a day per page it
	// would bury everything else in the log.
	if ($code !== 200 && $code !== 404) {
		error_log('okoskabet_woocommerce_plugin: Sending the catalogue for merchant=' . $merchant_id . ' answered ' . $code);
	}

	return $code !== 429 && $code < 500;
}

/**
 * The `error` code of Økoskabet's refusal, or an empty string.
 *
 * @param array<string,mixed> $response
 */
function oko_catalogue_refused_as($response): string
{
	$body = json_decode((string) wp_remote_retrieve_body($response), true);

	return is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : '';
}

/**
 * The products noted in this request, by id, sent once at its end.
 *
 * @return array<int,int>
 */
function &oko_catalogue_noted(): array
{
	static $noted = array();

	return $noted;
}

/**
 * Note a product to be sent when this request is done.
 *
 * Never sent here: this runs inside a save or inside the checkout, and a call
 * to Økoskabet there is the customer's wait. Saving a product fires several of
 * the hooks this listens on, and an order of twenty lines fires twenty stock
 * changes; noted by id, each is sent once.
 *
 * @param mixed $product An id or a product, as the hooks give it.
 */
function oko_catalogue_note_product($product): void
{
	if (! oko_catalogue_wanted()) {
		return;
	}

	$id = $product instanceof \WC_Product ? (int) $product->get_id() : (int) $product;
	if ($id <= 0) {
		return;
	}

	$noted = &oko_catalogue_noted();
	if ($noted === array() && ! has_action('shutdown', 'oko_catalogue_flush')) {
		add_action('shutdown', 'oko_catalogue_flush');
	}
	$noted[$id] = $id;
}

/**
 * A product going to the trash or deleted for good: it, and its variations,
 * while they can still be listed.
 *
 * @param int|string $post_id
 */
function oko_catalogue_note_post_going($post_id): void
{
	if (! oko_catalogue_wanted()) {
		return;
	}

	$post_id = (int) $post_id;
	$type    = get_post_type($post_id);
	if ($type !== 'product' && $type !== 'product_variation') {
		return;
	}

	oko_catalogue_note_product($post_id);

	if ($type === 'product') {
		foreach (oko_catalogue_variation_ids($post_id) as $child_id) {
			oko_catalogue_note_product($child_id);
		}
	}
}

/**
 * A product published, or no longer published.
 *
 * @param string   $new
 * @param string   $old
 * @param \WP_Post $post
 */
function oko_catalogue_note_status_change($new, $old, $post): void
{
	if ($new === $old || ($new !== 'publish' && $old !== 'publish')) {
		return;
	}
	if (! $post instanceof \WP_Post || ! in_array($post->post_type, array('product', 'product_variation'), true)) {
		return;
	}

	oko_catalogue_note_post_going($post->ID);
}

/**
 * Every variation of a product, whatever its status. Asked of the database,
 * not of WooCommerce, which lists only the ones it will show.
 *
 * @return int[]
 */
function oko_catalogue_variation_ids(int $parent_id): array
{
	return array_map('intval', get_posts(array(
		'post_parent' => $parent_id,
		'post_type'   => 'product_variation',
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
		// The shop's own order of them. get_posts() would otherwise go by
		// date, newest first, and variations saved in the same second come
		// in any order.
		'orderby'     => array('menu_order' => 'ASC', 'ID' => 'ASC'),
	)));
}

/**
 * What was noted in this request, handed to Action Scheduler: one action for
 * every hundred ids, run in a request of its own.
 */
function oko_catalogue_flush(): void
{
	$noted = &oko_catalogue_noted();
	$ids   = array_values($noted);
	$noted = array();

	if ($ids === array() || ! function_exists('as_enqueue_async_action')) {
		return;
	}

	sort($ids);
	foreach (array_chunk($ids, OKO_CATALOGUE_BATCH) as $chunk) {
		as_enqueue_async_action(OKO_CATALOGUE_PRODUCTS_HOOK, array($chunk), OKO_WEB_SALE_GROUP);
	}
}

/**
 * Price and stock of up to a hundred products, for the live lookup.
 *
 * A product that is not here is left out, as the lookup always has; one that
 * is here but not for sale is said to be gone; a variable product is not sold
 * itself and is left out.
 *
 * @param int[] $ids
 * @return array<int,array<string,mixed>>
 */
function oko_catalogue_stock_answer(array $ids): array
{
	$answer = array();
	foreach ($ids as $id) {
		$product = wc_get_product((int) $id);
		if (! $product instanceof \WC_Product || ! $product->is_type(array('simple', 'variation'))) {
			continue;
		}

		$price = oko_catalogue_selling_price($product);
		if ($price === null) {
			$answer[] = oko_catalogue_gone((int) $id);
			continue;
		}

		$answer[] = array(
			'id'             => (int) $id,
			'price'          => $price,
			'stock_quantity' => oko_catalogue_stock_quantity($product),
			'stock_status'   => (string) $product->get_stock_status(),
		);
	}

	return $answer;
}

/**
 * Stock as Økoskabet counts it, for a shop whose stock is kept at Økoskabet.
 *
 * Marc, 25–26 November 2026: stock goes both ways, and what differs is which
 * side is master. Where Økoskabet is, it tells the shop the whole number for
 * sale — never a change — and the shop takes it: stock is managed from then on,
 * and WooCommerce works out in stock or out of stock itself.
 *
 * Every product remembers when the number it was given was counted. A call
 * that was counted earlier than that is late, overtaken by a newer one, and
 * changes nothing; the same number twice is fine.
 *
 * An id is a product as the catalogue sends it: a simple product, or a
 * variation under its own id. Anything else the shop has under that id — a
 * variable product, which holds no stock of its own here, grouped, external,
 * or in the bin — is as good as not there.
 *
 * @param array<int,array{id:int|string,stock_quantity:int}> $entries Checked already: at most a hundred, quantities whole and not negative.
 * @param int $timestamp When Økoskabet counted, in unix seconds.
 * @return array{set:array<int,int|string>,missing:array<int,int|string>,stale:array<int,int|string>} Each id as it was asked.
 */
function oko_catalogue_set_stock(array $entries, int $timestamp): array
{
	$answer = array('set' => array(), 'missing' => array(), 'stale' => array());
	foreach ($entries as $entry) {
		$product = oko_catalogue_stock_product($entry['id']);
		if ($product === null) {
			$answer['missing'][] = $entry['id'];
			continue;
		}

		if ((int) $product->get_meta(OKO_CATALOGUE_STOCK_SET_AT_META) > $timestamp) {
			$answer['stale'][] = $entry['id'];
			continue;
		}

		// Its own stock, also for a variation whose parent kept it until now:
		// the number is this variation's, and would otherwise land on the parent.
		$product->set_manage_stock(true);
		$product->update_meta_data(OKO_CATALOGUE_STOCK_SET_AT_META, $timestamp);
		// Saves the product too, and tells everyone listening that the stock
		// changed — the catalogue among them.
		wc_update_product_stock($product, $entry['stock_quantity'], 'set');
		$answer['set'][] = $entry['id'];
	}

	return $answer;
}

/**
 * The product the catalogue sends under an id, or null.
 *
 * @param int|string $id A number, or a string of one; anything else is no product of ours.
 */
function oko_catalogue_stock_product($id): ?\WC_Product
{
	if (is_string($id) && ctype_digit($id)) {
		$id = (int) $id;
	}
	if (! is_int($id) || $id <= 0) {
		return null;
	}

	$product = wc_get_product($id);
	if (! $product instanceof \WC_Product || ! $product->is_type(array('simple', 'variation')) || $product->get_status() === 'trash') {
		return null;
	}

	return $product;
}
