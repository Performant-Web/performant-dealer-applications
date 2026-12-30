<?php
/**
 * Lifecycle: the table, defaults, schema version, deactivation and uninstall (SPEC §9, §14).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read and seed our own table.

/**
 * Covers Lifecycle. The test suite turns CREATE and DROP TABLE into temporary tables, so each test
 * starts by removing what an earlier one made.
 */
class LifecycleTest extends WP_UnitTestCase {

	private const DEFAULTS = array( 'perfda_form_key', 'perfda_owner_email', 'perfda_retention_days', 'perfda_trade_roles', 'perfda_keep_data' );

	public function set_up(): void {
		parent::set_up();
		$this->reset_site();
	}

	public function test_activation_creates_the_table_with_the_spec_columns_and_indexes() {
		global $wpdb;
		Lifecycle::activate();

		$this->assertTrue( Lifecycle::table_exists() );
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', Lifecycle::table_name() ) );
		$this->assertSame(
			array( 'id', 'status', 'name', 'company', 'email', 'phone', 'message', 'created_at', 'decided_at', 'user_id', 'mail_status', 'extra' ),
			$columns
		);
		$indexes = array_unique( $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', Lifecycle::table_name() ), 2 ) );
		sort( $indexes );
		$this->assertSame( array( 'PRIMARY', 'decided_at', 'email', 'status' ), $indexes );
	}

	public function test_version_2_upgrade_adds_extra_keeps_rows_and_options_and_is_repeatable() {
		global $wpdb;
		Lifecycle::maybe_upgrade();
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN extra', Lifecycle::table_name() ) );
		update_option( 'perfda_db_version', 1 );
		$this->seed_row();
		$before = $this->option_values();
		$this->assertFalse( $this->extra_column_exists() );

		Lifecycle::maybe_upgrade();

		$this->assertTrue( $this->extra_column_exists() );
		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( 2, (int) get_option( 'perfda_db_version' ) );
		$after = $this->option_values();
		unset( $before['perfda_db_version'] ); // The version is the one thing the upgrade changes.
		unset( $after['perfda_db_version'] );
		$this->assertSame( $before, $after );

		Lifecycle::maybe_upgrade();

		$this->assertTrue( $this->extra_column_exists() );
		$this->assertSame( 2, (int) get_option( 'perfda_db_version' ) );
		$this->assertSame( 1, $this->row_count() );
	}

	public function test_activation_adds_the_defaults_with_autoload_off_and_stores_the_version() {
		Lifecycle::activate();

		foreach ( self::DEFAULTS as $option ) {
			$this->assertContains( $this->autoload_of( $option ), array( 'off', 'no' ), $option );
		}
		$this->assertSame( 64, strlen( (string) get_option( 'perfda_form_key' ) ) );
		$this->assertSame( get_option( 'admin_email' ), get_option( 'perfda_owner_email' ) );
		$this->assertSame( 90, (int) get_option( 'perfda_retention_days' ) );
		$this->assertSame( array(), get_option( 'perfda_trade_roles' ) );
		$this->assertSame( 0, (int) get_option( 'perfda_keep_data' ) );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( 'perfda_db_version' ) );
	}

	public function test_a_second_activation_changes_no_option() {
		Lifecycle::activate();
		update_option( 'perfda_owner_email', 'owner@example.org' );
		$before = $this->option_values();

		Lifecycle::activate();

		$this->assertSame( 'owner@example.org', get_option( 'perfda_owner_email' ) );
		$this->assertSame( $before, $this->option_values() );
	}

	public function test_maybe_upgrade_without_a_version_creates_the_table_and_stores_it() {
		Lifecycle::maybe_upgrade();

		$this->assertTrue( Lifecycle::table_exists() );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( 'perfda_db_version' ) );
	}

	public function test_maybe_upgrade_twice_changes_nothing() {
		Lifecycle::maybe_upgrade();
		$before = $this->option_values();

		Lifecycle::maybe_upgrade();

		$this->assertSame( $before, $this->option_values() );
		$this->assertTrue( Lifecycle::table_exists() );
	}

	public function test_maybe_upgrade_recreates_a_dropped_table_when_the_version_is_gone() {
		global $wpdb;
		Lifecycle::maybe_upgrade();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', Lifecycle::table_name() ) );
		delete_option( 'perfda_db_version' );
		$this->assertFalse( Lifecycle::table_exists() );

		Lifecycle::maybe_upgrade();

		$this->assertTrue( Lifecycle::table_exists() );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( 'perfda_db_version' ) );
	}

	public function test_deactivation_unschedules_retention_and_keeps_the_data() {
		Lifecycle::activate();
		$this->seed_row();
		wp_schedule_event( time() + 3600, 'daily', 'perfda_retention' );
		$before = $this->option_values();

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( 'perfda_retention' ) );
		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( $before, $this->option_values() );
	}

	public function test_activation_schedules_retention_daily_an_hour_ahead_and_deactivation_removes_it() {
		wp_unschedule_hook( 'perfda_retention' );

		Lifecycle::activate();

		$event = wp_get_scheduled_event( 'perfda_retention' );
		$this->assertNotFalse( $event );
		$this->assertSame( 'daily', $event->schedule );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $event->timestamp, 5 );

		Lifecycle::activate();
		$this->assertCount( 1, $this->retention_events() );

		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perfda_retention' ) );
	}

	public function test_maybe_upgrade_puts_back_a_missing_retention_event() {
		Lifecycle::activate();
		wp_unschedule_hook( 'perfda_retention' );

		Lifecycle::maybe_upgrade();

		$event = wp_get_scheduled_event( 'perfda_retention' );
		$this->assertNotFalse( $event );
		$this->assertSame( 'daily', $event->schedule );
		Lifecycle::maybe_upgrade();
		$this->assertCount( 1, $this->retention_events() );
	}

	public function test_uninstall_without_keep_data_removes_everything_of_ours_only() {
		Lifecycle::activate();
		$this->seed_stored_data();
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		Lifecycle::uninstall();

		$this->assertFalse( Lifecycle::table_exists() );
		foreach ( Lifecycle::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertTransientsGone();
		$this->assertFalse( wp_next_scheduled( 'perfda_retention' ) );
		$this->assertSame( 'kept', get_option( 'perfda_rlx_other_plugin' ) );
		$this->assertSame( array( 'editor' ), get_userdata( $user_id )->roles );
	}

	public function test_uninstall_with_keep_data_keeps_the_table_and_options() {
		Lifecycle::activate();
		$this->seed_stored_data();
		update_option( 'perfda_keep_data', 1 );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$before  = $this->option_values();

		Lifecycle::uninstall();

		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( $before, $this->option_values() );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( 'perfda_db_version' ) );
		$this->assertTransientsGone();
		$this->assertFalse( wp_next_scheduled( 'perfda_retention' ) );
		$this->assertSame( array( 'editor' ), get_userdata( $user_id )->roles );
	}

	public function test_network_activation_new_sites_and_uninstall_cover_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: bin/check runs PHPUnit multisite too.' );
		}
		$second = self::factory()->blog->create();
		$this->on_site( $second, array( $this, 'reset_site' ) );

		Lifecycle::activate( true );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFDA_FILE ) => time() ) );
		$third = self::factory()->blog->create();

		$sites = array( get_current_blog_id(), $second, $third );
		foreach ( $sites as $site ) {
			$this->assertTrue( $this->on_site( $site, array( Lifecycle::class, 'table_exists' ) ), "site {$site}" );
			$this->assertTrue( $this->on_site( $site, array( $this, 'extra_column_exists' ) ), "site {$site}" );
		}

		Lifecycle::uninstall();

		foreach ( $sites as $site ) {
			$this->assertFalse( $this->on_site( $site, array( Lifecycle::class, 'table_exists' ) ), "site {$site}" );
			$this->assertFalse( $this->on_site( $site, static fn() => get_option( 'perfda_form_key' ) ), "site {$site}" );
		}
	}

	/**
	 * Remove the table and our options from the current site.
	 */
	public function reset_site(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table_name() ) );
		foreach ( Lifecycle::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	private function retention_events(): array {
		$found = array();
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks['perfda_retention'] ?? array() as $event ) {
				$found[] = array( $timestamp, $event );
			}
		}
		return $found;
	}

	private function on_site( int $site_id, callable $callback ) {
		switch_to_blog( $site_id );
		$result = $callback();
		restore_current_blog();
		return $result;
	}

	private function seed_stored_data(): void {
		$this->seed_row();
		set_transient( 'perfda_rl_x', 3, HOUR_IN_SECONDS );
		set_transient( 'perfda_r_x', 'ok', HOUR_IN_SECONDS );
		add_option( 'perfda_rlx_other_plugin', 'kept' );
		$template = array(
			'subject' => 'Hi',
			'body'    => '',
		);
		add_option( 'perfda_email_templates', array( 'owner' => $template ), '', false );
		add_option(
			'perfda_custom_fields',
			array(
				'f_abcd1234' => array(
					'label'     => 'Pets',
					'required'  => false,
					'multiline' => false,
				),
			),
			'',
			false
		);
		wp_schedule_event( time() + 3600, 'daily', 'perfda_retention' );
	}

	private function assertTransientsGone(): void {
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%transient%perfda%'" );
		$this->assertSame( array(), $left );
	}

	private function seed_row(): void {
		global $wpdb;
		$wpdb->insert(
			Lifecycle::table_name(),
			array(
				'name'       => 'Ada',
				'email'      => 'ada@example.org',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	public function extra_column_exists(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', Lifecycle::table_name(), 'extra' ) );
	}

	private function row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Lifecycle::table_name() ) );
	}

	private function option_values(): array {
		// Read from the database, not the cache, so ints and their stored strings compare alike.
		wp_cache_flush();
		$values = array();
		foreach ( Lifecycle::OPTIONS as $option ) {
			$values[ $option ] = get_option( $option );
		}
		return $values;
	}

	private function autoload_of( string $option ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}
}
