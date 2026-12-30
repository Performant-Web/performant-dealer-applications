<?php
/**
 * Owner-defined answers (F9): stored as one JSON column and read back unchanged (SPEC §8, §9).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\CustomFields;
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

	private function row( string $label, string $id = '', bool $required = false, bool $multiline = false ): array {
		return array(
			'id'        => $id,
			'label'     => $label,
			'required'  => $required ? '1' : '',
			'multiline' => $multiline ? '1' : '',
		);
	}

	public function test_saving_three_rows_stores_three_definitions_with_ids_and_flags_and_autoload_off(): void {
		global $wpdb;
		\Performant\DealerApplications\Admin\SettingsScreen::register();
		delete_option( CustomFields::OPTION );
		update_option(
			CustomFields::OPTION,
			CustomFields::sanitize(
				array(
					$this->row( 'Pets', '', true ),
					$this->row( '' ),
					$this->row( 'Notes', '', false, true ),
					$this->row( 'Area' ),
				)
			)
		);
		$defs = CustomFields::definitions();
		$this->assertCount( 3, $defs );
		foreach ( array_keys( $defs ) as $id ) {
			$this->assertMatchesRegularExpression( '/^f_[a-z0-9]{8}$/', $id );
		}
		$this->assertSame( array( 'Pets', 'Notes', 'Area' ), array_column( array_values( $defs ), 'label' ) );
		$this->assertTrue( array_values( $defs )[0]['required'] );
		$this->assertTrue( array_values( $defs )[1]['multiline'] );
		$this->assertFalse( array_values( $defs )[2]['required'] );
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'perfda_custom_fields'" );
		$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ) );
	}

	public function test_a_sixth_field_is_refused_and_the_first_five_kept(): void {
		$rows = array();
		foreach ( range( 1, 6 ) as $n ) {
			$rows[] = $this->row( "Q$n" );
		}
		$clean = CustomFields::sanitize( $rows );
		$this->assertCount( 5, $clean );
		$this->assertSame( 'Q5', end( $clean )['label'] );
		$errors = wp_list_pluck( get_settings_errors( CustomFields::OPTION ), 'message' );
		$this->assertContains( 'You can add up to 5 fields.', $errors );
	}

	public function test_a_renamed_field_keeps_its_id_and_a_bad_id_is_replaced(): void {
		$clean = CustomFields::sanitize( array( $this->row( 'New name', 'f_abcd1234' ), $this->row( 'Other', 'bad' ), $this->row( 'Dup', 'f_abcd1234' ) ) );
		$this->assertArrayHasKey( 'f_abcd1234', $clean );
		$this->assertSame( 'New name', $clean['f_abcd1234']['label'] );
		$this->assertCount( 2, $clean );
		$this->assertArrayNotHasKey( 'bad', $clean );
	}

	public function test_labels_are_cut_to_100_characters_and_stripped_of_tags(): void {
		$clean = array_values( CustomFields::sanitize( array( $this->row( str_repeat( 'a', 150 ) ), $this->row( '<b>Bold</b> <script>x</script>Q' ) ) ) );
		$this->assertSame( 100, strlen( $clean[0]['label'] ) );
		$this->assertSame( 'Bold Q', $clean[1]['label'] );
	}

	public function test_non_array_input_keeps_the_stored_value_and_empty_state_is_empty(): void {
		delete_option( CustomFields::OPTION );
		$this->assertSame( array(), CustomFields::definitions() );
		update_option( CustomFields::OPTION, array( 'f_abcd1234' => array( 'label' => 'Pets' ) ) );
		$this->assertSame( array( 'f_abcd1234' => array( 'label' => 'Pets' ) ), CustomFields::sanitize( 'junk' ) );
	}
}
