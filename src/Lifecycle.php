<?php
/**
 * Activation, schema version and migrations, deactivation and uninstall (CORE C12, SPEC §9, §14).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Owns the applications table and the registry of everything the plugin stores. Later components
 * add their names to the constants here, so uninstall has one list to clean up.
 */
final class Lifecycle {

	/**
	 * Schema version this code expects; each step up to it is a migrate_<n>() method.
	 */
	public const DB_VERSION = 2;

	/**
	 * Option holding the schema version. Autoloaded: one small integer, so admin_init costs no query.
	 */
	public const VERSION_OPTION = 'perfda_db_version';

	/**
	 * Option that keeps the table and the options on uninstall when truthy.
	 */
	public const KEEP_DATA_OPTION = 'perfda_keep_data';

	/**
	 * The applications table, without the site's prefix.
	 */
	public const TABLE = 'perfda_applications';

	/**
	 * Every option the plugin stores, removed on uninstall unless data is kept.
	 */
	public const OPTIONS = array(
		'perfda_db_version',
		'perfda_form_key',
		'perfda_owner_email',
		'perfda_retention_days',
		'perfda_trade_roles',
		'perfda_keep_data',
		'perfda_log',
		'perfda_email_templates',
		'perfda_custom_fields',
	);

	/**
	 * Transient name prefixes: rate limits and form results. Always removed on uninstall.
	 */
	public const TRANSIENT_PREFIXES = array( 'perfda_rl_', 'perfda_r_', 'perfda_retention_lock' );

	/**
	 * Cron hooks: unscheduled on deactivation and uninstall.
	 */
	public const CRON_HOOKS = array( 'perfda_retention' );

	/**
	 * Sites per page when looping a network.
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Hook the version check and new network sites.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		// After core has made the new site's tables (it does so at priority 10).
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 100 );
	}

	/**
	 * Activation: the table, the defaults and the schema version, on every site when network-wide.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		self::on_sites( (bool) $network_wide, array( self::class, 'install' ) );
	}

	/**
	 * Deactivation: unschedules our events only; no data is touched (SPEC §14).
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::on_sites( (bool) $network_wide, array( self::class, 'unschedule' ) );
	}

	/**
	 * Run the migration steps above the stored version, on admin_init. Repairs a site that missed
	 * activation, and recreates the table when the version option is gone. Puts back a missing
	 * retention event.
	 */
	public static function maybe_upgrade(): void {
		self::schedule();
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $stored >= self::DB_VERSION ) {
			return;
		}
		self::migrate_from( $stored );
	}

	/**
	 * Set up a site created while the plugin is network-active.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( \WP_Site $site ): void {
		$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( ! isset( $network_plugins[ plugin_basename( PERFDA_FILE ) ] ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Uninstall, on every site of a network. Users and roles made by approval are never removed.
	 */
	public static function uninstall(): void {
		self::on_sites( is_multisite(), array( self::class, 'uninstall_site' ) );
	}

	/**
	 * The applications table's full name on the current site.
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the applications table exists on the current site. One query: not for page loads.
	 * DESCRIBE rather than SHOW TABLES, which doesn't list temporary tables (the test suite's).
	 */
	public static function table_exists(): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema check; nothing to cache.
		$columns = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', self::table_name() ) );
		$wpdb->suppress_errors( $suppress );
		return ! empty( $columns );
	}

	/**
	 * Every step from scratch. Each is idempotent, so a second activation changes nothing.
	 */
	private static function install(): void {
		self::migrate_from( 0 );
		self::schedule();
	}

	/**
	 * Schedule the daily retention run, first an hour from now, unless one is already scheduled.
	 */
	private static function schedule(): void {
		if ( ! wp_next_scheduled( Retention::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Retention::HOOK );
		}
	}

	/**
	 * Run each step above $from in order, storing the version after each. A failed step leaves the
	 * version where it was, so the next admin_init retries.
	 *
	 * @param int $from The version to start above.
	 */
	private static function migrate_from( int $from ): void {
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		for ( $version = $from + 1; $version <= self::DB_VERSION; $version++ ) {
			if ( ! self::run_step( $version ) ) {
				return;
			}
			if ( $version > $stored ) {
				update_option( self::VERSION_OPTION, $version, true );
				$stored = $version;
			}
		}
	}

	/**
	 * Run one migration step; a new schema version adds its line here and its migrate_<n>().
	 *
	 * @param int $version The version the step brings the site to.
	 * @return bool Whether the step succeeded.
	 */
	private static function run_step( int $version ): bool {
		return match ( $version ) {
			1       => self::migrate_1(),
			2       => self::migrate_2(),
			default => false,
		};
	}

	/**
	 * Version 1 (0.1): the applications table and the defaults.
	 *
	 * @return bool Whether the table exists afterwards.
	 */
	private static function migrate_1(): bool {
		self::create_table();
		if ( ! self::table_exists() ) {
			return false;
		}
		// add_option() never overwrites, so an edited setting survives.
		add_option( 'perfda_form_key', wp_generate_password( 64, true, true ), '', false );
		add_option( 'perfda_owner_email', get_option( 'admin_email' ), '', false );
		add_option( 'perfda_retention_days', 90, '', false );
		add_option( 'perfda_trade_roles', array(), '', false );
		add_option( self::KEEP_DATA_OPTION, 0, '', false );
		return true;
	}

	/**
	 * Version 2 (0.3): the nullable extra column for owner-defined answers (F9). dbDelta adds it to
	 * an existing table; no row changes.
	 *
	 * @return bool Whether the column exists afterwards.
	 */
	private static function migrate_2(): bool {
		self::create_table();
		return self::extra_column_exists();
	}

	/**
	 * Whether the extra column exists on the current site's table. One query, run once per upgrade.
	 */
	private static function extra_column_exists(): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema check; nothing to cache.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::table_name(), 'extra' ) );
		$wpdb->suppress_errors( $suppress );
		return null !== $found;
	}

	/**
	 * Create or update the applications table (SPEC §9). Times are UTC.
	 */
	private static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		// dbDelta's format: two spaces before PRIMARY KEY, one key per line.
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				status varchar(20) NOT NULL DEFAULT 'pending',
				name varchar(200),
				company varchar(200),
				email varchar(100),
				phone varchar(50),
				message text,
				created_at datetime,
				decided_at datetime NULL DEFAULT NULL,
				user_id bigint(20) unsigned NULL DEFAULT NULL,
				mail_status varchar(20) NOT NULL DEFAULT '',
				extra longtext NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY email (email),
				KEY decided_at (decided_at)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Clear our scheduled events on the current site.
	 */
	private static function unschedule(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Uninstall the current site: events and transients always; the table and options unless kept.
	 */
	private static function uninstall_site(): void {
		global $wpdb;
		self::unschedule();
		self::delete_transients();
		if ( get_option( self::KEEP_DATA_OPTION ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall drops our own table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table_name() ) );
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Delete our transients and their timeouts on the current site.
	 */
	private static function delete_transients(): void {
		global $wpdb;
		foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
			foreach ( array( '_transient_', '_transient_timeout_' ) as $kind ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-time cleanup by name pattern.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $kind . $prefix ) . '%' ) );
			}
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Run $callback on the current site, or on every site of the network, paged.
	 *
	 * @param bool     $all_sites Whether to loop every site.
	 * @param callable $callback  Runs with the site switched in.
	 */
	private static function on_sites( bool $all_sites, callable $callback ): void {
		if ( ! $all_sites || ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$callback();
				restore_current_blog();
			}
			$offset   += self::SITES_PER_PAGE;
			$full_page = count( $site_ids ) === self::SITES_PER_PAGE;
		} while ( $full_page );
	}
}
