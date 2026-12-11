<?php
/**
 * A wpdb view of one physical connection. Losing its transaction is a hard error.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use mysqli;
use mysqli_sql_exception;
use PDO;
use RuntimeException;
use Throwable;
use wpdb;

final class PinnedWpdb extends wpdb {
	/**
	 * Borrow the existing handle. The original wpdb object remains its owner.
	 * No credentials, persistent connection, connection initialization or teardown.
	 */
	private function __construct( private readonly wpdb $owner ) {
		$this->dbh         = $owner->dbh;
		$this->charset     = $owner->charset;
		$this->collate     = $owner->collate;
		$this->dbname      = $owner->dbname;
		$this->field_types = $owner->field_types;
		// Woo registers site-local table aliases (including its product lookup table).
		$this->tables = $owner->tables;
		$this->ready  = true;
		$this->set_prefix( $owner->base_prefix );
		$this->set_blog_id( $owner->blogid, $owner->siteid );
		$this->suppress_errors( true );
	}

	/** Read the established connection from within wpdb's protected scope. */
	public static function connection( wpdb $db ): mixed {
		return $db->dbh;
	}

	public static function databaseName( wpdb $db ): string {
		return (string) $db->dbname;
	}

	/** Check immediately after a read, before a subsequent query can clear the error. */
	public static function requireSuccessfulRead( wpdb $db ): void {
		if ( ! $db->ready || '' !== $db->last_error ) {
			throw new RuntimeException( 'Could not read the store database.' );
		}
	}

	public static function borrow( wpdb $owner ): wpdb {
		if ( ! $owner->ready ) {
			throw new RuntimeException( 'The store database is unavailable.' ); }
		if ( $owner->dbh instanceof mysqli ) {
			return new self( $owner );
		}
		if ( self::sqlite_pdo( $owner ) instanceof PDO ) {
			// The WP SQLite translator keeps a local PDO handle and has no reconnect/replay path.
			return $owner;
		}
		throw new RuntimeException( 'The database driver cannot guarantee a pinned job transaction.' );
	}

	/** wpdb::query() attempts this after MySQL error 2006. Never replay the statement. */
	public function check_connection( $allow_bail = true ) {
		throw new RuntimeException( 'The job transaction lost its database connection.' );
	}

	public function db_connect( $allow_bail = true ) {
		throw new RuntimeException( 'A job transaction cannot open a replacement connection.' );
	}

	public function close() {
		throw new RuntimeException( 'The WordPress connection is owned by the caller.' );
	}

	public function query( $query ) {
		$result = parent::query( $query );
		if ( false === $result ) {
			throw new RuntimeException( 'The job database operation failed.' );
		}
		return $result;
	}

	public function print_error( $str = '' ) {
		// Pending values may contain private content. Keep the raw SQL out of WP error output.
		return false;
	}

	public function placeholder_escape() {
		// Keep WP's single query-unescape filter on the permanent connection object.
		return $this->owner->placeholder_escape();
	}

	public static function assertIdle( wpdb $db ): void {
		if ( ! $db->ready ) {
			throw new RuntimeException( 'The store database is unavailable.' ); }
		$handle = $db->dbh;
		if ( $handle instanceof mysqli ) {
			// Outside a transaction MySQL and MariaDB discard a SAVEPOINT immediately.
			// An existing transaction accepts and releases it without committing any work.
			$name = 'tytj_probe_' . bin2hex( random_bytes( 12 ) );
			try {
				if ( true !== $handle->query( "SAVEPOINT {$name}" ) ) {
					throw new RuntimeException( 'Unable to verify the database transaction state.' );
				}
				$released = $handle->query( "RELEASE SAVEPOINT {$name}" );
				$missing  = false === $released && 1305 === $handle->errno;
			} catch ( mysqli_sql_exception $error ) {
				$missing = 1305 === $error->getCode();
			}
			if ( ! $missing ) {
				throw new RuntimeException( 'A separate database transaction is required for TYStudio Japanese Tax and Store Records.' );
			}
			return;
		}
		$pdo = self::sqlite_pdo( $db );
		if ( $pdo instanceof PDO ) {
			// Before PHP 8.4 PDO could miss a transaction begun with raw SQL. SQLite
			// refuses a second BEGIN; a successful no-write probe is ours to roll back.
			try {
				if ( $pdo->inTransaction() || false === $pdo->exec( 'BEGIN DEFERRED' ) ) {
					throw new RuntimeException( 'A separate SQLite transaction is required.' );
				}
			} catch ( Throwable $error ) {
				throw new RuntimeException( 'A separate SQLite transaction is required.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is a chained Throwable for diagnostics.
			}
			if ( false === $pdo->exec( 'ROLLBACK' ) ) {
				throw new RuntimeException( 'Unable to release the SQLite transaction probe.' );
			}
			return;
		}
		throw new RuntimeException( 'The current database transaction state cannot be verified.' );
	}

	private static function sqlite_pdo( wpdb $db ): ?PDO {
		if ( ! method_exists( $db, 'get_driver' ) || ! $db instanceof \WP_SQLite_DB ) {
			return null;
		}
		return $db->get_driver()->get_connection()->get_pdo();
	}
}
