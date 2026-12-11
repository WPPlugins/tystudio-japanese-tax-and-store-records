<?php
/** Bounded, permission-checked reads of editorial text in the current site. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Search;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use wpdb;

final class ContentCatalog {
	public const FIELDS  = array( 'post_content', 'post_excerpt', 'post_meta', 'site_option' );
	public const OPTIONS = array( 'blogdescription', 'widget_text', 'widget_custom_html', 'widget_block' );
	public const META    = array( 'display_price', 'price_text' );
	public int $cursor   = 0;
	public bool $more    = false;

	public function __construct( private wpdb $db ) {}

	public static function allowed( int $actor ): bool {
		return $actor > 0 && ( user_can( $actor, 'manage_options' ) || user_can( $actor, 'manage_woocommerce' ) );
	}

	public function one( string $field, int $id, int $actor ): ?array {
		if ( $id <= 0 || ! self::allowed( $actor ) ) {
			return null;
		}
		return $this->select( $field, $id, 1, '', '', 0, $actor, true )[0] ?? null;
	}

	public function page( string $field, int $after, int $limit, string $from, string $to, int $category, int $actor ): array {
		if ( ! self::allowed( $actor ) || $after < 0 || $limit < 1 || $limit > 100 || $category < 0 || ( '' !== $to && '' !== $from && $to < $from ) ) {
			throw new DomainException( 'input' );
		}
		return $this->select( $field, $after, $limit, $from, $to, $category, $actor, false );
	}

	private static function utc_date( string $day, bool $end ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( 'Asia/Tokyo' ) );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $day ) {
			throw new DomainException( 'input' );
		}
		return ( $end ? $date->modify( '+1 day' ) : $date )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Image files are never opened. Only the stored filename and alternative text are candidates. */
	public function images( int $after, int $limit, string $from, string $to, int $category, int $actor ): array {
		if ( ! self::allowed( $actor ) || $after < 0 || $limit < 1 || $limit > 100 || $category < 0 || ( '' !== $from && '' !== $to && $from > $to ) ) {
			throw new DomainException( 'input' );
		}
		$db     = $this->db;
		$params = array( $after, 'image/%' );
		$where  = array(
			'a.ID>%d',
			'a.post_mime_type LIKE %s',
			"a.post_type='attachment'",
			"HEX(a.post_status)=HEX('inherit')",
			'LENGTH(a.post_password)=0',
			"HEX(p.post_status)=HEX('publish')",
			'LENGTH(p.post_password)=0',
		);
		$this->filters( $where, $params, $from, $to, $category );
		$sql        = "SELECT a.ID AS id,a.post_parent AS parent_id FROM {$db->posts} a INNER JOIN {$db->posts} p ON p.ID=a.post_parent WHERE "
			. implode( ' AND ', $where ) . ' ORDER BY a.ID LIMIT %d';
		$params[]   = $limit;
		$rows       = $this->read_rows( $db->prepare( $sql, $params ) );
		$more       = count( $rows ) === $limit;
		$cursor     = $after;
		$candidates = array();
		foreach ( $rows as $row ) {
			$cursor = (int) $row['id'];
			if ( ! user_can( $actor, 'edit_post', $cursor ) || ! $this->one( 'post_content', (int) $row['parent_id'], $actor ) ) {
				continue; }
			$meta = $this->read_rows( $db->prepare( "SELECT meta_key,meta_value FROM {$db->postmeta} WHERE post_id=%d AND meta_key IN ('_wp_attached_file','_wp_attachment_image_alt') AND LENGTH(meta_value)<=4096 ORDER BY meta_id LIMIT 3", $cursor ), OBJECT_K );
			$file = wp_basename( (string) ( $meta['_wp_attached_file']->meta_value ?? '' ) );
			$alt  = (string) ( $meta['_wp_attachment_image_alt']->meta_value ?? '' );
			if ( preg_match( '/menu|price|料金|価格|値札|メニュー|税込|税抜|円|￥|¥/iu', $file . ' ' . $alt ) ) {
				$candidates[] = array(
					'id'   => $cursor,
					'file' => $file,
					'alt'  => $alt,
				);
			}
		}
		$this->more   = $more;
		$this->cursor = $cursor;
		return $candidates;
	}

	private function filters( array &$where, array &$params, string $from, string $to, int $category ): void {
		foreach ( array( array( $from, '>=' ), array( $to, '<' ) ) as list( $day, $operator ) ) {
			if ( '' !== $day ) {
				$where[]  = "p.post_date_gmt {$operator} %s";
				$params[] = self::utc_date( $day, '<' === $operator );
			}
		}
		if ( $category ) {
			$db       = $this->db;
			$where[]  = "EXISTS (SELECT 1 FROM {$db->term_relationships} tr INNER JOIN {$db->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id WHERE tr.object_id=p.ID AND tt.term_id=%d AND tt.taxonomy='category')";
			$params[] = $category;
		}
	}

	/** Read one result and its corresponding wpdb error together. */
	private function read_rows( string $sql, string $format = ARRAY_A ): array {
		$rows = $this->db->get_results( $sql, $format );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $rows;
	}

	private function select( string $field, int $id, int $limit, string $from, string $to, int $category, int $actor, bool $exact ): array {
		if ( ! in_array( $field, self::FIELDS, true ) ) {
			throw new DomainException( 'input' );
		}
		$db     = $this->db;
		$params = array();
		if ( 'site_option' === $field ) {
			if ( ! user_can( $actor, 'manage_options' ) || $category || '' !== $from || '' !== $to ) {
				return array();
			}
			$sql    = "SELECT option_id AS id,0 AS owner,option_name AS title,option_name AS field_key,option_value AS raw FROM {$db->options}";
			$key    = 'option_id';
			$raw    = 'option_value';
			$where  = array( 'option_name IN (%s,%s,%s,%s)' );
			$params = self::OPTIONS;
		} else {
			$sql   = " FROM {$db->posts} p";
			$where = array( 'LENGTH(p.post_password)=0', "HEX(p.post_status)=HEX('publish')" );
			// Additional public editor-backed types require an explicit site integration.
			$approved = apply_filters( 'tytj_search_post_types', array( 'post', 'page' ) );
			$types    = array();
			foreach ( is_array( $approved ) ? $approved : array() as $type ) {
				$obj = is_string( $type ) ? get_post_type_object( $type ) : null;
				if ( $obj && $obj->public && post_type_supports( $type, 'editor' )
					&& ! preg_match( '/^(?:product|shop_|wc_|wp_|attachment$|revision$|nav_menu_item$)/', $type ) ) {
					$types[] = $type;
				}
			}
			if ( ! $types ) {
				return array();
			}
			$where[] = 'p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$params  = $types;
			if ( 'post_meta' === $field ) {
				$sql    .= " INNER JOIN {$db->postmeta} m ON m.post_id=p.ID";
				$key     = 'm.meta_id';
				$raw     = 'm.meta_value';
				$label   = 'm.meta_key';
				$where[] = 'm.meta_key IN (%s,%s)';
				array_push( $params, ...self::META );
			} else {
				$key   = 'p.ID';
				$raw   = 'p.' . $field;
				$label = "''";
			}
			$sql = "SELECT {$key} AS id,p.ID AS owner,p.post_title AS title,{$label} AS field_key,{$raw} AS raw,p.post_author AS author,p.post_type AS type" . $sql;
			$this->filters( $where, $params, $from, $to, $category );
		}
		$where[]  = $key . ( $exact ? '=%d' : '>%d' );
		$params[] = $id;
		if ( ! $exact ) {
			$where[] = "({$raw} LIKE %s OR {$raw} LIKE %s OR {$raw} LIKE %s)";
			array_push( $params, '%円%', '%¥%', '%￥%' );
		}
		// Preclude fetching a huge option or page into PHP even on a small host.
		$sql          = str_replace( "{$raw} AS raw", "CASE WHEN LENGTH({$raw})<=1048576 THEN {$raw} ELSE NULL END AS raw", $sql );
		$sql         .= ' WHERE ' . implode( ' AND ', $where ) . " ORDER BY {$key} LIMIT %d";
		$params[]     = $limit;
		$rows         = $this->read_rows( $db->prepare( $sql, $params ) );
		$this->more   = count( $rows ) === $limit;
		$this->cursor = $id;
		$visible      = array();
		foreach ( $rows as $row ) {
			$this->cursor = (int) $row['id'];
			$owner        = (int) $row['owner'];
			if ( ( 'site_option' === $field && ! in_array( $row['field_key'], self::OPTIONS, true ) )
				|| ( 'post_meta' === $field && ! in_array( $row['field_key'], self::META, true ) ) ) {
				continue;
			}
			if ( $owner ) {
				$type = get_post_type_object( $row['type'] );
				if ( ! $type || ! user_can( $actor, $type->cap->edit_published_posts )
					|| ( $actor !== (int) $row['author'] && ! user_can( $actor, $type->cap->edit_others_posts ) ) ) {
					continue;
				}
			}
			if ( $owner && ( ! user_can( $actor, 'edit_post', $owner ) || ( 'post_meta' === $field && ! user_can( $actor, 'edit_post_meta', $owner, $row['field_key'] ) ) ) ) {
				continue;
			}
			$visible[] = array(
				'field'  => $field,
				'id'     => $this->cursor,
				'owner'  => $owner,
				'key'    => $row['field_key'],
				'raw'    => $row['raw'],
				'title'  => $row['title'],
				'author' => (int) ( $row['author'] ?? 0 ),
				'type'   => $row['type'] ?? '',
			);
		}
		return $visible;
	}
}
