<?php
/**
 * Applications: the table, the status rules, the row cap (SPEC §9, F3).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests seed our own table.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers the Applications class.
 */
class ApplicationsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
	}

	/**
	 * Insert a row with the given extra fields.
	 *
	 * @param array $fields Fields.
	 */
	private function make( array $fields = array() ): int {
		return Applications::insert(
			$fields + array(
				'name'  => 'Ann',
				'email' => 'ann@example.com',
			)
		);
	}

	/**
	 * Seed rows directly, with chosen statuses and times.
	 *
	 * @param int    $count  Rows.
	 * @param string $status Status.
	 * @param string $time   created_at.
	 */
	private function seed( int $count, string $status = 'pending', string $time = '2026-01-01 00:00:00' ): void {
		global $wpdb;
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s)', $status, "n$i@example.com", $time );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (status, email, created_at) VALUES ', Lifecycle::table_name() ) . implode( ',', $values ) );
	}

	public function test_insert_then_get_returns_pending_row(): void {
		$id  = $this->make();
		$row = Applications::get( $id );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( $id, $row['id'] );
		$this->assertNull( $row['user_id'] );
		$this->assertNotEmpty( $row['created_at'] );
		$this->assertNull( Applications::get( $id + 999 ) );
	}

	public function test_list_paginates_newest_first(): void {
		$this->seed( 25, 'pending', '2026-01-01 00:00:00' );
		$this->seed( 1, 'pending', '2026-02-01 00:00:00' );
		$page1 = Applications::list( null, 1 );
		$page2 = Applications::list( null, 2 );
		$this->assertCount( 20, $page1 );
		$this->assertCount( 6, $page2 );
		$this->assertSame( '2026-02-01 00:00:00', $page1[0]['created_at'] );
		$this->assertGreaterThan( $page1[2]['id'], $page1[1]['id'] );
	}

	public function test_list_filters_by_status_and_counts_match(): void {
		$this->seed( 3, 'pending' );
		$this->seed( 2, 'declined' );
		$this->seed( 1, 'approved' );
		$this->assertCount( 2, Applications::list( 'declined', 1 ) );
		$this->assertSame(
			array(
				'all'      => 6,
				'pending'  => 3,
				'approved' => 1,
				'declined' => 2,
			),
			Applications::counts()
		);
		$this->assertSame( 6, Applications::total() );
	}

	public function test_decide_only_once(): void {
		$id = $this->make();
		$this->assertTrue( Applications::decide( $id, 'approved', 5 ) );
		$this->assertFalse( Applications::decide( $id, 'approved', 5 ) );
		$row = Applications::get( $id );
		$this->assertSame( 'approved', $row['status'] );
		$this->assertSame( 5, $row['user_id'] );
		$this->assertNotEmpty( $row['decided_at'] );
		$this->assertFalse( Applications::decide( $id, 'declined' ) );
		$this->assertSame( 'approved', Applications::get( $id )['status'] );
	}

	public function test_decide_refuses_other_status(): void {
		$id = $this->make();
		$this->assertFalse( Applications::decide( $id, 'deleted' ) );
		$this->assertFalse( Applications::decide( $id, 'pending' ) );
		$this->assertSame( 'pending', Applications::get( $id )['status'] );
	}

	public function test_decline_without_user_keeps_null(): void {
		$id = $this->make();
		$this->assertTrue( Applications::decide( $id, 'declined' ) );
		$this->assertNull( Applications::get( $id )['user_id'] );
	}

	public function test_revert_to_pending_only_from_approved(): void {
		$id = $this->make();
		$this->assertFalse( Applications::revert_to_pending( $id ) );
		Applications::decide( $id, 'approved', 7 );
		$this->assertTrue( Applications::revert_to_pending( $id ) );
		$row = Applications::get( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertNull( $row['decided_at'] );
		$this->assertNull( $row['user_id'] );
	}

	public function test_has_pending_for_email_is_case_insensitive(): void {
		$id = $this->make( array( 'email' => 'a@example.com' ) );
		$this->assertTrue( Applications::has_pending_for_email( 'A@Example.com' ) );
		Applications::decide( $id, 'declined' );
		$this->assertFalse( Applications::has_pending_for_email( 'A@Example.com' ) );
	}

	public function test_find_by_email_returns_all_by_id(): void {
		$a = $this->make( array( 'email' => 'a@example.com' ) );
		$b = $this->make( array( 'email' => 'a@example.com' ) );
		$this->make( array( 'email' => 'b@example.com' ) );
		$this->assertSame( array( $a, $b ), array_column( Applications::find_by_email( 'A@example.com' ), 'id' ) );
	}

	public function test_find_by_email_pages_by_id(): void {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->make( array( 'email' => 'a@example.com' ) );
		}
		$this->assertSame( array_slice( $ids, 0, 2 ), array_column( Applications::find_by_email( 'a@example.com', 1, 2 ), 'id' ) );
		$this->assertSame( array_slice( $ids, 4, 1 ), array_column( Applications::find_by_email( 'a@example.com', 3, 2 ), 'id' ) );
	}

	public function test_delete_by_email_deletes_up_to_the_limit_of_that_email_only(): void {
		$this->make( array( 'email' => 'a@example.com' ) );
		$this->make( array( 'email' => 'a@example.com' ) );
		$this->make( array( 'email' => 'a@example.com' ) );
		$this->make( array( 'email' => 'b@example.com' ) );
		$this->assertSame( 2, Applications::delete_by_email( 'A@example.com', 2 ) );
		$this->assertSame( 1, Applications::delete_by_email( 'a@example.com', 2 ) );
		$this->assertSame( 0, Applications::delete_by_email( 'a@example.com', 2 ) );
		$this->assertCount( 1, Applications::find_by_email( 'b@example.com' ) );
	}

	public function test_mail_status_and_delete(): void {
		$id = $this->make();
		Applications::set_mail_status( $id, 'failed' );
		$this->assertSame( 'failed', Applications::get( $id )['mail_status'] );
		Applications::set_mail_status( $id, 'bogus' );
		$this->assertSame( 'failed', Applications::get( $id )['mail_status'] );
		$this->assertTrue( Applications::delete( $id ) );
		$this->assertFalse( Applications::delete( $id ) );
	}

	public function test_is_full_at_cap(): void {
		$this->seed( Applications::CAP - 1 );
		$this->assertFalse( Applications::is_full() );
		$this->seed( 1 );
		$this->assertTrue( Applications::is_full() );
	}

	public function test_list_and_counts_use_two_queries(): void {
		$this->seed( 1000 );
		$before = get_num_queries();
		Applications::list( null, 1 );
		Applications::counts();
		$this->assertSame( 2, get_num_queries() - $before );
	}

	public function test_insert_without_answers_stores_null_and_reads_as_empty(): void {
		global $wpdb;
		$id = $this->make();

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT extra FROM %i WHERE id = %d', Lifecycle::table_name(), $id ) ) );
		$this->assertSame( array(), Applications::get( $id )['extra'] );
	}

	public function test_invalid_json_in_extra_reads_as_empty_without_warnings(): void {
		global $wpdb;
		$id = $this->make();
		$wpdb->update( Lifecycle::table_name(), array( 'extra' => '{not json' ), array( 'id' => $id ) );

		$this->assertSame( array(), Applications::get( $id )['extra'] );
		$this->assertSame( array(), Applications::find_by_email( 'ann@example.com' )[0]['extra'] );
	}

	public function test_missing_table_gives_empty_values_without_warnings(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', Lifecycle::table_name() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table_name() ) );

		$this->assertSame( 0, Applications::insert( array( 'email' => 'a@example.com' ) ) );
		$this->assertNull( Applications::get( 1 ) );
		$this->assertFalse( Applications::has_pending_for_email( 'a@example.com' ) );
		$this->assertSame( array(), Applications::find_by_email( 'a@example.com' ) );
		$this->assertSame( 0, Applications::delete_by_email( 'a@example.com' ) );
		$this->assertSame( array(), Applications::list( null, 1 ) );
		$this->assertSame( 0, Applications::counts()['all'] );
		$this->assertSame( 0, Applications::total() );
		$this->assertFalse( Applications::is_full() );
		$this->assertFalse( Applications::delete( 1 ) );
		$this->assertFalse( Applications::decide( 1, 'approved' ) );
		$this->assertFalse( Applications::revert_to_pending( 1 ) );
		Applications::set_mail_status( 1, 'sent' );
	}

	public function test_batch_after_returns_rows_after_id_in_order_by_status(): void {
		$this->seed( 3, 'pending' );
		$this->seed( 2, 'declined' );
		$all = Applications::batch_after( null, 0, 10 );
		$this->assertCount( 5, $all );
		$ids = array_column( $all, 'id' );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
		$this->assertSame( array_slice( $ids, 2, 2 ), array_column( Applications::batch_after( null, $ids[1], 2 ), 'id' ) );
		$declined = Applications::batch_after( 'declined', $ids[0], 10 );
		$this->assertSame( array( $ids[3], $ids[4] ), array_column( $declined, 'id' ) );
	}
}
