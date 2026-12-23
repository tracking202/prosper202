# Cookie declaration template

The cookies Prosper202 sets for your visitors, written so you can copy them
into your consent banner or cookie policy. It covers a click through a
tracking link and a visit to a tracked landing page. Fill in what is in
square brackets and delete the rows you do not use.

**This is not legal advice.** It says what the software does; what your
declaration must say is for your own counsel.

## Who is the first party

A cookie belongs to the site that sets it.

- **Your tracking domain is part of your own site** (`track.example.com` for
  `www.example.com`): declare its cookies as first party.
- **It is another domain**: on your pages they are third-party cookies, set by
  `[tracking domain]`, which you or your agency run. Browsers block many of
  them.
- **Tracking runs on a path of the brand's own domain** (path mode, where your
  version has it): the cookies are the brand's own, first party. The brand
  then decides why its visitors are tracked, so it is the controller, and
  whoever runs Prosper202 for it is its processor. The brand's cookie policy
  and privacy policy are the ones to update.

Prosper202 sets no cookie for Tracking202. A platform's pixel you switch on
sets the platform's own cookies, which its documentation lists.

## The declaration

| Name | Set by | Purpose | Duration | Category |
|---|---|---|---|---|
| `p202vid` | [tracking domain] | A random number that recognises a browser that comes back, so its visits count as one visitor's | [90] days from the last visit | Marketing |
| `tracking202subid`, `tracking202subid-legacy` | [tracking domain] | The number of the visit, so a sale is credited to the advertisement that led to it | 30 days | Marketing |
| `tracking202subid_a_[campaign id]`, `tracking202subid_a_[campaign id]-legacy` | [tracking domain] | The same, for one campaign | 30 days | Marketing |
| `tracking202itok`, `tracking202itok_a_[campaign id]` | [tracking domain] | Proof that this browser made the visit, so an app install is credited to it | 30 days | Marketing |
| `tracking202pci`, `tracking202pci-legacy` | [tracking domain] | The number of the visit, so a link on the page leads to the right offer | Until the browser closes | Marketing |
| `tracking202outbound`, `tracking202outbound-legacy` | [tracking domain] | The offer the page's link leads to | Until the browser closes | Marketing |
| `p202optout` | [tracking domain] | Remembers that the visitor opted out. Holds no number | 395 days | Necessary |
| `tracking202subid`, `tracking202pci`, `tracking202outbound`, `tracking202ctx` | [landing page's site] | The same as above, on the page's own site; `tracking202ctx` also holds the visit's campaign, keyword and country, for the landing page optimizer | Until the browser closes | Marketing |
| `tracking202p13n`, `tracking202p13nh` | [landing page's site] | A random token that lets the page greet a customer you know. Only with personalization on | 30 days | Functional |
| `_t202SubidOrig` | [landing page's site] | The number of the visitor's first visit. Only where the page uses it | [7] days | Marketing |

Laws on cookies usually cover a page's local storage too:

| Name | Kept on | Purpose | Duration | Category |
|---|---|---|---|---|
| `p202lpid` | [landing page's site] | A random number that recognises a visitor who comes back to your site | Until the visitor clears it | Marketing |
| `p202_consent`, `p202_consent_at` | [landing page's site] | The visitor's answer to the consent question | A yes for 395 days, a refusal until they change it | Necessary |
| `p202variant_[page id]` | [landing page's site] | Which version of a page the visitor saw. Only with a split test | Until the visitor clears it | Functional |

`p202vid` lasts 90 days from the last visit unless you set another lifetime,
1 to 395 days, under Personal Settings, Visitor consent, Advanced, or with
`p202 user prefs update <user_id> --user-pref-visitor-cookie-days <days>`.
Declare the one you set. Your privacy
switches hold back every marketing row until the visitor agrees, or for good;
[Visitor consent](consent.md) says how.

## Pseudonymous, not anonymous

Say this plainly, and do not call these numbers anonymous:

> The numbers in these cookies do not contain your name. They do single out
> your browser and link your visits to each other, and to a purchase you made
> on it. They are pseudonymous personal data, and you can ask for a copy of
> what we hold under them or for its deletion at [privacy page].

The same holds for what the install keeps. The links between a visitor's
clicks (the [identity graph](visitor-identity.md)) hold a keyed hash of each
number, not the number, and whoever has the install's key can still match a
browser to it. Each account's key is replaced every 400 days.

`[privacy page]` is `https://[tracking domain]/tracking202/static/privacy.php`:
it shows the visitor their number, gives them a copy, and opts them out
([the visitors' page](../api/34-privacy.md#the-visitors-page)).

## Where the raw numbers can appear

`p202vid` is sent only as a cookie. Prosper202 writes the number itself to no
table, error log, web address, report or export; it stores the keyed hash.
Two answers hold it, both to the person it belongs to or for them: the
visitors' page and the copy downloaded there. A web server's usual access log
leaves cookies out: if you added cookies to yours (`%{Cookie}i` in Apache,
`$http_cookie` or `$cookie_p202vid` in nginx), take them out.

`p202lpid` is different. Your landing page puts it in the address of its
requests and of links into your tracker, so your web server's access log holds
it, as it holds the click's own values. Keep that log no longer than you need.
