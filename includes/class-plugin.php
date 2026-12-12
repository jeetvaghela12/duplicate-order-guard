<?php
/**
 * Main plugin class.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point: checks requirements and wires all hooks together.
 */
final class Plugin {

	/**
	 * Start the plugin. Runs on plugins_loaded, after WooCommerce has loaded.
	 *
	 * If WooCommerce is not active, we only show an admin notice and stop,
	 * so the site never breaks because of this plugin.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_woocommerce_missing' ) );
			return;
		}

		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'admin_init', array( Store::class, 'maybe_upgrade' ) );

		Guard::register();
		Flagger::register();
		Abilities::register();

		if ( is_admin() ) {
			Settings_Page::register();
		}
	}

	/**
	 * Runs once when the plugin is activated: create our table.
	 *
	 * Connected with register_activation_hook() in the main plugin file.
	 *
	 * @return void
	 */
	public static function activate() {
		Store::create_tables();
	}

	/**
	 * Tell WooCommerce which of its features we support.
	 *
	 * HPOS (custom order tables): yes, because we only use WooCommerce CRUD functions.
	 * Block checkout: not yet. It is planned for v0.3, so we declare it as
	 * not compatible and WooCommerce shows a warning to the store owner.
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DUPLICATE_ORDER_GUARD_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DUPLICATE_ORDER_GUARD_FILE, false );
	}

	/**
	 * Load translations from the languages folder.
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'duplicate-order-guard', false, dirname( plugin_basename( DUPLICATE_ORDER_GUARD_FILE ) ) . '/languages' );
	}

	/**
	 * Admin notice shown when WooCommerce is missing.
	 *
	 * @return void
	 */
	public static function notice_woocommerce_missing() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Duplicate Order Guard needs WooCommerce. Please install and activate WooCommerce to use it.', 'duplicate-order-guard' )
		);
	}
}
