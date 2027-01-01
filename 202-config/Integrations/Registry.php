<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use LogicException;
use Prosper202\Conversion\Ledger\ConversionSource;
use RuntimeException;

/**
 * Every integration, from the classes in Providers/ and nowhere else: the
 * page, GET /system/integrations, the preferences, the redaction, the inbound
 * log, the Slack notices, the ledger's names, the PHP CLI, and (through
 * scripts/generate-integrations.php) the Go CLI and the docs read it.
 */
final class Registry
{
    /** @var array<string, Manifest>|null */
    private static ?array $all = null;

    private function __construct()
    {
    }

    /** @return array<string, Manifest> by id, in its order */
    public static function all(): array
    {
        return self::$all ??= self::read(__DIR__ . '/Providers', __NAMESPACE__ . '\\Providers\\');
    }

    /** @return array<string, Manifest> the ones whose provider notifies this install */
    public static function inbound(): array
    {
        return array_filter(self::all(), static fn (Manifest $m): bool => $m->inbound !== null);
    }

    /** @return list<string> the ones whose notifications in another currency are held */
    public static function holding(): array
    {
        return array_keys(array_filter(
            self::all(),
            static fn (Manifest $m): bool => $m->inbound !== null && $m->inbound->holdsOtherCurrencies
        ));
    }

    public static function find(string $id): ?Manifest
    {
        return self::all()[$id] ?? null;
    }

    public static function get(string $id): Manifest
    {
        return self::find($id) ?? throw new LogicException('no integration is named ' . $id);
    }

    public static function ofSource(ConversionSource $source): ?Manifest
    {
        $manifest = self::find($source->value);

        return $manifest?->inbound === null ? null : $manifest;
    }

    /** @return array<string, Secret> by name; $storage null for every one */
    public static function secrets(?SecretStorage $storage = null): array
    {
        $secrets = [];
        foreach (self::all() as $manifest) {
            if ($storage === null || $manifest->secret->storage === $storage) {
                $secrets[$manifest->secret->name] = $manifest->secret;
            }
        }

        return $secrets;
    }

    /** The Slack notice an integration's event sends, or null for an event of none. */
    public static function slackNotice(string $event): ?string
    {
        foreach (self::all() as $manifest) {
            if ($event === $manifest->secret->changedEvent()) {
                return $manifest->secret->changedNotice();
            }
            if ($manifest->secret->verifiedColumn !== null && $event === $manifest->secret->name . '_verified') {
                return 'Your ' . $manifest->name . ' Notification URL has been verified';
            }
        }

        return null;
    }

    /**
     * @return array<string, Manifest>
     * @throws RuntimeException when the folder cannot be read: no integration is not an answer
     */
    private static function read(string $folder, string $namespace): array
    {
        $files = is_dir($folder) ? scandir($folder) : false;
        $all = [];
        foreach ($files === false ? [] : $files as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $class = $namespace . substr($file, 0, -4);
            if (!is_subclass_of($class, Provider::class)) {
                throw new LogicException($file . ' in ' . $folder . ' is not a ' . Provider::class);
            }
            $manifest = $class::manifest();
            foreach ($all as $other) {
                if ($other->id === $manifest->id || $other->secret->name === $manifest->secret->name) {
                    throw new LogicException($file . ' has the id or the secret of ' . $other->id);
                }
            }
            $all[$manifest->id] = $manifest;
        }
        if ($all === []) {
            throw new RuntimeException('The integrations could not be read from ' . $folder);
        }
        ksort($all, SORT_STRING);

        return $all;
    }
}
