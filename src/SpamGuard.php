<?php
/**
 * Spam protection for the public form: honeypot, signed time token, rate limit (SPEC §9, F2).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Needs no nonce, session or cookie, and calls no outside service (SPEC §6 1 and 6). The only
 * thing it stores is the rate-limit transients, which hold a count and a time, never an address.
 */
final class SpamGuard {

	public const HONEYPOT = 'website';
	public const TOKEN    = 'perfda_t';

	/** A token younger than this is a bot; older than a day is a stale page. */
	public const MIN_AGE = 3;
	public const MAX_AGE = 86400;

	private const ADDRESS_PREFIX = 'perfda_rl_a_';
	private const EMAIL_PREFIX   = 'perfda_rl_e_';

	/**
	 * The hidden honeypot and the signed time token, as markup for the form.
	 *
	 * @return string Escaped HTML.
	 */
	public static function hidden_fields(): string {
		$ts    = time();
		$token = $ts . '.' . self::sign( $ts );
		return '<div class="perfda-hp" aria-hidden="true">'
			. '<label for="perfda-website">' . esc_html__( 'Leave this field empty', 'performant-dealer-applications' ) . '</label>'
			. '<input type="text" id="perfda-website" name="' . esc_attr( self::HONEYPOT ) . '" value="" tabindex="-1" autocomplete="off" />'
			. '</div>'
			. '<input type="hidden" name="' . esc_attr( self::TOKEN ) . '" value="' . esc_attr( $token ) . '" />';
	}

	/**
	 * Check a submission, in order: honeypot, token, rate limit.
	 *
	 * @param array<string,mixed> $post    The submitted fields.
	 * @param string              $address The visitor address ($_SERVER['REMOTE_ADDR'] only).
	 * @return string One of ok, silent, wait, too_many.
	 */
	public static function check( array $post, string $address ): string {
		if ( ! empty( $post[ self::HONEYPOT ] ) ) {
			return 'silent';
		}
		if ( ! self::token_valid( $post[ self::TOKEN ] ?? '' ) ) {
			return 'wait';
		}
		$limits = self::limits();
		$email  = isset( $post['email'] ) && is_string( $post['email'] ) ? $post['email'] : '';
		if ( self::used( self::ADDRESS_PREFIX . self::hash( $address ), $limits['address_window'] ) >= $limits['per_address'] ) {
			return 'too_many';
		}
		if ( '' !== $email && self::used( self::EMAIL_PREFIX . self::hash( strtolower( $email ) ), $limits['email_window'] ) >= $limits['per_email'] ) {
			return 'too_many';
		}
		return 'ok';
	}

	/**
	 * Count one submission against the address and the email.
	 *
	 * @param string $address The visitor address.
	 * @param string $email   The submitted email.
	 */
	public static function record( string $address, string $email ): void {
		$limits = self::limits();
		self::bump( self::ADDRESS_PREFIX . self::hash( $address ), $limits['address_window'] );
		if ( '' !== $email ) {
			self::bump( self::EMAIL_PREFIX . self::hash( strtolower( $email ) ), $limits['email_window'] );
		}
	}

	/**
	 * Whether the token carries a good signature and an age of 3 seconds to a day.
	 *
	 * @param mixed $token The submitted value.
	 * @return bool
	 */
	private static function token_valid( $token ): bool {
		if ( ! is_string( $token ) || 1 !== preg_match( '/^(\d{1,12})\.([0-9a-f]{64})$/', $token, $m ) ) {
			return false;
		}
		if ( ! hash_equals( self::sign( (int) $m[1] ), $m[2] ) ) {
			return false;
		}
		$age = time() - (int) $m[1];
		return $age >= self::MIN_AGE && $age <= self::MAX_AGE;
	}

	/**
	 * Sign a render time.
	 *
	 * @param int $ts Render time.
	 * @return string
	 */
	private static function sign( int $ts ): string {
		return hash_hmac( 'sha256', "perfda|{$ts}", Settings::form_key() );
	}

	/**
	 * Keyed hash used in transient names.
	 *
	 * @param string $value Address or lower-cased email.
	 * @return string First 32 hex of the keyed hash.
	 */
	private static function hash( string $value ): string {
		return substr( hash_hmac( 'sha256', $value, Settings::form_key() ), 0, 32 );
	}

	/**
	 * The limits after the filter, each at least 1.
	 *
	 * @return array{per_address:int,address_window:int,per_email:int,email_window:int}
	 */
	private static function limits(): array {
		$defaults = array(
			'per_address'    => 5,
			'address_window' => HOUR_IN_SECONDS,
			'per_email'      => 3,
			'email_window'   => DAY_IN_SECONDS,
		);
		$filtered = apply_filters( 'perfda_form_limits', $defaults );
		$filtered = is_array( $filtered ) ? array_merge( $defaults, $filtered ) : $defaults;
		$out      = array();
		foreach ( $defaults as $name => $default ) {
			$out[ $name ] = max( 1, (int) $filtered[ $name ] );
		}
		return $out;
	}

	/**
	 * Submissions counted in the current window.
	 *
	 * @param string $key    Transient name.
	 * @param int    $window Window length in seconds.
	 * @return int
	 */
	private static function used( string $key, int $window ): int {
		$value = get_transient( $key );
		if ( ! is_array( $value ) || count( $value ) < 2 || time() - (int) $value[1] >= $window ) {
			return 0;
		}
		return (int) $value[0];
	}

	/**
	 * Add one to the count; the transient expires with the window, so a burst never extends it.
	 *
	 * @param string $key    Transient name.
	 * @param int    $window Window length in seconds.
	 */
	private static function bump( string $key, int $window ): void {
		$value = get_transient( $key );
		$now   = time();
		if ( ! is_array( $value ) || count( $value ) < 2 || $now - (int) $value[1] >= $window ) {
			$value = array( 0, $now );
		}
		$remaining = max( 1, $window - ( $now - (int) $value[1] ) );
		set_transient( $key, array( (int) $value[0] + 1, (int) $value[1] ), $remaining );
	}
}
