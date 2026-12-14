<?php
/**
 * Tests for the fingerprints table.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Store;

/**
 * Store tests.
 */
class Test_Store extends Test_Case {

	/**
	 * A fixed "now", so the tests do not depend on the clock.
	 */
	const NOW = 1797000000;

	/**
	 * A fake fingerprint.
	 *
	 * @param string $seed Any text.
	 * @return string
	 */
	private function fingerprint( $seed = 'a' ) {
		return hash( 'sha256', $seed );
	}

	/**
	 * Only the first claim of a fingerprint wins. This is what stops a double-click.
	 */
	public function test_only_the_first_claim_wins() {
		$fingerprint = $this->fingerprint();

		$this->assertTrue( Store::claim( $fingerprint, 15, self::NOW ) );
		$this->assertFalse( Store::claim( $fingerprint, 15, self::NOW ) );
		$this->assertTrue( Store::claim( $this->fingerprint( 'b' ), 15, self::NOW ), 'A different fingerprint can still be claimed.' );
	}

	/**
	 * A new claim is locked until the lock time ends.
	 */
	public function test_claim_saves_a_locked_row() {
		$fingerprint = $this->fingerprint();
		Store::claim( $fingerprint, 15, self::NOW );

		$row = Store::find( $fingerprint );

		$this->assertSame( Store::STATE_LOCKED, $row->state );
		$this->assertNull( $row->order_id );
		$this->assertSame( self::NOW + 15, Store::from_mysql_date( $row->expires_at ) );
		$this->assertNull( Store::find( $this->fingerprint( 'missing' ) ) );
	}

	/**
	 * After the order is created, the row remembers it until the time window ends.
	 */
	public function test_mark_ordered_saves_the_order_and_new_expiry() {
		$fingerprint = $this->fingerprint();
		Store::claim( $fingerprint, 15, self::NOW );

		$this->assertTrue( Store::mark_ordered( $fingerprint, 123, 600, self::NOW + 5 ) );

		$row = Store::find( $fingerprint );

		$this->assertSame( Store::STATE_ORDERED, $row->state );
		$this->assertSame( 123, (int) $row->order_id );
		$this->assertSame( self::NOW + 605, Store::from_mysql_date( $row->expires_at ) );
	}

	/**
	 * When two requests try to take over the same old row, only one wins.
	 */
	public function test_only_one_reclaim_of_the_same_row_wins() {
		$fingerprint = $this->fingerprint();
		Store::claim( $fingerprint, 15, self::NOW );
		$row = Store::find( $fingerprint );

		$later = self::NOW + 60;

		$this->assertTrue( Store::reclaim( $row, 15, $later ) );
		$this->assertFalse( Store::reclaim( $row, 15, $later ), 'The second request still has the old row, so it must lose.' );
	}

	/**
	 * A row is expired exactly when its expiry time is reached.
	 */
	public function test_is_expired() {
		$fingerprint = $this->fingerprint();
		Store::claim( $fingerprint, 15, self::NOW );
		$row = Store::find( $fingerprint );

		$this->assertFalse( Store::is_expired( $row, self::NOW + 14 ) );
		$this->assertTrue( Store::is_expired( $row, self::NOW + 15 ) );
	}

	/**
	 * Cleanup removes only rows whose time is over.
	 */
	public function test_delete_expired_keeps_rows_that_are_still_active() {
		Store::claim( $this->fingerprint( 'old' ), 15, self::NOW - 100 );
		Store::claim( $this->fingerprint( 'new' ), 15, self::NOW );

		$this->assertSame( 1, Store::delete_expired( self::NOW ) );
		$this->assertNull( Store::find( $this->fingerprint( 'old' ) ) );
		$this->assertNotNull( Store::find( $this->fingerprint( 'new' ) ) );
	}

	/**
	 * Dates are saved in UTC and read back to the same Unix time.
	 */
	public function test_dates_round_trip_in_utc() {
		$this->assertSame( '2026-12-14 00:00:00', Store::to_mysql_date( 1797206400 ) );
		$this->assertSame( 1797206400, Store::from_mysql_date( '2026-12-14 00:00:00' ) );
	}
}
