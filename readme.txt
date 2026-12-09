=== Adoology for WooCommerce ===
Contributors: adoology, amadulhaque8
Tags: woocommerce, orders, ecommerce, fraud, automation
Requires at least: 6.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Tested up to: 7.1
Stable tag: 0.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to Adoology for catalog, customer, order, and inventory synchronization.

== Description ==

Connect your WooCommerce store with Adoology.

An Adoology account and workspace API key are required for synchronization and remote event delivery. WooCommerce 8.0 or newer must be installed and active.

Features:
* WooCommerce order synchronization
* Product synchronization
* Customer synchronization
* Incomplete order detection
* Fraud and bot protection
* Adoology order form

== External services ==

= Adoology =

This plugin connects to the Adoology service (https://adoology.com), using https://api.adoology.com by default. Adoology synchronizes store data, manages WooCommerce webhooks, and receives checkout-recovery and risk events. A merchant can configure a different public HTTPS API origin on the Connection page; requests then go to that configured service.

Data is sent under these conditions:

* When a merchant selects Connect Store, the plugin sends the store name, store URL, WooCommerce REST API URL, timezone, currency, weight unit, plugin version, and synchronization settings. API requests use the saved workspace API key for authentication.
* After the merchant approves WooCommerce's authorization screen, WooCommerce sends read/write API credentials and signed connection state to Adoology. Adoology uses that authorized access to import products, variations, inventory, customers, and orders, including customer names, contact details, billing/shipping addresses, purchased items, totals, and order status. Backend-managed WooCommerce webhooks deliver changes in these records to Adoology.
* Connection checks run when requested and hourly while connected. Viewing the Sync page requests recent sync runs; selecting Sync Products Now requests a product import. These calls send the connection identifier and authentication headers.
* Plugin updates: Adoology sends a signed plugin_updated event (new version number, download link, SHA-256 checksum, WordPress/PHP requirements, changelog) to this store's REST API; the hourly connection check can carry the same signed release. The plugin only accepts releases signed with the connection secret whose download link is this plugin's GitHub Release ZIP (https://github.com/adoology/adoology-wp-plugin/releases). WordPress then shows the update on the Plugins screen; WordPress itself downloads the ZIP from GitHub when the merchant selects Update Now or has auto-updates enabled. After the plugin version changes, the plugin sends Adoology the running plugin version, the previous reported version, and the WordPress and PHP versions. GitHub privacy statement: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement
* Disconnecting or uninstalling deletes the Adoology WooCommerce webhooks and API keys from this store, so no further store data is sent to Adoology. Data already delivered stays in the Adoology workspace until it is deleted there.
* Incomplete-order tracking is disabled by default. When enabled by the merchant, checkout activity queues events containing browser/checkout/session identifiers, available customer name, phone, email and address, product/variation identifiers, quantities, amounts, currency, landing page, form stage, timestamps, lifecycle status, and associated order identifiers. Events are delivered to the connected workspace by background jobs, including retries after failed delivery.
* The workspace blocklist is enabled by default. Every five minutes, and when Adoology signals a change, the plugin downloads hashed blocked values (no raw phone numbers or IP addresses). When a checkout is refused because of it, the plugin queues an event with the matched block identifiers and types, the visitor's IP address and browser, and anonymous/session identifiers.
* A first-party cookie, adoology_device_id, holds a random device identifier (also kept in the browser's localStorage). It is saved on new orders and compared with the blocklist.
* Fraud protection is enabled by default. When an order is assessed, or an order-form submission is blocked, the plugin queues risk events containing order or product identifiers, risk score, action, and risk signals. These events can be delivered even when incomplete-order tracking is disabled.
* Checkout and risk events include the visitor's IP address (taken from the source chosen in Settings: direct connection, Cloudflare, or proxy) and user agent, plus anonymous/session identifiers. They are delivered only when a store connection and workspace API key are configured. Local encrypted checkout data and queued events follow the configured retention period; removing local data does not erase data already delivered to Adoology.

Adoology privacy policy: https://adoology.com/privacy-policy

The plugin bundles its CSS and JavaScript locally. Storefront tracking requests first go to the store's own WordPress REST API; server-side background jobs then deliver queued events to Adoology.

== Installation ==

1. Install and activate WooCommerce 8.0 or newer.
2. Upload and activate the complete plugin ZIP, including its vendor directory.
3. Save your Adoology workspace API key and select Connect Store.
4. Approve WooCommerce API access and configure synchronization.
5. Review the store privacy policy and obtain any required consent before enabling incomplete-order tracking.

== Changelog ==

= Unreleased =
* Receive signed plugin_updated events from Adoology and offer the new release through the native WordPress Plugins screen, Update Now and auto-updates. WordPress downloads the GitHub Release ZIP; on WordPress 6.4 or newer the ZIP's SHA-256 checksum is checked before install.
* A site that missed the event picks up the same signed release from the hourly connection check.
* Report the running plugin version to Adoology after an install or update.

= 0.2.2 =
* Orders created outside the WooCommerce checkout (for example by landing-page plugins) now carry the tracked checkout and session identity, so Adoology updates the abandoned-cart entry for the purchase instead of opening a duplicate order entry.

= 0.2.1 =
* Delete Adoology WooCommerce webhooks on disconnect and uninstall so no store data is sent after removal.
* Risk-held orders now stay on hold after payment, including cash on delivery.
* Unpaid pending orders no longer block a customer from retrying checkout.
* Velocity limits and event IP addresses use the configured visitor IP source; the proxy option no longer trusts forged X-Forwarded-For entries.
* Show the blocklist warning only on Adoology screens.
* Requires WordPress 6.2 or newer: database queries now pass table names as escaped identifiers.
* Remove unused code.

= 0.2.0 =
* Enforce the Adoology workspace blocklist at checkout: blocked phones, IP addresses and devices are refused on classic checkout, block checkout and the order form before an order is created.
* Keep a hashed local copy of the blocklist, refreshed every five minutes and right after a signed change notice from Adoology, so checkout works even when Adoology is unreachable.
* Give each visitor a persistent storefront device ID and save it on new orders.
* Add a setting for where the visitor IP comes from (direct, Cloudflare, or a proxy).

= 0.1.9 =
* Add the readme short description for the plugin directory.
* Improve admin request-method and webhook header sanitization.
* Keep privacy-policy markup outside translated strings.

= 0.1.8 =
* Use WordPress asset queues for order-form and admin styles and disconnect confirmation.
* Align translations and dependency metadata with the WordPress.org plugin slug.
* Include Composer manifests in release archives and document external data transfers.
