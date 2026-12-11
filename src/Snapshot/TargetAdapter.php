<?php
/**
 * Site-local, explicitly registered destination for conditional field changes.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use wpdb;

interface TargetAdapter {
	/** Return true only for fields the adapter explicitly permits changing. */
	public function supports( string $field ): bool;

	/**
	 * Atomically replace the expected value on the job transaction's connection.
	 * Return false for changed or missing targets. Throw on storage failure.
	 * Do not emit external side effects or commit the enclosing transaction.
	 */
	public function compareAndSet( string $id, string $field, string $expected, string $replacement, wpdb $transaction ): bool;
}
