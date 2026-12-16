<?php
/**
 * Exact comparison of decimal amounts written as strings ("25.00", "25", "0.5"), without floating point.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decimal strings as Cripay and WooCommerce write them.
 */
final class Cripay_WC_Money {

	/**
	 * The canonical form of a non-negative decimal string: no leading zeros in the whole part and no trailing zeros
	 * in the fraction ("025.50" → "25.5", "25.00" → "25"). Null when the value is not such a string.
	 *
	 * @param mixed $value Amount.
	 * @return string|null
	 */
	public static function normalize( $value ) {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(\d+)(?:\.(\d+))?$/', $value, $m ) ) {
			return null;
		}
		$whole = ltrim( $m[1], '0' );
		$frac  = isset( $m[2] ) ? rtrim( $m[2], '0' ) : '';
		if ( '' === $whole ) {
			$whole = '0';
		}
		return '' === $frac ? $whole : $whole . '.' . $frac;
	}

	/**
	 * Compares two decimal strings: -1, 0 or 1. Null when either is not a decimal string.
	 *
	 * @param mixed $a First amount.
	 * @param mixed $b Second amount.
	 * @return int|null
	 */
	public static function compare( $a, $b ) {
		$a = self::normalize( $a );
		$b = self::normalize( $b );
		if ( null === $a || null === $b ) {
			return null;
		}
		$a_parts = explode( '.', $a . '.' );
		$b_parts = explode( '.', $b . '.' );
		if ( strlen( $a_parts[0] ) !== strlen( $b_parts[0] ) ) {
			return strlen( $a_parts[0] ) < strlen( $b_parts[0] ) ? -1 : 1;
		}
		$width  = max( strlen( $a_parts[1] ), strlen( $b_parts[1] ) );
		$a_full = $a_parts[0] . str_pad( $a_parts[1], $width, '0' );
		$b_full = $b_parts[0] . str_pad( $b_parts[1], $width, '0' );
		$cmp    = strcmp( $a_full, $b_full );
		return 0 === $cmp ? 0 : ( $cmp < 0 ? -1 : 1 );
	}

	/**
	 * True when a string of digits (an amount in an asset's smallest unit) is greater than zero.
	 *
	 * @param mixed $units Amount in minor units.
	 * @return bool
	 */
	public static function units_positive( $units ) {
		return is_string( $units ) && 1 === preg_match( '/^\d*[1-9]\d*$/', $units );
	}
}
