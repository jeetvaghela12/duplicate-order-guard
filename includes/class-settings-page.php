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
				'desc'  => __( 'Stops the same order from being placed twice by mistake, for example after a double-click, a page refresh or a slow payment. Works with the classic checkout.', 'duplicate-order-guard' ),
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
				'desc_tip' => __( 'Try Monitor mode first. It writes what would have been blocked to WooCommerce > Status > Logs, without affecting shoppers.', 'duplicate-order-guard' ),
			),
			array(
				'title'             => __( 'Time window (minutes)', 'duplicate-order-guard' ),
				'id'                => $prefix . 'window_minutes',
				'type'              => 'number',
				'default'           => '10',
				'custom_attributes' => array(
					'min'  => 1,
					'max'  => 120,
					'step' => 1,
				),
				'desc_tip'          => __( 'After an order is placed, the exact same order is blocked for this long. 1 to 120 minutes.', 'duplicate-order-guard' ),
			),
			array(
				'title'             => __( 'Lock time (seconds)', 'duplicate-order-guard' ),
				'id'                => $prefix . 'lock_seconds',
				'type'              => 'number',
				'default'           => '15',
				'custom_attributes' => array(
					'min'  => 5,
					'max'  => 120,
					'step' => 1,
				),
				'desc_tip'          => __( 'How long a running checkout keeps its lock, to stop double-clicks. 5 to 120 seconds.', 'duplicate-order-guard' ),
			),
			array(
				'title'    => __( 'Paid order statuses', 'duplicate-order-guard' ),
				'id'       => $prefix . 'paid_statuses',
				'type'     => 'multiselect',
				'class'    => 'wc-enhanced-select',
				'default'  => array( 'processing', 'on-hold', 'completed' ),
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
