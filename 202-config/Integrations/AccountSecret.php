<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Security\IntegrationSecretStore;
use RuntimeException;

/** One account's secret for one integration, wherever it is kept. */
final class AccountSecret
{
    private readonly IntegrationSecretStore $store;

    public function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        private readonly Secret $secret,
    ) {
        $this->store = new IntegrationSecretStore($conn);
    }

    /**
     * The stored value, or null for none.
     *
     * @param array<string, mixed> $prefs the account's 202_users_pref row
     * @throws \Prosper202\Security\UnreadableSecret when it is stored sealed and cannot be opened
     */
    public function open(array $prefs): ?string
    {
        if ($this->secret->isSealed()) {
            return $this->store->open($this->userId, $this->secret->name, time())?->current;
        }
        $value = $prefs[$this->secret->name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Whether a secret the integration works with is stored; for a sealed
     * one, the one it replaced counts for as long as it is kept.
     *
     * @param array<string, mixed> $prefs
     * @throws \Prosper202\Security\UnreadableSecret when it is stored sealed and cannot be opened
     */
    public function usable(array $prefs): bool
    {
        if (!$this->secret->isSealed()) {
            return $this->secret->usable($this->open($prefs));
        }
        foreach ($this->store->open($this->userId, $this->secret->name, time())?->accepted() ?? [] as $value) {
            if ($this->secret->usable($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a form that saves it shows (ShownSettings): a sealed one by its
     * version, read without opening it.
     *
     * @param array<string, mixed> $prefs
     * @return array<string, mixed>
     */
    public function shown(array $prefs): array
    {
        return $this->secret->isSealed()
            ? ['version' => $this->store->version($this->userId, $this->secret->name)]
            : [$this->secret->name => $prefs[$this->secret->name] ?? null];
    }

    /**
     * Stores a changed value, as Secret::parse() answered it ('' removes it),
     * and resets the integration's verified flag with it.
     *
     * @param string $via where it was changed ('page' or 'api')
     */
    public function save(#[\SensitiveParameter] string $value, ?int $actorUserId, string $via): void
    {
        if ($this->secret->isSealed()) {
            if ($value === '') {
                $this->store->clear($this->userId, $this->secret->name, $actorUserId, $via, time());
            } else {
                $this->store->put($this->userId, $this->secret->name, $value, 0, $actorUserId, $via, time());
            }

            return;
        }
        $columns = [$this->secret->name => $value];
        if ($this->secret->verifiedColumn !== null) {
            $columns[$this->secret->verifiedColumn] = '0';
        }
        self::writeColumns($this->conn, $this->userId, $columns);
    }

    /**
     * Writes columns of the account's preferences. A failure names the
     * columns and the errno alone: MySQL's own words can quote the value.
     *
     * @param array<string, string> $columns column => value
     */
    public static function writeColumns(Connection $conn, int $userId, #[\SensitiveParameter] array $columns): void
    {
        $sets = implode(', ', array_map(static fn (string $column): string => "`$column` = ?", array_keys($columns)));
        try {
            $stmt = $conn->prepareWrite('UPDATE `202_users_pref` SET ' . $sets . ' WHERE `user_id` = ?');
            $conn->bind($stmt, str_repeat('s', count($columns)) . 'i', [...array_values($columns), $userId]);
            $conn->executeUpdate($stmt);
        } catch (RuntimeException $e) {
            $errno = preg_match('/ \[errno (\d+)\]\z/', $e->getMessage(), $tag) === 1 ? (int) $tag[1] : (int) $e->getCode();
            throw new QueryException(
                'Could not save ' . implode(', ', array_keys($columns)) . ($errno > 0 ? ' [errno ' . $errno . ']' : ''),
                $errno
            );
        }
    }
}
