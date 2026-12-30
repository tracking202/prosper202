<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueInput;
use Prosper202\Report\Fatigue\FatigueModel;

/**
 * FatigueInput keeps of each ad only the days the model reads and folds the
 * rest, so a long window answers in bounded memory. Keeping fewer days must
 * change nothing: the answer is compared, whole and to the last bit, with
 * the answer over every day kept; and a year of 500 ads is answered under
 * the 128M a PHP request gets by default.
 */
final class FatigueInputTest extends TestCase
{
    public function testKeepingOnlyTheDaysReadAnswersTheSameToTheLastBit(): void
    {
        $read = 0;
        $kept = 0;
        foreach ([...self::longCases(), ...FatigueCases::all()] as $i => $case) {
            $opts = $case['options'];
            $data = $case['data'];
            $every = new FatigueInput($opts['settled'] ?? null, $opts['salesSettled'] ?? null, true);
            $some = new FatigueInput($opts['settled'] ?? null, $opts['salesSettled'] ?? null);
            foreach ($data['ads'] as $ad) {
                $every->add($ad);
                $some->add($ad);
            }
            $read += $some->daysRead();
            $kept += $some->daysKept();
            $all = FatigueModel::analyze(
                $every->data($data['has_spend'], $data['has_conv'], $data['first'], $data['last']),
                $opts
            );
            $few = FatigueModel::analyze(
                $some->data($data['has_spend'], $data['has_conv'], $data['first'], $data['last']),
                $opts
            );
            // serialize() writes every float to the last bit, INF and NAN included.
            self::assertSame(serialize($all), serialize($few), "case $i");
            self::assertSame(serialize($all), serialize(FatigueModel::analyze($data, $opts)), "case $i, as handed");
        }
        // Not a comparison of two inputs that kept the same days.
        self::assertLessThan($read / 4, $kept, "kept $kept of $read days");
    }

    /**
     * Yesterday's reads (one to three days back of the newest day) decide
     * only whether an ad fell on its own the day before, which seldom turns
     * an answer: each is compared directly, every ad's window and fit.
     */
    public function testEveryReadBackSeesTheSameDays(): void
    {
        $through = new \ReflectionMethod(FatigueModel::class, 'through');
        $judge = new \ReflectionMethod(FatigueModel::class, 'judge');
        foreach (self::longCases() as $i => $case) {
            $opts = $case['options'];
            $settled = $opts['settled'] ?? null;
            $salesSettled = $opts['salesSettled'] ?? $settled;
            $reads = [];
            foreach ([true, false] as $every) {
                $input = new FatigueInput($settled, $opts['salesSettled'] ?? null, $every);
                foreach ($case['data']['ads'] as $ad) {
                    $input->add($ad);
                }
                $data = $input->data(true, true, $case['data']['first'], $case['data']['last']);
                foreach ([0, 1, 2, 3] as $back) {
                    $then = $judge->invoke(
                        null,
                        $through->invoke(null, $data, $data['last'] - $back),
                        true,
                        true,
                        0.01,
                        0.02,
                        30.0,
                        'sales',
                        $settled === null ? null : $settled - $back,
                        $salesSettled === null ? null : $salesSettled - $back,
                        FatigueModel::prior($opts)
                    );
                    $reads[$every ? 'every' : 'kept'][$back] = serialize([
                        array_map(
                            static fn (array $a): array => [$a['win'], $a['fit'] ?? null, $a['own'] ?? null],
                            $then['ads']
                        ),
                        $then['drift'],
                        $then['account'],
                    ]);
                }
            }
            foreach ([0, 1, 2, 3] as $back) {
                self::assertSame($reads['every'][$back], $reads['kept'][$back], "case $i, $back days back");
            }
        }
    }

    public function testTheSumsAreFoldedForTheSettledDaysTheModelIsAsked(): void
    {
        $input = new FatigueInput(null, null);
        $input->add(FatigueCases::ad(new FatigueRandom(1), 'One', 40, 0, 1000, 0.02, 0.0, 0.003, 0.3));
        $data = $input->data(true, true);
        $this->expectException(\LogicException::class);
        FatigueModel::analyze($data, ['salesSettled' => $data['last'] - 2]);
    }

    public function testDaysOutOfOrderAreRefused(): void
    {
        $ad = FatigueCases::ad(new FatigueRandom(2), 'One', 10, 0, 1000, 0.02, 0.0, 0.003, 0.3);
        $ad['days'] = array_reverse($ad['days']);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not in order');
        (new FatigueInput(null, null))->add($ad);
    }

    /**
     * 500 ads a year and five years long, at the limit a PHP request gets
     * by default; before FatigueInput a year of 250 ads ran out.
     */
    public function testFiveHundredAdsOfFiveYearsFitInTheDefaultMemoryLimit(): void
    {
        foreach ([365, 1826] as $days) {
            $out = [];
            $status = 0;
            exec(
                escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M '
                    . escapeshellarg(__DIR__ . '/fatigue-memory-child.php') . " 500 $days 2>&1",
                $out,
                $status
            );
            $text = implode("\n", $out);
            self::assertSame(0, $status, "500 ads of $days days: $text");
            $r = json_decode((string) end($out), true);
            self::assertIsArray($r, $text);
            self::assertSame('128M', $r['limit']);
            self::assertSame(500, $r['ads']);
            self::assertGreaterThan(300, $r['judged']);
            $expected = 0;
            for ($i = 0; $i < 500; $i++) {
                $expected += $days - ($i % 5 === 0 ? intdiv($days, 2) : 0) - ($i % 17 === 0 ? 6 : 0);
            }
            self::assertSame($expected, $r['days_read'], 'every day was read');
            self::assertLessThan(50 * 500, $r['days_kept'], 'about 45 days an ad are kept');
            self::assertLessThan(64.0, $r['peak_mb'], "500 ads of $days days: peak");
            self::assertLessThan(60.0, $r['seconds'], "500 ads of $days days: time");
        }
    }

    /**
     * Long windows with what the API hands the model and the JavaScript
     * engine has not: settled days for the trend, ads whose sales are not
     * counted.
     *
     * @return list<array{data: array<string, mixed>, options: array<string, mixed>}>
     */
    private static function longCases(): array
    {
        $out = [];
        foreach ([[400, 20261215], [120, 20261216], [800, 20261217], [36, 20261218]] as [$days, $seed]) {
            $ads = FatigueCases::longHistory(new FatigueRandom($seed), $days);
            $ads[1]['has_conv'] = false;
            $data = FatigueCases::data($ads, true, true);
            $last = $data['last'];
            $options = [
                [],
                ['settled' => $last - 2, 'salesSettled' => $last - 2, 'events' => 'sales'],
                ['salesSettled' => $last - 5, 'target' => 25.0],
                ['settled' => $last - 1, 'salesSettled' => $last - 4, 'lead' => 12],
                // Settled days before an ad's whole history ends: the reads' window is far back.
                ['settled' => $last - 30, 'salesSettled' => $last - 30],
            ];
            foreach ($options as $opts) {
                $out[] = ['data' => $data, 'options' => $opts];
            }
        }

        return $out;
    }
}
