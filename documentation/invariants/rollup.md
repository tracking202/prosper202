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
| ROLLUP-09 | For every click oldest row t, every redirect that rewrites it without a mark (its decision `now`, read after it took the shared lock on its account's `202_attribution_rollup_state` row, with `t > now − HOT_PATH_SECONDS`), every commit time however late, and every build (fence clock F read while it held that row's exclusive lock, snapshot after the fence): a build whose snapshot does not hold the rewrite sums none of the click's own hours and leaves every conversion hour holding the click dirty. | `202-config/Report/RollupDirty.php` (`rewriteNeedsMark()`, `hotPathRewriteNeedsMark()`); `202-config/Attribution/AttributionRollup.php` (`fence()`, `advance()`, `rebuildRows()`, the young rule in `buildHours()`); `202-config/Click/MysqlClickRepository.php` (`recordExitLocked()`, `recordPageValues()`) | `COUNTEREXAMPLE`, fixed. Now `PROVED-MODEL` (z3, no bound on the commit delay), tied to the code by an integration test of both lock orders and a unit test of the bound. Premises not proved: one clock for web servers and worker that does not run back; no older row of the click. | `tests/proofs/rollup/hot_path_seal.py`; `HotPathRewriteAgainstABuildIntegrationTest`; `RollupPlanTest::testAHotPathRewriteMarksAnythingItCannotShowIsYoung`. See "ROLLUP-09" below. |
| ROLLUP-10 | For every breakdown dimension (all 31): every table its join names is joined by equality on columns that are, alone, a unique key of that table, so one `202_dataengine` row matches at most one row of each. | `api/v3/Controllers/ReportsController.php:73` (`BREAKDOWNS`), `:828` (`dimensionJoin()`) | `PROVED-EXHAUSTIVE` over the 31 dimensions, on the schema the installer makes. An install whose upgrade left other keys is not covered. | `BreakdownRowsAndPagesIntegrationTest::testEveryBreakdownJoinsEachTableOnOneOfItsUniqueKeys` |
| ROLLUP-11 | For every account, dimension, sort column, direction and page size 1..6: the pages read by `offset` until `truncated` is false are the unpaged list in the same order, each group id once. | `ReportsController.php:620` (`ORDER BY <metric>, <id>`) | `TESTED`: 60 requests a run over fixed rows with ties in every metric. Argument beside it: the order's last key is the group's id, which ROLLUP-10 makes unique per group. | `BreakdownRowsAndPagesIntegrationTest::testPagesOfAnySizeWalkEveryGroupOnceAndCountTheAccountsClicks` |
| ROLLUP-12 | For the same requests: each group's `total_clicks` is the clicks of the account's rows whose dimension value is a lookup row the account may read (its own, for an account-owned dimension), counted independently in PHP; rows naming the other account's campaign or source, NULL or 0 are in no group; and the groups' clicks never exceed the summary's. | `ReportsController.php:199` (`ACCOUNT_DIMENSIONS`), `:1364` (`filtered()`) | `TESTED`: the same 60 requests, two accounts, four dimensions. | same test |
| ROLLUP-13 | For two id filters given in either order: the breakdown is identical, and equals the count made in PHP. | `api/v3/Support/ReportFilter.php:283` (`apply()`), which appends conditions and binds in one fixed order | `TESTED`: 60 requests a run. | `BreakdownRowsAndPagesIntegrationTest::testFiltersAnswerTheSameInEitherOrder` |
| ROLLUP-14 | For every range `[from, to]` whose ends are each on an hour, one second after or one second before, over fifty hours holding two UTC midnights, a built frontier and three marks (11,325 ranges): the plan's day rows, hour rows and exact second ranges tile the range, each second once; the hours read from the rollup are exactly the hours wholly inside the range, below the frontier and unmarked; and another account's mark changes nothing. | `202-config/Attribution/AttributionReports.php:1049` (`rollupPlan()`), `:1443` (`subtract()`) | `PROVED-EXHAUSTIVE` for those ranges and that state. The day dimension is not in the domain. | `RollupPlanCoversTheRangeIntegrationTest::testEveryRangeIsCutIntoDaysHoursAndExactSecondsWithNoOverlapAndNoGap` |
| ROLLUP-15 | For every non-empty set of eight consecutive hours (255 sets), given unsorted with a repeat: `RollupDirty::hourRuns()` writes marks whose hours are exactly the set, as runs that neither overlap nor touch, and answers the number of marks written. | `202-config/Report/RollupDirty.php:77` | `PROVED-EXHAUSTIVE` for the 255 sets. | `RollupPlanCoversTheRangeIntegrationTest::testHourRunsMarksExactlyTheHoursGivenForEverySetOfEight` |
| ROLLUP-16 | A cost change with its mark, committed by another connection at any point of a rebuild: when the rebuild ends the hour's summed cost is the committed cost or the hour is still marked, and the next rebuild sums the committed cost and leaves no mark. | `AttributionRollup.php` (`rebuildDirty()`, `rebuildRows()`, `consume()`) | `PROVED-EXHAUSTIVE` over every interleaving of the two connections' statements (the rebuild of one dirty hour, the writer's UPDATE, mark and COMMIT), with lock waits as steps, run against the real code on MariaDB 10.11: 364 schedules, none met a lock. Reductions, each a statement that commutes with every statement of the other connection: a plain read of the rebuild's transaction after its first (it reads that snapshot and takes no lock); the rebuild's writes to `202_attribution_rollup` and its fence on the state row (the writer neither reads nor locks them); the writer's UPDATE of the click (the rebuild reads clicks only plainly). Checked by planting a `consume()` that deletes marks it did not read: the explorer fails. Not in the domain: two rebuilds at once (the worker lock), MySQL 8 (the explorer needs a lock wait of 0). | `RollupRebuildLeavesLaterMarksIntegrationTest::testEveryScheduleOfTheTwoConnections` (`tests/Support/RollupSchedules.php`); `::testACostChangedAtAnyPointOfTheRebuildIsSummedOrStillMarked` (each clock read). |
| ROLLUP-17 | For every conversion, model and cohort, and every click dimension: the credit and revenue a breakdown sums over its rows equal its totals, for credits whose click has a row (a credit whose click was deleted stays in the totals only, by `ClickRetention`'s design); and every dimension counts the same clicks and cost, one row a click's latest second, the row `LatestVisit::orderBy()` puts first. Rollup and full computation agree. | `202-config/Click/LatestVisit.php` (`rowEach()`, `rowEachSecond()`); every sum in `AttributionRollup::buildHours()` and `AttributionReports` | `COUNTEREXAMPLE`, fixed. Now `TESTED`: 30 generated sequences a run (visits in shared seconds with different campaigns, sources, costs and bots, with and without a latest-visit record; one- and two-touch conversions under two models; rollup builds between), each checked over 11 dimensions × 2 models × 2 cohorts × rollup on and off. Fails on the old code (`credit: campaign … 200000000 is identical to 100000000`). | `BreakdownsSumToTheirTotalsIntegrationTest`; `ClickSumsReadOneRowEachTest` (structural). See "ROLLUP-17" below. |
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

## ROLLUP-09: an unmarked rewrite committed after a build

The redirect skipped its mark for a click under an hour old, and a build
left an hour clean unless it held a click younger than two hours by the
build's clock. Sound only if the redirect's transaction commits within an
hour of its decision, and nothing enforces that: PHP's
`max_execution_time` counts CPU time on Linux, not time spent waiting on
the database or stopped; `innodb_lock_wait_timeout` bounds one wait, not a
transaction; `wait_timeout` (eight hours by default) bounds idle time. And
at exactly one hour the rule failed by a second (`hotPathRewriteNeedsMark()`
did not mark a click exactly `HOT_PATH_SECONDS` old, which its comment said
it would).

Executed on the old code (the integration test's first case, with the
decision made as the old code made it): a redirect decided at a young
click and held its transaction open; the worker built nine hours later,
summed the conversion hour with the old campaign and left it clean; after
the redirect committed, the next run kept the old campaign
(`9 => 1.00000000` expected, `1 => 1.00000000` read). Impact: a wrong
attribution number for good. Reachable only through a redirect
transaction open more than an hour.

Fixed: the decision is made under a shared lock on the account's state row
(`RollupDirty::rewriteNeedsMark()`), and each build first takes that row's
exclusive lock in a transaction of its own, reads its clock F, and commits
(`AttributionRollup::fence()`), before the transaction that reads and sums.
A redirect either committed before the fence (the snapshot holds it) or
decided after it, so its click is younger than `HOT_PATH_SECONDS` at F, and
the build leaves every hour holding it dirty (young is now by F) and sums
none of its own hours (sealed is by F). `advance()` no longer locks the
state row at the start of its transaction: it moves the frontier with an
UPDATE that names the frontier it read, so a redirect waits for a commit,
never a build. The rollup's run waits a second for a lock at most (a
waiting exclusive lock queues the redirects behind it) and defers the
account. A click exactly an hour old is marked.

## ROLLUP-17: a credit on a click with two latest rows was summed twice

`LatestVisit::isLatest()` keeps every row of a click's latest second, and
two rows in one second (written before 1.9.79) are both latest. Every
attribution sum joined `202_clicks` with it, so a credit on such a click
was summed once a row in a breakdown by a click dimension, while the totals,
which do not join the click, summed it once. Executed on the old code: one
last-touch credit of 1 and 10.00000 on a click with two rows in its second
read 2 and 20.00000 under its campaign. The search found the other case on
the way: a click with no record of its latest visit and rows at two
seconds (a re-click the backfill has not reached) put a credit under both.

Fixed: every sum reads `LatestVisit::rowEach()` (one row a click, the row
`LatestVisit::of()` names) or, where it selects by time (the cost part),
`rowEachSecond()` (one row a click and second). Ties after the route are
broken by the row's own values, the same order `orderBy()` now uses, so
the rollup, the full computation and the single-click reads name the same
row. The cost part keeps counting a click with no record at each second it
has a row in range, as before (see below for what is left of that).

Existing sums are stale (CLAUDE.md #31) and which hours hold such a click
cannot be found without reading every click, so the 1.9.81 rung queues
every built hour of every account to be summed again in the background
(`AttributionRollup::markEveryBuiltHour()`, one row per account in the new
`202_attribution_rollup_resum`; a second run keeps an account's place). A
queued hour is not dirty: reports keep reading its summed rows, off only
where they were off before (the tied credits), and the worker sums the queue
again a day per transaction (`resumQueued()`, in every run after the dirty
hours and the frontier). The step makes the table itself before the rung's
reconcile; proved on MariaDB 10.11 against a database without it (two runs,
progress kept, an account never summed not queued, `information_schema`
COLUMNS and STATISTICS equal to a fresh install). Test:
`BreakdownsSumToTheirTotalsIntegrationTest::testTheUpgradeSumsEveryBuiltHourAgainInTheBackground`
(served from the rollup right after, nothing dirty; equal to the full
computation once the queue is done).

Swept: every other sum over clicks that read `isLatest()` reads one row of
each click too, each with a case of two rows in one second that fails on
the old code: the LTV acquisition breakdown (customers by first click, and
spend) and the four engagement views (`tests/Ltv/ReClickCountsOnceIntegrationTest`),
the redirector breakdown and the legacy API reports
(`tests/Report/ReClickCountsOnceIntegrationTest`), the Android install report
(`InstallReportIntegrationTest::testAnInstallOnAClickWithTwoRowsInOneSecondCountsOnce`)
and the fraud scoring's day count (`IpqsScoringIntegrationTest`). The ChatGPT
campaigns read counts `COUNT(DISTINCT c.click_id)`, which counts a click once
already; it reads one row as well, so a click is under one source.
`TrafficSourceOwners::withCounts()` counts `COUNT(DISTINCT)` of clicks and
conversions on a source's rows for an admin's repair, which is about rows,
and is left as it is. `ClickSumsReadOneRowEachTest` lists nothing and fails
on any sum that ANDs `isLatest()`; `ClickRowCountsTakeTheLatestVisitTest`'s
list of sums holding it in a variable lost those five.

A click with no record of its latest visit and rows at several seconds
counts at each second in the cost part (`rowEachSecond()`): counting it
once there would read every row of every click in range by `click_id`,
which probes every partition (the 1 s to 80 s that `isLatest()` exists to
avoid). The backfill does not guarantee the record: before 1.9.81 a click it
stepped over kept none. It now records the latest visit of a click it steps
over when that alone can be written (`ReClickBackfill::recordSteppedOver()`,
`ReClickBackfillIntegrationTest::testASteppedOverClickIsRecordedAtItsLatestVisit`,
which fails on the old code), so what remains counted at each second is a
click the walk has not reached yet, a click whose rows name two accounts
(left for the owner, CLAUDE.md #27), and a click whose record write itself
fails (logged).

`JourneyBuilder` reads `click_bot` of any latest row of a click (`DISTINCT`
keeps the touch once); with two rows of one second, one a bot, it can take a
touch the breakdowns count as a bot. The 202_dataengine rollup folds the two
rows by its key, the last written winning, which may be a different row from
`rowEach()`'s.

Measured on MariaDB 10.11 in this shared sandbox, 1,000,000 clicks and
last-touch conversions over 23 days, 1,000 clicks with a second row in their
second, one account, `202_clicks` not partitioned:

| Path | Before | After |
|------|--------|-------|
| Breakdown served by the rollup (campaign, source, keyword, country, day; whole and mid-hour edges) | | 0.01 to 0.16 s |
| Full computation (click cohort, or no rollup) | 8.9 to 13.0 s | 17.8 to 22.1 s |
| Right after the 1.9.81 upgrade (every hour queued; still served from the rollup) | | 0.04 to 0.24 s |
| Worker re-sum of the 576 queued hours | | 225 s, in budgeted runs |

Before, the full computation also summed the 1,000 tied credits twice
(1,001,000 against totals of 1,000,000). The served path, the common one, is
inside the 2 s target. The full computation was past it before and is about
twice as slow now (the window over each range's rows); no form with the same
answers that avoids ranking the rows was found. After the upgrade the reports
keep rollup speed; once the worker has summed the queue, the rollup's answer
is the full computation's: the campaign and keyword breakdowns over 23 days,
mid-hour edges, compared equal (`==` over every row) after the re-sum.

## Merge note: ROLLUP-01 on top of `1.9.81-sm-dataengine-queues`

That branch moves every write of `202_dirty_hours` into
`Prosper202\DataEngine\DirtyHours`, with the states in `DirtyHourState`
(Queued `processed = 0`, Taken `processed <> 0`). It holds the same
protocol as the ROLLUP-01 fix here, so the fix is expressed there as
follows, and this branch's edits to `DataEngine::processDirtyHours()` and
`SubidBatch::markDirtyHours()` are dropped in favour of that branch's:

- The take is `DirtyHours::TAKE`, run by `DirtyHours::pass()` before the
  roll-up of the row: `UPDATE 202_dirty_hours SET processed = 1, deleted = 1
  WHERE id = ? AND processed = 0` (from-state Queued). A take that changes
  no row skips the range.
- The finish is `DirtyHours::FINISH`, after the roll-up: `DELETE FROM
  202_dirty_hours WHERE id = ? AND processed <> 0` (from-state Taken). A
  writer's queue in between put the row back to Queued, so the delete finds
  nothing and the row stays for the next pass: the case this branch's
  `DirtyHourArmedDuringThePassIntegrationTest` reproduces.
- Every writer's arm is `DirtyHours::queue()`/`queueRanges()` (the `QUEUE`
  upsert, `ON DUPLICATE KEY UPDATE processed = 0, deleted = 0`), which
  takes `ClickRollupSql::queueRetry()`, `RollupRefresh`, `CpcUpdate` and
  `SubidBatch` (whose `INSERT IGNORE` this branch also replaced).
- A row whose roll-up failed: there `pass()` puts it back with `REQUEUE`
  (`SET processed = 0, deleted = 0 WHERE processed <> 0`) when the roll-up
  throws and at the start of every pass, under `QueueLock`; this branch's
  read of `processed != 1 OR deleted = 1` goes.
- Tests: `DirtyHourArmedDuringThePassIntegrationTest` drives
  `processDirtyHours()` and should pass unchanged there; run it.
  `DirtyHourWritersArmTheRowTest` reads each writer's own statement text,
  which there is a call to `DirtyHours`: keep that branch's
  `QueueStatesHaveOneWriterTest` and drop this one, or point it at
  `DirtyHours::QUEUE`. The entry for the pass's two writes in
  `AccountScopedWriteTest` is that branch's.
- The model `tests/proofs/rollup/dirty_hours_model.py` is of this protocol
  (take, finish while taken, arm on queue) and holds for that code.
