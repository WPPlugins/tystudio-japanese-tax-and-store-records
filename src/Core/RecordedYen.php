<?php
/** Recover whole JPY amounts only when the saved decimal values determine one allocation. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Core;

use DomainException;

final class RecordedYen {
	public static function whole( mixed $value ): int {
		if ( ! is_scalar( $value ) || ! preg_match( '/\A(-?)(\d+)(?:\.0+)?\z/', (string) $value, $m ) ) {
			throw new DomainException( 'amount' ); }
		$digits = ltrim( $m[2], '0' );
		if ( strlen( $digits ) > 14 ) {
			throw new DomainException( 'amount' ); }
		return '' === $digits ? 0 : (int) ( $m[1] . $digits );
	}

	private static function parts( string $raw ): array {
		if ( ! preg_match( '/\A(-?)(\d+)(?:\.(\d+))?\z/', $raw, $m ) ) {
			throw new DomainException( 'amount' ); }
		$fraction = rtrim( $m[3] ?? '', '0' );
		if ( strlen( $fraction ) > 14 ) {
			throw new DomainException( 'amount' ); }
		return array( self::whole( $m[1] . $m[2] ), (int) str_pad( $fraction, 14, '0' ) * ( '-' === $m[1] ? -1 : 1 ) );
	}

	/** Woo stores a tax-inclusive line as unrounded net plus its unrounded tax detail, and stores the charged tax separately. */
	private static function exact_gross( string $net, string $raw_tax ): ?int {
		list( $base, $fraction )    = self::parts( $net );
		list( $tax, $tax_fraction ) = self::parts( $raw_tax );
		$sum                        = $fraction + $tax_fraction;
		if ( 0 !== $sum % 100000000000000 ) {
			return null; }
		return self::whole( $base + $tax + intdiv( $sum, 100000000000000 ) );
	}

	private static function bounds( string $value, int $sign ): array {
		list( $whole, $fraction ) = self::parts( $value );
		$base                     = $whole * $sign;
		return array( $base - ( $fraction * $sign < 0 ? 1 : 0 ), $base + ( $fraction * $sign > 0 ? 1 : 0 ) );
	}

	/** Compare the saved amount actually charged, the unrounded item tax and the invoice's per-rate recorded tax. */
	public static function taxes( array $lines, array $taxes, int $sign ): array {
		$ranges = array();
		foreach ( $lines as $i => &$line ) {
			// WooCommerce records merchandise and shipping tax separately for each local rate ID.
			$group    = $line['tax_group'] ?? $line['rate'];
			$observed = self::bounds( (string) $line['saved_tax'], $sign );
			$raw      = self::bounds( (string) ( $line['raw_tax'] ?? 0 ), $sign );
			$low      = max( $observed[0], $raw[0] );
			$high     = min( $observed[1], $raw[1] );
			if ( isset( $line['item_gross'] ) ) {
				$implied = $line['item_gross'] - $line['net'];
				$low     = max( $low, $implied );
				$high    = min( $high, $implied );
			}
			if ( $low > $high || ( null === $group && ( 0 !== $low || 0 !== $high ) ) ) {
				throw new DomainException( 'amount' ); }
			$line['tax'] = $low;
			if ( null !== $group ) {
				if ( ! array_key_exists( $group, $taxes ) ) {
					throw new DomainException( 'amount' ); }
				$taxes[ $group ] -= $low;
				if ( $low !== $high ) {
					$ranges[ $group ][] = $i; }
			}
			unset( $line['saved_tax'], $line['raw_tax'], $line['item_gross'], $line['tax_group'] );
		}
		unset( $line );
		foreach ( $taxes as $group => $remaining ) {
			if ( 0 === $remaining ) {
				continue; }
			$indices = $ranges[ $group ] ?? array();
			if ( count( $indices ) !== $remaining ) {
				throw new DomainException( 'amount' ); }
			foreach ( $indices as $i ) {
				++$lines[ $i ]['tax']; }
		}
		return $lines;
	}

	/** Retain the store's original value sign unless the caller is presenting a refund as a positive credit. */
	public static function lines( array $lines, int $gross, array $taxes, bool $inclusive, int $sign ): array {
		$remaining  = self::whole( $gross - array_sum( $taxes ) );
		$fractional = array();
		foreach ( $lines as $i => &$line ) {
			$raw                      = (string) $line['raw_net'];
			list( $whole, $fraction ) = self::parts( $raw );
			$line['net']              = $whole * $sign;
			$line['inclusive']        = $inclusive;
			if ( 0 !== $fraction ) {
				if ( ! $inclusive || null === $line['rate'] ) {
					throw new DomainException( 'amount' ); }
				$floor      = $line['net'] - ( $fraction * $sign < 0 ? 1 : 0 );
				$item_gross = isset( $line['raw_tax'] ) ? self::exact_gross( $raw, (string) $line['raw_tax'] ) : null;
				if ( null !== $item_gross ) {
					$line['item_gross'] = $sign * $item_gross; }
				if ( null !== $item_gross && isset( $line['saved_tax'] ) && preg_match( '/\A-?\d+(?:\.0+)?\z/', (string) $line['saved_tax'] ) ) {
					$line['net'] = $sign * ( $item_gross - self::whole( $line['saved_tax'] ) );
					if ( $line['net'] !== $floor && $line['net'] !== $floor + 1 ) {
						throw new DomainException( 'amount' ); }
				} else {
					$line['net']  = $floor;
					$fractional[] = $i; }
			}
			unset( $line['raw_net'] );
			$remaining = self::whole( $remaining - $line['net'] );
		}
		unset( $line );
		if ( 0 === $remaining ) {
			return $lines; }
		if ( count( $fractional ) !== $remaining ) {
			throw new DomainException( 'amount' ); }
		foreach ( $fractional as $i ) {
			++$lines[ $i ]['net']; }
		return $lines;
	}
}
