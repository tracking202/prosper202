# The traffic-source notification outbox: what must hold over sequences and schedules

The lifecycle is `Prosper202\Notifications\NotificationStatus` (pending,
sent, failed, cancelled, suppressed, withheld), written only by
`NotificationOutbox` (`202_notification_pending`). The tests are in
`tests/Notifications/Sequences/` and are `@group integration`: CI runs them
where it runs the other integration suites (`tests/integration-suites.php`),
against MySQL 8.0; here they ran against MariaDB 10.11.

```
P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_USER=… P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> \
  php phpunit-9.phar --group integration --bootstrap vendor/autoload.php tests/Notifications/Sequences/<File>.php
```

| Evidence | What it is |
|---|---|
| `OutboxFacts` | The rules of one moment and of a change, asked of the table itself before and after. |
| The world | Click 100's traffic source has three places a postback goes: A and B (one pixel's two URLs, each with a correction URL) and C (a second pixel, none). Every URL carries the conversion, the kind and the value, so what a network holds is read from the URLs fetched. |
| SEQ | `OutboxSequencesIntegrationTest::testSequencesOfAnnouncementsAmendmentsAndRunsKeepTheOutboxLawful`: 150 generated sequences of up to 30 steps over two outcomes. A step is one transaction of the sink's calls as the goal engine or the operator makes it (announce; replace = `queueReached` + `onReplaced` + `onAnnouncedBefore`; retire, and retire again; revive; write anew after a retirement), a visitor's consent refused, a worker's run (`sendDue()`, also for given conversions) against networks that deliver, fail, give no answer, refuse, or take the worker down in the fetch, and "run dry" (every network answers until nothing waits). Run once more with `P202_PROPERTY_RUNS=12` (1,800 sequences): no further counterexample. |
| EXH | The four `…FromEveryStoredState…` tests of the same file: a row forced into each of 7 stored statuses (the six cases and `sending`, which no case names) × never tried, tried once, tried 8 times; then a retirement or a replacement (42 members), a revival by the retraction's state (21) and by the reached's (21), a worker's run against each of 5 answers (105). |
| SCHED | `OutboxInterleavingsIntegrationTest`: every schedule of two actors on one outcome at one place, on two real connections, each actor cut at its writes to the outbox, at its commit and at the fetch (`tests/Support/RowSchedules.php`). A worker's run is at most 4 segments (5 where it may go on to a second row), a retirement 3, a replacement or revival at most 5. A schedule in which one actor would wait for the other's row lock is counted as blocked and not checked: it is the schedule in which the holder went first, which is explored. |

Only sequences the callers can make are generated: `onRevived()` for a row
retired with nothing in its place, `onAnnouncedBefore()` in the transaction
that queued the new row. PROVED-MODEL here means the explorer ran the real
code for every schedule inside the stated bound; nothing is claimed beyond
two actors, one outcome, one place and those cuts.

| Id | The rule | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| SEQB-NO-01 | After any call of the sink or run of the worker, a row's status is unchanged or a move `NotificationStatus::next()` lists. | `NotificationOutbox::move()`, `cancelUnsentReached()`, the claim and the three marks of `sendDue()`, the restore of `onRevived()` | PROVED-EXHAUSTIVE for one operation from every stored state (EXH, 189 members); TESTED for sequences (SEQ); PROVED-MODEL for two actors (SCHED) | `OutboxFacts::between()` |
| SEQB-NO-02 | A row that is sent or withheld is never written again: every column is as it was. A failed row is written only to say `sent` (SEQB-NO-15). | `mayHaveGoneOut()` and `reachedOnRetirement()` read these rows long after | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` "that state is final" |
| SEQB-NO-03 | A row whose stored status no case names is written by no operation, and a retirement reads it as one that may have gone out (an amendment is recorded). | `NotificationOutbox::statusOf()` | PROVED-EXHAUSTIVE (the `sending` members of EXH) | EXH |
| SEQB-NO-04 | `sent_at IS NOT NULL` exactly when `status = 'sent'`. | Reports of what was sent and when | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::now()` |
| SEQB-NO-05 | `attempts` never falls and rises only by 1, by a claim, on a pending row. Nothing resets it. | The claim is the compare-and-set on `attempts`; `mayHaveGoneOut($attempts)` | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-06 | `next_attempt_at` never comes nearer, and a claimed row still waiting is due at least 60 seconds after its claim. | `sendEndsBy()` reads when a send began from it | TESTED (SEQ; EXH) | `OutboxFacts::between()`; SEQ "due again inside the first backoff" |
| SEQB-NO-07 | A row's account, conversion, pixel, destination, kind, generation, URL and `created_at` never change, and the outbox deletes no row. | A retry resends the URL resolved when the transaction decided | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-08 | A row is created pending, suppressed or withheld, untried; one created and stopped in the same transaction (a replacement's `reached` where its predecessor was heard) is first seen cancelled. | `NotificationOutbox::insert()` | TESTED (SEQ); PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-09 | At one (conversion, pixel, destination, kind) the generations are 0, 1, 2 … in the order recorded, and a `reached` has generation 0. | `amend()` takes `MAX(generation) + 1` | TESTED (SEQ). The uniqueness half is ALREADY-HELD by `UNIQUE KEY conv_destination_kind`. | `OutboxFacts::now()` |
| SEQB-NO-10 | A `reached` is never suppressed; a retraction is never withheld; a row with no URL is suppressed or was suppressed and then stopped, and was never tried; a `reached` is cancelled after a try only by a later amendment of its outcome at its place (its reason is `NotificationOutbox::SUPERSEDED`); a sent or failed row has a try counted. | `onRevived()` queues a cancelled `reached` again only at `attempts = 0`; `reachedOnRetirement()` reads a cancelled row as one that never went out | TESTED (SEQ; SCHED after every segment) | `OutboxFacts::now()` |
| SEQB-NO-11 | In one run: every fetch is the URL of one row the run claimed, and every claim is one fetch; the row was pending and due; at most `limit` fetches; a network that gave no answer is not asked again; only rows of the conversions the run was given. | `NotificationOutbox::sendDue()` | TESTED (SEQ); PROVED-EXHAUSTIVE for one run from every stored state (EXH, 105) | SEQ `rules()` |
| SEQB-NO-12 | A run's `sent`, `failed`, `withheld` are the rows it moved there and `retrying` the rows it claimed that still wait; a row ends as its fetch was answered (CLAUDE.md #13). | The cron's report | TESTED (SEQ); PROVED-EXHAUSTIVE (EXH); PROVED-MODEL | SEQ `rules()`; SCHED |
| SEQB-NO-13 | No `reached` and no `correction` is fetched for a conversion whose visitor refused consent; a retraction still is. | `AdPlatformConsent` in `sendDue()` | TESTED (SEQ) | SEQ "whose visitor refused consent" |
| SEQB-NO-14 | At one place, what a network is told about one outcome arrives in the order it was recorded: the last word it hears is the latest one. A queued amendment stops every earlier message of its outcome still waiting at its place, in its transaction, and is not due while one already being sent may still be out. | The class comment: "A traffic source is told about an outcome once"; a correction or retraction is recorded to change what an earlier row said | COUNTEREXAMPLE, fixed. PROVED-MODEL after the fix: SCHED `testTheLastWordANetworkHearsIsTheLatestRecorded` (3 answers × retire or replace × the `reached` untried or retrying × the amendment at the worker's moment or later: 24 cases, every schedule up to 4 + 6 segments, then every later run until nothing waits); after every segment of every SCHED test, no row recorded after a message whose fetch is out is due (`afterStep()`). TESTED (SEQ: delivered rows land in the order recorded, and `heldIsTheLedgers()` asks its rule at every place, the carve-out removed). | See "Counterexamples"; `OutboxFacts::now()` |
| SEQB-NO-15 | A fetch the network took is a row that says `sent`. | The mark of `sendDue()` after a delivery | COUNTEREXAMPLE, fixed (owner, 2026-12-01: `failed` may become `sent`, as destinations allow). PROVED-MODEL after the fix (9 answer pairs) | SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt`; `NotificationStatusTest` |
| SEQB-NO-16 | A network is told `reached` at most once for one outcome, whatever replaced, retired, revived or rewrote it. | `onReplaced()`, `onAnnouncedBefore()`, `onRevived()` | TESTED (SEQ, 150 sequences and the 1,800 of the deeper run) | SEQ "was told `reached` twice" |
| SEQB-NO-17 | When the outbox has run dry, each network holds the value of the ledger row that counts for each outcome (0 or nothing when none does). Asked at each place where no row ended failed, withheld or suppressed. | The purpose of corrections and retractions | TESTED (SEQ) | SEQ `heldIsTheLedgers()` |
| SEQB-NO-18 | Of two runs at one moment, exactly one fetches a row's URL, the row ends as that fetch did, and the other run answers for nothing. | The claim in `sendDue()` | PROVED-MODEL (9 answer pairs, up to 70 schedules each) | SCHED `testExactlyOneOfTwoWorkersSendsANotification` |
| SEQB-NO-19 | Two runs a backoff apart, the first one's fetch still out: each fetch goes out under its own claim, every counted try is one fetch, and the row is failed exactly when a run says it failed it. | `move()` compares the attempt count | PROVED-MODEL (9 answer pairs) | SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt` |
| SEQB-NO-20 | An outcome retired while a worker may be sending its `reached`: the row is cancelled unsent and nothing else is recorded, or it was fetched and exactly one retraction is recorded, which stops the `reached` if it still waits. Never both, never neither. | `onReplaced()` reads `FOR UPDATE` and moves by state and attempt count | PROVED-MODEL (3 answers) | SCHED `testAnOutcomeRetiredUnderAWorker` |
| SEQB-NO-21 | An outcome replaced while a worker may be sending its `reached`: the old row is cancelled unsent and the replacement's `reached` waits, or the old row was fetched, the replacement's `reached` is cancelled and exactly one correction is recorded. | `onReplaced()`, `onAnnouncedBefore()` | PROVED-MODEL (3 answers) | SCHED `testAnOutcomeReplacedUnderAWorker` |
| SEQB-NO-22 | An outcome revived while a worker retries its retraction: the retraction is stopped, or says sent when its fetch was delivered; one correction restores the value; and the correction is not due while the retraction's fetch is still out. | `onRevived()`, `sendEndsBy()` | PROVED-MODEL (3 answers; the due time asked after every segment); the due time is PROVED-EXHAUSTIVE over the retraction's 21 stored states (EXH) | SCHED `testAnOutcomeRevivedUnderAWorkerRetryingItsRetraction`; EXH `testRevivingAnOutcomeFromEveryStoredStateOfItsRetraction` |
| SEQB-NO-23 | An outcome retired twice (the operator's delete and the engine) is retracted once. | `openRetractions()` | PROVED-MODEL (two retirements at once: 2 schedules run, the rest blocked on the first one's lock); TESTED (SEQ retires again) | SCHED `testAnOutcomeRetiredTwiceAtOnceIsRetractedOnce` |
| SEQB-NO-24 | What a retirement does with a `reached` row is what `reachedOnRetirement()` says of its state and attempts, and what `retirementCountsSql()` counted beforehand: cancelled where it waited untried, an amendment where it may have gone out, nothing where it was cancelled or withheld untried. | `onReplaced()`; the delete and upload-undo previews count with the SQL | PROVED-EXHAUSTIVE (7 statuses × 3 attempt counts × retire, replace). The SQL against the PHP for the six cases is ALREADY-HELD by `NotificationStatusIntegrationTest::testTheSqlCountOfARetirementIsThePhpDecision`. | EXH `testRetiringAnOutcomeFromEveryStoredStateOfItsReached` |
| SEQB-NO-25 | A revival queues a `reached` again only when it was stopped before any try and nothing else stands at its place; otherwise it writes no `reached`. | `onRevived()` | PROVED-EXHAUSTIVE (21 stored states); TESTED | EXH `testRevivingAnOutcomeFromEveryStoredStateOfItsReached` |
| SEQB-NO-26 | A row is fetched at most `MAX_ATTEMPTS` (8) times, and a ninth time only when a worker died in the eighth fetch. | `sendDue()` fails a row at `attempts >= MAX_ATTEMPTS` after the fetch | ACCEPTED (owner, 2026-12-01): the bound is 9 fetches, the ninth only after a worker died in the eighth; failing at the claim would fail a row whose eighth fetch may have landed. TESTED (SEQ); PROVED-EXHAUSTIVE for one run from waiting with 8 tries counted (EXH: the ninth fetch is made and the row ends failed), which pins the bound | SEQ "waits with n tries counted"; EXH `testTheWorkersRunFromEveryStoredState` |
| SEQB-NO-27 | One transaction records at most one amendment of a conversion at a place. | `onAnnouncedBefore()` skips a place where `onReplaced()` has just recorded the correction | TESTED (SEQ); PROVED-MODEL (SEQB-NO-21 counts one) | SEQ "two amendments … were recorded at once" |

## Counterexamples

### SEQB-NO-14, fixed: an earlier word landed after a later one

Each row was sent on its own, with its own retries, and no amendment stopped
or waited for the rows it amends: a row recorded earlier whose fetch failed
once was retried after a row recorded later had been delivered, and the
network ended with the older word. Executed against the code before the fix,
one place:

```
a conversion worth 4.00 is recorded; its postback fails once
   network failed https://a.example/r?conv=1000&v=4.00
the operator deletes the conversion (onReplaced(1000, null))
   network TOOK   https://a.example/fix?conv=1000&v=0.00&k=retraction&prev=4.00
   network TOOK   https://a.example/r?conv=1000&v=4.00
```

and a retired outcome's retrying correction landed after its retraction the
same way. The traffic source counted, and optimised on, a conversion or a
value Prosper202 no longer held.

Fix (owner, 2026-12-01): `NotificationOutbox::supersede()`, run by `amend()`
for every amendment that is queued (one with a correction URL): it reads the
outcome's rows at the place `FOR UPDATE` (the amended conversion, the one it
amends, and for `onAnnouncedBefore()` every prior row) and cancels each that
is pending, tried or not, with the reason `SUPERSEDED`; a worker's claim of
one waits for the commit and then finds it cancelled. A row pending or
cancelled with a try counted may have a fetch out: the amendment is not due
before `sendEndsBy()` of each, so it follows that fetch. A suppressed
amendment (no correction URL) stops nothing: nothing would replace what it
stopped.

One consequence is handled with it: a revival used to cancel an unsent
retraction because "the network still holds its value", which is no longer
true when that retraction stopped the message before it. `onRevived()` now
cancels it only when the message recorded before it at the place was
delivered (`heardBefore()`); otherwise it records a correction (previous
value 0), which stops the retraction.

Reproduced before the fix by SEQ (`heldIsTheLedgers()`, which counted the
places where a sent row was overtaken). After it, the carve-out is gone and
SEQ asserts the delivered rows land in the order recorded; SCHED
`testTheLastWordANetworkHearsIsTheLatestRecorded` asserts the rule over
every schedule. Planting `supersede()` as a no-op fails that test (and
`OutboxFacts::now()`); planting it without the wait for a fetch out fails it
with "retraction … is due while worker's fetch of …, recorded before it, is
still out".

Accepted with the fix: where a replaced outcome's retrying `reached` is
stopped, a network that never took it is sent a correction of a conversion it
did not hear of; the correction carries the value it should hold.

### SEQB-NO-15, fixed: a delivery after another run failed the row

Two runs a backoff apart, the first one's fetch still out; the later run is
refused and marks the row `failed`; the first run's fetch is then delivered.
`sent` could be written only over `pending` and `cancelled`, so the row
stayed `failed` while the network held the postback. Unreachable while a
fetch ends inside the first backoff (`PostbackSender::TIMEOUT` is 10 seconds,
the backoff 60). Fix: `NotificationStatus::Failed => [Sent]`; the delivered
write names its sources by `whereMayMoveTo()`, so it now writes `sent` over
`failed`. SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt` asserted the
old behaviour for the pair "delivered, refused" and now asserts `sent`.

## Decisions for the owner

None open.

## What was planted

Each defect was planted in `NotificationOutbox` or `NotificationStatus`
(backed up, `cmp`'d, restored) and the named test failed.

| Planted | Failed |
|---|---|
| the claim without comparing the attempt count | SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt` |
| `sent` written over any state | SCHED (a failed row was written) |
| `move()` without comparing the attempt count | SCHED (a failure written under a claim no longer the row's) |
| `supersede()` doing nothing | SCHED `testTheLastWordANetworkHearsIsTheLatestRecorded`; `OutboxFacts::now()` |
| `supersede()` without waiting for a fetch out | SCHED `testTheLastWordANetworkHearsIsTheLatestRecorded` ("due while … still out") |
| a retirement cancelling a tried `reached` | EXH retire; SCHED retire and replace |
| a second retirement recording a second retraction | SEQ; SCHED `testAnOutcomeRetiredTwiceAtOnceIsRetractedOnce` |
| a revival answering an unsent retraction with a correction | EXH revive |
| a revival's correction due at once | EXH revive; SCHED revive |
| a retraction withheld for consent | SEQ |
| consent not asked | SEQ |
| a failure's reason marked on a row in any state | SCHED |
| `failed` counted without the row written | SCHED |
| no fail at the eighth try | EXH run |
| a silent network asked again | SEQ |
| `onAnnouncedBefore()` recording a second correction | SEQ; SCHED replace |
| a revival queuing a tried `reached` again | EXH revive; SEQ |
| `sent_at` not written | SEQ; EXH run |
| a claimed row due at once | SEQ; EXH run |
| the SQL count reading a cancelled row as retracted | EXH retire |

Two planted changes were not caught, and no sequence the callers can make
tells them apart from the code as it is:
`cancelUnsentReached()` without `attempts = 0` (it is only ever called for a
`reached` queued in the same transaction), and `onRevived()` queuing a
cancelled `reached` again although a correction stands beside it (a row is
revived only after a retirement, which records a retraction after any
correction, so that branch is not reached with one).
