<?php
/** Preview and approve WooCommerce product changes and their inverse plans. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductAccess;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductChange;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductCommandRunner;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductSelection;
use TYStudio\TaxJP\Adapters\WooCommerce\RegularPricePreview;
use TYStudio\TaxJP\Adapters\WooCommerce\WooCommerceAdapter;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Price\PriceFormula;
use TYStudio\TaxJP\Snapshot\JobStore;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use TYStudio\TaxJP\Http\Request;

use function TYStudio\TaxJP\tytj_scheduler;

final class ProductJobsPage {
	public const SLUG = 'tytj-product-jobs';

	public static function register(): void {
		$title = __( 'Product changes and history', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce', self::SLUG, array( ProductJobsView::class, 'screen' ) );
	}

	public static function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			throw new DomainException( 'permission' );
		}
	}

	/**
	 * The fields of the product change forms and their kinds. The same list reads the admin forms and
	 * the REST bodies, so a preview and its approval see the same values whichever way they arrive.
	 *
	 * @return array<string,string|array{0:string,1:int}>
	 */
	public static function schema(): array {
		return array(
			'ids'          => array( Request::LINES, 65536 ),
			'field'        => Request::KEY,
			'value'        => array( Request::TEXT, 256 ),
			'at'           => Request::TOKEN,
			'until'        => Request::TOKEN,
			'method'       => Request::KEY,
			'round'        => Request::KEY,
			'step'         => Request::TOKEN,
			'expected_sku' => Request::TOKEN,
			'category'     => Request::KEY,
			'txn_type'     => Request::KEY,
			'preview_page' => Request::TOKEN,
			'digest'       => Request::TOKEN,
			'request'      => Request::TOKEN,
			'lookup'       => Request::TOKEN,
			'operation'    => Request::KEY,
			'job'          => Request::TOKEN,
			'cat_slug'     => Request::SLUG,
			'tag_slug'     => Request::SLUG,
			'wc_type'      => Request::KEY,
			'tax_group'    => Request::KEY,
			'low'          => Request::TOKEN,
			'high'         => Request::TOKEN,
			'stock'        => Request::KEY,
			'all_products' => Request::TOKEN,
		);
	}

	/** The fields of the product change forms, each sanitized by its kind, or null when one is refused. */
	public static function posted(): ?array {
		$fields = Request::fields( self::schema() );
		return null === $fields ? null : $fields + array( '_wpnonce' => Request::nonce() );
	}

	/**
	 * After posted() or a filter save returned null: the field the reader refused, so that the message
	 * can name it. The readers themselves are unchanged.
	 */
	public static function refusal(): string {
		foreach ( array( 'cat_slug', 'tag_slug' ) as $key ) {
			if ( Request::has( $key ) && null === Request::slug( $key ) ) {
				return 'slug';
			}
		}
		if ( Request::has( 'value' ) && null === Request::text( 'value', Request::POST, 256 ) ) {
			return 'value';
		}
		if ( Request::has( 'preset_name' ) && null === Request::text( 'preset_name', Request::POST, 180 ) ) {
			return 'preset_name';
		}
		return 'input';
	}

	/** A REST body read by the same rules as posted(). */
	public static function body( array $body ): array {
		$clean = Request::clean( $body, self::schema() );
		if ( null === $clean ) {
			throw new DomainException( 'input' );
		}
		return $clean;
	}

	public static function preview( array $input ): array {
		self::authorize();
		$ids    = $input['ids'] ?? null;
		$field  = $input['field'] ?? null;
		$value  = $input['value'] ?? null;
		$at     = $input['at'] ?? '';
		$until  = $input['until'] ?? '';
		$method = $input['method'] ?? 'fixed';
		$round  = $input['round'] ?? 'half_up';
		$step   = $input['step'] ?? '1';
		if ( ! is_string( $ids ) || ! is_string( $value ) || ! is_string( $at ) || ! in_array( $field, array( 'regular_price', 'category', 'txn_type' ), true ) ) {
			throw new DomainException( 'input' );
		}
		if ( ! in_array( $round, array( 'floor', 'half_up', 'ceil' ), true ) || ! in_array( $step, array( '1', '10', '100' ), true ) ) {
			throw new DomainException( 'input' );
		}
		if ( 'regular_price' !== $field ) {
			// Only a price change uses these three. Any other change has one plan whatever was sent for them.
			$method = 'fixed';
			$round  = 'half_up';
			$step   = '1';
		}
		$valid = match ( $field ) {
			'regular_price' => match ( $method ) {
				'fixed' => 1 === preg_match( '/\A[0-9]{1,15}\z/', $value ),
				'delta' => 1 === preg_match( '/\A[+-]?[0-9]{1,15}\z/', $value ),
				'percent' => 1 === preg_match( '/\A[+-]?[0-9]{1,8}(?:\.[0-9]{1,6})?\z/', $value ),
				'expression' => PriceFormula::wellFormed( $value ),
				default => false,
			},
			'category' => isset( TaxPreviewPage::categories()[ $value ] ),
			'txn_type' => isset( self::types()[ $value ] ),
		};
		if ( ! $valid ) {
			throw new DomainException( 'input' );
		}
		if ( ! is_string( $until ) ) {
			throw new DomainException( 'input' ); }
		$start = self::scheduled( $at );
		if ( '' !== $until && self::scheduled( $until ) <= $start ) {
			throw new DomainException( 'date' ); }
		$selection    = ProductSelection::ids( $ids, $input );
		$expected_sku = $input['expected_sku'] ?? null;
		if ( array_key_exists( 'expected_sku', $input ) && ( ! in_array( $field, array( 'regular_price', 'category' ), true ) || 1 !== count( $selection ) || ! is_string( $expected_sku ) || ! preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/u', $expected_sku ) ) ) {
			throw new DomainException( 'input' );
		}
		$adapter = new WooCommerceAdapter();
		$items   = array();
		$rows    = array();
		$digest  = hash_init( 'sha256' );
		hash_update( $digest, json_encode( array( 'change', $field, $method, $round, $step, $value, $at, $until ), JSON_THROW_ON_ERROR ) . "\n" );
		foreach ( array_chunk( $selection, 100 ) as $batch ) {
			$products = array_column( $adapter->products( 1, 100, array( 'ids' => $batch ) ), null, 'id' );
			foreach ( $batch as $id ) {
				$record   = $products[ $id ] ?? null;
				$item     = null;
				$name     = '';
				$old      = '';
				$status   = 'unavailable';
				$proposed = $value;
				if ( $record && ( null === $expected_sku || ( $record['sku'] === $expected_sku && WooCommerceAdapter::uniqueSkuId( $expected_sku ) === $id ) ) && ProductAccess::canEdit( get_current_user_id(), $id ) ) {
					$name = $record['name'];
					if ( 'regular_price' === $field ) {
						$old     = $record['regular_price'];
						$formula = match ( $method ) {
							'delta' => 'price + (' . $value . ')',
							'percent' => 'price * (1 + (' . $value . ') / 100)',
							default => $value,
						};
						$ready = 'fixed' === $method && '1' === $step;
						if ( ! $ready ) {
							$base = RegularPricePreview::forProduct( $record, '0' );
							if ( in_array( $base->decision, array( 'type', 'currency', 'stored_price', 'active_price' ), true ) ) {
								$status   = $base->decision;
								$proposed = null;
							} else {
								try {
									$proposed = (string) PriceFormula::calculate( $formula, (int) $old, $round, (int) $step );
									$ready    = true;
								} catch ( DomainException $e ) {
									$proposed = null;
									$status   = 'formula';
								}
							}
						}
						if ( $ready ) {
							$status = RegularPricePreview::forProduct( $record, $proposed )->decision;
							$item   = ProductChange::regular( $record, $proposed, $expected_sku );
						}
					} else {
						$old    = $record[ $field ];
						$item   = 'category' === $field ? ProductChange::category( $id, $value, $expected_sku ) : ProductChange::transactionType( $id, $value );
						$status = $item ? 'eligible' : ( $old === $value ? 'unchanged' : 'unavailable' );
					}
				}
				if ( $item ) {
					$items[] = $item;
				}
				hash_update( $digest, json_encode( array( $id, $item ), JSON_THROW_ON_ERROR ) . "\n" );
				$rows[] = array(
					'id'     => $id,
					'name'   => $name,
					'old'    => $old,
					'value'  => $proposed,
					'status' => $status,
				);
			}
			// WooCommerce primes post and metadata caches for each page. Release only
			// this request's built-in cache when reading a large confirmed selection.
			if ( count( $selection ) > 500 && ! wp_using_ext_object_cache() && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
		return array(
			'digest' => hash_final( $digest ),
			'items'  => $items,
			'rows'   => $rows,
		);
	}

	public static function types(): array {
		return array(
			'normal'       => __( 'Ordinary sale', 'tystudio-japanese-tax-and-store-records' ),
			'mail_order'   => __( 'Mail order', 'tystudio-japanese-tax-and-store-records' ),
			'subscription' => __( 'Subscription', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function scheduled( string $text ): DateTimeImmutable {
		$now = ( new Clock() )->now();
		if ( '' === $text ) {
			return $now;
		}
		$format = 'Y-m-d\TH:i';
		$date   = preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $text )
			? DateTimeImmutable::createFromFormat( '!' . $format, $text, new DateTimeZone( 'Asia/Tokyo' ) ) : false;
		if ( ! $date || $date->format( $format ) !== $text || $date <= $now ) {
			throw new DomainException( 'date' );
		}
		return $date;
	}

	public static function confirmation( string $digest ): array {
		$request = wp_generate_uuid4();
		return array(
			'digest'   => $digest,
			'request'  => $request,
			'_wpnonce' => wp_create_nonce( self::action( $digest, $request ) ),
			'lookup'   => self::lookup_proof( $digest, $request ),
		);
	}

	private static function lookup_proof( string $digest, string $request ): string {
		return hash_hmac( 'sha256', 'tytj_job_receipt|' . get_current_user_id() . '|' . self::action( $digest, $request ), wp_salt( 'auth' ) );
	}

	/** Recover a lost response without authorizing a new mutation, including after the write nonce expires. */
	public static function accepted( array $input, int $source ): ?int {
		self::authorize();
		$digest  = $input['digest'] ?? null;
		$request = $input['request'] ?? null;
		if ( ! is_string( $digest ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $digest ) || ! is_string( $request ) || ! wp_is_uuid( $request, 4 ) ||
			! is_string( $input['lookup'] ?? null ) || ! hash_equals( self::lookup_proof( $digest, $request ), $input['lookup'] ) ) {
			throw new DomainException( 'permission' );
		}
		global $wpdb;
		$key = hash( 'sha256', self::action( $digest, $request ) );
		return ( new JobStore( $wpdb, new Clock() ) )->confirmedJob( $key, $source ? 'restore' : 'woo_product', get_current_user_id(), $source );
	}

	private static function action( string $digest, string $request ): string {
		return 'tytj_approve|' . get_current_blog_id() . '|' . $digest . '|' . $request;
	}

	private static function verify( array $input ): string {
		self::authorize();
		foreach ( array( 'request', 'digest', '_wpnonce' ) as $key ) {
			if ( ! isset( $input[ $key ] ) || ! is_string( $input[ $key ] ) ) {
				throw new DomainException( 'permission' );
			}
		}
		if ( ! wp_is_uuid( $input['request'], 4 ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $input['digest'] )
			|| ! wp_verify_nonce( sanitize_text_field( $input['_wpnonce'] ), self::action( $input['digest'], $input['request'] ) ) ) {
			throw new DomainException( 'permission' );
		}
		global $wpdb;
		if ( ! ProductCommandRunner::available( $wpdb ) ) {
			throw new DomainException( 'storage' );
		}
		return hash( 'sha256', self::action( $input['digest'], $input['request'] ) );
	}

	public static function approve( array $input ): int {
		$key = self::verify( $input );
		global $wpdb;
		$existing = ( new JobStore( $wpdb, new Clock() ) )->confirmedJob( $key, 'woo_product', get_current_user_id() );
		if ( $existing ) {
			return $existing;
		}
		$plan = self::preview( $input );
		if ( ! $plan['items'] || ! hash_equals( $input['digest'], $plan['digest'] ) ) {
			throw new DomainException( 'changed' );
		}
		$until = $input['until'] ?? '';
		return tytj_scheduler()->schedule( 'woo_product', $plan['items'], get_current_user_id(), self::scheduled( $input['at'] ?? '' ), $key, '' === $until ? null : self::scheduled( $until ) );
	}

	/** Return progress for a product job visible to the current store operator. */
	public static function progress( int $id ): array {
		self::authorize();
		global $wpdb;
		Schema::ensure();
		$job = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT j.id,j.type,j.status,j.total,j.done,j.failed,j.scheduled_at,j.restore_at,j.finished_at
			FROM %i j LEFT JOIN %i source ON j.source_job_id=source.id
			WHERE j.id=%d AND (j.user_id=%d OR %d=1)
			AND (j.type='woo_product' OR (j.type='restore' AND source.type='woo_product'))",
				$wpdb->prefix . 'tytj_jobs',
				$wpdb->prefix . 'tytj_jobs',
				$id,
				get_current_user_id(),
				(int) current_user_can( 'manage_options' )
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( ! $job ) {
			throw new DomainException( 'missing' ); }
		foreach ( array( 'id', 'total', 'done', 'failed' ) as $key ) {
			$job[ $key ] = (int) $job[ $key ]; }
		return $job;
	}

	public static function restorePreview( int $id ): array {
		self::authorize();
		global $wpdb;
		Schema::ensure();
		$job = $wpdb->get_row( $wpdb->prepare( 'SELECT id,status,type,user_id FROM %i WHERE id=%d', $wpdb->prefix . 'tytj_jobs', $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( ! $job || 'woo_product' !== $job['type'] || ( get_current_user_id() !== (int) $job['user_id'] && ! current_user_can( 'manage_options' ) )
			|| ! in_array( $job['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
			throw new DomainException( 'job' );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,object_type,object_id,field,old_value,new_value FROM %i WHERE job_id=%d AND status='applied' ORDER BY id", $wpdb->prefix . 'tytj_snapshots', $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( ! $rows ) {
			throw new DomainException( 'job' );
		}
		$allowed = array_values( array_filter( $rows, static fn( array $row ): bool => ProductChange::TYPE === $row['object_type'] && ProductAccess::canEdit( get_current_user_id(), (int) $row['object_id'] ) ) );
		return array(
			'rows'     => $allowed,
			'excluded' => count( $rows ) - count( $allowed ),
			'digest'   => hash( 'sha256', json_encode( array( 'restore', $id, $allowed ), JSON_THROW_ON_ERROR ) ),
		);
	}

	public static function undo( array $input ): int {
		$key = self::verify( $input );
		$id  = $input['job'] ?? null;
		if ( ! is_string( $id ) || (string) (int) $id !== $id || (int) $id < 1 ) {
			throw new DomainException( 'job' );
		}
		global $wpdb;
		$existing = ( new JobStore( $wpdb, new Clock() ) )->confirmedJob( $key, 'restore', get_current_user_id(), (int) $id );
		if ( $existing ) {
			return $existing;
		}
		$plan = self::restorePreview( (int) $id );
		if ( ! hash_equals( $input['digest'], $plan['digest'] ) ) {
			throw new DomainException( 'changed' );
		}
		return tytj_scheduler()->restore( (int) $id, get_current_user_id(), ( new Clock() )->now(), $key, array_map( 'intval', array_column( $plan['rows'], 'id' ) ) );
	}

	public static function handle(): void {
		try {
			if ( ! Request::posted() ) {
				throw new DomainException( 'method' );
			}
			$input = self::posted();
			if ( null === $input ) {
				throw new DomainException( self::refusal() );
			}
			$id = 'undo' === ( $input['operation'] ?? '' ) ? self::undo( $input ) : self::approve( $input );
		} catch ( DomainException | RuntimeException | \InvalidArgumentException $e ) {
			$status = match ( $e->getMessage() ) {
				'permission' => 403, 'method' => 405, 'input', 'slug', 'value', 'date' => 400, 'changed', 'job' => 409, default => 503 };
			wp_die(
				esc_html( ProductJobsView::error( $e->getMessage() ) ),
				'',
				array(
					'response'  => (int) $status,
					'back_link' => true,
				)
			);
			return;
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'job'  => $id,
				),
				admin_url( 'admin.php' )
			),
			303
		);
		exit;
	}
}
