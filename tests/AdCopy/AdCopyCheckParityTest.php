<?php

declare(strict_types=1);

namespace Tests\AdCopy;

use PHPUnit\Framework\TestCase;
use Prosper202\AdCopy\AdCopyCheck;

/**
 * The ad copy checks were written first in JavaScript, for a checker that
 * runs in the browser; AdCopyCheck is their port. Two implementations of one
 * answer drift unless something compares them (CLAUDE.md #24), so
 * ad-copy-reference-answers.json holds each case's input beside what the
 * JavaScript answered, and AdCopyCheck has to give the same answer: how each
 * line was read and counted, every issue's code and severity in order, the
 * suggested line, and the totals. The wording of issues is not compared.
 * The reference checker is not in this repository.
 * One case differs on purpose: TikTok's 100 is a hard limit here (see
 * AdCopyCheck::FIELDS), where the reference read it as a cut-off.
 */
final class AdCopyCheckParityTest extends TestCase
{
    private const array SEVERITY = ['fix' => 'bad', 'check' => 'warn', 'good' => 'ok'];

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function cases(): array
    {
        $raw = file_get_contents(__DIR__ . '/ad-copy-reference-answers.json');
        self::assertIsString($raw);
        $cases = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        $out = [];
        foreach ($cases as $case) {
            $out[$case['name']] = [$case['input'], $case['answer']];
        }

        return $out;
    }

    public function testEveryReferenceCaseIsRead(): void
    {
        self::assertGreaterThanOrEqual(20, count(self::cases()));
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $input
     * @param array<string, mixed> $expected
     */
    public function testMatchesTheReferenceAnswer(array $input, array $expected): void
    {
        $answer = AdCopyCheck::checkCopy($input['copy'], $input['platforms'], $input['keywords'], $input['unlabeled_as']);

        self::assertSame($expected['format'], $answer['format']);
        self::assertSame($expected['skipped'], $answer['skipped']);
        self::assertSame($expected['ads_not_checked'], $answer['ads_not_checked']);
        self::assertSame($expected['summary'], $answer['summary']);
        self::assertSame(
            $expected['fields'],
            array_map(static fn (array $f): array => [
                'field' => $f['platform'] . '.' . $f['field'],
                'lines' => $f['lines'],
                'over' => $f['over'],
                'longest' => $f['longest'],
            ], $answer['fields'])
        );
        self::assertCount(count($expected['ads']), $answer['ads']);
        foreach ($expected['ads'] as $a => $ad) {
            $got = $answer['ads'][$a];
            self::assertSame($ad['label'], $got['label'], "ad $a label");
            self::assertSame($ad['issues'], self::codes($got['issues']), "ad $a issues");
            self::assertCount(count($ad['lines']), $got['lines'], "ad $a lines");
            foreach ($ad['lines'] as $l => $line) {
                $gl = $got['lines'][$l];
                $where = "ad $a line $l ({$line['text']})";
                self::assertSame($line['role'], $gl['role'], "$where role");
                self::assertSame($line['index'], $gl['index'], "$where index");
                self::assertSame($line['pin'], $gl['pin'], "$where pin");
                self::assertSame($line['text'], $gl['text'], "$where text");
                self::assertSame($line['guessed'], $gl['label_guessed'], "$where guessed");
                $counts = [];
                foreach ($gl['counts'] as $c) {
                    $counts[$c['platform'] . '.' . $c['field']] = $c['count'];
                }
                self::assertSame($line['counts'], $counts, "$where counts");
                self::assertSame($line['issues'], self::codes($gl['issues']), "$where issues");
                self::assertSame($line['fixed'], $gl['suggested'] ?? $gl['text'], "$where suggested");
                self::assertSame(max(0, $line['fixed_over']), $gl['suggested_still_over'], "$where still over");
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @return list<string>
     */
    private static function codes(array $issues): array
    {
        return array_map(static fn (array $i): string => $i['code'] . ':' . self::SEVERITY[$i['severity']], $issues);
    }
}
