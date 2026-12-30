<?php
/**
 * Plugin entry point.
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Form::register();
		Submission::register();
		Mailer::register();
		Privacy::register();
		Diagnostics::register();
		add_action( Retention::HOOK, array( Retention::class, 'run' ) );
		if ( is_admin() ) {
			Approval::register();
			Admin\ApplicationsScreen::register();
			Admin\SettingsScreen::register();
			Admin\CsvExport::register();
			add_action( 'admin_post_perfda_resend', array( Mailer::class, 'handle_resend' ) );
		}

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfda_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFDA_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFDA_FILE, true );
		}
	}
}
