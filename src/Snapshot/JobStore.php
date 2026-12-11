<?php
/**
 * Durable site-local jobs and their immutable before/after values.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use wpdb;

final class JobStore implements JobRepository {
	private const BATCH = 50;

	public function __construct( private wpdb $db, private readonly Clock $clock ) {}

	public function create( string $type, iterable $items, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?DateTimeImmutable $restoreAt = null ): int {
		if ( ! preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $type ) || 'restore' === $type ) {
			throw new InvalidArgumentException( 'Invalid job type.' );
		}
		$key = $this->submission_key( $submission, $type, $actor );
		if ( $restoreAt && ( 'woo_product' !== $type || $restoreAt <= $scheduled ) ) {
			throw new InvalidArgumentException( 'Invalid automatic restore time.' );
		}
		return $this->confirm(
			$key,
			function () use ( $type, $items, $actor, $scheduled, $key, $restoreAt ): int {
				$id      = $this->new_job( $type, $actor, $scheduled, null, $key, $restoreAt );
				$seen    = array();
				$rows    = array();
				$created = self::utc( $this->clock->now() );
				foreach ( $items as $item ) {
					$key = self::target_key( $item );
					if ( isset( $seen[ $key ] ) ) {
						throw new InvalidArgumentException( 'A target occurs twice in the same job.' );
					}
					$seen[ $key ] = true;
					$rows[]       = array( $id, $key, $item['object_type'], $item['object_id'], $item['field'], $item['old_value'], $item['new_value'], $created );
					if ( count( $rows ) === self::BATCH ) {
						$this->insert_items( $rows );
						$rows = array();
					}
				}
				if ( $rows ) {
					$this->insert_items( $rows );
				}
				$this->set_total( $id, count( $seen ) );
				return $id;
			}
		);
	}

	private static function target_key( mixed $item ): string {
		if ( ! is_array( $item ) ) {
			throw new InvalidArgumentException( 'Expected a fixed snapshot.' );
		}
		foreach ( array( 'object_type', 'object_id', 'field', 'old_value', 'new_value' ) as $key ) {
			if ( ! isset( $item[ $key ] ) || ! is_string( $item[ $key ] ) ) {
				throw new InvalidArgumentException( 'Snapshot fields must be strings.' );
			}
		}
		if ( ! preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $item['object_type'] ) ||
			! preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/u', $item['object_id'] ) ||
			! preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/u', $item['field'] ) ) {
			throw new InvalidArgumentException( 'Invalid snapshot target.' );
		}
		return hash( 'sha256', implode( "\0", array( $item['object_type'], $item['object_id'], $item['field'] ) ) );
	}

	private function insert_items( array $rows ): void {
		$table = $this->db->prefix . 'tytj_snapshots';
		$slots = implode( ',', array_fill( 0, count( $rows ), "(%d,%s,%s,%s,%s,%s,%s,'pending',%s)" ) );
		$sql   = $this->db->prepare(
			"INSERT INTO {$table} (job_id,target_hash,object_type,object_id,field,old_value,new_value,status,created_at) VALUES {$slots}",
			array_merge( ...$rows )
		);
		if ( $this->write( $sql ) !== count( $rows ) ) {
			throw new RuntimeException( 'The job snapshots could not all be saved.' );
		}
	}

	public function createRestore( int $original, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?array $selected = null ): int {
		$key = $this->submission_key( $submission, 'restore', $actor, $original );
		return $this->confirm(
			$key,
			function () use ( $original, $actor, $scheduled, $key, $selected ): int {
				$jobs  = $this->db->prefix . 'tytj_jobs';
				$snaps = $this->db->prefix . 'tytj_snapshots';
				$state = $this->db->get_var( $this->db->prepare( "SELECT status FROM {$jobs} WHERE id=%d", $original ) );
				PinnedWpdb::requireSuccessfulRead( $this->db );
				if ( ! in_array( $state, array( 'completed', 'failed', 'cancelled' ), true ) ) {
					throw new InvalidArgumentException( 'Restore requires a finished or cancelled job.' );
				}
				$id    = $this->new_job( 'restore', $actor, $scheduled, $original, $key );
				$count = 0;
				foreach ( null === $selected ? array( null ) : array_chunk( $selected, 250 ) as $chunk ) {
					$where = '';
					if ( null !== $chunk ) {
						foreach ( $chunk as $row_id ) {
							if ( ! is_int( $row_id ) || $row_id < 1 ) {
								throw new InvalidArgumentException( 'Invalid restore selection.' );
							}
						}
						$where = ' AND id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')';
					}
					$count += $this->write(
						$this->db->prepare(
							"INSERT INTO {$snaps} (job_id,target_hash,object_type,object_id,field,old_value,new_value,status,created_at)
				SELECT %d,target_hash,object_type,object_id,field,new_value,old_value,'pending',%s FROM {$snaps}
				WHERE job_id=%d AND status='applied'{$where} ORDER BY id",
							array_merge( array( $id, self::utc( $this->clock->now() ), $original ), $chunk ?? array() )
						)
					);
				}
				if ( null !== $selected && count( $selected ) !== $count ) {
					throw new InvalidArgumentException( 'Restore selection changed.' );
				}
				$this->set_total( $id, $count );
				return $id;
			}
		);
	}

	private function submission_key( ?string $submission, string $type, int $actor, int $source = 0 ): ?string {
		if ( null === $submission ) {
			return null;
		}
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $submission ) ) {
			throw new InvalidArgumentException( 'Invalid job confirmation.' );
		}
		return hash( 'sha256', implode( '|', array( $type, $actor, $source, $submission ) ) );
	}

	public function confirmedJob( string $submission, string $type, int $actor, int $source = 0 ): ?int {
		Schema::ensure();
		$key = $this->submission_key( $submission, $type, $actor, $source );
		$id  = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE submission_hash=%s', $this->db->prefix . 'tytj_jobs', $key ) );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $id ? (int) $id : null;
	}

	/** A competing insert can only see the committed winner after rollback. */
	private function confirm( ?string $key, callable $create ): int {
		try {
			return $this->transaction( $create );
		} catch ( RuntimeException $error ) {
			if ( null !== $key ) {
				PinnedWpdb::assertIdle( $this->db );
				$id = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE submission_hash=%s', $this->db->prefix . 'tytj_jobs', $key ) );
				PinnedWpdb::requireSuccessfulRead( $this->db );
				if ( (int) $id > 0 ) {
					return (int) $id;
				}
			}
			throw $error;
		}
	}

	private function new_job( string $type, int $actor, DateTimeImmutable $scheduled, ?int $source = null, ?string $key = null, ?DateTimeImmutable $restore_at = null ): int {
		if ( $actor <= 0 ) {
			throw new InvalidArgumentException( 'A job requires its approving user.' );
		}
		$result = $this->db->insert(
			$this->db->prefix . 'tytj_jobs',
			array(
				'type'            => $type,
				'status'          => 'scheduled',
				'params'          => '{}',
				'source_job_id'   => $source,
				'submission_hash' => $key,
				'scheduled_at'    => self::utc( $scheduled ),
				'restore_at'      => $restore_at ? self::utc( $restore_at ) : null,
				'user_id'         => $actor,
			)
		);
		if ( 1 !== $result ) {
			throw new RuntimeException( 'Unable to create the job.' );
		}
		return (int) $this->db->insert_id;
	}

	private function set_total( int $id, int $total ): void {
		if ( $total < 1 ) {
			throw new InvalidArgumentException( 'A job requires at least one applicable snapshot.' );
		}
		$table = $this->db->prefix . 'tytj_jobs';
		$this->write( $this->db->prepare( "UPDATE {$table} SET total=%d WHERE id=%d", $total, $id ) );
	}

	/**
	 * An atomic UPDATE takes the job row lock before reading the batch. The adapter
	 * must perform its CAS on this same transactional connection, with no remote I/O.
	 */
	public function processBatch( int $jobId, DateTimeImmutable $now, callable $apply, bool $settleImportedCommands = false ): bool {
		$jobs  = $this->db->prefix . 'tytj_jobs';
		$snaps = $this->db->prefix . 'tytj_snapshots';
		$stamp = self::utc( $now );
		return $this->transaction(
			function () use ( $jobId, $apply, $jobs, $snaps, $stamp, $settleImportedCommands ): bool {
				$locked = $this->write(
					$this->db->prepare(
						"UPDATE {$jobs} SET status='running',started_at=COALESCE(started_at,%s),last_attempt_at=%s
				WHERE id=%d AND status='scheduled' AND scheduled_at<=%s",
						$stamp,
						$stamp,
						$jobId,
						$stamp
					)
				);
				if ( 0 === $locked ) {
					return false;
				}
				$condition = $settleImportedCommands ? "status IN ('pending','claimed','persisted')" : "status='pending'";
				$items     = $this->db->get_results(
					$this->db->prepare(
						"SELECT id,object_type,object_id,field,old_value,new_value,status,(SELECT user_id FROM {$jobs} WHERE id=%d) AS user_id FROM {$snaps}
				WHERE job_id=%d AND {$condition} ORDER BY id LIMIT %d",
						$jobId,
						$jobId,
						self::BATCH + 1
					),
					ARRAY_A
				);
				PinnedWpdb::requireSuccessfulRead( $this->db );
				if ( ! $items ) {
					throw new RuntimeException( 'Unable to read the next snapshot batch.' );
				}
				$more = count( $items ) > self::BATCH;
				if ( $more ) {
						array_pop( $items );
				}
				$failed = 0;
				foreach ( $items as $item ) {
					$state = match ( $item['status'] ) {
						'claimed'   => 'uncertain',
						'persisted' => 'applied',
						default     => match ( $apply( $item, $this->db ) ) {
							true             => 'applied',
							false            => 'conflict',
							self::UNAVAILABLE => self::UNAVAILABLE,
							default          => throw new RuntimeException( 'The target did not return a comparison result.' ),
						},
					};
					$failed += 'applied' === $state ? 0 : 1;
					$this->write( $this->db->prepare( "UPDATE {$snaps} SET status=%s WHERE id=%d AND job_id=%d", $state, $item['id'], $jobId ) );
				}
				// Read failed before incrementing it (MySQL evaluates assignments in order).
				$this->write(
					$this->db->prepare(
						"UPDATE {$jobs} SET status=CASE WHEN %d=1 THEN 'scheduled' WHEN failed+%d>0 THEN 'failed' ELSE 'completed' END,
				finished_at=CASE WHEN %d=1 THEN NULL ELSE %s END,last_progress_at=%s,done=done+%d,failed=failed+%d WHERE id=%d",
						(int) $more,
						$failed,
						(int) $more,
						$stamp,
						$stamp,
						count( $items ) - $failed,
						$failed,
						$jobId
					)
				);
				return $more;
			},
			function () use ( $jobs, $stamp, $jobId ): void {
				// Keep failed attempts behind other due work during scheduler recovery.
				$this->db->query( $this->db->prepare( "UPDATE {$jobs} SET last_attempt_at=%s WHERE id=%d AND status='scheduled'", $stamp, $jobId ) );
			}
		);
	}

	public function dueJobs( DateTimeImmutable $now, int $limit = self::BATCH ): array {
		Schema::ensure();
		if ( $limit < 1 ) {
			throw new InvalidArgumentException( 'The recovery page size must be positive.' );
		}
		$jobs = $this->db->prefix . 'tytj_jobs';
		$ids  = $this->db->get_col(
			$this->db->prepare(
				"SELECT id FROM {$jobs} WHERE status='scheduled' AND scheduled_at<=%s
			ORDER BY COALESCE(last_attempt_at,scheduled_at),id LIMIT %d",
				self::utc( $now ),
				$limit
			)
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return array_map( 'intval', $ids );
	}

	public function hasOverdue( DateTimeImmutable $cutoff ): bool {
		Schema::ensure();
		$jobs = $this->db->prefix . 'tytj_jobs';
		$id   = $this->db->get_var(
			$this->db->prepare(
				"SELECT id FROM {$jobs} WHERE status='scheduled' AND scheduled_at<=%s AND (last_progress_at IS NULL OR last_progress_at<=%s) LIMIT 1",
				self::utc( $cutoff ),
				self::utc( $cutoff )
			)
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return null !== $id;
	}

	public function cancel( int $jobId ): bool {
		Schema::ensure();
		$jobs  = $this->db->prefix . 'tytj_jobs';
		$snaps = $this->db->prefix . 'tytj_snapshots';
		return 1 === $this->write(
			$this->db->prepare(
				"UPDATE {$jobs} SET status='cancelled',finished_at=%s WHERE id=%d AND status='scheduled'
			AND NOT EXISTS (SELECT id FROM {$snaps} WHERE job_id=%d AND status IN ('claimed','persisted'))",
				self::utc( $this->clock->now() ),
				$jobId,
				$jobId
			)
		);
	}

	public function automaticRestores( DateTimeImmutable $now ): array {
		Schema::ensure();
		$jobs  = $this->db->prefix . 'tytj_jobs';
		$snaps = $this->db->prefix . 'tytj_snapshots';
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT id,user_id,restore_at FROM %i WHERE restore_handled_at IS NULL AND restore_at IS NOT NULL
			AND status IN ('completed','failed','cancelled') ORDER BY restore_at,id LIMIT 25",
				$jobs
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		$scheduled = array();
		foreach ( $rows as $row ) {
			$source  = (int) $row['id'];
			$applied = $this->db->get_var( $this->db->prepare( "SELECT id FROM %i WHERE job_id=%d AND status='applied' LIMIT 1", $snaps, $source ) );
			PinnedWpdb::requireSuccessfulRead( $this->db );
			if ( $applied ) {
				$date             = new DateTimeImmutable( $row['restore_at'], new DateTimeZone( 'UTC' ) );
				$key              = hash( 'sha256', 'scheduled-inverse|' . $source );
				$id               = $this->createRestore( $source, (int) $row['user_id'], $date, $key );
				$scheduled[ $id ] = $date->getTimestamp();
			}
			// A competing worker can only obtain the identical persisted inverse.
			$this->write( $this->db->prepare( 'UPDATE %i SET restore_handled_at=%s WHERE id=%d AND restore_handled_at IS NULL', $jobs, self::utc( $now ), $source ) );
		}
		return $scheduled;
	}

	private function transaction( callable $operation, ?callable $after_rollback = null ): mixed {
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		$original   = $this->db;
		$this->db   = PinnedWpdb::borrow( $original );
		$suppressed = $this->db->suppress_errors( true );
		try {
			PinnedWpdb::assertIdle( $this->db );
			$this->write( 'START TRANSACTION' );
			try {
				$result = $operation();
				$this->write( 'COMMIT' );
				return $result;
			} catch ( Throwable $error ) {
				try {
					if ( false !== $this->db->query( 'ROLLBACK' ) && null !== $after_rollback ) {
						$after_rollback();
					}
				} catch ( Throwable $cleanup_error ) {
					// A disconnected session is rolled back by the server; preserve the original error.
				}
				throw $error;
			}
		} finally {
			$this->db->suppress_errors( $suppressed );
			$this->db = $original;
		}
	}

	private function write( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'The job database operation failed.' );
		}
		return (int) $result;
	}

	private static function utc( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
