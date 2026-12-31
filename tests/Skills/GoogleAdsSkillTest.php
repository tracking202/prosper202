<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;

/**
 * The google-ads-with-prosper202 skill names tools of two servers, and an
 * agent sends what it says. Google's are held to what its server answered
 * (tests/fixtures/google-ads-mcp/tools.json), Prosper202's to the MCP
 * catalogue. It is instructions: whether an agent waits for a yes is not
 * something this can show.
 */
final class GoogleAdsSkillTest extends TestCase
{
    private static function skill(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/.claude/skills/google-ads-with-prosper202/SKILL.md');
    }

    /** @return array<string, array{writes: bool, required: list<string>, args: array<string, list<string>|null>}> */
    private static function googleTools(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/google-ads-mcp/tools.json'),
            true,
            16,
            JSON_THROW_ON_ERROR
        )['tools'];
    }

    public function testEveryToolItNamesIsOneOfTheTwoServers(): void
    {
        preg_match_all('/`((?:customers|search|metadata|labels|assets|criteria)_[a-z_]+)`/', self::skill(), $m);
        $google = array_values(array_unique($m[1]));
        self::assertContains('criteria_manage_negative_keywords', $google);
        self::assertSame([], array_diff($google, array_keys(self::googleTools()), ['search_term_view']));

        $go = dirname(__DIR__, 2) . '/go-cli/cmd/';
        $catalogue = file_get_contents($go . 'mcp_catalog.go') . file_get_contents($go . 'mcp_deferred.go');
        preg_match_all('/`((?:report|agent|ppc|click|tracker|destination|get)_[a-z_]+|whoami)`/', self::skill(), $m);
        $fields = ['ppc_account_id', 'ppc_network_id', 'click_view'];
        foreach (array_diff(array_unique($m[1]), $fields) as $tool) {
            self::assertStringContainsString('"' . $tool . '"', $catalogue, $tool);
        }
    }

    /** @return array<string, array{string, array<string, string>}> tool => the arguments the skill gives it */
    public static function changes(): array
    {
        return [
            'negatives' => ['criteria_manage_negative_keywords', ['operation' => 'CREATE', 'level' => 'AD_GROUP']],
            'negatives, whole campaign' => ['criteria_manage_negative_keywords', ['operation' => 'CREATE', 'level' => 'CAMPAIGN']],
            'taking one out' => ['criteria_manage_negative_keywords', ['operation' => 'REMOVE', 'level' => 'AD_GROUP']],
            'a label' => ['labels_manage_labels', ['operation' => 'CREATE']],
            'a label on a campaign' => ['labels_manage_label_associations', ['operation' => 'CREATE', 'association_type' => 'CAMPAIGN']],
            'a label on a keyword' => ['labels_manage_label_associations', ['operation' => 'CREATE', 'association_type' => 'AD_GROUP_CRITERION']],
        ];
    }

    /**
     * @dataProvider changes
     * @param array<string, string> $given
     */
    public function testEachChangeTakesTheValuesTheSkillGives(string $tool, array $given): void
    {
        $known = self::googleTools()[$tool];
        self::assertTrue($known['writes']);
        $skill = self::skill();
        foreach ($given as $argument => $value) {
            self::assertContains($value, $known['args'][$argument] ?? [], "$tool $argument");
            self::assertStringContainsString("`$argument", $skill);
            self::assertStringContainsString($value, $skill);
        }
        foreach ($known['required'] as $argument) {
            self::assertStringContainsString("`$argument", $skill, "$tool needs $argument");
        }
        foreach (['validate_only: false`', 'checksum`', 'login_customer_id`'] as $argument) {
            self::assertArrayHasKey(strtok($argument, ':`'), $known['args']);
            self::assertStringContainsString("`$argument", $skill);
        }
    }

    /** What the skill says no tool does, none does: a server that gains one makes this the place to change. */
    public function testNoToolOfGooglesChangesABudgetABidOrWhatRuns(): void
    {
        foreach (self::googleTools() as $name => $tool) {
            if ($tool['writes']) {
                self::assertDoesNotMatchRegularExpression('/budget|bid|status|pause|enable|campaign/', $name);
                self::assertArrayNotHasKey('budget', $tool['args'], $name);
            }
        }
        self::assertStringContainsString("No tool in Google's server.", self::skill());
    }

    public function testAChangeIsProposedShownAndCommittedInThatOrder(): void
    {
        $skill = self::skill();
        $at = array_map(static fn (string $step): int => (int) strpos($skill, $step), ['**Propose.**', '**Show it and wait.**', '**Commit only what was approved.**', '**Read it back.**']);
        self::assertNotContains(0, $at);
        $sorted = $at;
        sort($sorted);
        self::assertSame($sorted, $at);
    }
}
