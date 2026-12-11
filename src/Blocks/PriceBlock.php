<?php
/**
 * Site-local editor, dynamic price block and equivalent shortcode.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Blocks;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use TYStudio\TaxJP\Admin\NoticeScope;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Preview\SitePreview;

final class PriceBlock {
	public static function register(): void {
		$root = dirname( __DIR__, 2 );
		wp_register_script(
			'tytj-price-editor',
			plugins_url( 'blocks/price/editor.js', $root . '/tystudio-japanese-tax-and-store-records.php' ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components' ),
			'1.0.0',
			true
		);
		register_block_type( $root . '/blocks/price', array( 'render_callback' => array( self::class, 'render' ) ) );
		add_shortcode( 'tytj_price', array( self::class, 'render' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editorLabels' ) );
		add_action( 'admin_notices', array( self::class, 'cacheNotice' ) );
	}

	/** Localize editor controls from the bundled catalog, including offline installations. */
	public static function editorLabels(): void {
		try {
			$draft = 'bill' === LawPack::bundled()->status;
		} catch ( InvalidArgumentException $error ) {
			$draft = false;
		}
		wp_localize_script(
			'tytj-price-editor',
			'tytjPriceEditor',
			array(
				'title'      => __( 'Tax-inclusive price', 'tystudio-japanese-tax-and-store-records' ),
				'net'        => __( 'Net price (JPY)', 'tystudio-japanese-tax-and-store-records' ),
				'display'    => __( 'Price display', 'tystudio-japanese-tax-and-store-records' ),
				'single'     => __( 'Single price', 'tystudio-japanese-tax-and-store-records' ),
				'restaurant' => __( 'Eat-in and takeaway', 'tystudio-japanese-tax-and-store-records' ),
				'category'   => __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ),
				'choose'     => __( 'Choose a category', 'tystudio-japanese-tax-and-store-records' ),
				'standard'   => __( 'Standard rate', 'tystudio-japanese-tax-and-store-records' ),
				'food'       => __( 'Reduced-rate food', 'tystudio-japanese-tax-and-store-records' ),
				'newspaper'  => __( 'Newspaper', 'tystudio-japanese-tax-and-store-records' ),
				'exempt'     => __( 'Exempt', 'tystudio-japanese-tax-and-store-records' ),
				'nontaxable' => __( 'Nontaxable', 'tystudio-japanese-tax-and-store-records' ),
				'outside'    => __( 'Outside the scope of tax', 'tystudio-japanese-tax-and-store-records' ),
				'rounding'   => __( 'Price rounding', 'tystudio-japanese-tax-and-store-records' ),
				'floor'      => __( 'Round down', 'tystudio-japanese-tax-and-store-records' ),
				'nearest'    => __( 'Round to nearest', 'tystudio-japanese-tax-and-store-records' ),
				'ceil'       => __( 'Round up', 'tystudio-japanese-tax-and-store-records' ),
				'special'    => __( 'Changing labels immediately is difficult. Also show the comparison price during an eligible special display period.', 'tystudio-japanese-tax-and-store-records' ),
				'bill'       => $draft ? __( 'The current rules are a bill. Visitors will see a price availability notice.', 'tystudio-japanese-tax-and-store-records' ) : '',
			)
		);
	}

	public static function render( mixed $attributes ): string {
		try {
			$pack = LawPack::bundled();
		} catch ( InvalidArgumentException $error ) {
			return self::unavailable();
		}
		// Only the isolated, authorized preview request can supply this clock.
		$preview = SitePreview::clock();
		return self::renderWith( is_array( $attributes ) ? $attributes : array(), $pack, $preview ?? new Clock(), null !== $preview );
	}

	public static function renderWith( array $attributes, LawPack $pack, Clock $clock, bool $authorizedSimulation = false ): string {
		try {
			$rows = PriceDisplay::calculate( $attributes, $pack, $clock, $authorizedSimulation );
		} catch ( InvalidArgumentException | DomainException | OverflowException $error ) {
			return self::unavailable();
		}
		$output = '<div class="wp-block-tytj-price">';
		$labels = array(
			'single'   => __( 'Tax-inclusive price', 'tystudio-japanese-tax-and-store-records' ),
			'eat_in'   => __( 'Eat-in', 'tystudio-japanese-tax-and-store-records' ),
			'takeaway' => __( 'Takeaway', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( $rows as $key => $row ) {
			$result = $row['result'];
			$label  = null === $result->rate ? match ( $result->category ) {
				'exempt' => __( 'Exempt', 'tystudio-japanese-tax-and-store-records' ),
				'nontaxable' => __( 'Nontaxable', 'tystudio-japanese-tax-and-store-records' ),
				'outside' => __( 'Outside the scope of tax', 'tystudio-japanese-tax-and-store-records' ),
				default => __( 'Unknown', 'tystudio-japanese-tax-and-store-records' ),
			} : $labels[ $key ];
			$output .= '<p><strong>' . esc_html( $label ) . '</strong> ' . self::amount( $row['gross'], $result->rate ) . self::reference( $pack, $result->qaRef );
			if ( $result->unconfirmed ) {
				$output .= ' ' . esc_html__( 'Provisional', 'tystudio-japanese-tax-and-store-records' );
			}
			$output .= '</p>';
			foreach ( $row['alternates'] as $rate => $amount ) {
				$output .= '<p class="tytj-price-notice">' . esc_html__( 'Comparison price under the special display rules. The current selling price is shown above.', 'tystudio-japanese-tax-and-store-records' ) .
					' ' . self::amount( $amount, $rate ) . self::reference( $pack, $row['special_ref'] ) . '</p>';
			}
		}
		return $output . '</div>';
	}

	private static function amount( int $amount, ?int $rate ): string {
		// number_format converts integers to doubles and loses yen on large values.
		$formatted = strrev( implode( ',', str_split( strrev( (string) $amount ), 3 ) ) );
		if ( null === $rate ) {
			/* translators: %s: whole-yen amount. */
			return esc_html( sprintf( __( '%s yen', 'tystudio-japanese-tax-and-store-records' ), $formatted ) );
		}
		/* translators: 1: whole-yen amount, 2: integer tax rate. */
		return esc_html( sprintf( __( '%1$s yen (tax included at %2$d%%)', 'tystudio-japanese-tax-and-store-records' ), $formatted, $rate ) );
	}

	private static function reference( LawPack $pack, ?string $reference ): string {
		foreach ( $pack->sources as $source ) {
			if ( in_array( $reference, $source['qa_refs'], true ) ) {
				return ' <a href="' . esc_url( $source['url'] ) . '">' . esc_html( $reference ) . '</a>';
			}
		}
		return '';
	}

	private static function unavailable(): string {
		return '<p class="wp-block-tytj-price tytj-price-unavailable">' . esc_html__( 'Please check the selling price with the store.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
	}

	public static function cacheNotice(): void {
		if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || ! current_user_can( 'manage_options' ) || ! NoticeScope::applies() ) {
			return;
		}
		try {
			$due = PriceDisplay::hasDisplayChangeToday( LawPack::bundled(), new Clock() );
		} catch ( InvalidArgumentException $error ) {
			return;
		}
		if ( $due ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'A price display period changes today in Japan. Clear the page cache for pages containing tax-inclusive price blocks and check the displayed amounts.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
		}
	}
}
