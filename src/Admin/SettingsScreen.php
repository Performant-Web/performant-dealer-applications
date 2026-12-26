<?php
/**
 * The Settings tab on WooCommerce → Dealer Applications: owner address, trade roles, retention and
 * keep data (SPEC §9, F5, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Admin;

use Performant\DealerApplications\Diagnostics;
use Performant\DealerApplications\Roles;
use Performant\DealerApplications\Settings;

/**
 * Registers the options with the Settings API, so options.php checks the nonce and the capability and
 * saves them through each option's sanitiser. Prints the form; the tab itself is chosen by ApplicationsScreen.
 */
final class SettingsScreen {

	/** The option group the form posts; options.php only accepts options registered under it. */
	public const GROUP = 'perfda_settings';

	/**
	 * Hook the option registration. Called only in the admin, before options.php handles a save.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
	}

	/**
	 * Register each option with its sanitiser. Not exposed to the REST API.
	 */
	public static function register_settings(): void {
		$options = array(
			Settings::OWNER_EMAIL    => array( 'string', 'sanitize_owner_email' ),
			Settings::TRADE_ROLES    => array( 'array', 'sanitize_trade_roles' ),
			Settings::RETENTION_DAYS => array( 'integer', 'sanitize_retention_days' ),
			Settings::KEEP_DATA      => array( 'integer', 'sanitize_keep_data' ),
		);
		foreach ( $options as $name => $spec ) {
			register_setting(
				self::GROUP,
				$name,
				array(
					'type'              => $spec[0],
					'sanitize_callback' => array( Settings::class, $spec[1] ),
					'show_in_rest'      => false,
				)
			);
		}
	}

	/**
	 * Print the form. Errors from the last save show above it.
	 */
	public static function render(): void {
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';
		self::owner_row();
		self::trade_roles_row();
		self::retention_row();
		self::keep_data_row();
		echo '</table>';
		submit_button();
		echo '</form>';
		Diagnostics::render_box();
	}

	/**
	 * The address new applications are sent to.
	 */
	private static function owner_row(): void {
		$control = sprintf(
			'<input type="email" class="regular-text" id="perfda_owner_email" name="perfda_owner_email" value="%s" />',
			esc_attr( Settings::owner_email() )
		);
		self::row(
			'perfda_owner_email',
			__( 'Send new applications to', 'performant-dealer-applications' ),
			$control,
			''
		);
	}

	/**
	 * One checkbox per role that may be given to a dealer; none ticked by default. With no choices, the
	 * cause and the fix are shown instead of an empty list.
	 */
	private static function trade_roles_row(): void {
		$choices = Roles::choices();
		if ( empty( $choices ) ) {
			$control = '<p>' . esc_html__( 'No role can be given to dealers. Add a role without admin rights, for example with a role editor, or tick Customer.', 'performant-dealer-applications' ) . '</p>';
			self::row( '', __( 'Trade roles', 'performant-dealer-applications' ), $control, '' );
			return;
		}

		$ticked = Settings::trade_roles();
		$boxes  = '';
		foreach ( $choices as $slug => $name ) {
			$boxes .= sprintf(
				'<label><input type="checkbox" name="perfda_trade_roles[]" value="%s"%s /> %s</label><br />',
				esc_attr( (string) $slug ),
				checked( in_array( (string) $slug, $ticked, true ), true, false ),
				esc_html( (string) $name )
			);
		}
		$help    = __( 'Approved dealers get the WooCommerce Customer role and the role you choose. Roles that can manage the site are not listed.', 'performant-dealer-applications' );
		$control = '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Trade roles', 'performant-dealer-applications' ) . '</legend>'
			. $boxes . '<p class="description">' . esc_html( $help ) . '</p></fieldset>';
		self::row( '', __( 'Trade roles', 'performant-dealer-applications' ), $control, '' );
	}

	/**
	 * Days a declined application is kept. 0 keeps them until they are deleted.
	 */
	private static function retention_row(): void {
		$control = sprintf(
			'<input type="number" class="small-text" id="perfda_retention_days" name="perfda_retention_days" value="%d" min="0" max="%d" step="1" /> %s',
			Settings::retention_days(),
			Settings::MAX_RETENTION_DAYS,
			esc_html__( 'days', 'performant-dealer-applications' )
		);
		self::row(
			'perfda_retention_days',
			__( 'Delete declined applications after', 'performant-dealer-applications' ),
			$control,
			__( '0 keeps them until you delete them.', 'performant-dealer-applications' )
		);
	}

	/**
	 * Whether the table and the options survive deleting the plugin. Off by default.
	 */
	private static function keep_data_row(): void {
		$control = sprintf(
			'<label><input type="checkbox" name="perfda_keep_data" value="1"%s /> %s</label>',
			checked( Settings::keep_data(), true, false ),
			esc_html__( 'Keep data when the plugin is deleted', 'performant-dealer-applications' )
		);
		self::row( '', __( 'Keep data', 'performant-dealer-applications' ), $control, '' );
	}

	/**
	 * One table row: a label, the control and an optional help line.
	 *
	 * @param string $id      The control's id, or '' when the control is a group of its own.
	 * @param string $label   Visible label.
	 * @param string $control HTML of the control; already escaped.
	 * @param string $help    Help text, escaped here; '' for none.
	 */
	private static function row( string $id, string $label, string $control, string $help ): void {
		$th = '' === $id
			? '<span>' . esc_html( $label ) . '</span>'
			: '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<tr><th scope="row">' . $th . '</th><td>' . $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each control is escaped where it is built.
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}
}
