<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\FatigueController;
use PHPUnit\Framework\TestCase;

/**
 * POST /reports/fatigue/learn takes longer than PHP's default 30 seconds on
 * a large account, and a learning the limit ends is a fatal error with
 * nothing stored. It raises the limit to LEARN_SECONDS where it may, read
 * back, and refuses with a 503 before reading anything where it may not.
 * Each case runs in its own PHP, since the limit and disable_functions are
 * the process's.
 */
final class FatigueLearnTimeLimitTest extends TestCase
{
    /** @return array{0: string, 1: string} what the learning's check answered, and the limit after it */
    private static function check(string ...$ini): array
    {
        return self::inPhp('$m = new ReflectionMethod(' . var_export(FatigueController::class, true) . ', "timeForALearning");'
            . '$m->invoke(null);', ...$ini);
    }

    /** @return array{0: string, 1: string} */
    private static function inPhp(string $call, string ...$ini): array
    {
        $code = 'require ' . var_export(__DIR__ . '/../../../vendor/autoload.php', true) . ';'
            . 'try { ' . $call . ' echo "ran"; } catch (Api\V3\HttpException $e) {'
            . ' echo $e->getCode(), " ", $e->getMessage(); }'
            . 'echo "\n", ini_get("max_execution_time");';
        $args = [PHP_BINARY, '-n'];
        foreach ($ini as $setting) {
            $args[] = '-d';
            $args[] = $setting;
        }
        $args[] = '-r';
        $args[] = $code;
        $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $out . $err);
        $lines = explode("\n", $out);
        self::assertCount(2, $lines, $out . $err);

        return [$lines[0], $lines[1]];
    }

    public function testALowLimitIsRaisedForTheLearning(): void
    {
        self::assertSame(['ran', (string) FatigueController::LEARN_SECONDS], self::check('max_execution_time=30'));
    }

    public function testNoLimitOrAHigherOneIsLeftAsItIs(): void
    {
        self::assertSame(['ran', '0'], self::check('max_execution_time=0'));
        self::assertSame(['ran', '900'], self::check('max_execution_time=900'));
    }

    public function testALimitThatCannotBeRaisedRefusesBeforeAnythingRunsNamingTheCron(): void
    {
        [$answer, $limit] = self::check('max_execution_time=30', 'disable_functions=set_time_limit');
        self::assertStringStartsWith('503 A fatigue learning may take up to ' . FatigueController::LEARN_SECONDS
            . ' seconds and this server\'s PHP time limit (30 seconds) cannot be raised', $answer);
        self::assertStringContainsString('The hourly cron learns each account once a week', $answer);
        self::assertSame('30', $limit);

        // The route asks it first: an unconnected handle is never reached.
        self::assertSame([$answer, '30'], self::inPhp('(new ' . FatigueController::class . '(mysqli_init(), 1))->learn([]);',
            'max_execution_time=30', 'disable_functions=set_time_limit'));
    }
}
