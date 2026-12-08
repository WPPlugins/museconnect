<?php
/**
 * Custom tables and schema upgrades.
 *
 * @package MuseConnect
 */

namespace MuseConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Creates/upgrades the plugin's tables.
 */
final class Installer {

	public const DB_VERSION        = '5';
	public const DB_VERSION_OPTION = 'museconnect_db_version';
	public const PURGE_HOOK        = 'museconnect_daily_purge';

	/**
	 * Set for an hour after a failed schema install, so maybe_upgrade() does not re-run
	 * dbDelta() on every request while the database keeps refusing the tables.
	 */
	public const RETRY_TRANSIENT = 'museconnect_schema_retry';

	/**
	 * Max characters for the idempotency key column (and the Idempotency-Key header).
	 *
	 * Together with ROUTE_MAX, two utf8mb4 varchar(95) columns keep UNIQUE (route, idem_key)
	 * under the 767-byte InnoDB index limit (95 * 4 * 2 = 760).
	 */
	public const IDEMPOTENCY_KEY_MAX = 95;

	/**
	 * Max characters for the idempotency route column.
	 *
	 * A typical route is "DELETE /museconnect/ucp/v1/checkout-sessions/chk_<20>/complete#<16 hex>"
	 * (95 chars with a generated 20-char id). Session_Repository::ID_PATTERN still allows up to 32;
	 * Idempotency_Guard hashes any route longer than ROUTE_MAX.
	 */
	public const ROUTE_MAX = 95;

	private const PURGE_BATCH       = 1000;
	private const PURGE_MAX_BATCHES = 100;

	/**
	 * Checkout sessions table name.
	 */
	public static function sessions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'museconnect_checkout_sessions';
	}

	/**
	 * Idempotency keys table name.
	 */
	public static function idempotency_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'museconnect_idempotency_keys';
	}

	/**
	 * Run on activation.
	 *
	 * The schema version option is written only when both tables and the idempotency
	 * UNIQUE index are present, so a failed create can be retried via maybe_upgrade().
	 */
	public static function install(): void {
		self::create_tables();
		/**
		 * Filters whether the schema is ready to record museconnect_db_version.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $ready True when tables and the idempotency UNIQUE index exist.
		 */
		if ( (bool) apply_filters( 'museconnect_schema_ready', self::schema_ready() ) ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
			delete_transient( self::RETRY_TRANSIENT );
		} else {
			set_transient( self::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );
		}
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true );
		}
		self::migrate_handlers();
		Security\Signing_Keys::ensure_generated();
		self::schedule_purge();
	}

	/**
	 * Re-run install when the stored schema version is behind. dbDelta adds missing columns in place.
	 * After a failed attempt it waits an hour before trying again; activation always retries.
	 */
	public static function maybe_upgrade(): void {
		if ( self::is_current() || get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		self::install();
	}

	/**
	 * True when the recorded schema version matches this release (tables were created).
	 */
	public static function is_current(): bool {
		return get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION;
	}

	/**
	 * True when sessions + idempotency tables exist and UNIQUE route_key is present.
	 */
	public static function schema_ready(): bool {
		global $wpdb;

		$sessions = self::sessions_table();
		$idem     = self::idempotency_table();

		if ( $sessions !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $sessions ) ) ) ) {
			return false;
		}
		if ( $idem !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $idem ) ) ) ) {
			return false;
		}

		$index_rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $idem, 'route_key' ), ARRAY_A );
		return is_array( $index_rows ) && array() !== $index_rows;
	}

	/**
	 * Copy the legacy stripe_handler option value into handlers[stripe] once.
	 *
	 * The legacy key is left in place so a downgrade loses nothing.
	 */
	private static function migrate_handlers(): void {
		$stored = get_option( Settings::OPTION );
		if ( ! is_array( $stored ) || is_array( $stored['handlers'] ?? null ) ) {
			return;
		}
		$legacy             = is_array( $stored['stripe_handler'] ?? null ) ? $stored['stripe_handler'] : array();
		$stored['handlers'] = array( Settings::STRIPE_HANDLER_KEY => Settings::sanitize_handler( $legacy ) );
		update_option( Settings::OPTION, $stored, true );
	}

	/**
	 * Create or update tables via dbDelta.
	 *
	 * The UNIQUE (route, idem_key) index is what makes idempotency check-and-store atomic.
	 */
	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset   = $wpdb->get_charset_collate();
		$sessions  = self::sessions_table();
		$idem      = self::idempotency_table();
		$key_max   = (string) self::IDEMPOTENCY_KEY_MAX;
		$route_max = (string) self::ROUTE_MAX;

		dbDelta(
			"CREATE TABLE {$sessions} (
  id varchar(64) NOT NULL,
  status varchar(32) NOT NULL,
  currency char(3) NOT NULL,
  data longtext NOT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  version int(10) unsigned NOT NULL DEFAULT 0,
  agent varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY expires_at (expires_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$idem} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  route varchar({$route_max}) NOT NULL,
  idem_key varchar({$key_max}) NOT NULL,
  request_hash char(64) NOT NULL,
  response_code smallint(5) unsigned DEFAULT NULL,
  response_body longtext,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY route_key (route,idem_key),
  KEY created_at (created_at)
) {$charset};"
		);
	}

	/**
	 * Schedule the daily purge once.
	 */
	public static function schedule_purge(): void {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Remove the daily purge. Does not drop tables.
	 */
	public static function clear_purge(): void {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}

	/**
	 * Delete expired terminal sessions, abandoned orderless sessions, and finished idempotency rows.
	 *
	 * Expired incomplete / ready / escalated rows with no linked order are removed at expires_at
	 * so buyer PII does not linger. complete_in_progress and any row with an order_id stay for reconcile.
	 */
	public static function purge(): void {
		global $wpdb;

		/**
		 * Filters how many days of finished checkout data to keep.
		 *
		 * @since 0.1.0
		 *
		 * @param int $days Retention window. Default 30.
		 */
		$days   = max( 1, (int) apply_filters( 'museconnect_retention_days', 30 ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$now    = gmdate( 'Y-m-d H:i:s' );

		self::delete_in_batches(
			static fn() => $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE status IN ( %s, %s ) AND expires_at < %s LIMIT %d',
					self::sessions_table(),
					'completed',
					'canceled',
					$cutoff,
					self::PURGE_BATCH
				)
			)
		);
		self::delete_in_batches(
			static fn() => $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE expires_at < %s AND order_id IS NULL AND status NOT IN ( %s, %s, %s ) LIMIT %d',
					self::sessions_table(),
					$now,
					'completed',
					'canceled',
					'complete_in_progress',
					self::PURGE_BATCH
				)
			)
		);
		self::delete_in_batches(
			static fn() => $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE response_code IS NOT NULL AND created_at < %s LIMIT %d',
					self::idempotency_table(),
					$cutoff,
					self::PURGE_BATCH
				)
			)
		);
		self::delete_in_batches(
			static fn() => $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE response_code IS NULL AND created_at < %s LIMIT %d',
					self::idempotency_table(),
					$cutoff,
					self::PURGE_BATCH
				)
			)
		);
	}

	/**
	 * Run a LIMITed DELETE until a batch comes back short. Anything past the cap waits for the next daily run.
	 *
	 * @param callable $delete Runs one DELETE with a LIMIT of PURGE_BATCH; returns the affected rows or false.
	 */
	private static function delete_in_batches( callable $delete ): void {
		for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
			$deleted = $delete();
			if ( false === $deleted || $deleted < self::PURGE_BATCH ) {
				return;
			}
		}
	}
}
