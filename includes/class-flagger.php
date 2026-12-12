<?php
/**
 * Flag mode: catch duplicates that were created anyway.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Puts a paid order on hold when it looks like a repeat of a paid order
 * placed shortly before it.
 *
 * The checkout guard stops most duplicates before they are created, but only
 * on the classic checkout, and requests that arrive at the very same moment
 * can still slip through. Flag mode runs after an order is paid, so it works
 * with the classic checkout and the Checkout block alike. It never cancels or
 * refunds anything: the store owner decides.
 */
final class Flagger {

	/**
	 * Action Scheduler hook for the second check.
	 */
	const RECHECK_HOOK = 'duplicate_order_guard_recheck_order';

	/**
	 * Action Scheduler group for our actions.
	 */
	const GROUP = 'duplicate-order-guard';

	/**
	 * Seconds to wait before the second check.
	 *
	 * When two orders are paid at the same moment, neither can see the other
	 * yet. A minute later both are saved, so the later one is found.
	 */
	const RECHECK_DELAY = 60;

	/**
	 * Order meta key: ID of the order this one seems to repeat.
	 */
	const META_DUPLICATE_OF = '_duplicate_order_guard_duplicate_of';

	/**
	 * How many earlier orders to compare at most.
	 */
	const MAX_CANDIDATES = 20;

	/**
	 * Connect flag mode to WooCommerce.
	 *
	 * @return void
	 */
	public static function register() {
		// Priority 20: after WooCommerce has sent its own emails for this status change.
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( self::RECHECK_HOOK, array( __CLASS__, 'recheck' ), 10, 1 );
	}

	/**
	 * Check an order the first time it becomes paid.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Old status, without "wc-".
	 * @param string    $to       New status, without "wc-".
	 * @param \WC_Order $order    The order object that is being saved.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! Settings::is_enabled() || ! Settings::is_flag_enabled() ) {
			return;
		}

		$paid = Settings::paid_statuses();

		// Only the step from "not paid" to "paid". Moves between paid statuses
		// (including our own move to On hold) are ignored.
		if ( ! in_array( $to, $paid, true ) || in_array( $from, $paid, true ) ) {
			return;
		}

		/*
		 * Use the same object WooCommerce is working with. If we loaded a fresh
		 * copy and changed its status, the caller could save its older copy
		 * afterwards and undo our change.
		 */
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order instanceof \WC_Order || ! self::should_check( $order ) ) {
			return;
		}

		try {
			$original = self::find_original( $order );

			if ( $original ) {
				self::flag( $order, $original );
				return;
			}

			self::schedule_recheck( $order->get_id() );
		} catch ( \Throwable $e ) {
			// Fail open: a broken check must never break the order.
			Logger::error( 'Flag check skipped for order ' . absint( $order_id ) . '. ' . $e->getMessage() );
		}
	}

	/**
	 * Second check, run by Action Scheduler a minute after the order was paid.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function recheck( $order_id ) {
		if ( ! Settings::is_enabled() || ! Settings::is_flag_enabled() ) {
			return;
		}

		$order = wc_get_order( absint( $order_id ) );

		if ( ! $order instanceof \WC_Order || ! self::should_check( $order ) ) {
			return;
		}

		if ( ! in_array( $order->get_status(), Settings::paid_statuses(), true ) ) {
			return;
		}

		try {
			$original = self::find_original( $order );

			if ( $original ) {
				self::flag( $order, $original );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Second flag check skipped for order ' . absint( $order_id ) . '. ' . $e->getMessage() );
		}
	}

	/**
	 * Is this an order a shopper placed, and not flagged yet?
	 *
	 * Orders made by staff in the admin or through the REST API are left
	 * alone: a store owner may create the same order twice on purpose.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function should_check( $order ) {
		if ( 'shop_order' !== $order->get_type() ) {
			return false;
		}

		if ( '' !== (string) $order->get_meta( self::META_DUPLICATE_OF ) ) {
			return false;
		}

		/**
		 * Filters which order sources flag mode checks.
		 *
		 * WooCommerce sets "checkout" for the classic checkout and "store-api"
		 * for the Checkout block.
		 *
		 * @param string[]  $sources Values of WC_Order::get_created_via().
		 * @param \WC_Order $order   Order being checked.
		 */
		$sources = (array) apply_filters( 'duplicate_order_guard_flag_sources', array( 'checkout', 'store-api' ), $order );

		return in_array( $order->get_created_via(), $sources, true );
	}

	/**
	 * Find the earliest paid order that this order repeats.
	 *
	 * Only orders with a lower ID count. When three copies exist, the first
	 * one stays as it is and the other two point at it.
	 *
	 * @param \WC_Order $order Order to check.
	 * @return \WC_Order|null The earlier order, or null.
	 */
	public static function find_original( $order ) {
		$fingerprint = Fingerprint::from_order( $order, Settings::include_shipping() );

		if ( '' === $fingerprint ) {
			return null;
		}

		$created = $order->get_date_created();
		$created = $created ? $created->getTimestamp() : time();

		$args = array(
			'type'         => 'shop_order',
			'status'       => Settings::paid_statuses(),
			'date_created' => '>=' . ( $created - Settings::window_seconds() ),
			'exclude'      => array( $order->get_id() ),
			'orderby'      => 'ID',
			'order'        => 'ASC',
			'limit'        => self::MAX_CANDIDATES,
		);

		if ( $order->get_customer_id() > 0 ) {
			$args['customer_id'] = $order->get_customer_id();
		} elseif ( '' !== $order->get_billing_email() ) {
			$args['billing_email'] = $order->get_billing_email();
		} else {
			return null;
		}

		foreach ( wc_get_orders( $args ) as $candidate ) {
			if ( ! $candidate instanceof \WC_Order || $candidate->get_id() >= $order->get_id() ) {
				continue;
			}

			if ( Fingerprint::from_order( $candidate, Settings::include_shipping() ) === $fingerprint ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Put the order on hold and tell the store owner, or only log in Monitor mode.
	 *
	 * @param \WC_Order $order    The repeat.
	 * @param \WC_Order $original The earlier order.
	 * @return void
	 */
	public static function flag( $order, $original ) {
		$summary = sprintf( 'order %d as a possible duplicate of order %d.', $order->get_id(), $original->get_id() );

		if ( Settings::is_monitor_mode() ) {
			Logger::info( 'Monitor mode, order left as it is. Would have flagged ' . $summary );
			return;
		}

		$note = self::note( $order, $original );

		$order->update_meta_data( self::META_DUPLICATE_OF, $original->get_id() );

		if ( 'on-hold' === $order->get_status() ) {
			$order->add_order_note( $note );
			$order->save();
		} else {
			// update_status() saves the order and adds the note.
			$order->update_status( 'on-hold', $note );
		}

		Logger::info( 'Flagged ' . $summary );

		self::email_store_owner( $order, $original );

		/**
		 * Fires after an order was put on hold as a possible duplicate.
		 *
		 * @param \WC_Order $order    The repeat.
		 * @param \WC_Order $original The earlier order.
		 */
		do_action( 'duplicate_order_guard_flagged', $order, $original );
	}

	/**
	 * Private order note for the store owner.
	 *
	 * @param \WC_Order $order    The repeat.
	 * @param \WC_Order $original The earlier order.
	 * @return string
	 */
	public static function note( $order, $original ) {
		return sprintf(
			/* translators: 1: earlier order number, 2: time between the two orders, for example "30 secs". */
			__( 'Duplicate Order Guard: this looks like a repeat of order #%1$s (same customer and items, placed %2$s apart), so it was put on hold to stop it being shipped by mistake. Compare both orders. If it is a duplicate, cancel it and refund any payment. If not, change the status back.', 'duplicate-order-guard' ),
			$original->get_order_number(),
			self::time_between( $original, $order )
		);
	}

	/**
	 * Email the store owner about a flagged order.
	 *
	 * @param \WC_Order $order    The repeat.
	 * @param \WC_Order $original The earlier order.
	 * @return void
	 */
	private static function email_store_owner( $order, $original ) {
		/**
		 * Filters who gets the "possible duplicate" email. Return an empty
		 * string to send no email.
		 *
		 * @param string    $recipient Email address. Default: the site admin email.
		 * @param \WC_Order $order     The repeat.
		 * @param \WC_Order $original  The earlier order.
		 */
		$recipient = (string) apply_filters( 'duplicate_order_guard_flag_email_recipient', get_option( 'admin_email' ), $order, $original );

		if ( '' === $recipient ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: order number. */
			__( '[%1$s] Order #%2$s is on hold as a possible duplicate', 'duplicate-order-guard' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$order->get_order_number()
		);

		$body = self::note( $order, $original ) . "\n\n"
			. sprintf(
				/* translators: %s: order number. */
				__( 'Earlier order #%s:', 'duplicate-order-guard' ),
				$original->get_order_number()
			) . ' ' . $original->get_edit_order_url() . "\n"
			. sprintf(
				/* translators: %s: order number. */
				__( 'Order on hold #%s:', 'duplicate-order-guard' ),
				$order->get_order_number()
			) . ' ' . $order->get_edit_order_url() . "\n";

		if ( ! wp_mail( $recipient, $subject, $body ) ) {
			Logger::error( 'Could not send the email for flagged order ' . $order->get_id() . '.' );
		}
	}

	/**
	 * Schedule the second check, once per order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function schedule_recheck( $order_id ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$args = array( 'order_id' => (int) $order_id );

		if ( as_has_scheduled_action( self::RECHECK_HOOK, $args, self::GROUP ) ) {
			return;
		}

		as_schedule_single_action( time() + self::RECHECK_DELAY, self::RECHECK_HOOK, $args, self::GROUP );
	}

	/**
	 * Time between the two orders, for example "30 secs".
	 *
	 * @param \WC_Order $earlier Earlier order.
	 * @param \WC_Order $later   Later order.
	 * @return string
	 */
	private static function time_between( $earlier, $later ) {
		$from = $earlier->get_date_created();
		$to   = $later->get_date_created();

		if ( ! $from || ! $to ) {
			return __( 'a short time', 'duplicate-order-guard' );
		}

		$seconds = max( 0, $to->getTimestamp() - $from->getTimestamp() );

		return 0 === $seconds ? __( 'less than a second', 'duplicate-order-guard' ) : human_time_diff( 0, $seconds );
	}
}
