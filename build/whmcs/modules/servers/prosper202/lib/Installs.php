<?php

namespace Prosper202\Whmcs;

/**
 * One row for each add-on that has, or waits for, a Prosper202: mod_prosper202_installs. `state` is the deployment's as
 * last read, or `waiting` before one was asked for.
 */
final class Installs
{
    private const COLUMNS = [
        'server_id',
        'settings',
        'reference',
        'round',
        'request',
        'deployment_id',
        'state',
        'stopped_here',
        'url',
        'last_error',
        'checked_at',
        'watch_until',
    ];

    /** Every row's WHMCS side: the add-on, and the cPanel service it belongs to. */
    private const SELECT = 'SELECT i.*, a.status AS addon_status, h.domainstatus AS service_status,
            h.username, h.domain, h.server AS cpanel_server_id, h.userid
        FROM mod_prosper202_installs i
        LEFT JOIN tblhostingaddons a ON a.id = i.addon_id
        LEFT JOIN tblhosting h ON h.id = i.service_id';

    public static function make(): void
    {
        try {
            Whmcs::rows('SELECT addon_id FROM mod_prosper202_installs LIMIT 1', []);
        } catch (\RuntimeException $e) {
            Whmcs::run('CREATE TABLE IF NOT EXISTS mod_prosper202_installs (
                addon_id INTEGER NOT NULL PRIMARY KEY,
                service_id INTEGER NOT NULL,
                server_id INTEGER NOT NULL,
                reference VARCHAR(190) NOT NULL,
                settings TEXT NOT NULL,
                round INTEGER NOT NULL DEFAULT 1,
                request TEXT NULL,
                deployment_id VARCHAR(64) NULL,
                state VARCHAR(32) NOT NULL DEFAULT \'waiting\',
                stopped_here INTEGER NOT NULL DEFAULT 0,
                url TEXT NULL,
                last_error TEXT NULL,
                checked_at BIGINT NOT NULL DEFAULT 0,
                watch_until BIGINT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL
            )', []);
        }
    }

    public static function of(int $addonId): ?array
    {
        return Whmcs::row(self::SELECT . ' WHERE i.addon_id = ?', [$addonId]);
    }

    /** The add-on's row, made when it has none, with the module settings the cron job will need. */
    public static function open(int $addonId, int $serviceId, int $serverId, array $settings): array
    {
        $row = self::of($addonId);
        $now = [
            'server_id' => $serverId,
            'settings' => json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
        if ($row === null) {
            $reference = 'whmcs:' . Whmcs::store() . ':addon:' . $addonId;
            try {
                Whmcs::run(
                    'INSERT INTO mod_prosper202_installs
                        (addon_id, service_id, server_id, settings, reference, created_at)
                        VALUES (?, ?, ?, ?, ?, ?)',
                    [$addonId, $serviceId, $now['server_id'], $now['settings'], $reference, time()]
                );
            } catch (\RuntimeException $e) {
                // The cron job and a person at once: the other one's row is as good.
                if (self::of($addonId) === null) {
                    throw $e;
                }
            }
            $row = self::of($addonId);
        } elseif ((int) $row['server_id'] !== $serverId || $row['settings'] !== $now['settings']) {
            $row = self::save($row, $now);
        }

        return $row;
    }

    /** @return array The row as it is now */
    public static function save(array $row, array $change): array
    {
        if (array_diff(array_keys($change), self::COLUMNS)) {
            throw new \LogicException('Not columns of mod_prosper202_installs: ' . implode(', ', array_keys($change)));
        }
        Whmcs::run(
            'UPDATE mod_prosper202_installs SET ' . implode(' = ?, ', array_keys($change)) . ' = ? WHERE addon_id = ?',
            [...array_values($change), $row['addon_id']]
        );

        return $change + $row;
    }

    /**
     * Those on their way, those whose state no longer fits what WHMCS says, and once an hour those that were just
     * changed, the longest unread first.
     *
     * @return list<array<string, mixed>>
     */
    public static function due(int $limit): array
    {
        $stopped = "(a.status IS NULL OR h.domainstatus IS NULL
            OR a.status NOT IN ('Active', 'Completed', 'Pending')
            OR h.domainstatus NOT IN ('Active', 'Completed'))";

        return Whmcs::rows(self::SELECT . " WHERE i.state NOT IN ('active', 'grace', 'suspended', 'terminated')
                OR (i.state IN ('active', 'grace') AND (a.status = 'Pending' OR $stopped))
                OR (i.state = 'suspended' AND (a.status = 'Terminated' OR h.domainstatus = 'Terminated'
                    OR (i.stopped_here = 1 AND NOT $stopped)))
                OR (i.watch_until > ? AND i.checked_at < ?)
            ORDER BY i.checked_at, i.addon_id LIMIT " . $limit, [time(), time() - 3600]);
    }
}
