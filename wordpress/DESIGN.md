# Prosper202 Order Attribution: design

Two WordPress plugins for WooCommerce stores. The free one is complete on its own; Pro is a separate
plugin that adds to it through the hooks below and never unlocks anything inside it.

| Directory | What it is |
| --- | --- |
| `prosper202-order-attribution/` | The free plugin (WordPress.org) |
| `prosper202-order-attribution-pro/` | The paid add-on, sold elsewhere |
| `exam/` | The independent examiner's scorer and protocol. Builders do not edit it |
| `tests/` | Test bed (`bed/`), unit, integration and browser tests |
| `LICENSING.md` | What is new code, what would need relicensing, and what waits for the owner |

Nothing here is copied from the rest of the repository: that code is under the Business Source License
and needs PHP 8.3. This code is written new, for PHP 7.4 to 8.5.

## What decides everything

1. **Never slow or break checkout.** Everything that runs in a checkout request is wrapped so that no
   failure of ours reaches the shopper, does no outside call, and costs a few indexed queries.
2. **The credit is decided on the server when the order is created**, never on the thank-you page. A
   buyer who pays at PayPal and closes the tab is matched like any other.
3. **The money is always recomputed from the WooCommerce order**, never added up from events. A missed
   hook is healed by the next sync; a repeated one changes nothing.
4. **Only ad and campaign visits are remembered.** A visitor who arrives without one gets no cookie and
   no row. Where an order has no such visit, WooCommerce's own record of the source is shown.
5. **Refused consent is obeyed**: nothing stored, nothing matched, and withdrawal deletes.
6. **Nothing leaves the store** unless the owner connects something.

## How an ad click becomes an order's ad

```
landing page ?gclid=...        1. PHP sees the query string (page not cached)  ─┐
                               2. the inline script posts it to the store       ├─> touch row + visitor cookie
                                  (page cached; also covers 1 when both run)   ─┘   (one row: same touch key)
                               3. the script keeps the click in a short cookie until 2 is confirmed
order created (any checkout)   4. the order's visitors: this browser's cookie, plus every visitor ever
                                  seen with this account or this billing email
                               5. last ad click by any of them, within the window, before the order
renewal                        6. points at the original order, and so always shares its ad
```

Why each step exists: (1) survives blocked scripts; (2) survives page caches, and its cookie is set by
the store's own server, so Safari does not cut it to 7 days or 24 hours as it does script-set cookies;
(3) survives a failed request; (4) survives a lost cookie and a second device; (5) is one rule that can
be stated to a store owner.

A page that sets the visitor cookie from PHP is marked uncacheable (`DONOTCACHEPAGE`, `Cache-Control:
private`), or a page cache could hand one visitor's cookie to everyone.

**Waiting for consent.** When a banner must be answered first, nothing is stored. The click is held in
the page's memory and carried to the next page in the link's `#fragment` (never sent to any server,
removed on arrival). On yes it is recorded with its original time; on no it is dropped.

## Words used in the code

- **visitor**: 32 hex characters, random, in the `prosper202_visitor` cookie (HttpOnly, set by PHP).
- **touch**: one arrival from an ad or a tagged campaign link. `is_ad`: 2 = proven ad click (a click id
  that only ads carry, or a paid `utm_medium`), 1 = could be an ad or an ordinary post (`fbclid` alone),
  0 = campaign link that is not an ad (newsletter, affiliate).
- **credit**: an order's three touches: `ad_touch_id` (last with `is_ad` 2; when there is none, last with
  1), `last_touch_id` (last of any kind), `first_touch_id`.
- **evidence**: how the order's ad was found: `browser`, `account`, `email`, `none`; an order placed
  before the plugin was installed or outside a shopper's browser with nothing found is `none` too.
- **root order**: the first order of a subscription; a one-off order is its own root.

- **gpc**: 1 when the browser sent Global Privacy Control (`Sec-GPC: 1`, `navigator.globalPrivacyControl`).
  It asks that data not be sold or shared. The free plugin shares nothing, so by default it still matches the
  order; Pro never sends a touch or order marked so to anyone.

## Tables (`{$wpdb->prefix}prosper202_...`)

Defined in `src/Schema.php`, which is the truth. Queries must also run on SQLite (WordPress Playground
translates MySQL): no `STRAIGHT_JOIN`, no window functions, no temporary tables, no `FOR UPDATE`.

- `touches`: one row per ad or campaign arrival. Unique `touch_key`.
- `identities`: (kind, hash) to visitor. Hashes are keyed with a secret made at install; no email is stored.
- `orders`: one row per WooCommerce order: its credit, evidence, root order and money in minor units.
- `labels`: a readable name for a campaign, ad group or ad id. Written by hand, by CSV, or by Pro.

An order is **counted** in every status but `pending`, `failed`, `cancelled`, `trash` (and drafts, which get no
row). `net = counted ? gross - refunded : 0`. `gross`, `tax`, `shipping` and `refunded` are always stored.
These are the exam's rules too (`exam/FORMAT.md`), and its two exports are the plugin's `wp prosper202 export
answers` and `export money`.

## The parts and what they offer each other

```php
// Foundation (written): Plugin, Settings, Schema, Touches, Identities, OrderRows

// Capture
Capture\ClickParams::names(): string[]            // every query name worth keeping, lower case
Capture\ClickParams::read(array $query, string $referrerHost, string $path, string $userAgent): ?array
                                                  // the touch's columns, or null when the visit is not from an ad or a tagged link
Capture\Visitor::current(): string                // '' when this browser has none
Capture\Visitor::ensure(): string                 // sets the cookie when there is none
Capture\Visitor::forget(): void                   // deletes cookies and every touch no order is credited with
Capture\Visitor::pending(): ?array                // ['touch' =>, 'at' =>] from the script's short cookie, or null
Capture\Consent::allowed(): bool                  // may this request's shopper be remembered, as far as PHP can tell
Capture\Consent::state(): string                  // 'allowed', 'refused' or 'unknown' (a banner only the browser can read)

// Orders
Orders\Credit::pick(array $touches, int $orderTime, int $windowDays): array   // pure: ad_touch_id, last_touch_id, first_touch_id
Orders\Recorder::place(\WC_Order $order, bool $fromShopper): void             // credit and money for a new order; safe to repeat
Orders\Recorder::recredit(int $orderId): void                                 // decide again with what is known now
Orders\Renewals::describe(\WC_Order $order): array                            // ['root_order_id' => int, 'kind' => 'order'|'renewal']
Money\Minor::from(string $amount, int $decimals): int ; Minor::text(int $minor, int $decimals): string
Money\OrderMoney::of(\WC_Order $order): array     // the money columns of the orders table
Orders\MoneySync::sync(int $orderId): void        // recompute one order's money row from WooCommerce
Background::run(int $seconds = 20): array          // what it did; also Background::overdue(), ::unschedule()

// Reports
Report\Query::rows(array $query): array ; Report\Query::totals(array $query): array
   // $query: from, to (store dates), by (platform|campaign|ad|source|term|landing), credit (ad|last|first), platform, campaign, currency
Report\Orders::page(array $query): array          // one row per order, for the list and the CSV
Labels::name(string $platform, string $kind, string $id): string ; Labels::save(...)
```

## Hooks other code may use (Pro uses only these)

| Hook | When |
| --- | --- |
| action `prosper202_oa_loaded( Plugin $plugin )` | The free plugin is ready |
| filter `prosper202_oa_touch( array $touch, array $params )` | Before a touch is stored |
| action `prosper202_oa_touch_stored( int $touch_id, array $touch )` | After a new touch row |
| filter `prosper202_oa_is_staff( bool $is_staff )` | Whether this visitor runs the store, whose visits are not recorded |
| action `prosper202_oa_order_credited( int $order_id, array $row )` | An order's credit was set or changed |
| action `prosper202_oa_order_money( int $order_id, array $before, array $after )` | An order's money row changed (`$before` is empty for a new row) |
| filter `prosper202_oa_report_rows( array $rows, array $query )` | Report rows before they are shown or exported |
| filter `prosper202_oa_report_columns( array $columns, array $query )` | Report columns |
| filter `prosper202_oa_tabs( array $tabs )` | Admin tabs: `slug => [ 'label' =>, 'render' => callable ]` |
| action `prosper202_oa_background` | Each background run, after the free plugin's own work |
| action `prosper202_oa_identity_linked( string $kind, string $hash, string $visitor )` | A browser with ad clicks was tied to an account or email |
| action `prosper202_oa_touches_deleted( int[] $touch_ids )` | Ad clicks were deleted, by age or on request |
| action `prosper202_oa_touches_anonymised( array $touches )` | Ad clicks an order still counts were cut from the person |
| action `prosper202_oa_report_notices( array $query )` | Above the Ads table, for messages |
| filter `prosper202_oa_report_totals( array $sums, array $rows, array $query )` | Report totals |
| filter `prosper202_oa_found_ids_table( string $table )` | A table of ad ids found another way, to join in the report |
| filter `prosper202_oa_consent( ?bool $said )` | Consent answered by other code: true, false, or null for the plugin's own reading |
| filter `prosper202_oa_renewal_of( int $first_order_id, WC_Order $order )` | The first order a renewal belongs to, or 0 |
| filter `prosper202_oa_currency_digits( int $digits, string $currency )` | Decimal places of a currency |

## Background work

Checkout never waits for it. `Background::run()` syncs changed orders and backfills old ones in short
time-boxed slices. It is started by Action Scheduler hourly, and by any admin page view when the last run is overdue, so a store
with no working cron stays right.

## Rules for every file

- PHP 7.4 syntax: no `match`, union types, enums, constructor promotion, named arguments, `readonly`.
- Namespace `Prosper202\OrderAttribution`, one class per file, PSR-4 under `src/`.
- Every global name (option, hook, cookie, handle, table) starts with `prosper202`.
- Every `$wpdb` value goes through `prepare()`; table names through `%i`. Every `$wpdb` write is checked:
  `false` is a failure, and the caller decides whether to log it (shopper's request) or show it (admin).
- Escape on output, nonce and `manage_woocommerce` on every admin action, text domain
  `prosper202-order-attribution`.
- Money is integers in minor units (`Money\Minor`); never floats added together.
- No outside request, script, font or image in the free plugin.
- Plain words in everything a store owner reads. No jargon without its meaning beside it.
