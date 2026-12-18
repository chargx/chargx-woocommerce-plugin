# ChargX Payment Gateway plugin for WooCommerce

ChargX payment gateway for WooCommerce (Credit Cards).

Documentation https://docs.chargx.io/woocommerce

## How to install

1. Open WordPress Admin Dashboard

2. Install ChargX plugin
- Download plugin zip https://github.com/chargx/chargx-woocommerce-plugin/archive/refs/heads/main.zip
- Navigate to **Plugins → Add Plugin → Upload Plugin**
- Upload the zip file `chargx-woocommerce-plugin-main.zip`
- Click **Install Now**.
- After installation, click **Activate**.

3. Enable ChargX payments
- Go to **WooCommerce → Settings → Payments**
- Locate **ChargX - ...** in the payments list.
- Toggle the switch to **Enabled** for **ChargX – Credit Card**

4. Configure API keys

Click **Manage** on **ChargX – Credit Card** to open configuration settings.

You'll need to provide credentials from your ChargX Dashboard:

| Setting | Description |
|--------|-------------|
| **Live Publishable API Key** | Used for generating secure tokens in Production mode |
| **Test Publishable API Key** | Used for generating secure tokens in Test mode |
| **Live Secret API Key (Admin API)** | Used for server-side API calls in Production mode|
| **Test Secret API Key (Admin API)** | Used for server-side API calls in Test mode|
| **Sandbox / Test Mode** | Sandbox or Production mode |

## Updating to 0.28.0

One new optional setting, off by default: **Plugin version report**.

- The plugin sends its version to ChargX with every API request (`x-chargx-client` header), so ChargX can tell you when an update is available.
- With **Plugin version report** turned on (**Developers Settings**), the plugin also reports its version once a day, so ChargX knows it even when the store had no ChargX payments. With the setting off, the plugin contacts ChargX only for payments, refunds and the webhook.
- Internal gateway classes were renamed to `ChargX_WC_Gateway_Card` and `ChargX_WC_Gateway_Base`. The payment method ID `chargx_card` and all settings stay the same. Custom code that refers to `WC_Gateway_ChargX_Card` or `WC_Gateway_ChargX_Base` needs the new names.

## Updating to 0.27.5

No new settings.

- Prepared the plugin for the WordPress.org directory: `readme.txt`, plugin headers, text domain `chargx-payment-gateway-for-woocommerce`.
- Removed the unused Pay-By-Bank code and the NMI 3DS script, which was loaded at checkout but not used.
- The order status check in the "Finalizing your order…" popup requires the order key.

## Updating to 0.27.4

No new settings.

- Payment Form: allow to pass first name / last name as query parameters.

## Updating to 0.27.3

No new settings.

- WordPress admin shows an error notice when ChargX can't confirm payments: the Secret API Key is missing or rejected, or the payment webhook isn't registered. Until it's fixed, paid orders stay "Pending payment".
- The "Finalizing your order…" popup checks the order status with a `POST` request that page caches (e.g. Cloudflare "Cache Everything") don't store. Before, a cached "not paid yet" answer could keep the popup open forever.
- The popup stops after 4 minutes and tells the customer they'll get an email once the order is confirmed.

## Updating to 0.27.2

No new settings. The plugin now keeps the ChargX webhook in the store that matches the current Secret API key:

- After you change the Secret API key and click **Save**, the webhook is registered in the store of the new key and the new signing secret is stored. Before, payments made after a key change could stay in Pending.
- Clicking **Save** without changing keys checks the webhook in ChargX. If ChargX disabled it after failed deliveries, the plugin enables it again. If it was deleted, the plugin creates it again.
- Switching back to a key the plugin already used reuses the same webhook, and no duplicate is created.

Existing stores need no action. After the update, the next storefront request records the current key and keeps the stored signing secret.

Keep only one webhook for your site's URL in each ChargX store. If the store has several webhooks with the same URL, delete the extra ones in **Settings → Webhooks** and click **Save** in WooCommerce.

Events sent while the webhook was disabled are not delivered again. Update those orders manually.

## Updating to 0.27.1

No new settings. Stores with a non-USD currency (e.g. GBP) can complete card orders again. ChargX charges these orders in USD, so the `payment.succeeded` check now compares the webhook's `original_amount` and `original_currency` with the checkout amount and currency. Orders in USD are checked as before.

Pay-By-Bank has been removed from checkout and from **WooCommerce → Settings → Payments**.

## Updating to 0.27.0

No new settings. After you install this version:

- A signed `payment.succeeded` event marks the order paid only when the amount, currency, and test/live mode match the checkout, and the ChargX transaction has not already paid another order.
- `payment.failed` marks the order failed. A later successful payment for the same order can still move it from Failed to paid.
- Partial refunds send the WooCommerce amount to ChargX.
- The card and bank return URLs require the order key.
- Pay-By-Bank accepts the bank widget message only from `cabbagepay.com`.

Orders created before 0.26.0 have no stored payment snapshot, so a webhook will not complete them.

## Updating to 0.26.0+

Open **WooCommerce → Settings → Payments → ChargX – Credit Card** and click **Save** once (or wait for the next storefront request). The plugin stores the ChargX webhook signing secret so only signed `payment.succeeded` events mark an order as paid. The customer return URL only opens the thank-you page.

## Build the WordPress.org package

```
bin/build-zip.sh
```

Creates `dist/chargx-payment-gateway-for-woocommerce.zip`. The version must match in the plugin header, `CHARGX_WC_VERSION` and `Stable tag` in `readme.txt`. Files listed in `.distignore` are left out.

## Local development

1. run WooCommerce instance locally

```
docker compose up
```

2. go to http://localhost:8080, register and login to your WordPress Admin Dashboard

3. install WooCommerce plugin
- Navigate to **Plugins → Add Plugin**
- Find `WooCommerce` in search
- Click **Install Now**.
- After installation, click **Activate**.

4. install ChargX plugin as usual
