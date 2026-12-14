<?php
/**
 * Tests for the settings getters.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Settings;

/**
 * Settings tests.
 */
class Test_Settings extends Test_Case {

	/**
	 * A new store gets safe defaults.
	 */
	public function test_defaults() {
		$this->assertTrue( Settings::is_enabled() );
		$this->assertFalse( Settings::is_monitor_mode() );
		$this->assertTrue( Settings::is_flag_enabled() );
		$this->assertSame( 10 * MINUTE_IN_SECONDS, Settings::window_seconds() );
		$this->assertSame( 15, Settings::lock_seconds() );
		$this->assertSame( array( 'processing', 'on-hold', 'completed' ), Settings::paid_statuses() );
		$this->assertFalse( Settings::include_shipping() );
	}

	/**
	 * Numbers outside the allowed range are moved to the nearest limit.
	 */
	public function test_numbers_are_kept_in_range() {
		$this->assertSame( 1, Settings::clean_window_minutes( 0 ) );
		$this->assertSame( 120, Settings::clean_window_minutes( 500 ) );
		$this->assertSame( 10, Settings::clean_window_minutes( 'ten' ), 'Not a number: use the default.' );

		$this->assertSame( 5, Settings::clean_lock_seconds( 1 ) );
		$this->assertSame( 120, Settings::clean_lock_seconds( 999 ) );
	}

	/**
	 * Statuses saved with the "wc-" prefix still match order statuses.
	 */
	public function test_paid_statuses_drop_the_wc_prefix() {
		update_option( Settings::PREFIX . 'paid_statuses', array( 'wc-processing', 'wc-completed' ) );
		$this->assertSame( array( 'processing', 'completed' ), Settings::paid_statuses() );

		update_option( Settings::PREFIX . 'paid_statuses', array() );
		$this->assertSame( array( 'processing', 'on-hold', 'completed' ), Settings::paid_statuses(), 'Nothing selected: use the defaults.' );
	}
}
