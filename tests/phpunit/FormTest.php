<?php
/**
 * Form: the [perfda_form] shortcode (SPEC §9, F1).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

use Performant\DealerApplications\CustomFields;
use Performant\DealerApplications\Form;
use Performant\DealerApplications\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Form.
 */
class FormTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// Activation writes perfda_form_key; a live site always has it, so the budget is measured with it present.
		Lifecycle::activate();
	}

	public function tear_down(): void {
		unset( $_GET['perfda'], $_GET['perfda_r'] );
		wp_dequeue_style( Form::STYLE );
		wp_deregister_style( Form::STYLE );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function define_five_fields(): void {
		$fields = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$fields[ 'f_aaaa000' . $i ] = array( 'label' => "Question {$i}" );
		}
		update_option( CustomFields::OPTION, $fields );
	}

	public function test_has_fields_button_and_hidden_inputs_without_nonce(): void {
		$html = do_shortcode( '[perfda_form]' );
		foreach ( array( 'Name', 'Company', 'Email', 'Phone', 'Message', 'Apply' ) as $label ) {
			$this->assertStringContainsString( $label, $html );
		}
		foreach ( array( 'name', 'company', 'email', 'phone', 'message' ) as $name ) {
			$this->assertStringContainsString( 'name="' . $name . '"', $html );
			$this->assertStringContainsString( 'for="perfda-' . $name . '"', $html );
		}
		$this->assertStringContainsString( 'name="website"', $html );
		$this->assertStringContainsString( 'name="perfda_t"', $html );
		$this->assertStringContainsString( 'value="perfda_apply"', $html );
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringNotContainsString( '_wpnonce', $html );
	}

	public function test_same_html_for_two_visitors_apart_from_token(): void {
		$this->define_five_fields();
		$strip = static fn( string $h ): string => preg_replace( '/name="perfda_t" value="[^"]*"/', '', $h );
		$a     = $strip( do_shortcode( '[perfda_form]' ) );
		wp_set_current_user( 0 );
		$b = $strip( do_shortcode( '[perfda_form]' ) );
		$this->assertSame( $a, $b );
	}

	public function test_result_shows_error_and_escaped_values_then_is_deleted(): void {
		$key = str_repeat( 'ab', 16 );
		set_transient(
			'perfda_r_' . $key,
			array(
				'errors' => array( 'email' => 'Please enter a valid email.' ),
				'values' => array( 'name' => '<script>x</script>' ),
			),
			600
		);
		$_GET['perfda_r'] = $key;
		$html             = do_shortcode( '[perfda_form]' );
		$this->assertStringContainsString( 'Please enter a valid email.', $html );
		$this->assertStringContainsString( 'aria-describedby="perfda-email-error"', $html );
		$this->assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>x', $html );
		$this->assertFalse( get_transient( 'perfda_r_' . $key ) );
	}

	public function test_unknown_key_shows_empty_form(): void {
		$_GET['perfda_r'] = str_repeat( 'cd', 16 );
		$this->assertStringContainsString( '<form', do_shortcode( '[perfda_form]' ) );
	}

	public function test_thanks(): void {
		$_GET['perfda'] = 'thanks';
		$html           = do_shortcode( '[perfda_form]' );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertStringContainsString( 'Thanks. We', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_trade_user_sees_notice_customer_sees_form(): void {
		update_option( 'perfda_trade_roles', array( 'customer' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertStringContainsString( 'You already have a trade account.', do_shortcode( '[perfda_form]' ) );

		update_option( 'perfda_trade_roles', array() );
		$this->assertStringContainsString( '<form', do_shortcode( '[perfda_form]' ) );
	}

	public function test_css_enqueued_only_after_shortcode_and_small(): void {
		$this->assertFalse( wp_style_is( Form::STYLE, 'enqueued' ) );
		do_shortcode( '[perfda_form]' );
		$this->assertTrue( wp_style_is( Form::STYLE, 'enqueued' ) );
		$this->assertLessThanOrEqual( 2048, filesize( PERFDA_DIR . '/assets/form.css' ) );
	}

	public function test_form_render_runs_at_most_one_query_of_ours_and_none_when_cached(): void {
		$this->define_five_fields();
		$table = Lifecycle::table_name();
		$n     = 0;
		$count = static function ( $sql ) use ( &$n, $table ) {
			if ( str_contains( $sql, $table ) || str_contains( $sql, 'perfda_' ) ) {
				++$n;
			}
			return $sql;
		};

		wp_cache_flush();
		wp_set_current_user( 0 );
		add_filter( 'query', $count );
		do_shortcode( '[perfda_form]' );
		$first = $n;

		$n = 0;
		do_shortcode( '[perfda_form]' );
		$second = $n;
		remove_filter( 'query', $count );

		$this->assertLessThanOrEqual( 1, $first, 'first render runs at most one query of ours' );
		$this->assertSame( 0, $second, 'a cached render runs no query of ours' );
	}

	public function test_block_is_registered(): void {
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'perfda/form' ) );
	}

	public function test_block_renders_the_shortcode_html(): void {
		$this->assertSame(
			do_shortcode( '[perfda_form]' ),
			do_blocks( '<!-- wp:perfda/form /-->' )
		);
		$this->assertTrue( wp_style_is( Form::STYLE, 'enqueued' ) );
	}

	public function test_block_adds_no_front_end_script_or_style(): void {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( 'perfda/form' );
		$this->assertNotNull( $type );
		$this->assertSame( array(), $type->script_handles );
		$this->assertSame( array(), $type->view_script_handles );
		$this->assertSame( array(), $type->style_handles );
	}

	public function test_page_without_the_block_enqueues_nothing(): void {
		do_blocks( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' );
		$this->assertFalse( wp_style_is( Form::STYLE, 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'perfda-form', 'enqueued' ) );
	}

	public function test_every_re_shown_value_is_escaped(): void {
		$key = str_repeat( 'ef', 16 );
		set_transient(
			'perfda_r_' . $key,
			array(
				'errors' => array(),
				'values' => Hostile::fields(),
			),
			600
		);
		$_GET['perfda_r'] = $key;
		$html             = do_shortcode( '[perfda_form]' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'value="<', $html );
		$this->assertStringContainsString( 'value="&lt;script&gt;alert(1)&lt;/script&gt;&quot;&gt;&lt;img src=x onerror=1&gt;"', $html );
		$this->assertStringContainsString( '>&lt;script&gt;alert(1)&lt;/script&gt;&quot;&gt;&lt;img src=x onerror=1&gt;</textarea>', $html );
		$this->assertStringContainsString( 'value="o&#039;neil+x@example.com"', $html );
	}
}
