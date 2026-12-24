# Visitor identity

Multi-touch attribution needs to know which clicks belong to one person.
Prosper202 links clicks with first-party signals only. It never uses IP
addresses, user agents or fingerprinting, because those merge strangers
behind the same office or carrier network.

## What links clicks

| Signal | Set by | Links |
|---|---|---|
| `p202vid` cookie | The tracking domain, on every redirect (`dl.php`, `rtr.php`). Random, `HttpOnly`, `SameSite=Lax`, kept 90 days from the last visit unless you set another lifetime (`user_pref_visitor_cookie_days`, at most 395 days) | Clicks through your tracking links in one browser |
| `p202lpid` | `landing.php`, the script your landing pages already load. It keeps a random id in the landing page's own storage, sends it with the pageview and adds it to links into your tracker when they are followed | Clicks on your own sites, even where the tracking domain's cookie is cleared |
| Signed customer id | `cust` with `cust_sig` on a tracking link, pixel or postback, or `customer_ref` on `POST /api/v3/conversions` | One person across browsers and devices |

Only a keyed hash of each value is stored: pseudonymous data, not anonymous, since
it still singles out one browser. The [cookie declaration template](cookie-declaration.md)
has the wording for your visitors. None of them is passed on to an offer:
the redirect drops `p202lpid`, `cust`, `customer_ref`, their `_type` fields,
`cust_sig` and `p202_consent`. The customer id, its signature and
`p202_consent` do go on to your own landing page when a redirector sends the
visitor there, so the page can personalise and honour the refusal.

## Signing customer ids

A customer id on a public pixel is something anyone can send. It joins
journeys only when your own server signs it with your account's linking key:

```
cust_sig = hex(HMAC-SHA256(linking_key, "<cust_type>:<cust>"))
```

- `cust_type` is one of `custom` (the default), `email_md5`, `email_sha256`,
  `esp_id`, `merchant_id` or `subid`.
- Sign email digests in lower case.
- Get the key with `p202 user identity-key get <user_id>` or
  `GET /api/v3/users/{id}/identity-key`. Keep it on your server.

```php
$sig = hash_hmac('sha256', 'email_sha256:' . strtolower($digest), hex2bin($linkingKey));
```

```js
const sig = require('crypto').createHmac('sha256', Buffer.from(linkingKey, 'hex'))
  .update('custom:' + accountId).digest('hex');
```

```python
sig = hmac.new(bytes.fromhex(linking_key), f"custom:{account_id}".encode(), hashlib.sha256).hexdigest()
```

Then add `cust=<id>&cust_type=<type>&cust_sig=<sig>` to the link or postback.

To check your code, compare it with `p202 user identity-key sign --cust <id>`,
which signs an id with your account's key and prints the text it signed. Its
`--help` carries a test vector, held to
`tests/fixtures/app-sdk-contract/customer-id.json`.

An id without a valid signature is still recorded for lifetime value, and
links nothing.

Landing page personalization shows a customer's fields only for a signed id.
When the account names a c-param (`c1`–`c4`) as its customer id, sign that
value as `custom:<value>` and send it as `cust_sig`.

A REST API caller is already authenticated, so `customer_ref` on
`POST /api/v3/conversions` links without a signature.

Rotating the key (`p202 user identity-key rotate`) stops every signature made
with the old key. Clicks already linked stay linked.

### The hashing key is replaced on its own

No cookie value or customer id is stored: the graph keeps an HMAC-SHA256 of
each, under a second key of the account that is never shown. The hourly cron
replaces that key every 400 days and still reads the old one for another 400.
A signal seen in that time is stored again under the new key, so the visitor
stays one person. After it, the rows left under the old key are deleted and
the old key with them, and what it hashed can no longer be matched to anyone.
A visitor, or a signed customer id, not seen for that long starts as a new
visitor; the clicks linked before stay linked. An account whose hashing key is
not random (all zeros, a value copied from an example) gets a new one within
the hour.

## Consent

One switch turns all of it off:

- `p202_consent=0` on a tracking link. Present, anything but `1` refuses
  (`false`, `off`, an empty value), on the tracking link and on the landing
  page alike;
- `p202.consent(false)` on a landing page (remembered, and sent on every
  pageview and followed link); `p202.consent(true)` turns it back on. The
  pageview is sent once the page's scripts have run, so a consent tool that
  calls it right after the snippet stops the first pageview too. A tool that
  decides before the snippet loads can set `window.p202 = {consent: false}`;
- a campaign's `identity_signals` set to `0` (API and both CLIs). Its
  landing pages then read, create and send no landing-page id either.

Then no `p202vid` cookie is set or read, the landing-page id is deleted, and
each click is a journey of one. The click's own cookies are listed, with which
of them a refusal stops, in
[What to put in your privacy policy](privacy-policy.md#cookies-on-your-tracking-domain).

A refusal holds for the click: once the tracking link, a click through a
rotator, the landing page's pageview, or a conversion pixel, postback or
goal event of the click refuses, no conversion of that click is sent to a
[destination](destinations.md) (GA4, Google Ads, ChatGPT Ads) or in an
[offline conversion file](offline-conversions.md), whatever a later request
or a later visit of the same click carries, a click-through or a conversion
that consents included; one already sent stays sent. A new ad click
starts fresh; the visitor's earlier clicks do not
([When a visitor withdraws](#when-a-visitor-withdraws)). The same holds for the
click's traffic source: none of its pixels (the Meta Purchase pixel
included) fires and none of its postbacks is sent. Your reports still count
those conversions, and the conversion webhooks to your own endpoints are not
changed by this. [Destinations](destinations.md#privacy-and-personal-data)
lists which requests can carry a refusal and which cannot.

The privacy setting's cookie and consent switches
([`user_pref_privacy`](../api/14-users.md#privacy-user_pref_privacy))
withhold the `p202vid` cookie too: a visitor it holds back is neither given
one nor read for one, as they are given no click cookie. A new account starts
at `eu` (since 1.9.79), so while it is there its visitors from Europe, and
every visitor GeoIP cannot place, get none. Nor do the landing-page id and a
signed customer id link such a visitor until they say yes on the page
(`p202.consent(true)`, the consent banner or the page's consent tool;
[Consent](consent.md)): until then the page keeps and sends no id, and a
click's request that carries one is not linked. `p202.track()` ([web events](../api/23-events.md)) finds
the visitor's click by the landing-page id alone, so it sends nothing either.

Global Privacy Control (the `Sec-GPC: 1` header, `navigator.globalPrivacyControl`)
is read as `p202_consent=0` on every click, landing page, link into the
tracker and conversion pixel a browser loads, whatever the privacy setting: a refusal, which a yes does not
override.

A visitor's consent cookies (IAB TCF v2, GPP, US Privacy) can answer for them
too: see [Consent cookies on clicks](consent.md#consent-cookies-on-clicks).

A visitor who refuses is set no click cookie either, on the tracking domain or
on your page. Their click is recorded, and an offer reached straight from the
link is handed its id, so a postback credits the sale. What only a cookie would
connect is not credited: a pixel that names no click, and the way from a landing
page to the offer, which then gets an empty `[[subid]]`.

### When a visitor withdraws

A refusal (`p202_consent=0`, Global Privacy Control, a consent cookie's no,
or `POST /consent`) also undoes what was linked before, for the account whose
link they followed:

- The click the refusal names is unlinked: its rows in the identity graph are
  deleted, and it counts as refused, so its later conversions are sent to no
  traffic source.
- When the request carries the browser's own `p202vid` cookie, the response
  expires it, and the same is done to every click of the account that cookie
  was seen on. The clicks and conversions themselves stay in your reports.
- That id is marked withdrawn, as a hash, for 410 days, longer than any cookie
  can last. A copy that comes back links nothing and is expired again. The
  visitor gets a new id only by saying yes.

Without the cookie, a refusal reaches its own click and no other: click ids can
be guessed, and a landing-page id travels in any link copied from the page, so
neither shows whose earlier visits they are. A browser that blocks the
cookie has no earlier visits linked by it, but those linked by its landing-page
id stay linked. A deletion you run removes them:
[Privacy](../api/34-privacy.md#delete), with `include_linked`.

A long history is finished by the hourly cron. Other accounts of the install
keep what they hold: the visitor answered this one. A signed customer id is
your own record of a customer and stays; delete the customer to remove it.

The cookie's lifetime starts again on each visit that may set it. A visitor
whom a switch now holds back, without refusing, is sent none, so it runs out.
Upgrading to 1.9.83 shortens it from 400 days to 90 at the visitor's next
visit; set `user_pref_visitor_cookie_days` for longer, up to 13 months.

A visitor given no `p202vid`, held back by the privacy setting or by any
switch above, is not matched to a click by that cookie or by IP address either: a
conversion pixel that names no click infers none for them, whatever the account's
[same-IP fallback](../api/14-users.md#same-ip-fallback-user_pref_same_ip_fallback).

## Conversions matched by the visitor cookie

A pixel (`gpx.php`, `upx.php`, `px.php`) whose request carries no subid and no
click cookie credits the visitor's latest click of the last 30 days, when the
browser sent `p202vid`. The clicks are the person's, not the browser's: a
signed customer id that joined two devices joins their clicks here too. The
conversion's [`match_method`](../api/10-conversions.md#how-each-conversions-click-was-found)
is `visitor_cookie`, labelled as inferred, and no ad platform is sent it. A
quarantined id, a click whose last visit refused consent and another account's
clicks are never matched.

`p202vid` is `SameSite=Lax`, so a browser sends it with a pixel only when the
page and the pixel are on the same site. On a tracking domain of its own the
match does not happen; served from [a path of your site](path-mode.md) it does.

## Limits

- **Browsers clear redirect-domain cookies.** Safari and Chrome's bounce
  tracking protections reset state for domains a visitor only passes
  through. Journeys undercount there. The landing-page id helps, and Safari
  still caps script-written storage at seven days without a visit.
- **A landing page on another site gets no tracker cookie from its pageview.**
  The pageview links by `p202lpid` alone; the tracker's cookie is set when the
  visitor follows a link into the tracker.
- **Cross-device needs signed customer ids.** Without them, one person on
  two devices is two visitors.
- **Nothing before the upgrade.** Clicks recorded before this release have no
  visitor, and cannot be given one.
- **Shared ids are quarantined.** A signal that joins more than 20 visitors,
  such as `cust=test` in QA or a shared kiosk, stops linking and is still
  recorded.
