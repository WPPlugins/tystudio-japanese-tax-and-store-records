<?php
/**
 * Facts supplied for a single delivery or separately paid portion of a delivery.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DateTimeImmutable;
use InvalidArgumentException;

final class Transaction {
	public const CATEGORY_STANDARD     = 'standard';
	public const CATEGORY_REDUCED_FOOD = 'reduced_food';
	public const CATEGORY_NEWSPAPER    = 'newspaper';
	public const CATEGORY_EXEMPT       = 'exempt';
	public const CATEGORY_NONTAXABLE   = 'nontaxable';
	public const CATEGORY_OUTSIDE      = 'outside';
	public const TAXABLE_CATEGORIES    = array( self::CATEGORY_STANDARD, self::CATEGORY_REDUCED_FOOD, self::CATEGORY_NEWSPAPER );
	public const NON_TAX_CATEGORIES    = array( self::CATEGORY_EXEMPT, self::CATEGORY_NONTAXABLE, self::CATEGORY_OUTSIDE );

	public const TYPE_NORMAL       = 'normal';
	public const TYPE_MAIL_ORDER   = 'mail_order';
	public const TYPE_SUBSCRIPTION = 'subscription';

	/** A null stated rate means the supplied terms have no explicit rate premise. */
	public function __construct(
		public readonly string $category,
		public readonly DateTimeImmutable $supplyDate,
		public readonly string $type = self::TYPE_NORMAL,
		public readonly ?DateTimeImmutable $termsPresentedAt = null,
		public readonly ?int $termsRate = null,
		public readonly ?DateTimeImmutable $appliedAt = null,
		public readonly ?DateTimeImmutable $contractConcludedAt = null,
		public readonly ?int $contractRate = null,
		public readonly ?int $amendedContractRate = null,
		public readonly ?DateTimeImmutable $paidAt = null,
		public readonly bool $earlyHourBookedToPreviousDay = false,
		public readonly ?DateTimeImmutable $cashBasisOriginalDate = null
	) {
		if ( ! in_array( $category, self::TAXABLE_CATEGORIES, true ) && ! in_array( $category, self::NON_TAX_CATEGORIES, true ) ) {
			throw new InvalidArgumentException( 'Unknown tax category.' );
		}
		if ( ! in_array( $type, array( self::TYPE_NORMAL, self::TYPE_MAIL_ORDER, self::TYPE_SUBSCRIPTION ), true ) ) {
			throw new InvalidArgumentException( 'Unknown transaction type.' );
		}
		foreach ( array( $termsRate, $contractRate, $amendedContractRate ) as $stated_rate ) {
			if ( null !== $stated_rate && $stated_rate < 0 ) {
				throw new InvalidArgumentException( 'A stated tax rate must be non-negative.' );
			}
		}
		if ( self::TYPE_MAIL_ORDER === $type && ( null === $termsPresentedAt || null === $appliedAt ) ) {
			throw new InvalidArgumentException( 'Mail order requires the terms and application dates.' );
		}
		if ( self::TYPE_SUBSCRIPTION === $type && ( null === $contractConcludedAt || null === $paidAt ) ) {
			throw new InvalidArgumentException( 'Subscription requires the contract and payment dates.' );
		}
	}
}
