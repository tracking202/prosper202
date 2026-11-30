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
| SCHED | `OutboxInterleavingsIntegrationTest`: every schedule of two actors on one outcome at one place, on two real connections, each actor cut at its writes to the outbox, at its commit and at the fetch (`tests/Support/Interleavings.php`). A worker's run is at most 4 segments (5 where it may go on to a second row), a retirement 3, a replacement or revival at most 5. A schedule in which one actor would wait for the other's row lock is counted as blocked and not checked: it is the schedule in which the holder went first, which is explored. |

Only sequences the callers can make are generated: `onRevived()` for a row
retired with nothing in its place, `onAnnouncedBefore()` in the transaction
that queued the new row. PROVED-MODEL here means the explorer ran the real
code for every schedule inside the stated bound; nothing is claimed beyond
two actors, one outcome, one place and those cuts.

| Id | The rule | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| SEQB-NO-01 | After any call of the sink or run of the worker, a row's status is unchanged or a move `NotificationStatus::next()` lists. | `NotificationOutbox::move()`, `cancelUnsentReached()`, the claim and the three marks of `sendDue()`, the restore of `onRevived()` | PROVED-EXHAUSTIVE for one operation from every stored state (EXH, 189 members); TESTED for sequences (SEQ); PROVED-MODEL for two actors (SCHED) | `OutboxFacts::between()` |
| SEQB-NO-02 | A row that is sent, failed or withheld is never written again: every column is as it was. | `mayHaveGoneOut()` and `reachedOnRetirement()` read these rows long after | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` "that state is final" |
| SEQB-NO-03 | A row whose stored status no case names is written by no operation, and a retirement reads it as one that may have gone out (an amendment is recorded). | `NotificationOutbox::statusOf()` | PROVED-EXHAUSTIVE (the `sending` members of EXH) | EXH |
| SEQB-NO-04 | `sent_at IS NOT NULL` exactly when `status = 'sent'`. | Reports of what was sent and when | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::now()` |
| SEQB-NO-05 | `attempts` never falls and rises only by 1, by a claim, on a pending row. Nothing resets it. | The claim is the compare-and-set on `attempts`; `mayHaveGoneOut($attempts)` | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-06 | `next_attempt_at` never comes nearer, and a claimed row still waiting is due at least 60 seconds after its claim. | `sendEndsBy()` reads when a send began from it | TESTED (SEQ; EXH) | `OutboxFacts::between()`; SEQ "due again inside the first backoff" |
| SEQB-NO-07 | A row's account, conversion, pixel, destination, kind, generation, URL and `created_at` never change, and the outbox deletes no row. | A retry resends the URL resolved when the transaction decided | PROVED-EXHAUSTIVE (EXH); TESTED; PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-08 | A row is created pending, suppressed or withheld, untried; one created and stopped in the same transaction (a replacement's `reached` where its predecessor was heard) is first seen cancelled. | `NotificationOutbox::insert()` | TESTED (SEQ); PROVED-MODEL | `OutboxFacts::between()` |
| SEQB-NO-09 | At one (conversion, pixel, destination, kind) the generations are 0, 1, 2 … in the order recorded, and a `reached` has generation 0. | `amend()` takes `MAX(generation) + 1` | TESTED (SEQ). The uniqueness half is ALREADY-HELD by `UNIQUE KEY conv_destination_kind`. | `OutboxFacts::now()` |
| SEQB-NO-10 | A `reached` is never suppressed; a retraction is never withheld; a row with no URL is suppressed or was suppressed and then stopped, and was never tried; a `reached` is cancelled only before any try; a sent or failed row has a try counted. | `onRevived()` queues a cancelled `reached` again only at `attempts = 0`; `reachedOnRetirement()` reads a cancelled row as one that never went out | TESTED (SEQ; SCHED after every segment) | `OutboxFacts::now()` |
| SEQB-NO-11 | In one run: every fetch is the URL of one row the run claimed, and every claim is one fetch; the row was pending and due; at most `limit` fetches; a network that gave no answer is not asked again; only rows of the conversions the run was given. | `NotificationOutbox::sendDue()` | TESTED (SEQ); PROVED-EXHAUSTIVE for one run from every stored state (EXH, 105) | SEQ `rules()` |
| SEQB-NO-12 | A run's `sent`, `failed`, `withheld` are the rows it moved there and `retrying` the rows it claimed that still wait; a row ends as its fetch was answered (CLAUDE.md #13). | The cron's report | TESTED (SEQ); PROVED-EXHAUSTIVE (EXH); PROVED-MODEL but for SEQB-NO-15 | SEQ `rules()`; SCHED |
| SEQB-NO-13 | No `reached` and no `correction` is fetched for a conversion whose visitor refused consent; a retraction still is. | `AdPlatformConsent` in `sendDue()` | TESTED (SEQ) | SEQ "whose visitor refused consent" |
| SEQB-NO-14 | At one place, what a network is told about one outcome arrives in the order it was recorded: the last word it hears is the latest one. | The class comment: "A traffic source is told about an outcome once"; a correction or retraction is recorded to change what an earlier row said | COUNTEREXAMPLE, not fixed | See "Counterexamples" |
| SEQB-NO-15 | A fetch the network took is a row that says `sent`. | The mark of `sendDue()` after a delivery | COUNTEREXAMPLE, not fixed; unreachable while a fetch ends inside 60 seconds | See "Counterexamples" |
| SEQB-NO-16 | A network is told `reached` at most once for one outcome, whatever replaced, retired, revived or rewrote it. | `onReplaced()`, `onAnnouncedBefore()`, `onRevived()` | TESTED (SEQ, 150 sequences and the 1,800 of the deeper run) | SEQ "was told `reached` twice" |
| SEQB-NO-17 | When the outbox has run dry, each network holds the value of the ledger row that counts for each outcome (0 or nothing when none does). Asked at each place where no row ended failed, withheld or suppressed, and where SEQB-NO-14 was not met. | The purpose of corrections and retractions | TESTED (SEQ), with the carve-out named | SEQ `heldIsTheLedgers()` |
| SEQB-NO-18 | Of two runs at one moment, exactly one fetches a row's URL, the row ends as that fetch did, and the other run answers for nothing. | The claim in `sendDue()` | PROVED-MODEL (9 answer pairs, up to 70 schedules each) | SCHED `testExactlyOneOfTwoWorkersSendsANotification` |
| SEQB-NO-19 | Two runs a backoff apart, the first one's fetch still out: each fetch goes out under its own claim, every counted try is one fetch, and the row is failed exactly when a run says it failed it. | `move()` compares the attempt count | PROVED-MODEL (9 answer pairs) | SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt` |
| SEQB-NO-20 | An outcome retired while a worker may be sending its `reached`: the row is cancelled unsent and nothing else is recorded, or it was fetched and exactly one retraction is recorded. Never both, never neither. | `onReplaced()` reads `FOR UPDATE` and moves by state and attempt count | PROVED-MODEL (3 answers) | SCHED `testAnOutcomeRetiredUnderAWorker` |
| SEQB-NO-21 | An outcome replaced while a worker may be sending its `reached`: the old row is cancelled unsent and the replacement's `reached` waits, or the old row was fetched, the replacement's `reached` is cancelled and exactly one correction is recorded. | `onReplaced()`, `onAnnouncedBefore()` | PROVED-MODEL (3 answers) | SCHED `testAnOutcomeReplacedUnderAWorker` |
| SEQB-NO-22 | An outcome revived while a worker retries its retraction: the retraction is stopped, or says sent when its fetch was delivered; one correction restores the value; and the correction is not due while the retraction's fetch is still out. | `onRevived()`, `sendEndsBy()` | PROVED-MODEL (3 answers; the due time asked after every segment); the due time is PROVED-EXHAUSTIVE over the retraction's 21 stored states (EXH) | SCHED `testAnOutcomeRevivedUnderAWorkerRetryingItsRetraction`; EXH `testRevivingAnOutcomeFromEveryStoredStateOfItsRetraction` |
| SEQB-NO-23 | An outcome retired twice (the operator's delete and the engine) is retracted once. | `openRetractions()` | PROVED-MODEL (two retirements at once: 2 schedules run, the rest blocked on the first one's lock); TESTED (SEQ retires again) | SCHED `testAnOutcomeRetiredTwiceAtOnceIsRetractedOnce` |
| SEQB-NO-24 | What a retirement does with a `reached` row is what `reachedOnRetirement()` says of its state and attempts, and what `retirementCountsSql()` counted beforehand: cancelled where it waited untried, an amendment where it may have gone out, nothing where it was cancelled or withheld untried. | `onReplaced()`; the delete and upload-undo previews count with the SQL | PROVED-EXHAUSTIVE (7 statuses × 3 attempt counts × retire, replace). The SQL against the PHP for the six cases is ALREADY-HELD by `NotificationStatusIntegrationTest::testTheSqlCountOfARetirementIsThePhpDecision`. | EXH `testRetiringAnOutcomeFromEveryStoredStateOfItsReached` |
| SEQB-NO-25 | A revival queues a `reached` again only when it was stopped before any try and nothing else stands at its place; otherwise it writes no `reached`. | `onRevived()` | PROVED-EXHAUSTIVE (21 stored states); TESTED | EXH `testRevivingAnOutcomeFromEveryStoredStateOfItsReached` |
| SEQB-NO-26 | A row is fetched at most `MAX_ATTEMPTS` (8) times, and a ninth time only when a worker died in the eighth fetch. | `sendDue()` fails a row at `attempts >= MAX_ATTEMPTS` after the fetch | TESTED (SEQ); PROVED-EXHAUSTIVE for one run from waiting with 8 tries counted (EXH) | SEQ "waits with n tries counted" |
| SEQB-NO-27 | One transaction records at most one amendment of a conversion at a place. | `onAnnouncedBefore()` skips a place where `onReplaced()` has just recorded the correction | TESTED (SEQ); PROVED-MODEL (SEQB-NO-21 counts one) | SEQ "two amendments … were recorded at once" |

## Counterexamples

### SEQB-NO-14, not fixed: an earlier word lands after a later one

Each row is sent on its own, with its own retries. Nothing orders the rows
of one outcome at one place, so a row recorded earlier whose fetch failed
once is retried after a row recorded later has been delivered, and the
network ends with the older word. No amendment stops, or waits for, the row
it amends: a `reached` that is retrying keeps retrying after its retraction
is recorded, and a correction is never cancelled.

(a) A deleted conversion is announced after its retraction. Executed
against the real code, one place:

```
a conversion worth 4.00 is recorded; its postback fails once
   network failed https://a.example/r?conv=1000&v=4.00
run at +0s: {"sent":0,"failed":0,"retrying":1,"withheld":0}
the operator deletes the conversion (onReplaced(1000, null))
   row 1: reached of 1000 pending/1 due +60
   row 2: retraction of 1000 pending/0 due +10
   network TOOK   https://a.example/fix?conv=1000&v=0.00&k=retraction&prev=4.00
run at +20s: {"sent":1,"failed":0,"retrying":0,"withheld":0}
   network TOOK   https://a.example/r?conv=1000&v=4.00
run at +61s: {"sent":1,"failed":0,"retrying":0,"withheld":0}
   row 1: reached of 1000 sent/2 due +181
   row 2: retraction of 1000 sent/1 due +80
```

The traffic source ends holding a conversion worth 4.00 that Prosper202
deleted. Where the place has no correction URL the retraction is stored
suppressed and the same `reached` still goes out at +61s.

(b) A retired outcome's correction lands after its retraction:

```
   network TOOK   https://a.example/r?conv=1000&v=4.00
the outcome is replaced by conversion 1001 worth 7.50
its correction fails once
   network failed https://a.example/fix?conv=1001&v=7.50&k=correction&prev=4.00
conversion 1001 is retired with nothing in its place
   row 3: correction of 1001 pending/1 due +80
   row 4: retraction of 1001 pending/0 due +30
   network TOOK   https://a.example/fix?conv=1001&v=0.00&k=retraction&prev=7.50
   network TOOK   https://a.example/fix?conv=1001&v=7.50&k=correction&prev=4.00
```

The traffic source ends holding 7.50 for an outcome that counts nothing.

Reachable from the outside: (a) needs one failed postback (a timeout, a 5xx)
and the conversion deleted, or its outcome retired or replaced by a replay,
before the retry lands; the window is the row's backoff, 1 minute after the
first failure and up to 6 hours after later ones. The cost is at the traffic
source: it counts, and optimises on, a conversion or a value Prosper202 no
longer holds. Prosper202's own numbers are not affected.

Found by SEQ (`heldIsTheLedgers()`), which now carves out the places where a
sent row was overtaken, and counts them:
`testTheSequencesReachEveryStateAndTheKnownCounterexample` fails when the
count is 0, so the carve-out cannot outlive a fix.

Not fixed, because each repair is a choice about the protocol. Stopping a
retrying `reached` when its outcome is retired (as `onRevived()` already
stops a retrying retraction, with the amendment due only once the send in
flight has ended) is right for a retirement; for a replacement it leaves a
network that never received the old row with a correction of something it
has not heard of, and a revival then finds a `reached` it will not queue
again (it was tried). The alternative is for the worker to hold a row back
while an earlier row of the same outcome at the same place still waits.

### SEQB-NO-15, not fixed: a delivery after another run failed the row

Two runs a backoff apart, the first one's fetch still out. The later run
claims the row again, is refused by the sender and marks it `failed`. The
first run's fetch is then delivered; `sent` may be written only over
`pending` and `cancelled`, so the row stays `failed`, the delivery is logged,
and the first run counts `sent: 1` for a row that says `failed`. Met by SCHED
in `testAFetchThatOutlivesItsClaimNeverSharesIt` for the pair "delivered,
refused", and only there (the test asserts both).

The cost is a row that reads failed for a postback the network took. A later
retirement still treats it as one that may have gone out (`failed` does), so
nothing is announced twice. Not reachable while a fetch ends inside the first
backoff: `PostbackSender::TIMEOUT` is 10 seconds for the whole chain, the
backoff 60. `Destinations\DeliveryStatus` declares the same case legal
(`Failed => [Pending, Sent]`); `NotificationStatus` keeps `failed` final.

## Decisions for the owner

1. SEQB-NO-14: should recording an amendment stop the still-waiting row it
   amends (and which rows: a retrying `reached` on retirement, a pending
   correction on a later amendment), or should the worker send the rows of
   one outcome at one place strictly in the order recorded?
2. SEQB-NO-15: should `failed` move to `sent` when a delivery comes back
   late, as it does for destination deliveries?

## What was planted

Each defect was planted in `NotificationOutbox` or `NotificationStatus`
(backed up, `cmp`'d, restored) and the named test failed.

| Planted | Failed |
|---|---|
| the claim without comparing the attempt count | SCHED `testAFetchThatOutlivesItsClaimNeverSharesIt` |
| `sent` written over any state | SCHED (a failed row was written) |
| `move()` without comparing the attempt count | SCHED (SEQB-NO-15 met for a pair it is not met for) |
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
