<?php
/**
 * Mailer: the owner, approval and decline emails (SPEC §9, F4).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security -- tests seed our own table and fake requests.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Approval;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Mailer;
use Performant\DealerApplications\Settings;
use Performant\DealerApplications\Submission;
use WP_UnitTestCase;

/**
 * Covers Mailer.
 */
class MailerTest extends WP_UnitTestCase {

	private const TRADE = 'dealer';

	/**
	 * Emails captured by pre_wp_mail.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: true (sent) or false (failed).
	 *
	 * @var bool
	 */
	private bool $mail_result = true;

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
		$this->mails       = array();
		$this->mail_result = true;
		add_filter(
			'pre_wp_mail',
			function ( $pre, $atts ) {
				$this->mails[] = $atts;
				return $this->mail_result;
			},
			10,
			2
		);
		add_filter( 'wp_redirect', static fn( $location ) => throw new \RuntimeException( $location ) );
	}

	public function tear_down(): void {
		remove_role( self::TRADE );
		$_POST = array();
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * Store an application.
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
					'message' => "We sell tiles.\nIn two shops.",
				),
				$fields
			)
		);
	}

	/**
	 * Emails to one address.
	 *
	 * @param string $to Address.
	 * @return array<int,array<string,mixed>>
	 */
	private function mails_to( string $to ): array {
		return array_values( array_filter( $this->mails, static fn( $m ) => $m['to'] === $to ) );
	}

	public function test_new_application_emails_the_owner_once_with_all_values(): void {
		$id = $this->application();
		do_action( 'perfda_application_created', $id );

		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertSame( 'New dealer application: Ann Lee (from Lee Ltd)', $mail['subject'] );
		foreach ( array( 'Name: Ann Lee', 'Company: Lee Ltd', 'Email: ann@example.com', 'Phone: 0123', "Message: We sell tiles.\nIn two shops." ) as $line ) {
			$this->assertStringContainsString( $line, $mail['message'] );
		}
		$this->assertStringContainsString( 'Review it: ' . admin_url( 'admin.php?page=perfda-applications&status=pending' ), $mail['message'] );
		$this->assertContains( 'Content-Type: text/plain; charset=UTF-8', (array) $mail['headers'] );
		$this->assertSame( 'sent', Applications::get( $id )['mail_status'] );
	}

	private function answers( string $label, string $value ): array {
		return array( 'f_aaaaaaaa' => array( 'label' => $label, 'value' => $value ) );
	}

	public function test_owner_email_lists_only_its_own_answers_after_the_message(): void {
		$one = $this->application( array( 'extra' => $this->answers( "VAT\nnumber", '<b>GB123</b>' ), 'email' => 'a@example.com' ) );
		$two = $this->application( array( 'extra' => $this->answers( 'Website', 'two.example' ), 'email' => 'b@example.com' ) );
		do_action( 'perfda_application_created', $one );
		do_action( 'perfda_application_created', $two );

		$this->assertStringContainsString( "In two shops.\nVAT number: GB123\n\nReview it:", $this->mails[0]['message'] );
		$this->assertStringNotContainsString( 'Website', $this->mails[0]['message'] );
		$this->assertStringContainsString( "Website: two.example\n\nReview it:", $this->mails[1]['message'] );
		$this->assertStringNotContainsString( 'GB123', $this->mails[1]['message'] );
	}

	public function test_owner_email_lists_answers_with_a_saved_template(): void {
		update_option( 'perfda_email_templates', array( 'owner' => array( 'subject' => '', 'body' => 'Hi.' ) ), false );
		do_action( 'perfda_application_created', $this->application( array( 'extra' => $this->answers( 'Website', 'x.example' ) ) ) );
		$this->assertStringContainsString( "\nWebsite: x.example\n\nReview it:", $this->mails[0]['message'] );
	}

	public function test_no_company_leaves_the_brackets_out(): void {
		do_action( 'perfda_application_created', $this->application( array( 'company' => '' ) ) );
		$this->assertSame( 'New dealer application: Ann Lee', $this->mails[0]['subject'] );
	}

	public function test_approval_of_a_new_email_mentions_the_set_password_email(): void {
		$id = $this->application();
		$this->assertTrue( Approval::approve( $id, self::TRADE )['ok'] );

		$ours = array_values( array_filter( $this->mails_to( 'ann@example.com' ), static fn( $m ) => str_contains( $m['subject'], 'is approved' ) ) );
		$this->assertCount( 1, $ours );
		$this->assertSame( 'Your dealer application at Tile & Co is approved', $ours[0]['subject'] );
		$this->assertStringStartsWith( "Hello Ann Lee,\n\nYour application for a trade account at Tile & Co is approved. You can log in at ", $ours[0]['message'] );
		$this->assertStringContainsString( 'We have sent you a separate email to set your password.', $ours[0]['message'] );
		$this->assertSame( 'sent', Applications::get( $id )['mail_status'] );
	}

	public function test_approval_of_an_existing_user_leaves_out_the_set_password_line(): void {
		self::factory()->user->create( array( 'user_email' => 'ann@example.com' ) );
		$id = $this->application();
		Approval::approve( $id, self::TRADE );

		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'is approved', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( 'set your password', $this->mails[0]['message'] );
	}

	public function test_decline_with_a_note_includes_it_and_bulk_decline_does_not(): void {
		$a = $this->application();
		$b = $this->application( array( 'email' => 'bob@example.com' ) );
		Approval::decline( $a, 'Please apply again with a VAT number.' );
		Approval::decline_many( array( $b ) );

		$this->assertCount( 2, $this->mails );
		$this->assertSame( 'Your dealer application at Tile & Co', $this->mails[0]['subject'] );
		$this->assertSame(
			"Hello Ann Lee,\n\nThank you for applying for a trade account at Tile & Co. We are not able to approve it.\n\nPlease apply again with a VAT number.\n\nKind regards,\nTile & Co",
			$this->mails[0]['message']
		);
		$this->assertSame(
			"Hello Ann Lee,\n\nThank you for applying for a trade account at Tile & Co. We are not able to approve it.\n\nKind regards,\nTile & Co",
			$this->mails[1]['message']
		);
	}

	public function test_decline_handler_sends_the_typed_note_cut_to_500_characters(): void {
		$id = $this->application();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$_POST = wp_slash(
			array(
				'perfda_id'   => (string) $id,
				'_wpnonce'    => wp_create_nonce( Approval::nonce_action( $id ) ),
				'perfda_note' => '<b>Sorry</b> ' . str_repeat( 'é', 600 ),
			)
		);
		try {
			Approval::handle_decline();
		} catch ( \RuntimeException $e ) {
			unset( $e ); // The redirect back to the list.
		}
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( "\n\nSorry " . str_repeat( 'é', 494 ) . "\n\nKind regards,", $this->mails[0]['message'] );
		$this->assertStringNotContainsString( str_repeat( 'é', 495 ), $this->mails[0]['message'] );
		$this->assertStringNotContainsString( '<b>', $this->mails[0]['message'] );
	}

	public function test_header_injection_and_tags_are_removed(): void {
		$id = $this->application(
			array(
				'name'    => "Ann\r\nBcc: x@y.z",
				'company' => "Lee\nLtd",
				'message' => 'Hi <script>alert(1)</script>there',
			)
		);
		do_action( 'perfda_application_created', $id );
		Approval::decline( $id );

		foreach ( $this->mails as $mail ) {
			$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', $mail['subject'] );
			foreach ( (array) $mail['headers'] as $header ) {
				$this->assertDoesNotMatchRegularExpression( '/[\r\n]|Bcc/i', $header );
			}
			$this->assertStringNotContainsString( '<', $mail['message'] );
			$this->assertStringNotContainsString( "\nBcc:", $mail['message'] );
		}
		$this->assertSame( 'New dealer application: Ann Bcc: x@y.z (from Lee Ltd)', $this->mails[0]['subject'] );
	}

	public function test_each_email_holds_only_its_own_applicant(): void {
		$a = $this->application( array( 'message' => 'Secret A' ) );
		$b = $this->application(
			array(
				'name'    => 'Bob Ray',
				'company' => 'Ray Inc',
				'email'   => 'bob@example.com',
				'phone'   => '999',
				'message' => 'Secret B',
			)
		);
		do_action( 'perfda_application_created', $a );
		do_action( 'perfda_application_created', $b );
		Approval::decline( $a );
		Approval::decline( $b );

		$this->assertCount( 4, $this->mails );
		foreach ( array( 0, 2 ) as $i ) {
			$this->assertDoesNotMatchRegularExpression( '/Bob|Ray|999|Secret B|bob@/', $this->mails[ $i ]['subject'] . $this->mails[ $i ]['message'] );
		}
		foreach ( array( 1, 3 ) as $i ) {
			$this->assertDoesNotMatchRegularExpression( '/Ann|Lee|0123|Secret A|ann@/', $this->mails[ $i ]['subject'] . $this->mails[ $i ]['message'] );
		}
		$this->assertSame( array( 'ann@example.com' ), (array) $this->mails[2]['to'] );
		$this->assertSame( array( 'bob@example.com' ), (array) $this->mails[3]['to'] );
	}

	public function test_failed_send_marks_failed_and_keeps_the_decision(): void {
		$this->mail_result = false;
		$a                 = $this->application();
		$b                 = $this->application( array( 'email' => 'bob@example.com' ) );
		Approval::approve( $a, self::TRADE );
		Approval::decline( $b );

		$this->assertSame( 'approved', Applications::get( $a )['status'] );
		$this->assertSame( 'failed', Applications::get( $a )['mail_status'] );
		$this->assertSame( 'declined', Applications::get( $b )['status'] );
		$this->assertSame( 'failed', Applications::get( $b )['mail_status'] );
	}

	public function test_invalid_owner_address_sends_nothing_and_marks_failed(): void {
		add_filter( 'pre_option_admin_email', static fn() => '' );
		update_option( Settings::OWNER_EMAIL, '' );
		$id = $this->application();
		do_action( 'perfda_application_created', $id );

		$this->assertCount( 0, $this->mails );
		$this->assertSame( 'failed', Applications::get( $id )['mail_status'] );
	}

	public function test_honeypot_and_duplicate_submissions_send_nothing(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->submit( array() );
		$this->assertCount( 1, $this->mails );

		$this->submit( array() );
		$this->submit(
			array(
				'email'   => 'other@example.com',
				'website' => 'http://spam.example',
			)
		);
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 1, Applications::total() );
	}

	/**
	 * Post the form with a valid token.
	 *
	 * @param array<string,string> $fields Overrides.
	 */
	private function submit( array $fields ): void {
		$ts    = time() - 10;
		$_POST = wp_slash(
			array_merge(
				array(
					'name'          => 'Ann Lee',
					'company'       => 'Lee Ltd',
					'email'         => 'ann@example.com',
					'phone'         => '0123',
					'message'       => 'Hello',
					'perfda_return' => home_url( '/apply/' ),
					'perfda_t'      => $ts . '.' . hash_hmac( 'sha256', "perfda|{$ts}", Settings::form_key() ),
				),
				$fields
			)
		);
		try {
			Submission::handle();
		} catch ( \RuntimeException $e ) {
			unset( $e ); // Every answer redirects.
		}
	}

	/**
	 * Run the Send again handler as a user.
	 *
	 * @param int      $id    Application id.
	 * @param int|null $user  User id, or null for an administrator with the capability.
	 * @param bool     $nonce Whether to send a valid nonce.
	 */
	private function resend_as( int $id, ?int $user, bool $nonce = true ): void {
		wp_set_current_user( $user ?? self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( null === $user ) {
			wp_get_current_user()->add_cap( 'manage_woocommerce' );
		}
		$_POST = array( 'perfda_id' => (string) $id );
		if ( $nonce ) {
			$_POST['_wpnonce'] = wp_create_nonce( Mailer::resend_nonce_action( $id ) );
		}
		try {
			Mailer::handle_resend();
		} catch ( \RuntimeException $e ) {
			unset( $e ); // The redirect back to the list.
		}
	}

	public function test_a_failed_email_shows_on_the_list_and_send_again_sends_it(): void {
		$id                = $this->application();
		$this->mail_result = false;
		do_action( 'perfda_application_created', $id );
		$this->assertSame( 'failed', Applications::get( $id )['mail_status'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$table = new \Performant\DealerApplications\Admin\ApplicationsTable();
		$table->prepare_items();
		ob_start();
		$table->display();
		$table->row_forms();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Email not sent', $html );
		$this->assertStringContainsString( 'Send again', $html );
		$this->assertStringContainsString( 'value="perfda_resend"', $html );

		$this->mail_result = true;
		$this->mails       = array();
		$this->resend_as( $id, null );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'owner@example.com', $this->mails[0]['to'] );
		$this->assertSame( 'sent', Applications::get( $id )['mail_status'] );
	}

	public function test_send_again_for_a_declined_application_sends_the_decline_email_without_a_note(): void {
		$id = $this->application();
		Approval::decline( $id, 'A private note.' );
		$this->mails = array();
		$this->resend_as( $id, null );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ann@example.com', $this->mails[0]['to'] );
		// The exact body: any note at all, not only the typed one, would change it.
		$this->assertSame(
			"Hello Ann Lee,\n\nThank you for applying for a trade account at Tile & Co. We are not able to approve it.\n\nKind regards,\nTile & Co",
			$this->mails[0]['message']
		);
	}

	public function test_send_again_without_a_nonce_or_as_a_subscriber_dies_with_403_and_sends_nothing(): void {
		$id                = $this->application();
		$this->mail_result = false;
		do_action( 'perfda_application_created', $id );
		$this->mails       = array();
		$this->mail_result = true;

		$code = 0;
		add_filter(
			'wp_die_handler',
			static function () use ( &$code ) {
				return static function ( $message, $title, $args ) use ( &$code ) {
					$code = (int) $args['response'];
					throw new \RuntimeException( 'died' );
				};
			},
			PHP_INT_MAX
		);
		foreach ( array( array( null, false ), array( self::factory()->user->create( array( 'role' => 'subscriber' ) ), true ) ) as $case ) {
			$code = 0;
			try {
				$this->resend_as( $id, $case[0], $case[1] );
			} catch ( \RuntimeException $e ) {
				unset( $e );
			}
			$this->assertSame( 403, $code );
		}
		$this->assertCount( 0, $this->mails );
		$this->assertSame( 'failed', Applications::get( $id )['mail_status'] );
	}

	public function test_hostile_application_emails_hold_no_tags_and_no_header_newlines(): void {
		$id = $this->application( Hostile::fields() );
		do_action( 'perfda_application_created', $id );
		Approval::decline( $id, 'Sorry ' . Hostile::PAYLOAD );
		$approved = $this->application( array_merge( Hostile::fields(), array( 'email' => "o'neil+y@example.com" ) ) );
		Approval::approve( $approved, self::TRADE );

		$this->assertGreaterThanOrEqual( 3, count( $this->mails ) );
		foreach ( $this->mails as $mail ) {
			$this->assertStringNotContainsString( '<script', $mail['message'] );
			$this->assertStringNotContainsString( '<img', $mail['message'] );
			$this->assertStringNotContainsString( '<script', $mail['subject'] );
			$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', $mail['subject'] );
			foreach ( (array) $mail['headers'] as $header ) {
				$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', $header );
				$this->assertStringNotContainsString( '<script', $header );
			}
		}
	}
}
