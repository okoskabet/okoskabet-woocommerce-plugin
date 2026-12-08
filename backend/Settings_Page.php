<?php

/**
 * okoskabet_woocommerce_plugin
 *
 * @package   okoskabet_woocommerce_plugin
 * @author    Kim Frederiksen <kim@heyrobot.com>
 * @copyright 2024 HeyRobot.AI aps
 * @license   GPL 2.0+
 * @link      https://heyrobot.ai
 */

namespace okoskabet_woocommerce_plugin\Backend;

use okoskabet_woocommerce_plugin\Engine\Base;

/**
 * Create the settings page in the backend
 */
class Settings_Page extends Base {

	/** The batches box's form, posted to admin-post.php. */
	const ACTION_SAVE_BATCHES = 'okoskabet_save_batches';

	/** The subscriptions box's form, posted to admin-post.php. */
	const ACTION_SAVE_SUBSCRIPTIONS = 'okoskabet_save_engine_subscriptions';

	/**
	 * The batch settings, read by functions/batches.php. Text fields.
	 *
	 * @var string[]
	 */
	const BATCH_KEYS = array(
		'_batch_field',
		'_batch_date_subfield',
		'_batch_date_format',
		'_batch_quantity_subfield',
		'_batch_number_subfield',
	);

	/**
	 * The subscriptions setting, read by functions/engine-subscriptions.php. A checkbox.
	 *
	 * @var string[]
	 */
	const SUBSCRIPTION_KEYS = array( '_engine_subscriptions' );

	/** Printed once, by whichever box comes first. */
	private static $box_style_printed = false;

	/**
	 * What each panel on the settings page puts in the address after a save,
	 * to say so once. WordPress takes them out of the address again as the
	 * page is shown (`wp_removable_query_args()`), so saving the main form or
	 * reloading afterwards does not say it again.
	 *
	 * @var string[]
	 */
	const SAVED_FLAGS = array(
		'oko_batches_saved',
		'oko_subscriptions_saved',
		'oko_merchants_saved',
		'oko_merchants_deleted',
		'oko_exc_saved',
		'oko_split_saved',
		'oko_fee_saved',
	);

	/**
	 * Initialize the class.
	 *
	 * @return void|bool
	 */
	public function initialize() {
		if ( !parent::initialize() ) {
			return;
		}

		// Add the options page and menu item.
		\add_action( 'admin_menu', array( $this, 'add_plugin_admin_menu' ) );

		$realpath        = (string) \realpath( __DIR__ );
		$plugin_basename = \plugin_basename( \plugin_dir_path( $realpath ) . O_TEXTDOMAIN . '.php' );
		\add_filter( 'plugin_action_links_' . $plugin_basename, array( $this, 'add_action_links' ) );

		// Divides the page: everything above is what every shop needs,
		// everything below is an extra the shop chooses. Priority 8 puts it
		// after the merchants table (5) and before the first extras, the
		// batches and subscriptions boxes (9).
		\add_action( 'okoskabet_after_settings_form', array( $this, 'render_extras_heading' ), 8 );

		// The first two extras, right under the heading. They used to be on
		// the main form and still live in its option row, see save_own_keys().
		\add_action( 'okoskabet_after_settings_form', array( $this, 'render_batches_box' ), 9 );
		\add_action( 'okoskabet_after_settings_form', array( $this, 'render_subscriptions_box' ), 9 );
		\add_action( 'admin_post_' . self::ACTION_SAVE_BATCHES, array( $this, 'handle_save_batches' ) );
		\add_action( 'admin_post_' . self::ACTION_SAVE_SUBSCRIPTIONS, array( $this, 'handle_save_subscriptions' ) );

		\add_filter( 'removable_query_args', array( $this, 'removable_saved_flags' ) );
	}

	/**
	 * Adds the panels' "saved" flags to the ones WordPress takes out of the address.
	 *
	 * @param string[] $args The removable query args so far.
	 * @return string[]
	 */
	public function removable_saved_flags( $args ) {
		return \array_merge( (array) $args, self::SAVED_FLAGS );
	}

	/**
	 * Batches, in a white box of its own.
	 *
	 * Off until the shop names its field: nothing is read and nothing is
	 * sent, see functions/batches.php.
	 *
	 * @return void
	 */
	public function render_batches_box() {
		if ( !\current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = \o_get_settings();
		$saved    = isset( $_GET['oko_batches_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$this->print_box_style();
		?>
		<div id="okoskabet-batches" class="oko-extra-box">
			<h2><?php \esc_html_e( 'Batches', O_TEXTDOMAIN ); ?></h2>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success inline"><p><?php \esc_html_e( 'Batch settings saved.', O_TEXTDOMAIN ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>">
				<?php \wp_nonce_field( self::ACTION_SAVE_BATCHES ); ?>
				<input type="hidden" name="action" value="<?php echo \esc_attr( self::ACTION_SAVE_BATCHES ); ?>" />
				<table class="form-table" role="presentation">
					<?php
					$this->text_row(
						'_batch_field',
						$settings,
						\__( 'The product field', O_TEXTDOMAIN ),
						\__( 'The product field that lists your batches, one row per batch, e.g. an ACF repeater. Its best-before dates, quantities and batch numbers go to Økoskabet with your products and with each order line, so the packing slip can show them. Every row is sent, also those with nothing left. Empty: nothing is sent.', O_TEXTDOMAIN ),
						'batch_oversigt'
					);
					$this->text_row(
						'_batch_date_subfield',
						$settings,
						\__( 'Best-before date', O_TEXTDOMAIN ),
						\__( 'The name of the field in each row that holds the best-before date.', O_TEXTDOMAIN ),
						'holdbarhedsdato'
					);
					$this->text_row(
						'_batch_date_format',
						$settings,
						\__( 'Date format', O_TEXTDOMAIN ),
						\__( 'How the date is written, in PHP\'s notation: d/m/Y is 15/12/2026, Y-m-d is 2026-12-15. A date stored by an ACF date picker is read either way.', O_TEXTDOMAIN ),
						'd/m/Y'
					);
					$this->text_row(
						'_batch_quantity_subfield',
						$settings,
						\__( 'Quantity', O_TEXTDOMAIN ),
						\__( 'The name of the field in each row that holds how many you have of the batch. Optional.', O_TEXTDOMAIN ),
						'antal_enheder'
					);
					$this->text_row(
						'_batch_number_subfield',
						$settings,
						\__( 'Batch number', O_TEXTDOMAIN ),
						\__( 'The name of the field in each row that holds the batch number. Optional: leave it empty if your batches have no number. The row\'s place in the list is not sent as one.', O_TEXTDOMAIN ),
						''
					);
					?>
				</table>
				<?php \submit_button( \__( 'Save batches', O_TEXTDOMAIN ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Subscriptions through Økoskabet, in a white box of its own.
	 *
	 * Off until the shop turns it on; see functions/engine-subscriptions.php.
	 *
	 * @return void
	 */
	public function render_subscriptions_box() {
		if ( !\current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = \o_get_settings();
		$saved    = isset( $_GET['oko_subscriptions_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$this->print_box_style();
		?>
		<div id="okoskabet-engine-subscriptions" class="oko-extra-box">
			<h2><?php \esc_html_e( 'Subscriptions', O_TEXTDOMAIN ); ?></h2>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success inline"><p><?php \esc_html_e( 'Subscription setting saved.', O_TEXTDOMAIN ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>">
				<?php \wp_nonce_field( self::ACTION_SAVE_SUBSCRIPTIONS ); ?>
				<input type="hidden" name="action" value="<?php echo \esc_attr( self::ACTION_SAVE_SUBSCRIPTIONS ); ?>" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oko_engine_subscriptions"><?php \esc_html_e( 'Subscriptions through Økoskabet', O_TEXTDOMAIN ); ?></label></th>
						<td>
							<input type="checkbox" id="oko_engine_subscriptions" name="_engine_subscriptions" value="on" <?php \checked( !empty( $settings['_engine_subscriptions'] ) ); ?> />
							<p class="description"><?php \esc_html_e( 'Products you tick "Subscription through Økoskabet" on can be bought as a subscription, with the rhythms and the discount you have switched on with Økoskabet. Økoskabet books every delivery and charges the customer\'s card on your own Flatpay (Frisbii) account; WooCommerce makes no renewal orders. Needs Frisbii Pay\'s card payment in the checkout and your Frisbii account connected with Økoskabet. The customer manages the subscription under My account → Subscriptions. Not for products sold with WooCommerce Subscriptions.', O_TEXTDOMAIN ); ?></p>
						</td>
					</tr>
				</table>
				<?php \submit_button( \__( 'Save subscription setting', O_TEXTDOMAIN ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * One text field in a box.
	 *
	 * @param string              $name        The setting's key in the option row.
	 * @param array<string,mixed> $settings    The option row.
	 * @param string              $label       Row heading.
	 * @param string              $help        Text under the field.
	 * @param string              $placeholder Shown while the field is empty.
	 * @return void
	 */
	private function text_row( string $name, array $settings, string $label, string $help, string $placeholder ) {
		$id = 'oko' . $name;
		?>
		<tr>
			<th scope="row"><label for="<?php echo \esc_attr( $id ); ?>"><?php echo \esc_html( $label ); ?></label></th>
			<td>
				<input type="text" class="regular-text" id="<?php echo \esc_attr( $id ); ?>" name="<?php echo \esc_attr( $name ); ?>" value="<?php echo \esc_attr( (string) ( $settings[ $name ] ?? '' ) ); ?>" placeholder="<?php echo \esc_attr( $placeholder ); ?>" />
				<p class="description"><?php echo \esc_html( $help ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * The white box: WordPress' postbox look, without the postbox's
	 * drag-and-fold behaviour. Any extra can use the class.
	 *
	 * @return void
	 */
	private function print_box_style() {
		if ( self::$box_style_printed ) {
			return;
		}
		self::$box_style_printed = true;
		?>
		<style>
			.oko-extra-box { background:#fff; border:1px solid #c3c4c7; box-shadow:0 1px 1px rgba(0,0,0,.04); padding:4px 20px 20px; margin-top:24px; }
			.oko-extra-box > h2 { margin:16px 0 8px; }
			.oko-extra-box .form-table { margin-top:0; }
		</style>
		<?php
	}

	/**
	 * Save the batches box.
	 *
	 * @return void
	 */
	public function handle_save_batches() {
		$this->handle_save( self::ACTION_SAVE_BATCHES, self::BATCH_KEYS, 'oko_batches_saved', 'okoskabet-batches' );
	}

	/**
	 * Save the subscriptions box.
	 *
	 * @return void
	 */
	public function handle_save_subscriptions() {
		$this->handle_save( self::ACTION_SAVE_SUBSCRIPTIONS, self::SUBSCRIPTION_KEYS, 'oko_subscriptions_saved', 'okoskabet-engine-subscriptions' );
	}

	/**
	 * Check, save and go back to the box.
	 *
	 * @param string   $action The form's action and nonce.
	 * @param string[] $keys   The keys the box owns.
	 * @param string   $flag   Query argument that shows the "saved" notice.
	 * @param string   $anchor The box's id on the page.
	 * @return void
	 */
	private function handle_save( string $action, array $keys, string $flag, string $anchor ) {
		if ( !\current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html__( 'You do not have access.', O_TEXTDOMAIN ) );
		}
		\check_admin_referer( $action );

		self::save_own_keys( \wp_unslash( $_POST ), $keys ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		\wp_safe_redirect(
			\add_query_arg(
				array( 'page' => O_TEXTDOMAIN, $flag => '1' ),
				\admin_url( 'admin.php' )
			) . '#' . $anchor
		);
		exit;
	}

	/**
	 * Write one box's keys into the main settings option, and nothing else.
	 *
	 * The row also holds the API key, the webhook secret and everything else
	 * on the main form, so it is read fresh and only these keys change. The
	 * main form, in turn, no longer has these fields, and CMB2 writes only
	 * the fields of the box it saves — so neither side can empty the other,
	 * whatever is unticked or left off the page.
	 *
	 * Stored the way CMB2 stored them: a ticked box as "on", text through
	 * sanitize_text_field(), and an empty value as no key at all.
	 *
	 * @param array<string,mixed> $posted The submitted form, already unslashed.
	 * @param string[]            $keys   The keys the box owns.
	 * @return void
	 */
	public static function save_own_keys( array $posted, array $keys ) {
		$option_key = O_TEXTDOMAIN . '-settings';
		$option     = (array) \get_option( $option_key, array() );

		foreach ( $keys as $key ) {
			$raw = $posted[ $key ] ?? '';
			if ( \in_array( $key, self::SUBSCRIPTION_KEYS, true ) ) {
				$value = $raw === 'on' ? 'on' : '';
			} else {
				$value = \sanitize_text_field( \is_string( $raw ) ? $raw : '' );
			}

			if ( $value === '' ) {
				unset( $option[ $key ] );
			} else {
				$option[ $key ] = $value;
			}
		}

		\update_option( $option_key, $option );
	}

	/**
	 * The heading over the extras.
	 *
	 * @return void
	 */
	public function render_extras_heading() {
		?>
		<h2 class="oko-settings-group" style="font-size:1.6em; margin-top:48px; padding-top:24px; border-top:1px solid #c3c4c7;">
			<?php \esc_html_e( 'Extra features', O_TEXTDOMAIN ); ?>
		</h2>
		<p class="description"><?php \esc_html_e( 'Features beyond the basics. Each one is switched on and off on its own.', O_TEXTDOMAIN ); ?></p>
		<?php
	}

	/**
	 * Register the administration menu for this plugin into the WordPress Dashboard menu.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function add_plugin_admin_menu() {
		/*
		 * Add a settings page for this plugin to the Settings menu
		 *
		 * @TODO:
		 *
		 * - Change 'manage_options' to the capability you see fit
		 *   For reference: http://codex.wordpress.org/Roles_and_Capabilities

		add_options_page( __( 'Page Title', O_TEXTDOMAIN ), O_NAME, 'manage_options', O_TEXTDOMAIN, array( $this, 'display_plugin_admin_page' ) );
		 *
		 */
		/*
		 * Add a settings page for this plugin to the main menu
		 *
		 */
		\add_menu_page( \__( 'okoskabet-woocommerce-plugin Settings', O_TEXTDOMAIN ), O_NAME, 'manage_options', O_TEXTDOMAIN, array( $this, 'display_plugin_admin_page' ), 'dashicons-hammer', 90 );
	}

	/**
	 * Render the settings page for this plugin.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function display_plugin_admin_page() {
		include_once O_PLUGIN_ROOT . 'backend/views/admin.php';
	}

	/**
	 * Add settings action link to the plugins page.
	 *
	 * @since 1.0.0
	 * @param array $links Array of links.
	 * @return array
	 */
	public function add_action_links( array $links ) {
		return \array_merge(
			array(
				'settings' => '<a href="' . \admin_url( 'options-general.php?page=' . O_TEXTDOMAIN ) . '">' . \__( 'Settings', O_TEXTDOMAIN ) . '</a>',
			),
			$links
		);
	}

}
