<?php
/**
 * Plugin Name:       Performant Dealer Applications
 * Description:       A become-a-dealer form for WooCommerce. You approve or decline each application, and approval gives the customer a trade role.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-dealer-applications
 *
 * @package Performant\DealerApplications
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFDA_VERSION', '0.1.0' );
define( 'PERFDA_FILE', __FILE__ );
define( 'PERFDA_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\DealerApplications\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\DealerApplications\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DealerApplications\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\DealerApplications\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\DealerApplications\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\DealerApplications\Plugin::class, 'boot' ) );
