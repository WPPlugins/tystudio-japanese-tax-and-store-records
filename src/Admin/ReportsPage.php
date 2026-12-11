<?php
/** Store-local, contact-free monthly sales observations and CSV. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use DateTimeZone;
use DomainException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\MonthlyRecords;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Reports\MonthlyReport;
use TYStudio\TaxJP\Http\Request;

final class ReportsPage {
	private const SLUG = 'tytj-monthly-report';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_tytj_report_csv', array( self::class, 'export' ) );
	}

	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'view_woocommerce_reports' );
	}

	public static function menu(): void {
		$title = __( 'Monthly sales and refunds', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'view_woocommerce_reports', self::SLUG, array( self::class, 'screen' ) );
	}

	private static function month(): string {
		$raw = Request::has( 'month', Request::QUERY ) ? Request::token( 'month', Request::QUERY ) : ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m' );
		MonthlyReport::bounds( $raw );
		return $raw;
	}

	/** Column labels. The CSV names the unit in the label; the screen writes it after each amount instead. */
	private static function headers( bool $screen = false ): array {
		if ( $screen ) {
			return array( __( 'Recorded rate', 'tystudio-japanese-tax-and-store-records' ), __( 'Classification', 'tystudio-japanese-tax-and-store-records' ), __( 'Sales excluding tax', 'tystudio-japanese-tax-and-store-records' ), __( 'Sales tax', 'tystudio-japanese-tax-and-store-records' ), __( 'Refunds excluding tax', 'tystudio-japanese-tax-and-store-records' ), __( 'Refund tax', 'tystudio-japanese-tax-and-store-records' ) );
		}
		return array( __( 'Recorded rate', 'tystudio-japanese-tax-and-store-records' ), __( 'Classification', 'tystudio-japanese-tax-and-store-records' ), __( 'Sales excluding tax (JPY)', 'tystudio-japanese-tax-and-store-records' ), __( 'Sales tax (JPY)', 'tystudio-japanese-tax-and-store-records' ), __( 'Refunds excluding tax (JPY)', 'tystudio-japanese-tax-and-store-records' ), __( 'Refund tax (JPY)', 'tystudio-japanese-tax-and-store-records' ) );
	}

	private static function row( array $row ): array {
		$rate = match ( $row['rate'] ) {
			'multiple' => __( 'Multiple rates, allocation unknown', 'tystudio-japanese-tax-and-store-records' ),
			'unknown' => __( 'Rate not recorded', 'tystudio-japanese-tax-and-store-records' ),
			default => $row['rate'] . '%',
		};
		$categories = TaxPreviewPage::categories() + array(
			'shipping' => __( 'Shipping', 'tystudio-japanese-tax-and-store-records' ),
			'fee'      => __( 'Order fee', 'tystudio-japanese-tax-and-store-records' ),
		);
		return array( $rate, $categories[ $row['category'] ] ?? __( 'Classification not recorded', 'tystudio-japanese-tax-and-store-records' ), $row['sale_net'], $row['sale_tax'], $row['refund_net'], $row['refund_tax'] );
	}

	private static function metrics( array $data, bool $screen = false ): array {
		$counts = $data['counts'];
		return array(
			__( 'Paid orders included', 'tystudio-japanese-tax-and-store-records' )    => $counts['sale'],
			__( 'Refund records included', 'tystudio-japanese-tax-and-store-records' ) => $counts['refund'],
			__( 'Orders outside the paid selection', 'tystudio-japanese-tax-and-store-records' ) => $counts['unpaid'],
			__( 'Non-JPY or unknown currency records excluded', 'tystudio-japanese-tax-and-store-records' ) => $counts['foreign'],
			__( 'Records excluded for fractional or inconsistent amounts', 'tystudio-japanese-tax-and-store-records' ) => $counts['amount_review'],
			__( 'Records unavailable or moved during reading', 'tystudio-japanese-tax-and-store-records' ) => $counts['missing'],
			__( 'Sales with unallocated balances', 'tystudio-japanese-tax-and-store-records' ) => $counts['unallocated_sale'],
			__( 'Refunds with unallocated balances', 'tystudio-japanese-tax-and-store-records' ) => $counts['unallocated_refund'],
			( $screen ? __( 'Sales balance without an item allocation (including tax)', 'tystudio-japanese-tax-and-store-records' ) : __( 'Sales balance without an item allocation (JPY, including tax)', 'tystudio-japanese-tax-and-store-records' ) ) => $data['unallocated_sale'],
			( $screen ? __( 'Refund balance without an item allocation (including tax)', 'tystudio-japanese-tax-and-store-records' ) : __( 'Refund balance without an item allocation (JPY, including tax)', 'tystudio-japanese-tax-and-store-records' ) ) => $data['unallocated_refund'],
		);
	}

	private static function basis(): string {
		return __( 'Sales use the order creation month in Japan, a saved payment date and a current paid or refunded status. Refunds use their own creation month. The report reads the current store records and includes item discounts, shipping and fees. It does not determine the tax recognition date.', 'tystudio-japanese-tax-and-store-records' );
	}

	public static function screen(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You cannot view this store report.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return; }
		echo '<div class="wrap"><h1>' . esc_html__( 'Monthly sales and refunds', 'tystudio-japanese-tax-and-store-records' ) . '</h1><p>' . esc_html( self::basis() ) . '</p>';
		try {
			$month = self::month();
		} catch ( DomainException $error ) {
			echo '<p role="alert">' . esc_html__( 'Enter a valid year and month.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			$month = '';
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><label>' . esc_html__( 'Month in Japan', 'tystudio-japanese-tax-and-store-records' ) . ' <input type="month" name="month" required value="' . esc_attr( $month ) . '"></label> <button class="button">' . esc_html__( 'Show report', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		if ( '' === $month ) {
			echo '</div>';
			return; }
		try {
			$data = MonthlyReport::summarize( MonthlyRecords::month( $month ) );
		} catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The full report could not be calculated. Try again after checking the store records.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
			return;
		}
		echo '<h2>' . esc_html( JapanTime::month( $month ) ) . '</h2><p>' . esc_html__( 'Rate and classification come from the saved order. A refund uses the linked original line. Review missing and combined rates separately. Unallocated balances are shown including tax.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( $data['rows'] ) {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( self::headers( true ) as $text ) {
				echo '<th scope="col">' . esc_html( $text ) . '</th>'; }
			echo '</tr></thead><tbody>';
			foreach ( $data['rows'] as $row ) {
				echo '<tr>';
				// The screen writes amounts as "1,000円"; the CSV keeps the plain numbers.
				foreach ( self::row( $row ) as $column => $value ) {
					echo '<td>' . esc_html( $column >= 2 ? Yen::format( (string) $value ) : (string) $value ) . '</td>'; }
				echo '</tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No itemized JPY sales or refunds in this selection.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
		echo '<dl>';
		$metrics = self::metrics( $data, true );
		$amounts = array_slice( array_keys( $metrics ), -2 );
		foreach ( $metrics as $text => $value ) {
			echo '<dt>' . esc_html( $text ) . '</dt><dd>' . esc_html( in_array( $text, $amounts, true ) ? Yen::format( (string) $value ) : (string) $value ) . '</dd>'; }
		$url = add_query_arg(
			array(
				'action'   => 'tytj_report_csv',
				'month'    => $month,
				'_wpnonce' => wp_create_nonce( self::action( $month ) ),
			),
			admin_url( 'admin-post.php' )
		);
		echo '</dl><p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Download monthly CSV', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></div>';
	}

	private static function action( string $month ): string {
		return 'tytj_monthly_csv_' . get_current_blog_id() . '_' . $month;
	}

	private static function csv_row( $out, array $row ): void {
		foreach ( $row as &$cell ) {
			if ( is_string( $cell ) && preg_match( '/\A(?:[\s\p{Z}]*[=+@\x2D]|[\x00-\x1F])/u', $cell ) ) {
				$cell = "'" . $cell;
			}
		}
		unset( $cell );
		fputcsv( $out, $row, ',', '"', '', "\r\n" );
	}

	/** Write aggregate fields only. Integer cells preserve signed refunds in spreadsheets. */
	public static function writeCsv( $out, string $month, array $data ): void {
		self::csv_row( $out, array( __( 'Month in Japan', 'tystudio-japanese-tax-and-store-records' ), $month ) );
		self::csv_row( $out, array( self::basis() ) );
		self::csv_row( $out, self::headers() );
		foreach ( $data['rows'] as $row ) {
			self::csv_row( $out, self::row( $row ) ); }
		self::csv_row( $out, array() );
		foreach ( self::metrics( $data ) as $label => $value ) {
			self::csv_row( $out, array( $label, $value ) ); }
	}

	public static function export(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You cannot view this store report.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return; }
		try {
			$month = self::month();
		} catch ( DomainException $error ) {
			wp_die( esc_html__( 'Enter a valid year and month.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 400 ) );
			return;
		}
		check_admin_referer( self::action( $month ) );
		try {
			$data = MonthlyReport::summarize( MonthlyRecords::month( $month ) );
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The full report could not be calculated. Try again after checking the store records.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="tytj-monthly-' . $month . '.csv"' );
		$out = fopen( 'php://output', 'wb' );
		echo "\xEF\xBB\xBF";
		self::writeCsv( $out, $month, $data );
		exit;
	}
}
