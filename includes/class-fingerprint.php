<?php
/**
 * Builds the checkout fingerprint.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Turns "who is buying what" into one SHA-256 hash.
 *
 * Same inputs always give the same hash. Raw values (emails, addresses)
 * are only used in memory while building the hash and are never stored.
 *
 * Every method except from_checkout() is pure logic with no WooCommerce
 * calls, so it is easy to test.
 */
final class Fingerprint {

	/**
	 * Format tag. If the fingerprint format ever changes, change this tag,
	 * so old rows in the database can never match new fingerprints.
	 */
	const VERSION_TAG = 'dog-v1';

	/**
	 * Build the fingerprint for the current classic checkout submit.
	 *
	 * @param array    $data             Posted checkout data from WooCommerce.
	 * @param \WC_Cart $cart             The current cart.
	 * @param bool     $include_shipping Whether the shipping address is part of the fingerprint.
	 * @return string 64 character hex hash.
	 */
	public static function from_checkout( array $data, \WC_Cart $cart, $include_shipping ) {
		$email = isset( $data['billing_email'] ) ? $data['billing_email'] : '';

		$parts = array(
			'version'  => self::VERSION_TAG,
			'site'     => get_current_blog_id(),
			'customer' => self::customer_key( get_current_user_id(), $email ),
			'items'    => self::normalize_items( $cart->get_cart() ),
			'total'    => self::normalize_total( $cart->get_total( 'edit' ) ),
			'currency' => self::normalize_currency( get_woocommerce_currency() ),
		);

		if ( $include_shipping ) {
			$parts['shipping'] = self::address_hash( self::shipping_address_from_data( $data ) );
		}

		/**
		 * Filters the parts used to build the fingerprint.
		 *
		 * Other developers can add a part (for example a custom field)
		 * or remove one. Values should be plain strings, numbers or arrays.
		 *
		 * @param array $parts Normalized fingerprint parts.
		 * @param array $data  Posted checkout data.
		 */
		$parts = apply_filters( 'duplicate_order_guard_fingerprint_parts', $parts, $data );

		return self::hash_parts( $parts );
	}

	/**
	 * Build the fingerprint of an order that already exists.
	 *
	 * Uses the same parts as from_checkout(), taken from the saved order, so
	 * two orders for the same customer, items, total and currency get the
	 * same hash. Used by flag mode.
	 *
	 * @param \WC_Order $order            Order.
	 * @param bool      $include_shipping Whether the shipping address is part of the fingerprint.
	 * @return string 64 character hex hash, or "" when the order has no products.
	 */
	public static function from_order( \WC_Order $order, $include_shipping ) {
		$items = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$items[] = array(
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'quantity'     => $item->get_quantity(),
			);
		}

		if ( empty( $items ) ) {
			return '';
		}

		$parts = array(
			'version'  => self::VERSION_TAG,
			'site'     => get_current_blog_id(),
			'customer' => self::customer_key( $order->get_customer_id(), $order->get_billing_email() ),
			'items'    => self::normalize_items( $items ),
			'total'    => self::normalize_total( $order->get_total( 'edit' ) ),
			'currency' => self::normalize_currency( $order->get_currency() ),
		);

		if ( $include_shipping ) {
			$parts['shipping'] = self::address_hash( self::shipping_address_from_order( $order ) );
		}

		/**
		 * Filters the parts used to build the fingerprint of a saved order.
		 *
		 * @param array     $parts Normalized fingerprint parts.
		 * @param \WC_Order $order The order.
		 */
		$parts = apply_filters( 'duplicate_order_guard_order_fingerprint_parts', $parts, $order );

		return self::hash_parts( $parts );
	}

	/**
	 * The address a saved order ships to: the shipping address if it has
	 * one, otherwise the billing address. Same fields as from_checkout().
	 *
	 * @param \WC_Order $order Order.
	 * @return array Address fields.
	 */
	public static function shipping_address_from_order( \WC_Order $order ) {
		$type    = $order->has_shipping_address() ? 'shipping' : 'billing';
		$fields  = array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );
		$address = array();

		foreach ( $fields as $field ) {
			$getter            = 'get_' . $type . '_' . $field;
			$address[ $field ] = (string) $order->$getter();
		}

		return $address;
	}

	/**
	 * Hash the final list of parts.
	 *
	 * @param array $parts Normalized parts.
	 * @return string 64 character hex hash.
	 */
	public static function hash_parts( array $parts ) {
		return hash( 'sha256', (string) wp_json_encode( $parts ) );
	}

	/**
	 * Who is buying.
	 *
	 * Logged-in shoppers are identified by user ID. Guests by billing email,
	 * trimmed and lowercased, so "Jeet@Example.com " and "jeet@example.com"
	 * count as the same customer.
	 *
	 * @param int    $user_id Current user ID, 0 for guests.
	 * @param string $email   Billing email.
	 * @return string For example "user:5" or "email:jeet@example.com".
	 */
	public static function customer_key( $user_id, $email ) {
		$user_id = absint( $user_id );

		if ( $user_id > 0 ) {
			return 'user:' . $user_id;
		}

		return 'email:' . strtolower( trim( (string) $email ) );
	}

	/**
	 * What is being bought.
	 *
	 * Each cart item becomes "product_id:variation_id:quantity". The list is
	 * sorted, so the order in which items were added does not matter.
	 *
	 * @param array $items Cart items. Each needs product_id, variation_id and quantity.
	 * @return string[] Sorted list, for example array( '12:0:2', '15:16:1' ).
	 */
	public static function normalize_items( array $items ) {
		$normalized = array();

		foreach ( $items as $item ) {
			$normalized[] = sprintf(
				'%d:%d:%s',
				isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0,
				isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0,
				self::normalize_quantity( isset( $item['quantity'] ) ? $item['quantity'] : 0 )
			);
		}

		sort( $normalized, SORT_STRING );

		return $normalized;
	}

	/**
	 * Quantity as a clean string: 2 becomes "2", 2.50 becomes "2.5".
	 *
	 * Some stores sell by weight, so quantities can have decimals.
	 * number_format() is used because it never depends on the server locale.
	 *
	 * @param int|float|string $quantity Quantity.
	 * @return string
	 */
	public static function normalize_quantity( $quantity ) {
		$formatted = number_format( (float) $quantity, 4, '.', '' );

		return rtrim( rtrim( $formatted, '0' ), '.' );
	}

	/**
	 * Cart total as a string with 2 decimals, for example "499.00".
	 *
	 * The total already includes coupons, tax and shipping, so a coupon
	 * that changes the total also changes the fingerprint.
	 *
	 * @param int|float|string $total Cart total.
	 * @return string
	 */
	public static function normalize_total( $total ) {
		return number_format( (float) $total, 2, '.', '' );
	}

	/**
	 * Currency code in upper case, for example "INR".
	 *
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function normalize_currency( $currency ) {
		return strtoupper( trim( (string) $currency ) );
	}

	/**
	 * Pick the address the order will be shipped to from the posted data.
	 *
	 * If the shopper did not tick "Ship to a different address", WooCommerce
	 * ships to the billing address, so we use that.
	 *
	 * @param array $data Posted checkout data.
	 * @return array Address fields.
	 */
	public static function shipping_address_from_data( array $data ) {
		$prefix  = empty( $data['ship_to_different_address'] ) ? 'billing_' : 'shipping_';
		$fields  = array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );
		$address = array();

		foreach ( $fields as $field ) {
			$address[ $field ] = isset( $data[ $prefix . $field ] ) ? (string) $data[ $prefix . $field ] : '';
		}

		return $address;
	}

	/**
	 * Hash of an address after cleaning it up.
	 *
	 * Each field is trimmed, lowercased and has repeated spaces collapsed,
	 * so small typing differences do not create a new fingerprint.
	 *
	 * @param array $address Address fields.
	 * @return string 64 character hex hash.
	 */
	public static function address_hash( array $address ) {
		$clean = array();

		foreach ( $address as $key => $value ) {
			$clean[ $key ] = strtolower( (string) preg_replace( '/\s+/', ' ', trim( (string) $value ) ) );
		}

		ksort( $clean );

		return hash( 'sha256', (string) wp_json_encode( $clean ) );
	}
}
