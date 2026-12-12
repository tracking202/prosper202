<?php

declare(strict_types=1);

namespace Prosper202\User;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\License\PaidLicence;

/**
 * The sign-in page's ad (202-login.php's 288x200 slot), which an admin of a
 * paid install may hide for everyone on Account › Settings. The setting is
 * the install's (202_sign_in_page, one row), since the page has no signed-in
 * user whose preference could decide; a free install always shows the ad.
 * Until 1.9.81 Personal Settings offered "Hide Ads On Login Screen" per
 * user, which nothing read.
 */
final class SignInPageAd
{
    private const ROW = 1;

    /** Where an admin changes it, as the refusals of the old per-user choice name it. */
    public const WHERE = 'Account › Settings › Sign-in page ad';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Whether the page shows its ad: always, unless the setting is on and
     * the licence is known to be paid. Asks the licence record only when
     * the setting is on, and never the licence service. Anything that cannot
     * be read (a pending upgrade without the table, a failed read) shows the
     * ad and is logged: the page itself must render.
     */
    public static function shows(\mysqli $db): bool
    {
        try {
            if (!(new self(new Connection($db)))->hidden()) {
                return true;
            }
        } catch (\Throwable $e) {
            error_log('SignInPageAd: the setting could not be read, so the ad shows: ' . $e->getMessage());
            return true;
        }

        return PaidLicence::ofThisInstall($db) !== true;
    }

    /**
     * Whether an admin turned the ad off. A database whose upgrade has not
     * made the table yet holds no setting: false. Any other failure throws.
     */
    public function hidden(): bool
    {
        try {
            $stmt = $this->conn->prepareRead(
                'SELECT hide_ad FROM ' . TableRegistry::SIGN_IN_PAGE . ' WHERE page_id = ? LIMIT 1'
            );
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return false;
            }
            throw $e;
        }
        $this->conn->bind($stmt, 'i', [self::ROW]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null && (int) $row['hide_ad'] === 1;
    }

    /** Turn the ad off ($hide) or back on, for the whole install. */
    public function save(bool $hide, int $by, int $at): void
    {
        $flag = $hide ? 1 : 0;
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::SIGN_IN_PAGE . ' (page_id, hide_ad, updated_at, updated_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE hide_ad = ?, updated_at = ?, updated_by = ?'
        );
        $this->conn->bind($stmt, 'iiiiiii', [self::ROW, $flag, $at, $by, $flag, $at, $by]);
        $this->conn->executeUpdate($stmt);
    }
}
