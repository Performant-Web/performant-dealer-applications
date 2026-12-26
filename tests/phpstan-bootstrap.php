<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\DealerApplications
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-dealer-applications/performant-dealer-applications.php' );

if ( ! function_exists( 'wc_create_new_customer_username' ) ) {
	/**
	 * WooCommerce's username builder, which PHPStan can't see.
	 *
	 * @param string              $email    Email.
	 * @param array<string,mixed> $new_user Name parts.
	 * @param string              $suffix   Suffix.
	 */
	function wc_create_new_customer_username( $email, $new_user = array(), $suffix = '' ): string {
		return '';
	}
}
