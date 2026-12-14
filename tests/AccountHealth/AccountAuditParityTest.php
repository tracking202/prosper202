<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountAudit;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\Numbers;

/**
 * The account health checks were written first in JavaScript, for a checker
 * that runs in the browser; ExportReader and AccountAudit are their port.
 * Two implementations of one answer drift unless something compares them
 * (CLAUDE.md #24), so account-health-reference-answers.json holds each
 * export beside what the JavaScript answered, and the port has to give the
 * same answer word for word: what was read and skipped, the totals, every
 * check's status, evidence, items, money and fix, the score, and the fix
 * list. The reference checker is not in this repository. Two fixture
 * overrides cover incomplete totals that the reference silently summed.
 * The original answers are retained beside those corrections.
 *
 * The reference flags spend with no conversions at a fixed multiple of the
 * average cost per conversion, which chance alone crosses on a fifth of
 * keywords that sell alike; the port judges those three checks
 * (AccountAudit::ZERO_SALES) by ZeroSales instead. The parity is held with
 * the reference's rules asked for, and every other check is held to the
 * reference with the port's own (testOnlyTheZeroSalesChecksLeaveTheReference).
 */
final class AccountAuditParityTest extends TestCase
{
    /**
     * Where the port's words differ from the reference's on purpose: the
     * reference's text => the port's. The auto-tagging note names no click
     * id by its parameter, since a statement that names the gclid names
     * every ad click id (AdClickIdsTravelTogetherTest).
     */
    private const PORT_WORDING = [
        'Without it, gclid isn’t added and offline' => 'Without it, Google adds no click id to your links and offline',
    ];

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function cases(): array
    {
        $raw = file_get_contents(__DIR__ . '/account-health-reference-answers.json');
        self::assertIsString($raw);
        $cases = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        $out = [];
        foreach ($cases as $case) {
            $corrections = $case['port_corrections'] ?? [];
            $answer = array_replace($case['answer'], $corrections['answer'] ?? []);
            foreach ($corrections['checks'] ?? [] as $id => $fields) {
                $index = array_search($id, array_column($answer['results'], 'id'), true);
                self::assertNotFalse($index, "Correction names a reference check in {$case['name']}");
                $answer['results'][$index] = array_replace($answer['results'][$index], $fields);
            }
            $out[$case['name']] = [$case['export'], $answer];
        }

        return $out;
    }

    public function testEveryReferenceCaseIsRead(): void
    {
        $cases = self::cases();
        $raw = (string) file_get_contents(__DIR__ . '/account-health-reference-answers.json');
        foreach (array_keys(self::PORT_WORDING) as $words) {
            self::assertStringContainsString($words, json_encode(json_decode($raw, true), JSON_UNESCAPED_UNICODE), 'a wording difference still found in the reference');
        }
        self::assertGreaterThanOrEqual(20, count($cases));
        $errors = array_filter($cases, static fn (array $c): bool => isset($c[1]['error']));
        self::assertGreaterThanOrEqual(2, count($errors), 'exports the reader refuses');
        self::assertGreaterThanOrEqual(15, count($cases) - count($errors), 'exports the checks run on');
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $expected
     */
    public function testMatchesTheReferenceAnswer(string $export, array $expected): void
    {
        try {
            $d = ExportReader::read($export);
        } catch (\InvalidArgumentException $e) {
            self::assertSame($expected['error'] ?? null, $e->getMessage());

            return;
        }
        self::assertArrayNotHasKey('error', $expected, 'the reference refused this export');

        $audit = new AccountAudit('$', referenceRules: true);
        $a = $audit->audit($d);
        $n = static fn (float $x): ?float => is_finite($x) ? $x : null;
        $got = [
            'read' => $d->read,
            'skipped' => $d->skipped,
            'range' => $d->range,
            'cost' => $n($d->cost),
            'conv' => $n($d->conv),
            'cpa' => $n($d->cpa),
            'costFrom' => $d->costFrom,
            'score' => $a['score'],
            'raw' => $a['raw'],
            'grade' => $a['grade'],
            'checked' => $a['checked'],
            'pass' => $a['pass'],
            'warn' => $a['warn'],
            'fail' => $a['fail'],
            'na' => $a['na'],
            'skip' => $a['skip'],
            'issues' => array_column($a['issues'], 'id'),
            'biggest' => $a['biggest']['id'] ?? null,
            'results' => self::results($a['results']),
            'fixList' => $audit->fixList($a),
        ];
        // Through JSON, as the reference was written: 105.0 and 105 are one number there.
        $got = json_decode(json_encode($got, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $expected = json_decode(strtr(json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::PORT_WORDING), true, 512, JSON_THROW_ON_ERROR);

        foreach ($expected['results'] as $i => $r) {
            self::assertSame($r, $got['results'][$i] ?? null, "check {$r['id']}");
        }
        unset($expected['results'], $got['results']);
        self::assertSame($expected, $got);
    }

    /**
     * With the port's own rules every check but the three ZeroSales judges
     * answers as the reference does.
     *
     * @dataProvider cases
     * @param array<string, mixed> $expected
     */
    public function testOnlyTheZeroSalesChecksLeaveTheReference(string $export, array $expected): void
    {
        try {
            $d = ExportReader::read($export);
        } catch (\InvalidArgumentException) {
            self::assertArrayHasKey('error', $expected);

            return;
        }
        $got = json_decode(json_encode(self::results((new AccountAudit())->audit($d)['results']), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $expected = json_decode(strtr(json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::PORT_WORDING), true, 512, JSON_THROW_ON_ERROR);
        $compared = 0;
        foreach ($expected['results'] as $i => $r) {
            if (in_array($r['id'], AccountAudit::ZERO_SALES, true)) {
                self::assertSame($r['id'], $got[$i]['id']);
                if (in_array($r['s'], ['na', 'skip'], true)) {
                    self::assertSame($r, $got[$i], "check {$r['id']}: what it needs or why it does not apply is the reference's");
                }
                continue;
            }
            self::assertSame($r, $got[$i] ?? null, "check {$r['id']}");
            $compared++;
        }
        self::assertSame(count(AccountAudit::CHECKS) - count(AccountAudit::ZERO_SALES), $compared);
    }

    /**
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private static function results(array $results): array
    {
        return array_map(static fn (array $r): array => [
            'id' => $r['id'],
            's' => $r['s'],
            'ev' => $r['ev'] ?? null,
            'items' => $r['items'] ?? null,
            'money' => isset($r['money']) ? Numbers::round($r['money'] * 100) / 100 : null,
            'kind' => $r['kind'] ?? null,
            'copy' => $r['copy'] ?? null,
            'need' => $r['need'] ?? null,
            'why' => $r['why'] ?? null,
            'fix' => $r['fix'] ?? null,
        ], $results);
    }
}
