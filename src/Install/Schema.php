<?php
/**
 * Per-site storage for jobs, immutable snapshots and transaction records.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Install;

use RuntimeException;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class Schema {
	public const VERSION = 11;

	public static function ensure(): void {
		$installed = (int) get_option( 'tytj_db_version', 0 );
		if ( $installed > self::VERSION ) {
			throw new RuntimeException( 'The installed TYStudio Japanese Tax and Store Records schema requires a newer plugin.' );
		}
		if ( self::VERSION !== $installed ) {
			self::install();
		}
	}

	/** Called in the current blog context; network sites are upgraded on first use. */
	public static function install(): void {
		global $wpdb;
		PinnedWpdb::assertIdle( $wpdb );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$previous = $wpdb->suppress_errors( true );
		try {
			// An interrupted get_option() can cache a miss for an existing version row.
			$before = self::stored_version();
			self::install_tables( $charset );
			if ( null === $before ) {
				// An ordinary INSERT cannot replace a version a concurrent installer just created.
				$wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => 'tytj_db_version',
						'option_value' => (string) self::VERSION,
						'autoload'     => 'no',
					)
				);
			} elseif ( (string) self::VERSION !== $before ) {
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => (string) self::VERSION ),
					array(
						'option_name'  => 'tytj_db_version',
						'option_value' => $before,
					)
				);
			}
			// Another worker may have completed the same upgrade; only the durable value counts.
			if ( (string) self::VERSION !== self::stored_version() ) {
				throw new RuntimeException( 'TYStudio Japanese Tax and Store Records could not save the installed schema version.' );
			}
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		foreach ( array( 'tytj_db_version', 'notoptions', 'alloptions' ) as $key ) {
			wp_cache_delete( $key, 'options' ); }
	}

	/** Read the actual marker immediately before DDL and after its conditional update. */
	private static function stored_version(): ?string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, 'tytj_db_version' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( null === $row ) {
			return null; }
		$value = (string) $row['option_value'];
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $value ) ) {
			throw new RuntimeException( 'The TYStudio Japanese Tax and Store Records schema version could not be verified.' );
		}
		if ( (int) $value > self::VERSION ) {
			throw new RuntimeException( 'The installed TYStudio Japanese Tax and Store Records schema requires a newer plugin.' );
		}
		return $value;
	}

	private static function install_tables( string $charset ): void {
		global $wpdb;
		foreach ( self::definitions() as $name => $definition ) {
			$table = $wpdb->prefix . 'tytj_' . $name;
			// Names are assembled exclusively from WP's validated prefix and the definitions below.
			dbDelta( "CREATE TABLE {$table} (\n{$definition}\n) ENGINE=InnoDB {$charset};" );
			$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
			preg_match_all( '/^([a-z][a-z_0-9]*) /m', $definition, $expected );
			if ( ! $columns || array_diff( $expected[1], $columns ) ) {
				throw new RuntimeException( 'TYStudio Japanese Tax and Store Records could not install all required table columns.' );
			}
			$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
			self::verify_indexes( $definition, $keys ?? array() );
			if ( in_array( $name, array( 'jobs', 'snapshots', 'fulfillment', 'settlements', 'documents', 'audit_runs', 'audit_findings' ), true ) && ! self::is_sqlite() ) {
				$engine = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
						$table
					)
				);
				if ( 0 !== strcasecmp( (string) $engine, 'InnoDB' ) ) {
					throw new RuntimeException( 'TYStudio Japanese Tax and Store Records requires transactional storage for this table.' );
				}
			}
		}
	}

	private static function verify_indexes( string $definition, array $rows ): void {
		$actual = array();
		foreach ( $rows as $row ) {
			$name                      = $row['Key_name'];
			$actual[ $name ]['unique'] = 0 === (int) $row['Non_unique'];
			$column                    = empty( $row['Sub_part'] ) ? $row['Column_name'] : '';
			$actual[ $name ]['columns'][ (int) $row['Seq_in_index'] ] = $column;
		}
		preg_match_all( '/^(PRIMARY KEY|UNIQUE KEY|KEY) +(\w+)? *\(([^)]+)\)/m', $definition, $indexes, PREG_SET_ORDER );
		foreach ( $indexes as [ , $kind, $name, $columns ] ) {
			$name = 'PRIMARY KEY' === $kind ? 'PRIMARY' : $name;
			if ( ! isset( $actual[ $name ] ) || ( 'KEY' !== $kind ) !== $actual[ $name ]['unique'] ) {
				throw new RuntimeException( 'TYStudio Japanese Tax and Store Records could not verify the required index uniqueness.' );
			}
			ksort( $actual[ $name ]['columns'] );
			if ( explode( ',', $columns ) !== array_values( $actual[ $name ]['columns'] ) ) {
				throw new RuntimeException( 'TYStudio Japanese Tax and Store Records could not verify the required index columns.' );
			}
		}
	}

	private static function is_sqlite(): bool {
		global $wpdb;
		return $wpdb instanceof \WP_SQLite_DB;
	}

	/** Each field occupies one line as required by WordPress dbDelta(). */
	private static function definitions(): array {
		return array(
			'jobs'              => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
type varchar(64) NOT NULL,
status varchar(16) NOT NULL,
params longtext NOT NULL,
submission_hash char(64) DEFAULT NULL,
restore_at datetime DEFAULT NULL,
restore_handled_at datetime DEFAULT NULL,
report_mail varchar(16) DEFAULT NULL,
report_revision bigint(20) unsigned NOT NULL DEFAULT 0,
report_attempt_at datetime DEFAULT NULL,
source_job_id bigint(20) unsigned DEFAULT NULL,
scheduled_at datetime NOT NULL,
started_at datetime DEFAULT NULL,
finished_at datetime DEFAULT NULL,
last_attempt_at datetime DEFAULT NULL,
last_progress_at datetime DEFAULT NULL,
user_id bigint(20) unsigned NOT NULL,
total bigint(20) unsigned NOT NULL DEFAULT 0,
done bigint(20) unsigned NOT NULL DEFAULT 0,
failed bigint(20) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY confirmed_submission (submission_hash),
KEY automatic_restore (restore_handled_at,status,restore_at,id),
KEY report_queue (report_mail,status,report_attempt_at,id),
KEY due_jobs (status,scheduled_at,id),
KEY source_job (source_job_id)',
			'snapshots'         => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
job_id bigint(20) unsigned NOT NULL,
target_hash char(64) NOT NULL,
object_type varchar(64) NOT NULL,
object_id varchar(191) NOT NULL,
field varchar(191) NOT NULL,
old_value longblob NOT NULL,
new_value longblob NOT NULL,
status varchar(16) NOT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY job_target (job_id,target_hash),
KEY job_page (job_id,status,id),
KEY job_history (job_id,id)',
			'fulfillment'       => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
line_id bigint(20) unsigned NOT NULL,
entry_seq bigint(20) unsigned NOT NULL,
request_id char(36) NOT NULL,
kind varchar(12) NOT NULL,
occurred_date_jst date NOT NULL,
units bigint(20) unsigned NOT NULL,
delivered bigint(20) unsigned NOT NULL,
received bigint(20) unsigned NOT NULL,
ordered_qty bigint(20) unsigned DEFAULT NULL,
gross_yen bigint(20) unsigned DEFAULT NULL,
rate_evidence longtext DEFAULT NULL,
user_id bigint(20) unsigned NOT NULL,
recorded_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY line_version (order_id,line_id,entry_seq),
UNIQUE KEY submission (request_id),
KEY order_history (order_id,id)',
			'settlements'       => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
revision bigint(20) unsigned NOT NULL,
request_id char(36) NOT NULL,
request_hash char(64) NOT NULL,
event varchar(12) NOT NULL,
paid bigint(20) unsigned NOT NULL,
net bigint(20) unsigned NOT NULL,
target bigint(20) unsigned NOT NULL,
detail text NOT NULL,
snapshot longtext NOT NULL,
user_id bigint(20) unsigned NOT NULL,
recorded_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY order_revision (order_id,revision),
UNIQUE KEY submission (request_id)',
			'evidence'          => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
order_id bigint(20) unsigned NOT NULL,
line_key varchar(100) NOT NULL,
capture_key char(64) DEFAULT NULL,
category varchar(32) NOT NULL,
rate int unsigned DEFAULT NULL,
reason_code varchar(64) NOT NULL,
qa_ref varchar(100) DEFAULT NULL,
pack_version varchar(40) NOT NULL,
inputs longtext NOT NULL,
resolved_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY captured_line (capture_key),
KEY order_line (order_id,line_key)',
			'documents'         => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
doc_type varchar(32) NOT NULL,
doc_number varchar(80) NOT NULL,
order_id bigint(20) unsigned NOT NULL,
issued_at datetime NOT NULL,
version int unsigned NOT NULL,
status varchar(20) NOT NULL,
file_hash char(64) NOT NULL,
series_key char(64) DEFAULT NULL,
archive longtext,
archive_mac char(64) DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY doc_version (doc_number,version),
UNIQUE KEY series_version (series_key,version),
KEY order_docs (order_id,issued_at)',
			'document_profiles' => 'id bigint(20) unsigned NOT NULL,
settings longtext NOT NULL,
changed_at datetime NOT NULL,
actor bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id)',
			'audit_runs'        => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
audit_key char(64) DEFAULT NULL,
range_from datetime DEFAULT NULL,
range_until datetime DEFAULT NULL,
order_limit_id bigint(20) unsigned NOT NULL DEFAULT 0,
order_cursor bigint(20) unsigned NOT NULL DEFAULT 0,
order_count bigint(20) unsigned NOT NULL DEFAULT 0,
started_at datetime NOT NULL,
finished_at datetime DEFAULT NULL,
findings longtext NOT NULL,
severity_counts longtext NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY request_key (audit_key),
KEY unfinished (finished_at,id),
KEY started (started_at)',
			'audit_findings'    => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
run_id bigint(20) unsigned NOT NULL,
order_id bigint(20) unsigned NOT NULL,
line_id bigint(20) unsigned NOT NULL,
rule_code varchar(40) NOT NULL,
severity tinyint(3) unsigned NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY rule_per_line (run_id,order_id,line_id,rule_code),
KEY run_severity (run_id,severity,id)',
			'changelog'         => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NOT NULL,
setting_key varchar(191) NOT NULL,
old_value longtext NOT NULL,
new_value longtext NOT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY created (created_at)',
		);
	}
}
