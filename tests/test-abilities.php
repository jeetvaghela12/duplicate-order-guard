<?php
/**
 * Tests for the data shown to AI agents through WooCommerce abilities.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard\Tests;

use DuplicateOrderGuard\Abilities;
use DuplicateOrderGuard\Flagger;

/**
 * Abilities tests. They test our callbacks directly, because the WooCommerce
 * API that calls them is experimental and off by default.
 */
class Test_Abilities extends Test_Case {

	/**
	 * A flagged order returns the ID of the earlier order. Other orders return nothing.
	 */
	public function test_duplicate_of_field() {
		$product = $this->make_product();

		$first = $this->make_order( $product );
		$first->update_status( 'processing' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'processing' );

		$this->assertSame( $first->get_id(), Abilities::get_duplicate_of( $this->fresh( $repeat ) ) );
		$this->assertNull( Abilities::get_duplicate_of( $this->fresh( $first ) ) );
		$this->assertNull( Abilities::get_duplicate_of( 'not an order' ) );
	}

	/**
	 * The "flagged" filter turns into a meta query on our meta key.
	 */
	public function test_flagged_filter_query() {
		$only_flagged = Abilities::filter_flagged( true );
		$not_flagged  = Abilities::filter_flagged( false );

		$this->assertSame( Flagger::META_DUPLICATE_OF, $only_flagged['meta_query'][0]['key'] );
		$this->assertSame( 'EXISTS', $only_flagged['meta_query'][0]['compare'] );
		$this->assertSame( 'NOT EXISTS', $not_flagged['meta_query'][0]['compare'] );
	}

	/**
	 * The filter's query finds exactly the flagged orders.
	 */
	public function test_flagged_filter_finds_flagged_orders() {
		$product = $this->make_product();

		$first = $this->make_order( $product );
		$first->update_status( 'processing' );

		$repeat = $this->make_order( $product );
		$repeat->update_status( 'processing' );

		$this->assertSame( array( $repeat->get_id() ), $this->find_orders( Abilities::filter_flagged( true ) ) );
		$this->assertSame( array( $first->get_id() ), $this->find_orders( Abilities::filter_flagged( false ) ) );
	}

	/**
	 * Run the filter's query the way the orders-query ability does on this storage.
	 *
	 * With HPOS, wc_get_orders() reads meta_query. With posts storage it does
	 * not, and the ability's query goes through WP_Query, which does.
	 *
	 * @param array $query_args Query arguments from the filter.
	 * @return int[] Order IDs, lowest first.
	 */
	private function find_orders( $query_args ) {
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$ids = wc_get_orders( array_merge( array( 'return' => 'ids' ), $query_args ) );
		} else {
			$query = new \WP_Query(
				array_merge(
					array(
						'post_type'   => 'shop_order',
						'post_status' => 'any',
						'fields'      => 'ids',
					),
					$query_args
				)
			);
			$ids   = $query->posts;
		}

		$ids = array_map( 'intval', $ids );
		sort( $ids );

		return $ids;
	}
}
