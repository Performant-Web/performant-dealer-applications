<?php
/**
 * The three plain-text emails: to the owner on a new application, to the applicant on approval
 * or decline (SPEC §9, F4).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Each email is built only from its own application row (SPEC §6 4) and sent through the site's own
 * wp_mail(), so the site's mail setup and the wp_mail filter apply (no outside service, §13).
 */
final class Mailer {

	/**
	 * Hook the three emails to the decisions and the new application.
	 */
	public static function register(): void {
		add_action( 'perfda_application_created', array( self::class, 'on_created' ) );
		add_action( 'perfda_after_approval', array( self::class, 'on_approved' ), 10, 2 );
		add_action( 'perfda_after_decline', array( self::class, 'on_declined' ), 10, 2 );
	}

	/**
	 * Email the owner about a new application.
	 *
	 * @param int $id Application id.
	 */
	public static function on_created( $id ): void {
		$application = Applications::just_inserted( (int) $id );
		if ( null !== $application ) {
			self::send_owner_email( $application );
		}
	}

	/**
	 * Build and send the owner email for an application.
	 *
	 * @param array<string,mixed> $application The row.
	 */
	private static function send_owner_email( array $application ): bool {
		$name    = self::line( $application['name'] );
		$company = self::line( $application['company'] );
		$subject = '' === $company
			/* translators: %s: applicant name. */
			? sprintf( __( 'New dealer application: %s', 'performant-dealer-applications' ), $name )
			/* translators: 1: applicant name, 2: company. */
			: sprintf( __( 'New dealer application: %1$s (from %2$s)', 'performant-dealer-applications' ), $name, $company );

		$lines = array(
			/* translators: %s: applicant name. */
			sprintf( __( 'Name: %s', 'performant-dealer-applications' ), $name ),
			/* translators: %s: company. */
			sprintf( __( 'Company: %s', 'performant-dealer-applications' ), $company ),
			/* translators: %s: applicant email. */
			sprintf( __( 'Email: %s', 'performant-dealer-applications' ), self::line( $application['email'] ) ),
			/* translators: %s: phone. */
			sprintf( __( 'Phone: %s', 'performant-dealer-applications' ), self::line( $application['phone'] ) ),
			/* translators: %s: the applicant's message. */
			sprintf( __( 'Message: %s', 'performant-dealer-applications' ), self::text( $application['message'] ) ),
		);
		foreach ( (array) ( $application['extra'] ?? array() ) as $answer ) {
			if ( is_array( $answer ) ) {
				$lines[] = self::line( $answer['label'] ?? '' ) . ': ' . self::text( $answer['value'] ?? '' );
			}
		}
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: link to the applications screen. */
			__( 'Review it: %s', 'performant-dealer-applications' ),
			admin_url( 'admin.php?page=perfda-applications&status=pending' )
		);
		$details = implode( "\n", $lines );
		$saved   = EmailTemplates::saved( 'owner' );
		if ( null !== $saved ) {
			$subject = '' !== $saved['subject'] ? EmailTemplates::render( $saved['subject'], $application ) : $subject;
			// The details and the review link are always added (F4).
			$details = '' !== $saved['body'] ? EmailTemplates::render( $saved['body'], $application ) . "\n\n" . $details : $details;
		}
		return self::send( (int) $application['id'], 'owner', Settings::owner_email(), $subject, $details );
	}

	/**
	 * Tell the applicant they are approved.
	 *
	 * @param int $user_id The user who was created or given the role.
	 * @param int $id      Application id.
	 */
	public static function on_approved( $user_id, $id = 0 ): void {
		$application = Applications::get( (int) $id );
		if ( null !== $application ) {
			self::send_approved_email( $application, Approval::created_user( (int) $user_id ) );
		}
	}

	/**
	 * Build and send the approval email.
	 *
	 * @param array<string,mixed> $application  The row.
	 * @param bool                $set_password Whether to say a set-password email follows.
	 */
	private static function send_approved_email( array $application, bool $set_password ): bool {
		$site    = self::site_name();
		$account = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url();
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your dealer application at %s is approved', 'performant-dealer-applications' ), $site );
		$saved   = EmailTemplates::saved( 'approved' );
		if ( null !== $saved && '' !== $saved['subject'] ) {
			$subject = EmailTemplates::render( $saved['subject'], $application );
		}
		if ( null !== $saved && '' !== $saved['body'] ) {
			/* translators: %s: account page link. */
			$body = EmailTemplates::render( $saved['body'], $application ) . "\n\n" . sprintf( __( 'You can log in at %s.', 'performant-dealer-applications' ), $account );
		} else {
			$body = self::greeting( $application ) . sprintf(
				/* translators: 1: site name, 2: account page link. */
				__( 'Your application for a trade account at %1$s is approved. You can log in at %2$s.', 'performant-dealer-applications' ),
				$site,
				$account
			);
		}
		if ( $set_password ) {
			$body .= ' ' . __( 'We have sent you a separate email to set your password.', 'performant-dealer-applications' );
		}
		return self::send( (int) $application['id'], 'approved', (string) $application['email'], $subject, $body );
	}

	/**
	 * Tell the applicant they are declined, with the owner's note when one was typed.
	 *
	 * @param int    $id   Application id.
	 * @param string $note The owner's message to the applicant, or ''.
	 */
	public static function on_declined( $id, $note = '' ): void {
		$application = Applications::get( (int) $id );
		if ( null !== $application ) {
			self::send_declined_email( $application, (string) $note );
		}
	}

	/**
	 * Build and send the decline email.
	 *
	 * @param array<string,mixed> $application The row.
	 * @param string              $note        The owner's message, or ''.
	 */
	private static function send_declined_email( array $application, string $note ): bool {
		$site = self::site_name();
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your dealer application at %s', 'performant-dealer-applications' ), $site );
		$saved   = EmailTemplates::saved( 'declined' );
		if ( null !== $saved && '' !== $saved['subject'] ) {
			$subject = EmailTemplates::render( $saved['subject'], $application );
		}
		$custom = null !== $saved && '' !== $saved['body'];
		$body   = $custom
			? EmailTemplates::render( $saved['body'], $application )
			: self::greeting( $application ) . sprintf(
				/* translators: %s: site name. */
				__( 'Thank you for applying for a trade account at %s. We are not able to approve it.', 'performant-dealer-applications' ),
				$site
			);
		$note = self::text( $note );
		if ( '' !== trim( $note ) ) {
			$body .= "\n\n" . $note;
		}
		if ( ! $custom ) {
			/* translators: %s: site name. */
			$body .= "\n\n" . sprintf( __( "Kind regards,\n%s", 'performant-dealer-applications' ), $site );
		}
		return self::send( (int) $application['id'], 'declined', (string) $application['email'], $subject, $body );
	}

	/**
	 * Send the email for the application's current status again: the owner email for pending, the
	 * approval email (without the set-password line) for approved, the decline email without a note
	 * for declined. Records and logs the result.
	 *
	 * @param int $id Application id.
	 * @return bool|null Whether it was sent; null when there is no such application.
	 */
	public static function resend( int $id ): ?bool {
		$application = Applications::get( $id );
		if ( null === $application ) {
			return null;
		}
		return match ( $application['status'] ) {
			'approved' => self::send_approved_email( $application, false ),
			'declined' => self::send_declined_email( $application, '' ),
			default    => self::send_owner_email( $application ),
		};
	}

	/**
	 * The Send again row action, from admin-post.php.
	 */
	public static function handle_resend(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified just below.
		$id    = isset( $_POST['perfda_id'] ) ? absint( wp_unslash( $_POST['perfda_id'] ) ) : 0;
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable
		if ( ! wp_verify_nonce( $nonce, self::resend_nonce_action( $id ) ) || ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		$sent = self::resend( $id );
		if ( null === $sent ) {
			Approval::flash( 'error', __( 'Application not found.', 'performant-dealer-applications' ) );
		} elseif ( $sent ) {
			Approval::flash( 'success', __( 'Email sent.', 'performant-dealer-applications' ) );
		} else {
			Approval::flash( 'error', __( 'Email not sent. Check that your site can send email, for example with an SMTP plugin.', 'performant-dealer-applications' ) );
		}
		wp_safe_redirect( add_query_arg( 'page', 'perfda-applications', admin_url( 'admin.php' ) ), 303 );
		exit;
	}

	/**
	 * Nonce action for Send again on one application.
	 *
	 * @param int $id Application id.
	 */
	public static function resend_nonce_action( int $id ): string {
		return 'perfda_resend_' . $id;
	}

	/**
	 * Send one email and record the result on the application. A failure never changes the decision.
	 *
	 * @param int    $id      Application id.
	 * @param string $kind    owner, approved or declined.
	 * @param string $to      Recipient.
	 * @param string $subject Subject, already one line.
	 * @param string $body    Plain text.
	 * @return bool Whether wp_mail() sent it.
	 */
	private static function send( int $id, string $kind, string $to, string $subject, string $body ): bool {
		$to   = self::line( $to );
		$sent = '' !== $to && is_email( $to )
			&& wp_mail( $to, self::line( $subject ), $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		Applications::set_mail_status( $id, $sent ? 'sent' : 'failed' );
		EventLog::add(
			$sent ? 'mail_sent' : 'mail_failed',
			array(
				'id'   => $id,
				'kind' => $kind,
			)
		);
		return $sent;
	}

	/**
	 * "Hello {name}," and a blank line.
	 *
	 * @param array<string,mixed> $application The row.
	 */
	private static function greeting( array $application ): string {
		/* translators: %s: applicant name. */
		return sprintf( __( 'Hello %s,', 'performant-dealer-applications' ), self::line( $application['name'] ) ) . "\n\n";
	}

	/**
	 * The site name as plain text.
	 */
	public static function site_name(): string {
		return self::line( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );
	}

	/**
	 * Plain text on one line: no tags and no line breaks, so it is safe in a subject or header.
	 *
	 * @param mixed $value A stored value.
	 */
	public static function line( $value ): string {
		return trim( (string) preg_replace( '/[\r\n]+/', ' ', self::text( $value ) ) );
	}

	/**
	 * Plain text that keeps its line breaks, for the body.
	 *
	 * @param mixed $value A stored value.
	 */
	private static function text( $value ): string {
		return wp_strip_all_tags( is_scalar( $value ) ? (string) $value : '' );
	}
}
