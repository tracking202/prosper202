# Idempotency keys and staged changes under sequences (seq-a)

The lifecycles are `Api\V3\Support\IdempotencyRecordState` (written by
`ServerStateStore::claimIdempotent()`, `putIdempotent()`,
`releaseIdempotent()`, `markIdempotentIndeterminate()`; used by
`IdempotentCreate` and `Controller::bulkUpsert()`) and
`Api\V3\Support\StagedChangeStatus` (written by
`ServerStateStore::moveStagedChange()`; used by `StagedChangesController`).
Every test here runs the real owner code on the real file store, in a
directory of its own; the bulk-upsert tests also on a real database, one
connection per request.

Run one file at a time:

```
php phpunit-9.phar --bootstrap vendor/autoload.php tests/Api/V3/IdempotencyKeySequencesTest.php
php phpunit-9.phar --bootstrap vendor/autoload.php tests/Api/V3/StagedChangeSequencesTest.php
P202_TEST_DB_HOST=… P202_TEST_DB_USER=… P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<a scratch database> \
  php phpunit-9.phar --bootstrap vendor/autoload.php --group integration tests/Api/V3/BulkUpsertKeySequencesIntegrationTest.php
```

How each verdict was reached:

- **Sequences** (`TESTED`): generated sequences of operations, a reference
  model compared with the stored file after every one. 300 sequences of up to
  14 store calls; 300 of up to 12 creates; 200 of up to 12 operations on
  staged changes; 40 of up to 8 bulk-upserts.
- **Pairs** (`PROVED-EXHAUSTIVE`, for the domain named): the same model on
  every (state, operation) pair.
- **Schedules** (`PROVED-EXHAUSTIVE`, for the domain named):
  `Tests\Support\Interleavings` runs two requests, each with a store handle
  (and, for bulk-upsert, a database connection) of its own, once per order in
  which their steps can be taken. A step is one call of the store that reads
  or writes the key or the change, and the request's own write (the create's
  operation, the dispatch of an apply, a bulk-upsert's row). The premise is
  that each store call is atomic, which is `flock()` in
  `ServerStateStore::mutateJsonFile()`; two processes were not raced.

Each test was checked by planting the violation in the owner code and seeing
the named test fail (20 plants, all caught).

Time: the store reads `time()` and has no clock to set. A claim past its TTL,
a proposal past its expiry and a stale `applying` are made by rewriting that
one time in the record.

## Idempotency-Key records

| id | invariant | relied on at | verdict | evidence |
| --- | --- | --- | --- | --- |
| SEQ-A-31 | After every store call, by any caller in any order, a key's record is in exactly one of free, claimed, indeterminate, committed, and the call moved it along one edge of `IdempotencyRecordState::next()` or not at all. | `ServerStateStore.php:590`, `:731` | PROVED-EXHAUSTIVE: 7 states by 12 calls = 84; TESTED: 300 sequences | `testEveryStoreCallOnAKeyInEveryStateLeavesItWhereItsLifecyclePutsIt`, `testEverySequenceOfStoreCallsLeavesEachKeyWhereItsLifecyclePutsIt` |
| SEQ-A-32 | Indeterminate and committed never leave: no call frees them, and a committed key's response and fingerprint never change. A claim's fingerprint is the one its record keeps when a response is recorded. | `ServerStateStore.php:691` | PROVED-EXHAUSTIVE for the 84 pairs; TESTED | same |
| SEQ-A-33 | The facts that travel with a record's state: every record has an integer `stored_at` and a string `fingerprint`; `claimed_at` is an integer exactly in claimed and in indeterminate; `response` is present exactly in committed, which holds neither `claimed_at` nor `indeterminate`. | `IdempotencyRecordState.php:53` | PROVED-EXHAUSTIVE for the 84 pairs; TESTED | `assertRecordHoldsItsStatesFacts()` |
| SEQ-A-34 | A record that is there and says no state (11 shapes: text, a number, `true`, `[]`, no claim time, a claim time that is text, 0 or negative, a response that is no object, `indeterminate: 1`) is never read as free: a claim answers indeterminate or mismatch, a lookup miss or mismatch, and no call writes it. | `IdempotencyRecordState.php:53` | PROVED-EXHAUSTIVE: 11 shapes by 11 calls = 121 | `testARecordThatSaysNoStateIsNeverReadAsFreeAndNeverWritten` |
| SEQ-A-35 | Under one key a create's operation writes at most once, and a spent key answers the same for ever (within the 24 hours and 500 keys a shard keeps): the recorded response with `idempotent_replay`, or 409 unknown, or 422 when sent with another body. | `IdempotentCreate.php:53` | TESTED: 300 sequences of creates that succeed, fail with nothing written, fail after their write, or cannot record their answer | `testEverySequenceOfCreatesWritesOncePerKeyAndAnswersASpentKeyTheSame` |
| SEQ-A-36 | A create whose write landed is not answered as failed, and its key is spent from the next retry on. | `IdempotentCreate.php:104` | COUNTEREXAMPLE, fixed | Input: one create under a key, `putIdempotent()` throwing. Observed: the row exists, the request throws (a 500), and the key reads claimed, so a retry is told "still in flight" for 300 seconds and only then "unknown". `Controller::bulkUpsert()` and sync job creation mark the key indeterminate in the same place. Reachable: POST of any create with an Idempotency-Key while the state directory cannot be written. Impact: a create answered as failed that happened. Fixed: the create is answered with its record and the key marked indeterminate (`IdempotentCreate.php:104`). Decision for the owner: the same failure in `bulkUpsert()` still answers 500 (its key is marked, so nothing is stored twice). |
| SEQ-A-37 | Of two requests under one key, in every schedule: at most one runs its operation at a time and at most one writes; a request answered as having written did; the key afterwards is committed (the writer was answered), indeterminate (the writer failed after its write) or free (nothing was written); the other is replayed that response, told in flight or unknown, or refused as a reused key when its body differs. | `IdempotentCreate.php:53` to `:111` | PROVED-EXHAUSTIVE: 11 pairings of (succeeds, fails, fails after its write, one or two bodies), 24 schedules each | `testTwoRequestsUnderOneKeyWriteOnceInEverySchedule` |
| SEQ-A-38 | A key has at most one holder: a claim still within its TTL is not given to a second request. | `ServerStateStore.php:774` | COUNTEREXAMPLE, fixed | Input: claim `held`; record responses under 520 other keys whose `sha1` starts with the same two hex digits (one shard); claim `held` again. Observed: `claimed`, a second holder while the first is still running, because the shard keeps its newest 500 records and the claim was the oldest. Reachable only by one caller sending more than 500 keyed requests into one of its 256 shards while one request runs. Impact: the request runs twice. Fixed: a claim within its TTL is kept past the count (`ServerStateStore.php:815`). `testAClaimThatIsStillHeldIsNotForgottenForTheShardsOtherKeys`. |
| SEQ-A-39 | Under one key a bulk-upsert's batch is stored once: a replay stores nothing and answers the first answer; a batch whose rows were stored and whose request then failed (its counters, or its answer, could not be written) leaves the key unknown, never free. | `Controller.php:1329` to `:1376` | TESTED: 40 sequences on a real database | `BulkUpsertKeySequencesIntegrationTest::testEverySequenceOfBatchesStoresEachBatchOnce`. A batch that fails with nothing stored frees its key: ALREADY-HELD by `BulkUpsertClaimsItsKeyIntegrationTest::testAFailureWithNothingStoredFreesTheKey`. |
| SEQ-A-40 | Of two bulk-upserts under one key, each on its own connection, in every schedule: one at a time writes rows, every row is stored once, at most one is answered as having stored the batch, and the other is replayed, told in flight or unknown, or refused for other rows. | `Controller.php:1329` | PROVED-EXHAUSTIVE: 36, 36, 43 and 36 schedules (same rows; the first failing after its rows; the first failing to record its answer; other rows) | `testTwoRequestsUnderOneKeyStoreOneBatchInEverySchedule` |

## Staged changes

| id | invariant | relied on at | verdict | evidence |
| --- | --- | --- | --- | --- |
| SEQ-A-41 | After every operation a change's stored status is one `StagedChangeStatus` names, and it moved along the table or not at all; `moveStagedChange()` writes exactly the moves the table holds and nothing otherwise. | `ServerStateStore.php:1156` | PROVED-EXHAUSTIVE: 12 statuses by 13 operations = 156, and all 25 (from, to) pairs; TESTED: 200 sequences | `testEveryOperationOnAChangeInEveryStatusLeavesItWhereItsLifecyclePutsIt`, `testAStoredMoveIsMadeExactlyWhenTheTableHoldsIt`, `testEverySequenceOfOperationsLeavesEachChangeWhereItsLifecyclePutsIt` |
| SEQ-A-42 | A change's write is dispatched to its end at most once in its life; applied means it landed once; staged and discarded mean it never landed. | `StagedChangesController.php:363`, `:454` | PROVED-EXHAUSTIVE for the 156 pairs; TESTED | the model's `landed` count |
| SEQ-A-43 | The facts that travel with a status: `applied_at` and `applied_by` are set exactly in applied; `discarded_at` and `discarded_by` exactly in discarded; `interrupted_at` only in apply_interrupted or in an applied change that was closed first; applying has an integer `applying_since`; apply_interrupted says why in `last_error`; applied has none. | `StagedChangesController.php:454`, `:522`, `:634` | PROVED-EXHAUSTIVE for the 156 pairs; TESTED | `assertRecordHoldsItsStatusFacts()` |
| SEQ-A-44 | Applied and discarded never leave and their records never change; what a change proposes (id, method, path, payload, creator, creation time) is never rewritten; apply_interrupted is never staged or dispatched again. | `StagedChangeStatus.php:27` | PROVED-EXHAUSTIVE for the 156 pairs; TESTED | the model's `frozen` and `fixed` comparisons |
| SEQ-A-45 | Of two applies of one change, in every schedule: one at a time holds the claim, the write lands at most once, a request is answered as applied exactly when its dispatch landed, and the change ends applied, apply_interrupted (the write landed and then failed) or staged (nothing was written). | `StagedChangesController.php:363` | PROVED-EXHAUSTIVE: 9 pairings of (ok, fails, fails after its write), 66 schedules each | `testTwoAppliesOfOneChangeDispatchItOnceAtATime` |
| SEQ-A-46 | An apply and a discard of one change end it one way: discarded with nothing written, or the discard is refused; two discards discard it once; a stale claim found by two requests is closed once, both are refused and nothing is dispatched. | `StagedChangesController.php:522`, `:634` | PROVED-EXHAUSTIVE: 56 schedules for each of 3 dispatches; 20; 20 for each of 3 pairings | `testAnApplyAndADiscardOfOneChangeEndItOneWay`, `testTwoDiscardsOfOneChangeDiscardItOnce`, `testAStaleClaimIsClosedOnceAndNeverDispatchedAgain` |
| SEQ-A-47 | An apply whose write landed is not answered as failed. | `StagedChangesController.php:454` | COUNTEREXAMPLE under failure injection, not fixed | Input: apply a staged change; the dispatch succeeds; the ledger's write of `applied` throws (state `applying, its write landed and not recorded` of the pairs). Observed: the request throws (a 500), the change stays `applying`, and after 900 seconds the next caller closes it as apply_interrupted, "whether the write landed is unknown". It is never staged or dispatched again, so nothing is written twice. Impact: an applier told an apply failed that happened. Decision for the owner: answer the dispatch's result when only the ledger's write failed; the change returned would then be the copy read before the claim. |
| SEQ-A-48 | A change whose stored status no case names (`''`, `'done'`, `'APPLIED'`, `' staged'`, `7`, `null`, `true`, a list) is left as it is: get and list show it, apply and discard are refused, no move writes it, and staging another change does not prune it. | `StagedChangeStatus.php:58` | PROVED-EXHAUSTIVE: 8 values by 11 operations = 88 | `testAStoredStatusNoCaseNamesIsNeverMovedAndNeverActedOn`. Two members failed before: apply and discard cast the status into their refusal, which for a list raises "Array to string conversion" (a warning in production). Fixed (`StagedChangesController.php:608`). |
| SEQ-A-49 | A user's pending proposals never exceed `P202_STAGED_CHANGE_MAX_PENDING`: of two stages at its last place, in every schedule, one is staged and one refused. | `ServerStateStore.php:1051` | PROVED-EXHAUSTIVE: 6 schedules | `testTwoStagesAtTheLastPendingPlaceStageOne` |
| SEQ-A-50 | An apply answered as a success names the change as applied. | `StagedChangesController.php:465` | UNDECIDED | When the last move is refused the answer carries the copy read before the claim (`status: staged`). That needs the record gone or out of applying and apply_interrupted between the claim and the last move, which only retention pruning past 5000 resolved changes does, after the claim went stale and was closed; it was not executed. |

Not run: two real processes on one state directory (the schedules stand on
the atomicity of each store call); `BulkUpsertClaimServedIntegrationTest`
(it needs a served instance and skips here); the lookup-then-record of sync
job creation on this branch, which the sync-jobs branch replaces with a
claim.
