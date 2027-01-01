<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * The AI agent a click came from (AgentCatalog), or null for every other
 * click. It marks the click and decides nothing: click_bot and click_filtered
 * are ClickBotDetector's and the click filter's, as before.
 *
 * $verified: the click came from an address the operator publishes for the
 * agent, read from the copy the cron job keeps. Otherwise the agent is what
 * the request says it is, which anyone can say.
 *
 * Signatures are not checked. Web Bot Auth was still an Internet-Draft on
 * 2026-12-22 (draft-ietf-webbotauth-httpsig-protocol-01, 2026-10-29, "work in
 * progress"), and Google signs only some of its agent's requests. Its
 * Signature-Agent header is read as a claim like the user agent.
 */
final readonly class ClickAgent
{
    /**
     * Software driving a browser, by the name its browser sends unless told
     * otherwise. It may be a person's agent or any script: unknown.
     */
    private const DRIVEN_BROWSERS = '/HeadlessChrome\/|\bPlaywright\b|\bPuppeteer\b/i';

    /**
     * A product named as the operators name an agent that acts for a person
     * (ChatGPT-User, Google-Agent): `Example-User/1.0`, `(compatible;
     * Example-Agent)`.
     */
    private const AGENT_SHAPED = '/(?:^|[ ;(])[A-Za-z][A-Za-z0-9]{1,40}-(?:User|Agent)(?:\/[0-9]|[;)]|$)/';

    public function __construct(public int $agentId, public bool $verified = false)
    {
        if (AgentCatalog::kind($agentId) === null) {
            throw new \InvalidArgumentException("No agent is numbered $agentId");
        }
        if ($verified && AgentCatalog::AGENTS[$agentId][2] === null) {
            throw new \InvalidArgumentException(
                AgentCatalog::name($agentId) . ' has no address list, so no click of it is verified'
            );
        }
    }

    /** 202_click_agents.proof (AgentCatalog::PROOFS). */
    public function proof(): int
    {
        return $this->verified ? 2 : 1;
    }

    /**
     * This request's agent. Any failure is logged and reads as no agent or an
     * unverified one: it never costs the click.
     *
     * @param array<string, mixed> $deviceInfo PLATFORMS::get_device_info()'s, whose 'assistant' is the
     *                                         verdict already read for the agents AssistantSources::SOURCES names
     * @param array<string, mixed>|null $server the visit's own $_SERVER, address and time, for a click an edge
     *                                          sent (Prosper202\Edge\EdgeVisitReader); null for this request's
     */
    public static function forRequest(
        \mysqli $db,
        ?string $userAgent,
        array $deviceInfo,
        ?array $server = null,
        ?string $address = null,
        ?int $at = null
    ): ?self {
        try {
            $id = self::identify((string) $userAgent, $server ?? $_SERVER);
            if ($id === null) {
                return null;
            }
            $list = AgentCatalog::AGENTS[$id][2];
            if ($list === null) {
                return new self($id);
            }
            $verdict = array_key_exists(AgentCatalog::AGENTS[$id][0], AssistantSources::SOURCES)
                ? $deviceInfo['assistant'] ?? AssistantClaim::UNKNOWN
                // The address as the request gave it; $ip_address may be masked.
                : AssistantClaim::fromList(
                    $db,
                    $list,
                    $address ?? \Prosper202\Http\VisitorIp::fromServer($_SERVER),
                    $at ?? time()
                );

            return new self($id, $verdict === AssistantClaim::VERIFIED);
        } catch (\Throwable $e) {
            error_log('Prosper202 agents: a click\'s agent was not read: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * The agent a request says it is (its id), or null for a request that says
     * nothing of the kind. One naming two agents is neither: unknown.
     *
     * @param array<array-key, mixed> $server
     */
    public static function identify(string $userAgent, array $server): ?int
    {
        $named = $userAgent === '' ? [] : AgentCatalog::named($userAgent);
        if ($named !== []) {
            return count($named) === 1 ? $named[0] : AgentCatalog::UNKNOWN_ID;
        }
        $signed = $server['HTTP_SIGNATURE_AGENT'] ?? null;
        if (is_string($signed) && $signed !== '') {
            return self::signatureAgent($signed);
        }
        if (
            preg_match(self::DRIVEN_BROWSERS, $userAgent) === 1
            || preg_match(self::AGENT_SHAPED, $userAgent) === 1
        ) {
            return AgentCatalog::UNKNOWN_ID;
        }

        return null;
    }

    /**
     * The agent a Signature-Agent header names: a quoted https URL, alone
     * ("https://chatgpt.com") or labelled (g="https://agent.bot.goog"). A URL
     * with a path does not name its host's operator (section 5.5 of the draft).
     */
    private static function signatureAgent(string $header): int
    {
        if (
            strlen($header) > 1024
            || preg_match_all('/"(https:\/\/[^"\s]{1,255})"/i', $header, $urls) !== 1
        ) {
            return AgentCatalog::UNKNOWN_ID;
        }
        $origin = strtolower(rtrim($urls[1][0], '/'));

        return AgentCatalog::SIGNATURE_AGENTS[$origin] ?? AgentCatalog::UNKNOWN_ID;
    }
}
