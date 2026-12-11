<?php
/**
 * Read Welcart's site-local SKU and order evidence tables.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\Welcart;

use DateTimeImmutable;
use InvalidArgumentException;
use TYStudio\TaxJP\Adapters\EcAdapterInterface;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use wpdb;

final class WelcartAdapter implements EcAdapterInterface {
	public function __construct( private readonly wpdb $db ) {}

	public static function available(): bool {
		return defined( 'USCES_VERSION' ) && function_exists( 'wel_get_order' );
	}

	private function offset( int $page, int $limit ): int {
		if ( $page < 1 || $limit < 1 || $limit > 100 || $page > intdiv( PHP_INT_MAX, $limit ) ) {
			throw new InvalidArgumentException( 'Invalid Welcart page.' );
		}
		return ( $page - 1 ) * $limit;
	}

	private function rows( string $query ): array {
		$rows = $this->db->get_results( $query, ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $rows;
	}

	private function skus( string $condition, array $args, int $limit, int $offset ): array {
		$args = array_merge( array( $this->db->prefix . 'usces_skus' ), $args, array( $limit, $offset ) );
		// The condition consists exclusively of internal SQL with prepared placeholders.
		$sql  = $this->db->prepare(
			'SELECT meta_id AS id, post_id, code AS sku, name, price, taxrate AS category FROM %i WHERE ' .
			$condition . ' ORDER BY meta_id ASC LIMIT %d OFFSET %d',
			$args
		);
		$rows = $this->rows( $sql );
		foreach ( $rows as &$row ) {
			$row['id']      = (int) $row['id'];
			$row['post_id'] = (int) $row['post_id'];
		}
		return $rows;
	}

	/** @param array<string,mixed> $filters Untrusted callers may pass unsupported ID selections. */
	public function products( int $page = 1, int $limit = 50, array $filters = array() ): array {
		$offset = $this->offset( $page, $limit );
		if ( array_diff_key(
			$filters,
			array(
				'ids'  => true,
				'type' => true,
			)
		) ||
			( array_key_exists( 'type', $filters ) && 'sku' !== $filters['type'] ) ) {
			throw new InvalidArgumentException( 'Invalid Welcart product filter.' );
		}
		if ( ! array_key_exists( 'ids', $filters ) ) {
			return $this->skus( '1=1', array(), $limit, $offset ); }
		$ids = $filters['ids'];
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) > 1000 ) {
			throw new InvalidArgumentException( 'Invalid Welcart SKU IDs.' );
		}
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'Invalid Welcart SKU ID.' ); }
		}
		if ( ! $ids ) {
			return array(); }
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return $this->skus( 'meta_id IN (' . $placeholders . ')', $ids, $limit, $offset );
	}

	public function productBySku( string $sku ): ?array {
		if ( ! preg_match( '/\A[^\x00-\x1F\x7F]{1,200}\z/u', $sku ) ) {
			throw new InvalidArgumentException( 'Invalid Welcart SKU.' ); }
		$rows = $this->skus( 'code = %s', array( $sku ), 2, 0 );
		return count( $rows ) === 1 ? $rows[0] : null;
	}

	public function orderIds( int $page = 1, int $limit = 50, ?DateTimeImmutable $createdFrom = null, ?DateTimeImmutable $createdUntil = null ): array {
		$offset = $this->offset( $page, $limit );
		if ( $createdFrom && $createdUntil && $createdFrom >= $createdUntil ) {
			throw new InvalidArgumentException( 'Invalid Welcart order interval.' );
		}
		$where = array( '1=1' );
		$args  = array( $this->db->prefix . 'usces_order' );
		foreach ( array( array( 'order_date >= %s', $createdFrom ), array( 'order_date < %s', $createdUntil ) ) as list( $predicate, $bound ) ) {
			if ( null === $bound ) {
				continue; }
			if ( '000000' !== $bound->format( 'u' ) ) {
				throw new InvalidArgumentException( 'Expected whole seconds.' ); }
			$where[] = $predicate;
			$args[]  = $bound->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		}
		$args[] = $limit;
		$args[] = $offset;
		$sql    = $this->db->prepare( 'SELECT ID FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY ID ASC LIMIT %d OFFSET %d', $args );
		return array_map( 'intval', array_column( $this->rows( $sql ), 'ID' ) );
	}

	public function order( int $id ): ?array {
		return $this->orderAfter( $id, 0 );
	}

	/** Continue a large order after the last displayed native cart row. */
	public function orderAfter( int $id, int $after ): ?array {
		if ( $id < 1 ) {
			return null; }
		if ( $after < 0 ) {
			throw new InvalidArgumentException( 'Invalid Welcart order cursor.' ); }
		$prefix = $this->db->prefix . 'usces_';
		$orders = $this->rows( $this->db->prepare( 'SELECT ID, order_date FROM %i WHERE ID = %d', $prefix . 'order', $id ) );
		if ( ! $orders ) {
			return null; }
		// Aggregate metadata by line so duplicate or missing evidence never acquires an inferred tax rate.
		$sql       = $this->db->prepare(
			"SELECT l.cart_id, l.item_name, l.sku_code, l.price, l.quantity, l.tax,
			        COUNT(m.cartmeta_id) AS evidence_count, MIN(m.meta_key) AS category,
			        MIN(LEFT(m.meta_value, 32)) AS rate, MAX(CHAR_LENGTH(m.meta_value)) AS rate_length
			 FROM %i l LEFT JOIN %i m ON m.cart_id = l.cart_id AND m.meta_type = 'taxrate'
			 WHERE l.order_id = %d AND l.cart_id > %d
			 GROUP BY l.cart_id, l.item_name, l.sku_code, l.price, l.quantity, l.tax
			 ORDER BY l.cart_id ASC LIMIT 101",
			$prefix . 'ordercart',
			$prefix . 'ordercart_meta',
			$id,
			$after
		);
		$lines     = $this->rows( $sql );
		$truncated = count( $lines ) > 100;
		if ( $truncated ) {
			array_pop( $lines ); }
		foreach ( $lines as &$line ) {
			$count          = (int) $line['evidence_count'];
			$valid          = 1 === $count && (int) $line['rate_length'] <= 32 &&
				in_array( $line['category'], array( 'standard', 'reduced' ), true ) &&
				is_string( $line['rate'] ) && preg_match( '/\A(?:100(?:\.0+)?|[0-9]{1,2}(?:\.[0-9]+)?)\z/D', $line['rate'] );
			$line['status'] = $valid ? 'recorded' : ( 0 === $count ? 'missing' : 'ambiguous' );
			if ( ! $valid ) {
				$line['category'] = null;
				$line['rate']     = null; }
			unset( $line['evidence_count'], $line['rate_length'] );
		}
		return array(
			'id'         => $id,
			'local_date' => $orders[0]['order_date'],
			'lines'      => $lines,
			'truncated'  => $truncated,
		);
	}
}
