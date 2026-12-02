<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;
use Prosper202\Skills\SkillFormat;

final class SkillFormatTest extends TestCase
{
    private const DESCRIPTION = 'Reviews last week against the week before and says what to change. Use for a weekly review.';

    private static function skill(string $frontmatter, string $body = "# Steps\n\nDo the thing.\n"): string
    {
        return "---\n" . $frontmatter . "\n---\n\n" . $body;
    }

    public function testAGoodSkillHasNoProblems(): void
    {
        self::assertSame([], SkillFormat::problems(self::skill("name: weekly-review\ndescription: " . self::DESCRIPTION), 'weekly-review'));
        self::assertSame([], SkillFormat::problems(self::skill("name: weekly-review\ndescription: \"Weekly review: what changed, why, and what to do next week.\" \nlicense: MIT")));
        self::assertSame([], SkillFormat::problems(self::skill("name: weekly-review\ndescription: >\n  " . self::DESCRIPTION . "\nmetadata:\n  version: 1")));
        self::assertSame([], SkillFormat::problems("\u{FEFF}" . str_replace("\n", "\r\n", self::skill("name: weekly-review\ndescription: " . self::DESCRIPTION))));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function problemProvider(): iterable
    {
        $d = 'description: ' . self::DESCRIPTION;
        yield 'no frontmatter' => ["# Just a heading\n", null, 'must start with'];
        yield 'missing name' => [self::skill($d), null, 'name is missing'];
        yield 'capital letters' => [self::skill("name: Weekly-Review\n$d"), null, 'lower-case'];
        yield 'double hyphen' => [self::skill("name: weekly--review\n$d"), null, 'single hyphens'];
        yield 'reserved word' => [self::skill("name: claude-helper\n$d"), null, 'anthropic or claude'];
        yield 'name too long' => [self::skill('name: ' . str_repeat('a', 65) . "\n$d"), null, 'over 64'];
        yield 'not its folder' => [self::skill("name: weekly-review\n$d"), 'other-folder', "folder's name"];
        yield 'missing description' => [self::skill('name: weekly-review'), null, 'description is missing'];
        yield 'description too long' => [self::skill("name: weekly-review\ndescription: " . str_repeat('word ', 210)), null, 'the limit is 1,024'];
        yield 'description with a tag' => [self::skill("name: weekly-review\ndescription: Use <this> for the weekly review of the ad account."), null, 'tags'];
        yield 'unquoted colon' => [self::skill("name: weekly-review\ndescription: Weekly review: what changed and what to do next week."), null, 'colon'];
        yield 'unknown field' => [self::skill("name: weekly-review\n$d\nversion: 2"), null, 'version is not allowed'];
        yield 'unread line' => [self::skill("name: weekly-review\n$d\n- stray"), null, 'not understood'];
        yield 'no body' => [self::skill("name: weekly-review\n$d", ''), null, 'no instructions'];
        yield 'long body' => [self::skill("name: weekly-review\n$d", str_repeat("line\n", 501)), null, 'under 500'];
        yield 'not utf-8' => [self::skill("name: weekly-review\n$d", "caf\xE9\n"), null, 'not UTF-8'];
    }

    /** @dataProvider problemProvider */
    public function testEachProblemIsNamed(string $markdown, ?string $folder, string $expected): void
    {
        $problems = SkillFormat::problems($markdown, $folder);
        self::assertNotSame([], $problems);
        self::assertStringContainsString($expected, implode(' | ', $problems));
    }
}
