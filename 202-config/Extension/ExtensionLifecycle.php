<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\User\ApiKeyStore;

/**
 * Install, activate, deactivate, upgrade, roll back and uninstall one
 * account's extensions.
 *
 * An extension's service is asked before the database changes, never inside
 * the transaction: a migration it refuses leaves the version as it was. When
 * the write after an accepted migration fails, the same step is run again,
 * which is why a hook must take the same call twice.
 */
final class ExtensionLifecycle
{
    public const string HOOK_MIGRATE = 'extension.migrate';
    public const string HOOK_UNINSTALL = 'extension.uninstall';

    private readonly ExtensionStore $store;
    private readonly ExtensionCaller $caller;

    /**
     * @param array<string, bool> $features what this core offers (GET /capabilities)
     * @param \Closure(string): bool $covers whether whoever asks holds an API scope themselves
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        private readonly array $features,
        private readonly \Closure $covers,
        private readonly string $via = 'api',
        ?ExtensionCaller $caller = null,
        private readonly ?IntegrationSecretStore $secrets = null
    ) {
        $this->store = new ExtensionStore($conn);
        $this->caller = $caller ?? new ExtensionCaller();
    }

    /** The core a compatibility check holds for: a new release checks every extension again. */
    public static function coreIdentity(): string
    {
        return (defined('PROSPER202_VERSION') ? (string) \PROSPER202_VERSION : 'unknown') . '/' . ExtensionApi::VERSION;
    }

    /**
     * What installing $package would do, with nothing written.
     *
     * @param array<string, mixed> $package see package()
     * @return array<string, mixed>
     */
    public function validate(array $package): array
    {
        [$manifest, $signature] = $this->package($package, null, false);
        $ungranted = array_values(array_filter($manifest->permissions, fn (string $scope): bool => !($this->covers)($scope)));

        return [
            'manifest' => $manifest->summary(),
            'signed' => $signature !== null,
            'publisher_key_fingerprint' => $signature === null ? null : ManifestSignature::fingerprint((string) $package['public_key']),
            'compatible' => ($problems = Compatibility::problems($manifest, $this->features)) === [],
            'problems' => $problems,
            'permissions_you_cannot_grant' => $ungranted,
        ];
    }

    /**
     * @param array<string, mixed> $package see package()
     * @param list<string>|null $grant
     */
    public function install(array $package, ?array $grant, int $actor, int $now): void
    {
        [$manifest, $signature, $publisherKey, $grant] = $this->toInstall($package, $grant);

        $this->conn->transaction(function () use ($package, $manifest, $signature, $publisherKey, $grant, $actor, $now): void {
            $taken = $this->conn->prepareWrite(
                'SELECT version FROM 202_extensions WHERE user_id = ? AND extension_key = ? FOR UPDATE'
            );
            $this->conn->bind($taken, 'is', [$this->userId, $manifest->id]);
            $row = $this->conn->fetchOne($taken);
            if ($row !== null) {
                throw self::alreadyInstalled($manifest->id, (string) $row['version']);
            }
            $id = $this->store->insert($this->userId, $manifest, $grant, $publisherKey, self::coreIdentity(), $actor, $now);
            $this->store->addVersion(
                $this->userId,
                $id,
                $manifest->version,
                (string) $package['manifest'],
                $signature,
                $grant,
                null,
                $now
            );
            $this->store->logEvent(
                $this->userId,
                $manifest->id,
                'installed',
                $manifest->version,
                $actor,
                ($signature === null ? 'unsigned, acknowledged' : 'signed by ' . ManifestSignature::fingerprint((string) $publisherKey))
                    . '; granted ' . ($grant === [] ? 'nothing' : implode(', ', $grant)),
                $now
            );
        });
    }

    /**
     * Turn the extension on with a new API key and signing secret, which are
     * returned once.
     *
     * @return array{api_key: string, signing_secret: string}
     */
    public function activate(string $key, int $actor, int $now): array
    {
        $seen = $this->store->get($this->userId, $key);
        if (!in_array($seen['status'], [ExtensionStore::INSTALLED, ExtensionStore::INACTIVE], true)) {
            throw ExtensionProblem::conflict($seen['status'] === ExtensionStore::ACTIVE
                ? 'The extension is already active'
                : 'The extension is quarantined: ' . $seen['status_reason'] . '. Upgrade it to a version made for this install');
        }
        $manifest = $this->manifestOf($seen);
        $this->refuseIncompatible($manifest);
        $grant = $this->stillGranted(ExtensionStore::grantOf((string) $seen['granted_scopes']));
        $missing = Settings::missing($manifest, $this->storedSettings($seen), $this->secretsSet($manifest, (int) $seen['installation_id'], $now));
        if ($missing !== []) {
            throw ExtensionProblem::conflict('The extension needs settings first: ' . implode(', ', $missing), ['missing_settings' => $missing]);
        }

        return $this->conn->transaction(function () use ($seen, $manifest, $grant, $actor, $now): array {
            $row = $this->store->lock($this->userId, $manifest->id, $seen);
            $id = (int) $row['installation_id'];
            // A key or webhook left from before would be a second credential nobody sees.
            $this->store->revoke($this->userId, $id);
            $apiKey = $this->newKey($id, $manifest, $grant, $now);
            $secret = $this->store->addWebhook($this->userId, $id, $manifest, $grant, $now);
            $this->store->setStatus($this->userId, $id, ExtensionStore::ACTIVE, null, $now);
            $this->store->logEvent($this->userId, $manifest->id, 'activated', $manifest->version, $actor, null, $now);

            return ['api_key' => $apiKey, 'signing_secret' => $secret];
        });
    }

    public function deactivate(string $key, int $actor, int $now): void
    {
        $this->conn->transaction(function () use ($key, $actor, $now): void {
            $row = $this->store->lock($this->userId, $key);
            self::refuseInactive($row);
            $id = (int) $row['installation_id'];
            $this->store->revoke($this->userId, $id);
            $this->store->setStatus($this->userId, $id, ExtensionStore::INACTIVE, null, $now);
            $this->store->logEvent($this->userId, $key, 'deactivated', (string) $row['version'], $actor, 'its API key and signing secret stopped', $now);
        });
    }

    /**
     * A new API key and signing secret for an active extension; the old ones
     * stop at once.
     *
     * @return array{api_key: string, signing_secret: string}
     */
    public function rotate(string $key, int $actor, int $now): array
    {
        $seen = $this->store->get($this->userId, $key);
        if ($seen['status'] !== ExtensionStore::ACTIVE) {
            throw ExtensionProblem::conflict('Only an active extension has credentials to replace');
        }
        $manifest = $this->manifestOf($seen);

        return $this->conn->transaction(function () use ($seen, $manifest, $actor, $now): array {
            $row = $this->store->lock($this->userId, $manifest->id, $seen);
            $id = (int) $row['installation_id'];
            $grant = ExtensionStore::grantOf((string) $row['granted_scopes']);
            $this->store->revoke($this->userId, $id);
            $apiKey = $this->newKey($id, $manifest, $grant, $now);
            $secret = $this->store->addWebhook($this->userId, $id, $manifest, $grant, $now);
            $this->store->logEvent($this->userId, $manifest->id, 'credentials_rotated', $manifest->version, $actor, null, $now);

            return ['api_key' => $apiKey, 'signing_secret' => $secret];
        });
    }

    /**
     * @param array<string, mixed> $package see package()
     * @param list<string>|null $grant null keeps what was granted, refused when the new version asks for more
     */
    public function upgrade(string $key, array $package, ?array $grant, int $actor, int $now): void
    {
        [$seen, $manifest, $signature, $publisherKey, $grant] = $this->toUpgrade($key, $package, $grant);

        $migrated = $this->migrate($seen, $manifest, 'upgrade', (string) $seen['version'], $manifest->version, $now);

        $this->conn->transaction(function () use ($seen, $package, $manifest, $signature, $publisherKey, $grant, $migrated, $actor, $now): void {
            $row = $this->store->lock($this->userId, $manifest->id, $seen);
            $id = (int) $row['installation_id'];
            // Left by an upgrade that was rolled back to an older version still.
            $this->store->removeVersion($this->userId, $id, $manifest->version);
            $this->store->addVersion(
                $this->userId,
                $id,
                $manifest->version,
                (string) $package['manifest'],
                $signature,
                $grant,
                (string) $row['version'],
                $now
            );
            $this->store->moveTo($this->userId, $id, $manifest, $grant, $publisherKey, self::coreIdentity(), $now);
            $this->release($row, $manifest->version, $now);
            $this->store->logEvent(
                $this->userId,
                $manifest->id,
                'upgraded',
                $manifest->version,
                $actor,
                'from ' . $row['version'] . '; ' . $migrated . '; granted ' . ($grant === [] ? 'nothing' : implode(', ', $grant)),
                $now
            );
        });
    }

    /**
     * Back to the version this one replaced, with what was granted to it. The
     * extension's own records are not put back: a version whose migration
     * cannot be undone refuses.
     */
    public function returnToPrevious(string $key, int $actor, int $now): void
    {
        [$seen, $current, $manifest, $grant] = $this->toGoBack($key);

        $migrated = $this->migrate($seen, $current, 'downgrade', $current->version, $manifest->version, $now);

        $this->conn->transaction(function () use ($seen, $current, $manifest, $grant, $migrated, $actor, $now): void {
            $row = $this->store->lock($this->userId, $manifest->id, $seen);
            $id = (int) $row['installation_id'];
            $publisherKey = $row['publisher_key'] === null ? null : (string) $row['publisher_key'];
            $this->store->moveTo($this->userId, $id, $manifest, $grant, $publisherKey, self::coreIdentity(), $now);
            $this->store->removeVersion($this->userId, $id, $current->version);
            $this->release($row, $manifest->version, $now);
            $this->store->logEvent(
                $this->userId,
                $manifest->id,
                'rolled_back',
                $manifest->version,
                $actor,
                'from ' . $current->version . '; ' . $migrated,
                $now
            );
        });
    }

    /**
     * How the extension would stand after the write, refused as the write
     * would be, with nothing changed and its service not asked. The fields
     * are view()'s.
     *
     * @param array<string, mixed>|null $package see package(); for an install or an upgrade
     * @param list<string>|null $grant
     * @return array<string, mixed>
     */
    public function planned(string $write, ?string $key, ?array $package = null, ?array $grant = null): array
    {
        if ($write === 'deactivate') {
            self::refuseInactive($this->store->get($this->userId, (string) $key));

            return ['status' => ExtensionStore::INACTIVE];
        }
        if ($write === 'previous') {
            [$seen, , $manifest, $grant] = $this->toGoBack((string) $key);
            $previous = $this->store->version($this->userId, (int) $seen['installation_id'], $manifest->version);

            return self::stands($manifest, $grant, ($previous['signature'] ?? null) !== null, $seen);
        }
        if ($write === 'upgrade') {
            [$seen, $manifest, $signature, , $grant] = $this->toUpgrade((string) $key, (array) $package, $grant);

            return self::stands($manifest, $grant, $signature !== null, $seen);
        }
        if ($write !== 'install') {
            throw new \InvalidArgumentException('No plan for ' . $write);
        }
        [$manifest, $signature, , $grant] = $this->toInstall((array) $package, $grant);
        foreach ($this->store->all($this->userId) as $row) {
            if ($row['extension_key'] === $manifest->id) {
                throw self::alreadyInstalled($manifest->id, (string) $row['version']);
            }
        }

        return ['status' => ExtensionStore::INSTALLED] + self::stands($manifest, $grant, $signature !== null);
    }

    /**
     * @param list<string> $grant
     * @param array<string, mixed>|null $before the row it moves on from: release() ends its quarantine
     * @return array<string, mixed>
     */
    private static function stands(Manifest $manifest, array $grant, bool $signed, ?array $before = null): array
    {
        return (($before['status'] ?? null) === ExtensionStore::QUARANTINED ? ['status' => ExtensionStore::ACTIVE] : []) + [
            'version' => $manifest->version,
            'signed' => $signed,
            'granted' => $grant,
            'events_sent' => ExtensionStore::grantedEvents($manifest, $grant),
            'manifest' => $manifest->summary(),
        ];
    }

    /**
     * What uninstalling removes here, and what the extension's service is told
     * to do with its own records.
     *
     * @return array<string, mixed>
     */
    public function uninstallPreview(string $key): array
    {
        $row = $this->store->get($this->userId, $key);
        $id = (int) $row['installation_id'];

        $manifest = $this->readableManifest($row);

        return [
            'id' => $key,
            'version' => $row['version'],
            'record' => [
                'id' => $key,
                'name' => $manifest?->name,
                'publisher' => $manifest?->publisher,
                'version' => $row['version'],
                'granted' => ExtensionStore::grantOf((string) $row['granted_scopes']),
            ],
            'effect' => 'Its API key, signing secret, settings and secrets are removed, and its service is told',
            'removed_here' => [
                'credentials' => in_array($row['status'], [ExtensionStore::ACTIVE, ExtensionStore::QUARANTINED], true),
                'settings' => array_keys($this->storedSettings($row)),
                'secrets' => $this->storedSecrets($id),
            ],
            'kept_here' => ['the log of what was done to this extension'],
            'service_records' => $this->servicePolicy($row, $manifest),
        ];
    }

    /**
     * Remove the extension and everything kept for it. Its service is told
     * first what its manifest promised about its own records; one that does
     * not confirm stops the uninstall unless $force, which is then recorded.
     *
     * @return array{on_uninstall: string, confirmed: bool, note: string}
     */
    public function uninstall(string $key, bool $force, int $actor, int $now): array
    {
        $seen = $this->store->get($this->userId, $key);
        $manifest = $this->readableManifest($seen);
        $id = (int) $seen['installation_id'];
        $outcome = $this->servicePolicy($seen, $manifest);
        $url = $manifest?->url('uninstall_path');
        $secret = $this->store->signingSecret($this->userId, $id);
        if ($manifest !== null && $url !== null && $secret !== null) {
            $failure = $this->caller->hook($url, $secret, self::HOOK_UNINSTALL, [
                'extension' => $key,
                'installation_id' => $id,
                'version' => $seen['version'],
                'on_uninstall' => $manifest->onUninstall,
            ], $now);
            if ($failure !== null && !$force) {
                throw ExtensionProblem::service('The extension\'s service did not confirm the uninstall: ' . $failure
                    . '. Nothing was changed. Try again, or uninstall with force and ask the publisher about its records', [
                        'on_uninstall' => $manifest->onUninstall,
                    ]);
            }
            $outcome['confirmed'] = $failure === null;
            $outcome['note'] = $failure === null
                ? 'the service confirmed it will ' . $manifest->onUninstall . ' its records'
                : 'the service did not confirm: ' . $failure;
        }

        $this->conn->transaction(function () use ($seen, $key, $id, $outcome, $actor, $now): void {
            $this->store->lock($this->userId, $key, $seen);
            $this->store->revoke($this->userId, $id);
            // Every version's secrets: one an upgrade no longer declares is still stored.
            foreach ($this->storedSecrets($id) as $name) {
                $this->secretStore()->clear($this->userId, Settings::secretName($id, $name), $actor, $this->via, $now);
            }
            $this->store->delete($this->userId, $id);
            $this->store->logEvent(
                $this->userId,
                $key,
                'uninstalled',
                (string) $seen['version'],
                $actor,
                'its records: ' . $outcome['on_uninstall'] . '; ' . $outcome['note'],
                $now
            );
        });

        return $outcome;
    }

    /**
     * Change settings. Values and secrets land together.
     *
     * @param array<array-key, mixed> $sent
     */
    public function configure(string $key, array $sent, int $actor, int $now): void
    {
        $seen = $this->store->get($this->userId, $key);
        $manifest = $this->manifestOf($seen);
        $changes = Settings::changes($manifest, $sent);

        $this->conn->transaction(function () use ($seen, $manifest, $changes, $actor, $now): void {
            $row = $this->store->lock($this->userId, $manifest->id, $seen);
            $id = (int) $row['installation_id'];
            $values = array_filter(
                array_replace($this->storedSettings($row), $changes['values']),
                static fn (mixed $value): bool => $value !== null
            );
            $this->store->setSettings($this->userId, $id, $values, $now);
            foreach ($changes['secrets'] as $name => $value) {
                $stored = Settings::secretName($id, $name);
                if ($value === null) {
                    $this->secretStore()->clear($this->userId, $stored, $actor, $this->via, $now);
                } else {
                    $this->secretStore()->put($this->userId, $stored, $value, 0, $actor, $this->via, $now);
                }
            }
            $names = [...array_keys($changes['values']), ...array_keys($changes['secrets'])];
            $this->store->logEvent(
                $this->userId,
                $manifest->id,
                'configured',
                (string) $row['version'],
                $actor,
                'changed ' . implode(', ', $names),
                $now
            );
        });
    }

    /** @return array{status: string, message: string, checked_at: int} */
    public function checkHealth(string $key, int $now): array
    {
        $row = $this->store->get($this->userId, $key);
        $manifest = $this->manifestOf($row);
        $url = $manifest->url('health_path');
        $failure = $url === null ? null : $this->caller->health($url);
        $status = $url === null ? 'unknown' : ($failure === null ? 'ok' : 'failing');
        $message = $url === null ? 'the extension declares no health path' : ($failure ?? 'the service answered');
        $this->store->setHealth($this->userId, (int) $row['installation_id'], $status, $message, $now);

        return ['status' => $status, 'message' => $message, 'checked_at' => $now];
    }

    /**
     * The extension as the API and the page show it. No credential and no
     * secret's value is in it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function view(array $row, int $now): array
    {
        $manifest = $this->readableManifest($row);
        $grant = ExtensionStore::grantOf((string) $row['granted_scopes']);
        $id = (int) $row['installation_id'];
        $secrets = [];
        foreach ($manifest->settings ?? [] as $setting) {
            if ($setting['kind'] === 'secret') {
                $marker = $this->secretStore()->marker($this->userId, Settings::secretName($id, $setting['name']), $now);
                $secrets[$setting['name']] = ['set' => $marker !== null, 'set_at' => $marker['set_at'] ?? null];
            }
        }

        return [
            'id' => $row['extension_key'],
            'installation_id' => $id,
            'version' => $row['version'],
            'status' => $row['status'],
            'status_reason' => $row['status_reason'],
            'signed' => $row['signature'] !== null,
            'publisher_key_fingerprint' => $row['publisher_key'] === null ? null : ManifestSignature::fingerprint((string) $row['publisher_key']),
            'granted' => $grant,
            'events_sent' => $manifest === null ? [] : ExtensionStore::grantedEvents($manifest, $grant),
            'settings' => (object) ($manifest === null ? [] : Settings::effective($manifest, $this->storedSettings($row))),
            'missing_settings' => $manifest === null ? [] : Settings::missing(
                $manifest,
                $this->storedSettings($row),
                array_keys(array_filter($secrets, static fn (array $secret): bool => $secret['set']))
            ),
            'secrets' => (object) $secrets,
            'health' => [
                'status' => $row['health_status'] ?? 'unknown',
                'message' => $row['health_message'],
                'checked_at' => $row['health_checked_at'] === null ? null : (int) $row['health_checked_at'],
            ],
            'webhook_id' => $row['webhook_id'] === null ? null : (int) $row['webhook_id'],
            'rollback_to' => $row['replaced_version'],
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
            'manifest' => $manifest?->summary(),
        ];
    }

    /**
     * What an install would store, everything that can refuse it asked first
     * but whether it is installed already, which the write asks with a lock.
     *
     * @param array<string, mixed> $package see package()
     * @param list<string>|null $grant
     * @return array{Manifest, ?string, ?string, list<string>} the manifest, its signature, its publisher's key, what is granted
     */
    private function toInstall(array $package, ?array $grant): array
    {
        [$manifest, $signature, $publisherKey] = $this->package($package, null, true);
        $this->refuseIncompatible($manifest);
        if ($grant === null && $manifest->permissions !== []) {
            throw ExtensionProblem::invalid('The permissions were not granted', [
                'grant' => 'is required: list what the extension may do, from ' . implode(', ', $manifest->permissions)
                    . ' ([] for none)',
            ]);
        }

        return [$manifest, $signature, $publisherKey, $this->grant($manifest, $grant ?? [])];
    }

    /**
     * @param array<string, mixed> $package see package()
     * @param list<string>|null $grant see upgrade()
     * @return array{array<string, mixed>, Manifest, ?string, ?string, list<string>} the row it was read from, then as toInstall()
     */
    private function toUpgrade(string $key, array $package, ?array $grant): array
    {
        $seen = $this->store->get($this->userId, $key);
        [$manifest, $signature, $publisherKey] = $this->package($package, $seen, true);
        if ($manifest->id !== $key) {
            throw ExtensionProblem::invalid('The manifest is another extension\'s', ['manifest.id' => 'is ' . $manifest->id . ', not ' . $key]);
        }
        if (!Version::isNewer($manifest->version, (string) $seen['version'])) {
            throw ExtensionProblem::conflict('Version ' . $manifest->version . ' is not newer than the installed ' . $seen['version']
                . '; to go back to the version before, roll back', ['version' => $seen['version']]);
        }
        $this->refuseIncompatible($manifest);
        $before = $this->manifestOf($seen);
        $held = ExtensionStore::grantOf((string) $seen['granted_scopes']);
        $new = array_values(array_diff($manifest->permissions, $before->permissions));
        if ($grant === null && $new !== []) {
            throw ExtensionProblem::invalid('This version asks for more permissions', [
                'grant' => 'is required: the new version also asks for ' . implode(', ', $new) . '. List everything it may do',
            ]);
        }

        return [
            $seen, $manifest, $signature, $publisherKey,
            $this->grant($manifest, $grant ?? array_values(array_intersect($held, $manifest->permissions))),
        ];
    }

    /** @return array{array<string, mixed>, Manifest, Manifest, list<string>} the row, its manifest, the one before it and that one's grant */
    private function toGoBack(string $key): array
    {
        $seen = $this->store->get($this->userId, $key);
        $current = $this->manifestOf($seen);
        $previous = $seen['replaced_version'] === null
            ? null
            : $this->store->version($this->userId, (int) $seen['installation_id'], (string) $seen['replaced_version']);
        if ($previous === null) {
            throw ExtensionProblem::conflict('There is no earlier version to go back to');
        }
        $manifest = $this->manifestOf($previous);
        if ($current->url('migrate_path') !== null && !$current->migrationsReversible) {
            throw ExtensionProblem::conflict('Version ' . $current->version . ' changed the extension\'s own records in a way its publisher'
                . ' says cannot be undone, so ' . $manifest->version . ' might not read them. Nothing was changed. Ask the publisher for a'
                . ' newer version instead');
        }
        $this->refuseIncompatible($manifest);

        return [$seen, $current, $manifest, $this->stillGranted(ExtensionStore::grantOf((string) $previous['granted_scopes']))];
    }

    /** @param array<string, mixed> $row */
    private static function refuseInactive(array $row): void
    {
        if (!in_array($row['status'], [ExtensionStore::ACTIVE, ExtensionStore::QUARANTINED], true)) {
            throw ExtensionProblem::conflict('The extension is not active');
        }
    }

    private static function alreadyInstalled(string $id, string $version): ExtensionProblem
    {
        return ExtensionProblem::conflict($id . ' ' . $version . ' is already installed; upgrade it instead', ['version' => $version]);
    }

    /**
     * A manifest as it was sent, checked: its text, and either a signature
     * and the key that made it, or the person's word that it has none.
     *
     * @param array<string, mixed> $package manifest, signature, public_key, trust_publisher_key, acknowledge_unsigned
     * @param array<string, mixed>|null $installed the version it would replace
     * @param bool $decide false only to look: trust and the acknowledgement are not asked for
     * @return array{Manifest, ?string, ?string} the manifest, its signature, its publisher's key
     */
    private function package(array $package, ?array $installed, bool $decide): array
    {
        $text = (string) $package['manifest'];
        $signature = $package['signature'] ?? null;
        $publicKey = $package['public_key'] ?? null;
        $pinned = $installed === null || $installed['publisher_key'] === null ? null : (string) $installed['publisher_key'];

        if ($signature === null) {
            if ($publicKey !== null) {
                throw ExtensionProblem::invalid('The manifest came with a key and no signature', ['signature' => 'is required with public_key']);
            }
            if ($pinned !== null) {
                throw ExtensionProblem::invalid('This version is not signed', [
                    'signature' => 'is required: the installed version is signed, so every later one must be, by the same key',
                ]);
            }
            $manifest = Manifest::parse($text);
            if ($decide && ($package['acknowledge_unsigned'] ?? false) !== true) {
                throw ExtensionProblem::invalid('The manifest is not signed', [
                    'acknowledge_unsigned' => 'must be true to install an unsigned extension: nothing shows who published it or that it'
                        . ' was not changed',
                ]);
            }
            $this->refuseUnreachable($manifest);

            return [$manifest, null, null];
        }

        $publicKey = (string) ($publicKey ?? $pinned ?? '');
        if ($publicKey === '') {
            throw ExtensionProblem::invalid('The manifest came with a signature and no key', ['public_key' => 'is required with signature']);
        }
        // Before the text is read as anything else.
        ManifestSignature::verify($text, (string) $signature, $publicKey);
        $fingerprint = ManifestSignature::fingerprint($publicKey);
        if ($pinned !== null && !hash_equals(ManifestSignature::fingerprint($pinned), $fingerprint)) {
            throw ExtensionProblem::invalid('This version is signed by another key', [
                'public_key' => 'is ' . $fingerprint . '; the installed version was signed by ' . ManifestSignature::fingerprint($pinned),
            ]);
        }
        $manifest = Manifest::parse($text);
        if ($decide && $pinned === null && ($package['trust_publisher_key'] ?? null) !== $fingerprint) {
            throw ExtensionProblem::invalid('The publisher\'s key is not trusted yet', [
                'trust_publisher_key' => 'must be ' . $fingerprint . ' once you have compared it with what the publisher ('
                    . $manifest->publisher . ') gives as theirs',
            ]);
        }
        $this->refuseUnreachable($manifest);

        return [$manifest, trim((string) $signature), trim($publicKey)];
    }

    private function refuseUnreachable(Manifest $manifest): void
    {
        $refused = MysqlWebhookRepository::urlRefusal($manifest->origin . '/');
        if ($refused !== null) {
            throw ExtensionProblem::invalid('The extension\'s service cannot be used', ['manifest.runtime.base_url' => $refused]);
        }
    }

    private function refuseIncompatible(Manifest $manifest): void
    {
        $problems = Compatibility::problems($manifest, $this->features);
        if ($problems !== []) {
            throw ExtensionProblem::conflict($manifest->id . ' ' . $manifest->version . ' does not work with this install: '
                . implode('; ', $problems), ['problems' => $problems]);
        }
    }

    /**
     * @param list<string> $asked
     * @return list<string> in the manifest's order
     */
    private function grant(Manifest $manifest, array $asked): array
    {
        $errors = [];
        foreach ($asked as $i => $scope) {
            if (!in_array($scope, $manifest->permissions, true)) {
                $errors['grant.' . $i] = $scope . ' is not a permission this extension asks for';
            } elseif (!($this->covers)($scope)) {
                $errors['grant.' . $i] = 'you do not hold ' . $scope . ' yourself, so you cannot grant it';
            }
        }
        if ($errors !== []) {
            throw ExtensionProblem::invalid('A permission cannot be granted', $errors);
        }

        return array_values(array_intersect($manifest->permissions, $asked));
    }

    /**
     * A grant made before, held again to what whoever asks now may grant.
     *
     * @param list<string> $grant
     * @return list<string>
     */
    private function stillGranted(array $grant): array
    {
        $beyond = array_values(array_filter($grant, fn (string $scope): bool => !($this->covers)($scope)));
        if ($beyond !== []) {
            throw ExtensionProblem::conflict('The extension was granted ' . implode(', ', $beyond)
                . ', which you do not hold yourself, so you cannot turn it on');
        }

        return $grant;
    }

    /** @param list<string> $grant */
    private function newKey(int $installationId, Manifest $manifest, array $grant, int $now): string
    {
        // Short: a key list shows the first ApiKeyStore::PREFIX_LENGTH characters.
        $key = 'ext_' . bin2hex(random_bytes(24));
        $db = $this->conn->writeConnection();
        $label = mb_substr('Extension: ' . $manifest->id, 0, ApiKeyStore::LABEL_LENGTH, 'UTF-8');
        ApiKeyStore::insert($db, $this->userId, $key, ExtensionStore::keyScope($grant), $label, $now);
        $stmt = $this->conn->prepareWrite('UPDATE 202_api_keys SET extension_id = ? WHERE user_id = ? AND key_hash = ?');
        $this->conn->bind($stmt, 'iis', [$installationId, $this->userId, ApiKeyStore::hash($key)]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('The extension\'s API key could not be tied to it');
        }

        return $key;
    }

    /**
     * Ask the service to move its own records, on the manifest that knows
     * how: the newer one, both ways. What it answered, for the log.
     *
     * @param array<string, mixed> $row
     */
    private function migrate(array $row, Manifest $manifest, string $direction, string $from, string $to, int $now): string
    {
        $url = $manifest->url('migrate_path');
        if ($url === null) {
            return 'no migration declared';
        }
        if ($row['status'] === ExtensionStore::INSTALLED) {
            return 'never activated, so nothing to migrate';
        }
        $id = (int) $row['installation_id'];
        $secret = $this->store->signingSecret($this->userId, $id);
        if ($secret === null) {
            throw ExtensionProblem::conflict('Activate the extension first: its service migrates its own records, and while it is'
                . ' deactivated it has no secret to check the request with');
        }
        $failure = $this->caller->hook($url, $secret, self::HOOK_MIGRATE, [
            'extension' => $manifest->id,
            'installation_id' => $id,
            'direction' => $direction,
            'from_version' => $from,
            'to_version' => $to,
        ], $now);
        if ($failure !== null) {
            throw ExtensionProblem::service('The extension\'s service did not finish its migration: ' . $failure
                . '. The extension stays on version ' . $from, ['version' => $from]);
        }

        return 'the service migrated its records';
    }

    /**
     * A version that works with this install ends a quarantine.
     *
     * @param array<string, mixed> $row
     */
    private function release(array $row, string $version, int $now): void
    {
        if ($row['status'] !== ExtensionStore::QUARANTINED) {
            return;
        }
        $id = (int) $row['installation_id'];
        $this->store->setWebhookStatus($this->userId, $id, 'active', $now);
        $this->store->setStatus($this->userId, $id, ExtensionStore::ACTIVE, null, $now);
        $this->store->logEvent($this->userId, (string) $row['extension_key'], 'quarantine_ended', $version, null, null, $now);
    }

    /**
     * Null when this core cannot read the stored manifest: the extension is
     * quarantined with why, and is still listed, turned off and removed.
     *
     * @param array<string, mixed> $row
     */
    private function readableManifest(array $row): ?Manifest
    {
        try {
            return $this->manifestOf($row);
        } catch (ExtensionProblem) {
            return null;
        }
    }

    /** @param array<string, mixed> $row */
    private function manifestOf(array $row): Manifest
    {
        if (!is_string($row['manifest'] ?? null)) {
            throw new \RuntimeException('Extension ' . ($row['extension_key'] ?? $row['installation_id']) . ' has no stored manifest');
        }

        return Manifest::parse($row['manifest']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function storedSettings(array $row): array
    {
        if ($row['settings'] === null) {
            return [];
        }
        $settings = json_decode((string) $row['settings'], true, 8, JSON_THROW_ON_ERROR);

        return is_array($settings) ? $settings : throw new \RuntimeException('The extension\'s stored settings are not an object');
    }

    /** @return list<string> */
    private function secretsSet(Manifest $manifest, int $installationId, int $now): array
    {
        $set = [];
        foreach ($manifest->settings as $setting) {
            if (
                $setting['kind'] === 'secret'
                && $this->secretStore()->marker($this->userId, Settings::secretName($installationId, $setting['name']), $now) !== null
            ) {
                $set[] = $setting['name'];
            }
        }

        return $set;
    }

    /** @return list<string> the settings with a stored secret, whichever version declared them */
    private function storedSecrets(int $installationId): array
    {
        $prefix = Settings::secretName($installationId, '');

        return array_map(
            static fn (string $name): string => substr($name, strlen($prefix)),
            $this->secretStore()->names($this->userId, $prefix)
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{on_uninstall: string, confirmed: bool, note: string}
     */
    private function servicePolicy(array $row, ?Manifest $manifest): array
    {
        if ($manifest === null) {
            return ['on_uninstall' => 'unknown', 'confirmed' => false, 'note' => 'this version cannot read the manifest, so its'
                . ' service is not told; ask the publisher about its records'];
        }
        $note = match (true) {
            $row['status'] === ExtensionStore::INSTALLED => 'the extension was never activated, so its service was given nothing',
            $manifest->url('uninstall_path') === null => 'the extension declares no uninstall path, so its service is not told',
            $row['status'] === ExtensionStore::INACTIVE => 'the extension is deactivated, so its service is not told; activate it first for'
                . ' a confirmed uninstall',
            default => 'the service is told, and must confirm',
        };

        return ['on_uninstall' => $manifest->onUninstall, 'confirmed' => false, 'note' => $note];
    }

    private function secretStore(): IntegrationSecretStore
    {
        return $this->secrets ?? new IntegrationSecretStore($this->conn);
    }
}
