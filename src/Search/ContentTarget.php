<?php
/** Compare exact approved editorial values, then invalidate WordPress caches after the database commit. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Search;

use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Snapshot\ApprovedTarget;
use TYStudio\TaxJP\Snapshot\JobRepository;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use wpdb;

final class ContentTarget implements ApprovedTarget {
	public const TYPE   = 'content_text';
	private const EVENT = 'tytj_search_cache_';
	private const RETRY = 'tytj_search_retry_';

	public static function item( array $record, string $replacement ): array {
		$old = array(
			'key'    => $record['key'],
			'owner'  => $record['owner'],
			'author' => $record['author'],
			'type'   => $record['type'],
			'raw'    => $record['raw'],
		);
		return array(
			'object_type' => self::TYPE,
			'object_id'   => (string) $record['id'],
			'field'       => $record['field'],
			'old_value'   => json_encode( $old, JSON_THROW_ON_ERROR ),
			'new_value'   => json_encode( array_replace( $old, array( 'raw' => $replacement ) ), JSON_THROW_ON_ERROR ),
		);
	}

	public function supports( string $field ): bool {
		return in_array( $field, ContentCatalog::FIELDS, true );
	}

	public function applyConfirmed( array $item, wpdb $transaction ): bool|string {
		$field = $item['field'];
		$id    = (int) $item['object_id'];
		$actor = (int) $item['user_id'];
		if ( ! $this->supports( $field ) || $id < 1 || (string) $id !== $item['object_id'] ) {
			return JobRepository::UNAVAILABLE;
		}
		$record = ( new ContentCatalog( $transaction ) )->one( $field, $id, $actor );
		$new    = json_decode( $item['new_value'], true, 8 );
		if ( ! $record || ! is_string( $record['raw'] ) || ! is_array( $new ) || ! is_string( $new['raw'] ?? null ) ) {
			return false;
		}
		$expected = self::item( $record, $new['raw'] );
		if ( $expected['old_value'] !== $item['old_value'] || $expected['new_value'] !== $item['new_value'] || $new['raw'] === $record['raw'] ) {
			return false;
		}
		// Even a malformed queued command can only substitute whole-yen digits.
		try {
			$search = new YenText();
			$before = new StoredText( $record['raw'], $search, $record['key'] );
			$after  = new StoredText( $new['raw'], $search, $record['key'] );
			$prices = count( $before->matches() );
			$zeros  = array_fill( 0, $prices, '0' );
			if ( ! $prices || count( $after->matches() ) !== $prices || $before->replace( $zeros ) !== $after->replace( $zeros ) ) {
				return false;
			}
		} catch ( DomainException $error ) {
			return false;
		}
		$db     = $transaction;
		$tables = 'site_option' === $field ? array( $db->options ) : array( $db->posts, $db->options );
		if ( 'post_meta' === $field ) {
			$tables[] = $db->postmeta;
		}
		if ( ! $db instanceof \WP_SQLite_DB ) {
			$in       = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
			$verified = $db->get_var( $db->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$in}) AND ENGINE='InnoDB'", $tables ) );
			if ( count( $tables ) !== (int) $verified ) {
				return JobRepository::UNAVAILABLE;
			}
		}
		$post = "ID=%d AND post_author=%d AND HEX(post_type)=HEX(%s) AND HEX(post_status)=HEX('publish') AND LENGTH(post_password)=0";
		if ( 'site_option' === $field ) {
			$sql = $db->prepare( "UPDATE {$db->options} SET option_value=%s WHERE option_id=%d AND HEX(option_name)=HEX(%s) AND HEX(option_value)=HEX(%s)", $new['raw'], $id, $record['key'], $record['raw'] );
		} elseif ( 'post_meta' === $field ) {
			$sql = $db->prepare(
				"UPDATE {$db->postmeta} SET meta_value=%s WHERE meta_id=%d AND post_id=%d AND HEX(meta_key)=HEX(%s) AND HEX(meta_value)=HEX(%s)
				AND EXISTS (SELECT ID FROM {$db->posts} WHERE {$post})",
				$new['raw'],
				$id,
				$record['owner'],
				$record['key'],
				$record['raw'],
				$record['owner'],
				$record['author'],
				$record['type']
			);
		} else {
			$now = ( new Clock() )->now();
			$sql = $db->prepare(
				"UPDATE {$db->posts} SET {$field}=%s,post_modified=%s,post_modified_gmt=%s WHERE {$post} AND HEX({$field})=HEX(%s)",
				$new['raw'],
				$now->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' ),
				$now->format( 'Y-m-d H:i:s' ),
				$id,
				$record['author'],
				$record['type'],
				$record['raw']
			);
		}
		$changed = $db->query( $sql );
		if ( false === $changed ) {
			throw new RuntimeException( 'Editorial update failed.' );
		}
		if ( 1 !== $changed ) {
			return false;
		}
		// This notification commits or rolls back with the edit, even if PHP exits.
		$event = array(
			'owner'  => $record['owner'],
			'option' => 'site_option' === $field ? $record['key'] : '',
		);
		if ( 1 !== $db->insert(
			$db->options,
			array(
				'option_name'  => self::EVENT . bin2hex( random_bytes( 16 ) ),
				'option_value' => json_encode(
					$event,
					JSON_THROW_ON_ERROR
				),
				'autoload'     => 'no',
			)
		) ) {
			throw new RuntimeException( 'Could not retain the editorial cache notification.' );
		}
		return true;
	}

	public static function reconcile(): void {
		global $wpdb;
		$timestamp = ( new Clock() )->now()->getTimestamp();
		$events    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id,option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s
			OR (option_name LIKE %s AND option_name<%s) ORDER BY option_id LIMIT 100",
				$wpdb->esc_like( self::EVENT ) . '%',
				$wpdb->esc_like( self::RETRY ) . '%',
				self::RETRY . sprintf( '%010d', $timestamp + 1 ) . '_'
			),
			ARRAY_A
		);
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		foreach ( $events as $event ) {
			$data  = json_decode( $event['option_value'], true, 4 );
			$where = array(
				'option_id'    => (int) $event['option_id'],
				'option_name'  => $event['option_name'],
				'option_value' => $event['option_value'],
			);
			try {
				if ( ! empty( $GLOBALS['_wp_suspend_cache_invalidation'] ) ) {
					throw new RuntimeException( 'WordPress cache invalidation is suspended.' );
				}
				if ( isset( $data['owner'] ) && is_int( $data['owner'] ) && $data['owner'] > 0 ) {
					clean_post_cache( $data['owner'] );
				} elseif ( in_array( $data['option'] ?? null, ContentCatalog::OPTIONS, true ) ) {
					wp_cache_delete( $data['option'], 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
			} catch ( Throwable ) {
				// Keep this notification for the next recovery without blocking its siblings.
				$name = self::RETRY . sprintf( '%010d', $timestamp + 300 ) . '_' . substr( $event['option_name'], -32 );
				if ( false === $wpdb->update( $wpdb->options, array( 'option_name' => $name ), $where ) ) {
					throw new RuntimeException( 'Could not reschedule an editorial cache notification.' );
				}
				continue;
			}
			if ( false === $wpdb->delete( $wpdb->options, $where ) ) {
				throw new RuntimeException( 'Could not settle an editorial cache notification.' );
			}
		}
	}

	public static function cacheWaiting(): bool {
		global $wpdb;
		$waiting = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( self::RETRY ) . '%' ) );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		return (bool) $waiting;
	}
}
