<?php
/** Preserve the checkout quote when Woo offers payment again on an existing order. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use WC_Order;
use WP_REST_Request;

final class ExistingOrderPayment {
	private static array $bank_scopes = array();
	public static function register(): void {
		add_filter(
			'woocommerce_available_payment_gateways',
			static function ( $gateways ) {
				$id = (int) ( $GLOBALS['wp']->query_vars['order-pay'] ?? 0 );
				if ( $id < 1 ) {
					return $gateways; }
				$order = wc_get_order( $id );
				if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
					return $gateways; }
				foreach ( array_keys( $gateways ) as $key ) {
					if ( ! self::allowed( $order, $key ) ) {
								unset( $gateways[ $key ] ); }
				}
				return $gateways;
			}
		);
		// WP dispatches only after the route's order-key/owner permission callback.
		// CheckoutOrder can save the address and recalculate tax before it selects a gateway.
		add_filter(
			'rest_dispatch_request',
			static function ( $result, WP_REST_Request $request ) {
				if ( null !== $result || 'POST' !== $request->get_method() || ! function_exists( 'wc_get_order' ) || ! preg_match( '~\A/wc/store(?:/v1)?/checkout/([1-9]\d*)/?\z~D', $request->get_route(), $match ) || ! is_string( $request['payment_method'] ) ) {
					return $result; }
				$order = wc_get_order( (int) $match[1] );
				if ( $order instanceof WC_Order && $order->needs_payment() && ! self::allowed( $order, $request['payment_method'] ) ) {
					return new \WP_Error( 'tytj_saved_payment', __( 'This change would alter the cash-on-delivery fee on the saved order. Use the original method or contact the shop.', 'tystudio-japanese-tax-and-store-records' ), array( 'status' => 409 ) );
				}
				return $result;
			},
			10,
			2
		);
		add_action(
			'woocommerce_thankyou_bacs',
			static function ( $id ) {
				self::beginBank( wc_get_order( $id ) );
			},
			1
		);
		add_action( 'woocommerce_email_before_order_table', array( self::class, 'beginBank' ), 1 );
		add_action( 'woocommerce_thankyou_bacs', array( self::class, 'endBank' ), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_email_before_order_table', array( self::class, 'endBank' ), PHP_INT_MAX, 0 );
		add_filter(
			'woocommerce_bacs_accounts',
			static function ( $accounts, $id ) {
				$order = $id ? wc_get_order( $id ) : null;
				return $order instanceof WC_Order && self::bank_copy( $order ) ? array() : $accounts;
			},
			10,
			2
		);
	}
	/** Woo reads its free-form instructions directly from this gateway property.
	 * Keep its native callbacks available to themes and restore the value even when an email renders another order inside this hook. */
	public static function beginBank( $order ): void {
		$fixed = $order instanceof WC_Order && self::bank_copy( $order );
		if ( ! $fixed && ! self::$bank_scopes ) {
			return; }
		$bacs = \WooCommerce::instance()->payment_gateways()->payment_gateways()['bacs'] ?? null;
		if ( ! $bacs instanceof \WC_Gateway_BACS ) {
			return; }
		$initial = $bacs->instructions;
		foreach ( self::$bank_scopes as [ $outer, $value ] ) {
			if ( $outer === $bacs ) {
				$initial = $value;
				break; }
		}
		$depth                       = count( $GLOBALS['wp_current_filter'] );
		self::$bank_scopes[ $depth ] = array( $bacs, $bacs->instructions );
		$bacs->instructions          = $fixed ? '' : $initial;
	}
	public static function endBank(): void {
		$depth = count( $GLOBALS['wp_current_filter'] );
		if ( isset( self::$bank_scopes[ $depth ] ) ) {
			[ $bacs, $value ] = self::$bank_scopes[ $depth ];
			unset( self::$bank_scopes[ $depth ] );
			$bacs->instructions = $value;
		}
	}

	private static function bank_copy( WC_Order $order ): bool {
		return 'bacs' === $order->get_payment_method() && $order->meta_exists( '_tytj_instruction_bacs' ); }

	private static function allowed( WC_Order $order, string $method ): bool {
		$original = $order->get_payment_method( 'edit' );
		if ( $original === $method || ( 'cod' !== $original && 'cod' !== $method ) ) {
			return true; }
		foreach ( $order->get_fees() as $fee ) {
			if ( $fee->meta_exists( '_tytj_cod_fee' ) || $fee->meta_exists( '_tytj_fee_category' ) ) {
				return false; }
		}
		// A pre-existing COD quote can be paid unchanged. An alternative method
		// cannot acquire a newly applicable COD fee without issuing a new quote.
		return 'cod' !== $method || 'JPY' !== $order->get_currency() || ! PaymentSettings::eligible() || ! PaymentSettings::read()['cod'];
	}
}
