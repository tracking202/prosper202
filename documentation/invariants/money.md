# Invariants: money and its arithmetic

Conditions the money code relies on, each decided. Verdicts: `PROVED-EXHAUSTIVE`
(the real code run on every member of the stated finite domain),
`PROVED-MODEL`, `PROVED-ARGUMENT` (premises listed, each executed or held by a
named test), `TESTED` (generated cases, no counterexample; not a proof),
`COUNTEREXAMPLE`, `ALREADY-HELD`, `UNDECIDED`.

How the tests are run (one file per run, never as root):

```
php phpunit-9.phar --no-logging --no-coverage --bootstrap vendor/autoload.php <file>
# an integration file also takes --group integration and P202_TEST_DB_HOST/USER/PASS/NAME
# naming a scratch database
cd go-cli && go test ./cmd/ -run 'TestImportAmountsReadAsTheServerReadsThem|FuzzImportAmount'
```

Unit files: `tests/Conversion/Ledger/AmountInvariantsTest.php` (A),
`tests/Conversion/Ledger/ExchangeConversionInvariantsTest.php` (X),
`tests/Conversion/Ledger/ClickValueInvariantsTest.php` (C, about 4 s),
`tests/Conversion/GoAndPhpReadAmountsAlikeTest.php` (G). Integration files:
`tests/Conversion/LedgerMoneyInvariantsIntegrationTest.php` (I),
`tests/Click/ClickMoneyCopiesIntegrationTest.php` (K),
`tests/Database/MoneyCopyWidthsUpgradeIntegrationTest.php` (U). Structural:
`tests/Database/ClickMoneyCopiesHoldTheirSourceTest.php` (S). Go:
`go-cli/cmd/conversion_import_amount_test.go` (Go). CI runs all of them; the
nightly `property-deep.yml` runs `FuzzImportAmount` longer. Nothing in
`tests/proofs/money/` is a proof: `amount_vectors.php` writes the file of
amounts both readers are held to, and CI does not run it.

Units are 0.00001 of the currency (`Amount`). "A row's range" is
-99999999999 to 99999999999 units, what `decimal(11,5)` holds.

| Id | Invariant | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| MONEY-01 | For every integer n with \|n\| < 10^18, `Amount::toUnits(Amount::fromUnits(n)) = n`, and `fromUnits(n)` is `-?digits.ddddd`, never `-0.00000`. | `MysqlConversionLedger.php:392` (the value is written as text and read back by every recompute), `MysqlConversionRepository.php:679` | PROVED-ARGUMENT | `fromUnits()` prints the whole part with PHP's integer printing and the fraction as five padded digits, and `toUnits()` reads the two apart. Premise 1, every fraction 0..99999 survives at wholes 0, 1, 9, 10, 99999, 999999, 10^6 and 10^13-1, both signs: executed, A `testUnitsSurviveTheirDecimalTextForEveryFraction` (800,000 members). Premise 2, PHP prints and reads an integer below 10^13 exactly: the language's. Also A `testGeneratedUnitsSurviveTheirDecimalText` (2000 cases). At exactly 10^18 it fails (`toUnits('9999999999999.999995')` is 10^18, which prints with a 14th digit `toUnits()` refuses); that is 10^7 times past a row's range. |
| MONEY-02 | For every decimal text w.f with six fractional digits, `toUnits()` is w.f rounded to five places half away from zero. | `Amount.php:66` | PROVED-EXHAUSTIVE | A `testEverySixDigitFractionRoundsHalfAwayFromZero`: all 10^6 fractions at whole 7 positive and whole 0 negative. |
| MONEY-03 | For every decimal text of up to 30 fractional digits, `toUnits()` depends on the first six only, and equals what MariaDB stores for it in a `DECIMAL(n,5)`. | `Amount.php:33` ("the way MySQL stores an over-precise value"), `ConversionsController.php:482` (the bound is checked on the rounded value) | TESTED | A `testDigitsPastTheSixthDecideNothing` (3000 cases); I `testAmountRoundsAsTheColumnDoes` (1500 cases against `CAST(? AS DECIMAL(25,5))` on MariaDB 10.11; MySQL 8.0 not run). |
| MONEY-04 | `toUnits(int n)` answers what `toUnits((string) n)` answers, a refusal included. | `MysqlConversionRepository.php:336` (a caller's integer payout) | COUNTEREXAMPLE, fixed | See below. A `testAnIntegerIsReadAsItsDigits`. |
| MONEY-05 | For every n in a row's range, the double nearest n/10^5 (what a JSON number becomes) is read back as n units. | `ConversionsController.php:482`, `Amount.php:50` | PROVED-ARGUMENT | The double is within 6e-11 of n/10^5 below 10^6; `toUnits()` prints a float to eight decimals, which rounds that error away, and n/10^5 has at most five. Premise, `number_format()` rounds to nearest: executed on 5000 generated n and 13 chosen, A `testANumberOfFiveDecimalsSurvivesBeingAFloat`. |
| MONEY-06 | A float amount (a JSON number) of eight or fewer decimals is read as its decimal digits are; with nine or more, it differs only within 0.000000005 below a half of the fifth decimal, where it is read one unit further from 0. | `Amount.php:50` | ACCEPTED | The bound, pinned: A `testAJsonNumberOfEightDecimalsIsReadAsItsDigits` (PROVED-EXHAUSTIVE over digits 6 to 8 at wholes 0, 1, 999999 and five leading digit runs, both signs, 30,000 members; TESTED over a row's range, 1000 cases) and `testANinthDecimalChangesTheReadingOnlyJustBelowAHalf` (PROVED-EXHAUSTIVE over digits 6 to 9 at three wholes and three leading runs, both signs, 180,000 members; at least one is read up, so the bound is real). Documented for the API: `docs/openapi.yaml` (`ConversionCreate.payout`) and `documentation/api/10-conversions.md` ("Amounts sent as numbers"): send more than eight decimals as a string. Accepted because printing the float's shortest digits instead would read a computed float such as `0.000005 * 201` one unit lower; which inputs lose is a choice, and the stated-to-nine-decimals inputs are the rarer. |
| MONEY-07 | For every click's rows and both payout modes, `ClickValueCalculator::calculate()` counts exactly the rows rules 1 to 5 of its docblock name; the value is the sum of the counted rows' amounts, null exactly when no non-reversal row counts; no superseded row counts. | `MysqlConversionLedger::recompute()`, every report of income | PROVED-EXHAUSTIVE | C `testEveryClickOfUpToThreeRows` (282,564 clicks: each row live, deleted or unpayable; plain, either of two upload batches, or baseline; no mark, `pre_ledger` or a stale `replace`; reversing nothing or any earlier row), `testEveryClickOfTwoRowsWithEveryStoredReason` (10,368), `testEveryClickOfThreePlainOrBaselineRowsWithEveryStoredReason` (82,944), each against the rules written a second time as set operations. Beyond three rows: TESTED, `testGeneratedClicksOfUpToTenRows` (400 clicks of 4 to 10 rows). |
| MONEY-08 | In `replace` mode the counted non-reversal rows are one row or the rows of one upload batch, and every row `replace` counts `accumulate` counts. | `ClickValueCalculator.php:101` | PROVED-EXHAUSTIVE | The same tests and domains as MONEY-07. |
| MONEY-09 | What a recompute writes is a fixed point: recomputing the rows as written gives the same value, marks and counted set, and `countedAsStored()` of them is that counted set. | `MysqlConversionLedger.php:345` (the diff that queues attribution compares the two) | PROVED-EXHAUSTIVE | The same tests and domains as MONEY-07. |
| MONEY-10 | The reports' reading of the stored marks (`LedgerReportSql::countedPredicate()`) names the rows the calculator counts, for rows whose `pre_ledger` members are payable and reverse nothing (as the upgrade leaves them). | `LedgerReportSql.php:40`, `RevenueCurrencies.php:70`, `ReportsController.php:411` | PROVED-MODEL | The model is the predicate transcribed to PHP, exhaustive over MONEY-07's domains (C, the same tests). It is tied to the SQL by a differential test on a real server, which is TESTED and not a proof: I `testAfterEveryStepTheClickIsItsRowsAndARepeatChangesNothing` and `testAfterEveryStepAPreLedgerClickIsItsRows` run the SQL and the calculator over the same rows after every step of 160 generated histories. Outside the stated rows the two differ (a reversal of an unpayable or reversing `pre_ledger` row nets in the calculator and not in the SQL); no writer makes such a row. `LedgerReportSql`'s docblock named a `LedgerReportSqlIntegrationTest` that is not in the tree; it now names the test above. |
| MONEY-11 | The order rows are handed to the calculator in changes nothing. | `MysqlConversionLedger::loadRows()` orders by `conv_id`; `ClickBreakdown` and tests pass other orders | PROVED-ARGUMENT | The calculator sorts by `conv_id` first, a total order because `conv_id` is the table's primary key. Executed on every member of MONEY-07's domains: the fixed-point recompute of MONEY-09 is handed the rows as written in reverse order, so each click's reversed order is checked against the first answer in the same call (C; a failure is asked apart to name which rule broke). |
| MONEY-12 | For every amount u in a row's range and every rate of up to seven whole and ten fractional digits, `ExchangeRateCache::convert(u, rate)` is u × rate rounded half away from zero, and `convert(-u, r) = -convert(u, r)`. | `MysqlConversionRepository.php:955` | COUNTEREXAMPLE, fixed | See below. After the fix: PROVED-EXHAUSTIVE for \|u\| ≤ 300 at the 3001 rates k/1000, X `testEverySmallAmountAtEveryThreeDecimalRate` (1,803,601 members); TESTED over the full range against long multiplication on digits, X `testAnAmountOfARowAtAKeptRateIsExact` (4000 cases). |
| MONEY-13 | `convertAs(s, s, r) = r` (a refund of all that was stated takes back all that was recorded), and for u ≤ s, `0 ≤ convertAs(u, s, r) ≤ r`, rising with u. | `MysqlConversionRepository.php:911` | PROVED-EXHAUSTIVE | For 1 ≤ s ≤ 1500, 0 ≤ r ≤ 1500 (X `testAFullRefundTakesBackAllThatWasRecordedSmall`) and every part of s, r ≤ 70 (X `testEveryPartialRefundOfSmallAmountsStaysWithinTheSale`). Over a row's range: TESTED, X `testAFullRefundTakesBackAllThatWasRecorded` (5000), and through the writer at generated rates, I `testARefundOfAllThatWasSentTakesBackAllThatWasRecorded` (60). |
| MONEY-14 | After every committed write on a managed click (one with a row that is not `pre_ledger`), `202_clicks.click_lead` and `click_payout` are the calculator's lead and value of its rows, and `202_clicks_spy` holds the same lead and the same value. A click with only `pre_ledger` rows keeps its cache untouched. | `MysqlConversionLedger.php:18` ("keeps the cached value equal to its rows") | TESTED | I `testAfterEveryStepTheClickIsItsRowsAndARepeatChangesNothing`, `testAfterEveryStepAPreLedgerClickIsItsRows`, `testShopifysPartialRefundsNeverPassTheirSale`: 200 generated histories of up to 10 steps (sales with and without an id or amount, amounts below 0, reversals, deletions), both modes, MariaDB 10.11, strict sql_mode. |
| MONEY-15 | A request that carries a transaction id, sent a second time, changes neither the click's value nor its rows. | `MysqlConversionRepository.php:500` (the dedupe lookup) | COUNTEREXAMPLE, fixed | See below. I `testANegativeAmountSentTwiceIsRecordedOnce`; every step with an id is sent twice in the histories of MONEY-14 (TESTED). A `replace`-mode row with no id is never a repeat, by design (`DedupeKey::row()`). |
| MONEY-16 | A reversal never moves a click further from 0 than its target stood: a reversal of a row below 0 does not add that amount again. | `MysqlConversionRepository.php:901` (`-abs(...)`) | COUNTEREXAMPLE, fixed; refusal ACCEPTED | See below. I `testANegativeAmountSentTwiceIsRecordedOnce` (second half); the API's answer, a 422 with code `reversal_not_a_sale` naming `transaction_id`, I `testTheApiAnswersAReversalItRefusesWithItsCode`; documented in `docs/openapi.yaml` (Errors table, POST /conversions) and `documentation/api/10-conversions.md`. |
| MONEY-17 | A reversal that states no amount is its sale's amount negated, to the unit: sale + reversal = 0. | `MysqlConversionRepository.php:901` | TESTED | I `testAReversalWithNoAmountUndoesItsSaleExactly` (60 sales over a row's whole range, with another row on the click). |
| MONEY-18 | The live reversals of a Shopify sale add up to at most the sale, whatever amounts are asked for and whichever refunds are deleted between them. | `MysqlConversionRepository.php:604` (`min(..., $left)` under the click lock) | TESTED | I `testShopifysPartialRefundsNeverPassTheirSale` (40 histories of up to 10 refunds and deletions). Two requests at once are not run here; the lock is held by `LedgerReadsAfterTheLockIntegrationTest`. |
| MONEY-19 | The live reversals of any sale add up to at most the sale. | `MysqlConversionRepository::recordLocked()`, every reversal path through `ReversalLimit::take()` | COUNTEREXAMPLE, fixed | See below. One rule, `ReversalLimit`, asked by every path: the API, postbacks, pixels and the import refuse; payment notifications (`cap_at_sale`), a click's carried value and Shopify cap. I `testAReversalOfMoreThanIsLeftOfItsSaleIsRefusedNamingWhatIsLeft` (both modes, both forms of a reversal), `testAPostbackReversalOfAConvertedSaleIsHeldToTheAmountItStated`, `testACappedReversalTakesBackTheWholeSaleAndNoMore`, `testTheApiAnswersAReversalItRefusesWithItsCode`; and the invariant itself after every step of MONEY-14's histories (TESTED, 200 histories). The rule alone: `tests/Conversion/Ledger/ReversalLimitTest.php` (PROVED-EXHAUSTIVE over no amount and -12..12 units against 0..10 left, capped and not), and a token scan refusing any other `min(abs(...))` cap in `202-config`, `api` and `tracking202`. Each failed before the fix (10 failures) and passes after. |
| MONEY-20 | Every amount a conversion row holds (and the API accepts) can be recorded, whatever narrower copies of the click's value exist. | `MysqlConversionLedger::recompute()` (the Spy copy, `decimal(11,5)` from 1.9.81) | COUNTEREXAMPLE, fixed | See below. I `testAnAmountAtTheTopOfTheRangeIsRecordedAndItsHourStillRollsUp` (5 amounts; the copies are exact, and the test fails on the 1.9.80 columns); S holds every copy at least as wide as its source. |
| MONEY-21 | One click's value cannot fail the report rollup of the other clicks in its hour. | `ClickRollupSql.php` (`202_dataengine.payout`, `decimal(11,5)` from 1.9.81) | COUNTEREXAMPLE, fixed | See below. The same tests. |
| MONEY-22 | `p202 conversion import` (Go, `parseImportAmount`) and the server (PHP, `RevenueUploadImporter::parseAmount()`) read one text as one amount, and refuse the same texts, for amounts in a row's range. | `conversion_import.go:800` (the importer compares its reading with the recorded amount) | TESTED | 459 amounts in `go-cli/cmd/testdata/amount_vectors.json` (boundaries, ties, separators, 37 refusals, 400 generated from a fixed seed): G holds the file to the PHP reader, Go `TestImportAmountsReadAsTheServerReadsThem` holds the Go reader to the file. Past a row's range the server refuses and the Go reader does not, by design. |
| MONEY-23 | In Go, an amount printed by `formatImportUnits` reads back as the same units, for \|n\| < 10^18, and what `parseImportAmount` reads prints as text that reads back the same. | `conversion_import.go:961` (totals), `:800` | TESTED | Go `FuzzImportAmount` (seed corpus in CI; 25 s and 65,888 executions here, no failure). At 10^18 it fails as MONEY-01 does. |
| MONEY-24 | For every customer, `202_customers.total_revenue` is the sum of its `202_revenue_events.amount`, after every sale, reversal and deletion of a conversion. | `MysqlCustomerRepository.php:446` ("the cache"), LTV reports | TESTED | I `testACustomersRevenueIsTheSumOfItsEvents` (50 histories of up to 8 steps, both modes). |
| MONEY-25 | Every report ratio (EPC, average CPC, conversion rate, ROI, CPA) is 0 when its denominator is not above 0, and every report computes them by one formula. | `ReportsController.php:1327`, `MysqlReportRepository.php:36` | ALREADY-HELD | `ReportMetricsAreOneFormulaTest`; `ReportIntegrationTest::testTotalsMetricsAreArithmeticallyCorrect`. |
| MONEY-26 | The Go CLI's TOTAL across profiles computes each ratio again from the summed money by the server's formula and decimals. | `summary_total.go` | ALREADY-HELD | `TestSummaryTotalFollowsTheServersSQL`. |
| MONEY-27 | Money crossing the API is decoded in Go as `json.Number`, never through float64. | `go-cli/cmd` structs | ALREADY-HELD | `TestStructsDecodeAPIMoneyAsJSONNumber`. |
| MONEY-28 | `click_lead` and `click_payout` are written only by the ledger. | `MysqlConversionLedger.php:17` | ALREADY-HELD | `ClickValueWritersTest`. |
| MONEY-29 | An amount past a row's range is refused naming its field, never stored cut. | `Amount::checkedForColumn()` | ALREADY-HELD | `AmountColumnBoundsTest`, `ConversionAmountBoundsServedIntegrationTest`. |
| MONEY-30 | An ad's spend for an hour, shared by its clicks, adds back up to exactly that spend. | `LedgerCost.php:429` (`spend / clicks` summed) | ALREADY-HELD | `LedgerCostIntegrationTest::testAnHourShowsExactlyWhatItBilledAcrossItsClicks` (1.00 over three clicks; one case, not a property). |
| MONEY-31 | Two conversions on one click never share a dedupe key. | `MysqlConversionRepository.php:500` | ALREADY-HELD | `UNIQUE KEY uniq_click_dedupe (click_id, dedupe_key)`, `utf8mb4_bin`; `UniqueKeyCollationTest`. |
| MONEY-32 | Every other write of a click's CPC or value into `202_clicks_spy` fits the column: a new click, a re-click carrying a lead's value (a new visit and one in the same second), the repair of a click's visits, the tracking template's fill (`MysqlClickRepository`), and a CPA conversion's cost (`p202ApplyConversionClickSide()`). | `MysqlClickRepository.php` (`writeClickRows()`, `writeVisitRows()`, `repairVisits()`, `fillFromTemplate()`), `static-endpoint-helpers.php:139` | DECIDED: COUNTEREXAMPLE, fixed | On 1.9.80's `click_cpc decimal(4,2)` and `click_payout decimal(8,2)`, executed through each writer on MariaDB 10.11 with a CPC of 99.99999 and a value of 999999.99999 (what `202_trackers.click_cpc`/`click_cpa` and a conversion hold): under a strict sql_mode every one failed with errno 1264 (the click, or the conversion, rolled back); under the empty sql_mode the click path runs with, the copies were stored cut (99.99, 999999.99). Fixed by widening the copies (see below); K `testANewClickAndAReClickOfALeadAtTheLargestValues`, `testATemplatesCostAndACpaConversionsCostAtTheLargestCpc` hold every copy equal to its click row under a strict sql_mode, and fail on the 1.9.80 columns in both modes. After the widening every value 202_clicks holds fits its copy (PROVED-ARGUMENT: same type, held by S). |
## Counterexamples

Each was executed against the real code on MariaDB 10.11 under
`STRICT_TRANS_TABLES`, through `MysqlConversionRepository::record()` with the
data `ConversionsController::create()` builds for the body shown.

### MONEY-04 (fixed)

`Amount::toUnits(92233720368548)` threw `TypeError: Return value must be of
type int, float returned`; `Amount::toUnits('92233720368548')` throws
`InvalidArgumentException: amount "92233720368548" is too large`. Not reachable
through the API, which hands an integer over as its digits; reachable by any
caller of `record()` that passes an integer payout. Cost: a crash in place of a
refusal. Fixed: an integer is read as its digits.

### MONEY-06 (accepted)

```
php -r 'require "vendor/autoload.php"; use Prosper202\Conversion\Ledger\Amount;
echo Amount::toUnits(1.000004999), " ", Amount::toUnits("1.000004999"), "\n";'
100001 100000
```

A float is printed to eight decimals and then rounded to five, so a float
within 5e-9 below a tie is rounded up twice. Reachable: `POST /conversions`
with `"payout": 1.000004999` records 1.00001, and the same digits as a string
record 1.00000. Cost: 0.00001 of the currency, on amounts stated to nine or
more decimals. Accepted by the owner: printing the float's shortest digits
instead would read 1.000004999 right and read a computed float such as
`0.000005 * 201` (0.0010049999999999998) as 0.00100 where it now reads
0.00101. The API documents the bound (eight decimals read exactly; send more
as a string), and A pins it.

### MONEY-12 (fixed)

`ExchangeRateCache::convert(36667240273, '1.0000037772')` answered
36667378773; the product is 36667378772.4999591756, so 36667378772. The float
product was right to 1e-5, and PHP 8.3's `round()` rounds its argument to 15
significant digits before rounding, which carries .49996 to .5 once the amount
has 11 digits. Reachable: a postback or pixel amount of 100,000.00000 or more
on a campaign paid in another currency than the account's. Cost: 0.00001 of
the currency on such a conversion. Fixed: whole-number arithmetic, exact for
every amount a row holds and every rate `202_exchange_rates` holds
(`decimal(20,10)`, at most 1,000,000).

### MONEY-15 (fixed)

```
POST /conversions {"click_id": K, "transaction_id": "NEG", "payout": -5}   -> click value -5.00000
the same body again                                                         -> click value -10.00000
```

The first request found no sale under the id and recorded a row of -5 keyed
`tx:NEG`. The second, looking for "the sale the id names", found that row,
and recorded a reversal of it keyed `rev:1:1`. Reachable through the API, a
postback or pixel that sends a negative amount with an id, and a retried
`p202 conversion import`. Cost: a wrong click value and report income, doubled
on every first retry. Fixed: a row below 0 is not a sale to reverse, so the
repeat is the first row's duplicate.

### MONEY-16 (fixed; the refusal accepted)

With that row of -5 on the click, `{"transaction_id": "NEG", "status":
"reversed"}` recorded another -5 (`-abs()` of the target), leaving -10. Fixed
by refusing it (a 422 with the stable code `reversal_not_a_sale`, naming
`transaction_id`: "is an amount below 0, not a sale: there is nothing of it to
reverse"), as a Shopify refund of a sale with nothing left is refused. The
owner accepted the refusal as built.

### MONEY-19 (fixed)

```
POST /conversions {"click_id": K, "transaction_id": "S", "payout": 3}
POST /conversions {"click_id": K, "transaction_id": "S", "payout": 10, "status": "reversed"}
click value: -7.00000
```

A reversal's stated amount was taken as stated on the API, postbacks, pixels
and `p202 conversion import`; payment notifications capped it at the sale and
Shopify's partial refunds at what was left, each with its own comparison.
Cost: a click and its reports below 0 by the excess. Fixed, as the owner
decided, by refusing: `ReversalLimit::take()` is the one rule every path asks,
under the click's lock. A reversal stating more than is left of its sale is a
422 with code `reversal_exceeds_sale` naming `payout`, its message naming what
is left ("has 3.00000 USD left to reverse"); a postback answers 422 with the
message, a pixel's refusal is kept in the Inbound Log, and an import row fails
with it. A postback's reversal of a sale converted from the campaign's
currency is held to the amount the sale was sent as, in that currency. Payment
notifications and Shopify keep capping, through the same function.

### MONEY-20 (fixed)

`{"click_id": K, "transaction_id": "T", "payout": 999999.995}` on a click that
still had its Spy row: `QueryException: Out of range value for column
'click_payout' at row 1 [errno 1264]`, the transaction rolled back, a 500.
The same for any value up to 999999.99999, for their negatives, and for an
`accumulate` click whose sum reaches it. Under an empty sql_mode the copy was
stored cut with a warning. Cost: the conversion is not recorded. Fixed in
1.9.81 by widening the copy (`202_clicks_spy.click_payout` to `decimal(11,5)`,
the click's own width); the value is copied exactly.

### MONEY-21 (fixed)

With the click's Spy row aged out the conversion was recorded, and
`ClickRollupSql::insertSelect()` for its hour failed with `Out of range value
for column 'payout'`: two clicks in the hour, no row written for either, and
the cron job's retry failed the same way each run. Cost: every click of that
hour missing from the reports, on installs under a strict sql_mode. Fixed in
1.9.81 by widening `202_dataengine.payout` to `decimal(11,5)`.

### The widening (schema, 1.9.81 rung)

`_upgrade_money_copy_widths()` in the 1.9.80 → 1.9.81 step, and the installer
(`ClickTables::clicksSpy()`, `MiscTables::dataengine()`):
`202_clicks_spy.click_payout` and `202_dataengine.payout` from `decimal(8,2)`
to `decimal(11,5)`, `202_clicks_spy.click_cpc` from `decimal(4,2)` to
`decimal(7,5)`. The whole digits are the same, so every stored value is kept.
A column already wide is left alone (the step runs twice safely); one of any
other type is reported and never narrowed; a failed read fails the step. The
copies held at their limit by the earlier fix (the Spy payout, the report
row's payout) and `CpcUpdate`'s hold of the Spy CPC are gone, and the bounds
that existed only for the narrow copies are the click's own: a dynamic bid
up to 99.99999 (`DynamicBid`), an Update Subids payout up to 999999.99999
(`SubidBatch`). Proved on MariaDB 10.11: U (the step on the 1.9.80 columns
holding edge values, twice; an unexpected type; an unreadable table), and,
once by hand, the base commit's installer plus the step against a fresh
install of this one: `information_schema.COLUMNS` (1699 rows) and
`STATISTICS` (795 rows) identical, values kept to the unit.
`upgrade-equals-install.sh` needs PHP 7.4 and was not run.

## Decisions taken

1. MONEY-19: refuse on the API, postbacks, pixels and the import; payment
   notifications and Shopify cap. Done.
2. MONEY-16: the refusal stands, with the code `reversal_not_a_sale`.
3. MONEY-06: accepted, documented, bound pinned.
4. MONEY-20/21, MONEY-32: the copies are widened in 1.9.81.
