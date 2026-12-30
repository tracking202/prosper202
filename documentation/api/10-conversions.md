# Conversions API

List, inspect, manually create, and delete conversions.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/conversions` | List conversions (paginated) |
| `GET` | `/conversions/{id}` | Get conversion details |
| `GET` | `/conversions/match-methods` | Each campaign's conversions by how their click was found ([below](#how-each-conversions-click-was-found)) |
| `GET` | `/conversions/offline-export` | The conversions as Google Ads' or Microsoft Advertising's offline conversion import CSV ([below](#offline-conversion-files)) |
| `GET` | `/conversions/offline-export/summary` | What that file holds, and why each other conversion is left out |
| `GET` | `/conversions/inbound-log` | The postbacks, pixels and payment notifications received, and why each was refused ([below](#inbound-log)) |
| `GET` | `/conversions/undelivered` | The conversions an [edge](34-edge.md#postbacks) accepted from the network that this install did not record, with the reason, the request's `inbound_id` and `log_page`, where Setup › Inbound Log shows it. Empty with no edge |
| `POST` | `/conversions/inbound-log/{id}/record` | Record the conversion of a refused postback from the log ([below](#inbound-log)) |
| `GET` | `/conversions/postback-queue` | Postbacks answered and not recorded yet, and those that failed ([below](#answer-postbacks-at-once-user_pref_fast_postbacks)) |
| `POST` | `/conversions/postback-queue/retry` | Try the failed ones again, or the one `receipt_id` names |
| `GET` | `/conversions/shopify-refunds` | The Shopify refunds not recorded while their order's sale is ([below](#shopify-refunds-left-to-settle)) |
| `POST` | `/conversions/shopify-refunds/{id}/record` | Record one as a reversal of its order's sale |
| `POST` | `/conversions/shopify-refunds/{id}/close` | Close one with nothing recorded |
| `GET` | `/offline-conversions/{key}` | A fetch URL made on Setup › Offline Conversions: the file, with no API key |
| `POST` | `/conversions` | Manually log a conversion |
| `POST` | `/conversions/signed` | The same for a sender with no API key, signed with the postback signing secret ([below](#signed-conversions)) |
| `DELETE` | `/conversions/{id}` | Delete a conversion |
| `GET` | `/conversions/postback-code` | The conversion pixels and postback URLs Setup › Postback / Pixel shows ([Setup API](27-setup.md)) |
| `GET` | `/conversions/postback-auth` | The mode, the postback token those URLs carry, the signing secret, and how to sign ([Setup API](27-setup.md#postback-authentication)) |
| `PUT` | `/conversions/postback-auth` | Choose what postbacks and pixels must carry: `off`, `token` (token or signature) or `signed` (signatures only; unsigned pixels refused) |
| `POST` | `/conversions/postback-auth/rotate` | Replace the token or the signing secret, the old one working for a grace period |
| `GET`, `POST`, `PUT`, `DELETE` | `/conversions/postbacks[/{id}]` | Saved postbacks: one per network, each with its own URL id, mode, token and signing secret ([Setup API](27-setup.md#saved-postbacks)) |
| `POST` | `/conversions/postbacks/{id}/rotate`, `/conversions/postbacks/apply-mode` | Replace one saved postback's token or secret; put the account's mode on the ones not set individually |

Each conversion is answered with `currency`, the currency its
`click_payout` is in as the conversion recorded it (`null` when none was
recorded; from 1.9.80), with `currency_recorded`, how that is known
(`written` with the conversion, `upgrade`, `owner` or `by_click`; from
1.9.84), and with `stated_amount` and `stated_currency` when
`click_payout` is an amount a postback or pixel sent in another currency,
converted into the account's ([Currencies](../features/conversion-currency.md)).
A later change of the account's currency does not alter them.

Marking or deleting subids in bulk, resetting a campaign's subids and
uploading a revenue report — the UI's Update section — are in the
[Update API](26-update.md).

## Query Parameters (List)

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `limit` | integer | 50 | Results per page (1-500) |
| `offset` | integer | 0 | Pagination offset |
| `campaign_id` | integer | — | Filter by campaign |
| `time_from` | string | — | Start, inclusive: unix seconds, a date (`2026-10-01`, from its first second in the account's timezone) or a time with its offset (`2026-10-01T09:30:00Z`) |
| `time_to` | string | — | End, inclusive: the same forms; a date runs through its last second |
| `click_id` | integer | — | Only this click's conversions |
| `source` | string | — | Only conversions this source produced (`pixel`, `postback`, `universal_pixel`, `api`, `subid_upload`, `revenue_upload`, `legacy_pixel`, `clickbank`, `paykickstart`, `jvzoo`, `shopify`, `zaxaa`, `stripe`, `digistore24`, `app_install`, `goal`, `legacy_baseline`) |
| `match_method` | string | — | Only conversions whose click was found this way (`click_id`, `ad_click_id`, `cookie`, `visitor_id`, `visitor_cookie`, `same_ip`, `unknown`; [below](#how-each-conversions-click-was-found)) |
| `goal` | integer | — | Only this goal's outcomes, under every version of it |

A filter value that cannot be read — `click_id=7x`, an unknown `source` or `match_method`, a
`goal` or `campaign_id` that is not a positive id (`campaign_id=0` included,
which used to list every campaign's conversions) — is a `422` naming the
field, never ignored. Deleted conversions are not listed; `GET /clicks/{id}/conversions`
shows them, with whether each row counts toward the click.

## Response Fields

`conv_id`, `click_id`, `transaction_id`, `campaign_id`, `click_payout`, `user_id`, `click_time`, `conv_time`, `deleted`, `aff_campaign_name`, and the row's provenance in the ledger: `source`, `source_ref` (`goal:<id>:<version>`, `batch:<upload>`, `conv:<the conversion a reversal reverses>`, `apikey:<digest of the key that wrote it>`), `match_method` (how its click was found), `event_name`, `payable`, `reverses_conv_id`, `superseded_by`, `superseded_reason`, and for a goal row its `goal_id` and `goal_version`. From 1.9.84 a row also has `aff_network_id`, the campaign's category, and `click_ad_id`, the ad the click's variables name (the ad id the traffic source passed in the `ad_id` variable, `null` when it passed none); [`p202 reconcile`](../features/reconcile.md) reads both.

A conversion created through this API records `source: "api"` and names the
key that wrote it in `source_ref` as a truncated SHA-256 digest of the key, so
the click breakdown can say which key it was without anyone reading the key
back. Its `match_method` is `click_id`: the body named the click.

## How each conversion's click was found

`source` says what sent a conversion; `match_method` says how the click it
credits was found, so a guess never reads as a match. Since 1.9.79 every
conversion stores one:

| `match_method` | The click was found by | Paths |
| -------------- | ---------------------- | ----- |
| `click_id` | the request naming it | a `subid`/`sid` on `gpx.php`, `upx.php`, `gpb.php` and `pb.php`; ClickBank's tracking code (`cb202.php`); `POST /conversions` and `POST /events`; a line of Update Subids or of a revenue upload; an app install's signed token, and the goals its events reach |
| `ad_click_id` | an ad platform's click id the postback sent back (`gclid`, `gbraid`, `wbraid`, `ttclid`, `msclkid`, `fbclid` or `oppref`), carried by a click visited in the last 30 days (the latest of one visitor's clicks on one campaign) | `gpb.php`, `pb.php`, `gpx.php` and `upx.php` when the `subid` is empty or arrives as the network's unfilled macro (the pixels when no cookie names the click either) |
| `cookie` | a tracking cookie in the visitor's browser | `gpx.php` and `upx.php` with no subid (the campaign's `tracking202subid_a_<cid>` cookie, then `tracking202subid`); `px.php` |
| `visitor_id` | the landing-page script's own visitor id (`p202lpid`), on the click it was last seen on | `p202.track()` events (`event.php`) |
| `visitor_cookie` | nothing naming a click: the account's latest click (of the campaign, when the pixel names one), in the last 30 days, of the visitor the `p202vid` cookie belongs to in the [identity graph](../features/visitor-identity.md). Inferred: a person can buy through an earlier click than their last | `gpx.php`, `upx.php` and `px.php` with neither a subid nor a click cookie, before `same_ip` is tried. A browser sends `p202vid` to a pixel only from the same site, so the match needs Prosper202 on the site that shows the pixel ([path mode](../features/path-mode.md)) |
| `same_ip` | nothing naming a click: the account's latest click (of the campaign, when the pixel names one) from the visitor's address in the last 30 days, a guess, made only for an account with the [same-IP fallback](14-users.md#same-ip-fallback-user_pref_same_ip_fallback) on, a visitor the privacy setting does not hold back, and an address no click of the account's was refused from in that time | `gpx.php`, `upx.php` and `px.php` with neither a subid nor a cookie |
| `unknown` | not recorded | a conversion recorded before 1.9.79, the `legacy_baseline` row that carries a pre-ledger value, and a goal reached by an event stored before 1.9.79 |

A goal's conversion carries the method of the event that reached it, whenever
the row is written (a replay or a re-evaluation writes rows for events stored
earlier); a reversal carries its own request's. A retry of a conversion
already recorded changes nothing, its method included. `unknown` is the one
spelling for "not recorded": it is the column's default, so every row from
before 1.9.79 holds it, and no reader takes it for a match.

An inferred match (`visitor_cookie`, `same_ip`) counts in your reports and is
sent to no ad platform: no [destination](../features/destinations.md), no
offline conversion file, and none of the traffic source's postbacks or browser
pixels. Webhooks to your own endpoints still carry it.

`GET /conversions?match_method=same_ip` lists the guesses by address
(`visitor_cookie` those by the visitor cookie), and
`GET /clicks/{id}/conversions` gives each row's `match_method` with its
label. `GET /conversions/match-methods` counts them per campaign:

| Parameter | Description |
| --------- | ----------- |
| `campaign_id` | Only this campaign (a positive id, or a `422`) |
| `period` | A named window of conversion times (`today`, `last7`, `last30`, `thismonth`, `alltime`, …) |
| `time_from`, `time_to` | Conversion-time bounds, as on the list; with `period`, both apply |

```json
{
  "data": [
    {"campaign_id": 3, "campaign_name": "Summer offer", "match_method": "click_id", "match_method_label": "Click id",
     "conversions": 40, "counted": 38, "income": 190.0},
    {"campaign_id": 3, "campaign_name": "Summer offer", "match_method": "same_ip", "match_method_label": "Same IP",
     "conversions": 6, "counted": 6, "income": 30.0}
  ],
  "totals": [
    {"match_method": "click_id", "match_method_label": "Click id", "conversions": 40, "counted": 38, "income": 190.0},
    {"match_method": "cookie", "match_method_label": "Cookie", "conversions": 0, "counted": 0, "income": 0.0}
  ],
  "match_methods": ["click_id", "ad_click_id", "cookie", "visitor_id", "visitor_cookie", "same_ip", "unknown"]
}
```

One row per campaign and method that has conversions; `totals` lists every
method over the campaigns `data` covers (every campaign, or the one
`campaign_id` names; shortened above). `conversions` counts the live
conversions that are not reversals, `counted` those that count toward their
click's value, and `income` what the counting rows add up to, reversals
netted (a reversal is under its own request's method). A role without access
to campaign data gets the three figures as `null` and `masked: true`. Group
Overview's **Match method** level shows the same split by click time, with
each group's clicks and cost.

## Shopify refunds left to settle

A Shopify refund that is waiting for its transaction to settle, or that was
refused for good, is still counted in its order's sale. `GET
/conversions/shopify-refunds` lists them, oldest first (at most 200; `more`
says when others are left): the list above the log on Setup › Inbound Log.
It needs the role's access to the Setup section and takes no parameter.

```json
{
  "data": [
    {
      "refund_id": "9100001",
      "order_id": "5550001234567",
      "refunded_at": 1793714401,
      "state": "waiting",
      "stale": true,
      "reason": null,
      "amount": 12.5,
      "currency": "USD",
      "other_currency": false,
      "click_ids": [4821]
    }
  ],
  "more": false,
  "transaction_webhook_seen": false,
  "account_currency": "USD"
}
```

`state` is `waiting` or `refused` (`reason` says why). `stale` is a refund
that has waited more than a day. `amount` is what the refund returns as far
as is known: its transactions added up, less every one Shopify reported as
failed. `transaction_webhook_seen` is false when Shopify's Transaction
creation webhook has never arrived for the account, without which a waiting
refund is never settled by itself.

`POST /conversions/shopify-refunds/{id}/record` with `{"amount": 12.5}`
takes that amount, in the account's currency, back from the order's sale, at
most what is left of it, and closes the refund. When the order is recorded
on more than one click (`click_ids`), send `click_id` too; without it the
answer is a `422` naming the clicks. It answers `200` with `outcome`
(`reversed`, or `duplicate` when the refund was on file already) and the
reversal's `conversion_id`. Nothing converts money. A refund is recorded in
its sale's currency, `amount_currency` in the list: the account's
(`account_currency`) unless the sale was recorded before the account's
currency changed. When Shopify states the refund in another currency
(`other_currency` is true; `currency` is Shopify's), the list's `amount` is
not what to record. Send what the refund returned in `amount_currency`,
with `"currency"` naming that currency; without it, or
with any other currency, the answer is a `422` on `currency` and nothing is
recorded. `amount` has at most 5 decimals: a sixth is refused (`422`), never
rounded. The refund is recorded once under its id, so Shopify settling it
later records nothing more. `POST /conversions/shopify-refunds/{id}/close`
removes a refund from the list with nothing recorded, for one that returned
no money, whose sale is gone, or that Shopify's settlement refused before
its order arrived. Listing needs the role's access to the Setup section or
to Account › API Integrations (the role that runs the Shopify connection);
recording and closing need the Setup and Update sections together, or API
Integrations alone. Both answer `404` for a refund that is not listed for the account, and
write a line to the inbound log. Recording answers `409` with the reason
when the sale is gone, the order is not on file and the refund was refused,
or the refund is on file at another amount; both answer `409` for a refund
still waiting for its order's sale, which is recorded when the sale
arrives. Recording or closing a refund also
drops a copy of it held for its currency, so it is never recorded later.

## Inbound log

`GET /conversions/inbound-log` lists the requests the postback (`pb`,
`gpb`), pixel (`px`, `gpx`, `upx`) and payment notification endpoints
(`endpoint` lists the values) answered, newest first, with the status
the sender got and why: the same list as Setup › Inbound Log. It needs the
role's access to the Setup section. An admin also gets the requests no
account could be found for (an unknown campaign, a signature no stored key
verifies), with `user_id` null. An account that stores a Shopify webhook
secret also gets the Shopify webhooks no stored secret verified, with
`user_id`, `fields` and `transaction_id` null: one may be its own, and
nothing proves whose it is. Each account's newest 5,000 accepted
requests are kept, and apart from them its newest 5,000 refused ones, so a
flood of refusals cannot push out a recorded conversion; and the newest 1,000
no account was found for. A request no account
was found for, or one that was refused, is logged at most 60 times a minute
per account.

| Parameter | Description |
| --------- | ----------- |
| `outcome` | `refused` (recorded nothing), `accepted`, or one outcome such as `unknown_click` |
| `endpoint` | One of the endpoints above |
| `limit` | 1 to 500 (50) |
| `before` | Only requests older than this `inbound_id`: the previous page's `next_before` |
| `search` | A subid (click id), conversion id or transaction id, given whole: the row's own, or the one the request carried. For a role that does not manage users it covers only the account's own requests |
| `click_id` | Only the requests the endpoint found this click for |
| `postback_id` | Only the requests whose URL named this [saved postback](27-setup.md#saved-postbacks) |

`postback` is the saved postback the request's URL named (`postback_id`,
`name`, `deleted`): `null` when it named none, and with a `postback_id` of
`null` when the one named is not the account's.

A row that recorded nothing carries `fix` (what to do, and the page that does
it) and `can_record`. `POST /conversions/inbound-log/{id}/record` records what
a refused postback or pixel would have recorded, from the request the log
kept: a `pb`, `gpb`, `px`, `gpx` or `upx` request refused as `unauthenticated`
or `failed`, whose kept values are whole and whose `amount`, where the
endpoint reads one, is a decimal number. A conversion is dated when the
request arrived; a request that carries an event is handed to the click's
goals. Each is recorded as its own endpoint records it, with the same checks:
the click must be the account's, a `pb` request's click must have visited the
campaign it names, a transaction id or event id on file is a duplicate, and
without one a click converts once. A pixel's click and a form post's body are
kept from 1.9.80 on (`match_method` on the row); a row logged without them is
not offered. Sent twice it records once (`already_recorded`). It
answers 201 `recorded`, 200 `duplicate` or `already_recorded`, 422 with the
reason when the row cannot be recorded or the recorder refuses it, and asks
for the role's access to the Setup and Update sections. The buyer's details
are never kept, so a conversion recorded this way links no customer.

```json
{
  "data": [
    {
      "inbound_id": 812,
      "received_at": 1793000000,
      "endpoint": "jvzoo",
      "method": "POST",
      "http_status": 403,
      "accepted": false,
      "outcome": "unverified",
      "reason": "The notification's cverify does not verify with any JVZoo secret key stored in Prosper202 (Account > API integrations > JVZoo); nothing was recorded.",
      "user_id": null,
      "click_id": null,
      "conversion_id": null,
      "transaction_id": null,
      "fields": {"ctransaction": "SALE", "ctransreceipt": "ORD-20391", "ctransamount": "49.00", "ccustemail": "[redacted]", "cverify": "[redacted]"}
    }
  ],
  "next_before": null,
  "kept_per_account": 5000
}
```

`accepted` is true for `queued`, `recorded`, `reversed`, `duplicate`, `test`,
`ignored`, `event_recorded` and `counted`; every other outcome recorded
nothing. `counted` is the sale of a visitor who refused tracking, credited to
no click and added to [their count](11-reports.md#sales-from-visitors-who-refused).
`fields` keeps every field's name, and its value only for the fields that
endpoint is known to send (subid, amount, transaction id and the like) and
only when the value holds no email or IP address. Every other value,
including signatures, keys, licence keys and the buyer's details, is
`[redacted]`; a ClickBank notification's encrypted body is never kept. A
postback's or pixel's `p202_consent` is kept as `1` when it gave consent
and `0` when it carried any other value; sent empty it is kept empty, and
a request without it has none. Recording the request later from the log
keeps its answer (empty is a refusal, none is consent, as at the endpoint);
a row logged by an earlier version holds `[redacted]` there, which is
recorded as a refusal.

## Answer postbacks at once (`user_pref_fast_postbacks`)

By default a server postback (`pb.php`, `gpb.php`) is answered after its
conversion is recorded. With `user_pref_fast_postbacks` at `1` (Personal
settings › Advanced › **Answer postbacks**, or
`p202 user prefs update <user_id> --user-pref-fast-postbacks 1`) it is checked,
kept in the database, answered, and recorded right after. The setting is off
for every account, new and upgraded, until it is turned on.

**What still waits for the record.** The sender is answered as before, after
the record, whenever its answer depends on it: a reversal or a negative amount,
an `event=`, an amount out of range, a PurLink SubID, a request that withholds
consent, a transaction id already on file, a click that has converted (when
there is no transaction id), and a click whose traffic source has a browser
pixel on `gpb.php`. A bad click id, campaign or token is refused before
anything is kept, with the same status as ever. Pixels and payment platforms
are not changed.

**What differs when it is on.**

- The conversion shows in reports a moment later, dated when the postback came.
- A repeat that comes before the first one is recorded gets the answer of a new
  conversion. It is recognised when it is recorded, and counted once.
- A failure after the answer is not told to the network. It is tried again
  here, so watch for failed ones.
- A click re-clicked through a redirector in between credits the later visit.

**When it is recorded.** On PHP-FPM and LiteSpeed, by the same PHP process once
the network has its answer; at most 3 processes do this at once, and take the
others' postbacks too. On any other server, by the cron job: usually within a
minute, longer while a longer cron run is going. If the cron job does not run
there, nothing is recorded, so leave the setting off.

**Order and failures.** One click's postbacks are recorded in the order they
came, and before a refund, a pixel or an API conversion on the same click is
written. A try that fails is made again after 10 seconds, 30 seconds, then 1,
2, 5, 10 and 30 minutes; after the eighth the postback is failed. It holds back
only later postbacks of its own click while it is tried. A database outage or
a lock does not count as the last try until three days have passed. A
refund that comes while its sale is still not recorded is answered `500`, so
the network sends it again.

`GET /conversions/postback-queue` says how many wait and since when, and lists
the newest 50 that failed, with why. Setup › Inbound Log shows the same above
the log, where a waiting request's outcome is `queued`. `POST
/conversions/postback-queue/retry` gives the failed ones their tries back. What
is kept of a request, a buyer's reference and the stored IP address with it, is
deleted once it is recorded, and after 30 days when it failed.

## Offline conversion files

`GET /conversions/offline-export?format=google` answers the account's
conversions as an ad platform's offline conversion import file (`text/csv`),
the one Setup › Offline Conversions downloads and its fetch URLs serve. The
[offline conversions guide](../features/offline-conversions.md) says what
each platform's file holds, where to upload it, and how to have the platform
fetch it on a schedule.

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `format` | string | required | `google` (Google Ads Data Manager: `Google Click ID`, `GBRAID`, `WBRAID`), `google_uploads` (Google's Conversions › Uploads template: a `Parameters:TimeZone=` line, `Google Click ID`) or `microsoft` (Microsoft Advertising: `Parameters:TimeZone=+0000`, `Microsoft Click ID`) |
| `days` | integer | 90 | Conversions from the last this many days, by conversion time (1 to 90) |
| `campaign_id` | integer | — | Only this campaign's conversions |
| `conversion_name` | string | — | Every line under this name, whatever its campaign's |
| `ad_user_data`, `ad_personalization` | string | empty | Google's consent columns for visitors placed outside Europe: `granted` or `denied`. A visitor who may be in Europe has their recorded yes instead. Refused for `microsoft` |

A conversion is a line when all of these hold, and is counted in the summary
under the first that does not:

1. it counts now: not deleted, not refunded in full, not replaced by a later
   conversion on its click, payable (`not_counted`); a partial refund is
   netted from its value;
2. its visitor did not refuse consent (`refused_consent`): no `p202_consent`
   other than `1` on the conversion's request, on any visit, conversion or goal
   event of its click, or on a conversion it replaced, the rule [destinations](../features/destinations.md#privacy-and-personal-data)
   follow. A refusal the install cannot read yet (before the 1.9.80 upgrade)
   fails the export rather than send a refused visitor;
3. its click was named: `match_method` `click_id`, `ad_click_id` or `cookie`. A click found
   by the landing page's visitor id (`visitor_id`), inferred from the visitor
   cookie (`visitor_cookie`) or the visitor's address (`same_ip`) or recorded before 1.9.79 (`match_unknown`) would teach
   the platform's bidding clicks the conversion may not have come from;
4. the click came with an id the platform issues (`no_click_id`; for
   `google_uploads`, a click with only a gbraid or wbraid is
   `gbraid_wbraid_only`), in the form the platform issues
   (`malformed_click_id`: an msclkid is 32 hexadecimal digits, as Microsoft
   documents it; Google documents no form for its ids, which are held to
   base64url characters);
5. the click is at most 90 days old (`click_too_old`), before the conversion
   (`before_click`), this account's (`not_accounts_click`), not a bot's or a
   fraud's unless the sale was confirmed (`bot_click`, the rule
   [destinations](../features/destinations.md#a-click-that-looks-like-a-bot)
   follow) and at least 6 hours old (`click_too_recent`: a later fetch whose
   window still covers it sends it);
6. its value is not negative (`negative_value`), its currency was recorded
   (`no_currency`; see [Currencies](../features/conversion-currency.md)), and it has a conversion name:
   its campaign's or the account's, set on the Setup page, or `conversion_name`
   (`no_conversion_name`);
7. in a Google file, its visitor is placed outside Europe, or their own yes to
   consent is recorded for the click and `ad_user_data` is not `denied`
   (`no_recorded_yes`; see [Consent](../features/offline-conversions.md#consent-google));
8. a Microsoft file stops at Microsoft's 100,000 rows an upload, newest first
   (`over_row_limit`).

Each line's `Conversion Time` is the conversion's in the account's time zone
with the offset in force at that instant (`2026-10-27T02:22:48-04:00`), or in
UTC for Microsoft, whose time zones are its own names. Both platforms count
one conversion per click and second, whatever its Order ID (Google's click
is the line's gclid, or in a `google` file its gbraid or wbraid when it has
no gclid; Microsoft's the msclkid), so of two conversions on one click in one
second, the one recorded first keeps its time and the other is sent at the
next second no conversion on that click holds, the same second on every
download ([the guide](../features/offline-conversions.md#the-files) says
when it moves). `Conversion Value` is
the amount the conversion counts for, in the currency its ledger row
recorded (`Conversion Currency`), three decimals for Microsoft.
`Order ID` is `P202-` and the conversion's id: the same on every download, so
Google counts a conversion uploaded twice once. A refund or deletion after a
platform has a conversion is not sent to it; adjust it in the platform.

The answer's `X-P202-Rows` and `X-P202-Left-Out` headers count the lines and
the conversions left out. `GET /conversions/offline-export/summary` takes the
same parameters and answers the counts: `conversions` in the window (a
reversal is not one), `rows`, `left_out` by reason (every reason listed),
`left_out_total`, and each reason's sentence under `reasons`. Both need the
`access_to_campaign_data` permission: the file carries every value. An
unknown parameter, or a value not listed, is a 422 naming it.

`GET /offline-conversions/{key}` is a fetch URL made on the Setup page, which
shows it once and keeps only its key's hash. It takes no API key: the 43
characters of the key are the credential. It serves the URL's file (its
format, window, conversion name and consent columns), and answers `404` to a
key of the wrong shape, an unknown, replaced or deleted key, and the key of a
deactivated account or of a role that no longer reads campaign data, alike.

## Create Conversion

```json
{
  "click_id": 12345,
  "payout": 4.50,
  "transaction_id": "txn-abc-123",
  "conv_time": 1709942400
}
```

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `click_id` | integer | Yes | The click to attribute this conversion to |
| `payout` | decimal | No | Override payout (defaults to the click's campaign payout). At most what one conversion holds, -999999.99999 to 999999.99999 once rounded to five places (`click_payout` is `decimal(11,5)`); a larger one is a `422` naming `payout`, not a value cut to the column |
| `currency` | string | No | The currency `payout` is in, such as `EUR` (from 1.9.84): one your account or a campaign can count in. Left out, it is your account's. A sale is recorded in the currency it names, not converted; a refund in another currency than its sale is converted into its sale's at the kept rate, and is a `503` to send again later when there is none ([Currencies](../features/conversion-currency.md)). Sent without `payout`, it is a `422` |
| `hashed_email`, `hashed_phone` | string or list | No | The buyer's email and phone number as SHA-256 hashes, for your ad platforms ([below](#hashed-email-and-phone); from 1.9.84) |
| `transaction_id` | string | No | Deduplication key: a string of at most 255 bytes, or a JSON integer up to 9223372036854775807 read as its digits. A longer number, a fraction, `true` or an object is a `422` naming it; send a longer number as a string, because JSON decoding makes it a floating-point number, which cannot tell `12345678901234567891` from `12345678901234567892` |
| `conv_time` | integer | No | Unix timestamp (defaults to now) |
| `status` | string | No | Only `"reversed"`: records a reversal of the click's conversion with this `transaction_id` instead of a new conversion (a sale is reversed once; `404` when the click has no such conversion, or its goals only tracked it). A sale that reached several paid goals is taken back from every one of them, a reversal row for each; the answer is the first of these |
| `reversal_id` | string | No | With `status: "reversed"`, the network's id for the reversal (a non-empty string of at most 255 bytes, or a JSON integer, as `transaction_id`); without that status it is a 422, since the body would otherwise record a new sale |
| `customer_id` | integer | No | The LTV customer the revenue belongs to; it wins over `customer_ref`. Anything but a positive id (`0`, `""`) is a `422` |
| `customer_ref` | string | No | Your id for the customer: resolved to one, or a customer is created for it. `"0"` is an id like any other; a blank one is a `422`, as is anything but a string or a JSON integer (read as its digits), or one past 255 characters |
| `customer_ref_type` | string | No | What `customer_ref` is: `email_md5`, `email_sha256`, `esp_id`, `merchant_id`, `subid` or `custom` (the default); read only with `customer_ref`, and a value not on that list is a `422` with or without one |
| `customer_crm` | object | No | CRM fields (`first_name`, `last_name`, `email`, `phone`, `company`, `address_line1`, `address_line2`, `city`, `region`, `postal_code`, `country`) applied only when this conversion creates the customer. Needs a customer, as `items` does. See [Nested objects](#nested-objects) |
| `items` | array | No | Product line items on the customer's revenue event: each `{external_product_id or sku, name, quantity, unit_price, amount, price}`. Needs a customer: named here (`customer_ref` or `customer_id`), already linked to the click, or found by the account's customer c-param. See [Line items need a customer](#line-items-need-a-customer) and [Nested objects](#nested-objects) |

Creates are idempotent on `transaction_id`: if a conversion with the same
`transaction_id` already exists for the given `click_id`, nothing is written
and the existing conversion is returned, with `"duplicate": true` beside
`data` (the field is absent on a new conversion; the status is `201` either
way, as for an `Idempotency-Key` replay). Without a `transaction_id`, an
`accumulate` campaign records one plain conversion per click (a repeat is a
duplicate), and a `replace` campaign records a row on every request, so a
retried request without one records another conversion there.

A request that matches a recorded conversion this way is that sale again
only when it states what was recorded: the `payout` (compared as the ledger
stores it, so `"10.00"` is `10`), its `currency`, `conv_time`, the customer it
names, its `items` and its hashed email and phone, each compared when the request sends it. The `payout` of a refund that
was taken from several goals is compared with what its reversal rows took in
all. A different one is a
`422` naming `transaction_id`, with what differs in the message (`payout
recorded 10.00000, sent 20.00000`); nothing is written and an
`Idempotency-Key` sent with it is not spent. It used to answer `201
duplicate` with the first conversion, so a corrected payout sent under the
same transaction id was dropped. Send it as recorded to get the conversion
back, a different sale with its own `transaction_id`, or take the recorded
one back with `"status": "reversed"`. A postback or pixel keeps the first
statement of a sale, as networks resend theirs.

A deleted conversion keeps its place in the click's ledger, so a request that
repeats one (the same `transaction_id`, the same reversal, or an `accumulate`
click's plain conversion) is refused with `409`, naming it in
`details.conv_id` with `details.deleted: true`. Nothing is written, and an
`Idempotency-Key` sent with it is not spent. A different sale needs its own
`transaction_id`. A `409` without `details` is about the `Idempotency-Key`
instead: a request holding it is still in flight, or one did not finish.

### A click a redirector link re-clicked

A click a visitor came back to through a redirector link has a row for each
visit ([Clicks](09-clicks.md#a-click-a-redirector-link-re-clicked)). A
conversion on it is credited to its latest visit: `campaign_id` is the
campaign that visit was on, whose payout mode applies and whose payout is
the default, and `click_time` is that visit's. Before
1.9.79 it took whichever visit the database read first, usually the first.
The same holds for the pixels and postbacks, Update Subids, revenue uploads,
goals and app installs, and `GET /clicks/{id}/conversions` shows the latest
visit's value.

The per-campaign postback (`pb.php?acip=…&subid=…`, with or without `event=`;
also `p202_token` or a signature when the account is in mode `token`, and a
signature in mode `signed`) accepts a
click any of whose visits was on the campaign it names, when that campaign
is the click's account's, and credits the latest visit: the network posts
back for the offer it sold, which may be on any visit of the click.
Before 1.9.79 only the campaign of the visit the database read first was
accepted. Any other click is answered `404` "Unknown subid for this
campaign", as before.

### Line items need a customer

`items` are stored on the customer's revenue event and `customer_crm` on the
customer record, so both need a customer. One resolves from, in order:
`customer_id`, `customer_ref` (a customer is created for a new one), the
customer already linked to the click (an earlier conversion on it named one),
and the account's customer c-param (LTV settings: which of the click's c1–c4
carries your customer id, `user_ltv_customer_cparam`). When none does, the conversion is refused with `422`
naming `items` (and `customer_crm`, when sent) and saying to send
`customer_ref` or `customer_id`; nothing is written, and an `Idempotency-Key`
sent with it is not spent. They used to be dropped, the conversion recorded
without them and answered `201`.

```json
{"error": true, "status": 422,
 "message": "No customer is linked to this conversion, so its items would be stored nowhere: nothing was recorded",
 "field_errors": {"items": "line items are stored on the customer's revenue event, and no customer is linked to this conversion (the click has none, and none was named): send customer_ref (your id for the customer, with customer_ref_type) or customer_id (`p202 ltv customers`) with it. Nothing was recorded."}}
```

The pixels and postbacks (`gpb.php`, `gpx.php`, `upx.php`) take one product
as `sku` / `product_id` (+ `product_name`, `qty`, `unit_price`) and a
customer as `cust` (+ `cust_type`). They have nobody to answer, and refusing
would lose the conversion as well, so a hit whose product finds no customer
records the conversion without the product and writes a line to the PHP
error log: `p202 conversion <conv_id> on click <click_id>: items not stored,
no LTV customer is linked to the click …`. Send `cust=` on such a pixel.

### Nested objects

`customer_crm` and each entry of `items` are read as strictly as the body
itself: a key they do not take is a `422` naming it with its place in the
body (`customer_crm.frist_name`, `items.0.unit_pirce`), every refused field
is listed in one answer, and nothing is written. They used to be read for
the keys the server knew, so a misspelled key was dropped and the
conversion answered `201` without it.

| Field | Rule |
| ----- | ---- |
| `customer_crm.*` | A string (a whole number is read as its digits) or `null`, at most as long as its column: `first_name`, `last_name`, `city`, `region` 100; `phone` 50; `postal_code` 20; `country` 2 (a two-letter code, e.g. `US`); the rest 255. `email` must be an email address |
| `items.N.external_product_id`, `items.N.sku` | One is required: the product is found, or created, by it. A string (or whole number) of at most 191 characters; a `sku` with no `external_product_id` becomes the key `sku:<sku>`, so it has at most 187 |
| `items.N.name` | A string of at most 255 characters |
| `items.N.quantity` | A number from 0.001 to 999999999.999 (default 1) |
| `items.N.unit_price` | A number from -999999999.99999 to 999999999.99999 |
| `items.N.amount` | A number from -99999999999.99999 to 99999999999.99999; default `unit_price × quantity`, which must fit too |
| `items.N.price` | The product's list price: a number from 0 to 999999999.99999 |

A number is a JSON number or a string holding one (`"25"`); anything else
(`"abc"`, `true`) is refused, never stored as 0. The lines of a negative
payout (an adjustment) are stored negative, amount and quantity, whichever
sign is sent. `POST /ltv/revenue` reads its `items` and `customer_crm` by the
same rules.

### Hashed email and phone

`hashed_email` and `hashed_phone` let an ad platform match the sale to the
person who bought, when no LTV customer with an email or phone is linked to
it. Each is a SHA-256 written as 64 hex characters, or a list of up to two.
An address or number that is not hashed is refused with a `422` and is not
kept.

Platforms clean a value up differently before they hash it, and each matches
only its own form. Send both when they differ:

| | Meta, ChatGPT Ads, LinkedIn, TikTok | Google Ads, Google Analytics 4 |
| --- | --- | --- |
| Email | trimmed, lower case: `jane.doe+news@gmail.com` | the same, and for gmail.com no dots and no `+tag`: `janedoe@gmail.com` |

| | Meta, ChatGPT Ads, LinkedIn | Google Ads, Google Analytics 4, TikTok |
| --- | --- | --- |
| Phone | the digits with the country code: `15551234567` | the same after a `+`: `+15551234567` |

TikTok is sent one email and one phone: the linked customer's or, with none,
the first of each list. So put the plain email and the phone with the `+`
first when you send to TikTok.

They go to a [destination](../features/destinations.md) only where *send
hashed email and phone* is on, beside the linked customer's own. They are
kept for 90 days, the longest any platform takes a sale for, and are deleted
sooner with the conversion, its customer or the visitor's data. For a visitor
who refused consent they are not kept at all: the sale is recorded and the
answer says `contact_hashes_not_kept`. A reversal takes none.

## Signed conversions

`POST /conversions/signed` records a conversion for a sender that should not
hold an API key: a shop's server, a CRM or an automation tool. It takes the
same body as `POST /conversions` and is signed with the account's postback
**signing secret** (Setup › Postback / Pixel, or `p202 conversion
postback-auth get`). That secret records conversions and reads nothing back.

| Header | Value |
| ------ | ----- |
| `X-P202-Timestamp` | Unix seconds, within 300 seconds of the server's clock |
| `X-P202-Signature` | Lower-case hex HMAC-SHA256, keyed with the signing secret (its 64 characters as text), of `P202-CONVERSION-V1\n<timestamp>\n<body>`. The body is signed exactly as sent, byte for byte |

```bash
body='{"click_id":12345,"payout":40,"currency":"EUR","transaction_id":"ORD-1"}'
ts=$(date +%s)
sig=$(printf 'P202-CONVERSION-V1\n%s\n%s' "$ts" "$body" | openssl dgst -sha256 -hmac "$SIGNING_SECRET" | sed 's/^.* //')
curl -X POST https://your-domain.com/api/v3/conversions/signed \
  -H "Content-Type: application/json" \
  -H "X-P202-Timestamp: $ts" -H "X-P202-Signature: $sig" --data-binary "$body"
```

A `201` holds the conversion's `conv_id`, `click_id`, `transaction_id`,
`click_payout`, `currency` and `conv_time`, with `duplicate: true` when it was
on file already. Send a `transaction_id`: the same request sent again is then
one sale. A signature that does not match the account the click belongs to is
a `401`, and so is a click that does not exist, in the same words. After a
rotation the old secret signs for its grace period. `dry_run` and `staged` are
refused, and one address may send 600 requests a minute.

## Example

```bash
curl -X POST https://your-domain.com/api/v3/conversions \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{ "click_id": 12345, "payout": 4.50, "transaction_id": "txn-abc-123" }'
```

## Delete Conversion

`DELETE /conversions/{id}` soft-deletes the conversion, recomputes its click's
value, voids its revenue event (a compensating adjustment) and corrects the
customer's LTV rollups, in one transaction.

A refund can arrive before its sale: a negative `payout` (or a postback's
`amount`) under a `transaction_id` the click has no conversion for. It is
recorded as the correction it states, once per `transaction_id`, and when the
sale arrives the sale is recorded and the refund becomes its reversal: that
first row is deleted and the reversal takes its place, with its time and
amount, in the sale's currency ([Currencies](../features/conversion-currency.md#refunds)).
When two refunds of it came first (the network's and a payment platform's) and
the first took back the whole sale, the second is deleted: a sale is taken
back once. `status: "reversed"` still needs its sale on file.

A reversal nets only while the sale it reverses counts, so deleting a sale
that has a live reversal leaves the reversal row in place but no longer
counting, and voids the reversal's revenue event in the same transaction: a
$10 sale and its -$10 reversal are $0 in the click's value and in the
customer's LTV before the delete, and still $0 after it. Deleting the
reversal afterwards changes nothing further. The traffic-source postbacks
queued for the conversion are settled in the same transaction, as the goals
engine settles an outcome it retires: one not yet sent is cancelled, one
that may have gone out gets a retraction (sent to the pixel's correction URL
where one is set, recorded `suppressed` otherwise). `?dry_run=1` answers what the
delete will do without doing it; a sale with live reversals lists them under
`cascade` (`{"resource": "conversions", "count", "ids", "effect":
"reversal_stops_netting"}`) and says so in `note`.
 Its postbacks are listed as two `notifications` entries, `effect` `postback_cancelled` and `postback_retracted`, each with its `count`.
