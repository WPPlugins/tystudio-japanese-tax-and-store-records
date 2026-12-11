<?php
/**
 * Read the catalog and historical orders through WooCommerce's data stores.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use TYStudio\TaxJP\Adapters\EcAdapterInterface;
use TYStudio\TaxJP\Core\Transaction;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;
use WC_Product;

final class WooCommerceAdapter implements EcAdapterInterface {
	public static function available(): bool {
		return function_exists( 'wc_get_products' ) && function_exists( 'wc_get_orders' ) && did_action( 'woocommerce_init' ) > 0;
	}

	public function products( int $page = 1, int $limit = 50, array $filters = array() ): array {
		$args  = $this->page_arguments( $page, $limit );
		$types = array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) );
		if ( array_diff_key(
			$filters,
			array(
				'ids'  => true,
				'type' => true,
			)
		) ) {
			throw new InvalidArgumentException( 'Unknown product filter.' );
		}
		if ( array_key_exists( 'type', $filters ) && ! in_array( $filters['type'], $types, true ) ) {
			throw new InvalidArgumentException( 'Unknown product type.' );
		}
		$args['type'] = $filters['type'] ?? $types;
		if ( array_key_exists( 'ids', $filters ) ) {
			$ids = $filters['ids'];
			if ( ! is_array( $ids ) || ! array_is_list( $ids ) ) {
				throw new InvalidArgumentException( 'Expected a list of product IDs.' );
			}
			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					throw new InvalidArgumentException( 'Invalid product ID.' );
				}
			}
			// WooCommerce treats an empty include list as unrestricted.
			if ( array() === $ids ) {
				return array();
			}
			$args['include'] = $ids;
		}
		return array_map( array( $this, 'productRecord' ), wc_get_products( $args ) );
	}

	public function productBySku( string $sku ): ?array {
		if ( '' === $sku ) {
			return null;
		}
		// WooCommerce stores a SKU in a varchar(100) lookup column.
		if ( ! preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/u', $sku ) ) {
			throw new InvalidArgumentException( 'Invalid WooCommerce SKU.' );
		}
		$native = 'WC_Product_Data_Store_CPT' === \WC_Data_Store::load( 'product' )->get_current_class_name();
		$id     = $native ? self::uniqueSkuId( $sku ) : wc_get_product_id_by_sku( $sku );
		// wc_get_product(0) may resolve the current post instead.
		$product = $id ? wc_get_product( $id ) : false;
		return $product instanceof WC_Product ? $this->productRecord( $product ) : null;
	}

	/** Read at most two native matches. For an approved write, lock the index range on its existing transaction. */
	public static function uniqueSkuId( string $sku, bool $forUpdate = false ): ?int {
		if ( 'WC_Product_Data_Store_CPT' !== \WC_Data_Store::load( 'product' )->get_current_class_name() ) {
			return null; }
		global $wpdb;
		// The write worker uses InnoDB REPEATABLE READ. Start at the SKU index so another
		// transaction cannot introduce a second matching ID between the check and the save.
		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		if ( $forUpdate ) {
			$matches = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT posts.ID FROM %i AS lookup FORCE INDEX (sku) STRAIGHT_JOIN %i AS posts ON posts.ID = lookup.product_id
				WHERE lookup.sku = %s AND posts.post_type IN ('product','product_variation') AND posts.post_status <> 'trash'
				ORDER BY lookup.product_id LIMIT 2 FOR UPDATE",
					$table,
					$wpdb->posts,
					$sku
				)
			);
		} else {
			$matches = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT posts.ID FROM %i AS lookup INNER JOIN %i AS posts ON posts.ID = lookup.product_id
				WHERE lookup.sku = %s AND posts.post_type IN ('product','product_variation') AND posts.post_status <> 'trash'
				ORDER BY lookup.product_id LIMIT 2",
					$table,
					$wpdb->posts,
					$sku
				)
			);
		}
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return count( $matches ) === 1 ? (int) $matches[0] : null;
	}

	public function orderIds( int $page = 1, int $limit = 50, ?DateTimeImmutable $createdFrom = null, ?DateTimeImmutable $createdUntil = null, ?int $afterId = null, ?int $throughId = null, string $type = 'shop_order' ): array {
		if ( ! in_array( $type, array( 'shop_order', 'shop_order_refund' ), true ) ) {
			throw new InvalidArgumentException( 'Unsupported order record type.' );
		}
		$args           = $this->page_arguments( $page, $limit );
		$args['type']   = $type;
		$args['return'] = 'ids';
		// Both Woo stores accept UTC epoch seconds. Their range expression includes both ends.
		foreach ( array( $createdFrom, $createdUntil ) as $bound ) {
			if ( $bound && '000000' !== $bound->format( 'u' ) ) {
				throw new InvalidArgumentException( 'Order time bounds need whole seconds.' );
			}
		}
		if ( $createdFrom && $createdUntil ) {
			if ( $createdFrom >= $createdUntil ) {
				throw new InvalidArgumentException( 'Invalid order creation interval.' );
			}
			$start = $createdFrom->getTimestamp();
			$end   = $createdUntil->getTimestamp() - 1;
			// Equal endpoints keep the indexed range comparison for a single second.
			// Woo treats the literal "0" on the left as an absent operand.
			$args['date_created'] = ( 0 === $start ? '00' : (string) $start ) . '...' . $end;
		} elseif ( $createdFrom ) {
			$args['date_created'] = '>=' . $createdFrom->getTimestamp();
		} elseif ( $createdUntil ) {
			$args['date_created'] = '<' . $createdUntil->getTimestamp();
		}
		if ( null === $afterId && null === $throughId ) {
			return self::query_ids( $args );
		}
		if ( null === $afterId || null === $throughId || $afterId < 0 || $throughId < $afterId || 1 !== $page ) {
			throw new InvalidArgumentException( 'Invalid order cursor.' );
		}
		if ( $afterId === $throughId ) {
			return array(); }
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['field_query'] = array(
				array(
					'field'   => 'id',
					'value'   => array( $afterId + 1, $throughId ),
					'compare' => 'BETWEEN',
					'type'    => 'UNSIGNED',
				),
			);
			return self::query_ids( $args );
		}
		// In the legacy store, scope the ID interval to this single Woo order query.
		$marker                    = wp_generate_uuid4();
		$args['tytj_order_cursor'] = $marker;
		$mark                      = static function ( array $wp, array $wc ) use ( $marker ): array {
			if ( ( $wc['tytj_order_cursor'] ?? null ) === $marker ) {
				$wp['tytj_order_cursor'] = $marker;
				$wp['suppress_filters']  = false;
			}
			return $wp;
		};
		$where                     = static function ( string $sql, \WP_Query $query ) use ( $marker, $afterId, $throughId ): string {
			global $wpdb;
			return $query->get( 'tytj_order_cursor' ) === $marker
				? $sql . $wpdb->prepare( ' AND %i.ID > %d AND %i.ID <= %d', $wpdb->posts, $afterId, $wpdb->posts, $throughId ) : $sql;
		};
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $mark, 10, 2 );
		add_filter( 'posts_where', $where, 10, 2 );
		try {
			return self::query_ids( $args );
		} finally {
			remove_filter( 'posts_where', $where );
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $mark );
		}
	}

	/** WooCommerce returns IDs for the explicit "ids" projection in both order data stores. */
	private static function query_ids( array $args ): array {
		/** @var list<int|numeric-string> $ids */
		$ids = CheckedRead::run( static fn() => wc_get_orders( array( 'return' => 'ids' ) + $args ) );
		return array_map( 'intval', $ids );
	}

	public function order( int $id ): ?array {
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $line_id => $line ) {
			if ( $line instanceof WC_Order_Item_Product ) {
				$taxes             = $line->get_taxes( 'edit' );
				$lines[ $line_id ] = array(
					'product_id'     => $line->get_product_id( 'edit' ),
					'variation_id'   => $line->get_variation_id( 'edit' ),
					'name'           => $line->get_name( 'edit' ),
					'quantity'       => $line->get_quantity( 'edit' ),
					'subtotal'       => (string) $line->get_subtotal( 'edit' ),
					'total'          => (string) $line->get_total( 'edit' ),
					'wc_tax_class'   => $line->get_tax_class( 'edit' ),
					'taxes'          => array_map( 'strval', $taxes['total'] ?? array() ),
					'subtotal_taxes' => array_map( 'strval', $taxes['subtotal'] ?? array() ),
				) + CheckoutLineFacts::read( $line );
			}
		}
		$tax_lines = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item_id => $line ) {
			if ( $line instanceof WC_Order_Item_Tax ) {
				$tax_lines[ $tax_item_id ] = array(
					'rate_id'      => $line->get_rate_id( 'edit' ),
					'rate_code'    => $line->get_rate_code( 'edit' ),
					'rate_percent' => RecordedAmounts::ratePercent( $line ),
					'total'        => (string) $line->get_tax_total( 'edit' ),
					'shipping_tax' => (string) $line->get_shipping_tax_total( 'edit' ),
				);
				$period                    = PurchaseRateEvidence::read( $line );
				if ( null !== $period ) {
					$tax_lines[ $tax_item_id ]['purchase_rate_digest'] = PurchaseRateEvidence::digest( $period );
				}
			}
		}
		$dates = array();
		foreach ( array( 'terms_presented_at', 'applied_at', 'contract_at', 'paid_at' ) as $field ) {
			$dates[ $field ] = $this->recorded_date( $order->get_meta( '_tytj_' . $field, true, 'edit' ) );
		}
		$created = $order->get_date_created( 'edit' );
		$paid    = $order->get_date_paid( 'edit' );
		return array(
			'id'                    => $order->get_id(),
			'status'                => $order->get_status( 'edit' ),
			'created_at'            => $created ? gmdate( DATE_ATOM, $created->getTimestamp() ) : null,
			'wc_paid_at'            => $paid ? gmdate( DATE_ATOM, $paid->getTimestamp() ) : null,
			'dates'                 => $dates,
			'currency'              => $order->get_currency( 'edit' ),
			'total'                 => (string) $order->get_total( 'edit' ),
			'has_rate_snapshot'     => $order->meta_exists( '_tytj_rate_snapshot' ),
			'lines'                 => $lines,
			'tax_lines'             => $tax_lines,
			'ancillary_rate_digest' => PurchaseRateEvidence::ancillaryDigest( $order ),
		);
	}

	/** Decode explicit timestamps of this plugin. SQL datetimes are UTC by the plugin storage contract. */
	private function recorded_date( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! preg_match( '/\A(?!0000)\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}|T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d))\z/', $value ) ) {
			return null;
		}
		$format = ' ' === $value[10] ? 'Y-m-d H:i:s' : DATE_ATOM;
		if ( str_ends_with( $value, 'Z' ) ) {
			$value = substr( $value, 0, -1 ) . '+00:00';
		}
		$date = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
		return $date && $date->format( $format ) === $value ? gmdate( DATE_ATOM, $date->getTimestamp() ) : null;
	}

	private function page_arguments( int $page, int $limit ): array {
		if ( $page < 1 || $limit < 1 || $limit > 100 || $page > intdiv( PHP_INT_MAX, $limit ) ) {
			throw new InvalidArgumentException( 'Invalid catalog or order page.' );
		}
		return array(
			'page'    => $page,
			'limit'   => $limit,
			'orderby' => 'ID',
			'order'   => 'ASC',
		);
	}

	/** Return the stored values of this exact product, including variations and locked writer reads. */
	public function productRecord( WC_Product $product ): array {
		$classification = CheckoutLineFacts::forProduct( $product );
		$price          = $product->get_price( 'edit' );
		$regular        = $product->get_regular_price( 'edit' );
		$sale           = $product->get_sale_price( 'edit' );
		$from           = $product->get_date_on_sale_from( 'edit' );
		$to             = $product->get_date_on_sale_to( 'edit' );
		return array(
			'id'                => $product->get_id(),
			'parent_id'         => $product->get_parent_id( 'edit' ),
			'type'              => $product->get_type(),
			'name'              => $product->get_name( 'edit' ),
			'sku'               => $product->get_sku( 'edit' ),
			'price'             => '' === $price ? null : (string) $price,
			'regular_price'     => '' === $regular ? null : (string) $regular,
			'sale_price'        => '' === $sale ? null : (string) $sale,
			'on_sale'           => $product->is_on_sale( 'edit' ),
			'date_on_sale_from' => $from ? gmdate( DATE_ATOM, $from->getTimestamp() ) : null,
			'date_on_sale_to'   => $to ? gmdate( DATE_ATOM, $to->getTimestamp() ) : null,
			'currency'          => (string) get_option( 'woocommerce_currency' ),
			'category'          => $classification['category'],
			'txn_type'          => $classification['transaction_type'],
			'wc_tax_status'     => $product->get_tax_status( 'edit' ),
			'wc_tax_class'      => $product->get_tax_class( 'edit' ),
		);
	}
}
