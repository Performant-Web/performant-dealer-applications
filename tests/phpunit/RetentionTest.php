<?php
/**
 * Retention: old declined applications go, 100 a batch, resumable; nothing else is touched (SPEC F6, §10).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Retention;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- tests seed and count our own table.

/**
 * Covers Retention and Applications::delete_declined_before().
 */
class RetentionTest extends WP_UnitTestCase {

	/**
	 * The frozen clock: 2026-06-01 12:00:00 UTC.
	 */
	private const NOW = 1780315200;

	/**
	 * DELETE statements sent to our table during a test.
	 *
	 * @var string[]
	 */
	private array $deletes = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		delete_option( EventLog::OPTION );
		delete_transient( Retention::LOCK );
		wp_unschedule_hook( Retention::HOOK );
		Settings::set_retention_days( 90 );
		$this->set_seam( 'now', self::NOW );
		add_filter( 'query', array( $this, 'record_delete' ) );
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'record_delete' ) );
		$this->set_seam( 'now', null );
		$this->set_seam( 'time_limit', 20 );
		EventLog::flush();
		delete_option( EventLog::OPTION );
		parent::tear_down();
	}

	public function record_delete( string $query ): string {
		if ( str_starts_with( $query, 'DELETE' ) && str_contains( $query, Lifecycle::table_name() ) ) {
			$this->deletes[] = $query;
		}
		return $query;
	}

	public function test_runs_delete_only_declined_rows_older_than_the_setting_in_batches_of_100(): void {
		$this->seed( 5000, 'declined', 400, 91 );
		$this->seed( 10, 'declined', 400, 89 );
		$this->seed( 10, 'pending', 400, null );
		$this->seed( 10, 'approved', 400, 400 );

		$runs = 0;
		do {
			Retention::run();
			++$runs;
			$left = $this->rows( 'declined' );
		} while ( $left > 10 && $runs < 10 );

		$this->assertSame( 10, $this->rows( 'declined' ) );
		$this->assertSame( 10, $this->rows( 'pending' ) );
		$this->assertSame( 10, $this->rows( 'approved' ) );
		$this->assertGreaterThanOrEqual( 50, count( $this->deletes ) );
		foreach ( $this->deletes as $query ) {
			$this->assertStringEndsWith( 'LIMIT 100', $query );
		}
	}

	public function test_a_run_stopped_by_the_time_limit_runs_one_batch_and_resumes_in_a_minute(): void {
		$this->seed( 150, 'declined', 400, 91 );
		$this->set_seam( 'time_limit', 0 );

		Retention::run();

		$this->assertCount( 1, $this->deletes );
		$events = $this->retention_events();
		$this->assertCount( 1, $events );
		$this->assertFalse( $events[0][1]['schedule'] );
		$this->assertEqualsWithDelta( time() + 60, $events[0][0], 5 );
		$this->assertSame( 50, $this->rows( 'declined' ) );
	}

	public function test_a_run_that_finishes_schedules_nothing(): void {
		$this->seed( 30, 'declined', 400, 91 );

		Retention::run();
		$this->assertSame( 0, $this->rows( 'declined' ) );
		$this->assertSame( array(), $this->retention_events() );
	}

	public function test_retention_zero_deletes_nothing(): void {
		$this->seed( 5, 'declined', 400, 300 );
		Settings::set_retention_days( 0 );

		Retention::run();
		$this->assertSame( 5, $this->rows( 'declined' ) );
		$this->assertSame( array(), $this->deletes );
	}

	public function test_a_run_with_the_lock_set_deletes_nothing(): void {
		$this->seed( 5, 'declined', 400, 91 );
		set_transient( Retention::LOCK, 1, 300 );

		Retention::run();
		$this->assertSame( 5, $this->rows( 'declined' ) );
	}

	public function test_a_run_releases_the_lock(): void {
		Retention::run();

		$this->assertFalse( get_transient( Retention::LOCK ) );
	}

	public function test_a_run_that_deletes_logs_the_count_and_one_that_does_not_logs_nothing(): void {
		Retention::run();
		EventLog::flush();
		$this->assertSame( array(), EventLog::all() );

		$this->seed( 7, 'declined', 400, 91 );
		Retention::run();
		EventLog::flush();

		$entries = EventLog::all();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'retention', $entries[0][1] );
		$this->assertSame( array( 'deleted' => 7 ), $entries[0][2] );
	}

	public function test_a_declined_row_without_a_decision_date_is_kept(): void {
		$this->seed( 3, 'declined', 400, null );

		Retention::run();
		$this->assertSame( 3, $this->rows( 'declined' ) );
	}

	/**
	 * Insert $n rows, in chunks of one multi-row INSERT each.
	 *
	 * @param int      $n            Rows.
	 * @param string   $status       Status.
	 * @param int      $created_days Days before the frozen now.
	 * @param int|null $decided_days Days before the frozen now, or null for no decision date.
	 */
	private function seed( int $n, string $status, int $created_days, ?int $decided_days ): void {
		global $wpdb;
		$created = gmdate( 'Y-m-d H:i:s', self::NOW - $created_days * DAY_IN_SECONDS );
		$decided = null === $decided_days ? null : gmdate( 'Y-m-d H:i:s', self::NOW - $decided_days * DAY_IN_SECONDS );
		$table   = Lifecycle::table_name();
		foreach ( array_chunk( range( 1, $n ), 1000 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $i ) {
				$row      = $wpdb->prepare( '(%s, %s, %s, %s', $status, "Name {$i}", "a{$i}@example.com", $created );
				$values[] = $row . ( null === $decided ? ', NULL)' : $wpdb->prepare( ', %s)', $decided ) );
			}
			$wpdb->query( "INSERT INTO {$table} (status, name, email, created_at, decided_at) VALUES " . implode( ',', $values ) );
		}
	}

	private function rows( string $status ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', Lifecycle::table_name(), $status ) );
	}

	private function retention_events(): array {
		$found = array();
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks[ Retention::HOOK ] ?? array() as $event ) {
				$found[] = array( $timestamp, $event );
			}
		}
		return $found;
	}

	/**
	 * Set one of Retention's protected test seams.
	 *
	 * @param string   $name  now or time_limit.
	 * @param int|null $value The value.
	 */
	private function set_seam( string $name, ?int $value ): void {
		\Closure::bind(
			static function () use ( $name, $value ) {
				Retention::${$name} = $value;
			},
			null,
			Retention::class
		)();
	}
}
