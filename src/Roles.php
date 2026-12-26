<?php
/**
 * The one rule for which roles a dealer may be given (SPEC F5, §6 2).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Decides whether a role may be offered and granted. Pure functions: no output, no exceptions.
 *
 * A role is refused when it has any capability that lets a user run the site, manage other users,
 * or manage the store. The list is wider than SPEC §6 2 strictly needs, on purpose: a trade customer
 * needs none of these, and a role that has one of them is an administrator in all but name.
 */
final class Roles {

	/** Capabilities that make a role administrator-level. A role with any of them set true is refused. */
	const FORBIDDEN_CAPS = array(
		'manage_options',
		'edit_users',
		'promote_users',
		'install_plugins',
		'activate_plugins',
		'edit_plugins',
		'delete_users',
		'create_users',
		'manage_network',
		'manage_sites',
		'update_core',
		'unfiltered_html',
		'manage_woocommerce',
	);

	const ADMINISTRATOR = 'administrator';

	/**
	 * Whether a role may be given to a dealer.
	 *
	 * @param string $role Role slug.
	 * @return bool
	 */
	public static function is_grantable( $role ) {
		if ( self::ADMINISTRATOR === $role ) {
			return false;
		}
		$wp_role = get_role( $role );
		if ( null === $wp_role ) {
			return false;
		}
		foreach ( self::FORBIDDEN_CAPS as $cap ) {
			if ( ! empty( $wp_role->capabilities[ $cap ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The roles the owner may tick as trade roles: slug => translated name, in WordPress's order.
	 *
	 * A filter may remove roles, but the result is checked again, so it can never add a forbidden one.
	 *
	 * @return array<string,string>
	 */
	public static function choices() {
		$choices = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( self::is_grantable( $slug ) ) {
				$choices[ $slug ] = $name;
			}
		}

		$filtered = apply_filters( 'perfda_trade_role_choices', $choices );
		if ( ! is_array( $filtered ) ) {
			return array();
		}
		return array_filter(
			$filtered,
			static function ( $slug ) {
				return self::is_grantable( (string) $slug );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Whether a role is one of the owner's ticked trade roles and may still be granted right now.
	 *
	 * Checked at the moment of the call, so a role edited after it was ticked is refused.
	 *
	 * @param string   $role   Role slug.
	 * @param string[] $ticked Trade roles the owner has ticked in Settings.
	 * @return bool
	 */
	public static function is_trade_role( $role, array $ticked ) {
		return in_array( $role, $ticked, true ) && self::is_grantable( $role );
	}

	/**
	 * The plain-text reason a role was refused. Checked in this order: missing, forbidden, nothing ticked, not ticked.
	 *
	 * @param string   $role   Role slug.
	 * @param string[] $ticked Trade roles the owner has ticked in Settings.
	 * @return string
	 */
	public static function refusal_message( $role, array $ticked = array() ) {
		if ( null === get_role( $role ) ) {
			return 'This role does not exist on this site.';
		}
		if ( ! self::is_grantable( $role ) ) {
			return "This role can't be given to a dealer: it can manage the site.";
		}
		if ( empty( $ticked ) ) {
			return 'Choose a trade role in Settings first.';
		}
		return 'This role is not one of your trade roles.';
	}
}
