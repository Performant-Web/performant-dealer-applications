<?php
/**
 * Uninstall: removes what the plugin stores, unless "keep data" is ticked (SPEC §14). The list of
 * what is stored lives in Lifecycle, so this file only loads it.
 *
 * @package Performant\DealerApplications
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// Lifecycle needs PHP 8: on older PHP, leave the data rather than fail.
if ( version_compare( PHP_VERSION, Performant\DealerApplications\Requirements::MIN_PHP, '<' ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DealerApplications\Autoloader::register( __DIR__ . '/src' );

Performant\DealerApplications\Lifecycle::uninstall();
