<?php
/** Add reviewed Woo rates with a transactional before-image and a durable undo receipt. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Audit\TaxRateCsv;
use TYStudio\TaxJP\Audit\TaxRateCsvPlan;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use wpdb;

final class TaxRateImport {
	private const PREFIX = 'tytj_rate_import_';

	/** Use a pinned transaction; on InnoDB serializable reads protect even empty class/location ranges. */
	private static function transaction( callable $work, bool $write = true, ?callable $on_result = null ): array {
		global $wpdb;
		PinnedWpdb::assertIdle( $wpdb );
		$db  = PinnedWpdb::borrow( $wpdb );
		$old = $db->suppress_errors( true );
		try {
			$mysql = PinnedWpdb::connection( $db ) instanceof \mysqli;
			if ( $mysql ) {
				self::success( $db->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) ); }
			self::success( $db->query( 'START TRANSACTION' ) );
			try {
				if ( $mysql ) {
					$engines = $db->get_col(
						$db->prepare(
							'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s)',
							$db->options,
							$db->prefix . 'woocommerce_tax_rates',
							$db->prefix . 'woocommerce_tax_rate_locations',
							$db->prefix . 'wc_tax_rate_classes'
						)
					);
					PinnedWpdb::requireSuccessfulRead( $db );
					if ( 4 !== count( $engines ) || array_diff( $engines, array( 'InnoDB' ) ) ) {
						throw new DomainException( 'engine' ); }
				}
				$result = $work( $db );
				if ( null !== $on_result ) {
					$on_result( $db, $result );
				}
				self::success( $db->query( 'COMMIT' ) );
			} catch ( Throwable $error ) {
				try {
					$db->query( 'ROLLBACK' ); } catch ( Throwable $cleanup ) {
					/* The lost session owns its rollback. */ }
					throw $error;
			}
		} finally {
			$db->suppress_errors( $old ); }
		// Replays also repair a cache invalidation interrupted after a successful commit.
		if ( $write ) {
			\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
		return $result;
	}

	private static function success( mixed $result ): void {
		if ( false === $result ) {
			throw new RuntimeException( 'rate_write' ); }
	}

	private static function one( mixed $result ): void {
		if ( 1 !== $result ) {
			throw new RuntimeException( 'rate_write' ); }
	}

	private static function option_name( string $receipt ): string {
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $receipt ) ) {
			throw new DomainException( 'stale' ); }
		return self::PREFIX . $receipt;
	}

	private static function read( wpdb $db, string $receipt ): ?array {
		$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $db->options, self::option_name( $receipt ) ) );
		PinnedWpdb::requireSuccessfulRead( $db );
		return null === $value ? null : json_decode( (string) $value, true, 64, JSON_THROW_ON_ERROR );
	}

	private static function save( wpdb $db, string $receipt, array $entry, bool $create = false ): void {
		$name  = self::option_name( $receipt );
		$value = json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( $create ) {
			self::one(
				$db->insert(
					$db->options,
					array(
						'option_name'  => $name,
						'option_value' => $value,
						'autoload'     => 'no',
					)
				)
			);
		} else {
			self::one( $db->update( $db->options, array( 'option_value' => $value ), array( 'option_name' => $name ) ) );
		}
	}

	public static function apply( string $slug, array $file, string $digest, string $request, int $actor, ?callable $onResult = null ): array {
		if ( $actor < 1 || ! preg_match( '/\A[a-f0-9]{32}\z/', $request ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) ) {
			throw new DomainException( 'stale' ); }
		$receipt = hash( 'sha256', implode( '|', array( $request, $actor, $digest ) ) );
		$events  = array();
		$result  = self::transaction(
			static function ( wpdb $db ) use ( $receipt, $slug, $file, $digest, $actor, &$events ): array {
				$old = self::read( $db, $receipt );
				if ( null !== $old ) {
					return $old['result']; }
				if ( '' !== $slug ) {
					$class = $db->get_var( $db->prepare( 'SELECT slug FROM %i WHERE slug=%s', $db->prefix . 'wc_tax_rate_classes', $slug ) );
					PinnedWpdb::requireSuccessfulRead( $db );
					if ( $slug !== $class ) {
						throw new DomainException( 'class' ); }
				}
				if ( count( $file ) > TaxRateCsv::MAX_ROWS ) {
					throw new DomainException( 'limit' ); }
				foreach ( $file as $index => $row ) {
					$file[ $index ] = TaxRateCsv::incoming( $row, $slug, $slug, $index + 2 ); }
				$records  = TaxRateTable::records( $db, $slug, $slug );
				$statuses = TaxRateCsvPlan::statuses( array_column( $records, 'row' ), $file );
				if ( ! hash_equals( $digest, TaxRateCsvPlan::digest( $slug, $file, $statuses ) ) || ! in_array( 'add', $statuses, true ) ) {
					throw new DomainException( 'stale' ); }
				$add   = array_values( array_intersect_key( $file, array_filter( $statuses, static fn( $v ) => 'add' === $v ) ) );
				$count = array_sum( array_column( $records, 'count' ) );
				foreach ( $add as $row ) {
					$count += max( 1, count( self::locations( $row ) ) ); }
				if ( $count > 5000 || count( $records ) + count( $add ) > TaxRateCsv::MAX_ROWS ) {
					throw new DomainException( 'limit' ); }
				$order = $records ? (int) max( array_column( $records, 'order' ) ) : -1;
				if ( $order >= PHP_INT_MAX - count( $add ) ) {
					throw new DomainException( 'limit' ); }
				$entry = array(
					'class'      => $slug,
					'actor'      => $actor,
					'created'    => ( new Clock() )->now()->format( 'Y-m-d H:i:s' ),
					'before'     => null,
					'additions'  => $add,
					'signatures' => array(),
					'result'     => array(
						'receipt' => $receipt,
						'ids'     => array(),
					),
				);
				self::save( $db, $receipt, $entry, true );
				foreach ( $add as $row ) {
					$rate                     = self::rate( $row, ++$order );
					$id                       = self::insert( $db, $rate, self::locations( $row ) );
					$entry['result']['ids'][] = $id;
					$events[ $id ]            = $rate;
				}
				$after = TaxRateTable::records( $db, $slug, $slug );
				foreach ( $entry['result']['ids'] as $i => $id ) {
					if ( ( $after[ $id ]['row'] ?? null ) !== $add[ $i ] ) {
						throw new RuntimeException( 'rate_write' ); }
					$entry['signatures'][ $id ] = $after[ $id ]['signature'];
					$entry['orders'][ $id ]     = $after[ $id ]['order'];
				}
				self::save( $db, $receipt, $entry );
				return $entry['result'];
			},
			true,
			$onResult
		);
		// Woo's optional REST cache and other integrations listen to native CRUD events.
		// Invoke them after commit, when rate and location data can safely be read.
		foreach ( $events as $id => $rate ) {
			do_action( 'woocommerce_tax_rate_added', $id, $rate ); }
		return $result;
	}

	private static function locations( array $row ): array {
		$locations = array();
		foreach ( array(
			2 => 'postcode',
			3 => 'city',
		) as $column => $type ) {
			if ( '' === $row[ $column ] ) {
				continue; }
			foreach ( explode( '; ', $row[ $column ] ) as $code ) {
				$locations[] = array(
					'location_code' => $code,
					'location_type' => $type,
				); }
		}
		return $locations;
	}

	private static function rate( array $row, int $order ): array {
		return array(
			'tax_rate_country'  => $row[0],
			'tax_rate_state'    => $row[1],
			'tax_rate'          => $row[4],
			'tax_rate_name'     => $row[5],
			'tax_rate_priority' => $row[6],
			'tax_rate_compound' => $row[7],
			'tax_rate_shipping' => $row[8],
			'tax_rate_class'    => $row[9],
			'tax_rate_order'    => $order,
		);
	}

	private static function insert( wpdb $db, array $rate, array $locations ): int {
		// TaxRateCsv refused any name, city or postcode this would change, so these calls only make the write safe on their own.
		$rate['tax_rate_name'] = sanitize_text_field( $rate['tax_rate_name'] );
		self::one( $db->insert( $db->prefix . 'woocommerce_tax_rates', $rate ) );
		$id = (int) $db->insert_id;
		foreach ( $locations as $location ) {
			$location['location_code'] = sanitize_text_field( $location['location_code'] );
			self::one( $db->insert( $db->prefix . 'woocommerce_tax_rate_locations', $location + array( 'tax_rate_id' => $id ) ) );
		}
		return $id;
	}

	private static function undo_plan( wpdb $db, string $receipt, array $entry ): array {
		$rows    = array();
		$ids     = array();
		$records = TaxRateTable::records( $db, '', '', $entry['result']['ids'] );
		foreach ( $entry['result']['ids'] as $index => $id ) {
			$remove = ( $records[ $id ]['signature'] ?? null ) === $entry['signatures'][ $id ];
			if ( $remove ) {
				$ids[] = $id; }
			$rows[] = array(
				'id'     => $id,
				'remove' => $remove,
				'check'  => $remove ? 'matches' : ( isset( $records[ $id ] ) ? 'different' : 'absent' ),
				'row'    => $entry['additions'][ $index ],
			);
		}
		return array(
			'rows'   => $rows,
			'ids'    => $ids,
			'remove' => count( $ids ),
			'keep'   => count( $rows ) - count( $ids ),
			'digest' => hash( 'sha256', json_encode( array( $receipt, $ids ), JSON_THROW_ON_ERROR ) ),
		);
	}

	/** Recheck the IDs created by this particular import, even after restoration or a local edit. */
	public static function inspectedRows( string $receipt, bool $restoration ): array {
		return self::transaction(
			static function ( wpdb $db ) use ( $receipt, $restoration ): array {
				$entry = self::read( $db, $receipt );
				if ( ! $entry ) {
					throw new DomainException( 'stale' );
				}
				return self::recorded_rows( $db, $receipt, $entry, $restoration );
			},
			false
		);
	}

	private static function recorded_rows( wpdb $db, string $receipt, array $entry, bool $restoration ): array {
		$removed = array_fill_keys( $entry['undo_ids'] ?? array(), true );
		$rows    = self::undo_plan( $db, $receipt, $entry )['rows'];
		foreach ( $rows as &$row ) {
			$row['state'] = $restoration ? ( isset( $removed[ $row['id'] ] ) ? 'removed' : 'kept' ) : 'added';
			unset( $row['remove'] );
		}
		return $rows;
	}

	public static function previewUndo( string $receipt, bool $includeCompleted = false ): array {
		return self::transaction(
			static function ( wpdb $db ) use ( $receipt, $includeCompleted ): array {
				$entry = self::read( $db, $receipt );
				if ( $includeCompleted && isset( $entry['undo'] ) ) {
					return array( 'restored_rows' => self::recorded_rows( $db, $receipt, $entry, true ) );
				}
				if ( ! $entry || isset( $entry['undo'] ) ) {
					throw new DomainException( 'stale_undo' ); }
				return self::undo_plan( $db, $receipt, $entry );
			},
			false
		);
	}

	public static function undo( string $receipt, int $actor, string $digest, ?callable $onResult = null ): array {
		if ( $actor < 1 ) {
			throw new DomainException( 'stale' ); }
		$events = array();
		$result = self::transaction(
			static function ( wpdb $db ) use ( $receipt, $actor, $digest, &$events ): array {
				$entry = self::read( $db, $receipt );
				if ( ! $entry ) {
					throw new DomainException( 'stale_undo' ); }
				if ( isset( $entry['undo'] ) ) {
					if ( ! hash_equals( $entry['undo_digest'], $digest ) ) {
						throw new DomainException( 'stale_undo' ); }
					return $entry['undo'];
				}
				$plan = self::undo_plan( $db, $receipt, $entry );
				if ( ! $plan['ids'] || ! hash_equals( $plan['digest'], $digest ) ) {
					throw new DomainException( 'stale_undo' ); }
				$ids = $plan['ids'];
				// 'additions' and 'signatures' retain each exact unchanged before-image for undo.
				$entry['undo_ids']    = $ids;
				$entry['undo_digest'] = $digest;
				$entry['undo_actor']  = $actor;
				$entry['undo_time']   = ( new Clock() )->now()->format( 'Y-m-d H:i:s' );
				$entry['undo']        = array(
					'removed' => count( $ids ),
					'kept'    => count( $entry['signatures'] ) - count( $ids ),
				);
				self::save( $db, $receipt, $entry );
				foreach ( $ids as $id ) {
					self::success( $db->delete( $db->prefix . 'woocommerce_tax_rate_locations', array( 'tax_rate_id' => $id ) ) );
					self::one( $db->delete( $db->prefix . 'woocommerce_tax_rates', array( 'tax_rate_id' => $id ) ) );
				}
				$events = $ids;
				return $entry['undo'];
			},
			true,
			$onResult
		);
		foreach ( $events as $id ) {
			do_action( 'woocommerce_tax_rate_deleted', $id ); }
		return $result;
	}

	public static function history( int $before ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_id, option_name FROM %i WHERE option_name LIKE %s AND (%d=0 OR option_id<%d) ORDER BY option_id DESC LIMIT 21',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX ) . '%',
				$before,
				$before
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$items = array();
		foreach ( array_slice( $rows, 0, 20 ) as $row ) {
			$receipt = substr( $row['option_name'], strlen( self::PREFIX ) );
			$entry   = self::read( $wpdb, $receipt );
			if ( ! $entry ) {
				continue; }
			$items[] = array(
				'receipt' => $receipt,
				'created' => $entry['created'],
				'class'   => $entry['class'],
				'total'   => count( $entry['result']['ids'] ),
				'undo'    => $entry['undo'] ?? null,
			);
		}
		return array(
			'items' => $items,
			'next'  => count( $rows ) > 20 ? (int) $rows[19]['option_id'] : 0,
		);
	}
}
