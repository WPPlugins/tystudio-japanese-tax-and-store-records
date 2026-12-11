<?php
/** Stream sales and refund objects by their own creation dates using Woo CRUD. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use TYStudio\TaxJP\Reports\MonthlyReport;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Item_Tax;
use WC_Order_Refund;

final class MonthlyRecords {
	public static function month( string $month ): iterable {
		list( $from, $until ) = MonthlyReport::bounds( $month );
		$adapter              = new WooCommerceAdapter();
		foreach ( array( 'shop_order', 'shop_order_refund' ) as $type ) {
			/** @var list<int|numeric-string> $ceiling */
			$ceiling = CheckedRead::run(
				static fn() => wc_get_orders(
					array(
						'type'    => $type,
						'return'  => 'ids',
						'orderby' => 'ID',
						'order'   => 'DESC',
						'limit'   => 1,
					)
				)
			);
			$after   = 0;
			$last    = (int) ( $ceiling[0] ?? 0 );
			while ( $after < $last ) {
				$ids = CheckedRead::run( static fn() => $adapter->orderIds( 1, 50, $from, $until, $after, $last, $type ) );
				if ( ! $ids ) {
					break; }
				foreach ( $ids as $id ) {
					yield CheckedRead::run(
						static function () use ( $id, $from, $until, $type ): ?array {
							$order = wc_get_order( $id );
							$date  = $order instanceof WC_Abstract_Order ? $order->get_date_created( 'edit' ) : null;
							if ( ! $date || $date->getTimestamp() < $from->getTimestamp() || $date->getTimestamp() >= $until->getTimestamp() || $order->get_type() !== $type ) {
								return null;
							}
							return self::record( $order );
						}
					);
				}
				$next = max( $ids );
				if ( $next <= $after ) {
					throw new \RuntimeException( 'The report cursor did not advance.' ); }
				$after = $next;
				if ( ! wp_using_ext_object_cache() && wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime(); }
			}
		}
	}

	/** Preserve an explicit zero rate and distinguish missing or conflicting tax snapshots. */
	private static function rates( WC_Abstract_Order $order ): array {
		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Tax ) {
				continue; }
			$id           = $item->get_rate_id( 'edit' );
			$rates[ $id ] = array_key_exists( $id, $rates ) ? null : RecordedAmounts::ratePercent( $item );
		}
		return $rates;
	}

	private static function record( WC_Abstract_Order $order ): array {
		$refund = $order instanceof WC_Order_Refund;
		$record = array(
			'kind'         => $refund ? 'refund' : 'sale',
			'currency'     => $order->get_currency( 'edit' ),
			'eligible'     => $refund || ( $order instanceof WC_Order && $order->get_date_paid( 'edit' ) &&
				in_array( $order->get_status( 'edit' ), array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) ), true ) ),
			'gross'        => $refund ? '-' . (string) $order->get_amount( 'edit' ) : (string) $order->get_total( 'edit' ),
			'lines'        => array(),
			'cart_tax'     => (string) $order->get_cart_tax( 'edit' ),
			'shipping_tax' => (string) $order->get_shipping_tax( 'edit' ),
		);
		if ( ! $record['eligible'] || 'JPY' !== $record['currency'] ) {
			return $record; }
		// Refunds use the original order's rate labels, but only the refund's own recorded amounts.
		$record['tax_rows'] = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			if ( ! $tax instanceof WC_Order_Item_Tax ) {
				$record['gross'] = '';
				return $record; }
			$record['tax_rows'][] = array(
				'id'           => $tax->get_rate_id( 'edit' ),
				'cart_tax'     => (string) $tax->get_tax_total( 'edit' ),
				'shipping_tax' => (string) $tax->get_shipping_tax_total( 'edit' ),
			);
		}
		$parent = $refund ? wc_get_order( $order->get_parent_id( 'edit' ) ) : $order;
		if ( $refund && $parent instanceof WC_Order && $parent->get_currency( 'edit' ) !== $record['currency'] ) {
			$parent = null;
		}
		$types      = array( 'line_item', 'shipping', 'fee' );
		$items      = $order->get_items( $types );
		$original   = $refund && $parent instanceof WC_Order ? $parent->get_items( $types ) : array();
		$rates      = $parent instanceof WC_Order ? self::rates( $parent ) : array();
		$fractional = false;
		foreach ( $items as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Shipping && ! $item instanceof WC_Order_Item_Fee ) {
				$record['gross'] = '';
				break;
			}
			$original_id = $refund ? RecordedAmounts::refundedItemId( $item ) : null;
			$reference   = $refund ? ( null !== $original_id ? ( $original[ $original_id ] ?? null ) : null ) : $item;
			if ( ( ! $reference instanceof WC_Order_Item_Product && ! $reference instanceof WC_Order_Item_Shipping && ! $reference instanceof WC_Order_Item_Fee )
				|| $reference->get_type() !== $item->get_type() ) {
				$record['gross'] = '';
				return $record;
			}
			$category       = $item instanceof WC_Order_Item_Product
				? ( $reference instanceof WC_Order_Item_Product ? CheckoutLineFacts::read( $reference )['category'] : null )
				: ( $reference instanceof WC_Order_Item_Fee ? RecordedAmounts::feeCategory( $reference ) : $item->get_type() );
			$taxes          = $item->get_taxes( 'edit' )['total'] ?? array();
			$original_taxes = $reference->get_taxes( 'edit' )['total'] ?? array();
			$observed       = array();
			foreach ( array_keys( $taxes ) as $rate_id ) {
				$observed[] = array_key_exists( $rate_id, $original_taxes ) ? ( $rates[ $rate_id ] ?? null ) : null;
			}
			$record['lines'][] = array(
				'source_item' => $item->get_id(),
				'category'    => $category,
				'net'         => (string) $item->get_total( 'edit' ),
				'tax'         => (string) $item->get_total_tax( 'edit' ),
				'rates'       => $observed,
				'tax_detail'  => $taxes,
			);
			if ( ! $fractional ) {
				foreach ( array_merge( array( $item->get_total( 'edit' ), $item->get_total_tax( 'edit' ) ), array_values( $taxes ) ) as $raw ) {
					if ( preg_match( '/\.\d*[1-9]/', (string) $raw ) ) {
						$fractional = true;
						break; }
				}
			}
		}
		if ( $fractional && $parent instanceof WC_Order && $parent->get_prices_include_tax( 'edit' ) && '' !== $record['gross'] ) {
			try {
				// Read from the same historical data as the issued document. Refund reports retain their negative direction.
				$observed = RecordedAmounts::read( $parent, $order instanceof WC_Order_Refund ? $order : null );
				$by_item  = array_column( $observed['lines'], null, 'source_item' );
				if ( count( $record['lines'] ) !== count( $by_item ) || count( $by_item ) !== count( $observed['lines'] ) ) {
					throw new \DomainException( 'changed' ); }
				$sign = $refund ? -1 : 1;
				foreach ( $record['lines'] as $i => $original_line ) {
					$line = $by_item[ $original_line['source_item'] ] ?? null;
					if ( ! $line || $line['category'] !== $original_line['category'] ) {
						throw new \DomainException( 'changed' ); }
					$record['lines'][ $i ]['net'] = (string) ( $line['net'] * $sign );
					$record['lines'][ $i ]['tax'] = (string) ( $line['tax'] * $sign );
					// RecordedAmounts accepts at most one original rate per fractional line.
					$original_rate_id                    = array_key_first( $original_line['tax_detail'] );
					$record['lines'][ $i ]['tax_detail'] = null === $original_rate_id ? array() : array( $original_rate_id => $record['lines'][ $i ]['tax'] );
				}
			} catch ( \DomainException $error ) {
				$record['gross'] = ''; }
		}
		return $record;
	}
}
