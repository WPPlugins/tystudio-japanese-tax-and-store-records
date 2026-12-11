<?php
/**
 * Show the bundled rule version and its provenance to administrators.
 *
 * @package TYStudio\TaxJP
 */

namespace TYStudio\TaxJP\Admin;

use InvalidArgumentException;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductAccess;
use TYStudio\TaxJP\Adapters\WooCommerce\RegularPricePreview;
use TYStudio\TaxJP\Adapters\WooCommerce\WooCommerceAdapter;
use TYStudio\TaxJP\Adapters\Welcart\WelcartAdapter;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Reports\StoreOverview;
use TYStudio\TaxJP\Japan\SetupStore;
use TYStudio\TaxJP\Http\Request;

final class RulesPage {
	/** The product name shown as the menu and screen title. */
	private static function title(): string {
		return __( 'TYStudio Japanese Tax', 'tystudio-japanese-tax-and-store-records' );
	}

	/** Register one administration screen, including on sites without an EC plugin. */
	public static function register(): void {
		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce';
		$title      = self::title();
		$hook       = add_menu_page(
			$title,
			$title,
			$capability,
			'ty-tax-jp',
			array( self::class, 'render' ),
			'dashicons-calculator'
		);
		add_action(
			'load-' . $hook,
			static function (): void {
				wp_enqueue_style( 'tytj-dashboard', plugins_url( 'assets/dashboard.css', dirname( __DIR__, 2 ) . '/tystudio-japanese-tax-and-store-records.php' ), array(), (string) constant( 'TYStudio\\TaxJP\\VERSION' ) );
			}
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}

		echo '<div class="wrap tytj-dashboard"><h1>' . esc_html( self::title() ) . '</h1>';
		try {
			$pack = LawPack::bundled();
		} catch ( InvalidArgumentException $error ) {
			// The registered administration notice explains the failure.
			echo '</div>';
			return;
		}

		$woo     = class_exists( 'WooCommerce', false ) && WooCommerceAdapter::available();
		$welcart = WelcartAdapter::available();
		echo '<p>';
		if ( $woo ) {
			echo esc_html__( 'This plugin records the consumption tax of each order and issues documents.', 'tystudio-japanese-tax-and-store-records' ) . ' ';
		}
		echo esc_html__( 'To prepare for rate changes, you can estimate prices.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		self::overview( $pack, $woo, $welcart );
		echo $woo ? '<div class="tytj-workspace tytj-has-sku">' : '<div class="tytj-workspace">';
		if ( $woo ) {
			echo '<section class="tytj-panel" aria-labelledby="tytj-sku-heading">';
			self::sku_lookup( $pack );
			echo '</section>';
		}
		self::sources( $pack );
		echo '</div></div>';
	}

	private static function legal_status( LawPack $pack ): string {
		$states = array(
			'bill'     => __( 'Bill under consideration', 'tystudio-japanese-tax-and-store-records' ),
			'enacted'  => __( 'Enacted', 'tystudio-japanese-tax-and-store-records' ),
			'in_force' => __( 'In force', 'tystudio-japanese-tax-and-store-records' ),
		);
		return $states[ $pack->status ];
	}

	private static function sources( LawPack $pack ): void {
		echo '<section class="tytj-panel tytj-sources" aria-labelledby="tytj-official-sources"><h2 id="tytj-official-sources" tabindex="-1">' . esc_html__( 'Official sources', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
		foreach ( $pack->sources as $source ) {
			echo '<li><a href="' . esc_url( $source['url'] ) . '">' . esc_html( $source['title'] ) . '</a></li>';
		}
		echo '</ul><details><summary>' . esc_html__( 'Bundled tax rules', 'tystudio-japanese-tax-and-store-records' ) . '</summary><dl class="tytj-rule-meta">';
		foreach ( array(
			__( 'Legal status', 'tystudio-japanese-tax-and-store-records' )      => self::legal_status( $pack ),
			__( 'Rule version', 'tystudio-japanese-tax-and-store-records' )      => $pack->version,
			__( 'Source checked on', 'tystudio-japanese-tax-and-store-records' ) => JapanTime::day( $pack->fetchedAt ),
		) as $label => $value ) {
			echo '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl></details><p class="tytj-note">' . esc_html__( 'This plugin does not replace tax advice. Consult a tax professional about individual transactions.', 'tystudio-japanese-tax-and-store-records' ) . '</p></section>';
	}

	private static function overview( LawPack $pack, bool $woo, bool $welcart ): void {
		$shops = array_filter( array( $woo ? 'WooCommerce' : '', $welcart ? 'Welcart' : '' ) );
		echo '<section class="tytj-overview" aria-labelledby="tytj-overview-heading"><div class="tytj-overview-heading"><h2 id="tytj-overview-heading">' . esc_html__( 'Tax rate and price status', 'tystudio-japanese-tax-and-store-records' ) . '</h2><p class="tytj-connection">';
		if ( $shops ) {
			/* translators: %s: connected e-commerce products. */
			echo esc_html( sprintf( __( 'Connected shop: %s', 'tystudio-japanese-tax-and-store-records' ), implode( ' / ', $shops ) ) );
		} else {
			echo esc_html__( 'No shop connected', 'tystudio-japanese-tax-and-store-records' ); }
		echo '</p></div><dl class="tytj-metrics">';
		self::metric( __( 'Legal status', 'tystudio-japanese-tax-and-store-records' ), self::legal_status( $pack ) );
		$today  = ( new Clock() )->now()->setTimezone( $pack->timezone )->setTime( 0, 0 );
		$future = array_filter( array_column( $pack->periods, 'from' ), static fn( string $date ): bool => substr( $date, 0, 10 ) >= $today->format( 'Y-m-d' ) );
		sort( $future, SORT_STRING );
		if ( $future ) {
			$date  = new \DateTimeImmutable( $future[0], $pack->timezone );
			$label = 'bill' === $pack->status ? __( 'Proposed start date (Japan time)', 'tystudio-japanese-tax-and-store-records' ) : __( 'Next start date (Japan time)', 'tystudio-japanese-tax-and-store-records' );
			/* translators: %d: number of calendar days until this start date in Japan. */
			$countdown = sprintf( __( '(%d days remaining)', 'tystudio-japanese-tax-and-store-records' ), $today->diff( $date )->days );
			self::metric( $label, JapanTime::day( $date->format( 'Y-m-d' ) ), $countdown );
		}
		$status         = null;
		$setup_complete = false;
		$failed         = false;
		try {
			$status = StoreOverview::read( $pack );
			self::metric( __( 'Scheduled jobs', 'tystudio-japanese-tax-and-store-records' ), number_format_i18n( $status['scheduled_jobs'] ) );
			if ( $woo ) {
				if ( null === $status['last_audit_utc'] ) {
					self::metric( __( 'Order audits', 'tystudio-japanese-tax-and-store-records' ), __( 'No completed audit', 'tystudio-japanese-tax-and-store-records' ) );
				} else {
					/* translators: %s: date and time in Japan time. */
					self::metric( __( 'High priority findings in the last completed audit', 'tystudio-japanese-tax-and-store-records' ), number_format_i18n( $status['high_priority_findings'] ), sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $status['last_audit_utc'] ) ) );
				}
			}
			$settings       = CheckedRead::run( static fn() => SetupStore::read() );
			$setup_complete = true === $settings['complete'];
		} catch ( RuntimeException $error ) {
			$failed = true;
		}
		echo '</dl>';
		if ( $failed ) {
			echo '<p role="alert">' . esc_html__( 'Store activity could not be read. Reload to try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
		if ( ! $woo && ! $welcart ) {
			echo '<p class="tytj-note">' . esc_html__( 'Order evidence, historical audits and monthly sales reports become available when a supported shop is connected.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		echo '</section>';
		$links = array(
			// After the first-time setup is complete, the same screen is opened to review it.
			'tytj-setup'       => $setup_complete ? __( 'Review the first-time setup', 'tystudio-japanese-tax-and-store-records' ) : __( 'Open shop setup', 'tystudio-japanese-tax-and-store-records' ),
			'tytj-tax-preview' => __( 'Tax simulation', 'tystudio-japanese-tax-and-store-records' ),
		);
		if ( $welcart && current_user_can( 'manage_options' ) ) {
			$links['tytj-welcart-audit'] = __( 'Welcart records', 'tystudio-japanese-tax-and-store-records' );
		}
		if ( $woo ) {
			$links['tytj-order-audit']      = __( 'Review order audits', 'tystudio-japanese-tax-and-store-records' );
			$links[ ProductJobsPage::SLUG ] = __( 'Product changes and history', 'tystudio-japanese-tax-and-store-records' );
		}
		$first = 'tytj-setup';
		if ( $woo && ( $status['high_priority_findings'] ?? 0 ) > 0 ) {
			$first = 'tytj-order-audit';
		} elseif ( $setup_complete ) {
			$first = $woo && null === $status['last_audit_utc'] ? 'tytj-order-audit' : ( isset( $links['tytj-welcart-audit'] ) ? 'tytj-welcart-audit' : 'tytj-tax-preview' );
		}
		echo '<nav class="tytj-actions" aria-labelledby="tytj-next-heading"><h2 id="tytj-next-heading">' . esc_html__( 'Next steps', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
		$links = array( $first => $links[ $first ] ) + $links;
		foreach ( $links as $slug => $label ) {
			echo '<li><a class="' . esc_attr( $slug === $first ? 'tytj-first-action' : 'tytj-action-link' ) . '" href="' . esc_url( add_query_arg( 'page', $slug, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '<li><a class="tytj-action-link" href="#tytj-official-sources">' . esc_html__( 'Official sources', 'tystudio-japanese-tax-and-store-records' ) . '</a></li></ul></nav>';
	}

	private static function metric( string $label, string $value, string $detail = '' ): void {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value );
		if ( '' !== $detail ) {
			// The space keeps the detail apart from the value where the style sheet does not apply.
			echo ' <small>' . esc_html( $detail ) . '</small>'; }
		echo '</dd></div>';
	}

	/** Exact SKU lookup for the current site. This GET form only reads product data. */
	private static function sku_lookup( LawPack $pack ): void {
		$submitted = Request::has( 'tytj_sku', Request::QUERY );
		// sanitize_text_field() keeps an ordinary SKU unchanged. The lookup matches it exactly as WooCommerce stored it.
		$sku   = $submitted ? Request::token( 'tytj_sku', Request::QUERY ) : '';
		$valid = 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/u', $sku );
		echo '<h2 id="tytj-sku-heading">' . esc_html__( 'WooCommerce product lookup', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="ty-tax-jp">';
		echo '<label for="tytj-sku">' . esc_html__( 'Product or variation SKU', 'tystudio-japanese-tax-and-store-records' ) . '</label> ';
		echo '<input type="text" id="tytj-sku" name="tytj_sku" required maxlength="100" value="' . esc_attr( $valid ? $sku : '' ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Look up product', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		if ( ! $submitted ) {
			return;
		}
		if ( ! $valid ) {
			echo '<p>' . esc_html__( 'Enter an SKU of up to 100 characters.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		try {
			$product = CheckedRead::run(
				static function () use ( $sku ): ?array {
					$row = ( new WooCommerceAdapter() )->productBySku( $sku );
					return null !== $row && ProductAccess::canEdit( get_current_user_id(), $row['id'] ) ? $row : null;
				}
			);
		} catch ( \Exception $error ) {
			echo '<p role="alert">' . esc_html__( 'Product data could not be read. Reload and look up the SKU again.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		if ( null === $product ) {
			echo '<p>' . esc_html__( 'No product was found for this SKU.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		echo '<dl><dt>' . esc_html__( 'Product', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $product['name'] ) . '</dd>';
		$price = null === $product['price'] ? __( 'Not set', 'tystudio-japanese-tax-and-store-records' ) : Yen::format( (string) $product['price'], (string) $product['currency'] );
		echo '<dt>' . esc_html__( 'Stored price', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $price ) . '</dd>';
		foreach ( array(
			'regular_price' => __( 'Regular price', 'tystudio-japanese-tax-and-store-records' ),
			'sale_price'    => __( 'Sale price', 'tystudio-japanese-tax-and-store-records' ),
		) as $field => $label ) {
			$value = null === $product[ $field ] ? __( 'Not set', 'tystudio-japanese-tax-and-store-records' ) : Yen::format( (string) $product[ $field ], (string) $product['currency'] );
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl>';
		echo Request::has( 'tytj_regular_price', Request::QUERY ) ? '<details open>' : '<details>';
		echo '<summary>' . esc_html__( 'Preview regular price', 'tystudio-japanese-tax-and-store-records' ) . '</summary>';
		self::regular_price_preview( $product );
		echo '</details>';
		echo Request::has( 'tytj_gross_from', Request::QUERY ) || Request::has( 'tytj_gross_to', Request::QUERY ) || Request::has( 'tytj_gross_round', Request::QUERY ) ? '<details open>' : '<details>';
		echo '<summary>' . esc_html__( 'Compare tax-inclusive regular prices', 'tystudio-japanese-tax-and-store-records' ) . '</summary>';
		CatalogRatePreview::render( $pack, $product, false );
		echo '</details>';
	}

	/** Show the percentage, its confirmation state and the reference in this pack. */
	public static function rateWithReference( ?int $rate, ?string $reference, bool $provisional, LawPack $pack ): void {
		echo esc_html( null === $rate ? __( 'No numeric rate', 'tystudio-japanese-tax-and-store-records' ) : $rate . '%' );
		if ( $provisional ) {
			echo ' ' . esc_html__( 'Provisional', 'tystudio-japanese-tax-and-store-records' );
		}
		if ( null === $reference ) {
			return;
		}
		foreach ( $pack->sources as $source ) {
			if ( in_array( $reference, $source['qa_refs'], true ) ) {
				echo ' <a href="' . esc_url( $source['url'] ) . '">' . esc_html( $reference ) . '</a>';
				return;
			}
		}
		echo ' ' . esc_html( $reference );
	}

	private static function regular_price_preview( array $product ): void {
		$submitted = Request::has( 'tytj_regular_price', Request::QUERY );
		$input     = $submitted ? Request::token( 'tytj_regular_price', Request::QUERY ) : '';
		$preview   = $submitted ? RegularPricePreview::forProduct( $product, $input ) : null;
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="ty-tax-jp">';
		echo '<input type="hidden" name="tytj_sku" value="' . esc_attr( $product['sku'] ) . '">';
		echo '<label for="tytj-regular-price">' . esc_html__( 'Proposed regular price (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</label> ';
		echo '<input id="tytj-regular-price" name="tytj_regular_price" required inputmode="numeric" pattern="[0-9]+" maxlength="15" value="' . esc_attr( (string) $preview?->proposed ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Preview regular price', 'tystudio-japanese-tax-and-store-records' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'The preview leaves the stored prices unchanged.', 'tystudio-japanese-tax-and-store-records' ) . '</p></form>';
		if ( null === $preview ) {
			return;
		}
		$message = match ( $preview->decision ) {
			RegularPricePreview::ELIGIBLE       => __( 'Eligible for this regular price change.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::UNCHANGED      => __( 'The regular price is already this amount.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::SALE_WOULD_END => __( 'Review required: this price would remove the existing sale. This product is excluded.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::INVALID        => __( 'Enter a non-negative whole yen amount within the WooCommerce price range.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::CURRENCY       => __( 'This preview requires JPY as the shop currency.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::STORED_PRICE   => __( 'Review required: a stored price is missing or cannot be represented in whole yen.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::ACTIVE_PRICE   => __( 'Review required: changing the regular price would replace a separately set selling price. This product is excluded.', 'tystudio-japanese-tax-and-store-records' ),
			RegularPricePreview::PRODUCT_TYPE   => __( 'Review this product type in its own price settings.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Review required', 'tystudio-japanese-tax-and-store-records' ),
		};
		echo '<p role="status">' . esc_html( $message ) . '</p>';
		if ( RegularPricePreview::ELIGIBLE === $preview->decision && null !== $preview->sellingPrice ) {
			echo '<p>' . esc_html__( 'Selling price after the change', 'tystudio-japanese-tax-and-store-records' ) . ' <strong>' . esc_html( Yen::format( $preview->sellingPrice ) ) . '</strong></p>';
		}
	}
}
