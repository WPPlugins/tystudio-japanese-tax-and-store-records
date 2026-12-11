<?php
/** Find and preview numeric substitutions in explicitly selected editorial sources. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Price\PriceFormula;
use TYStudio\TaxJP\Search\ContentCatalog;
use TYStudio\TaxJP\Search\ContentTarget;
use TYStudio\TaxJP\Search\StoredText;
use TYStudio\TaxJP\Search\YenText;
use TYStudio\TaxJP\Snapshot\JobStore;
use TYStudio\TaxJP\Snapshot\PinnedWpdb;
use TYStudio\TaxJP\Http\Request;

use function TYStudio\TaxJP\tytj_scheduler;

final class SearchPage {
	public const SLUG = 'tytj-content-prices';

	public static function register(): void {
		$title = __( 'Published prices', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce', self::SLUG, array( self::class, 'screen' ) );
	}

	private static function sources(): array {
		return array(
			'post_content' => __( 'Published post or page content', 'tystudio-japanese-tax-and-store-records' ),
			'post_excerpt' => __( 'Published excerpts', 'tystudio-japanese-tax-and-store-records' ),
			'post_meta'    => __( 'Editorial price metadata (display_price, price_text)', 'tystudio-japanese-tax-and-store-records' ),
			'site_option'  => __( 'Site tagline and editorial widget text', 'tystudio-japanese-tax-and-store-records' ),
			'images'       => __( 'Image candidates from filenames and alternative text', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function integer( mixed $value, bool $zero = false ): int {
		if ( ! is_string( $value ) || (string) (int) $value !== $value || (int) $value < ( $zero ? 0 : 1 ) ) {
			throw new DomainException( 'input' );
		}
		return (int) $value;
	}

	private static function site( int $id, callable $operation ): mixed {
		$current = get_current_blog_id();
		if ( $id !== $current ) {
			$target = is_multisite() ? get_site( $id ) : null;
			if ( ! $target || (int) get_current_network_id() !== (int) $target->network_id || $target->deleted || $target->spam || $target->archived
				|| ( ! is_super_admin() && ! is_user_member_of_blog( get_current_user_id(), $id ) ) ) {
				throw new DomainException( 'permission' );
			}
			switch_to_blog( $id );
		}
		try {
			if ( ! ContentCatalog::allowed( get_current_user_id() ) ) {
				throw new DomainException( 'permission' );
			}
			if ( $id !== $current && ! isset( get_site_option( 'active_sitewide_plugins', array() )['tystudio-japanese-tax-and-store-records/tystudio-japanese-tax-and-store-records.php'] )
				&& ! in_array( 'tystudio-japanese-tax-and-store-records/tystudio-japanese-tax-and-store-records.php', (array) get_option( 'active_plugins', array() ), true ) ) {
				throw new DomainException( 'permission' );
			}
			return $operation();
		} finally {
			if ( $id !== $current ) {
				restore_current_blog();
			}
		}
	}

	private static function sites( mixed $value ): array {
		if ( ! is_string( $value ) ) {
			throw new DomainException( 'input' );
		}
		$values = preg_split( '/[\s,、]+/u', trim( $value ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $values ) {
			throw new DomainException( 'input' );
		}
		$ids = array();
		foreach ( $values as $raw ) {
			$ids[ self::integer( $raw ) ] = true;
		}
		return array_keys( $ids );
	}

	private static function hidden( string $name, string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	private static function input( array $values, string $field, string $fallback = '' ): string {
		$value = $values[ $field ] ?? $fallback;
		if ( ! is_string( $value ) ) {
			throw new DomainException( 'input' );
		}
		return $value;
	}

	/** The search and history fields of the screen's address. Unlisted query fields are never read. */
	private static function query(): array {
		$in = Request::fields(
			array(
				'search'   => Request::TOKEN,
				'field'    => Request::KEY,
				'mode'     => Request::KEY,
				'formula'  => array( Request::TEXT, 256 ),
				'from'     => Request::TOKEN,
				'to'       => Request::TOKEN,
				'category' => Request::TOKEN,
				'sites'    => Request::TOKEN,
				'after'    => Request::TOKEN,
				'record'   => Request::TOKEN,
				'offset'   => Request::TOKEN,
				'undo'     => Request::TOKEN,
			),
			Request::QUERY
		);
		return self::pattern( $in, Request::QUERY );
	}

	/** The fields of the published-price forms. Each handler checks every format. */
	private static function posted(): array {
		$in = Request::fields(
			array(
				'action'   => Request::KEY,
				'site'     => Request::TOKEN,
				'field'    => Request::KEY,
				'category' => Request::TOKEN,
				'from'     => Request::TOKEN,
				'to'       => Request::TOKEN,
				'record'   => Request::TOKEN,
				'after'    => Request::TOKEN,
				'mode'     => Request::KEY,
				'request'  => Request::TOKEN,
				'job'      => Request::TOKEN,
				'digest'   => Request::TOKEN,
			)
		);
		$in = self::pattern( $in, Request::POST );
		foreach ( array( 'pick', 'basis', 'amount', 'tax' ) as $key ) {
			if ( Request::has( $key ) ) {
				$values = Request::strings( $key, 4000, 'tax' === $key ? Request::KEY : Request::TOKEN );
				if ( null === $values ) {
					throw new DomainException( 'input' );
				}
				$in[ $key ] = $values;
			}
		}
		return $in;
	}

	/**
	 * Adds the search pattern to the fields read. It is read unchanged because sanitizing would remove
	 * "<" and "%" followed by two hexadecimal digits from a regular expression. YenText accepts it only
	 * within its search syntax before any use, and it is escaped wherever it is shown.
	 */
	private static function pattern( ?array $in, string $source ): array {
		if ( null === $in ) {
			throw new DomainException( 'input' );
		}
		if ( Request::has( 'q', $source ) ) {
			$query = Request::pattern( 'q', $source );
			if ( null === $query ) {
				throw new DomainException( 'input' );
			}
			$in['q'] = $query;
		}
		return $in;
	}

	/**
	 * The search fields the form shows again, each only when it has the form its field accepts. The
	 * pattern is shown only when YenText accepts it.
	 */
	private static function shown( array $input ): array {
		$shown = array();
		foreach ( $input as $key => $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$valid = match ( $key ) {
				'field' => isset( self::sources()[ $value ] ),
				'mode' => in_array( $value, array( 'literal', 'regex' ), true ),
				'q' => self::accepted( (string) ( $input['mode'] ?? 'literal' ), $value ),
				'formula' => PriceFormula::wellFormed( $value ),
				'from', 'to' => 1 === preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value ),
				'category' => 1 === preg_match( '/\A[1-9][0-9]{0,19}\z/', $value ),
				'sites' => 1 === preg_match( '/\A[0-9\s,、]{1,1024}\z/u', $value ),
				default => false,
			};
			if ( $valid ) {
				$shown[ $key ] = $value;
			}
		}
		return $shown;
	}

	private static function accepted( string $mode, string $query ): bool {
		try {
			new YenText( $mode, $query );
			return true;
		} catch ( DomainException $error ) {
			return false;
		}
	}

	private static function url( array $params ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $params, admin_url( 'admin.php' ) );
	}

	public static function screen(): void {
		if ( ! ContentCatalog::allowed( get_current_user_id() ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Published prices', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		try {
			if ( Request::posted() && 'tytj_content_plan' === Request::key( 'action' ) ) {
				self::submit();
				echo '</div>';
				return;
			}
			$input = self::query();
			self::form( self::shown( $input ) );
			if ( isset( $input['search'] ) ) {
				self::results( $input );
			}
			try {
				self::history( $input );
			} catch ( RuntimeException $error ) {
				echo '<p role="alert">' . esc_html__( 'The saved price history could not be read. Reload the page to try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
		} catch ( DomainException | RuntimeException $error ) {
			self::error();
		}
		echo '</div>';
	}

	private static function form( array $input ): void {
		echo '<p>' . esc_html__( 'Search visible yen amounts. Text inside tags, scripts and shortcode instructions is skipped. Unknown tax labels require your review.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		self::hidden( 'page', self::SLUG );
		self::hidden( 'search', '1' );
		echo '<label>' . esc_html__( 'Search source', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="field">';
		foreach ( self::sources() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( self::input( $input, 'field', 'post_content' ), $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'Match the price notation', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="q" maxlength="160" value="' . esc_attr( self::input( $input, 'q' ) ) . '"></label> ';
		echo '<label><input type="checkbox" name="mode" value="regex"' . checked( self::input( $input, 'mode' ), 'regex', false ) . '> ' . esc_html__( 'Regular expression', 'tystudio-japanese-tax-and-store-records' ) . '</label><p>';
		echo '<label>' . esc_html__( 'Price formula for suggestions (optional)', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="formula" maxlength="256" value="' . esc_attr( self::input( $input, 'formula' ) ) . '"></label> ';
		echo esc_html__( 'For example, price * 1.1. Suggestions use whole yen rounded half up. Review and select each amount.', 'tystudio-japanese-tax-and-store-records' ) . '</p><p>';
		foreach ( array(
			'from'     => __( 'Published from (Japan time)', 'tystudio-japanese-tax-and-store-records' ),
			'to'       => __( 'Published through (Japan time)', 'tystudio-japanese-tax-and-store-records' ),
			'category' => __( 'Category ID', 'tystudio-japanese-tax-and-store-records' ),
		) as $key => $label ) {
			echo '<label>' . esc_html( $label ) . ' <input name="' . esc_attr( $key ) . '" type="' . ( 'category' === $key ? 'number' : 'date' ) . '" value="' . esc_attr( self::input( $input, $key ) ) . '"></label> ';
		}
		echo '</p>';
		if ( is_multisite() ) {
			echo '<label>' . esc_html__( 'Selected site IDs (comma-separated)', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="sites" required value="' . esc_attr( self::input( $input, 'sites', (string) get_current_blog_id() ) ) . '"></label> ';
		}
		echo '<button class="button">' . esc_html__( 'Find published prices', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	private static function results( array $input ): void {
		$field    = self::input( $input, 'field', 'post_content' );
		$mode     = self::input( $input, 'mode', 'literal' );
		$query    = self::input( $input, 'q' );
		$search   = new YenText( $mode, $query );
		$formula  = self::input( $input, 'formula' );
		if ( '' !== $formula && ! PriceFormula::wellFormed( $formula ) ) {
			throw new DomainException( 'input' );
		}
		foreach ( array( 'from', 'to' ) as $day ) {
			if ( '' !== self::input( $input, $day ) && ! preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', self::input( $input, $day ) ) ) {
				throw new DomainException( 'input' );
			}
		}
		$sites    = self::sites( self::input( $input, 'sites', (string) get_current_blog_id() ) );
		$after    = self::integer( self::input( $input, 'after', '0' ), true );
		$focus    = self::integer( self::input( $input, 'record', '0' ), true );
		$offset   = self::integer( self::input( $input, 'offset', '0' ), true );
		$category = self::input( $input, 'category' );
		$category = '' === $category ? 0 : self::integer( $category );
		$params   = array(
			'search'   => '1',
			'field'    => $field,
			'mode'     => $mode,
			'q'        => $query,
			'formula'  => $formula,
			'from'     => self::input( $input, 'from' ),
			'to'       => self::input( $input, 'to' ),
			'category' => 0 === $category ? '' : $category,
		);
		foreach ( $sites as $site ) {
			list( $rows, $more, $cursor ) = self::listing( $site, $params, $focus, $after, $category );
			if ( is_multisite() ) {
				/* translators: %d is the WordPress site ID. */
				echo '<h2>' . esc_html( sprintf( __( 'Site %d', 'tystudio-japanese-tax-and-store-records' ), $site ) ) . '</h2>';
			}
			if ( $more && ! $focus ) {
				echo '<p><a href="' . esc_url(
					self::url(
						$params + array(
							'sites' => $site,
							'after' => $cursor,
						)
					)
				) . '">' . esc_html__( 'Next source page', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
			if ( 'images' === $field ) {
				foreach ( $rows as $row ) {
					echo '<p>#' . esc_html( (string) $row['id'] ) . ' ' . esc_html( $row['file'] ) . ' — ' . esc_html( $row['alt'] ) . '</p>'; }
				if ( ! $rows ) {
					echo '<p>' . esc_html__( 'No image candidates on this page.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
				continue;
			}
			echo '<form method="post" action="' . esc_url( self::url( array() ) ) . '">';
			self::hidden( 'action', 'tytj_content_plan' );
			self::hidden( 'mode', $mode );
			self::hidden( 'q', $query );
			wp_nonce_field( 'tytj_content_plan|' . get_current_blog_id(), '_wpnonce', false );
			$count = 0;
			foreach ( $rows as $row ) {
				echo '<h3>' . esc_html( $row['title'] ) . ' #' . esc_html( (string) $row['id'] ) . '</h3>';
				try {
					if ( null === $row['raw'] ) {
						throw new DomainException( 'size' ); }
					$hits = ( new StoredText( $row['raw'], $search, $row['key'] ) )->matches();
				} catch ( DomainException $error ) {
					if ( 'query' === $error->getMessage() ) {
						throw $error; }
					echo '<p>' . esc_html__( 'Skipped: unsupported structure or field size.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
					continue;
				}
				/* translators: %d is the matching price count in this field. */
				echo '<p>' . esc_html( sprintf( __( 'Matching prices: %d', 'tystudio-japanese-tax-and-store-records' ), count( $hits ) ) ) . '</p>';
				$prefix = $site . ':' . $field . ':' . $row['id'];
				self::hidden( 'basis[' . $prefix . ']', self::basis( $row ) );
				$limit = $focus ? 40 : 5;
				foreach ( array_slice( $hits, $offset, $limit, true ) as $i => $hit ) {
					$token = $prefix . ':' . $i;
					echo '<p><label><input type="checkbox" name="pick[]" value="' . esc_attr( $token ) . '"> ' . esc_html( $hit['context'] ) . '</label> ';
					$amount = $hit['amount'];
					if ( '' !== $params['formula'] ) {
						try {
							$amount = (string) PriceFormula::calculate( $params['formula'], (int) $amount, 'half_up', 1 );
						} catch ( DomainException $error ) {
							echo esc_html__( 'This amount could not be recalculated. Enter it manually.', 'tystudio-japanese-tax-and-store-records' ) . ' ';
						}
					}
					echo '<span>' . esc_html( self::tax_label( $hit['tax'] ) ) . '</span> <label>' . esc_html__( 'Replacement amount (JPY)', 'tystudio-japanese-tax-and-store-records' ) . ' <input name="amount[' . esc_attr( $token ) . ']" value="' . esc_attr( $amount ) . '" inputmode="numeric" maxlength="15"></label></p>';
					if ( 'unknown' === $hit['tax'] ) {
						echo '<label>' . esc_html__( 'Review the tax label before selecting this price', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="tax[' . esc_attr( $token ) . ']"><option value=""></option>';
						foreach ( array( 'inclusive', 'exclusive', 'unknown' ) as $label ) {
							echo '<option value="' . esc_attr( $label ) . '">' . esc_html( 'unknown' === $label ? __( 'Keep the tax label unknown', 'tystudio-japanese-tax-and-store-records' ) : self::tax_label( $label ) ) . '</option>';
						}
						echo '</select></label>';
					}
					++$count;
				}
				if ( count( $hits ) > $offset + $limit ) {
					echo '<p><a href="' . esc_url(
						self::url(
							$params + array(
								'sites'  => $site,
								'record' => $row['id'],
								'offset' => $offset + $limit,
							)
						)
					) . '">' . esc_html__( 'More matches in this field', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
				}
			}
			if ( $count ) {
				echo '<button class="button">' . esc_html__( 'Preview selected replacements', 'tystudio-japanese-tax-and-store-records' ) . '</button>'; }
			echo '</form>';
			if ( ! $rows ) {
				echo '<p>' . esc_html__( 'No editable source on this page.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
			if ( $count ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				self::hidden( 'action', 'tytj_content_csv' );
				foreach ( $params + array(
					'site'   => $site,
					'after'  => $after,
					'record' => $focus,
				) as $key => $value ) {
					self::hidden( $key, (string) $value ); }
				wp_nonce_field( 'tytj_content_csv|' . get_current_blog_id() . '|' . $site, '_wpnonce', false );
				echo '<button class="button">' . esc_html__( 'Download these search results as CSV', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
			}
		}
	}

	private static function listing( int $site, array $params, int $focus, int $after, int $category ): array {
		return self::site(
			$site,
			static function () use ( $params, $focus, $after, $category ) {
				global $wpdb;
				$catalog = new ContentCatalog( $wpdb );
				$actor   = get_current_user_id();
				$field   = $params['field'];
				if ( 'images' === $field ) {
					$rows = $catalog->images( $after, 30, $params['from'], $params['to'], $category, $actor );
				} else {
					$rows = $focus ? array_filter( array( $catalog->one( $field, $focus, $actor ) ) ) : $catalog->page( $field, $after, 10, $params['from'], $params['to'], $category, $actor );
				}
				return array( $rows, $catalog->more, $catalog->cursor );
			}
		);
	}

	private static function tax_label( string $tax ): string {
		return match ( $tax ) {
			'inclusive' => __( 'Tax included', 'tystudio-japanese-tax-and-store-records' ), 'exclusive' => __( 'Tax excluded', 'tystudio-japanese-tax-and-store-records' ), default => __( 'Tax label unknown', 'tystudio-japanese-tax-and-store-records' ) };
	}

	public static function csv(): void {
		if ( ! Request::posted() || ! ContentCatalog::allowed( get_current_user_id() ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
			return; }
		// Stage the CSV before sending headers so an invalid query cannot produce a partial download.
		$file = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Internal PHP stream, not a WordPress filesystem path.
		if ( false === $file ) {
			wp_die( '', '', array( 'response' => 503 ) );
			return; }
		try {
			$in   = self::posted();
			$site = self::integer( self::input( $in, 'site' ) );
			check_admin_referer( 'tytj_content_csv|' . get_current_blog_id() . '|' . $site );
			$field = self::input( $in, 'field' );
			if ( ! in_array( $field, ContentCatalog::FIELDS, true ) ) {
				throw new DomainException( 'input' ); }
			$category = self::input( $in, 'category' );
			$params   = array(
				'field' => $field,
				'from'  => self::input( $in, 'from' ),
				'to'    => self::input( $in, 'to' ),
			);
			$rows     = self::listing( $site, $params, self::integer( self::input( $in, 'record', '0' ), true ), self::integer( self::input( $in, 'after', '0' ), true ), '' === $category ? 0 : self::integer( $category ) )[0];
			$search   = new YenText( self::input( $in, 'mode', 'literal' ), self::input( $in, 'q' ) );
			fwrite( $file, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for the response stream.
			fputcsv( $file, array( __( 'Source', 'tystudio-japanese-tax-and-store-records' ), __( 'Source ID', 'tystudio-japanese-tax-and-store-records' ), __( 'Title', 'tystudio-japanese-tax-and-store-records' ), __( 'Context', 'tystudio-japanese-tax-and-store-records' ), __( 'Amount (JPY)', 'tystudio-japanese-tax-and-store-records' ), __( 'Tax label', 'tystudio-japanese-tax-and-store-records' ) ), ',', '"', '', "\r\n" );
			foreach ( $rows as $row ) {
				$title = wp_html_excerpt( $row['title'], 240, '…' );
				try {
					$hits = null === $row['raw'] ? array() : ( new StoredText( $row['raw'], $search, $row['key'] ) )->matches();
				} catch ( DomainException $error ) {
					if ( 'query' === $error->getMessage() ) {
						throw $error; }
					continue;
				}
				foreach ( $hits as $hit ) {
					$cells = array( $field, $row['id'], $title, $hit['context'], $hit['amount'], self::tax_label( $hit['tax'] ) );
					foreach ( $cells as &$text ) {
						if ( preg_match( '/\A(?:[\s\p{Z}]*[=+@-]|[\x00-\x1f])/u', (string) $text ) ) {
							$text = "'" . $text; }
					}
					unset( $text );
					fputcsv( $file, $cells, ',', '"', '', "\r\n" );
				}
			}
		} catch ( DomainException | RuntimeException $error ) {
			fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Discard the incomplete response stream.
			wp_die( esc_html__( 'Review the selected site, source, dates and search expression.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 400 ) );
			return;
		}
		rewind( $file );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="tytj-published-prices.csv"' );
		fpassthru( $file );
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the completed response stream.
	}

	private static function basis( array $row ): string {
		return hash( 'sha256', json_encode( array( $row['id'], $row['field'], $row['owner'], $row['author'], $row['type'], $row['key'], $row['raw'] ), JSON_THROW_ON_ERROR ) );
	}

	private static function selections( array $in ): array {
		$mode  = self::input( $in, 'mode', 'literal' );
		$query = self::input( $in, 'q' );
		new YenText( $mode, $query );
		if ( ! is_array( $in['pick'] ?? null ) || ! $in['pick'] || count( $in['pick'] ) > 80 || ! is_array( $in['basis'] ?? null ) || ! is_array( $in['amount'] ?? null ) ) {
			throw new DomainException( 'input' );
		}
		$rows = array();
		foreach ( $in['pick'] as $token ) {
			if ( ! is_string( $token ) || ! preg_match( '/\A([1-9][0-9]*):(post_content|post_excerpt|post_meta|site_option):([1-9][0-9]*):(0|[1-9][0-9]{0,2})\z/', $token, $p ) ) {
				throw new DomainException( 'input' ); }
			$site   = self::integer( $p[1] );
			$id     = self::integer( $p[3] );
			$key    = $site . ':' . $p[2] . ':' . $id;
			$amount = $in['amount'][ $token ] ?? null;
			$basis  = $in['basis'][ $key ] ?? null;
			if ( ! is_string( $amount ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,14})\z/', $amount ) || ! is_string( $basis ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $basis ) ) {
				throw new DomainException( 'input' ); }
			$rows[ $key ]                         ??= array(
				'site'    => $site,
				'field'   => $p[2],
				'id'      => $id,
				'basis'   => $basis,
				'changes' => array(),
			);
			$rows[ $key ]['changes'][ (int) $p[4] ] = $amount;
			if ( isset( $in['tax'][ $token ] ) ) {
				$tax = $in['tax'][ $token ];
				if ( ! in_array( $tax, array( 'inclusive', 'exclusive', 'unknown' ), true ) ) {
					throw new DomainException( 'label' ); }
				$rows[ $key ]['tax'][ (int) $p[4] ] = $tax;
			}
		}
		return array(
			'mode' => $mode,
			'q'    => $query,
			'rows' => $rows,
		);
	}

	private static function prepare( array $selection ): array {
		global $wpdb;
		$catalog = new ContentCatalog( $wpdb );
		$search  = new YenText( $selection['mode'], $selection['q'] );
		$items   = array();
		$lines   = array();
		$bytes   = 0;
		foreach ( $selection['rows'] as $entry ) {
			$row = $catalog->one( $entry['field'], $entry['id'], get_current_user_id() );
			if ( ! $row || null === $row['raw'] || ! hash_equals( $entry['basis'], self::basis( $row ) ) ) {
				throw new DomainException( 'changed' ); }
			$text = new StoredText( $row['raw'], $search, $row['key'] );
			$new  = $text->replace( $entry['changes'] );
			if ( $new === $row['raw'] ) {
				continue; }
			$item   = ContentTarget::item( $row, $new );
			$bytes += strlen( $item['old_value'] ) + strlen( $item['new_value'] );
			if ( $bytes > 1572864 ) {
				throw new DomainException( 'size' ); }
			$items[] = $item;
			foreach ( $entry['changes'] as $i => $value ) {
				$hit = $text->matches()[ $i ];
				$tax = $entry['tax'][ $i ] ?? null;
				if ( 'unknown' === $hit['tax'] ? null === $tax : null !== $tax ) {
					throw new DomainException( 'label' ); }
				$lines[] = array( $row['title'], $hit['context'], $hit['amount'], $value, $tax ?? $hit['tax'] );
			}
		}
		if ( ! $items ) {
			throw new DomainException( 'input' ); }
		return array( $items, $lines );
	}

	private static function key( array $selection, string $uuid ): string {
		return hash( 'sha256', json_encode( array( get_current_blog_id(), get_current_user_id(), $selection, $uuid ), JSON_THROW_ON_ERROR ) );
	}

	public static function submit(): void {
		if ( ! Request::posted() || ! ContentCatalog::allowed( get_current_user_id() ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
			return; }
		try {
			$in     = self::posted();
			$action = self::input( $in, 'action' );
			if ( 'tytj_content_restore' === $action ) {
				self::restore( $in );
				return; }
			$selection = self::selections( $in );
			$sites     = array_unique( array_column( $selection['rows'], 'site' ) );
			// Each confirmation applies to one site, including when a network search shows many sites.
			if ( 1 !== count( $sites ) ) {
				throw new DomainException( 'permission' ); }
			$site = reset( $sites );
			if ( 'tytj_content_plan' === $action ) {
				check_admin_referer( 'tytj_content_plan|' . get_current_blog_id() );
				list( , $lines ) = self::site( $site, static fn() => self::prepare( $selection ) );
				$uuid            = wp_generate_uuid4();
				$key             = self::key( $selection, $uuid );
				echo '<h2>' . esc_html__( 'Confirm published price replacements', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
				foreach ( $lines as list( $title, $context, $old, $new, $tax ) ) {
					echo '<li>' . esc_html( $title . ' — ' . $context . ' (' . Yen::format( (string) $old ) . ' → ' . Yen::format( (string) $new ) . ') ' . self::tax_label( $tax ) ) . '</li>';
				}
				echo '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				self::hidden( 'action', 'tytj_content_apply' );
				self::hidden( 'request', $uuid );
				self::hidden( 'q', $selection['q'] );
				self::hidden( 'mode', $selection['mode'] );
				foreach ( $selection['rows'] as $prefix => $entry ) {
					self::hidden( 'basis[' . $prefix . ']', $entry['basis'] );
					foreach ( $entry['changes'] as $index => $value ) {
						$token = $prefix . ':' . $index;
						self::hidden( 'pick[]', $token );
						self::hidden( 'amount[' . $token . ']', $value );
						if ( isset( $entry['tax'][ $index ] ) ) {
							self::hidden( 'tax[' . $token . ']', $entry['tax'][ $index ] ); }
					}
				}
				wp_nonce_field( 'tytj_content_apply|' . $key, '_wpnonce', false );
				echo '<button>' . esc_html__( 'Apply confirmed replacements', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
				return;
			}
			$uuid = self::input( $in, 'request' );
			if ( 'tytj_content_apply' !== $action || ! wp_is_uuid( $uuid, 4 ) ) {
				throw new DomainException( 'permission' ); }
			$key = self::key( $selection, $uuid );
			check_admin_referer( 'tytj_content_apply|' . $key );
			self::site(
				$site,
				static function () use ( $selection, $key ) {
					global $wpdb;
					$clock = new Clock();
					$actor = get_current_user_id();
					if ( ! ( new JobStore( $wpdb, $clock ) )->confirmedJob( $key, 'content_replace', $actor ) ) {
						list( $items ) = self::prepare( $selection );
						tytj_scheduler()->schedule( 'content_replace', $items, $actor, $clock->now(), $key );
					}
				}
			);
			wp_safe_redirect( self::url( array( 'sites' => $site ) ), 303 );
			exit;
		} catch ( DomainException | RuntimeException | \InvalidArgumentException $error ) {
			$message = match ( $error->getMessage() ) {
				'size' => __( 'The selected fields are too large for one confirmation. Select fewer or smaller fields.', 'tystudio-japanese-tax-and-store-records' ),
				'label' => __( 'Review each selected price whose tax label is unknown.', 'tystudio-japanese-tax-and-store-records' ),
				default => __( 'The published price operation could not be confirmed. Refresh the source and review your selections.', 'tystudio-japanese-tax-and-store-records' ),
			};
			wp_die(
				esc_html( $message ),
				'',
				array(
					'response'  => 'permission' === $error->getMessage() ? 403 : 409,
					'back_link' => true,
				)
			);
		}
	}

	private static function history( array $in ): void {
		foreach ( self::sites( self::input( $in, 'sites', (string) get_current_blog_id() ) ) as $site ) {
			if ( self::site( $site, array( ContentTarget::class, 'cacheWaiting' ) ) ) {
				/* translators: %d is the WordPress site ID. */
				echo '<p role="status">' . esc_html( sprintf( __( 'Site %d has saved edits awaiting a page-cache refresh. The background worker will retry.', 'tystudio-japanese-tax-and-store-records' ), $site ) ) . '</p>';
			}
			$jobs = self::site(
				$site,
				static function () {
					global $wpdb;
					\TYStudio\TaxJP\Install\Schema::ensure();
					$table = $wpdb->prefix . 'tytj_jobs';
					$jobs  = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT id,type,status,done,failed FROM %i WHERE (type='content_replace' OR
					(type='restore' AND source_job_id IN (SELECT id FROM %i WHERE type='content_replace'))) AND (user_id=%d OR %d=1) ORDER BY id DESC LIMIT 20",
							$table,
							$table,
							get_current_user_id(),
							(int) current_user_can( 'manage_options' )
						),
						ARRAY_A
					);
					PinnedWpdb::requireSuccessfulRead( $wpdb );
					return $jobs;
				}
			);
			if ( ! $jobs ) {
				continue; }
			if ( is_multisite() ) {
				/* translators: %d is the WordPress site ID. */
				$heading = sprintf( __( 'Published price history for site %d', 'tystudio-japanese-tax-and-store-records' ), $site );
			} else {
				$heading = __( 'Published price history', 'tystudio-japanese-tax-and-store-records' );
			}
			echo '<h2>' . esc_html( $heading ) . '</h2><ul>';
			foreach ( $jobs as $job ) {
				/* translators: 1: job ID, 2: applied field count, 3: skipped or failed field count. */
				echo '<li>' . esc_html( sprintf( __( 'Job %1$d · applied %2$d · skipped or failed %3$d', 'tystudio-japanese-tax-and-store-records' ), $job['id'], $job['done'], $job['failed'] ) );
				$status = match ( $job['status'] ) {
					'scheduled' => __( 'Queued', 'tystudio-japanese-tax-and-store-records' ), 'running' => __( 'Processing', 'tystudio-japanese-tax-and-store-records' ),
					'completed' => __( 'Completed', 'tystudio-japanese-tax-and-store-records' ), 'failed' => __( 'Finished with errors', 'tystudio-japanese-tax-and-store-records' ),
					'cancelled' => __( 'Cancelled', 'tystudio-japanese-tax-and-store-records' ), default => __( 'Unavailable or excluded', 'tystudio-japanese-tax-and-store-records' ),
				};
				echo ' · ' . esc_html( $status );
				if ( 'content_replace' === $job['type'] && $job['done'] && in_array( $job['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
					echo ' <a href="' . esc_url(
						self::url(
							array(
								'sites' => $site,
								'undo'  => $job['id'],
							)
						)
					) . '">' . esc_html__( 'Preview restoration', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul>';
			if ( isset( $in['undo'] ) ) {
				$id   = self::integer( self::input( $in, 'undo' ) );
				$rows = self::site( $site, static fn() => self::inverse( $id ) );
				if ( ! $rows ) {
					echo '<p>' . esc_html__( 'No unchanged fields are available to restore.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
					continue; }
				$uuid   = wp_generate_uuid4();
				$digest = self::key( array( 'restore', $site, $id, $rows ), $uuid );
				/* translators: %d is the number of unchanged fields available to restore. */
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>' . esc_html( sprintf( __( 'Restore %d fields whose published values still match this job.', 'tystudio-japanese-tax-and-store-records' ), count( $rows ) ) ) . '</p>';
				foreach ( array(
					'action'  => 'tytj_content_restore',
					'site'    => $site,
					'job'     => $id,
					'request' => $uuid,
					'digest'  => $digest,
				) as $k => $v ) {
					self::hidden( $k, (string) $v ); }
				wp_nonce_field( 'tytj_content_restore|' . $digest . '|' . $site . '|' . $id, '_wpnonce', false );
				echo '<button>' . esc_html__( 'Restore confirmed fields', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
			}
		}
	}

	private static function inverse( int $id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'tytj_jobs';
		$job   = $wpdb->get_row( $wpdb->prepare( "SELECT user_id FROM %i WHERE id=%d AND type='content_replace' AND status IN ('completed','failed','cancelled')", $table, $id ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		if ( ! $job || ( get_current_user_id() !== (int) $job['user_id'] && ! current_user_can( 'manage_options' ) ) ) {
			throw new DomainException( 'permission' ); }
		$catalog   = new ContentCatalog( $wpdb );
		$approved  = array();
		$snapshots = $wpdb->get_results( $wpdb->prepare( "SELECT id,field,object_id,new_value FROM %i WHERE job_id=%d AND object_type=%s AND status='applied' ORDER BY id", $wpdb->prefix . 'tytj_snapshots', $id, ContentTarget::TYPE ), ARRAY_A );
		PinnedWpdb::requireSuccessfulRead( $wpdb );
		foreach ( $snapshots as $snapshot ) {
			$row = $catalog->one( $snapshot['field'], (int) $snapshot['object_id'], get_current_user_id() );
			if ( $row && is_string( $row['raw'] ) && ContentTarget::item( $row, $row['raw'] )['old_value'] === $snapshot['new_value'] ) {
				$approved[] = (int) $snapshot['id'];
			}
		}
		return $approved;
	}

	private static function restore( array $in ): void {
		$site   = self::integer( self::input( $in, 'site' ) );
		$id     = self::integer( self::input( $in, 'job' ) );
		$uuid   = self::input( $in, 'request' );
		$digest = self::input( $in, 'digest' );
		if ( ! wp_is_uuid( $uuid, 4 ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $digest ) ) {
			throw new DomainException( 'permission' ); }
		check_admin_referer( 'tytj_content_restore|' . $digest . '|' . $site . '|' . $id );
		$existing = self::site(
			$site,
			static function () use ( $digest, $id ) {
				global $wpdb;
				return ( new JobStore( $wpdb, new Clock() ) )->confirmedJob( $digest, 'restore', get_current_user_id(), $id );
			}
		);
		if ( ! $existing ) {
			$rows = self::site( $site, static fn() => self::inverse( $id ) );
			if ( ! $rows || ! hash_equals( $digest, self::key( array( 'restore', $site, $id, $rows ), $uuid ) ) ) {
				throw new DomainException( 'changed' ); }
			self::site( $site, static fn() => tytj_scheduler()->restore( $id, get_current_user_id(), ( new Clock() )->now(), $digest, $rows ) );
		}
		wp_safe_redirect( self::url( array( 'sites' => $site ) ), 303 );
		exit;
	}

	private static function error(): void {
		echo '<p role="alert">' . esc_html__( 'Review the selected site, source, dates and search expression.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
	}
}
