# Visitor consent

Prosper202's landing page script asks before it links a visitor whom the
account's privacy setting holds back, and takes the answer from a built-in
banner, from the page's own consent tool, or from one line of JavaScript.
This page is the page's side; the account's settings are in
[Users › Visitor consent](../api/14-users.md#visitor-consent).

This is a description of what the software does, not legal advice. Whether
it is enough for your traffic, your wording and your consent tool is a
question for your own counsel. What the software stores and sends, for your
privacy policy, is listed in [What to put in your privacy policy](privacy-policy.md).

## Who is asked

The privacy setting's *Ask for consent first* switch
([`user_pref_privacy_consent`](../api/14-users.md#privacy-user_pref_privacy))
decides. Under `eu`, where a new account starts, every visitor GeoIP does
not place outside Europe is asked; under `all`, everyone; under `disabled`,
no one (they are tracked unless they refuse).

Until a visitor who is asked says yes:

- the page keeps no landing-page id (`p202lpid`) in `localStorage` and sends
  none, and leaves a signed customer id (`cust`, `cust_sig`) out of the
  pageview;
- the tracker links nothing to them on that click, even when a request does
  carry an id;
- no PurLink click-out is issued and no deferred pixel fires.

The click itself is still recorded, with the address masked and no tracking
cookie where the setting's other switches say so. Having said nothing is not a
refusal: the click is not held back for good, and a yes later on the same
page links it.

The tracking cookie stays unset after a yes too. When the visitor follows a
link from a simple landing page to the offer, the tracker finds their click
by the landing-page id the script adds to the link, so the offer is handed
the click id (`[[subid]]`). It does so only when the link carries the yes,
never under Global Privacy Control, and never for a click the visitor
refused.

Global Privacy Control (`Sec-GPC: 1` on a request, `navigator.globalPrivacyControl`
on the page) is a refusal for every visitor under every setting. A yes, from
any source, does not override it. So is the opt-out on the
[tracking domain's privacy page](../api/34-privacy.md#the-visitors-page), for
every request the browser sends its cookie with.

## How the answer is given

In order of precedence:

1. **A refusal on the URL.** `?p202_consent=0` (any value but `1`) refuses,
   as it always has. `?p202_consent=1` on the page's URL is not taken as the
   visitor's yes: a link anyone can copy is not their answer.
2. **The page's own call.** `p202.consent(true)` or `p202.consent(false)`
   from any script, or `window.p202 = {consent: true}` (or `false`) set
   before the snippet loads.
3. **The page's consent tool**, when the account's
   `user_pref_consent_tools` is on:
   - IAB TCF v2 (`__tcfapi`): a yes is consent to purpose 1 (store and
     access information on a device) and purpose 7 (measure advertising
     performance), given to the publisher or to the purposes generally. Any
     other decision is a refusal. A TC string saying GDPR does not apply
     decides nothing.
   - Google Consent Mode (`gtag('consent', 'update', ...)` in `dataLayer`):
     `ad_storage: 'granted'` is a yes, `'denied'` a refusal. A `'default'`
     decides nothing. An update's `ad_user_data` is recorded with the yes:
     Google is told of the yes only when it was `'granted'` too (below).
4. **The built-in banner**, when the account's `user_pref_consent_banner` is
   on and the page has no consent tool: a bar at the foot of the page with
   the account's title, text, privacy policy link, and Accept and Reject
   buttons of equal weight.

A yes is kept in the visitor's browser for 13 months (395 days) and then
asked again. A refusal is kept until the visitor changes it.

## Consent cookies on clicks

A tracking link has no page script to ask a consent tool. Where the tracking
domain shares a parent domain with your site (`track.example.com` and
`www.example.com`) and the tool stores its cookies for the parent domain, the
click reads them:

| Cookie | What counts |
| --- | --- |
| `euconsent-v2` (IAB TCF v2) | a yes is consent to purposes 1 and 7; anything else is a refusal |
| `__gpp`, with `__gpp_sid` (IAB GPP) | the TCF section as above; a US section that opts out of sale, sharing or targeted advertising, or carries GPC, is a refusal |
| `usprivacy`, `us_privacy` (US Privacy) | `Y` in the third place is a refusal |

`user_pref_consent_signals` (Personal settings › Visitor consent › Advanced)
says whose are read:

- `restricted`: only visitors your *Ask for consent first* switch holds back.
  Their yes lets them through as a yes on the page would, and their no is
  recorded as a refusal. Nobody else is treated differently, so with that
  switch disabled nothing changes.
- `all`: everyone. A visitor who may be in Europe, or whose location is
  unknown, is asked first whatever the switch says; a visitor elsewhere is
  tracked until they opt out. An opt-out that cannot be read counts as one.
- `off`: none.

Until you choose, it is `restricted`, or `off` where *Use my consent tool's
answer* is off. An upgrade never turns `all` on. When two cookies disagree,
or a cookie and the link's own `p202_consent`, the refusal wins.

GPP section versions read: `usnat` 1 to 3, and version 1 of each state
section. A string of another version is not guessed at: it is never a yes.

## Changing a choice

`p202.consentSettings()` opens the banner again. Any element marked
`data-p202-consent-settings` opens it when clicked:

```html
<a href="#" data-p202-consent-settings>Privacy choices</a>
```

A page with no such element gets a small button in the corner, after the
visitor has answered, that does the same.

Withdrawing (a refusal after a yes) removes the landing-page id, holds the
click back for good, and takes back the browser marks of its requests.

## Wiring a consent tool

A tool that speaks IAB TCF v2 or Google Consent Mode needs nothing: leave
"Use my consent tool's answer" on. A tool that speaks neither calls
`p202.consent()` with its answer and tells the script not to show its own
banner by setting `consentTool` before the snippet:

```html
<script>window.p202 = {consentTool: true};</script>
<!-- the Prosper202 landing page snippet -->
```

Cookiebot:

```js
window.addEventListener('CookiebotOnConsentReady', function () {
  p202.consent(Cookiebot.consent.marketing === true);
});
```

OneTrust (the targeting category is `C0004` in most setups; check yours):

```js
function OptanonWrapper() {
  p202.consent((',' + window.OnetrustActiveGroups + ',').indexOf(',C0004,') !== -1);
}
```

Usercentrics (name the service your setup uses):

```js
window.addEventListener('ucEvent', function (e) {
  if (e.detail && e.detail.event === 'consent_status') {
    p202.consent(e.detail['Prosper202'] === true);
  }
});
```

`p202.consentState()` answers `granted`, `refused`, `implied` (no answer,
and none is needed) or `pending` (no answer, and one is needed). Each change
dispatches a `p202:consent` event on `document` with `{state, source}`.

## The record

Each choice made on a page is sent to the tracker
(`tracking202/static/consent.php`) with a proof the pageview's own record
request issued, so it can be sent only for that click, and is recorded in
`202_consent_records`: the account, the click, the landing page, the choice
(`granted`, `refused`, `withdrawn`), its source (`banner`, `page`, `tcf`,
`consent_mode`, or `consent_mode_ads` when the Consent Mode tool also granted
`ad_user_data`) and the time. A banner choice also names the wording it was
made under, kept once in `202_consent_notices`. Personal settings shows the
last 30 days' counts. Records are deleted with their click.

Each click keeps its visitor's answer (`202_click_consent_states`), and each
conversion a copy of it as it stood when the sale was recorded:
`consent_state` in `GET /conversions` is `granted`, `pending` (asked first,
no answer yet), `refused` or `implied` (no answer, and none needed), and null
on a sale from before 1.9.83. It is a record, not the gate: every
destination, traffic source pixel, postback and offline file asks again at
each send, so a refusal made after the sale holds that person's sale back
and nobody else's. Your own webhooks are not ad platforms and still get the
event, with `consent_withheld: true`. The landing page
optimizer is an exception: it gets neither the conversion nor an engagement event
of a click that refused.

Google is sent a visitor who may be in Europe only on a `granted` record of
that click ([destinations](destinations.md#privacy-and-personal-data),
[offline files](offline-conversions.md#consent-google)). A `consent_mode`
record is not enough, and one beside a yes holds the click back: the tool did
not grant `ad_user_data`, or took it back. Records are per click: withdrawing
on a later visit does not hold back the conversions of an earlier click whose
yes stands.

Under `disabled` the built-in banner does not ask anyone by itself, so it
records a yes only when the visitor opens it (`p202.consentSettings()`). To
send Google these visitors, use a consent tool or call `p202.consent()`.

## For your counsel to check

- The click is recorded before any answer: a masked address and the ad's
  own parameters (gclid, subid and the like) that arrived in the URL.
- Postbacks and pixels to your traffic sources for a visitor who never
  answered are sent as before; only a refusal stops them.
- Records live as long as their click (the click retention setting).
- The default banner wording, and any wording you set.
- Global Privacy Control is honoured on the landing page, on links into
  the tracker and on the conversion pixels a browser loads (`px.php`,
  `upx.php`, `gpx.php`); server-to-server postbacks carry no browser signal
  to read.
- A `p202_consent=1` on a direct tracking link (not a landing page) is
  taken as the yes it has always been.
- Which TCF purposes and Consent Mode signals count as a yes, above.
