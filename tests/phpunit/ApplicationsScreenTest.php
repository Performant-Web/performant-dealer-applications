<?php
/**
 * Admin\ApplicationsScreen: the list, the empty state, the cap notice and delete (SPEC §9, F3, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.Security -- tests seed our own table and fake requests.

use Performant\DealerApplications\Admin\ApplicationsScreen;
use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers ApplicationsScreen and ApplicationsTable.
 */
class ApplicationsScreenTest extends WP_UnitTestCase {

	/**
	 * Whether this test added the customer role, so tear_down removes it again.
	 *
	 * @var bool
	 */
	private bool $added_customer_role = false;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location );
			}
		);
		add_filter( 'wp_die_handler', static fn() => array( self::class, 'die_handler' ) );
		set_current_screen( 'woocommerce_page_perfda-applications' );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		delete_option( Settings::TRADE_ROLES );
		if ( get_role( 'wholesale_b' ) ) {
			remove_role( 'wholesale_b' );
		}
		if ( $this->added_customer_role ) {
			remove_role( 'customer' );
			$this->added_customer_role = false;
		}
		parent::tear_down();
	}

	/**
	 * Throw instead of dying, with the status code.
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
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		// WooCommerce's own role caps are absent when it is not active in the test site.
		if ( in_array( $role, array( 'shop_manager', 'administrator' ), true ) ) {
			wp_get_current_user()->add_cap( 'manage_woocommerce' );
		}
	}

	private function seed( int $n, string $status = 'pending', string $message = 'Hello' ): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$values[] = $wpdb->prepare(
				'(%s, %s, %s, %s, %s, %s, %s)',
				"Dealer $i",
				"Company $i",
				"d$i@example.com",
				"555-$i",
				$message,
				$status,
				gmdate( 'Y-m-d H:i:s', 1700000000 + $i * 60 )
			);
		}
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . Lifecycle::table_name() . ' (name, company, email, phone, message, status, created_at) VALUES ' . implode( ',', $chunk ) );
		}
	}

	private function render(): string {
		ob_start();
		try {
			ApplicationsScreen::render();
			return (string) ob_get_clean();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
	}

	public function test_manager_sees_20_of_25_newest_first(): void {
		$this->seed( 25 );
		$this->as_role( 'shop_manager' );
		$html = $this->render();
		$this->assertSame( 20, substr_count( $html, 'name="ids[]"' ) );
		$this->assertLessThan( strpos( $html, 'Dealer 24<' ), strpos( $html, 'Dealer 25<' ) );
		$this->assertStringNotContainsString( 'Dealer 5<', $html );
		foreach ( array( 'Dealer 25', 'Company 25', 'mailto:d25@example.com', '555-25', 'Hello' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringContainsString( 'November', $html );
	}

	public function test_status_filter(): void {
		$this->seed( 3, 'pending' );
		$this->seed( 2, 'declined' );
		$this->as_role( 'shop_manager' );
		$_GET['status'] = 'pending';
		$this->assertSame( 3, substr_count( $this->render(), 'name="ids[]"' ) );
	}

	public function test_subscriber_is_refused(): void {
		$this->as_role( 'subscriber' );
		$this->expectExceptionMessage( 'die:403' );
		$this->render();
	}

	public function test_empty_state(): void {
		$this->as_role( 'shop_manager' );
		$this->assertStringContainsString( 'No applications yet. Put the form on a page with the Dealer application block.', $this->render() );
		$_GET['status'] = 'declined';
		$this->assertStringContainsString( 'No applications with this status.', $this->render() );
	}

	public function test_cap_notice_only_on_this_screen(): void {
		$this->seed( 10000, 'declined' );
		$this->as_role( 'administrator' );
		$this->assertStringContainsString( sprintf( 'You have %s applications, so the form is closed.', number_format_i18n( Applications::CAP ) ), $this->render() );
		ApplicationsScreen::register(); // The hooks the plugin adds in the admin; the test case restores them.
		foreach ( array( 'admin_notices', 'all_admin_notices' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'];
					$this->assertFalse(
						is_array( $fn ) && is_string( $fn[0] ) && str_contains( $fn[0], 'Performant\\DealerApplications\\Admin\\Applications' ),
						"No callback of ours on $hook."
					);
				}
			}
		}
	}

	/**
	 * Post a bulk action as WP_List_Table does, and return the redirect or '' when it returned.
	 *
	 * @param array<string,string> $post Extra $_POST keys.
	 */
	private function bulk( array $post ): string {
		$_POST = $post;
		try {
			ApplicationsScreen::handle_bulk();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * The ids in the table.
	 *
	 * @return int[] Ids, oldest first.
	 */
	private function ids(): array {
		return array_reverse( array_map( static fn( $r ) => (int) $r['id'], Applications::list( null, 1, 100 ) ) );
	}

	public function test_bulk_delete_removes_posted_ids_only(): void {
		$this->seed( 3 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$out = $this->bulk(
			array(
				'action'   => 'delete',
				'action2'  => '-1',
				'ids'      => array( (string) $ids[0], (string) $ids[1] ),
				'_wpnonce' => wp_create_nonce( 'bulk-applications' ),
			)
		);
		$this->assertStringContainsString( 'perfda_gone=2', $out );
		$this->assertNull( Applications::get( $ids[0] ) );
		$this->assertNull( Applications::get( $ids[1] ) );
		$this->assertNotNull( Applications::get( $ids[2] ) );
	}

	public function test_bulk_delete_from_bottom_selector(): void {
		$this->seed( 1 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$out = $this->bulk(
			array(
				'action'   => '-1',
				'action2'  => 'delete',
				'ids'      => array( (string) $ids[0] ),
				'_wpnonce' => wp_create_nonce( 'bulk-applications' ),
			)
		);
		$this->assertStringContainsString( 'perfda_gone=1', $out );
		$this->assertNull( Applications::get( $ids[0] ) );
	}

	public function test_bulk_delete_without_nonce_is_refused(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$this->assertSame(
			'die:403',
			$this->bulk(
				array(
					'action' => 'delete',
					'ids'    => array_map( 'strval', $ids ),
				)
			)
		);
		$this->assertSame( $ids, $this->ids() );
	}

	public function test_bulk_delete_by_subscriber_is_refused(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'subscriber' );
		$this->assertSame(
			'die:403',
			$this->bulk(
				array(
					'action'   => 'delete',
					'ids'      => array_map( 'strval', $ids ),
					'_wpnonce' => wp_create_nonce( 'bulk-applications' ),
				)
			)
		);
		$this->assertSame( $ids, $this->ids() );
	}

	/**
	 * A refused bulk decline must return 403, decline nothing, send no email and fire no decline hook.
	 *
	 * @param array<string,string> $post Extra $_POST keys.
	 * @param int[]                $ids  Ids that must stay pending.
	 */
	private function assert_bulk_decline_refused( array $post, array $ids ): void {
		$mails = 0;
		$count = static function () use ( &$mails ) {
			++$mails;
			return true;
		};
		$hook  = 'perfda_after_decline';
		$fired = did_action( $hook );
		add_filter( 'pre_wp_mail', $count );
		try {
			$out = $this->bulk( $post );
		} finally {
			remove_filter( 'pre_wp_mail', $count );
		}
		$this->assertSame( 'die:403', $out );
		$this->assertSame( $fired, did_action( $hook ) );
		$this->assertSame( 0, $mails );
		foreach ( $ids as $id ) {
			$row = Applications::get( $id );
			$this->assertSame( 'pending', $row['status'] );
			$this->assertNull( $row['decided_at'] );
		}
	}

	public function test_bulk_decline_without_nonce_is_refused(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$this->assert_bulk_decline_refused(
			array(
				'action' => 'decline',
				'ids'    => array_map( 'strval', $ids ),
			),
			$ids
		);
	}

	public function test_bulk_decline_by_subscriber_is_refused(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'subscriber' );
		$this->assert_bulk_decline_refused(
			array(
				'action'   => 'decline',
				'ids'      => array_map( 'strval', $ids ),
				'_wpnonce' => wp_create_nonce( 'bulk-applications' ),
			),
			$ids
		);
	}

	public function test_bulk_decline_from_bottom_selector_without_nonce_is_refused(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$this->assert_bulk_decline_refused(
			array(
				'action'  => '-1',
				'action2' => 'decline',
				'ids'     => array_map( 'strval', $ids ),
			),
			$ids
		);
	}

	public function test_bulk_unknown_action_does_nothing(): void {
		$this->seed( 2 );
		$ids = $this->ids();
		$this->as_role( 'shop_manager' );
		$this->assertSame(
			'',
			$this->bulk(
				array(
					'action'   => 'approve',
					'ids'      => array_map( 'strval', $ids ),
					'_wpnonce' => wp_create_nonce( 'bulk-applications' ),
				)
			)
		);
		$this->assertSame( $ids, $this->ids() );
	}

	public function test_delete_needs_nonce_and_capability(): void {
		$this->seed( 1 );
		$id = (int) Applications::list( null, 1 )[0]['id'];
		$this->as_role( 'shop_manager' );
		$_REQUEST = array( 'id' => (string) $id );
		try {
			ApplicationsScreen::handle_delete();
			$this->fail( 'no die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'die:403', $e->getMessage() );
		}
		$this->assertNotNull( Applications::get( $id ) );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perfda_delete' );
		$this->as_role( 'subscriber' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perfda_delete' );
		try {
			ApplicationsScreen::handle_delete();
			$this->fail( 'no die' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'die:403', $e->getMessage() );
		}
		$this->assertNotNull( Applications::get( $id ) );

		$this->as_role( 'shop_manager' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perfda_delete' );
		try {
			ApplicationsScreen::handle_delete();
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'perfda_gone=1', $e->getMessage() );
		}
		$this->assertNull( Applications::get( $id ) );
	}

	public function test_message_is_escaped(): void {
		$this->seed( 1, 'pending', '<script>alert(1)</script>' );
		$this->as_role( 'shop_manager' );
		$html = $this->render();
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	public function test_pending_row_note_label_says_sent_with_decline(): void {
		$this->seed( 1 );
		$id = (int) Applications::list( null, 1 )[0]['id'];
		$this->as_role( 'shop_manager' );
		$html = $this->render();
		$this->assertStringContainsString(
			'<label for="perfda-note-' . $id . '">Message to the applicant (optional, sent with Decline)</label>',
			$html
		);
		$this->assertStringContainsString( '<textarea id="perfda-note-' . $id . '"', $html );
	}

	public function test_1000_rows_run_at_most_5_queries(): void {
		$this->seed( 1000 );
		$this->as_role( 'shop_manager' );
		$ours  = 0;
		$count = static function ( $sql ) use ( &$ours ) {
			if ( str_contains( $sql, Lifecycle::table_name() ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$this->render();
		remove_filter( 'query', $count );
		$this->assertLessThanOrEqual( 5, $ours );
		$this->assertGreaterThan( 0, $ours );
	}

	public function test_every_field_of_a_hostile_application_is_escaped_in_the_list(): void {
		Applications::insert( Hostile::fields() );
		$this->as_role( 'shop_manager' );
		$html = $this->render();
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '"><img', $html );
		$this->assertGreaterThanOrEqual( 4, substr_count( $html, '&lt;script&gt;alert(1)&lt;/script&gt;' ) );
		$this->assertStringContainsString( 'o&#039;neil+x@example.com', $html );
		$this->assertStringNotContainsString( "o'neil", $html );
	}

	/**
	 * SPEC §8 F3: Approve preselects the first trade role, in the order the settings store them.
	 */
	public function test_approve_role_select_starts_with_the_first_trade_role(): void {
		if ( ! get_role( 'customer' ) ) {
			add_role( 'customer', 'Customer', array( 'read' => true ) );
			$this->added_customer_role = true;
		}
		add_role( 'wholesale_b', 'Wholesale B', array( 'read' => true ) );
		Settings::set_trade_roles( array( 'wholesale_b', 'customer' ) );
		$this->seed( 1 );
		$this->as_role( 'shop_manager' );
		$html = $this->render();

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		$xpath   = new \DOMXPath( $dom );
		$options = $xpath->query( '//select[@name="perfda_role"]/option' );
		$this->assertNotFalse( $options );
		$this->assertGreaterThanOrEqual( 2, $options->length );
		$this->assertSame( 'wholesale_b', $options->item( 0 )->getAttribute( 'value' ) );
		$this->assertSame( 'customer', $options->item( 1 )->getAttribute( 'value' ) );
		$this->assertSame( 0, $xpath->query( '//select[@name="perfda_role"]/option[@selected]' )->length );
	}

	public function test_export_button_carries_status_and_nonce(): void {
		$this->seed( 1 );
		$this->as_role( 'shop_manager' );
		$_GET['status'] = 'pending';
		$html           = html_entity_decode( $this->render() );
		$this->assertStringContainsString( 'Export CSV', $html );
		$this->assertSame( 1, preg_match( '/action=perfda_export&status=pending&_wpnonce=(\w+)/', $html, $m ) );
		$this->assertSame( 1, wp_verify_nonce( $m[1], 'perfda_export' ) );
	}
}
