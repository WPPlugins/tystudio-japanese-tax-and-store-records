<?php
/**
 * Authorized, read-only tax simulation using the bundled pack.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use InvalidArgumentException;
use OverflowException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\TaxSimulation;
use TYStudio\TaxJP\Http\Request;

final class TaxPreviewPage {
	private const SLUG = 'tytj-tax-preview';

	public static function register(): void {
		$title = __( 'Tax simulation', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page(
			'ty-tax-jp',
			$title,
			$title,
			current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/** Read scalar form values only. Preserve invalid values as errors without reflecting long strings. */
	private static function field( string $key, int $limit ): string {
		$value = Request::token( $key, Request::QUERY );
		return strlen( $value ) <= $limit ? $value : '';
	}

	private static function select( string $key, string $label, array $choices, string $value ): void {
		echo '<p><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br>';
		echo '<select id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" required>';
		foreach ( $choices as $code => $title ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $value, $code, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></p>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Tax simulation', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		try {
			$pack = LawPack::bundled();
		} catch ( InvalidArgumentException $error ) {
			// The common administration notice explains that the pack could not be loaded.
			echo '</div>';
			return;
		}
		$submitted = Request::has( 'tytj_time', Request::QUERY ) || Request::has( 'tytj_category', Request::QUERY ) || Request::has( 'tytj_net', Request::QUERY ) || Request::has( 'tytj_round', Request::QUERY );
		$time      = $submitted ? self::field( 'tytj_time', 16 ) : ( new Clock() )->now()->setTimezone( $pack->timezone )->format( 'Y-m-d\TH:i' );
		$category  = $submitted ? self::field( 'tytj_category', 32 ) : 'standard';
		$rounding  = $submitted ? self::field( 'tytj_round', 16 ) : 'floor';
		$amount    = self::field( 'tytj_net', strlen( (string) PHP_INT_MAX ) );
		echo '<p>' . esc_html__( 'Simulate an ordinary sale using the selected category and supply time.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$states = array(
			'bill'     => __( 'Bill under consideration', 'tystudio-japanese-tax-and-store-records' ),
			'enacted'  => __( 'Enacted', 'tystudio-japanese-tax-and-store-records' ),
			'in_force' => __( 'In force', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<dl><dt>' . esc_html__( 'Legal status', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $states[ $pack->status ] ) . '</dd>';
		echo '<dt>' . esc_html__( 'Rule version', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $pack->version ) . '</dd></dl>';
		if ( 'bill' === $pack->status ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Bill preview only. This calculation does not change orders, product prices or documents.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
		}
		echo '<form action="' . esc_url( admin_url( 'admin.php' ) ) . '" method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<p><label for="tytj_time">' . esc_html__( 'Supply date and time (Japan)', 'tystudio-japanese-tax-and-store-records' ) . '</label><br>';
		// The form shows a submitted time and amount again only in the form each field accepts.
		echo '<input type="datetime-local" id="tytj_time" name="tytj_time" required value="' . esc_attr( preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $time ) ? $time : '' ) . '"></p>';
		self::select( 'tytj_category', __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ), self::categories(), $category );
		echo '<p><label for="tytj_net">' . esc_html__( 'Net price (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</label><br>';
		echo '<input type="text" inputmode="numeric" pattern="[0-9]+" id="tytj_net" name="tytj_net" required maxlength="' . (int) strlen( (string) PHP_INT_MAX ) . '" value="' . esc_attr( ctype_digit( $amount ) ? $amount : '' ) . '"></p>';
		self::select(
			'tytj_round',
			__( 'Rounding for this sample', 'tystudio-japanese-tax-and-store-records' ),
			array(
				'floor'   => __( 'Round down', 'tystudio-japanese-tax-and-store-records' ),
				'half_up' => __( 'Round to nearest', 'tystudio-japanese-tax-and-store-records' ),
				'ceil'    => __( 'Round up', 'tystudio-japanese-tax-and-store-records' ),
			),
			$rounding
		);
		echo '<button class="button button-primary" type="submit">' . esc_html__( 'Calculate sample', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		if ( $submitted ) {
			self::result( $pack, $time, $category, $amount, $rounding );
		}
		echo '</div>';
	}

	public static function categories(): array {
		return array(
			'standard'     => __( 'Standard rate', 'tystudio-japanese-tax-and-store-records' ),
			'reduced_food' => __( 'Reduced-rate food', 'tystudio-japanese-tax-and-store-records' ),
			'newspaper'    => __( 'Newspaper', 'tystudio-japanese-tax-and-store-records' ),
			'exempt'       => __( 'Exempt', 'tystudio-japanese-tax-and-store-records' ),
			'nontaxable'   => __( 'Nontaxable', 'tystudio-japanese-tax-and-store-records' ),
			'outside'      => __( 'Outside the scope of tax', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function result( LawPack $pack, string $time, string $category, string $amount, string $rounding ): void {
		try {
			$sample = ( new TaxSimulation( $pack ) )->calculate( $time, $category, $amount, $rounding );
		} catch ( InvalidArgumentException $error ) {
			echo '<p role="alert">' . esc_html__( 'Enter a valid Japanese date, category, rounding method and non-negative whole-yen amount.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		} catch ( OverflowException $error ) {
			echo '<p role="alert">' . esc_html__( 'The sample total exceeds the supported yen range.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		$rate = $sample['result'];
		echo '<h2>' . esc_html__( 'Sample result', 'tystudio-japanese-tax-and-store-records' ) . '</h2><dl>';
		echo '<dt>' . esc_html__( 'Rate', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( null === $rate->rate ? __( 'No numeric rate', 'tystudio-japanese-tax-and-store-records' ) : $rate->rate . '%' ) . '</dd>';
		// The reason the rule pack gave for this result, in words; a code without a label is not shown.
		$reason = match ( $rate->reasonCode ) {
			'base_rate' => __( 'Base rate for this category', 'tystudio-japanese-tax-and-store-records' ),
			'period_rate' => __( 'Rate during the scheduled period', 'tystudio-japanese-tax-and-store-records' ),
			'after_period' => __( 'Rate after the scheduled period', 'tystudio-japanese-tax-and-store-records' ),
			'merchant_category' => __( 'Tax category set by the shop', 'tystudio-japanese-tax-and-store-records' ),
			default => '',
		};
		if ( '' !== $reason ) {
			echo '<dt>' . esc_html__( 'Reason', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $reason ) . '</dd>';
		}
		echo '<dt>' . esc_html__( 'Tax amount', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd id="tytj-preview-tax">' . esc_html( null === $sample['tax'] ? '—' : Yen::format( $sample['tax'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Total including tax', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd id="tytj-preview-total">' . esc_html( Yen::format( $sample['total'] ) ) . '</dd>';
		if ( null !== $rate->qaRef ) {
			echo '<dt>' . esc_html__( 'Source reference', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $rate->qaRef ) . '</dd>';
		}
		echo '</dl>';
		if ( $rate->unconfirmed ) {
			echo '<p>' . esc_html__( 'This result requires confirmation.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
	}
}
