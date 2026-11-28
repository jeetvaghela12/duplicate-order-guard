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
	 * Block reason: the same order was already placed and paid.
	 */
	const REASON_ALREADY_PLACED = 'already_placed';

	/**
	 * Fingerprint claimed by this request. Saved with the order once it is created.
	 *
	 * @var string|null
	 */
	private static $claimed_fingerprint = null;

	/**
	 * Connect the guard to WooCommerce.
	 *
	 * @return void
	 */
	public static function register() {
		// Priority 999: run after WooCommerce and other plugins have checked the form.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_checkout' ), 999, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'remember_order' ), 10, 1 );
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

		/*
		 * Only take a lock when WooCommerce is really going to create an order.
		 * WooCommerce creates it only when the submit is not an "update totals"
		 * submit and there are no error notices. If we took a lock in the other
		 * cases, the shopper's next, real submit would be wrongly blocked.
		 */
		if ( ! self::will_create_order( (array) $data, $errors ) ) {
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
		$errors->add( 'duplicate_order_guard', self::message( $decision, (array) $data ) );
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
			return self::allow_and_remember( $fingerprint );
		}

		$row = Store::find( $fingerprint );

		// The row was deleted between our two queries (cleanup). Try once more.
		if ( null === $row ) {
			return Store::claim( $fingerprint, $lock_seconds, $now )
				? self::allow_and_remember( $fingerprint )
				: self::block( self::REASON_IN_PROGRESS );
		}

		if ( Store::is_expired( $row, $now ) ) {
			return self::try_reclaim( $row, $fingerprint, $lock_seconds, $now );
		}

		// Another request with the same fingerprint is still running (double-click).
		if ( Store::STATE_LOCKED === $row->state ) {
			return self::block( self::REASON_IN_PROGRESS );
		}

		$order = $row->order_id ? wc_get_order( (int) $row->order_id ) : false;

		// The order was deleted, so there is nothing left to protect.
		if ( ! $order ) {
			return self::try_reclaim( $row, $fingerprint, $lock_seconds, $now );
		}

		if ( in_array( $order->get_status(), Settings::paid_statuses(), true ) ) {
			return self::block( self::REASON_ALREADY_PLACED, $order->get_id() );
		}

		// The order was created moments ago and its payment is still running.
		if ( 'pending' === $order->get_status() && self::is_recent( $order, $lock_seconds, $now ) ) {
			return self::block( self::REASON_IN_PROGRESS, $order->get_id() );
		}

		// Failed, cancelled or older pending order: allow a fair retry.
		return self::try_reclaim( $row, $fingerprint, $lock_seconds, $now );
	}

	/**
	 * After WooCommerce creates the order, save its ID on our row.
	 *
	 * @param int $order_id New order ID.
	 * @return void
	 */
	public static function remember_order( $order_id ) {
		if ( null === self::$claimed_fingerprint ) {
			return;
		}

		$fingerprint               = self::$claimed_fingerprint;
		self::$claimed_fingerprint = null;

		try {
			Store::mark_ordered( $fingerprint, $order_id, Settings::window_seconds(), time() );
		} catch ( \Throwable $e ) {
			Logger::error( 'Could not save order ' . absint( $order_id ) . '. ' . $e->getMessage() );
		}
	}

	/**
	 * Put the order number into the "already placed" message, or remove the
	 * placeholder when the number must not be shown.
	 *
	 * @param string $message Message with an optional {order_number} placeholder.
	 * @param string $number  Order number like "#123", or "" to hide it.
	 * @return string
	 */
	public static function fill_order_number( $message, $number ) {
		if ( '' !== $number ) {
			return str_replace( '{order_number}', $number, $message );
		}

		// "this order ({order_number})." becomes "this order.".
		$message = preg_replace( '/\s*\(\s*\{order_number\}\s*\)/', '', $message );
		$message = str_replace( '{order_number}', '', $message );

		return trim( (string) preg_replace( '/ {2,}/', ' ', $message ) );
	}

	/**
	 * Will WooCommerce create an order for this submit?
	 *
	 * Mirrors the check in WC_Checkout::process_checkout(). No order is created when:
	 * - the form has validation errors;
	 * - errors were added as notices instead (payment gateways and many other
	 *   plugins use wc_add_notice() for their checks);
	 * - the submit only updates totals. With JavaScript off, the
	 *   "Update country / region" button does this, and so does pressing Enter
	 *   in a form field.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors found so far.
	 * @return bool
	 */
	private static function will_create_order( $data, $errors ) {
		if ( $errors->has_errors() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the checkout nonce before this hook.
		if ( ! empty( $data['woocommerce_checkout_update_totals'] ) || isset( $_POST['woocommerce_checkout_update_totals'] ) ) {
			return false;
		}

		if ( function_exists( 'wc_notice_count' ) && wc_notice_count( 'error' ) > 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Re-claim an old row for this attempt.
	 *
	 * @param object $row          Row from the store.
	 * @param string $fingerprint  64 character hash.
	 * @param int    $lock_seconds Lock time.
	 * @param int    $now          Current Unix time.
	 * @return array Decision.
	 */
	private static function try_reclaim( $row, $fingerprint, $lock_seconds, $now ) {
		if ( Store::reclaim( $row, $lock_seconds, $now ) ) {
			return self::allow_and_remember( $fingerprint );
		}

		// Another request re-claimed the row a moment before us.
		return self::block( self::REASON_IN_PROGRESS );
	}

	/**
	 * Was the order created less than $seconds ago?
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $seconds Seconds.
	 * @param int       $now     Current Unix time.
	 * @return bool
	 */
	private static function is_recent( $order, $seconds, $now ) {
		$created = $order->get_date_created();

		return $created && ( $now - $created->getTimestamp() ) < $seconds;
	}

	/**
	 * Build the message for the shopper.
	 *
	 * The order number is only shown to the owner of that order.
	 *
	 * @param array $decision Decision.
	 * @param array $data     Posted checkout data.
	 * @return string
	 */
	private static function message( $decision, $data ) {
		if ( self::REASON_ALREADY_PLACED !== $decision['reason'] ) {
			return wp_kses_post( Settings::message_in_progress() );
		}

		$order  = wc_get_order( $decision['order_id'] );
		$number = ( $order && self::is_order_owner( $order, $data ) ) ? '#' . $order->get_order_number() : '';

		return wp_kses_post( self::fill_order_number( Settings::message_already_placed(), $number ) );
	}

	/**
	 * Is the current shopper the owner of this order?
	 *
	 * Logged in: the order belongs to their account.
	 * Guest: the order is a guest order with the same billing email.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Posted checkout data.
	 * @return bool
	 */
	private static function is_order_owner( $order, $data ) {
		$user_id = get_current_user_id();

		if ( $user_id > 0 ) {
			return (int) $order->get_customer_id() === $user_id;
		}

		$email = isset( $data['billing_email'] ) ? strtolower( trim( (string) $data['billing_email'] ) ) : '';

		return 0 === (int) $order->get_customer_id()
			&& '' !== $email
			&& strtolower( $order->get_billing_email() ) === $email;
	}

	/**
	 * Allow, and remember the fingerprint so the new order can be saved on it.
	 *
	 * @param string $fingerprint 64 character hash.
	 * @return array Decision.
	 */
	private static function allow_and_remember( $fingerprint ) {
		self::$claimed_fingerprint = $fingerprint;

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
