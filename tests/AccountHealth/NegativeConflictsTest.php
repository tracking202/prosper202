<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountAudit;
use Prosper202\AccountHealth\AccountExport;
use Prosper202\AccountHealth\ExportReader;

/**
 * The negative-keyword conflict check reads its negatives through an index
 * so a large export finishes; it has to find what reading every negative
 * against every keyword finds, the same negative first, in the same order:
 * with negatives repeated, in other ad groups, at campaign level naming an
 * ad group, written as [exact] or "phrase", and with names that read as
 * numbers; with words repeated, phrase negatives as long as a keyword or
 * longer, with the phrase automaton holding all of them, none, or only
 * the first few words' worth (the rest found by hash), and with the sets of
 * keywords broad negatives name held as bits, as lists, or the three
 * largest as bits and the rest as lists.
 */
final class NegativeConflictsTest extends TestCase
{
    /** @return iterable<string, array{int, string, int, int}> */
    public static function seeds(): iterable
    {
        // Up to 300 live keywords: a set as bits is at most 38 bytes (and 64 counted for its string), so a budget of 306 holds three.
        foreach (['narrow', 'wide', 'sparse'] as $vocabulary) {
            foreach ([AccountAudit::PHRASE_NODES, 0, 3] as $nodes) {
                foreach ([AccountAudit::BIT_BYTES, 0, 3 * (38 + 64)] as $bits) {
                    foreach ([1, 2, 3, 5, 8, 13] as $seed) {
                        yield "$vocabulary, $nodes phrase words, $bits bit bytes, seed $seed" => [$seed, $vocabulary, $nodes, $bits];
                    }
                }
            }
        }
    }

    /** @dataProvider seeds */
    public function testFindsWhatReadingEveryPairFinds(int $seed, string $vocabulary, int $nodes, int $bits): void
    {
        mt_srand($seed);
        $wide = $vocabulary !== 'narrow';
        $words = $wide ? ['a', 'b', 'c', 'A', '12', '012', 'a a', 'b a', 'x'] : ['roof', 'Roof', 'repair', 'leak', 'free', 'cheap', 'near', 'me', '12', '012', 'gutter'];
        $camps = ['A', 'a', 'B', '', '12', '012'];
        $groups = ['G1', 'g1', 'G2', '12', '012', ''];
        $pick = static fn (int $n): string => implode(' ', array_map(static fn (): string => $words[mt_rand(0, count($words) - 1)], range(1, $n)));
        $kw = "Campaign,Ad group,Keyword,Match type,Status\n";
        for ($i = 0; $i < 300; $i++) {
            $kw .= $camps[mt_rand(0, 5)] . ',' . $groups[mt_rand(0, 5)] . ',' . $pick(mt_rand(1, $wide ? 6 : 4)) . ',' . ['Exact match', 'Phrase match', 'Broad match'][mt_rand(0, 2)] . ',' . (mt_rand(0, 5) === 0 ? 'Paused' : 'Enabled') . "\n";
        }
        $negs = [];
        for ($i = 0, $count = $vocabulary === 'sparse' ? 40 : 160; $i < $count; $i++) {
            if ($negs !== [] && mt_rand(0, 3) === 0) {
                $negs[] = $negs[mt_rand(0, count($negs) - 1)];
                continue;
            }
            $t = $pick(mt_rand(1, $wide ? 7 : 3));
            $m = ['Exact', 'Phrase', 'Broad', 'Campaign negative phrase', 'Campaign negative exact', '', 'Campaign negative broad'][mt_rand(0, 6)];
            if ($m === '') {
                $t = ['[' . $t . ']', '"' . $t . '"', $t][mt_rand(0, 2)];
            }
            $negs[] = $camps[mt_rand(0, 5)] . ',' . $groups[mt_rand(0, 5)] . ',' . $t . ',' . $m;
        }
        $neg = "Campaign,Ad group,Negative keyword,Match type\n" . implode("\n", $negs) . "\n";
        $d = ExportReader::read($kw . "\n" . $neg);

        $expected = self::everyPair($d);
        self::assertNotEmpty($expected, 'the generated export has conflicts to find');
        self::assertSame(self::indexes($d, $expected), self::indexes($d, AccountAudit::negativeConflicts($d, $nodes, $bits)));
    }

    /**
     * A phrase negative as long as the longest keyword, ending where it
     * ends, and one starting where it starts after a run of the same word.
     */
    public function testAPhraseAsLongAsTheLongestKeywordBlocksIt(): void
    {
        $d = ExportReader::read("Campaign,Ad group,Keyword,Match type,Status\nc,g,a b c d,Broad match,Enabled\nc,g,a a a b,Broad match,Enabled\nc,g,b,Broad match,Enabled\n"
            . "\nCampaign,Ad group,Negative keyword,Match type\nc,,a b c d,Phrase\nc,,a a b,Phrase\n");
        $expected = self::everyPair($d);

        self::assertCount(2, $expected);
        foreach ([AccountAudit::PHRASE_NODES, 0] as $nodes) {
            self::assertSame(self::indexes($d, $expected), self::indexes($d, AccountAudit::negativeConflicts($d, $nodes)));
        }
    }

    /**
     * Each conflict as its keyword's and its negative's place in the export,
     * so a difference reads as numbers.
     *
     * @param list<array{\stdClass, \stdClass}> $hits
     * @return list<array{int, int}>
     */
    private static function indexes(AccountExport $d, array $hits): array
    {
        $keywords = array_flip(array_map('spl_object_id', $d->keywords));
        $negatives = array_flip(array_map('spl_object_id', $d->negatives));

        return array_map(static fn (array $h): array => [$keywords[spl_object_id($h[0])], $negatives[spl_object_id($h[1])]], $hits);
    }

    /** @return list<array{\stdClass, \stdClass}> */
    private static function everyPair(AccountExport $d): array
    {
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

        return $expected;
    }
}
