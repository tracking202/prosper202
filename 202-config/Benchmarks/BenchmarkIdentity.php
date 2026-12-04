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
    public static function forUser(\mysqli $db, int $userId): ?array
    {
        require_once dirname(__DIR__) . '/Messaging/MessagingService.class.php';
        $identity = \MessagingService::identityFor($db, $userId);
        if ($identity === null) {
            return null;
        }

        return self::block($identity['api_key'], $identity['install_hash']);
    }

    /**
     * The install's identity when no active account is the one a request is
     * for: a delete queued for an account since deleted or switched off.
     * The key is the install's, read as the product analytics reads it
     * (MessagingService::installApiKey()). Null when the hash is empty or no
     * active account of the install holds a key. A failed read throws.
     *
     * @return array{api_key: string, install_hash: string, p202_version: string}|null
     */
    public static function forInstall(\mysqli $db, string $installHash): ?array
    {
        if ($installHash === '') {
            return null;
        }
        require_once dirname(__DIR__) . '/Messaging/MessagingService.class.php';
        $apiKey = \MessagingService::installApiKey(new \Prosper202\Database\Connection($db), $installHash);
        if ($apiKey === '') {
            return null;
        }

        return self::block($apiKey, $installHash);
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
