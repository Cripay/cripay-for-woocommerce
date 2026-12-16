<?php
/**
 * Removes the plugin's settings when it is deleted from Plugins. Orders and their Cripay notes are kept.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_cripay_settings' );
delete_option( 'cripay_wc_alert' );
