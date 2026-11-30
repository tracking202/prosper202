# Invariants: derived data (click rollup, attribution credits and rollup, report queries)

What the click rollup (`202_dataengine`), multi-touch attribution and the v3
report queries rely on, and how each rule was decided. Verdicts:
`PROVED-EXHAUSTIVE` (the real code on every member of the stated finite
domain), `PROVED-MODEL` (z3 or a state explorer, for the stated bound),
`PROVED-ARGUMENT`, `TESTED` (generated cases, no counterexample; not a
proof), `COUNTEREXAMPLE`, `ALREADY-HELD`, `UNDECIDED`.

Running the evidence. Tests, one file a run:

```
php phpunit-9.phar --no-configuration --bootstrap vendor/autoload.php tests/<path>
```

The `*IntegrationTest.php` files need `P202_TEST_DB_HOST`, `_PORT`, `_USER`,
`_PASS` and `_NAME` naming a scratch database; CI's integration job runs
them. The scripts under `tests/proofs/rollup/` are run by hand
(`python3 tests/proofs/rollup/<name>.py`, Python 3 with `z3`); CI does not
run them. A failing property test prints `P202_PROPERTY_SEED=<n>`, which
replays it.

| Id | Statement | Relied on at | Verdict | Evidence |
|----|-----------|--------------|---------|----------|
| ROLLUP-01 | For every `202_dirty_hours` key and every interleaving of one cron pass with its writers: when all have finished, `202_dataengine` holds the writers' last change to the key's clicks, or the key has a row the next pass reads (`processed = 0`, or taken). | `202-config/class-dataengine.php:987` (`processDirtyHours()`); the writers `ClickRollupSql.php:350`, `RollupRefresh.php:60`, `CpcUpdate.php:653` and `:673`, `SubidBatch.php:840` | `COUNTEREXAMPLE`, fixed. After the fix `PROVED-MODEL` for 1 pass at a time (4 passes, 4 writers) and for 2 at a time (2 passes each, 3 writers); the model's counterexample is tied to the code by the integration test. | `tests/DataEngine/DirtyHourArmedDuringThePassIntegrationTest.php`, `tests/DataEngine/DirtyHourWritersArmTheRowTest.php`, `tests/proofs/rollup/dirty_hours_model.py`. See "ROLLUP-01" below. |
| ROLLUP-02 | For every sequence of up to 16 steps (a click, a re-click at any other second, a cost change, a deletion, a rollup of one click, a rollup of one account's hour) over two accounts and five hours: after a rollup by id the click has exactly one report row, its latest visit's; no report row is ever of a deleted click, another account, or a time its click was never at; and once every hour is rolled up, in any order, the table is one row a click at its latest visit, and rolling every hour up again changes nothing. | `202-config/DataEngine/ClickRollupSql.php:202` (`insertSelect()`), `:246` (`deleteEarlierVisits()`), `:274` (`forClick()`); `202-config/Click/LatestVisit.php:69`; `202-config/Click/ClickRetention.php:348` | `TESTED`: 60 sequences a run, 900 in one run at `P202_PROPERTY_RUNS=15`, no counterexample. A click the 1.9.79 backfill has not reached (no record of its latest visit) is outside the domain. | `tests/DataEngine/RollupAfterAnySequenceIntegrationTest.php` |
| ROLLUP-03 | For linear, first-touch and last-touch at every journey length 1..25, and position-based at every pair of weights on a grid of twentieths (231 pairs) at every length: credit units sum to exactly 100,000,000, revenue units to exactly the amount, every row has positive credit, and linear gives each touch `floor(1e8/n)` with the remainder on the last. | `202-config/Attribution/CreditCalculator.php:34` (`credits()`), `:145` (`apportion()`) | `PROVED-EXHAUSTIVE` for those 5,850 members (amount 7.33333). | `CreditCalculatorPropertyTest::testEveryLengthAndEveryGridWeightIsOneConversionExactly` |
| ROLLUP-04 | For every model `ModelConfig` accepts and every journey of 1..25 touches of any ages (inside or outside the lookback, equal, unordered, after the conversion) and every amount in ±99,999,999,999 units: credit sums to exactly 1e8, revenue to exactly the amount, every row's credit is above 0, no row's revenue is against the amount's sign, rows are oldest first with one row a touch, and computing again gives equal rows. | `CreditCalculator.php:34`; the worker writes these rows (`AttributionStore.php:96`) | `TESTED`: 3,000 cases a run (300,000 in a scratch run), no counterexample. The sums are exact by construction (the receiver takes `total - given`); what the cases search is the sign and the receiver's share. | `CreditCalculatorPropertyTest::testCreditsAreOneConversionAndItsAmountWhateverTheJourney` |
| ROLLUP-05 | For every case of ROLLUP-04: a touch with `clickTime < convTime - lookbackDays * 86400` has no credit row unless it is the converting click (the last touch). | `CreditCalculator.php:58` (`window()`) | `TESTED`: the same 3,000 cases, which place touches at the lookback, one second inside and one second outside it. | same test |
| ROLLUP-06 | For 0 ≤ a < 1e11 and 0 ≤ b ≤ 1e8: `mulDivFloor(a, b, 1e8)` is `floor(a·b/1e8)`, with `$roundHalfUp` `floor((a·b + 5e7)/1e8)`, and no intermediate exceeds `PHP_INT_MAX`. | `CreditCalculator.php:230` | `PROVED-MODEL` (z3, linear integer arithmetic over the two products the code forms). Tied to the code: a differential test runs the function against a reference that splits the other operand, 5,000 cases a run. | `tests/proofs/rollup/muldiv_floor.py`; `CreditCalculatorPropertyTest::testMulDivFloorAgreesWithASecondDecomposition` |
| ROLLUP-07 | Under time decay, for journeys of 2..25 touches ordered oldest first within 30 days and the six half-lives listed in the test: a touch never has fewer credit units than the touch before it. | `CreditCalculator.php:100` | `TESTED`: 1,000 cases a run. | `CreditCalculatorPropertyTest::testTimeDecayNeverCreditsAnOlderTouchMore` |
| ROLLUP-08 | For any 1..25 non-negative weights and any amount in ±99,999,999,999: `apportion()` returns non-negative units summing to 1e8, and `split()` returns parts summing to the amount, none against its sign, and 0 for a touch with 0 credit. | `CreditCalculator.php:145`, `:191` | `TESTED`: 3,000 cases a run. | `CreditCalculatorPropertyTest::testSplitHandsOutExactlyTheAmount` |
| ROLLUP-09 | For all times t (a click's oldest row), now (a redirect's decision), commit and B (a build that read before the commit): if the redirect did not mark (`t ≥ now − HOT_PATH_SECONDS`) and `commit − now < SEAL_SECONDS − HOT_PATH_SECONDS`, then at B the click's own hour is not summed and a conversion hour holding the click is left dirty. | `202-config/Report/RollupDirty.php:39` (`hotPathRewriteNeedsMark()`); `202-config/Attribution/AttributionRollup.php:373` (`advance()`), `:570` (the young rule) | `PROVED-MODEL` (z3). Not tied to the code beyond the two constants, which the script reads from the PHP sources. Premises not proved: the commit bound, one clock for web servers and worker, no older row of the click. With `commit − now` exactly 3600 the second claim fails by one second (t = 0, now = 3600, B = 7200), which the script prints. | `tests/proofs/rollup/hot_path_seal.py` |
| ROLLUP-10 | For every breakdown dimension (all 31): every table its join names is joined by equality on columns that are, alone, a unique key of that table, so one `202_dataengine` row matches at most one row of each. | `api/v3/Controllers/ReportsController.php:73` (`BREAKDOWNS`), `:828` (`dimensionJoin()`) | `PROVED-EXHAUSTIVE` over the 31 dimensions, on the schema the installer makes. An install whose upgrade left other keys is not covered. | `BreakdownRowsAndPagesIntegrationTest::testEveryBreakdownJoinsEachTableOnOneOfItsUniqueKeys` |
| ROLLUP-11 | For every account, dimension, sort column, direction and page size 1..6: the pages read by `offset` until `truncated` is false are the unpaged list in the same order, each group id once. | `ReportsController.php:620` (`ORDER BY <metric>, <id>`) | `TESTED`: 60 requests a run over fixed rows with ties in every metric. Argument beside it: the order's last key is the group's id, which ROLLUP-10 makes unique per group. | `BreakdownRowsAndPagesIntegrationTest::testPagesOfAnySizeWalkEveryGroupOnceAndCountTheAccountsClicks` |
| ROLLUP-12 | For the same requests: each group's `total_clicks` is the clicks of the account's rows whose dimension value is a lookup row the account may read (its own, for an account-owned dimension), counted independently in PHP; rows naming the other account's campaign or source, NULL or 0 are in no group; and the groups' clicks never exceed the summary's. | `ReportsController.php:199` (`ACCOUNT_DIMENSIONS`), `:1364` (`filtered()`) | `TESTED`: the same 60 requests, two accounts, four dimensions. | same test |
| ROLLUP-13 | For two id filters given in either order: the breakdown is identical, and equals the count made in PHP. | `api/v3/Support/ReportFilter.php:283` (`apply()`), which appends conditions and binds in one fixed order | `TESTED`: 60 requests a run. | `BreakdownRowsAndPagesIntegrationTest::testFiltersAnswerTheSameInEitherOrder` |
| ROLLUP-14 | For every range `[from, to]` whose ends are each on an hour, one second after or one second before, over fifty hours holding two UTC midnights, a built frontier and three marks (11,325 ranges): the plan's day rows, hour rows and exact second ranges tile the range, each second once; the hours read from the rollup are exactly the hours wholly inside the range, below the frontier and unmarked; and another account's mark changes nothing. | `202-config/Attribution/AttributionReports.php:1049` (`rollupPlan()`), `:1443` (`subtract()`) | `PROVED-EXHAUSTIVE` for those ranges and that state. The day dimension is not in the domain. | `RollupPlanCoversTheRangeIntegrationTest::testEveryRangeIsCutIntoDaysHoursAndExactSecondsWithNoOverlapAndNoGap` |
| ROLLUP-15 | For every non-empty set of eight consecutive hours (255 sets), given unsorted with a repeat: `RollupDirty::hourRuns()` writes marks whose hours are exactly the set, as runs that neither overlap nor touch, and answers the number of marks written. | `202-config/Report/RollupDirty.php:77` | `PROVED-EXHAUSTIVE` for the 255 sets. | `RollupPlanCoversTheRangeIntegrationTest::testHourRunsMarksExactlyTheHoursGivenForEverySetOfEight` |
| ROLLUP-16 | A cost change with its mark, committed by another connection at any point where a rebuild reads its clock (before the marks are read, between marks and data, inside the transaction after the sums): when the rebuild ends the hour's summed cost is the new cost or the hour is still marked, and the next rebuild sums the new cost and leaves no mark. | `AttributionRollup.php:281` (`rebuildDirty()`), `:328`, `:1044` (`consume()`) | `TESTED`: every clock-read point of one rebuild, which is not every interleaving of the two connections. | `tests/Attribution/RollupRebuildLeavesLaterMarksIntegrationTest.php` |
| ROLLUP-17 | For every conversion and model: the credit a breakdown by a click dimension sums for it equals the credit the totals sum for it. | `AttributionRollup.php:465` (the credit part joins `202_clicks` on `click_id` with `LatestVisit::isLatest()`), and the same join in `AttributionReports` | `COUNTEREXAMPLE`, not fixed; the limit is written down in `LatestVisit.php` and `ReClickBackfill.php`. See "ROLLUP-17" below. | the snippet below |
| ROLLUP-18 | The attribution rollup answers every breakdown and the journey metrics as the full computation does, across retraction, replacement, reversal, revival, model and override changes, a rewritten click, a CPC update and click deletion. | `AttributionReports.php` (every `rolled*()` read) | `ALREADY-HELD` | `RollupMatchesFullComputationTest` (fixed seeds) |
| ROLLUP-19 | `subtract()` of closed integer ranges is the set difference, merged and sorted. | `AttributionReports.php:1443` | `ALREADY-HELD` | `RollupPlanTest::testSubtractAgreesWithABruteForceSetDifference` (500 cases, fixed seed) |
| ROLLUP-20 | Processing a conversion twice writes the same journey and credit rows, and an outbox row queued again while it was processed stays queued. | `202-config/Attribution/AttributionWorker.php` | `ALREADY-HELD` | `AttributionWorkerIntegrationTest::testProcessingTwiceWritesTheSameRows`, `::testARowRequeuedWhileItWasProcessedStaysQueued` |
| ROLLUP-21 | Every file that writes a table the attribution rollup sums marks the hours, or is listed with why it need not. | `RollupDirty.php` | `ALREADY-HELD` (per file, not per statement) | `RollupWritersAreMarkedTest` |
| ROLLUP-22 | A group's totals are its children's, and the summary, a breakdown and a group answer every metric of the same rows identically. | `ReportsController.php:685` (`groups()`) | `ALREADY-HELD` | `ReportRatiosAgreeIntegrationTest` (fixed seed, one account, three dimensions) |
| ROLLUP-23 | A duplicate key refreshes every column the rollup's SELECT derives but the key, so re-rolling a click converges its row. | `ClickRollupSql.php:377` (`refreshedColumns()`) | `ALREADY-HELD` | `ClickRollupSqlTest::testADuplicateKeyRefreshesEveryColumnButTheKey` |
| ROLLUP-24 | Deleting a click deletes its row in every table keyed by a click id, `202_dataengine` and `202_click_latest_visits` among them. | `ClickRetention.php:81` (`TABLES`) | `ALREADY-HELD` | `ClickRetentionCoversEveryClickTableTest` |

## ROLLUP-01: a queued hour armed during the pass was deleted

The pass read the unprocessed rows, rolled each row's range up, then ran
`UPDATE 202_dirty_hours SET processed = 1, deleted = 1 WHERE id = <id>` and,
at its end, `DELETE … WHERE deleted = 1`. Every writer queues with
`ON DUPLICATE KEY UPDATE processed = 0, deleted = 0`, which on a row the pass
has read and not yet marked changes nothing. The schedule the explorer
prints for the old protocol:

```
w1:change w1:queue c0:read c0:rollup w0:change w0:queue c0:finish c0:delete
```

Input, executed against the real pass: one click in an hour, the hour
queued, and a second writer that queues the same hour between the pass's
rollup statement and its mark (a trigger on `202_dataengine` running the
statement `ClickRollupSql::queueRetry()` runs). Observed: the queue is empty
after the pass. Required: the hour is still queued.

Reachable: yes. `queueRetry()` keys its row by the hour, so two clicks of one
hour whose own rollups fail (a lock wait, a deadlock) share a row; the second
failing between the pass's read of the clicks and its mark loses its mark.
`CpcUpdate` and `RollupRefresh` share a row only for the same range in the
same second. The window is the pass's own rollup statements for the row.
Impact: the click stays out of `202_dataengine`, so out of the Overview and
every v3 report (a wrong number), until something else rolls its hour up.

Fixed: the pass sets `deleted = 1` on a row before it rolls the range up and
then deletes that row only while it is still `deleted = 1`; a writer's arm
(`deleted = 0`) after the take leaves the row for the next run. A rollup
that fails leaves its row taken, and the pass reads taken rows as well as
unprocessed ones, so the next run rolls it up. `AccountScopedWriteTest`'s
list names the pass's two writes; the key of one changed with its WHERE. `SubidBatch` queued with
`INSERT IGNORE`, which arms nothing; it now arms as the others do, and
`DirtyHourWritersArmTheRowTest` holds every writer to that. Premise of the
single-pass proof: one cron run at a time (`Prosper202\Cron\CronLock`); the
model also holds for two passes at a time at its bound.

## ROLLUP-17: a credit on a click with two latest rows is summed twice

Input: one conversion, one last-touch credit of 1 and 10.00000 on a click
that has two `202_clicks` rows in its latest second. Run against a scratch
database (`P202_TEST_DB_*` set), as an unprivileged user:

```php
<?php
require 'vendor/autoload.php';
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Database\Connection;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_connect(getenv('P202_TEST_DB_HOST'), getenv('P202_TEST_DB_USER'), getenv('P202_TEST_DB_PASS'), getenv('P202_TEST_DB_NAME'), (int) getenv('P202_TEST_DB_PORT'));
$u = 990991; $click = 99099101; $hour = 480000; $t = $hour * 3600 + 9;
$db->query("INSERT INTO 202_attribution_models SET user_id = $u, model_name = 'm', model_slug = 'm-$u', model_type = 'last_touch', weighting_config = '{}', lookback_days = 30, is_default = 1, created_at = 1, updated_at = 1");
$model = $db->insert_id;
foreach ([1, 2] as $visit) {
    $db->query("INSERT INTO 202_clicks SET click_id = $click, user_id = $u, aff_campaign_id = 7, landing_page_id = 0, ppc_account_id = 0, click_cpc = 0, click_payout = 0, click_time = $t");
}
$db->query("INSERT INTO 202_click_latest_visits SET click_id = $click, click_time = $t");
$db->query("INSERT INTO 202_attribution_credits SET conv_id = 99099, model_id = $model, click_id = $click, position = 0, credit = 1, revenue = 10, conv_time = $t");
(new AttributionRollup(new Connection($db), fn () => ($hour + 100) * 3600))->buildHours($u, $hour, $hour, null);
$r = $db->query("SELECT part, dim, n, credit, revenue FROM 202_attribution_rollup WHERE user_id = $u AND model_id = $model AND ((part = 1 AND dim = 1) OR part = 4)");
foreach ($r->fetch_all(MYSQLI_ASSOC) as $row) { echo json_encode($row), "\n"; }
```

Output (part 1 is the credits by campaign, part 4 the totals):

```
{"part":"1","dim":"1","n":"2","credit":"2.00000000","revenue":"20.00000"}
{"part":"4","dim":"0","n":"1","credit":"1.00000000","revenue":"10.00000"}
```

Required: the campaign's credit is 1 and its revenue 10.00000, as the totals
say. The full computation joins the same way, so the rollup and the full
computation agree with each other and both differ from the totals.

Reachable: only for a click with two rows that are both its latest visit.
Since 1.9.79 a re-click in a second the click already has a row at rewrites
that row, so these are rows written before 1.9.79: two visits in one second,
or a re-clicked click the backfill stepped over or has not reached (it has
no record, so each visit is latest). Impact: that conversion's credit and
revenue are doubled in every attribution breakdown by a click dimension
(money shown to the marketer), while the report's totals are right.

Not fixed: the code says these rows are "counted, not folded", because
nothing tells which of the two rows the visitor made last. Decision for the
owner: whether a credit's sums should take one row of the click (any one:
the amount is the credit's, only the dimension value is ambiguous) instead
of every latest row.
