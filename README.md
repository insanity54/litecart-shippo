# litecart-shippo

![nightly](https://github.com/insanity54/litecart-shippo/actions/workflows/nightly.yml/badge.svg)

A LiteCart add-on that adds live Shippo shipping rates at checkout, label
purchasing in the admin, tracking updates, and Shippo webhooks.

## Features

- Live carrier rates at checkout from the Shippo Shipments API.
- With a `shippo_test_` token, the Shippo order screen gains a
  **Simulate Tracking Event** panel: it points the order's newest
  purchased label at a Shippo mock tracking number and registers it, so
  Shippo POSTs a real `track_updated` webhook and webhook handling plus
  order-status updates can be verified before going live (see
  [below](#webhook-order-status-updates)). Test-mode checkout and label
  purchase work through the regular test rates. (Orders placed while
  checkout offered a synthetic test carrier still display it in admin
  lists, with the actual backing rate noted alongside.)
- Checkout cards show the carrier/service name, estimated transit time, and the
  carrier logo supplied by Shippo.
- Optional carrier/service allowlists, price or speed sorting, markup, and
  handling fees.
- Rate and label history in **Admin > Shippo**.
- Buy, print, refund, and refresh tracking for a label from the order screen.
- Shippo webhooks keep tracking numbers and statuses in sync, and
  `track_updated` advances the linked order status to match (Dispatched,
  In Transit, Delayed, Delivered, Returned) — no cron polling needed.
- Basic customs declarations for cross-border orders.
- A fallback flat rate keeps checkout usable when Shippo is unavailable.

## Requirements

- LiteCart 2.7.x.
- PHP 8.1 or newer with the cURL and JSON extensions.
- A Shippo account and API token. Use a `shippo_test_` token until you are ready
  to buy real labels.

## Installation

1. Back up the store files and database.
2. Copy the **contents** of `public_html/` into the LiteCart web root (the
   directory containing `index.php` and `admin/`). Do not copy the
   `public_html/` directory itself.
3. In the LiteCart admin, open **Modules > Shipping > Shippo Integration** and
   install/enable it.
4. Fill in the API token and origin address, then save.
5. Set a **Webhook Token** in the shipping module settings, then open
   **Shippo > Settings** and copy the webhook URL (it includes the token)
   into the Shippo API portal. Subscribe it to `track_updated`,
   `transaction_created`, and `transaction_updated`. The store must be
   reachable from the internet (HTTPS recommended) for Shippo to deliver
   events — see [Webhook order-status updates](#webhook-order-status-updates).

Two optional vMods are included and are picked up automatically from the
store's `vmods/` directory:

- `shippo_order_link.xml` adds a **Shippo** button to the LiteCart order editor.
- `shippo_checkout_rates.xml` changes the default checkout template so Shippo
  rate cards use the carrier/service as the heading, transit time as the
  subline, and the carrier logo from Shippo. It is scoped to `sm_shippo` so
  other shipping modules keep their normal labels.

Remove either file if you do not want that behavior. If you use a custom
checkout theme, port the same template changes into that theme.

### How checkout rates are built

LiteCart calls the shipping module while the customer is on the checkout page.
The add-on sends one Shippo shipment with:

- the store origin address from the module settings;
- the customer's shipping address;
- a single parcel whose weight is the sum of the cart line weights and whose
  dimensions are the largest dimensions found among the cart items. Items
  without dimensions use the default dimensions from the module settings.

A successful quote is cached for 10 minutes, keyed by cart contents, address,
and currency. Shippo rates are stored as LiteCart shipping options, so the rate
ID selected at checkout is handed to the admin label screen when the order is
created.

### Label purchasing

Open an order and click **Shippo**, or go to **Shippo > Labels**. The order
screen can request fresh rates, buy a quoted rate, print the label, request a
refund, and refresh tracking. A refunded label offers a **Buy new label**
action that quotes a fresh shipment for the order; buying from those rates
adds a new row to the label history (the refunded row stays as history).

The quote form's parcel fields are prefilled with the parcel built from the
order items (summed weight, largest item dimensions); adjust them to the box
you will actually pack before quoting. Shippo label URLs are signed and
expire, so **Print** re-fetches a fresh URL from Shippo when the stored one
has expired (available for transactions less than a year old).

A live token purchases real labels and charges the connected carrier account.
The admin confirmation dialog is the last guard before a purchase.

### Webhook order-status updates

Shippo sends a `track_updated` webhook whenever a tracked shipment's status
changes (usually within a couple of hours of the carrier event). The store's
webhook endpoint — `shippo/webhook?token=...`, shown under
**Shippo > Settings** — refreshes the label row and, unless
**Update Order Statuses from Webhooks** is switched off in the shipping
module settings, advances the linked order using LiteCart's own order save
(so status comments, customer notifications, and stock actions behave as
they do for manual changes):

| Shippo tracking | Order status state |
| --- | --- |
| `TRANSIT` + `package_accepted` | `dispatched` |
| `TRANSIT` (moved on) | `in_transit` |
| `TRANSIT` + `delayed` | `delayed` |
| `DELIVERED` | `delivered` |
| `RETURNED` | `returned` |

`PRE_TRANSIT`/`UNKNOWN`/`FAILURE` never change the order. Orders that staff
have taken out of the shipping flow (cancelled, completed) are never
overridden, and statuses never move backwards, so duplicate or out-of-order
deliveries are harmless. The manual **Track** button on the order screen
applies the same mapping when an order's status needs a nudge.

To set it up: create the webhook in Shippo's API portal (or via Shippo's
Webhooks API) pointing at the URL from **Shippo > Settings**, subscribed to
`track_updated` at minimum. Shippo expects a 2XX reply within a few seconds
and retries twice on failure, so keep the endpoint reachable; a local-only
store (e.g. `localhost`) won't receive events until it's on a public host.
Shippo's actual deliveries for tracked shipments arrive as bare Tracking
objects (no `{event, data}` envelope — the portal's sample sender uses the
envelope); the endpoint accepts both shapes. With **Debug Logging** enabled
in the module settings, every received webhook is summarised in
`logs/errors.log` as `Shippo webhook: event=… result=… tracking_number=…`.

**Verifying webhooks before production.** With a `shippo_test_` token
configured, open an order with a purchased label under **Admin > Shippo**
and use **Simulate Tracking Event** at the bottom of the order screen:
choose a mock status (In Transit, Delivered, Returned, …) and click the
button. It points the order's newest purchased label at the matching
Shippo mock number (`SHIPPO_TRANSIT`, `SHIPPO_DELIVERED`, … — in test
mode Shippo only tracks the fake `shippo` carrier) and registers it with
Shippo, which immediately POSTs a real `track_updated` webhook to your
store; refresh the page to see the label and linked order advance per
the table (the forward-only guard still applies). The panel is only
shown with a test token, and the POST handler refuses to run with a live
token. The underlying mechanism can also be done manually: register a
mock number with `POST https://api.goshippo.com/tracks/`
(`carrier=shippo`, test token) and Shippo fires the webhook at once —
watch for `Shippo-Webhook/1.0 … 200` in the web-server log. (The portal's
**Send sample** also proves delivery, but its sample tracking number
belongs to no label, so nothing changes in the store.) Labels bought on
real carriers in test mode get generated numbers that never move — the
test token rejects non-`shippo` track carriers — which is why the mock
numbers exist. In production, purchased labels are tracked automatically
and real carrier scans fire the same events.

## Configuration notes

- **Service levels / carriers**: comma-separated Shippo tokens, for example
  `usps_ground_advantage,usps_priority` or `usps,ups,fedex`. Empty means all.
- **Foreign currency rates**: Shippo rates are usually in the account currency.
  `convert` uses the LiteCart exchange rate; `match` hides rates that are not in
  the store currency.
- **Customs**: enabled by default for shipments whose destination country
  differs from the origin country. The declaration uses the item name, SKU,
  price, weight, and TARIC/tariff number.
- **Webhooks**: the URL must include `?token=...`; the same token goes in the
  module settings. Without a token every webhook is rejected.
- The label table (`<prefix>shippo_labels`) is created when the module is
  installed or when the Shippo admin app first loads.

## Releasing

Releases are cut from the module version: bump `public $version` in
`public_html/includes/modules/shipping/sm_shippo.inc.php`, commit, and
push `main`. A husky pre-push hook (`.husky/pre-push`) runs
`tools/release.sh`, which waits for the push to land on origin and then
creates the GitHub release `v<version>` with a
`litecart-shippo-v<version>.zip` asset — the contents of `public_html/`
at the zip root, ready to upload to a LiteCart store or to the LiteCart
add-ons site. If that version is already released, the hook skips.

Prerequisites (one-time): Node.js/npm (for husky — run `npm install`
after cloning), `zip`, and an authenticated GitHub CLI
(`gh auth login`, from https://cli.github.com/). The hook is
best-effort and never blocks a push: without `gh` it just warns and
skips. Progress lands in `.git/release.log`. After pushing, a release
can also be created manually with `tools/release.sh`; `--dry-run`
builds the zip only.

## Development

```sh
composer install
composer check          # lint + PHPStan + PHPUnit
composer test           # PHPUnit only
composer test -- --filter ClientTest
composer lint
composer analyse
```

Tests use a fake HTTP client and never call Shippo. The add-on's runtime
autoloader is `public_html/includes/shippo/autoload.php`; Composer's autoloader
is only used for development and CI.

The local `.env` is for development only and is git-ignored. Never commit API
tokens or a live `.env`.

### Layout

```text
public_html/includes/shippo/src/   Shippo client, mapper, rate filter, webhooks
public_html/includes/modules/shipping/sm_shippo.inc.php
public_html/admin/shippo.app/      Label and settings screens
public_html/includes/routes/       Webhook route
public_html/pages/                 Webhook receiver
public_html/vmods/                 Optional order-editor link
tests/                             PHPUnit tests
```

## Dev notes

* Shippo API Quickstart https://docs.goshippo.com/guides/api-quickstart
* LiteCart wiki https://www.litecart.net/en/wiki/how_to_pack_your_add-on

## Created by

this code is freely provided by Chris Grimmett with the goal of helping fellow small business owners set up a shop. If it has helped you, please consider making a donation via paypal https://www.paypal.com/paypalme/djcrispy or liberapay https://liberapay.com/insanity54/. or bitcoin https://btcpayserver.grimtech.net/api/v1/invoices?storeId=4DAiqBz5H3BPi7Ye4r1iMkRE36kPPqU3JmAmSnm6WjZd&price=1&currency=USD
