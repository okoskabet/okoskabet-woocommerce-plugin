<?php

use okoskabet_woocommerce_plugin\Backend\Settings_Page;
use okoskabet_woocommerce_plugin\Integrations\Merchants;

/**
 * Batches and subscriptions sit in boxes of their own under "Extra features",
 * but their values stay in the main settings row next to the API key.
 *
 * Three forms now write that one row, so a save in any of them must leave the
 * others' values as they were: an unticked checkbox in one form is not "off"
 * for a field in another, and a field the main form does not show at the
 * moment (more than one merchant, the capture list) is not "empty".
 *
 * Each form is saved the way a browser does it: the page is drawn, the form's
 * fields are read out of the HTML as they would be submitted, and the result
 * is posted down the form's own path — CMB2 for the main form, admin-post.php
 * for the boxes.
 */
class SettingsBoxesTest extends \Codeception\TestCase\WPTestCase {

	/** Everything the row can hold, every checkbox ticked. */
	private const EVERYTHING = array(
		'_api_key'                          => 'k',
		'_display_option'                   => 'modal',
		'_maximum_days_in_future'           => '5',
		'_staging_api'                      => 'on',
		'_description_shipping_okoskabet'   => 'Skabstekst',
		'_description_shipping_private'     => 'Hjemmetekst',
		'_delivery_location_dropdown'       => 'on',
		'_delivery_location_dropdown_label' => 'Leveringsinfo',
		'_delivery_location_note_label'     => 'Leveres om natten',
		'_hide_wc_order_comments'           => 'on',
		'_ask_for_floor'                    => 'on',
		'_ask_for_addition_order'           => 'on',
		'_separate_shipping_label'          => 'Andre muligheder',
		'_address_autocomplete'             => 'on',
		'_webhook_secret'                   => 's',
		'_webhook_enabled'                  => 'on',
		'_payment_gateway'                  => 'stripe',
		'_capture_events'                   => array( 'label_printed' ),
		'_webhook_events'                   => array( 'fulfilled' ),
		'_split_checkout_enabled'           => 'on',
		'_split_banner_heading'             => 'To dage',
		'_batch_field'                      => 'batch_oversigt',
		'_batch_date_subfield'              => 'holdbarhedsdato',
		'_batch_date_format'                => 'd/m/Y',
		'_batch_quantity_subfield'          => 'antal_enheder',
		'_batch_number_subfield'            => 'batchnr',
		'_engine_subscriptions'             => 'on',
	);

	public function setUp(): void {
		parent::setUp();
		do_action( 'plugins_loaded' );
		if ( ! function_exists( 'new_cmb2_box' ) ) {
			$this->markTestSkipped( 'CMB2 is not loaded.' );
		}
		if ( ! has_action( 'admin_post_' . Settings_Page::ACTION_SAVE_BATCHES ) ) {
			( new Settings_Page() )->initialize();
		}

		// Økoskabet is not asked for anything here.
		add_filter( 'pre_http_request', array( $this, 'no_network' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( OKO_SETTINGS_SAVED_OPTION );
		delete_option( Merchants::OPTION_KEY );
		Merchants::purge_config_cache();
		$this->default_merchant( 'default' );
		update_option( O_TEXTDOMAIN . '-settings', self::EVERYTHING );
	}

	public function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		remove_filter( 'pre_http_request', array( $this, 'no_network' ) );
		parent::tearDown();
		// The database is rolled back, the statics are not: the next test
		// must not meet this test's merchants or settings row.
		$this->forget_statics();
	}

	// ------------------------------------------------------------------
	// Where things are
	// ------------------------------------------------------------------

	public function test_the_main_form_no_longer_has_the_batch_or_subscription_fields(): void {
		$names = array_keys( $this->main_form_as_submitted() );

		foreach ( array_merge( Settings_Page::BATCH_KEYS, Settings_Page::SUBSCRIPTION_KEYS ) as $key ) {
			$this->assertNotContains( $key, $names, "$key is still on the main form" );
		}
		$this->assertContains( '_api_key', $names, 'the main form is read at all' );
	}

	public function test_each_has_a_white_box_of_its_own_under_extra_features(): void {
		ob_start();
		do_action( 'okoskabet_after_settings_form' );
		$html = (string) ob_get_clean();

		$heading       = strpos( $html, 'oko-settings-group' );
		$batches       = strpos( $html, 'id="okoskabet-batches" class="oko-extra-box"' );
		$subscriptions = strpos( $html, 'id="okoskabet-engine-subscriptions" class="oko-extra-box"' );
		$this->assertNotFalse( $heading, 'the "Extra features" heading' );
		$this->assertNotFalse( $batches, 'the batches box' );
		$this->assertNotFalse( $subscriptions, 'the subscriptions box' );
		$this->assertGreaterThan( $heading, $batches, 'batches come under the heading' );
		$this->assertGreaterThan( $batches, $subscriptions, 'subscriptions after batches' );
		$this->assertSame( 1, substr_count( $html, '.oko-extra-box {' ), 'the box style is printed once' );

		$this->assertSame(
			array(
				'_batch_field'             => 'batch_oversigt',
				'_batch_date_subfield'     => 'holdbarhedsdato',
				'_batch_date_format'       => 'd/m/Y',
				'_batch_quantity_subfield' => 'antal_enheder',
				'_batch_number_subfield'   => 'batchnr',
			),
			array_intersect_key( $this->form_as_submitted( $html, "//div[@id='okoskabet-batches']//form" ), array_flip( Settings_Page::BATCH_KEYS ) ),
			'the batches box shows the stored values'
		);
		$this->assertSame(
			'on',
			$this->form_as_submitted( $html, "//div[@id='okoskabet-engine-subscriptions']//form" )['_engine_subscriptions'] ?? null,
			'the subscriptions box shows the box as ticked'
		);
	}

	public function test_the_box_style_is_printed_again_on_the_next_page(): void {
		foreach ( array( 'first', 'second' ) as $page ) {
			ob_start();
			do_action( 'okoskabet_after_settings_form' );
			$html = (string) ob_get_clean();
			$this->assertSame( 1, substr_count( $html, '.oko-extra-box {' ), "the $page page has the box style once" );
			$this->forget_statics();
		}
	}

	public function test_every_saved_flag_is_taken_out_of_the_address_again(): void {
		$removable = wp_removable_query_args();
		foreach ( Settings_Page::SAVED_FLAGS as $flag ) {
			$this->assertContains( $flag, $removable, "$flag would say \"saved\" again on the next save or reload" );
		}
	}

	public function test_every_saved_flag_a_panel_sets_is_listed(): void {
		$set = array();
		foreach ( array_merge( glob( O_PLUGIN_ROOT . 'backend/*.php' ), glob( O_PLUGIN_ROOT . 'integrations/*.php' ) ) as $file ) {
			preg_match_all( "/'(oko_[a-z_]+_(?:saved|deleted))'/", (string) file_get_contents( $file ), $found );
			$set = array_merge( $set, $found[1] );
		}
		$this->assertNotEmpty( $set, 'the panels are read at all' );
		foreach ( array_unique( $set ) as $flag ) {
			$this->assertContains( $flag, Settings_Page::SAVED_FLAGS, "$flag is set by a panel but not removable" );
		}
	}

	// ------------------------------------------------------------------
	// A box saved: everything else is left as it was
	// ------------------------------------------------------------------

	public function test_saving_batches_changes_batches_and_nothing_else(): void {
		$form = $this->box_as_submitted( 'okoskabet-batches' );
		$form['_batch_field']             = 'lots';
		$form['_batch_quantity_subfield'] = '';

		$this->post_box( $form );

		$expected = self::EVERYTHING;
		$expected['_batch_field'] = 'lots';
		unset( $expected['_batch_quantity_subfield'] );
		$this->assertSame( $expected, $this->settings() );
		$this->assertFalse( get_option( OKO_SETTINGS_SAVED_OPTION ), 'saving a box is not saving the main form' );
	}

	public function test_saving_subscriptions_unticked_turns_them_off_and_nothing_else(): void {
		$form = $this->box_as_submitted( 'okoskabet-engine-subscriptions' );
		unset( $form['_engine_subscriptions'] ); // Unticked: the browser sends nothing.

		$this->post_box( $form );

		$expected = self::EVERYTHING;
		unset( $expected['_engine_subscriptions'] );
		$this->assertSame( $expected, $this->settings() );
		$this->assertFalse( get_option( OKO_SETTINGS_SAVED_OPTION ), 'saving a box is not saving the main form' );
	}

	public function test_subscriptions_can_be_turned_on_again(): void {
		$settings = self::EVERYTHING;
		unset( $settings['_engine_subscriptions'] );
		update_option( O_TEXTDOMAIN . '-settings', $settings );

		$form = $this->box_as_submitted( 'okoskabet-engine-subscriptions' );
		$this->assertArrayNotHasKey( '_engine_subscriptions', $form, 'the box shows it as off' );
		$form['_engine_subscriptions'] = 'on';

		$this->post_box( $form );

		$this->assertSame( 'on', $this->settings()['_engine_subscriptions'] ?? null );
		$this->assertSame( $settings, array_diff_key( $this->settings(), array( '_engine_subscriptions' => 1 ) ) );
	}

	public function test_saving_batches_with_every_main_checkbox_already_off_leaves_them_off(): void {
		// The other way round: what is off and absent in the row must not be
		// switched on, nor anything added, by a box save.
		$settings = array_diff_key(
			self::EVERYTHING,
			array_flip( array( '_staging_api', '_hide_wc_order_comments', '_ask_for_floor', '_ask_for_addition_order', '_address_autocomplete', '_webhook_enabled', '_engine_subscriptions' ) )
		);
		update_option( O_TEXTDOMAIN . '-settings', $settings );

		$this->post_box( $this->box_as_submitted( 'okoskabet-batches' ) );

		$this->assertSame( $settings, $this->settings() );
	}

	// ------------------------------------------------------------------
	// The main form saved: the boxes' values are left as they were
	// ------------------------------------------------------------------

	public function test_saving_the_main_form_with_boxes_unticked_keeps_the_boxes(): void {
		$form   = $this->main_form_as_submitted();
		$before = $this->settings(); // After the page has been drawn once, as the shop saw it.
		unset( $form['_staging_api'], $form['_hide_wc_order_comments'] ); // Unticked.
		$form['_delivery_location_note_label'] = 'Ny tekst';

		$this->post_main_form( $form );

		$after = $this->settings();
		// The save took: otherwise everything below would hold by default.
		$this->assertSame( 'Ny tekst', $after['_delivery_location_note_label'] ?? null );
		$this->assertArrayNotHasKey( '_staging_api', $after );
		$this->assertArrayNotHasKey( '_hide_wc_order_comments', $after );
		$this->assertSame( '1', (string) get_option( OKO_SETTINGS_SAVED_OPTION ), 'the main form\'s own save hooks ran' );

		$this->assertNothingOffTheFormChanged( $before, $after, $form );
		foreach ( array_merge( Settings_Page::BATCH_KEYS, Settings_Page::SUBSCRIPTION_KEYS ) as $key ) {
			$this->assertSame( self::EVERYTHING[ $key ], $after[ $key ] ?? null, "$key survived the main form" );
		}
	}

	public function test_saving_the_main_form_with_more_than_one_merchant_keeps_the_boxes_and_the_hidden_fields(): void {
		// More than one merchant: the API key, staging, the secret and the
		// event lists leave the main form for the merchants table.
		$this->default_merchant( 'default', array( 'anden' => array( 'id' => 'anden', 'label' => 'Anden', 'api_key' => 'k2', 'webhook_secret' => 's2' ) ) );
		$this->assertTrue( Merchants::is_multi_merchant_mode() );

		$form   = $this->main_form_as_submitted();
		$before = $this->settings();
		foreach ( array( '_api_key', '_staging_api', '_webhook_secret', '_capture_events', '_webhook_events' ) as $hidden ) {
			$this->assertArrayNotHasKey( $hidden, $form, "$hidden is not on the form with two merchants" );
		}
		unset( $form['_ask_for_floor'] ); // Unticked.

		$this->post_main_form( $form );

		$after = $this->settings();
		$this->assertArrayNotHasKey( '_ask_for_floor', $after, 'the save took' );
		$this->assertNothingOffTheFormChanged( $before, $after, $form );
		foreach ( array( '_api_key', '_staging_api', '_webhook_secret', '_capture_events', '_webhook_events' ) as $hidden ) {
			$this->assertSame( self::EVERYTHING[ $hidden ], $after[ $hidden ] ?? null, "$hidden survived" );
		}
		foreach ( array_merge( Settings_Page::BATCH_KEYS, Settings_Page::SUBSCRIPTION_KEYS ) as $key ) {
			$this->assertSame( self::EVERYTHING[ $key ], $after[ $key ] ?? null, "$key survived the main form" );
		}
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	private function assertNothingOffTheFormChanged( array $before, array $after, array $form ): void {
		foreach ( $before as $key => $value ) {
			if ( array_key_exists( $key, $form ) || in_array( $key, array( '_staging_api', '_hide_wc_order_comments', '_ask_for_floor' ), true ) ) {
				continue;
			}
			$this->assertSame( $value, $after[ $key ] ?? null, "$key was not on the form and must not change" );
		}
	}

	/** A single merchant, plus any others. */
	private function default_merchant( string $id, array $others = array() ): void {
		Merchants::save_config( array(
			'default_merchant_id' => $id,
			'merchants'           => array(
				$id => array(
					'id'                             => $id,
					'label'                          => 'Default merchant',
					'api_key'                        => self::EVERYTHING['_api_key'],
					'webhook_secret'                 => self::EVERYTHING['_webhook_secret'],
					'staging'                        => true,
					'description_shipping_okoskabet' => self::EVERYTHING['_description_shipping_okoskabet'],
					'description_shipping_private'   => self::EVERYTHING['_description_shipping_private'],
					'maximum_days_in_future'         => 5,
					'payment_gateway'                => self::EVERYTHING['_payment_gateway'],
					'capture_events'                 => self::EVERYTHING['_capture_events'],
					'webhook_events'                 => self::EVERYTHING['_webhook_events'],
				),
			) + $others,
		) );
		Merchants::purge_config_cache();
	}

	private function settings(): array {
		wp_cache_delete( O_TEXTDOMAIN . '-settings', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return (array) get_option( O_TEXTDOMAIN . '-settings', array() );
	}

	/** The settings page's main form, drawn as for a fresh request. */
	private function draw_main_form(): string {
		$this->forget_statics();

		ob_start();
		include O_PLUGIN_ROOT . 'backend/views/settings.php';
		return (string) ob_get_clean();
	}

	/**
	 * CMB2 keeps the row and the box (with every field it was ever given) in
	 * statics, and Merchants its config; a request starts without any.
	 */
	private function forget_statics(): void {
		$sets = new \ReflectionProperty( \CMB2_Options::class, 'option_sets' );
		$sets->setAccessible( true );
		$sets->setValue( null, array() );
		\CMB2_Boxes::remove( O_TEXTDOMAIN . '_options' );
		Merchants::purge_config_cache();
		// One request prints the box style once; each test is a request.
		$printed = new \ReflectionProperty( Settings_Page::class, 'box_style_printed' );
		$printed->setAccessible( true );
		$printed->setValue( null, false );
	}

	private function main_form_as_submitted(): array {
		return $this->form_as_submitted( $this->draw_main_form(), "//form[@id='" . O_TEXTDOMAIN . "_options']" );
	}

	/** Post the main form: the page is drawn again with it, and CMB2 saves on the way. */
	private function post_main_form( array $form ): void {
		$_POST    = $form;
		$_REQUEST = $form;
		$this->draw_main_form();
		$_POST    = array();
		$_REQUEST = array();
	}

	private function box_as_submitted( string $box_id ): array {
		$page = new Settings_Page();
		ob_start();
		$box_id === 'okoskabet-batches' ? $page->render_batches_box() : $page->render_subscriptions_box();
		return $this->form_as_submitted( (string) ob_get_clean(), "//div[@id='$box_id']//form" );
	}

	/** Post a box to admin-post.php, as its form names the action. */
	private function post_box( array $form ): void {
		$_POST    = $form;
		$_REQUEST = $form;
		add_filter( 'wp_redirect', array( $this, 'stop_at_the_redirect' ) );
		try {
			do_action( 'admin_post_' . $form['action'] );
			$this->fail( 'The handler ends in a redirect.' );
		} catch ( \RuntimeException $redirected ) {
			$this->assertSame( 'redirect', $redirected->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', array( $this, 'stop_at_the_redirect' ) );
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	/**
	 * What a browser sends for one form on the page: unticked boxes and
	 * radios are left out, a `[]` name becomes a list.
	 */
	private function form_as_submitted( string $html, string $form_xpath ): array {
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new \DOMXPath( $doc );
		$form  = $xpath->query( $form_xpath )->item( 0 );
		$this->assertNotNull( $form, "no form at $form_xpath" );

		$sent = array();
		foreach ( $xpath->query( './/input | .//select | .//textarea', $form ) as $control ) {
			$name = $control->getAttribute( 'name' );
			$type = strtolower( $control->getAttribute( 'type' ) );
			if ( $name === '' || ( in_array( $type, array( 'checkbox', 'radio' ), true ) && ! $control->hasAttribute( 'checked' ) ) ) {
				continue;
			}
			if ( $control->nodeName === 'select' ) {
				$options = $xpath->query( './/option', $control );
				$value   = $options->length ? $options->item( 0 )->getAttribute( 'value' ) : '';
				foreach ( $options as $option ) {
					if ( $option->hasAttribute( 'selected' ) ) {
						$value = $option->getAttribute( 'value' );
					}
				}
			} elseif ( $control->nodeName === 'textarea' ) {
				$value = $control->textContent;
			} else {
				$value = $control->getAttribute( 'value' );
			}

			if ( substr( $name, -2 ) === '[]' ) {
				$sent[ substr( $name, 0, -2 ) ][] = $value;
			} else {
				$sent[ $name ] = $value;
			}
		}

		return $sent;
	}

	/** `exit` after the redirect; a test cannot. */
	public function stop_at_the_redirect(): void {
		throw new \RuntimeException( 'redirect' );
	}

	public function no_network() {
		return new \WP_Error( 'no_network', 'Not in tests.' );
	}
}
