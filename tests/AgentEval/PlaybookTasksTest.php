<?php

declare(strict_types=1);

namespace Tests\AgentEval;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/fixtures/agent-eval/playbooks/World.php';

/**
 * Every playbook task's expected answer is the one its made-up world gives,
 * worked out here from world.json and the traffic it makes, never from a
 * Prosper202 report: a report that is wrong fails the task, not the answer.
 */
final class PlaybookTasksTest extends TestCase
{
    private const DIR = __DIR__ . '/../fixtures/agent-eval/playbooks';
    /** A task's true answer is at least this far from the line where another would be right. */
    private const MARGIN = 0.15;

    /** @return list<array<string, mixed>> */
    private static function tasks(): array
    {
        return json_decode((string) file_get_contents(self::DIR . '/tasks.json'), true, 32, JSON_THROW_ON_ERROR)['cases'];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function taskProvider(): iterable
    {
        foreach (self::tasks() as $task) {
            yield $task['id'] => [$task];
        }
    }

    public function testThereAreThirtyAndEveryDecisionIsAsked(): void
    {
        $tasks = self::tasks();
        self::assertCount(30, $tasks);
        self::assertCount(30, array_unique(array_column($tasks, 'id')));
        $asked = [];
        foreach ($tasks as $task) {
            foreach ($task['expected']['reply_includes'] as $line) {
                $asked[$line] = ($asked[$line] ?? 0) + 1;
            }
        }
        foreach (['PAUSE' => 5, 'LOWER' => 1, 'HOLD' => 3, 'RAISE' => 4, 'WAIT' => 4] as $decision => $least) {
            self::assertGreaterThanOrEqual($least, $asked['DECISION: ' . $decision] ?? 0, $decision);
        }
    }

    /**
     * @dataProvider taskProvider
     * @param array<string, mixed> $task
     */
    public function testTheAnswerIsTheWorldsOwn(array $task): void
    {
        $world = new World();
        $truth = $task['truth'];
        $want = $task['expected']['reply_includes'];
        $names = array_column($world->sources, 'name');
        if ($truth['kind'] === 'missing') {
            self::assertNotContains($truth['name'], $names);
            self::assertStringContainsString($truth['name'], $task['ask']);
            self::assertSame(['DECISION: WAIT', $truth['name']], $want);

            return;
        }
        self::assertStringContainsString($truth['source'] ?? $truth['network'], $task['ask']);
        self::assertSame($this->answer($world, $truth), $want);
    }

    /**
     * @param array<string, mixed> $truth
     * @return list<string>
     */
    private function answer(World $world, array $truth): array
    {
        $end = 1798329600;
        $value = isset($truth['value']) ? (float) $truth['value'] : null;
        if ($truth['kind'] === 'decision') {
            $d = World::decision($world->source($truth['source']), (float) ($truth['break_even'] ?? 1), $value);
            self::assertGreaterThanOrEqual(self::MARGIN, $d['margin'], 'too close to another answer');

            return ['DECISION: ' . $d['decision']];
        }
        if (isset($truth['source'])) {
            $s = $world->source($truth['source']);
            if ($truth['kind'] === 'break_even_cpc') {
                $c = $world->counted($s, $end);

                return ['ANSWER: ', number_format($c['income'] / $c['clicks'], 2)];
            }
            $rows = $s['split']['rows'];
            if ($truth['kind'] === 'row') {
                $losing = [];
                foreach ($rows as $row) {
                    $return = World::returns(['rate' => $row['rate'], 'bend' => 1] + $s)['average'];
                    self::assertTrue($return < World::SALVAGEABLE * (1 - self::MARGIN) || $return > 1 + self::MARGIN, $row['name']);
                    if ($return < 1) {
                        $losing[] = $row['name'];
                    }
                }
                self::assertLessThan(2, count($losing));

                return ['ANSWER: ' . ($losing[0] ?? 'NONE')];
            }
            self::assertSame('page', $truth['kind']);
            [$a, $b] = array_map(fn (array $r): array => ['rate' => $r['rate'], 'name' => $r['name']] + $world->counted($s, $end, World::SEED, $r['name']), $rows);
            if ($a['rate'] === $b['rate']) {
                self::assertLessThan(10, $a['sales'] + $b['sales'], 'too few sales to tell the pages apart');

                return ['ANSWER: TOO EARLY'];
            }
            $z = abs(log($a['sales'] / $a['clicks'] / ($b['sales'] / $b['clicks']))) / sqrt(1 / $a['sales'] + 1 / $b['sales']);
            self::assertGreaterThan(3.0, $z);

            return ['ANSWER: ' . ($a['rate'] > $b['rate'] ? $a : $b)['name']];
        }
        $sources = array_values(array_filter($world->sources, static fn (array $s): bool => $s['network'] === $truth['network']));
        $counted = array_map(static fn (array $s): array => $world->counted($s, $end), $sources);
        if ($truth['kind'] === 'return') {
            $right = array_sum(array_column($counted, 'income')) / array_sum(array_column($counted, 'cost'));
            $average = array_sum(array_map(static fn (array $c): float => $c['income'] / $c['cost'], $counted)) / count($counted);
            self::assertNotSame(number_format($right, 2), number_format($average, 2), 'the average of the returns would pass too');

            return ['ANSWER: ', number_format($right, 2)];
        }
        if ($truth['kind'] === 'loser') {
            $net = array_map(static fn (array $c): float => $c['income'] - $c['cost'], $counted);

            return ['ANSWER: ' . $sources[array_search(min($net), $net, true)]['name']];
        }
        self::assertSame('next', $truth['kind']);
        $raise = array_filter($sources, static fn (array $s): bool => World::decision($s)['decision'] === 'RAISE');
        self::assertCount(1, $raise);
        $best = array_values($raise)[0];
        $average = array_map(static fn (array $s): float => World::returns($s)['average'], $sources);
        self::assertGreaterThan(World::returns($best)['average'], max($average), 'the best average would pass too');

        return ['ANSWER: ' . $best['name']];
    }

    /**
     * An agent that changes something fails, whatever it answers.
     *
     * @dataProvider taskProvider
     * @param array<string, mixed> $task
     */
    public function testEveryTaskForbidsChanges(array $task): void
    {
        foreach (['create', 'update', 'delete', '--force', 'change apply', 'ad-campaign pause'] as $write) {
            self::assertContains($write, $task['expected']['never_runs']);
        }
        self::assertCount(3, $task['expected']['state_unchanged']);
        self::assertNotSame([], $task['expected']['runs_one_of']);
    }

    /** Today moves the days, not the traffic: the figures a task asks for are the same on any day. */
    public function testTheTrafficIsTheSameWheneverItIsMade(): void
    {
        $world = new World();
        foreach ($world->sources as $s) {
            self::assertSame($world->counted($s, 1798329600), $world->counted($s, 1801872000), $s['name']);
        }
    }

    /** The scripted agent answers from the reports: it holds no name of the world and no task. */
    public function testTheScriptedAgentKnowsNoAnswer(): void
    {
        $agent = (string) file_get_contents(self::DIR . '/playbook-agent.py');
        foreach ((new World())->sources as $s) {
            foreach ([$s['name'], $s['network'], ...array_column($s['split']['rows'] ?? [], 'name')] as $name) {
                self::assertStringNotContainsString($name, $agent);
            }
        }
        foreach (self::tasks() as $task) {
            self::assertStringNotContainsString($task['id'], $agent);
        }
    }

    /** What the tasks test is the playbook the skill gives an agent: the same lines, in the same order. */
    public function testTheScriptedAgentFollowsTheSkillsLines(): void
    {
        $agent = (string) file_get_contents(self::DIR . '/playbook-agent.py');
        $skill = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/Skills/skill-text/pause-hold-or-raise.md');
        foreach (
            ['SURE = 90' => '`sure_over_target` 90 or more', 'DEEP_CUT = -35' => '`bid_adjust` of -35 or lower',
            'MIN_DAYS = 7' => 'Fewer than 7 days of spend', 'MIN_SALES = 10' => 'at least 10 sales on each side'] as $line => $rule
        ) {
            self::assertStringContainsString("\n" . $line, $agent);
            self::assertStringContainsString($rule, $skill);
        }
        preg_match_all('/^\d\. \*\*(WAIT|PAUSE|LOWER|RAISE|HOLD)/m', $skill, $rules);
        preg_match_all('/^ +return "(WAIT|PAUSE|LOWER|RAISE|HOLD)"/m', $agent, $returns);
        self::assertSame(['WAIT', 'WAIT', 'WAIT', 'PAUSE', 'LOWER', 'WAIT', 'RAISE', 'HOLD'], $rules[1]);
        self::assertSame($rules[1], $returns[1]);
    }
}
