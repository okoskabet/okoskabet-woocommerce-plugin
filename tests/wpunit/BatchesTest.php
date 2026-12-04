<?php

/**
 * The batches a shop keeps on a product go to Økoskabet with the product and
 * with each order line, once the shop has said where they are.
 *
 * Gaardmester keeps them in an ACF repeater `batch_oversigt`, one row per
 * batch with `holdbarhedsdato` (d/m/Y) and `antal_enheder`, and no batch
 * number. ACF is not loaded here, so the rows are written as ACF stores them —
 * the row count under the field's name, then `<field>_<row>_<sub-field>`, a
 * date picker's date as `Ymd` — or as a list kept whole in plain meta.
 */
class BatchesTest extends \Codeception\TestCase\WPTestCase
{
	/** @var array<string,string> */
	private array $setup = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->setup = array();
		add_filter('o_get_settings', array($this, 'settings'));
	}

	public function tearDown(): void
	{
		remove_filter('o_get_settings', array($this, 'settings'));
		parent::tearDown();
	}

	/** @param mixed $settings */
	public function settings($settings): array
	{
		return array_merge((array) $settings, $this->setup);
	}

	// --- Not set up ----------------------------------------------------------

	public function test_a_shop_that_has_not_named_a_field_sends_what_it_always_has(): void
	{
		$product = $this->a_product_with_gaardmesters_rows();

		$this->assertNull(oko_product_batches($product));
		$this->assertArrayNotHasKey('batches', oko_catalogue_entry($product));
		$this->assertArrayNotHasKey('batches', $this->line_for($product));
	}

	// --- Gaardmester ---------------------------------------------------------

	public function test_every_row_goes_as_it_stands_the_empty_ones_too(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product_with_gaardmesters_rows();

		$expected = array(
			array('best_before' => '2026-12-15', 'quantity' => 12),
			array('best_before' => '2027-01-10', 'quantity' => 0),
		);
		$this->assertSame($expected, oko_product_batches($product));
		$this->assertSame($expected, oko_catalogue_entry($product)['batches']);
		$this->assertSame($expected, $this->line_for($product)['batches']);
	}

	public function test_a_list_kept_whole_is_read_in_the_shops_date_format(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'batch_oversigt', array(
			array('holdbarhedsdato' => '15/12/2026', 'antal_enheder' => '12'),
			array('holdbarhedsdato' => '5/1/2027', 'antal_enheder' => 3),
		));

		$this->assertSame(
			array(
				array('best_before' => '2026-12-15', 'quantity' => 12),
				array('best_before' => '2027-01-05', 'quantity' => 3),
			),
			oko_product_batches($product)
		);
	}

	public function test_a_product_with_no_rows_has_an_empty_list(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();

		$this->assertSame(array(), oko_product_batches($product));
		$this->assertSame(array(), oko_catalogue_entry($product)['batches']);
	}

	public function test_a_date_that_is_not_one_is_left_out_and_the_rest_of_the_row_kept(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'batch_oversigt', array(
			array('holdbarhedsdato' => '31/02/2026', 'antal_enheder' => '4'),
			array('holdbarhedsdato' => 'snart', 'antal_enheder' => '2'),
		));

		$this->assertSame(array(array('quantity' => 4), array('quantity' => 2)), oko_product_batches($product));
	}

	public function test_a_row_without_a_quantity_is_sent_with_its_date(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'batch_oversigt', array(
			array('holdbarhedsdato' => '15/12/2026', 'antal_enheder' => ''),
			array('holdbarhedsdato' => '', 'antal_enheder' => ''),
		));

		$this->assertSame(array(array('best_before' => '2026-12-15')), oko_product_batches($product));
	}

	public function test_a_year_written_with_two_digits_is_this_century(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'batch_oversigt', array(
			array('holdbarhedsdato' => '15/12/26', 'antal_enheder' => '1'),
			array('holdbarhedsdato' => '15/12/0026', 'antal_enheder' => '2'),
		));

		$this->assertSame(
			array(array('best_before' => '2026-12-15', 'quantity' => 1), array('quantity' => 2)),
			oko_product_batches($product)
		);
	}

	/** "1e30" is a number to PHP and to no shop; a count beyond what Økoskabet stores is the most it stores. */
	public function test_a_quantity_is_a_count_written_out_in_digits(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'batch_oversigt', array(
			array('holdbarhedsdato' => '01/12/2026', 'antal_enheder' => '1e30'),
			array('holdbarhedsdato' => '02/12/2026', 'antal_enheder' => '99999999999999999999'),
			array('holdbarhedsdato' => '03/12/2026', 'antal_enheder' => '7,5'),
			array('holdbarhedsdato' => '04/12/2026', 'antal_enheder' => '-3'),
			array('holdbarhedsdato' => '05/12/2026', 'antal_enheder' => 4.0),
			array('holdbarhedsdato' => '06/12/2026', 'antal_enheder' => 1e30),
		));

		$this->assertSame(
			array(
				array('best_before' => '2026-12-01'),
				array('best_before' => '2026-12-02', 'quantity' => 2147483647),
				array('best_before' => '2026-12-03', 'quantity' => 7),
				array('best_before' => '2026-12-04'),
				array('best_before' => '2026-12-05', 'quantity' => 4),
				array('best_before' => '2026-12-06', 'quantity' => 2147483647),
			),
			oko_product_batches($product)
		);
	}

	/**
	 * Økoskabet keeps the first 20. What is on the shelf comes first, so a long
	 * history of used batches never pushes it out; each group in the shop's order.
	 */
	public function test_batches_with_something_left_come_before_those_that_are_gone(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product();
		$rows    = array();
		for ($day = 1; $day <= 25; $day++) {
			$rows[] = array('holdbarhedsdato' => sprintf('%02d/11/2026', $day), 'antal_enheder' => '0');
		}
		$rows[] = array('holdbarhedsdato' => '10/12/2026', 'antal_enheder' => '5');
		$rows[] = array('holdbarhedsdato' => '11/12/2026', 'antal_enheder' => '');
		$rows[] = array('holdbarhedsdato' => '12/12/2026', 'antal_enheder' => '3');
		update_post_meta($product->get_id(), 'batch_oversigt', $rows);

		$batches = oko_product_batches($product);

		$this->assertCount(28, $batches, 'every row is still sent');
		$this->assertSame(
			array(
				array('best_before' => '2026-12-10', 'quantity' => 5),
				array('best_before' => '2026-12-11'),
				array('best_before' => '2026-12-12', 'quantity' => 3),
				array('best_before' => '2026-11-01', 'quantity' => 0),
			),
			array_slice($batches, 0, 4)
		);
	}

	// --- A batch number ------------------------------------------------------

	public function test_without_a_number_field_the_place_in_the_list_is_not_sent_as_one(): void
	{
		$this->set_up_as_gaardmester();
		$product = $this->a_product_with_gaardmesters_rows();

		foreach (oko_product_batches($product) as $batch) {
			$this->assertArrayNotHasKey('batch', $batch);
		}
	}

	public function test_a_shop_with_a_number_field_sends_the_number(): void
	{
		$this->setup = array(
			'_batch_field'             => 'lots',
			'_batch_date_subfield'     => 'best_before',
			'_batch_date_format'       => 'Y-m-d',
			'_batch_number_subfield'   => 'lot',
		);
		$product = $this->a_product();
		update_post_meta($product->get_id(), 'lots', array(
			array('best_before' => '2026-12-15', 'lot' => ' L2231 '),
			array('best_before' => '', 'lot' => 'L2232'),
		));

		$this->assertSame(
			array(
				array('best_before' => '2026-12-15', 'batch' => 'L2231'),
				array('batch' => 'L2232'),
			),
			oko_product_batches($product)
		);
	}

	// --- Variations ----------------------------------------------------------

	public function test_a_variation_without_rows_of_its_own_has_its_parents(): void
	{
		$this->set_up_as_gaardmester();
		$parent = new \WC_Product_Variable();
		$parent->set_name('Lammekølle');
		$parent->save();
		$this->give_gaardmesters_rows($parent->get_id());

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id($parent->get_id());
		$variation->set_regular_price('200');
		$variation->save();

		$this->assertCount(2, oko_product_batches($variation));
	}

	// --- Not an edit of the order --------------------------------------------

	/** A new batch on the shelf is an edit of the product, not of every open order with it. */
	public function test_batches_do_not_count_as_a_change_to_an_order(): void
	{
		$this->assertContains('batches', OKO_CATALOGUE_LINE_KEYS);

		$line     = array('product_id' => 1, 'quantity' => 2, 'batches' => array(array('best_before' => '2026-12-15')));
		$compared = oko_comparable_payload(array('line_items' => array($line)));

		$this->assertArrayNotHasKey('batches', $compared['line_items'][0]);
	}

	// --- Helpers -------------------------------------------------------------

	private function set_up_as_gaardmester(): void
	{
		$this->setup = array(
			'_batch_field'             => 'batch_oversigt',
			'_batch_date_subfield'     => 'holdbarhedsdato',
			'_batch_quantity_subfield' => 'antal_enheder',
		);
	}

	private function a_product(): \WC_Product
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Lammehjerter');
		$product->set_regular_price('110');
		$product->save();

		return $product;
	}

	/** Two rows as ACF stores them: one with 12 left, one with none. */
	private function a_product_with_gaardmesters_rows(): \WC_Product
	{
		$product = $this->a_product();
		$this->give_gaardmesters_rows($product->get_id());

		return wc_get_product($product->get_id());
	}

	private function give_gaardmesters_rows(int $id): void
	{
		update_post_meta($id, 'batch_oversigt', '2');
		update_post_meta($id, 'batch_oversigt_0_holdbarhedsdato', '20261215');
		update_post_meta($id, 'batch_oversigt_0_antal_enheder', '12');
		update_post_meta($id, 'batch_oversigt_1_holdbarhedsdato', '20270110');
		update_post_meta($id, 'batch_oversigt_1_antal_enheder', '0');
	}

	/** @return array<string,mixed> */
	private function line_for(\WC_Product $product): array
	{
		$order = wc_create_order();
		$order->add_product($product, 1);
		$order->save();

		return oko_order_line_items(wc_get_order($order->get_id()))[0];
	}
}
