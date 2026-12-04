<?php

/**
 * Our add-on field is drawn without "(optional)".
 *
 * On the shop's own add-on method the checkout refuses the order without the
 * number (#99), and "(valgfri)" next to the field said the opposite. Other
 * fields keep WooCommerce's marking.
 */
class AddonFieldLabelTest extends \Codeception\TestCase\WPTestCase
{
	public function test_our_add_on_field_says_nothing_about_being_optional(): void
	{
		$html = $this->field('billing_okoskabet_addon_order', 'Tillæg til en tidligere ordre? Skriv ordrenummeret her');

		$this->assertStringContainsString('Tillæg til en tidligere ordre? Skriv ordrenummeret her', $html);
		$this->assertStringNotContainsString('class="optional"', $html);
	}

	public function test_other_fields_keep_it(): void
	{
		$this->assertStringContainsString('class="optional"', $this->field('billing_company', 'Firmanavn'));
	}

	/** A shop's own add-on field is drawn as the shop set it up. */
	public function test_a_shops_own_field_keeps_it_too(): void
	{
		$this->assertStringContainsString('class="optional"', $this->field('billing_order_id', 'Tillægsordre ID'));
	}

	private function field(string $key, string $label): string
	{
		return (string) woocommerce_form_field($key, array(
			'type'     => 'text',
			'label'    => $label,
			'required' => false,
			'return'   => true,
		));
	}
}
