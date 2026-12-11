<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The identity block every request to the service carries: the install's
 * customer API key and install hash, resolved exactly as the product
 * analytics resolves them (MessagingService::identityFor()), and the
 * Prosper202 version. Nothing about the person: no user id, email or name.
 */
final class BenchmarkIdentity
{
    private function __construct()
    {
    }

    /**
     * Null when no active user has this id. A failed read throws.
     *
     * @return array{api_key: string, install_hash: string, p202_version: string}|null
     */
    public static function forUser(\mysqli $db, int $userId, bool $allowInstallKey = true): ?array
    {
        require_once dirname(__DIR__) . '/Messaging/MessagingService.class.php';
        $identity = \MessagingService::identityFor($db, $userId, $allowInstallKey);
        if ($identity === null) {
            return null;
        }

        return self::block($identity['api_key'], $identity['install_hash']);
    }

    /**
     * Every identity a delete or a read may be sent under (a contribution
     * goes only under its account's own), in the order they are
     * tried while the service refuses the key (InstallRefusal::firstAccepted()):
     * the account's own while it is active, then one for each other distinct
     * licence key held by an active account of $installHash, by user id. An
     * account deleted or switched off since a delete was queued is no longer
     * an identity; its install still is. Empty when there is none. A failed
     * read throws.
     *
     * @return list<array{api_key: string, install_hash: string, p202_version: string}>
     */
    public static function inTurn(\mysqli $db, int $userId, string $installHash): array
    {
        $identities = [];
        $own = self::forUser($db, $userId);
        if ($own !== null && $own['api_key'] !== '') {
            $identities[] = $own;
        }
        if ($installHash === '') {
            return $identities;
        }
        $conn = new \Prosper202\Database\Connection($db);
        $stmt = $conn->prepareRead(
            "SELECT p202_customer_api_key FROM 202_users
              WHERE install_hash = ? AND user_deleted != 1 AND user_active = 1
                AND p202_customer_api_key IS NOT NULL AND p202_customer_api_key != ''
              ORDER BY user_id"
        );
        $conn->bind($stmt, 's', [$installHash]);
        $seen = array_fill_keys(array_column($identities, 'api_key'), true);
        foreach ($conn->fetchAll($stmt) as $row) {
            $key = trim((string) $row['p202_customer_api_key']);
            if ($key !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $identities[] = self::block($key, $installHash);
            }
        }

        return $identities;
    }

    /** @return array{api_key: string, install_hash: string, p202_version: string} */
    private static function block(string $apiKey, string $installHash): array
    {
        return [
            'api_key' => $apiKey,
            'install_hash' => $installHash,
            'p202_version' => defined('PROSPER202_VERSION') ? (string) PROSPER202_VERSION : '',
        ];
    }
}
