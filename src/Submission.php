<?php
/**
 * Handles the public form's POST: check, validate, deduplicate, store, answer once (SPEC §9, F1).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Every outcome is one 303 redirect back to the form's page. It reads no nonce or cookie, never creates
 * or changes a user, and answers a repeat or an existing trade account exactly like a new applicant
 * (SPEC §6 8 and 9).
 */
final class Submission {

	private const RESULT_TTL = 600;

	/**
	 * Hook the two admin-post actions.
	 */
	public static function register(): void {
		add_action( 'admin_post_nopriv_perfda_apply', array( self::class, 'handle' ) );
		add_action( 'admin_post_perfda_apply', array( self::class, 'handle' ) );
	}

	/**
	 * Process the POST and redirect.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- a nonce would be cached on the page; SpamGuard protects the form (SPEC §6 1, 6).
		$post = wp_unslash( $_POST );
		$page = self::return_url( $post );
		$addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		$verdict = SpamGuard::check( $post, $addr );
		if ( 'silent' === $verdict ) {
			self::thanks( $page );
		}
		if ( 'ok' !== $verdict ) {
			self::answer( $page, array(), self::values( $post ), __( 'Please wait a moment and try again.', 'performant-dealer-applications' ) );
		}

		$raw_email = isset( $post['email'] ) && is_string( $post['email'] ) ? $post['email'] : '';
		SpamGuard::record( $addr, strtolower( $raw_email ) );

		$values = self::values( $post );
		$errors = self::errors( $post, $values );
		if ( array() !== $errors ) {
			self::answer( $page, $errors, $values, '' );
		}

		if ( Applications::has_pending_for_email( $values['email'] ) || self::has_trade_account( $values['email'] ) ) {
			self::thanks( $page );
		}
		$closed = __( 'Applications are closed for now.', 'performant-dealer-applications' );
		if ( Applications::is_full() ) {
			self::answer( $page, array(), $values, $closed );
		}
		$id = Applications::insert( $values + array( 'extra' => CustomFields::answers( $values ) ) );
		if ( 0 === $id ) {
			self::answer( $page, array(), $values, $closed );
		}

		/**
		 * Fires after a new application is stored.
		 *
		 * @param int $id The application id.
		 */
		do_action( 'perfda_application_created', $id );
		self::thanks( $page );
	}

	/**
	 * The cleaned values for every field.
	 *
	 * @param array<string,mixed> $post Unslashed POST.
	 * @return array<string,string>
	 */
	private static function values( array $post ): array {
		$out    = array();
		$fields = Form::fields();
		foreach ( array_keys( $fields ) as $name ) {
			$raw = isset( $post[ $name ] ) && is_string( $post[ $name ] ) ? $post[ $name ] : '';
			if ( 'textarea' === $fields[ $name ]['type'] ) {
				$out[ $name ] = sanitize_textarea_field( $raw );
			} elseif ( 'email' === $name ) {
				$out[ $name ] = strtolower( sanitize_email( $raw ) );
			} else {
				$out[ $name ] = sanitize_text_field( $raw );
			}
		}
		return $out;
	}

	/**
	 * Field errors; an empty array means valid.
	 *
	 * @param array<string,mixed>  $post   Unslashed POST.
	 * @param array<string,string> $values Cleaned values.
	 * @return array<string,string>
	 */
	private static function errors( array $post, array $values ): array {
		$errors = array();
		if ( '' === $values['name'] ) {
			$errors['name'] = __( 'Enter your name.', 'performant-dealer-applications' );
		}
		$raw_email = isset( $post['email'] ) && is_string( $post['email'] ) ? $post['email'] : '';
		if ( false !== strpbrk( $raw_email, "\r\n" ) || ! is_email( $values['email'] ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'performant-dealer-applications' );
		}
		foreach ( Form::fields() as $name => $field ) {
			if ( isset( $errors[ $name ] ) ) {
				continue;
			}
			if ( str_starts_with( $name, CustomFields::PREFIX ) ) {
				$errors = self::custom_error( $errors, $name, $field, $values[ $name ] );
			} elseif ( mb_strlen( $values[ $name ] ) > $field['max'] ) {
				$errors[ $name ] = 'message' === $name
					? __( 'Keep your message under 2,000 characters.', 'performant-dealer-applications' )
					: __( 'This is too long.', 'performant-dealer-applications' );
			}
		}
		return $errors;
	}

	/**
	 * Add the error for one owner-defined field, if it has one.
	 *
	 * @param array<string,string> $errors Errors so far.
	 * @param string               $name   Field name.
	 * @param array<string,mixed>  $field  Definition from Form::fields().
	 * @param string               $value  Cleaned value.
	 * @return array<string,string>
	 */
	private static function custom_error( array $errors, string $name, array $field, string $value ): array {
		if ( $field['required'] && '' === $value ) {
			$errors[ $name ] = __( 'This field is required.', 'performant-dealer-applications' );
		} elseif ( mb_strlen( $value ) > $field['max'] ) {
			$errors[ $name ] = __( 'Keep this under 1,000 characters.', 'performant-dealer-applications' );
		}
		return $errors;
	}

	/**
	 * Whether a user with this email holds one of the trade roles.
	 *
	 * @param string $email Lower-cased email.
	 */
	private static function has_trade_account( string $email ): bool {
		$user = get_user_by( 'email', $email );
		return $user && array() !== array_intersect( Settings::trade_roles(), (array) $user->roles );
	}

	/**
	 * Where to send the visitor back to: perfda_return if it is on this site, else the home page.
	 *
	 * @param array<string,mixed> $post Unslashed POST.
	 */
	private static function return_url( array $post ): string {
		$url = isset( $post['perfda_return'] ) && is_string( $post['perfda_return'] ) ? $post['perfda_return'] : '';
		$ok  = '' === $url ? '' : wp_validate_redirect( $url, '' );
		return $ok ? $ok : home_url( '/' );
	}

	/**
	 * Redirect to the thanks message.
	 *
	 * @param string $page Page URL.
	 */
	private static function thanks( string $page ): void {
		self::redirect( add_query_arg( 'perfda', 'thanks', $page ) );
	}

	/**
	 * Store the result for Form to show once, then redirect to it.
	 *
	 * @param string               $page    Page URL.
	 * @param array<string,string> $errors  Field errors.
	 * @param array<string,string> $values  Typed values.
	 * @param string               $message General message.
	 */
	private static function answer( string $page, array $errors, array $values, string $message ): void {
		$key = bin2hex( random_bytes( 16 ) );
		set_transient(
			Form::RESULT_PREF . $key,
			array(
				'errors'  => $errors,
				'values'  => $values,
				'message' => $message,
			),
			self::RESULT_TTL
		);
		self::redirect( add_query_arg( 'perfda_r', $key, $page ) );
	}

	/**
	 * Redirect to the form on the page and stop.
	 *
	 * @param string $url Page URL with the result argument.
	 */
	private static function redirect( string $url ): void {
		wp_safe_redirect( $url . '#perfda-form', 303 );
		exit;
	}
}
