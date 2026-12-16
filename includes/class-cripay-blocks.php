<?php
/**
 * Cripay in the Cart and Checkout blocks.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the payment method with the Checkout block. The order is placed through the Store API, which calls the
 * gateway's process_payment() like the classic checkout does.
 */
final class Cripay_WC_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name, the gateway id.
	 *
	 * @var string
	 */
	protected $name = 'cripay';

	/**
	 * Loads the gateway settings.
	 */
	public function initialize() {
		$settings       = get_option( 'woocommerce_cripay_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Offered in the block exactly when the classic checkout offers it.
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways['cripay'] ) && $gateways['cripay']->is_available();
	}

	/**
	 * The block script (no build step: plain JavaScript over the globals WooCommerce and WordPress provide).
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'cripay-wc-checkout-block',
			CRIPAY_WC_URL . 'assets/js/checkout-block.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CRIPAY_WC_VERSION,
			true
		);
		return array( 'cripay-wc-checkout-block' );
	}

	/**
	 * Data the script reads with getSetting( 'cripay_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title', __( 'Crypto (USDT, USDC, Bitcoin)', 'cripay-for-woocommerce' ) ),
			'description' => $this->get_setting( 'description', '' ),
			'icon'        => CRIPAY_WC_URL . 'assets/images/cripay-mark.svg',
			'supports'    => array( 'products' ),
		);
	}
}
