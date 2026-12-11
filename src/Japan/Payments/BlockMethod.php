<?php
/** Registration of a local manual payment method with the Woo checkout block. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Japan\Payments;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class BlockMethod extends AbstractPaymentMethodType {
	public function __construct( string $id ) {
		$this->name = $id; }
	public function initialize() {}
	public function is_active() {
		return ( new ManualGateway( $this->name ) )->is_available(); }
	public function get_payment_method_script_handles() {
		wp_register_script( 'tytj-manual-payments', plugins_url( 'methods.js', __FILE__ ), array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ), '1', true );
		return array( 'tytj-manual-payments' );
	}
	public function get_payment_method_data() {
		$gateway = new ManualGateway( $this->name );
		return array(
			'title'       => $gateway->get_title(),
			'description' => $gateway->get_description(),
			'supports'    => $this->get_supported_features(),
		);
	}
}
