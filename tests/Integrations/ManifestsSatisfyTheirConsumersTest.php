<?php

declare(strict_types=1);

namespace Tests\Integrations;

use Api\V3\Controllers\StagedChangesController;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Tables\UserTables;
use Prosper202\InboundLog\Redactor;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Registry;
use Prosper202\Integrations\Secret;
use Prosper202\User\ServedPreferences;
use Tests\Support\FakeMysqliConnection;
use Tests\Support\SourceScan;

/**
 * What a manifest names is there: its script, adapter, column, icon and docs
 * section. And its secret is served, staged and announced nowhere.
 */
final class ManifestsSatisfyTheirConsumersTest extends TestCase
{
    /**
     * Every field a secret could be read from or staged under before there was a registry: written
     * out, so an integration that leaves the registry does not take its redaction with it.
     */
    private const SECRETS_BEFORE = [
        'cb_key', 'ipqs_api_key', 'jvzoo_ipn_secret_key', 'zaxaa_api_signature', 'paykickstart_ipn_secret_keys',
        'shopify_webhook_secret', 'user_slack_incoming_webhook', 'revcontent_user_id', 'revcontent_user_secret',
        'lpo_site_key', 'lpo_bridge_config',
    ];

    /** @return array<string, array{0: Manifest}> */
    public static function manifests(): array
    {
        return array_map(static fn (Manifest $m): array => [$m], Registry::all());
    }

    /** @dataProvider manifests */
    public function testItsPageCardAndDocsAreThere(Manifest $manifest): void
    {
        $root = SourceScan::repoRoot();
        $guide = (string) file_get_contents($root . '/documentation/tutorials-and-guides/09-3rd-party-integrations.md');
        preg_match_all('/^#{2,3} (.+)$/m', $guide, $headings);
        $anchors = array_map(
            static fn (string $h): string => str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower($h))),
            $headings[1]
        );
        self::assertContains($manifest->docs, $anchors, 'no section of the integrations guide has this anchor');

        if ($manifest->card === null) {
            $page = (string) file_get_contents($root . '/202-account/api-integrations.php');
            self::assertTrue(str_contains($page, ' id="' . $manifest->id . '">'),
                'it has no Card, and Account › API integrations has no card of its own for it');
            self::assertTrue(str_contains($page, "Registry::get('" . $manifest->id . "')"), 'its own card does not read its manifest');

            return;
        }
        self::assertNotSame('', $manifest->card->description);
        if ($manifest->card->icon !== null) {
            self::assertFileExists($root . '/202-img/icons/integrations/' . $manifest->card->icon);
        }
        if ($manifest->card->help !== '') {
            $help = (string) file_get_contents($root . '/202-config/functions-tracking202.php');
            self::assertTrue(str_contains($help, "case '" . $manifest->card->help . "':"), 'showHelpUrl() has no such article');
        }
    }

    /** @dataProvider manifests */
    public function testItsSecretIsStoredWhereItSays(Manifest $manifest): void
    {
        $sql = UserTables::usersPref()->createStatement;
        $columns = static fn (string $name): bool => preg_match('/^\s*`' . $name . '`\s/m', $sql) === 1;
        self::assertTrue($columns('user_id'), 'the columns could not be read');
        self::assertSame(!$manifest->secret->isSealed(), $columns($manifest->secret->name), 'a column, or the sealed store');
        if ($manifest->secret->verifiedColumn !== null) {
            self::assertTrue($columns($manifest->secret->verifiedColumn));
            self::assertFalse($manifest->secret->isSealed(), 'only a secret in a column resets a verified flag');
        }
    }

    /** @dataProvider manifests */
    public function testARefusedSecretIsNotRepeated(Manifest $manifest): void
    {
        $secret = $manifest->secret;
        self::assertSame('', $secret->parse(''), 'an empty one removes it');
        $refused = [str_repeat('q7', 2000), "q7q7q7q7q7q7q7q7\x07q7"];
        foreach ($refused as $i => $value) {
            try {
                $secret->parse($value);
                self::assertSame(1, $i, 'a secret of 4000 characters was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('q7q7', $e->getMessage());
            }
        }
        if ($secret->maxLength !== null) {
            self::assertSame(1, preg_match('/\b' . $secret->maxLength . '\b/', $secret->rule), 'the docs\' rule says its length');
        }
    }

    /** @dataProvider manifests */
    public function testItsNotificationsHaveAScriptAndAnAdapter(Manifest $manifest): void
    {
        $inbound = $manifest->inbound;
        if ($inbound === null) {
            self::assertNull(ConversionSource::tryFrom($manifest->id), 'the ledger has its conversions, so it is inbound');

            return;
        }
        $adapter = $inbound->adapter(new FakeMysqliConnection());
        self::assertSame($inbound->source, $adapter->source());
        self::assertSame($manifest->name, $adapter->name());
        self::assertSame($manifest->name, $inbound->source->label());
        self::assertNotContains($adapter->signatureField(), $inbound->loggedFields, 'the inbound log would keep the signature');
        $keys = [];
        foreach ($inbound->endpoints as $endpoint) {
            $keys[] = $endpoint->key;
            $script = SourceScan::repoRoot() . '/' . $endpoint->script;
            self::assertFileExists($script);
            self::assertStringContainsString((new \ReflectionClass($adapter))->getShortName(), (string) file_get_contents($script),
                'the script does not answer with its adapter');
        }
        self::assertSame($keys, array_unique($keys));
    }

    /** Every payment source of the ledger is an integration, and so has a manifest. */
    public function testEveryPaymentSourceHasAManifest(): void
    {
        $adapters = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match('/^(?:final |readonly )*class (\w+)[^{]*\bimplements\b[^{]*\bProviderAdapter\b/m', $source, $m) === 1) {
                $adapters[] = $m[1];
            }
        }
        $registered = [];
        foreach (Registry::inbound() as $manifest) {
            $adapter = $manifest->inbound?->adapter(new FakeMysqliConnection());
            $registered[] = $adapter === null ? '' : (new \ReflectionClass($adapter))->getShortName();
        }
        sort($adapters);
        sort($registered);
        self::assertSame($registered, $adapters, 'an adapter no manifest names, or two manifests naming one');
    }

    public function testNoSecretIsServedStagedOrAnnounced(): void
    {
        $names = array_unique([...self::SECRETS_BEFORE, ...array_keys(Registry::secrets())]);
        $isSecret = new \ReflectionMethod(StagedChangesController::class, 'isSecretKeyName');
        foreach ($names as $name) {
            $value = 'q7-' . $name;
            self::assertSame([$name => ['stored' => true]], ServedPreferences::serve([$name => $value]), $name);
            self::assertTrue($isSecret->invoke(null, $name), $name . ' could be staged, and shown to every reviewer');
            self::assertStringNotContainsString($value, (string) json_encode(StagedChangesController::redactSecrets(['a' => [$name => $value]])));
            foreach ([...array_keys(Registry::all()), 'pb', 'gpb', 'px', 'gpx', 'upx'] as $endpoint) {
                self::assertSame([$name => Redactor::REDACTED], Redactor::fields([$name => $value], $endpoint), $endpoint);
            }
        }
        foreach (Registry::secrets() as $secret) {
            $notice = Registry::slackNotice($secret->changedEvent());
            self::assertIsString($notice);
            self::assertDoesNotMatchRegularExpression('/#\[(?!user\])/', $notice, 'a notice names who, and never the value');
        }
    }

    /** A made-up one, sealed and held to no rule of its own, meets the default rule. */
    public function testASecretOfNoRuleIsTrimmedAndBounded(): void
    {
        $secret = new Secret(name: 'example_api_key', label: 'Example key', help: 'Example key');
        self::assertTrue($secret->isSealed());
        self::assertSame('abc', $secret->parse("  abc\n"));
        self::assertSame(str_repeat('a', 250), $secret->parse(str_repeat('a', 250)));
        $this->expectExceptionMessage('At most 250 characters');
        $secret->parse(str_repeat('a', 251));
    }
}
