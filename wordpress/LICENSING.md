# Licence position

WordPress.org takes only GPL-compatible plugins. The rest of this repository is under the Business Source
License 1.1 (`/LICENSE`) until its change date, so the plugins need the owner's permission before release.

## Waiting for the owner

- **Permission to release `wordpress/prosper202-order-attribution/` and
  `wordpress/prosper202-order-attribution-pro/` under the GPL, version 2 or later.** Until then the source
  files carry `@@LICENSE@@` marks, and `build.sh` writes "Not released yet: for testing only" into the zips it
  makes. `build.sh free --licence-approved` makes the GPL one. Pro needs the same answer: it is a WordPress
  plugin that builds on the free one, so it is sold under the GPL too, as other paid plugins are.
- Who the licensor is. `/LICENSE` names it; the plugin header says `Author: Tracking202`.

## What was written new, and what was not copied

Every file in the two plugin directories was written for them. No file, function, table of data, image or
font was copied from the rest of this repository. Ideas were carried over from these places, by reading them
and writing new code for PHP 7.4:

| Idea | Where it lives in Prosper202 |
| --- | --- |
| Which URL parameters name an ad click | `202-config/Click/ClickRecord.php`, `tracking202/static/landing.js` |
| A macro an ad platform left unfilled is not a value | `202-config/Conversion/UnfilledPlaceholder.php` |
| Refunds and renewals as money on the sale they belong to | `202-config/Conversion/Ledger/`, `202-config/PaymentNotification/Shopify/` |
| Files and events that send results back to ad platforms | `202-config/Destinations/`, `202-config/OfflineConversion/` |
| Consent states | `202-config/Consent/` |

## What would need relicensing or replacing if it were ever copied

| Part | Why it cannot ship in the plugin | What the plugin does instead |
| --- | --- | --- |
| Any PHP or JavaScript of the app | Business Source License; PHP 8.3 | New code |
| MaxMind location files (about 90 MB) | Their own licence, and the directory's 10 MB limit | No location lookup; WooCommerce already has the buyer's country |
| Highcharts | A commercial licence that forbids redistribution | Charts drawn with plain HTML, CSS and SVG |
| Flag and platform icons in `202-img/` | No licence recorded | No logos: platform names in text |

## Third-party code in the plugins

None. WordPress and WooCommerce are used through their public functions.
