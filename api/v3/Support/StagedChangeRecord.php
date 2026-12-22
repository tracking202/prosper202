<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;

/**
 * The record a staged change is about, read now, in the proposer's account
 * and with the reader's own permissions: through the API's own GET (a
 * delete's through its dry run, which says what else goes; a ChatGPT Ads
 * write's through its dry run, which asks OpenAI).
 *
 * state: 'read'; 'new' for a write that makes a record; 'gone' when there is
 * none any more; 'unavailable' when it could not be read, with a note saying
 * why. A failed database read is none of these: it throws.
 */
final class StagedChangeRecord
{
    /** The dry runs that say what would change; every other route's record is read with a GET. */
    private const DRY_RUN_PATHS = '#^/ad-connections/[^/]+/(campaigns|ad-groups|ads)/[^/]+/(pause|activate|template|event-settings)$#D';

    /** @var array<string, ?string> */
    private array $names = [];

    /**
     * @param \Closure(string, string, array<string, mixed>, 'get'|'delete_preview'|'dry_run'): mixed $read
     *        runs one read in the proposer's account, the route's own checks first, and answers its `data`;
     *        null for a path no route serves
     */
    public function __construct(private readonly Auth $auth, private readonly \Closure $read)
    {
    }

    /**
     * @param array<string, mixed> $change the stored change
     * @return array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed}
     */
    public function read(array $change): array
    {
        $method = strtoupper((string) ($change['method'] ?? ''));
        $path = (string) ($change['path'] ?? '');
        $payload = is_array($change['payload'] ?? null) ? $change['payload'] : [];
        $words = StagedChangeReview::describe($method, $path);
        if ($words === null) {
            return self::answer('unavailable', null, 'This server no longer knows this kind of change.');
        }
        $area = Auth::scopeAreaForPath($path);
        if ($area === null || !$this->auth->hasScope($area . ':read')) {
            return self::answer('unavailable', null, 'This API key may not read the record.');
        }
        try {
            if ($method === 'DELETE') {
                $preview = ($this->read)('DELETE', $path, [], 'delete_preview');
                if (is_array($preview)) {
                    return self::answer('read', $preview['record'] ?? $preview['goal'] ?? null, self::said($preview), [], [
                        'cascade' => $preview['cascade'] ?? [],
                        'in_use_by' => $preview['in_use_by'] ?? [],
                    ]);
                }
            }
            if ($method === 'POST' && preg_match(self::DRY_RUN_PATHS, $path) === 1) {
                $preview = ($this->read)($method, $path, $payload, 'dry_run');
                if (is_array($preview)) {
                    return self::answer('read', $preview['record'] ?? null, null, is_array($preview['change'] ?? null) ? $preview['change'] : []);
                }
            }
            if ($words['read'] === null) {
                return self::answer('new', null, null);
            }
            $data = ($this->read)('GET', $words['read'], [], 'get');
            if ($data === null) {
                return self::answer('unavailable', null, 'This server has no way to read the record.');
            }
            if ($words['pick'] !== null) {
                $data = self::pick($data, $words['pick'][0], $words['pick'][1]);
                if ($data === null) {
                    return self::answer('gone', null, null);
                }
            }

            return self::answer('read', $data, null);
        } catch (NotFoundException) {
            return self::answer('gone', null, null);
        } catch (AuthException $e) {
            if ($e->getCode() >= 500) {
                throw $e;
            }

            return self::answer('unavailable', null, 'Your role may not read the record: ' . $e->getMessage());
        } catch (UpstreamUnavailableException | TooManyRequestsException | ConflictException | ValidationException $e) {
            return self::answer('unavailable', null, $e->getMessage());
        }
    }

    /**
     * The name of the proposer's record at $path, or null when it is not
     * theirs, not readable or has none. A role is read from the list of
     * them: `/users/roles#<id>`.
     */
    public function nameAt(string $path): ?string
    {
        if (array_key_exists($path, $this->names)) {
            return $this->names[$path];
        }
        $area = Auth::scopeAreaForPath($path);
        $name = null;
        if ($area !== null && $this->auth->hasScope($area . ':read')) {
            try {
                [$from, $role] = explode('#', $path, 2) + [1 => null];
                $data = ($this->read)('GET', $from, [], 'get');
                if ($role !== null) {
                    $data = ['name' => self::pick($data, 'role_id', $role)['role_name'] ?? null];
                }
                $name = is_array($data) ? StagedChangeReview::nameOf($data) : null;
            } catch (NotFoundException) {
                $name = null;
            } catch (AuthException $e) {
                if ($e->getCode() >= 500) {
                    throw $e;
                }
            }
        }

        return $this->names[$path] = $name;
    }

    /**
     * What a delete's preview says in words, and that it would be refused:
     * why, or what still uses the record.
     *
     * @param array<array-key, mixed> $preview
     */
    private static function said(array $preview): ?string
    {
        $said = [];
        foreach (['effect', 'note', 'kept'] as $key) {
            if (is_string($preview[$key] ?? null) && $preview[$key] !== '') {
                $said[] = rtrim($preview[$key], '.') . '.';
            }
        }
        if (is_string($preview['refused'] ?? null) && $preview['refused'] !== '') {
            $said[] = 'It is refused as things are: ' . rtrim($preview['refused'], '.') . '.';
        }
        $users = [];
        foreach (is_array($preview['blocked_by'] ?? null) ? $preview['blocked_by'] : [] as $kind => $ids) {
            if (is_array($ids) && $ids !== []) {
                $users[] = str_replace('_', ' ', (string) $kind) . ' ' . implode(', ', array_filter($ids, 'is_scalar'));
            }
        }
        if ($users !== []) {
            $said[] = 'It is refused for as long as these use it: ' . implode('; ', $users) . '.';
        }

        return $said === [] ? null : implode(' ', $said);
    }

    /** @return array<string, mixed>|null */
    private static function pick(mixed $data, string $key, string $value): ?array
    {
        if (is_array($data) && !array_is_list($data) && is_array($data['entries'] ?? null)) {
            $data = $data['entries'];
        }
        foreach (is_array($data) ? $data : [] as $row) {
            if (is_array($row) && isset($row[$key]) && (string) $row[$key] === $value) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{state: string, record: mixed, note: ?string, changes: array<string, mixed>, also: mixed}
     */
    private static function answer(string $state, mixed $record, ?string $note, array $changes = [], mixed $also = null): array
    {
        return ['state' => $state, 'record' => $record, 'note' => $note, 'changes' => $changes, 'also' => $also];
    }
}
