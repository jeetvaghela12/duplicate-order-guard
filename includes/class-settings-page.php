<?php
/**
 * Settings screen.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Adds our section to WooCommerce > Settings > Advanced.
 *
 * WooCommerce's settings API draws the form, checks the nonce and the
 * manage_woocommerce capability, and saves each field as its own option.
 * We only describe the fields.
 */
final class Settings_Page {

	/**
	 * Section ID in the URL: ...&tab=advanced&section=duplicate_order_guard.
	 */
	const SECTION = 'duplicate_order_guard';

	/**
	 * Statuses that can never count as "paid", because the guard must
	 * always let the shopper retry them.
	 */
	const NOT_PAID_STATUSES = array( 'pending', 'failed', 'cancelled', 'checkout-draft' );

	/**
	 * Connect the settings screen to WooCommerce.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'woocommerce_get_sections_advanced', array( __CLASS__, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_advanced', array( __CLASS__, 'add_settings' ), 10, 2 );

		/*
		 * Clean values before WooCommerce saves them.
		 *
		 * WooCommerce already handles the other fields: checkboxes become
		 * "yes" or "no", the select only accepts its own options, and
		 * textareas go through wp_kses_post(). Number fields and
		 * multiselects get only a basic clean, so we add our own checks.
		 */
		$prefix = 'woocommerce_admin_settings_sanitize_option_' . Settings::PREFIX;

		add_filter( $prefix . 'window_minutes', array( Settings::class, 'clean_window_minutes' ) );
		add_filter( $prefix . 'lock_seconds', array( Settings::class, 'clean_lock_seconds' ) );
		add_filter( $prefix . 'paid_statuses', array( __CLASS__, 'clean_paid_statuses' ) );

		// "Settings" link under the plugin name on the Plugins page.
		add_filter( 'plugin_action_links_' . plugin_basename( DUPLICATE_ORDER_GUARD_FILE ), array( __CLASS__, 'add_plugin_link' ) );
	}

	/**
	 * Address of our settings section.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=' . self::SECTION );
	}

	/**
	 * Add a "Settings" link before "Deactivate" on the Plugins page.
	 *
	 * Only shown to users who can open the settings page.
	 *
	 * @param array $links Action links for our plugin.
	 * @return array
	 */
	public static function add_plugin_link( $links ) {
		$links = (array) $links;

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::url() ),
				esc_html__( 'Settings', 'duplicate-order-guard' )
			)
		);

		return $links;
	}

	/**
	 * Keep only statuses that are on the list we offer.
	 *
	 * This stops a hand-made request from saving "failed" or "pending" as
	 * paid, which would block shoppers from retrying a failed payment.
	 * If nothing valid is left, the defaults are saved, because the guard
	 * would use the defaults anyway.
	 *
	 * @param mixed $value Posted value.
	 * @return string[] Status slugs.
	 */
	public static function clean_paid_statuses( $value ) {
		$allowed  = array_keys( self::status_options() );
		$statuses = array_values( array_intersect( array_map( 'strval', (array) $value ), $allowed ) );

		if ( empty( $statuses ) ) {
			$statuses = array_values( array_intersect( Settings::DEFAULT_PAID_STATUSES, $allowed ) );
		}

		return $statuses;
	}

	/**
	 * Add our section to the list under the Advanced tab.
	 *
	 * @param array $sections Section ID => label.
	 * @return array
	 */
	public static function add_section( $sections ) {
		$sections[ self::SECTION ] = __( 'Duplicate Order Guard', 'duplicate-order-guard' );

		return $sections;
	}

	/**
	 * Return our fields when our section is open.
	 *
	 * @param array  $settings        Fields of the current section.
	 * @param string $current_section Section ID from the URL.
	 * @return array
	 */
	public static function add_settings( $settings, $current_section ) {
		if ( self::SECTION !== $current_section ) {
			return $settings;
		}

		return self::fields();
	}

	/**
	 * Field definitions for the WooCommerce settings API.
	 *
	 * @return array
	 */
	public static function fields() {
		$prefix = Settings::PREFIX;

		return array(
			array(
				'title' => __( 'Duplicate Order Guard', 'duplicate-order-guard' ),
				'type'  => 'title',
				'desc'  => __( 'Stops the same order from being placed twice by mistake, for example after a double-click, a page refresh or a slow payment. Blocking works with the classic checkout. Flagging works with the classic checkout and the Checkout block.', 'duplicate-order-guard' ),
				'id'    => $prefix . 'options',
			),
			array(
				'title'   => __( 'Enable', 'duplicate-order-guard' ),
				'desc'    => __( 'Turn on duplicate order protection', 'duplicate-order-guard' ),
				'id'      => $prefix . 'enabled',
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'    => __( 'Mode', 'duplicate-order-guard' ),
				'id'       => $prefix . 'mode',
				'type'     => 'select',
				'class'    => 'wc-enhanced-select',
				'default'  => Settings::MODE_BLOCK,
				'options'  => array(
					Settings::MODE_BLOCK   => __( 'Block duplicate orders', 'duplicate-order-guard' ),
					Settings::MODE_MONITOR => __( 'Monitor only (log, never block)', 'duplicate-order-guard' ),
				),
				'desc_tip' => __( 'Try Monitor mode first. It writes what would have been blocked or flagged to WooCommerce > Status > Logs, without affecting shoppers or orders.', 'duplicate-order-guard' ),
			),
			array(
				'title'    => __( 'Flag duplicates', 'duplicate-order-guard' ),
				'desc'     => __( 'Put a paid order on hold when it repeats a paid order placed shortly before', 'duplicate-order-guard' ),
				'id'       => $prefix . 'flag_enabled',
				'type'     => 'checkbox',
				'default'  => 'yes',
				'desc_tip' => __( 'Catches duplicates that were created anyway, for example on the Checkout block or when requests arrive at the same moment. The order gets a note and the site admin gets an email. Nothing is cancelled or refunded.', 'duplicate-order-guard' ),
			),
			array(
				'title'             => __( 'Time window (minutes)', 'duplicate-order-guard' ),
				'id'                => $prefix . 'window_minutes',
				'type'              => 'number',
				'default'           => (string) Settings::WINDOW_DEFAULT,
				'custom_attributes' => array(
					'min'  => Settings::WINDOW_MIN,
					'max'  => Settings::WINDOW_MAX,
					'step' => 1,
				),
				'desc_tip'          => __( 'After an order is placed, the exact same order is blocked or flagged for this long. 1 to 120 minutes.', 'duplicate-order-guard' ),
			),
			array(
				'title'             => __( 'Lock time (seconds)', 'duplicate-order-guard' ),
				'id'                => $prefix . 'lock_seconds',
				'type'              => 'number',
				'default'           => (string) Settings::LOCK_DEFAULT,
				'custom_attributes' => array(
					'min'  => Settings::LOCK_MIN,
					'max'  => Settings::LOCK_MAX,
					'step' => 1,
				),
				'desc_tip'          => __( 'How long a running checkout keeps its lock, to stop double-clicks. 5 to 120 seconds.', 'duplicate-order-guard' ),
			),
			array(
				'title'    => __( 'Paid order statuses', 'duplicate-order-guard' ),
				'id'       => $prefix . 'paid_statuses',
				'type'     => 'multiselect',
				'class'    => 'wc-enhanced-select',
				'default'  => Settings::DEFAULT_PAID_STATUSES,
				'options'  => self::status_options(),
				'desc_tip' => __( 'An earlier order in one of these statuses counts as already placed.', 'duplicate-order-guard' ),
			),
			array(
				'title'    => __( 'Shipping address', 'duplicate-order-guard' ),
				'desc'     => __( 'Also compare the shipping address', 'duplicate-order-guard' ),
				'id'       => $prefix . 'include_shipping',
				'type'     => 'checkbox',
				'default'  => 'no',
				'desc_tip' => __( 'Turn this on if customers often send the same items to different addresses, for example as gifts.', 'duplicate-order-guard' ),
			),
			array(
				'title'       => __( 'Message: order in progress', 'duplicate-order-guard' ),
				'id'          => $prefix . 'message_in_progress',
				'type'        => 'textarea',
				'default'     => '',
				'placeholder' => Settings::default_message_in_progress(),
				'css'         => 'min-width: 400px; height: 60px;',
				'desc_tip'    => __( 'Shown while the first checkout is still running. Leave empty to use the default.', 'duplicate-order-guard' ),
			),
			array(
				'title'       => __( 'Message: order already placed', 'duplicate-order-guard' ),
				'id'          => $prefix . 'message_already_placed',
				'type'        => 'textarea',
				'default'     => '',
				'placeholder' => Settings::default_message_already_placed(),
				'css'         => 'min-width: 400px; height: 80px;',
				'desc'        => __( 'Use {order_number} to show the order number. It is only shown to the customer who owns that order. Leave empty to use the default.', 'duplicate-order-guard' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => $prefix . 'options',
			),
		);
	}

	/**
	 * Order statuses the store owner can pick as "paid".
	 *
	 * @return array Status slug without "wc-" => label.
	 */
	public static function status_options() {
		$options = array();

		foreach ( wc_get_order_statuses() as $key => $label ) {
			$slug = preg_replace( '/^wc-/', '', $key );

			if ( ! in_array( $slug, self::NOT_PAID_STATUSES, true ) ) {
				$options[ $slug ] = $label;
			}
		}

		return $options;
	}
}
