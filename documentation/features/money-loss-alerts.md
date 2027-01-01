# Money-loss alerts

A postback or pixel that breaks quietly is the costliest failure in paid
traffic: the campaign keeps buying clicks, and the missing conversions are
found only at the next look. Money-loss alerts watch for it.

They are **on for every account by default**, including accounts that
existed before the upgrade to 1.9.80. The cron job's hourly run checks each
account's campaigns. Turn them off, or change when and where they are sent,
under **Account › Personal settings › Money-loss alerts**. An account that
turns them off stays off through later upgrades.

## What is alerted

**Conversions stopped.** This alert watches conversions as they arrive:
postbacks, pixels and the API. Conversions recorded by an upload (Update
Subids, revenue and conversion uploads) and the values carried over from
before 1.9.79 are left out, because a batch arrives in one second and says
nothing about when its conversions happened. Arrivals are counted in hours,
so a burst within one hour counts once.

A campaign is *steady* when its conversions arrived in at least the minimum
number of different hours in the last 7 days (10 by default). Its usual gap
is the time from its first to its last converting hour in those days, over the
gaps between them. Its usual clicks per converting hour are its real clicks
over those hours. It is alerted when all of these hold:

- no conversion for the multiple you set (5 by default) times its usual gap,
  and at least an hour;
- at least that multiple times its usual clicks per converting hour arrived
  since its last conversion (real clicks: the click filter's are left out);
- a real click in the last two hours, so a paused campaign is not alerted.

The campaign's next conversion ends the incident; if it goes quiet again, it
is alerted again.

**Spend with no conversions.** With a daily cost cap set (0 is no cap), a
campaign whose cost today reaches the cap with no conversion today is alerted,
at most once a day. Any conversion recorded today counts, an upload included.
"Today" is your account's day in its time zone, and cost
is every click's, filtered clicks included, since each was paid for. It is
the campaign's cost in the reports: where the
[spend ledger](../api/29-spend-ledger.md) has a click's ad and hour, what the
platform billed instead of the CPC typed on the tracking link, and the CPC
otherwise. Billed spend counts from the hourly run after it reaches the
ledger; spend in hours no click carried its ad belongs to no campaign and is
not counted.
When today's clicks came from ChatGPT Ads (the `campaign_id` the ChatGPT Ads
tracking template puts on each click, on a traffic source account linked to
an [ad connection](../api/28-ad-connections.md)), the alert names those
ChatGPT Ads campaigns and says where to pause them: Setup › Destinations ›
ChatGPT Ads › campaigns, or `p202 ad-campaign pause`. The webhook payload
carries them as `chatgpt_campaigns` (`connection:campaign` pairs, such as
`3:cmpn_101,5:cmpn_eu1`: each campaign with the ad connection that reaches
it) and `chatgpt_campaign_ids`, and the
alert on Home has a **Pause … in ChatGPT Ads** button for each: it shows the
campaign's status at OpenAI and what pausing changes, and pauses only when
you confirm.

**Postback refusals jumped.** This alert watches the [inbound
log](../api/00-api-integrations.md) (Setup › Inbound Log): every postback and
pixel the install refused for the account, with why. It is alerted when the
last hour holds at least 10 refusals and at least 5 times the account's
average refusals per hour over the 24 hours before: a network that changed
its postback format, a rotated token or signature secret, or a campaign
deleted under a live offer. The message names the hour's most frequent
refusal reasons. An account refused at the same rate all day is not alerted
(its log shows it). The alert is about the account rather than a campaign,
and is sent at most once a day while the jump lasts. Requests the install
could not attribute to an account are not counted.
The alert is suppressed when the log's 5,000-row retention limit may have
removed part of the 24-hour baseline; check the inbound log directly then.
Successful retries and test requests share that limit. Incidents are keyed to
the UTC day, so a continuing spike can be reported again after midnight UTC.

**Click IDs missing.** Google Ads, Microsoft Ads, Meta, TikTok and ChatGPT
Ads add a click ID to each ad click (`gclid`, `gbraid` or `wbraid`;
`msclkid`; `fbclid`; `ttclid`; `oppref`), and Prosper202 keeps it with the
click. A conversion can be sent back to the platform
([offline conversions](offline-conversions.md)) only with that ID, so a
platform whose clicks stop carrying it keeps charging for them and bids
without the conversions. Auto-tagging switched off, a tracking template or a
redirect that drops the query, and a tracking link rewritten without the
parameter all do this silently.

This alert compares each traffic source with itself at the same hours of
the day. For each of the 7 days before, it takes the source's real clicks in
the 6 hours ending at this time of day; a day with at least 10 of them gives
a share carrying the ID, and the usual share is the median of those days
(the higher middle day when their number is even; at least 2 days and 50
clicks). The median is not lowered by an outage that has lasted fewer than
half of those days. A source is expected to send a platform's ID when its
usual share is at least 80%.

The last 6 hours are then tested, the last hour first, then the last two,
and so on: the alert fires when the clicks carrying the ID are significantly
fewer than half the usual share (an exact binomial test; 0.1% per source and
hourly run, split over the hours tested). It takes about 16 clicks without the ID
to be beyond chance, so an outage is caught after its first hour on a source
with 16 or more clicks an hour, after two at 8, and after about 5 at 3; a source at exactly half its usual share is
alerted in fewer than 0.1% of hourly runs, and one at its usual share
practically never. The same test the other way says when the source carries
the ID again.

The message names each source, the ID, how many of its clicks carried it in
the hours tested, and its usual share. Real clicks are the click filter's
survivors, counted at their latest visit; the recent hours read at most the
account's 20,000 latest clicks in them, and each day before at most 5,000. A
source that never carried an ID is not alerted: paste its ad's link into
**Setup › Check Links**, which also checks the link against your trackers.
The alert is about the account rather than a campaign and is sent once per
incident: an incident opens when a source is first found without its ID and
closes when it is found carrying it again, so a source that fails again
later, or a second source that starts failing, is told again, and an outage
that lasts days is told once. An incident not seen to close within 7 days
(the alerts were off, or the source sent nothing) is forgotten, so it cannot
pass a new drop off as itself. Which incidents are open is kept with the
alerts' other records; the click IDs are the ones the click path already
keeps.

**Link down.** Offers are paused and landing pages break without notice, and
the ads keep sending visitors to them. Once an hour the cron job checks every
offer URL and landing page your clicks went to in the last 7 days, and every
destination of the redirectors those clicks went through, with each
redirector's default. A link is down when two checks in a row fail: the
second an hour later, or a few seconds later when the answer is one an hour
would not change (HTTP 404 or 410, a certificate browsers refuse). One alert
names the links that are down; another that goes down later is told again.

What is checked depends on the link:

- A **landing page** is opened, and its redirects are followed, up to 10.
- An **offer URL** is not opened, because a network can count that as a
  click. Its host is looked up and connected to, and its certificate is
  checked, which no network counts. That finds a site that is gone; it does
  not find an offer the network has paused. **Open each offer link once a
  day** (off by default) opens it as a landing page is, once a day, and
  again the next hour when that failed or found something new. While it is
  down it is opened once an hour, so you hear when it is back.

An answer that may be only for this check (HTTP 401, 403, 405, 406, 407,
408, 425, 429, 451 or 999) is shown as *Can't tell* and never alerted. So is
a URL whose host is filled in for each click, or that names a private
address. In a URL that is opened, each `[[token]]` is sent as `p202check`.
When three or more sites were checked and none answered, the server
Prosper202 runs on is likelier to be offline than all of them down, so a link
then takes four failed checks to count as down. A run stops after 90 seconds and the next one starts
with the links not checked for longest.

**Link goes somewhere new.** For a link that is opened, the check keeps the
hosts it goes through and whether your click's values (the `[[subid]]` and
the others) are still in the address it ends on. When two checks in a row
find a route never seen before, or the values gone, you are alerted once,
and the new route is then a known one: up to 10 are kept, so a network that
takes turns between a few domains is told once for each. A `www.` added or
dropped, a step to https and a new path on the same host are not changes.

**Switch off a redirector rule while its links are down** (off by default)
switches a rule off when every link it sends to is down and the redirector's
default answers, so its visitors go to the next rule that matches or to the
default. The rule is switched on again when one of its links answers, or
when you turn this, the link checks or the alerts off. A rule you switch back
on yourself is left on until its links have answered again.

**Setup › Check Links** lists the links being watched and what the last
check found, as `p202 alert links` and [`GET
/users/{id}/watched-links`](../api/14-users.md#money-loss-alert-endpoints)
do. To check none, turn off **Check my links every hour** on the settings
card.

Conversions are counted by when they arrived. A reversal does not count as
one. Each alert is sent once per incident.

## Where alerts go

Each channel uses your own account's settings. By default all are on,
and each sends only where it has somewhere to go:

- **Email**: your account's email address, sent through the server's
  `mail()`. If the server cannot send email, the failure is logged.
- **Slack**: only if you have set an incoming webhook under Account › API
  integrations.
- **Telegram**: only if you have connected a bot under Account › API
  integrations.
- **Webhooks**: your account webhooks (`p202 ltv webhooks create`, or
  `POST /ltv/webhooks`) subscribed to `alert.conversions_stopped`,
  `alert.spend_without_conversions`, `alert.postback_refusals_spiked`,
  `alert.click_ids_missing`, `alert.link_down`, `alert.link_changed`, or every event (`*`). They are signed and
  retried as every webhook event is; see [the payloads](../api/20-ltv.md).

An account with no email address, Slack webhook, Telegram bot or subscribed webhook
is sent nothing; its alerts are still listed in the app. You can also switch
all of them off and keep the alerts on: they are then shown in the app only.

## In the app

Every alert is also listed on **Home** (the last 7 days) and on the settings
card (the last 30 days) from the moment it is raised, whatever became of its
message: when it was first seen, whether the problem is still going on (the
last hourly run still found it), a link to the page that shows the problem,
and how it was sent, which channels failed and why, and, when nothing took it, which had nowhere to send it. A server whose
`mail()` accepts a message and never delivers it cannot hide an alert there.
The list keeps an alert for 90 days after its problem was last seen.

An alert can be dismissed through the API or the CLI (`p202 attention
dismiss alert-12`, or [`POST
/dashboard/attention/alert-12/dismiss`](../api/34-attention.md)). Home then
leaves it out, with that campaign's earlier alerts of the same kind, and the
settings card marks it Dismissed. The next incident is shown again. The
settings can be read and changed there too
([`/users/{id}/alert-settings`](../api/14-users.md#money-loss-alert-endpoints),
`p202 alert`).

Each message carries the same link when the install's address is known (see
below): the
Inbound Log for conversions that stopped and for refused postbacks, the
campaign for spend with no conversions, Check Links for missing click IDs and for the links being watched. Webhook payloads carry it as `url`.

## Send a test alert

**Send a test alert** on the settings card sends a harmless alert at once to
every place your saved settings switch on, the way a real one is sent, and
the page then says what each did: Slack took it or why it did not, whether
the server's mail system accepted the email (and what to do when it does not
arrive), and whether a webhook was queued, or every webhook that takes the
alerts is dead or switched off. Webhooks receive it as the event
`alert.test`, on every webhook subscribed to any of the alerts or to every
event. A test is not listed as an alert, and an account can send one every
30 seconds.

Every message ends with a line saying how to turn the alerts
off. The line, and the link to the problem, carry this install's address when
it is known. The host is always the tracking domain stored for user 1, never
the address a request came in on. A cron job fetched through the web server
knows the rest; one run from the command line cannot tell where the install
is served, so it uses the path and scheme a signed-in browser last found,
which is kept whenever Home or the settings card is opened. Until one of
those has been opened, or while no tracking domain is stored, messages name
the page without a link, and the settings card says so.

If every channel tried for an alert fails (Slack answered an error, `mail()`
refused it, the webhook could not be queued), the alert is tried again the
next hour, at most three times per incident. When every webhook that takes the
alert is dead or switched off, webhooks count as failed: the event is held for them, once
however often the alert is tried, and is sent when one is
[revived](../api/20-ltv.md) with what it missed. Failures are written to the PHP
error log, and the alert's row in the app says which channel failed and why.
