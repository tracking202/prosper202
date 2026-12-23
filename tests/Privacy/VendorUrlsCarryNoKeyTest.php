<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

/**
 * No address on my.tracking202.com is built with a key in it: an address is
 * kept in access logs, and a key goes in the request's body. Read from each
 * string as PHP assembles it, so not one built in a variable first.
 */
final class VendorUrlsCarryNoKeyTest extends TestCase
{
    /** The ClickServer management calls take the key no other way. */
    private const LISTED = ['202-config/clickserver_api_management.php' => 3];

    public function testNoVendorAddressCarriesAKey(): void
    {
        $found = [];
        $read = 0;
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!str_contains($source, 'my.tracking202.com')) {
                continue;
            }
            $read++;
            foreach (self::keyed($source) as $line) {
                $found[$path][] = $line;
            }
        }
        self::assertGreaterThan(20, $read);
        self::assertSame(self::LISTED, array_map(count(...), $found), (string) json_encode($found));
    }

    public function testEachShapeIsSeen(): void
    {
        foreach (
            [
                "'https://my.tracking202.com/a/' . rawurlencode(\$row['p202_customer_api_key'])",
                "'https://my.tracking202.com/a/?' . http_build_query(['apiKey' => \$x])",
                "'https://my.tracking202.com/a/?apiKey=' . \$x",
                '"https://my.tracking202.com/a/{$key}"',
                '"https://my.tracking202.com/a/$apiKey"',
            ] as $url
        ) {
            self::assertCount(1, self::keyed("<?php\nget($url);\n"), $url);
        }
        self::assertSame([], self::keyed("<?php\nget('https://my.tracking202.com/a/' . \$hash);\n"));
        self::assertSame([], self::keyed("<?php\nget('https://other.example/?key=' . \$key);\n"));
    }

    /** @return list<int> the lines of vendor addresses with a key among their parts */
    private static function keyed(string $source): array
    {
        $lines = [];
        foreach (AssembledStrings::of($source) as $string) {
            $url = strpos($string['text'], 'my.tracking202.com/');
            if (
                $url !== false && $string['holes'] !== []
                && preg_match('/key/i', substr($string['text'], $url) . "\n" . implode("\n", $string['holes'])) === 1
            ) {
                $lines[] = $string['line'];
            }
        }

        return $lines;
    }
}
