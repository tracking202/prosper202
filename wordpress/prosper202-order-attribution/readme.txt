=== Prosper202 Order Attribution ===
Contributors: tracking202
Tags: woocommerce, ads, attribution, conversions, utm
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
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
* If a shopper refuses your consent banner, nothing about their click is kept.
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

It can only see clicks from now on. Open Prosper202, then Set up: "Is it working?" says what it has seen. To try it yourself, open one of your ads' links in a private window. Visits by signed-in store staff are left out on purpose.

= Why does Google or Facebook say I had more orders than this? =

Ad platforms also count people who only saw an ad, guess at orders they could not observe, and each claims the same order. Here an order counts once, for one ad that was really clicked. The number here is usually lower, and each one has an order behind it that you can open.

= Why are some orders under "No ad known"? =

Most of them did not come from an ad: people search, type your address or follow a link. Some came from an ad and refused the consent banner, or clicked on another device. They are always shown, never spread over your ads.

= Does it slow my store down? =

It should not be noticeable. One short script is part of the page itself, so there is no extra file to fetch. The database is written to when someone arrives by an ad or a tagged link and when an order is placed or changes. Once an hour it checks refunds and renewals in the background.

= Does it work with my cache plugin? =

Yes. The script catches clicks on pages that come from a cache. You do not need to exclude any page.

= Does it work with subscriptions? =

Yes, with WooCommerce Subscriptions, Subscriptions for WooCommerce and YITH WooCommerce Subscription. Each renewal counts for the ad that brought the first order, in a column of its own.

= Does it ask my visitors for consent? =

It shows no banner of its own. If your store has a consent banner that works with the WP Consent API or is one of those Prosper202 knows, it waits for the answer and obeys it. Under Settings you can also make it always wait. Which rules apply to your store is a question for a lawyer, not for a plugin.

= What does it store about a shopper? =

A random number in a cookie, the ad's details from the link, the page opened, the website they came from and the kind of device. Customers are recognised by a scrambled form of their account number and email address, which cannot be read back. It stores no IP address. WordPress's own tools under Tools export or erase it for one person.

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

= 0.1.0 =
* First version.
