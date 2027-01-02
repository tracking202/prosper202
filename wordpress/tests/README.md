# Tests

`run-unit.sh` and `run-integration.sh` say in their first lines how they are run, and so does each script in `e2e/`. `bed/` makes
the stores they need. What a case is for stands in the case.

## Consent banners

`node e2e/capture-banners.js STORE PORT` puts each banner plugin of WordPress.org with 10,000 stores or more into a store, alone
and without the WP Consent API plugin, and sends four shoppers from an ad to it. Run in January 2027 with Chromium. Each needs
nothing from outside: the browser is cut off.

They were found through the directory's own search: 32 tags (`gdpr`, `rgpd`, `dsgvo`, `lgpd`, `ccpa`, `cookie`, `consent`,
`cookie-banner` ...) and 48 words in English, Spanish, Italian, German, French, Portuguese, Dutch and Polish, all pages of
each. That gave 3,886 plugins, 603 of them in 10,000 stores or more. Since a banner may also be one part of a plugin that says
so only further down, the descriptions of the 2,090 that the directory's list of popular plugins has with 10,000 stores or
more were searched for one too. Everything that is a banner, or has one, is below. Two are not run: Shareaholic's comes from
its maker's server, and NotificationX has one in its paid version only.

| Plugin | Version | Stores | The banner | Read by | Says nothing | Accepts | Refuses | Takes a yes back |
|---|---|---|---|---|---|---|---|---|
| Complianz (`complianz-gdpr`) | 7.5.10 | 1 million | asks first | its cookie | waits | recorded | not recorded | deleted |
| Complianz (`complianz-gdpr`) | 7.5.10 | 1 million | allows until refused | its cookie | recorded | recorded | deleted | deleted |
| CookieYes (`cookie-law-info`) | 3.6.1 | 1 million | asks first | its cookie and its script | waits | recorded | not recorded | deleted |
| CookieYes (`cookie-law-info`) | 3.6.1 | 1 million | allows until refused | its cookie and its script | recorded | - | deleted | - |
| Cookie Notice (`cookie-notice`) | 3.1.29 | 800,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| CookieAdmin (`cookieadmin`) | 1.2.8 | 400,000 | asks first | its cookie | waits | recorded | not recorded | - |
| GDPR Cookie Compliance (`gdpr-cookie-compliance`) | 5.3.3 | 300,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Blocksy (`blocksy-companion`, with its theme) | 2.1.67 | 300,000 | asks first | its cookie | waits | recorded | not recorded | - |
| SEOPress (`wp-seopress`) | 10.5.2 | 300,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| WPConsent (`wpconsent-cookies-banner-privacy-suite`) | 1.2.3 | 200,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| WPConsent (`wpconsent-cookies-banner-privacy-suite`) | 1.2.3 | 200,000 | allows until refused | its cookie | recorded | recorded | deleted | deleted |
| Real Cookie Banner (`real-cookie-banner`) | 5.5.4 | 100,000 | asks first | its script | waits | recorded | not recorded | deleted |
| Real Cookie Banner, set up in Danish (the same plugin) | 5.5.4 | 100,000 | asks first | its script | waits | recorded | not recorded | deleted |
| Real Cookie Banner, Prosper202 as a service (the same plugin) | 5.5.4 | 100,000 | asks first | its script | waits | recorded | not recorded | deleted |
| Real Cookie Banner, nothing for ads in it (the same plugin) | 5.5.4 | 100,000 | asks first | its script | waits | never recorded | not recorded | - |
| SureCookie (`surecookie`) | 1.10.0 | 90,000 | asks first | its cookie and its script | waits | recorded | not recorded | deleted |
| SureCookie (`surecookie`) | 1.10.0 | 90,000 | allows until refused | its cookie and its script | recorded | - | deleted | - |
| SlimStat (`wp-slimstat`) | 6.1.5 | 60,000 | asks first | its cookie | waits | recorded | not recorded | - |
| SlimStat, set to follow the WP Consent API, which is not there (the same plugin) | 6.1.5 | 60,000 | asks first | its cookie | waits | recorded | not recorded | - |
| Adapta RGPD (`adapta-rgpd`) | 1.3.9 | 40,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Cookie Consent (`beautiful-and-responsive-cookie-consent`) | 4.11.0 | 40,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Cookie Consent (`beautiful-and-responsive-cookie-consent`) | 4.11.0 | 40,000 | allows until refused | its cookie | recorded | recorded | deleted | deleted |
| Cookie Consent, by purpose (the same plugin) | 4.11.0 | 40,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Asesor de Cookies (`asesor-cookies-para-la-ley-en-espana`) | 1.0.51 | 20,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Pressidium (`pressidium-cookie-consent`) | 1.9.2 | 10,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| Cookies and Content Security Policy (`cookies-and-content-security-policy`) | 2.42 | 10,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| King Addons (`king-addons`, with Elementor) | 51.1.91 | 10,000 | asks first | its cookie | waits | recorded | not recorded | - |
| GDPR Framework (`gdpr-framework`) | 2.5.4 | 10,000 | asks first | not read | waits | never recorded | not recorded | - |
| GDPR (`gdpr`) | 2.1.2 | 10,000 | asks first | not read | waits | never recorded | - | - |
| WP DSGVO Tools (`shapepress-dsgvo`) | 3.1.40 | 10,000 | asks first | not read | waits | never recorded | - | - |
| Jetpack (`jetpack`), its cookie widget | 16.5.3 | 3 million | only informs | - | recorded | recorded | - | - |
| Orbit Fox (`themeisle-companion`) | 3.0.16 | 100,000 | only informs | - | recorded | recorded | - | - |
| Infinity23 (`tag-manager-header-body-footer`) | 4.1.2 | 20,000 | only informs | - | recorded | recorded | - | - |
| Branda (`branda-white-labeling`) | 3.4.34 | 10,000 | only informs | - | recorded | recorded | - | - |
| Cookie Bar (`cookie-bar`) | 2.3 | 10,000 | only informs | - | recorded | recorded | - | - |
| WF Cookie Consent (`wf-cookie-consent`) | 1.3 | 10,000 | only informs | - | recorded | recorded | - | - |
| WP Cookie Consent (`gdpr-cookie-consent`) | 4.5.4 | 9,000 | asks first | its cookie | waits | recorded | not recorded | deleted |
| EU Cookies Bar (`eu-cookies-bar`) | 1.0.24 | 8,000 | asks first | its cookie | waits | recorded | not recorded | - |

"waits": no row in the store, no cookie, and an order would get no ad. "recorded": one row. "deleted": the row and our cookies
are gone. "-": it has no such button, or none without paying. Where Real Cookie Banner has no service for ads, a yes to all
the others is none to ads, and "Is it working?" tells the owner what to add. Cookie Notice and CookieAdmin can also allow
until somebody refuses, but only with an account or in the paid version: not run.

**Off in its own settings.** With the plugin on and its banner switched off, nobody is asked, and a click is recorded as if the
plugin were not there. Tried with the real plugin and its own switch: WPConsent, Real Cookie Banner, Cookie Consent, WP Cookie
Consent, Cookies and Content Security Policy, Adapta RGPD, EU Cookies Bar, SEOPress, SlimStat, King Addons, GDPR Framework, GDPR,
WP DSGVO Tools, TermsFeed, tarteaucitron and LegalBlink. A stand-in's setting may have a name that the real one has not.

**Not read.** These three keep an answer where nobody but they can tell what it was. The Framework's cookie is the same after
Accept and after Decline. So no click is ever recorded, which is the safe side, and "Is it working?" tells the owner: "Prosper202
cannot read ...", and to use another banner or, where the law allows it, not to wait.

These need an account or their maker's server, so only the first shopper was run, with a made-up id. How an answer of theirs
is read comes from their code and from samples of their cookies (`unit/capture-cookies.json`). No answer of theirs was ever
seen here.

| Plugin | Version | Stores | Read by | Says nothing |
|---|---|---|---|---|
| iubenda (`iubenda-cookie-law-solution`) | 3.13.8 | 200,000 | its cookie | waits |
| Cookiebot (`cookiebot`) | 4.8.2 | 100,000 | its cookie | waits |
| Termly (`uk-cookie-consent`) | 3.3.1 | 70,000 | its script | waits |
| TermsFeed (`auto-terms-of-service-and-privacy-policy`) | 3.0.8 | 70,000 | not read | waits |
| Cookiez (`cookiez`) | 0.0.13 | 60,000 | its cookie | waits |
| CookieScript (`cookie-script-com`) | 1.4.4 | 10,000 | its cookie | waits |
| tarteaucitron (`tarteaucitronjs`) | 1.39.0 | 10,000 | not read | waits |
| LegalBlink (`legalblink-for-aruba`) | 1.1.8 | 10,000 | not read | waits |
