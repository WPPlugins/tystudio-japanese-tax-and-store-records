<?php
/** Issue, retrieve and print private WooCommerce documents. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Admin;

use DateTimeZone;
use DomainException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Documents\DocumentData;
use TYStudio\TaxJP\Documents\DocumentHtml;
use TYStudio\TaxJP\Documents\DocumentProblem;
use TYStudio\TaxJP\Documents\DocumentStore;
use WC_Order;
use TYStudio\TaxJP\Http\Request;

final class DocumentsPage {
	private const SLUG = 'tytj-documents';
	/** The confirmations a redirect may ask the screen to show, each bound to a nonce in the same URL. */
	private const NOTICES = array( 'issued', 'reissued', 'settings' );
	/** Order lines whose missing category was already noted on the order during this request. */
	private static array $noted = array();
	/** The HTML elements a refusal message may contain. Its text is escaped when the message is built. */
	private const MESSAGE_HTML = array(
		'p'  => array(),
		'ol' => array(),
		'li' => array(),
		'a'  => array( 'href' => true ),
	);
	/**
	 * The submission this request refused, shown on the screen: the escaped message, the operation, the
	 * form it came from, the order, the fields the message is about and the values it carried.
	 *
	 * @var array{html:string,op:string,form:string,order:int,fields:list<string>,typed:array<string,mixed>|null}|null
	 */
	private static ?array $refused = null;
	/** The form being printed, "settings" or "issue", so that only its fields are marked as refused. */
	private static string $printing = '';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_tytj_print_document', array( self::class, 'printDocument' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'orderLink' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'buyerLinks' ) );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'emailBreakdown' ), 10, 3 );
	}

	private static function store(): DocumentStore {
		global $wpdb;
		return new DocumentStore( $wpdb, new Clock() ); }
	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'admin.php' ) ); }
	private static function id( mixed $raw ): int {
		return is_string( $raw ) && ctype_digit( $raw ) && (string) (int) $raw === $raw ? (int) $raw : 0;
	}
	private static function staff( int $order ): bool {
		return $order > 0 && current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_shop_order', $order ); }
	private static function settings_allowed(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ); }

	/** A whole-yen amount for people to read: "1,080円" in Japanese. Another value is shown as saved. */
	private static function yen( mixed $amount ): string {
		try {
			/* translators: %s: whole-yen amount with thousands separators. */
			return sprintf( __( '%s yen', 'tystudio-japanese-tax-and-store-records' ), number_format( DocumentData::yen( $amount ) ) );
		} catch ( DomainException $error ) {
			return is_scalar( $amount ) ? (string) $amount : '';
		}
	}

	/** Translated sentences in one paragraph: Japanese puts no space after 。. */
	private static function sentences( string ...$parts ): string {
		return implode( str_starts_with( determine_locale(), 'ja' ) ? '' : ' ', $parts );
	}

	/** Today in Japan, the last day a document may carry. */
	private static function today(): string {
		return ( new Clock() )->now()->setTimezone( new DateTimeZone( 'Asia/Tokyo' ) )->format( 'Y-m-d' );
	}

	public static function menu(): void {
		$title = __( 'Order documents', 'tystudio-japanese-tax-and-store-records' );
		$hook  = add_submenu_page( 'ty-tax-jp', $title, $title, 'edit_shop_orders', self::SLUG, array( self::class, 'screen' ) );
		if ( is_string( $hook ) && '' !== $hook ) {
			// The forms post to this screen, so that a refused submission is shown here with its values.
			add_action( 'load-' . $hook, array( self::class, 'save' ) );
		}
	}

	public static function orderLink( $order ): void {
		if ( $order instanceof WC_Order && self::staff( $order->get_id() ) ) {
			echo '<p><a class="button" href="' . esc_url( self::url( array( 'order_id' => $order->get_id() ) ) ) . '">' . esc_html__( 'Order documents', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
	}

	private static function nonce( string $op, int $order, int $doc ): string {
		return implode( '|', array( 'tytj_documents', get_current_blog_id(), $op, $order, $doc ) );
	}

	private static function notice_action( string $notice, int $order ): string {
		return implode( '|', array( 'tytj_documents_notice', get_current_blog_id(), $notice, $order ) );
	}

	/** The screen to return to after a change, with a confirmation it verifies before showing it. */
	private static function done( string $notice, int $order ): string {
		$args = array(
			'tytj_notice'       => $notice,
			'tytj_notice_check' => wp_create_nonce( self::notice_action( $notice, $order ) ),
		);
		return self::url( $order ? array( 'order_id' => $order ) + $args : $args );
	}

	/** A form that posts to this screen. The fields that name it are bound to its nonce. */
	private static function open_form( string $op, int $order = 0, int $doc = 0 ): void {
		echo '<form method="post" action="' . esc_url( self::url( $order ? array( 'order_id' => $order ) : array() ) ) . '">';
		foreach ( array(
			'op'       => $op,
			'order_id' => $order,
			'doc'      => $doc,
		) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">'; }
		wp_nonce_field( self::nonce( $op, $order, $doc ) );
	}

	/**
	 * One labelled input. Help text, when given, follows the field and is linked to it. Fields with help
	 * appear once per page, so the help is identified by the field name.
	 *
	 * @param array<string,string> $attributes Further attributes such as max.
	 */
	private static function field( string $name, string $label, string $value = '', string $type = 'text', bool $required = false, string $help = '', array $attributes = array() ): void {
		$help_id = 'tytj-help-' . $name;
		echo '<p><label>' . esc_html( $label ) . ' <input name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"' . ( $required ? ' required' : '' );
		foreach ( $attributes as $attribute => $content ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $content ) . '"'; }
		self::described( $name, '' !== $help ? $help_id : '' );
		echo '></label></p>';
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $help_id ) . '">' . esc_html( $help ) . '</p>'; }
	}

	/** Whether the refusal shown on this screen is about this field of the form being printed. */
	private static function refused_field( string $name ): bool {
		return null !== self::$refused && '' !== self::$printing && self::$printing === self::$refused['form'] && in_array( $name, self::$refused['fields'], true );
	}

	/** Prints the attributes that connect a field to its help and to the refusal message about it. */
	private static function described( string $name, string $help_id ): void {
		$ids = '' !== $help_id ? array( $help_id ) : array();
		if ( self::refused_field( $name ) ) {
			$ids[] = 'tytj-doc-error';
			echo ' aria-invalid="true"';
		}
		if ( $ids ) {
			echo ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"'; }
	}

	private static function select( string $name, string $label, array $choices, string $chosen = '' ): void {
		echo '<p><label>' . esc_html( $label ) . ' <select name="' . esc_attr( $name ) . '"';
		self::described( $name, '' );
		echo '>';
		foreach ( $choices as $key => $title ) {
			echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $chosen, false ) . '>' . esc_html( $title ) . '</option>'; }
		echo '</select></label></p>';
	}

	private static function roundings(): array {
		return array(
			'floor'   => __( 'Round down', 'tystudio-japanese-tax-and-store-records' ),
			'half_up' => __( 'Round to nearest', 'tystudio-japanese-tax-and-store-records' ),
			'ceil'    => __( 'Round up', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function rounding( string $selected ): void {
		self::select( 'rounding', __( 'Rounding per rate', 'tystudio-japanese-tax-and-store-records' ), self::roundings(), $selected );
	}

	/**
	 * The document settings. After a refused save they are open and show the values that were sent,
	 * with the revision they were based on, so that a change made elsewhere meanwhile is still detected.
	 */
	private static function profile_form( array $profile ): void {
		$refused = null !== self::$refused && 'settings' === self::$refused['form'];
		$typed   = $refused ? self::$refused['typed'] : null;
		$values  = is_array( $typed ) ? $typed + $profile : $profile;
		self::$printing = 'settings';
		echo '<details' . ( $refused ? ' open' : '' ) . '><summary>' . esc_html__( 'Document settings', 'tystudio-japanese-tax-and-store-records' ) . '</summary><p>' . esc_html__( 'This plugin does not replace tax judgment. Consult a tax professional about individual circumstances.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<p>' . esc_html__( 'National Tax Agency invoice Q&A', 'tystudio-japanese-tax-and-store-records' ) . '</p><ul>';
		foreach ( array(
			'54' => __( 'Q54 · Qualified invoice details', 'tystudio-japanese-tax-and-store-records' ),
			'57' => __( 'Q57 · Rounding per rate', 'tystudio-japanese-tax-and-store-records' ),
			'60' => __( 'Q60 · Qualified credit note details', 'tystudio-japanese-tax-and-store-records' ),
			'61' => __( 'Q61 · Original transaction date', 'tystudio-japanese-tax-and-store-records' ),
		) as $question => $name ) {
			echo '<li><a href="' . esc_url( 'https://www.nta.go.jp/taxes/shiraberu/zeimokubetsu/shohi/keigenzeiritsu/pdf/qa/' . $question . '.pdf' ) . '">' . esc_html( $name ) . '</a></li>';
		}
		echo '</ul>';
		self::open_form( 'settings' );
		echo '<input type="hidden" name="revision" value="' . (int) $values['revision'] . '">';
		self::field( 'issuer', __( 'Issuer', 'tystudio-japanese-tax-and-store-records' ), (string) $values['issuer'], 'text', true );
		self::field( 'registration', __( 'Issuer registration number', 'tystudio-japanese-tax-and-store-records' ), (string) $values['registration'] );
		self::rounding( (string) $values['rounding'] );
		echo '<fieldset><legend>' . esc_html__( 'Available document types', 'tystudio-japanese-tax-and-store-records' ) . '</legend>';
		foreach ( DocumentHtml::titles() as $key => $name ) {
			echo '<p><label><input type="checkbox" name="enabled[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, (array) $values['enabled'], true ), true, false ) . '> ' . esc_html( $name ) . '</label></p>'; }
		echo '</fieldset><button class="button">' . esc_html__( 'Save settings', 'tystudio-japanese-tax-and-store-records' ) . '</button></form></details>';
		self::$printing = '';
	}

	/**
	 * The name an order was placed under, for the recipient field: family name first for a Japanese
	 * address, followed by the honorific the buyer chose at checkout ("山田 花子 様", "例商事株式会社 御中").
	 * The honorific is part of the pre-filled text only; staff can change it before issuing.
	 *
	 * @return array{name:string,honorific:bool}
	 */
	private static function addressee( WC_Order $order, string $group ): array {
		$shipping = 'shipping' === $group;
		$first    = $shipping ? $order->get_shipping_first_name( 'edit' ) : $order->get_billing_first_name( 'edit' );
		$last     = $shipping ? $order->get_shipping_last_name( 'edit' ) : $order->get_billing_last_name( 'edit' );
		$company  = trim( $shipping ? $order->get_shipping_company( 'edit' ) : $order->get_billing_company( 'edit' ) );
		$country  = $shipping ? $order->get_shipping_country( 'edit' ) : $order->get_billing_country( 'edit' );
		$name     = 'JP' === $country ? trim( $last . ' ' . $first ) : trim( $shipping ? $order->get_formatted_shipping_full_name() : $order->get_formatted_billing_full_name() );
		$title    = $order->get_meta( '_wc_' . $group . '/tytj/honorific', true, 'edit' );
		if ( 'onchu' === $title && '' !== ( '' !== $company ? $company : $name ) ) {
			return array(
				'name'      => ( '' !== $company ? $company : $name ) . ' 御中',
				'honorific' => true,
			);
		}
		if ( 'sama' === $title && '' !== $name ) {
			return array(
				'name'      => $name . ' 様',
				'honorific' => true,
			);
		}
		return array(
			'name'      => '' !== $company ? $company : $name,
			'honorific' => false,
		);
	}

	/** The day the order was placed, in Japan. */
	private static function order_day( WC_Order $order ): string {
		$created = $order->get_date_created( 'edit' );
		if ( ! $created ) {
			return ''; }
		$day = wp_date( 'Y-m-d', $created->getTimestamp(), new DateTimeZone( 'Asia/Tokyo' ) );
		return is_string( $day ) ? $day : '';
	}

	/**
	 * The form that previews a document. It starts with the names and dates of the order; after a refused
	 * preview or issue it shows the values that were sent instead.
	 */
	private static function issue_form( WC_Order $order, array $profile ): void {
		$types = array_intersect_key( DocumentHtml::titles(), array_flip( $profile['enabled'] ) );
		if ( ! $types ) {
			echo '<p role="status">' . esc_html(
				self::settings_allowed()
				? __( 'No document type is turned on. Select at least one under Available document types in Document settings on this screen.', 'tystudio-japanese-tax-and-store-records' )
				: __( 'No document type is turned on. Ask a shop manager to select one in Document settings on this screen.', 'tystudio-japanese-tax-and-store-records' )
			) . '</p>';
			return; }
		$typed     = null !== self::$refused && 'issue' === self::$refused['form'] && is_array( self::$refused['typed'] ) ? self::$refused['typed'] : array();
		$sent      = static fn( string $key, string $start ): string => is_string( $typed[ $key ] ?? null ) ? $typed[ $key ] : $start;
		$today     = self::today();
		$honorific = __( 'Add the honorific: sama for a person or onchu for an organization.', 'tystudio-japanese-tax-and-store-records' );
		self::$printing = 'issue';
		echo '<h2>' . esc_html__( 'Issue a document', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		self::open_form( 'preview', $order->get_id() );
		self::select( 'type', __( 'Document type', 'tystudio-japanese-tax-and-store-records' ), $types, $sent( 'type', '' ) );
		self::field( 'issuer', __( 'Issuer', 'tystudio-japanese-tax-and-store-records' ), $sent( 'issuer', $profile['issuer'] ), 'text', true );
		self::field( 'registration', __( 'Issuer registration number', 'tystudio-japanese-tax-and-store-records' ), $sent( 'registration', $profile['registration'] ) );
		$buyer = self::addressee( $order, 'billing' );
		self::field( 'recipient', __( 'Recipient', 'tystudio-japanese-tax-and-store-records' ), $sent( 'recipient', $buyer['name'] ), 'text', true, $buyer['honorific'] ? '' : $honorific );
		if ( isset( $types['gift'] ) ) {
			// A gift goes to the shipping address; without one, the buyer is the only name the order has.
			$shipped = $order->has_shipping_address();
			$gift    = self::addressee( $order, $shipped ? 'shipping' : 'billing' );
			$help    = __( 'Used only for a gift delivery note.', 'tystudio-japanese-tax-and-store-records' );
			// Where the starting name came from is said only when the order gave one.
			if ( '' !== $gift['name'] ) {
				$help = $shipped
					? __( 'Used only for a gift delivery note. It starts with the shipping name of this order.', 'tystudio-japanese-tax-and-store-records' )
					: __( 'Used only for a gift delivery note. This order has no shipping address, so it starts with the billing name.', 'tystudio-japanese-tax-and-store-records' );
			}
			self::field( 'gift_recipient', __( 'Recipient on a gift delivery note', 'tystudio-japanese-tax-and-store-records' ), $sent( 'gift_recipient', $gift['name'] ), 'text', false, $gift['honorific'] ? $help : self::sentences( $help, $honorific ) );
		}
		self::field( 'buyer_registration', __( 'Buyer registration number', 'tystudio-japanese-tax-and-store-records' ), $sent( 'buyer_registration', '' ) );
		$day = self::order_day( $order );
		self::field( 'date', __( 'Transaction date', 'tystudio-japanese-tax-and-store-records' ), $sent( 'date', $day > $today ? '' : $day ), 'date', true, '', array( 'max' => $today ) );
		self::select(
			'period_mode',
			__( 'Invoices spanning multiple recorded delivery dates', 'tystudio-japanese-tax-and-store-records' ),
			array(
				'combined' => __( 'One invoice with dated subtotals', 'tystudio-japanese-tax-and-store-records' ),
				'separate' => __( 'Separate invoice for each date', 'tystudio-japanese-tax-and-store-records' ),
			),
			$sent( 'period_mode', '' )
		);
		self::rounding( $sent( 'rounding', $profile['rounding'] ) );
		$refunds = $order->get_refunds();
		if ( $refunds ) {
			$choices = array( '' => '—' );
			foreach ( $refunds as $refund ) {
				$choices[ $refund->get_id() ] = '#' . $refund->get_id() . ' (' . self::yen( $refund->get_amount( 'edit' ) ) . ')'; }
			self::select( 'refund', __( 'Refund for the credit note', 'tystudio-japanese-tax-and-store-records' ), $choices, $sent( 'refund', '' ) );
			self::field( 'return_date', __( 'Return date', 'tystudio-japanese-tax-and-store-records' ), $sent( 'return_date', '' ), 'date', false, '', array( 'max' => $today ) );
		}
		echo '<button class="button button-primary">' . esc_html__( 'Preview before issuing', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
		self::$printing = '';
	}

	/** What the person issuing confirms. Only qualified documents carry registration numbers. */
	private static function confirmation( string $type ): string {
		return match ( $type ) {
			'invoice', 'credit' => __( 'I checked the transaction date, buyer, issuer, registration, and amounts against this order.', 'tystudio-japanese-tax-and-store-records' ),
			'gift' => __( 'I checked the transaction date, recipient, issuer and items against this order.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'I checked the transaction date, recipient, issuer and amounts against this order.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	private static function review( array $post, array $data, string $basis ): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$preview = DocumentHtml::render( $data, __( 'Preview', 'tystudio-japanese-tax-and-store-records' ), 1, self::today() );
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html__( 'Review document', 'tystudio-japanese-tax-and-store-records' ) . '</title></head><body><main><h1>' . esc_html__( 'Review document', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		// srcdoc is parsed twice. Encode existing entities too so escaped item names remain literal inside the frame.
		echo '<iframe sandbox style="width:98%;height:60vh" title="' . esc_attr__( 'Document preview', 'tystudio-japanese-tax-and-store-records' ) . '" srcdoc="' . esc_attr( str_replace( '&', '&amp;', $preview ) ) . '"></iframe>';
		self::open_form( 'issue', $data['order'] );
		foreach ( self::reviewed( $post, $data ) as $field => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '">'; }
		echo '<input type="hidden" name="review" value="' . esc_attr( wp_create_nonce( $basis ) ) . '"><p><label><input type="checkbox" name="confirmed" value="1" required> ' . esc_html( self::confirmation( $data['type'] ) ) . '</label></p><button>' . esc_html__( 'Issue and save copy', 'tystudio-japanese-tax-and-store-records' ) . '</button></form><p><a href="' . esc_url( self::url( array( 'order_id' => $data['order'] ) ) ) . '">' . esc_html__( 'Back to order documents', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></main></body></html>';
	}

	/**
	 * The fields a confirmation posts again: those DocumentData::build() validated for this document type,
	 * taken from its result where it returns them. A gift delivery note has no registration numbers or
	 * rounding, only a credit note names a refund and a return date, and only an invoice has a period layout.
	 */
	private static function reviewed( array $post, array $data ): array {
		$fields = array(
			'type'      => $data['type'],
			'issuer'    => $data['issuer'],
			'recipient' => $data['recipient'],
			'date'      => $post['date'],
		);
		if ( 'gift' === $data['type'] ) {
			return $fields;
		}
		$fields['registration']       = $data['registration'];
		$fields['buyer_registration'] = $data['buyer_registration'];
		$fields['rounding']           = $post['rounding'];
		if ( 'invoice' === $data['type'] ) {
			$fields['period_mode'] = 'separate' === ( $post['period_mode'] ?? '' ) ? 'separate' : 'combined';
		}
		if ( 'credit' === $data['type'] ) {
			$fields['refund']      = (string) $data['refund'];
			$fields['return_date'] = $data['return_date'];
		}
		return $fields;
	}

	private static function print_url( int $id ): string {
		return add_query_arg(
			array(
				'action'   => 'tytj_print_document',
				'doc'      => $id,
				'_wpnonce' => wp_create_nonce( self::nonce( 'print', 0, $id ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** "第2版" in Japanese. */
	private static function version( int $version ): string {
		/* translators: %d: version number of a saved copy of a document, 1 for the original. */
		return sprintf( __( 'Version %d', 'tystudio-japanese-tax-and-store-records' ), $version );
	}

	public static function canRead( array $copy ): bool {
		$id = get_current_user_id();
		if ( $id < 1 ) {
			return false; }
		$data = $copy['data'];
		if ( self::staff( $data['order'] ) ) {
			return true; }
		if ( $id !== $data['owner'] ) {
			return false; }
		return CheckedRead::run(
			static function () use ( $data, $id ): bool {
				$order = wc_get_order( $data['order'] );
				return $order instanceof WC_Order && $id === (int) $order->get_customer_id( 'edit' );
			}
		);
	}

	public static function buyerLinks( $order ): void {
		if ( ! $order instanceof WC_Order || ! get_current_user_id() || get_current_user_id() !== (int) $order->get_customer_id( 'edit' ) ) {
			return; }
		$store = self::store();
		try {
			$rows = $store->search( $order->get_id(), '', self::id( Request::token( 'tytj_doc_before', Request::QUERY ) ) );
			$next = count( $rows ) > 50;
			$docs = array();
			foreach ( array_slice( $rows, 0, 50 ) as $row ) {
				$doc = $store->read( (int) $row['id'] );
				if ( self::canRead( $doc ) ) {
					$docs[] = $doc; }
			}
			if ( $docs ) {
				echo '<h2>' . esc_html__( 'Order documents', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
				foreach ( $docs as $doc ) {
					echo '<li><a href="' . esc_url( self::print_url( $doc['id'] ) ) . '">' . esc_html( DocumentHtml::titles()[ $doc['data']['type'] ] . ' ' . $doc['number'] . ' · ' . self::version( $doc['version'] ) ) . '</a></li>'; }
				echo '</ul>'; }
			if ( $next ) {
				echo '<a href="' . esc_url( add_query_arg( 'tytj_doc_before', $rows[49]['id'], $order->get_view_order_url() ) ) . '">' . esc_html__( 'Older copies', 'tystudio-japanese-tax-and-store-records' ) . '</a>'; }
		} catch ( Throwable $error ) {
			echo '<p>' . esc_html__( 'The document archive could not be read.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
	}

	/** The confirmation a redirect asked for, shown only when its nonce matches this notice and order. */
	private static function notice( int $order_id ): void {
		$notice = Request::key( 'tytj_notice', Request::QUERY );
		if ( ! in_array( $notice, self::NOTICES, true ) || ! Request::verify( self::notice_action( $notice, $order_id ), 'tytj_notice_check', Request::QUERY ) ) {
			return; }
		$messages = array(
			'issued'   => __( 'The document was issued.', 'tystudio-japanese-tax-and-store-records' ),
			'reissued' => __( 'The document was reissued.', 'tystudio-japanese-tax-and-store-records' ),
			'settings' => __( 'Document settings saved.', 'tystudio-japanese-tax-and-store-records' ),
		);
		echo '<div class="notice notice-success"><p role="status">' . esc_html( $messages[ $notice ] ) . '</p></div>';
	}

	/**
	 * The WooCommerce tax classes that leave shipping untaxed although a shipping method charges tax: a tax
	 * rate for Japan (or for every country) in a class WooCommerce may use for shipping has "Shipping"
	 * unticked. WooCommerce then saves no tax on the shipping of orders that take their shipping rate from
	 * that class, and their documents are refused. Read through WooCommerce's own shipping and tax API.
	 *
	 * @return list<string> Names of the tax classes, as WooCommerce shows them.
	 */
	private static function untaxed_shipping_classes(): array {
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() || ! class_exists( '\WC_Shipping_Zones' ) || ! class_exists( '\WC_Tax' ) ) {
			return array(); }
		$methods = array();
		foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
			$methods = array_merge( $methods, (array) ( $zone['shipping_methods'] ?? array() ) ); }
		$methods = array_merge( $methods, ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods( true ) );
		$taxable = array_filter( $methods, static fn( $method ): bool => $method instanceof \WC_Shipping_Method && 'yes' === $method->enabled && 'taxable' === $method->get_instance_option( 'tax_status' ) );
		if ( ! $taxable ) {
			return array(); }
		$classes = array( '' => _x( 'Standard', 'WooCommerce tax class', 'tystudio-japanese-tax-and-store-records' ) );
		foreach ( \WC_Tax::get_tax_rate_classes() as $class ) {
			$classes[ (string) $class->slug ] = (string) $class->name; }
		// Like WooCommerce: "inherit" takes the class of the items, any other value names the class itself.
		$setting = get_option( 'woocommerce_shipping_tax_class' );
		if ( 'inherit' !== $setting ) {
			$chosen  = is_string( $setting ) ? $setting : '';
			$classes = array_intersect_key( $classes, array( $chosen => true ) ); }
		$found = array();
		foreach ( $classes as $slug => $name ) {
			foreach ( \WC_Tax::get_rates_for_tax_class( (string) $slug ) as $rate ) {
				if ( in_array( (string) $rate->tax_rate_country, array( 'JP', '' ), true ) && '1' !== (string) $rate->tax_rate_shipping ) {
					$found[] = $name;
					break;
				}
			}
		}
		return $found;
	}

	/** Warns before orders arrive when WooCommerce would leave shipping untaxed. Shown to those who manage the shop. */
	private static function shipping_tax_notice(): void {
		try {
			$classes = self::untaxed_shipping_classes();
		} catch ( Throwable $error ) {
			// A warning must never stop the screen.
			return;
		}
		if ( ! $classes ) {
			return; }
		/* translators: %s: names of WooCommerce tax classes. */
		$gap = sprintf( __( 'Some orders may be saved without tax on shipping, and this plugin then cannot issue documents with amounts for them. A shipping method charges tax, but a tax rate for Japan in the WooCommerce tax class “%s” does not have “Shipping” ticked.', 'tystudio-japanese-tax-and-store-records' ), self::names( $classes ) );
		$how = __( 'Shipping is taxed with the rates of the tax class chosen in “Shipping tax class”, or with “Shipping tax class based on cart items”, the rates of the tax class of the items. If shipping should be taxed, tick “Shipping” for that rate in WooCommerce → Settings → Tax.', 'tystudio-japanese-tax-and-store-records' );
		echo '<div class="notice notice-warning"><p role="status">' . esc_html( self::sentences( $gap, $how ) ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=tax' ) ) . '">' . esc_html__( 'Open the WooCommerce tax settings', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></div>';
	}

	/** The step before a reissue: what will be saved, and a separate form that does it. */
	private static function reissue_review( DocumentStore $store, int $id ): void {
		try {
			$copy = $store->read( $id );
		} catch ( Throwable $error ) {
			$copy = null;
		}
		$order = is_array( $copy ) ? (int) $copy['data']['order'] : 0;
		if ( ! is_array( $copy ) || ! self::staff( $order ) || ! isset( DocumentHtml::titles()[ $copy['data']['type'] ] ) ) {
			echo '<p role="alert">' . esc_html__( 'This copy is unavailable.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return; }
		echo '<section aria-labelledby="tytj-reissue-title"><h2 id="tytj-reissue-title">' . esc_html__( 'Review the reissue', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		echo '<p>' . esc_html( $copy['number'] . ' · ' . DocumentHtml::titles()[ $copy['data']['type'] ] . ' · ' . self::version( $copy['version'] ) ) . '</p>';
		echo '<p>' . esc_html__( 'Reissuing saves a new copy marked “Reissue” with a version number. The original copy stays as it is.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		self::open_form( 'reissue', $order, $id );
		echo '<p><button class="button button-primary">' . esc_html__( 'Confirm and reissue', 'tystudio-japanese-tax-and-store-records' ) . '</button> <a href="' . esc_url( self::url( array( 'order_id' => $order ) ) ) . '">' . esc_html__( 'Cancel', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></form></section>';
	}

	public static function screen(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
			return; }
		// After a refused submission the screen shows the order it was about, bound to its nonce.
		$refused  = self::$refused;
		$order_id = null !== $refused && 'settings' !== $refused['op'] ? $refused['order'] : self::id( Request::token( 'order_id', Request::QUERY ) );
		$number   = Request::token( 'number', Request::QUERY );
		$reissue  = self::id( Request::token( 'reissue', Request::QUERY ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Order documents', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		if ( null !== $refused ) {
			echo '<div class="notice notice-error" id="tytj-doc-error" role="alert">' . wp_kses( $refused['html'], self::MESSAGE_HTML ) . '</div>';
		} else {
			self::notice( $order_id );
		}
		echo '<p>' . esc_html__( 'To issue a document, use the Order documents button on an order screen, or enter an order ID and choose Find documents.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		try {
			$store = self::store();
			if ( $reissue && null === $refused ) {
				self::reissue_review( $store, $reissue ); }
			$profile = $store->profile();
			if ( self::settings_allowed() ) {
				self::shipping_tax_notice();
				self::profile_form( $profile ); }
			echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
			self::field( 'order_id', __( 'Order ID', 'tystudio-japanese-tax-and-store-records' ), $order_id ? (string) $order_id : '', 'number' );
			self::field( 'number', __( 'Document number', 'tystudio-japanese-tax-and-store-records' ), $number );
			echo '<button class="button">' . esc_html__( 'Find documents', 'tystudio-japanese-tax-and-store-records' ) . '</button></form>';
			if ( $order_id && ! self::staff( $order_id ) ) {
				throw new DomainException( 'permission' ); }
			if ( $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof WC_Order ) {
					throw new DomainException( 'order' ); }
				self::issue_form( $order, $profile );
			}
			$rows = $store->search( $order_id, $number, self::id( Request::token( 'before', Request::QUERY ) ) );
			echo '<h2>' . esc_html__( 'Issued copies', 'tystudio-japanese-tax-and-store-records' ) . '</h2><ul>';
			foreach ( array_slice( $rows, 0, 50 ) as $row ) {
				$oid = (int) $row['order_id'];
				if ( ! self::staff( $oid ) || ! isset( DocumentHtml::titles()[ $row['doc_type'] ] ) ) {
					continue; }
				/* translators: %s: date and time in Japan time. */
				$issued = sprintf( __( '%s (Japan time)', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $row['issued_at'] ) );
				echo '<li><a href="' . esc_url( self::print_url( (int) $row['id'] ) ) . '">' . esc_html( $row['doc_number'] . ' · ' . DocumentHtml::titles()[ $row['doc_type'] ] . ' · ' . self::version( (int) $row['version'] ) . ' · ' . $issued ) . '</a> ';
				/* translators: %s: document number. */
				$label = sprintf( __( 'Reissue %s', 'tystudio-japanese-tax-and-store-records' ), $row['doc_number'] );
				echo '<a class="button" href="' . esc_url(
					self::url(
						array(
							'order_id' => $oid,
							'reissue'  => (int) $row['id'],
						)
					)
				) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Reissue', 'tystudio-japanese-tax-and-store-records' ) . '</a></li>';
			}
			echo '</ul>';
			if ( count( $rows ) > 50 ) {
				echo '<a href="' . esc_url(
					self::url(
						array(
							'before'   => $rows[49]['id'],
							'number'   => $number,
							'order_id' => $order_id,
						)
					)
				) . '">' . esc_html__( 'Older copies', 'tystudio-japanese-tax-and-store-records' ) . '</a>'; }
		} catch ( Throwable $error ) {
			$wrong_order = $error instanceof DomainException && in_array( $error->getMessage(), array( 'permission', 'order' ), true );
			echo '<p role="alert">' . esc_html(
				$wrong_order
				? __( 'No order with this ID is available to you. Check the order ID.', 'tystudio-japanese-tax-and-store-records' )
				: __( 'The document archive could not be read.', 'tystudio-japanese-tax-and-store-records' )
			) . '</p>'; }
		echo '</div>';
	}

	/**
	 * Runs on this screen's load hook, before anything is printed. A POST is saved and redirected, shown
	 * as its review page, or refused: then status 422 is set and the screen shows why, above the form
	 * with the values that were sent.
	 */
	public static function save(): void {
		self::$refused = null;
		if ( Request::posted() && self::handle() ) {
			// The review page is a whole document of its own.
			exit;
		}
	}

	/**
	 * Handles one POST of this screen. Returns true when it printed the review page. The capability and
	 * the nonce, bound to the operation, order and copy, are checked before any other field is read; a
	 * failure stops with 403 and nothing is written.
	 */
	public static function handle(): bool {
		self::$refused = null;
		// Only the fields that name the form are read before its nonce is verified.
		$keys     = Request::posted() ? Request::fields( array_fill_keys( array( 'op', 'order_id', 'doc' ), Request::TOKEN ) ) : null;
		$op       = (string) ( $keys['op'] ?? '' );
		$order_id = self::id( $keys['order_id'] ?? null );
		$doc      = self::id( $keys['doc'] ?? null );
		$verified = null !== $keys && Request::verify( self::nonce( $op, $order_id, $doc ) ) && ( 'settings' === $op ? self::settings_allowed() : self::staff( $order_id ) );
		$post     = $verified ? Request::fields( array_fill_keys( array( 'revision', 'type', 'registration', 'buyer_registration', 'date', 'return_date', 'refund', 'rounding', 'period_mode', 'confirmed' ), Request::TOKEN ) ) : null;
		$enabled  = $verified ? Request::strings( 'enabled', count( DocumentData::TYPES ) ) : null;
		if ( null === $post || null === $enabled ) {
			wp_die(
				esc_html__( 'The form expired or you do not have permission. Reopen Order documents and try again.', 'tystudio-japanese-tax-and-store-records' ),
				'',
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
			return false; }
		$post            = $keys + $post;
		$post['enabled'] = array_values( $enabled );
		// The values shown again if the submission is refused: each read above or below by its own reader.
		$typed   = $post;
		$refused = array();
		// The issuer and recipients are printed on the document as typed, so a name sanitizing would change is refused.
		foreach ( array( 'issuer', 'recipient', 'gift_recipient' ) as $key ) {
			if ( Request::has( $key ) ) {
				$name = Request::text( $key, Request::POST, 640 );
				if ( null === $name ) {
					$refused[]     = $key;
					$typed[ $key ] = Request::token( $key );
					continue;
				}
				$post[ $key ]  = $name;
				$typed[ $key ] = $name;
			}
		}
		$order = null;
		try {
			if ( $refused ) {
				throw new DomainException( 'identity' ); }
			// A gift delivery note is addressed to the person receiving the gift, entered in its own field.
			if ( 'gift' === ( $post['type'] ?? '' ) && isset( $post['gift_recipient'] ) ) {
				$post['recipient'] = $post['gift_recipient'];
			}
			unset( $post['gift_recipient'] );
			$store = self::store();
			if ( 'settings' === $op ) {
				$store->saveProfile( $post );
				$notice = 'settings';
			} else {
				$order = CheckedRead::run( static fn() => wc_get_order( $order_id ) );
				if ( ! $order instanceof WC_Order ) {
					throw new DomainException( 'order' ); }
				if ( 'reissue' === $op ) {
					$store->reissue( $doc, $order );
					$notice = 'reissued';
				} elseif ( in_array( $op, array( 'preview', 'issue' ), true ) && in_array( $post['type'] ?? '', $store->profile()['enabled'], true ) ) {
					if ( 'preview' === $op ) {
						$post['confirmed'] = '1'; }
					$data  = DocumentData::build( $order, $post['type'], $post, new Clock() );
					$basis = 'tytj_doc_review|' . get_current_blog_id() . '|' . hash( 'sha256', json_encode( $data, JSON_THROW_ON_ERROR ) );
					if ( 'preview' === $op ) {
						self::review( $post, $data, $basis );
						return true; }
					if ( ! Request::verify( $basis, 'review' ) ) {
						throw new DomainException( 'stale' ); }
					$store->issue( $data );
					$notice = 'issued';
				} else {
					throw new DomainException( 'order' );
				}
			}
		} catch ( Throwable $error ) {
			self::refuse( $error, $op, $order_id, $order instanceof WC_Order ? $order : null, $post, $typed, $refused );
			return false; }
		wp_safe_redirect( self::done( $notice, $order_id ) );
		exit;
	}

	/**
	 * Keeps a refused submission for the screen: the message, the fields it is about and the values that
	 * were sent. Nothing was written. After a change made elsewhere to the settings, the current settings
	 * are shown instead, so nothing is overwritten unseen.
	 *
	 * @param list<string> $names Name fields whose value was refused as typed.
	 */
	private static function refuse( Throwable $error, string $op, int $order_id, ?WC_Order $order, array $post, array $typed, array $names ): void {
		$code   = $error->getMessage();
		$settle = 'rate_period_settlement' === $code && self::staff( $order_id ) && current_user_can( 'manage_woocommerce' );
		$gift   = 'gift' === ( $typed['type'] ?? '' );
		if ( 'issue' === $op && $gift && isset( $typed['recipient'] ) ) {
			// A confirmed gift delivery note carries the gift recipient as its recipient.
			$typed['gift_recipient'] = $typed['recipient'];
			unset( $typed['recipient'] );
		}
		$fields = match ( $code ) {
			'identity' => 'settings' === $op ? self::refused_settings( $post, $names ) : ( $names ? $names : array( 'issuer', 'recipient', 'gift_recipient' ) ),
			'registration' => array( 'registration', 'buyer_registration' ),
			'date' => self::return_date_missing( $post ) ? array( 'return_date' ) : array( 'date', 'return_date' ),
			'refund' => array( 'refund' ),
			default => array(),
		};
		self::$refused = array(
			'html'   => self::problem( $error, $op, $order, $post ) . ( $settle ? '<p><a href="' . esc_url( SettlementPage::url( $order_id ) ) . '">' . esc_html__( 'Delivery settlement', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>' : '' ),
			'op'     => $op,
			'form'   => 'settings' === $op ? 'settings' : ( in_array( $op, array( 'preview', 'issue' ), true ) ? 'issue' : '' ),
			'order'  => $order_id,
			'fields' => $fields,
			'typed'  => 'settings' === $op && 'stale' === $code ? null : $typed,
		);
		status_header( 422 );
	}

	/**
	 * The document settings fields a refused save is about: the issuer when it was refused as typed or is
	 * empty, the registration number when it is not blank or T followed by 13 digits.
	 *
	 * @param list<string> $names Name fields whose value was refused as typed.
	 * @return list<string>
	 */
	private static function refused_settings( array $post, array $names ): array {
		$fields = array();
		if ( in_array( 'issuer', $names, true ) || '' === trim( (string) ( $post['issuer'] ?? '' ) ) ) {
			$fields[] = 'issuer'; }
		$number = (string) ( $post['registration'] ?? '' );
		if ( '' !== $number && 1 !== preg_match( '/\AT[0-9]{13}\z/', $number ) ) {
			$fields[] = 'registration'; }
		return $fields ? $fields : array( 'issuer', 'registration' );
	}

	/** Whether a credit note was refused only because its return date was left empty. */
	private static function return_date_missing( array $post ): bool {
		if ( 'credit' !== ( $post['type'] ?? '' ) || '' !== trim( (string) ( $post['return_date'] ?? '' ) ) ) {
			return false; }
		try {
			DocumentData::day( $post['date'] ?? null, new Clock() );
			return true;
		} catch ( DomainException $error ) {
			return false;
		}
	}

	/** Several names of order lines in one sentence: at most five, then how many more. */
	private static function names( array $names ): string {
		$shown = array_slice( $names, 0, 5 );
		$text  = wp_sprintf( '%l', $shown );
		if ( count( $names ) > count( $shown ) ) {
			/* translators: 1: names of order lines, 2: number of further lines. */
			$text = sprintf( __( '%1$s and %2$d more', 'tystudio-japanese-tax-and-store-records' ), $text, count( $names ) - count( $shown ) );
		}
		return $text;
	}

	/**
	 * The message for a refused document operation as escaped HTML paragraphs. For a refusal that has
	 * several causes, the saved order is read again to name the cause and the lines concerned.
	 */
	private static function problem( Throwable $error, string $op, ?WC_Order $order, array $post ): string {
		$code = $error->getMessage();
		$type = (string) ( $post['type'] ?? '' );
		if ( 'identity' === $code && 'settings' === $op ) {
			// Document settings also refuse a malformed registration number under this code.
			return '<p>' . esc_html__( 'Check Document settings. Enter the issuer in up to 640 bytes (about 210 full-width characters), without < or >, or a percent sign (%) directly followed by two characters from 0-9 and A-F, such as EC. Leave the issuer registration number blank or enter T followed by 13 digits.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		if ( 'stale' === $code && 'settings' === $op ) {
			return '<p>' . esc_html__( 'The document settings were changed on another screen while you were editing, so nothing was saved. The current settings are shown. Enter your changes again and save.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		$documents = null !== $order && in_array( $op, array( 'preview', 'issue' ), true ) && in_array( $type, DocumentData::TYPES, true );
		$button    = __( 'Preview before issuing', 'tystudio-japanese-tax-and-store-records' );
		if ( 'refund' === $code && $documents ) {
			try {
				$refunds = (bool) $order->get_refunds();
			} catch ( Throwable $read ) {
				$refunds = true;
			}
			/* translators: %s: label of the button that previews a document, Preview before issuing. */
			$none = __( 'This order has no refund, so a qualified credit note cannot be issued. Record the refund on the WooCommerce order screen, then select “%s” again.', 'tystudio-japanese-tax-and-store-records' );
			/* translators: 1: label of the field that selects the refund, 2: label of the button that previews a document. */
			$pick = __( 'Select a refund of this order in “%1$s”, then select “%2$s” again.', 'tystudio-japanese-tax-and-store-records' );
			return '<p>' . esc_html( $refunds ? sprintf( $pick, __( 'Refund for the credit note', 'tystudio-japanese-tax-and-store-records' ), $button ) : sprintf( $none, $button ) ) . '</p>';
		}
		if ( 'date' === $code && $documents && self::return_date_missing( $post ) ) {
			/* translators: 1: label of the return date field, 2: label of the button that previews a document. */
			$missing = __( 'The return date is missing. Enter “%1$s”, then select “%2$s” again.', 'tystudio-japanese-tax-and-store-records' );
			return '<p>' . esc_html( sprintf( $missing, __( 'Return date', 'tystudio-japanese-tax-and-store-records' ), $button ) ) . '</p>';
		}
		if ( 'classification' === $code && $documents ) {
			return self::classification_problem( DocumentProblem::classification( $order, $type ) );
		}
		if ( 'amount' === $code && $documents ) {
			$mode = DocumentProblem::rounding( $order, $type, $post );
			if ( null !== $mode ) {
				$intro = __( 'The tax amounts saved with this order do not match the selected rounding method.', 'tystudio-japanese-tax-and-store-records' );
				/* translators: %s: name of a rounding method, such as Round to nearest. */
				$fix = sprintf( __( 'They match “%s”. Select that rounding method and preview again.', 'tystudio-japanese-tax-and-store-records' ), self::roundings()[ $mode ] );
				return '<p>' . esc_html( self::sentences( $intro, $fix ) ) . '</p>';
			}
		}
		$message = match ( $code ) {
			'amount' => __( 'The totals, tax amounts or refunds saved with this order do not add up to its lines. Check the order total and the refunds on the WooCommerce order screen.', 'tystudio-japanese-tax-and-store-records' ),
			'classification' => __( 'The tax rates saved with this order do not match the tax rate evidence recorded at purchase or the confirmed rate periods. Check the Purchase tax rate calendar and the Tax evidence for this order box on the order screen.', 'tystudio-japanese-tax-and-store-records' ),
			'currency' => __( 'This order is not in Japanese yen. Documents can be issued only for orders in yen.', 'tystudio-japanese-tax-and-store-records' ),
			'identity' => __( 'Enter the issuer and recipient, each in up to 640 bytes (about 210 full-width characters). They cannot contain < or >, or a percent sign (%) directly followed by two characters from 0-9 and A-F, such as EC. Put a space after the percent sign.', 'tystudio-japanese-tax-and-store-records' ),
			'registration' => __( 'Qualified invoices and qualified credit notes need the issuer’s registration number: T followed by 13 digits. A buyer registration number, if entered, uses the same format. This plugin checks the format only. Confirm the number on the National Tax Agency’s publication site.', 'tystudio-japanese-tax-and-store-records' ),
			'unpaid' => __( 'A receipt needs a paid order. If you recorded receipts, their total must equal the order total, and no delivery settlement may be waiting for funds. Check the order status, Deliveries and receipts, and Delivery settlement.', 'tystudio-japanese-tax-and-store-records' ),
			'delivery' => __( 'The recorded delivery quantities do not match the ordered quantities, or a split delivery has a unit price that is not a whole yen amount. Check Deliveries and receipts.', 'tystudio-japanese-tax-and-store-records' ),
			'date' => __( 'Enter dates up to today in Japan time. For a qualified credit note, the return date cannot be earlier than the transaction date, and items with a recorded delivery need their delivery date as the transaction date.', 'tystudio-japanese-tax-and-store-records' ),
			'rate_period_settlement' => __( 'The delivery falls outside the purchase tax period. Review the delivery date and the difference from the paid amount before issuing.', 'tystudio-japanese-tax-and-store-records' ),
			'stale' => __( 'The reviewed details have changed. Open a fresh preview before issuing.', 'tystudio-japanese-tax-and-store-records' ),
			'issued' => __( 'This original has already been issued. Open its saved copy or select Reissue.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'The document operation could not be completed. Review the order and try again.', 'tystudio-japanese-tax-and-store-records' ),
		};
		return '<p>' . esc_html( $message ) . '</p>';
	}

	/** One message per recognised cause, naming the order lines and what the shop can do next. */
	private static function classification_problem( array $found ): string {
		$names = self::names( $found['names'] );
		$cause = $found['cause'];
		if ( DocumentProblem::NO_CATEGORY === $cause ) {
			// The category of an order line is saved once, at checkout. Neither the product nor the order's evidence box can add it later.
			/* translators: %s: names of order lines. */
			$missing = sprintf( __( '“%s” has no tax category recorded at purchase.', 'tystudio-japanese-tax-and-store-records' ), $names );
			$html    = '<p>' . esc_html( self::sentences( $missing, __( 'The tax category of an order line is recorded only at checkout and cannot be added to the order later, so this plugin cannot issue this document for the order. A gift delivery note can still be issued. If you need another document, prepare it another way.', 'tystudio-japanese-tax-and-store-records' ) ) ) . '</p>'
				. '<p>' . esc_html__( 'So that future orders record it, set the tax category of the product in Product changes and history.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			if ( $found['products'] && self::settings_allowed() ) {
				$link  = add_query_arg(
					array(
						'page'          => 'tytj-product-jobs',
						'tytj_products' => implode( ',', $found['products'] ),
					),
					admin_url( 'admin.php' )
				);
				$html .= '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Set the tax category in Product changes and history', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
			}
			return $html;
		}
		if ( DocumentProblem::UNTAXED_SHIPPING === $cause ) {
			// The settings that decide whether WooCommerce taxes shipping, in the order an owner can check them.
			/* translators: %s: names of shipping charges of the order. */
			$untaxed = sprintf( __( 'WooCommerce saved no tax for the shipping charge “%s”, and nothing else records whether it is taxable, so this plugin cannot issue this document for the order. If you need it, prepare it another way.', 'tystudio-japanese-tax-and-store-records' ), $names );
			$steps   = array(
				__( 'In WooCommerce → Settings → Shipping, open the shipping zone and check that the “Tax status” of the shipping method is “Taxable”.', 'tystudio-japanese-tax-and-store-records' ),
				__( 'In WooCommerce → Settings → Tax, check “Shipping tax class”. With “Shipping tax class based on cart items”, shipping uses the tax rates of the tax class of the items, such as a reduced-rate class for food.', 'tystudio-japanese-tax-and-store-records' ),
				__( 'In the tax rates of that tax class, check that “Shipping” is ticked for the rate that applies to Japan.', 'tystudio-japanese-tax-and-store-records' ),
			);
			return '<p>' . esc_html( $untaxed ) . '</p><p>' . esc_html__( 'For future orders, check these WooCommerce settings in this order:', 'tystudio-japanese-tax-and-store-records' ) . '</p><ol><li>' . implode( '</li><li>', array_map( 'esc_html', $steps ) ) . '</li></ol>';
		}
		$message = match ( $cause ) {
			/* translators: %s: names of the tax lines of the order. */
			DocumentProblem::TAX_LINE => sprintf( __( 'The tax line “%s” of this order does not have exactly one saved tax rate percentage, so this plugin cannot issue a document for the order. If you need one, prepare it another way.', 'tystudio-japanese-tax-and-store-records' ), $names ),
			/* translators: %s: names of order lines. */
			DocumentProblem::SEVERAL_RATES => sprintf( __( '“%s” has more than one tax rate, or a tax rate that is not among the tax lines of this order, so this plugin cannot issue a document for the order. If you need one, prepare it another way. For future orders, check that only one tax rate in the WooCommerce tax settings applies to each tax class.', 'tystudio-japanese-tax-and-store-records' ), $names ),
			/* translators: %s: names of order lines. */
			DocumentProblem::TAXED => sprintf( __( '“%s” was recorded at purchase with a tax category without consumption tax, such as exempt or nontaxable, but WooCommerce charged tax on it. Because the records disagree, this plugin cannot issue a document for the order. If you need one, prepare it another way. For future orders, make the product’s tax category agree with its Tax status and Tax class on the WooCommerce product screen.', 'tystudio-japanese-tax-and-store-records' ), $names ),
			/* translators: %s: names of order lines. */
			DocumentProblem::UNTAXED => sprintf( __( '“%s” was recorded at purchase with a taxable tax category, but WooCommerce saved no tax for it. Because the records disagree, this plugin cannot issue a document for the order. If you need one, prepare it another way. For future orders, check that taxes are enabled in WooCommerce and check the Tax status and Tax class on the WooCommerce product screen.', 'tystudio-japanese-tax-and-store-records' ), $names ),
			/* translators: %s: names of fees of the order. */
			DocumentProblem::UNTAXED_CHARGE => sprintf( __( 'WooCommerce saved no tax for the fee “%s”, and nothing else records whether it is taxable, so this plugin cannot issue this document for the order. If you need it, prepare it another way. For future orders, check the tax setting of the fee in the plugin that adds it.', 'tystudio-japanese-tax-and-store-records' ), $names ),
			DocumentProblem::NOTHING_TAXED => __( 'This order has no line with consumption tax, so a qualified invoice or a qualified credit note cannot be issued. Select another document type, such as a receipt or a delivery note.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'The tax rates saved with this order do not match the tax rate evidence recorded at purchase or the confirmed rate periods. Check the Purchase tax rate calendar and the Tax evidence for this order box on the order screen.', 'tystudio-japanese-tax-and-store-records' ),
		};
		return '<p>' . esc_html( $message ) . '</p>';
	}

	public static function printDocument(): void {
		$id = self::id( Request::token( 'doc', Request::QUERY ) );
		if ( ! $id || ! get_current_user_id() || ! Request::verify( self::nonce( 'print', 0, $id ), '_wpnonce', Request::QUERY ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
			return; }
		try {
			$copy = self::store()->read( $id );
			if ( ! self::canRead( $copy ) ) {
				throw new DomainException( 'permission' ); }
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'This copy is unavailable.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 404 ) );
			return; }
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" );
		echo $copy['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified signed archive; renderer escapes dynamic text and validates styles and images.
		exit;
	}

	/**
	 * Record once on the order that its e-mails go without the tax breakdown because a line has no saved
	 * tax category. The e-mail itself is not changed. The note is private to staff.
	 */
	private static function note_missing_category( WC_Order $order ): void {
		$id = $order->get_id();
		if ( isset( self::$noted[ $id ] ) ) {
			return; }
		self::$noted[ $id ] = true;
		try {
			if ( DocumentProblem::NO_CATEGORY !== DocumentProblem::classification( $order, 'receipt' )['cause'] ) {
				return; }
			$stored = wc_get_order( $id );
			if ( ! $stored instanceof WC_Order || $stored->meta_exists( '_tytj_breakdown_skipped' ) ) {
				return; }
			$stored->update_meta_data( '_tytj_breakdown_skipped', '1' );
			$stored->save_meta_data();
			$stored->add_order_note( __( 'The order e-mail was sent without the tax breakdown by rate, because a line has no tax category recorded at purchase.', 'tystudio-japanese-tax-and-store-records' ) );
		} catch ( Throwable $error ) {
			// A bookkeeping note must never stop an e-mail.
			return;
		}
	}

	public static function emailBreakdown( $order, $admin, $plain ): void {
		if ( ! $order instanceof WC_Order ) {
			return; }
		try {
			$amounts = CheckedRead::run( static fn() => DocumentData::amounts( $order ) );
			$groups  = DocumentData::breakdown( $amounts['lines'], $amounts['taxes'], $amounts['total'], self::store()->profile()['rounding'] );
		} catch ( Throwable $error ) {
			if ( 'classification' === $error->getMessage() ) {
				self::note_missing_category( $order ); }
			return; }
		$categories = TaxPreviewPage::categories();
		$lines      = array( __( 'Tax breakdown by rate', 'tystudio-japanese-tax-and-store-records' ) );
		foreach ( $groups as $key => $group ) {
			if ( null === $group['rate'] ) {
				/* translators: 1: tax category, such as Exempt, 2: amount in yen. */
				$lines[] = sprintf( __( '%1$s items: %2$s', 'tystudio-japanese-tax-and-store-records' ), $categories[ $key ], self::yen( $group['net'] ) );
				continue;
			}
			/* translators: 1: tax rate, such as 8%, 2: amount before tax in yen, 3: consumption tax in yen. */
			$lines[] = sprintf( __( 'Items at %1$s: %2$s before tax, tax %3$s', 'tystudio-japanese-tax-and-store-records' ), $group['rate'] . '%', self::yen( $group['net'] ), self::yen( $group['tax'] ) );
		}
		if ( $plain ) {
			echo "\n" . esc_html( implode( "\n", $lines ) ) . "\n";
		} else {
			echo '<p>';
			foreach ( $lines as $index => $line ) {
				echo ( $index ? '<br>' : '<strong>' ) . esc_html( $line ) . ( $index ? '' : '</strong>' ); }
			echo '</p>'; }
	}
}
