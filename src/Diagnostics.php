<?php
/**
 * Copy diagnostics (CORE C8): the support text, its Site Health section and two status tests.
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Builds a plain-text block of facts about the site and the plugin. It holds no name, email, phone,
 * message, owner address or secret (SPEC §13); the log lines carry ids and counts only. Nothing is sent
 * anywhere: the owner copies the text and pastes it into a support request.
 */
final class Diagnostics {

	/** Handle of the small copy-button script. */
	public const SCRIPT = 'perfda-diagnostics';

	/** Log lines shown. */
	public const LOG_LINES = 20;

	/**
	 * Hook Site Health. Cheap: nothing runs until Site Health asks.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
		add_filter( 'site_status_tests', array( self::class, 'add_tests' ) );
	}

	/**
	 * The diagnostics as `key: value` lines.
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::facts() as $key => $value ) {
			$lines[] = $key . ': ' . $value;
		}
		foreach ( self::problems() as $problem ) {
			$lines[] = 'problem: ' . $problem['cause'] . ' ' . $problem['fix'];
		}
		foreach ( self::log_lines() as $line ) {
			$lines[] = 'log: ' . $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Label and value pairs; keys are the labels in the text.
	 *
	 * @return array<string,string>
	 */
	public static function facts(): array {
		global $wpdb;
		$counts = Applications::counts();
		$next   = wp_next_scheduled( Retention::HOOK );
		$url    = wp_parse_url( home_url() );
		return array(
			'WordPress'                  => get_bloginfo( 'version' ),
			'PHP'                        => PHP_VERSION,
			'Database server'            => $wpdb->db_server_info(),
			'Web server'                 => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
			'WooCommerce'                => defined( 'WC_VERSION' ) ? WC_VERSION : 'not active',
			'Plugin version'             => PERFDA_VERSION,
			'perfda_db_version'          => (string) get_option( Lifecycle::VERSION_OPTION, 'none' ),
			'Multisite'                  => is_multisite() ? 'yes' : 'no',
			'Theme'                      => self::theme(),
			'Active plugins'             => self::plugins(),
			'Home URL'                   => ( $url['scheme'] ?? '' ) . '://' . ( $url['host'] ?? '' ),
			'Owner address'              => self::owner_state(),
			'Trade roles'                => implode( ', ', Settings::trade_roles() ),
			'Retention days'             => (string) Settings::retention_days(),
			'Keep data'                  => Settings::keep_data() ? 'yes' : 'no',
			'Capability'                 => Settings::capability(),
			'Applications'               => sprintf( 'pending %d, approved %d, declined %d', $counts['pending'], $counts['approved'], $counts['declined'] ),
			'Application cap reached'    => $counts['all'] >= Applications::CAP ? 'yes' : 'no',
			'Applications, email failed' => (string) Applications::count_mail_failed(),
			'Next retention run (UTC)'   => $next ? gmdate( 'Y-m-d H:i', $next ) : 'not scheduled',
		);
	}

	/**
	 * The two Site Health problems, each with its cause and fix.
	 *
	 * @return array<string,array{title:string,status:string,cause:string,fix:string}>
	 */
	public static function problems(): array {
		$found = array();
		if ( array() === Settings::trade_roles() ) {
			$found['roles'] = array(
				'title'  => __( 'Dealer applications cannot be approved yet', 'performant-dealer-applications' ),
				'status' => 'recommended',
				'cause'  => __( 'No trade role is chosen, so Approve is turned off.', 'performant-dealer-applications' ),
				'fix'    => __( 'Choose a trade role in WooCommerce → Dealer Applications → Settings.', 'performant-dealer-applications' ),
			);
		}
		if ( Applications::is_full() ) {
			$found['full'] = array(
				'title'  => __( 'Dealer applications are closed', 'performant-dealer-applications' ),
				'status' => 'critical',
				'cause'  => sprintf(
					/* translators: %s: the row cap, formatted. */
					__( 'The list holds %s applications, so the form refuses new ones.', 'performant-dealer-applications' ),
					number_format_i18n( Applications::CAP )
				),
				'fix'    => __( 'Delete declined applications in WooCommerce → Dealer Applications.', 'performant-dealer-applications' ),
			);
		}
		return $found;
	}

	/**
	 * Add the section to Site Health → Info.
	 *
	 * @param mixed $info Sections so far.
	 * @return mixed
	 */
	public static function add_section( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( self::facts() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label'   => $label,
				'value'   => $value,
				'private' => false,
			);
		}
		$info['performant-dealer-applications'] = array(
			'label'  => 'Performant Dealer Applications',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Register the two direct tests.
	 *
	 * @param mixed $tests Tests so far.
	 * @return mixed
	 */
	public static function add_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct']['perfda_roles'] = array(
			'label' => 'Dealer applications can be approved',
			'test'  => fn() => self::test_result( 'roles' ),
		);
		$tests['direct']['perfda_full']  = array(
			'label' => 'Dealer applications are open',
			'test'  => fn() => self::test_result( 'full' ),
		);
		return $tests;
	}

	/**
	 * One Site Health result in the shape the page expects.
	 *
	 * @param string $key `roles` or `full`.
	 * @return array<string,mixed>
	 */
	public static function test_result( string $key ): array {
		$problems = self::problems();
		$badge    = array(
			'label' => __( 'Dealer Applications', 'performant-dealer-applications' ),
			'color' => 'blue',
		);
		if ( isset( $problems[ $key ] ) ) {
			$p       = $problems[ $key ];
			$fix_url = admin_url( 'admin.php?page=perfda-applications&tab=settings' );
			$fix     = 'roles' === $key
				? '<a href="' . esc_url( $fix_url ) . '">' . esc_html( $p['fix'] ) . '</a>'
				: esc_html( $p['fix'] );
			return array(
				'label'       => $p['title'],
				'status'      => $p['status'],
				'badge'       => $badge,
				'description' => '<p>' . esc_html( $p['cause'] ) . '</p>',
				'actions'     => '<p>' . $fix . '</p>',
				'test'        => 'perfda_' . $key,
			);
		}
		return array(
			'label'       => __( 'Dealer applications are set up.', 'performant-dealer-applications' ),
			'status'      => 'good',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'Dealer applications are set up.', 'performant-dealer-applications' ) . '</p>',
			'actions'     => '',
			'test'        => 'perfda_' . $key,
		);
	}

	/**
	 * The box on the Settings tab: heading, sentence, read-only text and a Copy button. Enqueues the
	 * script here, so it loads on this tab only.
	 */
	public static function render_box(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/diagnostics.js', PERFDA_FILE ), array(), PERFDA_VERSION, true );
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-dealer-applications' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into a support request. It contains no personal data.', 'performant-dealer-applications' ) . '</p>';
		echo '<p><label for="perfda_diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-dealer-applications' ) . '</label>';
		echo '<textarea id="perfda_diagnostics" class="large-text code" rows="12" readonly="readonly">' . esc_textarea( self::text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfda_copy_diagnostics" hidden>' . esc_html__( 'Copy', 'performant-dealer-applications' ) . '</button></p>';
	}

	/**
	 * The newest log lines, oldest of them first.
	 *
	 * @return string[]
	 */
	private static function log_lines(): array {
		$lines = array();
		foreach ( array_slice( EventLog::all(), -self::LOG_LINES ) as $entry ) {
			$data = array();
			foreach ( $entry[2] as $key => $value ) {
				$data[] = sanitize_key( (string) $key ) . '=' . preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $value );
			}
			$lines[] = gmdate( 'Y-m-d H:i:s', (int) $entry[0] ) . ' ' . $entry[1] . ' ' . implode( ' ', $data );
		}
		return $lines;
	}

	/**
	 * Whether the owner address is set, unset or invalid; never the address.
	 */
	private static function owner_state(): string {
		$stored = get_option( Settings::OWNER_EMAIL, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return 'not set';
		}
		return is_email( $stored ) ? 'set' : 'invalid';
	}

	/**
	 * Active theme, name and version.
	 */
	private static function theme(): string {
		$theme = wp_get_theme();
		return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
	}

	/**
	 * Active plugins, name and version only.
	 */
	private static function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$out    = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( '; ', $out );
	}
}
