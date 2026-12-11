<?php
/** Save the site's settings and their previous values on the same database connection. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan;

use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;

final class SetupStore {
	public static function read(): array {
		return self::readSection( 'setup', Settings::defaults() );
	}

	public static function readSection( string $key, array $defaults ): array {
		$settings = get_option( 'tytj_settings', array() );
		return self::section( is_array( $settings ) ? $settings : array(), $key, $defaults );
	}

	private static function section( array $settings, string $key, array $defaults ): array {
		$section = $settings[ $key ] ?? array();
		return array_replace( $defaults, is_array( $section ) ? $section : array() );
	}

	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	}

	/** Compare against the reviewed revision, including updates made in another browser tab. */
	public static function save( array $before, array $next ): void {
		self::saveSection( 'setup', Settings::defaults(), $before, $next );
	}

	public static function saveSection( string $key, array $defaults, array $before, array $next ): void {
		if ( ! self::allowed() ) {
			throw new DomainException( 'permission' ); }
		global $wpdb;
		PinnedWpdb::assertIdle( $wpdb );
		Schema::ensure();
		$db  = PinnedWpdb::borrow( $wpdb );
		$log = $db->prefix . 'tytj_changelog';
		if ( PinnedWpdb::connection( $db ) instanceof \mysqli ) {
			$tables = $db->get_col(
				$db->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s)',
					$log,
					$db->options
				)
			);
			if ( 2 !== count( $tables ) || array_diff( $tables, array( 'InnoDB' ) ) ) {
				throw new RuntimeException( 'Settings require transactional storage.' );
			}
		}
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'transaction' ); }
		try {
			if ( false === $db->query( $db->prepare( 'UPDATE %i SET option_value=option_value WHERE option_name=%s', $db->options, 'tytj_settings' ) ) ) {
				throw new RuntimeException( 'lock' );
			}
			$row = $db->get_row( $db->prepare( 'SELECT option_id,option_value FROM %i WHERE option_name=%s', $db->options, 'tytj_settings' ) );
			PinnedWpdb::requireSuccessfulRead( $db );
			$settings = $row && is_serialized( $row->option_value ) ? unserialize( $row->option_value, array( 'allowed_classes' => false ) ) : array();
			if ( ! is_array( $settings ) || ( $row && serialize( $settings ) !== $row->option_value ) ) {
				throw new RuntimeException( 'Unreadable settings.' );
			}
			if ( array_key_exists( $key, $settings ) && ! is_array( $settings[ $key ] ) ) {
				throw new DomainException( 'unreadable_section' ); }
			if ( self::section( $settings, $key, $defaults ) !== $before ) {
				throw new DomainException( 'stale' ); }
			if ( $next !== $before ) {
				$saved = $db->insert(
					$log,
					array(
						'user_id'     => get_current_user_id(),
						'setting_key' => $key,
						'old_value'   => json_encode( $before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ),
						'new_value'   => json_encode( $next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ),
						'created_at'  => ( new Clock() )->now()->format( 'Y-m-d H:i:s' ),
					)
				);
				if ( 1 !== $saved ) {
					throw new RuntimeException( 'history' ); }
				$settings[ $key ] = $next;
				$value            = serialize( $settings );
				$written          = $row ? $db->update( $db->options, array( 'option_value' => $value ), array( 'option_id' => $row->option_id ) )
					: $db->insert(
						$db->options,
						array(
							'option_name'  => 'tytj_settings',
							'option_value' => $value,
							'autoload'     => 'yes',
						)
					);
				if ( 1 !== $written ) {
					throw new RuntimeException( 'write' ); }
			}
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'commit' ); }
		} catch ( Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
		foreach ( array( 'tytj_settings', 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' ); }
	}
}
