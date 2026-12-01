# Destination deliveries: what must hold over sequences and schedules

The lifecycle is `Prosper202\Destinations\DeliveryStatus` (pending, sent,
failed, withheld, cancelled), written only by `DeliveryRows`
(`202_destination_deliveries`). The tests are in `tests/Destinations/Sequences/`
and are `@group integration`: CI runs them where it runs the other
integration suites (`tests/integration-suites.php`), against MySQL 8.0; here
they ran against MariaDB 10.11.

Run one file at a time, against a scratch database:

```
P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_USER=… P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> \
  php phpunit-9.phar --group integration --bootstrap vendor/autoload.php tests/Destinations/Sequences/<File>.php
```

| Evidence | What it is |
|---|---|
| `DeliveryModel` | The reference: each owner operation as the enum's table plus the side facts, written from the rules and not from the SQL. |
| `DeliveryFacts` | The rules of one moment and of a change, asked of the table itself before and after. It never reads the model. |
| ROW | `DeliveryRowSequencesIntegrationTest`: `testEveryOperationFromEveryStoredState` is exhaustive over 7,476 members (6 stored statuses, one of them `sending`, which no case names; never tried, tried three times, or (pending and `sending` only) tried three times with a send out under a claim token; no reason, the reason a release looks for, or a wait for the operator; due or not due; 89 operations: every owner method, each with the row's claim, a stale one and none, the right account and another, the row's destination and another, a row that does not exist). `testSequencesOfOwnerOperationsLeaveWhatTheModelSays` is 150 generated sequences of up to 25 operations. |
| QUEUE | `DeliveryQueueSequencesIntegrationTest`: 120 generated sequences of up to 40 steps through `DestinationQueue::sendDue()`, `resend()`, `releaseHeldForCurrency()`, `testFire()` and `DestinationStore::delete()`, against a platform that delivers, asks for a retry, refuses, gives no answer, says to wait, waits for the operator, withholds, throws, and takes the worker down between its claim and its last write. |
| SCHED | `DeliveryInterleavingsIntegrationTest`: every schedule of two actors on one row, on two real connections, each actor cut at its writes to the table, at its commit and at the send (`tests/Support/RowSchedules.php`). A worker's run is at most 4 segments (5 when a wait for the operator holds its destination), a delete 3, the others 2 or 3. A schedule in which one actor would wait for the other's row lock is counted as blocked and not checked: it is the schedule in which the holder went first, which is explored. |

Verdict words are the brief's. PROVED-MODEL here means the explorer ran the
real code, not a transcription, for every schedule inside the stated bound;
nothing is claimed beyond two actors, one row and those cuts.

| Id | The rule | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| SEQB-DD-01 | For every owner operation `op` and every stored row `r`: after `op`, `r.status` is unchanged or `DeliveryStatus::from(before)->canMoveTo(after)`. | `DeliveryRows.php` every `whereMayMoveTo()`; `DestinationQueue::sendDue()` | PROVED-EXHAUSTIVE for one operation from every stored state (4,464 members); TESTED for sequences (ROW 150, QUEUE 120); PROVED-MODEL for two actors (SCHED) | `DeliveryFacts::between()` in all three files |
| SEQB-DD-02 | A row that is `sent` is never written again: every column is as it was. | `DeliveryStatus::next()` (`Sent => []`); `sendDue()` never reads it | PROVED-EXHAUSTIVE (as 01); TESTED; PROVED-MODEL | `DeliveryFacts::between()` "sent is final" |
| SEQB-DD-03 | A row that is `cancelled` becomes nothing but `sent`. Stated in `DeliveryFacts` apart from the enum, so a table that let it back into the queue fails the tests. | `DestinationQueue::sendDue()` reads no cancelled row; a cancelled row of a deleted destination would wait for good | PROVED-EXHAUSTIVE (as 01); TESTED | `DeliveryFacts::between()` "was cancelled and became" |
| SEQB-DD-04 | A row whose stored status no case names is written by no operation. | `Moves::ofStored()`; every `WHERE status IN (…)` | PROVED-EXHAUSTIVE (the 744 members whose status is `sending`) | ROW |
| SEQB-DD-05 | `sent_at IS NOT NULL` exactly when `status = 'sent'`. | `DestinationStore` and the pages read `sent_at` as "when it was sent" | PROVED-EXHAUSTIVE (as 01); TESTED; PROVED-MODEL | `DeliveryFacts::now()` |
| SEQB-DD-06 | `attempts` rises only by a claim (by 1, of a pending row), falls only by a wait (by 1), and is 0 again only when the row is put back in the queue. | The claim is the compare-and-set on `attempts` (`DeliveryRows::claim()`, `finish()`, `retryLater()`, `wait()`) | PROVED-EXHAUSTIVE (as 01); TESTED; PROVED-MODEL | `DeliveryFacts::between()` |
| SEQB-DD-07 | A row put back in the queue (send again, release) is as a new row: no try counted, due at the moment of the put-back, no status code, no reason, no `sent_at`. | `DeliveryRows::REQUEUE` | PROVED-EXHAUSTIVE (as 01); TESTED | ROW; `DeliveryFacts::between()` |
| SEQB-DD-08 | `next_attempt_at` comes nearer only by a wait, by `makeDue()` or by a put-back; a claim leaves it at least 60 seconds after the claimer's time. | The backoff is what keeps a second run off a row whose send is out | PROVED-EXHAUSTIVE (as 01); TESTED | ROW; QUEUE |
| SEQB-DD-09 | A row's id, account, destination, conversion, kind and `created_at` never change, and the owner deletes no row. | The log pages and `health()` count by them | PROVED-EXHAUSTIVE (as 01); TESTED | `DeliveryFacts::between()` |
| SEQB-DD-10 | An operation writes only rows of the account it names, and (where it names one) of that destination or that row (CLAUDE.md #27). | Every statement of `DeliveryRows` carries `user_id = ?` | PROVED-EXHAUSTIVE (as 01: each operation also run as account 2, at destination 11 and on a missing row, beside bystander rows); TESTED | ROW "a row of another account was written" |
| SEQB-DD-11 | An operation's answer is what was stored (CLAUDE.md #13): `claim` a token exactly when the row was written, `wait`, `finish` true exactly when the row was written; `retryLater` true exactly when the row was this claim's and its answer ended the claim; the counts of `resendOne`, `resendAll`, `release`, `cancelForDeletedDestination` are the rows that moved; `delete()` true exactly when it deleted; `sendDue()`'s `sent`, `failed`, `withheld`, `cancelled` are the rows it moved there. | `sendDue()` counts from these answers; the API reports `queued` | PROVED-EXHAUSTIVE for the owner (as 01); TESTED for `sendDue()` (QUEUE); PROVED-MODEL: a run that did not take the row answers for nothing (SCHED) | ROW; QUEUE "it says n became"; SCHED `settled()` |
| SEQB-DD-12 | A conversion is queued at most once for a destination. | `DeliveryRows::queue()` | ALREADY-HELD | `UNIQUE KEY destination_conv_kind`; asserted again in `DeliveryFacts::now()` |
| SEQB-DD-13 | A send the platform took is a row that says `sent`, whatever the row was moved to while the send was out, and one run and only one says it sent it. | `DeliveryRows::finish()` writes `sent` from any state but `sent` | PROVED-MODEL (two workers, 16 answer pairs at one moment and 9 a backoff apart; a worker and a delete, 4 answers); TESTED (QUEUE) | SCHED `settled()`; QUEUE "the platform took delivery" |
| SEQB-DD-14 | Of two runs at one moment, exactly one takes a row: there is one send. | `DeliveryRows::claim()` | COUNTEREXAMPLE, fixed. PROVED-MODEL after the fix (16 answer pairs, up to 70 schedules each) | See "Counterexamples". `testExactlyOneOfTwoWorkersTakesARow` |
| SEQB-DD-15 | Every counted try is one send, and a row is sent at most `MAX_ATTEMPTS` (8) times; a ninth send happens only when a worker died in the eighth (the row is left waiting with every try counted, and the next run tries it once more before failing it). | `DestinationQueue::sendDue()` fails a row at `attempts >= MAX_ATTEMPTS` after the send, not before the claim | ACCEPTED (owner, 2026-12-01): the bound is 9 sends, the ninth only after a worker died in the eighth. Failing at the claim would cap it at 8 but would fail a row whose eighth send may have reached the platform. TESTED (QUEUE); the bound is pinned by `testARowIsSentEightTimesAndANinthOnlyWhenAWorkerDiedInTheEighth` (a death in the eighth send: 9 sends; never, or in the third: 8), and `documentation/features/destinations.md` says it. | QUEUE |
| SEQB-DD-16 | A row whose send is out is not due, so no second run can take it; authorising a destination (or saving it) makes due only the rows withheld waiting for its operator. | The class comment of `DeliveryRows`: "not due again before the try's backoff"; `DestinationStore::authorise()`, `update()` | COUNTEREXAMPLE, fixed. PROVED-MODEL after the fix (5 answers × the row due or withheld for the operator); PROVED-EXHAUSTIVE for `makeDue()` and `holdUntil()` from every stored state (ROW) | See "Counterexamples". SCHED `testWaitingRowsMadeDueUnderAWorker` (asserts no schedule has the row due while its send is out); `DeliveryFacts::between()` "next try came nearer while its send was out" |
| SEQB-DD-17 | A claim names one try for the row's whole life: what a run writes under its claim is refused once the claim is another's. | `finish()`, `retryLater()`, `wait()` compare `claim_token` with the claim's | COUNTEREXAMPLE, fixed (a schema change, below). PROVED-EXHAUSTIVE for each answer from every stored state, with the row's token, a stale one and none (ROW); PROVED-MODEL for two workers, waits included (SCHED `testASendThatOutlivesItsClaimNeverSharesIt`, which no longer leaves out the pairs with a wait) | See "Counterexamples". `DeliveryStatusRacesIntegrationTest::testAStaleAnswerIsNotWrittenUnderALaterClaimAfterASendAgain` |
| SEQB-DD-18 | Once a destination's delete has committed, no send begins for it, and no row of it waits past the next run: each is cancelled by the delete or by that run, a send that began before is recorded as it ended, and a row put back in the queue across the delete is cancelled too. | `DestinationStore::delete()`; `sendDue()` reads the pending rows of deleted destinations | PROVED-MODEL (delete against a worker, a recording transaction, a send again and a release); TESTED (QUEUE) | SCHED `testADestinationDeletedUnderAWorker`, `testAConversionQueuedAcrossADelete`, `testARowPutBackInTheQueueAcrossADelete` |
| SEQB-DD-19 | A delivery's account is its destination's account. | `sendDue()` joins `d.user_id = q.user_id`; `cancelForDeletedDestination()` names the account. A row that broke this is read by no run and cancelled by no delete (the sequences found exactly that when they were allowed to queue one). | PROVED-ARGUMENT. Premises: `DestinationQueue::queueConversion()` reads the destination ids `WHERE user_id = ?` (executed by QUEUE); `backfill()` and `testFire()` return null unless `DestinationStore` finds the destination under the account (executed by QUEUE `test`); no other code writes the table (`DeliveryRowsWrittenOnlyByTheOwnerTest`). | — |
| SEQB-DD-20 | A test send's log row never moves. | `DeliveryStatus::initial()` | TESTED (QUEUE asserts every `kind = 'test'` row unchanged after every step). `DeliveryRows::finish()` by id does not ask the kind: the queue hands it only ids it read with `kind = 'conversion'`. | QUEUE |
| SEQB-DD-21 | A release puts back exactly the account's conversions withheld for the reason whose whole text is the `WithheldFor` case, and no other row. | `DeliveryRows::release()` compares `last_error` whole (CLAUDE.md #30) | PROVED-EXHAUSTIVE (as 01); TESTED; PROVED-MODEL (release against a worker that withholds, and against a delete) | ROW; SCHED `testAReleaseUnderAWorkerThatWithholds` |
| SEQB-DD-22 | The operator's send again takes a row a run is ending only once the run has written `failed` or `withheld`, and then the row is new. | `DeliveryRows::resendOne()` | PROVED-MODEL (4 answers, 15 schedules each) | SCHED `testASendAgainUnderAWorker` |
| SEQB-DD-23 | In one run: a row is sent at most once, only if it was waiting and due and its destination is neither deleted nor off; at most `limit` sends; a host that gave no answer is not asked again; a destination that waits for its operator holds all its rows until then. | `DestinationQueue::sendDue()` | TESTED (QUEUE: the table after each run is the model's under `expectRun()`, a transcription of these rules) | QUEUE |

## Counterexamples

### SEQB-DD-14, fixed: a second run sent at once what the platform had just said to hold

Two runs read the same waiting row at one moment (`attempts = 0`). The first
claims it (`attempts = 1`), sends, and is answered "wait" (`SendResult::$waitUntil`:
a click too recent for the platform, a destination not yet connected).
`DeliveryRows::wait()` gives the try back (`attempts = 0`) and sets
`next_attempt_at` to the time to wait until. The second run's claim compared
only `status` and `attempts`, found `attempts = 0` as it had read it, and
succeeded: it sent the row again at once.

Found by `testExactlyOneOfTwoWorkersTakesARow` before the fix, for every
pair with a wait in it:

```
Broken under the schedule [a:write b:write b:send b:write b:end a:send a:write a:end]:
two sends went out under one claim: [{"worker":"b","claim":1,"answer":"W","now":1800000000},{"worker":"a","claim":1,"answer":"D","now":1800000000}]
```

Reachable: two overlapping cron runs and a platform that answers "wait". The
cost is one send the platform had asked not to receive yet; the row is not
recorded twice.

Fix: `DeliveryRows::claim()` also asks `next_attempt_at <= ?` (the claimer's
time). The queue claims only rows it read as due, so nothing else changes.
Planting the old claim fails `testExactlyOneOfTwoWorkersTakesARow` and both
ROW tests.

### SEQB-DD-16, fixed: a row was made due while its send was out

`DestinationStore::authorise()` ended with `DeliveryRows::makeDue()`, which
set `next_attempt_at = now` on every pending conversion of the destination
whose next try was later. A row a worker had claimed and was sending is
pending with its next try a backoff away: it was made due, a second run
claimed it under the next try, and both sends went out.

Executed against the code before the fix (a worker's send, inside it the
authorise's write and a second run, on the scratch database):

```
worker A SENDS:   status=pending attempts=1 next=1800000060 error=NULL
after authorise:  status=pending attempts=1 next=1800000002 error=NULL
worker B SENDS (A is still sending): status=pending attempts=2 next=1800000123 error=NULL
worker B answered {"sent":1,"retrying":0,"failed":0,"withheld":0,"cancelled":0}
worker A answered {"sent":0,"retrying":0,"failed":0,"withheld":0,"cancelled":0}
end:              status=sent attempts=2 next=1800000123 error=NULL
```

Reachable from the outside: the operator connects (or reconnects, or saves)
a destination on Setup › Destinations while the cron job is sending one of
its conversions. It also brought a row backing off after a real failure
forward to now.

Fix (owner, 2026-12-01: authorising releases only rows withheld waiting for
the operator): `makeDue()` moves only pending rows with no send out
(`claim_token IS NULL`, SEQB-DD-17) whose reason begins
`SendResult::FOR_OPERATOR`. `holdUntil()`, which holds a destination's other
rows when one send is answered "waiting for you", now marks the rows it
holds with that answer (status code and reason), holds only rows with no
send out and due before the hold, and leaves a row due later as it is, so
the release finds exactly what was held. Planting the old `makeDue()` fails
every case of `testWaitingRowsMadeDueUnderAWorker` and both ROW tests.

### SEQB-DD-17, fixed: a try count named more than one claim

A claim was the row's `attempts` as the claimer left it. A put-back resets
`attempts` to 0, and a wait lowers it, so a later claim could carry a number
an earlier, still unanswered send held. Executed against `DeliveryRows`
before the fix:

```
A claims (its send is slow)                 claim(0)  => true   status=pending attempts=1 next=1800000060
B, a backoff later                          claim(1)  => true   status=pending attempts=2 next=1800000181
B is refused                       finish(Failed, 2)  => true   status=failed attempts=2 error='B: refused'
the operator sends it again                resendOne  => 1      status=pending attempts=0 next=1800000070
C claims the new row                        claim(0)  => true   status=pending attempts=1 next=1800000131
A's answer arrives: refused        finish(Failed, 1)  => true   status=failed attempts=1 error='A: refused, 71 seconds ago'
C is asked to try again                retryLater(1)  => false  status=failed attempts=1 error='A: refused, 71 seconds ago'
```

Reachable only by a worker stopped for a minute between its claim and its
answer (a send ends inside 15 seconds, `WebhookSender::TIMEOUT`).

Fix (owner, 2026-12-01: a claim token): `claim()` writes a random 63-bit
token into `claim_token` and returns it; `wait()`, `retryLater()` and
`finish()` under a claim name it in their WHERE and clear it; a move by
anything else (a put-back, a cancel, a delivery) clears it too. A row
therefore has a token exactly while a send is out (or its worker died in
it). `testAStaleAnswerIsNotWrittenUnderALaterClaimAfterASendAgain` runs the
sequence above through `DestinationQueue` and failed before the fix (the row
ended `failed` with the first send's reason); planting `finish()` without
the token fails it and `testWhatASendThatDidNotDeliverWritesIsHeldToItsClaimAndADeliveryIsNot`.

Schema: `202_destination_deliveries.claim_token BIGINT UNSIGNED NULL`, after
`attempts`, in `ConversionTables::destinationDeliveries()` and reconciled by
the 1.9.81 rung (`ConversionTables::destinationDeliveries()` is added to its
list; the 1.9.80 rung creates the table from the same definition). Rows
already stored get NULL: no send is out across an upgrade. The step adds a
nullable column and nothing else, so running it twice changes nothing.

### The visitor's address on another PHP build

`VisitorAddressTest::testOnlyAPublicUnmaskedAddressIsTheVisitors` failed on
the base (`origin/1.9.81`) here: `2001:db8::7` was refused. The cause is
PHP: `filter_var(…, FILTER_FLAG_NO_RES_RANGE)` had its IPv6 list rewritten in
PHP 8.3.16 (php-src `ext/filter/logical_filters.c`, tags `php-8.3.15` and
`php-8.3.16`). This server's PHP 8.3.6 refuses 2001:db8::/32, 2001:10::/28,
3ff3::/16 and 5f::/16 and passes IPv4-mapped addresses whatever they map;
8.3.16 and later pass the first four and refuse every IPv4-mapped address.

`Prosper202\Http\PublicAddress` is now the one answer to "is this address
public": it names every range it refuses (the union of both builds' lists and
the special ranges no visitor holds), and judges an IPv4-mapped address as
the IPv4 address it carries, answering with that spelling, as the click path
reads one (`AddressRange::packedForMatch()`). `DestinationQueue::
visitorAddress()`, `IpqsScoring` and `UnlistedProxySighting` ask it.
`PublicAddressIsOneFunctionTest` refuses the range flags in any served file
(constant, fully qualified, `use const`, or by name in a string; 8 planted
spellings). `PublicAddressTest` pins 46 addresses, the changed ranges among
them; `UnlistedProxySightingTest::testAPeerIsJudgedTheSameOnEveryBuild` and
`VisitorAddressTest` failed on the previous code on this PHP for the mapped
addresses (the documentation and ORCHID cases fail before the change only on
8.3.16 and later).

## Decisions for the owner

None open. SEQB-DD-15 is accepted as catalogued; SEQB-DD-16 and -17 are
fixed as decided.

## What was planted

Each defect below was planted in the owner code (backed up, `cmp`'d,
restored) and the named test failed. `ROW`, `QUEUE` and `SCHED` are the
files above.

| Planted | Failed |
|---|---|
| claim without comparing the try count | ROW both tests; SCHED `testASendThatOutlivesItsClaimNeverSharesIt` |
| claim without asking that the row is due (the old code) | ROW both; SCHED `testExactlyOneOfTwoWorkersTakesARow` |
| `finish()` not held to the claim for a send that did not deliver | ROW both; SCHED `testASendThatOutlivesItsClaimNeverSharesIt` |
| `finish()` held to the claim for a delivery too | ROW both; SCHED `testASendThatOutlivesItsClaimNeverSharesIt` |
| `Sent => [Failed]` in the enum | ROW both; SCHED |
| `Cancelled => [Sent, Pending]` in the enum | ROW both |
| a put-back that keeps the try count | ROW both; QUEUE |
| `retryLater()` answering true always | ROW both; SCHED |
| `sendDue()` counting a row it did not write | SCHED `testADestinationDeletedUnderAWorker`, `testASendThatOutlivesItsClaimNeverSharesIt` |
| `sendDue()` leaving a deleted destination's rows | QUEUE; SCHED `testAConversionQueuedAcrossADelete`, `testARowPutBackInTheQueueAcrossADelete` |
| a wait that keeps its try | ROW both; QUEUE |
| a delete that cancels nothing | ROW both; QUEUE; SCHED |
| `sent_at` written for a row that is not sent | ROW both; QUEUE |
| a release for any reason | ROW both |
| a send again at any destination | ROW both |
| `holdUntil()` bringing a row nearer | ROW both |
| a cancel for any account | ROW both |
| no fail at the eighth try | QUEUE `testARowIsSentEightTimesAndANinthOnlyWhenAWorkerDiedInTheEighth` |
| `makeDue()` as it was (every pending row due) | SCHED `testWaitingRowsMadeDueUnderAWorker` (all 10 cases); ROW both |
| `finish()` under a claim without the token | `testAStaleAnswerIsNotWrittenUnderALaterClaimAfterASendAgain`; `testWhatASendThatDidNotDeliverWritesIsHeldToItsClaimAndADeliveryIsNot` |
| a silent host asked again | QUEUE |

One planted change was not caught and is not a defect: removing
`sent_at = NULL` from the put-back. A row put back was failed or withheld,
and by SEQB-DD-05 its `sent_at` is already NULL.
