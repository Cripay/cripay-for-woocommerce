#!/usr/bin/env node
/**
 * End-to-end test of Cripay for WooCommerce in a throwaway WordPress + WooCommerce (Docker) against a Cripay API in
 * test mode, plus the official Plugin Check (PCP) on the submission zip.
 *
 *   ./plugins/woocommerce/scripts/build-zip.sh
 *   CRIPAY_API_KEY=cpr_test_… node plugins/woocommerce/tests/e2e.mjs
 *
 * It checks, with real signed webhooks from the API's test-mode simulator:
 *  - Plugin Check reports no error on the built plugin;
 *  - saving the API key in the settings connects the webhook (endpoint created in Cripay, secret stored);
 *  - the Checkout block lists the method; an order placed through the Store API (what the block sends) redirects to
 *    Cripay's hosted checkout with the order's total, currency, number and id;
 *  - a forged webhook is refused; a paid payment moves the order to Processing once, even when the event is delivered
 *    again; going back to pay an open order reuses its payment; an expired payment fails the order; underpaid adds a
 *    note and keeps it pending; overpaid completes it;
 *  - a store currency Cripay does not take (JPY) hides the method and the settings page says why;
 *  - the bundled Spanish and Portuguese translations load.
 * Screenshots for the plugin directory go to SHOTS_DIR (default plugins/woocommerce/dist/screenshots).
 *
 * Env: CRIPAY_API_URL (default http://127.0.0.1:3011; the containers reach it through host.docker.internal),
 * CRIPAY_API_KEY (cpr_test_…), CHECKOUT_URL (the hosted checkout's origin, to screenshot it; optional),
 * WP_PORT (default 8090), PLUGIN_DIR (default plugins/woocommerce/dist/cripay-for-woocommerce), KEEP=1 to leave the
 * containers running. Needs Docker and the Playwright Chromium of apps/web.
 */
import { execFileSync } from "node:child_process";
import { createHmac } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "../../..");
const API = (process.env.CRIPAY_API_URL ?? "http://127.0.0.1:3011").replace(/\/$/, "");
const KEY = process.env.CRIPAY_API_KEY;
if (!KEY?.startsWith("cpr_test_")) throw new Error("set CRIPAY_API_KEY to a cpr_test_ key");
const PORT = Number(process.env.WP_PORT ?? 8090);
const SITE = `http://127.0.0.1:${PORT}`;
const PLUGIN_DIR = path.resolve(process.env.PLUGIN_DIR ?? path.join(root, "plugins/woocommerce/dist/cripay-for-woocommerce"));
const SHOTS = path.resolve(process.env.SHOTS_DIR ?? path.join(root, "plugins/woocommerce/dist/screenshots"));
const NET = "cripay-wc-plugin-e2e";
const DB = "cripay-wc-plugin-e2e-db";
const WP = "cripay-wc-plugin-e2e-wp";
const dockerApi = API.replace(/\/\/(127\.0\.0\.1|localhost)/, "//host.docker.internal");
mkdirSync(SHOTS, { recursive: true });

const sh = (cmd, args) => execFileSync(cmd, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"], maxBuffer: 64 * 1024 * 1024 }).trim();
const docker = (...args) => sh("docker", args);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const dbEnv = ["-e", `WORDPRESS_DB_HOST=${DB}`, "-e", "WORDPRESS_DB_USER=wp", "-e", "WORDPRESS_DB_PASSWORD=wp", "-e", "WORDPRESS_DB_NAME=wp"];
const configEnv = ["-e", `WORDPRESS_CONFIG_EXTRA=define('DISABLE_WP_CRON', true); define('CRIPAY_API_URL', '${dockerApi}');`];
const wp = (...args) => docker("run", "--rm", "--network", NET, "--volumes-from", WP, "--user", "33:33", ...dbEnv, ...configEnv, "wordpress:cli-php8.3", "php", "-d", "memory_limit=1024M", "/usr/local/bin/wp", ...args);

async function api(method, p, body) {
  const res = await siteFetch(API + p, { method, headers: { authorization: `Bearer ${KEY}`, "content-type": "application/json" }, body: body && JSON.stringify(body) });
  const json = res.status === 204 ? null : await res.json();
  if (!res.ok) throw new Error(`${method} ${p} → ${res.status} ${JSON.stringify(json)}`);
  return json;
}

const results = [];
const check = (name, ok, detail = "") => {
  results.push({ name, ok, detail });
  console.log(`${ok ? "PASS" : "FAIL"} ${name}  ${detail}`);
};

function cleanup() {
  if (process.env.KEEP) return;
  for (const c of [WP, DB]) try { docker("rm", "-f", "-v", c); } catch {}
  try { docker("network", "rm", NET); } catch {}
}

const order = (id, field) => wp("eval", `$o = wc_get_order(${Number(id)}); echo ${field};`);
const notes = (id) => JSON.parse(wp("eval", `echo wp_json_encode(array_map(function ($n) { return $n->content; }, wc_get_order_notes(array('order_id' => ${Number(id)}))));`));

async function waitFor(fn, ms = 40_000) {
  const end = Date.now() + ms;
  let last;
  while (Date.now() < end) {
    last = await fn();
    if (last) return last;
    await sleep(1000);
  }
  return last;
}

/**
 * fetch, retried when the server closes an idle keep-alive connection just as it is reused (Apache after 5 s; the
 * request never reached the server, so sending it again is safe).
 */
async function siteFetch(url, init) {
  for (let attempt = 1; ; attempt++) {
    try {
      return await fetch(url, init);
    } catch (err) {
      if (attempt >= 5 || !["UND_ERR_SOCKET", "ECONNRESET"].includes(err?.cause?.code)) throw err;
      await sleep(500);
    }
  }
}

async function storeOrder(productId, email = "buyer@example.com") {
  for (let attempt = 1; ; attempt++) {
    try {
      return await storeOrderOnce(productId, email);
    } catch (err) {
      // Apache closes idle keep-alive connections after 5 s; a request that reuses one right then fails and is retried.
      if (attempt >= 5) throw err;
      await sleep(1000);
    }
  }
}

async function storeOrderOnce(productId, email) {
  const cartRes = await siteFetch(`${SITE}/wp-json/wc/store/v1/cart`);
  const headers = { "content-type": "application/json", "cart-token": cartRes.headers.get("cart-token"), nonce: cartRes.headers.get("nonce") };
  await cartRes.text(); // read every body, so its connection goes back to the pool instead of idling half-read
  const add = await siteFetch(`${SITE}/wp-json/wc/store/v1/cart/add-item`, { method: "POST", headers, body: JSON.stringify({ id: Number(productId), quantity: 1 }) });
  const added = await add.text();
  if (!add.ok) throw new Error(`add-item ${add.status} ${added}`);
  const address = { first_name: "Ada", last_name: "Buyer", address_1: "1 Main St", city: "San Francisco", state: "CA", postcode: "94105", country: "US" };
  const res = await siteFetch(`${SITE}/wp-json/wc/store/v1/checkout`, { method: "POST", headers, body: JSON.stringify({ billing_address: { ...address, email }, shipping_address: address, payment_method: "cripay" }) });
  const body = await res.json();
  const redirect = body.payment_result?.redirect_url ?? "";
  return { ok: res.ok && body.payment_result?.payment_status === "success", orderId: body.order_id, redirect, paymentId: /\/pay\/(pay_[\w-]+)/.exec(redirect)?.[1], body };
}

async function forged() {
  const body = JSON.stringify({ id: "evt_forged", type: "payment.confirmed", mode: "test", data: { payment_intent: { id: "pay_forged", metadata: { wc_order_id: "1" } } } });
  const ts = Math.floor(Date.now() / 1000);
  const sig = createHmac("sha256", "whsec_wrong").update(`${ts}.${body}`).digest("hex");
  const res = await siteFetch(`${SITE}/wp-json/cripay/v1/webhook`, { method: "POST", headers: { "content-type": "application/json", "x-cryptopay-signature": `v1=${sig}`, "x-cryptopay-timestamp": String(ts) }, body });
  await res.text();
  return res.status;
}

let browser;
try {
  cleanup();
  docker("network", "create", NET);
  docker("run", "-d", "--name", DB, "--network", NET, "-e", "MARIADB_ROOT_PASSWORD=root", "-e", "MARIADB_DATABASE=wp", "-e", "MARIADB_USER=wp", "-e", "MARIADB_PASSWORD=wp", "mariadb:11.4");
  docker(
    "run", "-d", "--name", WP, "--network", NET, "-p", `127.0.0.1:${PORT}:80`, "--add-host", "host.docker.internal:host-gateway", ...dbEnv, ...configEnv,
    "-v", `${PLUGIN_DIR}:/var/www/html/wp-content/plugins/cripay-for-woocommerce:ro`,
    "wordpress:6-php8.3-apache",
  );
  for (let i = 0; ; i++) {
    try {
      wp("db", "check");
      break;
    } catch (err) {
      if (i > 60) throw err;
      await sleep(2000);
    }
  }
  wp("core", "install", `--url=${SITE}`, "--title=Black Tee Store", "--admin_user=admin", "--admin_password=admin", "--admin_email=admin@example.com", "--skip-email");
  wp("rewrite", "structure", "/%postname%/");
  docker("exec", WP, "sh", "-c", "printf '<IfModule mod_rewrite.c>\\nRewriteEngine On\\nRewriteBase /\\nRewriteRule ^index\\\\.php$ - [L]\\nRewriteCond %%{REQUEST_FILENAME} !-f\\nRewriteCond %%{REQUEST_FILENAME} !-d\\nRewriteRule . /index.php [L]\\n</IfModule>\\n' > /var/www/html/.htaccess");
  // The container has no mail server: a must-use plugin makes wp_mail() succeed without sending, so order notes stay clean.
  docker("exec", WP, "sh", "-c", "mkdir -p /var/www/html/wp-content/mu-plugins && printf '<?php add_filter(\"pre_wp_mail\", \"__return_true\");\n' > /var/www/html/wp-content/mu-plugins/no-mail.php && chown -R 33:33 /var/www/html/wp-content/mu-plugins");
  wp("core", "update"); // the image can trail the WordPress version WooCommerce requires
  wp("core", "update-db");
  const wpVersion = wp("core", "version");
  wp("plugin", "install", "woocommerce", "--activate");
  wp("option", "update", "woocommerce_currency", "USD");
  wp("option", "update", "woocommerce_default_country", "US:CA");
  wp("wc", "tool", "run", "install_pages", "--user=admin");
  wp("option", "update", "woocommerce_coming_soon", "no"); // new stores start in "coming soon" mode
  let active = [];
  for (let i = 0; i < 10 && !active.includes("cripay-for-woocommerce"); i++) {
    if (i) await sleep(3000);
    wp("plugin", "activate", "cripay-for-woocommerce");
    await sleep(1000);
    active = wp("plugin", "list", "--status=active", "--field=name").split("\n");
  }
  if (!active.includes("cripay-for-woocommerce")) throw new Error(`plugin not active: ${active.join(", ")}`);
  const wcVersion = wp("eval", "echo WC_VERSION;");
  const hpos = wp("eval", "echo wc_get_container()->get(Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled() ? 'on' : 'off';");
  console.log(`WordPress ${wpVersion}, WooCommerce ${wcVersion}, HPOS ${hpos}, PHP 8.3`);

  // 0. Plugin Check (PCP), the check WordPress.org runs on submissions.
  wp("plugin", "install", "plugin-check", "--activate");
  let pcpRaw = "";
  try {
    pcpRaw = wp("plugin", "check", "cripay-for-woocommerce", "--format=json", "--include-low-severity-errors", "--include-low-severity-warnings");
  } catch (err) {
    pcpRaw = String(err.stdout ?? "") + String(err.stderr ?? "");
  }
  writeFileSync(path.join(SHOTS, "..", "plugin-check.txt"), pcpRaw);
  const issues = [];
  for (const line of pcpRaw.split("\n")) {
    if (line.startsWith("FILE: ")) issues.push({ file: line.slice(6), items: [] });
    else if (line.startsWith("[")) {
      try { issues.at(-1).items.push(...JSON.parse(line)); } catch {}
    }
  }
  const all = issues.flatMap((f) => f.items.map((i) => ({ file: f.file, ...i })));
  const errors = all.filter((i) => i.type === "ERROR");
  const warnings = all.filter((i) => i.type === "WARNING");
  for (const i of all) console.log(`  PCP ${i.type} ${i.file}:${i.line} ${i.code} ${i.message}`);
  check("plugin check: no errors", errors.length === 0, `${errors.length} errors, ${warnings.length} warnings (${pcpRaw.includes("Success: Checks complete. No errors found.") ? "no issues" : "see plugin-check.txt"})`);
  wp("plugin", "deactivate", "plugin-check");

  const product = wp("wc", "product", "create", "--name=Black tee", "--regular_price=25.00", "--user=admin", "--porcelain");
  const product40 = wp("wc", "product", "create", "--name=Hoodie", "--regular_price=40.00", "--user=admin", "--porcelain");

  // 1. Settings: paste the key, enable, save → the webhook is connected.
  const playwright = await import(path.join(root, "apps/web/node_modules/@playwright/test/index.js"));
  const chromium = playwright.chromium ?? playwright.default.chromium;
  browser = await chromium.launch();
  const admin = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const pageErrors = [];
  admin.on("pageerror", (e) => pageErrors.push(e.message));
  await admin.goto(`${SITE}/wp-login.php`);
  await admin.fill("#user_login", "admin");
  await admin.fill("#user_pass", "admin");
  await admin.click("#wp-submit");
  await admin.waitForURL(/wp-admin/, { timeout: 90_000 });
  await admin.goto(`${SITE}/wp-admin/admin.php?page=wc-settings&tab=checkout&section=cripay`);
  await admin.check("#woocommerce_cripay_enabled");
  await admin.fill("#woocommerce_cripay_api_key", KEY);
  await Promise.all([admin.waitForNavigation(), admin.click("button[name=save], .woocommerce-save-button")]);
  const savedText = await admin.locator("#wpbody-content").innerText();
  const settings = JSON.parse(wp("option", "get", "woocommerce_cripay_settings", "--format=json"));
  const endpoints = await api("GET", "/v1/webhook-endpoints");
  const endpoint = endpoints.data.find((e) => e.url === `${SITE}/wp-json/cripay/v1/webhook`);
  check("settings: saving the key connects the webhook", /Webhook connected/.test(savedText) && settings.webhook_secret?.startsWith("whsec_") && !!endpoint && endpoint.id === settings.webhook_endpoint, `endpoint ${endpoint?.id} events ${endpoint?.enabled_events?.length}`);
  check("settings: status panel shows the test business", /Test mode, business "\[test\]/.test(savedText) && /USD: supported/.test(savedText), "");
  await admin.evaluate(() => window.scrollTo(0, 0));
  await admin.screenshot({ path: path.join(SHOTS, "screenshot-4.png") });

  // 2. The Checkout block lists the method.
  const shopper = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
  const shopperErrors = [];
  shopper.on("console", (m) => m.type() === "error" && shopperErrors.push(m.text()));
  shopper.on("pageerror", (e) => shopperErrors.push(e.message));
  await shopper.goto(`${SITE}/?add-to-cart=${product}`);
  await shopper.goto(`${SITE}/checkout/`);
  const label = shopper.getByText("Crypto (USDT, USDC, Bitcoin)").first();
  await label.waitFor({ timeout: 30_000 }).catch(() => {});
  const listed = await label.isVisible().catch(() => false);
  if (listed) {
    await label.click();
    await shopper.fill("#email", "buyer@example.com").catch(() => {});
    for (const prefix of ["#billing-", "#shipping-"]) {
      for (const [field, value] of [["first_name", "Ada"], ["last_name", "Buyer"], ["address_1", "1 Main St"], ["city", "San Francisco"], ["postcode", "94105"]]) {
        const input = shopper.locator(prefix + field);
        if (await input.isVisible().catch(() => false)) await input.fill(value);
      }
    }
    await label.scrollIntoViewIfNeeded();
    await shopper.evaluate(() => window.scrollBy(0, -260));
    await sleep(800);
    await shopper.screenshot({ path: path.join(SHOTS, "screenshot-1.png") });
  }
  check("checkout block: Cripay is listed without script errors", listed && shopperErrors.filter((e) => !/favicon|404/.test(e)).length === 0, shopperErrors.join(" | ").slice(0, 300));

  // Placing the order in the browser lands on Cripay's hosted checkout.
  if (listed) {
    await shopper.getByRole("button", { name: /place order/i }).click().catch(() => {});
    // "commit": the URL is what proves the redirect; a dev checkout server can take long to compile the page itself.
    const landed = await shopper.waitForURL(/\/pay\/pay_/, { timeout: 60_000, waitUntil: "commit" }).then(() => true).catch(() => false);
    check("checkout block: placing the order opens Cripay's checkout", landed, shopper.url());
    if (landed && process.env.CHECKOUT_URL) {
      await shopper.waitForLoadState("networkidle").catch(() => {});
      await sleep(2500);
      await shopper.screenshot({ path: path.join(SHOTS, "screenshot-2.png") });
    }
  }

  // 3. Store API order (what the block sends): paid through the simulator.
  const first = await storeOrder(product);
  check("order: checkout redirects to Cripay", first.ok && !!first.paymentId, `order ${first.orderId} → ${first.redirect || JSON.stringify(first.body).slice(0, 300)}`);
  const payment = await api("GET", `/v1/payments/${first.paymentId}`);
  check(
    "order: payment carries the order's total, currency, number and id",
    payment.amount === "25.00" && payment.currency === "USD" && payment.merchant_order_id === String(first.orderId) && payment.metadata.wc_order_id === String(first.orderId) && payment.customer_email === "buyer@example.com" && /order-received/.test(payment.success_url ?? "") && /order-pay/.test(payment.cancel_url ?? "") && Math.round((Date.parse(payment.expires_at) - Date.parse(payment.created_at)) / 60000) === 60,
    `${payment.amount} ${payment.currency}, merchant_order_id ${payment.merchant_order_id}, window ${Math.round((Date.parse(payment.expires_at) - Date.parse(payment.created_at)) / 60000)} min`,
  );
  check("webhook: forged signature refused", (await forged()) === 400, "400");
  await api("POST", `/v1/test/payments/${first.paymentId}/simulate`, { outcome: "success" });
  const status1 = await waitFor(() => (order(first.orderId, "$o->get_status()") === "processing" ? "processing" : ""));
  check("webhook: paid payment moves the order to Processing", status1 === "processing" && order(first.orderId, "$o->get_transaction_id()") === first.paymentId, `status ${order(first.orderId, "$o->get_status()")}, transaction ${order(first.orderId, "$o->get_transaction_id()")}`);
  const notes1 = notes(first.orderId);
  check("webhook: the order note names the payment", notes1.some((n) => n.includes(`Cripay payment ${first.paymentId} confirmed for 25.00 USD`)), notes1[0]);

  // Delivering the same event again changes nothing.
  const deliveries = await api("GET", `/v1/webhook-deliveries?limit=20`);
  const confirmed = deliveries.data.find((d) => d.event_type === "payment.confirmed" && (d.request_body ?? "").includes(first.paymentId) && d.status === "delivered");
  if (confirmed) {
    await api("POST", `/v1/webhook-deliveries/${confirmed.id}/retry`);
    await sleep(6000);
  }
  check("webhook: a redelivered event changes nothing", !!confirmed && notes(first.orderId).length === notes1.length && order(first.orderId, "$o->get_status()") === "processing", `delivery ${confirmed?.id}, notes ${notes1.length} → ${notes(first.orderId).length}`);

  // WooCommerce celebrates a store's first order with a full-screen modal; it is shown once per user.
  wp("user", "meta", "update", "admin", "woocommerce_admin_first_order_celebration_dismissed", "yes");
  await admin.goto(`${SITE}/wp-admin/admin.php?page=wc-orders&action=edit&id=${first.orderId}`);
  await admin.waitForLoadState("networkidle").catch(() => {});
  for (const close of [admin.getByRole("button", { name: /close|don.t show again/i }).first()]) {
    if (await close.isVisible().catch(() => false)) await close.click().catch(() => {});
  }
  await sleep(500);
  // Tall enough to show the order notes next to the order.
  await admin.setViewportSize({ width: 1280, height: 1250 });
  await admin.screenshot({ path: path.join(SHOTS, "screenshot-3.png") });
  await admin.setViewportSize({ width: 1280, height: 900 });

  // 4. Paying again for an open order reuses its payment; the payment expires → the order fails.
  const second = await storeOrder(product);
  const again = JSON.parse(wp("eval", `echo wp_json_encode(WC()->payment_gateways()->payment_gateways()['cripay']->process_payment(${second.orderId}));`));
  check("order: paying again reuses the open payment", again.redirect === second.redirect, `${again.redirect}`);
  await api("POST", `/v1/test/payments/${second.paymentId}/simulate`, { outcome: "expired" });
  const status2 = await waitFor(() => (order(second.orderId, "$o->get_status()") === "failed" ? "failed" : ""));
  check("webhook: expired payment fails the order", status2 === "failed" && notes(second.orderId).some((n) => n.includes("expired with nothing received")), `status ${order(second.orderId, "$o->get_status()")}`);
  // After the expiry a new attempt opens a new payment.
  const retry = JSON.parse(wp("eval", `echo wp_json_encode(WC()->payment_gateways()->payment_gateways()['cripay']->process_payment(${second.orderId}));`));
  check("order: paying after the expiry opens a new payment", retry.result === "success" && retry.redirect !== second.redirect && /\/pay\/pay_/.test(retry.redirect), retry.redirect);

  // 5. Underpaid keeps the order pending with a note; overpaid completes another order.
  const third = await storeOrder(product40);
  await api("POST", `/v1/test/payments/${third.paymentId}/simulate`, { outcome: "underpaid" });
  const under = await waitFor(() => notes(third.orderId).some((n) => n.includes("less than the full amount arrived")));
  check("webhook: underpaid adds a note and keeps the order pending", !!under && order(third.orderId, "$o->get_status()") === "pending", `status ${order(third.orderId, "$o->get_status()")}`);
  const fourth = await storeOrder(product);
  await api("POST", `/v1/test/payments/${fourth.paymentId}/simulate`, { outcome: "overpaid" });
  const status4 = await waitFor(() => (order(fourth.orderId, "$o->get_status()") === "processing" ? "processing" : ""));
  check("webhook: overpaid completes the order with a note", status4 === "processing" && notes(fourth.orderId).some((n) => n.includes("sent more than the price")), `status ${order(fourth.orderId, "$o->get_status()")}`);

  // 6. A currency Cripay does not take hides the method (JPY: not in fiat_currencies, before or after ADR 0020).
  wp("option", "update", "woocommerce_currency", "JPY");
  const cart = await (await siteFetch(`${SITE}/wp-json/wc/store/v1/cart`)).json();
  const methods = cart.payment_methods ?? [];
  await admin.goto(`${SITE}/wp-admin/admin.php?page=wc-settings&tab=checkout&section=cripay`);
  const currencyText = await admin.locator("#wpbody-content").innerText();
  check("currency: JPY hides the method and the settings say why", !methods.includes("cripay") && /does not take payments priced in JPY yet/.test(currencyText), `methods ${JSON.stringify(methods)}`);
  wp("option", "update", "woocommerce_currency", "USD");

  // 7. The bundled translations load when WordPress has none of its own for the locale.
  const es = wp("eval", "unload_textdomain('cripay-for-woocommerce', true); add_filter('determine_locale', function () { return 'es_AR'; }); echo __('Crypto (USDT, USDC, Bitcoin)', 'cripay-for-woocommerce');");
  const pt = wp("eval", "unload_textdomain('cripay-for-woocommerce', true); add_filter('determine_locale', function () { return 'pt_BR'; }); echo __('Accept crypto with Cripay', 'cripay-for-woocommerce');");
  check("i18n: bundled Spanish and Portuguese load", es === "Cripto (USDT, USDC, Bitcoin)" && pt === "Aceitar cripto com a Cripay", `${es} / ${pt}`);

  check("admin: no script errors", pageErrors.length === 0, pageErrors.join(" | ").slice(0, 300));
  writeFileSync(path.join(SHOTS, "..", "e2e-results.json"), JSON.stringify({ wordpress: wpVersion, woocommerce: wcVersion, hpos, results }, null, 2));
} catch (err) {
  console.error(err);
  check("run", false, String(err.message ?? err).slice(0, 500));
} finally {
  await browser?.close().catch(() => {});
  // The webhook endpoint this store registered in Cripay goes with the store, so a later run gets no stray retries.
  if (!process.env.KEEP) {
    const list = await api("GET", "/v1/webhook-endpoints").catch(() => ({ data: [] }));
    for (const e of list.data.filter((e) => e.url === `${SITE}/wp-json/cripay/v1/webhook`)) await api("DELETE", `/v1/webhook-endpoints/${e.id}`).catch(() => {});
  }
  cleanup();
}
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
