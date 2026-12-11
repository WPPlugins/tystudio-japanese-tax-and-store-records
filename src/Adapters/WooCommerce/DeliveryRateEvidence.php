<?php
/** Preserve the tax rules and regional evidence for the actual delivery day. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use WC_Order_Item_Product;

final class DeliveryRateEvidence {
	public static function eligible( mixed $location, int $id ): ?bool {
		global $wpdb;
		$native = \WC_Tax::_get_tax_rate( $id );
		if ( ! is_array( $location ) || empty( $location['country'] ) || ! isset( $native['tax_rate_class'] ) ) {
			return null;
		}
		if ( '' !== $native['tax_rate_country'] && $native['tax_rate_country'] !== $location['country'] ) {
			return false;
		}
		if ( '' !== $native['tax_rate_state'] && ( $location['state'] ?? '' ) !== $native['tax_rate_state'] ) {
			return empty( $location['state'] ) ? null : false;
		}
		if ( empty( $location['postcode'] ) || empty( $location['city'] ) ) {
			$types = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT location_type FROM %i WHERE tax_rate_id=%d', $wpdb->prefix . 'woocommerce_tax_rate_locations', $id ) );
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			foreach ( $types as $type ) {
				if ( empty( $location[ $type ] ) ) {
					return null;
				}
			}
		}
		return isset(
			\WC_Tax::find_rates(
				array_merge(
					$location,
					array(
						'tax_class'         => $native['tax_rate_class'],
						'tytj_native_order' => true,
					)
				)
			)[ $id ]
		);
	}

	/** The delivery date has no time component. Include each distinct approval state that could have applied on that JST day, up to confirmation. */
	private static function timeline( string $day, string $recorded, array $ids ): array {
		global $wpdb;
		$table    = $wpdb->prefix . 'tytj_changelog';
		$midnight = new DateTimeImmutable( $day, new DateTimeZone( 'Asia/Tokyo' ) );
		$utc      = new DateTimeZone( 'UTC' );
		$start    = $midnight->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$end      = min( $recorded, $midnight->setTime( 23, 59, 59 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
		$base     = $wpdb->get_row( $wpdb->prepare( 'SELECT id,new_value FROM %i WHERE setting_key=%s AND created_at<%s ORDER BY created_at DESC,id DESC LIMIT 1', $table, 'rate_periods', $start ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$states = $base ? array() : array( 0 => array() );
		$seen   = $base ? array() : array( PurchaseRateEvidence::digest( array() ) => true );
		$keep   = static function ( array $row ) use ( &$states, &$seen, $ids, $day ): void {
			$periods = json_decode( $row['new_value'], true );
			if ( ! is_array( $periods ) ) {
				throw new DomainException( 'classification' );
			}
			$relevant = array_filter( $periods, static fn( array $rule ): bool => array_key_exists( $rule['id'], $ids ) && PurchaseRateEvidence::contains( $rule, $day ) );
			$hash     = PurchaseRateEvidence::digest( $relevant );
			if ( ! isset( $seen[ $hash ] ) ) {
				$states[ (int) $row['id'] ] = $periods;
				$seen[ $hash ]              = true;
			}
		};
		if ( $base ) {
			$keep( $base );
		}
		$cursor = 0;
		$stamp  = $start;
		do {
			$changes = $wpdb->get_results( $wpdb->prepare( 'SELECT id,new_value,created_at FROM %i WHERE setting_key=%s AND created_at BETWEEN %s AND %s AND (created_at>%s OR id>%d) ORDER BY created_at,id LIMIT 100', $table, 'rate_periods', $stamp, $end, $stamp, $cursor ), ARRAY_A );
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			foreach ( $changes as $row ) {
				$keep( $row );
				$stamp  = $row['created_at'];
				$cursor = (int) $row['id'];
			}
		} while ( 100 === count( $changes ) );
		return $states;
	}

	private static function percent( mixed $value ): ?int {
		return is_string( $value ) && preg_match( '/\A(?:0|[1-9][0-9]?|100)(?:\.0+)?\z/', $value ) ? (int) $value : null;
	}

	private static function native( int $id, string $signature ): ?int {
		return RatePeriods::matches( $id, $signature ) ? self::percent( \WC_Tax::_get_tax_rate( $id )['tax_rate'] ?? null ) : null;
	}

	private static function coverage( array $states, array $rates, string $day, mixed $location ): array {
		$geography = array();
		foreach ( $states as $periods ) {
			foreach ( $periods as $period ) {
				$id        = $period['id'];
				$signature = $period['signature'];
				if ( ! array_key_exists( $id, $rates ) || ! PurchaseRateEvidence::contains( $period, $day ) || isset( $geography[ $signature ] ) ) {
					continue;
				}
				// When Woo's row changed, its current region cannot disprove the old region.
				$matches                 = RatePeriods::matches( $id, $signature );
				$native                  = $matches ? \WC_Tax::_get_tax_rate( $id ) : array();
				$geography[ $signature ] = array(
					'eligible' => $matches ? self::eligible( $location, $id ) : null,
					'native'   => self::percent( $native['tax_rate'] ?? null ),
				);
			}
		}
		return $geography;
	}

	/** Capture history before the insert. The insert checks the latest audit revision again. */
	public static function capture( WC_Order $order, WC_Order_Item_Product $product, string $day, string $recorded ): array {
		return CheckedRead::run(
			static function () use ( $order, $product, $day, $recorded ): array {
				$audit = RatePeriods::audit();
				if ( ( $audit['periods'] ?? array() ) !== RatePeriods::all() ) {
					throw new RuntimeException( 'The reviewed tax settings could not be read consistently.' );
				}
				$items = array( $product->get_id() => $product ) + $order->get_items( array( 'shipping', 'fee' ) );
				$lines = array();
				$rates = array();
				foreach ( $items as $id => $item ) {
					if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping && ! $item instanceof \WC_Order_Item_Fee ) {
						throw new DomainException( 'classification' );
					}
					$lines[ $id ] = array_keys( $item->get_taxes( 'edit' )['total'] ?? array() );
					foreach ( $lines[ $id ] as $rate_id ) {
						$rates[ $rate_id ] = null;
					}
				}
				$purchase_native = array();
				foreach ( $order->get_taxes() as $item ) {
					$id = $item->get_rate_id( 'edit' );
					if ( array_key_exists( $id, $rates ) ) {
						$rates[ $id ] = self::percent( RecordedAmounts::ratePercent( $item ) );
						$purchase     = $item->get_meta( PurchaseRateEvidence::META, true, 'edit' );
						if ( is_array( $purchase ) && 'native' !== ( $purchase['key'] ?? null ) && is_string( $purchase['period']['signature'] ?? null ) ) {
							$signature                     = $purchase['period']['signature'];
							$purchase_native[ $signature ] = self::native( $id, $signature );
						}
					}
				}
				$location  = $order->get_taxable_location();
				$states    = $audit ? self::timeline( $day, $recorded, $rates ) : array( 0 => array() );
				$geography = self::coverage( $states, $rates, $day, $location );
				$proof     = array(
					'version'         => 1,
					'order'           => $order->get_id(),
					'product_line'    => $product->get_id(),
					'day'             => $day,
					'recorded'        => $recorded,
					'states'          => array_map( array( PurchaseRateEvidence::class, 'digest' ), $states ),
					'coverage'        => $geography,
					'location_hash'   => is_array( $location ) ? PurchaseRateEvidence::digest( array_intersect_key( $location, array_flip( array( 'country', 'state', 'city', 'postcode' ) ) ) ) : '',
					'lines'           => $lines,
					'rates'           => $rates,
					'purchase_native' => $purchase_native,
				);
				return array(
					'revision' => $audit['id'] ?? 0,
					'json'     => wp_json_encode(
						array(
							'proof'  => $proof,
							'digest' => PurchaseRateEvidence::digest( $proof ),
						),
						JSON_THROW_ON_ERROR
					),
				);
			}
		);
	}

	private static function verify_rate( array $states, ?array $proof, int $id, ?int $saved, string $day, ?array $purchase ): void {
		$native_possible = false;
		$applicable      = false;
		$native          = array();
		foreach ( $states as $periods ) {
			$has_rule = false;
			foreach ( $periods as $period ) {
				if ( $id !== $period['id'] || ! PurchaseRateEvidence::contains( $period, $day ) ) {
					continue;
				}
				$has_rule = true;
				$coverage = $proof['coverage'][ $period['signature'] ] ?? null;
				if ( null !== $proof && ( ! is_array( $coverage ) || ! array_key_exists( 'eligible', $coverage ) || ! array_key_exists( 'native', $coverage ) ) ) {
					throw new DomainException( 'classification' );
				}
				if ( false === ( $coverage['eligible'] ?? null ) ) {
					if ( $coverage['native'] !== $saved ) {
						throw new DomainException( 'rate_period_settlement' );
					}
					$native_possible = true;
					continue;
				}
				if ( null === ( $coverage['eligible'] ?? null ) ) {
					$native_possible = true;
				}
				$applicable = true;
				if ( $saved !== $period['percent'] ) {
					throw new DomainException( 'rate_period_settlement' );
				}
				if ( null === $proof ) {
					// The signed Woo row includes its native rate. A matching row can resolve an equal-rate change in an old delivery.
					$native[] = self::native( $id, $period['signature'] );
				} else {
					$native[] = $coverage['native'] ?? null;
				}
			}
			$native_possible = $native_possible || ! $has_rule;
		}
		if ( $applicable && $native_possible ) {
			foreach ( $native as $value ) {
				if ( $value !== $saved ) {
					throw new DomainException( 'rate_period_settlement' );
				}
			}
		}
		if ( ! $applicable && ! empty( $purchase['scheduled'] ) ) {
			$signature = $purchase['signature'];
			// A cancellation before delivery also ends a percentage originally used at checkout.
			// An immutable delivery only uses the native rate observed for the signed Woo row on confirmation.
			$baseline = isset( $proof['purchase_native'] ) ? ( $proof['purchase_native'][ $signature ] ?? null ) : self::native( $id, $signature );
			if ( null === $baseline || $saved !== $baseline ) {
				throw new DomainException( 'rate_period_settlement' );
			}
		}
	}

	/** The staff-entered delivery day on the issue form uses the same history and region as a recorded delivery. */
	public static function checkFormDates( WC_Order $order, array $lines, array $lineRates, string $recorded, array $purchases ): void {
		if ( ! $lines || ! $lineRates ) {
			return;
		}
		$ids      = array_fill_keys( array_values( $lineRates ), true );
		$states   = array();
		$coverage = array();
		$location = $order->get_taxable_location();
		foreach ( $lines as $line ) {
			$id = $lineRates[ $line['id'] ] ?? null;
			if ( null === $id ) {
				continue;
			}
			$day = $line['date'];
			if ( ! isset( $states[ $day ] ) ) {
				$states[ $day ]   = self::timeline( $day, $recorded, $ids );
				$coverage[ $day ] = array( 'coverage' => self::coverage( $states[ $day ], $ids, $day, $location ) );
			}
			self::verify_rate( $states[ $day ], $coverage[ $day ], $id, $line['rate'], $day, $purchases[ $id ] ?? null );
		}
	}

	/** Only unconfirmed document lines use the current lookup. Each confirmed date is independently pinned. */
	public static function unrecorded( WC_Order $order, array $dated, array $lineRates, array $facts, array $purchases ): array {
		$wanted = array();
		foreach ( $dated as $line ) {
			$wanted[ $line['id'] ][ $line['date'] ] = $line['rate'];
		}
		$ancillary = array_keys( $order->get_items( array( 'shipping', 'fee' ) ) );
		$pinned    = array();
		$history   = array();
		$audits    = array( 0 => array() );
		$ids       = array_fill_keys( array_values( $lineRates ), true );
		foreach ( $facts as $fact ) {
			$product = (int) $fact['line_id'];
			$day     = $fact['occurred_date_jst'];
			if ( ! array_key_exists( $day, $wanted[ $product ] ?? array() ) ) {
				continue;
			}
			$proof = null;
			if ( null === $fact['rate_evidence'] ) {
				$key               = $day . '/' . $fact['recorded_at'];
				$history[ $key ] ??= self::timeline( $day, $fact['recorded_at'], $ids );
				$states            = $history[ $key ];
			} else {
				$data  = json_decode( $fact['rate_evidence'], true );
				$proof = $data['proof'] ?? null;
				if ( ! is_array( $proof ) || ( $proof['version'] ?? null ) !== 1 || ( $proof['order'] ?? null ) !== $order->get_id()
					|| ( $proof['product_line'] ?? null ) !== $product || ( $proof['day'] ?? null ) !== $day || ( $proof['recorded'] ?? null ) !== $fact['recorded_at']
					|| ( $data['digest'] ?? null ) !== PurchaseRateEvidence::digest( $proof ) || empty( $proof['states'] ) || ! is_array( $proof['states'] )
					|| ! is_array( $proof['coverage'] ?? null ) || ! is_array( $proof['lines'] ?? null ) || ! is_array( $proof['rates'] ?? null ) || ! is_array( $proof['purchase_native'] ?? null ) ) {
					throw new DomainException( 'classification' );
				}
				$states = array();
				foreach ( $proof['states'] as $revision => $hash ) {
					if ( ! is_int( $revision ) || $revision < 0 ) {
						throw new DomainException( 'classification' );
					}
					$audits[ $revision ] ??= RatePeriods::audit( $revision )['periods'] ?? null;
					if ( ! is_array( $audits[ $revision ] ) || PurchaseRateEvidence::digest( $audits[ $revision ] ) !== $hash ) {
						throw new DomainException( 'classification' );
					}
					$states[] = $audits[ $revision ];
				}
			}
			foreach ( array_merge( array( $product ), $ancillary ) as $item ) {
				if ( ! isset( $wanted[ $item ] ) ) {
					continue;
				}
				$rate_id = $lineRates[ $item ] ?? null;
				$rate    = $item === $product ? $wanted[ $item ][ $day ] : reset( $wanted[ $item ] );
				if ( null !== $proof && ( ( $proof['lines'][ $item ] ?? null ) !== ( null === $rate_id ? array() : array( $rate_id ) )
					|| ( null !== $rate_id && ( ! array_key_exists( $rate_id, $proof['rates'] ) || $proof['rates'][ $rate_id ] !== $rate ) ) ) ) {
					throw new DomainException( 'classification' );
				}
				if ( null !== $rate_id ) {
					self::verify_rate( $states, $proof, $rate_id, $rate, $day, $purchases[ $rate_id ] ?? null );
				}
				$pinned[ $item ][ $item === $product ? $day : '*' ] = true;
			}
		}
		return array_filter( $dated, static fn( array $line ): bool => ! isset( $pinned[ $line['id'] ][ $line['date'] ] ) && ! isset( $pinned[ $line['id'] ]['*'] ) );
	}
}
