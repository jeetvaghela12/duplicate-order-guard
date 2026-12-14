<?php
/**
 * Tests for flag mode: a paid repeat order is put on hold.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Flagger;
use DuplicateOrderGuard\Settings;

/**
 * Flagger tests.
 */
class Test_Flagger extends Test_Case {

	/**
	 * Empty the fake mailbox before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
	}

	/**
	 * Was the order put on hold by flag mode?
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function is_flagged( $order ) {
		$order = $this->fresh( $order );

		return 'on-hold' === $order->get_status() && '' !== (string) $order->get_meta( Flagger::META_DUPLICATE_OF );
	}

	/**
	 * Emails about possible duplicates that were sent in this test.
	 *
	 * @return array
	 */
	private function flag_emails() {
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;

		return array_values(
			array_filter(
				$sent,
				static function ( $mail ) {
					return false !== strpos( $mail['subject'], 'possible duplicate' );
				}
			)
		);
	}

	/**
	 * The first paid order is never touched.
	 */
	public function test_first_paid_order_stays_processing() {
		$order = $this->make_order( $this->make_product() );
		$order->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		$this->assertCount( 0, $this->flag_emails() );
	}

	/**
	 * The same order paid again is put on hold, with a note and an email, and points at the first order.
	 */
	public function test_repeat_is_put_on_hold_with_note_and_email() {
		$product = $this->make_product();

		$first = $this->make_order( $product, 2, 'shopper@example.com' );
		$first->update_status( 'processing' );

		$repeat = $this->make_order( $product, 2, 'SHOPPER@example.com' );
		$repeat->update_status( 'processing' );

		$this->assertTrue( $this->is_flagged( $repeat ) );
		$this->assertSame( $first->get_id(), (int) $this->fresh( $repeat )->get_meta( Flagger::META_DUPLICATE_OF ) );
		$this->assertSame( 'processing', $this->fresh( $first )->get_status(), 'The first order must not change.' );

		$notes = wc_get_order_notes( array( 'order_id' => $repeat->get_id() ) );
		$texts = implode( ' ', wp_list_pluck( $notes, 'content' ) );
		$this->assertStringContainsString( 'repeat of order #' . $first->get_order_number(), $texts );

		$emails = $this->flag_emails();
		$this->assertCount( 1, $emails );
		$this->assertSame( get_option( 'admin_email' ), $emails[0]['to'][0][0] );
	}

	/**
	 * A different quantity is a different order.
	 */
	public function test_different_quantity_is_not_flagged() {
		$product = $this->make_product();
		$this->make_order( $product, 2 )->update_status( 'processing' );

		$other = $this->make_order( $product, 3 );
		$other->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $other )->get_status() );
	}

	/**
	 * Another customer buying the same thing is not a duplicate.
	 */
	public function test_different_customer_is_not_flagged() {
		$product = $this->make_product();
		$this->make_order( $product, 1, 'one@example.com' )->update_status( 'processing' );

		$other = $this->make_order( $product, 1, 'two@example.com' );
		$other->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $other )->get_status() );
	}

	/**
	 * Staff may create the same order on purpose in the admin.
	 */
	public function test_admin_order_is_not_flagged() {
		$product = $this->make_product();
		$this->make_order( $product )->update_status( 'processing' );

		$admin_order = $this->make_order( $product, 1, 'shopper@example.com', 'admin' );
		$admin_order->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $admin_order )->get_status() );
	}

	/**
	 * Orders from the Checkout block (Store API) are checked too.
	 */
	public function test_checkout_block_repeat_is_flagged() {
		$product = $this->make_product();
		$first   = $this->make_order( $product );
		$first->update_status( 'processing' );

		$repeat = $this->make_order( $product, 1, 'shopper@example.com', 'store-api' );
		$repeat->update_status( 'processing' );

		$this->assertTrue( $this->is_flagged( $repeat ) );
	}

	/**
	 * If the later order is paid first, the second check one minute later finds it.
	 */
	public function test_second_check_flags_the_later_order() {
		$product = $this->make_product();
		$earlier = $this->make_order( $product );
		$later   = $this->make_order( $product );

		$later->update_status( 'processing' );
		$this->assertSame( 'processing', $this->fresh( $later )->get_status(), 'Nothing to compare with yet.' );
		$this->assertTrue( as_has_scheduled_action( Flagger::RECHECK_HOOK, array( 'order_id' => $later->get_id() ), Flagger::GROUP ) );

		$earlier->update_status( 'processing' );
		$this->assertSame( 'processing', $this->fresh( $earlier )->get_status(), 'The earlier order is never flagged.' );

		Flagger::recheck( $later->get_id() );
		Flagger::recheck( $earlier->get_id() );

		$this->assertTrue( $this->is_flagged( $later ) );
		$this->assertSame( 'processing', $this->fresh( $earlier )->get_status() );
	}

	/**
	 * If the store owner cancels the later order before the second check, it is left alone.
	 */
	public function test_second_check_skips_an_order_that_is_no_longer_paid() {
		$product = $this->make_product();
		$earlier = $this->make_order( $product );
		$later   = $this->make_order( $product );

		$later->update_status( 'processing' );
		$earlier->update_status( 'processing' );
		$this->fresh( $later )->update_status( 'cancelled' );

		Flagger::recheck( $later->get_id() );

		$this->assertSame( 'cancelled', $this->fresh( $later )->get_status() );
	}

	/**
	 * Logged-in customers are matched by account, even with a different billing email.
	 */
	public function test_logged_in_customer_is_matched_by_account() {
		$product     = $this->make_product();
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );

		$this->make_order( $product, 1, 'home@example.com', 'checkout', $customer_id )->update_status( 'processing' );

		$repeat = $this->make_order( $product, 1, 'work@example.com', 'checkout', $customer_id );
		$repeat->update_status( 'processing' );

		$this->assertTrue( $this->is_flagged( $repeat ) );
	}

	/**
	 * Monitor mode only writes to the log.
	 */
	public function test_monitor_mode_changes_nothing() {
		update_option( Settings::PREFIX . 'mode', Settings::MODE_MONITOR );
		$product = $this->make_product();
		$this->make_order( $product )->update_status( 'processing' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $repeat )->get_status() );
		$this->assertCount( 0, $this->flag_emails() );
	}

	/**
	 * The "Flag duplicates" setting turns flag mode off.
	 */
	public function test_flag_setting_off_changes_nothing() {
		update_option( Settings::PREFIX . 'flag_enabled', 'no' );
		$product = $this->make_product();
		$this->make_order( $product )->update_status( 'processing' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $repeat )->get_status() );
	}

	/**
	 * An order from before the time window is not compared.
	 */
	public function test_repeat_outside_the_window_is_not_flagged() {
		update_option( Settings::PREFIX . 'window_minutes', 1 );
		$product = $this->make_product();

		$old = $this->make_order( $product );
		$old->set_date_created( time() - 10 * MINUTE_IN_SECONDS );
		$old->save();
		$old->update_status( 'processing' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'processing' );

		$this->assertSame( 'processing', $this->fresh( $repeat )->get_status() );
	}

	/**
	 * Card payments go through payment_complete(). The paid date must stay on the flagged order.
	 */
	public function test_payment_complete_repeat_is_flagged_and_keeps_paid_date() {
		$product = $this->make_product();
		$this->make_order( $product )->payment_complete();

		$repeat = $this->make_order( $product );
		$repeat->payment_complete();

		$this->assertTrue( $this->is_flagged( $repeat ) );
		$this->assertNotNull( $this->fresh( $repeat )->get_date_paid() );
	}

	/**
	 * When both orders are on hold (for example bank transfer), the repeat still gets the note and meta.
	 */
	public function test_on_hold_repeat_gets_meta() {
		$product = $this->make_product();
		$this->make_order( $product )->update_status( 'on-hold' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'on-hold' );

		$this->assertTrue( $this->is_flagged( $repeat ) );
	}
}
