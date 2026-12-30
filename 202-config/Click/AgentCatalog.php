<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * The AI agents a click can be recorded as (202_click_agents.agent_id), each
 * with the token its operator documents, whether it fetches for a person or
 * crawls, and the published address list that proves the name
 * (AssistantSources), null where there is none this install can use.
 *
 * An id is stored with clicks: never renumber one or give it to another
 * agent. NAME_SQL, KIND_SQL and the ids are held together by
 * AgentCatalogTest.
 *
 * Read on 2026-12-22 from each operator's own page:
 * - OpenAI, https://developers.openai.com/api/docs/bots (no date shown), and
 *   https://developers.openai.com/commerce/agent-access for ChatGPT agent: an
 *   ordinary browser's user agent, known only by the Signature-Agent header
 *   "https://chatgpt.com"; no address list.
 * - Anthropic, https://support.claude.com/en/articles/8896518 and 18234133
 *   (both 2026-11-04). Claude-Agent's addresses are published as a SAIL
 *   document (draft-kelley-webbotauth-sail-00), which may not be relied on
 *   for more than an hour after it is fetched (expires_after = 3600); this
 *   install's lists are kept for days, so the name stays a claim.
 * - Perplexity, https://docs.perplexity.ai/docs/resources/perplexity-crawlers.md
 *   (no date shown).
 * - Google, https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers
 *   (2026-11-27). It does not say which list Google-GeminiNotebook is in.
 * - Mistral, https://docs.mistral.ai/robots (no date shown); no list for
 *   MistralAI-Training.
 * - Amazon, https://developer.amazon.com/docs/amazonbot/amazonbot (2026-12-14).
 * - Meta, https://developers.facebook.com/documentation/sharing/webmasters/web-crawlers
 *   (no date shown); no JSON list.
 */
final class AgentCatalog
{
    /** Fetches a page, or drives a browser, because a person asked it to. */
    public const PERSON = 'person';
    /** Fetches pages on its own, for training, search or review. */
    public const CRAWLER = 'crawler';
    /** Software acting as an agent that names none of the agents below. */
    public const UNKNOWN = 'unknown';

    /** The kinds, by the id a report row carries. */
    public const KINDS = [1 => self::PERSON, 2 => self::CRAWLER, 3 => self::UNKNOWN];

    /**
     * What stands behind the name, by the id 202_click_agents.proof holds:
     * the request's own word, or an address its operator publishes.
     */
    public const PROOFS = [1 => 'declared', 2 => 'verified'];

    public const UNKNOWN_ID = 1;

    /** @var array<int, array{0: string, 1: string, 2: ?string}> id => [name, kind, AssistantSources list] */
    public const AGENTS = [
        self::UNKNOWN_ID => ['Unknown agent', self::UNKNOWN, null],
        10 => ['ChatGPT-User', self::PERSON, 'openai'],
        11 => ['ChatGPT agent', self::PERSON, null],
        12 => ['Claude-User', self::PERSON, 'anthropic'],
        13 => ['Claude-Agent', self::PERSON, null],
        14 => ['Perplexity-User', self::PERSON, 'perplexity'],
        15 => ['Google-Agent', self::PERSON, 'google-agent'],
        16 => ['Google-GeminiNotebook', self::PERSON, null],
        17 => ['MistralAI-User', self::PERSON, 'mistral-user'],
        18 => ['Amzn-User', self::PERSON, 'amazon-user'],
        19 => ['Meta-ExternalFetcher', self::PERSON, null],
        40 => ['GPTBot', self::CRAWLER, 'openai-gptbot'],
        41 => ['OAI-SearchBot', self::CRAWLER, 'openai-searchbot'],
        42 => ['OAI-AdsBot', self::CRAWLER, 'openai-adsbot'],
        43 => ['ClaudeBot', self::CRAWLER, 'anthropic'],
        44 => ['Claude-SearchBot', self::CRAWLER, 'anthropic'],
        45 => ['PerplexityBot', self::CRAWLER, 'perplexity-bot'],
        46 => ['Amazonbot', self::CRAWLER, 'amazon-bot'],
        47 => ['Amzn-SearchBot', self::CRAWLER, 'amazon-searchbot'],
        48 => ['MistralAI-Index', self::CRAWLER, 'mistral-index'],
        49 => ['MistralAI-Training', self::CRAWLER, null],
        50 => ['Meta-ExternalAgent', self::CRAWLER, null],
        51 => ['Meta-WebIndexer', self::CRAWLER, null],
    ];

    /** Signature-Agent origins their operators document => the agent that sends them. */
    public const SIGNATURE_AGENTS = [
        'https://chatgpt.com' => 11,
        'https://agent.bot.goog' => 15,
    ];

    /** ref.agent_id as its name, for the reports. */
    public const NAME_SQL = "CASE ref.agent_id WHEN 1 THEN 'Unknown agent' WHEN 10 THEN 'ChatGPT-User'"
        . " WHEN 11 THEN 'ChatGPT agent' WHEN 12 THEN 'Claude-User' WHEN 13 THEN 'Claude-Agent'"
        . " WHEN 14 THEN 'Perplexity-User' WHEN 15 THEN 'Google-Agent' WHEN 16 THEN 'Google-GeminiNotebook'"
        . " WHEN 17 THEN 'MistralAI-User' WHEN 18 THEN 'Amzn-User' WHEN 19 THEN 'Meta-ExternalFetcher'"
        . " WHEN 40 THEN 'GPTBot' WHEN 41 THEN 'OAI-SearchBot' WHEN 42 THEN 'OAI-AdsBot' WHEN 43 THEN 'ClaudeBot'"
        . " WHEN 44 THEN 'Claude-SearchBot' WHEN 45 THEN 'PerplexityBot' WHEN 46 THEN 'Amazonbot'"
        . " WHEN 47 THEN 'Amzn-SearchBot' WHEN 48 THEN 'MistralAI-Index' WHEN 49 THEN 'MistralAI-Training'"
        . " WHEN 50 THEN 'Meta-ExternalAgent' WHEN 51 THEN 'Meta-WebIndexer' END";

    /** ref.agent_id as its kind's id (KINDS). */
    public const KIND_SQL = 'CASE WHEN ref.agent_id = 1 THEN 3 WHEN ref.agent_id BETWEEN 10 AND 39 THEN 1'
        . ' WHEN ref.agent_id BETWEEN 40 AND 79 THEN 2 END';

    private function __construct()
    {
    }

    public static function name(int $id): ?string
    {
        return self::AGENTS[$id][0] ?? null;
    }

    public static function kind(int $id): ?string
    {
        return self::AGENTS[$id][1] ?? null;
    }

    /** @return non-empty-list<int> the ids of a kind's agents */
    public static function idsOf(string $kind): array
    {
        $ids = array_keys(array_filter(self::AGENTS, static fn (array $agent): bool => $agent[1] === $kind));
        if ($ids === []) {
            throw new \InvalidArgumentException("No agent is of the kind \"$kind\"");
        }

        return $ids;
    }

    /** The agents a user agent names, by the whole token, ignoring case. @return list<int> */
    public static function named(string $userAgent): array
    {
        $ids = [];
        foreach (self::AGENTS as $id => [$name]) {
            // A name with a space is this catalogue's own label, sent by nobody.
            if (
                !str_contains($name, ' ') && stripos($userAgent, $name) !== false
                && preg_match('/(?<![A-Za-z0-9_-])' . preg_quote($name, '/') . '(?![A-Za-z0-9_-])/i', $userAgent) === 1
            ) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
