<?php
/** Site-local, private named catalog filters. Saving a name never replaces an existing definition. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductSelection;
use TYStudio\TaxJP\Http\Request;

final class CatalogPresets {
	private static function prefix(): string {
		return 'tytj_catalog_filter_' . get_current_user_id() . '_';
	}

	/** The non-empty filters of a definition, each in the form its filter accepts. */
	private static function definition( array $input ): array {
		$fields = array();
		foreach ( array_merge( array( 'ids' ), ProductSelection::KEYS ) as $key ) {
			$value = $input[ $key ] ?? '';
			if ( ! is_string( $value ) ) {
				throw new DomainException( 'input' ); }
			if ( '' === $value ) {
				continue; }
			if ( 'ids' === $key ? ! ProductSelection::idList( $value ) : ! ProductSelection::valid( $key, $value ) ) {
				throw new DomainException( 'input' ); }
			$fields[ $key ] = $value;
		}
		if ( ! $fields ) {
			throw new DomainException( 'input' ); }
		return $fields;
	}

	public static function nonce( array $input ): string {
		return 'tytj_save_filter|' . get_current_blog_id() . '|' . hash( 'sha256', json_encode( self::definition( $input ), JSON_THROW_ON_ERROR ) );
	}

	public static function save( string $name, array $input ): string {
		ProductJobsPage::authorize();
		$name = Request::sanitized( $name, Request::TEXT, 180 );
		if ( null === $name || '' === $name ) {
			throw new DomainException( 'preset_name' ); }
		$key    = hash( 'sha256', $name );
		$option = self::prefix() . $key;
		$value  = json_encode(
			array(
				'name'    => $name,
				'filters' => self::definition( $input ),
			),
			JSON_THROW_ON_ERROR
		);
		// WordPress add_option() can run an upsert after its preliminary cache
		// check. The unique option_name must be insert-only even on concurrent saves.
		global $wpdb;
		$before = $wpdb->suppress_errors( true );
		try {
			$added = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)', $wpdb->options, $option, $value, 'no' ) );
			if ( 1 !== $added ) {
				$existing = CheckedRead::run( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $option ) ) );
				if ( null === $existing ) {
					throw new DomainException( 'storage' ); }
				if ( $value !== $existing ) {
					throw new DomainException( 'name' ); }
			}
		} finally {
			$wpdb->suppress_errors( $before );
		}
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $key;
	}

	public static function load( string $key ): ?array {
		ProductJobsPage::authorize();
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $key ) ) {
			return null; }
		global $wpdb;
		// A failed options read must not be cached by WordPress as a missing preset.
		$value  = CheckedRead::run( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::prefix() . $key ) ) );
		$record = is_string( $value ) ? json_decode( $value, true ) : null;
		return is_array( $record['filters'] ?? null ) ? $record['filters'] : null;
	}

	public static function names(): array {
		ProductJobsPage::authorize();
		global $wpdb;
		$prefix = self::prefix();
		$rows   = CheckedRead::run( static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 100', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A ) );
		$names  = array();
		foreach ( $rows as $row ) {
			$record = json_decode( $row['option_value'], true );
			if ( is_string( $record['name'] ?? null ) ) {
				$names[ substr( $row['option_name'], strlen( $prefix ) ) ] = $record['name']; }
		}
		return $names;
	}

	public static function handle(): void {
		try {
			ProductJobsPage::authorize();
			if ( ! Request::posted() ) {
				throw new DomainException( 'permission' );
			}
			$data = Request::fields(
				array(
					'ids'         => array( Request::LINES, 65536 ),
					'preset_name' => array( Request::TEXT, 180 ),
				) + array_intersect_key( ProductJobsPage::schema(), array_flip( ProductSelection::KEYS ) )
			);
			if ( null === $data ) {
				throw new DomainException( ProductJobsPage::refusal() );
			}
			if ( ! Request::verify( self::nonce( $data ) ) ) {
				throw new DomainException( 'permission' );
			}
			$key = self::save( is_string( $data['preset_name'] ?? null ) ? $data['preset_name'] : '', $data );
		} catch ( DomainException | RuntimeException $e ) {
			$status  = $e instanceof RuntimeException || 'storage' === $e->getMessage() ? 503 : ( 'permission' === $e->getMessage() ? 403 : 400 );
			$message = match ( true ) {
				503 === $status => __( 'The save could not be confirmed. Reload the page and check your saved filters.', 'tystudio-japanese-tax-and-store-records' ),
				'name' === $e->getMessage() => __( 'This name already has different filters. Choose another name.', 'tystudio-japanese-tax-and-store-records' ),
				default => ProductJobsView::error( $e->getMessage() ),
			};
			wp_die(
				esc_html( $message ),
				'',
				array(
					'response'  => (int) $status,
					'back_link' => true,
				)
			);
			return;
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => ProductJobsPage::SLUG,
					'preset' => $key,
				),
				admin_url( 'admin.php' )
			),
			303
		);
		exit;
	}
}
