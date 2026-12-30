<?php

declare(strict_types=1);

namespace Tests\Extension;

use Api\V3\Auth;
use PHPUnit\Framework\TestCase;
use Prosper202\Extension\Compatibility;
use Prosper202\Extension\ExtensionApi;
use Prosper202\Extension\ExtensionProblem;
use Prosper202\Extension\ExtensionStore;
use Prosper202\Extension\Manifest;
use Prosper202\Extension\ManifestSignature;
use Prosper202\Extension\Settings;
use Prosper202\Extension\Version;
use Prosper202\Ltv\MysqlWebhookRepository;

final class ManifestTest extends TestCase
{
    public function testAWholeManifestReads(): void
    {
        $manifest = Manifest::parse(ManifestFixture::json());

        self::assertSame(ManifestFixture::ID, $manifest->id);
        self::assertSame(['conversion.recorded'], $manifest->events, 'the queue\'s name, without the version');
        self::assertSame('https://analytics.example.com/events', $manifest->url('events_path'));
        self::assertSame(320, $manifest->slot('navigation.extensions')['height'] ?? null);
        self::assertNull($manifest->slot('reporting.tabs'));
        self::assertSame(120, $manifest->requestsPerMinute);
    }

    public function testPort443IsWrittenAsABrowserWritesTheOrigin(): void
    {
        $manifest = Manifest::parse(ManifestFixture::json([
            'runtime' => ['type' => 'remote-service', 'base_url' => 'https://a.example.com:443'], 'events' => null,
        ]));

        self::assertSame('https://a.example.com', $manifest->origin);
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $changes
     */
    public function testWhatIsWrongIsNamed(array $changes, string $field, string $says): void
    {
        try {
            Manifest::parse(ManifestFixture::json($changes));
        } catch (ExtensionProblem $e) {
            self::assertSame(ExtensionProblem::INVALID, $e->kind);
            self::assertSame([$field], array_keys($e->fields), 'only what the case broke is named');
            self::assertStringContainsString($says, $e->fields[$field]);

            return;
        }
        self::fail('the manifest was accepted');
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refused(): iterable
    {
        $runtime = json_decode(ManifestFixture::json(), true)['runtime'];
        yield 'an unknown field' => [['hooks' => []], 'manifest.hooks', 'is not a field'];
        yield 'an unknown field inside' => [['runtime' => ['command' => 'php x.php'] + $runtime], 'manifest.runtime.command', 'is not a field'];
        yield 'code to run here' => [['runtime' => ['type' => 'php'] + $runtime], 'manifest.runtime.type', 'none of its code runs in Prosper202'];
        yield 'another format' => [['manifest_version' => 2], 'manifest.manifest_version', 'must be 1'];
        yield 'a format as text' => [['manifest_version' => '1'], 'manifest.manifest_version', 'must be 1'];
        yield 'no publisher' => [['publisher' => null], 'manifest.publisher', 'is required'];
        yield 'an id with a capital' => [['id' => 'com.Example.x'], 'manifest.id', 'lower case'];
        yield 'an id of one part' => [['id' => 'analytics'], 'manifest.id', 'reverse-DNS'];
        yield 'a version in two parts' => [['version' => '1.0'], 'manifest.version', 'semantic version'];
        yield 'an open range' => [['extension_api' => '>=1.0'], 'manifest.extension_api', '^major.minor'];
        yield 'http' => [['runtime' => ['base_url' => 'http://a.example.com'] + $runtime], 'manifest.runtime.base_url', 'https origin'];
        yield 'a path in the origin' => [['runtime' => ['base_url' => 'https://a.example.com/x'] + $runtime], 'manifest.runtime.base_url', 'no path'];
        yield 'a user in the origin' => [['runtime' => ['base_url' => 'https://me@a.example.com'] + $runtime], 'manifest.runtime.base_url', 'https origin'];
        yield 'another port' => [['runtime' => ['base_url' => 'https://a.example.com:9000'] + $runtime], 'manifest.runtime.base_url', '443 or 8443'];
        yield 'a path that names a host' => [['runtime' => ['health_path' => 'https://b.example.com/'] + $runtime], 'manifest.runtime.health_path', 'starting with /'];
        yield 'every scope' => [['permissions' => ['*', 'conversions:read']], 'manifest.permissions.0', 'not an API scope of one area'];
        yield 'every area' => [['permissions' => ['write', 'conversions:read']], 'manifest.permissions.0', 'not an API scope of one area'];
        yield 'an area there is not' => [['permissions' => ['money:write', 'conversions:read']], 'manifest.permissions.0', 'not an API scope'];
        foreach (ExtensionApi::REFUSED_AREAS as $area) {
            yield 'the area ' . $area => [['permissions' => [$area . ':write', 'conversions:read']], 'manifest.permissions.0', 'is not given to extensions'];
        }
        yield 'an event there is not' => [['events' => ['click.recorded']], 'manifest.events.0', 'is not an event this install sends'];
        yield 'an event at a later version' => [['events' => ['conversion.recorded.v2']], 'manifest.events.0', 'is not an event this install sends'];
        yield 'an event twice' => [['events' => ['conversion.recorded', 'conversion.recorded.v1']], 'manifest.events.1', 'is listed twice'];
        yield 'an event beyond its permissions' => [['events' => ['customer.updated']], 'manifest.events.0', 'needs the permission ltv:read'];
        yield 'events and nowhere to send them' => [
            ['runtime' => array_diff_key($runtime, ['events_path' => 1])], 'manifest.runtime.events_path', 'is required when the manifest names events',
        ];
        yield 'a slot twice' => [
            ['ui' => array_fill(0, 2, ['slot' => 'reporting.tabs', 'title' => 'T', 'path' => '/'])], 'manifest.ui.1.slot', 'is listed twice',
        ];
        yield 'a title that reorders what is read' => [
            ['ui' => [['slot' => 'reporting.tabs', 'title' => "T\u{202E}x", 'path' => '/']]], 'manifest.ui.0.title', 'cannot be shown',
        ];
        yield 'a secret with a default' => [
            ['settings' => [['name' => 't', 'title' => 'T', 'kind' => 'secret', 'default' => 'x']]], 'manifest.settings.0.default', 'a secret has no default',
        ];
        yield 'a default that is not a choice' => [
            ['settings' => [['name' => 't', 'title' => 'T', 'kind' => 'choice', 'choices' => ['a'], 'default' => 'b']]],
            'manifest.settings.0.default', 'must be one of: a',
        ];
        yield 'too large a budget' => [['limits' => ['requests_per_minute' => 601]], 'manifest.limits.requests_per_minute', 'from 1 to 600'];
        yield 'no word on its data' => [['data' => null], 'manifest.data', 'is required'];
        yield 'another word on its data' => [['data' => ['on_uninstall' => 'sell', 'description' => 'x']], 'manifest.data.on_uninstall', 'must be one of: delete, retain'];
    }

    public function testTextThatIsNotAManifestIsRefused(): void
    {
        foreach (['', '[]', 'null', '{"a":', str_repeat(' ', Manifest::MAX_BYTES + 1)] as $text) {
            try {
                Manifest::parse($text);
                self::fail('accepted: ' . substr($text, 0, 20));
            } catch (ExtensionProblem $e) {
                self::assertSame(['manifest'], array_keys($e->fields));
            }
        }
    }

    public function testASignatureHoldsForTheExactTextAndKey(): void
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('a', 32));
        $other = sodium_crypto_sign_seed_keypair(str_repeat('b', 32));
        $package = ManifestFixture::signed(ManifestFixture::json(), $pair);
        ManifestSignature::verify($package['manifest'], $package['signature'], $package['public_key']);

        $otherKey = base64_encode(sodium_crypto_sign_publickey($other));
        foreach (
            [
            'one more space' => [$package['manifest'] . ' ', $package['signature'], $package['public_key'], 'signature'],
            'another key' => [$package['manifest'], $package['signature'], $otherKey, 'signature'],
            'a short signature' => [$package['manifest'], base64_encode('x'), $package['public_key'], 'signature'],
            'an empty signature' => [$package['manifest'], '', $package['public_key'], 'signature'],
            'a short key' => [$package['manifest'], $package['signature'], base64_encode('x'), 'public_key'],
            ] as $case => [$text, $signature, $key, $field]
        ) {
            try {
                ManifestSignature::verify($text, $signature, $key);
                self::fail($case . ' was accepted');
            } catch (ExtensionProblem $e) {
                self::assertSame([$field], array_keys($e->fields), $case);
            }
        }
    }

    public function testRangesHoldTheirOwnMajorOnly(): void
    {
        foreach (
            [
            ['1.0', '^1.0', true], ['1.4', '^1.2', true], ['1.1', '^1.2', false], ['2.0', '^1.0', false],
            ['1.10', '^1.9', true], ['1.2', '~1.2', true], ['1.3', '~1.2', false], ['1.2', '1.2', true], ['1.0', '*', false],
            ] as [$api, $range, $in]
        ) {
            self::assertSame($in, Version::inRange($api, $range), $api . ' in ' . $range);
        }
        self::assertTrue(Version::isNewer('1.10.0', '1.9.0'));
        self::assertTrue(Version::isNewer('1.0.0', '1.0.0-beta.1'));
        self::assertFalse(Version::isNewer('1.0.0', '1.0.0'));
    }

    public function testWhatAnInstallCannotRunIsListed(): void
    {
        $manifest = Manifest::parse(ManifestFixture::json());
        self::assertSame([], Compatibility::problems($manifest, ['learning' => true]));

        $problems = Compatibility::problems($manifest, [], '2.0', 'v4', ['navigation.extensions' => [2]]);
        self::assertCount(5, $problems, implode("\n", $problems));
    }

    public function testAGrantOfNothingIsNotFullAccessNorEveryEvent(): void
    {
        $scopes = \Api\V3\Auth::parseScopes(ExtensionStore::keyScope([]));
        foreach (\Api\V3\Auth::KNOWN_SCOPE_AREAS as $area) {
            foreach (['read', 'write', 'stage'] as $action) {
                self::assertFalse(\Api\V3\Auth::scopesSatisfy($scopes, $area . ':' . $action), $area . ':' . $action);
            }
        }
        $manifest = Manifest::parse(ManifestFixture::json());
        self::assertSame([], ExtensionStore::grantedEvents($manifest, ['reports:read']));
        self::assertSame(['conversion.recorded'], ExtensionStore::grantedEvents($manifest, ['conversions:read']));
        self::assertNotContains(ExtensionStore::NO_EVENTS, MysqlWebhookRepository::KNOWN_EVENTS);
    }

    public function testEveryEventNamesTheScopeItNeeds(): void
    {
        self::assertEqualsCanonicalizing(MysqlWebhookRepository::KNOWN_EVENTS, array_keys(ExtensionApi::EVENT_SCOPES));
    }

    public function testASettingIsReadStrictly(): void
    {
        $manifest = Manifest::parse(ManifestFixture::json());
        self::assertSame(
            ['values' => ['region' => 'us'], 'secrets' => ['token' => null]],
            Settings::changes($manifest, ['region' => 'us', 'token' => null])
        );
        try {
            Settings::changes($manifest, ['region' => 'mars', 'token' => 5, 'colour' => 'red']);
            self::fail('accepted');
        } catch (ExtensionProblem $e) {
            self::assertSame(['settings.region', 'settings.token', 'settings.colour'], array_keys($e->fields));
        }
        self::assertSame(['region' => 'eu'], Settings::effective($manifest, ['region' => 'gone']), 'a stored value that no longer fits reads as the default');
        self::assertSame(['token'], Settings::missing($manifest, [], []));
        self::assertSame([], Settings::missing($manifest, [], ['token']));
    }

    /** An area added to the API is refused to extensions until somebody says which it is. */
    public function testEveryAreaIsOfferedOrRefusedToExtensions(): void
    {
        $said = [...ExtensionApi::OFFERED_AREAS, ...ExtensionApi::REFUSED_AREAS];

        self::assertEqualsCanonicalizing(Auth::KNOWN_SCOPE_AREAS, $said);
        self::assertNotNull(ExtensionApi::permissionProblem('audit:read'));
        self::assertNull(ExtensionApi::permissionProblem('reports:read'));
    }
}
