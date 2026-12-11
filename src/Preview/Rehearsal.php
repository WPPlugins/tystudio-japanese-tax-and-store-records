<?php
/**
 * Compare the rule engine with the reviewed September 2026 bill examples.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Preview;

use DateTimeImmutable;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\RateResolver;
use TYStudio\TaxJP\Core\RateResult;
use TYStudio\TaxJP\Core\Transaction;

final class Rehearsal {
	/**
	 * Expectations are fixed examples, independent of the rules under test.
	 * An empty result means this pack has no reviewed series of examples.
	 *
	 * @return array<string, array{expected_rate:int, expected_ref:string, expected_provisional:bool, actual:RateResult, matches:bool}>
	 */
	public static function run( LawPack $pack ): array {
		if ( '2026.12.0' !== $pack->version || 'bill' !== $pack->status ) {
			return array();
		}
		$resolver     = new RateResolver( $pack );
		$date         = static fn( string $local ): DateTimeImmutable => new DateTimeImmutable( $local, $pack->timezone );
		$before       = $date( '2027-03-31 23:59:59' );
		$start        = $date( '2027-04-01 00:00:00' );
		$december     = $date( '2026-12-31' );
		$january      = $date( '2027-01-01' );
		$food         = Transaction::CATEGORY_REDUCED_FOOD;
		$original     = $resolver->resolve( new Transaction( $food, $before ) );
		$mail_order   = static fn( DateTimeImmutable $terms ): Transaction => new Transaction(
			$food,
			$start,
			Transaction::TYPE_MAIL_ORDER,
			termsPresentedAt: $terms,
			appliedAt: $before
		);
		$subscription = new Transaction(
			$food,
			$start,
			Transaction::TYPE_SUBSCRIPTION,
			contractConcludedAt: $december,
			paidAt: $before
		);
		return array(
			'before'        => self::compare( $original, 8, '問1-1' ),
			'start'         => self::compare( $resolver->resolve( new Transaction( $food, $start ) ), 1, '問1-1' ),
			'overnight'     => self::compare( $resolver->resolve( new Transaction( $food, $date( '2027-04-01 00:30:00' ), earlyHourBookedToPreviousDay: true ) ), 8, '問1-3' ),
			'mail_previous' => self::compare( $resolver->resolve( $mail_order( $december ) ), 8, '問1-6' ),
			'mail_cutoff'   => self::compare( $resolver->resolve( $mail_order( $january ) ), 1, '問1-6' ),
			'subscription'  => self::compare( $resolver->resolve( $subscription ), 8, '問1-6' ),
			'refund'        => self::compare( $resolver->resolveForReturn( $original ), 8, '問1-5' ),
			'reversion'     => self::compare( $resolver->resolve( new Transaction( $food, $date( '2029-04-01 00:00:00' ) ) ), 8, '問1-1', true ),
			'standard'      => self::compare( $resolver->resolve( new Transaction( Transaction::CATEGORY_STANDARD, $start ) ), 10, '問1-2' ),
			'newspaper'     => self::compare( $resolver->resolve( new Transaction( Transaction::CATEGORY_NEWSPAPER, $start ) ), 8, '問1-1注' ),
		);
	}

	private static function compare( RateResult $actual, int $rate, string $reference, bool $provisional = false ): array {
		return array(
			'expected_rate'        => $rate,
			'expected_ref'         => $reference,
			'expected_provisional' => $provisional,
			'actual'               => $actual,
			'matches'              => $rate === $actual->rate && $reference === $actual->qaRef && $provisional === $actual->unconfirmed,
		);
	}
}
