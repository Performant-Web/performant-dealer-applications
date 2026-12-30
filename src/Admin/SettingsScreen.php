<?php
/**
 * The Settings tab on WooCommerce → Dealer Applications: owner address, trade roles, retention and
 * keep data (SPEC §9, F5, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Admin;

use Performant\DealerApplications\CustomFields;
use Performant\DealerApplications\Diagnostics;
use Performant\DealerApplications\EmailTemplates;
use Performant\DealerApplications\Roles;
use Performant\DealerApplications\Settings;

/**
 * Registers the options with the Settings API, so options.php checks the nonce and the capability and
 * saves them through each option's sanitiser. Prints the form; the tab itself is chosen by ApplicationsScreen.
 */
final class SettingsScreen {

	/** The option group the form posts; options.php only accepts options registered under it. */
	public const GROUP = 'perfda_settings';

	/** The admin-post action that resets one email to its built-in text. */
	public const RESET_ACTION = 'perfda_reset_email';

	/**
	 * Hook the option registration. Called only in the admin, before options.php handles a save.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_post_' . self::RESET_ACTION, array( self::class, 'handle_reset' ) );
		add_filter( 'pre_update_option_' . EmailTemplates::OPTION, array( self::class, 'keep_templates_off_autoload' ) );
		add_filter( 'pre_update_option_' . CustomFields::OPTION, array( self::class, 'keep_fields_off_autoload' ) );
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
		register_setting(
			self::GROUP,
			EmailTemplates::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( EmailTemplates::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
		register_setting(
			self::GROUP,
			CustomFields::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( CustomFields::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Create the definitions option with autoload off on the first save, as for the templates.
	 *
	 * @param mixed $value The sanitised value about to be saved.
	 * @return mixed The same value.
	 */
	public static function keep_fields_off_autoload( $value ) {
		add_option( CustomFields::OPTION, $value, '', false );
		return $value;
	}

	/**
	 * Five fixed slots for the extra questions, prefilled from the saved definitions.
	 */
	private static function custom_fields_rows(): void {
		$saved = CustomFields::definitions();
		$ids   = array_keys( $saved );
		for ( $i = 0; $i < CustomFields::MAX; $i++ ) {
			$id    = $ids[ $i ] ?? '';
			$field = $saved[ $id ] ?? array(
				'label'     => '',
				'required'  => false,
				'multiline' => false,
			);
			$name  = CustomFields::OPTION . '[' . $i . ']';
			$input = 'perfda_field_' . $i;
			$html  = sprintf(
				'<input type="hidden" name="%1$s[id]" value="%2$s" /><input type="text" class="regular-text" id="%3$s" name="%1$s[label]" value="%4$s" maxlength="%5$d" /> <label><input type="checkbox" name="%1$s[required]" value="1"%6$s /> %7$s</label> <label><input type="checkbox" name="%1$s[multiline]" value="1"%8$s /> %9$s</label>',
				esc_attr( $name ),
				esc_attr( (string) $id ),
				esc_attr( $input ),
				esc_attr( $field['label'] ),
				CustomFields::LABEL_MAX,
				checked( $field['required'], true, false ),
				esc_html__( 'Required', 'performant-dealer-applications' ),
				checked( $field['multiline'], true, false ),
				esc_html__( 'Several lines', 'performant-dealer-applications' )
			);
			/* translators: %d: slot number, 1 to 5. */
			self::row( $input, sprintf( __( 'Question %d', 'performant-dealer-applications' ), $i + 1 ), $html, '' );
		}
	}

	/**
	 * On the first save, create the templates option with autoload off, as the other options are. It
	 * stores the value itself; update_option()'s own add then finds it there and changes nothing.
	 *
	 * @param mixed $value The sanitised value about to be saved.
	 * @return mixed The same value.
	 */
	public static function keep_templates_off_autoload( $value ) {
		add_option( EmailTemplates::OPTION, $value, '', false );
		return $value;
	}

	/**
	 * Remove one kind from the saved templates, then go back to the Settings tab.
	 */
	public static function handle_reset(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below, per kind.
		$kind  = isset( $_REQUEST['kind'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['kind'] ) ) : '';
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		// phpcs:enable
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, self::RESET_ACTION . '_' . $kind ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		if ( ! in_array( $kind, EmailTemplates::KINDS, true ) ) {
			wp_die( esc_html__( 'Unknown email.', 'performant-dealer-applications' ), '', array( 'response' => 400 ) );
		}
		$all = get_option( EmailTemplates::OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $kind ] ) ) {
			unset( $all[ $kind ] );
			update_option( EmailTemplates::OPTION, $all );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => ApplicationsScreen::SLUG,
					'tab'          => 'settings',
					'perfda_reset' => $kind,
				),
				admin_url( 'admin.php' )
			),
			303
		);
		exit;
	}

	/**
	 * Print the form. Errors from the last save show above it.
	 */
	public static function render(): void {
		settings_errors();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses whether to print a notice.
		if ( isset( $_GET['perfda_reset'] ) && in_array( sanitize_key( wp_unslash( (string) $_GET['perfda_reset'] ) ), EmailTemplates::KINDS, true ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Email reset to the default.', 'performant-dealer-applications' ) . '</p></div>';
		}
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';
		self::owner_row();
		self::trade_roles_row();
		self::retention_row();
		self::keep_data_row();
		echo '</table>';
		echo '<h2>' . esc_html__( 'Extra form fields', 'performant-dealer-applications' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Up to 5 extra questions, shown after the message. Answers are plain text, up to 1,000 characters.', 'performant-dealer-applications' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		self::custom_fields_rows();
		echo '</table>';
		echo '<h2>' . esc_html__( 'Emails', 'performant-dealer-applications' ) . '</h2><table class="form-table" role="presentation">';
		foreach ( self::email_kinds() as $kind => $meta ) {
			self::email_row( $kind, $meta[0], $meta[1] );
		}
		echo '</table>';
		submit_button();
		echo '</form>';
		Diagnostics::render_box();
	}

	/**
	 * The three emails: label and what is always added below the owner's text.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function email_kinds(): array {
		return array(
			'owner'    => array(
				__( 'Email to you about a new application', 'performant-dealer-applications' ),
				__( "The applicant's details and a link to review it are added below.", 'performant-dealer-applications' ),
			),
			'approved' => array(
				__( 'Approval email', 'performant-dealer-applications' ),
				__( 'The login link, and for a new account the set-password note, are added below.', 'performant-dealer-applications' ),
			),
			'declined' => array(
				__( 'Decline email', 'performant-dealer-applications' ),
				__( 'Your note to the applicant, if you type one, is added below.', 'performant-dealer-applications' ),
			),
		);
	}

	/**
	 * Subject, body and Reset link of one email, prefilled with the saved text or the built-in text.
	 *
	 * @param string $kind  owner, approved or declined.
	 * @param string $label Row label.
	 * @param string $added What is always added after the template.
	 */
	private static function email_row( string $kind, string $label, string $added ): void {
		$defaults = EmailTemplates::defaults( $kind );
		$saved    = EmailTemplates::saved( $kind ) ?? array(
			'subject' => '',
			'body'    => '',
		);
		$subject  = '' !== $saved['subject'] ? $saved['subject'] : $defaults['subject'];
		$body     = '' !== $saved['body'] ? $saved['body'] : $defaults['body'];
		$name     = EmailTemplates::OPTION . '[' . $kind . ']';
		$reset    = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::RESET_ACTION,
					'kind'   => $kind,
				),
				admin_url( 'admin-post.php' )
			),
			self::RESET_ACTION . '_' . $kind
		);

		$control  = sprintf(
			'<p><label for="perfda_%1$s_subject">%2$s</label><br /><input type="text" class="regular-text" id="perfda_%1$s_subject" name="%3$s[subject]" value="%4$s" maxlength="%5$d" /></p>',
			esc_attr( $kind ),
			esc_html__( 'Subject', 'performant-dealer-applications' ),
			esc_attr( $name ),
			esc_attr( $subject ),
			EmailTemplates::MAX_SUBJECT
		);
		$control .= sprintf(
			'<p><label for="perfda_%1$s_body">%2$s</label><br /><textarea class="large-text" rows="8" id="perfda_%1$s_body" name="%3$s[body]">%4$s</textarea></p>',
			esc_attr( $kind ),
			esc_html__( 'Message', 'performant-dealer-applications' ),
			esc_attr( $name ),
			esc_textarea( $body )
		);
		$control .= '<p class="description">' . esc_html__( 'Placeholders: {name}, {company}, {site}.', 'performant-dealer-applications' ) . ' ' . esc_html( $added ) . '</p>';
		$control .= '<p><a href="' . esc_url( $reset ) . '">' . esc_html__( 'Reset to default', 'performant-dealer-applications' ) . '</a></p>';
		self::row( '', $label, $control, '' );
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
