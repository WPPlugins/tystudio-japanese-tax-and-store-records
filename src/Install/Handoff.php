<?php
/**
 * Keep this plugin from running beside the copy installed in the former "ty-tax-jp" directory.
 *
 * Both copies declare the same classes, function and hooks and use the same tables and options, so
 * only one may run in a request. The main file loads this class before anything else. It relies on
 * WordPress functions only, because the classes in memory can belong to the former copy.
 *
 * When the former copy is active for the request, this copy declares nothing and asks an administrator
 * to deactivate the former copy on the Plugins screen. This class never changes the stored lists of
 * active plugins, never refuses an activation and removes no table, option or file of either copy.
 * After the former copy is deactivated, this copy runs with the same tables and settings: it creates
 * any missing table before first use and schedules its background jobs again on the next request.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Install;

final class Handoff {
	public const FORMER       = 'ty-tax-jp/ty-tax-jp.php';
	private const FORMER_SLUG = 'ty-tax-jp';

	private static string $file = '';

	/**
	 * Returns true when the former copy runs in this request, whether WordPress loaded it before this
	 * file or will load it after this file. This copy then declares nothing.
	 */
	public static function yields( string $file ): bool {
		if ( ! defined( 'TYStudio\\TaxJP\\VERSION' ) && ! self::former_loads_later() ) {
			return false;
		}
		self::$file = $file;
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'network_admin_notices', array( self::class, 'notice' ) );
		add_action( 'after_plugin_row_' . self::FORMER, array( self::class, 'row' ) );
		return true;
	}

	/**
	 * WordPress loads network-active plugins first, then the site's list in its stored order. When this copy
	 * comes first in either way and the site's list also holds the former copy, WordPress includes that
	 * copy later in this request, so this copy must not declare anything. The lists are only read.
	 */
	private static function former_loads_later(): bool {
		$active = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) || ! in_array( self::FORMER, $active, true ) || ! self::former_is_ours() ) {
			return false;
		}
		// In recovery mode WordPress skips a paused plugin, so the former copy would not load.
		return ! ( function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode() && function_exists( 'wp_paused_plugins' ) && wp_paused_plugins()->get( self::FORMER_SLUG ) );
	}

	/**
	 * The provisional directory name ty-tax-jp was never registered, so another product may use it.
	 * The row below is added only when the file at that path carries this product's own headers.
	 */
	private static function former_is_ours(): bool {
		static $ours = null;
		if ( null === $ours ) {
			$file    = WP_PLUGIN_DIR . '/' . self::FORMER;
			$headers = is_file( $file ) ? get_file_data(
				$file,
				array(
					'author' => 'Author',
					'domain' => 'Text Domain',
				)
			) : array();
			$ours    = 'TYStudio' === ( $headers['author'] ?? '' ) && self::FORMER_SLUG === ( $headers['domain'] ?? '' );
		}
		return $ours;
	}

	/**
	 * WordPress 6.8 and later find this plugin's bundled catalogue from its Domain Path header even though
	 * this copy returned early. Earlier versions need it registered, which is done here, after init.
	 */
	private static function translations(): void {
		if ( version_compare( get_bloginfo( 'version' ), '6.8', '<' ) && ! is_textdomain_loaded( 'tystudio-japanese-tax-and-store-records' ) ) {
			load_plugin_textdomain( 'tystudio-japanese-tax-and-store-records', false, dirname( plugin_basename( self::$file ) ) . '/languages' );
		}
	}

	/** Shown on the Dashboard and the Plugins screen while both copies are active and the former one runs. */
	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'manage_network_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen instanceof \WP_Screen && ! in_array( $screen->base, array( 'dashboard', 'dashboard-network', 'plugins', 'plugins-network' ), true ) ) {
			return;
		}
		self::translations();
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Two copies of this plugin are active, and the former copy (folder ty-tax-jp) is the one running. On the Plugins screen, deactivate the row marked as the former copy. TYStudio Japanese Tax and Store Records then continues with the same store records and settings.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
	}

	/** A line under the former copy on the Plugins screen, so the administrator deactivates the right row. */
	public static function row(): void {
		if ( ! self::former_is_ours() ) {
			return;
		}
		self::translations();
		$columns = isset( $GLOBALS['wp_list_table'] ) && is_object( $GLOBALS['wp_list_table'] ) ? (int) $GLOBALS['wp_list_table']->get_column_count() : 4;
		echo '<tr class="plugin-update-tr"><td colspan="' . esc_attr( (string) $columns ) . '" class="plugin-update colspanchange"><div class="notice inline notice-warning"><p>' . esc_html__( 'This is the former copy (folder ty-tax-jp). Deactivate this copy.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div></td></tr>';
	}
}
