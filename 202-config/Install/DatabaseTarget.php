<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** The database settings 202-config.php holds, checked for the terminal and Docker entry points. */
final readonly class DatabaseTarget
{
    public function __construct(
        public string $host,
        public string $name,
        public string $user,
        #[\SensitiveParameter] public string $pass,
        public string $readHost = '',
        public string $cacheHost = 'localhost'
    ) {
    }

    /**
     * The same settings, each refused unless it is plainly what it says: they
     * go into SQL that has no placeholders (CREATE USER, GRANT) and into a
     * PHP file.
     */
    public function checked(): self
    {
        $hosts = [
            'database host' => $this->host,
            'reporting host' => $this->readHost,
            'cache host' => $this->cacheHost,
        ];
        foreach ($hosts as $what => $host) {
            if ($host === '' && $what !== 'database host') {
                continue;
            }
            if (
                preg_match(
                    '/\A[A-Za-z0-9](?:[A-Za-z0-9._-]{0,251}[A-Za-z0-9])?(?::[1-9][0-9]{0,4})?\z/',
                    $host
                ) !== 1
            ) {
                throw new InstallProblem(
                    'config',
                    "The {$what} is not a host name or address, with an optional :port."
                );
            }
        }
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $this->name) !== 1) {
            throw new InstallProblem(
                'config',
                'The database name may hold only letters, digits, _ and -, at most 64 of them.'
            );
        }
        if (preg_match('/\A[A-Za-z0-9_.-]{1,32}\z/', $this->user) !== 1) {
            throw new InstallProblem(
                'config',
                'The database user may hold only letters, digits, _, . and -, at most 32 of them.'
            );
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $this->pass) === 1) {
            throw new InstallProblem('config', 'The database password holds a control character.');
        }

        return $this;
    }

    /** Only by a name that can mean no other machine: what any other resolves to is its owner's to change. */
    public function isOnThisServer(): bool
    {
        return preg_match('/\A(?:(?:localhost|127(?:\.[0-9]{1,3}){3}|\[::1\])(?::[0-9]{1,5})?|::1)\z/i', $this->host) === 1;
    }

    /** @param array<string, string> $values as p202_setup_config_values() reads them */
    public static function fromConfig(array $values): ?self
    {
        if (!isset($values['dbhost'], $values['dbname'], $values['dbuser'])) {
            return null;
        }

        return new self(
            $values['dbhost'],
            $values['dbname'],
            $values['dbuser'],
            $values['dbpass'] ?? '',
            $values['dbhostro'] ?? '',
            $values['mchost'] ?? 'localhost'
        );
    }

    /** @return array<string, string> as p202_setup_config_render() takes them */
    public function toConfig(): array
    {
        return [
            'dbhost' => $this->host,
            'dbname' => $this->name,
            'dbuser' => $this->user,
            'dbpass' => $this->pass,
            'dbhostro' => $this->readHost === '' ? $this->host : $this->readHost,
            'mchost' => $this->cacheHost,
        ];
    }

    /**
     * A new password that passes the servers' password policies: 192 random
     * bits, with a character of each class they ask for.
     */
    public static function newPassword(): string
    {
        return strtr(base64_encode(random_bytes(24)), '+/', '-_') . 'aA1_';
    }
}
