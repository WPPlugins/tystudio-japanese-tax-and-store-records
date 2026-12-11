<?php
/**
 * Amounts as people read them on the administration screens: "2,160円" in Japanese.
 *
 * Exports keep the raw numbers; this is for display only.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

final class Yen {
	/**
	 * A decimal number written with thousands separators, without converting it to a float, so a large
	 * amount keeps every digit: "-3000" becomes "-3,000" and "1234.50" becomes "1,234.50". A value in
	 * another form is returned unchanged.
	 */
	public static function digits( int|string $amount ): string {
		$text = (string) $amount;
		if ( ! preg_match( '/\A(-?)([0-9]+)((?:\.[0-9]+)?)\z/', $text, $parts ) ) {
			return $text;
		}
		$whole = ltrim( $parts[2], '0' );
		$whole = '' === $whole ? '0' : $whole;
		return $parts[1] . strrev( implode( ',', str_split( strrev( $whole ), 3 ) ) ) . $parts[3];
	}

	/**
	 * An amount for a screen. In yen it reads "1,234円"; a whole-yen amount stored with zero decimals
	 * such as "1234.00" is shown without them. Another currency keeps its code after the number.
	 */
	public static function format( int|string|null $amount, string $currency = 'JPY' ): string {
		if ( null === $amount || '' === $amount ) {
			return '';
		}
		$text = (string) $amount;
		if ( 'JPY' !== $currency ) {
			return trim( self::digits( $text ) . ' ' . $currency );
		}
		if ( preg_match( '/\A(-?[0-9]+)\.0+\z/', $text, $whole ) ) {
			$text = $whole[1];
		}
		/* translators: %s: whole-yen amount. */
		return sprintf( __( '%s yen', 'tystudio-japanese-tax-and-store-records' ), self::digits( $text ) );
	}
}
