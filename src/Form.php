<?php
/**
 * The public application form: the [perfda_form] shortcode (SPEC §9, F1).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Renders the form. The HTML holds no per-visitor value, so the page can be cached (SPEC §6 6).
 * After a POST, Submission redirects back with ?perfda=thanks or ?perfda_r=<key>; the key names a
 * short-lived transient with the errors and typed values, read once and deleted.
 */
final class Form {

	public const SHORTCODE   = 'perfda_form';
	public const STYLE       = 'perfda-form';
	public const RESULT_PREF = 'perfda_r_';

	/**
	 * Hook the shortcode and the block.
	 */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'init', array( self::class, 'register_block' ) );
	}

	/**
	 * Register the "Dealer application" block; the server renders it with the same shortcode() as the shortcode.
	 */
	public static function register_block(): void {
		register_block_type(
			PERFDA_DIR . '/blocks/form',
			array( 'render_callback' => array( self::class, 'shortcode' ) )
		);
	}

	/**
	 * The form fields, in order. Submission validates against the same list.
	 *
	 * @return array<string,array{label:string,type:string,required:bool,max:int,autocomplete:string}>
	 */
	public static function fields(): array {
		$fields = array(
			'name'    => array(
				'label'        => __( 'Name', 'performant-dealer-applications' ),
				'type'         => 'text',
				'required'     => true,
				'max'          => 200,
				'autocomplete' => 'name',
			),
			'company' => array(
				'label'        => __( 'Company', 'performant-dealer-applications' ),
				'type'         => 'text',
				'required'     => false,
				'max'          => 200,
				'autocomplete' => 'organization',
			),
			'email'   => array(
				'label'        => __( 'Email', 'performant-dealer-applications' ),
				'type'         => 'email',
				'required'     => true,
				'max'          => 100,
				'autocomplete' => 'email',
			),
			'phone'   => array(
				'label'        => __( 'Phone', 'performant-dealer-applications' ),
				'type'         => 'tel',
				'required'     => false,
				'max'          => 50,
				'autocomplete' => 'tel',
			),
			'message' => array(
				'label'        => __( 'Message', 'performant-dealer-applications' ),
				'type'         => 'textarea',
				'required'     => false,
				'max'          => 2000,
				'autocomplete' => 'off',
			),
		);
		foreach ( CustomFields::definitions() as $id => $custom ) {
			$fields[ CustomFields::PREFIX . $id ] = array(
				'label'        => $custom['label'],
				'type'         => $custom['multiline'] ? 'textarea' : 'text',
				'required'     => $custom['required'],
				'max'          => CustomFields::ANSWER_MAX,
				'autocomplete' => 'off',
			);
		}
		return $fields;
	}

	/**
	 * Shortcode callback; the one renderer the block reuses.
	 *
	 * @return string HTML.
	 */
	public static function shortcode(): string {
		return self::render();
	}

	/**
	 * Render the form, the thanks message or the "already have an account" notice.
	 *
	 * @return string Escaped HTML.
	 */
	public static function render(): string {
		wp_prime_option_caches( array( Settings::FORM_KEY, CustomFields::OPTION ) );
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/form.css', PERFDA_FILE ), array(), PERFDA_VERSION );

		if ( self::is_trade_user() ) {
			return '<p class="perfda-notice">' . esc_html__( 'You already have a trade account.', 'performant-dealer-applications' ) . '</p>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only flag, the same for everyone.
		if ( isset( $_GET['perfda'] ) && 'thanks' === $_GET['perfda'] ) {
			return '<div id="perfda-form" class="perfda-thanks" role="status">'
				. esc_html__( "Thanks. We'll email you when we have decided.", 'performant-dealer-applications' ) . '</div>';
		}
		return self::form( self::take_result() );
	}

	/**
	 * Whether the signed-in user holds a trade role.
	 *
	 * @return bool
	 */
	private static function is_trade_user(): bool {
		$user = wp_get_current_user();
		return $user->exists() && array() !== array_intersect( Settings::trade_roles(), (array) $user->roles );
	}

	/**
	 * Read and delete the stored result named by ?perfda_r.
	 *
	 * @return array{errors:array<string,string>,values:array<string,string>,message:string}
	 */
	private static function take_result(): array {
		$empty = array(
			'errors'  => array(),
			'values'  => array(),
			'message' => '',
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the unguessable key is the credential.
		$key = isset( $_GET['perfda_r'] ) && is_string( $_GET['perfda_r'] ) ? sanitize_text_field( wp_unslash( $_GET['perfda_r'] ) ) : '';
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $key ) ) {
			return $empty;
		}
		$data = get_transient( self::RESULT_PREF . $key );
		delete_transient( self::RESULT_PREF . $key );
		if ( ! is_array( $data ) ) {
			return $empty;
		}
		return array(
			'errors'  => self::strings( $data['errors'] ?? null ),
			'values'  => self::strings( $data['values'] ?? null ),
			'message' => is_string( $data['message'] ?? null ) ? $data['message'] : '',
		);
	}

	/**
	 * Keep only string values of an array.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,string>
	 */
	private static function strings( $value ): array {
		return is_array( $value ) ? array_filter( $value, 'is_string' ) : array();
	}

	/**
	 * The form markup.
	 *
	 * @param array{errors:array<string,string>,values:array<string,string>,message:string} $result Last result.
	 * @return string
	 */
	private static function form( array $result ): string {
		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="perfda-form" class="perfda-form">';
		$out .= '<input type="hidden" name="action" value="perfda_apply" />';
		$out .= '<input type="hidden" name="perfda_return" value="' . esc_url( (string) get_permalink() ) . '" />';
		if ( '' !== $result['message'] ) {
			$out .= '<p class="perfda-general" role="alert">' . esc_html( $result['message'] ) . '</p>';
		}
		foreach ( self::fields() as $name => $field ) {
			$out .= self::field( $name, $field, $result['values'][ $name ] ?? '', $result['errors'][ $name ] ?? '' );
		}
		$out .= SpamGuard::hidden_fields();
		$out .= '<p><button type="submit">' . esc_html__( 'Apply', 'performant-dealer-applications' ) . '</button></p></form>';
		return $out;
	}

	/**
	 * One labelled field with its error.
	 *
	 * @param string              $name  Field name.
	 * @param array<string,mixed> $field Definition from fields().
	 * @param string              $value Typed value.
	 * @param string              $error Error text.
	 * @return string
	 */
	private static function field( string $name, array $field, string $value, string $error ): string {
		$id    = 'perfda-' . $name;
		$attrs = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . (int) $field['max'] . '"';
		if ( $field['required'] ) {
			$attrs .= ' required';
		}
		if ( 'off' !== $field['autocomplete'] ) {
			$attrs .= ' autocomplete="' . esc_attr( $field['autocomplete'] ) . '"';
		}
		if ( '' !== $error ) {
			$attrs .= ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error"';
		}
		$out = '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label>';
		if ( 'textarea' === $field['type'] ) {
			$out .= '<textarea rows="5"' . $attrs . '>' . esc_textarea( $value ) . '</textarea>';
		} else {
			$out .= '<input type="' . esc_attr( $field['type'] ) . '"' . $attrs . ' value="' . esc_attr( $value ) . '" />';
		}
		if ( '' !== $error ) {
			$out .= '<span class="perfda-error" id="' . esc_attr( $id ) . '-error">' . esc_html( $error ) . '</span>';
		}
		return $out . '</p>';
	}
}
