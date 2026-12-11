<?php
/** Durable, store-local approvals for adding or restoring WooCommerce tax rows. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Audit\TaxRateCsv;
use TYStudio\TaxJP\Audit\TaxRateCsvPlan;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Schedule\Scheduler;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use wpdb;

final class RateImportTasks {
	private const TASK   = 'tytj_rate_task_';
	private const RESULT = 'tytj_rate_result_';

	public static function register(): void {
		add_action( Scheduler::RATE_IMPORT, array( self::class, 'run' ) );
		add_action( 'tytj_recover_jobs', array( self::class, 'recover' ) );
	}

	private static function date( mixed $input ): string {
		$now = ( new Clock() )->now();
		if ( '' === $input ) {
			return $now->format( 'YmdHis' );
		}
		$format = 'Y-m-d\TH:i';
		$date   = is_string( $input ) && strlen( $input ) === 16 ? DateTimeImmutable::createFromFormat( '!' . $format, $input, new DateTimeZone( 'Asia/Tokyo' ) ) : false;
		if ( ! $date || $date->format( $format ) !== $input || $date <= $now ) {
			throw new DomainException( 'date' );
		}
		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'YmdHis' );
	}

	private static function sign( array $approval ): string {
		return hash_hmac( 'sha256', json_encode( array( get_current_blog_id(), home_url( '/' ), get_current_user_id(), $approval ), JSON_THROW_ON_ERROR ), wp_salt( 'auth' ) );
	}

	private static function offer( array $rows, array $command, mixed $at ): array {
		$command['due']     = self::date( $at );
		$command['request'] = bin2hex( random_bytes( 16 ) );
		$command['actor']   = get_current_user_id();
		$proof              = self::sign( $command );
		return array(
			'rows'     => $rows,
			'approval' => $command + array(
				'proof'    => $proof,
				'_wpnonce' => wp_create_nonce( 'tytj_rate_approve_' . $proof ),
			),
		);
	}

	public static function operation( string $action, array $input ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			throw new DomainException( 'permission' );
		}
		if ( 'approve' === $action ) {
			return self::approve( $input );
		}
		if ( 'preview' === $action ) {
			$classes = TaxRateTable::classes();
			$slug    = $input['class'] ?? null;
			$csv     = $input['csv'] ?? null;
			if ( ! is_string( $slug ) || ! isset( $classes[ $slug ] ) || ! is_string( $csv ) ) {
				throw new DomainException( 'input' );
			}
			$file     = TaxRateCsv::parse( $csv, $slug, $classes[ $slug ], TaxRateCsv::HEADERS );
			$statuses = TaxRateCsvPlan::statuses( TaxRateTable::rows( $slug, $classes[ $slug ] ), $file );
			$rows     = array_map(
				static fn( $row, $status ) => array(
					'row'   => $row,
					'state' => $status,
				),
				$file,
				$statuses
			);
			if ( ! in_array( 'add', $statuses, true ) ) {
				return array(
					'rows'     => $rows,
					'approval' => null,
				);
			}
			return self::offer(
				$rows,
				array(
					'operation' => 'add',
					'class'     => $slug,
					'file'      => $file,
					'decisions' => $statuses,
					'digest'    => TaxRateCsvPlan::digest( $slug, $file, $statuses ),
				),
				$input['at'] ?? ''
			);
		}
		$ticket = $input['ticket'] ?? null;
		if ( ! is_string( $ticket ) || ! self::ticket( $ticket ) ) {
			throw new DomainException( 'input' );
		}
		$command = self::read( self::TASK . $ticket );
		if ( ! $command || ( get_current_user_id() !== $command['actor'] && ! current_user_can( 'manage_options' ) ) ) {
			throw new DomainException( 'missing' );
		}
		$result = self::read( self::RESULT . $ticket ) ?? array( 'state' => 'scheduled' );
		if ( 'status' === $action ) {
			return $result + array(
				'ticket'    => $ticket,
				'due_utc'   => $command['due'],
				'operation' => $command['operation'],
				'rows'      => self::report_rows( $command, $result ),
			);
		}
		if ( 'restore-preview' !== $action ) {
			throw new DomainException( 'changed' );
		}
		if ( 'applied' !== $result['state'] ) {
			return array(
				'state'    => $result['state'],
				'rows'     => self::report_rows( $command, $result ),
				'approval' => null,
			);
		}
		$undo = TaxRateImport::previewUndo( $result['receipt'], true );
		if ( isset( $undo['restored_rows'] ) ) {
			return array(
				'state'    => 'restored',
				'rows'     => $undo['restored_rows'],
				'approval' => null,
			);
		}
		$rows = array_map(
			static fn( $r ) => array(
				'id'    => $r['id'],
				'row'   => $r['row'],
				'state' => $r['remove'] ? 'remove' : 'keep',
				'check' => $r['check'],
			),
			$undo['rows']
		);
		if ( ! $undo['remove'] ) {
			return array(
				'rows'     => $rows,
				'approval' => null,
			);
		}
		return self::offer(
			$rows,
			array(
				'operation'  => 'undo',
				'receipt'    => $result['receipt'],
				'remove_ids' => $undo['ids'],
				'digest'     => $undo['digest'],
			),
			$input['at'] ?? ''
		);
	}

	private static function report_rows( array $command, array $result ): array {
		if ( 'undo' === $command['operation'] ) {
			$done = 'restored' === $result['state'];
			$rows = TaxRateImport::inspectedRows( $command['receipt'], $done );
			if ( ! $done ) {
				$planned = array_fill_keys( $command['remove_ids'] ?? array(), true );
				foreach ( $rows as &$row ) {
					$row['state'] = isset( $command['remove_ids'] ) ? ( isset( $planned[ $row['id'] ] ) ? 'remove' : 'keep' ) : 'not_recorded';
				}
			}
			return $rows;
		}
		$written = array();
		if ( 'applied' === $result['state'] ) {
			foreach ( TaxRateImport::inspectedRows( $result['receipt'], false ) as $entry ) {
				$written[ json_encode( $entry['row'], JSON_THROW_ON_ERROR ) ] = $entry;
			}
		}
		$rows = array();
		foreach ( $command['file'] as $index => $row ) {
			$rows[] = $written[ json_encode( $row, JSON_THROW_ON_ERROR ) ] ?? array(
				'row'   => $row,
				'state' => $command['decisions'][ $index ] ?? 'not_recorded',
			);
		}
		return $rows;
	}

	private static function ticket( string $ticket ): bool {
		return 1 === preg_match( '/\A[0-9]{14}_[a-f0-9]{64}\z/', $ticket );
	}

	/** @phpstan-impure Another worker can commit an immutable result between reads. */
	private static function read( string $name, ?wpdb $db = null ): ?array {
		global $wpdb;
		$db ??= $wpdb;
		$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $db->options, $name ) );
		PinnedWpdb::requireSuccessfulRead( $db );
		return null === $raw ? null : json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
	}

	/** The native tax mutation and its externally visible completion share a single commit. */
	private static function append( string $name, array $data, ?wpdb $db = null ): void {
		global $wpdb;
		$db ??= $wpdb;
		$old = $db->suppress_errors( true );
		try {
			$written = $db->insert(
				$db->options,
				array(
					'option_name'  => $name,
					'option_value' => json_encode( $data, JSON_THROW_ON_ERROR ),
					'autoload'     => 'no',
				)
			);
			if ( 1 !== $written && self::read( $name, $db ) !== $data ) {
				throw new RuntimeException( 'rate_task_write' );
			}
		} finally {
			$db->suppress_errors( $old );
		}
	}

	private static function approve( array $command ): array {
		$proof = $command['proof'] ?? null;
		$nonce = $command['_wpnonce'] ?? null;
		unset( $command['proof'], $command['_wpnonce'] );
		if ( ! is_string( $proof ) || ! is_string( $nonce ) || ! hash_equals( self::sign( $command ), $proof ) ) {
			throw new DomainException( 'permission' );
		}
		$ticket = $command['due'] . '_' . $proof;
		if ( ! self::read( self::TASK . $ticket ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( $nonce ), 'tytj_rate_approve_' . $proof ) ) {
				throw new DomainException( 'permission' );
			}
			self::append( self::TASK . $ticket, $command );
		}
		if ( ! self::read( self::RESULT . $ticket ) ) {
			$at = DateTimeImmutable::createFromFormat( '!YmdHis', $command['due'], new DateTimeZone( 'UTC' ) );
			if ( false === $at ) {
				throw new DomainException( 'date' );
			}
			Scheduler::enqueueRateImport( $ticket, $at->getTimestamp() );
		}
		return array( 'ticket' => $ticket );
	}

	public static function run( string $ticket ): void {
		if ( ! self::ticket( $ticket ) || substr( $ticket, 0, 14 ) > ( new Clock() )->now()->format( 'YmdHis' ) || self::read( self::RESULT . $ticket ) ) {
			return;
		}
		$task = self::read( self::TASK . $ticket );
		if ( ! $task ) {
			return;
		}
		try {
			if ( ! user_can( $task['actor'], 'manage_woocommerce' ) ) {
				throw new DomainException( 'permission' );
			}
			$add  = 'add' === $task['operation'];
			$save = static function ( wpdb $db, array $result ) use ( $ticket, $add ): void {
				self::append( self::RESULT . $ticket, array( 'state' => $add ? 'applied' : 'restored' ) + $result, $db );
			};
			if ( $add ) {
				TaxRateImport::apply( $task['class'], $task['file'], $task['digest'], $task['request'], $task['actor'], $save );
			} else {
				TaxRateImport::undo( $task['receipt'], $task['actor'], $task['digest'], $save );
			}
		} catch ( DomainException $error ) {
			if ( ! self::read( self::RESULT . $ticket ) ) {
				self::append(
					self::RESULT . $ticket,
					array(
						'state'  => 'conflict',
						'reason' => $error->getMessage(),
					)
				);
			}
		}
	}

	public static function pending( ?DateTimeImmutable $until = null ): int {
		global $wpdb;
		$upper = null === $until ? 'z' : $until->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'YmdHis' ) . '_z';
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i a LEFT JOIN %i b ON b.option_name=CONCAT(%s,SUBSTR(a.option_name,%d)) WHERE a.option_name LIKE %s AND a.option_name<=%s AND b.option_id IS NULL',
				$wpdb->options,
				$wpdb->options,
				self::RESULT,
				strlen( self::TASK ) + 1,
				$wpdb->esc_like( self::TASK ) . '%',
				self::TASK . $upper
			)
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return (int) $count;
	}

	public static function recover(): void {
		global $wpdb;
		$now   = ( new Clock() )->now()->format( 'YmdHis' );
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT a.option_name FROM %i a LEFT JOIN %i b ON b.option_name=CONCAT(%s,SUBSTR(a.option_name,%d)) WHERE a.option_name LIKE %s AND a.option_name<=%s AND b.option_id IS NULL ORDER BY a.option_name LIMIT 25',
				$wpdb->options,
				$wpdb->options,
				self::RESULT,
				strlen( self::TASK ) + 1,
				$wpdb->esc_like( self::TASK ) . '%',
				self::TASK . $now . '_z'
			)
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		foreach ( $names as $name ) {
			self::run( substr( $name, strlen( self::TASK ) ) );
		}
	}
}
