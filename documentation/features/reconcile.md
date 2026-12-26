# Reconcile payouts and ad spend

`p202 reconcile` puts three records of the same traffic side by side:

- the **conversion report your network exports**: what it says it owes you,
- the **daily spend report your ad platform exports**: what it billed you,
- what **Prosper202 recorded**: your conversions, clicks and spend.

It lists where they disagree and names the rows each difference comes from. It reads the two files and
your install, and changes nothing. It is in the Go command line, needs Prosper202 1.9.84 or later, and is
part of the free version.

```bash
p202 reconcile --payouts network-november.csv
p202 reconcile --payouts network-november.csv --spend ads-november.csv --packet november-dispute
```

A difference is where to look, not who is right. Your records show what you tracked. What is owed is
settled on the network's or the platform's side.

## Before you run it

- Export the **whole period** from the network. A sale the file leaves out reads as not paid.
- Export **with the SubID and the transaction id** if the network has both. One of the two is needed.
- Export daily rows from the ad platform, with the ad's id if you can.

Both files are CSV with a header row, or a JSON array of objects. Columns are found by their usual names.
When one is not found, or two could be it, the command says which headers the file has and which flag
names the right one (`--subid-column`, `--payout-column`, `--txid-column`, `--time-column`,
`--currency-column`, `--status-column`; for the spend file `--spend-ad-column`, `--spend-campaign-column`,
`--spend-date-column`, `--spend-column`, `--spend-currency-column`).

Dates are read as unix seconds or `2026-11-10[ 14:05]`. For another layout pass `--time-format` or
`--spend-date-format`, such as `'01/02/2006'`. Times are read in your account's time zone unless
`--timezone` says which one the network writes. When most of the file's times are off from yours by the
same number of hours, the command says so.

## How payouts are matched

A line of the file is matched to a conversion by, in this order:

1. its transaction id on the click its SubID names,
2. its transaction id alone,
3. its click, when one side has no transaction id: the same amount first, then the nearest time,
4. its click, when the click has one sale left on each side.

A line nothing in the period matches is looked up by its click, so a sale recorded later, or deleted, is
still found. Lines with one transaction id are one sale: a negative line takes it back.

| Rule | What it means | Who can settle it |
|------|---------------|-------------------|
| `not_paid` | You recorded the sale and the file does not have it | network |
| `amount_differs` | Both have the sale, at different amounts | network |
| `reversed_by_network` | The network reversed or refused a sale you still count | network |
| `duplicate_in_file` | The file lists one sale more than once | network |
| `click_unknown` | The file names a click your account does not have | network |
| `click_differs` | The transaction id is on another click in Prosper202 | network |
| `currency_differs` | The amounts are in different currencies, so they were not compared | network |
| `not_recorded` | The network reports a sale Prosper202 never recorded: check the postback | you |
| `not_counted` | Prosper202 holds the sale and does not count it: a later conversion of the click replaced it, or it is recorded as not paid | you |
| `deleted_here` | The sale was deleted in Prosper202 | you |
| `reversed_here` | The sale is reversed in Prosper202 and the network still pays it | you |
| `unreadable_row` | The line could not be read; the explanation says why | you |

`--all` also lists what agrees (`matched`, `nothing_owed`), what the network calls `pending`, and
`window_edge`: a sale you recorded within an hour of the period's start or end, which the network may put
in the next file.

**Which sales should be in the file.** `not_paid` looks only at the sales of one category, the network's.
When every matched sale is in one category, that is the one. Otherwise name it with `--aff-network-id`;
until you do, sales the file leaves out are not looked for, and the command says so. Values that came from
an upload are not looked for either: they carry the time of the upload.

**Status words.** Words such as `approved`, `pending` and `rejected` are known. A word that is not is
refused rather than guessed at. Say what it means with `--status-as 'scrubbed=unpaid'`. A line with no status, in a
file whose other lines have one, is an `unreadable_row`.

**Currencies.** When a postback stated an amount in another currency, the file is compared with that
amount. Differences up to `--tolerance` (0.01) count as equal.

## How spend is compared

By default the bill is compared with the spend ledger (`p202 spend list`), per ad and day, or per campaign
and day when the file has no ad id, or per day when it has neither.

If the ledger has nothing from that platform, compare the bill with what your clicks cost:

```bash
p202 reconcile --spend google.csv --ppc-account-id 4 --spend-column 'Cost (USD)'
```

| Rule | What it means | Who can settle it |
|------|---------------|-------------------|
| `spend_differs` | The platform billed another amount than Prosper202 holds | platform |
| `spend_not_billed` | Prosper202 holds spend the file does not have | platform |
| `spend_currency_differs` | The two are in different currencies | platform |
| `spend_not_recorded` | The platform billed spend Prosper202 does not hold | you |
| `spend_unreadable_row` | The line could not be read | you |

Ad platforms count days in the ad account's own time zone. When an ad's days differ and its total agrees,
that is not a difference (`spend_day_shift`, listed with `--all`). An id a spreadsheet rewrote as
`1.2021E+17` cannot be matched: use the platform's own export.

## The three source rows

Give both files and each payout difference also names the spend it belongs to: the lines of the platform's
bill and the spend Prosper202 holds, for the ad the click carried on the day it arrived. That needs a click
that carries its ad id (`ad_id` in the traffic source's variables).

With `--json` each finding has `payout_lines`, `conv_id` and `click_id`, and `spend_lines`, `spend_day`,
`ad_id` and `recorded_spend`. `ours` is Prosper202's figure, `theirs` the file's, and `difference` is ours
less theirs. `meta` has the period, the columns that were read, and the totals of every rule.

## The packet

`--packet <directory>` writes files only you can read:

- `network.html`: the differences the network can settle, with its line numbers, transaction ids and
  SubIDs. It says nothing of what your traffic cost.
- `platform.html`: the differences the ad platform can settle. It says nothing of your sales.
- `findings.csv`: every row with all its sources. This one is for you.

Each page also totals the rest of the comparison, the rows that go the other way included, so the
counterparty sees the whole of it. Read a page before you send it. A directory that already holds a packet
is refused, so one you sent is never written over.
