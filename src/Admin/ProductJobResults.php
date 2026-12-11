<?php
/** Operator-scoped results and opt-in delivery for one catalog job. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DomainException;
use Generator;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductAccess;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Reports\CatalogJobReport;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use TYStudio\TaxJP\Http\Request;

final class ProductJobResults {
	public static function register(): void {
		add_action( 'tytj_run_job', array( self::class, 'tryDeliver' ), 30 );
		add_action( 'tytj_recover_jobs', array( self::class, 'recover' ), 30 );
		add_action( 'admin_post_tytj_job_result_mail', array( self::class, 'handle' ) );
	}

	private static function job( int $id ): ?array {
		global $wpdb;
		Schema::ensure();
		$jobs = $wpdb->prefix . 'tytj_jobs';
		$row  = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT j.id,j.status,j.user_id,j.report_mail,j.report_revision FROM %i j LEFT JOIN %i source ON j.source_job_id=source.id
			WHERE j.id=%d AND (j.type='woo_product' OR (j.type='restore' AND source.type='woo_product'))",
				$jobs,
				$jobs,
				$id
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return $row;
	}

	private static function complete( array $job ): bool {
		return in_array( $job['status'], array( 'completed', 'failed', 'cancelled' ), true );
	}

	private static function report( int $id, int $owner, int $viewer ): array {
		return CheckedRead::run( static fn() => CatalogJobReport::summarize( self::rows( $id, $owner, $viewer ) ) );
	}

	private static function rows( int $id, int $owner, int $viewer ): Generator {
		global $wpdb;
		$cursor = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,object_id,field,status,old_value,new_value FROM %i WHERE job_id=%d AND id>%d AND object_type='wc_product' ORDER BY id LIMIT 100",
					$wpdb->prefix . 'tytj_snapshots',
					$id,
					$cursor
				),
				ARRAY_A
			);
			PinnedWpdb::requireSuccessfulRead( $wpdb );
			$ids = array_map( 'intval', array_column( $rows, 'object_id' ) );
			_prime_post_caches( $ids, false, false );
			$parents = array();
			foreach ( $ids as $product ) {
				$post = get_post( $product );
				if ( $post && 'product_variation' === $post->post_type && $post->post_parent ) {
					$parents[ (int) $post->post_parent ] = true; }
			}
			_prime_post_caches( array_keys( $parents ), false, false );
			foreach ( $rows as $row ) {
				$cursor  = (int) $row['id'];
				$product = (int) $row['object_id'];
				if ( ProductAccess::canEdit( $owner, $product ) && ( $viewer === $owner || ProductAccess::canEdit( $viewer, $product ) ) ) {
					yield $row;
				}
			}
			// Keep WordPress's in-process post cache bounded on large finished catalogs.
			if ( 100 === count( $rows ) && ! wp_using_ext_object_cache() && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( 100 === count( $rows ) );
	}

	private static function nonce( int $id, string $mode, string $revision ): string {
		return 'tytj_job_result|' . get_current_blog_id() . '|' . $id . '|' . $mode . '|' . $revision;
	}

	private static function url( int $id ): string {
		return add_query_arg(
			array(
				'page'   => ProductJobsPage::SLUG,
				'job'    => $id,
				'result' => '1',
			),
			admin_url( 'admin.php' )
		);
	}

	/** Change only the current owner's one-job consent. A transport attempt consumes it. */
	public static function preference( int $id, string $mode, string $nonce ): void {
		ProductJobsPage::authorize();
		if ( $id < 1 || ! in_array( $mode, array( 'request', 'cancel' ), true ) ) {
			throw new DomainException( 'permission' ); }
		$job = self::job( $id );
		if ( ! $job || get_current_user_id() !== (int) $job['user_id'] || ! wp_verify_nonce( sanitize_text_field( $nonce ), self::nonce( $id, $mode, (string) $job['report_revision'] ) ) ) {
			throw new DomainException( 'permission' ); }
		global $wpdb;
		$table = $wpdb->prefix . 'tytj_jobs';
		if ( 'request' === $mode ) {
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET report_mail='requested',report_revision=report_revision+1,report_attempt_at=NULL WHERE id=%d AND user_id=%d AND report_revision=%s AND report_mail IS NULL",
					$table,
					$id,
					get_current_user_id(),
					$job['report_revision']
				)
			);
		} else {
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET report_mail=NULL,report_revision=report_revision+1 WHERE id=%d AND user_id=%d AND report_revision=%s AND report_mail='requested'",
					$table,
					$id,
					get_current_user_id(),
					$job['report_revision']
				)
			);
		}
		if ( false === $changed ) {
			throw new RuntimeException( 'storage' ); }
		if ( 1 !== $changed ) {
			throw new DomainException( 'permission' ); }
	}

	public static function handle(): void {
		try {
			if ( ! Request::posted() ) {
				throw new DomainException( 'method' ); }
			$raw_id = Request::token( 'job' );
			$id     = (int) $raw_id;
			$mode   = Request::key( 'mode' );
			$nonce  = Request::nonce();
			if ( $id < 1 || (string) $id !== $raw_id || '' === $nonce ) {
				throw new DomainException( 'permission' ); }
			self::preference( $id, $mode, $nonce );
		} catch ( DomainException | RuntimeException $error ) {
			$status = $error instanceof RuntimeException ? 503 : ( 'method' === $error->getMessage() ? 405 : 403 );
			wp_die( esc_html( ProductJobsView::error( $error->getMessage() ) ), '', array( 'response' => (int) $status ) );
			return;
		}
		wp_safe_redirect( self::url( $id ), 303 );
		exit;
	}

	private static function lines( array $report ): array {
		$lines  = array( __( 'Results include currently editable products only.', 'tystudio-japanese-tax-and-store-records' ) );
		$titles = array(
			'applied'     => __( 'Applied changes', 'tystudio-japanese-tax-and-store-records' ),
			'conflict'    => __( 'Skipped after another edit', 'tystudio-japanese-tax-and-store-records' ),
			'review'      => __( 'Outcome needs verification', 'tystudio-japanese-tax-and-store-records' ),
			'skipped'     => __( 'Unavailable or expired', 'tystudio-japanese-tax-and-store-records' ),
			'unprocessed' => __( 'Unprocessed items', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( $titles as $key => $title ) {
			$lines[] = $title . ' · ' . $report['counts'][ $key ]; }
		if ( $report['prices'] ) {
			$amount  = $report['delta'];
			$lines[] = __( 'Total change in regular prices (JPY)', 'tystudio-japanese-tax-and-store-records' ) . ' · ' . ( null === $amount
				? __( 'Amount unavailable', 'tystudio-japanese-tax-and-store-records' ) : ( '0' === $amount || str_starts_with( $amount, '-' ) ? '' : '+' ) . $amount );
		}
		if ( $report['issues'] ) {
			$lines[] = __( 'Products requiring attention (first 20)', 'tystudio-japanese-tax-and-store-records' );
			foreach ( $report['issues'] as $product => $status ) {
				$lines[] = '#' . $product . ' · ' . ProductJobsView::label( $status ); }
		}
		return $lines;
	}

	public static function screen( int $id ): void {
		ProductJobsPage::progress( $id );
		$job = self::job( $id );
		if ( ! $job ) {
			throw new DomainException( 'job' ); }
		$owner = (int) $job['user_id'];
		echo '<h3>' . esc_html__( 'Execution result and email', 'tystudio-japanese-tax-and-store-records' ) . ' #' . esc_html( (string) $id ) . '</h3>';
		if ( self::complete( $job ) ) {
			foreach ( self::lines( self::report( $id, $owner, get_current_user_id() ) ) as $line ) {
				echo '<p>' . esc_html( $line ) . '</p>'; }
		} else {
			echo '<p>' . esc_html__( 'The result will be available when processing finishes.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		$history = add_query_arg(
			array(
				'page' => ProductJobsPage::SLUG,
				'job'  => $id,
			),
			admin_url( 'admin.php' )
		);
		echo '<p><a href="' . esc_url( $history ) . '">' . esc_html__( 'View all item statuses', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		if ( get_current_user_id() !== $owner ) {
			return; }
		$state = $job['report_mail'];
		if ( null !== $state && 'requested' !== $state ) {
			$message = match ( $state ) {
				'sent' => __( 'WordPress accepted the result email for delivery.', 'tystudio-japanese-tax-and-store-records' ),
				'sending' => __( 'Delivery has started. Check your inbox; a second copy will not be sent automatically.', 'tystudio-japanese-tax-and-store-records' ),
				default => __( 'The result email could not be delivered. The report is available here.', 'tystudio-japanese-tax-and-store-records' ),
			};
			echo '<p>' . esc_html( $message ) . '</p>';
			return;
		}
		$mode = null === $state ? 'request' : 'cancel';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tytj_job_result_mail">';
		echo '<input type="hidden" name="job" value="' . esc_attr( (string) $id ) . '"><input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">';
		wp_nonce_field( self::nonce( $id, $mode, (string) $job['report_revision'] ) );
		echo '<button class="button">' . esc_html( null === $state ? __( 'Email this result to my account', 'tystudio-japanese-tax-and-store-records' ) : __( 'Cancel this result email', 'tystudio-japanese-tax-and-store-records' ) ) . '</button></form>';
	}

	public static function recover(): void {
		global $wpdb;
		Schema::ensure();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE report_mail='requested' AND status IN ('completed','failed','cancelled') ORDER BY report_attempt_at,id LIMIT 10",
				$wpdb->prefix . 'tytj_jobs'
			)
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		foreach ( $ids as $id ) {
			self::tryDeliver( (int) $id ); }
	}

	public static function tryDeliver( int $id ): void {
		try {
			self::deliver( $id );
		} catch ( RuntimeException $error ) {
			// Give other pending reports a turn before retrying a temporarily unreadable result.
			global $wpdb;
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET report_attempt_at=%s WHERE id=%d AND report_mail='requested'",
					$wpdb->prefix . 'tytj_jobs',
					( new Clock() )->now()->format( 'Y-m-d H:i:s' ),
					$id
				)
			);
		}
	}

	private static function recipient( int $actor, bool $refresh = false ): ?\WP_User {
		return CheckedRead::run(
			static function () use ( $actor, $refresh ) {
				if ( $refresh ) {
					// Another request may have changed account details or roles during a long report.
					wp_cache_delete( $actor, 'users' );
					wp_cache_delete( $actor, 'user_meta' );
				}
				$account = get_userdata( $actor );
				return $account && is_email( $account->user_email ) && ( user_can( $account, 'manage_options' ) || user_can( $account, 'manage_woocommerce' ) ) ? $account : null;
			}
		);
	}

	public static function deliver( int $id ): void {
		$job = self::job( $id );
		if ( ! $job || 'requested' !== $job['report_mail'] || ! self::complete( $job ) ) {
			return; }
		$actor = (int) $job['user_id'];
		$user  = self::recipient( $actor );
		// Read before claiming. A storage failure can retry without consuming the send attempt.
		$report = $user ? self::report( $id, $actor, $actor ) : null;
		$fresh  = $user ? self::recipient( $actor, true ) : null;
		global $wpdb;
		$table = $wpdb->prefix . 'tytj_jobs';
		if ( ! $user || ! $fresh || null === $report || $user->user_email !== $fresh->user_email || $user->allcaps !== $fresh->allcaps ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET report_mail='failed' WHERE id=%d AND report_revision=%s AND report_mail='requested'", $table, $id, $job['report_revision'] ) );
			return;
		}
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET report_mail='sending' WHERE id=%d AND report_revision=%s AND report_mail='requested'", $table, $id, $job['report_revision'] ) );
		if ( false === $claimed ) {
			throw new RuntimeException( 'storage' ); }
		if ( 1 !== $claimed ) {
			return; }
		// wp_mail cannot transactionally acknowledge SMTP. Never replay an ambiguous delivery.
		$switched = switch_to_user_locale( $actor );
		try {
			/* translators: %d: catalog job number. */
			$subject  = sprintf( __( 'Catalog job #%d result', 'tystudio-japanese-tax-and-store-records' ), $id );
			$message  = implode( "\n", self::lines( $report ) ) . "\n\n" . self::url( $id );
			$accepted = wp_mail( $fresh->user_email, $subject, $message );
		} finally {
			if ( $switched ) {
				restore_previous_locale(); }
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET report_mail=%s WHERE id=%d AND report_mail='sending'", $table, $accepted ? 'sent' : 'failed', $id ) );
	}
}
