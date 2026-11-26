<?php
/**
 * Database layer.
 *
 * @package DuplicateOrderGuard
 */

namespace DuplicateOrderGuard;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the plugin lives here.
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
}
