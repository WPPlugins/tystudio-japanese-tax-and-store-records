<?php
/** Append-only, site-local document series. One INSERT commits the number and exact printable bytes. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Documents;

use DateTimeZone;
use DomainException;
use RuntimeException;
use UnexpectedValueException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use WC_Order;
use wpdb;

final class DocumentStore {
	public function __construct( private wpdb $db, private Clock $clock ) {}

	private function table(): string {
		return $this->db->prefix . 'tytj_documents'; }

	public function profile(): array {
		Schema::ensure();
		$row = $this->db->get_row( $this->db->prepare( 'SELECT id,settings FROM %i ORDER BY id DESC LIMIT 1', $this->db->prefix . 'tytj_document_profiles' ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		return $row ? array( 'revision' => (int) $row['id'] ) + json_decode( $row['settings'], true, 16, JSON_THROW_ON_ERROR )
			: array(
				'revision'     => 0,
				'issuer'       => '',
				'registration' => '',
				'rounding'     => 'floor',
				'enabled'      => DocumentData::TYPES,
			);
	}

	/** Every settings change is a new revision. Prior merchant selections stay available. */
	public function saveProfile( array $form ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			throw new DomainException( 'permission' ); }
		$current = $this->profile();
		if ( ( $form['revision'] ?? null ) !== (string) $current['revision'] ) {
			throw new DomainException( 'stale' ); }
		$name         = $form['issuer'] ?? null;
		$registration = $form['registration'] ?? '';
		$mode         = $form['rounding'] ?? '';
		$types        = $form['enabled'] ?? array();
		if ( ! is_string( $name ) || '' === trim( $name ) || strlen( $name ) > 640 || preg_match( '/[<>\p{C}]/u', $name ) !== 0 ||
			! is_string( $registration ) || ( '' !== $registration && ! preg_match( '/\AT[0-9]{13}\z/', $registration ) ) ||
			! in_array( $mode, DocumentData::MODES, true ) || ! is_array( $types ) || array_filter( $types, static fn( $type ): bool => ! in_array( $type, DocumentData::TYPES, true ) ) ) {
			throw new DomainException( 'identity' ); }
		$settings = array(
			'issuer'       => trim( $name ),
			'registration' => $registration,
			'rounding'     => $mode,
			'enabled'      => array_values( array_intersect( DocumentData::TYPES, $types ) ),
		);
		PinnedWpdb::assertIdle( $this->db );
		if ( 1 !== $this->db->insert(
			$this->db->prefix . 'tytj_document_profiles',
			array(
				'id'         => $current['revision'] + 1,
				'settings'   => wp_json_encode( $settings ),
				'actor'      => get_current_user_id(),
				'changed_at' => $this->clock->now()->format( 'Y-m-d H:i:s' ),
			)
		) ) {
			throw new RuntimeException( 'Settings revision could not be saved.' ); }
	}

	private function secret( bool $create ): string {
		$name = 'tytj_document_signing_key';
		$sql  = $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $this->db->options, $name );
		$key  = $this->db->get_var( $sql );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		if ( null === $key && $create ) {
			$prior_copy = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE archive_mac IS NOT NULL LIMIT 1', $this->table() ) );
			PinnedWpdb::requireSuccessfulRead( $this->db );
			if ( $prior_copy ) {
				throw new UnexpectedValueException( 'Restore the original document signing key.' ); }
			// WordPress add_option() can replace the value on a duplicate-key race. An ordinary insert never rotates it.
			$prior = $this->db->suppress_errors( true );
			try {
				$this->db->insert(
					$this->db->options,
					array(
						'option_name'  => $name,
						'option_value' => bin2hex( random_bytes( 32 ) ),
						'autoload'     => 'no',
					)
				); } finally {
				$this->db->suppress_errors( $prior ); }
				$key = $this->db->get_var( $sql );
				PinnedWpdb::requireSuccessfulRead( $this->db );
		}
		if ( ! is_string( $key ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $key ) ) {
			throw new UnexpectedValueException( 'Document signing key unavailable.' ); }
		return $key;
	}

	private static function mac( string $archive, array $row, string $key ): string {
		$identity = array( $row['id'], $row['doc_number'], $row['doc_type'], $row['order_id'], $row['series_key'], $row['version'], $row['issued_at'], $row['status'] );
		return hash_hmac( 'sha256', implode( '|', $identity ) . '|' . $archive, $key );
	}

	public function read( int $id ): array {
		Schema::ensure();
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id=%d', $this->table(), $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		if ( ! $row ) {
			throw new DomainException( 'missing' ); }
		if ( ! is_string( $row['archive'] ) || ! is_string( $row['archive_mac'] ) || ! hash_equals( $row['archive_mac'], self::mac( $row['archive'], $row, $this->secret( false ) ) ) ) {
			throw new UnexpectedValueException( 'Document integrity check failed.' ); }
		$content = json_decode( $row['archive'], true, 32, JSON_THROW_ON_ERROR );
		if ( ! hash_equals( $row['file_hash'], hash( 'sha256', $content['html'] ) ) ) {
			throw new UnexpectedValueException( 'Document content mismatch.' ); }
		return array(
			'id'      => (int) $row['id'],
			'version' => (int) $row['version'],
			'number'  => $row['doc_number'],
			'series'  => $row['series_key'],
		) + $content;
	}

	public function issue( array $data ): int {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_shop_order', $data['order'] ) ) {
			throw new DomainException( 'permission' ); }
		$series = hash( 'sha256', implode( '|', array( $data['order'], $data['type'], $data['refund'], $data['period'] ?? '' ) ) );
		/** Optional local delivery proof. A new issue alone can establish the recipient. */
		$binding = apply_filters( 'tytj_document_delivery_binding', '', (int) $data['order'], (int) $data['owner'] );
		return $this->append( $series, $data, 1, '', is_string( $binding ) ? $binding : '' );
	}

	/** Reissue the selected verified historical version; concurrent retries converge on one next copy. */
	public function reissue( int $id, WC_Order $order ): int {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			throw new DomainException( 'permission' ); }
		$old  = $this->read( $id );
		$data = $old['data'];
		if ( $order->get_id() !== $data['order'] ) {
			throw new DomainException( 'order' ); }
		$data['refund_status'] = CheckedRead::run( static fn() => DocumentData::refundStatus( $order ) );
		// Payment instructions belong only to an order that still waits for payment. A reissue of an order paid
		// since then leaves them out of the saved data and so out of the printed copy, so nobody pays twice.
		if ( isset( $data['transfer_note'] ) && ! CheckedRead::run( static fn() => DocumentData::awaitingPayment( $order ) ) ) {
			unset( $data['transfer_note'] );
		}
		return $this->append( $old['series'], $data, $old['version'] + 1, $old['number'], $old['delivery_binding'] ?? '' );
	}

	private function append( string $series, array $data, int $version, string $number, string $binding ): int {
		PinnedWpdb::assertIdle( $this->db );
		Schema::ensure();
		$table = $this->table();
		$key   = $this->secret( true );
		$now   = $this->clock->now();
		$prior = $this->db->suppress_errors( true );
		try {
			for ( $attempt = 0; $attempt < 8; ++$attempt ) {
				$last = $this->db->get_var( $this->db->prepare( 'SELECT MAX(id) FROM %i', $table ) );
				PinnedWpdb::requireSuccessfulRead( $this->db );
				$id       = (int) $last + 1;
				$existing = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE series_key=%s AND version=%d', $table, $series, $version ) );
				PinnedWpdb::requireSuccessfulRead( $this->db );
				if ( $existing ) {
					$copy = $this->read( (int) $existing );
					// A changed selection must never masquerade as a successful new issue.
					if ( $copy['data'] !== $data ) {
						throw new DomainException( 'issued' ); }
					return (int) $existing;
				}
				$doc_number = '' !== $number ? $number : sprintf( 'TY-%010d', $id );
				$html       = DocumentHtml::render( $data, $doc_number, $version, $now->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' ) );
				$content    = array(
					'data' => $data,
					'html' => $html,
				);
				if ( preg_match( '/\A[a-f0-9]{64}\z/', $binding ) ) {
					$content['delivery_binding'] = $binding;
				}
				$archive            = json_encode( $content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
				$row                = array(
					'id'         => $id,
					'doc_type'   => $data['type'],
					'doc_number' => $doc_number,
					'order_id'   => $data['order'],
					'issued_at'  => $now->format( 'Y-m-d H:i:s' ),
					'version'    => $version,
					'status'     => $version > 1 ? 'reissue' : ( $data['refund_status'] ? $data['refund_status'] : 'original' ),
					'series_key' => $series,
					'file_hash'  => hash( 'sha256', $html ),
					'archive'    => $archive,
				);
				$row['archive_mac'] = self::mac( $archive, $row, $key );
				if ( 1 === $this->db->insert( $table, $row ) ) {
					return $id; }
				// Retry only a committed collision. An unrelated failed INSERT cannot release a document.
				$collision = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE id=%d OR (series_key=%s AND version=%d) LIMIT 1', $table, $id, $series, $version ) );
				PinnedWpdb::requireSuccessfulRead( $this->db );
				if ( ! $collision ) {
					break; }
			}
			throw new RuntimeException( 'Document archive write failed.' );
		} finally {
			$this->db->suppress_errors( $prior ); }
	}

	public function search( int $order, string $number = '', int $before = 0 ): array {
		Schema::ensure();
		$where = '1=1';
		$part  = 0;
		if ( preg_match( '/\A(TY-\d{10,})-(\d{2,})\z/', $number, $parts ) ) {
			$part = (int) $parts[2];
			if ( ! $part || sprintf( '%02d', $part ) !== $parts[2] ) {
				return array(); }
			$number = $parts[1];
		}
		if ( $order > 0 ) {
			$where .= $this->db->prepare( ' AND order_id=%d', $order ); }
		if ( '' !== $number ) {
			$where .= $this->db->prepare( ' AND doc_number=%s', $number ); }
		if ( $before > 0 ) {
			$where .= $this->db->prepare( ' AND id<%d', $before ); }
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id,doc_type,doc_number,order_id,issued_at,version FROM %i WHERE ', $this->table() ) . $where . ' ORDER BY id DESC LIMIT 51', ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $this->db );
		if ( $part && $rows ) {
			$copy = $this->read( (int) $rows[0]['id'] );
			if ( count( $copy['data']['periods'] ?? array() ) < $part ) {
				return array(); }
		}
		return $rows;
	}
}
