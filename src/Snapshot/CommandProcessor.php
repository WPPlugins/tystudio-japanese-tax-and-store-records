<?php
/** Durable processor for a command whose host application has synchronous save hooks. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use DateTimeImmutable;

interface CommandProcessor {
	public function jobType(): string;
	public function accepts( array $item ): bool;
	/** Null delegates unrelated jobs to the transactional field adapters. */
	public function process( int $id, DateTimeImmutable $now ): ?bool;
}
