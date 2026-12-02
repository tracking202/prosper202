<?php

declare(strict_types=1);

namespace Tests\Links;

use PHPUnit\Framework\TestCase;
use Prosper202\Links\TrackingLinkLint;

/**
 * Setup › Check Links' platform half: each defect found, named by its code,
 * and the fixed link the page hands back.
 */
final class TrackingLinkLintTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string, list<string>, ?string}> */
    public static function links(): iterable
    {
        yield 'a clean link' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=spring', 'google', 'ok', [], null,
        ];
        yield 'a clean tracking template' => [
            '{lpurl}?utm_source=google&utm_medium=cpc&utm_campaign={campaignid}', 'google', 'ok', [], null,
        ];
        yield 'a clean final URL suffix' => [
            'utm_source=google&utm_medium=cpc&utm_campaign={campaignid}', 'google', 'ok', [], null,
        ];
        yield 'a fixed gclid' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=spring&gclid=Cj0KCQiA',
            null, 'break', ['clickid'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=spring',
        ];
        yield 'another platform\'s fixed click id' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x&ttclid=abc123',
            'google', 'break', ['clickid'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'a second question mark' => [
            'https://lp.example/a?x=1?y=2', 'google', 'break', ['secondq'], 'https://lp.example/a?x=1&y=2',
        ];
        yield 'parameters after #' => [
            'https://lp.example/a#top?utm_source=google',
            'google', 'break', ['hashfirst', 'channel', 'nomedium', 'nocampaign'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc#top',
        ];
        yield 'an unencoded inner link' => [
            'https://lp.example/a?url=https://b.example/?c=1&d=2', 'google', 'break', ['inner'],
            'https://lp.example/a?url=https%3A%2F%2Fb.example%2F%3Fc%3D1%26d%3D2',
        ];
        yield 'invisible characters' => [
            "https://lp.example/a?utm_source=google\u{200B}&utm_medium=cpc",
            'google', 'break', ['invisible', 'nocampaign'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc',
        ];
        yield 'Meta\'s macro in a Google link' => [
            'https://lp.example/a?utm_source={{site_source_name}}&utm_medium=cpc&utm_campaign={campaignid}',
            'google', 'break', ['macroforeign'],
            null, // no Google macro does what it does, so there is nothing to hand back changed
        ];
        yield 'a fixable defect beside a foreign macro' => [
            'https://lp.example/a?utm_source={{site_source_name}}&amp;utm_medium=cpc&utm_campaign={campaignid}',
            'google', 'break',
            ['htmlamp', 'macroforeign'],
            null, // the &amp; is fixable, but a link still carrying the macro would still break
        ];
        yield 'an unknown macro' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign={foo}', 'google', 'warn',
            ['macrounknown'], null,
        ];
        yield 'a utm name in capitals' => [
            'https://lp.example/a?UTM_SOURCE=google&utm_medium=cpc', 'google', 'break', ['utmcase', 'nocampaign'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc',
        ];
        yield 'utm values in capitals' => [
            'https://lp.example/a?utm_source=Google&utm_medium=CPC&utm_campaign=x',
            'google', 'warn', ['valcase', 'valcase'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'a medium Google Analytics files elsewhere' => [
            'https://lp.example/a?utm_source=facebook&utm_medium=social&utm_campaign=x', 'meta', 'break', ['channel'],
            'https://lp.example/a?utm_source=facebook&utm_medium=paid_social&utm_campaign=x',
        ];
        yield 'no utm_source' => [
            'https://lp.example/a?utm_medium=cpc&utm_campaign=x', 'google', 'break', ['nosource'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'a parameter twice' => [
            'https://lp.example/a?a=1&a=2', 'google', 'break', ['dup'], 'https://lp.example/a?a=1',
        ];
        yield 'a suffix starting with ?' => [
            '?utm_source=google&utm_medium=cpc',
            'google', 'warn', ['leadq', 'nocampaign'], 'utm_source=google&utm_medium=cpc',
        ];
        yield 'no scheme' => [
            'lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x', 'google', 'break', ['scheme'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'http' => [
            'http://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x', 'google', 'warn', ['http'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'a space' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=a b', 'google', 'break', ['space'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=a%20b',
        ];
        yield 'a bare percent sign' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=50%off', 'google', 'break', ['pct'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=50%25off',
        ];
        yield 'a trailing &' => [
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x&', 'google', 'ok', ['amp'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield '&amp; from a page\'s code' => [
            'https://lp.example/a?utm_source=google&amp;utm_medium=cpc&AMP;utm_campaign=x',
            'google', 'break', ['htmlamp'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield '&amp; escaped twice' => [
            'https://lp.example/a?utm_source=google&amp;amp;utm_medium=cpc&amp;amp;utm_campaign=x',
            'google', 'break', ['htmlamp'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'words' => ['just some words', null, 'break', ['notlink'], null];
    }

    /**
     * @dataProvider links
     * @param list<string> $codes
     */
    public function testEachDefectIsNamedAndFixed(
        string $link,
        ?string $platform,
        string $status,
        array $codes,
        ?string $fixed
    ): void {
        $result = TrackingLinkLint::check($link, $platform);

        self::assertSame($codes, array_column($result['issues'], 'code'));
        self::assertSame($status, $result['status']);
        self::assertSame($fixed, $result['fixed']);
    }

    public function testAFixedLinkChecksClean(): void
    {
        foreach (self::links() as $name => [$link, $platform, , , $fixed]) {
            if ($fixed === null) {
                continue;
            }
            $again = TrackingLinkLint::check($fixed, $platform);
            self::assertNotSame(
                'break',
                $again['status'],
                $name . ': the fixed link still breaks: ' . json_encode($again['issues'])
            );
        }
    }

    public function testAFixOfALinkWithOnlyWarningsIsKeptWhenItsPlatformWasInferred(): void
    {
        $result = TrackingLinkLint::check('http://shop.example/?utm_source=google&utm_medium=email');

        self::assertSame('source', $result['platform_from']);
        self::assertSame('warn', $result['status']);
        self::assertSame(
            'https://shop.example/?utm_source=google&utm_medium=email',
            $result['fixed'],
            'the re-check asks as this check was asked, so an inferred platform\'s channel warning stays a warning'
        );
    }

    public function testTheSameUtmValueSpelledTwoWaysAcrossTheLinksIsFlaggedOnBoth(): void
    {
        $all = TrackingLinkLint::checkAll([
            'https://a.example/?utm_source=google&utm_medium=cpc&utm_campaign=Spring',
            'https://a.example/?utm_source=google&utm_medium=cpc&utm_campaign=spring',
            'https://a.example/?utm_source=google&utm_medium=cpc&utm_campaign=autumn',
        ], 'google');

        self::assertSame(['split'], array_column($all['links'][0]['issues'], 'code'));
        self::assertSame(['split'], array_column($all['links'][1]['issues'], 'code'));
        self::assertSame([], $all['links'][2]['issues']);
        self::assertSame(['break' => 0, 'warn' => 2, 'ok' => 1], $all['counts']);
        self::assertSame(3, $all['total']);
    }

    public function testATooLongLinkIsRefusedWithAShortCopy(): void
    {
        $result = TrackingLinkLint::check('https://lp.example/?a=' . str_repeat('x', TrackingLinkLint::MAX_LINK_BYTES));

        self::assertSame(['toolong'], array_column($result['issues'], 'code'));
        self::assertLessThan(250, strlen($result['link']));
    }

    public function testInvalidUtf8IsRefusedAndStillEncodesAsJson(): void
    {
        $result = TrackingLinkLint::check("https://lp.example/a?q=\xff\xfe");

        self::assertSame(['encoding'], array_column($result['issues'], 'code'));
        self::assertNotFalse(json_encode($result), json_last_error_msg());
    }

    public function testAnUnknownPlatformIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TrackingLinkLint::check('a=1', 'bing');
    }

    public function testMoreThanTheLimitIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TrackingLinkLint::checkAll(array_fill(0, TrackingLinkLint::MAX_LINKS + 1, 'a=1'));
    }

    public function testAPasteIsReadALineAtATimeWithoutBlanksOrComments(): void
    {
        self::assertSame(
            ['links' => ['a=1', 'b=2'], 'cut' => false],
            TrackingLinkLint::linesOf("\n# from the ad\n  a=1  \r\n\nb=2\n")
        );

        $many = TrackingLinkLint::linesOf(implode("\n", array_fill(0, TrackingLinkLint::MAX_LINKS + 1, 'a=1')));
        self::assertCount(TrackingLinkLint::MAX_LINKS, $many['links']);
        self::assertTrue($many['cut']);

        $commented = TrackingLinkLint::linesOf(
            "# one\n# two\n" . implode("\n", array_fill(0, TrackingLinkLint::MAX_LINKS, 'a=1'))
        );
        self::assertCount(TrackingLinkLint::MAX_LINKS, $commented['links']);
        self::assertFalse($commented['cut'], 'comments are not links, so they do not count toward the limit');
    }
}
