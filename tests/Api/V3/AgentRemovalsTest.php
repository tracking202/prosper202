<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\ErrorCode;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Support\AgentRemovals;
use Api\V3\Support\ScopeRefusal;
use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\RouteTool;

/**
 * Who counts as an AI agent, and what of its writes waits for a person.
 * AgentRemovalsServedIntegrationTest holds index.php to asking it.
 */
final class AgentRemovalsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: bool, 2: ?string, 3: bool}> key source, signed in, header, held */
    public static function callers(): array
    {
        return [
            'an AI connection\'s key' => [ScopeRefusal::AI_CONNECTION, false, null, true],
            'a key whose kind could not be read' => [ScopeRefusal::UNKNOWN, false, null, true],
            'an ordinary key' => [ScopeRefusal::API_KEY, false, null, false],
            'an ordinary key, a blank header' => [ScopeRefusal::API_KEY, false, '  ', false],
            'an ordinary key that says it is an agent' => [ScopeRefusal::API_KEY, false, 'p202-mcp', true],
            'the header with any value' => [ScopeRefusal::API_KEY, false, '0', true],
            'an AI connection\'s key that says it is not' => [ScopeRefusal::AI_CONNECTION, false, '', true],
            'a person signed in' => [ScopeRefusal::UNKNOWN, true, null, false],
        ];
    }

    /** @dataProvider callers */
    public function testWhoIsHeld(string $source, bool $signedIn, ?string $header, bool $held): void
    {
        $removals = new AgentRemovals(static fn (): string => $source, $signedIn, $header);
        self::assertSame($held, $removals->byAgent());
        self::assertSame($held, self::refused(static fn () => $removals->refuseWrite('DELETE', '/campaigns/3', [], true)) !== null);
        self::assertSame($held, self::refused(static fn () => $removals->refuseLeftOut('a rule', [1])) !== null);
    }

    public function testEveryRemovingWriteIsHeldAndNoOther(): void
    {
        $agent = new AgentRemovals(static fn (): string => ScopeRefusal::AI_CONNECTION, false, null);
        $checked = 0;
        foreach (RouteTool::REMOVING as $method => $patterns) {
            foreach ($patterns as $pattern) {
                $path = str_replace('[^/]+', '7', substr($pattern, 2, -3));
                $e = self::refused(static fn () => $agent->refuseWrite(strtolower($method), $path, [], false));
                // A rule set is asked where it is compared with the stored rules.
                self::assertSame(RouteTool::isRuleSet($method, $path), $e === null, "$method $path");
                $apply = self::refused(static fn () => $agent->refuseApply(['method' => $method, 'path' => $path, 'payload' => []]));
                self::assertSame(RouteTool::isRuleSet($method, $path), $apply === null, "apply $method $path");
                $checked++;
            }
        }
        self::assertGreaterThan(10, $checked);
        self::assertNotNull(self::refused(static fn () => $agent->refuseWrite('POST', '/sync/jobs', ['prune' => true], false)));
        foreach ([['PUT', '/campaigns/3'], ['POST', '/campaigns'], ['GET', '/campaigns/3'], ['POST', '/sync/jobs'], ['POST', '/agent-guard/kill']] as [$method, $path]) {
            self::assertNull(self::refused(static fn () => $agent->refuseWrite($method, $path, [], true)), "$method $path");
            self::assertNull(self::refused(static fn () => $agent->refuseApply(['method' => $method, 'path' => $path, 'payload' => []])), "apply $method $path");
        }
    }

    public function testAWriteThatRemovesNothingNeverReadsTheKey(): void
    {
        $asked = 0;
        $removals = new AgentRemovals(static function () use (&$asked): string {
            $asked++;

            return ScopeRefusal::AI_CONNECTION;
        }, false, null);
        $removals->refuseWrite('PUT', '/campaigns/3', ['aff_campaign_payout' => 2], true);
        $removals->refuseApply(['method' => 'POST', 'path' => '/campaigns', 'payload' => []]);
        self::assertSame(0, $asked);
        self::refused(static fn () => $removals->refuseWrite('DELETE', '/campaigns/3', [], true));
        self::refused(static fn () => $removals->refuseWrite('DELETE', '/campaigns/4', [], true));
        self::assertSame(1, $asked);
    }

    public function testTheRefusalSaysWhatToDoNext(): void
    {
        $agent = new AgentRemovals(static fn (): string => ScopeRefusal::AI_CONNECTION, false, null);
        $canPropose = self::refused(static fn () => $agent->refuseWrite('DELETE', '/campaigns/3', [], true));
        $cannot = self::refused(static fn () => $agent->refuseWrite('DELETE', '/destinations/3', [], false));
        self::assertNotNull($canPropose);
        self::assertNotNull($cannot);
        self::assertSame([403, ErrorCode::PERSON_APPROVAL_REQUIRED, true], [$canPropose->getHttpStatus(), $canPropose->errorCode(), $canPropose->getDetails()['stageable']]);
        self::assertStringContainsString('staged=1', $canPropose->getMessage());
        self::assertFalse($cannot->getDetails()['stageable']);
        self::assertStringNotContainsString('staged=1', $cannot->getMessage());
        // An older CLI reads a 403 naming a scope as a key that needs more access.
        self::assertStringNotContainsStringIgnoringCase('scope', $canPropose->getMessage() . $cannot->getMessage());
    }

    public function testAnApplyRemovesOnlyWhatItsPreviewNamed(): void
    {
        $change = ['change_id' => 'chg_1', 'method' => 'PUT', 'path' => '/rotators/7/rules', 'payload' => ['rules' => []]];
        $agent = new AgentRemovals(static fn (): string => ScopeRefusal::AI_CONNECTION, false, null);
        $agent->refuseApply($change);
        self::assertNull(self::refused(static fn () => $agent->refuseLeftOut('a rule', [])), 'it leaves nothing out');
        $refused = self::refused(static fn () => $agent->refuseLeftOut('a rule', [4]));
        self::assertNotNull($refused);
        self::assertSame(['source' => 'apply', 'stageable' => true, 'change_id' => 'chg_1'], $refused->getDetails());
        self::assertStringContainsString('p202 change apply chg_1', $refused->getMessage());

        $person = static function (?array $preview, array $leftOut) use ($change): void {
            $removals = new AgentRemovals(static fn (): string => ScopeRefusal::API_KEY, false, null);
            $removals->refuseApply($change + ['preview' => $preview]);
            $removals->refuseLeftOut('a rule', $leftOut);
        };
        $person(['removes' => [4, 5]], [5]);
        $person(['removes' => [4, 5]], []);
        $person(null, [4]); // recorded without a preview: nothing to compare with
        $this->expectException(\Api\V3\Exception\ConflictException::class);
        $person(['removes' => [4]], [4, 6]);
    }

    /** @param callable(): mixed $call */
    private static function refused(callable $call): ?GuardRefusedException
    {
        try {
            $call();
        } catch (GuardRefusedException $e) {
            return $e;
        }

        return null;
    }
}
