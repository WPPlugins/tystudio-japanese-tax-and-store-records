<?php
/** Show the buyer's recorded delivery preferences in the WooCommerce orders list. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan;

use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use WC_Order;

final class DeliveryColumn {
	private const COLUMN = 'tytj_delivery';

	public static function register(): void {
		add_filter( 'manage_shop_order_posts_columns', array( self::class, 'columns' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'display' ), 20, 2 );
		// WooCommerce also supplies the alternate screen ID for staff without a WooCommerce menu.
		foreach ( array( 'woocommerce_page_wc-orders', 'admin_page_wc-orders' ) as $screen ) {
			add_filter( "manage_{$screen}_columns", array( self::class, 'columns' ), 20 );
			add_action( "manage_{$screen}_custom_column", array( self::class, 'display' ), 20, 2 );
		}
	}

	public static function columns( array $columns ): array {
		$label  = __( 'Delivery preferences', 'tystudio-japanese-tax-and-store-records' );
		$result = array();
		foreach ( $columns as $key => $value ) {
			$result[ $key ] = $value;
			if ( 'order_status' === $key ) {
				$result[ self::COLUMN ] = $label; }
		}
		$result[ self::COLUMN ] = $label;
		return $result;
	}

	public static function display( string $column, mixed $row ): void {
		if ( self::COLUMN !== $column ) {
			return; }
		$id = $row instanceof WC_Order ? $row->get_id() : $row;
		if ( ! is_int( $id ) || $id < 1 || ! current_user_can( 'edit_shop_order', $id ) ) {
			return; }
		try {
			$text = CheckedRead::run(
				static function () use ( $row, $id ): string {
					$order = $row instanceof WC_Order ? $row : wc_get_order( $id );
					if ( ! $order instanceof WC_Order ) {
						return __( 'Review required', 'tystudio-japanese-tax-and-store-records' ); }
					$values = array();
					foreach ( array( 'delivery-date', 'delivery-time' ) as $field ) {
						$value = $order->get_meta( '_wc_other/tytj/' . $field, true, 'edit' );
						if ( ! is_string( $value ) ) {
							return __( 'Review required', 'tystudio-japanese-tax-and-store-records' ); }
						if ( '' !== $value ) {
							$values[] = $value; }
					}
					return $values ? implode( ' ', $values ) : __( 'No preference', 'tystudio-japanese-tax-and-store-records' );
				}
			);
		} catch ( RuntimeException $error ) {
			$text = __( 'Review required', 'tystudio-japanese-tax-and-store-records' );
		}
		echo esc_html( $text );
	}
}
