<?php

declare(strict_types=1);

namespace Tests\Report\Geo;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Geo\WorldMap;
use Prosper202\Report\Geo\WorldMapShapes;

final class WorldMapTest extends TestCase
{
    private static function land(string $svg, string $title): string
    {
        $at = strpos($svg, '<title>' . $title . '</title>');
        self::assertNotFalse($at, "no shape titled $title");
        $open = strrpos(substr($svg, 0, $at), '<');
        self::assertNotFalse($open);

        return substr($svg, $open, $at - $open);
    }

    public function testEachCallDrawsInItsToneAndDarkerTheSurer(): void
    {
        $svg = WorldMap::svg([
            'US' => ['class' => 'scale', 'sure' => 0.99, 'title' => 'US'],
            'GB' => ['class' => 'pull', 'sure' => 0.92, 'title' => 'GB'],
            'BR' => ['class' => 'exclude', 'sure' => 0.85, 'title' => 'BR'],
            'CA' => ['class' => 'keep', 'sure' => 0.99, 'title' => 'CA'],
            'DE' => ['class' => 'early', 'sure' => null, 'title' => 'DE'],
            'FR' => ['class' => null, 'sure' => null, 'title' => 'FR'],
            'MX' => ['class' => 'scale', 'sure' => NAN, 'title' => 'MX'],
        ], 'Map');

        self::assertStringContainsString('class="p202-geo-map__land is-scale is-surest"', self::land($svg, 'US'));
        self::assertStringContainsString('class="p202-geo-map__land is-pull is-surer"', self::land($svg, 'GB'));
        self::assertStringContainsString('class="p202-geo-map__land is-exclude"', self::land($svg, 'BR'));
        // Keep and early are one muted tone however sure.
        self::assertStringContainsString('class="p202-geo-map__land is-keep"', self::land($svg, 'CA'));
        self::assertStringContainsString('class="p202-geo-map__land is-early"', self::land($svg, 'DE'));
        self::assertStringContainsString('class="p202-geo-map__land is-listed"', self::land($svg, 'FR'));
        self::assertStringContainsString('class="p202-geo-map__land is-scale"', self::land($svg, 'MX'));
        self::assertStringNotContainsString('style=', $svg);
    }

    public function testTitlesAndTheLabelAreEscaped(): void
    {
        $svg = WorldMap::svg(['US' => ['class' => 'scale', 'sure' => 0.9, 'title' => '<b>&"x"</b>']], 'A "map" <here>');

        self::assertStringContainsString('<title>&lt;b&gt;&amp;&quot;x&quot;&lt;/b&gt;</title>', $svg);
        self::assertStringContainsString('aria-label="A &quot;map&quot; &lt;here&gt;"', $svg);
        self::assertStringNotContainsString('<b>', $svg);
    }

    public function testEveryCountryIsOutlinedAndOnlyOnesWithTrafficGetADot(): void
    {
        $dot = array_key_first(WorldMapShapes::DOTS);
        self::assertIsString($dot);
        $bare = WorldMap::svg([], 'Map');
        self::assertSame(count(WorldMapShapes::SHAPES), substr_count($bare, '<path '));
        self::assertSame(0, substr_count($bare, '<circle '));

        $one = WorldMap::svg([$dot => ['class' => 'pull', 'sure' => 0.8, 'title' => 'dot']], 'Map');
        self::assertSame(1, substr_count($one, '<circle '));
        self::assertStringStartsWith('<circle ', self::land($one, 'dot'));
        self::assertTrue(WorldMap::drawn($dot));
        self::assertTrue(WorldMap::drawn('US'));
        self::assertFalse(WorldMap::drawn('ZZ'));
    }

    public function testTheShapesDoNotOverlapTheDots(): void
    {
        self::assertSame([], array_keys(array_intersect_key(WorldMapShapes::SHAPES, WorldMapShapes::DOTS)));
        foreach (array_keys(WorldMapShapes::SHAPES + WorldMapShapes::DOTS) as $code) {
            self::assertMatchesRegularExpression('/^[A-Z]{2}$/', (string) $code);
        }
    }
}
