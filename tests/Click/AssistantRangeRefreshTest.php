<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantRangeList;
use Prosper202\Click\AssistantRangeRefresh;

/**
 * When a list is due (a day after a good fetch, an hour after a failed one)
 * and where a redirect may go (on https, within the operator's own domain).
 * The requests themselves are AssistantRangeRefreshIntegrationTest's.
 */
final class AssistantRangeRefreshTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testAGoodListIsDueADayAfterItsFetch(): void
    {
        $list = AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}');
        $row = ['list' => $list, 'fetched_at' => self::NOW, 'attempted_at' => self::NOW, 'failure' => null];

        self::assertFalse(AssistantRangeRefresh::due($row, self::NOW + AssistantRangeRefresh::REFRESH_SECONDS - 1));
        self::assertTrue(AssistantRangeRefresh::due($row, self::NOW + AssistantRangeRefresh::REFRESH_SECONDS));
    }

    public function testAFailedFetchIsDueAnHourLaterWithOrWithoutAListKept(): void
    {
        $list = AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}');
        $attempt = self::NOW + 5 * 86400;
        foreach ([$list, null] as $kept) {
            $row = [
                'list' => $kept,
                'fetched_at' => $kept === null ? 0 : self::NOW,
                'attempted_at' => $attempt,
                'failure' => 'HTTP 503',
            ];
            self::assertFalse(AssistantRangeRefresh::due($row, $attempt + AssistantRangeRefresh::RETRY_SECONDS - 1));
            self::assertTrue(AssistantRangeRefresh::due($row, $attempt + AssistantRangeRefresh::RETRY_SECONDS));
        }
    }

    public function testTheListIsTrustedLongerThanItIsRefreshed(): void
    {
        self::assertGreaterThan(
            AssistantRangeRefresh::REFRESH_SECONDS + 24 * AssistantRangeRefresh::RETRY_SECONDS,
            AssistantRangeRefresh::STALE_SECONDS,
            'a day of failed fetches must not leave the clicks with no list'
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function redirects(): array
    {
        return [
            'the same host' => ['https://openai.com/other.json', true],
            'a host under the domain' => ['https://cdn.openai.com/chatgpt-user.json', true],
            'plain http' => ['http://openai.com/chatgpt-user.json', false],
            'another domain' => ['https://openai.com.example.net/chatgpt-user.json', false],
            'a lookalike' => ['https://notopenai.com/chatgpt-user.json', false],
            'a user name' => ['https://evil@openai.com/chatgpt-user.json', false],
            'a port' => ['https://openai.com:8443/chatgpt-user.json', false],
            'an address' => ['https://192.0.2.1/chatgpt-user.json', false],
            'not a URL' => ['/chatgpt-user.json', false],
        ];
    }

    /** @dataProvider redirects */
    public function testARedirectIsFollowedOnlyOnHttpsWithinTheOperatorsDomain(string $location, bool $follow): void
    {
        self::assertSame($follow, AssistantRangeRefresh::mayFollow($location, null, 'openai.com'));
    }

    public function testUnderTheStandInARedirectStaysOnItsOrigin(): void
    {
        $standIn = 'http://127.0.0.1:8099';
        self::assertTrue(AssistantRangeRefresh::mayFollow($standIn . '/moved.json', $standIn, 'openai.com'));
        $real = 'https://openai.com/chatgpt-user.json';
        self::assertFalse(AssistantRangeRefresh::mayFollow($real, $standIn, 'openai.com'));
        self::assertFalse(AssistantRangeRefresh::mayFollow('http://127.0.0.1:80991/x', $standIn, 'openai.com'));
    }
}
