<?php
/**
 * Checkout guard: the decision rules.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Decides on every classic checkout submit: allow it, or block it as a duplicate.
 */
final class Guard {

	/**
	 * Block reason: a checkout with the same fingerprint is still running.
	 */
	const REASON_IN_PROGRESS = 'in_progress';

	/**
	 * Connect the guard to WooCommerce.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_checkout' ), 10, 2 );
	}

	/**
	 * Check one checkout submit. To block it, we add an error to $errors.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors found so far. WooCommerce stops the checkout if it has any.
	 * @return void
	 */
	public static function check_checkout( $data, $errors ) {
		if ( ! Settings::is_enabled() || ! $errors instanceof \WP_Error ) {
			return;
		}

		$cart = WC()->cart;

		if ( ! $cart ) {
			return;
		}

		try {
			$fingerprint = Fingerprint::from_checkout( (array) $data, $cart, Settings::include_shipping() );
			$decision    = self::decide( $fingerprint, time() );
		} catch ( \Throwable $e ) {
			// Fail open: a broken guard must never stop real sales.
			Logger::error( 'Check skipped, checkout allowed. ' . $e->getMessage() );
			return;
		}

		/**
		 * Filters the final decision for a checkout.
		 *
		 * @param array  $decision    Keys: block (bool), reason (string), order_id (int).
		 * @param string $fingerprint Fingerprint of this checkout.
		 * @param array  $data        Posted checkout data.
		 */
		$decision = apply_filters( 'duplicate_order_guard_should_block', $decision, $fingerprint, $data );

		if ( empty( $decision['block'] ) ) {
			return;
		}

		$summary = sprintf( '(%s) fingerprint %s, existing order %d.', $decision['reason'], Logger::short( $fingerprint ), $decision['order_id'] );

		if ( Settings::is_monitor_mode() ) {
			Logger::info( 'Monitor mode, checkout allowed. Would have blocked ' . $summary );
			return;
		}

		Logger::info( 'Blocked ' . $summary );
		$errors->add( 'duplicate_order_guard', wp_kses_post( Settings::message_in_progress() ) );
	}

	/**
	 * The decision rules (spec section 5).
	 *
	 * @param string $fingerprint 64 character hash.
	 * @param int    $now         Current Unix time.
	 * @return array Keys: block (bool), reason (string), order_id (int).
	 * @throws \RuntimeException On a database error. The caller fails open.
	 */
	public static function decide( $fingerprint, $now ) {
		$lock_seconds = Settings::lock_seconds();

		// No row yet: this is a new checkout.
		if ( Store::claim( $fingerprint, $lock_seconds, $now ) ) {
			return self::allow();
		}

		$row = Store::find( $fingerprint );

		// The row was deleted between our two queries (cleanup). Try once more.
		if ( null === $row ) {
			return Store::claim( $fingerprint, $lock_seconds, $now )
				? self::allow()
				: self::block( self::REASON_IN_PROGRESS );
		}

		// Another request with the same fingerprint is still running (double-click).
		if ( Store::STATE_LOCKED === $row->state && ! Store::is_expired( $row, $now ) ) {
			return self::block( self::REASON_IN_PROGRESS );
		}

		// Anything else: let the checkout through.
		return self::allow();
	}

	/**
	 * An "allow" decision.
	 *
	 * @return array Decision.
	 */
	private static function allow() {
		return array(
			'block'    => false,
			'reason'   => '',
			'order_id' => 0,
		);
	}

	/**
	 * A "block" decision.
	 *
	 * @param string $reason   One of the REASON_ constants.
	 * @param int    $order_id Existing order ID, if known.
	 * @return array Decision.
	 */
	private static function block( $reason, $order_id = 0 ) {
		return array(
			'block'    => true,
			'reason'   => $reason,
			'order_id' => (int) $order_id,
		);
	}
}
