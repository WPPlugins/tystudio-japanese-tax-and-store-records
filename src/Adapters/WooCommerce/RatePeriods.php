<?php
/** Merchant-entered purchase rate periods, bound to the original WooCommerce rate and locations. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Japan\SetupStore;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class RatePeriods {
	private const SECTION = 'rate_periods';

	public static function all(): array {
		return SetupStore::readSection( self::SECTION, array() );
	}

	private static function digest( array $periods ): string {
		return hash( 'sha256', wp_json_encode( array( get_current_blog_id(), $periods ), JSON_THROW_ON_ERROR ) );
	}

	public static function revision(): string {
		return self::digest( self::all() );
	}

	private static function reviewed( string $revision ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			throw new DomainException( 'permission' );
		}
		$periods = self::all();
		if ( ! hash_equals( self::digest( $periods ), $revision ) ) {
			throw new DomainException( 'stale' );
		}
		return $periods;
	}

	private static function date( string $day ): bool {
		if ( ! preg_match( '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $day, $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	public static function matches( int $id, string $signature ): bool {
		global $wpdb;
		if ( $id < 1 || ! preg_match( '/\A[a-f0-9]{64}\z/', $signature ) ) {
			return false;
		}
		$row      = TaxRateTable::records( $wpdb, '', '', $id );
		$observed = $row[ $id ]['signature'] ?? null;
		return is_string( $observed ) && hash_equals( $signature, $observed );
	}

	public static function add( int $id, string $signature, string $from, string $until, string $percent, string $revision ): void {
		$before = self::reviewed( $revision );
		if ( ! self::date( $from ) || ( '' !== $until && ( ! self::date( $until ) || $until <= $from ) ) ) {
			throw new DomainException( 'date' );
		}
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]?|100)\z/', $percent ) ) {
			throw new DomainException( 'percent' );
		}
		if ( ! self::matches( $id, $signature ) ) {
			throw new DomainException( 'rate_changed' );
		}
		if ( count( $before ) >= 200 ) {
			throw new DomainException( 'limit' );
		}
		foreach ( $before as $period ) {
			if ( $id === $period['id'] && ( '' === $until || $period['from'] < $until ) && ( '' === $period['until'] || $from < $period['until'] ) ) {
				throw new DomainException( 'overlap' );
			}
		}
		$next                        = $before;
		$next[ wp_generate_uuid4() ] = array(
			'id'        => $id,
			'signature' => $signature,
			'from'      => $from,
			'until'     => $until,
			'percent'   => (int) $percent,
		);
		SetupStore::saveSection( self::SECTION, array(), $before, $next );
	}

	public static function remove( string $key, string $revision ): void {
		$before = self::reviewed( $revision );
		if ( ! isset( $before[ $key ] ) ) {
			throw new DomainException( 'stale' );
		}
		$next = $before;
		unset( $next[ $key ] );
		SetupStore::saveSection( self::SECTION, array(), $before, $next );
	}

	/** The end date is the first local day on which the override no longer applies. */
	public static function recordsAt( DateTimeImmutable $at ): array {
		$day     = $at->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
		$periods = self::all();
		$active  = array();
		foreach ( $periods as $key => $period ) {
			if ( $period['from'] <= $day && ( '' === $period['until'] || $day < $period['until'] ) && self::matches( $period['id'], $period['signature'] ) ) {
				$active[ $period['id'] ] = array(
					'key'    => $key,
					'period' => $period,
				);
			}
		}
		if ( ! $active ) {
			return array();
		}
		$audit = self::audit();
		if ( ! $audit || $audit['periods'] !== $periods ) {
			return array();
		}
		foreach ( $active as &$record ) {
			$record['registration_id']   = $audit['id'];
			$record['registration_hash'] = $audit['hash'];
			$record['purchased_utc']     = $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		}
		unset( $record );
		ksort( $active, SORT_NUMERIC );
		return $active;
	}

	/** Read one immutable merchant settings snapshot, including after a period was cancelled. */
	public static function audit( ?int $id = null ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'tytj_changelog';
		$row   = null === $id
			? $wpdb->get_row( $wpdb->prepare( 'SELECT id,new_value FROM %i WHERE setting_key=%s ORDER BY id DESC LIMIT 1', $table, self::SECTION ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT id,new_value FROM %i WHERE setting_key=%s AND id=%d', $table, self::SECTION, $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$periods = $row ? json_decode( $row['new_value'], true ) : null;
		return is_array( $periods ) ? array(
			'id'      => (int) $row['id'],
			'periods' => $periods,
			'hash'    => self::digest( $periods ),
		) : null;
	}

	public static function active( DateTimeImmutable $at ): array {
		return array_map( static fn( array $entry ): int => $entry['period']['percent'], self::recordsAt( $at ) );
	}

	/** The native percentage can also cross a scheduled boundary after checkout. */
	public static function nativePeriod( array $periods, int $id, string $signature, string $day, int $percent ): ?array {
		$from  = '';
		$until = '';
		$found = false;
		foreach ( $periods as $period ) {
			if ( $id !== $period['id'] || $signature !== $period['signature'] ) {
				continue;
			}
			if ( PurchaseRateEvidence::contains( $period, $day ) ) {
				return null;
			}
			$found = true;
			if ( $period['from'] > $day && ( '' === $until || $period['from'] < $until ) ) {
				$until = $period['from'];
			} elseif ( '' !== $period['until'] && $period['until'] <= $day && $period['until'] > $from ) {
				$from = $period['until'];
			}
		}
		return $found ? array(
			'id'        => $id,
			'signature' => $signature,
			'from'      => $from,
			'until'     => $until,
			'percent'   => $percent,
		) : null;
	}

	public static function nativeRecord( int $id, int $percent, DateTimeImmutable $at ): ?array {
		$periods = self::all();
		$day     = $at->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
		foreach ( $periods as $configured ) {
			if ( $configured['id'] !== $id || ! self::matches( $id, $configured['signature'] ) ) {
				continue;
			}
			$period = self::nativePeriod( $periods, $id, $configured['signature'], $day, $percent );
			$audit  = $period ? self::audit() : null;
			if ( $audit && $audit['periods'] === $periods ) {
				return array(
					'key'               => 'native',
					'period'            => $period,
					'registration_id'   => $audit['id'],
					'registration_hash' => $audit['hash'],
					'purchased_utc'     => $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				);
			}
			break;
		}
		return null;
	}
}
