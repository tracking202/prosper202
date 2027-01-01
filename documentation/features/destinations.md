# Destinations: conversions to your ad platforms, from your server

A destination is an ad platform Prosper202 sends each new conversion to,
from your own server, as the conversion is recorded. It is a conversions API
gateway that keeps the raw data where it is: the platform receives the
conversion, its value and its ids, and at most a SHA-256 hash of the
customer's email or phone, never the address or number itself.

Six destinations exist: **Google Analytics 4**, through its Measurement
Protocol; **Google Ads**, as click conversions through Google's Data
Manager API or the Google Ads API with your own OAuth client (gclid, wbraid
or gbraid, and optionally enhanced conversions for leads); **ChatGPT
Ads**, through OpenAI's Conversions API with a pixel id and a Conversions
API key; and **Meta**, **TikTok** and **LinkedIn**, through their
conversions APIs with an access token
([below](#meta-tiktok-and-linkedin)).

Set them up on **Setup › Destinations**, with `p202 destination`, or through
`/api/v3/destinations`.

## How a conversion travels

1. A conversion is recorded (pixel, postback, API, upload or a goal). In the
   same database transaction, it is queued once for every enabled
   destination of the account that takes its campaign. Only a paid sale is
   queued: a replayed postback is a duplicate, and a negative amount or a
   goal outcome tracked but not paid is not sent. A reversal (a refund) is
   queued as a correction for Google Ads and GA4 (see Refunds). A
   conversion deleted or replaced before it goes out is cancelled.
2. The minutely cron job (`202-cronjobs/index.php`, which every default
   deployment runs) sends what is due. A send that fails is tried again 1
   minute later, then 2, 4, … up to 6 hours apart, 21 tries over about three
   days, each wait shortened at random by up to a fifth. A platform that
   answers with a `Retry-After` is asked nothing for that long (6 hours at
   most). A
   platform that refuses the conversion outright, or an address the server
   never calls (private, loopback, metadata), fails it at once. A host name
   that does not resolve, or a `P202_WEBHOOK_ALLOW_NETWORKS` that does not
   parse, is tried again like a timeout.
3. Every row is in the destination's delivery log with its status, the
   number of tries, the platform's last answer and a summary of what was
   sent: the event, its value, currency and transaction id, the names of
   the mapped parameters, consent, and which identifiers went (client id,
   user id, hashed email or phone), never their values.

| Status | Meaning |
| --- | --- |
| `pending` | Waiting, or backing off after a failed try. A Google Ads row also waits, without using a try, for its click to be 6 hours old, for the destination to be connected to Google, and for you to fix what Google refused (access, the customer IDs or the conversion action). |
| `sent` | The platform accepted it. Through Google's Data Manager API that is not yet a yes: Google decides within a day, and one it does not count becomes `failed` then, with Google's reason. |
| `failed` | Tries ran out, or the platform refused it, or it was not sent (a GA4 event more than 72 hours old, a private address). `last_error` says which. It stays failed until you send it again. |
| `withheld` | Nothing was sent: the click was guessed, it looks like a bot and nothing confirmed the sale, or the visitor is held back (below). `last_error` says which. Never retried by itself, except one that waited for a visitor's yes and got it. |
| `cancelled` | The conversion or the destination was deleted before it went out. |

A destination you turn off queues nothing; what it had queued waits and goes
out when you turn it on again (a GA4 event by then more than 72 hours old
fails instead). A deleted destination's unsent rows are
cancelled, and its credentials erased.

## Seeing what failed, and sending it again

Under each destination, Setup › Destinations counts the last 7 days'
conversions by status and lists the commonest reasons the failed and
withheld ones were not sent. Each count opens the destination's **full
log**, filtered to that status and paged, where a conversion links to its
click in Conversion Logs.

- **Send again.** After you fix the cause (a token, an account, a
  conversion action, the privacy setting), *Send the N failed again* puts
  every failed conversion of the last 90 days back in the queue with all
  its tries; the log has the same button on each failed or withheld row. A
  withheld conversion is checked again, and withheld again if it is still
  held back. A conversion already sent is never sent twice. One held back
  because [its click looks like a bot](#a-click-that-looks-like-a-bot) has
  its own button, *real sale, send it*.
- **Send earlier conversions.** A new destination starts with the next
  conversion. *Send earlier conversions* queues the paid conversions of the
  last days you pick that its campaigns take and its log has no row for:
  up to 3 days for GA4 (it refuses an event more than 72 hours old), up to
  90 for Google Ads (which keeps the conversion it already holds, so one
  uploaded twice counts once).

Both take 5,000 conversions a press and say when more remain. The cron job
sends about 200 a minute for all destinations together, so the page says how
many were queued and about how long they take, and each destination shows
how many are still to send; reload the page to see the counts move.

## A click that looks like a bot

A conversion is withheld from every destination, and left out of the
[offline conversion files](offline-conversions.md), when both hold:

- its click has a bot or fraud verdict: the bot detector's, a known
  crawler's address range, or IPQualityScore's fraud score;
- nothing confirmed the sale: it came from a pixel, a landing page's script,
  an app, or a postback with no valid token or signature. A pixel's token is
  in the page it is loaded from, so it confirms nothing.

A sale confirmed by a postback with your token or signature, a payment
platform's verified notification, an API key, or an upload is sent: that is
evidence the verdict was wrong. When a confirmed report repeats a sale
already withheld (the same transaction id on the same click, at the amount
it stated or with none; or, with no transaction id, the click's one
conversion), the withheld one is sent.

A refund of a withheld sale waits for it: once the sale is sent, the refund
follows as below. A withheld sale that replaces one Google Ads already holds
does not change that order's value until it is confirmed. A refund of a sale
that was sent goes, whatever confirmed the sale.

A click filtered for any other reason (a repeat visit, your own address, your
IP list) is not a bot's, and its conversions are sent. A click filtered
before 1.9.79 has no reason on record, so its conversion is withheld and the
log says that nothing says why. One such click that converted before 1.9.80
reads as an ordinary click: that conversion erased its filter flag, and
nothing else had recorded it. A conversion recorded before 1.9.80 has no
record of what confirmed it, and on a bot's click counts as unconfirmed.

The log's reason begins `withheld: bot check`. If you know the sale is real,
press *real sale, send it* on its row (`p202 destination resend <id>
--delivery-id <n> --real-sale`, or `real_sale` in the API). Your other
destinations and the offline files take it from then on too; in another
destination's log it is sent again from there. *Not fraud* on a click, in
Visitors, also sends what its fraud score held back. Sending all the withheld
ones again checks them again and releases none of these.

Reports are not changed by any of this: a filtered click that converts counts
in them, with its revenue, as it always did.

## Editing a destination

*Edit*, under each destination, changes its name, settings, campaigns,
event parameters (GA4), per-campaign conversion actions (Google Ads),
consent signals and credentials. A credential left blank keeps the stored
one; a Google Ads destination stays connected unless you change its OAuth
client. Saving makes the conversions waiting for the destination due at
once.

## Refunds

A refund recorded against a sale (a reversal: a postback or API call with a
negative amount, a payment platform's refund) reaches each platform the way
the platform can take it.

| Platform | A refund before the sale goes | A refund after the sale went |
| --- | --- | --- |
| Google Ads, sent through the Data Manager API | The sale goes at its value net of the refund. | The sale's value becomes what is left after every refund so far. With nothing left it becomes 0, and Google still counts one conversion: this API takes none back. |
| Google Ads, sent through the Google Ads API | The sale goes at its value net of the refund. | The order's value is restated (a conversion adjustment): what is left after every refund so far, or the order retracted when nothing is left. |
| GA4 | The sale goes at its full value, then each refund as a `refund` event. | A `refund` event with the refund's amount, under the sale's `transaction_id`. |
| ChatGPT Ads, Meta, TikTok, LinkedIn | The sale goes at its expected kept value (below). | Nothing: none of them takes a refund. |

On every platform, a sale refunded in full before it goes is not sent
(`withheld`, "refunded in full").

A Google Ads conversion that still counts at zero can be uploaded at zero.
Through the Google Ads API, a replacement that reduces the counted value to zero is withheld for
reconciliation, because a zero restatement prevents later adjustments.

**Expected kept value.** ChatGPT Ads, Meta, TikTok and LinkedIn keep the
value a sale was sent at, so it goes at what it is expected to be worth: its
value net of the refunds so far, times one minus the share of a sale the
account expects refunded. That share is the destination's `refund_rate`
when you set one (*Edit* › *Expected refunds*, `--refund-rate`), else the
account's own, learned from its refunds: the average share of a sale
refunded, over its paid sales 60 to 420 days old (a sale's refunds are
taken as in once it is 60 days old). The learned share replaces 0 only when
a backtest on the account's own sales shows it would have predicted better:
it is fitted again at the start of each of the past twelve 30-day periods,
using the sales and refunds whose ledger ingestion dates fall on or before
that cutoff. A backdated refund begins informing the model when Prosper202
records it. Older rows without an ingestion date still count toward the
current estimate and measured outcomes. With fewer than 30 sales to learn
from, or a backtest it does not win, the share is 0 and a sale goes at its
value net of the refunds so far.

The calculation uses the configured share before rounding the kept value.
The edit form preserves the full share set by the API or CLI when you change
another field. Enter a new percentage with up to two decimal places to
replace it, or clear the field to use the account estimate.

**Corrections in the log.** A refund to Google Ads or GA4 is a delivery of
kind `correction` in the destination's log, under the refund's conversion
id. It waits while the sale waits to go, and is cancelled when the sale was
never sent there (nothing to correct). Google Ads takes an adjustment 24
hours after the conversion's upload and up to 54 days after the conversion,
so a newer one waits, and an older one fails with that reason. Each Google
Ads restatement uses the originally uploaded order ID and updates only that
purchase, even if another payment provider used the same receipt on the
click. The restatement carries the order's value at the moment it goes, so
of several refunds waiting together only the latest is sent. A waiting
refund is cancelled once a later send has carried the order's value. Deleting a
conversion or a refund of an order Google Ads holds, or a conversion
counting again, also restates the order (its correction row is under the
conversion whose change it carries). Google's answers: `CONVERSION_NOT_FOUND`
is retried (Google can take hours to hold a new upload), an order already
retracted counts as done for a retraction and fails a restatement (Google
restates no retracted order), a newer restatement already there counts as
done, and `CONVERSION_EXPIRED` fails.

Through the Data Manager API a correction is the sale's event again, with the
same transaction id and its value now. Google does not say which of two
events for one sale it reads last, so a correction waits until Google has
decided on the sale or on the correction before it (half an hour to a day),
rather than a fixed 24 hours. The 54-day limit holds here too: Google counts
an event whose transaction id it does not find as a new conversion, so an
older sale is left alone and the row says so. The log of a sale refunded in
full says it still counts as one conversion; to stop it counting, remove it
in Google Ads. When a sale counts again after that, its value is sent again.

If a sale changes while Google is accepting its upload, Prosper202 checks
the ledger again when it saves the receipt and queues the correction then.
The same check runs after a restatement. If the value changed again, the
queue sends the latest value or retracts the order. If a sale counts again
while Google is accepting a retraction, the queue marks the correction
withheld and asks you to reconcile the order in Google Ads. A retracted
order cannot receive another value. An empty or mismatched adjustment
receipt leaves the correction unconfirmed and eligible for retry.
A replacement keeps the original order through an import or the deletion
of an earlier sale when the adjustment receipt verifies that link. A new
payment provider with a separate receipt uses its own order ID.

GA4 refunds use the transaction ID of the exact `purchase` event Prosper202
sent. Custom events such as `generate_lead` do not qualify for a refund.
The original currency and client ID must still match. Older deliveries
without that recorded evidence require reconciliation. Refunds already sent
or awaiting confirmation still count against the original purchase even if
their ledger entries were deleted. A new refund is held if it would take
the total above the purchase amount or the currently recorded refunds.
When a backfill includes an older purchase, its existing refunds are queued
before the purchase is sent.

GA4 purchases and refunds use the reported currency's minor unit. For
example, a 1.005 KWD refund keeps all three fractional digits. Refunds
with more precision than the currency permits are held for reconciliation.
The worker compares previous deductions with the exact ledger total and
the purchase value originally sent.

If GA4 may have received a refund but its delivery cannot be confirmed, the
log marks that refund failed with an unconfirmed-delivery reason. Prosper202
will not resend it, including when the worker stops after recording the
handoff and before recording a response. A delivery blocked before this
handoff can still retry. Check the original GA4 stream before making a
manual correction. GA4 can count multiple refunds with the same transaction ID.
[Google Analytics refund deduplication](https://support.google.com/analytics/answer/16391665)

### GA4 refunds after a database restore

Before enabling automatic GA4 refunds, configure the same absolute
`P202_SERVER_STATE_DIR` on every worker and create a private `ga4-refunds`
subdirectory there. On the first installation only, run
`php bin/reconcile-ga4-refund.php initialize` to bind the empty directory
to this installation. Initialization also creates a private sibling directory
named `ga4-refund-proofs`. Each purchase has a receipt, a lock with its latest
digest and a separate copy of that digest in the proofs directory. Workers
check both installation markers and all three records before sending. Missing,
empty or stale records hold the refund for investigation.

Use persistent shared storage outside the web root with file locks, atomic
renames and support for syncing files and directories. Keep both directories
outside the database backup. Preserve the latest proofs independently of
receipt snapshots. Do not initialize a replacement volume for an existing
installation. If either directory might have rolled back, stop refund workers
or unmount the proofs directory before restoring. Reconcile the original GA4
stream and recover the latest matching records before resuming. Rolling back
both directories and the database together can erase all local evidence of
a handoff. A matching pair of old snapshots cannot rule out a duplicate.
Purchases and Google Ads adjustments do not require this directory.

The worker records a handoff before sending. A restored queue entry for an
already confirmed refund is marked sent without another request. An uncertain
handoff appears as a failed, unconfirmed delivery in the destination log.
Neither backfill nor Send again can repeat it. The records use hashed purchase
and reversal references, amount, currency and a unique attempt token. Retain
them as long as the purchase or any backup could be replayed.

To reconcile a specific unconfirmed delivery, stop all delivery workers first.
Use its account and delivery IDs from the destination log. On the server run
`php bin/reconcile-ga4-refund.php ACCOUNT DELIVERY show`. Check this
specific reversal against the original GA4 stream, including other partial
refunds on the same transaction. If delivery is uncertain, leave it held.
The command reads the latest attempt from shared storage, even when the
restored database references an older failure. Use the current receipt only
after verifying the outcome. A stale receipt cannot release a later attempt.

- For a confirmed delivery run `php bin/reconcile-ga4-refund.php ACCOUNT DELIVERY confirmed RECEIPT`.
- For a proven unsent refund run `php bin/reconcile-ga4-refund.php ACCOUNT DELIVERY unsent RECEIPT`.

Resume the workers. A released refund goes through normal consent, purchase,
currency, identifier and amount checks again before dispatch.

Not corrected: GA4 has no way to take back a purchase, so a sale deleted or
replaced after it went, or a refund deleted after it went, stays as GA4
counted it; and a conversion that replaces a sale already sent to GA4,
ChatGPT Ads, Meta, TikTok or LinkedIn is withheld rather than sent twice.

## Privacy and personal data

[What to put in your privacy policy](privacy-policy.md) lists what each
destination is sent, for your visitors; this section is the detail.

- **Only clicks the conversion named are sent.** A conversion whose click
  was found by its postback's or pixel's subid, an ad click id, an API call, an
  upload or a tracking cookie is sent; one whose click was guessed (the
  visitor id, or the latest click of the visitor cookie or the same IP address) or not recorded
  (stored before 1.9.79, or otherwise without a recorded method) is withheld, as the offline
  conversion files leave it out: a guess would teach the platform's bidding
  the wrong clicks.
- **A visitor who may be in Europe is sent to Google (GA4 and Google Ads)
  only when two things hold**: your privacy setting's consent switch
  is `disabled`, and
  their own yes is [recorded](consent.md#the-record) for that click, with
  no refusal or withdrawal beside it. A Google Consent Mode yes counts only
  when the tool granted `ad_user_data` as well as `ad_storage`. The yes comes
  from your consent tool or a `p202.consent()` call: under `disabled` the
  built-in banner does not ask by itself. What the destination states about
  consent sends none of them. The event then carries the yes that was
  recorded: `ad_user_data` as `granted`, and nothing about
  `ad_personalization`, which the yes does not cover (or `denied`, when the
  destination states that). A destination that states `ad_user_data` as
  `denied` still sends none of them. Under `eu`, the default for new
  accounts, they are held back whatever is recorded. GeoIP decides from the
  click's address; an address it cannot place counts as possibly European.
  A conversion held back because no yes was recorded is queued again when
  the visitor says yes on the page that click reached, and one already
  queued is not sent once they refuse or withdraw on that page; one already
  sent stays sent, and a withdrawal on a later click does not reach it.
  Records come only from a landing page
  ([Visitor consent](consent.md)): a consent cookie and a direct tracking link's
  `p202_consent=1` leave none, and neither does a later click of a visitor
  who answered on an earlier one, so those are held back. ChatGPT Ads, Meta, TikTok and LinkedIn have
  no field that states a visitor's consent to measurement (ChatGPT Ads'
  per-event `opt_out` is about personalisation only), so a visitor who may
  be in the EEA, the UK or Switzerland is never sent to them, whatever the
  setting.
- **Your privacy setting's consent switch** (Personal settings, *Ask for
  consent first*, `user_pref_privacy_consent`) applies on top: `all` sends no visitor; `eu`
  (the default for new accounts) sends only visitors placed outside Europe
  and the EU. The strictest of the install's and the account's setting
  applies.
- Refunds and adjustments follow the current regional and consent rules and
  are sent only when the original sale's destination target can be verified.
  Rotating credentials for the same target preserves corrections. Changing the
  Google account or action, or changing the GA4 stream, holds corrections for
  sales sent to the old target. A GA4 refund of a visitor who may be in
  Europe needs their recorded yes, as its sale does, and carries that yes;
  so does a change sent through Google's Data Manager API. An adjustment
  through the Google Ads API carries no consent signals, so there adjustments
  for those visitors are withheld whatever is recorded.
- **Hashed email and phone are off by default.** With *send hashed email
  and phone* on, the conversion's LTV customer email is trimmed and
  lower-cased (for gmail.com, dots and a `+tag` are dropped, as Google
  does) and hashed with SHA-256 on your server; a phone number is hashed
  only in E.164 form (`+` and the country code). For ChatGPT Ads the email
  is only trimmed and lower-cased and the phone is hashed as its digits
  without the `+`, as OpenAI hashes them, and the visitor's IP address is
  sent too, only when the campaign captures identity, the visitor did not
  refuse consent (`p202_consent`), and the click stored the address
  unmasked (a masked address names a network, not the visitor). On the same
  terms the browser reference OpenAI's pixel set on your landing page
  (its `__obref` cookie, [kept with the click](chatgpt-ads.md#4-put-openais-pixel-on-your-landing-page))
  goes as `user.obref`, unchanged. The raw
  values are never written to the queue, the log or an error. Hashes your own
  server sends with the sale (`hashed_email` and `hashed_phone` on
  [`POST /conversions`](../api/10-conversions.md#hashed-email-and-phone)) go
  beside the customer's under the same switch.
- **How much of the IP address goes** is each destination's own *IP
  address* setting (`ip_address`): `full` (the default) sends it as the
  click stored it, `truncated` (*Network only*) sends only its network (an
  IPv4 address's /24, an IPv6 one's /48), `none` sends no address. A
  network names no visitor, so it never counts as an identifier a platform
  requires: a Meta, TikTok or LinkedIn event whose only customer field
  would be the network (beside the browser) fails unsent and says so, and
  a platform may match fewer sales on it than on the whole address. It applies wherever an
  address is sent: ChatGPT Ads, Meta, TikTok and LinkedIn, and only on the
  terms above. GA4 and Google Ads are sent no IP address at all; what
  Google learns of an address comes from its own tag in the visitor's
  browser, not from Prosper202.
- **A visitor who refused consent is sent to no ad platform.** When a
  visitor refuses (`p202_consent` with any value but `1`, or a browser
  that sends Global Privacy Control, `Sec-GPC: 1`, with a click or with a
  conversion pixel it loads), none of their
  conversions goes to GA4, Google Ads, ChatGPT Ads, Meta, TikTok or
  LinkedIn, as a destination or in
  an [offline conversion file](offline-conversions.md) (the download, the
  API, `p202 conversion offline-export` and the fetch URL a platform pulls):
  not the event, not the click's ids (`gclid`, `msclkid`, `oppref` and the
  rest), not user data. A destination's delivery is still listed, as
  *withheld*, with the reason "the visitor refused consent", and sending it
  again checks again and withholds it again; a file counts it as left out
  (`refused_consent`). Your own reports still count the conversion, and the
  conversion log and its CSV keep what they always kept, the request's IP
  address and user agent included: the rule is about what is sent to an ad
  platform, not what your install records.

  A refusal belongs to the click it came with, and counts when it arrives.
  It holds for the click from then on: no conversion credited to that click
  is sent, whichever visit it credits and whichever request recorded it, so
  a later request that carries no `p202_consent`, or `1`, a later visit of
  the same click that consents (a click-through in a later second) and a
  later conversion that consents do not give it back. The worker checks
  for a refusal again just before handing off the outbound request.
  If a refusal is already recorded at that point, the worker withholds the
  conversion. A new click starts fresh even for the same person. A refusal
  arrives:
  - on a visit of the click: the tracking link, a click through a rotator,
    or the landing page's pageview when the page calls
    `p202.consent(false)` before it (called after the pageview, the refusal
    reaches the server with the page's next pageview, or with a pixel that
    carries it);
  - on a conversion's own request: a conversion pixel (`px.php`,
    `gpx.php`, `upx.php`), a postback (`pb.php`, `gpb.php`) that passes on
    the visitor's `p202_consent=0`, or an `event=` on one of them, whether
    or not the event reaches a goal. It refuses the click, so the
    click's other conversions are withheld too. A repeat of the same
    conversion or event that refuses (a reloaded thank-you page) refuses it
    and its click from then on, also when it records nothing more (a click
    that converted already, and a request with no transaction id); a repeat
    that consents does not undo a refusal. A request recorded later from the
    inbound log keeps the answer it arrived with (the log keeps
    `p202_consent` as given or not; a row logged by an earlier version,
    a 1.9.80 build before this was added included, did not keep it and
    is recorded as a refusal);
  - on a conversion a replacing one goes by: on a campaign that pays the
    latest conversion, a sale that replaces a refused one is withheld too,
    and a goal conversion written again (a re-evaluation, a replay) keeps
    its event's refusal.

  A refusing request whose conversion or event is refused (an amount no
  conversion can hold, a reversal with no sale to reverse, an event id
  reused with other content, a click past its event cap) records nothing,
  and its click is refused all the same: the visitor's answer stands
  whatever the sender got wrong. A pixel answers its image either way. A
  request that names no click of your account (one not found, another
  account's, or a postback naming a campaign the click never visited)
  refuses nothing, since it names no click of yours to refuse.

  What cannot carry a refusal, and so reads as consent given: a conversion
  sent with the API (`POST /conversions`) and goal events sent with the API
  or by an app (there is no field for it), a CSV or SubID import, a payment
  provider's notification or webhook, and an Android app install.
  Conversions and clicks recorded before the 1.9.80 upgrade, and in the
  time between deploying 1.9.80 and running its upgrade, carry no stored
  refusal either. A campaign whose identity capture is off is not a refusal:
  its conversions are sent, without the visitor's address.

  Your traffic sources follow the same rule (since 1.9.80): a refused
  visitor's conversion fires none of the traffic source's pixels (image,
  iframe, script, raw markup, the Meta Purchase pixel) and sends none of its
  server-to-server postbacks, from a conversion's own pixel or postback, a
  goal reached by an event, or a [PurLink](purlinks.md). The postbacks are
  still listed, as *withheld* with the reason, where the outbox shows them
  (`GET /apps/notifications`, the app's Notifications panel); one
  queued before a refusal arrived on a later visit of the click is withheld
  when its turn comes, while one already sent stays sent and a retraction of
  it still goes. A goal's notice says `consent_withheld`, and Conversion
  Logs and their CSV (`held_back_for_consent`) mark the conversion. A
  simple landing page's Bot202 Facebook Pixel Assistant events are not sent
  for a click whose refusal is kept, either: one made on the Google Ads
  tracking template's hit the page takes its click from, or on an earlier
  visit, holds them back though the page's own request names no
  `p202_consent`.

  What it does not cover: the conversion webhooks (Event Bridge
  `conversion.recorded`, the LTV webhooks) that go to endpoints you set still
  carry a refused visitor's conversion, with its click id and the request's
  IP address, since they reach you, not an ad platform.
- **Consent signals** (`ad_user_data`, `ad_personalization`) are what you
  state, per destination, for visitors placed outside Europe. For a visitor
  who may be in Europe they come from that visitor's recorded yes, as
  above, never from what you state. Hashed data (and `user_id`) go only
  when `ad_user_data` is unstated or `granted`.
- Credentials (the GA4 API secret; the Google Ads OAuth client secret,
  refresh token and any developer token) are stored encrypted (AES-256-GCM, bound
  to the destination) and are never shown again. Every error stored or shown
  has them replaced by `…`.

## Google Analytics 4

You need the web stream's **Measurement ID** (`G-…`) and a **Measurement
Protocol API secret**: GA4 Admin › Data streams › your stream ›
Measurement Protocol API secrets › Create.

Each conversion is sent as one event, `purchase` unless you name another,
with `value`, `currency` (the one the conversion recorded) and `transaction_id` (the network's
transaction id, else `P202-<conversion id>`, so GA4 counts a purchase it
receives twice once), at the conversion's own time. The value is the
sale's full amount; each refund follows as a `refund` event (see Refunds).
A conversion that replaces an earlier one on the same click (a campaign
that pays the latest conversion, or a newer revenue upload) is sent with
the transaction id of the first one it replaced; once that one was sent,
the replacing one is withheld, because GA4 keeps the purchase it received
first. Delivery is at least once: a send whose result could not be
recorded (a crash mid-run) is sent again, and only `purchase` events are
de-duplicated by GA4 on `transaction_id`, so a custom event name can count
such a conversion twice.

| Setting | |
| --- | --- |
| `client_id_source` | GA4 joins an event to a browser session only through the `_ga` client id. Prosper202 does not see that cookie, so either your landing page passes the id on a click variable (`c1`–`c4`) or Prosper202 sends `p202.<click id>` (`click`, the default), which records the conversion and its value but not the session's source. |
| `user_id_source` | `customer` sends `p202c.<customer id>`, the LTV customer's Prosper202 id, as `user_id`, only with hashed user data on and `ad_user_data` not denied. Never the customer's own reference, which can be an email address. |
| `params` | Extra event parameters, each from a click field: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `keyword`, `c1`–`c4`, `campaign_id`, `click_id`. They carry whatever your links put in those fields, up to 100 characters, whatever the hashed-data and consent settings, except a value that looks like an email address or a phone number ([below](#values-left-out-of-ga4)). Do not map a field that holds other personal data, such as a name. |
| `campaign_ids` | Only these campaigns' conversions; empty for every campaign. |

### Values left out of GA4

Google Analytics may not be sent an email address or a phone number, and some
traffic sources put one in a link. Each mapped value is checked whole, before
it is cut to 100 characters, and again as each round of URL and HTML decoding
leaves it. One that looks personal is left out and the rest of the event is
sent. The log says so (`sent without lead (it looks like an email address)`),
and the delivery's `summary` lists it under `left_out` as `email` or `phone`,
never the value. When the click variable you picked for the GA client id
looks personal, the conversion fails unsent and the log says which variable.
A refund carries no mapped value, and its client id is checked the same way.

| Read as | |
| --- | --- |
| Email | `name@domain.tld` anywhere in the value, in any case or encoding; also a value of 150 or more characters that ends in `name@…`, which storage may have cut. A file name such as `logo@2x.png` reads as one too. |
| Phone | `+` or `tel:` and 8 to 15 digits, with or without separators; a value that is a space and 10 to 15 digits (a `+` in a link arrives as a space); a North American number as `(212) 555-0143`, `212-555-0143`, `212.555.0143` or `1 212 555 0143`. |

A number written as digits alone is **sent**, whatever its length: nothing
tells `12125550143` from a campaign or ad id. So are a national number of
another country (`020 7946 0958`), an address spelled out (`jane at example
dot com`) or in base64, and names. If a link can carry one of those, do not
map its field. A Google Ads customer ID written with its dashes can read as a
phone number: write it without them.

Two values are not checked: the network's transaction id, sent as
`transaction_id`, and event parameter names, which you type.

GA4 takes events up to 72 hours old, so a conversion still unsent after that
fails with that reason.

**Test it**: *send test* (or `p202 destination test <id>`) posts a made-up
purchase to GA4's validation endpoint (`/debug/mp/collect`), which checks it
and records nothing in your property, and shows what GA4 found wrong. It checks
the event, not the API secret, and the regular endpoint answers "accepted"
even for an event it drops: after a test, confirm the first real conversions
in GA4's Realtime report.

## Google Ads

Each conversion goes to one Google Ads account as a click conversion,
straight from your server to Google with your own OAuth client: nothing
passes through Tracking202.

### Which of Google's two APIs

Google takes conversions through two APIs, and a destination sends through
one of them (*Send through* on Setup › Destinations, `--google-api`, the
setting `google_api`):

| | Data Manager API (`data_manager`) | Google Ads API (`google_ads`) |
| --- | --- | --- |
| Who can use it | Any Google Cloud project | Only a project or developer token that uploaded click conversions between 17 December 2025 and 15 June 2026. Google refuses the others (`CUSTOMER_NOT_ALLOWLISTED_FOR_THIS_FEATURE`). |
| Turn on in Google Cloud | *Data Manager API*, and *Google Ads API* to pick the account and action by name | *Google Ads API* |
| Developer token | Not used to send | Optional: Google no longer reads it |
| Google's answer | Taken at once, decided within a day | At once |
| A partial refund | The sale's value is changed | The sale's value is changed |
| A sale refunded in full | Its value becomes 0, and it still counts as one conversion | The conversion is taken back |

**If you are setting this up now, use the Data Manager API**: it is what a
new destination uses. Only one made with `p202 destination create` or the
API with a developer token, and without naming an API, uses the Google Ads
API. **If your
destination already sends**, leave it: one made by an early build of 1.9.80 stays on the
Google Ads API and nothing changes. If its conversions wait with
`CUSTOMER_NOT_ALLOWLISTED_FOR_THIS_FEATURE`, switch it:

1. In the Google Cloud project of your OAuth client, enable the **Data
   Manager API**.
2. On Setup › Destinations, edit the destination and set *Send through* to
   the Data Manager API (`p202 destination update <id> --google-api
   data_manager`).
3. Connect Google again. The earlier connection did not ask for the Data
   Manager permission, so the status is `needs_authorisation` until you do.
   Allow every permission Google lists.

What waited then goes. A refund of a sale goes through the API the sale went
by, whichever the destination uses now.

### What you need

1. **The API turned on**: in Google Cloud Console, *APIs & Services ›
   Library*, enable the **Data Manager API**, and the **Google Ads API**
   beside it, which lists your accounts and conversion actions so they can be
   picked by name. Until Google gives a new project access to the Google Ads
   API for real accounts, those lists can come back refused; type the IDs
   instead, and conversions are sent all the same.

   A **developer token** is optional. If you have one, it is in your
   manager account's **Admin › API Center**.
2. **An OAuth client** in Google Cloud Console, in the same project:
   - *OAuth consent screen*: set it up (Internal for a Workspace
     organisation, otherwise External) and **publish it to production**: a
     client left in *Testing* gets refresh tokens that Google expires after
     7 days, and the destination then waits for you to connect it again.
   - *Credentials › Create credentials › OAuth client ID*, type **Web
     application**. Under *Authorised redirect URIs* add this install's
     callback exactly as Setup › Destinations shows it, for example
     `https://track.example.com/tracking202/setup/destination-oauth.php`
     (it is also in the answer of `p202 destination connect`). Copy the
     client ID and secret.
3. **A conversion action** for uploads: *Goals › Conversions › New
   conversion action › Import › other data sources or CRMs › Track
   conversions from clicks*. For hashed email and phone, turn on *enhanced
   conversions for leads* and accept the customer data terms in *Goals ›
   Settings*.

The account and the conversion action are picked on Setup › Destinations
after you connect; their IDs are needed only for the CLI and the API: the
customer ID of the account the conversions go to (`123-456-7890`, top of
Google Ads), the manager's ID as the login customer ID when you reach the
account through a manager, and the conversion action's ID, the number after
`ctId=` in its address.

### Connect it

On Setup › Destinations, *Add Google Ads* takes a name and the OAuth
client's ID and secret (*Advanced* has *Send through* and the developer
token), and sends you straight to Google to
allow access to your Google Ads account. Back on the page, the destination
lists the accounts that Google user can open, each with the manager it is
reached through, if any: pick the one the conversions go to, then its
conversion action from the account's enabled actions that take uploaded
clicks. One account or one action is picked for you to confirm. Until both
are set the status is `needs_account` and conversions wait, using none of
their tries. *change account or action* on a working destination opens the
same lists. The lists are read from Google when the page shows them and are
not stored; if Google refuses, the page says what it answered, and the IDs
can be typed under *Advanced* when adding, or set with `p202 destination
update`.

A destination whose account and action were picked shows their names in
the list, with the IDs beside them.

From the CLI: `p202 destination create --type google_ads --name Search
--credentials-file google-ads.json`, then `p202 destination connect <id>`
(open the address it prints, in a browser signed in to Prosper202 as the
same user, within 10 minutes), then `p202 destination pick <id> --account
"Online Store" --action "Purchase"`. `p202 destination accounts <id>` and
`p202 destination conversion-actions <id>` list what there is to pick; with
one account and one action, `pick <id>` alone takes both. `--customer-id`,
`--login-customer-id` and `--conversion-action` still set the IDs directly.
The API has the same three as `GET /destinations/{id}/google-ads/accounts`,
`GET …/google-ads/conversion-actions` and `POST …/google-ads/pick`.

A connected Google Ads destination with an account picked can also take
Geo Confidence's calls (Analyze › Geo Confidence): its *Apply to Google Ads*
panel previews and writes location bid adjustments and exclusions to one of
the account's campaigns. See "Writing the calls to a Google Ads campaign" in
the reports API documentation (`documentation/api/11-reports.md`). Google asks you to allow access to your Google Ads
account and sends you back to the callback, which stores the refresh token.
Until then
the destination's status is `needs_authorisation` and its conversions wait
as `pending`, using none of their tries; connecting makes them due at once.
Access tokens are minted from the refresh token for each run and never
stored. If Google later refuses the refresh token (revoked, expired, or the
client changed), the destination's conversions wait again and the log says
to connect it again. New credentials with the same OAuth client ID keep the
connection; another client ID needs connecting again.

The callback checks a signed state that names you and the destination and
expires after 10 minutes, so a Google answer meant for another user, another
install or an old attempt is refused.

### What is sent

The names are the Google Ads API's; the Data Manager API is sent the same
values under its own (`adIdentifiers`, `transactionId`, `eventTimestamp`,
`conversionValue`, `currency`, `userData`, `consent`).

| Field | |
| --- | --- |
| `gclid`, `wbraid` or `gbraid` | One of them, from the click, in that order (gbraid and wbraid together are refused by Google). |
| `userIdentifiers` | With *send hashed email and phone* on and `ad_user_data` not denied: the SHA-256 hashes of the customer's email and E.164 phone (enhanced conversions for leads). Not sent beside a wbraid or gbraid alone, which Google ignores them with. |
| `conversionAction` | The destination's `conversion_action`, or the one `campaign_conversion_actions` names for the conversion's campaign. An ID, or `customers/<id>/conversionActions/<id>` for an action a manager account owns. |
| `conversionDateTime` | The conversion's time in your account's time zone, with that day's offset (`2026-06-01 14:30:00-04:00`). |
| `conversionValue`, `currencyCode` | The payout net of the refunds recorded so far, and the currency the conversion recorded. A conversion with no currency recorded is withheld. |
| `orderId` | The network's transaction id, else `P202-<conversion id>`: Google counts one conversion per order id, so a retry or an overlap with another uploader is not counted twice. Two different orders under one id (two stores that both number from 1001, say) are one conversion to Google: see below. |
| `consent` | `adUserData` and `adPersonalization` as the destination states them; for a visitor who may be in Europe, their recorded yes (`adUserData` `GRANTED`). |

A conversion whose click has no gclid, wbraid or gbraid and that carries no
hashed email or phone is `withheld`: there is nothing Google can match.
Google takes a click's conversion only 6 hours after the click, so a newer
one waits until then, using none of its tries. A click more than 90 days old
fails: no conversion window is longer. When the click's time is not on record,
the conversion's time stands in for it (a click is never later than its
conversion), so every wait ends by 90 days at the latest.

**What Google decides later (Data Manager API).** Google takes a conversion
at once and decides on it afterwards, so the row is `sent` with *accepted by
Google, which says within a day whether it counted it*. The cron job asks
Google half an hour later and then at most hourly for a day. A conversion
Google counted keeps `sent` with nothing beside it; one it did not count
becomes `failed` with Google's reason (`CLICK_NOT_FOUND`, `EXPIRED_CLICK`,
`DENIED_CONSENT` …), and one that came too soon after its click goes again 6
hours later. If Google never says, the row stays `sent` and says so. If Google
cannot be asked (the connection was revoked), the question stays open for 7
days.

**Two clicks, one order id (Data Manager API).** Google takes a second event
under an order id its conversion action already holds as a new value for the
first, so a conversion of another click with the same transaction id is
`withheld`, naming the conversion that went first. If the two are different
orders, give each store's ids a prefix of its own or its campaigns a
conversion action of their own (`campaign_conversion_actions`).

Google's answers through the Google Ads API: a conversion Google already holds (`ORDER_ID_ALREADY_IN_USE`,
`CLICK_CONVERSION_ALREADY_EXISTS`) counts as sent. Google keeps the one it
holds, and its API reads no click conversion back, so the value and time of
this one are not compared with it: the row says so in `last_error`, and its
summary carries `already_in_google_ads: true` (a value sent again under the
same order id does not change Google's; a conversion that replaces one already
sent is sent as a restatement of the order instead, see Refunds). `TOO_RECENT_EVENT` and
`TOO_RECENT_CONVERSION_ACTION` wait 6 hours, uncounted (`TOO_RECENT_EVENT`
more than a day after the click is an ordinary, counted retry); a quota error, a timeout and a
5xx are retried with backoff. What only you can mend waits instead of
failing, using none of its tries, with Google's error code in `last_error`:
an authentication or authorization error (the connected Google user losing
access, a customer that is not enabled), a Google Cloud project the Google Ads
API takes no conversions from, an API not turned on in the project
(`SERVICE_DISABLED`), any 403, and a wrong customer or login customer ID hold every
conversion of the destination for an hour at a time; a missing or wrong
conversion action holds only that conversion (it may be one campaign's
action). Setup › Destinations and the destination's `waiting` (API, `p202
destination get`) show the latest such wait and Google's error. Saving the
destination's settings or credentials, or connecting it again, makes them
due at once. Anything else Google refuses (an expired click, a malformed field)
fails at once, with Google's error code and message in `last_error`.

**Test it**: *send test* sends a made-up conversion with `validateOnly`,
which records nothing in Google Ads. It mints an access token and has Google
check it: through the Google Ads API the account, the conversion action and
the consent; through the Data Manager API little more than that the API is
turned on, the connection works and the request is well formed; its made-up gclid is expected to be refused, so the test passes
when nothing else is. It cannot prove a real click will match: check the
action's *Uploads* in Google Ads after the first real conversions (a
conversion appears there a few hours after its upload).

Refunds, deletions and replacements of an uploaded order go as corrections
(see Refunds). Not yet: batching. Google allows a project 100,000 Data
Manager requests a day.

Google's own pages:
[sending offline conversions](https://developers.google.com/data-manager/api/devguides/events/google-ads/offline/upgrade),
[changing a conversion's value](https://developers.google.com/data-manager/api/devguides/events/google-ads/conversion-adjustments),
[access and setup](https://developers.google.com/data-manager/api/devguides/quickstart/set-up-access),
[limits](https://developers.google.com/data-manager/api/devguides/limits).

## ChatGPT Ads

[ChatGPT Ads: from your first ad to conversions and real cost](chatgpt-ads.md)
walks through the whole setup, from the traffic source to the spend pull.
This section is the destination's reference.

**The quick way: connect the ad account.** Under Setup › Destinations ›
ChatGPT Ads, paste the **Advertiser API key** from ChatGPT Ads Manager ›
Settings and press **Connect ChatGPT Ads**. Prosper202 checks it with OpenAI and shows the
account's name, currency and time zone. Then **Run setup**: it finds or
makes your web pixel, makes a Conversions API key, adds this destination
with both (or takes over an enabled one for the same pixel and replaces its
key; when none for the pixel is enabled and one is switched off, it is left as it
is, and that step asks you to switch it on or delete it and run setup again), and makes an event setting (30-day click
window) for each event type you pick; with none picked, for the types sent by a
destination this connection set up on an earlier run (standard types only), else `order_created`. Each step says what it did, and any can be
unticked. Where OpenAI has pixel or key creation switched off for your
account, setup says so; make them in Ads Manager and give them under
Advanced. **Replace key**, under the connection, takes a new Advertiser API
key for the same ad account (when OpenAI refuses the stored one, or you
rotated it); a check or setup that fails says why under the connection.
The keys are stored encrypted and never shown again. The same
from a script: `p202 ad-connection` or `/api/v3/ad-connections`
([Ad connections API](../api/28-ad-connections.md)).

**By hand**, you need the **pixel id** of your web pixel and a **Conversions
API key**, both in ChatGPT Ads Manager › Conversions (Conversions API keys ›
Create).

Each conversion is sent as one web event, `order_created` unless you pick
another type (or `custom` with a name of your own), to
`https://bzr.openai.com/v1/events`:

- `id`: the conversion's transaction id, else `P202-<conversion id>`; a
  conversion that replaced an earlier one goes under the first one's id.
  The same id is the event id of a Meta Purchase pixel for that conversion.
  OpenAI counts an event once per pixel id, event name and id, and keeps
  the first it receives: if the ChatGPT Ads pixel on your page reports the
  same sale, give it this id as `event_id` and the same event name, or the
  sale is counted twice. A traffic source's *ChatGPT Ads Pixel* does that
  for you.
- `oppref`: OpenAI's click id from the click, as it arrived, sent whenever
  the click has one. A conversion of a visitor who refused consent is not
  sent at all (see Privacy and personal data), so neither is its `oppref`.
- `source_url`: the click's landing page, or the tracking link the click
  came through, without its query string or fragment (they carry what the
  link put there). A click with neither stored is failed, not sent: OpenAI
  needs the page of a web event.
- `amount` and `currency`: the payout in the currency's smallest unit (USD
  89.00 is 8900, JPY 8900 is 8900). A zero payout sends neither.

Which conversions go is the **scope**: `oppref` (the default) sends only
those whose click carries OpenAI's click id; `source` every conversion of
one traffic source account; `all` every conversion, which OpenAI recommends
so it can credit people who saw an ad without clicking it. The others are
withheld, and say why in the log. A campaign can be sent as its own event
type (`event_types`).

When several destinations in your account use the same pixel, an active
optimization strategy takes over deliveries for sales in its campaign and
click scope. If more than one strategy applies, the longest wait wins.
Destinations with equal waits use the oldest destination's strategy.
While that destination is waiting, deliveries can follow a change to the
applicable strategy. Once it decides the sale, another destination using
the same pixel won't send it as a separate goal. The delivery log shows
which destination made the decision. Retrying a withheld or failed sale
allows an eligible strategy to reconsider it. Other destinations still
respect the original pixel's decision if the retry moves or stops. If a
send was interrupted, only the same event on the original pixel can
retry. Check the delivery log and restore the original settings before
retrying an unconfirmed event. Consent is checked again before every send.

What OpenAI does not take, and what that means here:

- **Only the first event counts.** OpenAI keeps the first event it gets
  under an id and takes no adjustment, retraction or refund. A conversion
  that restates an earlier one is sent under the earlier one's id and
  ignored once OpenAI already has the earlier one (if that was withheld,
  failed or never sent, OpenAI takes the restating one when it is sent); its log row says so. A refund does not reach ChatGPT Ads,
  so a sale goes at its expected kept value (see Refunds).
- **7 days.** OpenAI refuses an event more than 7 days old, or more than
  10 minutes ahead of its clock, so such a conversion fails unsent and a
  backfill offers at most 7 days.
- Answers: a refused event (400) fails at once with OpenAI's words; a
  refused key (401, 403) fails with "the Conversions API key was refused";
  a busy or unreachable endpoint (429, 5xx, no answer) is retried with
  backoff.

**Test it**: *send test* (or `p202 destination test <id>`) sends a made-up
event with `validate_only`, which OpenAI checks and does not save. With a
ChatGPT Ads connection to the pixel's ad account, *send a real test event*
(or `p202 destination test <id> --real`) sends one real event instead, which
OpenAI saves and counts as a conversion of the pixel, then reads the
account's recent events and says whether it arrived from this server. Over the
API that is `{"real": true, "confirm_counted": true}`: `real` alone is refused,
because the event is counted. After a
test, confirm the first real conversions in Ads Manager › Conversions.

**Optimization strategy (opt-in).** A ChatGPT Ads destination can choose
which sales OpenAI learns from: new customers only, a minimum value or
profit, and no refund within a holding window (3 days by default). A sale
that qualifies goes as the destination's event type, with its value as
revenue or profit; one that does not goes as the custom event `p202_sale`,
which OpenAI can report but does not bid on, or is withheld. What was left
out, and why, is counted under the destination. Off until you switch it on, per destination.

An order worth zero must meet the same minimums as any other order and
does not use up the customer's first paid purchase. Amountless steps such
as leads still count as steps. The preview totals the individual amounts
rounded for delivery in each currency. The target uses unrounded profit
until it displays the final estimate.
The full guide is [Choose what OpenAI learns from](chatgpt-ads.md#7-choose-what-openai-learns-from-optimization-strategy);
the same from a script: `p202 destination set-strategy` and
`p202 destination strategy`.

## Meta, TikTok and LinkedIn

Each new conversion goes to **Meta's Conversions API**, **TikTok's Events
API** or **LinkedIn's Conversions API**, one event a request, with an
access token you paste once (stored encrypted, like every credential, and
never shown again). Add one on Setup › Destinations (*Add Meta*, *Add
TikTok*, *Add LinkedIn*; the event, the test event code and the *IP
address* setting are under Advanced), with `p202 destination create`, or
with `POST /destinations`:

| | What you give | Where it is |
| --- | --- | --- |
| Meta | the pixel id and an access token | Events Manager › your pixel › Settings › Conversions API › *Generate access token* |
| TikTok | the pixel code (or, with event source `offline` or `crm`, the event set id) and an access token | TikTok Events Manager › your pixel or event set › Settings |
| LinkedIn | the conversion rule id and an access token | Campaign Manager › Conversions (the conversion's id); an OAuth token of your LinkedIn app with the `rw_conversions` scope |

**Every event is checked before it goes.** The same checker that
*Check a payload* on Setup › Destinations (and `p202 destination
check-payload`, `POST /destinations/payload-check`) offers for payloads you
send yourself reads each event Prosper202 builds: one the platform would
reject (a time in the future, a currency it does not know, no customer
field at all) fails unsent, and its log row names the field and why. A test
fire shows the warnings too (no country, an id the platform cannot
deduplicate on). *Which clean-up gives this hash* (`p202 destination
hash-match`, `POST /destinations/hash-match`) answers which platform's
clean-up of an email or phone number gives a SHA-256 hash someone sent.
Neither stores anything or sends anything to a platform.

**What goes**: the event name (Meta and TikTok: `Purchase` unless you pick
another standard event), the time, the value and currency, and the
conversion's event id, the one a Meta Pixel purchase image of the same sale
carries, so the platform counts a sale both report once. The click's
`fbclid` goes to Meta as `fbc`, its `ttclid` to TikTok. With *send hashed
email and phone* on, and on the terms of [Privacy and personal
data](#privacy-and-personal-data), the hashed email and phone (each
platform's own clean-up), a hashed pseudonym of the LTV customer (never
their own reference), and the IP address as the destination's *IP address*
setting says. Meta and TikTok are sent the visitor's browser (user agent)
only from a conversion the visitor's own browser reported (a conversion
pixel); a postback's or an API call's is a server's and is never sent as
the visitor's. LinkedIn takes no user agent.

**A visitor who refused consent, or who may be in the EEA, the UK or
Switzerland, is never sent to them**: none of the three takes a consent
signal, so there is nothing to state on their behalf.

- **Meta** *action source*: a `website` event needs the visitor's browser
  and the page, which only a conversion a pixel in the visitor's browser
  reported carries (with *send hashed email and phone* on); a conversion
  reported by postback or API fails with a reason that names the setting.
  Left at *Pick from my sales* (or out of the API's settings), it is chosen
  from the newest 200 paid sales of the last 30 days of the campaigns it
  sends: `website`
  when user data is on and at least 95% of them carry the browser,
  `system_generated` otherwise. Events may be 7 days old, `physical_store`
  events 62; older ones fail unsent.
- **TikTok**: its request's shape is taken from TikTok's Events API 2.0 as
  the payload checker reads it. TikTok publishes no age limit for those
  events, so none is refused for its age.
  TikTok answers 200 for a refused event too; its code says so, and the log
  row shows it. Its rate limit (code 40100) and its internal errors (codes
  50000 and up) are tried again like any other "later".
- **LinkedIn** conversions older than 90 days fail unsent, and so does one
  with neither a hashed email nor the visitor's whole IP address: LinkedIn
  matches on those, and takes a hashed phone number, or an address sent
  network only, only beside one of them. LinkedIn's own click id (`li_fat_id`) is not recorded on clicks,
  so it is not sent.

**One event a sale, at what it is worth when it goes.** None of the three
changes a sent event's value or takes a refund afterwards, so a sale goes
at its expected kept value (see Refunds): net of the refunds committed by
the final check at the outbound request handoff, less the share expected
refunded later. If the ledger changed while the request was being prepared,
the worker rebuilds it on the next pass. A sale refunded in full is withheld.
A conversion that replaces an earlier one (a campaign that pays the latest
conversion) goes under the earlier one's event id: before the
earlier one was sent, it goes at its own amount; after, it is withheld
with a reason naming the conversion it replaces, because Meta and TikTok
drop a repeat of an id only within 48 hours and would count a second event
under it after that. Any other conversion of the click that would go
under an id already sent (a goal outcome decided again carries its event's
transaction id) is withheld the same way. A refund recorded after the sale
was sent does not reach them.

**Backfill and the pixel.** Meta and TikTok drop a server event that
repeats their pixel's only within 48 hours, so a backfill to them reaches
back 1 day: an older sale their pixel already reported would be counted
twice. LinkedIn drops a repeat of an Insight Tag event whenever it comes,
but only when the tag sent the same event id; a backfill to it reaches back
90 days, so backfill only when the tag sends the conversion's event id, or
sends nothing.

A 2xx answer counts as sent only when it says the event was taken: Meta's
`events_received` of 1 or more, TikTok's code 0. One that cannot be read
that way is not logged `sent`, and is tried again; the event id lets the
platform drop the second copy if the first was taken after all.

**Test fire.** Meta and TikTok keep test events out of your reports only
with a *test event code* from their test events tool: with one set, the
test fire goes as a test event; without one, it is built and checked and
not sent, and its log row is `withheld`, not `sent`. Real sales always go
as real events, whether or not a code is set. LinkedIn has no test mode:
its test fire is never sent.

The test fire's made-up conversion carries a made-up browser (and, for
LinkedIn, a made-up email), so it can pass where every real sale would
fail. Each test fire therefore also puts the destination's newest 200
paid sales of the last 30 days through every check a send makes, sending
and queueing nothing, and says how many would go, how many would fail and
the commonest reason (`forecast` in the API's answer, beside the test's
result on Setup › Destinations, as a warning when any would fail).

## CLI

```bash
printf %s "$GA4_API_SECRET" | p202 destination create --name "Online store GA4" \
    --measurement-id G-ABC123 --api-secret-file - --param campaign=utm_campaign
p202 destination test 1
p202 destination update 1 --campaign-id 12 --send-user-data
p202 destination deliveries 1 --status failed
p202 destination resend 1 --status failed      # after fixing the cause; --delivery-id N for one
p202 destination backfill 1 --days 3           # conversions recorded before it existed
p202 destination update 1 --disable

# Google Ads: google-ads.json holds oauth_client_id and oauth_client_secret
p202 destination create --type google_ads --name "Search campaigns" --customer-id 123-456-7890 \
    --conversion-action 987654 --credentials-file google-ads.json
p202 destination connect 2          # open the authorisation_url it prints
p202 destination update 2 --google-api data_manager   # moves an older one to the Data Manager API; then connect again
p202 destination update 2 --campaign-conversion-action 12=987655   # sets campaign 12's, keeps the others; 12= removes it
p202 destination test 2

# ChatGPT Ads, connected: ads-key.txt holds the Advertiser API key
p202 ad-connection create --api-key-file ads-key.txt --ppc-account-id 4
p202 ad-connection setup 1 --event-type order_created --event-type lead_created
p202 ad-connection check 1

# ChatGPT Ads by hand: key.txt holds the Conversions API key
p202 destination create --type openai_ads --name "ChatGPT Ads" --pixel-id px_4821 \
    --conversions-api-key-file key.txt
p202 destination update 3 --scope all          # every conversion, for view-through
p202 destination update 3 --campaign-event-type 12=trial_started
p202 destination test 3

# Meta, TikTok, LinkedIn: token.txt holds the platform's access token
p202 destination create --type meta_capi --name Meta --pixel-id 123456789012 \
    --access-token-file token.txt --send-user-data
p202 destination create --type tiktok_events --name TikTok --event-source-id C4ABCDEF123 \
    --access-token-file token.txt
p202 destination create --type linkedin_capi --name LinkedIn --conversion-rule-id 1234567 \
    --access-token-file token.txt --ip-address none
p202 destination check-payload --file body.json     # what a platform would refuse; sends nothing
printf %s "$EMAIL" | p202 destination hash-match --value-file - --hash 5e88…
```

## API

| Method | Path | |
| --- | --- | --- |
| `GET` | `/destinations` | List (credentials never served; `credentials_set`) |
| `POST` | `/destinations` | Add: `type`, `name`, `settings`, `credentials` |
| `GET` | `/destinations/{id}` | One |
| `PATCH` | `/destinations/{id}` | `name`, `enabled`, `settings` (replaced whole: a ChatGPT Ads destination's `optimize` is part of it, so leaving it out turns the strategy off), `credentials` (replaced whole) |
| `GET` | `/destinations/{id}/strategy` | ChatGPT Ads: the optimization strategy's reads (`parts`: `preview`, `target`, `ad_groups`, `goal_counts`, `attribution`; `days` up to 90; `breakeven`; `campaign_ref`). Reads only |
| `POST` | `/destinations/{id}/strategy` | ChatGPT Ads: `optimize`, the strategy's settings, or `null` to remove it; every other setting is kept (`?dry_run=1` previews) |
| `DELETE` | `/destinations/{id}` | Delete (`?dry_run=1` previews) |
| `POST` | `/destinations/{id}/test` | Test fire |
| `POST` | `/destinations/{id}/oauth/start` | Google Ads: the consent screen's `authorisation_url` and the `redirect_uri` to register |
| `POST` | `/destinations/{id}/deliveries/resend` | Send again: `delivery_id` (one) or `status` (`failed` or `withheld`, the last 90 days'); answers `queued` and `more` |
| `POST` | `/destinations/{id}/backfill` | Queue the last `days` of conversions it has no delivery for; answers `queued` and `more` |
| `GET` | `/destinations/{id}/deliveries` | The delivery log (`status`, `kind`, `conv_id`, `time_from`, `time_to`, `limit`, `offset`) |
| `POST` | `/destinations/payload-check` | Check a conversions API payload: `payload` (text, or the JSON itself); answers `verdict` (`ok`, `warnings`, `rejected`, `unreadable`), `platform` and `findings`. Reads only |
| `POST` | `/destinations/hash-match` | `value` (an email or phone), `hash` (optional), `calling_code` (optional); answers `verdict` and each platform's clean-up with its hash. Reads only |

Scopes `destinations:read` and `destinations:write`. Every route needs the
Setup permission (`access_to_setup_section`); the delivery log, which
carries conversion values, needs campaign data (`access_to_campaign_data`)
too. Unknown keys in `settings` and `credentials` are refused. The payload
check and the hash match ask the read scope, and the Setup permission.

```json
POST /api/v3/destinations
{
  "type": "ga4",
  "name": "Online store GA4",
  "settings": {"measurement_id": "G-ABC123", "event_name": "purchase", "params": {"campaign": "utm_campaign"}},
  "credentials": {"api_secret": "…"}
}
```

```json
POST /api/v3/destinations
{
  "type": "google_ads",
  "name": "Search campaigns",
  "settings": {"google_api": "data_manager", "customer_id": "123-456-7890", "conversion_action": "987654", "campaign_conversion_actions": {"12": "987655"}},
  "credentials": {"oauth_client_id": "….apps.googleusercontent.com", "oauth_client_secret": "…"}
}
```

```json
POST /api/v3/destinations
{
  "type": "openai_ads",
  "name": "ChatGPT Ads",
  "settings": {"pixel_id": "px_4821", "event_type": "order_created", "scope": "oppref"},
  "credentials": {"conversions_api_key": "…"}
}
```

```json
POST /api/v3/destinations
{
  "type": "meta_capi",
  "name": "Meta",
  "settings": {"pixel_id": "123456789012", "action_source": "system_generated", "send_user_data": true, "ip_address": "none"},
  "credentials": {"access_token": "…"}
}
```

`google_ads` takes `google_api`, `data_manager` or `google_ads`. Left out when
the destination is made, it is `data_manager`, or `google_ads` when the
credentials hold a `developer_token` (optional); left out of an update, it stays
as it is. A destination that shows none was made by an early build of 1.9.80 and sends
through the Google Ads API.

`tiktok_events` takes `event_source_id`, `event_name`, `event_source`
(`web`, `offline`, `crm`) and `test_event_code`; `linkedin_capi` takes
`conversion_rule_id`. Every type takes `ip_address` (`full`, `truncated`,
`none`); `full` is the default and is not stored. `meta_capi` without `action_source` takes the one its
campaigns' sales can be sent under (see Meta above).

A read shows `status`: `ready`, `needs_authorisation` (a Google Ads
destination not connected yet, or switched to the Data Manager API and not
connected again), `needs_account` (connected, with no
`customer_id` or `conversion_action` yet: pick them on Setup › Destinations
or set them with an update) or `credentials_unreadable`, and `waiting`:
null, or `{"reason", "status_code", "until"}` while conversions wait for you
(not connected, a refused refresh token, a Google API your project cannot
use, lost access, a wrong customer ID or conversion action). `until` is
when the next one is tried; saving or connecting the destination makes them
due at once.
