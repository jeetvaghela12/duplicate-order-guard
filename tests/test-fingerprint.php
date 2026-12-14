<?php
/**
 * Tests for the fingerprint: what makes two orders "the same order".
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Fingerprint;

/**
 * Fingerprint tests.
 */
class Test_Fingerprint extends Test_Case {

	/**
	 * A logged-in shopper is known by user ID, a guest by email.
	 */
	public function test_customer_key_uses_user_id_or_clean_email() {
		$this->assertSame( 'user:5', Fingerprint::customer_key( 5, 'someone@example.com' ) );
		$this->assertSame( 'email:jeet@example.com', Fingerprint::customer_key( 0, '  Jeet@Example.COM ' ) );
	}

	/**
	 * The order in which items were added to the cart does not matter.
	 */
	public function test_items_are_sorted() {
		$first = Fingerprint::normalize_items(
			array(
				array(
					'product_id'   => 15,
					'variation_id' => 16,
					'quantity'     => 1,
				),
				array(
					'product_id'   => 12,
					'variation_id' => 0,
					'quantity'     => 2,
				),
			)
		);

		$second = Fingerprint::normalize_items(
			array(
				array(
					'product_id'   => 12,
					'variation_id' => 0,
					'quantity'     => 2,
				),
				array(
					'product_id'   => 15,
					'variation_id' => 16,
					'quantity'     => 1,
				),
			)
		);

		$this->assertSame( array( '12:0:2', '15:16:1' ), $first );
		$this->assertSame( $first, $second );
	}

	/**
	 * Quantities, totals and currencies are cleaned up the same way every time.
	 */
	public function test_numbers_and_currency_are_normalized() {
		$this->assertSame( '2', Fingerprint::normalize_quantity( 2 ) );
		$this->assertSame( '2.5', Fingerprint::normalize_quantity( '2.50' ) );
		$this->assertSame( '499.00', Fingerprint::normalize_total( 499 ) );
		$this->assertSame( '0.10', Fingerprint::normalize_total( '0.1' ) );
		$this->assertSame( 'INR', Fingerprint::normalize_currency( ' inr ' ) );
	}

	/**
	 * Extra spaces and capital letters in an address do not change its hash.
	 */
	public function test_address_hash_ignores_case_and_spaces() {
		$typed_once = array(
			'address_1' => '12  MG Road',
			'city'      => 'Junagadh',
			'postcode'  => '362001',
		);

		$typed_again = array(
			'postcode'  => ' 362001',
			'address_1' => '12 mg road ',
			'city'      => 'JUNAGADH',
		);

		$this->assertSame( Fingerprint::address_hash( $typed_once ), Fingerprint::address_hash( $typed_again ) );
	}

	/**
	 * Two orders with the same customer, items and total get the same fingerprint.
	 */
	public function test_same_order_twice_gives_same_fingerprint() {
		$product = $this->make_product();
		$first   = $this->make_order( $product, 2, 'shopper@example.com' );
		$second  = $this->make_order( $product, 2, 'SHOPPER@example.com' );

		$this->assertSame( 64, strlen( Fingerprint::from_order( $first, false ) ) );
		$this->assertSame( Fingerprint::from_order( $first, false ), Fingerprint::from_order( $second, false ) );
	}

	/**
	 * A different quantity or a different customer is a different order.
	 */
	public function test_different_quantity_or_customer_gives_different_fingerprint() {
		$product  = $this->make_product();
		$original = Fingerprint::from_order( $this->make_order( $product, 2, 'shopper@example.com' ), false );

		$this->assertNotSame( $original, Fingerprint::from_order( $this->make_order( $product, 3, 'shopper@example.com' ), false ) );
		$this->assertNotSame( $original, Fingerprint::from_order( $this->make_order( $product, 2, 'someone.else@example.com' ), false ) );
	}

	/**
	 * With "Also compare the shipping address" on, a different address is a different order.
	 */
	public function test_shipping_address_counts_only_when_turned_on() {
		$product = $this->make_product();

		$home = $this->make_order( $product );
		$home->set_billing_address_1( '12 MG Road' );
		$home->save();

		$office = $this->make_order( $product );
		$office->set_billing_address_1( '7 Station Road' );
		$office->save();

		$this->assertSame( Fingerprint::from_order( $home, false ), Fingerprint::from_order( $office, false ) );
		$this->assertNotSame( Fingerprint::from_order( $home, true ), Fingerprint::from_order( $office, true ) );
	}

	/**
	 * An order without products has no fingerprint.
	 */
	public function test_order_without_items_has_no_fingerprint() {
		$order = wc_create_order();

		$this->assertSame( '', Fingerprint::from_order( $order, false ) );
	}
}
