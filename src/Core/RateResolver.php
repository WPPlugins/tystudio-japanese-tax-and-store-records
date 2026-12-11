<?php
/**
 * Evaluates the supplied law pack and delivery facts without changing an order.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DateTimeImmutable;
use DomainException;

final class RateResolver {
	private bool $live_use = false;

	/** Pure calculation for simulations and tests. Live consumers use forLiveUse(). */
	public function __construct( private readonly LawPack $pack ) {}

	/** The caller's role, environment and request parameters cannot enable a bill. */
	public static function forLiveUse( LawPack $pack ): self {
		if ( 'bill' === $pack->status ) {
			throw new DomainException( 'Bill-stage rules are available for simulation only.' );
		}
		$resolver           = new self( $pack );
		$resolver->live_use = true;
		return $resolver;
	}

	public function resolve( Transaction $sale ): RateResult {
		$category = $sale->category;
		if ( in_array( $category, Transaction::NON_TAX_CATEGORIES, true ) ) {
			return $this->result( $category, null, 'merchant_category', null, true );
		}

		$date   = $this->local( $sale->supplyDate );
		$latest = null;
		foreach ( $this->pack->periods as $period ) {
			if ( $period['category'] !== $category || $date < $period['from'] ) {
				continue;
			}
			if ( $date < $period['to'] ) {
				return $this->in_period( $sale, $date, $period );
			}
			$latest = $period;
		}

		if ( null !== $latest ) {
			return $this->result( $category, $latest['after']['rate'], 'after_period', $latest['qa_ref'], $latest['after']['unconfirmed'] );
		}
		return $this->result( $category, $this->pack->baseRates[ $category ], 'base_rate', $this->pack->baseQaRefs[ $category ] );
	}

	/** A refund uses the immutable original line, including its tax classification. */
	public function resolveForReturn( RateResult $original ): RateResult {
		if ( $this->live_use ) {
			$original->assertLiveUseAllowed();
		}
		return new RateResult(
			$original->category,
			$original->rate,
			'return_uses_original_rate',
			null === $original->rate ? null : $this->pack->returns['qa_ref'],
			$original->unconfirmed,
			$this->pack->version,
			$this->pack->status,
			$original
		);
	}

	/** Candidate display rates for food, subject to the conditions for special price displays. */
	public function allowedDisplayRates( DateTimeImmutable $date ): array {
		$actual = $this->resolve( new Transaction( Transaction::CATEGORY_REDUCED_FOOD, $date ) );
		$rates  = array( $actual->rate );
		$local  = $this->local( $date );
		foreach ( $this->pack->displaySpecial as $window ) {
			if ( $local >= $window['from'] && $local < $window['to'] && ! in_array( $window['extra_rate'], $rates, true ) ) {
				$rates[] = $window['extra_rate'];
			}
		}
		return $rates;
	}

	private function in_period( Transaction $sale, string $date, array $period ): RateResult {
		$category = $sale->category;
		$early    = $this->pack->transitionFor( 'early_hour', $period );
		if ( $sale->earlyHourBookedToPreviousDay && null !== $early && $date < $early['until'] ) {
			return $this->result( $category, $early['rate'], 'early_hour_booked_to_previous_day', $early['qa_ref'] );
		}
		$cash = $this->pack->transitionFor( 'cash_basis', $period );
		if ( null !== $sale->cashBasisOriginalDate && null !== $cash && $this->local( $sale->cashBasisOriginalDate ) < $period['from'] ) {
			return $this->result( $category, $cash['rate'], 'cash_basis_special', $cash['qa_ref'] );
		}

		$rule = $this->pack->transitionFor( $sale->type, $period );
		if ( null !== $rule && Transaction::TYPE_MAIL_ORDER === $sale->type ) {
			if ( $sale->termsRate !== $period['rate']
				&& $this->local( $sale->termsPresentedAt ) < $rule['terms_before']
				&& $this->local( $sale->appliedAt ) < $rule['applied_before'] ) {
				return $this->result( $category, $rule['rate'], 'mail_order_transitional', $rule['qa_ref'] );
			}
			return $this->result( $category, $period['rate'], 'mail_order_period_rate', $rule['qa_ref'] );
		}
		if ( null !== $rule && Transaction::TYPE_SUBSCRIPTION === $sale->type ) {
			if ( $sale->contractRate !== $period['rate'] && $sale->amendedContractRate !== $period['rate']
				&& $this->local( $sale->contractConcludedAt ) < $rule['contract_before']
				&& $this->local( $sale->paidAt ) < $rule['paid_before'] ) {
				return $this->result( $category, $rule['rate'], 'subscription_transitional', $rule['qa_ref'] );
			}
			return $this->result( $category, $period['rate'], 'subscription_period_rate', $rule['qa_ref'] );
		}
		return $this->result( $category, $period['rate'], 'period_rate', $period['qa_ref'] );
	}

	private function local( DateTimeImmutable $date ): string {
		return $date->setTimezone( $this->pack->timezone )->format( 'Y-m-d\TH:i:s' );
	}

	private function result( string $category, ?int $rate, string $reason, ?string $reference, bool $unconfirmed = false ): RateResult {
		return new RateResult( $category, $rate, $reason, $reference, $unconfirmed, $this->pack->version, $this->pack->status );
	}
}
