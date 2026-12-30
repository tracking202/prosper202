<?php

declare(strict_types=1);

namespace Tests\Extension;

/** Manifests, and signed ones, for the extension tests. */
final class ManifestFixture
{
    public const string ID = 'com.example.analytics';

    /**
     * A manifest that uses every part, with top-level fields replaced (null removes one).
     *
     * @param array<string, mixed> $changes
     */
    public static function json(array $changes = []): string
    {
        $manifest = array_replace([
            'manifest_version' => 1,
            'id' => self::ID,
            'name' => 'Partner Analytics',
            'publisher' => 'Example Hosting',
            'version' => '1.0.0',
            'extension_api' => '^1.0',
            'runtime' => [
                'type' => 'remote-service',
                'base_url' => 'https://analytics.example.com',
                'events_path' => '/events',
                'health_path' => '/health',
                'migrate_path' => '/migrate',
                'uninstall_path' => '/uninstall',
            ],
            'requires' => ['core_api' => 'v3', 'features' => ['learning']],
            'permissions' => ['reports:read', 'conversions:read', 'campaigns:stage'],
            'events' => ['conversion.recorded.v1'],
            'ui' => [
                ['slot' => 'navigation.extensions', 'title' => 'Partner Analytics', 'path' => '/ui/home'],
                ['slot' => 'campaign.sidebar', 'title' => 'Campaign notes', 'path' => '/ui/campaign', 'height' => 240],
            ],
            'settings' => [
                ['name' => 'region', 'title' => 'Region', 'kind' => 'choice', 'choices' => ['eu', 'us'], 'default' => 'eu'],
                ['name' => 'token', 'title' => 'Partner token', 'kind' => 'secret', 'required' => true],
            ],
            'limits' => ['requests_per_minute' => 120],
            'migrations' => ['reversible' => true],
            'data' => ['on_uninstall' => 'delete', 'description' => 'Daily totals per campaign'],
        ], $changes);

        return json_encode(array_filter($manifest, static fn (mixed $v): bool => $v !== null), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{manifest: string, signature: string, public_key: string}
     */
    public static function signed(string $manifest, string $keyPair): array
    {
        return [
            'manifest' => $manifest,
            'signature' => base64_encode(sodium_crypto_sign_detached($manifest, sodium_crypto_sign_secretkey($keyPair))),
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
        ];
    }
}
