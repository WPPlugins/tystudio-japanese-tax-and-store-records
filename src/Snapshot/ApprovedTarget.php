<?php
/** Conditional field writer that must recheck the approving user's current object permission. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Snapshot;

use wpdb;

interface ApprovedTarget {
	public function supports( string $field ): bool;
	public function applyConfirmed( array $item, wpdb $transaction ): bool|string;
}
