# Sync job lifecycle under sequences (seq-a, sync jobs)

The lifecycle is `Api\V3\Support\SyncJobState`; its one writer is
`ServerStateStore::changeJob()`; the operations are `SyncController`'s
`createJob`, `cancelJob`, `runJob`, `runWorker` and `getJob`. Every test here
runs the real controller on the real file store, in a directory of its own.

Run one file at a time:

```
php phpunit-9.phar --bootstrap vendor/autoload.php tests/Api/V3/SyncJobSequencesTest.php
php phpunit-9.phar --bootstrap vendor/autoload.php tests/Support/InterleavingsTest.php
```

How each verdict was reached:

- **Sequences** (`TESTED`): `testEverySequenceOfOperationsLeavesEachJobWhereTheLifecyclePutsIt`
  generates 150 sequences of up to 14 operations (queue with or without a key,
  with the key's record made to fail before or after its write; run with eight
  ways a run can end; cancel; worker pass; read; time passing; a run whose
  process died), on jobs that exist and on one that does not. A reference
  model says where each job should stand; the stored files, the audit log and
  the counters are compared with it after every operation.
- **Pairs** (`PROVED-EXHAUSTIVE`, for the domain named): the same model on
  every (state, operation) pair, 11 states by 28 operations = 308
  (`testEveryOperationOnAJobInEveryStateLeavesItWhereTheLifecyclePutsIt`).
- **Schedules** (`PROVED-EXHAUSTIVE`, for the domain named):
  `Tests\Support\Interleavings` runs two requests, each with a store handle
  of its own, once per order in which their steps can be taken. A step is one
  call of the store that reads or writes a job, a key, a lock or the job
  list, and one run of the engine. The premise is that each such call is
  atomic, which is `flock()` in `ServerStateStore::mutateJsonFile()` and
  `rename()` in `writeJsonFileAtomic()`; two processes were not raced.
  Locks held across steps stay held, as between processes.

Each test was checked by planting the violation in the owner code and seeing
the named test fail (17 plants). Three guards against a second run of one job
overlap: removing the job lock alone, the start's check of the stored state
alone, or the job lock and the pair lock together changes no schedule's
outcome; removing all three is caught by `testTwoRunsOfOneJobRunItOnce`.

| id | invariant | relied on at | verdict | evidence |
| --- | --- | --- | --- | --- |
| SEQ-A-01 | After every operation, the `status` of every job file is a value `SyncJobState` names. | `SyncController.php:509` (every reader of `ofRecord()`) | PROVED-EXHAUSTIVE for the 308 pairs; TESTED for 150 sequences | pairs, sequences |
| SEQ-A-02 | Every write of a job file leaves its status unchanged or moves it along one edge of `SyncJobState::next()`; a move the table lacks throws and writes nothing. | `ServerStateStore.php:947` | PROVED-EXHAUSTIVE: all 36 (from, to) pairs through `changeJob()`; and every write of every schedule and pair below, read from the file before and after | `testAStoredMoveIsMadeExactlyWhenTheTableHoldsIt`, `assertMovesAreInTheTable()` |
| SEQ-A-03 | `0 <= attempts <= max_attempts`; `attempts` rises by exactly 1 on each move from queued to running and changes at no other time; in every schedule of two requests it equals the number of times the engine ran. | `SyncController.php:609`, `:728` | PROVED-EXHAUSTIVE for the pairs and schedules; TESTED for sequences | pairs, sequences, `testTwoRunsOfOneJobRunItOnce` (310 schedules), `testARunAndAWorkerPassRunOneJobOnce` (587) |
| SEQ-A-04 | Once a job's status is succeeded, partial, failed or cancelled, its whole record is byte-for-byte the same after any later operation. | `SyncController.php:247`, `:720` | PROVED-EXHAUSTIVE for the pairs; TESTED for sequences | the model's `frozen` comparison |
| SEQ-A-05 | A finished job holds no API key, sealed or plain; a queued or running job holds both, sealed. | `SyncController.php:260`, `:668`, `:741`, `:887` | PROVED-EXHAUSTIVE for the pairs; TESTED for sequences | `assertRecordHoldsItsStatesFacts()` |
| SEQ-A-06 | The facts that travel with a state: queued has an integer `next_run_at`, no results and no cancel request; running has an integer `running_since` and `attempts >= 1`; a finished job has `next_run_at` null; succeeded and partial have results; failed says why or what it did. | `SyncController.php:383`, `:522`, `:960` | COUNTEREXAMPLE, fixed | Input: queue a job, run it with an engine that fails after a cancel was asked. Observed: `cancelled` with `next_run_at` still the time it was last due. Impact: a wrong field in the job's answer, nothing acted on it. Fixed at `SyncController.php:731` and `:542`. Now PROVED-EXHAUSTIVE for the pairs. |
| SEQ-A-07 | A cancel that was accepted is kept: `status = cancelled` exactly when `cancel_requested = true` on a finished job, and no job with `cancel_requested = true` is queued again. | `SyncController.php:650`, `:730`, `:876` | PROVED-EXHAUSTIVE for the pairs and for every schedule of a cancel against a run that succeeds (211), fails (157) or is to be tried again (165) | `testACancelAndARunEndTheJobOnceAndACancelThatWasAcceptedIsKept` |
| SEQ-A-08 | An Idempotency-Key that queued a job answers that job for ever; reused for another request it is refused as that; neither depends on anything else. | `SyncController.php:139` | COUNTEREXAMPLE, fixed | Input: queue 4 jobs for one pair with `P202_MAX_QUEUED_PER_PAIR=4`, the first under a key; send the first request again. Observed: 422 "Too many queued jobs" (and, for a prune job, "Invalid prune confirmation token", the first request having spent it). Required: the first job, `idempotent_replay: true`. Reachable: POST /sync/jobs retried after a lost answer while the pair's queue is full (20 by default). Impact: the caller is told the job was not queued when it was. Fixed: the key is claimed before the queue is counted and the token spent (`SyncController.php:139`, `:150`). `testAReplayIsAnsweredHoweverFullThePairsQueueIs`, `testAReplayOfAPruneJobDoesNotSpendItsTokenASecondTime`, sequences. |
| SEQ-A-09 | A job whose stored status no case names (`''`, `'done'`, `'RUNNING'`, `' queued'`, `7`, `null`, `true`, a list) is never written and never read as some state: reads answer it as stored, a cancel and every `changeJob()` throw `UnknownState` naming the job, and the file is unchanged. | `SyncJobState.php:64`, `ServerStateStore.php:933` | PROVED-EXHAUSTIVE: 8 values by 12 operations = 96 | `testAStoredStatusNoCaseNamesIsNeverMovedAndNeverRead`. One member failed before: `listJobs()` cast the status to a string, which for a list raises "Array to string conversion" (a warning in production, nothing else). Fixed at `ServerStateStore.php:1394`. |
| SEQ-A-10 | An operation that saved a job's state is not answered as a failure (CLAUDE.md #13): if it throws, the job file is unchanged and no job was queued. | `SyncController.php:303` (`noted()`) | COUNTEREXAMPLE, fixed | Input: cancel a queued job while the audit file cannot be written. Observed: the job is `cancelled`, the request throws (a 500). Same for a read, cancel, run, worker pass or request to queue that finds a run lost, and for POST /sync/jobs when its counter or event cannot be written. Impact: a caller told a cancel failed that happened; a job queued twice when the caller retries without a key. Fixed with `noted()`. Now PROVED-EXHAUSTIVE for 13 situations by 3 writes by before/after = 78: `testAFailureInWhatFollowsASavedStateIsNotAnsweredAsAFailedOperation`. |
| SEQ-A-11 | Every finished job has exactly one audit record, naming the state it ended in; an unfinished job has none; each end adds 1 to exactly one of `jobs_succeeded`, `jobs_partial`, `jobs_failed`, `jobs_cancelled`. | `SyncController.php:974`, `:461` | PROVED-EXHAUSTIVE for the pairs and every schedule, while those writes succeed. COUNTEREXAMPLE when one fails, not fixed | Input: cancel a queued job while `appendAudit()` throws once (member "queued, due" / `cancel, fail: audit` of the pairs). Observed: the job is cancelled and has no audit record, then or after any later operation; nothing writes it later. A process that dies between the end and the audit record leaves the same. Impact: GET /sync/audit lacks a job that ran. Decision for the owner: whether a worker pass should write the audit record of a finished job that has none. |
| SEQ-A-12 | Exactly one request runs a job: of two requests to run one queued job (two POST /run, or one and a worker pass), in every schedule, the engine runs once, the job ends once and `attempts = 1`. | `SyncController.php:528`, `:588`, `:602` | PROVED-EXHAUSTIVE: 310 and 587 schedules | `testTwoRunsOfOneJobRunItOnce`, `testARunAndAWorkerPassRunOneJobOnce` |
| SEQ-A-13 | A job is not tried before its `next_run_at`. | `SyncController.php:522` | COUNTEREXAMPLE, fixed | Schedule: `b:getJob a:getJob a:acquireJobLock a:getJob a:changeJob a:execute a:changeJob a:getJob b:acquireJobLock b:getJob b:changeJob b:execute …`: b read the job due, a's try failed and queued it to wait, b then started it at once. Observed: two tries in a row, `attempts = 2`, a job with `max_attempts = 2` failed without waiting. Impact: the backoff skipped when a worker pass and POST /run meet. Fixed: the time is read again under the job lock (`SyncController.php:557`). `testTwoRunsOfAJobThatFailsCountEachTryOnce` (260 schedules). |
| SEQ-A-14 | A job whose run is lost (running, started longer ago than a run may take, nobody holding its lock) is ended once by whichever request finds it: one audit record, `jobs_abandoned = 1`, `error_code = sync_worker_lost`, and it is not run again by itself. | `SyncController.php:779`, `:846` | PROVED-EXHAUSTIVE: 92, 127, 92, 162 and 164 schedules | `testALostRunIsEndedOnceWhoeverFindsIt` |
| SEQ-A-15 | Two requests under one Idempotency-Key queue one job: exactly one holds the key; the other replays that job or is told it is in flight; with different bodies the other is refused as a reused key. | `SyncController.php:197` | PROVED-EXHAUSTIVE: 36 schedules each | `testTwoRequestsUnderOneKeyQueueOneJobInEverySchedule`, `testTwoDifferentRequestsUnderOneKeyQueueOneJobAndRefuseTheOther` |
| SEQ-A-16 | A pair has at most `P202_MAX_QUEUED_PER_PAIR` jobs queued or running. | `SyncController.php:1258` | COUNTEREXAMPLE, not fixed | Schedule: with one place left, `a:listJobs b:listJobs a:createJob b:createJob`: both count the queue before either job is written, and both are queued (limit + 1). Reachable: two POST /sync/jobs for one pair at the same moment. Impact: the limit is overshot by the number of requests that meet, less one; nothing else depends on it. `testTwoRequestsAtTheQueuesLastPlaceOvershootItByAtMostOne` holds the overshoot at one for two requests and fails when the limit starts to hold. Decision for the owner: count and queue under one lock, or leave the limit approximate. |
| SEQ-A-17 | The answer of `getJob`, `cancelJob` and `runJob` carries the status the job file holds when the operation returns (one actor). | `SyncController.php:229`, `:275`, `:409` | PROVED-EXHAUSTIVE for the pairs; TESTED for sequences | the `answered another state than it left` assertion |
| SEQ-A-18 | A request to queue whose key could not be recorded: the job is queued once, the request is answered as failed, and the key answers "unknown" (recorded before the failure: the job) on every retry, never a second job. | `SyncController.php:172` | TESTED for sequences (`fail: put-before`, `put-after`) | sequences. This is a write that landed answered as failed, by the code's own decision; the key is the caller's way to know. Decision for the owner: answer 202 with the job when only the key's record failed. |

Not run: two real processes on one state directory (the schedules stand on
the atomicity of each store call); a process killed between the two writes of
`ServerStateStore::createJob()` (its event file, then its record).
