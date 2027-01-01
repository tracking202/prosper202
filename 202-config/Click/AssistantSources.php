<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * Where each assistant ClickBotDetector::AGENTS names is proven: the address
 * list its operator publishes for the agent, keyed by the token the agent
 * sends. For these agents the pages cited here give address lists and no
 * reverse-DNS check.
 *
 * - ChatGPT-User: https://developers.openai.com/api/docs/bots gives the
 *   agent's published addresses as https://openai.com/chatgpt-user.json.
 * - Claude-User: https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler
 *   says a source address on https://claude.com/crawling/bots.json
 *   indicates the crawler is coming from Anthropic.
 * - Perplexity-User: https://docs.perplexity.ai/docs/resources/perplexity-crawlers.md
 *   lists the agent's addresses at https://www.perplexity.ai/perplexity-user.json
 *   and recommends matching both the user agent and the address.
 *
 * All three are the same shape ({"creationTime": ..., "prefixes":
 * [{"ipv4Prefix": ...} | {"ipv6Prefix": ...}]}), read by
 * AssistantRangeList::parse(). To add an assistant: its token in AGENTS,
 * its row here, and a real user agent carrying it in
 * tests/fixtures/click-bot/user-agents.json ("agents").
 */
final class AssistantSources
{
    /**
     * token => [operator, list URL, the registrable domain a redirect may stay within]
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const SOURCES = [
        'ChatGPT-User' => ['openai', 'https://openai.com/chatgpt-user.json', 'openai.com'],
        'Claude-User' => ['anthropic', 'https://claude.com/crawling/bots.json', 'claude.com'],
        'Perplexity-User' => ['perplexity', 'https://www.perplexity.ai/perplexity-user.json', 'perplexity.ai'],
    ];

    /**
     * The lists that prove the other agents a click is marked with
     * (AgentCatalog, which cites the pages naming them): key => [URL, the
     * registrable domain a redirect may stay within]. They decide no click's
     * click_bot: only SOURCES' do.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const AGENT_LISTS = [
        'openai-gptbot' => ['https://openai.com/gptbot.json', 'openai.com'],
        'openai-searchbot' => ['https://openai.com/searchbot.json', 'openai.com'],
        'openai-adsbot' => ['https://openai.com/adsbot.json', 'openai.com'],
        'perplexity-bot' => ['https://www.perplexity.ai/perplexitybot.json', 'perplexity.ai'],
        'google-agent' => [
            'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json', 'google.com',
        ],
        'mistral-user' => ['https://mistral.ai/mistralai-user-ips.json', 'mistral.ai'],
        'mistral-index' => ['https://mistral.ai/mistralai-index-ips.json', 'mistral.ai'],
        'amazon-user' => [
            'https://amzndevresources.com/amazonbot/amznuser-ip-addresses.json', 'amzndevresources.com',
        ],
        'amazon-bot' => [
            'https://amzndevresources.com/amazonbot/amazonbot-ip-addresses.json', 'amzndevresources.com',
        ],
        'amazon-searchbot' => [
            'https://amzndevresources.com/amazonbot/searchbot-ip-addresses.json', 'amzndevresources.com',
        ],
    ];

    /** The lists whose entries are single addresses with no length, as Amazon writes them. */
    public const BARE_ADDRESS_LISTS = ['amazon-user', 'amazon-bot', 'amazon-searchbot'];

    private function __construct()
    {
    }

    /** @return list<string> each list's key once: SOURCES' operators, then AGENT_LISTS */
    public static function operators(): array
    {
        return array_values(array_unique([
            ...array_map(static fn (array $s): string => $s[0], array_values(self::SOURCES)),
            ...array_keys(self::AGENT_LISTS),
        ]));
    }

    /** The operator whose list proves $token, or null for a token SOURCES does not name. */
    public static function operatorOf(string $token): ?string
    {
        foreach (self::SOURCES as $name => [$operator]) {
            if (strcasecmp($name, $token) === 0) {
                return $operator;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} the operator's list URL and the domain a redirect may stay within */
    public static function listOf(string $operator): array
    {
        foreach (self::SOURCES as [$name, $url, $domain]) {
            if ($name === $operator) {
                return [$url, $domain];
            }
        }
        if (isset(self::AGENT_LISTS[$operator])) {
            return self::AGENT_LISTS[$operator];
        }
        throw new \InvalidArgumentException('no assistant source for operator "' . $operator . '"');
    }
}
