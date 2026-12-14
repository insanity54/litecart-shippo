# AGENTS.md

LiteCart add-on for Shippo. The repository is **not** a LiteCart checkout: it
contains only add-on files, laid out like a store root.

## Commands

```sh
composer install
composer check                 # lint + PHPStan + PHPUnit
composer test                  # PHPUnit only
composer test -- --filter ClientTest
composer lint                  # php -l across public_html, tests, tools
composer analyse               # PHPStan (pure library; LiteCart adapters excluded)
```

PHP 8.1+ is required. Tests use `tests/Support/FakeHttpClient.php` and never
contact Shippo.

## Architecture

- `public_html/` mirrors the LiteCart web root. Copying its **contents** to a
  store installs the add-on; do not wrap it in an extra `public_html/` folder.
- Core logic lives in `public_html/includes/shippo/src/` under namespace
  `LiteCartShippo\`. Runtime does not use Composer: `includes/shippo/autoload.php`
  registers the PSR-4 shim, and the shipping module requires it.
- `includes/modules/shipping/sm_shippo.inc.php` is the checkout adapter. LiteCart
  autoloads `sm_*` classes from that directory; the module contract is
  `options($items, $subtotal, $tax, $currency_code, $customer)` returning
  `['title' => ..., 'options' => [...]]`, plus optional `settings()`,
  `validate()`, `after_process()`, `install()`, `uninstall()`.
- `admin/shippo.app/` is auto-discovered by LiteCart (`config.inc.php` declares
  menu/docs). The order screen handles quote/buy/refund/track POSTs.
- `includes/routes/url_shippo_webhook.inc.php` + `pages/shippo_webhook.inc.php`
  receive Shippo webhooks at `shippo/webhook?token=...` (route auto-loaded
  from `includes/routes/`). `track_updated` refreshes the label row and
  advances the linked order by LiteCart status `state`
  (dispatched/in_transit/delayed/delivered/returned) via
  `TrackingStatusMapper` + `OrderStatusUpdater`, unless the shipping
  module's `webhook_update_order_status` toggle is off. There is no cron
  polling: the admin order screen's manual **Track** button applies the
  same mapping on demand. Real Shippo deliveries arrive as bare
  Tracking/Transaction objects without the `{event, data}` envelope (the
  portal sample sender uses the envelope) — `WebhookHandler` accepts both;
  do not test with crafted envelope payloads only. In test mode only
  `carrier=shippo` mock tracks (`SHIPPO_TRANSIT`, `SHIPPO_DELIVERED`, …)
  exist, and registering one via `POST /tracks/` fires a real
  `track_updated`. The admin order screen's **Simulate Tracking Event**
  panel automates this (shown only with a `shippo_test_` token; the POST
  handler re-checks): it rewrites the newest purchased label to the mock
  number (`Domain/MockTracking::targetLabel()`) and registers it via
  `Client::registerTrack()`, restoring the label if registration fails.
  There is no synthetic test carrier at checkout anymore;
  `RateFilter::labelDisplayNames()` only retains the display for legacy
  `sm_shippo:test` orders.
- `vmods/shippo_order_link.xml` adds a Shippo button to the order editor.
- `vmods/shippo_checkout_rates.xml` changes the default checkout shipping view
  to render Shippo's per-rate `title` (carrier + service), `description`
  (transit time), and remote carrier logo. Keep its template edits scoped to
  `$module['id'] === 'sm_shippo'`; the template is shared by every shipping
  module. Both vMods match core text, so re-check them when upgrading LiteCart.

## LiteCart-specific gotchas

- `FS_DIR_STORAGE` equals the app root in current LiteCart; vMods live in
  `public_html/vmods/`, not a separate storage tree.
- The label table is `<prefix>shippo_labels`, created with `CREATE TABLE IF NOT
  EXISTS` by `LiteCart\LabelRepository`. There is no migration runner; keep
  schema changes additive and run `ensureSchema()` after editing it.
- The checkout quote is cached for 10 minutes through LiteCart's file cache.
  Rate IDs are handed to the admin screen via the LiteCart session and a
  `quoted` row in the label table.
- Use LiteCart's `database`, `settings`, `currency`, `weight`, `length`, and
  `document` helpers in integration code. Keep the library in
  `includes/shippo/src` free of LiteCart globals so it stays unit-testable.
- An API token in module settings is either `shippo_test_...` (free/test) or a
  live token (real label purchases). Never call label-purchase endpoints in
  tests.

## CI

`.github/workflows/nightly.yml` runs on a nightly cron, pushes, PRs, and manual
dispatch. It tests PHP 8.1-8.4 with Composer validate/audit, lint, PHPStan, and
PHPUnit, then uploads a zip of the `public_html/` contents.

Releases are local, not CI: bump `public $version` in `sm_shippo.inc.php`,
commit, push `main`. The husky pre-push hook (`.husky/pre-push`, needs
`npm install` once) runs `tools/release.sh --pre-push`, which spawns a
background waiter that creates the GitHub release `v<version>` once the
push lands, with `litecart-shippo-v<version>.zip` (contents of
`public_html/` exported from the released commit via `git archive`)
attached. Requires `zip` + authenticated `gh`; without them the hook
warns and skips — it never blocks a push. Manual: `tools/release.sh`
(after pushing), `--dry-run` for zip-only.

`.env` is local-only and git-ignored; do not commit tokens.
