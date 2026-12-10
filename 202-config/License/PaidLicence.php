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
 */
final class PaidLicence
{
    /** The answer for the install's key, null when it cannot be read (logged). */
    public static function ofThisInstall(\mysqli $db, ?LicenceAnswerStore $answers = null): ?bool
    {
        try {
            $key = self::installKey($db);
        } catch (\Throwable $e) {
            error_log('PaidLicence: the install\'s licence key could not be read: ' . $e->getMessage());
            return null;
        }

        return self::ofKey($answers ?? new MysqlLicenceAnswerStore($db), $key);
    }

    /** The last recorded answer for $key within the grace period; null when there is none. */
    public static function ofKey(LicenceAnswerStore $answers, string $key, ?int $now = null): ?bool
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

        return $at <= $now && $now - $at <= ShellAccessCache::GRACE_SECONDS ? $yes : null;
    }

    /**
     * The install's ClickServer key: the account owner's, found as the web
     * sign-in finds it (AUTH::determineAccountOwnerId()) for user 1's
     * install: the lowest active, undeleted user on that install_hash who
     * holds a key. '' when nobody does; a failed read throws.
     */
    public static function installKey(\mysqli $db): string
    {
        $conn = new Connection($db);
        $stmt = $conn->prepareRead(
            "SELECT o.p202_customer_api_key FROM 202_users o
              INNER JOIN 202_users first_user ON first_user.user_id = 1 AND first_user.install_hash = o.install_hash
              WHERE first_user.install_hash != ''
              AND o.user_deleted != 1 AND o.user_active = 1
              AND o.p202_customer_api_key IS NOT NULL AND o.p202_customer_api_key != ''
              ORDER BY o.user_id ASC LIMIT 1"
        );
        $row = $conn->fetchOne($stmt);

        return $row === null ? '' : trim((string) ($row['p202_customer_api_key'] ?? ''));
    }
}
