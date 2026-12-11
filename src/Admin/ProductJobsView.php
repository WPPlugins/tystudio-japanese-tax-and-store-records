<?php
/** Product selection, fixed before/after values, approval and history. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductAccess;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductCommandRunner;
use TYStudio\TaxJP\Adapters\WooCommerce\ProductSelection;
use TYStudio\TaxJP\Install\Schema;
use TYStudio\TaxJP\Price\PriceFormula;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use TYStudio\TaxJP\Http\Request;

final class ProductJobsView {
	private const HISTORY_PAGE_SIZE = 50;

	public static function screen(): void {
		try {
			ProductJobsPage::authorize();
		} catch ( DomainException $e ) {
			wp_die( esc_html( self::error( 'permission' ) ), '', array( 'response' => 403 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Product changes and history', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Change the tax category, transaction type or regular price of many products at once. You can check the changes before they are made, and restore each job later.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$posted = Request::posted();
		if ( $posted ) {
			check_admin_referer( 'tytj_product_preview' );
		}
		$fields   = $posted ? ProductJobsPage::posted() : array();
		$data     = $fields ?? self::accepted();
		$selected = $posted ? '' : Request::key( 'preset', Request::QUERY );
		try {
			$presets = CatalogPresets::names();
			$preset  = '' === $selected ? array() : CatalogPresets::load( $selected );
		} catch ( RuntimeException $error ) {
			echo '<p role="alert">' . esc_html__( 'Saved filters could not be read. Reload the page to try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		if ( $presets ) {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
			self::hidden( array( 'page' => ProductJobsPage::SLUG ) );
			self::select( 'preset', __( 'Saved filters', 'tystudio-japanese-tax-and-store-records' ), $presets, $selected );
			echo ' <button class="button">' . esc_html__( 'Load filters', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		}
		if ( null === $preset ) {
			echo '<p role="alert">' . esc_html__( 'This saved filter is unavailable. Select another filter.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		// The preview runs before the form is drawn, so that a refused value is marked at its field.
		$error = null === $fields ? ProductJobsPage::refusal() : '';
		$plan  = null;
		if ( '' === $error && $data ) {
			$field = $data['field'] ?? '';
			if ( 'category' === $field || 'txn_type' === $field ) {
				$data['value'] = $data[ $field ] ?? '';
			}
			try {
				$plan = ProductJobsPage::preview( $data );
			} catch ( DomainException | RuntimeException $e ) {
				$error = $e->getMessage();
			}
		}
		$place = '' === $error ? array( '', '' ) : self::place( $error, $data );
		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( self::error( $place[1] ) ) . '</p></div>';
		}
		$source = $data ? $data : ( $preset ? $preset : self::linked() );
		$shown  = self::shown( $source );
		if ( 'regular_price' !== ( $shown['field'] ?? 'regular_price' ) ) {
			// For a tax category or transaction type change, "value" holds the chosen code, which its own
			// list shows. The amount field belongs to a price change and stays empty.
			unset( $shown['value'] );
		}
		self::form( $shown, $place[0], '' === $place[0] ? '' : self::error( $place[1] ) );
		try {
			if ( null !== $plan ) {
				$page = is_string( $data['preview_page'] ?? null ) ? max( 1, (int) $data['preview_page'] ) : 1;
				self::changes( $data, $plan, $page );
			}
			self::history();
		} catch ( DomainException | RuntimeException $e ) {
			echo '<p role="alert">' . esc_html( self::error( $e->getMessage() ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * After a field was refused: every other field of the form as its reader accepts it, so that the
	 * form keeps what was typed. Nothing is previewed from these values.
	 */
	private static function accepted(): array {
		$accepted = array();
		foreach ( ProductJobsPage::schema() as $key => $kind ) {
			$value = is_array( $kind ) ? Request::read( $key, $kind[0], Request::POST, $kind[1] ) : Request::read( $key, $kind );
			if ( null !== $value ) {
				$accepted[ $key ] = $value;
			}
		}
		return $accepted;
	}

	/**
	 * Read-only links from other screens may fill in the form. Nothing is previewed or written until
	 * the form itself is sent with its nonce.
	 *
	 * - tytj_products: product or variation IDs, positive whole numbers separated by commas, at most
	 *   100 (for example admin.php?page=tytj-product-jobs&tytj_products=12,34). A value in any other
	 *   form is ignored. The tax category change is selected.
	 * - tytj_tax_group: only "unassigned", the products without a tax category. The tax category
	 *   change is selected.
	 */
	private static function linked(): array {
		$linked = array();
		$ids    = Request::token( 'tytj_products', Request::QUERY );
		if ( 1 === preg_match( '/\A[1-9][0-9]{0,18}(?:,[1-9][0-9]{0,18}){0,99}\z/', $ids ) ) {
			$list = array();
			foreach ( explode( ',', $ids ) as $id ) {
				if ( (string) (int) $id !== $id ) {
					$list = array();
					break;
				}
				$list[ (int) $id ] = true;
			}
			if ( $list ) {
				$linked['ids'] = implode( ', ', array_keys( $list ) );
			}
		}
		if ( 'unassigned' === Request::key( 'tytj_tax_group', Request::QUERY ) ) {
			$linked['tax_group'] = 'unassigned';
		}
		if ( $linked ) {
			$linked['field'] = 'category';
		}
		return $linked;
	}

	/**
	 * The field a refusal belongs to and the message for it: array( field name or '', message code ).
	 * An empty field name means the message stays at the top of the form only.
	 */
	private static function place( string $code, array $data ): array {
		$text = static fn( string $key ): string => is_string( $data[ $key ] ?? null ) ? $data[ $key ] : '';
		if ( 'slug' === $code ) {
			foreach ( array( 'cat_slug', 'tag_slug' ) as $key ) {
				if ( Request::has( $key ) && null === Request::slug( $key ) ) {
					return array( $key, 'slug' );
				}
			}
			return array( '', 'slug' );
		}
		if ( 'value' === $code ) {
			return array( 'value', 'value' );
		}
		if ( 'date' === $code ) {
			$at   = $text( 'at' );
			$time = 1 === preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $at )
				? DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $at, new DateTimeZone( 'Asia/Tokyo' ) ) : false;
			$past = false === $time || $time->format( 'Y-m-d\TH:i' ) !== $at || $time <= ( new Clock() )->now();
			return '' !== $at && $past ? array( 'at', 'date' ) : array( 'until', 'until' );
		}
		if ( 'input' !== $code ) {
			return array( '', $code );
		}
		$words = preg_split( '/[\s,、]+/u', trim( $text( 'ids' ) ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $words ) ? $words : array( '' ) as $word ) {
			if ( (string) (int) $word !== $word || (int) $word < 1 ) {
				return array( 'ids', 'ids' );
			}
		}
		$filters = array_filter( array_map( $text, ProductSelection::KEYS ), static fn( string $value ): bool => '' !== $value );
		if ( ! $words && ! $filters ) {
			return array( 'ids', 'empty' );
		}
		foreach ( array( 'low', 'high' ) as $key ) {
			if ( '' !== $text( $key ) && ! ProductSelection::valid( $key, $text( $key ) ) ) {
				return array( $key, 'range' );
			}
		}
		if ( '' !== $text( 'low' ) && '' !== $text( 'high' ) && (int) $text( 'low' ) > (int) $text( 'high' ) ) {
			return array( 'low', 'range' );
		}
		$method = '' === $text( 'method' ) ? 'fixed' : $text( 'method' );
		$value  = $text( 'value' );
		$valid  = match ( $method ) {
			'fixed' => 1 === preg_match( '/\A[0-9]{1,15}\z/', $value ),
			'delta' => 1 === preg_match( '/\A[+-]?[0-9]{1,15}\z/', $value ),
			'percent' => 1 === preg_match( '/\A[+-]?[0-9]{1,8}(?:\.[0-9]{1,6})?\z/', $value ),
			'expression' => PriceFormula::wellFormed( $value ),
			default => true,
		};
		if ( 'regular_price' === $text( 'field' ) && ! $valid ) {
			return array( 'value', $method );
		}
		return array( '', 'input' );
	}

	/**
	 * The submitted or saved values the form shows again. A typed field keeps what was typed, as its
	 * reader sanitized it, so that the person can correct it; a choice is kept only when it is one of
	 * the choices offered.
	 */
	private static function shown( array $data ): array {
		$shown = array();
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$valid = match ( $key ) {
				'ids', 'value', 'low', 'high', 'at', 'until' => strlen( $value ) <= 65536,
				'field' => in_array( $value, array( 'regular_price', 'category', 'txn_type' ), true ),
				'method' => in_array( $value, array( 'fixed', 'delta', 'percent', 'expression' ), true ),
				'round' => in_array( $value, array( 'floor', 'half_up', 'ceil' ), true ),
				'step' => in_array( $value, array( '1', '10', '100' ), true ),
				'category' => isset( TaxPreviewPage::categories()[ $value ] ),
				'txn_type' => isset( ProductJobsPage::types()[ $value ] ),
				default => in_array( $key, ProductSelection::KEYS, true ) && ProductSelection::valid( $key, $value ),
			};
			if ( $valid ) {
				$shown[ $key ] = $value;
			}
		}
		return $shown;
	}

	/**
	 * The selection and change form. $place names the field a refused value belongs to; that field gets
	 * $message next to it, linked by aria-describedby.
	 */
	private static function form( array $data, string $place = '', string $message = '' ): void {
		$value    = static fn( string $key ): string => is_string( $data[ $key ] ?? null ) ? $data[ $key ] : '';
		$choice   = static fn( string $key, string $fallback ): string => empty( $data[ $key ] ) || ! is_string( $data[ $key ] ) ? $fallback : $data[ $key ];
		$describe = static function ( string $key, string $help = '' ) use ( $place ): void {
			if ( $key === $place ) {
				echo ' aria-invalid="true" aria-describedby="' . esc_attr( trim( 'tytj-field-' . $key . '-error ' . $help ) ) . '"';
			} elseif ( '' !== $help ) {
				echo ' aria-describedby="' . esc_attr( $help ) . '"';
			}
		};
		$note     = static function ( string $key ) use ( $place, $message ): void {
			if ( $key === $place ) {
				echo '<br><strong class="tytj-field-error" id="' . esc_attr( 'tytj-field-' . $key . '-error' ) . '">' . esc_html( $message ) . '</strong>';
			}
		};
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( 'tytj_product_preview' );
		echo '<p><label for="tytj-field-ids">' . esc_html__( 'Product or variation IDs', 'tystudio-japanese-tax-and-store-records' ) . '</label>';
		$note( 'ids' );
		echo '<br><textarea rows="2" class="large-text" id="tytj-field-ids" name="ids"';
		$describe( 'ids', 'tytj-ids' );
		echo '>' . esc_textarea( $value( 'ids' ) ) . '</textarea>';
		echo '<span id="tytj-ids" class="description">' . esc_html__( 'Separate IDs with commas or spaces.', 'tystudio-japanese-tax-and-store-records' ) . '</span></p>';
		$filtered = array_filter( array_map( $value, ProductSelection::KEYS ), static fn( string $text ): bool => '' !== $text );
		echo '<details' . ( $filtered || in_array( $place, ProductSelection::KEYS, true ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Catalog filters', 'tystudio-japanese-tax-and-store-records' ) . '</summary>';
		foreach ( array(
			'cat_slug' => 'product_cat',
			'tag_slug' => 'product_tag',
		) as $key => $taxonomy ) {
			echo '<p>';
			self::term_field( $key, $taxonomy, $value( $key ), $key === $place );
			$note( $key );
			echo '</p>';
		}
		foreach ( array(
			'low'  => __( 'Minimum regular price (JPY)', 'tystudio-japanese-tax-and-store-records' ),
			'high' => __( 'Maximum regular price (JPY)', 'tystudio-japanese-tax-and-store-records' ),
		) as $key => $label ) {
			echo '<p><label for="' . esc_attr( 'tytj-field-' . $key ) . '">' . esc_html( $label ) . '</label> <input id="' . esc_attr( 'tytj-field-' . $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value( $key ) ) . '"';
			$describe( $key );
			echo '>';
			$note( $key );
			echo '</p>';
		}
		$any = array( '' => __( 'Any', 'tystudio-japanese-tax-and-store-records' ) );
		self::select( 'wc_type', __( 'Product type', 'tystudio-japanese-tax-and-store-records' ), $any + wc_get_product_types() + array( 'variation' => __( 'Variation', 'tystudio-japanese-tax-and-store-records' ) ), $value( 'wc_type' ) );
		self::select( 'tax_group', __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ), $any + TaxPreviewPage::categories() + array( 'unassigned' => __( 'Not set', 'tystudio-japanese-tax-and-store-records' ) ), $value( 'tax_group' ) );
		self::select( 'stock', __( 'Stock status', 'tystudio-japanese-tax-and-store-records' ), $any + wc_get_product_stock_status_options(), $value( 'stock' ) );
		echo '<p><label><input type="checkbox" name="all_products" value="1" ' . checked( '1', $value( 'all_products' ), false ) . '> '
			. esc_html__( 'Include all editable products when no filters or IDs are entered', 'tystudio-japanese-tax-and-store-records' ) . '</label></p></details>';
		echo '<fieldset><legend>' . esc_html__( 'Choose one change', 'tystudio-japanese-tax-and-store-records' ) . '</legend>';
		echo '<p class="description">' . esc_html__( 'The tax category and the transaction type are saved one at a time, as separate changes.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$selected = $choice( 'field', 'regular_price' );
		foreach ( array(
			'regular_price' => __( 'Regular price', 'tystudio-japanese-tax-and-store-records' ),
			'category'      => __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ),
			'txn_type'      => __( 'Transaction type', 'tystudio-japanese-tax-and-store-records' ),
		) as $key => $label ) {
			echo '<p><label><input type="radio" name="field" value="' . esc_attr( $key ) . '" ' . checked( $key, $selected, false ) . '> ' . esc_html( $label ) . '</label> ';
			if ( 'regular_price' === $key ) {
				self::select(
					'method',
					__( 'Price calculation', 'tystudio-japanese-tax-and-store-records' ),
					array(
						'fixed'      => __( 'Set amount (JPY)', 'tystudio-japanese-tax-and-store-records' ),
						'delta'      => __( 'Add or subtract yen', 'tystudio-japanese-tax-and-store-records' ),
						'percent'    => __( 'Percentage change', 'tystudio-japanese-tax-and-store-records' ),
						'expression' => __( 'Formula', 'tystudio-japanese-tax-and-store-records' ),
					),
					$choice( 'method', 'fixed' )
				);
				echo ' <label for="tytj-field-value">' . esc_html__( 'Amount or formula', 'tystudio-japanese-tax-and-store-records' ) . '</label> <input id="tytj-field-value" name="value" maxlength="256" value="' . esc_attr( $value( 'value' ) ) . '"';
				$describe( 'value', 'tytj-value-help' );
				echo '>';
				$note( 'value' );
				echo '<br><span class="description" id="tytj-value-help">' . esc_html__( 'Example: -10 for a 10 percent discount, or round(price * 0.9) for a formula.', 'tystudio-japanese-tax-and-store-records' ) . '</span><br>';
				self::select(
					'round',
					__( 'Rounding', 'tystudio-japanese-tax-and-store-records' ),
					array(
						'half_up' => __( 'Round to nearest', 'tystudio-japanese-tax-and-store-records' ),
						'floor'   => __( 'Round down', 'tystudio-japanese-tax-and-store-records' ),
						'ceil'    => __( 'Round up', 'tystudio-japanese-tax-and-store-records' ),
					),
					$choice( 'round', 'half_up' )
				);
				self::select(
					'step',
					__( 'Rounding unit (JPY)', 'tystudio-japanese-tax-and-store-records' ),
					array(
						1   => '1',
						10  => '10',
						100 => '100',
					),
					$choice( 'step', '1' )
				);
			} else {
				echo '<select name="' . esc_attr( $key ) . '" aria-label="' . esc_attr( $label ) . '">';
				foreach ( ( 'category' === $key ? TaxPreviewPage::categories() : ProductJobsPage::types() ) as $code => $name ) {
					echo '<option value="' . esc_attr( $code ) . '" ' . selected( $code, $value( $key ), false ) . '>' . esc_html( $name ) . '</option>';
				}
				echo '</select>';
			}
			echo '</p>';
		}
		echo '</fieldset>';
		foreach ( array(
			'at'    => __( 'Schedule in Japan time (leave blank to queue immediately)', 'tystudio-japanese-tax-and-store-records' ),
			'until' => __( 'Automatic restore time in Japan (optional)', 'tystudio-japanese-tax-and-store-records' ),
		) as $key => $label ) {
			echo '<p><label for="' . esc_attr( 'tytj-field-' . $key ) . '">' . esc_html( $label ) . '</label> <input type="datetime-local" id="' . esc_attr( 'tytj-field-' . $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value( $key ) ) . '"';
			$describe( $key );
			echo '>';
			$note( $key );
			echo '</p>';
		}
		echo '<button class="button button-primary">' . esc_html__( 'Preview changes', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	/**
	 * A category or tag filter. The list shows the term names and sends the stored slug, which the
	 * filter matches; WordPress stores a Japanese slug percent-encoded. A shop with more than 500 terms
	 * gets a text field with the names as suggestions instead.
	 */
	private static function term_field( string $key, string $taxonomy, string $current, bool $invalid ): void {
		$id    = 'tytj-field-' . $key;
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 501,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) || count( $terms ) > 500 ) {
			$label = 'cat_slug' === $key ? __( 'Product category slug', 'tystudio-japanese-tax-and-store-records' ) : __( 'Product tag slug', 'tystudio-japanese-tax-and-store-records' );
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <input id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $current ) . '" list="' . esc_attr( $id . '-list' ) . '"' . ( $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id . '-error' ) . '"' : '' ) . '>';
			self::slug_list( $id . '-list', $taxonomy );
			return;
		}
		$label = 'cat_slug' === $key ? __( 'Product category', 'tystudio-japanese-tax-and-store-records' ) : __( 'Product tag', 'tystudio-japanese-tax-and-store-records' );
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '"' . ( $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id . '-error' ) . '"' : '' ) . '>';
		echo '<option value="">' . esc_html__( 'Any', 'tystudio-japanese-tax-and-store-records' ) . '</option>';
		$found = '' === $current;
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$found = $found || $term->slug === $current;
				echo '<option value="' . esc_attr( $term->slug ) . '" ' . selected( $term->slug, $current, false ) . '>' . esc_html( $term->name ) . '</option>';
			}
		}
		if ( ! $found ) {
			// A saved filter can name a term deleted since; it stays visible and selects no products.
			echo '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( rawurldecode( $current ) ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Suggestions for a slug filter. WordPress shows a Japanese slug decoded on the term screens, while
	 * the filter matches the stored, percent-encoded slug; each suggestion inserts the stored form.
	 */
	private static function slug_list( string $id, string $taxonomy ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return;
		}
		echo '<datalist id="' . esc_attr( $id ) . '">';
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				echo '<option value="' . esc_attr( $term->slug ) . '" label="' . esc_attr( $term->name ) . '"></option>';
			}
		}
		echo '</datalist>';
	}

	private static function select( string $field, string $label, array $choices, string $value ): void {
		echo ' <label>' . esc_html( $label ) . ' <select name="' . esc_attr( $field ) . '">';
		foreach ( $choices as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $key, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label>';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => ProductJobsPage::SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	public static function label( string $code ): string {
		return match ( $code ) {
			'eligible' => __( 'Ready to change', 'tystudio-japanese-tax-and-store-records' ),
			'unchanged' => __( 'Unchanged', 'tystudio-japanese-tax-and-store-records' ),
			'sale_would_end' => __( 'Review required: this price would remove the existing sale. This product is excluded.', 'tystudio-japanese-tax-and-store-records' ),
			'active_price' => __( 'Review required: changing the regular price would replace a separately set selling price. This product is excluded.', 'tystudio-japanese-tax-and-store-records' ),
			'currency' => __( 'This preview requires JPY as the shop currency.', 'tystudio-japanese-tax-and-store-records' ),
			'type' => __( 'Review this product type in its own price settings.', 'tystudio-japanese-tax-and-store-records' ),
			'stored_price' => __( 'Review required: a stored price is missing or cannot be represented in whole yen.', 'tystudio-japanese-tax-and-store-records' ),
			'scheduled', 'pending' => __( 'Queued', 'tystudio-japanese-tax-and-store-records' ),
			'running', 'claimed', 'persisted' => __( 'Processing', 'tystudio-japanese-tax-and-store-records' ),
			'completed', 'applied' => __( 'Completed', 'tystudio-japanese-tax-and-store-records' ),
			'failed' => __( 'Finished with errors', 'tystudio-japanese-tax-and-store-records' ),
			'cancelled' => __( 'Cancelled', 'tystudio-japanese-tax-and-store-records' ),
			'expired' => __( 'Skipped because the restore time has passed', 'tystudio-japanese-tax-and-store-records' ),
			'conflict' => __( 'Skipped because the product changed', 'tystudio-japanese-tax-and-store-records' ),
			'uncertain' => __( 'Check the catalog before retrying', 'tystudio-japanese-tax-and-store-records' ),
			'formula' => __( 'Review the formula and the supported price range.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Unavailable or excluded', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	/** A before or after value for a screen ("1,500円"), or for the CSV preview ("1500 JPY", unchanged). */
	private static function display( string $field, mixed $raw, bool $screen = true ): string {
		if ( null === $raw || '' === $raw ) {
			return __( 'Not set', 'tystudio-japanese-tax-and-store-records' );
		}
		if ( 'category' === $field || 'txn_type' === $field ) {
			$labels = 'category' === $field ? TaxPreviewPage::categories() : ProductJobsPage::types();
			return $labels[ $raw ] ?? __( 'Not recorded', 'tystudio-japanese-tax-and-store-records' );
		}
		if ( ! $screen || ! is_scalar( $raw ) ) {
			return ( is_scalar( $raw ) ? (string) $raw : '' ) . ' JPY';
		}
		return Yen::format( is_int( $raw ) ? $raw : (string) $raw );
	}

	private static function headers( array $names ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $names as $name ) {
			echo '<th scope="col">' . esc_html( $name ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	private static function changes( array $input, array $plan, int $page ): void {
		echo '<h2>' . esc_html__( 'Preview changes', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		$pages = max( 1, (int) ceil( count( $plan['rows'] ) / 100 ) );
		$page  = min( $page, $pages );
		// The confirmation, the CSV request and a saved filter repeat the values this preview validated and used.
		$options = 'regular_price' === $input['field'] ? array( 'method', 'round', 'step' ) : array();
		$fields  = array_intersect_key( $input, array_flip( array_merge( array( 'ids', 'field', 'value', 'at', 'until' ), $options, ProductSelection::KEYS ) ) );
		if ( ! empty( $fields['at'] ) ) {
			echo '<p>' . esc_html__( 'Scheduled start (Japan)', 'tystudio-japanese-tax-and-store-records' ) . ' ' . esc_html( self::local( $fields['at'] ) ) . '</p>';
		}
		if ( ! empty( $fields['until'] ) ) {
			echo '<p>' . esc_html__( 'Automatic restore time (Japan)', 'tystudio-japanese-tax-and-store-records' ) . ' ' . esc_html( self::local( $fields['until'] ) ) . '</p>';
		}
		/* translators: 1: products eligible for a change, 2: products in the selection. */
		echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d products are eligible.', 'tystudio-japanese-tax-and-store-records' ), count( $plan['items'] ), count( $plan['rows'] ) ) ) . '</p>';
		self::headers( array( __( 'Product', 'tystudio-japanese-tax-and-store-records' ), __( 'Before', 'tystudio-japanese-tax-and-store-records' ), __( 'After', 'tystudio-japanese-tax-and-store-records' ), __( 'Status', 'tystudio-japanese-tax-and-store-records' ) ) );
		foreach ( array_slice( $plan['rows'], ( $page - 1 ) * 100, 100 ) as $row ) {
			echo '<tr><th scope="row">' . esc_html( '#' . $row['id'] . ' ' . $row['name'] ) . '</th><td>' . esc_html( self::display( $input['field'], $row['old'] ) )
				. '</td><td>' . esc_html( self::display( $input['field'], $row['value'] ) ) . '</td><td>' . esc_html( self::label( $row['status'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( array_intersect_key( $fields, array_flip( array_merge( array( 'ids' ), ProductSelection::KEYS ) ) ) + array( 'action' => 'tytj_save_product_filter' ) );
		wp_nonce_field( CatalogPresets::nonce( $fields ) );
		echo '<p><label>' . esc_html__( 'Filter name', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="preset_name" maxlength="60" required></label> ';
		echo '<button class="button">' . esc_html__( 'Save these filters', 'tystudio-japanese-tax-and-store-records' ) . '</button></p></form>';
		if ( $pages > 1 ) {
			echo '<form method="post" action="' . esc_url( self::url() ) . '">';
			wp_nonce_field( 'tytj_product_preview' );
			self::hidden( $fields + array( $input['field'] => $input['value'] ) );
			echo '<p><label>' . esc_html__( 'Preview page number', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="number" name="preview_page" min="1" max="' . (int) $pages . '" value="' . (int) $page . '"></label> / ' . (int) $pages . ' ';
			echo '<button class="button">' . esc_html__( 'Show page', 'tystudio-japanese-tax-and-store-records' ) . '</button></p></form>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden(
			$fields + array(
				'action' => 'tytj_price_csv',
				'digest' => $plan['digest'],
			)
		);
		wp_nonce_field( 'tytj_price_csv|' . $plan['digest'] );
		echo '<p><button class="button">' . esc_html__( 'Download full preview (CSV)', 'tystudio-japanese-tax-and-store-records' ) . '</button></p></form>';
		if ( $plan['items'] ) {
			self::confirm_form( $fields, $plan['digest'], count( $plan['items'] ), false );
		}
	}

	/** A previewed Japan time from the form ('Y-m-d\TH:i') written like the other times on screen. */
	private static function local( string $time ): string {
		return 1 === preg_match( '/\A([0-9]{4}-[0-9]{2}-[0-9]{2})T([0-9]{2}:[0-9]{2})\z/', $time, $parts ) ? JapanTime::day( $parts[1] ) . ' ' . $parts[2] : $time;
	}

	private static function hidden( array $fields ): void {
		foreach ( $fields as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
	}

	public static function csv(): void {
		try {
			ProductJobsPage::authorize();
		} catch ( DomainException $e ) {
			wp_die( esc_html( self::error( 'permission' ) ), '', array( 'response' => 403 ) );
			return;
		}
		$input = Request::posted() ? ProductJobsPage::posted() : null;
		if ( null === $input || ! is_string( $input['digest'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $input['digest'] ) ) {
			wp_die( esc_html( self::error( 'permission' ) ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( 'tytj_price_csv|' . $input['digest'] );
		try {
			$plan = ProductJobsPage::preview( $input );
			if ( ! hash_equals( $plan['digest'], $input['digest'] ) ) {
				throw new DomainException( 'changed' ); }
		} catch ( DomainException | RuntimeException $err ) {
			wp_die( esc_html( self::error( $err->getMessage() ) ), '', array( 'response' => 409 ) );
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="tytj-price-preview.csv"' );
		$out = fopen( 'php://output', 'wb' );
		echo "\xEF\xBB\xBF";
		fputcsv( $out, array( 'ID', __( 'Product', 'tystudio-japanese-tax-and-store-records' ), __( 'Before', 'tystudio-japanese-tax-and-store-records' ), __( 'After', 'tystudio-japanese-tax-and-store-records' ), __( 'Status', 'tystudio-japanese-tax-and-store-records' ) ), ',', '"', '', "\r\n" );
		foreach ( $plan['rows'] as $row ) {
			$cells = array( $row['id'], $row['name'], self::display( $input['field'], $row['old'], false ), self::display( $input['field'], $row['value'], false ), self::label( $row['status'] ) );
			fputcsv( $out, array_map( array( self::class, 'csv_cell' ), $cells ), ',', '"', '', "\r\n" );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the HTTP output stream; no filesystem is accessed.
		exit;
	}

	private static function csv_cell( mixed $cell ): string {
		$text = (string) $cell;
		return preg_match( '/\A(?:[\s\p{Z}]*[=+@-]|[\x00-\x1f])/u', $text ) ? "'" . $text : $text;
	}

	private static function confirm_form( array $fields, string $digest, int $count, bool $restore ): void {
		global $wpdb;
		if ( ! ProductCommandRunner::available( $wpdb ) ) {
			echo '<p role="status">' . esc_html( self::error( 'storage' ) ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$fields += ProductJobsPage::confirmation( $digest ) + array(
			'action'    => 'tytj_product_job',
			'operation' => $restore ? 'undo' : 'apply',
		);
		self::hidden( $fields );
		$label = $restore
			/* translators: %d: number of products selected for restoration. */
			? __( 'Confirm restoration (%d)', 'tystudio-japanese-tax-and-store-records' )
			/* translators: %d: number of products selected for changes. */
			: __( 'Confirm changes (%d)', 'tystudio-japanese-tax-and-store-records' );
		echo '<p><button class="button button-primary">' . esc_html( sprintf( $label, $count ) ) . '</button></p></form>';
	}

	private static function history(): void {
		global $wpdb;
		Schema::ensure();
		$jobs   = $wpdb->prefix . 'tytj_jobs';
		$snaps  = $wpdb->prefix . 'tytj_snapshots';
		$all    = current_user_can( 'manage_options' );
		$before = self::query_id( 'before_job' );
		// The first snapshot of a job names the changed field and, for a classification, the value set.
		$list = $wpdb->get_results( $wpdb->prepare( "SELECT id,type,status,total,done,failed,scheduled_at,started_at,(SELECT f.field FROM %i f WHERE f.job_id=j.id ORDER BY f.id LIMIT 1) AS changed_field,(SELECT v.new_value FROM %i v WHERE v.job_id=j.id ORDER BY v.id LIMIT 1) AS changed_value FROM %i j WHERE (%d=1 OR user_id=%d) AND (%d=0 OR j.id<%d) AND (type='woo_product' OR (type='restore' AND EXISTS (SELECT 1 FROM %i s WHERE s.job_id=j.id AND s.object_type='wc_product'))) ORDER BY id DESC LIMIT 51", $snaps, $snaps, $jobs, (int) $all, get_current_user_id(), $before, $before, $snaps ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		echo '<h2>' . esc_html__( 'Recent jobs', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		echo '<p>' . esc_html__( 'Queued jobs run automatically within a few minutes, or at their scheduled time. On a site with few visits, a job can start later.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( ! $list ) {
			echo '<p>' . esc_html__( 'No product jobs yet.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return; }
		$selected = self::query_id( 'job' );
		foreach ( array_slice( $list, 0, 50 ) as $row ) {
			$when = '';
			if ( is_string( $row['started_at'] ) ) {
				/* translators: %s: date and time in Japan time when the job started. */
				$when = ' · ' . sprintf( __( 'Started %s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $row['started_at'] ) );
			} elseif ( 'scheduled' === $row['status'] && is_string( $row['scheduled_at'] ) ) {
				// Not started yet: the time is when the job is planned to start.
				/* translators: %s: date and time in Japan time. */
				$when = ' · ' . sprintf( __( 'Starts %s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $row['scheduled_at'] ) );
			}
			echo '<p><a href="' . esc_url( self::url( array( 'job' => $row['id'] ) ) ) . '">#' . esc_html( $row['id'] ) . '</a> · '
				. esc_html( self::change( (string) $row['type'], $row['changed_field'], $row['changed_value'] ) ) . ' · '
				/* translators: 1: number of products processed so far, 2: number of products in the job. */
				. esc_html( self::label( $row['status'] ) . $when ) . ' · ' . esc_html( sprintf( __( 'Processed %1$d of %2$d', 'tystudio-japanese-tax-and-store-records' ), (int) $row['done'], (int) $row['total'] ) )
				/* translators: %d: number of items requiring the shop operator's review. */
				. ' · ' . esc_html( sprintf( __( 'Items requiring review: %d', 'tystudio-japanese-tax-and-store-records' ), (int) $row['failed'] ) ) . '</p>';
		}
		if ( count( $list ) > 50 ) {
			echo '<p><a href="' . esc_url( self::url( array( 'before_job' => $list[49]['id'] ) ) ) . '">' . esc_html__( 'Older entries', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>'; }
		if ( $selected > 0 ) {
			self::details( $selected, $snaps ); }
	}

	private static function details( int $selected, string $snaps ): void {
		global $wpdb;
		try {
			$job = ProductJobsPage::progress( $selected );
		} catch ( DomainException $e ) {
			return;
		}
		$can_restore = 'woo_product' === $job['type'] && $job['done'] > 0 && in_array( $job['status'], array( 'completed', 'failed', 'cancelled' ), true );
		if ( '1' === Request::token( 'result', Request::QUERY ) ) {
			ProductJobResults::screen( $selected );
			return;
		}
		echo '<p><a href="' . esc_url(
			self::url(
				array(
					'job'    => $selected,
					'result' => '1',
				)
			)
		) . '">' . esc_html__( 'Execution result and email', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		if ( $can_restore && '1' === Request::token( 'restore_preview', Request::QUERY ) ) {
			echo '<p><a href="' . esc_url( self::url( array( 'job' => $selected ) ) ) . '">' . esc_html__( 'Job details', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			self::restore( $selected );
			return;
		}
		$before = self::query_id( 'before_snapshot' );
		$after  = self::query_id( 'after_snapshot' );
		if ( $before ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,object_id,field,status FROM %i WHERE job_id=%d AND object_type='wc_product' AND id<%d ORDER BY id DESC LIMIT %d",
					$snaps,
					$selected,
					$before,
					self::HISTORY_PAGE_SIZE + 1
				),
				ARRAY_A
			);
		} else {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,object_id,field,status FROM %i WHERE job_id=%d AND object_type='wc_product' AND id>%d ORDER BY id ASC LIMIT %d",
					$snaps,
					$selected,
					$after,
					self::HISTORY_PAGE_SIZE + 1
				),
				ARRAY_A
			);
		}
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		$more = count( $results ) > self::HISTORY_PAGE_SIZE;
		if ( $more ) {
			array_pop( $results ); }
		if ( $before ) {
			$results = array_reverse( $results ); }
		echo '<h3>' . esc_html__( 'Job details', 'tystudio-japanese-tax-and-store-records' ) . ' #' . esc_html( (string) $selected ) . '</h3><ul>';
		foreach ( $results as $row ) {
			$label = ProductAccess::canEdit( get_current_user_id(), (int) $row['object_id'] )
				? '#' . $row['object_id'] . ' · ' . self::label( $row['status'] ) : __( 'Unavailable or excluded', 'tystudio-japanese-tax-and-store-records' );
			echo '<li>' . esc_html( $label ) . '</li>';
		}
		echo '</ul>';
		if ( $results ) {
			$first = $results[0]['id'];
			$last  = $results[ count( $results ) - 1 ]['id'];
			self::page_links(
				$selected,
				( $before ? $more : $after > 0 ) ? array( 'before_snapshot' => $first ) : array(),
				( $before || $more ) ? array( 'after_snapshot' => $last ) : array()
			);
		}
		if ( $can_restore ) {
			echo '<p><a class="button" href="' . esc_url(
				self::url(
					array(
						'job'             => $selected,
						'restore_preview' => '1',
					)
				)
			) . '">' . esc_html__( 'Preview restoration', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}

	/**
	 * What a job changes, from its first snapshot: "Tax category: Standard rate", "Regular price", or
	 * for a restoration "Restore (Regular price)". A price is not repeated, as it can differ by product.
	 */
	private static function change( string $type, mixed $field, mixed $raw ): string {
		$value = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$value = is_array( $value ) && is_string( $field ) ? ( $value[ $field ] ?? null ) : null;
		$named = 'restore' !== $type && is_string( $value );
		$text  = match ( $field ) {
			'category' => $named
				/* translators: %s: tax category set by the job. */
				? sprintf( __( 'Tax category: %s', 'tystudio-japanese-tax-and-store-records' ), self::display( 'category', $value ) )
				: __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ),
			'txn_type' => $named
				/* translators: %s: transaction type set by the job. */
				? sprintf( __( 'Transaction type: %s', 'tystudio-japanese-tax-and-store-records' ), self::display( 'txn_type', $value ) )
				: __( 'Transaction type', 'tystudio-japanese-tax-and-store-records' ),
			'regular_price' => __( 'Regular price', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Product change', 'tystudio-japanese-tax-and-store-records' ),
		};
		/* translators: %s: the changed field, for example "Regular price". */
		return 'restore' === $type ? sprintf( __( 'Restore (%s)', 'tystudio-japanese-tax-and-store-records' ), $text ) : $text;
	}

	private static function query_id( string $key ): int {
		$value = Request::token( $key, Request::QUERY );
		$id    = (int) $value;
		return $id > 0 && (string) $id === $value ? $id : 0;
	}

	private static function page_links( int $id, array $previous, array $next ): void {
		if ( $previous ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'job' => $id ) + $previous ) ) . '">' . esc_html__( 'Previous page', 'tystudio-japanese-tax-and-store-records' ) . '</a> ';
		}
		if ( $next ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'job' => $id ) + $next ) ) . '">' . esc_html__( 'Next page', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		}
	}

	private static function restore( int $selected ): void {
		$restore = ProductJobsPage::restorePreview( $selected );
		$count   = count( $restore['rows'] );
		$pages   = max( 1, (int) ceil( $count / self::HISTORY_PAGE_SIZE ) );
		$page    = min( $pages, max( 1, self::query_id( 'restore_page' ) ) );
		echo '<h3>' . esc_html__( 'Restore preview', 'tystudio-japanese-tax-and-store-records' ) . '</h3>';
		/* translators: 1: authorized products in the full restore plan, 2: applied changes in the source job. */
		echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d products are eligible.', 'tystudio-japanese-tax-and-store-records' ), $count, $count + $restore['excluded'] ) ) . '</p>';
		if ( $pages > 1 ) {
			/* translators: 1: current preview page, 2: number of preview pages. */
			echo '<p>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'tystudio-japanese-tax-and-store-records' ), $page, $pages ) ) . '</p>';
		}
		self::headers( array( __( 'Product', 'tystudio-japanese-tax-and-store-records' ), __( 'After change', 'tystudio-japanese-tax-and-store-records' ), __( 'Restore to', 'tystudio-japanese-tax-and-store-records' ) ) );
		foreach ( array_slice( $restore['rows'], ( $page - 1 ) * self::HISTORY_PAGE_SIZE, self::HISTORY_PAGE_SIZE ) as $row ) {
			$field  = $row['field'];
			$source = json_decode( $row['new_value'], true );
			$target = json_decode( $row['old_value'], true );
			echo '<tr><th scope="row">#' . esc_html( $row['object_id'] ) . '</th><td>' . esc_html( self::display( $field, $source[ $field ] ?? null ) ) . '</td><td>'
				. esc_html( self::display( $field, $target[ $field ] ?? null ) ) . '</td></tr>';
		}
		echo '</tbody></table><p>' . esc_html__( 'Products edited since this change are skipped during restoration.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		self::page_links(
			$selected,
			$page > 1 ? array(
				'restore_preview' => '1',
				'restore_page'    => $page - 1,
			) : array(),
			$page < $pages ? array(
				'restore_preview' => '1',
				'restore_page'    => $page + 1,
			) : array()
		);
		if ( $restore['excluded'] ) {
			echo '<p>' . esc_html__( 'Unavailable or excluded', 'tystudio-japanese-tax-and-store-records' ) . ' ' . (int) $restore['excluded'] . '</p>'; }
		if ( $count ) {
			self::confirm_form( array( 'job' => $selected ), $restore['digest'], $count, true ); }
	}

	public static function error( string $code ): string {
		return match ( $code ) {
			'permission' => __( 'Reopen this screen and try again.', 'tystudio-japanese-tax-and-store-records' ),
			'input' => __( 'Check the product IDs and the proposed value.', 'tystudio-japanese-tax-and-store-records' ),
			'slug' => __( 'Enter the product category or tag slug exactly as stored, or choose it from the suggestions of the field. A category or tag name cannot be used here.', 'tystudio-japanese-tax-and-store-records' ),
			'value' => __( 'Enter the amount, percentage or formula without < and without a percent sign (%). Enter a percentage as a number only, for example -10.', 'tystudio-japanese-tax-and-store-records' ),
			'preset_name' => __( 'Enter a filter name in up to 60 characters. It cannot contain < or a percent sign (%) directly followed by two characters from 0-9 and A-F, such as EC.', 'tystudio-japanese-tax-and-store-records' ),
			'date' => __( 'Enter a future date and time in Japan.', 'tystudio-japanese-tax-and-store-records' ),
			'until' => __( 'Enter an automatic restore time that is in the future and after the scheduled run time.', 'tystudio-japanese-tax-and-store-records' ),
			'ids' => __( 'Enter product or variation IDs as whole numbers from 1, separated by commas or spaces.', 'tystudio-japanese-tax-and-store-records' ),
			'empty' => __( 'Enter product or variation IDs, or choose a catalog filter.', 'tystudio-japanese-tax-and-store-records' ),
			'range' => __( 'Enter the regular price range in whole yen, with the minimum not above the maximum.', 'tystudio-japanese-tax-and-store-records' ),
			'fixed' => __( 'Enter the new regular price as a whole number of yen, for example 1980.', 'tystudio-japanese-tax-and-store-records' ),
			'delta' => __( 'Enter the yen to add or subtract as a whole number, for example 100 or -100.', 'tystudio-japanese-tax-and-store-records' ),
			'percent' => __( 'Enter the percentage as a number, for example -10 for a 10 percent discount.', 'tystudio-japanese-tax-and-store-records' ),
			'expression' => __( 'Check the formula, for example round(price * 0.9).', 'tystudio-japanese-tax-and-store-records' ),
			'changed' => __( 'The selection or product data changed. Preview again before confirming.', 'tystudio-japanese-tax-and-store-records' ),
			'job' => __( 'This job has no accessible changes to restore.', 'tystudio-japanese-tax-and-store-records' ),
			'storage' => __( 'Product changes need the standard WordPress database connection and InnoDB tables, and cannot run with an external object cache. You can still preview.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'The operation could not be completed. Check the job history before retrying.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}
}
