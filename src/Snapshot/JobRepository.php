<?php
/**
 * Transactional storage for confirmed, fixed-value changes.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use DateTimeImmutable;

interface JobRepository {
	/** A previously confirmed field has no registered writer at execution time. */
	public const UNAVAILABLE = 'unavailable';

	/** Persist the complete job and all before/after values, or roll back the whole plan. */
	public function create( string $type, iterable $items, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?DateTimeImmutable $restoreAt = null ): int;

	/** Create an independent inverse plan from successfully applied source rows. */
	public function createRestore( int $original, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?array $selected = null ): int;

	/**
	 * Consume at most 50 stored rows under a transaction and job lock.
	 * The callback receives the stored row and a transaction-scoped wpdb.
	 * It must use that connection for its conditional writes.
	 * False means a comparison conflict. UNAVAILABLE means the field no longer
	 * has a registered writer. Both are terminal item results. Storage errors
	 * throw and roll back the batch so it can be safely retried.
	 * Return true when a subsequent batch is needed.
	 */
	public function processBatch( int $jobId, DateTimeImmutable $now, callable $apply ): bool;

	/** @return list<int> Jobs ready for processing on this site. */
	public function dueJobs( DateTimeImmutable $now, int $limit ): array;

	public function hasOverdue( DateTimeImmutable $cutoff ): bool;

	public function cancel( int $jobId ): bool;

	/** @return array<int,int> Newly scheduled inverse job IDs mapped to UTC timestamps. */
	public function automaticRestores( DateTimeImmutable $now ): array;
}
