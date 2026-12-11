<?php
/** Detect an interrupted Woo data-store read before callers consume or persist its result. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use RuntimeException;

final class CheckedRead {
	/** A WooCommerce query can close the connection before it returns. */
	private static function require_connection( \wpdb $db ): void {
		if ( ! $db->ready ) {
			throw new RuntimeException( 'The store database is unavailable.' );
		}
	}

	/**
	 * Woo may convert a failed query into empty data and run a successful query during the same read.
	 *
	 * @template T
	 * @param callable():T $read
	 * @return T
	 */
	public static function run( callable $read ): mixed {
		global $wpdb;
		self::require_connection( $wpdb );
		$seen     = false;
		$failed   = false;
		$observe  = static function ( string $sql ) use ( $wpdb, &$seen, &$failed ): string {
			// The WordPress query filter runs before wpdb clears the previous query's last_error.
			$failed = $failed || ( $seen && '' !== $wpdb->last_error );
			$seen   = true;
			return $sql;
		};
		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $observe, PHP_INT_MIN );
		try {
			$result = $read();
			self::require_connection( $wpdb );
			if ( $failed || ( $seen && '' !== $wpdb->last_error ) ) {
				throw new RuntimeException( 'The store records could not be read completely.' );
			}
			return $result;
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MIN );
			$wpdb->suppress_errors( $previous );
		}
	}
}
