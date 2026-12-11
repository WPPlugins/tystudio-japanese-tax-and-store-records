<?php
/**
 * Report an unusable local law pack to the store administrator.
 *
 * @package TYStudio\TaxJP
 */

namespace TYStudio\TaxJP\Admin;

use InvalidArgumentException;
use TYStudio\TaxJP\Core\LawPack;

final class LawPackNotice {
	public static function render(): void {
		if ( ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) || ! NoticeScope::applies() ) {
			return;
		}
		try {
			LawPack::bundled();
		} catch ( InvalidArgumentException $error ) {
			echo '<div class="notice notice-error is-dismissible" role="alert"><p>' . esc_html( self::message() ) . '</p></div>';
		}
	}

	/** What to do when the bundled law pack cannot be read. uninstall.php removes no shop records. */
	public static function message(): string {
		return __( 'The bundled tax rules could not be loaded. On the Plugins screen, delete this plugin and install it again from WordPress.org. Deleting the plugin does not remove your shop records.', 'tystudio-japanese-tax-and-store-records' );
	}
}
