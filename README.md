# InPost vonHalsky - WooCommerce Plugin

Integration of a WooCommerce shop with the InPost von Halsky marketplace: products are listed as InPost offers and InPost orders are created in WooCommerce.

WordPress 6.5+ · WooCommerce 8.0 – 11.1 · PHP 8.1+ · User guide: [English](docs/en/user-guide.md) / [Polski](docs/pl/user-guide.md) · Changes: [CHANGELOG.md](CHANGELOG.md)

## Features

- **OAuth 2.0 connection** (PKCE) to the InPost API with automatic token refresh and an encrypted client secret; status page with the health of the connection, schedules and synchronisation
- **Category mapping** of WooCommerce product categories to InPost leaf categories
- **Attribute mapping**: each InPost attribute takes its value from a WooCommerce attribute, a product field or a fixed value; shop values matched to dictionary options by hand, by label or by identifier
- **Offers**: single offer form, bulk creation from the product list with a readiness check, **one offer per variation**, category change of existing offers, close / reopen / draft handling
- **Bulk attribute edit**: up to 200 offers and 20 attributes at once (set, clear, restore from product, map to a WooCommerce field), with a preview
- **InPost prices**: active or regular price as the base, a percentage change and rounding, or a manual price per offer; prices in the shop never change
- **Productization**: fills offer data and attributes from the InPost catalogue by EAN or name
- **Product changes followed**: offers of trashed, deleted or unpublished products are closed at InPost; restoring the product cancels the closing
- **Orders**: import of InPost orders into WooCommerce (HPOS compatible), optional suppression of customer e-mails
- **Background jobs** on Action Scheduler with configurable schedules; **WP-CLI** commands for manual runs
- Polish and English interface

## Requirements

- **WordPress** 6.5 or later
- **WooCommerce** 8.0 or later (tested up to 11.1), active before the plugin is activated
- **PHP** 8.1 or later, with `curl`, `json`, `mbstring` and `openssl`
- Working WP-Cron, or a system cron that runs WP-Cron every minute
- **InPost von Halsky API credentials** (Client ID and Client Secret) — you generate them yourself by creating an application in the [InPost Merchant Portal](https://account.inpost-group.com/auth?client_id=merchant-portal&nrc=1); see the [user guide](docs/en/user-guide.md#2-connecting-to-inpost)
- **Composer** 2 is needed only to build the plugin from source

## Installation

The plugin needs its prefixed dependencies (`vendor-prefixed/`), which include the [InPost von Halsky API SDK](https://github.com/InPost-VonHalsky/InPost-vonHalsky-api-sdk-php). The release package already contains them.

> The plugin directory must be named **`inpost-vonhalsky`**.

### Method A: release package (recommended for shops)

1. Download `inpost-vonhalsky-x.y.z.zip` from [Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases), section *Assets*.
2. In the admin panel go to **Plugins → Add New → Upload Plugin**, choose the zip file and click **Install Now**.
3. Click **Activate Plugin**. **InPost** appears in the admin menu.

> ⚠️ Do **not** use **Code → Download ZIP** on GitHub. That archive has no `vendor-prefixed/` directory and its top directory has the wrong name, so the plugin would not start.

### Method B: build from source (developers)

```bash
git clone --branch v1.0.0 https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce.git
cd InPost-vonHalsky-WooCommerce
composer install
composer dist
```

`composer dist` prefixes the dependencies with PHP-Scoper and writes `dist/inpost-vonhalsky-<version>.zip`. Install that zip as in method A.

### Updating

Upload the new zip in **Plugins → Add New → Upload Plugin** and confirm replacing the current version. Settings, mappings, offers and orders are kept; database changes are applied automatically on the first admin page load.

## Configuration

Full description: [user guide](docs/en/user-guide.md). In short:

1. **InPost → Settings**: enter the Client ID and Client Secret, save, then click **Connect to InPost** and pick the organization. Production API URLs are used by default; the **InPost sandbox** option switches to the test environment.
2. **InPost → Status**: run **Sync categories**, then **Sync attributes**.
3. **InPost → Category mapping** and **Attribute mapping**: map shop categories and set the attribute value sources.
4. List products: bulk action on the **Products** list, or **InPost → Offers**.

Background jobs run on Action Scheduler and WP-Cron. On low-traffic shops disable the built-in WP-Cron (`define( 'DISABLE_WP_CRON', true );`) and run it from a system cron:

```cron
* * * * * cd /path/to/wordpress && wp cron event run --due-now > /dev/null 2>&1
```

## WP-CLI commands

- sync: `wp inpost-vh sync-organizations`, `sync-categories`, `sync-attributes`, `sync-events`, `sync-orders`;
- offers: `wp inpost-vh send-offer`, `send-offers`, `refresh-offer`, `refresh-offers`;
- diagnostics: `wp inpost-vh status`.

Options: [docs/en/wp-cli.md](docs/en/wp-cli.md).

## Development

```
inpost-vonhalsky/
├── inpost-vonhalsky.php     # Plugin bootstrap (header, constants, autoloaders)
├── uninstall.php            # Cleanup on plugin deletion
├── composer.json            # Dependencies (InPost API SDK, Action Scheduler) and build scripts
├── scoper.inc.php           # PHP-Scoper configuration for vendor-prefixed/
├── src/                     # Namespace Inpost\VonHalsky\ (admin screens, API, offers, orders, sync)
├── assets/                  # Admin JavaScript and CSS
├── languages/               # Translations
├── bin/                     # Build scripts (make-dist.sh, make-pot.sh, check-version.sh)
├── tests/                   # Unit, integration and dependency-free tests
└── docs/                    # User guide, configuration, admin panel, WP-CLI, diagnostics
```

Checks:

```bash
composer install
composer lint        # PHPCS (WordPress Coding Standards)
composer analyse     # PHPStan
composer test        # PHPUnit unit suite
composer test:docker # everything, including WordPress integration tests (Docker)
```

Releases are built by GitHub Actions: pushing a `vX.Y.Z` tag that matches the plugin version builds the zip and publishes it on the Releases page with the notes from `CHANGELOG.md`.

## Troubleshooting

- **The plugin does not start / admin notice about missing requirements**: check the PHP, WordPress and WooCommerce versions and the PHP extensions listed in the notice.
- **Jobs do not run**: **InPost → Status** shows the cron and queue state; pending jobs are in **Tools → Scheduled Actions**.
- **Logs**: **WooCommerce → Status → Logs** (source `inpost-vonhalsky`) and the **InPost → Status** page.
- More in the [user guide](docs/en/user-guide.md).

## Support

- InPost von Halsky API portal and integration questions: [apiportal@inpost.pl](mailto:apiportal@inpost.pl)
- Bugs and feature requests: [GitHub Issues](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/issues)

## Related projects

- [InPost von Halsky PHP SDK](https://github.com/InPost-VonHalsky/InPost-vonHalsky-api-sdk-php)
- [InPost von Halsky module for PrestaShop](https://github.com/InPost-VonHalsky/InPost-vonHalsky-PrestaShop)
- [InPost von Halsky module for Magento 2](https://github.com/InPost-VonHalsky/InPost-vonHalsky-Magento)

## License

[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html)
