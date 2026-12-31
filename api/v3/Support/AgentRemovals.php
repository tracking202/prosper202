<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Prosper202\AgentGuard\RouteTool;

/**
 * An AI agent never removes anything by itself, whatever its key may write:
 * its delete, merge or undo is refused until it is sent with staged=1, and a
 * person applies the proposal. What removes is RouteTool's list, the one the
 * AI agent limits check as a delete; this holds with the limits off.
 *
 * An agent is a key made by connecting an AI app, which this install knows
 * from the key itself, or a request that says it is one (HEADER, sent by
 * `p202 mcp`). The header only ever takes access away, so nothing is gained
 * by sending it. An agent that runs commands in a shell with an ordinary key
 * looks like a script and is not held: give it a key limited to read,stage.
 *
 * The write is refused, not proposed in its place: a client that knows
 * nothing of this reads any 2xx to its DELETE as done, and would tell the
 * person the record is gone.
 */
final class AgentRemovals
{
    /** As RequestContext looks a header up. */
    public const HEADER = 'x-p202-agent';

    private ?bool $agent = null;
    /** @var array<string, mixed>|null the staged change being applied */
    private ?array $applying = null;

    /** @param \Closure(): string $keySource ScopeRefusal::keySource() of the request's key, asked once and only for a write that removes */
    public function __construct(
        private readonly \Closure $keySource,
        private readonly bool $signedInBySession,
        private readonly ?string $declared,
    ) {
    }

    public static function forRequest(\mysqli $db, string $bearerKey, int $callerUserId, bool $signedInBySession, ?string $declared): self
    {
        return new self(
            static fn (): string => ScopeRefusal::keySource($db, $bearerKey, $callerUserId),
            $signedInBySession,
            $declared,
        );
    }

    /**
     * Whether an AI agent sent this request. A key whose kind could not be
     * read counts as one: a removal waits rather than runs on a guess.
     */
    public function byAgent(): bool
    {
        return $this->agent ??= ($this->declared !== null && trim($this->declared) !== '')
            || (!$this->signedInBySession && ($this->keySource)() !== ScopeRefusal::API_KEY);
    }

    /**
     * Refuses an agent's write that removes. A redirector's rule set and the
     * offer pools remove only what they leave out, which their handlers know
     * (refuseLeftOut()), so they pass here.
     *
     * @param array<array-key, mixed> $body
     * @throws GuardRefusedException
     */
    public function refuseWrite(string $method, string $path, array $body, bool $stageable): void
    {
        if (RouteTool::isRuleSet($method, $path) || !RouteTool::removesAnything($method, $path, $body) || !$this->byAgent()) {
            return;
        }
        throw $this->refusal(
            'An AI agent\'s delete, merge or undo waits for a person, so nothing was removed.',
            $stageable,
            'write'
        );
    }

    /**
     * Asked by a write that replaces a whole set, once it knows what the set
     * leaves out and no other writer can change that. An agent's is refused.
     * A person applying one removes what its preview named and nothing else:
     * what was added since the proposal was never shown to them.
     *
     * @param string $what what is left out, as "a rule the redirector has"
     * @param list<int|string> $leftOut
     * @throws GuardRefusedException
     * @throws ConflictException
     */
    public function refuseLeftOut(string $what, array $leftOut): void
    {
        if ($leftOut === []) {
            return;
        }
        if ($this->byAgent()) {
            throw $this->applying !== null
                ? $this->applyRefusal($this->applying)
                : $this->refusal(
                    "This write leaves out $what, which removes it, and an AI agent's removal waits for a person. "
                        . 'Nothing was written.',
                    true,
                    'write'
                );
        }
        $reviewed = $this->applying['preview']['removes'] ?? null;
        if (is_array($reviewed) && array_diff($leftOut, $reviewed) !== []) {
            throw new ConflictException(
                "This change was proposed before $what was added, and applying it would remove that too. "
                . 'Nothing was written: discard it and propose it again.'
            );
        }
    }

    /**
     * Refuses an agent applying a change that removes, its own or anyone's.
     *
     * @param array<string, mixed> $change the staged change as stored
     * @throws GuardRefusedException
     */
    public function refuseApply(array $change): void
    {
        $this->applying = $change;
        $method = (string) ($change['method'] ?? '');
        $path = (string) ($change['path'] ?? '');
        $body = is_array($change['payload'] ?? null) ? $change['payload'] : [];
        if (
            !RouteTool::isRuleSet($method, $path) && RouteTool::removesAnything($method, $path, $body)
            && $this->byAgent()
        ) {
            throw $this->applyRefusal($change);
        }
    }

    /** @param array<string, mixed> $change */
    private function applyRefusal(array $change): GuardRefusedException
    {
        $id = (string) ($change['change_id'] ?? '');
        return new GuardRefusedException(
            'This change removes something, so a person applies it, not an AI agent. It is still staged: ask the user '
                . "to approve it on Account › Proposed changes or with `p202 change apply $id`, or discard it.",
            ErrorCode::PERSON_APPROVAL_REQUIRED,
            ['source' => 'apply', 'stageable' => true, 'change_id' => $id]
        );
    }

    private function refusal(string $what, bool $stageable, string $source): GuardRefusedException
    {
        // "scope" is left out of the words on purpose: a CLI from before this
        // code reads a 403 naming it as a key that needs more access.
        return new GuardRefusedException($what . ($stageable
            ? ' Send it again with staged=1 to propose it: the user then approves it on Account › Proposed changes or with `p202 change apply <change_id>`. If you cannot, ask the user to do it on the install\'s pages.'
            : ' This one cannot be proposed, so ask the user to do it on the install\'s pages or with the p202 command line.'), ErrorCode::PERSON_APPROVAL_REQUIRED, [
            'source' => $source,
            'stageable' => $stageable,
        ]);
    }
}
