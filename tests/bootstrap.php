<?php
/**
 * PHPUnit bootstrap: loads WordPress, WooCommerce and this plugin.
 *
 * Uses the WordPress test library. With wp-env it is already set up in the
 * tests-cli container (WP_TESTS_DIR=/wordpress-phpunit). In CI it comes from
 * tests/bin/install-wp-tests.sh.
 *
 * @package DuplicateOrderGuard
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Test bootstrap, not loaded by WordPress. The constant name comes from the WordPress test library.

$duplicate_order_guard_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $duplicate_order_guard_tests_dir ) {
	$duplicate_order_guard_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $duplicate_order_guard_tests_dir . '/includes/functions.php' ) ) {
	echo 'Could not find the WordPress test library in ' . $duplicate_order_guard_tests_dir . '. See the Testing section of README.md.' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test library needs the PHPUnit Polyfills (composer install).
if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
}

require_once $duplicate_order_guard_tests_dir . '/includes/functions.php';

/**
 * Load WooCommerce, then this plugin, before other plugins load.
 *
 * WooCommerce is found in the plugins folder of the test site, or in the
 * folder given by the WOOCOMMERCE_DIR environment variable.
 */
tests_add_filter(
	'muplugins_loaded',
	static function () {
		$woocommerce_dir = getenv( 'WOOCOMMERCE_DIR' );

		if ( ! $woocommerce_dir ) {
			$woocommerce_dir = WP_PLUGIN_DIR . '/woocommerce';
		}

		require_once $woocommerce_dir . '/woocommerce.php';
		require_once dirname( __DIR__ ) . '/duplicate-order-guard.php';
	}
);

/**
 * Create the WooCommerce tables and roles, and this plugin's table.
 */
tests_add_filter(
	'init',
	static function () {
		WC_Install::install();

		// Load the roles again, so the new WooCommerce capabilities are known.
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();

		DuplicateOrderGuard\Plugin::activate();

		// Run the tests with HPOS order tables when WC_HPOS=1, otherwise with posts.
		$use_hpos = '1' === getenv( 'WC_HPOS' );

		if ( $use_hpos ) {
			wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		}

		update_option( 'woocommerce_custom_orders_table_enabled', $use_hpos ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	},
	20
);

require $duplicate_order_guard_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/class-test-case.php';
