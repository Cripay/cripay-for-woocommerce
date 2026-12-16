<?php
/**
 * The Cripay payment method.
 *
 * @package Cripay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends the customer to Cripay's hosted checkout with the order's total; the webhook (Cripay_WC_Webhook) marks the
 * order paid. Coming back from the checkout never marks an order paid.
 */
class Cripay_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Builds the gateway from its saved settings.
	 */
	public function __construct() {
		$this->id                 = 'cripay';
		$this->icon               = CRIPAY_WC_URL . 'assets/images/cripay-mark.svg';
		$this->has_fields         = false;
		$this->method_title       = __( 'Cripay', 'cripay-for-woocommerce' );
		$this->method_description = __( 'Crypto payments on Cripay\'s hosted checkout: USDT, USDC and Bitcoin, paid into your own wallet or your Cripay Wallet. The order is marked paid when Cripay\'s signed webhook confirms the payment.', 'cripay-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou' ) );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable', 'cripay-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept crypto with Cripay', 'cripay-for-woocommerce' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'       => __( 'Title', 'cripay-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What customers see at checkout.', 'cripay-for-woocommerce' ),
				'default'     => __( 'Crypto (USDT, USDC, Bitcoin)', 'cripay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'       => __( 'Description', 'cripay-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title at checkout.', 'cripay-for-woocommerce' ),
				'default'     => __( 'Pay with USDT, USDC or Bitcoin from any wallet or exchange. You will complete the payment on Cripay\'s secure checkout.', 'cripay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'cripay-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'From your Cripay console → Developers → API keys. A cpr_test_… key takes test payments with the simulator; a cpr_live_… key takes real ones.', 'cripay-for-woocommerce' ),
				'default'     => '',
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'cripay-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Filled in for you when you save the API key (the plugin registers this store\'s webhook URL in Cripay). If that fails, add the webhook URL shown above in Cripay → Developers → Webhooks and paste its whsec_… secret here.', 'cripay-for-woocommerce' ),
				'default'     => '',
			),
			'payment_window' => array(
				'title'             => __( 'Payment window (minutes)', 'cripay-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'How long the customer has to send the payment, from 5 to 2880 minutes. A transfer that arrives up to 24 hours late still completes the order.', 'cripay-for-woocommerce' ),
				'default'           => '60',
				'custom_attributes' => array(
					'min'  => '5',
					'max'  => '2880',
					'step' => '1',
				),
				'desc_tip'          => true,
			),
			'debug'          => array(
				'title'       => __( 'Debug log', 'cripay-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log every Cripay request and webhook', 'cripay-for-woocommerce' ),
				'description' => __( 'In WooCommerce → Status → Logs, source "cripay". Errors are always logged.', 'cripay-for-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Only offered when it can complete: a key and a webhook secret are set, and Cripay takes the store's currency.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || '' === Cripay_WC_API::key_mode( $this->get_option( 'api_key' ) ) || '' === trim( (string) $this->get_option( 'webhook_secret' ) ) ) {
			return false;
		}
		return Cripay_WC_API::currency_supported( get_woocommerce_currency() );
	}

	/**
	 * Settings page: a status panel above the fields.
	 */
	public function admin_options() {
		Cripay_WC_Admin::status_panel( $this );
		parent::admin_options();
	}

	/**
	 * Accepts only Cripay secret keys.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_api_key_field( $key, $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' !== $value && '' === Cripay_WC_API::key_mode( $value ) ) {
			WC_Admin_Settings::add_error( __( 'That is not a Cripay API key: it starts with cpr_test_ or cpr_live_. The previous key was kept.', 'cripay-for-woocommerce' ) );
			return (string) $this->get_option( 'api_key' );
		}
		return $value;
	}

	/**
	 * Accepts only webhook signing secrets.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_webhook_secret_field( $key, $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' !== $value && 0 !== strpos( $value, 'whsec_' ) ) {
			WC_Admin_Settings::add_error( __( 'That is not a webhook secret: it starts with whsec_. The previous secret was kept.', 'cripay-for-woocommerce' ) );
			return (string) $this->get_option( 'webhook_secret' );
		}
		return $value;
	}

	/**
	 * Keeps the window within what the API accepts.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_payment_window_field( $key, $value ) {
		return (string) min( 2880, max( 5, absint( $value ) ) );
	}

	/**
	 * Saves the settings; a new API key without a new secret registers the webhook in Cripay.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$old_key    = (string) $this->get_option( 'api_key' );
		$old_secret = (string) $this->get_option( 'webhook_secret' );
		$saved      = parent::process_admin_options();
		$key        = (string) $this->get_option( 'api_key' );
		$secret     = (string) $this->get_option( 'webhook_secret' );
		if ( '' !== $key && ( '' === $secret || ( $key !== $old_key && $secret === $old_secret ) ) ) {
			Cripay_WC_Admin::connect_webhook( $this, true );
		}
		return $saved;
	}

	/**
	 * Stores a setting and saves the gateway's options.
	 *
	 * @param string $key   Setting.
	 * @param string $value Value.
	 */
	public function save_setting( $key, $value ) {
		$this->init_settings();
		$this->settings[ $key ] = $value;
		update_option( $this->get_option_key(), $this->settings, 'yes' );
	}

	/**
	 * Creates the Cripay payment for the order (or reuses its open one) and sends the customer to the checkout.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}
		$currency = strtoupper( $order->get_currency() );
		if ( ! Cripay_WC_API::currency_supported( $currency ) ) {
			/* translators: %s: currency code, for example EUR. */
			wc_add_notice( sprintf( __( 'Crypto payments are not available for prices in %s. Please choose another payment method.', 'cripay-for-woocommerce' ), $currency ), 'error' );
			return array( 'result' => 'failure' );
		}

		$key    = (string) $this->get_option( 'api_key' );
		$mode   = Cripay_WC_API::key_mode( $key );
		$api    = new Cripay_WC_API( $key );
		$amount = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );

		$open = $this->open_payment( $order, $api, $amount, $currency, $mode );
		if ( $open ) {
			return array(
				'result'   => 'success',
				'redirect' => $open,
			);
		}

		$payments = Cripay_WC_Order_Sync::payments( $order );
		$body     = array(
			'amount'             => $amount,
			'currency'           => $currency,
			'merchant_order_id'  => (string) $order->get_order_number(),
			/* translators: 1: order number; 2: store name. */
			'description'        => substr( sprintf( __( 'Order #%1$s at %2$s', 'cripay-for-woocommerce' ), $order->get_order_number(), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), 0, 500 ),
			'success_url'        => $this->get_return_url( $order ),
			'cancel_url'         => $order->get_checkout_payment_url(),
			'expires_in_minutes' => (int) $this->validate_payment_window_field( 'payment_window', $this->get_option( 'payment_window', '60' ) ),
			'metadata'           => array(
				'source'         => 'woocommerce',
				'wc_order_id'    => (string) $order->get_id(),
				'site'           => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'plugin_version' => CRIPAY_WC_VERSION,
			),
		);
		$email    = $order->get_billing_email();
		if ( $email && is_email( $email ) ) {
			$body['customer_email'] = $email;
		}
		// Same order, same attempt, same amount: same key, so a retried request never creates a second payment. The
		// order key is random per order, so a reinstalled or cloned site whose order ids start again never reuses one.
		$idempotency_key = 'wc-' . $order->get_order_key() . '-' . $order->get_id() . '-' . ( count( $payments ) + 1 ) . '-' . substr( md5( $amount . $currency . $mode ), 0, 8 );
		$response        = $api->create_payment( $body, $idempotency_key );
		$payment         = $response['body'];

		if ( ! in_array( $response['status'], array( 200, 201 ), true ) || ! is_array( $payment ) || empty( $payment['id'] ) || empty( $payment['checkout_url'] ) ) {
			Cripay_WC_Admin::payment_creation_failed( $response, $order );
			if ( 'rate_unavailable' === Cripay_WC_API::error_code( $response ) ) {
				// A short outage of the exchange-rate sources for the store's currency: the same order works a minute later.
				/* translators: %s: currency code, for example ARS. */
				wc_add_notice( sprintf( __( 'The %s exchange rate is briefly unavailable. Please try again in a minute.', 'cripay-for-woocommerce' ), $currency ), 'error' );
			} else {
				wc_add_notice( __( 'Crypto payments are unavailable right now. Please try again in a moment or choose another payment method.', 'cripay-for-woocommerce' ), 'error' );
			}
			return array( 'result' => 'failure' );
		}

		Cripay_WC_Order_Sync::record_payment( $order, $payment );
		/* translators: 1: Cripay payment id; 2: "test" or "live". */
		$order->add_order_note( sprintf( __( 'Cripay payment %1$s created (%2$s mode). Waiting for the customer to pay.', 'cripay-for-woocommerce' ), $payment['id'], 'live' === ( $payment['mode'] ?? '' ) ? __( 'live', 'cripay-for-woocommerce' ) : __( 'test', 'cripay-for-woocommerce' ) ) );
		$order->save();
		Cripay_WC_Admin::clear_alert();
		Cripay_WC_Webhook::log( 'info', sprintf( 'Order %d: payment %s created, %s %s.', $order->get_id(), (string) $payment['id'], $amount, $currency ) );

		return array(
			'result'   => 'success',
			'redirect' => (string) $payment['checkout_url'],
		);
	}

	/**
	 * The checkout URL of the order's open payment when it can still be paid for the same amount, so going back and
	 * paying again never opens a second payment for one order.
	 *
	 * @param WC_Order      $order    Order.
	 * @param Cripay_WC_API $api      Client.
	 * @param string        $amount   Order total.
	 * @param string        $currency Order currency.
	 * @param string        $mode     Mode of the key.
	 * @return string
	 */
	private function open_payment( $order, $api, $amount, $currency, $mode ) {
		$latest   = (string) $order->get_meta( Cripay_WC_Order_Sync::META_LATEST );
		$payments = Cripay_WC_Order_Sync::payments( $order );
		if ( '' === $latest || ! isset( $payments[ $latest ] ) ) {
			return '';
		}
		$recorded = $payments[ $latest ];
		if ( $recorded['mode'] !== $mode || strtoupper( (string) $recorded['currency'] ) !== $currency || 0 !== Cripay_WC_Money::compare( $recorded['amount'], $amount ) ) {
			return '';
		}
		$response = $api->get_payment( $latest );
		$payment  = $response['body'];
		if ( 200 !== $response['status'] || ! is_array( $payment ) || ! empty( $payment['is_final'] ) || empty( $payment['checkout_url'] ) ) {
			return '';
		}
		// An unpaid payment about to expire is replaced; one the customer has started paying is always reused.
		$expires = isset( $payment['expires_at'] ) ? strtotime( (string) $payment['expires_at'] ) : 0;
		if ( 'pending' === ( $payment['status'] ?? '' ) && $expires && $expires < time() + 120 ) {
			return '';
		}
		return (string) $payment['checkout_url'];
	}

	/**
	 * Thank-you page: until the webhook arrives, tell the customer the payment is being confirmed.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && ! $order->is_paid() ) {
			echo '<p class="cripay-pending">' . esc_html__( 'Your crypto payment is being confirmed on the network. This can take a few minutes; we will email you when the order is confirmed.', 'cripay-for-woocommerce' ) . '</p>';
		}
	}
}
