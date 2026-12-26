<?php
/**
 * Role rules: which roles a dealer may be given (SPEC F5, §6 2).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Roles;
use WP_UnitTestCase;

/**
 * Covers Roles::is_grantable(), choices(), is_trade_role() and refusal_message().
 */
class RolesTest extends WP_UnitTestCase {

	/**
	 * Roles this test created, removed again in tear_down().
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
		$this->grant_fixture( 'dealer', 'Dealer', array( 'read' ) );
		$this->grant_fixture( 'edit_only', 'Edit only', array( 'read', 'edit_users' ) );
		$this->grant_fixture( 'promote_only', 'Promote only', array( 'read', 'promote_users' ) );
		// WooCommerce may already have shop_manager without the capability under test: add it explicitly.
		$this->grant_fixture( 'shop_manager', 'Shop manager', array( 'read', 'edit_users', 'manage_woocommerce' ) );
		$this->grant_fixture( 'customer', 'Customer', array( 'read' ) );
	}

	public function tear_down(): void {
		foreach ( $this->added_caps as $pair ) {
			$role = get_role( $pair[0] );
			if ( $role ) {
				$role->remove_cap( $pair[1] );
			}
		}
		foreach ( $this->created_roles as $role ) {
			remove_role( $role );
		}
		parent::tear_down();
	}

	public function test_administrator_is_never_grantable() {
		$this->assertFalse( Roles::is_grantable( 'administrator' ) );
	}

	public function test_roles_with_manager_or_user_admin_capabilities_are_refused() {
		$this->assertFalse( Roles::is_grantable( 'shop_manager' ) );
		$this->assertFalse( Roles::is_grantable( 'edit_only' ) );
		$this->assertFalse( Roles::is_grantable( 'promote_only' ) );
	}

	public function test_editor_is_refused() {
		$this->assertFalse( Roles::is_grantable( 'editor' ) );
	}

	public function test_a_missing_role_is_refused() {
		$this->assertFalse( Roles::is_grantable( 'no_such_role' ) );
	}

	public function test_trade_roles_are_grantable() {
		$this->assertTrue( Roles::is_grantable( 'customer' ) );
		$this->assertTrue( Roles::is_grantable( 'subscriber' ) );
		$this->assertTrue( Roles::is_grantable( 'dealer' ) );
	}

	public function test_choices_lists_grantable_roles_only() {
		$choices = Roles::choices();
		$this->assertArrayHasKey( 'dealer', $choices );
		$this->assertArrayHasKey( 'customer', $choices );
		$this->assertArrayHasKey( 'subscriber', $choices );
		$this->assertArrayNotHasKey( 'administrator', $choices );
		$this->assertArrayNotHasKey( 'editor', $choices );
		$this->assertArrayNotHasKey( 'shop_manager', $choices );
		$this->assertArrayNotHasKey( 'edit_only', $choices );
	}

	public function test_filter_can_remove_roles_but_cannot_add_forbidden_ones() {
		$filter = static function () {
			return array(
				'administrator' => 'Administrator',
				'dealer'        => 'Dealer',
			);
		};
		add_filter( 'perfda_trade_role_choices', $filter );

		$choices = Roles::choices();
		remove_filter( 'perfda_trade_role_choices', $filter );

		$this->assertSame( array( 'dealer' => 'Dealer' ), $choices );
	}

	public function test_filter_removing_subscriber_drops_it_from_choices() {
		$filter = static function ( $choices ) {
			unset( $choices['subscriber'] );
			return $choices;
		};
		add_filter( 'perfda_trade_role_choices', $filter );

		$choices = Roles::choices();
		remove_filter( 'perfda_trade_role_choices', $filter );

		$this->assertArrayNotHasKey( 'subscriber', $choices );
		$this->assertArrayHasKey( 'dealer', $choices );
	}

	public function test_a_ticked_grantable_role_is_a_trade_role() {
		$this->assertTrue( Roles::is_trade_role( 'dealer', array( 'dealer' ) ) );
	}

	public function test_a_role_that_is_not_ticked_is_not_a_trade_role() {
		$this->assertFalse( Roles::is_trade_role( 'dealer', array( 'customer' ) ) );
	}

	public function test_a_ticked_role_that_gains_edit_users_is_refused_at_approval() {
		get_role( 'dealer' )->add_cap( 'edit_users' );
		$this->assertFalse( Roles::is_trade_role( 'dealer', array( 'dealer' ) ) );
	}

	public function test_no_ticked_roles_gives_the_choose_message() {
		$this->assertFalse( Roles::is_trade_role( 'dealer', array() ) );
		$this->assertSame(
			'Choose a trade role in Settings first.',
			Roles::refusal_message( 'dealer', array() )
		);
	}

	public function test_refusal_message_for_a_forbidden_role() {
		$this->assertSame(
			"This role can't be given to a dealer: it can manage the site.",
			Roles::refusal_message( 'administrator', array( 'administrator' ) )
		);
	}

	public function test_refusal_message_for_an_unticked_role() {
		$this->assertSame(
			'This role is not one of your trade roles.',
			Roles::refusal_message( 'dealer', array( 'customer' ) )
		);
	}

	/**
	 * Makes sure a role exists and has the given capabilities, creating it or extending it as needed.
	 *
	 * @param string   $role Slug.
	 * @param string   $name Display name, used only when the role is created.
	 * @param string[] $caps Capabilities to set true.
	 */
	private function grant_fixture( $role, $name, array $caps ) {
		if ( ! get_role( $role ) ) {
			add_role( $role, $name, array() );
			$this->created_roles[] = $role;
		}
		foreach ( $caps as $cap ) {
			get_role( $role )->add_cap( $cap );
			$this->added_caps[] = array( $role, $cap );
		}
	}
}
