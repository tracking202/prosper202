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

- The key is hex: decode it to its 32 bytes and sign with those, not with the text.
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
each click is a journey of one. The click's own cookies are listed, with which
of them a refusal stops, in
[What to put in your privacy policy](privacy-policy.md#cookies-on-your-tracking-domain).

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
setting. Two cookies stay, until the browser closes: `tracking202pci` and
`tracking202outbound`, which name the page's click to its links.

A link out of a landing page that carries the refusal is taken for the click its
URL names, or for one the browser's cookies name when that click itself was
refused, as the pageview's is when it carried the refusal. The click is counted as
leaving the page, the offer is sent its `subid`, and its sale is in your reports
and sent to no ad platform. Any other click a cookie names, an earlier visit's
that did not refuse, is not used, and no click is found by the visitor's IP
address: the visitor reaches the offer the link names, the offer is sent no
`subid`, and no click is counted as leaving. An advanced page's redirector link
(`go.php?rpi=`) still reads such a click to choose the offer, as its rules may ask
for that click's `c1`-`c4`, UTM values, keyword or referrer. A redirector link with
`?lpr=` records a new click.

`p202.consent(false)` on a page already counted stores the refusal with that
pageview's click a moment later, and the page's links then work the same way. A
link followed before that is stored, or on a page whose choice did not reach the
tracker, sends no `subid`.

A conversion pixel then finds the click only if it names it, by the `subid` or an
ad platform's click id. A postback finds it by the `subid` the offer was sent, so
a click-out that sent none is not credited with its sale. That is the case above,
and a page's link that names no click in its URL (`go.php`, `off.php`) in a browser
that keeps no cookie of your tracker from the page (Safari, Firefox).

One refusal also stops the guess by IP address for everyone at that address, on
your account: the refused visitor's pixel arrives with no click cookie and does
not say they refused, so a guess could give their sale to someone else there.
While a click from the address was refused in the lookback, or made in it and
refused, a conversion pixel that names no click credits none (30 days, the
[same-IP fallback](../api/14-users.md#same-ip-fallback-user_pref_same_ip_fallback)),
a `?lpr=` link records a new click (30 days), and an advanced page's link that
names no click sends the offer no `subid` (24 hours). At an office, or on a mobile
network, one visitor's refusal does this to all of them, and their conversions
need the `subid` or the click cookie; under a privacy setting
that masks addresses, to a whole block of them.

A known customer who refuses has no further page events recorded; a conversion
that names them still adds to their revenue. The pageview is given no
personalization token and is not added to the customer's record. The landing
page's script removes the token an earlier visit left (`tracking202p13n`, and
its fingerprint `tracking202p13nh`), sends no event with it (`t202Track()`,
scroll depth, video progress, time on page) and does not ask for the customer's
fields. The tracker stores no such event, and answers no field, when the request
carries a refusal or the token's click was refused. It stores no
`p202.track()` event of a request that carries one either. A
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

## Limits

- **What a refusal does not undo.** A `p202vid` cookie set before it is not
  removed: requests that carry the refusal do not read it, a later one that
  carries none does. A link that carries no refusal is still taken for the
  refused click its URL or the browser's cookie names, sends the offer its
  `subid`, and then removes the click cookies. A pageview that takes a click
  which another request refused can still be given a `p202vid`. A refusal that
  only a link out of a landing page carries is not stored with the page's click,
  so it does not stop the guess by IP address. While the tracker's database
  cannot be reached, only the request's own refusal removes the click cookies:
  one stored earlier cannot be read.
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
