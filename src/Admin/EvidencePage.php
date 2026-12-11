<?php
/**
 * Display the shop's recorded tax allocations in the authorized WooCommerce order screen.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DomainException;
use Throwable;
use TYStudio\TaxJP\Evidence\OrderEvidence;
use WC_Order;
use TYStudio\TaxJP\Http\Request;

final class EvidencePage {
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'render' ) );
		add_action( 'admin_post_tytj_evidence_review', array( self::class, 'handle' ) );
	}

	public static function nonceAction( int $orderId, string $basis ): string {
		return 'tytj_evidence_review_' . get_current_blog_id() . '_' . $orderId . '_' . $basis;
	}

	public static function submit( array $input, string $method ): WC_Order {
		$id    = $input['order_id'] ?? null;
		$basis = $input['basis'] ?? null;
		if ( 'POST' !== $method || ! is_string( $id ) || (string) (int) $id !== $id || (int) $id < 1 || ! current_user_can( 'edit_shop_order', (int) $id )
			|| ! is_string( $basis ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $basis )
			|| ! is_string( $input['_wpnonce'] ?? null ) || ! wp_verify_nonce( sanitize_text_field( $input['_wpnonce'] ), self::nonceAction( (int) $id, $basis ) ) ) {
			throw new DomainException( 'Forbidden.' );
		}
		$order = wc_get_order( (int) $id );
		if ( ! $order instanceof WC_Order || ! OrderEvidence::canRecord( $order ) ) {
			throw new DomainException( 'Unavailable order.' );
		}
		OrderEvidence::onReview( $order, $basis );
		return $order;
	}

	public static function handle(): void {
		try {
			$order = self::submit( Request::form(
					array(
						'order_id' => Request::TOKEN,
						'basis'    => Request::TOKEN,
					)
				), Request::method() );
		} catch ( DomainException $error ) {
			if ( 'stale' === $error->getMessage() ) {
				wp_die( esc_html__( 'The order changed. Reopen its tax evidence and review the lines again.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 409 ) );
				return;
			}
			wp_die( esc_html__( 'You cannot edit this order.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return;
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'The records could not be accessed. Check the database and the order history before retrying.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 503 ) );
			return;
		}
		wp_safe_redirect( $order->get_edit_order_url(), 303 );
		exit;
	}

	public static function render( $order ): void {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) || ! OrderEvidence::canRecord( $order ) ) {
			return;
		}
		echo '<section><h3>' . esc_html__( 'Tax evidence for this order', 'tystudio-japanese-tax-and-store-records' ) . '</h3>';
		try {
			$rows    = OrderEvidence::read( $order->get_id() );
			$missing = OrderEvidence::pending( $order->get_id() );
		} catch ( Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The records could not be accessed. Check the database and the order history before retrying.', 'tystudio-japanese-tax-and-store-records' ) . '</p></section>';
			return;
		}
		echo '<p>' . esc_html__( 'These are the amounts and tax rates saved by WooCommerce. This plugin has no legal rate determination or Q&A reference for these observations.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Order line', 'tystudio-japanese-tax-and-store-records' ), __( 'Recorded at (Japan time)', 'tystudio-japanese-tax-and-store-records' ), __( 'Tax category', 'tystudio-japanese-tax-and-store-records' ), __( 'Saved tax allocations', 'tystudio-japanese-tax-and-store-records' ) ) as $label ) {
				echo '<th scope="col">' . esc_html( $label ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$facts  = $row['inputs'];
				$source = 'wc_checkout' === $row['reason_code'] ? __( 'At checkout', 'tystudio-japanese-tax-and-store-records' ) : __( 'Later order review', 'tystudio-japanese-tax-and-store-records' );
				echo '<tr><th scope="row">' . esc_html( self::line( $order, (string) $row['line_key'] ) ) . '</th><td>' . esc_html( JapanTime::format( $row['resolved_at'] ) ) . '<br>' . esc_html( $source ) . '</td><td>';
				self::classification( $facts );
				echo '</td><td>';
				self::taxes( $order, $facts );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $missing ) {
			echo '<p>' . esc_html__( 'Some lines have no captured evidence. You can record the order as it appears now, with the current review time.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			echo '<ul>';
			foreach ( $missing as $line_id => $facts ) {
				echo '<li>' . esc_html( self::line( $order, (string) $line_id ) ) . ' · ' . esc_html( Yen::format( is_scalar( $facts['total'] ) ? (string) $facts['total'] : null, (string) $facts['currency'] ) );
				echo '<br>';
				self::classification( $facts );
				self::taxes( $order, $facts );
				echo '</li>';
			}
			echo '</ul>';
			// WooCommerce has an enclosing order-edit form. Submit only our controls
			// via their own form, attached outside that form in the admin footer.
			$form = 'tytj-evidence-' . $order->get_id();
			// Recording cannot supply a tax category that checkout did not save, so say so where the button is.
			$uncategorised = array_filter( $missing, static fn( array $facts ): bool => ! is_string( $facts['category'] ?? null ) || ! isset( self::categories()[ $facts['category'] ] ) );
			$help          = 'tytj-evidence-help-' . $order->get_id();
			echo '<button type="submit" class="button" form="' . esc_attr( $form ) . '"' . ( $uncategorised ? ' aria-describedby="' . esc_attr( $help ) . '"' : '' ) . '>' . esc_html__( 'Record missing lines now', 'tystudio-japanese-tax-and-store-records' ) . '</button>';
			if ( $uncategorised ) {
				echo '<p class="description" id="' . esc_attr( $help ) . '">' . esc_html__( 'This records the amounts and tax rates WooCommerce has saved, as they are now. It does not add a tax category, so it does not make documents available for this order.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
			$id    = $order->get_id();
			$basis = OrderEvidence::basis( $missing );
			add_action(
				'admin_footer',
				static function () use ( $id, $form, $basis ): void {
					echo '<form method="post" id="' . esc_attr( $form ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tytj_evidence_review">';
					echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $id ) . '">';
					echo '<input type="hidden" name="basis" value="' . esc_attr( $basis ) . '">';
					wp_nonce_field( self::nonceAction( $id, $basis ), '_wpnonce', false );
					echo '</form>';
				}
			);
		}
		echo '</section>';
	}

	/** The tax categories a line can have recorded, by key. */
	private static function categories(): array {
		return array(
			'standard'     => __( 'Standard rate', 'tystudio-japanese-tax-and-store-records' ),
			'reduced_food' => __( 'Reduced-rate food', 'tystudio-japanese-tax-and-store-records' ),
			'newspaper'    => __( 'Newspaper', 'tystudio-japanese-tax-and-store-records' ),
			'exempt'       => __( 'Exempt', 'tystudio-japanese-tax-and-store-records' ),
			'nontaxable'   => __( 'Nontaxable', 'tystudio-japanese-tax-and-store-records' ),
			'outside'      => __( 'Outside the scope of tax', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function classification( array $facts ): void {
		$categories = self::categories();
		$types      = array(
			'normal'       => __( 'Ordinary sale', 'tystudio-japanese-tax-and-store-records' ),
			'mail_order'   => __( 'Mail order', 'tystudio-japanese-tax-and-store-records' ),
			'subscription' => __( 'Subscription', 'tystudio-japanese-tax-and-store-records' ),
		);
		$unknown    = __( 'Not recorded', 'tystudio-japanese-tax-and-store-records' );
		/* translators: %s: tax category recorded for the line. */
		echo esc_html( sprintf( __( 'Tax category: %s', 'tystudio-japanese-tax-and-store-records' ), $categories[ $facts['category'] ] ?? $unknown ) ) . '<br>';
		/* translators: %s: transaction type recorded for the line. */
		echo esc_html( sprintf( __( 'Transaction type: %s', 'tystudio-japanese-tax-and-store-records' ), $types[ $facts['transaction_type'] ] ?? $unknown ) );
	}

	/** The name of an order line as the order shows it, or its line number when the line is gone. */
	private static function line( WC_Order $order, string $key ): string {
		$item = (string) (int) $key === $key ? $order->get_item( (int) $key ) : false;
		/* translators: %s: order line item ID. */
		return $item instanceof \WC_Order_Item && '' !== $item->get_name() ? $item->get_name() : sprintf( __( 'Line #%s', 'tystudio-japanese-tax-and-store-records' ), $key );
	}

	private static function taxes( WC_Order $order, array $facts ): void {
		$missing = __( 'Not recorded', 'tystudio-japanese-tax-and-store-records' );
		if ( ! $facts['rates'] ) {
			echo esc_html( $missing );
			return;
		}
		echo '<ul>';
		foreach ( $facts['rates'] as $rate ) {
			$labels = array();
			foreach ( $rate['tax_items'] as $tax ) {
				$percent  = null === $tax['rate_percent'] ? $missing : $tax['rate_percent'] . '%';
				$item     = $order->get_item( (int) ( $tax['order_tax_item_id'] ?? 0 ) );
				$name     = $item instanceof \WC_Order_Item_Tax ? trim( (string) $item->get_label() ) : '';
				$labels[] = '' === $name ? $percent : sprintf(
					/* translators: 1: tax rate percent, 2: tax rate name in WooCommerce. */
					__( '%1$s — %2$s', 'tystudio-japanese-tax-and-store-records' ),
					$percent,
					$name
				);
			}
			$amount = null === $rate['total'] ? $missing : Yen::format( (string) $rate['total'], (string) $facts['currency'] );
			$label  = implode( ', ', $labels );
			/* translators: 1: tax rate, for example "8% (Consumption tax)", 2: tax of the line after discounts. */
			echo '<li>' . esc_html( sprintf( __( '%1$s: tax %2$s', 'tystudio-japanese-tax-and-store-records' ), '' === $label ? $missing : $label, $amount ) ) . '</li>';
		}
		echo '</ul>';
	}
}
