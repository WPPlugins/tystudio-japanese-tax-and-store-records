<?php
/**
 * Execute only confirmed snapshots through their trusted field adapters.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use wpdb;

final class JobRunner {
	/** @param array<string,TargetAdapter|ApprovedTarget> $adapters Trusted code indexed by the stored object type. */
	public function __construct( private JobRepository $store, private array $adapters, private ?CommandProcessor $commands = null ) {}

	public function create( string $type, iterable $items, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?DateTimeImmutable $restoreAt = null ): int {
		return $this->store->create( $type, $this->validated( $items, $type ), $actor, $scheduled, $submission, $restoreAt );
	}

	public function process( int $jobId, DateTimeImmutable $now ): bool {
		$handled = $this->commands?->process( $jobId, $now );
		if ( null !== $handled ) {
			return $handled;
		}
		return $this->store->processBatch(
			$jobId,
			$now,
			function ( array $item, wpdb $transaction ): bool|string {
				$adapter = $this->adapter( $item );
				if ( null === $adapter ) {
					return JobRepository::UNAVAILABLE;
				}
				if ( $adapter instanceof ApprovedTarget ) {
					return $adapter->applyConfirmed( $item, $transaction );
				}
				return $adapter->compareAndSet(
					$item['object_id'],
					$item['field'],
					$item['old_value'],
					$item['new_value'],
					$transaction
				);
			}
		);
	}

	private function validated( iterable $items, string $type = '' ): Generator {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				throw new InvalidArgumentException( 'Invalid job target.' );
			}
			$accepted = $this->commands && $type === $this->commands->jobType()
				? $this->commands->accepts( $item ) : null !== $this->adapter( $item );
			if ( ! $accepted ) {
				throw new InvalidArgumentException( 'The job target type or field is unavailable.' );
			}
			yield $item;
		}
	}

	private function adapter( array $item ): TargetAdapter|ApprovedTarget|null {
		$type    = $item['object_type'] ?? null;
		$field   = $item['field'] ?? null;
		$adapter = is_string( $type ) ? ( $this->adapters[ $type ] ?? null ) : null;
		if ( ( ! $adapter instanceof TargetAdapter && ! $adapter instanceof ApprovedTarget ) || ! is_string( $field ) || ! $adapter->supports( $field ) ) {
			return null;
		}
		return $adapter;
	}
}
