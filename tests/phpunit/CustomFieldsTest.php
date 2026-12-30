<?php
/**
 * Owner-defined answers (F9): stored as one JSON column and read back unchanged (SPEC §8, §9).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- tests read our own table.

/**
 * Covers the extra column's round trip through Applications.
 */
class CustomFieldsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		if ( ! Lifecycle::table_exists() ) {
			Lifecycle::activate();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table_name() ) );
	}

	public function test_answers_with_unicode_quotes_and_markup_round_trip_byte_for_byte(): void {
		$value   = "Ünïcødé 日本語 “curly” \"double\" 'single' <script>alert(1)</script> \\ backslash";
		$answers = array(
			'pets' => array(
				'label' => 'Pets? "Yes" <b>',
				'value' => $value,
			),
		);

		$id = Applications::insert(
			array(
				'name'  => 'Ann',
				'email' => 'ann@example.com',
				'extra' => $answers,
			)
		);

		$this->assertSame( $answers, Applications::get( $id )['extra'] );
		$this->assertSame( $value, Applications::get( $id )['extra']['pets']['value'] );
		$this->assertSame( $answers, Applications::list( null, 1 )[0]['extra'] );
		$this->assertSame( $answers, Applications::find_by_email( 'ann@example.com' )[0]['extra'] );
	}

	public function test_answers_are_stored_as_one_json_document(): void {
		global $wpdb;
		$id = Applications::insert(
			array(
				'email' => 'ann@example.com',
				'extra' => array(
					'pets' => array(
						'label' => 'Pets',
						'value' => 'Two dogs',
					),
				),
			)
		);

		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT extra FROM %i WHERE id = %d', Lifecycle::table_name(), $id ) );
		$this->assertSame(
			array(
				'pets' => array(
					'label' => 'Pets',
					'value' => 'Two dogs',
				),
			),
			json_decode( $raw, true )
		);
	}
}
