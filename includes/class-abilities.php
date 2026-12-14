<?php
/**
 * Show flagged orders to AI agents that use WooCommerce abilities.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;

defined( 'ABSPATH' ) || exit;

/**
 * Adds flag mode data to the `woocommerce/orders-query` ability.
 *
 * WooCommerce 11.3 added an experimental API that lets extensions add fields
 * and filters to its abilities, which agents reach through the WooCommerce
 * MCP server. With it, an agent that lists orders sees which ones were put
 * on hold as possible duplicates, and can ask for only those orders.
 *
 * It only works when the store turns on "Extensible abilities" under
 * WooCommerce > Settings > Advanced > Features. Otherwise WooCommerce never
 * fires the hook and this class does nothing.
 */
final class Abilities {

	/**
	 * Namespace of our data inside `extensions` in ability input and output.
	 */
	const NAMESPACE_SLUG = 'duplicate_order_guard';

	/**
	 * Connect to WooCommerce abilities.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_extensible_abilities_init', array( __CLASS__, 'register_order_extensions' ) );
	}

	/**
	 * Add the `duplicate_of` field and the `flagged` filter to orders.
	 *
	 * @return void
	 */
	public static function register_order_extensions() {
		if ( ! class_exists( ExtensibleAbilities::class ) || ! defined( 'WC_VERSION' ) ) {
			return;
		}

		$field_schema = array(
			'type'        => 'integer',
			'title'       => __( 'Possible duplicate of order', 'duplicate-order-guard' ),
			'description' => __( 'ID of the earlier paid order that this order seems to repeat. Duplicate Order Guard put this order on hold so a person can compare the two orders before shipping or refunding. Missing when the order was not flagged.', 'duplicate-order-guard' ),
		);

		/*
		 * WooCommerce 11.3 reads the field schema from "schema". 11.4 renamed it
		 * to "output_schema" (woocommerce/woocommerce#70442), and each version
		 * refuses the other key. The API is experimental, so pick the key for
		 * the running version, as the WooCommerce team suggested in
		 * woocommerce/woocommerce#70044.
		 */
		$schema_key = version_compare( WC_VERSION, '11.4', '>=' ) ? 'output_schema' : 'schema';

		ExtensibleAbilities::register_field(
			array(
				'resource'     => 'order',
				'namespace'    => self::NAMESPACE_SLUG,
				'field'        => 'duplicate_of',
				$schema_key    => $field_schema,
				'get_callback' => array( __CLASS__, 'get_duplicate_of' ),
			)
		);

		ExtensibleAbilities::register_query_filter(
			array(
				'resource'  => 'order',
				'namespace' => self::NAMESPACE_SLUG,
				'filter'    => 'flagged',
				'schema'    => array(
					'type'        => 'boolean',
					'description' => __( 'true returns only orders that Duplicate Order Guard put on hold as possible duplicates. false leaves those orders out.', 'duplicate-order-guard' ),
				),
				'callback'  => array( __CLASS__, 'filter_flagged' ),
			)
		);
	}

	/**
	 * Value of the `duplicate_of` field.
	 *
	 * @param mixed $order Object the ability is formatting.
	 * @return int|null ID of the earlier order, or null to leave the field out.
	 */
	public static function get_duplicate_of( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}

		$original_id = absint( $order->get_meta( Flagger::META_DUPLICATE_OF ) );

		return $original_id > 0 ? $original_id : null;
	}

	/**
	 * Query arguments for the `flagged` filter.
	 *
	 * @param bool $flagged True for flagged orders only, false to leave them out.
	 * @return array
	 */
	public static function filter_flagged( $flagged ) {
		return array(
			// Flagged orders are few, and the query is already limited by WooCommerce.
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => Flagger::META_DUPLICATE_OF,
					'compare' => $flagged ? 'EXISTS' : 'NOT EXISTS',
				),
			),
		);
	}
}
