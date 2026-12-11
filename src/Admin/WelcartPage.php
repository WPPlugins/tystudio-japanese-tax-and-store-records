<?php
/**
 * View local Welcart SKU prices and historical order line evidence.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use RuntimeException;
use TYStudio\TaxJP\Adapters\Welcart\WelcartAdapter;
use TYStudio\TaxJP\Http\Request;

final class WelcartPage {
	private const PAGE = 'tytj-welcart-audit';

	public static function register(): void {
		if ( WelcartAdapter::available() ) {
			add_submenu_page( 'ty-tax-jp', __( 'Welcart records', 'tystudio-japanese-tax-and-store-records' ), __( 'Welcart records', 'tystudio-japanese-tax-and-store-records' ), 'manage_options', self::PAGE, array( self::class, 'render' ) );
		}
	}

	private static function link( array $values, string $label ): void {
		$url = add_query_arg( array( 'page' => self::PAGE ) + $values, admin_url( 'admin.php' ) );
		echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
	}

	private static function parameter( string $name, int $fallback ): int {
		// Read-only page navigation. Capability checked before reading any records.
		$value = Request::token( $name, Request::QUERY );
		$id    = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $id ? $fallback : $id;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) || ! WelcartAdapter::available() ) {
			wp_die( esc_html__( 'You cannot view Welcart records.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}
		global $wpdb;
		$adapter = new WelcartAdapter( $wpdb );
		$page    = min( self::parameter( 'tytj_page', 1 ), intdiv( PHP_INT_MAX, 25 ) );
		$id      = self::parameter( 'tytj_order', 0 );
		echo '<div class="wrap"><h1>' . esc_html__( 'Welcart records', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		try {
			if ( $id ) {
				self::link( array(), __( 'Back to catalog and orders', 'tystudio-japanese-tax-and-store-records' ) );
				$order = $adapter->orderAfter( $id, self::parameter( 'tytj_after', 0 ) );
				if ( null === $order ) {
					echo '<p>' . esc_html__( 'Order not found.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; } else {
					self::order( $order ); }
			} else {
				$products = $adapter->products( $page, 25 );
				$ids      = $adapter->orderIds( $page, 25 );
				echo '<h2>' . esc_html__( 'Welcart SKU prices', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
				self::head( array( __( 'SKU', 'tystudio-japanese-tax-and-store-records' ), __( 'SKU name', 'tystudio-japanese-tax-and-store-records' ), __( 'Saved price', 'tystudio-japanese-tax-and-store-records' ), __( 'Current tax category', 'tystudio-japanese-tax-and-store-records' ) ) );
				foreach ( $products as $product ) {
					self::row( array( $product['sku'], $product['name'], $product['price'], $product['category'] ) );
				}
				echo '</tbody></table><h2>' . esc_html__( 'Welcart orders', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
				echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><label>' . esc_html__( 'Order ID', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="number" min="1" required name="tytj_order"></label> ';
				submit_button( __( 'View saved lines', 'tystudio-japanese-tax-and-store-records' ), 'secondary', '', false );
				echo '</form><ul>';
				foreach ( $ids as $order_id ) {
					echo '<li>';
					self::link( array( 'tytj_order' => $order_id ), '#' . $order_id );
					echo '</li>';
				}
				echo '</ul>';
				if ( $page > 1 ) {
					self::link( array( 'tytj_page' => $page - 1 ), __( 'Previous page', 'tystudio-japanese-tax-and-store-records' ) ); }
				if ( 25 === max( count( $products ), count( $ids ) ) ) {
					self::link( array( 'tytj_page' => $page + 1 ), __( 'Next page', 'tystudio-japanese-tax-and-store-records' ) ); }
			}
		} catch ( RuntimeException $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The Welcart records could not be read. Reload this page to try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
		}
		echo '</div>';
	}

	private static function order( array $order ): void {
		echo '<h2>#' . esc_html( (string) $order['id'] ) . ' &middot; ' . esc_html( $order['local_date'] ) . '</h2>';
		$states = array(
			'missing'   => __( 'No saved tax rate', 'tystudio-japanese-tax-and-store-records' ),
			'ambiguous' => __( 'Check the original tax records', 'tystudio-japanese-tax-and-store-records' ),
		);
		self::head( array( __( 'SKU', 'tystudio-japanese-tax-and-store-records' ), __( 'Item', 'tystudio-japanese-tax-and-store-records' ), __( 'Quantity', 'tystudio-japanese-tax-and-store-records' ), __( 'Saved price', 'tystudio-japanese-tax-and-store-records' ), __( 'Recorded tax amount', 'tystudio-japanese-tax-and-store-records' ), __( 'Tax rate at sale', 'tystudio-japanese-tax-and-store-records' ) ) );
		foreach ( $order['lines'] as $line ) {
			$rate = 'recorded' === $line['status'] ? $line['rate'] . '%' : $states[ $line['status'] ];
			self::row( array( $line['sku_code'], $line['item_name'], $line['quantity'], $line['price'], $line['tax'], $rate ) );
		}
		echo '</tbody></table>';
		if ( ! $order['lines'] ) {
			echo '<p>' . esc_html__( 'No saved order lines on this page.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
		if ( $order['truncated'] ) {
			$last = end( $order['lines'] );
			self::link(
				array(
					'tytj_order' => $order['id'],
					'tytj_after' => $last['cart_id'],
				),
				__( 'More order lines', 'tystudio-japanese-tax-and-store-records' )
			);
		}
	}

	private static function head( array $labels ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $labels as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
		echo '</tr></thead><tbody>';
	}

	private static function row( array $values ): void {
		echo '<tr>';
		foreach ( $values as $value ) {
			echo '<td>' . esc_html( null === $value || '' === $value ? '—' : (string) $value ) . '</td>'; }
		echo '</tr>';
	}
}
