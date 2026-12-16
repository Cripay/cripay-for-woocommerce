<?php
/**
 * Verification of Cripay's webhook signature.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cripay signs "<timestamp>.<raw body>" with HMAC-SHA256 and the endpoint's secret, and sends
 * `X-CryptoPay-Signature: v1=<hex>` with `X-CryptoPay-Timestamp: <unix seconds>`. During a secret rotation the header
 * carries two comma-separated `v1=` values; any one that matches is enough.
 */
final class Cripay_WC_Signature {

	/** Oldest accepted timestamp, in seconds, either side of the current time. */
	const TOLERANCE = 300;

	/**
	 * True when the body was signed by Cripay with this secret within the tolerance.
	 *
	 * @param string $raw_body  The request body exactly as received, before any parsing.
	 * @param string $signature The X-CryptoPay-Signature header.
	 * @param string $timestamp The X-CryptoPay-Timestamp header.
	 * @param string $secret    The endpoint's signing secret (whsec_…).
	 * @param int    $now       Current Unix time.
	 * @return bool
	 */
	public static function verify( $raw_body, $signature, $timestamp, $secret, $now ) {
		$raw_body  = (string) $raw_body;
		$signature = (string) $signature;
		$timestamp = (string) $timestamp;
		$secret    = (string) $secret;
		if ( '' === $secret || '' === $timestamp || ! ctype_digit( $timestamp ) || abs( (int) $now - (int) $timestamp ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		foreach ( explode( ',', $signature ) as $part ) {
			$part = trim( $part );
			if ( 0 === strpos( $part, 'v1=' ) && hash_equals( $expected, substr( $part, 3 ) ) ) {
				return true;
			}
		}
		return false;
	}
}
