<?php
/** Read the historical Woo tax summaries and line amounts shared by documents and monthly reports. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DomainException;
use TYStudio\TaxJP\Core\RecordedYen;
use TYStudio\TaxJP\Core\Transaction;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Item_Tax;
use WC_Order_Refund;

final class RecordedAmounts {
	public static function feeCategory( WC_Order_Item_Fee $item ): ?string {
		$records = array_values( $item->get_meta( '_tytj_fee_category', false, 'edit' ) );
		if ( array() === $records ) {
			return 'fee';
		}
		$value = 1 === count( $records ) ? $records[0]->value : null;
		return in_array( $value, Transaction::NON_TAX_CATEGORIES, true ) ? $value : null;
	}

	/** Woo's typed getter can fall back to the current table when saved evidence is missing. */
	public static function ratePercent( WC_Order_Item_Tax $item ): ?string {
		$records = wc_get_order_item_meta( $item->get_id(), 'rate_percent', false );
		$value   = is_array( $records ) && 1 === count( $records ) ? reset( $records ) : null;
		return is_string( $value ) && preg_match( '/\A[0-9]+(?:\.[0-9]+)?\z/', $value ) ? $value : null;
	}

	public static function refundedItemId( WC_Order_Item $item ): ?int {
		$records = array_values( $item->get_meta( '_refunded_item_id', false, 'edit' ) );
		$value   = 1 === count( $records ) ? $records[0]->value : null;
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		$id = (int) $value;
		return $id > 0 && (string) $id === (string) $value ? $id : null;
	}

	private static function tax_rates( WC_Order $order ): array {
		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			if ( ! $tax instanceof WC_Order_Item_Tax ) {
				throw new DomainException( 'classification' ); }
			$id    = $tax->get_rate_id( 'edit' );
			$value = self::ratePercent( $tax );
			if ( null === $value || isset( $rates[ $id ] ) ) {
				throw new DomainException( 'classification' ); }
			$rates[ $id ] = RecordedYen::whole( $value );
		}
		return $rates;
	}

	/** Read order refunds using their reference to the original item; fees and shipping remain explicit. */
	public static function read( WC_Order $order, ?WC_Order_Refund $refund = null ): array {
		if ( 'JPY' !== $order->get_currency( 'edit' ) || ( $refund && 'JPY' !== $refund->get_currency( 'edit' ) ) ) {
			throw new DomainException( 'currency' ); }
		$source       = $refund ?? $order;
		$sign         = $refund ? -1 : 1;
		$rates        = self::tax_rates( $order );
		$taxes        = array();
		$tax_groups   = array();
		$cart_tax     = 0;
		$shipping_tax = 0;
		foreach ( $source->get_items( 'tax' ) as $tax ) {
			if ( ! $tax instanceof WC_Order_Item_Tax || ! isset( $rates[ $tax->get_rate_id( 'edit' ) ] ) ) {
				throw new DomainException( 'classification' ); }
			$rate_id = $tax->get_rate_id( 'edit' );
			if ( isset( $tax_groups[ 'cart:' . $rate_id ] ) ) {
				throw new DomainException( 'classification' );
			}
			$cart     = $sign * RecordedYen::whole( $tax->get_tax_total( 'edit' ) );
			$shipping = $sign * RecordedYen::whole( $tax->get_shipping_tax_total( 'edit' ) );

			$tax_groups[ 'cart:' . $rate_id ]     = $cart;
			$tax_groups[ 'shipping:' . $rate_id ] = $shipping;

			$cart_tax      += $cart;
			$shipping_tax  += $shipping;
			$rate           = $rates[ $rate_id ];
			$taxes[ $rate ] = ( $taxes[ $rate ] ?? 0 ) + $cart + $shipping;
		}
		if ( $cart_tax !== $sign * RecordedYen::whole( $source->get_cart_tax( 'edit' ) ) ||
			$shipping_tax !== $sign * RecordedYen::whole( $source->get_shipping_tax( 'edit' ) ) ) {
			throw new DomainException( 'amount' );
		}
		$types    = array( 'line_item', 'fee', 'shipping' );
		$original = $order->get_items( $types );
		$lines    = array();
		foreach ( $source->get_items( $types ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Shipping && ! $item instanceof WC_Order_Item_Fee ) {
				throw new DomainException( 'classification' ); }
			$id  = $refund ? self::refundedItemId( $item ) : $item->get_id();
			$ref = null === $id ? null : ( $original[ $id ] ?? null );
			if ( ! $ref || get_class( $ref ) !== get_class( $item ) ) {
				throw new DomainException( 'refund' ); }
			$category = match ( true ) {
				$ref instanceof WC_Order_Item_Product => CheckoutLineFacts::read( $ref )['category'], $ref instanceof WC_Order_Item_Fee => self::feeCategory( $ref ), default => $ref->get_type() };
			$keys        = array_keys( $ref->get_taxes( 'edit' )['total'] ?? array() );
			$actual_keys = array_keys( $item->get_taxes( 'edit' )['total'] ?? array() );
			if ( count( $keys ) > 1 || $keys !== $actual_keys || ( $keys && ! isset( $rates[ $keys[0] ] ) ) ) {
				throw new DomainException( 'classification' ); }
			$rate = $keys ? $rates[ $keys[0] ] : null;
			if ( $item instanceof WC_Order_Item_Shipping && null === $rate && 0 !== RecordedYen::whole( $item->get_total_tax( 'edit' ) ) ) {
				throw new DomainException( 'classification' ); }
			$lines[] = array(
				'id'          => $id,
				'source_item' => $item->get_id(),
				'name'        => $item->get_name( 'edit' ),
				'qty'         => $item instanceof WC_Order_Item_Product ? abs( $item->get_quantity( 'edit' ) ) : 1,
				'category'    => $category,
				'rate'        => $rate,
				'tax_group'   => $keys ? ( $item instanceof WC_Order_Item_Shipping ? 'shipping:' : 'cart:' ) . $keys[0] : null,
				'raw_net'     => (string) $item->get_total( 'edit' ),
				'saved_tax'   => (string) $item->get_total_tax( 'edit' ),
				'raw_tax'     => $actual_keys ? (string) $item->get_taxes( 'edit' )['total'][ $actual_keys[0] ] : null,
			);
		}
		$total = RecordedYen::whole( $refund ? $refund->get_amount( 'edit' ) : $order->get_total( 'edit' ) );
		return array(
			'lines' => RecordedYen::taxes( RecordedYen::lines( $lines, $total, $taxes, $order->get_prices_include_tax( 'edit' ), $sign ), $tax_groups, $sign ),
			'taxes' => $taxes,
			'total' => $total,
		);
	}
}
