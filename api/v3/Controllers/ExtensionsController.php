<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\RequestFlag;
use Prosper202\Database\Connection;
use Prosper202\Extension\ExtensionCaller;
use Prosper202\Extension\ExtensionLifecycle;
use Prosper202\Extension\ExtensionProblem;
use Prosper202\Extension\ExtensionStore;
use Prosper202\Extension\Manifest;
use Prosper202\Extension\Settings;
use Prosper202\Security\IntegrationSecretStore;

/**
 * /extensions: the account's extensions and their lifecycle
 * (Prosper202\Extension\ExtensionLifecycle). Account › Extensions runs these
 * same methods. $userId is the account; $auth is whoever asks, which for an
 * applied staged change is the person who applied it.
 */
final class ExtensionsController
{
    private const array PACKAGE_KEYS = ['manifest', 'signature', 'public_key', 'trust_publisher_key', 'acknowledge_unsigned', 'grant'];
    private const array VALIDATE_KEYS = ['manifest', 'signature', 'public_key'];

    private readonly Connection $conn;
    private readonly ExtensionLifecycle $lifecycle;
    private readonly ExtensionStore $store;

    /** @param array<string, bool>|null $features null asks CapabilitiesController */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly Auth $auth,
        string $via = 'api',
        ?ExtensionCaller $caller = null,
        ?array $features = null
    ) {
        $this->conn = new Connection($db);
        $this->store = new ExtensionStore($this->conn);
        $this->lifecycle = new ExtensionLifecycle(
            $this->conn,
            $userId,
            $features ?? (new CapabilitiesController($db, $userId))->featureSwitches(),
            static fn (string $scope): bool => $auth->coversScopeToken($scope),
            $via,
            $caller
        );
    }

    /** @return array{data: list<array<string, mixed>>} */
    public function list(): array
    {
        return $this->answer(fn (): array => ['data' => array_map(
            fn (array $row): array => $this->lifecycle->view($row, time()),
            $this->store->all($this->userId)
        )]);
    }

    /** @return array{data: array<string, mixed>} */
    public function get(string $id): array
    {
        return $this->answer(function () use ($id): array {
            $row = $this->store->get($this->userId, $id);

            return ['data' => $this->lifecycle->view($row, time()) + [
                'versions' => $this->store->versions($this->userId, (int) $row['installation_id']),
                'log' => $this->store->events($this->userId, $id),
            ]];
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function validate(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::VALIDATE_KEYS, 'an extension to check');

        return $this->answer(fn (): array => ['data' => $this->lifecycle->validate(self::package($payload))]);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function install(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::PACKAGE_KEYS, 'an extension to install');
        $package = self::package($payload);

        return $this->answer(function () use ($package, $payload): array {
            $this->lifecycle->install($package, self::grant($payload), $this->auth->userId(), time());

            return $this->get(Manifest::parse($package['manifest'])->id);
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function upgrade(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::PACKAGE_KEYS, 'an extension version');
        $package = self::package($payload);

        return $this->answer(function () use ($id, $package, $payload): array {
            $this->lifecycle->upgrade($id, $package, self::grant($payload), $this->auth->userId(), time());

            return $this->get($id);
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function activate(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'an activation');

        return $this->answer(function () use ($id): array {
            $credentials = $this->lifecycle->activate($id, $this->auth->userId(), time());

            return ['data' => ['credentials' => $credentials] + $this->get($id)['data']];
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function deactivate(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a deactivation');

        return $this->answer(function () use ($id): array {
            $this->lifecycle->deactivate($id, $this->auth->userId(), time());

            return $this->get($id);
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function returnToPrevious(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a rollback');

        return $this->answer(function () use ($id): array {
            $this->lifecycle->returnToPrevious($id, $this->auth->userId(), time());

            return $this->get($id);
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function rotateCredentials(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a credentials change');

        return $this->answer(fn (): array => ['data' => [
            'credentials' => $this->lifecycle->rotate($id, $this->auth->userId(), time()),
        ] + $this->get($id)['data']]);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function configure(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['settings'], 'an extension\'s settings');
        $settings = $payload['settings'] ?? null;
        if (!is_array($settings) || $settings === [] || array_is_list($settings)) {
            throw new ValidationException('Invalid settings', ['settings' => 'is required: an object of setting names and values; null'
                . ' puts one back to its default or removes a secret']);
        }

        return $this->answer(function () use ($id, $settings): array {
            $this->lifecycle->configure($id, $settings, $this->auth->userId(), time());

            return $this->get($id);
        });
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function healthCheck(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a health check');

        return $this->answer(fn (): array => ['data' => $this->lifecycle->checkHealth($id, time())]);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function uninstall(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['force'], 'an uninstall');
        $force = RequestFlag::param($payload, 'force', false);

        return $this->answer(fn (): array => ['data' => [
            'id' => $id,
            'uninstalled' => true,
            'service_records' => $this->lifecycle->uninstall($id, $force, $this->auth->userId(), time()),
        ]]);
    }

    /** @return array{data: array<string, mixed>} */
    public function uninstallPreview(string $id): array
    {
        return $this->answer(fn (): array => ['data' => $this->lifecycle->uninstallPreview($id)]);
    }

    /**
     * What the extension itself needs, read with its own key: what it was
     * granted, and its settings with its secrets opened. Any other key is
     * refused, the account owner's among them.
     *
     * @return array{data: array<string, mixed>}
     */
    public function self(): array
    {
        $calling = $this->auth->extension();
        if ($calling === null) {
            throw new AuthException('This is read with an extension\'s own API key. Read an extension you installed at /extensions/{id}.', 403);
        }

        return $this->answer(function () use ($calling): array {
            $view = $this->lifecycle->view($this->store->get($this->userId, $calling->id), time());
            if ($view['manifest'] === null) {
                throw new ConflictException('This version of Prosper202 cannot read the extension\'s manifest');
            }
            $store = new IntegrationSecretStore($this->conn);
            $secrets = [];
            foreach ($view['manifest']['settings'] as $setting) {
                if ($setting['kind'] === 'secret') {
                    $opened = $store->open($this->userId, Settings::secretName($calling->installationId, $setting['name']), time());
                    $secrets[$setting['name']] = $opened?->current;
                }
            }

            return ['data' => [
                'id' => $calling->id,
                'installation_id' => $calling->installationId,
                'version' => $view['version'],
                'account_id' => $this->userId,
                'granted' => $view['granted'],
                'events_sent' => $view['events_sent'],
                'limits' => ['requests_per_minute' => $calling->requestsPerMinute],
                'settings' => $view['settings'],
                'secrets' => (object) $secrets,
            ]];
        });
    }

    /**
     * How the extension would stand after a proposed write (StagedChangeRecord).
     *
     * @param 'install'|'upgrade'|'deactivate'|'previous' $write previous is the rollback
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function planned(string $write, ?string $id, array $payload): array
    {
        $packaged = in_array($write, ['install', 'upgrade'], true);
        PayloadKeys::refuseUnknown($payload, $packaged ? self::PACKAGE_KEYS : [], 'an extension change');
        $package = $packaged ? self::package($payload) : null;
        $grant = $packaged ? self::grant($payload) : null;

        return $this->answer(fn (): array => ['data' => $this->lifecycle->planned($write, $id, $package, $grant)])['data'];
    }

    /**
     * What a proposal shows the person who approves it.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function stagePreview(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::PACKAGE_KEYS, 'an extension');

        return $this->answer(fn (): array => ['data' => $this->lifecycle->validate(self::package($payload))])['data']
            + ['grant' => self::grant($payload)];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{manifest: string, signature: ?string, public_key: ?string, trust_publisher_key: ?string, acknowledge_unsigned: bool}
     */
    private static function package(array $payload): array
    {
        $errors = [];
        $text = static function (string $key) use ($payload, &$errors): ?string {
            $value = $payload[$key] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                $errors[$key] = 'must be text';

                return null;
            }

            return $value;
        };
        $manifest = $text('manifest');
        if ($manifest === null) {
            $errors['manifest'] = 'is required: the manifest file\'s exact text, as a string. An object would lose the bytes that were signed';
        }
        $package = [
            'manifest' => (string) $manifest,
            'signature' => $text('signature'),
            'public_key' => $text('public_key'),
            'trust_publisher_key' => $text('trust_publisher_key'),
            'acknowledge_unsigned' => RequestFlag::param($payload, 'acknowledge_unsigned', false),
        ];
        PayloadKeys::refuse($errors);

        return $package;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>|null
     */
    private static function grant(array $payload): ?array
    {
        if (!isset($payload['grant'])) {
            return null;
        }
        PayloadKeys::refuse(PayloadKeys::valueListErrors(
            $payload,
            'grant',
            'permissions',
            static fn (mixed $scope): ?string => is_string($scope) ? null : 'must be a permission, such as reports:read'
        ));

        return array_values(array_unique($payload['grant']));
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function answer(callable $work): mixed
    {
        try {
            return $work();
        } catch (ExtensionProblem $e) {
            throw match ($e->kind) {
                ExtensionProblem::INVALID => new ValidationException($e->getMessage(), $e->fields),
                ExtensionProblem::NOT_FOUND => new NotFoundException($e->getMessage()),
                ExtensionProblem::SERVICE => new UpstreamUnavailableException($e->getMessage(), null, $e->details, $e),
                default => new ConflictException($e->getMessage(), $e->details, $e),
            };
        }
    }
}
