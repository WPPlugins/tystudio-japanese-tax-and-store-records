<?php
/**
 * Where this plugin may show an administration notice.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

final class NoticeScope {
	/**
	 * Notices appear on the Dashboard, on the Plugins screen and on the screens of this plugin and its
	 * add-ons. Other screens, such as posts, media and other plugins' settings, stay free of them.
	 */
	public static function applies(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			// WordPress sets the screen before it prints notices. Without one, keep a warning visible.
			return true;
		}
		return in_array( $screen->base, array( 'dashboard', 'plugins' ), true ) || 'ty-tax-jp' === $screen->parent_base;
	}
}
