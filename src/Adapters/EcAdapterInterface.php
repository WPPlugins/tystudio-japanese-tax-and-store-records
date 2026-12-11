<?php
/**
 * Site-local catalog and order reads shared by EC integrations.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters;

use DateTimeImmutable;

interface EcAdapterInterface {
	/**
	 * Read a stable ID-ordered page of products and variations. Filters intersect.
	 * @param array{ids?: list<int>, type?: string} $filters An empty ID selection matches nothing.
	 */
	public function products( int $page = 1, int $limit = 50, array $filters = array() ): array;

	/** Find a single SKU using the shop's own SKU matching rules. */
	public function productBySku( string $sku ): ?array;

	/** @return list<int> Order IDs in ascending order, optionally limited by creation time [from, until). */
	public function orderIds( int $page = 1, int $limit = 50, ?DateTimeImmutable $createdFrom = null, ?DateTimeImmutable $createdUntil = null ): array;

	/** Read facts recorded on the sale. Order-level timestamps do not establish receipt or delivery for a line. */
	public function order( int $id ): ?array;
}
