<?php
/** Render a date-specific copy of saved page content inside the administrator's request. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Preview;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Admin\LawPackNotice;
use TYStudio\TaxJP\Blocks\PriceBlock;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Http\Request;

final class SitePreview {
	private static ?Clock $preview = null;

	public static function clock(): ?Clock {
		return self::$preview;
	}

	private static function nonce_action(): string {
		return 'tytj_site_preview_' . get_current_blog_id();
	}

	public static function register(): void {
		$title = __( 'Preview a page at a future date', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, 'manage_options', 'tytj-site-preview', array( self::class, 'screen' ) );
	}

	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		}
		$posted = Request::posted();
		$input  = $posted ? Request::form(
			array(
				'post_id' => Request::TOKEN,
				'at'      => Request::TOKEN,
			)
		) : array();
		if ( ! $posted && Request::has( 'page_slug', Request::QUERY ) ) {
			$slug = (string) Request::slug( 'page_slug', Request::QUERY );
			$page = '' !== $slug ? get_page_by_path( $slug, OBJECT, 'page' ) : null;
			if ( $page && 'publish' === $page->post_status && current_user_can( 'read_post', $page->ID ) ) {
				$input['post_id'] = (string) $page->ID;
				$date             = Request::token( 'at', Request::QUERY );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $date ) ) {
					$input['at'] = $date;
				}
			}
		}
		// The form shows a submitted ID and time again only in the form its field accepts.
		$id   = is_string( $input['post_id'] ?? null ) && preg_match( '/\A[1-9][0-9]{0,18}\z/', $input['post_id'] ) ? $input['post_id'] : '';
		$time = is_string( $input['at'] ?? null ) && preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $input['at'] ) ? $input['at'] : ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d\TH:i' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Preview a page at a future date', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Preview saved text and tax-inclusive price blocks or shortcodes on a post or page. Links, checkout, and other plugins are disabled in this copy.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( self::nonce_action() );
		echo '<p><label>' . esc_html__( 'Post or page ID', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="post_id" required inputmode="numeric" pattern="[1-9][0-9]*" aria-describedby="tytj-post-id-help" value="' . esc_attr( $id ) . '"></label><br><span class="description" id="tytj-post-id-help">' . esc_html__( 'The ID appears in the address bar when you edit the post or page (post=123).', 'tystudio-japanese-tax-and-store-records' ) . '</span></p>';
		echo '<p><label>' . esc_html__( 'Preview date and time (Japan)', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="datetime-local" name="at" required value="' . esc_attr( $time ) . '"></label></p>';
		echo '<button class="button button-primary">' . esc_html__( 'Preview page', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		if ( $posted ) {
			try {
				echo wp_kses_post( self::sample( $input ) );
			} catch ( DomainException $e ) {
				$message = match ( $e->getMessage() ) {
					'permission' => __( 'Reopen this screen and try again.', 'tystudio-japanese-tax-and-store-records' ),
					'post' => __( 'Enter the ID of a readable post or page.', 'tystudio-japanese-tax-and-store-records' ),
					default => __( 'Enter a valid date and time in Japan.', 'tystudio-japanese-tax-and-store-records' ),
				};
				echo '<p role="alert">' . esc_html( $message ) . '</p>';
			} catch ( \InvalidArgumentException $e ) {
				echo '<p role="alert">' . esc_html( LawPackNotice::message() ) . '</p>';
			}
		}
		echo '</div>';
	}

	public static function sample( array $input ): string {
		if ( ! current_user_can( 'manage_options' ) || ! is_string( $input['_wpnonce'] ?? null ) || ! wp_verify_nonce( sanitize_text_field( $input['_wpnonce'] ), self::nonce_action() ) ) {
			throw new DomainException( 'permission' );
		}
		$time   = $input['at'] ?? null;
		$format = 'Y-m-d\TH:i';
		if ( ! is_string( $time ) || ! preg_match( '/\A(?!0000)\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/D', $time ) ) {
			throw new DomainException( 'date' );
		}
		$at = DateTimeImmutable::createFromFormat( '!' . $format, $time, new DateTimeZone( 'Asia/Tokyo' ) );
		if ( ! $at || $time !== $at->format( $format ) ) {
			throw new DomainException( 'date' );
		}
		$id = $input['post_id'] ?? null;
		if ( ! is_string( $id ) || (string) (int) $id !== $id || (int) $id <= 0 || ! current_user_can( 'read_post', (int) $id ) ) {
			throw new DomainException( 'post' );
		}
		$post = get_post( (int) $id );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'trash' === $post->post_status ) {
			throw new DomainException( 'post' );
		}
		$pack          = LawPack::bundled();
		self::$preview = new Clock( $at );
		try {
			$body    = self::blocks( parse_blocks( $post->post_content ), $pack, 0 );
			$allowed = array_fill_keys( array( 'p', 'div', 'span', 'strong', 'b', 'em', 'i', 'br', 'hr', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'blockquote', 'figure', 'figcaption' ), array() );
			/* translators: %s: date and time in Japan time. */
			$local   = sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), $at->format( 'Y-m-d H:i' ) );
			$notice  = __( 'Private preview', 'tystudio-japanese-tax-and-store-records' ) . ' · ' . $local;
			if ( 'bill' === $pack->status ) {
				$notice .= ' · ' . __( 'Bill under consideration', 'tystudio-japanese-tax-and-store-records' );
			}
			$sources = '';
			foreach ( $pack->sources as $source ) {
				$sources .= '<li><a href="' . esc_url( $source['url'] ) . '">' . esc_html( $source['title'] ) . '</a></li>';
			}
			return '<aside class="notice notice-info inline"><p>' . esc_html( $notice ) . '</p></aside><article><h2>'
				. esc_html( $post->post_title ) . '</h2>' . wp_kses( $body, $allowed ) . '</article><h2>' . esc_html__( 'Official sources', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>' . $sources . '</ul>';
		} finally {
			self::$preview = null;
		}
	}

	/** Render only TY's price function. Unknown dynamic blocks, forms and shortcodes cannot start a checkout. */
	private static function blocks( array $blocks, LawPack $pack, int $level ): string {
		if ( $level > 64 ) {
			return '';
		}
		$html = '';
		foreach ( $blocks as $block ) {
			if ( 'tytj/price' === $block['blockName'] ) {
				$html .= PriceBlock::renderWith( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array(), $pack, self::$preview, true );
				continue;
			}
			$child = 0;
			foreach ( $block['innerContent'] as $part ) {
				if ( null === $part ) {
					$html .= self::blocks( array( $block['innerBlocks'][ $child++ ] ), $pack, $level + 1 );
				} else {
					$html .= preg_replace_callback(
						'/' . get_shortcode_regex( array( 'tytj_price' ) ) . '/s',
						static function ( array $shortcode_match ) use ( $pack ): string {
							if ( '[' === $shortcode_match[1] && ']' === $shortcode_match[6] ) {
								return substr( $shortcode_match[0], 1, -1 );
							}
							$attrs = shortcode_parse_atts( $shortcode_match[3] );
							return PriceBlock::renderWith( is_array( $attrs ) ? $attrs : array(), $pack, self::$preview, true );
						},
						$part
					);
				}
			}
		}
		return $html;
	}
}
