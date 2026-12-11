<?php
/** Staff entry of fulfillment facts from a WooCommerce order. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use DateTimeZone;
use DomainException;
use RuntimeException;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckoutLineFacts;
use TYStudio\TaxJP\Adapters\WooCommerce\FulfillmentStore;
use TYStudio\TaxJP\Core\Clock;
use WC_Order;
use WC_Order_Item_Product;
use TYStudio\TaxJP\Http\Request;

final class FulfillmentPage {
	private const PAGE = 'tytj-fulfillment';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'orderLink' ) );
		add_action( 'admin_post_tytj_fulfillment', array( self::class, 'handle' ) );
	}

	public static function menu(): void {
		if ( class_exists( 'WooCommerce', false ) ) {
			$title = __( 'Deliveries and receipts', 'tystudio-japanese-tax-and-store-records' );
			add_submenu_page( 'ty-tax-jp', $title, $title, 'edit_shop_orders', self::PAGE, array( self::class, 'render' ) );
		}
	}

	private static function url( int $order_id, array $extra = array() ): string {
		return add_query_arg(
			array(
				'page'     => self::PAGE,
				'order_id' => $order_id,
			) + $extra,
			admin_url( 'admin.php' )
		);
	}

	public static function orderLink( $order ): void {
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			echo '<p><a class="button" href="' . esc_url( self::url( $order->get_id() ) ) . '">' . esc_html__( 'Deliveries and receipts', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}

	/** The WooCommerce order list for the order storage in use: HPOS or posts. */
	public static function orderListUrl(): string {
		$hpos = class_exists( OrderUtil::class ) && is_callable( array( OrderUtil::class, 'custom_orders_table_usage_is_enabled' ) ) && OrderUtil::custom_orders_table_usage_is_enabled();
		return admin_url( $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' );
	}

	/** A link to the order list, for users who can open it, on screens that need an order first. */
	public static function orderListLink(): void {
		if ( current_user_can( 'edit_shop_orders' ) ) {
			echo '<p><a href="' . esc_url( self::orderListUrl() ) . '">' . esc_html__( 'Open the WooCommerce order list', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}

	private static function scalar( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	public static function nonceAction( int $order, int $line, string $kind, string $request, string $basis ): string {
		return implode( '|', array( 'tytj_fulfillment', get_current_blog_id(), $order, $line, $kind, $request, $basis ) );
	}

	public static function submit( array $data, string $method ): int {
		if ( 'POST' !== $method ) {
			throw new DomainException( 'method' );
		}
		$id = FulfillmentStore::integer( self::scalar( $data, 'order_id' ) );
		if ( ! $id || ! function_exists( 'wc_get_order' ) || ! current_user_can( 'edit_shop_order', $id ) ) {
			throw new DomainException( 'permission' );
		}
		$line    = FulfillmentStore::integer( self::scalar( $data, 'line_id' ) ) ?? 0;
		$kind    = self::scalar( $data, 'kind' );
		$request = self::scalar( $data, 'request_id' );
		$basis   = self::scalar( $data, 'basis' );
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $basis ) || ! wp_verify_nonce( sanitize_text_field( self::scalar( $data, '_wpnonce' ) ), self::nonceAction( $id, $line, $kind, $request, $basis ) ) ) {
			throw new DomainException( 'nonce' );
		}
		global $wpdb;
		( new FulfillmentStore( $wpdb, new Clock() ) )->append(
			$id,
			$line,
			$kind,
			self::scalar( $data, 'day' ),
			FulfillmentStore::integer( self::scalar( $data, 'value' ) ) ?? 0,
			$request,
			get_current_user_id(),
			$basis
		);
		return $id;
	}

	public static function handle(): void {
		try {
			$id = self::submit( Request::form( array_fill_keys( array( 'order_id', 'line_id', 'kind', 'request_id', 'basis', 'day', 'value' ), Request::TOKEN ) ), Request::method() );
		} catch ( DomainException $e ) {
			$reason = $e->getMessage();
			$status = match ( $reason ) {
				'permission', 'nonce' => 403,
				'method' => 405,
				'request_conflict', 'above_balance', 'line_changed', 'busy' => 409,
				default => 400,
			};
			wp_die(
				esc_html( self::message( $reason ) ),
				'',
				array(
					'response'  => (int) $status,
					'back_link' => true,
				)
			);
			return;
		} catch ( RuntimeException $e ) {
			wp_die(
				esc_html( self::message( 'storage' ) ),
				'',
				array(
					'response'  => 503,
					'back_link' => true,
				)
			);
			return;
		}
		wp_safe_redirect( self::url( $id ), 303 );
		exit;
	}

	private static function message( string $reason ): string {
		return match ( $reason ) {
			'permission' => __( 'You cannot edit this order.', 'tystudio-japanese-tax-and-store-records' ),
			'nonce' => __( 'The form expired. Reopen the order and try again.', 'tystudio-japanese-tax-and-store-records' ),
			'invalid_date' => __( 'Enter an actual date up to today in Japan.', 'tystudio-japanese-tax-and-store-records' ),
			'invalid_value' => __( 'Enter a positive whole number and submit the original form.', 'tystudio-japanese-tax-and-store-records' ),
			'above_balance' => __( 'The entry exceeds the remaining quantity or amount. Refresh the order and check its history.', 'tystudio-japanese-tax-and-store-records' ),
			'unknown_line' => __( 'This order line is unavailable.', 'tystudio-japanese-tax-and-store-records' ),
			'unsupported_receipt' => __( 'Receipts require a JPY order with a whole-yen line total including tax.', 'tystudio-japanese-tax-and-store-records' ),
			'unsupported_quantity' => __( 'Delivery entry requires a whole-number ordered quantity.', 'tystudio-japanese-tax-and-store-records' ),
			'line_changed' => __( 'The order line changed after the form was opened. Reopen it and confirm the current details.', 'tystudio-japanese-tax-and-store-records' ),
			'request_conflict', 'busy' => __( 'The record changed. Refresh the order and check its history before submitting again.', 'tystudio-japanese-tax-and-store-records' ),
			'method' => __( 'Submit the order form to record an entry.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'The records could not be accessed. Check the database and the order history before retrying.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	public static function render(): void {
		$id = FulfillmentStore::integer( Request::token( 'order_id', Request::QUERY ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Deliveries and receipts', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		if ( ! $id ) {
			echo '<p>' . esc_html__( 'Open an order from the WooCommerce order list, then choose the Deliveries and receipts button in the General column of the order screen.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			self::orderListLink();
			echo '</div>';
			return;
		}
		if ( ! current_user_can( 'edit_shop_order', $id ) ) {
			wp_die( esc_html( self::message( 'permission' ) ), '', array( 'response' => 403 ) );
			return;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			wp_die( esc_html( self::message( 'unknown_line' ) ), '', array( 'response' => 404 ) );
			return;
		}
		global $wpdb;
		$clock = new Clock();
		$store = new FulfillmentStore( $wpdb, $clock );
		try {
			$balances = $store->balances( $id );
			$history  = $store->history( $id, FulfillmentStore::integer( Request::token( 'before', Request::QUERY ) ) ?? 0 );
		} catch ( RuntimeException $e ) {
			wp_die( esc_html( self::message( 'storage' ) ), '', array( 'response' => 503 ) );
			return;
		}
		echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Back to order', 'tystudio-japanese-tax-and-store-records' ) . ' #' . esc_html( $order->get_order_number() ) . '</a></p>';
		echo '<p>' . esc_html__( 'Record each delivery or receipt separately using its date in Japan. Entries are permanent and do not change the order total.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$today = $clock->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
		$items = $order->get_items( 'line_item' );
		foreach ( $items as $line_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			echo '<h2>' . esc_html( $item->get_name( 'edit' ) ) . '</h2>';
			self::classification( $item );
			$record = $balances[ $line_id ] ?? array();
			self::form( $order, $item, 'delivery', $today, FulfillmentStore::integer( (string) $item->get_quantity( 'edit' ) ), (int) ( $record['delivered'] ?? 0 ) );
			self::form( $order, $item, 'receipt', $today, FulfillmentStore::lineGross( $order, $item ), (int) ( $record['received'] ?? 0 ) );
		}
		self::history_table( $history, $items, $id );
		echo '</div>';
	}

	private static function classification( WC_Order_Item_Product $item ): void {
		$facts   = CheckoutLineFacts::read( $item );
		$unknown = __( 'Not recorded', 'tystudio-japanese-tax-and-store-records' );
		$types   = array(
			'normal'       => __( 'Ordinary sale', 'tystudio-japanese-tax-and-store-records' ),
			'mail_order'   => __( 'Mail order', 'tystudio-japanese-tax-and-store-records' ),
			'subscription' => __( 'Subscription', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<h3>' . esc_html__( 'Classification at checkout', 'tystudio-japanese-tax-and-store-records' ) . '</h3><dl>';
		echo '<dt>' . esc_html__( 'Tax category', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( TaxPreviewPage::categories()[ $facts['category'] ] ?? $unknown ) . '</dd>';
		echo '<dt>' . esc_html__( 'Transaction type', 'tystudio-japanese-tax-and-store-records' ) . '</dt><dd>' . esc_html( $types[ $facts['transaction_type'] ] ?? $unknown ) . '</dd></dl>';
	}

	private static function form( WC_Order $order, WC_Order_Item_Product $item, string $kind, string $today, ?int $limit, int $used ): void {
		$receipt = 'receipt' === $kind;
		if ( $used > 0 && ( null === $limit || $used > $limit ) ) {
			$units = $receipt ? __( 'Amount received', 'tystudio-japanese-tax-and-store-records' ) : __( 'Quantity delivered', 'tystudio-japanese-tax-and-store-records' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Review required: recorded entries exceed or cannot be compared with the current order line.', 'tystudio-japanese-tax-and-store-records' )
				. ' ' . esc_html( $units ) . ' <strong>' . esc_html( $receipt ? Yen::format( $used ) : (string) $used ) . '</strong></p></div>';
		}
		if ( null === $limit ) {
			echo '<p>' . esc_html( self::message( $receipt ? 'unsupported_receipt' : 'unsupported_quantity' ) ) . '</p>';
			return;
		}
		$remaining = max( 0, $limit - $used );
		$label     = $receipt ? __( 'Remaining receipt amount', 'tystudio-japanese-tax-and-store-records' ) : __( 'Remaining delivery quantity', 'tystudio-japanese-tax-and-store-records' );
		echo '<p>' . esc_html( $label ) . ' <strong>' . esc_html( $receipt ? Yen::format( $remaining ) : (string) $remaining ) . '</strong></p>';
		if ( 0 === $remaining ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$request = wp_generate_uuid4();
		$basis   = FulfillmentStore::basis( $kind, $order, $item, $used );
		$nonce   = wp_create_nonce( self::nonceAction( $order->get_id(), $item->get_id(), $kind, $request, $basis ) );
		foreach ( array(
			'action'     => 'tytj_fulfillment',
			'order_id'   => $order->get_id(),
			'line_id'    => $item->get_id(),
			'kind'       => $kind,
			'request_id' => $request,
			'basis'      => $basis,
			'_wpnonce'   => $nonce,
		) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		$date_label = $receipt ? __( 'Receipt date (Japan)', 'tystudio-japanese-tax-and-store-records' ) : __( 'Delivery date (Japan)', 'tystudio-japanese-tax-and-store-records' );
		$unit_label = $receipt ? __( 'Amount received (JPY)', 'tystudio-japanese-tax-and-store-records' ) : __( 'Quantity delivered', 'tystudio-japanese-tax-and-store-records' );
		$button     = $receipt ? __( 'Confirm receipt', 'tystudio-japanese-tax-and-store-records' ) : __( 'Confirm delivery', 'tystudio-japanese-tax-and-store-records' );
		echo '<label>' . esc_html( $date_label ) . ' <input type="date" name="day" required max="' . esc_attr( $today ) . '"></label> ';
		echo '<label>' . esc_html( $unit_label ) . ' <input type="number" inputmode="numeric" name="value" min="1" step="1" max="' . esc_attr( (string) $remaining ) . '" required></label> ';
		$note = 'tytj-permanent-' . $item->get_id() . '-' . $kind;
		echo '<button class="button" type="submit" aria-describedby="' . esc_attr( $note ) . '">' . esc_html( $button ) . '</button> ';
		echo '<span class="description" id="' . esc_attr( $note ) . '">' . esc_html__( 'Once recorded, an entry cannot be deleted.', 'tystudio-japanese-tax-and-store-records' ) . '</span></form>';
	}

	private static function history_table( array $rows, array $items, int $order_id ): void {
		if ( ! $rows ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recorded entries', 'tystudio-japanese-tax-and-store-records' ) . '</h2><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Order line', 'tystudio-japanese-tax-and-store-records' ), __( 'Event', 'tystudio-japanese-tax-and-store-records' ), __( 'Date in Japan', 'tystudio-japanese-tax-and-store-records' ), __( 'Quantity or amount', 'tystudio-japanese-tax-and-store-records' ), __( 'Recorded by', 'tystudio-japanese-tax-and-store-records' ), __( 'Recorded at (Japan time)', 'tystudio-japanese-tax-and-store-records' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$more = count( $rows ) > FulfillmentStore::PAGE_SIZE;
		if ( $more ) {
			array_pop( $rows );
		}
		foreach ( $rows as $row ) {
			$line  = $items[ (int) $row['line_id'] ] ?? null;
			/* translators: %s: order line item ID. */
			$name  = $line ? $line->get_name( 'edit' ) : sprintf( __( 'Line #%s', 'tystudio-japanese-tax-and-store-records' ), (string) $row['line_id'] );
			$event = 'receipt' === $row['kind'] ? _x( 'Receipt', 'fulfillment event', 'tystudio-japanese-tax-and-store-records' ) : __( 'Delivery', 'tystudio-japanese-tax-and-store-records' );
			$user  = get_userdata( (int) $row['user_id'] );
			$actor = ( $user ? $user->display_name . ' ' : '' ) . '#' . $row['user_id'];
			echo '<tr>';
			$units = 'receipt' === $row['kind'] ? Yen::format( (string) $row['units'] ) : (string) $row['units'];
			foreach ( array( $name, $event, JapanTime::day( $row['occurred_date_jst'] ), $units, $actor, JapanTime::format( $row['recorded_at'] ) ) as $value ) {
				echo '<td>' . esc_html( (string) $value ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( $more ) {
			$last = end( $rows );
			echo '<p><a href="' . esc_url( self::url( $order_id, array( 'before' => $last['id'] ) ) ) . '">' . esc_html__( 'Older entries', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}
}
