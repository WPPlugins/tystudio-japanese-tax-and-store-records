<?php
/** Append confirmed delivery and receipt facts without recalculating a WooCommerce order. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use WC_Order_Item_Product;
use wpdb;

final class FulfillmentStore {
	public const PAGE_SIZE = 50;

	public function __construct( private wpdb $db, private Clock $clock ) {}

	/** An atomic append with a unique line revision protects concurrent staff submissions. */
	public function append( int $orderId, int $lineId, string $kind, string $day, int $value, string $requestId, int $actor, ?string $expectedBasis = null ): int {
		if ( $value < 1 || $actor < 1 || ! in_array( $kind, array( 'receipt', 'delivery' ), true ) || ! wp_is_uuid( $requestId, 4 ) ) {
			throw new DomainException( 'invalid_value' );
		}
		$now = $this->clock->now();
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $parts )
			|| (int) $parts[1] < 1000 || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
			|| $day > $now->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' ) ) {
			throw new DomainException( 'invalid_date' );
		}
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		$table = $this->db->prefix . 'tytj_fulfillment';
		$prior = $this->db->suppress_errors( true );
		try {
			for ( $attempt = 0; $attempt < 5; ++$attempt ) {
				$latest = $this->row(
					$this->db->prepare(
						"SELECT entry_seq,delivered,received FROM {$table} WHERE order_id=%d AND line_id=%d ORDER BY entry_seq DESC LIMIT 1",
						$orderId,
						$lineId
					)
				);
				// Check idempotency after the state read, including a duplicate that just committed.
				$existing = $this->row( $this->db->prepare( "SELECT * FROM {$table} WHERE request_id=%s", $requestId ) );
				if ( $existing ) {
					if ( $orderId !== (int) $existing['order_id'] || $lineId !== (int) $existing['line_id'] || $kind !== $existing['kind']
						|| $value !== (int) $existing['units'] || $day !== $existing['occurred_date_jst'] || $actor !== (int) $existing['user_id'] ) {
						throw new DomainException( 'request_conflict' );
					}
					return (int) $existing['id'];
				}
				// Reload Woo's current facts on every retry. An already committed request above
				// keeps its original result even if the order has since been edited.
				$order = $orderId > 0 ? wc_get_order( $orderId ) : false;
				$item  = $order instanceof WC_Order && 'shop_order' === $order->get_type() ? ( $order->get_items( 'line_item' )[ $lineId ] ?? null ) : null;
				if ( ! $item instanceof WC_Order_Item_Product || $lineId !== $item->get_id() || $orderId !== $item->get_order_id( 'edit' ) ) {
					throw new DomainException( 'unknown_line' );
				}
				$version   = (int) ( $latest['entry_seq'] ?? 0 ) + 1;
				$delivered = (int) ( $latest['delivered'] ?? 0 );
				$received  = (int) ( $latest['received'] ?? 0 );
				$quantity  = self::integer( (string) $item->get_quantity( 'edit' ) );
				$gross     = self::lineGross( $order, $item );
				$limit     = 'receipt' === $kind ? $gross : $quantity;
				$booked    = 'receipt' === $kind ? $received : $delivered;
				if ( null !== $expectedBasis && ! hash_equals( self::basis( $kind, $order, $item, $booked ), $expectedBasis ) ) {
					throw new DomainException( 'line_changed' );
				}
				if ( null === $limit ) {
					throw new DomainException( 'receipt' === $kind ? 'unsupported_receipt' : 'unsupported_quantity' );
				}
				if ( $value > $limit - $booked ) {
					throw new DomainException( 'above_balance' );
				}
				// Keep the capacity and cumulative facts observed at confirmation in the same immutable row.
				$row = array(
					'order_id'          => $orderId,
					'line_id'           => $lineId,
					'entry_seq'         => $version,
					'request_id'        => $requestId,
					'kind'              => $kind,
					'occurred_date_jst' => $day,
					'units'             => $value,
					'delivered'         => $delivered + ( 'delivery' === $kind ? $value : 0 ),
					'received'          => $received + ( 'receipt' === $kind ? $value : 0 ),
					'ordered_qty'       => $quantity,
					'gross_yen'         => $gross,
					'user_id'           => $actor,
					'recorded_at'       => $now->format( 'Y-m-d H:i:s' ),
				);
				if ( 'delivery' === $kind ) {
					$proof = DeliveryRateEvidence::capture( $order, $item, $day, $row['recorded_at'] );
					$added = $this->db->query(
						$this->db->prepare(
							'INSERT INTO %i (order_id,line_id,entry_seq,request_id,kind,occurred_date_jst,units,delivered,received,ordered_qty,gross_yen,user_id,recorded_at,rate_evidence)
						SELECT %d,%d,%d,%s,%s,%s,%d,%d,%d,NULLIF(%d,-1),NULLIF(%d,-1),%d,%s,%s
						WHERE COALESCE((SELECT MAX(id) FROM %i WHERE setting_key=%s),0)=%d',
							$table,
							$orderId,
							$lineId,
							$version,
							$requestId,
							$kind,
							$day,
							$value,
							$row['delivered'],
							$row['received'],
							$quantity ?? -1,
							$gross ?? -1,
							$actor,
							$row['recorded_at'],
							$proof['json'],
							$this->db->prefix . 'tytj_changelog',
							'rate_periods',
							$proof['revision']
						)
					);
					if ( 0 === $added ) {
						// A merchant changed the rules between observation and insert. Retry the entire capture.
						continue;
					}
				} else {
					$added = $this->db->insert( $table, $row );
				}
				if ( 1 === $added ) {
					return (int) $this->db->insert_id;
				}
				// In autocommit mode a duplicate UUID or revision becomes visible on the next read.
				// A full table, permission failure or broken connection is a storage failure.
				$collision = $this->row(
					$this->db->prepare(
						"SELECT id FROM {$table} WHERE (order_id=%d AND line_id=%d AND entry_seq=%d) OR request_id=%s LIMIT 1",
						$orderId,
						$lineId,
						$version,
						$requestId
					)
				);
				if ( ! $collision ) {
					throw new RuntimeException( 'Fulfillment recording failed.' );
				}
			}
			throw new DomainException( 'busy' );
		} finally {
			$this->db->suppress_errors( $prior );
		}
	}

	private function row( string $sql ): ?array {
		$row = $this->db->get_row( $sql, ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $row;
	}

	/** Fetch one bounded page plus a marker for an older page. */
	public function history( int $orderId, int $before = 0 ): array {
		Schema::ensure();
		$table  = $this->db->prefix . 'tytj_fulfillment';
		$cursor = $before > 0 ? $this->db->prepare( ' AND id<%d', $before ) : '';
		$rows   = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$table} WHERE order_id=%d{$cursor} ORDER BY id DESC LIMIT %d",
				$orderId,
				self::PAGE_SIZE + 1
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $rows;
	}

	/** Return cumulative facts even when this line falls outside the current history page. */
	public function balances( int $orderId ): array {
		Schema::ensure();
		$table = $this->db->prefix . 'tytj_fulfillment';
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT line_id,MAX(delivered) AS delivered,MAX(received) AS received FROM {$table} WHERE order_id=%d GROUP BY line_id",
				$orderId
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return array_column( $rows, null, 'line_id' );
	}

	public static function integer( string $digits ): ?int {
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $digits ) || (string) (int) $digits !== $digits ) {
			return null;
		}
		return (int) $digits;
	}

	/** Identify the saved line facts displayed to the person confirming this event. */
	public static function basis( string $kind, WC_Order $order, WC_Order_Item_Product $item, int $booked = 0 ): string {
		$facts = array(
			$booked,
			$order->get_currency( 'edit' ),
			$item->get_product_id( 'edit' ),
			$item->get_variation_id( 'edit' ),
			$item->get_name( 'edit' ),
			(string) $item->get_quantity( 'edit' ),
		);
		if ( 'receipt' === $kind ) {
			$facts[] = self::lineGross( $order, $item );
		}
		return hash( 'sha256', (string) wp_json_encode( $facts, JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	/** Add the stored net and tax as exact decimals, accepting only a whole-yen nonnegative result. */
	public static function lineGross( WC_Order $order, WC_Order_Item_Product $item ): ?int {
		if ( 'JPY' !== $order->get_currency( 'edit' ) ) {
			return null;
		}
		$net = explode( '.', (string) $item->get_total( 'edit' ) );
		$tax = explode( '.', (string) $item->get_total_tax( 'edit' ) );
		$a   = self::integer( $net[0] );
		$b   = self::integer( $tax[0] );
		if ( null === $a || null === $b || $a > PHP_INT_MAX - $b || count( $net ) > 2 || count( $tax ) > 2 ) {
			return null;
		}
		$fraction = $net[1] ?? '';
		$other    = $tax[1] ?? '';
		if ( ( '' !== $fraction && ! ctype_digit( $fraction ) ) || ( '' !== $other && ! ctype_digit( $other ) ) ) {
			return null;
		}
		$carry = 0;
		for ( $i = max( strlen( $fraction ), strlen( $other ) ) - 1; $i >= 0; --$i ) {
			$sum = (int) ( $fraction[ $i ] ?? 0 ) + (int) ( $other[ $i ] ?? 0 ) + $carry;
			if ( 0 !== $sum % 10 ) {
				return null;
			}
			$carry = intdiv( $sum, 10 );
		}
		$whole = $a + $b;
		return $whole > PHP_INT_MAX - $carry ? null : $whole + $carry;
	}
}
