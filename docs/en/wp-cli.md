# WP-CLI

## Availability

The plugin registers ten commands under `inpost-vh` when WP-CLI is running. Registration is performed in `src/Providers.php`; the commands are not available during an ordinary HTTP request. The syntax and options below match the current command classes in `src/Cli/`.

Each command exits with code 0 after successful completion. `WP_CLI::error()` exits with a non-zero code; this includes invalid options, missing configuration, synchronization problems, validation failures, and unsuccessful API operations. Warnings do not necessarily produce a non-zero code, but `status` exits non-zero when the most severe check has error level.

## Catalogue synchronization

### `sync-attributes`

Drives the InPost attribute and dictionary synchronization to completion in one process. Without `--restart` it resumes an existing run; after 20 iterations without progress it errors instead of looping forever.

The first sync (when the store has no attributes yet) fetches the attributes of **all** InPost leaf categories, mapped ones first. With the full catalogue that is several thousand API calls and tens of minutes. An interrupted first sync is full again on the next start. Later syncs only refresh categories linked to store categories.

**Syntax:**

```text
wp inpost-vh sync-attributes [--restart] [--language=<language>]
```

| Option | Meaning |
|---|---|
| `--restart` | Cancels the current run and starts a new one. |
| `--language=<language>` | Language for a new run; defaults to the API language in Settings. |

**Examples:**

```bash
wp inpost-vh sync-attributes
wp inpost-vh sync-attributes --restart --language=pl
```

### `sync-categories`

Drives the category-tree synchronization to completion and then follows the automatically started attribute synchronization. `--restart` cancels the current run.

**Syntax:**

```text
wp inpost-vh sync-categories [--restart] [--language=<language>]
```

| Option | Meaning |
|---|---|
| `--restart` | Cancels the current run and starts a new one. |
| `--language=<language>` | Language for a new run; defaults to the API language in Settings. |

**Examples:**

```bash
wp inpost-vh sync-categories
wp inpost-vh sync-categories --restart
```

### `sync-events`

Drains the selected event stream until it catches up. By default it processes both streams. `--stream` must be exactly one of `offer`, `order`, or `both`; any other value errors and exits non-zero.

**Syntax:**

```text
wp inpost-vh sync-events [--stream=<stream>]
```

| Option | Meaning |
|---|---|
| `--stream=offer` | Offer events only. |
| `--stream=order` | Order events only. |
| `--stream=both` | Both streams; the default. |

**Examples:**

```bash
wp inpost-vh sync-events
wp inpost-vh sync-events --stream=order
```

### `sync-orders`

Fetches and imports marketplace orders. `--dry-run` reads and reports what would be imported, without storing or importing anything. Orders in `CREATED` status await payment and are counted as `not_importable`. Other options and positional arguments are rejected.

**Syntax:**

```text
wp inpost-vh sync-orders [--dry-run]
```

| Option | Meaning |
|---|---|
| `--dry-run` | Preview only; does not store or import orders. |

**Examples:**

```bash
wp inpost-vh sync-orders
wp inpost-vh sync-orders --dry-run
```

### `sync-organizations`

Refreshes the organization list from InPost and reports the number of known organizations. It accepts no arguments or options.

**Syntax:**

```text
wp inpost-vh sync-organizations
```

**Example:**

```bash
wp inpost-vh sync-organizations
```

## Sending offers

### `send-offer`

Sends one offer by local offer id or WooCommerce product id. `--dry-run` validates without sending. Exactly one selector must be supplied: `<offer_id>` or `--product=<product_id>`.

**Syntax:**

```text
wp inpost-vh send-offer <offer_id> [--dry-run]
wp inpost-vh send-offer --product=<product_id> [--dry-run]
```

| Option | Meaning |
|---|---|
| `<offer_id>` | Local offer id; mutually exclusive with `--product`. |
| `--product=<product_id>` | Selects the newest offer for a WooCommerce product. |
| `--dry-run` | Validates without sending. |

**Examples:**

```bash
wp inpost-vh send-offer 123
wp inpost-vh send-offer 123 --dry-run
wp inpost-vh send-offer --product=456
```

### `send-offers`

Sends many offers or previews their validation. It requires at least one selector: `--ids`, `--category`, `--status`, or `--all`. Every bulk run excludes offers with the local `is_draft` flag; status `DRAFT` means a ready offer that has not yet been sent, so `--status=DRAFT` is a valid filter. `--dry-run` does not send offers. A real operation asks for confirmation; `--yes` skips it. If any offer fails to send, the command exits non-zero.

**Syntax:**

```text
wp inpost-vh send-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all) [--dry-run] [--yes]
```

| Option | Meaning |
|---|---|
| `--ids=<ids>` | Comma-separated list of local offer ids. |
| `--category=<inpost_category_id>` | Limits results to offers mapped to an InPost category. |
| `--status=<status>` | Limits results to a status such as `DRAFT`, `SENT`, or `CLOSED`; `DRAFT` means ready offers not yet sent. The local `is_draft` flag still excludes them. |
| `--all` | Selects all non-draft offers, optionally narrowed by another filter. |
| `--dry-run` | Validates matched offers without sending. |
| `--yes` | Skips confirmation for a real send. |

**Examples:**

```bash
wp inpost-vh send-offers --status=DRAFT --dry-run
wp inpost-vh send-offers --category=1234 --yes
wp inpost-vh send-offers --ids=12,13,14
```

## Refreshing offers

### `refresh-offer`

Re-pulls one offer's state from InPost. There is no `--dry-run` mode.

**Syntax:**

```text
wp inpost-vh refresh-offer <offer_id>
```

**Example:**

```bash
wp inpost-vh refresh-offer 123
```

### `refresh-offers`

Re-pulls the state of many offers. It requires `--ids`, `--category`, `--status`, or `--all`; status `DRAFT` may select ready offers not yet sent, while offers with the local `is_draft` flag are excluded by the shared refresh filter. There is no `--dry-run` mode; individual refresh failures produce a non-zero exit code.

**Syntax:**

```text
wp inpost-vh refresh-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all)
```

| Option | Meaning |
|---|---|
| `--ids=<ids>` | Comma-separated list of local offer ids. |
| `--category=<inpost_category_id>` | Limits results to offers mapped to an InPost category. |
| `--status=<status>` | Limits results to a status such as `SENT` or `CLOSED`. |
| `--all` | Selects all non-draft offers. |

**Examples:**

```bash
wp inpost-vh refresh-offers --ids=12,13,14
wp inpost-vh refresh-offers --status=SENT
```

## Diagnostics

### `status`

Prints integration health checks. By default it checks stored tokens and configuration; `--probe` additionally performs a live API request. `--verbose` adds event cursors, recent synchronization runs, and Action Scheduler queue counts. `--format` controls the output format. An error-level result exits non-zero.

**Syntax:**

```text
wp inpost-vh status [--probe] [--verbose] [--format=<format>]
```

| Option | Meaning |
|---|---|
| `--probe` | Performs an additional API request. |
| `--verbose` | Prints cursors, runs, and queue details. |
| `--format=table|json|csv|yaml` | Output format; defaults to `table`. |

**Examples:**

```bash
wp inpost-vh status
wp inpost-vh status --probe --verbose --format=json
```

## Operational notes

Synchronization commands and offer operations may make API requests and run Action Scheduler work for an extended period; invoke them from the WordPress account and path where WP-CLI normally runs. `wp action-scheduler run` remains a separate command supplied by WooCommerce, not by this plugin.

## Section-to-code mapping

| Section | Source |
|---|---|
| Registration | `src/Providers.php` (`WP_CLI::add_command()`) |
| Catalogue synchronization | `src/Cli/AttributeSyncCommand.php`, `SyncCategoriesCommand.php`, `SyncEventsCommand.php` |
| Orders and organizations | `src/Cli/SyncOrdersCommand.php`, `SyncOrganizationsCommand.php` |
| Offers | `src/Cli/SendOfferCommand.php`, `SendOffersCommand.php`, `RefreshOfferCommand.php`, `RefreshOffersCommand.php` |
| Diagnostics | `src/Cli/StatusCommand.php` |
