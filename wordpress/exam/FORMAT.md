# Exam files: what the scorer reads

`score.py` reads the CSV files below from one directory and nothing else. They are the only contract
between a store, a plugin and the exam.

**Rules for every file.** UTF-8, comma separated, quoted as RFC 4180, first line exactly the header shown,
every column present in that order. A blank field means "not known" or "none", and is allowed only where the
table says so. Anything the scorer cannot read is an error naming the file, line and column; no row is ever
skipped. Times are UTC, `YYYY-MM-DDTHH:MM:SSZ`. Amounts are plain decimals with exactly the currency's
number of digits after the point (`19.90` in USD, `1990` in JPY, `1.990` in KWD), never negative, no
thousands separator. Those digits are ISO 4217's for the currency, whatever the store's own setting; a code
ISO 4217 does not have uses the store's. Refunds are added up first; each amount is then rounded, halves away
from zero. Ids are text and compared exactly, case included.

| File | One row per | Needed |
|---|---|---|
| `orders.csv` | WooCommerce order | always |
| `landings.csv` | ad landing on the store | always |
| `clicks.csv` | Google Ads click | always (may hold only its header) |
| `answers_prosper202.csv` | order | always |
| `money_prosper202.csv` | order | always |
| `answers_pixelyoursite.csv`, `answers_pixelmanager.csv` | order, or up to 6 per order | always |
| `money_pixelyoursite.csv`, `money_pixelmanager.csv` | order | optional |
| `answers_woocommerce.csv` | order | optional, for reference |
| `timings.csv` | timed request | optional |
| `hosts.csv` | host and plugin | optional |

## orders.csv: the truth about orders and money

`order_id,buyer,created_at,placed_at,currency,decimals,gross,refunded,net,status,counted,is_renewal,original_order_id,consent`

| Column | Meaning |
|---|---|
| `order_id` | The WooCommerce order id. Unique. |
| `buyer` | 64 hex digits: HMAC-SHA-256, under the exam's key, of `email:` + the billing email, trimmed and lower-cased. An order with no email uses `order:` + its id. Two orders by one person share it. |
| `created_at` | When WooCommerce made the record (`date_created_gmt`). It decides the ad only where `placed_at` is blank. |
| `placed_at` | When the buyer last pressed "Place order" for it: the order's moment, explained below. Never before `created_at`. Blank when a checkout made the order and nothing noted that press. |
| `currency`, `decimals` | The order's own currency and its digits after the point, 0 to 4. |
| `gross` | The order total: goods, shipping, tax and fees, less discounts (`get_total()`). |
| `refunded` | The sum of the order's refunds (`get_total_refunded()`), not negative. |
| `net` | `gross - refunded` when `counted` is `yes`, otherwise zero. The scorer checks it. |
| `status` | The WooCommerce status without `wc-`. |
| `counted` | `no` for `pending`, `failed`, `cancelled` and `trash`, the statuses WooCommerce's own revenue reports leave out; `yes` for every other. Drafts (`checkout-draft`, `auto-draft`) are not exported at all. |
| `is_renewal` | `yes` for a subscription's payment after the order that began it, paid by itself or by hand, else `no`. Resubscribe and switch orders are `no`. |
| `original_order_id` | For a renewal, its subscription's own first order. Blank otherwise. It may be older than the file. Where the store no longer has, or never had, that order, the earliest of the subscription's orders still there takes its place and is no renewal itself. **An order that renews several subscriptions at once** goes back to the earliest of their first orders by `created_at`, the lower order id on a tie, whatever order the subscriptions are listed in. An order that is itself a renewal is never named: its own first order is. |
| `consent` | Marketing consent in force for this buyer at the order: `granted`, `refused`, `unanswered` (a banner stood there, the store must ask first, and nobody answered it), `not_asked` (the store shows no banner) or `unknown`. It is that of the browser the order was placed with. Neither `refused` nor `unanswered` is a yes: both are in no share, and are shown apart. Some banners write a refusal before anybody answers; such a silence shows as `refused`, which changes no share. |

### When an order was placed

**The right ad is the last one the buyer clicked before they placed the order, and an order is placed when its
buyer last presses "Place order" for it at the checkout.** The 90 days count back from there, and so does the
split into tuning and reserved weeks. In each case below:

| What happened | The order's moment |
|---|---|
| Placed but not paid, and placed again later with the same cart. WooCommerce takes up the same order and keeps its first date. | The last placing. An ad clicked in between is the right ad. |
| The checkout page made a draft when it opened (block checkout before WooCommerce 10.8), placed on a later visit. | The placing, not the draft. |
| Placed, then paid later without going through the checkout again: by a payment link, on the "pay for order" page a declined card leads to, or by a late notice from the payment company. | The placing. An ad clicked on the way to paying is not the order's ad. |
| Made by the shop or another program, then paid by link. No checkout placed it. | When it was made. |

Why the last placing: the question is which ad came before the order, and the first try ended without one. The
buyer went away, came back and decided again. Had they changed the cart by one item WooCommerce would have made a
new order with a new date, and the same visit must not be judged by what was in the cart. Why not the payment: the
goods, the price and the promise to buy stood already, and a click after that cannot have brought them.

`exam-recorder.php` notes each press on both checkouts. WooCommerce runs the same hook when a block page pays an
order that stands already; the recorder leaves that out. Where nothing was noted the order is judged by
`created_at`, unless its buyer came from an ad after that: then its ad is unknown, and nobody wins it.

## landings.csv: who came from an ad, recorded by no plugin

`landing_id,landed_at,buyer,is_ad,platform,click_id_type,click_id,campaign_id,ad_group_id,ad_id,source,medium,campaign,content,term`

Made from the web server's access log by `landings.py`, which reads each request's address, and links a
landing to an order by the log's own evidence. No plugin's cookie, table or order note is used.

| Column | Meaning |
|---|---|
| `landing_id` | Any unique text. |
| `landed_at` | The time in the log. |
| `buyer` | As in `orders.csv`. Blank when the landing cannot be tied to a buyer. A plugin that names the click of such a landing puts the order in doubt (the rules are at the top of `score.py`). |
| `is_ad` | `yes`, or `unknown` when the address does not prove an ad was paid for (an `fbclid` alone is also put on ordinary posts), or when two buyers share the visitor so it may be either's. |
| `platform` | One of the platforms below. |
| `click_id_type`, `click_id` | One of the types below and its value as it arrived, URL-decoded once. Both or neither. |
| `campaign_id`, `ad_group_id`, `ad_id` | Only when the address itself names them by number (ValueTrack and its like, or Google's own `gad_campaignid`). |
| `source`, `medium`, `campaign`, `content`, `term` | The `utm_` values as they arrived. |

**What is a landing from an ad.** An address with an ad-only click id; or Google's `gad_campaignid`, which
private windows leave when they take the `gclid` away (`gad_source` alone proves an ad but names none:
`unknown`); or an ad's own numbers from a tracking template; or Pinterest's `pp=0`; or a `utm_medium` that says
paid (`cpc`, `paid...`, `ads`, `display` and the like: the list is in `landings.py`). Names are read whatever their
case. Where a name is repeated in one address the last one that was filled in counts, since ad platforms add theirs at
the end and WordPress reads the last as well. A blank, or a placeholder left as it was (`{creative}`, `{{ad.name}}`,
`__CID__`), is not filled in and names nothing. `ga4-answers.sql` reads addresses the same way.

## clicks.csv: Google's own click record

`gclid,click_date,campaign_id,campaign_name,ad_group_id,ad_id`

From the Google Ads API report `click_view` (the query is in PROTOCOL.md). Google keeps 90 days and
gives a date, not a time, in the account's time zone: `click_date` is `YYYY-MM-DD`. `gclid` is unique.
`ad_group_id` and `ad_id` are blank where Google gives none (Performance Max); `campaign_id` never is.
`click_view` has no `wbraid` or `gbraid`.

## answers_PLUGIN.csv: the ad each plugin gives an order

`order_id,platform,click_id_type,click_id,campaign_id,ad_group_id,ad_id,source,medium,campaign,content,term,clicked_at,currency,net`

| Column | Meaning |
|---|---|
| `order_id` | As in `orders.csv`. An order the plugin knows nothing about may be left out, or given with every ad column blank; both mean "no ad". |
| `platform` | The ad platform, or blank for "no ad". |
| `click_id_type`, `click_id` | The click the plugin credits. Both or neither. |
| `campaign_id`, `ad_group_id`, `ad_id` | The platform's own numbers, when known. |
| `source`, `medium`, `campaign`, `content`, `term` | The `utm_` values credited, when known. |
| `clicked_at` | When the credited click landed, when known. |
| `currency`, `net` | The order's worth after refunds as the plugin reports it, in the order's currency. Both or neither. |

`answers_prosper202.csv` has one row per order: a repeated `order_id` is an error. A rival may have up to
six rows for an order, because it keeps its knowledge in more than one place. **It is counted right if any
of them is right**, even when its others say something else. Names are compared without regard to case, and a
plus sign and a space are the same, because WooCommerce keeps the spaces of an address as plus signs.

## money_PLUGIN.csv: what each order is worth

`order_id,kind,original_order_id,currency,decimals,gross,refunded,net`

`kind` is `order` or `renewal`; `original_order_id` is given for a renewal. The other columns mean what they
mean in `orders.csv`. One row per order in every status `orders.csv` lists, with no ad needed: the report
of what each order is worth covers all orders. A missing row, or a row for an order the store does not have,
is an error in Prosper202's money. An order that is not counted has `net` zero.

## timings.csv: what each plugin adds to the checkout

`sample_id,arm,step,ms`

`arm` is `none`, `prosper202`, `pixelyoursite`, `pixelmanager` or `all`; `step` is `checkout_page` or
`place_order`; `ms` is a decimal number of milliseconds from request to last byte. Taken on a copy of the
store with one arm active at a time, arms in turn (PROTOCOL.md).

## hosts.csv: where each plugin runs

`host,php,database,wordpress,woocommerce,order_storage,plugin,result,note`

`plugin` is as `arm` above; `order_storage` is `hpos` or `posts`; `result` is `runs`, `fails` or `not_tried`.

## Allowed values

Platforms: `google`, `microsoft`, `meta`, `tiktok`, `pinterest`, `x`, `linkedin`, `snapchat`, `reddit`, `other`.

Click id types, each with its platform: `gclid`, `wbraid`, `gbraid`, `dclid` (google); `msclkid` (microsoft);
`fbclid` (meta); `ttclid` (tiktok); `epik` (pinterest); `twclid` (x); `li_fat_id` (linkedin); `sccid`
(snapchat, sent as `ScCid`); `rdt_cid` (reddit); `other` (other: the click ids of ChatGPT ads `oppref`, Taboola
`tblci`, Outbrain `dicbo`, AppLovin `aleid`, Yandex `yclid` and Yahoo `vmcid`).

## What each file is made from

| Plugin | Ad | Money |
|---|---|---|
| Prosper202 | `wp prosper202 export answers --file=PATH` | `wp prosper202 export money --file=PATH` |
| PixelYourSite (free) | The order's `pys_enrich_data`: one row for the last visit and one for the first. The `fbclid` in the order's `pys_fb_cookie`, or in Meta's own cookie when its own Meta purchase left the browser. Its Google Analytics 4 property, which only PixelYourSite feeds. | That property's purchase value less refunds. |
| Pixel Manager (free) | It writes no ad on the order. Its Google Analytics 4 property, which only Pixel Manager feeds. And, when its own purchase request for the order left the browser (a page view, or PixelYourSite's purchase heard by Pixel Manager's pixel, is not that), one row for each ad click id in that platform's own cookie on the page (`_gcl_aw`, `_gcl_gb`, `_fbc`, `_uetmsclkid`), as `exam-recorder.php` saw it: this assumes the ad platform then makes the match. | That property's purchase value less refunds. |
| WooCommerce | The order's `_wc_order_attribution_*`, when they say `utm`. It keeps no click id. | `orders.csv` is WooCommerce's. |

A Google Analytics 4 property's answer is the last ad click in that property by the browser that sent the
order's purchase event, within 90 days, read from its free daily BigQuery export (the query is in
PROTOCOL.md). That is more than the property's own reports show an owner.

`export-store.php` also writes `sent.csv` (`order_id,to,sender,requests`): the purchase requests each order's browser
sent, for the "no interference" check in PROTOCOL.md. The scorer does not read it.

`export-store.php` writes `orders.csv` and the three other plugins' answers in one pass, from the order
notes, the recorder's rows and the two Google Analytics files. PixelYourSite fills gaps from WooCommerce's
own notes; those answers count as PixelYourSite's.
