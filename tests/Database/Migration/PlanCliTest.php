<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use PHPUnit\Framework\TestCase;

/** bin/p202-upgrade-plan on saved schemas; UpgradePlanIntegrationTest runs it on a database. */
final class PlanCliTest extends TestCase
{
    use SchemaOnPaper;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    private function file(mixed $data): string
    {
        $file = tempnam(sys_get_temp_dir(), 'p202-plan-');
        self::assertNotFalse($file);
        file_put_contents($file, is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR));

        return $this->files[] = $file;
    }

    /** @return array{int, string, string} the status, what it printed, and what it complained of */
    private static function call(string ...$arguments): array
    {
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/p202-upgrade-plan', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    public function testASavedSchemaIsPlannedWithoutADatabase(): void
    {
        $schema = $this->file(self::database('1.9.79', [], ['202_outbox' => null, '202_currency_changes' => null,
            '202_aff_campaigns' => self::table('202_aff_campaigns', ['aff_campaign_currency_notice' => null]),
            '202_clicks' => self::table('202_clicks', ['theirs' => []])], ['trigger t on 202_clicks'])->toArray());
        [$status, $out, $err] = self::call('--schema=' . $schema);
        self::assertSame([0, ''], [$status, $err]);
        self::assertStringStartsWith('It is at version 1.9.79, and this code is 1.9.80.', $out);
        self::assertStringContainsString('make table 2', $out);
        self::assertStringContainsString("Your own changes, which are kept:\n  202_clicks column theirs", $out);
        self::assertStringContainsString("of your own, which are kept:\n  trigger t on 202_clicks\n", $out);

        [$status, $json] = self::call('--schema=' . $schema, '--json');
        self::assertSame(0, $status);
        $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['behind', true, true], [$plan['state'], $plan['may_run'], $plan['customized']]);

        $kept = $this->file($json);
        self::assertSame([0, "The plan still holds.\n", ''], self::call('--schema=' . $schema, '--check=' . $kept));
        $moved = $this->file(self::database('1.9.79', [])->toArray());
        [$status, $out] = self::call('--schema=' . $moved, '--check=' . $kept);
        self::assertSame(1, $status);
        self::assertStringContainsString('out of date', $out);
    }

    /**
     * @return array<string, array{int, string, list<string>}> the status, what is said, and the arguments; SCHEMA
     *        stands for a newer database's
     */
    public function answers(): array
    {
        return [
            'nothing may run' => [1, 'It is at version 1.9.81', ['--schema=SCHEMA']],
            'not an option' => [2, 'Not an option: --force', ['--force']],
            'an option without its file' => [2, 'Not an option: --schema', ['--schema']],
            'two that do not go together' => [2, 'do not go together', ['--schema=SCHEMA', '--save-schema=x']],
            'no such file' => [3, 'could not be read', ['--schema=/no/such/file']],
            'not JSON' => [3, 'is not JSON', ['--schema=' . __FILE__]],
            'JSON of something else' => [3, 'the plan has another format', ['--schema=SCHEMA', '--check=SCHEMA']],
            'help' => [0, 'Usage: bin/p202-upgrade-plan', ['--help']],
        ];
    }

    /**
     * @dataProvider answers
     * @param list<string> $arguments
     */
    public function testTheStatusSaysWhatCameOut(int $status, string $said, array $arguments): void
    {
        $schema = $this->file(self::database('1.9.81')->toArray());
        [$got, $out, $err] = self::call(...str_replace('SCHEMA', $schema, $arguments));
        self::assertSame($status, $got, $out . $err);
        self::assertStringContainsString($said, $status > 1 ? $err : $out);
        if ($status > 1) {
            self::assertSame('', $out);
        }
    }
}
