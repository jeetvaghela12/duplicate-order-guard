<?php
/**
 * Plugin settings.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plugin settings, with safe defaults and range checks.
 *
 * Every value is checked again here when it is read, so a bad value in the
 * database (for example a window of 0 minutes) can never break the guard.
 * WordPress keeps options in memory after the first read, so these getters
 * are cheap to call more than once per request.
 */
final class Settings {

	/**
	 * Prefix for all option names.
	 */
	const PREFIX = 'duplicate_order_guard_';

	/**
	 * Mode that blocks duplicate orders.
	 */
	const MODE_BLOCK = 'block';

	/**
	 * Mode that never blocks, only logs what would have been blocked.
	 */
	const MODE_MONITOR = 'monitor';

	/**
	 * Is the guard switched on?
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return 'no' !== get_option( self::PREFIX . 'enabled', 'yes' );
	}

	/**
	 * Is the guard in Monitor mode (log only, never block)?
	 *
	 * @return bool
	 */
	public static function is_monitor_mode() {
		return self::MODE_MONITOR === get_option( self::PREFIX . 'mode', self::MODE_BLOCK );
	}

	/**
	 * How long a paid order blocks a repeat of the same order.
	 *
	 * @return int Seconds. Between 1 and 120 minutes, default 10 minutes.
	 */
	public static function window_seconds() {
		return self::number_in_range( get_option( self::PREFIX . 'window_minutes', 10 ), 1, 120, 10 ) * MINUTE_IN_SECONDS;
	}

	/**
	 * How long a running checkout holds its lock.
	 *
	 * @return int Seconds. Between 5 and 120, default 15.
	 */
	public static function lock_seconds() {
		return self::number_in_range( get_option( self::PREFIX . 'lock_seconds', 15 ), 5, 120, 15 );
	}

	/**
	 * Order statuses that count as "already placed".
	 *
	 * @return string[] Status slugs without the "wc-" prefix, for example "processing".
	 */
	public static function paid_statuses() {
		$statuses = get_option( self::PREFIX . 'paid_statuses', array( 'processing', 'on-hold', 'completed' ) );

		if ( ! is_array( $statuses ) || empty( $statuses ) ) {
			$statuses = array( 'processing', 'on-hold', 'completed' );
		}

		return array_values(
			array_map(
				static function ( $status ) {
					return sanitize_key( preg_replace( '/^wc-/', '', (string) $status ) );
				},
				$statuses
			)
		);
	}

	/**
	 * Should the shipping address be part of the fingerprint?
	 *
	 * @return bool
	 */
	public static function include_shipping() {
		return 'yes' === get_option( self::PREFIX . 'include_shipping', 'no' );
	}

	/**
	 * Message shown while the first checkout is still running.
	 *
	 * @return string
	 */
	public static function message_in_progress() {
		$message = (string) get_option( self::PREFIX . 'message_in_progress', '' );

		return '' === trim( $message ) ? self::default_message_in_progress() : $message;
	}

	/**
	 * Message shown when the same order was already placed.
	 *
	 * Can contain the {order_number} placeholder.
	 *
	 * @return string
	 */
	public static function message_already_placed() {
		$message = (string) get_option( self::PREFIX . 'message_already_placed', '' );

		return '' === trim( $message ) ? self::default_message_already_placed() : $message;
	}

	/**
	 * Default "in progress" message, used when the setting is empty.
	 *
	 * @return string
	 */
	public static function default_message_in_progress() {
		return __( 'Your order is already being processed. Please wait a moment and check your email.', 'duplicate-order-guard' );
	}

	/**
	 * Default "already placed" message, used when the setting is empty.
	 *
	 * @return string
	 */
	public static function default_message_already_placed() {
		return __( 'It looks like you already placed this order ({order_number}). Check your email or My Account. To buy again, change your cart or wait a few minutes.', 'duplicate-order-guard' );
	}

	/**
	 * Turn a stored value into a whole number inside a range.
	 *
	 * @param mixed $value    Stored value.
	 * @param int   $min      Lowest allowed value.
	 * @param int   $max      Highest allowed value.
	 * @param int   $fallback Value to use when the stored value is not a number.
	 * @return int
	 */
	private static function number_in_range( $value, $min, $max, $fallback ) {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}

		return max( $min, min( $max, absint( $value ) ) );
	}
}
