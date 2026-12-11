<?php
/**
 * Read-only single-line estimate using explicit Japan time and integer yen.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DateTimeImmutable;
use InvalidArgumentException;

final class TaxSimulation {
	public function __construct( private readonly LawPack $pack ) {}

	/** Resolve an ordinary supply for a strictly validated local time in the pack's zone. */
	public function rateAt( mixed $time, string $category ): RateResult {
		if ( ! is_string( $time ) || ! preg_match( '/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $time ) ) {
			throw new InvalidArgumentException( 'Expected a local date and time.' );
		}
		$format = 'Y-m-d\TH:i';
		$at     = DateTimeImmutable::createFromFormat( '!' . $format, $time, $this->pack->timezone );
		if ( false === $at || $at->format( $format ) !== $time ) {
			throw new InvalidArgumentException( 'Invalid date or time in Japan.' );
		}
		return ( new RateResolver( $this->pack ) )->resolve( new Transaction( $category, $at ) );
	}

	/** @return array{result: RateResult, tax: ?int, total: int} */
	public function calculate( mixed $time, mixed $category, mixed $net, mixed $rounding ): array {
		if ( ! is_string( $net ) || strlen( $net ) > strlen( (string) PHP_INT_MAX ) || ! preg_match( '/\A[0-9]+\z/', $net ) ) {
			throw new InvalidArgumentException( 'Expected an integer yen amount.' );
		}
		$yen = (int) $net;
		if ( ltrim( $net, '0' ) !== ltrim( (string) $yen, '0' ) ) {
			throw new InvalidArgumentException( 'Amount exceeds the supported yen range.' );
		}
		if ( ! is_string( $category ) || ! in_array( $rounding, array( PriceRecalculator::ROUND_FLOOR, PriceRecalculator::ROUND_HALF_UP, PriceRecalculator::ROUND_CEIL ), true ) ) {
			throw new InvalidArgumentException( 'Invalid sample category or rounding method.' );
		}
		$result = $this->rateAt( $time, $category );
		$total  = null === $result->rate ? $yen : ( new PriceRecalculator() )->convertInclusive( $yen, 0, $result->rate, $rounding );
		return array(
			'result' => $result,
			'tax'    => null === $result->rate ? null : $total - $yen,
			'total'  => $total,
		);
	}
}
