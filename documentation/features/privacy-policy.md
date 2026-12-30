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
  first account's) and your own applies. The setting is three switches: *No
  tracking cookies*, *Ask for consent first*, and *Shorten IP addresses and
  browser details*. Below, held back means by either of the first two; the third
  is under [The IP address](#the-ip-address).
- **Refused**: the visitor said no, through your consent banner or tool, a
  `p202_consent=0` on the link, a browser that sends Global Privacy Control, or
  the opt-out on [your visitors' page](../api/34-privacy.md#the-visitors-page).
- **Said yes**: the visitor accepted, through your banner or tool.
  [Visitor consent](consent.md) describes how each answer is given.

A visitor who is held back by *No tracking cookies* and says yes still gets no
cookie. The page keeps its own visitor id for them instead (`p202lpid`, below).
One held back only by *Ask for consent first* gets the cookies after a yes.

## Cookies on your tracking domain

Set by your tracking links and redirects, and by the requests your landing
page makes to the tracker. On a landing page under another domain these are
third-party cookies, and many browsers block them.

| Cookie | What it is for | Kept | Not set when |
| --- | --- | --- | --- |
| `tracking202subid`, `tracking202subid-legacy` | The number of the visitor's click, so a sale is credited to the ad that brought them. The `-legacy` copy is for old browsers. | 30 days | Held back or refused; removed on a refusal, by the next link or page view |
| `tracking202subid_a_<campaign id>`, `tracking202subid_a_<campaign id>-legacy` | The same, for one campaign. | 30 days | As above |
| `tracking202itok`, `tracking202itok_a_<campaign id>` | Proof that this browser made that click, so an app install can be credited to it. Scripts cannot read it. | 30 days | As above |
| `tracking202pci`, `tracking202pci-legacy` | The public number of the click, on an advanced landing page, so its links lead to the right offer. | Until the browser closes | Held back |
| `tracking202outbound`, `tracking202outbound-legacy` | The offer address the page's link leads to, on a simple landing page. | Until the browser closes | Held back |
| `p202vid` | A random number that recognises a browser that returns, so its clicks count as one visitor. Scripts cannot read it. | 180 days, or what you set (*Visitor consent*, Advanced), 395 at most; renewed at each click | Held back; refused (removed); the campaign's identity capture is off (`identity_signals`) |
| `p202optout` | Remembers that the visitor opted out on your visitors' page. The same for everyone, so it recognises nobody. | 395 days | The visitor did not opt out |

## Cookies on your landing pages

Set by the Prosper202 landing page script, on the page's own domain.

| Cookie | What it is for | Kept | Not set when |
| --- | --- | --- | --- |
| `tracking202subid` | The number of the visitor's click. | Until the browser closes | Held back or refused; removed on a refusal |
| `tracking202pci` | The public number of the click, on an advanced landing page. | Until the browser closes | Held back or refused |
| `tracking202outbound` | The offer address, on a simple landing page. | Until the browser closes | Held back or refused |
| `tracking202ctx` | The click's number, traffic source account, campaign, landing page, keyword, `c1` to `c4` values and country, for the Landing Page Optimizer (Maxx). Signed, not encrypted: anyone who holds it can read it. Only with the optimizer connected; the keyword is left out if you turned that off beside the connection. | Until the browser closes | Held back or refused; removed on a refusal |
| `tracking202p13n`, `tracking202p13nh` | A random token, and its fingerprint, that let the page show a known customer the details you allowed. Only when you allowed fields for [personalization](../api/20-ltv.md) and the visitor is a customer you know. | 30 days | Held back or refused; removed on a refusal |
| `_t202SubidOrig` | The number of the visitor's first click, for pages that show it or credit a later sale to it. | 7 days, or what the page sets (`t202ExpireSubidOrig`), 365 at most | Held back or refused; removed on a refusal |
| `_t202SubidOrig_<offer id>`, `_t202SubidOrig_p<page id>` | The same, for one offer or page. Only when the page turns on `t202UseSubidOrig`. | As above | As above |

## Kept in the browser's storage

Not cookies, but laws on cookies usually cover them too. They belong to the
site named and are never sent by the browser on its own.

| Name | Where | What it is for | Kept | Not kept when |
| --- | --- | --- | --- | --- |
| `p202lpid` | Your landing pages | A random number that recognises a visitor who returns to your site. The script adds it to links into your tracker. | Until the visitor clears it | Held back until they say yes; refused (removed); identity capture off |
| `p202_consent`, `p202_consent_at`, `p202_consent_ads` | Your landing pages | The visitor's own answer, when they said yes, and, when the yes came from Google Consent Mode, whether your tool also let Google have their data for ads (`ad_user_data`). | A yes for 395 days, a refusal until they change it | The visitor gave no answer |
| `p202variant_<page id>` | Your landing pages | Which version of a split test the visitor saw, so they see it again. | Until the visitor clears it | Held back until they say yes; refused (removed) |
| `p202aistep_<page id>` | Your landing pages | That the visitor answered or closed the [question for visitors from an AI ad](ai-ad-visitors.md), so they are not asked again. | Until the tab closes | Held back until they say yes; refused (removed) |
| `t202subid` | Your Shopify store | The number of the click, put on the order so the sale is credited. Only when you added the Shopify theme snippet. | 30 days | The snippet does not ask for consent: it keeps the number of any click whose link carries one |

## Cookies for you and your team

For people who use Prosper202, not for visitors. The one exception is
`PHPSESSID` (or `P202SESSID`): anyone who opens one of the app's own pages gets it, signed in or
not, which includes the sign-in page, the bare tracking domain and the "not
found" page some broken links lead to.

| Name | Kind | What it is for | Kept |
| --- | --- | --- | --- |
| `PHPSESSID` | Cookie | Keeps you signed in, and protects the sign-in form. | Until the browser closes |
| `P202SESSID` | Cookie | The same, under this name when Prosper202 is on a path of your own site (`example.com/p202`). | Until the browser closes |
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
platform's click id such as `gclid`, `msclkid`, `fbclid` or `ttclid`), your
landing page's address and the offer's. Facts from the request's headers that
help tell a robot from a person, such as the Android app the link was opened
in, are kept for 60 days, or the number you set under *Keep request headers
for* on the Administration page. A conversion adds its value, time,
transaction id, and the address and browser of the request that reported it.

Each answer a visitor gives on a page is recorded with that click: yes, no or
withdrawn, when, through what, and the banner wording they saw.

If a page [asks visitors from an AI ad a question](ai-ad-visitors.md), the answer
they pick is recorded with the click, in the `c1` to `c4` value you chose. A
visitor who is held back is asked only after a yes, and one who refused never.

What a visitor does on your landing page is recorded in two cases:

- Your page calls `p202.track()`: the event's name, the properties you pass
  and its value. Not without consent.
- The visitor is a customer you know and carries the `tracking202p13n` cookie:
  how far they scroll, how long the page is in view, how much of a video they
  watch, and what the page reports with `t202Track()`, on that customer's
  record. A refusal stops this and removes the cookie. A visitor your privacy
  setting holds back who has not answered has not refused, and keeps a cookie
  they already had.

If you record customers ([LTV](../api/20-ltv.md)), it also holds what you or
your shop send about them, such as a name, an email address, a phone number, a
postal address, their company, subscriptions and orders.

If you measure apps, each Android install your app reports is recorded with
the app's own install number, the Play Store referrer, the Android version and
the address (cut as below), and tied to the click it came from.

## How long it is kept, and deleting it

Click data is kept until you delete it, or for the number of days you set
under *Delete click data older than* on the Administration page. Each account
can also set its own limits, in days, for clicks, conversions, IP addresses, the
links between visits and webhook deliveries
([Retention](../api/14-users.md#retention)). Say which you use.

**Deleting click data does not delete everything about the visitor.** These
stay when the click goes, unless you set a limit for them too, and a policy that
says "we keep our records for 90 days" is wrong about them:

- **Conversions**, each with the click's number, its transaction id, and the
  IP address and browser of the request that reported it, and the ads credited
  with it. A sale from a payment platform also keeps a hash of its receipt
  number. A sale your own server sent with the buyer's hashed email or phone
  keeps those hashes for 90 days.
- **Customers**, with their orders, subscriptions and what they did on your
  pages.
- **App installs**. One that could not be matched to a real click is removed
  after 90 or 180 days; the others stay.
- **The lists of values** clicks point to: every IP address, keyword, `c1` to
  `c4` value, and referring, landing and offer address seen, once each and no
  longer tied to a click. Put nothing personal in a link's values.
- **The log of requests** that reported conversions: the newest 5,000 recorded
  and 5,000 refused, with visitors' details taken out, but the click's number
  and the transaction id kept. A payment notification in a currency you do not
  count in is held for 90 days, with the same two and the amount.
- **Which click a Stripe or Digistore24 order belongs to**: the platform's own
  number for a subscription or order with the click's number, kept while your
  account is, so a renewal years later counts on its
  click while that is still there; and the platform's
  number for each payment with its transaction id, for 400 days. Nothing about
  the buyer.
- **Postbacks answered before they are recorded**, if you turned that on under
  *Answer postbacks* in Personal Settings: for a day once recorded, with the
  click's number, and for 30 days when one could not be, with its transaction
  id and the address and browser of the request that sent it too.
- **Receipts a store signed** for a sale you referred, and the lists of clicks
  you signed for it: the click's number, the date and the sale's amount, and
  nothing about the buyer.
- **The links between visits**: a keyed hash of each browser's `p202vid` and
  `p202lpid` number and of each customer number your site signed, and which of
  them are one visitor. A refusal deletes those of the visitor's own clicks.
- **[Backups](backups.md)**, if you made any: each is the database as it was
  that day, with everyone deleted since. The last 7 of each kind are kept
  unless you set another number, so a daily one lasts about a week, and one
  made by hand or before an upgrade stays until seven newer ones exist.
  Restoring one brings the deleted people back: delete them again.

An answer to your consent banner goes with its click.

A person who asks for a copy of what you hold, or for its deletion, is answered
with `p202 privacy export` and `p202 privacy delete`, which find their clicks,
conversions and customer record together and say what stays
([Privacy API](../api/34-privacy.md)). Link your policy to the visitors' page,
`https://[tracking domain]/tracking202/static/privacy.php`: there they can see
what was recorded, opt out and ask to be deleted.

A customer alone is erased with
`p202 ltv customer erase <id>` or `DELETE /ltv/customers/{id}`. That removes
their name, contact details, address, identifiers and custom fields. Their
orders, subscriptions, clicks, conversions and page activity stay, no longer
under a name.

`p202 click delete <id>` or `POST /clicks/delete` deletes single clicks, unless
an app install was matched to one. Its goal outcomes go with it. Its conversions
stay, marked deleted, with the details above, and no report counts them.

## The IP address

| *Shorten IP addresses and browser details* | Visitor placed outside Europe | Visitor in Europe, or one GeoIP cannot place |
| --- | --- | --- |
| Disabled | Stored whole | Stored whole |
| Enabled for European Traffic | Stored whole | Stored cut: the last part of an IPv4 address (`203.0.113.7` becomes `203.0.113.0`) and all but the first 48 bits of an IPv6 one |
| Enabled for All Traffic | Stored cut | Stored cut |

A yes does not restore the whole address, and a refusal does not cut one that
the switch stores whole. A visitor whose address is cut also has a conversion's
browser kept without its device model and exact version. A cut address still names a small network, so do not
call it anonymous without asking your counsel. Your web server's own access
log is not Prosper202's: it may hold whole addresses.

With an [IPQualityScore](../tutorials-and-guides/09-3rd-party-integrations.md#ipqualityscore)
key saved, whole addresses of visitors placed outside Europe are sent to
IPQualityScore, a company in the USA, to score them for fraud. A visitor from
Europe, or one whose country is unknown, is never sent, nor is anyone under
*Enabled for All Traffic* in that switch or in *Ask for consent first*. The address goes alone, except that a redirector's
*High fraud score* rule sends the browser's user agent and language with it.
The score is kept for 24 hours.

## Your offers and advertisers

A tracking link sends the visitor on to your offer, or to your landing page,
and the address it sends them to can say a lot:

- whatever you put in the offer's address: the click's number (`[[subid]]`, or
  the [referral token](../api/36-referral.md) that holds it, `[[t202ref]]`),
  the keyword, the `c1` to `c4` values, the ad platform's click id, the
  referring page, the country, region and city;
- every other value on the tracking link, passed on as it came. An `email=` on
  the link reaches the offer.

This is how an advertiser or affiliate network reports a sale back, so it
happens for every visitor, **one who refused or is held back included**. Name
the kind of company you send visitors to, and that they get a number for the
click.

## What each ad platform is sent

Sent from your server when a conversion is recorded, only to the destinations
you added under Setup › Destinations. [Destinations](destinations.md) has the
details.

Never sent to any of them: your customer's email address or phone number
unhashed, the conversions of a visitor who refused, and a conversion whose
click was a guess. A visitor who may be in Europe is sent only to Google (GA4
and Google Ads), only while *Ask for consent first* is *Disabled*, and only
when their own yes is [recorded for the click](destinations.md#privacy-and-personal-data);
what you state about consent does not stand in for it. *Enabled for All
Traffic* there sends no one.

| Destination | Always | Only with *send hashed email and phone* on |
| --- | --- | --- |
| Google Analytics 4 | The event's name, value, currency, transaction id and time; a client id (`p202.` and the click's number, or the one your page passes); the click values you mapped, exactly as your links carry them, so map none that can hold personal data | SHA-256 hashes of the customer's email and phone; the customer's Prosper202 number, if you chose it. No IP address. |
| Google Ads | One click id (`gclid`, `wbraid` or `gbraid`); the conversion's value, currency, time and order id; the consent you stated, or the visitor's own recorded yes when they may be in Europe | SHA-256 hashes of the email and phone. No IP address. |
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
facts, an order id and the consent you state, or the visitor's own recorded yes
when they may be in Europe. Both leave out visitors who refused, and the Google
files also leave out a visitor who may be in Europe with no yes recorded for
the click, whatever your privacy setting. See [offline conversions](offline-conversions.md).

## Sales from visitors who refused

When your thank-you page's pixel fires for a visitor who refused and names no
click, the sale is credited to no visit. Prosper202 adds one to that day's and
campaign's count of such sales, with the amount, and keeps nothing else: no
cookie is read to find a visit, and no order number, address or time is kept
with the count (Overview › Untracked Sales). The request's line in the Inbound
Log keeps the time, the campaign and the amount, and blanks the rest, the order
number included. The count holds nothing about a person, but whether your policy
should mention it is a question for your lawyer.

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
- **Webhooks** you added send events to the address you gave: a conversion's
  click number, transaction id, value, times and the IP address stored with it
  (visitors who refused included, marked `consent_withheld`), and the number
  of each customer, order and subscription that changes.
- **Extensions** you installed get the events you allowed them, on the same
  terms as a webhook. Their publishers may count the sale of a visitor who
  refused and must not pass it on ([the rule](extensions.md#sales-of-visitors-who-refused-tracking)).
  Prosper202 cannot check that.
- **An AI assistant** you connected through Tracking202's MCP server
  ([how](../cli/10-go-cli.md)) reads your clicks, with their IP addresses, and
  your conversions through `mcp.prosper202.com`, so both Tracking202 and the
  assistant's maker receive what it reads. It reads customers' names and
  contact details only if you ticked *Also read my customers' records*.
- **Pixels you pasted into the page yourself** are outside Prosper202: its
  privacy setting does not hold them back.

## Maxx, the landing page optimizer

Only when the page carries Maxx's script. Maxx runs on Tracking202's servers
(`maxx.tracking202.com`, on Cloudflare's network), so it is a processor of
yours to name. It sets no cookie for visitors.

| Name | Where | What it is for | Kept |
| --- | --- | --- | --- |
| `__b_vid` | Storage, your landing page | A random number that recognises a visitor who returns, so they see the same version of the page. | Until the visitor clears it, or refuses |
| `__b:<site key>:<experiment>` | Storage, your landing page | The version shown, its changes, the page's address and the goals reached. | The experiment's attribution window: 7 days unless you set another, 30 days at most |

The script sends Maxx the page's full address, the referring page, the
visitor's number, the click's number and what `tracking202ctx` holds (above)
when Prosper202 gave them, and each goal reached. From the request Maxx reads
the device type, the browser and the country. It uses the IP address to limit
abuse and does not store it. It keeps the link between a visitor's number, a click and the
version shown until the attribution window ends, the click and its version
for 30 days, markers that stop a sale being counted twice for up to 30 days,
and daily totals, which name no visitor, for 400 days.

Once you connect Maxx, your server also sends it **every conversion of your
account**, those of clicks that never saw a Maxx page included: the click's
number, the transaction id, the campaign, the value, currency and times. It
sends the number of each customer, order and subscription that changes, with
an order's value, and your money-loss alerts. It sends no IP address, and no
conversion of a visitor who refused; a held back visitor's are sent.
Tracking202 can shorten this list of events for your install, or add what
known customers do on your pages.

With Prosper202's landing page script on the same page, Maxx follows the
visitor's answer there: its script keeps and sends nothing while a held back
visitor has not answered, or after a refusal. **On a page without Prosper202's
script, Maxx treats a visitor as having agreed** unless the browser sends Global
Privacy Control, the link carries `p202_consent=0`, or the page sets
`window.p202 = {consent: false}` before Maxx's script. If you must ask first,
load Maxx's script only after a yes.

## Checklist

- Name every cookie and stored item above that your setup uses, with how long
  it is kept.
- Name each company you send data to, what it gets, and link to its policy.
- Say how long you keep click data, and that conversions and customers are
  [kept longer](#how-long-it-is-kept-and-deleting-it).
- Say how a visitor changes their answer: a link marked
  `data-p202-consent-settings` opens the [banner](consent.md#changing-a-choice)
  again.
- Put the address of your policy in the banner (My Account › Personal Settings).
- Say how a person asks for their data or its deletion, link to the visitors'
  page, and say who answers.
  [Deleting it](#how-long-it-is-kept-and-deleting-it) says what an erasure
  removes and what it leaves.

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
storing it. We delete the record of a visit after [number] days. When a visit
leads to a purchase or sign-up we keep the record of that, with the IP address
and browser it was reported from, for [as long as our accounts require].

When you follow a link to one of our [advertisers / partners] we pass on a
number for your click and [the search word and advertisement that brought you],
so that they can tell us about a sale.

### Cookies and similar storage

We store a random number and the number of your click in your browser, as
cookies and in its local storage, to recognise a returning visitor and to
credit a sale to the advertisement that led to it. They are kept for up to
[30 days / 90 days]. [In Europe we do this only after you agree.] You can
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
your device type, your country, the advertisement and search word that brought
you, whether you reached a goal, and the time and value of a purchase. It does
not store your IP address.

### Preventing fraud

We send the IP address [, browser type and language] of some visitors to
IPQualityScore, a company in the USA, which tells us how likely the address is
to belong to a fraudulent visitor. We keep its answer for 24 hours.
