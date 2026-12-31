<?php

declare(strict_types=1);

namespace Prosper202\License;

use Prosper202\Database\Connection;

/**
 * Whether this install's licence is a paid one (Pro, or a paid ClickServer
 * subscription), as the licence service last said: its boolean `paid`,
 * which ShellAccessCache::recordLicence() keeps in the durable record each
 * time a sign-in or the CLI gate asks. Read from the record only, never by
 * asking the service, so a page that shows to every visitor can ask it.
 *
 * Three answers: true (paid, said within GRACE_SECONDS), false (free or
 * refused, said within it), null (unknown: no key, nothing recorded yet, an
 * answer too old, or a read that failed). Only true unlocks a paid setting.
 *
 * A signed licence this install holds (InstallLicence) decides first; the
 * record then counts only where it is the newer word.
 */
final class PaidLicence
{
    /** The answer for the install's key, null when it cannot be read (logged). */
    public static function ofThisInstall(\mysqli $db, ?LicenceAnswerStore $answers = null): ?bool
    {
        $held = InstallLicence::of($db)->state();
        if ($held->isPro()) {
            return true;
        }
        // Licensed, and not for Pro: a partner's licence settles it, and a
        // free one until the service is heard to say paid after it was issued.
        $licensed = $held->admits() ? $held->entitlement : null;
        if ($licensed !== null && $licensed->class->isTenants()) {
            return false;
        }
        try {
            $key = self::installKey($db);
        } catch (\Throwable $e) {
            error_log('PaidLicence: the install\'s licence key could not be read: ' . $e->getMessage());
            return null;
        }

        $paid = self::ofKey(
            $answers ?? new MysqlLicenceAnswerStore($db),
            $key,
            null,
            $licensed?->issuedAt ?? $held->settledUntil()
        );

        return $licensed === null ? $paid : $paid === true;
    }

    /**
     * The last recorded answer for $key within the grace period, and given
     * after $after when that is set; null when there is none.
     */
    public static function ofKey(LicenceAnswerStore $answers, string $key, ?int $now = null, ?int $after = null): ?bool
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        try {
            $last = $answers->lastAnswer(hash('sha256', $key), ShellAccessCache::QUESTION_PAID);
        } catch (\Throwable $e) {
            error_log('PaidLicence: ' . $e->getMessage());
            return null;
        }
        if ($last === null) {
            return null;
        }
        [$yes, $at] = $last;
        $now ??= time();
        if ($after !== null && $at <= $after) {
            return null;
        }

        return $at <= $now && $now - $at <= ShellAccessCache::GRACE_SECONDS ? $yes : null;
    }

    /**
     * The install's ClickServer key: the account owner's, found as the web
     * sign-in finds it (AUTH::determineAccountOwnerId()) for user 1: the
     * lowest active, undeleted user on user 1's install_hash who holds a
     * key, or user 1's own key when it has no install_hash. '' when there is
     * none; a failed read throws.
     */
    public static function installKey(\mysqli $db): string
    {
        $conn = new Connection($db);
        $first = $conn->fetchOne($conn->prepareRead(
            'SELECT install_hash, p202_customer_api_key, user_active, user_deleted FROM 202_users WHERE user_id = 1 LIMIT 1'
        ));
        if ($first === null) {
            return '';
        }
        $hash = trim((string) ($first['install_hash'] ?? ''));
        if ($hash === '') {
            $usable = (int) $first['user_active'] === 1 && (int) $first['user_deleted'] !== 1;

            return $usable ? trim((string) ($first['p202_customer_api_key'] ?? '')) : '';
        }
        $stmt = $conn->prepareRead(
            "SELECT p202_customer_api_key FROM 202_users
              WHERE install_hash = ? AND user_deleted != 1 AND user_active = 1
              AND p202_customer_api_key IS NOT NULL AND p202_customer_api_key != ''
              ORDER BY user_id ASC LIMIT 1"
        );
        $conn->bind($stmt, 's', [$hash]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? '' : trim((string) ($row['p202_customer_api_key'] ?? ''));
    }
}
