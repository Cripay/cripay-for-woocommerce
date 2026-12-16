<?php
/**
 * Unit tests of the money code that runs without WordPress: amount comparison, webhook signature and the decision
 * a verified event takes on an order. No dependencies:
 *
 *   php plugins/woocommerce/tests/run.php
 *
 * The signature cases use examples/webhooks/fixture.json, the fixture the SDK and the other samples are checked against.
 *
 * @package Cripay_For_WooCommerce
 */

// phpcs:disable -- test script, not shipped in the plugin zip.

define( 'ABSPATH', __DIR__ . '/' );

function __( $text, $domain = '' ) { // Translation stub.
	return $text;
}

require __DIR__ . '/../includes/class-cripay-money.php';
require __DIR__ . '/../includes/class-cripay-signature.php';
require __DIR__ . '/../includes/class-cripay-order-sync.php';

$failures = 0;
$count    = 0;
function check( $name, $actual, $expected ) {
	global $failures, $count;
	$count++;
	if ( $actual === $expected ) {
		return;
	}
	$failures++;
	fwrite( STDERR, "FAIL {$name}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n" );
}

// Amounts.
check( 'normalize 25.00', Cripay_WC_Money::normalize( '25.00' ), '25' );
check( 'normalize 025.50', Cripay_WC_Money::normalize( '025.50' ), '25.5' );
check( 'normalize 0.00', Cripay_WC_Money::normalize( '0.00' ), '0' );
check( 'normalize int', Cripay_WC_Money::normalize( 7 ), '7' );
check( 'normalize negative', Cripay_WC_Money::normalize( '-1' ), null );
check( 'normalize exponent', Cripay_WC_Money::normalize( '1e3' ), null );
check( 'normalize float', Cripay_WC_Money::normalize( 25.5 ), null );
check( 'compare equal', Cripay_WC_Money::compare( '25.00', '25' ), 0 );
check( 'compare less', Cripay_WC_Money::compare( '24.99', '25.00' ), -1 );
check( 'compare more', Cripay_WC_Money::compare( '100.00', '99.999' ), 1 );
check( 'compare long fraction', Cripay_WC_Money::compare( '25.001', '25.0009' ), 1 );
check( 'compare invalid', Cripay_WC_Money::compare( 'abc', '1' ), null );
check( 'units zero', Cripay_WC_Money::units_positive( '0' ), false );
check( 'units 000', Cripay_WC_Money::units_positive( '000' ), false );
check( 'units positive', Cripay_WC_Money::units_positive( '1500000' ), true );
check( 'units null', Cripay_WC_Money::units_positive( null ), false );

// Signature.
$fixture = json_decode( file_get_contents( __DIR__ . '/../../../examples/webhooks/fixture.json' ), true );
$ts      = (string) $fixture['timestamp'];
check( 'fixture verifies', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts, $fixture['secret'], $fixture['timestamp'] + 10 ), true );
check( 'rotation: second value matches', Cripay_WC_Signature::verify( $fixture['body'], 'v1=' . str_repeat( 'a', 64 ) . ', ' . $fixture['signature'], $ts, $fixture['secret'], $fixture['timestamp'] ), true );
check( 'wrong secret', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts, 'whsec_other', $fixture['timestamp'] ), false );
check( 'empty secret', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts, '', $fixture['timestamp'] ), false );
check( 'body changed', Cripay_WC_Signature::verify( $fixture['body'] . ' ', $fixture['signature'], $ts, $fixture['secret'], $fixture['timestamp'] ), false );
check( 'timestamp changed', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], (string) ( $fixture['timestamp'] + 1 ), $fixture['secret'], $fixture['timestamp'] ), false );
check( 'too old', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts, $fixture['secret'], $fixture['timestamp'] + 301 ), false );
check( 'too far ahead', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts, $fixture['secret'], $fixture['timestamp'] - 301 ), false );
check( 'non-numeric timestamp', Cripay_WC_Signature::verify( $fixture['body'], $fixture['signature'], $ts . 'x', $fixture['secret'], $fixture['timestamp'] ), false );
check( 'v0 scheme ignored', Cripay_WC_Signature::verify( $fixture['body'], str_replace( 'v1=', 'v0=', $fixture['signature'] ), $ts, $fixture['secret'], $fixture['timestamp'] ), false );
check( 'bare hex ignored', Cripay_WC_Signature::verify( $fixture['body'], substr( $fixture['signature'], 3 ), $ts, $fixture['secret'], $fixture['timestamp'] ), false );

// Decisions.
function event( $type, array $payment = array(), array $envelope = array() ) {
	return array_merge(
		array(
			'id'   => 'evt_' . md5( $type . json_encode( $payment ) ),
			'type' => $type,
			'mode' => 'test',
			'data' => array(
				'payment_intent' => array_merge(
					array(
						'id'         => 'pay_1',
						'amount'     => '25.00',
						'currency'   => 'USD',
						'mode'       => 'test',
						'paid_units' => '0',
					),
					$payment
				),
			),
		),
		$envelope
	);
}
function order( array $over = array() ) {
	return array_merge(
		array(
			'paid'           => false,
			'status'         => 'pending',
			'transaction_id' => '',
			'total'          => '25.00',
			'currency'       => 'USD',
			'latest'         => 'pay_1',
			'payments'       => array(
				'pay_1' => array(
					'amount'   => '25.00',
					'currency' => 'USD',
					'mode'     => 'test',
				),
			),
			'events'         => array(),
		),
		$over
	);
}
function decision( array $event, array $order ) {
	$d = Cripay_WC_Order_Sync::decide( $event, $order );
	return $d['action'] . ':' . $d['reason'];
}

check( 'confirmed completes', decision( event( 'payment.confirmed' ), order() ), 'complete:confirmed' );
check( 'overpaid completes', decision( event( 'payment.overpaid' ), order() ), 'complete:overpaid' );
check( 'confirmed completes a failed order (late transfer)', decision( event( 'payment.confirmed', array( 'paid_late' => true ) ), order( array( 'status' => 'failed' ) ) ), 'complete:confirmed' );
check( 'confirmed completes a cancelled order', decision( event( 'payment.confirmed' ), order( array( 'status' => 'cancelled' ) ) ), 'complete:confirmed' );
check( 'confirmed of an older payment of the order completes it', decision( event( 'payment.confirmed', array( 'id' => 'pay_0' ) ), order( array( 'payments' => array( 'pay_0' => array( 'amount' => '25.00', 'currency' => 'USD', 'mode' => 'test' ), 'pay_1' => array( 'amount' => '25.00', 'currency' => 'USD', 'mode' => 'test' ) ) ) ) ), 'complete:confirmed' );
check( 'unknown payment ignored', decision( event( 'payment.confirmed', array( 'id' => 'pay_other' ) ), order() ), 'ignore:unknown_payment' );
check( 'no payments recorded ignored', decision( event( 'payment.confirmed' ), order( array( 'payments' => array() ) ) ), 'ignore:unknown_payment' );
check( 'live event for a test payment ignored', decision( event( 'payment.confirmed', array( 'mode' => 'live' ), array( 'mode' => 'live' ) ), order() ), 'ignore:mode_mismatch' );
check( 'legacy payment without mode accepted', decision( event( 'payment.confirmed', array(), array( 'mode' => 'live' ) ), order( array( 'payments' => array( 'pay_1' => array( 'amount' => '25.00', 'currency' => 'USD', 'mode' => '' ) ) ) ) ), 'complete:confirmed' );
check( 'amount other than recorded: note only', decision( event( 'payment.confirmed', array( 'amount' => '2.50' ) ), order() ), 'note:amount_mismatch' );
check( 'currency other than recorded: note only', decision( event( 'payment.confirmed', array( 'currency' => 'EUR' ) ), order() ), 'note:amount_mismatch' );
check( 'same amount written differently', decision( event( 'payment.confirmed', array( 'amount' => '25' ) ), order() ), 'complete:confirmed' );
check( 'order total raised after the payment: hold', decision( event( 'payment.confirmed' ), order( array( 'total' => '30.00' ) ) ), 'hold:total_changed' );
check( 'order total lowered after the payment: complete', decision( event( 'payment.confirmed' ), order( array( 'total' => '20.00' ) ) ), 'complete:confirmed' );
check( 'order currency changed after the payment: hold', decision( event( 'payment.confirmed' ), order( array( 'currency' => 'EUR' ) ) ), 'hold:total_changed' );
check( 'already paid by this payment: ignore', decision( event( 'payment.confirmed' ), order( array( 'paid' => true, 'status' => 'processing', 'transaction_id' => 'pay_1' ) ) ), 'ignore:already_paid' );
check( 'already paid by another payment: note', decision( event( 'payment.confirmed' ), order( array( 'paid' => true, 'status' => 'processing', 'transaction_id' => 'pay_0' ) ) ), 'note:second_payment' );
check( 'already paid by another method: note', decision( event( 'payment.overpaid' ), order( array( 'paid' => true, 'status' => 'completed', 'transaction_id' => '' ) ) ), 'note:second_payment' );
check( 'event handled before: ignore', decision( event( 'payment.confirmed' ), order( array( 'events' => array( event( 'payment.confirmed' )['id'] ) ) ) ), 'ignore:duplicate_event' );
check( 'held: on hold', decision( event( 'payment.held' ), order() ), 'hold:held' );
check( 'held after paid: note', decision( event( 'payment.held' ), order( array( 'paid' => true, 'status' => 'processing', 'transaction_id' => 'pay_1' ) ) ), 'note:held_after_paid' );
check( 'expired, nothing paid: fail', decision( event( 'payment.expired' ), order() ), 'fail:expired' );
check( 'failed, nothing paid: fail', decision( event( 'payment.failed' ), order() ), 'fail:failed' );
check( 'expired, part paid: hold', decision( event( 'payment.expired', array( 'paid_units' => '12000000' ) ), order() ), 'hold:ended_partly_paid' );
check( 'expired, part paid, order on hold already: note', decision( event( 'payment.expired', array( 'paid_units' => '12000000' ) ), order( array( 'status' => 'on-hold' ) ) ), 'note:ended_partly_paid' );
check( 'expired of an older payment: ignore', decision( event( 'payment.expired', array( 'id' => 'pay_0' ) ), order( array( 'payments' => array( 'pay_0' => array( 'amount' => '25.00', 'currency' => 'USD', 'mode' => 'test' ), 'pay_1' => array( 'amount' => '25.00', 'currency' => 'USD', 'mode' => 'test' ) ) ) ) ), 'ignore:not_the_open_payment' );
check( 'expired on a paid order: ignore', decision( event( 'payment.expired' ), order( array( 'paid' => true, 'status' => 'processing' ) ) ), 'ignore:not_the_open_payment' );
check( 'expired on an order on hold: ignore', decision( event( 'payment.expired' ), order( array( 'status' => 'on-hold' ) ) ), 'ignore:not_pending' );
check( 'expired on a cancelled order: ignore', decision( event( 'payment.expired' ), order( array( 'status' => 'cancelled' ) ) ), 'ignore:not_pending' );
check( 'processing: note', decision( event( 'payment.processing' ), order() ), 'note:processing' );
check( 'underpaid: note', decision( event( 'payment.underpaid', array( 'paid_units' => '1' ) ), order() ), 'note:underpaid' );
check( 'underpaid after paid: ignore', decision( event( 'payment.underpaid' ), order( array( 'paid' => true, 'status' => 'processing' ) ) ), 'ignore:already_paid' );
check( 'created: ignore', decision( event( 'payment.created' ), order() ), 'ignore:unhandled_type' );
check( 'payout event: ignore', decision( array( 'id' => 'evt_x', 'type' => 'payout.confirmed', 'mode' => 'test', 'data' => array( 'payout' => array( 'id' => 'po_1' ) ) ), order() ), 'ignore:not_a_payment_event' );
check( 'missing payment: ignore', decision( array( 'id' => 'evt_x', 'type' => 'payment.confirmed', 'mode' => 'test', 'data' => array() ), order() ), 'ignore:not_a_payment_event' );

// Every reason decide() returns has its own note.
foreach ( array( 'confirmed', 'overpaid', 'second_payment', 'total_changed', 'amount_mismatch', 'held', 'held_after_paid', 'ended_partly_paid', 'expired', 'failed', 'processing', 'underpaid' ) as $reason ) {
	$note = Cripay_WC_Order_Sync::note( $reason, array( 'id' => 'pay_1', 'amount' => '25.00', 'currency' => 'USD', 'asset' => 'USDT', 'chain' => 'tron', 'tx_hash' => '0xabc' ) );
	check( "note {$reason}", false === strpos( $note, ': ' . $reason . '.' ) && false !== strpos( $note, 'pay_1' ), true );
}

echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
