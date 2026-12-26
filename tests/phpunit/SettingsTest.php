<?php
/**
 * Settings: typed getters, sanitisers and setters (SPEC §8 intro, §9, F5, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the autoload test reads our own options.

/**
 * Covers Settings. The trade role used here is created by the test and removed again in tear_down().
 */
class SettingsTest extends WP_UnitTestCase {

	private const TRADE = 'perfda_test_trade';

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with an empty error list, as the settings screen does per request.
		if ( null === get_role( self::TRADE ) ) {
			add_role( self::TRADE, 'Trade test', array( 'read' => true ) );
		}
		foreach ( Lifecycle::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	public function tear_down(): void {
		$role = get_role( self::TRADE );
		if ( $role ) {
			$role->remove_cap( 'edit_users' );
		}
		remove_role( self::TRADE );
		remove_all_filters( 'perfda_capability' );
		parent::tear_down();
	}

	public function test_option_names_come_from_the_lifecycle_registry() {
		foreach ( array( Settings::OWNER_EMAIL, Settings::TRADE_ROLES, Settings::RETENTION_DAYS, Settings::KEEP_DATA, Settings::FORM_KEY ) as $option ) {
			$this->assertContains( $option, Lifecycle::OPTIONS );
		}
	}

	public function test_defaults_when_nothing_is_stored() {
		$this->assertSame( get_option( 'admin_email' ), Settings::owner_email() );
		$this->assertSame( array(), Settings::trade_roles() );
		$this->assertSame( 90, Settings::retention_days() );
		$this->assertFalse( Settings::keep_data() );
		$this->assertSame( 'manage_woocommerce', Settings::capability() );
	}

	public function test_capability_filter_changes_it() {
		add_filter(
			'perfda_capability',
			static function () {
				return 'manage_options';
			}
		);
		$this->assertSame( 'manage_options', Settings::capability() );
	}

	public function test_an_invalid_stored_owner_email_falls_back_to_the_admin_email() {
		update_option( Settings::OWNER_EMAIL, 'not-an-email' );
		$this->assertSame( get_option( 'admin_email' ), Settings::owner_email() );
	}

	public function test_sanitize_trade_roles_keeps_grantable_roles_and_records_refusals() {
		$clean = Settings::sanitize_trade_roles( array( self::TRADE, 'administrator', 'nope', self::TRADE ) );

		$this->assertSame( array( self::TRADE ), $clean );
		$messages = wp_list_pluck( get_settings_errors( Settings::TRADE_ROLES ), 'message' );
		$this->assertContains( "This role can't be given to a dealer: it can manage the site.", $messages );
		$this->assertContains( 'This role does not exist on this site.', $messages );
	}

	public function test_a_stored_role_that_later_gains_edit_users_is_dropped() {
		update_option( Settings::TRADE_ROLES, array( self::TRADE ) );
		$this->assertSame( array( self::TRADE ), Settings::trade_roles() );

		get_role( self::TRADE )->add_cap( 'edit_users' );

		$this->assertSame( array(), Settings::trade_roles() );
	}

	public function test_retention_zero_seven_and_3650_are_kept() {
		$this->assertSame( 0, Settings::sanitize_retention_days( 0 ) );
		$this->assertSame( 7, Settings::sanitize_retention_days( '7' ) );
		$this->assertSame( 3650, Settings::sanitize_retention_days( 3650 ) );
		$this->assertSame( array(), get_settings_errors( Settings::RETENTION_DAYS ) );
	}

	public function test_retention_three_and_4000_keep_the_previous_value_with_an_error() {
		update_option( Settings::RETENTION_DAYS, 30 );

		$this->assertSame( 30, Settings::sanitize_retention_days( 3 ) );
		$this->assertSame( 30, Settings::sanitize_retention_days( 4000 ) );
		$this->assertSame( 30, Settings::sanitize_retention_days( 'abc' ) );
		$this->assertNotEmpty( get_settings_errors( Settings::RETENTION_DAYS ) );
	}

	public function test_retention_getter_clamps_a_bad_stored_value() {
		update_option( Settings::RETENTION_DAYS, 4000 );
		$this->assertSame( 3650, Settings::retention_days() );
		update_option( Settings::RETENTION_DAYS, 0 );
		$this->assertSame( 0, Settings::retention_days() );
	}

	public function test_a_valid_owner_email_is_kept_and_an_invalid_one_keeps_the_previous() {
		update_option( Settings::OWNER_EMAIL, 'owner@example.com' );

		$this->assertSame( 'new@example.com', Settings::sanitize_owner_email( 'new@example.com' ) );
		$this->assertSame( 'owner@example.com', Settings::sanitize_owner_email( 'not-an-email' ) );
		$this->assertNotEmpty( get_settings_errors( Settings::OWNER_EMAIL ) );
	}

	public function test_keep_data_sanitises_to_zero_or_one() {
		$this->assertSame( 1, Settings::sanitize_keep_data( '1' ) );
		$this->assertSame( 0, Settings::sanitize_keep_data( '0' ) );
		$this->assertSame( 0, Settings::sanitize_keep_data( '' ) );
	}

	public function test_form_key_is_created_once_and_is_64_characters() {
		$first = Settings::form_key();

		$this->assertSame( 64, strlen( $first ) );
		$this->assertSame( $first, Settings::form_key() );
	}

	public function test_every_option_written_by_a_setter_has_autoload_off() {
		global $wpdb;
		Settings::set_owner_email( 'owner@example.com' );
		Settings::set_trade_roles( array( self::TRADE ) );
		Settings::set_retention_days( 30 );
		Settings::set_keep_data( true );
		Settings::form_key();

		foreach ( array( Settings::OWNER_EMAIL, Settings::TRADE_ROLES, Settings::RETENTION_DAYS, Settings::KEEP_DATA, Settings::FORM_KEY ) as $option ) {
			$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
			// WordPress 6.6+ writes 'auto-off' (and 'off' from some paths); older cores write 'no'.
			$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ), $option );
		}
	}
}
