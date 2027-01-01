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
- At least **200 orders from Google ads in the reserved part** (the last 14 days); against a rival that is close,
  300 to 450. With fewer, `score.py` answers NOT ENOUGH DATA and says how many it needs. A smaller store runs
  longer and reserves more days (`split.py --days 42`, decided from the number of orders alone).
- Subscriptions, if renewals are to be judged: at least 5 renewals and 5 refunds in the reserved part.
- Access to: WordPress admin, WP-CLI or the host's terminal, the raw access log with whole visitor addresses, the
  Google Ads account. Access to the web server's settings is worth much: see the visitor number below.
- No other attribution or pixel plugin. Leave WooCommerce's own order attribution on: PixelYourSite reads it.

## What is fixed before the first day

Whoever runs the test can otherwise choose, afterwards, the weeks that suit one side. So before the start these are
written down and committed to this repository:

- what kind of store it is, which ads it runs, its host and what stands in front of it, and the three plugins' versions;
- the start, and the end: a date, or "when N orders from Google ads have been placed". Nobody looks at what a plugin
  answers to decide when to stop;
- how many days are reserved, and this folder's own version (the commit).

**Every test that was begun is published**, with its reason if it was stopped, begun again or ended in NOT ENOUGH
DATA. A new test counts new weeks only.

## What the store owner does

1. **Back up**, and make a staging copy. Do steps 2 to 4 on the copy first.
2. **Install and set up** the three plugins as below.
3. **Copy `exam-recorder.php`** to `wp-content/mu-plugins/`. It notes when each order was placed, its
   consent, and which purchase requests left the browser, in a table of its own. Without it Pixel Manager could
   hardly be judged at all, and an unpaid order placed again after a new ad could not be judged for anyone.
4. **Run the "no interference" check** below. Stop if it fails.
5. Repeat 2 and 3 on the live store. Write down the time all three were on, in UTC: that is the start.
6. **Turn on the access log** in the "combined" format, with the visitor number below where that is allowed. Switch
   off its rotation: many servers delete a log after two weeks. Keep every file for the whole test.
7. **Export Google's clicks** on the first day, then every four weeks, then three days after the end.
8. Change nothing for at least 28 days: no plugin updates, no new settings, no new consent banner. If something
   must change, note when; if it touches tracking, the test starts again. Do not point a campaign's bidding at either
   test pixel: they count many orders twice (see below).
9. At the end, **export, split and seal** (below), on the same day, in one go.
10. Delete the recorder, `private-orders.csv`, the log copies and the visitor number when the result is published.

## Settings, the same care for each

Give each plugin **its own** ids. With shared ids Meta and Google would count every order twice.

**The ads themselves.** PixelYourSite and WooCommerce keep UTM tags, not click ids, so without tags they could not
name an ad at all. Set this final URL suffix on the Google Ads account (it changes no bid and restarts no review
of a page; PixelYourSite reads `gadid`):

    utm_source=google&utm_medium=cpc&utm_campaign={campaignid}&utm_content={creative}&gadid={creative}

The other platforms, each in its own "URL parameters" or "final URL suffix" field:

| Platform | Suffix |
|---|---|
| Meta | `utm_source=facebook&utm_medium=paid_social&utm_campaign={{campaign.name}}&utm_content={{ad.name}}&utm_id={{campaign.id}}&fbadid={{ad.id}}` |
| Microsoft | `utm_source=bing&utm_medium=cpc&utm_campaign={CampaignId}&utm_content={AdId}&bingid={AdId}` |
| TikTok | `utm_source=tiktok&utm_medium=paid&utm_campaign=__CAMPAIGN_ID__&utm_content=__CID__&utm_id=__CAMPAIGN_ID__` |

- Not Google's line with `utm_source=bing`: Microsoft's list has no `{creative}`. An import from Google Ads brings it
  along, so look. Auto-tagging (`msclkid`) on; Microsoft's **UTM** auto-tagging off, or every `utm_` name is there twice.
- TikTok: "Auto-attach" off, for the same reason. In an upgraded Smart+ campaign write `__ADID_V2__` for `__CID__`.
- PixelYourSite reads `gadid`, `fbadid` and `bingid`; it has no such name for TikTok and uses the `utm_` values.

Where each of these is explained, read at the turn of 2026 to 2027:

| Parameter | Page |
|---|---|
| Google `{campaignid}`, `{creative}` ("a unique ID for your ad"; not offered for Performance Max) | support.google.com/google-ads/answer/6305348 |
| Google's final URL suffix, put at the end | developers.google.com/google-ads/api/docs/ads/upgraded-urls/serving-url-rules |
| Meta `{{campaign.name}}`, `{{campaign.id}}`, `{{ad.name}}`, `{{ad.id}}` (names as they were when first published) | developers.facebook.com/documentation/ads-commerce/instagram/ads-api/guides/url-tags-for-tracking |
| Microsoft `{CampaignId}`, `{AdId}` ("the numeric ID of the displayed ad") | help.ads.microsoft.com/#apex/3/en/56799/2 |
| Microsoft's final URL suffix; its click id, on unless switched off; its UTM auto-tagging | the same help, 56925 and "Auto-tagging"; source: github.com/MicrosoftDocs/Advertising, `msa-help/hlp_BA_CONC_UpgradeURL_FinalURLSuffix.md`, `hlp_BA_PROC_MicrosoftClickID.md`, `hlp_BA_CONC_AutoTag.md` |
| TikTok `__CAMPAIGN_ID__`, `__CID__` (the creative), `__ADID_V2__` | ads.tiktok.com/resources/help/article/track-offsite-web-events-with-utm-parameters |
| TikTok's URL parameters and "Auto-attach" | ads.tiktok.com/resources/help/article/how-to-add-url-parameters-to-your-website-url-in-tiktok-ads-manager |
| TikTok's click id `ttclid`, added to the end | ads.tiktok.com/help/article/tiktok-click-id |

**After the first day, look at one real landing of each platform in the access log.** A name left as `{creative}` or
`__CID__`, or there twice, means that line is not set as above.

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
4. Compare `sent.csv` of both runs, which lists the purchase requests each order's browser sent, by receiver and, for
   Meta, by sender. For every order, in both runs, each of these is there once: PixelYourSite's purchase in its own
   Meta pixel and one in its own Analytics property; Pixel Manager's in its own Meta pixel, its own Analytics property,
   its Google Ads conversion and its Microsoft tag. One missing or twice is interference, and the test does not start.
   With the amounts in the network panel of two orders in each run.

   **Besides these there is one stray Meta purchase per order, and it is no fault.** Both rivals use Meta's
   `fbq('track')`, which reaches every pixel on the page, so whichever speaks last is also heard by the other's pixel:
   `pixelmanager` in PixelYourSite's pixel or the other way round, as the page happened to load. It is there with the
   two rivals alone. It changes no answer: `export-store.php` lets each answer only for a purchase it sent itself, and
   nothing in the exam is read from Meta's own reports, where that pixel then counts the order twice.
5. Turn the other two off and place the ten orders with Prosper202 alone. Its answers and money must be the same
   as in step 2.

Also read Prosper202's code for these, which would change a rival's result: writing or clearing a cookie named
`sbjs_*`, `pys*`, `last_pys*`, `_pmw*`, `_fbc`, `_fbp`, `_gcl_*` or `_uet*`; writing an order note named
`_wc_order_attribution_*`, `pys_*`, `_wpm_*` or `_pmw_*`; changing or redirecting a landing address; defining or
wrapping `gtag`, `fbq`, `dataLayer` or `uetq`; starting a PHP session; changing what pages a cache keeps. And for
these, which would be cheating: reading the cookie `examid`, the table `exam_recorder` or any of the exam's files.

**What the two rivals do to each other**, found while building this, and left as their makers ship it:
Pixel Manager turns on Google's `url_passthrough`, which adds the `gclid` to links inside the store. WooCommerce
then takes the next page for a new visit, and may replace the campaign it had noted with the word `google_cpc`.
PixelYourSite keeps its own first visit, which the scorer counts, so it does not lose by this.

## Recording who came from an ad

Any server's "combined" log format will do:

    1.2.3.4 - - [01/Mar/2027:11:59:00 +0200] "GET /?gclid=... HTTP/1.1" 200 5120 "https://www.google.com/" "Mozilla/5.0 ..."

- It must be the log of whatever answers the visitor **first**. Behind Cloudflare or a host's page cache, take that
  layer's log, with the visitor's address in it, or landings on cached pages are missing. `landings.py` says of how
  many orders the log shows the buyer: nearly all, or it is the wrong log.
- Whole addresses. A host that blanks the last digits of an address leaves nothing to tie.
- Landings nobody can tie to a buyer stay in the file with a blank buyer, and matter: see "in doubt" below.

**Let the server number its visitors, where the law allows it.** A log ties a landing to an order by the address and
browser the order was placed with. That breaks when a buyer changes networks between the ad and the order, as every
phone does that leaves the house. In the practice run it lost 61 of 419 orders after an ad; with a number it lost 12,
ten of them clicked on one device or in an app and bought elsewhere. Without a number the share of right ads also
comes out too high (98.3% there, where the truth was 95.7% and the number gave 96.7%), since the orders the log can
follow are the easier ones. Say in the result which it was.

The number is one more quoted field at the end of each log line, and a cookie no plugin reads. Tried with real
requests, on pages out of WP Super Cache and nginx's own cache, and with Complianz, which leaves the cookie alone:

Apache, for everybody from the first page on (`a2enmod usertrack`; the log format must be the one the site uses):

    CookieTracking on
    CookieName examid
    CookieExpires "18 weeks"
    LogFormat "%a %l %u %t \"%r\" %>s %O \"%{Referer}i\" \"%{User-Agent}i\" \"%{cookie}n\"" exam

nginx, the same: `userid on; userid_name examid; userid_expires 120d;` and `"$uid_got$uid_set"` at the end of the
`log_format`.

- **Set it in the outermost layer.** A cache in front that keeps a page with its `Set-Cookie` hands one number to
  everybody. `landings.py` drops a number that several browsers share on one day, and says so.
- **On a store that must ask first**, give the number only after the "yes". It then comes too late for the landing
  itself, so `landings.py` gives it back to what the same address and browser asked for in the half hour before. The
  practice run then lost 15. Buyers who refused or did not answer get no number, and are in no share anyway. With a
  banner that uses the WP Consent API, in Apache (`CookieName` must stand inside):

      <If "%{HTTP_COOKIE} =~ /wp_consent_marketing=allow/">
        CookieTracking on
        CookieName examid
      </If>

  and in nginx, whose `userid` knows no condition (`"$exam_number"` at the end of the `log_format`; repeat the
  `add_header` in every `location` that has one of its own):

      map "$cookie_wp_consent_marketing:$cookie_examid" $exam_number { default $cookie_examid; "allow:" $request_id; }
      map "$cookie_wp_consent_marketing:$cookie_examid" $exam_cookie { default ""; "allow:" "examid=$request_id; Path=/; Max-Age=10368000; HttpOnly; SameSite=Lax"; }
      add_header Set-Cookie $exam_cookie;

- Where neither is possible, leave it out.

**When an address names something twice, the last one that was filled in counts.** The platforms add to the end:
TikTok shows `?a=b` becoming `?a=b&ttclid=...`, Microsoft adds its suffix and `msclkid` after what is there, and Google
puts the suffix at the end too. None of those pages says what a repeated name means. WordPress reads the last: `$_GET` and
`add_query_arg()` were asked. A blank or a placeholder nobody filled in (`{creative}`, `__CID__`) names nothing, so the
one before it counts. `landings.py` and `ga4-answers.sql` do the same, and a test compares them.

## Orders in doubt, and consent

- **In doubt.** A plugin names, by its click id, an ad click the log has but ties to nobody, and which came after the
  last ad the log knows of that buyer, if it knows one. Then the plugin may be right and the log blind, or the plugin
  took a stranger's click. The order is unknown, for every plugin, whichever of them named it. A plugin must not be
  able to hide its mistakes that way, so the verdict is reached twice, with those orders left out and with the log's
  word taken for them, and where the two differ it is NOT ENOUGH DATA. Many such orders mean: the log is not good
  enough; set the visitor number.
- **Consent** is that of the browser the order was placed with, as the recorder noted it: `refused`, or `unanswered`
  when a banner stood there and nobody answered it. Where the store must ask first neither is a yes, so both groups
  are in no share, for every plugin; an ad named all the same is shown, a refusal apart from silence. It is not a win
  and not proof of a breach: the yes may have been given in another browser, which no record here shows. The one sign
  of it, a yes with another order of the same buyer, is shown beside it.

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
    wp prosper202 export answers --file=$HOME/exam/answers_prosper202.csv
    wp prosper202 export money --file=$HOME/exam/money_prosper202.csv
    EXAM_KEY=$(cat key) GA4_PIXELYOURSITE=~/ga4-pixelyoursite.csv GA4_PIXELMANAGER=~/ga4-pixelmanager.csv \
      wp eval-file export-store.php ~/exam
    python3 landings.py --orders private-orders.csv --host shop.example --host www.shop.example \
      --since 2027-03-01T08:00:00Z --out landings.csv /var/log/apache2/shop-access.log*
    cp ~/clicks.csv .

Prosper202 goes first, so that it cannot have read what the store or the others say.

**Customers' details.** `orders.csv` holds no name, address or email: a buyer is a keyed hash of the email, and the
key stays on the owner's machine, so nobody else can test a guessed email against it. `private-orders.csv` holds
network addresses and browsers; only `landings.py` reads it. `split.py` refuses files that hold an email address.
Look through the UTM columns once for anything else personal.

## Split, seal, open once

    python3 split.py seal ~/exam --start 2027-03-01T08:00:00Z --tuning ~/tuning --sealed ~/reserved.zip --seal ~/reserved.sha256

- `--start` is the moment all three were on, as `--since` above. Orders and landings from before it are in neither
  part, and the test is as long as from there to its last order.
- The orders placed in the last 14 days are reserved (`placed_at` in FORMAT.md). Everybody who placed one is reserved
  with them: their earlier orders go to **neither** part, so no buyer is in both. Earlier clicks by those buyers go
  with the reserved part, because an order's ad may be up to 90 days old.
- **Never run `score.py` on `~/exam`.** It holds the reserved orders in the open. Once the seal is made, keep it with
  `reserved.zip`, away from whoever tunes, or delete it.
- `~/tuning` may be used to find mistakes, in any plugin's reading as well as in Prosper202. A mistake found in how a
  plugin is read stays in the sealed files; it is published with the result.
- `~/reserved.zip` stays with the owner. **`reserved.sha256` is committed to this repository the same day**: it fixes
  the file and `score.py`, and names the version of every script that made the files. Anybody can compare those with
  this repository.
- Prosper202 may be fixed from the tuning part, but its answers for the reserved orders are those exported above.
  A fix that changes them needs new weeks.

When the tuning is finished, once:

    python3 split.py open ~/reserved.zip --seal ~/reserved.sha256 --to ~/final
    python3 score.py ~/final --json final.json

`open` refuses a changed file, a changed `score.py` and a second opening, and leaves a dated `.opened` note to commit.
Publish the whole output whatever it says, with the orders in doubt, the unknown ones and the sources shown apart.

## What counts as passing

`score.py` prints PASS only if, on the reserved part: Prosper202's share of right ads is higher than each rival's with
the 95% range of the paired difference above zero; at least 95% of judged orders carry the right ad; every order's
gross, refunds and net are right to the cent; and there were enough orders, refunds and renewals to say so.
Anything short of that is FAIL or NOT ENOUGH DATA.
