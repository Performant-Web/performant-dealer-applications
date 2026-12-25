<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\DealerApplications
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfda_like  = '%' . $wpdb->esc_like( 'perfda' ) . '%';
$perfda_found = array();
$perfda_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfda_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfda_found[] = $where . ':' . $name;
	}
};

$perfda_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfda_sites as $perfda_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfda_site );
	}
	$perfda_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfda_like ) );
	$perfda_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfda_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfda_hooks ) {
		foreach ( array_keys( (array) $perfda_hooks ) as $perfda_hook ) {
			if ( false !== strpos( (string) $perfda_hook, 'perfda' ) ) {
				$perfda_found[] = 'cron:' . $perfda_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfda_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfda' ) . '%' ) );
	$perfda_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfda_groups ) ) ) ) {
		$perfda_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfda_groups} WHERE slug LIKE %s", $perfda_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfda_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfda_like ) );
}
$perfda_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfda_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfda*' ) as $perfda_path ) {
	$perfda_found[] = 'uploads:' . basename( (string) $perfda_path );
}

$perfda_found = array_values( array_unique( $perfda_found ) );
sort( $perfda_found );
echo wp_json_encode( $perfda_found );
