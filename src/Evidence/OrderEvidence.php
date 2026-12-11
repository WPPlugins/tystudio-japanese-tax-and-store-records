<?php
/**
 * Append the tax facts WooCommerce actually saved, independently of any tax ruling by this plugin.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Evidence;

use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\WooCommerceAdapter;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;

final class OrderEvidence {
	public static function register(): void {
		// Plugin updates do not rerun activation. Upgrade before any WC checkout
		// transaction. Lazy calls below also cover sites switched within a request.
		try {
			Schema::ensure();
		} catch ( Throwable $error ) {
			// The order screen can report database trouble without stopping purchases.
		}
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'onCheckout' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'onCheckout' ), 20 );
	}

	/** Never turn a bookkeeping failure into a retry of the customer's payment. */
	public static function onCheckout( WC_Order $order ): void {
		try {
			if ( self::canRecord( $order ) ) {
				self::append( $order->get_id(), 'wc_checkout', self::pending( $order->get_id() ) );
			}
		} catch ( Throwable $error ) {
			// The order screen checks the table independently and offers a dated follow-up.
			try {
				wc_get_logger()->warning( 'Could not capture tax evidence for order ' . $order->get_id(), array( 'source' => 'tystudio-japanese-tax-and-store-records' ) );
			} catch ( Throwable $logging_error ) {
				// Logging uses shop-configured handlers and must not interrupt checkout either.
			}
		}
	}

	public static function onReview( WC_Order $order, string $basis ): void {
		$rows = self::pending( $order->get_id() );
		if ( ! $rows ) {
			return;
		}
		if ( ! hash_equals( self::basis( $rows ), $basis ) ) {
			throw new DomainException( 'stale' );
		}
		self::append( $order->get_id(), 'wc_order_review', $rows );
	}

	public static function basis( array $rows ): string {
		return hash( 'sha256', json_encode( $rows, JSON_THROW_ON_ERROR ) );
	}

	public static function canRecord( WC_Order $order ): bool {
		return $order->get_id() > 0 && 'shop_order' === $order->get_type()
			&& ! $order->has_status( array( 'checkout-draft', 'auto-draft', 'trash' ) );
	}

	/** Keep only identifiers, classifications, amounts and explicitly recorded dates. */
	public static function lineInputs( array $order, int $lineId ): array {
		$line              = $order['lines'][ $lineId ];
		$facts             = array_intersect_key( $line, array_flip( array( 'product_id', 'variation_id', 'category', 'transaction_type', 'wc_tax_class', 'quantity', 'subtotal', 'total' ) ) );
		$facts['currency'] = $order['currency'];
		$facts['dates']    = array_intersect_key( $order['dates'] ?? array(), array_flip( array( 'terms_presented_at', 'applied_at', 'contract_at', 'paid_at' ) ) );
		$facts['rates']    = array();
		if ( isset( $order['ancillary_rate_digest'] ) ) {
			$facts['ancillary_rate_digest'] = $order['ancillary_rate_digest'];
		}
		$purchase_rates = array();
		foreach ( $order['tax_lines'] as $item_id => $tax ) {
			if ( isset( $tax['purchase_rate_digest'] ) ) {
				$purchase_rates[ (int) $item_id ] = $tax['purchase_rate_digest'];
			}
		}
		if ( $purchase_rates ) {
			ksort( $purchase_rates, SORT_NUMERIC );
			$facts['purchase_rates'] = $purchase_rates;
		}
		foreach ( array_keys( $line['taxes'] + $line['subtotal_taxes'] ) as $rate_id ) {
			$tax_items = array();
			$id        = is_int( $rate_id ) && $rate_id > 0 ? $rate_id : null;
			foreach ( $order['tax_lines'] as $item_id => $tax ) {
				if ( null !== $id && (string) $id === (string) $tax['rate_id'] ) {
					$tax_items[] = array(
						'order_tax_item_id' => (int) $item_id,
						'rate_percent'      => $tax['rate_percent'],
					);
				}
			}
			$facts['rates'][] = array(
				'rate_id'   => $id,
				'subtotal'  => $line['subtotal_taxes'][ $rate_id ] ?? null,
				'total'     => $line['taxes'][ $rate_id ] ?? null,
				'tax_items' => $tax_items,
			);
		}
		return $facts;
	}

	/** Return the specific line IDs and current stored facts offered for a later observation. */
	public static function pending( int $id ): array {
		global $wpdb;
		Schema::ensure();
		$saved = CheckedRead::run( static fn() => ( new WooCommerceAdapter() )->order( $id ) );
		if ( null === $saved ) {
			throw new RuntimeException( 'Could not read the saved order.' );
		}
		$table    = $wpdb->prefix . 'tytj_evidence';
		$previous = $wpdb->suppress_errors( true );
		try {
			$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT line_key FROM %i WHERE order_id = %d AND capture_key IS NOT NULL', $table, $id ) );
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			$known   = array_fill_keys( $existing, true );
			$pending = array();
			foreach ( array_keys( $saved['lines'] ) as $line_id ) {
				if ( ! isset( $known[ $line_id ] ) ) {
					$pending[ $line_id ] = self::lineInputs( $saved, (int) $line_id );
				}
			}
			return $pending;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	private static function append( int $id, string $source, array $pending ): void {
		global $wpdb;
		$table    = $wpdb->prefix . 'tytj_evidence';
		$now      = ( new Clock() )->now()->format( 'Y-m-d H:i:s' );
		$previous = $wpdb->suppress_errors( true );
		try {
			foreach ( $pending as $line_id => $facts ) {
				$key      = hash( 'sha256', 'wc:' . $id . ':' . $line_id );
				$inserted = $wpdb->insert(
					$table,
					array(
						'order_id'     => $id,
						'line_key'     => (string) $line_id,
						'capture_key'  => $key,
						'category'     => $facts['category'] ?? 'unknown',
						'rate'         => null,
						'reason_code'  => $source,
						'qa_ref'       => null,
						'pack_version' => '',
						'inputs'       => json_encode( $facts, JSON_THROW_ON_ERROR ),
						'resolved_at'  => $now,
					)
				);
				if ( false === $inserted ) {
					$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE capture_key = %s', $table, $key ) );
					PinnedWpdb::requireSuccessfulRead( $wpdb );
					if ( ! $existing ) {
						throw new RuntimeException( 'Could not persist the evidence.' ); }
				}
			}
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Read original checkout observations and explicit later reviews in capture order. */
	public static function read( int $orderId ): array {
		global $wpdb;
		Schema::ensure();
		$previous = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT line_key, rate, qa_ref, reason_code, inputs, resolved_at FROM %i WHERE order_id = %d AND capture_key IS NOT NULL ORDER BY id ASC',
					$wpdb->prefix . 'tytj_evidence',
					$orderId
				),
				ARRAY_A
			);
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			if ( ! is_array( $rows ) ) {
				throw new RuntimeException( 'Cannot read stored evidence.' );
			}
			foreach ( $rows as &$row ) {
				$row['inputs'] = json_decode( $row['inputs'], true, 16, JSON_THROW_ON_ERROR );
			}
			return $rows;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
