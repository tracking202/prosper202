<?php

declare(strict_types=1);

namespace Prosper202\Security;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Secrets anyone can guess: the words a sample file or a guide shows, and a
 * key that repeats itself. The installer refuses them; an install that
 * already runs on one is told (upgrade page, Account › Settings), and never
 * stopped.
 */
final class PlaceholderSecret
{
    /** 202-config-sample.php's values and the usual words, letters and digits only. */
    private const WORDS = [
        'putyourdbnamehere', 'usernamehere', 'yourpasswordhere', 'yourpassword', 'password', 'changeme',
        'changethis', 'replaceme', 'placeholder', 'secret', 'yoursecret', 'yoursecrethere', 'yourkeyhere', 'example',
        'examplepassword', 'mysecretpassword', 'todo',
    ];

    public static function isPassword(#[\SensitiveParameter] string $password): bool
    {
        return in_array((string) preg_replace('/[^a-z0-9]/', '', strtolower($password)), self::WORDS, true);
    }

    /** A hex key made of one shorter piece repeated (all zeros, "00112233…" twice), or counting up. */
    public static function isKey(#[\SensitiveParameter] string $hex): bool
    {
        $hex = strtolower(trim($hex));
        if ($hex === '') {
            return true;
        }
        for ($unit = 1; $unit * 2 <= strlen($hex); $unit++) {
            if (strlen($hex) % $unit === 0 && $hex === str_repeat(substr($hex, 0, $unit), intdiv(strlen($hex), $unit))) {
                return true;
            }
        }

        return strlen($hex) >= 32 && str_starts_with(bin2hex(implode('', array_map('chr', range(0, 255)))), $hex);
    }

    /** What the installer refuses in this server's configuration, or null. */
    public static function installRefusal(#[\SensitiveParameter] string $databasePassword): ?string
    {
        if (self::isPassword($databasePassword)) {
            return 'The database password in 202-config.php is a sample value anyone can guess. Give the database user a'
                . ' password of its own, put it in 202-config.php, then submit again.';
        }

        return self::environmentKey();
    }

    /**
     * What an install already running should change, in sentences. Never a value.
     *
     * @return list<string>
     */
    public static function warnings(Connection $conn, #[\SensitiveParameter] string $databasePassword): array
    {
        $warnings = [];
        if (self::isPassword($databasePassword)) {
            $warnings[] = 'The database password is a sample value anyone can guess. Change it in MySQL and in 202-config.php together.';
        }
        $key = self::environmentKey();
        if ($key !== null) {
            $warnings[] = $key;
        }
        $names = [];
        foreach ($conn->fetchAll($conn->prepareWrite('SELECT secret_name, secret_value FROM `' . TableRegistry::DEPLOYMENT_SECRETS . '`')) as $row) {
            // Values that are not keys (an id, an epoch) are not read as one.
            if (preg_match('/^[0-9a-f]{64}$/D', (string) $row['secret_value']) === 1 && self::isKey((string) $row['secret_value'])) {
                $names[] = (string) $row['secret_name'];
            }
        }
        if ($names !== []) {
            $warnings[] = 'These keys in 202_deployment_secrets are not random: ' . implode(', ', $names) . '. What they protect'
                . ' has to be entered again after a new key, so they were left alone; ask support how to replace them.';
        }
        $accounts = [];
        foreach ($conn->fetchAll($conn->prepareWrite('SELECT user_id, link_key FROM 202_identity_keys')) as $row) {
            if (self::isKey((string) $row['link_key'])) {
                $accounts[] = (int) $row['user_id'];
            }
        }
        if ($accounts !== []) {
            $warnings[] = 'The customer-id signing key of account ' . implode(', ', $accounts) . ' is not random, so anyone can sign a'
                . ' customer id. Replace it (p202 user identity-key rotate <id>), and the copy on the site that signs with it.';
        }

        return $warnings;
    }

    private static function environmentKey(): ?string
    {
        $file = getenv(SecretsKeyring::ENV_FILE);
        if ($file === false && defined(SecretsKeyring::ENV_FILE)) {
            $file = constant(SecretsKeyring::ENV_FILE);
        }
        $key = getenv(SecretsKeyring::ENV_KEY);
        $from = SecretsKeyring::ENV_KEY;
        if ($key === false && is_string($file) && is_file($file) && is_readable($file)) {
            $key = file_get_contents($file, false, null, 0, 4096);
            $from = SecretsKeyring::ENV_FILE;
        }
        // One that is set and is no key at all is SecretsKeyring's to refuse.
        if (!is_string($key) || trim($key) === '' || !self::isKey($key)) {
            return null;
        }

        return $from . ' is a sample key, not a random one. Make one with `openssl rand -hex 32`; secrets already saved'
            . ' have to be entered again after it changes.';
    }
}
