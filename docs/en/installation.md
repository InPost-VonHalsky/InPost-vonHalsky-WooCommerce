# Installation

## Requirements

Declared in the main plugin file header (`inpost-vonhalsky.php`) and enforced by `src/Requirements.php`:

| Requirement | Minimum version | Checked by |
|---|---|---|
| PHP | 8.1 | `Requirements::check_php()` |
| WordPress | 6.5 | `Requirements::check_wp()` |
| WooCommerce | 8.0 (active) | `Requirements::check_woocommerce()` |
| Action Scheduler | provided by WooCommerce | `Requirements::check_action_scheduler()` |
| PHP extensions | `curl`, `json`, `mbstring`, `openssl` | `Requirements::check_extensions()` |

The main file header also declares `Requires Plugins: woocommerce` — WordPress 6.5+ itself refuses activation when WooCommerce is not installed, independently of the `Requirements` checks.

`openssl` is required because encryption of the stored client secret (`src/Config/Secrets.php`) uses AES-256-GCM via OpenSSL whenever `sodium` (preferred, XChaCha20-Poly1305) is unavailable in the PHP build. `sodium` is not a hard requirement.

**The plugin never fatals** on a missing dependency (`Requirements::render_notice()`): a missing requirement produces an admin notice (`notice-error`) and a quiet failure to boot the integration, rather than a white screen on the shop.

### HPOS compatibility

`inpost-vonhalsky.php` declares compatibility with High-Performance Order Storage (HPOS, custom order tables) via the `before_woocommerce_init` hook:

```php
add_action( 'before_woocommerce_init', function (): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', __FILE__, true
        );
    }
} );
```

The plugin works correctly both with HPOS enabled and with the classic post-based order tables — the Status diagnostics screen reports which mode is active (`Support/Health.php`, the `hpos` check).

## Installing from a package

1. Copy the plugin directory to `wp-content/plugins/inpost-vonhalsky` (or install as a ZIP through Plugins → Add New).
2. Activate the plugin **after** WooCommerce is activated.
3. On first activation, `Db\Activator::activate()` runs (via `register_activation_hook`) and creates the plugin's 21 custom database tables described in `src/Db/Schema.php` (`Schema::install()`, based on `dbDelta()`).
4. On deactivation, `Db\Deactivator::deactivate()` **does not remove** any data or tables — it only clears pending Action Scheduler actions in the `inpost-vonhalsky` group.

## Building the development package (Composer)

The source repository requires building production dependencies before deployment:

```bash
composer install
composer build
```

`composer build` (see `composer.json`, `scoper.inc.php`) produces a `vendor-prefixed/` directory with production dependencies (the InPost SDK, Guzzle, PSR interfaces, `league/oauth2-client`) rewritten (PHP-Scoper) into the `Inpost\VonHalsky\Vendor\` namespace, so they cannot collide with another plugin's copy of the same libraries.

The `vendor/` directory holds **only** Action Scheduler and is deliberately **not** prefixed — WooCommerce ships its own copy, and Action Scheduler's loader deliberately serves the newest registered version site-wide. A prefixed copy would register a second, invisible scheduler with its own tables whose actions would never be executed by the main runner (see the "Autoloaders" comment block in `inpost-vonhalsky.php`).

The main file loads `vendor-prefixed/autoload.php` first, falling back to `vendor/autoload.php` when absent. The Status screen (`Support/Health.php`, the `sdk` check) explicitly reports when the SDK is present in its unprefixed form ("run composer build before release") or missing entirely.

## Uninstalling

`uninstall.php` runs only after an explicit "Delete" from the Plugins screen (never on deactivation). Removing integration data is **opt-in**, because category/attribute mappings and offer history took real merchant effort to build and cannot be recovered from the API.

Always removed (regardless of the data-deletion opt-in):

- every scheduled action in the Action Scheduler group `inpost-vonhalsky` (`as_unschedule_all_actions`),
- capabilities added by the plugin (`Support\Security::remove_caps()`),
- credentials: the option holding the encrypted Client Secret and the OAuth2 tokens,
- transients and locks with the prefixes `_transient_inpost_vh_`, `_transient_timeout_inpost_vh_`, `inpost_vh_lock_`.

Removed only after opting in — setting the option `inpost_vh_delete_data_on_uninstall` to `'1'` **or** defining the constant `INPOST_VH_DELETE_DATA_ON_UNINSTALL` as truthy before deleting the plugin:

- the remaining plugin configuration options,
- all 21 custom tables (`Db\Schema::drop_all()`).

On multisite, the routine loops the above over every site in the network.

## Section → source mapping

| Section | Source file |
|---|---|
| Requirements | `inpost-vonhalsky.php` (header, L4-L20), `src/Requirements.php` |
| HPOS | `inpost-vonhalsky.php` (L91-L108) |
| Package install, tables | `inpost-vonhalsky.php` (L135-L136), `src/Db/Schema.php`, `src/Db/Activator.php`, `src/Db/Deactivator.php` |
| Build / Composer | `composer.json`, `scoper.inc.php`, `inpost-vonhalsky.php` (L46-L88), `src/Support/Health.php` (`sdk` check) |
| Uninstall | `uninstall.php` |
