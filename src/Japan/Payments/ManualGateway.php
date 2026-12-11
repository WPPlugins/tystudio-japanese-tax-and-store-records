<?php
/** Offline Woo payment methods await confirmation by the shop. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use WC_Payment_Gateway;

final class ManualGateway extends WC_Payment_Gateway {
	public function __construct( string $id ) {
		$this->id                 = $id;
		$this->enabled            = PaymentSettings::read()[ 'tytj_postal' === $id ? 'postal' : 'store' ] ? 'yes' : 'no';
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->title              = 'tytj_postal' === $id ? __( 'Postal transfer', 'tystudio-japanese-tax-and-store-records' ) : __( 'Pay at the store', 'tystudio-japanese-tax-and-store-records' );
		$this->method_title       = $this->title;
		$this->description        = 'tytj_postal' === $id ? __( 'The postal transfer details appear after you place your order.', 'tystudio-japanese-tax-and-store-records' ) : __( 'Pay in person at the location provided by the shop.', 'tystudio-japanese-tax-and-store-records' );
		$this->method_description = $this->description;
	}

	public function is_available() {
		return PaymentSettings::eligible() && '' !== PaymentSettings::note( $this->id );
	}
	public function get_settings_url() {
		return admin_url( 'admin.php?page=tytj-offline-payments' ); }

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_available() || 'JPY' !== $order->get_currency() || $order->get_payment_method() !== $this->id || ! $order->needs_payment() ) {
			throw new \Exception( esc_html__( 'Choose an available payment method and try again.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		OfflinePayments::capture( $order, $this->id );
		if ( ! $order->update_status( 'on-hold', __( 'Awaiting manual payment confirmation by the shop.', 'tystudio-japanese-tax-and-store-records' ) ) ) {
			throw new \RuntimeException( esc_html__( 'The order could not be confirmed. Please check your order before retrying.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		$stored = wc_get_order( $order_id );
		if ( ! $stored instanceof \WC_Order || ! $stored->has_status( 'on-hold' ) || $stored->get_payment_method( 'edit' ) !== $this->id ) {
			throw new \RuntimeException( esc_html__( 'The order could not be confirmed. Please check your order before retrying.', 'tystudio-japanese-tax-and-store-records' ) );
		}
		$cart = \WooCommerce::instance()->cart;
		if ( $cart && $order->has_cart_hash( $cart->get_cart_hash() ) ) {
			$cart->empty_cart(); }
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
