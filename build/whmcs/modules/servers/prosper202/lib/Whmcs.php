<?php

namespace Prosper202\Whmcs;

/** Everything this module asks of WHMCS itself. */
final class Whmcs
{
    public static function db(): \PDO
    {
        return \WHMCS\Database\Capsule::connection()->getPdo();
    }

    /** @return array<string, mixed>|null */
    public static function row(string $sql, array $values): ?array
    {
        return self::rows($sql, $values)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(string $sql, array $values): array
    {
        return self::run($sql, $values)->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @throws \RuntimeException also where PDO only answers false */
    public static function run(string $sql, array $values): \PDOStatement
    {
        $statement = self::db()->prepare($sql);
        if ($statement === false || !$statement->execute($values)) {
            throw new \RuntimeException('The WHMCS database refused a statement of the Prosper202 module.');
        }

        return $statement;
    }

    /** This WHMCS, in the references Prosper202 is given. */
    public static function store(): string
    {
        $row = self::row("SELECT value FROM tblconfiguration WHERE setting = 'SystemURL'", []);
        $url = $row === null ? false : parse_url((string) $row['value']);
        if (!is_array($url) || !isset($url['host'])) {
            throw new Refused(
                'WHMCS has no System URL, which names this WHMCS to Prosper202. Set it under General Settings.'
            );
        }
        $store = strtolower($url['host']) . rtrim($url['path'] ?? '', '/');

        return preg_match('/\A[\x21-\x7e]{1,100}\z/', $store) ? $store : substr(hash('sha256', $store), 0, 32);
    }

    /** The API as the given row of tblservers has it. */
    public static function clientOf(int $serverId): Client
    {
        $server = self::row('SELECT hostname, secure, port, password FROM tblservers WHERE id = ?', [$serverId]);
        if ($server === null) {
            throw new Refused('This add-on has no Prosper202 server in WHMCS. Choose one on the add-on.');
        }
        $plain = localAPI('DecryptPassword', ['password2' => $server['password']]);
        if (!is_array($plain) || ($plain['result'] ?? '') !== 'success') {
            throw new Refused('WHMCS could not read the password of the Prosper202 server.');
        }

        return self::client($server, html_entity_decode((string) $plain['password'], ENT_QUOTES));
    }

    private static function client(array $server, string $credential): Client
    {
        return new Client(
            (string) $server['hostname'],
            in_array((string) $server['secure'], ['on', '1'], true),
            (string) ($server['port'] ?? ''),
            $credential
        );
    }

    /** @return list<int> The rows of tblservers that are Prosper202's */
    public static function servers(): array
    {
        return array_map('intval', array_column(
            self::rows("SELECT id FROM tblservers WHERE type = 'prosper202' ORDER BY id", []),
            'id'
        ));
    }

    /**
     * Keeps a new credential as the server's password, once it was seen to work.
     *
     * @param string $was The password as it was stored: one that somebody changed meanwhile is left alone
     */
    public static function keepCredential(int $serverId, string $was, string $credential): bool
    {
        $server = self::row('SELECT hostname, secure, port FROM tblservers WHERE id = ?', [$serverId]);
        $sealed = localAPI('EncryptPassword', ['password2' => $credential]);
        if (
            $server === null || !is_array($sealed) || ($sealed['result'] ?? '') !== 'success'
            || !is_string($sealed['password'] ?? null) || $sealed['password'] === ''
        ) {
            throw new \RuntimeException('WHMCS could not encrypt the new credential.');
        }
        self::client($server, $credential)->get('/v1/credential');

        return self::run(
            'UPDATE tblservers SET password = ? WHERE id = ? AND password = ?',
            [$sealed['password'], $serverId, $was]
        )->rowCount() === 1;
    }

    /**
     * Has WHMCS run the add-on's create action, which marks it active and sends its welcome e-mail on "success".
     *
     * @return string "success", or what went wrong
     */
    public static function activate(int $addonId): string
    {
        $addon = \WHMCS\Service\Addon::find($addonId);

        return $addon === null ? 'WHMCS has no such add-on any more.' : (string) $addon->legacyProvision();
    }

    public static function log(string $message): void
    {
        logActivity('Prosper202: ' . $message);
    }

    public static function logCall(string $action, string $sent, string $answered, array $secrets): void
    {
        logModuleCall('prosper202', $action, $sent, $answered, '', $secrets);
    }
}
