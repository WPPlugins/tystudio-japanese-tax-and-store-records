<?php
/** Individually approve adjustments and attest completed payments from the Woo order screen. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\FulfillmentStore;
use TYStudio\TaxJP\Adapters\WooCommerce\SettlementStore;
use TYStudio\TaxJP\Core\Clock;
use WC_Order;
use TYStudio\TaxJP\Http\Request;

final class SettlementPage {
	private const PAGE = 'tytj-settlements';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'orderLink' ) );
		add_action( 'admin_post_tytj_settlement', array( self::class, 'handle' ) );
	}

	public static function menu(): void {
		$title = __( 'Delivery settlement', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $title, $title, 'manage_woocommerce', self::PAGE, array( self::class, 'render' ) );
	}

	public static function url( int $id, array $extra = array() ): string {
		return add_query_arg(
			array(
				'page'     => self::PAGE,
				'order_id' => $id,
			) + $extra,
			admin_url( 'admin.php' )
		);
	}

	public static function orderLink( $order ): void {
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			echo '<p><a class="button" href="' . esc_url( self::url( $order->get_id() ) ) . '">' . esc_html__( 'Delivery settlement', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}

	private static function scalar( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	/**
	 * The fields of the settlement forms and their nonce. A malformed field leaves nothing to verify.
	 * The explanation is kept as typed, so one that sanitizing would change is refused.
	 */
	private static function posted(): array {
		$data = Request::form( array_fill_keys( array( 'order_id', 'basis', 'request_id', 'stage', 'event', 'paid', 'net', 'target', 'attest' ), Request::TOKEN ) );
		if ( $data && Request::has( 'detail' ) ) {
			$detail = Request::text( 'detail', Request::POST, 600 );
			if ( null === $detail ) {
				throw new DomainException( 'detail' ); }
			$data['detail'] = $detail;
		}
		return $data;
	}

	public static function nonceAction( array $data ): string {
		$parts = array( get_current_blog_id() );
		foreach ( array( 'order_id', 'basis', 'request_id', 'stage', 'event' ) as $key ) {
			$parts[] = self::scalar( $data, $key ); }
		if ( 'commit' === self::scalar( $data, 'stage' ) ) {
			$parts[] = SettlementStore::inputs( $data ); }
		return 'tytj_settlement_' . hash( 'sha256', json_encode( $parts, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	public static function submit( array $data, string $method ): array {
		if ( 'POST' !== $method ) {
			throw new DomainException( 'method' ); }
		$id = FulfillmentStore::integer( self::scalar( $data, 'order_id' ) ) ?? 0;
		SettlementStore::authorize( $id );
		if ( ! wp_verify_nonce( sanitize_text_field( self::scalar( $data, '_wpnonce' ) ), self::nonceAction( $data ) ) ) {
			throw new DomainException( 'nonce' ); }
		$request = self::scalar( $data, 'request_id' );
		if ( ! wp_is_uuid( $request, 4 ) ) {
			throw new DomainException( 'request' ); }
		global $wpdb;
		$store = new SettlementStore( $wpdb, new Clock() );
		$stage = self::scalar( $data, 'stage' );
		$basis = self::scalar( $data, 'basis' );
		if ( 'preview' === $stage ) {
			return $store->review( $id, $data, $basis ); }
		if ( 'commit' !== $stage || '1' !== self::scalar( $data, 'attest' ) ) {
			throw new DomainException( 'attest' ); }
		return array( 'id' => $store->record( $id, $data, $basis, $request ) );
	}

	private static function fail( RuntimeException|DomainException $error ): void {
		$message = match ( $error->getMessage() ) {
			'permission' => __( 'You cannot manage settlements for this order.', 'tystudio-japanese-tax-and-store-records' ),
			'amount' => __( 'Use whole yen. The original payment must be positive and the initial net receipts cannot exceed that payment.', 'tystudio-japanese-tax-and-store-records' ),
			'detail' => __( 'Enter the reason or reference in up to 150 characters. It cannot contain < or a percent sign (%) directly followed by two characters from 0-9 and A-F, such as EC. Put a space after the percent sign.', 'tystudio-japanese-tax-and-store-records' ),
			'balanced' => __( 'The verified receipts equal the final amount. No adjustment is due.', 'tystudio-japanese-tax-and-store-records' ),
			'ineligible' => __( 'Approval requires a JPY order with a payment date and a recorded delivery for every unit.', 'tystudio-japanese-tax-and-store-records' ),
			'balance_changed' => __( 'Check the original payment and the net receipts carried forward from the last confirmed settlement.', 'tystudio-japanese-tax-and-store-records' ),
			'attest' => __( 'Confirm the statement beside the checkbox before recording.', 'tystudio-japanese-tax-and-store-records' ),
			'order' => __( 'Open a WooCommerce order to review its settlement.', 'tystudio-japanese-tax-and-store-records' ),
			default => $error instanceof DomainException ? __( 'The form or order changed. Open the settlement screen again and review the current records.', 'tystudio-japanese-tax-and-store-records' ) : __( 'Settlement records are unavailable. Check the history before retrying.', 'tystudio-japanese-tax-and-store-records' ),
		};
		$code = $error instanceof DomainException ? ( in_array( $error->getMessage(), array( 'permission', 'nonce' ), true ) ? 403 : 409 ) : 503;
		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => (int) $code,
				'back_link' => true,
			)
		);
	}

	public static function handle(): void {
		try {
			$data = self::posted();
			if ( 'commit' !== self::scalar( $data, 'stage' ) ) {
				throw new DomainException( 'method' ); }
			self::submit( $data, Request::method() );
			wp_safe_redirect( self::url( (int) self::scalar( $data, 'order_id' ) ), 303 );
			exit;
		} catch ( RuntimeException | DomainException $e ) {
			self::fail( $e ); }
	}

	private static function event_label( string $event ): string {
		return match ( $event ) {
			'approved' => __( 'Approved — awaiting funds verification', 'tystudio-japanese-tax-and-store-records' ),
			'confirmed' => __( 'Funds verified', 'tystudio-japanese-tax-and-store-records' ),
			'voided' => __( 'Voided before any funds moved', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Review required', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	private static function money_label( string $field ): string {
		return match ( $field ) {
			'paid' => __( 'Original payment verified against the receipt (JPY)', 'tystudio-japanese-tax-and-store-records' ),
			'net' => __( 'Verified net receipts before this adjustment (JPY)', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Final amount due after delivery, including tax and shipping (JPY)', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	private static function hidden( array $data ): void {
		foreach ( $data as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
	}

	private static function movement( int $delta ): string {
		$amount = Yen::format( abs( $delta ) );
		/* translators: %s: positive adjustment amount, for example "1,000 yen". */
		$charge = __( 'Additional charge: %s', 'tystudio-japanese-tax-and-store-records' );
		/* translators: %s: positive adjustment amount, for example "1,000 yen". */
		$refund = __( 'Refund: %s', 'tystudio-japanese-tax-and-store-records' );
		return sprintf( $delta > 0 ? $charge : $refund, $amount );
	}

	private static function form( int $id, array $view, string $event ): void {
		$data = array(
			'order_id'   => (string) $id,
			'event'      => $event,
			'stage'      => 'preview',
			'request_id' => wp_generate_uuid4(),
			'basis'      => $view['basis'],
		);
		echo '<form method="post" action="' . esc_url( self::url( $id ) ) . '">';
		self::hidden( $data + array( '_wpnonce' => wp_create_nonce( self::nonceAction( $data ) ) ) );
		if ( 'approved' === $event ) {
			foreach ( array( 'paid', 'net', 'target' ) as $field ) {
				$amount = match ( $field ) {
					'paid' => $view['confirmed']['paid'] ?? '', 'net' => $view['confirmed']['target'] ?? '', default => '' };
				echo '<p><label>' . esc_html( self::money_label( $field ) ) . '<br><input required inputmode="numeric" pattern="[0-9]+" name="' . esc_attr( $field ) . '" value="' . esc_attr( (string) $amount ) . '"' . wp_readonly( '' !== $amount, true, false ) . '></label></p>';
			}
		}
		$label = match ( $event ) {
			'approved' => __( 'Reason and reference for the final amount', 'tystudio-japanese-tax-and-store-records' ),
			'confirmed' => __( 'Bank or gateway reference for the verified movement of funds', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Reason for withdrawing the unused approval', 'tystudio-japanese-tax-and-store-records' ),
		};
		echo '<p><label>' . esc_html( $label ) . '<br><input class="regular-text" name="detail" required maxlength="150"></label></p>';
		echo '<button type="submit" class="button">' . esc_html__( 'Review this entry', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	private static function confirmation( array $data, array $decision ): void {
		echo '<h2>' . esc_html( self::movement( $decision['delta'] ) ) . '</h2><dl>';
		foreach ( array( 'paid', 'net', 'target' ) as $field ) {
			echo '<dt>' . esc_html( self::money_label( $field ) ) . '</dt><dd>' . esc_html( Yen::format( (string) $decision[ $field ] ) ) . '</dd>'; }
		echo '</dl><p>' . esc_html( $decision['detail'] ) . '</p>';
		$event     = $decision['event'];
		$statement = match ( $event ) {
			'approved' => __( 'I verified the delivery, the actual receipts and the final amount from the transaction records. I authorize this adjustment.', 'tystudio-japanese-tax-and-store-records' ),
			'confirmed' => __( 'I verified evidence that the full approved amount was collected or returned. Record the settlement as complete.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'I verified that no funds moved and no payment request or transfer is outstanding. Withdraw this approval.', 'tystudio-japanese-tax-and-store-records' ),
		};
		$fields = SettlementStore::inputs( $data ) + array(
			'order_id'   => $data['order_id'],
			'basis'      => $data['basis'],
			'request_id' => $data['request_id'],
			'stage'      => 'commit',
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden(
			$fields + array(
				'action'   => 'tytj_settlement',
				'_wpnonce' => wp_create_nonce( self::nonceAction( $fields ) ),
			)
		);
		echo '<p><label><input required type="checkbox" name="attest" value="1"> ' . esc_html( $statement ) . '</label></p><button class="button button-primary" type="submit">' . esc_html__( 'Confirm and record', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
	}

	public static function render(): void {
		$id = FulfillmentStore::integer( Request::token( 'order_id', Request::QUERY ) ) ?? 0;
		echo '<div class="wrap"><h1>' . esc_html__( 'Delivery settlement', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		if ( ! $id ) {
			echo '<p>' . esc_html__( 'Open an order from the WooCommerce order list, then choose the Delivery settlement button in the General column of the order screen.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			FulfillmentPage::orderListLink();
			echo '</div>';
			return; }
		global $wpdb;
		$store = new SettlementStore( $wpdb, new Clock() );
		try {
			SettlementStore::authorize( $id );
			echo '<h2>' . esc_html__( 'Order', 'tystudio-japanese-tax-and-store-records' ) . ' #' . esc_html( (string) $id ) . '</h2>';
			if ( Request::posted() ) {
				$data = self::posted();
				if ( self::scalar( $data, 'order_id' ) !== (string) $id || 'preview' !== self::scalar( $data, 'stage' ) ) {
					throw new DomainException( 'request' ); }
				self::confirmation( $data, self::submit( $data, 'POST' ) );
				echo '<p><a href="' . esc_url( self::url( $id ) ) . '">' . esc_html__( 'Back to settlement', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></div>';
				return;
			}
			$view   = $store->view( $id );
			$before = FulfillmentStore::integer( Request::token( 'before', Request::QUERY ) ) ?? PHP_INT_MAX;
			$rows   = $store->history( $id, $before );
			if ( is_callable( array( OrderUtil::class, 'get_order_admin_edit_url' ) ) ) {
				echo '<p><a href="' . esc_url( OrderUtil::get_order_admin_edit_url( $id ) ) . '">' . esc_html__( 'Back to order', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
			echo '<p>' . esc_html__( 'Current WooCommerce order total', 'tystudio-japanese-tax-and-store-records' ) . ' <strong>' . esc_html( Yen::format( (string) $view['facts']['order_total'], (string) $view['facts']['currency'] ) ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Use the settlement statement and actual payment records. Exclude bill-stage simulations. Enter reference numbers only, without personal or card details.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			$latest = $view['latest'];
			if ( 'approved' === ( $latest['event'] ?? '' ) ) {
				$delta = (int) $latest['target'] - (int) $latest['net'];
				echo '<h2>' . esc_html( self::event_label( 'approved' ) ) . '</h2><p><strong>' . esc_html( self::movement( $delta ) ) . '</strong></p>';
				$instructions = $delta > 0
					? __( 'Collect the approved difference by bank transfer or a separate pending WooCommerce order for the same customer. Share the customer payment link from that separate order. Verify the receipt before recording completion.', 'tystudio-japanese-tax-and-store-records' )
					: __( 'Return the approved difference with your gateway or bank. A manual WooCommerce refund records an entry only. Verify the returned funds before recording completion.', 'tystudio-japanese-tax-and-store-records' );
				echo '<p>' . esc_html( $instructions ) . '</p>';
				if ( $delta > 0 && current_user_can( 'edit_shop_orders' ) && is_callable( array( OrderUtil::class, 'get_order_admin_new_url' ) ) ) {
					echo '<p><a href="' . esc_url( OrderUtil::get_order_admin_new_url() ) . '">' . esc_html__( 'Open a new WooCommerce order', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
				}
				self::form( $id, $view, 'confirmed' );
				echo '<h3>' . esc_html__( 'Withdraw an unused approval', 'tystudio-japanese-tax-and-store-records' ) . '</h3>';
				self::form( $id, $view, 'voided' );
			} elseif ( $view['eligible'] ) {
				self::form( $id, $view, 'approved' );
			} else {
				echo '<p>' . esc_html__( 'Approval requires a JPY order with a payment date and a recorded delivery for every unit.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
				self::fulfillment_link( $id );
			}
			self::history( $id, $rows );
			echo '</div>';
		} catch ( RuntimeException | DomainException $e ) {
			self::fail( $e ); }
	}

	/** Where the deliveries of the order are recorded, for a person who can open that screen for this order. */
	private static function fulfillment_link( int $id ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_shop_order', $id ) ) {
			return;
		}
		$url = add_query_arg(
			array(
				'page'     => 'tytj-fulfillment',
				'order_id' => $id,
			),
			admin_url( 'admin.php' )
		);
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Deliveries and receipts', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		/* translators: %s: link to the Deliveries and receipts screen of this order. */
		$text = sprintf( esc_html__( 'Record the deliveries of this order on %s.', 'tystudio-japanese-tax-and-store-records' ), $link );
		echo '<p>' . wp_kses( $text, array( 'a' => array( 'href' => true ) ) ) . '</p>';
	}

	private static function history( int $id, array $rows ): void {
		if ( ! $rows ) {
			return; }
		echo '<h2>' . esc_html__( 'Settlement history', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ol>';
		foreach ( array_slice( $rows, 0, 25 ) as $row ) {
			echo '<li><strong>' . esc_html( self::event_label( $row['event'] ) ) . '</strong> ' . esc_html( self::movement( (int) $row['target'] - (int) $row['net'] ) ) . ' — ' . esc_html( $row['detail'] )
				/* translators: %s: date and time in Japan time. */
				. ' (' . esc_html( sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $row['recorded_at'] ) ) ) . ', ' . esc_html__( 'Staff ID', 'tystudio-japanese-tax-and-store-records' ) . ' ' . esc_html( (string) $row['user_id'] ) . ')</li>';
		}
		echo '</ol>';
		if ( isset( $rows[25] ) ) {
			echo '<a href="' . esc_url( self::url( $id, array( 'before' => (int) $rows[24]['revision'] ) ) ) . '">' . esc_html__( 'Older entries', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		}
	}
}
