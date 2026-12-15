# Changelog

All notable changes to the InPost VonHalsky plugin for WooCommerce will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-15

First public release.

### Features
- OAuth 2.0 connection to the InPost VonHalsky API with PKCE, an encrypted client secret and automatic token refresh.
- Organization selection, with an explicit warning when access to the selected organization is lost.
- Resumable background synchronisation of InPost categories, attributes and dictionaries (Action Scheduler). The first run fetches every leaf category, later runs only the mapped ones.
- Category mapping of WooCommerce product categories to InPost leaf categories.
- Attribute mapping: every InPost attribute takes its value from a WooCommerce attribute, a product field or a fixed value. Shop values are matched to dictionary options by hand, by label or by identifier.
- Offers:
  - single offer form and bulk creation from the product list, with a readiness check of every product;
  - one offer per variation;
  - send, close, reopen and draft handling, checked against the current offer status;
  - category change of existing offers, with a preview of kept, removed and new attributes;
  - values changed on the offer form are kept and not overwritten by product changes.
- Bulk attribute edit of up to 200 offers and 20 attributes at once, with a preview.
- InPost prices: active or regular price as the base, a percentage change and rounding, or a manual price per offer. Prices in the shop never change.
- Productization: offer data and attributes filled in from the InPost catalogue by EAN or name, in bulk or from the offer form.
- Offers of trashed, deleted or unpublished products are closed at InPost; restoring the product cancels the closing.
- Marketplace events polled and applied in order.
- Order import into WooCommerce (HPOS compatible), with optional suppression of customer e-mails for InPost orders.
- Status page with connection, organization, database schema, schedules and synchronisation history; WP-CLI commands.
- Polish and English translations.
- Safe uninstall: integration data is kept by default, scheduled jobs and credentials are always removed.

### Requirements
- PHP 8.1+, WordPress 6.5+, WooCommerce 8.0 – 11.1.
- PHP extensions: `curl`, `json`, `mbstring`, `openssl`.
- InPost VonHalsky API SDK `inpostapi/inpost-vonhalsky-api-sdk-php` ^2.0 (bundled, prefixed, in the release zip).
