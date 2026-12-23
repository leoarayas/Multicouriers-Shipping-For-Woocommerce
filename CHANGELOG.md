# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- **Label emission (A8a).** An order that reaches a configurable status can now create its freight order in Multicouriers and print the label from a new "Multicouriers shipment" panel on the order screen: shipment status, freight order number, tracking link, **View label**, error reason, **Retry** on `failed`, **Sync with Multicouriers**, and a minimal form (RUT + commune) that completes the receiver data when the checkout did not collect it. Off by default: emitting creates a real freight order that the courier invoices. The order status is never changed when emission fails.
- **Shipment client (A7).** `MCWS_Api_Client` gained `create_shipment()` (reads 202 created, 200 idempotent replay and 409 reference conflict with the existing id), `get_shipment()`, `get_tracking()`, `resubmit_shipment()`, `resolve_shipment()`, `get_communes()` and `get_courier_cities()`. GET requests sign the empty body, which is what the API middleware expects. Shipments deliberately bypass the quote circuit breaker: skipping an emission would hide the real reason and leave the store without a label.
- **Customer tracking view**, behind a setting that is off by default: tracking number and label link under the order details in "My account".
- The commune of a shipment is resolved from the order city through the public city catalog, then offered as a `<select>` with the courier commune codes; the chosen `code` is stored as `_mcws_commune_code`.
- `readme.txt` now discloses the shipment, commune and city-catalog endpoints and the personal data sent when a label is created.
- Tests: `tests/ShipmentClientTest.php`, `tests/ShipmentPayloadTest.php` and `tests/shipment-client-test.php`, with a queued HTTP stub so the suite never reaches the network.

### Fixed
- The order panel no longer nests a `<form>` inside the order form, which HTML does not allow: the browser dropped the inner form, so **Create shipment** and **Retry** submitted the order and the shipment was never created. The controls now reference a form printed at the end of the page with the `form` attribute.
- The RUT and commune can be corrected on a `failed` shipment: **Retry** now sends the current order data instead of the rejected one.
- Address split no longer mistakes a street for an apartment: "La Torre 742" was parsed as street "La", no number and apartment "742". `casa`, `block` and `torre` are only treated as a unit after the street number, and markers inside a word ("Pasaje Sofia") are ignored.
- The billing apartment is no longer sent when the order ships to a different address that has no apartment.
- The item description no longer repeats the quantity: the label showed "Polera (2) (2)".

## [1.2.3] - 2026-12-02

### Added
- `mcws_cities` filter on `MCWS_Chile_Address::get_cities()` so a store can limit the commune list to the areas it actually delivers to. The filtered list feeds the checkout select, the localized JS data and the postal code lookup, so coverage and rates stay consistent.

## [1.2.2] - 2026-12-02

### Fixed
- The commune field disappeared from the classic checkout when the customer had no saved address yet. The rendered country falls back to the store's base country, but `get_value()` returned `null`, so the Chile branch was skipped and the field was dropped (WooCommerce has no `city` field type, so an empty field renders nothing). Now an empty country falls back to the base country, and countries other than CL render a plain text input instead of no field at all.
- `TypeError: Illegal offset type` (PHP 8) when the customer had no region yet: `get_value()` returns `null` and it was used as an array key. Country and state are now normalised to strings, and the fallback that lists every commune uses the commune name as key instead of the raw dataset entry.
- The commune chosen by the customer was lost on every checkout update: `renderCityOptions()` rebuilt the `<select>` without keeping the current value, so the pick that triggered the AJAX cleared itself. The current value is now restored (and reset to empty when the commune does not belong to the selected region).

## [1.2.1] - 2026-11-26

### Changed
- Bumped `Tested up to` to WordPress 7.2 and verified compatibility with PHP 8.6.
- Guarded `Reflection*::setAccessible()` in test suites for PHP 8.6.

## [1.1.3] - 2026-10-08

### Fixed
- Postcode was still left blank on stores running `<!-- wp:woocommerce/checkout -->`. The Blocks Store API never invokes the legacy `woocommerce_checkout_posted_data` filter, so two new hooks were added: `woocommerce_store_api_checkout_update_customer_from_request` rewrites the request payload (billing + shipping) before the customer is persisted, and `woocommerce_store_api_checkout_order_processed` is a defensive backstop that resolves and persists any still-missing postcode on the resulting `WC_Order`.
- `assets/js/checkout-cities-blocks.js`: `findCityInput()` now also matches `<select>` (Blocks-native commune field) and `ensureCitySelect()` no longer hides or duplicates the Blocks-native select, so React state stays in sync with the resolved commune and the postcode makes it into the Store API payload.

## [1.1.2] - 2026-10-05

### Fixed
- Fatal error on plugin load: `MCWS_Admin::init()` called `MCWS_Admin_REST::register_routes()` immediately, invoking `register_rest_route()` before the REST API was initialized (`get_rest_url()` returned null → HTTP 500). Route registration now runs on `rest_api_init`.

## [1.1.1] - 2026-10-05

### Fixed
- Postal codes returned by the Multicouriers cities API were never stored in the internal lookup, so `resolve_postal_code()` always returned empty and the checkout/order postcode was left blank. `hydrate_from_api_payload()` now populates the postal code map. Regression test: `tests/postcode-api-hydration-test.php`.

## [1.1.0] - 2026-09-14

### Changed
- All translatable strings in PHP and JS rewritten to English so the plugin is fully translatable from `translate.wordpress.org`.

### Added
- Regenerated `languages/clevers-shipping-for-multicouriers.pot` (153 strings, now in English as the base locale).
- Initial Spanish (neutral) translation: `languages/clevers-shipping-for-multicouriers-es.po` + `.mo`. WordPress fallback ensures es_CL, es_ES, es_MX, es_AR and any other Spanish locale get this translation automatically.

## [1.0.9] - 2026-09-14

### Added
- `languages/clevers-shipping-for-multicouriers.pot` translation template generated via `wp i18n make-pot`, enabling community translations through translate.wordpress.org.
- Translation contributions entry point documented in `readme.txt`.

## [Unreleased]

### Added
- CHANGELOG.md to track changes following Keep a Changelog format
- PHPUnit test suite with basic coverage for address resolution, utils, and uninstall
- CI workflow with PHP 7.4/8.0/8.1/8.2/8.3 matrix and i18n lint
- Version validation script to ensure header, readme.txt, and constant stay in sync
- CONTRIBUTING.md with development setup and commit conventions

### Changed
- Centralized version constant documentation (MCWS_VERSION is the single source of truth)

## [1.0.5] - 2026-06-01

### Fixed
- Handle API empty response gracefully
- City dropdown format compatibility with local fallback data

### Changed
- Extract correlation_id logic into shared method
- Create MCWS_Utils helper class
- Create abstract base class for WooCommerce Blocks support

### Removed
- Dead code from unused method

## [1.0.4] - 2026-05-15

### Changed
- Maintenance and stability improvements

## [1.0.3] - 2026-05-01

### Fixed
- Domain path and improve uninstall cleanup

### Changed
- Version bump for stability

## [1.0.2] - 2026-04-15

### Changed
- Stability improvements

## [1.0.1] - 2026-04-01

### Fixed
- Bug fixes and improvements

## [1.0.0] - 2026-03-15

### Added
- Initial public release
- Fixed shipping rates by region or commune
- Dynamic shipping quotes using the Multicouriers API (premium)
- WooCommerce Cart/Checkout Blocks support
- Chile region/commune helpers for checkout and postcode resolution
- Diagnostics and operational support tools

[Unreleased]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.5...HEAD
[1.0.5]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/agenciaingenium/Multicouriers-Shipping-For-Woocommerce/releases/tag/v1.0.0
