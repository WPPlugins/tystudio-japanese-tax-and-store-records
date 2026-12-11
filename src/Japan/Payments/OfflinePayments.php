<?php
/** WooCommerce payment hooks for domestic stores, using local settings only. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use WC_Cart;
use TYStudio\TaxJP\Core\Transaction;
use WC_Order;
use WP_REST_Request;

final class OfflinePayments {
	public const FEE_ID   = 'tytj_cod_fee';
	private const METHODS = array( 'tytj_postal', 'tytj_store' );

	public static function register(): void {
		ExistingOrderPayment::register();
		add_action( 'admin_menu', array( PaymentPage::class, 'menu' ) );
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				foreach ( self::METHODS as $id ) {
					$gateways[] = new ManualGateway( $id ); }
				return $gateways;
			}
		);
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				foreach ( self::METHODS as $id ) {
					$registry->register( new BlockMethod( $id ) ); }
			}
		);
		add_action(
			'woocommerce_checkout_create_order',
			static function ( WC_Order $order, array $data ) {
				self::capture( $order, (string) ( $data['payment_method'] ?? '' ) );
			},
			20,
			2
		);
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			static function ( WC_Order $order, WP_REST_Request $request ) {
				if ( 'POST' !== $request->get_method() || ! preg_match( '~\A/wc/store(?:/v1)?/checkout/?\z~D', $request->get_route() ) ) {
					return; }
				if ( 'cod' === $order->get_payment_method() && ! self::confirmed_fee() ) {
					throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'tytj_cod_review', esc_html( self::fee_error() ), 409 );
				}
				self::capture( $order, $order->get_payment_method() );
			},
			20,
			2
		);
		add_action(
			'woocommerce_thankyou',
			static function ( $id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof WC_Order ) {
					self::instructions( $order, false, false );
				} }
		);
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'instructions' ), 15, 3 );
		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'fee' ), PHP_INT_MAX );
		add_action(
			'woocommerce_checkout_create_order_fee_item',
			static function ( $item, $id, $fee ) {
				if ( self::FEE_ID === $id && isset( $fee->tytj_category ) ) {
					$item->add_meta_data( '_tytj_cod_fee', 1, true );
					if ( in_array( $fee->tytj_category, Transaction::NON_TAX_CATEGORIES, true ) ) {
						$item->add_meta_data( '_tytj_fee_category', $fee->tytj_category, true ); }
				}
			},
			10,
			3
		);
		add_action(
			'woocommerce_after_checkout_validation',
			static function ( $data, $errors ) {
				if ( 'cod' === ( $data['payment_method'] ?? '' ) && ! self::confirmed_fee() ) {
					$errors->add( 'tytj_cod_review', self::fee_error() ); }
			},
			20,
			2
		);
		add_action(
			'woocommerce_store_api_checkout_update_customer_from_request',
			static function ( $customer, WP_REST_Request $request ) {
				$session = \WooCommerce::instance()->session;
				if ( preg_match( '~\A/wc/store(?:/v1)?/checkout/?\z~D', $request->get_route() ) && is_string( $request['payment_method'] ) && $session && self::fee_enabled() ) {
					$session->set( 'chosen_payment_method', sanitize_key( $request['payment_method'] ) );
				}
			},
			10,
			2
		);
		add_action(
			'woocommerce_blocks_loaded',
			static function () {
				if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
					woocommerce_store_api_register_update_callback(
						array(
							'namespace' => 'tytj-offline-payments',
							'callback'  => static function ( $data ) {
									$session = \WooCommerce::instance()->session;
								if ( is_array( $data ) && is_string( $data['method'] ?? null ) && $session && self::fee_enabled() ) {
									$session->set( 'chosen_payment_method', sanitize_key( $data['method'] ) );
								}
							},
						)
					);
				}
			}
		);
		add_action(
			'wp_enqueue_scripts',
			static function () {
				if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! self::fee_enabled() ) {
					return; }
				$block = has_block( 'woocommerce/checkout', get_post( wc_get_page_id( 'checkout' ) ) );
				wp_enqueue_script( 'tytj-payment-refresh', plugins_url( $block ? 'block-fee.js' : 'classic-fee.js', __FILE__ ), $block ? array( 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data' ) : array( 'jquery', 'wc-checkout' ), '1', true );
			}
		);
	}

	public static function capture( WC_Order $order, string $id ): void {
		if ( ! in_array( $id, array( 'tytj_postal', 'tytj_store', 'bacs' ), true ) || ! PaymentSettings::eligible() || 'JPY' !== $order->get_currency() ) {
			return; }
		$key = '_tytj_instruction_' . $id;
		if ( ! $order->meta_exists( $key ) ) {
			$note = PaymentSettings::note( $id );
			if ( '' !== $note ) {
				$order->add_meta_data( $key, $note, true ); }
		}
	}

	public static function savedNote( WC_Order $order ): string {
		$id = $order->get_payment_method( 'edit' );
		if ( ! in_array( $id, array( 'tytj_postal', 'tytj_store', 'bacs' ), true ) ) {
			return ''; }
		$note = $order->get_meta( '_tytj_instruction_' . $id, true, 'edit' );
		return is_string( $note ) ? $note : '';
	}

	/**
	 * The instructions saved with the order, one part per line, and the amount to pay when the order is
	 * in whole yen. Instructions saved by earlier versions on one line are shown as they were saved.
	 */
	public static function instructions( $order, $admin, $plain = false ): void {
		if ( ! $order instanceof WC_Order || $admin || ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return; }
		$note = self::savedNote( $order );
		if ( '' === $note ) {
			return; }
		$label = __( 'Payment instructions', 'tystudio-japanese-tax-and-store-records' );
		$total = (string) $order->get_total( 'edit' );
		if ( 'JPY' === $order->get_currency() && 1 === preg_match( '/\A[0-9]{1,15}(?:\.0+)?\z/D', $total ) ) {
			$yen = sprintf(
				/* translators: %s: whole-yen amount with thousands separators. */
				__( '%s yen', 'tystudio-japanese-tax-and-store-records' ),
				number_format( (float) $total )
			);
			/* translators: %s: the order total, such as 8,280 yen. */
			$note .= "\n" . sprintf( __( 'Amount to pay: %s', 'tystudio-japanese-tax-and-store-records' ), $yen );
		}
		if ( $plain ) {
			echo "\n" . esc_html( $label ) . "\n" . esc_html( $note ) . "\n"; } else {
			echo '<section><h2>' . esc_html( $label ) . '</h2><p>' . nl2br( esc_html( $note ), false ) . '</p></section>'; }
	}

	private static function fee_enabled(): bool {
		return PaymentSettings::read()['cod'] && PaymentSettings::eligible(); }
	private static function fee_error(): string {
		return __( 'The shop needs to review the cash-on-delivery fee. Choose another payment method or contact the shop.', 'tystudio-japanese-tax-and-store-records' ); }
	private static function waived( WC_Cart $cart, array $settings ): bool {
		return $settings['waive_above'] > 0 && $cart->get_displayed_subtotal() > $settings['waive_above'];
	}

	private static function reviewed_fees( array $fees, array $settings ): bool {
		$approved = is_array( $settings['compatible_fees'] ) ? $settings['compatible_fees'] : array();
		foreach ( array_keys( $fees ) as $id ) {
			if ( ! in_array( (string) $id, $approved, true ) ) {
				return false; }
		}
		return true;
	}

	private static function tax_properties( string $tax ): array {
		return array(
			'taxable'   => ! in_array( $tax, Transaction::NON_TAX_CATEGORIES, true ),
			'tax_class' => str_starts_with( $tax, 'class:' ) ? substr( $tax, 6 ) : '',
		);
	}

	public static function fee( WC_Cart $cart ): void {
		$session = \WooCommerce::instance()->session;
		if ( ! $session || 'cod' !== $session->get( 'chosen_payment_method' ) || ! self::fee_enabled() || ! $cart->get_cart_contents_count() ) {
			return; }
		$s = PaymentSettings::read();
		// Another fee may already charge for COD under an arbitrary translated name.
		if ( self::waived( $cart, $s ) || ! self::reviewed_fees( $cart->fees_api()->get_fees(), $s ) || ! isset( PaymentSettings::taxes()[ $s['tax'] ] ) ) {
			return; }
		$cart->fees_api()->add_fee(
			array(
				'id'            => self::FEE_ID,
				'name'          => __( 'Cash-on-delivery fee', 'tystudio-japanese-tax-and-store-records' ),
				'amount'        => $s['amount'],
				'tytj_category' => $s['tax'],
			) + self::tax_properties( $s['tax'] )
		);
	}

	private static function confirmed_fee(): bool {
		if ( ! self::fee_enabled() ) {
			return true; }
		$cart = \WooCommerce::instance()->cart;
		$fees = $cart ? $cart->fees_api()->get_fees() : array();
		$fee  = $fees[ self::FEE_ID ] ?? null;
		unset( $fees[ self::FEE_ID ] );
		$settings = PaymentSettings::read();
		if ( ! self::reviewed_fees( $fees, $settings ) ) {
			return false; }
		if ( $cart && self::waived( $cart, $settings ) ) {
			return null === $fee; }
		$tax = self::tax_properties( $settings['tax'] );
		return $fee && ( $fee->tytj_category ?? null ) === $settings['tax']
			&& ( $fee->taxable ?? null ) === $tax['taxable'] && ( $fee->tax_class ?? null ) === $tax['tax_class']
			&& isset( PaymentSettings::taxes()[ $settings['tax'] ] ) && (float) $fee->amount === (float) $settings['amount'];
	}
}
