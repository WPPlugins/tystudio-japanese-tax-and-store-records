<?php
/** Authenticated, site-local REST operations using the same approvals as the admin screens. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Rest;

use DomainException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductAccess;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductChange;
use TYStudio\TaxJP\Adapters\WooCommerce\RateImportTasks;
use TYStudio\TaxJP\Adapters\WooCommerce\WooCommerceAdapter;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Admin\AuditPage;
use TYStudio\TaxJP\Admin\ProductJobsPage;
use TYStudio\TaxJP\Http\Request;
use TYStudio\TaxJP\Audit\AuditRuns;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Reports\StoreOverview;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SiteApi {
	public static function register(): void {
		$routes = array(
			'/rules'                                    => array( 'GET', 'rules' ),
			'/status'                                   => array( 'GET', 'status' ),
			'/products/(?P<id>[1-9][0-9]*)/price'       => array( 'GET', 'price' ),
			'/products/by-sku'                          => array( 'POST', 'skuPrice' ),
			'/product-jobs/preview'                     => array( 'POST', 'preview' ),
			'/product-jobs/accepted'                    => array( 'POST', 'accepted' ),
			'/product-jobs/(?P<id>[1-9][0-9]*)/restore-accepted' => array( 'POST', 'restoreAccepted' ),
			'/product-jobs'                             => array( 'POST', 'approve' ),
			'/product-jobs/(?P<id>[1-9][0-9]*)'         => array( 'GET', 'progress' ),
			'/product-jobs/(?P<id>[1-9][0-9]*)/restore-preview' => array( 'GET', 'restorePreview' ),
			'/product-jobs/(?P<id>[1-9][0-9]*)/restore' => array( 'POST', 'restore' ),
			'/audits'                                   => array( 'GET', 'audits' ),
			'/audits/confirmation'                      => array( 'GET', 'auditConfirmation' ),
			'/audits/start'                             => array( 'POST', 'auditStart' ),
			'/tax-import/(?P<rate_action>preview|approve|status|restore-preview)' => array( 'POST', 'rateImport' ),
		);
		foreach ( $routes as $path => list( $method, $operation ) ) {
			register_rest_route(
				'tytj/v1',
				$path,
				array(
					'methods'             => $method,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ),
					'callback'            => static fn( WP_REST_Request $request ) => self::respond( $operation, $request ),
				)
			);
		}
	}

	private static function respond( string $operation, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			if ( 'rules' === $operation ) {
				$pack = LawPack::bundled();
				$data = array(
					'version'    => $pack->version,
					'status'     => $pack->status,
					'checked_on' => $pack->fetchedAt,
					'sources'    => $pack->sources,
				);
			} elseif ( 'status' === $operation ) {
				$data = StoreOverview::read( LawPack::bundled() );
			} else {
				if ( ! WooCommerceAdapter::available() ) {
					throw new DomainException( 'missing' ); }
				$data = self::shop( $operation, $request );
			}
			$code = in_array( $operation, array( 'approve', 'restore', 'auditStart' ), true ) ? 202 : 200;
			return new WP_REST_Response( $data, $code, array( 'Cache-Control' => 'private, no-store' ) );
		} catch ( DomainException $error ) {
			$reason = $error->getMessage();
			$status = match ( $reason ) {
				'permission' => 403, 'missing' => 404, 'changed', 'job' => 409, 'storage' => 503,
				'input', 'date', 'formula', 'rounding', 'method' => 400, default => 0,
			};
			if ( 0 === $status ) {
				return self::unavailable(); }
			$message = match ( $status ) {
				403 => __( 'Reopen this screen and try again.', 'tystudio-japanese-tax-and-store-records' ),
				404 => __( 'The requested store resource is unavailable.', 'tystudio-japanese-tax-and-store-records' ),
				409 => __( 'The selection or product data changed. Preview again before confirming.', 'tystudio-japanese-tax-and-store-records' ),
				503 => __( 'Product changes need the standard WordPress database connection and InnoDB tables, and cannot run with an external object cache. You can still preview.', 'tystudio-japanese-tax-and-store-records' ),
				default => __( 'Check the request fields.', 'tystudio-japanese-tax-and-store-records' ),
			};
			return new WP_Error( 'tytj_' . $reason, $message, array( 'status' => $status ) );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'tytj_unavailable', __( 'The operation could not be completed. Check the job history before retrying.', 'tystudio-japanese-tax-and-store-records' ), array( 'status' => 503 ) );
	}

	private static function shop( string $operation, WP_REST_Request $request ): array {
		if ( 'rateImport' === $operation ) {
			if ( strlen( $request->get_body() ) > 4 * 1024 * 1024 || ! is_array( $request->get_json_params() ) ) {
				throw new DomainException( 'input' );
			}
			return RateImportTasks::operation( $request->get_url_params()['rate_action'], $request->get_json_params() );
		}
		$raw = $request->get_url_params()['id'] ?? null;
		$id  = (int) $raw;
		if ( null !== $raw && (string) $id !== $raw ) {
			throw new DomainException( 'missing' ); }
		if ( 'progress' === $operation ) {
			return ProductJobsPage::progress( $id ); }
		if ( 'restorePreview' === $operation ) {
			$plan = ProductJobsPage::restorePreview( $id );
			$rows = array();
			foreach ( $plan['rows'] as $item ) {
				$field   = $item['field'];
				$initial = json_decode( $item['old_value'], true );
				$updated = json_decode( $item['new_value'], true );
				$rows[]  = array(
					'id'           => (int) $item['object_id'],
					'field'        => $field,
					'after_change' => $updated[ $field ] ?? null,
					'restore_to'   => $initial[ $field ] ?? null,
				);
			}
			return array(
				'rows'         => $rows,
				'eligible'     => count( $rows ),
				'excluded'     => $plan['excluded'],
				'confirmation' => ProductJobsPage::confirmation( $plan['digest'] ),
			);
		}
		if ( 'price' === $operation ) {
			$record = CheckedRead::run(
				static function () use ( $id ): ?array {
					if ( ! ProductAccess::canEdit( get_current_user_id(), $id ) ) {
						return null; }
					$product = wc_get_product( $id );
					return $product ? ( new WooCommerceAdapter() )->productRecord( $product ) : null;
				}
			);
			if ( ! $record ) {
				throw new DomainException( 'missing' ); }
			return array_intersect_key( $record, array_flip( array( 'id', 'parent_id', 'type', 'sku', 'price', 'regular_price', 'sale_price', 'currency', 'category', 'txn_type' ) ) );
		}
		if ( 'skuPrice' === $operation ) {
			$body = $request->get_json_params();
			$sku  = is_array( $body ) && is_string( $body['sku'] ?? null ) ? sanitize_text_field( $body['sku'] ) : '';
			if ( ! preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/u', $sku ) ) {
				throw new DomainException( 'input' ); }
			$record = CheckedRead::run(
				static function () use ( $sku ): ?array {
					$id = WooCommerceAdapter::uniqueSkuId( $sku );
					if ( ! $id || ! ProductAccess::canEdit( get_current_user_id(), $id ) ) {
						return null; }
					$product = wc_get_product( $id );
					return $product && $product->get_sku( 'edit' ) === $sku ? ( new WooCommerceAdapter() )->productRecord( $product ) + array( 'category_readable' => ProductChange::categoryReadable( $product ) ) : null;
				}
			);
			if ( ! $record ) {
				throw new DomainException( 'missing' ); }
			return array_intersect_key( $record, array_flip( array( 'id', 'sku', 'type', 'price', 'regular_price', 'sale_price', 'on_sale', 'currency', 'category', 'category_readable' ) ) );
		}
		if ( 'audits' === $operation ) {
			$runs = ( new AuditRuns() )->recent();
			return array(
				'runs' => array_map(
					static function ( array $run ): array {
						$summary = array_intersect_key( $run, array_flip( array( 'id', 'started_at', 'finished_at', 'range_from', 'range_until', 'order_count' ) ) );
						$summary['severity_counts'] = AuditRuns::severityCounts( $run['severity_counts'] ?? null );
						return $summary;
					},
					$runs
				),
			);
		}
		if ( 'auditConfirmation' === $operation ) {
			$id = wp_generate_uuid4();
			return array(
				'submission' => $id,
				'_wpnonce'   => wp_create_nonce( AuditPage::action( $id ) ),
			);
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			throw new DomainException( 'input' ); }
		if ( 'auditStart' === $operation ) {
			return array( 'audit' => AuditPage::submit( (array) Request::clean( $body, array_fill_keys( array( 'submission', 'from', 'to' ), Request::TOKEN ) ), 'POST' ) ); }
		$body = ProductJobsPage::body( $body );
		if ( in_array( $operation, array( 'accepted', 'restoreAccepted' ), true ) ) {
			return array( 'job' => ProductJobsPage::accepted( $body, $id ) );
		}
		if ( 'restore' === $operation ) {
			return array( 'job' => ProductJobsPage::undo( array( 'job' => (string) $id ) + $body ) ); }
		if ( 'approve' === $operation ) {
			return array( 'job' => ProductJobsPage::approve( $body ) ); }
		$plan = ProductJobsPage::preview( $body );
		$rows = array_map( static fn( array $row ): array => array_intersect_key( $row, array_flip( array( 'id', 'old', 'value', 'status' ) ) ), $plan['rows'] );
		return array(
			'rows'         => $rows,
			'eligible'     => count( $plan['items'] ),
			'confirmation' => ProductJobsPage::confirmation( $plan['digest'] ),
		);
	}
}
