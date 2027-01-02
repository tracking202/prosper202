=== Prosper202 Order Attribution ===
Contributors: tracking202
Tags: woocommerce, ads, attribution, conversions, utm
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.2
License: @@LICENSE@@
License URI: @@LICENSE_URI@@

See which ad brought each WooCommerce order, and what that ad is worth after refunds and renewals. Nothing leaves your store.

== Description ==

You pay for ads. Orders come in. Which ad brought which order?

Prosper202 notes the ad when a visitor arrives by one, and matches it to the order when they buy, the same day or weeks later. Refunds take money off the ad that brought the order. Subscription renewals add to the ad that brought the first order.

**What you see**

* One sentence: what your ads brought in, and for how many orders the ad is known.
* A table from Google, Meta, Microsoft, TikTok, Pinterest and others down to campaign, ad group and single ad, with clicks, orders, sales, renewals, refunds and what is left.
* The orders with no known ad, always shown, by where WooCommerce says they came from.
* On each order: which ad, when it was clicked, and how we know.
* An "Ad" column and filter in WooCommerce's own list of orders.
* Downloads of all of it as CSV files.

**How an order is matched**

* By the browser that clicked the ad.
* By the customer's account or email address, when they click on one device and buy on another that the store knows.
* For orders placed before you installed it, by the visit WooCommerce itself kept, when that holds an ad click.

**What you need to do**

Install and activate it. That is all for orders by ad platform. To see campaigns and ads by name, paste one line of text into each ad platform. The Set up screen has the line and says where it goes.

**Made for ordinary hosting**

It needs no other service, no account and no server of your own. Everything is kept in four small tables in your own database. It works with the block checkout and the classic one, with page caches, and with both ways WooCommerce can store orders.

**What it cannot do**

* It knows of ads that were clicked, not ads that were only seen.
* If a shopper refuses your consent banner, their click is not recorded.
* If someone clicks on one device and buys on another as a stranger, no tool on your site can connect the two.
* Google and Microsoft put numbers in their links, not names. You give a campaign its name once, by hand or from a file.
* It does not know what your ads cost.

There is a separate paid add-on. Nothing here is locked or limited without it.

== Installation ==

1. In your WordPress admin, go to Plugins, then Add New, and search for "Prosper202 Order Attribution".
2. Choose Install Now, then Activate. WooCommerce must be active.
3. Open Prosper202 in the menu. The first ad click shows there by itself.

To see campaigns and ads as well, open Prosper202, then Set up.

== Frequently Asked Questions ==

= I installed it and see no ads. Is it broken? =

It can only see clicks from now on. Open Prosper202, then Set up: "Is it working?" says what it has seen. To try it yourself, open one of your ads' links in a private window and keep the page open for 15 seconds. Visits by signed-in store staff are left out on purpose.

= Why does Google or Facebook say I had more orders than this? =

Ad platforms also count people who only saw an ad, guess at orders they could not observe, and each claims the same order. Here an order counts once, for one ad that was really clicked. The number here is usually lower, and each one has an order behind it that you can open.

= Why are some orders under "No ad known"? =

Most of them did not come from an ad: people search, type your address or follow a link. Some came from an ad and refused the consent banner, or clicked on another device. They are always shown, never spread over your ads.

= Does it slow my store down? =

A little, and never by making a page wait for another server. Each shop page carries a script of about 25 KB, 9 KB as it travels; there is no extra file to fetch. When someone arrives by an ad or a tagged link, their browser sends the store one short request and the database is written to. Where a consent banner or a tag manager is waited for, it sends one more, which writes nothing. The database is also written to when an order is placed or changes. Once an hour it checks refunds and renewals in the background.

= Does it work with my cache plugin? =

Yes. Where pages are cached, the script in the page records the ad click, and ads do not keep a page out of the cache. Two things to know. Cart, checkout and account pages must not be cached, as WooCommerce itself asks; most cache plugins see to that. And if a plugin delays, combines or moves scripts, this one should be left where it is: Prosper202 asks the common ones for that by itself. If "Is it working?" under Set up stays empty, leave out scripts named prosper202-visit in that plugin's settings. Visitors who block all scripts are missed. An object cache, such as Redis or Memcached, is fine.

= Does it work with subscriptions? =

Yes, with WooCommerce Subscriptions, Subscriptions for WooCommerce and YITH WooCommerce Subscription. Each renewal counts for the ad that brought the first order, in a column of its own.

= Does it ask my visitors for consent? =

It shows no banner of its own. If your store has a consent banner that works with the WP Consent API or is one of those Prosper202 knows, it waits for the answer and obeys it. Until then your store records nothing and sets no new cookie. While a banner waits, an encrypted note of the click goes with the shopper from page to page, in the address, and is taken out of it as the page opens. Only your store can open the note, and only for a day. It may show in the browser's history. On a page with a tag manager, which may add a banner, it waits ten seconds to see whether one comes, and finds the common ones. With any other banner, choose "Always wait for a yes" under Settings. Which rules apply to your store is a question for a lawyer, not for a plugin.

= What does it store about a shopper? =

A random number in a cookie, the ad's details from the link, the page opened, the website they came from and the kind of device. Customers are recognised by a scrambled form of their account number and email address. The key for that is kept in the same database, so the address cannot be read out of it, but someone who has a copy of your whole database could check whether an email address they already know is among them. Someone who buys without an ad gets the random number too, so that an ad they click later is known to be theirs. It keeps no IP address. To stop programs from filling the database, it counts new visitors from each network address, under a scrambled form of that address which changes every hour and is deleted afterwards. WordPress's own tools under Tools export or erase it for one person.

= Which cookies does it set? =

Only for shoppers who came by an ad or a tagged link, or who are at the checkout. If a consent banner asks them, only after a yes, unless you chose "Do not wait" under Settings. Where your banner allows cookies until somebody refuses, as many are set up to do for visitors from the United States, they are set at once and deleted on a no. For your cookie notice:

* `prosper202_visitor`, 400 days: the random number that recognises the browser.
* `prosper202_known`, 400 days: whether your consent banner was answered.
* `prosper202_mark`, 400 days: a number made from the last ad click's id, so that no click is recorded twice.
* `prosper202_click`, 7 days at most: the ad click itself until your store has recorded it or, for an hour at the checkout, that the buyer may be remembered.

All four are your store's own and none is read by another website. Your banner calls them marketing cookies.

= I use more than one currency. =

Amounts in different currencies are never added together. Choose the currency above the report.

= What happens when I delete the plugin? =

Its data stays, so that you can come back, unless you tick "Delete everything it recorded too" under Settings. Your WooCommerce orders are not touched either way.

== External services ==

None. This plugin connects to no outside service, sends nothing to the ad platforms or to us, and loads no file from another website. What it records stays in your own WordPress database.

== Screenshots ==

1. What your ads brought in, and the table by ad platform, campaign and ad.
2. The table opened down to single ads.
3. Every order with its ad and how the two were matched.
4. Set up: what works already, and the line of text for each ad platform.
5. The ad on a WooCommerce order.

== Changelog ==

= 0.3.2 =
* While a consent banner waits, a click is kept also when the page it came to changes its own address, when a link or the store tells the next page nothing, when a known shopper reloads, and in a sort box drawn by a script.
* A banner that a tag manager adds late is waited for on every page, not only on the first.
* A store in a folder counts ads that lead to a page beside that folder.
* What Pixel Manager allows by itself is never taken for a shopper's yes, also where it names countries. Where it is set to ask first, that is known before its own script has loaded.
* On a store with a page cache, the report of a click no longer starts PixelYourSite's session, whose cookie can keep a page from being served from the cache.
* A yes given to an earlier banner no longer counts as an answer to a new one under "Is it working?".
* On a computer that several people use, an ad click counts for the first of them who ordered or signed in after it, and not for somebody else's later order on a phone.
* An order that is given to another customer, or whose email address is changed, no longer keeps an ad that was found only through the earlier one.
* Erasing somebody whose account was deleted before now removes their clicks too, also those an earlier version left behind.
* Subscription renewals keep their ad when WooCommerce makes the first order anonymous.
* An order placed at the same moment as background work is no longer given an outdated ad. On large stores that work no longer starts over when a customer is erased.
* The Orders tab says beforehand when a file will hold more than 100,000 orders.
* Tried in Firefox and in Safari's engine too.

= 0.3.1 =
* An order keeps its ad when its customer's account is deleted, its email address is corrected or the days of credit are changed.
* Somebody else who pays for an order and has refused the consent banner no longer takes the ad off it.
* A click counts also when the ad led to a page outside the store's own, and when the shopper reloads before answering the banner.
* Nothing in a link can pass for an answer to the consent banner, and "Is it working?" says when nobody has answered a banner yet.
* A shared object cache, such as Redis or Memcached, is never given a wrong value to read.
* Orders that WooCommerce makes anonymous are forgotten here too, and erasing somebody also removes an address a link carried.
* CSV files are complete or not sent at all, and large stores' files need less memory.

= 0.3.0 =
* Follows consent banners more strictly: nothing is kept until a shopper has answered, and a no always counts.
* Keeps the right ad for orders finished later or paid by somebody else, for express buttons, staff orders, shared computers and renewals of several subscriptions.
* Recognises a customer's first device, also when that first order came without an ad.
* Reads the old orders of a large store in minutes, and works with Redis and Memcached object caches.
* Every screen counts orders and renewals apart, and the Ads tab says how to see which ad loses money.
* The CSV files keep long ad numbers whole, and open safely in programs that split on commas, semicolons or tabs.
* Erasing a customer's data covers every email address they ordered with.

= 0.1.0 =
* First version.
