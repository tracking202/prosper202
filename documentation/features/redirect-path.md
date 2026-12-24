# The redirect path

A visitor who follows a tracking link waits for Prosper202 before the offer
opens. Everything that request runs is time the visitor waits, and anything
in it that fails can lose the visitor. So what may run there is a rule, held
by a test.

## The rule

Code that a file of `tracking202/redirect/` can reach:

1. **Runs no third-party code.** No plugin, hook, partner SDK or callback
   somebody registers.
2. **Waits for no other server.** No webhook, postback, API call, DNS lookup
   or mail.
3. **Makes no unbounded read.** Each query asks for one record by its key,
   one click's rows, or has a `LIMIT`, and an index serves it.

It holds for the whole request, the part after the redirect is sent
included: without FastCGI the visitor is still waiting for it, and with it a
PHP worker is.

## What to do instead

An extension reaches the redirect path in one of two ways, and neither runs
its code there:

- **Publish configuration.** Write what the redirect should do as rows the
  path already reads: campaigns, redirector rules, landing pages, traffic
  source variables, click filters. Prosper202's own code evaluates them.
- **Consume events afterwards.** The path records the click; read it later,
  from a cron job (`202-cronjobs/`) or the API. Customer and revenue events
  have [webhooks](../api/20-ltv.md#webhooks), which cron sends.

Running an extension's code inside a redirect, sandboxed and with a time
budget, is not supported.

## How it is held

`tests/Click/RedirectPathTest.php` runs in CI. It starts from every file in
`tracking202/redirect/`, follows what they include and call through the
source, and fails on anything new that calls out, calls a function it is
handed, uses a class or function that is neither Prosper202's nor PHP's, or
reads without a bound. The failure names the line and how the path reaches
it. The test's header says what it cannot see: it reads code and does not
measure time, so a query's plan is still yours to check on a large table.

## What still breaks the rule

These were on the path when the rule was written down. The test counts them,
and the list may only shrink.

- **The fraud score rule waits for another server.** A redirector rule on
  the visitor's fraud score asks IPQualityScore while the visitor waits, for
  up to three seconds, plus the DNS lookup before it
  (`FixedHostRoute::exec()`: `exec`, `systemResolve`, `askUdp`, `askTcp`).
  Only redirectors with such a rule, on an account with an IPQualityScore
  key, pay it.
- **Two libraries run on it.** The user agent parser (`ua-parser/uap-php`:
  `parseUserAgentInfo`, `deviceFamily`, `rtr.php`, `offrtr.php`) and the
  GeoIP reader (`geoip2/geoip2`: `getGeoData`, `getIspData`, `mayBe`). Both
  ship with Prosper202 and read only local files.
- **Some lookups have no index.** A redirector's rules, their criteria and
  their redirects are found by columns with no index (`activeRules`,
  `rtr.php`, `offrtr.php`), and so are the names of browsers, platforms,
  devices, countries, regions and providers (`findOrCreateBrowser`,
  `findOrCreatePlatform`, `findOrCreateDevice`, `findOrCreateCountry`,
  `findOrCreateRegion`, `findOrCreateIsp`). Each reads its whole table when
  memcache does not have the answer; `offrtr.php` reads the redirects of the
  rule that matched on every request.
- **The same-address guess reads the address's whole history.** `off.php`,
  for a request that names no click, and `rtr.php`, for a re-click link
  (`lpr`), look for the address's last click (`find` in
  `LastClickFromAddress`). The read goes by the address, so one
  shared by many visitors, or masked by the privacy setting, costs a read of
  every click it made. A click found is then checked against the refusals
  made from that address (`standsAtAddress` in `ConsentRefusal`), which reads
  the same clicks again.
- **One sum over a week.** A landing page with the Facebook Pixel
  Assistant's dynamic value sums its traffic source's last seven days
  (`dynamicEpv`), once an hour where memcache runs and on every such pageview
  where it does not.
  When the account's conversions hold another currency (or some hold none
  recorded), or the account's own currency changed within those seven days, the
  same work also reads which of the week's income is in another currency
  (`forReport` and `keys` in `ClickCurrencies`, `among` in `CarriedValues`),
  since the value is one amount in one currency. It runs as often as the sum. An account with one currency
  does not pay it. Measured on an account with 500,000 clicks in 28 days,
  125,000 of them in the week, a fifth of its sales in the other currency (the
  median of 15 runs on a busy machine):

  | The account | Rows read | MySQL 8.0 | MariaDB 10.11 |
  | --- | --- | --- | --- |
  | One currency | 250,000 | 0.1 s | 0.8 s |
  | Two currencies | 430,000 to 485,000 | 0.3 to 0.5 s | 0.5 to 1.5 s |
  | Two, and its own changed three days ago | 990,000 to 1,090,000 | 1.0 s | 1.4 s |
