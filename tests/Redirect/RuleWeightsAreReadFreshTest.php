<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;

/**
 * The redirects read a rule's criteria, its destinations and their weights
 * uncached, so a change (an edit, "send everyone to the winner") takes the
 * very next visitor, and a click timed after it was matched and split by it.
 * A cached list lasts one minute under its SQL. Read as text: each fetch of
 * the variable both scripts build a list's SQL in passes 0.
 */
final class RuleWeightsAreReadFreshTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function scripts(): iterable
    {
        foreach (['rtr.php', 'offrtr.php'] as $script) {
            yield "$script, destinations" => [$script, '202_rotator_rules_redirects', 'rule_redirects_sql'];
            yield "$script, criteria" => [$script, '202_rotator_rules_criteria', 'criteria_sql'];
        }
    }

    /** @dataProvider scripts */
    public function testARuleIsReadUncached(string $script, string $table, string $variable): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tracking202/redirect/' . $script);
        self::assertSame(
            substr_count($source, $table),
            preg_match_all('/\$' . $variable . '\s*=\s*"[^;]*' . $table . '\b/', $source),
            "every read of $table is built in \$$variable"
        );
        $fetch = '/\bp202PreparedRows?\(\s*\$db,\s*\$' . $variable . ',\s*\[.*?\](?:\s*,\s*(\w+))?\s*,?\s*\);/s';
        self::assertSame(substr_count($source, $table), preg_match_all($fetch, $source, $calls), "each \$$variable is fetched once, prepared");
        self::assertSame(['0'], array_values(array_unique($calls[1])), "$script reads $table through the cache");
    }

    /** rtr.php records this time for the click: a rule saved after it is a rule the click was not sent by. */
    public function testTheClicksTimeIsTakenBeforeItsRuleIsRead(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tracking202/redirect/rtr.php');
        self::assertSame(1, substr_count($source, '$rtrSplitReadAt = time();'));
        self::assertLessThan(strpos($source, '$criteria_sql = '), strpos($source, '$rtrSplitReadAt = time();'));
        self::assertGreaterThan(strpos($source, 'foreach ($rule_row as $rule) {'), strpos($source, '$rtrSplitReadAt = time();'));
        self::assertStringContainsString("\$redirect_array['click_time'] = \$rtrSplitReadAt;", $source);
    }
}
