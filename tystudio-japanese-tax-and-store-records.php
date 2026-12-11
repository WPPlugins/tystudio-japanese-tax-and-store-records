<?php
/**
 * Plugin Name: TYStudio Japanese Tax and Store Records
 * Plugin URI: https://tystudio-jp.github.io/shohizei-navi/
 * Description: Record Japanese consumption tax per order, issue qualified invoices and other order documents, and preview WooCommerce price changes for a tax rate change.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: TYStudio
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: tystudio-japanese-tax-and-store-records
 * Domain Path: /languages
 *
 * @package TYStudio\TaxJP
 */

namespace TYStudio\TaxJP;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

// A copy installed in the former ty-tax-jp directory declares the same code. When it runs in this request, this copy declares nothing.
require_once __DIR__ . '/src/Install/Handoff.php';
if ( Install\Handoff::yields( __FILE__ ) ) {
	return;
}

define( __NAMESPACE__ . '\\VERSION', '1.0.0' );
require_once __DIR__ . '/src/Autoloader.php';
Autoloader::register( __NAMESPACE__, __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Install\Schema::class, 'install' ) );
register_deactivation_hook( __FILE__, array( Schedule\Scheduler::class, 'deactivate' ) );
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
// PHP declares an unconditional function when it compiles the file, before the check above can return.
if ( ! function_exists( __NAMESPACE__ . '\\tytj_scheduler' ) ) {
	/** Build services for the current WordPress site, including after a multisite switch. */
	function tytj_scheduler(): Schedule\Scheduler {
		global $wpdb;
		$clock = new Core\Clock();
		$store = new Snapshot\JobStore( $wpdb, $clock );
		$jobs  = new Snapshot\JobRunner(
			$store,
			array( Search\ContentTarget::TYPE => new Search\ContentTarget() ),
			new Adapters\WooCommerce\ProductCommandRunner( $store, $wpdb )
		);
		return new Schedule\Scheduler( $store, $clock, $jobs );
	}
}
add_action(
	'plugins_loaded',
	static function (): void {
		tytj_scheduler()->register();
	}
);

add_action(
	'init',
	static function (): void {
		// WordPress 6.8 and later read this plugin's Domain Path and load the bundled Japanese catalogue on demand.
		// WordPress 6.5 to 6.7, which this plugin supports, look only in wp-content/languages/plugins, so the
		// bundled directory is registered for them. A wordpress.org language pack takes precedence on every version.
		if ( version_compare( get_bloginfo( 'version' ), '6.8', '<' ) ) {
			load_plugin_textdomain( 'tystudio-japanese-tax-and-store-records', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		}
	}
);

add_action(
	'admin_init',
	static function (): void {
		wp_add_privacy_policy_content(
			'TYStudio Japanese Tax and Store Records',
			'<p>' . esc_html__( 'We store order tax records, delivery and payment details, and copies of issued documents in our store database. Copies can include the recipient name and order items. These records remain in the database after the plugin is removed.', 'tystudio-japanese-tax-and-store-records' ) . '</p>' .
			'<p>' . esc_html__( 'If we enable limits on failed sign-ins, the store uses a keyed hash of the connection IP address and account identifier to count attempts locally. The limit lasts 15 minutes.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'
		);
	}
);

add_action( 'admin_notices', array( Admin\LawPackNotice::class, 'render' ) );
add_filter( 'site_status_tests', array( Admin\ShopHealth::class, 'register' ) );
add_filter( 'site_status_tests', array( Admin\ShopEnvironment::class, 'register' ) );
add_filter( 'site_status_tests', array( Admin\ShopAccessHealth::class, 'register' ) );
Admin\ShopProtection::register();
Admin\ShopLogin::register();
add_action( 'admin_menu', array( Admin\RulesPage::class, 'register' ) );
// The setup screen comes right after the top-level screen. The parent is registered first, so the screen opens.
add_action( 'admin_menu', array( Admin\SetupPage::class, 'menu' ) );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( Admin\SetupPage::class, 'actionLinks' ) );
add_action( 'admin_menu', array( Admin\TaxPreviewPage::class, 'register' ) );
add_action( 'admin_menu', array( Admin\RehearsalPage::class, 'register' ) );
add_action( 'admin_menu', array( Preview\SitePreview::class, 'register' ) );
add_action( 'init', array( Blocks\PriceBlock::class, 'register' ) );
add_action( 'init', array( Blocks\TradeNotice::class, 'register' ) );
add_action( 'rest_api_init', array( Rest\SiteApi::class, 'register' ) );
add_action( 'admin_init', array( Admin\SetupPage::class, 'observe' ) );
add_action( 'admin_notices', array( Admin\SetupPage::class, 'notice' ) );
add_action( 'admin_post_tytj_setup', array( Admin\SetupPage::class, 'handle' ) );
add_action( 'woocommerce_init', array( Japan\Checkout::class, 'register' ) );
add_action( 'woocommerce_init', array( Japan\DeliveryColumn::class, 'register' ) );
Japan\Payments\OfflinePayments::register();
add_filter( 'woocommerce_checkout_fields', array( Japan\VirtualBilling::class, 'filter' ), 30 );
add_action( 'admin_menu', array( Admin\SearchPage::class, 'register' ) );
add_action( 'admin_post_tytj_content_csv', array( Admin\SearchPage::class, 'csv' ) );
foreach ( array( 'tytj_content_plan', 'tytj_content_apply', 'tytj_content_restore' ) as $tytj_action ) {
	add_action( 'admin_post_' . $tytj_action, array( Admin\SearchPage::class, 'submit' ) );
}
unset( $tytj_action );
add_action( 'tytj_run_job', array( Search\ContentTarget::class, 'reconcile' ), 20, 0 );
add_action( 'tytj_recover_jobs', array( Search\ContentTarget::class, 'reconcile' ), 20, 0 );
add_action( 'woocommerce_init', array( Admin\FulfillmentPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\SettlementPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Adapters\WooCommerce\CheckoutLineFacts::class, 'register' ) );
add_action( 'woocommerce_init', array( Adapters\WooCommerce\PurchaseRates::class, 'register' ), 10, 0 );
add_action( 'woocommerce_init', array( Evidence\OrderEvidence::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\EvidencePage::class, 'register' ) );
add_action( 'woocommerce_init', array( Audit\AuditRuns::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\AuditPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\TaxRateCsvPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Adapters\WooCommerce\RateImportTasks::class, 'register' ) );
add_action(
	'woocommerce_init',
	static function (): void {
		add_action( 'admin_menu', array( Admin\RatePeriodsPage::class, 'menu' ) );
	}
);
add_action( 'woocommerce_init', array( Admin\ReportsPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\ProductJobResults::class, 'register' ) );
add_action( 'admin_post_tytj_product_job', array( Admin\ProductJobsPage::class, 'handle' ) );
add_action( 'admin_post_tytj_price_csv', array( Admin\ProductJobsView::class, 'csv' ) );
add_action( 'admin_post_tytj_save_product_filter', array( Admin\CatalogPresets::class, 'handle' ) );
add_action(
	'woocommerce_init',
	static function (): void {
		add_action( 'admin_menu', array( Admin\ProductJobsPage::class, 'register' ) );
	}
);
add_action( 'admin_menu', array( Admin\WelcartPage::class, 'register' ) );
add_action( 'woocommerce_init', array( Admin\DocumentsPage::class, 'register' ) );
