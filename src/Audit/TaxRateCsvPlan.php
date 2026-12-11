<?php
/** Determine which normalized Woo CSV rows can be added without competing for a priority. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Audit;

final class TaxRateCsvPlan {
	public static function statuses( array $store, array $file ): array {
		$existing = array();
		$scopes   = array();
		foreach ( $store as $row ) {
			$existing[ json_encode( $row, JSON_THROW_ON_ERROR ) ] = true;
			$scopes[ $row[6] ][]                                  = self::scope( $row );
		}
		$incoming = array();
		foreach ( $file as $index => $row ) {
			$incoming[ $row[6] ][ $index ] = self::scope( $row ); }
		$result = array();
		foreach ( $file as $index => $row ) {
			if ( isset( $existing[ json_encode( $row, JSON_THROW_ON_ERROR ) ] ) ) {
				$result[] = 'saved';
				continue; }
			// Store labels/locations as plain text. Woo assigns a translated fallback to an empty name.
			if ( ! $row[5] || strpbrk( $row[2] . $row[3] . $row[5], '<>' ) !== false ) {
				$result[] = 'review';
				continue; }
			$scope  = $incoming[ $row[6] ][ $index ];
			$status = 'add';
			foreach ( $scopes[ $row[6] ] ?? array() as $other ) {
				if ( self::overlaps( $scope, $other ) ) {
					$status = 'review';
					break; }
			}
			if ( 'add' === $status ) {
				foreach ( $incoming[ $row[6] ] as $key => $other ) {
					if ( $key !== $index && self::overlaps( $scope, $other ) ) {
						$status = 'review';
						break; }
				}
			}
			$result[] = $status;
		}
		return $result;
	}

	private static function scope( array $row ): array {
		// For country-specific formatting, wildcard/range syntax, and DB city collations,
		// only prove disjoint postcodes for literal seven-digit Japanese addresses.
		$exact = 'JP' === $row[0] && preg_match( '/\A[0-9]{7}\z/', $row[2] ) ? $row[2] : '';
		$state = preg_match( '/\A[A-Z0-9]+\z/', $row[1] ) ? $row[1] : '';
		return array( $row[0], $state, $exact );
	}

	private static function overlaps( array $a, array $b ): bool {
		foreach ( array( 0, 1, 2 ) as $field ) {
			if ( '' !== $a[ $field ] && '' !== $b[ $field ] && $a[ $field ] !== $b[ $field ] ) {
				return false; }
		}
		return true;
	}

	public static function digest( string $slug, array $file, array $statuses ): string {
		return hash( 'sha256', json_encode( array( $slug, $file, $statuses ), JSON_THROW_ON_ERROR ) );
	}
}
