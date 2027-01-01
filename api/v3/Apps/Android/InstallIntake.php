<?php

declare(strict_types=1);

namespace Api\V3\Apps\Android;

use Api\V3\Apps\Android\Integrity\IntegrityBinding;
use Api\V3\Apps\Android\Integrity\IntegrityMode;
use Api\V3\Apps\Android\Integrity\IntegrityState;
use Api\V3\Apps\AppIdentity;
use Api\V3\Apps\AppLimits;
use Api\V3\Apps\AppPolicy;
use Api\V3\Apps\AppRegistration;
use Api\V3\Apps\AppRegistry;
use Api\V3\Apps\AppToken;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\QuotaStore;
use Api\V3\Support\ServerStateStore;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalEngine;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Http\StoredVisitorIp;
use Throwable;

/**
 * POST /apps/installs: the Android intake (plan §5.2).
 *
 * The request is pre-auth (an app binary holds no API key) and selects its
 * registration by the X-P202-App-Token header. Everything the SDK claims is
 * validated before anything is written, and everything durable commits in
 * ONE transaction — the install row, its classification, the built-in
 * install goal's outcome and ledger row, every other install-triggered
 * outcome, the MTA outbox rows and the traffic-source notifications — so a
 * failure anywhere answers 500 with nothing stored and the SDK's retry does
 * the whole job again (CLAUDE.md #13, seen from the retry side). The
 * invariant the transaction buys: an attributed, trusted install row always
 * names its conversion.
 *
 * Lock order on the install paths (the intake and the pending-click
 * settler): the install row (the INSERT here, the settler's FOR UPDATE),
 * then the click the token names (FOR UPDATE, so two installs naming one
 * click serialise on the duplicate check), then the install's goal subject
 * row, then the click again inside the ledger writer (a lock this
 * transaction already holds). The engine's own paths take a subject before
 * its click; the two orders cannot meet in a cycle, because the subject an
 * install path locks is the install's own, created in this same
 * transaction, which no other request can hold: events for an install are
 * accepted only once the install has committed and settled.
 *
 * Identity is what the sender cannot choose (CLAUDE.md #16): the install
 * is keyed on (registration, install_uuid), where the registration comes
 * from the token, the uuid is 122 random bits only the device knows, and a
 * reused uuid carrying different content is refused (409) rather than
 * answered as the stored install; the click comes only from a token whose
 * MAC verifies. Answers never carry click data the referrer did not
 * already hold.
 *
 * Abuse limits (plan §7.1, AppLimits): a new install spends one of the
 * registration's `install_cap_per_minute` before anything is written, and
 * over it is answered 429 with Retry-After with nothing stored (admit(),
 * which the events intake shares for its per-install cap). The unit is
 * given back (refund()) when the admitted request then records nothing — a
 * 503, an exception, or a concurrent request that stored the same install
 * first — so the cap counts installs recorded, not attempts; every install
 * whose token names a click of the owner's has its click-to-install time
 * recorded and flagged (ClickToInstallTime), which marks and never refuses.
 */
final class InstallIntake
{
    public const MAX_BODY_BYTES = 16384;

    private Connection $conn;
    private GoalEngine $engine;
    private MysqlGoalRepository $goals;

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(): ?string)|null $keyLoader the install-token key (tests plant one)
     * @param QuotaStore|null $quota the abuse caps' store; a ServerStateStore (on the
     *        configured state directory, read per request) unless a test plants one
     */
    public function __construct(
        private readonly \mysqli $db,
        private $clock = null,
        ?GoalEngine $engine = null,
        private $keyLoader = null,
        private readonly ?QuotaStore $quota = null,
    ) {
        $this->conn = new Connection($db);
        $this->goals = new MysqlGoalRepository($this->conn);
        $this->engine = $engine ?? new GoalEngine($this->conn, $this->goals, null, $clock);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * @return array{status: int, body: array<string, mixed>, headers?: array<string, string>}
     */
    public function receive(?string $token, string $rawBody, string $remoteIp): array
    {
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return self::error(413, 'The install body is larger than ' . self::MAX_BODY_BYTES . ' bytes');
        }
        $registration = $this->registration($token);
        if (!$registration instanceof AppRegistration) {
            return $registration;
        }

        try {
            $decoded = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return self::error(400, 'The install body is not valid JSON');
        }
        try {
            $payload = InstallPayload::fromDecoded($decoded);
        } catch (ValidationException $e) {
            return self::error(400, $e->getMessage(), ['field_errors' => $e->getFieldErrors()]);
        }
        if ($payload->appKey !== $registration->identity->appKey) {
            return self::error(422, 'This app token belongs to ' . $registration->identity->appKey . ', but the install names '
                . $payload->appKey . '. A build must present its own app\'s token.', [
                    'field_errors' => ['app_key' => 'is ' . $payload->appKey . '; the token\'s registration is ' . $registration->identity->appKey],
                ]);
        }

        $stored = $this->stored($registration->registrationId, $payload->installUuid);
        if ($stored !== null) {
            return $this->replay($stored, $payload);
        }

        // The registration's install cap (plan §7.1), after every check that
        // can refuse the body and after the replay answer, so only a request
        // that is about to store a new install spends the budget. The bucket
        // is the registration's id, which the token resolved from our own
        // table: a sender can pick which app's budget to spend (the token is
        // public), never mint a new bucket or reach another's by spelling
        // (CLAUDE.md #16, #17). Over the cap nothing is stored or counted.
        $charge = $this->admit(
            'app-install-cap:r' . $registration->registrationId,
            $registration->limits->installCapPerMinute,
            1,
            $registration,
            'install_cap_per_minute',
            'This app has reached its cap on installs a minute'
        );
        if (is_array($charge)) {
            return $charge;
        }

        // From here until the commit, every way out that records nothing —
        // a 503, the replay a concurrent duplicate is answered with, an
        // exception — gives the unit back: the cap counts installs
        // recorded, and the SDK's retry of a 5xx must not pay twice.
        $committed = false;
        try {
            $parsed = $payload->referrerStatus === 'ok' ? ReferrerParser::parse((string) $payload->installReferrer) : null;
            try {
                [$key, $edgeKey] = $this->installKeys($parsed);
                $first = InstallClassifier::fromReferrer($payload, $parsed, $key, $edgeKey);
            } catch (MissingInstallKey $e) {
                error_log('p202 android intake: ' . $e->getMessage());

                return self::error(503, 'This server cannot verify install tokens right now; retry later.', [], ['Retry-After' => '300']);
            }

            // The device's address as the click path stores a visitor's:
            // masked when the install's or the owner's privacy setting holds
            // back for it (StoredVisitorIp::forAccount()). Resolved before
            // the transaction, so the 'eu' answer's GeoIP read holds no lock.
            // The per-client rate limit keyed on the same address, in index.php.
            $storedIp = StoredVisitorIp::forAccount($this->conn, $remoteIp, $registration->userId);
            $work = fn (): array => $this->record($registration, $payload, $parsed, $first, $storedIp);
            try {
                try {
                    $done = Connection::retryLockErrors(fn (): array => $this->conn->transaction($work), timeoutTries: 1);
                } catch (Throwable $e) {
                    if (!Connection::isRetryableLockError($e)) {
                        throw $e;
                    }
                    $done = $this->conn->transaction($work);
                }
            } catch (Throwable $e) {
                if (Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                    // A concurrent request for the same install committed first.
                    $stored = $this->stored($registration->registrationId, $payload->installUuid);
                    if ($stored !== null) {
                        return $this->replay($stored, $payload);
                    }
                }
                if (Connection::isRetryableLockError($e)) {
                    // Lost the lock every time: nothing was written (the
                    // transaction rolled back), so the SDK's retry is safe and
                    // is told to make it, rather than read a bare 500.
                    error_log('p202 android intake: install ' . $payload->installUuid . ' kept losing its lock; answered 503: ' . $e->getMessage());

                    return self::error(503, 'The server is busy with this install; retry shortly.', [], ['Retry-After' => '5']);
                }
                throw $e;
            }
            $committed = true;
        } finally {
            if (!$committed) {
                $this->refund($charge, $charge->cost, 'install ' . $payload->installUuid . ' was not recorded');
            }
        }

        // Committed. What follows describes committed state; a failure here
        // still answers 200, because the install is recorded and a retry
        // would only be answered as its duplicate.
        try {
            $this->engine->finishCommitted($registration->userId, $done['post']);
        } catch (Throwable $e) {
            error_log('p202 android intake: install ' . $payload->installUuid . ' committed; its report refresh failed: ' . $e->getMessage());
        }

        $data = self::present($done['row'], false) + $this->customer($done['row'], $payload->customer);

        return ['status' => 200, 'body' => ['data' => $data]];
    }

    /**
     * Spend $cost of a registration's abuse cap (AppLimits) on $bucket, or
     * the answer that refuses the request: 429 with Retry-After over the
     * cap, and 503 — fail closed, with the reason logged by name — when the
     * cap is unreadable or its store cannot answer. Admitted, the charge,
     * which the caller hands to refund() for whatever the request then does
     * not record.
     *
     * @return QuotaCharge|array{status: int, body: array<string, mixed>, headers?: array<string, string>}
     */
    public function admit(string $bucket, ?int $cap, int $cost, AppRegistration $registration, string $column, string $overMessage): QuotaCharge|array
    {
        if ($cap === null) {
            error_log('p202 android intake: registration ' . $registration->registrationId . '\'s ' . $column
                . ' is unreadable; refusing with 503 until it is repaired');

            return self::error(503, 'This app\'s ' . $column . ' setting is unreadable, so the server cannot apply it; '
                . 'the request was not recorded. Retry later.', [], ['Retry-After' => '300']);
        }
        try {
            $window = $this->quotaStore()->reserveQuotaWindow($bucket, $cap, AppLimits::WINDOW_SECONDS, $cost);
        } catch (Throwable $e) {
            error_log('p202 android intake: the ' . $column . ' store is unavailable for registration ' . $registration->registrationId
                . '; refusing with 503: ' . $e->getMessage() . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()->getMessage() . ')' : ''));

            return self::error(503, 'The server cannot check this app\'s ' . $column . ' right now; the request was not recorded. Retry later.', [], ['Retry-After' => '60']);
        }
        $retryAfter = $window['retry_after'];
        if ($retryAfter === null) {
            return new QuotaCharge($bucket, $cost, $window['window_start'], AppLimits::WINDOW_SECONDS, $registration->registrationId, $column);
        }
        if (!is_int($retryAfter) || $retryAfter < 1) {
            throw new \LogicException('a refused quota must say how long to wait');
        }

        return self::error(429, $overMessage . ' (' . $column . ' = ' . $cap . '): nothing was recorded. Retry after ' . $retryAfter . ' s.', [
            'retry_after_seconds' => $retryAfter,
        ], ['Retry-After' => (string) $retryAfter]);
    }

    /**
     * Give back $units of what admit() charged, for a request that did not
     * record them. Never throws: it runs on the way out of a failure, and a
     * refund that cannot be made must not replace the error the caller is
     * answering with, so it is logged by bucket and left — the cap then
     * over-counts that window by $units, the direction that admits less.
     */
    public function refund(QuotaCharge $charge, int $units, string $why): void
    {
        if ($units < 1) {
            return;
        }
        $units = min($units, $charge->cost);
        try {
            $this->quotaStore()->refundQuota($charge->bucket, $charge->windowSeconds, $units, $charge->windowStart);
        } catch (Throwable $e) {
            error_log('p202 android intake: ' . $why . ', but refunding ' . $units . ' of registration ' . $charge->registrationId . '\'s '
                . $charge->column . ' (bucket ' . $charge->bucket . ') failed: ' . $e->getMessage()
                . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()->getMessage() . ')' : ''));
        }
    }

    private function quotaStore(): QuotaStore
    {
        return $this->quota ?? ServerStateStore::forInstall($this->db);
    }

    /**
     * Link the install's click to the signed customer id the body carried,
     * after commit (InstallCustomerLink). Empty when the body carried none.
     *
     * @param array<string, mixed> $row the committed install row
     * @return array{customer?: string}
     */
    public function customer(array $row, ?CustomerClaim $claim): array
    {
        if ($claim === null) {
            return [];
        }
        try {
            return ['customer' => (new InstallCustomerLink($this->conn))->link($row, $claim)];
        } catch (Throwable $e) {
            error_log('p202 android customer: install ' . (string) $row['install_uuid']
                . ' is recorded; linking its customer failed: ' . $e->getMessage());

            return ['customer' => InstallCustomerLink::NOT_LINKED];
        }
    }

    /**
     * The transaction body: insert, classify, evaluate, link.
     *
     * @param array{class: string, tokens: list<string>, fields: array<string, string|null>, raw: string, truncated: bool, meta_envelope: bool}|null $parsed
     * @param array{state: MatchState|null, reason: string, click_id: int|null} $first
     * @return array{row: array<string, mixed>, post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>}}
     */
    private function record(AppRegistration $registration, InstallPayload $payload, ?array $parsed, array $first, string $storedIp): array
    {
        $now = $this->now();
        $state = $first['state'] ?? MatchState::PENDING_CLICK;
        $reason = $first['state'] !== null ? $first['reason'] : 'Classifying.';
        $rowId = $this->insert($registration, $payload, $parsed, $state, $reason, $storedIp, $now);

        $clickId = null;
        if ($first['state'] === null) {
            $classified = $this->classifyWithClick($registration, $payload, (int) $first['click_id'], $rowId, $now, $now);
            $state = $classified['state'];
            $reason = $classified['reason'];
            $clickId = $classified['click_id'];
        }

        $settled = $this->settle($registration, $payload->test, $rowId, $state, $reason, $clickId, $now);

        return ['row' => $this->row($rowId), 'post' => $settled['post']];
    }

    /**
     * Write a classification onto the install row and, for a state that is
     * final, evaluate the install subject — in the caller's transaction.
     * Shared by the intake, the pending-click settler and the Play Integrity
     * worker. Returns the state actually written, which is not always the
     * one passed in: an attributed install under `require` leaves here as
     * whatever the integrity gate made of it.
     *
     * @return array{state: MatchState, post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>}}
     */
    public function settle(AppRegistration $registration, bool $test, int $rowId, MatchState $state, string $reason, ?int $clickId, int $now): array
    {
        if ($state === MatchState::ATTRIBUTED) {
            [$state, $reason, $clickId] = $this->integrityGate($rowId, $reason, (int) $clickId);
        }
        $trusted = (new InstallVerdict($state, $test))->trustBit($registration->policy);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_app_installs SET match_state = ?, match_reason = ?, trusted = ?, click_id = ?, settled_at = ?
             WHERE install_row_id = ?'
        );
        $this->conn->bind($stmt, 'ssiiii', [
            $state->value, mb_strimwidth($reason, 0, 255, '…', 'UTF-8'), $trusted, $clickId,
            $state->isPending() ? null : $now, $rowId,
        ]);
        $this->conn->executeUpdate($stmt);

        $post = ['ledger' => [], 'clicks' => []];
        if ($state->isPending() || $state->isRefuted()) {
            // A pending install is evaluated when it settles; a refuted one
            // (a forged or implausible claim) never reaches the goals.
            return ['state' => $state, 'post' => $post];
        }

        $this->goals->ensureBuiltinInstallGoal($registration->userId, $registration->registrationId, $now);
        $subject = $this->engine->installSubject($registration->userId, $rowId);
        $evaluated = $this->engine->evaluateInstallInTransaction($registration->userId, $subject);
        if ($subject->clickId !== null) {
            if ($evaluated['install_conversion_id'] === null) {
                throw new \RuntimeException('install ' . $rowId . ' is attributed to click ' . $subject->clickId . ' but its install goal wrote no conversion');
            }
            $link = $this->conn->prepareWrite('UPDATE 202_app_installs SET conversion_id = ? WHERE install_row_id = ?');
            $this->conn->bind($link, 'ii', [$evaluated['install_conversion_id'], $rowId]);
            $this->conn->executeUpdate($link);
        }

        return ['state' => $state, 'post' => $evaluated['post']];
    }

    /**
     * Play Integrity's `require` (plan §5.6, §5.11), applied at the one place
     * an install becomes attributed: every path — the intake, the
     * pending-click settler and the integrity worker — writes its final
     * state through settle(), so none can attribute (and pay, and notify)
     * an install whose verdict has not passed. The mode is the install's
     * own snapshot, taken when it arrived.
     *
     *   valid                      attributed, as classified
     *   pending                    pending_integrity: the worker settles it
     *   invalid, skipped           integrity_failed (refuted)
     *   anything else (missing, error, or a state require never writes)
     *                              integrity_unverified (unvouched)
     *
     * Under `off` and `observe` the classification stands whatever the
     * verdict says.
     *
     * @return array{0: MatchState, 1: string, 2: int|null}
     */
    private function integrityGate(int $rowId, string $reason, int $clickId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT integrity_mode, integrity_state, integrity_reason FROM 202_app_installs WHERE install_row_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$rowId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('install ' . $rowId . ' vanished before its integrity gate');
        }
        if (IntegrityMode::fromStored($row['integrity_mode']) !== IntegrityMode::REQUIRE) {
            return [MatchState::ATTRIBUTED, $reason, $clickId];
        }
        $why = trim((string) ($row['integrity_reason'] ?? ''));

        return match (IntegrityState::tryFrom((string) $row['integrity_state'])) {
            IntegrityState::VALID => [MatchState::ATTRIBUTED, $reason . ' Play Integrity: valid.', $clickId],
            IntegrityState::PENDING => [MatchState::PENDING_INTEGRITY, 'Click ' . $clickId . ' matches; waiting for the Play Integrity verdict this app requires.', null],
            IntegrityState::INVALID, IntegrityState::SKIPPED => [MatchState::INTEGRITY_FAILED, 'Play Integrity failed: ' . ($why !== '' ? $why : 'the verdict does not pass.'), null],
            IntegrityState::MISSING => [MatchState::INTEGRITY_UNVERIFIED, 'This app requires Play Integrity and the install carried no integrity token.', null],
            default => [MatchState::INTEGRITY_UNVERIFIED, 'This app requires Play Integrity and no verdict could be obtained'
                . ($why !== '' ? ': ' . $why : '.'), null],
        };
    }

    /**
     * Re-apply the registration's test-signal policy to the test installs
     * already stored (accept_test_signals is a live policy, as it is for
     * AdAttributionKit development postbacks): a test install whose trust
     * bit the policy now decides differently gets the new bit, and its
     * outcomes move onto its click (conversions written or revived, paid
     * and notified) or off it (conversions retired, a notification not yet
     * sent cancelled, one that went out followed by a retraction) —
     * GoalEngine::recreditInstallInTransaction().
     *
     * Each install in its own transaction, locked with its registration
     * (the settler's lock order: the install row, then its registration),
     * and judged against the registration as it is at that moment, so two
     * concurrent toggles converge on whichever committed last. Idempotent:
     * an install whose bit already matches is left alone, so re-running it
     * (updating the registration again) finishes what a failure left.
     * Pending installs are skipped: they are judged when they settle, under
     * the policy of that moment.
     *
     * @return array{examined: int, changed: int}
     */
    public function rejudgeTestInstalls(int $userId, int $registrationId): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT install_row_id FROM 202_app_installs
             WHERE registration_id = ? AND user_id = ? AND is_test = 1 AND match_state NOT IN ('pending_click', 'pending_integrity')
             ORDER BY install_row_id"
        );
        $this->conn->bind($stmt, 'ii', [$registrationId, $userId]);
        $ids = array_map(static fn (array $r): int => (int) $r['install_row_id'], $this->conn->fetchAll($stmt));

        $out = ['examined' => count($ids), 'changed' => 0];
        foreach ($ids as $rowId) {
            $work = fn (): ?array => $this->rejudgeOne($userId, $rowId);
            try {
                $done = Connection::retryLockErrors(fn (): ?array => $this->conn->transaction($work), timeoutTries: 1);
            } catch (Throwable $e) {
                if (!Connection::isRetryableLockError($e)) {
                    throw $e;
                }
                $done = $this->conn->transaction($work);
            }
            if ($done === null) {
                continue;
            }
            $out['changed']++;
            try {
                $this->engine->finishCommitted($userId, $done);
            } catch (Throwable $e) {
                error_log('p202 android policy: install ' . $rowId . ' re-judged; its report refresh failed: ' . $e->getMessage());
            }
        }

        return $out;
    }

    /**
     * One install of rejudgeTestInstalls(), in its transaction: null when
     * its trust bit already matches the policy.
     *
     * @return array{ledger: list<array<string, mixed>>, clicks: array<int, true>}|null
     */
    private function rejudgeOne(int $userId, int $rowId): ?array
    {
        $lock = $this->conn->prepareWrite(
            'SELECT i.install_row_id, i.match_state, i.is_test, i.trusted, r.*
             FROM 202_app_installs i JOIN 202_app_registrations r ON r.registration_id = i.registration_id
             WHERE i.install_row_id = ? AND i.user_id = ? LIMIT 1 FOR UPDATE'
        );
        $this->conn->bind($lock, 'ii', [$rowId, $userId]);
        $row = $this->conn->fetchOne($lock);
        if ($row === null) {
            return null; // deleted meanwhile, with its registration or by the purge
        }
        $state = MatchState::tryFrom((string) $row['match_state']);
        if ($state === null) {
            throw new \RuntimeException('install ' . $rowId . ' has an unknown match_state "' . (string) $row['match_state'] . '"');
        }
        if ($state->isPending()) {
            return null;
        }
        $bit = (new InstallVerdict($state, (int) $row['is_test'] === 1))->trustBit(AppPolicy::fromRow($row));
        $stored = $row['trusted'] === null ? null : (int) $row['trusted'];
        if ($bit === $stored) {
            return null;
        }
        $stmt = $this->conn->prepareWrite('UPDATE 202_app_installs SET trusted = ? WHERE install_row_id = ?');
        $this->conn->bind($stmt, 'ii', [$bit, $rowId]);
        $this->conn->executeUpdate($stmt);
        if ($state->isRefuted()) {
            return ['ledger' => [], 'clicks' => []]; // never evaluated, so nothing to move
        }

        $recredited = $this->engine->recreditInstallInTransaction($userId, $rowId);
        if ($bit === 1 && $state === MatchState::ATTRIBUTED && $recredited['install_conversion_id'] === null) {
            throw new \RuntimeException('install ' . $rowId . ' is attributed and now trusted but its install goal has no conversion');
        }
        $link = $this->conn->prepareWrite('UPDATE 202_app_installs SET conversion_id = ? WHERE install_row_id = ?');
        $this->conn->bind($link, 'ii', [$recredited['install_conversion_id'], $rowId]);
        $this->conn->executeUpdate($link);

        return $recredited['post'];
    }

    /**
     * Step 2 of the classification: the click the verified token names,
     * locked (the ledger's click lock), against this registration. The
     * install is attributed to the click's latest visit: its campaign, owner
     * and time.
     *
     * @return array{state: MatchState, reason: string, click_id: int|null}
     */
    public function classifyWithClick(AppRegistration $registration, InstallPayload $payload, int $clickId, int $rowId, int $receivedAt, int $now): array
    {
        $click = null;
        $row = (new MysqlConversionLedger($this->conn))->lockClick($clickId);
        if ($row !== null) {
            // The campaign's app link counts only when the campaign is the
            // click's own account's: a tracker could name another account's
            // before the API checked linked ids (229df10), and its link says
            // nothing about the click owner's apps — such a click reads as
            // having no campaign, never as a foreign app's. Its row is
            // locked after the click's.
            $link = $this->conn->prepareWrite(
                'SELECT app_registration_id FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ? LIMIT 1 FOR UPDATE'
            );
            $this->conn->bind($link, 'ii', [(int) $row['aff_campaign_id'], (int) $row['user_id']]);
            $campaign = $this->conn->fetchOne($link);
            $click = [
                'user_id' => (int) $row['user_id'],
                'campaign_id' => (int) $row['aff_campaign_id'],
                'click_time' => (int) $row['click_time'],
                'campaign_registration_id' => $campaign !== null && $campaign['app_registration_id'] !== null
                    ? (int) $campaign['app_registration_id'] : null,
            ];
        }

        $hasInstall = false;
        if ($click !== null) {
            // Under the click lock, so two installs naming one click
            // serialise here and the second sees the first.
            $dup = $this->conn->prepareWrite(
                "SELECT (SELECT COUNT(*) FROM 202_app_installs WHERE click_id = ? AND match_state = 'attributed' AND install_row_id <> ?)
                      + (SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key = 'install') AS n"
            );
            $this->conn->bind($dup, 'iii', [$clickId, $rowId, $clickId]);
            $hasInstall = (int) (($this->conn->fetchOne($dup) ?? ['n' => 0])['n']) > 0;
        }
        if ($click !== null && $click['user_id'] === $registration->userId) {
            $this->recordClickToInstallTime($registration, $payload, $rowId, $click['click_time'], $receivedAt);
        }

        return InstallClassifier::withClick(
            $payload,
            $clickId,
            $click,
            $registration->userId,
            $registration->registrationId,
            $registration->policy->attributionWindowDays,
            $hasInstall,
            $receivedAt,
            $now,
        );
    }

    /**
     * The install's click-to-install time and the tail it falls in
     * (ClickToInstallTime), written onto the row in the caller's transaction
     * whenever the token names a click of the registration's owner — on
     * every path that classifies against a click (the intake, the
     * pending-click settler, the integrity worker), whatever state follows.
     * The thresholds are the registration's when it was measured.
     */
    private function recordClickToInstallTime(AppRegistration $registration, InstallPayload $payload, int $rowId, int $clickTime, int $receivedAt): void
    {
        $seconds = ClickToInstallTime::seconds($payload->installBeginServerAt, $receivedAt, $clickTime);
        $flag = ClickToInstallTime::flag($seconds, $registration->limits);
        $unreadable = array_values(array_intersect($registration->limits->unreadable, ['ctit_min_seconds', 'ctit_max_seconds']));
        if ($unreadable !== []) {
            error_log('p202 android intake: registration ' . $registration->registrationId . '\'s ' . implode(', ', $unreadable)
                . ' is unreadable; install ' . $rowId . ' is flagged against the least trusting threshold');
        }
        $stmt = $this->conn->prepareWrite('UPDATE 202_app_installs SET ctit_seconds = ?, ctit_flag = ? WHERE install_row_id = ?');
        $this->conn->bind($stmt, 'isi', [$seconds, $flag, $rowId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * @param array{class: string, tokens: list<string>, fields: array<string, string|null>, raw: string, truncated: bool, meta_envelope: bool}|null $parsed
     */
    private function insert(AppRegistration $registration, InstallPayload $payload, ?array $parsed, MatchState $state, string $reason, string $storedIp, int $now): int
    {
        $fields = $parsed['fields'] ?? array_fill_keys([...ReferrerParser::UTM, 'gclid'], null);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_app_installs
                (user_id, registration_id, install_uuid, body_hash, store, click_id, conversion_id, match_state, match_reason, trusted,
                 is_test, has_events, referrer_status, referrer_raw, referrer_truncated,
                 utm_source, utm_medium, utm_campaign, utm_term, utm_content, gclid,
                 referrer_click_at, install_begin_at, referrer_click_server_at, install_begin_server_at,
                 install_version, google_play_instant, app_version, sdk_version, os_version,
                 integrity_mode, integrity_state, integrity_token_hash, integrity_next_at,
                 first_open_at, received_at, settled_at, raw_payload, remote_ip)
             VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, ?, NULL,
                     ?, 0, ?, ?, ?,
                     ?, ?, ?, ?, ?, ?,
                     ?, ?, ?, ?,
                     ?, ?, ?, ?, ?,
                     ?, ?, ?, ?,
                     ?, ?, NULL, ?, ?)'
        );
        // Play Integrity: the mode this install arrived under governs it for
        // good (a later change of mode re-judges nothing), and a token to
        // decode queues it for the verdict worker at once. The token itself
        // stays in raw_payload, where the worker reads it; only its hash is
        // a column, for the replay check.
        $mode = $registration->policy->integrityMode;
        $integrity = IntegrityState::onArrival($mode, $payload->integrityToken !== null);
        $queued = $integrity === IntegrityState::PENDING;
        $this->conn->bind($stmt, 'iisssssississssssiiiisissssssiiiss', [
            $registration->userId, $registration->registrationId, $payload->installUuid, $payload->fingerprint(), $payload->store,
            $state->value, mb_strimwidth($reason, 0, 255, '…', 'UTF-8'),
            $payload->test ? 1 : 0, $payload->referrerStatus, $parsed['raw'] ?? null, !empty($parsed['truncated']) ? 1 : 0,
            $fields['utm_source'], $fields['utm_medium'], $fields['utm_campaign'], $fields['utm_term'], $fields['utm_content'], $fields['gclid'],
            $payload->referrerClickAt, $payload->installBeginAt, $payload->referrerClickServerAt, $payload->installBeginServerAt,
            $payload->installVersion, $payload->googlePlayInstant === null ? null : ($payload->googlePlayInstant ? 1 : 0),
            $payload->appVersion, $payload->sdkVersion, $payload->osVersion,
            $mode->value, $integrity->value,
            $payload->integrityToken === null ? null : IntegrityBinding::tokenHash($payload->integrityToken),
            $queued ? $now : null,
            $payload->firstOpenAt, $now, $payload->raw(), $storedIp,
        ]);
        $id = $this->conn->executeInsert($stmt);
        if ($id <= 0) {
            throw new \RuntimeException('the install insert returned no id');
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $stored
     * @return array{status: int, body: array<string, mixed>}
     */
    private function replay(array $stored, InstallPayload $payload): array
    {
        if (!hash_equals((string) $stored['body_hash'], $payload->fingerprint())) {
            return self::error(409, 'install_uuid ' . $payload->installUuid . ' was already reported with different content. '
                . 'An install_uuid names one install; resend the stored body byte for byte, or mint a new id for a new install.');
        }

        // A replay links again: harmless when the first answer linked, and
        // the repair when the process died between the commit and the link.
        $data = self::present($stored, true) + $this->customer($stored, $payload->customer);

        return ['status' => 200, 'body' => ['data' => $data]];
    }

    /**
     * The registration a token names, or the answer that refuses it.
     *
     * @return AppRegistration|array{status: int, body: array<string, mixed>}
     */
    public function registration(?string $token): AppRegistration|array
    {
        $token = trim((string) $token);
        if ($token === '') {
            return self::error(400, 'Provide the app\'s token in the ' . AppToken::HEADER . ' header');
        }
        if (!AppToken::isWellFormed($token)) {
            return self::error(400, 'App tokens are 64 hexadecimal characters; use the app_token from POST /apps or GET /apps/{id}');
        }
        $registration = (new AppRegistry($this->db))->byToken($token);
        if ($registration === null) {
            return self::error(404, 'Unknown app token');
        }
        if ($registration->identity->platform !== AppIdentity::ANDROID) {
            return self::error(422, 'This app token belongs to an iOS app; installs are reported by the Android SDK. iOS installs arrive as Apple postbacks.');
        }

        return $registration;
    }

    /** @return array<string, mixed>|null */
    public function stored(int $registrationId, string $installUuid): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_app_installs WHERE registration_id = ? AND install_uuid = ? LIMIT 1');
        $this->conn->bind($stmt, 'is', [$registrationId, $installUuid]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return array<string, mixed> */
    public function installRow(int $rowId): array
    {
        return $this->row($rowId);
    }

    /** @return array<string, mixed> */
    private function row(int $rowId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_app_installs WHERE install_row_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$rowId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('install ' . $rowId . ' vanished inside its own transaction');
        }

        return $row;
    }

    /**
     * The install's key and the edge's, only when the referrer carries a
     * token (organic installs never need them, so a missing key cannot
     * refuse them). One that cannot be read is no key at all: the device
     * is told to come again.
     *
     * @param array{class: string}|null $parsed
     * @return array{?string, ?string}
     */
    private function installKeys(?array $parsed): array
    {
        if ($parsed === null || $parsed['class'] !== 'ours') {
            return [null, null];
        }
        if ($this->keyLoader !== null) {
            return [($this->keyLoader)(), null];
        }
        try {
            return [InstallTokenKey::load($this->db), InstallTokenKey::loadEdge($this->conn)];
        } catch (\RuntimeException $e) {
            error_log('p202 android intake: ' . $e->getMessage());

            return [null, null];
        }
    }

    /**
     * What the device is told: the install's own id, its state and reason,
     * its trust, where its Play Integrity verdict stands, and whether this
     * answer is a replay. Never the click, the conversion or any money.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row, bool $duplicate): array
    {
        return [
            'install_uuid' => (string) $row['install_uuid'],
            'match' => (string) $row['match_state'],
            'reason' => (string) $row['match_reason'],
            'trusted' => $row['trusted'] === null ? null : (int) $row['trusted'],
            'test' => (int) $row['is_test'] === 1,
            'integrity' => (string) $row['integrity_state'],
            'duplicate' => $duplicate,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>, headers?: array<string, string>}
     */
    public static function error(int $status, string $message, array $extra = [], array $headers = []): array
    {
        $out = ['status' => $status, 'body' => ['error' => true, 'message' => $message, 'status' => $status] + $extra];
        if ($headers !== []) {
            $out['headers'] = $headers;
        }

        return $out;
    }
}
