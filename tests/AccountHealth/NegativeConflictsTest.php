<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountAudit;
use Prosper202\AccountHealth\ExportReader;

/**
 * The negative-keyword conflict check reads its negatives through an index
 * so a large export finishes; it has to find what reading every negative
 * against every keyword finds, the same negative first, in the same order:
 * with negatives repeated, in other ad groups, at campaign level naming an
 * ad group, written as [exact] or "phrase", and with names that read as
 * numbers.
 */
final class NegativeConflictsTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 2, 3, 5, 8, 13, 21, 34] as $seed) {
            yield "seed $seed" => [$seed];
        }
    }

    /** @dataProvider seeds */
    public function testFindsWhatReadingEveryPairFinds(int $seed): void
    {
        mt_srand($seed);
        $words = ['roof', 'Roof', 'repair', 'leak', 'free', 'cheap', 'near', 'me', '12', '012', 'gutter'];
        $camps = ['A', 'a', 'B', '', '12', '012'];
        $groups = ['G1', 'g1', 'G2', '12', '012', ''];
        $pick = static fn (int $n): string => implode(' ', array_map(static fn (): string => $words[mt_rand(0, count($words) - 1)], range(1, $n)));
        $kw = "Campaign,Ad group,Keyword,Match type,Status\n";
        for ($i = 0; $i < 300; $i++) {
            $kw .= $camps[mt_rand(0, 5)] . ',' . $groups[mt_rand(0, 5)] . ',' . $pick(mt_rand(1, 4)) . ',' . ['Exact match', 'Phrase match', 'Broad match'][mt_rand(0, 2)] . ',' . (mt_rand(0, 5) === 0 ? 'Paused' : 'Enabled') . "\n";
        }
        $negs = [];
        for ($i = 0; $i < 160; $i++) {
            if ($negs !== [] && mt_rand(0, 3) === 0) {
                $negs[] = $negs[mt_rand(0, count($negs) - 1)];
                continue;
            }
            $t = $pick(mt_rand(1, 3));
            $m = ['Exact', 'Phrase', 'Broad', 'Campaign negative phrase', 'Campaign negative exact', ''][mt_rand(0, 5)];
            if ($m === '') {
                $t = ['[' . $t . ']', '"' . $t . '"', $t][mt_rand(0, 2)];
            }
            $negs[] = $camps[mt_rand(0, 5)] . ',' . $groups[mt_rand(0, 5)] . ',' . $t . ',' . $m;
        }
        $neg = "Campaign,Ad group,Negative keyword,Match type\n" . implode("\n", $negs) . "\n";
        $d = ExportReader::read($kw . "\n" . $neg);

        $expected = [];
        foreach ($d->keywords as $k) {
            if (!$k->live) {
                continue;
            }
            foreach ($d->negatives as $n) {
                if ($n->campaign !== '' && $n->campaign !== $k->campaign) {
                    continue;
                }
                if ($n->level === 'adgroup' && $n->adgroup !== '' && $n->adgroup !== $k->adgroup) {
                    continue;
                }
                if (AccountAudit::negativeBlocks($n, $k->text)) {
                    $expected[] = [$k, $n];
                    break;
                }
            }
        }

        self::assertNotEmpty($expected, 'the generated export has conflicts to find');
        self::assertSame($expected, AccountAudit::negativeConflicts($d));
    }
}
