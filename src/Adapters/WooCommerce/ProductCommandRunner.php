<?php
/** Process one approved Woo CRUD attempt per durable claim; never replay a save of uncertain outcome. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\CommandProcessor;
use TYStudio\TaxJP\Snapshot\JobRepository;
use TYStudio\TaxJP\Snapshot\JobStore;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Product;
use wpdb;

final class ProductCommandRunner implements CommandProcessor {
	public function __construct( private JobStore $store, private wpdb $db ) {}

	public function jobType(): string {
		return 'woo_product';
	}

	public function accepts( array $item ): bool {
		$id = $item['object_id'] ?? null;
		return ProductChange::TYPE === ( $item['object_type'] ?? null ) && is_string( $id )
			&& (string) (int) $id === $id && (int) $id > 0
			&& in_array( $item['field'] ?? null, array( 'regular_price', 'category', 'txn_type' ), true );
	}

	/** A persistent cache can publish uncommitted objects to other requests. */
	public static function available( wpdb $db ): bool {
		if ( ! WooCommerceAdapter::available() || ! PinnedWpdb::connection( $db ) instanceof \mysqli || wp_using_ext_object_cache() || get_class( $db ) !== wpdb::class ) {
			return false;
		}
		// Woo's optional product instance cache can use an independent extension
		// engine that does not observe WordPress's request-local cache flush.
		if ( \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'product_instance_caching' )
			&& has_filter( 'wc_object_cache_get_engine' ) ) {
			return false;
		}
		$tables = array( $db->posts, $db->postmeta, $db->options, $db->terms, $db->term_taxonomy, $db->term_relationships, $db->prefix . 'wc_product_meta_lookup' );
		$slots  = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
		$count  = $db->get_var( $db->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$slots}) AND ENGINE='InnoDB'", $tables ) );
		PinnedWpdb::requireSuccessfulRead( $db );
		return count( $tables ) === (int) $count;
	}

	public function process( int $id, DateTimeImmutable $now ): ?bool {
		Schema::ensure();
		$jobs  = $this->db->prefix . 'tytj_jobs';
		$snaps = $this->db->prefix . 'tytj_snapshots';
		$kind  = $this->db->get_var( $this->db->prepare( "SELECT object_type FROM {$snaps} WHERE job_id=%d ORDER BY id LIMIT 1", $id ) );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		if ( ProductChange::TYPE !== $kind ) {
			return null;
		}
		if ( ! PinnedWpdb::connection( $this->db ) instanceof \mysqli ) {
			// A site restored onto SQLite can read snapshots; never run a MySQL-only command.
			return $this->store->processBatch( $id, $now, static fn() => JobRepository::UNAVAILABLE, true );
		}
		$db   = PinnedWpdb::borrow( $this->db );
		$name = 'tytj_' . substr( hash( 'sha256', PinnedWpdb::databaseName( $db ) . '|' . $jobs . '|' . $id ), 0, 54 );
		// GET_LOCK is recursive on one session. A synchronous Woo hook may re-enter this job.
		if ( null !== $db->get_var( $db->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) ) ) {
			return false;
		}
		PinnedWpdb::assertIdle( $this->db );
		$lock = $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s,0)', $name ) );
		if ( null === $lock ) {
			throw new RuntimeException( 'Could not acquire the catalog command lock.' );
		}
		if ( '1' !== (string) $lock ) {
			return false;
		}
		try {
			$available = $this->db === $GLOBALS['wpdb'] && self::available( $this->db );
			$stamp     = $now->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			for ( $i = 0; $i < 50; ++$i ) {
				$row = $this->claim( $db, $id, $stamp );
				if ( ! $row ) {
					return false;
				}
				$status = $row['status'];
				if ( 'pending' === $status ) {
					if ( null !== $row['restore_at'] && $row['restore_at'] <= $stamp ) {
						$status = 'expired';
					} elseif ( ! $available || ! $this->accepts( $row ) ) {
						$status = JobRepository::UNAVAILABLE;
					} else {
						try {
							$status = $this->save_once( $db, $row );
						} catch ( Throwable $error ) {
							// Woo or another local extension may already have observed a save.
							// The retained claim prevents another worker from replaying its hooks.
							$status = 'uncertain';
						}
					}
				} elseif ( 'claimed' === $status ) {
					$status = 'uncertain';
				}
				// "persisted" was committed atomically with both the Woo write and read-back.
				// Repeating cache cleanup after interruption never repeats a product save.
				if ( ! wp_using_ext_object_cache() && in_array( $status, array( 'persisted', 'uncertain' ), true ) ) {
					// The native Woo save invalidated its persisted transients in the catalog
					// transaction. Discard request-local objects without re-firing merchant hooks.
					wp_cache_flush();
				}
				$this->finish( $db, $row, 'persisted' === $status ? 'applied' : $status, $stamp );
			}
			return 'scheduled' === $db->get_var( $db->prepare( "SELECT status FROM {$jobs} WHERE id=%d", $id ) );
		} finally {
			$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	private function claim( wpdb $db, int $id, string $stamp ): ?array {
		return $this->transaction(
			$db,
			static function () use ( $db, $id, $stamp ): ?array {
				$jobs  = $db->prefix . 'tytj_jobs';
				$snaps = $db->prefix . 'tytj_snapshots';
				$job   = $db->get_row( $db->prepare( "SELECT user_id,restore_at FROM {$jobs} WHERE id=%d AND status='scheduled' AND scheduled_at<=%s FOR UPDATE", $id, $stamp ), ARRAY_A );
				if ( ! $job ) {
					return null;
				}
				$row = $db->get_row( $db->prepare( "SELECT * FROM {$snaps} WHERE job_id=%d AND status IN ('pending','claimed','persisted') ORDER BY id LIMIT 1 FOR UPDATE", $id ), ARRAY_A );
				if ( ! $row ) {
					throw new RuntimeException( 'A scheduled catalog job has no unfinished snapshots.' );
				}
				if ( 'pending' === $row['status'] ) {
					$db->query( $db->prepare( "UPDATE {$snaps} SET status='claimed' WHERE id=%d", $row['id'] ) );
				}
				$db->query( $db->prepare( "UPDATE {$jobs} SET started_at=COALESCE(started_at,%s), last_attempt_at=%s WHERE id=%d", $stamp, $stamp, $id ) );
				return $row + $job;
			}
		);
	}

	private function save_once( wpdb $db, array $row ): string {
		// Locks on the whole indexed postmeta range protect even an absent category
		// against concurrent inserts. READ COMMITTED would omit the necessary gap locks.
		$db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$previous        = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = $db;
		try {
			return $this->transaction(
				$db,
				function () use ( $db, $row ): string {
					$id        = (int) $row['object_id'];
					$expected  = json_decode( $row['old_value'], true, 8 );
					$parent_id = (int) ( $expected['parent_id'] ?? 0 );
					if ( $parent_id > 0 ) {
						// Serialize sibling price changes before either one recalculates their parent's range.
						$parent = $db->get_var( $db->prepare( "SELECT ID FROM {$db->posts} WHERE ID=%d AND post_type='product' FOR UPDATE", $parent_id ) );
						if ( (int) $parent !== $parent_id ) {
							return 'conflict';
						}
						$db->get_col( $db->prepare( "SELECT meta_id FROM {$db->postmeta} WHERE post_id=%d FOR UPDATE", $parent_id ) );
					}
					$post = $db->get_row( $db->prepare( "SELECT ID,post_type,post_parent,post_status FROM {$db->posts} WHERE ID=%d FOR UPDATE", $id ), ARRAY_A );
					if ( isset( $expected['sku'] ) && ( ! is_string( $expected['sku'] ) || WooCommerceAdapter::uniqueSkuId( $expected['sku'], true ) !== $id ) ) {
						return 'conflict';
					}
					if ( ! $post || (int) $post['post_parent'] !== $parent_id || ! in_array( $post['post_type'], array( 'product', 'product_variation' ), true ) || in_array( $post['post_status'], array( 'trash', 'auto-draft' ), true ) ) {
						return 'conflict';
					}
					$keys = $db->get_col( $db->prepare( "SELECT meta_key FROM {$db->postmeta} WHERE post_id=%d FOR UPDATE", $id ) );
					// Woo returns only one value for each scalar property. A duplicate
					// would make the before image incomplete and restoration ambiguous.
					$scalar = 'regular_price' === $row['field'] ? array( '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to' )
					: array( '_tytj_' . $row['field'] );
					$stored = array_intersect( $keys, $scalar );
					if ( count( array_unique( $stored ) ) !== count( $stored ) ) {
						return 'conflict';
					}
					$db->get_col( $db->prepare( "SELECT term_taxonomy_id FROM {$db->term_relationships} WHERE object_id=%d FOR UPDATE", $id ) );
					$db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name=%s FOR UPDATE", 'woocommerce_currency' ) );
					wp_cache_flush();
					$actor = (int) $row['user_id'];
					if ( ! ProductAccess::canEdit( $actor, $id ) || ( ! user_can( $actor, 'manage_options' ) && ! user_can( $actor, 'manage_woocommerce' ) ) ) {
						return JobRepository::UNAVAILABLE;
					}
					$product = wc_get_product( $id );
					if ( ! $product instanceof WC_Product || $product->get_id() !== $id || ! $this->native_product( $product ) ) {
						return JobRepository::UNAVAILABLE;
					}
					$price = 'regular_price' === $row['field'];
					if ( $price ) {
						// A full Woo save validates inventory. A legacy stock mismatch must not
						// silently turn a regular-price update into an inventory change.
						$product->validate_props();
						if ( $product->get_changes() ) {
							return 'conflict';
						}
					}
					$other_fields = $this->unchanged_fields( $product, $row['field'] );
					if ( ! ProductChange::stage( $product, $row ) ) {
						return 'conflict';
					}
					$db->query( 'SAVEPOINT tytj_product_save' );
					if ( $price ) {
						$product->save();
					} else {
						// Saving a tax category does not need Woo's full product/stock update.
						$product->save_meta_data();
					}
					// A crashed request cannot run Woo's usual shutdown sync for a
					// variation. Persist its parent's derived prices in this attempt.
					if ( $price && $product instanceof \WC_Product_Variation ) {
						$parent = wc_get_product( $product->get_parent_id( 'edit' ) );
						if ( ! $parent instanceof \WC_Product_Variable || ! $this->native_product( $parent ) ) {
							throw new RuntimeException( 'The variation parent cannot be synchronized.' );
						}
						$parent->get_data_store()->sync_price( $parent );
					}
					// An implicit commit from a third-party hook invalidates the savepoint.
					$db->query( 'RELEASE SAVEPOINT tytj_product_save' );
					wp_cache_flush();
					$saved = wc_get_product( $id );
					if ( ! $saved instanceof WC_Product || ! ProductChange::verified( $saved, $row ) || $other_fields !== $this->unchanged_fields( $saved, $row['field'] ) ) {
						throw new RuntimeException( 'WooCommerce did not persist the approved values.' );
					}
					$snaps = $db->prefix . 'tytj_snapshots';
					if ( 1 !== $db->query( $db->prepare( "UPDATE {$snaps} SET status='persisted' WHERE id=%d AND status='claimed'", $row['id'] ) ) ) {
						throw new RuntimeException( 'Could not record the catalog command result.' );
					}
					return 'persisted';
				}
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}
	}

	private function unchanged_fields( WC_Product $product, string $field ): string {
		$data = $product->get_data();
		if ( 'regular_price' === $field ) {
			unset( $data['regular_price'], $data['price'], $data['date_modified'] );
		} else {
			$data['meta_data'] = array_values(
				array_filter(
					$data['meta_data'],
					static fn( $meta ): bool => '_tytj_' . $field !== $meta->key
				)
			);
		}
		// Use only in memory to verify unrelated catalog facts after native hooks.
		return hash( 'sha256', json_encode( $data, JSON_THROW_ON_ERROR ) );
	}

	private function native_product( WC_Product $product ): bool {
		$native = array(
			'WC_Product_Simple'    => 'WC_Product_Data_Store_CPT',
			'WC_Product_External'  => 'WC_Product_Data_Store_CPT',
			'WC_Product_Variation' => 'WC_Product_Variation_Data_Store_CPT',
			'WC_Product_Variable'  => 'WC_Product_Variable_Data_Store_CPT',
			'WC_Product_Grouped'   => 'WC_Product_Grouped_Data_Store_CPT',
		);
		return ( $native[ get_class( $product ) ] ?? false ) === $product->get_data_store()->get_current_class_name();
	}

	private function finish( wpdb $db, array $row, string $status, string $stamp ): void {
		$this->transaction(
			$db,
			static function () use ( $db, $row, $status, $stamp ): void {
				$jobs  = $db->prefix . 'tytj_jobs';
				$snaps = $db->prefix . 'tytj_snapshots';
				$job   = $db->get_row( $db->prepare( "SELECT done,failed,total FROM {$jobs} WHERE id=%d AND status='scheduled' FOR UPDATE", $row['job_id'] ), ARRAY_A );
				if ( ! $job || 1 !== $db->query( $db->prepare( "UPDATE {$snaps} SET status=%s WHERE id=%d AND status=%s", $status, $row['id'], 'applied' === $status ? 'persisted' : 'claimed' ) ) ) {
					throw new RuntimeException( 'Could not settle the catalog command.' );
				}
				$done   = (int) $job['done'] + (int) ( 'applied' === $status );
				$failed = (int) $job['failed'] + (int) ( 'applied' !== $status );
				$ended  = $done + $failed === (int) $job['total'];
				$state  = $ended ? ( $failed ? 'failed' : 'completed' ) : 'scheduled';
				$db->query( $db->prepare( "UPDATE {$jobs} SET done=%d,failed=%d,status=%s,last_progress_at=%s,finished_at=CASE WHEN %d=1 THEN %s ELSE NULL END WHERE id=%d", $done, $failed, $state, $stamp, (int) $ended, $stamp, $row['job_id'] ) );
			}
		);
	}

	private function transaction( wpdb $db, callable $operation ): mixed {
		$db->query( 'START TRANSACTION' );
		try {
			$result = $operation();
			$db->query( 'COMMIT' );
			return $result;
		} catch ( Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
	}
}
