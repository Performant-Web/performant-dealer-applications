<?php
/**
 * Approve and decline applications; the only code that creates or changes a user (SPEC §9, F3, F5, F8, §6 8).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Decisions go through Applications::decide(), which is true for exactly one of any number of
 * simultaneous callers, so a double click or two owners cannot approve twice.
 */
final class Approval {

	public const APPROVE_ACTION = 'perfda_approve';
	public const DECLINE_ACTION = 'perfda_decline';
	public const NOTICE_PREFIX  = 'perfda_notice_';

	/** Longest decline note, in characters. */
	public const NOTE_MAX = 500;

	/**
	 * Users this request created, so the approval email can mention the set-password email.
	 *
	 * @var array<int,true>
	 */
	private static array $created = array();

	/**
	 * Nonce action for one application's Approve and Decline buttons.
	 *
	 * @param int $id Application id.
	 */
	public static function nonce_action( int $id ): string {
		return 'perfda_decide_' . $id;
	}

	/**
	 * Hook the admin-post handlers. Called only in the admin.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::APPROVE_ACTION, array( self::class, 'handle_approve' ) );
		add_action( 'admin_post_' . self::DECLINE_ACTION, array( self::class, 'handle_decline' ) );
	}

	/**
	 * Approve one application from admin-post.php.
	 */
	public static function handle_approve(): void {
		$id = self::authorise_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorise_request().
		$role   = isset( $_POST['perfda_role'] ) ? sanitize_key( wp_unslash( (string) $_POST['perfda_role'] ) ) : '';
		$result = self::approve( $id, $role );
		self::finish( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * Decline one application from admin-post.php.
	 */
	public static function handle_decline(): void {
		$id = self::authorise_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorise_request().
		$note   = isset( $_POST['perfda_note'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['perfda_note'] ) ) : '';
		$result = self::decline( $id, mb_substr( $note, 0, self::NOTE_MAX ) );
		self::finish( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * Check the capability and the row's nonce; die with 403 otherwise.
	 *
	 * @return int The application id.
	 */
	private static function authorise_request(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- this is the verification.
		$id    = isset( $_POST['perfda_id'] ) ? absint( wp_unslash( $_POST['perfda_id'] ) ) : 0;
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable
		if ( ! $id || ! current_user_can( Settings::capability() ) || ! wp_verify_nonce( $nonce, self::nonce_action( $id ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		return $id;
	}

	/**
	 * Approve a pending application with a trade role.
	 *
	 * @param int    $id   Application id.
	 * @param string $role Trade role slug.
	 * @return array{ok:bool,message:string}
	 */
	public static function approve( int $id, string $role ): array {
		$application = Applications::get( $id );
		if ( null === $application ) {
			return self::result( false, __( 'Already decided.', 'performant-dealer-applications' ) );
		}
		$ticked = Settings::trade_roles();
		if ( ! Roles::is_trade_role( $role, $ticked ) ) {
			return self::result( false, Roles::refusal_message( $role, $ticked ) );
		}
		$allowed = apply_filters( 'perfda_application_is_approvable', true, $application );
		if ( is_wp_error( $allowed ) ) {
			return self::result( false, $allowed->get_error_message() );
		}
		if ( ! $allowed ) {
			return self::result( false, __( "This application can't be approved.", 'performant-dealer-applications' ) );
		}
		if ( ! Applications::decide( $id, 'approved' ) ) {
			return self::result( false, __( 'Already decided.', 'performant-dealer-applications' ) );
		}

		$user_id = self::grant( $application, $role );
		if ( is_wp_error( $user_id ) ) {
			Applications::revert_to_pending( $id );
			return self::result( false, $user_id->get_error_message() );
		}
		Applications::set_user_id( $id, $user_id );

		/**
		 * Fires once for each approved application, after the user has the role.
		 *
		 * @param int $user_id        The user who was created or given the role.
		 * @param int $application_id The application.
		 */
		do_action( 'perfda_after_approval', $user_id, $id );
		return self::result( true, __( 'Application approved.', 'performant-dealer-applications' ) );
	}

	/**
	 * Decline a pending application.
	 *
	 * @param int    $id   Application id.
	 * @param string $note The owner's message to the applicant, or ''. Emailed, never stored.
	 * @return array{ok:bool,message:string}
	 */
	public static function decline( int $id, string $note = '' ): array {
		if ( ! Applications::decide( $id, 'declined' ) ) {
			return self::result( false, __( 'Already decided.', 'performant-dealer-applications' ) );
		}
		/**
		 * Fires once for each declined application.
		 *
		 * @param int    $application_id The application.
		 * @param string $note           The owner's message to the applicant, or '' (bulk decline).
		 */
		do_action( 'perfda_after_decline', $id, $note );
		return self::result( true, __( 'Application declined.', 'performant-dealer-applications' ) );
	}

	/**
	 * Decline several applications; each id once.
	 *
	 * @param int[] $ids Application ids.
	 * @return int How many changed.
	 */
	public static function decline_many( array $ids ): int {
		$declined = 0;
		foreach ( array_unique( array_filter( array_map( 'absint', $ids ) ) ) as $id ) {
			if ( self::decline( $id )['ok'] ) {
				++$declined;
			}
		}
		return $declined;
	}

	/**
	 * Create the customer, or add the role to the existing user.
	 *
	 * Not wc_create_new_customer(): it also sends WooCommerce's own new-account email, and refuses an
	 * empty password when the store's "generate password" option is off (SPEC §15 1).
	 *
	 * @param array<string,mixed> $application The application row.
	 * @param string              $role        Trade role slug.
	 * @return int|\WP_Error The user id.
	 */
	private static function grant( array $application, string $role ) {
		$email    = (string) $application['email'];
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			$existing->add_role( $role );
			return (int) $existing->ID;
		}

		$parts = preg_split( '/\s+/', trim( (string) $application['name'] ), 2 );
		$first = is_array( $parts ) ? (string) ( $parts[0] ?? '' ) : '';
		$last  = is_array( $parts ) ? (string) ( $parts[1] ?? '' ) : '';

		$user_id = wp_insert_user(
			array(
				'user_login' => wc_create_new_customer_username(
					$email,
					array(
						'first_name' => $first,
						'last_name'  => $last,
					)
				),
				'user_email' => $email,
				'user_pass'  => wp_generate_password(),
				'role'       => 'customer',
				'first_name' => $first,
				'last_name'  => $last,
				'meta_input' => array(
					'billing_first_name' => $first,
					'billing_last_name'  => $last,
					'billing_company'    => (string) $application['company'],
					'billing_phone'      => (string) $application['phone'],
					'billing_email'      => $email,
				),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		( new \WP_User( $user_id ) )->add_role( $role );
		self::$created[ (int) $user_id ] = true;
		wp_new_user_notification( $user_id, null, 'user' );
		return (int) $user_id;
	}

	/**
	 * Whether this request's approval created the user (rather than adding the role to an existing one).
	 *
	 * @param int $user_id User id.
	 */
	public static function created_user( int $user_id ): bool {
		return isset( self::$created[ $user_id ] );
	}

	/**
	 * Remember a message for the current user's next list view.
	 *
	 * @param string $type    success or error.
	 * @param string $message Plain text.
	 */
	public static function flash( string $type, string $message ): void {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			300
		);
	}

	/**
	 * Read and clear the current user's message.
	 *
	 * @return array{type:string,message:string}|null
	 */
	public static function take_flash(): ?array {
		$key   = self::NOTICE_PREFIX . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return null;
		}
		delete_transient( $key );
		return array(
			'type'    => 'error' === ( $flash['type'] ?? '' ) ? 'error' : 'success',
			'message' => (string) ( $flash['message'] ?? '' ),
		);
	}

	/**
	 * Save the message and go back to the list (303).
	 *
	 * @param string $type    success or error.
	 * @param string $message Plain text.
	 */
	private static function finish( string $type, string $message ): void {
		self::flash( $type, $message );
		wp_safe_redirect( add_query_arg( 'page', 'perfda-applications', admin_url( 'admin.php' ) ), 303 );
		exit;
	}

	/**
	 * Shape of every outcome.
	 *
	 * @param bool   $ok      Whether it worked.
	 * @param string $message Plain text.
	 * @return array{ok:bool,message:string}
	 */
	private static function result( bool $ok, string $message ): array {
		return array(
			'ok'      => $ok,
			'message' => $message,
		);
	}
}
