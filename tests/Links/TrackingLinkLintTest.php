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
            'google', 'break', ['hashfirst', 'nomedium', 'nocampaign', 'channel'],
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
            'https://lp.example/a?utm_medium=paid_social&utm_campaign=x', 'meta', 'break', ['nosource'],
            'https://lp.example/a?utm_source=facebook&utm_medium=paid_social&utm_campaign=x',
        ];
        // Google Ads' gclid gives Google Analytics the source; Microsoft Ads'
        // UTM auto-tagging adds a missing one. Only with those settings on.
        yield 'no utm_source on a Google link' => [
            'https://lp.example/a?utm_medium=cpc&utm_campaign=x', 'google', 'warn', ['nosource'],
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'no utm_source on a Microsoft link' => [
            'https://lp.example/a?utm_medium=cpc&utm_campaign=x', 'microsoft', 'warn', ['nosource'],
            'https://lp.example/a?utm_source=bing&utm_medium=cpc&utm_campaign=x',
        ];
        yield 'no utm_source beside msclkid' => [
            'https://lp.example/a?utm_medium=cpc&utm_campaign=x&msclkid={msclkid}', null, 'warn', ['nosource'],
            'https://lp.example/a?utm_source=bing&utm_medium=cpc&utm_campaign=x&msclkid={msclkid}',
        ];
        yield 'a Google link whose utm_medium is unpaid' => [
            'https://lp.example/a?utm_source=google&utm_medium=email&utm_campaign={campaignid}', null, 'warn',
            ['channel'], 'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign={campaignid}',
        ];
        yield 'c1[] sent twice' => [
            'https://t.example/tracking202/redirect/dl.php?t202id=12&c1[]=a&c1[]=b&t202kw=', null, 'break',
            ['bracket'], 'https://t.example/tracking202/redirect/dl.php?t202id=12&c1=a&t202kw=',
        ];
        yield 'c1[] once, encoded' => [
            'https://t.example/tracking202/redirect/dl.php?t202id=12&c1%5B%5D={keyword}&t202kw=', null, 'break',
            ['bracket'], 'https://t.example/tracking202/redirect/dl.php?t202id=12&c1={keyword}&t202kw=',
        ];
        yield 'a page\'s own list parameter' => [
            'https://lp.example/a?filter[]=red&filter[]=blue', null, 'ok', [], null,  // a list, as PHP reads it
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

    public function testBracketsAndDuplicatesSayWhatPhpDoes(): void
    {
        $issues = TrackingLinkLint::check('https://t.example/x?t202id=1&c1[]=a&c1[]=b')['issues'];
        self::assertSame(
            '“c1[]” is sent 2 times with brackets, so PHP, which Prosper202 runs on, reads c1 as a list instead of '
            . 'one value, and Prosper202 records no c1 for these clicks.',
            $issues[0]['text']
        );
        $issues = TrackingLinkLint::check('https://lp.example/a?utm_source[]=google&utm_medium=cpc')['issues'];
        self::assertStringContainsString('Google Analytics reads only the exact name utm_source', $issues[0]['text']);
        $issues = TrackingLinkLint::check('https://lp.example/a?a=1&a=2', 'google')['issues'];
        self::assertStringContainsString('PHP, which Prosper202 runs on, keeps the last one', $issues[0]['text']);

        // The tracker reads t202id only as spelled, so T202ID[] is not its t202id.
        $codes = array_column(TrackingLinkLint::check('https://t.example/x?T202ID[]=1&c1=a')['issues'], 'code');
        self::assertNotContains('bracket', $codes);
        $long = str_repeat('x', 150);
        $issues = TrackingLinkLint::check("https://t.example/x?t202id=1&c1[$long]=a")['issues'];
        self::assertSame('bracket', $issues[0]['code']);
        self::assertLessThan(260, mb_strlen($issues[0]['text']), 'the name is quoted, not repeated whole');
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

    public function testAPasteOfAnySizeIsReadOnlyToItsLimit(): void
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=stderr', __DIR__ . '/fixtures/lines-of-bounded.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), 'an 8 MB paste: ' . substr($err . $out, 0, 2000));
        $read = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(TrackingLinkLint::MAX_LINKS, $read['links']);
        self::assertTrue($read['cut']);
        // The paste itself is 8 MB; reading it must not hold its lines too.
        self::assertLessThan(32 * 1024 * 1024, $read['peak_bytes']);
    }

    public function testARepeatedParameterIsOneIssueWithACount(): void
    {
        $same = TrackingLinkLint::check('https://lp.example/a?k=1&k=1&k=1', 'google');
        self::assertSame(['dupsame'], array_column($same['issues'], 'code'));
        self::assertSame(2, $same['issues'][0]['count']);
        self::assertStringContainsString('appears 3 times', $same['issues'][0]['text']);

        $twice = TrackingLinkLint::check('https://lp.example/a?a=1&a=2', 'google');
        self::assertSame(['dup'], array_column($twice['issues'], 'code'));
        self::assertSame(1, $twice['issues'][0]['count']);
        self::assertStringContainsString('appears twice (“1” and “2”)', $twice['issues'][0]['text']);

        $many = TrackingLinkLint::check('https://lp.example/a?k=1&k=2&k=3&k=4&k=5&k=1', 'google');
        self::assertSame(['dup'], array_column($many['issues'], 'code'));
        self::assertSame(5, $many['issues'][0]['count']);
        self::assertStringContainsString('appears 6 times (“1”, “2”, “3” and more)', $many['issues'][0]['text']);
        self::assertSame('https://lp.example/a?k=1', $many['fixed']);

        $clickIds = TrackingLinkLint::check('https://lp.example/a?gclid=Cj0a&gclid=Cj0b&gclid=Cj0c', 'google');
        self::assertSame(['clickid'], array_column($clickIds['issues'], 'code'));
        self::assertSame(3, $clickIds['issues'][0]['count']);
        self::assertStringContainsString('Found 3 times in this link.', $clickIds['issues'][0]['text']);

        $capitals = TrackingLinkLint::check(
            'https://lp.example/a?UTM_SOURCE=google&UTM_SOURCE=google&utm_medium=cpc&utm_campaign=x',
            'google'
        );
        self::assertSame(['utmcase', 'dupsame'], array_column($capitals['issues'], 'code'));
        self::assertSame(2, $capitals['issues'][0]['count']);
        foreach ([$same, $twice, $many, $clickIds, $capitals] as $result) {
            foreach ($result['issues'] as $issue) {
                self::assertIsInt($issue['count']);
            }
        }
    }

    public function testAMacroRepeatedIsOneIssueWithACount(): void
    {
        $result = TrackingLinkLint::check(
            'https://lp.example/a?a={foo}&b={foo}{foo}&utm_source=google&utm_medium=cpc&utm_campaign=x',
            'google'
        );

        self::assertSame(['macrounknown'], array_column($result['issues'], 'code'));
        self::assertSame(3, $result['issues'][0]['count']);
        self::assertSame(['{foo}', '{foo}', '{foo}'], $result['macros']);
        self::assertSame(3, $result['macros_total']);

        $meta = TrackingLinkLint::check(
            'https://lp.example/a?utm_source=facebook&utm_medium=paid_social&utm_campaign={{Campaign.Id}}'
            . '&utm_content={{Campaign.Id}}&utm_term={campaignid}&utm_id={campaignid}',
            'meta'
        );
        self::assertSame(['macrocase', 'macroforeign'], array_column($meta['issues'], 'code'));
        self::assertSame([2, 2], array_column($meta['issues'], 'count'));
    }

    public function testALinkListsAtMostMaxIssuesAndCountsTheRest(): void
    {
        $keys = array_map(static fn (int $j): string => 'a' . $j . '=%', range(1, 30));
        $result = TrackingLinkLint::check('https://lp.example/a?' . implode('&', $keys), 'google');

        self::assertCount(TrackingLinkLint::MAX_ISSUES, $result['issues']);
        $last = $result['issues'][TrackingLinkLint::MAX_ISSUES - 1];
        self::assertSame('more', $last['code']);
        self::assertSame(30 - (TrackingLinkLint::MAX_ISSUES - 1), $last['count']);
        self::assertSame('break', $result['status'], 'the status is read from every issue, cut or not');
        self::assertStringContainsString('a30=%25', (string) $result['fixed'], 'every fix is made, listed or not');
    }

    public function testParamsAndMacrosAreListedUpToABoundWithTheirTotals(): void
    {
        $keys = array_map(static fn (int $j): string => 'a' . $j . '={x' . $j . '}', range(1, 80));
        $result = TrackingLinkLint::check(
            'https://lp.example/a?' . implode('&', $keys) . '&utm_source=google&t202id=5',
            'google'
        );

        self::assertSame(82, $result['params_total']);
        self::assertCount(TrackingLinkLint::MAX_PARAMS + 2, $result['params']);
        self::assertSame(
            ['utm_source', 't202id'],
            array_column(array_slice($result['params'], -2), 'key'),
            'the keys read across links and against the trackers are listed wherever they are'
        );
        self::assertSame(80, $result['macros_total']);
        self::assertCount(TrackingLinkLint::MAX_MACROS, $result['macros']);
        self::assertArrayNotHasKey('_keys', $result);
        self::assertArrayNotHasKey('_utm', $result);
    }

    public function testOnlyTheFirstMaxMacrosDistinctMacrosAreChecked(): void
    {
        $tokens = implode('', array_map(static fn (int $j): string => '{x' . $j . '}', range(1, 80)));
        $result = TrackingLinkLint::check(
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x&a=' . $tokens,
            'google'
        );

        self::assertSame(80, $result['macros_total']);
        $counts = array_count_values(array_column($result['issues'], 'code'));
        self::assertSame(TrackingLinkLint::MAX_ISSUES - 1, $counts['macrounknown']);
        $more = $result['issues'][TrackingLinkLint::MAX_ISSUES - 1];
        self::assertSame('more', $more['code']);
        self::assertSame(TrackingLinkLint::MAX_MACROS - (TrackingLinkLint::MAX_ISSUES - 1), $more['count']);
    }

    public function testASpellingWithAValcaseStillSplitsTheOtherLinks(): void
    {
        $all = TrackingLinkLint::checkAll([
            'https://a.example/?utm_source=Google&utm_medium=cpc&utm_campaign=x',
            'https://a.example/?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ], 'google');

        self::assertSame(['valcase'], array_column($all['links'][0]['issues'], 'code'));
        self::assertSame(['split'], array_column($all['links'][1]['issues'], 'code'));
        self::assertSame('warn', $all['links'][1]['status']);
    }

    public function testIssuesAddedAfterTheLintKeepTheBound(): void
    {
        $keys = array_map(static fn (int $j): string => 'a' . $j . '=%', range(1, 30));
        $issues = TrackingLinkLint::check('https://lp.example/a?' . implode('&', $keys), 'google')['issues'];
        $issues[] = ['severity' => 'break', 'code' => 'notracker', 'text' => 'x', 'fix' => null, 'count' => 1];
        $issues[] = ['severity' => 'info', 'code' => 'nokeyword', 'text' => 'y', 'fix' => null, 'count' => 1];

        $capped = TrackingLinkLint::capIssues($issues);

        self::assertCount(TrackingLinkLint::MAX_ISSUES, $capped);
        $more = $capped[TrackingLinkLint::MAX_ISSUES - 1];
        self::assertSame('more', $more['code']);
        self::assertSame(30 + 2 - (TrackingLinkLint::MAX_ISSUES - 1), $more['count']);
        self::assertSame(1, array_count_values(array_column($capped, 'code'))['more']);
    }

    public function testASplitNamesAFewSpellingsAndCountsTheRest(): void
    {
        $links = [];
        foreach (['spring', 'Spring', 'SPRING', 'sPring', 'spRing', 'sprIng'] as $campaign) {
            $links[] = 'https://a.example/?utm_source=google&utm_medium=cpc&utm_campaign=' . $campaign;
        }
        $all = TrackingLinkLint::checkAll($links, 'google');

        $text = $all['links'][0]['issues'][0]['text'];
        self::assertSame(
            'utm_campaign is “spring” here and “Spring”, “SPRING”, “sPring” and 2 other spellings in other links. '
            . 'Google Analytics counts them as different campaigns.',
            $text
        );
        self::assertSame(1, $all['links'][0]['issues'][0]['count']);
        self::assertArrayNotHasKey('_utm', $all['links'][0]);
        self::assertArrayNotHasKey('_keys', $all['links'][0]);
    }

    public function testAQuotedValueIsShortened(): void
    {
        $long = str_repeat('x', 500);
        $result = TrackingLinkLint::check(
            'https://lp.example/a?utm_source=Google' . $long . '&utm_medium=cpc',
            'google'
        );

        self::assertContains('valcase', array_column($result['issues'], 'code'));
        foreach ($result['issues'] as $issue) {
            self::assertLessThan(300, mb_strlen($issue['text']), $issue['code']);
        }
    }

    /**
     * Links that each hold many problems, 300 at once, checked in a child
     * at PHP's default memory limit.
     *
     * @return iterable<string, array{string}>
     */
    public static function heavyShapes(): iterable
    {
        yield 'one parameter repeated' => ['repeated'];
        yield 'utm values differing only in case' => ['split'];
        yield 'a different bad parameter in every place' => ['distinct'];
        yield 'one macro repeated' => ['macros'];
        yield 'a different macro in every place' => ['tokens'];
    }

    /** @dataProvider heavyShapes */
    public function testThreeHundredHeavyLinksAreAnsweredInABoundedSize(string $shape): void
    {
        $answer = self::runBounded($shape);

        self::assertLessThan(4 * $answer['request_bytes'] + 1_000_000, $answer['answer_bytes']);
        self::assertLessThan(64 * 1024 * 1024, $answer['peak_bytes']);
        self::assertLessThan(15.0, $answer['seconds']);
        self::assertLessThanOrEqual(TrackingLinkLint::MAX_ISSUES, count($answer['first']['issues']));
        self::assertLessThanOrEqual(TrackingLinkLint::MAX_PARAMS + 5, count($answer['first']['params']));
        self::assertLessThanOrEqual(TrackingLinkLint::MAX_MACROS, count($answer['first']['macros']));
        $codes = array_column($answer['first']['issues'], 'count', 'code');
        match ($shape) {
            // dl.php?t202id=1 and 2,033 k=1 to 8,190 bytes.
            'repeated' => self::assertSame(2033, $codes['dupsame']),
            'split' => self::assertStringContainsString(
                'and 296 other spellings',
                $answer['first']['issues'][0]['text']
            ),
            // 1,159 parameters with a bare %, and the link's length.
            'distinct' => self::assertSame(1159 + 1 - (TrackingLinkLint::MAX_ISSUES - 1), $codes['more']),
            'macros' => self::assertSame(2722, $codes['macrounknown']),
            'tokens' => self::assertSame(1323, $answer['first']['macros_total']),
        };
    }

    /**
     * @return array{
     *     request_bytes: int, answer_bytes: int, peak_bytes: int, seconds: float, first: array<string, mixed>
     * }
     */
    public static function runBounded(string $shape, ?int $userId = null): array
    {
        $command = [
            PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=stderr',
            __DIR__ . '/fixtures/check-links-bounded.php', $shape,
        ];
        if ($userId !== null) {
            $command[] = (string) $userId;
        }
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        self::assertSame(0, $exit, $shape . ': ' . substr($err . $out, 0, 2000));
        $answer = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }
}
