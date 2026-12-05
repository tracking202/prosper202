<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use DateTimeImmutable;
use DateTimeZone;
use Prosper202\Database\Connection;
use Prosper202\Learning\LearnedSetting;
use Prosper202\Learning\LearnedSettingStore;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\LearningRefresh;
use Prosper202\Learning\LearningView;
use Prosper202\Learning\Registry;
use Prosper202\Learning\Subject;
use Prosper202\Report\AccountZone;

/**
 * What Prosper202 learned from the account's own data (Prosper202\Learning):
 * GET /learning lists every registered setting and subject with the value in
 * force and why; POST /learning/refresh learns now within a time budget;
 * POST /learning/hold pins the expert default, which the cron then leaves,
 * and POST /learning/release lets it learn again (at once, within the same
 * budget).
 */
final class LearningController
{
    private const array REFRESH_KEYS = ['key', 'subject'];
    private const array PIN_KEYS = ['key', 'subject'];
    private const array SUBJECT_KEYS = ['kind', 'id'];

    private readonly Connection $conn;
    private readonly LearnedSettingStore $store;
    private readonly Registry $registry;

    public function __construct(\mysqli $db, private readonly int $userId, ?Registry $registry = null)
    {
        $this->conn = new Connection($db);
        $this->store = new LearnedSettingStore($this->conn);
        $this->registry = $registry ?? Registry::installed();
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function list(array $queryParams): array
    {
        if ($queryParams !== []) {
            $errors = [];
            foreach (array_keys($queryParams) as $k) {
                $errors[(string) $k] = 'is not a parameter here: this takes none';
            }
            throw new ValidationException('Unknown parameter', $errors);
        }

        return ['data' => $this->view()->entries($this->userId, time())];
    }

    /**
     * Learn now: every setting and subject of the account that is not held,
     * or only {"key"} and {"subject": {"kind", "id"}} when given, until
     * LearningRefresh::REQUEST_BUDGET_SECONDS; what the budget did not reach
     * is answered as left_for_later and the cron takes it.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function refresh(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::REFRESH_KEYS, 'a learning refresh');
        PayloadKeys::refuse(PayloadKeys::objectErrors($payload, 'subject', self::SUBJECT_KEYS, 'a subject', self::subjectValueErrors(...)));
        $setting = array_key_exists('key', $payload) && $payload['key'] !== null ? $this->setting($payload['key']) : null;
        $subject = isset($payload['subject']) ? self::subject($payload['subject']) : null;
        if ($setting !== null && $subject !== null) {
            $this->listedSubject($setting, $subject);
        }
        $now = time();
        $refresh = new LearningRefresh($this->conn, $this->registry, $this->store);
        $ran = $refresh->account($this->userId, $now, microtime(true) + LearningRefresh::REQUEST_BUDGET_SECONDS,
            $setting?->key(), $subject, true);
        if ($ran['ran'] === false) {
            throw new ConflictException('Learning is already running for this account (the hourly cron or another refresh). Try again in a minute.');
        }

        return ['data' => [
            'results' => array_map(static fn (array $r): array => [
                'key' => $r['key'],
                'subject' => $r['subject'] === null ? null : ['kind' => $r['subject']->kind, 'id' => $r['subject']->id],
                'outcome' => $r['outcome'],
            ] + (isset($r['reason']) ? ['reason' => $r['reason']] : []), $ran['results']),
            'learning' => $this->view()->entries($this->userId, time(), $setting?->key(), $subject),
        ]];
    }

    /**
     * Pin the expert default for one setting and subject.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function hold(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::PIN_KEYS, 'a learned setting to hold or release');
        [$setting, $subject] = $this->pinTarget($payload);
        $changed = $this->store->hold($this->userId, $setting->key(), $subject, $setting->version(), $setting->expertDefault($subject), time());

        return ['data' => ['changed' => $changed] + $this->entry($setting, $subject)];
    }

    /**
     * Undo a hold and learn that setting and subject again now, within the
     * request budget; when another run holds the account's lock it is left
     * due for the cron (relearned: false).
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function release(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::PIN_KEYS, 'a learned setting to hold or release');
        [$setting, $subject] = $this->pinTarget($payload);
        $now = time();
        $changed = $this->store->release($this->userId, $setting->key(), $subject, $setting->version(), $setting->expertDefault($subject), $now);
        $outcome = null;
        if ($changed) {
            $ran = (new LearningRefresh($this->conn, $this->registry, $this->store))
                ->account($this->userId, $now, microtime(true) + LearningRefresh::REQUEST_BUDGET_SECONDS, $setting->key(), $subject, true);
            $outcome = $ran['ran'] === true ? ($ran['results'][0]['outcome'] ?? null) : null;
        }

        return ['data' => ['changed' => $changed, 'relearned' => $outcome !== null, 'outcome' => $outcome] + $this->entry($setting, $subject)];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{0: LearnedSetting, 1: Subject}
     */
    private function pinTarget(array $payload): array
    {
        PayloadKeys::refuse(PayloadKeys::objectErrors($payload, 'subject', self::SUBJECT_KEYS, 'a subject', self::subjectValueErrors(...)));
        $errors = [];
        if (!array_key_exists('key', $payload) || $payload['key'] === null) {
            $errors['key'] = 'is required: the setting\'s key, from GET /learning';
        }
        if (!array_key_exists('subject', $payload) || $payload['subject'] === null) {
            $errors['subject'] = 'is required: {"kind": …, "id": …} from GET /learning ({"kind": "account", "id": 0} for the whole account)';
        }
        PayloadKeys::refuse($errors);
        $setting = $this->setting($payload['key']);
        $subject = self::subject($payload['subject']);
        $this->listedSubject($setting, $subject);

        return [$setting, $subject];
    }

    private function setting(mixed $key): LearnedSetting
    {
        if (!is_string($key) || $key === '') {
            throw new ValidationException('Invalid key', ['key' => 'must be a setting\'s key (text), from GET /learning']);
        }
        $setting = $this->registry->find($key);
        if ($setting === null) {
            $known = $this->registry->keys();
            throw new ValidationException('Invalid key', ['key' => "is not a learned setting: '{$key}'. "
                . ($known === [] ? 'This install learns no settings yet.' : 'Known: ' . implode(', ', $known))]);
        }

        return $setting;
    }

    /** @param array<array-key, mixed> $subject checked by subjectValueErrors() */
    private static function subject(array $subject): Subject
    {
        return new Subject((string) $subject['kind'], (int) $subject['id']);
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return array<string, string>
     */
    private static function subjectValueErrors(array $entry): array
    {
        $errors = [];
        $kind = $entry['kind'] ?? null;
        $id = $entry['id'] ?? null;
        if (!is_string($kind) || !in_array($kind, Subject::KINDS, true)) {
            $errors['kind'] = 'is required: one of ' . implode(', ', Subject::KINDS);
        }
        if (!is_int($id) || $id < 0) {
            $errors['id'] = 'is required: a whole number (0 for the account, the record\'s id otherwise)';
        } elseif (is_string($kind) && ($kind === 'account' ? $id !== 0 : $id < 1)) {
            $errors['id'] = $kind === 'account' ? 'must be 0 for the account' : 'must be the id of one of the account\'s records (1 or more)';
        }

        return $errors;
    }

    /** The subject must be one the setting learns for this account: its own records only (#27). */
    private function listedSubject(LearnedSetting $setting, Subject $subject): void
    {
        $zone = new DateTimeZone(AccountZone::read($this->conn, $this->userId));
        $ctx = new LearningContext($this->conn, $this->userId, $zone, (new DateTimeImmutable('now'))->setTimezone($zone),
            microtime(true) + LearningRefresh::REQUEST_BUDGET_SECONDS);
        foreach (LearningRefresh::listedSubjects($setting, $ctx) as $listed) {
            if ($listed->equals($subject)) {
                return;
            }
        }
        throw new NotFoundException("{$setting->key()} is not learned for {$subject->kind} {$subject->id} in this account");
    }

    /** @return array<string, mixed> */
    private function entry(LearnedSetting $setting, Subject $subject): array
    {
        $entries = $this->view()->entries($this->userId, time(), $setting->key(), $subject);
        if (count($entries) !== 1) {
            throw new \RuntimeException("Expected one learning entry for {$setting->key()} {$subject->kind} {$subject->id}, got " . count($entries));
        }

        return $entries[0];
    }

    private function view(): LearningView
    {
        return new LearningView($this->conn, $this->registry, $this->store);
    }
}
