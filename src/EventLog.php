<?php
/**
 * The event log (CORE C6): a short list of what the plugin sent or failed to send.
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * One option, autoload off: a list of [ time, type, data ]. Data holds only integers and slugs
 * (application id, email kind, result, a count), never a name, email, phone or message (SPEC §13).
 * Entries are kept in memory and written once at shutdown, so a request that logs nothing costs
 * no query.
 */
final class EventLog {

	public const OPTION = 'perfda_log';

	public const MAX_ENTRIES = 200;

	public const MAX_AGE = 30 * DAY_IN_SECONDS;

	/**
	 * Entries added by this request, not yet stored.
	 *
	 * @var array<int,array{0:int,1:string,2:array<string,int|string>}>
	 */
	private static array $pending = array();

	/**
	 * Whether the shutdown write is hooked.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Add one line; it is stored at shutdown.
	 *
	 * @param string                   $type Event slug, such as mail_sent.
	 * @param array<string,int|string> $data Integers and slugs only.
	 * @param int|null                 $time Unix time; now when null.
	 */
	public static function add( string $type, array $data = array(), ?int $time = null ): void {
		self::$pending[] = array( $time ?? time(), sanitize_key( $type ), $data );
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ) );
		}
	}

	/**
	 * Store the new entries, pruned to the newest 200 within 30 days. Does nothing without new entries.
	 */
	public static function flush(): void {
		if ( ! self::$pending ) {
			return;
		}
		$entries       = array_merge( self::all(), self::$pending );
		self::$pending = array();
		update_option( self::OPTION, self::prune( $entries ), false );
	}

	/**
	 * The stored entries, oldest first. Entries of this request not yet stored are not included.
	 *
	 * @return array<int,array{0:int,1:string,2:array<string,int|string>}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_values( $stored ) : array();
	}

	/**
	 * Drop old entries, then keep the newest ones; ties keep insertion order.
	 *
	 * @param array<int,array{0:int,1:string,2:array<string,int|string>}> $entries Oldest first.
	 * @return array<int,array{0:int,1:string,2:array<string,int|string>}>
	 */
	private static function prune( array $entries ): array {
		$oldest  = time() - self::MAX_AGE;
		$entries = array_values( array_filter( $entries, static fn( $entry ) => (int) $entry[0] >= $oldest ) );
		$indexed = array();
		foreach ( $entries as $position => $entry ) {
			$indexed[] = array( $position, $entry );
		}
		usort( $indexed, static fn( $a, $b ) => array( $a[1][0], $a[0] ) <=> array( $b[1][0], $b[0] ) );
		$indexed = array_slice( $indexed, -self::MAX_ENTRIES );
		return array_map( static fn( $pair ) => $pair[1], $indexed );
	}
}
