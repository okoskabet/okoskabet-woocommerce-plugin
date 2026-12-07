<?php

/**
 * The classic checkout's layout script survives the page it is printed in.
 *
 * A block theme draws the classic checkout (do_blocks, priority 9) before
 * wptexturize (priority 10) runs over the page. wptexturize read a
 * comparison such as `j<bs.length` as the start of a tag, lost its place in
 * the script and turned every `&&` after it into `&#038;&#038;`: a syntax
 * error in the browser, so none of the script ran (go/no-go, 7/12-2026).
 */
class CheckoutLayoutScriptTest extends \Codeception\TestCase\WPTestCase
{
	public function test_wptexturize_leaves_the_script_as_it_was_written(): void
	{
		$script = $this->script();

		$this->assertStringContainsString('&&', $script);
		$this->assertSame($script, $this->texturized($script));
	}

	public function test_the_script_has_no_less_than_for_wptexturize_to_take_for_a_tag(): void
	{
		$body = preg_replace('#^<script>|</script>\s*$#', '', trim($this->script()));

		$this->assertStringNotContainsString('<', $body);
	}

	private function script(): string
	{
		ob_start();
		oko_print_checkout_layout_script('');

		return (string) ob_get_clean();
	}

	/** As the page gets it: the checkout's markup, then wptexturize over all of it. */
	private function texturized(string $script): string
	{
		$page = wptexturize('<div class="woocommerce">' . $script . '</div>');

		return substr($page, strlen('<div class="woocommerce">'), -strlen('</div>'));
	}
}
