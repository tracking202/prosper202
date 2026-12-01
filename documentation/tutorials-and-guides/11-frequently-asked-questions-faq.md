# Frequently Asked Questions (FAQ)

## What is Prosper202?

Prosper202 is analytics tracking software that enables users to track profit and loss, conversion metrics, do split testing, and much more. We can track almost any traffic source and pretty much any affiliate offer/network/advertiser. We are not an affiliate network software nor are we a media server. Prosper202 was specifically designed to help people track their marketing campaigns and how well it's doing. Whether you are an affiliate, a small business owner, an agency, a product owner, etc.. we can help. Unsure if Prosper202 is right for you, feel free to contact us and ask.

 ## What is the difference between Tracking202 and Prosper202?

Tracking202 was our hosted solution for our flagship analytics tracking software and Prosper202 is the self-hosted solution. They are essentially the same thing.

 ## Can I use shared hosting to install Prosper202?

As a general rule of thumb, we do not recommend using shared hosting to run your Prosper202. Most shared hosting services do not meet the requirements of installing Prosper202 and even if you could get it to work, we highly recommend against it for performance reasons.

There are many affordable VPS or better hosting solutions, and we always strongly recommend using those instead.

 ## Will Prosper202 Work With My Web Host?

There is no way for us to tell specifically as there are too many web hosts out there for us to know of or even check. In general, most web hosts can be configured or install software to make it work, but by default, it is difficult to tell. If you want to be certain, please check our list of recommended web hosting companies who already support current Prosper202 users: [Web Hosting Services](../partnering-with-us/01-web-hosting-services.md)

 ## I am having issues with installing or upgrading Prosper202 or some other technical issue

Please refer to our setup and upgrade guides on this site respectively. If you require additional assistance, you must be a paid support subscriber.

In general, installs and upgrades work fine. If there is an issue, it might warrant a closer look but we do not offer free support so if you require assistance, we ask that you be a paid subscriber first.

## Can I install Prosper on a subdomain?

In general it is best to install Prosper on its own standalone domain but people have installed Prosper on subdomains and made it work.

## Does my tracking domain need HTTPS?

Serve it over HTTPS if you can. The click cookies a landing page or a conversion pixel on another site relies on are `Secure; SameSite=None`, and browsers only keep those over HTTPS.

Tracking links, pixels and postback URLs (Get Links, Postback / Pixel, API integrations, and the API and CLI) use https:// unless your install is explicitly http-only: a tracking domain saved with `https://` or `http://` keeps that scheme, and one saved without a scheme takes the one you reach Prosper202 on. Save it as `https://track.example.com` to hand out https:// links whichever way you sign in, or as `http://track.example.com` on a domain with no certificate.

Over plain HTTP, Prosper202 reads each click cookie's second copy (`tracking202subid-legacy` and so on), which browsers keep on the usual first-party terms:

- A landing page or thank-you page on the tracking domain's own site works. An example is a tracker at `track.example.com` with a landing page at `www.example.com`.
- The Get LP Code redirect page (options 2 and 3) works from any site. It finds the click through a cookie on the landing page itself.
- A plain `lp.php` link or a pixel on another site cannot carry the click. A browser will not keep or send the tracker's cookie there. Pass the subid in the pixel. Without one, a pixel can fall back to the visitor's last click from the same IP address, a guess, only for an account with **Match conversions by IP address** on (Personal Settings, under Advanced): an account made on 1.9.79 or later starts with it off ([Same-IP fallback](../api/14-users.md#same-ip-fallback-user_pref_same_ip_fallback)).

## Where does the password reset email link to?

To the tracking domain stored in **Account › Personal Settings**, never to the address the reset was requested from. Whoever asks for a reset chooses that address, and the email goes to the account's owner. If no tracking domain is set, the email gives the reset page and its code without a link: open it on the address you sign in at.

## Does the installer set my tracking domain?

No. A fresh install has no tracking domain stored, and until you set one:

- The pages build the links, snippets and postback URLs they show you on the address your browser used to open the page. Open them on the address your visitors and networks will use, or the links name that other address.
- Anything sent to someone else uses the server's own name and port instead: the address registered with the hosted service (which runs the automatic cron jobs by calling your install back) and its cookie for your install's address. Behind a reverse proxy or a published container port, that may be an address nobody outside can reach.
- The password reset email has no link (see above).

To set one, sign in as the account the installer created, open **Account › Personal Settings**, expand **Advanced** and fill in **Tracking domain** with the host only, such as `track.example.com`. The same value is `user_tracking_domain` on `PUT /api/v3/users/1/preferences`, or `p202 user prefs update 1 --user-tracking-domain track.example.com` from the CLI. That first account's value is the one the password reset email, the landing-page script and the scheduled jobs use; any other account's value is used only by the pages that account signs in to.

## My install is behind Cloudflare, a load balancer or a reverse proxy. Why does every click have the same IP address?

Prosper202 reads the visitor's address from a proxy's `X-Forwarded-For` header only when the proxy is listed in the `P202_TRUSTED_PROXIES` environment variable. Any visitor can send those headers, so from an unlisted address they are ignored and the address that connected is recorded. Behind an unlisted proxy that is the proxy's address, for every click. **Account › Settings** warns when it sees this, and names the address.

With the variable not set, Cloudflare's published ranges are trusted, so an install behind Cloudflare alone needs nothing. Behind anything else, list your proxies, separated by commas or spaces: single addresses, CIDR ranges, or `cloudflare` for Cloudflare's ranges. A list replaces the default, so keep `cloudflare` in it if Cloudflare is in front too. For example, with Apache:

```
SetEnv P202_TRUSTED_PROXIES "cloudflare, 10.0.0.0/8"
```

With PHP-FPM use `env[P202_TRUSTED_PROXIES] = ...` in the pool, and in a container set it in the environment. Account › Settings shows the value it sees under **Trusted proxies**.

- One header is read: `X-Forwarded-For`, which Cloudflare and most proxies and load balancers add the visitor's address to. If your proxy writes the address somewhere else, name that header in the `P202_CLIENT_ADDRESS_HEADER` environment variable, set like the list above: `Forwarded` (RFC 7239), `CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP`, `X-Cluster-Client-IP`, `X-Sucuri-ClientIP` or `Client-IP`. Name only a header your proxy writes on every request: one it passes through untouched is whatever the visitor sent. **Account › Settings** shows the header under **Visitor address header**, and warns when requests from a listed proxy arrive without it but with another forwarding header. A name it cannot read reads no header (every visitor is then recorded at the proxy's address), and the PHP error log says why, at most once an hour.
- The address recorded is the rightmost hop that is not one of your proxies, walked from the right for at most 20 hops, so a visitor can neither choose it nor change it by adding hops or other headers. A hop that names no address (`unknown`, or an obfuscated `for=_hidden`) stops at the proxy that passed it on.
- The same list decides whether a proxy's `X-Forwarded-Proto: https` makes cookies Secure, and so does `proto=https` in `Forwarded` when `Forwarded` is the header named.
- `P202_TRUSTED_PROXIES=none` trusts no proxy, not even Cloudflare, and so does a variable that is set but empty.
- If one entry cannot be read, no proxy is trusted and the PHP error log names the entry, at most once an hour.

 ## Is Memcache required?

No, but strongly recommended.

 ## The number of clicks shown in Prosper is different than what is shown in my network/traffic source.

This could be due to a number of reasons. Have you checked to see if Prosper is showing all clicks, filtered clicks, or real clicks? For an understanding of what these are, see the next question. Next, any tests the network/advertiser and/or traffic source does may not reflect on your click count with them but will be recorded by Prosper. Because filtering is also different between each source, the count can differ. Finally, be aware that any incomplete redirects or traffic that pings certain sources can throw counts off as well, such as users hitting your landing page triggering logs but not through your ad link. If you require additional assistance, we can take a look if you are a paid subscriber.

 ## What's the difference between a filtered click and a real click?

By default Prosper tries to detect whether or not a click is real (green) or fake but either way it records all clicks for the record. A filtered click (red), while recorded, does not count towards cost measurements in your Prosper analytics. An example of a filtered click could be bots crawling your ads. Another example might be a repeat IP that reloads your page but did not click on your ad again. By default a click is filtered when it comes from an address a user of your install last signed in from (your own clicks), from one of the built-in search engine crawler ranges, or from an address that already clicked within the last day (a repeat visit).

You can change this in **My Account › Personal Settings › Click filtering**: switch any of those three checks off, set the repeat visit window to 1 hour, 6 hours, 24 hours or 7 days, and keep a list of addresses or blocks (such as `203.0.113.0/24`) that are always counted (a client's office that tests your links) or always filtered (a click farm). The same card tests an address: it says whether a click from it would be filtered, and by which rule. Changes apply to clicks from then on. To see why a click was filtered, `p202 click get <id>` and the API's click answer show `filter_reason` (clicks recorded before 1.9.79 have none). See [Why a click is filtered](../api/09-clicks.md#why-a-click-is-filtered). Clicks from crawlers, ad reviewers (such as AdsBot-Google), link previews, headless browsers and uptime monitors are still redirected normally, but are recorded as bot clicks: they show under "Filtered out bot clicks", not under "Real clicks". See [Bot clicks](../api/09-clicks.md#bot-clicks). 

## I tried to analyze my campaign but the data is not showing, why?

Please go to Overview > Group Overview and see if that's what you're looking for. Please also note that there are additional filter options most people miss. Please explore all parts of Prosper before contacting us about this. If you've tried to look everywhere and your data is still missing, we can help troubleshoot but you'll need to be on a paid support plan.

 ## Are there any limitations with the free Prosper202?

No. There are no click limits or any other limits we set. This is the full blown Pro version of the software with all the bells and whistles. It can handle insane amounts of traffic. We're giving it away because it stopped making sense to build two different versions of the software (a Lite version and a Pro version) and we felt that rather than charge for Pro, giving it away was a huge value add for the community. In return, we decided to no longer offer free support. We felt it was fair that if you needed assistance, you can pay for it considering the software is free and that we made great efforts to provide free documentation and video tutorials such as the one found on this site.

 ## I can't find my login or its not working

Your Tracking202 login is different from your Prosper202 login. When you installed Prosper202, you should have been asked to set up a separate login. Please refer to our setup tutorial for assistance to see if you did this correctly. If you are still having trouble after reviewing the video tutorial, please contact us then. Please note we do not offer free support so you'll need to be on a paid support plan for us to help. If you lost your login, there should be a link for you to reset your password. If all else fails, you may need to reinstall Prosper as we have no access to the Prosper install on your own server.

 ## My keywords are not showing up, what's wrong?

Some traffic sources such as Google and Bing have specific tokens required for keyword tracking to show up. For Google its {keyword} and for Bing its {QueryString}. Other sources may have different requirements. Whatever the requirement is, please check with your traffic source accordingly. Simply add the token to the end of your t202kw= parameter created by your generated tracking link if it hasn't already done so, and it should work. If you've already done this and your keywords are still not showing up, you may need further assistance. Please subscribe to one of our support plan for further help.

 ## My tracking link works but I'm not seeing any conversions

Please make sure your conversion tracking is set up properly. There are multiple ways Prosper can track conversions, but without knowing the specifics, we can't answer this question easily. You can pay for support and reach us if you are unable to figure this out.

 ## How do I rotate offers or split test LPs?

Please refer to our video tutorial section found here: [Video Tutorials](01-video-tutorials.md)

 ## I have multiple offers, can Prosper track this?

Yes. With our Advanced LP setup. Please refer to our tutorials.

 ## Where do I go to report bugs

Please contact us through the live chat to submit any bug reports. It is greatly appreciated.

 ## My conversions are not showing up, what do I do?

Without knowing what you did or how you set up your campaign, we can not answer this question easily. You can review over our tutorial videos to see if you set everything up correctly or sign up for a support plan and contact us for further assistance.

 ## Does Prosper202 offer cloaking?

At the time of this writing, we do not. 

 ## Does your analytics software work with email marketing or actual mobile apps?

We've had users use our software for email marketing, and while our software works with promoting mobile install offers, it does not yet support event tracking inside of mobile apps. Please note that Prosper202 was not designed for mobile app install tracking.

 ## Can Prosper202 filter out IP ranges?

Not at this time. You can add individual IP ranges or select individual targeting parameters but we currently don't support ranges.

 ## What's the difference between Clicks and CTR?

Clicks are tracked when someone clicks on your ad. CTR is tracked when someone clicks from your LP to the offer.

 ## Does Prosper202 offer URL shortening

We do not.

 ## I am new to all of this, will you train me?

If you are one of our paid support subscribers, we will help you learn how to use our software. If you want us to train you on how to do affiliate marketing, we have a separate course coming out soon you can pay for that will address that. Please contact us for any updates.

 ## Can I reset test clicks or block my IP from testing?

If you know how to do this manually through your DB, you can do it but the option is not built into Prosper202 yet.

 ## Can we modify Prosper and release software using your code?

Please contact us for a licensing deal.