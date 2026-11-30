# Invariants: attribution models, attribution exports and ad connections under sequences and two actors

Scope: `ModelStatus` with its owner `ModelRepository` (and the API's
`AttributionController`, which holds the transactions), `ExportStatus` with
`ExportStore`, `AdConnectionStatus` with `AdConnectionStore`, and
`DefaultModelNotComputed`. The tests that hold each table and each writer
on its own are `StatusLifecyclesTest`, `ModelStatusIntegrationTest`,
`ExportStatusIntegrationTest`, `AdConnectionStatusIntegrationTest` and
`StatusColumnsAreWrittenOnlyByTheirOwnersTest`; this catalogue is about
sequences of operations and two actors at once. Verdict words:
PROVED-EXHAUSTIVE, PROVED-MODEL, PROVED-ARGUMENT, TESTED, COUNTEREXAMPLE,
ALREADY-HELD, UNDECIDED.

How to run what is cited (`@group integration`, a scratch database named by
`P202_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASS`, `_NAME`; one file a run):

```
php phpunit-9.phar --no-logging --no-coverage --group integration --bootstrap vendor/autoload.php \
    tests/Attribution/ModelStatusSequencesIntegrationTest.php
```

`P202_SHOW_SCHEDULES=1` prints, per exploration, how many schedules ran.
`P202_PROPERTY_SEED` replays a failing sequence.

`tests/proofs/seq-c/AttributionCounterexamples.php` holds the reproductions
of the counterexamples that are not fixed. CI does not run it (it is not
named `*Test.php`); run it by name with the command above. Each test in it
asserts the invariant and fails on the current code, printing the schedule.

## How the three kinds of evidence are made

- **Sequences** (`Property::forAllSequences`): generated lists of every
  operation, illegal and repeated ones and ones on missing rows included,
  run through the real controller and owner on a real connection
  (`SteppedMysqli`), with a statement refused (errno 1205) or the connection
  ended by the server (KILL) at a drawn statement. Asserted after each
  operation. TESTED, not proved.
- **Two actors** (`Tests\Support\StatementSchedules`): each actor is a real
  operation in a Fiber on its own connection, stopped before each statement
  that writes or locks a model, an export or a credit, before the engine's
  plain read of the models it computes, and before COMMIT. Every order of
  the two actors' steps is run, from the same rows each time. A statement
  that meets the other's lock is rolled back by the server and sent again
  when the other has let its locks go. PROVED-MODEL for the stated actors
  and rows; the model is the code. What it does not show: an order inside
  one statement (a statement that waited and went on from where it stood),
  three actors, the HTTP layer.
- **Exhaustion** (`Property::exhaust`): every operation from a row forced
  into every state it can be in.

Run on MariaDB 10.11 and on MySQL 8.0.46, with the same schedules on both.
MySQL waits a second for a lock where MariaDB answers at once, so there a
statement is not sent where the actors, standing at the same statements,
were already seen to wait. That shortcut could be wrong where a statement's
locks depend on the order the actors came by; on MariaDB the statement is
sent all the same and a wait foreseen wrongly fails the run. None was.

## Attribution models

### SEQC-M01 A stored status is a ModelStatus and changes only by a listed move
For every model and every operation (create, update with any of status,
is_default and a type change, delete, the engine's read, markInvalid with
and without the row as read, the worker), the status after is the status
before or one `ModelStatus::next()` lists from it. The column is an ENUM, so
the one stored value no case names is `''`: an update of such a row throws
UnknownState naming the model and writes nothing, markInvalid answers
false, the engine does not compute it, a report that leans on it as the
default is refused, and it can still be deleted.
Verdict: PROVED-EXHAUSTIVE for 360 pairs (5 states a model can be in, each
with a definition that reads and one that does not, times 36 operations);
TESTED for 150 sequences of up to 14 operations.
Evidence: `ModelStatusSequencesIntegrationTest::testEveryOperationFromEveryStateAModelCanBeIn`,
`::testAStatusNoCaseNamesIsMovedByNothingAndComputesNothing`,
`::testEveryRuleHoldsAfterEveryOperationOfASequence`.

### SEQC-M02 An account has at most one default model
Verdict: ALREADY-HELD by `UNIQUE KEY one_default (user_id, is_default)`
with `is_default` 1 or NULL (`AttributionTables.php:88`).

### SEQC-M03 An account that has a default keeps exactly one, and it is active or invalid
After every operation, exactly one of the account's models is the default,
and its status is active or invalid, never inactive: it stops being the
default only when another model becomes it, is not deleted while it is the
default, and is not switched off. Relied on by every report with no model
named (`AttributionController::breakdown`, `createExport`).
Verdict: PROVED-EXHAUSTIVE (the 360 pairs of SEQC-M01); TESTED (sequences);
PROVED-MODEL for two models asked to be the default at once (92
schedules: one default, a model whose request was answered), a model made
the default while it is deleted (60: one or the other, and the
account keeps a default) and the old default deleted while another becomes
it (21: deleted only after the other is the default), with the
rule asserted on the committed rows after every step.
Evidence: the tests of SEQC-M01;
`StatusInterleavingsIntegrationTest::testTwoModelsAskedToBeTheDefaultLeaveExactlyOne`,
`::testAModelMadeTheDefaultWhileItIsDeletedIsOneOrTheOther`,
`::testTheOldDefaultIsDeletedOnlyOnceAnotherModelIsIt`.

### SEQC-M04 Only an active model has credits and report rollup rows
`ModelRepository` says so (`ModelRepository.php:17-20`): deactivation,
deletion and markInvalid remove the model's credits in their transaction,
"so a report can never read credits from a model that is no longer
computed".
Verdict, one actor: PROVED-EXHAUSTIVE (the 360 pairs) and TESTED
(sequences, the worker among the operations).
Verdict, two actors: COUNTEREXAMPLE, not fixed.
- Input: the attribution worker is crediting a conversion (it has read the
  account's active models, a plain read, `AttributionWorker.php:684`) while
  `PUT /attribution/models/{id}` with `status: inactive`, or `DELETE
  /attribution/models/{id}`, commits; the worker then inserts the credits
  it computed for every model it read (`AttributionStore::saveCredits`).
- Observed: the model is inactive (or gone) and has that conversion's
  credits. Required: none.
- Reachable: yes, whenever a model is switched off or deleted while the
  cron job's worker runs.
- Cost: rows nothing reads. Every report refuses a model that is not active
  (`reportableModel`) and the per-campaign join asks for `status =
  'active'` (`AttributionReports.php:369`), and reactivating the model
  recomputes it. The credits of a deleted model stay until their conversion
  is credited again. `deleteModelPreview`'s credit count can show them. So
  no wrong figure is shown; the stated invariant does not hold.
- Reproduction: `AttributionCounterexamples::testAModelSwitchedOffWhileTheWorkerCreditsAConversionKeepsNoCredits`
  and `::testAModelDeletedWhileTheWorkerCreditsAConversionLeavesNoCredits`
  print the schedule (worker reads the models; the update commits and
  deletes the credits; the worker inserts).
- Decision for the owner: have the worker decide under a lock (a locking
  read of the models it computes, taken before it touches credits, so an
  edit waits for it and then deletes what it wrote), or insert only for
  models still active (`INSERT … SELECT` joined to the model's status, which
  share-locks the model rows at the insert), or accept the stale rows and
  reword the claim. Each changes what the worker locks (CLAUDE.md #36).

### SEQC-M05 A model has a reason exactly while it is invalid
`status_reason IS NOT NULL` if and only if `status = 'invalid'`.
Verdict: PROVED-EXHAUSTIVE (the 360 pairs); TESTED (sequences).

### SEQC-M06 An active model the API wrote has a definition the engine can read
After a create or an update that was answered, `ModelRepository::fromRow()`
reads the row. An update of a model whose stored definition does not read
is refused unless it sends a new one.
Verdict: PROVED-EXHAUSTIVE (the 180 pairs with a definition that does not
read); TESTED (sequences).

### SEQC-M07 A write that is answered as failed wrote nothing
For create, update, delete, the engine's read and markInvalid, with a
statement refused or the connection ended before each of their first 12
statements: when the operation throws anything but WriteCommittedException,
the models and exports are as they were; when it returns or throws
WriteCommittedException, they are as asked (CLAUDE.md #13).
Verdict: COUNTEREXAMPLE, fixed.
- Input: `PUT /attribution/models/{id}` (and `POST
  /attribution/exports/{id}/retry`) with the read after the commit failing.
- Observed: a plain server error for a model that was saved (a retry queued
  again). Required: an answer that says the write stands.
- Fix: both now throw WriteCommittedException, as `createModel` did and as
  `Controller::update` does (`AttributionController.php`, `updateModel`,
  `retryExport`).
After the fix: PROVED-EXHAUSTIVE over 192 cases (8 writes, 12 positions,
refused and ended), at least 10 of which fail after the commit.
Evidence: `ModelStatusSequencesIntegrationTest::testAWriteThatFailsAtAnyOfItsStatementsIsAllOrNothing`;
for the retry, `ExportStatusSequencesIntegrationTest::testARetryThatFailsAtAnyStatementSaysWhetherTheJobWasQueuedAgain`
(12 cases).

### SEQC-M08 A report with no model named is refused exactly while the default is not computed
`defaultThatComputes()` hands a report the default's row when it is active
and throws DefaultModelNotComputed otherwise; `GET
/attribution/reports/breakdown` with no `model_id` answers 409 naming the
status in the second case and answers in the first.
Verdict: PROVED-EXHAUSTIVE (the 360 pairs, asserted after each); TESTED
(sequences, `report` among the operations).

### SEQC-M09 A definition repaired while the engine marks it invalid ends active
The engine's read of a model whose definition does not read, and an edit
that stores one that does: under every schedule the edit is answered and
the model ends active with the new definition and no reason.
Verdict: PROVED-MODEL (53 schedules).
Evidence: `StatusInterleavingsIntegrationTest::testADefinitionRepairedWhileTheEngineMarksItInvalidEndsActive`.

### SEQC-M10 Two status changes of one model are one after the other
A model switched off and edited (type change, no status) at once: both are
answered, and it ends inactive and retyped under every schedule; the rule
of SEQC-M04 holds on the committed rows after every step.
Verdict: PROVED-MODEL (37 schedules).
Evidence: `::testTwoStatusChangesOfOneModelAreOneAfterTheOther`.

### SEQC-M11 A name that is taken is answered as a conflict
`createModel` and `updateModel` read `slugTaken()` and then write.
Verdict: COUNTEREXAMPLE, not fixed.
- Input: two `POST /attribution/models` with one name at once.
- Observed: one model, and the other request ends in QueryException
  (duplicate entry for `model_slug_user`), a 500. Required: 409 NAME_TAKEN.
- Reachable: a double submit. Cost: a wrong status code; nothing is stored
  twice (the UNIQUE key holds).
- Reproduction: `AttributionCounterexamples::testTwoModelsCreatedWithOneNameAreOneModelAndOneConflict`.
- Decision for the owner: answer errno 1062 on that key as the conflict.

## Attribution exports

### SEQC-E01 The table is the lifecycle's after every operation
A model of the lifecycle (`ExportStatus::next()`, attempts, the three
times, the file) is kept beside the table and compared after each of:
insert, claim, recordFile, complete, deferRetry, fail, retry and delete (as
the account and as another), reclaimStale (stale limit 0 and 600, 1 to 3
attempts) and the delete of the model a job reads. So: a status is an
ExportStatus and changes by a listed move; each method answers true exactly
when its write landed and wrote nothing otherwise; `attempts` rises by one
with each claim and falls only to 0 when a person queues a failed job
again; a completed job is never written again; a running job has a start
and at least one attempt; a job that ended says when.
Verdict: PROVED-EXHAUSTIVE for 56 pairs (4 statuses, 14 operations) and for
the 14 operations on a job stored `''` (nothing moves or claims it, `due()`
does not list it, a person can delete it); TESTED for 150 sequences of up
to 16 operations, one in six with a statement refused or the connection
ended.
Evidence: `ExportStatusSequencesIntegrationTest::testEveryOperationFromEveryStatusAJobCanHold`,
`::testTheTableIsTheLifecyclesAfterEveryOperationOfASequence`.

### SEQC-E02 Exactly one runner takes a due job
Two runners that claim, record their file and complete: exactly one claim
answers true, its completion lands, and the job has one attempt and that
runner's file.
Verdict: PROVED-MODEL (24 schedules; the claim is one statement).
Evidence: `StatusInterleavingsIntegrationTest::testExactlyOneRunnerTakesADueJobAndEndsIt`.

### SEQC-E03 A model is not deleted under a job a runner took
A claim and the delete of the job's model: under every schedule the job is
taken or the model deleted, never both; the delete locks the model's export
rows first (`ExportStore::lockForModelDelete`).
Verdict: PROVED-MODEL (45 schedules); TESTED in sequences.
Evidence: `::testAModelIsNotDeletedUnderAJobARunnerTook`.

### SEQC-E04 An export names a model that exists
Verdict: COUNTEREXAMPLE, not fixed.
- Input: `POST /attribution/exports` naming a model while `DELETE
  /attribution/models/{id}` of that model runs. `createExport` asks
  `reportableModel()` and then inserts, outside any transaction.
- Observed: the export is inserted after the model and its exports were
  deleted, and names a model that is gone. Required: refused, or deleted
  with the model.
- Reachable: yes, narrowly (the insert between the delete's lock and its
  commit, or after it). Cost: one export that fails when it runs and stays
  listed until deleted; no wrong figure.
- Reproduction: `AttributionCounterexamples::testAnExportQueuedWhileItsModelIsDeletedIsNotLeftNamingIt`.
- Decision for the owner: insert the export in a transaction that reads
  the model with a locking read (the delete then waits or goes first).

### SEQC-E05 A run that lost its job cannot end it
`ExportStore` says so: every move out of `running` names `running`, "so
… a run that lost its job cannot end it".
Verdict: COUNTEREXAMPLE, not fixed.
- Input: run A holds a job; `reclaimStale()` finds it stale; run B claims
  it again; A, still alive, calls `fail()` (or `complete()`,
  `recordFile()`).
- Observed: A's write lands on B's run (the job is `running` again, which
  is all the statement asks) and B's `complete()` answers false. Required:
  A is told it lost the job.
- Reachable: only when a run lives past `ExportRunner::STALE_AFTER` (900
  seconds) and then ends its job: a build or a webhook that hangs that
  long. Cost: the job's final status and error are the stale run's (failed
  for an export that was delivered, or the reverse); the file is the same
  name either way.
- Reproduction: `AttributionCounterexamples::testARunThatLostItsJobDoesNotEndTheRunThatTookIt`.
- What does hold: the job is ended exactly once (PROVED-MODEL, 29
  schedules, `StatusInterleavingsIntegrationTest::testAJobReclaimedFromARunThatLivesIsEndedOnce`).
- Decision for the owner: have a run's writes name the attempt it claimed
  (`AND attempts = ?`, which each claim raises) as well as `running`.

## Ad connections

### SEQC-A01 The table is the lifecycle's after every operation
A model (`AdConnectionStatus::next()`, the error shown, the time of the
last check, the name) is compared with the table after each of: create,
recordCheck (connected or key_refused; no account, the connection's own, or
another ad account's), recordUnansweredCheck, keyAnswered and delete, as
the account and as another. So: a stored status is one the enum names and
changes by a listed move; another account's call and a call on a deleted
connection write nothing; a check the platform did not answer leaves the
status; keyAnswered answers true exactly when it undid a refusal; a status
no case names (`paused`) is moved by nothing.
Verdict: PROVED-EXHAUSTIVE for 108 cases (connected, key_refused and
`paused`; deleted or not; as the account or another; 9 operations); TESTED
for 150 sequences of up to 14 operations.
Evidence: `AdConnectionStatusSequencesIntegrationTest::testEveryOperationFromEveryStoredStatus`,
`::testTheTableIsTheLifecyclesAfterEveryOperationOfASequence`.

### SEQC-A02 Two writers at once leave what one after the other would
recordCheck and keyAnswered, two recordChecks, delete and recordCheck,
recordUnansweredCheck and keyAnswered, from connected and from key_refused:
the table and both answers are those of one of the two serial orders, with
the exception of SEQC-A03.
Verdict: PROVED-MODEL (8 explorations of 10 or 20 schedules; each write is
one statement).
Evidence: `::testTwoWritersAtOnceLeaveWhatOneOrderOfThemWould`.

### SEQC-A03 recordCheck's answer is whether the check was recorded
Verdict: COUNTEREXAMPLE, not fixed; no cost found.
`recordCheck()` answers whether the connection is there when it reads it
back, which differs from "recorded" three ways:
- a stored status no case names: true, nothing recorded, and a log line
  (held by `AdConnectionStatusIntegrationTest`);
- an account described with another ad account's ref: true, nothing
  recorded, no log line. Not reachable from the callers, which compare the
  ref first (`OpenAiAdsConnections.php:117,143`);
- a delete between its write and its read: false for a check that was
  recorded on the row before it was deleted. Reachable; the caller answers
  "no such connection", which is true by then.
Its read after the write is also unwrapped: a failure there throws for a
check that was recorded. The check can be made again.
- Decision for the owner: none needed today; `executeUpdate() === 1` with
  the same-second case handled would make the answer mean what its callers
  could come to assume.

## The explorer

### SEQC-X01 StatementSchedules runs every order and finds a race it is given
Verdict: ALREADY-HELD by `Tests\Support\StatementSchedulesTest` (added with
these tests): a read-then-write counter loses an update under some schedule
and under none when the read locks; a broken rule is reported with its
schedule; more schedules than the bound is a failure.

## Checked by planting

Each was planted in the owner (file backed up, restored and compared after)
and the named test failed: deactivation not deleting credits; markInvalid
not deleting credits; a default taken without clearing the old one; the
default deleted; the read after an update's commit unwrapped; `Invalid ->
Active` removed from the table; a model deleted under a running export; a
default switched off; an unnamed default handed to a report; an update
reading its row without a lock; markInvalid ignoring the definition as
read; a claim of a job that is not pending; the delete of a model not
locking its exports; a delete of a running job; reclaimStale's attempt
bound off by one; retry keeping attempts; complete from any status;
keyAnswered and recordCheck on a deleted connection; recordCheck over an
unnamed status; an unanswered check changing the status.
