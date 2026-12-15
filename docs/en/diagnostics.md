# Diagnostics

## The Status screen

**WP Admin → InPost → Status** (`admin.php?page=inpost-vh-status`, `src/Admin/Screen/StatusScreen.php`). This is the screen a support request should start from: every check `Support\Health` performs, recent sync history, queue depth, and the manual triggers — all without shell access.

> [SCREENSHOT 1] Status screen — full view: summary, action buttons, checks table, sync history.

### Overall summary

Above the checks table, a single aggregate message is shown, computed as the worst severity encountered (`Health::worst()`):

| Severity | Meaning |
|---|---|
| `error` | The integration is **not ready** — errors to fix are listed below. At least one check returned `error`. |
| `warning` | The integration works, but there are things worth attention. |
| `ok` | The integration is ready to work — no check returned `error` or `warning`. |

`Health::is_ready()` returns `true` exactly when the worst severity is not `error` (i.e. both `ok` and `warning` count as "ready").

### Manual actions (buttons)

- **Sync categories** / **Cancel category sync** — depending on whether a run is already in progress (`admin-post.php?action=inpost_vh_sync_categories_now` / `...=inpost_vh_cancel_run&run=<id>`, both nonce-protected).
- **Sync attributes** / **Cancel attribute sync** — analogous.
- **Check API connectivity** / **Refresh without probing the API** — toggles the `?probe=1` query parameter on the screen's URL. Without it, the "API connectivity" check is not performed at all (avoiding an unnecessary network call on every screen load); with `probe=1`, one real API call is made.
- Cancelling operates on a batch boundary — the current batch finishes, the next one does not start (message shown under the buttons while a run is in progress).

### The full list of `Health::checks()` checks

Checks are grouped into four categories, evaluated in this order.

#### Environment (`environment_checks`)

| Check (`id`) | Label | When `error` | When `warning` |
|---|---|---|---|
| `php` | PHP version | PHP < 8.1 | — |
| `woocommerce` | WooCommerce | `WC_VERSION` undefined (WooCommerce inactive) | — |
| `hpos` | Order storage (HPOS) | never | never — always `ok`; the message reports whether HPOS is enabled or the post tables are in use (both are supported) |
| `sdk` | InPost SDK | the SDK is completely missing (`composer install` and `composer build` have not been run) | never — the unprefixed ("plain") variant is still `ok`, but with a warning message about a possible Guzzle collision with another plugin |
| `tables` | Database tables | any of the plugin's 21 tables is missing | a schema migration is required (`dbDelta` would detect changes) |
| `encryption` | Secret encryption | a stored Client Secret exists but cannot be decrypted with the current key (typically: the WordPress salts in `wp-config.php` changed) | never |
| `https` | Image URLs | never | the shop runs on HTTP and no alternative image base URL has been set — InPost rejects offers whose images are linked without HTTPS; this is the most common cause of failed publications |

#### Configuration (`configuration_checks`)

| Check (`id`) | Label | When `error` | When `warning` |
|---|---|---|---|
| `credentials` | Credentials | Client ID or Client Secret missing | — |
| `connection` | OAuth2 authorisation | there is no working connection (`ConnectionManager::status()['connected']` false) | — |
| `organization` | Organization | the integration is configured, but no organization has been selected | the integration is deliberately switched off in settings (`ORGANIZATION_ID = disabled`) |
| `api` | API connectivity | performed **only** with `?probe=1`; `error` when the API probe does not respond | — |
| `test_mode` | Test mode | never | test mode is enabled (`X-Mock-Bypass` header is sent) — a warning to turn it off before working with real data |

#### Catalogue (`catalogue_checks`)

Skipped entirely when any of the 21 tables does not yet exist.

| Check (`id`) | Label | When `warning` |
|---|---|---|
| `categories` | InPost categories | the category catalogue has not been imported yet (0 active leaves) |
| `category_parents` | Category tree consistency | there are categories whose parent has not yet been resolved (the API described a category whose parent it did not return — usually resolves after the next sync); the check only appears when such a case exists |
| `attributes` | InPost attributes | attributes have not been imported yet (0 relations) |
| `mapping` | Shop category mapping | no shop category has been mapped to any InPost category yet — offer publication will be blocked |

#### Background processing (`scheduling_checks`)

| Check (`id`) | Label | When `error` | When `warning` |
|---|---|---|---|
| `action_scheduler` | Action Scheduler / Job queue | Action Scheduler is completely unavailable (`as_schedule_recurring_action` and friends missing — background jobs will not run); when unavailable, the remaining checks in this group are skipped | there are failed actions in the queue under the `inpost-vonhalsky` group |
| `cron` | Cron | never | the `DISABLE_WP_CRON` constant is set to true — a system cron must be confirmed to run `wp action-scheduler run` |
| `run_sync_categories` | Category sync | never | no completed run yet (`ok` when the last run succeeded, with elapsed time since completion) |
| `run_sync_attributes` | Attribute sync | never | same, for attributes |

## Where to find the logs

The plugin's logger (`src/Log/Logger.php`) publishes through WooCommerce's `wc_get_logger()`, with the source (`source`) `inpost-vonhalsky`. Logs are therefore visible in the standard place:

**WooCommerce → Status → Logs**, pick a file starting with `inpost-vonhalsky-`.

> [SCREENSHOT 2] WooCommerce → Status → Logs with entries from the `inpost-vonhalsky` source.

Warnings and errors are always logged, regardless of settings. Enabling **Extended logging** (`Settings::EXTENDED_LOGS`, Settings screen → Diagnostics section) additionally records the content of API requests and responses — useful when diagnosing rejected offers, but generates significantly more entries; do not leave it permanently on in production without a reason.

## How to inspect the Action Scheduler queue

Every job the plugin schedules (recurring and one-off) sits in the Action Scheduler group `inpost-vonhalsky` (`Scheduler::GROUP`).

1. **From the admin panel:** WooCommerce → Status → Scheduled Actions, filter by the `inpost-vonhalsky` group. That view shows pending, in-progress, complete, failed, and canceled actions — exactly the statuses `Scheduler::counts()` aggregates and the Status screen's "Job queue" check surfaces.
2. **From the plugin's own Status screen:** the "Job queue" check shows the count of pending and failed actions without leaving the plugin's screens.
3. **From WP-CLI (a WooCommerce command, not this plugin's):** `wp action-scheduler list --group=inpost-vonhalsky` / `wp action-scheduler run --group=inpost-vonhalsky` — provided by the `wp-cli/action-scheduler-command` package bundled with WooCommerce, available independently of whether this plugin's own commands are registered (see [wp-cli.md](wp-cli.md)).

> [SCREENSHOT 3] WooCommerce → Status → Scheduled Actions, filtered by the `inpost-vonhalsky` group.

When `DISABLE_WP_CRON` is set (common on hosts with an external crontab), **pending** actions will remain queued until something invokes `wp action-scheduler run` (or an equivalent) — hence the `cron` warning on the Status screen and in the settings.

## Section → source mapping

| Section | Source file |
|---|---|
| Status screen, summary, actions | `src/Admin/Screen/StatusScreen.php` |
| All `Health` checks | `src/Support/Health.php` |
| Logs | `src/Log/Logger.php` |
| Action Scheduler queue | `src/Scheduler/Scheduler.php` (`counts()`, `GROUP`) |
| Sync run history | `src/Sync/SyncRunRepository.php`, the `sync_run` table (`src/Db/Schema.php`) |
