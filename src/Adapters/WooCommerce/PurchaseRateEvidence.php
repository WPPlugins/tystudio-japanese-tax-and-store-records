<?php
/** Bind scheduled Woo percentages to the checkout record and merchant's approved period. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use WC_Order;
use WC_Order_Item_Tax;

final class PurchaseRateEvidence {
	public const META = '_tytj_purchase_rate_period';

	public static function read( WC_Order_Item_Tax $item ): ?array {
		$rows = array_values( $item->get_meta( self::META, false, 'edit' ) );
		if ( ! $rows ) {
			return null;
		}
		if ( 1 !== count( $rows ) || ! is_array( $rows[0]->value ) ) {
			throw new DomainException( 'classification' );
		}
		return $rows[0]->value;
	}

	public static function digest( array $record ): string {
		return hash( 'sha256', wp_json_encode( $record, JSON_THROW_ON_ERROR ) );
	}

	public static function contains( array $period, string $day ): bool {
		return '' !== $day && $period['from'] <= $day && ( '' === $period['until'] || $day < $period['until'] );
	}

	public static function ancillaryDigest( WC_Order $order ): string {
		$rows = array();
		foreach ( $order->get_items( array( 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Fee && ! $item instanceof \WC_Order_Item_Shipping ) {
				throw new DomainException( 'classification' );
			}
			$ids = array_keys( $item->get_taxes( 'edit' )['total'] ?? array() );
			sort( $ids, SORT_NUMERIC );
			$rows[ $item->get_id() ] = array( $item->get_type(), $ids );
		}
		ksort( $rows, SORT_NUMERIC );
		return self::digest( $rows );
	}

	private static function verify_product( \WC_Order_Item_Product $item, array $observed ): void {
		$current = $item->get_taxes( 'edit' );
		foreach ( array( 'subtotal', 'total' ) as $part ) {
			$ids = array();
			foreach ( $observed as $row ) {
				if ( isset( $row[ $part ] ) ) {
					$ids[] = $row['rate_id'];
				}
			}
			$saved = array_keys( $current[ $part ] ?? array() );
			sort( $saved, SORT_NUMERIC );
			sort( $ids, SORT_NUMERIC );
			if ( $saved !== $ids ) {
				throw new DomainException( 'classification' );
			}
		}
	}

	/** Match each saved tax item against the independent per-order checkout evidence and settings snapshot. */
	public static function forLines( WC_Order $order, array $evidence, array $dated, array $deliveries, string $recorded ): array {
		$receipts = array();
		$digests  = array();
		$audits   = array();
		foreach ( $order->get_taxes() as $item ) {
			$record = self::read( $item );
			if ( null === $record ) {
				continue;
			}
			$log = $record['registration_id'] ?? null;
			$key = $record['key'] ?? null;
			if ( ! is_int( $log ) || $log < 1 || ! is_string( $key ) || ( 'native' !== $key && ! wp_is_uuid( $key, 4 ) ) ) {
				throw new DomainException( 'classification' );
			}
			$audits[ $log ] ??= RatePeriods::audit( $log );
			$audit            = $audits[ $log ];
			$instant          = $record['purchased_utc'] ?? '';
			$at               = is_string( $instant ) && preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $instant )
				? DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $instant, new DateTimeZone( 'UTC' ) ) : false;
			$rate             = RecordedAmounts::ratePercent( $item );
			if ( ! $audit || ( $record['registration_hash'] ?? null ) !== $audit['hash'] || null === $rate || ! preg_match( '/\A(?:0|[1-9][0-9]?|100)(?:\.0+)?\z/', $rate )
				|| ! $at || $at->format( 'Y-m-d\TH:i:s\Z' ) !== $instant ) {
				throw new DomainException( 'classification' );
			}
			$day       = $at->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
			$id        = $item->get_rate_id( 'edit' );
			$signature = $record['period']['signature'] ?? null;
			$period    = 'native' === $key && is_string( $signature ) ? RatePeriods::nativePeriod( $audit['periods'], $id, $signature, $day, (int) $rate ) : ( $audit['periods'][ $key ] ?? null );
			if ( ! is_array( $period ) || ( $record['period'] ?? null ) !== $period || $id !== $period['id'] || (int) $rate !== $period['percent'] || ! self::contains( $period, $day ) ) {
				throw new DomainException( 'classification' );
			}
			$receipts[ $id ]            = $period + array( 'scheduled' => 'native' !== $key );
			$digests[ $item->get_id() ] = self::digest( $record );
		}
		ksort( $digests, SORT_NUMERIC );
		$current            = $order->get_items();
		$found              = array();
		$ancillary          = self::ancillaryDigest( $order );
		$ancillary_verified = false;
		foreach ( $evidence as $event ) {
			// A Classic retry can replace all line IDs. Match only the current purchase lines.
			if ( 'wc_checkout' !== $event['reason_code'] || ! isset( $current[ $event['line_key'] ] ) ) {
				continue;
			}
			if ( ( $event['inputs']['purchase_rates'] ?? array() ) !== $digests ) {
				throw new DomainException( 'classification' );
			}
			$item = $current[ $event['line_key'] ];
			if ( ! $item instanceof \WC_Order_Item_Product || ! is_array( $event['inputs']['rates'] ?? null ) ) {
				throw new DomainException( 'classification' );
			}
			self::verify_product( $item, $event['inputs']['rates'] );
			if ( isset( $event['inputs']['ancillary_rate_digest'] ) ) {
				if ( $event['inputs']['ancillary_rate_digest'] !== $ancillary ) {
					throw new DomainException( 'classification' );
				}
				$ancillary_verified = true;
			}
			$found[ $event['line_key'] ] = true;
		}
		if ( $receipts && ( ! $found || array_diff_key( $current, $found ) ) ) {
			throw new DomainException( 'classification' );
		}
		$lines      = array();
		$line_rates = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Fee && ! $item instanceof \WC_Order_Item_Shipping ) {
				throw new DomainException( 'classification' );
			}
			$keys = array_keys( $item->get_taxes( 'edit' )['total'] ?? array() );
			if ( 1 === count( $keys ) ) {
				$line_rates[ $item->get_id() ] = $keys[0];
				if ( $receipts && ! $ancillary_verified && ! $item instanceof \WC_Order_Item_Product ) {
					throw new DomainException( 'classification' );
				}
			}
			if ( 1 === count( $keys ) && isset( $receipts[ $keys[0] ] ) ) {
				$lines[ $item->get_id() ] = $receipts[ $keys[0] ];
			}
		}
		$unrecorded = DeliveryRateEvidence::unrecorded( $order, $dated, $line_rates, $deliveries, $receipts );
		DeliveryRateEvidence::checkFormDates( $order, $unrecorded, $line_rates, $recorded, $receipts );
		return $lines;
	}
}
