# Offline conversions for Google Ads and Microsoft Advertising

Google Ads and Microsoft Advertising bid on the conversions they see. A
conversion that happens on a partner's or advertiser's page, or after a phone
call, never reaches their tag, so their bidding learns nothing from it.
Prosper202 records those conversions against the click that brought them,
and the click came with the platform's click id (Google's `gclid`, `gbraid`
or `wbraid`, Microsoft's `msclkid`). Setup › Offline Conversions writes them
as the platform's offline conversion import file, which you upload once or
let the platform fetch on a schedule.

## The files

| For | Columns | Times |
| --- | ------- | ----- |
| **Google Ads (Data Manager)**: `format=google` | `Google Click ID`, `GBRAID`, `WBRAID`, `Conversion Name`, `Conversion Time`, `Conversion Value`, `Conversion Currency`, `Order ID`, `Ad User Data`, `Ad Personalization`, headers on the first line | the account's time zone, each with its offset (`2026-10-27T02:22:48-04:00`) |
| **Google Ads (Conversions › Uploads template)**: `format=google_uploads` | a `Parameters:TimeZone=<the account's zone>` line, then the same columns without `GBRAID` and `WBRAID` | the account's time zone, each with its offset (`2026-10-27T02:22:48-0400`) |
| **Microsoft Advertising**: `format=microsoft` | `Parameters:TimeZone=+0000`, then `Conversion Name`, `Conversion Time`, `Conversion Value`, `Conversion Currency`, `Microsoft Click ID`, `Hashed Email Address`, `Hashed Phone Number` (the last two empty) | UTC (`+0000`): Microsoft's time zones are its own names |

Google now recommends its Data Manager for offline conversions, and its
field list has a GBRAID and a WBRAID beside the GCLID, so the Data Manager
file sends every id a click came with. Google's classic Uploads template
documents only the `Google Click ID` column, so its file sends only clicks
with a gclid, and counts the rest as left out. Every time is written with
the offset in force at that conversion's own instant, so a file that spans a
daylight-saving change is right on both sides of it.

Each line's value is the amount the conversion counts for in Prosper202,
net of a partial refund, in the currency that conversion recorded
([Currencies](conversion-currency.md)): your account's, unless the account's
currency was changed since or the amount was recorded in another. A
conversion with no currency recorded is left out and counted (`no_currency`). Microsoft takes three decimals,
so its values are rounded to three. A conversion with no value is sent as 0.

`Order ID` is `P202-` and the conversion's own id. It is the same every time
the conversion is sent, so Google counts a conversion it receives twice once.
Microsoft has no order id column.

Both platforms also count one conversion per click and conversion time, to
the second, ignoring any other, whatever its Order ID: Google's click is the
gclid a line is sent with (in the Data Manager file, its gbraid or wbraid
when it has no gclid), case and all; Microsoft's is the msclkid. So when two
conversions on one click share a second (two sales an accumulate campaign
records at once), the one recorded first is sent at its own second and the
other at the next second no conversion on that click holds. A conversion is
sent at the same second on every fetch, even after another on its click is
refunded or deleted, and that second is the one to name when you retract or
restate it in Microsoft Advertising (Google's adjustments can name it by its
Order ID). One case moves it: a conversion recorded later at exactly the
second it was moved to takes that second, and the platform then counts the
moved one twice and the later one not at all.

## Which conversions are sent

Only conversions whose click Prosper202 was told, not guessed. Every
conversion records how its click was found (`match_method`): named by the
postback, the pixel's subid, an API call or an upload (`click_id`), or by a
tracking cookie in the converting browser (`cookie`). Those are sent. A
click found by the landing page's visitor id, or guessed as the latest click
of the visitor cookie or from the visitor's IP address, is not: a guess sent to the platform would
teach its bidding clicks the conversion may not have come from. Conversions
recorded before 1.9.79, which kept no record of how their click was found,
are not sent either.

A conversion of a visitor who refused consent (`p202_consent`) is never
sent, by the rule [destinations](destinations.md#privacy-and-personal-data)
follow: one credited to a click that was refused, on a visit of it or on
the request of any of its conversions or goal events, and one that replaced
a refused conversion are left out and counted (`refused_consent`). A file
is made when it is asked for, so one made after a refusal leaves out a
conversion of that click that a destination, or an earlier file the
platform fetched, already sent. Until the 1.9.80 upgrade has stored where refusals are
kept, the file is not made at all rather than send a refused visitor.

A conversion on a click that looks like a bot, with nothing that confirmed the
sale, is left out and counted (`bot_click`), by the rule
[destinations](destinations.md#a-click-that-looks-like-a-bot) follow, which
says how to confirm one.

A conversion is also left out when it no longer counts (deleted, refunded in
full, replaced by a later conversion on its click), when its click came with
no id from the platform or one not in the platform's form (Microsoft documents
its msclkid as 32 hexadecimal digits), when the click is more than 90 days old
(neither platform imports a conversion that long after its click), when the
click is less than 6 hours old (the platforms may not have processed it yet;
the next fetch sends it), or when it has no conversion name. The page, `GET
/conversions/offline-export/summary` and `p202 conversion offline-export
--summary` count every conversion left out, by reason; the
[API reference](../api/10-conversions.md#offline-conversion-files) lists
them all.

## Conversion names

Each line names the conversion action (Google Ads) or the offline conversion
goal (Microsoft Advertising) it counts toward, and the platform matches the
name exactly, capitalisation included. Create the action or goal in the
platform first (Google: an *Import* conversion action, *Track conversions
from clicks*; Microsoft: an *Offline conversions* goal, which needs two hours
before it takes uploads), then type its name on the page: one for the account,
which every campaign without its own name uses, and one per campaign where
campaigns count toward different actions. A campaign with neither has its
conversions left out.

## Consent (Google)

Google asks for the `Ad User Data` and `Ad Personalization` columns with
traffic from the European Economic Area. For a visitor placed outside Europe
a file states what you choose for it, `Granted` or `Denied`, or leaves the
columns empty.

A visitor who may be in Europe (one GeoIP cannot place included) is in a
Google file only when their own yes is [recorded](consent.md#the-record) for
that click with no refusal or withdrawal beside it, the yes the
[destinations](destinations.md#privacy-and-personal-data) ask for. Unlike
them, a file does not read your privacy setting: under `eu` or `all` such a
visitor is still in the file. Their line
says `Granted` for `Ad User Data` and leaves `Ad Personalization` empty (or
`Denied`, when you chose that), whatever else you chose. Without a recorded
yes, or in a file for which you chose `Denied` for `Ad User Data`, the
conversion is left out and counted (`no_recorded_yes`). Microsoft's file has
no consent columns and no such rule: it leaves out only refused visitors.

## Uploading a file once

Download the file on the page (or `p202 conversion offline-export --format
google --output google-ads.csv`), then:

- **Google Ads**: Goals › Conversions › Uploads, upload the file. For the
  Data Manager file, use Data Manager's file source and map each column to its
  field (Google Click ID to GCLID, GBRAID, WBRAID, Conversion Time to the
  conversion date and time, Conversion Value, Order ID).
- **Microsoft Advertising**: Conversions › Offline conversions › Uploads ›
  Upload.

A download covers the last 90 days unless you choose fewer.

## Letting the platform fetch it

A fetch URL serves the file to the platform on its schedule, so the upload
runs itself. Make one on the page for each platform (and, where the platform
wants one file per conversion action, one per action: *Only conversions
named* under Advanced). The URL is shown **once**, when it is made: copy it
then. Prosper202 keeps only a fingerprint of its key, so neither the page nor
the database can show it again; a lost URL is replaced, which ends the old
one at once, and deleting the URL ends it too. A URL stops answering when its
account is deactivated or its role no longer reads campaign data.

- **Google Ads**: Goals › Conversions › Uploads › Schedules, a new schedule
  from HTTPS, or Data Manager's HTTPS source for the Data Manager file.
  Google fetches only `https://` URLs, so the install's tracking domain needs
  HTTPS.
- **Microsoft Advertising**: Conversions › Offline conversions › Schedules ›
  Schedule, HTTPS.

Both ask for a user name and a password beside the URL. The URL carries its
own key, and Prosper202 reads neither field, so enter anything.

Schedule a daily fetch. A URL sends the last 7 days by default (2 to 90):
every fetch sends the window again, and the platforms count a conversion they
already have once, so a window longer than the time between fetches loses
nothing when a fetch fails, and a conversion held for its click's first six
hours is still in it the next day. The page shows when each URL was last
fetched and how many conversions it sent.

### Moving from the paid 1.9.56 feed

Paid 1.9.56's Google Ads schedule URL,
`…/tracking202/static/feeds/google/offlineconversions/?cn=…&ac=…`, answers
`410 Gone` from 1.9.80, with these steps in its body, so the schedule shows
as failed in Google Ads. Its user name and password are not carried over.

Prosper202 notes each fetch of the old address. While Google Ads keeps
fetching it and a schedule is not moved yet, Home and Account Overview say
that your Google Ads conversion uploads have stopped, with a link to where
it is moved. Setup › Offline Conversions opens with **Your old Google Ads
feed**: each schedule by the conversion action (`cn`) and campaign (`ac`) its
address carries, and when Google Ads last tried it. **Move it over** saves
that conversion action as the Google name of the campaign (of *Every other
campaign* for `ac=--`) and makes a fetch URL for that name in the Google Ads
Uploads template format, last 90 days, as the old feed sent. The URL is shown
once: paste it into the schedule in Google Ads in place of the old address.
The schedule stays listed, as moved, until Google Ads stops fetching the old
address; **hide** takes it off the page until it is fetched again. When the
campaign already has another Google name, the button asks before replacing
it.

The old address takes no sign-in, so the list repeats what a request to it
said: a schedule naming one of your campaigns is shown to you, one naming
every campaign to each user who may export, and nothing changes until you
press the button. Home and Account Overview mention a schedule naming every
campaign only to an account that already sends conversions to Google (it has
a Google conversion name or a Google fetch URL). At most 50 schedules are
noted, 5 for one campaign, each shown for 35 days after its last fetch; when
there is no room, one not fetched for 2 days gives its place up, and an
address naming a campaign this install does not have is not noted. **hide**
on a schedule naming every campaign hides it for every user. A campaign has
one Google name, so moving a second schedule of the same campaign replaces
the first one's name (the button asks first).

By hand it is the same two steps: under *Conversion names*, enter the
schedule's `cn` value on the row of the campaign its `ac` named, or on
*Every other campaign* for `ac=--`; make a fetch URL in the Google Ads
Uploads template format (90 days matches the old feed), and replace the
schedule's URL with it.

## What a fetch does not do

A conversion the platform already has stays there: a refund, a deletion or
a later conversion that replaces it on its click is not sent as a change.
Retract or restate it in the platform (Google's and Microsoft's conversion
adjustments).

## The platforms' documentation

The files follow these pages, read in October 2026:

- Google Ads: [Import conversions from ad clicks into Google Ads using files](https://support.google.com/google-ads/answer/7014069),
  [Guidelines for importing offline conversions](https://support.google.com/google-ads/answer/15081888),
  [Data Manager: prepare your data for import](https://support.google.com/google-ads-data-manager/answer/14184381),
  [Data Manager: HTTPS data source](https://support.google.com/google-ads/answer/14605515),
  [Set up offline conversions using GBRAID](https://support.google.com/google-ads/answer/17371255).
- Microsoft Advertising: [Tracking offline conversions](https://learn.microsoft.com/en-us/advertising/msa-help/hlp_ba_conc_uetv2offlineconversion)
  and its CSV template.
