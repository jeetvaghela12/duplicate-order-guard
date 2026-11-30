<?php
/**
 * Plugin Name:          Duplicate Order Guard
 * Plugin URI:           https://github.com/jeetvaghela12/duplicate-order-guard
 * Description:          Stops the same WooCommerce order from being placed twice by mistake (double-clicks, page refreshes, resent requests).
 * Version:              0.1.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Jeet Vaghela
 * Author URI:           https://github.com/jeetvaghela12
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          duplicate-order-guard
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:     11.3
 *
 * @package DuplicateOrderGuard
 */

defined( 'ABSPATH' ) || exit;

define( 'DUPLICATE_ORDER_GUARD_VERSION', '0.1.0' );
define( 'DUPLICATE_ORDER_GUARD_FILE', __FILE__ );
define( 'DUPLICATE_ORDER_GUARD_DIR', plugin_dir_path( __FILE__ ) );

/*
 * Small autoloader for our own classes.
 * DuplicateOrderGuard\Admin_Page lives in includes/class-admin-page.php.
 */
spl_autoload_register(
	static function ( $class_name ) {
		$namespace = 'DuplicateOrderGuard\\';

		if ( 0 !== strpos( $class_name, $namespace ) ) {
			return;
		}

		$short_name = substr( $class_name, strlen( $namespace ) );
		$file       = DUPLICATE_ORDER_GUARD_DIR . 'includes/class-' . str_replace( '_', '-', strtolower( $short_name ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'DuplicateOrderGuard\Plugin', 'activate' ) );

add_action( 'before_woocommerce_init', array( 'DuplicateOrderGuard\Plugin', 'declare_compatibility' ) );
add_action( 'plugins_loaded', array( 'DuplicateOrderGuard\Plugin', 'boot' ) );
