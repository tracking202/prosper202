# Check your whole setup

`p202 setup audit` looks over everything a visitor passes through, from the link in your ad to the
postback that records the sale, and lists what is wrong with the command that shows or fixes it.
Run it before you put money into a campaign, and after you move or change a setup.

```bash
p202 setup audit
p202 setup audit --json
```

It changes nothing in your setup, opens no offer and records no click. It is in the Go command line and
part of the free version, and works with Prosper202 1.9.81 or later.

## What it looks at

| Check | What it finds |
|-------|---------------|
| `traffic` | Nothing by itself: the last 7 days' clicks, which decide what is listed first |
| `links` | A tracking link your install would refuse, or an ad platform would break: a deleted campaign, landing page or redirector, a link without https |
| `tokens` | A traffic source account whose links pass nothing from the ad platform, so a click doesn't say which ad, keyword or placement it came from |
| `redirectors` | A redirector with no default, whose visitors are dropped when no rule matches; a rule with nowhere to send its visitors; a rule that is never reached |
| `landing_pages` | A page without its tracking code, or with another page's |
| `offers` | A campaign with no offer URL, or whose offer URL doesn't send the click id (`[[subid]]`), so a postback can't say which click converted |
| `offer_hosts` | An offer whose site doesn't answer: the name is gone, the connection is refused, the certificate has expired |
| `tracking` | What `p202 setup health` warns of: a cron job that stopped, a refused postback, a tracking domain without https |

`break` means visitors, clicks or sales are lost. `warn` means something isn't passed on, or isn't proven.
Breaks come first, and among equals the one with the most clicks in the last 7 days.

## Where it holds back

- A landing page that recorded a click in the last 7 days is proof that its code works, so it isn't
  fetched. The server fetches up to 10 of the others, the newest first, because it allows a key 10 a
  minute. The rest are named, with the command to check each.
- A campaign that had a sale in the last 7 days isn't reported for its missing click id: its sales reach
  Prosper202 some other way, such as a pixel.
- Offer hosts are reached from the computer the command runs on. When none answers, the trouble may be that
  computer's own connection, so the audit says that instead of calling every offer dead.
- The site is only connected to. A page that answers with an error is found by the
  [link checks](money-loss-alerts.md) that run every hour, for the links your visitors are sent to.

## Reading the answer

With `--json`, `data` lists the problems, `counts` how many break and warn, and `checks` what became of
each check: `checked`, `partial` (some of it wasn't looked at), `unread` (it couldn't be read) or
`skipped`, with the reason. **No problems means nothing is wrong only when `complete` is true.**

Finding problems is not a failure: the command exits 0. It exits 5 when a check could not be read.
`--skip-hosts` and `--skip-pages` leave out the two checks that reach other sites, and `--timeout` sets how
long an offer's host may take (5 seconds).

To follow one click and one sale through the install instead, run `p202 setup check`.
