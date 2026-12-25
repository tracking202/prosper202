<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Ltv\OldWebhookQueue;
use Prosper202\Webhooks\StandardWebhook;

/**
 * The rows of the extensions an account installed, their versions, and the
 * key and webhook each one holds. Every statement names the account.
 */
final class ExtensionStore
{
    public const string INSTALLED = 'installed';
    public const string ACTIVE = 'active';
    public const string INACTIVE = 'inactive';
    public const string QUARANTINED = 'quarantined';

    /**
     * What a webhook of an extension granted no event subscribes to. '' is
     * every event; no event has this name.
     */
    public const string NO_EVENTS = 'none';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT e.*, v.manifest, v.signature, v.replaced_version FROM 202_extensions e
             LEFT JOIN 202_extension_versions v
               ON v.installation_id = e.installation_id AND v.version = e.version AND v.user_id = e.user_id
             WHERE e.user_id = ? ORDER BY e.extension_key'
        );
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchAll($stmt);
    }

    /** @return array<string, mixed> */
    public function get(int $userId, string $key): array
    {
        self::requireId($key);
        $stmt = $this->conn->prepareRead(
            'SELECT e.*, v.manifest, v.signature, v.replaced_version FROM 202_extensions e
             LEFT JOIN 202_extension_versions v
               ON v.installation_id = e.installation_id AND v.version = e.version AND v.user_id = e.user_id
             WHERE e.user_id = ? AND e.extension_key = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'is', [$userId, $key]);

        return $this->conn->fetchOne($stmt) ?? throw ExtensionProblem::notFound();
    }

    /** Text no manifest can have as its id names nothing, and is not compared with the ASCII column. */
    private static function requireId(string $key): void
    {
        if (!Manifest::isId($key)) {
            throw ExtensionProblem::notFound();
        }
    }

    /**
     * The extension's row, locked for the caller's transaction. Refused when
     * it is no longer as $seen, the row the caller decided on, had it.
     *
     * @param array<string, mixed>|null $seen
     * @return array<string, mixed>
     */
    public function lock(int $userId, string $key, ?array $seen = null): array
    {
        self::requireId($key);
        $stmt = $this->conn->prepareWrite(
            'SELECT * FROM 202_extensions WHERE user_id = ? AND extension_key = ? FOR UPDATE'
        );
        $this->conn->bind($stmt, 'is', [$userId, $key]);
        $row = $this->conn->fetchOne($stmt) ?? throw ExtensionProblem::notFound();
        if ($seen !== null && ($row['version'] !== $seen['version'] || $row['status'] !== $seen['status'])) {
            throw ExtensionProblem::conflict('The extension was changed by someone else at the same time; nothing was done. Read it and try again', [
                'version' => $row['version'],
                'status' => $row['status'],
            ]);
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function version(int $userId, int $installationId, string $version): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_extension_versions WHERE installation_id = ? AND version = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'isi', [$installationId, $version, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return list<array<string, mixed>> newest first */
    public function versions(int $userId, int $installationId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT version, signature IS NOT NULL AS signed, replaced_version, installed_at FROM 202_extension_versions
             WHERE installation_id = ? AND user_id = ? ORDER BY installed_at DESC, version DESC'
        );
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);

        return array_map(
            static fn (array $row): array => ['signed' => (bool) $row['signed']] + $row,
            $this->conn->fetchAll($stmt)
        );
    }

    /** @return list<array<string, mixed>> newest first; kept after an uninstall */
    public function events(int $userId, string $key, int $limit = 50): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT action, version, actor_user_id, detail, created_at FROM 202_extension_events
             WHERE user_id = ? AND extension_key = ? ORDER BY event_id DESC LIMIT ?'
        );
        $this->conn->bind($stmt, 'isi', [$userId, $key, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /** @param list<string> $grant */
    public function insert(int $userId, Manifest $manifest, array $grant, ?string $publisherKey, string $checkedFor, int $actor, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_extensions
                (user_id, extension_key, version, status, granted_scopes, publisher_key, requests_per_minute,
                 checked_for, installed_by, created_at, updated_at)
             VALUES (?, ?, ?, 'installed', ?, ?, ?, ?, ?, ?, ?)"
        );
        $this->conn->bind($stmt, 'issssisiii', [
            $userId, $manifest->id, $manifest->version, implode(',', $grant), $publisherKey,
            $manifest->requestsPerMinute, $checkedFor, $actor, $now, $now,
        ]);

        return $this->conn->executeInsert($stmt);
    }

    /** @param list<string> $grant */
    public function addVersion(
        int $userId,
        int $installationId,
        string $version,
        string $manifest,
        ?string $signature,
        array $grant,
        ?string $replaces,
        int $now
    ): void {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_extension_versions
                (installation_id, version, user_id, manifest, signature, granted_scopes, replaced_version, installed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'isissssi', [
            $installationId, $version, $userId, $manifest, $signature, implode(',', $grant), $replaces, $now,
        ]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('The extension version could not be recorded');
        }
    }

    public function removeVersion(int $userId, int $installationId, string $version): void
    {
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_extension_versions WHERE installation_id = ? AND version = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'isi', [$installationId, $version, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Point the extension at $manifest's version and grant, and its key and
     * webhook with it.
     *
     * @param list<string> $grant
     */
    public function moveTo(int $userId, int $installationId, Manifest $manifest, array $grant, ?string $publisherKey, string $checkedFor, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_extensions
             SET version = ?, granted_scopes = ?, publisher_key = ?, requests_per_minute = ?, checked_for = ?, updated_at = ?
             WHERE installation_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'sssisiii', [
            $manifest->version, implode(',', $grant), $publisherKey, $manifest->requestsPerMinute, $checkedFor, $now,
            $installationId, $userId,
        ]);
        $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite('UPDATE 202_api_keys SET scope = ? WHERE extension_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'sii', [self::keyScope($grant), $installationId, $userId]);
        $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_ltv_webhooks SET webhook_url = ?, subscribed_events = ?, updated_at = ?
             WHERE extension_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ssiii', [
            self::webhookUrl($manifest), self::subscription($manifest, $grant), $now, $installationId, $userId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    public function setStatus(int $userId, int $installationId, string $status, ?string $reason, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_extensions SET status = ?, status_reason = ?, updated_at = ? WHERE installation_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ssiii', [
            $status, $reason === null ? null : mb_substr($reason, 0, 500, 'UTF-8'), $now, $installationId, $userId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    public function setChecked(int $userId, int $installationId, string $checkedFor): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_extensions SET checked_for = ? WHERE installation_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'sii', [$checkedFor, $installationId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    public function setHealth(int $userId, int $installationId, string $status, string $message, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_extensions SET health_status = ?, health_message = ?, health_checked_at = ?
             WHERE installation_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ssiii', [$status, mb_substr($message, 0, 500, 'UTF-8'), $now, $installationId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** @param array<string, string|int|bool> $values */
    public function setSettings(int $userId, int $installationId, array $values, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_extensions SET settings = ?, updated_at = ? WHERE installation_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'siii', [
            json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $now, $installationId, $userId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * A webhook of the extension's own, with a new signing secret, which is
     * returned once.
     *
     * @param list<string> $grant
     */
    public function addWebhook(int $userId, int $installationId, Manifest $manifest, array $grant, int $now): string
    {
        $secret = StandardWebhook::newSecret();
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_ltv_webhooks
                (user_id, webhook_url, webhook_secret, subscribed_events, status, extension_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'active', ?, ?, ?)"
        );
        $this->conn->bind($stmt, 'isssiii', [
            $userId, self::webhookUrl($manifest), $secret, self::subscription($manifest, $grant), $installationId, $now, $now,
        ]);
        $webhookId = $this->conn->executeInsert($stmt);
        $stmt = $this->conn->prepareWrite('UPDATE 202_extensions SET webhook_id = ? WHERE installation_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'iii', [$webhookId, $installationId, $userId]);
        $this->conn->executeUpdate($stmt);

        return $secret;
    }

    /** Quarantine stops events being queued without losing the secret the service holds. */
    public function setWebhookStatus(int $userId, int $installationId, string $status, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_ltv_webhooks SET status = ?, updated_at = ? WHERE extension_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'siii', [$status, $now, $installationId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** Remove the extension's key and webhook, with what was still to be sent. */
    public function revoke(int $userId, int $installationId): void
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_api_keys WHERE extension_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite('SELECT webhook_id FROM 202_ltv_webhooks WHERE extension_id = ? AND user_id = ? FOR UPDATE');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $webhooks = array_map('intval', array_column($this->conn->fetchAll($stmt), 'webhook_id'));

        $stmt = $this->conn->prepareWrite('DELETE FROM 202_ltv_webhooks WHERE extension_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite('UPDATE 202_extensions SET webhook_id = NULL WHERE installation_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $this->conn->executeUpdate($stmt);

        // The old queue first: what the dispatcher moves from it meanwhile is then in the new one.
        foreach ($webhooks as $webhookId) {
            ReceiverTurns::forget($this->conn, Outbox::WEBHOOK, $userId, $webhookId);
            (new OldWebhookQueue($this->conn))->deleteOf($userId, $webhookId);
            (new Outbox($this->conn))->deleteOf($userId, Outbox::WEBHOOK, $webhookId);
        }
    }

    public function delete(int $userId, int $installationId): void
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_extension_versions WHERE installation_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_extensions WHERE installation_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw ExtensionProblem::notFound();
        }
    }

    /** The secret that signs what is sent to the extension, or null while it has none. */
    public function signingSecret(int $userId, int $installationId): ?string
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT webhook_secret FROM 202_ltv_webhooks WHERE extension_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (string) $row['webhook_secret'];
    }

    public function logEvent(int $userId, string $key, string $action, string $version, ?int $actor, ?string $detail, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_extension_events (user_id, extension_key, action, version, actor_user_id, detail, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'isssisi', [
            $userId, $key, $action, $version, $actor, $detail === null ? null : mb_substr($detail, 0, 1000, 'UTF-8'), $now,
        ]);
        $this->conn->executeInsert($stmt);
    }

    /**
     * Extensions in use whose compatibility was last checked against another
     * core, of every account.
     *
     * @return list<array<string, mixed>>
     */
    public function uncheckedFor(string $core, int $afterId, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT installation_id, user_id, extension_key FROM 202_extensions
             WHERE status IN ('active', 'quarantined') AND checked_for <> ? AND installation_id > ?
             ORDER BY installation_id LIMIT ?"
        );
        $this->conn->bind($stmt, 'sii', [$core, $afterId, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Active extensions of every account whose health was last checked before
     * $before, the longest ago first.
     *
     * @return list<array<string, mixed>>
     */
    public function healthDue(int $before, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT e.installation_id, e.user_id, v.manifest FROM 202_extensions e
             JOIN 202_extension_versions v
               ON v.installation_id = e.installation_id AND v.version = e.version AND v.user_id = e.user_id
             WHERE e.status = 'active' AND (e.health_checked_at IS NULL OR e.health_checked_at < ?)
             ORDER BY e.health_checked_at, e.installation_id LIMIT ?"
        );
        $this->conn->bind($stmt, 'ii', [$before, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * The scope an extension's key is stored with.
     *
     * @param list<string> $grant
     */
    public static function keyScope(array $grant): string
    {
        return implode(',', [ExtensionApi::SELF_SCOPE, ...$grant]);
    }

    /** @return list<string> */
    public static function grantOf(string $stored): array
    {
        return $stored === '' ? [] : explode(',', $stored);
    }

    /**
     * The events the extension is sent: those it asks for whose records its
     * grant lets it read.
     *
     * @param list<string> $grant
     * @return list<string>
     */
    public static function grantedEvents(Manifest $manifest, array $grant): array
    {
        return array_values(array_filter(
            $manifest->events,
            static fn (string $event): bool => \Api\V3\Auth::scopesSatisfy($grant, ExtensionApi::EVENT_SCOPES[$event])
        ));
    }

    /** @param list<string> $grant */
    private static function subscription(Manifest $manifest, array $grant): string
    {
        $events = self::grantedEvents($manifest, $grant);

        return $events === [] ? self::NO_EVENTS : implode(',', $events);
    }

    private static function webhookUrl(Manifest $manifest): string
    {
        return $manifest->url('events_path') ?? $manifest->origin . '/';
    }
}
