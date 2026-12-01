# Invariants: the data engine's two queues under sequences and two actors

Scope: `Prosper202\DataEngine\RebuildWindows` with `RebuildWindowState`
(202_dataengine_job), `DirtyHours` with `DirtyHourState` (202_dirty_hours),
and `QueueLock` (GET_LOCK). The tests that hold each state table and each
writer on its own are `QueueStatesTest`, `QueueStatesHaveOneWriterTest`,
`RebuildWindowsIntegrationTest` and `DirtyHoursQueueIntegrationTest`; this
catalogue is about sequences of operations and two runs at once. Verdict
words: PROVED-EXHAUSTIVE, PROVED-MODEL, PROVED-ARGUMENT, TESTED,
COUNTEREXAMPLE, ALREADY-HELD, UNDECIDED.

No counterexample was found in this scope. SEQC-D04 was decided after the first pass (it holds).

How to run what is cited (`@group integration`, a scratch database named by
`P202_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASS`, `_NAME`; one file a run):

```
php phpunit-9.phar --no-logging --no-coverage --group integration --bootstrap vendor/autoload.php \
    tests/DataEngine/RebuildWindowsSequencesIntegrationTest.php
```

`P202_SHOW_SCHEDULES=1` prints, per exploration, how many schedules ran.
`P202_PROPERTY_SEED` replays a failing sequence; `P202_PROPERTY_RUNS`
multiplies the number generated.

## How the three kinds of evidence are made

- **Sequences** (`Property::forAllSequences`): generated lists of every
  operation the owner exposes, by two runs on two real connections, with a
  statement refused (errno 1205, the connection lives) or the connection
  ended by the server (KILL, as when the process dies) at a drawn statement.
  After each operation the table and the server's locks are compared with a
  model kept beside them: the enum's `next()` and who holds what. A sequence
  is TESTED, not proved.
- **Two actors** (`Tests\Support\StatementSchedules`): each actor is a real
  operation in a Fiber on its own connection (`SteppedMysqli`), stopped
  before every statement it sends except `SELECT DATABASE()`, which reads
  nothing another actor writes. The explorer runs every order of the two
  actors' statements, depth first, from a fresh table each time. GET_LOCK is
  per connection, so the two contend for real. A statement that meets the
  other's row lock is rolled back by the server and sent again once the
  other has let its locks go. This is PROVED-MODEL for the stated actors and
  rows; the model is the code itself, so there is nothing to tie.
  What it does not show: an order inside one statement, three actors, and a
  connection lost between two statements of an actor that then goes on
  (covered by the sequences' injected failures, one actor at a time).
- **Exhaustion** (`Property::exhaust`): every operation from a row forced
  into every pair of flags its two columns were given.

Run on MariaDB 10.11 and on MySQL 8.0.46, with the same schedules on both.
MySQL waits a second for a lock where MariaDB answers at once, so there a
statement is not sent where the actors, standing at the same statements,
were already seen to wait. That shortcut could be wrong where a statement's
locks depend on the order the actors came by; on MariaDB the statement is
sent all the same and a wait foreseen wrongly fails the run. None was.

## Rebuild windows (202_dataengine_job)

### SEQC-W01 A row's flags name exactly one state, whatever they are
For every `processing`, `processed` in {-1, 0, 1, 2} (the columns are
TINYINT NOT NULL; no writer leaves anything but 0,0 / 1,0 / 0,1), exactly
one of the three `RebuildWindowState::condition()` clauses matches the row,
and it is the state `ofRow()` answers. Relied on by every statement of
`RebuildWindows` (`RebuildWindows.php:26-36`) and by
`SystemController`'s status. A NULL flag is refused by `ofRow()`.
Verdict: PROVED-EXHAUSTIVE (16 pairs).
Evidence: `RebuildWindowsSequencesIntegrationTest::testEveryOperationFromEveryPairOfFlags`.

### SEQC-W02 Every operation from every pair of flags does what the table says or nothing
For each of the 16 pairs and each of: take with the lock free, complete and
release without and with the lock, take while another connection holds the
lock, take after the holder's connection was ended: a completed row is
never written; a row that is not completed is taken (flags 1,0) exactly
when no live connection holds its lock; complete and release write exactly
a processing row and only for the connection that holds the lock; the lock
is gone after either.
Verdict: PROVED-EXHAUSTIVE (80 pairs of flags and operation).
Evidence: the same test.

### SEQC-W03 A window is in one run's hands at a time
For every sequence of queue, take, complete, release and die by two runs:
the window `take()` hands a run is not handed to another until that run has
completed or released it or its connection has ended; `take()` never hands
a run a window it already holds (`QueueLock::tryTake()` refuses the
connection's own lock, `QueueLock.php:41-49`).
Verdict: PROVED-MODEL for two runs and one window whose rows start pending,
processing (a claim left by a dead run), pending+processing, and
completed+pending: 294 schedules each, every one ending with exactly one
run having taken the window, both answers true and every row completed.
TESTED for sequences (200 sequences of up to 16 operations over three
windows a run, model compared after each).
Evidence: `testExactlyOneOfTwoRunsTakesAWindowUnderEverySchedule`,
`testEveryRuleHoldsAfterEveryOperationOfASequence`.

### SEQC-W04 A status change is a listed move and a completed row is never written again
After every operation of a sequence, each row's state is the one it had or
one `RebuildWindowState::next()` lists from it; the number of completed
rows of a window never falls; no row is deleted and none appears that was
not queued.
Verdict: TESTED (the same 200 sequences); PROVED-EXHAUSTIVE per single
operation by SEQC-W02.

### SEQC-W05 An answer says what was written
`take()` answers the earliest window with an unfinished row that no live
connection holds, or null; `complete()` and `release()` answer true exactly
when they moved a processing row of a window this connection holds. When a
statement is refused or the connection dies part way, the run holds no
window it was not handed, no other run loses one, a window handed is
processing and locked, and a true answer left no processing row.
Verdict: TESTED (sequences, a failure injected into one operation in four
at statements 1 to 9).

### SEQC-W06 No window is lost: once the runs are gone, the next run completes every row queued
After any prefix of any sequence, if no connection holds a window, a new
run that takes and completes until `take()` answers null leaves every row
ever queued completed and `anyUnfinished()` false. A claim left processing
by a run that died or failed is released and taken again by the next
`take()` (`RebuildWindows.php:74-80`).
Verdict: TESTED (100 sequences of up to 12 operations, the drain run after
every operation inside a transaction that is rolled back).
Evidence: `testOnceTheRunsAreGoneEveryWindowIsTakenAndCompleted`.

### SEQC-W07 A failed rebuild releases its window to the next run
Two runs, one whose rebuild fails (it releases) and one that looks twice:
the window ends completed exactly when the second run took it, pending
otherwise, never processing, and no lock is left.
Verdict: PROVED-MODEL (1235 schedules).
Evidence: `testAWindowReleasedByARunWhoseRebuildFailedIsTakenByTheOther`.

### SEQC-W08 A window queued again while it is rebuilt is rebuilt again
A run that takes and completes a window while a writer queues the same
bounds: when the queue lands after the run was handed the window, the new
row is still pending at the end (the rebuild may have read before the
change); `COMPLETE` marks only the rows that were processing.
Verdict: PROVED-MODEL (45 schedules).
Evidence: `testAWindowQueuedAgainWhileItIsRebuiltIsRebuiltAgain`.

## Dirty hours (202_dirty_hours)

### SEQC-D01 A row's flags name exactly one state
For `processed`, `deleted` in {0, 1} (BIT(1) NOT NULL), exactly one of
`DirtyHourState::condition()` matches, the one `ofRow()` answers;
`processed` decides.
Verdict: PROVED-EXHAUSTIVE (4 pairs).
Evidence: `DirtyHoursSequencesIntegrationTest::testEveryOperationFromEveryPairOfFlags`.

### SEQC-D02 Every operation from every pair of flags
For each of the 4 pairs and each of: queue; a pass; a pass whose roll-up
throws; a pass during whose roll-up a writer queues the range again; a pass
while a writer's open transaction holds the row, then commits or rolls
back; a pass while another connection holds the queue's lock; a pass after
the lock's holder died. Queue leaves 0,0. A pass with the lock rolls the
range up once and deletes it, whatever its flags were. A roll-up that
throws leaves 0,0 and the caller hears the roll-up's own failure. A range
queued during its roll-up is left 0,0 and counted `queued_again`. A row a
writer holds is not deleted: the pass throws a lock error and the row is
0,0 (committed) or 1,1 (rolled back). Without the lock nothing is touched.
Verdict: PROVED-EXHAUSTIVE (32 pairs of flags and operation).
Evidence: the same test.

### SEQC-D03 No queued change is lost
Let a change be one call of `DirtyHours::queue()` for a range, and say a
roll-up covers it when `$rollUp` was called for that range after the change
was visible and returned. For every sequence of writers and passes, at
every moment: a range with a change that no roll-up covers has a row.
Relied on by every writer that queues instead of rolling up
(`CpcUpdate::queueRollup`, `SubidBatch::markDirtyHours`, `RollupRefresh`,
`ClickRollupSql::queueRetry`).
Verdict: TESTED for sequences (250 sequences of up to 14 operations over
three ranges; a pass's roll-ups succeed, throw, have the range or another
queued meanwhile, have a second pass start, have a writer hold the row, or
the process dies; a statement refused or the connection ended in one pass
in four at statements 1 to 12). PROVED-MODEL for a pass and a writer of one
statement or of a transaction, over a queued, a taken and a missing row and
a second range: 36, 219, 36, 36, 290 and 106 schedules, the change's place
in the order read from a log the actors write.
Evidence: `testNoQueuedChangeIsLostAndEveryAnswerIsTrueAfterEveryOperationOfASequence`,
`testAChangeQueuedWhileAPassRunsIsRolledUpOrStillQueuedUnderEverySchedule`.

### SEQC-D04 The writers queue no earlier than their change is visible
SEQC-D03 is about the queue; it holds for the reports only if each writer's
`queue()` is in the transaction that changes the clicks, or after it
committed. A range queued before its change could be taken, rolled up and
deleted first.
Verdict: DECIDED, holds. PROVED-MODEL for `TrafficSourceOwners::repair()`
and `split()` (the two writers that queue inside a transaction of many
statements) against the cron job's pass, whose roll-up of each range reads
the change from its own connection: in every schedule the roll-up reads
the change (106 and 631 schedules). PROVED-ARGUMENT for every site:
1. Every site queues through a Connection on the mysqli handle that made
   the change, and after the change in program order. Read at each site,
   and held by `DirtyHoursWritersAreListedTest`, which lists every site
   (a `new DirtyHours` or `RollupRefresh::account()`/`campaign()`, read from
   tokens, every spelling planted in `testTheScanReadsEverySpelling`) with
   where its change is: `CpcUpdate::queueRollup()` inside the transaction of
   the writes; `TrafficSourceOwners::repair()` and `split()` inside theirs;
   `SubidBatch::markDirtyHours()`, `CampaignsController`,
   `PpcAccountsController`, `ppc_accounts.php` and `aff_campaigns.php` after
   the change committed on the same handle; `ClickRollupSql::queueRetry()`
   on the caller's handle after the click's rollup failed;
   `class-dataengine.php` is the pass.
2. On one handle a row written in a transaction is visible to another
   connection no earlier than that transaction's commit, and a statement
   after a commit is later than it. Executed: the two explorations above,
   and `testAChangeQueuedWhileAPassRunsIsRolledUpOrStillQueuedUnderEverySchedule`.
A new site fails the listing test until it is reviewed and listed.
Evidence: `TrafficSourceOwnersQueueAfterTheirChangeIntegrationTest::testARepairQueuesNoEarlierThanItsMoveIsVisible`,
`::testASplitQueuesNoEarlierThanItsMoveIsVisible`;
`DirtyHoursWritersAreListedTest`. Planted: each of the two writers queuing
on a connection of its own (committed before the move) fails its test; an
unlisted site fails the listing test.

### SEQC-D05 One pass at a time, and each range rolled up once
Two passes over two queued ranges, over a range left taken by a dead pass
and a queued one, and over one range: no two roll-ups overlap, each range
is rolled up exactly once, the table is empty at the end and the pass that
rolled a range up is the one that counts it.
Verdict: PROVED-MODEL (104, 104 and 66 schedules).
Evidence: `testTwoPassesRollEachRangeUpOnceUnderEverySchedule`.

### SEQC-D06 A failed roll-up leaves its range for the next pass
A pass whose roll-up of a range throws, and another pass: at the end the
range has no row exactly when a roll-up of it finished, it is never left
taken, and the failing pass throws the roll-up's failure, or answers null
or zero counts when the other pass went first.
Verdict: PROVED-MODEL (85 schedules).
Evidence: `testAFailedRollUpLeavesItsRangeForTheNextPassUnderEverySchedule`.

### SEQC-D07 A row is left taken only by a pass that could not write, and the next pass queues it
After a pass that returned, or threw from a roll-up with its connection
alive, no row is taken. A row is left taken when the pass's connection
ended, or a writer that held the row rolled back. After any prefix of any
sequence, one more pass whose roll-ups work rolls up every row left, taken
or queued, once, in the order queued, and leaves the table empty.
Verdict: TESTED (the sequences of SEQC-D03, the extra pass run after every
operation in a transaction that is rolled back).

### SEQC-D08 A pass counts what it did
`rolled_up` is the rows the pass deleted and `queued_again` the ranges a
writer queued during their roll-up; their sum is the number of roll-ups
that returned. A pass that finds another holding the queue answers null and
touches nothing.
Verdict: TESTED (sequences); PROVED-EXHAUSTIVE per single operation
(SEQC-D02).

## The explorer

### SEQC-D09 A claim asks the whole of "due" (the DD-14 shape)
Of the destinations' queue it was found that a claim that compared only the
state it read let a second run take a row put back with a later due time.
Here: neither queue has a due time. A dirty hour is due exactly while it
is Queued, and the pass's TAKE asks `IS_QUEUED`, the predicate its read
selected by. A rebuild window is due exactly while it is not completed;
`take()` holds the window's lock, puts back a claim left by a dead run,
and CLAIM asks `IS_PENDING`. No column defers a row (the state columns are
written only by the owners, `QueueStatesHaveOneWriterTest`), so no row can
be put back "not yet due".
Verdict: PROVED-ARGUMENT (premises: the statements as read, and the
one-writer test named); the claims under every schedule of two runs are
SEQC-D05 and SEQC-W*.

### SEQC-X01 StatementSchedules runs every order and finds a race it is given
Two actors that read a counter and write it one higher lose an update under
some schedule and under none when the read locks; a statement that met a
lock is sent again when the lock is gone; a broken rule is reported with
its schedule; more schedules than the bound is a failure, not a pass.
Verdict: ALREADY-HELD by `Tests\Support\StatementSchedulesTest` (added with
these tests).

## Checked by planting

Each of these was planted in the owner (file backed up, restored and
compared after) and the named test failed: `take()` ignoring the lock;
`take()` not releasing a stale claim; `complete()` not asking whose the
window is; `COMPLETE` marking pending rows; the lock handed to its own
holder twice; `finish()` keeping the lock; `FINISH` deleting a range queued
again; a pass ignoring the lock; a failed roll-up not queued again; a pass
not queuing what a dead pass left; the upsert leaving a taken range taken;
`TAKE` taking a row whatever its state.
