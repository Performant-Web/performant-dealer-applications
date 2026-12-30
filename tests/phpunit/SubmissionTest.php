<?php
/**
 * Submission: the form's POST handler (SPEC §9, F1).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests seed our own table.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\CustomFields;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use Performant\DealerApplications\Submission;
use WP_UnitTestCase;

/**
 * Covers Submission.
 */
class SubmissionTest extends WP_UnitTestCase {

	private const ADDR = '203.0.113.9';

	/** The one message a bad token and a rate limit both get (SPEC F2.4). */
	private const WAIT = 'Please wait a moment and try again.';

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		$_SERVER['REMOTE_ADDR'] = self::ADDR;
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
	}

	public function tear_down(): void {
		$_POST = array();
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * A POST with a valid token, overridden by $fields.
	 *
	 * @param array<string,string> $fields Overrides.
	 * @return array<string,string>
	 */
	private function post( array $fields = array() ): array {
		$ts = time() - 10;
		$k  = Settings::form_key();
		return array_merge(
			array(
				'name'          => 'Ann Dealer',
				'company'       => 'Ann Ltd',
				'email'         => 'Ann@Example.com',
				'phone'         => '123',
				'message'       => 'Hello',
				'perfda_return' => home_url( '/apply/' ),
				'perfda_t'      => $ts . '.' . hash_hmac( 'sha256', "perfda|{$ts}", $k ),
			),
			$fields
		);
	}

	/**
	 * Submit and return the redirect location.
	 *
	 * @param array<string,string> $fields Overrides.
	 */
	private function submit( array $fields = array() ): string {
		$_POST = wp_slash( $this->post( $fields ) );
		try {
			Submission::handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		$this->fail( 'No redirect.' );
	}

	/**
	 * The stored result for a redirect location.
	 *
	 * @param string $location Redirect URL.
	 * @return array<string,mixed>
	 */
	private function result( string $location ): array {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $q );
		$this->assertArrayHasKey( 'perfda_r', $q );
		$data = get_transient( 'perfda_r_' . $q['perfda_r'] );
		$this->assertIsArray( $data );
		return $data;
	}

	private function define_five_fields(): void {
		$fields = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$fields[ 'f_aaaa000' . $i ] = array( 'label' => "Question {$i}" );
		}
		update_option( CustomFields::OPTION, $fields );
	}

	public function test_valid_post_stores_one_row_fires_action_and_creates_no_user(): void {
		$users = count_users()['total_users'];
		$fired = 0;
		add_action(
			'perfda_application_created',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$location = $this->submit();
		$this->assertStringContainsString( 'perfda=thanks', $location );
		$this->assertStringEndsWith( '#perfda-form', $location );
		$this->assertSame( 1, Applications::total() );
		$this->assertSame( 'ann@example.com', Applications::list( 'pending', 1 )[0]['email'] );
		$this->assertSame( 1, $fired );
		$this->assertSame( $users, count_users()['total_users'] );
	}

	public function test_repeat_email_gives_same_redirect_and_stores_nothing(): void {
		$fired = 0;
		$this->submit();
		add_action(
			'perfda_application_created',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$location = $this->submit();
		$this->assertStringContainsString( 'perfda=thanks', $location );
		$this->assertSame( 1, Applications::total() );
		$this->assertSame( 0, $fired );
	}

	public function test_existing_trade_user_gets_thanks_and_no_row(): void {
		Settings::set_trade_roles( array( 'customer' ) );
		self::factory()->user->create(
			array(
				'user_email' => 'ann@example.com',
				'role'       => 'customer',
			)
		);
		$this->assertStringContainsString( 'perfda=thanks', $this->submit() );
		$this->assertSame( 0, Applications::total() );
	}

	/**
	 * Each invalid input is refused with that field's message.
	 *
	 * @dataProvider invalid_provider
	 *
	 * @param array<string,string> $fields Overrides.
	 * @param string               $field  Field with the error.
	 * @param string               $text   Expected message.
	 */
	public function test_invalid_input_stores_nothing_and_keeps_values( array $fields, string $field, string $text ): void {
		$data = $this->result( $this->submit( $fields ) );
		$this->assertSame( $text, $data['errors'][ $field ] );
		$this->assertSame( 'Ann Ltd', $data['values']['company'] );
		if ( 'name' !== $field ) {
			$this->assertSame( 'Ann Dealer', $data['values']['name'] );
		}
		if ( 'email' !== $field ) {
			$this->assertSame( 'ann@example.com', $data['values']['email'] );
		}
		$this->assertSame( 0, Applications::total() );
	}

	/**
	 * Invalid inputs with the field and message expected.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	public static function invalid_provider(): array {
		return array(
			'no name'      => array( array( 'name' => '' ), 'name', 'Enter your name.' ),
			'bad email'    => array( array( 'email' => 'bad@' ), 'email', 'Enter a valid email address.' ),
			'newline mail' => array( array( 'email' => "a@example.com\nBcc: x@y.z" ), 'email', 'Enter a valid email address.' ),
			'long message' => array( array( 'message' => str_repeat( 'a', 2001 ) ), 'message', 'Keep your message under 2,000 characters.' ),
		);
	}

	public function test_name_newlines_are_removed(): void {
		$this->submit( array( 'name' => "Ann\r\nBcc: x@y.z" ) );
		$this->assertSame( 1, Applications::total() );
		$this->assertStringNotContainsString( "\n", Applications::list( null, 1 )[0]['name'] );
	}

	public function test_cap_and_open_redirect(): void {
		global $wpdb;
		$table = Lifecycle::table_name();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (status, name, email, created_at) SELECT %s, %s, %s, %s FROM information_schema.columns a, information_schema.columns b LIMIT %d', $table, 'pending', 'n', 'x', '2020-01-01 00:00:00', Applications::CAP ) );
		$this->assertSame( Applications::CAP, Applications::total(), 'The table was filled to the cap.' );
		$location = $this->submit( array( 'perfda_return' => 'https://evil.example/' ) );
		$this->assertStringStartsWith( home_url( '/' ), $location );
		$this->assertSame( 'Applications are closed for now.', $this->result( $location )['message'] );
		$this->assertSame( Applications::CAP, Applications::total() );
	}

	public function test_successful_submission_runs_at_most_four_queries_of_ours(): void {
		$this->define_five_fields();
		$table = Lifecycle::table_name();
		$n     = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$n, $table ) {
				if ( str_contains( $sql, $table ) ) {
					++$n;
				}
				return $sql;
			}
		);
		$this->submit();
		$this->assertLessThanOrEqual( 4, $n );
	}

	public function test_second_applicant_sees_none_of_the_first(): void {
		$this->define_five_fields();
		$this->submit(
			array(
				'name'    => '',
				'company' => 'First Secret Co',
			)
		);
		$location = $this->submit(
			array(
				'name'    => '',
				'email'   => 'bob@example.com',
				'company' => 'Bob Co',
			)
		);
		$data     = $this->result( $location );
		$this->assertStringNotContainsString( 'First Secret', $location . wp_json_encode( $data ) );
	}

	public function test_capitals_and_plus_tag_are_stored_lower_case_and_deduplicate_by_email(): void {
		$this->submit( array( 'email' => 'Ann.Dealer+Trade@Example.COM' ) );
		$this->assertSame( 'ann.dealer+trade@example.com', Applications::list( 'pending', 1 )[0]['email'] );

		$location = $this->submit( array( 'email' => 'ann.dealer+trade@example.com' ) );
		$this->assertStringContainsString( 'perfda=thanks', $location );
		$this->assertSame( 1, Applications::total() );

		$this->submit( array( 'email' => 'ann.dealer@example.com' ) );
		$this->assertSame( 2, Applications::total(), 'Without the plus tag is a different applicant.' );
	}

	public function test_unicode_name_is_stored_byte_for_byte(): void {
		$name = 'Zoë Ñúñez 李明';
		$this->submit( array( 'name' => $name ) );
		$id = (int) Applications::list( null, 1 )[0]['id'];
		$this->assertSame( $name, Applications::get( $id )['name'] );
	}

	public function test_html_in_message_is_stored_as_plain_text(): void {
		$this->submit( array( 'message' => '<b>Hi</b><script>alert(1)</script> there' ) );
		$stored = Applications::list( null, 1 )[0]['message'];
		$this->assertStringNotContainsString( '<', $stored );
		$this->assertStringNotContainsString( 'script', $stored );
		$this->assertStringContainsString( 'Hi', $stored );
		$this->assertStringContainsString( 'there', $stored );
	}

	public function test_logged_in_customer_applies_as_a_new_applicant_and_keeps_their_account(): void {
		Settings::set_trade_roles( array( 'dealer' ) );
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'ann@example.com',
				'role'       => 'customer',
			)
		);

		$before = get_userdata( $user_id );

		$meta = get_user_meta( $user_id );
		wp_set_current_user( $user_id );

		$location = $this->submit();
		$this->assertStringContainsString( 'perfda=thanks', $location );
		$this->assertSame( 1, Applications::total() );
		$this->assertSame( 'ann@example.com', Applications::list( 'pending', 1 )[0]['email'] );

		$after = get_userdata( $user_id );
		$this->assertSame( $before->roles, $after->roles );
		$this->assertSame( $meta, get_user_meta( $user_id ) );
		wp_set_current_user( 0 );
	}

	/**
	 * A token with a wrong signature, as a bot would send.
	 */
	private function forged_token(): string {
		return ( time() - 10 ) . '.' . str_repeat( 'a', 64 );
	}

	public function test_bad_token_is_refused_with_the_wait_message_and_stores_nothing(): void {
		$young = time() - 1;
		$token = $young . '.' . hash_hmac( 'sha256', "perfda|{$young}", Settings::form_key() );
		foreach ( array( $this->forged_token(), $token ) as $bad ) {
			$location = $this->submit( array( 'perfda_t' => $bad ) );
			$this->assertStringContainsString( 'perfda_r=', $location );
			$this->assertSame( self::WAIT, $this->result( $location )['message'] );
		}
		$this->assertSame( 0, Applications::total() );
	}

	public function test_sixth_submission_from_one_address_gets_the_bad_token_message_and_stores_nothing(): void {
		$bad = $this->result( $this->submit( array( 'perfda_t' => $this->forged_token() ) ) )['message'];
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertStringContainsString( 'perfda=thanks', $this->submit( array( 'email' => "applicant{$i}@example.com" ) ) );
		}
		$location = $this->submit( array( 'email' => 'applicant6@example.com' ) );
		$this->assertStringContainsString( 'perfda_r=', $location );
		$this->assertSame( self::WAIT, $this->result( $location )['message'] );
		$this->assertSame( $bad, $this->result( $location )['message'], 'Same message as a bad token.' );
		$this->assertSame( 5, Applications::total() );
	}

	public function test_fourth_submission_for_one_email_from_a_new_address_gets_the_bad_token_message_and_stores_nothing(): void {
		$bad = $this->result( $this->submit( array( 'perfda_t' => $this->forged_token() ) ) )['message'];
		$this->assertStringContainsString( 'perfda=thanks', $this->submit() );
		for ( $i = 2; $i <= 3; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $i;
			$this->assertStringContainsString( 'perfda=thanks', $this->submit(), 'A duplicate still gets thanks, and still counts.' );
		}
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$location               = $this->submit();
		$this->assertStringNotContainsString( 'perfda=thanks', $location );
		$this->assertSame( self::WAIT, $this->result( $location )['message'] );
		$this->assertSame( $bad, $this->result( $location )['message'], 'Same message as a bad token.' );
		$this->assertSame( 1, Applications::total() );
	}

	public function test_filled_honeypot_gets_the_thanks_redirect_and_sends_no_mail(): void {
		$sent = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$sent ) {
				++$sent;
				return true;
			}
		);
		$location = $this->submit( array( 'website' => 'http://spam.test' ) );
		$this->assertStringContainsString( 'perfda=thanks', $location );
		$this->assertStringNotContainsString( 'perfda_r', $location );
		$this->assertSame( 0, Applications::total() );
		$this->assertSame( 0, $sent );
	}
}
