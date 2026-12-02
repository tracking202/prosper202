<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;

/**
 * The fatigue model exists twice: a JavaScript engine runs it in the
 * visitor's browser (fatigue-engine.js, the engine as published,
 * with the byte-order mark in its header cleaner written as ﻿) and
 * FatigueModel runs it on Prosper202's own figures. Two implementations of
 * one answer drift unless something compares them (CLAUDE.md #24), so this
 * runs the JavaScript engine under node on the same days and requires the same
 * answer: every ad's status, rates, odds, crossing and refresh date, in the
 * same order, and the account's trend.
 */
final class FatigueModelParityTest extends TestCase
{
    public function testTheAppAnswersWhatTheJavaScriptEngineAnswers(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('node is not installed; the JavaScript engine cannot be run here');
        }
        $cases = FatigueCases::all();
        $engineCases = array_map(static fn (array $case): array => [
            'data' => FatigueCases::forEngine($case['data']),
            'options' => (object) ($case['options'] + ['probes' => FatigueCases::PROBES]),
        ], $cases);
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/fatigue-engine-harness.js') . ' '
            . escapeshellarg(json_encode($engineCases, JSON_THROW_ON_ERROR)) . ' 2>&1';
        exec($command, $lines, $status);
        $out = implode("\n", $lines);
        self::assertSame(0, $status, "the JavaScript engine ran under node: $out");
        $js = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($js);
        self::assertCount(count($cases), $js);

        $statuses = [];
        foreach ($cases as $i => $case) {
            $ours = FatigueModel::analyze($case['data'], $case['options']);
            self::assertCount(count($js[$i]['ads']), $ours['ads'], "case $i");
            foreach ($js[$i]['ads'] as $j => $ad) {
                $mine = $ours['ads'][$j];
                $statuses[$ad['status']] = true;
                foreach ($ad as $key => $value) {
                    if ($key === 'fit') {
                        self::assertSame($value === null, !isset($mine['fit']), "case $i, {$ad['name']}: fitted");
                        foreach ($value ?? [] as $k => $v) {
                            self::assertNear($v, $mine['fit'][$k], "case $i, {$ad['name']}: fit $k");
                        }
                        continue;
                    }
                    self::assertNear($value, $mine[$key] ?? null, "case $i, {$ad['name']}: $key");
                }
            }
            $summary = $js[$i]['summary'];
            foreach ($summary as $key => $value) {
                if ($key === 'common') {
                    self::assertSame($value === null, $ours['common'] === null, "case $i: the account's trend");
                    foreach ($value ?? [] as $k => $v) {
                        self::assertNear($v, $ours['common'][$k], "case $i: common $k");
                    }
                    continue;
                }
                self::assertNear($value, $ours[$key], "case $i: $key");
            }
            foreach (FatigueCases::PROBES as $k => [$t, $df]) {
                self::assertNear($js[$i]['tcdf'][$k], FatigueModel::tCdf($t, $df), "tCdf($t, $df)");
            }
        }
        // The cases reach every status the JavaScript engine gives, so none is compared only by its absence.
        ksort($statuses);
        self::assertSame(['holding', 'off', 'rising', 'thin', 'wearing', 'worn'], array_keys($statuses));
    }

    private static function assertNear(mixed $js, mixed $ours, string $what): void
    {
        if (is_float($ours) && is_infinite($ours)) {
            $ours = $ours > 0 ? 'INF' : '-INF';
        }
        if (!is_int($js) && !is_float($js)) {
            self::assertSame($js, $ours, $what);

            return;
        }
        self::assertTrue(is_int($ours) || is_float($ours), "$what is a number, not " . var_export($ours, true));
        self::assertEqualsWithDelta((float) $js, (float) $ours, 1e-9 * max(1.0, abs((float) $js)), $what);
    }
}
