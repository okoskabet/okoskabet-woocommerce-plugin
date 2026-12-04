<?php

/**
 * The batches a shop keeps on a product, sent to Økoskabet for the packing slip.
 *
 * Gaardmester, 10 November 2026: the packing slip is to say the best-before
 * date and the batch of what is in the box. The shop keeps them on the
 * product as a list, one row per batch — at Gaardmester an ACF repeater
 * `batch_oversigt` with `holdbarhedsdato` (d/m/Y) and `antal_enheder` — and
 * no two shops name or write them alike. So the shop says where they are
 * (settings: the field, its sub-fields and the date format), and until it
 * does, nothing is sent and the orders and the catalogue are as before.
 *
 * Every row is sent as it stands, the ones with nothing left included (Marc,
 * 4 December 2026: "så vi får al dataen sendt med, så vi efterfølgende kan
 * sortere i det i backenden"). Which of them the slip names is Økoskabet's
 * choice (`Okoskabet.Packing.Batch`), not the plugin's.
 *
 * A batch number is sent only from a sub-field the shop has pointed at.
 * Gaardmester has none: their own list shows "Batch 1/2" from the row's place,
 * and a place in a list is not a number anyone can trace.
 *
 * Shape, per row, each key only where the shop's row says it:
 *
 *     {"best_before": "2026-12-15", "quantity": 12, "batch": "L2231"}
 *
 * @package okoskabet_woocommerce_plugin
 */

/** The date format a shop is assumed to write in until it says otherwise: Danish, as ACF shows it. */
const OKO_BATCH_DATE_FORMAT = 'd/m/Y';

/** The most of a batch Økoskabet keeps a count of; what it stores a quantity in holds no more. */
const OKO_BATCH_MOST_UNITS = 2147483647;

/**
 * Where the shop keeps its batches, or `null` while it has not said.
 *
 * @return array{field:string,date:string,quantity:string,batch:string,format:string}|null
 */
function oko_batch_setup(): ?array
{
	$settings = o_get_settings();
	$field    = trim((string) ($settings['_batch_field'] ?? ''));
	if ($field === '') {
		return null;
	}

	$format = trim((string) ($settings['_batch_date_format'] ?? ''));

	return array(
		'field'    => $field,
		'date'     => trim((string) ($settings['_batch_date_subfield'] ?? '')),
		'quantity' => trim((string) ($settings['_batch_quantity_subfield'] ?? '')),
		'batch'    => trim((string) ($settings['_batch_number_subfield'] ?? '')),
		'format'   => $format !== '' ? $format : OKO_BATCH_DATE_FORMAT,
	);
}

/**
 * The product's batches as Økoskabet takes them, or `null` while the shop
 * has not said where they are — which leaves the key out, and Økoskabet keeps
 * what it had. An empty list is a product with none.
 *
 * A variation with no rows of its own has its parent's: that is where a shop
 * keeps a list for the product as a whole.
 *
 * Batches with something left come first, then those the shop has said are
 * gone, each in the shop's own order. Økoskabet keeps the first 20
 * (`Okoskabet.Packing.Batch`), and a product with a long history of used
 * batches at the top of its list would otherwise have the ones on the shelf
 * cut off (Marc, 4 December 2026). A row without a quantity may be on the
 * shelf, and goes with the first.
 *
 * @return array<int,array<string,int|string>>|null
 */
function oko_product_batches(\WC_Product $product): ?array
{
	$setup = oko_batch_setup();
	if ($setup === null) {
		return null;
	}

	$rows = oko_batch_rows((int) $product->get_id(), $setup);
	if ($rows === array() && $product instanceof \WC_Product_Variation) {
		$rows = oko_batch_rows((int) $product->get_parent_id(), $setup);
	}

	$left = array();
	$gone = array();
	foreach ($rows as $row) {
		$batch = oko_batch_entry($row, $setup);
		if ($batch === array()) {
			continue;
		}
		if (($batch['quantity'] ?? null) === 0) {
			$gone[] = $batch;
		} else {
			$left[] = $batch;
		}
	}

	return array_merge($left, $gone);
}

/**
 * The rows of the shop's field on one product, each keyed by sub-field name.
 *
 * Read through ACF where it is there, which answers a repeater as a list of
 * rows and a date in the field's return format. Without ACF — deactivated, or
 * a shop that keeps the list in plain meta — the meta is read as ACF stores
 * it (the row count under the field's name, then `<field>_<row>_<sub-field>`,
 * a date picker's date as `Ymd`), or as a list kept whole under the name.
 *
 * @param array{field:string,date:string,quantity:string,batch:string,format:string} $setup
 * @return array<int,array<string,mixed>>
 */
function oko_batch_rows(int $post_id, array $setup): array
{
	$field = $setup['field'];
	$value = function_exists('get_field') ? get_field($field, $post_id) : get_post_meta($post_id, $field, true);

	if (is_array($value)) {
		return array_values(array_filter($value, 'is_array'));
	}

	// ACF's own row count, read back as meta where ACF does not know the
	// field: as a number, or as the string WordPress keeps it as.
	if (! is_numeric($value) || (int) $value < 1) {
		return array();
	}

	$subfields = array_filter(array($setup['date'], $setup['quantity'], $setup['batch']));
	$rows      = array();
	for ($row = 0; $row < (int) $value; $row++) {
		$values = array();
		foreach ($subfields as $subfield) {
			$values[$subfield] = get_post_meta($post_id, $field . '_' . $row . '_' . $subfield, true);
		}
		$rows[] = $values;
	}

	return $rows;
}

/**
 * One row as Økoskabet takes it: only what the row says, and nothing for a
 * row that says nothing.
 *
 * @param array<string,mixed> $row
 * @param array{field:string,date:string,quantity:string,batch:string,format:string} $setup
 * @return array<string,int|string>
 */
function oko_batch_entry(array $row, array $setup): array
{
	$entry = array();

	if ($setup['date'] !== '') {
		$date = oko_batch_date($row[$setup['date']] ?? null, $setup['format']);
		if ($date !== null) {
			$entry['best_before'] = $date;
		}
	}

	if ($setup['quantity'] !== '') {
		$quantity = oko_batch_quantity($row[$setup['quantity']] ?? null);
		if ($quantity !== null) {
			$entry['quantity'] = $quantity;
		}
	}

	if ($setup['batch'] !== '') {
		$batch = $row[$setup['batch']] ?? null;
		$batch = is_scalar($batch) ? trim((string) $batch) : '';
		if ($batch !== '') {
			$entry['batch'] = $batch;
		}
	}

	return $entry;
}

/**
 * How many of a batch, as a whole number, or `null` for what is not a count.
 *
 * Written out in digits, as a person or ACF's number field writes it, with a
 * fraction rounded down. Not "1e30", which PHP reads as a number but no shop
 * means, and which would come out as any number at all once made whole. A
 * count beyond what Økoskabet stores is the most it stores.
 *
 * @param mixed $value
 */
function oko_batch_quantity($value): ?int
{
	if (is_int($value)) {
		return $value >= 0 ? min($value, OKO_BATCH_MOST_UNITS) : null;
	}
	if (is_float($value)) {
		$value = is_finite($value) ? sprintf('%.6F', $value) : '';
	}
	if (! is_string($value) || ! preg_match('/^\d+(?:[.,]\d+)?$/', trim($value))) {
		return null;
	}

	$whole = ltrim(preg_split('/[.,]/', trim($value))[0], '0');

	return strlen($whole) > 10 ? OKO_BATCH_MOST_UNITS : min((int) $whole, OKO_BATCH_MOST_UNITS);
}

/**
 * A shop's date as `Y-m-d`, or `null` for one that is not a date.
 *
 * In the shop's own format first, then as ACF stores a date picker (`Ymd`)
 * and as ISO, so a list read without ACF, or a shop that changed its return
 * format, still reads. A date that does not exist — 31/02 — is not a date.
 *
 * A year written with two digits, "15/12/26", reads as 2026: `Y` takes it as
 * the year 26, so the shop's format is also tried with `y`, and a year
 * outside this century is not taken from any of them.
 *
 * @param mixed $value
 */
function oko_batch_date($value, string $format): ?string
{
	if ($value instanceof \DateTimeInterface) {
		return $value->format('Y-m-d');
	}
	if (! is_scalar($value)) {
		return null;
	}

	$text = trim((string) $value);
	if ($text === '') {
		return null;
	}

	foreach (array_unique(array($format, str_replace('Y', 'y', $format), 'Ymd', 'Y-m-d')) as $candidate) {
		$date   = \DateTimeImmutable::createFromFormat('!' . $candidate, $text);
		$errors = \DateTimeImmutable::getLastErrors();
		if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
			continue;
		}
		$year = (int) $date->format('Y');
		if ($year >= 2000 && $year <= 2099) {
			return $date->format('Y-m-d');
		}
	}

	return null;
}
