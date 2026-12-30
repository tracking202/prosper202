<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * An extension's manifest: what it is, where its service is, and what it
 * asks for. parse() reads the exact text that was signed and refuses
 * anything it does not know, naming each field; schemas/
 * extension-manifest.v1.schema.json describes the same shape for editors.
 *
 * Structure only, so a stored manifest reads the same on every install:
 * whether this core can run it is Compatibility's, and whether its URL may
 * be reached is asked where it is installed and again at each request.
 */
final readonly class Manifest
{
    public const int FORMAT = 1;
    public const int MAX_BYTES = 65536;
    public const string RUNTIME = 'remote-service';

    /** What an uninstall does with the records the extension keeps in its own service. */
    public const array DATA_POLICIES = ['delete', 'retain'];

    public const array SETTING_KINDS = ['string', 'integer', 'boolean', 'choice', 'secret'];

    /** Longest secret setting: what the sealed column holds. */
    public const int MAX_SECRET_BYTES = 1000;
    public const int MAX_STRING_CHARS = 500;

    private const string ID = '/^[a-z][a-z0-9-]*(?:\.[a-z0-9][a-z0-9-]*){1,7}$/D';
    private const string PATH = '#^/[A-Za-z0-9._~/-]{0,199}$#D';
    private const string SETTING_NAME = '/^[a-z][a-z0-9_]{0,39}$/D';
    private const string FEATURE = '/^[a-z][a-z0-9_]{0,63}$/D';
    private const string ORIGIN = '#^https://([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::(443|8443))?$#D';
    private const array RUNTIME_PATHS = ['events_path', 'health_path', 'migrate_path', 'uninstall_path'];

    /**
     * @param list<string> $features
     * @param list<string> $permissions
     * @param list<string> $events the names events are queued by
     * @param list<array{slot: string, title: string, path: string, version: int, height: int}> $ui
     * @param list<array{name: string, title: string, kind: string, required: bool, default: string|int|bool|null, choices: list<string>}> $settings
     * @param array{events_path: ?string, health_path: ?string, migrate_path: ?string, uninstall_path: ?string} $paths
     */
    private function __construct(
        public string $id,
        public string $name,
        public string $publisher,
        public string $version,
        public string $description,
        public string $extensionApi,
        public string $origin,
        public array $paths,
        public string $coreApi,
        public array $features,
        public array $permissions,
        public array $events,
        public array $ui,
        public array $settings,
        public int $requestsPerMinute,
        public bool $migrationsReversible,
        public string $onUninstall,
        public string $dataDescription,
    ) {
    }

    /** @throws ExtensionProblem naming every field that is wrong */
    public static function parse(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw self::refusal(['manifest' => 'is larger than ' . self::MAX_BYTES . ' bytes']);
        }
        try {
            $data = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw self::refusal(['manifest' => 'is not JSON: ' . $e->getMessage()]);
        }
        if (!$data instanceof \stdClass) {
            throw self::refusal(['manifest' => 'must be a JSON object']);
        }
        $read = new ManifestReader($data, 'manifest', [
            'manifest_version', 'id', 'name', 'publisher', 'version', 'description', 'extension_api', 'runtime',
            'requires', 'permissions', 'events', 'ui', 'settings', 'limits', 'migrations', 'data', '$schema',
        ]);

        if ($read->integer('manifest_version', self::FORMAT, self::FORMAT) === null) {
            $read->errors['manifest.manifest_version'] = 'must be ' . self::FORMAT;
        }
        $id = $read->text('id', 80, self::ID, 'a reverse-DNS name in lower case, such as com.example.analytics') ?? '';
        $name = $read->text('name', 80) ?? '';
        $publisher = $read->text('publisher', 80) ?? '';
        $version = $read->text('version', 32) ?? '';
        if ($version !== '' && !Version::isVersion($version)) {
            $read->errors['manifest.version'] = 'must be a semantic version such as 1.4.0 or 2.0.0-beta.1';
        }
        $range = $read->text('extension_api', 16) ?? '';
        if ($range !== '' && !Version::isRange($range)) {
            $read->errors['manifest.extension_api'] = 'must be ^major.minor, ~major.minor or major.minor, such as ^1.0';
        }
        $description = $read->text('description', 500, null, '', false) ?? '';

        [$origin, $paths] = self::runtime($read);

        $requires = $read->object('requires', ['core_api', 'features'], true);
        $coreApi = $requires?->text('core_api', 16, '/^v[0-9]{1,3}$/D', 'an API version such as v3') ?? '';
        $features = $requires?->texts('features', 32, 64, self::FEATURE, 'a feature name of GET /capabilities') ?? [];

        $permissions = $read->texts('permissions', 40, 40);
        foreach ($permissions as $i => $permission) {
            $problem = ExtensionApi::permissionProblem($permission);
            if ($problem !== null) {
                $read->errors['manifest.permissions.' . $i] = $problem;
            }
        }
        $events = self::events($read, $permissions, $paths['events_path']);
        $ui = self::ui($read);
        $settings = self::settings($read);

        $limits = $read->object('limits', ['requests_per_minute'], false);
        $requests = $limits?->integer('requests_per_minute', 1, ExtensionApi::MAX_REQUESTS_PER_MINUTE, false)
            ?? ExtensionApi::DEFAULT_REQUESTS_PER_MINUTE;

        $migrations = $read->object('migrations', ['reversible'], false);
        $reversible = $migrations?->flag('reversible', false) ?? false;

        $data = $read->object('data', ['on_uninstall', 'description'], true);
        $onUninstall = $data?->text('on_uninstall', 16) ?? '';
        if ($onUninstall !== '' && !in_array($onUninstall, self::DATA_POLICIES, true)) {
            $read->errors['manifest.data.on_uninstall'] = 'must be one of: ' . implode(', ', self::DATA_POLICIES);
        }
        $dataDescription = $data?->text('description', 500) ?? '';

        if ($read->errors !== []) {
            throw self::refusal($read->errors);
        }

        return new self(
            $id,
            $name,
            $publisher,
            $version,
            $description,
            $range,
            $origin,
            $paths,
            $coreApi,
            $features,
            $permissions,
            $events,
            $ui,
            $settings,
            $requests,
            $reversible,
            $onUninstall,
            $dataDescription,
        );
    }

    public static function isId(string $id): bool
    {
        return strlen($id) <= 80 && preg_match(self::ID, $id) === 1;
    }

    /** The full URL of one of the runtime's paths, or null when the manifest names none. */
    public function url(string $path): ?string
    {
        if (!array_key_exists($path, $this->paths)) {
            throw new \LogicException('no runtime path is called ' . $path);
        }

        return $this->paths[$path] === null ? null : $this->origin . $this->paths[$path];
    }

    /** @return array{slot: string, title: string, path: string, version: int, height: int}|null */
    public function slot(string $slot): ?array
    {
        foreach ($this->ui as $ui) {
            if ($ui['slot'] === $slot) {
                return $ui;
            }
        }

        return null;
    }

    /**
     * What a person approves, as the API and the page show it.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'publisher' => $this->publisher,
            'version' => $this->version,
            'description' => $this->description,
            'extension_api' => $this->extensionApi,
            'service' => $this->origin,
            'requires' => ['core_api' => $this->coreApi, 'features' => $this->features],
            'permissions' => $this->permissions,
            'events' => $this->events,
            'slots' => $this->ui,
            'settings' => $this->settings,
            'limits' => ['requests_per_minute' => $this->requestsPerMinute],
            'migrations' => ['hook' => $this->paths['migrate_path'] !== null, 'reversible' => $this->migrationsReversible],
            'data' => ['on_uninstall' => $this->onUninstall, 'description' => $this->dataDescription],
        ];
    }

    /** @return array{string, array{events_path: ?string, health_path: ?string, migrate_path: ?string, uninstall_path: ?string}} */
    private static function runtime(ManifestReader $read): array
    {
        $paths = array_fill_keys(self::RUNTIME_PATHS, null);
        $runtime = $read->object('runtime', ['type', 'base_url', ...self::RUNTIME_PATHS], true);
        if ($runtime === null) {
            return ['', $paths];
        }
        $type = $runtime->text('type', 32);
        if ($type !== null && $type !== self::RUNTIME) {
            $read->errors['manifest.runtime.type'] = 'must be ' . self::RUNTIME . ': an extension runs in its own service,'
                . ' and none of its code runs in Prosper202';
        }
        $origin = $runtime->text(
            'base_url',
            300,
            self::ORIGIN,
            'an https origin in lower case with no path, on port 443 or 8443, such as https://analytics.example.com'
        ) ?? '';
        // The form a browser gives an origin, which the bridge compares with.
        if (str_ends_with($origin, ':443')) {
            $origin = substr($origin, 0, -4);
        }
        foreach (self::RUNTIME_PATHS as $path) {
            $paths[$path] = $runtime->text($path, 200, self::PATH, 'a path starting with /', false);
        }

        return [$origin, $paths];
    }

    /**
     * @param list<string> $permissions
     * @return list<string>
     */
    private static function events(ManifestReader $read, array $permissions, ?string $eventsPath): array
    {
        $events = [];
        foreach ($read->texts('events', 40, 100) as $i => $named) {
            $event = ExtensionApi::eventName($named);
            if ($event === null) {
                $read->errors['manifest.events.' . $i] = 'is not an event this install sends; it sends '
                    . implode(', ', array_keys(ExtensionApi::EVENT_SCOPES));
                continue;
            }
            $scope = ExtensionApi::EVENT_SCOPES[$event];
            if (!\Api\V3\Auth::scopesSatisfy($permissions, $scope)) {
                $read->errors['manifest.events.' . $i] = 'needs the permission ' . $scope . ', which the manifest does not ask for';
                continue;
            }
            if (in_array($event, $events, true)) {
                $read->errors['manifest.events.' . $i] = 'is listed twice';
                continue;
            }
            $events[] = $event;
        }
        if ($events !== [] && $eventsPath === null) {
            $read->errors['manifest.runtime.events_path'] = 'is required when the manifest names events';
        }

        return $events;
    }

    /** @return list<array{slot: string, title: string, path: string, version: int, height: int}> */
    private static function ui(ManifestReader $read): array
    {
        $ui = [];
        $seen = [];
        foreach ($read->objects('ui', 10, ['slot', 'title', 'path', 'version', 'height']) as $i => $entry) {
            // A slot this core does not have is Compatibility's: a manifest written for a later core still reads.
            $slot = $entry->text('slot', 64, '/^[a-z]+(?:\.[a-z]+)+$/D', 'a slot name such as navigation.extensions') ?? '';
            if ($slot !== '' && isset($seen[$slot])) {
                $read->errors['manifest.ui.' . $i . '.slot'] = 'is listed twice';
            }
            $seen[$slot] = true;
            $ui[] = [
                'slot' => $slot,
                'title' => $entry->text('title', 60) ?? '',
                'path' => $entry->text('path', 200, self::PATH, 'a path starting with /') ?? '',
                'version' => $entry->integer('version', 1, 99, false) ?? ExtensionApi::SLOT_VERSION,
                'height' => $entry->integer('height', 80, 2000, false) ?? 320,
            ];
        }

        return $ui;
    }

    /** @return list<array{name: string, title: string, kind: string, required: bool, default: string|int|bool|null, choices: list<string>}> */
    private static function settings(ManifestReader $read): array
    {
        $settings = [];
        $seen = [];
        $keys = ['name', 'title', 'kind', 'required', 'default', 'choices'];
        foreach ($read->objects('settings', 40, $keys) as $i => $entry) {
            $at = 'manifest.settings.' . $i;
            $name = $entry->text('name', 40, self::SETTING_NAME, 'lower-case letters, digits and _, starting with a letter') ?? '';
            if ($name !== '' && isset($seen[$name])) {
                $read->errors[$at . '.name'] = 'is listed twice';
            }
            $seen[$name] = true;
            $kind = $entry->text('kind', 16) ?? '';
            if ($kind !== '' && !in_array($kind, self::SETTING_KINDS, true)) {
                $read->errors[$at . '.kind'] = 'must be one of: ' . implode(', ', self::SETTING_KINDS);
            }
            $choices = $entry->texts('choices', 50, 100);
            if (($kind === 'choice') !== ($choices !== [])) {
                $read->errors[$at . '.choices'] = 'is a list of the values allowed, for a setting of kind choice only';
            }
            $setting = [
                'name' => $name,
                'title' => $entry->text('title', 80) ?? '',
                'kind' => $kind,
                'required' => $entry->flag('required', false),
                'default' => null,
                'choices' => $choices,
            ];
            if ($entry->has('default')) {
                $default = $entry->raw('default');
                $problem = $kind === 'secret' ? 'a secret has no default' : Settings::problem($setting, $default);
                if ($problem !== null) {
                    $read->errors[$at . '.default'] = $problem;
                } elseif (is_string($default) || is_int($default) || is_bool($default)) {
                    $setting['default'] = $default;
                }
            }
            $settings[] = $setting;
        }

        return $settings;
    }

    /** @param array<string, string> $errors */
    private static function refusal(array $errors): ExtensionProblem
    {
        return ExtensionProblem::invalid('The manifest cannot be used', $errors);
    }
}
