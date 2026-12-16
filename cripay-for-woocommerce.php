<?php
/**
 * Plugin Name:          Cripay for WooCommerce
 * Plugin URI:           https://cripay.app/integrations/woocommerce
 * Description:          Accept USDT, USDC and Bitcoin in WooCommerce. Customers pay on Cripay's hosted checkout, into your own wallet or your Cripay Wallet.
 * Version:              1.0.1
 * Requires at least:    6.7
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Cripay
 * Author URI:           https://cripay.app
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          cripay-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.6
 * WC tested up to:      11.3
 *
 * @package Cripay_For_WooCommerce
 */

/*
 * Cripay for WooCommerce is free software: you can redistribute it and/or modify it under the terms of the GNU General
 * Public License as published by the Free Software Foundation, either version 2 of the License, or (at your option)
 * any later version. It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the
 * implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more
 * details: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'CRIPAY_WC_VERSION', '1.0.1' );
define( 'CRIPAY_WC_FILE', __FILE__ );
define( 'CRIPAY_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRIPAY_WC_URL', plugin_dir_url( __FILE__ ) );

require_once CRIPAY_WC_DIR . 'includes/class-cripay-money.php';
require_once CRIPAY_WC_DIR . 'includes/class-cripay-signature.php';
require_once CRIPAY_WC_DIR . 'includes/class-cripay-api.php';
require_once CRIPAY_WC_DIR . 'includes/class-cripay-order-sync.php';
require_once CRIPAY_WC_DIR . 'includes/class-cripay-webhook.php';
require_once CRIPAY_WC_DIR . 'includes/class-cripay-admin.php';

// Order storage in custom tables (HPOS) and the Cart and Checkout blocks: every order access goes through WC_Order.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRIPAY_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRIPAY_WC_FILE, true );
		}
	}
);

// Bundled translations (Spanish, Portuguese) for sites that install the plugin from a zip. WordPress loads a
// plugin's translations just in time from wp-content/languages/plugins; only when it has none for this locale does
// it look in the plugin's own languages folder. A translation from translate.wordpress.org always wins.
add_filter(
	'lang_dir_for_domain',
	static function ( $path, $domain, $locale ) {
		if ( 'cripay-for-woocommerce' !== $domain || $path ) {
			return $path;
		}
		$dir = CRIPAY_WC_DIR . 'languages/';
		return is_readable( $dir . $domain . '-' . $locale . '.mo' ) || is_readable( $dir . $domain . '-' . $locale . '.l10n.php' ) ? $dir : $path;
	},
	10,
	3
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		require_once CRIPAY_WC_DIR . 'includes/class-cripay-gateway.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'Cripay_WC_Gateway';
				return $gateways;
			}
		);

		Cripay_WC_Webhook::register();
		Cripay_WC_Admin::register();
	}
);

add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once CRIPAY_WC_DIR . 'includes/class-cripay-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Cripay_WC_Blocks() );
			}
		);
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( CRIPAY_WC_FILE ),
	static function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cripay' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'cripay-for-woocommerce' ) . '</a>' );
		return $links;
	}
);
