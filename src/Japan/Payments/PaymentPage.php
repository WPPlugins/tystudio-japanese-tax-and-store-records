<?php
/** Domestic payment settings. WooCommerce continues to own its standard gateways. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use DomainException;
use TYStudio\TaxJP\Japan\Checkout;
use TYStudio\TaxJP\Japan\SetupStore;
use TYStudio\TaxJP\Http\Request;

final class PaymentPage {
	private const SLUG  = 'tytj-offline-payments';
	private const FLAGS = array( 'bank', 'postal', 'store', 'cod' );

	/** Field => reason for each field the last submission could not save, shown next to the field. */
	private static array $errors = array();
	/** A message about the whole form: "invalid", "stale" or "storage", or an empty string. */
	private static string $alert = '';
	/** The values the last refused submission carried, shown again in place of the saved settings. */
	private static ?array $typed = null;

	public static function menu(): void {
		if ( ! function_exists( 'WC' ) ) {
			return; }
		$title = __( 'Domestic manual payments', 'tystudio-japanese-tax-and-store-records' );
		$hook  = add_submenu_page( 'ty-tax-jp', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce', self::SLUG, array( self::class, 'screen' ) );
		if ( is_string( $hook ) && '' !== $hook ) {
			// The form posts to its own screen, so that a refused value can be shown next to its field.
			add_action( 'load-' . $hook, array( self::class, 'save' ) );
		}
	}
	private static function revision( array $data ): string {
		return hash( 'sha256', serialize( $data ) ); }
	private static function nonce( string $revision ): string {
		return 'tytj_offline_payments_' . get_current_blog_id() . '_' . $revision; }
	/** The success notice is bound to the settings it saved, so an old or copied link shows nothing. */
	private static function saved_action( string $revision ): string {
		return 'tytj_offline_payments_saved|' . get_current_blog_id() . '|' . $revision; }

	/** The payment method a field belongs to, by the name shown on this screen. */
	private static function method( string $key ): string {
		return match ( PaymentSettings::METHOD_FIELDS[ $key ] ?? '' ) {
			'bank' => __( 'Domestic bank transfer', 'tystudio-japanese-tax-and-store-records' ),
			'postal' => __( 'Postal transfer', 'tystudio-japanese-tax-and-store-records' ),
			'store' => __( 'Pay at the store', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Cash-on-delivery fee', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	/** The message for one refused field: what is wrong and how to fix it. */
	private static function message( string $key, string $reason ): string {
		if ( 'blank' === $reason ) {
			/* translators: %s: name of a payment method on the payment settings screen. */
			return sprintf( __( 'This cannot be left blank while “%s” is turned on.', 'tystudio-japanese-tax-and-store-records' ), self::method( $key ) );
		}
		if ( 'text' === $reason ) {
			return __( 'Enter up to 160 characters without < or >. A percent sign (%) cannot be directly followed by two characters from 0-9 and A-F, such as EC.', 'tystudio-japanese-tax-and-store-records' );
		}
		return match ( $key ) {
			'account' => __( 'Select the WooCommerce bank account.', 'tystudio-japanese-tax-and-store-records' ),
			'kind' => __( 'Select the account type.', 'tystudio-japanese-tax-and-store-records' ),
			'tax' => __( 'Select the tax treatment confirmed by the shop.', 'tystudio-japanese-tax-and-store-records' ),
			'postal_number' => __( 'Enter the postal transfer account number in digits. Use hyphens or spaces only between the digits.', 'tystudio-japanese-tax-and-store-records' ),
			'amount' => __( 'Enter a positive whole-yen fee with up to 14 digits.', 'tystudio-japanese-tax-and-store-records' ),
			'waive_above' => __( 'Enter a whole number of yen with up to 14 digits. Enter 0 to always charge the fee.', 'tystudio-japanese-tax-and-store-records' ),
			'compatible_fees' => __( 'Enter each fee ID on its own line exactly as WooCommerce creates it from the fee name: lowercase letters, digits, hyphens, underscores and percent-encoded characters. This plugin’s cash-on-delivery fee ID cannot be entered here.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Reload this screen and check this setting again.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	/** Prints the attributes that connect a field to its help and to its error message. */
	private static function described( string $key, string $help = '' ): void {
		$ids = array();
		if ( '' !== $help ) {
			$ids[] = $help; }
		if ( isset( self::$errors[ $key ] ) ) {
			$ids[] = 'tytj-pay-' . $key . '-error'; }
		if ( array() !== $ids ) {
			echo ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"'; }
		if ( isset( self::$errors[ $key ] ) ) {
			echo ' aria-invalid="true"'; }
	}
	private static function error( string $key ): void {
		if ( isset( self::$errors[ $key ] ) ) {
			echo '<br><strong class="tytj-field-error" id="' . esc_attr( 'tytj-pay-' . $key . '-error' ) . '">' . esc_html( self::message( $key, self::$errors[ $key ] ) ) . '</strong>';
		}
	}
	private static function input( string $key, string $label, array $data, string $help = '' ): void {
		echo '<p><label for="' . esc_attr( 'tytj-pay-' . $key ) . '">' . esc_html( $label ) . '</label><br><input class="regular-text" type="text" id="' . esc_attr( 'tytj-pay-' . $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $data[ $key ] ) . '" maxlength="160"';
		self::described( $key, $help );
		echo '>';
		self::error( $key );
		echo '</p>';
	}
	private static function check( string $key, string $label, array $data ): void {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( $data[ $key ], true, false );
		self::described( $key );
		echo '> ' . esc_html( $label ) . '</label>';
		self::error( $key );
		echo '</p>';
	}
	/** A select. $groups is a list of option groups, each with a label and value => text choices. */
	private static function choices( string $key, string $label, array $groups, array $data, string $help = '' ): void {
		echo '<p><label for="' . esc_attr( 'tytj-pay-' . $key ) . '">' . esc_html( $label ) . '</label><br><select id="' . esc_attr( 'tytj-pay-' . $key ) . '" name="' . esc_attr( $key ) . '"';
		self::described( $key, $help );
		echo '><option value="">' . esc_html__( 'Select an option', 'tystudio-japanese-tax-and-store-records' ) . '</option>';
		foreach ( $groups as $group ) {
			if ( '' !== $group['label'] ) {
				echo '<optgroup label="' . esc_attr( $group['label'] ) . '">'; }
			foreach ( $group['choices'] as $value => $text ) {
				echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( (string) $data[ $key ], (string) $value, false ) . '>' . esc_html( $text ) . '</option>'; }
			if ( '' !== $group['label'] ) {
				echo '</optgroup>'; }
		}
		echo '</select>';
		self::error( $key );
		echo '</p>';
	}

	public static function screen(): void {
		if ( ! SetupStore::allowed() ) {
			wp_die( esc_html__( 'Permission denied.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) ); }
		$s    = PaymentSettings::read();
		$data = self::$typed ?? $s + array( 'compatible_fees_text' => implode( "\n", $s['compatible_fees'] ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Domestic manual payments', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		if ( null === self::$typed && '' === self::$alert && Request::verify( self::saved_action( self::revision( $s ) ), 'tytj_saved', Request::QUERY ) ) {
			echo '<div class="notice notice-success"><p role="status">' . esc_html__( 'Payment settings saved.', 'tystudio-japanese-tax-and-store-records' ) . '</p></div>';
		}
		$alert = match ( self::$alert ) {
			'stale' => __( 'The settings were changed on another screen while you were editing, so nothing was saved. The current settings are shown. Enter your changes again and save.', 'tystudio-japanese-tax-and-store-records' ),
			'storage' => __( 'The payment settings could not be saved. Reload and check their current values.', 'tystudio-japanese-tax-and-store-records' ),
			'invalid' => __( 'The settings were not saved. Check the messages next to the fields.', 'tystudio-japanese-tax-and-store-records' ),
			default => '',
		};
		if ( '' !== $alert ) {
			echo '<div class="notice notice-error"><p role="alert">' . esc_html( $alert ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'For Japanese shops accepting yen. Confirm payment at the bank, post office or store.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( Checkout::overlaps() ) {
			echo '<p role="status">' . esc_html__( 'Japanized for WooCommerce is active. Its domestic payment settings take precedence.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
		echo '<form action="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '" method="post" novalidate><input type="hidden" name="revision" value="' . esc_attr( self::revision( $s ) ) . '">';
		wp_nonce_field( self::nonce( self::revision( $s ) ) );
		echo '<h2>' . esc_html__( 'Domestic bank transfer', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=bacs' ) ) . '">' . esc_html__( 'Manage WooCommerce bank transfer and accounts', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		self::check( 'bank', __( 'Add branch and account type to the selected WooCommerce bank account', 'tystudio-japanese-tax-and-store-records' ), $data );
		$accounts = array();
		foreach ( PaymentSettings::accounts() as $id => $row ) {
			$accounts[ $id ] = implode( '　', array( $row['bank_name'], $row['account_number'], $row['account_name'] ) ); }
		self::choices(
			'account',
			__( 'WooCommerce bank account', 'tystudio-japanese-tax-and-store-records' ),
			array(
				array(
					'label'   => '',
					'choices' => $accounts,
				),
			),
			$data
		);
		self::input( 'branch', __( 'Branch name', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::choices(
			'kind',
			__( 'Account type', 'tystudio-japanese-tax-and-store-records' ),
			array(
				array(
					'label'   => '',
					'choices' => PaymentSettings::kinds(),
				),
			),
			$data
		);
		echo '<h2>' . esc_html__( 'Postal transfer', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		self::check( 'postal', __( 'Accept postal transfers', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::input( 'postal_number', __( 'Postal transfer account number', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::input( 'postal_holder', __( 'Account holder', 'tystudio-japanese-tax-and-store-records' ), $data );
		echo '<h2>' . esc_html__( 'Pay at the store', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		self::check( 'store', __( 'Accept payment at the store', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::input( 'store_note', __( 'Payment location and instructions', 'tystudio-japanese-tax-and-store-records' ), $data );
		echo '<h2>' . esc_html__( 'Cash-on-delivery fee', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cod' ) ) . '">' . esc_html__( 'Manage WooCommerce cash on delivery', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		self::check( 'cod', __( 'Add a fixed fee to WooCommerce cash on delivery', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::input( 'amount', __( 'Fee in yen before any tax', 'tystudio-japanese-tax-and-store-records' ), $data );
		self::choices( 'tax', __( 'Shop-confirmed fee tax treatment', 'tystudio-japanese-tax-and-store-records' ), PaymentSettings::taxGroups(), $data, 'tytj-pay-tax-help' );
		echo '<p class="description" id="tytj-pay-tax-help">' . esc_html__( 'Choose a tax category when no consumption tax is charged on the fee. If you choose a WooCommerce tax class, WooCommerce calculates the tax on the fee with the rates of that class.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		self::input( 'waive_above', __( 'Waive the fee when the product subtotal is above this amount (yen; enter 0 to always charge the fee)', 'tystudio-japanese-tax-and-store-records' ), $data, 'tytj-pay-waive-help' );
		echo '<p class="description" id="tytj-pay-waive-help">' . esc_html__( 'Uses the product subtotal before coupons, with tax as displayed in the cart. Shipping and fees are excluded. At the exact threshold the fee applies.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		echo '<p><label for="tytj-pay-compatible_fees">' . esc_html__( 'Other fees approved for use with cash on delivery', 'tystudio-japanese-tax-and-store-records' ) . '</label><br><textarea class="regular-text" id="tytj-pay-compatible_fees" name="compatible_fees" rows="3" maxlength="8192"';
		self::described( 'compatible_fees', 'tytj-fee-help' );
		echo '>' . esc_textarea( (string) $data['compatible_fees_text'] ) . '</textarea>';
		self::error( 'compatible_fees' );
		echo '</p>';
		echo '<p class="description" id="tytj-fee-help">' . esc_html__( 'Fill this in only when another plugin adds a fee, such as gift wrapping. Find the fee ID in the guide of the plugin that adds the fee, and enter one per line. If you are not sure, leave it blank. While it is blank, orders that carry another fee cannot use cash on delivery.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		submit_button();
		echo '</form></div>';
	}

	/**
	 * Saves a POST to this screen before it is drawn. A form that cannot be saved is shown again with
	 * its values and a message next to each field; nothing is stored. Runs on the screen's load hook.
	 */
	public static function save(): void {
		self::$errors = array();
		self::$alert  = '';
		self::$typed  = null;
		if ( ! Request::posted() ) {
			return; }
		if ( ! function_exists( 'WC' ) || ! SetupStore::allowed() ) {
			wp_die( esc_html__( 'Permission denied.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) ); }
		// The revision names the nonce, so it is the only field read before the nonce is verified.
		$revision = Request::token( 'revision' );
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $revision ) || ! Request::verify( self::nonce( $revision ) ) ) {
			wp_die( esc_html__( 'Permission denied.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) ); }
		$form   = array();
		$typed  = array();
		$errors = array();
		foreach ( self::FLAGS as $flag ) {
			if ( Request::has( $flag ) ) {
				$form[ $flag ] = Request::read( $flag, Request::TOKEN ) ?? ''; }
			$typed[ $flag ] = isset( $form[ $flag ] );
		}
		foreach ( array( 'account', 'kind', 'amount', 'waive_above' ) as $key ) {
			$form[ $key ]  = Request::read( $key, Request::TOKEN ) ?? '';
			$typed[ $key ] = $form[ $key ];
		}
		foreach ( PaymentSettings::TEXT_FIELDS as $key ) {
			$value = Request::has( $key ) ? Request::text( $key ) : '';
			if ( null === $value ) {
				$errors[ $key ] = 'text';
				$value          = Request::token( $key );
			} else {
				$form[ $key ] = $value;
			}
			$typed[ $key ] = $value;
		}
		// The fee tax select offers "class:" and a percent-encoded slug for a Japanese tax class name.
		$tax = Request::has( 'tax' ) ? Request::choice( 'tax', array_merge( array( '' ), array_map( 'strval', array_keys( PaymentSettings::taxes() ) ) ) ) : '';
		if ( null === $tax ) {
			$errors['tax'] = 'choice';
			$tax           = '';
		}
		$form['tax']  = $tax;
		$typed['tax'] = $tax;
		$fees         = Request::has( 'compatible_fees' ) ? Request::slugLines( 'compatible_fees' ) : '';
		if ( null === $fees ) {
			$errors['compatible_fees']     = 'compatible_fees';
			$typed['compatible_fees_text'] = Request::lines( 'compatible_fees' ) ?? implode( "\n", PaymentSettings::read()['compatible_fees'] );
		} else {
			$form['compatible_fees']       = $fees;
			$typed['compatible_fees_text'] = $fees;
		}
		$errors += PaymentSettings::problems( $form );
		if ( array() !== $errors ) {
			self::refuse( 'invalid', 400, $errors, $typed );
			return;
		}
		try {
			$before = PaymentSettings::read();
			if ( ! hash_equals( self::revision( $before ), $revision ) ) {
				throw new DomainException( 'stale' ); }
			PaymentSettings::save( $before, $form );
		} catch ( DomainException $error ) {
			if ( 'permission' === $error->getMessage() ) {
				wp_die( esc_html__( 'Permission denied.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) ); }
			// After a change elsewhere the current settings are shown, so nothing is overwritten unseen.
			if ( 'stale' === $error->getMessage() ) {
				self::refuse( 'stale', 409, array(), null );
			} else {
				self::refuse( 'invalid', 400, array(), $typed );
			}
			return;
		} catch ( \Throwable $error ) {
			self::refuse( 'storage', 503, array(), $typed );
			return;
		}
		$saved = self::revision( PaymentSettings::read() );
		wp_safe_redirect( add_query_arg( 'tytj_saved', wp_create_nonce( self::saved_action( $saved ) ), admin_url( 'admin.php?page=' . self::SLUG ) ), 303 );
		exit;
	}

	private static function refuse( string $alert, int $status, array $errors, ?array $typed ): void {
		self::$alert  = $alert;
		self::$errors = $errors;
		self::$typed  = $typed;
		status_header( $status );
	}
}
