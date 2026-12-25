<?php

declare(strict_types=1);

namespace Tests\Delivery;

use PHPUnit\Framework\TestCase;
use Prosper202\Delivery\DeliveryLog;

/** The delivery log's channels, as the CLI, the API's documentation and the page name them. */
final class DeliveryChannelsAgreeTest extends TestCase
{
    private static function read(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testTheGoCliTakesTheServersChannels(): void
    {
        self::assertSame(1, preg_match('/deliveryChannels\s*=\s*\[\]string\{([^}]*)\}/', self::read('go-cli/cmd/delivery.go'), $m));
        preg_match_all('/"([^"]+)"/', $m[1], $names);
        self::assertSame(DeliveryLog::CHANNELS, $names[1]);
        self::assertSame(1, preg_match('/deliveryEndpointPattern = regexp\.MustCompile\(`\^\(([a-z|]+)\)\$`\)/', self::read('go-cli/cmd/delivery.go'), $m));
        self::assertSame(array_keys(DeliveryLog::ENDPOINT), explode('|', $m[1]), 'the channels --endpoint-id narrows');
    }

    public function testTheDocumentationNamesEveryChannel(): void
    {
        $enum = 'enum: [' . implode(', ', DeliveryLog::CHANNELS) . ']';
        self::assertSame(4, substr_count(self::read('docs/openapi.yaml'), $enum), 'the list\'s filter and answer, the replay\'s path, and Delivery');
        self::assertStringContainsString('[--channel ' . implode('|', DeliveryLog::CHANNELS) . ']', self::read('docs/cli-agent.md'));
    }

    public function testThePageNamesAndLinksEveryChannel(): void
    {
        $page = self::read('tracking202/setup/outbound_log.php');
        foreach (['channels', 'channelPages'] as $list) {
            self::assertSame(1, preg_match('/\$' . $list . ' = \[(.*?)\];/s', $page, $m), $list);
            preg_match_all('/DeliveryLog::([A-Z]+) =>/', $m[1], $names);
            self::assertSame(DeliveryLog::CHANNELS, array_map(static fn (string $n): string => (string) constant(DeliveryLog::class . '::' . $n), $names[1]), $list);
        }
    }
}
