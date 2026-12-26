<?php
/**
 * Submission: the form's POST handler (SPEC §9, F1).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests seed our own table.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use Performant\DealerApplications\Submission;
use WP_UnitTestCase;

/**
 * Covers Submission.
 */
class SubmissionTest extends WP_UnitTestCase {

	private const ADDR = '203.0.113.9';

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
}
