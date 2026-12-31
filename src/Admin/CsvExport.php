<?php
/**
 * CSV download of the applications list (SPEC §9, F11).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Admin;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\EventLog;
use Performant\DealerApplications\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the applications of one status view, 200 rows at a time, with formula-safe cells.
 */
final class CsvExport {

	public const ACTION = 'perfda_export';

	private const BATCH    = 200;
	private const STATUSES = array( 'pending', 'approved', 'declined' );

	/**
	 * Hook the download.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The admin-post hook: serve the request, then end the request so WordPress writes nothing more.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified in serve().
		self::serve( $_GET );
		exit;
	}

	/**
	 * Check the request, send the headers, write the file and log the count. Returns the rows written.
	 *
	 * @param array<string,mixed> $query The request's query arguments: _wpnonce and status.
	 */
	public static function serve( array $query ): int {
		$nonce  = isset( $query['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $query['_wpnonce'] ) ) : '';
		$status = isset( $query['status'] ) ? sanitize_key( wp_unslash( (string) $query['status'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) || ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		$status = in_array( $status, self::STATUSES, true ) ? $status : null;

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="dealer-applications-' . ( $status ?? 'all' ) . '-' . wp_date( 'Y-m-d' ) . '.csv"' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming to the output, not the file system.
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			wp_die( esc_html__( 'The file could not be written.', 'performant-dealer-applications' ), '', array( 'response' => 500 ) );
		}
		$count = self::write( $out, $status );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		EventLog::add( 'csv_export', array( 'count' => $count ) );
		return $count;
	}

	/**
	 * Write the BOM, the header row and the rows, in batches.
	 *
	 * @param resource    $handle Open stream.
	 * @param string|null $status pending, approved, declined; anything else means all.
	 * @return int Rows written, not counting the header.
	 */
	public static function write( $handle, ?string $status ): int {
		$status = in_array( $status, self::STATUSES, true ) ? $status : null;
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv( $handle, array( 'ID', 'Status', 'Name', 'Company', 'Email', 'Phone', 'Message', 'Applied', 'Decided' ), ',', '"', '' );
		$count = 0;
		$after = 0;
		$read  = 0;
		do {
			$rows = Applications::batch_after( $status, $after, self::BATCH );
			foreach ( $rows as $row ) {
				fputcsv(
					$handle,
					array(
						(string) $row['id'],
						self::cell( (string) $row['status'] ),
						self::cell( (string) $row['name'] ),
						self::cell( (string) $row['company'] ),
						self::cell( (string) $row['email'] ),
						self::cell( (string) $row['phone'] ),
						self::cell( (string) $row['message'] ),
						self::date( $row['created_at'] ?? null ),
						self::date( $row['decided_at'] ?? null ),
					),
					',',
					'"',
					''
				);
				$after = (int) $row['id'];
				++$count;
			}
			$read = count( $rows );
		} while ( self::BATCH === $read );
		return $count;
	}

	/**
	 * Stop a spreadsheet running a cell as a formula.
	 *
	 * @param string $value Cell text.
	 */
	public static function cell( string $value ): string {
		return '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}

	/**
	 * A stored UTC time in the site's time zone, empty when null.
	 *
	 * @param mixed $gmt Y-m-d H:i:s or null.
	 */
	private static function date( $gmt ): string {
		return empty( $gmt ) ? '' : get_date_from_gmt( (string) $gmt, 'Y-m-d H:i:s' );
	}
}
