<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\SyncException;
use Api\V3\RequestContext;
use Prosper202\Database\InstallId;

class ServerStateStore implements QuotaStore
{
    public const int DEFAULT_RETENTION = 5000;

    /** Which key made a change ('' for a page): kept for changesByKey(), not served by the feed. */
    private const string KEY_REF = 'key_ref';

    /**
     * A change is recorded by rewriting the file it goes in, so an entity's
     * change file holds only its newest: past twice this many, all but this
     * many move to its older file (olderChangesPath()).
     */
    private const int RECENT_CHANGES = 100;

    /**
     * How long a recorded Idempotency-Key stays replayable, and how many may
     * share one shard. Retries happen within seconds or minutes, so a day is
     * generous; the age bound is what keeps a busy caller's shard small,
     * with the count a backstop for a caller that outruns it. Past either
     * bound a key is forgotten and its retry executes again — which is why
     * neither bound is tight.
     */
    private const int IDEMPOTENCY_RETENTION_SECONDS = 86400;
    private const int IDEMPOTENCY_RETENTION = 500;

    /**
     * Staged-change statuses that are finished, and so safe to prune once a
     * user's ledger passes the retention cap. `staged` is awaiting a
     * decision; `applying` is mid-dispatch, and dropping one loses the
     * record its own handler is about to write its outcome into. Only
     * terminal states are prunable.
     */
    private const array PRUNABLE_CHANGE_STATUSES = ['applied', 'discarded', 'apply_interrupted'];

    /**
     * How many proposals one user may have awaiting a decision. Pruning only
     * reclaims resolved and expired records, so without a bound on the live
     * queue a propose-only key can grow its ledger for a whole TTL — and
     * every later stage and list reads and rewrites that file. An approval
     * queue this deep is unusable by a human anyway; the cap turns a latency
     * and disk problem into an explicit refusal naming what to do.
     * P202_STAGED_CHANGE_MAX_PENDING raises it for larger staged imports.
     */
    private const int DEFAULT_MAX_PENDING_CHANGES = 1000;

    /** The directories a store keeps its records in, inside its base directory. */
    private const array STATE_DIRS = [
        'idempotency', 'changes', 'jobs', 'audit', 'locks', 'tokens', 'manifests', 'metrics', 'rate_limits',
        'traces', 'staged_changes',
    ];

    /** What an install's directory inside P202_SERVER_STATE_DIR is called, before the hash of its id. */
    private const string INSTALL_DIR_PREFIX = 'install-';

    /**
     * Records a database restore makes wrong (P4QS): an Idempotency-Key
     * recorded after the dump replays a create the restore took away, and a
     * staged change, change-feed entry, sync job or manifest recorded after
     * it describes data the database no longer has. Each is stamped with the
     * database epoch it was written at (state_epoch); those stamped past the
     * database's epoch are set aside, and kept 30 days. Files holding many
     * records ('items') are split record by record; the others are one record.
     */
    private const array RESTORE_SENSITIVE_ITEM_DIRS = ['idempotency', 'staged_changes', 'changes'];
    private const array RESTORE_SENSITIVE_RECORD_DIRS = ['jobs', 'manifests'];

    /** The stamp a restore-sensitive record carries: the database epoch it was last written at. */
    private const string EPOCH_STAMP = 'state_epoch';

    /** The file beside the records that holds the highest database epoch (StateEpoch) they were written at. */
    private const string EPOCH_FILE = 'epoch.json';

    /** The restored-* directories whose notice the owner dismissed (restoreNotices()). */
    private const string RESTORE_NOTICES_FILE = 'restore-notices.json';

    /** How long a restored-* directory is kept before it is removed. */
    public const int SET_ASIDE_KEPT_SECONDS = 30 * 86400;

    /** How long a restored-* directory that could not be removed waits before it is tried again. */
    private const int SET_ASIDE_RETRY_SECONDS = 86400;
    private const string SET_ASIDE_NAME = '/\Arestored-(\d{8}T\d{6}Z)-[0-9a-f]{6}\z/';

    /** A sync job's statuses once it has ended; none of them changes again. */
    public const array FINISHED_JOB_STATUSES = ['succeeded', 'failed', 'cancelled', 'partial'];

    /**
     * How long a settled sync job (settleJob()) and its event log are kept
     * after it was settled (documentation/api/16-sync.md). Longer than an
     * Idempotency-Key replays the 202 that names it.
     */
    public const int SETTLED_JOB_KEPT_SECONDS = 30 * 86400;

    private readonly string $baseDir;

    /** Whether this store has checked its records against the database's epoch (once, before the first use of them). */
    private bool $restoreChecked = false;

    /**
     * @param (\Closure(): string)|null $installId The install's id
     *        (Prosper202\Database\InstallId), which names the directory used:
     *        the default one, or the install's own inside
     *        P202_SERVER_STATE_DIR. Not called for $baseDir. The served tree
     *        builds stores with forInstall().
     */
    public function __construct(
        ?string $baseDir = null,
        ?\Closure $installId = null,
        private readonly ?StateEpoch $epoch = null
    ) {
        $this->baseDir = rtrim($baseDir ?? $this->resolveDefaultBaseDir($installId), '/');
        $this->ensureDir($this->baseDir);
        foreach (self::STATE_DIRS as $name) {
            $this->ensureDir($this->dir($name));
        }
    }

    /**
     * The store of the install whose database $db is. Its directory is named
     * by the install's id -- the default one with the database's host and
     * name, the one inside P202_SERVER_STATE_DIR alone -- so a database
     * dropped and installed again under the same name does not read the
     * state its predecessor left (StateStoresNameTheInstallTest).
     */
    public static function forInstall(\mysqli $db): self
    {
        return new self(null, static fn (): string => InstallId::of($db), new StateEpoch($db));
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * The database's epoch, or a refusal: a store that cannot tell whether
     * its database was restored behind its records reads none of them.
     */
    private function databaseEpoch(): int
    {
        try {
            return ($this->epoch ?? throw new \LogicException('no epoch'))->current();
        } catch (\Throwable $e) {
            throw new DatabaseException('', new \RuntimeException(
                'The API state is checked against the database\'s epoch, which could not be read, so no state'
                . ' is read or written',
                0,
                $e
            ));
        }
    }

    /** The highest database epoch this store's records were written at; 0 before the first. */
    private function fileEpoch(): int
    {
        return max(0, (int) ($this->readJsonFile($this->baseDir . '/' . self::EPOCH_FILE, ['epoch' => 0])['epoch'] ?? 0));
    }

    /**
     * Before a record a restore can make wrong is written: move the
     * database's epoch on and note it beside the records, first, so a record
     * never outruns the epoch written beside it. Nothing when the store has
     * no epoch (a directory given by hand) or the epoch stays where it is
     * (inside a transaction, StateEpoch::advance()).
     */
    private function noteRestoreSensitiveWrite(): ?int
    {
        if ($this->epoch === null) {
            return null;
        }
        $this->checkAgainstARestore();
        try {
            $advanced = $this->epoch->advance();
        } catch (\Throwable $e) {
            throw new DatabaseException('', new \RuntimeException(
                'The database\'s API state epoch could not be moved on, so the record was not written',
                0,
                $e
            ));
        }
        if ($advanced === null) {
            return null;
        }
        $this->mutateJsonFile($this->baseDir . '/' . self::EPOCH_FILE, ['epoch' => 0], static function (array $state) use ($advanced): array {
            $state['epoch'] = max((int) ($state['epoch'] ?? 0), $advanced);

            return $state;
        });

        return $advanced;
    }

    /**
     * $record stamped with $epoch (noteRestoreSensitiveWrite()'s answer);
     * unchanged when there is none, so it keeps any stamp it had.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function stamped(array $record, ?int $epoch): array
    {
        if ($epoch !== null) {
            $record[self::EPOCH_STAMP] = $epoch;
        }

        return $record;
    }

    /** @param mixed $record */
    private static function writtenAfter($record, int $database): bool
    {
        return is_array($record) && (int) ($record[self::EPOCH_STAMP] ?? 0) > $database;
    }

    /**
     * Records written after the database's epoch were written after the dump
     * it was restored from (P4QS): their directories are moved aside into
     * restored-<time>-<random>/, the change feed keeps its sequence so a
     * cursor only moves forward, and the log names where they went. Under a
     * lock, and checked again under it: two requests that both find the
     * database behind set the records aside once.
     */
    /**
     * Before the first read or write of a record a restore can make wrong:
     * set aside what the database is behind. Once per store; nothing for a
     * store without an epoch. A rate limit or a metric never asks.
     */
    private function checkAgainstARestore(): void
    {
        if ($this->restoreChecked || $this->epoch === null) {
            return;
        }
        $this->setAsideWhatTheDatabaseIsBehind();
        $this->restoreChecked = true;
        try {
            $this->pruneSetAside();
        } catch (\Throwable $e) {
            error_log('p202: what a database restore set aside in ' . $this->baseDir . ' could not be pruned: '
                . $e->getMessage());
        }
    }

    /**
     * What each database restore set aside and where, oldest first, until
     * the owner dismisses it: counted from the restored-* directories
     * themselves, so a restore interrupted half way is told whole. Checks
     * against a restore first, so Settings says so on the first visit after
     * one. Empty for a store without an epoch.
     *
     * @return list<array{at: int, name: string, dir: string, kept_until: int, counts: array<string, int>}>
     */
    public function restoreNotices(): array
    {
        $this->checkAgainstARestore();
        $dismissed = $this->dismissedSetAside();
        $notices = [];
        foreach (glob($this->baseDir . '/restored-*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $made = self::setAsideTime($name);
            if ($made === null || is_link($dir) || in_array($name, $dismissed, true)) {
                continue;
            }
            $counts = [];
            foreach (self::RESTORE_SENSITIVE_ITEM_DIRS as $kind) {
                foreach (glob($dir . '/' . $kind . '/*.json') ?: [] as $file) {
                    $items = $this->readJsonFile($file, ['items' => []])['items'] ?? [];
                    $counts[$kind] = ($counts[$kind] ?? 0) + (is_array($items) ? count($items) : 0);
                }
            }
            foreach (self::RESTORE_SENSITIVE_RECORD_DIRS as $kind) {
                foreach (glob($dir . '/' . $kind . '/*.json') ?: [] as $file) {
                    $counts[$kind] = ($counts[$kind] ?? 0) + (str_ends_with($file, '.events.json') ? 0 : 1);
                }
            }
            $counts = array_filter($counts);
            if ($counts === []) {
                continue;
            }
            $notices[] = [
                'at' => $made,
                'name' => $name,
                'dir' => $dir,
                'kept_until' => $made + self::SET_ASIDE_KEPT_SECONDS,
                'counts' => $counts,
            ];
        }

        return $notices;
    }

    /**
     * The owner has read the notices of $names (restoreNotices()'s 'name'):
     * they are not shown again. One made since is still shown, and nothing
     * set aside is touched.
     *
     * @param list<string> $names
     */
    public function dismissRestoreNotices(array $names): void
    {
        $names = array_values(array_filter(
            $names,
            static fn ($name): bool => is_string($name) && self::setAsideTime($name) !== null
        ));
        if ($names === []) {
            return;
        }
        $this->mutateJsonFile(
            $this->baseDir . '/' . self::RESTORE_NOTICES_FILE,
            ['dismissed' => []],
            static function (array $state) use ($names): array {
                $had = is_array($state['dismissed'] ?? null) ? $state['dismissed'] : [];
                $state['dismissed'] = array_values(array_unique([...$had, ...$names]));

                return $state;
            }
        );
    }

    /** @return list<string> */
    private function dismissedSetAside(): array
    {
        $dismissed = $this->readJsonFile(
            $this->baseDir . '/' . self::RESTORE_NOTICES_FILE,
            ['dismissed' => []]
        )['dismissed'] ?? [];

        return is_array($dismissed) ? array_values(array_filter($dismissed, 'is_string')) : [];
    }

    /**
     * Remove the restored-* directories made more than $olderThanSeconds
     * ago, by the time in their name. One that cannot be removed is logged,
     * does not hold back the others, and is tried again a day later, not on
     * every request.
     *
     * @return int how many directories were removed
     */
    public function pruneSetAside(int $olderThanSeconds = self::SET_ASIDE_KEPT_SECONDS, ?int $now = null): int
    {
        $now ??= time();
        $cutoff = $now - $olderThanSeconds;
        $due = [];
        foreach (glob($this->baseDir . '/restored-*', GLOB_ONLYDIR) ?: [] as $dir) {
            $made = self::setAsideTime(basename($dir));
            // A link is never followed: only a directory this store made is emptied.
            if ($made !== null && $made <= $cutoff && !is_link($dir)) {
                $due[] = $dir;
            }
        }
        if ($due === []) {
            return 0;
        }
        $notesFile = $this->baseDir . '/' . self::RESTORE_NOTICES_FILE;
        $retryAt = $this->readJsonFile($notesFile, [])['retry_at'] ?? [];
        $retryAt = is_array($retryAt) ? $retryAt : [];
        $removed = [];
        $failed = [];
        foreach ($due as $dir) {
            $name = basename($dir);
            if ((int) ($retryAt[$name] ?? 0) > $now) {
                continue;
            }
            try {
                self::removeTree($dir);
                $removed[] = $name;
            } catch (\Throwable $e) {
                $failed[$name] = $now + self::SET_ASIDE_RETRY_SECONDS;
                error_log('p202: what a database restore set aside in ' . $dir . ' could not be removed ('
                    . $e->getMessage() . '); it is tried again in a day.');
            }
        }
        if ($removed !== [] || $failed !== []) {
            $baseDir = $this->baseDir;
            // What is no longer there is forgotten, a directory removed by hand included.
            $this->mutateJsonFile(
                $notesFile,
                [],
                static function (array $state) use ($failed, $baseDir): array {
                    $there = static fn (string $name): bool => is_dir($baseDir . '/' . $name);
                    $had = is_array($state['dismissed'] ?? null) ? $state['dismissed'] : [];
                    $state['dismissed'] = array_values(array_filter(array_filter($had, 'is_string'), $there));
                    $waits = (is_array($state['retry_at'] ?? null) ? $state['retry_at'] : []) + [];
                    $state['retry_at'] = array_filter(
                        $failed + $waits,
                        static fn ($name): bool => is_string($name) && $there($name),
                        ARRAY_FILTER_USE_KEY
                    );

                    return $state;
                }
            );
        }
        if ($removed !== []) {
            error_log('p202: removed what a database restore set aside more than '
                . (int) round($olderThanSeconds / 86400) . ' days ago in ' . $this->baseDir . ': '
                . implode(', ', $removed));
        }

        return count($removed);
    }

    /** When restored-<time>-<random> was made, by its name; null for any other name. */
    private static function setAsideTime(string $name): ?int
    {
        if (preg_match(self::SET_ASIDE_NAME, $name, $m) !== 1) {
            return null;
        }
        $made = \DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $m[1], new \DateTimeZone('UTC'));

        return $made === false ? null : $made->getTimestamp();
    }

    private static function removeTree(string $dir): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $gone = $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
            if (!$gone) {
                throw new DatabaseException('Could not remove ' . $path);
            }
        }
        if (!rmdir($dir)) {
            throw new DatabaseException('Could not remove ' . $dir);
        }
    }

    private function setAsideWhatTheDatabaseIsBehind(): void
    {
        $written = $this->fileEpoch();
        $database = $this->databaseEpoch();
        if ($written <= $database) {
            return;
        }
        $lock = fopen($this->dir('locks') . '/restore.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new DatabaseException('Unable to lock the API state to set aside what a database restore left behind');
        }
        try {
            $written = $this->fileEpoch();
            $database = $this->databaseEpoch();
            if ($written <= $database) {
                return;
            }
            $aside = $this->baseDir . '/restored-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3));
            $moved = 0;
            foreach (self::RESTORE_SENSITIVE_ITEM_DIRS as $name) {
                foreach (glob($this->baseDir . '/' . $name . '/*.json') ?: [] as $file) {
                    $state = $this->readJsonFile($file, ['items' => []]);
                    $items = is_array($state['items'] ?? null) ? $state['items'] : [];
                    $later = array_filter($items, static fn ($item): bool => self::writtenAfter($item, $database));
                    if ($later === []) {
                        continue;
                    }
                    $this->ensureDir($aside . '/' . $name);
                    $this->writeJsonFileAtomic($aside . '/' . $name . '/' . basename($file), ['items' => $later] + $state);
                    // A list stays a list (the change feed); its sequence stays where it was.
                    $kept = array_diff_key($items, $later);
                    $state['items'] = array_is_list($items) ? array_values($kept) : $kept;
                    $this->writeJsonFileAtomic($file, $state);
                    $moved += count($later);
                }
            }
            foreach (self::RESTORE_SENSITIVE_RECORD_DIRS as $name) {
                foreach (glob($this->baseDir . '/' . $name . '/*.json') ?: [] as $file) {
                    if (str_ends_with($file, '.events.json')
                        || !self::writtenAfter($this->readJsonFile($file, []), $database)) {
                        continue;
                    }
                    $this->ensureDir($aside . '/' . $name);
                    $files = [$file];
                    $events = substr($file, 0, -strlen('.json')) . '.events.json';
                    if ($name === 'jobs' && is_file($events)) {
                        $files[] = $events;
                    }
                    foreach ($files as $one) {
                        if (!@rename($one, $aside . '/' . $name . '/' . basename($one))) {
                            throw new DatabaseException('Could not set ' . $one . ' aside after a database restore');
                        }
                    }
                    $moved++;
                }
            }
            $this->writeJsonFileAtomic($this->baseDir . '/' . self::EPOCH_FILE, ['epoch' => $database]);
            error_log(sprintf(
                'p202: the database is behind the API state in %s (its epoch is %d, the state was written up to %d):'
                . ' it was restored from an older backup. The %d idempotency records, staged changes, sync jobs,'
                . ' manifests and change-feed entries written since were set aside in %s and are not used;'
                . ' it is removed after 30 days, and Settings says so until it is dismissed.',
                $this->baseDir,
                $database,
                $written,
                $moved,
                $moved > 0 ? $aside : '(nothing to set aside)'
            ));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function canonicalHash(array $payload): string
    {
        self::sortPayloadRecursive($payload);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            // A random fallback hash would silently break idempotency replay
            // and incremental-sync diffing (nothing would ever match again).
            throw new DatabaseException('Failed to encode payload for hashing: ' . json_last_error_msg());
        }
        return sha1($json);
    }

    /**
     * Where a caller's Idempotency-Key records live. The scope is the caller
     * and nothing else: a key identifies one request, so reusing it for a
     * different endpoint is the same caller error as reusing it with a
     * changed body, and folding the operation into the scope would file the
     * second request separately and let it execute. What the request *was*
     * belongs in the fingerprint, which is compared rather than looked up.
     */
    public static function idempotencyScopeForUser(int $userId): string
    {
        return 'idempotency:user:' . $userId;
    }

    /**
     * Identify a request for the mismatch check: the operation it targets
     * plus the body it carries. Both matter — the same body sent to two
     * endpoints is two different operations.
     *
     * @param array<string, mixed> $payload
     */
    public static function idempotencyFingerprint(string $operation, array $payload): string
    {
        return self::canonicalHash(['operation' => $operation, 'payload' => $payload]);
    }

    /**
     * How long a reserveIdempotent() claim blocks a concurrent request with
     * the same key. Past this a claim is assumed dead (the request that took
     * it crashed) and may be re-taken, so a failed create cannot wedge a key.
     */
    public const IDEMPOTENCY_CLAIM_TTL_SECONDS = 300;

    /**
     * Read what a request carrying this Idempotency-Key should replay.
     *
     * $fingerprint identifies the request body. A key already recorded
     * against a different body is a caller error rather than a new
     * operation, and is reported as 'mismatch' so the caller can refuse it:
     * the alternative — folding the body hash into $scope — sends the second
     * request to a different file, where it looks like a fresh key and
     * executes, producing exactly the duplicate the key was sent to prevent.
     * An empty $fingerprint disables the check for callers that have no body
     * to hash.
     *
     * @return array{state: 'miss'|'replay'|'mismatch', response: ?array}
     */
    public function lookupIdempotent(string $scope, string $key, string $fingerprint = ''): array
    {
        $this->checkAgainstARestore();
        $data = $this->readJsonFile($this->idempotencyPath($scope, $key), ['items' => []]);
        $items = $data['items'] ?? [];
        $item = is_array($items) ? ($items[$key] ?? null) : null;
        if (!is_array($item)) {
            return ['state' => 'miss', 'response' => null];
        }

        if ($fingerprint !== '') {
            $stored = (string)($item['fingerprint'] ?? '');
            if ($stored !== '' && !hash_equals($stored, $fingerprint)) {
                return ['state' => 'mismatch', 'response' => null];
            }
        }

        if (!isset($item['response']) || !is_array($item['response'])) {
            return ['state' => 'miss', 'response' => null];
        }
        return ['state' => 'replay', 'response' => $item['response']];
    }

    /**
     * Atomically decide what a request carrying this Idempotency-Key should
     * do. lookupIdempotent()/putIdempotent() are separately locked, so a
     * check followed by the write left a window in which two concurrent retries
     * both missed the record and both executed — which is precisely the case
     * idempotency exists to prevent, since automatic retries usually race a
     * still-running request rather than following it.
     *
     * $fingerprint identifies the request body. A key reused with a different
     * body is a caller error, not a new operation: the scope used to include
     * the payload hash, which made the same key with a changed field land in
     * a different file and create a second record — the exact duplicate the
     * key was sent to prevent.
     *
     * @return array{state: 'replay'|'in_flight'|'indeterminate'|'mismatch'|'claimed', response: ?array}
     */
    public function reserveIdempotent(string $scope, string $key, string $fingerprint = ''): array
    {
        $epoch = $this->noteRestoreSensitiveWrite();
        $result = ['state' => 'claimed', 'response' => null];
        $this->mutateJsonFile(
            $this->idempotencyPath($scope, $key),
            ['items' => []],
            static function (array $data) use ($key, $fingerprint, $epoch, &$result): array {
                $item = $data['items'][$key] ?? null;

                // Checked before every other outcome: a body mismatch makes
                // replaying, waiting, or claiming all wrong answers.
                if (is_array($item) && $fingerprint !== '') {
                    $stored = (string)($item['fingerprint'] ?? '');
                    if ($stored !== '' && !hash_equals($stored, $fingerprint)) {
                        $result = ['state' => 'mismatch', 'response' => null];
                        return $data;
                    }
                }

                if (is_array($item) && isset($item['response']) && is_array($item['response'])) {
                    $result = ['state' => 'replay', 'response' => $item['response']];
                    return $data;
                }
                // Marked by a caller that knows its write landed but could
                // not record the response: unknown from the first retry
                // rather than after the claim ages out.
                if (is_array($item) && ($item['indeterminate'] ?? false) === true) {
                    $result = ['state' => 'indeterminate', 'response' => null];
                    return $data;
                }
                $claimedAt = (int)($item['claimed_at'] ?? 0);
                if (is_array($item) && $claimedAt > 0) {
                    if (time() - $claimedAt <= self::IDEMPOTENCY_CLAIM_TTL_SECONDS) {
                        // Another request holds this key and has not finished.
                        $result = ['state' => 'in_flight', 'response' => null];
                        return $data;
                    }
                    // The claim outlived its holder without recording a
                    // response. A caller whose operation merely *failed*
                    // releases the claim (see releaseIdempotent), so getting
                    // here means the process died outright — possibly after
                    // its write committed. Re-executing would duplicate the
                    // record this key exists to prevent, so the claim is kept
                    // and the state reported as unknown rather than reused.
                    $result = ['state' => 'indeterminate', 'response' => null];
                    return $data;
                }
                // Free: take it.
                $data['items'][$key] = self::stamped([
                    'stored_at' => time(),
                    'claimed_at' => time(),
                    'fingerprint' => $fingerprint,
                ], $epoch);
                $data['items'] = self::pruneIdempotencyItems($data['items'], $key);
                return $data;
            }
        );
        return $result;
    }

    /**
     * Drop a claim taken by reserveIdempotent() whose operation failed, so
     * the caller can retry instead of being told a request is in flight
     * until the claim expires.
     */
    public function releaseIdempotent(string $scope, string $key): void
    {
        $this->checkAgainstARestore();
        $this->mutateJsonFile(
            $this->idempotencyPath($scope, $key),
            ['items' => []],
            static function (array $data) use ($key): array {
                $item = $data['items'][$key] ?? null;
                if (is_array($item) && !isset($item['response'])) {
                    unset($data['items'][$key]);
                }
                return $data;
            }
        );
    }

    /**
     * Record that this key's operation wrote to the database but never
     * produced a response to replay. Without it the claim looks merely
     * in-flight until it ages out, and a retry in that window is told to
     * wait for a request that is already gone.
     */
    public function markIdempotentIndeterminate(string $scope, string $key): void
    {
        $this->checkAgainstARestore();
        $this->mutateJsonFile(
            $this->idempotencyPath($scope, $key),
            ['items' => []],
            static function (array $data) use ($key): array {
                $item = $data['items'][$key] ?? null;
                if (is_array($item) && !isset($item['response'])) {
                    $item['indeterminate'] = true;
                    $data['items'][$key] = $item;
                }
                return $data;
            }
        );
    }

    /**
     * @param string $fingerprint Body hash to record when no claim already
     *        carries one — required by callers that write without going
     *        through reserveIdempotent(), or a later retry with a changed
     *        body cannot be told apart from a replay.
     */
    public function putIdempotent(string $scope, string $key, array $response, string $fingerprint = ''): void
    {
        $epoch = $this->noteRestoreSensitiveWrite();
        $path = $this->idempotencyPath($scope, $key);
        $this->mutateJsonFile($path, ['items' => []], static function (array $data) use ($key, $response, $fingerprint, $epoch): array {
            // Prefer the fingerprint the claim recorded: without it a replay
            // could no longer tell that a later retry changed the body.
            $existing = $data['items'][$key] ?? null;
            $stored = is_array($existing) ? (string)($existing['fingerprint'] ?? '') : '';
            $data['items'][$key] = self::stamped([
                'stored_at' => time(),
                'fingerprint' => $stored !== '' ? $stored : $fingerprint,
                'response' => $response,
            ], $epoch);

            $data['items'] = self::pruneIdempotencyItems($data['items'], $key);

            return $data;
        });
    }

    /**
     * Drop expired and surplus records from one shard. $keepKey is the record
     * the caller just wrote: it is never dropped, so a prune can't discard
     * the claim or response the current request depends on.
     *
     * @param mixed $items
     * @return array<string, mixed>
     */
    private static function pruneIdempotencyItems(mixed $items, string $keepKey): array
    {
        if (!is_array($items)) {
            return [];
        }

        $cutoff = time() - self::IDEMPOTENCY_RETENTION_SECONDS;
        foreach ($items as $itemKey => $item) {
            // Cast before comparing: PHP turns an all-digit array key into an
            // int, so an Idempotency-Key of "12345" arrives here as 12345 and
            // a strict comparison against the string would never match.
            if ((string)$itemKey === $keepKey) {
                continue;
            }
            // A record with no readable timestamp is from a shape this
            // version does not write; treat it as expired rather than
            // keeping it forever.
            $storedAt = is_array($item) ? (int)($item['stored_at'] ?? 0) : 0;
            if ($storedAt <= $cutoff) {
                unset($items[$itemKey]);
            }
        }

        if (count($items) > self::IDEMPOTENCY_RETENTION) {
            $keep = $items[$keepKey] ?? null;
            uasort($items, static function (mixed $a, mixed $b): int {
                $left = is_array($a) ? (int)($a['stored_at'] ?? 0) : 0;
                $right = is_array($b) ? (int)($b['stored_at'] ?? 0) : 0;
                return $left <=> $right;
            });
            $items = array_slice($items, -self::IDEMPOTENCY_RETENTION, null, true);
            if ($keep !== null && !isset($items[$keepKey])) {
                $items[$keepKey] = $keep;
            }
        }

        return $items;
    }

    public function recordChange(string $entity, string $operation, array $record, int $actorUserId): void
    {
        $this->recordChanges($entity, [[$operation, $record]], $actorUserId);
    }

    /**
     * Changes of one entity, in their order, in one write of its file. All of
     * them are written, or on a throw none.
     *
     * @param list<array{string, array<string, mixed>}> $changes each an operation and its record
     */
    public function recordChanges(string $entity, array $changes, int $actorUserId): void
    {
        if ($changes === []) {
            return;
        }
        $epoch = $this->noteRestoreSensitiveWrite();
        $path = $this->changesPath($entity);
        $keyRef = RequestContext::apiKeyRef();
        $this->mutateJsonFile($path, ['next_seq' => 1, 'items' => []], function (array $state) use ($entity, $changes, $actorUserId, $keyRef, $epoch): array {
            $committedRecent = count($state['items']);
            foreach ($changes as [$operation, $record]) {
                $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($json === false) {
                    // Before anything is written: the older file is first.
                    throw new DatabaseException('Failed to encode state payload');
                }
                $seq = (int)($state['next_seq'] ?? 1);
                $state['next_seq'] = $seq + 1;

                $state['items'][] = self::stamped([
                    'seq' => $seq,
                    'entity' => $entity,
                    'operation' => $operation,
                    'changed_at' => gmdate('c'),
                    'changed_at_epoch' => time(),
                    'actor_user_id' => $actorUserId,
                    self::KEY_REF => $keyRef,
                    'natural_key_digest' => sha1($json),
                    'record' => $record,
                ], $epoch);
            }

            if (count($state['items']) > 2 * self::RECENT_CHANGES) {
                // The recent file commits the batch. Until it is replaced, its readers
                // still need the entire previous window, even if this write fails.
                $keep = self::DEFAULT_RETENTION - $committedRecent;
                $older = $keep > 0 ? array_slice($this->olderChanges($entity, $state), -$keep) : [];
                $moved = array_slice($state['items'], -self::DEFAULT_RETENTION, -self::RECENT_CHANGES);
                $this->writeJsonFileAtomic($this->olderChangesPath($entity), [
                    'items' => [...$older, ...$moved],
                ]);
                $state['items'] = array_slice($state['items'], -self::RECENT_CHANGES);
            }

            return $state;
        });
    }

    /**
     * The seq an entity's older records are all below: its change file's
     * first record's, or its next.
     *
     * @param array<string, mixed> $state
     */
    private static function firstRecentSeq(array $state): int
    {
        return (int)($state['items'][0]['seq'] ?? $state['next_seq'] ?? 1);
    }

    /**
     * The records moved out of an entity's change file. They are written here
     * before they leave it, so a write that stopped in between left some in
     * both: those are the change file's.
     *
     * @param array<string, mixed> $state the change file, read first
     * @return list<array<string, mixed>>
     */
    private function olderChanges(string $entity, array $state): array
    {
        $before = self::firstRecentSeq($state);
        $items = $this->readJsonFile($this->olderChangesPath($entity), ['items' => []])['items'] ?? [];

        return array_values(array_filter(
            is_array($items) ? $items : [],
            static fn ($item): bool => is_array($item) && (int)($item['seq'] ?? 0) < $before
        ));
    }

    public function listChanges(string $entity, ?string $cursor, int $limit, int $cursorTtl, ?int $updatedSince = null, ?int $deletedSince = null): array
    {
        $this->checkAgainstARestore();
        $state = $this->readJsonFile($this->changesPath($entity), ['next_seq' => 1, 'items' => []]);
        $items = is_array($state['items'] ?? null) ? $state['items'] : [];

        $startSeq = 1;
        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor);
            $expiresAt = (int)($decoded['expires_at'] ?? 0);
            if ($expiresAt > 0 && $expiresAt < time()) {
                throw new DatabaseException('Cursor expired');
            }
            $startSeq = max(1, (int)($decoded['next_seq'] ?? 1));
        }
        if ($startSeq < self::firstRecentSeq($state)) {
            $items = array_slice([...$this->olderChanges($entity, $state), ...$items], -self::DEFAULT_RETENTION);
        }

        $filtered = [];
        foreach ($items as $item) {
            $seq = (int)($item['seq'] ?? 0);
            if ($seq < $startSeq) {
                continue;
            }

            $changedAt = (int)($item['changed_at_epoch'] ?? 0);
            $operation = (string)($item['operation'] ?? '');
            if ($updatedSince !== null && $operation !== 'delete' && $changedAt < $updatedSince) {
                continue;
            }
            if ($deletedSince !== null && ($operation !== 'delete' || $changedAt < $deletedSince)) {
                continue;
            }

            unset($item[self::KEY_REF]);
            $filtered[] = $item;
        }

        usort($filtered, static fn(array $a, array $b): int => ((int)$a['seq']) <=> ((int)$b['seq']));

        $slice = array_slice($filtered, 0, $limit);
        $nextCursor = null;
        $cursorExpiresAt = null;
        if (count($filtered) > $limit && !empty($slice)) {
            $lastSeq = (int)$slice[count($slice) - 1]['seq'];
            $cursorExpiresAt = time() + $cursorTtl;
            $nextCursor = $this->encodeCursor([
                'next_seq' => $lastSeq + 1,
                'expires_at' => $cursorExpiresAt,
            ]);
        }

        return [
            'data' => $slice,
            'cursor' => $nextCursor,
            'cursor_expires_at' => $cursorExpiresAt,
        ];
    }

    /**
     * A change file's state, or null when there is none. With $keyRefs, one
     * naming none of them is checked and answered with no items: a full feed
     * is tens of megabytes decoded, and most hold nothing of a key.
     *
     * @param ?list<string> $keyRefs
     * @return ?array{items: list<mixed>, next_seq?: int}
     */
    private function feedNaming(string $path, ?array $keyRefs): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new DatabaseException('State file ' . basename($path) . ' could not be read');
        }
        $named = $keyRefs === null;
        foreach ($keyRefs ?? [] as $ref) {
            $named = $named || str_contains($raw, $ref);
        }
        $state = $named ? json_decode($raw, true) : null;
        if ($named ? !is_array($state) || !is_array($state['items'] ?? null) : !json_validate($raw)) {
            throw new DatabaseException('State file ' . basename($path) . ' is not a change feed');
        }

        return $named ? $state : ['items' => []];
    }

    /**
     * What the feed of $entity holds of each of these keys: the newest $limit
     * changes, newest first, by the record's name and id, and the times of the
     * oldest and the newest change it holds.
     *
     * @param list<string> $keyRefs Auth::apiKeyRef()
     * @return array<string, array{first_at: int, last_at: int, changes: list<array{entity: string, operation: string, at: int, user_id: int, id: string, name: ?string}>}>
     */
    public function changesByKey(string $entity, string $idField, ?string $nameField, array $keyRefs, int $limit): array
    {
        $this->checkAgainstARestore();
        $path = $this->changesPath($entity);
        // The change file holds the newest records only, the rest are beside it (olderChanges()).
        $state = $this->feedNaming($path, null);
        if ($state === null) {
            return [];
        }
        $recent = $state['items'];
        $before = self::firstRecentSeq($state);
        $older = array_filter(
            $this->feedNaming($this->olderChangesPath($entity), $keyRefs)['items'] ?? [],
            static fn ($item): bool => is_array($item) && (int)($item['seq'] ?? 0) < $before
        );
        $older = array_slice($older, -max(1, self::DEFAULT_RETENTION - count($recent)));
        $wanted = array_flip($keyRefs);
        $found = [];
        foreach ([...array_reverse($recent), ...array_reverse($older)] as $item) {
            $ref = is_array($item) ? ($item[self::KEY_REF] ?? '') : '';
            if (!is_string($ref) || !isset($wanted[$ref])) {
                continue;
            }
            $at = (int)($item['changed_at_epoch'] ?? 0);
            $found[$ref] ??= ['first_at' => $at, 'last_at' => $at, 'changes' => []];
            $found[$ref]['first_at'] = min($found[$ref]['first_at'], $at);
            $found[$ref]['last_at'] = max($found[$ref]['last_at'], $at);
            if (count($found[$ref]['changes']) >= $limit) {
                continue;
            }
            $record = is_array($item['record'] ?? null) ? $item['record'] : [];
            $id = $record[$idField] ?? '';
            $name = $nameField === null ? null : ($record[$nameField] ?? null);
            $found[$ref]['changes'][] = [
                'entity' => $entity,
                'operation' => (string)($item['operation'] ?? ''),
                'at' => $at,
                'user_id' => (int)($item['actor_user_id'] ?? 0),
                'id' => is_scalar($id) ? (string)$id : '',
                'name' => is_string($name) && $name !== '' ? $name : null,
            ];
        }

        return $found;
    }

    public function createJob(array $payload, int $actorUserId, ?string $jobId = null): array
    {
        $jobId ??= bin2hex(random_bytes(16));
        $job = [
            'job_id' => $jobId,
            'status' => 'queued',
            'created_at' => gmdate('c'),
            'created_at_epoch' => time(),
            'updated_at' => gmdate('c'),
            'actor_user_id' => $actorUserId,
            'request' => $payload,
            'results' => null,
            'error' => null,
            'cancel_requested' => false,
        ];

        $job = self::stamped($job, $this->noteRestoreSensitiveWrite());
        $this->writeJsonFileAtomic($this->jobPath($jobId), $job);
        $this->writeJsonFileAtomic($this->jobEventsPath($jobId), ['items' => []]);

        return $job;
    }

    public function getJob(string $jobId): ?array
    {
        $this->checkAgainstARestore();
        $path = $this->jobPath($jobId);
        if (!is_file($path)) {
            return null;
        }
        $job = $this->readJsonFile($path, []);
        if (empty($job)) {
            return null;
        }

        return $job;
    }

    public function saveJob(array $job): void
    {
        if (!isset($job['job_id'])) {
            throw new DatabaseException('Job payload missing job_id');
        }
        // A job written back to a status before its end is not settled: a
        // marker left on it would hide it from the worker and prune it.
        if (!in_array((string)($job['status'] ?? ''), self::FINISHED_JOB_STATUSES, true)) {
            $marker = $this->settledJobsDir() . '/' . $this->slug((string)$job['job_id']);
            if (is_file($marker) && !@unlink($marker)) {
                throw new DatabaseException('Could not unsettle sync job ' . (string)$job['job_id']);
            }
        }
        $job = self::stamped($job, $this->noteRestoreSensitiveWrite());
        $this->mutateJsonFile($this->jobPath((string)$job['job_id']), [], static function (array $current) use ($job): array {
            // The worker saves its whole in-memory copy after long-running
            // work; a cancel flag set concurrently on disk must survive that.
            if (!empty($current['cancel_requested'])) {
                $job['cancel_requested'] = true;
            }
            $job['updated_at'] = gmdate('c');
            return $job;
        });
    }

    public function appendJobEvent(string $jobId, string $level, string $message, array $data = []): void
    {
        $this->checkAgainstARestore();
        $event = [
            'event_id' => bin2hex(random_bytes(8)),
            'timestamp' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'data' => $this->sanitizeSensitive($data),
        ];
        $this->mutateJsonFile($this->jobEventsPath($jobId), ['items' => []], static function (array $events) use ($event): array {
            $events['items'][] = $event;
            if (count($events['items']) > self::DEFAULT_RETENTION) {
                $events['items'] = array_slice($events['items'], -self::DEFAULT_RETENTION);
            }
            return $events;
        });
    }

    public function listJobEvents(string $jobId, int $offset, int $limit): array
    {
        $this->checkAgainstARestore();
        $events = $this->readJsonFile($this->jobEventsPath($jobId), ['items' => []]);
        $items = is_array($events['items'] ?? null) ? $events['items'] : [];
        $total = count($items);

        return [
            'data' => array_slice($items, $offset, $limit),
            'pagination' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
            ],
        ];
    }

    // ─── Staged writes ───────────────────────────────────────────────
    // A staged write is a recorded operator-surface mutation awaiting
    // approval: the model (or any caller) proposes, a person applies. One
    // file per staging user; resolved entries stay as the audit trail and
    // are pruned oldest-first past the retention cap.

    /**
     * The live-queue cap. Read here rather than baked in so a deployment
     * doing large staged imports can raise it without a code change.
     */
    public static function maxPendingChanges(): int
    {
        $raw = getenv('P202_STAGED_CHANGE_MAX_PENDING');
        if (is_string($raw) && trim($raw) !== '') {
            $parsed = (int)$raw;
            if ($parsed >= 1) {
                return $parsed;
            }
            error_log(sprintf(
                'p202: ignoring P202_STAGED_CHANGE_MAX_PENDING=%s — expected a whole number >= 1; using %d.',
                $raw,
                self::DEFAULT_MAX_PENDING_CHANGES
            ));
        }
        return self::DEFAULT_MAX_PENDING_CHANGES;
    }

    public function stageWriteChange(int $userId, array $change): void
    {
        $changeId = (string)($change['change_id'] ?? '');
        if ($changeId === '') {
            throw new DatabaseException('Staged change missing change_id');
        }
        $maxPending = self::maxPendingChanges();
        $change = self::stamped($change, $this->noteRestoreSensitiveWrite());
        $this->mutateJsonFile($this->stagedChangesPath($userId), ['items' => []], static function (array $state) use ($changeId, $change, $maxPending): array {
            // Counted under the same lock as the write, so concurrent stages
            // cannot both slip past the cap.
            $pending = 0;
            $cutoff = time();
            // Guarded like listChanges() and listJobEvents(): readJsonFile()
            // only promises the top level is an array, so a truncated or
            // hand-edited state file with `"items": null` would TypeError
            // inside the lock and 500 every stage with no clue why.
            $items = is_array($state['items'] ?? null) ? $state['items'] : [];
            $state['items'] = $items;
            foreach ($items as $item) {
                if (($item['status'] ?? '') === 'staged'
                    && $cutoff <= (int)($item['expires_at_epoch'] ?? 0)) {
                    $pending++;
                }
            }
            if ($pending >= $maxPending) {
                throw new ConflictException(sprintf(
                    'You already have %d staged changes awaiting a decision, which is the limit. Apply or '
                    . 'discard some (GET /staged-changes?status=staged) before staging more, or raise '
                    . 'P202_STAGED_CHANGE_MAX_PENDING.',
                    $pending
                ));
            }

            $state['items'][$changeId] = $change;

            $now = time();
            $resolved = [];
            foreach ($state['items'] as $id => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $status = (string)($item['status'] ?? '');
                // Expired proposals keep the status `staged` but can never be
                // applied, so counting only terminal records would let them
                // accumulate without bound -- every later stage and list would
                // read and rewrite an ever-larger file, which a propose-only
                // key could drive on purpose.
                $expired = $status === 'staged'
                    && $now > (int)($item['expires_at_epoch'] ?? 0);
                if ($expired || in_array($status, self::PRUNABLE_CHANGE_STATUSES, true)) {
                    $resolved[$id] = (int)($item['created_at_epoch'] ?? 0);
                }
            }
            if (count($resolved) > self::DEFAULT_RETENTION) {
                asort($resolved);
                $drop = count($resolved) - self::DEFAULT_RETENTION;
                foreach (array_slice(array_keys($resolved), 0, $drop) as $dropId) {
                    unset($state['items'][$dropId]);
                }
            }

            return $state;
        });
    }

    public function getStagedChangeForUser(int $userId, string $changeId): ?array
    {
        $this->checkAgainstARestore();
        $state = $this->readJsonFile($this->stagedChangesPath($userId), ['items' => []]);
        $item = $state['items'][$changeId] ?? null;
        return is_array($item) ? $item : null;
    }

    /**
     * Locate a staged change regardless of which user staged it (admin
     * access). Scans the per-user files; fine at this store's scale.
     */
    public function findStagedChange(string $changeId): ?array
    {
        $this->checkAgainstARestore();
        foreach ($this->listStagedChangeFiles() as $path) {
            $state = $this->readJsonFile($path, ['items' => []]);
            $item = $state['items'][$changeId] ?? null;
            if (is_array($item)) {
                return $item;
            }
        }
        return null;
    }

    /**
     * @param bool $strict throw where the file cannot be read, rather than answer that there is none
     * @return array<int, array<string, mixed>> newest first
     */
    public function listStagedChangesForUser(int $userId, bool $strict = false): array
    {
        $this->checkAgainstARestore();
        $path = $this->stagedChangesPath($userId);
        $state = $this->readJsonFile($path, ['items' => []], $strict);
        if ($strict && !is_array($state['items'] ?? null)) {
            throw new DatabaseException('State file ' . basename($path) . ' holds no list of proposed changes');
        }
        $items = array_values(array_filter($state['items'] ?? [], 'is_array'));
        usort($items, static fn(array $a, array $b): int => ((int)($b['created_at_epoch'] ?? 0)) <=> ((int)($a['created_at_epoch'] ?? 0)));
        return $items;
    }

    /** @return array<int, array<string, mixed>> newest first, across all users */
    public function listStagedChangesAllUsers(): array
    {
        $this->checkAgainstARestore();
        $items = [];
        foreach ($this->listStagedChangeFiles() as $path) {
            $state = $this->readJsonFile($path, ['items' => []]);
            foreach ($state['items'] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }
        usort($items, static fn(array $a, array $b): int => ((int)($b['created_at_epoch'] ?? 0)) <=> ((int)($a['created_at_epoch'] ?? 0)));
        return $items;
    }

    /**
     * Atomically transform one staged change under the file lock. The
     * mutator receives the current record and returns the updated one, or
     * null to reject the transition (e.g. a status precondition failed).
     * Returns the updated record, or null when the change is missing or the
     * mutator rejected — the caller decides which error that is.
     */
    public function updateStagedChange(int $userId, string $changeId, callable $mutator): ?array
    {
        $epoch = $this->noteRestoreSensitiveWrite();
        $result = null;
        $this->mutateJsonFile($this->stagedChangesPath($userId), ['items' => []], static function (array $state) use ($changeId, $mutator, $epoch, &$result): array {
            $item = $state['items'][$changeId] ?? null;
            if (!is_array($item)) {
                return $state;
            }
            $updated = $mutator($item);
            if (is_array($updated)) {
                $updated = self::stamped($updated, $epoch);
                $state['items'][$changeId] = $updated;
                $result = $updated;
            }
            return $state;
        });
        return $result;
    }

    /** @return string[] */
    private function listStagedChangeFiles(): array
    {
        $dir = $this->dir('staged_changes');
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/user-*.json');
        return $files === false ? [] : $files;
    }

    private function stagedChangesPath(int $userId): string
    {
        return $this->dir('staged_changes') . '/user-' . $userId . '.json';
    }

    public function appendAudit(array $record): void
    {
        $sanitized = $this->sanitizeSensitive($record);
        $this->mutateJsonFile($this->auditPath(), ['items' => []], static function (array $audit) use ($sanitized): array {
            $audit['items'][] = $sanitized;
            if (count($audit['items']) > self::DEFAULT_RETENTION) {
                $audit['items'] = array_slice($audit['items'], -self::DEFAULT_RETENTION);
            }
            return $audit;
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function listAudit(array $filters): array
    {
        $audit = $this->readJsonFile($this->auditPath(), ['items' => []]);
        $items = is_array($audit['items'] ?? null) ? $audit['items'] : [];

        $actor = trim((string)($filters['actor'] ?? ''));
        $source = trim((string)($filters['source'] ?? ''));
        $target = trim((string)($filters['target'] ?? ''));
        $status = trim((string)($filters['status'] ?? ''));
        $from = isset($filters['from_epoch']) ? (int)$filters['from_epoch'] : null;
        $to = isset($filters['to_epoch']) ? (int)$filters['to_epoch'] : null;

        $filtered = [];
        foreach ($items as $item) {
            if ($actor !== '' && (string)($item['actor_user_id'] ?? '') !== $actor) {
                continue;
            }
            if ($source !== '' && (string)($item['source'] ?? '') !== $source) {
                continue;
            }
            if ($target !== '' && (string)($item['target'] ?? '') !== $target) {
                continue;
            }
            if ($status !== '' && (string)($item['status'] ?? '') !== $status) {
                continue;
            }

            $at = (int)($item['created_at_epoch'] ?? 0);
            if ($from !== null && $at < $from) {
                continue;
            }
            if ($to !== null && $at > $to) {
                continue;
            }

            $filtered[] = $item;
        }

        usort($filtered, static function (array $a, array $b): int {
            return ((int)($b['created_at_epoch'] ?? 0)) <=> ((int)($a['created_at_epoch'] ?? 0));
        });

        return $filtered;
    }

    public function getAudit(string $jobId): ?array
    {
        $audit = $this->readJsonFile($this->auditPath(), ['items' => []]);
        $items = is_array($audit['items'] ?? null) ? $audit['items'] : [];
        foreach ($items as $item) {
            if ((string)($item['job_id'] ?? '') === $jobId) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Acquire a non-blocking lock for a source-target pair.
     *
     * @return callable(): void
     */
    public function acquirePairLock(string $sourceKey, string $targetKey): callable
    {
        $name = sha1(strtolower($sourceKey) . '|' . strtolower($targetKey));
        $path = $this->dir('locks') . '/' . $name . '.lock';
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            throw new DatabaseException('Unable to open lock file');
        }

        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            throw SyncException::pairBusy();
        }

        return static function () use ($fh): void {
            flock($fh, LOCK_UN);
            fclose($fh);
        };
    }

    public function issuePruneToken(string $pairKey, int $ttlSeconds = 600): string
    {
        $token = bin2hex(random_bytes(16));
        $entry = [
            'pair_key' => $pairKey,
            'expires_at' => time() + $ttlSeconds,
        ];
        $this->mutateJsonFile($this->pruneTokensPath(), ['items' => []], static function (array $state) use ($token, $entry): array {
            $state['items'][$token] = $entry;
            return $state;
        });

        return $token;
    }

    public function validatePruneToken(string $token, string $pairKey): bool
    {
        // Check-and-consume must happen under the state lock: the bare
        // read-then-write version let two concurrent runs both spend the
        // same single-use token (TOCTOU double-prune).
        $valid = false;
        $this->mutateJsonFile($this->pruneTokensPath(), ['items' => []], static function (array $state) use ($token, $pairKey, &$valid): array {
            $item = $state['items'][$token] ?? null;
            if (
                is_array($item)
                && (string)($item['pair_key'] ?? '') === $pairKey
                && (int)($item['expires_at'] ?? 0) >= time()
            ) {
                $valid = true;
                unset($state['items'][$token]);
            }
            return $state;
        });

        return $valid;
    }

    /**
     * Stores an AI connection approval under the hash of its one-time code
     * (the code itself is never written), and drops expired approvals.
     *
     * @param array<string, mixed> $grant
     */
    public function issueConnectCode(string $codeHash, array $grant, int $ttlSeconds): void
    {
        $grant['expires_at'] = time() + $ttlSeconds;
        $mutate = static function (array $state) use ($codeHash, $grant): array {
            $now = time();
            $items = is_array($state['items'] ?? null) ? $state['items'] : [];
            foreach ($items as $key => $item) {
                if (!is_array($item) || (int) ($item['expires_at'] ?? 0) < $now) {
                    unset($items[$key]);
                }
            }
            $items[$codeHash] = $grant;
            $state['items'] = $items;
            return $state;
        };
        $this->mutateJsonFile($this->connectCodesPath(), ['items' => []], $mutate, true);
    }

    /**
     * The approval stored under this code hash, removed in the same locked
     * step (a code works once, even when two exchanges race), or null when
     * there is none or it expired.
     *
     * @return array<string, mixed>|null
     */
    public function consumeConnectCode(string $codeHash): ?array
    {
        $found = null;
        $consume = static function (array $state) use ($codeHash, &$found): array {
            $item = $state['items'][$codeHash] ?? null;
            if (is_array($item)) {
                unset($state['items'][$codeHash]);
                if ((int) ($item['expires_at'] ?? 0) >= time()) {
                    $found = $item;
                }
            }
            return $state;
        };
        $this->mutateJsonFile($this->connectCodesPath(), ['items' => []], $consume, true);
        return $found;
    }

    /** Whether a live approval is stored under this code hash, read without using it up. */
    public function hasConnectCode(string $codeHash): bool
    {
        $state = $this->readJsonFile($this->connectCodesPath(), ['items' => []], true);
        $item = $state['items'][$codeHash] ?? null;
        return is_array($item) && (int) ($item['expires_at'] ?? 0) >= time();
    }

    /**
     * The jobs with one of $statuses (all when empty). Asked only for
     * statuses a job has before it ends, settled jobs are skipped unopened.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listJobs(array $statuses = [], int $limit = 50): array
    {
        $unfinishedOnly = $statuses !== [] && array_intersect($statuses, self::FINISHED_JOB_STATUSES) === [];

        return $this->readJobs($statuses, $limit, $unfinishedOnly);
    }

    /**
     * Every job not settled, whatever its status: the worker's list. A job
     * that ended is in it until the worker settles it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listUnsettledJobs(): array
    {
        return $this->readJobs([], 0, true);
    }

    /**
     * Mark a job that has ended, and holds no keys, as one the worker and
     * the queued lookups skip unopened; pruneSettledJobs() removes it later.
     */
    public function settleJob(string $jobId): void
    {
        $job = $this->getJob($jobId);
        if ($job === null || !in_array((string)($job['status'] ?? ''), self::FINISHED_JOB_STATUSES, true)) {
            throw new \LogicException('Only a job that has ended is settled: ' . $jobId);
        }
        $this->ensureDir($this->settledJobsDir());
        if (file_put_contents($this->settledJobsDir() . '/' . $this->slug($jobId), '') === false) {
            throw new DatabaseException('Could not settle sync job ' . $jobId);
        }
    }

    /**
     * Remove every job settled more than $olderThanSeconds ago: its record,
     * its event log and their lock files. The number removed.
     */
    public function pruneSettledJobs(int $olderThanSeconds = self::SETTLED_JOB_KEPT_SECONDS, ?int $now = null): int
    {
        $this->checkAgainstARestore();
        $cutoff = ($now ?? time()) - $olderThanSeconds;
        $removed = 0;
        foreach (@scandir($this->settledJobsDir()) ?: [] as $name) {
            $marker = $this->settledJobsDir() . '/' . $name;
            if ($name === '.' || $name === '..' || !is_file($marker)) {
                continue;
            }
            $settledAt = @filemtime($marker);
            if ($settledAt === false || $settledAt >= $cutoff) {
                continue;
            }
            $record = $this->dir('jobs') . '/' . $name . '.json';
            $events = $this->dir('jobs') . '/' . $name . '.events.json';
            // Under the run's lock, and only a job still ended: a run that
            // holds it can yet requeue it.
            $release = $this->tryJobLock($name);
            if ($release === null) {
                continue; // tried again by the next run
            }
            try {
                $job = is_file($record) ? $this->readJsonFile($record, []) : null;
                if ($job !== null && !in_array((string)($job['status'] ?? ''), self::FINISHED_JOB_STATUSES, true)) {
                    if (!@unlink($marker)) {
                        throw new DatabaseException('Could not unsettle sync job ' . $name);
                    }
                    continue;
                }
                foreach ([$record, $events] as $file) {
                    if (is_file($file) && !@unlink($file)) {
                        continue 2; // kept, and tried again by the next run
                    }
                }
                @unlink($marker);
            } finally {
                $release();
            }
            $this->unlinkUnheldLock($record . '.lock');
            $this->unlinkUnheldLock($events . '.lock');
            $this->unlinkUnheldLock($this->dir('locks') . '/job-' . $name . '.lock');
            $removed++;
        }

        return $removed;
    }

    private function settledJobsDir(): string
    {
        return $this->dir('jobs') . '/settled';
    }

    /** @return array<int, array<string, mixed>> */
    private function readJobs(array $statuses, int $limit, bool $skipSettled): array
    {
        $this->checkAgainstARestore();
        $files = glob($this->dir('jobs') . '/*.json') ?: [];
        sort($files, SORT_STRING);
        $settled = $skipSettled ? array_flip(@scandir($this->settledJobsDir()) ?: []) : [];

        $rows = [];
        foreach ($files as $path) {
            if (str_ends_with($path, '.events.json') || isset($settled[basename($path, '.json')])) {
                continue;
            }
            $job = $this->readJsonFile($path, []);
            if (empty($job['job_id'])) {
                continue;
            }
            $status = (string)($job['status'] ?? '');
            if ($statuses !== [] && !in_array($status, $statuses, true)) {
                continue;
            }
            $rows[] = $job;
        }

        usort($rows, static function (array $a, array $b): int {
            return ((int)($a['next_run_at'] ?? 0)) <=> ((int)($b['next_run_at'] ?? 0));
        });

        if ($limit > 0 && count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
        }

        return $rows;
    }

    /**
     * @return callable(): void
     */
    public function acquireJobLock(string $jobId): callable
    {
        return $this->tryJobLock($jobId) ?? throw new DatabaseException('Job is already being processed');
    }

    /** The job's run lock, or null when another process holds it. */
    public function tryJobLock(string $jobId): ?callable
    {
        $path = $this->dir('locks') . '/job-' . $this->slug($jobId) . '.lock';
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            throw new DatabaseException('Unable to open job lock');
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }

        return static function () use ($fh): void {
            flock($fh, LOCK_UN);
            fclose($fh);
        };
    }

    public function loadSyncManifest(string $pairKey): array
    {
        $this->checkAgainstARestore();
        return $this->readJsonFile($this->manifestPath($pairKey), ['pair_key' => $pairKey, 'last_sync_epoch' => 0, 'mappings' => []]);
    }

    public function saveSyncManifest(string $pairKey, array $manifest): void
    {
        $manifest['pair_key'] = $pairKey;
        $manifest['updated_at'] = gmdate('c');
        $manifest = self::stamped($manifest, $this->noteRestoreSensitiveWrite());
        $this->writeJsonFileAtomic($this->manifestPath($pairKey), $manifest);
    }

    public function incrementMetric(string $name, int $delta = 1): void
    {
        $path = $this->dir('metrics') . '/metrics.json';
        $this->mutateJsonFile($path, ['counters' => []], static function (array $state) use ($name, $delta): array {
            $current = (int)($state['counters'][$name] ?? 0);
            $state['counters'][$name] = $current + $delta;
            $state['updated_at'] = gmdate('c');
            return $state;
        });
    }

    /** @return array<string, mixed> */
    public function metrics(): array
    {
        return $this->readJsonFile($this->dir('metrics') . '/metrics.json', ['counters' => [], 'updated_at' => null]);
    }

    /** @param array<string, mixed> $meta */
    public function startSpan(string $name, array $meta = []): string
    {
        $id = bin2hex(random_bytes(8));
        $span = [
            'span_id' => $id,
            'name' => $name,
            'status' => 'running',
            'meta' => $this->sanitizeSensitive($meta),
            'started_at' => gmdate('c'),
            'started_at_epoch' => time(),
            'ended_at' => null,
            'ended_at_epoch' => null,
            'duration_ms' => null,
        ];
        $this->mutateJsonFile($this->spansPath(), ['items' => []], static function (array $state) use ($span): array {
            $state['items'][] = $span;
            if (count($state['items']) > self::DEFAULT_RETENTION) {
                $state['items'] = array_slice($state['items'], -self::DEFAULT_RETENTION);
            }
            return $state;
        });
        return $id;
    }

    /** @param array<string, mixed> $meta */
    public function endSpan(string $spanId, string $status = 'ok', array $meta = []): void
    {
        $resultMeta = $this->sanitizeSensitive($meta);
        $this->mutateJsonFile($this->spansPath(), ['items' => []], static function (array $state) use ($spanId, $status, $resultMeta): array {
            if (!is_array($state['items'] ?? null)) {
                return $state;
            }

            $now = time();
            foreach ($state['items'] as &$item) {
                if ((string)($item['span_id'] ?? '') !== $spanId) {
                    continue;
                }
                $item['status'] = $status;
                $item['ended_at'] = gmdate('c');
                $item['ended_at_epoch'] = $now;
                $started = (int)($item['started_at_epoch'] ?? $now);
                $item['duration_ms'] = max(0, ($now - $started) * 1000);
                $item['result_meta'] = $resultMeta;
                break;
            }
            unset($item);

            return $state;
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function listSpans(?string $name = null, int $limit = 200): array
    {
        $state = $this->readJsonFile($this->spansPath(), ['items' => []]);
        $items = is_array($state['items'] ?? null) ? $state['items'] : [];
        $filtered = [];
        foreach ($items as $item) {
            if ($name !== null && $name !== '' && (string)($item['name'] ?? '') !== $name) {
                continue;
            }
            $filtered[] = $item;
        }

        usort($filtered, static function (array $a, array $b): int {
            return ((int)($b['started_at_epoch'] ?? 0)) <=> ((int)($a['started_at_epoch'] ?? 0));
        });
        if ($limit > 0 && count($filtered) > $limit) {
            $filtered = array_slice($filtered, 0, $limit);
        }
        return $filtered;
    }

    /** @param array<string, mixed> $payload */
    public function sanitize(array $payload): array
    {
        return $this->sanitizeSensitive($payload);
    }

    /**
     * Soft per-source rate limit for unauthenticated endpoints.
     *
     * The bucket is keyed on the client VisitorIp::fromServer() names: the
     * TCP peer (REMOTE_ADDR), or behind a proxy listed in
     * P202_TRUSTED_PROXIES the client that proxy saw. Never on a header
     * from any other peer: X-Forwarded-For is attacker-chosen on an open
     * endpoint, so keying on it lets a flooder mint a fresh bucket per
     * request — the limit never fires AND every spoofed value becomes a
     * state file. Behind a proxy nobody listed the peer is the proxy, so
     * callers size $maxPerWindow as an aggregate ceiling too.
     *
     * Soft means the limiter's own failure never blocks the request:
     * returns the retry-after seconds when the limit is exceeded, and null
     * when the request may proceed — including when the limiter itself
     * errored (logged). Also opportunistically garbage-collects stale
     * bucket files so the directory stays bounded by recent distinct peers.
     */
    public function softIpRateLimit(string $prefix, int $maxPerWindow, int $windowSeconds, ?string $peerIp = null): ?int
    {
        try {
            if (mt_rand(1, 100) === 1) {
                $this->pruneStaleRateLimits(max(3600, $windowSeconds * 10));
            }
            $rate = $this->consumeRateLimit(self::softIpBucket($prefix, $peerIp), $maxPerWindow, $windowSeconds);
            if (!$rate['allowed']) {
                return max(1, (int)$rate['reset_at'] - time());
            }
            return null;
        } catch (\Throwable $e) {
            error_log('p202: rate limiter unavailable, serving request: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * softIpRateLimit()'s answer without counting this request: the
     * retry-after seconds when the source has already used its window, else
     * null. For an endpoint that counts only its failures, checked before
     * the work so a source over its budget is refused before anything is
     * spent. Soft in the same way: a limiter that cannot answer is logged
     * and serves the request.
     */
    public function softIpRateLimitExceeded(
        string $prefix,
        int $maxPerWindow,
        int $windowSeconds,
        ?string $peerIp = null
    ): ?int {
        try {
            $state = $this->readJsonFile(
                $this->rateLimitPath(self::softIpBucket($prefix, $peerIp)),
                ['window_start' => 0, 'count' => 0],
                true
            );
            [$windowStart, $count] = [(int)($state['window_start'] ?? 0), (int)($state['count'] ?? 0)];
            $resetAt = $windowStart + $windowSeconds;
            if ($windowStart > 0 && time() < $resetAt && $count >= $maxPerWindow) {
                return max(1, $resetAt - time());
            }
            return null;
        } catch (\Throwable $e) {
            error_log('p202: rate limiter unavailable, serving request: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The bucket of a soft per-source limit: the client (VisitorIp), or one
     * shared bucket when there is none (CLI, misconfigured SAPI) rather than
     * an attacker-nameable one.
     */
    private static function softIpBucket(string $prefix, ?string $peerIp): string
    {
        $ip = $peerIp ?? \Prosper202\Http\VisitorIp::fromServer($_SERVER);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = 'unknown';
        }
        return $prefix . ':' . substr($ip, 0, 64);
    }

    /**
     * Delete rate-limit bucket files whose window is long over. Buckets are
     * one small JSON file per distinct source; without collection the
     * directory grows with every source ever seen.
     */
    public function pruneStaleRateLimits(int $maxAgeSeconds): void
    {
        $dir = $this->dir('rate_limits');
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }
        $cutoff = time() - $maxAgeSeconds;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            // Buckets, and the temp files a process killed between write and
            // rename leaves behind (`<name>.json.tmp-xxxx`) — collecting only
            // `.json` left those orphans to accumulate forever in the very
            // directory this pass exists to bound.
            $isBucket = str_ends_with($entry, '.json');
            $isLock = str_ends_with($entry, '.json.lock');
            $isOrphanTemp = str_contains($entry, '.json.tmp-');
            if (!$isBucket && !$isLock && !$isOrphanTemp) {
                continue;
            }
            $path = $dir . '/' . $entry;
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }
            if ($isLock) {
                // Neither of the cheap tests can decide a lock is free. Its
                // mtime is its CREATION time — taking the lock does not
                // touch it — and a missing bucket file is also the state of
                // the request that revives an idle peer, possibly one this
                // very pass emptied moments earlier. Deleting a held lock
                // leaves two processes holding LOCK_EX on different inodes,
                // which is the lost update the lock exists to prevent, so
                // what protects it is taking it.
                if (is_file(substr($path, 0, -strlen('.lock')))) {
                    continue;
                }
                $this->unlinkUnheldLock($path);
                continue;
            }
            if ($isBucket) {
                $this->unlinkIdleBucket($path, $cutoff);
                continue;
            }
            @unlink($path);
        }
    }

    /**
     * Remove a bucket only under its own lock, and only if it is still idle
     * once the lock is held. The mtime above was read without the lock, so a
     * request could rewrite the bucket between that read and an unlink —
     * deleting a live count, and for a quota (reserveQuota()) handing the
     * rest of the window a fresh budget. Taken non-blocking: a bucket someone
     * is inside is live by definition, and a collection pass that runs on a
     * request path must not wait on one. With the lock held, a writer that
     * comes after reads no file — a fresh window, which is what a bucket idle
     * past $cutoff (never less than an hour, many windows) already was. The
     * lock file goes with the bucket, while still held, as unlinkUnheldLock()
     * removes one; 'c+' because a bucket with no lock file beside it is still
     * one a writer may be about to lock.
     */
    private function unlinkIdleBucket(string $path, int $cutoff): void
    {
        $lockPath = $path . '.lock';
        $fh = @fopen($lockPath, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                return;
            }
            clearstatcache(true, $path);
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($path);
                @unlink($lockPath);
            }
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    /**
     * Remove a stale lock file only when no one is inside its critical
     * section: the unlink runs while this pass itself holds LOCK_EX, so a
     * mutateJsonFile() that already has the lock keeps its file. The
     * remaining window is the instant between fopen() and flock() there — a
     * caller that opened this inode microseconds ago still ends up alone on
     * it — versus the whole critical section before. 'r+' rather than 'c+':
     * a collection pass must never create the file it came to delete.
     */
    private function unlinkUnheldLock(string $path): void
    {
        $fh = @fopen($path, 'r+');
        if ($fh === false) {
            return;
        }
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            @unlink($path);
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }

    /**
     * Take $cost units of a fixed-window quota, or refuse without taking any.
     *
     * The per-registration install cap and the per-install event cap (plan
     * §7.1): unlike softIpRateLimit(), a refused request consumes nothing —
     * what is over the cap is neither stored nor counted — and the check
     * fails CLOSED: a store that cannot be read or written throws, and the
     * caller answers 503 rather than guessing (the SDK retries 5xx, so an
     * outage of the limiter delays installs and loses none). The bucket file
     * is written under the same exclusive lock as the rate limits, so a
     * burst cannot all read the same count; its name is the rate-limit path
     * (slug plus a hash of the whole bucket), so the caller's bucket string
     * must itself be injective (CLAUDE.md #17).
     *
     * An admitted cost is spent when it is taken, before the caller does the
     * work; a caller whose work then fails (or turns out to have been done
     * already) gives it back with refundQuota(), so the cap counts what was
     * recorded rather than what was attempted. The window is fixed, not
     * sliding: a burst straddling a window boundary can take up to twice
     * the limit in a short span. And the bucket is a file under this store's
     * directory, so web hosts that do not share it each keep their own count.
     *
     * @return int|null seconds until the window resets when refused, null when admitted
     * @throws \RuntimeException when the quota cannot be read or written
     */
    public function reserveQuota(string $bucket, int $limit, int $windowSeconds, int $cost = 1): ?int
    {
        return $this->reserveQuotaWindow($bucket, $limit, $windowSeconds, $cost)['retry_after'];
    }

    /**
     * reserveQuota(), also naming the window the cost was charged to, which
     * refundQuota() needs to give it back to that window and no other.
     *
     * @return array{retry_after: int|null, window_start: int} retry_after null when admitted
     * @throws \RuntimeException when the quota cannot be read or written
     */
    #[\Override]
    public function reserveQuotaWindow(string $bucket, int $limit, int $windowSeconds, int $cost = 1): array
    {
        if ($limit < 1 || $windowSeconds < 1 || $cost < 1) {
            throw new \InvalidArgumentException('a quota needs a positive limit, window and cost');
        }
        $now = time();
        $admitted = false;
        $resetAt = $now + $windowSeconds;
        $charged = $now;
        $this->mutateJsonFile(
            $this->rateLimitPath($bucket),
            ['window_start' => 0, 'count' => 0],
            static function (array $state) use ($now, $limit, $windowSeconds, $cost, &$admitted, &$resetAt, &$charged): array {
                [$windowStart, $count] = self::quotaState($state);
                if ($windowStart <= 0 || ($now - $windowStart) >= $windowSeconds || $windowStart > $now) {
                    $windowStart = $now;
                    $count = 0;
                }
                $resetAt = $windowStart + $windowSeconds;
                $charged = $windowStart;
                if ($count + $cost <= $limit) {
                    $count += $cost;
                    $admitted = true;
                }

                return ['window_start' => $windowStart, 'count' => $count, 'updated_at' => gmdate('c')];
            },
            true
        );

        return ['retry_after' => $admitted ? null : max(1, $resetAt - $now), 'window_start' => $charged];
    }

    /**
     * Give back $cost units that reserveQuotaWindow() charged to the window
     * starting at $windowStart: a request that was admitted and then did not
     * do the work it paid for (it failed, or what it carried was already
     * stored). Under the same exclusive lock and as strict as the charge —
     * a bucket that cannot be read or written throws, and is never
     * overwritten as though it held nothing. It never takes a count below
     * zero, and it refunds nothing once that window has closed: the next
     * window never held the charge, and crediting it would let a failure
     * buy the next minute more than the cap.
     *
     * @return bool whether the units went back (false: the window had already closed)
     * @throws \RuntimeException when the quota cannot be read or written
     */
    #[\Override]
    public function refundQuota(string $bucket, int $windowSeconds, int $cost, int $windowStart): bool
    {
        if ($windowSeconds < 1 || $cost < 1 || $windowStart < 1) {
            throw new \InvalidArgumentException('a refund needs a positive window, cost and window start');
        }
        $refunded = false;
        $path = $this->rateLimitPath($bucket);
        $this->mutateJsonFile(
            $path,
            ['window_start' => 0, 'count' => 0],
            static function (array $state) use ($windowStart, $cost, &$refunded): array {
                [$current, $count] = self::quotaState($state);
                if ($current !== $windowStart) {
                    return $state;
                }
                $refunded = true;

                return ['window_start' => $current, 'count' => max(0, $count - $cost), 'updated_at' => gmdate('c')];
            },
            true
        );

        return $refunded;
    }

    /**
     * A quota bucket's window start and count, or a throw: a malformed
     * bucket is never read as "nothing used" (CLAUDE.md #11).
     *
     * @param array<string, mixed> $state
     * @return array{0: int, 1: int}
     */
    private static function quotaState(array $state): array
    {
        $windowStart = $state['window_start'] ?? 0;
        $count = $state['count'] ?? 0;
        if (!is_int($windowStart) || !is_int($count) || $count < 0) {
            throw new DatabaseException('Quota state is malformed');
        }

        return [$windowStart, $count];
    }

    /** @return array{allowed: bool, remaining: int, reset_at: int} */
    public function consumeRateLimit(string $bucket, int $maxPerWindow, int $windowSeconds): array
    {
        $path = $this->rateLimitPath($bucket);
        $now = time();

        // The increment runs under mutateJsonFile's exclusive lock, not as a
        // bare read-then-write: concurrent callers would otherwise all read
        // the same count and each write count+1, so a burst of N requests
        // advanced the window by 1. A limiter that under-counts under
        // concurrency fails in exactly the situation it exists for, and this
        // one now fronts two unauthenticated endpoints.
        $windowStart = 0;
        $count = 0;
        $this->mutateJsonFile(
            $path,
            ['window_start' => 0, 'count' => 0],
            static function (array $state) use ($now, $windowSeconds, &$windowStart, &$count): array {
                $windowStart = (int)($state['window_start'] ?? 0);
                $count = (int)($state['count'] ?? 0);
                if ($windowStart <= 0 || ($now - $windowStart) >= $windowSeconds) {
                    $windowStart = $now;
                    $count = 0;
                }
                $count++;
                return [
                    'window_start' => $windowStart,
                    'count' => $count,
                    'updated_at' => gmdate('c'),
                ];
            }
        );

        return [
            'allowed' => $count <= $maxPerWindow,
            'remaining' => max(0, $maxPerWindow - $count),
            'reset_at' => $windowStart + $windowSeconds,
        ];
    }

    /**
     * The operator's directory as P202_SERVER_STATE_DIR names it, or null
     * when it is unset. The one read of the variable: a store keeps its
     * records in the install's directory inside it (installDirectoryIn()).
     */
    public static function operatorDirectory(): ?string
    {
        $env = getenv('P202_SERVER_STATE_DIR');
        if (!is_string($env) || trim($env) === '') {
            return null;
        }
        $dir = rtrim(trim($env), '/');

        return $dir === '' ? '/' : $dir;
    }

    /**
     * @param (\Closure(): string)|null $installId
     */
    private function resolveDefaultBaseDir(?\Closure $installId): string
    {
        $operatorDir = self::operatorDirectory();
        if ($operatorDir !== null) {
            return self::installDirectoryIn($operatorDir, $installId);
        }

        // The temp dir is machine-wide, so the default is scoped by instance
        // identity: without this, two instances served on one host would
        // share idempotency replays, staged changes, sync jobs, and
        // rate-limit buckets. Deployments that want a specific location
        // (e.g. a persistent volume) set P202_SERVER_STATE_DIR explicitly,
        // which wins above.
        $tmp = rtrim((string)sys_get_temp_dir(), '/');
        $legacy = $tmp . '/p202-api-v3-state';

        // A process with no database name in scope (a test run, a script that
        // loads the configuration inside a function) refuses. It used one
        // "unscoped" directory, which every such process on the host shared,
        // whatever install or test run it was (CLAUDE.md #11).
        global $dbname, $dbhost;
        if (!is_string($dbname) || trim($dbname) === '') {
            throw new DatabaseException('', new \LogicException(
                'The default API state directory is named by the database, and no database name ($dbname) is in'
                . ' scope: load 202-config.php at file scope, set P202_SERVER_STATE_DIR, or give the store a'
                . ' directory.'
            ));
        }
        $host = is_string($dbhost) ? $dbhost : '';

        // The database's host and name do not tell two installs apart: one
        // dropped and installed again under the same name had the same
        // directory, so every Idempotency-Key its predecessor answered
        // replayed that answer and created nothing, and the predecessor's
        // staged changes were listed and applied here (measured: its staged
        // DELETE of campaign 1 deleted the new install's campaign 1). The
        // install's id is minted with its schema, so a reinstall changes it.
        // It is read from the database, and a store that cannot read it
        // refuses rather than falling back to the name the database alone
        // gives (CLAUDE.md #11: a fallback is a namespace too). Host and
        // name are length-prefixed, so no pair runs together as another's
        // (CLAUDE.md #17).
        $database = $legacy . '-' . substr(sha1(strlen($host) . ':' . $host . '|' . $dbname), 0, 12);
        $scoped = $database . '-' . substr(sha1(self::installIdFrom($installId)), 0, 12);

        // The pre-scoping directory is never adopted. This renamed it into
        // place for an instance with no directory of its own, so in-flight
        // staged changes and sync jobs would survive the upgrade. But nothing
        // in it says whose it is: every install on the host wrote it before
        // the scoping, one still on an older version still does, and in a
        // temp dir anyone can create it. What it holds decides things — an
        // Idempotency-Key recorded there replayed another install's response
        // to this one's caller and executed nothing; a staged change recorded
        // there was listed for this install's users to apply, against this
        // install's database (measured: both, in a brand-new instance on
        // another database). State that cannot be attributed must not
        // resolve to "ours" (CLAUDE.md #11), so it is left where it is and
        // the log says so once a process, naming the way an operator who
        // knows it is theirs carries it over.
        if (!is_dir($scoped)) {
            static $legacyNoted = [];
            if (is_dir($legacy) && !isset($legacyNoted[$scoped])) {
                $legacyNoted[$scoped] = true;
                error_log(sprintf(
                    'p202: the shared API state directory %s is not adopted: nothing in it says which install'
                    . ' wrote it. This instance uses %s. If it holds this install\'s own staged changes and'
                    . ' sync jobs (an upgrade from before 1.9.75), move it there before the next request.',
                    $legacy,
                    $scoped
                ));
            }
            self::noteEarlierInstalls($tmp, $host . '|' . $dbname, $database, $scoped);
        }

        return self::privateTempDirectory($scoped);
    }

    /**
     * The install's id from $installId, or a refusal: a store whose
     * directory is named by the install has no other name to take.
     *
     * @param (\Closure(): string)|null $installId
     */
    private static function installIdFrom(?\Closure $installId): string
    {
        if ($installId === null) {
            throw new DatabaseException('', new \LogicException(
                'The default API state directory is named by the install, and this store was built without'
                . ' it: build it with ServerStateStore::forInstall($db), or give it a directory.'
            ));
        }
        try {
            $id = $installId();
        } catch (\Throwable $e) {
            throw new DatabaseException('', new \RuntimeException(
                'The API state directory is named by this install\'s id, which could not be read, so no'
                . ' state is read or written',
                0,
                $e
            ));
        }
        if ($id === '') {
            throw new DatabaseException('The install\'s id is empty, and it names the API state directory');
        }

        return $id;
    }

    /**
     * The install's own directory inside the operator's P202_SERVER_STATE_DIR,
     * $operatorDir: install-<hash of the install's id>, made here when absent.
     *
     * The operator's directory held one install's state at its top level,
     * whichever install was there, so a database dropped and installed again
     * under it -- on the Coolify stack, any reset of the db_data volume --
     * read its predecessor's records as its own, as the temp-dir default did
     * before it was named by the install. A reinstall starts in a directory
     * of its own now. When the id cannot be read the store refuses, and
     * never falls back to the operator's directory bare (CLAUDE.md #11: a
     * fallback is a namespace too).
     *
     * The operator vouches for $operatorDir; the install's directory inside
     * it is used only when it is a real directory owned by this process's
     * user that its group and others cannot write, as in the temp dir. There
     * is no alternative to take: a refused one is logged and refused. A
     * process running as root does not make it in a directory another user
     * owns, where the web server's user could not use it.
     *
     * @param (\Closure(): string)|null $installId
     */
    private static function installDirectoryIn(string $operatorDir, ?\Closure $installId): string
    {
        $base = rtrim($operatorDir, '/');
        $dir = $base . '/' . self::INSTALL_DIR_PREFIX . substr(sha1(self::installIdFrom($installId)), 0, 12);
        if (@lstat($dir) === false) {
            if (!is_dir($operatorDir) && !@mkdir($operatorDir, 0700, true) && !is_dir($operatorDir)) {
                throw new DatabaseException(
                    'The API state directory ' . $operatorDir . ' (P202_SERVER_STATE_DIR) is not a directory and'
                    . ' could not be made'
                );
            }
            // stat(), not lstat(): the operator's directory may be a link to where it really is.
            $owner = @stat($operatorDir);
            if (self::effectiveUid($operatorDir) === 0 && is_array($owner) && (int) $owner['uid'] !== 0) {
                throw self::refuseInstallDirectory(
                    $dir,
                    'it is not there yet, and P202_SERVER_STATE_DIR is owned by uid ' . $owner['uid'],
                    'This process runs as root, and a directory it made would be one the web server\'s user'
                        . ' cannot use: run it as the user that owns ' . $operatorDir . '.'
                );
            }
            self::noteEarlierStateIn($operatorDir, $dir);
            @mkdir($dir, 0700);
        }
        $euid = self::effectiveUid($operatorDir);
        $why = self::untrustedBecause(@lstat($dir), $euid);
        if ($why !== null) {
            throw self::refuseInstallDirectory($dir, $why, $euid === 0
                ? 'This process runs as root: if the owner is the web server\'s user, run it as that user;'
                    . ' if not, remove the directory.'
                : 'If it holds this install\'s state, make it a directory only this server\'s user owns and can'
                    . ' write (chown -R, chmod 0700); if not, remove it.');
        }

        return $dir;
    }

    /** Log a refused install directory and the exception that refuses it. */
    private static function refuseInstallDirectory(string $dir, string $why, string $remedy): DatabaseException
    {
        $message = 'The API state directory ' . $dir . ' is not used: ' . $why . '. ' . $remedy;
        error_log('p202: ' . $message);

        return new DatabaseException($message);
    }

    /**
     * Say once a process what in the operator's P202_SERVER_STATE_DIR,
     * $operatorDir, holds state that is not this install's directory $dir:
     * the store's directories at its top level, written there before 1.9.79,
     * and other installs' directories. None is read, adopted or removed --
     * whose it is cannot be shown (CLAUDE.md #11) -- so the log names each
     * for the operator. Anything else in the directory is the operator's and
     * is not mentioned.
     */
    private static function noteEarlierStateIn(string $operatorDir, string $dir): void
    {
        $names = @scandir($operatorDir);
        if ($names === false) {
            // Advice only: a listing that fails names nothing, and nothing depends on it.
            return;
        }
        static $noted = [];
        $topLevel = [];
        foreach ($names as $name) {
            $path = rtrim($operatorDir, '/') . '/' . $name;
            if ($path === $dir || isset($noted[$path]) || !is_dir($path)) {
                continue;
            }
            if (in_array($name, self::STATE_DIRS, true)) {
                $topLevel[] = $name;
                continue;
            }
            if (preg_match('/^' . self::INSTALL_DIR_PREFIX . '[0-9a-f]{12}$/D', $name) !== 1) {
                continue;
            }
            $noted[$path] = true;
            error_log(sprintf(
                'p202: the API state directory %s is not used: it holds the state of another install, an earlier'
                . ' install of this database (one dropped and installed again) or another database whose'
                . ' P202_SERVER_STATE_DIR is this directory too. This install uses %s. If no install uses it any'
                . ' more, remove it.',
                $path,
                $dir
            ));
        }
        if ($topLevel !== [] && !isset($noted[$operatorDir])) {
            $noted[$operatorDir] = true;
            error_log(sprintf(
                'p202: the API state in %s (%s) is not used: it was written before 1.9.79, when'
                . ' P202_SERVER_STATE_DIR held one install\'s state at its top level, so it is this install\'s'
                . ' from before its upgrade to 1.9.79 or an earlier install\'s of a database the directory'
                . ' served. This install uses %s. If it holds this install\'s own staged changes or sync jobs,'
                . ' copy what it holds into %s and then remove it; otherwise remove it.',
                $operatorDir,
                implode(', ', array_map(static fn (string $name): string => $name . '/', $topLevel)),
                $dir,
                $dir
            ));
        }
    }

    /**
     * Say once a process which directories in the temp dir hold the state of
     * an earlier install of this database: the one named by the database
     * alone (before 1.9.79), and those named by the database and another
     * install. None is read, adopted or removed -- whose it is cannot be
     * shown (CLAUDE.md #11) -- so the log names each for the operator.
     */
    private static function noteEarlierInstalls(string $tmp, string $database, string $prefix, string $scoped): void
    {
        $names = @scandir($tmp);
        if ($names === false) {
            // Advice only: a listing that fails names nothing, and nothing depends on it.
            return;
        }
        $byDatabase = $tmp . '/p202-api-v3-state-' . substr(sha1($database), 0, 12);
        static $noted = [];
        foreach ($names as $name) {
            $dir = $tmp . '/' . $name;
            $another = str_starts_with($dir, $prefix . '-')
                && $dir !== $scoped
                && !str_starts_with($dir, $scoped . '.');
            if (($dir !== $byDatabase && !$another) || isset($noted[$dir]) || !is_dir($dir)) {
                continue;
            }
            $noted[$dir] = true;
            error_log($another
                ? sprintf(
                    'p202: the API state directory %s is not used: it holds the state of an earlier install of'
                    . ' this database (one dropped and installed again under the same name). This install uses'
                    . ' %s. Remove it.',
                    $dir,
                    $scoped
                )
                : sprintf(
                    'p202: the API state directory %s is not used: it is named by the database alone, as before'
                    . ' 1.9.79, so it holds the state of this install from before its upgrade to 1.9.79 or of an'
                    . ' earlier install of this database. This install uses %s. If it holds this install\'s own'
                    . ' staged changes or sync jobs, copy what it holds into %s; otherwise remove it.',
                    $dir,
                    $scoped,
                    $scoped
                ));
        }
    }

    /**
     * How many numbered alternatives (`<dir>.1` ...) privateTempDirectory()
     * tries after the directory it was asked for.
     */
    private const PRIVATE_DIR_ALTERNATIVES = 3;

    /**
     * $preferred, a directory in the machine-wide temp dir, if this process
     * can trust it: made here, or already there as a real directory (not a
     * symbolic link) owned by this process's effective user that neither its
     * group nor anyone else can write. Otherwise the first numbered
     * alternative that is, made if absent; the refusal is logged once a
     * process (a request, under a web server), naming the directory and why.
     *
     * The path is a name in a temp dir anyone can write -- before 1.9.79 a
     * hash of the database host and name alone, which anyone could work
     * out -- so another local user could make it first and fill it: an
     * idempotency record there replayed its response to this
     * install's caller and created nothing, and a staged change there was
     * listed for this install's users to apply against this database
     * (measured on a live instance: a POST /aff-networks answered 201 with
     * the planted body, and GET /staged-changes listed the planted DELETE).
     * Its owner could also read every response this install recorded there.
     *
     * A process running as root never takes an alternative: it cannot tell
     * the web server's user, who owns the store the web tier writes, from
     * anyone else, and a directory of its own would be a store the web tier
     * never reads. It refuses instead, saying to run as the web server's
     * user. When every candidate is refused the store refuses to start;
     * P202_SERVER_STATE_DIR names a directory the operator vouches for, and
     * the install's directory inside it is held to the same rule
     * (installDirectoryIn()).
     */
    private static function privateTempDirectory(string $preferred): string
    {
        $euid = self::effectiveUid();
        $refused = [];
        for ($n = 0; $n <= self::PRIVATE_DIR_ALTERNATIVES; $n++) {
            $candidate = $n === 0 ? $preferred : $preferred . '.' . $n;
            if (@lstat($candidate) === false) {
                // Nothing there: make it ours. A mkdir that loses a race to
                // someone else's falls through to the same checks.
                @mkdir($candidate, 0700);
            }
            $stat = @lstat($candidate);
            $why = self::untrustedBecause($stat, $euid);
            if ($why === null) {
                if ($refused !== []) {
                    self::logRefusedOnce($preferred, $refused, $candidate);
                }
                return $candidate;
            }
            $refused[$candidate] = $why;
            if ($euid === 0 && is_array($stat) && (int) $stat['uid'] !== 0) {
                break;
            }
        }

        $list = implode('; ', array_map(
            static fn (string $dir, string $why): string => $dir . ' (' . $why . ')',
            array_keys($refused),
            $refused
        ));
        $remedy = $euid === 0
            ? 'This process runs as root: if the owner is the web server\'s user, run it as that user;'
                . ' if not, remove the directory. Or set P202_SERVER_STATE_DIR.'
            : 'Remove the directories that are not this install\'s, or set P202_SERVER_STATE_DIR to a directory'
                . ' only this server\'s user can write.';
        error_log('p202: no API state directory this process can trust: ' . $list . '. ' . $remedy);

        throw new DatabaseException('No API state directory this process can trust: ' . $list . '. ' . $remedy);
    }

    /**
     * Why a directory's lstat() says it is not this user's alone, or null
     * when it is.
     *
     * @param array<int|string, int>|false $stat
     */
    private static function untrustedBecause(array|false $stat, int $euid): ?string
    {
        if ($stat === false) {
            return 'it could not be created';
        }
        $type = $stat['mode'] & 0170000;
        if ($type === 0120000) {
            return 'it is a symbolic link';
        }
        if ($type !== 0040000) {
            return 'it is not a directory';
        }
        if ((int) $stat['uid'] !== $euid) {
            return 'it is owned by uid ' . $stat['uid'] . ', not this process\'s uid ' . $euid;
        }
        if (($stat['mode'] & 0022) !== 0) {
            return sprintf('its group or others can write it (mode %04o)', $stat['mode'] & 07777);
        }

        return null;
    }

    /**
     * @param array<string, string> $refused directory => why
     */
    private static function logRefusedOnce(string $preferred, array $refused, string $used): void
    {
        static $logged = [];
        if (isset($logged[$preferred])) {
            return;
        }
        $logged[$preferred] = true;
        foreach ($refused as $dir => $why) {
            error_log(sprintf(
                'p202: the API state directory %s is not used: %s, so another user may have made it or may'
                . ' change what is in it. This process uses %s. Remove %s if it is not this install\'s, or set'
                . ' P202_SERVER_STATE_DIR.',
                $dir,
                $why,
                $used,
                $dir
            ));
        }
    }

    /**
     * This process's effective uid: posix_geteuid(), else the owner of a
     * file it has just made in $probeDir, the temp dir by default
     * (getmyuid() is the owner of the script, which is not the same thing).
     */
    private static function effectiveUid(?string $probeDir = null): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        static $uid = null;
        if ($uid === null) {
            $probe = $probeDir === null ? @tempnam(sys_get_temp_dir(), 'p202-uid-') : @tempnam($probeDir, 'p202-uid-');
            $owner = is_string($probe) ? @fileowner($probe) : false;
            if (is_string($probe)) {
                @unlink($probe);
            }
            if ($owner === false) {
                throw new DatabaseException(
                    'Cannot tell which user this process runs as (PHP has no posix extension, and no file could'
                    . ' be made in ' . ($probeDir ?? 'the temp dir') . ' to ask), so no API state directory can be'
                    . ' shown to be its own.'
                );
            }
            $uid = $owner;
        }

        return $uid;
    }

    /**
     * Records are sharded by the Idempotency-Key, not by the request body:
     * a scope now covers a whole caller+operation, and without a shard every
     * keyed create for that caller would read and rewrite one growing file
     * under a lock. The shard depends on the key alone, so the same key
     * always resolves to the same file whatever the body — which is what
     * makes a changed body detectable instead of invisible.
     */
    private function idempotencyPath(string $scope, string $key): string
    {
        return $this->dir('idempotency') . '/' . sha1($scope) . '-' . substr(sha1($key), 0, 2) . '.json';
    }

    private function changesPath(string $entity): string
    {
        return $this->dir('changes') . '/' . $this->slug($entity) . '.json';
    }

    private function olderChangesPath(string $entity): string
    {
        return $this->dir('changes') . '/' . $this->slug($entity) . '.older.json';
    }

    private function jobPath(string $jobId): string
    {
        return $this->dir('jobs') . '/' . $this->slug($jobId) . '.json';
    }

    private function jobEventsPath(string $jobId): string
    {
        return $this->dir('jobs') . '/' . $this->slug($jobId) . '.events.json';
    }

    private function auditPath(): string
    {
        return $this->dir('audit') . '/sync_jobs.json';
    }

    private function manifestPath(string $pairKey): string
    {
        return $this->dir('manifests') . '/' . $this->slug($pairKey) . '.json';
    }

    private function pruneTokensPath(): string
    {
        return $this->dir('tokens') . '/prune.json';
    }

    private function connectCodesPath(): string
    {
        return $this->dir('tokens') . '/connect.json';
    }

    private function spansPath(): string
    {
        return $this->dir('traces') . '/spans.json';
    }

    /**
     * Bucket file for one rate-limit key. slug() is not injective — it
     * collapses every run of characters outside [a-z0-9._-] to a single '-'
     * — so `<prefix>:2001:db8::1` and `<prefix>:2001:db8:1::`, both forms
     * REMOTE_ADDR really produces, named the same file and shared one
     * ceiling: a flooder's 429 was answered to an unrelated peer. The
     * readable slug stays for whoever reads the directory; a short digest of
     * the RAW key is what makes the name unique.
     */
    private function rateLimitPath(string $bucket): string
    {
        $slug = $this->slug($bucket);
        if ($slug === '') {
            // A key with no slug-safe characters at all would otherwise
            // produce a filename starting with '-'.
            $slug = 'bucket';
        }
        return $this->dir('rate_limits') . '/' . $slug . '-' . substr(hash('sha256', $bucket), 0, 12) . '.json';
    }

    private function dir(string $name): string
    {
        return $this->baseDir . '/' . $name;
    }

    private function ensureDir(string $path): void
    {
        if (is_dir($path)) {
            return;
        }
        if (!mkdir($path, 0700, true) && !is_dir($path)) {
            throw new DatabaseException('Failed to create state directory');
        }
    }

    /**
     * Read-modify-write a JSON state file under an exclusive lock so concurrent callers
     * cannot lose each other's updates (the bare read-then-write pattern drops feed
     * entries and duplicates sequence numbers under concurrency).
     *
     * @param array<string, mixed> $default
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     */
    private function mutateJsonFile(string $path, array $default, callable $mutator, bool $strict = false): void
    {
        $this->ensureDir(dirname($path));
        $lockPath = $path . '.lock';
        $lh = fopen($lockPath, 'c+');
        if ($lh === false) {
            throw new DatabaseException('Unable to open state lock file');
        }
        if (!flock($lh, LOCK_EX)) {
            fclose($lh);
            throw new DatabaseException('Unable to acquire state lock');
        }

        try {
            $data = $this->readJsonFile($path, $default, $strict);
            $data = $mutator($data);
            $this->writeJsonFileAtomic($path, $data);
        } finally {
            flock($lh, LOCK_UN);
            fclose($lh);
        }
    }

    /**
     * A state file's contents, or $default when there is none. Strict, an
     * unreadable or undecodable file throws instead of reading as the
     * default: for a quota the default is "nothing used yet", the most
     * permissive answer there is (CLAUDE.md #11).
     */
    private function readJsonFile(string $path, array $default, bool $strict = false): array
    {
        if (!is_file($path)) {
            return $default;
        }

        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            if ($strict) {
                throw new DatabaseException('State file ' . basename($path) . ' could not be read');
            }
            return $default;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            if ($strict) {
                throw new DatabaseException('State file ' . basename($path) . ' is not a JSON object');
            }
            return $default;
        }

        return $decoded;
    }

    private function writeJsonFileAtomic(string $path, array $data): void
    {
        $dir = dirname($path);
        $this->ensureDir($dir);

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new DatabaseException('Failed to encode state payload');
        }

        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new DatabaseException('Failed to write state file');
        }

        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new DatabaseException('Failed to finalize state file');
        }
    }

    private function encodeCursor(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return '';
        }
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    private function decodeCursor(string $cursor): array
    {
        $padded = strtr($cursor, '-_', '+/');
        $padLen = strlen($padded) % 4;
        if ($padLen !== 0) {
            $padded .= str_repeat('=', 4 - $padLen);
        }
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw new DatabaseException('Invalid cursor');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new DatabaseException('Invalid cursor');
        }
        return $decoded;
    }

    private function sanitizeSensitive(array $payload): array
    {
        $copy = $payload;
        array_walk_recursive($copy, static function (&$value, $key): void {
            $k = strtolower((string)$key);
            if (str_contains($k, 'api_key') || str_contains($k, 'token') || str_contains($k, 'authorization')) {
                $value = '***REDACTED***';
            }
        });
        return $copy;
    }

    private function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9._-]+/', '-', $value) ?? '';
        return trim($value, '-');
    }

    /** @param array<string, mixed> $payload */
    private static function sortPayloadRecursive(array &$payload): void
    {
        foreach ($payload as &$value) {
            if (is_array($value)) {
                self::sortPayloadRecursive($value);
            }
        }
        unset($value);

        if (array_keys($payload) !== range(0, count($payload) - 1)) {
            ksort($payload, SORT_STRING);
        }
    }
}
