# Prosper202 Order Attribution: design

Two WordPress plugins for WooCommerce stores. The free one is complete on its own; Pro is a separate
plugin that adds to it through the hooks below and never unlocks anything inside it.

| Directory | What it is |
| --- | --- |
| `prosper202-order-attribution/` | The free plugin (WordPress.org) |
| `prosper202-order-attribution-pro/` | The paid add-on, sold elsewhere |
| `exam/` | The independent examiner's scorer and protocol. Builders do not edit it |
| `tests/` | Test bed (`bed/`), unit, integration and browser tests |
| `LICENSING.md` | What is new code, what would need relicensing, and what waits for the owner |

Nothing here is copied from the rest of the repository: that code is under the Business Source License
and needs PHP 8.3. This code is written new, for PHP 7.4 to 8.5.

## What decides everything

1. **Never slow or break checkout.** Everything that runs in a checkout request is wrapped so that no
   failure of ours reaches the shopper, does no outside call, and costs a few indexed queries.
2. **The credit is decided on the server when the shopper places the order**, never on the thank-you page. A
   buyer who pays at PayPal and closes the tab is matched like any other.
3. **The money is always recomputed from the WooCommerce order**, never added up from events. A missed
   hook is healed by the next sync; a repeated one changes nothing.
4. **Only ad and campaign visits are remembered.** A visitor who arrives without one gets no cookie and
   no row. Where an order has no such visit, WooCommerce's own record of the source is shown.
5. **Refused consent is obeyed**: nothing stored, nothing matched, and withdrawal deletes.
6. **Nothing leaves the store** unless the owner connects something.

## How an ad click becomes an order's ad

```
landing page ?gclid=...        1. PHP sees the query string (where it may)     ─┐
                               2. the inline script posts it to the store       ├─> touch row + visitor cookie
                                  (always; also covers 1 when both run)        ─┘   (one row: same touch key)
                               3. the script keeps the click in a short cookie until 2 is confirmed
order placed (any checkout)    4. the order's visitors: this browser's cookie, plus every visitor ever
                                  seen with this account or this billing email
                               5. last ad click by any of them, within the window, before the order
renewal                        6. points at the original order, and so always shares its ad
```

Why each step exists: (1) survives blocked scripts, where PHP may record; (2) survives page caches, and its cookie is set by
the store's own server, so Safari does not cut it to 7 days or 24 hours as it does script-set cookies;
(3) survives a failed request; (4) survives a lost cookie and a second device; (5) is one rule that can
be stated to a store owner.

**An address that says the same name twice** counts with the last usable value, in PHP and in the script alike: ad
platforms put theirs behind the address the advertiser typed, and that one may have been copied from a browser, old
click id and all. WordPress's redirects keep the last one too. An empty value or a macro nobody filled in, as `{gclid}`,
takes nothing away. Of several different click ids the one counts that stands first in `ClickParams::CLICK_IDS`, wherever
they stand in the address.

**When PHP records, and when it leaves the click to the script.** PHP stores a new click in the page's own request
only when all of this holds; the script, which runs in every page, decides the rest in the browser.

- It may (`Consent::mayRecord()`): the setting says that nobody needs to be asked, or PHP itself reads a yes (the banner
  plugin's own cookie, the WP Consent API, the `prosper202_oa_consent` filter), or the script read one earlier and the
  banner in use is one PHP cannot read. In `auto` on a store without a banner plugin the script always decides: a tag
  may have added a banner, and only the page shows that.
- No page cache is there (`Capture\PageCache`). A page that sets a cookie is marked uncacheable (`DONOTCACHEPAGE`,
  `Cache-Control: private`), or a cache could hand one visitor's cookie to everyone; so with a cache every ad landing
  page would stay out of it. PHP still takes a click the script left in the short cookie, and follows a no.
- The request is a person opening a page: `Sec-Fetch-Dest: document` and `Sec-Fetch-Mode: navigate` when they are
  sent, no prefetch, no known program.
- The host is the store's own. Cookies set for `www.` on the way to the bare name would be lost.
- The link has a click id, or the browser is new. An old tab loaded again sends the same tagged link, which only the
  script can tell from a new arrival.

**PixelYourSite** opens a PHP session in every request that WooCommerce answers, and its cookie makes some page caches
stop serving that browser. Behind a cache ours would be a visitor's first such request, on the landing page instead of at
the first add to cart. So our three requests, and no others, answer its own question for that (`pys_skip_session`) with "not
needed"; it records nothing of them either way.

**Redirects before there is a page**, as an add-to-cart link makes with "redirect to the cart": the `wp_redirect`
filter stores the click if PHP may. If not, and the target is a page of the store that no longer carries the click
and has no `#fragment`, the click goes along sealed, as below. Every other redirect is untouched.

**Whether to wait.** Each page decides for itself, from what is in it. What one browser tells the store about a banner is
never a reason to ask another less, since anybody can say it; that many have been shown none is, as below.

- Nothing in the page could add a banner (no known banner, no tag manager, no consent mode or IAB entry that asks): the
  click is recorded as soon as the page's HTML has been read.
- A tag manager is there (`LOADERS` in the script: Google Tag Manager, Tealium, Adobe, Matomo, Piwik PRO, Segment,
  Ensighten, Zaraz...): the script waits until this page has loaded and has been open ten seconds, and then records if
  nobody asks. Every page starts again, also one that the browser shows anew out of its memory, and seconds asleep or
  spent loading do not count: time on another page says nothing of a banner that is about to come on this one. In a time
  zone where the store has learned that none comes it is two seconds.
- A banner is found: its answer decides. Once it is known by name only its own cookie is read, and PHP likewise reads
  only the cookie of the banner plugin that is on. Where no banner is found, a cookie may be of one that is gone: an old
  yes says nothing then, and an old no still counts. A plugin whose banner is switched off in its own settings is taken
  for none, but a no to it counts on. That it is off has to be said there: where nothing is saved, one that is a banner and
  no more is waited for, and so is one that a paid add-on may show to some visitors. Of two that are on, the first in
  `Consent::PLUGINS` is read.
- A page that a cache kept from before the store had a banner plugin finds nobody asking. PHP answers its report with
  `asked`, and the click waits like any other.
- A banner that PHP knows and nobody can read (`Consent::isRead()`) is waited for without end: what it was answered is
  not known, so it is no. "Is it working?" says so, and what to do. Which banner plugins were tried, and what came of it,
  is in `tests/README.md`.
- The two interfaces that banners share, WordPress's and Google's: a yes or a no in either goes before "waiting" and
  "allowed until refused", and WordPress's before Google's. Many banners tell both "denied" before anybody has answered,
  and some tell Google nothing else ever. That is waiting, not a no. Where WordPress's own script is in the page, a yes
  that only Google was told does not count: another plugin may have made it of its "allowed until refused".
- A cookie's value may hold words of a link, as WooCommerce's `sbjs_current` does. Both readers take out of it what
  could pass for the next cookie, so a link cannot answer a banner.

**A tag manager that brings no banner.** Ten seconds lose a visit of short pages, and the ad of a hasty order. So the
store learns whether a banner ever comes (`Capture\TagManager`), for each time zone by itself, since many banners are
for Europe only. A click whose page was open ten seconds after it had loaded, with a tag manager and nobody asking,
tells its time zone in the same request. Twenty of them from different networks, on three days, and clicks of that zone
wait two seconds. The script hears it as its click is sealed, and passes it on to the next page as zeros in front of the
seconds, for the first thousand of them. What one person can send: a network is the address the server itself sees (its
/24, or /48), as a keyed mark of two signs, never one that a header names, and none at all once the host has shown that
it passes on what visitors send (`Visit::NO_ADDRESS`). Behind Cloudflare or a proxy the address is theirs, and a store
learns slowly or never; nothing but the visits above is lost then. Any sign of a banner ends it, at once, for every zone
and for 90 days: one shown in a page, a word of a banner with a click, or a banner plugin. Also a made-up one: that only
makes clicks wait, as on the first day. "Is it working?" says how far the store is, and that "Do not wait" ends the
waiting where nobody need be asked. What is kept is an option with a time zone's name, its marks and its days, and when
a banner was last seen: nothing of a shopper, and no time of a visit.

**Real Cookie Banner** tells the browser only the numbers of the services a shopper agreed to. Its groups have the store's
own words, in the store's language. So PHP says which numbers stand for advertising (`RealCookieBanner`): those in its group
for marketing, by the plugin's own word for it or one of the common ones, never in the group that needs no yes. A yes to one
of them is a yes. Where the owner lists Prosper202 itself as a service, that one alone decides.

**The page before.** An ad may land on a page without this script (a page builder's, a static one, AMP). So the next page
reads the click id in the address the visitor came from, not tags alone, which the store's own links have too. It reports
that click unless the store has it: PHP puts a number made of the click id it stored last into `prosper202_mark`, and the
script makes the same one. An ordinary visit sends one report. The page before may also be beside a store that is in a
folder (`/landing/` and `/shop/`); in a network it may not, since another shop may be there.

**Waiting for consent.** When a banner must be answered first, the store records nothing and no cookie is set. The click
is held in the page's memory. From the first page on it travels in the link's `#fragment`, encrypted. The script posts it
once to `wc-ajax=prosper202_seal`, which stores and logs nothing of it and gives it back sealed for this store alone (sodium,
the store's own secret, under 1 KB, good for 24 hours); the script cannot read it and hands it in on a yes. So a
partner's site that a link redirects to gets a fragment it can make nothing of. A click whose id is in the page's own
address is sealed too: the page may change that address, as a filter or a product list that turns its page does, and a
link with `noreferrer` or a store that sends `Referrer-Policy: no-referrer` or `origin` tells the next page nothing. That
costs one more small request for each ad visitor who has to be asked. Where a script, not a link, moves the visitor on
from the first page, the next one still has `document.referrer`. An id in the address is a new click's and goes before
the one that was carried, but not on the way from one page of the store to the next: Google's tag, and with it Pixel Manager
as it comes, puts the id alone into the store's own links, and the campaign, the ad and the landing page would be lost.
The fragment is taken out of the address on arrival whatever is in it, but the browser's list of pages visited keeps the
address as it was opened. It is not added for the right mouse button, to a link to the same page or out of the store's
folder, to one marked as an advertiser's, or to any form on a page where people pay. `sponsored` marks one, and so does
`nofollow`, but for two kinds of WooCommerce's own links: the button of a product that the store sells itself, known by
its classes, and a filter, which leads to this page's own path or to one above it. A link has it for as long as the
browser needs to read it; a form only once it is sent, so a filter that reads its form's address finds it as the shop
made it. A form that a script sends tells nobody, so while a sealed click waits, `HTMLFormElement.prototype.submit` is
ours; it goes back once nothing waits. On yes the click is recorded with its time; on no it is dropped. A seal that
fails is asked for again, after 4 seconds, then 16, 64 and so on.

**One request for one press.** WordPress has Chrome fetch a page ahead while the button goes down. That is the address
without the fragment, so the browser would ask for the page twice. While a sealed click waits, `<html>` has the class
`no-prefetch`, which WordPress's own rules leave out, links inside it too; Chrome reads the rules again when a class
changes. On a store whose pages take 2 seconds a press took 4.4 seconds in the block themes, and takes 2.4 with it.

**Reloading, and the back button.** What was carried to a page is in that page's memory alone, and tags of a browser the
store knows count for nothing when a page is loaded again. While the page is being left, every sealed click is put into
the page's own entry of the tab's history (`history.state`, beside what the shop keeps there), and taken out when the page
opens again. It has its first time then. Only what is there at `beforeunload` outlives a reload in Firefox. An iPhone does
not send that one, so `pagehide` does it too; but when Safari's engine goes back, `history.state` is the other page's by
then, and writing would take away all that page has there. So `pagehide` writes only where the entry is as this page knew it.
A browser may not keep a page that listens to `beforeunload` whole for its fast back button, so that is listened to only
while a sealed click waits. It is not put back in the address: a reload opens the address as it was before,
and there it would show in the address bar and in what analytics scripts send. The browser may keep
the entry on the disk, to open its tabs again; the store opens what is in it for 24 hours only.

**A yes nobody said.** Pixel Manager, as it comes, tells Google's consent mode at every start that the store grants
everything, in all countries or in those it is set to, and then grants it once more. That must never pass for a person's
yes. A real banner says the same of a visitor who said yes earlier, but only after a default of "denied". So "granted"
without a press is a yes only where the default that counts for this visitor is "denied" (one that names regions goes before
one that does not, as Google reads them), or from who said yes to Prosper202 before. Where the default is "granted" it stays
"allowed until refused". Where two defaults say both and neither goes first, or Pixel Manager is in the page and granted
something by default, the visitor waits for a press. What that costs: who said yes earlier to a banner known only by Google's
consent mode, on a store that also has Pixel Manager set so, is asked for one more press before the click is recorded.
With its "explicit consent" on Pixel Manager does ask. Its settings in the page say so before its own file has loaded and
denies, or a click would be recorded in between; and then what it grants at a start, marked as its own, is an earlier yes.
Presses that a script makes, as WooCommerce's classic checkout does when it starts, are nobody's.

**Cookiebot's plugin** shows one of two banners, by the kind of id it was given. Only a Cookiebot id is read as Cookiebot.
With any other it is Usercentrics, which has no cookie that says anything: the WP Consent API, Google's consent mode or its
own event `UC_CONSENT` tell what it was answered. That event is read as Cookiebot's own plugin reads it; no real
Usercentrics banner was at hand to try it.

**A banner nobody can answer.** A banner plugin that is on is waited for, also when it shows nothing, as one that is not
set up yet does. Nothing says so but the clicks that are missing. So PHP notes which banner an answer was last read
from, a yes, a no, or "allowed until refused" (`prosper202_oa_banner_seen`), and for a banner PHP cannot read only what
the script reads there, since a yes the browser keeps may be an earlier banner's. And "Is it working?" asks the owner to
look until there is one. One that was answered may be switched off later, or break. So PHP also counts the days on which
clicks waited since somebody last said yes here, and after five the screen says so. Where PHP sees no banner plugin the
script tells what it waits for, by name, with the click it has sealed; most often that is a Google tag with "denied" by
default and nobody who ever asks. PHP notes the last such name, and when a yes last came, once a day at most
(`prosper202_oa_waits_for`). Anybody can make a report that says either, so both are read on that screen alone and
decide nothing.

**Allowed until refused, without a cookie.** Complianz, WPConsent, SureCookie and Cookie Consent keep nothing in the browser
before an answer where they are set to allow. The script then records, and says `set`. For the order PHP needs to know the
same, and `set` alone does not say it: the click may be from before the banner was there. So PHP asks the plugin itself
(`Consent::isFree()`), by the filter or the function it has for that.

**A no.** Google's consent mode, Termly and Usercentrics say "denied" both at every start and for a real no. It is a no where the
store had granted it before, after an earlier yes, or after a press with the banner there, also in a frame of its own,
when any of our cookies is. A press in a frame is known by the focus going there, looked for at each turn, since Firefox
as tried here sends no `blur` for it. So it may be seen up to two seconds after what it did; what the banner said in that
time counts when it is a no, and not when it is a yes. A no that comes while a click is being reported is sent once more when the store has answered.

**Yes, recorded, and asked.** `prosper202_known` says how this browser stands. `yes`: a banner's own yes was read. `set`:
there is something to forget. `asked`: it was recorded before, and now its banner waits for an answer. Only the script
says `asked`, only in a cookie that is there already, and only for its own browser, and all it does is hold something
back. Three questions, three methods. `Consent::allowed()`: may what this browser came by be used for its order; a click
that was recorded when nobody asked may be. `Consent::mayRecord()`: may PHP store a new click; there `set` is not enough.
`Visitor::isBeingAsked()`: while it is, no new click is stored and no customer linked, and Pro sends nothing. A yes the
browser keeps counts for nothing while PHP reads that its own banner asks again.

Safari drops after 7 days what a script wrote, so `prosper202_known` can go while the number stays. `prosper202_mark` is
written by PHP alone and lives as long as the number: by it the script knows that there is something to forget, and
writes the other one anew.

**A network of shops** shares its cookies, so there each cookie's name ends with the site's number: a yes to one shop is
no yes to another. Switching the plugin off for the whole network stops every shop's background work, and a shop deleted
from the network takes our four tables with it.

**Limits.** 30 clicks an hour for one visitor, by when they were stored. About 120 new visitors an hour for one network
address (an IPv6 /64), counted under a hash keyed with the store's secret and the hour. A visitor's number that no stored
click has counts as new: anybody can make one up. A proxy such as Cloudflare sends everybody's visits from a few
addresses, so an address that names another in `X-Forwarded-For` may send 25 times as many, 120 for each it names. Where
the host passes on no public address at all, nobody can be told from anybody, and all together have that larger limit.
Where PHP sees a private address and a header names a public one, the host's proxy may have added it, or only passed on
what the visitor made up. Shoppers who come without any show the second: after ten of them, never a week apart, all named
addresses together have that larger limit too, apart from those who name none, and also where the server writes the
header into `REMOTE_ADDR`. Until then it is 25 times as large again, so that one who floods a busy store behind a proxy
of the first kind shuts nobody out.
Counting is not exact when requests run side by side.

**Who a browser belongs to.** It is linked to a customer when that person signs in, registers or places an order. An
email typed into a checkout that is never placed links nobody.

**Who buys without an ad** gets the number and the link too, with the order (`Visit::buyer()`), and no touch. People who
bought before are shown ads again: an ad clicked there later is stored under that number, and so known to be theirs when
they then buy on another device. It happens only where a click could be recorded at that moment, it counts for the hourly
limit, and nobody who only looks around gets one. Where PHP cannot tell whether it may (`Consent::isForScript()`), the
script says so on the page where the order is placed: once it would record a click there, it leaves the short cookie
without one (`prosper202_consent=...&prosper202_at=...`). Nothing is sent. The cookie never replaces a click, lasts an
hour at most, and goes with the order, on the next page, or as soon as a banner asks. When the script is blocked, the
order goes through as ever and the browser gets no number. Such a link lives like any other: `keep_days` after the last
order, or as long as its browser has a click.

**Known and small.**

- A report says what time it is by the browser's clock, so a wrong clock does not matter there. The short cookie cannot:
  a click taken from it keeps the phone's own time, so one from a slow clock looks older than it is, and can lose to an
  earlier ad. Only a click whose report failed is taken from the cookie.
- An address with click ids of two platforms, such as a Google ad's landing page that somebody copied and shared on
  Facebook, counts for the first in `ClickParams::CLICK_IDS`, not for the last in the address.
- Two tabs opened from two ads within about 40 ms can count as two visitors when neither has a cookie yet. So can one
  click that two open tabs are both holding, when a yes in one reaches the other in the same moment: seen in
  Firefox, and once in WebKit.
  So can, on an iPhone, which tells no page that it is being left, a click at a banner that opens the page anew with a yes.
  Elsewhere the script sets the short cookie before the browser asks for that page. The order finds its ad under either
  number; the count of clicks is one too high.
- Visitors without scripts are not recorded in `auto` unless PHP reads a yes: whether a tag asks, nobody can tell. Nor are
  those who block every script on a store with a page cache.
- A banner from something that `LOADERS` does not know, or that shows later than ten seconds after a tag manager's page
  has loaded, comes too late. A tag manager's first banner ever, in a time zone where the store has learned that none
  comes, is too late for the first shopper who is shown it more than two seconds after the page; nobody after them. So
  does one of a tag manager that an optimiser holds back until the visitor moves. The owner can choose "Always wait for
  a yes", if it is a banner that can be read.
- A quick buyer on a store with a tag manager and no banner, until the store has learned that none comes: no page was open
  for ten seconds, the checkout included, so the order has no ad. A checkout that is filled in by hand is open longer; one
  that the browser fills in, or an express button, may not be.
- Somebody with addresses in twenty networks, or behind a proxy that has as many, could in three days teach a store that
  a time zone is shown no banner. It lasts until the first shopper there who is shown one. Nothing is recorded in a page
  where a banner is, whatever was learned.
- On a store that sends `Referrer-Policy: no-referrer`, an id that Google's tag puts into the store's own links cannot be
  told from a new click's. A yes on the second page then records the click with that page, and without its campaign.
- A shopper whose clock has another time zone than the place they are in is taken to be where the clock says.
- A banner that asks everybody again, as Complianz does after a new policy and Real Cookie Banner after a new revision: PHP
  goes by the old yes until the script has read the banner, and records an ad click that lands before. A no deletes it.
- A link that has a `#` of its own loses a click that came with tags alone, from the second page on.
- What a banner keeps as a yes is one, also where its owner lets scrolling or closing count. One service for advertising
  agreed to, where a banner lists several, is a yes too.
- A group of cookies that the owner named with a word of their own is no yes to ads in Real Cookie Banner, unless Prosper202
  is a service in it; in the old CookieYes any group of the owner's own that is refused is a no.
- On older blocks of products an external product's button looks like one of the store's own. Where it leads over the
  store's own address to another site, that site gets the fragment, and can make nothing of it.
- Consent mode "denied" and nobody who asks: no click is recorded, and "Is it working?" says so after the first.
- These keep their answer where neither PHP nor the script can read it: GDPR Framework (the same cookie after Accept and
  after Decline), GDPR, WP DSGVO Tools, LegalBlink, tarteaucitron and TermsFeed AutoTerms. No click is recorded, and "Is
  it working?" names them.
- WP Cookie Consent, set to US laws alone, shows no banner and tells nothing until somebody opens its "Do not sell" link.
  Clicks wait for ever.
- A consent default for one state of the US holds back the whole country: a browser tells its time zone, not its state.
  The setting says so.
- While a banner waits, a link to another program under the store's own address gets the fragment too. One that reads its
  own `#`, as one-page apps do, then starts at an address it does not know. Such a link can be marked `nofollow`.
- While a banner waits, a click gets lost when a script, not a link or a form, moves the visitor on from the second page
  or a later one, or from the first where the store sends `Referrer-Policy: no-referrer` or `origin`; and when the
  landing page had only campaign tags and the visitor left before it was sealed. Also when the store answers the next
  page with a redirect to an address that has a `#` of its own, and the click had tags alone; and in Firefox when a link
  leads to the very page it is on.
- An ad that leads to a page without this script beside a shop's folder in a network is not counted for that shop.
- The iPhone's way of leaving a page loses a click on a reload when the page changed its own `history.state` in the two
  seconds before.
- Usercentrics in its older version, added by a tag, without Google's consent mode and the WP Consent API: no answer is
  ever read, so no click is recorded. "Is it working?" says that they wait for it.
- A click taken from the page before (`document.referrer`) has the time of the second page, and not the site the visitor
  came from.
- Safari keeps a cookie a script wrote for 7 days, so `asked` and a yes the script wrote last that long there, until the
  next page writes them again. The tests run in Chromium, in Firefox and in WebKit, Safari's engine, as it is on Linux.
  That one does not have the limit of 7 days but one of 365, the Firefox of these tests never keeps a page whole for its
  fast back button, and no iPhone was at hand.
- Who buys without an ad gets no number when the order is pressed within ten seconds on a checkout with a tag manager, or
  when it is made outside the checkout: by an express button on a product or cart page in `auto` without a banner plugin,
  or by one whose own code makes the order without WooCommerce's checkout hooks and has sent its answer by then.
- After a no to a banner that says nothing of it on the next page before it has started, that page may hold the click
  again, in its memory, until the banner speaks.

## Which ad an order gets

The last ad click of the order's buyer before the order was placed. Each word of that is a rule:

- **Placed** is when the shopper last pressed "Place order" for it (`orders.placed_gmt`). WooCommerce goes on
  using a checkout draft or an unpaid order for days and keeps its date, so the date alone would pass over the ad
  that brought the purchase. An order no checkout announced, such as one made by staff or read from before the
  install, is placed when it was made. Every later decision uses the same time. `created_gmt` stays
  WooCommerce's date, and the reports go by it.
- **Paying is not placing.** An order paid through its payment link, on the payment page a declined card leads to,
  or by a late notice keeps its time and its ad. The block checkout runs one hook for both, so the address that was
  called tells them apart (`/wc/store/v1/checkout/{order id}` pays). Only an order that no browser placed and that
  has no ad, such as an invoice, takes the browser that pays for it; that browser is not linked to the customer. How
  the order was made tells (`created_via`): one from a checkout was placed by a browser, also when that had no cookie
  of ours, so whoever pays by its link later gives it no ad. The one exception is the browser whose own cart became the
  order, as WooCommerce's session remembers it: it may have answered the banner since. Whoever else pays cannot refuse for
  the buyer either: their no only counts for an order that no browser placed and that has no ad. After a try at the block
  checkout's payment page that session names the order for anybody, so whom it did not know before is noted in it
  (`prosper202_oa_paying`).
- **Orders no checkout announces.** An express button makes the order by itself, often in a payment plugin's own
  address. What counts is what the request does: it makes the order (`woocommerce_new_order`) with the shopper's
  cookies. Then it is the buyer's, under the same rules about consent and staff. The payment service's own request often
  stores the row first and knows no browser; the shopper's request fills it in when it ends, and of two that store it at
  the same moment the one that knows no browser changes only the money. Ruled out as background work on a borrowed
  cookie: WP-Cron, Action Scheduler, WP-CLI, and a request whose browser is WordPress itself.
- **The buyer's** browser is the one that placed the order, unless staff placed it for somebody else:
  `Visit::isStaff()` and a billing email that is not their own account's. Then that browser is not used or linked,
  and neither is what WooCommerce noted of its visit. An account that runs the store is never linked to a browser.
- **Consent.** Refused is final: `no_consent`, and nothing is looked up. Allowed (`Consent::allowed()`): this browser
  is used and linked. Anything else is not a refusal: nothing of this browser is used or linked, WooCommerce's record
  of its visit is not read, and the order stays open to an ad of another browser of the same customer that did say yes.
  A browser in which a banner waits that only the script can see (`Visitor::isBeingAsked()`) keeps the use of the click it
  was recorded with before there was one, and is not linked to anybody. Where PHP itself sees the banner plugin, and no
  answer, nothing of this browser is used: an order placed without one has no ad from it.
- **Other browsers** of the buyer are found by the account or the billing email. Anybody can type an email, and a
  browser says itself when its click was. So a click of a browser that did not place the order counts only when it was
  stored before the order was placed (`touches.stored_gmt`), and deciding again never puts an ad found by email in the
  place of a proven one: then an email only fills an order that has none, or only a possible one.
- **Somebody else's click on a shared computer.** A touch keeps which account was signed in when it was stored
  (`touches.account_hash`, '' for nobody). A browser that did not place the order lends it no click of another account than
  the order's. A guest's order counts as the account's that has its billing email today, so a customer who signs in on one
  device and orders as a guest on another is still matched; where no account has that address, a click made in any account
  is not lent. The browser that places an order is the buyer's with everything it came by. When an account is deleted, what
  was stamped with it and linked to it gets its address's hash instead, in every shop of a network
  (`PersonalData::leaveToAddress()`).
- **A click made in no account** belongs to whoever was the first customer its browser was known to be with after it
  (`Orders\SharedBrowser`): who placed the next order there, or signed in there last. Another browser's order gets it only
  when that is its customer too, or when nobody is known after it. A browser with 2,000 orders or 2,000 customers is a
  shop's own till: no more of it is read, and no other browser's order gets its clicks. What cannot be told apart: somebody
  who clicks and never orders, before another person buys there, looks like one person who did both. `identities` keeps only
  the last time a browser was seen with somebody, so an earlier sign-in of theirs does not count.
- **When what tells who was first goes**, it gets written on the click (`SharedBrowser::losing()`, `::stamp()`): `~` and the
  customer's hash without its first letter, so that it is not taken for a click made in the account. It is the account of an
  order that is deleted or made anonymous, or a guest's address; and the address of an account that is deleted. So nothing
  changes for anybody: who the click was lent to still gets it, and whoever was next there does not. It is stamped
  `somebody` when the person is erased, as being the first there is no proof of having clicked it, or when the last order
  that had the address of somebody without an account is made anonymous. Then only orders placed in that browser are counted
  for it.
- **Two addresses may be one person**, and nothing that can be trusted says so: where she orders as a guest with one, a
  click on that browser is no ad of an order with the other. In 585 made-up orders of customers of whom four in ten have two
  addresses, 6 had no ad or an older one for that, where the rule for shared computers took 17 wrong ads out of 571 orders
  of families. Taking every address on an account's orders for its owner's finds 5 of the 6. But people order in their
  account for others: where one in seven such orders carries a relative's address, it gave 6 wrong ads more in 601 orders
  and 2 better ones. So it is left.
- **An ad an order has is not lost again.** Each time an order is decided again, the clicks it is counted for are among the
  candidates (`Recorder::kept()`), also when its account was deleted, its date was changed by hand or the days of credit are
  fewer now. It may get a better ad and never ends with less. A guest's order that goes into the account of its address (she
  registers, or staff choose her) keeps its ad too. Only when somebody else was by now the first to order after the click,
  an ad that is known to be hers takes its place, if there is one: of 22 such clicks in made-up households 14 were the
  other's. An order loses its ad only when the click is gone or later than the order, when the person is erased, when the
  buyer refuses, when it is placed anew and so decided as a new order, or when its customer changes.
- **An order whose customer changes**: another address, or another account than none, the one it had or, for a guest's, the
  one that has its address. An order that names nobody is no other customer's yet: staff may be about to type the right
  address, so it keeps its ad and its browser. Whether the store corrected a mistake or gave the order to somebody else
  cannot be told, in one save or in several, so only those of its clicks stay that are right either way: of the browser that
  placed it, of a browser that is linked to the customer it has now and may lend them, and those cut from an erased person.
  What came by the old address alone goes, also where that was only mistyped: the address may be another customer's, and
  nothing shows any more that the click was this buyer's.
- **Two requests at once.** The background run and `recredit()` write only over the row they read (`OrderRows::change()`);
  when a checkout or an erasure changed it meanwhile they read it and decide again. The checkout itself writes over any.
- **A click later than the order is no ad of it.** The numbers of clicks can start again from a lower one: the table was
  lost in a move, emptied, or restored from an older copy, or an old InnoDB forgot its counter in a restart. A stranger's
  new click would then have the number an old order names. So a new click never takes a number that an order names
  (`Touches::store()`, `Touches::passCredited()`), everything that shows an order's ad joins the click through
  `Report\Query::clickSql()` or asks `Recorder::adOf()`, which know no click that is later, and the background run decides
  again every order whose click is missing or later. Of a click that was cut from an erased person only the day is known,
  so it counts as before any order of that day. Decided again, an order's ad and its last click may have been the last of
  that day, and a click that is only its first was before both (`Recorder::kept()`).
- **An order number used again.** When a backup is put back that holds fewer orders than we have read, and not our tables,
  as one from before the install, WooCommerce gives the same numbers to new orders. A row is another order's when WooCommerce's
  key of the order (`order_key`, hashed) and its date have both changed: an owner may change the date and another plugin the
  key of an order that stays the same. A row from before 0.3.4 gets its key when the background next passes it. Until then it is
  another's when its date has changed and it names a customer of whom the order names nothing; where either names nobody,
  nothing is decided and the order takes over the row. The old row goes as that of any deleted order (`Recorder::rowOf()`, `::isAnothers()`), and so does one whose number
  is a refund's or a subscription's now. Clicks and browsers stay. Our options went with the backup, and with them
  the key that hashes customers: what was linked to a customer before matches nobody from then on, and an ad that came from
  WooCommerce's record is read from there again.
- **Renewals** share the ad of the order that began the subscription. One that renews several subscriptions belongs to the
  earliest of their first orders by date, the lower id on a tie. When a first order is deleted, each subscription it began
  has an heir of its own, its oldest renewal, which takes over the ad and `placed_gmt`. When a first order is erased by
  itself, its renewals hold its `account_hash`, `email_hash` and `evidence` in their own rows, where they are empty
  otherwise, so that they go on saying how its ad was found, or that it had none (`PersonalData::forgetOrder()`,
  `Recorder::onRoot()`, `OrderRows::evidenceSql()`).
- **WooCommerce's own record** of the visit is read where nothing else shows a proven ad, which is mostly for orders from
  before the install. Up to WooCommerce 10 it held the whole entry address, click id included. 11.4 keeps the page
  alone, so the tags it stored apart (`utm_source` and so on) are read instead. A click id without tags is `google`,
  `cpc` there, which is enough for the platform; the campaign name it makes up (`google_cpc`) is left out.
  `tests/e2e/orders-before.js` shows what the WooCommerce of the day really keeps.

**Erasing a person.** A request comes with one address (`PersonalData::person()`). The person is the account that has
it or, when no account has, the one account that ordered with it; and every address on that account's orders, so an old,
a mistyped or a second address leads to all the rest, whichever is asked for first. Not the person are

- an address on those orders that is another registered customer's own,
- another account that ordered with one of these addresses: only its orders with the address asked for are erased,
- each of several accounts that ordered with an address no account has: only the orders that carry it are erased.

When anything is kept for one of these reasons, the answer says so (`items_retained` and a message that names the way
out: a request for that account's own address). Orders are erased a hundred at a time, those that tie the addresses
together last. Once an account is deleted nothing ties its addresses together, as WooCommerce takes it off its orders:
each address is a person of its own then, and each needs a request.

The export gives only what is under the address itself and its own account, as anybody may have typed it on somebody's
order. An order whose ad was clicked in a browser that is linked to others alone, or while somebody else who still has an
account was signed in, is listed without the ad, and says why. Of a browser that several people use it gives the clicks made in the person's account, and those made in none unless somebody
else was the first customer after them and no order of the person's is counted for them.

Their browsers' clicks are deleted, unless the browser is linked to somebody else too: then only those made in their
account. Somebody else is an account that is there, or an account or address that an order has. A hash that is neither was
an account that is deleted, or an address that was corrected, and keeps nothing. Only when somebody on that browser ordered
and has no account now may the deleted one have been theirs: then it is kept, and the answer says so. A click one of their
orders is counted for loses everything that leads to them, whoever else uses the browser, and stays the ad of every order it
brought. Its `content` and `term` go always. `source`, `medium` and `campaign`, by which the reports add up, go only where
they hold an email address, also an escaped one, and so does what WooCommerce noted as the order's source. An order
WooCommerce had already anonymised (`_anonymized`) when it is first read is `erased` from the start, and no click is taken
from WooCommerce's record of it. What an erasure up to 0.3.1 left of an account deleted before goes with the update
(`PersonalData::finish()`) only from a browser that no address is linked to: on others nothing tells it from an account that
was deleted and never asked for more, and the age limit takes it.

**Erasing one order.** The order list's "Remove personal data", WooCommerce's clean-up of old orders and its own eraser all
save the order with `_anonymized`. An order read before is then `erased` too (`PersonalData::forgetOrder()`), at the end of that
request or by the next background run, which compares the mark as well. Its clicks are cut from the person unless another
order that still names its buyer is counted for them, as a first order's living renewals are, and its email is taken off
their browsers unless another order has it. The last of them that is made anonymous takes the clicks with it, and a request
to erase the person finds them by the renewals.
An address at `site.invalid`, which WordPress puts in the place of an erased one, says the same without the mark.

**Known and small.**

- A store can show more decimals than its currency has. Amounts are kept in the currency's own (ISO 4217), as the exam's
  format asks, so each order is rounded to them: 40 orders of 10.005 USD are 400.20 in WooCommerce and 400.40 here. At
  most half a cent an order, in either direction, and only where "Number of decimals" is above the currency's digits.
  Keeping more would also change what Pro compares a refund with after it has sent the sale.
- An order that staff place for a customer in the shop's own checkout looks like any other order from there, so the
  customer who pays for it by its link gives it no ad. One of the customer's known browsers still does.
- A draft made in the shopper's browser that another server then makes an order leaves no trace of that browser: the
  order is matched by its email or account alone. WooPay's own checkout may work so; it was read, not tried.

## Words used in the code

- **visitor**: 32 hex characters, random, in the `prosper202_visitor` cookie (HttpOnly, set by PHP; on a network
  `prosper202_visitor_2` for site 2, and the other cookies alike).
- **touch**: one arrival from an ad or a tagged campaign link. `is_ad`: 2 = proven ad click (a click id
  that only ads carry, or a paid `utm_medium`), 1 = could be an ad or an ordinary post (`fbclid` alone),
  0 = campaign link that is not an ad (newsletter, affiliate).
- **credit**: an order's three touches: `ad_touch_id` (last with `is_ad` 2; when there is none, last with
  1), `last_touch_id` (last of any kind), `first_touch_id`.
- **evidence**: how the order's ad was found: `browser`, `account`, `email`, `woocommerce` (its own record of the
  visit). Without one: `none`, or why, where the checkout itself knew it: `staff` was signed in there, or `no_answer` to a
  banner that PHP can read was found, or its script had noted that it waits. All three may still change, and everything but
  the words shown to the owner treats them alike (`Recorder::NO_AD`). `no_consent` and `erased` are final.
- **root order**: the first order of a subscription; a one-off order is its own root.

- **gpc**: 1 when the browser sent Global Privacy Control (`Sec-GPC: 1`, `navigator.globalPrivacyControl`).
  It asks that data not be sold or shared. The free plugin shares nothing, so by default it still matches the
  order; Pro never sends a touch or order marked so to anyone.

## Tables (`{$wpdb->prefix}prosper202_...`)

Defined in `src/Schema.php`, which is the truth. Queries must also run on SQLite (WordPress Playground
translates MySQL): no `STRAIGHT_JOIN`, no window functions, no temporary tables, no `FOR UPDATE`.

- `touches`: one row per ad or campaign arrival. Unique `touch_key`. `touched_gmt` is when it happened as the browser
  says, `stored_gmt` when the store was told, `account_hash` which account was signed in then, hashed as in `identities`: ''
  for none, the address's hash once the account is deleted; what `SharedBrowser::stamp()` writes on one made in none starts
  with `~`, or is `somebody` when it is forgotten whose it was.
- `identities`: (kind, hash) to visitor. Hashes are keyed with a secret made at install; no email is stored.
- `orders`: one row per WooCommerce order: its credit, evidence, root order, when it was made and placed, and its money
  in minor units, and WooCommerce's key of the order as an md5. A column or key that a table gets in a later version is in
  `Schema::LATER`: a new table has it from the start, and one that exists gets it in the background, as an update must not hold
  up a shopper's page. Whoever uses such a column asks `Schema::has()` or looks in the row it has read.
- `labels`: a readable name for a campaign, ad group or ad id. Written by hand, by CSV, or by Pro.

An order is **counted** in every status but `pending`, `failed`, `cancelled`, `trash` (and drafts, which get no
row). `net = counted ? gross - refunded : 0`. `gross`, `tax`, `shipping` and `refunded` are always stored.
These are the exam's rules too (`exam/FORMAT.md`), and its two exports are the plugin's `wp prosper202 export
answers` and `export money`.

## The parts and what they offer each other

```php
// Foundation (written): Plugin, Settings, Schema, Touches, Identities, OrderRows
Options::fresh(string $name)                       // as it is stored now, past the caches, for this request and the next; also ::add(), ::swap(), ::save(), ::stored()

// Capture
Capture\ClickParams::names(): string[]            // every query name worth keeping, lower case
Capture\ClickParams::read(array $query, string $referrerHost, string $path, string $userAgent): ?array
                                                  // the touch's columns, or null when the visit is not from an ad or a tagged link
Capture\Visitor::current(): string                // '' when this browser has none
Capture\Visitor::ensure(): string                 // sets the cookie when there is none
Capture\Visitor::forget(): void                   // deletes cookies and every touch no order is credited with
Capture\Visitor::pending(): ?array                // ['touch' =>, 'at' =>] from the script's short cookie, or null
Capture\Visit::buyer(): string                    // the number of the browser that places an order, made when it has none; '' when it gets none
Capture\Visitor::mark(string $clickId): string    // the number in prosper202_mark, which the script makes too
Capture\Visitor::saidYes(): bool                  // a banner's own yes was read in this browser
Capture\Visitor::isBeingAsked(): bool             // a banner in this browser waits for its answer: keep, link and send nothing new
Capture\Visitor::seal(array $params, string $path, string $referrer, int $at): string   // a click no one but this store can read
Capture\Consent::allowed(): bool                  // may what this browser came by be used: for its order, or to know its customer
Capture\Consent::mayRecord(): bool                // may PHP itself store a new click
Capture\Consent::state(): string                  // 'allowed', 'refused' or 'unknown' (a banner only the browser can read)
Capture\Consent::plugin(): string                 // the banner plugin that is on and followed, or ''
Capture\Consent::plugins(bool $showing): array    // all that are on and show their banner, or that are on and do not
Capture\Consent::banner(): string                 // the same, or 'WP Consent API' when only that says that somebody asks
Capture\Consent::wasAnswered(): bool              // whether any browser ever had an answer for that banner
Capture\Consent::isRead(string $banner): bool     // whether an answer to that banner can be read at all
Capture\Consent::toldByPages(): string            // 'yes', what the pages wait for where PHP sees no banner, or ''; for the screen alone
Capture\Consent::daysWithoutYes(): int            // on how many days clicks have waited since the last yes; for the screen alone
Capture\TagManager::isFree(string $zone): bool    // whether the store has learned that its tag manager brings no banner there
Capture\RealCookieBanner::adServices(): ?array    // the numbers of its services for advertising, or null
Privacy\PersonalData::withoutPerson(string $wooSource): string   // an order's source without an email address in it

// Orders
Orders\Credit::pick(array $touches, int $orderTime, int $windowDays): array   // pure: ad_touch_id, last_touch_id, first_touch_id
Orders\Recorder::place(\WC_Order $order, bool $fromShopper, bool $justNow = false): void   // credit and money for a new order; safe to repeat
Orders\Recorder::recredit(int $orderId): void                                 // decide again with what is known now
Orders\Renewals::describe(\WC_Order $order): array                            // ['root_order_id' => int, 'kind' => 'order'|'renewal']
Money\Minor::from(string $amount, int $decimals): int ; Minor::text(int $minor, int $decimals): string
Money\OrderMoney::of(\WC_Order $order): array     // the money columns of the orders table
Orders\MoneySync::sync(int $orderId): void        // recompute one order's money row from WooCommerce
Background::run(int $seconds = 20): array          // what it did; also Background::overdue(), ::unschedule()

// Reports
Report\Query::rows(array $query): array ; Report\Query::totals(array $query): array
   // $query: from, to (store dates), by (platform|campaign|ad|source|term|landing), credit (ad|last|first), platform, campaign, currency
Report\Orders::page(array $query): array          // one row per order, for the list and the CSV
Labels::name(string $platform, string $kind, string $id): string ; Labels::save(...)
```

## Hooks other code may use (Pro uses only these)

| Hook | When |
| --- | --- |
| action `prosper202_oa_loaded( Plugin $plugin )` | The free plugin is ready |
| filter `prosper202_oa_touch( array $touch, array $params )` | Before a touch is stored |
| action `prosper202_oa_touch_stored( int $touch_id, array $touch )` | After a new touch row |
| filter `prosper202_oa_is_staff( bool $is_staff )` | Whether this visitor runs the store, whose visits are not recorded |
| action `prosper202_oa_order_credited( int $order_id, array $row )` | An order's credit was set or changed |
| action `prosper202_oa_order_money( int $order_id, array $before, array $after )` | An order's money row changed (`$before` is empty for a new row) |
| filter `prosper202_oa_report_rows( array $rows, array $query )` | Report rows before they are shown or exported. A row may carry `weight`: a whole number in the row's own minor units (`decimals`), how much money there is to look at in it, made or lost. Rows come largest `weight` first, sign ignored, then by `net`; without one a row's weight is its `net` |
| filter `prosper202_oa_report_columns( array $columns, array $query )` | Report columns |
| filter `prosper202_oa_tabs( array $tabs )` | Admin tabs: `slug => [ 'label' =>, 'render' => callable ]` |
| action `prosper202_oa_background` | Each background run, after the free plugin's own work is done and noted. After a failure, or the end of the process, it is next called an hour later |
| action `prosper202_oa_identity_linked( string $kind, string $hash, string $visitor )` | A browser with ad clicks was tied to an account or email |
| action `prosper202_oa_touches_deleted( int[] $touch_ids )` | Ad clicks were deleted, by age or on request |
| action `prosper202_oa_touches_anonymised( array $touches )` | Ad clicks an order still counts were cut from the person |
| action `prosper202_oa_report_notices( array $query )` | Above the Ads table, for messages |
| filter `prosper202_oa_report_totals( array $sums, array $rows, array $query )` | Report totals |
| filter `prosper202_oa_found_ids_table( string $table )` | A table of ad ids found another way, to join in the report |
| filter `prosper202_oa_sends_to( string[] $names )` | Names of the outside services an add-on sends sales to, such as `Meta`. Empty by default. The settings screen and the suggested privacy text say so |
| action `prosper202_oa_browser_forgotten( string $visitor )` | A shopper took their yes back: everything of that browser no order counts is deleted, and an add-on drops what it holds for it |
| filter `prosper202_oa_page_cache( bool $found )` | Whether finished pages are kept for the next visitor, so that PHP leaves clicks to the script |
| filter `prosper202_oa_new_visitors_max( int $max )` | New visitors an hour from one network address; 0 for no limit |
| filter `prosper202_oa_consent( ?bool $said )` | Consent answered by other code: true, false, or null for the plugin's own reading. False also overrules a yes the script read |
| filter `prosper202_oa_renewal_of( int $first_order_id, WC_Order $order )` | The first order a renewal belongs to, or 0 |
| filter `prosper202_oa_currency_digits( int $digits, string $currency )` | Decimal places of a currency |

## Background work

Checkout never waits for it. `Background::run()` syncs changed orders and backfills old ones in short
time-boxed slices. It is started by Action Scheduler hourly, and by any admin page view when the last run is overdue, so a store
with no working cron stays right. While orders are left to read, each slice plans the next (`prosper202_oa_run_more`).
A stored order is compared with its row as WooCommerce would read it: an empty or unknown currency, or an email it would not
take, is no difference, or such an order would be read whole in every run.

A step that fails leaves the run unfinished, is noted (`failed`), and is tried again by the next hourly run; "Check now" and
the command line say so instead of calling every order up to date. Orders that cannot be read are counted for the whole pass
over the store, however many slices that takes.

One run reads all orders once (`walk`), then the customers whose browsers were linked since the last run (`match`). When
the customers take many slices, each slice after the first reads only the newest page of orders, for an hour at most
(`walked`). `match` remembers the number of the last link it has dealt with. When links were deleted and the highest number
is now below that, it goes through those seen since the last run that got to the end (`matched`), and not through all.

Columns and keys that a table got later (`Schema::LATER`) are added here, while the table goes on being read and written
(`ALGORITHM=INPLACE, LOCK=NONE`). A change of a table waits for whoever reads it, and everybody after it waits for the change,
so it gives up after two seconds and is tried again a day and an hour later. Until then, and where the database never allows
it, shoppers' pages and the checkout do all they did before: only forgetting an order takes longer, and a number used again is
known by its date and customer alone. So `Schema::VERSION` is not raised for them, which would have each page try.

Action Scheduler does not repeat an action that ended the process. So when the last good run is two hours old, any page
looks, once an hour, whether there is still an hourly action, and plans one if not. An order that ends the process is
left alone after the third such run: the first tells only that something did, the next two which order. A day later, when
"Check now" is chosen, or after an update of the plugin it has one more try, and is left alone again when that ends the
process too.

Rows from version 0.1 have no `placed_gmt`. The run dates them, 2,000 at a time, as an update that did so at once held up the
first pages of a large store for seconds. Until then `OrderRows::get()`, `::placedSql()` and `::placedAt()` read WooCommerce's
own date for them, and nothing reads the column directly.

What a run notes (`prosper202_oa_background`) is written by a run alone, each time on a fresh read. A page writes only
`prosper202_oa_background_looked`, when it looked last: pages read all options when they begin, so one that wrote more
would bring back what has changed since. Other plugins' work (`prosper202_oa_background`, the action) leaves a mark while it
runs. A mark five minutes old means that the process ended there, and the next page looks for the hourly action.

After an install or an update the first page makes the tables, and there may be several first pages at once. Each tries
quietly, looks whether every column and key is there, and only what is missing after two tries is tried where WordPress
writes the reason in the log. Then the next owner's page tries again. Of the pages that find a look for the hourly action
due at once, the one that changes `prosper202_oa_background_looked` plans it.

**An object cache** (Redis, Memcached) is shared by the pages, and often not by cron or the command line, whose PHP may lack
the extension: what those store, the pages do not hear of. WordPress makes that last. `update_option()` compares with the
cache, and when the database holds the new value already, it leaves the cache as it was. So after an update from the
command line every page would make the tables again. What the plugin decides by, or writes at the same moment as others,
therefore goes through `Options`: read afresh before it is compared, added without writing over what somebody else has
added (`add_option()` does write over it, and the store's key is made once), changed only from what was seen, and deleted
wherever it is cached (`delete_option()` leaves what a page put under the option's own name). Orders are
read afresh in the same way (`Orders\Store::fresh()`). Both go through `Cache::drop()`, because the drop-ins for Memcached
and of WP Redis delete nothing when another request was first, and leave this one its own old copy. It never writes to the
shared cache, not even a value it deletes at once: a checkout that read that instead of its order ended there. Nor does it empty
all of this request's copies for that one, as what a plugin keeps for one request alone would go too: Memcached's drops the
copy when it is asked to read past it, WP Redis has a method for it, and only an unknown drop-in with neither is emptied. A run empties its own
copies as it goes (`Cache::forget()`), also those of Memcached's drop-in, which has no call for it: 27 KB stayed for each
order read. The admin pages read the last run's notes from the database itself.
Every visitor's page trusts the cache, and a cache out of date costs it one look for the hourly action.
`tests/bed/object-cache.sh` gives a test store Redis, with or without the command line.

## Files to download

`Report\Csv::send()` writes a file to the disk first and sends it whole with its length, or sends a page with status 500 that
says what to do. The temporary file has no name from the moment it is made, so it is gone however the request ends. Orders are
read a page at a time, 60,000 of them in 14 MB. The ads of a report are in memory together, as an add-on puts its columns beside
all of them at once: 20,000 need about 80 MB, and about 100 MB with Pro's costs. So the file asks for the memory WordPress gives
its own admin pages, and when that is not enough the page says to choose fewer days. A file is whole or it is not sent, so a
host that ends a request before that sends nothing: above 100,000 orders the page says so beside the button, before anybody
waits for it.

## Rules for every file

- PHP 7.4 syntax: no `match`, union types, enums, constructor promotion, named arguments, `readonly`.
- Namespace `Prosper202\OrderAttribution`, one class per file, PSR-4 under `src/`.
- Every global name (option, hook, cookie, handle, table) starts with `prosper202`.
- Every `$wpdb` value goes through `prepare()`; table names through `%i`. Every `$wpdb` write is checked:
  `false` is a failure, and the caller decides whether to log it (shopper's request) or show it (admin).
- Escape on output, nonce and `manage_woocommerce` on every admin action, text domain
  `prosper202-order-attribution`.
- Money is integers in minor units (`Money\Minor`); never floats added together.
- No outside request, script, font or image in the free plugin.
- Plain words in everything a store owner reads. No jargon without its meaning beside it.
