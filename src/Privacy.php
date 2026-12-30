<?php
/**
 * The personal-data exporter, the eraser and the suggested privacy-policy text (SPEC F7, §13; CORE C13).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Hooks into WordPress's own privacy tools, so their capabilities guard everything here.
 * The eraser deletes the plugin's applications only; WordPress's own eraser handles the user.
 */
final class Privacy {

	/**
	 * Key of the exporter and the eraser.
	 */
	public const KEY = 'performant-dealer-applications';

	/**
	 * Rows per exporter page and per eraser call.
	 */
	public const PER_PAGE = 50;

	/**
	 * Group id of the exported items.
	 */
	private const GROUP = 'perfda-applications';

	/**
	 * Register the exporter, the eraser and the policy text.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Dealer applications', 'performant-dealer-applications' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Dealer applications', 'performant-dealer-applications' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of an email's applications, oldest first.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number from 1.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$rows  = Applications::find_by_email( (string) $email, (int) $page, self::PER_PAGE );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __( 'Dealer applications', 'performant-dealer-applications' ),
				'item_id'     => 'perfda-application-' . $row['id'],
				'data'        => self::item_data( $row ),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Delete up to one batch of an email's applications, any status.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number (unused: each call deletes the oldest rows left).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes the page.
		$deleted  = Applications::delete_by_email( (string) $email, self::PER_PAGE );
		$messages = array();
		if ( $deleted > 0 ) {
			/* translators: %d: number of applications deleted. */
			$messages[] = sprintf( _n( '%d dealer application deleted.', '%d dealer applications deleted.', $deleted, 'performant-dealer-applications' ), $deleted );
		}
		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => $deleted < self::PER_PAGE,
		);
	}

	/**
	 * Suggest the policy text in the Privacy Policy guide.
	 */
	public static function add_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) && self::policy_text_is_read() ) {
			wp_add_privacy_policy_content( 'Performant Dealer Applications', self::policy_text() );
		}
	}

	/**
	 * Whether this admin request can read the suggested text. The retention days are an option that is
	 * not autoloaded, so building the text costs a query on every admin screen (SPEC §10, the org suite's
	 * admin screens). Only the two privacy screens and core's "policy text changed" check read it, and
	 * that check needs a policy page.
	 */
	private static function policy_text_is_read(): bool {
		global $pagenow;
		return in_array( $pagenow, array( 'privacy-policy-guide.php', 'options-privacy.php' ), true )
			|| (int) get_option( 'wp_page_for_privacy_policy' ) > 0;
	}

	/**
	 * The suggested policy text, naming what is stored, why, how long, and that the emails use the site's own mail.
	 */
	public static function policy_text(): string {
		$days = Settings::retention_days();
		if ( 0 === $days ) {
			$retention = __( 'Declined applications are kept until we delete them.', 'performant-dealer-applications' );
		} else {
			/* translators: %d: number of days. */
			$retention = sprintf( _n( 'Declined applications are deleted after %d day.', 'Declined applications are deleted after %d days.', $days, 'performant-dealer-applications' ), $days );
		}
		$sentences = array(
			self::stored_sentence(),
			$retention,
			__( 'We keep approved applications as our record of the decision until you ask us to delete them.', 'performant-dealer-applications' ),
			__( 'We email your application to our own address so that we can review it, and we email you our decision.', 'performant-dealer-applications' ),
			__( 'These emails go through this website\'s own mail; your information is not sent to any other service.', 'performant-dealer-applications' ),
		);
		return '<p>' . esc_html( implode( ' ', $sentences ) ) . '</p>';
	}

	/**
	 * The sentence naming what is stored; it mentions the extra answers only when the owner has defined fields (F9).
	 */
	private static function stored_sentence(): string {
		if ( array() !== CustomFields::definitions() ) {
			return __( 'When you apply for a trade account, we store your name, company, email address, phone number, message and your answers to our extra questions, with the date and our decision, so that we can review your application.', 'performant-dealer-applications' );
		}
		return __( 'When you apply for a trade account, we store your name, company, email address, phone number and message, with the date and our decision, so that we can review your application.', 'performant-dealer-applications' );
	}

	/**
	 * An application's fields as export name/value pairs, empty values left out. Each answer follows
	 * the message under the label it was saved with, so renaming a field later does not change it (F9).
	 *
	 * @param array<string,mixed> $row An application.
	 * @return array<int,array{name:string,value:string}>
	 */
	private static function item_data( array $row ): array {
		$pairs = array_merge(
			array(
				array( __( 'Name', 'performant-dealer-applications' ), (string) $row['name'] ),
				array( __( 'Company', 'performant-dealer-applications' ), (string) $row['company'] ),
				array( __( 'Email', 'performant-dealer-applications' ), (string) $row['email'] ),
				array( __( 'Phone', 'performant-dealer-applications' ), (string) $row['phone'] ),
				array( __( 'Message', 'performant-dealer-applications' ), (string) $row['message'] ),
			),
			self::answer_pairs( $row['extra'] ?? array() ),
			array(
				array( __( 'Status', 'performant-dealer-applications' ), self::status_label( (string) $row['status'] ) ),
				array( __( 'Applied on', 'performant-dealer-applications' ), self::date( $row['created_at'] ) ),
				array( __( 'Decided on', 'performant-dealer-applications' ), self::date( $row['decided_at'] ) ),
			)
		);
		$data  = array();
		foreach ( $pairs as list( $name, $value ) ) {
			if ( '' !== $value ) {
				$data[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return $data;
	}

	/**
	 * The stored answers as label/value pairs, in the order stored.
	 *
	 * @param mixed $answers array<string,array{label:string,value:string}>, as decoded by Applications.
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function answer_pairs( $answers ): array {
		$pairs = array();
		foreach ( (array) $answers as $answer ) {
			if ( is_array( $answer ) && isset( $answer['label'], $answer['value'] ) ) {
				$pairs[] = array( (string) $answer['label'], (string) $answer['value'] );
			}
		}
		return $pairs;
	}

	/**
	 * A status in words.
	 *
	 * @param string $status pending, approved or declined.
	 */
	private static function status_label( string $status ): string {
		$labels = array(
			'pending'  => __( 'Pending', 'performant-dealer-applications' ),
			'approved' => __( 'Approved', 'performant-dealer-applications' ),
			'declined' => __( 'Declined', 'performant-dealer-applications' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * A stored UTC time in the site's date format, or '' when there is none.
	 *
	 * @param mixed $utc Y-m-d H:i:s in UTC, or null.
	 */
	private static function date( $utc ): string {
		$time = is_string( $utc ) && '' !== $utc ? strtotime( $utc . ' UTC' ) : false;
		return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
