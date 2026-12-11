<?php
/** Aggregate only observations saved in the store's order and refund records. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Reports;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OverflowException;

final class MonthlyReport {
	public static function bounds( string $month ): array {
		if ( ! preg_match( '/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/', $month ) ) {
			throw new DomainException( 'month' );
		}
		$start = new DateTimeImmutable( $month . '-01 00:00:00', new DateTimeZone( 'Asia/Tokyo' ) );
		return array( $start, $start->modify( '+1 month' ) );
	}

	private static function yen( string $raw ): ?int {
		if ( ! preg_match( '/\A(-?)([0-9]+)(?:\.0+)?\z/', $raw, $parts ) ) {
			return null; }
		$digits = str_pad( ltrim( $parts[2], '0' ), 1, '0' );
		if ( (string) (int) $digits !== $digits ) {
			return null; }
		return '-' === $parts[1] ? - (int) $digits : (int) $digits;
	}

	private static function add( int $x, int $y ): int {
		if ( ( $y > 0 && $x > PHP_INT_MAX - $y ) || ( $y < 0 && $x < PHP_INT_MIN - $y ) ) {
			throw new OverflowException( 'The report exceeds the whole-yen range.' );
		}
		return $x + $y;
	}

	private static function rate( array $rates ): string {
		if ( count( $rates ) > 1 ) {
			return 'multiple'; }
		$rate = $rates[0] ?? null;
		if ( ! is_string( $rate ) || ! preg_match( '/\A[0-9]+(?:\.[0-9]+)?\z/', $rate ) ) {
			return 'unknown'; }
		$parts    = explode( '.', $rate, 2 );
		$fraction = rtrim( $parts[1] ?? '', '0' );
		return str_pad( ltrim( $parts[0], '0' ), 1, '0' ) . ( '' === $fraction ? '' : '.' . $fraction );
	}

	/** Compare by historical rate ID: two tax rules may share a percentage. */
	private static function tax_rows_match( array $rows, array $line_totals ): bool {
		$seen = array();
		foreach ( $rows as $row ) {
			$id = $row['id'];
			if ( isset( $seen[ $id ] ) ) {
				return false; }
			$seen[ $id ] = true;
			foreach ( array( 'cart_tax', 'shipping_tax' ) as $bucket ) {
				if ( self::yen( $row[ $bucket ] ) !== ( $line_totals[ $id ][ $bucket ] ?? 0 ) ) {
					return false; }
			}
			unset( $line_totals[ $id ] );
		}
		return ! $line_totals;
	}

	public static function summarize( iterable $records ): array {
		$rows        = array();
		$counts      = array_fill_keys( array( 'sale', 'refund', 'unpaid', 'foreign', 'amount_review', 'missing', 'unallocated_sale', 'unallocated_refund' ), 0 );
		$unallocated = array(
			'sale'   => 0,
			'refund' => 0,
		);
		foreach ( $records as $record ) {
			if ( empty( $record ) ) {
				++$counts['missing'];
				continue; }
			if ( ! $record['eligible'] ) {
				++$counts['unpaid'];
				continue; }
			if ( 'JPY' !== $record['currency'] ) {
				++$counts['foreign'];
				continue; }
			$kind         = $record['kind'];
			$gross        = self::yen( $record['gross'] );
			$detail       = array();
			$balance      = $gross;
			$observed_tax = array(
				'cart_tax'     => 0,
				'shipping_tax' => 0,
			);
			$tax_rows     = $record['tax_rows'] ?? array();
			$line_totals  = array();
			foreach ( $record['lines'] as $line ) {
				// A zero amount can still point to a historical tax rate that must be identifiable.
				if ( ! empty( $line['tax_detail'] ) && in_array( null, $line['rates'], true ) ) {
					$balance = null;
					break;
				}
				$net    = self::yen( $line['net'] );
				$tax    = self::yen( $line['tax'] );
				$bucket = 'shipping' === ( $line['category'] ?? null ) ? 'shipping_tax' : 'cart_tax';
				if ( $tax_rows || ! empty( $line['tax_detail'] ) ) {
					$sum = 0;
					foreach ( $line['tax_detail'] ?? array() as $id => $raw ) {
						$part = self::yen( (string) $raw );
						if ( null === $part ) {
							$sum = null;
							break; }
						$sum = self::add( $sum, $part );
						if ( $tax_rows && 0 !== $part ) {
							$line_totals[ $id ][ $bucket ] = self::add( $line_totals[ $id ][ $bucket ] ?? 0, $part );
						}
					}
					if ( $sum !== $tax ) {
						$tax = null; }
				}
				if ( null === $balance || null === $net || null === $tax ) {
					$balance = null;
					break; }
				$balance                 = self::add( self::add( $balance, -$net ), -$tax );
				$observed_tax[ $bucket ] = self::add( $observed_tax[ $bucket ], $tax );
				$detail[]                = array( self::rate( $line['rates'] ), $line['category'] ?? 'unknown', $net, $tax );
			}
			foreach ( $observed_tax as $bucket => $amount ) {
				if ( array_key_exists( $bucket, $record ) && self::yen( $record[ $bucket ] ) !== $amount ) {
					$balance = null; }
			}
			if ( null === $balance || ! self::tax_rows_match( $tax_rows, $line_totals ) || ( 'refund' === $kind && ( $gross > 0 || $balance > 0 ) ) ) {
				++$counts['amount_review'];
				continue;
			}
			++$counts[ $kind ];
			if ( 0 !== $balance ) {
				++$counts[ 'unallocated_' . $kind ]; }
			$unallocated[ $kind ] = self::add( $unallocated[ $kind ], $balance );
			foreach ( $detail as list( $rate, $category, $net, $tax ) ) {
				$key                            = $rate . '|' . $category;
				$rows[ $key ]                 ??= array(
					'rate'       => $rate,
					'category'   => $category,
					'sale_net'   => 0,
					'sale_tax'   => 0,
					'refund_net' => 0,
					'refund_tax' => 0,
				);
				$rows[ $key ][ $kind . '_net' ] = self::add( $rows[ $key ][ $kind . '_net' ], $net );
				$rows[ $key ][ $kind . '_tax' ] = self::add( $rows[ $key ][ $kind . '_tax' ], $tax );
			}
		}
		ksort( $rows, SORT_NATURAL );
		return array(
			'rows'               => array_values( $rows ),
			'counts'             => $counts,
			'unallocated_sale'   => $unallocated['sale'],
			'unallocated_refund' => $unallocated['refund'],
		);
	}
}
