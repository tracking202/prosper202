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
2. **The credit is decided on the server when the shopper places the order**, never on the thank-you page. A
   buyer who pays at PayPal and closes the tab is matched like any other.
3. **The money is always recomputed from the WooCommerce order**, never added up from events. A missed
   hook is healed by the next sync; a repeated one changes nothing.
4. **Only ad and campaign visits are remembered.** A visitor who arrives without one gets no cookie and
   no row. Where an order has no such visit, WooCommerce's own record of the source is shown.
5. **Refused consent is obeyed**: nothing stored, nothing matched, and withdrawal deletes.
6. **Nothing leaves the store** unless the owner connects something.

## How an ad click becomes an order's ad

```
landing page ?gclid=...        1. PHP sees the query string (where it may)     ─┐
                               2. the inline script posts it to the store       ├─> touch row + visitor cookie
                                  (always; also covers 1 when both run)        ─┘   (one row: same touch key)
                               3. the script keeps the click in a short cookie until 2 is confirmed
order placed (any checkout)    4. the order's visitors: this browser's cookie, plus every visitor ever
                                  seen with this account or this billing email
                               5. last ad click by any of them, within the window, before the order
renewal                        6. points at the original order, and so always shares its ad
```

Why each step exists: (1) survives blocked scripts; (2) survives page caches, and its cookie is set by
the store's own server, so Safari does not cut it to 7 days or 24 hours as it does script-set cookies;
(3) survives a failed request; (4) survives a lost cookie and a second device; (5) is one rule that can
be stated to a store owner.

**When PHP records, and when it leaves the click to the script.** PHP stores a new click in the page's own request
only when all of this holds; the script, which runs in every page, decides the rest in the browser.

- It may (`Consent::mayRecord()`): a banner's yes, this browser's own earlier yes, no need to ask, or a store where
  some browser has looked and found nobody asking.
- No page cache is there (`Capture\PageCache`). A page that sets a cookie is marked uncacheable (`DONOTCACHEPAGE`,
  `Cache-Control: private`), or a cache could hand one visitor's cookie to everyone; so with a cache every ad landing
  page would stay out of it. PHP still takes a click the script left in the short cookie, and follows a no.
- The request is a person opening a page: `Sec-Fetch-Dest: document` and `Sec-Fetch-Mode: navigate` when they are
  sent, no prefetch, no known program.
- The host is the store's own. Cookies set for `www.` on the way to the bare name would be lost.
- The link has a click id, or the browser is new. An old tab loaded again sends the same tagged link, which only the
  script can tell from a new arrival.

**Redirects before there is a page**, as an add-to-cart link makes with "redirect to the cart": the `wp_redirect`
filter stores the click if PHP may. If not, and the target is a page of the store that no longer carries the click
and has no `#fragment`, the click goes along as the script's own `#prosper202-...`. Every other redirect is untouched.

**Waiting for consent.** When a banner must be answered first, nothing is stored. The click is held in
the page's memory and carried to the next page in the link's `#fragment` (never sent to any server,
removed on arrival). On yes it is recorded with its original time; on no it is dropped. Google's consent mode and
Termly say "denied" both at every start and for a real no. It is a no after an earlier yes, or after a press with the
banner there, when any of our cookies is.

**Banners only a browser sees.** A tag manager can add a banner that PHP knows nothing of. So `prosper202_oa_banner_seen`
keeps what browsers report: the last banner found and when, and when one last found none. A browser is asked once a
week, looks for ten seconds and says `none` or a name; a name beats a `none` for 30 days. Anybody can post such a
report, so it only ever holds back PHP's own recording: the script is told of a sighting as a reason to wait ten seconds
instead of concluding at once that nobody asks, and then records all the same. Staff and programs can report a name but
no `none`: banner plugins and tag managers often hide the banner from them, and a false `none` would let PHP record
before the real visitors are asked. Until the first report only the script records.

**Yes, and recorded.** `prosper202_known` is `yes` only when a banner's own yes was read; `set` says only that there is
something to forget. Two questions, two methods: `Consent::allowed()` asks whether what this browser came by may be used
for its order, and a click that was recorded when nobody asked may be; `Consent::mayRecord()` asks whether PHP may store
a new click, and there `set` is not enough, since a banner may have been added last week.

**A network of shops** shares its cookies, so there each cookie's name ends with the site's number: a yes to one shop is
no yes to another. Switching the plugin off for the whole network stops every shop's background work, and a shop deleted
from the network takes our four tables with it.

**Limits.** 30 clicks an hour for one visitor, by when they were stored. About 120 new visitors an hour for one network
address (an IPv6 /64), counted under a hash keyed with the store's secret and the hour. A proxy such as Cloudflare sends
everybody's visits from a few addresses, so an address that names another in `X-Forwarded-For` may send 25 times as
many, 120 for each it names. Counting is not exact when requests run side by side.

**Who a browser belongs to.** It is linked to a customer when that person signs in, registers or places an order. An
email typed into a checkout that is never placed links nobody.

**Known and small.**

- A report says what time it is by the browser's clock, so a wrong clock does not matter there. The short cookie cannot:
  a click taken from it keeps the phone's own time, so one from a slow clock looks older than it is, and can lose to an
  earlier ad. Only a click whose report failed is taken from the cookie.
- Two tabs opened from two ads within about 40 ms can count as two visitors when neither has a cookie yet.
- A banner that a tag adds to a store where a browser found none this week: PHP goes on recording until the first
  browser with an ad click names it, one page view later. One that shows later than ten seconds, or that is not in
  `Consent::TAGGED`, is never found: the owner chooses "Always wait for a yes".
- With a page cache, visitors who block every script are not recorded.

## Which ad an order gets

The last ad click of the order's buyer before the order was placed. Each word of that is a rule:

- **Placed** is when the shopper last pressed "Place order" for it (`orders.placed_gmt`). WooCommerce goes on
  using a checkout draft or an unpaid order for days and keeps its date, so the date alone would pass over the ad
  that brought the purchase. An order no checkout announced, such as one made by staff or read from before the
  install, is placed when it was made. Every later decision uses the same time. `created_gmt` stays
  WooCommerce's date, and the reports go by it.
- **Paying is not placing.** An order paid through its payment link, on the payment page a declined card leads to,
  or by a late notice keeps its time and its ad. The block checkout runs one hook for both, so the address that was
  called tells them apart (`/wc/store/v1/checkout/{order id}` pays). Only an order that no browser placed and that
  has no ad, such as an invoice, takes the browser that pays for it; that browser is not linked to the customer.
- **The buyer's** browser is the one that placed the order, unless staff placed it for somebody else:
  `Visit::isStaff()` and a billing email that is not their own account's. Then that browser is not used or linked,
  and neither is what WooCommerce noted of its visit. An account that runs the store is never linked to a browser.
- **Consent.** Refused is final: `no_consent`, and nothing is looked up. Allowed (`Consent::allowed()`): this browser
  is used and linked. Anything else is not a refusal: nothing of this browser is used or linked, WooCommerce's record
  of its visit is not read, and the order stays open to an ad of another browser of the same customer that did say yes.
- **Other browsers** of the buyer are found by the account or the billing email. Anybody can type an email, and a
  browser says itself when its click was. So a click of a browser that did not place the order counts only when it was
  stored before the order was placed (`touches.stored_gmt`), and deciding again never puts an ad found by email in the
  place of a proven one: then an email only fills an order that has none, or only a possible one.
- **Renewals** share the ad of the order that began the subscription. One that renews several subscriptions belongs to
  the earliest of their first orders by date, the lower id on a tie. When a first order is deleted, each subscription it
  began has an heir of its own, its oldest renewal, which takes over the ad and `placed_gmt`.

**Erasing a person.** The person is their account, its email, and every account and email on orders that carry either:
one step and no further. Their browsers' clicks are deleted, unless the browser is linked to somebody else too. A click
one of their orders is counted for loses everything that leads to them, whoever else uses the browser, and stays the
ad of every order it brought.

## Words used in the code

- **visitor**: 32 hex characters, random, in the `prosper202_visitor` cookie (HttpOnly, set by PHP; on a network
  `prosper202_visitor_2` for site 2, and the other cookies alike).
- **touch**: one arrival from an ad or a tagged campaign link. `is_ad`: 2 = proven ad click (a click id
  that only ads carry, or a paid `utm_medium`), 1 = could be an ad or an ordinary post (`fbclid` alone),
  0 = campaign link that is not an ad (newsletter, affiliate).
- **credit**: an order's three touches: `ad_touch_id` (last with `is_ad` 2; when there is none, last with
  1), `last_touch_id` (last of any kind), `first_touch_id`.
- **evidence**: how the order's ad was found: `browser`, `account`, `email`, `woocommerce` (its own record of the
  visit), or `none`, which may still change. `no_consent` and `erased` are final.
- **root order**: the first order of a subscription; a one-off order is its own root.

- **gpc**: 1 when the browser sent Global Privacy Control (`Sec-GPC: 1`, `navigator.globalPrivacyControl`).
  It asks that data not be sold or shared. The free plugin shares nothing, so by default it still matches the
  order; Pro never sends a touch or order marked so to anyone.

## Tables (`{$wpdb->prefix}prosper202_...`)

Defined in `src/Schema.php`, which is the truth. Queries must also run on SQLite (WordPress Playground
translates MySQL): no `STRAIGHT_JOIN`, no window functions, no temporary tables, no `FOR UPDATE`.

- `touches`: one row per ad or campaign arrival. Unique `touch_key`. `touched_gmt` is when it happened as the browser
  says, `stored_gmt` when the store was told.
- `identities`: (kind, hash) to visitor. Hashes are keyed with a secret made at install; no email is stored.
- `orders`: one row per WooCommerce order: its credit, evidence, root order, when it was made and placed, and its money
  in minor units.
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
Capture\Visitor::saidYes(): bool                  // a banner's own yes was read in this browser
Capture\Consent::allowed(): bool                  // may what this browser came by be used: for its order, or to know its customer
Capture\Consent::mayRecord(): bool                // may PHP itself store a new click
Capture\Consent::state(): string                  // 'allowed', 'refused' or 'unknown' (a banner only the browser can read)

// Orders
Orders\Credit::pick(array $touches, int $orderTime, int $windowDays): array   // pure: ad_touch_id, last_touch_id, first_touch_id
Orders\Recorder::place(\WC_Order $order, bool $fromShopper, bool $justNow = false): void   // credit and money for a new order; safe to repeat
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
| filter `prosper202_oa_report_rows( array $rows, array $query )` | Report rows before they are shown or exported. A row may carry `weight`: a whole number in the row's own minor units (`decimals`), how much money there is to look at in it, made or lost. Rows come largest `weight` first, sign ignored, then by `net`; without one a row's weight is its `net` |
| filter `prosper202_oa_report_columns( array $columns, array $query )` | Report columns |
| filter `prosper202_oa_tabs( array $tabs )` | Admin tabs: `slug => [ 'label' =>, 'render' => callable ]` |
| action `prosper202_oa_background` | Each background run, after the free plugin's own work is done and noted. After a failure, or the end of the process, it is next called an hour later |
| action `prosper202_oa_identity_linked( string $kind, string $hash, string $visitor )` | A browser with ad clicks was tied to an account or email |
| action `prosper202_oa_touches_deleted( int[] $touch_ids )` | Ad clicks were deleted, by age or on request |
| action `prosper202_oa_touches_anonymised( array $touches )` | Ad clicks an order still counts were cut from the person |
| action `prosper202_oa_report_notices( array $query )` | Above the Ads table, for messages |
| filter `prosper202_oa_report_totals( array $sums, array $rows, array $query )` | Report totals |
| filter `prosper202_oa_found_ids_table( string $table )` | A table of ad ids found another way, to join in the report |
| filter `prosper202_oa_sends_to( string[] $names )` | Names of the outside services an add-on sends sales to, such as `Meta`. Empty by default. The settings screen and the suggested privacy text say so |
| action `prosper202_oa_browser_forgotten( string $visitor )` | A shopper took their yes back: everything of that browser no order counts is deleted, and an add-on drops what it holds for it |
| filter `prosper202_oa_page_cache( bool $found )` | Whether finished pages are kept for the next visitor, so that PHP leaves clicks to the script |
| filter `prosper202_oa_new_visitors_max( int $max )` | New visitors an hour from one network address; 0 for no limit |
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
