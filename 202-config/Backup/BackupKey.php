<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * The key backups are encrypted with. It is never kept in the database: a
 * backup is what brings the database back. In order:
 *
 * 1. the environment variable P202_BACKUP_KEY: 64 hexadecimal characters;
 * 2. P202_BACKUP_KEY_FILE, an environment variable or a constant in
 *    202-config.php: the absolute path of a file holding the key;
 * 3. 202-config-backup-key.php beside 202-config.php, made on first use.
 *
 * A key that is set and cannot be used is refused, never replaced by the next
 * one (CLAUDE.md #11). Without the key no backup opens, so the operator keeps
 * a copy of it away from the server (documentation/features/backups.md).
 */
final class BackupKey
{
    public const ENV_KEY = 'P202_BACKUP_KEY';
    public const ENV_FILE = 'P202_BACKUP_KEY_FILE';
    public const FILE = '202-config-backup-key.php';

    private const MAX_FILE_BYTES = 4096;

    private function __construct(
        #[\SensitiveParameter] private readonly string $key,
        /** Where the key was read from, as a person finds it: a variable's name or a path. */
        public readonly string $source,
    ) {
    }

    /** @return array<string, mixed> what a dump of this object shows */
    public function __debugInfo(): array
    {
        return ['id' => $this->id(), 'source' => $this->source];
    }

    /** Names the key without revealing it: each backup records the id of the key that opens it. */
    public function id(): string
    {
        return substr(hash_hmac('sha256', 'p202-backup-key-id-v1', $this->key), 0, 16);
    }

    public function streamKey(): string
    {
        return hash_hkdf('sha256', $this->key, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 'p202-backup-v1');
    }

    /**
     * The configured key, or null when there is none yet.
     *
     * @throws BackupFailed when one is set and cannot be used
     */
    public static function find(?string $installDir = null): ?self
    {
        $given = [];
        $env = getenv(self::ENV_KEY);
        if ($env !== false && trim($env) !== '') {
            $given[self::ENV_KEY] = null;
        }
        $envFile = getenv(self::ENV_FILE);
        if ($envFile !== false && trim($envFile) !== '') {
            $given[self::ENV_FILE] = trim($envFile);
        }
        if (defined(self::ENV_FILE) && trim((string) constant(self::ENV_FILE)) !== '') {
            $given[self::ENV_FILE . ' in 202-config.php'] = trim((string) constant(self::ENV_FILE));
        }
        if (count($given) > 1) {
            throw new BackupFailed('The backup key is set in more than one place (' . implode(', ', array_keys($given))
                . '). Keep one of them.');
        }
        if (array_key_exists(self::ENV_KEY, $given)) {
            return self::parse((string) $env, self::ENV_KEY);
        }
        foreach ($given as $setting => $path) {
            if (!str_starts_with((string) $path, '/')) {
                throw new BackupFailed($setting . ' has to be the absolute path of the key file.');
            }

            return self::fromFile((string) $path);
        }
        $file = self::defaultFile($installDir);

        return file_exists($file) ? self::fromFile($file) : null;
    }

    /**
     * The configured key; one is made in the default file when there is none.
     *
     * @throws BackupFailed
     */
    public static function ensure(bool $filesAreKept, ?string $installDir = null): self
    {
        $key = self::find($installDir);
        if ($key !== null) {
            return $key;
        }
        if (!$filesAreKept) {
            throw new BackupFailed('There is no backup key. A file made in this container is gone after the next'
                . ' deploy, so none was made: set ' . self::ENV_KEY . ' to 64 hexadecimal characters'
                . ' (openssl rand -hex 32) in the deployment\'s environment, and keep a copy of it somewhere else.');
        }
        $file = self::defaultFile($installDir);
        $new = bin2hex(random_bytes(32));
        // Made complete under another name, then linked: link() refuses a
        // name that is taken, so two first runs keep one key.
        $made = $file . '.' . bin2hex(random_bytes(6)) . '.php';
        $text = "<?php\n\n// The key of this install's backups. Without it no backup opens: keep a copy of this file\n"
            . "// away from this server, and never in the same place as the backups.\n// Key id: "
            . (new self($new, $file))->id() . "\nreturn '" . $new . "';\n";
        try {
            $handle = @fopen($made, 'x');
            $written = $handle !== false && chmod($made, 0600) && fwrite($handle, $text) === strlen($text)
                && fflush($handle) && fsync($handle);
            if ($handle !== false) {
                $written = fclose($handle) && $written;
            }
            if (!$written) {
                throw new BackupFailed('No backup key could be made in ' . dirname($file) . ': the user PHP runs as ('
                    . self::processUser() . ') cannot write there. Make the key yourself (openssl rand -hex 32), put it'
                    . ' in a file that user can read, and set ' . self::ENV_FILE . ' to its path.');
            }
            // A command run as root leaves the key to the web server's user, who makes backups too.
            $config = dirname($file) . '/202-config.php';
            if (function_exists('posix_geteuid') && posix_geteuid() === 0 && is_file($config)) {
                $owner = fileowner($config);
                if ($owner !== false && !@chown($made, $owner)) {
                    throw new BackupFailed('The backup key could not be given to the owner of 202-config.php.');
                }
            }
            if (!@link($made, $file) && !file_exists($file) && !@rename($made, $file)) {
                throw new BackupFailed('The backup key could not be put in place at ' . $file . '.');
            }
        } finally {
            if (is_file($made)) {
                unlink($made);
            }
        }

        return self::fromFile($file);
    }

    /** @throws BackupFailed */
    public static function fromFile(string $path): self
    {
        $size = is_file($path) ? @filesize($path) : false;
        if ($size === false) {
            throw new BackupFailed('The backup key file ' . $path . ' is not there, or cannot be seen by '
                . self::processUser() . '.');
        }
        $text = $size > self::MAX_FILE_BYTES ? '' : @file_get_contents($path);
        if ($text === false) {
            throw new BackupFailed('The backup key file ' . $path . ' cannot be read by the user PHP runs as ('
                . self::processUser() . '). Give that user the file: backups are made by the web server and by the'
                . ' cron job.');
        }

        return self::parse($text, $path);
    }

    public static function defaultFile(?string $installDir = null): string
    {
        return ($installDir ?? dirname(__DIR__, 2)) . '/' . self::FILE;
    }

    /** The one run of 64 hexadecimal characters in $text: a bare key, or the file ensure() writes. */
    private static function parse(#[\SensitiveParameter] string $text, string $source): self
    {
        if (preg_match_all('/(?<![0-9A-Za-z])[0-9a-fA-F]{64}(?![0-9A-Za-z])/', $text, $found) !== 1) {
            throw new BackupFailed('The backup key in ' . $source . ' does not read as one key of 64 hexadecimal'
                . ' characters. Put the original back: backups made with it open with no other.');
        }

        return new self(hex2bin(strtolower($found[0][0])) ?: '', $source);
    }

    private static function processUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $user = posix_getpwuid(posix_geteuid());
            if ($user !== false) {
                return $user['name'];
            }
        }

        return 'the web server\'s user';
    }
}
