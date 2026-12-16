=== Cripay for WooCommerce ===
Contributors: cripay
Tags: crypto payments, usdt, usdc, bitcoin, stablecoin
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT, USDC and Bitcoin in WooCommerce. Customers pay on Cripay's hosted checkout, into your own wallet or your Cripay Wallet.

== Description ==

Cripay adds a crypto payment method to your WooCommerce checkout. The customer places the order, pays on Cripay's hosted checkout from any wallet or exchange, and the order moves to Processing when Cripay confirms the payment on the network.

**Straight to your wallet.** With your own payout wallet, every live payment goes straight from the customer to it and Cripay never touches the money. On a network where you have no wallet yet, the payment lands in your Cripay Wallet, a custodial balance in your Cripay account, so you never miss a sale while you set one up.

**What customers can pay with.** USDT and USDC on Solana, Ethereum, Polygon, BNB Chain, Arbitrum and Optimism, USDT on Tron, USDC on Base, and Bitcoin. You choose the networks and coins your customers see in your Cripay account. The checkout tells the customer the exact amount, the network and the address, with a QR code, and also lets them connect a wallet such as MetaMask or Phantom.

**No fee for the customer.** Cripay adds no fee or surcharge for the payer; the checkout may ask for a few cents more to tell open payments of the same price apart. Cripay's fee is 0.5 % of each live payment, taken from a prepaid fee credit in your Cripay account, and your first USD 10 of credit is free (enough for USD 2,000 of sales). Details: [cripay.app/pricing](https://cripay.app/pricing).

**No KYC to start.** Sign up with an email or a wallet, create an API key and paste it in WooCommerce. The plugin registers its webhook in Cripay for you.

**Test mode.** With a test key (cpr_test_…) you place real orders in your store and complete them with Cripay's simulator: paid, underpaid, overpaid, expired or failed, with real signed webhooks and no real money.

Features:

* Works with the Checkout block and the classic checkout.
* Compatible with High-Performance Order Storage (HPOS).
* The order is marked paid only by Cripay's signed webhook (HMAC-SHA256 with your endpoint's secret), never by the customer coming back from the checkout.
* One open payment per order: a customer who goes back and pays again gets the same payment, never a second one.
* Late transfers still complete the order, and a payment from an address on a sanctions list puts the order on hold.
* Clear order notes for every step: payment created, transfer seen, paid, overpaid, expired.
* Translations: Spanish and Brazilian Portuguese included.

Store currency: Cripay prices each payment in your store's currency and the customer pays its value in crypto. The settings page tells you whether Cripay takes your store's currency today; while it does not, the payment method stays hidden at checkout.

== Installation ==

1. Install and activate the plugin from Plugins → Add New (search for "Cripay"), or upload the zip in Plugins → Add New → Upload Plugin.
2. Sign up at [cripay.app](https://cripay.app) with your email or a wallet.
3. In Cripay, open Developers → API keys and create a key. Start with a test key (cpr_test_…).
4. In WooCommerce → Settings → Payments → Cripay, paste the key, tick "Accept crypto with Cripay" and save. The plugin registers this store's webhook URL in Cripay and stores its secret. If your site is not reachable from the internet (for example on localhost), add the webhook URL shown on the settings page in Cripay → Developers → Webhooks and paste its whsec_… secret instead.
5. Place an order with the Cripay method. On the test checkout, use the simulator to pay it: the order moves to Processing.
6. To sell: in Cripay, create a live key (cpr_live_…), paste it in the settings and save. Add a payout wallet for each network family you accept (Profile → Payout wallets) to be paid straight to it; until you do, live payments on that family land in your Cripay Wallet.

== Frequently Asked Questions ==

= When is an order marked as paid? =

When Cripay's webhook, signed with your endpoint's secret, reports the payment as confirmed (or overpaid). The plugin then calls WooCommerce's payment completion, which moves the order to Processing, or to Completed for virtual downloadable products. Returning from the checkout never marks an order paid.

= What happens if the customer sends less than the amount? =

The payment stays open and the checkout shows the customer what is missing; the order completes when the rest arrives. If the payment window closes with only part of the amount received, the order goes on hold with a note: that part is already in your wallet, so you contact the customer to collect the rest or refund it.

= What happens when a payment expires? =

If nothing arrived, the order is marked Failed and the customer can pay again from their account, which opens a new payment. A transfer that still arrives up to 24 hours after the window closed completes the order anyway.

= How do I refund a customer? =

When the payment went to your own wallet, you send the refund from it, in the coin and network the customer used (both are in the order notes); Cripay cannot move those funds. A payment that landed in your Cripay Wallet is refunded from there once sending from the Cripay Wallet opens. Then record the refund in WooCommerce as a manual refund.

= Which currencies can my store use? =

Cripay prices each payment in your store's currency. The settings page lists the currencies Cripay takes today. If your store's currency is not one of them, the payment method stays hidden at checkout.

= Do I need to verify my identity? =

No. You sign up with an email or a wallet. Cripay screens incoming payments against sanctions lists and holds a payment that comes from a listed address.

= Is there a monthly fee? =

No. Cripay's fee is 0.5 % of each live payment, from a prepaid fee credit; the first USD 10 of credit is free. Test payments are free. When the credit runs out, payments still go through: they land in your Cripay Wallet and part of each one refills the credit up to USD 5. If Cripay ever refuses a payment, the plugin shows an alert in your WordPress dashboard.

= Can I use it with several stores? =

Yes. Use one API key per store, or one Cripay business per store. Each store only acts on the payments it created.

== External services ==

This plugin connects your store to Cripay, a crypto payment service run by Cripay (https://cripay.app). It is needed to take payments: without it, the plugin does nothing.

What is sent, and when:

* When a customer chooses Cripay at checkout, the plugin sends Cripay's API (https://api.cripay.app) the order's total and currency, the order number and id, your store's name and web address, the customer's billing email, and the addresses of your store's thank-you and order-payment pages. The customer is then sent to Cripay's hosted checkout (https://cripay.app), where they pay.
* When you save the settings with an API key, the plugin registers your store's webhook address in Cripay and reads your Cripay business name to show it on the settings page.
* The settings page and the checkout read Cripay's public configuration (the networks, coins and currencies Cripay accepts), which carries no data about your store.
* Cripay sends payment events (paid, expired and so on) to your store's webhook address, signed with a secret only your store and Cripay know.

Cripay's terms of service: https://cripay.app/terms
Cripay's privacy policy: https://cripay.app/privacy

== Screenshots ==

1. Cripay in the WooCommerce Checkout block.
2. Cripay's hosted checkout: the customer chooses a coin and network and pays from any wallet or exchange.
3. The order, paid: the notes show the payment, the coin, the network and the transaction.
4. The settings: paste an API key and the plugin connects the webhook; the status panel shows the mode, the webhook, the store currency and the live networks.

== Changelog ==

= 1.0.1 =
* Says where live payments land on a network where you have no payout wallet (your Cripay Wallet), and that payments go through when the fee credit runs out.

= 1.0.0 =
* Checkout block and classic checkout, HPOS, automatic webhook connection, signed webhooks, test mode, late and partial payments, sanctions hold, Spanish and Brazilian Portuguese.

== Upgrade Notice ==

= 1.0.1 =
Corrected wording about where payments land.

= 1.0.0 =
Checkout block and classic checkout, with test mode.
