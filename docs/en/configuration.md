# Configuration

Every setting has a single source of truth: `src/Config/Settings.php`. Each key exists as a class constant, defaults and bounds (`bounds()`) are defined in one place, and the settings screen (`src/Admin/Screen/SettingsScreen.php`) renders fields generically from the same list the sanitizer (`src/Config/SettingsSanitizer.php`) validates against. Settings live in a single WordPress option, `inpost_vh_settings` (autoloaded).

Screen: **WP Admin → InPost → Settings** (`admin.php?page=inpost-vh-settings`).

## Connection status panel

Above the settings form, a "Connection status" panel is rendered (`SettingsScreen::render_connection_panel()`) showing:

- a status pill: "Connected" / "Not connected",
- time until the access token expires (refreshed automatically),
- **Connect to InPost** / **Reconnect** / **Disconnect** buttons,
- **Test connection** and **Test API** buttons (AJAX, `src/Admin/Ajax/ConnectionAjax.php`) — two deliberately separate tests, because a successful token refresh alone does not guarantee the account has the right scope or organization; "Test API" performs the cheapest real authenticated call,
- the literal OAuth2 redirect URI to register with InPost: `rest_url('inpost-vonhalsky/v1/oauth/callback')`.

## OAuth 2.0 / PKCE flow

Implemented in `src/Auth/OAuth2Service.php`, `src/Auth/Rest/CallbackController.php`, `src/Auth/ConnectionManager.php` and `src/Admin/Post/AuthActions.php`.

1. Clicking **Connect to InPost** leads to `admin-post.php?action=inpost_vh_connect` (nonce-protected), handled by `AuthActions::connect()`. This keeps `client_id` and the `state` value out of the settings page's HTML entirely — they only ever exist in a `Location` header.
2. `OAuth2Service::begin_authorization()` generates:
   - a `code_verifier` (32 random bytes, base64url, RFC 7636),
   - a `code_challenge` = SHA-256(verifier), method `S256`,
   - a `state` value (24 random bytes, base64url),
   and stores them in the `wp_inpost_oauth_state` table (600s TTL, single use) rather than in a transient or the session — the callback is an unauthenticated REST endpoint, and a transient can be evicted by an object cache under memory pressure.
3. The browser is sent to the configured `authorization_service_url` with `response_type=code`, `client_id`, `redirect_uri`, `scope`, `state`, `code_challenge`, `code_challenge_method=S256`. Requested scope (`OAuth2Service::SCOPES`): `api:categories:read api:offers:read api:offers:write api:orders:read api:orders:write`.
4. After the merchant logs in, InPost redirects to `GET /wp-json/inpost-vonhalsky/v1/oauth/callback` (a route with no authentication requirement — CSRF protection comes from the single-use `state` row, not a nonce). `CallbackController::handle()` calls `OAuth2Service::exchange_code()`.
5. On a successful code exchange, the tokens (access, refresh, TTL, scope) are saved encrypted through `TokenStore`. The result page posts a `postMessage` to the **exact** origin of the window that opened the popup (never `'*'`) and closes itself; when there is no opener (blocked popup, Safari ITP, or a human pasting the URL), it falls back to a plain redirect back to the settings screen carrying only an outcome flag (`inpost_vh_oauth=success|error` and `inpost_vh_reason`) — never a code, state, or token in the URL.
6. `ConnectionManager::access_token()` is the single entry point every caller uses to obtain an access token. Token refresh is serialized behind a lock (`Support\Lock`, an atomic INSERT into `wp_options`, 60s TTL) — InPost rotates refresh tokens (spending one invalidates it), so two concurrent refreshes (Action Scheduler, admin-ajax, and WP-CLI may all run at once) must be synchronized, otherwise the losing process receives `invalid_grant` and could needlessly force the shop to reconnect.
7. A permanent rejection (`invalid_grant` or HTTP 401) from the token endpoint clears the tokens immediately and fires the `inpost_vh_reauth_required` hook, after which manual reconnection is required. Any other error is treated as transient (retried automatically on the next call).
8. **Disconnecting** (`AuthActions::disconnect()`) only clears the tokens locally — InPost does not offer a revocation endpoint, which the settings screen states explicitly.

### Secret encryption

`src/Config/Secrets.php` encrypts the Client Secret and the stored tokens with AEAD: XChaCha20-Poly1305 via `libsodium` when available, otherwise AES-256-GCM via OpenSSL. The key is derived by default from WordPress's own salts; it can be overridden with the constant `INPOST_VH_ENCRYPTION_KEY`, e.g. defined in `wp-config.php`. Every ciphertext carries a fingerprint of the key that produced it, so after a salt rotation the plugin recognizes "encrypted with a different key" and prompts for the secret to be re-entered, instead of falsely surfacing it as an authentication failure.

## Settings sections

### Connection

| Field | `Settings::` key | Type | Default |
|---|---|---|---|
| Client ID | `CLIENT_ID` | text | `''` |
| Client Secret | `CLIENT_SECRET` | password (encrypted) | `''` |
| API URL | `API_URL` | URL | `https://stage-api.inpost-group.com/inpsa` |
| Authorization service URL | `AUTH_URL` | URL | `https://stage-account.inpost-group.com/oauth2/authorize` |
| Organizations endpoint (optional) | `ORGS_ENDPOINT` | URL | `''` (derived from API URL) |
| Organization | `ORGANIZATION_ID` | select | `''` |
| Offer language | `LANGUAGE` | select | `pl` |
| Test mode | `TEST_MODE` | checkbox | off |

The defaults point at the staging environment. The **Organization** field carries a special sentinel value, `disabled` (`Settings::DISABLED_SENTINEL`) — selecting it switches the whole integration off (`Settings::is_disabled()`), treated as a deliberate opt-out rather than as "not configured". The **Offer language** field is disabled when the `inpost_vh_supported_api_languages` filter returns only one language — today the API accepts only `pl`, even though the spec's `Accept-Language` enumerates `pl|en|ua`.

The token URL and the organizations URL are both derived automatically: token = (`AUTH_URL` minus `/authorize`) + `/token`; organizations = (`API_URL` minus `/inpsa`) + `/organizations` (the organizations resource sits at the API host root, not under `/inpsa/v1`).

### Offers

Fields: Automatic sync (`AUTO_SYNC`, on by default — flags offers for resend after a product change), Catalogue hints from InPost (`PRODUCTIZATION`, on by default), Hints by name (`HINT_NAME_FALLBACK`, on by default — for a product without an EAN the category suggestion searches by product name), Allow an offer without an EAN (`ALLOW_ALT_IDENTIFICATION`, off by default — publication without an EAN is blocked by default), Alternative image base URL (`IMAGE_BASE_URL`), Probe image availability (`PROBE_IMAGES`), Default shipping time in days (`SHIPPING_TIME`, 0–365, default 2), Default return/complaint policy text (`RETURN_POLICY`, `COMPLAINT_POLICY`).

Since 1.1: Hint attributes by name (`HINT_ATTRIBUTE_BY_NAME`, on by default — a hint attribute whose id is not in the offer's category is matched by its normalised name from the local attribute table) and Hint cache lifetime (`HINT_CACHE_TTL`, seconds, 0–2592000, default 86400; 0 disables the cache). Catalogue answers (hits and misses) are stored in the `product_hint_cache` table; the housekeeping job removes expired rows.

Technical settings with no field on the screen, enforced by `Settings::bounds()` on every read: send attempt limit (`SEND_MAX_ATTEMPTS`, 1–10, default 3), max create-command retries (`CREATE_MAX_RETRIES`, 0–10, default 3), poll limit (`POLL_LIMIT`, 1–500, default 50), poll time budget in seconds (`POLL_TIME_BUDGET`, 5–120, default 30), resync limit (`RESYNC_LIMIT`, 1–500, default 50), batch size (`BATCH_SIZE`, 1–100, default 100), dirty burst limit (`DIRTY_BURST_LIMIT`, 100–100000, default 2000), default stock unit/quantity (`DEFAULT_STOCK_UNIT` = `UNIT`, `DEFAULT_STOCK_QUANTITY` = 1, 0–1000000).

### InPost prices (since 1.1)

| Field | Key | Values | Default |
|---|---|---|---|
| Base price | `PRICE_SOURCE` | `active` (sale price while a sale runs) / `regular` | `active` |
| Price change (%) | `PRICE_PERCENT` | -90…500, comma or dot; an invalid value is not saved | `0` |
| Rounding | `PRICE_ROUNDING` | `none` / `x99` (ends in .99) / `integer` (whole zloty) | `none` |

`OfferPriceResolver` computes the price; integrations can change it with the `inpost_vh_offer_price` filter. An offer with a manual price (`price_mode = manual`, `manual_price` column in `offer_price`) is skipped by the recalculation. Changing the settings recalculates offers with an automatic price: the first batch synchronously, the rest in a background job; only offers whose price changed are sent to InPost.

### Product field mapping

12 offer fields (`Settings::mappable_fields()`: name, description, brand, model, super model, SKU, EAN, manufacturer part number, width, height, length, weight), each with its own select for the WooCommerce product data source. Saved to a separate option, `inpost_vh_field_map` (`Settings::FIELD_MAP_OPTION`), registered in the same settings group as the rest of the form so a single submit persists both. A mapping the sanitizer does not recognize (e.g. a source pointing at a taxonomy that no longer exists) is dropped with a warning notice rather than silently saved as a mapping that resolves to nothing.

### Manufacturer & GPSR

Default manufacturer data for new offers (name, address, phone, email, website) and the fields required by the GPSR regulation: batch number (`GPSR_BATCH_NUMBER`), CE marking (`GPSR_CE_MARKING`, checkbox), safety information (`GPSR_SAFETY_INFORMATION`), exemption from the GPSR requirement for products placed on the market before 2024-12-13 (`GPSR_DOES_NOT_REQUIRE_INFO`).

### Orders

- **Customers** (`CUSTOMER_MODE`): `link_existing` (default — link an existing account by email, otherwise a guest order), `guest` (always a guest order), `create` (create new customer accounts).
- **Taxes** (`TAX_MODE`): `none` (default — the marketplace's total amount is authoritative, no tax computed) or `shop_rates` (compute per the shop's tax rates — InPost does not pass a tax breakdown, so this option only makes sense when the products' tax classes match what the marketplace actually charged).
- **Stock levels** (`REDUCE_STOCK`, on by default) — reduce stock when an order is imported.

Technical, with no field on the screen: order listing page size / max pages (`ORDERS_PAGE_SIZE`, 1–30 — the API maximum, default 30; `ORDERS_MAX_PAGES`, 1–100, default 10).

### Transactional emails

Applies only to orders originating from InPost — ordinary shop orders are untouched. Email suppression toggle (`DISABLE_EMAILS`, **on** by default), the list of suppressible WooCommerce email ids (`DISABLED_EMAIL_IDS`, default: `customer_on_hold_order`, `customer_processing_order`, `customer_completed_order`, `customer_refunded_order`, `customer_invoice`, `customer_note`), logging of every suppressed email (`LOG_SUPPRESSED`, on by default). Admin-facing emails (`new_order`, `cancelled_order`, `failed_order`) remain **enabled** by default — the shop owner still needs to know a sale happened. `customer_reset_password` and `customer_new_account` are never suppressed nor offered in the list (`EmailControl::NEVER_SUPPRESS`) — suppression is about order communication, not account access. The decision is made per order (`OrderImporter::META_MARKETPLACE`), never globally.

### Schedules

The daily jobs start time (`CRON_DAILY_HOUR`, 0–23, default **02:00** like the Magento crontab) — every job set to "once a day" starts every day at this full hour in the site timezone (WordPress → Settings → General). Below it, fields generated from the Action Scheduler job registry (see [diagnostics.md](diagnostics.md) and the "Recurring jobs" section below) — for each job, a separate "Enabled" checkbox and an interval select (a fixed list of interval choices in seconds: 3 min, 5 min, 10 min, 15 min, 30 min, 1 h, 6 h, 12 h, 24 h).

### Diagnostics

Extended logging (`EXTENDED_LOGS`, off by default) — logs the content of API requests and responses; warnings and errors are always logged regardless of this setting. The section links directly to WooCommerce → Status → Logs.

## Recurring jobs (schedule)

Registered by `src/Scheduler/Scheduler.php` under the Action Scheduler group `inpost-vonhalsky`:

| Job | Hook | Default interval |
|---|---|---|
| Category and attribute sync | `inpost_vh_sync_categories` | 24 h (daily at the start time) |
| Event sync — offer stream | `inpost_vh_sync_events` (`stream=offer_event`) | 5 min |
| Event sync — order stream | `inpost_vh_sync_events` (`stream=order_event`) | 5 min (shares the setting above) |
| Order sync | `inpost_vh_sync_orders` | 10 min |
| Resend changed offers | `inpost_vh_sync_updated_offers` | 5 min |
| Poll command status | `inpost_vh_poll_commands` | 3 min |
| Refresh stalest offers | `inpost_vh_refresh_stale_offers` | 5 min |
| Housekeeping | `inpost_vh_housekeeping` | 24 h (daily at the start time) |

Jobs with a shorter interval are interval schedules: the next run is due one interval after the previous one finished. A job set to 24 h is a cron schedule (`as_schedule_cron_action`) firing every day at the configured hour, so it does not drift with queue latency or run time. Action Scheduler evaluates cron in UTC, so the plugin stores the UTC equivalent of the local hour and re-anchors the action when the site's UTC offset changes (DST, a timezone change). On the day a DST switch skips the configured hour, the job runs at the first local time after the gap.

`Scheduler::sync_all()` **reconciles** rather than blindly scheduling: it compares the pending recurring action's schedule (interval, or daily start time) against the configured one and only rewrites it when they differ, and leaves a job alone while an instance of it is running, so activation or a settings save cannot multiply duplicate recurring jobs. Every enqueue is also deduplicated (`as_has_scheduled_action`) before being added.

## Section → source mapping

| Section | Source file |
|---|---|
| Connection status panel | `src/Admin/Screen/SettingsScreen.php` (`render_connection_panel`), `src/Admin/Ajax/ConnectionAjax.php` |
| OAuth2/PKCE flow | `src/Auth/OAuth2Service.php`, `src/Auth/Rest/CallbackController.php`, `src/Auth/ConnectionManager.php`, `src/Admin/Post/AuthActions.php`, `src/Db/Schema.php` (`oauth_state` table) |
| Secret encryption | `src/Config/Secrets.php` |
| All settings sections/fields | `src/Admin/Screen/SettingsScreen.php::sections()`, `src/Config/Settings.php` (constants, `defaults()`, `bounds()`), `src/Config/SettingsSanitizer.php` |
| Product field mapping | `src/Config/Settings.php` (`mappable_fields()`, `field_map()`), `src/Mapping/ShopAttributeProvider.php` |
| Transactional emails | `src/Emails/EmailControl.php` |
| Recurring jobs | `src/Scheduler/Scheduler.php` |
