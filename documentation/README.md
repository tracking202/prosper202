# Prosper202 Documentation

## Table of Contents


### Documentation

- [Introduction](00-introduction.md)
- [Serving Prosper202 under a path of your own site](features/path-mode.md)
- [Installing from a terminal, a script or an agent](installing-from-a-terminal.md)
- [Deploying Prosper202 on Coolify](deploying-on-coolify.md)
- [Upgrading from paid Prosper202 1.9.56](upgrading/from-paid-1.9.56.md)
- [What an upgrade will change](upgrading/what-an-upgrade-changes.md) — `bin/p202-upgrade-plan`: each table, column and key an upgrade will change, how long the large ones take, what is in the way, and your own changes, which are kept

### Setting Up Prosper202 Pro

- [Installing Prosper202](setting-up-prosper202-pro/00-installation.md)
- [Step 0 - Getting Started](setting-up-prosper202-pro/01-step-0.md)
- [Step 1 - Traffic Sources](setting-up-prosper202-pro/02-step-1.md)
- [Step 2 - Campaign Categories](setting-up-prosper202-pro/03-step-2.md)
- [Step 3 - Campaigns](setting-up-prosper202-pro/04-step-3.md)
- [Step 4 - Landing Pages](setting-up-prosper202-pro/05-step-4.md)
- [Step 5 - Text Ads](setting-up-prosper202-pro/06-step-5.md)
- [Step 6 - Redirector / Split Test](setting-up-prosper202-pro/07-step-6.md)
- [Step 7 - Landing Page Codes](setting-up-prosper202-pro/08-step-7.md) ([earlier edition](setting-up-prosper202-pro/999-step-7-landing-page-codes.md))
- [Step 8 - Tracking Link](setting-up-prosper202-pro/09-step-8.md)
- [Step 9 - Conversion Tracking](setting-up-prosper202-pro/10-step-9.md)
- [Step 10 - Final Step](setting-up-prosper202-pro/11-step-10.md)
- [Reporting](setting-up-prosper202-pro/12-reporting.md)
- [Group Overview](setting-up-prosper202-pro/13-group-overview.md)
- [Transactions ID](setting-up-prosper202-pro/999-transactions-id.md)
- [Prosper202 Release Cycle](setting-up-prosper202-pro/999-prosper202-release-cycle.md)

### REST API v3

- [API Overview & Authentication](api/00-api-integrations.md)
- [Campaigns](api/02-campaigns.md)
- [Networks](api/03-affiliate-networks.md)
- [PPC Networks](api/04-ppc-networks.md)
- [PPC Accounts](api/05-ppc-accounts.md)
- [Trackers](api/06-trackers.md)
- [Landing Pages](api/07-landing-pages.md)
- [Text Ads](api/08-text-ads.md)
- [Clicks](api/09-clicks.md)
- [Conversions](api/10-conversions.md)
- [Update: past clicks' CPC, subids, revenue reports](api/26-update.md)
- [Setup: landing-page code, pixels and postbacks, traffic-source variables and pixels](api/27-setup.md)
- [Ad connections: ChatGPT Ads through its Advertiser API](api/28-ad-connections.md)
- [Spend ledger: what each ad platform billed, per ad per hour](api/29-spend-ledger.md)
- [Maxx: the landing page optimizer's sites and experiments](api/31-maxx.md)
- [Reports](api/11-reports.md)
- [Review plans: scheduled report checks with action points](api/32-review-plans.md)
- [Learning: values learned from the account's own data, and the expert defaults they replaced](api/33-learning.md)
- [Extensions: install, run and remove other publishers' services](api/34-extensions.md)
- [Agent journal: what agents proposed, changed and tried](api/37-agent-journal.md)
- [Referral: signed tokens, claims, merchants' receipts and the event ledger](api/36-referral.md)
- [Rotators](api/12-rotators.md)
- [Attribution](api/13-attribution.md)
- [LTV: customers, revenue, subscriptions, products, custom fields, companies, webhooks](api/20-ltv.md)
- [App measurement: registry and Apple postbacks (SKAdNetwork, AdAttributionKit)](api/19-app-measurement.md)
- [App SDK wire contract](api/21-app-sdk-contract.md)
- [Goals: definitions, versions, campaign payouts, evaluation](api/22-goals.md)
- [Web events: `event=` on pixels and postbacks, `POST /events`, `p202.track()`, traffic-source notification](api/23-events.md)
- [Android installs: the store link, the intake, match states, postbacks](api/24-android-installs.md)
- [Android SDK: installs, events, customer id, Play Integrity](api/25-android-sdk.md)
- [Forecast Events](api/18-forecast-events.md)
- [Users](api/14-users.md)
- [System](api/15-system.md)
- [Sync](api/16-sync.md)
- [Capabilities](api/17-capabilities.md)
- [Me: who is signed in](api/30-me.md)
- [What needs attention: alerts, postback problems and losing campaigns in one list, with dismiss](api/34-attention.md)
- [Privacy: export or delete one person's data](api/34-privacy.md)
- [Signing an app in: from a server address to an API key, with one approval in the browser](api/35-app-sign-in.md)
- [AI agent limits: spend caps, step limits, approvals, kill switch, log](api/32-agent-guard.md)
- [Edge: the clicks an edge in front of the install sends it](api/34-edge.md)
- [Audit log: who changed what, with a check that it was not altered](api/35-audit.md)
- [Legacy API (v1)](api/99-legacy-api.md)

### CLI Reference

- [Go CLI (p202)](cli/10-go-cli.md) — cross-platform binary with multi-profile, sync, and diff
- [Forecasting Guide](cli/11-forecasting.md) — how `p202 forecast` works, with worked examples: bands, ensemble, coherent metrics, seasonality, level shifts, transient masking
- [What the UI does, through the API and `p202`](cli/12-ui-parity.md) — every web page, the REST route and the `p202` command that does the same, and what still needs the browser

A legacy PHP/Symfony Console CLI also ships at `bin/p202` (run `php bin/p202 list` to see its commands): a subset of the Go CLI's, with `noun:verb` names, kept for the scripts that call it by that path. Its `--version` line and `list` say it is the legacy CLI and point back to the Go CLI reference above; it reads the Go CLI's active profile from `~/.p202/config.json`. It has no reference page of its own.

### Tutorials and Guides

- [Setup Tutorial](tutorials-and-guides/00-tutorial.md)
- [Video Tutorials](tutorials-and-guides/01-video-tutorials.md)
- [Script Tutorials](tutorials-and-guides/02-script-tutorials.md)
- [Misc Tutorials](tutorials-and-guides/03-misc-integrations.md)
- [Special Tutorials](tutorials-and-guides/04-special-tutorials.md)
- [Upgrading Prosper202](tutorials-and-guides/05-upgrading-prosper202.md)
- [Help and Support](tutorials-and-guides/06-help-and-support.md)
- [Wordpress Support](tutorials-and-guides/07-wordpress-support.md)
- [IP and ISP DB Integration](tutorials-and-guides/08-maxmind-integrations.md)
- [3rd Party Integrations](tutorials-and-guides/09-3rd-party-integrations.md)
- [Direct Network Integrations (DNI)](tutorials-and-guides/10-direct-network-integrations-dni.md)
- [Frequently Asked Questions (FAQ)](tutorials-and-guides/11-frequently-asked-questions-faq.md)
- [Older Versions](tutorials-and-guides/12-older-versions.md)
- [SubIDs](tutorials-and-guides/13-subids.md)
- [Advanced Attribution Engine](tutorials-and-guides/14-advanced-attribution-engine.md)
- [Advanced Attribution Troubleshooting](tutorials-and-guides/15-advanced-attribution-troubleshooting.md)
- [Advanced Attribution Scaling](tutorials-and-guides/16-advanced-attribution-scaling.md)
- [Building AI Agents on Prosper202](tutorials-and-guides/17-building-agents-on-prosper202.md)
- [Move from Voluum to Prosper202](tutorials-and-guides/18-migrate-from-voluum.md)
- [Move from RedTrack to Prosper202](tutorials-and-guides/19-migrate-from-redtrack.md)
- [Move from Binom to Prosper202](tutorials-and-guides/20-migrate-from-binom.md)
- [PPC Tokens](tutorials-and-guides/999-ppc-tokens.md)
- [Prosper202 Tokens](tutorials-and-guides/999-prosper202-tokens.md)
- [Dynamic CPC Bids](tutorials-and-guides/999-dynamic-cpc-bids.md)

### Features

- [Multi-touch Attribution Engine](features/advanced-attribution-engine.md)
- [The Prosper202 UI Standard](features/ui-standard.md)
- [Extensions](features/extensions.md) — other publishers' services with a narrow API key, signed events and pages in fixed places; how to install one, and how to write one
- [Integration secrets](features/integration-secrets.md) — the sealed store, the key kept outside the database (`P202_SECRETS_KEY`), rotation with an overlap, and which secrets are in it
- [Database backups](features/backups.md) — daily encrypted backups to S3-compatible storage or a directory, the backup key and where to keep it, restoring, and the backup the 1-click upgrade makes first
- [The redirect path](features/redirect-path.md) — what may run while a visitor waits for a redirect: no third-party code, no call to another server, no unbounded read; how extensions work without it
- [Visitor identity](features/visitor-identity.md) — how clicks are linked to one person, with first-party signals only
- [What to put in your privacy policy](features/privacy-policy.md) — every cookie and stored id, the IP address under each privacy setting, what each ad platform and Maxx receive, and sample wording
- [Visitor consent](features/consent.md) — asking before a visitor is linked: the built-in banner, your own consent tool (IAB TCF, Google Consent Mode, or one line of JavaScript), and the record of each choice
- [Cookie declaration template](features/cookie-declaration.md) — each visitor cookie's name, purpose, duration and party, to copy into a banner or cookie policy
- [Maxx direct-visit attribution](features/maxx-direct-attribution.md)
- [Money-loss alerts](features/money-loss-alerts.md) — Slack, Telegram, email or webhook when a steady campaign stops converting while it buys clicks, or passes a daily cost cap with no conversion
- [Weekly brief](features/weekly-brief.md) — last week in one page, sent on Mondays by email, Slack or Telegram
- [Check your whole setup](features/setup-audit.md) — one command that looks over every link, offer, redirector and landing page and lists what loses money first
- [Agent playbooks](features/agent-playbooks.md) — the skill that decides what to pause, hold or raise, and how often its answers are right
- [Reconcile payouts and ad spend](features/reconcile.md) — the network's payout report and the ad platform's bill against what Prosper202 recorded, with pages to send to each
- [PurLinks](features/purlinks.md) — landing page links straight to the offer with no tracker redirect, the click-out still recorded, and the deferred pixel
- [Dynamic content](features/dynamic-content.md) — the visit's country, keyword, `c1` and other values in your page's text and form fields, and 1.9.56's `dcs` API
- [Split tests](features/split-tests.md) — one variant per visitor on a landing page, picked by weight and recorded as the click's C4, so reports grouped by C4 compare the variants
- [A question and matching wording for AI ad visitors](features/ai-ad-visitors.md) — up to three questions a landing page asks visitors from ChatGPT and other AI ads, recorded in C1 to C4, and the page's wording by the ad's theme
- [Currencies](features/conversion-currency.md) — each conversion keeps the currency it was recorded in; postback amounts on a campaign paid in another currency are converted at a kept daily rate; what changing the account's currency does
- [Offline conversions for Google Ads and Microsoft Advertising](features/offline-conversions.md) — the import files, which conversions they send, and fetch URLs the platforms read on a schedule
- [Destinations: conversions to your ad platforms, from your server](features/destinations.md) — GA4 Measurement Protocol and Google Ads click conversions (Data Manager API or Google Ads API, and OAuth client setup), the delivery log, privacy and hashed data, test fires
- [Connections](features/connections.md) — how each integration, postback, webhook, destination, ad account and app is doing, and testing one without recording anything
- [Outbound deliveries](features/outbound-deliveries.md) — what was sent to webhooks, Slack, Telegram, traffic sources and destinations, how it is retried, and sending a failed one again
- [ChatGPT Ads: from your first ad to conversions and real cost](features/chatgpt-ads.md) — the ChatGPT Ads traffic source and tracking template, connecting the ad account, sending conversions to OpenAI, pulling what OpenAI billed into your reports, and pausing campaigns
- [Google Ads and Prosper202 in one AI app](features/google-ads-mcp.md) — connect Google's own Google Ads connector beside Prosper202's: ask with both sides' numbers, then block the searches that waste money, with your yes to each change
- [Referral tokens, claims and receipts: specification v1](features/referral-spec-v1.md) — the formats, the signing input and the test vectors, for anyone who checks a token or signs a receipt
- [Shared benchmarks](features/shared-benchmarks.md) — not available yet: how an account will compare its figures with businesses like it, and exactly what is sent
- [Measurement rewrite plan](features/measurement-rewrite-plan.md) — app measurement (iOS and Android), goals, the conversion ledger and multi-touch attribution: the design, what was built, and the release gate

### Partnering With Us

- [Prosper202 Partner Program](partnering-with-us/00-prosper202-partner-program.md)
- [Web Hosting Services](partnering-with-us/01-web-hosting-services.md)
- [DNI Networks](partnering-with-us/02-dni-networks.md)
- [What a host must pass](partnering-with-us/03-hosting-checks.md)

### Tools & Resources

- [Resources](tools--resources/00-resources.md)
- [Adaptive manual click deletion](tools--resources/adaptive-click-deletion.md)
- [Common Network SubID Parameters](tools--resources/999-common-network-subid-parameters.md)

