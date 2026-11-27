<?php
/**
 * Logging.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to the WooCommerce log (WooCommerce > Status > Logs),
 * under the source "duplicate-order-guard".
 *
 * Only short fingerprints (first 10 characters) and order IDs are logged,
 * never emails or addresses.
 */
final class Logger {

	/**
	 * Log source name shown in WooCommerce > Status > Logs.
	 */
	const SOURCE = 'duplicate-order-guard';

	/**
	 * Log an error, for example a database problem.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function error( $message ) {
		self::log( 'error', $message );
	}

	/**
	 * Log normal information, for example a blocked checkout.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function info( $message ) {
		self::log( 'info', $message );
	}

	/**
	 * Short version of a fingerprint that is safe to show in logs.
	 *
	 * @param string $fingerprint 64 character hash.
	 * @return string First 10 characters.
	 */
	public static function short( $fingerprint ) {
		return substr( (string) $fingerprint, 0, 10 );
	}

	/**
	 * Write one line to the WooCommerce log.
	 *
	 * @param string $level   Log level.
	 * @param string $message Message.
	 * @return void
	 */
	private static function log( $level, $message ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
	}
}
