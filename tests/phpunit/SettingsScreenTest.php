<?php
/**
 * Admin\SettingsScreen: the Settings tab, its save path and who sees it (SPEC §9, F5, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security -- tests read our own options and fake requests.

use Performant\DealerApplications\Admin\ApplicationsScreen;
use Performant\DealerApplications\Admin\SettingsScreen;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers SettingsScreen and the Settings tab of ApplicationsScreen. Saves go through update_option(),
 * which is the call options.php makes, so the registered sanitisers run as they do in a real save.
 */
class SettingsScreenTest extends WP_UnitTestCase {

	private const DEALER = 'perfda_test_dealer';

	/**
	 * Roles this test created, removed in tear_down().
	 *
	 * @var string[]
	 */
	private $created_roles = array();

	/**
	 * Capabilities this test added to roles that already existed, as [ role, cap ] pairs.
	 *
	 * @var array
	 */
	private $added_caps = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		foreach ( Lifecycle::OPTIONS as $option ) {
			delete_option( $option );
		}
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with an empty error list, as a request does.
		$this->fixture_role( self::DEALER, 'Dealer', array( 'read' ) );
		$this->fixture_role( 'customer', 'Customer', array( 'read' ) );
		$this->fixture_role( 'edit_only', 'Edit only', array( 'read', 'edit_users' ) );
		// WooCommerce may already have shop_manager; the capability under test is added explicitly.
		$this->fixture_role( 'shop_manager', 'Shop manager', array( 'read', 'manage_woocommerce' ) );
		SettingsScreen::register_settings();
		set_current_screen( 'woocommerce_page_perfda-applications' );
	}

	public function tear_down(): void {
		foreach ( $this->added_caps as $pair ) {
			$role = get_role( $pair[0] );
			if ( $role ) {
				$role->remove_cap( $pair[1] );
			}
		}
		foreach ( $this->created_roles as $slug ) {
			remove_role( $slug );
		}
		remove_all_filters( 'perfda_trade_role_choices' );
		$_GET = array();
		parent::tear_down();
	}

	private function fixture_role( string $slug, string $name, array $caps ): void {
		$role = get_role( $slug );
		if ( null === $role ) {
			add_role( $slug, $name, array_fill_keys( $caps, true ) );
			$this->created_roles[] = $slug;
			return;
		}
		foreach ( $caps as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
				$this->added_caps[] = array( $slug, $cap );
			}
		}
	}

	private function as_role( string $role ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		if ( in_array( $role, array( 'shop_manager', 'administrator' ), true ) ) {
			wp_get_current_user()->add_cap( 'manage_woocommerce' );
		}
	}

	private function render_settings_tab(): string {
		$_GET['tab'] = 'settings';
		ob_start();
		try {
			ApplicationsScreen::render();
			return (string) ob_get_clean();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	}

	private function messages(): array {
		return wp_list_pluck( get_settings_errors(), 'message' );
	}

	public function test_tab_lists_only_grantable_roles_and_none_is_ticked_on_a_fresh_install() {
		$this->as_role( 'administrator' );
		$html = $this->render_settings_tab();

		foreach ( array( 'customer', 'subscriber', self::DEALER ) as $slug ) {
			$this->assertStringContainsString( 'value="' . $slug . '"', $html );
		}
		foreach ( array( 'administrator', 'shop_manager', 'editor', 'edit_only' ) as $slug ) {
			$this->assertStringNotContainsString( 'value="' . $slug . '"', $html );
		}
		$this->assertDoesNotMatchRegularExpression( '/checked/', $html );
	}

	public function test_saved_trade_roles_are_ticked_when_the_tab_opens() {
		update_option( Settings::TRADE_ROLES, array( self::DEALER ) );
		$this->as_role( 'administrator' );
		$html = $this->render_settings_tab();

		$this->assertMatchesRegularExpression( '/value="' . self::DEALER . '"[^>]*checked/', $html );
	}

	public function test_administrator_is_refused_on_save_and_nothing_is_stored_for_it() {
		update_option( Settings::TRADE_ROLES, array( 'administrator', self::DEALER ) );

		$this->assertSame( array( self::DEALER ), Settings::trade_roles() );
		$this->assertContains( "This role can't be given to a dealer: it can manage the site.", $this->messages() );
	}

	public function test_retention_outside_the_range_keeps_the_stored_value_and_says_why() {
		update_option( Settings::RETENTION_DAYS, 5 );

		$this->assertSame( 90, Settings::retention_days() );
		$this->assertContains( 'Choose 0, or between 7 and 3650 days.', $this->messages() );
	}

	public function test_a_valid_set_is_saved_with_autoload_off() {
		global $wpdb;
		foreach ( array( Settings::OWNER_EMAIL, Settings::TRADE_ROLES, Settings::RETENTION_DAYS, Settings::KEEP_DATA ) as $option ) {
			add_option( $option, '', '', false );
		}

		update_option( Settings::OWNER_EMAIL, 'owner@example.com' );
		update_option( Settings::TRADE_ROLES, array( self::DEALER ) );
		update_option( Settings::RETENTION_DAYS, 30 );
		update_option( Settings::KEEP_DATA, 1 );

		$this->assertSame( 'owner@example.com', Settings::owner_email() );
		$this->assertSame( array( self::DEALER ), Settings::trade_roles() );
		$this->assertSame( 30, Settings::retention_days() );
		$this->assertTrue( Settings::keep_data() );
		foreach ( array( Settings::OWNER_EMAIL, Settings::TRADE_ROLES, Settings::RETENTION_DAYS, Settings::KEEP_DATA ) as $option ) {
			$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
			$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ), $option );
		}
	}

	public function test_shop_manager_does_not_see_the_tab_and_the_tab_link_falls_back_to_applications() {
		$this->as_role( 'shop_manager' );
		$this->assertFalse( user_can( wp_get_current_user(), 'manage_options' ) );

		ob_start();
		ApplicationsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'tab=settings', $html );

		$html = $this->render_settings_tab();
		$this->assertStringNotContainsString( 'action="options.php"', $html );
		$this->assertStringContainsString( 'No applications yet.', $html );
	}

	public function test_the_form_posts_to_options_php_in_the_settings_group() {
		$this->as_role( 'administrator' );
		$html = $this->render_settings_tab();

		$this->assertStringContainsString( 'action="options.php"', $html );
		$this->assertMatchesRegularExpression( '/name=[\'"]option_page[\'"] value=[\'"]perfda_settings[\'"]/', $html );
		foreach ( array( 'perfda_owner_email', 'perfda_trade_roles[]', 'perfda_retention_days', 'perfda_keep_data' ) as $field ) {
			$this->assertStringContainsString( 'name="' . $field . '"', $html );
		}
	}

	public function test_empty_state_names_the_cause_and_the_fix_when_no_role_can_be_given() {
		add_filter( 'perfda_trade_role_choices', static fn() => array() );
		$this->as_role( 'administrator' );
		$html = $this->render_settings_tab();

		$this->assertStringContainsString( 'No role can be given to dealers. Add a role without admin rights, for example with a role editor, or tick Customer.', $html );
		$this->assertStringNotContainsString( 'name="perfda_trade_roles[]"', $html );
	}

	public function test_the_tab_shows_each_email_prefilled_with_the_defaults() {
		$this->as_admin();
		$html = $this->render_settings_tab();
		foreach ( \Performant\DealerApplications\EmailTemplates::KINDS as $kind ) {
			$defaults = \Performant\DealerApplications\EmailTemplates::defaults( $kind );
			$this->assertStringContainsString( 'name="perfda_email_templates[' . $kind . '][subject]"', $html );
			$this->assertStringContainsString( 'name="perfda_email_templates[' . $kind . '][body]"', $html );
			$this->assertStringContainsString( esc_attr( $defaults['subject'] ), $html );
			$this->assertStringContainsString( 'action=perfda_reset_email&#038;kind=' . $kind, $html );
		}
		$this->assertStringContainsString( 'Placeholders: {name}, {company}, {site}.', $html );
		$this->assertStringContainsString( 'are added below.', $html );
	}

	public function test_saved_text_is_shown_and_escaped() {
		$this->as_admin();
		SettingsScreen::register();
		update_option(
			'perfda_email_templates',
			array(
				'approved' => array(
					'subject' => '"><script>alert(1)</script>',
					'body'    => 'Saved body {name}',
				),
			)
		);
		$html = $this->render_settings_tab();
		$this->assertStringContainsString( 'Saved body {name}', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
	}

	public function test_email_templates_are_registered_not_in_rest_and_saved_with_autoload_off() {
		global $wpdb;
		SettingsScreen::register();
		$registered = get_registered_settings();
		$this->assertArrayHasKey( 'perfda_email_templates', $registered );
		$this->assertSame( SettingsScreen::GROUP, $registered['perfda_email_templates']['group'] );
		$this->assertFalse( $registered['perfda_email_templates']['show_in_rest'] );

		delete_option( 'perfda_email_templates' );
		update_option(
			'perfda_email_templates',
			array(
				'owner' => array(
					'subject' => 'Hi {name}',
					'body'    => '',
				),
			)
		);
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'perfda_email_templates'" );
		$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ) );
	}

	public function test_the_tab_shows_five_slots_prefilled_and_escaped() {
		$this->as_admin();
		SettingsScreen::register();
		update_option(
			'perfda_custom_fields',
			array(
				array(
					'id'       => 'f_abcd1234',
					'label'    => 'A "q" & <i>r</i>',
					'required' => '1',
				),
			)
		);
		$html = $this->render_settings_tab();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertStringContainsString( 'name="perfda_custom_fields[' . $i . '][label]"', $html );
		}
		$this->assertStringContainsString( 'name="perfda_custom_fields[0][id]" value="f_abcd1234"', $html );
		$this->assertStringContainsString( 'value="A &quot;q&quot; &amp; r"', $html );
		$this->assertStringContainsString( 'Up to 5 extra questions, shown after the message.', $html );
	}

	public function test_custom_fields_are_registered_and_not_in_rest() {
		SettingsScreen::register();
		$registered = get_registered_settings();
		$this->assertArrayHasKey( 'perfda_custom_fields', $registered );
		$this->assertSame( SettingsScreen::GROUP, $registered['perfda_custom_fields']['group'] );
		$this->assertFalse( $registered['perfda_custom_fields']['show_in_rest'] );
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
	}
}
