<?php
/**
 * Retention: the daily batch that deletes old declined applications (SPEC §9, F6, §10).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Deletes declined applications decided more than the retention setting ago, 100 rows a batch,
 * for at most 20 seconds a run; a run stopped by the time limit schedules the next one a minute
 * later. Pending and approved rows are never touched (F6).
 */
final class Retention {

	public const HOOK = 'perfda_retention';

	public const LOCK = 'perfda_retention_lock';

	public const BATCH = 100;

	public const RESUME_DELAY = 60;

	/**
	 * Frozen Unix time; tests set it to freeze the clock. Null means the real time.
	 *
	 * @var int|null
	 */
	protected static ?int $now = null;

	/**
	 * Seconds a run may spend deleting (SPEC §10). Tests lower it.
	 *
	 * @var int
	 */
	protected static int $time_limit = 20;

	/**
	 * The cron callback: one run, unless retention is off or another run holds the lock.
	 */
	public static function run(): void {
		$days = Settings::retention_days();
		if ( 0 === $days || false !== get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		$deleted = self::delete_batches( gmdate( 'Y-m-d H:i:s', self::now() - $days * DAY_IN_SECONDS ) );
		delete_transient( self::LOCK );
		if ( $deleted > 0 ) {
			EventLog::add( 'retention', array( 'deleted' => $deleted ) );
		}
	}

	/**
	 * The current Unix time: the one clock retention uses.
	 */
	public static function now(): int {
		return self::$now ?? time();
	}

	/**
	 * Delete full batches until one comes back short or the time limit passes; then resume later.
	 *
	 * @param string $cutoff_utc Rows decided before this UTC time go.
	 * @return int Rows deleted.
	 */
	private static function delete_batches( string $cutoff_utc ): int {
		$started = microtime( true );
		$total   = 0;
		do {
			$deleted = Applications::delete_declined_before( $cutoff_utc, self::BATCH );
			$total  += $deleted;
			if ( $deleted < self::BATCH ) {
				return $total;
			}
		} while ( microtime( true ) - $started < self::$time_limit );
		// Stopped by time with rows probably left: carry on in a minute (SPEC §10, resumable).
		wp_schedule_single_event( time() + self::RESUME_DELAY, self::HOOK );
		return $total;
	}
}
