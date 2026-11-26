<?php
/**
 * Database layer.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the plugin lives here, and every query uses $wpdb->prepare().
 *
 * Methods throw a RuntimeException when the database reports an error,
 * so the guard can catch it and "fail open" (let the checkout through).
 *
 * All dates are stored in UTC.
 */
final class Store {

	/**
	 * Version of our table structure. Bump it when the tables change,
	 * and maybe_upgrade() will run dbDelta() again.
	 */
	const DB_VERSION = '1';

	/**
	 * Option that remembers which table version is installed.
	 */
	const DB_VERSION_OPTION = 'duplicate_order_guard_db_version';

	/**
	 * Row state: a checkout with this fingerprint is still running.
	 */
	const STATE_LOCKED = 'locked';

	/**
	 * Row state: an order was created for this fingerprint.
	 */
	const STATE_ORDERED = 'ordered';

	/**
	 * Full name of the fingerprints table, with the site's table prefix.
	 *
	 * On multisite every site has its own prefix, so every site gets its own table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'duplicate_order_guard_fingerprints';
	}

	/**
	 * Create or update the table.
	 *
	 * WordPress's dbDelta() compares this SQL with the existing table and
	 * only changes what is different. It is picky about format: one column
	 * per line and two spaces after PRIMARY KEY.
	 *
	 * The UNIQUE KEY on fingerprint is what makes the claim atomic.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
fingerprint char(64) NOT NULL,
order_id bigint(20) unsigned DEFAULT NULL,
state varchar(20) NOT NULL,
created_at datetime NOT NULL,
expires_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY fingerprint (fingerprint),
KEY expires_at (expires_at)
) {$charset_collate};";

		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Create or update the table if the stored version is old or missing.
	 *
	 * Runs on admin_init, so a plugin update (without re-activation)
	 * still gets the newest table structure.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::create_tables();
		}
	}

	/**
	 * Try to claim a fingerprint for this checkout attempt.
	 *
	 * INSERT IGNORE together with the UNIQUE index makes this atomic:
	 * if two requests arrive at the same moment, the database lets only
	 * one of them insert the row. The other one gets "0 rows affected".
	 *
	 * @param string $fingerprint  64 character hash.
	 * @param int    $lock_seconds How long the lock lasts.
	 * @param int    $now          Current Unix time.
	 * @return bool True if we claimed it, false if a row already exists.
	 * @throws \RuntimeException On a database error.
	 */
	public static function claim( $fingerprint, $lock_seconds, $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no WordPress API for it.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (fingerprint, order_id, state, created_at, expires_at) VALUES (%s, NULL, %s, %s, %s)',
				self::table(),
				$fingerprint,
				self::STATE_LOCKED,
				self::to_mysql_date( $now ),
				self::to_mysql_date( $now + $lock_seconds )
			)
		);

		self::throw_on_error( $result );

		return 1 === (int) $result;
	}

	/**
	 * Read the row for a fingerprint.
	 *
	 * @param string $fingerprint 64 character hash.
	 * @return object|null Row with id, fingerprint, order_id, state, created_at, expires_at.
	 * @throws \RuntimeException On a database error.
	 */
	public static function find( $fingerprint ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, and the value must always be fresh.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, fingerprint, order_id, state, created_at, expires_at FROM %i WHERE fingerprint = %s',
				self::table(),
				$fingerprint
			)
		);

		self::throw_on_error();

		return $row ? $row : null;
	}

	/**
	 * Take over an existing row for a new attempt.
	 *
	 * Used when the old row has expired, or its order failed or was cancelled.
	 *
	 * The WHERE checks the state and expiry we read earlier. If two requests
	 * try at the same moment, the first UPDATE changes both values, so the
	 * second UPDATE matches 0 rows and that request loses. No race.
	 *
	 * @param object $row          Row from find().
	 * @param int    $lock_seconds How long the new lock lasts.
	 * @param int    $now          Current Unix time.
	 * @return bool True if we re-claimed it.
	 * @throws \RuntimeException On a database error.
	 */
	public static function reclaim( $row, $lock_seconds, $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no WordPress API for it.
		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET order_id = NULL, state = %s, created_at = %s, expires_at = %s WHERE id = %d AND state = %s AND expires_at = %s',
				self::table(),
				self::STATE_LOCKED,
				self::to_mysql_date( $now ),
				self::to_mysql_date( $now + $lock_seconds ),
				(int) $row->id,
				$row->state,
				$row->expires_at
			)
		);

		self::throw_on_error( $result );

		return 1 === (int) $result;
	}

	/**
	 * Remember the order that was created for a fingerprint.
	 *
	 * The row moves from "locked" to "ordered", and its expiry moves to the
	 * end of the time window (for example 10 minutes from now).
	 *
	 * @param string $fingerprint    64 character hash.
	 * @param int    $order_id       New order ID.
	 * @param int    $window_seconds How long repeat orders are blocked.
	 * @param int    $now            Current Unix time.
	 * @return bool True if the row was updated.
	 * @throws \RuntimeException On a database error.
	 */
	public static function mark_ordered( $fingerprint, $order_id, $window_seconds, $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no WordPress API for it.
		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET order_id = %d, state = %s, expires_at = %s WHERE fingerprint = %s',
				self::table(),
				absint( $order_id ),
				self::STATE_ORDERED,
				self::to_mysql_date( $now + $window_seconds ),
				$fingerprint
			)
		);

		self::throw_on_error( $result );

		return 1 === (int) $result;
	}

	/**
	 * Delete rows whose expiry time has passed. Keeps the table small.
	 *
	 * @param int $now Current Unix time.
	 * @return int Number of deleted rows.
	 * @throws \RuntimeException On a database error.
	 */
	public static function delete_expired( $now ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no WordPress API for it.
		$result = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at <= %s',
				self::table(),
				self::to_mysql_date( $now )
			)
		);

		self::throw_on_error( $result );

		return (int) $result;
	}

	/**
	 * Has this row's expiry time passed?
	 *
	 * @param object $row Row from find().
	 * @param int    $now Current Unix time.
	 * @return bool
	 */
	public static function is_expired( $row, $now ) {
		return self::from_mysql_date( $row->expires_at ) <= $now;
	}

	/**
	 * Unix time to a MySQL DATETIME string in UTC.
	 *
	 * @param int $timestamp Unix time.
	 * @return string For example "2026-11-26 09:30:00".
	 */
	public static function to_mysql_date( $timestamp ) {
		return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
	}

	/**
	 * MySQL DATETIME string in UTC to Unix time.
	 *
	 * @param string $date For example "2026-11-26 09:30:00".
	 * @return int
	 */
	public static function from_mysql_date( $date ) {
		return (int) strtotime( $date . ' UTC' );
	}

	/**
	 * Throw if the last query failed.
	 *
	 * @param int|bool|null $result Return value of $wpdb->query(), or null to only check last_error.
	 * @return void
	 * @throws \RuntimeException On a database error.
	 */
	private static function throw_on_error( $result = null ) {
		global $wpdb;

		if ( false === $result || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Duplicate Order Guard database error: ' . esc_html( $wpdb->last_error ) );
		}
	}
}
