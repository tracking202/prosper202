<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AgentCatalog;
use Prosper202\Click\AssistantSources;

/**
 * The agents a click is recorded as: the reports' SQL gives each stored id
 * the name and kind the table does, every address list proves an agent and
 * every agent's list exists, and a name is matched as a whole token.
 */
final class AgentCatalogTest extends TestCase
{
    public function testTheReportsNamesAreTheTablesNames(): void
    {
        preg_match_all("/WHEN (\d+) THEN '([^']+)'/", AgentCatalog::NAME_SQL, $m, PREG_SET_ORDER);
        $named = [];
        foreach ($m as [, $id, $name]) {
            self::assertArrayNotHasKey((int) $id, $named, "agent $id is named twice");
            $named[(int) $id] = $name;
        }

        self::assertSame(array_map(static fn (array $a): string => $a[0], AgentCatalog::AGENTS), $named);
        self::assertSame(count($named), count(array_unique($named)), 'two agents share a name');
    }

    public function testTheReportsKindsAreTheTablesKinds(): void
    {
        self::assertSame(
            'CASE WHEN ref.agent_id = 1 THEN 3 WHEN ref.agent_id BETWEEN 10 AND 39 THEN 1'
            . ' WHEN ref.agent_id BETWEEN 40 AND 79 THEN 2 END',
            AgentCatalog::KIND_SQL
        );
        foreach (array_keys(AgentCatalog::AGENTS) as $id) {
            $kind = match (true) {
                $id === 1 => 3,
                $id >= 10 && $id <= 39 => 1,
                $id >= 40 && $id <= 79 => 2,
                default => null,
            };
            self::assertNotNull($kind, "agent $id is in no kind's range, so a report would give it none");
            self::assertSame(AgentCatalog::KINDS[$kind], AgentCatalog::kind($id), "agent $id");
        }
    }

    public function testEveryListProvesAnAgentAndEveryAgentsListIsPublished(): void
    {
        $used = [];
        foreach (AgentCatalog::AGENTS as $id => [$name, , $list]) {
            if ($list === null) {
                continue;
            }
            $used[$list] = true;
            [$url, $domain] = AssistantSources::listOf($list);
            $host = (string) parse_url($url, PHP_URL_HOST);
            self::assertStringStartsWith('https://', $url);
            self::assertTrue($host === $domain || str_ends_with($host, '.' . $domain), "$url is within $domain");
            // forRequest() takes the verdict already read only for these.
            if (isset(AssistantSources::SOURCES[$name])) {
                self::assertSame(AssistantSources::SOURCES[$name][0], $list, "$name is proven by two lists");
            }
        }
        self::assertSame([], array_values(array_diff(AssistantSources::operators(), array_keys($used))), 'a list proves no agent');
        self::assertSame([], array_diff(AssistantSources::BARE_ADDRESS_LISTS, array_keys(AssistantSources::AGENT_LISTS)));
    }

    public function testANameIsMatchedWholeAndInAnyCase(): void
    {
        self::assertSame([15], AgentCatalog::named('Mozilla/5.0 (compatible; google-agent; +https://example.test)'));
        self::assertSame([12, 43], AgentCatalog::named('ClaudeBot/1.0 Claude-User/1.0'));
        foreach (['MyGPTBot/1.0', 'GPTBotX/1.0', 'Not-Google-Agent/1.0', 'Google-Agent-Lite/2', 'Unknown agent'] as $other) {
            self::assertSame([], AgentCatalog::named($other), $other);
        }
    }

    public function testAKindsIdsAreItsAgents(): void
    {
        self::assertSame([AgentCatalog::UNKNOWN_ID], AgentCatalog::idsOf(AgentCatalog::UNKNOWN));
        self::assertContains(13, AgentCatalog::idsOf(AgentCatalog::PERSON));
        self::assertNotContains(43, AgentCatalog::idsOf(AgentCatalog::PERSON));
        $this->expectException(\InvalidArgumentException::class);
        AgentCatalog::idsOf('robot');
    }
}
