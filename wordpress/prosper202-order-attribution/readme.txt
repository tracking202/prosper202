=== Prosper202 Order Attribution ===
Contributors: tracking202
Tags: woocommerce, ads, attribution, conversions, utm
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.4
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

A little, and never by making a page wait for another server. Each shop page carries a script of about 28 KB, 9.5 KB as it travels; there is no extra file to fetch. When someone arrives by an ad or a tagged link, their browser sends the store one short request and the database is written to. Where a consent banner or a tag manager is waited for, it sends one more, which records nothing of the shopper; once a day at most the store notes that one was waited for, and which. The database is also written to when an order is placed or changes. Once an hour it checks refunds and renewals in the background.

= Does it work with my cache plugin? =

Yes. Where pages are cached, the script in the page records the ad click, and ads do not keep a page out of the cache. Two things to know. Cart, checkout and account pages must not be cached, as WooCommerce itself asks; most cache plugins see to that. And if a plugin delays, combines or moves scripts, this one should be left where it is: Prosper202 asks the common ones for that by itself. If "Is it working?" under Set up stays empty, leave out scripts named prosper202-visit in that plugin's settings. Visitors who block all scripts are missed. An object cache, such as Redis or Memcached, is fine.

= Does it work with subscriptions? =

Yes, with WooCommerce Subscriptions, Subscriptions for WooCommerce and YITH WooCommerce Subscription. Each renewal counts for the ad that brought the first order, in a column of its own.

= Does it ask my visitors for consent? =

It shows no banner of its own. If your store has a consent banner that works with the WP Consent API or is one of those Prosper202 knows, such as Complianz, CookieYes, Cookiebot, Cookie Notice or WPConsent, it waits for the answer and obeys it. Until then your store records nothing and sets no new cookie. While a banner waits, an encrypted note of the click goes with the shopper from page to page, in the address, and is taken out of it as the page opens. Only your store can open the note, and only for a day. It may show in the browser's history. On a page with a tag manager, which may add a banner, it waits ten seconds to see whether one comes, and finds the common ones. Once enough shoppers in a time zone were shown none it waits only two there, until the first banner is seen. "Always wait for a yes" under Settings records nothing until a banner says yes, so it works only with a banner Prosper202 can read. A few pass on no answer, and then no click is recorded. "Is it working?" under Set up says how it stands with yours. Which rules apply to your store is a question for a lawyer, not for a plugin.

= What does it store about a shopper? =

A random number in a cookie, the ad's details from the link, the page opened, the website they came from and the kind of device. Customers are recognised by a scrambled form of their account number and email address. The key for that is kept in the same database, so the address cannot be read out of it, but someone who has a copy of your whole database could check whether an email address they already know is among them. Someone who buys without an ad gets the random number too, so that an ad they click later is known to be theirs. It keeps no IP address. To stop programs from filling the database, it counts new visitors from each network address, under a scrambled form of that address which changes every hour and is deleted afterwards. To learn whether your tag manager ever brings a consent banner, it notes for each time zone on how many days, and from how many networks, shoppers were shown none, but not who they were. WordPress's own tools under Tools export or erase it for one person.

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

= 0.3.4 =
* More consent banners are followed: Adapta RGPD, EU Cookies Bar, and those in SEOPress, SlimStat and King Addons.
* Where a tag manager never brings a banner, short visits and quick purchases count too, once enough shoppers were shown none.
* An order without an ad says why, where the checkout knew it.
* When WooCommerce gives an order number out again, the new order no longer takes over the old one's ad.

Everything that changed, and earlier versions, are in changelog.txt.
