<?php
/**
 * Calculate the display price at one instant without touching the checkout.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Blocks;

use DomainException;
use InvalidArgumentException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\PriceRecalculator;
use TYStudio\TaxJP\Core\RateResolver;
use TYStudio\TaxJP\Core\Transaction;

final class PriceDisplay {
	public static function calculate( array $attributes, LawPack $pack, Clock $clock, bool $authorizedSimulation = false ): array {
		$resolver = $authorizedSimulation ? new RateResolver( $pack ) : RateResolver::forLiveUse( $pack );
		$net      = $attributes['net'] ?? '';
		if ( is_int( $net ) ) {
			$net = (string) $net;
		}
		if ( ! is_string( $net ) || strlen( $net ) > strlen( (string) PHP_INT_MAX ) ||
			! preg_match( '/\A[0-9]+\z/', $net ) || str_pad( ltrim( $net, '0' ), 1, '0' ) !== (string) (int) $net ) {
			throw new InvalidArgumentException( 'Expected a non-negative whole-yen price.' );
		}
		$rounding = $attributes['rounding'] ?? PriceRecalculator::ROUND_FLOOR;
		if ( ! in_array( $rounding, array( PriceRecalculator::ROUND_FLOOR, PriceRecalculator::ROUND_HALF_UP, PriceRecalculator::ROUND_CEIL ), true ) ) {
			throw new InvalidArgumentException( 'Invalid display rounding.' );
		}
		$special = $attributes['special'] ?? false;
		if ( ! in_array( $special, array( true, false, 'true', 'false', '1', '0' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid special display choice.' );
		}
		$mode = $attributes['mode'] ?? 'single';
		if ( 'restaurant' === $mode ) {
			$categories = array(
				'eat_in'   => Transaction::CATEGORY_STANDARD,
				'takeaway' => Transaction::CATEGORY_REDUCED_FOOD,
			);
		} elseif ( 'single' === $mode && in_array( $attributes['category'] ?? '', array_merge( Transaction::TAXABLE_CATEGORIES, Transaction::NON_TAX_CATEGORIES ), true ) ) {
			$categories = array( 'single' => $attributes['category'] );
		} else {
			throw new InvalidArgumentException( 'Choose a mode and a price category.' );
		}
		$at     = $clock->now();
		$prices = new PriceRecalculator();
		$rows   = array();
		foreach ( $categories as $key => $category ) {
			$result = $resolver->resolve( new Transaction( $category, $at ) );
			if ( $result->unconfirmed && ! $authorizedSimulation ) {
				throw new DomainException( 'No confirmed rate for this public display.' );
			}
			$alternates  = array();
			$special_ref = null;
			if ( in_array( $special, array( true, 'true', '1' ), true ) && Transaction::CATEGORY_REDUCED_FOOD === $category && 'bill' !== $pack->status && ! $result->unconfirmed ) {
				$local = $at->setTimezone( $pack->timezone )->format( 'Y-m-d\TH:i:s' );
				foreach ( $pack->displaySpecial as $window ) {
					$rate = $window['extra_rate'];
					if ( $local >= $window['from'] && $local < $window['to'] && $rate !== $result->rate ) {
						$alternates[ $rate ] = $prices->convertInclusive( (int) $net, 0, $rate, $rounding );
						$special_ref         = $window['qa_ref'];
						break;
					}
				}
			}
			$rows[ $key ] = array(
				'result'      => $result,
				'gross'       => null === $result->rate ? (int) $net : $prices->convertInclusive( (int) $net, 0, $result->rate, $rounding ),
				'alternates'  => $alternates,
				'special_ref' => $special_ref,
			);
		}
		return $rows;
	}

	public static function hasDisplayChangeToday( LawPack $pack, Clock $clock ): bool {
		if ( 'bill' === $pack->status ) {
			return false;
		}
		$today = $clock->now()->setTimezone( $pack->timezone )->format( 'Y-m-d' );
		foreach ( array_merge( $pack->periods, $pack->displaySpecial ) as $window ) {
			if ( substr( $window['from'], 0, 10 ) === $today || substr( $window['to'], 0, 10 ) === $today ) {
				return true;
			}
		}
		return false;
	}
}
