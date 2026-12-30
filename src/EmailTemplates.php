<?php
/**
 * The owner's own wording for the three emails (SPEC §9, F10).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Stored subject and body per email kind, the built-in text those fall back to, and placeholder
 * replacement. Pure reads and builds; nothing is hooked here.
 */
final class EmailTemplates {

	public const OPTION      = 'perfda_email_templates';
	public const KINDS       = array( 'owner', 'approved', 'declined' );
	public const MAX_SUBJECT = 200;
	public const MAX_BODY    = 5000;

	/**
	 * The built-in subject and body of one kind, written with placeholders.
	 *
	 * @param string $kind owner, approved or declined.
	 * @return array{subject:string,body:string}
	 */
	public static function defaults( string $kind ): array {
		switch ( $kind ) {
			case 'approved':
				return array(
					'subject' => __( 'Your dealer application at {site} is approved', 'performant-dealer-applications' ),
					'body'    => __( "Hello {name},\n\nYour application for a trade account at {site} is approved.", 'performant-dealer-applications' ),
				);
			case 'declined':
				return array(
					'subject' => __( 'Your dealer application at {site}', 'performant-dealer-applications' ),
					'body'    => __( "Hello {name},\n\nThank you for applying for a trade account at {site}. We are not able to approve it.\n\nKind regards,\n{site}", 'performant-dealer-applications' ),
				);
			default:
				return array(
					'subject' => __( 'New dealer application: {name} (from {company})', 'performant-dealer-applications' ),
					'body'    => __( 'A new dealer application has come in from {name} ({company}).', 'performant-dealer-applications' ),
				);
		}
	}

	/**
	 * What is saved for a kind. A part that is empty or missing is '' (use the built-in for it).
	 *
	 * @param string $kind owner, approved or declined.
	 * @return array{subject:string,body:string}|null Null when nothing usable is stored.
	 */
	public static function saved( string $kind ): ?array {
		$all   = get_option( self::OPTION, array() );
		$entry = is_array( $all ) && isset( $all[ $kind ] ) && is_array( $all[ $kind ] ) ? $all[ $kind ] : array();
		$part  = static fn( string $key ): string => isset( $entry[ $key ] ) && is_string( $entry[ $key ] ) ? trim( $entry[ $key ] ) : '';
		$saved = array(
			'subject' => $part( 'subject' ),
			'body'    => $part( 'body' ),
		);
		return '' === $saved['subject'] && '' === $saved['body'] ? null : $saved;
	}

	/**
	 * Replace {name}, {company} and {site} in one pass, so a value that looks like a placeholder is
	 * never expanded again. Other placeholders stay as typed.
	 *
	 * @param string              $template    Subject or body text.
	 * @param array<string,mixed> $application The application's own row.
	 */
	public static function render( string $template, array $application ): string {
		return strtr(
			$template,
			array(
				'{name}'    => Mailer::line( $application['name'] ?? '' ),
				'{company}' => Mailer::line( $application['company'] ?? '' ),
				'{site}'    => Mailer::site_name(),
			)
		);
	}

	/**
	 * The option's sanitiser: known kinds only, bounded lengths, and a part equal to its built-in
	 * text stored as '' so the built-in text and its translations keep applying.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string,array{subject:string,body:string}>
	 */
	public static function sanitize( $value ): array {
		$clean = array();
		if ( ! is_array( $value ) ) {
			return $clean;
		}
		foreach ( self::KINDS as $kind ) {
			if ( ! isset( $value[ $kind ] ) || ! is_array( $value[ $kind ] ) ) {
				continue;
			}
			$defaults       = self::defaults( $kind );
			$clean[ $kind ] = array(
				'subject' => self::clean_part( $value[ $kind ]['subject'] ?? '', false, self::MAX_SUBJECT, $defaults['subject'] ),
				'body'    => self::clean_part( $value[ $kind ]['body'] ?? '', true, self::MAX_BODY, $defaults['body'] ),
			);
		}
		return $clean;
	}

	/**
	 * One sanitised part.
	 *
	 * @param mixed  $raw       Submitted text.
	 * @param bool   $multiline Keep line breaks.
	 * @param int    $max       Longest allowed, in characters.
	 * @param string $builtin   The built-in text.
	 */
	private static function clean_part( $raw, bool $multiline, int $max, string $builtin ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw  = str_replace( "\r\n", "\n", wp_unslash( $raw ) );
		$text = $multiline ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );
		$text = trim( mb_substr( $text, 0, $max ) );
		return trim( $builtin ) === $text ? '' : $text;
	}
}
