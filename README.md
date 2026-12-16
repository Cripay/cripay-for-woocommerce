# Cripay for WooCommerce

The WordPress plugin, listed in the WordPress plugin directory at <https://wordpress.org/plugins/cripay-for-woocommerce/> (slug `cripay-for-woocommerce`). `readme.txt` is that listing's text; merchant docs are in `apps/docs/content/docs/plugins/woocommerce.mdx`; the submission steps and how to release a new version are in [SUBMISSION.md](SUBMISSION.md).

## Layout

| Path | What |
| --- | --- |
| `cripay-for-woocommerce.php` | Plugin header, HPOS and Cart/Checkout blocks compatibility, bundled translations, hooks. |
| `includes/class-cripay-gateway.php` | The payment method: settings, availability (key, secret, store currency in Cripay's `fiat_currencies`), payment creation with an idempotency key, reuse of the order's open payment. |
| `includes/class-cripay-webhook.php` | `POST /wp-json/cripay/v1/webhook`: signature check on the raw body, order lookup, a per-order MySQL lock. |
| `includes/class-cripay-signature.php` | `X-CryptoPay-Signature` (`v1=` HMAC-SHA256 of `timestamp.body`, five-minute tolerance, two values during a secret rotation). |
| `includes/class-cripay-order-sync.php` | What each event does to the order (`decide()`, a pure function) and applying it. |
| `includes/class-cripay-money.php` | Exact decimal comparison, no floats. |
| `includes/class-cripay-api.php` | API client over the WordPress HTTP API; public configuration (networks, `fiat_currencies`), cached for an hour. |
| `includes/class-cripay-admin.php` | Status panel, webhook connection, dashboard alerts for errors the merchant must fix (fee credit, payout wallet, key). |
| `includes/class-cripay-blocks.php`, `assets/js/checkout-block.js` | The Checkout block integration (no build step). |
| `languages/` | `.pot`, Spanish (es_ES, es_AR, es_MX, es_CO, es_CL) and Portuguese (pt_BR, pt_PT). |
| `.wordpress-org/` | Directory assets: banner, icon and screenshots (SVN `assets/`, not in the zip). |
| `tests/run.php` | Unit tests without WordPress (signature, money, decisions). |
| `tests/e2e.mjs` | End to end in Docker: throwaway WordPress + WooCommerce, Plugin Check, real signed webhooks from a Cripay API in test mode, screenshots. |

## Commands

```bash
pnpm --filter @cripay/woocommerce-plugin test    # php tests/run.php
pnpm --filter @cripay/woocommerce-plugin lint    # php -l on every file
./plugins/woocommerce/scripts/build-zip.sh       # dist/cripay-for-woocommerce.zip, copied to apps/web/public/downloads/
CRIPAY_API_KEY=cpr_test_… CRIPAY_API_URL=http://127.0.0.1:3011 node plugins/woocommerce/tests/e2e.mjs
```

The e2e needs Docker, a Cripay API reachable from the containers (`host.docker.internal`), something answering on the checkout origin of the payments' `checkout_url` (the browser follows it), and the Playwright Chromium of `apps/web`. It removes its containers at the end (`KEEP=1` leaves them).

After any change to the plugin, rebuild the zip: `apps/web/lib/integrations/plugin-zip.test.ts` fails when the zip served from cripay.app differs from the source. Translations: edit `scripts/translations.py`, then `python3 scripts/build-translations.py` writes the `.pot`, `.po` and `.mo` files.
