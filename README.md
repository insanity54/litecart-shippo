# litecart-shippo

![nightly](https://github.com/insanity54/litecart-shippo/actions/workflows/nightly.yml/badge.svg)

A LiteCart add-on that adds live Shippo shipping rates at checkout, label
purchasing in the admin, tracking updates, and Shippo webhooks.

## Features

- Live carrier rates at checkout from the Shippo Shipments API.
- Checkout cards show the carrier/service name, estimated transit time, and the
  carrier logo supplied by Shippo.
- Optional carrier/service allowlists, price or speed sorting, markup, and
  handling fees.
- Rate and label history in **Admin > Shippo**.
- Buy, print, refund, and refresh tracking for a label from the order screen.
- Shippo `track_updated` and `transaction_updated` webhooks keep tracking
  numbers and statuses in sync.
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
3. In the LiteCart admin, open **Modules > Shipping > Shippo Live Rates** and
   install/enable it.
4. Fill in the API token and origin address, then save.
5. Open **Shippo > Settings** and copy the webhook URL into the Shippo API
   portal. Subscribe it to `track_updated`, `transaction_created`, and
   `transaction_updated`.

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
refund, and refresh tracking.

A live token purchases real labels and charges the connected carrier account.
The admin confirmation dialog is the last guard before a purchase.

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
