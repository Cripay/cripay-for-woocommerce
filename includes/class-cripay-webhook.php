<?php
/**
 * The webhook endpoint Cripay posts payment events to: /wp-json/cripay/v1/webhook.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the signature on the exact bytes received, finds the order the payment was created for and applies the
 * event (Cripay_WC_Order_Sync). Answers 200 to every verified event, including those it ignores, so Cripay does not
 * retry them; 400 to a bad signature; 503 while another event of the same order is being applied (Cripay retries).
 */
final class Cripay_WC_Webhook {

	const ROUTE_NAMESPACE = 'cripay/v1';
	const ROUTE           = '/webhook';

	/**
	 * Hooks the REST route.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * The URL to register in Cripay.
	 *
	 * @return string
	 */
	public static function url() {
		return rest_url( self::ROUTE_NAMESPACE . self::ROUTE );
	}

	/**
	 * Registers the route.
	 */
	public static function register_route() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// Cripay's servers call this route without a WordPress login: the HMAC signature checked in handle()
				// is the authentication, and nothing is read or changed before it passes.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handles one delivery.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		$settings = get_option( 'woocommerce_cripay_settings', array() );
		$secret   = is_array( $settings ) && isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';
		$raw      = (string) $request->get_body();
		if ( ! Cripay_WC_Signature::verify( $raw, (string) $request->get_header( 'x_cryptopay_signature' ), (string) $request->get_header( 'x_cryptopay_timestamp' ), $secret, time() ) ) {
			self::log( 'warning', 'Webhook refused: the signature does not match this store\'s webhook secret, or the timestamp is too old.' );
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 400 );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_body' ), 400 );
		}
		$payment = $event['data']['payment_intent'] ?? null;
		if ( ! is_array( $payment ) ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}

		$order_id = self::order_id( $payment );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			// Another store on the same Cripay account, or a payment created outside WooCommerce. An order that exists
			// is still checked against the payments recorded on it (decide()): the customer may have switched to
			// another payment method after a Cripay payment was created, and that payment can still arrive.
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}

		if ( ! self::lock( $order->get_id() ) ) {
			return new WP_REST_Response( array( 'error' => 'busy' ), 503 );
		}
		try {
			$order    = wc_get_order( $order->get_id() ); // Fresh, now that no other event of this order is applied.
			$decision = Cripay_WC_Order_Sync::decide( $event, Cripay_WC_Order_Sync::state( $order ) );
			self::log( 'info', sprintf( 'Event %s (%s) for order %d: %s (%s).', (string) ( $event['id'] ?? '' ), (string) $event['type'], $order->get_id(), $decision['action'], $decision['reason'] ) );
			Cripay_WC_Order_Sync::apply( $order, $event, $decision );
		} finally {
			self::unlock( $order->get_id() );
		}
		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * The WooCommerce order id of a payment: the `wc_order_id` metadata the plugin sends, or, for payments created
	 * by the single-file gateway published before 1.0.0, `merchant_order_id`.
	 *
	 * @param array $payment The event's payment.
	 * @return int
	 */
	private static function order_id( array $payment ) {
		$meta = $payment['metadata']['wc_order_id'] ?? null;
		if ( is_scalar( $meta ) && ctype_digit( (string) $meta ) ) {
			return (int) $meta;
		}
		$merchant_order_id = $payment['merchant_order_id'] ?? null;
		return is_string( $merchant_order_id ) && ctype_digit( $merchant_order_id ) ? (int) $merchant_order_id : 0;
	}

	/**
	 * Takes the order's lock (a MySQL named lock, released at unlock() or when the connection ends), waiting up to
	 * ten seconds, so two events of the same order are never applied at once.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	private static function lock( $order_id ) {
		global $wpdb;
		// A named lock is not data: nothing to cache, and no WordPress API offers one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', self::lock_name( $order_id ) ) );
	}

	/**
	 * Releases the order's lock.
	 *
	 * @param int $order_id Order id.
	 */
	private static function unlock( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
	}

	/**
	 * Lock name, unique per site and order (MySQL caps names at 64 characters).
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private static function lock_name( $order_id ) {
		global $wpdb;
		return substr( 'cripay_' . md5( $wpdb->prefix . home_url() ) . '_' . (int) $order_id, 0, 64 );
	}

	/**
	 * Writes to WooCommerce → Status → Logs (source "cripay") when debug logging is on; warnings always.
	 *
	 * @param string $level   Log level.
	 * @param string $message Message.
	 */
	public static function log( $level, $message ) {
		$settings = get_option( 'woocommerce_cripay_settings', array() );
		$debug    = is_array( $settings ) && 'yes' === ( $settings['debug'] ?? 'no' );
		if ( ( $debug || 'info' !== $level ) && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'cripay' ) );
		}
	}
}
