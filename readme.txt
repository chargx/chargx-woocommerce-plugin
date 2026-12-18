=== ChargX Payment Gateway for WooCommerce ===
Contributors: garrydeveloper
Tags: woocommerce, payment gateway, credit card, payments, checkout
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.28.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Accept credit and debit card payments in your WooCommerce store through the ChargX hosted payment form.

== Description ==

ChargX Payment Gateway for WooCommerce adds a credit and debit card payment method to your store. Customers place the order in WooCommerce, pay on the payment form hosted by ChargX, and return to your order confirmation page. Card details are entered on the ChargX form and never pass through your WordPress site.

A ChargX merchant account is required. You can sign up at [chargx.io](https://www.chargx.io).

= Features =

* Credit and debit card payments on a hosted payment form.
* Orders are marked paid only after a signed ChargX webhook matches the order amount, currency and test/live mode.
* The webhook is registered automatically when you save your API keys.
* Full and partial refunds from the WooCommerce order screen.
* Test mode with separate API keys.
* An admin notice when ChargX can't confirm payments, for example because of a wrong API key.
* Compatible with WooCommerce High-Performance Order Storage (HPOS).

= Requirements =

* WooCommerce 6.0 or later.
* The classic checkout page (the `[woocommerce_checkout]` shortcode). The block-based checkout is not supported yet.
* An SSL certificate for live payments.

Full documentation: [docs.chargx.io/woocommerce](https://docs.chargx.io/woocommerce).

== Installation ==

1. In WordPress admin, go to **Plugins → Add Plugin**, search for "ChargX", then install and activate the plugin.
2. Go to **WooCommerce → Settings → Payments** and open **ChargX – Credit Card**.
3. Enter the publishable and secret API keys from your ChargX Dashboard. To try the plugin first, enable **Sandbox / Test Mode** and enter your test keys.
4. Click **Save changes**. The plugin registers the payment webhook in your ChargX store.
5. Place a test order to check the setup.

== Frequently Asked Questions ==

= Do I need a ChargX account? =

Yes. The plugin connects your store to the ChargX payment service and does not process payments without it.

= ChargX doesn't appear at checkout. Why? =

Your store is probably using the block-based checkout. Create a page with the `[woocommerce_checkout]` shortcode and select it in **WooCommerce → Settings → Advanced → Checkout page**.

= Does my site handle card numbers? =

No. Customers enter card details on the payment form hosted by ChargX.

= Orders stay in "Pending payment" after the customer pays. What should I check? =

ChargX confirms payments with a webhook sent to your site. Check that the secret API key is correct, click **Save changes** in the gateway settings, and make sure a firewall or security plugin doesn't block requests to your site.

= I installed an earlier version from a ZIP file. How do I switch? =

Deactivate and delete the old copy first, then install this one. Two copies can't be active at the same time. Your settings and API keys are kept.

== External services ==

This plugin connects to ChargX, a payment service operated by ChargX, LLC. The service is required to take payments, confirm them and refund them.

**ChargX API (https://api.chargx.io)**

* When you save the gateway settings, or when the webhook is not registered yet: your secret API key and your site's webhook URL are sent to register the webhook that confirms payments.
* When a customer places an order with ChargX: your publishable API key, the order total, the currency and the return URL (which contains the order ID and order key) are sent to create a payment.
* When you refund an order: your publishable API key, the ChargX order ID and the refund amount are sent.
* Each request above also carries the plugin version (for example `woocommerce/0.28.0`) in a request header, so ChargX knows which plugin version your store runs and can email you about updates.
* Only if you turn on **Plugin version report** in the gateway settings (off by default): once a day, and right after you turn it on or update the plugin, your publishable API key and the plugin version are sent. This request contains nothing else. The plugin makes no request to ChargX when it is activated.

**ChargX hosted payment form (https://dashboard.chargx.io)**

* After placing the order, the customer is redirected to this form to pay. The redirect includes the order ID, the return URL and the billing details entered at checkout (name, email, phone and address) so that the form is filled in. The customer enters card details directly on this form.

ChargX sends payment results back to your site's webhook URL.

* [Merchant terms](https://dashboard.chargx.io/tos-merchant)
* [Terms of service for paying customers](https://dashboard.chargx.io/payment-tos)
* [Privacy policy](https://www.chargx.io/_files/ugd/76060e_03c5beba08ce49f3be172107886ca2e2.pdf)

== Changelog ==

= 0.28.0 =
* Payment, refund and webhook requests to ChargX include the plugin version, so ChargX can tell merchants about plugin updates.
* New optional setting "Plugin version report" (off by default): reports the plugin version to ChargX once a day.

= 0.27.5 =
* Prepared the plugin for the WordPress.org plugin directory.
* Removed the unused Pay-By-Bank code and a third-party 3DS script that was loaded at checkout but not used.
* The order status check after payment requires the order key.

= 0.27.4 =
* The customer's first and last name are passed to the payment form.

= 0.27.3 =
* Added an admin notice when ChargX can't confirm payments.
* Order status checks after payment are no longer affected by page caches.
* The confirmation popup stops after 4 minutes and tells the customer to expect an email.

= 0.27.2 =
* The webhook is registered in the right ChargX store when API keys change.

= 0.27.1 =
* Fixed payment confirmation for stores with a non-USD currency.
* Removed Pay-By-Bank from checkout and settings.
