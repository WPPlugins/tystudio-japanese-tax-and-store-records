<?php
/** Site Health diagnostics for the current shop's saved access settings. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

final class ShopAccessHealth {
	private static function allowed(): bool {
		return current_user_can( 'view_site_health_checks' ) && current_user_can( 'manage_options' );
	}

	public static function register( array $tests ): array {
		if ( self::allowed() ) {
			$tests['direct']['tytj_shop_access_policies']   = array(
				'label' => __( 'Login and access restrictions', 'tystudio-japanese-tax-and-store-records' ),
				'test'  => array( self::class, 'policies' ),
			);
			$tests['direct']['tytj_shop_access_two_factor'] = array(
				'label' => __( 'Two-factor authentication for shop administrators', 'tystudio-japanese-tax-and-store-records' ),
				'test'  => array( self::class, 'twoFactor' ),
			);
		}
		return $tests;
	}

	private static function result( string $test ): array {
		return array(
			'test'        => 'tytj_shop_access_' . $test,
			'status'      => 'recommended',
			'label'       => '',
			'description' => '',
			'actions'     => '',
			'badge'       => array(
				'label' => __( 'Shop security', 'tystudio-japanese-tax-and-store-records' ),
				'color' => 'blue',
			),
		);
	}

	public static function policies(): array {
		$result = self::result( 'policies' );
		if ( ! self::allowed() ) {
			return $result; }
		$result['actions'] = '<a href="' . esc_url( admin_url( 'admin.php?page=tytj-shop-protection' ) ) . '">' . esc_html__( 'Open Login and access restrictions', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		$settings          = ShopProtection::stored();
		if ( null === $settings ) {
			$result['label']       = __( 'Login and access restrictions could not be verified', 'tystudio-japanese-tax-and-store-records' );
			$result['description'] = '<p>' . esc_html__( 'Check database availability and reopen Login and access restrictions. If the settings remain unreadable, restore them from a verified backup.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return $result;
		}
		$labels = array(
			'login_limit' => __( 'Limit repeated password sign-in failures', 'tystudio-japanese-tax-and-store-records' ),
			'xmlrpc'      => __( 'Disable XML-RPC sign-in', 'tystudio-japanese-tax-and-store-records' ),
			'pingbacks'   => __( 'Disable XML-RPC pingbacks', 'tystudio-japanese-tax-and-store-records' ),
			'users'       => __( 'Require sign-in for WordPress user REST routes', 'tystudio-japanese-tax-and-store-records' ),
			'author_ids'  => __( 'Hide anonymous numeric author queries and use generic sign-in errors', 'tystudio-japanese-tax-and-store-records' ),
		);
		$paused = '';
		if ( $settings['login_limit'] ) {
			if ( defined( 'TYTJ_DISABLE_LOGIN_LIMIT' ) && TYTJ_DISABLE_LOGIN_LIMIT ) {
				$paused = __( 'Paused by site configuration', 'tystudio-japanese-tax-and-store-records' ); } elseif ( wp_is_recovery_mode() ) {
				$paused = __( 'Paused for this recovery-mode session', 'tystudio-japanese-tax-and-store-records' ); }
		}
		$rows = '';
		foreach ( $labels as $key => $label ) {
			$state = $settings[ $key ] ? __( 'Selected', 'tystudio-japanese-tax-and-store-records' ) : __( 'Not selected', 'tystudio-japanese-tax-and-store-records' );
			if ( 'login_limit' === $key && '' !== $paused ) {
				$state = $paused; }
			/* translators: 1: privacy control, 2: its saved state or temporary pause. */
			$rows .= '<li>' . esc_html( sprintf( __( '%1$s — %2$s', 'tystudio-japanese-tax-and-store-records' ), $label, $state ) ) . '</li>';
		}
		// The controls are optional, so a choice not to use one does not lower the health score. A selected
		// control that is paused is reported, as the shop expects it to work.
		$selected              = count( array_filter( array_intersect_key( $settings, $labels ) ) );
		$result['status']      = '' === $paused ? 'good' : 'recommended';
		$result['label']       = match ( true ) {
			'' !== $paused => __( 'Review the shop’s optional access controls', 'tystudio-japanese-tax-and-store-records' ),
			count( $labels ) === $selected => __( 'All five access controls of this plugin are selected', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: %d: number of selected access controls, from 0 to 4. */
			default => sprintf( __( '%d of the five optional access controls of this plugin are selected', 'tystudio-japanese-tax-and-store-records' ), $selected ),
		};
		$result['description'] = '<ul>' . $rows . '</ul><p>' . esc_html__( 'Choose controls that suit your publishing and store integrations. Your host or another plugin may provide additional protection.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		return $result;
	}

	public static function twoFactor(): array {
		$result = self::result( 'two_factor' );
		if ( ! self::allowed() ) {
			return $result; }
		// A reminder, not a finding: the plugin cannot verify two-factor coverage, so it does not lower the score.
		$result['status']      = 'good';
		// Labelled as an item to check, not as a passed test.
		$result['label']       = __( 'Two-factor authentication for administrator accounts: check it yourself', 'tystudio-japanese-tax-and-store-records' );
		$result['description'] = '<p>' . esc_html__( 'Check enrollment and enforcement for each shop administrator with your sign-in provider. This plugin has no local record that verifies this for all accounts.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		return $result;
	}
}
