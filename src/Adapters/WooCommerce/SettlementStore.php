<?php
/** An append-only record of staff authorizations and separately verified movements of funds. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use WC_Order_Item_Product;
use wpdb;

final class SettlementStore {
	public function __construct( private wpdb $db, private Clock $clock ) {}

	public static function authorize( int $orderId ): void {
		if ( $orderId < 1 || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $orderId ) ) {
			throw new DomainException( 'permission' );
		}
	}

	/** Woo's order total is a comparison figure. Only a person can attest the actual receipts. */
	private function order_facts( int $id ): array {
		return CheckedRead::run(
			function () use ( $id ): array {
				$order = wc_get_order( $id );
				if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
					throw new DomainException( 'order' ); }
				$lines = array();
				foreach ( $order->get_items() as $item ) {
					if ( ! $item instanceof WC_Order_Item_Product ) {
						throw new DomainException( 'order' ); }
					$lines[ $item->get_id() ] = array(
						'quantity'       => (string) $item->get_quantity( 'edit' ),
						'product'        => $item->get_product_id( 'edit' ),
						'variation'      => $item->get_variation_id( 'edit' ),
						'net'            => (string) $item->get_total( 'edit' ),
						'tax'            => (string) $item->get_total_tax( 'edit' ),
						'taxes'          => $item->get_taxes( 'edit' ),
						'classification' => CheckoutLineFacts::read( $item ),
					);
				}
				$refunds = array();
				foreach ( $order->get_refunds() as $refund ) {
					$refunds[ $refund->get_id() ] = (string) $refund->get_amount( 'edit' ); }
				ksort( $lines );
				ksort( $refunds );
				return array(
					'order_id'    => $id,
					'currency'    => $order->get_currency( 'edit' ),
					'status'      => $order->get_status( 'edit' ),
					'paid_at'     => $order->get_date_paid( 'edit' )?->getTimestamp(),
					'order_total' => (string) $order->get_total( 'edit' ),
					'shipping'    => (string) $order->get_shipping_total( 'edit' ),
					'discount'    => (string) $order->get_discount_total( 'edit' ),
					'tax'         => (string) $order->get_total_tax( 'edit' ),
					'customer_id' => $order->get_customer_id( 'edit' ),
					'lines'       => $lines,
					'refunds'     => $refunds,
				);
			}
		);
	}

	private function row( string $sql ): ?array {
		$row = $this->db->get_row( $sql, ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $row;
	}

	private static function json( array $data ): string {
		return json_encode( $data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
	}

	public function view( int $id ): array {
		self::authorize( $id );
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		$table     = $this->db->prefix . 'tytj_settlements';
		$latest    = $this->row( $this->db->prepare( 'SELECT id,revision,event,paid,net,target,detail FROM %i WHERE order_id=%d ORDER BY revision DESC LIMIT 1', $table, $id ) );
		$confirmed = $this->row( $this->db->prepare( 'SELECT id,paid,target FROM %i WHERE order_id=%d AND event=%s ORDER BY revision DESC LIMIT 1', $table, $id, 'confirmed' ) );
		$facts     = $this->order_facts( $id );
		$balances  = ( new FulfillmentStore( $this->db, $this->clock ) )->balances( $id );
		ksort( $balances );
		$facts['fulfillment'] = $balances;
		$eligible             = 'JPY' === $facts['currency'] && null !== $facts['paid_at'] && (bool) $facts['lines']
			&& ! array_diff_key( $balances, $facts['lines'] ) && in_array( $facts['status'], array( 'processing', 'completed', 'refunded' ), true );
		foreach ( $facts['lines'] as $line_id => $line ) {
			$quantity = FulfillmentStore::integer( $line['quantity'] );
			$eligible = $eligible && null !== $quantity && $quantity > 0 && (int) ( $balances[ $line_id ]['delivered'] ?? 0 ) === $quantity;
		}
		$revision = (int) ( $latest['revision'] ?? 0 );
		return array(
			'latest'    => $latest,
			'confirmed' => $confirmed,
			'eligible'  => $eligible,
			'facts'     => $facts,
			'basis'     => hash( 'sha256', self::json( array( get_current_blog_id(), $revision, $facts ) ) ),
		);
	}

	private static function decision( array $view, array $data, string $basis ): array {
		if ( ! hash_equals( $view['basis'], $basis ) ) {
			throw new DomainException( 'changed' ); }
		$event  = $data['event'] ?? '';
		$detail = $data['detail'] ?? '';
		if ( ! is_string( $detail ) || '' === trim( $detail ) || strlen( $detail ) > 600 || sanitize_text_field( $detail ) !== $detail ) {
			throw new DomainException( 'detail' ); }
		$latest = $view['latest'];
		$open   = 'approved' === ( $latest['event'] ?? '' );
		if ( 'approved' === $event && ! $open ) {
			if ( ! $view['eligible'] ) {
				throw new DomainException( 'ineligible' ); }
			$amounts = array();
			foreach ( array( 'paid', 'net', 'target' ) as $field ) {
				$value  = $data[ $field ] ?? null;
				$amount = is_string( $value ) ? FulfillmentStore::integer( $value ) : null;
				if ( null === $amount ) {
					throw new DomainException( 'amount' ); }
				$amounts[ $field ] = $amount;
			}
			$confirmed = $view['confirmed'];
			if ( $confirmed && ( $amounts['paid'] !== (int) $confirmed['paid'] || $amounts['net'] !== (int) $confirmed['target'] ) ) {
				throw new DomainException( 'balance_changed' ); }
			if ( 0 === $amounts['paid'] || ( ! $confirmed && $amounts['net'] > $amounts['paid'] ) ) {
				throw new DomainException( 'amount' ); }
			if ( $amounts['net'] === $amounts['target'] ) {
				throw new DomainException( 'balanced' ); }
		} elseif ( $open && in_array( $event, array( 'confirmed', 'voided' ), true ) ) {
			$amounts = array(
				'paid'   => (int) $latest['paid'],
				'net'    => (int) $latest['net'],
				'target' => (int) $latest['target'],
			);
		} else {
			throw new DomainException( 'state' );
		}
		return $amounts + array(
			'event'  => $event,
			'detail' => $detail,
			'delta'  => $amounts['target'] - $amounts['net'],
		);
	}

	public function review( int $id, array $data, string $basis ): array {
		return self::decision( $this->view( $id ), $data, $basis );
	}

	/** Bind precisely the staff inputs that can affect an append. */
	public static function inputs( array $data ): array {
		$result = array();
		foreach ( array( 'event', 'paid', 'net', 'target', 'detail' ) as $key ) {
			$result[ $key ] = isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
		}
		return $result;
	}

	public function record( int $id, array $data, string $basis, string $request ): int {
		self::authorize( $id );
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		if ( ! wp_is_uuid( $request, 4 ) ) {
			throw new DomainException( 'request' ); }
		$table    = $this->db->prefix . 'tytj_settlements';
		$actor    = get_current_user_id();
		$hash     = hash( 'sha256', self::json( array( get_current_blog_id(), $id, $actor, $basis, self::inputs( $data ) ) ) );
		$replay   = function () use ( $table, $request, $hash ): ?int {
			$row = $this->row( $this->db->prepare( 'SELECT id,request_hash FROM %i WHERE request_id=%s', $table, $request ) );
			if ( ! $row ) {
				return null; }
			if ( ! hash_equals( $row['request_hash'], $hash ) ) {
				throw new DomainException( 'conflict' ); }
			return (int) $row['id'];
		};
		$view     = $this->view( $id );
		$existing = $replay();
		if ( null !== $existing ) {
			return $existing; }
		$decision = self::decision( $view, $data, $basis );
		$revision = (int) ( $view['latest']['revision'] ?? 0 ) + 1;
		unset( $decision['delta'] );
		$before = self::json(
			array(
				'order'          => $view['facts'],
				'previous'       => $view['latest'],
				'last_confirmed' => $view['confirmed'],
			)
		);
		// The immutable before-image and the decision are persisted by the same indivisible insert.
		$previous = $this->db->suppress_errors( true );
		try {
			$added = $this->db->insert(
				$table,
				$decision + array(
					'order_id'     => $id,
					'revision'     => $revision,
					'request_id'   => $request,
					'request_hash' => $hash,
					'snapshot'     => $before,
					'user_id'      => $actor,
					'recorded_at'  => $this->clock->now()->format( 'Y-m-d H:i:s' ),
				)
			);
			if ( 1 === $added ) {
				return (int) $this->db->insert_id; }
			$existing = $replay();
			if ( null !== $existing ) {
				return $existing; }
			if ( $this->row( $this->db->prepare( 'SELECT id FROM %i WHERE order_id=%d AND revision=%d', $table, $id, $revision ) ) ) {
				throw new DomainException( 'changed' ); }
			throw new RuntimeException( 'The settlement entry could not be saved.' );
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/** A cursor page, plus one row to indicate whether older records exist. */
	public function history( int $id, int $before = PHP_INT_MAX ): array {
		self::authorize( $id );
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT revision,event,paid,net,target,detail,user_id,recorded_at FROM %i WHERE order_id=%d AND revision<%d ORDER BY revision DESC LIMIT 26',
				$this->db->prefix . 'tytj_settlements',
				$id,
				$before
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $rows;
	}
}
