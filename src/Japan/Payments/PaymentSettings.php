<?php
/** Store-confirmed instructions for domestic offline payment. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use DomainException;
use TYStudio\TaxJP\Admin\TaxPreviewPage;
use TYStudio\TaxJP\Core\RecordedYen;
use TYStudio\TaxJP\Core\Transaction;
use TYStudio\TaxJP\Japan\Checkout;
use TYStudio\TaxJP\Japan\SetupStore;

final class PaymentSettings {
	private const DEFAULTS = array(
		'bank'            => false,
		'account'         => '',
		'branch'          => '',
		'kind'            => '',
		'postal'          => false,
		'postal_number'   => '',
		'postal_holder'   => '',
		'store'           => false,
		'store_note'      => '',
		'cod'             => false,
		'amount'          => 0,
		'tax'             => '',
		'waive_above'     => 0,
		'compatible_fees' => array(),
	);

	/** Each stored text or choice and the payment method that requires it. */
	public const METHOD_FIELDS = array(
		'account'       => 'bank',
		'branch'        => 'bank',
		'kind'          => 'bank',
		'postal_number' => 'postal',
		'postal_holder' => 'postal',
		'store_note'    => 'store',
		'tax'           => 'cod',
	);

	/** The fields typed as free text; the others are chosen from a list. */
	public const TEXT_FIELDS = array( 'branch', 'postal_number', 'postal_holder', 'store_note' );

	public static function read(): array {
		return SetupStore::readSection( 'offline_payments', self::DEFAULTS ); }

	public static function eligible(): bool {
		return 'JPY' === get_woocommerce_currency() && 'JP' === wc_get_base_location()['country'] && ! Checkout::overlaps();
	}

	public static function accounts(): array {
		$choices = array();
		foreach ( (array) get_option( 'woocommerce_bacs_accounts', array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue; }
			$entry = array();
			foreach ( array( 'bank_name', 'account_name', 'account_number', 'sort_code', 'iban', 'bic' ) as $key ) {
				$entry[ $key ] = is_string( $row[ $key ] ?? null ) ? trim( $row[ $key ] ) : '';
			}
			if ( '' !== $entry['bank_name'] && '' !== $entry['account_name'] && '' !== $entry['account_number'] ) {
				$choices[ hash( 'sha256', serialize( $entry ) ) ] = $entry;
			}
		}
		return $choices;
	}

	public static function kinds(): array {
		return array(
			'ordinary' => __( 'Ordinary account', 'tystudio-japanese-tax-and-store-records' ),
			'current'  => __( 'Current account', 'tystudio-japanese-tax-and-store-records' ),
			'savings'  => __( 'Savings account', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	/** Every fee tax choice, value => label. */
	public static function taxes(): array {
		$taxes = array();
		foreach ( self::taxGroups() as $group ) {
			$taxes += $group['choices']; }
		return $taxes;
	}

	/**
	 * The fee tax choices in two groups for the settings screen: this plugin's tax categories that charge
	 * no consumption tax, then the WooCommerce tax classes. WooCommerce may give a class the same name as
	 * one of the categories, such as Exempt. A closed select shows only the chosen text, so each class says
	 * that it is a WooCommerce tax class. The values are the keys taxes() returns.
	 *
	 * @return list<array{label:string,choices:array<string,string>}>
	 */
	public static function taxGroups(): array {
		$groups = array(
			array(
				'label'   => __( 'Tax category (no consumption tax)', 'tystudio-japanese-tax-and-store-records' ),
				'choices' => array_intersect_key( TaxPreviewPage::categories(), array_flip( Transaction::NON_TAX_CATEGORIES ) ),
			),
		);
		if ( wc_tax_enabled() ) {
			$names = array( 'standard' => _x( 'Standard', 'WooCommerce tax class', 'tystudio-japanese-tax-and-store-records' ) );
			foreach ( \WC_Tax::get_tax_classes() as $name ) {
				$names[ 'class:' . sanitize_title( $name ) ] = $name; }
			$classes = array();
			foreach ( $names as $value => $name ) {
				/* translators: %s: name of a WooCommerce tax class, such as Standard. */
				$classes[ $value ] = sprintf( __( '%s (WooCommerce tax class)', 'tystudio-japanese-tax-and-store-records' ), $name );
			}
			$groups[] = array(
				'label'   => __( 'WooCommerce tax classes', 'tystudio-japanese-tax-and-store-records' ),
				'choices' => $classes,
			);
		}
		return $groups;
	}

	/** Whether a typed value can be stored: one line of up to 160 characters without < or > or control characters. */
	public static function validText( string $value ): bool {
		return 1 === preg_match( '/\A[^<>\p{C}]{0,160}\z/u', $value );
	}

	/**
	 * Every field of the form that cannot be saved, with the reason: "setting" for a checkbox, "blank"
	 * for required text left empty, "text" for text that cannot be stored, "choice" for a select,
	 * "postal_number", "amount" and "compatible_fees". An empty result means the form can be saved.
	 *
	 * @return array<string,string>
	 */
	public static function problems( array $form ): array {
		$problems = array();
		$on       = array();
		foreach ( array( 'bank', 'postal', 'store', 'cod' ) as $flag ) {
			if ( isset( $form[ $flag ] ) && '1' !== $form[ $flag ] ) {
				$problems[ $flag ] = 'setting'; }
			$on[ $flag ] = isset( $form[ $flag ] );
		}
		foreach ( self::METHOD_FIELDS as $field => $flag ) {
			$text  = in_array( $field, self::TEXT_FIELDS, true );
			$value = $form[ $field ] ?? '';
			if ( ! is_string( $value ) || ( $text && ! self::validText( $value ) ) ) {
				$problems[ $field ] = $text ? 'text' : 'choice';
			} elseif ( $on[ $flag ] && '' === trim( $value ) ) {
				$problems[ $field ] = $text ? 'blank' : 'choice';
			}
		}
		$picked = static fn( string $key ): string => is_string( $form[ $key ] ?? null ) ? trim( $form[ $key ] ) : '';
		if ( $on['bank'] && ! isset( $problems['account'] ) && ! isset( self::accounts()[ $picked( 'account' ) ] ) ) {
			$problems['account'] = 'choice'; }
		if ( $on['bank'] && ! isset( $problems['kind'] ) && ! isset( self::kinds()[ $picked( 'kind' ) ] ) ) {
			$problems['kind'] = 'choice'; }
		if ( $on['postal'] && ! isset( $problems['postal_number'] ) && ! preg_match( '/\A[0-9]+(?:[- ][0-9]+)*\z/D', $picked( 'postal_number' ) ) ) {
			$problems['postal_number'] = 'postal_number'; }
		foreach ( array( 'amount', 'waive_above' ) as $key ) {
			$amount = $form[ $key ] ?? '';
			if ( '' !== $amount && ( ! is_string( $amount ) || ! ctype_digit( $amount ) || strlen( ltrim( $amount, '0' ) ) > 14 ) ) {
				$problems[ $key ] = 'amount';
			} elseif ( 'amount' === $key && $on['cod'] && '' === ltrim( (string) $amount, '0' ) ) {
				$problems[ $key ] = 'amount';
			}
		}
		if ( $on['cod'] && ! isset( $problems['tax'] ) && ! isset( self::taxes()[ $picked( 'tax' ) ] ) ) {
			$problems['tax'] = 'choice'; }
		try {
			self::fee_ids( $form['compatible_fees'] ?? '' );
		} catch ( DomainException $error ) {
			$problems['compatible_fees'] = 'compatible_fees';
		}
		return $problems;
	}

	public static function save( array $before, array $form ): void {
		if ( ! SetupStore::allowed() ) {
			throw new DomainException( 'permission' ); }
		$problems = self::problems( $form );
		if ( array() !== $problems ) {
			$field  = (string) array_key_first( $problems );
			$reason = $problems[ $field ];
			if ( 'setting' === $reason || in_array( $reason, array( 'amount', 'compatible_fees', 'postal_number' ), true ) ) {
				throw new DomainException( esc_html( $reason ) ); }
			throw new DomainException( in_array( $field, array( 'account', 'kind' ), true ) ? 'bank' : esc_html( $field ) );
		}
		$next                    = self::DEFAULTS;
		$next['compatible_fees'] = self::fee_ids( $form['compatible_fees'] ?? '' );
		foreach ( array( 'bank', 'postal', 'store', 'cod' ) as $flag ) {
			$next[ $flag ] = isset( $form[ $flag ] ); }
		foreach ( array_keys( self::METHOD_FIELDS ) as $field ) {
			$next[ $field ] = trim( (string) ( $form[ $field ] ?? '' ) ); }
		foreach ( array( 'amount', 'waive_above' ) as $key ) {
			$amount       = (string) ( $form[ $key ] ?? '' );
			$next[ $key ] = '' === $amount ? 0 : RecordedYen::whole( $amount );
		}
		SetupStore::saveSection( 'offline_payments', self::DEFAULTS, $before, $next );
	}

	/** One Woo fee ID per line, each in the form sanitize_title() gives a fee name, including percent-encoded Japanese IDs. */
	private static function fee_ids( mixed $input ): array {
		if ( ! is_string( $input ) || strlen( $input ) > 8192 ) {
			throw new DomainException( 'compatible_fees' ); }
		$ids = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $input ) as $id ) {
			if ( '' === trim( $id ) ) {
				continue; }
			if ( OfflinePayments::FEE_ID === $id || trim( $id ) !== $id || ! preg_match( '/\A[^*?<>\p{C}]+\z/u', $id ) || sanitize_title( $id ) !== $id ) {
				throw new DomainException( 'compatible_fees' ); }
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id; }
		}
		return $ids;
	}

	/**
	 * Capture translated labels and the actual account at checkout, before sending later emails.
	 * Each part is on its own line with its label; notes saved by earlier versions are shown as saved.
	 */
	public static function note( string $id ): string {
		$s = self::read();
		if ( 'tytj_store' === $id && $s['store'] ) {
			return $s['store_note']; }
		if ( 'tytj_postal' === $id && $s['postal'] ) {
			return implode(
				"\n",
				array(
					/* translators: %s: postal transfer account number. */
					sprintf( __( 'Postal transfer account: %s', 'tystudio-japanese-tax-and-store-records' ), $s['postal_number'] ),
					/* translators: %s: name of the holder of the postal transfer account. */
					sprintf( __( 'Subscriber name: %s', 'tystudio-japanese-tax-and-store-records' ), $s['postal_holder'] ),
				)
			);
		}
		if ( 'bacs' !== $id || ! $s['bank'] ) {
			return ''; }
		$account = self::accounts()[ $s['account'] ] ?? null;
		$kind    = self::kinds()[ $s['kind'] ] ?? '';
		if ( ! $account || '' === $kind ) {
			return ''; }
		$lines        = array(
			/* translators: %s: bank name, branch name, account type and account number. */
			sprintf( __( 'Transfer to: %s', 'tystudio-japanese-tax-and-store-records' ), implode( '　', array( $account['bank_name'], $s['branch'], $kind, $account['account_number'] ) ) ),
			/* translators: %s: name of the holder of the bank account. */
			sprintf( __( 'Account holder: %s', 'tystudio-japanese-tax-and-store-records' ), $account['account_name'] ),
		);
		$gateway      = get_option( 'woocommerce_bacs_settings', array() );
		$instructions = is_array( $gateway ) && is_string( $gateway['instructions'] ?? null ) ? trim( wp_strip_all_tags( $gateway['instructions'] ) ) : '';
		if ( '' !== $instructions ) {
			$lines[] = $instructions; }
		return implode( "\n", $lines );
	}
}
