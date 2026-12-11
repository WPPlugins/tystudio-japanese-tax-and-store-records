<?php
/**
 * Evaluate a proposed regular price against a stored WooCommerce catalog record.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

final class RegularPricePreview {
	public const ELIGIBLE       = 'eligible';
	public const UNCHANGED      = 'unchanged';
	public const SALE_WOULD_END = 'sale_would_end';
	public const INVALID        = 'invalid';
	public const CURRENCY       = 'currency';
	public const PRODUCT_TYPE   = 'type';
	public const STORED_PRICE   = 'stored_price';
	public const ACTIVE_PRICE   = 'active_price';

	private function __construct( public readonly string $decision, public readonly ?int $proposed, public readonly ?int $sellingPrice = null ) {}

	public static function forProduct( array $product, mixed $input ): self {
		$proposed = self::yen( $input, false );
		if ( null === $proposed ) {
			return new self( self::INVALID, null );
		}
		if ( 'JPY' !== ( $product['currency'] ?? null ) ) {
			return new self( self::CURRENCY, $proposed );
		}
		if ( ! in_array( $product['type'] ?? null, array( 'simple', 'external', 'variation' ), true ) ) {
			return new self( self::PRODUCT_TYPE, $proposed );
		}
		$regular  = self::storedYen( $product['regular_price'] ?? null );
		$current  = self::storedYen( $product['price'] ?? null );
		$sale_raw = $product['sale_price'] ?? null;
		$sale     = self::storedYen( $sale_raw );
		if ( null === $regular || null === $current ||
			! array_key_exists( 'sale_price', $product ) || ( null !== $sale_raw && null === $sale ) ) {
			return new self( self::STORED_PRICE, $proposed );
		}
		if ( $proposed === $regular ) {
			return new self( self::UNCHANGED, $proposed );
		}
		// Woo removes a stored sale at or above a changed regular price, even for future sales.
		if ( null !== $sale && $sale >= $proposed ) {
			return new self( self::SALE_WOULD_END, $proposed );
		}
		// Woo recalculates the active price on a regular-price save. Protect custom
		// selling prices, missed sale transitions and invalid sales a price rise would revive.
		$on_sale = $product['on_sale'] ?? ( $sale === $current );
		if ( ! is_bool( $on_sale ) || ( null !== $sale && $sale >= $regular ) || ( $on_sale ? $sale : $regular ) !== $current ) {
			return new self( self::ACTIVE_PRICE, $proposed );
		}
		return new self( self::ELIGIBLE, $proposed, $on_sale ? $sale : $proposed );
	}

	public static function storedYen( mixed $value ): ?int {
		return self::yen( $value, true );
	}

	private static function yen( mixed $value, bool $stored ): ?int {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		// WordPress/Woo can retain decimal text such as "900.00" for a whole-yen price.
		$pattern = $stored ? '/\A([0-9]+)(?:\.0+)?\z/' : '/\A([0-9]+)\z/';
		if ( ! preg_match( $pattern, (string) $value, $parts ) ) {
			return null;
		}
		$digits = ltrim( $parts[1], '0' );
		if ( '' === $digits ) {
			return 0;
		}
		// wc_product_meta_lookup uses DECIMAL(19,4); native integers can be narrower.
		if ( strlen( $digits ) > 15 ) {
			return null;
		}
		$amount = (int) $digits;
		return (string) $amount === $digits ? $amount : null;
	}
}
