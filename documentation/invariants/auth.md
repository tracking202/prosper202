# Invariants: who may act

Sessions and sign-in, API keys and their scopes, roles, account isolation,
the client's address, sealed secrets and AI connections. One row per rule the
code relies on. Verdicts:

- `PROVED-EXHAUSTIVE`: the real code ran on every member of the stated finite domain.
- `PROVED-MODEL`: proved for a model and a bound; the row says what ties the model to the code.
- `PROVED-ARGUMENT`: a written proof; each premise is executed or held by a named test.
- `TESTED`: generated or sampled cases, no counterexample. Not a proof.
- `COUNTEREXAMPLE`: an input executed against the real code that breaks the rule.
- `ALREADY-HELD`: an existing test or constraint holds it.

How the tests are run (one file per run, never as root):

```
php phpunit-9.phar --no-configuration --bootstrap vendor/autoload.php tests/<file>
```

The `*IntegrationTest.php` files need `P202_TEST_DB_*` and a `202-config.php`
(`tests/run-integration-suites.sh` writes one). The script under
`tests/proofs/auth/` is not run by CI.

## Scopes of an API key

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-01 | For every set S of scope tokens and every check `<area>:<action>`: `Auth::scopesSatisfy(S, c)` is true exactly when some token of S grants c under the documented grammar (`*` everything; `read`/`stage` that action in every area; `write` all three; `<area>:x` the same inside its area). | `api/v3/Auth.php:335`, the dispatcher's floor `api/v3/index.php:2150` | PROVED-EXHAUSTIVE | `ScopeLatticeTest::testAKeyPassesACheckExactlyWhenOneOfItsTokensGrantsIt`: all 2048 subsets of 11 tokens (the four global ones, three per area for two areas, the unreadable-scope marker) against 9 checks on three areas. The rule never names an area, so two held areas and one unheld stand for all 25. |
| AUTH-02 | A token more never takes an answer away. A key that passes `<area>:write` passes `<area>:read` and `<area>:stage`. `stage` passes neither read nor write. An area's tokens pass no check of another area. | `api/v3/Auth.php:335` | PROVED-EXHAUSTIVE | `ScopeLatticeTest::testATokenMoreNeverTakesAnAnswerAway`, `::testWriteImpliesReadAndStageAndStageImpliesNeither`, `::testAnAreasTokensReachNoOtherArea`, same domain. |
| AUTH-03 | A key never mints a key that passes what it does not: for every S and every valid token t, `coversScopeToken(S, t)` implies every check `[t]` passes, S passes, including the three questions asked of the token list itself (full scope; `write` or full; `read`, `write` or full). By AUTH-01 a key's access is the union of its tokens', so the rule per token is the rule per key. | `api/v3/Auth.php:386`, `UsersController::createApiKey()` and `::replaceApiKey()` (`api/v3/Controllers/UsersController.php:760`, `:884`) | PROVED-EXHAUSTIVE | `ScopeLatticeTest::testAKeyNeverMintsATokenThatPassesWhatItDoesNot`, `::testAKeyCoversItsOwnTokens`: 2048 makers by 10 mintable tokens. |
| AUTH-04 | What is stored as a scope is read back as written, and no stored scope reads as full access unless it is blank (a key from before scopes) or spells `*`. | writer `UsersController::createApiKey()` (`implode(',', …)`), reader `Auth::parseScopes()` (`api/v3/Auth.php:800`) | PROVED-EXHAUSTIVE | `ScopeLatticeTest::testAStoredScopeIsReadBackAsWritten`: each of the 79 valid tokens alone and in every ordered pair (6241 lists), as a comma list and as JSON. `::testNoStoredScopeReadsAsFullAccessUnlessBlankOrStar`: every string of 1 to 5 characters over `* , [ ] " space a :` (37448). Longer strings and other characters are not covered. |
| AUTH-05 | An AI connection's accesses are a chain (what `read` passes `propose` passes, what `propose` passes `write` passes), and the access offered for approving again passes the refused check and is no less than the key holds. | `AiConnect::scopeFor()`, `::accessToApprove()` (`api/v3/Support/AiConnect.php:188`, `:236`) | PROVED-EXHAUSTIVE | `ScopeLatticeTest::testAnAiConnectionsAccessesAreAChain`: all 75 checks (25 areas by 3 actions) by the three accesses. |

## Sessions and remember-me keys

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-06 | A user's session generation only rises: every write of `202_users.user_session_generation` is `= user_session_generation + 1`. connect.php ends a session whose generation is not the row's, so a counter set back would sign an ended session in again. | `AUTH::sessionUserStands()` (`202-config/functions-auth.php:191`), writers `SessionGeneration::BUMP`, `UserDataPurge.php:333` | PROVED-ARGUMENT | Premises: (1) the two writers are the only ones and both add one, held by `SessionGenerationOnlyRisesTest` (reads every served PHP file; a write assembled from parts is not seen, so the test also pins the list of files that name the column); (2) the column is `int unsigned NOT NULL DEFAULT 0` (`UserTables.php:80`), so 2^32-1 changes of one user are needed before it stops rising; (3) a session holds an int of 0 or more, or is compared as -1, which no row holds (`sessionGeneration()`, executed by `SessionGenerationIntegrationTest`). |
| AUTH-07 | No remember-me key outlives a change that ends the user's sign-ins (a new password, a switch-off, a removal), in any interleaving of a sign-in with the change. | `AUTH::remember_me_on_auth()` (`202-config/functions-auth.php:1117`), `202-login.php:105` to `:171` | COUNTEREXAMPLE, fixed. The fix is PROVED-MODEL. | Counterexample: `202-login.php` reads the user (`AUTH::authenticate()`), asks the survey service, then stores the key. A new password committed in between deleted the user's keys before this one existed. Executed: generation 0 read, `PasswordChange::store()` commits generation 1, the sign-in stores a key, and that key's cookie then answers `AUTH::remember_me_on_logged_out()` true. An attacker needs the old password and a sign-in in flight when the owner changes it; a loop of sign-ins with the right password is not throttled, and the window is a network round trip wide. The cost is the account: the old password's holder stays signed in for 14 days after the password change meant to lock them out. Fixed: after storing the key the sign-in reads the generation with a locking read and deletes the key when it is not the session's. `SignInAcrossAChangeIntegrationTest` runs the real sign-in in five orders against the change on a real server (two of its tests fail without the fix). Model: `python3 tests/proofs/auth/remember_me_race.py` explores every interleaving of the sign-in's steps with the change's, for both orders of the change's row write and key delete: without the fix the rule breaks; with it, it holds in all 13 and 15 interleavings under REPEATABLE READ with no deadlock. The model's lock rules are InnoDB's as documented; the integration test ties five interleavings to the real code. Not covered: under READ COMMITTED a writer that deletes the keys before writing the user's row breaks it (8 of 32 interleavings); no writer in the tree has that order and the app does not set the isolation level (MariaDB and MySQL default to REPEATABLE READ). |

## Roles

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-08 | The seeded roles are a ladder: each of roles 1 to 5 holds every permission of the role below it, and Super user differs from Admin by `add_edit_delete_admin` alone. The roles `Auth::isAdmin()` reads by name are the two the management rules read by id (1 and 2). | `Auth::isAdmin()` (`api/v3/Auth.php:430`), `::requireMayManageUser()` (`:483`), `User::hasPermission()` | PROVED-EXHAUSTIVE | `UserManagementLadderIntegrationTest::testEachRungHoldsEveryPermissionOfTheRungsBelowIt`, `::testTheRolesReadAsAdminByNameAreTheTwoReadById`, on the tables `DataSeeder` writes. |
| AUTH-09 | Without `add_edit_delete_admin` nobody grants Admin or Super user and nobody changes the roles of an account holding either; nobody changes user 1's roles or grants Super user; only user 1 acts on user 1. So the set of Admin and Super user accounts is the same after any sequence of role changes by accounts without that permission. | `Auth::requireMayManageUser()`, `::requireMayChangeRoles()`, `::requireMayDeleteUser()` (`api/v3/Auth.php:483` to `:565`), `api/v3/index.php:1491` to `:1516` | PROVED-EXHAUSTIVE for one step; PROVED-ARGUMENT for sequences | `UserManagementLadderIntegrationTest::testTheChecksAnswerTheRuleForEveryActorTargetAndGrant`: the real checks on a real server for every subset of the six roles for the actor (64), the actor as user 1 and as another user, the target as user 1, the actor itself and a third user with seven role sets, and every grant or none: 1152 cases by 7 grants, compared with the rule written out and with the three consequences directly. Sequences: a permitted step by an actor without the permission grants only roles 3 to 6 and changes only accounts holding neither role 1 nor 2 (the exhausted step), so it changes no input of the rule (who holds role 1 or 2); by induction no sequence does. |
| AUTH-10 | A role more never takes a management answer away, for a target that is not the actor. | same | PROVED-EXHAUSTIVE | same test, its last block: every permitted answer is still permitted with each role added (over 1000 comparisons). For the actor as its own target the rule is not monotone by design: an Admin may not change its own Admin account. |

## Sign-in throttle

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-11 | A failed sign-in is counted under every spelling the sign-in finds the account by: if `202_users.user_name = ?` finds the account for spellings a and b, ten failures logged as a throttle an attempt as b. | `AUTH::is_rate_limited()`, `::count_recent_failures()` (`202-config/functions-auth.php:1333`, `:1350`), `AUTH::LOGIN_SELECT` | PROVED-EXHAUSTIVE | `SignInThrottleCountsEveryNameIntegrationTest`: the 128 spellings of one name by case and by an accent on its vowels, all of which the lookup accepts under `utf8mb4_general_ci`; all 16384 pairs, the real statements on a real server. Other names and other collations of an older install's columns are not covered. |
| AUTH-19 | At most 10 failed password checks for one account are made in 15 minutes. | `202-login.php:87` (the check) and `:161` (the log row) | COUNTEREXAMPLE, not fixed | The check and the log row are two statements with the password check between them, so requests in flight together all pass the check. Executed against the real `AUTH::is_rate_limited()` and `SignInLog::append()`: with 9 failures logged, 40 requests each ask the throttle before any logs its failure; all 40 pass, and 49 failed guesses are in the window. Reachable by anyone who can open as many connections as the server has PHP workers. The cost is a guessing rate of 9 plus the number of workers per window instead of 10. Decision for the owner (below). |

## Account isolation

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-12 | For every GET route of the v3 API and every other account B: no answer to B carries a row of account A. | every controller's `user_id = ?` (`api/v3/Controller.php:793`, `:930`), the joins of #27 | TESTED | `AccountIsolationServedIntegrationTest`: all 155 GET registrations of `api/v3/index.php`, served by `php -S` over a real database. A holds one row in each of 162 tables, the marker in every text column and one id in every id column, so `{id}` names A's row on every route. An Admin and a Campaign manager of other accounts ask each route plainly and with four filters naming A's account and rows (1550 requests): nothing of A's is answered, except to the Admin on the four routes listed in the test with why (`/users`, `/users/{id}`, `/system/errors`, `/system/login-log`). A itself is shown its rows on 73 routes, which is how many the probe can see; on 9 routes A's fixture rows answer 500, and those prove nothing. Not a proof: one fixture, no route-specific parameters, no writes, and a leak of numbers alone is not seen. |
| AUTH-24 | A session's data scope is one rule when the publisher flag is absent. | `DataScope::userId()` | ALREADY-HELD | `PublisherSessionReadsTest`. |

## The client's address

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-13 | From a peer that is no listed proxy, the address is REMOTE_ADDR whatever headers are sent. No setting trusts every address (`0.0.0.0/0`, `::/0` and any malformed entry trust nothing). | `VisitorIp::resolve()` (`202-config/Http/VisitorIp.php:155`), `TrustedProxies::parse()` | PROVED-EXHAUSTIVE | `VisitorIpClientCannotChooseTest::testFromAnUnlistedPeerTheAnswerIsThePeerWhateverIsSent` (6 settings, every client-written X-Forwarded-For of up to 2 hops from 7, 8 Forwarded headers, each of the 10 forwarding headers), `::testNoSettingTrustsEveryAddress`. |
| AUTH-14 | Behind a listed proxy that appends the address it was reached from to X-Forwarded-For or to Forwarded, the answer is the appended address or the proxy's own; never an address the client wrote. | `VisitorIp::walk()` (`202-config/Http/VisitorIp.php:187`) | PROVED-EXHAUSTIVE | `::testBehindAProxyThatAppendsToXForwardedForTheAnswerIsTheAppendedHopOrTheProxy` (400 client-written chains by 8 client-written Forwarded headers), `::testBehindAProxyThatAppendsToForwardedTheAnswerIsTheAppendedNodeOrTheProxy`. Premise, not checked by code: the listed proxy appends. A listed proxy that sets only a single-value header and appends to neither chain hands a client-written X-Forwarded-For hop through as the answer. |
| AUTH-15 | What the client sends does not change the answer. | `VisitorIp::resolve()` (`202-config/Http/VisitorIp.php:177`), `::xffHops()` (`:207`) | COUNTEREXAMPLE, not fixed | A client behind a listed proxy turns the answer from its own address into the proxy's in two ways. (1) It sends a Forwarded header of its own while the proxy appends to X-Forwarded-For (Cloudflare does): the two chains name different clients, and the answer is the peer. (2) It sends 20 hops: the chain is over `MAX_HOPS` and the answer is the peer. Executed: peer `10.0.0.1` listed, `X-Forwarded-For: 203.0.113.9` answers `203.0.113.9`; with `Forwarded: for=198.51.100.1` added, or with 20 hops in front, it answers `10.0.0.1`. Reachable by any visitor of an install behind Cloudflare, which is the default trust. The cost: that visitor's clicks and sign-in attempts are recorded under the proxy's address, so an IP filter, the per-address throttle and the location lookup see Cloudflare's edge, not the visitor. Both are the documented behaviour (the class comment, rules 3 and 5). Decision for the owner (below). |

## Sealed secrets, AI connections, keys

| Id | Rule | Relied on at | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| AUTH-16 | `open(seal(p)) = p` under the same key and associated data, and nothing else opens: no single-bit change of the envelope, no single-bit change of the key, no truncation, no other associated data, no other version mark. | `SealedSecret` (`202-config/Security/SealedSecret.php`), its four stores | PROVED-EXHAUSTIVE for the stated sets; one COUNTEREXAMPLE, fixed | `SealedSecretEveryBitTest`: every plaintext length 0 to 300; for one sealed value all 448 single-bit changes of the envelope, all 256 of the key, every truncation. That is every member of those sets for one value, not a proof of AES-GCM. Counterexample: `open(seal(''))` threw "not a sealed value", because an envelope of nonce and tag with no ciphertext was read as too short. No caller seals an empty secret (`IntegrationSecretStore::put()` refuses one, the others seal JSON), so it cost nothing; `open()` now accepts it, and the tag is still checked. |
| AUTH-17 | An AI connection's approval code is exchanged at most once, for the approval issued under it. | `ServerStateStore::consumeConnectCode()` (`api/v3/Support/ServerStateStore.php:1297`), `AiConnect::exchange()` | TESTED | `ConnectCodesStatefulTest`: 60 generated sequences of up to 14 issues, exchanges and looks over four codes against the real store, beside a model. `AiConnectTest::testACodeWorksOnceAndOnlyWithItsVerifier` holds the single case. Two exchanges at once are ordered by the store's file lock, which neither test runs. |
| AUTH-20 | An API key authenticates as its own user, and no other spelling of it authenticates: the lookup is injective on the key's bytes. | `ApiKeyStore::matchKey()` (`202-config/User/ApiKeyStore.php:144`), `Auth::fromRequest()` | PROVED-EXHAUSTIVE | `ApiKeyMatchIsExactIntegrationTest`, on a real server, for a key stored hashed and for one not hashed yet: all 63 other spellings by case, and six by accent, length and wildcard, are refused; two users whose keys differ by case each authenticate as themselves. One key; SHA-256 collisions are assumed away. |
| AUTH-18 | Seeding the role tables twice leaves them as seeding once does. | `DataSeeder::seedRolePermissions()` (`INSERT IGNORE`), `202_role_permission` | COUNTEREXAMPLE, not fixed | `202_role_permission` has no unique key, so `INSERT IGNORE` ignores nothing: a second `seed()` on one database leaves 100 rows where the first left 50 (executed). Reachable only where the seeding runs twice; the installer runs it once. No check is affected (every reader asks for one row or DISTINCT). A unique key is a schema change for the owner. |
| AUTH-21 | The session token comparison refuses an empty or non-string token on either side. | `AUTH::csrf_token_matches()` (`202-config/functions-auth.php:1302`) | ALREADY-HELD | `AuthClassTest::testCsrfTokenMatchesFailsClosedOnEveryEmptyOrNonStringSide`, `SessionTokenComparedOnlyByAuthTest`. |
| AUTH-22 | A deleted or switched-off user's key authenticates on none of v1, v2, v3. | `Auth::fromRequest()`, `api/v1`, `api/v2` | ALREADY-HELD | `ApiKeyAuthPathScopeTest`, `DeactivatedUserKeyInstanceTest`, `DeletedUserApiAccessIntegrationTest`. |
| AUTH-23 | A password-reset key sets one password, and the page and the write agree on when it has expired. | `202-pass-reset.php:38`, `PasswordChange::store()` | ALREADY-HELD (single use); PROVED-ARGUMENT (expiry) | Single use: `PasswordResetLinkUsedOnceIntegrationTest`. Expiry: the page refuses when `now - issued > K`, the write accepts when `issued >= now - K`, which over the integers is `now - issued <= K`, the complement; both read `PasswordChange::RESET_KEY_SECONDS`; the write's side is executed by `PasswordResetLinkUsedOnceIntegrationTest::testAKeyThatNoLongerAllowsTheResetStoresNothing`. A user holds one key because it is one column. |

## Counterexamples: the reproductions

AUTH-07, before the fix (`tests/Auth/fixtures/sign-in-runner.php` with `P202_SIR_BETWEEN=password`):

```
@@RESULT {"accepted":true,"generation":0,"uncaught":null}
202_auth_keys: 1 row for the user        202_users.user_session_generation: 1
remember-me-key-runner.php cookie  ->  ANSWERED true
```

AUTH-15:

```php
$t = Prosper202\Http\TrustedProxies::parse('10.0.0.0/8');
$own = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'];
Prosper202\Http\VisitorIp::fromServer($own, $t);                                              // 203.0.113.9
Prosper202\Http\VisitorIp::fromServer($own + ['HTTP_FORWARDED' => 'for=198.51.100.1'], $t);   // 10.0.0.1
Prosper202\Http\VisitorIp::fromServer(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR'
    => implode(', ', [...array_fill(0, 20, '198.51.100.1'), '203.0.113.9'])], $t);            // 10.0.0.1
```

AUTH-19:

```php
for ($i = 0; $i < 9; $i++) { $log->append('burst', '192.0.2.1', SignInOutcome::Failed, [], ''); }
for ($w = 0; $w < 40; $w++) { $passed += AUTH::is_rate_limited($db, 'burst', '') ? 0 : 1; }   // 40
for ($w = 0; $w < $passed; $w++) { $log->append('burst', '192.0.2.1', SignInOutcome::Failed, [], ''); }
// 49 failed rows for 'burst' inside one window; the limit is 10
```

AUTH-18: `(new DataSeeder($db))->seed();` twice, then `SELECT COUNT(*) FROM 202_role_permission` answers 100.

## Decisions for the owner

1. AUTH-15, the visitor's address behind a listed proxy. (a) Walk only the last `MAX_HOPS` hops of a long chain instead of answering the peer: the hops a proxy appended are at the right end, so padding on the left would change nothing. (b) Say which header the listed proxies append to, and ignore the other, so a client's own Forwarded header cannot make the two disagree. (a) is local; (b) is a setting. Neither is made here because both change behaviour the class documents.
2. AUTH-19, the sign-in throttle under concurrency. Accept the burst and say so where the limit is defined (as `AiConnect::tokenWithFailureBudget()` does), or count the attempt before the password is checked.
3. AUTH-18, a unique key on `202_role_permission (role_id, permission_id)`: a schema change, so a step in the next version's upgrade.
4. AUTH-14's premise: whether Settings should warn when a listed proxy is one that appends to neither chain.
