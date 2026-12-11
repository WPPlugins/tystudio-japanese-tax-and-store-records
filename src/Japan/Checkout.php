<?php
/** Opt-in Japanese address and delivery preferences for WooCommerce. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use TYStudio\TaxJP\Core\Clock;
use WP_Error;
use TYStudio\TaxJP\Http\Request;

final class Checkout {
	public static function overlaps(): bool {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $plugin ) {
			if ( is_string( $plugin ) && str_starts_with( $plugin, 'woocommerce-for-japan/' ) ) {
				return true; }
		}
		return false;
	}

	public static function register(): void {
		// Woo saves the order after this hook. This also covers orders created
		// before fields were disabled, or before another checkout plugin took over.
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( self::class, 'eraseOrder' ) );
		add_filter( 'woocommerce_privacy_erase_personal_data_customer', array( self::class, 'eraseCustomer' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_customer_details', array( self::class, 'archivedDetails' ) );
		add_action( 'woocommerce_thankyou', array( self::class, 'archivedConfirmation' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( self::class, 'archivedDetails' ) );
		add_action( 'woocommerce_email_customer_details', array( self::class, 'archivedDetails' ), 35, 3 );
		add_filter( 'woocommerce_order_formatted_billing_address', array( self::class, 'orderAddress' ), 10, 2 );
		add_filter( 'woocommerce_order_formatted_shipping_address', array( self::class, 'orderAddress' ), 10, 2 );
		add_filter( 'woocommerce_formatted_address_replacements', array( self::class, 'recipientSuffix' ), PHP_INT_MAX, 2 );
		$state = SetupStore::read();
		if ( ( ! $state['checkout'] && ! $state['delivery'] ) || 'JP' !== explode( ':', (string) get_option( 'woocommerce_default_country', '' ) )[0] || self::overlaps() ) {
			return;
		}
		if ( $state['checkout'] ) {
			add_filter( 'woocommerce_get_country_locale', array( self::class, 'locale' ) );
			add_action( 'wp_enqueue_scripts', array( self::class, 'postcode' ) );
			add_filter(
				'woocommerce_checkout_posted_data',
				static function ( array $data ): array {
					if ( ! function_exists( 'WC' ) || ! empty( $data['ship_to_different_address'] ) ) {
						return $data; }
					$cart = WC()->cart;
					if ( ! $cart || ( ! $cart->needs_shipping_address() && ! ( wc_ship_to_billing_address_only() && $cart->needs_shipping() ) ) ) {
						return $data; }
					// Classic mirrors standard fields by stripping "shipping_". Our fields use separate keys.
					foreach ( self::GROUPS['shipping'] as $name ) {
						$suffix   = str_replace( '-', '_', $name );
						$billing  = 'tytj_billing_' . $suffix;
						$shipping = 'tytj_shipping_' . $suffix;
						if ( isset( $data[ $billing ], $data[ $shipping ] ) ) {
							$data[ $shipping ] = $data[ $billing ]; }
					}
					return $data;
				}
			);
		}
		$fields = self::fields( $state );
		// A resumed checkout can predate the store's current calendar or name fields.
		$recheck = static function ( \WC_Order $order ) use ( $fields, $state ): void {
			self::clear_unavailable_fields( $order, $fields, $state );
		};
		add_action( 'woocommerce_checkout_create_order', $recheck, 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $recheck, 20 );
		if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			add_action( 'woocommerce_set_additional_field_value', array( self::class, 'beforeBlockValue' ), 10, 4 );
			foreach ( $fields as $name => $field ) {
				$block = array(
					'id'                => 'tytj/' . $name,
					'label'             => $field['label'],
					'location'          => $field['location'],
					'type'              => $field['type'],
					'required'          => $field['required'] ?? false,
					'validate_callback' => static fn( $value ) => self::validate( $name, $value, $state ),
				);
				if ( isset( $field['options'] ) ) {
					$block['options'] = array();
					foreach ( $field['options'] as $value => $label ) {
						$block['options'][] = array(
							'value' => (string) $value,
							'label' => $label,
						);
					}
				}
				woocommerce_register_additional_checkout_field( $block );
			}
		}
		// Classic uses its own form and order lifecycle. Keys deliberately do not
		// start with billing_ or shipping_ to prevent Woo from storing a second copy.
		$classic = array();
		foreach ( $fields as $name => $field ) {
			$groups = 'address' === $field['location'] ? array( 'billing', 'shipping' ) : array( 'other' );
			foreach ( $groups as $group ) {
				$key             = 'tytj_' . $group . '_' . str_replace( '-', '_', $name );
				$classic[ $key ] = array( $group, $name, $field );
			}
		}
		add_filter(
			'woocommerce_checkout_fields',
			static function ( $sections ) use ( $classic ) {
				foreach ( $classic as $key => [ $group, $name, $field ] ) {
					$required = $field['required'] ?? false;
					$options  = isset( $field['options'] ) ? array( 'options' => array( '' => $required ? __( 'Select an option', 'tystudio-japanese-tax-and-store-records' ) : __( 'No preference', 'tystudio-japanese-tax-and-store-records' ) ) + $field['options'] ) : array();
					$picker   = 'delivery-date' === $name && 'text' === $field['type'];
					if ( $picker && isset( $field['min'] ) ) {
						$options['custom_attributes'] = array( 'min' => $field['min'] ); }
					$sections[ 'other' === $group ? 'order' : $group ][ $key ] = array(
						'type'     => $picker ? 'date' : $field['type'],
						// A date picker shows the date in the browser's own format, so the label names no format.
						'label'    => $picker ? __( 'Requested delivery date', 'tystudio-japanese-tax-and-store-records' ) : $field['label'],
						'required' => $required,
						'class'    => array( 'form-row-wide' ),
						'priority' => $field['priority'],
					) + $options;
				}
				return $sections;
			}
		);
		add_action(
			'woocommerce_after_checkout_validation',
			static function ( $data, $errors ) use ( $classic, $state ) {
				foreach ( $classic as $key => [ , $name ] ) {
					$error = self::validate( $name, $data[ $key ] ?? '', $state );
					if ( $error ) {
						$errors->merge_from( $error ); }
				}
			},
			10,
			2
		);
		add_action(
			'woocommerce_checkout_create_order',
			static function ( $order, $data ) use ( $classic, $state ) {
				if ( $order->get_id() && ! $order->has_status( array( 'pending', 'failed' ) ) ) {
					return; }
				$changes = array();
				foreach ( $classic as $key => [ $group, $name ] ) {
					$value = $data[ $key ] ?? '';
					$meta  = '_wc_' . $group . '/tytj/' . $name;
					if ( self::validate( $name, $value, $state ) || $value === $order->get_meta( $meta, true, 'edit' ) ) {
						continue; }
					$changes[ $meta ] = array( $group, $name, $value );
				}
				self::save_previous( $order, $changes );
				foreach ( $changes as $meta => [ , , $value ] ) {
					if ( '' === $value ) {
						$order->delete_meta_data( $meta ); } else {
										$order->update_meta_data( $meta, $value ); }
				}
			},
			10,
			2
		);
	}

	/** Persist only the most recent previous value for a corrected field, on its order. */
	private static function save_previous( \WC_Order $order, array $changes ): void {
		if ( ! $order->get_id() || ! $changes ) {
			return; }
		// A separate Woo object ensures that recording a before-image does not flush
		// any pending core checkout changes in the object that Woo still owns.
		$stored = new \WC_Order( $order->get_id() );
		$before = array();
		foreach ( $changes as $meta => [ $group, $name, $value ] ) {
			$previous = $stored->get_meta( $meta, true, 'edit' );
			if ( ! $stored->meta_exists( $meta ) || $previous === $value ) {
				continue; }
			$snapshot = '_tytj_previous_' . $group . '/' . $name;
			$stored->update_meta_data( $snapshot, $previous );
			$before[ $snapshot ] = $previous;
		}
		if ( ! $before ) {
			return; }
		$stored->save_meta_data();
		$stored->read_meta_data( true );
		foreach ( $before as $key => $value ) {
			if ( ! $stored->meta_exists( $key ) || $value !== $stored->get_meta( $key, true, 'edit' ) ) {
				throw new \RuntimeException( esc_html__( 'The checkout details could not be saved. Please try again.', 'tystudio-japanese-tax-and-store-records' ) );
			}
		}
	}

	private const NAME_FIELDS = array( 'furigana', 'family-furigana', 'given-furigana' );
	private const GROUPS      = array(
		'billing'  => array( ...self::NAME_FIELDS, 'honorific' ),
		'shipping' => array( ...self::NAME_FIELDS, 'honorific' ),
		'other'    => array( 'delivery-date', 'delivery-time' ),
	);

	/** Carry only the order's saved selection into WooCommerce's server-side formatter. */
	public static function orderAddress( array $address, \WC_Order $order ): array {
		if ( 'JP' !== ( $address['country'] ?? '' ) || self::overlaps() ) {
			return $address;
		}
		// The address formatter has no email recipient, block or template context. When a shop
		// sets its own visibility policy, leave the selection to Woo's context-aware field display.
		if ( has_filter( 'woocommerce_filter_fields_for_order_confirmation' ) ) {
			return $address;
		}
		if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$field = Package::container()->get( CheckoutFields::class )->get_additional_fields()['tytj/honorific'] ?? null;
			if ( isset( $field['show_in_order_confirmation'] ) && ! $field['show_in_order_confirmation'] ) {
				return $address;
			}
		}
		$group = 'woocommerce_order_formatted_shipping_address' === current_filter() ? 'shipping' : 'billing';
		$value = $order->get_meta( '_wc_' . $group . '/tytj/honorific', true );
		if ( in_array( $value, array( 'sama', 'onchu' ), true ) ) {
			$address['tytj_order_honorific'] = $value;
		}
		return $address;
	}

	public static function recipientSuffix( array $parts, array $address ): array {
		$selected = $address['tytj_order_honorific'] ?? '';
		if ( 'JP' !== ( $address['country'] ?? '' ) || ! in_array( $selected, array( 'sama', 'onchu' ), true )
			|| ! function_exists( 'WC' ) || ! WC()->countries instanceof \WC_Countries ) {
			return $parts;
		}
		$formats = WC()->countries->get_address_formats();
		$format  = $formats['JP'] ?? $formats['default'];
		// Address the organization for 御中 when its company appears in this shop's format.
		$patterns = array( '/\{(?:first_name|last_name|name)(?:_upper)?\}/' );
		if ( 'onchu' === $selected ) {
			array_unshift( $patterns, '/\{company(?:_upper)?\}/' );
		}
		foreach ( $patterns as $pattern ) {
			preg_match_all( $pattern, $format, $tokens, PREG_OFFSET_CAPTURE );
			foreach ( array_reverse( $tokens[0] ) as [ $token, $offset ] ) {
				$name = $parts[ $token ] ?? '';
				if ( ! is_string( $name ) || ! preg_match( '/\S/u', $name ) ) {
					continue;
				}
				// The remaining line may contain empty name parts, a literal suffix or a local suffix token.
				$tail = explode( "\n", substr( $format, $offset + strlen( $token ) ), 2 )[0];
				if ( ! preg_match( '/(?:様|御中)\h*\z/u', $name ) && ! preg_match( '/\A\h*(?:様|御中)/u', strtr( $tail, $parts ) ) ) {
					$parts[ $token ] = rtrim( $name ) . ( 'sama' === $selected ? ' 様' : ' 御中' );
				}
				return $parts;
			}
		}
		return $parts;
	}

	/** Both the classic receipt and the order-confirmation block run this hook after Woo's access checks. */
	public static function archivedConfirmation( $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order || ! self::can_view_customer_details( $order ) ) {
			return; }
		self::archivedDetails( $order );
	}

	private static function can_view_customer_details( \WC_Order $order ): bool {
		if ( $order->get_customer_id() ) {
			return current_user_can( 'view_order', $order->get_id() ); }
		$key = Request::token( 'key', Request::QUERY );
		return '' !== $key && hash_equals( $order->get_order_key(), $key );
	}

	/** Woo renders registered fields itself. Show historical values when the checkout fields are no longer offered. */
	public static function archivedDetails( $order, bool $sentToAdmin = false, bool $plainText = false ): void {
		if ( ! $order instanceof \WC_Order ) {
			return; }
		if ( 'woocommerce_order_details_after_customer_details' === current_filter() && ( doing_action( 'woocommerce_thankyou' ) || ! self::can_view_customer_details( $order ) ) ) {
			return; }
		if ( 'woocommerce_admin_order_data_after_order_details' === current_filter() && ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return; }
		$controller = function_exists( 'woocommerce_register_additional_checkout_field' ) ? Package::container()->get( CheckoutFields::class ) : null;
		$rows       = array();
		$native     = array();
		$titles     = array(
			'sama'  => __( 'Sama (individual)', 'tystudio-japanese-tax-and-store-records' ),
			'onchu' => __( 'Onchu (organization)', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( array(
			'billing'  => __( 'Billing name honorific', 'tystudio-japanese-tax-and-store-records' ),
			'shipping' => __( 'Shipping name honorific', 'tystudio-japanese-tax-and-store-records' ),
		) as $group => $label ) {
			$title = $order->get_meta( '_wc_' . $group . '/tytj/honorific', true, 'edit' );
			// Woo 11.2 excludes Classic orders from its additional-field display, even when the fields are registered.
			$shown            = $controller ? $controller->get_order_additional_fields_with_values( $order, 'address', $group, 'view' ) : array();
			$native[ $group ] = $shown;
			if ( is_string( $title ) && isset( $titles[ $title ] ) && ! isset( $shown['tytj/honorific'] ) ) {
				$rows[ $group ]['tytj/honorific'] = array( $label, $titles[ $title ] ); }
			foreach ( self::reading_labels() as $name => $reading_label ) {
				if ( isset( $shown[ 'tytj/' . $name ] ) ) {
					continue; }
				$value = $order->get_meta( '_wc_' . $group . '/tytj/' . $name, true, 'edit' );
				if ( ! is_string( $value ) || '' === $value ) {
					continue; }
				$address                           = 'billing' === $group ? __( 'Billing address', 'tystudio-japanese-tax-and-store-records' ) : __( 'Shipping address', 'tystudio-japanese-tax-and-store-records' );
				$rows[ $group ][ 'tytj/' . $name ] = array( $address . ' / ' . $reading_label, $value );
			}
		}
		$shown           = $controller ? $controller->get_order_additional_fields_with_values( $order, 'order', 'other', 'view' ) : array();
		$native['other'] = $shown;
		foreach ( array(
			'delivery-date' => __( 'Requested delivery date', 'tystudio-japanese-tax-and-store-records' ),
			'delivery-time' => __( 'Requested delivery time', 'tystudio-japanese-tax-and-store-records' ),
		) as $key => $label ) {
			if ( isset( $shown[ 'tytj/' . $key ] ) ) {
				continue; }
			$value = $order->get_meta( '_wc_other/tytj/' . $key, true, 'edit' );
			if ( is_string( $value ) && '' !== $value ) {
				$rows['other'][ 'tytj/' . $key ] = array( $label, $value ); }
		}
		$registration = $controller ? $controller->get_additional_fields() : array();
		foreach ( $rows as $group => $missing ) {
			$fields = $native[ $group ];
			foreach ( $missing as $id => [ $label, $value ] ) {
				$fields[ $id ] = array( 'value' => $value ) + ( $registration[ $id ] ?? array() ) + array(
					'id'                         => $id,
					'label'                      => $label,
					'location'                   => 'other' === $group ? 'order' : 'address',
					'type'                       => in_array( $id, array( 'tytj/honorific', 'tytj/delivery-time' ), true ) ? 'select' : 'text',
					'show_in_order_confirmation' => true,
				);
			}
			if ( $controller && 'woocommerce_admin_order_data_after_order_details' !== current_filter() && method_exists( $controller, 'filter_fields_for_order_confirmation' ) ) {
				$address = 'other' !== $group;
				$context = array(
					'caller' => $address ? 'CheckoutFieldsFrontend::render_order_address_fields' : 'CheckoutFieldsFrontend::render_order_other_fields',
					'order'  => $order,
				);
				if ( $address ) {
					$context['address_type'] = $group; }
				if ( 'woocommerce_email_customer_details' === current_filter() ) {
					$context['caller']        = $address ? 'WC_Email::additional_address_fields' : 'WC_Email::additional_checkout_fields';
					$context['sent_to_admin'] = $sentToAdmin;
					$context['plain_text']    = $plainText;
				}
				$fields = $controller->filter_fields_for_order_confirmation( $fields, $context );
				if ( 'woocommerce_thankyou' === current_filter() ) {
					// Woo runs this same hook in both receipt templates. Honor block-specific visibility as well.
					$context['caller'] = match ( $group ) {
						'billing' => 'BillingAddress::render_content', 'shipping' => 'ShippingAddress::render_content', default => 'AdditionalFields::render_content',
					};
					$context['permission'] = 'full';
					$context['attributes'] = array();
					$fields                = $controller->filter_fields_for_order_confirmation( $fields, $context );
				}
			}
			foreach ( array_intersect_key( $missing, $fields ) as [ $label, $value ] ) {
				if ( $plainText ) {
					echo esc_html( $label . ': ' . $value ) . "\n"; } else {
					echo '<p><strong>' . esc_html( $label ) . '</strong>: ' . esc_html( $value ) . '</p>'; }
			}
		}
	}

	private static function clear_unavailable_fields( \WC_Order $order, array $fields, array $state ): void {
		if ( ! $order->get_id() || ! $order->has_status( array( 'checkout-draft', 'pending', 'failed' ) ) ) {
			return; }
		$changes = array();
		foreach ( $state['delivery'] ? self::GROUPS['other'] : array() as $name ) {
			$meta = '_wc_other/tytj/' . $name;
			if ( ! $order->meta_exists( $meta ) ) {
				continue; }
			if ( ! isset( $fields[ $name ] ) || self::validate( $name, $order->get_meta( $meta, true, 'edit' ), $state ) ) {
				$changes[ $meta ] = array( 'other', $name, '' );
			}
		}
		if ( $state['checkout'] ) {
			$active = array_intersect( self::NAME_FIELDS, array_keys( $fields ) );
			foreach ( array( 'billing', 'shipping' ) as $group ) {
				// An update to delivery details alone must retain the name already supplied for this address.
				$replacement = false;
				foreach ( $active as $name ) {
					$value = $order->get_meta( '_wc_' . $group . '/tytj/' . $name, true, 'edit' );
					if ( is_string( $value ) && '' !== $value ) {
						$replacement = true;
						break; }
				}
				if ( ! $replacement ) {
					continue; }
				foreach ( array_diff( self::NAME_FIELDS, $active ) as $name ) {
					$meta = '_wc_' . $group . '/tytj/' . $name;
					if ( $order->meta_exists( $meta ) ) {
						$changes[ $meta ] = array( $group, $name, '' ); }
				}
			}
		}
		self::save_previous( $order, $changes );
		foreach ( array_keys( $changes ) as $meta ) {
			$order->delete_meta_data( $meta ); }
	}

	public static function beforeBlockValue( string $key, mixed $value, string $group, $object ): void {
		if ( ! $object instanceof \WC_Order || ! $object->get_id() || ! $object->has_status( array( 'checkout-draft', 'pending', 'failed' ) ) || ! str_starts_with( $key, 'tytj/' ) ) {
			return; }
		$name = substr( $key, 5 );
		$meta = '_wc_' . $group . '/' . $key;
		if ( in_array( $name, self::GROUPS[ $group ] ?? array(), true ) && $object->meta_exists( $meta ) && $value !== $object->get_meta( $meta, true, 'edit' ) ) {
			self::save_previous( $object, array( $meta => array( $group, $name, $value ) ) );
		}
	}

	public static function eraseOrder( \WC_Order $order ): void {
		foreach ( self::GROUPS as $group => $names ) {
			foreach ( $names as $name ) {
				$order->delete_meta_data( '_wc_' . $group . '/tytj/' . $name );
				$order->delete_meta_data( '_tytj_previous_' . $group . '/' . $name );
			}
		}
	}

	/** Woo's address-location API may retain address preferences on the customer's profile. */
	public static function eraseCustomer( array $response, \WC_Customer $customer ): array {
		$changed = false;
		foreach ( self::GROUPS as $group => $names ) {
			foreach ( $names as $name ) {
				$key = '_wc_' . $group . '/tytj/' . $name;
				if ( $customer->meta_exists( $key ) ) {
					$customer->delete_meta_data( $key );
					$changed = true;
				}
			}
		}
		if ( $changed ) {
			$customer->save_meta_data();
			$response['items_removed'] = true;
		}
		return $response;
	}

	private static function reading_labels(): array {
		return array(
			'furigana'        => __( 'Name pronunciation (furigana)', 'tystudio-japanese-tax-and-store-records' ),
			'family-furigana' => __( 'Family name pronunciation (furigana)', 'tystudio-japanese-tax-and-store-records' ),
			'given-furigana'  => __( 'Given name pronunciation (furigana)', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function fields( array $state ): array {
		$fields = array();
		if ( $state['checkout'] ) {
			$labels = self::reading_labels();
			foreach ( $state['split_furigana'] ? array( 'family-furigana', 'given-furigana' ) : array( 'furigana' ) as $index => $name ) {
				$fields[ $name ] = array(
					'label'    => $labels[ $name ],
					'location' => 'address',
					'type'     => 'text',
					'priority' => 24 + $index,
				);
			}
			$fields['honorific'] = array(
				'label'    => __( 'Honorific', 'tystudio-japanese-tax-and-store-records' ),
				'location' => 'address',
				'type'     => 'select',
				'priority' => 26,
				'options'  => array(
					'sama'  => __( 'Sama (individual)', 'tystudio-japanese-tax-and-store-records' ),
					'onchu' => __( 'Onchu (organization)', 'tystudio-japanese-tax-and-store-records' ),
				),
			);
		}
		if ( $state['delivery'] ) {
			$dates = Settings::deliveryDates( $state, new Clock() );
			if ( array() === $dates ) {
				return $fields; }
			$fields['delivery-date'] = array(
				'label'    => __( 'Requested delivery date (YYYY-MM-DD)', 'tystudio-japanese-tax-and-store-records' ),
				'location' => 'order',
				'type'     => 'text',
				'priority' => 110,
				'required' => $state['require_delivery_date'],
			);
			if ( null !== $dates ) {
				$fields['delivery-date']['type']    = 'select';
				$fields['delivery-date']['label']   = __( 'Requested delivery date', 'tystudio-japanese-tax-and-store-records' );
				$fields['delivery-date']['options'] = array_combine( $dates, self::date_labels( $dates, $state['japanese_date_labels'] ) );
			} else {
				// Classic shows a date picker that starts at the earliest date; Blocks keeps its text field.
				$fields['delivery-date']['min'] = Settings::firstDeliveryDay( $state, new Clock() );
			}
			if ( $state['slots'] ) {
				$fields['delivery-time'] = array(
					'label'    => __( 'Requested delivery time', 'tystudio-japanese-tax-and-store-records' ),
					'location' => 'order',
					'type'     => 'select',
					'priority' => 120,
					'options'  => array_combine( $state['slots'], $state['slots'] ),
					'required' => $state['require_delivery_time'],
				);
			}
		}
		return $fields;
	}

	/**
	 * Option labels for the delivery dates, with the weekday, in Japan time. The year is shown only when
	 * the list reaches into another year. With the shop's Japanese date setting the labels are always
	 * Japanese with the year, whatever the site language. The option values stay Y-m-d.
	 *
	 * @param list<string> $dates Y-m-d dates.
	 * @return list<string>
	 */
	private static function date_labels( array $dates, bool $japanese ): array {
		$zone     = new \DateTimeZone( 'Asia/Tokyo' );
		$years    = array_unique( array_map( static fn( string $date ): string => substr( $date, 0, 4 ), $dates ) );
		$pattern  = count( $years ) > 1 || ( array() !== $dates && substr( $dates[0], 0, 4 ) !== wp_date( 'Y', null, $zone ) )
			/* translators: A delivery date option when the list reaches another year. 1: year, 2: month, 3: day of the month, each as a number, 4: abbreviated weekday. */
			? _x( '%4$s %1$s/%2$s/%3$s', 'delivery date option with year', 'tystudio-japanese-tax-and-store-records' )
			/* translators: A delivery date option. 2: month, 3: day of the month, each as a number, 4: abbreviated weekday. */
			: _x( '%4$s %2$s/%3$s', 'delivery date option', 'tystudio-japanese-tax-and-store-records' );
		// A translation with other placeholders than the four supplied would stop checkout, so the plain form is used instead.
		if ( 1 !== preg_match( '/\A(?:[^%]|%%|%[1-4]\$s)*\z/', $pattern ) ) {
			$pattern = '%4$s %1$s/%2$s/%3$s';
		}
		$weekdays = array( '日', '月', '火', '水', '木', '金', '土' );
		$labels   = array();
		foreach ( $dates as $date ) {
			$day      = new \DateTimeImmutable( $date, $zone );
			$labels[] = $japanese
				? $day->format( 'Y年n月j日' ) . ' (' . $weekdays[ (int) $day->format( 'w' ) ] . ')'
				: sprintf( $pattern, $day->format( 'Y' ), $day->format( 'n' ), $day->format( 'j' ), (string) wp_date( 'D', $day->getTimestamp(), $zone ) );
		}
		return $labels;
	}

	private static function validate( string $name, mixed $value, array $state ): ?WP_Error {
		if ( '' === $value || null === $value ) {
			return null; }
		$valid = is_string( $value ) && match ( $name ) {
			'furigana', 'family-furigana', 'given-furigana' => 1 === preg_match( '/\A[\p{L}\p{M}\p{Zs}・ー.\x27-]{1,96}\z/u', $value ),
			'honorific' => in_array( $value, array( 'sama', 'onchu' ), true ),
			'delivery-date' => Settings::availableDate( $value, $state['closed'], new Clock(), $state ),
			'delivery-time' => in_array( $value, $state['slots'], true ),
			default => false,
		};
		if ( $valid ) {
			return null; }
		return new WP_Error(
			'tytj_' . $name,
			'delivery-date' === $name
			? __( 'Choose today or a later delivery date when the shop is open.', 'tystudio-japanese-tax-and-store-records' )
			: __( 'Check the name pronunciation, honorific or requested delivery time.', 'tystudio-japanese-tax-and-store-records' )
		);
	}

	public static function locale( array $locales ): array {
		$order = array(
			'last_name'  => 10,
			'first_name' => 20,
			'company'    => 30,
			'country'    => 40,
			'postcode'   => 50,
			'state'      => 60,
			'city'       => 70,
			'address_1'  => 80,
			'address_2'  => 90,
		);
		foreach ( $order as $field => $priority ) {
			$locales['JP'][ $field ]['priority'] = $priority; }
		return $locales;
	}

	public static function postcode(): void {
		if ( is_checkout() && ! is_order_received_page() && has_action( 'tytj_enqueue_local_postcode_dictionary' ) ) {
			// Providers may supply the legacy synchronous lookup or a promise for a local data shard.
			do_action( 'tytj_enqueue_local_postcode_dictionary' );
			wp_enqueue_script( 'tytj-local-postcode', plugins_url( 'postcode.js', __FILE__ ), array(), '3', true );
		}
	}
}
