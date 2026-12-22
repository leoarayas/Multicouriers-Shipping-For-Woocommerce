=== Clevers Shipping for Multicouriers ===
Contributors: cleversdev
Tags: shipping, chile, woocommerce, checkout blocks
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce shipping plugin for Chile with fixed rates by region/commune and optional premium API quotes from Multicouriers.

== Description ==

Clevers Shipping for Multicouriers adds shipping tools focused on Chile:

* Fixed shipping rates by region or commune (including exclude rules by commune).
* Dynamic shipping quotes using the Multicouriers API (premium).
* WooCommerce Cart/Checkout Blocks support.
* Chile region/commune helpers for checkout and postcode resolution.
* Diagnostics and operational support tools for troubleshooting.

== Installation ==

1. Upload the `clevers-shipping-for-multicouriers` folder to `/wp-content/plugins/`.
2. Activate the plugin from `Plugins` in WordPress admin.
3. Make sure WooCommerce is active.
4. Go to `WooCommerce > Settings > Shipping` and add the Multicouriers shipping method(s) to the desired zones.
5. Configure fixed-rate rules in `WooCommerce > Multicouriers Tarifas`.
6. (Optional) Configure premium API access in `WooCommerce > Multicouriers Premium`.

== Frequently Asked Questions ==

= Do I need to add a shipping method in WooCommerce zones? =

Yes. WooCommerce requires at least one shipping method assigned to the zone. The `Multicouriers Tarifas` page stores the rules, but the zone still needs the `Multicouriers Tarifa Fija` method enabled.

= Where do I configure fixed-rate rules? =

Use `WooCommerce > Multicouriers Tarifas`. The zone modal for `Multicouriers Tarifa Fija` is intentionally minimal (enabled/title/default fallback cost).

= Is the plugin compatible with Checkout Blocks? =

Yes. The plugin supports WooCommerce Cart/Checkout Blocks and includes commune/region handling for the blocks checkout.

== External Services ==

This plugin connects to external services operated by Multicouriers to provide premium shipping quotes and diagnostics, and may fetch the Chile cities dataset for admin-side updates.

= Service provider =

Multicouriers (`https://multicouriers.cl/`)

= What endpoints are used =

* `https://app.multicouriers.cl/api/v1/quotes` (premium shipping quotes)
* `https://app.multicouriers.cl/api/v1/project/status` (premium diagnostics/status)
* `https://app.multicouriers.cl/api/v1/token/rotate` (premium token rotation from admin)
* `https://app.multicouriers.cl/api/v1/token/rotations` (premium token rotation history from admin)
* `https://app.multicouriers.cl/api/v1/shipments` and `.../shipments/{id}` (freight order creation, status, retry and reconciliation; admin and order-status triggered)
* `https://app.multicouriers.cl/api/v1/communes` (commune catalog used to complete the receiver commune of a shipment; admin order panel)
* `https://app.multicouriers.cl/api/cities/courier` (public city catalog with courier codes; admin order panel, read-only)
* `https://app.multicouriers.cl/api/chile/cities` (Chile cities/postal codes dataset; admin/maintenance contexts)

= When data is sent =

* During shipping quote calculation when the premium dynamic shipping method is enabled and configured.
* When the store administrator runs diagnostics, project status refresh, or token actions from `WooCommerce > Multicouriers Premium`.
* When the plugin refreshes the Chile cities dataset (admin/maintenance contexts).
* When label emission is enabled and an order reaches the configured status, and when the store administrator creates, syncs or retries a shipment from the order panel.

= What data is sent =

For premium quotes and diagnostics, the plugin may send:

* Store domain
* Authentication token (API key) in the Authorization header
* Origin and destination shipping data (country, region/state, commune/city, postcode)
* Package information (weight and dimensions)
* Store currency
* Selected couriers
* Correlation and request metadata headers used for diagnostics

For shipment creation, the plugin sends the data the courier needs to print the label:

* Order reference (the order ID on this store)
* Receiver name, last names, RUT, email, phone, address, apartment and commune code
* Declared value (order subtotal), package weight and dimensions, and the order line descriptions and quantities
* Freight payment type (store account or paid on delivery) and delivery type

For the city and commune catalogs, the plugin performs a read-only request and sends no customer personal data.

Shipment data is sent to Multicouriers only, which forwards it to the courier that issues the freight order. The plugin never talks to the courier directly and never stores courier credentials.

= Service terms and privacy =

* Provider website: `https://multicouriers.cl/`
* Terms and conditions: `https://multicouriers.cl/terminos-y-condiciones`
* Privacy policy: `https://multicouriers.cl/politica-de-privacidad`

== Screenshots ==

1. Fixed-rate rules table (WooCommerce > Multicouriers Tarifas)
2. Premium configuration and diagnostics (WooCommerce > Multicouriers Premium)
3. Shipping method configuration inside WooCommerce shipping zones

== Changelog ==
= 1.2.1 =
* Compatibility: Tested up to WordPress 7.2 and PHP 8.6.
* Tests: Guard `Reflection*::setAccessible()` calls for PHP 8.6 compatibility.

= 1.2.0 =
* Feature: Conditional free shipping threshold by region and commune with custom free shipping title.
* Feature: Full support for WooCommerce Classic and Cart/Checkout Blocks Store API.

= 1.1.0 =
* i18n: Rewrite all translatable strings in PHP and JS to English so the plugin is fully translatable from `translate.wordpress.org`.
* i18n: Regenerate `languages/clevers-shipping-for-multicouriers.pot` (153 strings).
* i18n: Add initial Spanish (neutral) translation `languages/clevers-shipping-for-multicouriers-es.po` + `.mo` so all Spanish-speaking users see the UI in Spanish out of the box. Serves es_CL, es_ES, es_MX, es_AR, and any other Spanish locale via WordPress fallback.

= 1.0.9 =
* i18n: Add `languages/clevers-shipping-for-multicouriers.pot` so the plugin is translatable via translate.wordpress.org.
* i18n: Confirm `Text Domain: clevers-shipping-for-multicouriers` and `Domain Path: /languages/` headers.
* Docs: Open translation contributions at translate.wordpress.org/projects/wp-plugins/clevers-shipping-for-multicouriers.

= 1.0.8 =
* Fix: Reorder display name and slug per reviewer feedback. Display name no longer begins with a third-party trademark; slug is `clevers-shipping-for-multicouriers`.
* Docs: Update readme description and uninstall header to match the reserved slug.
* Chore: Sync MCWS_VERSION constant, plugin header and readme stable tag to 1.0.8.

= 1.0.7 =
* Fix: Replace inline copy script on premium page with enqueued `assets/js/admin-premium.js`.
* Docs: Add Terms and Privacy links for the Multicouriers API in the External Services section.
* Docs: Update Contributors to `cleversdev` to match the plugin owner.

= 1.0.6 =
* Maintenance release with stability improvements.

= 1.0.5 =
* Fix: Handle API empty response gracefully
* Fix: City dropdown format compatibility with local fallback data
* Refactor: Extract correlation_id logic into shared method
* Refactor: Create MCWS_Utils helper class
* Refactor: Create abstract base class for WooCommerce Blocks support
* Remove: Dead code from unused method

= 1.0.4 =
* Maintenance and stability improvements

= 1.0.3 =
* Version bump
* Fix: Domain path and improve uninstall cleanup

= 1.0.2 =
* Stability improvements

= 1.0.1 =
* Bug fixes and improvements

= 1.0.0 =
* Initial public release
