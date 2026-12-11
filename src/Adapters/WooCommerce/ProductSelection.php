<?php
/** Resolve the merchant's intersecting catalog filters to an explicit ID selection. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DomainException;
use TYStudio\TaxJP\Core\Transaction;

final class ProductSelection {
	public const KEYS = array( 'cat_slug', 'tag_slug', 'wc_type', 'tax_group', 'low', 'high', 'stock', 'all_products' );

	public static function ids( string $text, array $input ): array {
		$ids   = array();
		$words = preg_split( '/[\s,、]+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $words || ( ! $words && '' !== trim( $text ) ) ) {
			throw new DomainException( 'input' ); }
		foreach ( $words as $word ) {
			if ( (string) (int) $word !== $word || (int) $word < 1 ) {
				throw new DomainException( 'input' ); }
			$ids[ (int) $word ] = true;
		}
		ksort( $ids, SORT_NUMERIC );
		$filters = array();
		foreach ( self::KEYS as $key ) {
			$value = $input[ $key ] ?? '';
			if ( ! is_string( $value ) || strlen( $value ) > 600 || preg_match( '/[\x00-\x1f]/', $value ) ) {
				throw new DomainException( 'input' ); }
			if ( '' !== $value ) {
				$filters[ $key ] = $value; }
		}
		if ( ! $filters ) {
			if ( ! $ids ) {
				throw new DomainException( 'input' ); }
			return array_keys( $ids );
		}
		foreach ( $filters as $key => $value ) {
			if ( ! self::valid( $key, $value ) ) {
				throw new DomainException( 'input' ); }
		}
		if ( isset( $filters['low'], $filters['high'] ) && (int) $filters['low'] > (int) $filters['high'] ) {
			throw new DomainException( 'input' ); }
		$types = self::types();
		$terms = array();
		foreach ( array(
			'cat_slug' => 'product_cat',
			'tag_slug' => 'product_tag',
		) as $key => $taxonomy ) {
			if ( isset( $filters[ $key ] ) ) {
				// A well-formed slug without a term selects nothing.
				$term = get_term_by( 'slug', $filters[ $key ], $taxonomy );
				if ( ! $term ) {
					return array(); }
				$terms[ $taxonomy ] = (int) $term->term_id;
			}
		}
		$args    = array(
			'type'    => $filters['wc_type'] ?? $types,
			'limit'   => 100,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'return'  => 'ids',
		);
		$matches = array();
		$batches = $ids ? array_chunk( array_keys( $ids ), 100 ) : array( null );
		foreach ( $batches as $batch ) {
			if ( null !== $batch ) {
				$args['include'] = $batch; }
			$args['page'] = 1;
			do {
				$page = wc_get_products( $args );
				foreach ( $page as $id ) {
					$id = (int) $id;
					if ( ! ProductAccess::canEdit( get_current_user_id(), $id ) ) {
						continue; }
					$product = wc_get_product( $id );
					if ( $product && self::matches( $product, $filters, $terms ) ) {
						$matches[ $id ] = true; }
				}
				++$args['page'];
				if ( ! wp_using_ext_object_cache() && wp_cache_supports( 'flush_runtime' ) && count( $page ) === 100 ) {
					wp_cache_flush_runtime(); }
			} while ( null === $batch && count( $page ) === 100 );
		}
		ksort( $matches, SORT_NUMERIC );
		return array_keys( $matches );
	}

	/** Whether the text holds only product IDs and their separators: digits, white space, commas and "、". */
	public static function idList( string $text ): bool {
		return strlen( $text ) <= 65536 && 1 === preg_match( '/\A[0-9\s,、]*\z/u', $text );
	}

	/** Whether a non-empty filter value has the form its filter accepts. */
	public static function valid( string $key, string $value ): bool {
		return match ( $key ) {
			// WordPress stores a term slug in this form, percent-encoded in lower case for Japanese names.
			'cat_slug', 'tag_slug' => '' !== $value && strlen( $value ) <= 600 && sanitize_title( $value ) === $value,
			'low', 'high' => 1 === preg_match( '/\A[0-9]{1,15}\z/', $value ),
			'stock' => in_array( $value, array( 'instock', 'outofstock', 'onbackorder' ), true ),
			'tax_group' => in_array( $value, array_merge( Transaction::TAXABLE_CATEGORIES, Transaction::NON_TAX_CATEGORIES, array( 'unassigned' ) ), true ),
			'wc_type' => in_array( $value, self::types(), true ),
			'all_products' => '1' === $value,
			default => false,
		};
	}

	/** @return list<string> */
	private static function types(): array {
		return array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) );
	}

	private static function matches( \WC_Product $product, array $filters, array $terms ): bool {
		$owner = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		foreach ( $terms as $taxonomy => $id ) {
			if ( ! has_term( $id, $taxonomy, $owner ) ) {
				return false; }
		}
		if ( isset( $filters['stock'] ) && $product->get_stock_status() !== $filters['stock'] ) {
			return false; }
		if ( isset( $filters['tax_group'] ) && ( CheckoutLineFacts::forProduct( $product )['category'] ?? 'unassigned' ) !== $filters['tax_group'] ) {
			return false; }
		if ( isset( $filters['low'] ) || isset( $filters['high'] ) ) {
			$price = $product->get_regular_price( 'edit' );
			if ( ! preg_match( '/\A([0-9]{1,15})(?:\.0+)?\z/', (string) $price, $amount ) ) {
				return false; }
			return (int) $amount[1] >= (int) ( $filters['low'] ?? 0 ) && (int) $amount[1] <= (int) ( $filters['high'] ?? 999999999999999 );
		}
		return true;
	}
}
