<?php
/** Durable, site-local audit observations. No order or product is written. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Audit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\WooCommerceAdapter;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Evidence\OrderEvidence;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\JobStore;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class AuditRuns {
	public const WEEKLY = 'tytj_audit_weekly';
	public const STEP   = 'tytj_audit_orders';

	/** Decode the sparse severity counters, including both historical encodings of zero findings. */
	public static function severityCounts( mixed $stored ): array {
		$counts = is_string( $stored ) ? json_decode( $stored, true, 8 ) : null;
		// Each valid integer counter has exactly one colon. json_decode alone silently drops duplicate keys.
		if ( ! is_array( $counts ) || count( $counts ) !== substr_count( $stored, ':' ) ) {
			throw new UnexpectedValueException( 'Unreadable audit summary.' );
		}
		$total = 0;
		foreach ( $counts as $severity => $count ) {
			if ( ! in_array( $severity, array( 1, 2, 3 ), true ) || ! is_int( $count ) || $count < 0 || $count > PHP_INT_MAX - $total ) {
				throw new UnexpectedValueException( 'Unreadable audit summary.' );
			}
			$total += $count;
		}
		return $counts;
	}

	public static function register(): void {
		$self = new self();
		add_action( self::WEEKLY, array( $self, 'weeklyEvent' ) );
		add_action( self::STEP, array( $self, 'dispatch' ) );
		// The existing five-minute job recovery also repairs a lost cron notification.
		add_action( 'tytj_recover_jobs', array( $self, 'recover' ), 20 );
		if ( ! wp_next_scheduled( self::WEEKLY ) ) {
			$next = ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->modify( 'next Monday midnight' );
			wp_schedule_event( $next->getTimestamp(), 'weekly', self::WEEKLY );
		}
	}

	public static function deactivateSite(): void {
		wp_unschedule_hook( self::WEEKLY );
		wp_unschedule_hook( self::STEP );
	}

	public function weekly(): int {
		$end = ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->modify( 'Monday this week midnight' );
		return $this->start( $end->modify( '-7 days' ), $end, 'weekly|' . $end->format( 'Y-m-d' ) );
	}

	/** Keep other WordPress cron tasks running during a temporary database problem. */
	public function weeklyEvent(): void {
		try {
			$this->weekly();
		} catch ( Throwable $error ) {
			// The existing recovery cron retries the same calendar week using its unique key.
		}
	}

	public function dispatch( int $id ): void {
		try {
			$this->process( $id );
		} catch ( Throwable $error ) {
			global $wpdb;
			$previous = $wpdb->suppress_errors( true );
			try {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET findings=%s WHERE id=%d AND finished_at IS NULL', $wpdb->prefix . 'tytj_audit_runs', '["retry"]', $id ) );
			} catch ( Throwable $unavailable ) {
				// The recurring recovery hook also finds unfinished runs without this notice.
			} finally {
				$wpdb->suppress_errors( $previous );
			}
		}
	}

	public function start( DateTimeImmutable $from, DateTimeImmutable $until, string $submission ): int {
		global $wpdb;
		Schema::ensure();
		if ( $from >= $until || $from->getTimestamp() < 0 || '' === $submission ) {
			throw new InvalidArgumentException( 'Invalid audit interval.' );
		}
		$table    = $wpdb->prefix . 'tytj_audit_runs';
		$key      = hash( 'sha256', $submission . '|' . $from->getTimestamp() . '|' . $until->getTimestamp() );
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE audit_key=%s', $table, $key ) );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( $existing ) {
			return (int) $existing; }
		$latest = CheckedRead::run(
			static fn() => wc_get_orders(
				array(
					'type'    => 'shop_order',
					'return'  => 'ids',
					'orderby' => 'ID',
					'order'   => 'DESC',
					'limit'   => 1,
				)
			)
		);
		if ( ! is_array( $latest ) ) {
			throw new RuntimeException( 'Cannot read orders.' ); }
		$utc   = new DateTimeZone( 'UTC' );
		$prior = $wpdb->suppress_errors( true );
		try {
			$result = $wpdb->insert(
				$table,
				array(
					'audit_key'       => $key,
					'range_from'      => $from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
					'range_until'     => $until->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
					'order_limit_id'  => (int) ( $latest[0] ?? 0 ),
					'started_at'      => ( new Clock() )->now()->format( 'Y-m-d H:i:s' ),
					'findings'        => '[]',
					'severity_counts' => '{}',
				)
			);
			if ( $result ) {
				$id = (int) $wpdb->insert_id;
			} else {
				$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE audit_key=%s', $table, $key ) );
				PinnedWpdb::requireSuccessfulRead( $wpdb );
			}
			if ( $id < 1 ) {
				throw new RuntimeException( 'Cannot create audit.' ); }
		} finally {
			$wpdb->suppress_errors( $prior );
		}
		$this->schedule( $id );
		return $id;
	}

	private function schedule( int $id ): void {
		if ( ! wp_next_scheduled( self::STEP, array( $id ) ) ) {
			wp_schedule_single_event( ( new Clock() )->now()->getTimestamp(), self::STEP, array( $id ) );
		}
	}

	public function recover(): void {
		global $wpdb;
		try {
			$this->weekly();
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE audit_key IS NOT NULL AND finished_at IS NULL ORDER BY id LIMIT 20', $wpdb->prefix . 'tytj_audit_runs' ) );
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			foreach ( $ids as $id ) {
				$this->schedule( (int) $id ); }
		} catch ( Throwable $error ) {
			// Recovery runs again on the existing periodic schedule.
		}
	}

	public function run( int $id ): ?array {
		global $wpdb;
		Schema::ensure();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d AND audit_key IS NOT NULL', $wpdb->prefix . 'tytj_audit_runs', $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return $row;
	}

	/** The cursor and its corresponding findings are committed together once, even after a retry. */
	public function process( int $id, int $limit = 50 ): void {
		global $wpdb;
		if ( $id < 1 || $limit < 1 || $limit > 100 ) {
			throw new InvalidArgumentException( 'Invalid audit page.' ); }
		$run = $this->run( $id );
		if ( ! $run || $run['finished_at'] ) {
			return; }
		$counts  = self::severityCounts( $run['severity_counts'] ?? null );
		$utc     = new DateTimeZone( 'UTC' );
		$cursor  = (int) $run['order_cursor'];
		$ceiling = (int) $run['order_limit_id'];
		$adapter = new WooCommerceAdapter();
		$ids     = CheckedRead::run( static fn() => $adapter->orderIds( 1, $limit, new DateTimeImmutable( $run['range_from'], $utc ), new DateTimeImmutable( $run['range_until'], $utc ), $cursor, $ceiling ) );
		$last    = $cursor;
		$hits    = array();
		$checked = 0;
		foreach ( $ids as $order_id ) {
			if ( $order_id <= $last || $order_id > $ceiling ) {
				throw new RuntimeException( 'The order store returned a non-advancing audit window.' ); }
			$last  = $order_id;
			$order = CheckedRead::run( static fn() => $adapter->order( $order_id ) );
			if ( ! $order || in_array( $order['status'], array( 'trash', 'auto-draft', 'checkout-draft' ), true ) ) {
				continue; }
			foreach ( OrderAudit::check( $order, OrderEvidence::read( $order_id ) ) as $hit ) {
				$hits[] = $hit; }
			++$checked;
		}
		$clock = new Clock();
		if ( 0 === $cursor ) {
			// Tax table entries with postcodes/cities have additional matching criteria.
			// Only report rules whose saved conditions are demonstrably identical.
			$duplicate = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT 1 FROM %i r WHERE NOT EXISTS (SELECT 1 FROM %i l WHERE l.tax_rate_id=r.tax_rate_id)
				GROUP BY tax_rate_country,tax_rate_state,tax_rate_class,tax_rate_priority,tax_rate_compound,tax_rate_shipping,tax_rate
				HAVING COUNT(*)>1 LIMIT 1',
					$wpdb->prefix . 'woocommerce_tax_rates',
					$wpdb->prefix . 'woocommerce_tax_rate_locations'
				)
			);
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			if ( $duplicate ) {
				$hits[] = OrderAudit::finding( 0, 0, 'duplicate_configuration' ); }
			if ( self::other_rate_filter() ) {
				$hits[] = OrderAudit::finding( 0, 0, 'other_rate_filter' ); }
			if ( ( new JobStore( $wpdb, $clock ) )->hasOverdue( $clock->now()->modify( '-5 minutes' ) ) ) {
				$hits[] = OrderAudit::finding( 0, 0, 'overdue_job' );
			}
			if ( wc_tax_enabled() && 'excl' === get_option( 'woocommerce_tax_display_shop' ) ) {
				$hits[] = OrderAudit::finding( 0, 0, 'exclusive_display' );
			}
		}
		$complete = count( $ids ) < $limit || $last === $ceiling;
		if ( count( $hits ) > PHP_INT_MAX - array_sum( $counts ) ) {
			throw new UnexpectedValueException( 'Unreadable audit summary.' ); }
		foreach ( $hits as $hit ) {
			$counts[ $hit['severity'] ] = 1 + ( $counts[ $hit['severity'] ] ?? 0 ); }
		PinnedWpdb::assertIdle( $wpdb );
		$db   = PinnedWpdb::borrow( $wpdb );
		$runs = $wpdb->prefix . 'tytj_audit_runs';
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Cannot start audit batch.' ); }
		try {
			$result = $db->query(
				$db->prepare(
					"UPDATE %i SET order_cursor=%d,order_count=order_count+%d,severity_counts=%s,findings='[]',finished_at=CASE WHEN %d=1 THEN %s ELSE NULL END WHERE id=%d AND finished_at IS NULL AND order_cursor=%d",
					$runs,
					$last,
					$checked,
					wp_json_encode( $counts ),
					(int) $complete,
					$clock->now()->format( 'Y-m-d H:i:s' ),
					$id,
					$cursor
				)
			);
			if ( false === $result ) {
				throw new RuntimeException( 'Cannot save an audit batch.' ); }
			if ( 1 === (int) $result ) {
				foreach ( $hits as $hit ) {
					if ( 1 !== $db->insert( $wpdb->prefix . 'tytj_audit_findings', array( 'run_id' => $id ) + $hit ) ) {
						throw new RuntimeException( 'Cannot save an audit finding.' );
					}
				}
			}
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Cannot commit audit findings.' ); }
		} catch ( Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
		if ( ! $complete ) {
			$this->schedule( $id ); }
	}

	/** Report a registered rate callback without invoking it or loading any additional code. */
	private static function other_rate_filter(): bool {
		global $wp_filter;
		$plugin = wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) );
		$mu     = wp_normalize_path( trailingslashit( WPMU_PLUGIN_DIR ) );
		$woo    = wp_normalize_path( trailingslashit( WC_ABSPATH ) );
		$ty     = wp_normalize_path( trailingslashit( dirname( __DIR__, 2 ) ) );
		foreach ( array( 'woocommerce_matched_rates', 'woocommerce_find_rates', 'woocommerce_cart_totals_get_item_tax_rates' ) as $hook ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$cb = $entry['function'];
					try {
						if ( is_string( $cb ) && str_contains( $cb, '::' ) ) {
							$cb = explode( '::', $cb, 2 ); }
						if ( is_array( $cb ) && is_string( $cb[0] ) && ! class_exists( $cb[0], false ) ) {
							continue; }
						if ( ! is_callable( $cb ) ) {
							continue; }
						$file = ( new \ReflectionFunction( \Closure::fromCallable( $cb ) ) )->getFileName();
					} catch ( \ReflectionException | \TypeError $error ) {
						continue;
					}
					if ( ! $file ) {
						continue; }
					$file = wp_normalize_path( $file );
					if ( ( str_starts_with( $file, $plugin ) || str_starts_with( $file, $mu ) ) && ! str_starts_with( $file, $woo ) && ! str_starts_with( $file, $ty ) ) {
						return true; }
				}
			}
		}
		return false;
	}

	public function recent(): array {
		global $wpdb;
		Schema::ensure();
		$result = $wpdb->get_results( $wpdb->prepare( 'SELECT id,range_from,range_until,started_at,finished_at,order_count,severity_counts FROM %i WHERE audit_key IS NOT NULL ORDER BY id DESC LIMIT 25', $wpdb->prefix . 'tytj_audit_runs' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return $result;
	}

	public function findings( int $id, int $offset = 0, int $limit = 100 ): array {
		global $wpdb;
		if ( $offset < 0 || $limit < 1 || $limit > 101 ) {
			throw new InvalidArgumentException( 'Invalid audit result page.' ); }
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT order_id,line_id,rule_code,severity FROM %i WHERE run_id=%d ORDER BY severity,id LIMIT %d OFFSET %d', $wpdb->prefix . 'tytj_audit_findings', $id, $limit, $offset ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return $rows;
	}
}
