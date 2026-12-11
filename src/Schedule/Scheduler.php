<?php
/**
 * Schedule durable job IDs on the current WordPress site.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Schedule;

use DateTimeImmutable;
use RuntimeException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Snapshot\JobRepository;
use TYStudio\TaxJP\Snapshot\JobRunner;

final class Scheduler {
	private const RUN          = 'tytj_run_job';
	public const RATE_IMPORT   = 'tytj_run_rate_import';
	private const RECOVER      = 'tytj_recover_jobs';
	private const GROUP        = 'tytj_jobs';
	private const INTERVAL     = 'tytj_five_minutes';
	private const SECONDS      = 300;
	private const STORE_OPTION = 'tytj_as_queue_store';

	public function __construct( private JobRepository $store, private Clock $clock, private JobRunner $runner ) {}

	public function register(): void {
		add_action( self::RUN, array( $this, 'run' ) );
		add_action( self::RECOVER, array( $this, 'recover' ) );
		add_filter( 'cron_schedules', array( self::class, 'intervals' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		if ( did_action( 'init' ) ) {
			$this->ensureRecovery();
		} else {
			add_action( 'init', array( $this, 'ensureRecovery' ), 20 );
		}
	}

	public static function intervals( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => self::SECONDS,
			'display'  => __( 'Every five minutes (tax plugin)', 'tystudio-japanese-tax-and-store-records' ),
		);
		return $schedules;
	}

	public function schedule( string $type, iterable $items, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?DateTimeImmutable $restoreAt = null ): int {
		$id = $this->runner->create( $type, $items, $actor, $scheduled, $submission, $restoreAt );
		$this->enqueue( $id, $scheduled->getTimestamp() );
		return $id;
	}

	public function restore( int $original, int $actor, DateTimeImmutable $scheduled, ?string $submission = null, ?array $selected = null ): int {
		$id = $this->store->createRestore( $original, $actor, $scheduled, $submission, $selected );
		$this->enqueue( $id, $scheduled->getTimestamp() );
		return $id;
	}

	public function run( int $id ): void {
		$now = $this->clock->now();
		if ( $id > 0 && $this->runner->process( $id, $now ) ) {
			// A running AS action counts as scheduled, so its own continuation must bypass deduplication.
			$this->enqueue( $id, $now->getTimestamp(), true );
		} elseif ( $id > 0 ) {
			$this->enqueue_restores( $now );
		}
	}

	public function recover(): void {
		$now = $this->clock->now();
		$this->enqueue_restores( $now );
		foreach ( $this->store->dueJobs( $now, 50 ) as $id ) {
			$this->enqueue( $id, $now->getTimestamp() );
		}
	}

	private function enqueue_restores( DateTimeImmutable $now ): void {
		foreach ( $this->store->automaticRestores( $now ) as $id => $timestamp ) {
			$this->enqueue( $id, $timestamp );
		}
	}

	public function ensureRecovery(): void {
		$next = $this->clock->now()->getTimestamp() + self::SECONDS;
		if ( self::uses_action_scheduler() ) {
			// Only a request that loaded this site's plugins can identify its actual AS backend.
			self::remember_action_store();
			$ready = as_has_scheduled_action( self::RECOVER, array(), self::GROUP ) ||
				as_schedule_recurring_action( $next, self::SECONDS, self::RECOVER, array(), self::GROUP, true );
			if ( $ready ) {
				if ( wp_next_scheduled( self::RECOVER ) ) {
					wp_unschedule_hook( self::RECOVER );
				}
				return;
			}
		}
		if ( ! wp_next_scheduled( self::RECOVER ) ) {
			wp_schedule_event( $next, self::INTERVAL, self::RECOVER );
		}
	}

	public function notice(): void {
		if ( ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) || ! \TYStudio\TaxJP\Admin\NoticeScope::applies() ) {
			return;
		}
		try {
			$cutoff  = $this->clock->now()->modify( '-5 minutes' );
			$overdue = $this->store->hasOverdue( $cutoff ) || ( did_action( 'woocommerce_init' ) && \TYStudio\TaxJP\Adapters\WooCommerce\RateImportTasks::pending( $cutoff ) > 0 );
		} catch ( RuntimeException $error ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			esc_html_e( 'The tax plugin could not read the job queue. Check the database connection and plugin table permissions.', 'tystudio-japanese-tax-and-store-records' );
			echo '</p></div>';
			return;
		}
		if ( $overdue ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			esc_html_e( 'A scheduled job of this plugin is at least five minutes late. Check that WordPress cron or the WooCommerce action queue is running. On a site with few visits, automatic runs can be delayed. If this continues, ask your hosting company to run wp-cron.php regularly with a server cron job.', 'tystudio-japanese-tax-and-store-records' );
			echo '</p>';
			// The job history screen exists only with WooCommerce. Users who see this notice can open it.
			if ( did_action( 'woocommerce_init' ) ) {
				echo '<p><a href="' . esc_url( add_query_arg( 'page', \TYStudio\TaxJP\Admin\ProductJobsPage::SLUG, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Product changes and history', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
			echo '</div>';
		}
	}

	/** Cancel queue notifications while retaining durable jobs and snapshots. */
	public static function deactivate( bool $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			self::deactivate_site( false, false );
			return;
		}

		$network = get_current_network_id();
		$origin  = get_current_blog_id();
		$offset  = 0;
		do {
			$sites = get_sites(
				array(
					'network_id' => $network,
					'fields'     => 'ids',
					'orderby'    => 'id',
					'order'      => 'ASC',
					'number'     => 100,
					'offset'     => $offset,
				)
			);
			foreach ( $sites as $site ) {
				switch_to_blog( (int) $site );
				try {
					self::deactivate_site( true, (int) $site !== $origin );
				} finally {
					restore_current_blog();
				}
			}
			$offset += count( $sites );
		} while ( 100 === count( $sites ) );
	}

	private static function deactivate_site( bool $network_wide, bool $switched ): void {
		\TYStudio\TaxJP\Audit\AuditRuns::deactivateSite();
		wp_unschedule_hook( self::RUN );
		wp_unschedule_hook( self::RATE_IMPORT );
		wp_unschedule_hook( self::RECOVER );
		if ( ! $switched && did_action( 'action_scheduler_init' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
			return;
		}
		// Table presence alone cannot establish which backend a different site actually used.
		if ( $network_wide && 'ActionScheduler_DBStore' === get_option( self::STORE_OPTION ) && get_option( 'schema-ActionScheduler_StoreSchema' ) ) {
			if ( did_action( 'action_scheduler_init' ) && self::standard_action_store() ) {
				as_unschedule_all_actions( '', array(), self::GROUP );
			} else {
				self::cancel_stored_actions();
			}
		}
	}

	private static function standard_action_store(): bool {
		return class_exists( 'ActionScheduler', false ) && 'ActionScheduler_DBStore' === get_class( \ActionScheduler::store() );
	}

	private static function remember_action_store(): void {
		$store = self::standard_action_store() ? 'ActionScheduler_DBStore' : 'custom';
		if ( get_option( self::STORE_OPTION ) !== $store ) {
			update_option( self::STORE_OPTION, $store, false );
		}
	}

	/**
	 * Switching sites changes wpdb's prefix and option cache, but does not load the
	 * switched site's plugins. Only handle an existing standard AS custom table
	 * store. A custom storage implementation needs its own loaded API.
	 */
	private static function cancel_stored_actions(): void {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		foreach ( array( $actions, $groups ) as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				return;
			}
		}
		$columns       = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $actions ) );
		$group_columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $groups ) );
		if ( array_diff( array( 'action_id', 'hook', 'status', 'group_id', 'claim_id' ), $columns ) ||
			array_diff( array( 'group_id', 'slug' ), $group_columns ) ) {
			return;
		}
		// AS 4 releases the unique reservation when cancelling. Older stores have no such column.
		if ( in_array( 'unique_key', $columns, true ) ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status=%s, unique_key=NULL WHERE status=%s AND claim_id=0 AND hook IN (%s,%s,%s)
				AND group_id IN (SELECT group_id FROM %i WHERE slug=%s)',
					$actions,
					'canceled',
					'pending',
					self::RUN,
					self::RECOVER,
					self::RATE_IMPORT,
					$groups,
					self::GROUP
				)
			);
		} else {
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status=%s WHERE status=%s AND claim_id=0 AND hook IN (%s,%s,%s)
				AND group_id IN (SELECT group_id FROM %i WHERE slug=%s)',
					$actions,
					'canceled',
					'pending',
					self::RUN,
					self::RECOVER,
					self::RATE_IMPORT,
					$groups,
					self::GROUP
				)
			);
		}
		if ( false === $updated ) {
			throw new RuntimeException( 'The site job notifications could not be cancelled.' );
		}
	}

	private static function uses_action_scheduler(): bool {
		return ( ! is_multisite() || ! ms_is_switched() ) && did_action( 'woocommerce_loaded' ) > 0 && did_action( 'action_scheduler_init' ) > 0;
	}

	private function enqueue( int $id, int $timestamp, bool $continuation = false ): void {
		self::notify( self::RUN, array( $id ), $timestamp, $continuation );
	}

	public static function enqueueRateImport( string $ticket, int $timestamp ): void {
		self::notify( self::RATE_IMPORT, array( $ticket ), $timestamp, false );
	}

	private static function notify( string $hook, array $args, int $timestamp, bool $continuation ): void {
		if ( self::uses_action_scheduler() ) {
			if ( ! $continuation && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
				return;
			}
			// AS versions before 4.0 use hook + group alone for unique inserts.
			// We already checked the job ID. Concurrent notifications are safe under the store lock.
			if ( as_schedule_single_action( $timestamp, $hook, $args, self::GROUP ) ) {
				return;
			}
		}
		if ( ! wp_next_scheduled( $hook, $args ) ) {
			wp_schedule_single_event( $timestamp, $hook, $args );
		}
	}
}
