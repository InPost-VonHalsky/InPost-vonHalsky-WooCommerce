# Admin panel

The plugin adds its own top-level **InPost** menu (icon `dashicons-store`, position 56) in the WordPress admin. Registration: `src/Admin/Menu.php`. Subpages are not hardcoded into the menu class — each screen declares itself through the `inpost_vh_admin_pages` filter, so `Menu` never needs to know about any specific screen.

> [SCREENSHOT 1] The "InPost" landing page (`admin.php?page=inpost-vh`) listing the subpages.

## Menu landing page

`Menu::render_landing()` renders a real page (not a redirect — a redirect from an admin page render would happen after output has already started) listing every declared, visible (non-`hidden`), and permission-eligible subpage, sorted by `order`. The list is built from the same declarations as the menu itself, so it can never point to a screen that does not exist.

## List of subpages (in `order`)

| Subpage | Slug | `order` | Visible in menu | File |
|---|---|---|---|---|
| Offers | `inpost-vh-offers` | 10 | yes | `src/Admin/Screen/OffersScreen.php` |
| Offer (single edit) | `inpost-vh-offer-edit` | 11 | no (`hidden`) | `src/Admin/Screen/OfferFormScreen.php` |
| Orders | `inpost-vh-orders` | 20 | yes | `src/Admin/Screen/OrdersScreen.php` |
| Category mapping | `inpost-vh-category-mapping` | 30 | yes | `src/Admin/Screen/CategoryMappingScreen.php` |
| Attribute mapping | `inpost-vh-attribute-mapping` | 40 | yes | `src/Admin/Screen/AttributeMappingScreen.php` |
| Events | `inpost-vh-events` | 50 | yes | `src/Admin/Screen/EventsScreen.php` |
| Settings | `inpost-vh-settings` | 90 | yes | `src/Admin/Screen/SettingsScreen.php` |
| Integration status | `inpost-vh-status` | 95 | yes | `src/Admin/Screen/StatusScreen.php` |
| List products on InPost | `inpost-vh-bulk-list` | — | no (`hidden`, reached from the products list) | `src/Admin/Product/BulkListing.php` |
| Edit offer attributes (since 1.1) | `inpost-vh-bulk-attributes` | 12 | no (`hidden`, **Edit attributes** bulk action on the offers list) | `src/Admin/Screen/BulkAttributeScreen.php` |

Orders imported from the marketplace are also visible on WooCommerce's own orders list (flagged as marketplace orders via metadata written by `OrderImporter`).

## Orders (`OrdersScreen`)

The list of orders fetched from InPost (the `{prefix}inpost_order` table) with a status filter, search and paging; columns: InPost ID, Status, Buyer, E-mail, Items, Value, Created. The screen only displays data — it sends no commands to InPost. InPost accepts paid orders itself (`CREATED` → `ACCEPTED`, usually within a minute) and sets unpaid ones to `REJECTED` after 12 hours; InPost rejects accept and refuse commands for an order in `CREATED` status, so the plugin does not offer them. An order reaches WooCommerce once a sync or an event sees it as `ACCEPTED`.

InPost provides buyer details (the `customer` object) only after the order is paid and accepted, so `CREATED` and `REJECTED` orders have no buyer name or e-mail; instead of empty Buyer and E-mail columns the list then shows a single cell with an explanation.

The Status column and the status filter show a readable name; in the column the raw API code is also shown under the name (to match against the API and events), and a tooltip (`title`) explains the meaning. The labels are defined in `src/Orders/OrderStatus.php`:

| API code | Label | Meaning |
|---|---|---|
| `CREATED` | Awaiting payment | New order; InPost accepts it automatically once paid and cancels it if unpaid after 12 hours. |
| `ACCEPTED` | Accepted | Paid and accepted by InPost; it is imported into WooCommerce. |
| `REFUSED` | Refused by the seller | Refused by the seller. |
| `REJECTED` | Cancelled by InPost | Set by the InPost system: not paid within 12 hours, or rejected for technical or business reasons. |
| `CANCELED` (older data: `CANCELLED`) | Cancelled by the buyer | Cancelled by the buyer. |
| `PAID`, `SENT`, `DELIVERED`, `COMPLETED`, `REFUNDED` | Paid, Sent, Delivered, Completed, Refunded | Statuses from older API responses, still recognised. |

An unknown or empty status is shown as the code alone.

## Settings (`SettingsScreen`)

Described in detail in [configuration.md](configuration.md). In short: the OAuth2 connection status panel at the top, followed by a standard WordPress Settings API form with eight sections (Connection, Offers, Product field mapping, Manufacturer & GPSR, Orders, Transactional emails, Schedules, Diagnostics).

> [SCREENSHOT 2] Settings screen — connection status panel at the top of the form.
> [SCREENSHOT 3] Settings screen — the remaining form sections (scrolled view).

## Integration status (`StatusScreen`)

Described in detail in [diagnostics.md](diagnostics.md).

> [SCREENSHOT 4] Status screen — summary, action buttons, checks table, and sync history.

## Offers (`OffersScreen`)

The offer list is built on a `WP_List_Table` (`src/Admin/Table/OfferTable.php`). The list form posts back to the same screen rather than to `admin-post.php` — `WP_List_Table`'s bulk-action selector is named `action`, the same parameter `admin-post.php` routes on — so bulk handling happens on `admin_init` (priority 20), before anything is rendered, so a redirect after the action is still possible. Single-row actions (e.g. resend, cancel) are handled by `src/Admin/Post/OfferActions.php`.

With no sort chosen, the list shows the newest offers first, so an offer just created (e.g. a draft from bulk listing) is at the top rather than below every already-synced one.

**Send** (row action) and **Send to InPost** (bulk action) are explicit merchant requests to publish the selected offers, so they also work on drafts: when validation passes, the draft flag is cleared and the offer is sent; when validation blocks it, the offer stays as it was (still a draft, nothing sent) and the message lists the blocking errors. Automatic sending (resync, command retries) and `wp inpost-vh send-offers` keep skipping drafts.

> [SCREENSHOT 5] Offers screen — list with status column and bulk actions.

### Offer deletion

**Delete locally** removes only the store's local record. The InPost API has no hard offer-delete endpoint; it provides close and reopen operations only. To take an offer off sale at InPost, use **Close**.

## Offer — edit (`OfferFormScreen`)

A hidden subpage (absent from the menu), opened from a link in the offer list; the single-offer edit form. Save handling is implemented by `src/Admin/Post/OfferFormActions.php`.

- **Save** only stores the form. Nothing is sent to InPost, and the notice says so explicitly, pointing to “Save and send to InPost”.
- **Save and send to InPost** stores the form and then sends the offer under the same rule as the list's **Send**: a draft is published (its draft flag cleared) without a separate “mark as ready” step. If validation blocks the send, the data is still saved, the offer stays unsent (and a draft, if it was one) and the notice lists the blocking errors; the full list is shown in the validation panel above the form.

The editable **Instrukcje / Manuals** section lets merchants add, edit and remove up to 20 manuals; blank rows are ignored, order is preserved, and title/URL validation is shown before sending.

## Category mapping (`CategoryMappingScreen`)

Links WooCommerce product categories to InPost leaf categories. Two halves of the screen: a list of already-mapped links, and an editor for one InPost category at a time. The editor is driven by text search rather than solely by a rendered tree — with thousands of categories, typing three letters beats expanding six levels of nesting — but browsing the tree is also available when the merchant does not know the category name. The screen refuses to be useful before the category catalogue exists, and says so explicitly, instead of showing an empty, unexplained form.

> [SCREENSHOT 6] Category mapping screen — link list plus search editor.

## Attribute mapping (`AttributeMappingScreen`)

Maps InPost attributes to WooCommerce product data, per category. The category list is sorted worst-first — categories with unmapped **required** attributes at the top, because an unmapped required attribute is exactly what blocks a publication. It includes a "copy from category" control — many related categories (e.g. clothing leaves) want the same colour/size mapping, and without copying, manually mapping dozens of similar categories would be impractical.

> [SCREENSHOT 7] Attribute mapping screen — category list sorted by gaps plus editor.

## List products on InPost (`BulkListing`)

Not a separate menu entry — triggered as a bulk action (`inpost_vh_list_on_inpost`) from the WooCommerce products list (Products → select → Bulk actions). It leads to an interstitial screen showing, for every selected product, what will happen to it (pre-validation, `Offer\ProductPreValidation`) — deliberately not a one-click action, because creating drafts directly would either produce hundreds of drafts that silently fail validation, or reject the whole batch because of one bad product. Creation itself is queued through Action Scheduler in batches of 20 products (`BulkListing::BATCH`) — not in a single HTTP request. The pre-validation preview is capped at 300 products per page load (`BulkListing::MAX_PREVIEW`).

> [SCREENSHOT 8] "List products on InPost" interstitial screen with a per-product validation summary.

## Screens and dialogs added in 1.1

- **Edit offer attributes** (`BulkAttributeScreen`, `inpost-vh-bulk-attributes`) — the `edit_attributes` bulk action on the offers list (`OfferActions::handle_bulk()`) stores the selection (up to 200 offers) in a per-user transient for 1 h and redirects with a token. The "Preview changes" form posts back to the same screen (nonce `inpost_vh_bulk_attributes_preview`) and `BulkAttributeEditService::plan()` builds the plan; "Apply" goes to `admin-post.php?action=inpost_vh_bulk_attributes_apply` (`src/Admin/Post/BulkAttributeActions.php`). Screenshots: `docs/img/user-guide/08-04-edycja-atrybutow.png`, `08-05-podglad-zmian-atrybutow.png`.
- **Dictionary value mapping** — a view of the attribute mapping screen (`inpost-vh-attribute-mapping&category=<id>&values=<attribute_id>`), saved via `admin-post.php?action=inpost_vh_save_value_map` (`MappingActions`), data in the `attribute_value_map` table.
- **Change of an offer's category** — a dialog in the offer form (`assets/admin/js/offer-category.js`), search via `wp_ajax_inpost_vh_category_search`, attribute preview via `wp_ajax_inpost_vh_offer_category_preview` (`OfferCategoryAjax`), saved together with the offer form.
- **Fill from the InPost catalogue** — a panel in the offer form (`assets/admin/js/offer-hint.js`), AJAX `inpost_vh_offer_hint_search` and `inpost_vh_offer_hint_apply` (`OfferHintAjax`).
- **InPost prices** — a new settings section (`inpost_vh_prices`) and the "InPost price" field (automatic/manual) in the product data section of the offer form.

## Connection tests and AJAX/admin-post actions

- **Connect to InPost / Reconnect / Disconnect** — `admin-post.php` targets handled by `src/Admin/Post/AuthActions.php` (every handler follows the same order: capability → nonce → work → redirect → `exit`).
- **Test connection** / **Test API** — AJAX endpoints in `src/Admin/Ajax/ConnectionAjax.php`; the first only checks whether an access token can be obtained, the second performs the cheapest real authenticated API call (the distinction matters diagnostically — it tells you which half is broken). Neither response ever includes a token, not even a truncated preview.
- **Refresh organization list** — `admin-post.php?action=inpost_vh_refresh_organizations`, `AuthActions::refresh_organizations()`.

## Permissions

Every screen requires the capability defined in `src/Support/Security::CAP` (checked by `Security::require_cap()` at the start of every render).

## Section → source mapping

| Section | Source file |
|---|---|
| Menu and landing page | `src/Admin/Menu.php` |
| Settings | `src/Admin/Screen/SettingsScreen.php` |
| Status | `src/Admin/Screen/StatusScreen.php` |
| Offers | `src/Admin/Screen/OffersScreen.php`, `src/Admin/Table/OfferTable.php`, `src/Admin/Post/OfferActions.php` |
| Offer — edit | `src/Admin/Screen/OfferFormScreen.php`, `src/Admin/Post/OfferFormActions.php` |
| Category mapping | `src/Admin/Screen/CategoryMappingScreen.php`, `src/Admin/Table/CategoryMappingTable.php` |
| Attribute mapping | `src/Admin/Screen/AttributeMappingScreen.php` |
| List products on InPost | `src/Admin/Product/BulkListing.php` |
| Edit offer attributes | `src/Admin/Screen/BulkAttributeScreen.php`, `src/Admin/Post/BulkAttributeActions.php`, `src/Offer/BulkAttributeEditService.php` |
| Connection actions | `src/Admin/Post/AuthActions.php`, `src/Admin/Ajax/ConnectionAjax.php` |
| Permissions | `src/Support/Security.php` |
