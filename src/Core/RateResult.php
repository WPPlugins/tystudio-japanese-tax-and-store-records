<?php
/**
 * Immutable result for one delivery, including the pack that supplied the rule.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DomainException;
use InvalidArgumentException;

final class RateResult {
	/** English reason labels for adapters presenting the stored reason code. */
	public const REASONS = array(
		'base_rate'                         => 'Base rate for this category',
		'period_rate'                       => 'Rate during the scheduled period',
		'after_period'                      => 'Rate after the scheduled period',
		'early_hour_booked_to_previous_day' => 'Sale booked on the preceding business day',
		'cash_basis_special'                => 'Original date before the rate change',
		'mail_order_transitional'           => 'Mail-order transitional rule',
		'mail_order_period_rate'            => 'Mail order at the scheduled rate',
		'subscription_transitional'         => 'Subscription transitional rule',
		'subscription_period_rate'          => 'Subscription at the scheduled rate',
		'merchant_category'                 => 'Tax category set by the shop',
		'return_uses_original_rate'         => 'Rate recorded on the original sale',
	);

	public function __construct(
		public readonly string $category,
		public readonly ?int $rate,
		public readonly string $reasonCode,
		public readonly ?string $qaRef,
		public readonly bool $unconfirmed,
		public readonly string $packVersion,
		public readonly string $packStatus,
		public readonly ?self $originalSale = null
	) {
		if ( ! isset( self::REASONS[ $reasonCode ] ) ) {
			throw new InvalidArgumentException( 'Unknown tax reason code.' );
		}
		$expected_categories = null === $rate ? Transaction::NON_TAX_CATEGORIES : Transaction::TAXABLE_CATEGORIES;
		if ( ! in_array( $category, $expected_categories, true ) || ( null !== $rate && $rate < 0 ) ) {
			throw new InvalidArgumentException( 'The tax category and numeric rate are inconsistent.' );
		}
		if ( ! in_array( $packStatus, LawPack::STATUSES, true ) || '' === $packVersion ) {
			throw new InvalidArgumentException( 'Invalid law pack evidence.' );
		}
	}

	/** Enforce U-15 at live price, order and document boundaries, including refund provenance. */
	public function assertLiveUseAllowed(): void {
		for ( $source = $this; null !== $source; $source = $source->originalSale ) {
			if ( 'bill' === $source->packStatus ) {
				throw new DomainException( 'Bill-stage results are available for simulation only.' );
			}
		}
	}
}
