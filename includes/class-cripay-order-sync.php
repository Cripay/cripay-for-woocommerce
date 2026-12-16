<?php
/**
 * What a verified Cripay payment event does to its WooCommerce order.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The decision (decide()) is a pure function of the event and the order's state, so it can be tested without
 * WordPress; apply() carries it out on the WC_Order.
 *
 * Rules:
 *  - Only payments this plugin created for the order count: the payment id must be one the order recorded, with the
 *    same mode (test or live), amount and currency it was created with.
 *  - payment.confirmed and payment.overpaid complete the order once (payment_complete()), and only when the payment
 *    covers the order's current total in the order's currency; otherwise the order goes on hold for the merchant.
 *  - payment.held (funds from an address on a sanctions list) puts the order on hold: do not ship.
 *  - payment.expired and payment.failed of the order's latest payment fail a pending order when nothing arrived; when
 *    part of the amount reached the merchant's wallet the order goes on hold instead. A transfer that arrives late
 *    still confirms the payment, and the confirmation completes a failed order.
 *  - payment.processing and payment.underpaid only add a note: the payment can still complete.
 *  - A second payment confirmed for an order already paid adds a note: the merchant refunds it from their wallet.
 *  - An event already handled (same event id) does nothing.
 */
final class Cripay_WC_Order_Sync {

	const META_PAYMENTS = '_cripay_payments';
	const META_LATEST   = '_cripay_payment_id';
	const META_EVENTS   = '_cripay_events';

	/** Event ids remembered per order. */
	const EVENTS_KEPT = 50;

	/**
	 * Decides what an event does to an order.
	 *
	 * @param array $event The verified event: `id`, `type`, `mode`, `data.payment_intent`.
	 * @param array $order State: `paid` (bool), `status`, `transaction_id`, `total`, `currency`, `latest` (payment id),
	 *                     `payments` (payment id => array( 'amount', 'currency', 'mode' )), `events` (handled ids).
	 * @return array `array( 'action' => ignore|note|complete|hold|fail, 'reason' => string )`.
	 */
	public static function decide( array $event, array $order ) {
		$type    = isset( $event['type'] ) ? (string) $event['type'] : '';
		$payment = $event['data']['payment_intent'] ?? null;
		if ( 0 !== strpos( $type, 'payment.' ) || ! is_array( $payment ) || empty( $payment['id'] ) ) {
			return self::result( 'ignore', 'not_a_payment_event' );
		}
		$id       = (string) $payment['id'];
		$payments = isset( $order['payments'] ) && is_array( $order['payments'] ) ? $order['payments'] : array();
		if ( ! isset( $payments[ $id ] ) || ! is_array( $payments[ $id ] ) ) {
			return self::result( 'ignore', 'unknown_payment' );
		}
		$event_id = isset( $event['id'] ) ? (string) $event['id'] : '';
		if ( '' !== $event_id && in_array( $event_id, (array) ( $order['events'] ?? array() ), true ) ) {
			return self::result( 'ignore', 'duplicate_event' );
		}

		$recorded   = $payments[ $id ];
		$event_mode = isset( $event['mode'] ) ? (string) $event['mode'] : (string) ( $payment['mode'] ?? '' );
		// Orders paid before 1.0.0 recorded no mode; every later one did.
		if ( '' !== (string) ( $recorded['mode'] ?? '' ) && $event_mode !== (string) $recorded['mode'] ) {
			return self::result( 'ignore', 'mode_mismatch' );
		}
		if ( strtoupper( (string) ( $payment['currency'] ?? '' ) ) !== strtoupper( (string) ( $recorded['currency'] ?? '' ) )
			|| 0 !== Cripay_WC_Money::compare( $payment['amount'] ?? null, $recorded['amount'] ?? null ) ) {
			return self::result( 'note', 'amount_mismatch' );
		}

		$paid = ! empty( $order['paid'] );
		switch ( $type ) {
			case 'payment.confirmed':
			case 'payment.overpaid':
				if ( $paid ) {
					return (string) ( $order['transaction_id'] ?? '' ) === $id ? self::result( 'ignore', 'already_paid' ) : self::result( 'note', 'second_payment' );
				}
				// The order may have been edited after the payment was created: complete it only when the payment
				// covers its current total, in its currency.
				$covers = Cripay_WC_Money::compare( $recorded['amount'] ?? null, $order['total'] ?? null );
				if ( strtoupper( (string) ( $recorded['currency'] ?? '' ) ) !== strtoupper( (string) ( $order['currency'] ?? '' ) ) || null === $covers || -1 === $covers ) {
					return self::result( 'hold', 'total_changed' );
				}
				return self::result( 'complete', 'payment.overpaid' === $type ? 'overpaid' : 'confirmed' );

			case 'payment.held':
				return $paid ? self::result( 'note', 'held_after_paid' ) : self::result( 'hold', 'held' );

			case 'payment.expired':
			case 'payment.failed':
				if ( $paid || (string) ( $order['latest'] ?? '' ) !== $id ) {
					return self::result( 'ignore', 'not_the_open_payment' );
				}
				if ( Cripay_WC_Money::units_positive( $payment['paid_units'] ?? null ) ) {
					return in_array( (string) ( $order['status'] ?? '' ), array( 'pending', 'failed' ), true ) ? self::result( 'hold', 'ended_partly_paid' ) : self::result( 'note', 'ended_partly_paid' );
				}
				return 'pending' === (string) ( $order['status'] ?? '' ) ? self::result( 'fail', 'payment.expired' === $type ? 'expired' : 'failed' ) : self::result( 'ignore', 'not_pending' );

			case 'payment.processing':
			case 'payment.underpaid':
				return $paid ? self::result( 'ignore', 'already_paid' ) : self::result( 'note', 'payment.processing' === $type ? 'processing' : 'underpaid' );
		}
		return self::result( 'ignore', 'unhandled_type' );
	}

	/**
	 * The order's state as decide() reads it.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function state( $order ) {
		return array(
			'paid'           => $order->is_paid(),
			'status'         => $order->get_status(),
			'transaction_id' => (string) $order->get_transaction_id(),
			'total'          => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
			'currency'       => $order->get_currency(),
			'latest'         => (string) $order->get_meta( self::META_LATEST ),
			'payments'       => self::payments( $order ),
			'events'         => (array) $order->get_meta( self::META_EVENTS ),
		);
	}

	/**
	 * Payments created for the order: payment id => amount, currency and mode at creation.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function payments( $order ) {
		$payments = $order->get_meta( self::META_PAYMENTS );
		$payments = is_array( $payments ) ? $payments : array();
		// The single-file gateway published before 1.0.0 stored only the payment id, created for the order's total.
		$legacy = (string) $order->get_meta( self::META_LATEST );
		if ( ! $payments && '' !== $legacy ) {
			$payments[ $legacy ] = array(
				'amount'   => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
				'currency' => $order->get_currency(),
				'mode'     => '',
			);
		}
		return $payments;
	}

	/**
	 * Records a payment created for the order and makes it the order's open payment. The caller saves the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment object returned by the API.
	 */
	public static function record_payment( $order, array $payment ) {
		$payments                           = self::payments( $order );
		$payments[ (string) $payment['id'] ] = array(
			'amount'   => (string) ( $payment['amount'] ?? '' ),
			'currency' => strtoupper( (string) ( $payment['currency'] ?? '' ) ),
			'mode'     => (string) ( $payment['mode'] ?? '' ),
		);
		$order->update_meta_data( self::META_PAYMENTS, $payments );
		$order->update_meta_data( self::META_LATEST, (string) $payment['id'] );
	}

	/**
	 * Carries out a decision on the order and saves it.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $event    The verified event.
	 * @param array    $decision Result of decide().
	 */
	public static function apply( $order, array $event, array $decision ) {
		if ( 'ignore' === $decision['action'] ) {
			return;
		}
		$payment = $event['data']['payment_intent'];
		$note    = self::note( $decision['reason'], $payment );
		switch ( $decision['action'] ) {
			case 'complete':
				$order->add_order_note( $note );
				$order->payment_complete( (string) $payment['id'] );
				break;
			case 'hold':
				$order->update_status( 'on-hold', $note );
				break;
			case 'fail':
				$order->update_status( 'failed', $note );
				break;
			default:
				$order->add_order_note( $note );
		}
		$events   = (array) $order->get_meta( self::META_EVENTS );
		$events[] = (string) ( $event['id'] ?? '' );
		$order->update_meta_data( self::META_EVENTS, array_slice( array_values( array_filter( $events ) ), -self::EVENTS_KEPT ) );
		$order->save();
	}

	/**
	 * The order note for a decision.
	 *
	 * @param string $reason  Reason returned by decide().
	 * @param array  $payment The event's payment.
	 * @return string
	 */
	public static function note( $reason, array $payment ) {
		$id    = (string) ( $payment['id'] ?? '' );
		$where = '';
		if ( ! empty( $payment['asset'] ) && ! empty( $payment['chain'] ) ) {
			/* translators: 1: coin, for example USDT; 2: network, for example tron. */
			$where = sprintf( __( '%1$s on %2$s', 'cripay-for-woocommerce' ), $payment['asset'], $payment['chain'] );
		}
		$tx = ! empty( $payment['tx_hash'] ) ? (string) $payment['tx_hash'] : '';

		switch ( $reason ) {
			case 'confirmed':
			case 'overpaid':
				/* translators: 1: Cripay payment id; 2: amount and currency, for example 25.00 USD. */
				$note = sprintf( __( 'Cripay payment %1$s confirmed for %2$s.', 'cripay-for-woocommerce' ), $id, $payment['amount'] . ' ' . $payment['currency'] );
				if ( '' !== $where ) {
					/* translators: %s: coin and network, for example USDT on tron. */
					$note .= ' ' . sprintf( __( 'Paid in %s.', 'cripay-for-woocommerce' ), $where );
				}
				if ( '' !== $tx ) {
					/* translators: %s: transaction hash. */
					$note .= ' ' . sprintf( __( 'Transaction: %s.', 'cripay-for-woocommerce' ), $tx );
				}
				if ( 'overpaid' === $reason ) {
					$note .= ' ' . __( 'The customer sent more than the price and all of it reached your wallet; refund the difference from your wallet if you want to.', 'cripay-for-woocommerce' );
				}
				if ( ! empty( $payment['paid_late'] ) ) {
					$note .= ' ' . __( 'The transfer arrived after the payment window had closed.', 'cripay-for-woocommerce' );
				}
				if ( ! empty( $payment['simulated'] ) ) {
					$note .= ' ' . __( 'Test mode: completed by the simulator, no real money moved.', 'cripay-for-woocommerce' );
				}
				return $note;
			case 'second_payment':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s was also paid, but this order had already been paid. The money is in your wallet: refund the customer from it if the second payment was a mistake.', 'cripay-for-woocommerce' ), $id );
			case 'total_changed':
				/* translators: 1: Cripay payment id; 2: amount and currency paid. */
				return sprintf( __( 'Cripay payment %1$s confirmed for %2$s, which is less than the order total now. The order is on hold: check the order and ask the customer for the difference.', 'cripay-for-woocommerce' ), $id, $payment['amount'] . ' ' . $payment['currency'] );
			case 'amount_mismatch':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay sent an event for payment %s with an amount or currency other than the one it was created with. Nothing was changed; check the payment in your Cripay console.', 'cripay-for-woocommerce' ), $id );
			case 'held':
			case 'held_after_paid':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s is on hold: the money came from an address on a sanctions list. Do not ship or use the funds; contact Cripay support, which reviews the payment.', 'cripay-for-woocommerce' ), $id );
			case 'ended_partly_paid':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s ended with only part of the amount received; that part is in your wallet. Contact the customer to collect the rest or refund it.', 'cripay-for-woocommerce' ), $id );
			case 'expired':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s expired with nothing received. A transfer that still arrives within 24 hours completes this order; the customer can also pay again from their account.', 'cripay-for-woocommerce' ), $id );
			case 'failed':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s failed: the transaction did not go through. The customer can pay again from their account.', 'cripay-for-woocommerce' ), $id );
			case 'processing':
				if ( '' !== $where ) {
					/* translators: 1: Cripay payment id; 2: coin and network. */
					return sprintf( __( 'Cripay payment %1$s: the transfer in %2$s is on the network and waiting for confirmations.', 'cripay-for-woocommerce' ), $id, $where );
				}
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s: the transfer is on the network and waiting for confirmations.', 'cripay-for-woocommerce' ), $id );
			case 'underpaid':
				/* translators: %s: Cripay payment id. */
				return sprintf( __( 'Cripay payment %s: less than the full amount arrived. The checkout shows the customer what is missing; the order completes when the rest arrives.', 'cripay-for-woocommerce' ), $id );
		}
		/* translators: 1: Cripay payment id; 2: event reason. */
		return sprintf( __( 'Cripay payment %1$s: %2$s.', 'cripay-for-woocommerce' ), $id, $reason );
	}

	/**
	 * A decision.
	 *
	 * @param string $action ignore|note|complete|hold|fail.
	 * @param string $reason Why.
	 * @return array
	 */
	private static function result( $action, $reason ) {
		return array(
			'action' => $action,
			'reason' => $reason,
		);
	}
}
