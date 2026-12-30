<?php
/**
 * EmailTemplates and Mailer's use of it (SPEC §9, F10).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests seed our own table.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Approval;
use Performant\DealerApplications\EmailTemplates;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Mailer;
use Performant\DealerApplications\Settings;
use Performant\DealerApplications\Admin\SettingsScreen;
use WP_UnitTestCase;

/**
 * Covers EmailTemplates.
 */
class EmailTemplatesTest extends WP_UnitTestCase {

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
		Settings::set_owner_email( 'owner@example.com' );
		update_option( 'blogname', 'Tile & Co' );
		delete_option( EmailTemplates::OPTION );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $pre, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		EventLog::flush();
		delete_option( EventLog::OPTION );
		remove_role( self::TRADE );
		parent::tear_down();
	}

	/**
	 * Store an application and return its id.
	 *
	 * @param array<string,string> $fields Overrides.
	 */
	private function application( array $fields = array() ): int {
		return Applications::insert(
			array_merge(
				array(
					'name'    => 'Ann Lee',
					'company' => 'Lee Ltd',
					'email'   => 'ann@example.com',
					'phone'   => '0123',
					'message' => 'We sell tiles.',
				),
				$fields
			)
		);
	}

	/**
	 * Save one kind's template as the Settings tab will.
	 *
	 * @param string $kind    owner, approved or declined.
	 * @param string $subject Subject template.
	 * @param string $body    Body template.
	 */
	private function save( string $kind, string $subject, string $body ): void {
		update_option(
			EmailTemplates::OPTION,
			array(
				$kind => array(
					'subject' => $subject,
					'body'    => $body,
				),
			),
			false
		);
	}

	public function test_saved_owner_template_replaces_subject_and_keeps_the_details(): void {
		$this->save( 'owner', '{company} applied at {site}', 'Hi, {name} wrote.' );
		$id = $this->application();
		do_action( 'perfda_application_created', $id );

		$mail = $this->mails[0];
		$this->assertSame( 'Lee Ltd applied at Tile & Co', $mail['subject'] );
		$this->assertStringStartsWith( "Hi, Ann Lee wrote.\n\nName: Ann Lee", $mail['message'] );
		foreach ( array( 'Name: Ann Lee', 'Company: Lee Ltd', 'Email: ann@example.com', 'Phone: 0123', 'Message: We sell tiles.' ) as $line ) {
			$this->assertStringContainsString( $line, $mail['message'] );
		}
		$this->assertStringEndsWith( 'Review it: ' . admin_url( 'admin.php?page=perfda-applications&status=pending' ), $mail['message'] );
	}

	public function test_saved_approval_template_is_followed_by_login_and_set_password_lines(): void {
		$this->save( 'approved', 'Welcome {name}', 'Welcome to {site}, {name} of {company}.' );
		$id = $this->application();
		$this->assertTrue( Approval::approve( $id, self::TRADE )['ok'] );

		$mails = array_values( array_filter( $this->mails, static fn( $m ) => 'Welcome Ann Lee' === $m['subject'] ) );
		$this->assertCount( 1, $mails );
		$this->assertSame( 'Welcome Ann Lee', $mails[0]['subject'] );
		$this->assertStringStartsWith( "Welcome to Tile & Co, Ann Lee of Lee Ltd.\n\nYou can log in at ", $mails[0]['message'] );
		$this->assertStringEndsWith( 'We have sent you a separate email to set your password.', $mails[0]['message'] );
	}

	public function test_saved_decline_template_ends_with_the_note(): void {
		$this->save( 'declined', '', 'Sorry {name}.' );
		$id = $this->application();
		Approval::decline( $id, 'Not in your area.' );

		$mail = array_values( array_filter( $this->mails, static fn( $m ) => 'ann@example.com' === $m['to'] ) )[0];
		$this->assertSame( 'Your dealer application at Tile & Co', $mail['subject'] );
		$this->assertSame( "Sorry Ann Lee.\n\nNot in your area.", $mail['message'] );
	}

	public function test_a_value_that_looks_like_a_placeholder_is_replaced_once(): void {
		$row  = array(
			'name'    => '{site} {company}',
			'company' => 'X',
		);
		$text = EmailTemplates::render( '{name}|{phone}', $row );
		$this->assertSame( '{site} {company}|{phone}', $text );
	}

	public function test_subject_is_one_line(): void {
		$this->save( 'owner', "A\r\nB {name}", '' );
		do_action( 'perfda_application_created', $this->application( array( 'name' => "Ann\r\nLee" ) ) );
		$this->assertStringNotContainsString( "\n", $this->mails[0]['subject'] );
		$this->assertStringNotContainsString( "\r", $this->mails[0]['subject'] );
	}

	public function test_empty_parts_fall_back_to_the_built_in_email(): void {
		$this->save( 'owner', '', '' );
		$this->assertNull( EmailTemplates::saved( 'owner' ) );
		do_action( 'perfda_application_created', $this->application() );
		$this->assertSame( 'New dealer application: Ann Lee (from Lee Ltd)', $this->mails[0]['subject'] );
		$this->assertStringStartsWith( 'Name: Ann Lee', $this->mails[0]['message'] );
	}

	public function test_sanitize_bounds_drops_and_resets_defaults(): void {
		$clean = EmailTemplates::sanitize(
			array(
				'owner'    => array(
					'subject' => str_repeat( 'a', 300 ),
					'body'    => str_repeat( 'b', 6000 ),
				),
				'bogus'    => array(
					'subject' => 'x',
					'body'    => 'y',
				),
				'approved' => EmailTemplates::defaults( 'approved' ),
			)
		);
		$this->assertSame( array( 'owner', 'approved' ), array_keys( $clean ) );
		$this->assertSame( 200, strlen( $clean['owner']['subject'] ) );
		$this->assertSame( 5000, strlen( $clean['owner']['body'] ) );
		$empty = array(
			'subject' => '',
			'body'    => '',
		);
		$this->assertSame( $empty, $clean['approved'] );
	}

	public function test_two_applicants_never_see_each_others_data(): void {
		$this->save( 'approved', '', 'Hello {name} of {company}.' );
		$a = $this->application();
		$b = $this->application(
			array(
				'name'    => 'Bob Roe',
				'company' => 'Roe Inc',
				'email'   => 'bob@example.com',
			)
		);
		Approval::approve( $a, self::TRADE );
		Approval::approve( $b, self::TRADE );

		$to_ann = array_values( array_filter( $this->mails, static fn( $m ) => 'ann@example.com' === $m['to'] ) )[0];
		$to_bob = array_values( array_filter( $this->mails, static fn( $m ) => 'bob@example.com' === $m['to'] ) )[0];
		foreach ( array( 'Bob Roe', 'Roe Inc', 'bob@example.com' ) as $other ) {
			$this->assertStringNotContainsString( $other, $to_ann['subject'] . $to_ann['message'] );
		}
		foreach ( array( 'Ann Lee', 'Lee Ltd', 'ann@example.com' ) as $other ) {
			$this->assertStringNotContainsString( $other, $to_bob['subject'] . $to_bob['message'] );
		}
	}

	public function test_resend_uses_the_saved_template(): void {
		$this->save( 'owner', 'Again {name}', '' );
		$id = $this->application();
		$this->assertTrue( Mailer::resend( $id ) );
		$this->assertSame( 'Again Ann Lee', $this->mails[0]['subject'] );
	}

	/**
	 * Run the reset handler as a role; returns 'die:<code>' or the redirect URL.
	 *
	 * @param string $role  Role of the current user.
	 * @param string $kind  Kind to reset.
	 * @param bool   $nonce Whether to send a valid nonce.
	 */
	private function reset( string $role, string $kind, bool $nonce = true ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$_REQUEST = array( 'kind' => $kind );
		if ( $nonce ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'perfda_reset_email_' . $kind );
		}
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
			}
		);
		add_filter(
			'wp_die_handler',
			static fn() => static function ( $message, $title, $args ) {
				throw new \RuntimeException( 'die:' . (int) ( $args['response'] ?? 0 ) );
			}
		);
		try {
			SettingsScreen::handle_reset();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			$_REQUEST = array();
		}
		return '';
	}

	public function test_reset_removes_only_that_kind_and_redirects(): void {
		update_option(
			EmailTemplates::OPTION,
			array(
				'approved' => array(
					'subject' => 'A',
					'body'    => 'B',
				),
				'owner'    => array(
					'subject' => 'C',
					'body'    => 'D',
				),
			)
		);
		$out = $this->reset( 'administrator', 'approved' );
		$this->assertStringContainsString( 'perfda_reset=approved', $out );
		$this->assertNull( EmailTemplates::saved( 'approved' ) );
		$this->assertNotNull( EmailTemplates::saved( 'owner' ) );
	}

	public function test_reset_is_refused_without_nonce_or_capability_and_unknown_kind_is_400(): void {
		$this->save( 'approved', 'A', 'B' );
		$this->assertSame( 'die:403', $this->reset( 'administrator', 'approved', false ) );
		$this->assertSame( 'die:403', $this->reset( 'shop_manager', 'approved' ) );
		$this->assertNotNull( EmailTemplates::saved( 'approved' ) );
		$this->assertSame( 'die:400', $this->reset( 'administrator', 'bogus' ) );
	}
}
