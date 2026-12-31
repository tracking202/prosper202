<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\OfflineConversion\StoredRow;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\Security\UnreadableSecret;

/**
 * An account's saved postbacks (202_saved_postbacks): each has an id in its
 * URL (PostbackReference), a mode, a token and a signing secret of its own,
 * replaced one at a time. A request naming one is held to it alone; one
 * naming none follows the account's setting (PostbackAuthStore), which a new
 * postback's mode is taken from unless one is chosen for it.
 *
 * The credentials are in the sealed integration secrets store, one secret
 * each (secretName()), which keeps the one a rotation replaced and records
 * every change without its value. One that cannot be opened throws where a
 * request presents it, and is replaced only by a rotation.
 *
 * A postback whose mode was taken from an account still at `off` until a
 * dated switch (PostbackAuthStore) takes the date with it, and switches by
 * itself: once the date has come, `token` is stored when the postback is
 * HOLD_WINDOW_DAYS old and the Inbound Log shows every request that named it
 * in that window authenticated. Choosing its mode ends the switch.
 *
 * Every read is on the primary, and every lookup by the account.
 */
final class SavedPostbackStore
{
    public const MAX_NAME = 100;
    /** Live ones per account: what one list or page can hold. */
    public const MAX_PER_ACCOUNT = 200;
    private const COLUMNS = 'postback_id, public_id, user_id, name, auth_mode, mode_is_own, token_required_from,'
        . ' switch_checked_at, created_at, updated_at, deleted_at';
    private const TABLE = TableRegistry::SAVED_POSTBACKS;

    private readonly IntegrationSecretStore $secrets;

    public function __construct(private readonly Connection $conn, ?IntegrationSecretStore $secrets = null)
    {
        $this->secrets = $secrets ?? new IntegrationSecretStore($conn);
    }

    /** The name its credential has in the integration secrets store. */
    public static function secretName(int $postbackId, PostbackCredential $credential): string
    {
        return 'postback_' . $postbackId . '_' . $credential->value;
    }

    /** @return list<SavedPostback> the account's live ones, by name */
    public function all(int $userId, ?int $now = null): array
    {
        $now ??= time();

        return array_map(fn (SavedPostback $p): SavedPostback => $this->switched($p, $now), $this->storedList($userId));
    }

    /** @return list<SavedPostback> the account's live ones without evaluating scheduled switches */
    public function storedList(int $userId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '`'
            . ' WHERE user_id = ? AND deleted_at IS NULL ORDER BY name, postback_id');
        $this->conn->bind($stmt, 'i', [$userId]);

        return array_map(self::of(...), $this->conn->fetchAll($stmt));
    }

    /** The account's live postback $postbackId, or null. */
    public function find(int $userId, int $postbackId, ?int $now = null): ?SavedPostback
    {
        $postback = $this->findStored($userId, $postbackId);

        return $postback === null ? null : $this->switched($postback, $now ?? time());
    }

    /** The account's live postback without evaluating a scheduled switch, or null. */
    public function findStored(int $userId, int $postbackId): ?SavedPostback
    {
        $row = $this->row($userId, $postbackId, false);

        return $row === null ? null : self::of($row);
    }

    /**
     * What a URL names: the account's postback with this public id, a deleted
     * one included (the caller refuses it), or null. Another account's is null.
     */
    public function named(int $userId, string $publicId, int $now): ?SavedPostback
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE public_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'si', [$publicId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : $this->switched(self::of($row), $now);
    }

    /**
     * The postback's settings with $credentials opened, the others null.
     *
     * @param list<PostbackCredential> $credentials
     * @throws UnreadableSecret for a stored one that cannot be opened
     */
    public function settings(SavedPostback $postback, array $credentials, int $now): PostbackAuthSettings
    {
        $token = in_array(PostbackCredential::TOKEN, $credentials, true)
            ? $this->secrets->open($postback->userId, self::secretName($postback->id, PostbackCredential::TOKEN), $now) : null;
        $secret = in_array(PostbackCredential::SIGNING_SECRET, $credentials, true)
            ? $this->secrets->open($postback->userId, self::secretName($postback->id, PostbackCredential::SIGNING_SECRET), $now) : null;

        return new PostbackAuthSettings(
            $postback->mode,
            $token?->current,
            $token?->setAt,
            $token?->previous,
            $token?->previousExpiresAt,
            $secret?->current,
            $secret?->setAt,
            $secret?->previous,
            $secret?->previousExpiresAt,
            tokenRequiredFrom: $postback->tokenRequiredFrom,
            switchCheckedAt: $postback->switchCheckedAt,
        );
    }

    /**
     * settings() for showing them: each credential that opens, and the ones
     * that do not (or are missing), which a rotation replaces.
     *
     * @return array{settings: PostbackAuthSettings, unreadable: list<PostbackCredential>}
     */
    public function shown(SavedPostback $postback, int $now): array
    {
        $readable = [];
        $unreadable = [];
        foreach (PostbackCredential::cases() as $credential) {
            try {
                $opened = $this->secrets->open($postback->userId, self::secretName($postback->id, $credential), $now);
            } catch (UnreadableSecret $error) {
                error_log('Saved postback ' . $postback->id . ': ' . $error->getMessage());
                $opened = null;
            }
            if ($opened === null) {
                $unreadable[] = $credential;
            } else {
                $readable[] = $credential;
            }
        }

        return ['settings' => $this->settings($postback, $readable, $now), 'unreadable' => $unreadable];
    }

    /**
     * A new postback with a token and a signing secret of its own. Without
     * $mode it takes the account's, and the date with it when the account is
     * at `off` until one.
     *
     * @throws SavedPostbackProblem for a name that is no name or taken, or an account that has MAX_PER_ACCOUNT
     */
    public function create(int $userId, string $name, ?PostbackAuthMode $mode, ?int $actorUserId, string $via, int $now): SavedPostback
    {
        $name = self::name($name);
        $accounts = new PostbackAuthStore($this->conn);
        $accounts->requirement($userId, $now); // a switch that is due is made first

        return $this->conn->transaction(function () use ($userId, $name, $mode, $actorUserId, $via, $now, $accounts): SavedPostback {
            $default = $accounts->lockedRequirement($userId, $now);
            $this->refuseTakenName($userId, $name, null);
            if (count($this->lockedLive($userId)) >= self::MAX_PER_ACCOUNT) {
                throw new SavedPostbackProblem('name', 'An account keeps at most ' . self::MAX_PER_ACCOUNT . ' saved postbacks; delete one you no longer use.');
            }
            $stmt = $this->conn->prepareWrite('INSERT INTO `' . self::TABLE . '`'
                . ' (user_id, public_id, name, auth_mode, mode_is_own, token_required_from, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $this->conn->bind($stmt, 'isssiiii', [
                $userId, PostbackReference::generate(), $name, ($mode ?? $default->mode)->value, $mode === null ? 0 : 1,
                $mode === null ? $default->switchAhead() : null, $now, $now,
            ]);
            $id = $this->conn->executeInsert($stmt);
            foreach (PostbackCredential::cases() as $credential) {
                $this->secrets->put($userId, self::secretName($id, $credential), self::generate($credential), 0, $actorUserId, $via, $now);
            }

            return $this->stored($userId, $id);
        });
    }

    /**
     * Its name, its mode, or both. A mode given is chosen for it: kept by
     * applyAccountMode() unless it is named there, and the end of a switch;
     * $followAccount takes the account's again instead, its date included.
     *
     * @return SavedPostback|null null when the account has no such live postback
     * @throws SavedPostbackProblem for a name that is no name or taken
     */
    public function update(int $userId, int $postbackId, ?string $name, ?PostbackAuthMode $mode, int $now, bool $followAccount = false): ?SavedPostback
    {
        if ($followAccount && $mode !== null) {
            throw new \InvalidArgumentException('A saved postback follows the account or has a mode of its own, not both');
        }
        $accounts = new PostbackAuthStore($this->conn);
        if ($followAccount) {
            $accounts->requirement($userId, $now); // a switch that is due is made first
        }
        $name = $name === null ? null : self::name($name);

        return $this->conn->transaction(function () use ($userId, $postbackId, $name, $mode, $now, $followAccount, $accounts): ?SavedPostback {
            $default = $accounts->lockedRequirement($userId, $now);
            if ($this->row($userId, $postbackId, true) === null) {
                return null;
            }
            if ($name !== null) {
                $this->refuseTakenName($userId, $name, $postbackId);
                $stmt = $this->conn->prepareWrite('UPDATE `' . self::TABLE . '` SET name = ?, updated_at = ? WHERE postback_id = ? AND user_id = ?');
                $this->conn->bind($stmt, 'siii', [$name, $now, $postbackId, $userId]);
                $this->conn->executeUpdate($stmt);
            }
            if ($mode !== null) {
                $this->storeMode($userId, $postbackId, $mode, true, null, $now);
            } elseif ($followAccount) {
                $this->storeMode($userId, $postbackId, $default->mode, false, $default->switchAhead(), $now);
            }

            return $this->stored($userId, $postbackId);
        });
    }

    /**
     * A new token or signing secret for this postback alone; the one it
     * replaces keeps working $graceSeconds.
     *
     * @return SavedPostback|null null when the account has no such live postback
     */
    public function rotate(int $userId, int $postbackId, PostbackCredential $credential, int $graceSeconds, ?int $actorUserId, string $via, int $now): ?SavedPostback
    {
        if ($graceSeconds < 0 || $graceSeconds > PostbackAuthStore::MAX_GRACE_SECONDS) {
            throw new \InvalidArgumentException('The grace period is 0 to ' . PostbackAuthStore::MAX_GRACE_SECONDS . ' seconds');
        }

        return $this->conn->transaction(function () use ($userId, $postbackId, $credential, $graceSeconds, $actorUserId, $via, $now): ?SavedPostback {
            if ($this->row($userId, $postbackId, true) === null) {
                return null;
            }
            $this->secrets->put($userId, self::secretName($postbackId, $credential), self::generate($credential), $graceSeconds, $actorUserId, $via, $now);

            return $this->stored($userId, $postbackId);
        });
    }

    /**
     * Delete it: its credentials go, its row stays, and every request still
     * naming it is refused from now on.
     *
     * @return bool false when the account has no such live postback
     */
    public function delete(int $userId, int $postbackId, ?int $actorUserId, string $via, int $now): bool
    {
        return $this->conn->transaction(function () use ($userId, $postbackId, $actorUserId, $via, $now): bool {
            if ($this->row($userId, $postbackId, true) === null) {
                return false;
            }
            foreach (PostbackCredential::cases() as $credential) {
                $this->secrets->clear($userId, self::secretName($postbackId, $credential), $actorUserId, $via, $now);
            }
            $stmt = $this->conn->prepareWrite('UPDATE `' . self::TABLE . '` SET deleted_at = ?, updated_at = ? WHERE postback_id = ? AND user_id = ?');
            $this->conn->bind($stmt, 'iiii', [$now, $now, $postbackId, $userId]);
            $this->conn->executeUpdate($stmt);

            return true;
        });
    }

    /**
     * "Apply to all postbacks": the account's mode on every saved postback
     * whose mode was not chosen for it, and on those of $overrideIds, which
     * then follow the account's again. The others with a mode of their own
     * are left as they are and answered as leftAlone; $dryRun answers the
     * same and writes nothing.
     *
     * @param list<int> $overrideIds postbacks with their own mode to change too
     * @return array{mode: PostbackAuthMode, changed: list<SavedPostback>, leftAlone: list<SavedPostback>, already: list<SavedPostback>}
     *         each as it was before
     * @throws SavedPostbackProblem when $overrideIds names one that is not the account's
     */
    public function applyAccountMode(int $userId, array $overrideIds, bool $dryRun, int $now): array
    {
        $accounts = new PostbackAuthStore($this->conn);
        $default = $accounts->requirement($userId, $now);
        if ($dryRun) {
            return self::plan($default, $this->all($userId, $now), $overrideIds);
        }

        return $this->conn->transaction(function () use ($userId, $overrideIds, $now, $accounts): array {
            $default = $accounts->lockedRequirement($userId, $now);
            $plan = self::plan($default, $this->lockedLive($userId), $overrideIds);
            foreach ($plan['changed'] as $postback) {
                $this->storeMode($userId, $postback->id, $default->mode, false, $default->switchAhead(), $now);
            }

            return $plan;
        });
    }

    /**
     * @param list<SavedPostback> $postbacks
     * @param list<int> $overrideIds
     * @return array{mode: PostbackAuthMode, changed: list<SavedPostback>, leftAlone: list<SavedPostback>, already: list<SavedPostback>}
     */
    private static function plan(PostbackAuthSettings $default, array $postbacks, array $overrideIds): array
    {
        $known = array_map(static fn (SavedPostback $p): int => $p->id, $postbacks);
        $unknown = array_values(array_diff($overrideIds, $known));
        if ($unknown !== []) {
            throw new SavedPostbackProblem('override_ids', 'Not a saved postback of this account: ' . implode(', ', $unknown) . '.');
        }
        $plan = ['mode' => $default->mode, 'changed' => [], 'leftAlone' => [], 'already' => []];
        foreach ($postbacks as $p) {
            $same = $p->mode === $default->mode && $p->requirement()->switchAhead() === $default->switchAhead();
            $override = $p->modeIsOwn && in_array($p->id, $overrideIds, true);
            $plan[$override ? 'changed' : ($same ? 'already' : ($p->modeIsOwn ? 'leftAlone' : 'changed'))][] = $p;
        }

        return $plan;
    }

    private function storeMode(int $userId, int $postbackId, PostbackAuthMode $mode, bool $own, ?int $tokenRequiredFrom, int $now): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . self::TABLE . '` SET auth_mode = ?, mode_is_own = ?, token_required_from = ?,'
            . ' switch_checked_at = NULL, updated_at = ? WHERE postback_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'siiiii', [$mode->value, $own ? 1 : 0, $tokenRequiredFrom, $now, $postbackId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** $postback after its switch was looked at, when it is due and has not been looked at in RECHECK_SECONDS. */
    private function switched(SavedPostback $postback, int $now): SavedPostback
    {
        if (!self::switchIsDue($postback, $now)) {
            return $postback;
        }
        try {
            $check = fn (): SavedPostback => $this->checkDueSwitch($postback, $now);

            return $this->conn->inTransaction() ? $this->conn->withSavepoint($check) : $this->conn->transaction($check);
        } catch (\Throwable $error) {
            if ($this->conn->rollbackFailed()
                || ($this->conn->inTransaction() && ($this->conn->isRollbackOnly() || Connection::isRetryableLockError($error)))) {
                throw $error;
            }
            error_log('Postback authentication: the switch to the token for saved postback ' . $postback->id
                . ' could not be checked; it stays at off for now: ' . $error->getMessage());

            return $postback;
        }
    }

    private static function switchIsDue(SavedPostback $p, int $now): bool
    {
        $from = $p->requirement()->switchAhead();

        return !$p->isDeleted() && $from !== null && $now >= $from
            && ($p->switchCheckedAt === null || $p->switchCheckedAt < $from || $now - $p->switchCheckedAt >= PostbackAuthStore::RECHECK_SECONDS);
    }

    private function checkDueSwitch(SavedPostback $seen, int $now): SavedPostback
    {
        $row = $this->row($seen->userId, $seen->id, true);
        $postback = $row === null ? $seen : self::of($row);
        if ($row === null || !self::switchIsDue($postback, $now)) {
            return $postback;
        }
        // The log has kept which postback a request named since before this one was made.
        $hold = PostbackSwitchEvidence::mustHold($this->conn, $postback->userId, $postback->id,
            $now - PostbackAuthStore::HOLD_WINDOW_DAYS * 86400, $now, $postback->createdAt);
        if ($hold) {
            $stmt = $this->conn->prepareWrite('UPDATE `' . self::TABLE . '` SET switch_checked_at = ? WHERE postback_id = ? AND user_id = ?');
            $this->conn->bind($stmt, 'iii', [$now, $postback->id, $postback->userId]);
        } else {
            $stmt = $this->conn->prepareWrite('UPDATE `' . self::TABLE . "` SET auth_mode = 'token', token_required_from = ?,"
                . ' switch_checked_at = ?, updated_at = ? WHERE postback_id = ? AND user_id = ?');
            $this->conn->bind($stmt, 'iiiii', [$now, $now, $now, $postback->id, $postback->userId]);
        }
        $this->conn->executeUpdate($stmt);
        $stored = $this->row($postback->userId, $postback->id, true);

        return $stored === null ? $postback : self::of($stored);
    }

    private static function generate(PostbackCredential $credential): string
    {
        return $credential === PostbackCredential::TOKEN ? PostbackToken::generate() : PostbackSigningSecret::generate();
    }

    /** @throws SavedPostbackProblem */
    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || preg_match('/\A\P{Cc}+\z/Du', $name) !== 1 || mb_strlen($name, 'UTF-8') > self::MAX_NAME) {
            throw new SavedPostbackProblem('name', 'A name of 1 to ' . self::MAX_NAME . ' characters, such as the network that will call this postback.');
        }

        return $name;
    }

    /** Asked with the account's row locked, so two creates cannot both take the name. */
    private function refuseTakenName(int $userId, string $name, ?int $except): void
    {
        $stmt = $this->conn->prepareWrite('SELECT postback_id FROM `' . self::TABLE . '` WHERE user_id = ? AND deleted_at IS NULL'
            . ' AND name = ? AND postback_id <> ? LIMIT 1 FOR UPDATE');
        $this->conn->bind($stmt, 'isi', [$userId, $name, $except ?? 0]);
        $taken = $this->conn->fetchOne($stmt);
        if ($taken !== null) {
            throw new SavedPostbackProblem('name', 'Saved postback ' . (int) $taken['postback_id'] . ' already has this name.');
        }
    }

    /** @return list<SavedPostback> the account's live ones, locked, as stored */
    private function lockedLive(int $userId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '`'
            . ' WHERE user_id = ? AND deleted_at IS NULL ORDER BY postback_id FOR UPDATE');
        $this->conn->bind($stmt, 'i', [$userId]);

        return array_map(self::of(...), $this->conn->fetchAll($stmt));
    }

    /** What this transaction left, read inside it: once it has committed nothing here can fail. */
    private function stored(int $userId, int $postbackId): SavedPostback
    {
        $row = $this->row($userId, $postbackId, true) ?? throw new \RuntimeException('Saved postback ' . $postbackId . ' is gone inside its own transaction');

        return self::of($row);
    }

    /** @return array<string, mixed>|null the account's live postback as stored */
    private function row(int $userId, int $postbackId, bool $forUpdate): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '`'
            . ' WHERE postback_id = ? AND user_id = ? AND deleted_at IS NULL ' . ($forUpdate ? 'FOR UPDATE' : 'LIMIT 1'));
        $this->conn->bind($stmt, 'ii', [$postbackId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @param array<string, mixed> $row */
    private static function of(array $row): SavedPostback
    {
        $id = (int) $row['postback_id'];
        $mode = PostbackAuthMode::tryFrom(StoredRow::text($row, 'auth_mode'));
        if ($mode === null) {
            // Not read as off (CLAUDE.md #11): an unreadable mode refuses.
            throw new \UnexpectedValueException('auth_mode of saved postback ' . $id . ' is not one of ' . implode(', ', PostbackAuthMode::values()));
        }

        return new SavedPostback(
            $id,
            StoredRow::text($row, 'public_id'),
            (int) $row['user_id'],
            StoredRow::text($row, 'name'),
            $mode,
            (int) $row['mode_is_own'] === 1,
            $mode === PostbackAuthMode::SIGNED ? null : StoredRow::nullableInt($row, 'token_required_from'),
            StoredRow::nullableInt($row, 'switch_checked_at'),
            (int) $row['created_at'],
            (int) $row['updated_at'],
            StoredRow::nullableInt($row, 'deleted_at'),
        );
    }
}
