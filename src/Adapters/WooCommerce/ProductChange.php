<?php
/** Fixed catalog facts approved for one conditional WooCommerce CRUD operation. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use TYStudio\TaxJP\Core\Transaction;
use WC_Product;

final class ProductChange {
	public const TYPE = 'wc_product';

	public static function regular( array $record, string $proposed, ?string $expectedSku = null ): ?array {
		if ( null !== $expectedSku && ( $record['sku'] ?? null ) !== $expectedSku ) {
			return null; }
		$preview = RegularPricePreview::forProduct( $record, $proposed );
		if ( RegularPricePreview::ELIGIBLE !== $preview->decision || ! isset( $record['id'], $record['parent_id'], $record['on_sale'] )
			|| ! array_key_exists( 'date_on_sale_from', $record ) || ! array_key_exists( 'date_on_sale_to', $record ) ) {
			return null;
		}
		// All three monetary amounts have passed the whole-yen checks; preserve
		// their exact original Woo strings for restore (including trailing zeros).
		$old                  = self::price_facts( $record, null !== $expectedSku );
		$new                  = $old;
		$new['regular_price'] = (string) $preview->proposed;
		$new['price']         = $old['on_sale'] ? $old['sale_price'] : $new['regular_price'];
		return self::item( $record['id'], 'regular_price', $old, $new );
	}

	public static function category( int $id, string $category, ?string $sku = null ): ?array {
		return self::classification( $id, 'category', $category, $sku );
	}

	public static function transactionType( int $id, string $type ): ?array {
		return self::classification( $id, 'txn_type', $type );
	}

	private static function classification( int $id, string $field, string $value, ?string $sku = null ): ?array {
		$product = $id > 0 && WooCommerceAdapter::available() ? wc_get_product( $id ) : false;
		return $product instanceof WC_Product ? self::classification_on( $product, $field, $value, $sku ) : null;
	}

	private static function price_facts( array $record, bool $check_sku = false ): array {
		$facts = array();
		foreach ( array( 'id', 'parent_id', 'type', 'currency', 'regular_price', 'sale_price', 'price', 'date_on_sale_from', 'date_on_sale_to', 'on_sale' ) as $key ) {
			$facts[ $key ] = $record[ $key ];
		}
		if ( $check_sku ) {
			$facts['sku'] = $record['sku']; }
		return $facts;
	}

	public static function categoryReadable( WC_Product $product ): bool {
		return null !== self::classification_facts( $product, 'category' );
	}

	private static function classification_facts( WC_Product $product, string $field, ?string $sku = null ): ?array {
		$meta = array_values( $product->get_meta( '_tytj_' . $field, false, 'edit' ) );
		if ( count( $meta ) > 1 || ( $meta && ! self::known_value( $field, $meta[0]->value ) ) || ( null !== $sku && $sku !== $product->get_sku( 'edit' ) ) ) {
			return null;
		}
		return array(
			'id'        => $product->get_id(),
			'parent_id' => $product->get_parent_id( 'edit' ),
			'type'      => $product->get_type(),
			$field      => $meta[0]->value ?? null,
		) + ( null !== $sku ? array( 'sku' => $sku ) : array() );
	}

	private static function known_value( string $field, mixed $value ): bool {
		return match ( $field ) {
			'category' => in_array( $value, Transaction::TAXABLE_CATEGORIES, true ) || in_array( $value, Transaction::NON_TAX_CATEGORIES, true ),
			'txn_type' => in_array( $value, array( Transaction::TYPE_NORMAL, Transaction::TYPE_MAIL_ORDER, Transaction::TYPE_SUBSCRIPTION ), true ),
			default    => false,
		};
	}

	private static function classification_on( WC_Product $product, string $field, ?string $replacement, ?string $sku = null ): ?array {
		$old = self::classification_facts( $product, $field, $sku );
		if ( ! $old || $old[ $field ] === $replacement || ( null !== $replacement && ! self::known_value( $field, $replacement ) ) ) {
			return null;
		}
		return self::item( $product->get_id(), $field, $old, array_replace( $old, array( $field => $replacement ) ) );
	}

	public static function verified( WC_Product $product, array $row ): bool {
		$new = json_decode( $row['new_value'], true, 8 );
		if ( isset( $new['sku'] ) && ( ! is_string( $new['sku'] ) || WooCommerceAdapter::uniqueSkuId( $new['sku'] ) !== $product->get_id() ) ) {
			return false; }
		$facts = 'regular_price' === $row['field'] ? self::price_facts( ( new WooCommerceAdapter() )->productRecord( $product ), isset( $new['sku'] ) )
			: self::classification_facts( $product, $row['field'], $new['sku'] ?? null );
		return null !== $facts && self::same_facts( $facts, $new );
	}

	/** Preserve original strings in snapshots, but Woo may serialize the same yen as 1000 or 1000.00. */
	private static function same_facts( array $left, mixed $right ): bool {
		if ( ! is_array( $right ) || array_keys( $left ) !== array_keys( $right ) ) {
			return false;
		}
		foreach ( array( 'regular_price', 'sale_price', 'price' ) as $key ) {
			if ( ! isset( $left[ $key ], $right[ $key ] ) || $left[ $key ] === $right[ $key ] ) {
				continue;
			}
			if ( ! is_string( $left[ $key ] ) || ! is_string( $right[ $key ] )
				|| ! preg_match( '/\A([0-9]+)(?:\.0+)?\z/', $left[ $key ], $a ) || ! preg_match( '/\A([0-9]+)(?:\.0+)?\z/', $right[ $key ], $b )
				|| ltrim( $a[1], '0' ) !== ltrim( $b[1], '0' ) ) {
				return false;
			}
			$right[ $key ] = $left[ $key ];
		}
		return $left === $right;
	}

	private static function item( int $id, string $field, array $old, array $replacement ): array {
		return array(
			'object_type' => self::TYPE,
			'object_id'   => (string) $id,
			'field'       => $field,
			'old_value'   => json_encode( $old, JSON_THROW_ON_ERROR ),
			'new_value'   => json_encode( $replacement, JSON_THROW_ON_ERROR ),
		);
	}

	/** Verify both approved sides against fresh Woo facts before staging a mutation. */
	public static function stage( WC_Product $product, array $row ): bool {
		$new = json_decode( $row['new_value'], true, 8 );
		if ( ! is_array( $new ) || $product->get_id() !== ( $new['id'] ?? null ) ) {
			return false;
		}
		if ( 'regular_price' === $row['field'] ) {
			$regular = $new['regular_price'] ?? '';
			if ( ! is_string( $regular ) || ! preg_match( '/\A([0-9]+)(?:\.0+)?\z/', $regular, $parts ) ) {
				return false;
			}
			$record = ( new WooCommerceAdapter() )->productRecord( $product );
			if ( array_key_exists( 'sku', $new ) && ! is_string( $new['sku'] ) ) {
				return false; }
			$plan = self::regular( $record, $parts[1], $new['sku'] ?? null );
			if ( ! $plan || ! self::same_facts( json_decode( $plan['old_value'], true, 8, JSON_THROW_ON_ERROR ), json_decode( $row['old_value'], true, 8 ) ) ) {
				return false;
			}
			// A reverse plan may restore the exact original decimal spelling.
			$target                  = json_decode( $plan['new_value'], true, 8, JSON_THROW_ON_ERROR );
			$target['regular_price'] = $regular;
			if ( ! $target['on_sale'] ) {
				$target['price'] = $regular;
			}
			if ( ! self::same_facts( $target, $new ) ) {
				return false;
			}
			$product->set_regular_price( $regular );
			return true;
		}
		$field = $row['field'];
		if ( ! in_array( $field, array( 'category', 'txn_type' ), true ) || ! array_key_exists( $field, $new ) || ( null !== $new[ $field ] && ! is_string( $new[ $field ] ) ) ) {
			return false;
		}
		if ( array_key_exists( 'sku', $new ) && ! is_string( $new['sku'] ) ) {
			return false;
		}
		$plan = self::classification_on( $product, $field, $new[ $field ], $new['sku'] ?? null );
		if ( ! $plan || $plan['old_value'] !== $row['old_value'] || $plan['new_value'] !== $row['new_value'] ) {
			return false;
		}
		if ( null === $new[ $field ] ) {
			$product->delete_meta_data( '_tytj_' . $field );
		} else {
			$product->update_meta_data( '_tytj_' . $field, $new[ $field ] );
		}
		return true;
	}
}
