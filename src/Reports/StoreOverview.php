<?php
/** Site-local, aggregate-only status for the dashboard and authorized managers. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Reports;

use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\RateImportTasks;
use TYStudio\TaxJP\Audit\AuditRuns;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class StoreOverview {
	/** Both dashboards use the most recently finished run in the audit history. */
	public static function latestCompletedAudit(): ?array {
		global $wpdb;
		$audit = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT finished_at, order_count, severity_counts FROM %i WHERE audit_key IS NOT NULL AND finished_at IS NOT NULL ORDER BY finished_at DESC, id DESC LIMIT 1',
				$wpdb->prefix . 'tytj_audit_runs'
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return $audit;
	}

	public static function read( LawPack $pack ): array {
		global $wpdb;
		Schema::ensure();
		$jobs = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $wpdb->prefix . 'tytj_jobs', 'scheduled' ) );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( ! is_numeric( $jobs ) ) {
			throw new RuntimeException( 'Could not count jobs.' ); }
		$audit    = self::latestCompletedAudit();
		$critical = null;
		if ( $audit ) {
			$counts   = AuditRuns::severityCounts( $audit['severity_counts'] ?? null );
			$critical = $counts[1] ?? 0;
		}
		return array(
			'plugin_version'         => (string) constant( 'TYStudio\\TaxJP\\VERSION' ),
			'pack_version'           => $pack->version,
			'pack_status'            => $pack->status,
			'scheduled_jobs'         => (int) $jobs + RateImportTasks::pending(),
			'last_audit_utc'         => $audit['finished_at'] ?? null,
			'high_priority_findings' => $critical,
		);
	}
}
