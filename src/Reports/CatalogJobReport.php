<?php
/** Summarize authorized catalog snapshots without treating a planned price as an applied change. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Reports;

use TYStudio\TaxJP\Adapters\WooCommerce\RegularPricePreview;

final class CatalogJobReport {
	private const MILLION = 1000000;

	private static function yen( string $json ): ?int {
		$facts = json_decode( $json, true, 8 );
		return 'JPY' === ( $facts['currency'] ?? null ) ? RegularPricePreview::storedYen( $facts['regular_price'] ?? null ) : null;
	}

	/** Accepts only rows the recipient is currently authorized to view. */
	public static function summarize( iterable $rows ): array {
		$counts = array(
			'applied'     => 0,
			'conflict'    => 0,
			'review'      => 0,
			'skipped'     => 0,
			'unprocessed' => 0,
		);
		$issues = array();
		// Two integer parts keep a 10,000-item sum exact even when it exceeds PHP_INT_MAX.
		$millions = 0;
		$yen      = 0;
		$known    = true;
		$prices   = 0;
		foreach ( $rows as $row ) {
			$status = $row['status'];
			$group  = match ( $status ) {
				'applied', 'conflict' => $status,
				'uncertain' => 'review',
				'expired', 'unavailable' => 'skipped',
				'pending', 'claimed', 'persisted' => 'unprocessed',
				default => 'review',
			};
			++$counts[ $group ];
			if ( 'applied' !== $group ) {
				if ( 'unprocessed' !== $group && count( $issues ) < 20 ) {
					$issues[ (int) $row['object_id'] ] = $status;
				}
				continue;
			}
			if ( 'regular_price' !== $row['field'] ) {
				continue; }
			++$prices;
			if ( ! $known ) {
				continue; }
			$before = self::yen( $row['old_value'] );
			$after  = self::yen( $row['new_value'] );
			if ( null === $before || null === $after ) {
				$known = false;
				continue;
			}
			$change = $after - $before;
			$yen   += $change % self::MILLION;
			$carry  = intdiv( $change, self::MILLION ) + intdiv( $yen, self::MILLION );
			$yen   %= self::MILLION;
			if ( ( $carry > 0 && $millions > PHP_INT_MAX - $carry ) || ( $carry < 0 && $millions < PHP_INT_MIN - $carry ) ) {
				$known = false;
				continue;
			}
			$millions += $carry;
		}
		if ( $millions > 0 && $yen < 0 ) {
			--$millions;
			$yen += self::MILLION; }
		if ( $millions < 0 && $yen > 0 ) {
			++$millions;
			$yen -= self::MILLION; }
		$decimal = 0 === $millions ? (string) $yen : (string) $millions . str_pad( (string) abs( $yen ), 6, '0', STR_PAD_LEFT );
		return array(
			'counts' => $counts,
			'issues' => $issues,
			'prices' => $prices,
			'delta'  => $prices && $known ? $decimal : null,
		);
	}
}
