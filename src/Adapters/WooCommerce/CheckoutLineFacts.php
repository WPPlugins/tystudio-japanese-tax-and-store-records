<?php
/**
 * Keep the merchant's product classification with the checkout line that used it.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use TYStudio\TaxJP\Core\Transaction;
use WC_Order_Item_Product;
use WC_Product;

final class CheckoutLineFacts {
	private const META = '_tytj_checkout_classification';

	public static function register(): void {
		add_filter( 'woocommerce_cart_hash', array( self::class, 'cartHash' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'capture' ), 10, 1 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( self::class, 'hiddenMeta' ) );
	}

	/** Classic and Store API both call this while building a new order line. */
	public static function capture( WC_Order_Item_Product $line ): void {
		if ( ! $line->meta_exists( self::META ) ) {
			$variation_id = $line->get_variation_id( 'edit' );
			$id           = $variation_id ? $variation_id : $line->get_product_id( 'edit' );
			$line->add_meta_data( self::META, self::product_facts( $id ), true );
		}
	}

	/**
	 * WooCommerce reuses draft lines while the cart hash is equal. Its session
	 * hash omits product metadata, including a classification edited since the draft.
	 */
	public static function cartHash( string $hash, array $session ): string {
		if ( '' === $hash || array() === $session ) {
			return $hash;
		}
		$products = array();
		foreach ( $session as $row ) {
			$variation_id = $row['variation_id'] ?? 0;
			$id           = (int) ( $variation_id ? $variation_id : ( $row['product_id'] ?? 0 ) );
			if ( $id > 0 && ! isset( $products[ $id ] ) ) {
				$products[ $id ] = self::product_facts( $id );
			}
		}
		// Preserve WooCommerce's ordinary hash when the merchant has added no classifications.
		$classified = array_filter( $products, static fn( array $facts ): bool => null !== $facts['category'] || null !== $facts['transaction_type'] );
		return $classified ? substr( hash( 'sha256', $hash . '|' . wp_json_encode( $classified ) ), 0, 32 ) : $hash;
	}

	/** A historical line must have exactly one saved classification. */
	public static function read( WC_Order_Item_Product $line ): array {
		$records = array_values( $line->get_meta( self::META, false, 'edit' ) );
		$facts   = 1 === count( $records ) ? $records[0]->value : null;
		return is_array( $facts ) ? self::validated( $facts['category'] ?? null, $facts['transaction_type'] ?? null ) : self::validated( null, null );
	}

	public static function hiddenMeta( array $keys ): array {
		$keys[] = self::META;
		return $keys;
	}

	private static function product_facts( int $id ): array {
		$product = $id > 0 ? wc_get_product( $id ) : false;
		return $product instanceof WC_Product ? self::forProduct( $product ) : self::validated( null, null );
	}

	/** Imported duplicate rows do not establish a single merchant choice. */
	public static function forProduct( WC_Product $product ): array {
		$categories = array_values( $product->get_meta( '_tytj_category', false, 'edit' ) );
		$types      = array_values( $product->get_meta( '_tytj_txn_type', false, 'edit' ) );
		return self::validated( 1 === count( $categories ) ? $categories[0]->value : null, 1 === count( $types ) ? $types[0]->value : null );
	}

	private static function validated( mixed $category, mixed $type ): array {
		$valid_category = in_array( $category, Transaction::TAXABLE_CATEGORIES, true ) || in_array( $category, Transaction::NON_TAX_CATEGORIES, true );
		$types          = array( Transaction::TYPE_NORMAL, Transaction::TYPE_MAIL_ORDER, Transaction::TYPE_SUBSCRIPTION );
		return array(
			'category'         => $valid_category ? $category : null,
			'transaction_type' => in_array( $type, $types, true ) ? $type : null,
		);
	}
}
