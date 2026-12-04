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

        return [
            'api_key' => $identity['api_key'],
            'install_hash' => $identity['install_hash'],
            'p202_version' => defined('PROSPER202_VERSION') ? (string) PROSPER202_VERSION : '',
        ];
    }
}
