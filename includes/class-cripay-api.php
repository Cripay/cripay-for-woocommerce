<?php
/**
 * Calls to Cripay's API (https://api.cripay.app, documented at https://docs.cripay.app).
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * A small client over the WordPress HTTP API. Every call returns
 * `array( 'status' => int, 'body' => array|null, 'error' => string )`: status 0 when the request did not complete.
 */
final class Cripay_WC_API {

	const DEFAULT_URL = 'https://api.cripay.app';

	/** Payment events the plugin subscribes its webhook endpoint to. */
	const PAYMENT_EVENTS = array( 'payment.processing', 'payment.confirmed', 'payment.underpaid', 'payment.overpaid', 'payment.expired', 'payment.failed', 'payment.held' );

	/**
	 * API key (cpr_test_… or cpr_live_…).
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Client for one API key.
	 *
	 * @param string $key API key.
	 */
	public function __construct( $key ) {
		$this->key = trim( (string) $key );
	}

	/**
	 * Base URL of the API. Developers can point a staging site at another Cripay API with
	 * `define( 'CRIPAY_API_URL', 'https://…' );` in wp-config.php.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'CRIPAY_API_URL' ) ? (string) constant( 'CRIPAY_API_URL' ) : self::DEFAULT_URL;
		return untrailingslashit( $url );
	}

	/**
	 * Mode of a key from its prefix: "test", "live", or "" for something that is not a Cripay secret key.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function key_mode( $key ) {
		$key = trim( (string) $key );
		if ( 0 === strpos( $key, 'cpr_test_' ) ) {
			return 'test';
		}
		if ( 0 === strpos( $key, 'cpr_live_' ) ) {
			return 'live';
		}
		return '';
	}

	/**
	 * Sends one request.
	 *
	 * @param string     $method          HTTP method.
	 * @param string     $path            Path under the API, starting with /v1/.
	 * @param array|null $body            JSON body.
	 * @param string     $idempotency_key Idempotency-Key header for creates.
	 * @return array
	 */
	public function request( $method, $path, $body = null, $idempotency_key = '' ) {
		$headers = array(
			'Authorization' => 'Bearer ' . $this->key,
			'Accept'        => 'application/json',
			'User-Agent'    => self::user_agent(),
		);
		$args    = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		if ( '' !== $idempotency_key ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}
		return self::send( self::base_url() . $path, $args );
	}

	/**
	 * Creates a payment (POST /v1/payments).
	 *
	 * @param array  $body            Payment fields.
	 * @param string $idempotency_key Same key, same payment: a retried request never creates a second one.
	 * @return array
	 */
	public function create_payment( array $body, $idempotency_key ) {
		return $this->request( 'POST', '/v1/payments', $body, $idempotency_key );
	}

	/**
	 * Reads a payment (GET /v1/payments/{id}).
	 *
	 * @param string $id Payment id (pay_…).
	 * @return array
	 */
	public function get_payment( $id ) {
		return $this->request( 'GET', '/v1/payments/' . rawurlencode( $id ) );
	}

	/**
	 * Describes the key: mode, business and scopes (GET /v1/whoami).
	 *
	 * @return array
	 */
	public function whoami() {
		return $this->request( 'GET', '/v1/whoami' );
	}

	/**
	 * Registers this store's webhook URL in Cripay and returns its signing secret. An endpoint that already points at
	 * the URL gets a new secret instead (the old one stops signing at once), so connecting twice never leaves two
	 * endpoints sending the same events.
	 *
	 * @param string $url Webhook URL of this store.
	 * @return array `array( 'ok' => bool, 'id' => string, 'secret' => string, 'response' => array )`.
	 */
	public function connect_webhook( $url ) {
		$list = $this->request( 'GET', '/v1/webhook-endpoints' );
		if ( 200 !== $list['status'] ) {
			return array( 'ok' => false, 'id' => '', 'secret' => '', 'response' => $list );
		}
		$existing = null;
		foreach ( (array) ( $list['body']['data'] ?? array() ) as $endpoint ) {
			if ( is_array( $endpoint ) && isset( $endpoint['url'], $endpoint['id'] ) && $endpoint['url'] === $url ) {
				$existing = $endpoint;
				break;
			}
		}
		if ( $existing ) {
			$id       = (string) $existing['id'];
			$response = $this->request( 'POST', '/v1/webhook-endpoints/' . rawurlencode( $id ) . '/rotate-secret', array( 'revoke_previous' => true ) );
			if ( 200 === $response['status'] && 'active' !== ( $existing['status'] ?? 'active' ) ) {
				$this->request( 'PATCH', '/v1/webhook-endpoints/' . rawurlencode( $id ), array( 'status' => 'active' ) );
			}
		} else {
			$response = $this->request(
				'POST',
				'/v1/webhook-endpoints',
				array(
					'url'            => $url,
					'enabled_events' => self::PAYMENT_EVENTS,
					'description'    => substr( 'WooCommerce: ' . wp_parse_url( home_url(), PHP_URL_HOST ), 0, 200 ),
				)
			);
		}
		$secret = (string) ( $response['body']['secret'] ?? '' );
		$ok     = in_array( $response['status'], array( 200, 201 ), true ) && 0 === strpos( $secret, 'whsec_' );
		return array(
			'ok'       => $ok,
			'id'       => $ok ? (string) ( $response['body']['id'] ?? '' ) : '',
			'secret'   => $ok ? $secret : '',
			'response' => $response,
		);
	}

	/**
	 * Cripay's public configuration (GET /v1/public/config, no key): networks, coins and the currencies prices can be
	 * given in. Cached for an hour; a failed read is retried after five minutes.
	 *
	 * @return array|null
	 */
	public static function public_config() {
		$cache_key = 'cripay_wc_public_config_' . md5( self::base_url() );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return isset( $cached['config'] ) && is_array( $cached['config'] ) ? $cached['config'] : null;
		}
		$response = self::send(
			self::base_url() . '/v1/public/config',
			array(
				'method'  => 'GET',
				'timeout' => 5,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => self::user_agent(),
				),
			)
		);
		$config   = 200 === $response['status'] && is_array( $response['body'] ) ? $response['body'] : null;
		set_transient( $cache_key, array( 'config' => $config ), $config ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $config;
	}

	/**
	 * ISO 4217 codes Cripay accepts as a payment's currency (`fiat_currencies` in the public configuration).
	 * USD when the configuration does not list them or cannot be read.
	 *
	 * @return string[]
	 */
	public static function fiat_currencies() {
		$config = self::public_config();
		$codes  = array();
		if ( is_array( $config ) && isset( $config['fiat_currencies'] ) && is_array( $config['fiat_currencies'] ) ) {
			foreach ( $config['fiat_currencies'] as $code ) {
				if ( is_string( $code ) && preg_match( '/^[A-Za-z]{3}$/', $code ) ) {
					$codes[] = strtoupper( $code );
				}
			}
		}
		return $codes ? array_values( array_unique( $codes ) ) : array( 'USD' );
	}

	/**
	 * True when Cripay takes payments priced in this currency.
	 *
	 * @param string $currency ISO 4217 code.
	 * @return bool
	 */
	public static function currency_supported( $currency ) {
		return in_array( strtoupper( (string) $currency ), self::fiat_currencies(), true );
	}

	/**
	 * Live networks and their coins, from the public configuration: `array( 'Tron' => array( 'USDT' ), … )`.
	 *
	 * @return array<string, string[]>
	 */
	public static function live_networks() {
		$config   = self::public_config();
		$networks = array();
		foreach ( (array) ( is_array( $config ) ? ( $config['chains'] ?? array() ) : array() ) as $chain ) {
			if ( ! is_array( $chain ) || ! empty( $chain['is_testnet'] ) || empty( $chain['display_name'] ) ) {
				continue;
			}
			$coins = array();
			foreach ( (array) ( $chain['assets'] ?? array() ) as $asset ) {
				if ( is_array( $asset ) && ! empty( $asset['symbol'] ) && empty( $asset['native'] ) ) {
					$coins[] = (string) $asset['symbol'];
				}
				if ( is_array( $asset ) && 'BTC' === ( $asset['symbol'] ?? '' ) ) {
					$coins[] = 'BTC';
				}
			}
			$coins = array_values( array_unique( $coins ) );
			if ( $coins ) {
				$networks[ (string) $chain['display_name'] ] = $coins;
			}
		}
		return $networks;
	}

	/**
	 * Sends a request and decodes the JSON answer.
	 *
	 * @param string $url  Full URL.
	 * @param array  $args wp_remote_request arguments.
	 * @return array
	 */
	private static function send( $url, array $args ) {
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'body'   => null,
				'error'  => $response->get_error_message(),
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : null,
			'error'  => '',
		);
	}

	/**
	 * User-Agent sent with every call, so Cripay's request logs show where a call came from.
	 *
	 * @return string
	 */
	private static function user_agent() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown';
		return 'Cripay-WooCommerce/' . CRIPAY_WC_VERSION . ' WordPress/' . get_bloginfo( 'version' ) . ' WooCommerce/' . $wc;
	}

	/**
	 * Error code of an API answer (`error.code`), or "" when there is none.
	 *
	 * @param array $response Result of request().
	 * @return string
	 */
	public static function error_code( array $response ) {
		$code = $response['body']['error']['code'] ?? '';
		return is_string( $code ) ? $code : '';
	}
}
