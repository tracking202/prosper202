# The real test: three plugins on one store

The question: on the same store, over the same four weeks or more, does Prosper202 match more orders to the
right ad than PixelYourSite (free) and Pixel Manager for WooCommerce (free), and is every refund and renewal
right to the cent? `score.py` holds the rules and they are fixed before any data is seen.

- The store's own order table is the truth about orders, refunds and renewals.
- For Google clicks, Google's own click record is the truth about the ad. Other sources are shown apart.
- Who came from an ad is read from the web server's log, which no plugin writes.
- An order that cannot be judged is "unknown". It is counted and shown, and nobody wins it.
- Orders made by scripts only find bugs. They are never part of this result.

## Which store will do

- WooCommerce with real customers, and Google Ads running all through the test with auto-tagging on.
- About **200 orders from Google ads in the reserved part** (the last 14 days). With fewer, `score.py` answers
  NOT ENOUGH DATA and says how many it needs. A smaller store runs longer and reserves more days
  (`split.py --days 42`, decided from the number of orders alone).
- Subscriptions, if renewals are to be judged: at least 5 renewals and 5 refunds in the reserved part.
- Access to: WordPress admin, WP-CLI or the host's terminal, the raw access log, the Google Ads account.
- No other attribution or pixel plugin. Leave WooCommerce's own order attribution on: PixelYourSite reads it.

## What the store owner does

1. **Back up**, and make a staging copy. Do steps 2 to 4 on the copy first.
2. **Install and set up** the three plugins as below.
3. **Copy `exam-recorder.php`** to `wp-content/mu-plugins/`. It notes when each order was placed, its
   consent, and which purchase requests left the browser, in a table of its own. Without it Pixel Manager could
   hardly be judged at all, and an unpaid order placed again after a new ad could not be judged for anyone.
4. **Run the "no interference" check** below. Stop if it fails.
5. Repeat 2 and 3 on the live store. Write down the time all three were on, in UTC: that is the start.
6. **Turn on the access log** in the "combined" format and keep every file for the whole test.
7. **Export Google's clicks** on the first day, then every four weeks, then three days after the end.
8. Change nothing for at least 28 days: no plugin updates, no new settings, no new consent banner. If something
   must change, note when; if it touches tracking, the test starts again.
9. At the end, **export, split and seal** (below), on the same day, in one go.
10. Delete the recorder, `private-orders.csv` and the log copies when the result is published.

## Settings, the same care for each

Give each plugin **its own** ids. With shared ids Meta and Google would count every order twice.

**The ads themselves.** PixelYourSite and WooCommerce keep UTM tags, not click ids, so without tags they could not
name an ad at all. Set this final URL suffix on the Google Ads account (it changes no bid and restarts no review
of a page; PixelYourSite reads `gadid`):

    utm_source=google&utm_medium=cpc&utm_campaign={campaignid}&utm_content={creative}&gadid={creative}

Meta: `utm_source=facebook&utm_medium=paid_social&utm_campaign={{campaign.name}}&utm_content={{ad.name}}&utm_id={{campaign.id}}`.
Microsoft: auto-tagging on, and the same suffix as Google with `utm_source=bing`.

| Plugin | Setting |
|---|---|
| PixelYourSite | Own Google Analytics 4 property. Own Meta pixel **with** a Conversions API token: without one it keeps no Meta click on the order. WooCommerce: "save data to orders" on. Consent: its WP Consent API or banner integration on, where the store has a banner. Everything else as installed. |
| Pixel Manager | Own Google Ads conversion action (set as *secondary*, so bids do not change) with its label. Another Google Analytics 4 property. Another Meta pixel. Own Microsoft tag if Microsoft ads run. Consent mode on where the store has a banner. Everything else as installed. |
| Prosper202 | As installed. Connect Google's click record if the version has it. |
| Both Analytics properties | Link each to BigQuery with the daily export on day one: the export does not reach back. Data retention 14 months. BigQuery's free sandbox deletes tables after 60 days; for a longer test turn billing on (this volume is inside the free allowance) or save the query's result before then. |

## Proving they do not change each other's results

On the staging copy, with the same buyer steps each time (an ad address with a made-up `gclid` and the suffix
above; a product; the checkout; "order received" left open for ten seconds):

1. Switch on PixelYourSite and Pixel Manager only. Place ten orders: five on the classic checkout, five on the
   block checkout, and refund two. Run `export-store.php`.
2. Switch Prosper202 on as well. Place the same ten orders. Export again.
3. Compare `answers_pixelyoursite.csv`, `answers_pixelmanager.csv` and `answers_woocommerce.csv` of both runs,
   order by order: the same columns filled, each naming its own order's ad. Any difference that is not an id or a
   time is interference, and the test does not start.
4. In the browser's network panel, both runs send the same purchase requests, once each: one per Analytics
   property, one per Meta pixel, one Google Ads conversion.
5. Turn the other two off and place the ten orders with Prosper202 alone. Its answers and money must be the same
   as in step 2.

Also read Prosper202's code for these, which would change a rival's result: writing or clearing a cookie named
`sbjs_*`, `pys*`, `last_pys*`, `_pmw*`, `_fbc`, `_fbp`, `_gcl_*` or `_uet*`; writing an order note named
`_wc_order_attribution_*`, `pys_*`, `_wpm_*` or `_pmw_*`; changing or redirecting a landing address; defining or
wrapping `gtag`, `fbq`, `dataLayer` or `uetq`; starting a PHP session; changing what pages a cache keeps.

**What the two rivals do to each other**, found while building this, and left as their makers ship it:
Pixel Manager turns on Google's `url_passthrough`, which adds the `gclid` to links inside the store. WooCommerce
then takes the next page for a new visit, and may replace the campaign it had noted with the word `google_cpc`.
PixelYourSite keeps its own first visit, which the scorer counts, so it does not lose by this.

## Recording who came from an ad

Any server's "combined" log format will do:

    1.2.3.4 - - [01/Mar/2027:11:59:00 +0200] "GET /?gclid=... HTTP/1.1" 200 5120 "https://www.google.com/" "Mozilla/5.0 ..."

- It must be the log of whatever answers the visitor **first**. Behind Cloudflare or a host's page cache, take that
  layer's log, with the visitor's address in it, or landings on cached pages are missing.
- A log ties a landing to an order by the address and browser the order was placed with. That breaks when a buyer
  changes networks, and two phones of one model on one mobile network look the same. So where the law allows it
  without asking, let the server number its visitors, and add that number as one more quoted field at the end:
  Apache `mod_usertrack` (`CookieTracking on`, `CookieName examid`, `CookieExpires "18 weeks"`, log `\"%{cookie}n\"`),
  nginx `userid on; userid_name examid; userid_expires 120d;` (log `"$uid_got$uid_set"`). No plugin reads it. On a
  store that must ask first, set it only after consent, or leave it out.
- Landings nobody can tie to a buyer stay in the file with a blank buyer. They decide nothing.

## Google's click record

`google-clicks.js` runs inside Google Ads (Tools, Bulk actions, Scripts) and puts `clicks.csv` in Google Drive. It
asks, one day at a time, for the last 90 days:

    SELECT click_view.gclid, click_view.ad_group_ad, campaign.id, campaign.name, ad_group.id, segments.date
    FROM click_view WHERE segments.date = '2027-03-01'

Google keeps 90 days, so export at the start, every four weeks and three days after the end (late rows). Join the
exports: `(head -1 clicks-1.csv; tail -q -n +2 clicks-*.csv | sort -u -t, -k1,1) > clicks.csv`. If the script finds
nothing on an account that has clicks, the same query works through the Google Ads API.

## Google Analytics

`ga4-answers.sql` runs once per property in BigQuery and gives each purchase the last ad click by that browser in
90 days. It is more generous than the property's own reports. Save the two results as `ga4-pixelyoursite.csv` and
`ga4-pixelmanager.csv`.

## Time added to the checkout, and hosts

`timings.py` times a **copy** of the store with no plugin, each alone and all three, in turn, and writes `timings.csv`:

    python3 timings.py --store https://copy.example --wp "wp --path=/var/www/copy" --product 123 --out timings.csv

`hosts.csv` is filled by hand, one row per host and plugin: install, activate, one order on each checkout, one refund,
then `runs`, `fails` (and why) or `not_tried`.

## Export

On one day, in this order, with no order edited between the first and the last command:

    mkdir -m 700 ~/exam && cd ~/exam
    python3 -c "import secrets; print(secrets.token_hex(32))" > key        # never leaves this machine
    EXAM_KEY=$(cat key) GA4_PIXELYOURSITE=~/ga4-pixelyoursite.csv GA4_PIXELMANAGER=~/ga4-pixelmanager.csv \
      wp eval-file export-store.php ~/exam
    wp prosper202 export answers --file=$HOME/exam/answers_prosper202.csv
    wp prosper202 export money --file=$HOME/exam/money_prosper202.csv
    python3 landings.py --orders private-orders.csv --host shop.example --host www.shop.example \
      --since 2027-03-01T08:00:00Z --out landings.csv /var/log/apache2/shop-access.log*
    cp ~/clicks.csv .

**Customers' details.** `orders.csv` holds no name, address or email: a buyer is a keyed hash of the email, and the
key stays on the owner's machine, so nobody else can test a guessed email against it. `private-orders.csv` holds
network addresses and browsers; only `landings.py` reads it. `split.py` refuses files that hold an email address.
Look through the UTM columns once for anything else personal.

## Split, seal, open once

    python3 split.py seal ~/exam --tuning ~/tuning --sealed ~/reserved.zip --seal ~/reserved.sha256

- The orders placed in the last 14 days are reserved (`placed_at` in FORMAT.md). Everybody who placed one is reserved with them: their earlier orders go
  to **neither** part, so no buyer is in both. Earlier clicks by those buyers go with the reserved part, because an
  order's ad may be up to 90 days old.
- `~/tuning` may be used to find and fix mistakes, in any plugin's reading as well as in Prosper202.
- `~/reserved.zip` stays with the owner. **`reserved.sha256` is committed to this repository the same day**: it fixes
  the file and `score.py`.
- Prosper202 may be fixed from the tuning part, but its answers for the reserved orders are those exported above.
  A fix that changes them needs new weeks.

When the tuning is finished, once:

    python3 split.py open ~/reserved.zip --seal ~/reserved.sha256 --to ~/final
    python3 score.py ~/final --json final.json

`open` refuses a changed file, a changed `score.py` and a second opening, and leaves a dated `.opened` note to commit.
Publish the whole output whatever it says, with the unknown orders and the sources shown apart.

## What counts as passing

`score.py` prints PASS only if, on the reserved part: Prosper202's share of right ads is higher than each rival's with
the 95% range of the paired difference above zero; at least 95% of judged orders carry the right ad; every order's
gross, refunds and net are right to the cent; and there were enough orders, refunds and renewals to say so.
Anything short of that is FAIL or NOT ENOUGH DATA.
