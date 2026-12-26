<?php
/**
 * Diagnostics: no personal data, last log lines, Site Health tests, script on the Settings tab only.
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Admin\ApplicationsScreen;
use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Diagnostics;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( EventLog::OPTION );
		delete_option( Settings::TRADE_ROLES );
	}

	public function tear_down(): void {
		delete_option( EventLog::OPTION );
		delete_option( Settings::OWNER_EMAIL );
		delete_option( Settings::TRADE_ROLES );
		parent::tear_down();
	}

	public function test_text_has_counts_and_settings_but_no_personal_data(): void {
		Applications::insert(
			array(
				'name'  => 'Ann Smith',
				'email' => 'ann@example.com',
			)
		);
		Settings::set_owner_email( 'boss@example.org' );
		Settings::set_trade_roles( array( 'customer' ) );
		$text = Diagnostics::text();

		$this->assertStringContainsString( 'pending 1, approved 0, declined 0', $text );
		$this->assertStringContainsString( 'Owner address: set', $text );
		$this->assertStringContainsString( 'Trade roles: customer', $text );
		$this->assertStringNotContainsString( 'ann@example.com', $text );
		$this->assertStringNotContainsString( 'Ann Smith', $text );
		$this->assertStringNotContainsString( 'boss@example.org', $text );
		$this->assertStringNotContainsString( Settings::form_key(), $text );
	}

	public function test_the_last_twenty_log_lines_appear_newest_last(): void {
		$now = time();
		for ( $i = 1; $i <= 25; $i++ ) {
			EventLog::add( 'mail_sent', array( 'application' => $i ), $now - ( 100 - $i ) );
		}
		EventLog::flush();
		$text = Diagnostics::text();

		$this->assertStringNotContainsString( 'application=5' . "\n", $text . "\n" );
		$this->assertStringContainsString( 'application=6', $text );
		$this->assertSame( 20, substr_count( $text, "\nlog: " ) );
		$this->assertGreaterThan( strpos( $text, 'application=24' ), strpos( $text, 'application=25' ) );
	}

	public function test_roles_test_is_recommended_without_a_role_and_good_with_one(): void {
		$this->assertSame( 'recommended', Diagnostics::test_result( 'roles' )['status'] );
		Settings::set_trade_roles( array( 'customer' ) );
		$this->assertSame( 'good', Diagnostics::test_result( 'roles' )['status'] );
	}

	public function test_full_test_is_critical_at_the_cap(): void {
		$this->assertSame( 'good', Diagnostics::test_result( 'full' )['status'] );
		$this->fill_to_cap();
		$this->assertSame( 'critical', Diagnostics::test_result( 'full' )['status'] );
	}

	public function test_site_health_gets_the_section_and_the_tests(): void {
		Diagnostics::register();
		$info  = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$this->assertArrayHasKey( 'performant-dealer-applications', $info );
		$fields = $info['performant-dealer-applications']['fields'];
		$this->assertNotEmpty( $fields );
		foreach ( $fields as $field ) {
			$this->assertFalse( $field['private'], $field['label'] . ' is shown to Site Health readers' );
		}
		$this->assertArrayHasKey( 'perfda_roles', $tests['direct'] );
		$this->assertArrayHasKey( 'perfda_full', $tests['direct'] );
	}

	public function test_the_script_loads_on_the_settings_tab_only(): void {
		// A fresh queue per case, so an enqueue from another test cannot make this one pass.
		$GLOBALS['wp_scripts'] = new \WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as above.
		$_GET                  = array();
		$admin                 = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_userdata( $admin )->add_cap( 'manage_woocommerce' ); // WooCommerce's role caps are absent without it, as in ApplicationsScreenTest.
		wp_set_current_user( $admin );
		set_current_screen( 'woocommerce_page_perfda-applications' );
		$this->assertFalse( wp_script_is( Diagnostics::SCRIPT, 'enqueued' ) );

		ob_start();
		ApplicationsScreen::render();
		ob_end_clean();
		$this->assertFalse( wp_script_is( Diagnostics::SCRIPT, 'enqueued' ), 'the Applications tab loaded the script' );

		$_GET['tab'] = 'settings';
		ob_start();
		ApplicationsScreen::render();
		$html = ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertTrue( wp_script_is( Diagnostics::SCRIPT, 'enqueued' ) );
		$this->assertStringContainsString( '<textarea id="perfda_diagnostics"', $html );
	}

	private function fill_to_cap(): void {
		global $wpdb;
		$table = Lifecycle::table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );
		for ( $chunk = 0; $chunk < 10; $chunk++ ) {
			$rows = array();
			for ( $i = 0; $i < 1000; $i++ ) {
				$rows[] = $wpdb->prepare( '(%s, %s, %s)', 'u' . ( $chunk * 1000 + $i ) . '@example.com', 'pending', $now );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (email, status, created_at) VALUES ', $table ) . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
	}
}
