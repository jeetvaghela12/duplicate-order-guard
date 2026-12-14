<?php
/**
 * Base class for the plugin's tests.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Settings;

/**
 * Small helpers to make products and orders.
 *
 * WP_UnitTestCase runs every test inside a database transaction and rolls
 * it back afterwards, so tests do not see each other's orders.
 */
abstract class Test_Case extends \WP_UnitTestCase {

	/**
	 * Start every test with the default settings.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'enabled', 'mode', 'flag_enabled', 'window_minutes', 'lock_seconds', 'paid_statuses', 'include_shipping' ) as $name ) {
			delete_option( Settings::PREFIX . $name );
		}

		// The wp-env tests site runs on localhost:8889, so WordPress would send
		// email from wordpress@localhost. That is not a valid address, and
		// wp_mail() refuses to send. Use a valid sender so emails can be checked.
		add_filter(
			'wp_mail_from',
			static function () {
				return 'wordpress@example.org';
			}
		);
	}

	/**
	 * Make a simple virtual product.
	 *
	 * @param string $price Regular price.
	 * @return \WC_Product_Simple
	 */
	protected function make_product( $price = '25' ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test product' );
		$product->set_regular_price( $price );
		$product->set_virtual( true );
		$product->save();

		return $product;
	}

	/**
	 * Make a pending order, like a checkout does before payment.
	 *
	 * @param \WC_Product $product     Product to add.
	 * @param int         $quantity    Quantity.
	 * @param string      $email       Billing email.
	 * @param string      $created_via "checkout", "store-api", "admin" and so on.
	 * @param int         $customer_id Customer user ID, 0 for a guest.
	 * @return \WC_Order
	 */
	protected function make_order( $product, $quantity = 1, $email = 'shopper@example.com', $created_via = 'checkout', $customer_id = 0 ) {
		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'created_via' => $created_via,
				'customer_id' => $customer_id,
			)
		);

		$order->add_product( $product, $quantity );
		$order->set_billing_email( $email );
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Read the order again from the database.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Order
	 */
	protected function fresh( $order ) {
		return wc_get_order( $order->get_id() );
	}
}
