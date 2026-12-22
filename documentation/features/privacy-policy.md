# What to put in your privacy policy

This page is for the person who runs a Prosper202 install and writes the
privacy policy of the sites it tracks. It lists what the software keeps in a
visitor's browser, what it records, and what it sends to others, so you can
say so accurately. [Sample wording](#sample-wording) is at the end.

**This is not legal advice.** It describes what the software does. Which laws
apply to you, on what ground you may track a visitor, and what your policy
must say are questions for your own counsel.

Leave out what you do not use. A policy that names a service you never turned
on is as wrong as one that misses a service you did.

## Three words used below

- **Held back**: your privacy setting (My Account › Personal Settings ›
  Advanced › GDPR & privacy) does not let this visitor be tracked in full.
  Under *Enabled for European Traffic*, where new accounts start, that is every
  visitor GeoIP does not place outside Europe; under *Enabled for All Traffic*,
  everyone; under *Disabled*, no one. The stricter of the install's setting (the
  first account's) and your own applies.
- **Refused**: the visitor said no, through your consent banner or tool, a
  `p202_consent=0` on the link, or a browser that sends Global Privacy
  Control.
- **Said yes**: the visitor accepted, through your banner or tool.
  [Visitor consent](consent.md) describes how each answer is given.

A visitor who is held back and then says yes still gets none of the cookies
that the privacy setting stops. The page keeps its own visitor id for them
instead (`p202lpid`, below).

## Cookies on your tracking domain

Set by your tracking links and redirects, and by the requests your landing
page makes to the tracker. On a landing page under another domain these are
third-party cookies, and many browsers block them.

| Cookie | What it is for | Kept | Not set when |
| --- | --- | --- | --- |
| `tracking202subid`, `tracking202subid-legacy` | The number of the visitor's click, so a sale is credited to the ad that brought them. The `-legacy` copy is for old browsers. | 30 days | Held back. A refusal stops it on a landing page's visit, not on a tracking link. |
| `tracking202subid_a_<campaign id>`, `tracking202subid_a_<campaign id>-legacy` | The same, for one campaign. | 30 days | As above |
| `tracking202itok`, `tracking202itok_a_<campaign id>` | Proof that this browser made that click, so an app install can be credited to it. Scripts cannot read it. | 30 days | As above |
| `tracking202pci`, `tracking202pci-legacy` | The public number of the click, on an advanced landing page, so its links lead to the right offer. | Until the browser closes | Held back |
| `tracking202outbound`, `tracking202outbound-legacy` | The offer address the page's link leads to, on a simple landing page. | Until the browser closes | Held back |
| `p202vid` | A random number that recognises a browser that returns, so its clicks count as one visitor. Scripts cannot read it. | 400 days, renewed at each click | Held back, refused, or the campaign's identity capture is off (`identity_signals`) |

## Cookies on your landing pages

Set by the Prosper202 landing page script, on the page's own domain.

| Cookie | What it is for | Kept | Not set when |
| --- | --- | --- | --- |
| `tracking202subid` | The number of the visitor's click. | Until the browser closes | Held back or refused; removed on a refusal |
| `tracking202pci` | The public number of the click, on an advanced landing page. | Until the browser closes | Held back or refused |
| `tracking202outbound` | The offer address, on a simple landing page. | Until the browser closes | Held back or refused |
| `tracking202ctx` | The click's traffic source, signed, for the Landing Page Optimizer (Maxx). Only with the optimizer connected. | Until the browser closes | Held back or refused; removed on a refusal |
| `tracking202p13n`, `tracking202p13nh` | A random token, and its fingerprint, that let the page show a known customer the details you allowed. Only when you allowed fields for [personalization](../api/20-ltv.md) and the visitor is a customer you know. | 30 days | Held back |
| `_t202SubidOrig` | The number of the visitor's first click, for pages that show it or credit a later sale to it. | 7 days, or what the page sets (`t202ExpireSubidOrig`), 365 at most | Held back or refused; removed on a refusal |
| `_t202SubidOrig_<offer id>`, `_t202SubidOrig_p<page id>` | The same, for one offer or page. Only when the page turns on `t202UseSubidOrig`. | As above | As above |

## Kept in the browser's storage

Not cookies, but laws on cookies usually cover them too. They belong to the
site named and are never sent by the browser on its own.

| Name | Where | What it is for | Kept | Not kept when |
| --- | --- | --- | --- | --- |
| `p202lpid` | Your landing pages | A random number that recognises a visitor who returns to your site. The script adds it to links into your tracker. | Until the visitor clears it | Held back until they say yes; refused (removed); identity capture off |
| `p202_consent`, `p202_consent_at` | Your landing pages | The visitor's own answer and when they said yes. | A yes for 395 days, a refusal until they change it | The visitor gave no answer |
| `p202variant_<page id>` | Your landing pages | Which version of a split test the visitor saw, so they see it again. | Until the visitor clears it | Held back until they say yes; refused (removed) |
| `t202subid` | Your Shopify store | The number of the click, put on the order so the sale is credited. Only when you added the Shopify theme snippet. | 30 days | The snippet does not ask for consent: it keeps the number of any click whose link carries one |

## Cookies for you and your team

Set only for people who sign in to Prosper202, not for visitors.

| Name | Kind | What it is for | Kept |
| --- | --- | --- | --- |
| `PHPSESSID` | Cookie | Keeps you signed in. | Until the browser closes |
| `remember_me` | Cookie | Signs you in again, if you ticked *Keep me signed in on this browser*. | 14 days |
| `user_api` | Cookie | Carries your customer API key through installation. | Until the browser closes |
| `p202-theme` | Storage | Light or dark. | Until cleared |
| `p202_getting_started_dismissed` | Storage | That you closed the getting started panel. | Until cleared |
| `p202-disclosure:<section>` | Storage | Which Advanced sections you left open. | Until cleared |
| `p202-rotator-rewrites-<redirector id>` | Storage | A note shown after you save a redirector. | Until the tab closes |

## What is recorded for each click

Prosper202 records every click on your own server, a held back or refused
visitor's too, before anyone answers a banner: the time, the IP address (see
below), the country, region and city looked up from it on your server, the
browser, system and device, the page the visitor came from, the keyword and
the values your links carry (`c1` to `c4`, `utm_` values, and the ad
platform's click id such as `gclid`, `msclkid`, `fbclid` or `ttclid`). A
conversion adds its value, time, transaction id, and the address and browser
of the request that reported it.

Each answer a visitor gives on a page is recorded with that click: yes, no or
withdrawn, when, through what, and the banner wording they saw.

If you record customers ([LTV](../api/20-ltv.md)), it also holds what you or
your shop send about them, such as an email address, a phone number and their
orders.

Click data is kept until you delete it, or for the number of days you set
under *Delete click data older than* on the Administration page. Say which.

## The IP address

| Privacy setting | Visitor placed outside Europe | Visitor in Europe, or one GeoIP cannot place |
| --- | --- | --- |
| Disabled | Stored whole | Stored whole |
| Enabled for European Traffic | Stored whole | Stored cut: the last part of an IPv4 address (`203.0.113.7` becomes `203.0.113.0`) and all but the first 48 bits of an IPv6 one |
| Enabled for All Traffic | Stored cut | Stored cut |

A yes does not restore the whole address, and a refusal does not cut one that
the setting stores whole. A cut address still names a small network, so do not
call it anonymous without asking your counsel. Your web server's own access
log is not Prosper202's: it may hold whole addresses.

With an [IPQualityScore](../tutorials-and-guides/09-3rd-party-integrations.md#ipqualityscore)
key saved, whole addresses of visitors placed outside Europe are sent to
IPQualityScore, a company in the USA, to score them for fraud. A visitor from
Europe, or one whose country is unknown, is never sent, nor is anyone under
*Enabled for All Traffic*. The address goes alone, except that a redirector's
*High fraud score* rule sends the browser's user agent and language with it.
The score is kept for 24 hours.

## What each ad platform is sent

Sent from your server when a conversion is recorded, only to the destinations
you added under Setup › Destinations. [Destinations](destinations.md) has the
details.

Never sent to any of them: your customer's email address or phone number
unhashed, the conversions of a visitor who refused, and a conversion whose
click was a guess. A visitor who may be in Europe is sent only to Google (GA4
and Google Ads), only while your privacy setting is *Disabled*, and only when
the destination states both consent signals as granted. *Enabled for All
Traffic* sends no one.

| Destination | Always | Only with *send hashed email and phone* on |
| --- | --- | --- |
| Google Analytics 4 | The event's name, value, currency, transaction id and time; a client id (`p202.` and the click's number, or the one your page passes); the click values you mapped, exactly as your links carry them, so map none that can hold personal data | SHA-256 hashes of the customer's email and phone; the customer's Prosper202 number, if you chose it. No IP address. |
| Google Ads | One click id (`gclid`, `wbraid` or `gbraid`); the conversion's value, currency, time and order id; the consent you stated | SHA-256 hashes of the email and phone. No IP address. |
| ChatGPT Ads (OpenAI) | The event's type, value, currency, transaction id and time; the page's address without its query; OpenAI's click id (`oppref`) | SHA-256 hashes of the email, phone and customer number; the IP address; the browser's user agent; OpenAI's browser reference (`__obref`) |
| Meta | The event's name, value, currency, transaction id and time; for a website event the page's address without its query; Meta's click id (`fbclid`, sent as `fbc`) with the click's time | SHA-256 hashes of the email, phone and customer number; the IP address; the browser's user agent |
| TikTok | The event's name, value, currency, transaction id and time; for a web event the page's address without its query; TikTok's click id (`ttclid`) | SHA-256 hashes of the email, phone and customer number; the IP address; the browser's user agent |
| LinkedIn | The conversion rule, value, currency, transaction id and time | SHA-256 hashes of the email and phone; the IP address |

The IP address and the user agent go only when identity capture is on for the
campaign, the address was stored whole, and, for the user agent, a pixel in
the visitor's browser reported the conversion. Each destination's *IP address* setting can cut the
address to its network or send none. A hash is not anonymous: the platform
matches it with the hashes of its own users, so your policy should say that you
share it.

**Microsoft Advertising** has no destination. The file you make under Setup ›
Offline Conversions holds the Microsoft click id (`msclkid`) and the
conversion's name, value, currency and time; its columns for a hashed email
and phone stay empty. The Google files hold the Google click ids, the same
facts, an order id and the consent you state. Both leave out visitors who
refused. See [offline conversions](offline-conversions.md).

## Other places data can go

- **Your traffic source's own pixel or postback**, if you set one up: it is
  sent whatever its address says, which can include the click id and the
  values your links carry. A refusal stops it; a visitor who never answered is
  sent as anyone else.
- **OpenAI's pixel**, if you turned it on: the landing page loads it from
  OpenAI, which sets its own cookies (`__obref` among them) and sees the
  visitor's address directly. Not loaded for a visitor who is held back, even
  after a yes, or who refused.
- **Meta's pixel through the Bot202 Facebook Pixel Assistant**, if you turned
  it on: the same, from Meta, on the same terms.
- **Webhooks** you added send events to the address you gave, the conversions
  of visitors who refused included.
- **Pixels you pasted into the page yourself** are outside Prosper202: its
  privacy setting does not hold them back.

## Maxx, the landing page optimizer

Only when the page carries Maxx's script. Maxx runs on Tracking202's servers
(`maxx.tracking202.com`, on Cloudflare's network), so it is a processor of
yours to name. It sets no cookie for visitors.

| Name | Where | What it is for | Kept |
| --- | --- | --- | --- |
| `__b_vid` | Storage, your landing page | A random number that recognises a visitor who returns, so they see the same version of the page. | Until the visitor clears it, or refuses |
| `__b:<site key>:<experiment>` | Storage, your landing page | The version shown, its changes, the page's address and the goals reached. | The experiment's attribution window: 30 minutes unless you set another, 30 days at most |

The script sends Maxx the page's full address, the referring page, the
visitor's number, the click's number and signed traffic source when
Prosper202 gave them, and each goal reached. From the request Maxx reads the
device type, the browser and the country. It uses the IP address to limit abuse and does
not store it. It keeps the link between a visitor's number, a click and the
version shown until the attribution window ends, the click and its version
for 30 days, markers that stop a sale being counted twice for up to 30 days,
and daily totals, which name no visitor, for 400 days.

With Prosper202's landing page script on the same page, Maxx follows the
visitor's answer there: nothing is kept or sent while a held back visitor has
not answered, or after a refusal. **On a page without Prosper202's script,
Maxx treats a visitor as having agreed** unless the browser sends Global
Privacy Control, the link carries `p202_consent=0`, or the page sets
`window.p202 = {consent: false}` before Maxx's script. If you must ask first,
load Maxx's script only after a yes.

## Checklist

- Name every cookie and stored item above that your setup uses, with how long
  it is kept.
- Name each company you send data to, what it gets, and link to its policy.
- Say how long you keep click data.
- Say how a visitor changes their answer: a link marked
  `data-p202-consent-settings` opens the [banner](consent.md#changing-a-choice)
  again.
- Put the address of your policy in the banner (My Account › Personal Settings).
- Say how a person asks for their data or its deletion, and who answers.

## Sample wording

**Sample only, not legal advice.** Have your counsel check it. Delete every
paragraph that does not describe your setup, and fill in what is in square
brackets.

### Measuring our advertising

We use Prosper202, software that runs on our own server, to learn which
advertisements bring visitors and sales. When you follow one of our
advertisements we record the time, the advertisement, the page you came from,
your browser and device type, your approximate location and your IP address.
[For visitors from Europe / For all visitors] we shorten the IP address before
storing it. We keep these records for [number] days.

### Cookies and similar storage

We store a random number and the number of your click in your browser, as
cookies and in its local storage, to recognise a returning visitor and to
credit a sale to the advertisement that led to it. They are kept for up to
[30 days / 400 days]. [In Europe we do this only after you agree.] You can
change your choice at any time under [Privacy choices]. We also honour the
Global Privacy Control signal of your browser.

### Sharing with advertising platforms

When you buy or sign up through one of our advertisements, we tell the
platform that showed it: [Google, Meta, TikTok, LinkedIn, OpenAI, Microsoft].
We send the number the platform gave your click, and the time and value of the
purchase. [We also send your email address and phone number in hashed form, and
your IP address and browser type, which the platform compares with its own
accounts.] We do not do this if you have refused.

### Testing our pages

We use Maxx, a service of Tracking202, to show different versions of a page
and learn which works better. It stores a random number and the version you saw
in your browser. It receives the address of the page, the page you came from,
your device type, your country and whether you reached a goal. It does not
store your IP address.

### Preventing fraud

We send the IP address [, browser type and language] of some visitors to
IPQualityScore, a company in the USA, which tells us how likely the address is
to belong to a fraudulent visitor. We keep its answer for 24 hours.
