<?php
/** Apply reviewed rate periods to new WooCommerce purchases. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use TYStudio\TaxJP\Core\Clock;

final class PurchaseRates {
	private const SESSION_KEY      = 'tytj_purchase_rate_hash';
	private const AJAX_PREFIXES    = array( 'wc_ajax_', 'wp_ajax_woocommerce_', 'wp_ajax_nopriv_woocommerce_' );
	private const SHOPPING_ACTIONS = array( 'checkout', 'update_order_review', 'get_refreshed_fragments', 'get_cart_totals', 'add_to_cart', 'remove_from_cart', 'get_variation', 'update_shipping_method', 'apply_coupon', 'remove_coupon' );
	private static ?Clock $clock   = null;
	private static array $requests = array();
	private static array $rates    = array();
	private static array $records  = array();
	private static array $instants = array();

	public static function register( ?Clock $clock = null ): void {
		if ( null !== $clock || null === self::$clock ) {
			self::$clock    = $clock ?? new Clock();
			self::$rates    = array();
			self::$records  = array();
			self::$instants = array();
		}
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enterRequest' ), -100, 3 );
		add_filter( 'rest_dispatch_request', array( self::class, 'refreshRequestCart' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leaveRequest' ), PHP_INT_MAX );
		add_filter( 'woocommerce_find_rates', array( self::class, 'matchedRates' ), 20, 2 );
		add_filter( 'woocommerce_rate_percent', array( self::class, 'displayPercent' ), 20, 2 );
		add_filter( 'woocommerce_cart_tax_totals', array( self::class, 'cartLabels' ), 20 );
		add_filter( 'woocommerce_order_get_tax_location', array( self::class, 'orderLocation' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_tax_item', array( self::class, 'checkoutTax' ), 20, 3 );
		add_action( 'woocommerce_order_after_calculate_totals', array( self::class, 'draftTaxes' ), 20, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( self::class, 'variationHash' ), 20, 3 );
		add_filter( 'woocommerce_cart_hash', array( self::class, 'cartHash' ), 20 );
		add_filter( 'woocommerce_cart_shipping_packages', array( self::class, 'shippingPackages' ), 20 );
		add_action( 'woocommerce_cart_loaded_from_session', array( self::class, 'invalidateSession' ) );
		add_action( 'woocommerce_after_calculate_totals', array( self::class, 'rememberCart' ), 20 );
		add_action( 'wp', array( self::class, 'refreshCart' ), 20 );
		foreach ( self::AJAX_PREFIXES as $prefix ) {
			add_action( $prefix . 'get_refreshed_fragments', array( self::class, 'refreshCart' ), 0 );
			add_action( $prefix . 'get_cart_totals', array( self::class, 'refreshCart' ), 0 );
		}
	}

	public static function enterRequest( $response, $handler, \WP_REST_Request $request ) {
		$route            = rtrim( $request->get_route(), '/' );
		$callback         = $handler['callback'] ?? null;
		$store            = is_array( $callback ) && $callback[0] instanceof \Automattic\WooCommerce\StoreApi\Routes\V1\AbstractRoute;
		self::$requests[] = $store && preg_match( '#\A/wc/store(?:/v1)?/(?:checkout|(?:cart|products)(?:/.*)?)\z#', $route ) ? $route : '';
		return $response;
	}

	public static function leaveRequest( $response ) {
		array_pop( self::$requests );
		return $response;
	}

	public static function refreshRequestCart( $response, \WP_REST_Request $request ) {
		if ( null === $response && preg_match( '#/(?:cart(?:/.*)?|checkout)/?\z#', $request->get_route() ) ) {
			self::refreshCart();
		}
		return $response;
	}

	private static function shopping(): bool {
		if ( self::$requests ) {
			return '' !== end( self::$requests );
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			foreach ( self::AJAX_PREFIXES as $prefix ) {
				foreach ( self::SHOPPING_ACTIONS as $action ) {
					if ( doing_action( $prefix . $action ) ) {
						return true;
					}
				}
			}
			return false;
		}
		if ( is_admin() || is_wc_endpoint_url() || is_account_page() || ( defined( 'WC_API_REQUEST' ) && WC_API_REQUEST ) ) {
			return false;
		}
		return is_cart() || is_checkout() || is_shop() || is_product_taxonomy()
			|| ( did_action( 'wp' ) && ! is_feed() && ( is_singular() || is_archive() || is_home() || is_search() ) );
	}

	/** Resolve once per site per purchase request, including across nested Store API requests. */
	private static function active(): array {
		if ( ! self::shopping() ) {
			return array();
		}
		$site = get_current_blog_id();
		if ( ! isset( self::$rates[ $site ] ) ) {
			self::$instants[ $site ] = self::$clock->now();
			self::$records[ $site ]  = RatePeriods::recordsAt( self::$instants[ $site ] );
			self::$rates[ $site ]    = array_map( static fn( array $record ): int => $record['period']['percent'], self::$records[ $site ] );
		}
		return self::$rates[ $site ];
	}

	public static function matchedRates( array $rates, array $location ): array {
		if ( ! empty( $location['tytj_native_order'] ) ) {
			return $rates;
		}
		foreach ( array_intersect_key( self::active(), $rates ) as $id => $percent ) {
			$rates[ $id ]['rate']  = number_format( $percent, 4, '.', '' );
			$rates[ $id ]['label'] = self::label( $rates[ $id ]['label'], $percent );
		}
		return $rates;
	}

	private static function label( string $label, int $percent ): string {
		return preg_replace( '/[0-9０-９]+(?:[.．][0-9０-９]+)?\h*[%％]/u', $percent . '%', $label ) ?? $label;
	}

	public static function cartLabels( array $totals ): array {
		$rates = self::active();
		foreach ( $totals as $tax ) {
			if ( isset( $rates[ $tax->tax_rate_id ] ) ) {
				$tax->label = self::label( $tax->label, $rates[ $tax->tax_rate_id ] );
			}
		}
		return $totals;
	}

	public static function displayPercent( $label, $id ) {
		$active = self::active();
		return isset( $active[ $id ] ) ? $active[ $id ] . '%' : $label;
	}

	private static function store_checkout( $order ): bool {
		if ( ! self::$requests || ! str_ends_with( (string) end( self::$requests ), '/checkout' ) || ! $order instanceof \WC_Order || 'store-api' !== $order->get_created_via() ) {
			return false;
		}
		if ( $order->has_status( 'checkout-draft' ) ) {
			return true;
		}
		// Woo may retry an otherwise identical placed order. Our cart hash includes the rate periods.
		$woo = \WooCommerce::instance();
		return $order->has_status( array( 'pending', 'failed' ) ) && $woo->session && $woo->cart
			&& (int) $woo->session->get( 'store_api_draft_order' ) === $order->get_id()
			&& $order->has_cart_hash( $woo->cart->get_cart_hash() );
	}

	public static function orderLocation( $location, $order ) {
		if ( is_array( $location ) && self::active() && ! self::store_checkout( $order ) ) {
			$location['tytj_native_order'] = true;
		}
		return $location;
	}

	public static function checkoutTax( $item, $rateId, $order ): void {
		$active = self::active();
		if ( ! self::shopping() || ( 'checkout' !== $order->get_created_via() && ! self::store_checkout( $order ) ) ) {
			return;
		}
		$record = null;
		if ( isset( $active[ $rateId ] ) ) {
			$item->set_rate_percent( $active[ $rateId ] );
			$item->set_label( self::label( $item->get_label( 'edit' ), $active[ $rateId ] ) );
			$record = self::$records[ get_current_blog_id() ][ $rateId ];
		} else {
			$percent = $item->get_rate_percent( 'edit' );
			if ( is_numeric( $percent ) && (float) (int) $percent === (float) $percent && $percent >= 0 && $percent <= 100 ) {
				$record = RatePeriods::nativeRecord( (int) $rateId, (int) $percent, self::$instants[ get_current_blog_id() ] );
			}
		}
		if ( null !== $record ) {
			$saved = $item->get_meta( PurchaseRateEvidence::META, true, 'edit' );
			if ( ! $order->has_status( array( 'pending', 'failed' ) ) || ! is_array( $saved ) || ( $saved['period'] ?? null ) !== $record['period'] ) {
				$item->update_meta_data( PurchaseRateEvidence::META, $record );
			}
		} elseif ( $order->has_status( 'checkout-draft' ) ) {
			$item->delete_meta_data( PurchaseRateEvidence::META );
		}
	}

	public static function draftTaxes( $andTaxes, $order ): void {
		if ( $andTaxes && self::store_checkout( $order ) ) {
			// Woo recreates the stored native percentages while recalculating a Store API draft.
			foreach ( $order->get_taxes() as $item ) {
				self::checkoutTax( $item, $item->get_rate_id(), $order );
			}
		}
	}

	private static function fingerprint(): string {
		$rates = self::active();
		return $rates ? hash( 'sha256', wp_json_encode( array( $rates, array_column( self::$records[ get_current_blog_id() ], 'key' ) ), JSON_THROW_ON_ERROR ) ) : '';
	}

	public static function variationHash( array $hash, $product, $forDisplay ): array {
		if ( ! $forDisplay ) {
			return $hash;
		}
		$signature = self::fingerprint();
		if ( '' !== $signature ) {
			$hash['tytj_purchase_rates'] = $signature;
		}
		return $hash;
	}

	public static function cartHash( $hash ) {
		$signature = self::fingerprint();
		return '' !== $hash && '' !== $signature ? md5( $hash . $signature ) : $hash;
	}

	public static function shippingPackages( array $packages ): array {
		$signature = self::fingerprint();
		if ( '' !== $signature ) {
			foreach ( array_keys( $packages ) as $key ) {
				$packages[ $key ]['tytj_purchase_rates'] = $signature;
			}
		}
		return $packages;
	}

	private static function stale(): bool {
		$session = \WooCommerce::instance()->session;
		return $session && self::shopping() && (string) $session->get( self::SESSION_KEY, '' ) !== self::fingerprint();
	}

	public static function invalidateSession( $cart ): void {
		if ( ! $cart->is_empty() && self::stale() ) {
			\WooCommerce::instance()->session->set( 'cart_totals', null );
		}
	}

	public static function refreshCart(): void {
		// WordPress can restore the cart at wp_loaded before resolving the page or REST route.
		$cart = \WooCommerce::instance()->cart;
		if ( $cart && self::stale() && ! $cart->is_empty() ) {
			$cart->calculate_totals();
		}
	}

	public static function rememberCart( $cart ): void {
		$session = \WooCommerce::instance()->session;
		if ( $session ) {
			$signature = $cart->is_empty() ? '' : self::fingerprint();
			$session->set( self::SESSION_KEY, '' === $signature ? null : $signature );
		}
	}
}
