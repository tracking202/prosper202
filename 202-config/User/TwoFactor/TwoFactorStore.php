<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\Security\UnreadableSecret;
use Prosper202\User\RememberMeKeys;
use Prosper202\User\SessionGeneration;

/**
 * Each user's two-factor sign-in: whether it is on, the checks of the codes
 * they type, and the changes to it. The authenticator secret is sealed in
 * IntegrationSecretStore, and recovery codes are stored hashed.
 *
 * Whoever knows the password can guess codes, so wrong ones in a row lock
 * the authenticator for longer each time, beside the sign-in throttle.
 * Recovery codes are too long to guess and are never locked, so this lock
 * keeps out nobody who has theirs.
 *
 * Reads are on the primary. A failed read throws: it is never "not set up".
 * Locks are taken in one order: the install's policy, the user, their
 * two-factor row, then the rest. The row is added and removed only with the
 * user locked, so whether it is there is read without a lock: one asked of a
 * row that is not there holds the gap other users' rows go in, and users
 * who turn it on at the same moment then deadlock.
 */
final readonly class TwoFactorStore
{
    public const string SECRET = 'two_factor_secret';
    public const int WRONG_CODES_BEFORE_LOCK = 5;
    private const int FIRST_LOCK_SECONDS = 900;
    private const int LONGEST_LOCK_SECONDS = 86400;

    private const string USERS = TableRegistry::USER_TWO_FACTOR;
    private const string CODES = TableRegistry::USER_RECOVERY_CODES;

    public function __construct(private Connection $conn, private ?IntegrationSecretStore $secrets = null)
    {
    }

    /**
     * What the user's sign-in needs after the password. A database the
     * 1.9.84 upgrade has not reached holds no two-factor sign-in.
     */
    public static function secondStep(Connection $conn, int $userId): SecondStep
    {
        try {
            $stmt = $conn->prepareWrite(
                'SELECT (SELECT COUNT(*) FROM 202_user_two_factor WHERE user_id = ?) AS enabled,'
                . ' (SELECT required FROM 202_two_factor_policy WHERE policy_id = 1) AS required'
            );
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return SecondStep::None;
            }
            throw $e;
        }
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('Whether user ' . $userId . ' signs in with two-factor was not read');
        }

        return match (true) {
            (int) $row['enabled'] === 1 => SecondStep::Code,
            (int) ($row['required'] ?? 0) === 1 => SecondStep::SetUp,
            default => SecondStep::None,
        };
    }

    /** The user's two-factor sign-in, or null when it is off. */
    public function status(int $userId, int $now): ?TwoFactorStatus
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT t.enabled_at, t.locked_until,'
            . ' (SELECT COUNT(*) FROM 202_user_recovery_codes c WHERE c.user_id = t.user_id AND c.used_at IS NULL) AS codes_left'
            . ' FROM `' . self::USERS . '` t WHERE t.user_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $lockedUntil = $row['locked_until'] === null ? 0 : (int) $row['locked_until'];

        return new TwoFactorStatus(
            (int) $row['enabled_at'],
            (int) $row['codes_left'],
            $lockedUntil > $now ? $lockedUntil : null
        );
    }

    /** @return array<int, true> the ids of the users it is on for, as keys; none before the 1.9.84 upgrade */
    public static function usersWithIt(Connection $conn): array
    {
        try {
            $stmt = $conn->prepareWrite('SELECT user_id FROM `' . self::USERS . '`');
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return [];
            }
            throw $e;
        }

        return array_fill_keys(array_map(intval(...), array_column($conn->fetchAll($stmt), 'user_id')), true);
    }

    /**
     * Turn it on with the secret the person's app holds, shown by the code
     * the app gives for it, and end every other sign-in of the user: those
     * began with the password alone. With $replace the app of a user who has
     * it on is replaced; the caller has checked a code of the old one.
     *
     * @return array{codes: list<string>, generation: int} the new recovery
     *   codes, held nowhere else, and the session generation the browser
     *   that asked keeps (AUTH::keepSessionAfterPasswordChange())
     * @throws TwoFactorRefused when nothing was changed because of what was asked
     */
    public function enable(
        int $userId,
        #[\SensitiveParameter] string $secret,
        #[\SensitiveParameter] string $code,
        bool $replace,
        int $actorId,
        int $now
    ): array {
        $code = self::digits($code) ?? throw new TwoFactorRefused('Enter the 6 digits your app shows.');
        $step = Totp::matchingStep($secret, $code, $now)
            ?? throw new TwoFactorRefused('That code is not right. Check that the app has this key, then enter the code it shows now.');

        return $this->conn->transaction(function () use ($userId, $secret, $step, $replace, $actorId, $now): array {
            $generation = SessionGeneration::bump($this->conn, $userId);
            $on = $this->status($userId, $now) !== null;
            if ($on !== $replace) {
                throw new TwoFactorRefused($on
                    ? 'Two-factor sign-in is already on for this account.'
                    : 'Two-factor sign-in was turned off in the meantime. Turn it on again.');
            }
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO `' . self::USERS . '` (user_id, enabled_at, last_step) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE enabled_at = VALUES(enabled_at), last_step = VALUES(last_step),'
                . ' failed_codes = 0, locked_until = NULL'
            );
            $this->conn->bind($stmt, 'iii', [$userId, $now, $step]);
            $this->conn->executeUpdate($stmt);
            $this->secrets()->put($userId, self::SECRET, $secret, 0, $actorId, 'page', $now);
            $codes = $this->replaceCodes($userId, $now);
            RememberMeKeys::revokeAll($this->conn, $userId);

            return ['codes' => $codes, 'generation' => $generation];
        });
    }

    /**
     * Check a typed code, once: two requests with one code are answered one
     * after the other, and only the first is let in.
     */
    public function check(int $userId, #[\SensitiveParameter] string $typed, int $now): CodeVerdict
    {
        $digits = self::digits($typed);
        $recovery = $digits === null ? RecoveryCodes::read($typed) : null;
        if ($digits === null && $recovery === null) {
            return CodeVerdict::NotACode;
        }

        return $this->conn->transaction(function () use ($userId, $digits, $recovery, $now): CodeVerdict {
            $row = $this->lockedRow($userId);
            if ($row === null) {
                return CodeVerdict::NotSetUp;
            }

            return $digits !== null
                ? $this->checkDigits($userId, $row, $digits, $now)
                : $this->useRecoveryCode($userId, (string) $recovery, $now);
        });
    }

    /**
     * New recovery codes in place of every old one. The caller has checked a code.
     *
     * @return list<string>
     * @throws TwoFactorRefused when it is off
     */
    public function newRecoveryCodes(int $userId, int $now): array
    {
        return $this->conn->transaction(function () use ($userId, $now): array {
            $this->lockUser($userId);
            if ($this->status($userId, $now) === null) {
                throw new TwoFactorRefused(CodeVerdict::NotSetUp->sentence());
            }

            return $this->replaceCodes($userId, $now);
        });
    }

    /**
     * Turn it off for the user who asked, whose password and code the caller
     * has checked. Refused while the install requires it.
     *
     * @throws TwoFactorRefused
     */
    public function turnOffOwn(int $userId, int $now): void
    {
        $this->conn->transaction(function () use ($userId, $now): void {
            if ((new TwoFactorPolicy($this->conn))->lockedRequired()) {
                throw new TwoFactorRefused('This install requires two-factor sign-in, so it stays on.');
            }
            $this->lockUser($userId);
            $this->remove($userId, $userId, $now);
        });
    }

    /**
     * Turn it off for a user who lost their phone and their recovery codes,
     * and end every sign-in of theirs: whether it was theirs is not known.
     * Answers whether it was on.
     */
    public function turnOffFor(int $userId, int $adminId, int $now): bool
    {
        return $this->conn->transaction(function () use ($userId, $adminId, $now): bool {
            SessionGeneration::bump($this->conn, $userId);
            $removed = $this->remove($userId, $adminId, $now);
            RememberMeKeys::revokeAll($this->conn, $userId);

            return $removed;
        });
    }

    private function remove(int $userId, int $actorId, int $now): bool
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM `' . self::USERS . '` WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);
        $removed = $this->conn->executeUpdate($stmt) === 1;
        $this->secrets()->clear($userId, self::SECRET, $actorId, 'page', $now);
        $this->deleteCodes($userId);

        return $removed;
    }

    /** @param array<string, mixed> $row */
    private function checkDigits(int $userId, array $row, #[\SensitiveParameter] string $digits, int $now): CodeVerdict
    {
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            return CodeVerdict::Locked;
        }
        try {
            $secret = $this->secrets()->open($userId, self::SECRET, $now);
        } catch (UnreadableSecret $e) {
            error_log('Two-factor sign-in of user ' . $userId . ': ' . $e->getMessage());

            return CodeVerdict::Unreadable;
        }
        if ($secret === null) {
            error_log('Two-factor sign-in of user ' . $userId . ' is on and has no stored secret');

            return CodeVerdict::Unreadable;
        }
        $step = Totp::matchingStep($secret->current, $digits, $now);
        if ($step !== null && $step <= (int) $row['last_step']) {
            return CodeVerdict::AlreadyUsed;
        }
        if ($step === null) {
            $failed = (int) $row['failed_codes'] + 1;
            $this->move($userId, (int) $row['last_step'], $failed, self::lockedUntil($failed, $now));

            return CodeVerdict::Wrong;
        }
        $this->move($userId, $step, 0, null);

        return CodeVerdict::Accepted;
    }

    private function useRecoveryCode(int $userId, #[\SensitiveParameter] string $code, int $now): CodeVerdict
    {
        $hash = RecoveryCodes::hash($userId, $code);
        $stmt = $this->conn->prepareWrite(
            'UPDATE `' . self::CODES . '` SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL'
        );
        $this->conn->bind($stmt, 'iis', [$now, $userId, $hash]);
        if ($this->conn->executeUpdate($stmt) === 1) {
            return CodeVerdict::RecoveryCodeAccepted;
        }
        $stmt = $this->conn->prepareWrite('SELECT 1 AS used FROM `' . self::CODES . '` WHERE user_id = ? AND code_hash = ?');
        $this->conn->bind($stmt, 'is', [$userId, $hash]);

        return $this->conn->fetchOne($stmt) === null ? CodeVerdict::Wrong : CodeVerdict::AlreadyUsed;
    }

    private function move(int $userId, int $lastStep, int $failed, ?int $lockedUntil): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE `' . self::USERS . '` SET last_step = ?, failed_codes = ?, locked_until = ? WHERE user_id = ?'
        );
        $this->conn->bind($stmt, 'iiii', [$lastStep, $failed, $lockedUntil, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** How long $failed wrong codes in a row lock the authenticator: 15 minutes at the fifth, doubling to a day. */
    private static function lockedUntil(int $failed, int $now): ?int
    {
        $over = $failed - self::WRONG_CODES_BEFORE_LOCK;

        return $over < 0 ? null : $now + min(self::LONGEST_LOCK_SECONDS, self::FIRST_LOCK_SECONDS * 2 ** min($over, 10));
    }

    private function lockUser(int $userId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_users WHERE user_id = ? FOR UPDATE');
        $this->conn->bind($stmt, 'i', [$userId]);
        if ($this->conn->fetchOne($stmt) === null) {
            throw new \RuntimeException('User ' . $userId . ' was not found');
        }
    }

    /** @return array<string, mixed>|null the user's row, held until the transaction ends */
    private function lockedRow(int $userId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT last_step, failed_codes, locked_until FROM `' . self::USERS . '` WHERE user_id = ? FOR UPDATE'
        );
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return list<string> */
    private function replaceCodes(int $userId, int $now): array
    {
        $this->deleteCodes($userId);
        $codes = RecoveryCodes::mint();
        foreach ($codes as $code) {
            $read = RecoveryCodes::read($code) ?? throw new \LogicException('A minted recovery code does not read back');
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO `' . self::CODES . '` (user_id, code_hash, created_at) VALUES (?, ?, ?)'
            );
            $this->conn->bind($stmt, 'isi', [$userId, RecoveryCodes::hash($userId, $read), $now]);
            $this->conn->executeUpdate($stmt);
        }

        return $codes;
    }

    private function deleteCodes(int $userId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT code_hash FROM `' . self::CODES . '` WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);
        // Each by its whole key: by the user alone, the gap up to the next user's codes is locked too.
        foreach ($this->conn->fetchAll($stmt) as $code) {
            $stmt = $this->conn->prepareWrite('DELETE FROM `' . self::CODES . '` WHERE user_id = ? AND code_hash = ?');
            $this->conn->bind($stmt, 'is', [$userId, $code['code_hash']]);
            $this->conn->executeUpdate($stmt);
        }
    }

    private function secrets(): IntegrationSecretStore
    {
        return $this->secrets ?? new IntegrationSecretStore($this->conn);
    }

    /** Six digits, however they were spaced, or null. */
    private static function digits(#[\SensitiveParameter] string $typed): ?string
    {
        $code = (string) preg_replace('/[\s-]+/', '', $typed);

        return preg_match('/\A[0-9]{' . Totp::DIGITS . '}\z/', $code) === 1 ? $code : null;
    }
}
