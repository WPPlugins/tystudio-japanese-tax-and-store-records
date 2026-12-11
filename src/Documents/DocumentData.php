<?php
/** Build a document exclusively from the saved order and merchant-confirmed facts. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Documents;

use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\RecordedAmounts;
use TYStudio\TaxJP\Adapters\WooCommerce\PurchaseRateEvidence;
use TYStudio\TaxJP\Core\RecordedYen;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\PriceRecalculator;
use TYStudio\TaxJP\Core\Transaction;
use TYStudio\TaxJP\Evidence\OrderEvidence;
use TYStudio\TaxJP\Japan\Payments\OfflinePayments;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;

final class DocumentData {
	public const TYPES = array( 'invoice', 'credit', 'receipt', 'delivery', 'gift' );
	public const MODES = array( 'floor', 'half_up', 'ceil' );

	public static function yen( mixed $value ): int {
		return RecordedYen::whole( $value ); }

	private static function groups( array $lines, string $mode, ?LawPack $pack = null, ?array $saved_taxes = null, array $purchases = array() ): array {
		if ( ! $lines || ! in_array( $mode, self::MODES, true ) ) {
			throw new DomainException( 'amount' ); }
		$groups    = array();
		$inclusive = $lines[0]['inclusive'] ?? false;
		foreach ( $lines as $line ) {
			$category = $line['category'];
			$rate     = $line['rate'];
			if ( 'shipping' === $category && null === $rate && 0 === $line['net'] ) {
				continue; }
			if ( in_array( $category, Transaction::NON_TAX_CATEGORIES, true ) && null === $rate ) {
				$key = $category;
			} elseif ( in_array( $category, array_merge( Transaction::TAXABLE_CATEGORIES, array( 'shipping', 'fee' ) ), true ) && is_int( $rate ) ) {
				$period = $purchases[ $line['id'] ?? 0 ] ?? null;
				if ( null !== $period ) {
					if ( $period['percent'] !== $rate || ! PurchaseRateEvidence::contains( $period, $line['date'] ?? '' ) ) {
						throw new DomainException( 'rate_period_settlement' );
					}
				}
				if ( empty( $period['scheduled'] ) && ! in_array( $rate, array( 8, 10 ), true ) ) {
					$pack ??= LawPack::bundled();
					$date   = $line['date'] ?? '';
					// Never infer or change the recorded rate. A newly introduced rate must also be in a confirmed period.
					if ( 'bill' === $pack->status || ! $date || ! array_filter(
						$pack->periods,
						static fn( array $period ): bool =>
						$category === $period['category'] && $rate === $period['rate'] && $date >= substr( $period['from'], 0, 10 ) && $date < substr( $period['to'], 0, 10 )
					) ) {
						throw new DomainException( 'classification' ); }
				}
				$key = $rate;
			} else {
				throw new DomainException( 'classification' ); }
			$groups[ $key ]      ??= array(
				'rate' => $rate,
				'net'  => 0,
				'tax'  => 0,
			);
			$groups[ $key ]['net'] = self::yen( $groups[ $key ]['net'] + $line['net'] );
		}
		foreach ( $groups as $key => &$group ) {
			if ( $group['net'] < 0 ) {
				throw new DomainException( 'amount' ); }
			if ( null !== $group['rate'] ) {
				$cents = $group['net'] * $group['rate'];
				$bias  = match ( $mode ) {
					'floor' => 0, 'half_up' => 50, 'ceil' => 99 };
				$group['tax'] = intdiv( $cents + $bias, 100 );
				if ( $inclusive ) {
					$calculator = new PriceRecalculator();
					if ( isset( $saved_taxes[ $key ] ) ) {
						$group['tax'] = $saved_taxes[ $key ];
						if ( $group['tax'] < 0 || $calculator->taxIncluded( self::yen( $group['net'] + $group['tax'] ), $group['rate'], $mode ) !== $group['tax'] ) {
							throw new DomainException( 'amount' ); }
					} else {
						// Across separate printed dates, accept a derived tax only if there is exactly one matching integer.
						$candidates = array_filter(
							range( max( 0, $group['tax'] - 2 ), $group['tax'] + 2 ),
							static fn( int $tax ): bool =>
							$calculator->taxIncluded( self::yen( $group['net'] + $tax ), $group['rate'], $mode ) === $tax
						);
						if ( 1 !== count( $candidates ) ) {
							throw new DomainException( 'amount' ); }
						$group['tax'] = reset( $candidates );
					}
				}
			}
		}
		unset( $group );
		ksort( $groups );
		return $groups;
	}

	public static function breakdown( array $lines, array $savedTaxes, int $total, string $mode, ?LawPack $pack = null, array $purchases = array() ): array {
		$groups = self::groups( $lines, $mode, $pack, $savedTaxes, $purchases );
		$sum    = 0;
		foreach ( $groups as $key => $group ) {
			if ( null !== $group['rate'] ) {
				if ( ! array_key_exists( $key, $savedTaxes ) || $group['tax'] !== $savedTaxes[ $key ] ) {
					throw new DomainException( 'amount' ); }
				unset( $savedTaxes[ $key ] );
			}
			$sum = self::yen( $sum + $group['net'] + $group['tax'] );
		}
		if ( array_filter( $savedTaxes ) || $total !== $sum ) {
			throw new DomainException( 'amount' ); }
		return $groups;
	}

	/** For separately issued dates, round once per individual document and reconcile the set to Woo. */
	public static function periods( array $lines, string $mode, array $savedTaxes, int $total, array $purchases = array() ): array {
		$by_date = array();
		foreach ( $lines as $line ) {
			$by_date[ $line['date'] ][] = $line; }
		ksort( $by_date );
		$periods = array();
		foreach ( $by_date as $date => $items ) {
			$groups = self::groups( $items, $mode, null, null, $purchases );
			$gross  = 0;
			foreach ( $groups as $key => $group ) {
				if ( null !== $group['rate'] ) {
					if ( ! array_key_exists( $key, $savedTaxes ) ) {
						throw new DomainException( 'amount' ); }
					$savedTaxes[ $key ] -= $group['tax'];
				}
				$gross = self::yen( $gross + $group['net'] + $group['tax'] );
			}
			$total           -= $gross;
			$periods[ $date ] = array(
				'date'   => $date,
				'lines'  => $items,
				'groups' => $groups,
				'total'  => $gross,
			);
		}
		if ( 0 !== $total || array_filter( $savedTaxes ) ) {
			throw new DomainException( 'amount' ); }
		return $periods;
	}

	public static function day( mixed $day, Clock $clock ): string {
		if ( ! is_string( $day ) || ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m ) || (int) $m[1] < 1000 ||
			! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $day > $clock->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' ) ) {
			throw new DomainException( 'date' ); }
		return $day;
	}

	private static function label( mixed $value, bool $optional = false ): string {
		if ( ! is_string( $value ) || ( ! $optional && '' === trim( $value ) ) || strlen( $value ) > 640 || preg_match( '/[<>\p{C}]/u', $value ) !== 0 ) {
			throw new DomainException( 'identity' ); }
		return trim( $value );
	}

	private static function registration( mixed $number, bool $optional ): string {
		if ( '' === $number && $optional ) {
			return ''; }
		if ( ! is_string( $number ) || ! preg_match( '/\AT[0-9]{13}\z/', $number ) ) {
			throw new DomainException( 'registration' ); }
		return $number;
	}

	public static function amounts( WC_Order $order, ?WC_Order_Refund $refund = null ): array {
		return RecordedAmounts::read( $order, $refund );
	}

	/** Preserve the optional discount reference only when every saved product difference reconciles to the order. */
	private static function discounts( WC_Order $order, array $lines, bool $separate ): array {
		try {
			$expected = self::yen( $order->get_discount_total( 'edit' ) );
			if ( $expected <= 0 ) {
				return array(); }
			$by_id = array();
			foreach ( $lines as $line ) {
				$by_id[ $line['id'] ][ $separate ? $line['date'] : '' ] = $line['rate'] ?? $line['category']; }
			$groups = array();
			$sum    = 0;
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					return array(); }
				$before = explode( '.', (string) $item->get_subtotal( 'edit' ), 2 );
				$after  = explode( '.', (string) $item->get_total( 'edit' ), 2 );
				if ( ! ctype_digit( $before[0] ) || ! ctype_digit( $after[0] ) ) {
					return array(); }
				$fractions = array( $before[1] ?? '0', $after[1] ?? '0' );
				if ( ! ctype_digit( $fractions[0] ) || ! ctype_digit( $fractions[1] ) || rtrim( $fractions[0], '0' ) !== rtrim( $fractions[1], '0' ) ) {
					return array(); }
				$amount = self::yen( $before[0] ) - self::yen( $after[0] );
				if ( 0 === $amount ) {
					continue; }
				$dates = $by_id[ $item->get_id() ] ?? array();
				$taxes = $item->get_taxes( 'edit' );
				if ( $amount < 0 || count( $dates ) !== 1 || array_keys( $taxes['subtotal'] ?? array() ) !== array_keys( $taxes['total'] ?? array() ) ) {
					return array(); }
				$date                    = array_key_first( $dates );
				$key                     = $dates[ $date ];
				$groups[ $date ][ $key ] = self::yen( ( $groups[ $date ][ $key ] ?? 0 ) + $amount );
				$sum                     = self::yen( $sum + $amount );
			}
		} catch ( DomainException $error ) {
			return array(); }
		if ( $sum !== $expected ) {
			return array(); }
		foreach ( $groups as &$rates ) {
			ksort( $rates ); }
		unset( $rates );
		return $groups;
	}

	/** Respect staff-recorded fulfillment. Split a line only when its actual whole-yen unit price is unambiguous. */
	private static function dated_lines( int $order, array $lines, string $day, bool $credit, array &$facts ): array {
		global $wpdb;
		Schema::ensure();
		$facts = $wpdb->get_results( $wpdb->prepare( 'SELECT line_id,occurred_date_jst,units,recorded_at,rate_evidence FROM %i WHERE order_id=%d AND kind=%s ORDER BY id', $wpdb->prefix . 'tytj_fulfillment', $order, 'delivery' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$deliveries = array();
		foreach ( $facts as $fact ) {
			$id                         = (int) $fact['line_id'];
			$date                       = $fact['occurred_date_jst'];
			$deliveries[ $id ][ $date ] = ( $deliveries[ $id ][ $date ] ?? 0 ) + (int) $fact['units'];
		}
		$output = array();
		foreach ( $lines as $line ) {
			$dates = $deliveries[ $line['id'] ] ?? array();
			if ( ! $dates ) {
				$output[] = $line + array( 'date' => $day );
				continue; }
			if ( $credit ) {
				if ( ! isset( $dates[ $day ] ) || $dates[ $day ] < $line['qty'] ) {
					throw new DomainException( 'date' ); }
				$output[] = $line + array( 'date' => $day );
				continue;
			}
			$ordered_units   = $line['qty'];
			$delivered_units = array_sum( $dates );
			// WooCommerce stock filters may return a whole quantity as a float.
			if ( is_float( $ordered_units ) && (float) (int) $ordered_units === $ordered_units ) {
				$ordered_units = (int) $ordered_units;
			}
			if ( ! is_int( $delivered_units ) || $delivered_units < 1 || $ordered_units !== $delivered_units || ( count( $dates ) > 1 && 0 !== $line['net'] % $delivered_units ) ) {
				throw new DomainException( 'delivery' ); }
			foreach ( $dates as $date => $quantity ) {
				$part         = $line;
				$part['qty']  = $quantity;
				$part['net']  = 1 === count( $dates ) ? $line['net'] : intdiv( $line['net'], $delivered_units ) * $quantity;
				$part['date'] = $date;
				$output[]     = $part;
			}
		}
		return $output;
	}

	/** A receipt covering the whole order must agree with any staff-confirmed movements of money. */
	private static function received( WC_Order $order, int $gross ): array {
		global $wpdb;
		$id     = $order->get_id();
		$table  = $wpdb->prefix . 'tytj_settlements';
		$latest = $wpdb->get_var( $wpdb->prepare( 'SELECT event FROM %i WHERE order_id=%d ORDER BY revision DESC LIMIT 1', $table, $id ) );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$confirmed = $wpdb->get_row( $wpdb->prepare( 'SELECT paid,target FROM %i WHERE order_id=%d AND event=%s ORDER BY revision DESC LIMIT 1', $table, $id, 'confirmed' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( 'approved' === $latest || ( $confirmed && ( (int) $confirmed['paid'] !== $gross || (int) $confirmed['target'] !== $gross - self::yen( $order->get_total_refunded() ) ) ) ) {
			throw new DomainException( 'unpaid' ); }
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT occurred_date_jst,units FROM %i WHERE order_id=%d AND kind=%s ORDER BY occurred_date_jst,id', $wpdb->prefix . 'tytj_fulfillment', $id, 'receipt' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$by_day = array();
		foreach ( $rows as $row ) {
			$day            = $row['occurred_date_jst'];
			$by_day[ $day ] = self::yen( ( $by_day[ $day ] ?? 0 ) + (int) $row['units'] ); }
		if ( $by_day && array_sum( $by_day ) !== $gross ) {
			throw new DomainException( 'unpaid' ); }
		return $by_day;
	}

	public static function build( WC_Order $order, string $type, array $form, Clock $clock ): array {
		return CheckedRead::run(
			static function () use ( $order, $type, $form, $clock ): array {
				if ( ! in_array( $type, self::TYPES, true ) || 'shop_order' !== $order->get_type() || in_array( $order->get_status( 'edit' ), array( 'cancelled', 'trash', 'checkout-draft', 'failed', 'auto-draft' ), true ) ||
				'1' !== ( $form['confirmed'] ?? '' ) ) {
					throw new DomainException( 'order' ); }
				$date      = self::day( $form['date'] ?? null, $clock );
				$qualified = in_array( $type, array( 'invoice', 'credit' ), true );
				$data      = array(
					'type'               => $type,
					'order'              => $order->get_id(),
					'owner'              => (int) $order->get_customer_id( 'edit' ),
					'issuer'             => self::label( $form['issuer'] ?? null ),
					'recipient'          => self::label( $form['recipient'] ?? null ),
					'date'               => $date,
					'registration'       => self::registration( $form['registration'] ?? '', ! $qualified ),
					'buyer_registration' => self::registration( $form['buyer_registration'] ?? '', true ),
					'refund'             => 0,
					'refund_status'      => self::refundStatus( $order ),
					'appearance'         => DocumentHtml::appearance(),
					'lines'              => array(),
					'groups'             => array(),
				);
				if ( 'gift' === $type ) {
					foreach ( $order->get_items( 'line_item' ) as $item ) {
						if ( ! $item instanceof WC_Order_Item_Product ) {
							throw new DomainException( 'order' ); }
						$data['lines'][] = array(
							'name' => $item->get_name( 'edit' ),
							'qty'  => $item->get_quantity( 'edit' ),
						);
					}
					if ( ! $data['lines'] ) {
						throw new DomainException( 'order' ); }
					$data['buyer_registration'] = '';
					$data['registration']       = '';
					return $data;
				}
				$refund = null;
				if ( 'invoice' === $type && self::awaitingPayment( $order ) && in_array( $order->get_payment_method( 'edit' ), array( 'bacs', 'tytj_postal' ), true ) ) {
					$note = OfflinePayments::savedNote( $order );
					if ( '' !== $note ) {
						$data['transfer_note'] = $note; }
				}
				if ( 'credit' === $type ) {
					$refund = wc_get_order( (int) ( $form['refund'] ?? 0 ) );
					if ( ! $refund instanceof WC_Order_Refund || $refund->get_parent_id( 'edit' ) !== $order->get_id() ) {
						throw new DomainException( 'refund' ); }
					$data['refund']      = $refund->get_id();
					$data['return_date'] = self::day( $form['return_date'] ?? null, $clock );
					if ( $data['return_date'] < $date ) {
						throw new DomainException( 'date' ); }
				}
				if ( 'receipt' === $type ) {
					$paid = $order->get_date_paid( 'edit' );
					if ( ! $paid || ! in_array( $order->get_status(), array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) ), true ) ) {
						throw new DomainException( 'unpaid' ); }
					$data['paid_date'] = wp_date( 'Y-m-d', $paid->getTimestamp(), new DateTimeZone( 'Asia/Tokyo' ) );
				}
				$amounts       = self::amounts( $order, $refund );
				$deliveries    = array();
				$data['lines'] = self::dated_lines( $order->get_id(), $amounts['lines'], $date, null !== $refund, $deliveries );
				$dates         = array_unique( array_column( $data['lines'], 'date' ) );
				sort( $dates );
				if ( $dates ) {
					$data['date'] = reset( $dates ) . ( count( $dates ) > 1 ? ' – ' . end( $dates ) : '' ); }
				// Keep a digest of the existing immutable order evidence with the new issue; never expose it to the recipient.
				$evidence         = OrderEvidence::read( $order->get_id() );
				$purchases        = PurchaseRateEvidence::forLines( $order, $evidence, $data['lines'], $deliveries, $clock->now()->format( 'Y-m-d H:i:s' ) );
				$data['evidence'] = hash( 'sha256', json_encode( $evidence, JSON_THROW_ON_ERROR ) );
				$data['total']    = $amounts['total'];
				if ( 'receipt' === $type ) {
					$data['payments'] = self::received( $order, $data['total'] );
					if ( $data['payments'] ) {
						$data['paid_date'] = implode( ', ', array_keys( $data['payments'] ) ); }
				}
				if ( 'invoice' === $type && 'separate' === ( $form['period_mode'] ?? '' ) && count( $dates ) > 1 ) {
					$data['periods'] = self::periods( $data['lines'], $form['rounding'] ?? '', $amounts['taxes'], $data['total'], $purchases );
				} else {
					$data['groups'] = self::breakdown( $data['lines'], $amounts['taxes'], $data['total'], $form['rounding'] ?? '', null, $purchases );
				}
				if ( null === $refund && '' === $data['refund_status'] ) {
					$separate = isset( $data['periods'] );
					foreach ( self::discounts( $order, $data['lines'], $separate ) as $day => $discounts ) {
						if ( $separate ) {
							$data['periods'][ $day ]['discounts'] = $discounts; } else {
												$data['discounts'] = $discounts; }
					}
				}
				if ( $qualified && ! array_filter( $data['lines'], static fn( array $line ): bool => null !== $line['rate'] ) ) {
					throw new DomainException( 'classification' ); }
				return $data;
			}
		);
	}

	/**
	 * Whether the order still waits for its payment: pending or on hold, without a payment date and
	 * without a refund. Only then does an invoice carry the payment instructions saved with the order,
	 * at its first issue and at every reissue.
	 */
	public static function awaitingPayment( WC_Order $order ): bool {
		return $order->has_status( array( 'pending', 'on-hold' ) ) && ! $order->get_date_paid( 'edit' ) && '' === self::refundStatus( $order );
	}

	public static function refundStatus( WC_Order $order ): string {
		$refunded = self::yen( $order->get_total_refunded() );
		if ( $refunded <= 0 ) {
			return ''; }
		return $refunded >= self::yen( $order->get_total( 'edit' ) ) ? 'full' : 'partial';
	}
}
