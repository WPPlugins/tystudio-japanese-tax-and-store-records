<?php
/**
 * Administrator-only, read-only rehearsal of the reviewed tax boundary cases.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use InvalidArgumentException;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Preview\Rehearsal;

final class RehearsalPage {
	public static function register(): void {
		$title = __( 'Tax change rehearsal', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, 'manage_options', 'tytj-rehearsal', array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Tax change rehearsal', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		try {
			$pack = LawPack::bundled();
		} catch ( InvalidArgumentException $error ) {
			echo '<p role="alert">' . esc_html__( 'The rehearsal is unavailable because the rule pack could not be loaded.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		$states = array(
			'bill'     => __( 'Bill under consideration', 'tystudio-japanese-tax-and-store-records' ),
			'enacted'  => __( 'Enacted', 'tystudio-japanese-tax-and-store-records' ),
			'in_force' => __( 'In force', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<p>' . esc_html__( 'Rule version', 'tystudio-japanese-tax-and-store-records' ) . ' ' . esc_html( $pack->version ) . ' · ' . esc_html( $states[ $pack->status ] ) . '</p>';
		$rows = Rehearsal::run( $pack );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'There are no reviewed rehearsal cases for this version and legal status.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'These samples use Japan time. Compare the expected rate and source with the calculation for each sample.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<p>' . esc_html__( 'The mail-order and subscription terms in these samples do not assume the proposed rate. The subscription sample covers the prepaid portion with no change to the contract.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( 'bill' === $pack->status ) {
			echo '<p>' . esc_html__( 'Bill preview only. This calculation does not change orders, product prices or documents.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		$labels = array(
			'before'        => __( 'Food supplied on March 31, 2027 at 23:59:59', 'tystudio-japanese-tax-and-store-records' ),
			'start'         => __( 'Food supplied on April 1, 2027 at 00:00:00', 'tystudio-japanese-tax-and-store-records' ),
			'overnight'     => __( 'Food sold at 00:30 on April 1 and regularly booked to the previous day', 'tystudio-japanese-tax-and-store-records' ),
			'mail_previous' => __( 'Mail order: terms published December 31, 2026, order received March 31, delivery April 1', 'tystudio-japanese-tax-and-store-records' ),
			'mail_cutoff'   => __( 'Mail order: terms published January 1, 2027, order received March 31, delivery April 1', 'tystudio-japanese-tax-and-store-records' ),
			'subscription'  => __( 'Subscription: contract on December 31, 2026, payment on March 31, delivery April 1', 'tystudio-japanese-tax-and-store-records' ),
			'refund'        => __( 'Return after April 1 of food sold on March 31, 2027', 'tystudio-japanese-tax-and-store-records' ),
			'reversion'     => __( 'Food supplied on April 1, 2029 at 00:00:00', 'tystudio-japanese-tax-and-store-records' ),
			'standard'      => __( 'Standard-rate goods supplied on April 1, 2027', 'tystudio-japanese-tax-and-store-records' ),
			'newspaper'     => __( 'Qualifying newspaper subscription supplied on April 1, 2027', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Sample transaction', 'tystudio-japanese-tax-and-store-records' ), __( 'Expected', 'tystudio-japanese-tax-and-store-records' ), __( 'Calculated', 'tystudio-japanese-tax-and-store-records' ), __( 'Comparison', 'tystudio-japanese-tax-and-store-records' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $key => $row ) {
			$actual = $row['actual'];
			echo '<tr><th scope="row">' . esc_html( $labels[ $key ] ) . '</th><td>';
			RulesPage::rateWithReference( $row['expected_rate'], $row['expected_ref'], $row['expected_provisional'], $pack );
			echo '</td><td>';
			RulesPage::rateWithReference( $actual->rate, $actual->qaRef, $actual->unconfirmed, $pack );
			echo '</td><td>' . esc_html( $row['matches'] ? __( 'Match', 'tystudio-japanese-tax-and-store-records' ) : __( 'Mismatch', 'tystudio-japanese-tax-and-store-records' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
