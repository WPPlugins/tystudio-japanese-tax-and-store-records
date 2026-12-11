<?php
/** Compare stored order facts without deciding a merchant's tax classification. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Audit;

use TYStudio\TaxJP\Evidence\OrderEvidence;

final class OrderAudit {
	/** Lower numbers sort first. These stable rule codes are also used by stored reports. */
	public const RULES = array(
		'order_changed'           => 1,
		'removed_line'            => 1,
		'missing_evidence'        => 2,
		'missing_category'        => 2,
		'missing_rate'            => 2,
		'duplicate_rate'          => 2,
		'subscription_dates'      => 2,
		'mail_dates'              => 2,
		'alcohol_category'        => 2,
		'overdue_job'             => 2,
		'duplicate_configuration' => 2,
		'later_observation'       => 3,
		'exclusive_display'       => 3,
		'other_rate_filter'       => 3,
	);

	public static function check( array $order, array $evidence ): array {
		$records = array_column( $evidence, null, 'line_key' );
		$hits    = array();
		foreach ( $order['lines'] as $id => $line ) {
			$facts = OrderEvidence::lineInputs( $order, (int) $id );
			$rules = array();
			if ( null === $facts['category'] ) {
				$rules[] = 'missing_category'; }
			if ( 'reduced_food' === $facts['category'] && preg_match( '/日本酒|ワイン/u', $line['name'] ) ) {
				$rules[] = 'alcohol_category';
			}
			if ( 'subscription' === $facts['transaction_type'] && ( empty( $facts['dates']['contract_at'] ) || empty( $facts['dates']['paid_at'] ) ) ) {
				$rules[] = 'subscription_dates';
			}
			if ( 'mail_order' === $facts['transaction_type'] && ( empty( $facts['dates']['terms_presented_at'] ) || empty( $facts['dates']['applied_at'] ) ) ) {
				$rules[] = 'mail_dates';
			}
			foreach ( $facts['rates'] as $rate ) {
				if ( 1 < count( $rate['tax_items'] ) ) {
					$rules[] = 'duplicate_rate'; }
				if ( empty( $rate['tax_items'] ) || in_array( null, array_column( $rate['tax_items'], 'rate_percent' ), true ) ) {
					$rules[] = 'missing_rate'; }
			}
			if ( ! isset( $records[ $id ] ) ) {
				$rules[] = 'missing_evidence';
			} else {
				$row = $records[ $id ];
				if ( 'wc_order_review' === $row['reason_code'] ) {
					$rules[] = 'later_observation'; }
				if ( self::comparison( $row['inputs'] ) !== self::comparison( $facts ) ) {
					$rules[] = 'order_changed'; }
				unset( $records[ $id ] );
			}
			foreach ( array_unique( $rules ) as $rule ) {
				$hits[] = self::finding( $order['id'], (int) $id, $rule );
			}
		}
		foreach ( array_keys( $records ) as $id ) {
			$hits[] = self::finding( $order['id'], (int) $id, 'removed_line' );
		}
		return $hits;
	}

	public static function finding( int $order, int $line, string $rule ): array {
		return array(
			'order_id'  => $order,
			'line_id'   => $line,
			'rule_code' => $rule,
			'severity'  => self::RULES[ $rule ],
		);
	}

	private static function decimal( mixed $raw ): ?string {
		if ( null === $raw ) {
			return null; }
		$raw = (string) $raw;
		if ( ! preg_match( '/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', $raw, $m ) ) {
			return $raw; }
		$frac   = rtrim( $m[3] ?? '', '0' );
		$whole  = ltrim( $m[2], '0' );
		$digits = ( '' === $whole ? '0' : $whole ) . ( '' === $frac ? '' : '.' . $frac );
		return '0' === $digits ? '0' : $m[1] . $digits;
	}

	private static function comparison( array $facts ): array {
		$keys   = array( 'product_id', 'variation_id', 'category', 'transaction_type', 'wc_tax_class', 'currency' );
		$result = array_intersect_key( $facts, array_flip( $keys ) );
		foreach ( array( 'subtotal', 'total', 'quantity' ) as $k ) {
			$result[ $k ] = self::decimal( $facts[ $k ] ?? null );
		}
		// Later confirmation of a contract or a payment is not a change in the saved amount.
		$rates = array();
		foreach ( $facts['rates'] ?? array() as $rate ) {
			$items = array();
			foreach ( $rate['tax_items'] as $item ) {
				$items[ (string) $item['order_tax_item_id'] ] = self::decimal( $item['rate_percent'] );
			}
			ksort( $items );
			$rates[ (string) $rate['rate_id'] ] = array( self::decimal( $rate['subtotal'] ), self::decimal( $rate['total'] ), $items );
		}
		ksort( $rates );
		$result['rates'] = $rates;
		ksort( $result );
		return $result;
	}
}
