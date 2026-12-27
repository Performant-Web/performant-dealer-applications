<?php
/**
 * Approval: approve, decline, bulk decline and the hooks (SPEC §9, F3, F5, F8).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security -- tests seed our own table and fake requests.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Approval;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Mailer;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers Approval.
 */
class ApprovalTest extends WP_UnitTestCase {

	private const TRADE = 'dealer';

	/**
	 * Emails captured by pre_wp_mail.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		if ( ! get_role( 'customer' ) ) {
			add_role( 'customer', 'Customer', array( 'read' => true ) );
		}
		add_role( self::TRADE, 'Dealer', array( 'read' => true ) );
		Settings::set_trade_roles( array( self::TRADE ) );
		$this->mails = array();
		// These tests count WordPress's own emails; MailerTest covers ours.
		remove_action( 'perfda_after_approval', array( Mailer::class, 'on_approved' ) );
		remove_action( 'perfda_after_decline', array( Mailer::class, 'on_declined' ) );
		add_filter(
			'pre_wp_mail',
			function ( $pre, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		add_filter( 'wp_redirect', static fn( $location ) => throw new \RuntimeException( $location ) );
		add_filter( 'wp_die_handler', static fn() => array( self::class, 'die_handler' ) );
	}

	public function tear_down(): void {
		remove_role( self::TRADE );
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Throw instead of dying.
	 *
	 * @param string       $message Message.
	 * @param string       $title   Title.
	 * @param array<mixed> $args    Args.
	 * @throws \RuntimeException Always.
	 */
	public static function die_handler( $message, $title = '', $args = array() ): void {
		throw new \RuntimeException( 'die:' . ( $args['response'] ?? 500 ) );
	}

	private function application( string $email = 'ann.lee@example.com', string $name = 'Ann Marie Lee' ): int {
		return Applications::insert(
			array(
				'name'    => $name,
				'company' => 'Lee Ltd',
				'email'   => $email,
				'phone'   => '0123',
				'message' => '',
			)
		);
	}

	private function owner(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// WooCommerce's own role caps may be absent in the test site.
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
	}

	/**
	 * Run a handler with a fake POST; returns 'die:403', or the redirect.
	 *
	 * @param string              $handler handle_approve or handle_decline.
	 * @param array<string,mixed> $post    Fields.
	 */
	private function post( string $handler, array $post ): string {
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			Approval::$handler();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'none';
	}

	public function test_new_email_creates_customer_with_trade_role_and_one_set_password_email() {
		$id    = $this->application();
		$count = 0;
		add_action(
			'perfda_after_approval',
			function () use ( &$count ) {
				++$count;
			}
		);
		$result = Approval::approve( $id, self::TRADE );
		$this->assertTrue( $result['ok'] );
		$user = get_user_by( 'email', 'ann.lee@example.com' );
		$this->assertSame( array( 'customer', self::TRADE ), array_values( $user->roles ) );
		$this->assertSame( 'Ann', get_user_meta( $user->ID, 'billing_first_name', true ) );
		$this->assertSame( 'Marie Lee', get_user_meta( $user->ID, 'billing_last_name', true ) );
		$this->assertSame( 'Lee Ltd', get_user_meta( $user->ID, 'billing_company', true ) );
		$this->assertSame( '0123', get_user_meta( $user->ID, 'billing_phone', true ) );
		$this->assertSame( 'ann.lee@example.com', get_user_meta( $user->ID, 'billing_email', true ) );
		$this->assertSame( $user->ID, Applications::get( $id )['user_id'] );
		$this->assertSame( 'approved', Applications::get( $id )['status'] );
		$this->assertSame( 1, $count );
		$this->assertCount( 1, $this->mails );
	}

	public function test_existing_user_keeps_roles_and_gains_trade_role_once() {
		$uid = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'ann.lee@example.com',
			)
		);
		( new \WP_User( $uid ) )->add_role( 'customer' );
		Approval::approve( $this->application(), self::TRADE );
		$this->assertEqualsCanonicalizing( array( 'subscriber', 'customer', self::TRADE ), get_userdata( $uid )->roles );

		Approval::approve( $this->application(), self::TRADE );
		$this->assertCount( 3, get_userdata( $uid )->roles );
		$this->assertCount( 0, $this->mails );
	}

	public function test_second_decision_says_already_decided_and_does_nothing() {
		$id    = $this->application();
		$count = 0;
		add_action(
			'perfda_after_approval',
			function () use ( &$count ) {
				++$count;
			}
		);
		Approval::approve( $id, self::TRADE );
		$again = Approval::approve( $id, self::TRADE );
		$this->assertSame( 'Already decided.', $again['message'] );
		$this->assertSame( 1, $count );
		$this->assertSame( 'Already decided.', Approval::decline( $id )['message'] );
		$this->assertSame( 'approved', Applications::get( $id )['status'] );
	}

	public function test_forged_and_refused_requests_change_nothing() {
		$id = $this->application();
		$ok = array(
			'perfda_id'   => $id,
			'perfda_role' => self::TRADE,
			'_wpnonce'    => '',
		);

		$this->owner();
		$this->assertSame( 'die:403', $this->post( 'handle_approve', $ok ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$ok['_wpnonce'] = wp_create_nonce( Approval::nonce_action( $id ) );
		$this->assertSame( 'die:403', $this->post( 'handle_approve', $ok ) );
		$this->assertSame( 'die:403', $this->post( 'handle_decline', $ok ) );

		$this->owner();
		$ok['_wpnonce'] = wp_create_nonce( Approval::nonce_action( $id ) );
		$this->assertFalse( Approval::approve( $id, 'administrator' )['ok'] );
		$this->assertFalse( Approval::approve( $id, 'editor' )['ok'] );

		get_role( self::TRADE )->add_cap( 'edit_users' );
		$this->assertFalse( Approval::approve( $id, self::TRADE )['ok'] );

		$this->assertSame( 'pending', Applications::get( $id )['status'] );
		$this->assertFalse( get_user_by( 'email', 'ann.lee@example.com' ) );
	}

	public function test_handler_approves_and_redirects() {
		$id = $this->application();
		$this->owner();
		$out = $this->post(
			'handle_approve',
			array(
				'perfda_id'   => $id,
				'perfda_role' => self::TRADE,
				'_wpnonce'    => wp_create_nonce( Approval::nonce_action( $id ) ),
			)
		);
		$this->assertStringContainsString( 'perfda-applications', $out );
		$this->assertSame( 'approved', Applications::get( $id )['status'] );
	}

	public function test_failed_user_creation_leaves_row_pending_and_fires_nothing() {
		add_filter( 'pre_user_login', '__return_empty_string' );
		$fired = false;
		add_action(
			'perfda_after_approval',
			function () use ( &$fired ) {
				$fired = true;
			}
		);
		$id     = $this->application();
		$result = Approval::approve( $id, self::TRADE );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'pending', Applications::get( $id )['status'] );
		$this->assertNull( Applications::get( $id )['user_id'] );
		$this->assertFalse( $fired );
		$this->assertCount( 0, $this->mails );
	}

	/**
	 * SPEC §12 edge case and F5: the login WooCommerce generates is already held by another user.
	 *
	 * WooCommerce adds a random suffix on a clash, so approval still creates a new customer with a
	 * different login; the existing user is untouched.
	 */
	public function test_taken_generated_login_creates_a_new_user_with_a_different_login() {
		$taken  = wc_create_new_customer_username(
			'ann.lee@example.com',
			array(
				'first_name' => 'Ann',
				'last_name'  => 'Marie Lee',
			)
		);
		$holder = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => $taken,
				'user_email' => 'someone.else@example.com',
			)
		);

		$id     = $this->application();
		$result = Approval::approve( $id, self::TRADE );

		$this->assertTrue( $result['ok'] );
		$new_id = Applications::get( $id )['user_id'];
		$this->assertNotSame( $holder, $new_id );
		$user = get_userdata( $new_id );
		$this->assertSame( 'ann.lee@example.com', $user->user_email );
		$this->assertNotSame( $taken, $user->user_login );
		$this->assertStringStartsWith( $taken . '-', $user->user_login );
		$this->assertSame( array( 'customer', self::TRADE ), array_values( $user->roles ) );
		$this->assertSame( 'approved', Applications::get( $id )['status'] );
		$this->assertCount( 1, $this->mails );

		$existing = get_userdata( $holder );
		$this->assertSame( $taken, $existing->user_login );
		$this->assertSame( 'someone.else@example.com', $existing->user_email );
		$this->assertSame( array( 'subscriber' ), array_values( $existing->roles ) );
	}

	public function test_is_approvable_filter_refuses() {
		$id = $this->application();
		add_filter( 'perfda_application_is_approvable', '__return_false' );
		$this->assertSame( "This application can't be approved.", Approval::approve( $id, self::TRADE )['message'] );
		remove_all_filters( 'perfda_application_is_approvable' );
		add_filter( 'perfda_application_is_approvable', static fn() => new \WP_Error( 'x', 'Blocked here.' ) );
		$this->assertSame( 'Blocked here.', Approval::approve( $id, self::TRADE )['message'] );
		$this->assertSame( 'pending', Applications::get( $id )['status'] );
	}

	public function test_bulk_decline_counts_only_changed_rows() {
		$a = $this->application( 'a@example.com' );
		$b = $this->application( 'b@example.com' );
		$c = $this->application( 'c@example.com' );
		Approval::decline( $b );
		$fired = 0;
		add_action(
			'perfda_after_decline',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$this->assertSame( 2, Approval::decline_many( array( $a, $b, $c, $a ) ) );
		$this->assertSame( 2, $fired );
	}

	public function test_woocommerce_options_unchanged_by_approval() {
		global $wpdb;
		$snapshot = static fn() => $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%' AND option_name NOT LIKE '%transient%' ORDER BY option_name", ARRAY_A );
		$before   = $snapshot();
		Approval::approve( $this->application(), self::TRADE );
		$this->assertSame( $before, $snapshot() );
	}
}
