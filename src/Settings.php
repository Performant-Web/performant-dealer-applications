<?php
/**
 * Typed getters, sanitisers and setters for the plugin's settings (SPEC §8 intro, §9, F5, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Reads and writes every stored setting. Getters always return a usable value, even when the
 * stored one is missing or bad, so callers never check for errors. Sanitisers run on save and
 * record a settings error when they refuse a value.
 */
final class Settings {

	public const OWNER_EMAIL    = 'perfda_owner_email';
	public const TRADE_ROLES    = 'perfda_trade_roles';
	public const RETENTION_DAYS = 'perfda_retention_days';
	public const KEEP_DATA      = Lifecycle::KEEP_DATA_OPTION;
	public const FORM_KEY       = 'perfda_form_key';

	/** Retention used when none is stored: the SPEC §9 default. */
	public const DEFAULT_RETENTION_DAYS = 90;

	/** Retention of 0 means "keep forever"; any other value must sit in this range. */
	public const MIN_RETENTION_DAYS = 7;
	public const MAX_RETENTION_DAYS = 3650;

	/** The capability the admin screens and actions check, unless a filter changes it. */
	public const DEFAULT_CAPABILITY = 'manage_woocommerce';

	/**
	 * The owner address: the stored one when it is a valid email, else the administrator email.
	 *
	 * @return string
	 */
	public static function owner_email(): string {
		$stored = get_option( self::OWNER_EMAIL, '' );
		if ( is_string( $stored ) && '' !== $stored && is_email( $stored ) ) {
			return $stored;
		}
		return (string) get_option( 'admin_email', '' );
	}

	/**
	 * The trade roles the owner ticked, in the order stored. A role that may no longer be granted
	 * (edited since it was ticked) is dropped here, so it is never offered or granted.
	 *
	 * @return string[]
	 */
	public static function trade_roles(): array {
		$stored = get_option( self::TRADE_ROLES, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$stored,
				static function ( $role ) {
					return is_string( $role ) && Roles::is_grantable( $role );
				}
			)
		);
	}

	/**
	 * Days a declined application is kept. 0 keeps them forever; otherwise 7 to 3650.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		$days = (int) get_option( self::RETENTION_DAYS, self::DEFAULT_RETENTION_DAYS );
		if ( 0 === $days ) {
			return 0;
		}
		return max( self::MIN_RETENTION_DAYS, min( self::MAX_RETENTION_DAYS, $days ) );
	}

	/**
	 * Whether the applications table and the options are kept on uninstall.
	 *
	 * @return bool
	 */
	public static function keep_data(): bool {
		return (bool) get_option( self::KEEP_DATA, 0 );
	}

	/**
	 * The secret that signs the form's time token. Made once, on first use, and never autoloaded.
	 *
	 * @return string
	 */
	public static function form_key(): string {
		$existing = get_option( self::FORM_KEY, '' );
		if ( is_string( $existing ) && '' !== $existing ) {
			return $existing;
		}
		$key = wp_generate_password( 64, true, true );
		add_option( self::FORM_KEY, $key, '', false );
		return (string) get_option( self::FORM_KEY, $key );
	}

	/**
	 * The capability that lets a user see and act on applications and settings.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfda_capability', self::DEFAULT_CAPABILITY );
	}

	/**
	 * Sanitiser for the owner address. An invalid value keeps the stored one and says so.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_owner_email( $value ): string {
		$clean = is_string( $value ) ? sanitize_email( $value ) : '';
		if ( '' !== $clean && is_email( $clean ) ) {
			return $clean;
		}
		add_settings_error( self::OWNER_EMAIL, self::OWNER_EMAIL, 'Enter a valid email address.' );
		return self::owner_email();
	}

	/**
	 * Sanitiser for the trade roles. Keeps each grantable role once; a refused role is dropped with
	 * the reason from Roles, so an administrator-level role can never be saved.
	 *
	 * @param mixed $value Submitted value.
	 * @return string[]
	 */
	public static function sanitize_trade_roles( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$kept = array();
		foreach ( $value as $role ) {
			if ( ! is_string( $role ) ) {
				continue;
			}
			if ( ! Roles::is_grantable( $role ) ) {
				add_settings_error( self::TRADE_ROLES, self::TRADE_ROLES, Roles::refusal_message( $role ) );
				continue;
			}
			$kept[ $role ] = $role;
		}
		return array_values( $kept );
	}

	/**
	 * Sanitiser for retention. 0 and 7 to 3650 are kept; anything else keeps the stored value and says so.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize_retention_days( $value ): int {
		$days = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false !== $days && ( 0 === $days || ( $days >= self::MIN_RETENTION_DAYS && $days <= self::MAX_RETENTION_DAYS ) ) ) {
			return $days;
		}
		add_settings_error( self::RETENTION_DAYS, self::RETENTION_DAYS, 'Choose 0, or between 7 and 3650 days.' );
		return self::retention_days();
	}

	/**
	 * Sanitiser for keep data: 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize_keep_data( $value ): int {
		return $value ? 1 : 0;
	}

	/**
	 * Stores the owner address. Expects a value already checked by sanitize_owner_email().
	 *
	 * @param string $email Valid email address.
	 */
	public static function set_owner_email( string $email ): void {
		update_option( self::OWNER_EMAIL, $email, false );
	}

	/**
	 * Stores the trade roles. Expects a list already checked by sanitize_trade_roles().
	 *
	 * @param string[] $roles Role slugs.
	 */
	public static function set_trade_roles( array $roles ): void {
		update_option( self::TRADE_ROLES, array_values( $roles ), false );
	}

	/**
	 * Stores the retention days. Expects a value already checked by sanitize_retention_days().
	 *
	 * @param int $days Days.
	 */
	public static function set_retention_days( int $days ): void {
		update_option( self::RETENTION_DAYS, $days, false );
	}

	/**
	 * Stores the keep-data flag.
	 *
	 * @param bool $keep Whether to keep data on uninstall.
	 */
	public static function set_keep_data( bool $keep ): void {
		update_option( self::KEEP_DATA, $keep ? 1 : 0, false );
	}
}
