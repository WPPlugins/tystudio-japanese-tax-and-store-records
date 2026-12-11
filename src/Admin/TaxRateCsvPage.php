<?php
/** Compare WooCommerce tax settings and a local CSV without saving the upload. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DomainException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\TaxRateTable;
use TYStudio\TaxJP\Adapters\WooCommerce\TaxRateImport;
use TYStudio\TaxJP\Audit\TaxRateCsv;
use TYStudio\TaxJP\Audit\TaxRateCsvPlan;
use TYStudio\TaxJP\Http\Request;

final class TaxRateCsvPage {
	private const SLUG = 'tytj-tax-rate-csv';
	private const CAP  = 'manage_woocommerce';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_tytj_rate_csv_export', array( self::class, 'export' ) );
	}

	public static function menu(): void {
		$title = __( 'Tax rates CSV', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, self::CAP, self::SLUG, array( self::class, 'screen' ) );
	}

	private static function authorized( string $operation = '' ): bool {
		if ( ! current_user_can( self::CAP ) || ( '' !== $operation && ! Request::verify( 'tytj_rate_csv_' . $operation . '_' . get_current_blog_id() ) ) ) {
			wp_die( esc_html__( 'You do not have permission, or this page has expired. Reopen the screen and try again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return false;
		}
		return true;
	}

	private static function chosen( array $classes ): string {
		// A tax class slug is percent-encoded for Japanese names. It is accepted only as a registered class.
		$slug = Request::slug( 'rate_class' );
		if ( null === $slug || ! array_key_exists( $slug, $classes ) ) {
			throw new DomainException( 'class' ); }
		return $slug;
	}

	private static function uploaded(): string {
		$csv = Request::upload( 'rate_file', TaxRateCsv::MAX_BYTES );
		if ( null === $csv ) {
			throw new DomainException( 'upload' ); }
		return $csv;
	}

	private static function message( DomainException $error ): string {
		$message = match ( $error->getMessage() ) {
			'header' => __( 'Use all ten WooCommerce export columns in their original order.', 'tystudio-japanese-tax-and-store-records' ),
			'limit' => __( 'The selection exceeds the limit of 1 MB, 1,000 rates or 5,000 stored rate/location records.', 'tystudio-japanese-tax-and-store-records' ),
			'class' => __( 'Select a registered tax class and use that class throughout the CSV. Leave standard rates blank in the file.', 'tystudio-japanese-tax-and-store-records' ),
			'upload' => __( 'Choose a local CSV file to compare.', 'tystudio-japanese-tax-and-store-records' ),
			'stale' => __( 'The approved preview is no longer available. Compare the CSV again before adding rates.', 'tystudio-japanese-tax-and-store-records' ),
			'stale_undo' => __( 'The rows eligible for removal changed. Review this import again in the import history.', 'tystudio-japanese-tax-and-store-records' ),
			'engine' => __( 'This database cannot apply and undo tax rates in one transaction. You can still compare or export rates.', 'tystudio-japanese-tax-and-store-records' ),
			'country' => __( 'Use a two-letter country code, an asterisk or an empty country.', 'tystudio-japanese-tax-and-store-records' ),
			'rate' => __( 'Enter an unsigned percentage with up to three integer digits and four decimal places.', 'tystudio-japanese-tax-and-store-records' ),
			'priority' => __( 'Enter a nonnegative whole priority that fits the WooCommerce database.', 'tystudio-japanese-tax-and-store-records' ),
			'flag' => __( 'Compound and shipping must each contain 0 or 1.', 'tystudio-japanese-tax-and-store-records' ),
			'location' => __( 'Review the postcode and city lists. Separate supported locations with semicolons.', 'tystudio-japanese-tax-and-store-records' ),
			'cell' => __( 'A cell contains text that cannot be imported. Remove control characters, a leading =, +, @ or - (also full-width), any <, a percent sign (%) directly followed by two characters from 0-9 and A-F such as EC, and spaces at either end or in a row. State code and Tax name can have up to 200 characters.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Check the ten CSV fields, quoting and UTF-8 text on a single line per rate.', 'tystudio-japanese-tax-and-store-records' ),
		};
		if ( $error->getCode() > 0 ) {
			/* translators: %d: row number including the header. */
			return sprintf( __( 'Row %d.', 'tystudio-japanese-tax-and-store-records' ), $error->getCode() ) . ' ' . $message;
		}
		return $message;
	}

	/** Column labels of the WooCommerce tax rate table, in the order of TaxRateCsv::HEADERS. The context keeps them apart from the same words elsewhere. */
	private static function localized_headers(): array {
		return array(
			_x( 'Country code', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'State code', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Postcode / ZIP', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'City', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Rate %', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Tax name', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Priority', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Compound', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Shipping', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
			_x( 'Tax class', 'tax rate column', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	/**
	 * The header row of a tax rate CSV that WooCommerce exports from its own tax settings in the site
	 * language. Each translation repeats the label WooCommerce shows for that column, so the file is
	 * recognized. The labels are compared with the uploaded header and are not displayed.
	 */
	private static function woocommerce_headers(): array {
		return array(
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Country code', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'State code', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Postcode / ZIP', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'City', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Rate %', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Tax name', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Priority', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Compound', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Shipping', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
			/* translators: Use the label WooCommerce shows for this tax rate column in your language. */
			_x( 'Tax class', 'column of a tax rate CSV exported by WooCommerce', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	public static function screen(): void {
		$compare   = Request::submitted();
		$operation = $compare ? 'compare' : '';
		$intent    = Request::key( 'rate_operation' );
		$token     = Request::key( 'rate_token' );
		$digest    = Request::key( 'rate_digest' );
		if ( 'apply' === $intent ) {
			$operation = 'apply_' . $token . '_' . $digest; }
		if ( 'preview_undo' === $intent ) {
			$operation = 'preview_undo_' . $token; }
		if ( 'undo' === $intent ) {
			$operation = 'undo_' . $token . '_' . $digest; }
		if ( ! self::authorized( $operation ) ) {
			return; }
		try {
			$classes = TaxRateTable::classes();
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The complete tax rate table could not be read. Check the store database and try again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Tax rates CSV', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Compare a local CSV with one WooCommerce tax class. Review each proposed addition before saving. Existing rates are preserved.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$slug         = '';
		$report       = null;
		$preview      = null;
		$undo_preview = null;
		if ( $compare ) {
			try {
				if ( 'preview_undo' === $intent ) {
					$undo_preview = TaxRateImport::previewUndo( $token );
				} elseif ( 'undo' === $intent ) {
					$undo = TaxRateImport::undo( $token, get_current_user_id(), $digest );
					echo '<p role="status">' . esc_html( self::undo_message( $undo ) ) . '</p>';
				} else {
					$slug = self::chosen( $classes );
					if ( 'apply' === $intent ) {
						// Base64 written by this screen. It is decoded strictly and the CSV is parsed and validated again.
						$packed = Request::payload( 'rate_data', 4 * (int) ceil( TaxRateCsv::MAX_BYTES / 3 ) );
						$csv    = null === $packed ? false : base64_decode( $packed, true );
						if ( ! is_string( $csv ) ) {
							throw new DomainException( 'limit' ); }
						$file  = TaxRateCsv::parse( $csv, $slug, $classes[ $slug ], self::localized_headers(), array( self::woocommerce_headers() ) );
						$saved = TaxRateImport::apply( $slug, $file, $digest, $token, get_current_user_id() );
						/* translators: %d: number of new WooCommerce tax rates. */
						echo '<p role="status">' . esc_html( sprintf( __( 'Saved import receipt for %d added rates.', 'tystudio-japanese-tax-and-store-records' ), count( $saved['ids'] ) ) ) . '</p>';
					} else {
						$csv     = self::uploaded();
						$file    = TaxRateCsv::parse( $csv, $slug, $classes[ $slug ], self::localized_headers(), array( self::woocommerce_headers() ) );
						$store   = TaxRateTable::rows( $slug, $classes[ $slug ] );
						$report  = TaxRateCsv::compare( $store, $file );
						$preview = array( $slug, $csv, $file, TaxRateCsvPlan::statuses( $store, $file ) );
					}
				}
			} catch ( DomainException $error ) {
				echo '<p role="alert">' . esc_html( self::message( $error ) ) . '</p>';
			} catch ( Throwable $error ) {
				echo '<p role="alert">' . esc_html__( 'Check the import history and try again. A database operation could not be confirmed.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
		}
		if ( is_array( $undo_preview ) ) {
			self::confirm_undo( $token, $undo_preview ); }
		foreach ( array( 'export', 'compare' ) as $action ) {
			$export = 'export' === $action;
			$url    = $export ? admin_url( 'admin-post.php' ) : add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
			echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( $url ) . '">';
			wp_nonce_field( 'tytj_rate_csv_' . $action . '_' . get_current_blog_id() );
			echo '<p><label>' . esc_html__( 'Tax class', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="rate_class">';
			foreach ( $classes as $value => $label ) {
				echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $value, $slug, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label> ';
			if ( $export ) {
				echo '<input type="hidden" name="action" value="tytj_rate_csv_export">';
			} else {
				echo '<label>' . esc_html__( 'Local tax rates CSV', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="file" name="rate_file" accept=".csv,text/csv" required></label> ';
			}
			echo '<button class="button">' . esc_html( $export ? __( 'Export saved rates', 'tystudio-japanese-tax-and-store-records' ) : __( 'Compare CSV', 'tystudio-japanese-tax-and-store-records' ) ) . '</button></p></form>';
		}
		if ( is_array( $report ) ) {
			self::result( $report ); }
		if ( is_array( $preview ) ) {
			self::preview( ...$preview ); }
		try {
			self::history( $classes ); } catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'Import history could not be read.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
			echo '</div>';
	}

	private static function preview( string $slug, string $csv, array $file, array $statuses ): void {
		if ( ! $file ) {
			return; }
		$labels = array(
			'saved'  => __( 'Already saved', 'tystudio-japanese-tax-and-store-records' ),
			'review' => __( 'Needs review; skipped', 'tystudio-japanese-tax-and-store-records' ),
			'add'    => __( 'Ready to add', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<h2>' . esc_html__( 'Proposed additions', 'tystudio-japanese-tax-and-store-records' ) . '</h2><p>' . esc_html__( 'Rows that may share an area and priority are held for review. Only rows marked ready will be added.', 'tystudio-japanese-tax-and-store-records' ) . '</p><ul>';
		foreach ( $statuses as $i => $status ) {
			/* translators: 1: CSV row number, 2: tax label, 3: import decision. */
			echo '<li>' . esc_html( sprintf( __( 'Row %1$d · %2$s · %3$s', 'tystudio-japanese-tax-and-store-records' ), $i + 2, $file[ $i ][5], $labels[ $status ] ) ) . '</li>';
		}
		echo '</ul>';
		if ( ! in_array( 'add', $statuses, true ) ) {
			return; }
		$token  = bin2hex( random_bytes( 16 ) );
		$digest = TaxRateCsvPlan::digest( $slug, $file, $statuses );
		echo '<form method="post">';
		wp_nonce_field( 'tytj_rate_csv_apply_' . $token . '_' . $digest . '_' . get_current_blog_id() );
		echo '<input type="hidden" name="rate_operation" value="apply"><input type="hidden" name="rate_token" value="' . esc_attr( $token ) . '"><input type="hidden" name="rate_digest" value="' . esc_attr( $digest ) . '">';
		echo '<input type="hidden" name="rate_class" value="' . esc_attr( $slug ) . '"><input type="hidden" name="rate_data" value="' . esc_attr( base64_encode( $csv ) ) . '">';
		echo '<button class="button button-primary">' . esc_html__( 'Approve and add ready rows', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	private static function undo_message( array $undo ): string {
		/* translators: 1: removed rate count, 2: edited or missing rate count. */
		return sprintf( __( 'Removed %1$d imported rates. Left %2$d edited or missing rates untouched.', 'tystudio-japanese-tax-and-store-records' ), $undo['removed'], $undo['kept'] );
	}

	private static function confirm_undo( string $receipt, array $plan ): void {
		echo '<h2>' . esc_html__( 'Confirm import undo', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		/* translators: 1: imported rates to remove, 2: edited or missing rates to preserve. */
		echo '<p>' . esc_html( sprintf( __( 'To remove: %1$d. Edited or missing rows to keep: %2$d.', 'tystudio-japanese-tax-and-store-records' ), $plan['remove'], $plan['keep'] ) ) . '</p>';
		echo '<div style="overflow-x:auto"><table class="widefat striped" id="tytj-rate-undo-rows"><caption>' . esc_html__( 'Original imported values and current undo decision', 'tystudio-japanese-tax-and-store-records' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Undo decision', 'tystudio-japanese-tax-and-store-records' ) . '</th><th scope="col">ID</th>';
		foreach ( self::localized_headers() as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ( $plan['rows'] as $item ) {
			echo '<tr><th scope="row">' . esc_html( $item['remove'] ? __( 'Remove', 'tystudio-japanese-tax-and-store-records' ) : __( 'Keep', 'tystudio-japanese-tax-and-store-records' ) ) . '</th><td>' . (int) $item['id'] . '</td>';
			foreach ( $item['row'] as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>'; }
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		if ( ! $plan['remove'] ) {
			return; }
		echo '<form method="post">';
		wp_nonce_field( 'tytj_rate_csv_undo_' . $receipt . '_' . $plan['digest'] . '_' . get_current_blog_id() );
		echo '<input type="hidden" name="rate_operation" value="undo"><input type="hidden" name="rate_token" value="' . esc_attr( $receipt ) . '"><input type="hidden" name="rate_digest" value="' . esc_attr( $plan['digest'] ) . '">';
		echo '<button class="button">' . esc_html__( 'Confirm removal of the listed unchanged rates', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	private static function history( array $classes ): void {
		$before  = absint( Request::token( 'rate_before', Request::QUERY ) );
		$history = TaxRateImport::history( $before );
		if ( ! $history['items'] ) {
			return; }
		echo '<h2>' . esc_html__( 'Import history', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
		foreach ( $history['items'] as $item ) {
			/* translators: 1: date and time in Japan time, 2: tax class, 3: imported rate count. */
			echo '<li>' . esc_html( sprintf( __( '%1$s (Japan time) · %2$s · %3$d added', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $item['created'] ), $classes[ $item['class'] ] ?? $item['class'], $item['total'] ) );
			if ( $item['undo'] ) {
				echo ' ' . esc_html( self::undo_message( $item['undo'] ) );
			} else {
				echo '<form method="post">';
				wp_nonce_field( 'tytj_rate_csv_preview_undo_' . $item['receipt'] . '_' . get_current_blog_id(), '_wpnonce', false );
				echo '<input type="hidden" name="rate_operation" value="preview_undo"><input type="hidden" name="rate_token" value="' . esc_attr( $item['receipt'] ) . '">';
				echo '<button class="button">' . esc_html__( 'Review rows to undo', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( $history['next'] ) {
			echo '<a href="' . esc_url(
				add_query_arg(
					array(
						'page'        => self::SLUG,
						'rate_before' => $history['next'],
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html__( 'Older imports', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		}
	}

	private static function result( array $report ): void {
		$counts = $report['counts'];
		echo '<h2>' . esc_html__( 'Tax rate comparison', 'tystudio-japanese-tax-and-store-records' ) . '</h2><p>';
		/* translators: 1: identical rows, 2: only in store, 3: only in uploaded file. */
		echo esc_html( sprintf( __( 'Matching rows: %1$d. Only in store: %2$d. Only in CSV: %3$d.', 'tystudio-japanese-tax-and-store-records' ), $counts['unchanged'], $counts['store_only'], $counts['file_only'] ) ) . '</p>';
		$labels = array(
			'store' => __( 'Saved settings', 'tystudio-japanese-tax-and-store-records' ),
			'file'  => __( 'Uploaded CSV', 'tystudio-japanese-tax-and-store-records' ),
		);
		if ( $report['repeats'] ) {
			echo '<p>' . esc_html__( 'Review rows with the same area and priority.', 'tystudio-japanese-tax-and-store-records' ) . '</p><ul>';
			foreach ( $report['repeats'] as list( $side, $line, $first ) ) {
				/* translators: 1: source of rows, 2 and 3: repeated row numbers. */
				echo '<li>' . esc_html( sprintf( __( '%1$s: rows %2$d and %3$d', 'tystudio-japanese-tax-and-store-records' ), $labels[ $side ], $first, $line ) ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! $report['differences'] ) {
			return; }
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Source', 'tystudio-japanese-tax-and-store-records' ) . '</th>';
		foreach ( self::localized_headers() as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ( $report['differences'] as list( $side, $row ) ) {
			echo '<tr><th scope="row">' . esc_html( $labels[ $side ] ) . '</th>';
			foreach ( $row as $value ) {
				echo '<td>' . esc_html( $value ) . '</td>'; }
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function export(): void {
		if ( ! self::authorized( 'export' ) ) {
			return; }
		try {
			$classes = TaxRateTable::classes();
			$slug    = self::chosen( $classes );
			$csv     = TaxRateCsv::encode( TaxRateTable::rows( $slug, $classes[ $slug ] ) );
		} catch ( DomainException $error ) {
			wp_die( esc_html( self::message( $error ) ), '', array( 'response' => 400 ) );
			return;
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The complete tax rate table could not be read. Check the store database and try again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="tytj-tax-rates.csv"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV cells are validated and quoted before any output.
		echo $csv;
		exit;
	}
}
