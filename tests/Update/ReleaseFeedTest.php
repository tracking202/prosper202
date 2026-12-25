<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;
use Prosper202\Update\ReleaseFeed;

final class ReleaseFeedTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @dataProvider bodies */
    public function testOnlyAnAnswerNamingAVersionIsARelease(string|false|null $body, ?array $release): void
    {
        self::assertSame(['at' => self::NOW, 'release' => $release], ReleaseFeed::answer($body, self::NOW));
    }

    /** @return iterable<string, array{string|false|null, ?array<string, mixed>}> */
    public static function bodies(): iterable
    {
        yield 'a release' => ['{"version":"1.9.81","title":"x"}', ['version' => '1.9.81', 'title' => 'x']];
        yield 'a number for a version' => ['{"version":2}', ['version' => 2]];
        yield 'no answer' => [false, null];
        yield 'nothing' => [null, null];
        yield 'an empty body' => ['', null];
        yield 'not JSON' => ['<html>502</html>', null];
        yield 'a string' => ['"1.9.81"', null];
        yield 'a list' => ['["1.9.81"]', null];
        yield 'no version' => ['{"title":"x"}', null];
        yield 'a null version' => ['{"version":null}', null];
        yield 'a version that is a list' => ['{"version":["1.9.81"]}', null];
    }

    /** @dataProvider keptAnswers */
    public function testAKeptAnswerStandsOnlyForItsTime(mixed $kept, bool $stands): void
    {
        self::assertSame($stands ? $kept : null, ReleaseFeed::fresh($kept, self::NOW));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function keptAnswers(): iterable
    {
        $release = ['version' => '1.9.81'];
        yield 'just asked' => [['at' => self::NOW, 'release' => $release], true];
        yield 'to its last second' => [
            ['at' => self::NOW - ReleaseFeed::KEEP_SECONDS + 1, 'release' => $release], true];
        yield 'then asked again' => [['at' => self::NOW - ReleaseFeed::KEEP_SECONDS, 'release' => $release], false];
        yield 'no answer, for a minute' => [
            ['at' => self::NOW - ReleaseFeed::KEEP_NO_ANSWER_SECONDS + 1, 'release' => null], true];
        yield 'no answer, a minute ago' => [
            ['at' => self::NOW - ReleaseFeed::KEEP_NO_ANSWER_SECONDS, 'release' => null], false];
        yield 'kept by a clock since set back' => [['at' => self::NOW + 1, 'release' => $release], false];
        yield 'none kept' => [null, false];
        yield 'not what this version keeps' => [['release' => $release], false];
        yield 'no release key' => [['at' => self::NOW], false];
        yield 'a release that is not one' => [['at' => self::NOW, 'release' => '1.9.81'], false];
        yield 'text' => ['1.9.81', false];
    }
}
