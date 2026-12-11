<?php
/**
 * Recalculate tax-inclusive prices using integer yen.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use InvalidArgumentException;
use OverflowException;

final class PriceRecalculator {
	public const ROUND_FLOOR   = 'floor';
	public const ROUND_HALF_UP = 'half_up';
	public const ROUND_CEIL    = 'ceil';

	/** Preserve the tax-exclusive price when converting between two tax rates. */
	public function convertInclusive( int $inclusivePrice, int $fromRate, int $toRate, string $mode = self::ROUND_FLOOR ): int {
		return $this->scale( $inclusivePrice, $this->inclusive_factor( $toRate ), $this->inclusive_factor( $fromRate ), $mode );
	}

	/** Calculate the tax included in the invoice total for one tax rate. */
	public function taxIncluded( int $inclusiveTotal, int $rate, string $mode = self::ROUND_FLOOR ): int {
		return $this->scale( $inclusiveTotal, $rate, $this->inclusive_factor( $rate ), $mode );
	}

	/**
	 * Preview a conversion without changing its inputs.
	 *
	 * @param array<int|string,int> $prices Current price by product ID.
	 * @return list<array{id: int|string, before: int, after: int, diff: int}>
	 */
	public function preview( array $prices, int $fromRate, int $toRate, string $mode = self::ROUND_FLOOR ): array {
		$divisor = $this->inclusive_factor( $fromRate );
		$factor  = $this->inclusive_factor( $toRate );
		$this->validate_mode( $mode );

		$rows = array();
		foreach ( $prices as $id => $price ) {
			$after  = $this->scale( $price, $factor, $divisor, $mode );
			$rows[] = array(
				'id'     => $id,
				'before' => $price,
				'after'  => $after,
				'diff'   => $after - $price,
			);
		}
		return $rows;
	}

	private function inclusive_factor( int $rate ): int {
		if ( $rate < 0 ) {
			throw new InvalidArgumentException( 'The rate must be non-negative.' );
		}
		if ( $rate > PHP_INT_MAX - 100 ) {
			throw new OverflowException( 'The tax-inclusive percentage exceeds the integer range.' );
		}
		return 100 + $rate;
	}

	private function validate_mode( string $mode ): void {
		if ( ! in_array( $mode, array( self::ROUND_FLOOR, self::ROUND_HALF_UP, self::ROUND_CEIL ), true ) ) {
			throw new InvalidArgumentException( 'Unknown rounding mode.' );
		}
	}

	/** Compute amount × factor / divisor, rounding only the final value. */
	private function scale( int $amount, int $factor, int $divisor, string $mode ): int {
		$this->validate_mode( $mode );
		if ( $amount < 0 ) {
			throw new InvalidArgumentException( 'The price must be non-negative.' );
		}
		if ( 0 === $factor ) {
			return 0;
		}
		// Split off the whole units so a large price never needs to be multiplied directly.
		$whole    = intdiv( $amount, $divisor );
		$fraction = $amount % $divisor;
		if ( $whole > intdiv( PHP_INT_MAX, $factor ) ) {
			throw new OverflowException( 'The result exceeds the integer range.' );
		}
		$whole *= $factor;
		if ( $fraction <= intdiv( PHP_INT_MAX, $factor ) ) {
			$product   = $fraction * $factor;
			$extra     = intdiv( $product, $divisor );
			$remainder = $product % $divisor;
		} else {
			list( $extra, $remainder ) = $this->scale_fraction( $fraction, $factor, $divisor );
		}
		$round_up = self::ROUND_CEIL === $mode && 0 !== $remainder;
		if ( self::ROUND_HALF_UP === $mode ) {
			$round_up = $remainder >= $divisor - $remainder;
		}
		$remaining = PHP_INT_MAX - $whole;
		if ( $extra > $remaining || ( $round_up && $extra === $remaining ) ) {
			throw new OverflowException( 'The result exceeds the integer range.' );
		}
		return $whole + $extra + (int) $round_up;
	}

	/**
	 * Multiply a proper fraction when its numerator times the factor exceeds the
	 * native range. Process the factor one bit at a time, carrying whole units.
	 * The quotient stays below the factor, and the remainder below the divisor.
	 *
	 * @return array{int,int} Quotient and remainder.
	 */
	private function scale_fraction( int $fraction, int $factor, int $divisor ): array {
		$quotient  = 0;
		$remainder = 0;
		foreach ( str_split( decbin( $factor ) ) as $bit ) {
			$quotient *= 2;
			if ( $remainder >= $divisor - $remainder ) {
				$remainder -= $divisor - $remainder;
				++$quotient;
			} else {
				$remainder += $remainder;
			}
			if ( '1' === $bit ) {
				if ( $remainder >= $divisor - $fraction ) {
					$remainder -= $divisor - $fraction;
					++$quotient;
				} else {
					$remainder += $fraction;
				}
			}
		}
		return array( $quotient, $remainder );
	}
}
