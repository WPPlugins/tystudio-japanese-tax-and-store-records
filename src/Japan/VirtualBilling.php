<?php
/** Merchant-selected Classic checkout fields for an entirely virtual shopping cart. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Japan;

final class VirtualBilling {
	public static function fields(): array {
		return array(
			'postcode'  => __( 'Postal code', 'tystudio-japanese-tax-and-store-records' ),
			'state'     => __( 'Prefecture', 'tystudio-japanese-tax-and-store-records' ),
			'city'      => __( 'Municipality', 'tystudio-japanese-tax-and-store-records' ),
			'address_1' => __( 'Street address', 'tystudio-japanese-tax-and-store-records' ),
			'address_2' => __( 'Building or apartment', 'tystudio-japanese-tax-and-store-records' ),
			'phone'     => __( 'Phone number', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	public static function filter( array $sections ): array {
		if ( ! function_exists( 'WC' ) ) {
			return $sections; }
		$configured = SetupStore::read()['virtual_fields'];
		if ( ! is_array( $configured ) || ! $configured || ! WC()->cart || WC()->cart->is_empty() ||
			'JP' !== wc_get_base_location()['country'] || Checkout::overlaps() ) {
			return $sections; }
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! ( $item['data'] ?? null ) instanceof \WC_Product || ! $item['data']->is_virtual() ) {
				return $sections; }
		}
		$location_tax = wc_tax_enabled() && 'base' !== get_option( 'woocommerce_tax_based_on', 'shipping' );
		foreach ( $configured as $key ) {
			if ( ! in_array( $key, Settings::VIRTUAL_FIELDS, true ) ) {
				continue; }
			if ( $location_tax && in_array( $key, array( 'postcode', 'state', 'city' ), true ) ) {
				continue; }
			unset( $sections['billing'][ 'billing_' . $key ] );
		}
		return $sections;
	}
}
