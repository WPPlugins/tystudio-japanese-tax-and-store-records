<?php
/** Compare the values of the ten-column WooCommerce tax settings CSV. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Audit;

use DomainException;

final class TaxRateCsv {
	public const HEADERS   = array( 'Country code', 'State code', 'Postcode / ZIP', 'City', 'Rate %', 'Tax name', 'Priority', 'Compound', 'Shipping', 'Tax class' );
	public const MAX_BYTES = 1048576;
	public const MAX_ROWS  = 1000;

	/** The exception carries a machine-readable reason and row number. The admin screen localizes them. */
	private static function invalid_row( string $reason, int $row ): never {
		$problem = new DomainException( $reason, $row );
		throw $problem;
	}

	private static function cells( array $row, int $number ): void {
		if ( 10 !== count( $row ) ) {
			self::invalid_row( 'columns', $number ); }
		foreach ( $row as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 16384 || ! preg_match( '//u', $value )
				|| preg_match( '/[\x00-\x1F\x7F]|\A[\s\p{Z}\p{Cf}]*[=+@\x2D＝＋＠－]/u', $value ) ) {
				self::invalid_row( 'cell', $number );
			}
		}
	}

	/**
	 * A row of an uploaded file. Rate names, cities and postcodes become WooCommerce data shown in the admin
	 * and at checkout, so a cell that sanitize_text_field() would change, for example by removing a tag, is
	 * refused. The tax class column is matched exactly against the selected class instead: an export from this plugin writes
	 * its slug, which is percent-encoded for a Japanese name. Rows already stored by WooCommerce are read with
	 * normalize() alone, so an existing rate is still shown and compared as WooCommerce keeps it.
	 */
	public static function incoming( array $row, string $slug, string $label, int $number ): array {
		self::cells( $row, $number );
		for ( $column = 0; $column < 9; ++$column ) {
			if ( sanitize_text_field( $row[ $column ] ) !== $row[ $column ] ) {
				self::invalid_row( 'cell', $number ); }
		}
		return self::normalize( $row, $slug, $label, $number );
	}

	/** The selected class may be exported as its label by WooCommerce and as its slug by this plugin. */
	public static function normalize( array $row, string $slug, string $label, int $number ): array {
		self::cells( $row, $number );
		$row[0] = strtoupper( $row[0] );
		foreach ( array( 0, 1 ) as $key ) {
			if ( '*' === $row[ $key ] ) {
				$row[ $key ] = ''; }
		}
		if ( '' !== $row[0] && ! preg_match( '/\A[A-Z]{2}\z/', $row[0] ) ) {
			self::invalid_row( 'country', $number ); }
		if ( ! preg_match( '/\A[A-Za-z0-9_-]*\z/', $row[1] ) ) {
			self::invalid_row( 'location', $number ); }
		$row[1] = strtoupper( $row[1] );
		if ( ! in_array( $row[9], '' === $slug ? array( '' ) : array( $slug, $label ), true ) ) {
			self::invalid_row( 'class', $number ); }
		$row[9] = $slug;
		if ( ! preg_match( '/\A([0-9]{1,3})(?:\.([0-9]{1,4}))?\z/', $row[4], $rate ) ) {
			self::invalid_row( 'rate', $number ); }
		$row[4] = (string) (int) $rate[1] . '.' . str_pad( $rate[2] ?? '', 4, '0' );
		if ( ! preg_match( '/\A[0-9]{1,20}\z/', $row[6] ) ) {
			self::invalid_row( 'priority', $number ); }
		$priority = ltrim( $row[6], '0' );
		$row[6]   = '' === $priority ? '0' : $priority;
		if ( (string) (int) $row[6] !== $row[6] ) {
			self::invalid_row( 'priority', $number ); }
		foreach ( array( 7, 8 ) as $key ) {
			if ( ! in_array( $row[ $key ], array( '0', '1' ), true ) ) {
				self::invalid_row( 'flag', $number ); }
		}
		foreach ( array( 2, 3 ) as $key ) {
			if ( '' === $row[ $key ] ) {
				continue; }
			$parts = array();
			foreach ( explode( ';', $row[ $key ] ) as $part ) {
				$part = strtoupper( trim( $part ) );
				if ( 2 === $key ) {
					$part = str_replace( '…', '...', $part ); }
				if ( '' === $part || '*' === $part ) {
					continue; }
				// Woo's native importer drops a literal "0". Avoid comparing it as a real location.
				if ( '0' === $part || mb_strlen( $part, 'UTF-8' ) > 200 ) {
					self::invalid_row( 'location', $number ); }
				$parts[] = $part;
			}
			sort( $parts, SORT_STRING );
			$row[ $key ] = implode( '; ', $parts );
		}
		if ( mb_strlen( $row[1], 'UTF-8' ) > 200 || mb_strlen( $row[5], 'UTF-8' ) > 200 ) {
			self::invalid_row( 'cell', $number ); }
		return $row;
	}

	/**
	 * @param list<string>       $localized Header row in the current user's language.
	 * @param list<list<string>> $accepted  Further header rows written by the store's own exporters.
	 */
	public static function parse( string $csv, string $slug, string $label, array $localized, array $accepted = array() ): array {
		if ( strlen( $csv ) > self::MAX_BYTES ) {
			throw new DomainException( 'limit' ); }
		$csv   = str_starts_with( $csv, "\xEF\xBB\xBF" ) ? substr( $csv, 3 ) : $csv;
		$lines = preg_split( '/\r\n|\n|\r/', $csv, self::MAX_ROWS + 3 );
		if ( ! is_array( $lines ) ) {
			throw new DomainException( 'format' ); }
		if ( '' === end( $lines ) ) {
			array_pop( $lines ); }
		if ( count( $lines ) > self::MAX_ROWS + 1 ) {
			throw new DomainException( 'limit' ); }
		if ( ! $lines ) {
			self::invalid_row( 'header', 1 ); }
		$rows = array();
		foreach ( $lines as $index => $line ) {
			// Disallow partial quotes and multiline cells. Native Woo tax cells are single-line.
			if ( ! preg_match( '/\A(?:"(?:[^"]++|"")*+"|[^",]*+)(?:,(?:"(?:[^"]++|"")*+"|[^",]*+)){9}\z/D', $line ) ) {
				self::invalid_row( 'format', $index + 1 ); }
			$row = str_getcsv( $line, ',', '"', '' );
			if ( 0 === $index ) {
				$alias    = self::HEADERS;
				$alias[2] = 'ZIP/Postcode';
				if ( ! in_array( $row, array_merge( array( self::HEADERS, $localized, $alias ), $accepted ), true ) ) {
					self::invalid_row( 'header', 1 ); }
			} else {
				$rows[] = self::incoming( $row, $slug, $label, $index + 1 );
				if ( str_contains( $line, '\\' ) && str_getcsv( $line, ',', '"', '\\' ) !== $row ) {
					self::invalid_row( 'format', $index + 1 ); }
			}
		}
		return $rows;
	}

	public static function encode( array $rows ): string {
		if ( count( $rows ) > self::MAX_ROWS ) {
			throw new DomainException( 'limit' ); }
		$result = "\xEF\xBB\xBF" . implode( ',', self::HEADERS ) . "\r\n";
		foreach ( $rows as $index => $row ) {
			self::cells( $row, $index + 2 );
			$quoted = array_map( static fn( string $v ): string => strpbrk( $v, ',"' ) !== false ? '"' . str_replace( '"', '""', $v ) . '"' : $v, $row );
			$line   = implode( ',', $quoted );
			// Native Woo imports with the legacy PHP backslash escape. Do not export cells it would silently corrupt.
			if ( str_getcsv( $line, ',', '"', '\\' ) !== $row ) {
				self::invalid_row( 'format', $index + 2 ); }
			$result .= $line . "\r\n";
			if ( strlen( $result ) > self::MAX_BYTES ) {
				throw new DomainException( 'limit' ); }
		}
		return $result;
	}

	/** Same-area and priority repeats require review. Values are compared as a multiset. */
	public static function compare( array $store, array $file ): array {
		$counts  = array(
			'store'          => count( $store ),
			'file'           => count( $file ),
			'unchanged'      => 0,
			'store_only'     => 0,
			'file_only'      => 0,
			'repeated_store' => 0,
			'repeated_file'  => 0,
		);
		$values  = array();
		$repeats = array();
		foreach ( array(
			'store' => $store,
			'file'  => $file,
		) as $side => $rows ) {
			$scopes = array();
			foreach ( $rows as $index => $row ) {
				$key                       = json_encode( $row, JSON_THROW_ON_ERROR );
				$values[ $key ][ $side ][] = $index;
				$scope                     = json_encode( array( $row[0], $row[1], $row[2], $row[3], $row[6] ), JSON_THROW_ON_ERROR );
				if ( isset( $scopes[ $scope ] ) ) {
					++$counts[ 'repeated_' . $side ];
					$repeats[] = array( $side, $index + 2, $scopes[ $scope ] );
				} else {
					$scopes[ $scope ] = $index + 2; }
			}
		}
		$differences = array();
		foreach ( $values as $sides ) {
			$common               = min( count( $sides['store'] ?? array() ), count( $sides['file'] ?? array() ) );
			$counts['unchanged'] += $common;
			foreach ( $sides as $side => $indexes ) {
				foreach ( array_slice( $indexes, $common ) as $index ) {
					++$counts[ $side . '_only' ];
					$differences[] = array( $side, 'store' === $side ? $store[ $index ] : $file[ $index ] );
				}
			}
		}
		return array(
			'counts'      => $counts,
			'differences' => $differences,
			'repeats'     => $repeats,
		);
	}
}
