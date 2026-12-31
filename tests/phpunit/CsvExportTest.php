<?php
/**
 * Admin\CsvExport: permissions, status filter, formula guard, batches, the success path (SPEC §9, F11).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions, Generic.CodeAnalysis.AssignmentInCondition, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security -- tests seed our own table and fake requests.

use Performant\DealerApplications\Admin\CsvExport;
use Performant\DealerApplications\Applications;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers CsvExport.
 */
class CsvExportTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		add_filter( 'wp_die_handler', static fn() => array( self::class, 'die_handler' ) );
	}

	public function tear_down(): void {
		$_GET = array();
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

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		if ( 'shop_manager' === $role ) {
			wp_get_current_user()->add_cap( 'manage_woocommerce' );
		}
	}

	private function seed( int $n, string $status = 'pending', string $name = 'Dealer' ): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s)', $name, "d$i@example.com", $status, '2026-01-01 00:00:00' );
		}
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . Lifecycle::table_name() . ' (name, email, status, created_at) VALUES ' . implode( ',', $chunk ) );
		}
	}

	/**
	 * Write to memory and return the text.
	 *
	 * @param string|null $status Status.
	 */
	private function export( ?string $status = null ): string {
		$h = fopen( 'php://memory', 'w+' );
		CsvExport::write( $h, $status );
		rewind( $h );
		$text = (string) stream_get_contents( $h );
		fclose( $h );
		return $text;
	}

	/**
	 * Rows of a CSV text without the BOM.
	 *
	 * @param string $text CSV.
	 * @return array<int,array<int,string|null>>
	 */
	private function parse( string $text ): array {
		$h = fopen( 'php://memory', 'w+' );
		fwrite( $h, substr( $text, 3 ) );
		rewind( $h );
		$rows = array();
		while ( false !== ( $r = fgetcsv( $h, 0, ',', '"', '' ) ) ) {
			$rows[] = $r;
		}
		return $rows;
	}

	public function test_handle_refuses_without_nonce_and_for_subscriber(): void {
		$this->seed( 1 );
		$this->as_role( 'shop_manager' );
		ob_start();
		try {
			CsvExport::serve( array() );
			$this->fail( 'no die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'die:403', $e->getMessage() );
		}
		$this->assertSame( '', ob_get_clean() );

		$this->as_role( 'subscriber' );
		$query = array( '_wpnonce' => wp_create_nonce( CsvExport::ACTION ) );
		ob_start();
		try {
			CsvExport::serve( $query );
			$this->fail( 'no die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'die:403', $e->getMessage() );
		}
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_serve_as_shop_manager_writes_the_status_view_and_logs_the_count(): void {
		$this->seed( 2, 'pending' );
		$this->seed( 1, 'approved' );
		$this->as_role( 'shop_manager' );
		$query = array(
			'_wpnonce' => wp_create_nonce( CsvExport::ACTION ),
			'status'   => 'pending',
		);
		delete_option( EventLog::OPTION );

		ob_start();
		$count = $this->serve_without_header_warning( $query );
		$text  = (string) ob_get_clean();

		$this->assertSame( 2, $count );
		$this->assertStringStartsWith( "\xEF\xBB\xBFID,Status,Name", $text );
		$rows = $this->parse( $text );
		$this->assertCount( 3, $rows );
		$this->assertSame( array( 'pending', 'pending' ), array( $rows[1][1], $rows[2][1] ) );

		EventLog::flush();
		$logged = array_values( array_filter( EventLog::all(), static fn( $entry ) => 'csv_export' === $entry[1] ) );
		$this->assertCount( 1, $logged );
		$this->assertSame( array( 'count' => 2 ), $logged[0][2] );
	}

	/**
	 * Run serve(). The test bootstrap has already written output, so header() can only warn
	 * "headers already sent"; that warning is ignored here and every other warning still reaches PHPUnit.
	 *
	 * @param array<string,mixed> $query Query arguments.
	 */
	private function serve_without_header_warning( array $query ): int {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to this call and restored in finally.
		$previous = set_error_handler(
			static function ( int $no, string $message, string $file, int $line ) use ( &$previous ): bool {
				if ( str_contains( $message, 'headers already sent' ) ) {
					return true;
				}
				return null === $previous ? false : (bool) $previous( $no, $message, $file, $line );
			},
			E_WARNING
		);
		try {
			return CsvExport::serve( $query );
		} finally {
			restore_error_handler();
		}
	}

	public function test_status_filter_order_header_and_bom(): void {
		$this->seed( 2, 'pending' );
		$this->seed( 3, 'declined' );
		$text = $this->export( 'declined' );
		$this->assertStringStartsWith( "\xEF\xBB\xBFID,Status,Name", $text );
		$rows = $this->parse( $text );
		$this->assertCount( 4, $rows );
		$ids    = array_map( 'intval', array_column( array_slice( $rows, 1 ), 0 ) );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
		$this->assertCount( 6, $this->parse( $this->export( null ) ) );
	}

	public function test_unknown_status_gives_all_and_empty_gives_header_only(): void {
		$this->assertCount( 1, $this->parse( $this->export() ) );
		$this->seed( 2, 'pending' );
		$this->seed( 1, 'approved' );
		$this->assertCount( 4, $this->parse( $this->export( 'bogus' ) ) );
	}

	public function test_formula_cells_get_a_leading_apostrophe(): void {
		foreach ( array( '=1+1', '+1', '-1', '@sum', "\tx", "\rx" ) as $v ) {
			$this->assertSame( "'" . $v, CsvExport::cell( $v ) );
		}
		$this->assertSame( 'Ann', CsvExport::cell( 'Ann' ) );
		Applications::insert(
			array(
				'name'    => '=HYPERLINK("x")',
				'email'   => 'a@example.com',
				'message' => "a, \"b\"\nc",
			)
		);
		$rows = $this->parse( $this->export() );
		$this->assertSame( '\'=HYPERLINK("x")', $rows[1][2] );
		$this->assertSame( "a, \"b\"\nc", $rows[1][6] );
	}

	public function test_1000_rows_in_batches_with_no_outside_request(): void {
		$this->seed( 1000, 'pending', 'Zoë' );
		$ours = 0;
		$out  = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$ours ) {
				if ( str_contains( $sql, Lifecycle::table_name() ) ) {
					++$ours;
				}
				return $sql;
			}
		);
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$out ) {
				++$out;
				return $pre;
			}
		);
		$h = fopen( 'php://memory', 'w+' );
		$this->assertSame( 1000, CsvExport::write( $h, null ) );
		// 1,000 rows in batches of 200: five full batches, then one empty read that ends the loop.
		$this->assertSame( 6, $ours );
		$this->assertSame( 0, $out );
	}
}
