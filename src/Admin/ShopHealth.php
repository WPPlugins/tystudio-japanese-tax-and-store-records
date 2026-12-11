<?php
/** Local shop configuration checks for the WordPress Site Health screen. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use TYStudio\TaxJP\Core\Clock;

final class ShopHealth {
	public static function register( array $tests ): array {
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			return $tests; }
		$checks = array(
			'transport' => __( 'Shop HTTPS settings', 'tystudio-japanese-tax-and-store-records' ),
			'debug'     => __( 'Public PHP error display', 'tystudio-japanese-tax-and-store-records' ),
			'updates'   => __( 'Saved WordPress update checks', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( $checks as $method => $label ) {
			$tests['direct'][ 'tytj_shop_' . $method ] = array(
				'label' => $label,
				'test'  => array( self::class, $method ),
			);
		}
		return $tests;
	}

	private static function result( string $method, string $status = 'recommended', string $label = '', string $detail = '', string $action = '' ): array {
		return array(
			'test'        => 'tytj_shop_' . $method,
			'status'      => $status,
			'label'       => $label,
			'badge'       => array(
				'label' => __( 'Shop security', 'tystudio-japanese-tax-and-store-records' ),
				'color' => 'blue',
			),
			'description' => '' === $detail ? '' : '<p>' . esc_html( $detail ) . '</p>',
			'actions'     => $action,
		);
	}

	public static function transport(): array {
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			return self::result( 'transport' ); }
		$secure = 'https' === wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME ) &&
			'https' === wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_SCHEME );
		return self::result(
			'transport',
			$secure ? 'good' : 'critical',
			$secure ? __( 'Both WordPress addresses use HTTPS', 'tystudio-japanese-tax-and-store-records' ) : __( 'Review the shop’s HTTPS addresses', 'tystudio-japanese-tax-and-store-records' ),
			__( 'Checks the saved WordPress and site address schemes. Certificate validity must be checked in the browser.', 'tystudio-japanese-tax-and-store-records' )
		);
	}

	public static function debug(): array {
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			return self::result( 'debug' ); }
		$display = strtolower( trim( (string) ini_get( 'display_errors' ) ) );
		$exposed = ! in_array( $display, array( '', '0', 'off', 'false', 'no', 'stderr' ), true );
		return self::result(
			'debug',
			$exposed ? 'recommended' : 'good',
			$exposed ? __( 'PHP is configured to display errors', 'tystudio-japanese-tax-and-store-records' ) : __( 'PHP error display is disabled for this request', 'tystudio-japanese-tax-and-store-records' ),
			__( 'Check the storefront’s PHP configuration before opening checkout to the public.', 'tystudio-japanese-tax-and-store-records' )
		);
	}

	public static function updates(): array {
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			return self::result( 'updates' ); }
		$now      = ( new Clock() )->now()->getTimestamp();
		$pending  = 0;
		$complete = true;
		foreach ( array( 'plugins', 'themes', 'core' ) as $type ) {
			$stored  = get_site_transient( 'update_' . $type );
			$checked = is_object( $stored ) ? (int) ( $stored->last_checked ?? 0 ) : 0;
			if ( ! $checked || $checked > $now || $checked < $now - WEEK_IN_SECONDS ) {
				$complete = false;
				continue; }
			if ( 'core' === $type ) {
				if ( ! is_array( $stored->updates ?? null ) || ! $stored->updates ) {
					$complete = false;
					continue; }
				$statuses = array();
				foreach ( $stored->updates as $offer ) {
					$statuses[] = is_object( $offer ) ? ( $offer->response ?? null ) : null; }
				if ( in_array( 'upgrade', $statuses, true ) ) {
					++$pending; } elseif ( ! in_array( 'latest', $statuses, true ) ) {
					$complete = false; }
			} elseif ( is_array( $stored->response ?? null ) && is_array( $stored->checked ?? null ) ) {
				$pending += count( $stored->response );
			} else {
				$complete = false; }
		}
		$label = $pending
			/* translators: %d: number of updates recorded by WordPress. */
			? sprintf( __( 'WordPress recorded %d available updates', 'tystudio-japanese-tax-and-store-records' ), $pending )
			: ( $complete ? __( 'The saved checks list no updates', 'tystudio-japanese-tax-and-store-records' ) : __( 'Update information is incomplete or older than a week', 'tystudio-japanese-tax-and-store-records' ) );
		$action = current_user_can( 'update_core' ) ? '<a href="' . esc_url( self_admin_url( 'update-core.php' ) ) . '">' . esc_html__( 'Open WordPress Updates', 'tystudio-japanese-tax-and-store-records' ) . '</a>' : '';
		return self::result(
			'updates',
			! $pending && $complete ? 'good' : 'recommended',
			$label,
			__( 'Shows saved results. WordPress records when it attempts a check; the latest request may not have succeeded.', 'tystudio-japanese-tax-and-store-records' ),
			$action
		);
	}
}
