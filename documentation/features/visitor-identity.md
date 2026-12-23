# Visitor identity

Multi-touch attribution needs to know which clicks belong to one person.
Prosper202 links clicks with first-party signals only. It never uses IP
addresses, user agents or fingerprinting, because those merge strangers
behind the same office or carrier network.

## What links clicks

| Signal | Set by | Links |
|---|---|---|
| `p202vid` cookie | The tracking domain, on every redirect (`dl.php`, `rtr.php`). Random, `HttpOnly`, `SameSite=Lax`, kept up to 400 days | Clicks through your tracking links in one browser |
| `p202lpid` | `landing.php`, the script your landing pages already load. It keeps a random id in the landing page's own storage, sends it with the pageview and adds it to links into your tracker when they are followed | Clicks on your own sites, even where the tracking domain's cookie is cleared |
| Signed customer id | `cust` with `cust_sig` on a tracking link, pixel or postback, or `customer_ref` on `POST /api/v3/conversions` | One person across browsers and devices |

Only a hash of each value is stored. None of them is passed on to an offer:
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
An id without a valid signature is still recorded for lifetime value, and
links nothing.

Landing page personalization shows a customer's fields only for a signed id.
When the account names a c-param (`c1`–`c4`) as its customer id, sign that
value as `custom:<value>` and send it as `cust_sig`.

A REST API caller is already authenticated, so `customer_ref` on
`POST /api/v3/conversions` links without a signature.

Rotating the key (`p202 user identity-key rotate`) stops every signature made
with the old key. Clicks already linked stay linked.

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
each click is a journey of one.

After a refusal the click cookies (`tracking202subid` and its per-campaign and
proof copies) are not set either, by any link: not when the request carries
the refusal (`p202_consent`, Global Privacy Control), and not when an earlier
request of the click did, as when a visitor who refused on the landing page
follows its link. The ones an earlier click left, of any campaign, are removed
by every such link and by the refused pageview, or a pixel would credit that
click with this visit's conversion. (A browser holding many has up to 16 removed
an answer, the general ones and this campaign's first.) `p202.consent(false)`
itself removes those on the page's own site; the tracker's go with the page's
next link or pageview. A campaign's
`identity_signals` is no refusal and leaves them alone, and so does the privacy
setting. Two cookies stay, until the browser closes, because the page's own
links need them to lead to the right offer: `tracking202pci` and
`tracking202outbound`.

A conversion pixel then finds the click only if it carries the `subid`. A
postback finds it by the `subid` the offer was sent, and one link can send none:
a simple landing page's redirect link (`go.php?lpip=`) in a browser that keeps
no cookie of your tracker from the page (Safari, Firefox) knew the click only
by its click cookie.

A known customer who refuses has no further page events recorded; a conversion
that names them still adds to their revenue. The pageview is given no
personalization token and is not added to the customer's record. The landing
page's script removes the token an earlier visit left (`tracking202p13n`, and
its fingerprint `tracking202p13nh`), sends no event with it (`t202Track()`,
scroll depth, video progress, time on page) and does not ask for the customer's
fields. The tracker stores no such event, and answers no field, when the request
carries a refusal or the token's click was refused. A
visitor the privacy setting holds back who has not answered has not refused, and
keeps a token they already had.

A refusal holds for the click: once the tracking link, a click through a
rotator, the landing page's pageview, or a conversion pixel, postback or
goal event of the click refuses, no conversion of that click is sent to a
[destination](destinations.md) (GA4, Google Ads, ChatGPT Ads) or in an
[offline conversion file](offline-conversions.md), whatever a later request
or a later visit of the same click carries, a click-through or a conversion
that consents included; one already sent stays sent. A refusal is read on
its own click only: a new ad click starts fresh. The same holds for the
click's traffic source: none of its pixels (the Meta Purchase pixel
included) fires and none of its postbacks is sent. Your reports still count
those conversions, and the conversion webhooks to your own endpoints are not
changed by this. [Destinations](destinations.md#privacy-and-personal-data)
lists which requests can carry a refusal and which cannot.

The privacy setting ([`user_pref_privacy`](../api/14-users.md#privacy-user_pref_privacy))
withholds the `p202vid` cookie too: a visitor it holds back is neither given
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

A visitor given no `p202vid`, held back by the privacy setting or by any
switch above, is not matched to a click by IP address either: a conversion
pixel that names no click guesses none for them, whatever the account's
[same-IP fallback](../api/14-users.md#same-ip-fallback-user_pref_same_ip_fallback).

Once a click is stored as refused, the fallback guesses nothing for its IP
address for 30 days, on that account. The refused visitor's pixel arrives with
no click cookie and does not say they refused, so a guess could give their sale
to someone else at the same address. The cost: other visitors at that address
are not matched by it either in that time, and their conversions need the
`subid` or the click cookie.

## Limits

- **What a refusal does not undo.** A `p202vid` cookie set before it is not
  removed: requests that carry the refusal do not read it, a later one that
  carries none does. On a refused request itself, a landing page's link still
  follows the click its cookie names to reach the right offer, and an advanced
  page's link that names no click still looks for one by IP address. A pageview
  that takes a click which another request refused can still be given a
  `p202vid`. And a refusal that only a link out of a landing page carries
  removes the click cookies but is not stored with the click, so it does not
  stop the same-IP fallback.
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
