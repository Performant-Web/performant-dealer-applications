<?php
/**
 * The applications table's one reader and writer, with the status rules (SPEC §9, F3).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- this class is the table's one reader and writer; rows are read fresh on purpose (a decision must see the current status).

/**
 * Nothing else reads or writes the applications table. No method raises an error or exception:
 * when the table is missing each returns its empty value.
 */
final class Applications {

	/**
	 * Most rows the table may hold; the caller checks is_full() before insert().
	 */
	public const CAP = 10000;

	/**
	 * Statuses a pending application can move to.
	 */
	private const DECISIONS = array( 'approved', 'declined' );

	/**
	 * Values of mail_status.
	 */
	private const MAIL_STATUSES = array( '', 'sent', 'failed' );

	/**
	 * Rows stored by this request, by id, so the owner email needs no read (SPEC §10: four queries).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static array $inserted = array();

	/**
	 * Store a new pending application.
	 *
	 * @param array<string,mixed> $fields name, company, email, phone, message, and optionally extra:
	 *                                    array<string,array{label:string,value:string}> of owner-defined answers.
	 * @return int The new id, or 0 on failure.
	 */
	public static function insert( array $fields ): int {
		global $wpdb;
		$row = array(
			'status'      => 'pending',
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'mail_status' => '',
		);
		foreach ( array( 'name', 'company', 'email', 'phone', 'message' ) as $key ) {
			$row[ $key ] = isset( $fields[ $key ] ) ? (string) $fields[ $key ] : '';
		}
		// Left out when empty, so a site whose migration has not run yet still stores the basics.
		$answers = self::encode_answers( $fields['extra'] ?? array() );
		if ( null !== $answers ) {
			$row['extra'] = $answers;
		}
		$wpdb->suppress_errors( true );
		$done = $wpdb->insert( Lifecycle::table_name(), $row );
		$wpdb->suppress_errors( false );
		if ( ! $done ) {
			return 0;
		}
		$id                    = (int) $wpdb->insert_id;
		$unset                 = array(
			'decided_at' => null,
			'user_id'    => null,
		);
		self::$inserted[ $id ] = self::cast( array( 'id' => $id ) + $row + $unset );
		return $id;
	}

	/**
	 * An application as this request stored it, without a query; else read it.
	 *
	 * @param int $id Application id.
	 * @return array<string,mixed>|null
	 */
	public static function just_inserted( int $id ): ?array {
		return self::$inserted[ $id ] ?? self::get( $id );
	}

	/**
	 * Read one application.
	 *
	 * @param int $id Application id.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = self::quietly(
			fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Lifecycle::table_name(), $id ), ARRAY_A )
		);
		return is_array( $row ) ? self::cast( $row ) : null;
	}

	/**
	 * Whether a pending application exists for the email (case-insensitive).
	 *
	 * @param string $email Email address.
	 */
	public static function has_pending_for_email( string $email ): bool {
		global $wpdb;
		$found = self::quietly(
			fn() => $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM %i WHERE email = %s AND status = 'pending' LIMIT 1", Lifecycle::table_name(), strtolower( $email ) )
			)
		);
		return null !== $found && '' !== $found;
	}

	/**
	 * One page of an email's applications, oldest id first (for the privacy tools, F7).
	 *
	 * @param string $email    Email address (matched lower-cased, as stored).
	 * @param int    $page     Page number from 1.
	 * @param int    $per_page Rows per page.
	 * @return array<int,array<string,mixed>>
	 */
	public static function find_by_email( string $email, int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$rows     = self::quietly(
			fn() => $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d', Lifecycle::table_name(), strtolower( $email ), $per_page, $offset ),
				ARRAY_A
			)
		);
		return is_array( $rows ) ? array_map( array( self::class, 'cast' ), $rows ) : array();
	}

	/**
	 * Delete up to $limit of an email's applications, any status, oldest id first (the eraser, F7).
	 *
	 * @param string $email Email address (matched lower-cased, as stored).
	 * @param int    $limit Most rows to delete.
	 * @return int Rows deleted.
	 */
	public static function delete_by_email( string $email, int $limit = 50 ): int {
		global $wpdb;
		$deleted = self::quietly(
			fn() => $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE email = %s ORDER BY id ASC LIMIT %d', Lifecycle::table_name(), strtolower( $email ), max( 1, $limit ) )
			)
		);
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * One page of applications, newest first.
	 *
	 * @param string|null $status   pending, approved, declined, or null for all.
	 * @param int         $page     Page number from 1.
	 * @param int         $per_page Rows per page.
	 * @return array<int,array<string,mixed>>
	 */
	public static function list( ?string $status, int $page, int $per_page = 20 ): array {
		global $wpdb;
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$table    = Lifecycle::table_name();
		$rows     = self::quietly(
			function () use ( $wpdb, $status, $table, $per_page, $offset ) {
				if ( null === $status ) {
					$sql = $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $table, $per_page, $offset );
				} else {
					$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $table, $status, $per_page, $offset );
				}
				return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in both branches above.
			}
		);
		return is_array( $rows ) ? array_map( array( self::class, 'cast' ), $rows ) : array();
	}

	/**
	 * Up to $limit rows with an id above $after, oldest id first (the CSV export, F11).
	 *
	 * @param string|null $status   pending, approved, declined, or null for all.
	 * @param int         $after_id Last id already read.
	 * @param int         $limit    Most rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function batch_after( ?string $status, int $after_id, int $limit ): array {
		global $wpdb;
		$table = Lifecycle::table_name();
		$limit = max( 1, $limit );
		$rows  = self::quietly(
			function () use ( $wpdb, $status, $after_id, $table, $limit ) {
				if ( null === $status ) {
					$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $after_id, $limit );
				} else {
					$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d AND status = %s ORDER BY id ASC LIMIT %d', $table, $after_id, $status, $limit );
				}
				return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in both branches above.
			}
		);
		return is_array( $rows ) ? array_map( array( self::class, 'cast' ), $rows ) : array();
	}

	/**
	 * Row counts by status, in one query.
	 *
	 * @return array{all:int,pending:int,approved:int,declined:int}
	 */
	public static function counts(): array {
		global $wpdb;
		$counts = array(
			'all'      => 0,
			'pending'  => 0,
			'approved' => 0,
			'declined' => 0,
		);
		$rows   = self::quietly(
			fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', Lifecycle::table_name() ), ARRAY_A )
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$n              = (int) $row['n'];
			$counts['all'] += $n;
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = $n;
			}
		}
		return $counts;
	}

	/**
	 * Number of rows.
	 */
	public static function total(): int {
		global $wpdb;
		return (int) self::quietly(
			fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Lifecycle::table_name() ) )
		);
	}

	/**
	 * Number of applications whose email failed.
	 */
	public static function count_mail_failed(): int {
		global $wpdb;
		return (int) self::quietly(
			fn() => $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE mail_status = 'failed'", Lifecycle::table_name() ) )
		);
	}

	/**
	 * Whether the row cap is reached.
	 */
	public static function is_full(): bool {
		return self::total() >= self::CAP;
	}

	/**
	 * Delete one application.
	 *
	 * @param int $id Application id.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$done = self::quietly( fn() => $wpdb->delete( Lifecycle::table_name(), array( 'id' => $id ), array( '%d' ) ) );
		return 1 === $done;
	}

	/**
	 * Delete up to $limit declined applications decided before a time, oldest first (F6). Pending
	 * and approved rows, and declined rows without a decision date, are never touched.
	 *
	 * @param string $cutoff_utc UTC time, Y-m-d H:i:s.
	 * @param int    $limit      Most rows to delete.
	 * @return int Rows deleted.
	 */
	public static function delete_declined_before( string $cutoff_utc, int $limit ): int {
		global $wpdb;
		$deleted = self::quietly(
			fn() => $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE status = 'declined' AND decided_at < %s ORDER BY decided_at ASC, id ASC LIMIT %d",
					Lifecycle::table_name(),
					$cutoff_utc,
					max( 1, $limit )
				)
			)
		);
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Record whether the applicant's email was sent.
	 *
	 * @param int    $id     Application id.
	 * @param string $status '', 'sent' or 'failed'.
	 */
	public static function set_mail_status( int $id, string $status ): void {
		global $wpdb;
		if ( ! in_array( $status, self::MAIL_STATUSES, true ) ) {
			return;
		}
		self::quietly( fn() => $wpdb->update( Lifecycle::table_name(), array( 'mail_status' => $status ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ) );
	}

	/**
	 * Decide a pending application. True for exactly one of any number of simultaneous callers.
	 *
	 * @param int      $id      Application id.
	 * @param string   $to      approved or declined.
	 * @param int|null $user_id The user the approval created or changed.
	 */
	public static function decide( int $id, string $to, ?int $user_id = null ): bool {
		global $wpdb;
		if ( ! in_array( $to, self::DECISIONS, true ) ) {
			return false;
		}
		$changed = self::quietly(
			fn() => $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = %s, decided_at = %s, user_id = IF(%d = 0, NULL, %d) WHERE id = %d AND status = 'pending'",
					Lifecycle::table_name(),
					$to,
					gmdate( 'Y-m-d H:i:s' ),
					(int) $user_id,
					(int) $user_id,
					$id
				)
			)
		);
		return 1 === $changed;
	}

	/**
	 * Record the user an approval created or changed.
	 *
	 * @param int $id      Application id.
	 * @param int $user_id User id.
	 */
	public static function set_user_id( int $id, int $user_id ): void {
		global $wpdb;
		self::quietly( fn() => $wpdb->update( Lifecycle::table_name(), array( 'user_id' => $user_id ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ) );
	}

	/**
	 * Undo an approval whose follow-up step failed after claiming the row.
	 *
	 * @param int $id Application id.
	 */
	public static function revert_to_pending( int $id ): bool {
		global $wpdb;
		$changed = self::quietly(
			fn() => $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'pending', decided_at = NULL, user_id = NULL WHERE id = %d AND status = 'approved'",
					Lifecycle::table_name(),
					$id
				)
			)
		);
		return 1 === $changed;
	}

	/**
	 * Run a query with database errors silenced, so a missing table gives the empty value.
	 *
	 * @param callable $query The query.
	 * @return mixed
	 */
	private static function quietly( callable $query ) {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$result = $query();
		$wpdb->suppress_errors( false );
		return $result;
	}

	/**
	 * The answers as the JSON stored in the extra column, or null when there are none.
	 *
	 * @param mixed $answers array<string,array{label:string,value:string}>.
	 * @return string|null
	 */
	private static function encode_answers( $answers ): ?string {
		if ( ! is_array( $answers ) || array() === $answers ) {
			return null;
		}
		$clean = array();
		foreach ( $answers as $key => $answer ) {
			$clean[ (string) $key ] = array(
				'label' => (string) ( $answer['label'] ?? '' ),
				'value' => (string) ( $answer['value'] ?? '' ),
			);
		}
		$json = wp_json_encode( $clean );
		return false === $json ? null : $json;
	}

	/**
	 * Give id and user_id their integer types, and decode the answers.
	 *
	 * @param array<string,mixed> $row A database row.
	 * @return array<string,mixed>
	 */
	private static function cast( array $row ): array {
		$row['id']      = (int) $row['id'];
		$row['user_id'] = null === $row['user_id'] ? null : (int) $row['user_id'];
		$row['extra']   = self::decode_answers( $row['extra'] ?? null );
		return $row;
	}

	/**
	 * The answers from their stored JSON; an empty array for none, or for JSON that does not decode.
	 *
	 * @param mixed $json The column's value.
	 * @return array<string,array{label:string,value:string}>
	 */
	private static function decode_answers( $json ): array {
		if ( ! is_string( $json ) || '' === $json ) {
			return array();
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
