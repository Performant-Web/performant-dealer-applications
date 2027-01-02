<?php
/**
 * Privacy: the exporter, the eraser and the policy text (SPEC F7, §13).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- tests seed and count our own table.

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\CustomFields;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Privacy;
use Performant\DealerApplications\Settings;
use WP_UnitTestCase;

/**
 * Covers the Privacy class.
 */
class PrivacyTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
		update_option( 'date_format', 'Y-m-d' );
		Settings::set_retention_days( 90 );
	}

	/**
	 * Store an application for an email and give it a status.
	 *
	 * @param string $email  Email.
	 * @param string $status pending, approved or declined.
	 */
	private function make( string $email, string $status = 'pending' ): int {
		$id = Applications::insert(
			array(
				'name'    => 'Ann Smith',
				'company' => 'Ann Ltd',
				'email'   => strtolower( $email ),
				'phone'   => '01234 567890',
				'message' => 'We sell tools.',
			)
		);
		if ( 'pending' !== $status ) {
			Applications::decide( $id, $status );
		}
		return $id;
	}

	/**
	 * Seed rows for an email directly.
	 *
	 * @param int    $count Rows.
	 * @param string $email Email.
	 */
	private function seed( int $count, string $email ): void {
		global $wpdb;
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$values[] = $wpdb->prepare( "('pending', %s, %s, '2026-01-01 00:00:00')", "Name $i", $email );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (status, name, email, created_at) VALUES ', Lifecycle::table_name() ) . implode( ',', $values ) );
	}

	/**
	 * Rows stored for an email.
	 *
	 * @param string $email Email.
	 */
	private function rows_for( string $email ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s', Lifecycle::table_name(), $email ) );
	}

	/**
	 * The item's data as name => value.
	 *
	 * @param array $item An export item.
	 * @return array<string,string>
	 */
	private function data_of( array $item ): array {
		return array_column( $item['data'], 'value', 'name' );
	}

	public function test_exporter_and_eraser_are_registered(): void {
		Privacy::register();
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own filter.
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own filter.
		$this->assertSame( 'Dealer applications', $exporters[ Privacy::KEY ]['exporter_friendly_name'] );
		$this->assertSame( array( Privacy::class, 'export' ), $exporters[ Privacy::KEY ]['callback'] );
		$this->assertSame( 'Dealer applications', $erasers[ Privacy::KEY ]['eraser_friendly_name'] );
		$this->assertSame( array( Privacy::class, 'erase' ), $erasers[ Privacy::KEY ]['callback'] );
	}

	public function test_export_holds_every_application_of_the_email_with_all_fields_and_none_of_another(): void {
		$pending  = $this->make( 'ann@example.com' );
		$approved = $this->make( 'ann@example.com', 'approved' );
		$declined = $this->make( 'ann@example.com', 'declined' );
		$this->make( 'bob@example.com' );

		$result = Privacy::export( 'Ann@Example.com' );

		$this->assertTrue( $result['done'] );
		$this->assertSame(
			array( "perfda-application-$pending", "perfda-application-$approved", "perfda-application-$declined" ),
			array_column( $result['data'], 'item_id' )
		);
		foreach ( $result['data'] as $item ) {
			$this->assertSame( 'perfda-applications', $item['group_id'] );
			$this->assertSame( 'Dealer applications', $item['group_label'] );
		}
		$today = wp_date( 'Y-m-d' );
		$this->assertSame(
			array(
				'Name'       => 'Ann Smith',
				'Company'    => 'Ann Ltd',
				'Email'      => 'ann@example.com',
				'Phone'      => '01234 567890',
				'Message'    => 'We sell tools.',
				'Status'     => 'Approved',
				'Applied on' => $today,
				'Decided on' => $today,
			),
			$this->data_of( $result['data'][1] )
		);
		$this->assertSame( 'Pending', $this->data_of( $result['data'][0] )['Status'] );
		$this->assertArrayNotHasKey( 'Decided on', $this->data_of( $result['data'][0] ) );
		$this->assertSame( 'Declined', $this->data_of( $result['data'][2] )['Status'] );
	}

	public function test_export_of_120_rows_runs_over_three_pages_by_id(): void {
		$this->seed( 120, 'many@example.com' );

		$ids = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$result = Privacy::export( 'many@example.com', $page );
			$this->assertSame( 3 === $page, $result['done'] );
			$this->assertCount( 3 === $page ? 20 : 50, $result['data'] );
			$ids = array_merge( $ids, array_column( $result['data'], 'item_id' ) );
		}
		$numbers = array_map( fn( $id ) => (int) substr( $id, strlen( 'perfda-application-' ) ), $ids );
		$sorted  = $numbers;
		sort( $sorted );
		$this->assertSame( $sorted, $numbers );
		$this->assertCount( 120, array_unique( $numbers ) );
	}

	public function test_export_leaves_out_empty_values(): void {
		Applications::insert(
			array(
				'name'  => 'Ann',
				'email' => 'ann@example.com',
			)
		);
		$data = $this->data_of( Privacy::export( 'ann@example.com' )['data'][0] );
		$this->assertArrayNotHasKey( 'Company', $data );
		$this->assertArrayNotHasKey( 'Phone', $data );
		$this->assertArrayNotHasKey( 'Message', $data );
	}

	public function test_erase_deletes_every_row_of_the_email_over_calls_reports_the_count_and_keeps_the_user(): void {
		$this->seed( 117, 'ann@example.com' );
		$this->make( 'ann@example.com', 'approved' );
		$this->make( 'ann@example.com', 'declined' );
		$this->make( 'bob@example.com' );
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'ann@example.com',
				'role'       => 'subscriber',
			)
		);
		( new \WP_User( $user_id ) )->add_role( 'editor' );
		$roles_before = ( new \WP_User( $user_id ) )->roles;

		$calls    = 0;
		$messages = array();
		do {
			++$calls;
			$result = Privacy::erase( 'Ann@Example.com', $calls );
			$this->assertTrue( $result['items_removed'] );
			$this->assertFalse( $result['items_retained'] );
			$messages = array_merge( $messages, $result['messages'] );
		} while ( ! $result['done'] && $calls < 10 );

		$this->assertSame( 3, $calls );
		$this->assertSame(
			array( '50 dealer applications deleted.', '50 dealer applications deleted.', '19 dealer applications deleted.' ),
			$messages
		);
		$this->assertSame( 0, $this->rows_for( 'ann@example.com' ) );
		$this->assertSame( 1, $this->rows_for( 'bob@example.com' ) );
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		$this->assertInstanceOf( \WP_User::class, $user );
		$this->assertSame( $roles_before, $user->roles );
	}

	public function test_erase_with_nothing_to_delete_reports_nothing(): void {
		$result = Privacy::erase( 'nobody@example.com' );
		$this->assertFalse( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );
	}

	public function test_policy_text_names_the_fields_the_retention_and_no_outside_service(): void {
		$emails = 'We email your application to our own address so that we can review it, and we email you our decision. These emails go through this website&#039;s own mail; your information is not sent to any other service.';
		foreach ( array( 90, 0 ) as $days ) {
			Settings::set_retention_days( $days );
			$text = Privacy::policy_text();
			foreach ( array( 'name', 'company', 'email address', 'phone number', 'message' ) as $field ) {
				$this->assertStringContainsString( $field, $text );
			}
			$this->assertStringContainsString( $emails, $text );
			$this->assertStringNotContainsString( 'This information stays on our website', $text );
		}
		Settings::set_retention_days( 90 );
		$this->assertStringContainsString( 'Declined applications are deleted after 90 days.', Privacy::policy_text() );
	}

	public function test_policy_text_names_extra_answers_only_when_fields_are_defined(): void {
		$without = Privacy::policy_text();
		$this->assertStringContainsString( 'phone number and message, with the date', $without );
		$this->assertStringNotContainsString( 'extra questions', $without );

		update_option( CustomFields::OPTION, array( 'f_abcd1234' => array( 'label' => 'VAT' ) ) );
		$with = Privacy::policy_text();
		delete_option( CustomFields::OPTION );

		$this->assertStringContainsString( 'When you apply for a trade account, we store your name, company, email address, phone number, message and your answers to our extra questions, with the date and our decision, so that we can review your application.', $with );
		$this->assertSame( $without, Privacy::policy_text() );
	}

	public function test_policy_text_with_retention_zero_says_kept_until_deleted(): void {
		Settings::set_retention_days( 0 );
		$text = Privacy::policy_text();
		$this->assertStringContainsString( 'Declined applications are kept until we delete them.', $text );
		$this->assertStringNotContainsString( 'deleted after', $text );
	}

	public function test_policy_text_is_suggested_on_admin_init(): void {
		Privacy::register();
		$this->assertSame( 10, has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ) );
	}

	/**
	 * Run add_policy_text() as on admin_init, from a screen that is not a privacy one, with the retention option uncached.
	 *
	 * @param string $pagenow The admin file the request is for.
	 * @return int Queries it ran.
	 */
	private function queries_of_policy_text_on( string $pagenow ): int {
		global $wpdb, $wp_actions;
		$GLOBALS['pagenow'] = $pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the screen under test.
		set_current_screen( 'dashboard' );
		$wp_actions['admin_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_add_privacy_policy_content() refuses to run before admin_init.
		$policy_class             = new \ReflectionClass( 'WP_Privacy_Policy_Content' );
		perfda_accessible( $policy_class->getProperty( 'policy_content' ) )->setValue( null, array() );
		wp_cache_delete( Settings::RETENTION_DAYS, 'options' );
		$before = $wpdb->num_queries;
		Privacy::add_policy_text();
		return $wpdb->num_queries - $before;
	}

	public function test_policy_text_costs_no_query_on_other_admin_screens_while_the_site_has_no_policy_page(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		update_option( 'wp_page_for_privacy_policy', 0 );
		$this->assertSame( 0, $this->queries_of_policy_text_on( 'edit.php' ) );
		$this->assertSame( array(), \WP_Privacy_Policy_Content::get_suggested_policy_text() );
	}

	public function test_policy_text_is_suggested_on_the_privacy_screens_and_when_the_site_has_a_policy_page(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		update_option( 'wp_page_for_privacy_policy', 0 );
		foreach ( array( 'privacy-policy-guide.php', 'options-privacy.php' ) as $screen ) {
			$this->queries_of_policy_text_on( $screen );
			$this->assertNotEmpty( \WP_Privacy_Policy_Content::get_suggested_policy_text(), $screen );
		}
		update_option( 'wp_page_for_privacy_policy', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$this->queries_of_policy_text_on( 'edit.php' );
		$this->assertNotEmpty( \WP_Privacy_Policy_Content::get_suggested_policy_text() );
	}

	public function test_export_returns_hostile_values_as_stored_strings(): void {
		Applications::insert( Hostile::fields() );

		$result = Privacy::export( "o'neil+x@example.com" );

		$this->assertCount( 1, $result['data'] );
		$data = $this->data_of( $result['data'][0] );
		foreach ( array( 'Name', 'Company', 'Phone', 'Message' ) as $label ) {
			$this->assertSame( Hostile::PAYLOAD, $data[ $label ] );
		}
		$this->assertSame( "o'neil+x@example.com", $data['Email'] );
	}
}
