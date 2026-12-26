<?php
/**
 * SpamGuard: honeypot, signed time token, rate limit (SPEC §9, F2).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Settings;
use Performant\DealerApplications\SpamGuard;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the privacy test reads the options table for our transients.

/**
 * Covers SpamGuard.
 */
class SpamGuardTest extends WP_UnitTestCase {

	private const ADDR = '203.0.113.7';

	/**
	 * Outside requests seen.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	public function set_up(): void {
		parent::set_up();
		$this->http_calls = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new \WP_Error( 'blocked', 'no requests' );
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'perfda_form_limits' );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function token( int $age ): string {
		$ts = time() - $age;
		return $ts . '.' . hash_hmac( 'sha256', "perfda|{$ts}", Settings::form_key() );
	}

	private function post( int $age = 60, string $email = 'a@example.com' ): array {
		return array(
			SpamGuard::TOKEN => $this->token( $age ),
			'email'          => $email,
		);
	}

	private function clear_transients(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_perfda\_rl\_%' OR option_name LIKE '\_transient\_timeout\_perfda\_rl\_%'" );
		wp_cache_flush();
	}

	public function test_filled_honeypot_is_silent(): void {
		$post                        = $this->post();
		$post[ SpamGuard::HONEYPOT ] = 'x';
		$this->assertSame( 'silent', SpamGuard::check( $post, self::ADDR ) );
	}

	public function test_token_ages(): void {
		$this->assertSame( 'wait', SpamGuard::check( $this->post( 2 ), self::ADDR ) );
		$this->assertSame( 'wait', SpamGuard::check( $this->post( 86401 ), self::ADDR ) );
		$this->assertSame( 'ok', SpamGuard::check( $this->post( 23 * HOUR_IN_SECONDS ), self::ADDR ) );
		$this->assertSame( 'wait', SpamGuard::check( array( 'email' => 'a@example.com' ), self::ADDR ) );
	}

	public function test_changed_signature_waits(): void {
		$post                     = $this->post();
		$post[ SpamGuard::TOKEN ] = substr( $post[ SpamGuard::TOKEN ], 0, -1 ) . 'x';
		$this->assertSame( 'wait', SpamGuard::check( $post, self::ADDR ) );
	}

	public function test_hidden_fields_make_a_token_that_matures(): void {
		$html = SpamGuard::hidden_fields();
		$this->assertStringContainsString( 'name="website"', $html );
		$this->assertStringContainsString( 'tabindex="-1"', $html );
		preg_match( '/name="perfda_t" value="([^"]+)"/', $html, $m );
		$this->assertSame( 'wait', SpamGuard::check( array( SpamGuard::TOKEN => $m[1] ), self::ADDR ), 'Fresh token is too young.' );
	}

	public function test_sixth_from_one_address_is_refused_then_window_passes(): void {
		$this->clear_transients();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( 'ok', SpamGuard::check( $this->post( 60, "u{$i}@example.com" ), self::ADDR ) );
			SpamGuard::record( self::ADDR, "u{$i}@example.com" );
		}
		$this->assertSame( 'too_many', SpamGuard::check( $this->post( 60, 'u6@example.com' ), self::ADDR ) );

		// The window ends: the stored start is over an hour old (and the transient would have expired).
		$this->clear_transients();
		$this->assertSame( 'ok', SpamGuard::check( $this->post( 60, 'u6@example.com' ), self::ADDR ) );
	}

	public function test_stale_window_start_does_not_count(): void {
		$this->clear_transients();
		SpamGuard::record( self::ADDR, '' );
		$names = $this->transient_names();
		$this->assertCount( 1, $names );
		set_transient( $names[0], array( 99, time() - HOUR_IN_SECONDS - 1 ), HOUR_IN_SECONDS );
		$this->assertSame( 'ok', SpamGuard::check( $this->post(), self::ADDR ) );
	}

	public function test_fourth_for_one_email_is_refused(): void {
		$this->clear_transients();
		for ( $i = 1; $i <= 3; $i++ ) {
			SpamGuard::record( "198.51.100.{$i}", 'Same@Example.com' );
		}
		$this->assertSame( 'too_many', SpamGuard::check( $this->post( 60, 'same@example.com' ), '198.51.100.99' ) );
	}

	public function test_filter_changes_the_limit(): void {
		$this->clear_transients();
		add_filter(
			'perfda_form_limits',
			static function ( $limits ) {
				$limits['per_address'] = 1;
				return $limits;
			}
		);
		$this->assertSame( 'ok', SpamGuard::check( $this->post(), self::ADDR ) );
		SpamGuard::record( self::ADDR, 'a@example.com' );
		$this->assertSame( 'too_many', SpamGuard::check( $this->post(), self::ADDR ) );
	}

	public function test_no_clear_text_and_no_http(): void {
		global $wpdb;
		$this->clear_transients();
		SpamGuard::record( self::ADDR, 'secret.person@example.com' );
		SpamGuard::check( $this->post(), self::ADDR );
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%perfda\_rl\_%'", ARRAY_A );
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$all = $row['option_name'] . $row['option_value'];
			$this->assertStringNotContainsString( self::ADDR, $all );
			$this->assertStringNotContainsString( 'secret.person', $all );
		}
		$this->assertSame( 0, $this->http_calls );
	}

	/**
	 * Names of our rate-limit transients.
	 *
	 * @return string[]
	 */
	private function transient_names(): array {
		global $wpdb;
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_perfda\_rl\_%'" );
		return array_map( static fn( $n ) => substr( $n, strlen( '_transient_' ) ), $names );
	}
}
