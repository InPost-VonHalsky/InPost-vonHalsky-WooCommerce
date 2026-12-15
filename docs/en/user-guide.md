# InPost plugin for WooCommerce - user guide

> 🇵🇱 Wersja polska: [../pl/user-guide.md](../pl/user-guide.md)

Plugin version 1.0.1 · WordPress 6.5+ · WooCommerce 8.0–11.1 · PHP 8.1+

> **How to use this guide.** The guide has three parts:
>
> 1. **[Quick start](#quick-start--10-steps)** — 10 steps from installation to your first published offer and first order. Each step ends with a **"✅ Success when…"** checkpoint. Start here.
> 2. **[Detailed documentation](#detailed-documentation)** — a description of every screen and setting. The **"More"** links in the Quick start lead to the right place.
> 3. **[Advanced features](#advanced-features)** — filling offers from the InPost catalogue and editing the attributes of many offers at once. You do not need them to get started.
>
> Each step says **who** does it: **You** (the person running the store) or **IT** (the server administrator or hosting company). Technical terms are explained in the [Glossary](#glossary).
>
> **Labels on screen.** The plugin panel follows the WordPress language. This guide uses the English labels, which is also the language of the screenshots. In a WordPress installation set to Polish, the same fields and buttons have Polish names.

## Contents

**Part I — Getting started**

- [Who does what](#who-does-what)
- [Prerequisites](#prerequisites)
- [Quick start — 10 steps](#quick-start--10-steps)

**Part II — [Detailed documentation](#detailed-documentation)**

- [Introduction](#introduction)
- [1. Installation](#1-installation) (including [Background jobs (cron)](#background-jobs-cron) with a [message for IT](#message-for-the-administrator--hosting-company))
- [2. Connecting to InPost](#2-connecting-to-inpost) (including [the Merchant Portal application](#create-an-application-in-the-merchant-portal))
- [3. Settings](#3-settings)
- [4. Category mapping](#4-category-mapping)
- [5. Attribute mapping](#5-attribute-mapping)
- [6. Listing products on InPost](#6-listing-products-on-inpost)
- [7. Editing an offer](#7-editing-an-offer)
- [8. Offer list](#8-offer-list)
- [9. Orders from InPost](#9-orders-from-inpost)
- [10. WooCommerce emails for InPost orders](#10-woocommerce-emails-for-inpost-orders)
- [11. Integration status and diagnostics](#11-integration-status-and-diagnostics)
- [12. WP-CLI commands](#12-wp-cli-commands) (for IT)
- [13. Troubleshooting](#13-troubleshooting) (including [Redirect URI pitfalls](#redirect-uri-pitfalls) and [Contacting support](#contacting-support))

**Part III — [Advanced features](#advanced-features)**

- [Filling offers from the InPost catalogue](#filling-offers-from-the-inpost-catalogue)
- [Editing the attributes of many offers](#editing-the-attributes-of-many-offers)
- [Other features described in Part II](#other-features-described-in-part-ii)

**[Glossary](#glossary)**

---

## Who does what

| Task | Who | Where |
|---|---|---|
| Installing the plugin from a `.zip` file | You (or IT) | WordPress admin → **Plugins** |
| System cron — only for a low-traffic store or when WP-Cron is disabled | **IT** / hosting | Store server |
| Creating the application and credentials (Client ID, Client Secret) | You | InPost Merchant Portal |
| Connecting the plugin to InPost, mapping categories and attributes, listing offers | You | WordPress admin → **InPost** |
| Handling orders and shipments | You | WordPress admin → **WooCommerce → Orders**, **InPost → Orders**, your shipping plugin (e.g. ShipX) |
| WP-CLI commands, server logs | **IT** | Store server |

---

## Prerequisites

Check these before you start — gaps in this list are the most common cause of problems with the first offer.

**Account and credentials (You)**

- An **InPost Merchant Portal** account with access to creating API applications. If you do not have one, contact your InPost account manager.
- **You generate the Client ID and Client Secret yourself** in the Merchant Portal by creating an application for your store ([step 3](#step-3--application-in-the-merchant-portal)). InPost does not send these credentials.
- A WordPress administrator account (or a role that can manage WooCommerce).

**Store server (IT)**

- WordPress 6.5 or later, WooCommerce 8.0 or later (tested up to 11.1), PHP 8.1 or later with the `curl`, `json`, `mbstring` and `openssl` extensions.
- The store is publicly available over **HTTPS** (InPost downloads offer images over HTTPS only, and the return address after sign-in must also be HTTPS).
- Working **background jobs**. The built-in WP-Cron, which runs on site visits, is usually enough. With low traffic or when WP-Cron is disabled, you need a system cron run every minute ([Background jobs (cron)](#background-jobs-cron)).

**Products (You)** — before listing offers:

- store currency **PLN** (InPost sells in PLN; the plugin sends prices in the store currency),
- a **price** above zero and a product **tax class** (when the rate cannot be determined, the plugin uses **Default VAT rate** — 23% by default),
- at least one **image** reachable from the internet over **HTTPS** (InPost does not accept images over HTTP),
- an **EAN/GTIN** with a valid check digit, or **brand + manufacturer part number (MPN)** — [Product requirements](#product-requirements),
- a name, brand and description (a description shorter than 100 characters gives a warning),
- a WooCommerce **product category** that you will map to an InPost category,
- for products covered by GPSR — manufacturer details (name and email or phone) and safety information.

**Shipments (You, optional)**

- The plugin imports orders with the delivery type and parcel locker code, but **does not create shipments or labels**. You prepare shipments in your usual process, e.g. in the **InPost ShipX** plugin — [ShipX and marketplace orders](#shipx-and-marketplace-orders).

---

## Quick start — 10 steps

Follow the steps in order. Each one ends with a **✅ Success when…** checkpoint — do not move on until you see it. Details are behind the **More** link.

### Step 1 — Install the plugin

**Who:** You (`.zip` file) or IT.

1. Download the plugin ZIP file from [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases) (the *Assets* section). Do not use the **Code → Download ZIP** button — that file does not contain the required libraries.
2. In the WordPress admin, open **Plugins → Add New → Upload Plugin**, select the file and click **Install Now**, then **Activate Plugin**.

✅ **Success when** the left menu shows **InPost** with the submenu **Start**, **Offers**, **Orders**, **Category mapping**, **Attribute mapping**, **Events**, **Settings** and **Status**, and there is no red notice about missing requirements at the top of the screen.

More: [1. Installation](#1-installation).

### Step 2 — Background jobs (cron)

**Who:** You (check). IT / hosting — only if a system cron is needed.

The plugin downloads orders, sends offer changes and refreshes statuses and the catalogue in the background. **Without working background jobs, offers do not change status and orders do not reach the store.**

**Usually you do not need to configure anything.** WordPress has a built-in WP-Cron that runs jobs when someone visits the store. WooCommerce also runs them while someone works in the admin panel. With regular store traffic this is enough.

A system cron (a server scheduler that does not depend on traffic) is needed when:

- the store has little traffic — jobs then wait for the next visit, e.g. an order paid at night reaches WooCommerce only in the morning;
- the hosting provider has disabled WP-Cron (`DISABLE_WP_CRON`) — without a system cron, jobs do not run at all;
- the checkpoint below shows delays.

In that case, send your administrator or hosting company the [ready-made message](#message-for-the-administrator--hosting-company) asking for a system cron every minute.

✅ **Success when** in **InPost → Status** the **Action Scheduler**, **Job queue** and **Cron** (if shown) rows of the checks table show no warnings, and in **WooCommerce → Status → Scheduled Actions**, **Pending** tab, jobs in the `inpost-vonhalsky` group are not more than a few minutes overdue.

More: [Background jobs (cron)](#background-jobs-cron).

### Step 3 — Application in the Merchant Portal

**Who:** You.

1. In WordPress, open **InPost → Settings**. In the **Connection status** panel, select and copy the address next to **Redirect URL to register with InPost**.
2. Log in to the [Merchant Portal](https://account.inpost-group.com/auth?client_id=merchant-portal&nrc=1) and create an application as described in the [InPost API documentation](https://inpsa-api-portal.inpost-group.com/#) (**Docs → Configuration** menu).
3. Paste the address copied in step 1 as the **Redirect URI** — without any changes.
4. In the **Scope** section, tick **all five** scopes from the [list of required scopes](#create-an-application-in-the-merchant-portal) and click **Save changes**.
5. Copy the **Client ID** and **Client Secret**. Treat the secret like a password.

✅ **Success when** you have the Client ID and Client Secret, and the application in the portal has the Redirect URI saved and 5 scopes ticked.

More: [Create an application in the Merchant Portal](#create-an-application-in-the-merchant-portal).

### Step 4 — Connect to InPost

**Who:** You.

1. In **InPost → Settings**, **Connection** section, check that **InPost sandbox** is **disabled**. Merchant Portal credentials are production credentials, and the plugin connects to production by default — do not change the API URLs.
2. Enter the **Client ID** and **Client Secret** → click **Save settings**.
3. In the **Connection status** panel, click **Connect to InPost**. The InPost sign-in page opens: sign in with your Merchant Portal account and approve the application's access to your account (consent screen). The window closes by itself.
4. In the **Organization** list, select your store's organization (if the list is empty, click **Refresh organization list**) → **Save settings**.
5. Click **Test connection**, then **Test API**.

✅ **Success when** the panel shows **CONNECTED** and the message **Connected to InPost.**, **Test connection** succeeds, and **Test API** shows the number of downloaded categories.

More: [2. Connecting to InPost](#2-connecting-to-inpost). Sign-in error? [Redirect URI pitfalls](#redirect-uri-pitfalls).

### Step 5 — First category download

**Who:** You.

The plugin refreshes the InPost category catalogue automatically once a day (02:00 by default). Do not wait until the night — start the first download manually:

1. Open **InPost → Status** and click **Sync categories**.
2. After the categories are downloaded, the plugin starts downloading attributes by itself. The first attribute download covers every InPost category and can take up to tens of minutes — you can move on to step 6 meanwhile.

✅ **Success when** the category run in **Recent syncs** has the status **COMPLETED**, and **InPost → Category mapping** shows the **New mapping** form.

More: [When you can start mapping](#when-you-can-start-mapping).

### Step 6 — Default offer data

**Who:** You.

In **InPost → Settings**, fill in once the data that goes into every offer:

- **Offers** — **Default shipping time (days)**, **Default VAT rate**, **Default returns policy** and **Default complaints policy**,
- **Product field mapping** — which product fields hold the EAN, brand and manufacturer number, if your store keeps them in custom fields,
- **Manufacturer and GPSR** — default manufacturer details and product safety information (or tick that your products do not require GPSR information),
- **InPost prices** — keep the defaults (prices as in the store) or set a percentage change and rounding.

Click **Save settings**.

✅ **Success when** a settings-saved notice appears at the top of the screen after saving, with no red field errors.

More: [3. Settings](#3-settings).

### Step 7 — Category mapping

**Who:** You.

1. Open **InPost → Category mapping**.
2. In **New mapping**, type at least two characters of an InPost category name and select a leaf category (or click **Browse tree**).
3. In **Store categories**, select the WooCommerce categories with the products you want to list → **Add mapping**.
4. Repeat for every store category you want to list from.

✅ **Success when** the categories of your pilot products are on the **Existing mappings** list, and the **Store category mapping** check in **InPost → Status** shows no warning.

More: [4. Category mapping](#4-category-mapping).

### Step 8 — Attribute mapping

**Who:** You.

1. Open **InPost → Attribute mapping**. Categories with gaps are at the top of the list.
2. Click a category and, for every **required** attribute, choose the value source: a WooCommerce attribute, a product field or a fixed value, and save your changes.
3. For dictionary attributes (a list of InPost values), check that your store values have matches — [Dictionary values](#dictionary-values).

✅ **Success when** the categories of your pilot products have the status **COMPLETE** (instead of e.g. **4 MISSING**).

More: [5. Attribute mapping](#5-attribute-mapping).

### Step 9 — Pilot: 1–3 products

**Who:** You.

Before listing your whole catalogue, test the process on a few products:

1. **Products → All Products** — select 1–3 products → choose **List on InPost** in **Bulk actions** → **Apply**.
2. Check the preview: **Ready**, **With warnings**, **Blocked** (will be skipped). Click the button that creates draft offers (**Create draft offers for N products**).
3. Open **InPost → Offers**, click **Edit** next to an offer, fix the errors from the validation panel and click **Save and send to InPost**. You can also select offers on the list and use the **Send to InPost** bulk action.
4. Watch the status on the offer list: **Sent** → **Processing** (InPost is checking the offer) → **Created** → **Published**.

✅ **Success when** the offers have the status **Published**. InPost's check can take a while — the plugin refreshes statuses by itself (every 3–5 minutes by default); for a single offer you can click **Refresh**. **Rejected**, **Validation error** or **Not created**: [Understand offer statuses](#understand-offer-statuses).

Then list the rest of your products the same way. More: [6. Listing products on InPost](#6-listing-products-on-inpost), [7. Editing an offer](#7-editing-an-offer).

### Step 10 — Orders and shipments

**Who:** You.

1. InPost orders appear in **InPost → Orders** and as regular orders in **WooCommerce → Orders** — after the buyer pays, usually within a quarter of an hour (orders are imported every 10 minutes, events every 5 minutes). Unpaid orders (**Awaiting payment**) are not created in the store yet.
2. In **InPost → Settings → Transactional emails**, keep **Block selected emails for InPost orders** enabled — InPost notifies the buyer itself.
3. Prepare the shipment in your usual process (e.g. in the InPost ShipX plugin), using the parcel locker code shown on the order.

✅ **Success when** the first InPost order is visible in **WooCommerce → Orders** with the status **Processing**.

More: [9. Orders from InPost](#9-orders-from-inpost), [10. WooCommerce emails for InPost orders](#10-woocommerce-emails-for-inpost-orders).

> **Day to day:** **InPost → Status** shows whether everything works and what needs attention — [11. Integration status and diagnostics](#11-integration-status-and-diagnostics).

---

## Detailed documentation

Below is a description of every screen and setting of the plugin, in the order of the Quick start.

## Introduction

The plugin connects your WooCommerce store to the InPost marketplace. It creates InPost offers from your store's product data, helps keep them up to date when products change, and imports marketplace orders into WooCommerce. This lets you manage offers and orders from your store's admin panel.

After you activate the plugin, the **InPost** menu appears in the WordPress admin panel. The **Start** page provides a brief introduction and links to the plugin screens.

### InPost menu screens

| Screen | Purpose |
|---|---|
| **Start** | Displays brief information about the integration and links to the plugin screens. |
| **Offers** | Lets you view offers sent to InPost, their statuses, and available actions. |
| **Orders** | Shows orders imported from InPost and their import status in WooCommerce. |
| **Category mapping** | Maps your store's product categories to InPost categories. |
| **Attribute mapping** | Specifies which product data to use for InPost attribute values. |
| **Events** | Shows offer and order events received from InPost, which can help explain status changes. |
| **Settings** | Contains the InPost connection, default values, schedules, and diagnostic settings. |
| **Status** | Shows whether the connection and other integration components are ready to work. |

The **List products on InPost** command is not a separate menu item. Open it from the WooCommerce product list.

The order of the first-time setup is described in [Quick start — 10 steps](#quick-start--10-steps).

### What happens automatically after setup

After you connect your account and set up mappings, the plugin runs some background jobs. However, it does not list all products automatically. You still select products, review the preview, complete the offer, and submit it to InPost.

Workflow: verify the installation -> connect the API -> sync and map categories and attributes -> prepare products -> review and submit offers -> manage orders.

| Job | Default frequency |
|---|---|
| **Category and attribute sync** | Once a day at 2:00 AM. Retrieves the current category and attribute catalog. |
| **Event sync** | Every 5 minutes. Retrieves offer and order events. |
| **Order sync** | Every 10 minutes. Retrieves new orders and imports them into WooCommerce after payment. |
| **Submission of changed offers** | Every 5 minutes. Submits tracked offer changes after a product changes. |
| **Command status checks** | Every 3 minutes. Checks the results of submitted commands. |
| **Refreshing the oldest offers** | Every 5 minutes. Refreshes the statuses of offers that have gone the longest without an update. |
| **Cleanup** | Once a day. Cleans up integration data. |

Jobs run according to **InPost -> Settings -> Schedules**. Their actual timing also depends on WP-Cron and the **Scheduled Actions** queue. If jobs do not start, check **InPost -> Status** and ask your store administrator to check the schedule.

You still sync categories and attributes, create mappings, select products, check for errors, and submit offers. The plugin can automatically mark changes to price, stock level, tax rate, and images for submission after a product change if **Mark offers for submission after a product change** is enabled.


### How to read this guide

- Bold text indicates a label shown on screen. The plugin panel follows the WordPress language; this guide uses the English labels, which is also the language of the screenshots. In a WordPress installation set to Polish, the same fields and buttons have Polish names.
- **InPost -> Settings** means you first open **InPost**, then select **Settings**.
- Steps are numbered. Follow them in the order shown.

![InPost start page and menu in the store admin panel](../img/user-guide/00-01-inpost-start.png)
*Fig. InPost start page with links to the plugin screens.*


## 1. Installation

### Requirements

| Component | Requirement |
|---|---|
| WordPress | Version 6.5 or later. |
| WooCommerce | Version 8.0 or later, installed and active before you activate the plugin. The plugin has been tested through version 11.1. |
| Background jobs | WooCommerce must provide a working background job service. The plugin uses it for automatic synchronization. |
| PHP | Version 8.1 or later. |
| PHP extensions on your hosting plan | `curl`, `json`, `mbstring`, and `openssl`. If an extension is missing, ask your server administrator or hosting provider to enable it. |
| Order storage | Both HPOS and the classic WooCommerce order storage method are supported. You do not need to change this setting. |

### Install from a ZIP file

1. Download the plugin ZIP package from [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases).
2. In the WordPress admin panel, open **Plugins -> Add New -> Upload Plugin**.
3. In the **Plugin zip file** field, select the downloaded ZIP file.
4. Click **Install Now** and wait for the installation to finish.
5. On the summary screen, click **Activate Plugin**.

After activation, **InPost** appears in the admin menu. Open **InPost -> Start** to view links to the plugin screens. If the required versions or PHP extensions are unavailable, the panel displays an admin notice listing what is missing.

The **InPost** menu requires the WordPress `manage_inpost_vonhalsky` capability. The plugin grants it to roles that manage WooCommerce and to administrators. If you use a custom role and do not see the menu, ask your store administrator to check the capability. See chapter 13 for more information.


![Plugin row in the WordPress plugin list](../img/user-guide/01-01-plugin-row.png)
*Fig. Plugin row after activation. The Deactivate link means the plugin is active.*

### Background jobs (cron)

**Cron** is a job scheduler — it runs a given command automatically, e.g. every minute. The plugin does all of its InPost synchronisation in the background: it downloads orders and events, sends offer changes, checks the results of submitted commands and refreshes the category catalogue. The jobs go into the WooCommerce queue (**WooCommerce -> Status -> Scheduled Actions**, group `inpost-vonhalsky`). WP-Cron runs the queue on store visits, and WooCommerce also runs it while someone works in the admin panel (at most once a minute).

**A system cron is not mandatory.** With regular store traffic WP-Cron is enough and nothing needs to be configured. It has two limitations, though:

- when nobody visits the store or the admin panel for a long time, jobs wait — orders and offer status changes appear only after the next visits;
- some hosting providers disable WP-Cron (the `DISABLE_WP_CRON` constant in `wp-config.php`) — without a system cron, jobs then do not run at all.

That is why, for low-traffic stores and always when WP-Cron is disabled, we recommend that the **server administrator or hosting company** set up a system cron that runs every minute. This cannot be done in the WordPress admin — the easiest way is to send them the ready-made message below.

**You only do the connection setup, the mappings and the choice of products to list by hand** — after that, offer updates and order imports happen automatically.

#### Message for the administrator / hosting company

Copy it, fill in the store address and send it to your administrator or the hosting company's technical support:

> Hello,
>
> please add a cron job for the WordPress/WooCommerce store at [store address]. The job should run **every minute**, under the user account the store runs as. If WP-CLI is available on the server:
>
> `* * * * * cd /path/to/wordpress && wp cron event run --due-now --quiet`
>
> where `/path/to/wordpress` is the directory containing `wp-config.php`. If WP-CLI is not available, please call this address every minute:
>
> `* * * * * curl -s "https://[store address]/wp-cron.php?doing_wp_cron" > /dev/null 2>&1`
>
> Once the cron job runs, you can add the line `define( 'DISABLE_WP_CRON', true );` to `wp-config.php` so that WordPress does not run jobs on page visits.
>
> Thank you.

After the cron job is set up, check **InPost -> Status**. When WP-Cron is disabled, a **Cron** row appears in the checks table: **OK** means the system cron runs the jobs, and **WARNING** means jobs have been waiting for more than 10 minutes. Details: [Background jobs](#background-jobs).

### Update the plugin

1. Download the ZIP package for the newer version from [GitHub Releases](https://github.com/InPost-VonHalsky/InPost-vonHalsky-WooCommerce/releases).
2. Open **Plugins -> Add New -> Upload Plugin**.
3. Select the new version's ZIP file in the **Plugin zip file** field and click **Install Now**.
4. If WordPress recognizes the existing version, confirm that you want to replace it as directed by the on-screen message.
5. When the update is complete, check that the **Deactivate** link still appears next to the plugin. This means it is still active.

The update does not remove settings or saved integration data. WooCommerce products and orders also remain in the store.

### Deactivate and delete

Deactivating and deleting the plugin are two different actions.

1. Open **Plugins -> Installed Plugins**.
2. Click **Deactivate** next to the plugin if you only want to turn it off. Scheduled integration jobs will stop, but the settings, mappings, and other integration data will remain in the store.
3. To remove the plugin, click **Delete** after deactivating it, then confirm the deletion in the WordPress admin panel.

After you permanently delete the plugin, its saved InPost credentials and main settings are removed. By default, integration data such as category and attribute mappings, product field mappings, offer history, and saved marketplace order information remain in the store. WooCommerce products and orders are not deleted.

If the site administrator previously enabled the option to delete integration data on uninstall, product field mappings and other saved integration data will also be removed. If you are unsure, contact your site administrator before deleting the plugin.


## 2. Connecting to InPost

The plugin connects to InPost through an **application** created in the InPost Merchant Portal. **You generate the Client ID and Client Secret yourself** in the Merchant Portal by creating an application for your store — InPost does not send these credentials. Do not enter your WordPress admin or customer account login details in these fields.

You need an **InPost Merchant Portal** account with access to creating API applications. If you do not have one, contact your InPost account manager.

### Create an application in the Merchant Portal

1. In WordPress, open **InPost -> Settings** and, in the **Connection status** panel, copy the address shown next to **Redirect URL to register with InPost**. It usually looks like `https://your-store.com/wp-json/inpost-vonhalsky/v1/oauth/callback`.
2. Log in to the [Merchant Portal](https://account.inpost-group.com/auth?client_id=merchant-portal&nrc=1) and create an application as described in the [InPost API documentation](https://inpsa-api-portal.inpost-group.com/#) (**Docs → Configuration** menu).
3. Paste the address copied in step 1 as the **Redirect URI**. It must be **identical** — same protocol (`https`), same domain (with or without `www`) and same path, with no extra trailing slash.
4. In the **Scope** section, tick **all five** scopes from the table below and click **Save changes**.
5. Copy the generated **Client ID** and **Client Secret**.

| Scope | What the plugin uses it for |
|---|---|
| `api:categories:read` | Downloading the InPost category and attribute tree |
| `api:offers:read` | Reading offers: statuses, verification results, offer events |
| `api:offers:write` | Creating and updating offers: prices, stock, images, attributes, closing and resuming |
| `api:orders:read` | Importing orders and order events |
| `api:orders:write` | Order operations — the plugin requests this scope when connecting |

> **A missing scope** usually shows up like this: the connection succeeds, but some operations then fail with a permission error (e.g. no categories, or an error when sending an offer). Tick the missing scopes in the portal, click **Save changes**, then click **Reconnect** in the plugin.

**Treat the Client Secret like a password**: do not send it by e-mail or chat, keep it in a password manager. If you regenerate the Client Secret in the portal, the previous one stops working — enter the new one in the plugin, save the settings and reconnect the store.

### Enter your credentials and start authorization

1. Open **InPost -> Settings**.
2. Enter the **Client ID** and **Client Secret** generated in the Merchant Portal.
3. Click **Save settings**.
4. In the **Connection status** panel, click **Connect to InPost**.
5. In the InPost window that opens, sign in if prompted, then approve the access needed to manage your store's offers and orders.
6. When authorization is complete, the window closes and the settings screen shows **CONNECTED** and the message **Connected to InPost.**

If your browser blocks the pop-up window, authorization opens in the current tab. When you return to settings, check that the status has changed to **CONNECTED**. If authorization does not complete, read the message next to the status, correct the details, or check the application's Redirect URI and scopes in the Merchant Portal.

After you save the **Client Secret**, the panel does not show its value. The field stays blank, and the saved secret is marked as retained. Leave this field blank when saving settings again if you do not want to change the secret.

### Select an organization

1. After connecting, open the **Organization** list.
2. Select the organization for your store, where you want offers and orders to be managed.
3. If the organization you expect is not listed, click **Refresh organization list**, then open the list again.
4. Click **Save settings** to save your selection.

The organization list is retrieved from your InPost account. If the list is empty, the plugin tries to populate it automatically. Select the correct organization and do not leave the field blank.

### Check the connection status

| Status on screen | Meaning |
|---|---|
| **CONNECTED** | The plugin can obtain valid access to InPost. The token is refreshed automatically when needed. |
| **NOT CONNECTED** | The plugin does not currently have working access. Check the message next to the status, enter any missing details, or reconnect the store. |

When the status is **CONNECTED**, the panel may also show how much time remains before the token expires. Expiration alone does not indicate a problem because the plugin renews access automatically. If InPost invalidates the authorization or the credentials are no longer available, the panel tells you to connect again.

![Connection status panel on the settings screen](../img/user-guide/02-01-connection-status.png)
*Fig. The panel shows the connection status and the buttons available for the account.*

### Test buttons

- **Test connection** checks whether the plugin can obtain an access token. It does not confirm by itself that the account has API access.
- **Test API** makes an authenticated, read-only request to the InPost API. The result confirms that the API responded and shows the number of top-level categories retrieved, or an error.

These are two different checks. Use **Test connection** if you suspect an authorization problem. Use **Test API** if authorization works but you want to check the store's access to InPost data.

### If a test fails

1. If **Test connection** returns an error, check **Client ID**, **Client Secret** (compare them with the application in the Merchant Portal), and the URLs for the active environment. Save your changes and click **Reconnect**.
2. If **Test connection** works but **Test API** does not, check the selected **Organization**, the **API URL**, and whether your InPost account has API access. Click **Reconnect**, then try **Test API** again.
3. Open **InPost -> Status** and the logs in **WooCommerce -> Status -> Logs**. If the message still does not point to the cause, share it with your store administrator or InPost account manager.

### Change the API environment

The **InPost sandbox** field selects a set of API URLs. Production URLs are used by default.

| Setting | API URL | Login URL | **Organization endpoint (optional)** |
|---|---|---|---|
| **InPost sandbox** disabled (default) | **API URL**: `https://api.inpost-group.com/inpsa` | **Authorization service URL**: `https://account.inpost-group.com/oauth2/authorize` | `https://api.inpost-group.com/organizations` |
| **InPost sandbox** enabled | **API URL — sandbox**: `https://stage-api.inpost-group.com/inpsa` | **Authorization service URL — sandbox**: `https://stage-account.inpost-group.com/oauth2/authorize` | `https://stage-api.inpost-group.com/organizations` |

1. In **InPost -> Settings -> Connection**, turn **InPost sandbox** on or off.
2. Check the pair of URLs in the row for the selected environment. If InPost gave you different URLs, enter them in the corresponding fields.
3. Leave **Organization endpoint (optional)** blank if InPost did not provide a separate URL. The plugin will derive it from the active **API URL**.
4. Click **Save settings** to save the environment and URLs.
5. Click **Reconnect** and complete authorization for the selected environment. Changing **InPost sandbox** does not refresh the token by itself.
6. Check **Organization**. If the list does not include an organization for this environment, click **Refresh organization list**, select the correct option, and click **Save settings**. Then run **Test API**.

**Test mode** is a separate setting. It does not replace **InPost sandbox** or change the API URLs.


### Reconnect or disconnect

- Click **Reconnect** to go through InPost authorization again. After you connect successfully, the plugin uses the new credentials. Mappings, offers, and orders saved in the store are not deleted.
- Click **Disconnect**, then confirm if prompted, to remove local access tokens. After disconnecting, the plugin cannot authenticate for syncs that require InPost until you connect the store again.

> **Important:** **Disconnect** removes tokens only on the store side. It does not revoke consent or authorization on the InPost side. Settings, mappings, offers, and orders remain in the store.


## 3. Settings

Open **InPost -> Settings**. Settings are grouped by purpose. The screenshots show a screen and the values saved in one store; they may differ from the defaults described in the tables.

### Connection

Enter the credentials generated in the Merchant Portal, select an organization, and choose which set of URLs to use here. Chapter 2 explains how to connect your store.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Client ID** | Identifies the store in the InPost access configuration. | Blank. Enter the value generated in the Merchant Portal. |
| **Client Secret** | The other part of the store's connection credentials. | Blank. Enter the secret generated in the Merchant Portal. It is not displayed again after you save it. |
| **InPost sandbox** | Selects the test URL set instead of the standard set. | Disabled. Enable it only if InPost gave you test credentials. |
| **API URL** | The address of the main InPost service, used when **InPost sandbox** is disabled. | Production URL set by default. Do not change it unless InPost advises you to. |
| **Authorization service URL** | The address of the service that opens the InPost sign-in and connection consent screens. | Production URL set by default. Leave it unchanged unless InPost advises you otherwise. |
| **API URL — sandbox** | The API address used when **InPost sandbox** is enabled. | Test URL set by default. Leave it unchanged unless InPost advises you otherwise. |
| **Authorization service URL — sandbox** | The InPost sign-in address used when **InPost sandbox** is enabled. | Test URL set by default. Leave it unchanged unless InPost advises you otherwise. |
| **Organization endpoint (optional)** | An optional address for retrieving the organization list. | Blank. Leave it blank so the plugin can derive it automatically. |
| **Organization** | Specifies which InPost organization your store uses. | None selected. Connect the store, select the correct organization, and save the setting. |
| **Offer language** | Sets the language of offer data sent to InPost. | **PL**. The API currently accepts only Polish, so the list may be locked. |
| **Test mode** | Enables a special mode for communicating with the InPost mock service. | Disabled. Enable it only at InPost's request. It does not replace **InPost sandbox**. |

![Connection fields on the settings screen](../img/user-guide/03-01-connection-settings.png)
*Fig. Fields in the Connection section. Sensitive values in the screenshot are blurred.*

### Offers

This section sets the default behavior for offers. Use the defaults if they fit your store's policies.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Automatic sync** | Marks an offer for resubmission after a product changes. The offer is submitted later in the background. | Enabled. Leave it enabled if you want offers to stay in sync with product changes. |
| **InPost catalogue hints** | When draft offers are created, fills empty fields (brand, model, manufacturer number, dimensions, attributes) from the InPost catalogue and maps an unmapped store category to the catalogue's category. | Enabled. |
| **Hints by name** | Lets the InPost catalogue be searched by product name when the product has no EAN. | Enabled. Disable it if hints should rely on the EAN only. |
| **Hint attributes by name** | Matches catalogue attributes by name when their ID does not match the offer's category. | Enabled. |
| **Hint cache lifetime (s)** | How long catalogue answers (including “not found”) are kept. 0 turns the cache off. | 86400 (24 h). |
| **Allow an offer without an EAN** | Lets you continue without an EAN when a brand and manufacturer number are provided. | Disabled. Leave it disabled if your products have EANs. By default, submission is blocked without an EAN. |
| **Alternative image base URL** | Provides a different base URL for images when InPost cannot access the store's image URLs over HTTPS. | Blank. Fill it in only if the image URLs need to be corrected. |
| **Check image availability** | Checks whether images are available before submitting an offer. | Disabled. Enable it if you want to check image links as well. |
| **Default shipping time (days)** | Sets the default shipping time sent with an offer. | 2 days. Change it if your store's standard shipping time is different. |
| **Default VAT rate** | Provides the default VAT rate when it cannot be determined from the product's tax settings. | 23%. Check that this value is right for your products and market. |
| **Default returns policy** | Adds default return policy text to new offers. | Blank. Enter your policy if you want to include it in offers. |
| **Default complaints policy** | Adds default complaint policy text to new offers. | Blank. Enter your policy if you want to include it in offers. |

![Default offer settings](../img/user-guide/03-02-offer-defaults.png)
*Fig. Fields in the Offers section. The selected options shown may differ from the defaults.*

### InPost prices

This section sets the price offers are sold for at InPost. With the defaults, the InPost price equals the product price in the store.

| Field | Purpose | Default |
|---|---|---|
| **Base price** | Which product price is the base: **Active price** (the sale price while a sale runs) or **Regular price** (without sales). A product without a regular price uses the active price. | **Active price** |
| **Price change (%)** | Price change in percent, e.g. `5` = 5% more expensive than in the store, `-5` = 5% cheaper. From -90 to 500; a decimal comma is accepted (`-2,5`). An invalid value is not saved. | 0 |
| **Rounding** | **To .99** gives the .99 of the zloty the price falls in (104.50 → 104.99) and lowers a whole amount by one grosz (110.00 → 109.99). **To whole zloty** rounds to whole zloty. | **No rounding** |

Example: product price 100.00 PLN, **Price change** 10, **Rounding** **To .99** → InPost price 109.99 PLN.

After you save a change, the plugin recalculates the prices of all offers with an automatic price: the first batch right away, the rest in the background. Only offers whose price changed are sent to InPost (by the **Submission of changed offers** job). Offers with a manual price do not change.

A sale scheduled in WooCommerce changes the offer price when it starts and ends, if **Base price** is **Active price**.

Integrations can change the automatic price with the `inpost_vh_offer_price` filter (e.g. a wholesale prices plugin).

![InPost prices section of the settings](../img/user-guide/03-08-inpost-prices.png)

### Product field mapping

This mapping specifies which store product field to use for each of the 12 offer fields. Configure attribute mappings assigned to categories separately on the **Attribute mapping** screen.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Name** | The product name used as the offer name. | **— use the value from WooCommerce —**. Leave this value if the product name is stored in WooCommerce. |
| **Description** | The product description used as the offer description. | **— use the value from WooCommerce —**. Choose another source if the correct description is stored elsewhere. |
| **Brand** | The product brand sent with the offer. | **— use the value from WooCommerce —**. Check the product page. If the brand is in an additional field, select that field. |
| **Model** | The product model sent with the offer. | **— use the value from WooCommerce —**. Choose a custom source if your store saves the model in another field. |
| **Super Model** | Additional information about the product model. | **— use the value from WooCommerce —**. Leave the default if the product data contains the correct value. |
| **SKU** | The store's product code. | **— use the value from WooCommerce —**. Leave the default if the product SKU is correct. |
| **EAN** | The product's EAN/GTIN code. | **— use the value from WooCommerce —**. Select the same field where your store saves the EAN/GTIN. |
| **Manufacturer number** | The manufacturer number sent with the offer. | **— use the value from WooCommerce —**. Select the field containing the manufacturer number if you use a nonstandard field. |
| **Width** | The product width. | **— use the value from WooCommerce —**. Check that the product dimensions are filled in. |
| **Height** | The product height. | **— use the value from WooCommerce —**. Check that the product dimensions are filled in. |
| **Length** | The product length. | **— use the value from WooCommerce —**. Check that the product dimensions are filled in. |
| **Weight** | The product weight. | **— use the value from WooCommerce —**. Check that the product weight is filled in. |

![Product field mapping](../img/user-guide/03-03-product-field-mapping.png)
*Fig. Choose a WooCommerce data source for each offer field.*

### Manufacturer and GPSR

The values in this section are defaults used when creating offers. Enter only information that actually applies to products in your store.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Manufacturer name** | The product manufacturer's name. | Blank. Enter the actual manufacturer if the same value applies to offers in your store. |
| **Street** | The street in the manufacturer's address. | Blank. Enter it as shown in the manufacturer's address. |
| **Building number** | The manufacturer's building number. | Blank. Enter it as shown in the manufacturer's address. |
| **Unit number** | The manufacturer's unit or suite number. | Blank. Enter it if it applies to the address. |
| **Postal code** | The manufacturer's postal code. | Blank. Enter it as shown in the manufacturer's address. |
| **City** | The manufacturer's city. | Blank. Enter it as shown in the manufacturer's address. |
| **Country code** | The manufacturer's two-letter country code. | **PL**. Change it if the manufacturer is in another country. |
| **Manufacturer email** | The manufacturer's email address. | Blank. Enter only the manufacturer's actual email address. |
| **Manufacturer phone** | The manufacturer's phone number in international format. | Blank. Enter the manufacturer's actual phone number. |
| **Manufacturer website** | The manufacturer's website. | Blank. Enter the manufacturer's actual website address. |
| **Safety information** | Product safety information. | Blank. Add information that applies to your products if it should be used by default. |
| **CE marking** / **Products have CE marking by default** | Marks products as CE marked by default. | Disabled. Enable it only if it applies to the products covered by this setting. |
| **GPSR exemption** / **Products don't require GPSR data by default** | Marks products as not requiring GPSR data. | Disabled. Applies to products placed on the market before December 13, 2024. |

![Manufacturer and GPSR settings](../img/user-guide/03-04-manufacturer-gpsr.png)
*Fig. Manufacturer information and GPSR settings. Contact values in the screenshot are blurred.*

### Orders

These fields control how the plugin creates a WooCommerce order after importing an order from InPost.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Customers** | Specifies whether to link the buyer to an existing account, create a new account, or use a guest order. | **Link an existing account, otherwise a guest order**. An existing account is linked by email address; otherwise, a guest order is created. |
| **Taxes** | Specifies how tax is recorded during import. | **No tax calculation (the marketplace amount takes precedence)**. Choose store rates only if they match the marketplace calculation. |
| **Stock levels** / **Reduce stock on order import** | Reduces product stock when an order is imported. | Enabled. Leave it enabled if you want stock levels updated after a marketplace sale. |


![Order settings](../img/user-guide/03-05-order-settings.png)
*Fig. Fields in the Orders section.*

### Schedules

You can enable or disable each job and set its frequency. Daily jobs run at the selected time, using the site time zone set in **Settings -> General**.

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Daily job start time** | Sets the time for jobs scheduled to run once a day. | 02:00. Use the site's time zone. |
| **Category and attribute sync** / **Enabled** | Enables category and attribute catalog synchronization. | Enabled. |
| **Category and attribute sync — frequency** | Sets how often categories and attributes are synchronized. | Once a day. |
| **Event sync** / **Enabled** | Enables retrieval of offer and order events. | Enabled. |
| **Event sync — frequency** | Sets how often events are retrieved. | Every 5 minutes. |
| **Order sync** / **Enabled** | Enables retrieval of orders from InPost. | Enabled. |
| **Order sync — frequency** | Sets how often orders are retrieved. | Every 10 minutes. |
| **Submission of changed offers** / **Enabled** | Enables submission of offer changes marked after a product changes. | Enabled. |
| **Submission of changed offers — frequency** | Sets how often offer changes are submitted. | Every 5 minutes. |
| **Command status checks** / **Enabled** | Enables checking the results of operations started in InPost. | Enabled. |
| **Command status checks — frequency** | Sets how often these results are checked. | Every 3 minutes. |
| **Refreshing the oldest offers** / **Enabled** | Enables refreshing the offers that have gone the longest without an update. | Enabled. |
| **Refreshing the oldest offers — frequency** | Sets how often offers are refreshed. | Every 5 minutes. |
| **Cleanup** / **Enabled** | Enables periodic cleanup of integration data. | Enabled. |
| **Cleanup — frequency** | Sets how often integration data is cleaned up. | Once a day. |
| **Offers per sending batch** | Sets the number of offers sent in one batch. | 100. Leave the default value. |
| **Changed offers per run** | Sets the number of changed offers handled in one run. | 50. Leave the default value. |
| **Categories expanded per batch** | Sets the number of categories expanded during one catalog retrieval. | 25. Leave the default value. |
| **Categories per attribute sync batch** | Sets the number of categories included when attributes are retrieved. | 50. Leave the default value. |
| **Events per page** | Sets the number of events retrieved per page. | 200. Leave the default value. |
| **Event pages per run** | Sets the number of event pages retrieved in one run. | 5. Leave the default value. |
| **Orders per page** | Sets the number of orders retrieved per page. | 30. Leave the default value. |
| **Order pages per run** | Sets the number of order pages retrieved in one run. | 10. Leave the default value. |

Available frequencies are every 3, 5, 10, 15, or 30 minutes; every hour; every 6 or 12 hours; or once a day. If background jobs are not running, ask your store administrator to check the site's schedule.

![Job schedules](../img/user-guide/03-06-schedules.png)
*Fig. Fields in the Schedules section. The frequencies shown may differ from the defaults.*

### Diagnostics

| Field | Purpose | Default / recommendation |
|---|---|---|
| **Extended logging** | Records additional information about InPost requests and responses. Warnings and errors are logged regardless of this setting. | Disabled. Enable it while diagnosing a problem and check the logs in **WooCommerce -> Status -> Logs**. |

![Diagnostic logging setting](../img/user-guide/03-07-diagnostics.png)
*Fig. The Extended logging field in the Diagnostics section. Its saved state may differ from the default.*


## 4. Category mapping

Every InPost offer must have an InPost category. Mapping links a product category in your store to an InPost leaf category, so the plugin can assign the product to the right place in the marketplace. You can link one InPost category to multiple store categories. A product belongs to that InPost category if it is assigned to at least one of the linked store categories.

### When you can start mapping

The InPost category catalog must be available first. If it has not been imported yet, the screen does not show the form or the mapping list. When the InPost connection is ready, you will see a message that the catalog has not been downloaded and the **Go to status and run a sync** button. If the catalog is empty and the connection is not configured or the API is not responding, you will see a message about the configuration or connection problem instead of the button. After import, the local catalog remains available for mapping, even if the API is temporarily not responding.

To start the first import or refresh the catalog:

1. Open **InPost -> Status**.
2. Click **Sync categories**. The first import may take several minutes. Check the progress on the status page.
3. After the categories are downloaded, the plugin automatically starts syncing attributes. The first sync downloads the attributes of all InPost categories and takes longer (up to tens of minutes); later syncs only refresh mapped categories. When it is ready, return to **InPost -> Category mapping**.

The category and attribute catalogs refresh automatically once a day by default. You can check the frequency and time in **InPost -> Settings -> Schedules**, next to **Category and attribute sync**. **Enabled** should be selected for the job. **Daily job start time** sets the start time for daily jobs.

### What the screen contains

Open **InPost -> Category mapping**. At the top, you will find the **New mapping** form, followed by the **Existing mappings** list. Its columns are **InPost category**, **Path**, **Store categories**, **Count**, and **Status**. **Count** shows the number of linked store categories; **Status** shows the status of the InPost category. You can search for an item using **Search**. The **Edit**, **Attributes**, and **Delete mappings** actions are available for each category.

![List of saved category mappings](../img/user-guide/04-01-category-mappings.png)
*Fig. The mapping list shows the InPost category path, store categories, and status.*

### Adding a mapping

1. In the **New mapping** form, click the **search for a leaf category…** field and enter at least two characters of an InPost category name.
2. Select a result with the correct full path. If several categories have the same name, the path helps you tell them apart. Search results show leaf categories, which have no subcategories. If you do not know the name, click **Browse tree**, expand the tree, and select a leaf category.
3. In **Store categories**, select one or more WooCommerce product categories. To select several, hold Ctrl and click each item. The product gets the indicated InPost category if it belongs to any of the selected store categories.
4. Click **Add mapping**.

After saving, you will see a result message and the mapping will appear in the list. The plugin will also request the attributes for this InPost category. It may take several minutes for the category to appear on the **Attribute mapping** screen.

![Mapping form with search results](../img/user-guide/04-02-category-search-results.png)
*Fig. Search results include the full paths to leaf categories.*

![InPost category tree](../img/user-guide/04-03-drzewo-kategorii-inpost.png)
*Fig. Click **Browse tree** to expand the tree and select a leaf category.*

> **Important:** You can map only InPost leaf categories. Do not select a parent category that has subcategories.

### Editing and deleting mappings

#### Changing a mapping

1. Find the InPost category in the **Existing mappings** list and click **Edit**.
2. Change the selection in **Store categories**. The list contains the currently saved selections.
3. Click **Save mapping**. The saved set of store categories will replace the previous set. A store category you deselect will no longer map to this InPost category.

If you want to assign these store categories to a different InPost category, first click **Delete mappings** for the existing mapping and confirm the deletion, then add the new mapping. Selecting a different InPost category in the editor does not remove the previous mapping.

You can link more than one store category to an InPost category.

#### Deleting a mapping

- To unlink one store category, click **Edit**, deselect it in **Store categories**, leave the other selections in place, and click **Save mapping**.
- To remove all mappings for an InPost category, click **Delete mappings** next to it and confirm in the browser dialog. The plugin deletes the links to the store categories. The InPost category itself remains in the catalog.

### How mapping affects products and offers

When a product belongs to a mapped store category, the plugin can assign the linked InPost category to its offer. If the product belongs to several mapped store categories, the most specific store category is used first. If several InPost categories are available for the product, you can choose the right one in the **InPost category** field on the offer form.

A product without a matching store category will not get an InPost category. An offer without an assigned category will fail validation and will not be published. If you have already created the offer, you will see a message about the missing mapping and a **Map categories** link next to **InPost category**. Add the mapping, then return to the offer.

> **Note:** Changing **InPost category** on the offer form applies only to that offer. It does not create or update a mapping for other products. To use this category again, add a mapping in **InPost -> Category mapping**.

> **Note:** Do not automatically map the default store category used for products without a category if you do not want to direct those products to one InPost category. It appears on the **Store categories** list like any other category, and the plugin does not exclude it from mapping.


## 5. Attribute mapping

InPost attributes are required or additional parameters for a specific marketplace category, such as material, color, or capacity. The plugin downloads the list from the InPost catalog. Mapping specifies which WooCommerce product field to use as the value for each attribute.

### Category list and missing mappings

Open **InPost -> Attribute mapping**. The table shows the **Category**, **Attributes**, **Required**, **Mapped**, and **Status** columns. Categories with the most unmapped required attributes appear first. A status with a number, such as **4 MISSING**, means that four required attributes are missing mappings; **COMPLETE** means that a source is specified for every required attribute in that category.

You can narrow the list using the **search categories…** field, or select **only with missing required attributes** and click **Filter**. Click a category name to open its mappings.

![Category list sorted by missing required attributes](../img/user-guide/05-01-attribute-category-list.png)
*Fig. Categories with the most missing required mappings appear first.*

> **Note:** **COMPLETE** confirms that a source is specified for every required attribute. It does not guarantee that every product has a value in that source. A missing product value can still block its offer.

If the list contains no categories with attributes, the page will show a synchronization notice. Syncing the category catalog automatically starts attribute synchronization. After you save a new category mapping, its attributes are downloaded separately; wait a few minutes and refresh **Attribute mapping**. If needed, click **Sync attributes** on **InPost -> Status**.

### Editing mappings

Each table in the category editor contains:

| Column | Meaning |
|---|---|
| **InPost attribute** | The name of the parameter that requires a value in this category. A description or information about allowed values may appear below the name. |
| **Type** | The data type InPost expects and the allowed number of values. |
| **Required** | **YES** means the attribute is required; `no` means it is optional. |
| **WooCommerce product field** | The source value in your store's product data. Select **— not mapped —** to remove the mapping. |

![Attribute editor for one InPost category](../img/user-guide/05-02-attribute-mapping-editor.png)
*Fig. The editor shows the category's required attributes and the product field used as the source for each value.*

The available sources in **WooCommerce product field** depend on your store's data:

| Field group | Available sources |
|---|---|
| **Product fields** | **Name**, **SKU**, **GTIN/EAN (WooCommerce field)**, **Description**, **Short description**, **Price**, **Weight**, **Length**, **Width**, **Height**, **Stock quantity**, **Slug**. |
| **Global attributes** | Global attributes created in WooCommerce and available as product attributes in this store, such as color or size. If a product has several values, the plugin can pass several values. |
| **Known custom fields** | **EAN (_ean)**, **GTIN (_gtin)**, **GTIN (Product GTIN plugin)**, **EAN (Barcodes plugin)**, **Bundle (_woosb_ids)**, **Manufacturer (_manufacturer)**, **Brand (_brand)**, **Manufacturer number (_mpn)**. |

Mapping reads the value from the product. You cannot set a fixed value here. If your store does not have a field that matches the attribute, leave **— not mapped —** and enter the value on the offer form. If the field exists but a specific product has no value in it, you can keep the mapping and fill in the missing value on the offer; validation will report the missing value. If an attribute accepts only one value but the product source contains several, the plugin passes the first one.

To save a mapping:

1. Open a category from the list and find the required attribute.
2. In that attribute's row, select the appropriate field under **WooCommerce product field**. Match the source to the attribute's meaning and the value type shown under **Type**.
3. Repeat for the other attributes that you can get from the product.
4. Click **Save mapping**. After saving, you will return to the editor for that category.

### Dictionary values

Some attributes have a list of allowed values. If InPost provides a dictionary, you will see a hint below the attribute name that starts with **Dictionary values:**, with sample entries and the number of options.

For a product value the plugin looks for a dictionary item in this order:

1. a mapping set manually on the values screen (below),
2. the dictionary label – ignoring capitalization, leading, trailing and double spaces, and then also Polish characters (`zolty` = `Żółty`),
3. the dictionary item ID.

A value without a match **is not sent** to InPost. Offer validation shows it with the attribute name: for a required attribute it is an error that blocks sending, for an optional one a warning. Dictionary items disabled by InPost are neither offered nor sent.

#### Mapping values to the dictionary

Next to a mapped dictionary attribute there is a **Map values to the dictionary** link with the number of matched values, e.g. **12/15 matched**. On the values screen:

- the list shows the values of the store field (global attribute terms, custom attribute or meta field values, up to 500) and values mapped earlier,
- the **Match** column shows the state: **automatic** (with the matched label), **set manually**, or **no match**,
- **Show unmatched only** keeps only values without a match,
- in the **InPost dictionary option** column choose a dictionary item; **— automatic —** removes a manual mapping,
- in the empty rows you can type other values, e.g. for product fields (name, SKU) that cannot be listed.

Click **Save value mapping**. The mapping applies to this InPost attribute in every category and is used the next time an offer is sent. Send offers that were rejected earlier again.

Example: the store names colours `granat` and `ecru`, while the InPost dictionary of the **Kolor** attribute has **Granatowy** and **Kremowy**. The labels differ, so both values show **no match** in the **Match** column. Choose **Granatowy** for `granat`, **Kremowy** for `ecru` and save. The counter next to the attribute changes, e.g. from **13/15 matched** to **15/15 matched**, and these colours reach InPost with the next offer submission.

#### Product values and values set on the offer

Attribute values taken from the product when the offer was created are updated after every product change. A value changed on the offer form is saved permanently and product changes do not overwrite it. Offers created before this plugin update keep their saved values as permanent.

### Copying a mapping from another category

If another category already has mappings, you will find the **Copy mapping from another category** section in the editor. It copies shared attributes: the same InPost attribute, or an attribute with the same name and type (InPost may define a separate attribute with the same name in each category). An attribute whose name appears more than once in the source category is not copied by name.

1. In the **Copy mapping from another category** section, select the source category from the list. The number of its mapped attributes appears next to its name.
2. Existing mappings in the category you are editing stay unchanged by default. Select **overwrite existing** only if you also want to replace shared mappings that already have a source.
3. Click **Copy**. Copying saves the shared mappings immediately, with no additional step. A message shows the number of items copied and skipped.

Selecting a source category does not transfer attributes that are not shared by both categories or values entered in individual offers.

### Effect on offers and validation

When you create an offer, the plugin gets values for mapped attributes from the product. During validation and submission, it uses product values for empty offer attributes; a value already entered in the offer takes precedence. Unmapped required attributes block submission. A mapped attribute also blocks submission if the product has no value for it.

If you do not have a suitable source in the product:

1. Open the offer for editing.
2. Go to **Category attributes**.
3. Enter a value in the required attribute field. If a list of allowed values appears, select an item from the list.
4. Click **Save** to save the change. Before submission, check the validation section above the form; if there are no blockers, you can click **Save and send to InPost**.


## 6. Listing products on InPost

### Prepare product data

Before listing a product, open **Products -> All Products** and click **Edit** next to it. Enter the data on the product page:

| Data | Where to enter it |
|---|---|
| SKU and EAN/GTIN | Under **Product data -> Inventory**. Enter the EAN in **GTIN, UPC, EAN, or ISBN**. If your store saves the code in a different field, select that field as the **EAN** source under **InPost -> Settings -> Product field mapping**. |
| Brand | Select a brand in the **Brands** field, if it appears on the product page. If the brand is saved in a different field, set that field as the source for **Brand** under **InPost -> Settings -> Product field mapping**. |
| Manufacturer number | Enter it in the product field used by your store and select that field for **Manufacturer number** under **InPost -> Settings -> Product field mapping**. If you do not have such a field, fill in **Manufacturer number** on the offer form. |
| Weight and dimensions | Under **Product data -> Shipping**, enter **Weight** and **Dimensions**. The units shown next to the fields come from your store settings. The plugin converts them to the units InPost requires. |

WooCommerce may show the GTIN/EAN code and brand in different places, depending on the fields and extensions you use. If you do not see **GTIN, UPC, EAN, or ISBN** or **Brands**, check where your store saves this data and select the right source in **Product field mapping**. Set required category attributes separately under **InPost -> Attribute mapping**.

![GTIN, UPC, EAN, or ISBN field on the product page](../img/user-guide/06-03-karta-produktu-gtin.png)
*Fig. Enter the EAN/GTIN code in the **Inventory** section of the product page.*

![Brands field on the product page](../img/user-guide/06-04-karta-produktu-marka.png)
*Fig. The **Brands** field lets you assign the product to a brand available in your store.*

![Weight and dimensions in the Shipping section of the product page](../img/user-guide/06-05-karta-produktu-wymiary.png)
*Fig. Enter the weight and dimensions using the units shown next to the fields in the **Shipping** section.*

### Listing one or more products

1. Open **Products -> All Products**.
2. Select the checkbox next to each product you want to prepare for listing. You can select one product or several.
3. Select **List on InPost** from **Bulk actions**, then click **Apply**.
4. On the **List products on InPost** screen, review the summary, category, status, and notes for each product. This screen is a preview only. No offer is created or sent at this stage.

![Product list with List on InPost selected](../img/user-guide/06-01-products-bulk-action.png)
*Fig. Selected products with the List on InPost action selected.*

### How to read the preview

| Status | What happens after you confirm |
|---|---|
| **Ready** | The preview found no issue with the product. A draft offer will be created, not a published offer. |
| **With warnings** | A draft offer may be created, but you need to fix the listed issues before submission. |
| **Blocked** | The product will be skipped. Read the notes and fix the cause before trying again. |

The preview shows a count of products in each status and a row with the product name, InPost category, and notes. Blocked products are not included in the button for creating offers. If all products are blocked, you will not see the create button.

![Product check results preview](../img/user-guide/06-02-listing-preview.png)
*Fig. The preview shows the result and the reason each product is blocked.*

> **Note:** This example shows only blocked products, so there is no create button. If at least one product has a **Ready** or **With warnings** status, a button to create draft offers will appear. The number on the button includes products with either of those statuses, but not **Blocked**.

If you want to continue, click **Create a draft offer for 1 product** or, for several products, **Create draft offers for N products**. The number on the button matches the products that can proceed. Confirmation creates draft offers, but does not send them to InPost.

After you confirm, the offers are prepared in the background in batches of 20 products. After a short wait, check **InPost -> Offers**. New items will appear in the list as drafts. A **Ready** preview does not mean the offer is ready for sale; it is only the result of a preliminary check.

When you select a product with variations, each published variation appears separately. If the product has no published variations, the preview explains why it cannot be listed. A product that already has an InPost offer will also be blocked.

You list a single product the same way: select only that product in the list and follow the steps above.

> **Note:** The preview checks a maximum of 300 products at a time. If you select more, the screen will indicate that it shows only the first part. List the remaining products in a separate batch.

### InPost category suggestion

For a product blocked because its category is not mapped, the **InPost category** column shows a **Suggest a category** button. Use it to check whether InPost recognizes the product.

1. In the row of the blocked product, click **Suggest a category**.
2. The plugin asks InPost about the product by its EAN, or by its name if the product has no EAN. The name search works when **Hints by name** is selected in **InPost -> Settings -> Offers**.
3. If InPost recognizes the product, you will see the name and path of the suggested InPost category, and sometimes the number of attribute values InPost knows (**+ N attribute values from InPost**).
4. Click **Map this category** to open the **InPost -> Category mapping** screen and map the store category. The suggestion itself does not map anything.

If InPost does not know the product, you will see **InPost does not know this product — no suggestions.** In that case, choose the category manually in **InPost -> Category mapping** (chapter 4).

### Filling from the InPost catalogue

The plugin can fill the category, fields and attributes of new offers with data from the InPost catalogue (by EAN or product name). This feature is described in Part III: [Filling offers from the InPost catalogue](#filling-offers-from-the-inpost-catalogue).

### Product requirements

The preview is preliminary and does not check every submission requirement. The validation panel on the offer form performs a more thorough check.

| Product data | Preview result | Requirement before submission |
|---|---|---|
| Store category | A missing InPost category mapping blocks the product. | Map the store category to an InPost category, or select a category available on the offer form. |
| Existing offer or product with variations | An existing offer blocks the product. A parent product with variations is replaced by its published variations. | List each variation as a separate offer. |
| EAN / GTIN | A missing or invalid code appears as a warning. | The code must have a valid check digit. A missing EAN blocks submission unless you enable **Allow an offer without an EAN** under **InPost -> Settings -> Offers** and provide the brand and manufacturer number. In that case, InPost may still reject the offer because the EAN is missing. |
| Price | A missing price or a price of zero appears as a warning. | The price must be greater than zero. |
| Stock | The preview does not check stock. | The value must be a number greater than or equal to zero. Zero stock means the offer is sold out. |
| Images | The absence of images appears as a warning. | At least one image must be available for InPost to download. The image URL should use HTTPS and be accessible from the internet. |
| Category attributes | Missing mappings for required attributes appear as a warning. | Fill in all required values. A missing required value blocks submission. |
| Dimensions and weight | Missing values appear as a warning. | They are optional but recommended. Some InPost categories may reject an offer without them. |

The offer form also requires a name, brand, and description before submission. A description shorter than 100 characters appears as a warning. If GPSR applies to the product, manufacturer details are required, including the manufacturer's name and at least one contact method, email or phone.


## 7. Editing an offer

### Open the offer form

1. Open **InPost -> Offers**.
2. Click **Edit** next to the offer you selected.
3. At the top, check the status, the InPost offer ID, and the name of the linked product.
4. Read the validation panel above the form. The panel also shows rejection reasons returned by InPost, in the **Blocks submission** group, prefixed with "InPost:".

![Top of the offer form and validation panel](../img/user-guide/07-01-offer-validation.png)
*Fig. The validation panel is above the form and offer status.*

### Form sections

| Section | What you can review or enter |
|---|---|
| **Offer settings** | Select **InPost category**, check the **Draft** field and **Do not send this offer automatically** option, and set **Shipping time (days)**. The categories in the list come from the mapping for the linked product's store category. |
| **Product data** | Check **Name**, **Brand**, **Model**, **Super Model**, **SKU**, **EAN**, **Manufacturer number**, **Description**, and **Dimensions**. Enter dimensions using **width (mm)**, **height (mm)**, **length (mm)**, and **weight (g)**. Initial values come from the store product. |
| **Category attributes** | Fill in the attributes required by the selected category. Values from mapped product fields are inserted automatically; you can fill in the others here. Required attributes are marked with an asterisk. |
| **After-sales policies** | Enter the **Returns** and **Complaints** policies. New offers may get default values from the settings. |
| **Manuals** | Add rows using **Add manual**. Each row contains **Title** and **URL**. **Delete** removes that row. Empty rows are skipped, and the order of the other rows is preserved. |
| **Manufacturer** | Enter manufacturer details: **Name**, **Street**, **Building number**, **Unit number**, **Postal code**, **City**, **Country code**, **Email**, **Phone**, and **Website**. |
| **GPSR** | Fill in **Safety information**, **Batch number**, and **CE marking** if they apply to the product. Select **Exempt from GPSR** only for a product that is exempt from this requirement. The form indicates that this applies to products placed on the market before 13.12.2024. |
| **Images** | Check the images from the product gallery. InPost downloads files from the provided URLs, so the images must be accessible from the internet over HTTPS. |

![Product data fields on the offer form](../img/user-guide/07-02-product-data.png)
*Fig. Product data, EAN code, description, and dimension units.*

![Manual fields on the offer form](../img/user-guide/07-03-manuals.png)
*Fig. The Manuals section with title and URL fields.*

Price, VAT rate, and stock are shown under **Product data**. Stock comes from the store product and is updated automatically.

In **InPost price** you choose the kind of price:

- **Automatic** – the product price with the % change and rounding from **Settings -> InPost prices**, updated after every product price change.
- **Manual (gross)** – an amount you type, e.g. `49.99`. It is sent as it is: store price changes and the price settings do not change it. To go back to the calculated price, select **Automatic** and save.

Below the field you see the current offer price and the store price. A changed price of an offer already listed at InPost is sent by the **Submission of changed offers** job; **Save and send to InPost** sends it right away. On the offers list a manual price has a **manual** label, and the store price is shown under the price when it differs.

### Change the InPost category

The **InPost category** list suggests categories that follow from the store category mapping. To move the offer to any other active InPost leaf category, click **Change category…**:

1. Type at least 2 characters of the category name and choose it from the results (the full path is shown).
2. Check the preview: attributes **kept** (the same attribute, or one with the same name and type in the new category), **removed** (the new category does not have them) and **new**; required new attributes without a value are listed separately.
3. Optionally select **Also apply to the other variations of this product** (moves the offers of all variations) and **Link the product's store category to the new InPost category** (adds the product's most specific store category to the new category's mapping).
4. Click **Save** or **Save and send to InPost**. Only then does the category change.

Values set on the offer move to the matching attributes of the new category, and values from the product are read according to the new category's mapping. Only the new category's attributes are sent to InPost. An offer already listed is sent again by the **Submission of changed offers** job. If the new category has no attributes fetched yet, the plugin fetches them from InPost for the preview.

The category cannot be changed while the offer is being created at InPost or is waiting for the InPost review. An offer rejected in the review (e.g. `CATEGORY_INCORRECT`) can change its category. Every change is written to the plugin log (offer, old and new category, user).

![Changing the InPost category with an attribute preview](../img/user-guide/07-04-zmiana-kategorii.png)

Example: a mug offer ended up in **Kawa mielona** (ground coffee). Click **Change category…**, type `kubki` and choose **Dom i ogród › Wyposażenie › Zastawa stołowa › Kubki**. The preview lists the coffee attributes that will be removed (e.g. **Stopień zmielenia**) and the new attributes of the mug category (e.g. **Pojemność**, **Materiał wykonania**). Tick **Link the product's store category to the new InPost category** if the other products of that store category are mugs too, fill in the required attributes and click **Save**.

### How to read validation

| Item | Meaning |
|---|---|
| **Blocks submission** | Contains errors that prevent submission. Correct the indicated fields and save the offer again. |
| **Warnings** | These are items to correct. Warnings alone do not block submission, but InPost may reject the offer or leave it unpublished. |
| **The offer passes pre-validation.** | The preliminary check found no errors or warnings. InPost may still return its own reason for rejection. |

Important rules before submission:

- **InPost category**, **Name**, **Brand**, and **Description** are required. A missing description blocks submission, and a description shorter than 100 characters displays a warning.
- **EAN** must be a valid GTIN with the correct check digit. Submission is blocked by default if there is no EAN. You can enable **Allow an offer without an EAN** under **InPost -> Settings -> Offers**. This option changes a missing EAN to a warning only if you provide the brand and manufacturer number. InPost may still reject the offer. An invalid check digit always blocks submission.
- The price must be greater than zero. Stock cannot be negative. Zero stock displays a warning and marks the offer as sold out.
- At least one image must be available to send. If no image can be downloaded, validation blocks submission. Problems with an individual image are a warning if another image can be sent.
- All required attributes for the selected category must have values. If an attribute is mapped but the product has no value in that field, fill it in on the product or enter a value on the offer form.
- Dimensions and weight are optional but recommended. If they are missing, a warning appears because some InPost categories may require them.
- If the product is not exempt from GPSR, enter the manufacturer's name and at least one contact method, **Email** or **Phone**. A missing part of the manufacturer's address is a warning. An invalid email address, phone number format, or country code blocks submission.
- Manuals are optional. If you add a row, fill in both fields: **Title** must be 5-255 characters and **URL** must be 9-2048 characters and start with http:// or https://. You can add up to 20 manuals. Empty rows are skipped.
- A missing **SKU** is a warning. The value helps match marketplace orders to store products.

### Save or save and send

1. Make changes in the relevant sections.
2. Click **Save** to save the data and refresh validation. This button does not send the offer to InPost. After saving, you will see a message that the offer was saved but not sent.
3. If the panel contains errors, correct them. You can save an offer with errors, but submission will be blocked.
4. When you want to send the offer, click **Save and send to InPost**. The form will save your changes, validate them again, and send the offer if there are no errors. Warnings do not block submission.
5. If **Draft** is selected, automatic sync skips the offer. Sending explicitly with **Save and send to InPost** or **Send** in the offers list removes the draft designation if validation allows submission.

### What you will see after submission

For a new offer, InPost processes the submission asynchronously. The form may first show the **Sent** or **Processing** status, followed by the final status after InPost checks the offer. Refresh **InPost -> Offers** if the status does not change right away. The **COMMAND: SUCCESS** badge describes the submission processing result; it is not the offer status.

The flow for a new offer is: **DRAFT** -> **SENT** -> **CREATED** -> **PUBLISHED**. After submission, InPost may process the command for a while. During this time, the offer may have a **Processing** status, and you will see **PENDING** in the **Command** column. The command status does not replace the offer status.

The offer status on the form may appear in uppercase, such as **PUBLISHED**. The offer list filter uses these status names:

| Status | Meaning |
|---|---|
| **Draft** | A draft offer, skipped by automatic sync. |
| **Sent** | The submission was sent and is waiting for a processing result. |
| **Processing** | InPost is processing the offer. |
| **Created** | The offer was created but is not published yet. |
| **Published**, **Active**, **Updated**, **Reopened** | The offer is published, active, updated, or reopened. |
| **Sold out**, **Closed**, **Expired** | The offer is not currently available for sale. |
| **Rejected**, **Validation error**, **Not created** | The offer was rejected, a validation error occurred, or the offer was not created. Check the validation panel and the reason under the status in the offers list. |

### Changes to a store product

Under **InPost -> Settings -> Offers -> Automatic sync**, check the **Mark offers for submission after a product change** option. When enabled, the plugin detects changes to the product's price, stock, tax rate, and images, then marks offers not designated as **Draft** for background sync. Price and stock are fetched from the product again, and current images are included when the offer is submitted. Draft offers are not sent automatically.

| Change | Where in WooCommerce | When the change is sent to InPost |
|---|---|---|
| Price | **Product data -> General -> Regular price** or **Sale price**. | After saving the change, if **Automatic sync** and **Mark offers for submission after a product change** are enabled. The **Submission of changed offers** job runs every 5 minutes by default. |
| Stock | **Product data -> Inventory**. Check stock management and the value or product status. | After saving the change. Submission takes place as part of **Submission of changed offers**, which runs every 5 minutes by default. |
| Tax details | **Product data -> General -> Tax status** and **Tax class**. | A saved change to the product's tax is included in automatic sync. Check the result after the next job run. |
| Images | **Product image** and **Product gallery**. | After saving the change, the offer is marked for submission and added to the **Submission of changed offers** queue. |
| Name, description, brand, EAN, manufacturer number, or category attribute | The relevant field on the offer form. | Changing the product alone does not trigger automatic submission of this data. Click **Edit**, update the offer data, and click **Save and send to InPost**. |

Automatic submission does not include offers designated as **Draft**. After enabling sync, also check that **Submission of changed offers** has **Enabled** selected under **InPost -> Settings -> Schedules**.

Automatic detection of product changes covers price, stock, tax rate, and images. Changing the product name or description does not by itself start automatic sync. Check these details on the offer form and save or submit the offer if you want to send the change to InPost.

### Removing or unpublishing a product

When a product or variation with an InPost offer is no longer available in the store, the plugin closes its offer at InPost so that it can no longer be bought. This happens when you:

- move the product or variation to the trash or delete it permanently,
- change it from **Published** to **Draft**, **Pending Review**, or **Private**,
- disable a variation (clear **Enabled**).

For a variable product this applies to the offers of all its variations. Deleting one variation closes only its own offer.

| Offer state | What the plugin does |
|---|---|
| Active or sold out at InPost | Sets the offer stock to 0, cancels any pending change submission, and closes the offer at InPost within a few minutes. A failed close is retried three times (after 1, 5, and 15 minutes) and then saved as the offer's API error. |
| Under InPost review or being created | Sets the stock to 0 and closes the offer as soon as InPost publishes it. |
| Never sent to InPost | Marks the offer as **Draft**. |
| Closed or expired | Only flags the offer. |

On **InPost -> Offers** these offers show a **product removed** label, and the **Product removed** view lists them all. Offers with this label are not sent to InPost, not even manually.

When you restore the product from the trash and publish it again, the label disappears and any pending close is cancelled. An offer closed in the meantime is not reopened automatically: check the product data and click **Reopen** on the offers list.


## 8. Offer list

### What this screen is for

On **InPost -> Offers**, you can check the status of offers linked to products in your store. You can find an offer, edit its details, send it to InPost, close it, reopen it, or refresh its status.

![Offer list with filters, search, and columns](../img/user-guide/08-01-lista-ofert.png)
*Fig. Offer list with filters, search, and current status.*

### Find an offer

1. In the menu, click **InPost**, then **Offers**.
2. Above the table, choose a view, such as **Draft**, **With validation errors**, **Processing**, **Not created**, or **To send**. Click **All** to return to the full list.
3. To narrow the list by status, select an item from **All statuses** and click **Filter**.
4. To find a specific product, enter the product name, SKU, EAN, or InPost offer ID in the search field, then click **Search offers**.
5. Click the **Product** heading, the first **Status** column, or **Sync** to sort the list. Click again to change the sort order. When no sort order is selected, the newest offers appear first.

The **With validation errors** view shows offers with data that prevents submission. **Processing** contains offers that are still being submitted. **Not created** shows failed creation attempts. **To send** contains offers marked for resynchronization.

### Read the columns

| Heading on screen | What you will see |
| --- | --- |
| **Product** | The product name and its InPost offer ID. Click the product name to open the offer form. |
| **SKU / EAN** | The product SKU and EAN. A missing EAN is highlighted in red. |
| **Status** - first column | The current InPost offer status or the last known local status. Values may appear in uppercase. For **Rejected**, **Validation error**, and **Not created**, the reason provided by InPost appears under the status. |
| **Validation** | The result of the data check. If there are errors, you will see the first reason preventing submission. |
| **Command** | The status of a submission or change command, such as pending, successful, or failed. |
| **Sending** | The most recent submission error, if one occurred. |
| **Price** | The gross price and currency submitted for the offer. |
| **Status** - second column | The number of units in stock. This column is labeled **Status** even though it shows stock levels. |
| **Sync** | When the offer was last synchronized. The **to send** label means changes are waiting to be submitted. |

### Understand offer statuses

A status describes the offer, not the order. If a value in the table appears in uppercase, compare it with the descriptions below.

| Status | What it means | What to do |
| --- | --- | --- |
| **Draft** (`DRAFT`) | A draft offer saved in your store. It is not submitted automatically. | Check the details. Click **Send** when the offer is ready, or click **Mark as ready** first. |
| **Sent** (`SENT`) | A submission was sent to InPost, but there is no final confirmation yet. | Wait for the result. If the status does not change for a long time, click **Refresh**. |
| **Processing** (`PENDING`) | InPost is still processing the command. | Wait and check the list again. Do not submit again while processing is still shown in **Command**. |
| **Created** (`CREATED`) | InPost created the offer, but it has not yet been confirmed as active for sale. | Wait for the next status or click **Refresh**. |
| **Published** (`PUBLISHED`) | The offer is published and can be sold. | No action is needed. Edit or close it if you want to stop selling it. |
| **Active** (`ACTIVE`) | The offer is active for sale. | No action is needed unless you want to edit or close it. |
| **Updated** (`UPDATED`) | InPost confirmed an update to the active offer. | If you just changed the offer, check its price and product details. |
| **Reopened** (`REOPENED`) | The offer was reopened and is active. | No action is needed. |
| **Sold out** (`SOLDOUT`, which may appear as `SOLD OUT` on screen) | InPost marks the offer as sold out when sales use up its stock in InPost. | Replenish the product stock in your store. An offer for a product without stock management returns to sale on its own. See "Sold-out offers" below for details. |
| **Closed** (`CLOSED`) | The offer was closed in InPost and is no longer for sale. | Click **Reopen** if you want to resume sales. |
| **Expired** (`EXPIRED`) | The offer expired and is no longer for sale. | Check whether you still want to offer it. Click **Reopen** to submit a request to reopen it. |
| **Rejected** (`REJECTED`) | InPost rejected the offer. | Read the reason under the status in the **Status** column or in the **Edit** form, correct the details, and click **Send**. |
| **Validation error** (`VALIDATION_FAILED`) | InPost reported an offer validation error. | Read the reason under the status, or open **Edit**, correct the specified details, and click **Send** again. |
| **Not created** (`ERROR_NOT_CREATED`) | The offer could not be created in InPost. | Check the reason under the status, **Validation**, and **Sending**. If you cannot find the reason, check the WooCommerce logs or contact your InPost account representative. Correct the details and click **Send**. |

#### Sold-out offers

InPost marks an offer as **Sold out** when sales use up the offer's stock in InPost. The offer returns to sale when the plugin sends a new stock level to InPost:

- Product with stock management (stock tracking enabled in **Product data -> Inventory**): increase the product stock in your store. The change is sent to InPost by **Submission of changed offers**.
- Product without stock management, with the **In stock** status: the plugin resends the offer on its own after every sell-out. The offer returns to sale after the next runs of **Event sync** and **Submission of changed offers**, every 5 minutes by default.

In both cases, **Mark offers for submission after a product change** (**Automatic sync**) and the **Submission of changed offers** job must be enabled. Offers designated as **Draft** are skipped.

An offer that was already sold out before the plugin update does not return on its own. Click **Send** for it once. Do not use **Reopen** to restore a sold-out offer. That action is for reopening closed or expired offers.

### Use actions for an offer

Hover over a product name to display its row actions.

![Actions available when hovering over an offer row](../img/user-guide/08-02-akcje-wiersza.png)
*Fig. Actions for a single offer, shown when you hover over its row.*

| Action | What it does |
| --- | --- |
| **Edit** | Opens the offer form. |
| **Send** | Resubmits the offer to InPost. Submission is blocked if the data has validation errors. |
| **Mark as ready** | Removes the local draft marker. It does not submit the offer. |
| **Mark as draft** | Marks the offer as a draft in the store only. It does not close an active InPost offer. |
| **Close** | Closes the offer in InPost, so it is no longer for sale. The offer remains on the list. |
| **Reopen** | Submits a request to reopen a closed or expired offer. |
| **Refresh** | Retrieves the current offer status from InPost. |
| **Delete** | Deletes the local offer record after you confirm **Delete this offer locally?**. It does not delete the offer from InPost. |

The **Close** and **Reopen** actions are available only when the status allows that change. You cannot delete an active offer locally until you close it.

#### When you can use Reopen

You can reopen an offer only when its status is **Closed**, **Expired**, or **Sold out**, and it has an InPost ID. Select one offer and use **Reopen** in its row actions, or select several offers and use the bulk **Reopen** action. The same conditions apply in both cases. The request is sent to InPost, and you can check the result after refreshing the status. The action also appears for a **Sold out** offer, but such an offer is restored by replenishing its stock (see "Sold-out offers").

> **Important:** **Delete** and **Delete locally** remove only the offer record from the store list. InPost does not provide permanent offer deletion. To stop sales, use **Close**, not local deletion.

### Perform an action on multiple offers

1. Select the checkboxes next to the offers you want to change.
2. Open the **Bulk actions** list and choose one action.
3. Click **Apply**.
4. Wait for the background job to finish. Return to the list or refresh it to see the result. If the operation is still queued, the screen will show information about pending jobs.

![List of bulk actions, with none selected](../img/user-guide/08-03-akcje-masowe.png)
*Fig. Available bulk actions. Do not select an action or click Apply if you do not want to run one.*

| Bulk action | What it does |
| --- | --- |
| **Send to InPost** | Submits the selected offers. Validation errors stop submission for the affected offer. |
| **Close** | Closes the selected offers in InPost. |
| **Reopen** | Submits a request to reopen the selected offers that can be reopened. |
| **Mark as ready** | Removes the local draft marker. It does not submit the offers. |
| **Mark as draft** | Marks the selected offers as drafts in the store. It does not stop their sales in InPost. |
| **Refresh from InPost** | Retrieves the current status of the selected offers from InPost. |
| **Delete locally** | Deletes the local records for the selected offers. It does not delete the offers from InPost. |
| **Edit attributes** | Opens the InPost attribute edit for the selected offers (up to 200), described in [Editing the attributes of many offers](#editing-the-attributes-of-many-offers). |

Actions that require a connection to InPost run in the background in smaller batches. Changing the draft status is a local action and happens immediately. If an offer is active, use **Close** before **Delete locally**.

### Edit attributes of many offers

The **Edit attributes** bulk action changes InPost attribute values in many offers at once (up to 200). It is described in Part III: [Editing the attributes of many offers](#editing-the-attributes-of-many-offers).

### Command status and automatic retries

The **Command** column shows the result of an asynchronous offer creation command. This is a separate status from the offer status.

| **Command** | What it means and what to do |
|---|---|
| **PENDING** | InPost is still processing the command. Wait for the next check. |
| **SUCCESS** | InPost confirmed that the command was completed. Check the offer status, which may still be **Created** instead of **Published**. |
| **FAILURE** | The offer could not be created. If the retry limit has not been reached, the plugin automatically retries creation up to three times after the first attempt. The command status is checked every 3 minutes by default, and a retry starts immediately when an error is detected. |

After all attempts have been used, the offer receives the **Not created** status. Check **Validation**, **Sending**, and the logs. If you cannot find a specific reason, contact your InPost account representative.

After a **Not created** status, correct the details and click **Send** to retry creation. Watch **Command**. If you see **FAILURE** again, check **Validation**, **Sending**, and the logs. If you cannot find a specific reason, contact your InPost account representative.

### Retry submission after an error

1. Check **Sending** and **Validation**. Open the offer using **Edit** to review its details and the reported error.
2. Correct the details that are preventing submission, and save the offer.
3. Click **Send** in the row, or select the offer and choose **Send to InPost**.
4. If **Command** still shows that processing is underway, wait for the result instead of submitting again. Temporary errors may be retried automatically. After a permanent error, correct its cause and submit again.

### Sync product changes

If an offer is linked to a product, product changes can be sent to InPost automatically. In **InPost -> Settings**, under **Offers**, leave **Automatic sync** and **Mark offers for submission after a product change** enabled. This option is enabled by default. Changed offers are submitted in the background. By default, the **Submission of changed offers** schedule runs every 5 minutes, so a change may take a little while to appear in InPost.

Offers marked as drafts are not submitted automatically. Mark them as ready and use **Send** when you want to publish them. If automatic sync is not working, check that **Submission of changed offers** is enabled under **Schedules** in **InPost -> Settings**.


## 9. Orders from InPost

### How orders reach your store

The plugin retrieves orders from InPost automatically. By default, scheduled synchronization runs every 10 minutes, and status changes are also checked as part of event synchronization every 5 minutes. When background jobs run without delays, an order usually appears within a few minutes. The actual time depends on how background jobs are running and the configured frequency.

Importing does not require any action in the admin panel. An administrator with server access can start it immediately using the WP-CLI command described in chapter 12.

An order with the **Awaiting payment** (`CREATED`) status is not created in WooCommerce yet. InPost accepts the order itself once it is paid and changes the status to **Accepted** (`ACCEPTED`); the plugin then creates the order in the store. InPost cancels an unpaid order after 12 hours (**Cancelled by InPost**, `REJECTED`). The plugin does not accept or refuse orders; it shows the status received from InPost. InPost sends the buyer's first name, last name, and email only after the order is paid and accepted.

### Check the orders list

1. In the admin panel, click **InPost -> Orders**.
2. Check the counters above the table. **All** includes retrieved orders, **Pending** includes orders that have not yet been created in WooCommerce, **Imported to WooCommerce** includes orders already created in the store, and **Import errors** shows failed import attempts.
3. To narrow the results, select a status from **All statuses** and click **Filter**. The list includes **Awaiting payment**, **Accepted**, **Refused by the seller**, **Cancelled by InPost**, and **Cancelled by the buyer**.
4. Enter the InPost ID, the buyer's first or last name, or their email in the search field, then click **Search orders**.
5. Review the order in the table.

| Column | What it shows |
| --- | --- |
| **InPost ID** | The InPost order ID. |
| **Status** | The current InPost order status: the status name with the InPost API code below it, for example **Cancelled by InPost** and `REJECTED`. For **Awaiting payment**, **Accepted**, and **Cancelled by InPost**, hover over the status to see a short description. |
| **Buyer** | The buyer's first and last name. |
| **Email** | The buyer's email. |
| **Items** | The number of items. |
| **Value** | The order value and currency. |
| **Created** | The date the order was placed in InPost. |

When InPost has not provided the buyer's details, an explanation replaces the **Buyer** and **Email** columns: **Buyer details appear once the order is paid.** for an order awaiting payment, and **InPost provides buyer details only after the order is paid and accepted.** for other orders. This is not a synchronization error.

![InPost orders list](../img/user-guide/09-01-zamowienia-inpost.png)
*Fig. The orders list with the status name and code. Buyer details in the screenshot are blurred.*


### Understand InPost order statuses

| Status in the list (InPost code) | What it means | What you will see in WooCommerce |
| --- | --- | --- |
| **Awaiting payment** (`CREATED`) | A new order that the buyer has not paid for yet. InPost accepts it automatically once paid and cancels it if unpaid after 12 hours. | The plugin does not create a WooCommerce order yet. Wait for payment and a status change in InPost. |
| **Accepted** (`ACCEPTED`) or **Paid** (`PAID`) | The order was paid and accepted by InPost. | The plugin imports the order as paid. |
| **Sent** (`SENT`), **Delivered** (`DELIVERED`), or **Completed** (`COMPLETED`) | InPost reports a later fulfillment or delivery status. | If the order has not been imported yet, it is created as **Completed**. If it already exists, the plugin updates its status to match the InPost status. |
| **Cancelled by InPost** (`REJECTED`) | The order was not paid within 12 hours, or InPost rejected it for technical reasons. | No new WooCommerce order is created. If the order was imported earlier, its status may change to **Cancelled**. |
| **Cancelled by the buyer** (`CANCELED`, `CANCELLED` in older records) | The buyer cancelled the order. | No new WooCommerce order is created. An order imported earlier may receive the **Cancelled** status. |
| **Refused by the seller** (`REFUSED`) | The order was refused by the seller. This status may appear in older records. | No new WooCommerce order is created. The status of an order imported earlier may change to **Cancelled**. |
| **Refunded** (`REFUNDED`) | InPost recorded a payment refund. | The status of an order imported earlier changes to **Refunded**. This status by itself does not create a new order. |

### Find an imported order

1. In the WordPress menu, click **WooCommerce -> Orders**.
2. Open an order with a status that matches the InPost list. An order paid and accepted by InPost usually has the **Processing** status.
3. In **Order notes**, find a private note that starts with "Imported from InPost". It contains the InPost order ID and status, and confirms payment in the marketplace.
4. Check the items. The product name includes the InPost offer ID in the format "(InPost offer: ID)". In the payment details, you will see the **InPost Von Halsky** method and the transaction ID.

![Items and private notes in an imported order](../img/user-guide/09-02-zamowienie-woo-pozycje-notatki.png)
*Fig. An item with an InPost offer ID and private notes in the WooCommerce order panel.*

The plugin saves the InPost ID and status in the order data. On screen, the easiest way to identify an InPost order is by its private note, payment details, and item names. **Order attribution** may show **Unknown**; do not use this field as the only way to identify an InPost order.

The **InPost Von Halsky** method also appears in **WooCommerce -> Settings -> Payments**. It is a technical method the plugin uses to mark orders paid in InPost. It is never offered to buyers at checkout, so you do not need to enable or configure it. When you edit the payment details of an imported order, the **Payment method** list may show **Other**. Saving the order does not change its payment method.

Every WooCommerce status change caused by an InPost event also appears as a private status note on the order. For the full list of events, check **InPost -> Events** on the **Orders** tab. You can filter events and open the related order. The plugin does not show the full event history in a separate section of an individual WooCommerce order.

### Check the invoice details

Below the order's billing address (**Billing**), the plugin shows an **Invoice (InPost)** line: **no** when the buyer did not ask for an invoice, **yes, company** for a company invoice, or **yes, personal** for an invoice in the buyer's name. A company invoice also shows the **Tax ID**, and the company name is in the **Company** field of the billing address. The buyer's details are in the billing address even when they did not ask for an invoice.

### Check the delivery method and pickup point

Open the order in **WooCommerce -> Orders** and check the shipping item in the order items section. Its name depends on the delivery type provided by InPost:

| Delivery type | WooCommerce line item name |
|---|---|
| **APM** | **InPost Parcel Locker**. If InPost provided a pickup point code, it appears in parentheses after the name. |
| **COURIER** | **InPost Kurier**. |
| Other type | **InPost — delivery**. |

The shipping amount is recorded as a shipping line item and in the order total. The pickup point code provided by InPost is saved in the order.

For a parcel locker delivery (**APM**), the order's **Shipping** section contains the recipient's name, their phone number if InPost provided it, and the address line `Paczkomat InPost <code>`, for example `Paczkomat InPost KRA010`. The locker's street, postcode, and city appear only when InPost sends the locker address. The buyer's home address or invoice details stay in the **Billing** section. Orders imported before the plugin update keep their previous shipping address.

![Delivery line item in an imported order](../img/user-guide/09-03-zamowienie-metoda-dostawy.png)
*Fig. InPost delivery line item and its amount in a WooCommerce order.*

#### ShipX and marketplace orders

The plugin imports marketplace orders with the delivery type and pickup point code. Prepare shipments for these orders using your usual shipping process, for example, in the InPost ShipX plugin, using the pickup point code shown next to the shipping item and in the shipping address.

### WooCommerce order status

| InPost status | WooCommerce status after import or update |
| --- | --- |
| **Awaiting payment** (`CREATED`) | No order is created. |
| **Accepted** (`ACCEPTED`) or **Paid** (`PAID`) | **Processing**. |
| **Sent**, **Delivered**, or **Completed** (`SENT`, `DELIVERED`, `COMPLETED`) | **Completed**. |
| **Cancelled by InPost**, **Cancelled by the buyer**, or **Refused by the seller** (`REJECTED`, `CANCELED`, `CANCELLED`, `REFUSED`) | **Cancelled** for an order that has already been imported. A cancelled or refused order is not imported for the first time. |
| **Refunded** (`REFUNDED`) | **Refunded** for an order imported earlier. |


### What happens to stock levels

By default, the enabled **Reduce stock on order import** option reduces the stock of matched products by the quantity in the order during import. Find it under **Stock levels** in **InPost -> Settings**, in the **Orders** section.

If you disable this option, an order imported from InPost does not change stock at all: not on import, and not on later status changes, order edits and saves, cancellation, or refund. The setting in force at import time decides, so changing the option later does not affect orders that are already imported.

With the option disabled, store stock does not drop after a sale in InPost. If InPost marks an offer for a product with stock management as **Sold out**, the offer returns to sale only after you change the product stock in your store.


After import, check the items, notes, and order status, then handle shipping using your usual WooCommerce and InPost process. The plugin creates the order and reflects the status it receives from InPost.


## 10. WooCommerce emails for InPost orders

Buyers receive purchase information from InPost. By blocking emails, you can prevent your store from sending them a second, similar message. This setting applies only to orders imported from the marketplace. Regular store orders remain unchanged and continue to follow the standard WooCommerce settings.

### Choose which emails to block

1. Open **InPost -> Settings** and go to **Transactional emails**.
2. Under **Email blocking**, leave **Block selected emails for InPost orders** enabled.
3. Under **Blocked emails**, review the list and choose which messages should not be sent for marketplace orders.
4. Under **Logging**, leave **Log every blocked email** enabled if you want to record information about blocked messages.
5. Click **Save settings**.

Email blocking is enabled by default, and the following emails to buyers are selected:

| Email shown on screen | What it means |
|---|---|
| **Order on-hold (customer_on_hold_order)** | Notice that the order is on hold. |
| **Processing order (customer_processing_order)** | Confirmation that the order is being processed. |
| **Completed order (customer_completed_order)** | Notice that the order is complete. |
| **Refunded order (customer_refunded_order)** | Notice about a refund. |
| **Order details (customer_invoice)** | Message with order details. |
| **Customer note (customer_note)** | Message attached to a note for the buyer. |

The list may also include other WooCommerce emails or emails from installed extensions. In addition to standard buyer emails, you can also choose to block administrative emails, such as **New order (new_order)**, **Cancelled order (cancelled_order)**, and **Failed order (failed_order)**. These are not blocked by default, so the store continues to receive sales information.

Emails related to account creation and password resets are not available for blocking. They concern account access, not order confirmations.

![Transactional email settings](../img/user-guide/10-01-transactional-emails.png)
*Fig. List of blocked emails. The selections in the screenshot show the current store settings, not the defaults.*

### Logs for blocked emails

To view entries for blocked emails:

1. Under **Transactional emails**, enable **Log every blocked email**.
2. Under **Diagnostics**, also enable **Extended logging**.
3. Click **Save settings**.
4. Open **WooCommerce -> Status -> Logs** and select the **inpost-vonhalsky** source.

An entry appears when an email from the selected list is blocked for an InPost order. **Log every blocked email** alone is not enough: when **Extended logging** is disabled, informational entries are not recorded. **Extended logging** also adds details about communication with InPost, so turn it off after troubleshooting if you do not need that information.

### What buyers and your store will see

- For an InPost order, the buyer receives information from the marketplace. The store will not send the selected duplicate WooCommerce emails.
- Any email you do not select under **Blocked emails** continues to work as before for InPost orders.
- Administrative notifications remain enabled by default. If you select them in the list, they will also be blocked for InPost orders.
- Regular orders placed in your store are not affected by this blocking.


## 11. Integration status and diagnostics

### InPost -> Status screen

Open **InPost -> Status** to check whether the integration is ready to use, which checks need attention, and whether syncs and background jobs are progressing.

![Integration status screen](../img/user-guide/11-01-status-integracji.png)
*Fig. Status screen with a summary, check results, and sync history.*

At the top, you will see a summary:

| Result | What it means |
|---|---|
| **OK** | The checks found no errors or warnings. |
| **WARNING** | The integration is working, but one or more checks need attention. |
| **ERROR** | The integration is not ready. Fix the errors listed in the table first. |

Below that is a table of checks. Each row shows the area being checked, its status, and a result or tip. Some rows appear only when they apply to your store, such as the API connectivity check after you click **Check API connectivity**.

#### Environment and configuration checks

| Check | Status and symptom | What to do |
|---|---|---|
| **Plugin version** | **OK**. The row shows the version and release ID. | If the version differs from the one provided by your store contact, contact the person who provided the plugin. |
| **PHP version** | **ERROR** if PHP is older than 8.1. | Ask your hosting administrator to update PHP to version 8.1 or later. |
| **WooCommerce** | **ERROR** if WooCommerce is not active. | Activate WooCommerce or ask your store administrator to check its installation. |
| **Order storage (HPOS)** | **OK**. The row shows whether your store uses HPOS or the supported posts tables. Both results are valid. | You do not need to change how orders are stored. |
| **InPost SDK** | **ERROR** if the plugin installation is missing required components. | Ask the plugin provider to check the installation package or reinstall the plugin. |
| **Database tables** | **ERROR** means required tables are missing. **WARNING** means a migration is needed. | Update the plugin according to the installation instructions. If the message remains, ask your store administrator or the plugin provider to repair the installation. Do not change the database yourself. |
| **Secret encryption** | **ERROR** if the saved secret cannot be read. | In **InPost -> Settings**, enter **Client Secret** again, save the settings, and reconnect the store. If WordPress security settings were changed recently, ask your administrator to check that change. |
| **Image URLs** | **WARNING** if your store URLs do not use HTTPS and no alternative image URL is set. | Enable HTTPS for your store. If image URLs need separate configuration, fill in **Alternative image base URL** in **InPost -> Settings**. |
| **API environment** | **WARNING** indicates that your store is using the InPost test environment. Offers and orders from this environment do not go to production. | If your store should handle real transactions, check **InPost sandbox** in **InPost -> Settings**. |
| **Credentials** | **ERROR** if **Client ID** or **Client Secret** is missing. | Enter the credentials generated in the Merchant Portal in **InPost -> Settings**. Do not share them in a support request or screenshot. |
| **OAuth2 authorization** | **ERROR** if the store does not have an active connection to InPost. | Open **InPost -> Settings** and select **Reconnect** or **Connect to InPost**, depending on which button appears on the screen. |
| **Organization** | **ERROR** if no organization is selected. **WARNING** means the integration is disabled or the account does not have access to the selected organization. | In the **Connection** section, select the correct **Organization**. If the account has lost access, restore its permissions in InPost, use **Refresh organization list**, or select an organization the account can access. |
| **API connectivity** | This row appears after you use **Check API connectivity**. **ERROR** means there was no response. **OK** means the API is responding. | Open the WooCommerce logs and check that the connection to InPost and your store's network are working correctly. If the error keeps occurring, ask your store administrator to check the connection. |
| **Test mode** | **WARNING** means test communication mode is enabled. | Before handling real orders, turn off **Test mode** in **InPost -> Settings**, unless InPost has advised otherwise. |

#### Catalog and mapping checks

| Check | Status and symptom | What to do |
|---|---|---|
| **InPost categories** | **WARNING** **catalog not imported yet** means the category catalog has not been downloaded yet. | Click **Sync categories**. Wait for the sync to finish, then check its result. |
| **Category tree consistency** | **WARNING** means some categories do not have a recognized parent yet. This usually clears after the next sync. | Run **Sync categories** again. If the warning remains, check the WooCommerce logs or contact the plugin provider. |
| **InPost attributes** | **WARNING** **attributes not imported yet** means category attributes have not been downloaded yet. | Click **Sync attributes** and wait for the sync to finish. |
| **Store category mapping** | **WARNING** **no mappings — offer publication will be blocked** means no store category is linked to an InPost category. | Open **InPost -> Category mapping** and link your store categories to the relevant InPost leaf categories. |

#### Background job checks

| Check | Status and symptom | What to do |
|---|---|---|
| **Action Scheduler** | **ERROR** means the background job system is unavailable. Syncs and automatic updates will not work. | Ask your store administrator to restore WooCommerce and background jobs. |
| **Job queue** | **WARNING** means the queue contains failed jobs. The row also shows the number of pending jobs. | Open **WooCommerce -> Status -> Scheduled Actions**, select **Failed**, and check entries in the `inpost-vonhalsky` group. Also look for the cause in the WooCommerce logs. |
| **Cron** | This row appears when regular WP-Cron is disabled. **OK** means the system cron runs jobs. **WARNING** means jobs have been waiting for more than 10 minutes. | Ask your hosting administrator to run system jobs regularly, preferably every minute. If you do not have server access, send the administrator the warning text. |
| **Category sync** | **WARNING** **not run yet** means there has not been a successful run. **OK** means the sync is in progress or has completed successfully. | If the sync has not been started, click **Sync categories**. If it is in progress, wait and check its result in the history. |
| **Attribute sync** | **WARNING** **not run yet** means there has not been a successful run. **OK** means the sync is in progress or has completed successfully. | If the sync has not been started, click **Sync attributes**. If it is in progress, wait and check its result in the history. |

#### Buttons and sync history

On the Status screen, you can start a sync or check connectivity. These buttons do not change your store configuration, but syncs download data from InPost and save it in your store.

| Button | What it does and what you will see |
|---|---|
| **Sync categories** | Starts downloading InPost categories. After you start it, you will see **Category sync started. Progress will appear below — the first import may take a few minutes.** Progress and the result will appear on the Status screen. |
| **Cancel category sync** | Stops subsequent category batches. The current batch will finish. This button appears while a sync is in progress. |
| **Sync attributes** | Starts downloading category attributes. You will see **Attribute sync started. This is the longest-running job — one request per leaf category.** |
| **Cancel attribute sync** | Stops subsequent attribute batches after the current batch finishes. |
| **Check API connectivity** | Sends an additional request to the InPost API. The result appears in the **API connectivity** check as **API is responding** or **no response — check the WooCommerce logs**. |
| **Refresh without querying the API** | Refreshes the screen without sending a request to InPost. This button appears after you check connectivity. |

Below the checks table, the **Recent syncs** section shows up to the 12 most recent runs. Check these columns:

| Column | What it shows |
|---|---|
| **Type** | The type of sync, such as categories or attributes. |
| **Status** | **RUNNING** means a run is in progress, **COMPLETED** means it finished, **FAILED** means it failed, and **CANCELLED** means it was canceled. |
| **Phase** | The current stage of the run. |
| **Processed** | The number of items processed. |
| **Errors** | The number of errors recorded for the run. |
| **Start** and **Time** | The start time and duration, if the run has finished. |
| **Message** | The final message or error information. |

Below the history, you will see the number of pending, in-progress, and failed jobs. If there is no history, the screen shows **No recorded runs.**

### InPost -> Events screen

Open **InPost -> Events** to review offer and order events received from InPost. Events show the type of change that was recorded and when it occurred.

![InPost offer events screen](../img/user-guide/11-02-events-filters-and-table.png)
*Fig. Event list with a type and date filter and links to offers.*

1. Select the **Offers** or **Orders** tab. The number next to each tab shows how many events of that type have been recorded.
2. Select an event type in the **All types** field. The list contains types already recorded for the selected tab.
3. Optionally set **From date** and **To date**, then click **Filter**.
4. Click the **Occurred** or **Recorded** heading to change the sort order.
5. In an event row, check the type and the link to the related offer or order. Open **View offer** or the order number to go to the local record.

| Column | What it shows |
|---|---|
| **Event type** | The event type sent by InPost, such as an offer change or rejection. The available types depend on the recorded events. |
| **Offer** or **Order** | The related record in your store. If the order has not been imported, you will see **not imported yet**. If there is no local offer, you will see **no local offer**. |
| **Occurred** | The time provided by InPost. If no time was provided, you will see **unknown**. |
| **Recorded** | The time the event was recorded in your store. |

To check an offer change, select **Offers**, filter by event type, and then open the related offer. For **VALIDATION_FAILED**, check the offer validation messages. For an order, select **Orders** and open its order number if it has already been imported.

> **Note:** The event list shows the type, ID, and time, but not the full event data or the specific reason for a rejection. If the type alone does not explain the change, check the messages on the offer or order page and the WooCommerce logs.

### WooCommerce logs

Open **WooCommerce -> Status -> Logs**. The plugin's log source is `inpost-vonhalsky`.

![WooCommerce logs for the InPost integration](../img/user-guide/11-03-woocommerce-log-source.png)
*Fig. Log list with the `inpost-vonhalsky` source selected.*

![Open log file with entry contents hidden](../img/user-guide/11-05-log-viewer-redacted.png)
*Fig. The entries in the open log file are blurred in the screenshot.*

1. In the **Filter by log source** field, select `inpost-vonhalsky`.
2. Click **Filter**.
3. Click the source name in a row to open the log file. Additional files with this name may have a part number or date suffix.
4. Check the entry time and its level. **warning** and **error** entries are always recorded. **info** and **debug** entries appear only when extended logging is enabled.

If needed, open **InPost -> Settings**, go to the **Diagnostics** section, and select **Log the content of API requests and responses** under the **Extended logging** heading. This setting adds details about communication with InPost and increases the number of log entries. Turn it off after troubleshooting if you no longer need it.

If you want to log when emails for InPost orders are blocked, also enable **Log every blocked email** in the **Transactional emails** section. This entry appears only when **Log the content of API requests and responses** under **Extended logging** is also enabled.

### WordPress Site Health tool

Open **Tools -> Site Health**. InPost tests appear with the other site tests and show the same checks as the Status screen. Site Health does not send an additional request to the InPost API.

If a test has a critical or recommended status, open its details. The **Open the InPost integration status** link takes you to **InPost -> Status**, where you can read the full check and sync history.

### Background jobs

Open **WooCommerce -> Status -> Scheduled Actions**. The plugin stores its jobs in the `inpost-vonhalsky` group.

![Pending jobs with the integration group visible](../img/user-guide/11-04-scheduled-actions-group-column.png)
*Fig. Pending jobs. The **Group** column identifies plugin jobs.*

1. Select the **Pending** tab to see pending jobs, or **Failed** to review failed jobs.
2. Check the **Group** column. Plugin jobs have the value `inpost-vonhalsky`. Click the **Group** heading to sort the list by group.
3. Compare **Status**, **Recurrence**, and **Scheduled Date**. Many long-pending or failed jobs may indicate a problem with the job queue runner.

There is no separate group filter in this view. Sort the **Group** column to find plugin jobs more easily. Do not delete or run jobs manually if you do not know what they do.

WP-Cron or a configured system schedule must run the queue regularly. If **InPost -> Status** shows a warning for the **Cron** check, ask your hosting administrator to run system jobs regularly, preferably every minute. See chapter 12 for administrator commands.


## 12. WP-CLI commands

This chapter is for an administrator who has access to the store server and uses WP-CLI. Run commands from the server account used to manage the correct WordPress installation. Some operations may take a long time to download data and run background jobs.

> **Important:** Examples with `--dry-run` do not send offers or import orders. Commands without this parameter may change store data or send offers to InPost. In particular, do not run offer submissions or order syncs without reading the descriptions below.

### `status`

Shows integration checks, connection settings, catalog details, and jobs. Without an additional option, it checks the saved configuration. `--probe` sends an additional, real request to the InPost API. `--verbose` adds details about event cursors, recent syncs, and the job queue.

**Syntax and options:**

```text
wp inpost-vh status [--probe] [--verbose] [--format=<format>]
```

| Option | What it does and accepted values |
|---|---|
| `--probe` | Sends an additional request to the API. |
| `--verbose` | Adds event cursors, recent runs, and the number of jobs. |
| `--format=<format>` | Output format: `table`, `json`, `csv`, or `yaml`. The default is `table`. |

Example:

```bash
wp inpost-vh status --verbose --format=json
```

### `sync-categories`

Downloads the InPost category tree. After it finishes, it tracks the automatically started attribute sync. Without `--restart`, it continues an existing run.

**Syntax and options:**

```text
wp inpost-vh sync-categories [--restart] [--language=<language>]
```

| Option | What it does and accepted values |
|---|---|
| `--restart` | Cancels the current category run and starts a new one. |
| `--language=<language>` | Sets the language for the new run. If omitted, the API language saved in the settings is used. |

Example:

```bash
wp inpost-vh sync-categories --restart
```

### `sync-attributes`

Downloads InPost attributes and dictionaries. Without `--restart`, it continues an existing run. If there is no progress for 20 consecutive iterations, the command exits with an error instead of running indefinitely.

**Syntax and options:**

```text
wp inpost-vh sync-attributes [--restart] [--language=<language>]
```

| Option | What it does and accepted values |
|---|---|
| `--restart` | Cancels the current attribute run and starts a new one. |
| `--language=<language>` | Sets the language for the new run. If omitted, the API language saved in the settings is used. |

Example:

```bash
wp inpost-vh sync-attributes --language=pl
```

### `sync-events`

Downloads offer or order events to update the local event list. By default, it processes both streams.

**Syntax and options:**

```text
wp inpost-vh sync-events [--stream=<stream>]
```

| Option | What it does and accepted values |
|---|---|
| `--stream=<stream>` | The exact value must be `offer`, `order`, or `both`. The default is `both`. Any other value causes an error. |

Example:

```bash
wp inpost-vh sync-events --stream=order
```

### `sync-orders`

Downloads and imports marketplace orders. Its only option is `--dry-run`. Do not provide any other options or arguments.

**Syntax and option:**

```text
wp inpost-vh sync-orders [--dry-run]
```

| Option | What it does |
|---|---|
| `--dry-run` | Downloads data for preview, but does not save or import orders. |

Example without changing the store:

```bash
wp inpost-vh sync-orders --dry-run
```

### `sync-organizations`

Refreshes the list of organizations available to the InPost connection and reports how many organizations were found. It does not accept options or arguments.

**Syntax:**

```text
wp inpost-vh sync-organizations
```

Example:

```bash
wp inpost-vh sync-organizations
```

### `send-offer`

Sends one offer. Select either a local offer ID or a WooCommerce product ID. `--product` selects the latest offer for that product. `--dry-run` checks validation and shows issues without sending anything. Provide exactly one selector.

**Syntax and options:**

```text
wp inpost-vh send-offer <offer_id> [--dry-run]
wp inpost-vh send-offer --product=<product_id> [--dry-run]
```

| Argument or option | What it does |
|---|---|
| `<offer_id>` | The local ID of one offer. Do not combine it with `--product`. |
| `--product=<product_id>` | Selects the latest offer for a WooCommerce product. Do not combine it with `<offer_id>`. |
| `--dry-run` | Validates the offer without sending it. |

Example without sending:

```bash
wp inpost-vh send-offer 123 --dry-run
```

### `send-offers`

Sends multiple offers or only previews their validation. You must provide at least one selector. `--dry-run` does not send offers. Actual submission requires confirmation; `--yes` skips the confirmation prompt.

**Syntax and options:**

```text
wp inpost-vh send-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all) [--dry-run] [--yes]
```

| Option | What it does and accepted values |
|---|---|
| `--ids=<ids>` | A comma-separated list of local offer IDs, such as `12,13,14`. |
| `--category=<inpost_category_id>` | Limits the selection to offers assigned to the InPost category with the specified ID. |
| `--status=<status>` | Filters by offer status, such as `DRAFT`, `SENT`, or `CLOSED`. `DRAFT` means the offer is ready but has not been sent. |
| `--all` | Selects all offers that are not local draft offers. You can narrow the selection further with another filter. |
| `--dry-run` | Checks matching offers and shows validation issues without sending anything. |
| `--yes` | Skips confirmation for actual submissions. Do not combine with `--dry-run` if you want to send offers. |

If any offer is not sent, the command exits with a nonzero code. Example without sending:

```bash
wp inpost-vh send-offers --status=DRAFT --dry-run
```

### `refresh-offer`

Downloads the current state of one offer from InPost and updates its local state in the store. There is no `--dry-run` option.

**Syntax:**

```text
wp inpost-vh refresh-offer <offer_id>
```

Example:

```bash
wp inpost-vh refresh-offer 123
```

### `refresh-offers`

Downloads the current state of multiple offers. You must provide at least one selector. There is no `--dry-run` option. Failed refreshes cause the command to exit with a nonzero code.

**Syntax and options:**

```text
wp inpost-vh refresh-offers (--ids=<ids>|--category=<inpost_category_id>|--status=<status>|--all)
```

| Option | What it does and accepted values |
|---|---|
| `--ids=<ids>` | A comma-separated list of local offer IDs. |
| `--category=<inpost_category_id>` | Limits the selection to offers assigned to the InPost category with the specified ID. |
| `--status=<status>` | Filters by offer status, such as `SENT` or `CLOSED`. `DRAFT` may select ready offers that have not been sent yet. |
| `--all` | Selects all offers that are not local draft offers. |

Example:

```bash
wp inpost-vh refresh-offers --status=SENT
```

### Exit codes

| Code | Meaning |
|---|---|
| `0` | The command completed successfully. A warning in the output does not always mean an error. |
| Nonzero | The command found an error, such as an invalid option, missing required configuration, a validation error, a failed sync, or an API problem. |

For `status`, a **WARNING** result by itself does not cause a nonzero code. An **ERROR** result does. `send-offers` returns a nonzero code if it fails to send at least one selected offer.


## 13. Troubleshooting

Each entry describes a symptom, a possible cause, and the next step. English messages are quoted exactly as they appear in the panel.

### Connecting and signing in to InPost

| Problem | Solution |
|---|---|
| Signing in to InPost ends with a redirect error (e.g. *redirect_uri mismatch*, *invalid redirect*) | The Redirect URI in the Merchant Portal application differs from the address shown in the plugin — [Redirect URI pitfalls](#redirect-uri-pitfalls). |
| InPost rejects a correct Client ID / Client Secret | Check that **InPost sandbox** is disabled. Merchant Portal credentials only work in the production environment. Save the settings and click **Reconnect**. |
| The connection succeeds, but some operations fail with a permission error (e.g. no categories, an error when sending an offer) | The application in the portal does not have all the [scopes](#create-an-application-in-the-merchant-portal). Tick the missing ones, click **Save changes** in the portal, then **Reconnect** in the plugin. |
| After regenerating the Client Secret in the portal, the plugin loses the connection | The previous secret stopped working. Enter the new one in **InPost -> Settings**, save the settings and click **Reconnect**. |
| The **Organization** list is empty | Click **Refresh organization list**. If it is still empty, your Merchant Portal account has no access to an organization — contact your InPost account manager. |
| Offers do not change status, orders do not arrive | Background jobs are not running — [Background jobs (cron)](#background-jobs-cron). |

### Offers

#### 1. An offer fails validation because of its category

**Symptom:** You see `No mapped InPost category.` next to an offer, or the offer is blocked because of its category.

**Cause:** The store category assigned to the product is not linked to an InPost category, or no InPost category is assigned to the offer.

**What to do:** Open **InPost -> Category mapping** and link the store category to the correct InPost leaf category. Check that the product belongs to that store category. Return to the offer and check validation again.

#### 2. An offer is blocked because a required attribute is missing

**Symptom:** You see a mapping message, such as `Required attribute "Kolor" is not mapped to any product field.` or `Required attribute "Kolor" is mapped to "Color", but the product has no value there.` The product list may show `2 required category attributes are not mapped.`

**Cause:** A required InPost category attribute is not linked to a product field, or the linked field has no value. The final message automatically fills in the attribute or field name and the number of missing attributes.

**What to do:** Open **InPost -> Attribute mapping**, select the category, and link each required attribute to the correct product field. Fill in any missing product values, then check the offer again.

#### 3. The EAN is empty or fails validation

**Symptom:** You see `Publishing without an EAN is not possible.` or `The EAN has an invalid check digit — check for a typo.`

**Cause:** The product has no EAN, or the entered code has an invalid check digit.

**What to do:** Check the value in the product or offer **EAN** field and enter the correct manufacturer code. Do not make up a number. If the product has no EAN, **Allow an offer without an EAN** can treat the missing EAN as a warning when the product has a brand and a manufacturer number. Check with InPost whether you can use this option. InPost may still reject the offer.

#### 4. InPost rejects an image URL

**Symptom:** You see `The image URL doesn't use HTTPS — InPost will reject the offer. Enable HTTPS on your store or set an alternative image base URL in settings.` or `The image URL points to a host unreachable from the internet (localhost, .local, .test, or a private address). InPost must be able to download the file.`

**Cause:** The image URL does not use HTTPS or points somewhere InPost cannot reach from the internet.

**What to do:** Enable HTTPS for your store and check that the image can be opened from the public internet. If your store creates image URLs without HTTPS, fill in **Alternative image base URL** in **InPost -> Settings**. Do not use a local or private address.

#### 5. The description is too short

**Symptom:** You see `The description is shorter than the 100 characters InPost requires — the offer will not be published until you lengthen it.`

**Cause:** The offer description is fewer than 100 characters long.

**What to do:** Open the offer, make the **Description** field long enough, and check that it contains information about the product. Click **Save and send to InPost** once validation no longer shows an error.

#### 6. The offer remains in processing

**Symptom:** The offer stays in **Processing** for a long time, or you see `The previous submission of this offer is still being processed by InPost.`, `InPost is still processing the submission.`, or `InPost hasn't reported the command status yet — waiting.`

**Cause:** InPost accepted the submission but has not returned a final status yet. Another attempt to send the same offer may be paused until the previous submission finishes.

**What to do:** Do not send the same offer again while the previous submission is being processed. Check the offer in **InPost -> Offers**, its history in **InPost -> Events**, and the queue on the Status screen. In **InPost -> Settings -> Schedules**, check that **Command status checks** has **Enabled** selected. If jobs are waiting, ask your hosting administrator to check WP-Cron.

#### 7. InPost rejects offer data or requires a manual review

**Symptom:** You see `InPost rejected the data — check the list of validation errors.`, `InPost rejected the request as invalid. Check the offer data.`, or `Offer creation failed N times — the offer requires manual review.`, where N is the number of failed attempts.

**Cause:** The offer data does not meet InPost requirements, or repeated attempts to create the offer have failed.

**What to do:** Open the offer and read the full list of validation errors. Fix the fields listed, and also check the category, required attributes, EAN, and images. If you see a message about manual review, check the WooCommerce logs before trying to send again. Once the data is correct, use **Save and send to InPost**.

#### 8. The connection to InPost has expired

**Symptom:** You see `InPost authorization has expired or was revoked. Reconnect in the plugin settings.` or `Not authorized with InPost. Reconnect in settings.`

**Cause:** InPost has expired or revoked the store's authorization.

**What to do:** Open **InPost -> Settings** and click **Reconnect**. Sign in to InPost, approve the connection, and return to the settings. Check that the selected **Organization** is still available, then check **InPost -> Status**.

#### 9. An operation is waiting to be retried after a connection error

**Symptom:** In a log or next to an offer, you see `Could not connect to InPost. The operation will be retried.` or `The InPost request rate limit was exceeded. The operation will be retried automatically.`

**Cause:** The connection to InPost is temporarily unavailable, or InPost is limiting the number of requests.

**What to do:** Wait for the automatic retry and do not immediately run the same operation again. Check **InPost -> Status** and the logs in **WooCommerce -> Status -> Logs**. If the message keeps appearing, ask your store administrator to check the network connection.

### Orders, emails, and background jobs

#### 10. An InPost order does not appear in WooCommerce

**Symptom:** The order is visible in InPost but is missing from the WooCommerce order list.

**Cause:** The order has the **Awaiting payment** (`CREATED`) status in InPost, which means the buyer has not paid for it yet. The plugin creates a WooCommerce order only after InPost accepts the paid order (**Accepted**, `ACCEPTED`, or **Paid**, `PAID`). InPost cancels an unpaid order after 12 hours (**Cancelled by InPost**, `REJECTED`), and it is not added to the store. Another possible cause is that order sync is disabled or the job queue has stopped.

**What to do:** Open **InPost -> Orders** and find the order by its InPost ID. If its status is **Awaiting payment**, wait for payment. The order will appear in WooCommerce after the next sync. If its status is **Cancelled by InPost** or **Cancelled by the buyer**, it will not be imported. If the order is not listed, check that **Order sync** has **Enabled** selected in **InPost -> Settings -> Schedules**, then check the job queue and **Cron** check on the **InPost -> Status** screen.

#### 11. A product change does not update the offer

**Symptom:** You changed a product in WooCommerce, but the InPost offer does not reflect the change.

**Cause:** **Mark offers for submission after a product change** must be enabled under **Automatic sync**. Changes to the price, stock level, tax rate, or image list trigger automatic marking for submission. Changing only the name, description, or an attribute does not trigger this automatic submission.

**What to do:** Open **InPost -> Settings -> Offers** and check that **Mark offers for submission after a product change** is selected under **Automatic sync**. For a change that does not trigger automatic submission, open the offer, update its details, and use **Save and send to InPost**. Check the result in **InPost -> Events**.

#### 12. A buyer did not receive a store email

**Symptom:** A buyer with an InPost order did not receive a selected WooCommerce email.

**Cause:** **Block selected emails for InPost orders** is enabled, and the selected email is on the **Blocked emails** list. This setting applies to orders imported from InPost. It does not affect regular store orders.

**What to do:** Open **InPost -> Settings -> Transactional emails**. Check **Block selected emails for InPost orders** and the **Blocked emails** list. Clear the selection next to any email the store should send. To log when an email is blocked, enable **Log every blocked email** and select **Log the content of API requests and responses** under **Extended logging** in the **Diagnostics** section.

#### 13. A bulk action does not show an immediate result

**Symptom:** You do not see changes right away after using a bulk action, or you see a message such as `Queued the "Close" operation for 12 offers. You'll see progress by refreshing this list.` When creating offers, you may see `Queued offer creation for 5 products. They will appear in the offers list shortly.` The operation name and numbers depend on what you selected.

**Cause:** The action was added to the queue and is running in the background.

**What to do:** Do not run the same action again right away. Open **InPost -> Offers**, refresh the list, and click **View queue status**. If the queue is stalled, check **InPost -> Status** and **WooCommerce -> Status -> Scheduled Actions**. Ask your hosting administrator to check the job schedule.

#### 14. An active offer cannot be deleted

**Symptom:** When you try to delete an offer, you see `The offer is active on InPost. Close it first — deleting it only locally would leave it on sale unsupervised.`

**Cause:** The offer is still active on the marketplace. Deleting it in the plugin only removes the store record, so the active offer would remain for sale without supervision.

**What to do:** First close the offer in InPost and wait for confirmation that its status has changed. Then delete its local record if you no longer need it.

#### 15. The category or attribute list is empty

**Symptom:** You cannot select an InPost category or the attribute list is empty. The Status screen shows **catalog not imported yet** or **attributes not imported yet**.

**Cause:** The category or attribute catalog has not been downloaded, or the sync job has not finished.

**What to do:** Open **InPost -> Status**. Click **Sync categories**, wait for it to finish, and check the result in **Recent syncs**. Then click **Sync attributes**. If the job remains in the queue or has failed, check **Scheduled Actions**, the WooCommerce logs, and the **Cron** check.

### InPost menu access

#### The InPost menu is missing or you are denied access

**Symptom:** The **InPost** menu does not appear in the WordPress admin panel, or a plugin screen says you do not have permission.

**Cause:** Your role does not have the `manage_inpost_vonhalsky` capability, which the plugin requires to display the menu and open its screens.

**What to do:** Ask your WordPress administrator to grant your role the `manage_inpost_vonhalsky` capability. If you use a custom role, WooCommerce order management permissions alone may not be enough. Log out and sign in again after your role changes.

### Redirect URI pitfalls

Signing in to InPost fails when the Redirect URI in the Merchant Portal application differs **even slightly** from the address the plugin shows in **InPost -> Settings**, **Connection status** panel, next to **Redirect URL to register with InPost**. The most common differences:

| Pitfall | Wrong example | Correct |
|---|---|---|
| `http` instead of `https` | `http://shop.com/wp-json/inpost-vonhalsky/v1/oauth/callback` | `https://shop.com/wp-json/inpost-vonhalsky/v1/oauth/callback` |
| `www` vs no `www` | `https://www.shop.com/...` for a store running at `https://shop.com` | The domain exactly as in the store address |
| Trailing slash | `.../oauth/callback/` | `.../oauth/callback` |
| Permalink change | An address with `/wp-json/...` saved in the portal while **Settings -> Permalinks** is set to **Plain** (the address is then `https://shop.com/?rest_route=/inpost-vonhalsky/v1/oauth/callback`) | After every permalink change, copy the address from the plugin again and update it in the portal |
| Language prefix (WPML, Polylang) | `https://shop.com/en/wp-json/...` | Exactly the address shown by the plugin |
| Typo or space when pasting | ` https://shop.com/...` | Copy the address from the plugin and paste it unchanged |

> Safest: **always copy the address from the Connection status panel**, do not type it by hand. After changing the Redirect URI in the portal, click **Save changes**, then **Reconnect** in the plugin.

### Contacting support

If the problem persists:

1. Open **InPost -> Status** and take a screenshot of the checks table and the **Recent syncs** section.
2. Note the exact error message (from the plugin screen or from **WooCommerce -> Status -> Logs**, source `inpost-vonhalsky`).
3. Contact your InPost account manager; send questions about the API and the Merchant Portal to [apiportal@inpost.pl](mailto:apiportal@inpost.pl). Include a description of the problem, the screenshots and the error message.

> **Do not send** the Client Secret or tokens. Before sending a screenshot, blur the Client ID and buyer data.

---

## Advanced features

You do not need the features below to list your first offer. Use them once the basic integration works.

### Filling offers from the InPost catalogue

**Who:** You. The feature is enabled by default; you do not need to configure it to list your first offer.

When **InPost catalogue hints** is selected in **InPost -> Settings -> Offers**, creating draft offers from the products list asks the InPost catalogue about every product (by EAN, or by name when there is no EAN):

- a product without a mapped category but with an EAN is not blocked on the listing screen. If the catalogue knows the product and its category is synced, the product's most specific store category is linked to that InPost category (other products of that store category benefit too). If the catalogue does not know it, the product is skipped;
- empty fields of the new offer (brand, model, super model, manufacturer number, dimensions) and attributes without a value are filled from the catalogue.

**Catalogue attributes** are matched by ID first, then by name. The InPost catalogue often returns the same attribute (e.g. “Kolor”) under an ID from another category, so matching by name (**Hint attributes by name**, enabled by default) is usually what lets the values be copied. Dictionary values are matched against the category's dictionary as in value mapping; a value without a match and a non-numeric value for a numeric attribute are skipped.

On the offer form, in the **InPost catalogue** row, the **Fill from the InPost catalogue** button works regardless of the setting:

1. Search by EAN or by name (the field is pre-filled with the offer's EAN) and choose a product from the list.
2. Without **Overwrite existing values** only empty fields and attributes the offer does not send are filled. With it, values set manually are replaced as well and the offer moves to the catalogue's category (as with **Change category…**).
3. Click **Fill in the offer**. The page reloads with a summary: how many attributes were filled, how many were matched by name and how many were skipped. Save your changes on the form first.

Catalogue answers are kept for **Hint cache lifetime** (24 h by default), so asking about the same EAN again does not reach the API. Values from the catalogue are stored as a source of their own: product changes do not overwrite them.

![Listing screen: products without a mapped category, with the catalogue category warning](../img/user-guide/06-06-wystawianie-z-katalogu.png)

![Fill from the InPost catalogue panel in the offer form](../img/user-guide/07-05-uzupelnij-z-katalogu.png)

Example of listing from the catalogue:

1. In **Products**, select products from a store category that has no mapping yet (e.g. "Coffee"), choose **List on InPost** and click **Apply**.
2. On the listing screen, products with an EAN have the **WARNINGS** status with a note that the category will be taken from the InPost catalogue. Click **Create draft offers**.
3. The plugin asks the catalogue about the first product, maps "Coffee" to the catalogue category (e.g. **Supermarket › Produkty spożywcze › Kawy › Kawa mielona**) and fills in the offer's brand, model and attributes.
4. The other products from "Coffee" use that mapping; their empty fields and the attributes that fit this category are filled from the catalogue as well.
5. Check the created drafts in **InPost -> Offers**. Products the catalogue does not know are skipped with a message – map their category manually.

Because the mapping covers the whole store category, check the category of the first offer from each store category. If one store category holds different kinds of products, change the offer's category with **Change category…** or map the store categories manually before listing.

### Editing the attributes of many offers

**Who:** You. You open it from the **InPost -> Offers** list.

Select offers (up to 200, also from different InPost categories), choose the **Edit attributes** bulk action and click **Apply**. On the edit screen:

- the list shows the attributes of the selected offers' categories; an attribute with the same name and type in several categories (e.g. “Kolor”) is one entry, edited in all of them; each shows its type, the number of categories and offers, and the mapped WooCommerce field,
- select up to 20 attributes and choose an operation for each:
  - **Set value** – a typed value or one chosen from the dictionary; saved permanently, the product sync does not overwrite it; a dictionary value is matched by name in each category's dictionary,
  - **Clear** – clears the value; the product's value does not fill it again,
  - **Restore from product** – removes the value set on the offer; the attribute comes from the product mapping again,
  - **Map to a WooCommerce field** – saves the chosen field in the attribute mapping of every category of the selected offers (it also applies to other and future offers of those categories) and reads the values from the products,
- click **Preview changes**: the table shows the current and new value of every offer and attribute with the result **change**, **no change** or **skipped** with the reason, and above it the category mapping changes,
- **Apply** is enabled only when the preview contains a change, and asks for confirmation.

Skipped are offers under InPost review, offers of removed products, offers whose category does not have the attribute, and values outside a category's dictionary. Changed offers already listed at InPost are sent by the **Submission of changed offers** job; drafts change only in the store. Every change is written to the plugin log.

![Edit attributes of many offers screen](../img/user-guide/08-04-edycja-atrybutow.png)

![Preview of the changes before applying them](../img/user-guide/08-05-podglad-zmian-atrybutow.png)

#### Examples

**The same value in many offers.** All mugs of a collection are made in Poland. Select their offers, choose **Edit attributes**, tick **Kraj pochodzenia** (country of origin), keep **Set value** and type `Polska`. Click **Preview changes**: each offer shows **—** → **Polska** with the result **change**. Click **Apply (N changes)** and confirm.

**Taking the value from a product field.** The store keeps the manufacturer code in the SKU. For **Kod producenta** choose **Map to a WooCommerce field** and **SKU** in the second list. Above the table the preview shows the category mapping change (e.g. **Kawa mielona · Kod producenta: — not mapped — → SKU**), and the table shows each product's SKU as the new value. After **Apply**, future offers in that category also take the manufacturer code from the SKU.

**Removing a wrong value.** The **Certyfikat** attribute was filled in by mistake. Choose **Clear** – the offer stops sending it and product changes do not fill it in again. If the value should come from the product again, choose **Restore from product**.

**Offers from different categories.** When you select coffee and tea, an attribute that only the coffee category has, such as **Kraj pochodzenia**, changes in the coffee offers, and the preview shows **skipped** for the tea offers with the reason "The offer's category does not have this attribute". This is not an error – those offers simply stay unchanged.

### Other features described in Part II

| Feature | Where |
|---|---|
| InPost prices: percentage change and rounding for all offers | [3. Settings → InPost prices](#inpost-prices) |
| Manual price of a single offer | [7. Editing an offer → Form sections](#form-sections) |
| Changing the InPost category of an existing offer | [Change the InPost category](#change-the-inpost-category) |
| Matching store values to an InPost dictionary by hand | [Mapping values to the dictionary](#mapping-values-to-the-dictionary) |
| Copying an attribute mapping from another category | [Copying a mapping from another category](#copying-a-mapping-from-another-category) |
| Server commands (for IT) | [12. WP-CLI commands](#12-wp-cli-commands) |

---

## Glossary

| Term | Meaning |
|---|---|
| **Merchant Portal** | InPost's portal for sellers; you create the application and credentials for the plugin there. |
| **Application (API)** | An entry in the Merchant Portal through which the plugin connects to InPost; it has a Client ID, Client Secret, Redirect URI and scopes. |
| **Client ID / Client Secret** | The application's login and password for the InPost API. The secret is confidential, like a password. |
| **OAuth2** | A secure sign-in standard: the plugin redirects you to InPost, you sign in there and approve access, and the plugin receives a token (without learning your password). |
| **Token** | The API pass issued after connecting; the plugin renews it automatically. |
| **Redirect URI** | The address in your store that InPost returns to after sign-in; it must be identical in the plugin and in the portal. |
| **Scope** | The scope of the application's permissions, e.g. `api:offers:write` = the right to create and change offers. |
| **Sandbox / production** | InPost's test environment / the live sales environment. Merchant Portal credentials are production credentials. |
| **Organization** | The seller account at InPost under which you list offers. |
| **Cron / WP-Cron** | A job scheduler. WP-Cron is WordPress's built-in scheduler, triggered by site visits; a system cron runs it regardless of traffic. |
| **Scheduled Actions (Action Scheduler)** | The WooCommerce job queue where the plugin stores its background jobs (**WooCommerce -> Status -> Scheduled Actions**). |
| **WP-CLI / command** | A command typed on the server (e.g. `wp inpost-vh status`) — done by IT. |
| **HPOS** | WooCommerce's newer order storage; the plugin supports it and the classic storage. |
| **SKU** | Your internal product code. |
| **EAN / GTIN** | A product barcode (8, 12, 13 or 14 digits). |
| **MPN (manufacturer part number)** | The catalogue number assigned by the manufacturer. |
| **GPSR** | The EU General Product Safety Regulation — it requires, among other things, manufacturer details and safety information. |
| **Leaf category** | The lowest level of the InPost category tree; an offer can only be assigned to a leaf. |
| **WooCommerce attribute** | A product property in the store, e.g. colour or size (**Products -> Attributes**). |
| **Variation** | A version of a variable product, e.g. size M; each variation is a separate InPost offer. |
| **InPost attribute** | A required or optional parameter of an InPost category (e.g. "Colour"); the plugin takes its value from an attribute, a product field or a fixed value. |
| **Dictionary** | A closed list of allowed values for an InPost attribute. |
| **Draft offer** | An offer saved only in the store, not yet sent to InPost. |
| **Review** | InPost's check of an offer after it is sent (**Sent** / **Processing** statuses) before publication. |
| **InPost catalogue** | InPost's product database from which the plugin can fill offer data by EAN or name. |
| **ShipX** | The InPost plugin for creating shipments and labels. |
