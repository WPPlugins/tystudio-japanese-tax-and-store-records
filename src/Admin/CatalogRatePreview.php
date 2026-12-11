<?php
/**
 * Compare a saved tax-inclusive regular price at two hypothetical supply times.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use InvalidArgumentException;
use OverflowException;
use TYStudio\TaxJP\Adapters\WooCommerce\RegularPricePreview;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\PriceRecalculator;
use TYStudio\TaxJP\Core\TaxSimulation;
use TYStudio\TaxJP\Core\Transaction;
use TYStudio\TaxJP\Http\Request;

final class CatalogRatePreview {
	private static function unavailable( array $product, bool $inclusive ): ?string {
		if ( 'JPY' !== ( $product['currency'] ?? null ) ) {
			return 'currency';
		}
		if ( ! $inclusive || 'taxable' !== ( $product['wc_tax_status'] ?? null ) ) {
			return 'tax_setting';
		}
		if ( ! in_array( $product['type'] ?? null, array( 'simple', 'external', 'variation' ), true ) ) {
			return 'type';
		}
		if ( ! in_array( $product['category'] ?? null, Transaction::TAXABLE_CATEGORIES, true ) || Transaction::TYPE_NORMAL !== ( $product['txn_type'] ?? null ) ) {
			return 'classification';
		}
		if ( null === RegularPricePreview::storedYen( $product['regular_price'] ?? null ) ) {
			return 'price';
		}
		return null;
	}

	/** @return array{from: \TYStudio\TaxJP\Core\RateResult, to: \TYStudio\TaxJP\Core\RateResult, before: int, after: int} */
	public static function calculate( LawPack $pack, array $product, bool $inclusive, mixed $from, mixed $to, mixed $rounding ): array {
		if ( null !== self::unavailable( $product, $inclusive ) || ! is_string( $rounding ) ) {
			throw new InvalidArgumentException( 'This price or rounding is unavailable for comparison.' );
		}
		$simulation = new TaxSimulation( $pack );
		$start      = $simulation->rateAt( $from, $product['category'] );
		$end        = $simulation->rateAt( $to, $product['category'] );
		$before     = RegularPricePreview::storedYen( $product['regular_price'] );
		if ( null === $before || null === $start->rate || null === $end->rate ) {
			throw new InvalidArgumentException( 'A whole yen price and two numeric rates are required.' );
		}
		$after = ( new PriceRecalculator() )->convertInclusive( $before, $start->rate, $end->rate, $rounding );
		if ( null === RegularPricePreview::storedYen( $after ) ) {
			throw new OverflowException( 'The compared price exceeds the WooCommerce price range.' );
		}
		return array(
			'from'   => $start,
			'to'     => $end,
			'before' => $before,
			'after'  => $after,
		);
	}

	private static function field( string $key ): string {
		$value = Request::token( $key, Request::QUERY );
		return strlen( $value ) <= 16 ? $value : '';
	}

	/** Called after RulesPage verifies the screen and the selected product's edit capability. */
	public static function render( LawPack $pack, array $product, bool $showHeading = true ): void {
		$inclusive = 'yes' === get_option( 'woocommerce_prices_include_tax' ) && wc_prices_include_tax();
		if ( $showHeading ) {
			echo '<h2>' . esc_html__( 'Compare tax-inclusive regular prices', 'tystudio-japanese-tax-and-store-records' ) . '</h2>'; }
		$issue = self::unavailable( $product, $inclusive );
		if ( null !== $issue ) {
			$message = match ( $issue ) {
				'currency' => __( 'This preview requires JPY as the shop currency.', 'tystudio-japanese-tax-and-store-records' ),
				'type' => __( 'Review this product type in its own price settings.', 'tystudio-japanese-tax-and-store-records' ),
				'classification' => __( 'To compare, save a taxable tax category and the transaction type "Ordinary sale" for this product on Product changes and history.', 'tystudio-japanese-tax-and-store-records' ),
				'price' => __( 'Review required: a stored price is missing or cannot be represented in whole yen.', 'tystudio-japanese-tax-and-store-records' ),
				default => __( 'This comparison requires a taxable item and shop prices entered inclusive of tax.', 'tystudio-japanese-tax-and-store-records' ),
			};
			echo '<p>' . esc_html( $message ) . '</p>';
			$id = (int) ( $product['id'] ?? 0 );
			if ( 'classification' === $issue && $id > 0 && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) ) {
				$link = add_query_arg(
					array(
						'page'          => ProductJobsPage::SLUG,
						'tytj_products' => $id,
					),
					admin_url( 'admin.php' )
				);
				echo '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Open this product on the bulk change screen', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
			return;
		}
		$from      = self::field( 'tytj_gross_from' );
		$to        = self::field( 'tytj_gross_to' );
		$rounding  = Request::has( 'tytj_gross_round', Request::QUERY ) ? self::field( 'tytj_gross_round' ) : PriceRecalculator::ROUND_FLOOR;
		$submitted = Request::has( 'tytj_gross_from', Request::QUERY ) || Request::has( 'tytj_gross_to', Request::QUERY ) || Request::has( 'tytj_gross_round', Request::QUERY );
		$dates     = array(
			'tytj_gross_from' => array( __( 'Starting supply date and time (Japan time)', 'tystudio-japanese-tax-and-store-records' ), $from ),
			'tytj_gross_to'   => array( __( 'Comparison supply date and time (Japan time)', 'tystudio-japanese-tax-and-store-records' ), $to ),
		);
		echo '<p>' . esc_html__( 'Use the current regular price as the starting price. Compare keeping the tax-exclusive or tax-inclusive amount at the second date.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( 'bill' === $pack->status ) {
			echo '<p><strong>' . esc_html__( 'Bill preview only. This calculation does not change orders, product prices or documents.', 'tystudio-japanese-tax-and-store-records' ) . '</strong></p>';
		}
		echo '<p>' . esc_html__( 'Tax category', 'tystudio-japanese-tax-and-store-records' ) . ' &mdash; ' . esc_html( TaxPreviewPage::categories()[ $product['category'] ] ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="ty-tax-jp">';
		echo '<input type="hidden" name="tytj_sku" value="' . esc_attr( $product['sku'] ) . '">';
		foreach ( $dates as $key => list( $label, $value ) ) {
			echo '<p><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br>';
			// A submitted time is shown again only in the form the field accepts.
			echo '<input required type="datetime-local" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value ) ? $value : '' ) . '"></p>';
		}
		echo '<p><label for="tytj_gross_round">' . esc_html__( 'Rounding for this sample', 'tystudio-japanese-tax-and-store-records' ) . '</label><br><select id="tytj_gross_round" name="tytj_gross_round">';
		foreach ( array(
			'floor'   => __( 'Round down', 'tystudio-japanese-tax-and-store-records' ),
			'half_up' => __( 'Round to nearest', 'tystudio-japanese-tax-and-store-records' ),
			'ceil'    => __( 'Round up', 'tystudio-japanese-tax-and-store-records' ),
		) as $mode => $label ) {
			echo '<option value="' . esc_attr( $mode ) . '"' . selected( $rounding, $mode, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><button class="button" type="submit">' . esc_html__( 'Compare prices', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		if ( ! $submitted ) {
			return;
		}
		try {
			$sample = self::calculate( $pack, $product, $inclusive, $from, $to, $rounding );
		} catch ( InvalidArgumentException | OverflowException $error ) {
			echo '<p role="alert">' . esc_html__( 'Check both dates, the rounding method and the supported yen range.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		echo '<dl>';
		foreach ( array(
			'from' => $from,
			'to'   => $to,
		) as $side => $time ) {
			$rate = $sample[ $side ];
			/* translators: %s: date and time in Japan time. */
			echo '<dt>' . esc_html( sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), str_replace( 'T', ' ', $time ) ) ) . '</dt><dd>';
			RulesPage::rateWithReference( $rate->rate, $rate->qaRef, $rate->unconfirmed, $pack );
			$reason = match ( $rate->reasonCode ) {
				'base_rate' => __( 'Base rate for this category', 'tystudio-japanese-tax-and-store-records' ),
				'period_rate' => __( 'Rate during the scheduled period', 'tystudio-japanese-tax-and-store-records' ),
				'after_period' => __( 'Rate after the scheduled period', 'tystudio-japanese-tax-and-store-records' ),
				default => $rate->reasonCode,
			};
			echo ' &mdash; ' . esc_html( $reason ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Regular price', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd id="tytj-gross-before">' . esc_html( Yen::format( $sample['before'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Keep the tax-exclusive amount', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd id="tytj-gross-after">' . esc_html( Yen::format( $sample['after'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Keep the tax-inclusive amount', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd id="tytj-gross-fixed">' . esc_html( Yen::format( $sample['before'] ) ) . '</dd>';
		echo '</dl>';
		if ( $sample['from']->unconfirmed || $sample['to']->unconfirmed ) {
			echo '<p>' . esc_html__( 'This result requires confirmation.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
	}
}
