<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;

/**
 * The redirects read a rule's destinations and their weights uncached, so
 * weights that change (an edit, "send everyone to the winner") take the very
 * next visitor. A cached list lasts three minutes under its SQL. Read as
 * text: each fetch of $rule_redirects_sql, the variable both scripts build
 * that list's SQL in, passes 0.
 */
final class RuleWeightsAreReadFreshTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield 'rtr.php' => ['rtr.php'];
        yield 'offrtr.php' => ['offrtr.php'];
    }

    /** @dataProvider scripts */
    public function testTheDestinationsAreReadUncached(string $script): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/tracking202/redirect/' . $script);
        self::assertSame(
            substr_count($source, '202_rotator_rules_redirects'),
            preg_match_all('/\$rule_redirects_sql\s*=\s*"[^;]*202_rotator_rules_redirects/', $source),
            'every read of the destinations is built in $rule_redirects_sql'
        );
        self::assertGreaterThan(0, preg_match_all('/memcache_mysql_fetch_assoc\(\$db, \$rule_redirects_sql([^)]*)\)/', $source, $calls));
        self::assertSame([', 0'], array_values(array_unique($calls[1])), "$script reads a rule's destinations through the cache");
    }
}
