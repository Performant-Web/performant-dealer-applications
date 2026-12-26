<?php
/**
 * EventLog: ids and counts only, capped and pruned (CORE C6, SPEC §9).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers EventLog and what Mailer writes to it.
 */
class EventLogTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		delete_option( EventLog::OPTION );
		Settings::set_owner_email( 'owner@example.com' );
	}

	public function tear_down(): void {
		EventLog::flush();
		delete_option( EventLog::OPTION );
		remove_all_filters( 'pre_wp_mail' );
		parent::tear_down();
	}

	public function test_a_sent_and_a_failed_email_each_add_one_entry_without_personal_data(): void {
		$id = Applications::insert(
			array(
				'name'  => 'Ann Lee',
				'email' => 'ann@example.com',
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		do_action( 'perfda_application_created', $id );
		remove_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'pre_wp_mail', '__return_false' );
		do_action( 'perfda_after_decline', $id, '' );
		EventLog::flush();

		$entries = EventLog::all();
		$this->assertCount( 2, $entries );
		$this->assertSame( 'mail_sent', $entries[0][1] );
		$this->assertSame( 'mail_failed', $entries[1][1] );
		$this->assertSame(
			array(
				'id'   => $id,
				'kind' => 'owner',
			),
			$entries[0][2]
		);
		$this->assertSame(
			array(
				'id'   => $id,
				'kind' => 'declined',
			),
			$entries[1][2]
		);
		$this->assertStringNotContainsString( 'example.com', (string) wp_json_encode( $entries ) );
		$this->assertStringNotContainsString( 'Ann', (string) wp_json_encode( $entries ) );
	}

	public function test_205_entries_keep_the_newest_200_by_time_then_insertion_order(): void {
		$base = time() - 1000;
		foreach ( range( 1, 205 ) as $n ) {
			// Times go up by one, except that the last entry is the oldest of all.
			EventLog::add( 'test', array( 'n' => $n ), 205 === $n ? $base - 10 : $base + $n );
		}
		EventLog::flush();

		$entries = EventLog::all();
		$this->assertCount( 200, $entries );
		$this->assertSame( 5, $entries[0][2]['n'] );
		$this->assertSame( 204, $entries[199][2]['n'] );
		$this->assertNotContains( 205, array_column( array_column( $entries, 2 ), 'n' ) );
	}

	public function test_equal_times_keep_insertion_order(): void {
		$time = time() - 10;
		foreach ( range( 1, 202 ) as $n ) {
			EventLog::add( 'test', array( 'n' => $n ), $time );
		}
		EventLog::flush();
		$entries = EventLog::all();
		$this->assertSame( 3, $entries[0][2]['n'] );
		$this->assertSame( 202, $entries[199][2]['n'] );
	}

	public function test_entries_older_than_30_days_are_pruned_on_write(): void {
		// An hour either side of the 30-day line, so a window of 29 or 31 days changes the result.
		EventLog::add( 'old', array(), time() - 30 * DAY_IN_SECONDS - HOUR_IN_SECONDS );
		EventLog::add( 'kept', array(), time() - 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		EventLog::add( 'new', array(), time() - 29 * DAY_IN_SECONDS );
		EventLog::flush();
		$this->assertSame( array( 'kept', 'new' ), array_column( EventLog::all(), 1 ) );
	}

	public function test_a_request_that_logs_nothing_runs_no_query_on_the_log(): void {
		global $wpdb;
		wp_cache_flush();
		$before = $wpdb->num_queries;
		EventLog::flush();
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
