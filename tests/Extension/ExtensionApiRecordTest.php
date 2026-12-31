<?php

declare(strict_types=1);

namespace Tests\Extension;

use PHPUnit\Framework\TestCase;
use Prosper202\Extension\ExtensionApi;
use Prosper202\Extension\Manifest;
use Prosper202\Ltv\MysqlWebhookRepository;
use Tests\Schema\InterfaceSchemasMatchCodeTest;
use Tests\Support\JsonSchema;

/**
 * Everything the record of extension API 1 offers is still offered. The
 * bodies the server sends are held to it where the real writes are run:
 * EventsCommitWithTheirWriteIntegrationTest, ExtensionLifecycleIntegrationTest
 * and UiSlotsTest; the alerts' through the schema they answer to.
 */
final class ExtensionApiRecordTest extends TestCase
{
    public function testThisCoreStillOffersEverythingTheRecordDoes(): void
    {
        $record = ExtensionApiRecord::read();
        [$major] = explode('.', ExtensionApi::VERSION);
        self::assertStringStartsWith(
            $major . '.',
            $record['extension_api'],
            'a new major has a record of its own, and this one is kept for the installs that run it'
        );
        self::assertTrue(version_compare(ExtensionApi::VERSION, $record['extension_api'], '>='));
        self::assertSame(ExtensionApi::CORE_API, $record['core_api']);
        foreach ($record['slots'] as $slot => $versions) {
            self::assertSame([], array_diff($versions, ExtensionApi::SLOTS[$slot] ?? []), $slot);
        }
        self::assertSame([], array_values(array_diff($record['permissions'], ExtensionApi::OFFERED_AREAS)));
        self::assertGreaterThanOrEqual(
            $record['requests_per_minute']['default'],
            ExtensionApi::DEFAULT_REQUESTS_PER_MINUTE
        );
        self::assertGreaterThanOrEqual($record['requests_per_minute']['most'], ExtensionApi::MAX_REQUESTS_PER_MINUTE);
        foreach ($record['events'] as $event => $recorded) {
            self::assertSame($event, ExtensionApi::eventName($event . '.v1'));
            self::assertSame(
                $recorded['permission'],
                ExtensionApi::EVENT_SCOPES[$event],
                $event . ' asks for another permission than it did'
            );
        }
    }

    /** What is added is recorded with it, or the certification does not send it and nothing holds it. */
    public function testTheRecordHasEverythingThisCoreOffers(): void
    {
        $record = ExtensionApiRecord::read();
        self::assertSame(ExtensionApi::VERSION, $record['extension_api']);
        self::assertSame(ExtensionApi::SLOTS, $record['slots']);
        self::assertSame(ExtensionApi::OFFERED_AREAS, $record['permissions']);
        self::assertSame(
            ['default' => ExtensionApi::DEFAULT_REQUESTS_PER_MINUTE, 'most' => ExtensionApi::MAX_REQUESTS_PER_MINUTE],
            $record['requests_per_minute']
        );
        self::assertEqualsCanonicalizing(array_keys(ExtensionApi::EVENT_SCOPES), array_keys($record['events']));
    }

    /** @dataProvider events */
    public function testAnExampleIsAMessageTheServerCouldSend(string $event): void
    {
        $data = ExtensionApiRecord::read()['events'][$event]['data'];
        $envelope = MysqlWebhookRepository::envelope($event, $data, 1798020000, 'msg_' . str_repeat('a', 32));
        InterfaceSchemasMatchCodeTest::assertAnswers('webhook-event', $envelope);
        if (!str_starts_with($event, 'alert.')) {
            return;
        }
        // Real alerts are held to the schema (MoneyLossAlertsIntegrationTest), so what it requires is always sent.
        $schema = JsonSchema::decodeFile(dirname(__DIR__, 2) . '/schemas/current/webhook-event.schema.json');
        $kind = $schema->{'$defs'}->{substr($event, 6)};
        self::assertSame(
            [],
            array_values(array_diff(array_keys($data), $kind->required)),
            $event . ' records a field that is not always sent'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function events(): iterable
    {
        foreach (array_keys(ExtensionApiRecord::read()['events']) as $event) {
            yield $event => [$event];
        }
    }

    public function testAHookGoesToAPathTheManifestHas(): void
    {
        $manifest = Manifest::parse(ManifestFixture::json());
        foreach (ExtensionApiRecord::read()['hooks'] as $hook => $recorded) {
            self::assertNotNull($manifest->url($recorded['path']), $hook);
        }
    }

    public function testAFieldThatIsGoneOrOfAnotherTypeIsNamed(): void
    {
        $was = [
            'id' => 1,
            'amount' => 2.5,
            'name' => 'x',
            'none' => null,
            'in' => ['a' => 1],
            'list' => ['x'],
            'open' => [],
        ];
        self::assertSame(
            [],
            ExtensionApiRecord::missing($was, ['amount' => 2, 'new' => true, 'none' => 'now'] + $was, 'm')
        );
        self::assertSame([], ExtensionApiRecord::missing($was, ['list' => []] + $was, 'm'));
        $broken = [
            'm.id was int and is string' => ['id' => '1'],
            'm.name was string and is null' => ['name' => null],
            'm.in.a is gone' => ['in' => ['b' => 1]],
            'm.in was an object and is not' => ['in' => [1]],
            'm.list was a list and is not' => ['list' => 'x'],
            'm.list[0] was string and is int' => ['list' => [1]],
        ];
        foreach ($broken as $says => $change) {
            self::assertSame([$says], ExtensionApiRecord::missing($was, $change + $was, 'm'));
        }
        self::assertSame(['m.none is gone'], ExtensionApiRecord::missing(['none' => null], [], 'm'));
    }
}
