<?php
/**
 * Editor script dependencies for the Dealer application block, written by hand (no build step).
 *
 * @package Performant\DealerApplications
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
	'version'      => PERFDA_VERSION,
);
