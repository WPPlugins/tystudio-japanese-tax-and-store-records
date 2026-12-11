<?php
/** Staff-only historical order audits with a local printable report. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;
use TYStudio\TaxJP\Audit\AuditRuns;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Http\Request;

final class AuditPage {
	private const PAGE = 'tytj-order-audit';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_tytj_start_audit', array( self::class, 'handle' ) );
		add_action( 'admin_post_tytj_print_audit', array( self::class, 'printReport' ) );
	}

	public static function menu(): void {
		$title = __( 'Order audit', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce', self::PAGE, array( self::class, 'screen' ) );
	}

	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	}

	public static function action( string $uuid ): string {
		return 'tytj_start_audit|' . get_current_blog_id() . '|' . $uuid;
	}

	private static function day( mixed $day ): DateTimeImmutable {
		if ( ! is_string( $day ) || ! preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $day ) ) {
			throw new DomainException( 'date' ); }
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( 'Asia/Tokyo' ) );
		if ( ! $date || $day !== $date->format( 'Y-m-d' ) || $date->getTimestamp() < 0 ) {
			throw new DomainException( 'date' ); }
		return $date;
	}

	public static function submit( array $input, string $method ): int {
		if ( 'POST' !== $method ) {
			throw new DomainException( 'method' ); }
		$uuid = $input['submission'] ?? null;
		if ( ! self::allowed() || ! is_string( $uuid ) || ! wp_is_uuid( $uuid, 4 ) || ! is_string( $input['_wpnonce'] ?? null )
			|| ! wp_verify_nonce( sanitize_text_field( $input['_wpnonce'] ), self::action( $uuid ) ) ) {
			throw new DomainException( 'permission' ); }
		$from  = self::day( $input['from'] ?? null );
		$until = self::day( $input['to'] ?? null )->modify( '+1 day' );
		if ( strlen( $until->format( 'Y' ) ) > 4 ) {
			throw new DomainException( 'date' ); }
		if ( $from >= $until ) {
			throw new DomainException( 'range' ); }
		return ( new AuditRuns() )->start( $from, $until, 'manual|' . get_current_user_id() . '|' . $uuid );
	}

	public static function handle(): void {
		$input = Request::form(
			array(
				'submission' => Request::TOKEN,
				'from'       => Request::TOKEN,
				'to'         => Request::TOKEN,
			)
		);
		try {
			$run = self::submit( $input, Request::method() );
		} catch ( DomainException $error ) {
			if ( 'date' === $error->getMessage() || 'range' === $error->getMessage() ) {
				// submit() verified the capability and the nonce before it checked the dates. The audit
				// screen shows the message with the dates that were entered, so they can be corrected there.
				wp_safe_redirect( self::refused_url( $error->getMessage(), (string) ( $input['from'] ?? '' ), (string) ( $input['to'] ?? '' ) ), 303 );
				exit;
			}
			wp_die( esc_html__( 'Reopen this screen and try again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 'method' === $error->getMessage() ? 405 : 403 ) );
			return;
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The audit could not be read or saved.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		wp_safe_redirect( self::url( $run ), 303 );
		exit;
	}

	/** The nonce action of a refused date range shown again on the audit screen. */
	private static function refused_action( string $code, string $from, string $to ): string {
		return 'tytj_audit_refused|' . get_current_blog_id() . '|' . $code . '|' . $from . '|' . $to;
	}

	/** A value of a date field kept for the form: a date in the form YYYY-MM-DD, otherwise empty. */
	private static function typed_day( string $day ): string {
		return 1 === preg_match( '/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $day ) ? $day : '';
	}

	/**
	 * The audit screen after a refused date range: which message to show and the dates to fill in again,
	 * signed for the current user so that only this refusal can show them.
	 */
	private static function refused_url( string $code, string $from, string $to ): string {
		$from = self::typed_day( $from );
		$to   = self::typed_day( $to );
		return add_query_arg(
			array_filter(
				array(
					'page'               => self::PAGE,
					'tytj_audit_refused' => $code,
					'tytj_audit_from'    => $from,
					'tytj_audit_to'      => $to,
					'tytj_audit_notice'  => wp_create_nonce( self::refused_action( $code, $from, $to ) ),
				),
				static fn( string $value ): bool => '' !== $value
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Read-only query values that show a refused date range again: the message code, a key that must be
	 * "range" or "date", and the two days, each kept only in the form YYYY-MM-DD. Nothing is read unless
	 * the nonce issued by refused_url() matches all three.
	 *
	 * @return array{code: string, from: string, to: string}|null
	 */
	private static function refused(): ?array {
		$code = Request::key( 'tytj_audit_refused', Request::QUERY );
		if ( 'range' !== $code && 'date' !== $code ) {
			return null;
		}
		$from = self::typed_day( Request::token( 'tytj_audit_from', Request::QUERY ) );
		$to   = self::typed_day( Request::token( 'tytj_audit_to', Request::QUERY ) );
		if ( ! Request::verify( self::refused_action( $code, $from, $to ), 'tytj_audit_notice', Request::QUERY ) ) {
			return null;
		}
		return array(
			'code' => $code,
			'from' => $from,
			'to'   => $to,
		);
	}

	private static function url( int $id, int $page = 1 ): string {
		return add_query_arg(
			array(
				'page'       => self::PAGE,
				'audit'      => $id,
				'audit_page' => $page,
			),
			admin_url( 'admin.php' )
		);
	}

	private static function local_date( string $date, bool $exclusive = false ): string {
		$time = ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) );
		return JapanTime::day( ( $exclusive ? $time->modify( '-1 second' ) : $time )->format( 'Y-m-d' ) );
	}

	/** The days an audit covers, for example "2031年1月2日 to 2031年1月8日 (Japan time)". */
	private static function period( array $run ): string {
		/* translators: 1: first day of the period, 2: last day of the period, both in the site's date format. */
		$days = sprintf( __( '%1$s to %2$s', 'tystudio-japanese-tax-and-store-records' ), self::local_date( $run['range_from'] ), self::local_date( $run['range_until'], true ) );
		/* translators: %s: date and time in Japan time. */
		return sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), $days );
	}

	/** A short name for each audit rule, shown in place of its code. */
	public static function rule( string $rule ): string {
		return match ( $rule ) {
			'order_changed' => __( 'Order changed after recording', 'tystudio-japanese-tax-and-store-records' ),
			'removed_line' => __( 'Line removed after recording', 'tystudio-japanese-tax-and-store-records' ),
			'missing_evidence' => __( 'No tax evidence', 'tystudio-japanese-tax-and-store-records' ),
			'missing_category' => __( 'No tax category recorded', 'tystudio-japanese-tax-and-store-records' ),
			'missing_rate' => __( 'Tax without a saved rate', 'tystudio-japanese-tax-and-store-records' ),
			'duplicate_rate' => __( 'Same tax rate repeated', 'tystudio-japanese-tax-and-store-records' ),
			'subscription_dates' => __( 'Subscription dates missing', 'tystudio-japanese-tax-and-store-records' ),
			'mail_dates' => __( 'Mail-order dates missing', 'tystudio-japanese-tax-and-store-records' ),
			'alcohol_category' => __( 'Possible alcohol at the reduced rate', 'tystudio-japanese-tax-and-store-records' ),
			'overdue_job' => __( 'Delayed job', 'tystudio-japanese-tax-and-store-records' ),
			'duplicate_configuration' => __( 'Duplicate tax rate settings', 'tystudio-japanese-tax-and-store-records' ),
			'later_observation' => __( 'Evidence recorded later', 'tystudio-japanese-tax-and-store-records' ),
			'exclusive_display' => __( 'Prices shown without tax', 'tystudio-japanese-tax-and-store-records' ),
			'other_rate_filter' => __( 'Tax rate filter of another plugin', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Other finding', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	private static function severity( int $severity ): string {
		return match ( $severity ) {
			1 => __( 'High priority', 'tystudio-japanese-tax-and-store-records' ), 2 => __( 'Warning', 'tystudio-japanese-tax-and-store-records' ), default => __( 'Information', 'tystudio-japanese-tax-and-store-records' ) };
	}

	private static function description( string $rule ): string {
		return match ( $rule ) {
			'order_changed' => __( 'Saved amounts, classification, or tax allocations differ from the previous observation. Compare the order with its evidence.', 'tystudio-japanese-tax-and-store-records' ),
			'removed_line' => __( 'A previously recorded line is missing from the current order. Check the order history.', 'tystudio-japanese-tax-and-store-records' ),
			'missing_evidence' => __( 'This line has no tax evidence recorded by this plugin. Review the order and the available source records.', 'tystudio-japanese-tax-and-store-records' ),
			'missing_category' => __( 'The product\'s tax category was not recorded at checkout. Check the product\'s tax category for future orders.', 'tystudio-japanese-tax-and-store-records' ),
			'missing_rate' => __( 'A tax allocation has no corresponding saved percentage. Check the original invoice and order.', 'tystudio-japanese-tax-and-store-records' ),
			'duplicate_rate' => __( 'Multiple tax lines refer to the same tax rate ID. Check the saved allocations.', 'tystudio-japanese-tax-and-store-records' ),
			'duplicate_configuration' => __( 'The tax table contains duplicate rules with the same area, class, percentage, priority and flags. Review the rates without city or postcode restrictions.', 'tystudio-japanese-tax-and-store-records' ),
			'subscription_dates' => __( 'The subscription contract date or the confirmed payment date is missing. Check the contract and receipts.', 'tystudio-japanese-tax-and-store-records' ),
			'mail_dates' => __( 'The date when the terms were presented or the application was received is missing. Check the mail-order records.', 'tystudio-japanese-tax-and-store-records' ),
			'alcohol_category' => __( 'A name containing a wine or sake term was recorded as reduced-rate food. Review the merchant classification.', 'tystudio-japanese-tax-and-store-records' ),
			'overdue_job' => __( 'A scheduled job is at least five minutes late. Check the job history and cron.', 'tystudio-japanese-tax-and-store-records' ),
			'exclusive_display' => __( 'WooCommerce is configured to display shop prices excluding tax. Check the visible total price on the storefront.', 'tystudio-japanese-tax-and-store-records' ),
			'other_rate_filter' => __( 'Another plugin has registered a WooCommerce tax rate filter. Verify its effect with a test order.', 'tystudio-japanese-tax-and-store-records' ),
			'later_observation' => __( 'The evidence was recorded during a later review. Consult the original transaction records when needed.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Review this finding.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	public static function screen(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return; }
		$today = ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) );
		$uuid  = wp_generate_uuid4();
		echo '<div class="wrap"><h1>' . esc_html__( 'Order audit', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		echo '<p>' . esc_html__( 'Audit orders by their creation date in Japan.', 'tystudio-japanese-tax-and-store-records' ) . ' '
			. esc_html__( 'When WooCommerce is active, orders from the previous week (Monday to Sunday) are audited automatically once a week.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tytj_start_audit"><input type="hidden" name="submission" value="' . esc_attr( $uuid ) . '">';
		wp_nonce_field( self::action( $uuid ) );
		$from    = $today->modify( '-6 days' )->format( 'Y-m-d' );
		$to      = $today->format( 'Y-m-d' );
		$refused = self::refused();
		if ( null !== $refused ) {
			// The dates that were refused, so that they can be corrected here.
			$from    = $refused['from'];
			$to      = $refused['to'];
			$message = 'range' === $refused['code']
				? __( 'The end date must be the same as or later than the start date.', 'tystudio-japanese-tax-and-store-records' )
				: __( 'Enter a valid start and end date in Japan time.', 'tystudio-japanese-tax-and-store-records' );
			echo '<div class="notice notice-error inline" role="alert"><p id="tytj-audit-dates-error">' . esc_html( $message ) . '</p></div>';
		}
		echo '<p><label>' . esc_html__( 'Start date', 'tystudio-japanese-tax-and-store-records' ) . ' <input required type="date" name="from" value="' . esc_attr( $from ) . '"' . ( null !== $refused ? ' aria-invalid="true" aria-describedby="tytj-audit-dates-error"' : '' ) . '></label> ';
		echo '<label>' . esc_html__( 'End date', 'tystudio-japanese-tax-and-store-records' ) . ' <input required type="date" name="to" value="' . esc_attr( $to ) . '"' . ( null !== $refused ? ' aria-invalid="true" aria-describedby="tytj-audit-dates-error"' : '' ) . '></label></p>';
		echo '<button class="button button-primary">' . esc_html__( 'Start order audit', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		$runs = new AuditRuns();
		try {
			$history = $runs->recent();
			echo '<h2>' . esc_html__( 'Audit history', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
			foreach ( $history as $row ) {
				echo '<p><a href="' . esc_url( self::url( (int) $row['id'] ) ) . '">#' . esc_html( $row['id'] ) . ' · ' . esc_html( self::period( $row ) ) . '</a> · ' . esc_html( $row['finished_at'] ? __( 'Completed', 'tystudio-japanese-tax-and-store-records' ) : __( 'Queued or running', 'tystudio-japanese-tax-and-store-records' ) ) . '</p>';
			}
			$id   = (int) Request::token( 'audit', Request::QUERY );
			$page = max( 1, (int) Request::token( 'audit_page', Request::QUERY ) );
			$run  = $id > 0 && $page <= intdiv( PHP_INT_MAX, 100 ) ? $runs->run( $id ) : null;
			if ( $run ) {
				self::summary( $run, AuditRuns::severityCounts( $run['severity_counts'] ?? null ) );
				if ( ! $run['finished_at'] ) {
					echo '</div>';
					return;
				}
				$rows = $runs->findings( $id, ( $page - 1 ) * 100, 101 );
				self::table( array_slice( $rows, 0, 100 ) );
				if ( $page > 1 ) {
					echo '<p><a href="' . esc_url( self::url( $id, $page - 1 ) ) . '">' . esc_html__( 'Previous findings', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>'; }
				if ( count( $rows ) > 100 ) {
					echo '<p><a href="' . esc_url( self::url( $id, $page + 1 ) ) . '">' . esc_html__( 'Next findings', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>'; }
				$url = add_query_arg(
					array(
						'action' => 'tytj_print_audit',
						'audit'  => $id,
					),
					admin_url( 'admin-post.php' )
				);
				echo '<p><a class="button" href="' . esc_url( wp_nonce_url( $url, 'tytj_print_audit|' . get_current_blog_id() . '|' . $id ) ) . '">' . esc_html__( 'Print full audit report', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
		} catch ( \UnexpectedValueException $error ) {
			echo '<p role="alert">' . esc_html__( 'The saved audit counts could not be read.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		} catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The audit could not be read or saved.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		echo '</div>';
	}

	private static function summary( array $run, array $counts ): void {
		echo '<h2>' . esc_html__( 'Audit findings', 'tystudio-japanese-tax-and-store-records' ) . ' #' . (int) $run['id'] . '</h2><p>' . esc_html( self::period( $run ) );
		if ( ! $run['finished_at'] ) {
			// Counts of an unfinished audit would read as a result; only its state is shown.
			echo '</p><p role="status">' . esc_html__( 'The audit is running. Reload this screen after a while.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			if ( '["retry"]' === $run['findings'] ) {
				echo '<p role="status">' . esc_html__( 'The last batch could not finish. The next background run will retry it.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
			return;
		}
		/* translators: %d: number of orders checked. */
		echo ' · ' . esc_html( sprintf( __( 'Orders checked: %d', 'tystudio-japanese-tax-and-store-records' ), (int) $run['order_count'] ) ) . '</p>';
		echo '<p>' . esc_html__( 'This report compares saved order lines with their recorded evidence and shows store settings observed during the audit.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<p>';
		foreach ( array( 1, 2, 3 ) as $severity ) {
			echo esc_html( self::severity( $severity ) . ' ' . (int) ( $counts[ $severity ] ?? 0 ) ) . ' ';
		}
		echo '</p>';
	}

	private static function table( array $rows ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Priority', 'tystudio-japanese-tax-and-store-records' ), __( 'Type of finding', 'tystudio-japanese-tax-and-store-records' ), __( 'Finding and action', 'tystudio-japanese-tax-and-store-records' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id    = (int) $row['order_id'];
			$order = $id > 0 && current_user_can( 'edit_shop_order', $id ) ? wc_get_order( $id ) : false;
			if ( $id > 0 && ! $order && ! current_user_can( 'manage_options' ) ) {
				continue; }
			echo '<tr data-rule="' . esc_attr( $row['rule_code'] ) . '"><td>' . esc_html( self::severity( (int) $row['severity'] ) ) . '</td><th scope="row">' . esc_html( self::rule( $row['rule_code'] ) ) . '</th><td>' . esc_html( self::description( $row['rule_code'] ) ) . ' ';
			if ( $order ) {
				echo '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( self::line( $order, $row ) ) . '</a>';
				self::product_link( $order, $row );
			} elseif ( 0 === $id ) {
				$url = 'overdue_job' === $row['rule_code'] ? admin_url( 'admin.php?page=' . ProductJobsPage::SLUG ) : admin_url( 'admin.php?page=wc-settings&tab=tax' );
				echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Review settings', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
			} else {
				/* translators: 1: order ID, 2: order line item ID. */
				echo esc_html( sprintf( __( 'Order #%1$d, line #%2$d', 'tystudio-japanese-tax-and-store-records' ), $id, (int) $row['line_id'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The order and the line a finding names: "Order #14, 煎茶 100g" with the name of the line as the order
	 * shows it, or the line number when the line no longer exists in the order.
	 */
	private static function line( \WC_Order $order, array $row ): string {
		$item = (int) $row['line_id'] > 0 ? $order->get_item( (int) $row['line_id'] ) : false;
		$name = $item instanceof \WC_Order_Item && $item->get_order_id() === $order->get_id() ? trim( wp_strip_all_tags( $item->get_name() ) ) : '';
		if ( '' === $name ) {
			/* translators: 1: order ID, 2: order line item ID. */
			return sprintf( __( 'Order #%1$d, line #%2$d', 'tystudio-japanese-tax-and-store-records' ), $order->get_id(), (int) $row['line_id'] );
		}
		/* translators: 1: order ID, 2: name of the order line, for example a product name. */
		return sprintf( __( 'Order #%1$d, %2$s', 'tystudio-japanese-tax-and-store-records' ), $order->get_id(), $name );
	}

	/**
	 * For a line without a recorded tax category: a link that opens its product on the product change
	 * screen, where the category for future orders is set. The recorded order itself is not changed.
	 */
	private static function product_link( \WC_Order $order, array $row ): void {
		if ( 'missing_category' !== $row['rule_code'] || ! self::allowed() ) {
			return;
		}
		$item = $order->get_item( (int) $row['line_id'] );
		if ( ! $item instanceof \WC_Order_Item_Product || $item->get_order_id() !== $order->get_id() ) {
			return;
		}
		$product = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
		if ( $product < 1 ) {
			return;
		}
		$url = add_query_arg(
			array(
				'page'          => ProductJobsPage::SLUG,
				'tytj_products' => $product,
			),
			admin_url( 'admin.php' )
		);
		echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Set the tax category of this product', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
	}

	public static function printReport(): void {
		$id = (int) Request::token( 'audit', Request::QUERY );
		if ( ! self::allowed() || $id < 1 ) {
			wp_die( esc_html__( 'You cannot view these tax rules.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return; }
		check_admin_referer( 'tytj_print_audit|' . get_current_blog_id() . '|' . $id );
		$runs = new AuditRuns();
		try {
			$run = \TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead::run( static fn() => $runs->run( $id ) );
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The audit could not be read or saved.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		if ( ! $run || ! $run['finished_at'] ) {
			wp_die( esc_html__( 'This audit has not finished.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 409 ) );
			return; }
		try {
			$counts = AuditRuns::severityCounts( $run['severity_counts'] ?? null );
		} catch ( \UnexpectedValueException $error ) {
			wp_die( esc_html__( 'The saved audit counts could not be read.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		// Prepare the complete report before sending headers. php://temp spills larger reports to disk.
		$file = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Private PHP temporary stream.
		if ( false === $file ) {
			wp_die( esc_html__( 'The audit could not be read or saved.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return; }
		try {
			$written  = true;
			$buffered = ob_start(
				static function ( string $part ) use ( $file, &$written ): string {
					if ( $written ) {
						$written = strlen( $part ) === fwrite( $file, $part ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Stage already escaped report markup.
					return '';
				},
				32768
			);
			if ( ! $buffered ) {
				throw new \RuntimeException(); }
			try {
				\TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead::run(
					static function () use ( $runs, $run, $counts, $id ): void {
						echo '<!doctype html><html ';
						language_attributes();
						echo '><head><meta charset="UTF-8"><title>' . esc_html__( 'Order audit', 'tystudio-japanese-tax-and-store-records' ) . '</title><style>body{font-family:sans-serif}table{width:100%;border-collapse:collapse;margin:1em 0}th,td{text-align:start;padding:.35em;border-bottom:1px solid #aaa}tr{break-inside:avoid}</style></head><body><h1>' . esc_html__( 'Order audit', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
						self::summary( $run, $counts );
						$offset = 0;
						do {
							$rows = $runs->findings( $id, $offset );
							if ( $rows ) {
								self::table( $rows ); }
							$offset += count( $rows );
						} while ( 100 === count( $rows ) );
						echo '</body></html>';
					}
				);
			} finally {
				ob_end_flush(); }
			if ( ! $written || ! fflush( $file ) || ! rewind( $file ) ) {
				throw new \RuntimeException(); }
		} catch ( Throwable $error ) {
			fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Discard incomplete report.
			wp_die( esc_html__( 'The audit could not be read or saved.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		fpassthru( $file );
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release completed report.
		exit;
	}
}
