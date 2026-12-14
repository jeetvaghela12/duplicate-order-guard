<?php
/**
 * Tests for the checkout guard's decision rules.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Guard;

/**
 * Guard tests. They call Guard::decide() directly with a fixed fingerprint,
 * the same way the checkout hook does.
 */
class Test_Guard extends Test_Case {

	/**
	 * Fingerprint used in every test.
	 *
	 * @var string
	 */
	private $fingerprint;

	/**
	 * New fingerprint for every test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->fingerprint = hash( 'sha256', 'guard-test' );
	}

	/**
	 * Pretend the first checkout created this order.
	 *
	 * @param string $status Order status.
	 * @param int    $now    Current Unix time.
	 * @param int    $age    How many seconds ago the order was created.
	 * @return \WC_Order
	 */
	private function first_checkout_made_order( $status, $now, $age = 0 ) {
		$this->assertFalse( Guard::decide( $this->fingerprint, $now )['block'] );

		$order = $this->make_order( $this->make_product() );
		$order->set_date_created( $now - $age );
		$order->set_status( $status );
		$order->save();

		Guard::remember_order( $order->get_id() );

		return $order;
	}

	/**
	 * The first checkout is allowed.
	 */
	public function test_first_checkout_is_allowed() {
		$decision = Guard::decide( $this->fingerprint, time() );

		$this->assertFalse( $decision['block'] );
	}

	/**
	 * A second submit while the first one is still running is blocked.
	 */
	public function test_double_click_is_blocked_as_in_progress() {
		$now = time();
		Guard::decide( $this->fingerprint, $now );

		$decision = Guard::decide( $this->fingerprint, $now + 1 );

		$this->assertTrue( $decision['block'] );
		$this->assertSame( Guard::REASON_IN_PROGRESS, $decision['reason'] );
	}

	/**
	 * The same order again after it was paid is blocked, and the message can name the order.
	 */
	public function test_repeat_of_a_paid_order_is_blocked_as_already_placed() {
		$now   = time();
		$order = $this->first_checkout_made_order( 'processing', $now );

		$decision = Guard::decide( $this->fingerprint, $now + 30 );

		$this->assertTrue( $decision['block'] );
		$this->assertSame( Guard::REASON_ALREADY_PLACED, $decision['reason'] );
		$this->assertSame( $order->get_id(), $decision['order_id'] );
	}

	/**
	 * After a failed payment the shopper can try again.
	 */
	public function test_retry_after_a_failed_order_is_allowed() {
		$now = time();
		$this->first_checkout_made_order( 'failed', $now );

		$this->assertFalse( Guard::decide( $this->fingerprint, $now + 30 )['block'] );
	}

	/**
	 * A pending order created a moment ago means the payment is still running.
	 */
	public function test_recent_pending_order_is_still_in_progress() {
		$now = time();
		$this->first_checkout_made_order( 'pending', $now, 2 );

		$decision = Guard::decide( $this->fingerprint, $now );

		$this->assertTrue( $decision['block'] );
		$this->assertSame( Guard::REASON_IN_PROGRESS, $decision['reason'] );
	}

	/**
	 * An old pending order (payment page closed) does not block a new try.
	 */
	public function test_old_pending_order_allows_a_new_try() {
		$now = time();
		$this->first_checkout_made_order( 'pending', $now, 120 );

		$this->assertFalse( Guard::decide( $this->fingerprint, $now )['block'] );
	}

	/**
	 * If the first order was deleted, there is nothing left to protect.
	 */
	public function test_deleted_order_allows_a_new_try() {
		$now   = time();
		$order = $this->first_checkout_made_order( 'processing', $now );
		$order->delete( true );

		$this->assertFalse( Guard::decide( $this->fingerprint, $now + 30 )['block'] );
	}

	/**
	 * After the time window ends, the same order can be placed again.
	 */
	public function test_same_order_is_allowed_after_the_window() {
		$now = time();
		$this->first_checkout_made_order( 'processing', $now );

		$after_window = $now + 10 * MINUTE_IN_SECONDS + 1;

		$this->assertFalse( Guard::decide( $this->fingerprint, $after_window )['block'] );
	}

	/**
	 * The order number is filled in, or the placeholder is removed cleanly.
	 */
	public function test_fill_order_number() {
		$message = 'It looks like you already placed this order ({order_number}). Check your email.';

		$this->assertSame( 'It looks like you already placed this order (#123). Check your email.', Guard::fill_order_number( $message, '#123' ) );
		$this->assertSame( 'It looks like you already placed this order. Check your email.', Guard::fill_order_number( $message, '' ) );
	}

	/**
	 * Forget the fingerprint the guard remembers between hooks, so one test
	 * cannot affect the next. The database is rolled back by WP_UnitTestCase.
	 *
	 * @return void
	 */
	public function tear_down() {
		$claimed = new \ReflectionProperty( Guard::class, 'claimed_fingerprint' );
		if ( PHP_VERSION_ID < 80100 ) {
			$claimed->setAccessible( true ); // Needed only before PHP 8.1.
		}
		$claimed->setValue( null, null );

		parent::tear_down();
	}
}
