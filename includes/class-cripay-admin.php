<?php
/**
 * Settings status panel, webhook connection and admin alerts.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin side of the plugin. Alerts are shown to users who can manage WooCommerce when a payment could not be created
 * for a reason the merchant has to fix (fee credit, payout wallet, key), and cleared by the next payment created.
 */
final class Cripay_WC_Admin {

	const ALERT_OPTION = 'cripay_wc_alert';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_cripay_wc_connect_webhook', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_cripay_wc_dismiss_alert', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * The gateway instance WooCommerce built.
	 *
	 * @return Cripay_WC_Gateway|null
	 */
	private static function gateway() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		return isset( $gateways['cripay'] ) && $gateways['cripay'] instanceof Cripay_WC_Gateway ? $gateways['cripay'] : null;
	}

	/**
	 * URL of the gateway's settings.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cripay' );
	}

	/**
	 * Registers the webhook in Cripay with the saved key and stores its secret.
	 *
	 * @param Cripay_WC_Gateway $gateway     Gateway.
	 * @param bool              $on_settings True when called while saving the settings (messages go to the settings page).
	 * @return bool
	 */
	public static function connect_webhook( $gateway, $on_settings ) {
		$api    = new Cripay_WC_API( (string) $gateway->get_option( 'api_key' ) );
		$result = $api->connect_webhook( Cripay_WC_Webhook::url() );
		if ( $result['ok'] ) {
			$gateway->save_setting( 'webhook_secret', $result['secret'] );
			$gateway->save_setting( 'webhook_endpoint', $result['id'] );
			$message = __( 'Webhook connected: Cripay will notify this store when payments are confirmed.', 'cripay-for-woocommerce' );
		} else {
			$message = self::connect_error( $result['response'] );
		}
		if ( $on_settings ) {
			if ( $result['ok'] ) {
				WC_Admin_Settings::add_message( $message );
			} else {
				WC_Admin_Settings::add_error( $message );
			}
		}
		Cripay_WC_Webhook::log( $result['ok'] ? 'info' : 'error', 'Webhook connection: ' . ( $result['ok'] ? 'ok' : wp_json_encode( $result['response']['body'] ?? $result['response']['error'] ) ) );
		return $result['ok'];
	}

	/**
	 * Why the webhook could not be connected, for the merchant.
	 *
	 * @param array $response API response.
	 * @return string
	 */
	private static function connect_error( array $response ) {
		$code = Cripay_WC_API::error_code( $response );
		if ( 401 === $response['status'] ) {
			return __( 'Cripay did not accept the API key. Copy it again from Cripay → Developers → API keys.', 'cripay-for-woocommerce' );
		}
		if ( 403 === $response['status'] ) {
			return __( 'This API key cannot manage webhooks. Create a key with the webhooks:write permission, or add the webhook by hand and paste its secret.', 'cripay-for-woocommerce' );
		}
		if ( 'webhook_endpoint_limit' === $code ) {
			return __( 'Your Cripay account already has the maximum number of webhook endpoints. Delete one you no longer use in Cripay → Developers → Webhooks, then save again.', 'cripay-for-woocommerce' );
		}
		if ( 400 === $response['status'] ) {
			/* translators: %s: webhook URL. */
			return sprintf( __( 'Cripay cannot reach %s. The store needs a public address (not localhost or a private network) for Cripay to confirm payments.', 'cripay-for-woocommerce' ), Cripay_WC_Webhook::url() );
		}
		return __( 'The webhook could not be connected right now. Save the settings again in a moment, or add it by hand in Cripay → Developers → Webhooks and paste its secret.', 'cripay-for-woocommerce' );
	}

	/**
	 * Admin action: connect the webhook again (link on the settings panel).
	 */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cripay-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'cripay_wc_connect_webhook' );
		$gateway = self::gateway();
		$ok      = $gateway ? self::connect_webhook( $gateway, false ) : false;
		wp_safe_redirect( add_query_arg( 'cripay_webhook', $ok ? 'connected' : 'failed', self::settings_url() ) );
		exit;
	}

	/**
	 * Admin action: dismiss the alert.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cripay-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'cripay_wc_dismiss_alert' );
		self::clear_alert();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Records why a payment could not be created: an alert for the merchant when they have to act, a log line always.
	 *
	 * @param array    $response API response.
	 * @param WC_Order $order    Order.
	 */
	public static function payment_creation_failed( array $response, $order ) {
		$code       = Cripay_WC_API::error_code( $response );
		$request_id = (string) ( $response['body']['error']['request_id'] ?? '' );
		Cripay_WC_Webhook::log( 'error', sprintf( 'Order %d: payment not created (HTTP %d %s %s) %s', $order->get_id(), $response['status'], $code, $request_id, '' !== $response['error'] ? $response['error'] : (string) ( $response['body']['error']['message'] ?? '' ) ) );

		$details = $response['body']['error']['details'] ?? array();
		$link    = '';
		switch ( true ) {
			case in_array( $code, array( 'fee_credit_exhausted', 'fee_credit_insufficient' ), true ):
				$message = __( 'Cripay refused a payment because your fee credit is used up. Customers cannot pay with crypto until you top it up.', 'cripay-for-woocommerce' );
				$link    = is_array( $details ) && ! empty( $details['top_up_url'] ) ? (string) $details['top_up_url'] : 'https://cripay.app/app/fee-credit';
				break;
			case in_array( $code, array( 'no_payout_address', 'evm_network_unavailable' ), true ):
				$message = __( 'Cripay refused a payment because your business has no payout wallet for the networks it accepts. Add one in Cripay → Profile → Payout wallets.', 'cripay-for-woocommerce' );
				$link    = 'https://cripay.app/app/profile/payout-wallets';
				break;
			case 'network_unavailable' === $code:
				$message = __( 'Cripay refused a payment because every network your business accepts is paused right now. Accept another network in Cripay → Profile → Networks and currencies.', 'cripay-for-woocommerce' );
				$link    = 'https://cripay.app/app/profile/networks';
				break;
			case 'unsupported_currency' === $code:
				/* translators: %s: currency code. */
				$message = sprintf( __( 'Cripay does not take payments priced in %s yet, so customers cannot pay with crypto in this currency.', 'cripay-for-woocommerce' ), $order->get_currency() );
				break;
			case in_array( $response['status'], array( 401, 403 ), true ):
				$message = __( 'Cripay did not accept the API key, so customers cannot pay with crypto. Check the key in the Cripay settings.', 'cripay-for-woocommerce' );
				$link    = self::settings_url();
				break;
			case 400 === $response['status'] || 409 === $response['status']:
				/* translators: %s: error message from Cripay's API. */
				$message = sprintf( __( 'Cripay refused a payment: %s', 'cripay-for-woocommerce' ), (string) ( $response['body']['error']['message'] ?? $code ) );
				break;
			default:
				return; // Network trouble, rate limit or a temporary outage: the customer is asked to retry.
		}
		update_option(
			self::ALERT_OPTION,
			array(
				'message' => $message,
				'link'    => $link,
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Clears the alert.
	 */
	public static function clear_alert() {
		if ( false !== get_option( self::ALERT_OPTION, false ) ) {
			delete_option( self::ALERT_OPTION );
		}
	}

	/**
	 * Shows the alert, and the result of a webhook connection.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Read-only display of the result of an action that was itself checked with a nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$webhook = isset( $_GET['cripay_webhook'] ) ? sanitize_key( wp_unslash( $_GET['cripay_webhook'] ) ) : '';
		if ( 'connected' === $webhook ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Webhook connected: Cripay will notify this store when payments are confirmed.', 'cripay-for-woocommerce' ) . '</p></div>';
		} elseif ( 'failed' === $webhook ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The webhook could not be connected. WooCommerce → Status → Logs (source "cripay") has the details.', 'cripay-for-woocommerce' ) . '</p></div>';
		}

		// The single-file gateway published on cripay.app before this plugin uses the same gateway id and webhook route.
		if ( class_exists( 'WC_Gateway_Cripay' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Cripay: the single-file Cripay gateway from cripay.app is still active. Deactivate and delete it in Plugins ("Cripay crypto payments for WooCommerce"); this plugin replaces it and keeps its settings and orders.', 'cripay-for-woocommerce' ) . '</p></div>';
		}

		$alert = get_option( self::ALERT_OPTION );
		if ( ! is_array( $alert ) || empty( $alert['message'] ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=cripay_wc_dismiss_alert' ), 'cripay_wc_dismiss_alert' );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cripay', 'cripay-for-woocommerce' ) . ':</strong> ' . esc_html( (string) $alert['message'] );
		if ( ! empty( $alert['link'] ) ) {
			echo ' <a href="' . esc_url( (string) $alert['link'] ) . '">' . esc_html__( 'Fix it', 'cripay-for-woocommerce' ) . '</a>';
		}
		echo ' · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'cripay-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Status panel at the top of the settings: key, webhook, currency and networks.
	 *
	 * @param Cripay_WC_Gateway $gateway Gateway.
	 */
	public static function status_panel( $gateway ) {
		$key      = (string) $gateway->get_option( 'api_key' );
		$mode     = Cripay_WC_API::key_mode( $key );
		$secret   = (string) $gateway->get_option( 'webhook_secret' );
		$currency = get_woocommerce_currency();
		$rows     = array();

		if ( '' === $mode ) {
			$rows[] = array( 'warning', __( 'API key', 'cripay-for-woocommerce' ), __( 'Not set. Sign up at cripay.app, then create a key in Developers → API keys and paste it below.', 'cripay-for-woocommerce' ) );
		} else {
			$who = self::whoami( $key );
			if ( is_array( $who ) ) {
				$business = (string) ( $who['merchant']['name'] ?? '' );
				if ( 'live' === $mode ) {
					/* translators: %s: business name in Cripay. */
					$text = sprintf( __( 'Live mode, business "%s": customers pay real money to your payout wallets, or to your Cripay Wallet on networks where you have none.', 'cripay-for-woocommerce' ), $business );
				} else {
					/* translators: %s: business name in Cripay. */
					$text = sprintf( __( 'Test mode, business "%s": payments are simulated, no real money moves.', 'cripay-for-woocommerce' ), $business );
				}
				$rows[] = array( 'ok', __( 'API key', 'cripay-for-woocommerce' ), $text );
			} else {
				$rows[] = array( 'error', __( 'API key', 'cripay-for-woocommerce' ), __( 'Cripay did not accept this key, or could not be reached. Check the key and save again.', 'cripay-for-woocommerce' ) );
			}
		}

		$connect = wp_nonce_url( admin_url( 'admin-post.php?action=cripay_wc_connect_webhook' ), 'cripay_wc_connect_webhook' );
		$rows[]  = array(
			'' !== $secret ? 'ok' : 'warning',
			__( 'Webhook', 'cripay-for-woocommerce' ),
			( '' !== $secret ? __( 'Connected.', 'cripay-for-woocommerce' ) : __( 'Not connected: orders cannot be marked paid until it is.', 'cripay-for-woocommerce' ) ) . ' ' . Cripay_WC_Webhook::url(),
			'' !== $mode ? $connect : '',
		);

		$supported = Cripay_WC_API::fiat_currencies();
		if ( Cripay_WC_API::currency_supported( $currency ) ) {
			$rows[] = array(
				'ok',
				__( 'Store currency', 'cripay-for-woocommerce' ),
				/* translators: %s: currency code, for example USD. */
				sprintf( __( '%s: supported.', 'cripay-for-woocommerce' ), $currency ),
			);
		} else {
			$rows[] = array(
				'error',
				__( 'Store currency', 'cripay-for-woocommerce' ),
				/* translators: 1: store currency code; 2: list of supported currency codes. */
				sprintf( __( 'Cripay does not take payments priced in %1$s yet, so it stays hidden at checkout. It takes %2$s today.', 'cripay-for-woocommerce' ), $currency, implode( ', ', $supported ) ),
			);
		}

		$networks = Cripay_WC_API::live_networks();
		if ( $networks ) {
			$parts = array();
			foreach ( $networks as $name => $coins ) {
				$parts[] = $name . ' (' . implode( ', ', $coins ) . ')';
			}
			$rows[] = array(
				'info',
				__( 'Networks', 'cripay-for-woocommerce' ),
				/* translators: %s: list of networks and coins. */
				sprintf( __( 'Live today: %s. Choose which ones your customers see in Cripay → Profile → Networks and currencies.', 'cripay-for-woocommerce' ), implode( '; ', $parts ) ),
			);
		}

		$colors = array(
			'ok'      => '#00a32a',
			'warning' => '#dba617',
			'error'   => '#d63638',
			'info'    => '#72aee6',
		);
		echo '<div class="cripay-status" style="background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:4px 16px;margin:16px 0;max-width:920px">';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row" style="padding:10px 10px 10px 0;width:180px"><span aria-hidden="true" style="display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:8px;background:' . esc_attr( $colors[ $row[0] ] ) . '"></span>' . esc_html( $row[1] ) . '</th><td style="padding:10px 0">' . esc_html( $row[2] );
			if ( ! empty( $row[3] ) ) {
				echo ' <a class="button button-small" href="' . esc_url( $row[3] ) . '">' . esc_html( '' !== $secret ? __( 'Connect again', 'cripay-for-woocommerce' ) : __( 'Connect webhook', 'cripay-for-woocommerce' ) ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * GET /v1/whoami for the key, cached for ten minutes.
	 *
	 * @param string $key API key.
	 * @return array|null
	 */
	private static function whoami( $key ) {
		$cache_key = 'cripay_wc_whoami_' . md5( Cripay_WC_API::base_url() . $key );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached['who'] ?? null;
		}
		$response = ( new Cripay_WC_API( $key ) )->whoami();
		$who      = 200 === $response['status'] && is_array( $response['body'] ) ? $response['body'] : null;
		set_transient( $cache_key, array( 'who' => $who ), $who ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $who;
	}
}
