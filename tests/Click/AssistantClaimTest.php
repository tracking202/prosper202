<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantClaim;
use Prosper202\Click\AssistantRangeList;
use Prosper202\Click\AssistantRangeRefresh;
use Prosper202\Click\AssistantSources;
use Prosper202\Click\ClickBotDetector;

/**
 * The verdict on a click whose agent names an assistant (AssistantClaim::
 * judge()): verified only from an address the named operator's list holds,
 * refuted when a list fresh enough to judge by does not hold it, and unknown
 * when there is no such list or it cannot be read. Only verified is trusted
 * (ClickBotDetectorTest).
 */
final class AssistantClaimTest extends TestCase
{
    private const VERIFIED = AssistantClaim::VERIFIED;
    private const REFUTED = AssistantClaim::REFUTED;
    private const UNKNOWN = AssistantClaim::UNKNOWN;

    private const NOW = 1_800_000_000;
    private const OPENAI_ADDRESS = '192.0.2.10';
    private const ANTHROPIC_ADDRESS = '198.51.100.20';
    private const ELSEWHERE = '203.0.113.30';

    private string $log = '';
    private string $logWas = '';

    protected function setUp(): void
    {
        $this->logWas = (string) ini_get('error_log');
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-assistant-claim');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->logWas);
        @unlink($this->log);
        AssistantClaim::readWith(null);
    }

    /**
     * @param array<string, int> $fetchedAgo operator => seconds since its list was fetched
     * @return callable(string): ?array{list: ?AssistantRangeList, fetched_at: int, attempted_at: int, failure: ?string}
     */
    private static function rows(array $fetchedAgo = ['openai' => 3600, 'anthropic' => 3600]): callable
    {
        $lists = [
            'openai' => '{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}',
            'anthropic' => '{"prefixes":[{"ipv4Prefix":"198.51.100.20/32"},{"ipv6Prefix":"2001:db8:a::/48"}]}',
        ];

        return static function (string $operator) use ($lists, $fetchedAgo): ?array {
            if (!isset($fetchedAgo[$operator], $lists[$operator])) {
                return null;
            }
            $at = self::NOW - $fetchedAgo[$operator];

            return [
                'list' => AssistantRangeList::parse($lists[$operator]),
                'fetched_at' => $at,
                'attempted_at' => $at,
                'failure' => null,
            ];
        };
    }

    public function testAnAddressOnTheOperatorsListIsVerified(): void
    {
        self::assertSame(self::VERIFIED, self::judge(['ChatGPT-User'], self::OPENAI_ADDRESS, self::rows()));
        self::assertSame(self::VERIFIED, self::judge(['Claude-User'], self::ANTHROPIC_ADDRESS, self::rows()));
        self::assertSame(self::VERIFIED, self::judge(['Claude-User'], '2001:db8:a:1::5', self::rows()));
    }

    public function testAnAddressOffTheOperatorsListIsRefuted(): void
    {
        self::assertSame(self::REFUTED, self::judge(['ChatGPT-User'], self::ELSEWHERE, self::rows()));
        self::assertSame(
            AssistantClaim::REFUTED,
            self::judge(['ChatGPT-User'], self::ANTHROPIC_ADDRESS, self::rows()),
            "another operator's address proves nothing"
        );
        self::assertSame(self::REFUTED, self::judge(['ChatGPT-User'], '', self::rows()));
    }

    public function testWithNoListToJudgeByTheClaimIsUnknown(): void
    {
        // No row: the cron job has not fetched it yet.
        self::assertSame(self::UNKNOWN, self::judge(['Perplexity-User'], self::OPENAI_ADDRESS, self::rows()));
        // A row whose fetches all failed.
        $none = static fn (string $operator): array => [
            'list' => null, 'fetched_at' => 0, 'attempted_at' => self::NOW - 60, 'failure' => 'HTTP 503',
        ];
        self::assertSame(self::UNKNOWN, self::judge(['ChatGPT-User'], self::OPENAI_ADDRESS, $none));
    }

    public function testAListPastItsAgeIsNotTrustedEitherWay(): void
    {
        $stale = self::rows(['openai' => AssistantRangeRefresh::STALE_SECONDS]);
        self::assertSame(self::UNKNOWN, self::judge(['ChatGPT-User'], self::OPENAI_ADDRESS, $stale));
        self::assertSame(self::UNKNOWN, self::judge(['ChatGPT-User'], self::ELSEWHERE, $stale));

        $fresh = self::rows(['openai' => AssistantRangeRefresh::STALE_SECONDS - 1]);
        self::assertSame(self::VERIFIED, self::judge(['ChatGPT-User'], self::OPENAI_ADDRESS, $fresh));
    }

    public function testAListThatCannotBeReadIsUnknownAndLogged(): void
    {
        $broken = static function (string $operator): array {
            throw new \RuntimeException("Table '202_assistant_ranges' doesn't exist");
        };

        self::assertSame(self::UNKNOWN, self::judge(['ChatGPT-User'], self::OPENAI_ADDRESS, $broken));
        self::assertStringContainsString(
            "openai could not be read, so a click naming its agent is not trusted: Table '202_assistant_ranges'",
            (string) file_get_contents($this->log)
        );
    }

    public function testAnAgentNamingTwoOperatorsIsNeverVerified(): void
    {
        $rows = self::rows();
        self::assertSame(self::REFUTED, self::judge(['ChatGPT-User', 'Claude-User'], self::OPENAI_ADDRESS, $rows));
        self::assertSame(self::REFUTED, self::judge(['ChatGPT-User', 'Claude-User'], self::ANTHROPIC_ADDRESS, $rows));
        // One list missing: still not verified.
        self::assertSame(self::UNKNOWN, self::judge(['ChatGPT-User', 'Perplexity-User'], self::OPENAI_ADDRESS, $rows));
    }

    public function testATokenWithNoSourceIsUnknown(): void
    {
        self::assertSame(self::UNKNOWN, self::judge(['Example-User'], self::OPENAI_ADDRESS, self::rows()));
    }

    public function testAClickNamingNoAssistantReadsNothing(): void
    {
        AssistantClaim::readWith(static function (string $operator): never {
            throw new \LogicException('read for an agent that names no assistant');
        });
        $chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
            . ' Chrome/129.0.0.0 Safari/537.36';

        self::assertNull(AssistantClaim::forClick(mysqli_init(), $chrome, self::OPENAI_ADDRESS, self::NOW));
    }

    public function testAClickNamingAnAssistantIsJudgedByItsUserAgentsTokens(): void
    {
        AssistantClaim::readWith(self::rows());
        $agent = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; chatgpt-user/1.0;'
            . ' +https://openai.com/bot';
        $db = mysqli_init();

        self::assertSame(self::VERIFIED, AssistantClaim::forClick($db, $agent, self::OPENAI_ADDRESS, self::NOW));
        self::assertSame(self::REFUTED, AssistantClaim::forClick($db, $agent, self::ELSEWHERE, self::NOW));
    }

    /** Every assistant ClickBotDetector trusts has its operator's list, and every list an assistant. */
    public function testEveryAssistantHasAListAndEveryListAnAssistant(): void
    {
        $agents = (new \ReflectionClass(ClickBotDetector::class))->getConstant('AGENTS');
        self::assertIsArray($agents);
        self::assertSame($agents, array_keys(AssistantSources::SOURCES));
        foreach (AssistantSources::SOURCES as $token => [$operator, $url, $domain]) {
            self::assertSame($operator, AssistantSources::operatorOf($token));
            self::assertSame([$url, $domain], AssistantSources::listOf($operator));
            $host = (string) parse_url($url, PHP_URL_HOST);
            self::assertStringStartsWith('https://', $url);
            self::assertTrue($host === $domain || str_ends_with($host, '.' . $domain), "$url is within $domain");
        }
    }

    /** @param list<string> $tokens */
    private static function judge(array $tokens, string $address, callable $read): string
    {
        return AssistantClaim::judge($tokens, $address, $read, self::NOW);
    }
}
