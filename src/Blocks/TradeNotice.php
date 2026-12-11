<?php
/** A merchant-edited disclosure block, reusable from an explicitly published page. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Blocks;

final class TradeNotice {
	private static function fields(): array {
		return array(
			'seller'         => __( 'Seller or business name', 'tystudio-japanese-tax-and-store-records' ),
			'representative' => __( 'Responsible person', 'tystudio-japanese-tax-and-store-records' ),
			'address'        => __( 'Business address', 'tystudio-japanese-tax-and-store-records' ),
			'phone'          => __( 'Contact details', 'tystudio-japanese-tax-and-store-records' ),
			'prices'         => __( 'Prices and additional charges', 'tystudio-japanese-tax-and-store-records' ),
			'payment'        => __( 'Payment methods and timing', 'tystudio-japanese-tax-and-store-records' ),
			'delivery'       => __( 'Delivery or service timing', 'tystudio-japanese-tax-and-store-records' ),
			'returns'        => __( 'Returns and cancellation', 'tystudio-japanese-tax-and-store-records' ),
			'other'          => __( 'Other conditions', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	public static function register(): void {
		$root   = dirname( __DIR__, 2 );
		$labels = self::fields();
		wp_register_script(
			'tytj-trade-notice-editor',
			plugins_url( 'blocks/trade-notice/editor.js', $root . '/tystudio-japanese-tax-and-store-records.php' ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data' ),
			'1.0.0',
			true
		);
		wp_localize_script(
			'tytj-trade-notice-editor',
			'tytjTradeNoticeEditor',
			array(
				'title'  => __( 'Mail-order disclosures', 'tystudio-japanese-tax-and-store-records' ),
				'fields' => $labels,
				'enable' => __( 'Allow public reuse of these details on other pages', 'tystudio-japanese-tax-and-store-records' ),
				'share'  => __( 'To reuse the published details on another page, insert this shortcode.', 'tystudio-japanese-tax-and-store-records' ),
			)
		);
		register_block_type(
			'tytj/trade-notice',
			array(
				'api_version'     => 3,
				'title'           => __( 'Mail-order disclosures', 'tystudio-japanese-tax-and-store-records' ),
				'category'        => 'widgets',
				'attributes'      => array_fill_keys(
					array_keys( $labels ),
					array(
						'type'    => 'string',
						'default' => '',
					)
				) + array(
					'share' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'editor_script'   => 'tytj-trade-notice-editor',
				'render_callback' => array( self::class, 'render' ),
				'supports'        => array(
					'html'     => false,
					'multiple' => false,
				),
			)
		);
		add_shortcode( 'tytj_trade_notice', array( self::class, 'shortcode' ) );
	}

	public static function render( array $attributes ): string {
		$items = '';
		foreach ( self::fields() as $key => $label ) {
			$value = $attributes[ $key ] ?? '';
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue; }
			// Keep merchant text literal through WordPress's subsequent shortcode filter.
			$text   = strtr(
				esc_html( trim( $value ) ),
				array(
					'[' => '&#91;',
					']' => '&#93;',
				)
			);
			$items .= '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . nl2br( $text, false ) . '</dd>';
		}
		return '' === $items ? '' : '<dl class="wp-block-tytj-trade-notice">' . $items . '</dl>';
	}

	public static function shortcode( mixed $attributes ): string {
		$id = is_array( $attributes ) ? ( $attributes['page'] ?? null ) : null;
		if ( ! is_string( $id ) || (string) (int) $id !== $id || (int) $id < 1 ) {
			return ''; }
		$page = get_post( (int) $id );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ||
			! is_post_publicly_viewable( $page ) || ! has_block( 'tytj/trade-notice', $page ) ) {
			return ''; }
		// Never execute arbitrary blocks, embeds or shortcodes found in the source page.
		$blocks = parse_blocks( $page->post_content );
		$notice = null;
		while ( $blocks ) {
			$block = array_pop( $blocks );
			if ( 'tytj/trade-notice' === $block['blockName'] ) {
				if ( null !== $notice ) {
					return ''; }
				$notice = $block['attrs'];
			}
			foreach ( $block['innerBlocks'] as $child ) {
				$blocks[] = $child; }
		}
		return true === ( $notice['share'] ?? false ) ? self::render( $notice ) : '';
	}
}
