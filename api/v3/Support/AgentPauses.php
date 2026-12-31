<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\MaxxController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\TouchedStore;
use Prosper202\Database\Connection;

/**
 * Pauses what agents changed when the AI agent limits' kill switch goes on.
 * The request that turned it on pauses what it can in REQUEST_SECONDS; the
 * cron job does the rest within a minute and tries again what a platform did
 * not answer for. Nothing is deleted, and resetting the switch turns nothing
 * back on.
 */
final class AgentPauses
{
    public const REQUEST_SECONDS = 15;
    public const CRON_SECONDS = 20;
    /** Tries of one thing, each later than the last by twice as long up to an hour: about a day. */
    public const MAX_TRIES = 30;
    /** Reads of an experiment someone is changing at that moment, before its pause waits for the next try. */
    private const VERSION_TRIES = 3;

    private readonly Connection $conn;
    private readonly TouchedStore $touched;

    /** @param ?MaxxController $maxx test seam, as $ads is: the install's own when omitted */
    public function __construct(
        private readonly \mysqli $db,
        private readonly AgentGuardGate $gate,
        private readonly ?AdvertiserApi $ads = null,
        private readonly ?MaxxController $maxx = null,
    ) {
        $this->conn = new Connection($db);
        $this->touched = new TouchedStore($this->conn);
    }

    /** Every account's pauses that are due, for the cron job. One account's failure is logged and leaves the others'. */
    public static function runDue(\mysqli $db): void
    {
        $until = microtime(true) + self::CRON_SECONDS;
        foreach ((new TouchedStore(new Connection($db)))->due(time()) as $userId) {
            if (microtime(true) >= $until) {
                return;
            }
            (new self($db, AgentGuardGate::forRequest($db, '', $userId, true)))->tryRun($userId, $until);
        }
    }

    /** run(), for a caller whose own work stands whatever comes of this: the cron job goes on from where it stopped. */
    public function tryRun(int $userId, ?float $until = null): void
    {
        try {
            $this->run($userId, $until ?? microtime(true) + self::REQUEST_SECONDS);
        } catch (\Throwable $e) {
            error_log('p202: the agents\' kill switch of account ' . $userId . ' has things left to pause: ' . $e->getMessage());
        }
    }

    public function run(int $userId, float $until): void
    {
        $switch = (new GuardStore($this->conn))->killSwitch($userId);
        if ($switch !== null && !$switch['listed']) {
            // A write let through before the switch went on keeps this lock until it has run, so none is still turning something on.
            $this->gate->lock($userId);
            try {
                $this->touched->begin($userId, $switch, time());
            } finally {
                $this->gate->release($userId);
            }
        }
        $lock = 'p202_pauses_' . sha1((string) ($this->conn->fetchOne($this->conn->prepareWrite('SELECT DATABASE() AS db'))['db'] ?? '')) . '_' . $userId;
        if (!$this->locked('SELECT GET_LOCK(?, 0) AS answer', $lock)) {
            // The cron job and the request that turned the switch on: one of them is on it.
            return;
        }
        try {
            while (microtime(true) < $until && $this->pauseNext($userId)) {
            }
        } finally {
            $this->locked('SELECT RELEASE_LOCK(?) AS answer', $lock);
        }
    }

    /**
     * One try of the next thing that is due; false when none is. Under the
     * guard's lock, which a proposal a person applies holds while it runs:
     * what they turn on is taken off the list before this reads it.
     */
    private function pauseNext(int $userId): bool
    {
        $this->gate->lock($userId);
        try {
            $row = $this->touched->nextDue($userId, time());
            if ($row === null) {
                return false;
            }
            [$status, $detail] = $this->pause($userId, $row);
            $tries = (int) $row['attempts'] + 1;
            $next = null;
            if ($status === TouchedStore::PENDING && $tries >= self::MAX_TRIES) {
                $status = TouchedStore::NOT_PAUSED;
                $detail = 'Not paused in ' . $tries . ' tries, the last one now, so pause it yourself: ' . $detail;
            } elseif ($status === TouchedStore::PENDING) {
                $next = time() + min(3600, 60 * 2 ** min($tries - 1, 6));
                $detail = 'Not paused yet, and tried again by the cron job: ' . $detail;
            }
            $this->touched->tried($userId, (int) $row['pause_id'], (int) $row['changed_ms'], $status, $next, $detail, time());

            return true;
        } finally {
            $this->gate->release($userId);
        }
    }

    private function locked(string $sql, string $name): bool
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 's', [$name]);

        return (int) ($this->conn->fetchOne($stmt)['answer'] ?? 0) === 1;
    }

    /**
     * One try: what came of it, and what to tell the person.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: ?string}
     */
    private function pause(int $userId, array $row): array
    {
        $id = (string) $row['object_id'];
        try {
            return match ((string) $row['platform']) {
                TouchedStore::CHATGPT_ADS => $this->pauseAd($userId, (int) $row['connection_id'], (string) $row['level'], $id),
                TouchedStore::MAXX => $this->pauseExperiment($userId, $id),
                TouchedStore::PROSPER202 => $this->pauseOfferTest($userId, $id),
                default => [TouchedStore::BY_HAND, null],
            };
        } catch (AdConnectionInputException | ConflictException | NotFoundException | ValidationException $e) {
            // A refusal: asking again gets the same one.
            return [TouchedStore::NOT_PAUSED, $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('p202: the agents\' kill switch of account ' . $userId . ' could not pause ' . $row['level'] . ' ' . $id . ' yet: ' . $e->getMessage());

            return [TouchedStore::PENDING, $e->getMessage()];
        }
    }

    /** @return array{0: string, 1: ?string} */
    private function pauseAd(int $userId, int $connectionId, string $level, string $id): array
    {
        $campaigns = new OpenAiAdsCampaigns(new AdConnectionStore($this->conn), $this->ads ?? AdvertiserApi::fromEnvironment(ServerStateStore::forInstall($this->db)));
        $done = $campaigns->setStatus($userId, $connectionId, $level, $id, 'pause', false);
        if ($done === null) {
            return [TouchedStore::NOT_PAUSED, 'Its ad connection is removed, so Prosper202 cannot reach it: pause it in ChatGPT Ads Manager.'];
        }

        return [TouchedStore::PAUSED, ($done['unchanged'] ?? false) === true ? 'It was already paused.' : null];
    }

    /** @return array{0: string, 1: ?string} */
    private function pauseExperiment(int $userId, string $key): array
    {
        $maxx = $this->maxx ?? new MaxxController($this->db, $userId);
        for ($try = 1; $try <= self::VERSION_TRIES; $try++) {
            $status = $maxx->getExperiment($key)['data']['status'] ?? null;
            if (is_string($status) && $status !== 'running') {
                return [TouchedStore::PAUSED, 'It was not running (' . $status . ').'];
            }
            try {
                $maxx->setStatus($key, 'pause', [], false);

                return [TouchedStore::PAUSED, null];
            } catch (ConflictException $e) {
                if (($e->getDetails()['reason'] ?? null) !== 'version_conflict') {
                    throw $e;
                }
            }
        }

        return [TouchedStore::PENDING, 'It was being changed at Maxx each time this tried to pause it.'];
    }

    /** @return array{0: string, 1: ?string} */
    private function pauseOfferTest(int $userId, string $approval): array
    {
        $test = (new \Api\V3\Controllers\OfferTestsController($this->db, $userId))->pause(['approval' => $approval])['data'];

        return [TouchedStore::PAUSED, is_string($test['maxx_action'] ?? null) ? $test['maxx_action'] : null];
    }
}
