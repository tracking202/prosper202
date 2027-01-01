<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AgentCatalog;
use Prosper202\Click\AssistantClaim;
use Prosper202\Click\AssistantRangeList;
use Prosper202\Click\AssistantRangeRefresh;
use Prosper202\Click\ClickAgent;
use Prosper202\Click\ClickBotDetector;

/**
 * Which AI agent a request says it is (ClickAgent::identify()), and when an
 * address proves it (forRequest()). The user agents are the ones the
 * operators' pages give, read on 2026-12-22 (AgentCatalog).
 */
final class ClickAgentTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
        . ' Chrome/141.0.0.0 Safari/537.36';
    private const GOOGLE_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko; compatible;'
        . ' Google-Agent; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-agent)'
        . ' Chrome/141.0.0.0 Safari/537.36';
    private const IN_LIST = '192.0.2.10';
    private const ELSEWHERE = '203.0.113.30';

    /** @var array<string, mixed> */
    private array $serverWas = [];
    private string $log = '';
    private string $logWas = '';

    protected function setUp(): void
    {
        $this->serverWas = $_SERVER;
        $this->logWas = (string) ini_get('error_log');
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-click-agent');
        ini_set('error_log', $this->log);
        $_SERVER['REMOTE_ADDR'] = self::IN_LIST;
        unset($_SERVER['HTTP_SIGNATURE_AGENT']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverWas;
        ini_set('error_log', $this->logWas);
        @unlink($this->log);
        AssistantClaim::readWith(null);
    }

    /** @return array<string, array{string, string}> */
    public static function documentedAgents(): array
    {
        $webkit = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ';
        $chrome = ' Chrome/141.0.0.0 Safari/537.36';

        return [
            'ChatGPT-User' => ['ChatGPT-User', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible;'
                . ' ChatGPT-User/1.0; +https://openai.com/bot'],
            'Claude-User' => ['Claude-User', $webkit . 'Claude-User/1.0; +Claude-User@anthropic.com)'],
            'Claude-Agent' => ['Claude-Agent', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like'
                . ' Gecko; compatible; Claude-Agent/1.0) Chrome/154.0.0.0 Safari/537.36'],
            'Perplexity-User' => ['Perplexity-User', $webkit . 'Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)'],
            'Google-Agent' => ['Google-Agent', self::GOOGLE_AGENT],
            'Google-Agent, mobile' => ['Google-Agent', 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P)'
                . ' AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36 (compatible;'
                . ' Google-Agent; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-agent)'],
            'Google-GeminiNotebook' => ['Google-GeminiNotebook', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36'
                . ' (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36 (compatible; Google-GeminiNotebook;'
                . ' +https://developers.google.com/crawling/docs/crawlers-fetchers/google-gemininotebook)'],
            'MistralAI-User' => ['MistralAI-User', $webkit . 'MistralAI-User/1.0; +https://docs.mistral.ai/robots)'],
            'Amzn-User' => ['Amzn-User', $webkit . 'Amzn-User/0.1)' . $chrome],
            'Meta-ExternalFetcher' => ['Meta-ExternalFetcher', 'meta-externalfetcher/1.1'
                . ' (+/documentation/sharing/webmasters/web-crawlers)'],
            'OAI-SearchBot' => ['OAI-SearchBot', self::CHROME . '; compatible; OAI-SearchBot/1.4; robots.txt;'
                . ' +https://openai.com/searchbot'],
            'OAI-AdsBot' => ['OAI-AdsBot', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible;'
                . ' OAI-AdsBot/1.0; +https://openai.com/adsbot'],
            'Amazonbot' => ['Amazonbot', $webkit . 'Amazonbot/0.1)' . $chrome],
            'Amzn-SearchBot' => ['Amzn-SearchBot', $webkit . 'Amzn-SearchBot/0.1)' . $chrome],
            'MistralAI-Index' => ['MistralAI-Index', $webkit . 'MistralAI-Index/1.0; +https://docs.mistral.ai/robots)'],
            'MistralAI-Training' => ['MistralAI-Training', $webkit . 'MistralAI-Training/1.0; +https://docs.mistral.ai/robots)'],
        ];
    }

    /** @dataProvider documentedAgents */
    public function testADocumentedAgentIsKnownByItsName(string $name, string $userAgent): void
    {
        self::assertSame($name, AgentCatalog::name((int) ClickAgent::identify($userAgent, [])));
    }

    public function testEveryBrowserAndHttpLibraryInTheFixtureIsNoAgent(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/click-bot/user-agents.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $seen = 0;
        foreach (['humans', 'servers'] as $group) {
            foreach ($fixture[$group] as $label => $userAgent) {
                self::assertNull(ClickAgent::identify($userAgent, []), "$group: $label");
                $seen++;
            }
        }
        self::assertGreaterThan(40, $seen);
        self::assertNull(ClickAgent::identify('', []));
        self::assertNull(ClickAgent::identify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', []));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function unknownAgents(): array
    {
        return [
            'two agents at once' => ['Mozilla/5.0 (compatible; ChatGPT-User/1.0; Claude-User/1.0)', []],
            'a headless browser' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko)'
                . ' HeadlessChrome/141.0.0.0 Safari/537.36', []],
            'Playwright' => ['Playwright/1.56 (x64; ubuntu 24.04) node/22', []],
            'Puppeteer' => [self::CHROME . ' Puppeteer', []],
            'an unlisted agent by its version' => ['Mozilla/5.0 (compatible; Example-Agent/1.0)', []],
            'an unlisted agent with none' => ['Mozilla/5.0 (compatible; Example-User; +https://example.test)', []],
            'an unlisted agent alone' => ['Example-User', []],
            'a signature agent nobody documents' => [self::CHROME, ['HTTP_SIGNATURE_AGENT' => '"https://agents.example"']],
            'a path under a documented host' => [self::CHROME, ['HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com/someone"']],
            'a lookalike host' => [self::CHROME, ['HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com.example"']],
            'plain http' => [self::CHROME, ['HTTP_SIGNATURE_AGENT' => '"http://chatgpt.com"']],
            'two signature agents' => [self::CHROME, [
                'HTTP_SIGNATURE_AGENT' => 'a="https://chatgpt.com", b="https://agent.bot.goog"',
            ]],
            'a header that does not read' => [self::CHROME, ['HTTP_SIGNATURE_AGENT' => 'chatgpt.com']],
            'a header too long' => [self::CHROME, [
                'HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com"' . str_repeat(' ', 1024),
            ]],
        ];
    }

    /**
     * @dataProvider unknownAgents
     * @param array<string, mixed> $server
     */
    public function testAnAgentThatNamesNoneIsUnknown(string $userAgent, array $server): void
    {
        self::assertSame(AgentCatalog::UNKNOWN_ID, ClickAgent::identify($userAgent, $server));
    }

    public function testOrdinaryWordsAreNotAnAgentsName(): void
    {
        foreach (['Super-User-Browser/1.0', 'Mozilla/5.0 (X-User-Agent; Linux)', 'User-Agent: ' . self::CHROME,
            'Mozilla/5.0 (compatible; Example-Users/1.0)'] as $userAgent) {
            self::assertNull(ClickAgent::identify($userAgent, []), $userAgent);
        }
    }

    public function testASignatureAgentIsReadWhenTheUserAgentNamesNobody(): void
    {
        $chatGpt = ['HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com"'];
        self::assertSame('ChatGPT agent', AgentCatalog::name((int) ClickAgent::identify(self::CHROME, $chatGpt)));
        $google = ['HTTP_SIGNATURE_AGENT' => 'g="https://agent.bot.goog"'];
        self::assertSame('Google-Agent', AgentCatalog::name((int) ClickAgent::identify(self::CHROME, $google)));
        self::assertSame('Claude-User', AgentCatalog::name((int) ClickAgent::identify('Claude-User/1.0', $chatGpt)));
        self::assertNull(ClickAgent::identify(self::CHROME, ['HTTP_SIGNATURE_AGENT' => '']));
    }

    /** @param array<string, int> $fetchedAgo list => seconds since it was fetched */
    private static function lists(array $fetchedAgo): void
    {
        AssistantClaim::readWith(static fn (string $list): ?array => isset($fetchedAgo[$list]) ? [
            'list' => AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"192.0.2.0/24"}]}'),
            'fetched_at' => time() - $fetchedAgo[$list],
            'attempted_at' => time(),
            'failure' => null,
        ] : null);
    }

    private static function agentOf(string $userAgent, array $deviceInfo = []): ?ClickAgent
    {
        $agent = ClickAgent::forRequest(mysqli_init(), $userAgent, $deviceInfo);
        self::assertTrue($agent === null || $agent instanceof ClickAgent);

        return $agent;
    }

    public function testAnAddressOnTheAgentsOwnListVerifiesIt(): void
    {
        self::lists(['google-agent' => 60, 'openai-gptbot' => 60]);
        $agent = self::agentOf(self::GOOGLE_AGENT);
        self::assertNotNull($agent);
        self::assertSame([15, true, 2], [$agent->agentId, $agent->verified, $agent->proof()]);

        $_SERVER['REMOTE_ADDR'] = self::ELSEWHERE;
        self::assertSame(1, self::agentOf(self::GOOGLE_AGENT)?->proof(), 'an address off the list');
        $_SERVER['REMOTE_ADDR'] = self::IN_LIST;
        self::lists(['openai-gptbot' => 60]);
        self::assertSame(1, self::agentOf(self::GOOGLE_AGENT)?->proof(), "another agent's list proves nothing");
        self::lists(['google-agent' => AssistantRangeRefresh::STALE_SECONDS]);
        self::assertSame(1, self::agentOf(self::GOOGLE_AGENT)?->proof(), 'a list past its age');
        self::assertSame('', (string) file_get_contents($this->log));
    }

    public function testTheVisitorsOwnAddressIsJudgedNotTheMaskedOne(): void
    {
        self::lists(['google-agent' => 60]);
        $was = $GLOBALS['ip_address'] ?? null;
        $GLOBALS['ip_address'] = self::ELSEWHERE;
        try {
            self::assertTrue(self::agentOf(self::GOOGLE_AGENT)?->verified);
        } finally {
            $GLOBALS['ip_address'] = $was;
        }
    }

    public function testAnAssistantTakesTheVerdictItsClickWasJudgedBy(): void
    {
        AssistantClaim::readWith(static fn (string $list): never => throw new \LogicException("$list read again"));
        $userAgent = 'Mozilla/5.0 (compatible; Claude-User/1.0)';
        self::assertTrue(self::agentOf($userAgent, ['assistant' => AssistantClaim::VERIFIED])?->verified);
        self::assertFalse(self::agentOf($userAgent, ['assistant' => AssistantClaim::REFUTED])?->verified);
        self::assertFalse(self::agentOf($userAgent)?->verified);
        self::assertSame('', (string) file_get_contents($this->log));
    }

    public function testAnAgentWithNoListIsDeclaredAndReadsNothing(): void
    {
        AssistantClaim::readWith(static fn (string $list): never => throw new \LogicException("$list was read"));
        self::assertSame(1, self::agentOf('Mozilla/5.0 (compatible; Claude-Agent/1.0)')?->proof());
        self::assertNull(self::agentOf(self::CHROME));
        self::assertSame('', (string) file_get_contents($this->log));
        $this->expectException(\InvalidArgumentException::class);
        new ClickAgent(13, true);
    }

    public function testAListThatCannotBeReadLeavesTheAgentDeclaredAndIsLogged(): void
    {
        AssistantClaim::readWith(static fn (string $list): never => throw new \RuntimeException('the server has gone away'));
        self::assertSame([15, 1], [self::agentOf(self::GOOGLE_AGENT)?->agentId, self::agentOf(self::GOOGLE_AGENT)?->proof()]);
        self::assertStringContainsString('google-agent could not be read', (string) file_get_contents($this->log));
    }

    /** Nothing that goes wrong here may reach the redirect: the click goes on unmarked. */
    public function testAnythingElseThatFailsMarksNothingAndIsLogged(): void
    {
        AssistantClaim::readWith(static fn (string $list): array => ['list' => new \stdClass(), 'fetched_at' => 0]);
        self::assertNull(self::agentOf(self::GOOGLE_AGENT));
        self::assertStringContainsString("a click's agent was not read", (string) file_get_contents($this->log));
    }

    /** Marking an agent is not judging it: the names added for the mark change no click's bot verdict. */
    public function testTheAgentsNamesAreNotBotSignatures(): void
    {
        $device = ['type' => '1', 'ua_device_family' => 'Other'];
        foreach (['Claude-Agent', 'Google-Agent', 'MistralAI-User', 'Amzn-User', 'Meta-ExternalFetcher'] as $name) {
            self::assertFalse(ClickBotDetector::isBot("Mozilla/5.0 (compatible; $name/1.0)", $device), $name);
        }
    }
}
