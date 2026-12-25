<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\AuthException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\TimeBound;
use Prosper202\Audit\AuditContext;
use Prosper202\Audit\AuditLog;
use Prosper202\Audit\AuditRetention;
use Prosper202\Audit\AuditTables;
use Prosper202\Audit\AuditTrail;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * GET /audit: what was written, by whom, when and from where, in the order
 * it was committed. An account reads its own; an administrator any
 * account's, or the whole install's with user_id=all.
 */
final class AuditController
{
    public const PARAMS = ['entity', 'entity_id', 'action', 'surface', 'actor_user_id', 'time_from', 'time_to', 'user_id', 'order', 'cursor', 'limit'];

    /** How long a read waits for the lines not yet in the chain; the cron job adds the rest. */
    private const SEAL_SECONDS = 5;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly bool $admin,
        private readonly AuditContext $who
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, complete: bool, recording: bool}
     */
    public function list(array $params): array
    {
        PayloadKeys::refuseUnknown($params, self::PARAMS, 'an audit filter');
        $limit = QueryInt::param($params, 'limit', 100, 1, AuditLog::MAX_LIMIT, 'entries to list');
        $cursor = QueryInt::param($params, 'cursor', 0, 0, PHP_INT_MAX, 'the seq of the last entry read');
        $order = $params['order'] ?? 'desc';
        if ($order !== 'asc' && $order !== 'desc') {
            throw new ValidationException('Invalid order', ['order' => 'asc (oldest first) or desc (newest first, the default)']);
        }
        $account = $this->account($params);
        $filters = $this->filters($params);
        $log = $this->log();
        $sealed = $this->guard(fn (): array => $log->seal(time() + self::SEAL_SECONDS));
        $entries = $this->guard(fn (): array => $log->entries($account, $filters, $cursor, $order === 'asc', PageRows::fetchLimit($limit)));
        [$entries, $more] = PageRows::cut($entries, $limit);

        return [
            'data' => $entries,
            'next_cursor' => $more ? (string) $entries[count($entries) - 1]['seq'] : null,
            'complete' => $sealed['complete'],
            'recording' => AuditTrail::isWatching(),
        ];
    }

    /**
     * GET /audit/verify: whether the chain and the lines are as they were
     * written, and whether an entry noted earlier (seq and hash) still is.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function verify(array $params): array
    {
        PayloadKeys::refuseUnknown($params, ['seq', 'hash'], 'an audit check');
        $seq = QueryInt::param($params, 'seq', 0, 1, PHP_INT_MAX, 'an entry noted earlier');
        $hash = $params['hash'] ?? '';
        if (!is_string($hash) || ($hash !== '' && preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) || ($seq === 0) !== ($hash === '')) {
            throw new ValidationException('Invalid audit check', ['hash' => 'Send seq and hash together: an entry\'s seq and its entry_hash, 64 hex digits']);
        }
        $log = $this->log();
        $this->guard(fn (): array => $log->seal(time() + self::SEAL_SECONDS));
        $found = $this->guard($log->verify(...));
        if ($seq > 0) {
            $held = $this->guard(fn (): ?string => $log->hashOf($seq));
            $found['noted'] = ['seq' => $seq, 'matches' => $held !== null && hash_equals($held, $hash)];
            if (!$found['noted']['matches']) {
                $found['intact'] = false;
                $found['problems'][] = $held === null
                    ? 'the chain has no entry ' . $seq . ', which was noted earlier'
                    : 'entry ' . $seq . ' is not the one noted earlier: the chain was written again';
            }
        }
        $found['recording'] = AuditTrail::isWatching();

        return ['data' => $found];
    }

    /** @return array{data: array<string, mixed>} */
    public function settings(): array
    {
        $state = $this->guard($this->log()->state(...));

        return ['data' => [
            'retention_days' => $state['retention_days'],
            'entries' => $state['seq'],
            'recording' => AuditTrail::isWatching(),
        ]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function setSettings(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['retention_days'], 'the audit log\'s settings');
        $days = QueryInt::required($payload, 'retention_days', 0, AuditRetention::MAX_DAYS, 'days to keep lines, 0 for ever');
        if ($days !== 0 && $days < AuditRetention::MIN_DAYS) {
            throw new ValidationException('Invalid retention_days', [
                'retention_days' => '0 keeps every line; otherwise ' . AuditRetention::MIN_DAYS . ' days or more',
            ]);
        }
        $this->guard(function () use ($days): void {
            (new AuditRetention(new Connection($this->db)))->setDays($days, $this->who);
        });

        return $this->settings();
    }

    /** @param array<string, mixed> $params */
    private function account(array $params): ?int
    {
        $asked = $params['user_id'] ?? '';
        if ($asked === '') {
            return $this->userId;
        }
        $account = $asked === 'all' ? null : QueryInt::param($params, 'user_id', 0, 0, 4294967295, 'an account, or "all"');
        if ($account !== $this->userId && !$this->admin) {
            throw new AuthException('Only an administrator reads the audit log of other accounts.', 403);
        }

        return $account;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, int|string>
     */
    private function filters(array $params): array
    {
        $filters = [];
        $errors = [];
        foreach (
            [
            'entity' => ['/\A[a-z0-9-]{1,64}\z/', 'an entity as the log names it: campaigns, trackers, users, ...'],
            'entity_id' => ['/\A[A-Za-z0-9_-]{1,64}\z/', 'one record\'s id'],
            'action' => ['/\A[a-z_]{1,16}\z/', 'create, update, delete, or another action the log names'],
            'surface' => ['/\A(?:' . implode('|', AuditContext::SURFACES) . ')\z/', 'one of ' . implode(', ', AuditContext::SURFACES)],
            ] as $name => [$form, $words]
        ) {
            $value = $params[$name] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || preg_match($form, $value) !== 1) {
                $errors[$name] = $words;
                continue;
            }
            $filters[$name] = $value;
        }
        if (isset($filters['entity']) && !in_array($filters['entity'], AuditTables::entities(), true)) {
            $errors['entity'] = 'one of ' . implode(', ', AuditTables::entities());
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid audit filter', $errors);
        }
        $actor = QueryInt::param($params, 'actor_user_id', 0, 1, 4294967295, 'the user who made the change');
        if ($actor > 0) {
            $filters['actor_user_id'] = $actor;
        }
        [$from, $to] = TimeBound::window($params, fn (): string => $this->guard(
            fn (): string => AccountZone::read(new Connection($this->db), $this->userId)
        ));

        return $filters + array_filter(['time_from' => $from, 'time_to' => $to], static fn (?int $t): bool => $t !== null);
    }

    private function log(): AuditLog
    {
        return new AuditLog(new Connection($this->db));
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function guard(callable $work): mixed
    {
        try {
            return $work();
        } catch (\RuntimeException | \mysqli_sql_exception $e) {
            throw new DatabaseException('The audit log could not be read: ' . $e->getMessage(), $e);
        }
    }
}
