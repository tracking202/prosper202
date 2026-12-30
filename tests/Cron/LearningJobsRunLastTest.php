<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;

/**
 * The fatigue and payback learning jobs hold an account's history in memory.
 * Run before the hourly tier records its hour, one that ended the process
 * had the next minute's run take the whole tier again, that account first;
 * run before other jobs, it stopped them too. They run once each, after the
 * record and after every other job of the tier.
 */
final class LearningJobsRunLastTest extends TestCase
{
    public function testTheLearningJobsRunLastAfterTheHourIsRecorded(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../202-cronjobs/index.php');
        self::assertSame(1, preg_match('/^function RunHourlyCronJob\(\).*?^\}\n/ms', $source, $m));
        $tier = $m[0];
        $recorded = strpos($tier, "cronQuery(\$db, \$insert_sql, 'the hourly tier\\'s record of this hour\\'s run');");
        self::assertIsInt($recorded, 'the hourly tier records its hour');
        $calls = [];
        preg_match_all('/^\s+([A-Z][A-Za-z]+)\(\);$/m', $tier, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[1] as [$name, $at]) {
            $calls[] = [$name, $at];
        }
        foreach (['RunFatigueLearning', 'RunPaybackLearning'] as $job) {
            self::assertSame(1, substr_count($tier, $job . '();'), "$job runs once");
            self::assertGreaterThan($recorded, strpos($tier, $job . '();'), "$job runs after the hour is recorded");
        }
        $last = array_slice(array_column($calls, 0), -2);
        self::assertSame(['RunFatigueLearning', 'RunPaybackLearning'], $last, 'no job of the tier runs after them');
    }
}
