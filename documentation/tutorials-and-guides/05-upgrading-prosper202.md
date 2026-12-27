# Upgrading Prosper202

## Upgrading Prosper202

Upgrading your Prosper202 software is extremely easy, but **back up your database and your 202-config.php file first, every time.** An upgrade changes the database in place and there is no downgrade: restoring the database backup taken before the upgrade is the only way back. Putting the old files back is not a rollback — from 1.9.76, the previous version's code can no longer record conversions against an upgraded database.

After restoring a database, restart memcached (or flush it) before taking traffic. Tracking links cache the ids of the rows they look up for 30 days, and a row the backup does not hold may be named by a cached id that the restored database gives to another value.

Take a full `mysqldump` of the Prosper202 database (or your host's database snapshot) after the site stops taking traffic and before you start. The upgrade page and the **1-Click Upgrade** page (from the new-version notice under the header) both say so above their button.

**READ**: Version 1.8.x and higher uses a different 202-config.php file.

Simply follow the instructions, please follow them exactly.

## Upgrading to 1.9.78

The upgrade takes a 1.9.55 (or older) database to 1.9.78 in one pass. The full list of changes is in [`changelogs.txt`](../../changelogs.txt).

- **Chat history.** From 1.9.77, chat with the Tracking202 team is held by the chat service, and the upgrade removes the old chat's two local tables (`202_messaging_conversations`, `202_messaging_messages`). This is one of the changes only your backup can undo.
- **Click data deletion.** From 1.9.77, "Delete click data older than … days" in **Account › Settings** deletes what it says, starting with the first cron run after the upgrade; before, it deleted almost nothing. If you want to keep older clicks, set it to 0 (keep every click) or a larger number before you upgrade.
- **Database version.** Prosper202 needs MySQL 8.0 or newer, or MariaDB 10.6 or newer. The upgrade page checks before changing anything and refuses an older server. A 1-Click Upgrade from 1.9.55 replaces the files and then sends you to that page for the database step, so the same check applies; still check the version first, because the files will already have been replaced when it refuses.
- **Large installs.** The upgrade page answers only when the upgrade has finished; at a million conversions that is one to two minutes, which can outlast your proxy's or host's time limit and show a timeout error. The upgrade keeps running on the server regardless: wait a few minutes and reload the page. If it is still running the page says "An upgrade is already running" and changes nothing; once it has finished it sends you to sign in. There is nothing to redo.
- **Cron.** The attribution worker runs from the minutely cron (`202-cronjobs/index.php`), or on its own as `202-cronjobs/attribution-worker.php`. After the upgrade it brings your existing conversions into multi-touch attribution and builds the report rollup (about 20 minutes of worker time per million conversions); reports compute in full meanwhile and say how far it has got. Check that the minutely cron runs — `p202 attribution queue` should not keep growing — as described in [14-Multi-touch attribution](./14-advanced-attribution-engine.md). A cron job run against a database that still needs the upgrade now exits with "the database needs an upgrade" instead of succeeding silently.
- **Re-clicked clicks.** From 1.9.79 a click a visitor comes back to through a redirector link (`?lpr=`) counts once in every report, under its latest visit, with the traffic source and cost of its first visit; it used to count at each visit ([Reports](../api/11-reports.md#a-click-a-redirector-link-re-clicked)). The clicks re-clicked before the upgrade are brought to that rule by the minutely cron job, not by the upgrade: the upgrade notes the newest click, and each cron run then spends about 10 seconds walking the clicks up to it (at least one click per run), reading 5,000 click ids at a time, so a large install takes many runs. Until the walk reaches a click, the reports count it at each of its visits, as 1.9.78 did, each under the traffic source and cost that visit was recorded with. `p202 system dataengine` (`GET /api/v3/system/dataengine`, its `reclick_backfill`) shows how far it has got, and answers `null` there once it is done. A click it cannot bring over is written to the server's error log (`p202 re-click backfill: click …`) and the next run starts with it, and `reclick_backfill` names it (`stalled_at_click_id`, with `failed_runs` and `failing_since`) until a run gets past it, or until it has failed with an error of its own (not a lock, a timeout, a lost connection, a permission or table the install lacks, or another error not tied to the click's own data, which hold the walk at the click until they clear) in 10 runs over an hour from the first of them and is stepped over (`skipped_clicks`, `last_skipped_click_id`), so it counts at each visit and holds back no other click; a click whose visits belong to more than one account is left as it is and logged.
- **Repeat visits' outcomes.** From 1.9.82 reports of real clicks (`show=real`, and Show: real on the pages) count a conversion or goal outcome recorded on a click filtered as a repeat visit on the visitor's real click, instead of leaving it out ([Reports](../api/11-reports.md#common-query-parameters)). A repeat visit that a postback converted used to count as one more real click; it no longer does, so real clicks can go down a little. The minutely cron job works out the ones recorded before the upgrade, back to 1.9.79, which first recorded why a click is filtered; `p202 system dataengine` shows how far it has got (`repeat_visit_backfill`), and `null` once it is done. Outcomes on clicks filtered before 1.9.79 stay where they are.
- **LTV subscriptions.** From 1.9.79 the cron job's hourly run marks a subscription that stopped renewing `past_due` once its period and grace days are over, and `canceled` 30 days later; before, no default install ran this (it was `202-cronjobs/ltv_maintenance.php`, scheduled by nothing), so such a subscription stayed `active` and counted in MRR. The first runs after the upgrade move every subscription that lapsed while nothing did, oldest first, for up to 20 seconds an hour: MRR (`p202 ltv mrr`, LTV › Subscriptions) drops by the subscriptions nobody renewed, and one that lapsed long ago is canceled as of the day the rule would have canceled it, so this quarter's churn counts only the ones that fell in it. Webhooks subscribed to `subscription.changed` hear of the changes that took effect in the last 7 days, not of the older ones. See [When a subscription stops renewing](../api/20-ltv.md#when-a-subscription-stops-renewing).
- **LTV trials and pauses.** From 1.9.81 the same hourly run lapses a `trialing` subscription whose `current_period_end` and grace days are over with no renewal, and a `paused` one past its `current_period_end` (the date its pause ends) the same way: `past_due`, then `canceled` 30 days later; before, both stayed `trialing` or `paused` for good. The first runs after the upgrade move the ones that ended while nothing did, oldest first, as the 1.9.79 upgrade did for active subscriptions: one that ended long ago is canceled as of the day the rule would have canceled it, so it counts in this quarter's churn only if that date falls in its 90 days, and `subscription.changed` announces only the changes that took effect in the last 7 days. `p202 ltv mrr` counts them under `past_due` or `canceled` instead of `trialing` or `paused`; MRR does not change, since it never counted them. If your billing system pauses without an end date, send the date it shows as `current_period_end` and send it again as it moves, or the pause lapses. See [When a subscription stops renewing](../api/20-ltv.md#when-a-subscription-stops-renewing).
- **Tracking202's addresses.** From 1.9.83 your install reaches Tracking202 at prosper202.com names: my.prosper202.com for the licence check, updates and feeds, and mcp.prosper202.com for a hosted AI app's watchers. If your server's firewall or proxy lets out only the hosts you list, add both before you upgrade; without my.prosper202.com the licence check gets no answer. Keep my.tracking202.com on the list, since an update may still be downloaded from it. The old addresses go on working, for older installs and for AI apps connected to mcp.tracking202.com, so nothing has to be connected again.
- **The offer on Home and the logo.** From 1.9.84 no page behind the sign-in makes your browser load anything from Tracking202's ads server. The logo comes with Prosper202, and your server asks ads.prosper202.com for the offers, at most once a day. If your firewall does not let that out, nothing breaks: Home shows no offer. To stop the request, choose **Hide All Ads** under Personal Settings › Ad settings; it is made only for accounts that show offers. **Account › Settings › What Prosper202 sends** lists everything else your server and browser reach, such as the chart library.
- **Replace the files and upgrade together.** Between replacing the files and running the upgrade, the report rollup of every click and conversion fails, because the upgrade creates a table the rollup reads. Each such click's hour is queued, and the cron job rolls it up once the upgrade has run, so run the upgrade straight after replacing the files.
- **Permissions.** The upgrade adds `view_attribution_reports` and `manage_attribution_models`; review role assignments under **User Management** in the account menu. The Mobile Apps pages use the same two permissions.
- **Mobile202.** The separate 202-Mobile pages are retired; their addresses redirect to the responsive pages.
- **Custom deployments.** If you install from source rather than the release zip, run `composer install --no-dev` after replacing the files.

## How-to Upgrade Video

**Video:** [Upgrading Your Prosper202 Installation To Version 1.8.3](https://www.youtube.com/watch?v=lc16taRyV3I&feature=youtu.be)

## Upgrade Instructions

1. Begin by downloading the latest version (the `prosper202-<version>.zip` release asset, not GitHub's "Source code" archive)
2. Back up the database: a full `mysqldump` or your host's snapshot, taken after the site stops taking traffic. This is the only way back if anything goes wrong
3. Backup the 202-config.php file
4. Delete all the previous files on the domain (this is extremely important as the old files may have vulnerabilities)
5. Upload all of the new files (you should be uploading to an EMPTY directory after the previous delete)
6. Copy the database setting from your old 202-config.php into 202-config-sample.php file
7. Rename the 202-config-sample.php file as 202-config.php
8. Navigate to your Prosper202 url and follow the prompts.
9. You should now be done.

And that's it! Prosper202 should now be upgraded.

Please note newer versions now come with an auto-upgrade feature.

The **1-Click Upgrade** installs only a release signed by Tracking202. It downloads the release over HTTPS from my.prosper202.com, checks its signature before writing any file, and refuses a download whose signature is missing or does not match, or a release that is not newer than your install, with the reason on the page; nothing on your install changes then. It needs PHP's sodium extension, which most hosts include (the Requirements page shows whether yours has it). When it refuses, download the release and follow the steps above.

From 1.9.82 it replaces no file until every file of the release has a place PHP may write to and there is room for all of them. When one has not, the page names it, your install stays as it was, and the database step does not run: ask your host to let the web server's user write to the install's files (or free some disk space), then run it again. If a write still fails after that, the upgrade stops at that file and the page says how many were replaced before it; the database is not upgraded, and running the upgrade again replaces every file.

## Additional Support

If you require additional assistance, you will need to be on a paid support plan. Please check out our support plans here:
**http://join.tracking202.com**
