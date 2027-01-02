<?php
/**
 * Owner-defined answers (F9): stored as one JSON column and read back unchanged (SPEC §8, §9).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\CustomFields;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Form;
use Performant\DealerApplications\Lifecycle;
use Performant\DealerApplications\Privacy;
use Performant\DealerApplications\Settings;
use Performant\DealerApplications\Submission;
use WP_UnitTestCase;

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tests read our own table.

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

	public function tear_down(): void {
		EventLog::flush(); // Mail log entries from the submissions must not leak into other tests.
		delete_option( EventLog::OPTION );
		parent::tear_down();
	}

	private function define_fields(): void {
		update_option(
			CustomFields::OPTION,
			array(
				'f_aaaa1111' => array(
					'label'    => 'Trade <b>ref</b>',
					'required' => true,
				),
				'f_bbbb2222' => array(
					'label'     => 'Notes',
					'multiline' => true,
				),
			)
		);
	}

	/**
	 * Submit the form and return the redirect location.
	 *
	 * @param array<string,string> $fields Overrides.
	 */
	private function submit( array $fields ): string {
		static $n = 0;
		++$n;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( 20 + $n );
		$ts                     = time() - 10;
		$_POST                  = wp_slash(
			array_merge(
				array(
					'name'          => 'Ann Dealer',
					'email'         => "ann{$n}@example.com",
					'perfda_return' => home_url( '/apply/' ),
					'perfda_t'      => $ts . '.' . hash_hmac( 'sha256', "perfda|{$ts}", Settings::form_key() ),
				),
				$fields
			)
		);
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
		try {
			Submission::handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_all_filters( 'wp_redirect' );
			$_POST = array();
		}
		$this->fail( 'No redirect.' );
	}

	private function only_id(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', Lifecycle::table_name() ) );
	}

	private function count_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Lifecycle::table_name() ) );
	}

	/**
	 * The stored result for a redirect location.
	 *
	 * @param string $location Redirect URL.
	 * @return array<string,mixed>
	 */
	private function result( string $location ): array {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $q );
		$data = get_transient( 'perfda_r_' . $q['perfda_r'] );
		$this->assertIsArray( $data );
		return $data;
	}

	public function test_form_shows_custom_fields_after_message_in_order_escaped(): void {
		$plain = Form::render();
		$this->define_fields();
		$html = Form::render();
		$this->assertNotSame( $plain, $html );
		$this->assertSame( array( 'name', 'company', 'email', 'phone', 'message', 'x_f_aaaa1111', 'x_f_bbbb2222' ), array_keys( Form::fields() ) );
		$this->assertLessThan( strpos( $html, 'perfda-x_f_aaaa1111' ), strpos( $html, 'perfda-message' ) );
		$this->assertLessThan( strpos( $html, 'perfda-x_f_bbbb2222' ), strpos( $html, 'perfda-x_f_aaaa1111' ) );
		$this->assertStringContainsString( 'Trade &lt;b&gt;ref&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>ref', $html );
		$this->assertMatchesRegularExpression( '/<input type="text"[^>]*name="x_f_aaaa1111"[^>]*required/', $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*name="x_f_bbbb2222"/', $html );
	}

	public function test_required_field_empty_gives_error_stores_nothing_keeps_values(): void {
		$this->define_fields();
		$result = $this->result( $this->submit( array( 'x_f_bbbb2222' => 'typed' ) ) );
		$this->assertSame( 'This field is required.', $result['errors']['x_f_aaaa1111'] );
		$this->assertSame( 'typed', $result['values']['x_f_bbbb2222'] );
		$this->assertSame( 'Ann Dealer', $result['values']['name'] );
		$this->assertSame( 0, $this->count_rows() );
	}

	public function test_answer_over_1000_characters_gives_error_stores_nothing(): void {
		$this->define_fields();
		$result = $this->result( $this->submit( array( 'x_f_aaaa1111' => str_repeat( 'é', 1001 ) ) ) );
		$this->assertSame( 'Keep this under 1,000 characters.', $result['errors']['x_f_aaaa1111'] );
		$this->assertSame( 0, $this->count_rows() );
	}

	public function test_valid_post_stores_answers_and_leaves_out_empty_optional(): void {
		$this->define_fields();
		$this->submit( array( 'x_f_aaaa1111' => 'R-1' ) );
		$row = Applications::get( $this->only_id() );
		$this->assertSame(
			array(
				'f_aaaa1111' => array(
					'label' => 'Trade <b>ref</b>',
					'value' => 'R-1',
				),
			),
			$row['extra']
		);
	}

	public function test_renaming_a_field_keeps_the_stored_label(): void {
		$this->define_fields();
		$this->submit( array( 'x_f_aaaa1111' => 'R-1' ) );
		update_option( CustomFields::OPTION, array( 'f_aaaa1111' => array( 'label' => 'Renamed' ) ) );
		$row = Applications::get( $this->only_id() );
		$this->assertSame( 'Trade <b>ref</b>', $row['extra']['f_aaaa1111']['label'] );
	}

	public function test_with_no_fields_defined_the_form_is_the_five_standard_fields_and_no_custom_input(): void {
		delete_option( CustomFields::OPTION );
		$this->assertSame( array( 'name', 'company', 'email', 'phone', 'message' ), array_keys( Form::fields() ) );
		$this->assertStringNotContainsString( 'x_', Form::render() );
	}

	public function test_an_answer_of_exactly_1000_characters_is_stored(): void {
		$this->define_fields();
		$answer = str_repeat( 'é', 1000 );
		$this->submit( array( 'x_f_aaaa1111' => $answer ) );
		$this->assertSame( $answer, Applications::get( $this->only_id() )['extra']['f_aaaa1111']['value'] );
	}

	public function test_several_lines_answer_of_1001_characters_is_refused_and_1000_keeps_its_newlines(): void {
		$this->define_fields();
		$long   = str_repeat( 'é', 500 ) . "\n" . str_repeat( 'é', 500 ); // 1,001 characters.
		$result = $this->result( $this->submit( array( 'x_f_aaaa1111' => 'R-1', 'x_f_bbbb2222' => $long ) ) );
		$this->assertSame( 'Keep this under 1,000 characters.', $result['errors']['x_f_bbbb2222'] );
		$this->assertSame( 0, $this->count_rows() );

		$exact = str_repeat( 'é', 499 ) . "\n" . str_repeat( 'é', 500 ); // 1,000 characters.
		$this->submit( array( 'x_f_aaaa1111' => 'R-1', 'x_f_bbbb2222' => $exact ) );
		$this->assertSame( $exact, Applications::get( $this->only_id() )['extra']['f_bbbb2222']['value'] );
	}

	public function test_required_answer_of_only_spaces_is_refused_as_empty(): void {
		$this->define_fields();
		$result = $this->result( $this->submit( array( 'x_f_aaaa1111' => " \t   " ) ) );
		$this->assertSame( 'This field is required.', $result['errors']['x_f_aaaa1111'] );
		$this->assertSame( 0, $this->count_rows() );
	}

	/**
	 * WordPress core (wp_prime_option_caches(), option.php, since 6.4) selects the missing options by name
	 * in one query with no autoload condition, so a non-autoloaded option is primed too.
	 */
	public function test_form_render_reads_both_options_in_one_query_when_neither_is_cached(): void {
		global $wpdb;
		$this->define_fields();
		$fields = get_option( CustomFields::OPTION );
		delete_option( CustomFields::OPTION );
		add_option( CustomFields::OPTION, $fields, '', false );
		$this->assertContains( $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, CustomFields::OPTION ) ), array( 'no', 'off', 'auto-off' ) );
		delete_option( Settings::FORM_KEY );
		add_option( Settings::FORM_KEY, 'test-key', '', false ); // Autoloaded options sit in alloptions and are not primed.

		wp_cache_delete( CustomFields::OPTION, 'options' );
		wp_cache_delete( Settings::FORM_KEY, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$naming = array();
		$count  = static function ( $sql ) use ( &$naming ) {
			if ( str_contains( $sql, CustomFields::OPTION ) || str_contains( $sql, Settings::FORM_KEY ) ) {
				$naming[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		Form::render();
		remove_filter( 'query', $count );

		$this->assertCount( 1, $naming );
		$this->assertStringContainsString( CustomFields::OPTION, $naming[0] );
		$this->assertStringContainsString( Settings::FORM_KEY, $naming[0] );
	}

	private function message_cell( array $row ): string {
		$table = new \Performant\DealerApplications\Admin\ApplicationsTable();
		$cell  = perfda_accessible( new \ReflectionMethod( $table, 'column_message' ) );
		return (string) $cell->invoke( $table, $row );
	}

	public function test_message_column_shows_both_answers_escaped(): void {
		$html = $this->message_cell(
			array(
				'message' => 'Hello',
				'extra'   => array(
					'f_aaaaaaaa' => array( 'label' => 'VAT <script>', 'value' => "GB1\n<script>x</script>" ),
					'f_bbbbbbbb' => array( 'label' => 'Website', 'value' => 'a.example' ),
				),
			)
		);
		$this->assertStringContainsString( '<strong>Website:</strong> a.example', $html );
		$this->assertStringContainsString( '<strong>VAT &lt;script&gt;:</strong> GB1<br />', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_message_column_without_answers_is_unchanged(): void {
		$this->assertSame( "Hi<br />\nthere", $this->message_cell( array( 'message' => "Hi\nthere", 'extra' => null ) ) );
	}

	public function test_1000_rows_with_answers_run_at_most_5_queries(): void {
		global $wpdb;
		$extra = wp_json_encode( array( 'f_aaaaaaaa' => array( 'label' => 'VAT', 'value' => 'GB1' ) ) );
		for ( $i = 1; $i <= 1000; $i += 500 ) {
			$values = array();
			for ( $j = $i; $j < $i + 500; $j++ ) {
				$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s)', "D $j", "d$j@example.com", 'pending', gmdate( 'Y-m-d H:i:s', 1700000000 + $j ), $extra );
			}
			$wpdb->query( 'INSERT INTO ' . Lifecycle::table_name() . ' (name, email, status, created_at, extra) VALUES ' . implode( ',', $values ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$ours  = 0;
		$count = static function ( $sql ) use ( &$ours ) {
			if ( str_contains( $sql, Lifecycle::table_name() ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		ob_start();
		\Performant\DealerApplications\Admin\ApplicationsScreen::render();
		$html = (string) ob_get_clean();
		remove_filter( 'query', $count );
		$this->assertLessThanOrEqual( 5, $ours );
		$this->assertStringContainsString( '<strong>VAT:</strong> GB1', $html );
	}
	/**
	 * Store an application with answers.
	 *
	 * @param string               $email   Email.
	 * @param array<string,string> $answers Label => value.
	 */
	private function application_with( string $email, array $answers ): int {
		$extra = array();
		$n     = 0;
		foreach ( $answers as $label => $value ) {
			$extra[ 'f_aaaaaaa' . ( ++$n ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		return Applications::insert(
			array(
				'name'    => 'Ann',
				'email'   => $email,
				'message' => 'Hello',
				'extra'   => $extra,
			)
		);
	}

	public function test_export_lists_each_answer_under_its_saved_label_after_the_message_and_none_of_another_email(): void {
		$this->application_with( 'ann@example.com', array( 'VAT' => 'GB1', 'Website' => 'a.example' ) );
		$this->application_with( 'ann@example.com', array( 'VAT' => 'GB2' ) );
		$this->application_with( 'bob@example.com', array( 'VAT' => 'BOB-VAT', 'Secret' => 'bob only' ) );

		$items = Privacy::export( 'ann@example.com' )['data'];

		$this->assertCount( 2, $items );
		$names = array_column( $items[0]['data'], 'name' );
		$this->assertSame( array( 'Message', 'VAT', 'Website' ), array_slice( $names, array_search( 'Message', $names, true ), 3 ) );
		$this->assertSame( 'GB1', array_column( $items[0]['data'], 'value', 'name' )['VAT'] );
		$this->assertSame( 'a.example', array_column( $items[0]['data'], 'value', 'name' )['Website'] );
		$this->assertSame( 'GB2', array_column( $items[1]['data'], 'value', 'name' )['VAT'] );
		$this->assertArrayNotHasKey( 'Website', array_column( $items[1]['data'], 'value', 'name' ) );
		$exported = wp_json_encode( $items );
		$this->assertStringNotContainsString( 'BOB-VAT', $exported );
		$this->assertStringNotContainsString( 'bob only', $exported );
		$this->assertStringNotContainsString( 'Secret', $exported );
	}

	public function test_export_keeps_the_label_a_renamed_field_was_saved_with_and_leaves_out_empty_answers(): void {
		$this->define_fields();
		$this->submit( array( 'x_f_aaaa1111' => 'R-1', 'email' => 'ann@example.com' ) );
		update_option( CustomFields::OPTION, array( 'f_aaaa1111' => array( 'label' => 'Renamed' ) ) );

		$data = array_column( Privacy::export( 'ann@example.com' )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'R-1', $data['Trade <b>ref</b>'] );
		$this->assertArrayNotHasKey( 'Renamed', $data );
		$this->assertArrayNotHasKey( 'Notes', $data );
	}

	public function test_erasing_an_email_deletes_its_rows_with_their_answers_and_keeps_the_user(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'user_email' => 'ann@example.com' ) );
		$this->application_with( 'ann@example.com', array( 'VAT' => 'GB1' ) );
		$this->application_with( 'ann@example.com', array( 'VAT' => 'GB2' ) );
		$this->application_with( 'bob@example.com', array( 'VAT' => 'BOB-VAT' ) );

		$result = Privacy::erase( 'ann@example.com' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( array( '2 dealer applications deleted.' ), $result['messages'] );
		$table = Lifecycle::table_name();
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s', $table, 'ann@example.com' ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE extra LIKE %s OR extra LIKE %s', $table, '%GB1%', '%GB2%' ) ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE extra LIKE %s', $table, '%BOB-VAT%' ) ) );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'id', $user ) );
		$this->assertSame( 'ann@example.com', get_user_by( 'id', $user )->user_email );
	}
}
