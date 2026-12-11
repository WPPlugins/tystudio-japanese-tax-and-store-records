<?php
/** Read native Woo tax settings without loading customer or order records. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Audit\TaxRateCsv;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class TaxRateTable {
	public static function classes(): array {
		$classes = array( '' => __( 'Standard rates', 'tystudio-japanese-tax-and-store-records' ) );
		foreach ( CheckedRead::run( static fn() => \WC_Tax::get_tax_rate_classes() ) as $row ) {
			$classes[ $row->slug ] = $row->name;
		}
		return $classes;
	}

	public static function rows( string $slug, string $label ): array {
		global $wpdb;
		return array_column( CheckedRead::run( static fn() => self::records( $wpdb, $slug, $label ) ), 'row' );
	}

	/**
	 * Read a class through the caller's transaction, or just raw signatures for specific IDs.
	 *
	 * @param int|list<int> $singleId Keep the original integer argument compatible with older callers.
	 */
	public static function records( \wpdb $db, string $slug, string $label, int|array $singleId = 0 ): array {
		if ( array() === $singleId ) {
			return array();
		}
		// Woo's settings accessor fetches every location across all classes. Use one bounded,
		// consistent read of this class, including rates with no specific cities/postcodes.
		$args  = array( $db->prefix . 'woocommerce_tax_rates', $db->prefix . 'woocommerce_tax_rate_locations' );
		$where = 'r.tax_rate_class=%s';
		if ( $singleId ) {
			$ids   = (array) $singleId;
			$where = 'r.tax_rate_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args  = array_merge( $args, $ids );
		} else {
			$args[] = $slug;
		}
		$raw = $db->get_results(
			$db->prepare(
				'SELECT r.tax_rate_id,r.tax_rate_country,r.tax_rate_state,r.tax_rate,r.tax_rate_name,r.tax_rate_priority,r.tax_rate_compound,r.tax_rate_shipping,r.tax_rate_class,r.tax_rate_order,l.location_id,l.location_type,l.location_code FROM %i r LEFT JOIN %i l ON r.tax_rate_id=l.tax_rate_id WHERE ' . $where . ' ORDER BY r.tax_rate_order,r.tax_rate_id,l.location_id LIMIT 5001',
				...$args
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $db );
		if ( ! is_array( $raw ) ) {
			throw new RuntimeException( 'rate_read' ); }
		if ( count( $raw ) > 5000 ) {
			if ( $singleId ) {
				$ids = (array) $singleId;
				if ( count( $ids ) === 1 ) {
					// The row exists but exceeds the original import limit, so cannot match its snapshot.
					return array( reset( $ids ) => array( 'signature' => null ) );
				}
				$parts = array_chunk( $ids, (int) ceil( count( $ids ) / 2 ) );
				return self::records( $db, '', '', $parts[0] ) + self::records( $db, '', '', $parts[1] );
			}
			throw new DomainException( 'limit' );
		}
		$rows    = array();
		$records = array();
		foreach ( $raw as $record ) {
			$id = $record['tax_rate_id'];
			if ( ! isset( $rows[ $id ] ) ) {
				if ( count( $rows ) >= TaxRateCsv::MAX_ROWS ) {
					throw new DomainException( 'limit' ); }
				$rows[ $id ]    = array( $record['tax_rate_country'], $record['tax_rate_state'], '', '', $record['tax_rate'], $record['tax_rate_name'], $record['tax_rate_priority'], $record['tax_rate_compound'], $record['tax_rate_shipping'], $record['tax_rate_class'] );
				$rows[ $id ]    = array_map( 'strval', $rows[ $id ] );
				$records[ $id ] = array(
					'order'     => (string) $record['tax_rate_order'],
					'signature' => '',
					'count'     => 0,
				);
			}
			// Include original spelling, location IDs and order. A manual edit must survive undo.
			$records[ $id ]['signature'] = hash( 'sha256', $records[ $id ]['signature'] . json_encode( $record, JSON_THROW_ON_ERROR ) );
			++$records[ $id ]['count'];
			if ( $singleId ) {
				continue; } // Undo only needs the unmodified raw record signature.
			if ( null === $record['location_type'] ) {
				continue; }
			$position = match ( $record['location_type'] ) {
				'postcode' => 2, 'city' => 3, default => throw new DomainException( 'location' ) };
			$code = (string) $record['location_code'];
			if ( '' === $code || str_contains( $code, ';' ) ) {
				throw new DomainException( 'location' ); }
			$rows[ $id ][ $position ] .= ( '' === $rows[ $id ][ $position ] ? '' : '; ' ) . $code;
			if ( strlen( $rows[ $id ][ $position ] ) > 16384 ) {
				throw new DomainException( 'limit' ); }
		}
		$line = 2;
		if ( $singleId ) {
			return $records; }
		foreach ( $rows as $id => $row ) {
			$records[ $id ]['row'] = TaxRateCsv::normalize( $row, $slug, $label, $line++ );
		}
		return $records;
	}
}
