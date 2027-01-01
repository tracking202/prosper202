# Currencies: what each conversion is recorded in

Every conversion keeps the currency its amount is in. Prosper202 writes it
on the conversion when the conversion is recorded (from 1.9.80), so a later
change of your account's currency does not relabel what you already earned.

## What a conversion records

| The amount comes from | Recorded in |
| --- | --- |
| The campaign's payout, or the click's own value | Your account's currency. A campaign paid in another currency keeps its payout converted into yours (Setup › Campaigns). |
| A postback or pixel that sends its own amount (`amount=`), on a campaign in your account's currency | Your account's currency. |
| A postback or pixel that sends its own amount, on a campaign **paid in another currency** | The amount is read as that campaign's currency and converted into yours at the kept exchange rate. The conversion keeps both: the converted amount, and the amount and currency that were sent. |
| The API with a `currency` (from 1.9.80) | The currency it names, as sent. |
| The API without one, an upload, a goal | Your account's currency. |
| A payment provider that states every amount in one currency (ClickBank: USD) while your account counts in another | The provider's currency, as sent: a ClickBank sale on an account that counts in euros is recorded, shown and exported as USD. |
| A refund or chargeback | The currency of the sale it takes back ([below](#refunds)). |

An `amount=` is a decimal number with a point: `12.50`, `.50`, `5.`, `+5` and
`-12.50` are all read. Left empty, or sent as the network's unfilled macro
(`{payout}`), the conversion takes the campaign's payout. Anything else
(`12,50`, `$12.50`, `abc`) is refused and nothing is recorded: `gpb.php`
answers `422`, a pixel answers as it always does, and Setup › Inbound Log
shows the request with what to correct.

### The kept exchange rate

Prosper202 never asks for an exchange rate while a postback is being
recorded. The cron job fetches the rate for each pair of currencies your
campaigns need once a day (and at once when you save a campaign paid in
another currency, or change your account's currency). It also fetches the
rate from each currency your account counted in before, and from US dollars
when you use ClickBank, so that a refund of a sale in one of them can be
converted. A rate is used for up
to seven days.

The rate comes from Prosper202's own rate service, the one Setup › Campaigns
already uses to convert a payout. The request holds the two currency codes
and a reference amount and nothing else: no key, and nothing of your
install or account. Each request is given 10 seconds and a run 30, so a
service that does not answer cannot hold up the cron job; a pair it has no
answer for keeps the rate it has and is asked for again the next hour.

When no rate is kept for the pair (the cron job has not run, or the rate
service has not answered for a week), the amount is **recorded as sent, in
the campaign's currency**. Nothing is lost and nothing is guessed: the
conversion says which currency it is in, and every report says how much of
the period is in it.

### Refunds

A refund is recorded in the currency of its sale, so the two net, and it
makes no difference which of them arrives first. One that states no amount
(`status=reversed`) takes back what the sale recorded. The amount a postback
or pixel states (a negative `amount=`) is read in the currency its sale's
amount was sent in or, for a sale that sent none (one at the campaign's
payout, or recorded by a goal), in the campaign's. When that is not the
sale's currency it is converted, and the refund keeps what was sent beside
it, at the first of these that there is:

1. the rate its sale was converted at;
2. for a sale of the campaign's payout, the rate between that payout as you
   entered it and as it is shown in your account's currency;
3. for a refund that arrived before its sale, the rate it was recorded at;
4. the kept exchange rate, through your account's currency when neither of
   the two is.

So on an account in euros, `amount=-2000` on a campaign that pays 2000 yen,
shown as 12 euros, takes back 12 euros. When a sale reached several goals the
refund is converted first and then taken off each goal's amount in turn.

- **A goal valued from its event** (`from_property`) records the event's
  amount as your account's currency, as sent; a refund of it is read the same
  way.
- **No rate at all**: the refund is not recorded in the wrong currency.
  `gpb.php` answers `503`, which a network that retries sends again, and
  Setup › Inbound Log lists it as failed, to record once the cron job has
  fetched the rate. A refund that arrived before such a sale stays on file as
  it was recorded, in its own currency; the sale is recorded beside it. Sent
  again once there is a rate, it is taken off the sale and the row that stood
  for it is deleted: the same refund is one with the same `reversal_id` or,
  with none, the same amount. Another refund of a part of the sale leaves
  that row, and one that takes back all that is left of the sale deletes it.
- **The API** states a refund in its sale's currency, unless it names another
  (`currency`, from 1.9.80): that one is converted as above, and with no rate
  it is answered `503`, to be sent again later.
- **A sale with no currency recorded**, or a campaign Prosper202 cannot tell
  the currency of (one deleted before you changed your account's currency):
  the amount is recorded as stated.

## Where you see it

- **Conversion log** (Analyze › Conversion Logs) and the **click's
  conversions** panel show each amount in its own currency. An amount that
  was converted shows what was sent beside it; one that is not in your
  account's currency says so.
- **Reports** never add amounts in different currencies. When part of a
  period's revenue is not in your account's currency, the Overview, Group
  Overview, Breakdown, Day Parting, Week Parting, Rotator Breakdown and
  Analyze reports say so above their figures. A row's income is what it
  earned in your account's currency, with each other currency's amount on a
  line below it, and the totals have a row for each other currency. Clicks,
  leads and cost are counted once. Payout, EPC, profit and ROI show a dash
  where a row earned in two currencies: nothing converts the amounts, so the
  profit is not known. A sale refunded in full does not count against that.
  `p202 report losers` and `winners` leave such a row unjudged unless its
  revenue in your account's currency covers its cost by itself.
- **Downloads** have a `Currency` column, and a row that earned in another
  currency is followed by a line for it, with that currency and what was
  earned in it (clicks and cost are on the first line only). Report downloads
  also end with `Other currencies in period` (for example
  `USD 12.50 (1 conversion)`; empty when there are none).
- **The Overview chart** draws each other currency's income as a line of its
  own.
- **Attribution** (Account › Attribution, its API and its exports) credits
  revenue the same way: each currency on its own line with its own total, ROI
  a dash where a row earned in two, and a conversion's journey in the
  currency the conversion recorded.
- **Customer LTV** (Analyze › Customer LTV, its API and its download) keeps a
  customer's revenue, refunds and MRR in each currency on their own lines.
  Average LTV, AOV, LTV:CAC and the projection show a dash where revenue is
  in two.
- **The API** answers `currency`, `stated_amount` and `stated_currency` on
  each conversion (`GET /conversions`, `GET /clicks/{id}/conversions`), with
  `currency_recorded` (from 1.9.80) for how the currency is known: `written`
  with the conversion, given by the `upgrade`, said by the `owner`
  ([below](#conversions-from-before-1980)), or `by_click`, the currency your
  account counted in at the click, from before its history begins. Every
  answer under `/reports/` lists `other_currencies` beside the
  account's `currency`: empty when everything is in one currency. The
  attribution breakdown lists them on each row and in its `totals`, and
  leaves the list out where there is none. No total includes what it lists
  ([Reports API](../api/11-reports.md)).
- **`p202`** prints a note under a report, or an attribution breakdown,
  that has revenue in another currency, shows a row's own beside it, and `p202 report summary --profiles` adds several accounts' money
  within each currency.
- **A traffic source's Meta or ChatGPT Ads pixel** states a sale's value in
  the currency the conversion recorded. With none recorded, the event goes
  out without a value.
- **Offline conversion files** and **destinations** (GA4, Google Ads) send
  each conversion with the currency it recorded. A conversion with no
  currency recorded is left out of a file (`no_currency`) and not sent to a
  destination, rather than sent under a currency it may not be in. Once you
  record the currency of those conversions (below), what was held back from
  a destination is sent at the next run.
- **Refunds from a payment platform** are held to the currency of the sale they take back, not to your
  account's currency of the day: a sale recorded in dollars is refunded in
  dollars after your account moved to euros, and the two net. A refund
  stated in any other currency than its sale's is refused.

## Changing your account's currency

Account › Personal settings › Account currency. The change:

- converts your campaigns' payouts into the new currency;
- records new conversions in the new currency;
- **leaves the conversions already recorded as they are**: each keeps the
  currency it was recorded in, and is not converted.

After a change, a report over a period that spans it holds amounts in both
currencies, and says how much of each.

Your campaigns stay paid in the currency they were set up in: the change
keeps each payout as you entered it and shows it converted. A campaign paid
only by the amounts its postbacks send (a payout of 0) stays in its currency
too. So a postback or
pixel that sends its own amount on one of them is read in that earlier
currency and converted into your new one, as for any campaign paid in
another currency. If a network now reports amounts in your new currency,
set the campaign's currency to it under Setup › Campaigns.

### After the upgrade to 1.9.80

Versions 1.9.57 to 1.9.79 recorded a postback's amount as sent on every
campaign; 1.9.80 converts it on a campaign paid in another currency, as paid
1.9.56 did. So that no one is surprised, the upgrade lists those campaigns
on **Account › Personal settings › Account currency**, most of them left so
by an earlier change of your account's currency:

- **Their networks report in … : switch them** makes each one paid in your
  account's currency, keeping the payout it shows; their postback amounts are
  then recorded as sent, as before the upgrade.
- **Keep converting** leaves them as they are.

Either answer clears the notice. You can change any campaign's currency
under Setup › Campaigns at any time.

A campaign paid only by its postbacks' amounts (a payout of 0), such as a
store's, keeps no payout to show which currency it is in. On an account
that shows an earlier change of currency (another campaign kept its payout
in the old one), the upgrade keeps such a campaign's currency and lists it
with the others above, to switch or keep. On an account that shows none it
is in your account's currency, as its amounts were recorded before; set its
currency under Setup › Campaigns if its network reports in another.

## Conversions from before 1.9.80

Before 1.9.80 no conversion kept its currency, and every page showed it in
the account's currency of the moment. The upgrade gives each earlier
conversion a currency where it can tell, and marks it as given by the
upgrade:

- **An account whose currency shows no sign of having changed**: its
  conversions are labelled with the account's currency at the upgrade. The
  only sign the upgrade can read is the one a change leaves on the
  campaigns' payouts, and a change can leave none: every campaign was
  already in the new currency, the campaigns are paid only by the amounts
  their postbacks send (a payout of 0, as a store's are), or the account
  had no campaign. Such an account's earlier conversions are labelled with
  its current currency whichever currency they were in.
- **An account whose currency was changed before the upgrade** (the change
  left its mark on the campaigns' payouts), or that has a campaign paid in
  another currency (a campaign paid in another currency counts even if the
  account never changed currency): Prosper202 cannot tell which conversions
  were recorded under which currency, so it records none for them. They
  show with "currency not recorded", are counted apart in the reports'
  notice, and are left out of offline conversion files and held back from
  destinations.

If you changed your account currency before the upgrade, say when under
**Account › Personal settings › Account currency**: give the date of the
change in **Before** and the currency you counted in before it, and press
**Record**. The conversions recorded before that date that the upgrade
labelled, or left without a currency, take it, and so do their refunds;
what was held back from a destination for want of a currency goes out, and
the revenue those conversions gave your customers (Customer LTV) is counted
in it. A conversion recorded with its own currency, as every conversion has been
since the upgrade, is never changed, and you can say it again if you got
it wrong. If you changed currency more than once, record each period: open
**Advanced** and give the date it starts in **From**.

Reports read the same record (from 1.9.80). A click that last converted
before the conversion ledger holds its income under the currency of its
newest conversion's row: the upgrade's, or the one you recorded for the
period. Where no row was left, the income is in the currency your account
counted in at the click, or listed with no currency recorded while the
account has conversions with none. A later conversion on the click does not
move it.

From 1.9.80 each change of the account's currency is recorded when it is
made (when, from and to), and Personal settings lists them. That history,
with what you record above and where it begins at the upgrade, decides the
currency of a conversion whose amount is from another time: one that takes
its click's payout (or the click's value, for a repeat conversion) is in the
currency of the click's time, and one dated in the past (a replay from the
Inbound Log, an import) is in the currency of its own time: a postback's own
amount, on a campaign paid in another currency than your account counted in
then, is read in the campaign's and converted, at the rate kept now, since
earlier days' rates are not kept (the conversion keeps what was sent beside
it). Where the history does not reach that far back, the currency is the account's at the
upgrade, and the conversion is among those you can correct by date.

A refund of a sale that has no currency recorded is recorded beside it the
same way, so the two net; when you record the sale's currency, its refunds
take it too.
